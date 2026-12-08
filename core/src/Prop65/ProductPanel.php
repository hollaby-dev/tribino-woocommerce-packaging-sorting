<?php
/**
 * "Prop 65" tab of the product screen and column of the product list (docs/03-woocommerce.md
 * 3.13, A2-prop65.md 4 and 6).
 *
 * @package Cfb\Emballage
 */

namespace Cfb\Emballage\Prop65;

use Cfb\Emballage\Admin\AttributeSchema;
use Cfb\Emballage\Woo\CartInput;

/**
 * The merchant answers what the product can expose to (effect, chemicals), what its label says
 * and, for a 25607 category, pastes the text of the manufacturer. The tab shows the exact text
 * the product page will show, or why there is none. A save whose values do not give an exact
 * text writes nothing: the product keeps the warning it had (a product never loses its warning
 * by a typing slip), and the form comes back with what was typed and the reasons.
 *
 * Product level only: a variation shows the warning of its product (CartInput reads the
 * product when the variation has nothing).
 *
 * Chemical names are checked against the OEHHA list embedded in the plugin (OehhaList, T325): a
 * name that is not on the list is refused at save, with the closest names of the list, until the
 * merchant ticks the confirmation that appears under the chemicals. Without a readable list the
 * tab works as before (notice `list_not_checked`).
 */
final class ProductPanel {

	/**
	 * Attributes asked, in the order of the form; the supplier notice date of the rules waits for
	 * the reminders.
	 */
	const ATTRIBUTES = array(
		'prop65_warning',
		'prop65_substances',
		'prop65_cancer_substances',
		'prop65_reproductive_substances',
		'prop65_confirmed_off_list',
		'prop65_label',
		'prop65_variant',
		'prop65_signal_word',
		'prop65_manufacture_date',
		'prop65_category_25607',
		'prop65_free_text',
	);

	/**
	 * Rule bundle, or a callable that returns it.
	 *
	 * @var array|callable
	 */
	private $bundle;

	/**
	 * Prefix of ids and names (`cfb_prop65`).
	 *
	 * @var string
	 */
	private $prefix;

	/**
	 * OEHHA list, a callable that returns it (or null), or null: names not checked.
	 *
	 * @var OehhaList|callable|null
	 */
	private $oehha;

	/**
	 * Panel of one plugin.
	 *
	 * @param array|callable          $bundle Bundle of BundleLoader, or a callable that returns it.
	 * @param string                  $prefix Prefix, `[a-z0-9_]`.
	 * @param OehhaList|callable|null $oehha   OEHHA list, or a callable that returns it or null.
	 */
	public function __construct( $bundle, string $prefix, $oehha = null ) {
		$this->bundle = $bundle;
		$this->prefix = $prefix;
		$this->oehha  = $oehha;
	}

	/**
	 * Type and values of each attribute asked, read in the product data of the rules. Pure.
	 *
	 * @param array $rules Rules of the bundle.
	 * @return array Attribute => array( 'type' => choice|list|date|text, 'values' => string[] ).
	 */
	public static function definitions( array $rules ): array {
		$found = array();
		foreach ( $rules as $r ) {
			foreach ( $r['productData'] ?? array() as $p ) {
				if ( in_array( $p['attribute'], self::ATTRIBUTES, true ) && ! isset( $found[ $p['attribute'] ] ) ) {
					$found[ $p['attribute'] ] = array(
						'type'   => in_array( $p['type'], array( 'choice', 'list', 'date', 'boolean' ), true ) ? $p['type'] : 'text',
						'values' => array_map( 'strval', $p['values'] ?? array() ),
					);
				}
			}
		}
		$out = array();
		foreach ( self::ATTRIBUTES as $a ) {
			if ( isset( $found[ $a ] ) ) {
				$out[ $a ] = $found[ $a ];
			}
		}
		return $out;
	}

