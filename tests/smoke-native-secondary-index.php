<?php
/** Differential secondary-key reads, including recovery and concurrent writers. */

declare( strict_types=1 );

define( 'ABSPATH', __DIR__ . '/' );
require_once __DIR__ . '/../inc/native/class-wp-markdown-native-query-runtime.php';

function issue_507_query( WP_Markdown_Native_Query_Runtime $runtime, string $sql ): WP_Markdown_Query_Result {
	$result = $runtime->execute( new WP_Markdown_Query_Request( $sql, 'wp_' ) );
	if ( ! $result->succeeded() ) {
		throw new RuntimeException( $sql . ': ' . json_encode( $result->diagnostic() ) );
	}
	return $result;
}

if ( 'writer' === ( $argv[1] ?? '' ) ) {
	$runtime = WP_Markdown_Native_Runtime_Factory::runtime( $argv[2] );
	for ( $i = 0; $i < 12; ++$i ) {
		issue_507_query( $runtime, "INSERT INTO wp_messages (session_id, topic, seq) VALUES (99, 'writer', $i)" );
	}
	exit( 0 );
}

$root = sys_get_temp_dir() . '/mdi-offset-diff-' . bin2hex( random_bytes( 8 ) );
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
$query = static fn( string $sql ): WP_Markdown_Query_Result => issue_507_query( $runtime, $sql );
$query( 'CREATE TABLE wp_messages (id BIGINT NOT NULL AUTO_INCREMENT, session_id BIGINT NULL, topic VARCHAR(32) NOT NULL, seq INT NOT NULL, body TEXT NULL, PRIMARY KEY (id), KEY session_messages (session_id, seq), KEY topics (topic(3)))' );
$query( "INSERT INTO wp_messages (session_id, topic, seq, body) VALUES (7, 'abcd', 1, 'a'), (8, 'abce', 4, NULL), (7, 'abcd', 1, 'b'), (7, 'abce', 3, 'c'), (NULL, 'abce', 2, NULL)" );
// Small snapshots are scanned, so give this one a large row that no query selects.
$query( "INSERT INTO wp_messages (session_id, topic, seq, body) VALUES (NULL, 'zzzz', 0, '" . str_repeat( 'x', WP_Markdown_Native_Table_Offsets::MIN_SNAPSHOT_BYTES ) . "')" );
$path = $root . '/_tables/messages.json';
$index = $root . '/_tables/.index/messages.offsets';
$queries = array(
	"SELECT * FROM wp_messages WHERE session_id = '7'" => true,
	'SELECT * FROM wp_messages WHERE session_id IN (8, 7, 7) ORDER BY seq DESC, id ASC LIMIT 2 OFFSET 1' => true,
	'SELECT id FROM wp_messages WHERE session_id IN (8, 7) ORDER BY seq ASC LIMIT 3' => true,
	'SELECT id FROM wp_messages WHERE session_id = 7 AND seq >= 1 AND body IS NOT NULL' => true,
	'SELECT COUNT(*) FROM wp_messages WHERE session_id IN (7, 8, 7) AND seq > 1' => true,
	'SELECT COUNT(*) FROM wp_messages WHERE session_id = 9876' => true,
	'SELECT COUNT(*), SUM(seq), MIN(id), MAX(id) FROM wp_messages WHERE session_id = 7' => true,
	'SELECT session_id, COUNT(*) AS total FROM wp_messages WHERE session_id IN (7, 8) GROUP BY session_id ORDER BY total DESC' => true,
	'SELECT SQL_CALC_FOUND_ROWS id FROM wp_messages WHERE session_id = 7 ORDER BY seq DESC LIMIT 1' => true,
	"SELECT id FROM wp_messages WHERE topic IN ('abcd', 'abce') AND session_id IS NOT NULL" => true,
	'SELECT id FROM wp_messages WHERE session_id = 9876' => true,
	'SELECT DISTINCT seq FROM wp_messages WHERE session_id = 7 ORDER BY seq LIMIT 2' => true,
	'SELECT id FROM wp_messages WHERE session_id = 7 LIMIT 0' => false,
	'SELECT id FROM wp_messages WHERE session_id = 7 OR seq = 4' => false,
	'SELECT id FROM wp_messages WHERE session_id = 7 AND ABS(seq) > 1' => false,
	'SELECT id FROM wp_messages WHERE session_id = 7 AND id IN (SELECT id FROM wp_messages WHERE seq = 1)' => false,
	'SELECT id FROM wp_messages WHERE seq = 1' => false, // Not a leading column.
);

foreach ( $queries as $sql => $indexed ) {
	foreach ( array( 'healthy', 'missing', 'damaged' ) as $state ) {
		if ( 'missing' !== $state && ! is_file( $index ) ) {
			$query( 'SELECT * FROM wp_messages WHERE session_id = 7' );
		}
		if ( 'missing' === $state ) {
			if ( is_file( $index ) ) {
				unlink( $index );
			}
		} elseif ( 'damaged' === $state ) {
			// Damage the directory and postings without changing the header or length.
			$header = ( new ReflectionClass( WP_Markdown_Native_Table_Offsets::class ) )->getConstant( 'HEADER' );
			clearstatcache( true, $index );
			$file = fopen( $index, 'r+b' );
			fseek( $file, $header );
			fwrite( $file, str_repeat( "\0", filesize( $index ) - $header ) );
			fclose( $file );
		}
		WP_Markdown_Operation_Profile::start();
		$result = $query( $sql );
		$cost = WP_Markdown_Operation_Profile::stop();
		$actual = array( $result->return_value(), $result->diagnostic(), json_encode( $result->wpdb_state(), JSON_THROW_ON_ERROR ) );
		if ( str_contains( $sql, 'SQL_CALC_FOUND_ROWS' ) ) {
			$actual[] = json_encode( $query( 'SELECT FOUND_ROWS()' )->wpdb_state(), JSON_THROW_ON_ERROR );
		}
		if ( 'healthy' === $state ) {
			$expected = $actual;
		} elseif ( $expected !== $actual ) {
			throw new RuntimeException( "$state index changed the result of $sql" );
		}
		$scans = ! str_ends_with( $sql, 'LIMIT 0' ) && ( ! $indexed || 'healthy' !== $state );
		if ( $scans !== ( 0 < ( $cost['table_scan_rows_decoded'] ?? 0 ) ) || ( $indexed && ! is_file( $index ) ) ) {
			throw new RuntimeException( "Unexpected path with $state index for $sql: " . json_encode( $cost ) );
		}
	}
	// A scan not eligible for seeks need not repair the sidecar.
	if ( ! $indexed ) {
		@unlink( $index );
		$query( 'SELECT * FROM wp_messages WHERE session_id = 7' );
	}
}

