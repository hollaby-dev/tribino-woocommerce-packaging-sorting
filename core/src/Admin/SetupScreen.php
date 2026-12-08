<?php
/**
 * Setup assistant of a plugin: countries, containers, activation (docs/03-woocommerce.md 3.10).
 *
 * @package Cfb\Emballage
 */

namespace Cfb\Emballage\Admin;

use Cfb\Emballage\Setup\DepositProducts;
use Cfb\Emballage\Setup\SetupModel;

/**
 * Screen under WooCommerce (`manage_woocommerce`), three steps:
 * 1. Countries: the covered countries, the store country ticked when covered, the other
 *    countries the store sells to proposed; nothing to type.
 * 2. Containers: what the rules of these countries ask for, how many products already have a
 *    container, and the way to set them (bulk assistant, product page).
 * 3. Activation: nothing is charged before it; then the deposit applies in the chosen countries
 *    and can be switched off.
 *
 * Settings live in the option `<prefix>_settings` (countries, activatedAt). Forms post to
 * `admin-post.php` with a nonce, then come back to the screen with a message.
 */
final class SetupScreen {

	const STEPS = array( 'countries', 'containers', 'activate' );

	/**
	 * Rule bundle, or a callable that returns it.
	 *
	 * @var array|callable
	 */
	private $bundle;

	/**
	 * Prefix of ids, page, option and action (`cfb_consigne`).
	 *
	 * @var string
	 */
	private $prefix;

	/**
	 * Plugin name (`Leergo`).
	 *
	 * @var string
	 */
	private $name;

	/**
	 * Slug of the bulk container assistant, '' when there is none.
	 *
	 * @var string
	 */
	private $wizard;

	/**
	 * Constructor.
	 *
	 * @param array|callable $bundle Rule bundle.
	 * @param string         $prefix Prefix.
	 * @param string         $name   Plugin name.
	 * @param string         $wizard Slug of the bulk assistant page.
	 */
	public function __construct( $bundle, string $prefix, string $name, string $wizard = '' ) {
		$this->bundle = $bundle;
		$this->prefix = $prefix;
		$this->name   = $name;
		$this->wizard = $wizard;
	}

	/**
	 * Hooks the screen and its form.
	 */
	public function register(): void {
		add_action( 'admin_menu', array( $this, 'menu' ), 55 );
		add_action( 'admin_post_' . $this->prefix . '_setup', array( $this, 'save' ) );
	}

	/**
	 * Settings of a prefix.
	 *
	 * @param string $prefix Prefix.
	 * @return array|null Array( 'countries' => string[], 'activatedAt' => ?string ), null before the first save.
	 */
	public static function settings( string $prefix ): ?array {
		$s = get_option( $prefix . '_settings', null );
		if ( ! is_array( $s ) ) {
			return null;
		}
		return array(
			'countries'   => array_values( array_filter( (array) ( $s['countries'] ?? array() ), 'is_string' ) ),
			'activatedAt' => is_string( $s['activatedAt'] ?? null ) ? $s['activatedAt'] : null,
		);
	}

	/**
	 * Slug of the screen.
	 *
	 * @return string Slug.
	 */
	public function slug(): string {
		return str_replace( '_', '-', $this->prefix );
	}

	/**
	 * Adds the screen under WooCommerce.
	 */
	public function menu(): void {
		add_submenu_page( 'woocommerce', $this->name, $this->name, 'manage_woocommerce', $this->slug(), array( $this, 'render' ) );
	}

	/**
	 * Bundle.
	 *
	 * @return array Bundle.
	 */
	private function bundle(): array {
		return is_callable( $this->bundle ) ? call_user_func( $this->bundle ) : $this->bundle;
	}

	/**
	 * Countries the store sells or ships to, when it limits them (WooCommerce settings).
	 *
	 * @return string[] Codes ([] when it sells everywhere).
	 */
	private static function sellingCountries(): array {
		$out = array();
		if ( 'specific' === get_option( 'woocommerce_allowed_countries' ) ) {
			$out = (array) get_option( 'woocommerce_specific_allowed_countries', array() );
		}
		if ( 'specific' === get_option( 'woocommerce_ship_to_countries' ) ) {
			$out = array_merge( $out, (array) get_option( 'woocommerce_specific_ship_to_countries', array() ) );
		}
		return array_values( array_unique( array_map( 'strval', $out ) ) );
	}

	/**
	 * Name of a country in the language of the admin.
	 *
	 * @param string $code ISO code.
	 * @return string Name.
	 */
	private static function countryName( string $code ): string {
		$names = function_exists( 'WC' ) && WC()->countries ? WC()->countries->get_countries() : array();
		return (string) ( $names[ $code ] ?? $code );
	}