	/**
	 * Warning of a product from its attributes, or null when it has no Prop 65 data. Pure.
	 *
	 * @param array          $attributes Engine attribute => value.
	 * @param array          $bundle     Rule bundle.
	 * @param string         $date       Today, YYYY-MM-DD.
	 * @param OehhaList|null $oehha       OEHHA list; null: names not checked (`list_not_checked`).
	 * @return array|null Result of WarningText.
	 */
	public static function status( array $attributes, array $bundle, string $date, ?OehhaList $oehha = null ): ?array {
		$own = array_intersect_key( $attributes, array_flip( self::ATTRIBUTES ) );
		if ( array() === $own ) {
			return null;
		}
		$req = WarningText::requestFromAttributes( $own );
		$ctx = array(
			'rules' => $bundle['rules'] ?? array(),
			'texts' => $bundle['texts'] ?? array(),
			'date'  => $date,
		);
		if ( null !== $oehha ) {
			$ctx['list'] = $oehha->contextFor( WarningText::named( $req ) );
		}
		return WarningText::generate( $req, $ctx );
	}

	/**
	 * Chemicals named in the attributes that are not on the OEHHA list (a CAS number counts as
	 * not on the list: the warning names the chemical). Pure.
	 *
	 * @param array     $attributes Engine attribute => value.
	 * @param OehhaList $oehha       OEHHA list.
	 * @return string[] Names, as typed.
	 */
	public static function offList( array $attributes, OehhaList $oehha ): array {
		$req = WarningText::requestFromAttributes( array_intersect_key( $attributes, array_flip( self::ATTRIBUTES ) ) );
		return array_values(
			array_filter(
				WarningText::named( $req ),
				static function ( $n ) use ( $oehha ) {
					return null === $oehha->find( $n );
				}
			)
		);
	}

	/**
	 * For each name not on the list, the closest names of the list (translated sentences). Pure
	 * outside WordPress gettext.
	 *
	 * @param string[]  $names Names not on the list.
	 * @param OehhaList $oehha  OEHHA list.
	 * @return string[] Sentences.
	 */
	public static function suggestions( array $names, OehhaList $oehha ): array {
		$out = array();
		foreach ( $names as $n ) {
			$close = $oehha->closest( $n );
			$out[] = array() === $close
				/* translators: %s: name typed. */
				? sprintf( __( 'No close name in the list for "%s".', 'tribino' ), $n )
				/* translators: 1: name typed, 2: names of the list. */
				: sprintf( __( 'Closest names in the list for "%1$s": %2$s.', 'tribino' ), $n, implode( '; ', $close ) );
		}
		return $out;
	}

	/**
	 * Information "listed, but not for the effect chosen" (OehhaList::effectMismatch, T388):
	 * names grouped by what the list gives them, then what to do; none when every name fits.
	 * Pure outside WordPress gettext.
	 *
	 * @param array     $attributes Engine attribute => value.
	 * @param OehhaList $oehha       OEHHA list.
	 * @return string[] Sentences.
	 */
	public static function mismatchLines( array $attributes, OehhaList $oehha ): array {
		$names = $oehha->effectMismatch( WarningText::requestFromAttributes( array_intersect_key( $attributes, array_flip( self::ATTRIBUTES ) ) ) );
		if ( array() === $names ) {
			return array();
		}
		$cancer = array();
		$repro  = array();
		foreach ( $names as $n ) {
			$e = $oehha->find( $n );
			if ( null !== $e && OehhaList::isCancer( (array) $e[2] ) ) {
				$cancer[] = $n;
			} else {
				$repro[] = $n;
			}
		}
		$out = array();
		if ( array() !== $repro ) {
			/* translators: %s: chemical names. */
			$out[] = sprintf( __( 'On the OEHHA list for reproductive harm, not for cancer: %s.', 'tribino' ), implode( ', ', $repro ) );
		}
		if ( array() !== $cancer ) {
			/* translators: %s: chemical names. */
			$out[] = sprintf( __( 'On the OEHHA list for cancer, not for reproductive harm: %s.', 'tribino' ), implode( ', ', $cancer ) );
		}
		$out[] = __( 'Check the effect with your supplier: the product page shows the warning as you set it.', 'tribino' );
		return $out;
	}

