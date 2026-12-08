<?php
/**
 * Links from the plugin to its own site: help link in the admin screens, optional storefront credit.
 *
 * @package Cfb\Emballage
 */

namespace Cfb\Emballage\Help;

/**
 * Two links, shared by the five plugins (T429).
 *
 * In the admin: on every screen of the plugin, a "Help and documentation" link to the help page of
 * the plugin on its own site, and the one setting of the credit link. In the storefront: a
 * "Compliance information by <name>" link in the footer, shown only when the merchant ticked the
 * setting, which is off until then (WordPress.org plugin guidelines, number 10: no public link
 * without an explicit choice of the site owner). Every element has an id.
 */
final class Backlink {

	/**
	 * Option suffix of the credit choice: "1" when the merchant ticked it.
	 */
	const OPTION = '_credit_link';

	/**
	 * Option prefix of the plugin, such as `cfb_consigne`.
	 *
	 * @var string
	 */
	private $prefix;

	/**
	 * Plugin name, such as "Leergo".
	 *
	 * @var string
	 */
	private $name;

	/**
	 * Page of the plugin on its site, such as https://hollaby.com/leergo/.
	 *
	 * @var string
	 */
	private $site;

	/**
	 * Help page by language code ("en" is required).
	 *
	 * @var array
	 */
	private $help;

	/**
	 * Constructor.
	 *
	 * @param string $prefix Option prefix of the plugin.
	 * @param string $name   Plugin name.
	 * @param string $site   Page of the plugin on its site.
	 * @param array  $help   Help page by language code.
	 */
	public function __construct( string $prefix, string $name, string $site, array $help ) {
		$this->prefix = $prefix;
		$this->name   = $name;
		$this->site   = $site;
		$this->help   = $help;
	}

	/**
	 * From the configuration of Plugin::boot(), or null when it carries no `site`.
	 *
	 * @param array $config Configuration of the plugin.
	 * @return self|null
	 */
	public static function fromConfig( array $config ): ?self {
		if ( empty( $config['site'] ) || empty( $config['help']['en'] ) ) {
			return null;
		}
		return new self( (string) $config['prefix'], (string) $config['name'], (string) $config['site'], (array) $config['help'] );
	}

	/**
	 * Hooks the admin footer, the save of the choice and the storefront footer.
	 */
	public function register(): void {
		add_action( 'in_admin_footer', array( $this, 'adminFooter' ) );
		add_action( 'admin_post_' . $this->prefix . '_credit', array( $this, 'save' ) );
		add_action( 'wp_footer', array( $this, 'storefrontFooter' ) );
	}

	/**
	 * Whether the stored choice switches the credit link on: only an explicit "1".
	 *
	 * @param mixed $stored Value of the option (false when it was never saved).
	 * @return bool
	 */
	public static function isEnabled( $stored ): bool {
		return '1' === (string) $stored;
	}

	/**
	 * Help page for a locale such as "de_DE": its language, else English.
	 *
	 * @param string $locale Locale.
	 * @return string URL.
	 */
	public function helpUrl( string $locale ): string {
		$lang = strtolower( substr( $locale, 0, 2 ) );
		return (string) ( $this->help[ $lang ] ?? $this->help['en'] );
	}

	/**
	 * Whether a `page` of the admin is a screen of this plugin: its slug is the prefix with dashes,
	 * alone or followed by a suffix (`cfb-consigne-rules`).
	 *
	 * @param string $page Value of `page`.
	 * @return bool
	 */
	public function isOwnPage( string $page ): bool {
		$slug = str_replace( '_', '-', $this->prefix );
		return $page === $slug || 0 === strpos( $page, $slug . '-' );
	}

	/**
	 * Credit link of the storefront footer, empty when the choice is off.
	 *
	 * @param mixed $stored Value of the option.
	 * @return string HTML.
	 */
	public function creditHtml( $stored ): string {
		if ( ! self::isEnabled( $stored ) ) {
			return '';
		}
		$id = str_replace( '_', '-', $this->prefix ) . '-credit';
		/* translators: %s: plugin name, such as "Leergo". */
		$text = sprintf( __( 'Compliance information by %s', 'tribino' ), $this->name );
		return '<p class="cfb-credit" id="' . esc_attr( $id ) . '"><a id="' . esc_attr( $id . '-link' ) . '" href="' . esc_url( $this->site ) . '" target="_blank" rel="noopener">' . esc_html( $text ) . '</a></p>';
	}

