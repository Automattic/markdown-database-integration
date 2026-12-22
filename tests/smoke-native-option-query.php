<?php
/** Direct canonical option query behavior without a database connection. */
declare( strict_types=1 );

define( 'ABSPATH', __DIR__ . '/' );
require_once __DIR__ . '/../inc/native/class-wp-markdown-native-query-runtime.php';
require_once __DIR__ . '/native-query-contention.php';
require_once __DIR__ . '/support/compatibility/class-wp-markdown-query-compatibility-comparator.php';

$GLOBALS['mdi_native_query_filter'] = null;
function apply_filters( string $hook, mixed $value ): mixed {
	$filter = $GLOBALS['mdi_native_query_filter'] ?? null;
	return 'query' === $hook && is_callable( $filter ) ? $filter( $value ) : $value;
}

class wpdb {
	public string $prefix = '';
	public string $options = '';
	public bool $ready = false;
	public int $num_queries = 0;
	public int $num_rows = 0;
	public int $rows_affected = 0;
	public int $insert_id = 0;
	public string $last_error = '';
	public ?string $last_query = null;
	public string $func_call = '';
	public array $last_result = array();
	protected array $col_info = array();
	protected bool $check_current_query = true;
	protected bool $result = false;

	public function set_prefix( string $prefix ): string {
		$this->prefix  = $prefix;
		$this->options = $prefix . 'options';
		return $prefix;
	}
	public function flush(): void {
		$this->last_result = array(); $this->col_info = array(); $this->last_query = null; $this->last_error = ''; $this->num_rows = 0; $this->rows_affected = 0;
	}
	public function add_placeholder_escape( string $value ): string { return $value; }
	public function remove_placeholder_escape( string $value ): string { return $value; }
	public function prepare( string $query, mixed ...$args ): string {
		foreach ( $args as $arg ) { $query = preg_replace( '/%s/', "'" . $this->_real_escape( $arg ) . "'", $query, 1 ); }
		return $query;
	}
	public function get_var( ?string $query = null, int $column = 0, int $row = 0 ): ?string {
		if ( null !== $query ) { $this->query( $query ); }
		$values = isset( $this->last_result[ $row ] ) ? array_values( get_object_vars( $this->last_result[ $row ] ) ) : array();
		return isset( $values[ $column ] ) && '' !== $values[ $column ] ? $values[ $column ] : null;
	}
	public function get_row( string $query ): ?object { $this->query( $query ); return $this->last_result[0] ?? null; }
	public function get_results( string $query ): array { $this->query( $query ); return $this->last_result; }
	public function get_col_info( string $type ): array { return array_map( static fn( object $column ): mixed => $column->{$type} ?? null, $this->col_info ); }
}
require_once __DIR__ . '/../inc/native/class-wp-markdown-native-wpdb.php';

$root = sys_get_temp_dir() . '/mdi-native-option-' . bin2hex( random_bytes( 6 ) );
if ( ! mkdir( $root . '/_options', 0777, true ) ) {
	throw new RuntimeException( 'Failed to create the native option fixture.' );
}

$write_option = static function ( string $name, mixed $row ) use ( $root ): void {
	file_put_contents( $root . '/_options/' . WP_Markdown_Canonical_Option_Path::filename( $name ), is_string( $row ) ? $row : json_encode( $row, JSON_THROW_ON_ERROR ) );
};
$write_option( 'siteurl', array( 'option_id' => 1, 'option_name' => 'siteurl', 'option_value' => 'https://example.test', 'autoload' => 'on' ) );
$escaped_name = "tab\tback\\slash";
$write_option( $escaped_name, array( 'option_id' => 2, 'option_name' => $escaped_name, 'option_value' => 'escaped', 'autoload' => 'off' ) );
$write_option( 'blogname', array( 'option_id' => 3, 'option_name' => 'blogname', 'option_value' => 'Native Site', 'autoload' => 'auto-on' ) );
$write_option( 'automatic', array( 'option_id' => 4, 'option_name' => 'automatic', 'option_value' => 'automatic', 'autoload' => 'auto' ) );
$write_option( 'legacy', array( 'option_id' => 5, 'option_name' => 'legacy', 'option_value' => 'legacy', 'autoload' => 'yes' ) );
$write_option( 'disabled', array( 'option_id' => 6, 'option_name' => 'disabled', 'option_value' => 'disabled', 'autoload' => 'off' ) );

$runtime = WP_Markdown_Native_Runtime_Factory::runtime( $root, 'wp_' );
$query = "SELECT option_value FROM wp_options WHERE option_name = 'siteurl' LIMIT 1";
$result = $runtime->execute( new WP_Markdown_Query_Request( $query ) );
$autoload_query = "SELECT option_name, option_value FROM wp_options WHERE autoload IN ( 'yes', 'on', 'auto-on', 'auto' )";
$autoload_result = $runtime->execute( new WP_Markdown_Query_Request( $autoload_query ) );
$alloptions_query = 'SELECT option_name, option_value FROM wp_options';
$alloptions_result = $runtime->execute( new WP_Markdown_Query_Request( $alloptions_query ) );
$prime_query = "SELECT option_name, option_value FROM wp_options WHERE option_name IN ('legacy','missing','siteurl','legacy')";
$prime_result = $runtime->execute( new WP_Markdown_Query_Request( $prime_query ) );
$actual = array(
	'schema'       => 'mdi-query-compatibility-corpus/v1',
	'observations' => array(
		array(
			'schema_version' => 1,
			'sequence'       => 1,
			'scenario'       => 'core.options.get-option',
			'query'          => $query,
			'result'         => $result->corpus_result(),
			'transaction'    => array( 'before' => array(), 'after' => array() ),
		),
		array(
			'schema_version' => 1,
			'sequence'       => 2,
			'scenario'       => 'core.options.load-alloptions',
			'query'          => $autoload_query,
			'result'         => $autoload_result->corpus_result(),
			'transaction'    => array( 'before' => array(), 'after' => array() ),
		),
		array(
			'schema_version' => 1,
			'sequence'       => 3,
			'scenario'       => 'core.options.load-alloptions-fallback',
			'query'          => $alloptions_query,
			'result'         => $alloptions_result->corpus_result(),
			'transaction'    => array( 'before' => array(), 'after' => array() ),
		),
		array(
			'schema_version' => 1,
			'sequence'       => 4,
			'scenario'       => 'core.options.prime-caches',
			'query'          => $prime_query,
			'result'         => $prime_result->corpus_result(),
			'transaction'    => array( 'before' => array(), 'after' => array() ),
		),
	),
);
$fixture = json_decode( (string) file_get_contents( __DIR__ . '/fixtures/query-corpus/mdi-native-options-v1.json' ), true, 512, JSON_THROW_ON_ERROR );
$comparison = WP_Markdown_Query_Compatibility_Comparator::compare( $fixture, $actual );
$catalogue_path = $root . '/_indexes/options.json';
$persisted_catalogue = json_decode( (string) file_get_contents( $catalogue_path ), true, 512, JSON_THROW_ON_ERROR );
$persisted_entries = array_column( $persisted_catalogue['entries'], null, 'filename' );
$catalogued_runtime = WP_Markdown_Native_Runtime_Factory::runtime( $root, 'wp_' );
$catalogued_rows = $catalogued_runtime->execute( new WP_Markdown_Query_Request( $alloptions_query ) )->wpdb_state()['last_result'];

