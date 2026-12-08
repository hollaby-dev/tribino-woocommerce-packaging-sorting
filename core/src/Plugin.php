<?php
/**
 * Start of a plugin built on the shared core (docs/03-woocommerce.md 3.9).
 *
 * @package Cfb\Emballage
 */

namespace Cfb\Emballage;

use Cfb\Emballage\Admin\AttributeSchema;
use Cfb\Emballage\Admin\PreviewScreen;
use Cfb\Emballage\Admin\ProductFields;
use Cfb\Emballage\Admin\RulesScreen;
use Cfb\Emballage\Admin\SetupScreen;
use Cfb\Emballage\Clp\ClpData;
use Cfb\Emballage\Clp\ProductTab;
use Cfb\Emballage\Clp\SheetJobs;
use Cfb\Emballage\Clp\SheetsScreen;
use Cfb\Emballage\Clp\SheetStore;
use Cfb\Emballage\Clp\Storefront;
use Cfb\Emballage\Help\Backlink;
use Cfb\Emballage\Prop65\OehhaList;
use Cfb\Emballage\Prop65\ProductPanel;
use Cfb\Emballage\Prop65\WarningSymbol;
use Cfb\Emballage\Rules\BundleError;
use Cfb\Emballage\Rules\BundleLoader;
use Cfb\Emballage\Setup\SetupModel;
use Cfb\Emballage\Woo\DisplayAdapter;
use Cfb\Emballage\Woo\EmailAdapter;
use Cfb\Emballage\Woo\FeeAdapter;

/**
 * What every plugin does the same way: declare the WooCommerce features it supports (HPOS,
 * cart and checkout blocks), load its translations, read its rule bundle once, and register
 * the adapters its rules need (fee line, e-mail mention and monthly export when a rule has a
 * fee; product page notice when a rule displays something).
 *
 * Unhappy paths never break the store: without WooCommerce the plugin only shows an admin
 * notice; a bundle that cannot be read (file missing or altered) registers nothing and tells
 * the shop manager in the admin.
 *
 * The build (tools/woo-build.ts) renames the namespace of the core per plugin, so two plugins
 * on the same store each load their own copy of these classes.
 */
final class Plugin {

	/**
	 * Configuration: `file` (main plugin file), `obligation`, `prefix` (ids, hooks, options),
	 * `name` (shown in notices and in the title of the export screen), `bundle` (path of
	 * rules.bundle.json), `setup` (true: setup assistant with countries and activation; the
	 * rules charge nothing before it, then only in the chosen countries), `prop65` (true: "Prop 65"
	 * tab of the product, wizard by group, warning with its symbol and the signal word in bold),
	 * `clp` (true: hazard sheets made from safety data sheets, "Hazard (CLP)" tab of the product;
	 * the official texts are read from `clp.texts.json` next to the bundle), `toys` (true: "Toy
	 * safety (EU)" tab of the product and the official toy warnings before the add to cart
	 * button; the wording is read from `toys.texts.json` next to the bundle), `packaging` (true:
	 * packaging templates, "Packaging" tab of the product, Info-tri block after the add to cart
	 * button and parcel line of the cart; materials and wording read from `packaging.texts.json`),
	 * `site` and `help` (page of the plugin on its site, and help page by language: the "Help and
	 * documentation" link of the admin screens and the optional storefront credit, T429),
	 * `deliveryFee` (true: US retail delivery fees, DeliveryFee\Module in place of the generic
	 * adapters, T227).
	 *
	 * @var array
	 */
	private $config;

	/**
	 * Bundle once read, or the error that stopped it.
	 *
	 * @var array|BundleError|null
	 */
	private $bundle = null;

	/**
	 * Constructor.
	 *
	 * @param array $config See $config.
	 */
	public function __construct( array $config ) {
		$this->config = $config;
	}

	/**
	 * Hooks the plugin into WordPress.
	 *
	 * @param array $config See $config.
	 * @return self
	 */
	public static function boot( array $config ): self {
		$plugin = new self( $config );
		add_action( 'before_woocommerce_init', array( $plugin, 'declareCompatibility' ) );
		add_action( 'init', array( Core::class, 'loadTextdomain' ) );
		add_action( 'woocommerce_loaded', array( $plugin, 'register' ) );
		add_action( 'admin_notices', array( $plugin, 'notices' ) );
		$backlink = Backlink::fromConfig( $config );
		if ( null !== $backlink ) {
			$backlink->register();
		}
		return $plugin;
	}

