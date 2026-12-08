<?php
/**
 * "Packaging templates" screen (T223).
 *
 * @package Cfb\Emballage
 */

namespace Cfb\Emballage\Packaging;

/**
 * Products > Packaging templates, three tabs: the templates (list, create, edit with dated
 * versions, duplicate, delete, apply to products selected in the product list, update the products
 * that show an older version), the shipping packaging and "Rules and export" (SettingsScreen).
 * Successful posts redirect with a message; a refused form is shown again with its reasons beside
 * the save button and what was typed kept.
 */
final class TemplatesScreen {

	/**
	 * Prefix.
	 *
	 * @var string
	 */
	private $prefix;

	/**
	 * Materials and wording.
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
	 * Shipping and rules tabs.
	 *
	 * @var SettingsScreen
	 */
	private $settings;

	/**
	 * Draft refused in this request, with its check.
	 *
	 * @var array|null
	 */
	private $refused = null;

	/**
	 * Screen of a plugin.
	 *
	 * @param string         $prefix   Prefix.
	 * @param PackagingData  $data     Materials.
	 * @param Store          $store    Storage.
	 * @param SettingsScreen $settings Other tabs.
	 */
	public function __construct( string $prefix, PackagingData $data, Store $store, SettingsScreen $settings ) {
		$this->prefix   = $prefix;
		$this->data     = $data;
		$this->store    = $store;
		$this->settings = $settings;
	}

	/**
	 * Hooks.
	 */
	public function register(): void {
		add_action( 'admin_menu', array( $this, 'menu' ), 62 );
	}

	/**
	 * Slug of the screen.
	 *
	 * @param string $prefix Prefix.
	 * @return string Slug.
	 */
	public static function slugOf( string $prefix ): string {
		return str_replace( '_', '-', $prefix );
	}

	/**
	 * Address of a view.
	 *
	 * @param string $prefix Prefix.
	 * @param array  $args   Query arguments.
	 * @return string Address.
	 */
	public static function url( string $prefix, array $args = array() ): string {
		return add_query_arg( array( 'page' => self::slugOf( $prefix ) ) + $args, admin_url( 'edit.php?post_type=product' ) );
	}

	/**
	 * Menu entry under Products.
	 */
	public function menu(): void {
		$hook = add_submenu_page( 'edit.php?post_type=product', __( 'Packaging templates', 'tribino' ), __( 'Packaging', 'tribino' ), 'manage_woocommerce', self::slugOf( $this->prefix ), array( $this, 'render' ) );
		if ( $hook ) {
			add_action( 'load-' . $hook, array( $this, 'handlePost' ) );
		}
	}

	/**
	 * Language of the admin texts read from the data.
	 *
	 * @return string `en` or `de`.
	 */
	private function lang(): string {
		return $this->data->adminLang( (string) get_user_locale() );
	}

	/**
	 * Redirects and stops.
	 *
	 * @param array $args Query arguments.
	 */
	private function go( array $args ): void {
		wp_safe_redirect( self::url( $this->prefix, $args ) );
		exit;
	}

	/**
	 * Nonce field.
	 *
	 * @return string HTML.
	 */
	public function nonce(): string {
		return wp_nonce_field( $this->prefix . '_screen', $this->prefix . '_nonce', false, false );
	}

	/**
	 * Posts of the screen (`load-` hook).
	 */
	public function handlePost(): void {
		if ( ! isset( $_SERVER['REQUEST_METHOD'] ) || 'POST' !== $_SERVER['REQUEST_METHOD'] ) {
			return;
		}
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			wp_die( esc_html__( 'You are not allowed to change products.', 'tribino' ), 403 );
		}
		check_admin_referer( $this->prefix . '_screen', $this->prefix . '_nonce' );
		$post = (array) wp_unslash( $_POST ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- each value is sanitised where it is read.
		$do   = sanitize_key( (string) ( $post['cfb_do'] ?? '' ) );
		if ( 'shipping' === $do ) {
			$this->settings->saveShipping( $post );
			return;
		}
		$all = $this->store->templates()['templates'];
		$tid = sanitize_key( (string) ( $post['tpl'] ?? '' ) );
		$t   = $all[ $tid ] ?? null;
		if ( 'save' === $do && '' !== $tid && null === $t ) {
			$this->go( array( 'msg' => 'gone' ) );
		}
		if ( 'save' === $do ) {
			$this->save( $post, $t, $all );
		} elseif ( 'delete' === $do && null !== $t ) {
			$this->store->deleteTemplate( $tid );
			$this->go(
				array(
					'msg'  => 'deleted',
					'name' => rawurlencode( $t['name'] ),
				)
			);
		}
		if ( in_array( $do, array( 'delete', 'update', 'apply' ), true ) ) {
			$this->go( array( 'msg' => 'gone' ) );
		}
	}