// A same-size, same-mtime atomic replacement must invalidate persisted rows.
$disabled_path = $root . '/_options/disabled.json';
$disabled_stat = stat( $disabled_path );
$disabled_raw = (string) file_get_contents( $disabled_path );
$replacement_raw = str_replace( '"option_value":"disabled"', '"option_value":"altered!"', $disabled_raw );
$replacement_path = $disabled_path . '.replacement';
file_put_contents( $replacement_path, $replacement_raw );
touch( $replacement_path, (int) $disabled_stat['mtime'] );
rename( $replacement_path, $disabled_path );
$replaced_runtime = WP_Markdown_Native_Runtime_Factory::runtime( $root, 'wp_' );
$replaced_rows = $replaced_runtime->execute( new WP_Markdown_Query_Request( $alloptions_query ) )->wpdb_state()['last_result'];
$replaced_values = array_column( array_map( 'get_object_vars', $replaced_rows ), 'option_value', 'option_name' );

file_put_contents( $catalogue_path, '{' );
$corrupt_catalogue_runtime = WP_Markdown_Native_Runtime_Factory::runtime( $root, 'wp_' );
$corrupt_catalogue_result = $corrupt_catalogue_runtime->execute( new WP_Markdown_Query_Request( $alloptions_query ) );

$state = $result->wpdb_state();
$projection = $runtime->execute( new WP_Markdown_Query_Request( "SELECT `option_name`, option_id, autoload FROM `wp_options` WHERE `option_name` = 'siteurl'" ) );
$projection_state = $projection->wpdb_state();
$missing = $runtime->execute( new WP_Markdown_Query_Request( "SELECT option_value FROM wp_options WHERE option_name = 'missing' LIMIT 1" ) );
$zero_limit = $runtime->execute( new WP_Markdown_Query_Request( "SELECT option_value FROM wp_options WHERE option_name = 'siteurl' LIMIT 0" ) );
$unsupported = array(
	$runtime->execute( new WP_Markdown_Query_Request( "SELECT unsupported_column FROM wp_options WHERE option_name = 'siteurl'" ) ),
	$runtime->execute( new WP_Markdown_Query_Request( "SELECT option_value FROM wp_posts WHERE option_name = 'siteurl'" ) ),
	$runtime->execute( new WP_Markdown_Query_Request( "SELECT option_value FROM wp_options WHERE option_name = 0" ) ),
	$runtime->execute( new WP_Markdown_Query_Request( "SELECT option_value FROM wp_options WHERE option_name = 'site\\qurl'" ) ),
);
$custom_prefix_runtime = WP_Markdown_Native_Runtime_Factory::runtime( $root, 'wp_2_' );
$custom_prefix = $custom_prefix_runtime->execute( new WP_Markdown_Query_Request( "SELECT option_value FROM wp_2_options WHERE option_name = 'siteurl'", 'wp_2_' ) );
$like_option = $runtime->execute( new WP_Markdown_Query_Request( "SELECT option_value FROM wp_options WHERE option_name LIKE 'site%'" ) );
$escaped = $runtime->execute( new WP_Markdown_Query_Request( "SELECT option_value FROM wp_options WHERE option_name = 'tab\\tback\\\\slash'" ) );
$case_insensitive_option = $runtime->execute( new WP_Markdown_Query_Request( "SELECT option_value FROM wp_options WHERE option_name = 'SITEURL'" ) );
$autoload_subset = $runtime->execute( new WP_Markdown_Query_Request( "SELECT option_name FROM wp_options WHERE autoload IN ('on', 'yes') LIMIT 1" ) );
$alloptions_limited = $runtime->execute( new WP_Markdown_Query_Request( 'SELECT option_name FROM wp_options LIMIT 2' ) );
$conjunctive = $runtime->execute( new WP_Markdown_Query_Request( "SELECT option_value FROM wp_options WHERE autoload = 'on' AND option_name = 'siteurl' LIMIT 1" ) );
$conjunctive_missing = $runtime->execute( new WP_Markdown_Query_Request( "SELECT option_value FROM wp_options WHERE autoload = 'off' AND option_name = 'siteurl' LIMIT 1" ) );
$autoload_state = $autoload_result->wpdb_state();
$autoload_unsupported = array(
	$runtime->execute( new WP_Markdown_Query_Request( "SELECT option_name FROM wp_options WHERE autoload IN ('off')" ) ),
	$runtime->execute( new WP_Markdown_Query_Request( "SELECT option_name FROM wp_options WHERE autoload = 'on'" ) ),
);
$autoload_duplicates = $runtime->execute( new WP_Markdown_Query_Request( "SELECT option_name FROM wp_options WHERE autoload IN ('on', 'on')" ) );
$database = new WP_Markdown_Native_WPDB( $runtime );
$insert_cron = $runtime->execute( new WP_Markdown_Query_Request( "INSERT INTO `wp_options` (`option_name`, `option_value`, `autoload`) VALUES ('cron', 'first', 'on') ON DUPLICATE KEY UPDATE `option_name` = VALUES(`option_name`), `option_value` = VALUES(`option_value`), `autoload` = VALUES(`autoload`)" ) );
$insert_cron_state = $insert_cron->wpdb_state();
$read_cron = $runtime->execute( new WP_Markdown_Query_Request( "SELECT option_id, option_value, autoload FROM wp_options WHERE option_name = 'cron' LIMIT 1" ) );
$update_cron = $runtime->execute( new WP_Markdown_Query_Request( "INSERT INTO wp_options (option_value, autoload, option_name) VALUES ('second', 'off', 'cron') ON DUPLICATE KEY UPDATE option_value = VALUES(option_value), autoload = VALUES(autoload), option_name = VALUES(option_name)" ) );
$noop_cron = $runtime->execute( new WP_Markdown_Query_Request( "INSERT INTO wp_options (option_name, option_value, autoload) VALUES ('cron', 'second', 'off') ON DUPLICATE KEY UPDATE option_name = VALUES(option_name), option_value = VALUES(option_value), autoload = VALUES(autoload)" ) );
$read_updated_cron = $runtime->execute( new WP_Markdown_Query_Request( "SELECT option_id, option_value, autoload FROM wp_options WHERE option_name = 'cron' LIMIT 1" ) );
$direct_update_cron = $runtime->execute( new WP_Markdown_Query_Request( "UPDATE `wp_options` SET `option_value` = 'third', `autoload` = 'auto-off' WHERE `option_name` = 'cron'" ) );
$noop_direct_update_cron = $runtime->execute( new WP_Markdown_Query_Request( "UPDATE wp_options SET option_value = 'third', autoload = 'auto-off' WHERE option_name = 'cron'" ) );
$conditional_update_cron = $runtime->execute( new WP_Markdown_Query_Request( "UPDATE wp_options SET option_value = 'fourth' WHERE option_name = 'cron' AND option_value = 'THIRD '" ) );
$stale_conditional_update_cron = $runtime->execute( new WP_Markdown_Query_Request( "UPDATE wp_options SET option_value = 'stale' WHERE option_name = 'cron' AND option_value = 'THIRD'" ) );
$binary_mismatch_conditional_update_cron = $runtime->execute( new WP_Markdown_Query_Request( "UPDATE wp_options SET option_value = 'binary-stale' WHERE option_name = 'cron' AND BINARY option_value = 'FOURTH'" ) );
$binary_conditional_update_cron = $runtime->execute( new WP_Markdown_Query_Request( "UPDATE wp_options SET option_value = 'binary-fourth' WHERE option_name = 'cron' AND BINARY option_value = 'fourth'" ) );
$unsupported_collation_conditional_update_cron = $runtime->execute( new WP_Markdown_Query_Request( "UPDATE wp_options SET option_value = 'unicode-stale' WHERE option_name = 'cron' AND option_value = 'caf" . chr( 195 ) . chr( 169 ) . "'" ) );
$read_direct_updated_cron = $runtime->execute( new WP_Markdown_Query_Request( "SELECT option_id, option_value, autoload FROM wp_options WHERE option_name = 'cron' LIMIT 1" ) );
$reopened_runtime = WP_Markdown_Native_Runtime_Factory::runtime( $root, 'wp_' );
$read_persisted_cron = $reopened_runtime->execute( new WP_Markdown_Query_Request( "SELECT option_id, option_value, autoload FROM wp_options WHERE option_name = 'cron' LIMIT 1" ) );
$missing_direct_update = $runtime->execute( new WP_Markdown_Query_Request( "UPDATE wp_options SET option_value = 'missing' WHERE option_name = 'not_present'" ) );
$stale_delete_cron = $runtime->execute( new WP_Markdown_Query_Request( "DELETE FROM `wp_options` WHERE `option_name` = 'cron' AND `option_value` = 'not-the-owner'" ) );
$delete_cron = $runtime->execute( new WP_Markdown_Query_Request( "DELETE FROM `wp_options` WHERE `option_name` = 'cron' AND `option_value` = 'binary-fourth'" ) );
$delete_missing = $runtime->execute( new WP_Markdown_Query_Request( "DELETE FROM wp_options WHERE option_name = 'not_present'" ) );
$partial_upsert = $runtime->execute( new WP_Markdown_Query_Request( "INSERT INTO wp_options (option_name, option_value, autoload) VALUES ('partial', 'first', 'on') ON DUPLICATE KEY UPDATE option_value = VALUES(option_value)" ) );
$partial_upsert_update = $runtime->execute( new WP_Markdown_Query_Request( "INSERT INTO wp_options (option_name, option_value, autoload) VALUES ('partial', 'second', 'off') ON DUPLICATE KEY UPDATE option_value = VALUES(option_value)" ) );
$read_partial_preserved = $runtime->execute( new WP_Markdown_Query_Request( "SELECT option_value, autoload FROM wp_options WHERE option_name = 'partial' LIMIT 1" ) );
$run_control_upsert = $runtime->execute( new WP_Markdown_Query_Request( "INSERT INTO wp_options (option_name, option_value, autoload) VALUES ('partial', 'third', 'on') ON DUPLICATE KEY UPDATE option_value = VALUES(option_value), autoload = 'no'" ) );
$read_partial_upsert = $runtime->execute( new WP_Markdown_Query_Request( "SELECT option_id, option_value, autoload FROM wp_options WHERE option_name = 'partial' LIMIT 1" ) );
$unsupported_upsert = $runtime->execute( new WP_Markdown_Query_Request( "INSERT INTO wp_options (option_name, option_value, autoload) VALUES ('invalid', 'value', 'on') ON DUPLICATE KEY UPDATE autoload = VALUES(option_value)" ) );
$cron_path = $root . '/_options/cron.json';
$cron_temp_files = glob( $cron_path . '.tmp-*' ) ?: array();
$wpdb_upsert = $database->query( "INSERT INTO wp_options (option_name, option_value, autoload) VALUES ('wpdb_native', 'value', 'on') ON DUPLICATE KEY UPDATE option_value = VALUES(option_value), autoload = 'no'" );
$wpdb_upsert_state = array( 'rows_affected' => $database->rows_affected, 'insert_id' => $database->insert_id );
unlink( $root . '/_options/wpdb_native.json' );
$plain_insert = $runtime->execute( new WP_Markdown_Query_Request( "INSERT INTO wp_options (option_name, option_value, autoload) VALUES ('installing_lock', 123456, 'no')" ) );
$plain_insert_state = $plain_insert->wpdb_state();
$read_plain_insert = $runtime->execute( new WP_Markdown_Query_Request( "SELECT option_id, option_value, autoload FROM wp_options WHERE option_name = 'installing_lock' LIMIT 1" ) );
$duplicate_plain_insert = $runtime->execute( new WP_Markdown_Query_Request( "INSERT INTO wp_options (option_name, option_value, autoload) VALUES ('INSTALLING_LOCK', 654321, 'no')" ) );
unlink( $root . '/_options/installing_lock.json' );
$prepared_query = $database->prepare( "SELECT option_value FROM {$database->options} WHERE option_name = %s LIMIT 1", 'siteurl' );
$wpdb_row = $database->get_row( $prepared_query );
$wpdb_var = $database->get_var( $prepared_query );
$wpdb_results = $database->get_results( "SELECT option_name, option_value FROM {$database->options} WHERE option_name = 'siteurl'" );
$wpdb_columns = $database->get_col_info( 'name' );
$wpdb_alloptions = $database->get_results( $autoload_query );
$wpdb_alloptions_fallback = $database->get_results( $alloptions_query );
$wpdb_primed = $database->get_results( $prime_query );
$wpdb_unsupported = $database->query( 'SELECT MDI_UNSUPPORTED_FUNCTION(option_value) FROM wp_options' );
$wpdb_unsupported_diagnostic = $database->last_runtime_diagnostic;
$GLOBALS['mdi_native_query_filter'] = static fn( string $sql ): string => str_replace( "'siteurl'", "'missing'", $sql );
$wpdb_filtered = $database->query( $prepared_query );
$GLOBALS['mdi_native_query_filter'] = null;

