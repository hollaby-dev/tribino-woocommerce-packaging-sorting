<?php
/**
 * Exempt products screen of the US retail delivery fee plugin (docs/apps/A4-frais-livraison-us.md 4 and 6).
 *
 * @package Cfb\Emballage
 */

namespace Cfb\Emballage\DeliveryFee;

use Cfb\Emballage\Admin\AttributeSchema;

/**
 * Groups first (category, tag or tax class, with a count before saving: "312 products will be
 * left out of the Minnesota threshold"), suggestions read from the names of the categories and
 * tags (food, grocery, baby, pharmacy), then a CSV import by SKU whose refused lines are listed
 * with their reason. Empty: "No exempt product. Minnesota food and medicine are usually exempt."
 * One product at a time: the "Retail delivery fee" fields of the product (Module::productFields()).
 */
final class ExemptionsScreen {

	/**
	 * Largest CSV file read, in bytes.
	 */
	const MAX_BYTES = 1048576;

	/**
	 * Refused lines kept for the result screen.
	 */
	const MAX_ERRORS = 200;

	/**
	 * Module.
	 *
	 * @var Module
	 */
	private $module;

	/**
	 * Exemptions store.
	 *
	 * @var Exemptions
	 */
	private $exemptions;

	/**
	 * Screen of one plugin.
	 *
	 * @param Module     $module     Module.
	 * @param Exemptions $exemptions Exemptions store.
	 */
	public function __construct( Module $module, Exemptions $exemptions ) {
		$this->module     = $module;
		$this->exemptions = $exemptions;
	}

	/**
	 * Url of the screen.
	 *
	 * @param string $slug Slug of the home screen.
	 * @param array  $args Query arguments.
	 * @return string Url.
	 */
	public static function url( string $slug, array $args = array() ): string {
		return add_query_arg( array( 'page' => $slug . '-exemptions' ) + $args, admin_url( 'admin.php' ) );
	}

	/**
	 * Hooks the page and its forms.
	 */
	public function register(): void {
		add_action( 'admin_menu', array( $this, 'menu' ), 56 );
		add_action( 'admin_post_' . $this->module->prefix() . '_exemptions', array( $this, 'save' ) );
	}

	/**
	 * Adds the screen under WooCommerce.
	 */
	public function menu(): void {
		/* translators: %s: plugin name. */
		$menu = sprintf( __( '%s: exempt products', 'tribino' ), $this->module->name() );
		add_submenu_page( 'woocommerce', __( 'Exempt products', 'tribino' ), $menu, 'manage_woocommerce', $this->module->slug() . '-exemptions', array( $this, 'render' ) );
	}

	/**
	 * Exemption field of each state.
	 *
	 * @return array State => field.
	 */
	private function fields(): array {
		return Exemptions::fields( $this->module->rules() );
	}

	/**
	 * Back to the screen.
	 *
	 * @param array $args Query arguments.
	 */
	private function back( array $args ): void {
		wp_safe_redirect( self::url( $this->module->slug(), $args ) );
		exit;
	}

	/**
	 * Group of the posted form, null when a part is missing or unknown.
	 *
	 * @return array|null Group.
	 */
	private function postedGroup(): ?array {
		// phpcs:disable WordPress.Security.NonceVerification.Missing -- checked in save().
		$group  = isset( $_POST['group'] ) ? sanitize_text_field( wp_unslash( $_POST['group'] ) ) : '';
		$target = isset( $_POST['target'] ) ? sanitize_text_field( wp_unslash( $_POST['target'] ) ) : '';
		// phpcs:enable
		$g = explode( ':', $group, 2 );
		$t = explode( ':', $target, 2 );
		if ( 2 !== count( $g ) || 2 !== count( $t ) ) {
			return null;
		}
		return Exemptions::group( $g[0], $g[1], $t[0], $t[1], $this->fields() );
	}