	/**
	 * Draft of the form.
	 *
	 * @param array $post Request.
	 * @return array Draft.
	 */
	private function draftOf( array $post ): array {
		return array(
			'name'          => PartsForm::text( $post['name'] ?? '', 120 ),
			'noPackaging'   => ! empty( $post['loose'] ),
			'glassBeverage' => ! empty( $post['glass'] ),
			'parts'         => PartsForm::fromPost( (array) ( $post['parts'] ?? array() ), true, Templates::MAX_PARTS ),
			'change'        => 'new' === ( $post['change'] ?? '' ) ? 'new' : 'fix',
			'since'         => PartsForm::text( $post['since'] ?? '', 10 ),
		);
	}

	/**
	 * Saves a template, or keeps the form with its reasons.
	 *
	 * @param array      $post Request.
	 * @param array|null $t    Template edited.
	 * @param array      $all  Templates.
	 */
	private function save( array $post, ?array $t, array $all ): void {
		$d     = $this->draftOf( $post );
		$names = array();
		foreach ( $all as $id => $other ) {
			if ( null === $t || $id !== $t['id'] ) {
				$names[] = $other['name'];
			}
		}
		$check = Templates::check(
			$d,
			array(
				'today'     => \Cfb\Emballage\Clock::today(),
				'existing'  => $t,
				'names'     => $names,
				'requested' => $this->data->requested(),
			)
		);
		$extra = Templates::infoTriIssues( $d );
		foreach ( $d['parts'] as $p ) {
			if ( '' !== $p['material'] && ! $this->data->isMaterial( $p['material'] ) ) {
				$check['errors'][] = array(
					'key'    => 'emballage.issue.part_material_missing',
					'params' => array( 'n' => '?' ),
				);
			}
		}
		$errors = array_merge( $check['errors'], $extra['errors'] );
		if ( array() !== $errors ) {
			$this->refused = array(
				'draft'    => $d,
				'tpl'      => null !== $t ? $t['id'] : '',
				'errors'   => $errors,
				'warnings' => array_merge( $check['warnings'], $extra['warnings'] ),
			);
			return;
		}
		$saved = Templates::fromDraft( $d, $t, Templates::newId( (int) floor( microtime( true ) * 1000 ), wp_rand( 0, 1679615 ) ) );
		$ok    = $this->store->saveTemplate( $saved );
		$args  = array(
			'msg'  => $ok ? 'saved' : 'not_saved',
			'name' => rawurlencode( $saved['name'] ),
		);
		// Warnings of a saved template (parts asked from the manufacturer, Info-tri to check) stay
		// under the "saved" message: the WooCommerce form has no live check like the Shopify one.
		$warn = $ok ? self::warningsArg( array_merge( $check['warnings'], $extra['warnings'] ) ) : '';
		if ( '' !== $warn ) {
			$args['warn'] = $warn;
		}
		$this->go( $args );
	}

