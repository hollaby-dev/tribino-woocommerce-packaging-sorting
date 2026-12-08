<?php
/**
 * Validation form of a hazard sheet (T330).
 *
 * @package Cfb\Emballage
 */

namespace Cfb\Emballage\Clp;

/**
 * Every value proposed from the SDS is shown with the line of the SDS it was read from, a box
 * "Correct" and an editable field; the official text of each code is shown next to it, in the
 * language of the store, to compare with the SDS. The same fields serve the manual entry. Every
 * element has an id; without JavaScript everything works.
 */
final class SheetFormView {

	/**
	 * Id base of the screen.
	 *
	 * @var string
	 */
	private $id;

	/**
	 * Tables.
	 *
	 * @var ClpData
	 */
	private $data;

	/**
	 * Language of the official texts shown.
	 *
	 * @var string
	 */
	private $lang;

	/**
	 * Address of the pictogram SVG files (ends with a slash).
	 *
	 * @var string
	 */
	private $assets;

	/**
	 * View of a screen.
	 *
	 * @param string  $id     Id base.
	 * @param ClpData $data   Tables.
	 * @param string  $lang   Language of the official texts.
	 * @param string  $assets Address of the SVG files.
	 */
	public function __construct( string $id, ClpData $data, string $lang, string $assets ) {
		$this->id     = $id;
		$this->data   = $data;
		$this->lang   = $lang;
		$this->assets = $assets;
	}

