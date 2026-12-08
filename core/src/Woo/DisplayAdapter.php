<?php
/**
 * Product page notice: "zzgl. 0,25 EUR Pfand  EINWEG" next to the price, in classic and
 * block themes (docs/03-woocommerce.md 2.3 and 3.6).
 *
 * @package Cfb\Emballage
 */

namespace Cfb\Emballage\Woo;

use Cfb\Emballage\Engine\Evaluator;
use Cfb\Emballage\Engine\Money;
use Cfb\Emballage\Engine\Render;

/**
 * The notice is the result of the engine on the product alone (quantity 1, same customer
 * country and taxes as the cart), never a second calculation: a fee that the cart would not
 * charge is never announced. Texts come from the rule bundle (`texts`, same templates as the
 * Shopify block), the type mention from the rule (`meta.display.typeMention`, "EINWEG" by
 * law), the information link from `display.infoUrl`.
 *
 * Classic themes: `woocommerce_single_product_summary` after the price (priority 11). Block
 * themes: a block to place in the product template, and an automatic notice after the price
 * block of the product (`render_block_woocommerce/product-price`), hidden by CSS when the
 * merchant has placed the block; the classic hook, which WooCommerce replays in its block
 * templates, is then skipped. Variable products: one notice per variation, swapped on
 * `found_variation`.
 */
final class DisplayAdapter {

	/**
	 * Placement of the engine read here.
	 */
	const PLACEMENT = 'product_page';

	/**
	 * Most variations computed for one product (same cap as the Shopify block).
	 */
	const MAX_VARIATIONS = 100;

	/**
	 * Rule bundle (`rules`, `texts`), or a callable that returns it.
	 *
	 * @var array|callable
	 */
	private $bundle;

	/**
	 * Prefix of ids, block name and variation data (`cfb_consigne`).
	 *
	 * @var string
	 */
	private $prefix;

	/**
	 * Engine input builder.
	 *
	 * @var CartInput
	 */
	private $cart_input;

	/**
	 * Options of the plugin: `lead` (engine attribute whose value opens the text and shows in
	 * bold, the Prop 65 signal word), `symbols` (logo of the effect => callable( string $id ):
	 * string, inline SVG drawn left of the text), `role` (ARIA role of the paragraph, `note`),
	 * `autolink` (true: `www.` addresses of the text become links), `verbatim` (true: characters
	 * that WordPress would typeset are written as entities, so the text stays exact: block themes
	 * pass the page through `wptexturize`, which turned "Cancer -- www" into an em dash).
	 *
	 * @var array
	 */
	private $options;

	/**
	 * Notices already computed in this request, by product id.
	 *
	 * @var array
	 */
	private $cache = array();

	/**
	 * Wires the notice to the bundle of a plugin.
	 *
	 * @param array|callable $bundle     Bundle of BundleLoader, or a callable that returns it.
	 * @param string         $prefix     Prefix, `[a-z0-9_]`.
	 * @param CartInput|null $cart_input Engine input builder.
	 * @param array          $options    See $options.
	 */
	public function __construct( $bundle, string $prefix, ?CartInput $cart_input = null, array $options = array() ) {
		$this->bundle     = $bundle;
		$this->prefix     = $prefix;
		$this->cart_input = $cart_input ?? new CartInput();
		$this->options    = $options;
	}

	/**
	 * Hooks the notice into the product page.
	 */
	public function register(): void {
		add_action( 'woocommerce_single_product_summary', array( $this, 'renderClassic' ), 11 );
		add_filter( 'render_block_woocommerce/product-price', array( $this, 'afterPriceBlock' ), 10, 3 );
		add_filter( 'woocommerce_available_variation', array( $this, 'variationData' ), 10, 3 );
		add_action( 'init', array( $this, 'registerBlock' ) );
		add_action( 'wp_enqueue_scripts', array( $this, 'enqueue' ) );
	}

	/**
	 * Name of the block of the plugin.
	 *
	 * @return string `cfb/<prefix>-notice`.
	 */
	public function blockName(): string {
		return 'cfb/' . str_replace( '_', '-', $this->prefix ) . '-notice';
	}

	/**
	 * Key of the notice in the variation data.
	 *
	 * @return string Key.
	 */
	private function dataKey(): string {
		return $this->prefix . '_notice';
	}

