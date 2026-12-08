<?php
/**
 * "Toy safety (EU)" tab of the product (T206).
 *
 * @package Cfb\Emballage
 */

namespace Cfb\Emballage\Toys;

/**
 * The merchant answers what the packaging says: ages of the user, the warnings of Annex V part B
 * (one box each, with its official wording in the language of the admin), the age set by the
 * manufacturer for chemical toys, the warnings of the toy itself; then, for Regulation (EU)
 * 2025/2509, the date of placing on the market and the digital product passport. A box that
 * Article 11(1) forbids with the answers given is greyed out with its reason as they are typed
 * (script; without it, the save refuses the same way). A save with an error writes nothing,
 * keeps what was typed and says why; warnings and notes stay under the fields. A preview shows
 * the block as customers of the store's country see it.
 */
final class ProductTab {

	/**
	 * Prefix.
	 *
	 * @var string
	 */
	private $prefix;

	/**
	 * Wording, or the error that kept it from being read.
	 *
	 * @var ToyData|null
	 */
	private $data;

	/**
	 * Storefront (preview, regime).
	 *
	 * @var Storefront|null
	 */
	private $storefront;

	/**
	 * Bundle.
	 *
	 * @var array
	 */
	private $bundle;

	/**
	 * Address of the pictogram.
	 *
	 * @var string
	 */
	private $picto;

	/**
	 * Tab of the plugin.
	 *
	 * @param string       $prefix Prefix.
	 * @param ToyData|null $data   Wording, null when it could not be read.
	 * @param array        $bundle Bundle.
	 * @param string       $picto  Address of the pictogram.
	 */
	public function __construct( string $prefix, ?ToyData $data, array $bundle, string $picto ) {
		$this->prefix     = $prefix;
		$this->data       = $data;
		$this->bundle     = $bundle;
		$this->picto      = $picto;
		$this->storefront = null !== $data ? new Storefront( $prefix, $data, $bundle, $picto ) : null;
	}

	/**
	 * Hooks.
	 */
	public function register(): void {
		add_filter( 'woocommerce_product_data_tabs', array( $this, 'tab' ) );
		add_action( 'woocommerce_product_data_panels', array( $this, 'render' ) );
		add_action( 'woocommerce_admin_process_product_object', array( $this, 'save' ) );
	}

	/**
	 * Tab.
	 *
	 * @param array $tabs Tabs.
	 * @return array Tabs.
	 */
	public function tab( $tabs ) {
		$tabs[ $this->prefix ] = array(
			'label'    => __( 'Toy safety (EU)', 'tribino' ),
			'target'   => $this->prefix . '_panel',
			'class'    => array(),
			'priority' => 75,
		);
		return $tabs;
	}

