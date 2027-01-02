<?php
// phpcs:disable WordPress.WP.AlternativeFunctions, WordPress.PHP.NoSilencedErrors -- Verified local handles and atomic publication are required; cache I/O failures fall back to the snapshot.
/** Seekable secondary-key postings for a witnessed JSON table snapshot. */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

require_once __DIR__ . '/../class-wp-markdown-operation-profile.php';

/**
 * A single disposable file: header, fixed hash directory, then linked postings.
 * Only the requested buckets are read. An append touches one slot and adds one
 * posting per indexed column; it never rewrites the snapshot or posting list.
 * The snapshot is published first and the new witness is published last. A
 * crash anywhere in between leaves a stale witness or a mismatched file size.
 * Every slot and posting carries a checksum, so torn writes read as damage.
 * Only a read builds the whole file, in memory and published by rename. An
 * UPDATE or DELETE just leaves it stale: building it there would hold the write
 * lock for an index that the next write may discard.
 * The caller holds the canonical lock. This file is not journaled: rollback
 * and recovery replace the snapshot, which invalidates the derived witness.
 */
final class WP_Markdown_Native_Table_Offsets {
	private const FORMAT  = 'mdi-table-offsets/v2';
	private const HEADER  = 512;
	private const SLOT    = 12;
	private const RECORD  = 60;

	/** Smaller snapshots are read faster than an index over them can be kept. */
	public const MIN_SNAPSHOT_BYTES = 262144;
	private const MIN_BUCKETS       = 64;
	private const MAX_BUCKETS       = 1048576;
	/** Average postings per bucket before the next read builds a larger directory. */
	private const MAX_LOAD = 8;

	/** @var array<string,true> */
	private array $columns = array();
	private string $signature;
	/** Buckets in the file being read or written. Always a power of two. */
	private int $buckets = self::MIN_BUCKETS;

	public function __construct( private string $path, private WP_Markdown_Native_Table_Schema $schema ) {
		$definition = $schema->definition();
		foreach ( $definition['indexes'] ?? array() as $index ) {
			$column = $index['columns'][0]['name'] ?? '';
			if ( 'PRIMARY' !== ( $index['name'] ?? null ) && $schema->has_column( $column ) ) {
				$this->columns[ $column ] = true;
			}
		}
		$encoded         = json_encode( $definition );
		$this->signature = false === $encoded ? '' : hash( 'sha256', $encoded );
	}

	public function enabled(): bool {
		return PHP_INT_SIZE >= 8 && array() !== $this->columns && '' !== $this->signature;
	}

	public function path(): string {
		return dirname( $this->path ) . '/.index/' . basename( $this->path, '.json' ) . '.offsets';
	}

	/** @param array<int,WP_Markdown_Native_Query_Predicate> $predicates */
	public function seek( array $predicates ): ?WP_Markdown_Native_Query_Predicate {
		if ( ! $this->enabled() ) {
			return null;
		}
		$seek = null;
		foreach ( $predicates as $predicate ) {
			if ( isset( $this->columns[ $predicate->column() ] ) && null === $predicate->cast()
				&& in_array( $predicate->operator(), array( '=', 'IN' ), true )
				&& ( null === $seek || count( $predicate->values() ) < count( $seek->values() ) ) ) {
				$seek = $predicate;
			}
		}
		return $seek;
	}

