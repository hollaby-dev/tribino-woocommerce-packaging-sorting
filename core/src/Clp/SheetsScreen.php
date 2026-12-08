<?php
/**
 * "Hazard sheets" screen of Piktaro: import of SDS, validation, products (T330).
 *
 * @package Cfb\Emballage
 */

namespace Cfb\Emballage\Clp;

use Cfb\Emballage\Core;

/**
 * One screen under Products, five views (`view`): `list` (sheets and their products, or the
 * three ways to start), `import` (up to 20 PDF), `edit` (validation code by code, or manual
 * entry), `attach` (choose the products), `delete` (confirmation). Posts are handled before any
 * output (`load-` hook) and redirect, except a refused form, shown again with what was typed.
 * Writing on products goes through SheetJobs, with its progress on every view.
 */
final class SheetsScreen {

	/** PDF read in one import (A3-clp.md 3, step 3). */
	const MAX_FILES = 20;

	/**
	 * Prefix of the plugin.
	 *
	 * @var string
	 */
	private $prefix;

	/**
	 * Tables, or the error that stopped them.
	 *
	 * @var ClpData|\Throwable
	 */
	private $data;

	/**
	 * Sheets.
	 *
	 * @var SheetStore
	 */
	private $store;

	/**
	 * Jobs.
	 *
	 * @var SheetJobs
	 */
	private $jobs;

	/**
	 * Address of the pictogram SVG files.
	 *
	 * @var string
	 */
	private $assets;

	/**
	 * Form refused in this request: array( 'sheet', 'state', 'check' ) or attach refusal.
	 *
	 * @var array|null
	 */
	private $refused = null;

	/**
	 * Screen of a plugin.
	 *
	 * @param string             $prefix Prefix.
	 * @param ClpData|\Throwable $data   Tables, or why they could not be read.
	 * @param SheetStore         $store  Sheets.
	 * @param SheetJobs          $jobs   Jobs.
	 * @param string             $assets Address of the SVG files, ends with a slash.
	 */
	public function __construct( string $prefix, $data, SheetStore $store, SheetJobs $jobs, string $assets ) {
		$this->prefix = $prefix;
		$this->data   = $data;
		$this->store  = $store;
		$this->jobs   = $jobs;
		$this->assets = $assets;
	}

	/**
	 * Hooks the menu.
	 */
	public function register(): void {
		add_action( 'admin_menu', array( $this, 'menu' ), 61 );
		add_action( 'admin_notices', array( $this, 'notice' ) );
	}

	/**
	 * Slug of the screen.
	 *
	 * @param string $prefix Prefix.
	 * @return string Slug.
	 */
	public static function slugOf( string $prefix ): string {
		return str_replace( '_', '-', $prefix ) . '-sheets';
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
		$hook = add_submenu_page( 'edit.php?post_type=product', __( 'Hazard sheets (CLP)', 'tribino' ), __( 'Hazard sheets', 'tribino' ), 'manage_woocommerce', self::slugOf( $this->prefix ), array( $this, 'render' ) );
		if ( $hook ) {
			add_action( 'load-' . $hook, array( $this, 'handlePost' ) );
		}
	}

	/**
	 * Tables, or null when they could not be read.
	 *
	 * @return ClpData|null
	 */
	private function data(): ?ClpData {
		return $this->data instanceof ClpData ? $this->data : null;
	}

	/**
	 * Language of the official texts shown in the admin: the store's, else English.
	 *
	 * @return string Language.
	 */
	private function lang(): string {
		$data = $this->data();
		$lang = strtolower( substr( (string) get_locale(), 0, 2 ) );
		return null !== $data && in_array( $lang, $data->languages(), true ) ? $lang : 'en';
	}

	/**
	 * Nonce field of the screen (no referer field: it has no id).
	 *
	 * @return string HTML.
	 */
	private function nonce(): string {
		return wp_nonce_field( $this->prefix . '_sheets', $this->prefix . '_sheets_nonce', false, false );
	}

	/**
	 * Redirects to a view and stops.
	 *
	 * @param array $args Query arguments.
	 */
	private function go( array $args ): void {
		wp_safe_redirect( self::url( $this->prefix, $args ) );
		exit;
	}

	/**
	 * Request values, unslashed and sanitised (lines kept for the code fields).
	 *
	 * @return array Values.
	 */
	private static function posted(): array {
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- handlePost() checks the nonce first.
		return (array) map_deep( wp_unslash( $_POST ), 'sanitize_textarea_field' );
	}

	/**
	 * Integer of the request.
	 *
	 * @param array  $src Source.
	 * @param string $key Key.
	 * @return int Value.
	 */
	private static function int( array $src, string $key ): int {
		return isset( $src[ $key ] ) && is_scalar( $src[ $key ] ) ? absint( $src[ $key ] ) : 0;
	}