	/**
	 * The form.
	 *
	 * @param array      $sheet Sheet of SheetStore::get().
	 * @param array      $state Form state.
	 * @param array|null $check Result of SheetForm::check() after a refused save, or null.
	 * @param string     $nonce Hidden nonce field (HTML of wp_nonce_field).
	 * @param array      $shop  Supplier of the settings: array( 'line' => one line or '', 'url' => settings ).
	 */
	public function render( array $sheet, array $state, ?array $check, string $nonce, array $shop = array() ): void {
		$id     = $this->id;
		$issues = null !== $check ? $check['issues'] : array();
		echo '<form method="post" class="cfb-sheet-form" id="' . esc_attr( $id . '-form' ) . '" novalidate>';
		echo $nonce; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- output of wp_nonce_field().
		echo '<input type="hidden" name="sheet" id="' . esc_attr( $id . '-form-sheet' ) . '" value="' . esc_attr( (string) $sheet['id'] ) . '">';
		if ( null !== $check && ! $check['ok'] ) {
			echo '<div class="notice notice-error inline" id="' . esc_attr( $id . '-form-errors' ) . '" role="alert" tabindex="-1"><p id="' . esc_attr( $id . '-form-errors-text' ) . '">' . esc_html(
				sprintf(
					/* translators: %s: number of values. */
					_n( 'Not saved: %s value needs your attention (marked in red below).', 'Not saved: %s values need your attention (marked in red below).', $check['count'], 'tribino' ),
					number_format_i18n( $check['count'] )
				)
			) . '</p></div>';
		}

		// Name.
		echo '<div class="cfb-box" id="' . esc_attr( $id . '-name-box' ) . '">';
		echo '<p id="' . esc_attr( $id . '-name-row' ) . '"><label class="cfb-label" for="' . esc_attr( $id . '-name' ) . '" id="' . esc_attr( $id . '-name-label' ) . '">' . esc_html__( 'Name of the hazard sheet', 'tribino' ) . '</label>';
		echo '<input type="text" class="regular-text" name="name" id="' . esc_attr( $id . '-name' ) . '" value="' . esc_attr( $state['name'] ) . '" maxlength="' . esc_attr( (string) SheetForm::MAX_NAME ) . '" required aria-describedby="' . esc_attr( $id . '-name-help' ) . '"></p>';
		echo '<p class="description" id="' . esc_attr( $id . '-name-help' ) . '">' . esc_html__( 'For your lists only, such as the product or the fragrance.', 'tribino' ) . '</p>';
		$this->issues( $issues['name'] ?? array(), $id . '-name' );
		echo '</div>';

		$this->signal( $state, $issues['fields']['signal'] ?? array() );
		$this->pictograms( $state, $issues['fields']['pictograms'] ?? array() );
		$titles = array(
			'h'   => __( 'Hazard statements (H)', 'tribino' ),
			'euh' => __( 'Supplemental statements (EUH)', 'tribino' ),
			'p'   => __( 'Precautionary statements (P)', 'tribino' ),
		);
		foreach ( SheetForm::FAMILIES as $fam ) {
			$this->family( $fam, $titles[ $fam ], $state, $issues );
		}
		$this->fillIns( $state, $issues['fill'] ?? array() );
		$this->identifiers( $state, $issues['identifiers'] ?? array() );

		// UFI, version and date of the SDS.
		echo '<fieldset class="cfb-box" id="' . esc_attr( $id . '-sds' ) . '"><legend class="cfb-legend" id="' . esc_attr( $id . '-sds-legend' ) . '">' . esc_html__( 'UFI and safety data sheet', 'tribino' ) . '</legend>';
		$labels = array(
			'ufi'     => array( __( 'UFI', 'tribino' ), __( 'Unique formula identifier, if the SDS or the label has one: UFI: XXXX-XXXX-XXXX-XXXX.', 'tribino' ) ),
			'version' => array( __( 'SDS version', 'tribino' ), __( 'To know later if your supplier sent a newer SDS.', 'tribino' ) ),
			'date'    => array( __( 'SDS date', 'tribino' ), __( 'Revision date printed on the SDS.', 'tribino' ) ),
		);
		foreach ( $labels as $key => $l ) {
			$this->scalar( $key, $l[0], $l[1], $state['fields'][ $key ], $issues['fields'][ $key ] ?? array() );
		}
		if ( $sheet['attachment'] > 0 ) {
			echo '<p id="' . esc_attr( $id . '-link-row' ) . '"><label id="' . esc_attr( $id . '-link-label' ) . '"><input type="checkbox" name="link_sds" value="1" id="' . esc_attr( $id . '-link' ) . '"' . checked( ! empty( $state['linkSds'] ), true, false ) . '> ' . esc_html__( 'Show a link to this safety data sheet on the product page', 'tribino' ) . '</label></p>';
		}
		echo '</fieldset>';

		$this->supplier( $state, $issues['supplier'] ?? array(), $shop );

		$this->issues( $issues['general'] ?? array(), $id . '-general' );
		echo '<p class="submit cfb-actions" id="' . esc_attr( $id . '-actions' ) . '">';
		echo '<button type="submit" class="button button-primary" name="cfb_do" value="save" id="' . esc_attr( $id . '-save' ) . '">' . esc_html__( 'Save the hazard sheet', 'tribino' ) . '</button> ';
		if ( 'draft' === $sheet['status'] ) {
			echo '<button type="submit" class="button" name="cfb_do" value="discard" id="' . esc_attr( $id . '-discard' ) . '" formnovalidate>' . esc_html__( 'Discard this sheet', 'tribino' ) . '</button>';
		}
		echo '</p>';
		echo '<p class="description" id="' . esc_attr( $id . '-save-help' ) . '">' . esc_html__( 'Nothing is shown to customers before you save, and only on the products you then choose.', 'tribino' ) . '</p>';
		echo '</form>';
	}

