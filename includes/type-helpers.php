<?php
/**
 * Helpers that read typed values from untyped data.
 *
 * Options, transients, request parameters and filter results can hold
 * anything, so values read from them go through these instead of a bare
 * cast.
 *
 * @package revisions-digest
 */

declare( strict_types=1 );

namespace RevisionsDigest;

defined( 'ABSPATH' ) || exit;

/**
 * Read an integer from an untyped value.
 *
 * A string that starts with a number reads as that number, like an `(int)`
 * cast, so "3600 seconds" is 3600.
 *
 * @since 1.1.0
 *
 * @param mixed $value         The value.
 * @param int   $default_value Returned when the value is not a number, a boolean or a
 *                             string that starts with a number.
 * @return int The integer.
 */
function to_int( $value, int $default_value = 0 ): int {
	if ( is_int( $value ) ) {
		return $value;
	}

	if ( is_numeric( $value ) || is_bool( $value ) ) {
		return (int) $value;
	}

	if ( is_string( $value ) && 1 === preg_match( '/^\s*[+-]?\d/', $value ) ) {
		return (int) $value;
	}

	return $default_value;
}

/**
 * Read a string from an untyped value.
 *
 * @since 1.1.0
 *
 * @param mixed  $value         The value.
 * @param string $default_value Returned when the value is not a scalar.
 * @return string The string.
 */
function to_string( $value, string $default_value = '' ): string {
	if ( is_string( $value ) ) {
		return $value;
	}

	if ( is_scalar( $value ) ) {
		return (string) $value;
	}

	return $default_value;
}

/**
 * Read a list of integers from an untyped value.
 *
 * A single number counts as a list of one. Items that are not numbers are
 * left out.
 *
 * @since 1.1.0
 *
 * @param mixed $value The value.
 * @return list<int> The integers.
 */
function to_int_list( $value ): array {
	$list = [];

	foreach ( (array) $value as $item ) {
		if ( is_numeric( $item ) ) {
			$list[] = (int) $item;
		}
	}

	return $list;
}

/**
 * Read a list of strings from an untyped value.
 *
 * A single string counts as a list of one. Items that are not scalars are
 * left out.
 *
 * @since 1.1.0
 *
 * @param mixed $value The value.
 * @return list<string> The strings.
 */
function to_string_list( $value ): array {
	$list = [];

	foreach ( (array) $value as $item ) {
		if ( is_scalar( $item ) ) {
			$list[] = (string) $item;
		}
	}

	return $list;
}
