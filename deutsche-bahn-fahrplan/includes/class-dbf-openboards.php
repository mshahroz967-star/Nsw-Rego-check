<?php
/**
 * Parse Deutsche Bahn OpenBoards JSON into timetable stops.
 *
 * @package Deutsche_Bahn_Fahrplan
 */

if ( ! defined( 'ABSPATH' ) && ! defined( 'DBF_TESTING' ) ) {
	exit;
}

/**
 * OpenBoards JSON helpers.
 */
class DBF_OpenBoards {

	/**
	 * Decode an OpenBoards JSON payload.
	 *
	 * @param string $json JSON body.
	 * @return array<string,mixed>
	 * @throws RuntimeException When the payload is not valid JSON.
	 */
	public static function decode( $json ) {
		$json = trim( (string) $json );
		if ( '' === $json ) {
			throw new RuntimeException( 'Leere OpenBoards-Antwort.' );
		}

		$data = json_decode( $json, true );
		if ( ! is_array( $data ) ) {
			throw new RuntimeException( 'Ungültige JSON-Antwort der OpenBoards API.' );
		}

		return $data;
	}

	/**
	 * Parse a departure or arrival board into stops keyed by journey.
	 *
	 * @param array<string,mixed>|string $payload Decoded board or JSON.
	 * @param string                     $mode    departures|arrivals.
	 * @return array<string, array<string,mixed>>
	 * @throws RuntimeException When JSON is invalid.
	 */
	public static function parse_board( $payload, $mode ) {
		if ( is_string( $payload ) ) {
			$payload = self::decode( $payload );
		}

		$mode     = ( 'arrivals' === $mode ) ? 'arrivals' : 'departures';
		$list_key = ( 'arrivals' === $mode ) ? 'arrivals' : 'departures';
		$entries  = array();

		if ( isset( $payload[ $list_key ] ) && is_array( $payload[ $list_key ] ) ) {
			$entries = $payload[ $list_key ];
		} elseif ( empty( $payload['meta'] ) || ! is_array( $payload['meta'] ) ) {
			throw new RuntimeException( 'Die OpenBoards API lieferte eine unerwartete Antwort.' );
		}

		$names    = self::stop_names( $payload );
		$messages = self::message_index( $payload );
		$stops    = array();

		foreach ( $entries as $index => $entry ) {
			if ( ! is_array( $entry ) ) {
				continue;
			}
			$stop = self::parse_entry( $entry, $mode, $names, $messages, $index );
			if ( $stop ) {
				$stops[ $stop['key'] ] = $stop;
			}
		}

		return $stops;
	}

	/**
	 * Build a lookup of EVA number to German stop name.
	 *
	 * @param array<string,mixed> $payload Board payload.
	 * @return array<string,string>
	 */
	private static function stop_names( array $payload ) {
		$names = array();
		if ( empty( $payload['stopPlaces'] ) || ! is_array( $payload['stopPlaces'] ) ) {
			return $names;
		}

		foreach ( $payload['stopPlaces'] as $place ) {
			if ( ! is_array( $place ) || empty( $place['evaNumber'] ) ) {
				continue;
			}
			$name = self::localized_name( isset( $place['localizedNames'] ) ? $place['localizedNames'] : array() );
			if ( '' !== $name ) {
				$names[ (string) $place['evaNumber'] ] = $name;
			}
		}

		return $names;
	}

	/**
	 * Index board messages by id.
	 *
	 * @param array<string,mixed> $payload Board payload.
	 * @return array<int,string>
	 */
	private static function message_index( array $payload ) {
		$index = array();
		if ( empty( $payload['messages'] ) || ! is_array( $payload['messages'] ) ) {
			return $index;
		}

		foreach ( array( 'disruptions', 'risCauseCodes', 'risQualityDeviations', 'notes', 'attributes' ) as $group ) {
			if ( empty( $payload['messages'][ $group ] ) || ! is_array( $payload['messages'][ $group ] ) ) {
				continue;
			}
			foreach ( $payload['messages'][ $group ] as $message ) {
				if ( ! is_array( $message ) || ! isset( $message['messageID'] ) ) {
					continue;
				}
				$text = self::localized_text( isset( $message['descriptions'] ) ? $message['descriptions'] : array() );
				if ( '' !== $text ) {
					$index[ (int) $message['messageID'] ] = $text;
				}
			}
		}

		return $index;
	}

