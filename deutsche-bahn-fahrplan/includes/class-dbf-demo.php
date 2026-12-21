<?php
/**
 * Local demo timetable used until live API credentials are configured.
 *
 * @package Deutsche_Bahn_Fahrplan
 */

if ( ! defined( 'ABSPATH' ) && ! defined( 'DBF_TESTING' ) ) {
	exit;
}

/**
 * Demo data generator.
 */
class DBF_Demo {

	/**
	 * Demo stations.
	 *
	 * @return array<int, array<string,string>>
	 */
	public static function stations() {
		return array(
			array( 'eva' => '8011160', 'name' => 'Berlin Hbf', 'ds100' => 'BLS' ),
			array( 'eva' => '8002549', 'name' => 'Hamburg Hbf', 'ds100' => 'AH' ),
			array( 'eva' => '8000105', 'name' => 'Frankfurt(Main)Hbf', 'ds100' => 'FF' ),
			array( 'eva' => '8000207', 'name' => 'Köln Hbf', 'ds100' => 'KK' ),
			array( 'eva' => '8000261', 'name' => 'München Hbf', 'ds100' => 'MH' ),
			array( 'eva' => '8010085', 'name' => 'Dresden Hbf', 'ds100' => 'DH' ),
			array( 'eva' => '8000152', 'name' => 'Hannover Hbf', 'ds100' => 'HH' ),
			array( 'eva' => '8000096', 'name' => 'Stuttgart Hbf', 'ds100' => 'TS' ),
			array( 'eva' => '8000244', 'name' => 'Mannheim Hbf', 'ds100' => 'RM' ),
			array( 'eva' => '8000284', 'name' => 'Nürnberg Hbf', 'ds100' => 'NN' ),
			array( 'eva' => '8000044', 'name' => 'Bremen Hbf', 'ds100' => 'HB' ),
			array( 'eva' => '8010159', 'name' => 'Halle (Saale) Hbf', 'ds100' => 'LH' ),
		);
	}

	/**
	 * Filter demo stations.
	 *
	 * @param string $query Search text.
	 * @return array<int, array<string,string>>
	 */
	public static function search_stations( $query ) {
		$query = trim( (string) $query );
		if ( '' === $query ) {
			return array_slice( self::stations(), 0, 8 );
		}

		$wanted  = DBF_Timetable::normalize_station( $query );
		$matches = array();

		foreach ( self::stations() as $station ) {
			$haystack = DBF_Timetable::normalize_station( $station['name'] . $station['eva'] . $station['ds100'] );
			if ( false !== strpos( $haystack, $wanted ) || $station['eva'] === $query ) {
				$matches[] = $station;
			}
		}

		return $matches;
	}

	/**
	 * Resolve a demo station.
	 *
	 * @param string $query Station query.
	 * @return array<string,string>
	 * @throws RuntimeException When no demo station matches.
	 */
	public static function resolve_station( $query ) {
		$matches = self::search_stations( $query );
		if ( ! $matches ) {
			throw new RuntimeException( sprintf( 'Bahnhof nicht gefunden: %s', $query ) );
		}

		$wanted = DBF_Timetable::normalize_station( $query );
		foreach ( $matches as $station ) {
			if ( $station['eva'] === $query || DBF_Timetable::normalize_station( $station['name'] ) === $wanted ) {
				return $station;
			}
		}

		return $matches[0];
	}