	/**
	 * Answers of the form: ages in months (a number of years times 12), known warning codes,
	 * texts trimmed. A number that is not whole stays as typed, for the check to name it.
	 *
	 * @param array  $post   Request (unslashed).
	 * @param string $p      Prefix of the field names.
	 * @param array  $codes  Known codes.
	 * @return array Toy, plus `typed` (the raw answers, to show them again).
	 */
	public static function fromPost( array $post, string $p, array $codes ): array {
		$text  = static function ( $v ): string {
			return is_scalar( $v ) ? trim( (string) preg_replace( '/[ \t]+/u', ' ', str_replace( "\r", '', (string) $v ) ) ) : '';
		};
		$num   = static function ( string $v ) {
			if ( '' === $v ) {
				return null;
			}
			$v = str_replace( ',', '.', $v );
			if ( ! is_numeric( $v ) ) {
				return $v;
			}
			$f = (float) $v;
			return floor( $f ) === $f ? (int) $f : $f;
		};
		$typed = array(
			'toy'      => ! empty( $post[ $p . '_toy' ] ),
			'min'      => $text( $post[ $p . '_min' ] ?? '' ),
			'min_unit' => 'years' === ( $post[ $p . '_min_unit' ] ?? '' ) ? 'years' : 'months',
			'max'      => $text( $post[ $p . '_max' ] ?? '' ),
			'max_unit' => 'years' === ( $post[ $p . '_max_unit' ] ?? '' ) ? 'years' : 'months',
			'warnings' => array_values( array_intersect( $codes, array_map( 'strval', (array) ( $post[ $p . '_w' ] ?? array() ) ) ) ),
			'chem'     => $text( $post[ $p . '_chem' ] ?? '' ),
			'other'    => function_exists( 'mb_substr' ) ? mb_substr( $text( $post[ $p . '_other' ] ?? '' ), 0, 1000, 'UTF-8' ) : substr( $text( $post[ $p . '_other' ] ?? '' ), 0, 1000 ),
			'placed'   => $text( $post[ $p . '_placed' ] ?? '' ),
			'carrier'  => $text( $post[ $p . '_carrier' ] ?? '' ),
			'uid'      => substr( $text( $post[ $p . '_uid' ] ?? '' ), 0, 200 ),
		);
		$age   = static function ( string $v, string $unit ) use ( $num ) {
			$n = $num( $v );
			if ( 'years' === $unit && ( is_int( $n ) || is_float( $n ) ) ) {
				$n = $n * 12;
				$n = is_float( $n ) && floor( $n ) === $n ? (int) $n : $n;
			}
			return $n;
		};
		$min   = $age( $typed['min'], $typed['min_unit'] );
		$max   = $age( $typed['max'], $typed['max_unit'] );
		$chem  = $num( $typed['chem'] );
		return array(
			'toy'                 => $typed['toy'],
			'warnings'            => $typed['warnings'],
			'minAgeMonths'        => $min,
			'maxAgeMonths'        => $max,
			'chemicalMinAgeYears' => $chem,
			'otherWarnings'       => '' !== $typed['other'] ? $typed['other'] : null,
			'placedOnMarket'      => '' !== $typed['placed'] ? $typed['placed'] : null,
			'dataCarrier'         => '' !== $typed['carrier'] ? $typed['carrier'] : null,
			'uniqueId'            => '' !== $typed['uid'] ? $typed['uid'] : null,
			'typed'               => $typed,
		);
	}

	/**
	 * Answers of a stored toy, as the form shows them (years for a whole number of years).
	 *
	 * @param array $toy Toy.
	 * @return array Typed answers.
	 */
	public static function typedOf( array $toy ): array {
		$age                    = static function ( $m ): array {
			if ( ! is_int( $m ) ) {
				return array( null === $m ? '' : (string) $m, 'months' );
			}
			return $m >= 12 && 0 === $m % 12 ? array( (string) intdiv( $m, 12 ), 'years' ) : array( (string) $m, 'months' );
		};
		list( $min, $min_unit ) = $age( $toy['minAgeMonths'] );
		list( $max, $max_unit ) = $age( $toy['maxAgeMonths'] );
		return array(
			'toy'      => $toy['toy'],
			'min'      => $min,
			'min_unit' => $min_unit,
			'max'      => $max,
			'max_unit' => $max_unit,
			'warnings' => $toy['warnings'],
			'chem'     => null === $toy['chemicalMinAgeYears'] ? '' : (string) $toy['chemicalMinAgeYears'],
			'other'    => (string) $toy['otherWarnings'],
			'placed'   => (string) $toy['placedOnMarket'],
			'carrier'  => (string) $toy['dataCarrier'],
			'uid'      => (string) $toy['uniqueId'],
		);
	}