	/**
	 * Supplier shown on the label: that of the settings, or one of this sheet (A3-clp.md 4). The
	 * fields show when the box is ticked (CSS :has; without it they stay visible and are ignored
	 * while the box is not ticked).
	 *
	 * @param array $state  State.
	 * @param array $issues Issues by field (name, address, phone).
	 * @param array $shop   Supplier of the settings: array( 'line', 'url' ).
	 */
	private function supplier( array $state, array $issues, array $shop ): void {
		$id   = $this->id . '-supplier';
		$sup  = array_merge( SheetForm::noSupplier(), (array) ( $state['supplier'] ?? array() ) );
		$line = (string) ( $shop['line'] ?? '' );
		echo '<fieldset class="cfb-box cfb-supplier" id="' . esc_attr( $id ) . '"><legend class="cfb-legend" id="' . esc_attr( $id . '-legend' ) . '">' . esc_html__( 'Supplier on the label', 'tribino' ) . '</legend>';
		echo '<p id="' . esc_attr( $id . '-shop' ) . '">';
		if ( '' !== $line ) {
			/* translators: %s: supplier of the settings (name, address, telephone). */
			echo esc_html( sprintf( __( 'Supplier of your store (settings): %s', 'tribino' ), $line ) );
		} else {
			echo esc_html__( 'Your store has no supplier in the settings yet.', 'tribino' );
		}
		if ( '' !== (string) ( $shop['url'] ?? '' ) ) {
			echo ' <a href="' . esc_url( (string) $shop['url'] ) . '" id="' . esc_attr( $id . '-settings' ) . '">' . esc_html__( 'Open the settings', 'tribino' ) . '</a>';
		}
		echo '</p>';
		echo '<p id="' . esc_attr( $id . '-own-row' ) . '"><label id="' . esc_attr( $id . '-own-label' ) . '"><input type="checkbox" name="supplier[own]" value="1" id="' . esc_attr( $id . '-own' ) . '" aria-describedby="' . esc_attr( $id . '-own-help' ) . '"' . checked( ! empty( $sup['own'] ), true, false ) . '> ' . esc_html__( 'This hazard sheet has another supplier', 'tribino' ) . '</label></p>';
		echo '<p class="description" id="' . esc_attr( $id . '-own-help' ) . '">' . esc_html__( 'For example a product you resell under the name of its maker: the label then shows the supplier of the safety data sheet (section 1.3), not your store.', 'tribino' ) . '</p>';
		echo '<div class="cfb-supplier-fields" id="' . esc_attr( $id . '-fields' ) . '">';
		$fields = array(
			'name'    => __( 'Name', 'tribino' ),
			'address' => __( 'Address', 'tribino' ),
			'phone'   => __( 'Telephone', 'tribino' ),
		);
		foreach ( $fields as $key => $label ) {
			$fid  = $id . '-' . $key;
			$bad  = array() !== (array) ( $issues[ $key ] ?? array() );
			$attr = ' name="' . esc_attr( 'supplier[' . $key . ']' ) . '" id="' . esc_attr( $fid ) . '" maxlength="' . esc_attr( (string) SheetForm::MAX_SUPPLIER ) . '"' . ( $bad ? ' aria-invalid="true" aria-describedby="' . esc_attr( $fid . '-issue-0' ) . '"' : '' );
			echo '<div class="cfb-field" id="' . esc_attr( $fid . '-box' ) . '"><p id="' . esc_attr( $fid . '-row' ) . '"><label class="cfb-label" for="' . esc_attr( $fid ) . '" id="' . esc_attr( $fid . '-label' ) . '">' . esc_html( $label ) . '</label>';
			if ( 'address' === $key ) {
				echo '<textarea rows="3" class="regular-text"' . $attr . '>' . esc_textarea( (string) $sup['address'] ) . '</textarea>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- attributes escaped above.
			} else {
				echo '<input type="' . ( 'phone' === $key ? 'tel' : 'text' ) . '" class="regular-text"' . $attr . ' value="' . esc_attr( (string) $sup[ $key ] ) . '"' . ( 'phone' === $key ? ' autocomplete="off" placeholder="+49 30 1234567"' : '' ) . '>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- attributes escaped above.
			}
			echo '</p>';
			$this->issues( (array) ( $issues[ $key ] ?? array() ), $fid );
			echo '</div>';
		}
		echo '</div></fieldset>';
	}

	/**
	 * Signal word: three choices, never deduced.
	 *
	 * @param array $state  State.
	 * @param array $issues Issues of the field.
	 */
	private function signal( array $state, array $issues ): void {
		$id = $this->id . '-signal';
		$f  = $state['fields']['signal'];
		echo '<fieldset class="cfb-box" id="' . esc_attr( $id ) . '"><legend class="cfb-legend" id="' . esc_attr( $id . '-legend' ) . '">' . esc_html__( 'Signal word', 'tribino' ) . '</legend>';
		$this->excerpt( $f, $id );
		$choices = array(
			'danger'    => __( 'Danger', 'tribino' ),
			'attention' => __( 'Warning', 'tribino' ),
			'none'      => __( 'No signal word', 'tribino' ),
		);
		echo '<p class="cfb-choices" id="' . esc_attr( $id . '-choices' ) . '">';
		foreach ( $choices as $value => $label ) {
			echo '<label class="cfb-choice" id="' . esc_attr( $id . '-' . $value . '-label' ) . '"><input type="radio" name="f[signal][value]" value="' . esc_attr( $value ) . '" id="' . esc_attr( $id . '-' . $value ) . '"' . checked( $f['value'], $value, false ) . '> ' . esc_html( $label ) . '</label> ';
		}
		echo '</p>';
		if ( null === $f['proposed'] ) {
			echo '<p class="description" id="' . esc_attr( $id . '-help' ) . '">' . esc_html__( 'Not found as text in the SDS: copy it from section 2 (label elements).', 'tribino' ) . '</p>';
		}
		$this->okBox( 'f[signal][ok]', $id, $f );
		$this->issues( $issues, $id );
		echo '</fieldset>';
	}