	/**
	 * Convert one board entry into the shared stop structure.
	 *
	 * @param array<string,mixed> $entry    Departure or arrival.
	 * @param string              $mode     departures|arrivals.
	 * @param array<string,string> $names   EVA to name.
	 * @param array<int,string>   $messages Message texts.
	 * @param int                 $index    Fallback index.
	 * @return array<string,mixed>|null
	 */
	private static function parse_entry( array $entry, $mode, array $names, array $messages, $index ) {
		$journey_id = isset( $entry['journeyId'] ) ? trim( (string) $entry['journeyId'] ) : '';
		$eva        = isset( $entry['evaNumber'] ) ? trim( (string) $entry['evaNumber'] ) : '';
		$planned    = DBF_Timetable::parse_iso_time( isset( $entry['timeSchedule'] ) ? $entry['timeSchedule'] : '' );
		$actual     = DBF_Timetable::parse_iso_time( isset( $entry['time'] ) ? $entry['time'] : '' );

		if ( '' === $journey_id || ( ! $planned instanceof DateTimeImmutable && ! $actual instanceof DateTimeImmutable ) ) {
			return null;
		}

		$transport = ( isset( $entry['transport'] ) && is_array( $entry['transport'] ) ) ? $entry['transport'] : array();
		$info      = ( isset( $entry['journeyInfo'] ) && is_array( $entry['journeyInfo'] ) ) ? $entry['journeyInfo'] : array();
		$cancelled = ! empty( $entry['cancelled'] ) || ! empty( $info['journeyCancelled'] );

		$planned_platform = self::platform_name( isset( $entry['platformSchedule'] ) ? $entry['platformSchedule'] : null );
		$changed_platform = self::platform_name( isset( $entry['platform'] ) ? $entry['platform'] : null );
		if ( '' === $changed_platform ) {
			$changed_platform = $planned_platform;
		}

		$event = array(
			'planned_time'     => $planned,
			'changed_time'     => $actual instanceof DateTimeImmutable ? $actual : $planned,
			'planned_platform' => $planned_platform,
			'changed_platform' => $changed_platform,
			'planned_path'     => self::build_path( $entry, $mode, $names, $info, $transport ),
			'changed_path'     => '',
			'planned_status'   => '',
			'changed_status'   => $cancelled ? 'c' : '',
			'line'             => self::line_name( $transport ),
			'hidden'           => ! empty( $entry['noPassengerChange'] ),
			'messages'         => self::entry_messages( $entry, $messages ),
		);

		$key = $journey_id . '|' . $eva . '|' . ( $planned instanceof DateTimeImmutable ? $planned->format( 'YmdHi' ) : (string) $index );

		return array(
			'key'      => $key,
			'id'       => $journey_id,
			'eva'      => $eva,
			'category' => isset( $transport['category'] ) ? trim( (string) $transport['category'] ) : '',
			'number'   => isset( $transport['journeyNumber'] ) ? trim( (string) $transport['journeyNumber'] ) : '',
			'filter'   => isset( $transport['type'] ) ? trim( (string) $transport['type'] ) : '',
			'owner'    => isset( $transport['administrationId'] ) ? trim( (string) $transport['administrationId'] ) : '',
			'ar'       => ( 'arrivals' === $mode ) ? $event : null,
			'dp'       => ( 'departures' === $mode ) ? $event : null,
			'messages' => $event['messages'],
		);
	}

	/**
	 * Build a pipe-separated path used by the existing board formatter.
	 *
	 * @param array<string,mixed>  $entry     Board entry.
	 * @param string               $mode      departures|arrivals.
	 * @param array<string,string> $names     EVA to name.
	 * @param array<string,mixed>  $info      Journey info.
	 * @param array<string,mixed>  $transport Transport.
	 * @return string
	 */
	private static function build_path( array $entry, $mode, array $names, array $info, array $transport ) {
		$via = array();
		if ( ! empty( $transport['via'] ) && is_array( $transport['via'] ) ) {
			foreach ( $transport['via'] as $stop ) {
				$name = self::ref_name( $stop, $names );
				if ( '' !== $name ) {
					$via[] = $name;
				}
			}
		}

		if ( 'arrivals' === $mode ) {
			$origin = self::ref_name( isset( $info['differingOrigin'] ) ? $info['differingOrigin'] : ( isset( $info['origin'] ) ? $info['origin'] : null ), $names );
			$parts  = array_merge( '' !== $origin ? array( $origin ) : array(), $via );
		} else {
			$destination = self::ref_name( isset( $info['differingDestination'] ) ? $info['differingDestination'] : ( isset( $info['destination'] ) ? $info['destination'] : null ), $names );
			if ( '' === $destination ) {
				$destination = self::direction_text( $transport, $names );
			}
			$parts = array_merge( $via, '' !== $destination ? array( $destination ) : array() );
		}

		return implode( '|', $parts );
	}