	/**
	 * HPOS and cart and checkout blocks.
	 */
	public function declareCompatibility(): void {
		if ( class_exists( \Automattic\WooCommerce\Utilities\FeaturesUtil::class ) ) {
			\Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility( 'custom_order_tables', $this->config['file'], true );
			\Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility( 'cart_checkout_blocks', $this->config['file'], true );
		}
	}

	/**
	 * The rule bundle, read once; a BundleError when it cannot be used.
	 *
	 * @return array|BundleError
	 */
	public function bundle() {
		if ( null === $this->bundle ) {
			try {
				$this->bundle = BundleLoader::fromFile( $this->config['bundle'], $this->config['obligation'] );
			} catch ( BundleError $e ) {
				$this->bundle = $e;
			}
		}
		return $this->bundle;
	}

	/**
	 * Adapters the rules need (pure choice, tested by PHPUnit).
	 *
	 * @param array $bundle Rule bundle.
	 * @return string[] Among `fee`, `email`, `export`, `display`.
	 */
	public static function adapters( array $bundle ): array {
		$fee     = false;
		$display = false;
		foreach ( $bundle['rules'] ?? array() as $rule ) {
			$fee     = $fee || ! empty( $rule['fee'] );
			$display = $display || ! empty( $rule['display'] );
		}
		$out = array();
		if ( $fee ) {
			$out[] = 'fee';
			$out[] = 'email';
			if ( ! empty( $bundle['export'] ) ) {
				$out[] = 'export';
			}
		}
		if ( $display ) {
			$out[] = 'display';
		}
		return $out;
	}

	/**
	 * Registers the adapters (`woocommerce_loaded`).
	 */
	public function register(): void {
		$bundle = $this->bundle();
		if ( ! is_array( $bundle ) ) {
			return;
		}
		$prefix = $this->config['prefix'];
		if ( ! empty( $this->config['deliveryFee'] ) ) {
			// US retail delivery fees (T227): its own cart input, answers and screens.
			( new \Cfb\Emballage\DeliveryFee\Module( $bundle, $prefix, $this->config['name'] ) )->register();
			return;
		}
		// With a setup assistant, only the rules the merchant switched on charge or show anything.
		$billable = $bundle;
		if ( ! empty( $this->config['setup'] ) ) {
			$billable['rules'] = SetupModel::billableRules( (array) $bundle['rules'], $this->settings() );
			add_action( 'init', array( $this, 'registerSetup' ) );
		}
		foreach ( self::adapters( $bundle ) as $adapter ) {
			if ( 'fee' === $adapter ) {
				( new FeeAdapter( $billable['rules'] ) )->register();
			} elseif ( 'email' === $adapter ) {
				( new EmailAdapter( $bundle, $prefix ) )->register();
			} elseif ( empty( $this->config['clp'] ) && empty( $this->config['toys'] ) && empty( $this->config['packaging'] ) ) {
				// CLP, toys and packaging: their own block (Clp\Storefront, Toys\Storefront,
				// Packaging\Storefront) replaces the generic notice.
				( new DisplayAdapter( $billable, $prefix, null, $this->displayOptions() ) )->register();
			}
		}
		if ( ! empty( $this->config['prop65'] ) ) {
			add_action( 'init', array( $this, 'registerProp65' ) );
		}
		if ( ! empty( $this->config['clp'] ) ) {
			add_action( 'init', array( $this, 'registerClp' ) );
		}
		if ( ! empty( $this->config['toys'] ) ) {
			add_action( 'init', array( $this, 'registerToys' ) );
		}
		if ( ! empty( $this->config['packaging'] ) ) {
			add_action( 'init', array( $this, 'registerPackaging' ) );
		}
	}

