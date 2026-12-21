<?php
/**
 * HTTP client for the official Deutsche Bahn OpenBoards and StaDa APIs.
 *
 * @package Deutsche_Bahn_Fahrplan
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * OpenBoards and StaDa API client.
 */
class DBF_Client {

	const OPENBOARDS_URL = 'https://apis.deutschebahn.com/db-api-marketplace/apis/open-boards/v1';
	const STADA_URL      = 'https://apis.deutschebahn.com/db-api-marketplace/apis/station-data/v2';
	const STADA_CACHE    = 'dbf_stada_cache';

	/**
	 * Plugin options.
	 *
	 * @var array<string,mixed>
	 */
	private $options;

	/**
	 * Constructor.
	 *
	 * @param array<string,mixed> $options Plugin options.
	 */
	public function __construct( array $options ) {
		$this->options = $options;
	}

	/**
	 * Whether live API credentials are configured.
	 *
	 * @return bool
	 */
	public function has_credentials() {
		return '' !== $this->client_id() && '' !== $this->api_key();
	}

	/**
	 * Search stations by name, EVA number, StaDa id, or DS100 code.
	 *
	 * @param string $query Search text.
	 * @return array<int, array<string,string>>
	 * @throws RuntimeException When the API request fails.
	 */
	public function search_stations( $query ) {
		$query = trim( (string) $query );
		if ( '' === $query ) {
			return array();
		}

		return DBF_StaDa::search( $this->station_catalog(), $query, 8 );
	}

	/**
	 * Resolve the best matching station for a user query.
	 *
	 * @param string $query Station name or EVA number.
	 * @return array<string,string>
	 * @throws RuntimeException When no station matches.
	 */
	public function resolve_station( $query ) {
		$query    = trim( (string) $query );
		$stations = $this->search_stations( $query );
		if ( ! $stations ) {
			throw new RuntimeException( sprintf( 'Bahnhof nicht gefunden: %s', $query ) );
		}

		$wanted = DBF_Timetable::normalize_station( $query );
		foreach ( $stations as $station ) {
			if ( $station['eva'] === $query || DBF_Timetable::normalize_station( $station['name'] ) === $wanted ) {
				return $station;
			}
		}

		return $stations[0];
	}

	/**
	 * Load a departure or arrival board for one station window.
	 *
	 * @param string            $eva   EVA number.
	 * @param string            $mode  departures|arrivals.
	 * @param DateTimeImmutable $from  Window start.
	 * @param DateTimeImmutable $until Window end.
	 * @return array<string, array<string,mixed>>
	 * @throws RuntimeException When a request fails.
	 */
	public function fetch_board( $eva, $mode, DateTimeImmutable $from, DateTimeImmutable $until ) {
		$mode  = ( 'arrivals' === $mode ) ? 'arrivals' : 'departures';
		$until = $this->clamp_window( $from, $until );
		$path  = ( 'arrivals' === $mode ) ? '/arrivals' : '/departures';

		$body = array(
			'stopPlaceOrStation'         => array(
				'evaNumbers'          => array( (string) $eva ),
				'boardConfigurations' => array( 'NONE' ),
			),
			'timeWindow'                 => array(
				'timeStart' => $this->format_api_time( $from ),
				'timeEnd'   => $this->format_api_time( $until ),
			),
			'maxEntriesPerTransportType' => 50,
			'maxViaStops'                => 12,
			'languages'                  => array( 'deu' ),
		);

		$cache_key = 'dbf_ob_' . md5( $path . '|' . $eva . '|' . $body['timeWindow']['timeStart'] . '|' . $body['timeWindow']['timeEnd'] );
		$json      = $this->request_json( self::OPENBOARDS_URL . $path, 'POST', $body, 45, $cache_key, 'OpenBoards' );

		return DBF_OpenBoards::parse_board( $json, $mode );
	}

	/**
	 * Load the StaDa station catalog, refreshing it at most once a day.
	 *
	 * @return array<int, array<string,string>>
	 * @throws RuntimeException When the catalog cannot be loaded.
	 */
	private function station_catalog() {
		$cached = get_option( self::STADA_CACHE, array() );
		if ( $this->catalog_is_fresh( $cached ) ) {
			return $cached['stations'];
		}

		try {
			$stations = $this->download_station_catalog();
			update_option(
				self::STADA_CACHE,
				array(
					'fetched_at' => time(),
					'stations'   => $stations,
				),
				false
			);
			return $stations;
		} catch ( RuntimeException $exception ) {
			if ( is_array( $cached ) && ! empty( $cached['stations'] ) && is_array( $cached['stations'] ) ) {
				return $cached['stations'];
			}
			throw $exception;
		}
	}

	/**
	 * Whether a stored StaDa catalog is still within the daily refresh window.
	 *
	 * @param mixed $cached Stored option.
	 * @return bool
	 */
	private function catalog_is_fresh( $cached ) {
		if ( ! is_array( $cached ) || empty( $cached['stations'] ) || ! is_array( $cached['stations'] ) ) {
			return false;
		}
		$fetched_at = isset( $cached['fetched_at'] ) ? (int) $cached['fetched_at'] : 0;
		return $fetched_at > 0 && ( time() - $fetched_at ) < DAY_IN_SECONDS;
	}