$write_option( 'cas-race', array( 'option_id' => 8, 'option_name' => 'cas-race', 'option_value' => 'pending', 'autoload' => 'off' ) );
$cas_workers = array();
$cas_worker_pipes = array();
foreach ( array( 'winner-one', 'winner-two' ) as $replacement ) {
	$worker_pipes = array();
	$cas_workers[] = proc_open(
		escapeshellarg( PHP_BINARY ) . ' ' . escapeshellarg( __DIR__ . '/native-option-cas-worker.php' ) . ' ' . escapeshellarg( $root ) . ' ' . escapeshellarg( $replacement ),
		array( 0 => array( 'pipe', 'r' ), 1 => array( 'pipe', 'w' ), 2 => array( 'pipe', 'w' ) ),
		$worker_pipes
	);
	$cas_worker_pipes[] = $worker_pipes;
}
$cas_results = array();
$cas_outputs = array();
foreach ( $cas_workers as $index => $worker ) {
	if ( ! is_resource( $worker ) || ! isset( $cas_worker_pipes[ $index ] ) ) {
		$cas_results[] = false;
		continue;
	}
	$worker_pipes = $cas_worker_pipes[ $index ];
	fclose( $worker_pipes[0] );
	$cas_outputs[] = rtrim( (string) stream_get_contents( $worker_pipes[1] ) );
	stream_get_contents( $worker_pipes[2] );
	fclose( $worker_pipes[1] );
	fclose( $worker_pipes[2] );
	$cas_results[] = 0 === proc_close( $worker );
}
$cas_race = $runtime->execute( new WP_Markdown_Query_Request( "SELECT option_value FROM wp_options WHERE option_name = 'cas-race'" ) );