	/**
	 * Notices of the effects of one product line. Pure.
	 *
	 * One notice per rule with a `product_page` display for the variant. A rule with a fee
	 * is shown only when the fee is charged on the line, with the amount of the rule (legal
	 * gross amount: `netOfTax.grossCents` in a net-price store). Template placeholders:
	 * `{montant}`, `{prix_hors_consigne}`, `{prix_avec_consigne}`, and the data of the effect.
	 * Language: the languages of the effect (`all`: each one, `one`: the store language if
	 * listed), else the store language, else English, else the first text.
	 *
	 * @param array  $effects Effects of `Evaluator::evaluate`.
	 * @param string $line_id Line of the product.
	 * @param array  $rules   CompiledRule list.
	 * @param array  $texts   Text ref => language => template.
	 * @param array  $ctx     Array( 'language' => 'de', 'priceCents' => int,
	 *                        'money' => callable( int $minor, string $currency ): string ).
	 * @return array List of array( 'ruleId', 'text', 'mention', 'mentionSize', 'infoUrl', 'amountCents', 'currency' ).
	 */
	public static function notices( array $effects, string $line_id, array $rules, array $texts, array $ctx ): array {
		$by_id = array();
		foreach ( $rules as $r ) {
			$by_id[ $r['id'] ] = $r;
		}
		$amounts = array();
		$variant = null;
		foreach ( $effects as $e ) {
			if ( 'fee' === $e['kind'] && ( $e['lineId'] ?? null ) === $line_id ) {
				$gross                   = isset( $e['netOfTax'] ) ? $e['netOfTax']['grossCents'] : Money::multiplyMinor( $e['unitAmountCents'], $e['quantity'] );
				$prev                    = $amounts[ $e['ruleId'] ] ?? array( 0, $e['currency'] );
				$amounts[ $e['ruleId'] ] = array( Money::sumMinor( array( $prev[0], $gross ) ), $e['currency'] );
			}
		}
		$money    = $ctx['money'] ?? static function ( int $minor, string $currency ): string {
			return Money::formatMinor( $minor ) . ' ' . $currency;
		};
		$language = (string) ( $ctx['language'] ?? 'en' );
		$out      = array();
		$seen     = array();
		foreach ( $effects as $e ) {
			if ( 'display' !== $e['kind'] || self::PLACEMENT !== $e['placement'] || isset( $seen[ $e['ruleId'] ] ) ) {
				continue;
			}
			$rule = $by_id[ $e['ruleId'] ] ?? array();
			if ( ! empty( $rule['fee'] ) && ! isset( $amounts[ $e['ruleId'] ] ) ) {
				continue;
			}
			$seen[ $e['ruleId'] ] = true;
			$data                 = $e['data'] ?? array();
			$amount               = $amounts[ $e['ruleId'] ] ?? null;
			if ( $amount ) {
				$price                      = (int) ( $ctx['priceCents'] ?? 0 );
				$data['montant']            = $money( $amount[0], $amount[1] );
				$data['prix_hors_consigne'] = $money( $price, $amount[1] );
				$data['prix_avec_consigne'] = $money( Money::sumMinor( array( $price, $amount[0] ) ), $amount[1] );
			}
			$templates = $texts[ $e['textRef'] ] ?? array();
			$parts     = array();
			foreach ( self::languages( $e, $templates, $language ) as $l ) {
				$parts[] = Render::renderText( (string) $templates[ $l ], $data, $l );
			}
			if ( array() === $parts ) {
				continue;
			}
			$mention = $rule['meta']['display']['typeMention'] ?? null;
			$text    = implode( ' / ', $parts );
			$lead    = isset( $ctx['lead'], $data[ $ctx['lead'] ] ) && is_string( $data[ $ctx['lead'] ] ) ? $data[ $ctx['lead'] ] : '';
			$out[]   = array(
				'ruleId'      => $e['ruleId'],
				'text'        => $text,
				'lead'        => '' !== $lead && 0 === strpos( $text, $lead . ' ' ) ? $lead : '',
				'logo'        => (string) ( $e['logo'] ?? '' ),
				'mention'     => is_array( $mention ) ? (string) ( $mention['text'] ?? '' ) : '',
				'mentionSize' => is_array( $mention ) ? (string) ( $mention['size'] ?? '' ) : '',
				'infoUrl'     => (string) ( $rule['display']['infoUrl'] ?? '' ),
				'amountCents' => $amount ? $amount[0] : null,
				'currency'    => $amount ? $amount[1] : null,
			);
		}
		return $out;
	}

