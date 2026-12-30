<?php
/** Shared evaluator for bounded row-local scalar expressions. */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class WP_Markdown_Native_Scalar_Evaluator {
	private const ROW_LOCAL_KINDS = array( 'literal', 'column', 'COALESCE', 'ADD', 'SUBTRACT', 'MULTIPLY', 'DIVIDE', 'NULLIF', 'LENGTH', 'GREATEST' );

	/** Functions whose result is always text, even when it is spelled with digits. */
	private const TEXT_KINDS = array( 'HEX', 'CAST_CHAR', 'CONCAT', 'MD5', 'SHA1' );

	/** Whether a writer may evaluate this expression over the row it is changing. */
	public static function supports( WP_Markdown_Native_Query_Scalar_Expression $expression ): bool {
		if ( ! self::defines( $expression ) ) {
			return false;
		}
		$operands = $expression->arguments();
		foreach ( $expression->branches() as $branch ) {
			$operands[] = $branch['value'];
			foreach ( $branch['predicates'] as $predicate ) {
				if ( $predicate instanceof WP_Markdown_Native_Query_Scalar_Predicate ) {
					array_push( $operands, $predicate->left(), $predicate->right() );
				}
			}
		}
		if ( null !== $expression->else() ) {
			$operands[] = $expression->else();
		}
		foreach ( $operands as $operand ) {
			if ( ! self::supports( $operand ) ) {
				return false;
			}
		}
		return true;
	}

	/** Whether apply() defines this kind, whatever its operands are. */
	public static function defines( WP_Markdown_Native_Query_Scalar_Expression $expression ): bool {
		return array() !== $expression->branches() || in_array( $expression->kind(), self::ROW_LOCAL_KINDS, true );
	}

	/** @param array<string,mixed> $row */
	public static function evaluate( WP_Markdown_Native_Query_Scalar_Expression $expression, array $row, WP_Markdown_Native_Table_Schema $schema ): int|string|null {
		if ( ! self::supports( $expression ) ) {
			throw new LogicException( 'Unsupported shared scalar expression.' );
		}
		return self::apply(
			$expression,
			$row,
			static fn( WP_Markdown_Native_Query_Scalar_Expression $operand ): int|string|null => self::evaluate( $operand, $row, $schema ),
			static fn( WP_Markdown_Native_Query_Predicate $predicate ): bool => $schema->matches( $row, array( $predicate ) )
		);
	}

	/**
	 * Evaluate one expression, leaving its operands and row predicates to the caller.
	 *
	 * @param array<string,mixed> $row
	 * @param callable(WP_Markdown_Native_Query_Scalar_Expression):(int|string|null) $operand
	 * @param callable(WP_Markdown_Native_Query_Predicate):bool $matches
	 */
	public static function apply( WP_Markdown_Native_Query_Scalar_Expression $expression, array $row, callable $operand, callable $matches ): int|string|null {
		if ( array() !== $expression->branches() ) {
			$value = self::selected_branch( $expression, $operand, $matches );
			return null === $value ? null : $operand( $value );
		}
		$values = array_map( $operand, $expression->arguments() );
		return match ( $expression->kind() ) {
			'literal' => $expression->literal(),
			'column' => null === $expression->source()
				? ( $row[ (string) $expression->column() ] ?? null )
				: ( $row[ $expression->source() ][ (string) $expression->column() ] ?? null ),
			'COALESCE' => self::first_non_null( $values ),
			'NULLIF' => true === self::comparison( $values[0], '=', $values[1] ) ? null : $values[0],
			'LENGTH' => null === $values[0] ? null : strlen( (string) $values[0] ),
			'GREATEST' => in_array( null, $values, true ) ? null : max( $values ),
			'ADD' => in_array( null, $values, true ) ? null : self::number( self::number( $values[0] ) + self::number( $values[1] ) ),
			'SUBTRACT' => in_array( null, $values, true ) ? null : self::number( self::number( $values[0] ) - self::number( $values[1] ) ),
			'MULTIPLY' => in_array( null, $values, true ) ? null : self::number( self::number( $values[0] ) * self::number( $values[1] ) ),
			'DIVIDE' => in_array( null, $values, true ) || 0.0 === (float) self::number( $values[1] ) ? null : self::number( self::number( $values[0] ) / self::number( $values[1] ) ),
		};
	}

	/** Whether an expression is a literal, or NULLIF and CASE over nothing but literals. */
	public static function is_constant( WP_Markdown_Native_Query_Scalar_Expression $expression ): bool {
		if ( ! in_array( $expression->kind(), array( 'literal', 'NULLIF', 'CASE' ), true ) || array() !== $expression->columns() ) {
			return false;
		}
		$operands = $expression->arguments();
		foreach ( $expression->branches() as $branch ) {
			$operands[] = $branch['value'];
			foreach ( $branch['predicates'] as $predicate ) {
				if ( ! $predicate instanceof WP_Markdown_Native_Query_Scalar_Predicate ) {
					return false;
				}
				array_push( $operands, $predicate->left(), $predicate->right() );
			}
		}
		if ( null !== $expression->else() ) {
			$operands[] = $expression->else();
		}
		return array() === array_filter( $operands, static fn( WP_Markdown_Native_Query_Scalar_Expression $operand ): bool => ! self::is_constant( $operand ) );
	}

	/**
	 * Evaluate an is_constant() expression for storage.
	 *
	 * @throws DomainException When a comparison depends on a literal type or collation the plan does not carry.
	 */
	public static function constant( WP_Markdown_Native_Query_Scalar_Expression $expression ): int|string|null {
		$comparisons = 'NULLIF' === $expression->kind() ? array( new WP_Markdown_Native_Query_Scalar_Predicate( $expression->arguments()[0], '=', $expression->arguments()[1] ) ) : array();
		foreach ( $expression->branches() as $branch ) {
			$comparisons = array_merge( $comparisons, $branch['predicates'] );
		}
		foreach ( $comparisons as $comparison ) {
			if ( $comparison instanceof WP_Markdown_Native_Query_Scalar_Predicate && self::is_ambiguous( self::constant( $comparison->left() ), $comparison->operator(), self::constant( $comparison->right() ) ) ) {
				throw new DomainException( 'mdi-native cannot decide the constant comparison without its literal types and collation.' );
			}
		}
		return self::apply( $expression, array(), array( self::class, 'constant' ), static fn(): bool => false );
	}

	/**
	 * Decide one scalar comparison with SQL's three truth values.
	 *
	 * @param callable(WP_Markdown_Native_Query_Scalar_Expression):(int|string|null) $operand
	 */
	public static function matches( WP_Markdown_Native_Query_Scalar_Predicate $predicate, callable $operand ): ?bool {
		$left  = $operand( $predicate->left() );
		$right = $operand( $predicate->right() );
		// Text made of digits is still text: HEX() of two strings must not be equal as floats.
		if ( is_string( $left ) && is_string( $right ) && ( in_array( $predicate->left()->kind(), self::TEXT_KINDS, true ) || in_array( $predicate->right()->kind(), self::TEXT_KINDS, true ) ) ) {
			return self::comparison( strcasecmp( $left, $right ) <=> 0, $predicate->operator(), 0 );
		}
		return self::comparison( $left, $predicate->operator(), $right );
	}

	/** Compare two scalar values with SQL's three truth values. */
	public static function comparison( int|string|null $left, string $operator, int|string|null $right ): ?bool {
		if ( 'IS NULL' === $operator || 'IS NOT NULL' === $operator ) {
			return ( null === $left ) === ( 'IS NULL' === $operator );
		}
		if ( 'truth' === $operator ) {
			return null === $left ? null : 0.0 !== (float) $left;
		}
		if ( null === $left || null === $right ) {
			return null;
		}
		$order = self::compare( $left, $right );
		return match ( $operator ) {
			'=' => 0 === $order,
			'<>' => 0 !== $order,
			'<' => $order < 0,
			'<=' => $order <= 0,
			'>' => $order > 0,
			default => $order >= 0,
		};
	}

	/** Order two scalar values: NULL first, numerically against a number, otherwise as case-insensitive text. */
	public static function compare( int|string|null $left, int|string|null $right ): int {
		if ( null === $left || null === $right ) {
			return ( null !== $left ) <=> ( null !== $right );
		}
		if ( is_int( $left ) || is_int( $right ) || ( is_numeric( $left ) && is_numeric( $right ) ) ) {
			return ( is_numeric( $left ) ? $left + 0 : (float) $left ) <=> ( is_numeric( $right ) ? $right + 0 : (float) $right );
		}
		return strcasecmp( $left, $right ) <=> 0;
	}

	/** Two strings may be decimals or text, and text may be equal under a collation without being the same bytes. */
	private static function is_ambiguous( int|string|null $left, string $operator, int|string|null $right ): bool {
		if ( ! is_string( $left ) || ! is_string( $right ) || $left === $right ) {
			return false;
		}
		$text = strcasecmp( $left, $right ) <=> 0;
		if ( is_numeric( $left ) && is_numeric( $right ) ) {
			$number = self::compare( $left, $right );
			return in_array( $operator, array( '=', '<>' ), true ) ? ( 0 === $number ) !== ( 0 === $text ) : $number !== $text;
		}
		return ( 0 !== $text && 0 === strcasecmp( rtrim( $left, ' ' ), rtrim( $right, ' ' ) ) )
			|| ( '' !== $left && '' !== $right && 1 === preg_match( '/[^\x00-\x7F]/', $left . $right ) );
	}

	/** Select the value of the first branch whose predicates match, or the alternative. */
	private static function selected_branch( WP_Markdown_Native_Query_Scalar_Expression $expression, callable $operand, callable $matches ): ?WP_Markdown_Native_Query_Scalar_Expression {
		foreach ( $expression->branches() as $branch ) {
			foreach ( $branch['predicates'] as $predicate ) {
				$matched = $predicate instanceof WP_Markdown_Native_Query_Scalar_Predicate
					? self::matches( $predicate, $operand )
					: $matches( $predicate );
				if ( true !== $matched ) {
					continue 2;
				}
			}
			return $branch['value'];
		}
		return $expression->else();
	}

	/** @param array<int,int|string|null> $values */
	private static function first_non_null( array $values ): int|string|null {
		foreach ( $values as $value ) {
			if ( null !== $value ) {
				return $value;
			}
		}
		return null;
	}

	private static function number( int|float|string|null $value ): int|string|null|float {
		if ( null === $value ) {
			return null;
		}
		if ( is_int( $value ) || ( is_string( $value ) && (string) (int) $value === $value ) ) {
			return (int) $value;
		}
		$number = (float) $value;
		return floor( $number ) === $number ? (int) $number : (string) $number;
	}
}
