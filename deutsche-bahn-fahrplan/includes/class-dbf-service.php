<?php
/**
 * High-level Fahrplan queries for boards and direct connections.
 *
 * @package Deutsche_Bahn_Fahrplan
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Fahrplan service.
 */
class DBF_Service {

	/**
	 * Plugin options.
	 *
	 * @var array<string,mixed>
	 */
	private $options;

	/**
	 * API client.
	 *
	 * @var DBF_Client
	 */
	private $client;

	/**
	 * Constructor.
	 *
	 * @param array<string,mixed> $options Plugin options.
	 */
	public function __construct( array $options ) {
		$this->options = $options;
		$this->client  = new DBF_Client( $options );
	}

	/**
	 * Whether demo data should be used.
	 *
	 * @return bool
	 */
	public function uses_demo() {
		if ( ! empty( $this->options['force_demo'] ) ) {
			return true;
		}
		return ! $this->client->has_credentials();
	}

	/**
	 * Search stations.
	 *
	 * @param string $query Search text.
	 * @return array<string,mixed>
	 * @throws RuntimeException When lookup fails.
	 */
	public function stations( $query ) {
		$stations = $this->uses_demo()
			? DBF_Demo::search_stations( $query )
			: $this->client->search_stations( $query );

		return array(
			'demo'     => $this->uses_demo(),
			'stations' => array_slice( $stations, 0, 8 ),
		);
	}

	/**
	 * Load a departure or arrival board.
	 *
	 * @param string $station_query Station name or EVA.
	 * @param string $mode          departures|arrivals.
	 * @param string $datetime      Local datetime string.
	 * @param int    $limit         Max rows.
	 * @return array<string,mixed>
	 * @throws RuntimeException When the query fails.
	 */
	public function board( $station_query, $mode, $datetime, $limit ) {
		$mode    = ( 'arrivals' === $mode ) ? 'arrivals' : 'departures';
		$limit   = $this->clamp_limit( $limit );
		$when    = $this->parse_datetime( $datetime );
		$station = $this->resolve_station( $station_query );
		$until   = $when->modify( '+3 hours' );

		if ( $this->uses_demo() ) {
			$items = DBF_Demo::board( $station, $mode, $when, $limit );
		} else {
			$stops = $this->load_stops( $station['eva'], $when, $until );
			$items = DBF_Timetable::board_rows( $stops, $mode, $when, $until, $limit );
		}

		return array(
			'demo'     => $this->uses_demo(),
			'mode'     => $mode,
			'station'  => $station,
			'datetime' => $when->format( 'Y-m-d H:i' ),
			'items'    => $items,
			'bahn_url' => $this->bahn_station_url( $station['name'] ),
			'source'   => $this->source_label(),
		);
	}

	/**
	 * Search direct connections between two stations.
	 *
	 * @param string $from_query Origin.
	 * @param string $to_query   Destination.
	 * @param string $datetime   Local datetime.
	 * @param int    $limit      Max rows.
	 * @return array<string,mixed>
	 * @throws RuntimeException When the query fails.
	 */
	public function connections( $from_query, $to_query, $datetime, $limit ) {
		$limit = $this->clamp_limit( $limit );
		$when  = $this->parse_datetime( $datetime );
		$from  = $this->resolve_station( $from_query );
		$to    = $this->resolve_station( $to_query );

		if ( $from['eva'] === $to['eva'] ) {
			throw new RuntimeException( 'Start und Ziel müssen unterschiedlich sein.' );
		}

		$until = $when->modify( '+4 hours' );

		if ( $this->uses_demo() ) {
			$items = DBF_Demo::connections( $from, $to, $when, $limit );
		} else {
			$origin_stops = $this->load_stops( $from['eva'], $when, $until );
			$dest_until   = $until->modify( '+6 hours' );
			$dest_stops   = $this->load_stops( $to['eva'], $when, $dest_until );
			$items        = DBF_Timetable::connection_rows( $origin_stops, $dest_stops, $to['name'], $when, $until, $limit );
		}

		return array(
			'demo'     => $this->uses_demo(),
			'mode'     => 'connections',
			'from'     => $from,
			'to'       => $to,
			'datetime' => $when->format( 'Y-m-d H:i' ),
			'items'    => $items,
			'bahn_url' => $this->bahn_search_url( $from, $to, $when ),
			'source'   => $this->source_label(),
			'note'     => 'Angezeigt werden Direktverbindungen aus den amtlichen Bahnhofstafeln. Umsteigeverbindungen und Tickets gibt es auf bahn.de.',
		);
	}