	/**
	 * Warning when the deposit of a chosen country is in another currency than the store's
	 * (T324): nothing is charged there. Shown at step 3 and on the dashboard; '' when none.
	 *
	 * @param array  $bundle   Rule bundle.
	 * @param array  $settings Array( 'countries' => string[], 'activatedAt' => ?string ).
	 * @param string $prefix   Prefix of the plugin.
	 * @param string $name     Plugin name.
	 * @param string $id       Id of the notice.
	 * @param string $classes  Extra classes of the notice (`inline` inside a screen).
	 * @return string HTML.
	 */
	public static function currencyNotice( array $bundle, array $settings, string $prefix, string $name, string $id, string $classes = '' ): string {
		$store    = (string) get_woocommerce_currency();
		$mismatch = SetupModel::currencyMismatch( (array) ( $bundle['rules'] ?? array() ), (array) ( $settings['countries'] ?? array() ), $store, \Cfb\Emballage\Clock::today() );
		if ( ! $mismatch ) {
			return '';
		}
		$parts = array();
		foreach ( $mismatch as $country => $currencies ) {
			/* translators: 1: country name, 2: currency codes such as EUR. */
			$parts[] = sprintf( __( '%1$s (%2$s)', 'tribino' ), html_entity_decode( self::countryName( $country ), ENT_QUOTES, 'UTF-8' ), implode( ', ', $currencies ) );
		}
		$text = sprintf(
			/* translators: 1: currency of the store, 2: countries with the currency of their deposit, 3: plugin name. */
			__( 'Your store sells in %1$s, but the deposit in %2$s is set in another currency. WooCommerce has one currency per store and no exchange rate, so %3$s charges no deposit there.', 'tribino' ),
			$store,
			implode( ', ', $parts ),
			$name
		);
		$currency = admin_url( 'admin.php?page=wc-settings&tab=general' );
		$setup    = add_query_arg(
			array(
				'page' => str_replace( '_', '-', $prefix ),
				'step' => 'countries',
			),
			admin_url( 'admin.php' )
		);
		return '<div class="notice notice-warning ' . esc_attr( $classes ) . '" id="' . esc_attr( $id ) . '" data-countries="' . esc_attr( implode( ',', array_keys( $mismatch ) ) ) . '"><p id="' . esc_attr( $id . '-text' ) . '"><strong id="' . esc_attr( $id . '-title' ) . '">' . esc_html( $text ) . '</strong></p><p id="' . esc_attr( $id . '-action' ) . '">'
			. esc_html__( 'To charge it, sell in that currency (WooCommerce > Settings > General > Currency), or remove these countries.', 'tribino' )
			. ' <a id="' . esc_attr( $id . '-currency' ) . '" href="' . esc_url( $currency ) . '">' . esc_html__( 'Change the currency', 'tribino' ) . '</a> | <a id="' . esc_attr( $id . '-countries' ) . '" href="' . esc_url( $setup ) . '">' . esc_html__( 'Change your countries', 'tribino' ) . '</a></p></div>';
	}

	/**
	 * Countdown of the chosen countries whose deposit starts later (T138, B-selection.md 2.3
	 * point 5): "United Kingdom: the deposit starts in 668 days, on 1 October 2027", nothing
	 * charged before, containers to prepare. Shown at step 3 and on the dashboard; '' when none.
	 * On the day, the country leaves the notice and is charged, without any action.
	 *
	 * @param array  $bundle   Rule bundle.
	 * @param array  $settings Array( 'countries' => string[] ).
	 * @param string $prefix   Prefix of the plugin.
	 * @param string $name     Plugin name.
	 * @param string $id       Id of the notice.
	 * @param string $classes  Extra classes of the notice (`inline` inside a screen).
	 * @return string HTML.
	 */
	public static function preparingNotice( array $bundle, array $settings, string $prefix, string $name, string $id, string $classes = '' ): string {
		$preparing = SetupModel::preparing( (array) ( $bundle['rules'] ?? array() ), (array) ( $settings['countries'] ?? array() ), \Cfb\Emballage\Clock::today() );
		if ( ! $preparing ) {
			return '';
		}
		$html = '<div class="notice notice-info ' . esc_attr( $classes ) . '" id="' . esc_attr( $id ) . '" data-countries="' . esc_attr( implode( ',', array_keys( $preparing ) ) ) . '">';
		foreach ( $preparing as $country => $p ) {
			$row  = $id . '-' . strtolower( $country );
			$text = sprintf(
				/* translators: 1: country name, 2: number of days, 3: date. */
				_n( '%1$s: the deposit starts in %2$d day, on %3$s.', '%1$s: the deposit starts in %2$d days, on %3$s.', $p['days'], 'tribino' ),
				html_entity_decode( self::countryName( $country ), ENT_QUOTES, 'UTF-8' ),
				$p['days'],
				\Cfb\Emballage\Clock::formatDay( (string) $p['from'] )
			);
			$html .= '<p id="' . esc_attr( $row ) . '" data-days="' . esc_attr( (string) $p['days'] ) . '" data-from="' . esc_attr( $p['from'] ) . '"><strong id="' . esc_attr( $row . '-text' ) . '">' . esc_html( $text ) . '</strong></p>';
		}
		$containers = add_query_arg(
			array(
				'page' => str_replace( '_', '-', $prefix ),
				'step' => 'containers',
			),
			admin_url( 'admin.php' )
		);
		$html      .= '<p id="' . esc_attr( $id . '-next' ) . '">' . esc_html(
			/* translators: %s: plugin name. */
			sprintf( __( 'Nothing is charged before that day. From then on, %s adds the deposit by itself: give your drinks their containers now so that everything is ready.', 'tribino' ), $name )
		) . ' <a id="' . esc_attr( $id . '-containers' ) . '" href="' . esc_url( $containers ) . '">' . esc_html__( 'Give your drinks their containers', 'tribino' ) . '</a> | <a id="' . esc_attr( $id . '-rules' ) . '" href="' . esc_url( admin_url( 'admin.php?page=' . RulesScreen::slugOf( $prefix ) ) ) . '">' . esc_html__( 'See the rules and sources', 'tribino' ) . '</a></p></div>';
		return $html;
	}