	/**
	 * Filter of the products (category, start of the SKU, words of the name).
	 *
	 * @param array $src Source.
	 * @return array Filter.
	 */
	private static function filter( array $src ): array {
		$text = static function ( $v, int $max ): string {
			return is_scalar( $v ) ? substr( trim( sanitize_text_field( (string) $v ) ), 0, $max ) : '';
		};
		return array(
			'cat' => self::int( $src, 'cat' ),
			'sku' => $text( $src['sku'] ?? '', 60 ),
			'q'   => $text( $src['q'] ?? '', 100 ),
		);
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
		check_admin_referer( $this->prefix . '_sheets', $this->prefix . '_sheets_nonce' );
		$post = self::posted();
		$do   = sanitize_key( (string) ( $post['cfb_do'] ?? '' ) );
		if ( 'cancel' === $do ) {
			$this->jobs->cancel();
			$this->go( array( 'msg' => 'cancelled' ) );
		}
		if ( 'resume' === $do ) {
			$this->jobs->resume();
			$this->go( array() );
		}
		if ( null === $this->data() ) {
			return;
		}
		if ( 'settings' === $do ) {
			Settings::save( $this->prefix, Settings::fromPost( $post, $this->data()->languages() ) );
			$this->go(
				array(
					'view' => 'settings',
					'msg'  => 'settings_saved',
				)
			);
		}
		if ( 'manual' === $do ) {
			$id = $this->store->createDraft(
				SheetForm::blank(),
				array(
					'status' => 'manual',
					'file'   => '',
					'pages'  => 0,
				),
				0
			);
			$this->go(
				0 === $id ? array( 'msg' => 'not_created' ) : array(
					'view'  => 'edit',
					'sheet' => $id,
				)
			);
		}
		$sheet = $this->store->get( self::int( $post, 'sheet' ) );
		if ( null === $sheet ) {
			$this->go( array( 'msg' => 'gone' ) );
		}
		if ( 'save' === $do ) {
			$this->save( $sheet, $post );
		} elseif ( 'discard' === $do && 'draft' === $sheet['status'] ) {
			$this->store->delete( $sheet['id'] );
			$this->go( array( 'msg' => 'discarded' ) );
		} elseif ( 'delete' === $do ) {
			$this->remove( $sheet );
		}
	}


	/**
	 * Saves the form, or keeps it for the page with what blocks it.
	 *
	 * @param array $sheet Sheet.
	 * @param array $post  Request.
	 */
	private function save( array $sheet, array $post ): void {
		$state     = SheetForm::fromPost( $post, $sheet['state'] );
		$validator = new SheetValidator( $this->data() );
		$check     = SheetForm::check( $state, $validator, array( $this->lang() ) );
		if ( ! $check['ok'] ) {
			// Ticks and corrections survive a reload; nothing reaches the products.
			if ( 'draft' === $sheet['status'] ) {
				update_post_meta( $sheet['id'], '_' . $this->prefix . '_state', $state );
			}
			$this->refused = array(
				'sheet' => $sheet,
				'state' => $state,
				'check' => $check,
			);
			return;
		}
		$normalised = $check['result']['sheet'];
		$was        = $sheet['status'];
		$this->store->saveValidated( $sheet['id'], $state, $normalised );
		$fresh = (array) $this->store->get( $sheet['id'] );
		$ids   = 'publish' === $was ? $this->store->attachedIds( $sheet['id'] ) : array();
		$back  = Core::pro() ? array(
			'view'  => 'attach',
			'sheet' => $sheet['id'],
		) : array();
		if ( array() !== $ids ) {
			$this->startJob(
				array(
					array(
						'values' => $this->store->values( $fresh ),
						'ids'    => $ids,
					),
				),
				'update',
				$fresh,
				$back + array( 'msg' => 'saved' )
			);
		}
		$this->go( $back + array( 'msg' => 'publish' === $was ? 'saved' : ( Core::pro() ? 'validated' : 'validated_tab' ) ) );
	}

	/**
	 * Deletes a sheet; its products lose the hazard information in the background.
	 *
	 * @param array $sheet Sheet.
	 */
	private function remove( array $sheet ): void {
		$groups = AttachPlan::detachGroups( $this->store->attachedIds( $sheet['id'] ) );
		if ( array() !== $groups && $this->jobs->busy() ) {
			$this->go(
				array(
					'view'  => 'delete',
					'sheet' => $sheet['id'],
					'msg'   => 'busy',
				)
			);
		}
		$this->store->delete( $sheet['id'] );
		if ( array() !== $groups ) {
			$this->jobs->start(
				$groups,
				array(
					'kind'    => 'delete',
					'sheet'   => $sheet['name'],
					'sheetId' => 0,
				)
			);
		}
		$this->go( array( 'msg' => 'deleted' ) );
	}