	/**
	 * @param resource $snapshot
	 * @param array<int,WP_Markdown_Native_Query_Predicate> $predicates
	 * @return array<int,array<string,mixed>>|int|null Count only for COUNT(*); null requests a scan.
	 */
	public function lookup( $snapshot, WP_Markdown_File_Witness $witness, WP_Markdown_Native_Query_Predicate $seek, array $predicates, WP_Markdown_Native_Table_Access $access, bool $count_only, bool &$repair ): array|int|null {
		$handle = $this->open( $witness, 'rb' );
		if ( null === $handle ) {
			return null;
		}
		try {
			$keys = array();
			foreach ( $seek->values() as $value ) {
				$key = $this->key( $seek->column(), $value );
				if ( null !== $key ) {
					$keys[ $this->slot( $key ) ][ $key ] = true;
				}
			}
			$end      = fstat( $handle )['size'] ?? 0;
			$size     = $witness->identity()['size'];
			$rows     = array();
			$count    = 0;
			$limit    = $access->limit();
			$order_by = $access->order_by();
			$heap     = PHP_INT_MAX === $limit ? null : new WP_Markdown_Native_Table_Offset_Order();
			foreach ( $keys as $slot => $wanted ) {
				$pointer  = $this->head( $handle, $slot );
				$previous = $end;
				while ( 0 !== $pointer ) {
					if ( null === $pointer || $pointer < $this->start() || $pointer > $previous - self::RECORD || 0 !== ( $pointer - $this->start() ) % self::RECORD ) {
						return null;
					}
					$record  = self::read_at( $handle, $pointer, self::RECORD );
					$payload = null === $record ? null : self::checked( $record, $pointer );
					if ( null === $payload || $this->slot( substr( $payload, 0, 32 ) ) !== $slot ) {
						return null;
					}
					$key   = substr( $payload, 0, 32 );
					$entry = unpack( 'Jnext/Joffset/Jlength', $payload, 32 );
					if ( false === $entry ) {
						return null;
					}
					$previous = $pointer;
					$pointer  = $entry['next'];
					if ( ! isset( $wanted[ $key ] ) ) {
						continue;
					}
					$offset = $entry['offset'];
					$length = $entry['length'];
					if ( $offset < 1 || $length < 2 || $length >= $size || $offset >= $size - $length ) {
						return null;
					}
					$json = self::read_at( $snapshot, $offset, $length );
					if ( null === $json ) {
						return null;
					}
					WP_Markdown_Operation_Profile::count( 'table_offset_rows_decoded' );
					$row = json_decode( $json, true );
					if ( ! is_array( $row ) || true !== $this->schema->validate_row( $row )
						|| $key !== $this->key( $seek->column(), $row[ $seek->column() ] ) ) {
						return null;
					}
					if ( ! $this->schema->matches( $row, $predicates ) ) {
						continue;
					}
					// The scan validates ordering even on rows that LIMIT removes.
					if ( ( $count_only || null !== $heap ) && null !== $this->schema->unsupported_order_reason( $order_by, array( $row ) ) ) {
						$repair = false;
						return null;
					}
					if ( $count_only ) {
						++$count;
						continue;
					}
					$row = array_replace( array_fill_keys( $this->schema->column_names(), null ), $row );
					if ( null === $heap ) {
						$rows[ $offset ] = $row;
						continue;
					}
					$order_key = $this->schema->order_key( $row, $order_by );
					foreach ( $order_key as $term ) {
						// PHP's string comparison can switch between numeric and lexical
						// ordering. In that case only the existing sort is authoritative.
						if ( is_string( $term['value'] ) && is_numeric( $term['value'] ) ) {
							$repair = false;
							return null;
						}
					}
					$heap->insert( array( $order_key, $offset, $row ) );
					if ( $heap->count() > $limit ) {
						$heap->extract();
					}
				}
			}
			if ( null !== $heap ) {
				foreach ( $heap as list( , $offset, $row ) ) {
					$rows[ $offset ] = $row;
				}
			}
			if ( ! $witness->holds() ) {
				return null;
			}
			if ( $count_only ) {
				$repair = false;
				return null === $this->schema->unsupported_order_reason( $order_by, array() ) ? $count : null;
			}
			ksort( $rows, SORT_NUMERIC ); // Preserve scan order for stable ORDER BY ties.
			return array_values( $rows );
		} finally {
			fclose( $handle );
		}
	}