	/**
	 * Plain label of a container of the catalogue: country, use, materials, volume and code.
	 *
	 * @param string $code      Code.
	 * @param array  $container Catalogue entry.
	 * @return string Label.
	 */
	public static function containerLabel( string $code, array $container ): string {
		$materials = array(
			'pet'       => __( 'PET', 'tribino' ),
			'plastique' => __( 'plastic', 'tribino' ),
			'canette'   => __( 'can', 'tribino' ),
			'verre'     => __( 'glass', 'tribino' ),
			'carton'    => __( 'carton', 'tribino' ),
		);
		if ( 'mehrweg' === ( $container['usage'] ?? '' ) ) {
			$kind = null === ( $container['volume_ml'] ?? null ) ? __( 'reusable crate', 'tribino' ) : __( 'reusable bottle', 'tribino' );
		} else {
			$kind = __( 'single-use', 'tribino' );
		}
		$parts = array();
		foreach ( (array) ( $container['materiaux'] ?? array() ) as $m ) {
			$parts[] = $materials[ $m ] ?? $m;
		}
		$text = $kind . ( $parts ? ' (' . implode( ', ', $parts ) . ')' : '' );
		$vol  = $container['volume_ml'] ?? null;
		if ( is_array( $vol ) && 2 === count( $vol ) ) {
			/* translators: 1: smallest volume, 2: largest volume, in litres. */
			$text .= ', ' . sprintf( __( '%1$s to %2$s L', 'tribino' ), self::litres( (int) $vol[0] ), self::litres( (int) $vol[1] ) );
		}
		$country = is_string( $container['pays'] ?? null ) ? self::countryName( $container['pays'] ) . ': ' : '';
		return $country . $text . ' [' . $code . ']';
	}

	/**
	 * Millilitres as litres, without trailing zeros, decimal mark of the admin language.
	 *
	 * @param int $ml Millilitres.
	 * @return string Litres.
	 */
	private static function litres( int $ml ): string {
		$text = rtrim( rtrim( number_format( $ml / 1000, 3, '.', '' ), '0' ), '.' );
		$mark = 0 === strpos( determine_locale(), 'de' ) ? ',' : '.';
		return str_replace( '.', $mark, $text );
	}

	/**
	 * Label of a product attribute read in the rules.
	 *
	 * @param string $key Attribute.
	 * @return string Label.
	 */
	public static function attributeLabel( string $key ): string {
		$labels = array(
			'container'             => __( 'Container', 'tribino' ),
			'containers_per_unit'   => __( 'Containers per unit', 'tribino' ),
			'container_2'           => __( 'Second container (for example the crate)', 'tribino' ),
			'containers_per_unit_2' => __( 'Second containers per unit', 'tribino' ),
			'exempt'                => __( 'No deposit on this product', 'tribino' ),
		);
		return $labels[ $key ] ?? $key;
	}

	/**
	 * Product attributes of the chosen countries (for the product page and the bulk assistant).
	 *
	 * @param array $bundle   Bundle.
	 * @param array $settings Settings.
	 * @return array AttributeSchema definitions ([] without a chosen country).
	 */
	public static function attributes( array $bundle, array $settings ): array {
		$containers = (array) ( $bundle['containers'] ?? array() );
		return SetupModel::attributeDefinitions(
			(array) ( $bundle['rules'] ?? array() ),
			$containers,
			$settings['countries'],
			static function ( string $kind, string $key ) use ( $containers ): string {
				return 'container' === $kind ? self::containerLabel( $key, (array) ( $containers[ $key ] ?? array() ) ) : self::attributeLabel( $key );
			}
		);
	}