	/**
	 * Pictograms of Annex V, with their image and official name.
	 *
	 * @param array $state  State.
	 * @param array $issues Issues of the field.
	 */
	private function pictograms( array $state, array $issues ): void {
		$id = $this->id . '-pictograms';
		$f  = $state['fields']['pictograms'];
		echo '<fieldset class="cfb-box" id="' . esc_attr( $id ) . '"><legend class="cfb-legend" id="' . esc_attr( $id . '-legend' ) . '">' . esc_html__( 'Pictograms', 'tribino' ) . '</legend>';
		$this->excerpt( $f, $id );
		if ( null === $f['proposed'] ) {
			echo '<p class="description" id="' . esc_attr( $id . '-help' ) . '">' . esc_html__( 'SDS show pictograms as images: tick those printed in section 2.', 'tribino' ) . '</p>';
		}
		echo '<ul class="cfb-pictos" id="' . esc_attr( $id . '-list' ) . '">';
		foreach ( SheetForm::PICTOGRAMS as $code ) {
			$alt = $this->data->pictogramAlt( $code, $this->lang );
			$cid = $id . '-' . strtolower( $code );
			echo '<li class="cfb-picto" id="' . esc_attr( $cid . '-item' ) . '"><label id="' . esc_attr( $cid . '-label' ) . '"><img src="' . esc_url( $this->assets . strtolower( $code ) . '.svg' ) . '" alt="" width="56" height="56" id="' . esc_attr( $cid . '-image' ) . '"><span id="' . esc_attr( $cid . '-text' ) . '"><input type="checkbox" name="pictograms[]" value="' . esc_attr( $code ) . '" id="' . esc_attr( $cid ) . '"' . checked( in_array( $code, (array) $f['value'], true ), true, false ) . '> ' . esc_html( $code ) . '</span><span class="cfb-picto-name" id="' . esc_attr( $cid . '-name' ) . '">' . esc_html( $alt ) . '</span></label></li>';
		}
		echo '</ul>';
		echo '<p id="' . esc_attr( $id . '-none-row' ) . '"><label id="' . esc_attr( $id . '-none-label' ) . '"><input type="checkbox" name="no_pictogram" value="1" id="' . esc_attr( $id . '-none' ) . '"' . checked( ! empty( $state['noPictogram'] ), true, false ) . '> ' . esc_html__( 'No pictogram on the label', 'tribino' ) . '</label></p>';
		$this->okBox( 'f[pictograms][ok]', $id, $f );
		$this->issues( $issues, $id );
		echo '</fieldset>';
	}

