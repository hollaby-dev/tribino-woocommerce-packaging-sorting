<?php
/**
 * Info-tri block on the product page and parcel line in the cart (T223).
 *
 * @package Cfb\Emballage
 */

namespace Cfb\Emballage\Packaging;

/**
 * Product page: right after the add to cart button, apart from the description and the sales
 * content (PPWR Article 12(5)(b) asks it for the EU label; done the same way for the Info-tri):
 * classic themes in the product summary after the button (`woocommerce_single_product_summary`,
 * priority 31; the button is at 30), block themes after the "Add to Cart" block (never from the
 * summary hook that WooCommerce fires before the excerpt of a block template). Once per product.
 * A variable product whose variations have their own packaging shows one block per packaging with
 * the names of the variations it covers; a script keeps only the chosen variation's.
 *
 * Cart: the shipping packaging picked by the cart weight (weight unit of the store), its Info-tri
 * lines under "Votre colis : <name>", before the cart totals (classic cart) or after the Cart block.
 * The Cart block changes quantities without reloading: the line is also sent with the cart of the
 * Store API (`extensions.<slug>.parcel`, cfb-packaging for Tribino) and a script puts it in place (T347).
 *
 * Country: delivery country of the customer, else billing, else the store's; the rules decide what
 * shows (InfoTri), nothing outside the countries they name.
 */
final class Storefront {

	/**
	 * Prefix.
	 *
	 * @var string
	 */
	private $prefix;

	/**
	 * Wording.
	 *
	 * @var PackagingData
	 */
	private $data;

	/**
	 * Storage.
	 *
	 * @var Store
	 */
	private $store;

	/**
	 * Active rules.
	 *
	 * @var array
	 */
	private $rules;

	/**
	 * Texts of the bundle.
	 *
	 * @var array
	 */
	private $texts;

	/**
	 * Products already shown in this request.
	 *
	 * @var array
	 */
	private $done = array();

	/**
	 * Parcel line already shown.
	 *
	 * @var bool
	 */
	private $parcel_done = false;

	/**
	 * Wrapper of the live parcel line already printed after a Cart block.
	 *
	 * @var bool
	 */
	private $live_done = false;

	/**
	 * Storefront of the plugin.
	 *
	 * @param string        $prefix Prefix.
	 * @param PackagingData $data   Wording.
	 * @param Store         $store  Storage.
	 * @param array         $bundle Rule bundle.
	 */
	public function __construct( string $prefix, PackagingData $data, Store $store, array $bundle ) {
		$this->prefix = $prefix;
		$this->data   = $data;
		$this->store  = $store;
		$this->rules  = InfoTri::activeRules( $bundle );
		$this->texts  = (array) ( $bundle['texts'] ?? array() );
	}

	/**
	 * Hooks.
	 */
	public function register(): void {
		add_action( 'woocommerce_single_product_summary', array( $this, 'renderClassic' ), 31 );
		add_filter( 'render_block_woocommerce/add-to-cart-form', array( $this, 'afterBlock' ), 10, 3 );
		add_filter( 'render_block_woocommerce/add-to-cart-with-options', array( $this, 'afterBlock' ), 10, 3 );
		add_action( 'woocommerce_before_cart_totals', array( $this, 'renderCartLine' ) );
		add_filter( 'render_block_woocommerce/cart', array( $this, 'afterCartBlock' ), 10, 3 );
		if ( function_exists( 'did_action' ) && did_action( 'woocommerce_blocks_loaded' ) ) {
			$this->registerStoreApi();
		} else {
			add_action( 'woocommerce_blocks_loaded', array( $this, 'registerStoreApi' ) );
		}
		add_action( 'wp_enqueue_scripts', array( $this, 'enqueue' ) );
	}

