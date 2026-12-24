<?php
/** JSON scalar functions over native row values. */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class WP_Markdown_Native_JSON {
	/** MySQL permits 100 containers; PHP also counts the value inside them. */
	public static function validate( string $document ): int {
		try {
			json_decode( $document, true, 101, JSON_THROW_ON_ERROR );
			return JSON_ERROR_NONE;
		} catch ( JsonException $error ) {
			return $error->getCode();
		}
	}

	/** @param array<int,int|string|null> $values */
	public static function evaluate( string $kind, array $values ): int|string|null {
		if ( in_array( null, $values, true ) ) {
			return null;
		}
		$document = (string) $values[0];
		if ( 'JSON_VALID' === $kind ) {
			return (int) ( JSON_ERROR_NONE === self::validate( $document ) );
		}
		if ( JSON_ERROR_NONE !== self::validate( $document ) ) {
			throw new WP_Markdown_Native_JSON_Error( 'Invalid JSON document.' );
		}
		$remove = 'JSON_REMOVE' === $kind;
		$mode   = $remove ? '' : strtolower( (string) $values[1] );
		if ( ! $remove && ! in_array( $mode, array( 'one', 'all' ), true ) ) {
			throw new WP_Markdown_Native_JSON_Error( "JSON_CONTAINS_PATH requires 'one' or 'all'." );
		}
		$paths = array();
		foreach ( array_slice( $values, $remove ? 1 : 2 ) as $path ) {
			$paths[] = self::path( (string) $path, $remove );
		}
		$offset = 0;
		$tree   = self::read_value( $document, $offset );
		if ( $remove ) {
			$changed = false;
			foreach ( $paths as $path ) {
				$changed = self::walk( $tree, $path, 0, true ) || $changed;
			}
			return $changed ? self::render( $tree ) : $document;
		}
		foreach ( $paths as $path ) {
			if ( self::walk( $tree, $path, 0, false ) === ( 'one' === $mode ) ) {
				return (int) ( 'one' === $mode );
			}
		}
		return (int) ( 'all' === $mode );
	}

	/** @return list<int|string> */
	private static function path( string $path, bool $remove ): array {
		$path = trim( $path );
		if ( ! str_starts_with( $path, '$' ) || ( $remove && '$' === $path ) ) {
			throw new WP_Markdown_Native_JSON_Error( 'Invalid JSON path.' );
		}
		$legs   = array();
		$length = strlen( $path );
		$offset = 1;
		while ( $offset < $length ) {
			if ( preg_match( '/\G\s*(?:\.\s*(?:"((?:[^"\\\\]|\\\\.)*)"|([\p{L}_$][\p{L}\p{N}\p{M}_$]*))|\[\s*(\d+)\s*\])/u', $path, $match, PREG_UNMATCHED_AS_NULL, $offset ) ) {
				if ( isset( $match[3] ) ) {
					$legs[] = (int) $match[3];
				} elseif ( isset( $match[2] ) ) {
					$legs[] = $match[2];
				} else {
					$member = json_decode( '"' . $match[1] . '"' );
					if ( ! is_string( $member ) ) {
						throw new WP_Markdown_Native_JSON_Error( 'Invalid JSON path member.' );
					}
					$legs[] = $member;
				}
				$offset += strlen( $match[0] );
				continue;
			}
			if ( preg_match( '/\G\s*(?:\.\s*\*|\[\s*\*|\*\*)/', $path, $match, 0, $offset ) ) {
				throw new WP_Markdown_Native_JSON_Error( 'JSON wildcard paths are unsupported.' );
			}
			throw new WP_Markdown_Native_JSON_Error( 'Invalid or unsupported JSON path.' );
		}
		return $legs;
	}

	/**
	 * Read an already validated document into containers and raw scalar tokens.
	 * Never round-trip JSON numbers through PHP integers or floats.
	 *
	 * @return array{bool,array}|string
	 */
	private static function read_value( string $document, int &$offset ): array|string {
		$token = self::token( $document, $offset );
		if ( '{' !== $token && '[' !== $token ) {
			return $token;
		}
		$object   = '{' === $token;
		$end      = $object ? '}' : ']';
		$children = array();
		$offset  += strspn( $document, " \t\r\n", $offset );
		if ( $end === $document[ $offset ] ) {
			++$offset;
			return array( $object, $children );
		}
		do {
			if ( $object ) {
				$key = json_decode( self::token( $document, $offset ) );
				self::token( $document, $offset ); // Colon.
				$children[ $key ] = self::read_value( $document, $offset );
			} else {
				$children[] = self::read_value( $document, $offset );
			}
		} while ( ',' === self::token( $document, $offset ) );
		return array( $object, $children );
	}

	private static function token( string $document, int &$offset ): string {
		$offset += strspn( $document, " \t\r\n", $offset );
		$start   = $offset;
		if ( '"' === $document[ $offset ] ) {
			++$offset;
			while ( true ) {
				$offset += strcspn( $document, '"\\', $offset );
				if ( '"' === $document[ $offset ] ) {
					++$offset;
					break;
				}
				$offset += 2; // Skip an escaped character.
			}
		} else {
			$offset += match ( $document[ $offset ] ) {
				't', 'n' => 4,
				'f' => 5,
				'{', '}', '[', ']', ',', ':' => 1,
				default => strspn( $document, '-+.0123456789eE', $offset ),
			};
		}
		return substr( $document, $start, $offset - $start );
	}

	/** Walk one path, optionally removing its final leg. */
	private static function walk( array|string &$node, array $path, int $offset, bool $remove ): bool {
		// Existence checks can treat a non-array as a single-element array.
		if ( ! $remove && ( is_string( $node ) || $node[0] ) ) {
			while ( 0 === ( $path[ $offset ] ?? null ) ) {
				++$offset;
			}
		}
		if ( ! isset( $path[ $offset ] ) ) {
			return true;
		}
		$leg  = $path[ $offset ];
		$last = ! isset( $path[ $offset + 1 ] );
		if ( is_string( $node ) || is_string( $leg ) !== $node[0] || ! isset( $node[1][ $leg ] ) ) {
			return false;
		}
		if ( $remove && $last ) {
			if ( $node[0] ) {
				unset( $node[1][ $leg ] );
			} else {
				array_splice( $node[1], $leg, 1 );
			}
			return true;
		}
		return self::walk( $node[1][ $leg ], $path, $offset + 1, $remove );
	}

	private static function render( array|string $node ): string {
		if ( is_string( $node ) ) {
			return $node;
		}
		list( $object, $children ) = $node;
		$parts                     = array();
		foreach ( $children as $key => $child ) {
			// phpcs:ignore WordPress.WP.AlternativeFunctions.json_encode_json_encode -- Native SQL also runs outside WordPress, and keys are already validated.
			$parts[] = ( $object ? json_encode( (string) $key, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES ) . ': ' : '' ) . self::render( $child );
		}
		return $object ? '{' . implode( ', ', $parts ) . '}' : '[' . implode( ', ', $parts ) . ']';
	}
}