	/**
	 * Fields with their labels (translated), for the form, the wizard and the schema.
	 *
	 * @param array      $bundle Rule bundle.
	 * @param array|null $only   Attributes to keep, or all.
	 * @return array Key => field of AttributeSchema.
	 */
	public static function fields( array $bundle, ?array $only = null ): array {
		$labels = array(
			'prop65_warning'                 => array( __( 'The product can cause', 'tribino' ), __( 'What the listed chemical is known to cause, as written in the OEHHA list or your supplier notice.', 'tribino' ) ),
			'prop65_substances'              => array( __( 'Chemicals', 'tribino' ), __( 'As named in the OEHHA list. Separate them with a semicolon (;): names such as 1,3-Butadiene have commas.', 'tribino' ) ),
			'prop65_cancer_substances'       => array( __( 'Chemicals that cause cancer', 'tribino' ), __( 'Only when cancer and reproductive harm come from different chemicals. Separate them with a semicolon (;).', 'tribino' ) ),
			'prop65_reproductive_substances' => array( __( 'Chemicals that cause reproductive harm', 'tribino' ), __( 'Only when cancer and reproductive harm come from different chemicals. Separate them with a semicolon (;).', 'tribino' ) ),
			'prop65_confirmed_off_list'      => array( __( 'Keep names that are not on the OEHHA list', 'tribino' ), __( 'Tick only after checking the spelling: for a chemical your supplier names that is not, or not yet, on the list.', 'tribino' ) ),
			'prop65_label'                   => array( __( 'Warning printed on the product label', 'tribino' ), __( 'The warning online follows the label. Not sure: leave it empty and the full warning, the safest, is shown.', 'tribino' ) ),
			'prop65_variant'                 => array( __( 'Wording of the short warning', 'tribino' ), __( 'Both wordings are allowed; use the one on your label.', 'tribino' ) ),
			'prop65_signal_word'             => array( __( 'Signal word', 'tribino' ), __( 'WARNING: by default. The old short warning only allows WARNING:.', 'tribino' ) ),
			'prop65_manufacture_date'        => array(
				__( 'Date made and labeled', 'tribino' ),
				sprintf(
										/* translators: %s: first manufacture date not allowed, from the rules. */
					__( 'Needed for the old short warning: it is only allowed for products made before %s.', 'tribino' ),
					self::oldShortFormEnd( $bundle['rules'] ?? array() )
				),
			),
			'prop65_category_25607'          => array( __( 'Special category', 'tribino' ), __( 'Food, furniture, vehicles and the other categories of 27 CCR 25607 have their own text: the product page shows the text of your manufacturer.', 'tribino' ) ),
			'prop65_free_text'               => array( __( 'Warning text of the manufacturer', 'tribino' ), __( 'For a special category only: the full text, signal word included, exactly as provided.', 'tribino' ) ),
		);
		$out    = array();
		foreach ( self::definitions( $bundle['rules'] ?? array() ) as $key => $d ) {
			if ( null !== $only && ! in_array( $key, $only, true ) ) {
				continue;
			}
			$f = array(
				'type'  => $d['type'],
				'label' => $labels[ $key ][0],
				'help'  => $labels[ $key ][1],
			);
			if ( 'choice' === $d['type'] ) {
				$f['options'] = array();
				foreach ( $d['values'] as $v ) {
					$f['options'][ $v ] = 'prop65_signal_word' === $key ? $v : Messages::value( $v );
				}
			}
			if ( 'text' === $d['type'] ) {
				$f['max'] = 1000;
			}
			$out[ $key ] = $f;
		}
		return $out;
	}

	/**
	 * First manufacture date for which the old short form is refused (check
	 * `court-ancien-transition` of the rules). Pure.
	 *
	 * @param array $rules Rules.
	 * @return string YYYY-MM-DD, or '' when no rule says.
	 */
	public static function oldShortFormEnd( array $rules ): string {
		foreach ( $rules as $r ) {
			foreach ( $r['conditions'] ?? array() as $c ) {
				if ( 'court-ancien-transition' === ( $c['id'] ?? null ) ) {
					foreach ( $c['then'] as $t ) {
						if ( isset( $t['before'] ) ) {
							return (string) $t['before'];
						}
					}
				}
			}
		}
		return '';
	}