	/**
	 * Products (and variations) with a container, all statuses but the trash.
	 *
	 * @return int Count.
	 */
	private static function productsWithContainer(): int {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- a count shown once, no API counts by meta.
		return (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(DISTINCT p.ID) FROM {$wpdb->posts} p INNER JOIN {$wpdb->postmeta} m ON m.post_id = p.ID WHERE m.meta_key = %s AND m.meta_value <> '' AND p.post_type IN ('product', 'product_variation') AND p.post_status <> 'trash'", AttributeSchema::metaKey( 'container' ) ) );
	}

	/**
	 * Products on sale whose title is the deposit itself ("Dosenpfand"), not ignored.
	 *
	 * @param string $prefix Prefix.
	 * @return array List of array( 'id' => int, 'title' => string ).
	 */
	public static function depositProducts( string $prefix ): array {
		global $wpdb;
		$ignored = array_map( 'intval', (array) get_option( $prefix . '_deposit_ignored', array() ) );
		$words   = array( 'pfand', 'pant', 'deposit', 'statiegeld', 'kaucja', 'zaloha', 'z' . "\u{00e1}" . 'loha' );
		$like    = implode( ' OR ', array_fill( 0, count( $words ), 'post_title LIKE %s' ) );
		$args    = array_map(
			static function ( $w ) use ( $wpdb ) {
				return '%' . $wpdb->esc_like( $w ) . '%';
			},
			$words
		);
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- titles prefiltered by keyword, then read by the analyzer port; $like holds placeholders only.
		$rows = $wpdb->get_results( $wpdb->prepare( "SELECT ID, post_title FROM {$wpdb->posts} WHERE post_type = 'product' AND post_status IN ('publish', 'private') AND ($like) ORDER BY post_title", $args ), ARRAY_A );
		$out  = array();
		foreach ( (array) $rows as $r ) {
			if ( ! in_array( (int) $r['ID'], $ignored, true ) && DepositProducts::isDepositProduct( (string) $r['post_title'] ) ) {
				$out[] = array(
					'id'    => (int) $r['ID'],
					'title' => (string) $r['post_title'],
				);
			}
		}
		return $out;
	}

	/**
	 * Takes deposit products off sale (draft) or ignores them.
	 *
	 * @param string $action `hide-deposit` or `ignore-deposit`.
	 * @param string $target Product id or `all`.
	 * @return int Products changed.
	 */
	private function depositAction( string $action, string $target ): int {
		$ids = array_column( self::depositProducts( $this->prefix ), 'id' );
		if ( 'all' !== $target ) {
			$ids = in_array( (int) $target, $ids, true ) ? array( (int) $target ) : array();
		}
		if ( 'ignore-deposit' === $action ) {
			$ignored = array_map( 'intval', (array) get_option( $this->prefix . '_deposit_ignored', array() ) );
			update_option( $this->prefix . '_deposit_ignored', array_values( array_unique( array_merge( $ignored, $ids ) ) ), false );
			return count( $ids );
		}
		$done = 0;
		foreach ( $ids as $id ) {
			$product = wc_get_product( $id );
			if ( $product ) {
				$product->set_status( 'draft' );
				$product->save();
				++$done;
			}
		}
		return $done;
	}

	/**
	 * Saves a step (`admin-post.php?action=<prefix>_setup`).
	 */
	public function save(): void {
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			wp_die( esc_html__( 'You are not allowed to change these settings.', 'tribino' ), '', array( 'response' => 403 ) );
		}
		check_admin_referer( $this->prefix . '_setup', $this->prefix . '_nonce' );
		$do       = isset( $_POST['do'] ) ? preg_replace( '/[^a-z0-9:-]/', '', strtolower( sanitize_text_field( wp_unslash( $_POST['do'] ) ) ) ) : '';
		$settings = self::settings( $this->prefix ) ?? array(
			'countries'   => array(),
			'activatedAt' => null,
		);
		$next     = 'countries';
		$message  = 'saved';
		if ( 'countries' === $do ) {
			$covered               = SetupModel::coveredCountries( (array) ( $this->bundle()['rules'] ?? array() ) );
			$settings['countries'] = SetupModel::sanitizeCountries( wp_unslash( $_POST['countries'] ?? array() ), $covered ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- kept only if in the covered list.
			$next                  = 'containers';
		} elseif ( 'activate' === $do ) {
			if ( ! $settings['countries'] ) {
				$next    = 'countries';
				$message = 'no-country';
			} else {
				$settings['activatedAt'] = $settings['activatedAt'] ?? gmdate( 'c' );
				$next                    = 'activate';
				$message                 = 'activated';
			}
		} elseif ( preg_match( '/^(hide-deposit|ignore-deposit):(all|\d+)$/', $do, $m ) ) {
			$count = $this->depositAction( $m[1], $m[2] );
			wp_safe_redirect(
				add_query_arg(
					array(
						'page' => $this->slug(),
						'step' => 'containers',
						'msg'  => 'hide-deposit' === $m[1] ? 'deposit-hidden' : 'deposit-ignored',
						'n'    => $count,
					),
					admin_url( 'admin.php' )
				)
			);
			exit;
		} elseif ( 'deactivate' === $do ) {
			$settings['activatedAt'] = null;
			$next                    = 'activate';
			$message                 = 'deactivated';
		}
		$ok = update_option( $this->prefix . '_settings', $settings, true ) || self::settings( $this->prefix ) === $settings;
		wp_safe_redirect(
			add_query_arg(
				array(
					'page' => $this->slug(),
					'step' => $next,
					'msg'  => $ok ? $message : 'error',
				),
				admin_url( 'admin.php' )
			)
		);
		exit;
	}

	/**
	 * Screen.
	 */
	public function render(): void {
		$id = $this->slug() . '-setup';
		echo '<div class="wrap" id="' . esc_attr( $id ) . '">';
		echo '<h1 id="' . esc_attr( $id . '-title' ) . '">' . esc_html( $this->name ) . '</h1>';
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			echo '<div class="notice notice-error" id="' . esc_attr( $id . '-denied' ) . '"><p id="' . esc_attr( $id . '-denied-text' ) . '">' . esc_html__( 'You are not allowed to change these settings.', 'tribino' ) . '</p></div></div>';
			return;
		}
		$settings = self::settings( $this->prefix );
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- read only: which step to show.
		$step = isset( $_GET['step'] ) ? sanitize_key( wp_unslash( $_GET['step'] ) ) : '';
		$msg  = isset( $_GET['msg'] ) ? sanitize_key( wp_unslash( $_GET['msg'] ) ) : '';
		// phpcs:enable
		if ( ! in_array( $step, self::STEPS, true ) ) {
			$step = null === $settings ? 'countries' : 'activate';
		}
		echo '<p id="' . esc_attr( $id . '-intro' ) . '">' . esc_html(
			/* translators: %s: plugin name. */
			sprintf( __( '%s adds the legal deposit on drinks containers to your orders. Three steps: your countries, your containers, activation.', 'tribino' ), $this->name )
		) . '</p>';
		/**
		 * Above the steps: the counter of the orders to check (OrderCheckScreen, T322).
		 *
		 * @param string $id Id prefix of the screen.
		 */
		do_action( $this->prefix . '_setup_top', $id );
		$this->renderSteps( $id, $step );
		$this->renderMessage( $id, $msg );
		try {
			$bundle = $this->bundle();
		} catch ( \Throwable $e ) {
			echo '<div class="notice notice-error inline" id="' . esc_attr( $id . '-error' ) . '" role="alert"><p id="' . esc_attr( $id . '-error-text' ) . '">' . esc_html__( 'The rules of the plugin could not be read. Reinstall the plugin; if it happens again, contact support.', 'tribino' ) . '</p></div></div>';
			return;
		}
		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" id="' . esc_attr( $id . '-form' ) . '">';
		echo '<input type="hidden" name="action" id="' . esc_attr( $id . '-action' ) . '" value="' . esc_attr( $this->prefix . '_setup' ) . '">';
		wp_nonce_field( $this->prefix . '_setup', $this->prefix . '_nonce' );
		if ( 'countries' === $step ) {
			$this->renderCountries( $id, $bundle, $settings );
		} elseif ( 'containers' === $step ) {
			$this->renderContainers( $id, $bundle, $settings );
		} else {
			$this->renderActivate( $id, $settings );
		}
		echo '</form></div>';
	}