	/**
	 * Codes of one family: rows proposed from the SDS, then a field for the codes typed.
	 *
	 * @param string $fam    `h`, `euh` or `p`.
	 * @param string $title  Title.
	 * @param array  $state  State.
	 * @param array  $issues Issues by place.
	 */
	private function family( string $fam, string $title, array $state, array $issues ): void {
		$id = $this->id . '-' . $fam;
		echo '<fieldset class="cfb-box" id="' . esc_attr( $id ) . '"><legend class="cfb-legend" id="' . esc_attr( $id . '-legend' ) . '">' . esc_html( $title ) . '</legend>';
		$rows = 0;
		foreach ( $state['codes'] as $i => $row ) {
			if ( $fam !== $row['family'] ) {
				continue;
			}
			if ( 0 === $rows ) {
				echo '<ul class="cfb-codes" id="' . esc_attr( $id . '-rows' ) . '">';
			}
			++$rows;
			$rid  = $this->id . '-code-' . $i;
			$code = SheetForm::parseCodes( (string) $row['value'] );
			$text = 1 === count( $code ) ? $this->data->text( $code[0], $this->lang ) : null;
			echo '<li class="cfb-code" id="' . esc_attr( $rid ) . '">';
			echo '<label class="cfb-ok" id="' . esc_attr( $rid . '-ok-label' ) . '"><input type="checkbox" name="' . esc_attr( 'code[' . $i . '][ok]' ) . '" value="1" id="' . esc_attr( $rid . '-ok' ) . '"' . checked( ! empty( $row['ok'] ), true, false ) . '> ' . esc_html__( 'Correct', 'tribino' ) . '</label>';
			echo '<label class="screen-reader-text" for="' . esc_attr( $rid . '-value' ) . '" id="' . esc_attr( $rid . '-value-label' ) . '">' . esc_html( $title ) . '</label>';
			echo '<input type="text" class="cfb-code-input" name="' . esc_attr( 'code[' . $i . '][value]' ) . '" id="' . esc_attr( $rid . '-value' ) . '" value="' . esc_attr( (string) $row['value'] ) . '" aria-describedby="' . esc_attr( $rid . '-text ' . $rid . '-excerpt' ) . '">';
			echo '<span class="cfb-official" id="' . esc_attr( $rid . '-text' ) . '">' . esc_html( null !== $text ? (string) $text['text'] : '' ) . '</span>';
			echo '<span class="cfb-excerpt" id="' . esc_attr( $rid . '-excerpt' ) . '">' . esc_html__( 'In the SDS:', 'tribino' ) . ' <q id="' . esc_attr( $rid . '-excerpt-text' ) . '">' . esc_html( (string) $row['excerpt'] ) . '</q></span>';
			$this->issues( $issues['codes'][ $i ] ?? array(), $rid );
			echo '</li>';
		}
		if ( $rows > 0 ) {
			echo '</ul>';
		}
		$label = $rows > 0 || 'sds' === $state['mode']
			? __( 'Codes of section 2 not found above, if any', 'tribino' )
			: __( 'Codes of section 2', 'tribino' );
		echo '<p id="' . esc_attr( $id . '-extra-row' ) . '"><label class="cfb-label" for="' . esc_attr( $id . '-extra' ) . '" id="' . esc_attr( $id . '-extra-label' ) . '">' . esc_html( $label ) . '</label>';
		echo '<textarea class="large-text cfb-extra" rows="2" name="' . esc_attr( 'extra[' . $fam . ']' ) . '" id="' . esc_attr( $id . '-extra' ) . '" aria-describedby="' . esc_attr( $id . '-extra-help' ) . '">' . esc_textarea( (string) $state['extra'][ $fam ] ) . '</textarea></p>';
		$examples = array(
			'h'   => 'H226 H317',
			'euh' => 'EUH208 EUH066',
			'p'   => 'P210 P302+P352',
		);
		/* translators: %s: example codes. */
		echo '<p class="description" id="' . esc_attr( $id . '-extra-help' ) . '">' . esc_html( sprintf( __( 'Separate the codes with spaces or commas, for example %s.', 'tribino' ), $examples[ $fam ] ) ) . '</p>';
		$this->issues( $issues['extra'][ $fam ] ?? array(), $id . '-extra' );
		echo '</fieldset>';
	}

	/**
	 * Parts of an official text to fill in (EUH208: name of the substance).
	 *
	 * @param array $state  State.
	 * @param array $issues Issues by code.
	 */
	private function fillIns( array $state, array $issues ): void {
		$codes = SheetForm::fillInCodes( $state, $this->data );
		if ( array() === $codes ) {
			return;
		}
		$id = $this->id . '-fill';
		echo '<fieldset class="cfb-box" id="' . esc_attr( $id ) . '"><legend class="cfb-legend" id="' . esc_attr( $id . '-legend' ) . '">' . esc_html__( 'Parts to fill in', 'tribino' ) . '</legend>';
		echo '<p class="description" id="' . esc_attr( $id . '-help' ) . '">' . esc_html__( 'Copy them from the SDS, as on the label.', 'tribino' ) . '</p>';
		foreach ( $codes as $code => $placeholder ) {
			$fid  = $id . '-' . strtolower( (string) preg_replace( '/[^A-Za-z0-9]/', '', (string) $code ) );
			$text = $this->data->text( (string) $code, $this->lang );
			echo '<p id="' . esc_attr( $fid . '-row' ) . '"><label class="cfb-label" for="' . esc_attr( $fid ) . '" id="' . esc_attr( $fid . '-label' ) . '">' . esc_html( $code . ': ' . $placeholder ) . '</label>';
			echo '<input type="text" class="regular-text" name="' . esc_attr( 'fill[' . $code . ']' ) . '" id="' . esc_attr( $fid ) . '" value="' . esc_attr( (string) ( $state['fillIns'][ $code ] ?? '' ) ) . '" maxlength="' . esc_attr( (string) SheetForm::MAX_FILL ) . '" aria-describedby="' . esc_attr( $fid . '-text' ) . '"></p>';
			echo '<p class="description" id="' . esc_attr( $fid . '-text' ) . '">' . esc_html( null !== $text ? (string) $text['text'] : '' ) . '</p>';
			$this->issues( $issues[ $code ] ?? array(), $fid );
		}
		echo '</fieldset>';
	}