	/**
	 * Resolve a station through live or demo lookup.
	 *
	 * @param string $query Station query.
	 * @return array<string,string>
	 * @throws RuntimeException When lookup fails.
	 */
	private function resolve_station( $query ) {
		$query = trim( (string) $query );
		if ( '' === $query ) {
			throw new RuntimeException( 'Bitte einen Bahnhof angeben.' );
		}

		return $this->uses_demo()
			? DBF_Demo::resolve_station( $query )
			: $this->client->resolve_station( $query );
	}

	/**
	 * Load merged stops for a station window.
	 *
	 * @param string            $eva   EVA number.
	 * @param DateTimeImmutable $from  Start.
	 * @param DateTimeImmutable $until End.
	 * @return array<string, array<string,mixed>>
	 * @throws RuntimeException When the API fails.
	 */
	private function load_stops( $eva, DateTimeImmutable $from, DateTimeImmutable $until ) {
		$plans   = $this->client->fetch_plans( $eva, $from, $until );
		$changes = null;

		try {
			$changes = $this->client->fetch_changes( $eva );
		} catch ( RuntimeException $exception ) {
			$changes = null;
		}

		return DBF_Timetable::merge_stops( $plans, $changes );
	}

	/**
	 * Parse a local datetime, defaulting to now in Europe/Berlin.
	 *
	 * @param string $datetime Datetime string.
	 * @return DateTimeImmutable
	 */
	private function parse_datetime( $datetime ) {
		$timezone = DBF_Timetable::timezone();
		$datetime = trim( (string) $datetime );

		if ( '' === $datetime ) {
			return new DateTimeImmutable( 'now', $timezone );
		}

		$parsed = DateTimeImmutable::createFromFormat( 'Y-m-d\TH:i', $datetime, $timezone );
		if ( ! $parsed ) {
			$parsed = DateTimeImmutable::createFromFormat( 'Y-m-d H:i', $datetime, $timezone );
		}
		if ( ! $parsed ) {
			throw new RuntimeException( 'Bitte Datum und Uhrzeit im gültigen Format angeben.' );
		}

		return $parsed;
	}

	/**
	 * Clamp result size.
	 *
	 * @param int $limit Requested limit.
	 * @return int
	 */
	private function clamp_limit( $limit ) {
		$limit = (int) $limit;
		if ( $limit < 1 ) {
			$limit = isset( $this->options['default_limit'] ) ? (int) $this->options['default_limit'] : 8;
		}
		return max( 1, min( 20, $limit ) );
	}

	/**
	 * Build a bahn.de journey search URL.
	 *
	 * @param array<string,string> $from Origin.
	 * @param array<string,string> $to   Destination.
	 * @param DateTimeImmutable    $when Search time.
	 * @return string
	 */
	private function bahn_search_url( array $from, array $to, DateTimeImmutable $when ) {
		$parts = array(
			'sts=true',
			'so=' . rawurlencode( $from['name'] ),
			'zo=' . rawurlencode( $to['name'] ),
			'kl=2',
			'soid=' . rawurlencode( 'A=1@O=' . $from['name'] . '@L=' . $from['eva'] . '@' ),
			'zoid=' . rawurlencode( 'A=1@O=' . $to['name'] . '@L=' . $to['eva'] . '@' ),
			'sot=ST',
			'zot=ST',
			'soei=' . rawurlencode( $from['eva'] ),
			'zoei=' . rawurlencode( $to['eva'] ),
			'hd=' . $when->format( 'Y-m-d\TH:i:s' ),
			'hza=D',
		);

		return 'https://www.bahn.de/buchung/fahrplan/suche#' . implode( '&', $parts );
	}

	/**
	 * Link to the official station page on bahn.de.
	 *
	 * @param string $station_name Station name.
	 * @return string
	 */
	private function bahn_station_url( $station_name ) {
		return 'https://www.bahn.de/buchung/fahrplan/suche#sts=true&so=' . rawurlencode( $station_name ) . '&soid=' . rawurlencode( 'O=' . $station_name );
	}

	/**
	 * Source label for the UI.
	 *
	 * @return string
	 */
	private function source_label() {
		if ( $this->uses_demo() ) {
			return 'Demo-Daten. Für Live-Zeiten bitte die DB Timetables API hinterlegen.';
		}
		return 'Quelle: Deutsche Bahn AG, Timetables API (CC BY 4.0)';
	}
}
