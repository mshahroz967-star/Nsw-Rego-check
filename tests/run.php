<?php
/**
 * Parser tests that run without WordPress.
 *
 * @package Deutsche_Bahn_Fahrplan
 */

define( 'DBF_TESTING', true );

require_once dirname( __DIR__ ) . '/deutsche-bahn-fahrplan/includes/class-dbf-timetable.php';
require_once dirname( __DIR__ ) . '/deutsche-bahn-fahrplan/includes/class-dbf-stada.php';
require_once dirname( __DIR__ ) . '/deutsche-bahn-fahrplan/includes/class-dbf-openboards.php';
require_once dirname( __DIR__ ) . '/deutsche-bahn-fahrplan/includes/class-dbf-demo.php';

$failures = 0;

/**
 * Assert helper.
 *
 * @param bool   $condition Condition.
 * @param string $message   Failure message.
 * @return void
 */
function dbf_assert( $condition, $message ) {
	global $failures;
	if ( $condition ) {
		echo "PASS  {$message}\n";
		return;
	}
	$failures++;
	echo "FAIL  {$message}\n";
}

$plan_xml    = file_get_contents( __DIR__ . '/fixtures/plan-berlin.xml' );
$change_xml  = file_get_contents( __DIR__ . '/fixtures/fchg-berlin.xml' );
$hamburg_xml = file_get_contents( __DIR__ . '/fixtures/plan-hamburg.xml' );
$station_xml = file_get_contents( __DIR__ . '/fixtures/stations.xml' );

$plan     = DBF_Timetable::parse_timetable( $plan_xml );
$changes  = DBF_Timetable::parse_timetable( $change_xml );
$hamburg  = DBF_Timetable::parse_timetable( $hamburg_xml );
$stations = DBF_Timetable::parse_stations( $station_xml );

dbf_assert( 'Berlin Hbf' === $plan['station'], 'plan station name' );
dbf_assert( 4 === count( $plan['stops'] ), 'plan stop count' );
dbf_assert( 2 === count( $stations ), 'station search count' );
dbf_assert( '8011160' === $stations[0]['eva'], 'station eva' );

$merged = DBF_Timetable::merge_stops( array( $plan ), $changes );
$ice    = $merged['111-2612211400-4'];
dbf_assert( '13' === $ice['dp']['changed_platform'], 'platform change merged' );
dbf_assert( $ice['dp']['changed_time'] instanceof DateTimeImmutable, 'changed time merged' );
dbf_assert( 'c' === $merged['222-2612211400-8']['dp']['changed_status'], 'cancellation merged' );

$from  = DBF_Timetable::parse_iris_time( '2612211400' );
$until = DBF_Timetable::parse_iris_time( '2612211800' );
$board = DBF_Timetable::board_rows( $merged, 'departures', $from, $until, 10 );

dbf_assert( 3 === count( $board ), 'hidden stop excluded from board' );
dbf_assert( 'ICE 703' === $board[0]['train'], 'board sorted by time' );
dbf_assert( 7 === $board[0]['delay'], 'delay calculated in minutes' );
dbf_assert( true === $board[0]['platform_changed'], 'platform change flagged' );
dbf_assert( 'Hamburg-Altona' === $board[0]['destination'], 'departure destination from path' );
dbf_assert( true === $board[1]['cancelled'], 'cancelled departure flagged' );

$connections = DBF_Timetable::connection_rows( $merged, $hamburg['stops'], 'Hamburg Hbf', $from, $until, 10 );
dbf_assert( 1 === count( $connections ), 'direct connection matched by trip id' );
dbf_assert( '16:20' === $connections[0]['arrival'], 'connection arrival time' );
dbf_assert( '1:39' === $connections[0]['duration'], 'connection duration uses delayed departure' );

