<?php
/** Typed parser and query-plan lowering for bounded native SELECT queries. */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class WP_Markdown_Native_Query_Parser {
	public function __construct(
		private WP_Markdown_Native_SQL_Tokenizer $tokenizer = new WP_Markdown_Native_SQL_Tokenizer()
	) {}

	public function parse( string $sql, ?callable $table_columns = null ): WP_Markdown_Native_Query_Plan|WP_Markdown_Native_Found_Rows_Plan|WP_Markdown_Query_Result {
		$ast = $this->parse_ast( $sql );
		if ( $ast instanceof WP_Markdown_Query_Result ) {
			return $ast;
		}
		try {
			return $this->lower( $ast, array(), $table_columns );
		} catch ( WP_Markdown_Native_SQL_Parse_Error $error ) {
			return $this->failure( $error->reason(), $error->getMessage(), $error->sql_offset() );
		}
	}

	/**
	 * Parse scalar projections that have no row source without fabricating a
	 * source schema. The synthetic FROM exists only to reuse the typed SELECT
	 * grammar; all source-dependent plan shapes are rejected below.
	 *
	 * @return array<int,array{expression:WP_Markdown_Native_Query_Scalar_Expression,alias:string,position:int}>|WP_Markdown_Query_Result
	 */
	public function parse_tableless_scalar_projection( string $sql ): array|WP_Markdown_Query_Result {
		$terminated = rtrim( $sql );
		if ( str_ends_with( $terminated, ';' ) ) {
			$terminated = rtrim( substr( $terminated, 0, -1 ) );
		}
		$plan = $this->parse( $terminated . ' FROM wp_mdi_native_tableless' );
		if ( ! $plan instanceof WP_Markdown_Native_Query_Plan
			|| 'wp_mdi_native_tableless' !== $plan->table()
			|| array() !== $plan->projection()
			|| array() === $plan->scalar_projection()
			|| $plan->counts_all()
			|| $plan->is_distinct()
			|| array() !== $plan->joins()
			|| array() !== $plan->predicates()
			|| array() !== $plan->scalar_predicates()
			|| null !== $plan->boolean_predicate()
			|| array() !== $plan->aggregates()
			|| null !== $plan->group_by()
			|| array() !== $plan->order_by()
			|| PHP_INT_MAX !== $plan->limit()
			|| 0 !== $plan->limit_offset()
		) {
			return $plan instanceof WP_Markdown_Query_Result
				? $plan
				: $this->failure( 'unsupported_tableless_projection', 'mdi-native supports only source-free scalar SELECT projections.', 0 );
		}
		foreach ( $plan->scalar_projection() as $scalar ) {
			if ( array() !== $scalar['expression']->columns() ) {
				return $this->failure( 'unsupported_tableless_projection', 'mdi-native tableless scalar projections cannot reference columns.', 0 );
			}
		}
		return $plan->scalar_projection();
	}

	public function parse_ast( string $sql ): WP_Markdown_Native_SQL_Select|WP_Markdown_Native_SQL_Found_Rows|WP_Markdown_Query_Result {
		try {
			// A single trailing statement terminator is not a second statement.
			// Offsets stay source-accurate because only the tail is removed.
			$terminated = rtrim( $sql );
			if ( str_ends_with( $terminated, ';' ) ) {
				$sql = rtrim( substr( $terminated, 0, -1 ) );
			}
			return ( new WP_Markdown_Native_Select_AST_Parser( $this->tokenizer->tokenize( $sql ) ) )->parse();
		} catch ( WP_Markdown_Native_SQL_Parse_Error $error ) {
			return $this->failure( $error->reason(), $error->getMessage(), $error->sql_offset() );
		}
	}

	/**
	 * What a subquery inside the SELECT being lowered may read.
	 *
	 * @var array{sources:array<string,true>,columns:?callable}
	 */
	private array $subquery_scope = array( 'sources' => array(), 'columns' => null );

	/** @param array<string,true> $outer_sources */
	public function lower( WP_Markdown_Native_SQL_Select|WP_Markdown_Native_SQL_Found_Rows $ast, array $outer_sources = array(), ?callable $table_columns = null ): WP_Markdown_Native_Query_Plan|WP_Markdown_Native_Found_Rows_Plan|WP_Markdown_Query_Result {
		$enclosing = $this->subquery_scope;
		try {
			return $this->lower_select( $ast, $outer_sources, $table_columns );
		} finally {
			$this->subquery_scope = $enclosing;
		}
	}

	/** @param array<string,true> $outer_sources */
	private function lower_select( WP_Markdown_Native_SQL_Select|WP_Markdown_Native_SQL_Found_Rows $ast, array $outer_sources, ?callable $table_columns ): WP_Markdown_Native_Query_Plan|WP_Markdown_Native_Found_Rows_Plan|WP_Markdown_Query_Result {
		if ( $ast instanceof WP_Markdown_Native_SQL_Found_Rows ) {
			return new WP_Markdown_Native_Found_Rows_Plan();
		}
		// SQL_CALC_FOUND_ROWS COUNT(*) asks for the same number twice. The
		// aggregate is the unbounded match count, so FOUND_ROWS() answers it.
		if ( $ast->is_distinct() && $ast->counts_all() ) {
			return $this->failure( 'unsupported_select_modifier', 'DISTINCT requires a row projection.', $ast->table()->sql_offset() );
		}
		$base_source = array() === $ast->joins() ? null : ( $ast->alias()?->name() ?? $ast->table()->name() );
		$bindings = null === $table_columns || null === $base_source ? array() : $this->column_bindings( $ast, $table_columns );
		$flat_source = array() === $ast->joins() ? ( $ast->alias()?->name() ?? $ast->table()->name() ) : null;
		$child_outer_sources = $outer_sources;
		$child_outer_sources[ $ast->alias()?->name() ?? $ast->table()->name() ] = true;
		foreach ( $ast->joins() as $join ) { $child_outer_sources[ $join->alias()->name() ] = true; }
		$this->subquery_scope = array( 'sources' => $child_outer_sources, 'columns' => $table_columns );
		$projection = $ast->selects_all()
			? array( '*' )
			: array_map( static fn( WP_Markdown_Native_SQL_Identifier $column ): string => $column->name(), $ast->projection() );
		$lower_projected   = fn( WP_Markdown_Native_SQL_Scalar_Expression $expression ): WP_Markdown_Native_Query_Scalar_Expression => ( 'VALUE_SUBQUERY' === $expression->kind() ? $this->lower_count_subquery( $expression->subquery(), $child_outer_sources, $flat_source, $table_columns ) : null )
			?? $this->lower_scalar_expression( $expression, $base_source, $flat_source, $bindings );
		$scalar_projection = array_map(
			fn( array $scalar ): array => array(
				'expression' => $lower_projected( $scalar['expression'] ),
				'alias'      => $scalar['alias'],
				'position'   => $scalar['position'],
			),
			$ast->scalar_projection()
		);
		$scalar_predicates = array_map( fn( WP_Markdown_Native_SQL_Scalar_Predicate $predicate ): WP_Markdown_Native_Query_Scalar_Predicate => $this->lower_scalar_predicate( $predicate, $base_source, $flat_source, $bindings ), $ast->scalar_predicates() );
		$lower_boolean = fn( WP_Markdown_Native_SQL_Boolean_Predicate $predicate, ?string $source, ?string $flat ): WP_Markdown_Native_Query_Boolean_Predicate => new WP_Markdown_Native_Query_Boolean_Predicate( array_map(
			fn( array $group ): array => array_map( fn( $term ) => match ( true ) {
				$term instanceof WP_Markdown_Native_SQL_Scalar_Predicate => $this->lower_scalar_predicate( $term, $source, $flat, $bindings ),
				$term instanceof WP_Markdown_Native_SQL_Subquery_Predicate => $this->lower_subquery( $term, $child_outer_sources, $table_columns, $bindings ),
				default => $this->lower_predicate( $term, $source, $bindings ),
			}, $group ),
			$predicate->groups()
		) );
		$boolean_predicate = null === $ast->boolean_predicate() ? null : $lower_boolean( $ast->boolean_predicate(), $base_source, $flat_source );
		$scalar_having = array_map( fn( WP_Markdown_Native_SQL_Scalar_Predicate $predicate ): WP_Markdown_Native_Query_Scalar_Predicate => $this->lower_scalar_predicate( $predicate, null, $flat_source, $bindings ), $ast->scalar_having() );
		$seen = array();
		foreach ( $ast->projection() as $column ) {
			$key = ( $column->qualifier() ?? '' ) . '.' . $column->name();
			if ( isset( $seen[ $key ] ) ) {
				return $this->failure(
					'duplicate_projection',
					'mdi-native projections must not repeat columns.',
					$column->sql_offset()
				);
			}
			$seen[ $key ] = true;
		}
		foreach ( $scalar_projection as $scalar ) {
			if ( isset( $seen[ '.' . $scalar['alias'] ] ) ) {
				return $this->failure( 'duplicate_projection', 'mdi-native projections must not repeat columns.', $ast->table()->sql_offset() );
			}
			$seen[ '.' . $scalar['alias'] ] = true;
		}

		$predicates = array();
		$subqueries = array();
		foreach ( $ast->subqueries() as $subquery_predicate ) { $subqueries[] = $this->lower_subquery( $subquery_predicate, $child_outer_sources, $table_columns, $bindings ); }
		foreach ( $ast->predicates() as $predicate ) {
			$predicates[] = $this->lower_predicate( $predicate, $base_source, $bindings );
		}
		$joins = array();
		foreach ( $ast->joins() as $join ) {
			$join_derived = null === $join->derived() ? null : $this->lower( $join->derived(), array(), $table_columns );
			if ( null !== $join_derived && ! $join_derived instanceof WP_Markdown_Native_Query_Plan ) {
				return $join_derived;
			}
			$joins[] = new WP_Markdown_Native_Query_Join(
				$join->table()->name(),
				$join->alias()->name(),
				$this->column_source( $join->left(), null, $bindings ),
				$join->left()?->name(),
				$this->column_source( $join->right(), null, $bindings ),
				$join->right()?->name(),
				$join->is_outer(),
				array_map(
					fn( WP_Markdown_Native_SQL_Predicate $predicate ): WP_Markdown_Native_Query_Predicate => $this->lower_predicate( $predicate, $join->alias()->name(), $bindings ),
					$join->on_predicates()
				),
				$join_derived,
				null === $join->condition() ? null : $lower_boolean( $join->condition(), $base_source, null )
			);
		}
		$referenced_columns = $this->referenced_columns( $ast );
		if ( array() === $joins ) {
			$source = $ast->alias()?->name() ?? $ast->table()->name();
			foreach ( $referenced_columns as $column ) {
				if ( null !== $column->qualifier() && $source !== $column->qualifier() && ! isset( $outer_sources[ $column->qualifier() ] ) ) {
					return $this->failure( 'unsupported_qualifier', 'mdi-native single-table columns must use the selected table qualifier.', $column->sql_offset() );
				}
			}
		}
		if ( array() !== $joins ) {
			$base_alias = $ast->alias()?->name();
			if ( $ast->selects_all() ) {
				return $this->failure( 'unsupported_join_shape', 'mdi-native JOIN projections must name their source columns.', $ast->table()->sql_offset() );
			}
			$base_alias ??= $ast->table()->name();
			$available = array( $base_alias => true );
			foreach ( $ast->joins() as $join ) {
				$alias = $join->alias()->name();
				if ( isset( $available[ $alias ] ) ) {
					return $this->failure( 'unsupported_join_shape', 'mdi-native JOINs must extend the bounded source chain.', $join->table()->sql_offset() );
				}
				$available[ $alias ] = true;
			}
			foreach ( $referenced_columns as $column ) {
				if ( ! isset( $available[ $column->qualifier() ?? $base_alias ] ) && ! isset( $outer_sources[ $column->qualifier() ?? '' ] ) ) {
					return $this->failure( 'unsupported_column', 'mdi-native cannot query the requested qualified column.', $column->sql_offset() );
				}
			}
		}

		$aggregate_aliases = array_column( $ast->aggregates(), 'alias' );
		$order_by = array_map(
			fn( array $item ): array => array(
				'column'     => $item['column']->name(),
				'descending' => $item['descending'],
				'source'     => in_array( $item['column']->name(), $aggregate_aliases, true ) ? null : $this->column_source( $item['column'], $base_source, $bindings ),
				'numeric'    => $item['numeric'] ?? false,
				'like'       => $item['like'] ?? null,
				'field'      => $item['field'] ?? null,
				'case'       => null === ( $item['case'] ?? null ) ? null : array(
					'branches' => array_map(
						fn( array $branch ): array => array(
							'condition' => $lower_boolean( $branch['condition'], $ast->alias()?->name() ?? $ast->table()->name(), null ),
							'value'     => $branch['value'],
						),
						$item['case']['branches']
					),
					'else' => $item['case']['else'],
					'predicate' => $item['case']['predicate'] ?? false,
				),
				'expression' => null === ( $item['expression'] ?? null ) ? null : $lower_projected( $item['expression'] ),
			),
			$ast->orders()
		);
		$having = array_map( fn( WP_Markdown_Native_SQL_Predicate $predicate ): WP_Markdown_Native_Query_Predicate => $this->lower_predicate( $predicate, null ), $ast->having() );
		$union = null;
		if ( null !== $ast->union() ) {
			$union = $this->lower( $ast->union(), $outer_sources, $table_columns );
			if ( ! $union instanceof WP_Markdown_Native_Query_Plan ) {
				return $union;
			}
		}
		$derived = null === $ast->derived() ? null : $this->lower( $ast->derived(), array(), $table_columns );
		if ( null !== $derived && ! $derived instanceof WP_Markdown_Native_Query_Plan ) {
			return $derived;
		}
		return new WP_Markdown_Native_Query_Plan(
			$ast->table()->name(),
			$projection,
			$predicates,
			$ast->order()?->name(),
			$ast->limit() ?? PHP_INT_MAX,
			$ast->counts_all(),
			$ast->alias()?->name(),
			array_map( fn( WP_Markdown_Native_SQL_Identifier $column ): ?string => $this->column_source( $column, $base_source, $bindings ), $ast->projection() ),
			$joins,
			$ast->calculates_found_rows(),
			$ast->order_descending(),
			$ast->limit_offset(),
			$ast->is_distinct(),
			$ast->order()?->qualifier(),
			$order_by,
			$ast->is_contradiction(),
			$ast->group_by()?->name(),
			array_map(
				fn( array $aggregate ): array => array(
					'function' => $aggregate['function'],
					'column'   => $aggregate['column']?->name(),
					'source'   => $this->column_source( $aggregate['column'], $base_source, $bindings ),
					'alias'    => $aggregate['alias'],
					'distinct' => $aggregate['distinct'] ?? false,
					'expression' => isset( $aggregate['expression'] ) ? $this->lower_scalar_expression( $aggregate['expression'], $base_source, $flat_source, $bindings ) : null,
				),
				$ast->aggregates()
			),
			$scalar_projection
			,
			$having,
			$subqueries,
			$union,
			$scalar_predicates,
			$scalar_having,
			null === $ast->group_expression() ? null : $this->lower_scalar_expression( $ast->group_expression(), $base_source, $flat_source, $bindings ),
			$boolean_predicate,
			$derived,
			$ast->union_all(),
			array_map( fn( array $item ): array => array( 'column' => $item['column']->name(), 'descending' => $item['descending'], 'numeric' => str_starts_with( $item['column']->name(), '__union_ordinal_' ) ), $ast->union_orders() ),
			$ast->union_limit(),
			$ast->union_limit_offset(),
			array_map( fn( WP_Markdown_Native_SQL_Scalar_Expression $expression ): WP_Markdown_Native_Query_Scalar_Expression => $this->lower_scalar_expression( $expression, $base_source, $flat_source, $bindings ), $ast->group_expressions() ),
			$ast->index_hints()
		);
	}

	/** Resolve unqualified identifiers only when their source schemas are known. */
	private function column_bindings( WP_Markdown_Native_SQL_Select $ast, callable $table_columns ): array {
		$sources = array( $ast->alias()?->name() ?? $ast->table()->name() => $this->source_columns( $ast->table()->name(), $ast->derived(), $table_columns ) );
		$join_scopes = array();
		foreach ( $ast->joins() as $join ) {
			$sources[ $join->alias()->name() ] = $this->source_columns( $join->table()->name(), $join->derived(), $table_columns );
			foreach ( $join->on_predicates() as $predicate ) {
				foreach ( $this->predicate_columns( $predicate ) as $column ) {
					$join_scopes[ spl_object_id( $column ) ] = $sources;
				}
			}
			foreach ( $join->condition()?->columns() ?? array() as $column ) {
				$join_scopes[ spl_object_id( $column ) ] = $sources;
			}
		}
		$aliases = array_merge( array_column( $ast->scalar_projection(), 'alias' ), array_column( $ast->aggregates(), 'alias' ) );
		$order_aliases = array();
		foreach ( $ast->orders() as $order ) {
			if ( null === $order['column']->qualifier() && in_array( $order['column']->name(), $aliases, true ) ) {
				$order_aliases[ spl_object_id( $order['column'] ) ] = true;
			}
		}
		$bindings = array();
		foreach ( $this->referenced_columns( $ast ) as $column ) {
			if ( null !== $column->qualifier() || '*' === $column->name() || isset( $order_aliases[ spl_object_id( $column ) ] ) ) {
				continue;
			}
			$owners = array_keys( array_filter( $join_scopes[ spl_object_id( $column ) ] ?? $sources, static fn( array $columns ): bool => in_array( $column->name(), $columns, true ) ) );
			if ( 1 < count( $owners ) ) {
				throw new WP_Markdown_Native_SQL_Parse_Error( 'ambiguous_column', $column->sql_offset(), 'The unqualified column belongs to more than one query source.' );
			}
			if ( 1 === count( $owners ) ) {
				$bindings[ spl_object_id( $column ) ] = $owners[0];
			}
		}
		return $bindings;
	}

	/** Derived sources expose their projected names, not their underlying tables. */
	private function source_columns( string $table, ?WP_Markdown_Native_SQL_Select $derived, callable $table_columns ): array {
		if ( null === $derived ) {
			return $table_columns( $table ) ?? array();
		}
		if ( $derived->selects_all() ) {
			return $this->source_columns( $derived->table()->name(), $derived->derived(), $table_columns );
		}
		$columns = array();
		$inner_sources = array( $derived->alias()?->name() ?? $derived->table()->name() => array( $derived->table()->name(), $derived->derived() ) );
		foreach ( $derived->joins() as $join ) { $inner_sources[ $join->alias()->name() ] = array( $join->table()->name(), $join->derived() ); }
		foreach ( $derived->projection() as $column ) {
			if ( '*' === $column->name() && isset( $inner_sources[ $column->qualifier() ] ) ) {
				$source = $inner_sources[ $column->qualifier() ];
				$columns = array_merge( $columns, $this->source_columns( $source[0], $source[1], $table_columns ) );
			} else {
				$columns[] = $column->name();
			}
		}
		return array_merge( $columns, array_column( $derived->scalar_projection(), 'alias' ), array_column( $derived->aggregates(), 'alias' ) );
	}

	private function column_source( ?WP_Markdown_Native_SQL_Identifier $column, ?string $fallback, array $bindings ): ?string {
		return null === $column ? $fallback : ( $column->qualifier() ?? $bindings[ spl_object_id( $column ) ] ?? $fallback );
	}

	/** @param array<string,true> $outer_sources */
	private function lower_subquery( WP_Markdown_Native_SQL_Subquery_Predicate $predicate, array $outer_sources = array(), ?callable $table_columns = null, array $bindings = array() ): WP_Markdown_Native_Query_Subquery {
		$subquery = $this->lower( $predicate->query(), $outer_sources, $table_columns );
		if ( ! $subquery instanceof WP_Markdown_Native_Query_Plan ) {
			throw new WP_Markdown_Native_SQL_Parse_Error( 'unsupported_subquery_shape', $predicate->column()?->sql_offset() ?? 0, 'mdi-native could not lower the requested subquery.' );
		}
		return new WP_Markdown_Native_Query_Subquery( $predicate->operator(), $predicate->column()?->name(), $subquery, $this->column_source( $predicate->column(), null, $bindings ) );
	}

	/**
	 * Lower `(SELECT COUNT(*) FROM t WHERE t.inner = outer.column [AND ...])` to one grouped count.
	 *
	 * Grouping by the inner correlation column answers every outer row from a
	 * single read of the counted table. Any other shape is null, and runs per row.
	 *
	 * @param array<string,true> $outer_sources
	 */
	private function lower_count_subquery( WP_Markdown_Native_SQL_Select $query, array $outer_sources, ?string $flat_source, ?callable $table_columns ): ?WP_Markdown_Native_Query_Scalar_Expression {
		$plan = $this->lower( $query, $outer_sources, $table_columns );
		if ( ! $plan instanceof WP_Markdown_Native_Query_Plan
			|| ! $plan->counts_all() || $plan->calculates_found_rows() || $plan->is_unsatisfiable()
			|| array() !== $plan->joins() || null !== $plan->derived() || null !== $plan->union()
			|| null !== $plan->group_by() || array() !== $plan->having() || array() !== $plan->scalar_having()
			|| array() !== $plan->order_by() || PHP_INT_MAX !== $plan->limit() || 0 !== $plan->limit_offset()
			|| array() !== $plan->subqueries() || array() !== $plan->scalar_predicates() || null !== $plan->boolean_predicate()
		) {
			return null;
		}
		$inner       = $plan->table_alias() ?? $plan->table();
		$correlation = null;
		$filters     = array();
		foreach ( $plan->predicates() as $predicate ) {
			if ( null === $predicate->comparison_column() ) {
				if ( ! $this->is_local_filter( $predicate, $inner ) ) {
					return null;
				}
				$filters[] = $predicate;
				continue;
			}
			$left  = array( $predicate->source() ?? $inner, $predicate->column() );
			$right = array( $predicate->comparison_source() ?? $inner, $predicate->comparison_column() );
			if ( $inner !== $left[0] ) {
				list( $left, $right ) = array( $right, $left );
			}
			if ( null !== $correlation || '=' !== $predicate->operator() || $inner !== $left[0] || $inner === $right[0] ) {
				return null;
			}
			$correlation = array( $left[1], $right[0], $right[1] );
		}
		if ( null === $correlation ) {
			return null;
		}
		list( $inner_column, $outer_source, $outer_column ) = $correlation;
		$counts = new WP_Markdown_Native_Query_Plan(
			table: $plan->table(),
			projection: array( $inner_column ),
			predicates: $filters,
			order: null,
			limit: PHP_INT_MAX,
			table_alias: $plan->table_alias(),
			group_by: $inner_column,
			aggregates: array(
				array(
					'function' => 'COUNT',
					'column'   => null,
					'source'   => null,
					'alias'    => 'COUNT(*)',
					'distinct' => false,
				),
			),
			index_hints: $plan->index_hints()
		);
		return new WP_Markdown_Native_Query_Scalar_Expression( 'COUNT_SUBQUERY', $outer_column, null, array(), array(), null, $flat_source === $outer_source ? null : $outer_source, $counts );
	}

	/** Whether a predicate compares only the counted table's own columns with literals. */
	private function is_local_filter( WP_Markdown_Native_Query_Predicate $predicate, string $source ): bool {
		if ( null !== $predicate->comparison_column() || ( $predicate->source() ?? $source ) !== $source ) {
			return false;
		}
		foreach ( $predicate->any() as $nested ) {
			if ( ! $this->is_local_filter( $nested, $source ) ) {
				return false;
			}
		}
		return true;
	}

	private function lower_predicate( WP_Markdown_Native_SQL_Predicate $predicate, ?string $base_source = null, array $bindings = array() ): WP_Markdown_Native_Query_Predicate {
		$values = array_map( static fn( WP_Markdown_Native_SQL_Literal $literal ): int|string|null => $literal->value(), $predicate->values() );
		if ( 'IN' === $predicate->operator() || 'NOT IN' === $predicate->operator() ) {
			$has_null = in_array( null, $values, true );
			$values = array_values( array_unique( array_filter( $values, static fn( $value ): bool => null !== $value ), SORT_REGULAR ) );
			if ( $has_null ) {
				$values[] = null;
			}
		}
		return new WP_Markdown_Native_Query_Predicate(
			$predicate->column()->name(),
			$predicate->operator(),
			$values,
			$this->column_source( $predicate->column(), $base_source, $bindings ),
			array_map( fn( WP_Markdown_Native_SQL_Predicate $alternative ): WP_Markdown_Native_Query_Predicate => $this->lower_predicate( $alternative, $base_source, $bindings ), $predicate->any() ),
			$predicate->cast(),
			$predicate->comparison()?->name(),
			$this->column_source( $predicate->comparison(), null, $bindings )
		);
	}

	public function lower_scalar_expression( WP_Markdown_Native_SQL_Scalar_Expression $expression, ?string $base_source, ?string $flat_source = null, array $bindings = array() ): WP_Markdown_Native_Query_Scalar_Expression {
		if ( null !== $expression->subquery() ) {
			$plan = $this->lower( $expression->subquery(), $this->subquery_scope['sources'], $this->subquery_scope['columns'] );
			if ( ! $plan instanceof WP_Markdown_Native_Query_Plan ) {
				throw new WP_Markdown_Native_SQL_Parse_Error( 'unsupported_subquery_shape', $expression->subquery()->table()->sql_offset(), 'mdi-native could not lower the requested subquery.' );
			}
			$arguments = array_map( fn( WP_Markdown_Native_SQL_Scalar_Expression $argument ): WP_Markdown_Native_Query_Scalar_Expression => $this->lower_scalar_expression( $argument, $base_source, $flat_source, $bindings ), $expression->arguments() );
			foreach ( $plan->outer_columns() as $source => $columns ) {
				foreach ( $columns as $column ) {
					$arguments[] = new WP_Markdown_Native_Query_Scalar_Expression( 'column', $column, source: $flat_source === $source ? null : $source );
				}
			}
			return new WP_Markdown_Native_Query_Scalar_Expression( $expression->kind(), arguments: $arguments, subquery: $plan );
		}
		$source = $this->column_source( $expression->identifier(), $base_source, $bindings );
		return new WP_Markdown_Native_Query_Scalar_Expression(
			$expression->kind(),
			$expression->identifier()?->name(),
			$expression->literal(),
			array_map(
				fn( WP_Markdown_Native_SQL_Scalar_Expression $argument ): WP_Markdown_Native_Query_Scalar_Expression => $this->lower_scalar_expression( $argument, $base_source, $flat_source, $bindings ),
				$expression->arguments()
			),
			array_map(
				fn( array $branch ): array => array(
					'predicates' => array_map(
						fn( WP_Markdown_Native_SQL_Predicate|WP_Markdown_Native_SQL_Scalar_Predicate $predicate ): WP_Markdown_Native_Query_Predicate|WP_Markdown_Native_Query_Scalar_Predicate => $predicate instanceof WP_Markdown_Native_SQL_Scalar_Predicate
							? $this->lower_scalar_predicate( $predicate, $base_source, $flat_source, $bindings )
							: $this->lower_predicate( $predicate, $base_source, $bindings ),
						$branch['predicates']
					),
					'value' => $this->lower_scalar_expression( $branch['value'], $base_source, $flat_source, $bindings ),
			),
			$expression->branches()
		),
			null === $expression->else() ? null : $this->lower_scalar_expression( $expression->else(), $base_source, $flat_source, $bindings ),
			$flat_source === $source ? null : $source
		);
	}

	/** Lower one restriction over a single table's own row. */
	public function lower_row_predicate( WP_Markdown_Native_SQL_Predicate|WP_Markdown_Native_SQL_Scalar_Predicate $predicate, string $table ): WP_Markdown_Native_Query_Predicate|WP_Markdown_Native_Query_Scalar_Predicate {
		return $predicate instanceof WP_Markdown_Native_SQL_Scalar_Predicate
			? $this->lower_scalar_predicate( $predicate, null, $table )
			: $this->lower_predicate( $predicate );
	}

	private function lower_scalar_predicate( WP_Markdown_Native_SQL_Scalar_Predicate $predicate, ?string $base_source, ?string $flat_source = null, array $bindings = array() ): WP_Markdown_Native_Query_Scalar_Predicate {
		return new WP_Markdown_Native_Query_Scalar_Predicate( $this->lower_scalar_expression( $predicate->left(), $base_source, $flat_source, $bindings ), $predicate->operator(), $this->lower_scalar_expression( $predicate->right(), $base_source, $flat_source, $bindings ) );
	}

	/** @return array<int,WP_Markdown_Native_SQL_Identifier> */
	private function referenced_columns( WP_Markdown_Native_SQL_Select $ast ): array {
		$columns = $ast->projection();
		foreach ( $ast->scalar_projection() as $scalar ) {
			$columns = array_merge( $columns, $scalar['expression']->columns() );
		}
		foreach ( $ast->predicates() as $predicate ) {
			if ( $predicate instanceof WP_Markdown_Native_SQL_Subquery_Predicate ) {
				if ( null !== $predicate->column() ) { $columns[] = $predicate->column(); }
				continue;
			}
			$columns = array_merge( $columns, $this->predicate_columns( $predicate ) );
		}
		foreach ( $ast->scalar_predicates() as $predicate ) { $columns = array_merge( $columns, $predicate->columns() ); }
		if ( null !== $ast->boolean_predicate() ) {
			$columns = array_merge( $columns, $ast->boolean_predicate()->columns() );
		}
		foreach ( $ast->scalar_having() as $predicate ) { $columns = array_merge( $columns, $predicate->columns() ); }
		foreach ( $ast->group_expressions() as $expression ) { $columns = array_merge( $columns, $expression->columns() ); }
		foreach ( $ast->orders() as $item ) {
			if ( null !== ( $item['expression'] ?? null ) ) { $columns = array_merge( $columns, $item['expression']->columns() ); continue; }
			if ( null === ( $item['case'] ?? null ) ) {
				$columns[] = $item['column'];
				continue;
			}
			foreach ( $item['case']['branches'] as $branch ) {
				$columns = array_merge( $columns, $branch['condition']->columns() );
			}
		}
		foreach ( $ast->aggregates() as $aggregate ) {
			if ( isset( $aggregate['expression'] ) ) {
				$columns = array_merge( $columns, $aggregate['expression']->columns() );
			}
			if ( null !== $aggregate['column'] ) {
				$columns[] = $aggregate['column'];
			}
		}
		foreach ( $ast->joins() as $join ) {
			if ( null !== $join->left() ) { $columns[] = $join->left(); }
			if ( null !== $join->right() ) { $columns[] = $join->right(); }
			foreach ( $join->on_predicates() as $predicate ) {
				$columns = array_merge( $columns, $this->predicate_columns( $predicate ) );
			}
			$columns = array_merge( $columns, $join->condition()?->columns() ?? array() );
		}
		return $columns;
	}

	/** @return array<int,WP_Markdown_Native_SQL_Identifier> */
	private function predicate_columns( WP_Markdown_Native_SQL_Predicate $predicate ): array {
		$columns = array( $predicate->column() );
		if ( null !== $predicate->comparison() ) { $columns[] = $predicate->comparison(); }
		foreach ( $predicate->any() as $alternative ) {
			$columns = array_merge( $columns, $this->predicate_columns( $alternative ) );
		}
		return $columns;
	}

	private function failure( string $reason, string $message, int $sql_offset ): WP_Markdown_Query_Result {
		return WP_Markdown_Query_Result::failure(
			array(
				'code'       => 'markdown_db_native_unsupported_query',
				'reason'     => $reason,
				'message'    => $message,
				'sql_offset' => $sql_offset,
			)
		);
	}
}

