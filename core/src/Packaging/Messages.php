<?php
/**
 * Plain-language messages of the packaging checks (T223).
 *
 * @package Cfb\Emballage
 */

namespace Cfb\Emballage\Packaging;

/**
 * Runs inside WordPress (gettext). Same wording as the Shopify admin for the same keys
 * (`emballage.issue.*` and `emballage.ship.issue.*` of apps/admin/src/locales/emballage.en.json and
 * de.json, word for word, checked by tests/Packaging/PackagingMessagesTest.php); the Info-tri
 * messages are the plugin's own (ahead of the Shopify app).
 */
final class Messages {

	/** Keys that only the plugin has (no Shopify text to compare with). */
	const OWN = array( 'emballage.issue.too_many_parts', 'emballage.issue.infotri_missing' );

	/**
	 * Message of an issue, values filled in.
	 *
	 * @param array $issue Issue (`key`, `params`).
	 * @return string Message.
	 */
	public static function issue( array $issue ): string {
		// phpcs:disable WordPress.WP.I18n.MissingTranslatorsComment -- placeholders in braces, filled below.
		switch ( $issue['key'] ) {
			case 'emballage.issue.name_missing':
				$text = __( 'Give the template a name.', 'tribino' );
				break;
			case 'emballage.issue.name_taken':
				$text = __( 'Another template already has this name.', 'tribino' );
				break;
			case 'emballage.issue.parts_missing':
				$text = __( 'Add at least one part, or tick "Sold without packaging".', 'tribino' );
				break;
			case 'emballage.issue.part_name_missing':
				$text = __( 'Part {n}: enter its name.', 'tribino' );
				break;
			case 'emballage.issue.part_material_missing':
				$text = __( 'Part {n}: choose its material, or "Information requested from the manufacturer".', 'tribino' );
				break;
			case 'emballage.issue.requested':
				$text = __( '{n} parts wait for the manufacturer. You can save and apply the template: customers see "information requested" for these parts until you complete them.', 'tribino' );
				break;
			case 'emballage.issue.requested.one':
				$text = __( '1 part waits for the manufacturer. You can save and apply the template: customers see "information requested" for this part until you complete it.', 'tribino' );
				break;
			case 'emballage.issue.since_invalid':
				$text = __( 'Enter the date as YYYY-MM-DD.', 'tribino' );
				break;
			case 'emballage.issue.since_future':
				$text = __( 'The date cannot be in the future: save the new version on the day the new packaging ships.', 'tribino' );
				break;
			case 'emballage.issue.since_before':
				$text = __( 'The new version must start after the current one ({date}).', 'tribino' );
				break;
			case 'emballage.issue.too_many_parts':
				$text = __( 'At most {n} parts per template.', 'tribino' );
				break;
			case 'emballage.issue.infotri_missing':
				$text = __( 'No Info-tri line yet: customers in France see nothing for this packaging. Copy the Info-tri printed on the packaging, one line per part, or tick "Glass beverage packaging" if it is one.', 'tribino' );
				break;
			case 'emballage.issue.infotri_line_incomplete':
				$text = __( 'Part {n}: add the sorting instruction after the colon of its Info-tri line, as printed on the packaging.', 'tribino' );
				break;
			case 'emballage.issue.infotri_line_long':
				$text = __( 'Part {n}: the Info-tri line has at most {max} characters.', 'tribino' );
				break;
			case 'emballage.issue.infotri_line_no_colon':
				$text = __( 'Part {n}: the Info-tri line has no colon. It usually reads "part : instruction", for example "Flacon : bac de tri". Check that you copied the whole line from the packaging.', 'tribino' );
				break;
			case 'emballage.ship.issue.too_many':
				$text = __( 'At most {n} shipping packagings.', 'tribino' );
				break;
			case 'emballage.ship.issue.name_missing':
				$text = __( 'Packaging {n}: enter its name.', 'tribino' );
				break;
			case 'emballage.ship.issue.name_taken':
				$text = __( 'Packaging {n}: another packaging already has this name.', 'tribino' );
				break;
			case 'emballage.ship.issue.weight_invalid':
				$text = __( 'Packaging {n}: enter the maximum weight as a number greater than 0.', 'tribino' );
				break;
			case 'emballage.ship.issue.weight_missing':
				$text = __( 'Packaging {n}: enter its maximum cart weight, or make it the default.', 'tribino' );
				break;
			case 'emballage.ship.issue.weight_same':
				$text = __( 'Packaging {n}: packaging {m} already has this maximum weight.', 'tribino' );
				break;
			case 'emballage.ship.issue.parts_missing':
				$text = __( 'Packaging {n}: add at least one part.', 'tribino' );
				break;
			case 'emballage.ship.issue.part_name_missing':
				$text = __( 'Packaging {n}, part {p}: enter its name.', 'tribino' );
				break;
			case 'emballage.ship.issue.part_material_missing':
				$text = __( 'Packaging {n}, part {p}: choose its material, or "Information requested from the manufacturer".', 'tribino' );
				break;
			case 'emballage.ship.issue.default_missing':
				$text = __( 'Choose the default shipping packaging.', 'tribino' );
				break;
			case 'emballage.ship.issue.requested':
				$text = __( '{n} parts wait for the manufacturer. You can save: customers see "information requested" for these parts until you complete them.', 'tribino' );
				break;
			case 'emballage.ship.issue.requested.one':
				$text = __( '1 part waits for the manufacturer. You can save: customers see "information requested" for this part until you complete it.', 'tribino' );
				break;
			default:
				$text            = __( 'This value does not pass check {code}. Contact support if this keeps happening.', 'tribino' );
				$issue['params'] = array( 'code' => (string) $issue['key'] ) + (array) ( $issue['params'] ?? array() );
		}
		// phpcs:enable
		return \Cfb\Emballage\Clp\Messages::fill( $text, (array) ( $issue['params'] ?? array() ) );
	}

	/**
	 * Every key with a message (for the tests).
	 *
	 * @return string[] Keys.
	 */
	public static function keys(): array {
		return array(
			'emballage.issue.name_missing',
			'emballage.issue.name_taken',
			'emballage.issue.parts_missing',
			'emballage.issue.part_name_missing',
			'emballage.issue.part_material_missing',
			'emballage.issue.requested',
			'emballage.issue.requested.one',
			'emballage.issue.since_invalid',
			'emballage.issue.since_future',
			'emballage.issue.since_before',
			'emballage.issue.too_many_parts',
			'emballage.issue.infotri_missing',
			'emballage.issue.infotri_line_incomplete',
			'emballage.issue.infotri_line_long',
			'emballage.issue.infotri_line_no_colon',
			'emballage.ship.issue.too_many',
			'emballage.ship.issue.name_missing',
			'emballage.ship.issue.name_taken',
			'emballage.ship.issue.weight_invalid',
			'emballage.ship.issue.weight_missing',
			'emballage.ship.issue.weight_same',
			'emballage.ship.issue.parts_missing',
			'emballage.ship.issue.part_name_missing',
			'emballage.ship.issue.part_material_missing',
			'emballage.ship.issue.default_missing',
			'emballage.ship.issue.requested',
			'emballage.ship.issue.requested.one',
		);
	}
}
