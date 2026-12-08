<?php
/**
 * Hazard block on the product page and compact line in the cart (T331).
 *
 * @package Cfb\Emballage
 */

namespace Cfb\Emballage\Clp;

/**
 * Classic themes: after the product summary, under the description tabs
 * (`woocommerce_after_single_product_summary`, priority 11). Block themes: after the
 * "Product details" block. A variable product shows one block per hazard sheet and nominal
 * quantity of its variations, each saying which variations it is for; the choice of a variation
 * leaves only its own (script), and without script all stay readable. Language: that of the
 * delivery country of the customer (Article 17(2)), else the store's.
 */
final class Storefront {

	/** Variations read for one product page. */
	const MAX_VARIATIONS = 100;

	/**
	 * Prefix.
	 *
	 * @var string
	 */
	private $prefix;

	/**
	 * Sheets.
	 *
	 * @var SheetStore
	 */
	private $store;

	/**
	 * Tables.
	 *
	 * @var ClpData
	 */
	private $data;

	/**
	 * Languages of the CLP rule: country => array( 'languages', 'choice' ).
	 *
	 * @var array
	 */
	private $by_country;

	/**
	 * Address of the SVG files.
	 *
	 * @var string
	 */
	private $assets;

	/**
	 * Titles of the block by language (rule texts `clp-bloc-danger`).
	 *
	 * @var array
	 */
	private $titles;

	/**
	 * Countries of the product safety rule (GPSR Article 19: the 27 member states).
	 *
	 * @var string[]
	 */
	private $gpsr_countries;

	/**
	 * Titles of the product safety block by language (rule texts `gpsr-bloc`).
	 *
	 * @var array
	 */
	private $gpsr_titles;

	/**
	 * Products already rendered in this request (the block shows once per product).
	 *
	 * @var array
	 */
	private $done = array();

	/**
	 * Storefront of a plugin.
	 *
	 * @param string     $prefix Prefix.
	 * @param SheetStore $store  Sheets.
	 * @param ClpData    $data   Tables.
	 * @param array      $bundle Rule bundle.
	 * @param string     $assets Address of the SVG files.
	 */
	public function __construct( string $prefix, SheetStore $store, ClpData $data, array $bundle, string $assets ) {
		$this->prefix         = $prefix;
		$this->store          = $store;
		$this->data           = $data;
		$this->assets         = $assets;
		$this->by_country     = self::byCountry( $bundle );
		$this->titles         = (array) ( $bundle['texts']['clp-bloc-danger'] ?? array() );
		$this->gpsr_countries = self::gpsrCountries( $bundle );
		$this->gpsr_titles    = (array) ( $bundle['texts']['gpsr-bloc'] ?? array() );
	}

	/**
	 * Countries of the rule that displays the product safety block (text `gpsr-bloc`).
	 *
	 * @param array $bundle Bundle.
	 * @return string[] ISO codes.
	 */
	public static function gpsrCountries( array $bundle ): array {
		foreach ( (array) ( $bundle['rules'] ?? array() ) as $rule ) {
			if ( 'gpsr-bloc' === ( $rule['display']['textRef'] ?? '' ) ) {
				return array_values( array_map( 'strtoupper', (array) ( $rule['countries'] ?? array() ) ) );
			}
		}
		return array();
	}

	/**
	 * Whether the product safety block alone shows: GPSR block on, customer in a country of the rule.
	 *
	 * @param array    $settings  Settings.
	 * @param string   $country   Delivery country, '' when unknown.
	 * @param string[] $countries Countries of the rule.
	 * @return bool
	 */
	public static function showsGpsrAlone( array $settings, string $country, array $countries ): bool {
		return ! empty( $settings['gpsr']['enabled'] ) && '' !== $country && in_array( strtoupper( $country ), $countries, true );
	}

