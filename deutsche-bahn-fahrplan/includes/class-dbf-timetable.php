<?php
/**
 * Shared timetable helpers, including the legacy IRIS XML parser used by tests.
 *
 * @package Deutsche_Bahn_Fahrplan
 */

if ( ! defined( 'ABSPATH' ) && ! defined( 'DBF_TESTING' ) ) {
	exit;
}

/**
 * Timetable XML helpers.
 */
class DBF_Timetable {

	/**
	 * Station timezone used by Deutsche Bahn boards.
	 *
	 * @return DateTimeZone
	 */
	public static function timezone() {
		return new DateTimeZone( 'Europe/Berlin' );
	}

	/**
	 * Parse a 10-digit IRIS timestamp (yyMMddHHmm) in Europe/Berlin.
	 *
	 * @param string $value Raw timestamp.
	 * @return DateTimeImmutable|null
	 */
	public static function parse_iris_time( $value ) {
		$value = (string) $value;
		if ( ! preg_match( '/^\d{10}$/', $value ) ) {
			return null;
		}

		$parsed = DateTimeImmutable::createFromFormat( 'ymdHi', $value, self::timezone() );
		if ( ! $parsed ) {
			return null;
		}

		$errors = DateTimeImmutable::getLastErrors();
		if ( is_array( $errors ) && ( ! empty( $errors['warning_count'] ) || ! empty( $errors['error_count'] ) ) ) {
			return null;
		}

		return $parsed;
	}

	/**
	 * Format a DateTime for display.
	 *
	 * @param DateTimeImmutable|null $time Time.
	 * @return string
	 */
	public static function format_clock( $time ) {
		return $time instanceof DateTimeImmutable ? $time->format( 'H:i' ) : '';
	}

	/**
	 * Load XML safely.
	 *
	 * @param string $xml XML string.
	 * @return SimpleXMLElement
	 * @throws RuntimeException When the payload is not valid XML.
	 */
	public static function load_xml( $xml ) {
		$xml = trim( (string) $xml );
		if ( '' === $xml ) {
			throw new RuntimeException( 'Leere API-Antwort.' );
		}

		$previous = libxml_use_internal_errors( true );
		$element  = simplexml_load_string( $xml, 'SimpleXMLElement', LIBXML_NONET | LIBXML_NOCDATA );
		libxml_clear_errors();
		libxml_use_internal_errors( $previous );

		if ( false === $element ) {
			throw new RuntimeException( 'Ungültige XML-Antwort der Timetables API.' );
		}

		return $element;
	}

	/**
	 * Parse station search XML.
	 *
	 * @param string $xml XML string.
	 * @return array<int, array<string, string>>
	 */
	public static function parse_stations( $xml ) {
		$root     = self::load_xml( $xml );
		$stations = array();

		foreach ( $root->station as $station ) {
			$eva  = trim( (string) $station['eva'] );
			$name = trim( (string) $station['name'] );
			if ( '' === $eva || '' === $name ) {
				continue;
			}

			$stations[] = array(
				'eva'   => $eva,
				'name'  => $name,
				'ds100' => trim( (string) $station['ds100'] ),
			);
		}

		return $stations;
	}

	/**
	 * Parse a timetable document into stops keyed by stop id.
	 *
	 * @param string $xml XML string.
	 * @return array{station:string,eva:string,stops:array<string,array<string,mixed>>}
	 */
	public static function parse_timetable( $xml ) {
		$root  = self::load_xml( $xml );
		$stops = array();

		foreach ( $root->s as $stop ) {
			$id = trim( (string) $stop['id'] );
			if ( '' === $id ) {
				continue;
			}
			$stops[ $id ] = self::parse_stop( $stop );
		}

		return array(
			'station' => trim( (string) $root['station'] ),
			'eva'     => trim( (string) $root['eva'] ),
			'stops'   => $stops,
		);
	}