	/**
	 * Delivery country of the customer, else billing country, else the country of the store.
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
	 * Blocks of a product, '' when nothing shows.
	 *
	 * @param \WC_Product|false|null $product Product.
	 * @return string HTML.
	 */
	public function html( $product ): string {
		if ( ! $product instanceof \WC_Product || isset( $this->done[ $product->get_id() ] ) ) {
			return '';
		}
		$this->done[ $product->get_id() ] = true;
		$country                          = self::country();
		$today                            = \Cfb\Emballage\Clock::today();
		$base                             = str_replace( '_', '-', $this->prefix ) . '-' . $product->get_id();
		$groups                           = self::groups( $product );
		$out                              = '';
		foreach ( array_values( $groups ) as $n => $g ) {
			$shown = InfoTri::decide( $this->rules, $g['copy'], $country, $today );
			if ( null === $shown ) {
				continue;
			}
			$label = count( $groups ) > 1 && array() !== $g['names'] ? implode( ', ', $g['names'] ) : '';
			$block = InfoTri::html( $base . ( $n > 0 ? '-' . $n : '' ), $shown, $this->texts, $this->data, $label );
			if ( count( $groups ) > 1 ) {
				$block = '<div class="cfb-packaging-group" id="' . esc_attr( $base . '-group-' . $n ) . '" data-cfb-variations="' . esc_attr( implode( ',', $g['ids'] ) ) . '">' . $block . '</div>';
			}
			$out .= $block;
		}
		return $out;
	}

	/**
	 * Copies of a product, grouped: the product's own, then each different copy of its variations,
	 * with the variations each covers (a variation without its own takes the product's).
	 *
	 * @param \WC_Product $product Product.
	 * @return array List of array( 'copy', 'ids', 'names' ).
	 */
	private static function groups( \WC_Product $product ): array {
		$own    = Store::copyOf( $product->get_id() );
		$groups = array();
		if ( ! $product->is_type( 'variable' ) ) {
			return null === $own ? array() : array(
				array(
					'copy'  => $own,
					'ids'   => array( $product->get_id() ),
					'names' => array(),
				),
			);
		}
		foreach ( $product->get_children() as $vid ) {
			$copy = Store::copyOf( (int) $vid );
			$copy = null !== $copy ? $copy : $own;
			if ( null === $copy ) {
				continue;
			}
			$key = (string) wp_json_encode( $copy );
			if ( ! isset( $groups[ $key ] ) ) {
				$groups[ $key ] = array(
					'copy'  => $copy,
					'ids'   => array(),
					'names' => array(),
				);
			}
			$v                         = wc_get_product( (int) $vid );
			$groups[ $key ]['ids'][]   = (int) $vid;
			$groups[ $key ]['names'][] = $v instanceof \WC_Product_Variation ? wc_get_formatted_variation( $v, true, false, false ) : (string) $vid;
		}
		if ( array() === $groups && null !== $own ) {
			$groups[] = array(
				'copy'  => $own,
				'ids'   => array(),
				'names' => array(),
			);
		}
		return array_values( $groups );
	}