	/**
	 * Every issue of a toy: checks of the directive, then those of the regulation.
	 *
	 * @param array       $toy             Toy.
	 * @param array       $controls        Controls.
	 * @param string      $today           YYYY-MM-DD.
	 * @param string|null $regulation_date First day of the regulation.
	 * @return array Array( 'errors', 'warnings', 'notes', 'passport' => the form shows the passport ).
	 */
	public static function check( array $toy, array $controls, string $today, ?string $regulation_date ): array {
		if ( empty( $toy['toy'] ) ) {
			return array(
				'errors'   => array(),
				'warnings' => array(),
				'notes'    => array(),
				'passport' => false,
			);
		}
		$from     = ToyValidator::passportUiFrom( $regulation_date );
		$passport = ( null !== $from && $today >= $from ) || null !== ( $toy['dataCarrier'] ?? null ) || null !== ( $toy['uniqueId'] ?? null ) || null !== ( $toy['placedOnMarket'] ?? null );
		$v        = ToyValidator::validate( $toy, $controls );
		$placed   = is_string( $toy['placedOnMarket'] ?? null ) ? $toy['placedOnMarket'] : null;
		$r        = ToyValidator::recordIssues( $toy, ToyValidator::regime( $placed, $today, $regulation_date ), $passport, $regulation_date );
		return array(
			'errors'   => array_merge( $v['errors'], $r['errors'] ),
			'warnings' => array_merge( $v['warnings'], $r['warnings'] ),
			'notes'    => $v['notes'],
			'passport' => $passport,
		);
	}

	/**
	 * Key of the form kept after a refused save (per user and product, 10 minutes).
	 *
	 * @param int $product_id Product.
	 * @return string Transient key.
	 */
	private function draftKey( int $product_id ): string {
		return $this->prefix . '_draft_' . get_current_user_id() . '_' . $product_id;
	}

	/**
	 * Language of the admin for the official wordings (that of the directive, else English).
	 *
	 * @return string Language.
	 */
	private function adminLang(): string {
		$lang = strtolower( substr( (string) ( function_exists( 'get_user_locale' ) ? get_user_locale() : get_locale() ), 0, 2 ) );
		return null !== $this->data && in_array( $lang, $this->data->languages( ToyData::DIRECTIVE ), true ) ? $lang : 'en';
	}

