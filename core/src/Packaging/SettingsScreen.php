<?php
/**
 * Tabs "Shipping packaging" and "Rules and export" of the packaging screen (T223).
 *
 * @package Cfb\Emballage
 */

namespace Cfb\Emballage\Packaging;

use Cfb\Emballage\Export\Csv;

/**
 * Shipping packaging: 1 to 3 boxes or bags with their parts (and Info-tri lines), a maximum cart
 * weight in the weight unit of the store (stored in grams) and a default. Rules and export: "Where
 * the rules stand" read from the rule bundle, and the CSV of the components of every product.
 */
final class SettingsScreen {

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
	 * Rule bundle.
	 *
	 * @var array
	 */
	private $bundle;

	/**
	 * Refused shipping form, with its check.
	 *
	 * @var array|null
	 */
	private $refused = null;

	/**
	 * Tabs of a plugin.
	 *
	 * @param string        $prefix Prefix.
	 * @param PackagingData $data   Materials.
	 * @param Store         $store  Storage.
	 * @param array         $bundle Rule bundle.
	 */
	public function __construct( string $prefix, PackagingData $data, Store $store, array $bundle ) {
		$this->prefix = $prefix;
		$this->data   = $data;
		$this->store  = $store;
		$this->bundle = $bundle;
	}

	/**
	 * Hooks (the download of the CSV).
	 */
	public function register(): void {
	}