	/**
	 * Forms of the screen (`admin-post.php`): preview, add, remove, CSV import.
	 */
	public function save(): void {
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			wp_die( esc_html__( 'You are not allowed to change these settings.', 'tribino' ), '', array( 'response' => 403 ) );
		}
		$prefix = $this->module->prefix();
		check_admin_referer( $prefix . '_exemptions', $prefix . '_nonce' );
		$do     = isset( $_POST['do'] ) ? sanitize_key( wp_unslash( $_POST['do'] ) ) : '';
		$groups = $this->exemptions->groups();
		if ( 'preview' === $do || 'add' === $do ) {
			$g = $this->postedGroup();
			if ( null === $g ) {
				$this->back( array( 'msg' => 'invalid' ) );
			}
			if ( 'preview' === $do ) {
				$this->back(
					array(
						'preview' => array(
							'by'     => $g['by'],
							'term'   => $g['term'],
							'target' => $g['state'] . ':' . ( true === $g['value'] ? 'exempt' : $g['value'] ),
						),
					)
				);
			}
			$this->back( array( 'msg' => $this->exemptions->saveGroups( Exemptions::withGroup( $groups, $g ) ) ? 'added' : 'error' ) );
		}
		if ( 'remove' === $do ) {
			$at = isset( $_POST['index'] ) ? absint( $_POST['index'] ) : -1;
			if ( ! isset( $groups[ $at ] ) ) {
				$this->back( array( 'msg' => 'invalid' ) );
			}
			unset( $groups[ $at ] );
			$this->back( array( 'msg' => $this->exemptions->saveGroups( $groups ) ? 'removed' : 'error' ) );
		}
		if ( 'csv' === $do ) {
			$this->back( array( 'msg' => $this->import() ) );
		}
		$this->back( array( 'msg' => 'invalid' ) );
	}

	/**
	 * Reads the uploaded CSV and writes the products; the result waits for the screen in a
	 * transient of the user.
	 *
	 * @return string Message key.
	 */
	private function import(): string {
		// phpcs:disable WordPress.Security.NonceVerification.Missing,WordPress.Security.ValidatedSanitizedInput -- nonce checked in save(); the file is read as text and every cell is checked.
		$file = isset( $_FILES['csv'] ) && is_array( $_FILES['csv'] ) ? $_FILES['csv'] : null;
		// phpcs:enable
		if ( null === $file || UPLOAD_ERR_NO_FILE === (int) ( $file['error'] ?? UPLOAD_ERR_NO_FILE ) ) {
			return 'csv_missing';
		}
		$tmp = (string) ( $file['tmp_name'] ?? '' );
		if ( UPLOAD_ERR_OK !== (int) $file['error'] || (int) ( $file['size'] ?? 0 ) > self::MAX_BYTES || ! is_uploaded_file( $tmp ) ) {
			return 'csv_unreadable';
		}
		$text = file_get_contents( $tmp ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- local uploaded file.
		if ( false === $text ) {
			return 'csv_unreadable';
		}
		$parsed  = Exemptions::parseCsv( $text, $this->fields() );
		$errors  = $parsed['errors'];
		$updated = 0;
		foreach ( $parsed['rows'] as $row ) {
			$id      = (int) wc_get_product_id_by_sku( $row['sku'] );
			$product = $id ? wc_get_product( $id ) : null;
			if ( ! $product ) {
				$errors[] = array(
					'line'  => $row['line'],
					'sku'   => $row['sku'],
					'code'  => 'sku_unknown',
					'value' => '',
				);
				continue;
			}
			$key = AttributeSchema::metaKey( $row['attribute'] );
			if ( null === $row['value'] ) {
				$product->delete_meta_data( $key );
			} else {
				$product->update_meta_data( $key, AttributeSchema::encode( $row['value'] ) );
			}
			$product->save();
			++$updated;
		}
		usort(
			$errors,
			static function ( array $a, array $b ): int {
				return $a['line'] <=> $b['line'];
			}
		);
		set_transient(
			$this->module->prefix() . '_csv_' . get_current_user_id(),
			array(
				'updated' => $updated,
				'refused' => count( $errors ),
				'errors'  => array_slice( $errors, 0, self::MAX_ERRORS ),
			),
			HOUR_IN_SECONDS
		);
		return 'csv';
	}

	/**
	 * Screen.
	 */
	public function render(): void {
		$id = $this->module->slug() . '-exemptions';
		echo '<div class="wrap" id="' . esc_attr( $id ) . '">';
		echo '<h1 id="' . esc_attr( $id . '-title' ) . '">' . esc_html__( 'Exempt products', 'tribino' ) . '</h1>';
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			echo '<div class="notice notice-error" id="' . esc_attr( $id . '-denied' ) . '" role="alert"><p id="' . esc_attr( $id . '-denied-text' ) . '">' . esc_html__( 'You are not allowed to change these settings.', 'tribino' ) . '</p></div></div>';
			return;
		}
		$fields = $this->fields();
		if ( array() === $fields ) {
			echo '<div class="notice notice-error inline" id="' . esc_attr( $id . '-error' ) . '" role="alert"><p id="' . esc_attr( $id . '-error-text' ) . '">' . esc_html__( 'The rules of the plugin could not be read. Reinstall the plugin; if it happens again, contact support.', 'tribino' ) . '</p></div></div>';
			return;
		}
		echo '<p id="' . esc_attr( $id . '-intro' ) . '" style="max-width:720px">' . esc_html__( 'Products that are not taxed (tax status "None" or the Zero rate class) are left out already. Mark here the products a state exempts on top: Colorado charges no fee when every item of the order is exempt; Minnesota leaves exempt items out of its order threshold.', 'tribino' ) . '</p>';
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- read only: what to show.
		$msg     = isset( $_GET['msg'] ) ? sanitize_key( wp_unslash( $_GET['msg'] ) ) : '';
		$preview = isset( $_GET['preview'] ) && is_array( $_GET['preview'] ) ? array_map( 'sanitize_text_field', (array) wp_unslash( $_GET['preview'] ) ) : null;
		// phpcs:enable
		$this->renderMessage( $id, $msg );
		$groups = $this->exemptions->groups();
		$terms  = Catalog::terms();
		if ( null !== $preview ) {
			$this->renderPreview( $id . '-preview', $preview, $fields, $terms );
		}
		$this->renderGroups( $id . '-groups', $groups, $fields, $terms );
		$this->renderAdd( $id . '-add', $fields, $terms, Exemptions::suggestions( $terms, $fields, $groups ) );
		$this->renderCsv( $id . '-csv', $fields, 'csv' === $msg );
		echo '</div>';
	}

	/**
	 * Result of the last form.
	 *
	 * @param string $id  Id prefix.
	 * @param string $msg Message key.
	 */
	private function renderMessage( string $id, string $msg ): void {
		$texts = array(
			'added'          => array( 'success', __( 'Exemption saved. It applies to the next carts.', 'tribino' ) ),
			'removed'        => array( 'success', __( 'Exemption removed. It no longer applies to the next carts.', 'tribino' ) ),
			'invalid'        => array( 'error', __( 'Choose the products and what applies to them. Nothing was changed.', 'tribino' ) ),
			'error'          => array( 'error', __( 'The exemptions could not be saved. Nothing was changed. Try again.', 'tribino' ) ),
			'csv_missing'    => array( 'error', __( 'Choose a CSV file first. Nothing was changed.', 'tribino' ) ),
			'csv_unreadable' => array( 'error', __( 'The file could not be read: send a CSV file of 1 MB at most. Nothing was changed.', 'tribino' ) ),
		);
		if ( ! isset( $texts[ $msg ] ) ) {
			return;
		}
		list( $type, $text ) = $texts[ $msg ];
		echo '<div class="notice notice-' . esc_attr( $type ) . ' inline" id="' . esc_attr( $id . '-message' ) . '" role="' . ( 'error' === $type ? 'alert' : 'status' ) . '"><p id="' . esc_attr( $id . '-message-text' ) . '">' . esc_html( $text ) . '</p></div>';
	}

	/**
	 * Form fields that carry a group and its target.
	 *
	 * @param string $id     Id prefix.
	 * @param array  $g      Group.
	 * @param string $action Form action (`preview`, `add`).
	 * @param string $label  Button label.
	 * @param string $button Button class.
	 */
	private function groupForm( string $id, array $g, string $action, string $label, string $button ): void {
		$prefix = $this->module->prefix();
		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" id="' . esc_attr( $id ) . '" style="display:inline">';
		echo '<input type="hidden" name="action" id="' . esc_attr( $id . '-action' ) . '" value="' . esc_attr( $prefix . '_exemptions' ) . '">';
		echo '<input type="hidden" name="do" id="' . esc_attr( $id . '-do' ) . '" value="' . esc_attr( $action ) . '">';
		echo '<input type="hidden" name="group" id="' . esc_attr( $id . '-group' ) . '" value="' . esc_attr( $g['by'] . ':' . $g['term'] ) . '">';
		echo '<input type="hidden" name="target" id="' . esc_attr( $id . '-target' ) . '" value="' . esc_attr( $g['state'] . ':' . ( true === $g['value'] ? 'exempt' : $g['value'] ) ) . '">';
		echo Module::nonceInput( $id . '-nonce', $prefix . '_exemptions', $prefix . '_nonce' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- nonceInput() escapes.
		echo '<button type="submit" class="' . esc_attr( $button ) . '" id="' . esc_attr( $id . '-submit' ) . '">' . esc_html( $label ) . '</button></form>';
	}

	/**
	 * Count of a group before it is saved, with Confirm and Cancel.
	 *
	 * @param string $id      Id prefix.
	 * @param array  $preview Array( 'by', 'term', 'target' ).
	 * @param array  $fields  State => field.
	 * @param array  $terms   Categories and tags.
	 */
	private function renderPreview( string $id, array $preview, array $fields, array $terms ): void {
		$t    = explode( ':', (string) ( $preview['target'] ?? '' ), 2 );
		$g    = 2 === count( $t ) ? Exemptions::group( (string) ( $preview['by'] ?? '' ), (string) ( $preview['term'] ?? '' ), $t[0], $t[1], $fields ) : null;
		$name = null === $g ? '' : Catalog::groupName( $g, $terms );
		if ( null === $g || '' === $name ) {
			$this->renderMessage( $id, 'invalid' );
			return;
		}
		$n     = count( Catalog::groupIds( $g ) );
		$field = $fields[ $g['state'] ];
		$state = Labels::state( $g['state'] );
		if ( 'boolean' === $field['type'] ) {
			/* translators: 1: number of products, 2: US state, such as Colorado. */
			$text = sprintf( _n( '%1$d product will be exempt from the %2$s fee.', '%1$d products will be exempt from the %2$s fee.', $n, 'tribino' ), $n, $state );
		} elseif ( in_array( $g['value'], $field['counted'], true ) ) {
			/* translators: 1: number of products, 2: US state, such as Minnesota. */
			$text = sprintf( _n( '%1$d product will count toward the %2$s threshold, even when not taxed.', '%1$d products will count toward the %2$s threshold, even when not taxed.', $n, 'tribino' ), $n, $state );
		} else {
			/* translators: 1: number of products, 2: US state, such as Minnesota. */
			$text = sprintf( _n( '%1$d product will be left out of the %2$s threshold.', '%1$d products will be left out of the %2$s threshold.', $n, 'tribino' ), $n, $state );
		}
		echo '<div class="notice notice-info inline" id="' . esc_attr( $id ) . '" role="status" style="padding:8px 12px">';
		echo '<p id="' . esc_attr( $id . '-group' ) . '"><strong id="' . esc_attr( $id . '-name' ) . '">' . esc_html( $name ) . '</strong> - ' . esc_html( Labels::effect( $g['state'], $field, $g['value'] ) ) . '</p>';
		echo '<p id="' . esc_attr( $id . '-count' ) . '">' . esc_html( $text ) . '</p>';
		echo '<p id="' . esc_attr( $id . '-actions' ) . '">';
		$this->groupForm( $id . '-confirm', $g, 'add', __( 'Confirm', 'tribino' ), 'button button-primary' );
		echo ' <a class="button" id="' . esc_attr( $id . '-cancel' ) . '" href="' . esc_url( self::url( $this->module->slug() ) ) . '">' . esc_html__( 'Cancel', 'tribino' ) . '</a></p></div>';
	}

	/**
	 * Saved groups, or the empty state.
	 *
	 * @param string $id     Id prefix.
	 * @param array  $groups Groups.
	 * @param array  $fields State => field.
	 * @param array  $terms  Categories and tags.
	 */
	private function renderGroups( string $id, array $groups, array $fields, array $terms ): void {
		echo '<h2 id="' . esc_attr( $id . '-title' ) . '">' . esc_html__( 'By group of products', 'tribino' ) . '</h2>';
		if ( array() === $groups ) {
			echo '<p class="cfb-rdf-empty" id="' . esc_attr( $id . '-empty' ) . '">' . esc_html__( 'No exempt product. Minnesota food and medicine are usually exempt.', 'tribino' ) . '</p>';
			return;
		}
		echo '<table class="widefat striped" id="' . esc_attr( $id . '-table' ) . '" style="max-width:900px"><thead id="' . esc_attr( $id . '-head' ) . '"><tr id="' . esc_attr( $id . '-head-row' ) . '">';
		echo '<th scope="col" id="' . esc_attr( $id . '-col-products' ) . '">' . esc_html__( 'Products', 'tribino' ) . '</th>';
		echo '<th scope="col" id="' . esc_attr( $id . '-col-effect' ) . '">' . esc_html__( 'What applies', 'tribino' ) . '</th>';
		echo '<th scope="col" id="' . esc_attr( $id . '-col-action' ) . '"><span class="screen-reader-text" id="' . esc_attr( $id . '-col-action-text' ) . '">' . esc_html__( 'Actions', 'tribino' ) . '</span></th>';
		echo '</tr></thead><tbody id="' . esc_attr( $id . '-body' ) . '">';
		foreach ( $groups as $i => $g ) {
			$r     = $id . '-row-' . $i;
			$name  = Catalog::groupName( $g, $terms );
			$field = $fields[ $g['state'] ] ?? null;
			echo '<tr id="' . esc_attr( $r ) . '">';
			echo '<td id="' . esc_attr( $r . '-products' ) . '">' . esc_html( '' !== $name ? $name : __( 'Deleted category, tag or tax class: this exemption no longer applies.', 'tribino' ) ) . '</td>';
			echo '<td id="' . esc_attr( $r . '-effect' ) . '">' . esc_html( null === $field ? $g['state'] : Labels::effect( $g['state'], $field, $g['value'] ) ) . '</td>';
			echo '<td id="' . esc_attr( $r . '-action' ) . '">';
			$prefix = $this->module->prefix();
			echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" id="' . esc_attr( $r . '-form' ) . '">';
			echo '<input type="hidden" name="action" id="' . esc_attr( $r . '-form-action' ) . '" value="' . esc_attr( $prefix . '_exemptions' ) . '">';
			echo '<input type="hidden" name="do" id="' . esc_attr( $r . '-form-do' ) . '" value="remove">';
			echo '<input type="hidden" name="index" id="' . esc_attr( $r . '-form-index' ) . '" value="' . esc_attr( (string) $i ) . '">';
			echo Module::nonceInput( $r . '-form-nonce', $prefix . '_exemptions', $prefix . '_nonce' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- nonceInput() escapes.
			echo '<button type="submit" class="button-link button-link-delete" id="' . esc_attr( $r . '-remove' ) . '">' . esc_html__( 'Remove', 'tribino' ) . '</button></form></td></tr>';
		}
		echo '</tbody></table>';
	}

	/**
	 * Suggestions and the form to add a group.
	 *
	 * @param string $id          Id prefix.
	 * @param array  $fields      State => field.
	 * @param array  $terms       Categories and tags.
	 * @param array  $suggestions See Exemptions::suggestions().
	 */
	private function renderAdd( string $id, array $fields, array $terms, array $suggestions ): void {
		echo '<h2 id="' . esc_attr( $id . '-title' ) . '">' . esc_html__( 'Add an exemption', 'tribino' ) . '</h2>';
		if ( $suggestions ) {
			echo '<p id="' . esc_attr( $id . '-suggest-intro' ) . '">' . esc_html__( 'Suggested from the names of your categories and tags:', 'tribino' ) . '</p><ul id="' . esc_attr( $id . '-suggest' ) . '">';
			foreach ( array_slice( $suggestions, 0, 10 ) as $i => $s ) {
				$li = $id . '-suggest-' . $i;
				echo '<li id="' . esc_attr( $li ) . '">' . esc_html( Catalog::groupName( $s, $terms ) . ' - ' . Labels::effect( $s['state'], $fields[ $s['state'] ], $s['value'] ) ) . ' ';
				$this->groupForm( $li . '-form', $s, 'preview', __( 'Check and add', 'tribino' ), 'button button-small' );
				echo '</li>';
			}
			echo '</ul>';
		}
		$prefix = $this->module->prefix();
		$form   = $id . '-form';
		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" id="' . esc_attr( $form ) . '">';
		echo '<input type="hidden" name="action" id="' . esc_attr( $form . '-action' ) . '" value="' . esc_attr( $prefix . '_exemptions' ) . '">';
		echo '<input type="hidden" name="do" id="' . esc_attr( $form . '-do' ) . '" value="preview">';
		echo Module::nonceInput( $form . '-nonce', $prefix . '_exemptions', $prefix . '_nonce' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- nonceInput() escapes.
		echo '<p id="' . esc_attr( $form . '-group-row' ) . '"><label id="' . esc_attr( $form . '-group-label' ) . '" style="display:block;margin-bottom:4px" for="' . esc_attr( $form . '-group' ) . '">' . esc_html__( 'Products', 'tribino' ) . '</label>';
		echo '<select name="group" required id="' . esc_attr( $form . '-group' ) . '"><option value="" id="' . esc_attr( $form . '-group-none' ) . '">' . esc_html__( 'Choose a category, tag or tax class', 'tribino' ) . '</option>';
		$kinds = array(
			'category' => __( 'Categories', 'tribino' ),
			'tag'      => __( 'Tags', 'tribino' ),
		);
		foreach ( $kinds as $by => $label ) {
			echo '<optgroup label="' . esc_attr( $label ) . '" id="' . esc_attr( $form . '-group-' . $by ) . '">';
			foreach ( $terms as $t ) {
				if ( $t['by'] === $by ) {
					echo '<option value="' . esc_attr( $by . ':' . $t['id'] ) . '" id="' . esc_attr( $form . '-group-' . $by . '-' . $t['id'] ) . '">' . esc_html( $t['name'] ) . '</option>';
				}
			}
			echo '</optgroup>';
		}
		echo '<optgroup label="' . esc_attr__( 'Tax classes', 'tribino' ) . '" id="' . esc_attr( $form . '-group-tax-class' ) . '">';
		foreach ( Catalog::taxClasses() as $slug => $name ) {
			echo '<option value="' . esc_attr( 'tax_class:' . $slug ) . '" id="' . esc_attr( $form . '-group-tax-class-' . sanitize_html_class( $slug ) ) . '">' . esc_html( $name ) . '</option>';
		}
		echo '</optgroup></select></p>';
		echo '<p id="' . esc_attr( $form . '-target-row' ) . '"><label id="' . esc_attr( $form . '-target-label' ) . '" style="display:block;margin-bottom:4px" for="' . esc_attr( $form . '-target' ) . '">' . esc_html__( 'What applies to them', 'tribino' ) . '</label>';
		echo '<select name="target" required id="' . esc_attr( $form . '-target' ) . '"><option value="" id="' . esc_attr( $form . '-target-none' ) . '">' . esc_html__( 'Choose', 'tribino' ) . '</option>';
		foreach ( $fields as $state => $f ) {
			$values = 'boolean' === $f['type'] ? array( true ) : array_merge( $f['excluded'], $f['counted'] );
			foreach ( $values as $v ) {
				$key = $state . ':' . ( true === $v ? 'exempt' : $v );
				echo '<option value="' . esc_attr( $key ) . '" id="' . esc_attr( $form . '-target-' . sanitize_html_class( strtolower( str_replace( ':', '-', $key ) ) ) ) . '">' . esc_html( Labels::effect( $state, $f, $v ) ) . '</option>';
			}
		}
		echo '</select></p>';
		echo '<p id="' . esc_attr( $form . '-submit-row' ) . '"><button type="submit" class="button" id="' . esc_attr( $form . '-submit' ) . '">' . esc_html__( 'Count the products', 'tribino' ) . '</button> <span class="description" id="' . esc_attr( $form . '-hint' ) . '">' . esc_html__( 'Nothing is saved before you confirm.', 'tribino' ) . '</span></p>';
		echo '</form>';
		echo '<p class="description" id="' . esc_attr( $id . '-one' ) . '">' . esc_html__( 'One product at a time: the "Retail delivery fee" fields of the General tab of the product.', 'tribino' ) . '</p>';
	}

	/**
	 * CSV import and the result of the last one.
	 *
	 * @param string $id     Id prefix.
	 * @param array  $fields State => field.
	 * @param bool   $result Whether to show the last result.
	 */
	private function renderCsv( string $id, array $fields, bool $result ): void {
		echo '<h2 id="' . esc_attr( $id . '-title' ) . '">' . esc_html__( 'Import a CSV file', 'tribino' ) . '</h2>';
		$values = array();
		foreach ( $fields as $state => $f ) {
			$values[] = $state . ': ' . ( 'boolean' === $f['type'] ? 'exempt' : implode( ', ', array_merge( $f['excluded'], $f['counted'] ) ) );
		}
		echo '<p id="' . esc_attr( $id . '-format' ) . '" style="max-width:720px">' . esc_html__( 'One line per product: sku,state,category. Write "none" as the category to remove an exemption. Values:', 'tribino' ) . '</p><ul id="' . esc_attr( $id . '-values' ) . '">';
		foreach ( $values as $i => $v ) {
			echo '<li id="' . esc_attr( $id . '-value-' . $i ) . '"><code id="' . esc_attr( $id . '-value-' . $i . '-code' ) . '">' . esc_html( $v ) . '</code></li>';
		}
		echo '</ul><pre id="' . esc_attr( $id . '-example' ) . '" style="background:#fff;padding:8px;max-width:420px">sku,state,category' . "\n" . 'BREAD-01,MN,food' . "\n" . 'GIFT-CARD,CO,exempt</pre>';
		$prefix = $this->module->prefix();
		echo '<form method="post" enctype="multipart/form-data" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" id="' . esc_attr( $id . '-form' ) . '">';
		echo '<input type="hidden" name="action" id="' . esc_attr( $id . '-form-action' ) . '" value="' . esc_attr( $prefix . '_exemptions' ) . '">';
		echo '<input type="hidden" name="do" id="' . esc_attr( $id . '-form-do' ) . '" value="csv">';
		echo Module::nonceInput( $id . '-form-nonce', $prefix . '_exemptions', $prefix . '_nonce' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- nonceInput() escapes.
		echo '<p id="' . esc_attr( $id . '-file-row' ) . '"><label id="' . esc_attr( $id . '-file-label' ) . '" style="display:block;margin-bottom:4px" for="' . esc_attr( $id . '-file' ) . '">' . esc_html__( 'CSV file (1 MB at most)', 'tribino' ) . '</label><input type="file" name="csv" accept=".csv,text/csv" required id="' . esc_attr( $id . '-file' ) . '"></p>';
		echo '<p id="' . esc_attr( $id . '-submit-row' ) . '"><button type="submit" class="button" id="' . esc_attr( $id . '-submit' ) . '">' . esc_html__( 'Import', 'tribino' ) . '</button></p></form>';
		if ( $result ) {
			$this->renderCsvResult( $id . '-result', $fields );
		}
	}

	/**
	 * Result of the last import: products written, refused lines with their reason.
	 *
	 * @param string $id     Id prefix.
	 * @param array  $fields State => field.
	 */
	private function renderCsvResult( string $id, array $fields ): void {
		$r = get_transient( $this->module->prefix() . '_csv_' . get_current_user_id() );
		if ( ! is_array( $r ) ) {
			return;
		}
		$n = (int) $r['updated'];
		/* translators: %d: number of products. */
		$text = sprintf( _n( '%d product updated.', '%d products updated.', $n, 'tribino' ), $n );
		$type = (int) $r['refused'] > 0 ? 'warning' : 'success';
		echo '<div class="notice notice-' . esc_attr( $type ) . ' inline" id="' . esc_attr( $id ) . '" role="status"><p id="' . esc_attr( $id . '-text' ) . '">' . esc_html( $text );
		if ( (int) $r['refused'] > 0 ) {
			$k = (int) $r['refused'];
			/* translators: %d: number of lines. */
			echo ' ' . esc_html( sprintf( _n( '%d line refused, nothing written for it:', '%d lines refused, nothing written for them:', $k, 'tribino' ), $k ) );
		}
		echo '</p></div>';
		if ( array() === (array) $r['errors'] ) {
			return;
		}
		echo '<table class="widefat striped" id="' . esc_attr( $id . '-table' ) . '" style="max-width:900px"><thead id="' . esc_attr( $id . '-head' ) . '"><tr id="' . esc_attr( $id . '-head-row' ) . '"><th scope="col" id="' . esc_attr( $id . '-col-line' ) . '">' . esc_html__( 'Line', 'tribino' ) . '</th><th scope="col" id="' . esc_attr( $id . '-col-sku' ) . '">' . esc_html__( 'SKU', 'tribino' ) . '</th><th scope="col" id="' . esc_attr( $id . '-col-reason' ) . '">' . esc_html__( 'Reason', 'tribino' ) . '</th></tr></thead><tbody id="' . esc_attr( $id . '-body' ) . '">';
		foreach ( (array) $r['errors'] as $i => $e ) {
			$row = $id . '-row-' . $i;
			echo '<tr id="' . esc_attr( $row ) . '"><td id="' . esc_attr( $row . '-line' ) . '">' . esc_html( (string) $e['line'] ) . '</td><td id="' . esc_attr( $row . '-sku' ) . '">' . esc_html( (string) $e['sku'] ) . '</td><td id="' . esc_attr( $row . '-reason' ) . '">' . esc_html( self::reason( $e, $fields ) ) . '</td></tr>';
		}
		echo '</tbody></table>';
		if ( (int) $r['refused'] > count( (array) $r['errors'] ) ) {
			/* translators: %d: number of lines shown. */
			echo '<p class="description" id="' . esc_attr( $id . '-more' ) . '">' . esc_html( sprintf( __( 'The first %d refused lines are shown. Fix them and import the file again.', 'tribino' ), count( (array) $r['errors'] ) ) ) . '</p>';
		}
	}

	/**
	 * Reason of a refused CSV line.
	 *
	 * @param array $e      Error (Exemptions::parseCsv()).
	 * @param array $fields State => field.
	 * @return string Text.
	 */
	public static function reason( array $e, array $fields ): string {
		switch ( $e['code'] ) {
			case 'sku_missing':
				return __( 'No SKU on this line.', 'tribino' );
			case 'sku_unknown':
				return __( 'No product has this SKU.', 'tribino' );
			case 'state_unknown':
				/* translators: 1: value read, 2: allowed states, such as CO, MN. */
				return sprintf( __( 'Unknown state "%1$s": write %2$s.', 'tribino' ), $e['value'], implode( ', ', array_keys( $fields ) ) );
			case 'value_unknown':
				/* translators: %s: value read. */
				return sprintf( __( 'Unknown category "%s" for this state: see the values above.', 'tribino' ), $e['value'] );
			case 'too_many':
				/* translators: %s: number of lines. */
				return sprintf( __( 'Only the first %s lines are read: split the file.', 'tribino' ), $e['value'] );
		}
		return (string) $e['code'];
	}
}