	/**
	 * Step list, current step marked.
	 *
	 * @param string $id   Id prefix.
	 * @param string $step Current step.
	 */
	private function renderSteps( string $id, string $step ): void {
		$labels = array(
			'countries'  => __( '1. Your countries', 'tribino' ),
			'containers' => __( '2. Your containers', 'tribino' ),
			'activate'   => __( '3. Activation', 'tribino' ),
		);
		echo '<nav id="' . esc_attr( $id . '-steps' ) . '" aria-label="' . esc_attr__( 'Setup steps', 'tribino' ) . '"><ol id="' . esc_attr( $id . '-steps-list' ) . '" style="display:flex;flex-wrap:wrap;gap:4px 24px;list-style:none;margin:16px 0;padding:0">';
		foreach ( $labels as $key => $label ) {
			$current = $key === $step;
			$url     = add_query_arg(
				array(
					'page' => $this->slug(),
					'step' => $key,
				),
				admin_url( 'admin.php' )
			);
			echo '<li id="' . esc_attr( $id . '-step-' . $key ) . '"><a id="' . esc_attr( $id . '-step-' . $key . '-link' ) . '" href="' . esc_url( $url ) . '"' . ( $current ? ' aria-current="step" style="font-weight:600;text-decoration:none;color:inherit"' : '' ) . '>' . esc_html( $label ) . '</a></li>';
		}
		echo '</ol></nav>';
	}

	/**
	 * Result of the last form.
	 *
	 * @param string $id  Id prefix.
	 * @param string $msg Message key.
	 */
	private function renderMessage( string $id, string $msg ): void {
		$texts = array(
			'saved'       => array( 'success', __( 'Saved.', 'tribino' ) ),
			'activated'   => array( 'success', __( 'The deposit is now charged in the chosen countries.', 'tribino' ) ),
			'deactivated' => array( 'warning', __( 'The deposit is switched off: nothing is charged and the product pages no longer show it.', 'tribino' ) ),
			'no-country'  => array( 'error', __( 'Choose at least one country before activating the deposit.', 'tribino' ) ),
			'error'       => array( 'error', __( 'Nothing was changed: the settings could not be saved. Try again.', 'tribino' ) ),
		);
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read only: number shown in the message.
		$n = isset( $_GET['n'] ) ? absint( $_GET['n'] ) : 0;
		/* translators: %d: number of products. */
		$texts['deposit-hidden'] = array( 'success', sprintf( _n( '%d product taken off sale: it is now a draft, you can publish it again at any time.', '%d products taken off sale: they are now drafts, you can publish them again at any time.', $n, 'tribino' ), $n ) );
		/* translators: %d: number of products. */
		$texts['deposit-ignored'] = array( 'success', sprintf( _n( '%d product ignored: it stays on sale.', '%d products ignored: they stay on sale.', $n, 'tribino' ), $n ) );
		if ( ! isset( $texts[ $msg ] ) ) {
			return;
		}
		list( $type, $text ) = $texts[ $msg ];
		echo '<div class="notice notice-' . esc_attr( $type ) . ' inline" id="' . esc_attr( $id . '-message' ) . '" role="' . ( 'error' === $type ? 'alert' : 'status' ) . '"><p id="' . esc_attr( $id . '-message-text' ) . '">' . esc_html( $text ) . '</p></div>';
	}