	/**
	 * Title of the product safety block in a language, else in English.
	 *
	 * @param array  $titles Language => title (rule texts).
	 * @param string $lang   Language.
	 * @return array Array( 'text', 'lang' ).
	 */
	public static function gpsrTitle( array $titles, string $lang ): array {
		if ( '' !== (string) ( $titles[ $lang ] ?? '' ) ) {
			return array(
				'text' => (string) $titles[ $lang ],
				'lang' => $lang,
			);
		}
		return array(
			'text' => (string) ( $titles['en'] ?? 'Product safety information' ),
			'lang' => 'en',
		);
	}

	/**
	 * Languages by country of the rule that displays the hazard block.
	 *
	 * @param array $bundle Bundle.
	 * @return array Country => array( 'languages', 'choice' ).
	 */
	public static function byCountry( array $bundle ): array {
		foreach ( (array) ( $bundle['rules'] ?? array() ) as $rule ) {
			if ( 'clp-bloc-danger' === ( $rule['display']['textRef'] ?? '' ) && is_array( $rule['display']['languages']['byCountry'] ?? null ) ) {
				return $rule['display']['languages']['byCountry'];
			}
		}
		return array();
	}

	/**
	 * Hooks.
	 */
	public function register(): void {
		add_action( 'woocommerce_after_single_product_summary', array( $this, 'renderClassic' ), 11 );
		add_filter( 'render_block_woocommerce/product-details', array( $this, 'afterDetailsBlock' ), 10, 3 );
		add_action( 'woocommerce_before_cart', array( $this, 'renderCartLine' ) );
		add_filter( 'render_block_woocommerce/cart', array( $this, 'beforeCartBlock' ), 10, 3 );
		add_action( 'wp_enqueue_scripts', array( $this, 'enqueue' ) );
	}

	/**
	 * Language of the store (two letters).
	 *
	 * @return string Language.
	 */
	private static function shopLang(): string {
		return strtolower( substr( (string) get_locale(), 0, 2 ) );
	}

	/**
	 * Delivery country of the customer, else the country of the store.
	 *
	 * @return string ISO code.
	 */
	private static function country(): string {
		$customer = function_exists( 'WC' ) && WC()->customer ? WC()->customer : null;
		$country  = $customer ? (string) $customer->get_shipping_country() : '';
		if ( '' === $country && $customer ) {
			$country = (string) $customer->get_billing_country();
		}
		if ( '' === $country && function_exists( 'wc_get_base_location' ) ) {
			$country = (string) ( wc_get_base_location()['country'] ?? '' );
		}
		return $country;
	}

	/**
	 * Validated sheet of a product or variation, null.
	 *
	 * @param \WC_Product $product Product.
	 * @return array|null Sheet of SheetStore::get().
	 */
	private function sheetOf( $product ): ?array {
		$id    = SheetStore::sheetOf( $product );
		$sheet = $id > 0 ? $this->store->get( $id ) : null;
		return null !== $sheet && 'publish' === $sheet['status'] && is_array( $sheet['sheet'] ) ? $sheet : null;
	}

	/**
	 * Stored nominal quantity.
	 *
	 * @param \WC_Product $product Product.
	 * @return string Quantity.
	 */
	private static function nominal( $product ): string {
		return trim( (string) \Cfb\Emballage\Woo\CartInput::decodeAttribute( $product->get_meta( \Cfb\Emballage\Admin\AttributeSchema::metaKey( AttachPlan::NOMINAL ), true, 'edit' ) ) );
	}

	/**
	 * Groups of a product: one per sheet and nominal quantity.
	 *
	 * @param \WC_Product $product Product.
	 * @return array List of array( 'sheet', 'nominal', 'ids' => variation ids, 'names' ).
	 */
	public function groups( $product ): array {
		$own = $this->sheetOf( $product );
		if ( ! $product->is_type( 'variable' ) ) {
			return null === $own ? array() : array(
				array(
					'sheet'   => $own,
					'nominal' => self::nominal( $product ),
					'ids'     => array(),
					'names'   => array(),
				),
			);
		}
		$groups = array();
		foreach ( array_slice( $product->get_children(), 0, self::MAX_VARIATIONS ) as $vid ) {
			$v = wc_get_product( $vid );
			if ( ! $v ) {
				continue;
			}
			$sheet = $own ?? $this->sheetOf( $v );
			if ( null === $sheet ) {
				continue;
			}
			$nominal = self::nominal( $v );
			$nominal = '' !== $nominal ? $nominal : self::nominal( $product );
			$key     = $sheet['id'] . '|' . $nominal;
			if ( ! isset( $groups[ $key ] ) ) {
				$groups[ $key ] = array(
					'sheet'   => $sheet,
					'nominal' => $nominal,
					'ids'     => array(),
					'names'   => array(),
				);
			}
			$groups[ $key ]['ids'][]   = (int) $vid;
			$groups[ $key ]['names'][] = wc_get_formatted_variation( $v, true, false, false );
		}
		if ( array() === $groups && null !== $own ) {
			$groups[] = array(
				'sheet'   => $own,
				'nominal' => self::nominal( $product ),
				'ids'     => array(),
				'names'   => array(),
			);
		}
		return array_values( $groups );
	}