$assert_rows = static function ( string $where, int $count, ?int $decoded = null ) use ( $query ): void {
	WP_Markdown_Operation_Profile::start();
	$result = $query( 'SELECT * FROM wp_messages WHERE ' . $where );
	$cost = WP_Markdown_Operation_Profile::stop();
	if ( $count !== $result->return_value() || ( null !== $decoded && $decoded !== ( $cost['table_offset_rows_decoded'] ?? 0 ) ) ) {
		throw new RuntimeException( 'Unexpected rows for ' . $where . ': ' . json_encode( $cost ) );
	}
};
$query( 'UPDATE wp_messages SET session_id = 9 WHERE session_id = 7 ORDER BY seq DESC LIMIT 1' );
$assert_rows( 'session_id = 9', 1, 0 ); // A rewrite leaves the sidecar stale, so this read scans and rebuilds it.
$assert_rows( 'session_id = 9', 1, 1 );
$assert_rows( 'session_id = 7', 2, 2 );
$query( 'DELETE FROM wp_messages WHERE session_id = 7 ORDER BY id DESC LIMIT 1' );
$assert_rows( 'session_id = 7', 1, 0 );
$assert_rows( 'session_id = 7', 1, 1 );
$query( 'START TRANSACTION' );
$query( 'UPDATE wp_messages SET session_id = 10 WHERE session_id = 9' );
$assert_rows( 'session_id = 10', 1 ); // Reuses this transaction's materialized view.
$query( 'ROLLBACK' );
$assert_rows( 'session_id = 10', 0 );
$assert_rows( 'session_id = 9', 1, 1 );
$query( 'START TRANSACTION' );
$query( "INSERT INTO wp_messages (session_id, topic, seq) VALUES (9, 'commit', 5)" );
$query( 'COMMIT' );
$assert_rows( 'session_id = 9', 2 );
$assert_rows( 'session_id = 9', 2, 2 );

// Model a crash at the publication boundary by leaving the old sidecar
// byte-for-byte intact after atomically replacing the canonical snapshot.
$rows = json_decode( file_get_contents( $path ), true, 512, JSON_THROW_ON_ERROR );
$rows[0]['session_id'] = '6';
file_put_contents( $path . '.new', json_encode( $rows, JSON_THROW_ON_ERROR ) );
rename( $path . '.new', $path );
$assert_rows( 'session_id = 7', 0 );
$assert_rows( 'session_id = 6', 1, 1 );

// Also simulate a crash after an in-place append: the inode is unchanged,
// but the old index must not hide the newly published row.
$file = fopen( $path, 'r+b' );
fseek( $file, -1, SEEK_END );
fwrite( $file, ',{"id":1000,"session_id":6,"topic":"crash","seq":0,"body":null}]' );
fclose( $file );
$assert_rows( 'session_id = 6', 2, 0 ); // Stale witness forces the scan.
$assert_rows( 'session_id = 6', 2, 2 ); // The repaired sidecar is seekable.

// Independent runtimes contend for the same canonical table and append.
$processes = array();
try {
	for ( $i = 0; $i < 3; ++$i ) {
		$process = proc_open( array( PHP_BINARY, __FILE__, 'writer', $root ), array(), $pipes );
		if ( ! is_resource( $process ) ) {
			throw new RuntimeException( 'Could not start an index writer.' );
		}
		$processes[] = $process;
	}
	$deadline = hrtime( true ) + 15_000_000_000;
	foreach ( $processes as $process ) {
		do {
			$status = proc_get_status( $process );
			if ( $status['running'] ) {
				usleep( 10_000 );
			}
		} while ( $status['running'] && hrtime( true ) < $deadline );
		if ( $status['running'] || 0 !== $status['exitcode'] ) {
			throw new RuntimeException( 'Concurrent index writer failed or timed out.' );
		}
	}
} finally {
	foreach ( $processes as $process ) {
		if ( proc_get_status( $process )['running'] ) {
			proc_terminate( $process, 9 );
		}
		proc_close( $process );
	}
}
$assert_rows( 'session_id = 99', 36 ); // A writer's first insert can rewrite the snapshot.
$assert_rows( 'session_id = 99', 36, 36 );
$indexed_rows = $query( 'SELECT * FROM wp_messages WHERE session_id = 99 ORDER BY id' );
unlink( $index );
$scan_rows = $query( 'SELECT * FROM wp_messages WHERE session_id = 99 ORDER BY id' );
if ( json_encode( $indexed_rows->wpdb_state() ) !== json_encode( $scan_rows->wpdb_state() ) ) {
	throw new RuntimeException( 'Concurrent writes changed indexed results.' );
}
echo "PASS: indexed, missing, damaged and stale sidecars agree with the scan\n";