	/**
	 * Screen.
	 */
	public function render(): void {
		$id = self::slugOf( $this->prefix );
		echo '<div class="wrap cfb-pk" id="' . esc_attr( $id ) . '">';
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			echo '<p id="' . esc_attr( $id . '-denied' ) . '">' . esc_html__( 'You are not allowed to change products.', 'tribino' ) . '</p></div>';
			return;
		}
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- views only; posts check the nonce.
		$get  = (array) wp_unslash( $_GET );
		$tab  = sanitize_key( (string) ( $get['tab'] ?? 'templates' ) );
		$view = sanitize_key( (string) ( $get['view'] ?? '' ) );
		// phpcs:enable
		echo '<h1 id="' . esc_attr( $id . '-title' ) . '">' . esc_html__( 'Packaging templates', 'tribino' ) . '</h1>';
		$this->tabs( $id, $tab );
		$this->message( $id, $get );
		if ( 'shipping' === $tab ) {
			$this->settings->renderShipping( $id . '-shipping', $this );
		} elseif ( 'rules' === $tab ) {
			$this->settings->renderRules( $id . '-rules' );
		} else {
			$all = $this->store->templates();
			$tid = sanitize_key( (string) ( $get['tpl'] ?? '' ) );
			$t   = $all['templates'][ $tid ] ?? null;
			if ( null !== $this->refused ) {
				$this->renderEdit( $id . '-edit', $this->refused['draft'], $all['templates'][ $this->refused['tpl'] ] ?? null, $this->refused );
			} elseif ( 'new' === $view ) {
				$this->renderEdit( $id . '-edit', self::blank(), null, null );
			} elseif ( 'edit' === $view && null !== $t ) {
				$this->renderEdit( $id . '-edit', self::draftOfTemplate( $t ), $t, null );
			} elseif ( 'copy' === $view && null !== $t ) {
				$d = self::draftOfTemplate( $t );
				/* translators: %s: template name. */
				$d['name']   = sprintf( __( '%s (copy)', 'tribino' ), $t['name'] );
				$d['change'] = 'new';
				$this->renderEdit( $id . '-edit', $d, null, null );
			} elseif ( 'delete' === $view && null !== $t ) {
				$this->renderDelete( $id . '-delete', $t );
			} else {
				$this->renderList( $id . '-list', $all );
			}
		}
		echo '<style id="' . esc_attr( $id . '-style' ) . '">' . self::css() . '</style>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- static CSS.
		echo '<script id="' . esc_attr( $id . '-script' ) . '">' . PartsForm::script() . '</script>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- static script.
		echo '</div>';
	}

	/**
	 * Draft of a new template.
	 *
	 * @return array Draft.
	 */
	private static function blank(): array {
		return array(
			'name'          => '',
			'noPackaging'   => false,
			'glassBeverage' => false,
			'parts'         => array(),
			'change'        => 'new',
			'since'         => \Cfb\Emballage\Clock::today(),
		);
	}

	/**
	 * Draft of an existing template (correction of the version in use by default).
	 *
	 * @param array $t Template.
	 * @return array Draft.
	 */
	private static function draftOfTemplate( array $t ): array {
		$v = Templates::current( $t );
		return array(
			'name'          => $t['name'],
			'noPackaging'   => $v['noPackaging'],
			'glassBeverage' => $v['glassBeverage'],
			'parts'         => $v['parts'],
			'change'        => 'fix',
			'since'         => \Cfb\Emballage\Clock::today(),
		);
	}

	/**
	 * Tabs of the screen.
	 *
	 * @param string $id  Id base.
	 * @param string $tab Active tab.
	 */
	private function tabs( string $id, string $tab ): void {
		$tabs = array(
			'templates' => __( 'Templates', 'tribino' ),
			'shipping'  => __( 'Shipping packaging', 'tribino' ),
			'rules'     => \Cfb\Emballage\Core::pro() ? __( 'Rules and export', 'tribino' ) : __( 'Rules', 'tribino' ),
		);
		echo '<nav class="nav-tab-wrapper" id="' . esc_attr( $id . '-tabs' ) . '" aria-label="' . esc_attr__( 'Packaging', 'tribino' ) . '">';
		foreach ( $tabs as $key => $label ) {
			$active = $key === $tab || ( 'templates' === $key && ! isset( $tabs[ $tab ] ) );
			echo '<a class="nav-tab' . ( $active ? ' nav-tab-active' : '' ) . '" id="' . esc_attr( $id . '-tab-' . $key ) . '" href="' . esc_url( self::url( $this->prefix, array( 'tab' => $key ) ) ) . '"' . ( $active ? ' aria-current="page"' : '' ) . '>' . esc_html( $label ) . '</a>';
		}
		echo '</nav>';
	}

	/**
	 * Message after a post.
	 *
	 * @param string $id  Id base.
	 * @param array  $get Query.
	 */
	private function message( string $id, array $get ): void {
		$msg  = sanitize_key( (string) ( $get['msg'] ?? '' ) );
		$name = PartsForm::text( rawurldecode( (string) ( $get['name'] ?? '' ) ), 120 );
		$n    = absint( $get['n'] ?? 0 );
		$left = absint( $get['left'] ?? 0 );
		$type = 'success';
		switch ( $msg ) {
			case 'saved':
				/* translators: %s: template name. */
				$text = sprintf( __( 'Template "%s" saved.', 'tribino' ), $name );
				break;
			case 'not_saved':
				$text = __( 'The template could not be saved. Try again; if it happens again, contact support.', 'tribino' );
				$type = 'error';
				break;
			case 'deleted':
				/* translators: %s: template name. */
				$text = sprintf( __( 'Template "%s" deleted. Products keep the packaging already written.', 'tribino' ), $name );
				break;
			case 'updated':
				/* translators: %d: number of products. */
				$text = sprintf( _n( 'Current version written to %d product.', 'Current version written to %d products.', $n, 'tribino' ), $n );
				if ( $left > 0 ) {
					/* translators: %d: number of products. */
					$text .= ' ' . sprintf( _n( '%d product is left: update again to finish.', '%d products are left: update again to finish.', $left, 'tribino' ), $left );
					$type  = 'warning';
				}
				break;
			case 'applied':
				/* translators: 1: number of products, 2: template name. */
				$text = sprintf( _n( 'Packaging "%2$s" written to %1$d product.', 'Packaging "%2$s" written to %1$d products.', $n, 'tribino' ), $n, $name );
				break;
			case 'gone':
				$text = __( 'This template no longer exists. It may have been deleted in another window.', 'tribino' );
				$type = 'error';
				break;
			case 'shipping_saved':
				$text = __( 'Shipping packaging saved. The cart picks from it by cart weight.', 'tribino' );
				break;
			case 'shipping_removed':
				$text = __( 'Shipping packaging removed: the cart no longer shows the parcel line.', 'tribino' );
				break;
			default:
				return;
		}
		echo '<div class="notice notice-' . esc_attr( $type ) . '" id="' . esc_attr( $id . '-message' ) . '" role="' . ( 'error' === $type ? 'alert' : 'status' ) . '"><p id="' . esc_attr( $id . '-message-text' ) . '">' . esc_html( $text ) . '</p></div>';
		if ( 'saved' === $msg ) {
			self::issues( $id . '-message-warnings', self::warningsFromArg( (string) ( $get['warn'] ?? '' ) ), 'warning' );
		}
	}

	/**
	 * Warnings that a saved template carries to the next screen.
	 *
	 * @var array Key => true when it has a number of part or parts.
	 */
	const CARRIED = array(
		'emballage.issue.requested'               => true,
		'emballage.issue.requested.one'           => false,
		'emballage.issue.infotri_missing'         => false,
		'emballage.issue.infotri_line_incomplete' => true,
		'emballage.issue.infotri_line_no_colon'   => true,
	);

	/**
	 * Warnings as a query argument: `infotri_line_no_colon:2,requested.one`.
	 *
	 * @param array $warnings Issues (`key`, `params`).
	 * @return string Argument, '' when none can be carried.
	 */
	public static function warningsArg( array $warnings ): string {
		$out = array();
		foreach ( $warnings as $w ) {
			$key = (string) ( $w['key'] ?? '' );
			if ( ! isset( self::CARRIED[ $key ] ) ) {
				continue;
			}
			$n     = (string) ( $w['params']['n'] ?? '' );
			$out[] = substr( $key, strlen( 'emballage.issue.' ) ) . ( self::CARRIED[ $key ] && 1 === preg_match( '/^\d{1,3}$/', $n ) ? ':' . $n : '' );
		}
		return implode( ',', array_slice( array_unique( $out ), 0, 25 ) );
	}

	/**
	 * Warnings read back from the query argument; anything else is dropped.
	 *
	 * @param string $arg Argument.
	 * @return array Issues (`key`, `params`).
	 */
	public static function warningsFromArg( string $arg ): array {
		$out = array();
		foreach ( array_slice( explode( ',', $arg ), 0, 25 ) as $item ) {
			if ( 1 !== preg_match( '/^([a-z_.]+)(?::(\d{1,3}))?$/', $item, $m ) ) {
				continue;
			}
			$key = 'emballage.issue.' . $m[1];
			if ( ! isset( self::CARRIED[ $key ] ) || ( self::CARRIED[ $key ] && ! isset( $m[2] ) ) ) {
				continue;
			}
			$out[] = array(
				'key'    => $key,
				'params' => self::CARRIED[ $key ] ? array( 'n' => $m[2] ) : array(),
			);
		}
		return $out;
	}

	/**
	 * Summary of a version: "Bottle (PET), Cap (requested)".
	 *
	 * @param array $v Version.
	 * @return string Text.
	 */
	private function partsSummary( array $v ): string {
		if ( $v['noPackaging'] ) {
			return __( 'No packaging (sold loose)', 'tribino' );
		}
		$out = array();
		foreach ( $v['parts'] as $p ) {
			$out[] = $p['name'] . ' (' . ( $p['material'] === $this->data->requested() ? __( 'requested', 'tribino' ) : strtoupper( $p['material'] ) ) . ')';
		}
		return implode( ', ', $out );
	}

	/**
	 * Date in the format of the site.
	 *
	 * @param string $iso YYYY-MM-DD.
	 * @return string Date.
	 */
	public static function day( string $iso ): string {
		return Templates::isIsoDate( $iso ) ? \Cfb\Emballage\Clock::formatDay( $iso ) : $iso;
	}

	/**
	 * List of the templates.
	 *
	 * @param string $id  Id base.
	 * @param array  $all Result of Store::templates().
	 */
	private function renderList( string $id, array $all ): void {
		$templates = $all['templates'];
		$raw       = Store::rawItems();
		$usage     = Templates::usage( Store::usageItems( $raw ), $templates );
		$cover     = Store::coverage( $raw );
		$new       = self::url( $this->prefix, array( 'view' => 'new' ) );
		echo '<p class="cfb-pk-provisional" id="' . esc_attr( $id . '-provisional' ) . '">' . esc_html__( 'Materials follow the EU packaging material families of Decision 97/129/EC. The EU has not adopted the harmonised sorting label yet (PPWR Article 12(6)); Tribino will map your materials to the official list once it is published.', 'tribino' ) . '</p>';
		if ( $all['unreadable'] > 0 ) {
			/* translators: %d: number of templates. */
			echo '<div class="notice notice-warning inline" id="' . esc_attr( $id . '-unreadable' ) . '"><p id="' . esc_attr( $id . '-unreadable-text' ) . '">' . esc_html( sprintf( _n( '%d saved template could not be read and is not listed. Products keep their packaging; contact support if it happens again.', '%d saved templates could not be read and are not listed. Products keep their packaging; contact support if it happens again.', $all['unreadable'], 'tribino' ), $all['unreadable'] ) ) . '</p></div>';
		}
		if ( array() === $templates ) {
			echo '<div class="cfb-pk-box cfb-pk-empty" id="' . esc_attr( $id . '-empty' ) . '"><h2 id="' . esc_attr( $id . '-empty-title' ) . '">' . esc_html__( 'No packaging template yet', 'tribino' ) . '</h2>';
			echo '<p id="' . esc_attr( $id . '-empty-text' ) . '">' . esc_html__( 'A template describes one packaging, for example "PET bottle + PP cap + paper label": each part, its material, whether customers can separate it, and in France the Info-tri printed on it. Create it once, then assign it to every product shipped in it.', 'tribino' ) . '</p>';
			echo '<p id="' . esc_attr( $id . '-empty-actions' ) . '"><a class="button button-primary" id="' . esc_attr( $id . '-create-first' ) . '" href="' . esc_url( $new ) . '">' . esc_html__( 'Create template', 'tribino' ) . '</a></p></div>';
			return;
		}
		echo '<div class="cfb-pk-box" id="' . esc_attr( $id . '-summary' ) . '"><h2 id="' . esc_attr( $id . '-summary-title' ) . '">' . esc_html__( 'Overview', 'tribino' ) . '</h2><ul id="' . esc_attr( $id . '-summary-list' ) . '">';
		/* translators: 1: products described, 2: products in the catalogue. */
		echo '<li id="' . esc_attr( $id . '-covered' ) . '">' . esc_html( sprintf( __( '%1$d of %2$d products described', 'tribino' ), $cover['described'], $cover['total'] ) ) . '</li>';
		/* translators: %d: number of products or variations. */
		echo '<li id="' . esc_attr( $id . '-missing' ) . '">' . esc_html( 0 === $usage['missing'] ? __( 'No missing material', 'tribino' ) : sprintf( _n( '%d product or variation shows "information requested from the manufacturer" for a part.', '%d products or variations show "information requested from the manufacturer" for a part.', $usage['missing'], 'tribino' ), $usage['missing'] ) ) . '</li>';
		/* translators: %d: number of products or variations. */
		echo '<li id="' . esc_attr( $id . '-infotri-missing' ) . '">' . esc_html( 0 === $usage['infoTriMissing'] ? __( 'Every packaged product has its Info-tri', 'tribino' ) : sprintf( _n( 'Info-tri missing on %d product or variation: customers in France see nothing for it.', 'Info-tri missing on %d products or variations: customers in France see nothing for them.', $usage['infoTriMissing'], 'tribino' ), $usage['infoTriMissing'] ) ) . '</li>';
		echo '</ul><p class="description" id="' . esc_attr( $id . '-how' ) . '">' . esc_html( \Cfb\Emballage\Core::pro() ? __( 'Assign a template in the Packaging tab of a product, or tick products in the product list and choose "Set packaging template" in Bulk actions.', 'tribino' ) : __( 'Assign a template in the Packaging tab of each product.', 'tribino' ) ) . '</p></div>';
		foreach ( $templates as $tid => $t ) {
			$outdated = count( $usage['byTemplate'][ $tid ]['outdated'] ?? array() );
			if ( $outdated > 0 ) {
				$bid = $id . '-outdated-' . $tid;
				/* translators: 1: number of products, 2: template name. */
				echo '<div class="notice notice-info inline" id="' . esc_attr( $bid ) . '"><p id="' . esc_attr( $bid . '-text' ) . '"><strong id="' . esc_attr( $bid . '-title' ) . '">' . esc_html( sprintf( _n( '%1$d product shows an older version of "%2$s".', '%1$d products show an older version of "%2$s".', $outdated, 'tribino' ), $outdated, $t['name'] ) ) . '</strong> ' . esc_html( \Cfb\Emballage\Core::pro() ? __( 'Write the current version to them so that customers see the packaging you ship today.', 'tribino' ) : __( 'In the Packaging tab of each of them, tick "show its current version" so that customers see the packaging you ship today.', 'tribino' ) ) . '</p>';
				echo '</div>';
			}
		}
		echo '<p id="' . esc_attr( $id . '-actions' ) . '"><a class="button button-primary" id="' . esc_attr( $id . '-create' ) . '" href="' . esc_url( $new ) . '">' . esc_html__( 'Create template', 'tribino' ) . '</a></p>';
		echo '<table class="widefat striped cfb-pk-table" id="' . esc_attr( $id . '-table' ) . '"><caption class="screen-reader-text" id="' . esc_attr( $id . '-caption' ) . '">' . esc_html__( 'Templates', 'tribino' ) . '</caption><thead id="' . esc_attr( $id . '-head' ) . '"><tr id="' . esc_attr( $id . '-head-row' ) . '">';
		foreach ( array(
			'name'     => __( 'Template', 'tribino' ),
			'version'  => __( 'Current version', 'tribino' ),
			'parts'    => __( 'Parts', 'tribino' ),
			'products' => __( 'Products', 'tribino' ),
			'status'   => __( 'Status', 'tribino' ),
			'actions'  => __( 'Actions', 'tribino' ),
		) as $key => $label ) {
			echo '<th scope="col" id="' . esc_attr( $id . '-col-' . $key ) . '">' . esc_html( $label ) . '</th>';
		}
		echo '</tr></thead><tbody id="' . esc_attr( $id . '-body' ) . '">';
		foreach ( $templates as $tid => $t ) {
			$rid   = $id . '-row-' . $tid;
			$v     = Templates::current( $t );
			$count = (int) ( $usage['byTemplate'][ $tid ]['count'] ?? 0 );
			$miss  = Templates::missing( $v, $this->data->requested() );
			if ( $v['noPackaging'] ) {
				$status = __( 'No packaging', 'tribino' );
			} elseif ( $miss > 0 ) {
				/* translators: %d: number of parts. */
				$status = sprintf( __( '%d missing', 'tribino' ), $miss );
			} elseif ( $v['glassBeverage'] ) {
				$status = __( 'Glass beverage packaging: no Info-tri in France', 'tribino' );
			} elseif ( Templates::infoTriMissing( $v ) ) {
				$status = __( 'Info-tri missing', 'tribino' );
			} elseif ( array() !== Templates::infoTriToCheck( $v ) ) {
				$check = Templates::infoTriToCheck( $v );
				/* translators: %s: part numbers, for example "2, 3". */
				$status = sprintf( _n( 'Info-tri to check: part %s', 'Info-tri to check: parts %s', count( $check ), 'tribino' ), implode( ', ', $check ) );
			} else {
				$status = __( 'Complete', 'tribino' );
			}
			echo '<tr id="' . esc_attr( $rid ) . '"><th scope="row" id="' . esc_attr( $rid . '-name' ) . '">' . esc_html( $t['name'] ) . '</th>';
			/* translators: 1: version number, 2: date. */
			echo '<td id="' . esc_attr( $rid . '-version' ) . '">' . esc_html( sprintf( __( 'Version %1$d, since %2$s', 'tribino' ), $v['version'], self::day( $v['since'] ) ) ) . '</td>';
			echo '<td id="' . esc_attr( $rid . '-parts' ) . '">' . esc_html( $this->partsSummary( $v ) ) . '</td>';
			/* translators: %d: number of products. */
			echo '<td id="' . esc_attr( $rid . '-products' ) . '">' . esc_html( 0 === $count ? __( 'Not assigned yet', 'tribino' ) : sprintf( _n( '%d product', '%d products', $count, 'tribino' ), $count ) ) . '</td>';
			echo '<td id="' . esc_attr( $rid . '-status' ) . '">' . esc_html( $status ) . '</td><td id="' . esc_attr( $rid . '-actions' ) . '">';
			foreach ( array(
				'edit'   => __( 'Edit', 'tribino' ),
				'copy'   => __( 'Duplicate', 'tribino' ),
				'delete' => __( 'Delete', 'tribino' ),
			) as $view => $label ) {
				/* translators: 1: action, 2: template name. */
				echo '<a class="cfb-pk-action" id="' . esc_attr( $rid . '-' . $view ) . '" href="' . esc_url( self::url( $this->prefix, array( 'view' => $view, 'tpl' => $tid ) ) ) . '" aria-label="' . esc_attr( sprintf( __( '%1$s %2$s', 'tribino' ), $label, $t['name'] ) ) . '">' . esc_html( $label ) . '</a> '; // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing.AssociativeArrayFound -- short query.
			}
			echo '</td></tr>';
		}
		echo '</tbody></table>';
	}

	/**
	 * Issues of a refused form.
	 *
	 * @param string $id     Id base.
	 * @param array  $issues Issues.
	 * @param string $kind   `error` or `warning`.
	 */
	public static function issues( string $id, array $issues, string $kind ): void {
		if ( array() === $issues ) {
			return;
		}
		echo '<div class="notice notice-' . esc_attr( $kind ) . ' inline" id="' . esc_attr( $id ) . '"' . ( 'error' === $kind ? ' role="alert"' : '' ) . '><ul id="' . esc_attr( $id . '-list' ) . '">';
		foreach ( array_values( $issues ) as $n => $issue ) {
			echo '<li id="' . esc_attr( $id . '-' . $n ) . '">' . esc_html( Messages::issue( $issue ) ) . '</li>';
		}
		echo '</ul></div>';
	}

	/**
	 * Form of a template.
	 *
	 * @param string     $id      Id base.
	 * @param array      $d       Draft.
	 * @param array|null $t       Template edited, null for a new one.
	 * @param array|null $refused Refused post (errors, warnings).
	 */
	private function renderEdit( string $id, array $d, ?array $t, ?array $refused ): void {
		/* translators: %s: template name. */
		echo '<h2 id="' . esc_attr( $id . '-title' ) . '">' . esc_html( null === $t ? __( 'New packaging template', 'tribino' ) : sprintf( __( 'Edit "%s"', 'tribino' ), $t['name'] ) ) . '</h2>';
		if ( null !== $refused ) {
			echo '<p class="cfb-pk-why" id="' . esc_attr( $id . '-why' ) . '">' . esc_html__( 'Not saved. Fix the points below; what you typed is kept.', 'tribino' ) . '</p>';
			self::issues( $id . '-errors', $refused['errors'], 'error' );
			self::issues( $id . '-warnings', $refused['warnings'], 'warning' );
		}
		echo '<form method="post" class="cfb-pk-form" id="' . esc_attr( $id . '-form' ) . '">' . $this->nonce(); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- output of wp_nonce_field().
		echo '<input type="hidden" name="cfb_do" value="save" id="' . esc_attr( $id . '-do' ) . '"><input type="hidden" name="tpl" value="' . esc_attr( null !== $t ? $t['id'] : '' ) . '" id="' . esc_attr( $id . '-tpl' ) . '">';
		echo '<p class="cfb-pk-field" id="' . esc_attr( $id . '-name-row' ) . '"><label for="' . esc_attr( $id . '-name' ) . '" id="' . esc_attr( $id . '-name-label' ) . '">' . esc_html__( 'Template name', 'tribino' ) . '</label><input type="text" required maxlength="120" class="regular-text" name="name" id="' . esc_attr( $id . '-name' ) . '" value="' . esc_attr( $d['name'] ) . '" aria-describedby="' . esc_attr( $id . '-name-help' ) . '"></p>';
		echo '<p class="description" id="' . esc_attr( $id . '-name-help' ) . '">' . esc_html__( 'As your team says it, for example "PET bottle + PP cap + paper label".', 'tribino' ) . '</p>';
		echo '<p class="cfb-pk-field--check" id="' . esc_attr( $id . '-loose-row' ) . '"><label id="' . esc_attr( $id . '-loose-label' ) . '"><input type="checkbox" name="loose" value="1" id="' . esc_attr( $id . '-loose' ) . '"' . checked( $d['noPackaging'], true, false ) . '> ' . esc_html__( 'Sold without packaging (loose, bulk)', 'tribino' ) . '</label> <span class="description" id="' . esc_attr( $id . '-loose-help' ) . '">' . esc_html__( 'Customers see "No packaging" instead of a sorting list.', 'tribino' ) . '</span></p>';
		echo '<fieldset class="cfb-pk-box" id="' . esc_attr( $id . '-parts-box' ) . '"><legend id="' . esc_attr( $id . '-parts-legend' ) . '">' . esc_html__( 'Parts of the packaging', 'tribino' ) . '</legend>';
		echo '<p class="description" id="' . esc_attr( $id . '-parts-help' ) . '">' . esc_html__( 'One line per part a customer throws away: bottle, cap, label, box, bag.', 'tribino' ) . '</p>';
		echo '<p class="cfb-pk-field--check" id="' . esc_attr( $id . '-glass-row' ) . '"><label id="' . esc_attr( $id . '-glass-label' ) . '"><input type="checkbox" name="glass" value="1" id="' . esc_attr( $id . '-glass' ) . '"' . checked( $d['glassBeverage'], true, false ) . '> ' . esc_html__( 'Household glass beverage packaging (wine, beer or juice bottle in glass)', 'tribino' ) . '</label> <span class="description" id="' . esc_attr( $id . '-glass-help' ) . '">' . esc_html__( 'French law excludes it from Triman and Info-tri: customers in France see no Info-tri for it.', 'tribino' ) . '</span></p>';
		PartsForm::render( $id . '-parts', 'parts', $d['parts'], Templates::MAX_PARTS, true, $this->data, $this->lang() );
		echo '</fieldset>';
		$since = '<p class="cfb-pk-field" id="' . esc_attr( $id . '-since-row' ) . '"><label for="' . esc_attr( $id . '-since' ) . '" id="' . esc_attr( $id . '-since-label' ) . '">' . esc_html__( 'Packaging in use since', 'tribino' ) . '</label><input type="date" name="since" id="' . esc_attr( $id . '-since' ) . '" value="' . esc_attr( $d['since'] ) . '" max="' . esc_attr( \Cfb\Emballage\Clock::today() ) . '" aria-describedby="' . esc_attr( $id . '-since-help' ) . '"></p><p class="description" id="' . esc_attr( $id . '-since-help' ) . '">' . esc_html__( 'Format YYYY-MM-DD. Earlier versions stay in the history.', 'tribino' ) . '</p>';
		if ( null === $t ) {
			echo $since; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped above.
		} else {
			echo '<fieldset class="cfb-pk-box" id="' . esc_attr( $id . '-change' ) . '"><legend id="' . esc_attr( $id . '-change-legend' ) . '">' . esc_html__( 'What changed?', 'tribino' ) . '</legend>';
			foreach ( array(
				'fix' => __( 'I am correcting a mistake (same packaging)', 'tribino' ),
				'new' => __( 'The packaging itself changed (new version, history kept)', 'tribino' ),
			) as $value => $label ) {
				echo '<p class="cfb-pk-field--check" id="' . esc_attr( $id . '-change-' . $value . '-row' ) . '"><label id="' . esc_attr( $id . '-change-' . $value . '-label' ) . '"><input type="radio" name="change" value="' . esc_attr( $value ) . '" id="' . esc_attr( $id . '-change-' . $value ) . '"' . checked( $d['change'], $value, false ) . '> ' . esc_html( $label ) . '</label></p>';
			}
			echo $since . '</fieldset>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped above.
			echo '<div class="cfb-pk-box" id="' . esc_attr( $id . '-history' ) . '"><h3 id="' . esc_attr( $id . '-history-title' ) . '">' . esc_html__( 'Version history', 'tribino' ) . '</h3><ol id="' . esc_attr( $id . '-history-list' ) . '">';
			foreach ( array_reverse( $t['versions'] ) as $v ) {
				/* translators: 1: version number, 2: date, 3: parts. */
				echo '<li id="' . esc_attr( $id . '-history-' . $v['version'] ) . '">' . esc_html( sprintf( __( 'Version %1$d, since %2$s: %3$s', 'tribino' ), $v['version'], self::day( $v['since'] ), $this->partsSummary( $v ) ) ) . '</li>';
			}
			echo '</ol></div>';
		}
		echo '<p class="submit" id="' . esc_attr( $id . '-submit' ) . '"><button type="submit" class="button button-primary" id="' . esc_attr( $id . '-save' ) . '">' . esc_html__( 'Save template', 'tribino' ) . '</button> <a class="button" id="' . esc_attr( $id . '-cancel' ) . '" href="' . esc_url( self::url( $this->prefix ) ) . '">' . esc_html__( 'Cancel', 'tribino' ) . '</a></p></form>';
	}

	/**
	 * Confirmation of a deletion.
	 *
	 * @param string $id Id base.
	 * @param array  $t  Template.
	 */
	private function renderDelete( string $id, array $t ): void {
		$usage = Templates::usage( Store::usageItems( Store::rawItems() ), array( $t['id'] => $t ) );
		$count = (int) ( $usage['byTemplate'][ $t['id'] ]['count'] ?? 0 );
		/* translators: %s: template name. */
		echo '<div class="cfb-pk-box" id="' . esc_attr( $id ) . '"><h2 id="' . esc_attr( $id . '-title' ) . '">' . esc_html( sprintf( __( 'Delete "%s"?', 'tribino' ), $t['name'] ) ) . '</h2>';
		/* translators: %d: number of products. */
		echo '<p id="' . esc_attr( $id . '-text' ) . '">' . esc_html( 0 === $count ? __( 'This template is not assigned to any product.', 'tribino' ) : sprintf( _n( '%d product keeps the packaging information already written. Assign another template to change it.', '%d products keep the packaging information already written. Assign another template to change them.', $count, 'tribino' ), $count ) ) . '</p>';
		echo '<form method="post" id="' . esc_attr( $id . '-form' ) . '">' . $this->nonce() . '<input type="hidden" name="cfb_do" value="delete" id="' . esc_attr( $id . '-do' ) . '"><input type="hidden" name="tpl" value="' . esc_attr( $t['id'] ) . '" id="' . esc_attr( $id . '-tpl' ) . '">'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- output of wp_nonce_field().
		echo '<p id="' . esc_attr( $id . '-actions' ) . '"><button type="submit" class="button button-primary" id="' . esc_attr( $id . '-confirm' ) . '">' . esc_html__( 'Delete template', 'tribino' ) . '</button> <a class="button" id="' . esc_attr( $id . '-keep' ) . '" href="' . esc_url( self::url( $this->prefix ) ) . '">' . esc_html__( 'Keep template', 'tribino' ) . '</a></p></form></div>';
	}


	/**
	 * Style of the screen.
	 *
	 * @return string CSS.
	 */
	public static function css(): string {
		return '.cfb-pk .cfb-pk-box{background:#fff;border:1px solid #c3c4c7;margin:16px 0;padding:8px 16px;min-width:0;max-width:960px;box-sizing:border-box}'
			. '.cfb-pk .cfb-pk-box legend{font-weight:600;padding:0 4px}'
			. '.cfb-pk .cfb-pk-field{margin:8px 0}'
			. '.cfb-pk .cfb-pk-field label{display:block;font-weight:600;margin-bottom:4px}'
			. '.cfb-pk .cfb-pk-field input[type=text],.cfb-pk .cfb-pk-field select{width:100%;max-width:32em}'
			. '.cfb-pk .cfb-pk-field--check{margin:8px 0}'
			. '.cfb-pk .cfb-pk-parts{margin:8px 0;padding:0;list-style:none}'
			. '.cfb-pk .cfb-pk-part__box{border:1px solid #dcdcde;margin:8px 0;padding:4px 12px;min-width:0}'
			. '.cfb-pk .cfb-pk-why{color:#b32d2e;font-weight:600}'
			. '.cfb-pk .cfb-pk-table th,.cfb-pk .cfb-pk-table td{overflow-wrap:anywhere}'
			. '.cfb-pk .cfb-pk-table thead th{overflow-wrap:normal}'
			. '.cfb-pk .cfb-pk-action{display:inline-block;padding:4px 0;margin-right:8px}'
			. '.cfb-pk .cfb-pk-reg__status{display:inline-block;padding:2px 8px;border-radius:2px;background:#f0f0f1;font-weight:600}'
			. '.cfb-pk .cfb-pk-reg__status--pending{background:#fcf9e8;border-left:3px solid #996800}'
			. '.cfb-pk .cfb-pk-reg__status--since{background:#edfaef;border-left:3px solid #00a32a}'
			. '@media (max-width:782px){.cfb-pk .cfb-pk-table thead{display:none}.cfb-pk .cfb-pk-table tr,.cfb-pk .cfb-pk-table th,.cfb-pk .cfb-pk-table td{display:block;width:auto}}';
	}
}