	/**
	 * Download the full StaDa station list.
	 *
	 * @return array<int, array<string,string>>
	 * @throws RuntimeException When a request fails.
	 */
	private function download_station_catalog() {
		$stations = array();
		$offset   = 0;
		$limit    = 10000;
		$total    = 0;

		do {
			$url  = self::STADA_URL . '/stations?offset=' . $offset . '&limit=' . $limit;
			$json = $this->request_json( $url, 'GET', null, 0, '', 'StaDa' );
			$page = DBF_StaDa::parse_stations( $json );
			$data = DBF_StaDa::decode( $json );
			$total = DBF_StaDa::total( $data );
			$stations = array_merge( $stations, $page );
			$offset  += $limit;
		} while ( $page && $total > $offset && $offset < 30000 );

		if ( ! $stations ) {
			throw new RuntimeException( 'Die StaDa API hat keine Bahnhöfe geliefert.' );
		}

		return $stations;
	}

	/**
	 * Keep OpenBoards windows within the allowed eight hours.
	 *
	 * @param DateTimeImmutable $from  Start.
	 * @param DateTimeImmutable $until End.
	 * @return DateTimeImmutable
	 */
	private function clamp_window( DateTimeImmutable $from, DateTimeImmutable $until ) {
		if ( $until <= $from ) {
			return $from->modify( '+30 minutes' );
		}
		$max = $from->modify( '+8 hours' );
		return ( $until > $max ) ? $max : $until;
	}

	/**
	 * Format a timestamp for OpenBoards.
	 *
	 * @param DateTimeImmutable $time Time.
	 * @return string
	 */
	private function format_api_time( DateTimeImmutable $time ) {
		return $time->setTimezone( new DateTimeZone( 'UTC' ) )->format( 'Y-m-d\TH:i:s\Z' );
	}

	/**
	 * Call a DB Marketplace JSON API, with optional transient caching.
	 *
	 * @param string                   $url       Absolute URL.
	 * @param string                   $method    GET|POST.
	 * @param array<string,mixed>|null $body      JSON body for POST.
	 * @param int                      $ttl       Cache lifetime in seconds.
	 * @param string                   $cache_key Transient key.
	 * @param string                   $api_name  API label for errors.
	 * @return string JSON body.
	 * @throws RuntimeException When the API request fails.
	 */
	private function request_json( $url, $method, $body, $ttl, $cache_key, $api_name ) {
		if ( $ttl > 0 && '' !== $cache_key ) {
			$cached = get_transient( $cache_key );
			if ( is_string( $cached ) && '' !== $cached ) {
				return $cached;
			}
		}

		if ( ! $this->has_credentials() ) {
			throw new RuntimeException( 'Bitte Client-ID und API-Key der DB OpenBoards- und StaDa-APIs in den Plugin-Einstellungen hinterlegen.' );
		}

		$args = array(
			'timeout' => 20,
			'headers' => array(
				'Accept'       => 'application/json',
				'DB-Client-Id' => $this->client_id(),
				'DB-Api-Key'   => $this->api_key(),
				'User-Agent'   => 'DeutscheBahnFahrplanWP/1.1; ' . home_url( '/' ),
			),
		);

		if ( 'POST' === $method ) {
			$args['headers']['Content-Type'] = 'application/json';
			$args['body']                    = wp_json_encode( $body );
			$response                        = wp_remote_post( $url, $args );
		} else {
			$response = wp_remote_get( $url, $args );
		}

		if ( is_wp_error( $response ) ) {
			throw new RuntimeException( sprintf( 'Die %s API ist gerade nicht erreichbar.', $api_name ) );
		}

		$code     = (int) wp_remote_retrieve_response_code( $response );
		$payload  = (string) wp_remote_retrieve_body( $response );
		$detail   = $this->error_detail( $payload );

		if ( 401 === $code || 403 === $code ) {
			throw new RuntimeException( sprintf( 'Die DB API hat die Zugangsdaten abgelehnt. Bitte Client-ID, API-Key und die Abos für OpenBoards und StaDa prüfen.%s', $detail ) );
		}

		if ( 404 === $code ) {
			throw new RuntimeException( 'Für diese Anfrage wurden keine Fahrplandaten gefunden.' . $detail );
		}

		if ( 429 === $code ) {
			throw new RuntimeException( sprintf( 'Die %s API hat das Anfragelimit erreicht. Bitte später erneut versuchen.', $api_name ) );
		}

		if ( $code < 200 || $code >= 300 || '' === trim( $payload ) ) {
			throw new RuntimeException( sprintf( 'Die %s API hat einen Fehler zurückgegeben (HTTP %d).%s', $api_name, $code, $detail ) );
		}

		if ( $ttl > 0 && '' !== $cache_key ) {
			set_transient( $cache_key, $payload, $ttl );
		}

		return $payload;
	}

	/**
	 * Extract a short error detail from a Marketplace or OpenBoards error body.
	 *
	 * @param string $payload Response body.
	 * @return string
	 */
	private function error_detail( $payload ) {
		$data = json_decode( (string) $payload, true );
		if ( ! is_array( $data ) ) {
			return '';
		}

		$parts = array();
		foreach ( array( 'title', 'detail', 'moreInformation', 'httpMessage' ) as $key ) {
			if ( ! empty( $data[ $key ] ) && is_string( $data[ $key ] ) ) {
				$parts[] = $data[ $key ];
			}
		}

		if ( ! $parts ) {
			return '';
		}

		return ' (' . implode( ': ', array_unique( $parts ) ) . ')';
	}

	/**
	 * Client id from options.
	 *
	 * @return string
	 */
	private function client_id() {
		return isset( $this->options['client_id'] ) ? trim( (string) $this->options['client_id'] ) : '';
	}

	/**
	 * API key from options.
	 *
	 * @return string
	 */
	private function api_key() {
		return isset( $this->options['api_key'] ) ? trim( (string) $this->options['api_key'] ) : '';
	}
}