final class WP_Markdown_Native_Select_AST_Parser {
	/** Row key and column source of the proposed row that VALUES(column) reads. */
	public const INSERTED_SOURCE = 'VALUES()';

	private int $current;
	private bool $contradiction = false;
	/** Whether expressions may read the proposed row through VALUES(column). */
	private bool $has_inserted_row = false;
	private bool $reads_one_row = false;

	/** @param array<int,WP_Markdown_Native_SQL_Token> $tokens */
	public function __construct( private readonly array $tokens, int $position = 0 ) {
		$this->current = $position;
	}

	public function parse(): WP_Markdown_Native_SQL_Select|WP_Markdown_Native_SQL_Found_Rows {
		$result = WP_Markdown_Native_SQL_Token::LEFT_PAREN === $this->current()->type()
			? $this->parenthesized_query_expression()
			: $this->select( false );
		$this->expect_type( WP_Markdown_Native_SQL_Token::END );
		return $result;
	}

	/** Parse one SELECT embedded in a statement owned by another parser. */
	public function parse_nested(): WP_Markdown_Native_SQL_Select|WP_Markdown_Native_SQL_Found_Rows {
		return $this->select( true );
	}

	/** Report the next token after a nested SELECT. */
	public function position(): int {
		return $this->current;
	}

