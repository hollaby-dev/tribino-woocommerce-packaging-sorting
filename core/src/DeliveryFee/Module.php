<?php
/**
 * The US retail delivery fee plugin: checkout, answers, exemptions (docs/apps/A4-frais-livraison-us.md).
 *
 * @package Cfb\Emballage
 */

namespace Cfb\Emballage\DeliveryFee;

use Cfb\Emballage\Admin\AttributeSchema;
use Cfb\Emballage\Admin\ProductFields;
use Cfb\Emballage\Woo\FeeAdapter;

/**
 * Wires the plugin into WooCommerce, in place of the generic adapters of the core:
 * - the fee line through FeeAdapter (classic checkout and checkout block, same hook), with the
 *   rules of the states answered "I charge it" only, and the cart input of DeliveryCart;
 * - the home screen (two questions, state by state), the exemptions screen and the product field;
 * - a reminder on the dashboard and the plugins list until the questions are answered.
 *
 * The generic e-mail mention and monthly export of the deposit are not registered: the fee line
 * already shows in the e-mails with its legal name, and the period reports are T228.
 */
final class Module {

	/**
	 * Rule bundle.
	 *
	 * @var array
	 */
	private $bundle;

	/**
	 * Prefix.
	 *
	 * @var string
	 */
	private $prefix;

	/**
	 * Plugin name.
	 *
	 * @var string
	 */
	private $name;

	/**
	 * Exemptions store.
	 *
	 * @var Exemptions
	 */
	private $exemptions;

	/**
	 * Module of one plugin.
	 *
	 * @param array  $bundle Rule bundle.
	 * @param string $prefix Prefix (`cfb_rdf`).
	 * @param string $name   Plugin name.
	 */
	public function __construct( array $bundle, string $prefix, string $name ) {
		$this->bundle     = $bundle;
		$this->prefix     = $prefix;
		$this->name       = $name;
		$this->exemptions = new Exemptions( $prefix );
	}

	/**
	 * Rules of the plugin.
	 *
	 * @return array CompiledRule list.
	 */
	public function rules(): array {
		return (array) ( $this->bundle['rules'] ?? array() );
	}

	/**
	 * States of the plugin, in the order of the bundle.
	 *
	 * @return string[] Codes.
	 */
	public function states(): array {
		return array_keys( States::rulesByState( $this->rules() ) );
	}

	/**
	 * Answers of the merchant, null before the first save.
	 *
	 * @return array|null See Answers::fromOption().
	 */
	public function settings(): ?array {
		return Answers::fromOption( get_option( $this->prefix . '_settings', null ), $this->states() );
	}

	/**
	 * Rules charged at checkout.
	 *
	 * @return array CompiledRule list.
	 */
	public function chargedRules(): array {
		return Answers::rulesIn( $this->rules(), $this->settings(), array( Answers::CHARGE ) );
	}

	/**
	 * Hooks (`woocommerce_loaded`).
	 */
	public function register(): void {
		$fields = Exemptions::fields( $this->rules() );
		( new FeeAdapter( array( $this, 'chargedRules' ), new DeliveryCart( $fields, array( $this->exemptions, 'groups' ) ) ) )->register();
		add_action( 'init', array( $this, 'registerAdmin' ) );
		add_action( 'admin_notices', array( $this, 'notice' ) );
	}

	/**
	 * Screens and product field (`init`: their texts are translated).
	 */
	public function registerAdmin(): void {
		if ( ! is_admin() ) {
			return;
		}
		$home       = new HomeScreen( $this, $this->exemptions );
		$exemptions = new ExemptionsScreen( $this, $this->exemptions );
		$home->register();
		$exemptions->register();
		$fields = $this->productFields();
		if ( $fields ) {
			( new ProductFields( new AttributeSchema( $fields ), $this->prefix, __( 'Retail delivery fee', 'tribino' ) ) )->register();
		}
	}