	/**
	 * Build a demo board.
	 *
	 * @param array<string,string> $station Station.
	 * @param string               $mode    departures|arrivals.
	 * @param DateTimeImmutable    $from    Start time.
	 * @param int                  $limit   Max rows.
	 * @return array<int, array<string,mixed>>
	 */
	public static function board( array $station, $mode, DateTimeImmutable $from, $limit ) {
		$rows  = array();
		$trips = self::trips_for_station( $station['name'] );
		$slot  = 0;

		foreach ( $trips as $trip ) {
			$planned = $from->modify( '+' . ( 8 + ( $slot * 17 ) ) . ' minutes' );
			$delay   = isset( $trip['delay'] ) ? (int) $trip['delay'] : 0;
			$actual  = $planned->modify( ( $delay >= 0 ? '+' : '' ) . $delay . ' minutes' );
			$slot++;

			$rows[] = array(
				'id'               => 'demo-' . $slot,
				'sort'             => $actual->format( 'Y-m-d H:i' ),
				'date'             => $actual->format( 'Y-m-d' ),
				'planned'          => $planned->format( 'H:i' ),
				'actual'           => $actual->format( 'H:i' ),
				'delay'            => $delay,
				'cancelled'        => ! empty( $trip['cancelled'] ),
				'platform'         => $trip['platform'],
				'planned_platform' => isset( $trip['planned_platform'] ) ? $trip['planned_platform'] : $trip['platform'],
				'platform_changed' => isset( $trip['planned_platform'] ) && $trip['planned_platform'] !== $trip['platform'],
				'train'            => $trip['train'],
				'category'         => $trip['category'],
				'line'             => isset( $trip['line'] ) ? $trip['line'] : '',
				'number'           => $trip['number'],
				'filter'           => $trip['filter'],
				'destination'      => ( 'arrivals' === $mode ) ? $trip['origin'] : $trip['destination'],
				'via'              => $trip['via'],
				'messages'         => isset( $trip['messages'] ) ? $trip['messages'] : array(),
			);

			if ( count( $rows ) >= $limit ) {
				break;
			}
		}

		return $rows;
	}

	/**
	 * Build demo direct connections.
	 *
	 * @param array<string,string> $from_station Origin.
	 * @param array<string,string> $to_station  Destination.
	 * @param DateTimeImmutable    $from        Start time.
	 * @param int                  $limit       Max rows.
	 * @return array<int, array<string,mixed>>
	 */
	public static function connections( array $from_station, array $to_station, DateTimeImmutable $from, $limit ) {
		$rows     = array();
		$duration = self::duration_minutes( $from_station['name'], $to_station['name'] );
		$samples  = array(
			array( 'train' => 'ICE 703', 'category' => 'ICE', 'number' => '703', 'platform' => '12', 'delay' => 4, 'filter' => 'F' ),
			array( 'train' => 'ICE 1095', 'category' => 'ICE', 'number' => '1095', 'platform' => '14', 'delay' => 0, 'filter' => 'F' ),
			array( 'train' => 'IC 2027', 'category' => 'IC', 'number' => '2027', 'platform' => '11', 'delay' => 11, 'filter' => 'F' ),
			array( 'train' => 'RE 1', 'category' => 'RE', 'number' => '1', 'platform' => '3', 'delay' => 0, 'filter' => 'N' ),
			array( 'train' => 'ICE 705', 'category' => 'ICE', 'number' => '705', 'platform' => '13', 'delay' => 0, 'cancelled' => true, 'filter' => 'F', 'messages' => array( 'Zug fällt aus' ) ),
		);

		foreach ( $samples as $index => $sample ) {
			$planned_dep = $from->modify( '+' . ( 12 + ( $index * 28 ) ) . ' minutes' );
			$delay       = (int) $sample['delay'];
			$actual_dep  = $planned_dep->modify( '+' . $delay . ' minutes' );
			$arrival     = $actual_dep->modify( '+' . $duration . ' minutes' );

			$rows[] = array(
				'id'               => 'demo-conn-' . $index,
				'sort'             => $actual_dep->format( 'Y-m-d H:i' ),
				'date'             => $actual_dep->format( 'Y-m-d' ),
				'planned'          => $planned_dep->format( 'H:i' ),
				'actual'           => $actual_dep->format( 'H:i' ),
				'delay'            => $delay,
				'cancelled'        => ! empty( $sample['cancelled'] ),
				'platform'         => $sample['platform'],
				'planned_platform' => $sample['platform'],
				'platform_changed' => false,
				'train'            => $sample['train'],
				'category'         => $sample['category'],
				'line'             => '',
				'number'           => $sample['number'],
				'filter'           => $sample['filter'],
				'destination'      => $to_station['name'],
				'via'              => '',
				'messages'         => isset( $sample['messages'] ) ? $sample['messages'] : array(),
				'arrival'          => $arrival->format( 'H:i' ),
				'arrival_date'     => $arrival->format( 'Y-m-d' ),
				'duration'         => sprintf( '%d:%02d', intdiv( $duration, 60 ), $duration % 60 ),
				'transfers'        => 0,
			);

			if ( count( $rows ) >= $limit ) {
				break;
			}
		}

		return $rows;
	}

