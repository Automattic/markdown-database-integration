<?php
/** A fixed conversation must not decode unrelated canonical rows. */

declare( strict_types=1 );

define( 'ABSPATH', __DIR__ . '/' );
require_once __DIR__ . '/../inc/native/class-wp-markdown-native-query-runtime.php';

$root = sys_get_temp_dir() . '/mdi-offset-cost-' . bin2hex( random_bytes( 8 ) );
mkdir( $root . '/_tables', 0755, true );
register_shutdown_function(
	static function () use ( $root ): void {
		$files = new RecursiveIteratorIterator( new RecursiveDirectoryIterator( $root, FilesystemIterator::SKIP_DOTS ), RecursiveIteratorIterator::CHILD_FIRST );
		foreach ( $files as $file ) {
			$file->isDir() ? rmdir( $file->getPathname() ) : unlink( $file->getPathname() );
		}
		rmdir( $root );
	}
);
$runtime = WP_Markdown_Native_Runtime_Factory::runtime( $root );
$query = static function ( string $sql ) use ( &$runtime ): WP_Markdown_Query_Result {
	$result = $runtime->execute( new WP_Markdown_Query_Request( $sql, 'wp_' ) );
	if ( ! $result->succeeded() ) {
		throw new RuntimeException( $sql . ': ' . json_encode( $result->diagnostic() ) );
	}
	return $result;
};
$query( 'CREATE TABLE wp_messages (id BIGINT NOT NULL AUTO_INCREMENT, session_id BIGINT NOT NULL, body TEXT NOT NULL, PRIMARY KEY (id), KEY session_messages (session_id, id))' );
$path = $root . '/_tables/messages.json';
$select = 'SELECT * FROM wp_messages WHERE session_id = 7';
$body = str_repeat( 'A message with "quotes", [brackets] and {braces}. ', 44 );
$rows = array();
for ( $i = 1; $i <= 128; ++$i ) {
	$rows[] = array( 'id' => $i, 'session_id' => 7, 'body' => $body );
}
foreach ( array( 0, 2000, 10000 ) as $unrelated ) {
	while ( count( $rows ) < 128 + $unrelated ) {
		$i = count( $rows ) + 1;
		$rows[] = array( 'id' => $i, 'session_id' => $i, 'body' => $body );
	}
	file_put_contents( $path . '.new', json_encode( $rows, JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR ) );
	rename( $path . '.new', $path );
	$query( $select ); // Scan and build outside the measured read.
	$runtime = WP_Markdown_Native_Runtime_Factory::runtime( $root );
	WP_Markdown_Operation_Profile::start();
	$result = $query( $select );
	$cost = WP_Markdown_Operation_Profile::stop();
	if ( 128 !== $result->return_value() || 128 !== ( $cost['table_offset_rows_decoded'] ?? 0 ) || 0 !== ( $cost['table_scan_rows_decoded'] ?? 0 ) ) {
		throw new RuntimeException( 'Unexpected read cost with ' . $unrelated . ' unrelated rows: ' . json_encode( $cost ) );
	}
	echo "PASS: decoded 128 rows with $unrelated unrelated rows\n";
}