	/** Parse grouped UNION operands while retaining branch-local ORDER BY and LIMIT. */
	private function parenthesized_query_expression(): WP_Markdown_Native_SQL_Select {
		$this->expect_type( WP_Markdown_Native_SQL_Token::LEFT_PAREN );
		$expression = WP_Markdown_Native_SQL_Token::LEFT_PAREN === $this->current()->type()
			? $this->parenthesized_query_expression()
			: $this->select( true );
		$this->expect_type( WP_Markdown_Native_SQL_Token::RIGHT_PAREN );
		$has_union = false;
		while ( $this->match_keyword( 'UNION' ) ) {
			$has_union = true;
			$all = $this->match_keyword( 'ALL' );
			$unparenthesized = WP_Markdown_Native_SQL_Token::LEFT_PAREN !== $this->current()->type();
			$branch = ! $unparenthesized
				? $this->parenthesized_query_expression()
				: $this->select( true );
			if ( ! $branch instanceof WP_Markdown_Native_SQL_Select ) {
				$this->unsupported( $this->current() );
			}
			$expression = $expression->append_union( $branch, $all );
			if ( $unparenthesized ) {
				$orders = array() !== $branch->union_orders() ? $branch->union_orders() : $branch->orders();
				$limit = null !== $branch->union_limit() ? $branch->union_limit() : $branch->limit();
				$offset = null !== $branch->union_limit() ? $branch->union_limit_offset() : $branch->limit_offset();
				return $expression->with_union_tail( $orders, $limit, $offset );
			}
		}
		if ( ! $has_union ) { return $expression; }
		$orders = array();
		if ( $this->match_keyword( 'ORDER' ) ) {
			$this->expect_keyword( 'BY' );
			do {
				$column = WP_Markdown_Native_SQL_Token::INTEGER === $this->current()->type()
					? new WP_Markdown_Native_SQL_Identifier( '__union_ordinal_' . $this->integer( 'overflow_order', 'mdi-native cannot decode an overflowing UNION ORDER BY ordinal.' ), $this->current()->sql_offset() )
					: $this->identifier();
				$descending = ! $this->match_keyword( 'ASC' ) && $this->match_keyword( 'DESC' );
				$orders[] = array( 'column' => $column, 'descending' => $descending );
			} while ( $this->match_type( WP_Markdown_Native_SQL_Token::COMMA ) );
		}
		$limit = null;
		$offset = 0;
		if ( $this->match_keyword( 'LIMIT' ) ) {
			$limit = $this->integer( 'overflow_limit', 'mdi-native cannot apply the requested LIMIT.' );
			if ( $this->match_keyword( 'OFFSET' ) ) { $offset = $this->integer( 'overflow_limit', 'mdi-native cannot apply the requested LIMIT.' ); }
		}
		return $expression->with_union_tail( $orders, $limit, $offset );
	}