	/**
	 * Resolve a stop reference to a display name.
	 *
	 * @param mixed                $ref   Stop reference.
	 * @param array<string,string> $names EVA to name.
	 * @return string
	 */
	private static function ref_name( $ref, array $names ) {
		if ( ! is_array( $ref ) || empty( $ref['evaNumber'] ) ) {
			return '';
		}
		$eva = (string) $ref['evaNumber'];
		return isset( $names[ $eva ] ) ? $names[ $eva ] : '';
	}

	/**
	 * Direction text fallback when the destination name is missing.
	 *
	 * @param array<string,mixed>  $transport Transport.
	 * @param array<string,string> $names     EVA to name.
	 * @return string
	 */
	private static function direction_text( array $transport, array $names ) {
		if ( empty( $transport['direction'] ) || ! is_array( $transport['direction'] ) ) {
			return '';
		}
		$direction = $transport['direction'];
		if ( ! empty( $direction['texts'] ) && is_array( $direction['texts'] ) ) {
			$texts = array_filter( array_map( 'strval', $direction['texts'] ) );
			if ( $texts ) {
				return implode( ' / ', $texts );
			}
		}
		if ( ! empty( $direction['stopPlaces'] ) && is_array( $direction['stopPlaces'] ) ) {
			$parts = array();
			foreach ( $direction['stopPlaces'] as $stop ) {
				$name = self::ref_name( $stop, $names );
				if ( '' !== $name ) {
					$parts[] = $name;
				}
			}
			return implode( ' / ', $parts );
		}
		return '';
	}

	/**
	 * Collect message texts referenced by an entry.
	 *
	 * @param array<string,mixed> $entry    Board entry.
	 * @param array<int,string>   $messages Message index.
	 * @return array<int,string>
	 */
	private static function entry_messages( array $entry, array $messages ) {
		$texts = array();
		if ( empty( $entry['messages'] ) || ! is_array( $entry['messages'] ) ) {
			return $texts;
		}
		foreach ( $entry['messages'] as $id ) {
			$id = (int) $id;
			if ( isset( $messages[ $id ] ) ) {
				$texts[] = $messages[ $id ];
			}
		}
		return array_values( array_unique( $texts ) );
	}

	/**
	 * Platform display name.
	 *
	 * @param mixed $platform Platform object.
	 * @return string
	 */
	private static function platform_name( $platform ) {
		if ( ! is_array( $platform ) || empty( $platform['name'] ) ) {
			return '';
		}
		return trim( (string) $platform['name'] );
	}

	/**
	 * Line name from transport metadata.
	 *
	 * @param array<string,mixed> $transport Transport.
	 * @return string
	 */
	private static function line_name( array $transport ) {
		if ( ! empty( $transport['line']['name'] ) ) {
			return trim( (string) $transport['line']['name'] );
		}
		return '';
	}

	/**
	 * Prefer the German localized stop name.
	 *
	 * @param mixed $names Localized names.
	 * @return string
	 */
	private static function localized_name( $names ) {
		if ( ! is_array( $names ) ) {
			return '';
		}
		$fallback = '';
		foreach ( $names as $name ) {
			if ( ! is_array( $name ) || empty( $name['name'] ) ) {
				continue;
			}
			$value = trim( (string) $name['name'] );
			if ( isset( $name['language'] ) && 'deu' === $name['language'] ) {
				return $value;
			}
			if ( '' === $fallback ) {
				$fallback = $value;
			}
		}
		return $fallback;
	}

	/**
	 * Prefer the German message text.
	 *
	 * @param mixed $descriptions Localized descriptions.
	 * @return string
	 */
	private static function localized_text( $descriptions ) {
		if ( ! is_array( $descriptions ) ) {
			return '';
		}
		$fallback = '';
		foreach ( $descriptions as $description ) {
			if ( ! is_array( $description ) ) {
				continue;
			}
			$text = '';
			if ( ! empty( $description['text'] ) ) {
				$text = trim( (string) $description['text'] );
			} elseif ( ! empty( $description['textShort'] ) ) {
				$text = trim( (string) $description['textShort'] );
			}
			if ( '' === $text ) {
				continue;
			}
			if ( isset( $description['language'] ) && 'deu' === $description['language'] ) {
				return $text;
			}
			if ( '' === $fallback ) {
				$fallback = $text;
			}
		}
		return $fallback;
	}
}