	/**
	 * Panel.
	 */
	public function render(): void {
		global $product_object;
		$product = $product_object instanceof \WC_Product ? $product_object : null;
		$p       = $this->prefix;
		echo '<div id="' . esc_attr( $p . '_panel' ) . '" class="panel woocommerce_options_panel hidden cfb-toy-tab">';
		if ( null === $this->data ) {
			echo '<p class="cfb-toy-tab__error" id="' . esc_attr( $p . '_panel_error' ) . '" role="alert">' . esc_html__( 'The plugin could not read the official toy warnings, so none can be set for now. Reinstall the plugin; if it happens again, contact support.', 'tribino' ) . '</p></div>';
			return;
		}
		$stored = $product ? ToyStore::read( $product ) : ToyStore::shape( array() );
		$typed  = self::typedOf( $stored );
		$draft  = $product ? get_transient( $this->draftKey( $product->get_id() ) ) : false;
		if ( is_array( $draft ) ) {
			delete_transient( $this->draftKey( $product->get_id() ) );
			$typed = array_merge( $typed, $draft );
		}
		$today    = \Cfb\Emballage\Clock::today();
		$reg      = Storefront::regulationDate( $this->bundle );
		$check    = self::check( $stored, $this->data->controls(), $today, $reg );
		$lang     = $this->adminLang();
		$controls = $this->data->controls();

		echo '<p class="cfb-toy-tab__intro" id="' . esc_attr( $p . '_intro' ) . '">' . esc_html__( 'Customers in the EU see the ticked warnings on the product page, before the add to cart button, in the languages of their country and in the official wording of the EU Toy Safety Directive. Copy what the packaging says.', 'tribino' ) . '</p>';
		echo '<p class="cfb-toy-tab__row" id="' . esc_attr( $p . '_toy_row' ) . '"><label id="' . esc_attr( $p . '_toy_label' ) . '"><input type="checkbox" name="' . esc_attr( $p . '_toy' ) . '" id="' . esc_attr( $p . '_toy' ) . '" value="1"' . checked( ! empty( $typed['toy'] ), true, false ) . '> <strong id="' . esc_attr( $p . '_toy_text' ) . '">' . esc_html__( 'This product is a toy (EU Toy Safety Directive)', 'tribino' ) . '</strong></label></p>';

		echo '<input type="hidden" name="' . esc_attr( $p . '_toy_seen' ) . '" id="' . esc_attr( $p . '_toy_seen' ) . '" value="1">';
		echo '<div class="cfb-toy-tab__fields" id="' . esc_attr( $p . '_fields' ) . '">';
		// Ages.
		echo '<fieldset class="cfb-toy-tab__box" id="' . esc_attr( $p . '_ages' ) . '"><legend id="' . esc_attr( $p . '_ages_legend' ) . '">' . esc_html__( 'Age of the user', 'tribino' ) . '</legend>';
		echo '<p class="description" id="' . esc_attr( $p . '_ages_help' ) . '">' . esc_html__( 'As printed on the packaging: at least the minimum or the maximum age.', 'tribino' ) . '</p>';
		$this->ageField( 'min', __( 'From', 'tribino' ), $typed );
		$this->ageField( 'max', __( 'Up to', 'tribino' ), $typed );
		echo '</fieldset>';

		// Warnings of Annex V part B.
		echo '<fieldset class="cfb-toy-tab__box" id="' . esc_attr( $p . '_warnings' ) . '"><legend id="' . esc_attr( $p . '_warnings_legend' ) . '">' . esc_html__( 'Warnings on the packaging', 'tribino' ) . '</legend>';
		echo '<p class="description" id="' . esc_attr( $p . '_warnings_help' ) . '">' . esc_html__( 'Tick those of the packaging. Each one is shown word for word in the language of the customer. A greyed-out box cannot go with the answers above (Article 11(1)).', 'tribino' ) . '</p>';
		echo '<ul class="cfb-toy-tab__list" id="' . esc_attr( $p . '_list' ) . '">';
		foreach ( $this->data->codes() as $code ) {
			$wid = $p . '_w_' . $code;
			echo '<li class="cfb-toy-tab__item" id="' . esc_attr( $wid . '_item' ) . '"><label id="' . esc_attr( $wid . '_label' ) . '"><input type="checkbox" name="' . esc_attr( $p . '_w[]' ) . '" value="' . esc_attr( $code ) . '" id="' . esc_attr( $wid ) . '"' . checked( in_array( $code, (array) $typed['warnings'], true ), true, false ) . '> <span id="' . esc_attr( $wid . '_text' ) . '" lang="' . esc_attr( $lang ) . '">' . esc_html( (string) $this->data->text( $code, $lang, null, ToyData::DIRECTIVE ) ) . '</span></label>';
			echo '<span class="cfb-toy-tab__reason" id="' . esc_attr( $wid . '_reason' ) . '" aria-live="polite"></span>';
			if ( (string) $controls['age_fabricant']['code'] === $code ) {
				echo '<p class="cfb-toy-tab__sub" id="' . esc_attr( $p . '_chem_row' ) . '"><label for="' . esc_attr( $p . '_chem' ) . '" id="' . esc_attr( $p . '_chem_label' ) . '">' . esc_html__( 'Age set by the manufacturer, in years (replaces "..." above)', 'tribino' ) . '</label> <input type="number" min="1" max="18" step="1" class="small-text" name="' . esc_attr( $p . '_chem' ) . '" id="' . esc_attr( $p . '_chem' ) . '" value="' . esc_attr( (string) $typed['chem'] ) . '"></p>';
			}
			echo '</li>';
		}
		echo '</ul>';
		echo '<p class="cfb-toy-tab__row" id="' . esc_attr( $p . '_other_row' ) . '"><label for="' . esc_attr( $p . '_other' ) . '" id="' . esc_attr( $p . '_other_label' ) . '">' . esc_html__( 'Warnings of the toy itself', 'tribino' ) . '</label><textarea rows="2" maxlength="1000" name="' . esc_attr( $p . '_other' ) . '" id="' . esc_attr( $p . '_other' ) . '" aria-describedby="' . esc_attr( $p . '_other_help' ) . '">' . esc_textarea( (string) $typed['other'] ) . '</textarea></p>';
		echo '<p class="description" id="' . esc_attr( $p . '_other_help' ) . '">' . esc_html__( 'For example "Small parts. Choking hazard." Shown as written, under the official warnings.', 'tribino' ) . '</p>';
		echo '</fieldset>';

		// Passport of the regulation.
		$from = null !== $reg ? \Cfb\Emballage\Clock::formatDay( (string) $reg ) : '';
		echo '<details class="cfb-toy-tab__box" id="' . esc_attr( $p . '_passport' ) . '"' . ( $check['passport'] || '' !== $typed['placed'] . $typed['carrier'] . $typed['uid'] ? ' open' : '' ) . '>';
		/* translators: %s: first day of the EU Toy Safety Regulation. */
		echo '<summary id="' . esc_attr( $p . '_passport_summary' ) . '">' . esc_html( sprintf( __( 'Digital product passport (EU Toy Safety Regulation, from %s)', 'tribino' ), $from ) ) . '</summary>';
		echo '<p class="description" id="' . esc_attr( $p . '_passport_help' ) . '">' . esc_html__( 'From that date, customers must also see the passport before buying. A toy placed on the market before keeps the warnings of the directive. The manufacturer gives these values.', 'tribino' ) . '</p>';
		$this->textField( 'placed', __( 'Date placed on the market', 'tribino' ), 'date', (string) $typed['placed'], '' );
		$this->textField( 'carrier', __( 'Link to the passport or its QR code (https)', 'tribino' ), 'url', (string) $typed['carrier'], 'https://' );
		$this->textField( 'uid', __( 'Unique product identifier', 'tribino' ), 'text', (string) $typed['uid'], '' );
		echo '</details>';

		// What is still missing, and the preview.
		$this->issues( $check );
		$this->preview( $stored );
		echo '</div>';
		echo '<script id="' . esc_attr( $p . '_script' ) . '">' . $this->script() . '</script>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- static script, values of wp_json_encode().
		echo '<style id="' . esc_attr( $p . '_style' ) . '">' . self::css( $p ) . '</style>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- static CSS, prefix made of [a-z_].
		echo '</div>';
	}