	/**
	 * Starts a job and goes back to a view (another job still running: says so).
	 *
	 * @param array  $groups Groups of BulkJob.
	 * @param string $kind  attach, update, detach.
	 * @param array  $sheet  Sheet.
	 * @param array  $back   View to go back to.
	 */
	private function startJob( array $groups, string $kind, array $sheet, array $back ): void {
		$job = $this->jobs->start(
			$groups,
			array(
				'kind'    => $kind,
				'sheet'   => $sheet['name'],
				'sheetId' => $sheet['id'],
			)
		);
		$this->go( null === $job ? array( 'msg' => 'busy' ) + $back : $back );
	}

	/**
	 * Notice on the other admin screens when a job stopped half-way or finished unseen.
	 */
	public function notice(): void {
		$screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
		if ( ! current_user_can( 'manage_woocommerce' ) || ( $screen && false !== strpos( (string) $screen->id, self::slugOf( $this->prefix ) ) ) ) {
			return;
		}
		$p = $this->jobs->progress();
		if ( null === $p || ! in_array( $p['state'], array( 'interrupted', 'done' ), true ) || ( 'done' === $p['state'] && $p['seen'] ) ) {
			return;
		}
		$id   = $this->prefix . '_sheets_notice';
		$link = '<a id="' . esc_attr( $id . '_link' ) . '" href="' . esc_url( self::url( $this->prefix ) ) . '">' . esc_html__( 'Hazard sheets', 'tribino' ) . '</a>';
		$text = 'interrupted' === $p['state'] ? __( 'The update of the hazard information stopped before the end.', 'tribino' ) : $this->doneText( $p );
		echo '<div class="notice ' . esc_attr( 'interrupted' === $p['state'] ? 'notice-warning' : 'notice-success' ) . '" id="' . esc_attr( $id ) . '"><p id="' . esc_attr( $id . '_text' ) . '">' . esc_html( $text ) . ' ' . wp_kses_post( $link ) . '</p></div>';
	}

	/**
	 * Sentence of a finished job.
	 *
	 * @param array $p Progress of SheetJobs.
	 * @return string Text.
	 */
	private function doneText( array $p ): string {
		$name  = (string) ( $p['about']['sheet'] ?? '' );
		$count = number_format_i18n( (int) $p['updated'] );
		switch ( (string) ( $p['about']['kind'] ?? '' ) ) {
			case 'attach':
				/* translators: 1: number of products, 2: name of the hazard sheet. */
				$text = sprintf( _n( '%1$s product or variation now shows the hazard sheet "%2$s".', '%1$s products and variations now show the hazard sheet "%2$s".', (int) $p['updated'], 'tribino' ), $count, $name );
				break;
			case 'update':
				/* translators: 1: number of products, 2: name of the hazard sheet. */
				$text = sprintf( _n( '%1$s product or variation shows the new values of "%2$s".', '%1$s products and variations show the new values of "%2$s".', (int) $p['updated'], 'tribino' ), $count, $name );
				break;
			default:
				/* translators: 1: number of products, 2: name of the hazard sheet. */
				$text = sprintf( _n( '%1$s product or variation no longer shows the hazard sheet "%2$s".', '%1$s products and variations no longer show the hazard sheet "%2$s".', (int) $p['updated'], 'tribino' ), $count, $name );
		}
		if ( $p['missing'] > 0 ) {
			/* translators: %s: number of products. */
			$text .= ' ' . sprintf( _n( '%s product was deleted meanwhile and skipped.', '%s products were deleted meanwhile and skipped.', (int) $p['missing'], 'tribino' ), number_format_i18n( (int) $p['missing'] ) );
		}
		return $text;
	}