	/**
	 * Languages to render for a display effect.
	 *
	 * @param array  $e         Display effect.
	 * @param array  $templates Language => template.
	 * @param string $language  Store language.
	 * @return string[] Languages with a template.
	 */
	private static function languages( array $e, array $templates, string $language ): array {
		$asked = $e['languages'] ?? null;
		if ( is_array( $asked ) && array() !== $asked ) {
			$have = array_values(
				array_filter(
					$asked,
					static function ( $l ) use ( $templates ) {
						return isset( $templates[ $l ] );
					}
				)
			);
			if ( 'one' === ( $e['languageChoice'] ?? 'all' ) ) {
				return in_array( $language, $have, true ) ? array( $language ) : array_slice( $have, 0, 1 );
			}
			if ( array() !== $have ) {
				return $have;
			}
		}
		foreach ( array( $language, 'en' ) as $l ) {
			if ( isset( $templates[ $l ] ) ) {
				return array( $l );
			}
		}
		$first = array_key_first( $templates );
		return null === $first ? array() : array( (string) $first );
	}

	/**
	 * HTML of the notices inside the paragraph (spans, escaped). Pure.
	 *
	 * @param array  $notices    Notices.
	 * @param string $dom_id     Id of the paragraph.
	 * @param string $info_label Label of the information link.
	 * @param array  $options    `symbols`, `autolink` and `verbatim` of $options.
	 * @return string HTML.
	 */
	public static function innerHtml( array $notices, string $dom_id, string $info_label, array $options = array() ): string {
		$html = array();
		foreach ( $notices as $i => $n ) {
			$item   = $dom_id . '-item-' . $i;
			$h      = '<span id="' . self::attr( $item ) . '" class="cfb-notice__item" data-cfb-rule="' . self::attr( $n['ruleId'] ) . '">';
			$symbol = $options['symbols'][ $n['logo'] ?? '' ] ?? null;
			if ( is_callable( $symbol ) ) {
				$h .= call_user_func( $symbol, $item . '-logo' );
			}
			$lead = (string) ( $n['lead'] ?? '' );
			$body = '' !== $lead ? (string) substr( $n['text'], strlen( $lead ) + 1 ) : $n['text'];
			$h   .= '<span id="' . self::attr( $item . '-text' ) . '" class="cfb-notice__amount">';
			if ( '' !== $lead ) {
				$h .= '<strong id="' . self::attr( $item . '-lead' ) . '" class="cfb-notice__lead">' . self::text( $lead, ! empty( $options['verbatim'] ) ) . '</strong> ';
			}
			$h .= ! empty( $options['autolink'] ) ? self::linked( $body, $item, ! empty( $options['verbatim'] ) ) : self::text( $body, ! empty( $options['verbatim'] ) );
			$h .= '</span>';
			if ( '' !== $n['mention'] ) {
				$h .= ' <span id="' . self::attr( $item . '-mention' ) . '" class="cfb-notice__mention" data-cfb-size="' . self::attr( 'au_moins_prix' === $n['mentionSize'] ? 'price' : 'text' ) . '">' . self::text( $n['mention'] ) . '</span>';
			}
			if ( '' !== $n['infoUrl'] ) {
				$h .= ' <a id="' . self::attr( $item . '-info' ) . '" class="cfb-notice__info" href="' . self::attr( $n['infoUrl'] ) . '" target="_blank" rel="noopener">' . self::text( $info_label ) . '</a>';
			}
			$html[] = $h . '</span>';
		}
		return implode( '<br>', $html );
	}

	/**
	 * Escaped text whose `www.` addresses are links (opened in a new tab). Pure.
	 *
	 * @param string $text     Text.
	 * @param string $item     Id of the item.
	 * @param bool   $verbatim Protect the text from typesetting.
	 * @return string HTML.
	 */
	private static function linked( string $text, string $item, bool $verbatim ): string {
		$parts = preg_split( '/\b(www\.[a-z0-9-]+(?:\.[a-z0-9-]+)*\.[a-z]{2,})\b/i', $text, -1, PREG_SPLIT_DELIM_CAPTURE );
		$out   = '';
		foreach ( (array) $parts as $k => $part ) {
			$out .= 1 === $k % 2
				? '<a id="' . self::attr( $item . '-link-' . intdiv( $k, 2 ) ) . '" class="cfb-notice__link" href="' . self::attr( 'https://' . strtolower( $part ) . '/' ) . '" target="_blank" rel="noopener">' . self::text( $part, $verbatim ) . '</a>'
				: self::text( $part, $verbatim );
		}
		return $out;
	}