	/**
	 * Weight unit of the store.
	 *
	 * @return string Unit (`kg`, `g`, `lbs`, `oz`).
	 */
	private static function unit(): string {
		$u = (string) get_option( 'woocommerce_weight_unit', 'kg' );
		return isset( Shipping::UNITS[ $u ] ) ? $u : 'kg';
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
	 * Saves the shipping packaging, or keeps the form with its reasons (nonce checked by the
	 * templates screen).
	 *
	 * @param array $post Request (unslashed).
	 */
	public function saveShipping( array $post ): void {
		$boxes = array();
		foreach ( array_slice( array_values( (array) ( $post['boxes'] ?? array() ) ), 0, Shipping::MAX_BOXES ) as $n => $b ) {
			if ( ! is_array( $b ) ) {
				continue;
			}
			$parts = PartsForm::fromPost( (array) ( $b['parts'] ?? array() ), false, Shipping::MAX_PARTS );
			$name  = PartsForm::text( $b['name'] ?? '', 120 );
			$max   = PartsForm::text( $b['max'] ?? '', 20 );
			if ( '' === $name && '' === $max && array() === $parts ) {
				continue;
			}
			$boxes[] = array(
				'id'    => 'box_' . ( $n + 1 ),
				'name'  => $name,
				'max'   => $max,
				'parts' => $parts,
			);
		}
		$default = sanitize_key( (string) ( $post['default'] ?? '' ) );
		if ( 1 === count( $boxes ) ) {
			$default = $boxes[0]['id'];
		}
		$d     = array(
			'boxes'   => $boxes,
			'default' => $default,
		);
		$check = Shipping::check( $d, self::unit(), $this->data->requested() );
		if ( ! $check['ok'] ) {
			$this->refused = array( 'draft' => $d ) + $check;
			return;
		}
		$config = Shipping::fromDraft( $d, self::unit(), $this->data->requested(), $this->data->materialsVersion() );
		$this->store->saveShipping( $config );
		wp_safe_redirect(
			TemplatesScreen::url(
				$this->prefix,
				array(
					'tab' => 'shipping',
					'msg' => null === $config ? 'shipping_removed' : 'shipping_saved',
				)
			)
		);
		exit;
	}

	/**
	 * Tab "Shipping packaging".
	 *
	 * @param string          $id     Id base.
	 * @param TemplatesScreen $screen Screen (nonce).
	 */
	public function renderShipping( string $id, TemplatesScreen $screen ): void {
		$stored = $this->store->shipping();
		$unit   = self::unit();
		$draft  = null !== $this->refused ? $this->refused['draft'] : Shipping::draftOf( $stored['config'], $unit );
		echo '<h2 id="' . esc_attr( $id . '-title' ) . '">' . esc_html__( 'Shipping packaging', 'tribino' ) . '</h2>';
		echo '<p id="' . esc_attr( $id . '-intro' ) . '">' . esc_html__( 'Up to 3 boxes or bags. Tribino picks the one with the smallest maximum cart weight that fits the cart; heavier carts, and carts without a known weight, get the default one. In France, the cart shows "Votre colis" with the Info-tri lines you copy from the box.', 'tribino' ) . '</p>';
		if ( $stored['unreadable'] ) {
			echo '<div class="notice notice-warning inline" id="' . esc_attr( $id . '-unreadable' ) . '"><p id="' . esc_attr( $id . '-unreadable-text' ) . '"><strong id="' . esc_attr( $id . '-unreadable-title' ) . '">' . esc_html__( 'The saved shipping packaging could not be read', 'tribino' ) . '</strong> ' . esc_html__( 'Describe it again and save: this replaces the unreadable value.', 'tribino' ) . '</p></div>';
		}
		if ( null !== $this->refused ) {
			echo '<p class="cfb-pk-why" id="' . esc_attr( $id . '-why' ) . '">' . esc_html__( 'Not saved. Fix the points below; what you typed is kept.', 'tribino' ) . '</p>';
			TemplatesScreen::issues( $id . '-errors', $this->refused['errors'], 'error' );
		}
		if ( null !== $stored['config'] && null === $this->refused ) {
			$this->steps( $id . '-steps', $stored['config'], $unit );
		} elseif ( null === $stored['config'] && null === $this->refused ) {
			echo '<div class="cfb-pk-box" id="' . esc_attr( $id . '-empty' ) . '"><h3 id="' . esc_attr( $id . '-empty-title' ) . '">' . esc_html__( 'No shipping packaging yet', 'tribino' ) . '</h3><p id="' . esc_attr( $id . '-empty-text' ) . '">' . esc_html__( 'Describe the boxes or bags you ship in below. Tribino picks one by cart weight and tells customers in France how to sort it, for example "Votre colis : Carton" followed by its Info-tri.', 'tribino' ) . '</p></div>';
		}
		echo '<form method="post" class="cfb-pk-form" id="' . esc_attr( $id . '-form' ) . '">' . $screen->nonce() . '<input type="hidden" name="cfb_do" value="shipping" id="' . esc_attr( $id . '-do' ) . '">'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- output of wp_nonce_field().
		$boxes   = array_values( $draft['boxes'] );
		$default = '' !== $draft['default'] ? $draft['default'] : 'box_1';
		/* translators: %s: weight unit of the store. */
		$max_label = sprintf( __( 'Maximum cart weight (%s)', 'tribino' ), $unit );
		for ( $n = 0; $n < Shipping::MAX_BOXES; $n++ ) {
			$b   = $boxes[ $n ] ?? array(
				'id'    => 'box_' . ( $n + 1 ),
				'name'  => '',
				'max'   => '',
				'parts' => array(),
			);
			$bid = $id . '-box-' . $n;
			$fn  = 'boxes[' . $n . ']';
			$val = 'box_' . ( $n + 1 );
			/* translators: %d: number of the shipping packaging. */
			echo '<fieldset class="cfb-pk-box" id="' . esc_attr( $bid ) . '"><legend id="' . esc_attr( $bid . '-legend' ) . '">' . esc_html( sprintf( __( 'Shipping packaging %d', 'tribino' ), $n + 1 ) ) . '</legend>';
			echo '<p class="cfb-pk-field" id="' . esc_attr( $bid . '-name-row' ) . '"><label for="' . esc_attr( $bid . '-name' ) . '" id="' . esc_attr( $bid . '-name-label' ) . '">' . esc_html__( 'Name', 'tribino' ) . '</label><input type="text" maxlength="120" name="' . esc_attr( $fn . '[name]' ) . '" id="' . esc_attr( $bid . '-name' ) . '" value="' . esc_attr( $b['name'] ) . '" placeholder="' . esc_attr__( 'Carton', 'tribino' ) . '"></p>';
			echo '<p class="cfb-pk-field" id="' . esc_attr( $bid . '-max-row' ) . '"><label for="' . esc_attr( $bid . '-max' ) . '" id="' . esc_attr( $bid . '-max-label' ) . '">' . esc_html( $max_label ) . '</label><input type="text" inputmode="decimal" maxlength="20" name="' . esc_attr( $fn . '[max]' ) . '" id="' . esc_attr( $bid . '-max' ) . '" value="' . esc_attr( $b['max'] ) . '" aria-describedby="' . esc_attr( $bid . '-max-help' ) . '"></p>';
			echo '<p class="description" id="' . esc_attr( $bid . '-max-help' ) . '">' . esc_html__( 'Used for carts up to this weight. Optional for the default: leave it empty and it takes every cart above the other limits.', 'tribino' ) . '</p>';
			echo '<p class="cfb-pk-field--check" id="' . esc_attr( $bid . '-default-row' ) . '"><label id="' . esc_attr( $bid . '-default-label' ) . '"><input type="radio" name="default" value="' . esc_attr( $val ) . '" id="' . esc_attr( $bid . '-default' ) . '"' . checked( $default, $val, false ) . '> ' . esc_html__( 'Default shipping packaging', 'tribino' ) . '</label></p>';
			PartsForm::render( $bid . '-parts', $fn . '[parts]', $b['parts'], Shipping::MAX_PARTS, false, $this->data, $this->lang() );
			echo '</fieldset>';
		}
		echo '<p class="description" id="' . esc_attr( $id . '-remove-help' ) . '">' . esc_html__( 'To remove a box or bag, clear its name, weight and parts, then save. Clear all of them to stop showing the parcel line.', 'tribino' ) . '</p>';
		echo '<p class="submit" id="' . esc_attr( $id . '-submit' ) . '"><button type="submit" class="button button-primary" id="' . esc_attr( $id . '-save' ) . '">' . esc_html__( 'Save shipping packaging', 'tribino' ) . '</button></p></form>';
	}

	/**
	 * "How Tribino picks".
	 *
	 * @param string $id     Id base.
	 * @param array  $config Configuration.
	 * @param string $unit   Unit.
	 */
	private function steps( string $id, array $config, string $unit ): void {
		$s = Shipping::steps( $config );
		echo '<div class="cfb-pk-box" id="' . esc_attr( $id ) . '"><h3 id="' . esc_attr( $id . '-title' ) . '">' . esc_html__( 'How Tribino picks', 'tribino' ) . '</h3><ul id="' . esc_attr( $id . '-list' ) . '">';
		foreach ( $s['steps'] as $n => $step ) {
			/* translators: 1: weight, 2: unit, 3: packaging name. */
			echo '<li id="' . esc_attr( $id . '-' . $n ) . '">' . esc_html( sprintf( __( 'Up to %1$s %2$s: %3$s', 'tribino' ), Shipping::weightText( $step['upTo'], $unit ), $unit, $step['box']['name'] ) ) . '</li>';
		}
		if ( null !== $s['fallback'] ) {
			/* translators: %s: packaging name. */
			$text = 1 === count( $config['boxes'] ) ? sprintf( __( 'Every cart: %s', 'tribino' ), $s['fallback']['name'] ) : sprintf( __( 'Heavier, or weight unknown: %s', 'tribino' ), $s['fallback']['name'] );
			echo '<li id="' . esc_attr( $id . '-default' ) . '">' . esc_html( $text ) . '</li>';
		}
		echo '</ul>';
		$without = array();
		foreach ( $config['boxes'] as $b ) {
			if ( array() === Shipping::infoTriLines( $b ) ) {
				$without[] = $b['name'];
			}
		}
		if ( array() !== $without ) {
			/* translators: %s: names of the packagings. */
			echo '<p class="cfb-pk-why" id="' . esc_attr( $id . '-infotri' ) . '">' . esc_html( sprintf( __( 'No Info-tri line for: %s. Customers in France see no parcel line when the cart gets it.', 'tribino' ), implode( ', ', $without ) ) ) . '</p>';
		}
		echo '</div>';
	}

	/**
	 * Tab "Rules and export".
	 *
	 * @param string $id Id base.
	 */
	public function renderRules( string $id ): void {
		$lang  = $this->lang();
		$items = Regulation::items( (array) ( $this->bundle['rules'] ?? array() ), \Cfb\Emballage\Clock::today() );
		echo '<h2 id="' . esc_attr( $id . '-title' ) . '">' . esc_html__( 'Where the rules stand', 'tribino' ) . '</h2>';
		echo '<p id="' . esc_attr( $id . '-intro' ) . '">' . esc_html__( 'Dates come from Tribino\'s rules, checked against the official texts and updated with each plugin version. This is information, not legal advice.', 'tribino' ) . '</p>';
		if ( array() === $items ) {
			echo '<div class="notice notice-error inline" id="' . esc_attr( $id . '-empty' ) . '" role="alert"><p id="' . esc_attr( $id . '-empty-text' ) . '"><strong id="' . esc_attr( $id . '-empty-title' ) . '">' . esc_html__( 'The rules could not be read', 'tribino' ) . '</strong> ' . esc_html__( 'This version of Tribino has no readable rules. Contact support so that we can fix it.', 'tribino' ) . '</p></div>';
		}
		foreach ( $items as $n => $item ) {
			$this->ruleCard( $id . '-rule-' . $n, $item, $lang );
		}
	}

	/**
	 * Card of one rule.
	 *
	 * @param string $id   Id.
	 * @param array  $item Item of Regulation::items().
	 * @param string $lang Language.
	 */
	private function ruleCard( string $id, array $item, string $lang ): void {
		$r     = $item['rule'];
		$title = $this->data->regulation( $lang, 'rule', $r['id'] ) ?? $r['id'];
		$where = $this->data->regulation( $lang, 'where', (string) $r['jurisdiction'] ) ?? (string) $r['jurisdiction'];
		$asks  = $this->data->regulation( $lang, 'asks', $r['id'] ) ?? __( 'See the official text below.', 'tribino' );
		$note  = $this->data->regulation( $lang, 'note', $r['id'] );
		$day   = array( TemplatesScreen::class, 'day' );
		echo '<section class="cfb-pk-box" id="' . esc_attr( $id ) . '" aria-labelledby="' . esc_attr( $id . '-title' ) . '"><h3 id="' . esc_attr( $id . '-title' ) . '">' . esc_html( $title ) . '</h3><p id="' . esc_attr( $id . '-badges' ) . '">';
		if ( 'pending_act' === $item['kind'] ) {
			$status = __( 'Date not yet set by the EU', 'tribino' );
		} elseif ( 'starts' === $item['kind'] ) {
			/* translators: %s: date. */
			$status = sprintf( __( 'Your obligation starts on %s', 'tribino' ), $day( $item['date'] ) );
		} elseif ( 'ended' === $item['kind'] ) {
			/* translators: %s: date. */
			$status = sprintf( __( 'Ended on %s', 'tribino' ), $day( $item['date'] ) );
		} else {
			/* translators: %s: date. */
			$status = sprintf( __( 'Applies since %s', 'tribino' ), $day( $item['date'] ) );
		}
		$tone = 'pending_act' === $item['kind'] ? 'pending' : ( 'since' === $item['kind'] ? 'since' : 'other' );
		echo '<span class="cfb-pk-reg__status cfb-pk-reg__status--' . esc_attr( $tone ) . '" id="' . esc_attr( $id . '-status' ) . '">' . esc_html( $status ) . '</span> <span class="cfb-pk-reg__status" id="' . esc_attr( $id . '-where' ) . '">' . esc_html( $where ) . '</span></p>';
		echo '<p id="' . esc_attr( $id . '-asks' ) . '">' . esc_html( $asks ) . '</p>';
		if ( 'pending_act' === $item['kind'] ) {
			/* translators: %s: date. */
			echo '<p id="' . esc_attr( $id . '-floor' ) . '">' . esc_html( sprintf( __( 'Earliest possible date: %s. This is the legal floor, not the date.', 'tribino' ), $day( $item['floor'] ) ) ) . '</p>';
			if ( null !== $item['months'] && null !== $item['article'] ) {
				/* translators: 1: date, 2: number of months, 3: article. */
				$calc = sprintf( __( 'How the date will be calculated: the later of %1$s and %2$d months after the EU implementing act enters into force (PPWR Article %3$s). Tribino shows the date once the act is published.', 'tribino' ), $day( $item['floor'] ), $item['months'], $item['article'] );
			} else {
				$calc = __( 'The date will be calculated from the entry into force of the EU implementing act. Tribino shows it once the act is published.', 'tribino' );
			}
			echo '<p id="' . esc_attr( $id . '-calc' ) . '">' . esc_html( $calc ) . '</p>';
			if ( null !== $item['url'] ) {
				echo '<p id="' . esc_attr( $id . '-act-row' ) . '"><a id="' . esc_attr( $id . '-act' ) . '" href="' . esc_url( $item['url'] ) . '" target="_blank" rel="noopener">' . esc_html__( 'Follow the EU act\'s progress (European Commission)', 'tribino' ) . '</a></p>';
			}
		}
		if ( 'since' === $item['kind'] && null !== $item['until'] ) {
			/* translators: %s: date. */
			echo '<p id="' . esc_attr( $id . '-until' ) . '">' . esc_html( sprintf( __( 'Until %s', 'tribino' ), $day( $item['until'] ) ) ) . '</p>';
		}
		if ( null !== $note ) {
			echo '<p class="description" id="' . esc_attr( $id . '-note' ) . '">' . esc_html( $note ) . '</p>';
		}
		/* translators: %s: date. */
		echo '<p id="' . esc_attr( $id . '-source' ) . '"><span id="' . esc_attr( $id . '-checked' ) . '">' . esc_html( sprintf( __( 'Checked on %s', 'tribino' ), $day( (string) ( $r['meta']['verifiedOn'] ?? '' ) ) ) ) . '</span> <a id="' . esc_attr( $id . '-text' ) . '" href="' . esc_url( (string) ( $r['meta']['source'] ?? '' ) ) . '" target="_blank" rel="noopener">' . esc_html__( 'Official text', 'tribino' ) . '</a></p></section>';
	}


	/**
	 * Labels of the columns.
	 *
	 * @return array Key => label.
	 */
	private static function labels(): array {
		return array(
			'product'       => __( 'Product', 'tribino' ),
			'variation'     => __( 'Variation', 'tribino' ),
			'sku'           => __( 'SKU', 'tribino' ),
			'template'      => __( 'Template', 'tribino' ),
			'version'       => __( 'Template version', 'tribino' ),
			'since'         => __( 'In use since', 'tribino' ),
			'part'          => __( 'Part', 'tribino' ),
			'level'         => __( 'Packaging level', 'tribino' ),
			'material_code' => __( 'Material code', 'tribino' ),
			'material'      => __( 'Material (English)', 'tribino' ),
			'separable'     => __( 'Separable by hand', 'tribino' ),
			'missing'       => __( 'Requested from manufacturer', 'tribino' ),
			'info_tri'      => __( 'Info-tri line (France)', 'tribino' ),
		);
	}



}