	/**
	 * The screen.
	 */
	public function render(): void {
		$id = $this->prefix . '-sheets';
		echo '<div class="wrap" id="' . esc_attr( $id ) . '">';
		echo '<style id="' . esc_attr( $id . '-style' ) . '">' . SheetFormView::css( $id ) . self::css( $id ) . '</style>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- static CSS, id made of [a-z0-9_-].
		echo '<h1 id="' . esc_attr( $id . '-title' ) . '">' . esc_html__( 'Hazard sheets (CLP)', 'tribino' ) . '</h1>';
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			echo '<div class="notice notice-error" id="' . esc_attr( $id . '-denied' ) . '"><p id="' . esc_attr( $id . '-denied-text' ) . '">' . esc_html__( 'You are not allowed to change products. Ask a shop manager or an administrator.', 'tribino' ) . '</p></div></div>';
			return;
		}
		$data = $this->data();
		if ( null === $data ) {
			echo '<div class="notice notice-error" id="' . esc_attr( $id . '-broken' ) . '" role="alert"><p id="' . esc_attr( $id . '-broken-text' ) . '">' . esc_html__( 'The plugin could not read its tables of official CLP texts, so no hazard sheet can be checked for now. Reinstall the plugin; if it happens again, contact support.', 'tribino' ) . '</p></div></div>';
			return;
		}
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- read-only views and messages after a redirect.
		$get  = (array) map_deep( wp_unslash( $_GET ), 'sanitize_text_field' );
		$view = sanitize_key( (string) ( $get['view'] ?? 'list' ) );
		// phpcs:enable WordPress.Security.NonceVerification.Recommended
		$this->progress( $id );
		$this->message( $id, null !== $this->refused && isset( $this->refused['reason'] ) ? (string) $this->refused['reason'] : sanitize_key( (string) ( $get['msg'] ?? '' ) ) );
		$sheet = null !== $this->refused ? ( $this->refused['sheet'] ?? $this->store->get( self::int( $get, 'sheet' ) ) ) : $this->store->get( self::int( $get, 'sheet' ) );
		if ( in_array( $view, array( 'edit', 'attach', 'delete' ), true ) && null === $sheet ) {
			echo '<div class="notice notice-warning" id="' . esc_attr( $id . '-missing' ) . '"><p id="' . esc_attr( $id . '-missing-text' ) . '">' . esc_html__( 'This hazard sheet no longer exists. It may have been deleted in another tab.', 'tribino' ) . '</p></div>';
			$view = 'list';
		}
		if ( 'attach' === $view && 'publish' !== $sheet['status'] ) {
			$view = 'edit';
		}
		$this->tabs( $id, 'settings' === $view ? 'settings' : 'sheets' );
		echo '<div id="' . esc_attr( $id . '-' . $view ) . '">';
		if ( 'settings' === $view ) {
			SettingsView::render( $id . '-settings-form', Settings::load( $this->prefix ), $data, $this->nonce() );
		} elseif ( 'edit' === $view ) {
			$this->renderEdit( $id, $sheet, $data );
		} elseif ( 'delete' === $view ) {
			$this->renderDelete( $id, $sheet );
		} else {
			$this->renderList( $id );
		}
		echo '</div></div>';
	}

	/**
	 * Tabs of the screen: sheets, settings.
	 *
	 * @param string $id     Id base.
	 * @param string $active Active tab.
	 */
	private function tabs( string $id, string $active ): void {
		$tabs = array(
			'sheets'   => array( __( 'Hazard sheets', 'tribino' ), self::url( $this->prefix ) ),
			'settings' => array( __( 'Settings', 'tribino' ), self::url( $this->prefix, array( 'view' => 'settings' ) ) ),
		);
		echo '<nav class="nav-tab-wrapper" id="' . esc_attr( $id . '-tabs' ) . '" aria-label="' . esc_attr__( 'Hazard sheets', 'tribino' ) . '">';
		foreach ( $tabs as $key => $t ) {
			echo '<a href="' . esc_url( $t[1] ) . '" class="' . esc_attr( 'nav-tab' . ( $key === $active ? ' nav-tab-active' : '' ) ) . '" id="' . esc_attr( $id . '-tab-' . $key ) . '"' . ( $key === $active ? ' aria-current="page"' : '' ) . '>' . esc_html( $t[0] ) . '</a>';
		}
		echo '</nav>';
	}

	/**
	 * Progress of the job, with resume or cancel; result of the last one.
	 *
	 * @param string $id Id base.
	 */
	private function progress( string $id ): void {
		$p = $this->jobs->progress();
		if ( null === $p ) {
			return;
		}
		$id .= '-job';
		if ( 'done' === $p['state'] ) {
			if ( ! $p['seen'] ) {
				echo '<div class="notice notice-success" id="' . esc_attr( $id . '-done' ) . '" role="status"><p id="' . esc_attr( $id . '-done-text' ) . '">' . esc_html( $this->doneText( $p ) ) . '</p></div>';
				$this->jobs->seen();
			}
			return;
		}
		if ( ! in_array( $p['state'], array( 'running', 'interrupted' ), true ) ) {
			return;
		}
		echo '<div class="cfb-box" id="' . esc_attr( $id ) . '">';
		if ( 'interrupted' === $p['state'] ) {
			echo '<div class="notice notice-warning inline" id="' . esc_attr( $id . '-interrupted' ) . '"><p id="' . esc_attr( $id . '-interrupted-text' ) . '">' . esc_html__( 'The update stopped before the end (the background tasks of WordPress do not run). Resume it; the products already updated keep their values.', 'tribino' ) . '</p></div>';
		}
		echo '<h2 id="' . esc_attr( $id . '-title' ) . '">' . esc_html(
			sprintf(
				/* translators: %s: name of the hazard sheet. */
				__( 'Updating the products of "%s"', 'tribino' ),
				(string) ( $p['about']['sheet'] ?? '' )
			)
		) . '</h2>';
		echo '<p id="' . esc_attr( $id . '-bar-row' ) . '"><label class="screen-reader-text" for="' . esc_attr( $id . '-bar' ) . '" id="' . esc_attr( $id . '-bar-label' ) . '">' . esc_html__( 'Progress', 'tribino' ) . '</label>';
		echo '<progress id="' . esc_attr( $id . '-bar' ) . '" max="' . esc_attr( (string) max( 1, $p['total'] ) ) . '" value="' . esc_attr( (string) $p['done'] ) . '"></progress></p>';
		echo '<p id="' . esc_attr( $id . '-text' ) . '" aria-live="polite">' . esc_html( SheetJobs::progressText( $p ) ) . '</p>';
		echo '<p class="notice notice-error inline" id="' . esc_attr( $id . '-error' ) . '" role="alert" hidden></p>';
		echo '<form method="post" id="' . esc_attr( $id . '-form' ) . '">' . $this->nonce(); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- output of wp_nonce_field().
		if ( 'interrupted' === $p['state'] ) {
			echo '<button type="submit" class="button button-primary" name="cfb_do" value="resume" id="' . esc_attr( $id . '-resume' ) . '">' . esc_html__( 'Resume', 'tribino' ) . '</button> ';
		}
		echo '<button type="submit" class="button" name="cfb_do" value="cancel" id="' . esc_attr( $id . '-cancel' ) . '">' . esc_html__( 'Cancel the update', 'tribino' ) . '</button></form>';
		echo '</div>';
		if ( 'running' === $p['state'] ) {
			$config = array(
				'url'      => admin_url( 'admin-ajax.php' ),
				'action'   => $this->prefix . '_sheet_job',
				'nonce'    => wp_create_nonce( $this->prefix . '_sheet_job' ),
				'id'       => $id,
				'retrying' => __( 'Could not refresh the progress. Retrying...', 'tribino' ),
			);
			echo '<script id="' . esc_attr( $id . '-script' ) . '">' . self::pollScript( (string) wp_json_encode( $config ) ) . '</script>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- static script and JSON of wp_json_encode().
		}
	}

	/**
	 * Polls the progress every 2 s; reloads the page when the job stops.
	 *
	 * @param string $config JSON.
	 * @return string JavaScript.
	 */
	private static function pollScript( string $config ): string {
		return '(function(c){var bar=document.getElementById(c.id+"-bar"),text=document.getElementById(c.id+"-text"),err=document.getElementById(c.id+"-error");'
			. 'function tick(){fetch(c.url,{method:"POST",credentials:"same-origin",body:new URLSearchParams({action:c.action,_ajax_nonce:c.nonce})})'
			. '.then(function(r){return r.json();}).then(function(r){if(!r||!r.success){throw new Error(r&&r.data&&r.data.message?r.data.message:c.retrying);}'
			. 'err.hidden=true;bar.max=Math.max(1,r.data.total);bar.value=r.data.done;text.textContent=r.data.text;'
			. 'if(r.data.state!=="running"){window.location.reload();return;}setTimeout(tick,2000);})'
			. '.catch(function(e){err.textContent=e&&e.message?e.message:c.retrying;err.hidden=false;setTimeout(tick,5000);});}'
			. 'setTimeout(tick,2000);})(' . $config . ');';
	}

	/**
	 * Message after a redirect or a refused post.
	 *
	 * @param string $id  Id base.
	 * @param string $msg Message key.
	 */
	private function message( string $id, string $msg ): void {
		$texts = array(
			'settings_saved'     => array( 'success', __( 'Settings saved. The product pages show them now.', 'tribino' ) ),
			'validated'          => array( 'success', __( 'Hazard sheet saved. Now choose the products it applies to.', 'tribino' ) ),
			'validated_tab'      => array( 'success', __( 'Hazard sheet saved. Choose it in the "Hazard (CLP)" tab of each product it applies to.', 'tribino' ) ),
			'saved'              => array( 'success', __( 'Hazard sheet saved. Its products are updated with the new values.', 'tribino' ) ),
			'discarded'          => array( 'success', __( 'Sheet discarded. Its safety data sheet stays in your media library.', 'tribino' ) ),
			'deleted'            => array( 'success', __( 'Hazard sheet deleted. Its products no longer show it; their nominal quantity stays.', 'tribino' ) ),
			'cancelled'          => array( 'info', __( 'Update cancelled. The products already updated keep their values.', 'tribino' ) ),
			'gone'               => array( 'warning', __( 'This hazard sheet no longer exists. It may have been deleted in another tab.', 'tribino' ) ),
			'busy'               => array( 'error', __( 'Another update is still running. Wait for it to finish or cancel it.', 'tribino' ) ),
			'none_ticked'        => array( 'error', __( 'Tick at least one product.', 'tribino' ) ),
			'confirm_quantities' => array( 'error', __( 'Not attached: tick "The nominal quantities match the labels" after checking them, or empty the quantities you are not sure of.', 'tribino' ) ),
			'no_file'            => array( 'error', __( 'Choose at least one PDF file.', 'tribino' ) ),
			'not_created'        => array( 'error', __( 'The hazard sheet could not be created. Try again; if it happens again, contact support.', 'tribino' ) ),
		);
		if ( 'imported' === $msg ) {
			$this->importResults( $id );
			return;
		}
		if ( ! isset( $texts[ $msg ] ) ) {
			return;
		}
		list( $level, $text ) = $texts[ $msg ];
		echo '<div class="' . esc_attr( 'notice notice-' . $level ) . '" id="' . esc_attr( $id . '-msg' ) . '"' . ( 'error' === $level ? ' role="alert"' : ' role="status"' ) . '><p id="' . esc_attr( $id . '-msg-text' ) . '">' . esc_html( $text ) . '</p></div>';
	}


	/**
	 * Buttons to start: import (main action), manual entry.
	 *
	 * @param string $id Id base.
	 */
	private function startButtons( string $id ): void {
		echo '<form method="post" class="cfb-start" id="' . esc_attr( $id . '-start' ) . '">' . $this->nonce(); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- output of wp_nonce_field().
		echo '<button type="submit" class="' . esc_attr( Core::pro() ? 'button button-hero' : 'button button-primary button-hero' ) . '" name="cfb_do" value="manual" id="' . esc_attr( $id . '-start-manual' ) . '">' . esc_html__( 'Enter codes manually', 'tribino' ) . '</button>';
		echo '</form>';
	}

	/**
	 * Sheets and their products; the three ways to start when there is none.
	 *
	 * @param string $id Id base.
	 */
	private function renderList( string $id ): void {
		$sheets = $this->store->all();
		if ( array() === $sheets ) {
			echo '<div class="cfb-box cfb-empty" id="' . esc_attr( $id . '-empty' ) . '">';
			echo '<h2 id="' . esc_attr( $id . '-empty-title' ) . '">' . esc_html__( 'Which of your products are hazardous?', 'tribino' ) . '</h2>';
			echo '<p id="' . esc_attr( $id . '-empty-text' ) . '">' . esc_html(
				Core::pro()
				? __( 'No hazard information yet. Import the safety data sheet (SDS) of a product: the plugin reads its section 2 and proposes the pictograms, signal word and statements, for you to check. One sheet then serves all the products that share it, such as every size of a fragrance.', 'tribino' )
				: __( 'No hazard information yet. Enter the codes of section 2 of the product\'s safety data sheet (SDS): pictograms, signal word and statements. One sheet then serves all the products that share it, such as every size of a fragrance.', 'tribino' )
			) . '</p>';
			$this->startButtons( $id );
			echo '<details class="cfb-help" id="' . esc_attr( $id . '-unsure' ) . '"><summary id="' . esc_attr( $id . '-unsure-title' ) . '">' . esc_html__( 'I do not know if my products are hazardous', 'tribino' ) . '</summary>';
			echo '<p id="' . esc_attr( $id . '-unsure-text' ) . '">' . esc_html__( 'Section 2 "Hazards identification" of the safety data sheet says it. Ask your supplier for the SDS of each product or fragrance oil: suppliers must give it. If section 2 says the mixture is not classified, the product needs no hazard label. The plugin never decides it for you.', 'tribino' ) . '</p></details>';
			echo '</div>';
			return;
		}
		if ( '' === Settings::supplierLine( Settings::load( $this->prefix ) ) ) {
			echo '<div class="notice notice-warning inline" id="' . esc_attr( $id . '-no-supplier' ) . '"><p id="' . esc_attr( $id . '-no-supplier-text' ) . '">' . esc_html__( 'The supplier is missing from the hazard information (name, address, telephone: CLP Article 17(1)(a)).', 'tribino' ) . ' <a href="' . esc_url( self::url( $this->prefix, array( 'view' => 'settings' ) ) ) . '" id="' . esc_attr( $id . '-no-supplier-link' ) . '">' . esc_html__( 'Add it in the settings', 'tribino' ) . '</a></p></div>';
		}
		$this->startButtons( $id );
		$counts = $this->store->attachedCounts();
		echo '<table class="widefat striped cfb-table" id="' . esc_attr( $id . '-table' ) . '"><thead id="' . esc_attr( $id . '-table-head' ) . '"><tr id="' . esc_attr( $id . '-table-head-row' ) . '">';
		$cols = array(
			'name'     => __( 'Hazard sheet', 'tribino' ),
			'status'   => __( 'Status', 'tribino' ),
			'sds'      => __( 'SDS version', 'tribino' ),
			'products' => __( 'Products', 'tribino' ),
			'actions'  => __( 'Actions', 'tribino' ),
		);
		foreach ( $cols as $key => $label ) {
			echo '<th scope="col" id="' . esc_attr( $id . '-col-' . $key ) . '">' . esc_html( $label ) . '</th>';
		}
		echo '</tr></thead><tbody id="' . esc_attr( $id . '-table-body' ) . '">';
		foreach ( $sheets as $s ) {
			$rid   = $id . '-sheet-' . $s['id'];
			$valid = 'publish' === $s['status'];
			$n     = (int) ( $counts[ $s['id'] ] ?? 0 );
			$sds   = trim( (string) $s['state']['fields']['version']['value'] . ' ' . (string) $s['state']['fields']['date']['value'] );
			echo '<tr id="' . esc_attr( $rid ) . '">';
			echo '<td data-colname="' . esc_attr( $cols['name'] ) . '" id="' . esc_attr( $rid . '-name' ) . '"><strong id="' . esc_attr( $rid . '-name-text' ) . '">' . esc_html( $s['name'] ) . '</strong>';
			if ( $valid && is_array( $s['sheet'] ) ) {
				echo '<br id="' . esc_attr( $rid . '-codes-break' ) . '"><span class="description" id="' . esc_attr( $rid . '-codes' ) . '">' . esc_html( implode( ' ', array_merge( (array) $s['sheet']['pictograms'], (array) $s['sheet']['h'], (array) $s['sheet']['euh'] ) ) ) . '</span>';
			}
			echo '</td>';
			echo '<td data-colname="' . esc_attr( $cols['status'] ) . '" id="' . esc_attr( $rid . '-status' ) . '">' . ( $valid ? esc_html__( 'Validated', 'tribino' ) : '<span class="cfb-todo" id="' . esc_attr( $rid . '-todo' ) . '">' . esc_html__( 'To check', 'tribino' ) . '</span>' ) . '</td>';
			echo '<td data-colname="' . esc_attr( $cols['sds'] ) . '" id="' . esc_attr( $rid . '-sds' ) . '">' . esc_html( '' !== $sds ? $sds : '-' ) . '</td>';
			echo '<td data-colname="' . esc_attr( $cols['products'] ) . '" id="' . esc_attr( $rid . '-products' ) . '">' . esc_html( number_format_i18n( $n ) ) . '</td>';
			echo '<td data-colname="' . esc_attr( $cols['actions'] ) . '" id="' . esc_attr( $rid . '-actions' ) . '">';
			if ( $valid ) {
				echo '<a class="button button-small" href="' . esc_url(
					self::url(
						$this->prefix,
						array(
							'view'  => 'edit',
							'sheet' => $s['id'],
						)
					)
				) . '" id="' . esc_attr( $rid . '-edit' ) . '">' . esc_html__( 'Edit', 'tribino' ) . '</a> ';
			} else {
				echo '<a class="button button-small button-primary" href="' . esc_url(
					self::url(
						$this->prefix,
						array(
							'view'  => 'edit',
							'sheet' => $s['id'],
						)
					)
				) . '" id="' . esc_attr( $rid . '-edit' ) . '">' . esc_html__( 'Check and save', 'tribino' ) . '</a> ';
			}
			echo '<a class="button button-small button-link-delete" href="' . esc_url(
				self::url(
					$this->prefix,
					array(
						'view'  => 'delete',
						'sheet' => $s['id'],
					)
				)
			) . '" id="' . esc_attr( $rid . '-delete' ) . '">' . esc_html__( 'Delete', 'tribino' ) . '</a>';
			echo '</td></tr>';
		}
		echo '</tbody></table>';
	}


	/**
	 * Validation form of a sheet.
	 *
	 * @param string  $id    Id base.
	 * @param array   $sheet Sheet.
	 * @param ClpData $data  Tables.
	 */
	private function renderEdit( string $id, array $sheet, ClpData $data ): void {
		$refused = null !== $this->refused && isset( $this->refused['check'] );
		$state   = $refused ? $this->refused['state'] : $sheet['state'];
		$read    = $sheet['read'];
		echo '<p id="' . esc_attr( $id . '-back-row' ) . '"><a href="' . esc_url( self::url( $this->prefix ) ) . '" id="' . esc_attr( $id . '-back' ) . '">' . esc_html__( 'Back to the hazard sheets', 'tribino' ) . '</a></p>';
		if ( 'draft' === $sheet['status'] && 'manual' !== $read['status'] ) {
			$ok = 'ok' === $read['status'];
			echo '<div class="' . esc_attr( 'notice inline ' . ( $ok ? 'notice-info' : 'notice-warning' ) ) . '" id="' . esc_attr( $id . '-read' ) . '"><p id="' . esc_attr( $id . '-read-text' ) . '"><strong id="' . esc_attr( $id . '-read-file' ) . '">' . esc_html( (string) $read['file'] ) . '</strong>: ' . esc_html( Messages::readStatus( (string) $read['status'] ) ) . '</p></div>';
		}
		if ( $sheet['attachment'] > 0 ) {
			$url = wp_get_attachment_url( $sheet['attachment'] );
			if ( $url ) {
				echo '<p id="' . esc_attr( $id . '-sds-open' ) . '"><a href="' . esc_url( $url ) . '" target="_blank" rel="noopener" id="' . esc_attr( $id . '-sds-link' ) . '">' . esc_html__( 'Open the safety data sheet (new tab)', 'tribino' ) . '</a></p>';
			}
		}
		$view = new SheetFormView( $id . '-sheet', $data, $this->lang(), $this->assets );
		$view->render(
			$sheet,
			$state,
			$refused ? $this->refused['check'] : null,
			$this->nonce(),
			array(
				'line' => Settings::supplierLine( Settings::load( $this->prefix ) ),
				'url'  => self::url( $this->prefix, array( 'view' => 'settings' ) ),
			)
		);
		if ( $refused ) {
			echo '<script id="' . esc_attr( $id . '-focus' ) . '">(function(){var e=document.getElementById(' . wp_json_encode( $id . '-sheet-form-errors' ) . ');if(e){e.focus();}})();</script>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- static script, id of wp_json_encode().
		}
	}


	/**
	 * Confirmation of a deletion.
	 *
	 * @param string $id    Id base.
	 * @param array  $sheet Sheet.
	 */
	private function renderDelete( string $id, array $sheet ): void {
		$n   = count( $this->store->attachedIds( $sheet['id'] ) );
		$id .= '-confirm';
		echo '<form method="post" class="cfb-box" id="' . esc_attr( $id ) . '">' . $this->nonce(); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- output of wp_nonce_field().
		echo '<input type="hidden" name="sheet" value="' . esc_attr( (string) $sheet['id'] ) . '" id="' . esc_attr( $id . '-sheet' ) . '">';
		/* translators: %s: name of the hazard sheet. */
		echo '<h2 id="' . esc_attr( $id . '-title' ) . '">' . esc_html( sprintf( __( 'Delete "%s"?', 'tribino' ), $sheet['name'] ) ) . '</h2>';
		echo '<p id="' . esc_attr( $id . '-text' ) . '">' . esc_html(
			0 === $n
				? __( 'No product uses it. Its safety data sheet stays in your media library.', 'tribino' )
				/* translators: %s: number of products and variations. */
				: sprintf( _n( '%s product or variation will no longer show this hazard information. Their nominal quantity stays.', '%s products and variations will no longer show this hazard information. Their nominal quantity stays.', $n, 'tribino' ), number_format_i18n( $n ) )
		) . '</p>';
		echo '<p class="submit" id="' . esc_attr( $id . '-actions' ) . '"><button type="submit" class="button button-primary button-link-delete" name="cfb_do" value="delete" id="' . esc_attr( $id . '-submit' ) . '">' . esc_html__( 'Delete the hazard sheet', 'tribino' ) . '</button> ';
		echo '<a class="button" href="' . esc_url( self::url( $this->prefix ) ) . '" id="' . esc_attr( $id . '-back' ) . '">' . esc_html__( 'Keep it', 'tribino' ) . '</a></p>';
		echo '</form>';
	}

	/**
	 * Style of the list, import and attach views.
	 *
	 * @param string $id Id of the screen.
	 * @return string CSS.
	 */
	private static function css( string $id ): string {
		$s = '#' . $id;
		return $s . ' .cfb-start{margin:8px 0 16px;display:flex;flex-wrap:wrap;gap:8px}'
			. $s . ' .cfb-empty{max-width:720px}'
			. $s . ' .cfb-help summary{cursor:pointer;font-weight:600}'
			. $s . ' .cfb-todo{color:#996800;font-weight:600}'
			. $s . ' .cfb-table{max-width:1100px}'
			. $s . ' .cfb-filters{display:flex;flex-wrap:wrap;gap:0 24px}'
			. $s . ' .cfb-q{margin:2px 0}'
			. $s . ' .cfb-attached{margin:0 0 8px}'
			. $s . ' progress{width:100%;max-width:40em;height:1.5em}'
			. $s . ' .cfb-busy .spinner{float:none;margin:0 4px 0 0}'
			. $s . ' .nav-tab-wrapper{margin-bottom:16px}'
			. $s . ' .cfb-langs{display:grid;grid-template-columns:repeat(auto-fill,minmax(10em,1fr));gap:0 16px;margin:0 0 8px 24px}'
			. '@media screen and (max-width:782px){' . $s . ' .cfb-table thead{display:none}' . $s . ' .cfb-table td,' . $s . ' .cfb-table th.check-column{display:block;width:auto}' . $s . ' .cfb-table td[data-colname]:before{content:attr(data-colname);display:block;font-weight:600}}';
	}
}