	/**
	 * Sample trips for a station board.
	 *
	 * @param string $station_name Station name.
	 * @return array<int, array<string,mixed>>
	 */
	private static function trips_for_station( $station_name ) {
		return array(
			array(
				'train'       => 'ICE 703',
				'category'    => 'ICE',
				'number'      => '703',
				'filter'      => 'F',
				'platform'    => '12',
				'delay'       => 6,
				'origin'      => 'München Hbf',
				'destination' => 'Hamburg-Altona',
				'via'         => 'Berlin-Spandau, Hamburg Hbf',
				'messages'    => array( 'Verspätung eines vorausfahrenden Zuges' ),
			),
			array(
				'train'       => 'S 7',
				'category'    => 'S',
				'number'      => '7',
				'line'        => '7',
				'filter'      => 'S',
				'platform'    => '15',
				'delay'       => 0,
				'origin'      => 'Ahrensfelde',
				'destination' => 'Potsdam Hbf',
				'via'         => 'Friedrichstraße, Zoologischer Garten',
			),
			array(
				'train'            => 'RE 1',
				'category'         => 'RE',
				'number'           => '1',
				'filter'           => 'N',
				'platform'         => '4',
				'planned_platform' => '3',
				'delay'            => 2,
				'origin'           => 'Magdeburg Hbf',
				'destination'      => 'Frankfurt (Oder)',
				'via'              => 'Berlin Ostbahnhof, Erkner',
				'messages'         => array( 'Gleiswechsel' ),
			),
			array(
				'train'       => 'ICE 1095',
				'category'    => 'ICE',
				'number'      => '1095',
				'filter'      => 'F',
				'platform'    => '14',
				'delay'       => 0,
				'origin'      => 'Berlin Hbf',
				'destination' => 'München Hbf',
				'via'         => 'Halle (Saale) Hbf, Nürnberg Hbf',
			),
			array(
				'train'       => 'IC 2027',
				'category'    => 'IC',
				'number'      => '2027',
				'filter'      => 'F',
				'platform'    => '11',
				'delay'       => 14,
				'origin'      => 'Norddeich Mole',
				'destination' => 'Köln Hbf',
				'via'         => 'Hannover Hbf, Dortmund Hbf',
			),
			array(
				'train'       => 'RB 14',
				'category'    => 'RB',
				'number'      => '14',
				'filter'      => 'N',
				'platform'    => '2',
				'delay'       => 0,
				'cancelled'   => true,
				'origin'      => 'Nauen',
				'destination' => 'BER Airport',
				'via'         => 'Berlin Alexanderplatz',
				'messages'    => array( 'Zug fällt aus' ),
			),
			array(
				'train'       => 'ICE 557',
				'category'    => 'ICE',
				'number'      => '557',
				'filter'      => 'F',
				'platform'    => '13',
				'delay'       => 0,
				'origin'      => $station_name,
				'destination' => 'Köln Hbf',
				'via'         => 'Hannover Hbf, Düsseldorf Hbf',
			),
			array(
				'train'       => 'FLX 10',
				'category'    => 'FLX',
				'number'      => '10',
				'filter'      => 'F',
				'platform'    => '9',
				'delay'       => 3,
				'origin'      => 'Stuttgart Hbf',
				'destination' => 'Berlin Hbf',
				'via'         => 'Frankfurt(Main)Hbf, Halle (Saale) Hbf',
			),
		);
	}

	/**
	 * Rough demo duration between two stations.
	 *
	 * @param string $from Origin name.
	 * @param string $to   Destination name.
	 * @return int Minutes.
	 */
	private static function duration_minutes( $from, $to ) {
		$key = DBF_Timetable::normalize_station( $from ) . '-' . DBF_Timetable::normalize_station( $to );
		$map = array(
			'berlinhbf-hamburghbf'         => 106,
			'hamburghbf-berlinhbf'         => 108,
			'berlinhbf-muenchenhbf'        => 238,
			'muenchenhbf-berlinhbf'        => 242,
			'berlinhbf-frankfurtmainhbf'   => 232,
			'frankfurtmainhbf-berlinhbf'   => 228,
			'koelnhbf-berlinhbf'           => 256,
			'berlinhbf-koelnhbf'           => 258,
			'hamburghbf-frankfurtmainhbf'  => 214,
		);

		if ( isset( $map[ $key ] ) ) {
			return $map[ $key ];
		}

		return 95 + ( abs( crc32( $key ) ) % 80 );
	}
}