	/**
	 * Blocks of a product: one hazard block per sheet; without a sheet, the product safety
	 * block alone (customers in the EU, GPSR block on); else ''.
	 *
	 * @param \WC_Product $product Product.
	 * @return string HTML.
	 */
	public function html( $product ): string {
		if ( ! $product instanceof \WC_Product || isset( $this->done[ $product->get_id() ] ) ) {
			return '';
		}
		$this->done[ $product->get_id() ] = true;
		$groups                           = $this->groups( $product );
		$settings                         = Settings::load( $this->prefix );
		if ( array() === $groups ) {
			if ( ! self::showsGpsrAlone( $settings, self::country(), $this->gpsr_countries ) ) {
				return '';
			}
			$lang = in_array( self::shopLang(), $this->data->languages(), true ) ? self::shopLang() : 'en';
			return HazardBlock::gpsr( str_replace( '_', '-', $this->prefix ) . '-gpsr-' . $product->get_id(), $lang, self::gpsrTitle( $this->gpsr_titles, $lang ), $settings, $this->data );
		}
		$langs   = HazardBlock::languagesFor( self::country(), $this->by_country, $settings, self::shopLang(), $this->data->languages() );
		$title   = '' !== (string) $settings['title'] ? (string) $settings['title'] : (string) ( $this->titles[ $langs['shown'] ] ?? __( 'Hazard information', 'tribino' ) );
		$several = count( $groups ) > 1;
		$out     = '';
		foreach ( $groups as $n => $g ) {
			$id   = str_replace( '_', '-', $this->prefix ) . '-hazard-' . $product->get_id() . ( $several ? '-' . $n : '' );
			$out .= HazardBlock::html(
				$id,
				$g['sheet']['sheet'],
				$langs,
				array(
					'nominal'    => $g['nominal'],
					'sdsUrl'     => $this->store->sdsUrl( $g['sheet'] ),
					'supplier'   => SheetForm::supplierLine( (array) $g['sheet']['state'] ),
					'names'      => SheetForm::identifiers( (array) $g['sheet']['state'] ),
					'title'      => $title,
					'assets'     => $this->assets,
					'for'        => $several ? implode( ', ', $g['names'] ) : null,
					'variations' => $several ? implode( ' ', $g['ids'] ) : null,
				),
				$settings,
				$this->data
			);
		}
		return $out;
	}