	private function select( bool $nested ): WP_Markdown_Native_SQL_Select|WP_Markdown_Native_SQL_Found_Rows {
		$this->expect_keyword( 'SELECT' );
		if ( $this->matches_function( 'FOUND_ROWS' ) ) {
			$this->unqualified_identifier();
			$this->expect_type( WP_Markdown_Native_SQL_Token::LEFT_PAREN );
			$this->expect_type( WP_Markdown_Native_SQL_Token::RIGHT_PAREN );
			return new WP_Markdown_Native_SQL_Found_Rows();
		}
		$calculate_found_rows = $this->match_keyword( 'SQL_CALC_FOUND_ROWS' );
		$distinct = $this->match_keyword( 'DISTINCT' );
		$select_all = $this->match_type( WP_Markdown_Native_SQL_Token::STAR );
		$count_all = false;
		$projects_subquery = false;
		$group = null;
		$aggregates = array();
		$projection = array();
		$scalar_projection = array();
		// COUNT(*) reports over rows; COUNT(column) counts values, so it is an
		// aggregate like the others rather than the row-count shortcut.
		$counts_rows = $this->matches_function( 'COUNT' )
			&& WP_Markdown_Native_SQL_Token::STAR === ( $this->tokens[ $this->current + 2 ] ?? null )?->type()
			&& 'FROM' === strtoupper( (string) ( $this->tokens[ $this->current + 4 ] ?? null )?->value() );
		if ( ! $select_all && $counts_rows ) {
			$count_all = true;
			$this->identifier();
			$this->expect_type( WP_Markdown_Native_SQL_Token::LEFT_PAREN );
			$this->expect_type( WP_Markdown_Native_SQL_Token::STAR );
			$this->expect_type( WP_Markdown_Native_SQL_Token::RIGHT_PAREN );
		} elseif ( ! $select_all ) {
			do {
				if ( $this->match_keyword( 'NULL' ) ) {
					$scalar_projection[] = array(
						'expression' => new WP_Markdown_Native_SQL_Scalar_Expression( 'literal', null, null ),
						'alias' => $this->match_keyword( 'AS' ) ? $this->unqualified_identifier()->name() : 'NULL',
						'position' => count( $projection ) + count( $scalar_projection ),
					);
					continue;
				}
				if ( ! $nested && $this->matches_subquery() ) {
					$projects_subquery   = true;
					$scalar_projection[] = array(
						'expression' => $this->scalar_primary(),
						'alias'      => $this->scalar_alias(),
						'position'   => count( $projection ) + count( $scalar_projection ),
					);
					continue;
				}
				$aggregate = $this->match_aggregate();
				if ( null !== $aggregate ) {
					$aggregates[] = $aggregate;
					continue;
				}
				if ( $this->matches_scalar_expression() ) {
					$start               = $this->current;
					$expression          = $this->scalar_value();
					$label               = implode( '', array_map( static fn( WP_Markdown_Native_SQL_Token $token ): string => $token->lexeme(), array_slice( $this->tokens, $start, $this->current - $start ) ) );
					$scalar_projection[] = array(
						'expression' => $expression,
						'alias'      => $this->match_keyword( 'AS' ) || WP_Markdown_Native_SQL_Token::WORD === $this->current()->type() ? $this->unqualified_identifier()->name() : $label,
						'position'   => count( $projection ) + count( $scalar_projection ),
					);
					continue;
				}
				if ( in_array( $this->current()->type(), array( WP_Markdown_Native_SQL_Token::INTEGER, WP_Markdown_Native_SQL_Token::DECIMAL, WP_Markdown_Native_SQL_Token::STRING ), true ) ) {
					$literal = $this->literal();
					$scalar_projection[] = array(
						'expression' => new WP_Markdown_Native_SQL_Scalar_Expression( 'literal', null, $literal->value() ),
						'alias' => $this->match_keyword( 'AS' ) ? $this->unqualified_identifier()->name() : (string) $literal->value(),
						'position' => count( $projection ) + count( $scalar_projection ),
					);
					continue;
				}
				$column     = $this->identifier();
				$membership = $nested ? null : $this->subquery_membership( new WP_Markdown_Native_SQL_Scalar_Expression( 'column', $column ) );
				if ( null !== $membership ) {
					$projects_subquery   = true;
					$scalar_projection[] = array(
						'expression' => $membership,
						'alias'      => $this->scalar_alias(),
						'position'   => count( $projection ) + count( $scalar_projection ),
					);
				} elseif ( $this->match_keyword( 'AS' ) ) {
					$scalar_projection[] = array(
						'expression' => new WP_Markdown_Native_SQL_Scalar_Expression( 'column', $column ),
						'alias' => $this->unqualified_identifier()->name(),
						'position' => count( $projection ) + count( $scalar_projection ),
					);
				} else {
					$projection[] = $column;
				}
			} while ( $this->match_type( WP_Markdown_Native_SQL_Token::COMMA ) );
		}

		$this->expect_keyword( 'FROM' );
		list( $table, $alias, $derived, $index_hints ) = $this->source( true );
		$joins = array();
		while ( true ) {
			$cross = $this->match_keyword( 'CROSS' );
			if ( $cross ) {
				$this->expect_keyword( 'JOIN' );
			}
			if ( $cross || $this->match_type( WP_Markdown_Native_SQL_Token::COMMA ) ) {
				list( $join_table, $join_alias, $join_derived, $join_hints ) = $this->source( false );
				$index_hints = array_merge( $index_hints, $join_hints );
				$joins[] = new WP_Markdown_Native_SQL_Join( $join_table, $join_alias, null, null, false, array(), $join_derived );
				continue;
			}
			$join_kind = $this->match_join_kind();
			if ( null === $join_kind ) {
				break;
			}
			list( $join_table, $join_alias, $join_derived, $join_hints ) = $this->source( false );
			$index_hints = array_merge( $index_hints, $join_hints );
			$this->expect_keyword( 'ON' );
			$on_predicates = array();

			$equality = null;
			$equality_index = null;
			list( $on, $condition ) = $this->join_condition();
			foreach ( $on as $index => $predicate ) {
				if ( ! $predicate instanceof WP_Markdown_Native_SQL_Predicate ) {
					$this->unsupported( $this->current() );
				}
				$on_predicates[ $index ] = $predicate;
				if ( null === $equality && '=' === $predicate->operator() && null !== $predicate->comparison() ) {
					$equality = $predicate;
					$equality_index = $index;
				}
			}
			$left = null === $equality ? null : $equality->column();
			$right = null === $equality ? null : $equality->comparison();
			if ( null !== $equality_index && null !== $left && null !== $right ) {
				$on_predicates[ $equality_index ] = new WP_Markdown_Native_SQL_Predicate( $left, '=', array(), array(), null, $right );
			}
			$joins[] = new WP_Markdown_Native_SQL_Join( $join_table, $join_alias, $left, $right, 'left' === $join_kind, array_values( $on_predicates ), $join_derived, $condition );
		}
		if ( null === $alias && array() !== $joins ) {
			$alias = $table;
		}
		$predicates = array();
		$scalar_predicates = array();
		$boolean_predicate = null;
		$subqueries = array();
		if ( $this->match_keyword( 'WHERE' ) ) {
			$where_groups = $this->boolean_disjunction();
			if ( array() === $where_groups ) {
				$this->contradiction = true;
				$where_groups        = array( array() );
			}
			$has_scalar = false;
			$has_subquery = false;
			foreach ( $where_groups as $where_group ) { foreach ( $where_group as $predicate ) { $has_scalar = $has_scalar || $predicate instanceof WP_Markdown_Native_SQL_Scalar_Predicate; $has_subquery = $has_subquery || $predicate instanceof WP_Markdown_Native_SQL_Subquery_Predicate; } }
			if ( $has_scalar || $this->requires_boolean_plan( $where_groups ) ) {
				$boolean_predicate = new WP_Markdown_Native_SQL_Boolean_Predicate( $where_groups );
			} else foreach ( $this->coalesce_boolean_groups( $where_groups, $this->current()->sql_offset() ) as $predicate ) {
				if ( $predicate instanceof WP_Markdown_Native_SQL_Subquery_Predicate ) {
					$subqueries[] = $predicate;
				} elseif ( $predicate instanceof WP_Markdown_Native_SQL_Scalar_Predicate ) {
					$scalar_predicates[] = $predicate;
				} else {
					$predicates[] = $predicate;
				}
			}
		}
		$grouped = WP_Markdown_Native_SQL_Token::KEYWORD === $this->current()->type()
			&& 0 === strcasecmp( 'GROUP', (string) $this->current()->value() );
		// An ungrouped aggregate reports one row over the whole match, which is
		// only answerable here when no projected column rides alongside it.
		if ( array() !== $aggregates && ! $grouped && ( array() !== $projection || array() !== $joins ) ) {
			$this->unsupported( $this->current() );
		}
		if ( $grouped ) {
			if ( $count_all ) {
				$this->unsupported( $this->current() );
			}
			$this->expect_keyword( 'GROUP' );
			$this->expect_keyword( 'BY' );
			$group_expression = $this->scalar_value();
			$group_expressions = array( $group_expression );
			$group = $group_expression->identifier();
			if ( null === $group ) {
				$group = new WP_Markdown_Native_SQL_Identifier( '__scalar_group', $this->current()->sql_offset() );
			}
			// Aggregate rows are keyed from their complete scalar projection at
			// execution time. Retain the first expression for legacy plan fields
			// while accepting each additional projected grouping expression.
			while ( $this->match_type( WP_Markdown_Native_SQL_Token::COMMA ) ) {
				$group_expressions[] = $this->scalar_value();
			}
			if ( ! $this->contradiction ) {
				// Every projected column must be functionally dependent on the
				// grouping column. A wildcard over the grouped table qualifies
				// because its identity is the group.
				foreach ( $projection as $column ) {
					$same_column = false;
					foreach ( $group_expressions as $expression ) {
						$identifier = 'column' === $expression->kind() ? $expression->identifier() : null;
						$same_column = $same_column || ( null !== $identifier && $column->name() === $identifier->name() && $column->qualifier() === $identifier->qualifier() );
					}
					$grouped_wildcard = '*' === $column->name() && null !== $group->qualifier() && $column->qualifier() === $group->qualifier();
					if ( ! $same_column && ! $grouped_wildcard ) {
						throw new WP_Markdown_Native_SQL_Parse_Error(
							'unsupported_group',
							$group->sql_offset(),
							'mdi-native supports GROUP BY only as identity grouping of the selected column.'
						);
					}
				}
				if ( array() === $aggregates ) {
					$distinct = true;
				}
			}
		}
		$having = array();
		$scalar_having = array();
		if ( $this->match_keyword( 'HAVING' ) ) {
			foreach ( $this->conjunction() as $predicate ) {
				if ( $predicate instanceof WP_Markdown_Native_SQL_Subquery_Predicate ) {
					$this->unsupported( $this->current() );
				}
				if ( $predicate instanceof WP_Markdown_Native_SQL_Scalar_Predicate ) { $scalar_having[] = $predicate; } else { $having[] = $predicate; }
			}
			if ( ! $grouped && array() !== $having ) {
				$scalar_by_alias = array_column( $scalar_projection, 'expression', 'alias' );
				foreach ( $having as $index => $predicate ) {
					$values = $predicate->values();
					$expression = $scalar_by_alias[ $predicate->column()->name() ] ?? null;
					if ( null === $expression || 1 !== count( $values ) || ! in_array( $predicate->operator(), array( '=', '<>', '<', '<=', '>', '>=' ), true ) ) {
						continue;
					}
					$scalar_having[] = new WP_Markdown_Native_SQL_Scalar_Predicate( $expression, $predicate->operator(), new WP_Markdown_Native_SQL_Scalar_Expression( 'literal', null, $values[0]->value() ) );
					unset( $having[ $index ] );
				}
				$having = array_values( $having );
			}
			if ( array() !== $having && ( ! $grouped || array() === $aggregates ) ) { $this->unsupported( $this->current() ); }
			$aggregate_aliases = array_column( $aggregates, 'alias' );
			foreach ( $having as $predicate ) {
				if ( ! in_array( $predicate->column()->name(), $aggregate_aliases, true ) || ! in_array( $predicate->operator(), array( '=', '<>', '<', '<=', '>', '>=' ), true ) ) {
					$this->unsupported( $this->current() );
				}
			}
		}
		if ( $projects_subquery && ( $grouped || array() !== $aggregates || array() !== $having || array() !== $scalar_having ) ) {
			$unsupported = new WP_Markdown_Native_SQL_Parse_Error( 'unsupported_subquery_shape', $table->sql_offset(), 'mdi-native does not combine a SELECT-list subquery with aggregates, GROUP BY, or HAVING.' );
			throw $unsupported;
		}
		$orders = array();
		if ( $this->match_keyword( 'ORDER' ) ) {
			$this->expect_keyword( 'BY' );
			do {
				$expression = null;
				$parenthesized = $this->match_type( WP_Markdown_Native_SQL_Token::LEFT_PAREN );
				$case          = $this->case_order();
				if ( null === $case && ( $parenthesized || $this->matches_function( 'EXISTS' ) ) ) {
					$case = $this->predicate_order( $parenthesized );
				}
				$field = null;
				if ( null !== $case ) {
					if ( array() !== $aggregates || $count_all ) {
						$this->unsupported( $this->current() );
					}
					$column = new WP_Markdown_Native_SQL_Identifier( '__case_order', $this->current()->sql_offset() );
					if ( $parenthesized ) {
						$this->expect_type( WP_Markdown_Native_SQL_Token::RIGHT_PAREN );
					}
				} elseif ( $this->matches_function( 'FIELD' ) ) {
					$this->unqualified_identifier();
					$this->expect_type( WP_Markdown_Native_SQL_Token::LEFT_PAREN );
					$column = $this->identifier();
					$field = array();
					while ( $this->match_type( WP_Markdown_Native_SQL_Token::COMMA ) ) {
						$field[] = $this->literal()->value();
					}
					$this->expect_type( WP_Markdown_Native_SQL_Token::RIGHT_PAREN );
					if ( array() === $field ) {
						$this->unsupported( $this->current() );
					}
				} elseif ( $parenthesized ) {
					$expression = $this->scalar_value();
					$this->expect_type( WP_Markdown_Native_SQL_Token::RIGHT_PAREN );
					$columns = $expression->columns();
					$column = $columns[0] ?? new WP_Markdown_Native_SQL_Identifier( '__scalar_order', $this->current()->sql_offset() );
				} elseif ( $this->matches_scalar_expression() ) {
					$expression = $this->scalar_expression();
					$columns = $expression->columns();
					$column = $columns[0] ?? new WP_Markdown_Native_SQL_Identifier( '__scalar_order', $this->current()->sql_offset() );
				} else {
					if ( $parenthesized ) {
						$this->unsupported( $this->current() );
					}
					if ( WP_Markdown_Native_SQL_Token::INTEGER === $this->current()->type() ) {
						$ordinal_offset = $this->current()->sql_offset();
						$ordinal = $this->integer( 'overflow_order', 'mdi-native cannot decode an overflowing UNION ORDER BY ordinal.' );
						if ( 1 > $ordinal ) { $this->unsupported( $this->current() ); }
						$column = new WP_Markdown_Native_SQL_Identifier( '__union_ordinal_' . $ordinal, $ordinal_offset );
					} else {
						$column = $this->identifier();
						foreach ( $scalar_projection as $scalar ) {
							if ( $scalar['alias'] === $column->name() && null === $column->qualifier() ) {
								$expression = $scalar['expression'];
								break;
							}
						}
					}
				}
				$numeric = false;
				if ( null === $case && $this->match_type( WP_Markdown_Native_SQL_Token::PLUS ) ) {
					$this->integer( 'overflow_scalar', 'mdi-native cannot decode an overflowing integer literal.' );
					$numeric = true;
				}
				// WordPress ranks search results by ORDER BY <column> LIKE
				// <pattern>, which sorts on whether the row matched.
				$like = null;
				if ( null === $case && $this->match_keyword( 'LIKE' ) ) {
					$like = $this->like_pattern()->value();
				}
				$descending = false;
				if ( ! $this->match_keyword( 'ASC' ) && $this->match_keyword( 'DESC' ) ) {
					$descending = true;
				}
				$orders[] = array(
					'column'     => $column,
					'descending' => $descending,
					'numeric'    => $numeric,
					'like'       => $like,
					'field'      => $field,
					'case'       => $case,
					'expression' => $expression ?? null,
				);
			} while ( $this->match_type( WP_Markdown_Native_SQL_Token::COMMA ) );
		}
		$limit = null;
		$limit_offset = 0;
		if ( $this->match_keyword( 'LIMIT' ) ) {
			$limit = $this->integer( 'overflow_limit', 'mdi-native cannot apply the requested LIMIT.' );
			if ( $this->match_type( WP_Markdown_Native_SQL_Token::COMMA ) ) {
				$limit_offset = $limit;
				$limit = $this->integer( 'overflow_limit', 'mdi-native cannot apply the requested LIMIT.' );
				if ( $limit_offset > PHP_INT_MAX - $limit ) {
					throw new WP_Markdown_Native_SQL_Parse_Error( 'overflow_limit', $this->current()->sql_offset(), 'mdi-native cannot apply the requested LIMIT.' );
				}
			} elseif ( $this->match_keyword( 'OFFSET' ) ) {
				$limit_offset = $this->integer( 'overflow_limit', 'mdi-native cannot apply the requested LIMIT.' );
			}
		}
		$union = null;
		$union_all = false;
		$union_orders = array();
		$union_limit = null;
		$union_limit_offset = 0;
		if ( $this->match_keyword( 'UNION' ) ) {
			$union_all = $this->match_keyword( 'ALL' );
			$union = WP_Markdown_Native_SQL_Token::LEFT_PAREN === $this->current()->type()
				? $this->parenthesized_query_expression()
				: $this->select( $nested );
			if ( ! $union instanceof WP_Markdown_Native_SQL_Select ) {
				$this->unsupported( $this->current() );
			}
			// An unparenthesized final branch owns syntactic ORDER/LIMIT tokens, but
			// MySQL applies them to the complete UNION result. Parenthesized sources
			// are parsed through source() and keep their branch-local clauses.
			$union_orders = array() !== $union->union_orders() ? $union->union_orders() : $union->orders();
			foreach ( $union_orders as $item ) {
				if ( isset( $item['case'] ) ) {
					$this->unsupported( $this->current() );
				}
			}
			$union_limit = null !== $union->union_limit() ? $union->union_limit() : $union->limit();
			$union_limit_offset = null !== $union->union_limit() ? $union->union_limit_offset() : $union->limit_offset();
			$union = $union->without_order_limit();
		}
		// The native backend has one writer, so row locks have no additional
		// effect. Accept this common lock-then-write hint without weakening the
		// grammar for other trailing clauses.
		if ( $this->match_keyword( 'FOR' ) ) {
			$this->expect_keyword( 'UPDATE' );
		}
		return new WP_Markdown_Native_SQL_Select( $select_all, $count_all, $projection, $table, $predicates, $orders, $limit, $alias, $joins, $calculate_found_rows, $limit_offset, $distinct, $this->contradiction, $group, $aggregates, $scalar_projection, $having, $subqueries, $union, $scalar_predicates, $scalar_having, $grouped ? $group_expression : null, $boolean_predicate, $derived, $union_all, $union_orders, $union_limit, $union_limit_offset, $grouped ? $group_expressions : array(), $index_hints );
	}

	/** @return array{WP_Markdown_Native_SQL_Identifier,?WP_Markdown_Native_SQL_Identifier,?WP_Markdown_Native_SQL_Select,array} */
	private function source( bool $base ): array {
		if ( ! $this->match_type( WP_Markdown_Native_SQL_Token::LEFT_PAREN ) ) {
			$table = $this->unqualified_identifier();
			$alias = null;
			if ( $this->match_keyword( 'AS' ) ) {
				$alias = $this->unqualified_identifier();
			} elseif ( $this->matches_identifier() && ( WP_Markdown_Native_SQL_Token::QUOTED_IDENTIFIER === $this->current()->type() || ! in_array( strtoupper( (string) $this->current()->value() ), array( 'USE', 'FORCE', 'IGNORE' ), true ) ) && ( ! $base || ! $this->is_on() ) ) {
				$alias = $this->unqualified_identifier();
			}
			if ( ! $base && null === $alias ) {
				$alias = $table;
			}
			$hints = array();
			$access_mode = null;
			while ( WP_Markdown_Native_SQL_Token::WORD === $this->current()->type() && in_array( strtoupper( (string) $this->current()->value() ), array( 'USE', 'FORCE', 'IGNORE' ), true ) ) {
				$mode = strtoupper( (string) $this->current()->value() );
				if ( 'IGNORE' !== $mode ) {
					if ( null !== $access_mode && $access_mode !== $mode ) {
						$this->unsupported( $this->current() );
					}
					$access_mode = $mode;
				}
				++$this->current;
				if ( WP_Markdown_Native_SQL_Token::WORD !== $this->current()->type() || ! in_array( strtoupper( (string) $this->current()->value() ), array( 'INDEX', 'KEY' ), true ) ) {
					$this->unsupported( $this->current() );
				}
				++$this->current;
				if ( $this->match_keyword( 'FOR' ) ) {
					if ( ! $this->match_keyword( 'JOIN' ) ) {
						if ( ! $this->match_keyword( 'ORDER' ) && ! $this->match_keyword( 'GROUP' ) ) {
							$this->unsupported( $this->current() );
						}
						$this->expect_keyword( 'BY' );
					}
				}
				$this->expect_type( WP_Markdown_Native_SQL_Token::LEFT_PAREN );
				$indexes = array();
				if ( ! $this->match_type( WP_Markdown_Native_SQL_Token::RIGHT_PAREN ) ) {
					do {
						$indexes[] = $this->unqualified_identifier()->name();
					} while ( $this->match_type( WP_Markdown_Native_SQL_Token::COMMA ) );
					$this->expect_type( WP_Markdown_Native_SQL_Token::RIGHT_PAREN );
				} elseif ( 'USE' !== $mode ) {
					$this->unsupported( $this->current() );
				}
				$hints[] = array( 'table' => $table->name(), 'mode' => $mode, 'indexes' => $indexes );
			}
			return array( $table, $alias, null, $hints );
		}
		$derived = $this->select( true );
		if ( ! $derived instanceof WP_Markdown_Native_SQL_Select ) {
			$this->unsupported( $this->current() );
		}
		$this->expect_type( WP_Markdown_Native_SQL_Token::RIGHT_PAREN );
		$this->match_keyword( 'AS' );
		$alias = $this->unqualified_identifier();
		return array( $alias, $alias, $derived, array() );
	}

	private function matches_scalar_expression(): bool {
		return WP_Markdown_Native_SQL_Token::LEFT_PAREN === $this->current()->type()
			|| ( $this->has_inserted_row && $this->matches_function( 'VALUES' ) )
			|| in_array( strtoupper( (string) $this->current()->value() ), array( 'CONCAT', 'COALESCE', 'SUBSTRING', 'SUBSTR', 'SUBSTRING_INDEX', 'CAST', 'YEAR', 'MONTH', 'DATE_FORMAT', 'DATE', 'TIME', 'NOW', 'UTC_TIMESTAMP', 'CURDATE', 'UNIX_TIMESTAMP', 'FROM_UNIXTIME', 'DATEDIFF', 'TIMESTAMPDIFF', 'DATE_ADD', 'DATE_SUB', 'DAY', 'DAYOFMONTH', 'DAYOFYEAR', 'WEEKDAY', 'WEEK', 'SECOND', 'HOUR', 'MINUTE', 'DAYOFWEEK', 'GREATEST', 'LEAST', 'IF', 'IFNULL', 'NULLIF', 'LOWER', 'UPPER', 'TRIM', 'LENGTH', 'CHAR_LENGTH', 'HEX', 'REPLACE', 'LEFT', 'RIGHT', 'LOCATE', 'INSTR', 'MD5', 'SHA1', 'JSON_VALID', 'JSON_REMOVE', 'JSON_CONTAINS_PATH', 'ABS', 'ROUND', 'FLOOR', 'CEIL', 'MOD', 'POW', 'SQRT', 'RADIANS', 'DEGREES', 'SIN', 'COS', 'TAN', 'ACOS', 'ASIN', 'ATAN', 'ATAN2', 'RAND' ), true )
			&& WP_Markdown_Native_SQL_Token::LEFT_PAREN === ( $this->tokens[ $this->current + 1 ] ?? null )?->type()
			|| ( WP_Markdown_Native_SQL_Token::KEYWORD === $this->current()->type() && 0 === strcasecmp( 'CASE', (string) $this->current()->value() ) );
	}

