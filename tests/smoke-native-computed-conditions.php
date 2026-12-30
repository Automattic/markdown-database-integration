<?php
/** Computed values and subqueries in projections, conditions, joins, and writes, as channel storage sends them. */

declare( strict_types=1 );

define( 'ABSPATH', __DIR__ . '/' );
require_once __DIR__ . '/../inc/native/class-wp-markdown-native-query-runtime.php';

$root = sys_get_temp_dir() . '/mdi-native-computed-' . bin2hex( random_bytes( 6 ) );
mkdir( $root . '/_options', 0777, true );
mkdir( $root . '/_tables', 0777, true );
$runtime = WP_Markdown_Native_Runtime_Factory::runtime( $root );
$run     = static function ( string $sql ) use ( $runtime ): mixed {
	$result = $runtime->execute( new WP_Markdown_Query_Request( $sql, 'wp_' ) );
	if ( ! $result->succeeded() ) {
		return $result->diagnostic()['reason'];
	}
	return 1 !== preg_match( '/^\s*SELECT/', $sql )
		? $result->return_value()
		: array_map( static fn( object $row ): string => implode( '|', array_map( static fn( ?string $value ): string => $value ?? 'NULL', get_object_vars( $row ) ) ), $result->wpdb_state()['last_result'] );
};

foreach ( array(
	"CREATE TABLE wp_channels (id bigint(20) unsigned NOT NULL AUTO_INCREMENT, kind varchar(20) NOT NULL DEFAULT '', external_id varchar(191) NOT NULL DEFAULT '', main_id varchar(191) DEFAULT NULL, PRIMARY KEY (id))",
	"CREATE TABLE wp_threads (id bigint(20) unsigned NOT NULL AUTO_INCREMENT, code varchar(191) NOT NULL, owner_type varchar(32) NOT NULL DEFAULT '', owner_key varchar(191) NOT NULL DEFAULT '', seen datetime DEFAULT NULL, total bigint(20) unsigned NOT NULL DEFAULT 0, PRIMARY KEY (id), UNIQUE KEY code (code))",
	"CREATE TABLE wp_messages (row_id bigint(20) unsigned NOT NULL AUTO_INCREMENT, thread bigint(20) unsigned NOT NULL, sequence bigint(20) unsigned NOT NULL, item varchar(191) NOT NULL DEFAULT '', PRIMARY KEY (row_id), UNIQUE KEY place (thread,sequence))",
	"CREATE TABLE wp_follows (id bigint(20) unsigned NOT NULL AUTO_INCREMENT, thread bigint(20) unsigned DEFAULT NULL, person bigint(20) unsigned NOT NULL, PRIMARY KEY (id))",
	"INSERT INTO wp_channels (kind, external_id, main_id) VALUES ('group', 'native:a', 'one'), ('direct', 'native-direct:b', NULL), ('group', 'native:c', NULL)",
	"INSERT INTO wp_threads (code, owner_type, owner_key, seen, total) VALUES ('one', 'channel', '1', '2026-01-01 00:00:00', 60), ('two', 'channel', '1', '2026-01-03 00:00:00', 2), ('three', 'user', '1', '2026-01-09 00:00:00', 0), ('four', 'channel', '2', NULL, 0)",
	"INSERT INTO wp_messages (thread, sequence, item) VALUES (1, 1, 'm1'), (1, 5, 'M1'), (1, 20, 'm3'), (2, 1, '10')",
	'INSERT INTO wp_follows (thread, person) VALUES (2, 7), (NULL, 8), (1, 8)',
) as $sql ) {
	if ( is_string( $run( $sql ) ) ) {
		fwrite( STDERR, "FAIL: setup {$sql}\n" );
		exit( 1 );
	}
}