$insert_ignore_workers = array();
$insert_ignore_pipes = array();
foreach ( array( 'winner-one', 'winner-two' ) as $value ) {
	$worker_pipes = array();
	$insert_ignore_workers[] = proc_open(
		escapeshellarg( PHP_BINARY ) . ' ' . escapeshellarg( __DIR__ . '/native-option-cas-worker.php' ) . ' ' . escapeshellarg( $root ) . ' ' . escapeshellarg( $value ) . ' insert-ignore',
		array( 0 => array( 'pipe', 'r' ), 1 => array( 'pipe', 'w' ), 2 => array( 'pipe', 'w' ) ),
		$worker_pipes
	);
	$insert_ignore_pipes[] = $worker_pipes;
}
$insert_ignore_outputs = array();
$insert_ignore_results = array();
foreach ( $insert_ignore_workers as $index => $worker ) {
	$worker_pipes = $insert_ignore_pipes[ $index ];
	fclose( $worker_pipes[0] );
	$insert_ignore_outputs[] = rtrim( (string) stream_get_contents( $worker_pipes[1] ) );
	stream_get_contents( $worker_pipes[2] );
	fclose( $worker_pipes[1] );
	fclose( $worker_pipes[2] );
	$insert_ignore_results[] = 0 === proc_close( $worker );
}
$insert_ignore_race = $runtime->execute( new WP_Markdown_Query_Request( "SELECT option_value, autoload FROM wp_options WHERE option_name = 'insert-ignore-race'" ) );