	/**
	 * Substances named on the label (CLP Article 18(3)(b), T374): one per line, optional.
	 *
	 * @param array $state  State.
	 * @param array $issues Issues of the field.
	 */
	private function identifiers( array $state, array $issues ): void {
		$id   = $this->id . '-identifiers';
		$bad  = array() !== $issues;
		$desc = $id . '-help' . ( $bad ? ' ' . $id . '-issue-0' : '' );
		echo '<fieldset class="cfb-box" id="' . esc_attr( $id . '-box' ) . '"><legend class="cfb-legend" id="' . esc_attr( $id . '-legend' ) . '">' . esc_html__( 'Substances named on the label', 'tribino' ) . '</legend>';
		echo '<p id="' . esc_attr( $id . '-row' ) . '"><label class="cfb-label" for="' . esc_attr( $id ) . '" id="' . esc_attr( $id . '-label' ) . '">' . esc_html__( 'Substance names, one per line', 'tribino' ) . '</label>';
		echo '<textarea rows="4" class="large-text" name="identifiers" id="' . esc_attr( $id ) . '" maxlength="' . esc_attr( (string) SheetForm::MAX_IDENTIFIERS_TEXT ) . '" aria-describedby="' . esc_attr( $desc ) . '"' . ( $bad ? ' aria-invalid="true"' : '' ) . '>' . esc_textarea( (string) ( $state['identifiers'] ?? '' ) ) . '</textarea></p>';
		echo '<p class="description" id="' . esc_attr( $id . '-help' ) . '">' . esc_html__( 'For a mixture that is acutely toxic, corrosive, sensitising, carcinogenic, mutagenic, toxic for reproduction, toxic to an organ or an aspiration hazard, the label names the substances responsible (CLP Article 18(3)(b)). Copy them from section 2.2 of the SDS, often after "Contains" or "Hazardous components". Leave empty if section 2.2 names none. Your customers see them under the title of the block.', 'tribino' ) . '</p>';
		$this->issues( $issues, $id );
		echo '</fieldset>';
	}

	/**
	 * A text field (UFI, version, date).
	 *
	 * @param string $key    Field.
	 * @param string $label  Label.
	 * @param string $help   Help.
	 * @param array  $f      Field of the state.
	 * @param array  $issues Issues.
	 */
	private function scalar( string $key, string $label, string $help, array $f, array $issues ): void {
		$id = $this->id . '-' . $key;
		echo '<div class="cfb-field" id="' . esc_attr( $id . '-box' ) . '">';
		echo '<p id="' . esc_attr( $id . '-row' ) . '"><label class="cfb-label" for="' . esc_attr( $id ) . '" id="' . esc_attr( $id . '-label' ) . '">' . esc_html( $label ) . '</label>';
		echo '<input type="text" class="regular-text" name="' . esc_attr( 'f[' . $key . '][value]' ) . '" id="' . esc_attr( $id ) . '" value="' . esc_attr( (string) $f['value'] ) . '" maxlength="' . esc_attr( (string) SheetForm::MAX_SHORT ) . '" aria-describedby="' . esc_attr( $id . '-help' ) . '"></p>';
		echo '<p class="description" id="' . esc_attr( $id . '-help' ) . '">' . esc_html( $help ) . '</p>';
		$this->excerpt( $f, $id );
		$this->okBox( 'f[' . $key . '][ok]', $id, $f );
		$this->issues( $issues, $id );
		echo '</div>';
	}

	/**
	 * Line of the SDS a value was read from.
	 *
	 * @param array  $f  Field.
	 * @param string $id Id base.
	 */
	private function excerpt( array $f, string $id ): void {
		if ( null === $f['excerpt'] || '' === $f['excerpt'] ) {
			return;
		}
		echo '<p class="cfb-excerpt" id="' . esc_attr( $id . '-excerpt' ) . '">' . esc_html__( 'In the SDS:', 'tribino' ) . ' <q id="' . esc_attr( $id . '-excerpt-text' ) . '">' . esc_html( (string) $f['excerpt'] ) . '</q></p>';
	}