	private function scalar_alias(): string {
		$this->expect_keyword( 'AS' );
		return $this->unqualified_identifier()->name();
	}

	private function scalar_expression(): WP_Markdown_Native_SQL_Scalar_Expression {
		if ( $this->matches_subquery() ) {
			return $this->scalar_primary();
		}
		if ( $this->match_type( WP_Markdown_Native_SQL_Token::LEFT_PAREN ) ) {
			$expression = $this->scalar_value();
			$this->expect_type( WP_Markdown_Native_SQL_Token::RIGHT_PAREN );
			return $expression;
		}
		if ( $this->has_inserted_row && $this->matches_function( 'VALUES' ) ) {
			return $this->upsert_operand();
		}
		if ( $this->match_keyword( 'CASE' ) ) {
			$case = $this->searched_case();
			return new WP_Markdown_Native_SQL_Scalar_Expression( 'CASE', null, null, array(), $case['branches'], else: $case['else'] );
		}
		$function = strtoupper( (string) $this->unqualified_identifier()->name() );
		$this->expect_type( WP_Markdown_Native_SQL_Token::LEFT_PAREN );
		if ( 'CAST' === $function ) {
			$argument = $this->scalar_value();
			$this->expect_keyword( 'AS' );
			$target = $this->current();
			$type   = strtoupper( $this->unqualified_identifier()->name() );
			if ( ! in_array( $type, array( 'UNSIGNED', 'SIGNED', 'CHAR', 'DECIMAL' ), true ) ) {
				$this->unsupported( $target );
			}
			$decimal = array();
			if ( 'DECIMAL' === $type && $this->match_type( WP_Markdown_Native_SQL_Token::LEFT_PAREN ) ) {
				$precision = $this->literal();
				$this->expect_type( WP_Markdown_Native_SQL_Token::COMMA );
				$scale = $this->literal();
				$this->expect_type( WP_Markdown_Native_SQL_Token::RIGHT_PAREN );
				if ( ! is_int( $precision->value() ) || ! is_int( $scale->value() ) || $precision->value() < 1 || $precision->value() > 65 || $scale->value() < 0 || $scale->value() > min( 30, $precision->value() ) ) {
					throw new WP_Markdown_Native_SQL_Parse_Error( 'unsupported_decimal_domain', $precision->sql_offset(), 'mdi-native supports DECIMAL precision 1..65 and scale 0..min(30, precision).' );
				}
				$decimal = array(
					new WP_Markdown_Native_SQL_Scalar_Expression( 'literal', null, $precision->value() ),
					new WP_Markdown_Native_SQL_Scalar_Expression( 'literal', null, $scale->value() ),
				);
			}
			$this->expect_type( WP_Markdown_Native_SQL_Token::RIGHT_PAREN );
			return new WP_Markdown_Native_SQL_Scalar_Expression( 'CAST_' . $type, null, null, array_merge( array( $argument ), $decimal ) );
		}
		if ( in_array( $function, array( 'DATE_ADD', 'DATE_SUB' ), true ) ) {
			$arguments = array( $this->scalar_value() );
			$this->expect_type( WP_Markdown_Native_SQL_Token::COMMA );
			$this->expect_keyword( 'INTERVAL' );
			$value = $this->scalar_value();
			$unit = strtoupper( $this->unqualified_identifier()->name() );
			$this->expect_type( WP_Markdown_Native_SQL_Token::RIGHT_PAREN );
			return new WP_Markdown_Native_SQL_Scalar_Expression( $function, null, null, array( $arguments[0], $value, new WP_Markdown_Native_SQL_Scalar_Expression( 'literal', null, $unit ) ) );
		}
		if ( 'TIMESTAMPDIFF' === $function ) {
			$unit = strtoupper( $this->unqualified_identifier()->name() );
			$this->expect_type( WP_Markdown_Native_SQL_Token::COMMA );
			$arguments = array( new WP_Markdown_Native_SQL_Scalar_Expression( 'literal', null, $unit ), $this->scalar_value() );
			$this->expect_type( WP_Markdown_Native_SQL_Token::COMMA );
			$arguments[] = $this->scalar_value();
			$this->expect_type( WP_Markdown_Native_SQL_Token::RIGHT_PAREN );
			return new WP_Markdown_Native_SQL_Scalar_Expression( $function, null, null, $arguments );
		}
		$arguments = array();
		if ( ! $this->match_type( WP_Markdown_Native_SQL_Token::RIGHT_PAREN ) ) {
			$arguments[] = $this->scalar_value();
			while ( $this->match_type( WP_Markdown_Native_SQL_Token::COMMA ) ) {
				$arguments[] = $this->scalar_value();
			}
			$this->expect_type( WP_Markdown_Native_SQL_Token::RIGHT_PAREN );
		}
		$valid = match ( $function ) {
			'CONCAT', 'COALESCE', 'JSON_REMOVE' => 2 <= count( $arguments ),
			'JSON_CONTAINS_PATH' => 3 <= count( $arguments ),
			'SUBSTRING', 'SUBSTR', 'SUBSTRING_INDEX' => 3 === count( $arguments ),
			'YEAR', 'MONTH', 'DATE', 'TIME', 'FROM_UNIXTIME', 'DAY', 'DAYOFMONTH', 'DAYOFYEAR', 'WEEKDAY', 'SECOND', 'HOUR', 'MINUTE', 'DAYOFWEEK', 'LOWER', 'UPPER', 'TRIM', 'LENGTH', 'CHAR_LENGTH', 'HEX', 'MD5', 'SHA1', 'JSON_VALID', 'ABS', 'FLOOR', 'CEIL', 'SQRT', 'RADIANS', 'DEGREES', 'SIN', 'COS', 'TAN', 'ACOS', 'ASIN', 'ATAN' => 1 === count( $arguments ),
			'UNIX_TIMESTAMP', 'RAND' => 0 === count( $arguments ) || 1 === count( $arguments ),
			'WEEK' => 2 === count( $arguments ) && 1 === (int) $arguments[1]->literal(),
			'DATE_FORMAT', 'DATEDIFF', 'IFNULL', 'NULLIF', 'LEFT', 'RIGHT', 'LOCATE', 'INSTR', 'MOD', 'POW', 'ATAN2' => 2 === count( $arguments ),
			'ROUND' => in_array( count( $arguments ), array( 1, 2 ), true ),
			'GREATEST', 'LEAST' => 2 <= count( $arguments ),
			'IF', 'REPLACE' => 3 === count( $arguments ),
			'NOW', 'UTC_TIMESTAMP', 'CURDATE' => 0 === count( $arguments ),
			default => false,
		};
		if ( ! $valid ) { $this->unsupported( $this->current() ); }
		if ( 'SUBSTR' === $function ) {
			$function = 'SUBSTRING';
		}
		if ( 'INSTR' === $function ) {
			// INSTR(string, substring) is LOCATE(substring, string).
			return new WP_Markdown_Native_SQL_Scalar_Expression( 'LOCATE', null, null, array_reverse( $arguments ) );
		}
		return new WP_Markdown_Native_SQL_Scalar_Expression( $function, null, null, $arguments );
	}

	/**
	 * Parse one ON DUPLICATE KEY UPDATE value: a scalar expression that may read
	 * VALUES(column), or IF(CAST(column AS UNSIGNED) <= integer, value, value).
	 */
	public function upsert_value( string $table ): int|string|null|WP_Markdown_Native_Query_Scalar_Expression {
		$this->has_inserted_row = true;
		$expression             = null;
		if ( $this->matches_function( 'IF' ) && 0 === strcasecmp( 'CAST', (string) ( $this->tokens[ $this->current + 2 ] ?? null )?->value() ) ) {
			$this->current += 2;
			$offset         = $this->current()->sql_offset();
			$condition      = $this->cast_predicate( 'UNSIGNED' );
			if ( '<=' !== $condition->operator() || ! is_int( $condition->values()[0]->value() ) ) {
				throw new WP_Markdown_Native_SQL_Parse_Error( 'unsupported_mutation_expression', (int) $offset, 'mdi-native supports only an unsigned upper bound as a duplicate-key condition.' );
			}
			$this->expect_type( WP_Markdown_Native_SQL_Token::COMMA );
			$then = $this->upsert_operand();
			$this->expect_type( WP_Markdown_Native_SQL_Token::COMMA );
			$else = $this->upsert_operand();
			$this->expect_type( WP_Markdown_Native_SQL_Token::RIGHT_PAREN );
			$branches   = array(
				array(
					'predicates' => array( $condition ),
					'value'      => $then,
				),
			);
			$expression = new WP_Markdown_Native_SQL_Scalar_Expression( 'IF', null, null, array(), $branches, else: $else );
		}
		return $this->written_value( $table, false, $expression );
	}