	/**
	 * Escaped attribute value, without WordPress (PHPUnit).
	 *
	 * @param string $value Value.
	 * @return string Escaped.
	 */
	private static function attr( string $value ): string {
		return htmlspecialchars( $value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8' );
	}

	/**
	 * Escaped text, without WordPress (PHPUnit).
	 *
	 * @param string $value    Text.
	 * @param bool   $verbatim Also write as entities what `wptexturize` would change: hyphens,
	 *                         quotes, backticks, runs of dots, (c) (r) (tm), x between digits.
	 * @return string Escaped.
	 */
	private static function text( string $value, bool $verbatim = false ): string {
		$s = htmlspecialchars( $value, ENT_NOQUOTES | ENT_SUBSTITUTE, 'UTF-8' );
		if ( ! $verbatim ) {
			return $s;
		}
		$s = str_replace( array( '-', "'", '"', '`' ), array( '&#45;', '&#39;', '&quot;', '&#96;' ), $s );
		$s = (string) preg_replace( '/\.(?=\.)/', '&#46;', $s );
		$s = (string) preg_replace( '/\((?=(?:c|r|tm)\))/i', '&#40;', $s );
		return (string) preg_replace( '/(?<=\d)x(?=\d)/', '&#120;', $s );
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
	 * Notices of products, by product id (one engine run for all of them).
	 *
	 * @param \WC_Product[] $products Products or variations.
	 * @return array Product id => notices.
	 */
	public function noticesFor( array $products ): array {
		$todo = array();
		foreach ( $products as $p ) {
			if ( ! isset( $this->cache[ $p->get_id() ] ) ) {
				$todo[] = $p;
			}
		}
		$bundle = $this->bundle();
		if ( array() !== $todo && ! empty( $bundle['rules'] ) ) {
			$built   = $this->cart_input->forProducts( $todo );
			$effects = Evaluator::evaluate( $built['input'], $bundle['rules'] );
			$money   = static function ( int $minor, string $currency ): string {
				return html_entity_decode( wp_strip_all_tags( wc_price( (float) Money::formatMinor( $minor, wc_get_price_decimals() ), array( 'currency' => $currency ) ) ), ENT_QUOTES, 'UTF-8' );
			};
			foreach ( $todo as $p ) {
				$this->cache[ $p->get_id() ] = self::notices(
					$effects,
					'p' . $p->get_id(),
					$bundle['rules'],
					$bundle['texts'] ?? array(),
					array(
						'language'   => $built['context']['language'],
						'lead'       => $this->options['lead'] ?? null,
						'priceCents' => (int) round( (float) wc_get_price_to_display( $p ) * ( 10 ** wc_get_price_decimals() ) ),
						'money'      => $money,
					)
				);
			}
		}
		$out = array();
		foreach ( $products as $p ) {
			$out[ $p->get_id() ] = $this->cache[ $p->get_id() ] ?? array();
		}
		return $out;
	}

	/**
	 * Paragraph of the notice of a product, or '' when nothing is shown for any variation.
	 *
	 * @param \WC_Product $product Product.
	 * @param string      $where   `classic`, `block` or `auto`.
	 * @return string HTML.
	 */
	public function html( $product, string $where ): string {
		if ( ! $product instanceof \WC_Product ) {
			return '';
		}
		$dom_id = str_replace( '_', '-', $this->prefix ) . '-notice-' . $product->get_id() . '-' . $where;
		$label  = __( 'More information', 'tribino' );
		$inner  = '';
		$any    = false;
		if ( $product->is_type( 'variable' ) ) {
			$ids        = array_slice( $product->get_children(), 0, self::MAX_VARIATIONS );
			$variations = array_values( array_filter( array_map( 'wc_get_product', $ids ) ) );
			$all        = $this->noticesFor( $variations );
			$distinct   = array_unique( array_map( 'wp_json_encode', $all ) );
			$any        = array() !== array_filter( $all );
			// Same notice for every variation: shown at once; otherwise after the choice.
			if ( 1 === count( $distinct ) && $any ) {
				$inner = self::innerHtml( reset( $all ), $dom_id, $label, $this->options );
			}
		} else {
			$notices = $this->noticesFor( array( $product ) )[ $product->get_id() ];
			$any     = array() !== $notices;
			$inner   = self::innerHtml( $notices, $dom_id, $label, $this->options );
		}
		if ( ! $any ) {
			return '';
		}
		$role = isset( $this->options['role'] ) ? ' role="' . esc_attr( $this->options['role'] ) . '"' : '';
		return '<p id="' . esc_attr( $dom_id ) . '" class="cfb-notice cfb-notice--' . esc_attr( $where ) . '"' . $role . ' data-cfb-product="' . esc_attr( (string) $product->get_id() ) . '" data-cfb-key="' . esc_attr( $this->dataKey() ) . '" aria-live="polite"' . ( '' === $inner ? ' hidden' : '' ) . '>' . $inner . '</p>';
	}

	/**
	 * Classic theme: after the price of the product summary.
	 */
	public function renderClassic(): void {
		global $product;
		// Block theme: WooCommerce replays this hook in its block templates (compatibility
		// layer), right after the notice of the price block: one notice only, the block one.
		if ( function_exists( 'wp_is_block_theme' ) && wp_is_block_theme() ) {
			return;
		}
		echo $this->html( $product, 'classic' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- built from escaped parts in html() and innerHtml().
	}

	/**
	 * Block theme: notice after the price block of the product shown by the page.
	 *
	 * @param string    $content Block HTML.
	 * @param array     $parsed  Parsed block.
	 * @param \WP_Block $block   Block instance.
	 * @return string HTML.
	 */
	public function afterPriceBlock( $content, $parsed, $block ) { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundBeforeLastUsed -- signature of the filter.
		if ( ! function_exists( 'is_product' ) || ! is_product() || ! wp_is_block_theme() ) {
			return $content;
		}
		$post_id = is_object( $block ) && isset( $block->context['postId'] ) ? (int) $block->context['postId'] : 0;
		if ( 0 === $post_id || (int) get_queried_object_id() !== $post_id ) {
			return $content;
		}
		return $content . $this->html( wc_get_product( $post_id ), 'auto' );
	}

	/**
	 * Notice of each variation, swapped by the script on `found_variation`.
	 *
	 * @param array                 $data      Variation data.
	 * @param \WC_Product           $product   Parent product.
	 * @param \WC_Product_Variation $variation Variation.
	 * @return array Data.
	 */
	public function variationData( $data, $product, $variation ) {
		$dom_id                   = str_replace( '_', '-', $this->prefix ) . '-notice-' . $product->get_id() . '-variation';
		$notices                  = $this->noticesFor( array( $variation ) )[ $variation->get_id() ];
		$data[ $this->dataKey() ] = self::innerHtml( $notices, $dom_id, __( 'More information', 'tribino' ), $this->options );
		return $data;
	}

	/**
	 * Block for the product template of block themes.
	 */
	public function registerBlock(): void {
		$name   = $this->blockName();
		$handle = str_replace( '_', '-', $this->prefix ) . '-notice-editor';
		wp_register_script( $handle, '', array( 'wp-blocks', 'wp-element', 'wp-server-side-render' ), '1', true );
		wp_add_inline_script(
			$handle,
			'(function(b,e,s){b.registerBlockType(' . wp_json_encode( $name ) . ',{apiVersion:3,title:' . wp_json_encode( __( 'Compliance notice', 'tribino' ) ) . ',category:"woocommerce",icon:"info-outline",usesContext:["postId","postType"],supports:{html:false},edit:function(p){return e.createElement(s,{block:' . wp_json_encode( $name ) . ',urlQueryArgs:{post_id:p.context.postId||0}});},save:function(){return null;}});})(wp.blocks,wp.element,wp.serverSideRender);'
		);
		register_block_type(
			$name,
			array(
				'api_version'     => 3,
				'title'           => __( 'Compliance notice', 'tribino' ),
				'category'        => 'woocommerce',
				'uses_context'    => array( 'postId', 'postType' ),
				'editor_script'   => $handle,
				'render_callback' => array( $this, 'renderBlock' ),
			)
		);
	}

	/**
	 * Server rendering of the block.
	 *
	 * @param array     $attributes Attributes (none).
	 * @param string    $content    Inner content (none).
	 * @param \WP_Block $block      Block instance.
	 * @return string HTML.
	 */
	public function renderBlock( $attributes, $content, $block ) { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundBeforeLastUsed -- signature of render_callback.
		$post_id = is_object( $block ) && isset( $block->context['postId'] ) ? (int) $block->context['postId'] : (int) get_the_ID();
		$html    = $this->html( wc_get_product( $post_id ), 'block' );
		if ( '' === $html && defined( 'REST_REQUEST' ) && REST_REQUEST ) {
			// Editor preview without a product with a notice: say where it will show.
			return '<p class="cfb-notice cfb-notice--block" id="' . esc_attr( str_replace( '_', '-', $this->prefix ) . '-notice-preview' ) . '">' . esc_html__( 'Compliance notice: shown next to the price of products that need one.', 'tribino' ) . '</p>';
		}
		return $html;
	}

	/**
	 * Style and script of the product page.
	 */
	public function enqueue(): void {
		if ( ! function_exists( 'is_product' ) || ! is_product() ) {
			return;
		}
		$handle = str_replace( '_', '-', $this->prefix ) . '-notice';
		wp_register_style( $handle, false, array(), '1' );
		wp_enqueue_style( $handle );
		wp_add_inline_style( $handle, self::css() );
		wp_register_script( $handle, '', array( 'jquery' ), '1', true );
		wp_enqueue_script( $handle );
		wp_add_inline_script( $handle, self::script() );
	}

	/**
	 * Style: size and colour of the theme; the type mention at least as large as the price
	 * (VerpackDG par. 47, set by the script); the automatic notice yields to a placed block.
	 * The signal word is bold whatever the theme (27 CCR 25603(a)(2)): `strong` is only
	 * "bolder", so a theme whose text weight is 300 (Twenty Twenty-Five) showed it at 400.
	 *
	 * @return string CSS.
	 */
	public static function css(): string {
		return '.cfb-notice{margin:.25em 0 1em;font-size:inherit;line-height:1.4}'
			. '.cfb-notice__mention{margin-inline-start:.5em;font-weight:600;text-transform:uppercase}'
			. '.cfb-notice__lead{font-weight:700}'
			. '.cfb-notice__info{margin-inline-start:.5em}'
			. '.cfb-notice__logo svg{display:block}'
			. 'body:has(.cfb-notice--block) .cfb-notice--auto{display:none}';
	}

	/**
	 * Script: notice of the chosen variation, and mention at the size of the price.
	 *
	 * @return string JavaScript.
	 */
	public static function script(): string {
		return <<<'JS'
(function ($) {
  function priceOf(notice) {
    var scope = notice.closest('.summary, .product, .wp-block-group, main') || document;
    return scope.querySelector('p.price, .wc-block-components-product-price, .wp-block-woocommerce-product-price');
  }
  function sizeMentions() {
    document.querySelectorAll('.cfb-notice').forEach(function (notice) {
      var price = priceOf(notice);
      if (!price) { return; }
      var size = parseFloat(getComputedStyle(price).fontSize);
      notice.querySelectorAll('.cfb-notice__mention[data-cfb-size="price"]').forEach(function (m) {
        if (parseFloat(getComputedStyle(m).fontSize) < size) { m.style.fontSize = size + 'px'; }
      });
    });
  }
  var initial = {};
  document.querySelectorAll('.cfb-notice').forEach(function (n) { initial[n.id] = { html: n.innerHTML, hidden: n.hidden }; });
  $(document).on('found_variation', 'form.variations_form', function (event, variation) {
    var product = String($(this).data('product_id'));
    document.querySelectorAll('.cfb-notice[data-cfb-product="' + product + '"]').forEach(function (n) {
      var html = variation && variation[n.getAttribute('data-cfb-key')] ? variation[n.getAttribute('data-cfb-key')] : '';
      n.innerHTML = html.split('-notice-' + product + '-variation').join('-notice-' + product + '-' + n.id.split('-').pop());
      n.hidden = html === '';
    });
    sizeMentions();
  });
  $(document).on('reset_data', 'form.variations_form', function () {
    var product = String($(this).data('product_id'));
    document.querySelectorAll('.cfb-notice[data-cfb-product="' + product + '"]').forEach(function (n) {
      if (initial[n.id]) { n.innerHTML = initial[n.id].html; n.hidden = initial[n.id].hidden; }
    });
  });
  $(sizeMentions);
})(jQuery);
JS;
	}
}
