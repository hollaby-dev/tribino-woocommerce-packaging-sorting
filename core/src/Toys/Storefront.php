<?php
/**
 * Toy safety warnings on the product page (T206).
 *
 * @package Cfb\Emballage
 */

namespace Cfb\Emballage\Toys;

/**
 * Before the add to cart button, as Article 11(2) asks ("clearly visible to the consumer before
 * the purchase"): classic themes in the product summary just before the button
 * (`woocommerce_single_product_summary`, priority 29; the button is at 30); block themes before
 * the "Add to Cart" block. Languages: those of the delivery country of the customer, else of the
 * store's country; outside the countries of the rule (the 27 member states), nothing.
 */
final class Storefront {

	/** Rule of Regulation (EU) 2025/2509: its first day switches the regime. */
	const REGULATION_RULE = 'eu-jouets-reglement-2030';

	/** Text of the block in the rules. */
	const TEXT_REF = 'jouet-bloc-avertissements';

	/**
	 * Prefix.
	 *
	 * @var string
	 */
	private $prefix;

	/**
	 * Wording.
	 *
	 * @var ToyData
	 */
	private $data;

	/**
	 * Languages by country of the rule.
	 *
	 * @var array
	 */
	private $by_country;

	/**
	 * First day of the regulation, null.
	 *
	 * @var string|null
	 */
	private $regulation_date;

	/**
	 * Address of the "under 3" pictogram.
	 *
	 * @var string
	 */
	private $picto;

	/**
	 * Products already shown in this request.
	 *
	 * @var array
	 */
	private $done = array();

	/**
	 * Storefront of the plugin.
	 *
	 * @param string  $prefix Prefix.
	 * @param ToyData $data   Wording.
	 * @param array   $bundle Rule bundle.
	 * @param string  $picto  Address of the pictogram.
	 */
	public function __construct( string $prefix, ToyData $data, array $bundle, string $picto ) {
		$this->prefix          = $prefix;
		$this->data            = $data;
		$this->by_country      = self::byCountry( $bundle );
		$this->regulation_date = self::regulationDate( $bundle );
		$this->picto           = $picto;
	}

	/**
	 * Languages by country of the rules that display the block.
	 *
	 * @param array $bundle Bundle.
	 * @return array Country => array( 'languages', 'choice' ).
	 */
	public static function byCountry( array $bundle ): array {
		foreach ( (array) ( $bundle['rules'] ?? array() ) as $rule ) {
			if ( self::TEXT_REF === ( $rule['display']['textRef'] ?? '' ) && is_array( $rule['display']['languages']['byCountry'] ?? null ) ) {
				return $rule['display']['languages']['byCountry'];
			}
		}
		return array();
	}

	/**
	 * First day of Regulation (EU) 2025/2509 in the rules, null without it.
	 *
	 * @param array $bundle Bundle.
	 * @return string|null YYYY-MM-DD.
	 */
	public static function regulationDate( array $bundle ): ?string {
		foreach ( (array) ( $bundle['rules'] ?? array() ) as $rule ) {
			if ( self::REGULATION_RULE === ( $rule['id'] ?? '' ) && is_string( $rule['validFrom'] ?? null ) ) {
				return $rule['validFrom'];
			}
		}
		return null;
	}

	/**
	 * Hooks.
	 */
	public function register(): void {
		add_action( 'woocommerce_single_product_summary', array( $this, 'renderClassic' ), 29 );
		add_filter( 'render_block_woocommerce/add-to-cart-form', array( $this, 'beforeBlock' ), 10, 3 );
		add_filter( 'render_block_woocommerce/add-to-cart-with-options', array( $this, 'beforeBlock' ), 10, 3 );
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
	 * Regime of today for a toy.
	 *
	 * @param array $toy Toy.
	 * @return string Regime.
	 */
	public function regime( array $toy ): string {
		return ToyValidator::regime( $toy['placedOnMarket'], \Cfb\Emballage\Clock::today(), $this->regulation_date );
	}

	/**
	 * Block of a product, '' when it is not a toy or the customer is outside the EU.
	 *
	 * @param \WC_Product|false|null $product Product.
	 * @return string HTML.
	 */
	public function html( $product ): string {
		if ( ! $product instanceof \WC_Product || isset( $this->done[ $product->get_id() ] ) ) {
			return '';
		}
		$toy = ToyStore::read( $product );
		if ( ! $toy['toy'] ) {
			return '';
		}
		$this->done[ $product->get_id() ] = true;
		$regime                           = $this->regime( $toy );
		$shop                             = self::shopLang();
		$langs                            = ToyBlock::languagesFor( self::country(), $this->by_country, $shop, $this->data->languages( $regime ) );
		if ( array() === $langs ) {
			return '';
		}
		$toy['warnings'] = ToyValidator::normalize( $toy, $this->data->controls() )['data']['warnings'];
		return ToyBlock::html( str_replace( '_', '-', $this->prefix ) . '-' . $product->get_id(), $toy, $langs, $regime, $shop, $this->data, $this->picto );
	}

	/**
	 * Classic themes.
	 */
	public function renderClassic(): void {
		global $product;
		echo $this->html( $product ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- ToyBlock escapes every value.
	}

	/**
	 * Block themes: before the "Add to Cart" block.
	 *
	 * @param string    $content Block HTML.
	 * @param array     $parsed  Parsed block.
	 * @param \WP_Block $block   Block.
	 * @return string HTML.
	 */
	public function beforeBlock( $content, $parsed, $block ) { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundBeforeLastUsed -- signature of render_block.
		$post_id = is_object( $block ) && isset( $block->context['postId'] ) ? (int) $block->context['postId'] : (int) get_the_ID();
		return $this->html( wc_get_product( $post_id ) ) . $content;
	}

	/**
	 * Style, on product pages only.
	 */
	public function enqueue(): void {
		if ( ! function_exists( 'is_product' ) || ! is_product() ) {
			return;
		}
		$handle = str_replace( '_', '-', $this->prefix ) . '-toy';
		wp_register_style( $handle, false, array(), '1' ); // phpcs:ignore WordPress.WP.EnqueuedResourceParameters.NotInFooter -- inline style only.
		wp_enqueue_style( $handle );
		wp_add_inline_style( $handle, ToyBlock::css() );
	}
}