	/**
	 * An age: number and unit.
	 *
	 * @param string $key   `min` or `max`.
	 * @param string $label Label.
	 * @param array  $typed Answers.
	 */
	private function ageField( string $key, string $label, array $typed ): void {
		$id = $this->prefix . '_' . $key;
		echo '<p class="cfb-toy-tab__age" id="' . esc_attr( $id . '_row' ) . '"><label for="' . esc_attr( $id ) . '" id="' . esc_attr( $id . '_label' ) . '">' . esc_html( $label ) . '</label> ';
		echo '<input type="number" min="0" step="1" class="small-text" name="' . esc_attr( $id ) . '" id="' . esc_attr( $id ) . '" value="' . esc_attr( (string) $typed[ $key ] ) . '"> ';
		echo '<select name="' . esc_attr( $id . '_unit' ) . '" id="' . esc_attr( $id . '_unit' ) . '" aria-label="' . esc_attr__( 'Unit', 'tribino' ) . '">';
		foreach ( array(
			'months' => __( 'months', 'tribino' ),
			'years'  => __( 'years', 'tribino' ),
		) as $value => $text ) {
			echo '<option value="' . esc_attr( $value ) . '" id="' . esc_attr( $id . '_unit_' . $value ) . '"' . selected( $typed[ $key . '_unit' ], $value, false ) . '>' . esc_html( $text ) . '</option>';
		}
		echo '</select></p>';
	}

