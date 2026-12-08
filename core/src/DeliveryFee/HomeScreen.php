<?php
/**
 * Home screen of the US retail delivery fee plugin: the two starting questions, then state by
 * state (docs/apps/A4-frais-livraison-us.md 3 and 6).
 *
 * @package Cfb\Emballage
 */

namespace Cfb\Emballage\DeliveryFee;

use Cfb\Emballage\Clock;

/**
 * Before the first save: "Not active yet. Answer two questions to start." and the questions,
 * nothing else. After: one card per state with the answer, what customers see, the amount in force
 * today, the threshold, the next change and the number of exempt products (loaded after the
 * page, with placeholders; an error offers to try again). A save that fails keeps the answers in
 * the form ("Settings could not be saved. Nothing was changed.") so the merchant only clicks again.
 * A known tax plugin shows its warning above the questions and asks for a confirmation before a
 * "charge" answer is saved.
 */
final class HomeScreen {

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
	 * Hooks the page, the form and the count.
	 */
	public function register(): void {
		add_action( 'admin_menu', array( $this, 'menu' ), 55 );
		add_action( 'admin_post_' . $this->module->prefix() . '_answers', array( $this, 'save' ) );
		add_action( 'wp_ajax_' . $this->module->prefix() . '_exempt_counts', array( $this, 'ajaxCounts' ) );
	}

	/**
	 * Adds the screen under WooCommerce.
	 */
	public function menu(): void {
		add_submenu_page( 'woocommerce', $this->module->name(), $this->module->name(), 'manage_woocommerce', $this->module->slug(), array( $this, 'render' ) );
	}

	/**
	 * Saves the answers (`admin-post.php`), back to the screen with the result.
	 */
	public function save(): void {
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			wp_die( esc_html__( 'You are not allowed to change these settings.', 'tribino' ), '', array( 'response' => 403 ) );
		}
		$prefix = $this->module->prefix();
		check_admin_referer( $prefix . '_answers', $prefix . '_nonce' );
		$states  = $this->module->states();
		$answers = Answers::sanitize( (array) wp_unslash( $_POST['answers'] ?? array() ), $states ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- kept only when a known mode of a known state.
		$checked = ! empty( $_POST['tax_checked'] );
		$tax     = Module::taxPlugins();
		$issues  = Answers::problems( $answers, $states, $tax['names'], $checked );
		$args    = array(
			'page' => $this->module->slug(),
			'a'    => $answers,
		);
		if ( $issues ) {
			$args['edit'] = '1';
			$args['msg']  = in_array( 'tax_plugin', $issues, true ) ? 'tax_plugin' : 'missing';
		} else {
			$value       = array(
				'answers'          => $answers,
				'taxPluginChecked' => $checked,
				'savedAt'          => gmdate( 'c' ),
			);
			$ok          = update_option( $prefix . '_settings', $value, true ) || Answers::fromOption( get_option( $prefix . '_settings' ), $states ) === Answers::fromOption( $value, $states );
			$args['msg'] = $ok ? 'saved' : 'error';
			if ( ! $ok ) {
				$args['edit'] = '1';
			}
		}
		wp_safe_redirect( add_query_arg( $args, admin_url( 'admin.php' ) ) );
		exit;
	}