	/**
	 * Reasons why values cannot go together (wizard: values of one group), or none.
	 *
	 * @param array $values Attribute => value.
	 * @return string[] Messages.
	 */
	public function reasons( array $values ): array {
		if ( ! isset( $values['prop65_warning'] ) && ! isset( $values['prop65_category_25607'] ) ) {
			return array();
		}
		$oehha = $this->oehha();
		$r     = self::status( $values, $this->bundle(), self::today(), $oehha );
		$out   = null !== $r && 'refused' === $r['status'] ? array_map( array( Messages::class, 'issue' ), $r['refusals'] ) : array();
		// A group has no confirmation: a name not on the list is set product by product.
		$off = null !== $oehha ? self::offList( $values, $oehha ) : array();
		if ( array() !== $off && empty( $values['prop65_confirmed_off_list'] ) ) {
			$out[] = Messages::issue( self::notInList( $off ) );
			$out   = array_merge( $out, self::suggestions( $off, $oehha ) );
			$out[] = __( 'A chemical that is not on the list is set product by product, in its Prop 65 tab.', 'tribino' );
		}
		return $out;
	}

	/**
	 * Notice `not_in_list` for these names.
	 *
	 * @param string[] $names Names.
	 * @return array Issue.
	 */
	private static function notInList( array $names ): array {
		return array(
			'code'   => 'not_in_list',
			'params' => array( 'chemicals' => implode( ', ', $names ) ),
		);
	}

	/**
	 * Hooks the tab, the save and the product list column.
	 */
	public function register(): void {
		add_filter( 'woocommerce_product_data_tabs', array( $this, 'tab' ) );
		add_action( 'woocommerce_product_data_panels', array( $this, 'render' ) );
		add_action( 'woocommerce_admin_process_product_object', array( $this, 'save' ) );
	}

	/**
	 * Bundle of the plugin.
	 *
	 * @return array Bundle.
	 */
	private function bundle(): array {
		if ( is_callable( $this->bundle ) ) {
			$this->bundle = call_user_func( $this->bundle );
		}
		return is_array( $this->bundle ) ? $this->bundle : array();
	}

	/**
	 * OEHHA list of the plugin, or null when it cannot be read.
	 *
	 * @return OehhaList|null List.
	 */
	private function oehha(): ?OehhaList {
		if ( is_callable( $this->oehha ) ) {
			$this->oehha = call_user_func( $this->oehha );
		}
		return $this->oehha instanceof OehhaList ? $this->oehha : null;
	}

	/**
	 * Today in the time zone of the store.
	 *
	 * @return string YYYY-MM-DD.
	 */
	private static function today(): string {
		return \Cfb\Emballage\Clock::today();
	}

