<?php
/** Run queries from independent PHP processes that all contend for the write lock. */

declare( strict_types=1 );

/**
 * The caller's transaction holds the write lock until every process is ready.
 *
 * @param array<int,string> $queries One query per process.
 * @return array<int,string> Sorted JSON return values.
 */
function mdi_native_contend( WP_Markdown_Native_Query_Runtime $runtime, string $root, array $queries ): array {
	$runtime->execute( new WP_Markdown_Query_Request( 'START TRANSACTION', 'wp_' ) );
	$workers = array();
	foreach ( $queries as $query ) {
		$pipes = array();
		$process = proc_open( array( PHP_BINARY, __DIR__ . '/native-query-worker.php', $root, $query ), array( 1 => array( 'pipe', 'w' ) ), $pipes );
		$workers[] = array( $process, $pipes[1] );
	}
	foreach ( $workers as $worker ) {
		fgets( $worker[1] );
	}
	$runtime->execute( new WP_Markdown_Query_Request( 'COMMIT', 'wp_' ) );
	$outcomes = array();
	foreach ( $workers as $worker ) {
		$outcomes[] = (string) stream_get_contents( $worker[1] );
		fclose( $worker[1] );
		proc_close( $worker[0] );
	}
	sort( $outcomes, SORT_STRING );
	return $outcomes;
}