	/**
	 * Step 1: countries.
	 *
	 * @param string     $id       Id prefix.
	 * @param array      $bundle   Bundle.
	 * @param array|null $settings Settings.
	 */
	private function renderCountries( string $id, array $bundle, ?array $settings ): void {
		$covered   = SetupModel::coveredCountries( (array) ( $bundle['rules'] ?? array() ) );
		$preparing = SetupModel::preparing( (array) ( $bundle['rules'] ?? array() ), $covered, \Cfb\Emballage\Clock::today() );
		$base      = function_exists( 'WC' ) && WC()->countries ? (string) WC()->countries->get_base_country() : '';
		$choices   = SetupModel::countryChoices( $covered, $base, self::sellingCountries(), null === $settings ? null : $settings['countries'] );
		// Same groups as the model (store, proposed, others), each sorted by its name as shown.
		usort(
			$choices,
			static function ( array $a, array $b ) use ( $base ): int {
				$group = static function ( array $c ) use ( $base ): int {
					if ( $c['code'] === $base ) {
						return 0;
					}
					return $c['proposed'] ? 1 : 2;
				};
				return array( $group( $a ), remove_accents( self::countryName( $a['code'] ) ) ) <=> array( $group( $b ), remove_accents( self::countryName( $b['code'] ) ) );
			}
		);
		echo '<h2 id="' . esc_attr( $id . '-countries-title' ) . '">' . esc_html__( 'Where do you charge the deposit?', 'tribino' ) . '</h2>';
		if ( '' !== $base && ! in_array( $base, $covered, true ) ) {
			echo '<p id="' . esc_attr( $id . '-countries-uncovered' ) . '">' . esc_html(
				/* translators: %s: country name. */
				sprintf( __( '%s has no deposit system covered yet. You can still charge the deposit in the countries below if you sell there.', 'tribino' ), self::countryName( $base ) )
			) . '</p>';
		}
		echo '<fieldset id="' . esc_attr( $id . '-countries' ) . '"><legend class="screen-reader-text" id="' . esc_attr( $id . '-countries-legend' ) . '">' . esc_html__( 'Countries', 'tribino' ) . '</legend>';
		foreach ( $choices as $c ) {
			$field = $id . '-country-' . strtolower( $c['code'] );
			echo '<p id="' . esc_attr( $field . '-row' ) . '"><label for="' . esc_attr( $field ) . '" id="' . esc_attr( $field . '-label' ) . '"><input type="checkbox" name="countries[]" id="' . esc_attr( $field ) . '" value="' . esc_attr( $c['code'] ) . '"' . checked( $c['checked'], true, false ) . '> ' . esc_html( self::countryName( $c['code'] ) ) . '</label>';
			if ( $c['code'] === $base ) {
				echo ' <span class="description" id="' . esc_attr( $field . '-hint' ) . '">' . esc_html__( '(your store)', 'tribino' ) . '</span>';
			} elseif ( $c['proposed'] ) {
				echo ' <span class="description" id="' . esc_attr( $field . '-hint' ) . '">' . esc_html__( '(you sell there)', 'tribino' ) . '</span>';
			}
			if ( isset( $preparing[ $c['code'] ] ) ) {
				echo ' <span class="description" id="' . esc_attr( $field . '-from' ) . '">' . esc_html(
					/* translators: %s: date. */
					sprintf( __( '(from %s, nothing is charged before)', 'tribino' ), \Cfb\Emballage\Clock::formatDay( (string) $preparing[ $c['code'] ]['from'] ) )
				) . '</span>';
			}
			echo '</p>';
		}
		echo '</fieldset>';
		echo '<p class="description" id="' . esc_attr( $id . '-countries-none' ) . '">' . esc_html__( 'With no country ticked, no deposit is charged.', 'tribino' ) . '</p>';
		echo '<p id="' . esc_attr( $id . '-countries-actions' ) . '"><button type="submit" name="do" value="countries" class="button button-primary" id="' . esc_attr( $id . '-countries-save' ) . '">' . esc_html__( 'Continue', 'tribino' ) . '</button></p>';
	}

