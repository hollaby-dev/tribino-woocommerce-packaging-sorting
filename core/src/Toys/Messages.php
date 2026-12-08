<?php
/**
 * Plain-language messages of the toy checks (T206).
 *
 * @package Cfb\Emballage
 */

namespace Cfb\Emballage\Toys;

/**
 * Runs inside WordPress (gettext). Same wording as the Shopify app (keys `toys.issue.*` of
 * packages/jouets/locales/en.json and de.json, word for word, checked by
 * tests/Toys/ToyMessagesTest.php).
 */
final class Messages {

	/**
	 * Message of an issue, values filled in.
	 *
	 * @param array $issue Issue (`code`, `params`).
	 * @return string Message.
	 */
	public static function issue( array $issue ): string {
		// phpcs:disable WordPress.WP.I18n.MissingTranslatorsComment -- placeholders in braces, filled below.
		switch ( $issue['code'] ) {
			case 'unknown_warning':
				$text = __( '"{code}" is not one of the toy warnings of the EU Toy Safety Directive. Choose from the list.', 'tribino' );
				break;
			case 'age_invalid':
				$text = __( 'Ages are whole numbers: months for the user, years for the chemical toy warning. Check "{value}".', 'tribino' );
				break;
			case 'age_range':
				$text = __( 'The minimum age ({min} months) is above the maximum age ({max} months).', 'tribino' );
				break;
			case 'under_36_months_min_age':
				$text = __( 'The under-3 warning ("under 36 months" or "under three years") contradicts a minimum age of {min} months. Set the minimum age to {months} months or more, or remove the warning.', 'tribino' );
				break;
			case 'under_36_months_max_age':
				$text = __( 'The under-3 warning ("under 36 months" or "under three years") contradicts a maximum age of {max} months: this toy is made for children under 3. Remove the warning or check the age.', 'tribino' );
				break;
			case 'under_36_months_with_infant_category':
				$text = __( 'A toy strung across a cot or pram is made for babies: it cannot also carry the under-3 warning ("under 36 months" or "under three years"). Keep only the warning that fits the toy.', 'tribino' );
				break;
			case 'infant_category_min_age':
				$text = __( 'The cot and pram warning is for toys made for babies, but the minimum age is {min} months. Check the age or the warning.', 'tribino' );
				break;
			case 'chemical_age_missing':
				$text = __( 'Chemical toys must say "Not suitable for children under ... years". Enter the age set by the manufacturer.', 'tribino' );
				break;
			case 'chemical_age_conflict':
				$text = __( 'The chemical toy warning says not under {years} years, but the minimum age of the user is {min} months. Use the same age in both places.', 'tribino' );
				break;
			case 'age_missing':
				$text = __( 'Add the minimum or the maximum age of the user: the law asks for at least one.', 'tribino' );
				break;
			case 'both_point_1_wordings':
				$text = __( '"Under 36 months" and "under three years" are two wordings of the same warning. Only one is shown.', 'tribino' );
				break;
			case 'duplicate_warning':
				$text = __( 'This warning is selected twice. It is shown once.', 'tribino' );
				break;
			case 'chemical_age_unused':
				$text = __( 'An age for chemical toys is entered, but the chemical toy warning is not selected. Select it or clear the age.', 'tribino' );
				break;
			case 'hazard_indication':
				$text = __( 'Add a short description of the hazard, for example "Small parts. Choking hazard.", unless it is in the instructions for use.', 'tribino' );
				break;
			case 'placed_date_invalid':
				$text = __( 'The date the toy was placed on the market must be a date (YYYY-MM-DD). Check "{value}".', 'tribino' );
				break;
			case 'data_carrier_not_https':
				$text = __( 'The product passport link must start with https://. Check "{value}".', 'tribino' );
				break;
			case 'passport_missing':
				$text = __( 'No digital product passport yet. From the EU Toy Safety Regulation date, customers must see it before buying: add the QR code link or the unique product identifier from the manufacturer.', 'tribino' );
				break;
			case 'age_min_required':
				$text = __( 'Under the EU Toy Safety Regulation, the minimum age is required. Enter it as printed on the packaging.', 'tribino' );
				break;
			default:
				$text            = __( 'This value does not pass check {code}. Contact support if this keeps happening.', 'tribino' );
				$issue['params'] = array( 'code' => (string) $issue['code'] ) + (array) ( $issue['params'] ?? array() );
		}
		// phpcs:enable
		return \Cfb\Emballage\Clp\Messages::fill( $text, (array) ( $issue['params'] ?? array() ) );
	}
}