	/** Publish offsets from the exact JSON bytes and the corresponding validated rows. */
	public function rebuild( WP_Markdown_File_Witness $witness, string $json, array $rows ): void {
		if ( ! $this->enabled() || ! $this->safe_directory( true ) || '' === $json || strlen( $json ) !== $witness->identity()['size'] ) {
			return;
		}
		$this->buckets = self::MIN_BUCKETS;
		while ( $this->buckets < count( $rows ) * count( $this->columns ) && $this->buckets < self::MAX_BUCKETS ) {
			$this->buckets *= 2;
		}
		$space    = " \t\r\n";
		$position = strspn( $json, $space );
		if ( '[' !== ( $json[ $position ] ?? null ) ) {
			return;
		}
		++$position;
		$last    = count( $rows ) - 1;
		$end     = $this->start();
		$heads   = array();
		$records = '';
		foreach ( $rows as $i => $row ) {
			$offset = $position + strspn( $json, $space, $position );
			$length = self::row_length( $json, $offset );
			if ( null === $length ) {
				return;
			}
			$position  = $offset + $length;
			$position += strspn( $json, $space, $position );
			if ( ( $i === $last ? ']' : ',' ) !== ( $json[ $position ] ?? null ) ) {
				return;
			}
			++$position;
			foreach ( $this->columns as $column => $_ ) {
				$key = $this->key( $column, $row[ $column ] ?? null );
				if ( null === $key ) {
					continue;
				}
				$slot           = $this->slot( $key );
				$records       .= self::seal( $key . pack( 'JJJ', $heads[ $slot ] ?? 0, $offset, $length ), $end );
				$heads[ $slot ] = $end;
				$end           += self::RECORD;
			}
		}
		$directory = '';
		for ( $slot = self::HEADER, $stop = $this->start(); $slot < $stop; $slot += self::SLOT ) {
			$directory .= self::seal( pack( 'J', $heads[ $slot ] ?? 0 ), $slot );
		}
		$path = $this->path();
		$temp = $path . '.tmp-' . bin2hex( random_bytes( 8 ) );
		$file = $this->header( $witness, $end ) . $directory . $records;
		if ( ! $witness->holds() || strlen( $file ) !== @file_put_contents( $temp, $file ) || ! @rename( $temp, $path ) ) {
			@unlink( $temp );
		}
	}

	/** Find the end of a flat JSON row without copying its text or using PCRE recursion. */
	private static function row_length( string $json, int $offset ): ?int {
		if ( '{' !== ( $json[ $offset ] ?? null ) ) {
			return null;
		}
		$position = $offset + 1;
		while ( isset( $json[ $position ] ) ) {
			$position += strcspn( $json, '"{}', $position );
			if ( '}' === ( $json[ $position ] ?? null ) ) {
				return $position - $offset + 1;
			}
			if ( '"' !== ( $json[ $position ] ?? null ) ) {
				return null;
			}
			++$position;
			while ( isset( $json[ $position ] ) ) {
				$position += strcspn( $json, '"\\', $position );
				if ( '"' === ( $json[ $position ] ?? null ) ) {
					++$position;
					break;
				}
				$position += 2; // An escaped byte cannot terminate the string.
			}
		}
		return null;
	}

	/** Advance a previously valid index only after the snapshot append succeeds. */
	public function append( WP_Markdown_File_Witness $before, array $row, int $offset, int $length ): void {
		if ( ! $this->enabled() ) {
			return;
		}
		$after = WP_Markdown_File_Witness::take( $this->path );
		if ( null === $after || $offset + $length + 1 !== $after->identity()['size']
			|| array_intersect_key( $after->identity(), array_flip( array( 'dev', 'ino', 'mode' ) ) ) !== array_intersect_key( $before->identity(), array_flip( array( 'dev', 'ino', 'mode' ) ) ) ) {
			return;
		}
		$handle = $this->open( $before, 'r+b' );
		if ( null === $handle ) {
			return;
		}
		try {
			$end = fstat( $handle )['size'] ?? 0;
			// An overfull directory goes stale instead, and the next read builds a larger one.
			if ( $end - $this->start() < $this->buckets * self::MAX_LOAD * self::RECORD && $this->add( $handle, $end, $row, $offset, $length ) ) {
				$this->publish_header( $handle, $after, $end );
			}
		} finally {
			fclose( $handle );
		}
	}

	private function safe_directory( bool $create = false ): bool {
		$directory = dirname( $this->path() );
		if ( $create && ! is_dir( $directory ) && ! is_link( $directory ) ) {
			@mkdir( $directory, 0755 );
		}
		return ! is_link( $directory ) && realpath( $directory ) === $directory && is_dir( $directory );
	}

