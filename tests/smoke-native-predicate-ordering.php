<?php
/** ORDER BY a boolean predicate, as WordPress plugins rank matched rows first. */

declare( strict_types=1 );

define( 'ABSPATH', __DIR__ . '/' );
require_once __DIR__ . '/../inc/native/class-wp-markdown-native-query-runtime.php';

$root = sys_get_temp_dir() . '/mdi-native-predicate-order-' . bin2hex( random_bytes( 6 ) );
if ( ! mkdir( $root . '/_options', 0777, true ) || ! mkdir( $root . '/_tables', 0777, true ) ) {
	throw new RuntimeException( 'Failed to create the predicate ordering fixture.' );
}

$runtime = WP_Markdown_Native_Runtime_Factory::runtime( $root );
foreach ( array(
	'CREATE TABLE wp_items (ID bigint unsigned NOT NULL auto_increment, post_title varchar(191) NOT NULL, post_type varchar(20) NOT NULL, PRIMARY KEY (ID), KEY post_type (post_type))',
	'CREATE TABLE wp_rel (object_id bigint unsigned NOT NULL, term_taxonomy_id bigint unsigned NOT NULL, PRIMARY KEY (object_id, term_taxonomy_id), KEY term_taxonomy_id (term_taxonomy_id))',
	'CREATE TABLE wp_dates (post_id bigint unsigned NOT NULL, start_datetime datetime NOT NULL, PRIMARY KEY (post_id), KEY start_datetime (start_datetime))',
) as $ddl ) {
	$runtime->execute( new WP_Markdown_Query_Request( $ddl, 'wp_' ) );
}
// Five events; IDs 4 and 5 carry the exact term (10), ID 3 a partial term (11).
foreach ( array(
	array( 'White Lotus Tour', '2030-01-01 19:00:00' ),
	array( 'Office Drama', '2030-01-02 19:00:00' ),
	array( 'DJ Set', '2030-01-03 19:00:00' ),
	array( 'New Year Show', '2030-01-06 19:00:00' ),
	array( 'Benefit Concert', '2030-01-05 19:00:00' ),
) as $offset => $row ) {
	$id = $offset + 1;
	$runtime->execute( new WP_Markdown_Query_Request( "INSERT INTO wp_items (post_title, post_type) VALUES ('{$row[0]}', 'event')", 'wp_' ) );
	$runtime->execute( new WP_Markdown_Query_Request( "INSERT INTO wp_dates (post_id, start_datetime) VALUES ({$id}, '{$row[1]}')", 'wp_' ) );
}
foreach ( array( array( 3, 11 ), array( 4, 10 ), array( 5, 10 ) ) as $rel ) {
	$runtime->execute( new WP_Markdown_Query_Request( "INSERT INTO wp_rel (object_id, term_taxonomy_id) VALUES ({$rel[0]}, {$rel[1]})", 'wp_' ) );
}

function mdi_predicate_order_ids( WP_Markdown_Native_Query_Runtime $runtime, string $sql ): string {
	$result = $runtime->execute( new WP_Markdown_Query_Request( $sql, 'wp_' ) );
	if ( false === $result->return_value() ) {
		return 'unsupported:' . ( $result->diagnostic()['reason'] ?? 'unknown' );
	}
	return implode( ',', array_map( static fn( object $row ): string => (string) $row->ID, $result->wpdb_state()['last_result'] ) );
}

$exact = '( SELECT object_id FROM wp_rel WHERE term_taxonomy_id IN (10) )';
$join  = 'FROM wp_items INNER JOIN wp_dates AS ed ON wp_items.ID = ed.post_id';
// The calendar search query emitted by Data Machine Events (exact-term rank, then date, then ID).
$calendar = "SELECT DISTINCT wp_items.* {$join} WHERE 1=1 AND ( wp_items.post_title LIKE '%Lotus%' OR wp_items.ID IN ( SELECT object_id FROM wp_rel WHERE term_taxonomy_id IN (10,11) ) ) AND wp_items.post_type = 'event' ORDER BY (wp_items.ID IN {$exact}) DESC, ed.start_datetime ASC, wp_items.ID ASC LIMIT 0, 20";

$checks = array(
	'IN list predicate ranks matching rows first'          => array( '2,4,1,3,5', "SELECT ID FROM wp_items ORDER BY (ID IN (2,4)) DESC, ID ASC" ),
	'ascending predicate order puts matches last'          => array( '1,3,5,2,4', "SELECT ID FROM wp_items ORDER BY (ID IN (2,4)) ASC, ID ASC" ),
	'NOT IN predicate ranks the complement'                => array( '1,3,5,2,4', "SELECT ID FROM wp_items ORDER BY (ID NOT IN (2,4)) DESC, ID ASC" ),
	'equality predicate ranks a single row'                => array( '3,1,2,4,5', "SELECT ID FROM wp_items ORDER BY (ID = 3) DESC, ID ASC" ),
	'IN subquery predicate ranks term members first'       => array( '4,5,1,2,3', "SELECT ID FROM wp_items ORDER BY (ID IN {$exact}) DESC, ID ASC" ),
	'correlated EXISTS predicate ranks term members first' => array( '4,5,1,2,3', "SELECT ID FROM wp_items ORDER BY EXISTS ( SELECT 1 FROM wp_rel tr WHERE tr.object_id = wp_items.ID AND tr.term_taxonomy_id IN (10) ) DESC, ID ASC" ),
	'CASE over an IN subquery ranks term members first'    => array( '4,5,1,2,3', "SELECT ID FROM wp_items ORDER BY CASE WHEN ID IN {$exact} THEN 0 ELSE 1 END ASC, ID ASC" ),
	'predicate order resolves before LIMIT'                => array( '4,5', "SELECT ID FROM wp_items ORDER BY (ID IN {$exact}) DESC, ID ASC LIMIT 2" ),
	'JOIN predicate order ranks then sorts by joined date' => array( '5,4,1,2,3', "SELECT wp_items.* {$join} ORDER BY (wp_items.ID IN {$exact}) DESC, ed.start_datetime ASC, wp_items.ID ASC" ),
	'calendar exact-search query ranks exact term first'   => array( '5,4,1,3', $calendar ),
	'calendar query pages after ranking'                   => array( '4,1', str_replace( 'LIMIT 0, 20', 'LIMIT 1, 2', $calendar ) ),
);

$failed = false;
foreach ( $checks as $label => list( $expected, $sql ) ) {
	$actual = mdi_predicate_order_ids( $runtime, $sql );
	$passed = $expected === $actual;
	echo ( $passed ? 'PASS: ' : 'FAIL: ' ) . $label . ( $passed ? '' : " (expected {$expected}, got {$actual})" ) . "\n";
	$failed = $failed || ! $passed;
}

$iterator = new RecursiveIteratorIterator( new RecursiveDirectoryIterator( $root, FilesystemIterator::SKIP_DOTS ), RecursiveIteratorIterator::CHILD_FIRST );
foreach ( $iterator as $file ) {
	$file->isDir() ? rmdir( $file->getPathname() ) : unlink( $file->getPathname() );
}
rmdir( $root );

exit( $failed ? 1 : 0 );
