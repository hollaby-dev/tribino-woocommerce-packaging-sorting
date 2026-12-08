<?php
/**
 * Plain-language messages of the hazard sheet checks and of the reading of an SDS (T330).
 *
 * @package Cfb\Emballage
 */

namespace Cfb\Emballage\Clp;

/**
 * Runs inside WordPress (gettext). The checks of SheetValidator have the wording of the
 * Shopify app (keys `clp.issue.*` of packages/clp/locales/en.json and de.json, word for word,
 * checked by tests/Clp/ClpMessagesTest.php); the form adds its own (`clp.form.*`).
 */
final class Messages {

	/**
	 * Message of an issue, values filled in.
	 *
	 * @param array $issue Issue (`code`, `params`).
	 * @return string Message.
	 */
	public static function issue( array $issue ): string {
		switch ( $issue['code'] ) {
			case 'signal_word_conflict':
				$text = __( 'A label has only one signal word. Choose Danger or Warning, as in section 2 of the safety data sheet.', 'tribino' );
				break;
			case 'signal_word_unknown':
				/* translators: {word}: word typed. */
				$text = __( '"{word}" is not a signal word. Use Danger or Warning.', 'tribino' );
				break;
			case 'pictogram_unknown':
				/* translators: {code}: code typed. */
				$text = __( '{code} is not a hazard pictogram. Use GHS01 to GHS09.', 'tribino' );
				break;
			case 'pictogram_without_statement':
				/* translators: {pictograms}: pictogram codes. */
				$text = __( 'Pictogram without hazard statement: add the H statements of {pictograms} from the safety data sheet.', 'tribino' );
				break;
			case 'no_hazard_statement':
				$text = __( 'Add at least one H statement, or the EUH statements if the product is not classified.', 'tribino' );
				break;
			case 'unknown_code':
				/* translators: {code}: code typed. */
				$text = __( '{code} is not in the official list. Check the safety data sheet.', 'tribino' );
				break;
			case 'wrong_family':
				/* translators: {code}: code, {family}: H, EUH or P. */
				$text = __( '{code} belongs to another list than {family}. Move it to the right list.', 'tribino' );
				break;
			case 'fill_in_missing':
				/* translators: {code}: code, {placeholder}: part of the official text to fill in. */
				$text = __( '{code} needs a value for {placeholder}, as written on the safety data sheet.', 'tribino' );
				break;
			case 'ufi_format':
				/* translators: {length}: number of characters, {ufi}: value typed. */
				$text = __( 'The UFI must have {length} letters or digits in four groups, like UFI: XXXX-XXXX-XXXX-XXXX. Check "{ufi}".', 'tribino' );
				break;
			case 'ufi_check':
				/* translators: {ufi}: UFI. */
				$text = __( '{ufi} does not pass the UFI check: a character may be mistyped. Compare it with the label before publishing.', 'tribino' );
				break;
			case 'too_many_precautionary':
				/* translators: {count}: number of P statements, {max}: number allowed. */
				$text = __( '{count} P statements: the law asks for no more than {max} unless the hazards need more. Keep them if they are on the label.', 'tribino' );
				break;
			case 'pictogram_precedence':
				/* translators: {present} and {excluded} are pictogram codes; {scope} is a hazard class; {source} is an article. */
				$text = __( '{present} and {excluded} together: {excluded} usually does not appear with {present} ({scope}, {source}). Check the safety data sheet.', 'tribino' );
				break;
			case 'no_official_text':
				/* translators: {code} is a code; {lang} is a language. */
				$text = __( '{code} has no official text in {lang} yet. It will be shown in English.', 'tribino' );
				break;
			case 'duplicate_code':
				/* translators: {code}: code. */
				$text = __( '{code} is listed twice. It will be shown once.', 'tribino' );
				break;
			case 'small_package':
				/* translators: {quantity}: nominal quantity, {max}: threshold. */
				$text = __( 'Package of {quantity}: for {max} or less, some statements may be left off the label (CLP Annex I 1.5.2.1). The app shows what you enter: copy the real label.', 'tribino' );
				break;
			case 'cosmetics_regulation':
				$text = __( 'Cosmetic products follow the Cosmetics Regulation, not CLP. Check that this product needs a hazard label.', 'tribino' );
				break;
			case 'name_required':
				$text = __( 'Give this hazard sheet a name, such as the product or the fragrance.', 'tribino' );
				break;
			case 'confirm_value':
				$text = __( 'Compare this value with the safety data sheet: tick Correct, correct it, or empty it to leave it out.', 'tribino' );
				break;
			case 'signal_required':
				$text = __( 'Choose the signal word of section 2 of the safety data sheet: Danger, Warning or No signal word.', 'tribino' );
				break;
			case 'pictograms_required':
				$text = __( 'Tick the pictograms of section 2 of the safety data sheet, or tick No pictogram.', 'tribino' );
				break;
			case 'supplier_incomplete':
				$text = __( 'Enter the name, address and phone number of this supplier, or untick "This hazard sheet has another supplier".', 'tribino' );
				break;
			case 'identifiers_too_many':
				$text = __( 'Name 20 substances at most, one per line.', 'tribino' );
				break;
			case 'identifier_too_long':
				/* translators: {name}: start of the substance name. */
				$text = __( 'This substance name is longer than 200 characters: {name}. Put one name per line.', 'tribino' );
				break;
			case 'identifier_chars':
				/* translators: {name}: substance name. */
				$text = __( 'Remove < and > from this substance name: {name}.', 'tribino' );
				break;
			case 'supplier_phone':
				$text = __( 'Enter a phone number with digits only, for example +49 30 1234567.', 'tribino' );
				break;
			default:
				/* translators: {code}: code of the check. */
				$text            = __( 'This value does not pass check {code}. Contact support if this keeps happening.', 'tribino' );
				$issue['params'] = array( 'code' => (string) $issue['code'] ) + (array) ( $issue['params'] ?? array() );
		}
		return self::fill( $text, (array) ( $issue['params'] ?? array() ) );
	}