	/**
	 * A field of the passport.
	 *
	 * @param string $key         Key.
	 * @param string $label       Label.
	 * @param string $type        Input type.
	 * @param string $value       Value.
	 * @param string $placeholder Placeholder.
	 */
	private function textField( string $key, string $label, string $type, string $value, string $placeholder ): void {
		$id = $this->prefix . '_' . $key;
		echo '<p class="cfb-toy-tab__row" id="' . esc_attr( $id . '_row' ) . '"><label for="' . esc_attr( $id ) . '" id="' . esc_attr( $id . '_label' ) . '">' . esc_html( $label ) . '</label><input type="' . esc_attr( $type ) . '" name="' . esc_attr( $id ) . '" id="' . esc_attr( $id ) . '" value="' . esc_attr( $value ) . '"' . ( '' !== $placeholder ? ' placeholder="' . esc_attr( $placeholder ) . '"' : '' ) . ' maxlength="500"></p>';
	}

	/**
	 * Warnings and notes of the saved answers.
	 *
	 * @param array $check Result of check().
	 */
	private function issues( array $check ): void {
		$list = array_merge( $check['warnings'], $check['notes'] );
		if ( array() === $list ) {
			return;
		}
		echo '<ul class="cfb-toy-tab__issues" id="' . esc_attr( $this->prefix . '_issues' ) . '">';
		foreach ( array_values( $list ) as $n => $issue ) {
			echo '<li id="' . esc_attr( $this->prefix . '_issue_' . $n ) . '">' . esc_html( Messages::issue( $issue ) ) . '</li>';
		}
		echo '</ul>';
	}

	/**
	 * The block as customers of the store's country see it (saved answers).
	 *
	 * @param array $toy Saved toy.
	 */
	private function preview( array $toy ): void {
		if ( empty( $toy['toy'] ) || null === $this->storefront || null === $this->data ) {
			return;
		}
		$country = function_exists( 'wc_get_base_location' ) ? (string) ( wc_get_base_location()['country'] ?? '' ) : '';
		$regime  = $this->storefront->regime( $toy );
		$shop    = strtolower( substr( (string) get_locale(), 0, 2 ) );
		$langs   = ToyBlock::languagesFor( $country, Storefront::byCountry( $this->bundle ), $shop, $this->data->languages( $regime ) );
		// The name of the country, as in the WooCommerce settings ("Germany", not "DE").
		$all  = function_exists( 'WC' ) && WC()->countries ? WC()->countries->get_countries() : array();
		$name = isset( $all[ $country ] ) ? html_entity_decode( wp_strip_all_tags( (string) $all[ $country ] ), ENT_QUOTES, 'UTF-8' ) : $country;
		$id   = $this->prefix . '_preview';
		echo '<div class="cfb-toy-tab__box" id="' . esc_attr( $id ) . '">';
		if ( array() === $langs ) {
			/* translators: %s: country of the store. */
			echo '<p id="' . esc_attr( $id . '_outside' ) . '">' . esc_html( sprintf( __( 'Preview: your store country (%s) is outside the EU. Customers see the warnings when they ship to an EU country, in its languages.', 'tribino' ), $name ) ) . '</p>';
			$langs = array( 'en' );
		} else {
			/* translators: %s: country of the store. */
			echo '<p id="' . esc_attr( $id . '_title' ) . '"><strong id="' . esc_attr( $id . '_title_text' ) . '">' . esc_html( sprintf( __( 'What customers in %s see (saved answers)', 'tribino' ), $name ) ) . '</strong></p>';
		}
		$toy['warnings'] = ToyValidator::normalize( $toy, $this->data->controls() )['data']['warnings'];
		echo ToyBlock::html( str_replace( '_', '-', $id ) . '-block', $toy, $langs, $regime, $shop, $this->data, $this->picto ) . '<style id="' . esc_attr( $id . '_style' ) . '">' . ToyBlock::css() . '</style>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- ToyBlock escapes every value; static CSS.
		echo '</div>';
	}