$lock_sql = static fn( int $value, int $stale, string $name = 'agents_lock' ): string => "INSERT INTO `wp_options` (option_name, option_value, autoload) VALUES ('{$name}', '{$value}', 'no') ON DUPLICATE KEY UPDATE option_value = IF( CAST( option_value AS UNSIGNED ) <= {$stale}, VALUES(option_value), option_value )";
$lock_take = static fn( int $value, int $stale ): mixed => $runtime->execute( new WP_Markdown_Query_Request( $lock_sql( $value, $stale ) ) )->return_value();
$lock_value = static fn( string $name ): ?string => $runtime->execute( new WP_Markdown_Query_Request( "SELECT option_value FROM wp_options WHERE option_name = '{$name}'" ) )->wpdb_state()['last_result'][0]->option_value ?? null;
$lock_steps = array( $lock_take( 1000, 940 ), $lock_take( 1010, 950 ), $lock_value( 'agents_lock' ), $lock_take( 2000, 1000 ), $lock_value( 'agents_lock' ), $lock_take( 2000, 2000 ) );
$runtime->execute( new WP_Markdown_Query_Request( $lock_sql( -5, 940, 'negative_lock' ) ) );
$negative_lock = $runtime->execute( new WP_Markdown_Query_Request( $lock_sql( 1, 940, 'negative_lock' ) ) );
$lease = static fn( string $value, int $now, string $else = 'ELSE option_value' ): WP_Markdown_Query_Result => $runtime->execute( new WP_Markdown_Query_Request( "INSERT INTO wp_options (option_name, option_value, autoload) VALUES ('lease', '{$value}', 'no') ON DUPLICATE KEY UPDATE option_value = CASE WHEN CAST(SUBSTR(option_value, 1, 10) AS UNSIGNED) <= {$now} THEN '{$value}' {$else} END" ) );
$lease_steps = array( $lease( '1000000100|a', 1000000000 )->return_value(), $lease( '1000000200|b', 1000000050 )->return_value(), $lock_value( 'lease' ), $lease( '1000000300|c', 1000000100 )->return_value(), $lease( 'null', 1, '' )->diagnostic()['reason'] ?? null, $lock_value( 'lease' ) );
$free_lock_race = mdi_native_contend( $runtime, $root, array_map( static fn( int $value ): string => $lock_sql( $value, 2940, 'race_lock' ), range( 3001, 3004 ) ) );
$stale_lock_race = mdi_native_contend( $runtime, $root, array_map( static fn( int $value ): string => $lock_sql( $value, 3940, 'race_lock' ), range( 4001, 4004 ) ) );
$unsupported_locks = array_map(
	static fn( string $assignment ): ?string => $runtime->execute( new WP_Markdown_Query_Request( "INSERT INTO wp_options (option_name, option_value, autoload) VALUES ('agents_lock', '9', 'no') ON DUPLICATE KEY UPDATE {$assignment}" ) )->diagnostic()['reason'] ?? null,
	array( 'option_value = IF( CAST( option_value AS UNSIGNED ) > 1, VALUES(option_value), option_value )', 'option_value = IF( option_value <= 1, VALUES(option_value), option_value )', 'option_value = option_value + 1' )
);

$run_control_runtime = WP_Markdown_Native_Runtime_Factory::runtime( $root );
$run_control_query = static fn( string $sql ): WP_Markdown_Query_Result => $run_control_runtime->execute( new WP_Markdown_Query_Request( $sql ) );
$commit_lock_name = '_agents_api_run_lock_commit';
$commit_lock_token = '{"token":"commit-token","expires_at":9999999999}';
$commit_refreshed_token = '{"token":"commit-token","expires_at":9999999999.5}';
$commit_insert = $run_control_query( "INSERT IGNORE INTO wp_options (option_name, option_value, autoload) VALUES ('{$commit_lock_name}', '{$commit_lock_token}', 'no')" );
$commit_begin = $run_control_query( 'START TRANSACTION' );
$commit_locked = $run_control_query( "SELECT option_value FROM wp_options WHERE option_name = '{$commit_lock_name}' FOR UPDATE" );
$commit_refresh = $run_control_query( "UPDATE wp_options SET option_value = '{$commit_refreshed_token}', autoload = 'no' WHERE option_name = '{$commit_lock_name}' AND option_value = '{$commit_lock_token}'" );
$commit_state_write = $run_control_query( "INSERT INTO wp_options (option_name, option_value, autoload) VALUES ('agents_api_run_state_commit', 'committed-state', 'no') ON DUPLICATE KEY UPDATE option_value = VALUES(option_value), autoload = 'no'" );
$commit = $run_control_query( 'COMMIT' );
$committed_state = $run_control_query( "SELECT option_value FROM wp_options WHERE option_name = 'agents_api_run_state_commit'" );
$commit_release = $run_control_query( "DELETE FROM wp_options WHERE option_name = '{$commit_lock_name}' AND option_value = '{$commit_refreshed_token}'" );
$committed_lock = $run_control_query( "SELECT option_value FROM wp_options WHERE option_name = '{$commit_lock_name}'" );

$rollback_lock_name = '_agents_api_run_lock_rollback';
$rollback_lock_token = '{"token":"rollback-token","expires_at":9999999999}';
$rollback_refreshed_token = '{"token":"rollback-token","expires_at":9999999999.5}';
$rollback_insert = $run_control_query( "INSERT IGNORE INTO wp_options (option_name, option_value, autoload) VALUES ('{$rollback_lock_name}', '{$rollback_lock_token}', 'no')" );
$rollback_begin = $run_control_query( 'START TRANSACTION' );
$rollback_locked = $run_control_query( "SELECT option_value FROM wp_options WHERE option_name = '{$rollback_lock_name}' FOR UPDATE" );
$rollback_refresh = $run_control_query( "UPDATE wp_options SET option_value = '{$rollback_refreshed_token}', autoload = 'no' WHERE option_name = '{$rollback_lock_name}' AND option_value = '{$rollback_lock_token}'" );
$rollback_state_write = $run_control_query( "INSERT INTO wp_options (option_name, option_value, autoload) VALUES ('agents_api_run_state_rollback', 'rolled-back-state', 'no') ON DUPLICATE KEY UPDATE option_value = VALUES(option_value), autoload = 'no'" );
$rollback = $run_control_query( 'ROLLBACK' );
$restored_lock = $run_control_query( "SELECT option_value FROM wp_options WHERE option_name = '{$rollback_lock_name}'" );
$rolled_back_state = $run_control_query( "SELECT option_value FROM wp_options WHERE option_name = 'agents_api_run_state_rollback'" );
$stale_rollback_release = $run_control_query( "DELETE FROM wp_options WHERE option_name = '{$rollback_lock_name}' AND option_value = '{$rollback_refreshed_token}'" );
$rollback_release = $run_control_query( "DELETE FROM wp_options WHERE option_name = '{$rollback_lock_name}' AND option_value = '{$rollback_lock_token}'" );