	/**
	 * Why an SDS was not read, and what to do (SdsReader statuses, upload errors).
	 *
	 * @param string $status Status.
	 * @return string Message.
	 */
	public static function readStatus( string $status ): string {
		switch ( $status ) {
			case 'too_big':
				return __( 'This file is over 10 MB, too big to read here. Enter the codes from section 2 manually.', 'tribino' );
			case 'protected':
				return __( 'This PDF is protected (password or copy protection), so it cannot be read. Enter the codes from section 2 manually.', 'tribino' );
			case 'unreadable':
				return __( 'We could not read this file (a scan or a damaged PDF). Enter the codes from section 2 manually.', 'tribino' );
			case 'no_section':
				return __( 'Section 2 "Hazards identification" was not found in this file. Check that it is a safety data sheet, or enter the codes from section 2 manually.', 'tribino' );
			case 'unavailable':
				return __( 'Your server cannot read PDF files (PHP extension mbstring, iconv or zlib missing; your host can turn them on). Enter the codes from section 2 manually.', 'tribino' );
			case 'not_pdf':
				return __( 'This file is not a PDF. Import the safety data sheet as a PDF file.', 'tribino' );
			case 'not_saved':
				return __( 'This file could not be saved in your media library. Check the free space and upload limits of your site, then try again.', 'tribino' );
			case 'upload_error':
				return __( 'This file did not reach the server completely. Try again; if it happens again, the file may be over the upload limit of your site.', 'tribino' );
			case 'empty':
				return __( 'No hazard statement was found in section 2 of this safety data sheet. If section 2 says the product is not classified, it needs no hazard label and you can discard this sheet. Otherwise, enter the codes below.', 'tribino' );
			default:
				return __( 'Values read from the safety data sheet. Compare each one with the file and tick Correct.', 'tribino' );
		}
	}

	/**
	 * Why a product or variation is not attached.
	 *
	 * @param string $reason `variation_has_sheet` or `product_has_sheet`.
	 * @param string $other  Name of the other sheet.
	 * @return string Message.
	 */
	public static function conflict( string $reason, string $other ): string {
		if ( 'variation_has_sheet' === $reason ) {
			/* translators: %s: name of the other hazard sheet. */
			return sprintf( __( 'Not attached: some variations have the hazard sheet "%s". Detach it from them first, or attach this sheet to single variations.', 'tribino' ), $other );
		}
		/* translators: %s: name of the other hazard sheet. */
		return sprintf( __( 'Not attached: the product has the hazard sheet "%s" for all its variations. Detach it from the product first.', 'tribino' ), $other );
	}

	/**
	 * Values filled in a message ("{code}").
	 *
	 * @param string $text   Message.
	 * @param array  $params Name => value.
	 * @return string Message.
	 */
	public static function fill( string $text, array $params ): string {
		return (string) preg_replace_callback(
			'/\{([a-z]+)\}/',
			static function ( $m ) use ( $params ) {
				return isset( $params[ $m[1] ] ) ? (string) $params[ $m[1] ] : $m[0];
			},
			$text
		);
	}
}