	/**
	 * Number of exempt products of each state, as JSON (`wp_ajax_<prefix>_exempt_counts`).
	 */
	public function ajaxCounts(): void {
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			wp_send_json_error( array( 'code' => 'forbidden' ), 403 );
		}
		if ( ! check_ajax_referer( $this->module->prefix() . '_counts', 'nonce', false ) ) {
			wp_send_json_error( array( 'code' => 'expired' ), 403 );
		}
		wp_send_json_success( array( 'counts' => Catalog::counts( Exemptions::fields( $this->module->rules() ), $this->exemptions->groups() ) ) );
	}

	/**
	 * Screen.
	 */
	public function render(): void {
		$id = $this->module->slug() . '-home';
		echo '<div class="wrap" id="' . esc_attr( $id ) . '">';
		echo '<h1 id="' . esc_attr( $id . '-title' ) . '">' . esc_html( $this->module->name() ) . '</h1>';
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			echo '<div class="notice notice-error" id="' . esc_attr( $id . '-denied' ) . '" role="alert"><p id="' . esc_attr( $id . '-denied-text' ) . '">' . esc_html__( 'You are not allowed to change these settings.', 'tribino' ) . '</p></div></div>';
			return;
		}
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- read only: what to show.
		$msg    = isset( $_GET['msg'] ) ? sanitize_key( wp_unslash( $_GET['msg'] ) ) : '';
		$edit   = ! empty( $_GET['edit'] );
		$posted = isset( $_GET['a'] ) && is_array( $_GET['a'] ) ? Answers::sanitize( (array) wp_unslash( $_GET['a'] ), $this->module->states() ) : null; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- kept only when a known mode of a known state.
		// phpcs:enable
		$states   = $this->module->states();
		$settings = $this->module->settings();
		if ( array() === $states ) {
			echo '<div class="notice notice-error inline" id="' . esc_attr( $id . '-error' ) . '" role="alert"><p id="' . esc_attr( $id . '-error-text' ) . '">' . esc_html__( 'The rules of the plugin could not be read. Reinstall the plugin; if it happens again, contact support.', 'tribino' ) . '</p></div></div>';
			return;
		}
		$this->renderMessage( $id, $msg );
		$this->renderCurrency( $id );
		$tax = Module::taxPlugins();
		if ( null === $settings || $edit ) {
			if ( null === $settings ) {
				echo '<p class="cfb-rdf-empty" id="' . esc_attr( $id . '-empty' ) . '" style="font-size:14px">' . esc_html__( 'Not active yet. Answer two questions to start.', 'tribino' ) . '</p>';
			}
			$this->renderQuestions( $id, $states, $posted ?? ( null === $settings ? array() : $settings['answers'] ), $tax, null === $settings ? false : $settings['taxPluginChecked'] );
		} else {
			if ( $tax['names'] ) {
				$this->renderTaxWarning( $id . '-tax', $tax, false, false );
			}
			$this->renderStates( $id, $states, $settings, $tax['added'] );
		}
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
			'saved'      => array( 'success', __( 'Your answers are saved. The fees follow them from now on.', 'tribino' ) ),
			'error'      => array( 'error', __( 'Settings could not be saved. Nothing was changed. Check your answers below and save again.', 'tribino' ) ),
			'missing'    => array( 'error', __( 'Answer both questions: nothing was saved yet.', 'tribino' ) ),
			'tax_plugin' => array( 'error', __( 'Nothing was saved: confirm that your tax plugin does not add the fee, or choose another answer.', 'tribino' ) ),
		);
		if ( ! isset( $texts[ $msg ] ) ) {
			return;
		}
		list( $type, $text ) = $texts[ $msg ];
		echo '<div class="notice notice-' . esc_attr( $type ) . ' inline" id="' . esc_attr( $id . '-message' ) . '" role="' . ( 'error' === $type ? 'alert' : 'status' ) . '"><p id="' . esc_attr( $id . '-message-text' ) . '">' . esc_html( $text ) . '</p></div>';
	}

	/**
	 * Store currency other than the one of the fees: nothing is charged.
	 *
	 * @param string $id Id prefix.
	 */
	private function renderCurrency( string $id ): void {
		$fee   = $this->module->currency();
		$store = function_exists( 'get_woocommerce_currency' ) ? (string) get_woocommerce_currency() : $fee;
		if ( '' === $fee || $fee === $store ) {
			return;
		}
		/* translators: 1: currency of the store, such as EUR, 2: currency of the fees, USD. */
		$text = sprintf( __( 'Your store sells in %1$s. The fees are in %2$s, so no fee is added at checkout.', 'tribino' ), $store, $fee );
		echo '<div class="notice notice-warning inline" id="' . esc_attr( $id . '-currency' ) . '" role="status"><p id="' . esc_attr( $id . '-currency-text' ) . '">' . esc_html( $text ) . '</p></div>';
	}

	/**
	 * Warning of a tax plugin that may already add the fee, with the steps to follow.
	 *
	 * @param string $id      Id prefix.
	 * @param array  $tax     See Module::taxPlugins().
	 * @param bool   $confirm Whether to show the confirmation box.
	 * @param bool   $checked Whether the box is ticked.
	 */
	private function renderTaxWarning( string $id, array $tax, bool $confirm, bool $checked ): void {
		$names = implode( ', ', $tax['names'] );
		echo '<div class="notice notice-warning inline" id="' . esc_attr( $id ) . '" role="status">';
		/* translators: %s: names of tax plugins, such as AvaTax. */
		echo '<p id="' . esc_attr( $id . '-text' ) . '"><strong id="' . esc_attr( $id . '-lead' ) . '">' . esc_html__( 'Your tax plugin may already add this fee.', 'tribino' ) . '</strong> ' . esc_html( sprintf( __( 'Active: %s.', 'tribino' ), $names ) ) . '</p>';
		foreach ( $tax['added'] as $state => $plugin ) {
			/* translators: 1: tax plugin, such as WooCommerce Tax, 2: US state, such as Colorado. */
			$text = sprintf( __( '%1$s adds the %2$s fee on this store, with an amount it sets itself. If you also charge it here, your customers pay it twice.', 'tribino' ), $plugin, Labels::state( $state ) );
			echo '<p id="' . esc_attr( $id . '-added-' . strtolower( $state ) ) . '" style="color:#b32d2e">' . esc_html( $text ) . '</p>';
		}
		echo '<ol id="' . esc_attr( $id . '-steps' ) . '">';
		/* translators: %s: names of tax plugins. */
		echo '<li id="' . esc_attr( $id . '-step-1' ) . '">' . esc_html( sprintf( __( 'Open the settings of %s and look for the retail delivery fee.', 'tribino' ), $names ) ) . '</li>';
		echo '<li id="' . esc_attr( $id . '-step-2' ) . '">' . esc_html__( 'Keep each fee in one plugin only: turn it off there, or answer "No" here.', 'tribino' ) . '</li>';
		echo '</ol>';
		if ( $confirm ) {
			echo '<p id="' . esc_attr( $id . '-confirm' ) . '"><label id="' . esc_attr( $id . '-confirm-label' ) . '" for="' . esc_attr( $id . '-checked' ) . '"><input type="checkbox" name="tax_checked" value="1" id="' . esc_attr( $id . '-checked' ) . '"' . checked( $checked, true, false ) . '> ' . esc_html__( 'I checked: my tax plugin does not add the fees I charge here.', 'tribino' ) . '</label></p>';
		}
		echo '</div>';
	}

	/**
	 * The two questions.
	 *
	 * @param string $id      Id prefix.
	 * @param array  $states  States.
	 * @param array  $answers State => mode to preselect.
	 * @param array  $tax     See Module::taxPlugins().
	 * @param bool   $checked Whether the tax plugin box was ticked.
	 */
	private function renderQuestions( string $id, array $states, array $answers, array $tax, bool $checked ): void {
		$prefix = $this->module->prefix();
		$form   = $id . '-form';
		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" id="' . esc_attr( $form ) . '" style="max-width:720px">';
		echo '<input type="hidden" name="action" id="' . esc_attr( $form . '-action' ) . '" value="' . esc_attr( $prefix . '_answers' ) . '">';
		echo Module::nonceInput( $form . '-nonce', $prefix . '_answers', $prefix . '_nonce' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- nonceInput() escapes.
		if ( $tax['names'] ) {
			$this->renderTaxWarning( $form . '-tax', $tax, true, $checked );
		}
		foreach ( $states as $state ) {
			$q    = $form . '-q-' . strtolower( $state );
			$name = Labels::state( $state );
			echo '<fieldset id="' . esc_attr( $q ) . '" style="margin:20px 0;padding:12px 16px;border:1px solid #c3c4c7;background:#fff">';
			/* translators: %s: US state, such as Colorado. */
			echo '<legend id="' . esc_attr( $q . '-legend' ) . '" style="font-size:14px;font-weight:600;padding:0 4px">' . esc_html( sprintf( __( 'Do you have to collect the %s fee?', 'tribino' ), $name ) ) . '</legend>';
			$help = self::registrationHelp( $state, $name );
			if ( '' !== $help ) {
				echo '<p class="description" id="' . esc_attr( $q . '-help' ) . '">' . esc_html( $help ) . '</p>';
			}
			foreach ( Answers::MODES as $mode ) {
				$r = $q . '-' . $mode;
				echo '<p id="' . esc_attr( $r . '-row' ) . '" style="margin:6px 0"><label id="' . esc_attr( $r . '-label' ) . '" for="' . esc_attr( $r ) . '"><input type="radio" required name="answers[' . esc_attr( $state ) . ']" value="' . esc_attr( $mode ) . '" id="' . esc_attr( $r ) . '"' . checked( $answers[ $state ] ?? '', $mode, false ) . '> ' . esc_html( Labels::mode( $mode ) ) . '</label></p>';
			}
			echo '</fieldset>';
		}
		echo '<p id="' . esc_attr( $form . '-note' ) . '" class="description">' . esc_html__( 'You decide whether you owe the fee; the plugin applies your answers. You can change them at any time.', 'tribino' ) . '</p>';
		echo '<p class="submit" id="' . esc_attr( $form . '-submit-row' ) . '"><button type="submit" class="button button-primary" id="' . esc_attr( $form . '-submit' ) . '" data-busy="' . esc_attr__( 'Saving...', 'tribino' ) . '">' . esc_html__( 'Save answers', 'tribino' ) . '</button></p>';
		echo '</form>';
		echo '<script id="' . esc_attr( $form . '-script' ) . '">(function(f){if(!f)return;f.addEventListener("submit",function(){var b=f.querySelector("button[type=submit]");if(b){b.disabled=true;b.textContent=b.getAttribute("data-busy");}});})(document.getElementById(' . wp_json_encode( $form ) . '));</script>';
	}

	/**
	 * One line of help under a question: the small retailer threshold of the state.
	 *
	 * @param string $state State.
	 * @param string $name  Name of the state.
	 * @return string Text, '' for a state without a known threshold.
	 */
	public static function registrationHelp( string $state, string $name ): string {
		$r = States::REGISTRATION[ $state ] ?? null;
		if ( null === $r ) {
			return '';
		}
		return 'over' === $r['comparison']
			/* translators: 1: amount such as 500,000, 2: US state, such as Colorado. */
			? sprintf( __( 'You owe it if your retail sales in %2$s were over %1$s USD last year.', 'tribino' ), $r['amount'], $name )
			/* translators: 1: amount such as 1,000,000, 2: US state, such as Minnesota. */
			: sprintf( __( 'You owe it if your retail sales in %2$s were %1$s USD or more last year.', 'tribino' ), $r['amount'], $name );
	}

	/**
	 * State by state, after the answers.
	 *
	 * @param string $id       Id prefix.
	 * @param array  $states   States.
	 * @param array  $settings Answers.
	 * @param array  $added    State => tax plugin that adds its fee.
	 */
	private function renderStates( string $id, array $states, array $settings, array $added ): void {
		$rules = States::rulesByState( $this->module->rules() );
		$today = Clock::today();
		$list  = $id . '-states';
		echo '<div id="' . esc_attr( $list ) . '" style="display:flex;flex-wrap:wrap;gap:16px;margin:16px 0" aria-busy="true">';
		foreach ( $states as $state ) {
			$rule = $rules[ $state ];
			$mode = $settings['answers'][ $state ] ?? '';
			$c    = $list . '-' . strtolower( $state );
			$name = Labels::state( $state );
			echo '<section id="' . esc_attr( $c ) . '" style="flex:1 1 300px;max-width:480px;background:#fff;border:1px solid #c3c4c7;padding:12px 16px">';
			echo '<h2 id="' . esc_attr( $c . '-title' ) . '" style="margin-top:4px">' . esc_html( $name ) . '</h2>';
			/* translators: %s: the answer, such as "Yes, I charge it to customers". */
			echo '<p id="' . esc_attr( $c . '-answer' ) . '"><strong id="' . esc_attr( $c . '-answer-lead' ) . '">' . esc_html( sprintf( __( 'Your answer: %s', 'tribino' ), Labels::mode( $mode ) ) ) . '</strong></p>';
			$label = (string) ( $rule['fee']['label']['en'] ?? '' );
			if ( Answers::CHARGE === $mode ) {
				/* translators: 1: legal name of the fee line, such as Retail Delivery Fees, 2: US state. */
				$what = sprintf( __( 'Customers see a line "%1$s" at checkout for deliveries to %2$s.', 'tribino' ), $label, $name );
			} elseif ( Answers::ABSORB === $mode ) {
				$what = __( 'No line at checkout: you pay the fee yourself and still report it.', 'tribino' );
			} else {
				$what = __( 'Nothing is charged.', 'tribino' );
			}
			echo '<p id="' . esc_attr( $c . '-what' ) . '">' . esc_html( $what ) . '</p>';
			if ( isset( $added[ $state ] ) && Answers::CHARGE === $mode ) {
				/* translators: 1: tax plugin, 2: US state. */
				echo '<p id="' . esc_attr( $c . '-double' ) . '" role="alert" style="color:#b32d2e">' . esc_html( sprintf( __( '%1$s adds the %2$s fee too: your customers pay it twice.', 'tribino' ), $added[ $state ], $name ) ) . '</p>';
			}
			$this->renderAmounts( $c, $rule, $today );
			echo '<p id="' . esc_attr( $c . '-exempt' ) . '">' . esc_html__( 'Exempt products:', 'tribino' ) . ' <span id="' . esc_attr( $c . '-count' ) . '" class="cfb-rdf-skeleton" data-state="' . esc_attr( $state ) . '"><span class="screen-reader-text" id="' . esc_attr( $c . '-count-loading' ) . '">' . esc_html__( 'Counting...', 'tribino' ) . '</span></span></p>';
			echo '</section>';
		}
		echo '</div>';
		$this->renderCountsError( $id );
		$edit = add_query_arg(
			array(
				'page' => $this->module->slug(),
				'edit' => '1',
			),
			admin_url( 'admin.php' )
		);
		echo '<p id="' . esc_attr( $id . '-actions' ) . '"><a class="button" id="' . esc_attr( $id . '-edit' ) . '" href="' . esc_url( $edit ) . '">' . esc_html__( 'Change your answers', 'tribino' ) . '</a> <a class="button" id="' . esc_attr( $id . '-exemptions' ) . '" href="' . esc_url( ExemptionsScreen::url( $this->module->slug() ) ) . '">' . esc_html__( 'Exempt products', 'tribino' ) . '</a></p>';
		$this->renderCountsScript( $id, $list );
	}

	/**
	 * Amount in force, threshold and next change of a state.
	 *
	 * @param string $c     Id prefix of the card.
	 * @param array  $rule  Rule of the state.
	 * @param string $today YYYY-MM-DD.
	 */
	private function renderAmounts( string $c, array $rule, string $today ): void {
		$currency = (string) ( $rule['fee']['currency'] ?? '' );
		$now      = States::amountOn( $rule, $today );
		if ( null === $now ) {
			echo '<p id="' . esc_attr( $c . '-amount' ) . '" style="color:#b32d2e">' . esc_html__( 'No amount is published for today, so nothing is charged. The plugin is updated as soon as the state publishes it.', 'tribino' ) . '</p>';
		} else {
			/* translators: %s: amount with its currency, such as 0.31 USD. */
			echo '<p id="' . esc_attr( $c . '-amount' ) . '">' . esc_html( sprintf( __( 'Amount today: %s per order', 'tribino' ), Labels::money( $now['amount'], $currency ) ) ) . '</p>';
		}
		$threshold = States::threshold( $rule );
		if ( null !== $threshold ) {
			$text = $threshold['includeShipping']
				/* translators: %s: amount with its currency, such as 100.00 USD. */
				? sprintf( __( 'Only on orders of %s or more, shipping included, exempt products left out.', 'tribino' ), Labels::money( $threshold['amount'], $currency ) )
				/* translators: %s: amount with its currency, such as 100.00 USD. */
				: sprintf( __( 'Only on orders of %s or more, exempt products left out.', 'tribino' ), Labels::money( $threshold['amount'], $currency ) );
			echo '<p id="' . esc_attr( $c . '-threshold' ) . '">' . esc_html( $text ) . '</p>';
		}
		$next = States::nextChange( $rule, $today );
		if ( null === $next ) {
			$text = __( 'No change planned.', 'tribino' );
		} elseif ( $next['ends'] ) {
			/* translators: %s: date. */
			$text = sprintf( __( 'The fee ends on %s.', 'tribino' ), Labels::day( $next['date'] ) );
		} elseif ( null === $next['amount'] ) {
			/* translators: %s: date, such as July 1, 2027. */
			$text = sprintf( __( 'Next change: %s, amount not published yet.', 'tribino' ), Labels::day( $next['date'] ) );
		} else {
			/* translators: 1: date, 2: amount with its currency. */
			$text = sprintf( __( 'Next change: %1$s, %2$s.', 'tribino' ), Labels::day( $next['date'] ), Labels::money( $next['amount'], $currency ) );
		}
		echo '<p id="' . esc_attr( $c . '-next' ) . '">' . esc_html( $text ) . '</p>';
	}

	/**
	 * Error of the count, hidden until it happens.
	 *
	 * @param string $id Id prefix.
	 */
	private function renderCountsError( string $id ): void {
		echo '<div class="notice notice-error inline" id="' . esc_attr( $id . '-counts-error' ) . '" role="alert" hidden><p id="' . esc_attr( $id . '-counts-error-text' ) . '">' . esc_html__( 'The exempt products could not be counted. Your settings are not affected.', 'tribino' ) . ' <button type="button" class="button-link" id="' . esc_attr( $id . '-counts-retry' ) . '">' . esc_html__( 'Try again', 'tribino' ) . '</button></p></div>';
	}

	/**
	 * Placeholders, then the counts (or the error and its retry).
	 *
	 * @param string $id    Id prefix.
	 * @param string $cards Id of the cards.
	 */
	private function renderCountsScript( string $id, string $cards ): void {
		$config = array(
			'url'    => admin_url( 'admin-ajax.php' ),
			'action' => $this->module->prefix() . '_exempt_counts',
			'nonce'  => wp_create_nonce( $this->module->prefix() . '_counts' ),
			'list'   => $cards,
			'error'  => $id . '-counts-error',
			'retry'  => $id . '-counts-retry',
			/* translators: %d: number of products. */
			'one'    => __( '%d product', 'tribino' ),
			/* translators: %d: number of products. */
			'many'   => __( '%d products', 'tribino' ),
			'none'   => __( 'none yet', 'tribino' ),
		);
		echo '<style id="' . esc_attr( $id . '-style' ) . '">.cfb-rdf-skeleton{display:inline-block;min-width:80px;height:1em;vertical-align:middle;border-radius:3px;background:linear-gradient(90deg,#f0f0f1 25%,#dcdcde 50%,#f0f0f1 75%);background-size:200% 100%;animation:cfb-rdf-pulse 1.2s infinite}@keyframes cfb-rdf-pulse{to{background-position:-200% 0}}@media (prefers-reduced-motion:reduce){.cfb-rdf-skeleton{animation:none}}</style>';
		echo '<script id="' . esc_attr( $id . '-counts-script' ) . '">' . self::countsScript( (string) wp_json_encode( $config ) ) . '</script>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- script with a JSON config.
	}

	/**
	 * Script of the counts.
	 *
	 * @param string $config JSON config.
	 * @return string JavaScript.
	 */
	private static function countsScript( string $config ): string {
		return '(function (c) {
  var list = document.getElementById(c.list), err = document.getElementById(c.error);
  function cells() { return list ? list.querySelectorAll("[data-state]") : []; }
  function load() {
    err.hidden = true;
    list.setAttribute("aria-busy", "true");
    cells().forEach(function (s) { s.className = "cfb-rdf-skeleton"; });
    var body = new FormData();
    body.append("action", c.action);
    body.append("nonce", c.nonce);
    fetch(c.url, { method: "POST", body: body, credentials: "same-origin" })
      .then(function (r) { return r.json(); })
      .then(function (r) {
        if (!r || !r.success) { throw new Error("count"); }
        cells().forEach(function (s) {
          var n = r.data.counts[s.getAttribute("data-state")] || 0;
          s.className = "";
          s.textContent = n === 0 ? c.none : (n === 1 ? c.one : c.many).replace("%d", n);
        });
        list.setAttribute("aria-busy", "false");
      })
      .catch(function () {
        cells().forEach(function (s) { s.className = ""; s.textContent = "-"; });
        list.setAttribute("aria-busy", "false");
        err.hidden = false;
      });
  }
  document.getElementById(c.retry).addEventListener("click", load);
  load();
})(' . $config . ');';
	}
}