	/**
	 * Parse one value a write stores. An expression over constants resolves here,
	 * so every writer receives a literal; one that reads the target row is lowered
	 * for the writer to evaluate, unless the statement has no such row.
	 *
	 * @return ($constant_only is true ? int|string|null : int|string|null|WP_Markdown_Native_Query_Scalar_Expression)
	 */
	public function written_value( string $table, bool $constant_only = false, ?WP_Markdown_Native_SQL_Scalar_Expression $expression = null ): int|string|null|WP_Markdown_Native_Query_Scalar_Expression {
		$this->reads_one_row = true;
		$offset       = $this->current()->sql_offset();
		$expression ??= $this->scalar_value();
		if ( ! $constant_only ) {
			$this->require_target_columns( $expression->columns(), array( null, self::INSERTED_SOURCE, $table ) );
		}
		$lowered = ( new WP_Markdown_Native_Query_Parser() )->lower_scalar_expression( $expression, null, $table );
		if ( WP_Markdown_Native_Scalar_Evaluator::is_constant( $lowered ) ) {
			try {
				return WP_Markdown_Native_Scalar_Evaluator::constant( $lowered );
			} catch ( DomainException $error ) {
				throw new WP_Markdown_Native_SQL_Parse_Error( 'unsupported_mutation_expression', $offset, $error->getMessage() ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Parser diagnostics are structured data, not HTML output.
			}
		}
		if ( $constant_only ) {
			throw new WP_Markdown_Native_SQL_Parse_Error( 'unsupported_mutation_expression', $offset, 'mdi-native inserts literals and constant NULLIF or CASE expressions only.' ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Parser diagnostics are structured data, not HTML output.
		}
		return $lowered;
	}

	/**
	 * Parse one WHERE comparison whose left side is a scalar expression, with the
	 * grammar SELECT uses, or report that the next term is anything else.
	 */
	public function row_predicate( string $table ): WP_Markdown_Native_Query_Predicate|WP_Markdown_Native_Query_Scalar_Predicate|null {
		if ( WP_Markdown_Native_SQL_Token::LEFT_PAREN === $this->current()->type() || ! $this->matches_scalar_expression() ) {
			return null;
		}
		$this->reads_one_row = true;
		$predicate           = $this->predicate();
		if ( $predicate instanceof WP_Markdown_Native_SQL_Subquery_Predicate ) {
			$this->unsupported( $this->current() );
		}
		$this->require_target_columns( $predicate->columns(), array( null, $table ) );
		return ( new WP_Markdown_Native_Query_Parser() )->lower_row_predicate( $predicate, $table );
	}

	/**
	 * @param array<int,WP_Markdown_Native_SQL_Identifier> $columns
	 * @param array<int,string|null>                       $qualifiers
	 */
	private function require_target_columns( array $columns, array $qualifiers ): void {
		foreach ( $columns as $column ) {
			if ( ! in_array( $column->qualifier(), $qualifiers, true ) ) {
				throw new WP_Markdown_Native_SQL_Parse_Error( 'unsupported_mutation_column', $column->sql_offset(), 'A written expression must reference its target table.' ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Parser diagnostics are structured data, not HTML output.
			}
		}
	}

	/** Parse VALUES(column) or an existing-row column. */
	private function upsert_operand(): WP_Markdown_Native_SQL_Scalar_Expression {
		if ( ! $this->matches_function( 'VALUES' ) ) {
			return new WP_Markdown_Native_SQL_Scalar_Expression( 'column', $this->identifier() );
		}
		$this->current += 2;
		$column         = $this->unqualified_identifier();
		$this->expect_type( WP_Markdown_Native_SQL_Token::RIGHT_PAREN );
		return new WP_Markdown_Native_SQL_Scalar_Expression( 'column', new WP_Markdown_Native_SQL_Identifier( $column->name(), $column->sql_offset(), self::INSERTED_SOURCE ) );
	}

	public function scalar_value(): WP_Markdown_Native_SQL_Scalar_Expression {
		$value = $this->scalar_term();
		while ( in_array( $this->current()->type(), array( WP_Markdown_Native_SQL_Token::PLUS, WP_Markdown_Native_SQL_Token::MINUS ), true ) ) {
			$operator = $this->current()->type(); ++$this->current;
			if ( $this->match_keyword( 'INTERVAL' ) ) {
				$interval = $this->scalar_value();
				$unit = strtoupper( $this->unqualified_identifier()->name() );
				$value = new WP_Markdown_Native_SQL_Scalar_Expression(
					WP_Markdown_Native_SQL_Token::PLUS === $operator ? 'DATE_ADD' : 'DATE_SUB',
					null,
					null,
					array( $value, $interval, new WP_Markdown_Native_SQL_Scalar_Expression( 'literal', null, $unit ) )
				);
				continue;
			}
			$value = new WP_Markdown_Native_SQL_Scalar_Expression( WP_Markdown_Native_SQL_Token::PLUS === $operator ? 'ADD' : 'SUBTRACT', null, null, array( $value, $this->scalar_term() ) );
		}
		return $value;
	}

	private function scalar_term(): WP_Markdown_Native_SQL_Scalar_Expression {
		$value = $this->scalar_primary();
		while ( in_array( $this->current()->type(), array( WP_Markdown_Native_SQL_Token::STAR, WP_Markdown_Native_SQL_Token::SLASH ), true ) ) {
			$operator = $this->current()->type(); ++$this->current;
			$value = new WP_Markdown_Native_SQL_Scalar_Expression( WP_Markdown_Native_SQL_Token::STAR === $operator ? 'MULTIPLY' : 'DIVIDE', null, null, array( $value, $this->scalar_primary() ) );
		}
		return $value;
	}

	/** Written values and write restrictions read only the row being written. */
	private function matches_subquery(): bool {
		return ! $this->reads_one_row && WP_Markdown_Native_SQL_Token::LEFT_PAREN === $this->current()->type()
			&& 0 === strcasecmp( 'SELECT', (string) ( $this->tokens[ $this->current + 1 ] ?? null )?->value() );
	}

	/** Parse `[NOT] IN (SELECT ...)` after a value, or report that something else follows it. */
	private function subquery_membership( WP_Markdown_Native_SQL_Scalar_Expression $value ): ?WP_Markdown_Native_SQL_Scalar_Expression {
		$start = $this->current;
		$not   = $this->match_keyword( 'NOT' );
		if ( ! $this->match_keyword( 'IN' ) || ! $this->matches_subquery() ) {
			$this->current = $start;
			return null;
		}
		$this->expect_type( WP_Markdown_Native_SQL_Token::LEFT_PAREN );
		return new WP_Markdown_Native_SQL_Scalar_Expression( $not ? 'NOT_IN_SUBQUERY' : 'IN_SUBQUERY', arguments: array( $value ), subquery: $this->select_predicate_query() );
	}

	/** Whether a computed value, rather than a bare column or literal, comes next. */
	private function matches_computed_value(): bool {
		if ( $this->matches_scalar_expression() ) {
			return true;
		}
		if ( ! $this->matches_identifier() ) {
			return false;
		}
		$next = $this->current + ( WP_Markdown_Native_SQL_Token::DOT === ( $this->tokens[ $this->current + 1 ] ?? null )?->type() ? 3 : 1 );
		return in_array( ( $this->tokens[ $next ] ?? null )?->type(), array( WP_Markdown_Native_SQL_Token::PLUS, WP_Markdown_Native_SQL_Token::MINUS, WP_Markdown_Native_SQL_Token::STAR, WP_Markdown_Native_SQL_Token::SLASH ), true );
	}

	private function scalar_primary(): WP_Markdown_Native_SQL_Scalar_Expression {
		if ( $this->matches_subquery() ) {
			$this->expect_type( WP_Markdown_Native_SQL_Token::LEFT_PAREN );
			return new WP_Markdown_Native_SQL_Scalar_Expression( 'VALUE_SUBQUERY', subquery: $this->select_predicate_query() );
		}
		if ( $this->match_type( WP_Markdown_Native_SQL_Token::LEFT_PAREN ) ) { $value = $this->scalar_value(); $this->expect_type( WP_Markdown_Native_SQL_Token::RIGHT_PAREN ); return $value; }
		if ( $this->match_type( WP_Markdown_Native_SQL_Token::MINUS ) ) {
			if ( in_array( $this->current()->type(), array( WP_Markdown_Native_SQL_Token::INTEGER, WP_Markdown_Native_SQL_Token::DECIMAL ), true ) ) {
				$value = $this->literal()->value();
				return new WP_Markdown_Native_SQL_Scalar_Expression( 'literal', null, is_int( $value ) ? -$value : '-' . $value );
			}
			return new WP_Markdown_Native_SQL_Scalar_Expression( 'SUBTRACT', null, null, array( new WP_Markdown_Native_SQL_Scalar_Expression( 'literal', null, 0 ), $this->scalar_primary() ) );
		}
		if ( $this->match_keyword( 'NULL' ) ) {
			return new WP_Markdown_Native_SQL_Scalar_Expression( 'literal', null, null );
		}
		if ( in_array( $this->current()->type(), array( WP_Markdown_Native_SQL_Token::STRING, WP_Markdown_Native_SQL_Token::INTEGER, WP_Markdown_Native_SQL_Token::DECIMAL ), true ) ) {
			$literal = $this->literal();
			return new WP_Markdown_Native_SQL_Scalar_Expression( 'literal', null, $literal->value() );
		}
		if ( $this->matches_scalar_expression() ) {
			return $this->scalar_expression();
		}
		return new WP_Markdown_Native_SQL_Scalar_Expression( 'column', $this->identifier() );
	}

	/** Try a predicate before falling back to the existing parenthesized scalar grammar. */
	private function predicate_order( bool $parenthesized ): ?array {
		$start = $this->current;
		try {
			$groups = $parenthesized ? $this->boolean_disjunction( true ) : $this->boolean_predicate_term( true );
			$term   = $groups[0][0] ?? null;
			if ( $parenthesized && 1 === count( $groups ) && 1 === count( $groups[0] ) && $term instanceof WP_Markdown_Native_SQL_Scalar_Predicate && 'truth' === $term->operator() ) {
				$this->current = $start;
				return null;
			}
			return array(
				'branches' => array( array( 'condition' => new WP_Markdown_Native_SQL_Boolean_Predicate( $groups ), 'value' => 1 ) ),
				'else' => 0,
				'predicate' => true,
			);
		} catch ( WP_Markdown_Native_SQL_Parse_Error $error ) {
			if ( ! $parenthesized ) {
				throw $error;
			}
			$this->current = $start;
			return null;
		}
	}

	/** Keep the specialized CASE ordering (including subqueries), then try scalar CASE. */
	private function case_order(): ?array {
		$start = $this->current;
		if ( ! $this->match_keyword( 'CASE' ) ) {
			return null;
		}
		try {
			return $this->searched_case( true );
		} catch ( WP_Markdown_Native_SQL_Parse_Error ) {
			$this->current = $start;
			return null;
		}
	}

	/** ORDER BY ranks rows by integers over full boolean conditions; a scalar CASE yields any expression. */
	private function searched_case( bool $order = false ): array {
		$branches = array();
		while ( $this->match_keyword( 'WHEN' ) ) {
			if ( $order ) {
				$condition = array( 'condition' => new WP_Markdown_Native_SQL_Boolean_Predicate( $this->boolean_disjunction( true ) ) );
			} else {
				$predicates = $this->disjunction( false, true );
				foreach ( $predicates as $predicate ) {
					if ( $predicate instanceof WP_Markdown_Native_SQL_Subquery_Predicate ) {
						$this->unsupported( $this->current() );
					}
				}
				$condition = array( 'predicates' => $predicates );
			}
			$this->expect_keyword( 'THEN' );
			$branches[] = $condition + array( 'value' => $order ? $this->integer( 'overflow_scalar', 'mdi-native cannot decode an overflowing integer literal.' ) : $this->scalar_value() );
		}
		if ( array() === $branches ) {
			$this->unsupported( $this->current() );
		}
		if ( $order ) {
			$this->expect_keyword( 'ELSE' );
			$else = $this->integer( 'overflow_scalar', 'mdi-native cannot decode an overflowing integer literal.' );
		} else {
			$else = $this->match_keyword( 'ELSE' ) ? $this->scalar_value() : new WP_Markdown_Native_SQL_Scalar_Expression( 'literal', null, null );
		}
		$this->expect_keyword( 'END' );
		return array( 'branches' => $branches, 'else' => $else );
	}

	private function match_join_kind(): ?string {
		if ( $this->match_keyword( 'STRAIGHT_JOIN' ) ) {
			return 'inner';
		}
		if ( $this->match_keyword( 'JOIN' ) ) {
			return 'inner';
		}
		if ( $this->match_keyword( 'INNER' ) ) {
			$this->expect_keyword( 'JOIN' );
			return 'inner';
		}
		if ( ! $this->match_keyword( 'LEFT' ) ) {
			return null;
		}
		$this->match_keyword( 'OUTER' );
		$this->expect_keyword( 'JOIN' );
		return 'left';
	}

	private function is_on(): bool {
		return WP_Markdown_Native_SQL_Token::KEYWORD === $this->current()->type()
			&& 0 === strcasecmp( 'ON', (string) $this->current()->value() );
	}

	/**
	 * Parse a WHERE expression.
	 *
	 * AND binds tighter than OR, matching SQL. A disjunction is accepted only
	 * when every alternative is a supported equality predicate. Same-column
	 * alternatives collapse to membership; cross-column alternatives retain
	 * an explicit bounded disjunction. Inequality OR stays fail-closed.
	 *
	 * @return array<int,WP_Markdown_Native_SQL_Predicate|WP_Markdown_Native_SQL_Scalar_Predicate|WP_Markdown_Native_SQL_Subquery_Predicate>
	 */
	private function disjunction( bool $arbitrary = false, bool $scalar_constants = false ): array {
		$groups = array( $this->conjunction( $arbitrary, $scalar_constants ) );
		$offset = $this->current()->sql_offset();
		while ( $this->match_keyword( 'OR' ) ) {
			$groups[] = $this->conjunction( $arbitrary, $scalar_constants );
		}
		if ( $arbitrary && 1 < count( $groups ) ) {
			$alternatives = array();
			foreach ( $groups as $group ) {
				$terms = array_values( array_filter( $group, static fn( object $term ): bool => $term instanceof WP_Markdown_Native_SQL_Predicate ) );
				if ( array() === $terms || count( $terms ) !== count( $group ) ) {
					$this->unsupported( $this->current() );
				}
				$alternatives[] = 1 === count( $terms ) ? $terms[0] : new WP_Markdown_Native_SQL_Predicate( $terms[0]->column(), 'AND', array(), $terms );
			}
			return array( new WP_Markdown_Native_SQL_Predicate( $alternatives[0]->column(), 'OR', array(), $alternatives ) );
		}
		return $this->coalesce_disjunction( $groups, $offset );
	}

	/** @return array<int,array<int,WP_Markdown_Native_SQL_Predicate|WP_Markdown_Native_SQL_Scalar_Predicate|WP_Markdown_Native_SQL_Subquery_Predicate>> */
	private function boolean_disjunction( bool $order = false ): array {
		$groups = $this->boolean_conjunction( $order );
		while ( $this->match_keyword( 'OR' ) ) { $groups = array_merge( $groups, $this->boolean_conjunction( $order ) ); }
		// An alternative without conditions always holds, so the others restrict nothing.
		return in_array( array(), $groups, true ) ? array( array() ) : $groups;
	}

	/** @return array<int,array<int,WP_Markdown_Native_SQL_Predicate|WP_Markdown_Native_SQL_Scalar_Predicate|WP_Markdown_Native_SQL_Subquery_Predicate>> */
	private function boolean_conjunction( bool $order ): array {
		$groups = $this->boolean_predicate_term( $order );
		while ( $this->match_keyword( 'AND' ) ) {
			$right = $this->boolean_predicate_term( $order );
			$combined = array();
			foreach ( $groups as $left_group ) { foreach ( $right as $right_group ) { $combined[] = array_merge( $left_group, $right_group ); } }
			$groups = $combined;
		}
		return $groups;
	}

	/** @return array<int,array<int,WP_Markdown_Native_SQL_Predicate|WP_Markdown_Native_SQL_Scalar_Predicate|WP_Markdown_Native_SQL_Subquery_Predicate>> */
	private function boolean_predicate_term( bool $order ): array {
		if ( $this->match_type( WP_Markdown_Native_SQL_Token::LEFT_PAREN ) ) {
			$groups = $this->boolean_disjunction( $order );
			$this->expect_type( WP_Markdown_Native_SQL_Token::RIGHT_PAREN );
			return $groups;
		}
		$not = $this->match_keyword( 'NOT' );
		if ( $not && $this->match_type( WP_Markdown_Native_SQL_Token::LEFT_PAREN ) ) {
			$groups = $this->boolean_disjunction( $order );
			$this->expect_type( WP_Markdown_Native_SQL_Token::RIGHT_PAREN );
			return $this->negated( $groups );
		}
		if ( $not || $this->match_keyword( 'EXISTS' ) ) {
			if ( $not ) {
				$this->expect_keyword( 'EXISTS' );
			}
			$this->expect_type( WP_Markdown_Native_SQL_Token::LEFT_PAREN );
			$query = $this->select_predicate_query();
			return array( array( new WP_Markdown_Native_SQL_Subquery_Predicate( $not ? 'NOT EXISTS' : 'EXISTS', null, $query ) ) );
		}
		if ( ! $order && WP_Markdown_Native_SQL_Token::INTEGER === $this->current()->type() && WP_Markdown_Native_SQL_Token::EQUALS === ( $this->tokens[ $this->current + 1 ] ?? null )?->type() ) {
			$left = $this->integer( 'overflow_scalar', 'mdi-native cannot decode an overflowing integer literal.' );
			$this->expect_type( WP_Markdown_Native_SQL_Token::EQUALS );
			$right = $this->integer( 'overflow_scalar', 'mdi-native cannot decode an overflowing integer literal.' );
			// No alternatives never holds; one without conditions always does.
			return $left === $right ? array( array() ) : array();
		}
		return array( array( $this->predicate( $order ) ) );
	}

	/** NOT over an OR of ANDs is an AND of ORs of the opposite conditions, UNKNOWN included. */
	private function negated( array $groups ): array {
		$negated = array( array() );
		foreach ( $groups as $group ) {
			$combined = array();
			foreach ( $negated as $left ) {
				foreach ( $group as $term ) { $combined[] = array_merge( $left, array( $this->opposite( $term ) ) ); }
			}
			$negated = $combined;
		}
		return $negated;
	}

	private function opposite( WP_Markdown_Native_SQL_Predicate|WP_Markdown_Native_SQL_Scalar_Predicate|WP_Markdown_Native_SQL_Subquery_Predicate $term ): WP_Markdown_Native_SQL_Predicate|WP_Markdown_Native_SQL_Scalar_Predicate|WP_Markdown_Native_SQL_Subquery_Predicate {
		$pairs    = array( '=' => '<>', '<' => '>=', '>' => '<=', 'IN' => 'NOT IN', 'LIKE' => 'NOT LIKE', 'IS NULL' => 'IS NOT NULL', 'EXISTS' => 'NOT EXISTS' );
		$operator = ( $pairs + array_flip( $pairs ) )[ $term->operator() ] ?? null;
		if ( null === $operator ) {
			$this->unsupported( $this->current() );
		}
		return match ( true ) {
			$term instanceof WP_Markdown_Native_SQL_Subquery_Predicate => new WP_Markdown_Native_SQL_Subquery_Predicate( $operator, $term->column(), $term->query() ),
			$term instanceof WP_Markdown_Native_SQL_Scalar_Predicate => new WP_Markdown_Native_SQL_Scalar_Predicate( $term->left(), $operator, $term->right() ),
			default => new WP_Markdown_Native_SQL_Predicate( $term->column(), $operator, $term->values(), $term->any(), $term->cast(), $term->comparison() ),
		};
	}

	/**
	 * Parse ON into column predicates, which can seek, and the remaining boolean
	 * condition when it compares computed values.
	 *
	 * @return array{0:array<int,object>,1:?WP_Markdown_Native_SQL_Boolean_Predicate}
	 */
	private function join_condition(): array {
		$start  = $this->current;
		$groups = $this->boolean_disjunction();
		$terms  = array_merge( array(), ...$groups );
		if ( array() === array_filter( $terms, static fn( object $term ): bool => ! $term instanceof WP_Markdown_Native_SQL_Predicate ) ) {
			$this->current = $start;
			return array( $this->disjunction( true ), null );
		}
		if ( array() !== array_filter( $terms, static fn( object $term ): bool => $term instanceof WP_Markdown_Native_SQL_Subquery_Predicate ) ) {
			$this->unsupported( $this->current() );
		}
		$shared = array_filter( $groups[0], static fn( object $term ): bool => $term instanceof WP_Markdown_Native_SQL_Predicate && array() === array_filter( $groups, static fn( array $group ): bool => ! in_array( $term, $group, true ) ) );
		$rest   = array_map( static fn( array $group ): array => array_values( array_filter( $group, static fn( object $term ): bool => ! in_array( $term, $shared, true ) ) ), $groups );
		return array( array_values( $shared ), new WP_Markdown_Native_SQL_Boolean_Predicate( $rest ) );
	}

	/** Factor conjuncts shared by every OR branch before preserving the residual OR. */
	private function coalesce_boolean_groups( array $groups, int $sql_offset ): array {
		if ( 1 >= count( $groups ) ) {
			return $this->coalesce_disjunction( $groups, $sql_offset );
		}
		$common = array();
		foreach ( $groups[0] as $candidate ) {
			$key = serialize( $candidate );
			if ( array_reduce( $groups, static fn( bool $present, array $group ): bool => $present && in_array( $key, array_map( 'serialize', $group ), true ), true ) ) {
				$common[ $key ] = $candidate;
			}
		}
		if ( array() === $common ) {
			return $this->coalesce_disjunction( $groups, $sql_offset );
		}
		$remainders = array_map( static fn( array $group ): array => array_values( array_filter( $group, static fn( object $predicate ): bool => ! isset( $common[ serialize( $predicate ) ] ) ) ), $groups );
		return array_merge( array_values( $common ), $this->coalesce_disjunction( $remainders, $sql_offset ) );
	}

	/** Keep large nested WordPress boolean trees intact instead of lossy OR coalescing. */
	private function requires_boolean_plan( array $groups ): bool {
		$has_non_coalescible = false;
		$has_like = false;
		$only_single_likes = true;
		foreach ( $groups as $group ) {
			$only_single_likes = $only_single_likes && 1 === count( $group );
			foreach ( $group as $predicate ) {
				if ( $predicate instanceof WP_Markdown_Native_SQL_Scalar_Predicate
					|| $predicate instanceof WP_Markdown_Native_SQL_Subquery_Predicate
				) {
					return true;
				}
				$has_like = $has_like || 'LIKE' === $predicate->operator();
				$only_single_likes = $only_single_likes && 'LIKE' === $predicate->operator();
				$has_non_coalescible = $has_non_coalescible
					|| null !== $predicate->cast()
					|| ! in_array( $predicate->operator(), array( '=', 'IN', 'IS NULL', 'LOWER =', 'LIKE' ), true );
			}
		}
		if ( 1 < count( $groups ) && $has_like && ! $only_single_likes ) {
			return true;
		}
		if ( 1 < count( $groups ) && $has_non_coalescible ) {
			return true;
		}
		if ( 2 >= count( $groups ) ) {
			return false;
		}
		$common = array_intersect( ...array_map( static fn( array $group ): array => array_map( 'serialize', $group ), $groups ) );
		foreach ( $groups as $group ) {
			if ( 1 < count( array_filter( $group, static fn( object $predicate ): bool => ! in_array( serialize( $predicate ), $common, true ) ) ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Collapse same-column equality OR into one membership predicate.
	 *
	 * @param array<int,array<int,WP_Markdown_Native_SQL_Predicate|WP_Markdown_Native_SQL_Scalar_Predicate|WP_Markdown_Native_SQL_Subquery_Predicate>> $groups
	 * @return array<int,WP_Markdown_Native_SQL_Predicate|WP_Markdown_Native_SQL_Scalar_Predicate|WP_Markdown_Native_SQL_Subquery_Predicate>
	 */
	private function coalesce_disjunction( array $groups, int $sql_offset ): array {
		if ( 1 === count( $groups ) ) {
			return $groups[0];
		}
		$coalescible = array();
		foreach ( $groups as $index => $group ) {
			$coalescible[ $index ] = array();
			foreach ( $group as $predicate ) {
				if ( $predicate instanceof WP_Markdown_Native_SQL_Subquery_Predicate ) {
					throw new WP_Markdown_Native_SQL_Parse_Error( 'unsupported_subquery_shape', $sql_offset, 'mdi-native supports subqueries only as conjunctive predicates.' );
				}
				if ( $predicate instanceof WP_Markdown_Native_SQL_Scalar_Predicate ) {
					throw new WP_Markdown_Native_SQL_Parse_Error( 'unsupported_or', $sql_offset, 'mdi-native scalar predicates are supported only as conjunctive filters.' );
				}
				$coalescible[ $index ][] = $predicate;
			}
		}
		$groups = $coalescible;

		$likes = array();
		foreach ( $groups as $group ) {
			if ( 1 === count( $group ) && 'LIKE' === $group[0]->operator() ) {
				$likes[] = $group[0];
			}
		}
		if ( count( $likes ) === count( $groups ) ) {
			return array( new WP_Markdown_Native_SQL_Predicate( $likes[0]->column(), 'OR', array(), $likes ) );
		}
		$column      = null;
		$qualifier   = null;
		$values      = array();
		$identifier  = null;
		$same_column = true;
		// An alternative may be a conjunction, which is how WordPress asks for
		// a public post or one this author owns privately.
		$conjunctions = false;
		foreach ( $groups as $group ) {
			if ( 1 !== count( $group ) ) {
				$conjunctions = true;
				$same_column  = false;
			}
			foreach ( $group as $conjunct ) {
				if ( null !== $conjunct->cast() ) {
					throw new WP_Markdown_Native_SQL_Parse_Error(
						'unsupported_or',
						$sql_offset,
						'mdi-native supports OR only over uncast equality or LIKE alternatives.'
					);
				}
				if ( ! in_array( $conjunct->operator(), array( '=', 'IN', 'IS NULL', 'LOWER =', 'LIKE' ), true ) ) {
					throw new WP_Markdown_Native_SQL_Parse_Error(
						'unsupported_or',
						$sql_offset,
						'mdi-native supports OR only as equality or LIKE alternatives.'
					);
				}
				if ( null === $identifier ) {
					$identifier = $conjunct->column();
				}
			}
			if ( 1 !== count( $group ) ) {
				continue;
			}
			$predicate = $group[0];
			if ( ! in_array( $predicate->operator(), array( '=', 'IN', 'IS NULL', 'LOWER =', 'LIKE' ), true ) ) {
				throw new WP_Markdown_Native_SQL_Parse_Error(
					'unsupported_or',
					$sql_offset,
					'mdi-native supports OR only as equality or LIKE alternatives.'
				);
			}
			$name = $predicate->column()->name();
			$qual = $predicate->column()->qualifier();
			if ( null === $column ) {
				$column     = $name;
				$qualifier  = $qual;
				$identifier = $predicate->column();
			} elseif ( $column !== $name || $qualifier !== $qual ) {
				$same_column = false;
			}
			$values = array_merge( $values, $predicate->values() );
		}
		$alternatives = array_map(
			static fn( array $group ): WP_Markdown_Native_SQL_Predicate => 1 === count( $group )
				? $group[0]
				: new WP_Markdown_Native_SQL_Predicate( $group[0]->column(), 'AND', array(), $group ),
			$groups
		);
		if ( $conjunctions || ! $same_column ) {
			return array( new WP_Markdown_Native_SQL_Predicate( $identifier, 'OR', array(), $alternatives ) );
		}
		foreach ( $alternatives as $alternative ) {
			if ( in_array( $alternative->operator(), array( 'IS NULL', 'LIKE' ), true ) ) {
				return array( new WP_Markdown_Native_SQL_Predicate( $identifier, 'OR', array(), $alternatives ) );
			}
		}
		return array( new WP_Markdown_Native_SQL_Predicate( $identifier, 'IN', $values ) );
	}

	/** @return array<int,WP_Markdown_Native_SQL_Predicate|WP_Markdown_Native_SQL_Scalar_Predicate|WP_Markdown_Native_SQL_Subquery_Predicate> */
	private function conjunction( bool $arbitrary = false, bool $scalar_constants = false ): array {
		$predicates = $this->predicate_term( $arbitrary, $scalar_constants );
		while ( $this->match_keyword( 'AND' ) ) {
			$predicates = array_merge( $predicates, $this->predicate_term( $arbitrary, $scalar_constants ) );
		}
		return $predicates;
	}

	/**
	 * A constant comparison restricts the whole statement in WHERE, but only its
	 * own branch in CASE, where it stays a scalar predicate.
	 *
	 * @return array<int,WP_Markdown_Native_SQL_Predicate|WP_Markdown_Native_SQL_Scalar_Predicate|WP_Markdown_Native_SQL_Subquery_Predicate>
	 */
	private function predicate_term( bool $arbitrary = false, bool $scalar_constants = false ): array {
		// A numeric parenthesized expression is a scalar left-hand side rather
		// than a boolean group, for example HAVING (6371 * ACOS(...)) < 10.
		if ( WP_Markdown_Native_SQL_Token::LEFT_PAREN === $this->current()->type()
			&& in_array( ( $this->tokens[ $this->current + 1 ] ?? null )?->type(), array( WP_Markdown_Native_SQL_Token::INTEGER, WP_Markdown_Native_SQL_Token::DECIMAL ), true ) ) {
			return array( $this->predicate() );
		}
		if ( $this->match_type( WP_Markdown_Native_SQL_Token::LEFT_PAREN ) ) {
			$predicates = $this->disjunction( $arbitrary, $scalar_constants );
			$this->expect_type( WP_Markdown_Native_SQL_Token::RIGHT_PAREN );
			return $predicates;
		}
		if ( $this->match_keyword( 'EXISTS' ) || $this->match_keyword( 'NOT' ) ) {
			// Only WHERE and ORDER BY can bind a subquery predicate.
			$this->unsupported( $this->current() );
		}
		if ( ! $scalar_constants && WP_Markdown_Native_SQL_Token::INTEGER === $this->current()->type() ) {
			$left = $this->integer( 'overflow_scalar', 'mdi-native cannot decode an overflowing integer literal.' );
			$this->expect_type( WP_Markdown_Native_SQL_Token::EQUALS );
			$right = $this->integer( 'overflow_scalar', 'mdi-native cannot decode an overflowing integer literal.' );
			if ( $left !== $right ) {
				$this->contradiction = true;
			}
			return array();
		}
		return array( $this->predicate( $scalar_constants ) );
	}

	/**
	 * Parse one aliased aggregate in a projection.
	 *
	 * @return array{function:string,column:?WP_Markdown_Native_SQL_Identifier,alias:string}|null
	 */
	private function match_aggregate(): ?array {
		foreach ( array( 'COUNT', 'SUM', 'AVG', 'MIN', 'MAX', 'GROUP_CONCAT' ) as $function ) {
			if ( ! $this->matches_function( $function ) ) {
				continue;
			}
			$this->identifier();
			$this->expect_type( WP_Markdown_Native_SQL_Token::LEFT_PAREN );
			$argument = $this->current();
			$distinct = $this->match_keyword( 'DISTINCT' );
			if ( $this->matches_scalar_expression() ) {
				if ( $distinct || ! in_array( $function, array( 'SUM', 'AVG' ), true ) ) {
					$this->unsupported( $argument );
				}
				$expression = $this->scalar_value();
				$this->expect_type( WP_Markdown_Native_SQL_Token::RIGHT_PAREN );
				return array( 'function' => $function, 'column' => null, 'expression' => $expression, 'alias' => $this->scalar_alias(), 'distinct' => false );
			}
			$column = $this->match_type( WP_Markdown_Native_SQL_Token::STAR ) ? null : $this->identifier();
			if ( $distinct && ( 'COUNT' !== $function || null === $column ) ) {
				$this->unsupported( $argument );
			}
			$this->expect_type( WP_Markdown_Native_SQL_Token::RIGHT_PAREN );
			if ( 'COUNT' !== $function && null === $column ) {
				// Only COUNT reports over rows rather than over a column.
				$this->unsupported( $argument );
			}
			$alias = $function . '(' . ( null === $column ? '*' : $column->name() ) . ')';
			if ( $this->match_keyword( 'AS' ) ) {
				$alias = $this->unqualified_identifier()->name();
			}
			return array(
				'function' => $function,
				'column'   => $column,
				'alias'    => $alias,
				'distinct' => $distinct,
			);
		}
		return null;
	}

	private function matches_function( string $function ): bool {
		$token = $this->current();
		return in_array( $token->type(), array( WP_Markdown_Native_SQL_Token::WORD, WP_Markdown_Native_SQL_Token::KEYWORD ), true )
			&& 0 === strcasecmp( $function, (string) $token->value() )
			&& WP_Markdown_Native_SQL_Token::LEFT_PAREN === ( $this->tokens[ $this->current + 1 ] ?? null )?->type();
	}

	/** @param bool $value_context Whether the truth value is consumed by CASE or ORDER BY, not by WHERE. */
	private function predicate( bool $value_context = false ): WP_Markdown_Native_SQL_Predicate|WP_Markdown_Native_SQL_Subquery_Predicate|WP_Markdown_Native_SQL_Scalar_Predicate {
		// Keep the established indexed forms on their schema pushdown path.
		if ( $this->matches_function( 'LOWER' ) ) {
			return $this->lower_equality_predicate();
		}
		if ( $this->matches_indexed_cast( 'SIGNED' ) ) {
			return $this->cast_predicate( 'SIGNED' );
		}
		if ( $this->matches_computed_value()
			|| ( $value_context && in_array( $this->current()->type(), array( WP_Markdown_Native_SQL_Token::STRING, WP_Markdown_Native_SQL_Token::MINUS ), true ) )
			|| ( in_array( $this->current()->type(), array( WP_Markdown_Native_SQL_Token::INTEGER, WP_Markdown_Native_SQL_Token::DECIMAL ), true ) && ( $value_context || WP_Markdown_Native_SQL_Token::EQUALS !== ( $this->tokens[ $this->current + 1 ] ?? null )?->type() ) ) ) {
			$left = $this->scalar_value();
			foreach ( array( WP_Markdown_Native_SQL_Token::EQUALS => '=', WP_Markdown_Native_SQL_Token::NOT_EQUALS => '<>', WP_Markdown_Native_SQL_Token::LESS_EQUALS => '<=', WP_Markdown_Native_SQL_Token::GREATER_EQUALS => '>=', WP_Markdown_Native_SQL_Token::LESS_THAN => '<', WP_Markdown_Native_SQL_Token::GREATER_THAN => '>' ) as $type => $operator ) {
				if ( $this->match_type( $type ) ) { return new WP_Markdown_Native_SQL_Scalar_Predicate( $left, $operator, $this->scalar_value() ); }
			}
			if ( $this->match_keyword( 'IS' ) ) {
				$operator = $this->match_keyword( 'NOT' ) ? 'IS NOT NULL' : 'IS NULL';
				$this->expect_keyword( 'NULL' );
				return new WP_Markdown_Native_SQL_Scalar_Predicate( $left, $operator, new WP_Markdown_Native_SQL_Scalar_Expression( 'literal', null, null ) );
			}
			$left = $this->subquery_membership( $left ) ?? $left;
			return new WP_Markdown_Native_SQL_Scalar_Predicate( $left, 'truth', new WP_Markdown_Native_SQL_Scalar_Expression( 'literal', null, null ) );
		}
		$column = $this->identifier();
		if ( $this->match_keyword( 'IS' ) ) {
			$operator = $this->match_keyword( 'NOT' ) ? 'IS NOT NULL' : 'IS NULL';
			$this->expect_keyword( 'NULL' );
			return new WP_Markdown_Native_SQL_Predicate( $column, $operator, array() );
		}
		if ( $this->match_type( WP_Markdown_Native_SQL_Token::EQUALS ) ) {
			return $this->comparison_predicate( $column, '=' );
		}
		if ( $this->match_type( WP_Markdown_Native_SQL_Token::NOT_EQUALS ) ) {
			return $this->comparison_predicate( $column, '<>' );
		}
		foreach ( array(
			WP_Markdown_Native_SQL_Token::LESS_EQUALS => '<=',
			WP_Markdown_Native_SQL_Token::GREATER_EQUALS => '>=',
			WP_Markdown_Native_SQL_Token::LESS_THAN => '<',
			WP_Markdown_Native_SQL_Token::GREATER_THAN => '>',
		) as $type => $operator ) {
			if ( $this->match_type( $type ) ) {
				return $this->comparison_predicate( $column, $operator );
			}
		}
		if ( $this->match_keyword( 'BETWEEN' ) ) {
			// MySQL BETWEEN is inclusive on both ends, which is the pair of
			// range comparisons this engine already answers.
			$lower = $this->literal();
			$this->expect_keyword( 'AND' );
			return new WP_Markdown_Native_SQL_Predicate( $column, 'BETWEEN', array( $lower, $this->literal() ) );
		}
		if ( $this->match_keyword( 'LIKE' ) ) {
			return $this->like_predicate( $column, 'LIKE' );
		}
		if ( $this->match_keyword( 'REGEXP' ) ) {
			return $this->regexp_predicate( $column );
		}
		if ( $this->match_keyword( 'NOT' ) ) {
			if ( $this->match_keyword( 'LIKE' ) ) {
				return $this->like_predicate( $column, 'NOT LIKE' );
			}
			$this->expect_keyword( 'IN' );
			return $this->in_predicate( $column, 'NOT IN', $value_context );
		}
		$this->expect_keyword( 'IN' );
		return $this->in_predicate( $column, 'IN', $value_context );
	}

	private function comparison_predicate( WP_Markdown_Native_SQL_Identifier $column, string $operator ): WP_Markdown_Native_SQL_Predicate|WP_Markdown_Native_SQL_Scalar_Predicate {
		if ( $this->matches_computed_value() ) {
			return new WP_Markdown_Native_SQL_Scalar_Predicate( new WP_Markdown_Native_SQL_Scalar_Expression( 'column', $column ), $operator, $this->scalar_value() );
		}
		if ( $this->matches_identifier() ) {
			return new WP_Markdown_Native_SQL_Predicate( $column, $operator, array(), array(), null, $this->identifier() );
		}
		return new WP_Markdown_Native_SQL_Predicate( $column, $operator, array( $this->literal() ) );
	}

	private function in_predicate( WP_Markdown_Native_SQL_Identifier $column, string $operator, bool $order ): WP_Markdown_Native_SQL_Predicate|WP_Markdown_Native_SQL_Subquery_Predicate {
		$this->expect_type( WP_Markdown_Native_SQL_Token::LEFT_PAREN );
		if ( $this->match_keyword( 'SELECT' ) ) {
			--$this->current;
			$query = $this->select_predicate_query();
			return new WP_Markdown_Native_SQL_Subquery_Predicate( $operator, $column, $query );
		}
		$values = array();
		do {
			$offset = $this->current()->sql_offset();
			$values[] = $order && $this->match_keyword( 'NULL' ) ? new WP_Markdown_Native_SQL_Literal( null, $offset ) : $this->literal();
		} while ( $this->match_type( WP_Markdown_Native_SQL_Token::COMMA ) );
		$this->expect_type( WP_Markdown_Native_SQL_Token::RIGHT_PAREN );
		return new WP_Markdown_Native_SQL_Predicate( $column, $operator, $values );
	}

	private function select_predicate_query(): WP_Markdown_Native_SQL_Select {
		$contradiction = $this->contradiction;
		$this->contradiction = false;
		try {
			$query = $this->select( true );
			if ( ! $query instanceof WP_Markdown_Native_SQL_Select ) {
				$this->unsupported( $this->current() );
			}
			$this->expect_type( WP_Markdown_Native_SQL_Token::RIGHT_PAREN );
			return $query;
		} finally {
			$this->contradiction = $contradiction;
		}
	}

	/** Whether the next term is CAST(column AS type) compared with a literal. */
	private function matches_indexed_cast( string $cast ): bool {
		if ( ! $this->matches_function( 'CAST' ) ) {
			return false;
		}
		$offset = $this->current + 3;
		if ( WP_Markdown_Native_SQL_Token::DOT === ( $this->tokens[ $offset ] ?? null )?->type() ) {
			$offset += 2;
		}
		return 0 === strcasecmp( 'AS', (string) ( $this->tokens[ $offset ] ?? null )?->value() )
			&& 0 === strcasecmp( $cast, (string) ( $this->tokens[ $offset + 1 ] ?? null )?->value() );
	}

	private function cast_predicate( string $cast ): WP_Markdown_Native_SQL_Predicate {
		$this->unqualified_identifier();
		$this->expect_type( WP_Markdown_Native_SQL_Token::LEFT_PAREN );
		$column = $this->identifier();
		$this->expect_keyword( 'AS' );
		$this->expect_keyword( $cast );
		$this->expect_type( WP_Markdown_Native_SQL_Token::RIGHT_PAREN );
		foreach ( array(
			WP_Markdown_Native_SQL_Token::EQUALS => '=',
			WP_Markdown_Native_SQL_Token::NOT_EQUALS => '<>',
			WP_Markdown_Native_SQL_Token::LESS_EQUALS => '<=',
			WP_Markdown_Native_SQL_Token::GREATER_EQUALS => '>=',
			WP_Markdown_Native_SQL_Token::LESS_THAN => '<',
			WP_Markdown_Native_SQL_Token::GREATER_THAN => '>',
		) as $type => $operator ) {
			if ( $this->match_type( $type ) ) {
				return new WP_Markdown_Native_SQL_Predicate( $column, $operator, array( $this->literal() ), array(), $cast );
			}
		}
		$this->unsupported( $this->current() );
	}

	private function lower_equality_predicate(): WP_Markdown_Native_SQL_Predicate|WP_Markdown_Native_SQL_Scalar_Predicate {
		$this->unqualified_identifier();
		$this->expect_type( WP_Markdown_Native_SQL_Token::LEFT_PAREN );
		$column = $this->identifier();
		$this->expect_type( WP_Markdown_Native_SQL_Token::RIGHT_PAREN );
		$this->expect_type( WP_Markdown_Native_SQL_Token::EQUALS );
		if ( ! $this->matches_function( 'LOWER' ) ) {
			$this->unsupported( $this->current() );
		}
		$this->unqualified_identifier();
		$this->expect_type( WP_Markdown_Native_SQL_Token::LEFT_PAREN );
		if ( WP_Markdown_Native_SQL_Token::STRING !== $this->current()->type() ) {
			$value = $this->identifier();
			$this->expect_type( WP_Markdown_Native_SQL_Token::RIGHT_PAREN );
			return new WP_Markdown_Native_SQL_Scalar_Predicate(
				new WP_Markdown_Native_SQL_Scalar_Expression( 'LOWER', null, null, array( new WP_Markdown_Native_SQL_Scalar_Expression( 'column', $column ) ) ),
				'=',
				new WP_Markdown_Native_SQL_Scalar_Expression( 'LOWER', null, null, array( new WP_Markdown_Native_SQL_Scalar_Expression( 'column', $value ) ) )
			);
		}
		$value = $this->literal();
		$this->expect_type( WP_Markdown_Native_SQL_Token::RIGHT_PAREN );
		if ( ! is_string( $value->value() ) || 1 === preg_match( '/[^\x00-\x7F]/', $value->value() ) ) {
			throw new WP_Markdown_Native_SQL_Parse_Error( 'unsupported_literal', $value->sql_offset(), 'mdi-native LOWER equality requires an ASCII string literal.' );
		}
		return new WP_Markdown_Native_SQL_Predicate( $column, 'LOWER =', array( $value ) );
	}

	private function like_predicate( WP_Markdown_Native_SQL_Identifier $column, string $operator ): WP_Markdown_Native_SQL_Predicate {
		return new WP_Markdown_Native_SQL_Predicate( $column, $operator, array( $this->like_pattern() ) );
	}

	/** Parse a LIKE pattern, rewriting an explicit ESCAPE character to the default backslash. */
	private function like_pattern(): WP_Markdown_Native_SQL_Literal {
		$pattern = $this->literal();
		if ( ! is_string( $pattern->value() ) ) {
			throw new WP_Markdown_Native_SQL_Parse_Error( 'unsupported_literal', $pattern->sql_offset(), 'mdi-native LIKE requires a string pattern.' );
		}
		if ( 0 !== strcasecmp( 'ESCAPE', (string) $this->current()->value() ) || WP_Markdown_Native_SQL_Token::WORD !== $this->current()->type() ) {
			return $pattern;
		}
		++$this->current;
		$escape = $this->literal();
		if ( ! is_string( $escape->value() ) || 1 < strlen( $escape->value() ) || in_array( $escape->value(), array( '%', '_' ), true ) ) {
			throw new WP_Markdown_Native_SQL_Parse_Error( 'unsupported_literal', $escape->sql_offset(), 'mdi-native LIKE ESCAPE requires at most one single-byte character that is not a wildcard.' ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Parser diagnostics are structured data, not HTML output.
		}
		if ( '\\' === $escape->value() ) {
			return $pattern;
		}
		// Backslash becomes ordinary, and a trailing escape character matches itself.
		$value = preg_replace_callback(
			'/' . ( '' === $escape->value() ? '' : preg_quote( $escape->value(), '/' ) . '(.)|' ) . '\\\\/s',
			static fn( array $escaped ): string => '\\' . ( $escaped[1] ?? '\\' ),
			$pattern->value()
		);
		return new WP_Markdown_Native_SQL_Literal( $value, $pattern->sql_offset() );
	}

	private function regexp_predicate( WP_Markdown_Native_SQL_Identifier $column ): WP_Markdown_Native_SQL_Predicate {
		$pattern = $this->literal();
		if ( ! is_string( $pattern->value() ) || 1 === preg_match( '/[^\\x00-\\x7F]/', $pattern->value() ) || 1 !== preg_match( '/^\\^?[A-Za-z0-9 _.-]+\\$?$/D', $pattern->value() ) ) {
			throw new WP_Markdown_Native_SQL_Parse_Error( 'unsupported_literal', $pattern->sql_offset(), 'mdi-native REGEXP supports ASCII literal patterns with optional anchors.' );
		}
		return new WP_Markdown_Native_SQL_Predicate( $column, 'REGEXP', array( $pattern ) );
	}

	private function identifier(): WP_Markdown_Native_SQL_Identifier {
		$first = $this->unqualified_identifier();
		if ( ! $this->match_type( WP_Markdown_Native_SQL_Token::DOT ) ) {
			return $first;
		}
		if ( $this->match_type( WP_Markdown_Native_SQL_Token::STAR ) ) {
			return new WP_Markdown_Native_SQL_Identifier( '*', $first->sql_offset(), $first->name() );
		}
		$column = $this->unqualified_identifier();
		return new WP_Markdown_Native_SQL_Identifier( $column->name(), $first->sql_offset(), $first->name() );
	}

	private function unqualified_identifier(): WP_Markdown_Native_SQL_Identifier {
		$token = $this->current();
		if ( ! in_array( $token->type(), array( WP_Markdown_Native_SQL_Token::WORD, WP_Markdown_Native_SQL_Token::KEYWORD, WP_Markdown_Native_SQL_Token::QUOTED_IDENTIFIER ), true ) ) {
			$this->unsupported( $token );
		}
		++$this->current;
		return new WP_Markdown_Native_SQL_Identifier( (string) $token->value(), $token->sql_offset() );
	}

	private function matches_identifier(): bool {
		return in_array( $this->current()->type(), array( WP_Markdown_Native_SQL_Token::WORD, WP_Markdown_Native_SQL_Token::QUOTED_IDENTIFIER ), true );
	}

	private function literal(): WP_Markdown_Native_SQL_Literal {
		$token = $this->current();
		if ( WP_Markdown_Native_SQL_Token::STRING === $token->type() ) {
			++$this->current;
			return new WP_Markdown_Native_SQL_Literal( (string) $token->value(), $token->sql_offset() );
		}
		if ( WP_Markdown_Native_SQL_Token::INTEGER === $token->type() ) {
			$value = $this->integer( 'overflow_scalar', 'mdi-native cannot decode an overflowing integer literal.' );
			return new WP_Markdown_Native_SQL_Literal( $value, $token->sql_offset() );
		}
		if ( WP_Markdown_Native_SQL_Token::DECIMAL === $token->type() ) {
			++$this->current;
			return new WP_Markdown_Native_SQL_Literal( (string) $token->value(), $token->sql_offset() );
		}
		$this->unsupported( $token );
	}

	private function integer( string $overflow_reason, string $overflow_message ): int {
		$token = $this->expect_type( WP_Markdown_Native_SQL_Token::INTEGER );
		$value = (string) $token->value();
		$normalized = ltrim( $value, '0' );
		$normalized = '' === $normalized ? '0' : $normalized;
		$maximum    = (string) PHP_INT_MAX;
		if ( strlen( $normalized ) > strlen( $maximum ) || ( strlen( $normalized ) === strlen( $maximum ) && strcmp( $normalized, $maximum ) > 0 ) ) {
			throw new WP_Markdown_Native_SQL_Parse_Error( $overflow_reason, $token->sql_offset(), $overflow_message );
		}
		return (int) $normalized;
	}

	private function expect_keyword( string $keyword ): void {
		if ( ! $this->match_keyword( $keyword ) ) {
			$this->unsupported( $this->current() );
		}
	}

	private function match_keyword( string $keyword ): bool {
		$token = $this->current();
		if ( WP_Markdown_Native_SQL_Token::KEYWORD !== $token->type() || 0 !== strcasecmp( $keyword, (string) $token->value() ) ) {
			return false;
		}
		++$this->current;
		return true;
	}

	private function match_type( string $type ): bool {
		if ( $type !== $this->current()->type() ) {
			return false;
		}
		++$this->current;
		return true;
	}

	private function expect_type( string $type ): WP_Markdown_Native_SQL_Token {
		$token = $this->current();
		if ( $type !== $token->type() ) {
			$this->unsupported( $token );
		}
		++$this->current;
		return $token;
	}

	private function current(): WP_Markdown_Native_SQL_Token {
		return $this->tokens[ $this->current ];
	}

	private function unsupported( WP_Markdown_Native_SQL_Token $token ): never {
		throw new WP_Markdown_Native_SQL_Parse_Error(
			'unsupported_grammar',
			$token->sql_offset(),
			'mdi-native supports bounded single-table SELECT queries only.'
		);
	}
}
