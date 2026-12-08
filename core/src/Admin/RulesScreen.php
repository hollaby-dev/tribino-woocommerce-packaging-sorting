<?php
/**
 * Screen "Deposit rules and sources" (T323, docs/03-woocommerce.md 3.17).
 *
 * @package Cfb\Emballage
 */

namespace Cfb\Emballage\Admin;

/**
 * WooCommerce > "<name> rules" (`manage_woocommerce`): for each chosen country, the rules in
 * force today (containers and amount, VAT in plain words, legal mention, proof, version, date
 * in force, date checked, replaced version, official source and the other sources), the planned
 * changes, and the rules being prepared (`pending`). Equivalent of the Shopify screen E8
 * (A1-consigne.md 3.13), on the chosen countries only. No amount, rate, date or URL in this
 * code: RulesModel reads them in the sub-bundle.
 *
 * Unhappy paths: no country chosen (link to step 1), rules unreadable (`role="alert"`), a chosen
 * country without a rule in force today, permission refused.
 */
final class RulesScreen {

	/**
	 * Rule bundle, or a function that gives it.
	 *
	 * @var array|callable
	 */
	private $bundle;

	/**
	 * Prefix of ids.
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
	 * Settings of the setup assistant.
	 *
	 * @var array
	 */
	private $settings;

	/**
	 * Constructor.
	 *
	 * @param array|callable $bundle   Rule bundle.
	 * @param string         $prefix   Prefix.
	 * @param string         $name     Plugin name.
	 * @param array          $settings Array( 'countries' => string[], 'activatedAt' => ?string ).
	 */
	public function __construct( $bundle, string $prefix, string $name, array $settings ) {
		$this->bundle   = $bundle;
		$this->prefix   = $prefix;
		$this->name     = $name;
		$this->settings = $settings;
	}

	/**
	 * Hooks the screen.
	 */
	public function register(): void {
		add_action( 'admin_menu', array( $this, 'menu' ), 63 );
	}

	/**
	 * Slug of the screen.
	 *
	 * @param string $prefix Prefix.
	 * @return string Slug.
	 */
	public static function slugOf( string $prefix ): string {
		return str_replace( '_', '-', $prefix ) . '-rules';
	}

	/**
	 * Adds the screen under WooCommerce.
	 */
	public function menu(): void {
		/* translators: %s: plugin name. */
		$menu = sprintf( __( '%s rules', 'tribino' ), $this->name );
		add_submenu_page( 'woocommerce', __( 'Deposit rules and sources', 'tribino' ), $menu, 'manage_woocommerce', self::slugOf( $this->prefix ), array( $this, 'render' ) );
	}

	/**
	 * Day of the rules as the site writes dates, never shifted by the time zone (T351).
	 *
	 * @param string $day YYYY-MM-DD.
	 * @return string Date.
	 */
	private static function day( string $day ): string {
		return \Cfb\Emballage\Clock::formatDay( $day );
	}

	/**
	 * Amount of a rule as the store writes money ("0,25 €").
	 *
	 * @param string $amount   Decimal string.
	 * @param string $currency Currency.
	 * @return string Text.
	 */
	private static function money( string $amount, string $currency ): string {
		$dot      = strpos( $amount, '.' );
		$decimals = false === $dot ? 0 : strlen( $amount ) - $dot - 1;
		return html_entity_decode(
			wp_strip_all_tags(
				wc_price(
					(float) $amount,
					array(
						'currency' => $currency,
						'decimals' => $decimals,
					)
				)
			),
			ENT_QUOTES,
			'UTF-8'
		);
	}

	/**
	 * Rate as the store writes it ("19 %").
	 *
	 * @param string $percent Rate.
	 * @return string Text.
	 */
	private static function rate( string $percent ): string {
		/* translators: %s: tax rate in percent, such as 19 or 5.5. */
		return sprintf( __( '%s%%', 'tribino' ), wc_format_localized_decimal( $percent ) );
	}

	/**
	 * Country name.
	 *
	 * @param string $code Code.
	 * @return string Name.
	 */
	private static function countryName( string $code ): string {
		$all = WC()->countries->get_countries();
		return isset( $all[ $code ] ) ? html_entity_decode( (string) $all[ $code ], ENT_QUOTES, 'UTF-8' ) : $code;
	}

	/**
	 * Link that opens in a new tab, said to screen readers.
	 *
	 * @param string $id   Id.
	 * @param string $url  URL.
	 * @param string $text Text.
	 * @return string HTML.
	 */
	private static function link( string $id, string $url, string $text ): string {
		return '<a id="' . esc_attr( $id ) . '" href="' . esc_url( $url ) . '" target="_blank" rel="noopener noreferrer">' . esc_html( $text ) . '<span class="screen-reader-text" id="' . esc_attr( $id . '-new-tab' ) . '"> ' . esc_html__( '(opens in a new tab)', 'tribino' ) . '</span></a>';
	}

