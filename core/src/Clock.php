<?php
/**
 * Date of the day for the rules (T138).
 *
 * @package Cfb\Emballage
 */

namespace Cfb\Emballage;

/**
 * One place for "today" (site time zone): carts, notices, setup and rules screens read the rules
 * in force at this date. The `cfb_core_today` filter lets the end-to-end tests play a date of the
 * rules (the UK deposit starts on 2027-10-01); a value that is not a `YYYY-MM-DD` date is ignored.
 */
final class Clock {

	/**
	 * Today, `YYYY-MM-DD`.
	 *
	 * @return string Date.
	 */
	public static function today(): string {
		$today = function_exists( 'wp_date' ) ? (string) wp_date( 'Y-m-d' ) : gmdate( 'Y-m-d' );
		if ( function_exists( 'apply_filters' ) ) {
			$filtered = apply_filters( 'cfb_core_today', $today );
			if ( is_string( $filtered ) && 1 === preg_match( '/^\d{4}-\d{2}-\d{2}$/', $filtered ) ) {
				return $filtered;
			}
		}
		return $today;
	}

	/**
	 * A day of a rule or a regulation (`YYYY-MM-DD`) in the date format of the site (T351).
	 *
	 * The day is a calendar date, not a moment: it is written as it is, whatever the time zone of
	 * the site. Noon UTC read in the site time zone moved 2022-01-01 to January 2 from UTC+12
	 * (Auckland in summer, Tonga, Kiritimati), so the timestamp is formatted in UTC.
	 *
	 * @param string $iso    YYYY-MM-DD; anything else is returned unchanged.
	 * @param string $format PHP date format; empty: the `date_format` option of the site.
	 * @return string Date.
	 */
	public static function formatDay( string $iso, string $format = '' ): string {
		if ( 1 !== preg_match( '/^\d{4}-\d{2}-\d{2}$/', $iso ) ) {
			return $iso;
		}
		$utc = new \DateTimeZone( 'UTC' );
		$at  = \DateTimeImmutable::createFromFormat( '!Y-m-d H:i:s', $iso . ' 12:00:00', $utc );
		if ( false === $at || $at->format( 'Y-m-d' ) !== $iso ) {
			return $iso;
		}
		if ( '' === $format ) {
			$format = function_exists( 'get_option' ) ? (string) get_option( 'date_format' ) : '';
			$format = '' !== $format ? $format : 'F j, Y';
		}
		return function_exists( 'wp_date' ) ? (string) wp_date( $format, $at->getTimestamp(), $utc ) : $at->format( $format );
	}
}
