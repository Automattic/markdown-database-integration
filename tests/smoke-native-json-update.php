<?php
/** JSON path expressions and searched CASE through the native query interface (issue #503). */

declare( strict_types=1 );

define( 'ABSPATH', __DIR__ . '/' );
require_once __DIR__ . '/../inc/native/class-wp-markdown-native-query-runtime.php';

$root = sys_get_temp_dir() . '/mdi-native-json-update-' . bin2hex( random_bytes( 6 ) );
if ( ! mkdir( $root . '/_options', 0777, true ) || ! mkdir( $root . '/_tables', 0777, true ) ) {
	throw new RuntimeException( 'Failed to create the JSON update fixture.' );
}
$runtime = WP_Markdown_Native_Runtime_Factory::runtime( $root );
$run = static fn( string $sql ): array => $runtime->execute( new WP_Markdown_Query_Request( $sql, 'wp_' ) )->wpdb_state();
$rows = static fn(): array => array_column( $run( 'SELECT job_id, engine_data FROM wp_datamachine_jobs ORDER BY job_id' )['last_result'], 'engine_data', 'job_id' );
$created = $run( 'CREATE TABLE wp_datamachine_jobs (job_id BIGINT NOT NULL, engine_data LONGTEXT NULL, PRIMARY KEY (job_id))' );

$migration = <<<'SQL'
UPDATE `wp_datamachine_jobs`
SET engine_data = JSON_REMOVE(engine_data, '$.flow.scheduling.webhook_token', '$.engine_data.flow.scheduling.webhook_auth.secrets')
WHERE job_id IN (407, 408)
  AND CASE WHEN JSON_VALID(engine_data) THEN (JSON_CONTAINS_PATH(engine_data, 'one', '$.flow.scheduling.webhook_token')) ELSE 0 END
SQL;

$token = '{"flow":{"scheduling":{"webhook_token":"token"}}}';
$empty = '{"flow": {"scheduling": {}}}';
$both = '{"flow":{"scheduling":{"webhook_token":"token","keep":1}},"engine_data":{"flow":{"scheduling":{"webhook_auth":{"secrets":null,"keep":true}}}}}';
$clean = '{"flow": {"scheduling": {"keep": 1}}, "engine_data": {"flow": {"scheduling": {"webhook_auth": {"keep": true}}}}}';
$precise = '{"items":[0,18446744073709551615,0.12345678901234567890123456789,3],"a.b":null}';
$remove_missing = "UPDATE wp_datamachine_jobs SET engine_data = JSON_REMOVE(engine_data, '$.missing') WHERE job_id IN (407, 408)";
$remove_token = "UPDATE wp_datamachine_jobs SET engine_data = JSON_REMOVE(engine_data, '$.flow.scheduling.webhook_token') WHERE job_id IN (407, 408)";
$wildcard = "UPDATE wp_datamachine_jobs SET engine_data = JSON_REMOVE(engine_data, CASE WHEN job_id = 407 THEN '$.flow' ELSE '$.*' END) WHERE job_id IN (407, 408)";
$remove_array = <<<'SQL'
UPDATE wp_datamachine_jobs SET engine_data = CASE
  WHEN JSON_CONTAINS_PATH(engine_data, 'all', '$.items[0]', '$."a.b"') THEN JSON_REMOVE(engine_data, '$.items[0]', '$.items[2]', '$."a.b"')
  ELSE engine_data END WHERE job_id IN (407, 408)
SQL;

$cases = array(
	'full migration removes only the two named paths, leaving other rows alone' => array( $migration, array( $both, $token ), 2, array( $clean, $empty ) ),
	'missing second path does not block removal; invalid JSON is skipped' => array( $migration, array( $token, '{invalid' ), 1, array( $empty, '{invalid' ) ),
	'missing first path and SQL NULL leave the affected-row count at zero' => array( $migration, array( '{ "flow": {} }', null ), 0, array( '{ "flow": {} }', null ) ),
	'missing removal preserves original text and NULL' => array( $remove_missing, array( $token, null ), 0, array( $token, null ) ),
	'removing a member leaves an empty object and propagates SQL NULL' => array( $remove_token, array( $token, null ), 1, array( $empty, null ) ),
	'all paths must exist; array paths apply left to right and keep numeric tokens' => array( $remove_array, array( $precise, '{"items":[0]}' ), 1, array( '{"items": [18446744073709551615, 0.12345678901234567890123456789]}', '{"items":[0]}' ) ),
	'an invalid document in a later assignment aborts the entire write' => array( $remove_token, array( $token, '{invalid' ), 'Invalid JSON document', array( $token, '{invalid' ) ),
	'a wildcard in a later assignment aborts the entire write' => array( $wildcard, array( $token, $token ), 'wildcard paths are unsupported', array( $token, $token ) ),
);

$failed = '' !== $created['last_error'];
foreach ( $cases as $label => list( $sql, $input, $affected, $expected ) ) {
	$run( 'DELETE FROM wp_datamachine_jobs WHERE job_id IN (407, 408, 409)' );
	foreach ( array( 407 => $input[0], 408 => $input[1], 409 => $token ) as $id => $value ) {
		$literal = null === $value ? 'NULL' : "'" . $value . "'";
		$inserted = $run( "INSERT INTO wp_datamachine_jobs (job_id, engine_data) VALUES ($id, $literal)" );
		$failed = $failed || 1 !== $inserted['rows_affected'];
	}
	$result = $run( $sql );
	$matches = is_int( $affected )
		? '' === $result['last_error'] && $affected === $result['rows_affected']
		: str_contains( $result['last_error'], $affected );
	$matches = $matches && array( 407 => $expected[0], 408 => $expected[1], 409 => $token ) === $rows();
	echo ( $matches ? 'PASS: ' : 'FAIL: ' ) . $label . "\n";
	$failed = $failed || ! $matches;
}

$projection = $run( <<<'SQL'
SELECT JSON_VALID(engine_data) v, JSON_REMOVE(engine_data, '$.flow') AS removed,
       CASE WHEN JSON_CONTAINS_PATH(engine_data, 'one', '$.missing', '$.flow') THEN 1 END AS found
FROM wp_datamachine_jobs WHERE job_id IN (407, 408) AND JSON_CONTAINS_PATH(engine_data, 'all', '$.flow')
ORDER BY CASE WHEN job_id = 407 THEN JSON_CONTAINS_PATH(engine_data, 'one', '$.flow') ELSE 0 END DESC LIMIT 1
SQL );
$matches = array( 'v' => '1', 'removed' => '{}', 'found' => '1' ) === (array) ( $projection['last_result'][0] ?? null );
echo ( $matches ? 'PASS: ' : 'FAIL: ' ) . "JSON expressions and searched CASE also work in SELECT and WHERE\n";
exit( $failed || ! $matches ? 1 : 0 );