$latest = "(SELECT MAX(t.seen) FROM wp_threads t WHERE t.owner_type = 'channel' AND t.owner_key = CAST(c.id AS CHAR))";
$cases  = array(
	'a projected subquery reads the outer row, and orders it' => array( "SELECT c.*, m.id AS main, CASE WHEN m.total > 0 THEN m.seen ELSE NULL END AS main_seen, {$latest} AS latest FROM wp_channels c LEFT JOIN wp_threads m ON m.code = c.main_id AND m.owner_type = 'channel' AND m.owner_key = CAST(c.id AS CHAR) WHERE c.id IN (1, 2) ORDER BY latest DESC, c.id DESC", array( '1|group|native:a|one|1|2026-01-01 00:00:00|2026-01-03 00:00:00', '2|direct|native-direct:b|NULL|NULL|NULL|NULL' ) ),
	'a left join keeps rows when every key is NULL' => array( 'SELECT c.id, m.id AS main FROM wp_channels c LEFT JOIN wp_threads m ON m.code = c.main_id WHERE c.id IN (2, 3) ORDER BY c.id', array( '2|NULL', '3|NULL' ) ),
	'membership in a subquery is a value' => array( 'SELECT id, id IN (SELECT thread FROM wp_follows WHERE person = 7) AS followed FROM wp_threads WHERE id < 4 ORDER BY id', array( '1|0', '2|1', '3|0' ) ),
	'membership is unknown beside NULL' => array( 'SELECT id, id NOT IN (SELECT thread FROM wp_follows WHERE person = 8) AS unfollowed FROM wp_threads WHERE id < 3 ORDER BY id', array( '1|0', '2|NULL' ) ),
	'a subquery that returns many rows is not a value' => array( 'SELECT id, (SELECT thread FROM wp_follows WHERE person = 8) AS thread FROM wp_threads', 'subquery_cardinality' ),
	'NOT reverses a whole group' => array( "SELECT c.id FROM wp_channels c WHERE NOT (c.kind = 'direct' AND c.external_id LIKE 'native-direct:%') ORDER BY c.id", array( '1', '3' ) ),
	'NOT keeps an unknown comparison unknown' => array( "SELECT c.id FROM wp_channels c WHERE NOT (c.main_id = 'two') ORDER BY c.id", array( '1' ) ),
	'HEX compares exact bytes' => array( "SELECT row_id FROM wp_messages WHERE item = 'm1' AND HEX(item) = HEX('m1')", array( '1' ) ),
	'HEX of digits is text' => array( "SELECT row_id FROM wp_messages WHERE HEX(item) = '3130' OR HEX(item) = '3130.0'", array( '4' ) ),
	'HEX of a number is its value' => array( 'SELECT HEX(sequence) AS h FROM wp_messages WHERE row_id = 3', array( '14' ) ),
	'HEX belongs to a set of HEX' => array( 'SELECT row_id FROM wp_messages WHERE HEX(item) IN (SELECT HEX(item) FROM wp_messages WHERE row_id = 2)', array( '2' ) ),
	'a join compares computed values' => array( "SELECT t.id, c.id AS channel FROM wp_threads t LEFT JOIN wp_channels c ON HEX(t.owner_type) = HEX('channel') AND c.id = t.owner_key AND HEX(CAST(c.id AS CHAR)) = HEX(t.owner_key) WHERE (c.id IS NULL OR c.id NOT IN (2)) ORDER BY t.id", array( '1|1', '2|1', '3|NULL' ) ),
	'a join compares arithmetic' => array( 'SELECT t.id, m.sequence FROM wp_threads t INNER JOIN wp_messages m ON m.thread = t.id AND m.sequence > 0 AND (m.sequence = 1 OR m.sequence + 50 > t.total) ORDER BY t.id, m.sequence', array( '1|1', '1|20', '2|1' ) ),
	'a join finds its row through a subquery' => array( 'SELECT f.id, m.row_id FROM wp_follows f INNER JOIN wp_messages m ON m.row_id = (SELECT MIN(i.row_id) FROM wp_messages i WHERE i.thread = f.thread) ORDER BY f.id', array( '1|4', '3|1' ) ),
	'a constant condition decides only its own alternative' => array( 'SELECT id FROM wp_channels WHERE (1 = 0 OR id = 2)', array( '2' ) ),
	'a write cannot run a subquery inside an expression' => array( 'UPDATE wp_threads SET total = 1 + (SELECT MAX(sequence) FROM wp_messages) WHERE id = 1', 'unsupported_grammar' ),
);
$writes = array(
	'INSERT SELECT copies joined rows' => array( "INSERT INTO wp_messages (thread, sequence, item) SELECT t.id, 1, s.item FROM wp_threads AS t CROSS JOIN wp_messages AS s WHERE t.code = 'three' AND s.row_id = 1", 1, 'SELECT thread, sequence, item FROM wp_messages WHERE thread = 3', array( '3|1|m1' ) ),
	'INSERT SELECT of nothing writes nothing' => array( 'INSERT INTO wp_messages (thread, sequence, item) SELECT t.id, 1, t.code FROM wp_threads AS t WHERE t.id = 99', 0, 'SELECT row_id FROM wp_messages WHERE thread = 99', array() ),
	'INSERT SELECT is one statement' => array( 'INSERT INTO wp_messages (thread, sequence, item) SELECT t.id, 1, t.code FROM wp_threads AS t ORDER BY t.id DESC', 'duplicate_key', 'SELECT row_id FROM wp_messages WHERE thread = 4', array() ),
	'NOT IN a list with NULL deletes nothing' => array( 'DELETE FROM wp_threads WHERE id NOT IN (SELECT thread FROM wp_follows)', 0, 'SELECT id FROM wp_threads ORDER BY id', array( '1', '2', '3', '4' ) ),
	'NOT IN deletes the rest' => array( 'DELETE FROM wp_follows WHERE id NOT IN (SELECT id FROM wp_threads WHERE id = 1)', 2, 'SELECT person FROM wp_follows', array( '7' ) ),
	'NOT IN an empty list deletes everything' => array( 'DELETE FROM wp_follows WHERE thread NOT IN (SELECT id FROM wp_threads WHERE id = 99)', 1, 'SELECT id FROM wp_follows', array() ),
);

$failed = 0;
$check  = static function ( string $name, mixed $expected, mixed $actual ) use ( &$failed ): void {
	if ( $expected !== $actual ) {
		++$failed;
		fwrite( STDERR, "FAIL: {$name}: " . json_encode( $actual ) . "\n" );
	}
};
foreach ( $cases as $name => list( $sql, $expected ) ) {
	$check( $name, $expected, $run( $sql ) );
}
foreach ( $writes as $name => list( $sql, $affected, $read, $expected ) ) {
	$check( $name, $affected, $run( $sql ) );
	$check( "{$name}, stored", $expected, $run( $read ) );
}
if ( 0 < $failed ) {
	exit( 1 );
}
echo 'OK: ' . ( count( $cases ) + count( $writes ) ) . " computed condition checks passed.\n";