	/**
	 * Merge planned slices with known changes.
	 *
	 * @param array<int, array<string,mixed>> $plans Parsed plan documents.
	 * @param array<string,mixed>|null        $changes Parsed fchg document.
	 * @return array<string, array<string,mixed>>
	 */
	public static function merge_stops( array $plans, $changes ) {
		$merged = array();

		foreach ( $plans as $plan ) {
			if ( empty( $plan['stops'] ) || ! is_array( $plan['stops'] ) ) {
				continue;
			}
			foreach ( $plan['stops'] as $id => $stop ) {
				$merged[ $id ] = $stop;
			}
		}

		if ( is_array( $changes ) && ! empty( $changes['stops'] ) && is_array( $changes['stops'] ) ) {
			foreach ( $changes['stops'] as $id => $change ) {
				if ( isset( $merged[ $id ] ) ) {
					$merged[ $id ] = self::overlay_stop( $merged[ $id ], $change );
				} else {
					$merged[ $id ] = $change;
				}
			}
		}

		return $merged;
	}

	/**
	 * Build departure or arrival rows from merged stops.
	 *
	 * @param array<string, array<string,mixed>> $stops Merged stops.
	 * @param string                             $mode  departures|arrivals.
	 * @param DateTimeImmutable                  $from  Inclusive start.
	 * @param DateTimeImmutable                  $until Inclusive end.
	 * @param int                                $limit Max rows.
	 * @return array<int, array<string,mixed>>
	 */
	public static function board_rows( array $stops, $mode, DateTimeImmutable $from, DateTimeImmutable $until, $limit ) {
		$event_key = ( 'arrivals' === $mode ) ? 'ar' : 'dp';
		$rows      = array();

		foreach ( $stops as $stop ) {
			if ( empty( $stop[ $event_key ] ) || ! is_array( $stop[ $event_key ] ) ) {
				continue;
			}

			$event = $stop[ $event_key ];
			if ( ! empty( $event['hidden'] ) ) {
				continue;
			}

			$planned = isset( $event['planned_time'] ) ? $event['planned_time'] : null;
			$actual  = isset( $event['changed_time'] ) && $event['changed_time'] instanceof DateTimeImmutable
				? $event['changed_time']
				: $planned;

			if ( ! $actual instanceof DateTimeImmutable ) {
				continue;
			}

			if ( $actual < $from || $actual > $until ) {
				continue;
			}

			$rows[] = self::format_board_row( $stop, $event, $mode );
		}

		usort(
			$rows,
			static function ( $left, $right ) {
				return strcmp( $left['sort'], $right['sort'] );
			}
		);

		return array_slice( $rows, 0, max( 1, (int) $limit ) );
	}

