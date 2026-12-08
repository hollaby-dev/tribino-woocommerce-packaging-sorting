<?php
/**
 * Plain-language messages of the Prop 65 refusals and notices, and labels of the rule values
 * (same wording as packages/prop65/locales/en.json, translated by gettext).
 *
 * @package Cfb\Emballage
 */

namespace Cfb\Emballage\Prop65;

use Cfb\Emballage\Clock;

/**
 * Runs inside WordPress only (gettext). Codes come from WarningText; values of the rules
 * (`cancer`, `court_nouveau`, `meuble`) get a label here, an unknown value shows as it is.
 */
final class Messages {

	/**
	 * Message of a refusal or a notice, values filled in.
	 *
	 * @param array $issue Issue of WarningText (`code`, `params`).
	 * @return string Message.
	 */
	public static function issue( array $issue ): string {
		switch ( $issue['code'] ) {
			case 'effect_required':
				$text = __( 'Choose what the chemical can cause: cancer, reproductive harm, or both.', 'tribino' );
				break;
			case 'chemical_required':
				$text = __( 'Name at least one chemical.', 'tribino' );
				break;
			case 'chemicals_per_effect_required':
				$text = __( 'Name at least one chemical for cancer and one for reproductive harm.', 'tribino' );
				break;
			case 'manufacture_date_required':
				/* translators: {date}: first manufacture date not allowed. */
				$text = __( 'Enter the date the product was made and labeled. The old short-form is only allowed for products made before {date}.', 'tribino' );
				break;
			case 'old_short_form_made_too_late':
				/* translators: {date}: first manufacture date not allowed. */
				$text = __( 'The old short-form is not allowed for products made on or after {date}. Use the new short-form or the full warning.', 'tribino' );
				break;
			case 'old_short_form_signal_word':
				/* translators: {allowed}: allowed signal words. */
				$text = __( 'The old short-form only allows {allowed}', 'tribino' );
				break;
			case 'wording_not_available':
				$text = __( 'This wording does not exist for this label type. Wording 2 is only available for the new short-form.', 'tribino' );
				break;
			case 'supplier_text_required':
				$text = __( 'This product category has its own warning text. Paste the text provided by your manufacturer.', 'tribino' );
				break;
			case 'rule_condition':
				/* translators: {condition}: id of the check. */
				$text = __( 'The warning data does not pass check {condition}. Contact support if this keeps happening.', 'tribino' );
				break;
			case 'not_in_list':
				/* translators: {chemicals}: names. */
				$text = __( 'Not on the OEHHA Proposition 65 list: {chemicals}. Check the spelling, or confirm to keep it.', 'tribino' );
				break;
			case 'list_not_checked':
				$text = __( 'The OEHHA list of the plugin could not be read, so chemical names are not checked: write them as in the list on oehha.ca.gov. Reinstalling the plugin restores the list.', 'tribino' );
				break;
			case 'required_from':
				/* translators: {chemical} is the name of the chemical and {date} the date. */
				$text = __( '{chemical} was added to the list recently: the warning is required from {date}.', 'tribino' );
				break;
			case 'many_chemicals':
				/* translators: {count}: number of chemicals. */
				$text = __( '{count} chemicals named. One or two are enough, and the warning is easier to read.', 'tribino' );
				break;
			case 'old_short_form_allowed_until':
				/* translators: {date}: first manufacture date not allowed. */
				$text = __( 'Allowed for products made before {date}.', 'tribino' );
				break;
			case 'supplier_text_used':
				$text = __( 'This category has its own warning text: it is shown exactly as provided by your manufacturer.', 'tribino' );
				break;
			default:
				/* translators: {field}: name of the value. */
				$text = __( 'One value is not valid ({field}). Check the warning settings of this product.', 'tribino' );
		}
		$params = (array) ( $issue['params'] ?? array() );
		if ( isset( $params['date'] ) ) {
			$params['date'] = Clock::formatDay( (string) $params['date'] );
		}
		return (string) preg_replace_callback(
			'/\{([a-z]+)\}/',
			static function ( $m ) use ( $params ) {
				return isset( $params[ $m[1] ] ) ? (string) $params[ $m[1] ] : $m[0];
			},
			$text
		);
	}

	/**
	 * Label of a value of the rules.
	 *
	 * @param string $value Value (`cancer`, `court_ancien`, `meuble`, `2`).
	 * @return string Label.
	 */
	public static function value( string $value ): string {
		$labels = array(
			'cancer'                                => __( 'Cancer', 'tribino' ),
			'reproduction'                          => __( 'Reproductive harm', 'tribino' ),
			'cancer_et_reproduction_distinctes'     => __( 'Both, from different chemicals', 'tribino' ),
			'cancer_et_reproduction_meme_substance' => __( 'Both, from the same chemical', 'tribino' ),
			'long'                                  => __( 'Full warning', 'tribino' ),
			'court_nouveau'                         => __( 'Short warning, names a chemical', 'tribino' ),
			'court_ancien'                          => __( 'Old short warning, no chemical', 'tribino' ),
			'1'                                     => __( 'Wording 1 ("Cancer risk from exposure to...")', 'tribino' ),
			'2'                                     => __( 'Wording 2 ("Can expose you to..., a carcinogen")', 'tribino' ),
			'aliment'                               => __( 'Food', 'tribino' ),
			'boisson_alcoolisee'                    => __( 'Alcoholic beverage', 'tribino' ),
			'meuble'                                => __( 'Furniture', 'tribino' ),
			'vehicule'                              => __( 'Passenger or off-highway vehicle', 'tribino' ),
			'piece_vehicule'                        => __( 'Vehicle part', 'tribino' ),
			'piece_marine'                          => __( 'Recreational boat or boat part', 'tribino' ),
			'bpa_boisson'                           => __( 'Canned or bottled food or drink (BPA)', 'tribino' ),
			'thc'                                   => __( 'Cannabis product (THC)', 'tribino' ),
			'poussiere_bois'                        => __( 'Wood dust', 'tribino' ),
			'autre'                                 => __( 'Other special category', 'tribino' ),
		);
		return $labels[ $value ] ?? $value;
	}
}
