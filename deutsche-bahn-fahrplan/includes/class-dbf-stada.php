<?php
/**
 * Parse and search Deutsche Bahn StaDa station data.
 *
 * @package Deutsche_Bahn_Fahrplan
 */

if ( ! defined( 'ABSPATH' ) && ! defined( 'DBF_TESTING' ) ) {
	exit;
}

/**
 * StaDa station helpers.
 */
class DBF_StaDa {

	/**
	 * Decode a StaDa JSON payload.
	 *
	 * @param string $json JSON body.
	 * @return array<string,mixed>
	 * @throws RuntimeException When the payload is not valid JSON.
	 */
	public static function decode( $json ) {
		$json = trim( (string) $json );
		if ( '' === $json ) {
			throw new RuntimeException( 'Leere StaDa-Antwort.' );
		}

		$data = json_decode( $json, true );
		if ( ! is_array( $data ) ) {
			throw new RuntimeException( 'Ungültige JSON-Antwort der StaDa API.' );
		}

		return $data;
	}

	/**
	 * Total hit count reported by StaDa.
	 *
	 * @param array<string,mixed> $payload Decoded response.
	 * @return int
	 */
	public static function total( array $payload ) {
		return isset( $payload['total'] ) ? (int) $payload['total'] : 0;
	}

	/**
	 * Parse StaDa stations into the plugin station shape.
	 *
	 * @param array<string,mixed>|string $payload Decoded response or JSON.
	 * @return array<int, array<string,string>>
	 * @throws RuntimeException When JSON is invalid.
	 */
	public static function parse_stations( $payload ) {
		if ( is_string( $payload ) ) {
			$payload = self::decode( $payload );
		}

		$rows = array();
		if ( isset( $payload['result'] ) && is_array( $payload['result'] ) ) {
			$rows = $payload['result'];
		} elseif ( isset( $payload[0] ) && is_array( $payload[0] ) ) {
			$rows = $payload;
		}

		$stations = array();
		foreach ( $rows as $row ) {
			if ( ! is_array( $row ) ) {
				continue;
			}
			$station = self::normalize_station_row( $row );
			if ( $station ) {
				$stations[] = $station;
			}
		}

		return $stations;
	}

	/**
	 * Search a cached station catalog locally.
	 *
	 * StaDa allows about one catalog download per day, so live lookups must not
	 * call the API on every keystroke.
	 *
	 * @param array<int, array<string,string>> $stations Catalog.
	 * @param string                           $query    Search text.
	 * @param int                              $limit    Max matches.
	 * @return array<int, array<string,string>>
	 */
	public static function search( array $stations, $query, $limit = 8 ) {
		$query = trim( (string) $query );
		$limit = max( 1, (int) $limit );
		if ( '' === $query ) {
			return array_slice( $stations, 0, $limit );
		}

		$wanted  = DBF_Timetable::normalize_station( $query );
		$folded  = DBF_Timetable::normalize_station( DBF_Timetable::fold_umlauts( $query ) );
		$ranked  = array();

		foreach ( $stations as $station ) {
			$score = self::match_score( $station, $query, $wanted, $folded );
			if ( $score < 1 ) {
				continue;
			}
			$ranked[] = array(
				'score'   => $score,
				'length'  => strlen( DBF_Timetable::normalize_station( $station['name'] ) ),
				'station' => $station,
			);
		}

		usort(
			$ranked,
			static function ( $left, $right ) {
				if ( $left['score'] !== $right['score'] ) {
					return $right['score'] - $left['score'];
				}
				if ( $left['length'] !== $right['length'] ) {
					return $left['length'] - $right['length'];
				}
				return strcasecmp( $left['station']['name'], $right['station']['name'] );
			}
		);

		$matches = array();
		foreach ( $ranked as $row ) {
			$matches[] = $row['station'];
			if ( count( $matches ) >= $limit ) {
				break;
			}
		}

		return $matches;
	}

	/**
	 * Convert one StaDa station object.
	 *
	 * @param array<string,mixed> $row StaDa station.
	 * @return array<string,string>|null
	 */
	private static function normalize_station_row( array $row ) {
		$name = isset( $row['name'] ) ? trim( (string) $row['name'] ) : '';
		$eva  = self::main_eva( $row );
		if ( '' === $name || '' === $eva ) {
			return null;
		}

		return array(
			'eva'   => $eva,
			'name'  => $name,
			'ds100' => self::main_ril( $row ),
			'stada' => isset( $row['number'] ) ? (string) $row['number'] : '',
		);
	}

	/**
	 * Prefer the main EVA number of a station.
	 *
	 * @param array<string,mixed> $row StaDa station.
	 * @return string
	 */
	private static function main_eva( array $row ) {
		if ( empty( $row['evaNumbers'] ) || ! is_array( $row['evaNumbers'] ) ) {
			return '';
		}

		$fallback = '';
		foreach ( $row['evaNumbers'] as $eva ) {
			if ( ! is_array( $eva ) || empty( $eva['number'] ) ) {
				continue;
			}
			$number = (string) $eva['number'];
			if ( ! empty( $eva['isMain'] ) ) {
				return $number;
			}
			if ( '' === $fallback ) {
				$fallback = $number;
			}
		}

		return $fallback;
	}

	/**
	 * Prefer the main RIL100 / DS100 identifier.
	 *
	 * @param array<string,mixed> $row StaDa station.
	 * @return string
	 */
	private static function main_ril( array $row ) {
		if ( empty( $row['ril100Identifiers'] ) || ! is_array( $row['ril100Identifiers'] ) ) {
			return '';
		}

		$fallback = '';
		foreach ( $row['ril100Identifiers'] as $ril ) {
			if ( ! is_array( $ril ) || empty( $ril['rilIdentifier'] ) ) {
				continue;
			}
			$code = strtoupper( trim( (string) $ril['rilIdentifier'] ) );
			if ( ! empty( $ril['isMain'] ) ) {
				return $code;
			}
			if ( '' === $fallback ) {
				$fallback = $code;
			}
		}

		return $fallback;
	}

	/**
	 * Score how well a station matches a query.
	 *
	 * @param array<string,string> $station Station.
	 * @param string               $query   Raw query.
	 * @param string               $wanted  Normalized query.
	 * @param string               $folded  Umlaut-folded normalized query.
	 * @return int
	 */
	private static function match_score( array $station, $query, $wanted, $folded ) {
		$eva   = isset( $station['eva'] ) ? (string) $station['eva'] : '';
		$stada = isset( $station['stada'] ) ? (string) $station['stada'] : '';
		$ds100 = isset( $station['ds100'] ) ? strtoupper( (string) $station['ds100'] ) : '';
		$name  = DBF_Timetable::normalize_station( isset( $station['name'] ) ? $station['name'] : '' );

		if ( $eva === $query || $stada === $query || ( '' !== $ds100 && $ds100 === strtoupper( $query ) ) ) {
			return 100;
		}
		if ( '' === $wanted ) {
			return 0;
		}
		if ( $name === $wanted || $name === $folded ) {
			return 90;
		}
		if ( 0 === strpos( $name, $wanted ) || ( '' !== $folded && 0 === strpos( $name, $folded ) ) ) {
			return 70;
		}
		if ( false !== strpos( $name, $wanted ) || ( '' !== $folded && false !== strpos( $name, $folded ) ) ) {
			return 40;
		}

		return 0;
	}
}