	/**
	 * Find direct connections by matching trip ids across two station boards.
	 *
	 * @param array<string, array<string,mixed>> $origin_stops Origin stops.
	 * @param array<string, array<string,mixed>> $dest_stops   Destination stops.
	 * @param string                             $dest_name    Destination station name.
	 * @param DateTimeImmutable                  $from         Search start.
	 * @param DateTimeImmutable                  $until        Search end.
	 * @param int                                $limit        Max rows.
	 * @return array<int, array<string,mixed>>
	 */
	public static function connection_rows( array $origin_stops, array $dest_stops, $dest_name, DateTimeImmutable $from, DateTimeImmutable $until, $limit ) {
		$arrivals_by_trip = array();

		foreach ( $dest_stops as $stop ) {
			if ( empty( $stop['ar'] ) || ! is_array( $stop['ar'] ) || ! empty( $stop['ar']['hidden'] ) ) {
				continue;
			}
			$key = self::trip_key( isset( $stop['id'] ) ? $stop['id'] : '' );
			if ( '' === $key ) {
				continue;
			}
			$arrivals_by_trip[ $key ][] = $stop;
		}

		$rows = array();

		foreach ( $origin_stops as $stop ) {
			if ( empty( $stop['dp'] ) || ! is_array( $stop['dp'] ) || ! empty( $stop['dp']['hidden'] ) ) {
				continue;
			}

			$departure = $stop['dp'];
			$dep_time  = self::effective_time( $departure );
			if ( ! $dep_time instanceof DateTimeImmutable || $dep_time < $from || $dep_time > $until ) {
				continue;
			}

			$key          = self::trip_key( isset( $stop['id'] ) ? $stop['id'] : '' );
			$arrival_stop = ( '' !== $key && isset( $arrivals_by_trip[ $key ] ) )
				? self::matching_arrival( $arrivals_by_trip[ $key ], $dep_time )
				: null;
			$path         = self::effective_path( $departure );

			if ( ! $arrival_stop && ! self::path_includes_station( $path, $dest_name ) ) {
				continue;
			}

			$arrival_event = $arrival_stop && isset( $arrival_stop['ar'] ) ? $arrival_stop['ar'] : null;
			$arr_time      = $arrival_event ? self::effective_time( $arrival_event ) : null;

			if ( $arr_time instanceof DateTimeImmutable && $arr_time < $dep_time ) {
				continue;
			}

			$row                 = self::format_board_row( $stop, $departure, 'departures' );
			$row['arrival']      = self::format_clock( $arr_time );
			$row['arrival_date'] = $arr_time instanceof DateTimeImmutable ? $arr_time->format( 'Y-m-d' ) : '';
			$row['duration']     = ( $arr_time instanceof DateTimeImmutable ) ? self::format_duration( $dep_time, $arr_time ) : '';
			$row['transfers']    = 0;
			$row['destination']  = $dest_name;
			$rows[]              = $row;
		}

		usort(
			$rows,
			static function ( $left, $right ) {
				return strcmp( $left['sort'], $right['sort'] );
			}
		);

		return array_slice( $rows, 0, max( 1, (int) $limit ) );
	}

	/**
	 * Normalize a station name for comparisons.
	 *
	 * @param string $name Station name.
	 * @return string
	 */
	public static function normalize_station( $name ) {
		$name = trim( (string) $name );
		if ( function_exists( 'mb_strtolower' ) ) {
			$name = mb_strtolower( $name, 'UTF-8' );
		} else {
			$name = strtolower( $name );
		}

		$replacements = array(
			'ä'              => 'ae',
			'ö'              => 'oe',
			'ü'              => 'ue',
			'ß'              => 'ss',
			'hauptbahnhof'   => 'hbf',
			'(main)'         => '',
			'(m)'            => '',
		);
		$name         = strtr( $name, $replacements );
		$name         = preg_replace( '/[^a-z0-9]+/', '', $name );

		return is_string( $name ) ? $name : '';
	}