	/**
	 * Packaging: templates screen, product tab, Info-tri block and parcel line (`init`). Data that
	 * cannot be read shows nothing to customers and an error notice in the admin.
	 */
	public function registerPackaging(): void {
		$bundle = $this->bundle();
		if ( ! is_array( $bundle ) ) {
			return;
		}
		$prefix = $this->config['prefix'];
		$name   = $this->config['name'];
		try {
			$data = \Cfb\Emballage\Packaging\PackagingData::fromFile( dirname( $this->config['bundle'] ) . '/packaging.texts.json' );
		} catch ( BundleError $e ) {
			add_action(
				'admin_notices',
				static function () use ( $prefix, $name ) {
					if ( current_user_can( 'manage_woocommerce' ) ) {
						$id = str_replace( '_', '-', $prefix ) . '-data-error';
						/* translators: %s: plugin name. */
						$text = sprintf( __( '%s could not read its list of materials, so it shows nothing to customers for now. Reinstall the plugin; if it happens again, contact support.', 'tribino' ), $name );
						echo '<div class="notice notice-error" id="' . esc_attr( $id ) . '"><p id="' . esc_attr( $id . '-text' ) . '">' . esc_html( $text ) . '</p></div>';
					}
				}
			);
			return;
		}
		$store = new \Cfb\Emballage\Packaging\Store( $prefix, $data );
		( new \Cfb\Emballage\Packaging\Storefront( $prefix, $data, $store, $bundle ) )->register();
		if ( is_admin() ) {
			$settings = new \Cfb\Emballage\Packaging\SettingsScreen( $prefix, $data, $store, $bundle );
			$settings->register();
			$screen = new \Cfb\Emballage\Packaging\TemplatesScreen( $prefix, $data, $store, $settings );
			$screen->register();
			( new \Cfb\Emballage\Packaging\ProductPanel( $prefix, $data, $store, $bundle, $screen ) )->register();
		}
	}

	/**
	 * Toys: the warnings on the product page, the product tab, the column of the product list, its
	 * CSV export (T398) and the warnings by group (`init`). Wording that cannot be read shows nothing to customers and
	 * an error message in the tab and the screen by group.
	 */
	public function registerToys(): void {
		$bundle = $this->bundle();
		if ( ! is_array( $bundle ) ) {
			return;
		}
		try {
			$data = \Cfb\Emballage\Toys\ToyData::fromFile( dirname( $this->config['bundle'] ) . '/toys.texts.json' );
		} catch ( BundleError $e ) {
			$data = null;
		}
		$picto = plugins_url( 'assets/cfb-toy-under-3.svg', $this->config['file'] );
		if ( null !== $data ) {
			( new \Cfb\Emballage\Toys\Storefront( $this->config['prefix'], $data, $bundle, $picto ) )->register();
		}
		$prefix = $this->config['prefix'];
		if ( is_admin() ) {
			( new \Cfb\Emballage\Toys\ProductTab( $prefix, $data, $bundle, $picto ) )->register();
		}
	}

	/**
	 * CLP: hazard sheets, their jobs, their screen and the product tab (`init`). Tables that
	 * cannot be read register the screens with an error message instead of the forms.
	 */
	public function registerClp(): void {
		$prefix = $this->config['prefix'];
		try {
			$data = ClpData::fromFile( dirname( $this->config['bundle'] ) . '/clp.texts.json' );
		} catch ( BundleError $e ) {
			$data = $e;
		}
		$assets = plugins_url( 'assets/', $this->config['file'] );
		$store  = new SheetStore( $prefix );
		$store->register();
		$jobs = new SheetJobs( $prefix );
		$jobs->register();
		if ( $data instanceof ClpData ) {
			( new Storefront( $prefix, $store, $data, $this->bundle(), $assets ) )->register();
		}
		if ( is_admin() ) {
			( new SheetsScreen( $prefix, $data, $store, $jobs, $assets ) )->register();
			( new ProductTab( $prefix, $store, $data instanceof ClpData ? $data : null, $assets ) )->register();
		}
	}

	/**
	 * Options of the product page notice (DisplayAdapter): the Prop 65 symbol and signal word.
	 *
	 * @return array Options.
	 */
	public function displayOptions(): array {
		if ( empty( $this->config['prop65'] ) ) {
			return array();
		}
		return array(
			'lead'     => 'prop65_signal_word',
			'symbols'  => array(
				WarningSymbol::LOGO => static function ( string $id ): string {
					return WarningSymbol::html( $id, __( 'Warning symbol', 'tribino' ) );
				},
			),
			'role'     => 'note',
			'autolink' => true,
			'verbatim' => true,
		);
	}

	/**
	 * Prop 65: tab of the product, column of the product list, wizard by group (`init`).
	 */
	public function registerProp65(): void {
		$bundle = $this->bundle();
		if ( ! is_array( $bundle ) ) {
			return;
		}
		$prefix = $this->config['prefix'];
		// OEHHA list next to the bundle (T325), read on first use; unreadable: names not checked.
		$file  = dirname( $this->config['bundle'] ) . '/oehha.list.json';
		$panel = new ProductPanel(
			$bundle,
			$prefix,
			static function () use ( $file ) {
				return OehhaList::tryFile( $file );
			}
		);
		$panel->register();
	}