$write_option( 'spaced option', array( 'option_id' => 7, 'option_name' => 'spaced option', 'option_value' => 'spaced', 'autoload' => 'off' ) );
$case_insensitive_hashed_option = $runtime->execute( new WP_Markdown_Query_Request( "SELECT option_value FROM wp_options WHERE option_name = 'SPACED OPTION'" ) );
$write_option( 'other option', '{' );
$missing_hashed_option = $runtime->execute( new WP_Markdown_Query_Request( "SELECT option_value FROM wp_options WHERE option_name = 'missing option'" ) );
$write_option( 'broken', '{' );
$malformed = $runtime->execute( new WP_Markdown_Query_Request( "SELECT option_value FROM wp_options WHERE option_name = 'broken'" ) );
$malformed_bulk = $runtime->execute( new WP_Markdown_Query_Request( $autoload_query ) );
$exact_list_ignores_unrelated_malformed = $runtime->execute( new WP_Markdown_Query_Request( "SELECT option_name FROM wp_options WHERE option_name IN ('siteurl','missing')" ) );
$write_option( 'invalid-row', array( 'option_id' => -1, 'option_name' => 'invalid-row', 'option_value' => 'invalid', 'autoload' => str_repeat( 'x', 21 ) ) );
$invalid_row = $runtime->execute( new WP_Markdown_Query_Request( "SELECT option_value FROM wp_options WHERE option_name = 'invalid-row'" ) );
$write_option( 'SPACED OPTION', array( 'option_id' => 8, 'option_name' => 'SPACED OPTION', 'option_value' => 'duplicate', 'autoload' => 'off' ) );
$duplicate_hashed_option = $runtime->execute( new WP_Markdown_Query_Request( "SELECT option_value FROM wp_options WHERE option_name = 'Spaced Option'" ) );
$outside = dirname( $root ) . '/mdi-native-outside-' . bin2hex( random_bytes( 4 ) ) . '.json';
file_put_contents( $outside, json_encode( array( 'option_id' => 7, 'option_name' => 'hardlinked', 'option_value' => 'unsafe', 'autoload' => 'on' ), JSON_THROW_ON_ERROR ) );
$symlink_supported = function_exists( 'symlink' ) && @symlink( $outside, $root . '/_options/linked.json' );
$unsafe = $symlink_supported ? $runtime->execute( new WP_Markdown_Query_Request( "SELECT option_value FROM wp_options WHERE option_name = 'linked'" ) ) : null;
$hardlink_supported = function_exists( 'link' ) && @link( $outside, $root . '/_options/hardlinked.json' );
$unsafe_hardlink = $hardlink_supported ? $runtime->execute( new WP_Markdown_Query_Request( "SELECT option_value FROM wp_options WHERE option_name = 'hardlinked'" ) ) : null;