	/**
	 * Saves the answers when they pass the checks; otherwise writes nothing, keeps what was typed
	 * for the form and says why.
	 *
	 * @param \WC_Product $product Product being saved.
	 */
	public function save( $product ): void {
		if ( null === $this->data || $product instanceof \WC_Product_Variation ) {
			return;
		}
		$p = $this->prefix;
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- WooCommerce checks woocommerce_meta_nonce before this hook.
		if ( ! isset( $_POST[ $p . '_toy_seen' ] ) ) {
			return;
		}
		$post  = wp_unslash( $_POST ); // phpcs:ignore WordPress.Security.NonceVerification.Missing, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- nonce checked by WooCommerce; each value is sanitised in fromPost().
		$toy   = self::fromPost( (array) $post, $p, $this->data->codes() );
		$typed = $toy['typed'];
		unset( $toy['typed'] );
		if ( ! $toy['toy'] ) {
			// Not a toy: the answers stay for later, the block goes.
			$product->delete_meta_data( \Cfb\Emballage\Admin\AttributeSchema::metaKey( ToyStore::KEYS['toy'] ) );
			return;
		}
		$check = self::check( $toy, $this->data->controls(), \Cfb\Emballage\Clock::today(), Storefront::regulationDate( $this->bundle ) );
		if ( array() !== $check['errors'] ) {
			set_transient( $this->draftKey( $product->get_id() ), $typed, 10 * MINUTE_IN_SECONDS );
			\Cfb\Emballage\Admin\SaveRefusal::add(
				sprintf(
					/* translators: 1: product name, 2: reasons. */
					__( 'Toy warnings of "%1$s" not saved, the product keeps its previous warnings: %2$s', 'tribino' ),
					$product->get_name(),
					implode( ' ', array_map( array( Messages::class, 'issue' ), $check['errors'] ) )
				)
			);
			return;
		}
		$toy['warnings'] = ToyValidator::normalize( $toy, $this->data->controls() )['data']['warnings'];
		ToyStore::write( $product, $toy );
	}

	/**
	 * Script of the tab: fields shown for a toy only, boxes greyed out with their reason as
	 * the answers change (same checks as ToyValidator::blockedReason).
	 *
	 * @return string JavaScript.
	 */
	private function script(): string {
		$c       = null !== $this->data ? $this->data->controls() : array();
		$reasons = array();
		foreach ( array( 'under_36_months_min_age', 'under_36_months_max_age', 'under_36_months_with_infant_category', 'infant_category_min_age' ) as $code ) {
			$reasons[ $code ] = Messages::issue(
				array(
					'code'   => $code,
					'params' => array(
						'min'    => '{min}',
						'max'    => '{max}',
						'months' => (string) ( $c['moins_de_36_mois']['mois'] ?? 36 ),
					),
				)
			);
		}
		$cfg = array(
			'p'       => $this->prefix,
			'point1'  => array_values( (array) ( $c['moins_de_36_mois']['codes'] ?? array() ) ),
			'months'  => (int) ( $c['moins_de_36_mois']['mois'] ?? 36 ),
			'infant'  => array_values( (array) ( $c['categories_moins_de_36_mois']['codes'] ?? array() ) ),
			'reasons' => $reasons,
		);
		return '(function(c){var g=function(s){return document.getElementById(c.p+s);};'
			. 'function age(k){var v=g("_"+k).value.trim();if(v===""){return null;}var n=Number(v.replace(",","."));if(isNaN(n)){return null;}return g("_"+k+"_unit").value==="years"?n*12:n;}'
			. 'function boxes(){return document.querySelectorAll("#"+c.p+"_list input[type=checkbox]");}'
			. 'function reason(code,min,max,ticked){var has=function(l){return ticked.some(function(w){return l.indexOf(w)>=0;});};'
			. 'if(c.point1.indexOf(code)>=0){if(min!==null&&min<c.months){return "under_36_months_min_age";}if(max!==null&&max<c.months){return "under_36_months_max_age";}if(has(c.infant)){return "under_36_months_with_infant_category";}}'
			. 'if(c.infant.indexOf(code)>=0){if(min!==null&&min>=c.months){return "infant_category_min_age";}if(has(c.point1)){return "under_36_months_with_infant_category";}}return null;}'
			. 'function sync(){var toy=g("_toy").checked;g("_fields").hidden=!toy;var min=age("min"),max=age("max"),ticked=[];boxes().forEach(function(b){if(b.checked){ticked.push(b.value);}});'
			. 'boxes().forEach(function(b){var r=reason(b.value,min,max,ticked.filter(function(w){return w!==b.value;}));var out=document.getElementById(b.id+"_reason");'
			. 'b.disabled=!!r&&!b.checked;b.closest("li").classList.toggle("cfb-toy-tab__item--blocked",!!r);b.closest("li").classList.toggle("cfb-toy-tab__item--conflict",!!r&&b.checked);'
			. 'out.textContent=r?c.reasons[r].replace("{min}",min===null?"":String(min)).replace("{max}",max===null?"":String(max)):"";});}'
			. 'g("_panel").addEventListener("input",sync);g("_panel").addEventListener("change",sync);sync();})(' . wp_json_encode( $cfg ) . ');';
	}