	/**
	 * Help link and credit choice, below the content of the admin screens of the plugin.
	 *
	 * @param string $locale  Locale of the user.
	 * @param mixed  $stored  Value of the credit option.
	 * @param string $action  URL of admin-post.php with the action.
	 * @param string $nonce   Nonce field (HTML).
	 * @param bool   $saved   Whether the choice was just saved.
	 * @return string HTML.
	 */
	public function adminHtml( string $locale, $stored, string $action, string $nonce, bool $saved ): string {
		$id = str_replace( '_', '-', $this->prefix ) . '-help';
		/* translators: %s: plugin name, such as "Leergo". */
		$credit = sprintf( __( 'Show a small link "Compliance information by %s" in the footer of my store', 'tribino' ), $this->name );
		$html   = '<div class="cfb-help-footer" id="' . esc_attr( $id ) . '" style="margin:24px 20px 0 0;padding-top:12px;border-top:1px solid #dcdcde;">';
		$html  .= '<p id="' . esc_attr( $id . '-row' ) . '"><a id="' . esc_attr( $id . '-link' ) . '" href="' . esc_url( $this->helpUrl( $locale ) ) . '" target="_blank" rel="noopener">' . esc_html__( 'Help and documentation', 'tribino' ) . '<span class="screen-reader-text" id="' . esc_attr( $id . '-new-tab' ) . '"> ' . esc_html__( '(opens in a new tab)', 'tribino' ) . '</span></a></p>';
		$html  .= '<form method="post" action="' . esc_url( $action ) . '" id="' . esc_attr( $id . '-credit-form' ) . '">' . $nonce;
		$html  .= '<p id="' . esc_attr( $id . '-credit-row' ) . '"><label id="' . esc_attr( $id . '-credit-label' ) . '"><input type="checkbox" name="credit" value="1" id="' . esc_attr( $id . '-credit' ) . '"' . ( self::isEnabled( $stored ) ? ' checked="checked"' : '' ) . '> ' . esc_html( $credit ) . '</label> ';
		$html  .= '<button type="submit" class="button button-small" id="' . esc_attr( $id . '-credit-save' ) . '">' . esc_html__( 'Save', 'tribino' ) . '</button></p>';
		$html  .= '<p class="description" id="' . esc_attr( $id . '-credit-help' ) . '">' . esc_html__( 'Off unless you tick it. The link is optional and changes nothing else on your store.', 'tribino' ) . '</p>';
		if ( $saved ) {
			$html .= '<p role="status" id="' . esc_attr( $id . '-credit-saved' ) . '">' . esc_html__( 'Saved.', 'tribino' ) . '</p>';
		}
		return $html . '</form></div>';
	}

	/**
	 * `in_admin_footer`: the block, on the screens of this plugin for those who manage the shop.
	 */
	public function adminFooter(): void {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- only reads which screen is shown.
		$page = isset( $_GET['page'] ) ? sanitize_key( wp_unslash( $_GET['page'] ) ) : '';
		if ( ! $this->isOwnPage( $page ) || ! current_user_can( 'manage_woocommerce' ) ) {
			return;
		}
		$nonce = wp_nonce_field( $this->prefix . '_credit', '_wpnonce', true, false );
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- display of a saved notice only.
		$saved = isset( $_GET['cfb_credit'] );
		echo $this->adminHtml( get_user_locale(), get_option( $this->prefix . self::OPTION ), admin_url( 'admin-post.php?action=' . $this->prefix . '_credit&back=' . rawurlencode( $page ) ), $nonce, $saved ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- adminHtml() escapes each part.
	}

	/**
	 * `admin-post.php?action=<prefix>_credit`: saves the choice, back to the screen.
	 */
	public function save(): void {
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			wp_die( esc_html__( 'You are not allowed to change the store settings.', 'tribino' ), '', array( 'response' => 403 ) );
		}
		check_admin_referer( $this->prefix . '_credit' );
		update_option( $this->prefix . self::OPTION, isset( $_POST['credit'] ) && '1' === $_POST['credit'] ? '1' : '0', false );
		$back = isset( $_GET['back'] ) ? sanitize_key( wp_unslash( $_GET['back'] ) ) : '';
		if ( ! $this->isOwnPage( $back ) ) {
			$back = str_replace( '_', '-', $this->prefix );
		}
		wp_safe_redirect( admin_url( 'admin.php?page=' . $back . '&cfb_credit=1' ) );
		exit;
	}

	/**
	 * `wp_footer`: the credit link, only when the merchant ticked it.
	 */
	public function storefrontFooter(): void {
		echo $this->creditHtml( get_option( $this->prefix . self::OPTION ) ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- creditHtml() escapes each part.
	}
}
