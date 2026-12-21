// Deutsche Bahn Fahrplan. Paste this whole file into Insert PHP Code Snippet.
// Do not add PHP open or close tags. The plugin adds those itself.
//
// 1. XYZ PHP Code, then Add New PHP Code Snippet
// 2. Tracking name: db-fahrplan
// 3. Paste this code and click Create
// 4. Put the shortcode into a post or page: [xyz-ips snippet="db-fahrplan"]
//
// Leave Client ID and API Key empty to show demo data.
// For live times, paste the keys from the same DB Marketplace app
// that is subscribed to OpenBoards and StaDa. Do not put the keys in the post.

$DBF_SNIP_CLIENT_ID = '';
$DBF_SNIP_API_KEY   = '';
$DBF_SNIP_FROM      = 'Berlin Hbf';
$DBF_SNIP_TO        = 'Hamburg Hbf';
$DBF_SNIP_STATION   = 'Berlin Hbf';
$DBF_SNIP_LIMIT     = 8;

if ( ! function_exists( 'dbf_snip_h' ) ) {
	function dbf_snip_h( $value ) {
		return htmlspecialchars( (string) $value, ENT_QUOTES, 'UTF-8' );
	}

	function dbf_snip_get( $key, $default = '' ) {
		if ( ! isset( $_GET[ $key ] ) ) {
			return $default;
		}
		$value = wp_unslash( $_GET[ $key ] );
		return is_string( $value ) ? trim( sanitize_text_field( $value ) ) : $default;
	}

	function dbf_snip_tz() {
		return new DateTimeZone( 'Europe/Berlin' );
	}

	function dbf_snip_norm( $name ) {
		$name = function_exists( 'mb_strtolower' ) ? mb_strtolower( trim( (string) $name ), 'UTF-8' ) : strtolower( trim( (string) $name ) );
		$name = strtr(
			$name,
			array(
				'ä'            => 'ae',
				'ö'            => 'oe',
				'ü'            => 'ue',
				'ß'            => 'ss',
				'hauptbahnhof' => 'hbf',
				'(main)'       => '',
			)
		);
		$name = preg_replace( '/[^a-z0-9]+/', '', $name );
		return is_string( $name ) ? $name : '';
	}

	function dbf_snip_clock( $time ) {
		return $time instanceof DateTimeImmutable ? $time->format( 'H:i' ) : '';
	}

	function dbf_snip_parse_time( $value ) {
		$value = trim( (string) $value );
		if ( '' === $value ) {
			return null;
		}
		try {
			$parsed = new DateTimeImmutable( $value );
		} catch ( Exception $e ) {
			return null;
		}
		return $parsed->setTimezone( dbf_snip_tz() );
	}

	function dbf_snip_when( $value ) {
		$value = trim( (string) $value );
		if ( '' === $value ) {
			return new DateTimeImmutable( 'now', dbf_snip_tz() );
		}
		$parsed = DateTimeImmutable::createFromFormat( 'Y-m-d\TH:i', $value, dbf_snip_tz() );
		if ( ! $parsed ) {
			$parsed = DateTimeImmutable::createFromFormat( 'Y-m-d H:i', $value, dbf_snip_tz() );
		}
		return $parsed ? $parsed : new DateTimeImmutable( 'now', dbf_snip_tz() );
	}

	function dbf_snip_demo_stations() {
		return array(
			array( 'eva' => '8011160', 'name' => 'Berlin Hbf' ),
			array( 'eva' => '8002549', 'name' => 'Hamburg Hbf' ),
			array( 'eva' => '8000105', 'name' => 'Frankfurt(Main)Hbf' ),
			array( 'eva' => '8000207', 'name' => 'Köln Hbf' ),
			array( 'eva' => '8000261', 'name' => 'München Hbf' ),
			array( 'eva' => '8010085', 'name' => 'Dresden Hbf' ),
			array( 'eva' => '8000152', 'name' => 'Hannover Hbf' ),
			array( 'eva' => '8000096', 'name' => 'Stuttgart Hbf' ),
		);
	}

	function dbf_snip_http( $url, $method, $body, $client_id, $api_key ) {
		$args = array(
			'timeout' => 20,
			'headers' => array(
				'Accept'       => 'application/json',
				'DB-Client-Id' => $client_id,
				'DB-Api-Key'   => $api_key,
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
			throw new RuntimeException( 'Die DB API ist gerade nicht erreichbar.' );
		}
		$code = (int) wp_remote_retrieve_response_code( $response );
		$raw  = (string) wp_remote_retrieve_body( $response );
		if ( 401 === $code || 403 === $code ) {
			throw new RuntimeException( 'Die DB API hat Client-ID oder API-Key abgelehnt. OpenBoards- und StaDa-Abo prüfen.' );
		}
		if ( $code < 200 || $code >= 300 ) {
			throw new RuntimeException( 'Die DB API hat einen Fehler zurückgegeben (HTTP ' . $code . ').' );
		}
		$data = json_decode( $raw, true );
		if ( ! is_array( $data ) ) {
			throw new RuntimeException( 'Die DB API lieferte keine gültige JSON-Antwort.' );
		}
		return $data;
	}

	function dbf_snip_catalog( $client_id, $api_key ) {
		$cached = get_transient( 'dbf_snip_stada' );
		if ( is_array( $cached ) && $cached ) {
			return $cached;
		}
		$data = dbf_snip_http(
			'https://apis.deutschebahn.com/db-api-marketplace/apis/station-data/v2/stations?limit=10000',
			'GET',
			null,
			$client_id,
			$api_key
		);
		$rows     = isset( $data['result'] ) && is_array( $data['result'] ) ? $data['result'] : array();
		$stations = array();
		foreach ( $rows as $row ) {
			if ( ! is_array( $row ) || empty( $row['name'] ) || empty( $row['evaNumbers'] ) || ! is_array( $row['evaNumbers'] ) ) {
				continue;
			}
			$eva = '';
			foreach ( $row['evaNumbers'] as $item ) {
				if ( ! is_array( $item ) || empty( $item['number'] ) ) {
					continue;
				}
				if ( ! empty( $item['isMain'] ) ) {
					$eva = (string) $item['number'];
					break;
				}
				if ( '' === $eva ) {
					$eva = (string) $item['number'];
				}
			}
			if ( '' !== $eva ) {
				$stations[] = array(
					'eva'  => $eva,
					'name' => (string) $row['name'],
				);
			}
		}
		if ( ! $stations ) {
			throw new RuntimeException( 'Die StaDa API hat keine Bahnhöfe geliefert.' );
		}
		set_transient( 'dbf_snip_stada', $stations, DAY_IN_SECONDS );
		return $stations;
	}

	function dbf_snip_find_station( $query, $live, $client_id, $api_key ) {
		$query = trim( (string) $query );
		if ( '' === $query ) {
			throw new RuntimeException( 'Bitte einen Bahnhof angeben.' );
		}
		$stations = $live ? dbf_snip_catalog( $client_id, $api_key ) : dbf_snip_demo_stations();
		$wanted   = dbf_snip_norm( $query );
		$best     = null;
		$best_len = 9999;
		foreach ( $stations as $station ) {
			$name = dbf_snip_norm( $station['name'] );
			if ( $station['eva'] === $query || $name === $wanted ) {
				return $station;
			}
			if ( '' !== $wanted && false !== strpos( $name, $wanted ) && strlen( $name ) < $best_len ) {
				$best     = $station;
				$best_len = strlen( $name );
			}
		}
		if ( $best ) {
			return $best;
		}
		throw new RuntimeException( 'Bahnhof nicht gefunden: ' . $query );
	}

	function dbf_snip_stop_name( $ref, $names ) {
		if ( ! is_array( $ref ) || empty( $ref['evaNumber'] ) ) {
			return '';
		}
		$eva = (string) $ref['evaNumber'];
		return isset( $names[ $eva ] ) ? $names[ $eva ] : '';
	}

	function dbf_snip_board_request( $eva, $mode, $from, $until, $client_id, $api_key ) {
		$path = ( 'arrivals' === $mode ) ? '/arrivals' : '/departures';
		$body = array(
			'stopPlaceOrStation'         => array(
				'evaNumbers'          => array( (string) $eva ),
				'boardConfigurations' => array( 'NONE' ),
			),
			'timeWindow'                 => array(
				'timeStart' => $from->setTimezone( new DateTimeZone( 'UTC' ) )->format( 'Y-m-d\TH:i:s\Z' ),
				'timeEnd'   => $until->setTimezone( new DateTimeZone( 'UTC' ) )->format( 'Y-m-d\TH:i:s\Z' ),
			),
			'maxEntriesPerTransportType' => 50,
			'maxViaStops'                => 8,
			'languages'                  => array( 'deu' ),
		);
		$cache_key = 'dbf_snip_' . md5( $path . $eva . $body['timeWindow']['timeStart'] . $body['timeWindow']['timeEnd'] );
		$cached    = get_transient( $cache_key );
		if ( is_array( $cached ) ) {
			return $cached;
		}
		$data = dbf_snip_http(
			'https://apis.deutschebahn.com/db-api-marketplace/apis/open-boards/v1' . $path,
			'POST',
			$body,
			$client_id,
			$api_key
		);
		set_transient( $cache_key, $data, 45 );
		return $data;
	}

	function dbf_snip_parse_board( $payload, $mode ) {
		$list_key = ( 'arrivals' === $mode ) ? 'arrivals' : 'departures';
		$entries  = ( isset( $payload[ $list_key ] ) && is_array( $payload[ $list_key ] ) ) ? $payload[ $list_key ] : array();
		$names    = array();
		if ( ! empty( $payload['stopPlaces'] ) && is_array( $payload['stopPlaces'] ) ) {
			foreach ( $payload['stopPlaces'] as $place ) {
				if ( empty( $place['evaNumber'] ) || empty( $place['localizedNames'] ) || ! is_array( $place['localizedNames'] ) ) {
					continue;
				}
				foreach ( $place['localizedNames'] as $label ) {
					if ( ! empty( $label['name'] ) && ( empty( $label['language'] ) || 'deu' === $label['language'] ) ) {
						$names[ (string) $place['evaNumber'] ] = (string) $label['name'];
						break;
					}
				}
			}
		}
		$rows = array();
		foreach ( $entries as $entry ) {
			if ( ! is_array( $entry ) || ! empty( $entry['noPassengerChange'] ) ) {
				continue;
			}
			$planned = dbf_snip_parse_time( isset( $entry['timeSchedule'] ) ? $entry['timeSchedule'] : '' );
			$actual  = dbf_snip_parse_time( isset( $entry['time'] ) ? $entry['time'] : '' );
			if ( ! $actual ) {
				$actual = $planned;
			}
			if ( ! $actual ) {
				continue;
			}
			$transport = ( isset( $entry['transport'] ) && is_array( $entry['transport'] ) ) ? $entry['transport'] : array();
			$info      = ( isset( $entry['journeyInfo'] ) && is_array( $entry['journeyInfo'] ) ) ? $entry['journeyInfo'] : array();
			$line      = ! empty( $transport['line']['name'] ) ? (string) $transport['line']['name'] : '';
			$category  = isset( $transport['category'] ) ? (string) $transport['category'] : '';
			$number    = isset( $transport['journeyNumber'] ) ? (string) $transport['journeyNumber'] : '';
			$via       = array();
			if ( ! empty( $transport['via'] ) && is_array( $transport['via'] ) ) {
				foreach ( $transport['via'] as $stop ) {
					$name = dbf_snip_stop_name( $stop, $names );
					if ( '' !== $name ) {
						$via[] = $name;
					}
				}
			}
			if ( 'arrivals' === $mode ) {
				$place = dbf_snip_stop_name( isset( $info['origin'] ) ? $info['origin'] : null, $names );
			} else {
				$place = dbf_snip_stop_name( isset( $info['destination'] ) ? $info['destination'] : null, $names );
			}
			$planned_platform = ! empty( $entry['platformSchedule']['name'] ) ? (string) $entry['platformSchedule']['name'] : '';
			$platform         = ! empty( $entry['platform']['name'] ) ? (string) $entry['platform']['name'] : $planned_platform;
			$delay            = 0;
			if ( $planned && $actual ) {
				$delay = (int) round( ( $actual->getTimestamp() - $planned->getTimestamp() ) / 60 );
			}
			$cancelled = ! empty( $entry['cancelled'] ) || ! empty( $info['journeyCancelled'] );
			$rows[]    = array(
				'journey'          => isset( $entry['journeyId'] ) ? (string) $entry['journeyId'] : '',
				'sort'             => $actual->format( 'Y-m-d H:i' ),
				'planned'          => dbf_snip_clock( $planned ),
				'actual'           => dbf_snip_clock( $actual ),
				'delay'            => $delay,
				'cancelled'        => $cancelled,
				'platform'         => $platform,
				'platform_changed' => ( '' !== $planned_platform && $platform !== $planned_platform ),
				'train'            => trim( $category . ' ' . ( '' !== $line ? $line : $number ) ),
				'destination'      => $place,
				'via'              => implode( ', ', $via ),
				'arrival'          => '',
				'duration'         => '',
			);
		}
		usort(
			$rows,
			static function ( $a, $b ) {
				return strcmp( $a['sort'], $b['sort'] );
			}
		);
		return $rows;
	}

	function dbf_snip_demo_board( $station, $mode, $when, $limit ) {
		$samples = array(
			array( 'train' => 'ICE 703', 'platform' => '12', 'delay' => 6, 'from' => 'München Hbf', 'to' => 'Hamburg-Altona', 'via' => 'Berlin-Spandau, Hamburg Hbf' ),
			array( 'train' => 'S 7', 'platform' => '15', 'delay' => 0, 'from' => 'Ahrensfelde', 'to' => 'Potsdam Hbf', 'via' => 'Friedrichstraße' ),
			array( 'train' => 'RE 1', 'platform' => '4', 'delay' => 2, 'from' => 'Magdeburg Hbf', 'to' => 'Frankfurt (Oder)', 'via' => 'Berlin Ostbahnhof', 'changed' => true ),
			array( 'train' => 'ICE 1095', 'platform' => '14', 'delay' => 0, 'from' => 'Berlin Hbf', 'to' => 'München Hbf', 'via' => 'Halle (Saale) Hbf' ),
			array( 'train' => 'IC 2027', 'platform' => '11', 'delay' => 14, 'from' => 'Norddeich Mole', 'to' => 'Köln Hbf', 'via' => 'Hannover Hbf' ),
			array( 'train' => 'RB 14', 'platform' => '2', 'delay' => 0, 'from' => 'Nauen', 'to' => 'BER Airport', 'via' => 'Alexanderplatz', 'cancelled' => true ),
		);
		$rows = array();
		foreach ( $samples as $i => $sample ) {
			$planned = $when->modify( '+' . ( 8 + ( $i * 17 ) ) . ' minutes' );
			$delay   = (int) $sample['delay'];
			$actual  = $planned->modify( '+' . $delay . ' minutes' );
			$rows[]  = array(
				'journey'          => 'demo-' . $i,
				'sort'             => $actual->format( 'Y-m-d H:i' ),
				'planned'          => $planned->format( 'H:i' ),
				'actual'           => $actual->format( 'H:i' ),
				'delay'            => $delay,
				'cancelled'        => ! empty( $sample['cancelled'] ),
				'platform'         => $sample['platform'],
				'platform_changed' => ! empty( $sample['changed'] ),
				'train'            => $sample['train'],
				'destination'      => ( 'arrivals' === $mode ) ? $sample['from'] : $sample['to'],
				'via'              => $sample['via'],
				'arrival'          => '',
				'duration'         => '',
			);
			if ( count( $rows ) >= $limit ) {
				break;
			}
		}
		return $rows;
	}

	function dbf_snip_demo_connections( $to_name, $when, $limit ) {
		$samples = array(
			array( 'train' => 'ICE 703', 'platform' => '12', 'delay' => 4 ),
			array( 'train' => 'ICE 1095', 'platform' => '14', 'delay' => 0 ),
			array( 'train' => 'IC 2027', 'platform' => '11', 'delay' => 11 ),
			array( 'train' => 'RE 1', 'platform' => '3', 'delay' => 0 ),
			array( 'train' => 'ICE 705', 'platform' => '13', 'delay' => 0, 'cancelled' => true ),
		);
		$rows = array();
		foreach ( $samples as $i => $sample ) {
			$planned = $when->modify( '+' . ( 12 + ( $i * 28 ) ) . ' minutes' );
			$delay   = (int) $sample['delay'];
			$actual  = $planned->modify( '+' . $delay . ' minutes' );
			$arrive  = $actual->modify( '+106 minutes' );
			$rows[]  = array(
				'journey'          => 'demo-c-' . $i,
				'sort'             => $actual->format( 'Y-m-d H:i' ),
				'planned'          => $planned->format( 'H:i' ),
				'actual'           => $actual->format( 'H:i' ),
				'delay'            => $delay,
				'cancelled'        => ! empty( $sample['cancelled'] ),
				'platform'         => $sample['platform'],
				'platform_changed' => false,
				'train'            => $sample['train'],
				'destination'      => $to_name,
				'via'              => '',
				'arrival'          => $arrive->format( 'H:i' ),
				'duration'         => '1:46',
			);
			if ( count( $rows ) >= $limit ) {
				break;
			}
		}
		return $rows;
	}

	function dbf_snip_connections( $from_eva, $to_eva, $to_name, $when, $limit, $client_id, $api_key ) {
		$until      = $when->modify( '+4 hours' );
		$dest_until = $when->modify( '+7 hours' );
		$deps       = dbf_snip_parse_board( dbf_snip_board_request( $from_eva, 'departures', $when, $until, $client_id, $api_key ), 'departures' );
		$arrs       = dbf_snip_parse_board( dbf_snip_board_request( $to_eva, 'arrivals', $when, $dest_until, $client_id, $api_key ), 'arrivals' );
		$by_journey = array();
		foreach ( $arrs as $arrival ) {
			if ( '' !== $arrival['journey'] ) {
				$by_journey[ $arrival['journey'] ][] = $arrival;
			}
		}
		$rows = array();
		foreach ( $deps as $dep ) {
			$match = null;
			if ( '' !== $dep['journey'] && isset( $by_journey[ $dep['journey'] ] ) ) {
				foreach ( $by_journey[ $dep['journey'] ] as $arrival ) {
					if ( $arrival['sort'] >= $dep['sort'] ) {
						$match = $arrival;
						break;
					}
				}
			}
			$via_hit = ( '' !== $dep['destination'] && dbf_snip_norm( $dep['destination'] ) === dbf_snip_norm( $to_name ) )
				|| ( '' !== $dep['via'] && false !== strpos( dbf_snip_norm( $dep['via'] ), dbf_snip_norm( $to_name ) ) );
			if ( ! $match && ! $via_hit ) {
				continue;
			}
			$row                = $dep;
			$row['destination'] = $to_name;
			if ( $match ) {
				$row['arrival'] = $match['actual'];
				$start          = DateTimeImmutable::createFromFormat( 'Y-m-d H:i', $dep['sort'], dbf_snip_tz() );
				$end            = DateTimeImmutable::createFromFormat( 'Y-m-d H:i', $match['sort'], dbf_snip_tz() );
				if ( $start && $end ) {
					$mins            = (int) round( ( $end->getTimestamp() - $start->getTimestamp() ) / 60 );
					$row['duration'] = sprintf( '%d:%02d', intdiv( max( 0, $mins ), 60 ), max( 0, $mins ) % 60 );
				}
			}
			$rows[] = $row;
			if ( count( $rows ) >= $limit ) {
				break;
			}
		}
		return $rows;
	}

	function dbf_snip_time_cell( $row ) {
		$html = dbf_snip_h( $row['planned'] );
		if ( ! empty( $row['cancelled'] ) ) {
			$html .= ' <span class="dbf-snip__bad">Ausfall</span>';
		} elseif ( ! empty( $row['delay'] ) ) {
			$html .= '<br><strong>' . dbf_snip_h( $row['actual'] ) . '</strong> <span class="dbf-snip__bad">+' . (int) $row['delay'] . '</span>';
		} else {
			$html = '<strong>' . dbf_snip_h( $row['actual'] ) . '</strong>';
		}
		return $html;
	}

	function dbf_snip_render( $client_id, $api_key, $default_from, $default_to, $default_station, $limit ) {
		$client_id = trim( (string) $client_id );
		$api_key   = trim( (string) $api_key );
		$live      = ( '' !== $client_id && '' !== $api_key );
		$limit     = max( 1, min( 20, (int) $limit ) );
		$mode      = dbf_snip_get( 'dbf_mode', 'connections' );
		if ( ! in_array( $mode, array( 'connections', 'departures', 'arrivals' ), true ) ) {
			$mode = 'connections';
		}
		$from_q    = dbf_snip_get( 'dbf_from', $default_from );
		$to_q      = dbf_snip_get( 'dbf_to', $default_to );
		$station_q = dbf_snip_get( 'dbf_station', $default_station );
		$when      = dbf_snip_when( dbf_snip_get( 'dbf_time', '' ) );
		$action    = strtok( isset( $_SERVER['REQUEST_URI'] ) ? (string) $_SERVER['REQUEST_URI'] : '', '?' );
		$error     = '';
		$rows      = array();
		$heading   = '';
		$bahn      = 'https://www.bahn.de/';

		try {
			if ( 'connections' === $mode ) {
				$from = dbf_snip_find_station( $from_q, $live, $client_id, $api_key );
				$to   = dbf_snip_find_station( $to_q, $live, $client_id, $api_key );
				if ( $from['eva'] === $to['eva'] ) {
					throw new RuntimeException( 'Start und Ziel müssen unterschiedlich sein.' );
				}
				$heading = $from['name'] . ' → ' . $to['name'];
				$rows    = $live
					? dbf_snip_connections( $from['eva'], $to['eva'], $to['name'], $when, $limit, $client_id, $api_key )
					: dbf_snip_demo_connections( $to['name'], $when, $limit );
				$bahn    = 'https://www.bahn.de/buchung/fahrplan/suche#sts=true&so=' . rawurlencode( $from['name'] ) . '&zo=' . rawurlencode( $to['name'] );
			} else {
				$station = dbf_snip_find_station( $station_q, $live, $client_id, $api_key );
				$heading = ( ( 'arrivals' === $mode ) ? 'Ankünfte in ' : 'Abfahrten in ' ) . $station['name'];
				if ( $live ) {
					$until = $when->modify( '+3 hours' );
					$rows  = array_slice( dbf_snip_parse_board( dbf_snip_board_request( $station['eva'], $mode, $when, $until, $client_id, $api_key ), $mode ), 0, $limit );
				} else {
					$rows = dbf_snip_demo_board( $station, $mode, $when, $limit );
				}
				$bahn = 'https://www.bahn.de/buchung/fahrplan/suche#sts=true&so=' . rawurlencode( $station['name'] );
			}
		} catch ( Exception $e ) {
			$error = $e->getMessage();
		}

		echo '<style>
.dbf-snip{max-width:860px;margin:1rem 0;border:1px solid #e4e4e4;border-radius:12px;overflow:hidden;font-family:inherit;background:#fff}
.dbf-snip__head{background:#1a1a1a;color:#fff;padding:14px 16px}
.dbf-snip__head strong{display:block;font-size:1.25rem}
.dbf-snip__tabs,.dbf-snip__form{display:flex;flex-wrap:wrap;gap:8px;padding:12px 16px;background:#f6f6f6}
.dbf-snip__tabs{flex-wrap:nowrap}
.dbf-snip__tabs a{flex:1 1 0;text-align:center;padding:6px 8px;border-radius:999px;text-decoration:none;color:#444;font-weight:600}
.dbf-snip__tabs a.is-active{background:#ec0016;color:#fff}
.dbf-snip__form label{display:flex;flex-direction:column;gap:4px;flex:1 1 160px;font-size:.85rem}
.dbf-snip__form input{padding:8px;border:1px solid #ccc;border-radius:8px}
.dbf-snip__form button{align-self:flex-end;background:#ec0016;color:#fff;border:0;border-radius:8px;padding:9px 16px;font-weight:700;cursor:pointer}
.dbf-snip table{width:100%;border-collapse:collapse}
.dbf-snip th,.dbf-snip td{padding:10px 8px;border-bottom:1px solid #eee;text-align:left;vertical-align:top}
.dbf-snip th{font-size:.75rem;text-transform:uppercase;color:#666}
.dbf-snip__bad{color:#ec0016;font-weight:700}
.dbf-snip__note,.dbf-snip__error{padding:12px 16px}
.dbf-snip__error{color:#ec0016}
.dbf-snip__via{color:#666;font-size:.85rem}
@media (max-width:640px){.dbf-snip table,.dbf-snip thead,.dbf-snip tbody,.dbf-snip tr,.dbf-snip td{display:block;width:100%}.dbf-snip thead{display:none}.dbf-snip tr{padding:8px 12px;border-bottom:1px solid #eee}.dbf-snip td{border:0;padding:2px 0}.dbf-snip td::before{content:attr(data-label);display:block;font-size:.72rem;font-weight:700;letter-spacing:.04em;text-transform:uppercase;color:#666}}
</style>';

		echo '<div class="dbf-snip">';
		echo '<div class="dbf-snip__head"><span>Fahrplan</span><strong>' . dbf_snip_h( 'connections' === $mode ? 'Zugverbindungen' : ( 'arrivals' === $mode ? 'Ankünfte' : 'Abfahrten' ) ) . '</strong></div>';
		echo '<div class="dbf-snip__tabs">';
		foreach ( array( 'connections' => 'Verbindung', 'departures' => 'Abfahrt', 'arrivals' => 'Ankunft' ) as $key => $label ) {
			$url = esc_url( add_query_arg( 'dbf_mode', $key, $action ) );
			echo '<a class="' . ( $mode === $key ? 'is-active' : '' ) . '" href="' . $url . '">' . dbf_snip_h( $label ) . '</a>';
		}
		echo '</div>';
		echo '<form class="dbf-snip__form" method="get" action="' . esc_url( $action ) . '">';
		echo '<input type="hidden" name="dbf_mode" value="' . dbf_snip_h( $mode ) . '">';
		if ( 'connections' === $mode ) {
			echo '<label>Von<input name="dbf_from" value="' . dbf_snip_h( $from_q ) . '"></label>';
			echo '<label>Nach<input name="dbf_to" value="' . dbf_snip_h( $to_q ) . '"></label>';
		} else {
			echo '<label>Bahnhof<input name="dbf_station" value="' . dbf_snip_h( $station_q ) . '"></label>';
		}
		echo '<label>Datum / Uhrzeit<input type="datetime-local" name="dbf_time" value="' . dbf_snip_h( $when->format( 'Y-m-d\TH:i' ) ) . '"></label>';
		echo '<button type="submit">Suchen</button></form>';

		if ( '' !== $error ) {
			echo '<p class="dbf-snip__error">' . dbf_snip_h( $error ) . '</p>';
		} else {
			echo '<p class="dbf-snip__note"><strong>' . dbf_snip_h( $heading ) . '</strong> · <a href="' . esc_url( $bahn ) . '" target="_blank" rel="noopener noreferrer">Auf bahn.de öffnen</a></p>';
			if ( ! $rows ) {
				echo '<p class="dbf-snip__note">Keine Züge in diesem Zeitraum gefunden.</p>';
			} else {
				echo '<table><thead><tr><th>Zeit</th>';
				if ( 'connections' === $mode ) {
					echo '<th>Ankunft</th><th>Dauer</th>';
				}
				echo '<th>Zug</th><th>Ziel / Von</th><th>Gleis</th></tr></thead><tbody>';
				foreach ( $rows as $row ) {
					echo '<tr><td data-label="Zeit">' . dbf_snip_time_cell( $row ) . '</td>';
					if ( 'connections' === $mode ) {
						echo '<td data-label="Ankunft">' . dbf_snip_h( $row['arrival'] ) . '</td><td data-label="Dauer">' . dbf_snip_h( $row['duration'] ) . '</td>';
					}
					echo '<td data-label="Zug"><strong>' . dbf_snip_h( $row['train'] ) . '</strong></td>';
					echo '<td data-label="Ziel / Von">' . dbf_snip_h( $row['destination'] );
					if ( '' !== $row['via'] ) {
						echo '<div class="dbf-snip__via">Über ' . dbf_snip_h( $row['via'] ) . '</div>';
					}
					echo '</td><td data-label="Gleis">' . dbf_snip_h( $row['platform'] );
					if ( ! empty( $row['platform_changed'] ) ) {
						echo ' <span class="dbf-snip__bad">Gleiswechsel</span>';
					}
					echo '</td></tr>';
				}
				echo '</tbody></table>';
			}
		}

		echo '<p class="dbf-snip__note">' . ( $live ? 'Quelle: Deutsche Bahn AG, OpenBoards und StaDa.' : 'Demo-Daten. Für Live-Zeiten Client-ID und API-Key im Snippet eintragen.' ) . ' Umstiege und Tickets auf <a href="https://www.bahn.de/" target="_blank" rel="noopener noreferrer">bahn.de</a>.</p>';
		echo '</div>';
	}
}

if ( ! defined( 'DBF_SNIPPET_TEST' ) ) {
	dbf_snip_render( $DBF_SNIP_CLIENT_ID, $DBF_SNIP_API_KEY, $DBF_SNIP_FROM, $DBF_SNIP_TO, $DBF_SNIP_STATION, $DBF_SNIP_LIMIT );
}