	/**
	 * Whether a pipe-separated path includes a station.
	 *
	 * @param string $path         Path string.
	 * @param string $station_name Station name.
	 * @return bool
	 */
	public static function path_includes_station( $path, $station_name ) {
		$want = self::normalize_station( $station_name );
		if ( '' === $want || '' === trim( (string) $path ) ) {
			return false;
		}

		foreach ( explode( '|', (string) $path ) as $stop ) {
			$got = self::normalize_station( $stop );
			if ( '' === $got ) {
				continue;
			}
			if ( $got === $want ) {
				return true;
			}
			if ( strlen( $want ) >= 6 && ( 0 === strpos( $got, $want ) || 0 === strpos( $want, $got ) ) ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Parse an ISO-8601 timestamp and convert it to Europe/Berlin.
	 *
	 * @param string $value Raw timestamp.
	 * @return DateTimeImmutable|null
	 */
	public static function parse_iso_time( $value ) {
		$value = trim( (string) $value );
		if ( '' === $value ) {
			return null;
		}

		try {
			$parsed = new DateTimeImmutable( $value );
		} catch ( Exception $exception ) {
			return null;
		}

		return $parsed->setTimezone( self::timezone() );
	}

	/**
	 * Extract a trip identity from a stop id.
	 *
	 * IRIS stop ids look like "{trip}-{yyMMddHHmm}-{index}". OpenBoards uses the
	 * journey id itself, which is returned unchanged.
	 *
	 * @param string $stop_id Stop id.
	 * @return string
	 */
	public static function trip_key( $stop_id ) {
		$stop_id = trim( (string) $stop_id );
		if ( preg_match( '/^(.*)-(\d{10})-(\d+)$/', $stop_id, $matches ) ) {
			return $matches[1] . '-' . $matches[2];
		}
		return $stop_id;
	}

	/**
	 * Fold umlauts so station search still works when the API rejects them.
	 *
	 * @param string $value Search text.
	 * @return string
	 */
	public static function fold_umlauts( $value ) {
		return strtr(
			(string) $value,
			array(
				'Ä' => 'Ae',
				'Ö' => 'Oe',
				'Ü' => 'Ue',
				'ä' => 'ae',
				'ö' => 'oe',
				'ü' => 'ue',
				'ß' => 'ss',
			)
		);
	}

	/**
	 * Parse one stop element.
	 *
	 * @param SimpleXMLElement $stop Stop node.
	 * @return array<string,mixed>
	 */
	private static function parse_stop( SimpleXMLElement $stop ) {
		$label = isset( $stop->tl ) ? $stop->tl : null;

		$parsed = array(
			'id'       => trim( (string) $stop['id'] ),
			'eva'      => trim( (string) $stop['eva'] ),
			'category' => $label ? trim( (string) $label['c'] ) : '',
			'number'   => $label ? trim( (string) $label['n'] ) : '',
			'filter'   => $label ? trim( (string) $label['f'] ) : '',
			'owner'    => $label ? trim( (string) $label['o'] ) : '',
			'ar'       => isset( $stop->ar ) ? self::parse_event( $stop->ar ) : null,
			'dp'       => isset( $stop->dp ) ? self::parse_event( $stop->dp ) : null,
			'messages' => self::collect_messages( $stop ),
		);

		return $parsed;
	}

	/**
	 * Parse an arrival or departure event.
	 *
	 * @param SimpleXMLElement $event Event node.
	 * @return array<string,mixed>
	 */
	private static function parse_event( SimpleXMLElement $event ) {
		$planned_time = self::parse_iris_time( (string) $event['pt'] );
		$changed_time = self::parse_iris_time( (string) $event['ct'] );

		return array(
			'planned_time'     => $planned_time,
			'changed_time'     => $changed_time,
			'planned_platform' => trim( (string) $event['pp'] ),
			'changed_platform' => trim( (string) $event['cp'] ),
			'planned_path'     => trim( (string) $event['ppth'] ),
			'changed_path'     => trim( (string) $event['cpth'] ),
			'planned_status'   => trim( (string) $event['ps'] ),
			'changed_status'   => trim( (string) $event['cs'] ),
			'line'             => trim( (string) $event['l'] ),
			'hidden'           => ( '1' === (string) $event['hi'] ),
			'messages'         => self::collect_messages( $event ),
		);
	}

	/**
	 * Overlay change data onto a planned stop.
	 *
	 * @param array<string,mixed> $planned Planned stop.
	 * @param array<string,mixed> $change  Change stop.
	 * @return array<string,mixed>
	 */
	private static function overlay_stop( array $planned, array $change ) {
		foreach ( array( 'category', 'number', 'filter', 'owner', 'eva' ) as $field ) {
			if ( empty( $planned[ $field ] ) && ! empty( $change[ $field ] ) ) {
				$planned[ $field ] = $change[ $field ];
			}
		}

		foreach ( array( 'ar', 'dp' ) as $event_key ) {
			if ( empty( $change[ $event_key ] ) || ! is_array( $change[ $event_key ] ) ) {
				continue;
			}
			if ( empty( $planned[ $event_key ] ) || ! is_array( $planned[ $event_key ] ) ) {
				$planned[ $event_key ] = $change[ $event_key ];
				continue;
			}
			$planned[ $event_key ] = self::overlay_event( $planned[ $event_key ], $change[ $event_key ] );
		}

		$planned['messages'] = array_values(
			array_unique(
				array_merge(
					isset( $planned['messages'] ) ? $planned['messages'] : array(),
					isset( $change['messages'] ) ? $change['messages'] : array()
				)
			)
		);

		return $planned;
	}

	/**
	 * Overlay change attributes onto a planned event.
	 *
	 * @param array<string,mixed> $planned Planned event.
	 * @param array<string,mixed> $change  Change event.
	 * @return array<string,mixed>
	 */
	private static function overlay_event( array $planned, array $change ) {
		foreach ( array( 'changed_time', 'changed_platform', 'changed_path', 'changed_status', 'line' ) as $field ) {
			if ( ! empty( $change[ $field ] ) ) {
				$planned[ $field ] = $change[ $field ];
			}
		}

		if ( ! empty( $change['hidden'] ) ) {
			$planned['hidden'] = true;
		}

		if ( empty( $planned['planned_time'] ) && ! empty( $change['planned_time'] ) ) {
			$planned['planned_time'] = $change['planned_time'];
		}
		if ( '' === $planned['planned_platform'] && '' !== $change['planned_platform'] ) {
			$planned['planned_platform'] = $change['planned_platform'];
		}
		if ( '' === $planned['planned_path'] && '' !== $change['planned_path'] ) {
			$planned['planned_path'] = $change['planned_path'];
		}

		$planned['messages'] = array_values(
			array_unique(
				array_merge(
					isset( $planned['messages'] ) ? $planned['messages'] : array(),
					isset( $change['messages'] ) ? $change['messages'] : array()
				)
			)
		);

		return $planned;
	}

	/**
	 * Collect human-readable messages from a node.
	 *
	 * @param SimpleXMLElement $node XML node.
	 * @return array<int,string>
	 */
	private static function collect_messages( SimpleXMLElement $node ) {
		$messages = array();
		if ( ! isset( $node->m ) ) {
			return $messages;
		}

		foreach ( $node->m as $message ) {
			if ( '1' === (string) $message['del'] ) {
				continue;
			}
			$text = trim( (string) $message['ext'] );
			if ( '' === $text ) {
				$text = trim( (string) $message['int'] );
			}
			if ( '' === $text ) {
				$text = trim( (string) $message['cat'] );
			}
			if ( '' !== $text ) {
				$messages[] = $text;
			}
		}

		return $messages;
	}

	/**
	 * Pick the first arrival of a trip that is not earlier than the departure.
	 *
	 * @param array<int, array<string,mixed>> $candidates Arrival stops.
	 * @param DateTimeImmutable               $dep_time   Departure time.
	 * @return array<string,mixed>|null
	 */
	private static function matching_arrival( array $candidates, DateTimeImmutable $dep_time ) {
		$best      = null;
		$best_time = null;

		foreach ( $candidates as $candidate ) {
			if ( empty( $candidate['ar'] ) || ! is_array( $candidate['ar'] ) ) {
				continue;
			}
			$arr_time = self::effective_time( $candidate['ar'] );
			if ( ! $arr_time instanceof DateTimeImmutable || $arr_time < $dep_time ) {
				continue;
			}
			if ( null === $best_time || $arr_time < $best_time ) {
				$best      = $candidate;
				$best_time = $arr_time;
			}
		}

		return $best;
	}

	/**
	 * Effective event time.
	 *
	 * @param array<string,mixed> $event Event.
	 * @return DateTimeImmutable|null
	 */
	private static function effective_time( array $event ) {
		if ( isset( $event['changed_time'] ) && $event['changed_time'] instanceof DateTimeImmutable ) {
			return $event['changed_time'];
		}
		if ( isset( $event['planned_time'] ) && $event['planned_time'] instanceof DateTimeImmutable ) {
			return $event['planned_time'];
		}
		return null;
	}

	/**
	 * Effective path.
	 *
	 * @param array<string,mixed> $event Event.
	 * @return string
	 */
	private static function effective_path( array $event ) {
		if ( ! empty( $event['changed_path'] ) ) {
			return (string) $event['changed_path'];
		}
		return isset( $event['planned_path'] ) ? (string) $event['planned_path'] : '';
	}

	/**
	 * Format one board row for JSON/UI.
	 *
	 * @param array<string,mixed> $stop  Stop.
	 * @param array<string,mixed> $event Event.
	 * @param string              $mode  departures|arrivals.
	 * @return array<string,mixed>
	 */
	private static function format_board_row( array $stop, array $event, $mode ) {
		$planned   = isset( $event['planned_time'] ) ? $event['planned_time'] : null;
		$changed   = isset( $event['changed_time'] ) ? $event['changed_time'] : null;
		$actual    = $changed instanceof DateTimeImmutable ? $changed : $planned;
		$delay     = 0;
		$cancelled = ( isset( $event['changed_status'] ) && 'c' === $event['changed_status'] );

		if ( $planned instanceof DateTimeImmutable && $changed instanceof DateTimeImmutable ) {
			$delay = (int) round( ( $changed->getTimestamp() - $planned->getTimestamp() ) / 60 );
		}

		$planned_platform = isset( $event['planned_platform'] ) ? (string) $event['planned_platform'] : '';
		$changed_platform = isset( $event['changed_platform'] ) ? (string) $event['changed_platform'] : '';
		$platform         = '' !== $changed_platform ? $changed_platform : $planned_platform;
		$path             = self::effective_path( $event );
		$path_parts       = '' === $path ? array() : explode( '|', $path );
		$terminus         = '';

		if ( $path_parts ) {
			$terminus = ( 'arrivals' === $mode ) ? $path_parts[0] : $path_parts[ count( $path_parts ) - 1 ];
		}

		$via = $path_parts;
		if ( $via ) {
			if ( 'arrivals' === $mode ) {
				array_shift( $via );
			} else {
				array_pop( $via );
			}
		}

		$line     = isset( $event['line'] ) ? (string) $event['line'] : '';
		$category = isset( $stop['category'] ) ? (string) $stop['category'] : '';
		$number   = isset( $stop['number'] ) ? (string) $stop['number'] : '';
		$train    = trim( $category . ' ' . ( '' !== $line ? $line : $number ) );

		$messages = array_values(
			array_unique(
				array_merge(
					isset( $stop['messages'] ) ? $stop['messages'] : array(),
					isset( $event['messages'] ) ? $event['messages'] : array()
				)
			)
		);

		return array(
			'id'                => isset( $stop['id'] ) ? (string) $stop['id'] : '',
			'sort'              => $actual instanceof DateTimeImmutable ? $actual->format( 'Y-m-d H:i' ) : '',
			'date'              => $actual instanceof DateTimeImmutable ? $actual->format( 'Y-m-d' ) : '',
			'planned'           => self::format_clock( $planned ),
			'actual'            => self::format_clock( $actual ),
			'delay'             => $delay,
			'cancelled'         => $cancelled,
			'platform'          => $platform,
			'planned_platform'  => $planned_platform,
			'platform_changed'  => ( '' !== $changed_platform && $changed_platform !== $planned_platform ),
			'train'             => $train,
			'category'          => $category,
			'line'              => $line,
			'number'            => $number,
			'filter'            => isset( $stop['filter'] ) ? (string) $stop['filter'] : '',
			'destination'       => $terminus,
			'via'               => implode( ', ', $via ),
			'messages'          => $messages,
		);
	}

	/**
	 * Format a duration as H:MM.
	 *
	 * @param DateTimeImmutable $start Start.
	 * @param DateTimeImmutable $end   End.
	 * @return string
	 */
	private static function format_duration( DateTimeImmutable $start, DateTimeImmutable $end ) {
		$minutes = (int) round( ( $end->getTimestamp() - $start->getTimestamp() ) / 60 );
		if ( $minutes < 0 ) {
			return '';
		}
		$hours = intdiv( $minutes, 60 );
		$mins  = $minutes % 60;
		return sprintf( '%d:%02d', $hours, $mins );
	}
}