$checks = array(
	'committed corpus matches native result' => $comparison['compatible'],
	'the persisted catalogue retains full rows only for hot autoload options' => is_array( $persisted_entries['siteurl.json']['row'] ?? null )
		&& null === ( $persisted_entries['disabled.json']['row'] ?? null )
		&& 'off' === ( $persisted_entries['disabled.json']['autoload'] ?? null ),
	'a cold runtime restores the verified option catalogue' => 6 === count( $catalogued_rows ),
	'same-size same-mtime option replacement invalidates the catalogue' => strlen( $disabled_raw ) === strlen( $replacement_raw )
		&& 'altered!' === ( $replaced_values['disabled'] ?? null ),
	'a corrupt option catalogue falls back to canonical files' => 6 === $corrupt_catalogue_result->return_value(),
	'wpdb state preserves row and native metadata shape' => 1 === $result->return_value() && 1 === $state['num_rows'] && 'https://example.test' === ( $state['last_result'][0]->option_value ?? null ) && 'option_value' === ( $state['col_info'][0]->name ?? null ) && 252 === ( $state['col_info'][0]->type ?? null ),
	'projection order and MySQL string scalars are preserved' => array( 'option_name', 'option_id', 'autoload' ) === array_map( static fn( object $column ): string => $column->name, $projection_state['col_info'] ) && '1' === ( $projection_state['last_result'][0]->option_id ?? null ),
	'missing options succeed with an empty result' => 0 === $missing->return_value() && 0 === $missing->wpdb_state()['num_rows'],
	'limit zero succeeds with an empty result' => 0 === $zero_limit->return_value() && 0 === $zero_limit->wpdb_state()['num_rows'],
	'configured table prefixes are exact' => 1 === $custom_prefix->return_value(),
	'supported MySQL literal escapes resolve exact option names' => 'escaped' === ( $escaped->wpdb_state()['last_result'][0]->option_value ?? null ),
	'ASCII option identities use case-insensitive WordPress collation' => 'https://example.test' === ( $case_insensitive_option->wpdb_state()['last_result'][0]->option_value ?? null ),
	'hashed ASCII option identities use case-insensitive WordPress collation' => 'spaced' === ( $case_insensitive_hashed_option->wpdb_state()['last_result'][0]->option_value ?? null ),
	'missing hashed ASCII option identities succeed with an empty result' => 0 === $missing_hashed_option->return_value(),
	'bulk autoload rows preserve option-id and projection order' => array( 'siteurl', 'blogname', 'automatic', 'legacy' ) === array_map( static fn( object $row ): string => $row->option_name, $autoload_state['last_result'] ) && array( 'option_name', 'option_value' ) === array_map( static fn( object $column ): string => $column->name, $autoload_state['col_info'] ),
	'autoload subsets and limits remain bounded' => 1 === $autoload_subset->return_value() && 'siteurl' === ( $autoload_subset->wpdb_state()['last_result'][0]->option_name ?? null ),
	'duplicate allowed autoload values retain SQL set semantics' => 1 === $autoload_duplicates->return_value() && 'siteurl' === ( $autoload_duplicates->wpdb_state()['last_result'][0]->option_name ?? null ),
	'alloptions fallback remains bounded and ordered' => 2 === $alloptions_limited->return_value() && array( 'siteurl', $escaped_name ) === array_map( static fn( object $row ): string => $row->option_name, $alloptions_limited->wpdb_state()['last_result'] ),
	'indexed option names push down while non-indexed conjunctions filter in PHP' => 'https://example.test' === ( $conjunctive->wpdb_state()['last_result'][0]->option_value ?? null )
		&& 0 === $conjunctive_missing->return_value()
		&& array( 'option_value' ) === array_map( static fn( object $column ): string => $column->name, $conjunctive->wpdb_state()['col_info'] ),
	'option-name lists deduplicate, omit missing rows, and preserve option-id order' => array( 'siteurl', 'legacy' ) === array_map( static fn( object $row ): string => $row->option_name, $prime_result->wpdb_state()['last_result'] ),
	'unsupported autoload predicates and values fail closed' => array_reduce( $autoload_unsupported, static fn( bool $valid, WP_Markdown_Query_Result $candidate ): bool => $valid && false === $candidate->return_value() && 'markdown_db_native_unsupported_query' === ( $candidate->diagnostic()['code'] ?? null ), true ),
	'wpdb helpers consume native result state without a connection' => 'https://example.test' === ( $wpdb_row->option_value ?? null ) && 'https://example.test' === $wpdb_var && 'siteurl' === ( $wpdb_results[0]->option_name ?? null ) && array( 'option_name', 'option_value' ) === $wpdb_columns,
	'canonical option upserts atomically insert, update, and retain identities' => 1 === $insert_cron->return_value()
		&& 1 === $insert_cron_state['rows_affected']
		&& 7 === $insert_cron_state['insert_id']
		&& '7' === ( $read_cron->wpdb_state()['last_result'][0]->option_id ?? null )
		&& 'first' === ( $read_cron->wpdb_state()['last_result'][0]->option_value ?? null )
		&& 2 === $update_cron->return_value()
		&& 0 === $noop_cron->return_value()
		&& '7' === ( $read_updated_cron->wpdb_state()['last_result'][0]->option_id ?? null )
		&& 'second' === ( $read_updated_cron->wpdb_state()['last_result'][0]->option_value ?? null )
		&& 'off' === ( $read_updated_cron->wpdb_state()['last_result'][0]->autoload ?? null )
		&& array() === $cron_temp_files,
	'canonical option updates mutate exact existing identities only' => 1 === $direct_update_cron->return_value()
		&& 0 === $noop_direct_update_cron->return_value()
		&& 1 === $conditional_update_cron->return_value()
		&& 0 === $stale_conditional_update_cron->return_value()
		&& 0 === $binary_mismatch_conditional_update_cron->return_value()
		&& 1 === $binary_conditional_update_cron->return_value()
		&& false === $unsupported_collation_conditional_update_cron->return_value()
		&& 'unsupported_option_collation' === ( $unsupported_collation_conditional_update_cron->diagnostic()['reason'] ?? null )
		&& 'binary-fourth' === ( $read_direct_updated_cron->wpdb_state()['last_result'][0]->option_value ?? null )
		&& 0 === $missing_direct_update->return_value()
		&& '7' === ( $read_direct_updated_cron->wpdb_state()['last_result'][0]->option_id ?? null )
		&& 'binary-fourth' === ( $read_direct_updated_cron->wpdb_state()['last_result'][0]->option_value ?? null )
		&& 'auto-off' === ( $read_direct_updated_cron->wpdb_state()['last_result'][0]->autoload ?? null )
		&& 'binary-fourth' === ( $read_persisted_cron->wpdb_state()['last_result'][0]->option_value ?? null ),
	'independent CAS contenders serialize to one affected row and one winner' => array( '0', '1' ) === ( sort( $cas_outputs, SORT_STRING ) ? $cas_outputs : array() )
		&& array( true, true ) === $cas_results
		&& in_array( $cas_race->wpdb_state()['last_result'][0]->option_value ?? null, array( 'winner-one', 'winner-two' ), true ),
	'INSERT IGNORE contenders serialize, retain one row, and suppress duplicate errors' => array( '0', '1' ) === ( sort( $insert_ignore_outputs, SORT_STRING ) ? $insert_ignore_outputs : array() )
		&& array( true, true ) === $insert_ignore_results
		&& in_array( $insert_ignore_race->wpdb_state()['last_result'][0]->option_value ?? null, array( 'winner-one', 'winner-two' ), true )
		&& 'no' === ( $insert_ignore_race->wpdb_state()['last_result'][0]->autoload ?? null ),
	'conditional option upserts insert, refuse a held lock, and replace a stale one' => array( 1, 0, '1000', 2, '2000', 0 ) === $lock_steps,
	'a CASE lease is taken when free, kept while live, replaced once expired, and never NULL' => array( 1, 0, '1000000100|a', 2, 'invalid_option_row', '1000000300|c' ) === $lease_steps,
	'unsigned casts wrap negative option values above every bound' => 0 === $negative_lock->return_value(),
	'exactly one process takes a free lock' => array( '0', '0', '0', '1' ) === $free_lock_race,
	'exactly one process takes over a stale lock' => array( '0', '0', '0', '2' ) === $stale_lock_race,
	'other conditional option upserts fail closed' => array_fill( 0, 3, 'unsupported_option_upsert' ) === $unsupported_locks,
	'AgentsAPI option run-control commit sequence preserves lock fencing and state' => 1 === $commit_insert->return_value()
		&& 0 === $commit_begin->return_value()
		&& $commit_lock_token === ( $commit_locked->wpdb_state()['last_result'][0]->option_value ?? null )
		&& 1 === $commit_refresh->return_value()
		&& 1 === $commit_state_write->return_value()
		&& 0 === $commit->return_value()
		&& 'committed-state' === ( $committed_state->wpdb_state()['last_result'][0]->option_value ?? null )
		&& 1 === $commit_release->return_value()
		&& 0 === $committed_lock->return_value(),
	'AgentsAPI option run-control rollback restores state and the original release fence' => 1 === $rollback_insert->return_value()
		&& 0 === $rollback_begin->return_value()
		&& $rollback_lock_token === ( $rollback_locked->wpdb_state()['last_result'][0]->option_value ?? null )
		&& 1 === $rollback_refresh->return_value()
		&& 1 === $rollback_state_write->return_value()
		&& 0 === $rollback->return_value()
		&& $rollback_lock_token === ( $restored_lock->wpdb_state()['last_result'][0]->option_value ?? null )
		&& 0 === $rolled_back_state->return_value()
		&& 0 === $stale_rollback_release->return_value()
		&& 1 === $rollback_release->return_value(),
	'exact option deletes remove canonical rows and preserve missing-row semantics' => 1 === $delete_cron->return_value()
		&& 1 === $delete_cron->wpdb_state()['rows_affected']
		&& 0 === $stale_delete_cron->return_value()
		&& 0 === $delete_missing->return_value()
		&& ! file_exists( $cron_path ),
	'partial option upserts preserve unassigned existing fields and identities' => 1 === $partial_upsert->return_value()
		&& 2 === $partial_upsert_update->return_value()
		&& 'second' === ( $read_partial_preserved->wpdb_state()['last_result'][0]->option_value ?? null )
		&& 'on' === ( $read_partial_preserved->wpdb_state()['last_result'][0]->autoload ?? null )
		&& 2 === $run_control_upsert->return_value()
		&& '8' === ( $read_partial_upsert->wpdb_state()['last_result'][0]->option_id ?? null )
		&& 'third' === ( $read_partial_upsert->wpdb_state()['last_result'][0]->option_value ?? null )
		&& 'no' === ( $read_partial_upsert->wpdb_state()['last_result'][0]->autoload ?? null ),
	'option mutations fail closed for non-deterministic duplicate assignments' => false === $unsupported_upsert->return_value()
		&& 'unsupported_option_upsert' === ( $unsupported_upsert->diagnostic()['reason'] ?? null )
		&& ! file_exists( $root . '/_options/invalid.json' ),
	'plain canonical option inserts preserve integer values and reject duplicate collated identities' => 1 === $plain_insert->return_value()
		&& 1 === $plain_insert_state['rows_affected']
		&& 10 === $plain_insert_state['insert_id']
		&& '123456' === ( $read_plain_insert->wpdb_state()['last_result'][0]->option_value ?? null )
		&& 'no' === ( $read_plain_insert->wpdb_state()['last_result'][0]->autoload ?? null )
		&& false === $duplicate_plain_insert->return_value()
		&& 'duplicate_key' === ( $duplicate_plain_insert->diagnostic()['reason'] ?? null ),
	'wpdb exposes native mutation affected rows and insert identity' => 1 === $wpdb_upsert
		&& 1 === $wpdb_upsert_state['rows_affected']
		&& 9 === $wpdb_upsert_state['insert_id'],
	'wpdb get_results consumes the core alloptions query' => 4 === count( $wpdb_alloptions ) && 'legacy' === ( $wpdb_alloptions[3]->option_name ?? null ),
	'wpdb get_results consumes the core alloptions fallback' => 7 === count( $wpdb_alloptions_fallback ) && 'disabled' === ( $wpdb_alloptions_fallback[5]->option_name ?? null ),
	'wpdb get_results consumes option cache priming queries' => 2 === count( $wpdb_primed ) && 'siteurl' === ( $wpdb_primed[0]->option_name ?? null ),
	'wpdb facade exposes structured unsupported-query failures' => false === $wpdb_unsupported && 'markdown_db_native_unsupported_query' === ( $wpdb_unsupported_diagnostic['code'] ?? null ),
	'wpdb query filters run before execution and last_query capture' => 0 === $wpdb_filtered && str_contains( (string) $database->last_query, "'missing'" ),
	'option_name LIKE scans ASCII prefixes' => 'https://example.test' === ( $like_option->wpdb_state()['last_result'][0]->option_value ?? null ),
	'unsupported queries fail without partial results' => array_reduce( $unsupported, static fn( bool $valid, WP_Markdown_Query_Result $candidate ): bool => $valid && false === $candidate->return_value() && array() === $candidate->wpdb_state()['last_result'] && 'markdown_db_native_unsupported_query' === ( $candidate->diagnostic()['code'] ?? null ), true ),
	'malformed canonical options fail exact and bulk reads explicitly' => false === $malformed->return_value() && false === $malformed_bulk->return_value() && 'markdown_db_native_malformed_option' === ( $malformed_bulk->diagnostic()['code'] ?? null ),
	'exact option lists do not scan unrelated malformed rows' => 1 === $exact_list_ignores_unrelated_malformed->return_value(),
	'canonical rows enforce wp_options schema constraints' => false === $invalid_row->return_value() && 'markdown_db_native_malformed_option' === ( $invalid_row->diagnostic()['code'] ?? null ),
	'duplicate hashed collated identities fail closed' => false === $duplicate_hashed_option->return_value() && 'duplicate_collated_identity' === ( $duplicate_hashed_option->diagnostic()['reason'] ?? null ),
	'canonical path symlinks fail closed' => ! $symlink_supported || ( false === $unsafe->return_value() && 'markdown_db_native_unsafe_path' === ( $unsafe->diagnostic()['code'] ?? null ) ),
	'canonical path hard links fail closed' => ! $hardlink_supported || ( false === $unsafe_hardlink->return_value() && 'markdown_db_native_unsafe_path' === ( $unsafe_hardlink->diagnostic()['code'] ?? null ) ),
);