	/**
	 * Box "Correct" of a value proposed from the SDS.
	 *
	 * @param string $name Field name.
	 * @param string $id   Id base.
	 * @param array  $f    Field.
	 */
	private function okBox( string $name, string $id, array $f ): void {
		if ( null === $f['proposed'] ) {
			return;
		}
		echo '<p id="' . esc_attr( $id . '-ok-row' ) . '"><label class="cfb-ok" id="' . esc_attr( $id . '-ok-label' ) . '"><input type="checkbox" name="' . esc_attr( $name ) . '" value="1" id="' . esc_attr( $id . '-ok' ) . '"' . checked( ! empty( $f['ok'] ), true, false ) . '> ' . esc_html__( 'Correct', 'tribino' ) . '</label></p>';
	}

	/**
	 * Issues of a field: errors in red, warnings in amber, notes in grey.
	 *
	 * @param array  $issues Issues.
	 * @param string $id     Id base.
	 */
	private function issues( array $issues, string $id ): void {
		foreach ( array_values( $issues ) as $n => $issue ) {
			$level = (string) ( $issue['level'] ?? 'error' );
			echo '<p class="' . esc_attr( 'cfb-issue cfb-issue-' . $level ) . '" id="' . esc_attr( $id . '-issue-' . $n ) . '"' . ( 'error' === $level ? ' role="alert"' : '' ) . '>' . esc_html( Messages::issue( $issue ) ) . '</p>';
		}
	}

	/**
	 * Style of the form (scoped to the screen; columns stacked on a phone).
	 *
	 * @param string $id Id of the screen.
	 * @return string CSS.
	 */
	public static function css( string $id ): string {
		$s = '#' . $id;
		return $s . ' .cfb-box{background:#fff;border:1px solid #c3c4c7;padding:8px 16px 12px;margin:0 0 16px;max-width:960px;min-width:0;box-sizing:border-box}'
			. $s . ' .cfb-legend{font-weight:600;font-size:14px;padding:0 4px}'
			. $s . ' .cfb-label{display:block;font-weight:600;margin-bottom:4px}'
			. $s . ' .cfb-codes{margin:0;padding:0;list-style:none}'
			. $s . ' .cfb-code{display:flex;flex-wrap:wrap;gap:4px 12px;align-items:center;padding:8px 0;border-bottom:1px solid #dcdcde;margin:0}'
			. $s . ' .cfb-code-input{width:9em;max-width:100%}'
			. $s . ' .cfb-official{flex:1 1 16em;min-width:0}'
			. $s . ' .cfb-excerpt{flex-basis:100%;color:#50575e;margin:2px 0;overflow-wrap:anywhere}'
			. $s . ' .cfb-ok{font-weight:600;white-space:nowrap}'
			. $s . ' .cfb-issue{flex-basis:100%;margin:4px 0;padding-left:8px;border-left:4px solid #b32d2e;color:#b32d2e;overflow-wrap:anywhere}'
			. $s . ' .cfb-issue-warning{border-color:#996800;color:#6e4e00}'
			. $s . ' .cfb-issue-note{border-color:#8c8f94;color:#50575e}'
			. $s . ' .cfb-pictos{display:flex;flex-wrap:wrap;gap:8px;margin:8px 0;padding:0;list-style:none}'
			. $s . ' .cfb-picto{width:120px;margin:0;text-align:center}'
			. $s . ' .cfb-picto label{display:flex;flex-direction:column;align-items:center;gap:2px;padding:6px;border:1px solid #dcdcde;border-radius:4px;min-height:120px}'
			. $s . ' .cfb-picto-name{font-size:12px;color:#50575e}'
			. $s . ' .cfb-choice{display:inline-block;margin:4px 16px 4px 0}'
			. $s . ' input.regular-text,' . $s . ' textarea{max-width:100%;box-sizing:border-box}'
			. $s . ' .cfb-supplier:has(input[name="supplier[own]"]:not(:checked)) .cfb-supplier-fields{display:none}'
			. '@media screen and (max-width:782px){' . $s . ' .cfb-picto{width:calc(50% - 4px)}' . $s . ' .cfb-box{padding:8px 10px 12px}}';
	}
}