	/**
	 * Fields of the product screen: one per state with an exemption.
	 *
	 * @return array Key => AttributeSchema field.
	 */
	public function productFields(): array {
		$out = array();
		foreach ( Exemptions::fields( $this->rules() ) as $state => $f ) {
			if ( 'boolean' === $f['type'] ) {
				$out[ $f['attribute'] ] = array(
					'type'  => 'boolean',
					/* translators: %s: US state, such as Colorado. */
					'label' => sprintf( __( 'Exempt from the %s fee', 'tribino' ), Labels::state( $state ) ),
					'help'  => __( 'Only for a product you know is exempt. Products that are not taxed (tax status or Zero rate class) are left out already.', 'tribino' ),
				);
				continue;
			}
			$options = array();
			foreach ( array_merge( $f['excluded'], $f['counted'] ) as $code ) {
				$options[ $code ] = Labels::category( $code );
			}
			$out[ $f['attribute'] ] = array(
				'type'    => 'choice',
				/* translators: %s: US state, such as Minnesota. */
				'label'   => sprintf( __( '%s category', 'tribino' ), Labels::state( $state ) ),
				'options' => $options,
				'help'    => __( 'Exempt categories are left out of the order threshold. Clothing counts toward it even when not taxed.', 'tribino' ),
			);
		}
		return $out;
	}

	/**
	 * Prefix.
	 *
	 * @return string Prefix.
	 */
	public function prefix(): string {
		return $this->prefix;
	}

	/**
	 * Plugin name.
	 *
	 * @return string Name.
	 */
	public function name(): string {
		return $this->name;
	}

	/**
	 * Slug of the home screen; the other screens add a suffix (`cfb-rdf-exemptions`), so the help
	 * link of the core (Help\Backlink) shows on all of them.
	 *
	 * @return string Slug.
	 */
	public function slug(): string {
		return str_replace( '_', '-', $this->prefix );
	}

	/**
	 * Currency of the fees (USD), from the rules.
	 *
	 * @return string Currency code, '' without rules.
	 */
	public function currency(): string {
		foreach ( $this->rules() as $rule ) {
			if ( ! empty( $rule['fee']['currency'] ) ) {
				return (string) $rule['fee']['currency'];
			}
		}
		return '';
	}

	/**
	 * Tax plugins that may already add the fee, and the states whose fee one of them adds for sure.
	 *
	 * @return array Array( 'names' => string[], 'added' => state => plugin name ).
	 */
	public static function taxPlugins(): array {
		$names = TaxPlugins::detect( TaxPlugins::active() );
		return array(
			'names' => $names,
			'added' => TaxPlugins::addedFees( $names, TaxPlugins::hookedFilters() ),
		);
	}

	/**
	 * Nonce field with its own id: several forms of a screen each carry one, so the `id` of
	 * `wp_nonce_field()` (its name) would repeat; the referer field is not needed.
	 *
	 * @param string $id     HTML id.
	 * @param string $action Nonce action.
	 * @param string $name   Field name.
	 * @return string HTML.
	 */
	public static function nonceInput( string $id, string $action, string $name ): string {
		return '<input type="hidden" id="' . esc_attr( $id ) . '" name="' . esc_attr( $name ) . '" value="' . esc_attr( wp_create_nonce( $action ) ) . '">';
	}

	/**
	 * Reminder until the questions are answered, on the dashboard and the plugins list.
	 */
	public function notice(): void {
		global $pagenow;
		if ( ! current_user_can( 'manage_woocommerce' ) || ! in_array( $pagenow, array( 'index.php', 'plugins.php' ), true ) || null !== $this->settings() ) {
			return;
		}
		$id  = $this->slug() . '-setup-notice';
		$url = admin_url( 'admin.php?page=' . $this->slug() );
		/* translators: %s: plugin name. */
		$text = sprintf( __( '%s is installed but charges nothing yet.', 'tribino' ), $this->name );
		echo '<div class="notice notice-info" id="' . esc_attr( $id ) . '"><p id="' . esc_attr( $id . '-text' ) . '">' . esc_html( $text ) . ' <a id="' . esc_attr( $id . '-link' ) . '" href="' . esc_url( $url ) . '">' . esc_html__( 'Answer two questions', 'tribino' ) . '</a></p></div>';
	}
}