$failed = 0;
foreach ( $checks as $label => $passed ) {
	echo ( $passed ? 'PASS' : 'FAIL' ) . ': ' . $label . PHP_EOL;
	if ( ! $passed ) {
		++$failed;
	}
}

@unlink( $root . '/_options/siteurl.json' );
@unlink( $root . '/_options/' . WP_Markdown_Canonical_Option_Path::filename( $escaped_name ) );
foreach ( array( 'blogname', 'automatic', 'legacy', 'disabled', 'spaced option', 'SPACED OPTION', 'other option', 'cas-race', 'insert-ignore-race', 'partial', 'agents_api_run_state_commit' ) as $option_name ) {
	@unlink( $root . '/_options/' . WP_Markdown_Canonical_Option_Path::filename( $option_name ) );
}
@unlink( $root . '/_options/broken.json' );
@unlink( $root . '/_options/invalid-row.json' );
if ( $symlink_supported ) {
	@unlink( $root . '/_options/linked.json' );
}
if ( $hardlink_supported ) {
	@unlink( $root . '/_options/hardlinked.json' );
}
@unlink( $outside );
@unlink( $catalogue_path );
@rmdir( $root . '/_indexes' );
@rmdir( $root . '/_options' );
@rmdir( $root );
exit( $failed ? 1 : 0 );