	/** @return resource|null */
	private function open( WP_Markdown_File_Witness $witness, string $mode ) {
		$path = $this->path();
		if ( ! $this->safe_directory() || ! is_file( $path ) || is_link( $path ) ) {
			return null;
		}
		$file   = WP_Markdown_File_Witness::take( $path );
		$handle = @fopen( $path, $mode );
		if ( false === $handle ) {
			return null;
		}
		$opened = WP_Markdown_File_Witness::from_stat( $path, fstat( $handle ) );
		$size   = $opened?->identity()['size'] ?? 0;
		$header = self::read_at( $handle, 0, self::HEADER );
		if ( null !== $file && $file->is( $opened ) && null !== $header && 1 === preg_match( '/:(\d{1,7})\0*$/D', $header, $match ) ) {
			$this->buckets = (int) $match[1];
			if ( $this->buckets >= self::MIN_BUCKETS && $this->buckets <= self::MAX_BUCKETS && 0 === ( $this->buckets & ( $this->buckets - 1 ) )
				&& $size >= $this->start() && $this->header( $witness, $size ) === $header ) {
				return $handle;
			}
		}
		fclose( $handle );
		return null;
	}

	private function key( string $column, mixed $value ): ?string {
		$key = null === $value ? null : $this->schema->value_key( $column, $value );
		return null === $key ? null : hash( 'sha256', $column . ':' . $key, true );
	}

	private function slot( string $key ): int {
		return self::HEADER + self::SLOT * ( ( unpack( 'N', $key )[1] ?? 0 ) & ( $this->buckets - 1 ) );
	}

	/** Where postings begin, after the header and the directory. */
	private function start(): int {
		return self::HEADER + $this->buckets * self::SLOT;
	}

	/** @param resource $handle */
	private function head( $handle, int $slot ): ?int {
		$bytes   = self::read_at( $handle, $slot, self::SLOT );
		$payload = null === $bytes ? null : self::checked( $bytes, $slot );
		return null === $payload ? null : ( unpack( 'J', $payload )[1] ?? null );
	}

	/** @param resource $handle */
	private function add( $handle, int &$end, array $row, int $offset, int $length ): bool {
		foreach ( $this->columns as $column => $_ ) {
			$key = $this->key( $column, $row[ $column ] ?? null );
			if ( null === $key ) {
				continue;
			}
			$slot = $this->slot( $key );
			$head = $this->head( $handle, $slot );
			if ( null === $head || ! self::write_at( $handle, $end, self::seal( $key . pack( 'JJJ', $head, $offset, $length ), $end ) )
				|| ! self::write_at( $handle, $slot, self::seal( pack( 'J', $end ), $slot ) ) ) {
				return false;
			}
			$end += self::RECORD;
		}
		return true;
	}

	private function header( WP_Markdown_File_Witness $witness, int $size ): string {
		return str_pad( self::FORMAT . ':' . $this->signature . ':' . $witness->state() . ':' . $size . ':' . $this->buckets, self::HEADER, "\0" );
	}

	/** @param resource $handle */
	private function publish_header( $handle, WP_Markdown_File_Witness $witness, int $size ): bool {
		return fflush( $handle ) && self::write_at( $handle, 0, $this->header( $witness, $size ) ) && fflush( $handle );
	}

	private static function seal( string $payload, int $position ): string {
		return $payload . hash( 'crc32b', $payload . pack( 'J', $position ), true );
	}

	private static function checked( string $record, int $position ): ?string {
		$payload = substr( $record, 0, -4 );
		return self::seal( $payload, $position ) === $record ? $payload : null;
	}

	/** @param resource $handle */
	private static function read_at( $handle, int $offset, int $length ): ?string {
		$bytes = 0 === fseek( $handle, $offset ) ? stream_get_contents( $handle, $length ) : false;
		return false !== $bytes && strlen( $bytes ) === $length ? $bytes : null;
	}

	/** @param resource $handle */
	private static function write_at( $handle, int $offset, string $bytes ): bool {
		return 0 === fseek( $handle, $offset ) && strlen( $bytes ) === @fwrite( $handle, $bytes );
	}
}

/** Keep the worst accepted row at the top, breaking ties by snapshot order. */
// phpcs:ignore Generic.Files.OneObjectStructurePerFile.MultipleFound -- Private implementation detail of the offset lookup.
final class WP_Markdown_Native_Table_Offset_Order extends SplHeap {
	protected function compare( mixed $value1, mixed $value2 ): int {
		$comparison = WP_Markdown_Native_Table_Schema::compare_order_keys( $value1[0], $value2[0] );
		return 0 !== $comparison ? $comparison : $value1[1] <=> $value2[1];
	}
}