	/**
	 * Classic themes. In a block template, WooCommerce fires `woocommerce_single_product_summary`
	 * itself before the excerpt block, so before the add to cart button (its compatibility layer,
	 * from a `render_block` filter): the block is left to `afterBlock` there (T356).
	 */
	public function renderClassic(): void {
		if ( self::insideBlockTemplate() ) {
			return;
		}
		global $product;
		echo $this->html( $product ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- InfoTri escapes every value.
	}

	/**
	 * True when a classic hook is fired by WooCommerce's compatibility layer of a block template
	 * (inside a `render_block` filter), not by the classic product template.
	 *
	 * @return bool Inside a block template.
	 */
	public static function insideBlockTemplate(): bool {
		return function_exists( 'doing_filter' ) && doing_filter( 'render_block' );
	}

	/**
	 * Block themes: after the "Add to Cart" block.
	 *
	 * @param string    $content Block HTML.
	 * @param array     $parsed  Parsed block.
	 * @param \WP_Block $block   Block.
	 * @return string HTML.
	 */
	public function afterBlock( $content, $parsed, $block ) { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundBeforeLastUsed -- signature of render_block.
		$post_id = is_object( $block ) && isset( $block->context['postId'] ) ? (int) $block->context['postId'] : (int) get_the_ID();
		return $content . $this->html( wc_get_product( $post_id ) );
	}

	/**
	 * Parcel line of the cart, '' when nothing shows.
	 *
	 * @return string HTML.
	 */
	public function cartLine(): string {
		if ( $this->parcel_done ) {
			return '';
		}
		$html              = $this->parcelLine();
		$this->parcel_done = '' !== $html;
		return $html;
	}

	/**
	 * Parcel line of the current cart, '' when nothing shows (page render and Store API).
	 *
	 * @return string HTML.
	 */
	public function parcelLine(): string {
		if ( ! function_exists( 'WC' ) || ! WC()->cart || WC()->cart->is_empty() ) {
			return '';
		}
		$config = $this->store->shipping()['config'];
		if ( null === $config ) {
			return '';
		}
		// Shipped items only, each with its own weight (T350): `get_cart_contents_weight` counts
		// virtual items with a weight and skips shipped items without one.
		$factor = Shipping::factor( (string) get_option( 'woocommerce_weight_unit', 'kg' ) );
		$lines  = array();
		foreach ( WC()->cart->get_cart() as $item ) {
			$product = $item['data'] ?? null;
			if ( ! is_object( $product ) ) {
				continue;
			}
			$weight  = (string) $product->get_weight();
			$lines[] = array(
				'ships'    => (bool) $product->needs_shipping(),
				'grams'    => is_numeric( $weight ) ? (float) $weight * $factor : null,
				'quantity' => (int) ( $item['quantity'] ?? 0 ),
			);
		}
		$weight = Shipping::parcelWeight( $lines );
		if ( ! $weight['ships'] ) {
			return '';
		}
		$box    = Shipping::pick( $config, $weight['grams'] );
		$parcel = InfoTri::parcel( $this->rules, $box, self::country(), \Cfb\Emballage\Clock::today() );
		if ( null === $parcel ) {
			return '';
		}
		return InfoTri::parcelHtml( $this->slug() . '-parcel', $parcel, $this->texts, $this->data );
	}

	/**
	 * Classic cart.
	 */
	public function renderCartLine(): void {
		echo $this->cartLine(); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- InfoTri escapes every value.
	}

	/**
	 * Cart block: after it.
	 *
	 * @param string    $content Block HTML.
	 * @param array     $parsed  Parsed block.
	 * @param \WP_Block $block   Block.
	 * @return string HTML.
	 */
	public function afterCartBlock( $content, $parsed, $block ) { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundAfterLastUsed -- signature of render_block.
		if ( $this->live_done ) {
			return $content;
		}
		$this->live_done = true;
		$slug            = $this->slug();
		wp_register_script( $slug . '-cart', false, array( 'wp-data' ), '1', true );
		wp_enqueue_script( $slug . '-cart' );
		wp_add_inline_script( $slug . '-cart', self::cartScript( $slug, $slug . '-parcel-live' ) );
		return $content . self::liveWrapper( $slug . '-parcel-live', $this->cartLine() );
	}

	/**
	 * Slug of the prefix, for ids, handles and the Store API namespace.
	 *
	 * @return string Slug.
	 */
	private function slug(): string {
		return str_replace( '_', '-', $this->prefix );
	}

	/**
	 * Wrapper of the parcel line after the Cart block, printed even empty: the line can appear later
	 * (first shipped item, delivery country changed in the cart) and is announced politely.
	 *
	 * @param string $id   Id of the wrapper.
	 * @param string $line Parcel line, '' when nothing shows.
	 * @return string HTML.
	 */
	public static function liveWrapper( string $id, string $line ): string {
		return '<div class="cfb-packaging-live" id="' . esc_attr( $id ) . '" aria-live="polite">' . $line . '</div>';
	}

	/**
	 * Store API: the parcel line goes with every cart response, so the Cart block gets it after a
	 * change of quantity, item or address (`woocommerce_blocks_loaded`).
	 */
	public function registerStoreApi(): void {
		if ( ! function_exists( 'woocommerce_store_api_register_endpoint_data' ) ) {
			return;
		}
		woocommerce_store_api_register_endpoint_data( self::storeApiArgs( $this->slug(), array( $this, 'storeApiData' ) ) );
	}

	/**
	 * Data of the cart endpoint.
	 *
	 * @return array{parcel: string}
	 */
	public function storeApiData(): array {
		return array( 'parcel' => $this->parcelLine() );
	}

	/**
	 * Arguments of `woocommerce_store_api_register_endpoint_data` (cart endpoint).
	 *
	 * @param string   $space Namespace of the data in `extensions`.
	 * @param callable $data  Data callback.
	 * @return array Arguments.
	 */
	public static function storeApiArgs( string $space, callable $data ): array {
		return array(
			'endpoint'        => 'cart',
			'namespace'       => $space,
			'data_callback'   => $data,
			'schema_callback' => array( self::class, 'storeApiSchema' ),
			'schema_type'     => ARRAY_A,
		);
	}

	/**
	 * Schema of the data.
	 *
	 * @return array Schema.
	 */
	public static function storeApiSchema(): array {
		return array(
			'parcel' => array(
				'description' => 'Parcel line of the cart (shipping packaging and its Info-tri lines), empty when nothing shows.',
				'type'        => 'string',
				'context'     => array( 'view', 'edit' ),
				'readonly'    => true,
			),
		);
	}

	/**
	 * Puts the parcel line of the Store API cart in place when it changes (quantity, item, address).
	 * The first value is the one the page was rendered with: left as is, nothing announced.
	 *
	 * @param string $space Namespace of the data in `extensions`.
	 * @param string $id    Id of the wrapper.
	 * @return string JavaScript.
	 */
	public static function cartScript( string $space, string $id ): string {
		return '(function(){var w=window.wp,ns=' . wp_json_encode( $space ) . ',id=' . wp_json_encode( $id ) . ',last;'
			. 'if(!w||!w.data||!w.data.subscribe)return;'
			. 'function cur(){try{var s=w.data.select("wc/store/cart"),c=s&&s.getCartData&&s.getCartData(),x=c&&c.extensions&&c.extensions[ns];return x&&typeof x.parcel==="string"?x.parcel:null;}catch(e){return null;}}'
			. 'last=cur();'
			. 'w.data.subscribe(function(){var p=cur(),el;if(p===null||p===last)return;if(last===null){last=p;return;}last=p;el=document.getElementById(id);if(el)el.innerHTML=p;});})();';
	}

	/**
	 * Style (product and cart pages) and the script of the variations (product pages).
	 */
	public function enqueue(): void {
		$product = function_exists( 'is_product' ) && is_product();
		$cart    = function_exists( 'is_cart' ) && is_cart();
		if ( ! $product && ! $cart ) {
			return;
		}
		$handle = str_replace( '_', '-', $this->prefix ) . '-packaging';
		wp_register_style( $handle, false, array(), '1' ); // phpcs:ignore WordPress.WP.EnqueuedResourceParameters.NotInFooter -- inline style only.
		wp_enqueue_style( $handle );
		wp_add_inline_style( $handle, InfoTri::css() );
		if ( $product ) {
			wp_register_script( $handle, false, array(), '1', true );
			wp_enqueue_script( $handle );
			wp_add_inline_script( $handle, self::script() );
		}
	}

	/**
	 * Keeps the block of the chosen variation (WooCommerce variation form events, jQuery when
	 * present); without a choice, all blocks stay with the names of their variations.
	 *
	 * @return string JavaScript.
	 */
	public static function script(): string {
		return '(function(){function show(id){document.querySelectorAll(".cfb-packaging-group").forEach(function(g){g.hidden=!!id&&g.dataset.cfbVariations.split(",").indexOf(String(id))<0;});}'
			. 'if(window.jQuery){window.jQuery(document).on("found_variation",".variations_form",function(e,v){show(v&&v.variation_id);}).on("reset_data",".variations_form",function(){show(null);});}})();';
	}
}