	/**
	 * Screen.
	 */
	public function render(): void {
		$id = self::slugOf( $this->prefix );
		echo '<div class="wrap" id="' . esc_attr( $id ) . '">';
		echo '<h1 id="' . esc_attr( $id . '-title' ) . '">' . esc_html__( 'Deposit rules and sources', 'tribino' ) . '</h1>';
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			echo '<div class="notice notice-error" id="' . esc_attr( $id . '-denied' ) . '"><p id="' . esc_attr( $id . '-denied-text' ) . '">' . esc_html__( 'You are not allowed to see the store settings.', 'tribino' ) . '</p></div></div>';
			return;
		}
		$setup = admin_url( 'admin.php?page=' . str_replace( '_', '-', $this->prefix ) . '&step=countries' );
		if ( ! $this->settings['countries'] ) {
			echo '<div class="notice notice-info inline" id="' . esc_attr( $id . '-no-country' ) . '"><p id="' . esc_attr( $id . '-no-country-text' ) . '">' . esc_html__( 'Choose the countries you sell to first: this screen shows the deposit rules of those countries.', 'tribino' ) . ' <a id="' . esc_attr( $id . '-no-country-link' ) . '" href="' . esc_url( $setup ) . '">' . esc_html__( 'Choose countries', 'tribino' ) . '</a></p></div></div>';
			return;
		}
		try {
			$bundle = is_callable( $this->bundle ) ? (array) call_user_func( $this->bundle ) : $this->bundle;
			$view   = RulesModel::view( (array) ( $bundle['rules'] ?? array() ), (array) ( $bundle['pending'] ?? array() ), $this->settings['countries'], \Cfb\Emballage\Clock::today() );
		} catch ( \Throwable $e ) {
			echo '<div class="notice notice-error inline" id="' . esc_attr( $id . '-error' ) . '" role="alert"><p id="' . esc_attr( $id . '-error-text' ) . '">' . esc_html__( 'The rules of the plugin could not be read. Reinstall the plugin; if it happens again, contact support.', 'tribino' ) . '</p></div></div>';
			return;
		}
		echo '<p id="' . esc_attr( $id . '-intro' ) . '">' . esc_html(
			/* translators: %s: plugin name. */
			sprintf( __( 'These are the rules %s applies in your countries, with the official text they come from. When a rule changes, an update of the plugin brings the new one and it applies on the date set by law.', 'tribino' ), $this->name )
		) . '</p>';
		echo '<style id="' . esc_attr( $id . '-style' ) . '">#' . esc_attr( $id ) . ' .cfb-rule{background:#fff;border:1px solid #c3c4c7;padding:12px 16px;margin:0 0 16px;max-width:900px}#' . esc_attr( $id ) . ' .cfb-rule table{max-width:600px;margin:8px 0}#' . esc_attr( $id ) . ' .cfb-rule p{margin:.3em 0}#' . esc_attr( $id ) . ' .cfb-rule td,#' . esc_attr( $id ) . ' .cfb-rule th{overflow-wrap:anywhere}</style>';
		$language = strtolower( substr( determine_locale(), 0, 2 ) );
		$catalog  = (array) ( $bundle['containers'] ?? array() );
		foreach ( $view as $c ) {
			$cid = $id . '-country-' . strtolower( $c['country'] );
			echo '<section id="' . esc_attr( $cid ) . '">';
			echo '<h2 id="' . esc_attr( $cid . '-name' ) . '">' . esc_html( self::countryName( $c['country'] ) ) . '</h2>';
			if ( ! $c['current'] ) {
				echo '<p id="' . esc_attr( $cid . '-none' ) . '">' . esc_html__( 'No deposit rule is in force today in this country: nothing is charged.', 'tribino' ) . '</p>';
			}
			foreach ( $c['current'] as $i => $s ) {
				$this->renderSheet( $cid . '-rule-' . $i, $s, $language, $catalog, $c['country'] );
			}
			$this->renderUpcoming( $cid, $c['upcoming'], $language );
			$this->renderPending( $cid, $c['pending'] );
			echo '</section>';
		}
		echo '<p id="' . esc_attr( $id . '-countries' ) . '"><a id="' . esc_attr( $id . '-countries-link' ) . '" href="' . esc_url( $setup ) . '">' . esc_html__( 'Change your countries', 'tribino' ) . '</a></p>';
		echo '</div>';
	}

	/**
	 * One rule in force.
	 *
	 * @param string $id       Id prefix.
	 * @param array  $s        Sheet of RulesModel::sheet().
	 * @param string $language Two letters.
	 * @param array  $catalog  Containers of the bundle.
	 * @param string $country  Country of the card.
	 */
	private function renderSheet( string $id, array $s, string $language, array $catalog, string $country ): void {
		$proofs = array(
			'P' => __( 'the official legal text', 'tribino' ),
			'O' => __( "the deposit system operator's published information", 'tribino' ),
			'S' => __( 'official practice, not a published tax text', 'tribino' ),
			'R' => __( 'a summary, not yet cross-checked with the legal text', 'tribino' ),
		);
		$taxes  = array(
			'follow_product' => __( 'same rate as the drink (the deposit is part of the price)', 'tribino' ),
			'taxable'        => __( 'charged at the standard rate', 'tribino' ),
			'exempt'         => __( 'no VAT on the deposit', 'tribino' ),
		);
		echo '<div class="cfb-rule" id="' . esc_attr( $id ) . '" data-rule="' . esc_attr( $s['id'] . '@' . $s['version'] ) . '">';
		echo '<h3 id="' . esc_attr( $id . '-label' ) . '">' . esc_html( RulesModel::label( $s, $language ) ) . '</h3>';
		if ( $s['amounts'] && null !== $s['currency'] ) {
			echo '<table class="widefat striped" id="' . esc_attr( $id . '-amounts' ) . '"><thead id="' . esc_attr( $id . '-amounts-head' ) . '"><tr id="' . esc_attr( $id . '-amounts-head-row' ) . '"><th scope="col" id="' . esc_attr( $id . '-col-container' ) . '">' . esc_html__( 'Container', 'tribino' ) . '</th><th scope="col" id="' . esc_attr( $id . '-col-amount' ) . '">' . esc_html__( 'Deposit per container', 'tribino' ) . '</th></tr></thead><tbody id="' . esc_attr( $id . '-amounts-body' ) . '">';
			foreach ( $s['amounts'] as $j => $a ) {
				$code  = $a['container'];
				$label = isset( $catalog[ $code ] ) ? SetupScreen::containerLabel( $code, (array) $catalog[ $code ] ) : $code;
				$money = self::money( $a['amount'], $s['currency'] );
				if ( 'merchant' === $s['amountSource'] ) {
					/* translators: %s: amount. */
					$money = sprintf( __( '%s (usual amount, not set by law)', 'tribino' ), $money );
				}
				$row = $id . '-row-' . $j;
				echo '<tr id="' . esc_attr( $row ) . '"><td id="' . esc_attr( $row . '-container' ) . '">' . esc_html( $label ) . '</td><td id="' . esc_attr( $row . '-amount' ) . '" data-amount="' . esc_attr( $a['amount'] ) . '" data-currency="' . esc_attr( $s['currency'] ) . '">' . esc_html( $money ) . '</td></tr>';
			}
			echo '</tbody></table>';
		}
		$tax = $taxes[ (string) $s['taxMode'] ] ?? $taxes['follow_product'];
		/* translators: %s: how VAT applies, such as "no VAT on the deposit". */
		echo '<p id="' . esc_attr( $id . '-vat' ) . '">' . esc_html( sprintf( __( 'VAT: %s', 'tribino' ), $tax ) ) . '</p>';
		if ( 'exempt' !== $s['taxMode'] && is_array( $s['vat'] ) && null !== $s['vat']['standard'] ) {
			$rates = null !== $s['vat']['reduced']
				/* translators: 1: country, 2: standard rate, 3: reduced rate. */
				? sprintf( __( 'Rates in %1$s today: %2$s standard, %3$s reduced.', 'tribino' ), self::countryName( $country ), self::rate( $s['vat']['standard'] ), self::rate( $s['vat']['reduced'] ) )
				/* translators: 1: country, 2: standard rate. */
				: sprintf( __( 'Rate in %1$s today: %2$s.', 'tribino' ), self::countryName( $country ), self::rate( $s['vat']['standard'] ) );
			echo '<p id="' . esc_attr( $id . '-vat-rates' ) . '">' . esc_html( $rates ) . '</p>';
		}
		if ( $s['includesVat'] && 'exempt' !== $s['taxMode'] ) {
			echo '<p id="' . esc_attr( $id . '-vat-included' ) . '">' . esc_html__( 'The legal amount already includes VAT.', 'tribino' ) . '</p>';
		}
		if ( null !== $s['typeMention'] ) {
			/* translators: %s: legal word, such as EINWEG. */
			echo '<p id="' . esc_attr( $id . '-mention' ) . '">' . esc_html( sprintf( __( 'The word %s is shown next to the price, as the law requires.', 'tribino' ), $s['typeMention'] ) ) . '</p>';
		}
		if ( isset( $proofs[ (string) $s['proof'] ] ) ) {
			/* translators: %s: kind of source, such as "the official legal text". */
			echo '<p id="' . esc_attr( $id . '-proof' ) . '">' . esc_html( sprintf( __( 'Checked against: %s', 'tribino' ), $proofs[ $s['proof'] ] ) ) . '</p>';
		}
		echo '<p id="' . esc_attr( $id . '-version' ) . '" class="description">' . esc_html(
			/* translators: 1: version number, 2: date in force, 3: date checked. */
			sprintf( __( 'Version %1$d, in force since %2$s, last checked on %3$s', 'tribino' ), $s['version'], self::day( $s['validFrom'] ), '' !== $s['verifiedOn'] ? self::day( $s['verifiedOn'] ) : '-' )
		);
		if ( null !== $s['replaces'] ) {
			/* translators: %d: version number. */
			echo ' <span id="' . esc_attr( $id . '-replaces' ) . '">' . esc_html( sprintf( __( 'Replaces version %d.', 'tribino' ), $s['replaces'] ) ) . '</span>';
		}
		echo '</p>';
		if ( '' !== $s['source'] ) {
			echo '<p id="' . esc_attr( $id . '-sources' ) . '">' . self::link( $id . '-source', $s['source'], __( 'Official source', 'tribino' ) ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- link() escapes each part.
			foreach ( $s['extraSources'] as $n => $url ) {
				/* translators: %d: number of the source, from 2. */
				echo ' &middot; ' . self::link( $id . '-source-' . ( $n + 2 ), $url, sprintf( __( 'Source %d', 'tribino' ), $n + 2 ) ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- link() escapes each part.
			}
			echo '</p>';
		}
		echo '</div>';
	}

	/**
	 * Planned changes of a country.
	 *
	 * @param string $id       Id prefix.
	 * @param array  $upcoming Upcoming of RulesModel::view().
	 * @param string $language Two letters.
	 */
	private function renderUpcoming( string $id, array $upcoming, string $language ): void {
		if ( ! $upcoming ) {
			return;
		}
		echo '<h3 id="' . esc_attr( $id . '-upcoming-title' ) . '">' . esc_html__( 'Planned changes', 'tribino' ) . '</h3><ul id="' . esc_attr( $id . '-upcoming' ) . '" style="list-style:disc;padding-left:2em">';
		foreach ( $upcoming as $i => $u ) {
			$label = RulesModel::label( $u['sheet'], $language );
			$date  = self::day( $u['date'] );
			if ( 'version' === $u['kind'] ) {
				/* translators: 1: date, 2: version number, 3: name of the deposit. */
				$text = sprintf( __( '%1$s: version %2$d of %3$s applies', 'tribino' ), $date, $u['sheet']['version'], $label );
			} elseif ( 'ends' === $u['kind'] ) {
				/* translators: 1: date, 2: name of the deposit. */
				$text = sprintf( __( '%1$s: %2$s ends', 'tribino' ), $date, $label );
			} else {
				/* translators: 1: date, 2: name of the deposit. */
				$text = sprintf( __( '%1$s: %2$s starts', 'tribino' ), $date, $label );
			}
			$item = $id . '-upcoming-' . $i;
			echo '<li id="' . esc_attr( $item ) . '">' . esc_html( $text );
			if ( 'ends' !== $u['kind'] && '' !== $u['sheet']['source'] ) {
				echo ' (' . self::link( $item . '-source', $u['sheet']['source'], __( 'Official source', 'tribino' ) ) . ')'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- link() escapes each part.
			}
			echo '</li>';
		}
		echo '</ul>';
	}

	/**
	 * Rules being prepared: known, incomplete, never applied.
	 *
	 * @param string $id      Id prefix.
	 * @param array  $pending Pending of RulesModel::view().
	 */
	private function renderPending( string $id, array $pending ): void {
		if ( ! $pending ) {
			return;
		}
		echo '<h3 id="' . esc_attr( $id . '-pending-title' ) . '">' . esc_html__( 'Being prepared', 'tribino' ) . '</h3><ul id="' . esc_attr( $id . '-pending' ) . '" style="list-style:disc;padding-left:2em">';
		foreach ( $pending as $i => $p ) {
			$item = $id . '-pending-' . $i;
			$text = null !== $p['validFrom']
				/* translators: 1: plugin name, 2: date. */
				? sprintf( __( 'A new rule from %2$s is known but not complete yet: %1$s does not apply it until every point is checked against an official source.', 'tribino' ), $this->name, self::day( $p['validFrom'] ) )
				/* translators: %s: plugin name. */
				: sprintf( __( 'A new rule is known but not complete yet: %s does not apply it until every point is checked against an official source.', 'tribino' ), $this->name );
			echo '<li id="' . esc_attr( $item ) . '">' . esc_html( $text );
			if ( '' !== $p['source'] ) {
				echo ' (' . self::link( $item . '-source', $p['source'], __( 'Official source', 'tribino' ) ) . ')'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- link() escapes each part.
			}
			echo '</li>';
		}
		echo '</ul>';
	}
}
