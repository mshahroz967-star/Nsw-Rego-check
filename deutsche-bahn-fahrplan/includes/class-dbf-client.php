<?php
/**
 * HTTP client for the official Deutsche Bahn Timetables API.
 *
 * @package Deutsche_Bahn_Fahrplan
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Timetables API client.
 */
class DBF_Client {

	const BASE_URL = 'https://apis.deutschebahn.com/db-api-marketplace/apis/timetables/v1';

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
	 * Search stations by name, EVA number, or DS100 code.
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

		$cache_key = 'dbf_st_' . md5( strtolower( $query ) );
		$cached    = get_transient( $cache_key );
		if ( is_array( $cached ) ) {
			return $cached;
		}

		$stations = $this->request_stations( $query );
		if ( ! $stations && DBF_Timetable::fold_umlauts( $query ) !== $query ) {
			$stations = $this->request_stations( DBF_Timetable::fold_umlauts( $query ) );
		}

		set_transient( $cache_key, $stations, DAY_IN_SECONDS );
		return $stations;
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
	 * Load planned timetable slices for a station and time window.
	 *
	 * @param string            $eva   EVA number.
	 * @param DateTimeImmutable $from  Window start.
	 * @param DateTimeImmutable $until Window end.
	 * @return array<int, array<string,mixed>>
	 * @throws RuntimeException When a request fails.
	 */
	public function fetch_plans( $eva, DateTimeImmutable $from, DateTimeImmutable $until ) {
		$plans  = array();
		$cursor = $from->setTime( (int) $from->format( 'H' ), 0 );
		$end    = $until->setTime( (int) $until->format( 'H' ), 0 );

		while ( $cursor <= $end ) {
			$date = $cursor->format( 'ymd' );
			$hour = $cursor->format( 'H' );
			$path = sprintf( '/plan/%s/%s/%s', rawurlencode( $eva ), rawurlencode( $date ), rawurlencode( $hour ) );
			$xml  = $this->request( $path, 6 * HOUR_IN_SECONDS, 'dbf_pl_' . md5( $path ) );
			$plans[] = DBF_Timetable::parse_timetable( $xml );
			$cursor  = $cursor->modify( '+1 hour' );
		}

		return $plans;
	}

	/**
	 * Load all currently known changes for a station.
	 *
	 * @param string $eva EVA number.
	 * @return array<string,mixed>
	 * @throws RuntimeException When a request fails.
	 */
	public function fetch_changes( $eva ) {
		$path = '/fchg/' . rawurlencode( $eva );
		$xml  = $this->request( $path, 30, 'dbf_ch_' . md5( $path ) );
		return DBF_Timetable::parse_timetable( $xml );
	}

	/**
	 * Perform a station search request.
	 *
	 * @param string $query Search text.
	 * @return array<int, array<string,string>>
	 * @throws RuntimeException When the API request fails.
	 */
	private function request_stations( $query ) {
		$path = '/station/' . rawurlencode( $query );
		$xml  = $this->request( $path, DAY_IN_SECONDS, 'dbf_sx_' . md5( $path ) );
		return DBF_Timetable::parse_stations( $xml );
	}

	/**
	 * GET an API resource, with transient caching.
	 *
	 * @param string $path       Path beginning with /.
	 * @param int    $ttl        Cache lifetime in seconds.
	 * @param string $cache_key  Transient key.
	 * @return string XML body.
	 * @throws RuntimeException When the API request fails.
	 */
	private function request( $path, $ttl, $cache_key ) {
		$cached = get_transient( $cache_key );
		if ( is_string( $cached ) && '' !== $cached ) {
			return $cached;
		}

		if ( ! $this->has_credentials() ) {
			throw new RuntimeException( 'Bitte Client-ID und API-Key der DB Timetables API in den Plugin-Einstellungen hinterlegen.' );
		}

		$response = wp_remote_get(
			self::BASE_URL . $path,
			array(
				'timeout' => 15,
				'headers' => array(
					'Accept'       => 'application/xml',
					'DB-Client-Id' => $this->client_id(),
					'DB-Api-Key'   => $this->api_key(),
					'User-Agent'   => 'DeutscheBahnFahrplanWP/1.0; ' . home_url( '/' ),
				),
			)
		);

		if ( is_wp_error( $response ) ) {
			throw new RuntimeException( 'Die Timetables API ist gerade nicht erreichbar.' );
		}

		$code = (int) wp_remote_retrieve_response_code( $response );
		$body = (string) wp_remote_retrieve_body( $response );

		if ( 401 === $code || 403 === $code ) {
			throw new RuntimeException( 'Die DB API hat die Zugangsdaten abgelehnt. Bitte Client-ID, API-Key und das Timetables-Abo prüfen.' );
		}

		if ( 404 === $code ) {
			throw new RuntimeException( 'Für diese Anfrage wurden keine Fahrplandaten gefunden.' );
		}

		if ( $code < 200 || $code >= 300 || '' === trim( $body ) ) {
			throw new RuntimeException( 'Die Timetables API hat einen Fehler zurückgegeben (HTTP ' . $code . ').' );
		}

		set_transient( $cache_key, $body, $ttl );
		return $body;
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
