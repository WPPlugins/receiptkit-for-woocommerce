<?php
/**
 * Rule condition evaluator.
 *
 * Evaluates a rule's conditions against a flat order/refund context. Two design
 * rules govern everything here:
 *
 *   1. Smart, forgiving comparisons. A field may hold a money string like
 *      "$12.01"; the user may type "12" or "$12". For relational operators both
 *      sides are coerced to numbers (currency symbols/thousands separators
 *      stripped). If either side can't become a number, the condition simply does
 *      not match — it never errors.
 *
 *   2. Never crash the order. Every comparison, condition and rule is wrapped so
 *      a bad value or unexpected type yields "no match" instead of a fatal that
 *      could interrupt a checkout/order-save. Unset values (null / "" / missing)
 *      short-circuit to "no match" (except the explicit empty/not-empty operators).
 *
 * @package ReceiptKit_WooCommerce
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class RKWC_Rule_Evaluator {

	/** Operators that only make sense with a numeric comparison. */
	const NUMERIC_OPERATORS = array( 'gt', 'lt', 'gte', 'lte' );

	/**
	 * Does the rule's If-clause pass against this context?
	 *
	 * A rule with no conditions always passes (the When event alone gates it).
	 *
	 * @param array $rule    Sanitized rule.
	 * @param array $context Flat field => value map.
	 * @return bool
	 */
	public static function matches( array $rule, array $context ) {
		$conditions = isset( $rule['conditions'] ) && is_array( $rule['conditions'] ) ? $rule['conditions'] : array();
		if ( empty( $conditions ) ) {
			return true;
		}

		$match_any = isset( $rule['match'] ) && 'any' === $rule['match'];

		foreach ( $conditions as $condition ) {
			$result = self::evaluate_condition( $condition, $context );

			if ( $match_any && $result ) {
				return true; // OR: first pass wins.
			}
			if ( ! $match_any && ! $result ) {
				return false; // AND: first fail loses.
			}
		}

		// AND reaching here means all passed; OR reaching here means none passed.
		return ! $match_any;
	}

	/**
	 * Evaluate one condition. Guarded so any failure is a non-match, never a fatal.
	 *
	 * @param array $condition { field, operator, value }.
	 * @param array $context   Flat field => value map.
	 * @return bool
	 */
	public static function evaluate_condition( $condition, array $context ) {
		try {
			if ( ! is_array( $condition ) || empty( $condition['field'] ) ) {
				return false;
			}

			$field    = (string) $condition['field'];
			$operator = isset( $condition['operator'] ) ? (string) $condition['operator'] : 'eq';
			$target   = isset( $condition['value'] ) ? $condition['value'] : '';
			$actual   = array_key_exists( $field, $context ) ? $context[ $field ] : null;

			return self::compare( $actual, $operator, $target );
		} catch ( \Throwable $e ) { // PHP 7+.
			return false;
		} catch ( \Exception $e ) { // Belt-and-suspenders for older stacks.
			return false;
		}
	}

	/**
	 * Apply an operator to an (actual, target) pair.
	 *
	 * @param mixed  $actual   Value from the order context (string|float|array|null).
	 * @param string $operator Operator key.
	 * @param mixed  $target   User-entered comparison value.
	 * @return bool
	 */
	public static function compare( $actual, $operator, $target ) {
		// Empty/not-empty are the only operators that treat "unset" as meaningful.
		if ( 'is_empty' === $operator ) {
			return self::is_unset( $actual );
		}
		if ( 'is_not_empty' === $operator ) {
			return ! self::is_unset( $actual );
		}

		// Every other operator needs a present actual value; unset → no match.
		if ( self::is_unset( $actual ) ) {
			return false;
		}

		switch ( $operator ) {
			case 'gt':
			case 'lt':
			case 'gte':
			case 'lte':
				$a = self::to_number( $actual );
				$b = self::to_number( $target );
				if ( null === $a || null === $b ) {
					return false; // Not comparable as numbers → no match, no error.
				}
				if ( 'gt' === $operator ) {
					return $a > $b;
				}
				if ( 'lt' === $operator ) {
					return $a < $b;
				}
				if ( 'gte' === $operator ) {
					return $a >= $b;
				}
				return $a <= $b;

			case 'neq':
				return ! self::equals( $actual, $target );

			case 'contains':
				return self::list_or_string_contains( $actual, $target );

			case 'not_contains':
				return ! self::list_or_string_contains( $actual, $target );

			case 'starts_with':
				return 0 === strpos( self::str( $actual ), self::str( $target ) ) && '' !== self::str( $target );

			case 'ends_with':
				$hay    = self::str( $actual );
				$needle = self::str( $target );
				if ( '' === $needle ) {
					return false;
				}
				return substr( $hay, -strlen( $needle ) ) === $needle;

			case 'eq':
			default:
				return self::equals( $actual, $target );
		}
	}

	/**
	 * Equality that prefers numeric comparison when both sides are numeric,
	 * falling back to case-insensitive string equality. Arrays match on membership.
	 *
	 * @param mixed $actual Context value.
	 * @param mixed $target Comparison value.
	 * @return bool
	 */
	private static function equals( $actual, $target ) {
		if ( is_array( $actual ) ) {
			return self::list_or_string_contains( $actual, $target );
		}

		$a = self::to_number( $actual );
		$b = self::to_number( $target );
		if ( null !== $a && null !== $b ) {
			return $a === $b;
		}

		return self::str( $actual ) === self::str( $target );
	}

	/**
	 * Membership (for list fields) or case-insensitive substring (for scalars).
	 *
	 * @param mixed $actual Context value (array or scalar).
	 * @param mixed $target Needle.
	 * @return bool
	 */
	private static function list_or_string_contains( $actual, $target ) {
		$needle = self::str( $target );
		if ( '' === $needle ) {
			return false;
		}

		if ( is_array( $actual ) ) {
			foreach ( $actual as $item ) {
				if ( self::str( $item ) === $needle ) {
					return true;
				}
			}
			return false;
		}

		return false !== strpos( self::str( $actual ), $needle );
	}

	/**
	 * Coerce a value to a number, forgivingly. Strips currency symbols, spaces,
	 * currency codes and thousands separators. Returns null when the value cannot
	 * be read as a number (so the caller treats it as "not comparable").
	 *
	 * Locale note: order-side money values arrive as raw floats from the context
	 * builder, so this parser's separator heuristics only ever run on user-typed
	 * comparison values.
	 *
	 * @param mixed $raw Value.
	 * @return float|null
	 */
	public static function to_number( $raw ) {
		if ( null === $raw || is_bool( $raw ) || is_array( $raw ) ) {
			return null;
		}
		if ( is_int( $raw ) || is_float( $raw ) ) {
			return (float) $raw;
		}

		$s = trim( (string) $raw );
		if ( '' === $s ) {
			return null;
		}
		if ( is_numeric( $s ) ) {
			return (float) $s;
		}

		// Keep only digits, separators and a leading sign.
		$s = preg_replace( '/[^0-9.,\-]/', '', $s );
		if ( '' === $s || '-' === $s ) {
			return null;
		}

		$has_dot   = false !== strpos( $s, '.' );
		$has_comma = false !== strpos( $s, ',' );

		if ( $has_dot && $has_comma ) {
			// Both present: treat comma as thousands grouping ("1,299.99").
			$s = str_replace( ',', '', $s );
		} elseif ( $has_comma ) {
			// Comma only: "1,234,567" is grouping; "12,50" is a decimal comma.
			if ( preg_match( '/^-?\d{1,3}(,\d{3})+$/', $s ) ) {
				$s = str_replace( ',', '', $s );
			} else {
				$s = str_replace( ',', '.', $s );
			}
		}

		return is_numeric( $s ) ? (float) $s : null;
	}

	/**
	 * Whether a context value counts as "unset" (missing / null / blank / empty list).
	 *
	 * @param mixed $v Value.
	 * @return bool
	 */
	public static function is_unset( $v ) {
		if ( null === $v ) {
			return true;
		}
		if ( is_array( $v ) ) {
			return 0 === count( $v );
		}
		if ( is_string( $v ) ) {
			return '' === trim( $v );
		}
		return false;
	}

	/**
	 * Normalize a scalar to a trimmed, lower-cased string for text comparisons.
	 *
	 * @param mixed $v Value.
	 * @return string
	 */
	private static function str( $v ) {
		if ( is_bool( $v ) ) {
			return $v ? 'true' : 'false';
		}
		if ( is_array( $v ) ) {
			return '';
		}
		return strtolower( trim( (string) $v ) );
	}
}