	/**
	 * Classic themes.
	 */
	public function renderClassic(): void {
		global $product;
		echo $this->html( $product ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- HazardBlock escapes every value.
	}

	/**
	 * Block themes: after the "Product details" block.
	 *
	 * @param string    $content Block HTML.
	 * @param array     $parsed  Parsed block.
	 * @param \WP_Block $block   Block.
	 * @return string HTML.
	 */
	public function afterDetailsBlock( $content, $parsed, $block ) { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundBeforeLastUsed -- signature of render_block.
		$post_id = is_object( $block ) && isset( $block->context['postId'] ) ? (int) $block->context['postId'] : (int) get_the_ID();
		return $content . $this->html( wc_get_product( $post_id ) );
	}

	/**
	 * Products of the cart that carry a hazard sheet (their own or their product's).
	 *
	 * @return array Product id => array( 'name', 'url' ).
	 */
	private function hazardousInCart(): array {
		$out  = array();
		$cart = function_exists( 'WC' ) && WC()->cart ? WC()->cart->get_cart() : array();
		foreach ( $cart as $item ) {
			$p = $item['data'] ?? null;
			if ( ! $p instanceof \WC_Product ) {
				continue;
			}
			$parent = $p->get_parent_id() ? wc_get_product( $p->get_parent_id() ) : null;
			if ( null !== $this->sheetOf( $p ) || ( $parent && null !== $this->sheetOf( $parent ) ) ) {
				$out[ $p->get_id() ] = array(
					'name' => $p->get_name(),
					'url'  => $p->get_permalink(),
				);
			}
		}
		return $out;
	}

	/**
	 * Compact line of the cart, '' when off or when no product needs it.
	 *
	 * @return string HTML.
	 */
	public function cartLine(): string {
		if ( empty( Settings::load( $this->prefix )['cartLine'] ) ) {
			return '';
		}
		$items = $this->hazardousInCart();
		if ( array() === $items ) {
			return '';
		}
		$lang  = in_array( self::shopLang(), $this->data->languages(), true ) ? self::shopLang() : 'en';
		$id    = str_replace( '_', '-', $this->prefix ) . '-cart-hazard';
		$title = $this->data->ui( $lang, 'cart_title' );
		$hint  = $this->data->ui( $lang, 'cart_hint' );
		$links = array();
		foreach ( $items as $pid => $i ) {
			$links[] = '<a href="' . esc_url( $i['url'] ) . '" id="' . esc_attr( $id . '-' . $pid ) . '">' . esc_html( $i['name'] ) . '</a>';
		}
		return '<p class="cfb-clp-cart" id="' . esc_attr( $id ) . '" role="note"><strong id="' . esc_attr( $id . '-title' ) . '"' . ( $title['lang'] !== $lang ? ' lang="' . esc_attr( $title['lang'] ) . '"' : '' ) . '>' . esc_html( $title['text'] ) . '</strong> ' . implode( ', ', $links ) . ' <span id="' . esc_attr( $id . '-hint' ) . '"' . ( $hint['lang'] !== $lang ? ' lang="' . esc_attr( $hint['lang'] ) . '"' : '' ) . '>(' . esc_html( $hint['text'] ) . ')</span></p>';
	}

	/**
	 * Classic cart.
	 */
	public function renderCartLine(): void {
		echo $this->cartLine(); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped in cartLine().
	}

	/**
	 * Cart block: the line before it.
	 *
	 * @param string $content Block HTML.
	 * @return string HTML.
	 */
	public function beforeCartBlock( $content ) {
		return $this->cartLine() . $content;
	}

	/**
	 * Style, and the script that keeps the block of the chosen variation.
	 */
	public function enqueue(): void {
		$product = function_exists( 'is_product' ) && is_product();
		$cart    = function_exists( 'is_cart' ) && is_cart();
		if ( ! $product && ! $cart ) {
			return;
		}
		$handle = str_replace( '_', '-', $this->prefix ) . '-hazard';
		wp_register_style( $handle, false, array(), '1' );
		wp_enqueue_style( $handle );
		wp_add_inline_style( $handle, HazardBlock::css() );
		if ( $product ) {
			wp_register_script( $handle, '', array( 'jquery' ), '1', true );
			wp_enqueue_script( $handle );
			wp_add_inline_script( $handle, self::script() );
		}
	}

	/**
	 * Variation chosen: only its block; choice cleared: all of them.
	 *
	 * @return string JavaScript.
	 */
	public static function script(): string {
		return '(function($){function all(){return document.querySelectorAll(".cfb-clp[data-cfb-variations]");}'
			. '$(document).on("found_variation","form.variations_form",function(e,v){all().forEach(function(b){b.hidden=(" "+b.getAttribute("data-cfb-variations")+" ").indexOf(" "+v.variation_id+" ")<0;});});'
			. '$(document).on("reset_data","form.variations_form",function(){all().forEach(function(b){b.hidden=false;});});})(jQuery);';
	}
}