dbf_assert( true === DBF_Timetable::path_includes_station( 'Berlin-Spandau|Hamburg Hbf|Hamburg-Altona', 'Hamburg Hbf' ), 'path includes destination' );
dbf_assert( '111-2612211400' === DBF_Timetable::trip_key( '111-2612211400-4' ), 'trip key parse' );
dbf_assert( '-55-2612211400' === DBF_Timetable::trip_key( '-55-2612211400-2' ), 'negative trip key parse' );
dbf_assert( 'journey-ice-703' === DBF_Timetable::trip_key( 'journey-ice-703' ), 'openboards journey id is a trip key' );

$stada = DBF_StaDa::parse_stations( file_get_contents( __DIR__ . '/fixtures/stada-stations.json' ) );
dbf_assert( 3 === count( $stada ), 'stada station count' );
dbf_assert( '8011160' === $stada[0]['eva'], 'stada prefers main eva' );
dbf_assert( 'BLS' === $stada[0]['ds100'], 'stada prefers main ril' );

$berlin_hbf = DBF_StaDa::search( $stada, 'Berlin Hbf', 8 );
dbf_assert( ! empty( $berlin_hbf ) && '8011160' === $berlin_hbf[0]['eva'], 'stada search matches Hbf alias' );
$berlin_full = DBF_StaDa::search( $stada, 'Berlin Hauptbahnhof', 8 );
dbf_assert( ! empty( $berlin_full ) && 'Berlin Hauptbahnhof' === $berlin_full[0]['name'], 'stada search matches official name' );
$by_eva = DBF_StaDa::search( $stada, '8002549', 8 );
dbf_assert( ! empty( $by_eva ) && 'Hamburg Hbf' === $by_eva[0]['name'], 'stada search matches eva' );

$ob_departures = DBF_OpenBoards::parse_board( file_get_contents( __DIR__ . '/fixtures/openboards-departures-berlin.json' ), 'departures' );
$ob_arrivals   = DBF_OpenBoards::parse_board( file_get_contents( __DIR__ . '/fixtures/openboards-arrivals-hamburg.json' ), 'arrivals' );
dbf_assert( 3 === count( $ob_departures ), 'openboards departure count' );

$ob_from  = DBF_Timetable::parse_iso_time( '2026-12-21T14:00:00+01:00' );
$ob_until = DBF_Timetable::parse_iso_time( '2026-12-21T18:00:00+01:00' );
$ob_board = DBF_Timetable::board_rows( $ob_departures, 'departures', $ob_from, $ob_until, 10 );
dbf_assert( 2 === count( $ob_board ), 'openboards hides no-passenger-change stop' );
dbf_assert( 'ICE 703' === $ob_board[0]['train'], 'openboards board sorted by time' );
dbf_assert( 7 === $ob_board[0]['delay'], 'openboards delay calculated in minutes' );
dbf_assert( true === $ob_board[0]['platform_changed'], 'openboards platform change flagged' );
dbf_assert( 'Hamburg-Altona' === $ob_board[0]['destination'], 'openboards departure destination' );
dbf_assert( 'Hamburg Hbf' === $ob_board[0]['via'], 'openboards via stop' );
dbf_assert( true === $ob_board[1]['cancelled'], 'openboards cancellation flagged' );
dbf_assert( 'RE 3' === $ob_board[1]['train'], 'openboards uses line name when present' );

$ob_connections = DBF_Timetable::connection_rows( $ob_departures, $ob_arrivals, 'Hamburg Hbf', $ob_from, $ob_until, 10 );
dbf_assert( 1 === count( $ob_connections ), 'openboards direct connection matched by journey id' );
dbf_assert( '16:20' === $ob_connections[0]['arrival'], 'openboards connection arrival time' );
dbf_assert( '1:32' === $ob_connections[0]['duration'], 'openboards connection duration uses delayed departure' );

$demo_stations = DBF_Demo::search_stations( 'Berlin' );
dbf_assert( ! empty( $demo_stations ) && 'Berlin Hbf' === $demo_stations[0]['name'], 'demo station search' );

if ( $failures ) {
	echo "\n{$failures} test(s) failed.\n";
	exit( 1 );
}

echo "\nAll tests passed.\n";
