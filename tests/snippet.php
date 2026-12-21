<?php
/**
 * Snippet parser checks. The paste file has no PHP open tag, matching Insert PHP Code Snippet.
 */

define( 'DBF_SNIPPET_TEST', true );
define( 'ABSPATH', __DIR__ );

function wp_unslash( $value ) {
	return $value;
}
function sanitize_text_field( $value ) {
	return trim( (string) $value );
}

$code = file_get_contents( dirname( __DIR__ ) . '/snippets/db-fahrplan-snippet.php' );
if ( false === $code || false !== strpos( $code, '<' . '?php' ) || false !== strpos( $code, '?' . '>' ) ) {
	fwrite( STDERR, "Snippet must be paste-ready and must not contain PHP open or close tags.\n" );
	exit( 1 );
}

eval( $code );

$failures = 0;
function dbf_snip_assert( $condition, $message ) {
	global $failures;
	if ( $condition ) {
		echo "PASS  {$message}\n";
		return;
	}
	$failures++;
	echo "FAIL  {$message}\n";
}

$departures = json_decode( file_get_contents( __DIR__ . '/fixtures/openboards-departures-berlin.json' ), true );
$arrivals   = json_decode( file_get_contents( __DIR__ . '/fixtures/openboards-arrivals-hamburg.json' ), true );
$rows       = dbf_snip_parse_board( $departures, 'departures' );

dbf_snip_assert( 2 === count( $rows ), 'snippet hides no-passenger-change stop' );
dbf_snip_assert( 'ICE 703' === $rows[0]['train'], 'snippet board sorted by time' );
dbf_snip_assert( 7 === $rows[0]['delay'], 'snippet delay in minutes' );
dbf_snip_assert( true === $rows[0]['platform_changed'], 'snippet platform change' );
dbf_snip_assert( 'Hamburg-Altona' === $rows[0]['destination'], 'snippet destination' );
dbf_snip_assert( true === $rows[1]['cancelled'], 'snippet cancellation' );
dbf_snip_assert( 'berlinhbf' === dbf_snip_norm( 'Berlin Hauptbahnhof' ), 'snippet Hbf alias' );

$arrival_rows = dbf_snip_parse_board( $arrivals, 'arrivals' );
dbf_snip_assert( 1 === count( $arrival_rows ) && '16:20' === $arrival_rows[0]['actual'], 'snippet arrival time' );

if ( $failures ) {
	echo "\n{$failures} test(s) failed.\n";
	exit( 1 );
}

echo "\nAll snippet tests passed.\n";