	/**
	 * Stored attributes of a product.
	 *
	 * @param \WC_Product $product Product.
	 * @return array Attribute => value.
	 */
	private function stored( $product ): array {
		$out = array();
		foreach ( self::ATTRIBUTES as $a ) {
			$v = CartInput::decodeAttribute( $product->get_meta( AttributeSchema::metaKey( $a ), true, 'edit' ) );
			if ( null !== $v ) {
				$out[ $a ] = $v;
			}
		}
		return $out;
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
	 * Tab "Prop 65".
	 *
	 * @param array $tabs Tabs.
	 * @return array Tabs.
	 */
	public function tab( $tabs ) {
		$tabs[ $this->prefix ] = array(
			'label'    => __( 'Prop 65', 'tribino' ),
			'target'   => $this->prefix . '_panel',
			'class'    => array(),
			'priority' => 75,
		);
		return $tabs;
	}

	/**
	 * Panel: fields, exact text, reasons.
	 */
	public function render(): void {
		global $product_object;
		$product = $product_object instanceof \WC_Product ? $product_object : null;
		$bundle  = $this->bundle();
		$id      = $this->prefix;
		echo '<div id="' . esc_attr( $id . '_panel' ) . '" class="panel woocommerce_options_panel hidden">';
		if ( empty( $bundle['rules'] ) ) {
			echo '<p id="' . esc_attr( $id . '_panel_error' ) . '" role="alert">' . esc_html__( 'The plugin could not read its rules, so no warning can be set for now. Reinstall the plugin; if it happens again, contact support.', 'tribino' ) . '</p></div>';
			return;
		}
		$fields = self::fields( $bundle );
		$values = $product ? $this->stored( $product ) : array();
		$draft  = $product ? get_transient( $this->draftKey( $product->get_id() ) ) : false;
		$typed  = array();
		if ( is_array( $draft ) ) {
			delete_transient( $this->draftKey( $product->get_id() ) );
			$typed = $draft;
		}
		echo '<div class="options_group" id="' . esc_attr( $id . '_fields' ) . '">';
		echo '<p class="form-field" id="' . esc_attr( $id . '_intro' ) . '">' . esc_html__( 'Answer for this product: the plugin writes the exact California warning (27 CCR 25603) and shows it on the product page with the warning symbol. Leave everything empty when the product needs no warning.', 'tribino' ) . '</p>';
		$oehha = $this->oehha();
		foreach ( $fields as $key => $f ) {
			$value = isset( $typed[ $key ] ) ? (string) $typed[ $key ] : AttributeSchema::formText( $values[ $key ] ?? null );
			if ( 'prop65_confirmed_off_list' === $key && ! self::asksConfirmation( $oehha, $values, $typed, $fields ) ) {
				continue;
			}
			$this->field( $key, $f, $value );
		}
		echo '</div>';
		$this->preview( $values, is_array( $draft ), $oehha );
		echo '<script id="' . esc_attr( $id . '_toggle_script' ) . '">' . self::toggleScript( $id ) . '</script>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- static script with an id made of [a-z0-9_].
		echo '</div>';
	}

	/**
	 * Whether the tab shows the confirmation "Keep names that are not on the OEHHA list": only
	 * with a list, when the saved or just typed names have one that is not on it, or when the
	 * confirmation is already given.
	 *
	 * @param OehhaList|null $oehha   OEHHA list.
	 * @param array          $values Stored attributes.
	 * @param array          $typed  Form kept after a refused save (attribute => text).
	 * @param array          $fields Fields of the form.
	 * @return bool Shown.
	 */
	private static function asksConfirmation( ?OehhaList $oehha, array $values, array $typed, array $fields ): bool {
		if ( null === $oehha ) {
			return false;
		}
		if ( ! empty( $values['prop65_confirmed_off_list'] ) || '' !== ( $typed['prop65_confirmed_off_list'] ?? '' ) ) {
			return true;
		}
		$schema = new AttributeSchema( $fields );
		$parsed = array();
		foreach ( $typed as $key => $raw ) {
			$r = isset( $fields[ $key ] ) ? $schema->parse( $key, $raw ) : array( 'ok' => false );
			if ( $r['ok'] && empty( $r['clear'] ) ) {
				$parsed[ $key ] = $r['value'];
			}
		}
		return array() !== self::offList( array() !== $typed ? $parsed : $values, $oehha );
	}

	/**
	 * One field, in the markup of WooCommerce panels, every element with an id.
	 *
	 * @param string $key   Attribute.
	 * @param array  $f     Field.
	 * @param string $value Current text.
	 */
	private function field( string $key, array $f, string $value ): void {
		$id   = $this->prefix . '_' . $key;
		$row  = str_replace( '_', '-', $this->prefix ) . '-row-' . str_replace( '_', '-', $key );
		$help = $id . '_help';
		// Own markup instead of woocommerce_wp_select(): every element needs an id.
		echo '<p class="form-field ' . esc_attr( $row ) . '" id="' . esc_attr( $id . '_row' ) . '">';
		echo '<label for="' . esc_attr( $id ) . '" id="' . esc_attr( $id . '_label' ) . '">' . esc_html( $f['label'] ) . '</label>';
		if ( 'choice' === $f['type'] ) {
			$empty = 'prop65_label' === $key ? __( 'I do not know (full warning)', 'tribino' ) : __( 'Not set', 'tribino' );
			echo '<select class="select short" name="' . esc_attr( $id ) . '" id="' . esc_attr( $id ) . '" aria-describedby="' . esc_attr( $help ) . '">';
			$n = 0;
			foreach ( array( '' => $empty ) + $f['options'] as $option => $label ) {
				echo '<option id="' . esc_attr( $id . '_option_' . $n ) . '" value="' . esc_attr( (string) $option ) . '"' . selected( $value, (string) $option, false ) . '>' . esc_html( $label ) . '</option>';
				++$n;
			}
			echo '</select>';
		} elseif ( 'boolean' === $f['type'] ) {
			echo '<input class="checkbox" type="checkbox" name="' . esc_attr( $id ) . '" id="' . esc_attr( $id ) . '" value="yes"' . checked( '' !== $value, true, false ) . ' aria-describedby="' . esc_attr( $help ) . '">';
		} elseif ( 'text' === $f['type'] ) {
			echo '<textarea class="short" rows="4" name="' . esc_attr( $id ) . '" id="' . esc_attr( $id ) . '" aria-describedby="' . esc_attr( $help ) . '" maxlength="' . esc_attr( (string) ( $f['max'] ?? 1000 ) ) . '">' . esc_textarea( $value ) . '</textarea>';
		} else {
			echo '<input class="short" type="' . esc_attr( 'date' === $f['type'] ? 'date' : 'text' ) . '" name="' . esc_attr( $id ) . '" id="' . esc_attr( $id ) . '" value="' . esc_attr( $value ) . '" placeholder="' . esc_attr( 'list' === $f['type'] ? 'lead; DEHP' : '' ) . '" aria-describedby="' . esc_attr( $help ) . '">';
		}
		echo '<span class="description" id="' . esc_attr( $help ) . '">' . esc_html( $f['help'] ) . '</span>';
		echo '</p>';
	}

	/**
	 * What the product page shows, from the stored values.
	 *
	 * @param array          $values  Stored attributes.
	 * @param bool           $refused A save was just refused.
	 * @param OehhaList|null $oehha    OEHHA list.
	 */
	private function preview( array $values, bool $refused, ?OehhaList $oehha ): void {
		$id = $this->prefix . '_preview';
		echo '<div class="options_group" id="' . esc_attr( $id ) . '" aria-live="polite">';
		echo '<p class="form-field" id="' . esc_attr( $id . '_title' ) . '"><strong id="' . esc_attr( $id . '_title_text' ) . '">' . esc_html__( 'On the product page', 'tribino' ) . '</strong></p>';
		if ( $refused ) {
			echo '<p class="form-field" id="' . esc_attr( $id . '_kept' ) . '">' . esc_html__( 'Your last changes were not saved (see the message at the top). The product still shows:', 'tribino' ) . '</p>';
		}
		$r = self::status( $values, $this->bundle(), self::today(), $oehha );
		if ( null === $r ) {
			echo '<p class="form-field" id="' . esc_attr( $id . '_none' ) . '">' . esc_html__( 'No Prop 65 warning on this product.', 'tribino' ) . '</p>';
			$this->listLine( $id, $oehha );
			echo '</div>';
			return;
		}
		if ( 'ok' === $r['status'] ) {
			echo '<p class="form-field" id="' . esc_attr( $id . '_text' ) . '" role="note">' . WarningSymbol::html( $id . '_symbol', __( 'Warning symbol', 'tribino' ) ) . ' '; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped by WarningSymbol.
			if ( null !== $r['signalWord'] ) {
				echo '<strong id="' . esc_attr( $id . '_signal' ) . '">' . esc_html( $r['signalWord'] ) . '</strong> ' . esc_html( $r['body'] );
			} else {
				echo esc_html( $r['body'] );
			}
			echo '</p>';
		} else {
			echo '<div class="notice notice-warning inline" id="' . esc_attr( $id . '_refused' ) . '"><p id="' . esc_attr( $id . '_refused_text' ) . '">' . esc_html__( 'Nothing is shown: the saved answers do not give an exact warning.', 'tribino' ) . '</p><ul id="' . esc_attr( $id . '_refusals' ) . '">';
			foreach ( $r['refusals'] as $i => $issue ) {
				echo '<li id="' . esc_attr( $id . '_refusal_' . $i ) . '">' . esc_html( Messages::issue( $issue ) ) . '</li>';
			}
			echo '</ul></div>';
		}
		if ( array() !== $r['notices'] ) {
			foreach ( $r['notices'] as $i => $issue ) {
				echo '<p class="form-field description" id="' . esc_attr( $id . '_notice_' . $i ) . '">' . esc_html( Messages::issue( $issue ) ) . '</p>';
			}
		}
		$in_list = array_filter(
			$r['notices'],
			static function ( $n ) {
				return 'not_in_list' === $n['code'];
			}
		);
		if ( null !== $oehha && array() !== $in_list ) {
			foreach ( self::suggestions( self::offList( $values, $oehha ), $oehha ) as $i => $line ) {
				echo '<p class="form-field description" id="' . esc_attr( $id . '_closest_' . $i ) . '">' . esc_html( $line ) . '</p>';
			}
		}
		$mismatch = null !== $oehha ? self::mismatchLines( $values, $oehha ) : array();
		if ( array() !== $mismatch ) {
			// Information, not a refusal: the warning stays as set.
			echo '<div class="notice notice-info inline" id="' . esc_attr( $id . '_mismatch' ) . '">';
			foreach ( $mismatch as $i => $line ) {
				echo '<p id="' . esc_attr( $id . '_mismatch_' . $i ) . '">' . esc_html( $line ) . '</p>';
			}
			echo '</div>';
		}
		$this->listLine( $id, $oehha );
		echo '</div>';
	}

	/**
	 * Which OEHHA list the names are checked against.
	 *
	 * @param string         $id   Id prefix.
	 * @param OehhaList|null $oehha OEHHA list.
	 */
	private function listLine( string $id, ?OehhaList $oehha ): void {
		if ( null === $oehha ) {
			return;
		}
		/* translators: 1: version date of the list, 2: number of chemicals. */
		$text = sprintf( __( 'Chemical names are checked against the OEHHA Proposition 65 list of %1$s (%2$d chemicals).', 'tribino' ), $oehha->version(), count( $oehha->entries() ) );
		echo '<p class="form-field description" id="' . esc_attr( $id . '_list' ) . '">' . esc_html( $text ) . '</p>';
	}

	/**
	 * Shows the chemical fields that match the effect, and the date, wording and text fields only
	 * when they serve. Without JavaScript every field stays visible.
	 *
	 * @param string $id Prefix.
	 * @return string JavaScript.
	 */
	private static function toggleScript( string $id ): string {
		return '(function(){var p=' . wp_json_encode( $id ) . ';function v(k){var e=document.getElementById(p+"_"+k);return e?e.value:"";}'
			. 'function show(k,on){document.querySelectorAll("."+p.replace(/_/g,"-")+"-row-"+k.replace(/_/g,"-")).forEach(function(r){r.style.display=on?"":"none";});}'
			. 'function sync(){var w=v("prop65_warning"),l=v("prop65_label"),c=v("prop65_category_25607"),d=w==="cancer_et_reproduction_distinctes";'
			. 'show("prop65_substances",!d&&!c);show("prop65_cancer_substances",d&&!c);show("prop65_reproductive_substances",d&&!c);'
			. 'show("prop65_variant",l==="court_nouveau"&&!c);show("prop65_manufacture_date",l==="court_ancien"&&!c);show("prop65_free_text",!!c);'
			. 'show("prop65_label",!c);show("prop65_signal_word",!c);}'
			. '["prop65_warning","prop65_label","prop65_category_25607"].forEach(function(k){var e=document.getElementById(p+"_"+k);if(e){e.addEventListener("change",sync);}});sync();})();';
	}

	/**
	 * Saves the answers when they give an exact warning (or are all empty); otherwise writes
	 * nothing, keeps what was typed for the form, and says why.
	 *
	 * @param \WC_Product $product Product being saved.
	 */
	public function save( $product ): void {
		$bundle = $this->bundle();
		if ( empty( $bundle['rules'] ) || $product instanceof \WC_Product_Variation ) {
			return;
		}
		$fields = self::fields( $bundle );
		$schema = new AttributeSchema( $fields );
		$oehha  = $this->oehha();
		$typed  = array();
		$values = array();
		$errors = array();
		foreach ( $fields as $key => $f ) {
			if ( 'prop65_confirmed_off_list' === $key && null === $oehha ) {
				// List unreadable: the confirmation cannot be asked, the stored one is kept.
				$kept = CartInput::decodeAttribute( $product->get_meta( AttributeSchema::metaKey( $key ), true, 'edit' ) );
				if ( true === $kept ) {
					$values[ $key ] = true;
				}
				continue;
			}
			$name = $this->prefix . '_' . $key;
			// phpcs:ignore WordPress.Security.NonceVerification.Missing -- WooCommerce checks woocommerce_meta_nonce before this hook.
			$raw           = isset( $_POST[ $name ] ) && is_string( $_POST[ $name ] ) ? ( 'text' === $f['type'] ? sanitize_textarea_field( wp_unslash( $_POST[ $name ] ) ) : sanitize_text_field( wp_unslash( $_POST[ $name ] ) ) ) : '';
			$typed[ $key ] = $raw;
			$r             = $schema->parse( $key, $raw );
			if ( ! $r['ok'] ) {
				/* translators: %s: field label. */
				$errors[] = sprintf( __( '%s: the value is not valid.', 'tribino' ), $f['label'] );
			} elseif ( ! $r['clear'] ) {
				$values[ $key ] = $r['value'];
			}
		}
		if ( array() === $errors ) {
			$status = self::status( $values, $bundle, self::today(), $oehha );
			if ( null !== $status && 'refused' === $status['status'] ) {
				$errors = array_map( array( Messages::class, 'issue' ), $status['refusals'] );
			}
			// The confirmation goes with names not on the list: none left, none kept.
			$off = null !== $oehha ? self::offList( $values, $oehha ) : null;
			if ( array() === $off ) {
				unset( $values['prop65_confirmed_off_list'] );
			} elseif ( null !== $off && empty( $values['prop65_confirmed_off_list'] ) ) {
				$errors[] = Messages::issue( self::notInList( $off ) );
				$errors   = array_merge( $errors, self::suggestions( $off, $oehha ) );
				$errors[] = sprintf(
					/* translators: %s: label of the confirmation. */
					__( 'To keep a name that is not on the list, tick "%s" in the Prop 65 tab and save again.', 'tribino' ),
					$fields['prop65_confirmed_off_list']['label'] ?? ''
				);
			}
		}
		if ( array() !== $errors ) {
			set_transient( $this->draftKey( $product->get_id() ), $typed, 10 * MINUTE_IN_SECONDS );
			\Cfb\Emballage\Admin\SaveRefusal::add(
				sprintf(
					/* translators: 1: product name, 2: reasons. */
					__( 'Prop 65 warning of "%1$s" not saved, the product keeps its previous warning: %2$s', 'tribino' ),
					$product->get_name(),
					implode( ' ', $errors )
				)
			);
			return;
		}
		foreach ( array_keys( $fields ) as $key ) {
			if ( isset( $values[ $key ] ) ) {
				$product->update_meta_data( AttributeSchema::metaKey( $key ), AttributeSchema::encode( $values[ $key ] ) );
			} else {
				$product->delete_meta_data( AttributeSchema::metaKey( $key ) );
			}
		}
	}




}