	/**
	 * Settings of the setup assistant (defaults before the first save: nothing chosen).
	 *
	 * @return array Array( 'countries' => string[], 'activatedAt' => ?string ).
	 */
	public function settings(): array {
		return SetupScreen::settings( $this->config['prefix'] ) ?? array(
			'countries'   => array(),
			'activatedAt' => null,
		);
	}

	/**
	 * Registers the setup screen, and the product fields and bulk assistant with the attributes
	 * of the chosen countries (`init`: their labels are translated).
	 */
	public function registerSetup(): void {
		$bundle = $this->bundle();
		if ( ! is_array( $bundle ) ) {
			return;
		}
		$prefix = $this->config['prefix'];
		$fields = SetupScreen::attributes( $bundle, $this->settings() );
		$wizard = '';
		if ( $fields ) {
			$schema = new AttributeSchema( $fields );
			( new ProductFields( $schema, $prefix, __( 'Deposit', 'tribino' ) ) )->register();
		}
		( new SetupScreen( $bundle, $prefix, $this->config['name'], $wizard ) )->register();
		if ( in_array( 'fee', self::adapters( $bundle ), true ) ) {
			// Cart preview with the rules of the chosen countries, before the activation too (T321).
			( new PreviewScreen( $bundle, $prefix, $this->config['name'], $this->settings(), $this->displayOptions() ) )->register();
			// Rules of the chosen countries with their sources (T323).
			( new RulesScreen( $bundle, $prefix, $this->config['name'], $this->settings() ) )->register();
		}
	}


	/**
	 * Admin notices: WooCommerce missing, rules unreadable. Shown to those who can act on them.
	 */
	public function notices(): void {
		if ( ! current_user_can( 'activate_plugins' ) && ! current_user_can( 'manage_woocommerce' ) ) {
			return;
		}
		$id = str_replace( '_', '-', $this->config['prefix'] );
		if ( ! class_exists( 'WooCommerce' ) ) {
			/* translators: %s: plugin name. */
			$text = sprintf( __( '%s needs WooCommerce. Install and activate WooCommerce to use it.', 'tribino' ), $this->config['name'] );
			echo '<div class="notice notice-warning" id="' . esc_attr( $id . '-needs-woocommerce' ) . '"><p id="' . esc_attr( $id . '-needs-woocommerce-text' ) . '">' . esc_html( $text ) . '</p></div>';
			return;
		}
		// Reminder on the dashboard and the plugins list only, until the deposit is activated.
		global $pagenow;
		if ( ! empty( $this->config['setup'] ) && in_array( $pagenow, array( 'index.php', 'plugins.php' ), true ) && empty( $this->settings()['activatedAt'] ) && is_array( $this->bundle() ) ) {
			$url = admin_url( 'admin.php?page=' . str_replace( '_', '-', $this->config['prefix'] ) );
			/* translators: %s: plugin name. */
			$text = sprintf( __( '%s is installed but charges nothing yet.', 'tribino' ), $this->config['name'] );
			echo '<div class="notice notice-info" id="' . esc_attr( $id . '-setup-notice' ) . '"><p id="' . esc_attr( $id . '-setup-notice-text' ) . '">' . esc_html( $text ) . ' <a id="' . esc_attr( $id . '-setup-notice-link' ) . '" href="' . esc_url( $url ) . '">' . esc_html__( 'Finish the setup', 'tribino' ) . '</a></p></div>';
		}
		// Deposit of a chosen country in another currency: nothing charged there (T324).
		if ( ! empty( $this->config['setup'] ) && in_array( $pagenow, array( 'index.php', 'plugins.php' ), true ) && is_array( $this->bundle() ) && current_user_can( 'manage_woocommerce' ) ) {
			echo SetupScreen::currencyNotice( $this->bundle(), $this->settings(), $this->config['prefix'], $this->config['name'], $id . '-currency-notice' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- currencyNotice() escapes each part.
			// Countdown of a chosen country whose deposit starts later (T138).
			echo SetupScreen::preparingNotice( $this->bundle(), $this->settings(), $this->config['prefix'], $this->config['name'], $id . '-preparing-notice' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- preparingNotice() escapes each part.
		}
		if ( $this->bundle() instanceof BundleError ) {
			/* translators: %s: plugin name. */
			$text = sprintf( __( '%s could not read its rules, so it adds nothing to your store for now. Reinstall the plugin; if it happens again, contact support.', 'tribino' ), $this->config['name'] );
			echo '<div class="notice notice-error" id="' . esc_attr( $id . '-rules-error' ) . '"><p id="' . esc_attr( $id . '-rules-error-text' ) . '">' . esc_html( $text ) . '</p></div>';
		}
	}
}