	/**
	 * Step 2: containers.
	 *
	 * @param string     $id       Id prefix.
	 * @param array      $bundle   Bundle.
	 * @param array|null $settings Settings.
	 */
	private function renderContainers( string $id, array $bundle, ?array $settings ): void {
		echo '<h2 id="' . esc_attr( $id . '-containers-title' ) . '">' . esc_html__( 'What are your drinks sold in?', 'tribino' ) . '</h2>';
		if ( null === $settings || ! $settings['countries'] ) {
			echo '<div class="notice notice-info inline" id="' . esc_attr( $id . '-containers-empty' ) . '"><p id="' . esc_attr( $id . '-containers-empty-text' ) . '">' . esc_html__( 'Choose your countries first: the containers depend on them.', 'tribino' ) . '</p></div>';
			return;
		}
		$codes = SetupModel::containersFor( (array) ( $bundle['rules'] ?? array() ), (array) ( $bundle['containers'] ?? array() ), $settings['countries'] );
		echo '<p id="' . esc_attr( $id . '-containers-intro' ) . '">' . esc_html__( 'Each drink gets its container and the number of containers per unit (6 for a six-pack). The deposit is computed from them. Containers of your countries:', 'tribino' ) . '</p>';
		echo '<ul id="' . esc_attr( $id . '-containers-list' ) . '" style="list-style:disc;margin-left:20px">';
		foreach ( $codes as $code ) {
			echo '<li id="' . esc_attr( $id . '-container-' . $code ) . '">' . esc_html( self::containerLabel( $code, (array) ( $bundle['containers'][ $code ] ?? array() ) ) ) . '</li>';
		}
		echo '</ul>';
		$this->renderDepositProducts( $id );
		$count = self::productsWithContainer();
		if ( 0 === $count ) {
			echo '<div class="notice notice-warning inline" id="' . esc_attr( $id . '-containers-count' ) . '"><p id="' . esc_attr( $id . '-containers-count-text' ) . '">' . esc_html__( 'No product has a container yet: no deposit would be charged.', 'tribino' ) . '</p></div>';
		} else {
			echo '<p id="' . esc_attr( $id . '-containers-count' ) . '">' . esc_html(
				/* translators: %d: number of products and variations. */
				sprintf( _n( '%d product or variation has a container.', '%d products and variations have a container.', $count, 'tribino' ), $count )
			) . '</p>';
		}
		echo '<p id="' . esc_attr( $id . '-containers-actions' ) . '">';
		if ( '' !== $this->wizard ) {
			echo '<a class="button button-primary" id="' . esc_attr( $id . '-containers-wizard' ) . '" href="' . esc_url( admin_url( 'admin.php?page=' . $this->wizard ) ) . '">' . esc_html__( 'Assign containers by group', 'tribino' ) . '</a> ';
		}
		$next = add_query_arg(
			array(
				'page' => $this->slug(),
				'step' => 'activate',
			),
			admin_url( 'admin.php' )
		);
		echo '<a class="button" id="' . esc_attr( $id . '-containers-next' ) . '" href="' . esc_url( $next ) . '">' . esc_html__( 'Continue to activation', 'tribino' ) . '</a></p>';
		echo '<p class="description" id="' . esc_attr( $id . '-containers-product' ) . '">' . esc_html__( 'You can also set the container on each product page, in the "Deposit" fields of the General tab and of each variation.', 'tribino' ) . '</p>';
	}

	/**
	 * Products that sell the deposit itself, with the way to take them off sale.
	 *
	 * @param string $id Id prefix.
	 */
	private function renderDepositProducts( string $id ): void {
		$list = self::depositProducts( $this->prefix );
		if ( ! $list ) {
			return;
		}
		$sid = $id . '-deposit';
		echo '<div class="notice notice-warning inline" id="' . esc_attr( $sid ) . '">';
		echo '<h3 id="' . esc_attr( $sid . '-title' ) . '">' . esc_html__( 'Deposit sold as a product', 'tribino' ) . '</h3>';
		echo '<p id="' . esc_attr( $sid . '-text' ) . '">' . esc_html(
			/* translators: %s: plugin name. */
			sprintf( __( '%s adds the deposit by itself. If these products stay on sale, customers would pay the deposit twice. Taking them off sale makes them drafts; nothing is deleted.', 'tribino' ), $this->name )
		) . '</p>';
		echo '<table class="widefat striped" id="' . esc_attr( $sid . '-table' ) . '"><thead id="' . esc_attr( $sid . '-thead' ) . '"><tr id="' . esc_attr( $sid . '-head' ) . '"><th scope="col" id="' . esc_attr( $sid . '-col-product' ) . '">' . esc_html__( 'Product', 'tribino' ) . '</th><th scope="col" id="' . esc_attr( $sid . '-col-actions' ) . '">' . esc_html__( 'Action', 'tribino' ) . '</th></tr></thead><tbody id="' . esc_attr( $sid . '-tbody' ) . '">';
		foreach ( $list as $p ) {
			$row = $sid . '-' . $p['id'];
			echo '<tr id="' . esc_attr( $row ) . '"><td id="' . esc_attr( $row . '-product' ) . '"><a id="' . esc_attr( $row . '-link' ) . '" href="' . esc_url( (string) get_edit_post_link( $p['id'] ) ) . '">' . esc_html( $p['title'] ) . '</a></td>';
			echo '<td id="' . esc_attr( $row . '-actions' ) . '"><button type="submit" name="do" value="' . esc_attr( 'hide-deposit:' . $p['id'] ) . '" class="button" id="' . esc_attr( $row . '-hide' ) . '">' . esc_html__( 'Take off sale', 'tribino' ) . '</button> <button type="submit" name="do" value="' . esc_attr( 'ignore-deposit:' . $p['id'] ) . '" class="button-link" id="' . esc_attr( $row . '-ignore' ) . '">' . esc_html__( 'Ignore', 'tribino' ) . '</button></td></tr>';
		}
		echo '</tbody></table>';
		if ( count( $list ) > 1 ) {
			echo '<p id="' . esc_attr( $sid . '-actions' ) . '"><button type="submit" name="do" value="hide-deposit:all" class="button button-primary" id="' . esc_attr( $sid . '-hide-all' ) . '">' . esc_html(
				/* translators: %d: number of products. */
				sprintf( __( 'Take all %d off sale', 'tribino' ), count( $list ) )
			) . '</button></p>';
		}
		echo '</div>';
	}

