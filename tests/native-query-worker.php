<?php
/** One contender for the write lock: announce readiness, run one query, print its outcome. */

declare( strict_types=1 );

define( 'ABSPATH', __DIR__ . '/' );
require_once __DIR__ . '/../inc/native/class-wp-markdown-native-query-runtime.php';

if ( 3 !== $argc ) {
	fwrite( STDERR, "Expected the canonical root and one query.\n" );
	exit( 2 );
}

$runtime = WP_Markdown_Native_Runtime_Factory::runtime( $argv[1] );
fwrite( STDOUT, "ready\n" );
$result = $runtime->execute( new WP_Markdown_Query_Request( $argv[2], 'wp_' ) );
fwrite( STDOUT, json_encode( $result->return_value() ) );