	/**
	 * Style of the tab.
	 *
	 * @param string $p Prefix.
	 * @return string CSS.
	 */
	public static function css( string $p ): string {
		$s = '#' . $p . '_panel';
		return $s . '{padding:0 12px 12px}'
			. $s . ' .cfb-toy-tab__intro{margin:12px 0}'
			. $s . ' .cfb-toy-tab__box{border:1px solid #dcdcde;margin:12px 0;padding:4px 12px 8px;min-width:0}'
			// WooCommerce floats an options panel legend 150px to the left, under the tab list.
			. $s . ' legend,' . $s . ' summary{font-weight:600;padding:0 4px;cursor:default}'
			. $s . ' legend{float:none;width:auto;margin:0}'
			. $s . ' summary{cursor:pointer;padding:6px 0}'
			. $s . ' .cfb-toy-tab__row label,' . $s . ' .cfb-toy-tab__age label{float:none;width:auto;margin:0 8px 0 0;display:inline-block}'
			. $s . ' .cfb-toy-tab__row textarea,' . $s . ' .cfb-toy-tab__row input[type=url],' . $s . ' .cfb-toy-tab__row input[type=text]{display:block;width:100%;max-width:40em;float:none}'
			. $s . ' .cfb-toy-tab__age input,' . $s . ' .cfb-toy-tab__age select{float:none;display:inline-block;vertical-align:middle;margin:0 4px 0 0}'
			. $s . ' .cfb-toy-tab__age input{width:6em}'
			. $s . ' .cfb-toy-tab__age select{min-width:7.5em}'
			. $s . ' .cfb-toy-tab__age label{min-width:4em}'
			. $s . ' .cfb-toy-tab__list{margin:4px 0;padding:0;list-style:none}'
			. $s . ' .cfb-toy-tab__item{margin:0;padding:6px 0;border-bottom:1px solid #f0f0f1}'
			. $s . ' .cfb-toy-tab__item label{float:none;width:auto;margin:0;display:inline}'
			. $s . ' .cfb-toy-tab__item--blocked label{color:#646970}'
			. $s . ' .cfb-toy-tab__reason{display:block;margin:2px 0 0 24px;color:#646970;font-size:12px}'
			. $s . ' .cfb-toy-tab__item--conflict .cfb-toy-tab__reason{color:#b32d2e}'
			. $s . ' .cfb-toy-tab__sub{margin:6px 0 0 24px;padding:0}'
			. $s . ' .cfb-toy-tab__sub label{float:none;width:auto;margin:0 8px 0 0;display:inline}'
			. $s . ' .cfb-toy-tab__issues{margin:12px 0;padding:8px 12px;border-left:4px solid #996800;background:#fcf9e8;list-style:none}'
			. $s . ' .cfb-toy-tab__error{color:#b32d2e;font-weight:600}'
			. $s . ' p.form-field,' . $s . ' p{padding-left:0 !important}';
	}
}