	/**
	 * Step 3: activation.
	 *
	 * @param string     $id       Id prefix.
	 * @param array|null $settings Settings.
	 */
	private function renderActivate( string $id, ?array $settings ): void {
		$countries = null === $settings ? array() : $settings['countries'];
		$names     = implode( ', ', array_map( array( self::class, 'countryName' ), $countries ) );
		// Countries whose deposit starts later are not "active" yet (T138): the countdown says it.
		$preparing = SetupModel::preparing( (array) ( $this->bundle()['rules'] ?? array() ), $countries, \Cfb\Emballage\Clock::today() );
		$live      = implode( ', ', array_map( array( self::class, 'countryName' ), array_values( array_diff( $countries, array_keys( $preparing ) ) ) ) );
		echo '<h2 id="' . esc_attr( $id . '-activate-title' ) . '">' . esc_html__( 'Charge the deposit', 'tribino' ) . '</h2>';
		echo self::currencyNotice( $this->bundle(), (array) $settings, $this->prefix, $this->name, $id . '-currency', 'inline' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- currencyNotice() escapes each part.
		echo self::preparingNotice( $this->bundle(), (array) $settings, $this->prefix, $this->name, $id . '-preparing', 'inline' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- preparingNotice() escapes each part.
		if ( ! $countries ) {
			echo '<div class="notice notice-info inline" id="' . esc_attr( $id . '-activate-empty' ) . '"><p id="' . esc_attr( $id . '-activate-empty-text' ) . '">' . esc_html__( 'No country is chosen, so no deposit is charged. Choose your countries in step 1.', 'tribino' ) . '</p></div>';
			return;
		}
		if ( ! empty( $settings['activatedAt'] ) ) {
			echo '<p id="' . esc_attr( $id . '-activate-status' ) . '" style="font-size:14px"><strong id="' . esc_attr( $id . '-activate-status-text' ) . '">' . esc_html(
				'' === $live
					/* translators: %s: plugin name. */
					? sprintf( __( '%s is switched on. The deposit starts on the date above, without any action from you.', 'tribino' ), $this->name )
					/* translators: 1: country names, 2: date. */
					: sprintf( __( 'The deposit is active for %1$s since %2$s.', 'tribino' ), $live, wp_date( get_option( 'date_format' ), strtotime( $settings['activatedAt'] ) ) )
			) . '</strong></p>';
			// Before its date, a test order shows no deposit: the countdown above says what to do.
			if ( '' !== $live ) {
				echo '<p id="' . esc_attr( $id . '-activate-next' ) . '">' . esc_html__( 'Next step: place a test order with a drink to see the deposit in the cart, the order and the e-mails.', 'tribino' ) . '</p>';
			}
			echo '<p id="' . esc_attr( $id . '-activate-actions' ) . '"><a class="button" id="' . esc_attr( $id . '-activate-preview' ) . '" href="' . esc_url( admin_url( 'admin.php?page=' . PreviewScreen::slugOf( $this->prefix ) ) ) . '">' . esc_html__( 'Preview a cart', 'tribino' ) . '</a> <a class="button" id="' . esc_attr( $id . '-activate-rules' ) . '" href="' . esc_url( admin_url( 'admin.php?page=' . RulesScreen::slugOf( $this->prefix ) ) ) . '">' . esc_html__( 'See the rules and sources', 'tribino' ) . '</a> <button type="submit" name="do" value="deactivate" class="button" id="' . esc_attr( $id . '-deactivate' ) . '">' . esc_html__( 'Switch off the deposit', 'tribino' ) . '</button></p>';
			return;
		}
		$deposit = count( self::depositProducts( $this->prefix ) );
		if ( $deposit > 0 ) {
			$url = add_query_arg(
				array(
					'page' => $this->slug(),
					'step' => 'containers',
				),
				admin_url( 'admin.php' )
			);
			echo '<div class="notice notice-warning inline" id="' . esc_attr( $id . '-activate-deposit' ) . '"><p id="' . esc_attr( $id . '-activate-deposit-text' ) . '">' . esc_html(
				/* translators: 1: number of products, 2: plugin name. */
				sprintf( _n( '%1$d product sells the deposit as an item: once %2$s is active, customers would pay the deposit twice.', '%1$d products sell the deposit as an item: once %2$s is active, customers would pay the deposit twice.', $deposit, 'tribino' ), $deposit, $this->name )
			) . ' <a id="' . esc_attr( $id . '-activate-deposit-link' ) . '" href="' . esc_url( $url ) . '">' . esc_html__( 'See them', 'tribino' ) . '</a></p></div>';
		}
		echo '<p id="' . esc_attr( $id . '-activate-text' ) . '">' . esc_html(
			/* translators: %s: country names. */
			sprintf( __( 'Nothing is charged yet. Once active, the deposit is added to the cart, the orders and the e-mails, and shown next to the price, for customers in: %s.', 'tribino' ), $names )
		) . '</p>';
		echo '<p id="' . esc_attr( $id . '-activate-actions' ) . '"><button type="submit" name="do" value="activate" class="button button-primary" id="' . esc_attr( $id . '-activate' ) . '">' . esc_html__( 'Activate the deposit', 'tribino' ) . '</button> <a class="button" id="' . esc_attr( $id . '-activate-preview' ) . '" href="' . esc_url( admin_url( 'admin.php?page=' . PreviewScreen::slugOf( $this->prefix ) ) ) . '">' . esc_html__( 'Preview a cart first', 'tribino' ) . '</a> <a class="button" id="' . esc_attr( $id . '-activate-rules' ) . '" href="' . esc_url( admin_url( 'admin.php?page=' . RulesScreen::slugOf( $this->prefix ) ) ) . '">' . esc_html__( 'See the rules and sources', 'tribino' ) . '</a></p>';
	}
}
