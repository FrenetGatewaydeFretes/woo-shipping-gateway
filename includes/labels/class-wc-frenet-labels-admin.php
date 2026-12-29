<?php
/**
 * Frenet labels admin: menu, screens, AJAX actions, bulk action and order box.
 *
 * @package woo-shipping-gateway
 */

defined( 'ABSPATH' ) || exit;

/**
 * Admin of the Frenet labels: top-level "Frenet" menu (Configuração, Criar envio, Etiquetas, Impressão,
 * Rastreios, Ponto de postagem), AJAX actions, the order list bulk action and the order box.
 * Every action needs manage_woocommerce and a nonce: the settings and deposit forms have their own, the rest share "frenet_labels".
 */
class WC_Frenet_Labels_Admin {

	const CAP   = 'manage_woocommerce';
	const NONCE = 'frenet_labels';
	const SLUG  = 'frenet';
	const PANEL = 'https://painel.frenet.com.br';

	const DEPOSIT_ERROR = 'frenet_labels_deposit_error_';

	const NONCE_SETTINGS = 'frenet_labels_save';
	const NONCE_DEPOSIT  = 'frenet_labels_deposit';
	const NONCE_IMPORT   = 'frenet_labels_import_statuses';

	/**
	 * Hooks.
	 *
	 * @return void
	 */
	public static function init() {
		add_action( 'admin_menu', array( __CLASS__, 'menu' ), 60 );
		add_action( 'admin_enqueue_scripts', array( __CLASS__, 'assets' ) );
		add_action( 'admin_post_frenet_labels_save', array( __CLASS__, 'save_settings' ) );
		add_action( 'admin_post_frenet_labels_print', array( __CLASS__, 'print_pdf' ) );
		add_action( 'admin_post_frenet_labels_deposit', array( __CLASS__, 'deposit' ) );
		add_action( 'admin_post_frenet_labels_import_statuses', array( __CLASS__, 'import_statuses' ) );
		foreach ( array( 'quote', 'create', 'pay', 'cancel', 'nfe', 'recipient', 'tracking', 'wallet', 'branches', 'default_branch', 'dropoff_default' ) as $action ) {
			add_action( 'wp_ajax_frenet_labels_' . $action, array( __CLASS__, 'ajax_' . $action ) );
		}
		foreach ( array( 'edit-shop_order', 'woocommerce_page_wc-orders' ) as $screen ) {
			add_filter( 'bulk_actions-' . $screen, array( __CLASS__, 'bulk_action' ) );
			add_filter( 'handle_bulk_actions-' . $screen, array( __CLASS__, 'handle_bulk' ), 10, 3 );
		}
		add_action( 'add_meta_boxes', array( __CLASS__, 'meta_box' ) );
	}

	/**
	 * Pages of the menu: slug → [menu title, page title, renderer].
	 *
	 * @return array<string, array{0: string, 1: string, 2: string}>
	 */
	public static function pages() {
		return array(
			self::SLUG                   => array( _x( 'Settings', 'Frenet admin menu', 'woo-shipping-gateway' ), __( 'Frenet settings', 'woo-shipping-gateway' ), 'settings' ),
			self::SLUG . '-create'       => array( __( 'Create shipment', 'woo-shipping-gateway' ), __( 'Create shipment', 'woo-shipping-gateway' ), 'create' ),
			self::SLUG . '-labels'       => array( __( 'Labels', 'woo-shipping-gateway' ), __( 'Manage your labels', 'woo-shipping-gateway' ), 'labels' ),
			self::SLUG . '-statement'    => array( __( 'Statement', 'woo-shipping-gateway' ), __( 'Wallet statement', 'woo-shipping-gateway' ), 'statement' ),
			self::SLUG . '-print'        => array( __( 'Printing', 'woo-shipping-gateway' ), __( 'Label printing', 'woo-shipping-gateway' ), 'printing' ),
			self::SLUG . '-tracking'     => array( __( 'Tracking', 'woo-shipping-gateway' ), __( 'Tracking', 'woo-shipping-gateway' ), 'tracking' ),
			self::SLUG . '-dropoff'      => array( __( 'Drop-off point', 'woo-shipping-gateway' ), __( 'Drop-off point', 'woo-shipping-gateway' ), 'dropoff' ),
			self::SLUG . '-products'     => array( __( 'Products', 'woo-shipping-gateway' ), __( 'Products: weight, size and automatic carrier', 'woo-shipping-gateway' ), 'products' ),
			WC_Frenet_Labels_Setup::PAGE => array( __( 'First steps', 'woo-shipping-gateway' ), __( 'First steps', 'woo-shipping-gateway' ), 'setup' ),
		);
	}

	/**
	 * Registers the top-level menu.
	 *
	 * @return void
	 */
	public static function menu() {
		add_menu_page( 'Frenet', 'Frenet', self::CAP, self::SLUG, array( __CLASS__, 'render' ), self::menu_icon(), 56 );
		$left = WC_Frenet_Labels_Setup::remaining();
		foreach ( self::pages() as $slug => $page ) {
			$title  = $page[0];
			$parent = self::SLUG;
			if ( WC_Frenet_Labels_Setup::PAGE === $slug ) {
				// Second in the menu, with the steps left as a badge, until every step is done; then it leaves the menu (the URL keeps working).
				$parent = $left ? self::SLUG : 'options.php';
				$title .= $left ? ' <span class="awaiting-mod">' . (int) $left . '</span>' : '';
			}
			add_submenu_page( $parent, $page[1], $title, self::CAP, $slug, array( __CLASS__, 'render' ), WC_Frenet_Labels_Setup::PAGE === $slug ? 1 : null );
		}
	}

	/**
	 * Frenet hexagon mark as an SVG data URI; WordPress recolours it with the admin colour scheme.
	 *
	 * @return string
	 */
	public static function menu_icon() {
		$svg = '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 20 20"><path fill="black" d="M8.2 3.1 3.4 5.9a1.6 1.6 0 0 0-.8 1.4v5.5c0 .6.3 1.1.8 1.4l4.8 2.7c.5.3 1.1.3 1.6 0l4.8-2.7c.5-.3.8-.8.8-1.4V7.3c0-.6-.3-1.1-.8-1.4L9.8 3.1a1.6 1.6 0 0 0-1.6 0Zm.8 3 3.6 2.1v4.2L9 14.5l-3.6-2.1V8.2Z"/><path fill="black" d="m12.6 1.6 3.8 2.2c.4.2.6.6.6 1.1v4.3l-1.6-.9V5.3L12.2 3.4Z"/></svg>';
		return 'data:image/svg+xml;base64,' . base64_encode( $svg ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- WordPress menu icons need a data URI.
	}

	/**
	 * Current admin page slug ('' outside the Frenet pages).
	 *
	 * @return string
	 */
	public static function current_page() {
		$page = isset( $_GET['page'] ) ? sanitize_key( wp_unslash( $_GET['page'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only routing.
		return isset( self::pages()[ $page ] ) ? $page : '';
	}

	/**
	 * Renders the current page inside the common frame.
	 *
	 * @return void
	 */
	public static function render() {
		if ( ! current_user_can( self::CAP ) ) {
			wp_die( esc_html__( 'You are not allowed to do this.', 'woo-shipping-gateway' ), 403 );
		}
		$slug = self::current_page();
		$page = self::pages()[ $slug ];
		$mark = plugins_url( 'assets/images/frenet-mark.png', WOO_FRENET_PATH . 'woo-shipping-gateway.php' );
		echo '<div class="wrap frenet-labels">';
		echo '<header class="frenet-header">';
		echo '<span class="frenet-brand"><img src="' . esc_url( $mark ) . '" alt="" width="28" height="28"> <span class="frenet-brand__word">frenet</span></span>';
		echo '<h1 class="frenet-title">' . esc_html( $page[1] ) . '</h1>';
		// The balance needs only the store token, so it shows on every screen once a token is there.
		if ( 'none' !== WC_Frenet_Labels_Settings::mode() ) {
			self::view( 'wallet' );
		}
		echo '</header>';
		echo '<hr class="wp-header-end">';
		// Tracking and the statement only need the store token; the label screens need the partner token too.
		$no_account = 'statement' === $page[2] && 'none' === WC_Frenet_Labels_Settings::mode();
		if ( $no_account || ( ! in_array( $page[2], array( 'settings', 'tracking', 'statement', 'setup' ), true ) && ! WC_Frenet_Labels_Settings::ready() ) ) {
			self::view( 'not-ready' );
			echo '</div>';
			return;
		}
		self::view( $page[2], array( 'page' => $page ) );
		echo '</div>';
	}

	/**
	 * Includes a view from views/.
	 *
	 * @param string               $name View name.
	 * @param array<string, mixed> $vars Variables.
	 * @return void
	 */
	public static function view( $name, array $vars = array() ) {
		$order = $vars['order'] ?? null;
		$issue = $vars['issue'] ?? null;
		$to    = $vars['to'] ?? null;
		include __DIR__ . '/views/' . $name . '.php';
	}

	/**
	 * Recipient fields as the shipment screen shows them: what goes on the label, what is missing and a one-line summary.
	 *
	 * @param array<string, string> $to Recipient from WC_Frenet_Labels_Payload::recipient().
	 * @return array{document: string, number: string, neighborhood: string, complement: string, problem: string, summary: string}
	 */
	public static function recipient_fields( array $to ) {
		list( , $number, $neighborhood, $more ) = WC_Frenet_Labels_Payload::street_parts( $to['address_1'], $to['number'], $to['neighborhood'] );
		$document                               = WC_Frenet_Labels_Payload::document( $to['document'] );
		$parts                                  = array(
			WC_Frenet_Labels_Payload::valid_document( $document ) ? 'CPF/CNPJ ' . WC_Frenet_Field_Map::mask( $document ) : __( 'no CPF/CNPJ', 'woo-shipping-gateway' ),
			/* translators: %s: house number */
			'' !== $number ? sprintf( __( 'no. %s', 'woo-shipping-gateway' ), $number ) : __( 'no number', 'woo-shipping-gateway' ),
		);
		if ( '' !== $neighborhood ) {
			$parts[] = $neighborhood;
		}
		return array(
			'document'     => $document,
			'number'       => $number,
			'neighborhood' => $neighborhood,
			'complement'   => implode( ', ', array_filter( array( trim( $to['address_2'] ), $more ), 'strlen' ) ),
			'problem'      => WC_Frenet_Labels_Service::recipient_problem( $to ),
			'summary'      => implode( ' · ', $parts ),
		);
	}

	/**
	 * Admin URL of a Frenet page.
	 *
	 * @param string               $slug Page slug.
	 * @param array<string, mixed> $args Query args.
	 * @return string
	 */
	public static function url( $slug, array $args = array() ) {
		return add_query_arg( array_merge( array( 'page' => $slug ), $args ), admin_url( 'admin.php' ) );
	}

	/**
	 * CSS and JS on the Frenet pages and order screens.
	 *
	 * @param string $hook Admin hook suffix.
	 * @return void
	 */
	public static function assets( $hook ) { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.Found -- WordPress passes the hook suffix.
		$screen   = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
		$orders   = array( 'shop_order', function_exists( 'wc_get_page_screen_id' ) ? wc_get_page_screen_id( 'shop-order' ) : 'woocommerce_page_wc-orders' );
		$is_order = $screen && in_array( $screen->id, $orders, true );
		if ( '' === self::current_page() && ! $is_order ) {
			return;
		}
		$base = plugins_url( '/', WOO_FRENET_PATH . 'woo-shipping-gateway.php' );
		wp_enqueue_style( 'frenet-labels', $base . 'assets/css/admin-labels.css', array(), WC_Frenet_Main::VERSION . '.' . filemtime( WOO_FRENET_PATH . 'assets/css/admin-labels.css' ) );
		wp_enqueue_script( 'frenet-labels', $base . 'assets/js/admin-labels.js', array( 'wp-a11y' ), WC_Frenet_Main::VERSION . '.' . filemtime( WOO_FRENET_PATH . 'assets/js/admin-labels.js' ), true );
		wp_localize_script(
			'frenet-labels',
			'frenetLabels',
			array(
				'ajaxUrl'  => admin_url( 'admin-ajax.php' ),
				'nonce'    => wp_create_nonce( self::NONCE ),
				'wallet'   => WC_Frenet_Labels_Settings::on( 'wallet_payment' ),
				'carriers' => WC_Frenet_Labels_Carriers::js(),
				'i18n'     => self::js_strings(),
			)
		);
	}

	/**
	 * Strings used by admin-labels.js; counted ones as array{one: string, other: string}.
	 *
	 * @return array<string, string|array{one: string, other: string}>
	 */
	private static function js_strings() {
		$plural = static function ( array $noop ) {
			return array(
				'one'   => translate_nooped_plural( $noop, 1, 'woo-shipping-gateway' ),
				'other' => translate_nooped_plural( $noop, 2, 'woo-shipping-gateway' ),
			);
		};
		return array(
			'calculating'   => __( 'Calculating freight…', 'woo-shipping-gateway' ),
			'cepLoading'    => __( 'Looking up the CEP…', 'woo-shipping-gateway' ),
			'cepFilled'     => __( 'Address filled from the CEP. Check it.', 'woo-shipping-gateway' ),
			/* translators: %s: amount, e.g. R$ 50,00 */
			'refillPay'     => __( 'Pay %s at Mercado Pago', 'woo-shipping-gateway' ),
			/* translators: %s: minimum amount, e.g. R$ 5,00 */
			'refillMin'     => __( 'Type at least %s.', 'woo-shipping-gateway' ),
			'refillOpening' => __( 'Opening Mercado Pago…', 'woo-shipping-gateway' ),
			/* translators: %s: maximum amount, e.g. R$ 11.800,00 */
			'refillMax'     => __( 'Your Frenet wallet takes up to %s more right now.', 'woo-shipping-gateway' ),
			'refillAfter'   => __( 'Balance after', 'woo-shipping-gateway' ),
			'selectOrders'  => __( 'Select at least one order.', 'woo-shipping-gateway' ),
			'bestPrice'     => __( 'Best price', 'woo-shipping-gateway' ),
			'bestTime'      => __( 'Fastest', 'woo-shipping-gateway' ),
			'customer'      => __( 'Customer choice', 'woo-shipping-gateway' ),
			// Summary of carriers: one choice for every selected order.
			'select'        => __( 'Select', 'woo-shipping-gateway' ),
			'selected'      => __( 'Selected', 'woo-shipping-gateway' ),
			/* translators: %s: carrier name, "Best price" or "Fastest" */
			'selectFor'     => __( 'Use %s in every selected order', 'woo-shipping-gateway' ),
			'bestPriceAll'  => __( 'Best price (any carrier)', 'woo-shipping-gateway' ),
			'bestTimeAll'   => __( 'Fastest (any carrier)', 'woo-shipping-gateway' ),
			/* translators: 1: carrier name or option, 2: number of orders */
			'applied'       => $plural( _n_noop( '%1$s selected in %2$d order.', '%1$s selected in %2$d orders.', 'woo-shipping-gateway' ) ),
			/* translators: %d: number of orders where the carrier is not available */
			'notAvailable'  => $plural( _n_noop( 'Not available in %d order, which kept its carrier.', 'Not available in %d orders, which kept their carrier.', 'woo-shipping-gateway' ) ),
			/* translators: %d: business days */
			'upToDays'      => $plural( _n_noop( 'up to %d business day', 'up to %d business days', 'woo-shipping-gateway' ) ),
			/* translators: %d: business days */
			'days'          => $plural( _n_noop( '%d business day', '%d business days', 'woo-shipping-gateway' ) ),
			/* translators: 1: number of labels, 2: total amount */
			'buyHere'       => $plural( _n_noop( 'Buy %1$d label · %2$s', 'Buy %1$d labels · %2$s', 'woo-shipping-gateway' ) ),
			/* translators: %d: number of shipments */
			'createOnly'    => $plural( _n_noop( 'Create %d shipment (pay later in Labels)', 'Create %d shipments (pay later in Labels)', 'woo-shipping-gateway' ) ),
			// Review: orders without an NF-e key get a DC-e from Frenet.
			'optional'      => __( 'optional', 'woo-shipping-gateway' ),
			'dceOne'        => __( 'This order has no NF-e key: Frenet will generate a DC-e for it.', 'woo-shipping-gateway' ),
			/* translators: %d: number of orders */
			'dceAll'        => __( 'None of the %d orders has an NF-e key: Frenet will generate a DC-e for each one.', 'woo-shipping-gateway' ),
			/* translators: 1: orders without NF-e key, 2: selected orders */
			'dceSome'       => $plural( _n_noop( '%1$d of the %2$d orders has no NF-e key: Frenet will generate a DC-e for it.', '%1$d of the %2$d orders have no NF-e key: Frenet will generate a DC-e for them.', 'woo-shipping-gateway' ) ),
			// Carriers that require an NF-e key (learned from Frenet's refusals).
			'needsNfe'      => __( 'requires NF-e', 'woo-shipping-gateway' ),
			/* translators: %d: number of orders */
			'nfeMissing'    => $plural( _n_noop( '%d order has no NF-e key and this carrier requires one: add the key or choose another carrier.', '%d orders have no NF-e key and this carrier requires one: add the keys or choose another carrier.', 'woo-shipping-gateway' ) ),
			/* translators: 1: number of orders, 2: carrier names */
			'refused'       => $plural( _n_noop( '%1$d order has no NF-e key and goes with %2$s, which requires one: Frenet will refuse it. Go back, add the key or choose another carrier.', '%1$d orders have no NF-e key and go with %2$s, which requires one: Frenet will refuse them. Go back, add the keys or choose another carrier.', 'woo-shipping-gateway' ) ),
			'working'       => __( 'Working… do not close this page.', 'woo-shipping-gateway' ),
			'done'          => __( 'Done', 'woo-shipping-gateway' ),
			'failed'        => __( 'Not created', 'woo-shipping-gateway' ),
			// Outcome of the run: the Notes column keeps why a label failed.
			/* translators: %d: number of shipments created */
			'doneAll'       => $plural( _n_noop( 'Done: %d shipment created.', 'Done: %d shipments created.', 'woo-shipping-gateway' ) ),
			/* translators: %d: number of orders with an error */
			'doneFailed'    => $plural( _n_noop( '%d order with an error: see the Notes column of the red row.', '%d orders with an error: see the Notes column of the red rows.', 'woo-shipping-gateway' ) ),
			'notEnough'     => __( 'Your balance does not cover this total. Add balance at the top of this screen or select fewer orders.', 'woo-shipping-gateway' ),
			'noBalance'     => __( 'Not enough balance', 'woo-shipping-gateway' ),
			/* translators: %s: amount */
			'missing'       => __( 'Missing %s', 'woo-shipping-gateway' ),
			'confirmCancel' => __( 'Cancel this Frenet label? If it was paid, Frenet returns the amount to the wallet (usually overnight).', 'woo-shipping-gateway' ),
			/* translators: 1: number of labels, 2: total amount */
			'confirmPay'    => $plural( _n_noop( 'Pay %1$d label with the Frenet wallet (%2$s)?', 'Pay %1$d labels with the Frenet wallet (%2$s)?', 'woo-shipping-gateway' ) ),
			/* translators: 1: number of labels, 2: total amount */
			'payButton'     => $plural( _n_noop( 'Pay %1$d label · %2$s', 'Pay %1$d labels · %2$s', 'woo-shipping-gateway' ) ),
			'saved'         => __( 'Saved', 'woo-shipping-gateway' ),
			'complete'      => __( 'Complete', 'woo-shipping-gateway' ),
			'edit'          => __( 'Edit', 'woo-shipping-gateway' ),
			// Ponto de postagem.
			'noDefault'     => __( 'No default point', 'woo-shipping-gateway' ),
			'change'        => __( 'Change', 'woo-shipping-gateway' ),
			'choose'        => __( 'Choose', 'woo-shipping-gateway' ),
			/* translators: %s: carrier name */
			'chooseFor'     => __( 'Drop-off point for %s', 'woo-shipping-gateway' ),
			'currentPoint'  => __( 'Current:', 'woo-shipping-gateway' ),
			'loadingPoints' => __( 'Searching drop-off points…', 'woo-shipping-gateway' ),
			'noPoints'      => __( 'This carrier has no drop-off points to choose near this CEP.', 'woo-shipping-gateway' ),
			/* translators: %d: number of drop-off points */
			'pointsFound'   => $plural( _n_noop( '%d point found.', '%d points found. Type to filter.', 'woo-shipping-gateway' ) ),
			/* translators: 1: points shown, 2: points found */
			'pointsShown'   => $plural( _n_noop( '%1$d of %2$d point', '%1$d of %2$d points', 'woo-shipping-gateway' ) ),
			'openPanel'     => __( 'Open the Frenet panel', 'woo-shipping-gateway' ),
			'updating'      => __( 'Updating…', 'woo-shipping-gateway' ),
			'balanceOk'     => __( 'Balance updated', 'woo-shipping-gateway' ),
			'error'         => __( 'Something went wrong. Reload the page and try again.', 'woo-shipping-gateway' ),
		);
	}

	/* ------------------------------------------------------------------ settings */

	/**
	 * Saves the settings form.
	 *
	 * @return void
	 */
	public static function save_settings() {
		if ( ! current_user_can( self::CAP ) || ! check_admin_referer( self::NONCE_SETTINGS ) ) {
			wp_die( esc_html__( 'You are not allowed to do this.', 'woo-shipping-gateway' ), 403 );
		}
		$input = isset( $_POST['frenet_labels'] ) && is_array( $_POST['frenet_labels'] ) ? wp_unslash( $_POST['frenet_labels'] ) : array(); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- sanitized key by key in save().
		WC_Frenet_Labels_Settings::save( $input );
		WC_Frenet_Labels_Service::forget_wallet();
		$same = isset( $input['flow'] ) && WC_Frenet_Status_Flow::bare( (string) ( $input['flow_entry'] ?? '' ) ) === WC_Frenet_Status_Flow::bare( (string) ( $input['flow_exit'] ?? '' ) );
		$args = array( 'saved' => 1 );
		if ( $same ) {
			$args['flow_same'] = 1;
		}
		wp_safe_redirect( self::url( self::SLUG, $args ) . ( $same ? '#frenet-flow-settings' : '' ) );
		exit;
	}

	/**
	 * "Import Frenet statuses": done once, and only while the labels are in use.
	 *
	 * @return void
	 */
	public static function import_statuses() {
		if ( ! current_user_can( self::CAP ) || ! check_admin_referer( self::NONCE_IMPORT, self::NONCE_IMPORT ) ) {
			wp_die( esc_html__( 'You are not allowed to do this.', 'woo-shipping-gateway' ), 403 );
		}
		if ( WC_Frenet_Labels_Settings::ready() ) {
			WC_Frenet_Order_Statuses::import();
		}
		wp_safe_redirect( self::url( self::SLUG, array( 'imported' => WC_Frenet_Order_Statuses::imported() ? 1 : 0 ) ) . '#frenet-flow-settings' );
		exit;
	}

	/**
	 * "Adicionar saldo": opens the Mercado Pago checkout of a Frenet wallet deposit.
	 *
	 * @return void
	 */
	public static function deposit() {
		if ( ! current_user_can( self::CAP ) || ! check_admin_referer( self::NONCE_DEPOSIT ) ) {
			wp_die( esc_html__( 'You are not allowed to do this.', 'woo-shipping-gateway' ), 403 );
		}
		$value = self::amount( sanitize_text_field( wp_unslash( $_POST['value'] ?? '' ) ) );
		$back  = wp_get_referer() ? wp_get_referer() : self::url( self::SLUG );
		$back  = self::absolute( remove_query_arg( array( 'deposit', 'saved' ), $back ) );
		$url   = WC_Frenet_Labels_Service::deposit( $value, $back, rest_url( WC_Frenet_Labels_Service::DEPOSIT_ROUTE ) );
		if ( is_wp_error( $url ) ) {
			// Back to the same screen with the reason: an error page (5xx) is replaced by proxies such as Cloudflare.
			set_transient( self::DEPOSIT_ERROR . get_current_user_id(), $url->get_error_message(), MINUTE_IN_SECONDS );
			wp_safe_redirect( add_query_arg( 'deposit', 'error', $back ) );
			exit;
		}
		self::redirect_away( $url );
	}

	/**
	 * Redirects to an external URL already checked by the service, allowing only its host.
	 *
	 * @param string $url
	 * @return void
	 */
	private static function redirect_away( $url ) {
		$host = (string) wp_parse_url( $url, PHP_URL_HOST );
		add_filter(
			'allowed_redirect_hosts',
			static function ( $hosts ) use ( $host ) {
				$hosts[] = $host;
				return $hosts;
			}
		);
		wp_safe_redirect( $url );
		exit;
	}

	/**
	 * Amount typed in the deposit form, read like the form script reads it: "." groups thousands, "," starts the cents.
	 *
	 * @param string $raw Typed amount, e.g. "1.234,56" or "R$ 50,00".
	 * @return float
	 */
	public static function amount( $raw ) {
		$digits = str_replace( '.', '', (string) preg_replace( '/[^\d,.]/', '', (string) $raw ) );
		return (float) preg_replace( '/,/', '.', $digits, 1 );
	}

	/**
	 * Full URL of an admin address. The referer WordPress gives back is often only the path ("/wp-admin/admin.php?…",
	 * from the nonce field), and Mercado Pago needs a full https address to come back to the screen where the
	 * deposit started; without it, it went to the Frenet panel every time.
	 *
	 * @param string $url Absolute URL or path of this site.
	 * @return string
	 */
	public static function absolute( $url ) {
		$url = (string) $url;
		if ( '' === $url || preg_match( '#^https?://#i', $url ) ) {
			return $url;
		}
		$site = wp_parse_url( admin_url() );
		$host = ( $site['scheme'] ?? 'https' ) . '://' . ( $site['host'] ?? '' ) . ( isset( $site['port'] ) ? ':' . $site['port'] : '' );
		return $host . '/' . ltrim( $url, '/' );
	}

	/* ------------------------------------------------------------------ AJAX */

	/**
	 * Common guard of every AJAX action.
	 *
	 * @param bool $labels Whether the action needs the label screens on (false: the store token is enough).
	 * @return void
	 */
	private static function guard( $labels = true ) {
		if ( ! current_user_can( self::CAP ) || ! check_ajax_referer( self::NONCE, 'nonce', false ) ) {
			wp_send_json_error( array( 'message' => __( 'Your session expired. Reload the page.', 'woo-shipping-gateway' ) ), 403 );
		}
		if ( ! $labels && 'none' !== WC_Frenet_Labels_Settings::mode() ) {
			return;
		}
		if ( ! WC_Frenet_Labels_Settings::ready() ) {
			wp_send_json_error( array( 'message' => __( 'Frenet labels are not configured. Open Frenet > Settings.', 'woo-shipping-gateway' ) ), 400 );
		}
	}

	/**
	 * Order from the request, or a JSON error.
	 *
	 * @return WC_Order
	 */
	private static function request_order() {
		$order = wc_get_order( absint( $_POST['order_id'] ?? 0 ) ); // phpcs:ignore WordPress.Security.NonceVerification.Missing -- checked in guard().
		if ( ! $order instanceof WC_Order ) {
			wp_send_json_error( array( 'message' => __( 'Order not found.', 'woo-shipping-gateway' ) ), 404 );
		}
		return $order;
	}

	/**
	 * Carrier comparison of one order.
	 *
	 * @return void
	 */
	public static function ajax_quote() {
		self::guard();
		$order = self::request_order();
		$cmp   = WC_Frenet_Labels_Service::compare( $order );
		if ( is_wp_error( $cmp ) ) {
			wp_send_json_error( array( 'message' => $cmp->get_error_message() ) );
		}
		wp_send_json_success( $cmp );
	}

	/**
	 * Creates the shipment of one order (the screen calls it once per order, so a failure never stops the rest).
	 *
	 * @return void
	 */
	public static function ajax_create() {
		self::guard();
		$order   = self::request_order();
		$service = sanitize_text_field( wp_unslash( $_POST['service'] ?? '' ) ); // phpcs:ignore WordPress.Security.NonceVerification.Missing -- checked in guard().
		$journey = sanitize_key( wp_unslash( $_POST['journey'] ?? '' ) ); // phpcs:ignore WordPress.Security.NonceVerification.Missing -- checked in guard().
		$res     = WC_Frenet_Labels_Service::create( $order, $service, $journey );
		// "Observações" as the lists show it after a reload: same text and the store's date format.
		$issue = WC_Frenet_Labels_Service::issue( wc_get_order( $order->get_id() ) );
		$note  = $issue ? array(
			'message' => $issue['message'],
			'when'    => WC_Frenet_Labels_Service::issue_when( $issue ),
		) : null;
		if ( is_wp_error( $res ) ) {
			$data = (array) $res->get_error_data();
			wp_send_json_error(
				array(
					'message'     => $res->get_error_message(),
					'issue'       => $note,
					'nfe_carrier' => (string) ( $data['nfe_carrier'] ?? '' ),
				)
			);
		}
		$res['status_label'] = WC_Frenet_Labels_Service::status_label( (int) $res['status'] );
		$res['tone']         = WC_Frenet_Labels_Service::status_tone( (int) $res['status'] );
		$res['issue']        = $note;
		wp_send_json_success( $res );
	}

	/**
	 * Pays the selected shipments (cart).
	 *
	 * @return void
	 */
	public static function ajax_pay() {
		self::guard();
		$ids = array_map( 'strval', array_map( 'absint', (array) ( $_POST['ids'] ?? array() ) ) ); // phpcs:ignore WordPress.Security.NonceVerification.Missing -- checked in guard().
		if ( ! array_filter( $ids ) ) {
			wp_send_json_error( array( 'message' => __( 'Select at least one unpaid label.', 'woo-shipping-gateway' ) ) );
		}
		wp_send_json_success( WC_Frenet_Labels_Service::pay( $ids ) );
	}

	/**
	 * Cancels one shipment.
	 *
	 * @return void
	 */
	public static function ajax_cancel() {
		self::guard();
		$res = WC_Frenet_Labels_Service::cancel( (string) absint( $_POST['id'] ?? 0 ) ); // phpcs:ignore WordPress.Security.NonceVerification.Missing -- checked in guard().
		if ( is_wp_error( $res ) ) {
			wp_send_json_error( array( 'message' => $res->get_error_message() ) );
		}
		$res['status_label'] = WC_Frenet_Labels_Service::status_label( $res['status'] );
		$res['message']      = $res['refunded']
			? __( 'Label cancelled. Frenet returns the amount to the wallet, usually overnight.', 'woo-shipping-gateway' )
			: __( 'Unpaid shipment deleted.', 'woo-shipping-gateway' );
		wp_send_json_success( $res );
	}

	/**
	 * Saves (or removes) the NF-e key of an order.
	 *
	 * @return void
	 */
	public static function ajax_nfe() {
		self::guard();
		$order = self::request_order();
		$raw   = sanitize_text_field( wp_unslash( $_POST['key'] ?? '' ) ); // phpcs:ignore WordPress.Security.NonceVerification.Missing -- checked in guard().
		if ( '' === WC_Frenet_Labels_Nfe::normalize( $raw ) ) {
			$order->delete_meta_data( WC_Frenet_Labels_Nfe::META );
			$order->save();
			wp_send_json_success( array( 'summary' => '' ) );
		}
		$parsed = WC_Frenet_Labels_Nfe::parse( $raw );
		if ( ! $parsed['ok'] ) {
			wp_send_json_error( array( 'message' => WC_Frenet_Labels_Nfe::error_message( $parsed['error'] ) ) );
		}
		$order->update_meta_data( WC_Frenet_Labels_Nfe::META, $parsed['key'] );
		$order->save();
		wp_send_json_success( array( 'summary' => WC_Frenet_Labels_Nfe::summary( $parsed ) ) );
	}

	/**
	 * Recipient fields typed on the shipment screen: only what changed is kept on the order, an emptied field goes
	 * back to the order's own value.
	 *
	 * @return void
	 */
	public static function ajax_recipient() {
		self::guard();
		$order   = self::request_order();
		$current = self::recipient_fields( WC_Frenet_Labels_Payload::recipient( $order ) );
		$changed = false;
		foreach ( array( 'document', 'number', 'neighborhood', 'complement' ) as $role ) {
			$value = sanitize_text_field( wp_unslash( $_POST[ $role ] ?? '' ) ); // phpcs:ignore WordPress.Security.NonceVerification.Missing -- checked in guard().
			if ( 'document' === $role ) {
				$value = WC_Frenet_Labels_Payload::document( $value );
				if ( '' !== $value && ! WC_Frenet_Br_Document::is_valid( $value ) ) {
					wp_send_json_error(
						array(
							'message' => __( 'Enter a valid CPF or CNPJ.', 'woo-shipping-gateway' ),
							'field'   => $role,
						)
					);
				}
			}
			$value = trim( $value );
			if ( 'document' !== $role && '' !== $value && ! WC_Frenet_Field_Map::accepts( $role, $value ) ) {
				$messages = array(
					'number'       => __( 'Enter the house number, or S/N when there is none. A phone or CEP is not a house number.', 'woo-shipping-gateway' ),
					'neighborhood' => __( 'Enter the name of the neighborhood.', 'woo-shipping-gateway' ),
					'complement'   => __( 'The complement cannot hold a phone or a document.', 'woo-shipping-gateway' ),
				);
				wp_send_json_error(
					array(
						'message' => $messages[ $role ],
						'field'   => $role,
					)
				);
			}
			if ( $value === $current[ $role ] ) {
				continue;
			}
			if ( '' === $value ) {
				$order->delete_meta_data( WC_Frenet_Field_Map::OVERRIDE . $role );
			} else {
				$order->update_meta_data( WC_Frenet_Field_Map::OVERRIDE . $role, $value );
			}
			$changed = true;
		}
		if ( $changed ) {
			$order->save();
		}
		wp_send_json_success( self::recipient_fields( WC_Frenet_Labels_Payload::recipient( $order ) ) );
	}

	/**
	 * Last tracking event of a label.
	 *
	 * @return void
	 */
	public static function ajax_tracking() {
		self::guard( false );
		$service = sanitize_text_field( wp_unslash( $_POST['service'] ?? '' ) ); // phpcs:ignore WordPress.Security.NonceVerification.Missing -- checked in guard().
		$number  = sanitize_text_field( wp_unslash( $_POST['number'] ?? '' ) ); // phpcs:ignore WordPress.Security.NonceVerification.Missing -- checked in guard().
		$res     = WC_Frenet_Labels_Api::tracking( $service, $number );
		if ( is_wp_error( $res ) ) {
			wp_send_json_error( array( 'message' => $res->get_error_message() ) );
		}
		$events = (array) ( $res['TrackingEvents'] ?? array() );
		$last   = $events ? (array) end( $events ) : array();
		wp_send_json_success(
			array(
				'description' => (string) ( $last['EventDescription'] ?? __( 'No movement yet. Events appear once the carrier scans the package.', 'woo-shipping-gateway' ) ),
				'date'        => (string) ( $last['EventDateTime'] ?? '' ),
				'location'    => (string) ( $last['EventLocation'] ?? '' ),
			)
		);
	}

	/**
	 * Drop-off points of a carrier near a CEP, with the current default point.
	 *
	 * @return void
	 */
	public static function ajax_branches() {
		self::guard();
		$carrier = sanitize_text_field( wp_unslash( $_POST['carrier'] ?? '' ) ); // phpcs:ignore WordPress.Security.NonceVerification.Missing -- checked in guard().
		$cep     = sanitize_text_field( wp_unslash( $_POST['cep'] ?? '' ) ); // phpcs:ignore WordPress.Security.NonceVerification.Missing -- checked in guard().
		$list    = WC_Frenet_Labels_Dropoff::branches( $carrier, $cep );
		if ( is_wp_error( $list ) ) {
			wp_send_json_error( array( 'message' => $list->get_error_message() ) );
		}
		$default = WC_Frenet_Labels_Dropoff::default_branch( $carrier );
		wp_send_json_success(
			array(
				'branches' => $list,
				'default'  => is_wp_error( $default ) ? null : $default,
			)
		);
	}

	/**
	 * Current default drop-off point of a carrier (the overview table loads one per carrier).
	 *
	 * @return void
	 */
	public static function ajax_dropoff_default() {
		self::guard();
		$carrier = sanitize_text_field( wp_unslash( $_POST['carrier'] ?? '' ) ); // phpcs:ignore WordPress.Security.NonceVerification.Missing -- checked in guard().
		$default = WC_Frenet_Labels_Dropoff::default_branch( $carrier );
		if ( is_wp_error( $default ) ) {
			wp_send_json_error( array( 'message' => $default->get_error_message() ) );
		}
		wp_send_json_success( array( 'default' => $default ) );
	}

	/**
	 * Saves the default drop-off point of a carrier on the Frenet profile.
	 *
	 * @return void
	 */
	public static function ajax_default_branch() {
		self::guard();
		$carrier = sanitize_text_field( wp_unslash( $_POST['carrier'] ?? '' ) ); // phpcs:ignore WordPress.Security.NonceVerification.Missing -- checked in guard().
		$id      = sanitize_text_field( wp_unslash( $_POST['id'] ?? '' ) ); // phpcs:ignore WordPress.Security.NonceVerification.Missing -- checked in guard().
		$res     = WC_Frenet_Labels_Dropoff::set_default( $carrier, $id );
		if ( is_wp_error( $res ) ) {
			wp_send_json_error(
				array(
					'message' => $res->get_error_message(),
					// Frenet refuses the point by API for some carriers: offer the panel page of that carrier.
					'panel'   => 'frenet_labels_branch_refused' === $res->get_error_code() ? self::PANEL . '/Carrier/' . rawurlencode( strtoupper( $carrier ) ) . '/Services' : '',
				)
			);
		}
		// Read it back: the profile is what Frenet uses for the next labels.
		$default = WC_Frenet_Labels_Dropoff::default_branch( $carrier );
		wp_send_json_success(
			array(
				'default' => is_wp_error( $default ) ? null : $default,
				'message' => __( 'Default drop-off point saved. Frenet uses it for the next labels of this carrier.', 'woo-shipping-gateway' ),
			)
		);
	}

	/**
	 * Fresh wallet.
	 *
	 * @return void
	 */
	public static function ajax_wallet() {
		self::guard( false );
		$w = WC_Frenet_Labels_Service::wallet( true );
		if ( is_wp_error( $w ) ) {
			wp_send_json_error( array( 'message' => $w->get_error_message() ) );
		}
		wp_send_json_success( $w );
	}

	/* ------------------------------------------------------------------ printing */

	/**
	 * Streams one PDF with the selected labels; for a single label Frenet cannot batch, opens its own URL.
	 *
	 * @return void
	 */
	public static function print_pdf() {
		if ( ! current_user_can( self::CAP ) || ! check_admin_referer( self::NONCE ) ) {
			wp_die( esc_html__( 'You are not allowed to do this.', 'woo-shipping-gateway' ), 403 );
		}
		$raw = isset( $_REQUEST['ids'] ) ? wp_unslash( $_REQUEST['ids'] ) : array(); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- cast to int below.
		$ids = array_values( array_filter( array_map( 'absint', is_array( $raw ) ? $raw : explode( ',', (string) $raw ) ) ) );
		if ( isset( $_REQUEST['format'] ) ) {
			WC_Frenet_Labels_Api::$format = '10x15' === sanitize_text_field( wp_unslash( $_REQUEST['format'] ) ) ? '10x15' : 'A4';
		}
		if ( ! $ids ) {
			wp_die(
				esc_html__( 'Select at least one paid label to print.', 'woo-shipping-gateway' ),
				esc_html__( 'Label printing', 'woo-shipping-gateway' ),
				array(
					'back_link' => true,
					'response'  => 400,
				)
			);
		}
		$res = WC_Frenet_Labels_Service::batch_pdf( array_map( 'strval', $ids ) );
		if ( is_wp_error( $res ) && 1 === count( $ids ) ) {
			$label = WC_Frenet_Labels_Service::label( (string) $ids[0] );
			if ( ! is_wp_error( $label ) && WC_Frenet_Labels_Service::allowed_label_url( $label['label_url'] ) ) {
				self::redirect_away( $label['label_url'] );
			}
		}
		if ( is_wp_error( $res ) ) {
			wp_die(
				esc_html( $res->get_error_message() ),
				esc_html__( 'Label printing', 'woo-shipping-gateway' ),
				array(
					'back_link' => true,
					'response'  => 502,
				)
			);
		}
		if ( $res['failed'] ) {
			set_transient( WC_Frenet_Labels_Service::PRINT_FAILED . get_current_user_id(), $res['failed'], HOUR_IN_SECONDS );
		}
		while ( ob_get_level() > 0 ) {
			ob_end_clean();
		}
		nocache_headers();
		header( 'Content-Type: application/pdf' );
		header( 'Content-Length: ' . strlen( $res['pdf'] ) );
		header( 'Content-Disposition: inline; filename="frenet-etiquetas-' . gmdate( 'Ymd-His' ) . '.pdf"' );
		echo $res['pdf']; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- binary PDF.
		exit;
	}

	/**
	 * URL that prints the given shipments.
	 *
	 * @param array<int, string> $ids    Shipment ids.
	 * @param string             $format A4 or 10x15 ('' = settings).
	 * @return string
	 */
	public static function print_url( array $ids, $format = '' ) {
		$args = array(
			'action' => 'frenet_labels_print',
			'ids'    => implode( ',', array_map( 'absint', $ids ) ),
		);
		if ( '' !== $format ) {
			$args['format'] = $format;
		}
		return wp_nonce_url( add_query_arg( $args, admin_url( 'admin-post.php' ) ), self::NONCE );
	}

	/* ------------------------------------------------------------------ orders list and order box */

	/**
	 * Bulk action on the orders list.
	 *
	 * @param array<string, string> $actions Actions.
	 * @return array<string, string>
	 */
	public static function bulk_action( $actions ) {
		if ( WC_Frenet_Labels_Settings::ready() ) {
			$actions['frenet_labels_create'] = __( 'Create Frenet shipment', 'woo-shipping-gateway' );
		}
		return $actions;
	}

	/**
	 * Sends the selected orders to "Criar envio".
	 *
	 * @param string          $redirect Redirect URL.
	 * @param string          $action   Action.
	 * @param array<int, int> $ids      Order ids.
	 * @return string
	 */
	public static function handle_bulk( $redirect, $action, $ids ) {
		if ( 'frenet_labels_create' !== $action ) {
			return $redirect;
		}
		return self::url( self::SLUG . '-create', array( 'orders' => implode( ',', array_map( 'absint', (array) $ids ) ) ) );
	}

	/**
	 * Frenet box on the order screen (legacy and HPOS).
	 *
	 * @return void
	 */
	public static function meta_box() {
		// Labels need both tokens; tracking only the store token.
		if ( ! WC_Frenet_Labels_Settings::ready() && '' === WC_Frenet_Labels_Settings::store_token() ) {
			return;
		}
		$screens = array( 'shop_order' );
		if ( function_exists( 'wc_get_page_screen_id' ) ) {
			$screens[] = wc_get_page_screen_id( 'shop-order' );
		}
		foreach ( array_unique( $screens ) as $screen ) {
			add_meta_box( 'frenet-labels', __( 'Frenet shipment', 'woo-shipping-gateway' ), array( __CLASS__, 'render_box' ), $screen, 'side', 'high' );
		}
	}

	/**
	 * Order box.
	 *
	 * @param WP_Post|WC_Order $post_or_order Post (legacy) or order (HPOS).
	 * @return void
	 */
	public static function render_box( $post_or_order ) {
		$order = $post_or_order instanceof WC_Order ? $post_or_order : wc_get_order( $post_or_order->ID );
		if ( ! $order instanceof WC_Order ) {
			return;
		}
		if ( WC_Frenet_Labels_Settings::ready() ) {
			self::view( 'order-box', array( 'order' => $order ) );
			return;
		}
		echo '<div class="frenet-box">';
		self::view( 'order-tracking', array( 'order' => $order ) );
		echo '<p class="frenet-muted frenet-box__basic">' . esc_html__( 'Frenet labels are turned off. Turn them on in Frenet > Settings, or buy the label in the Frenet panel and paste the tracking code above.', 'woo-shipping-gateway' )
			. ' <a href="' . esc_url( self::PANEL ) . '" target="_blank" rel="noopener noreferrer">' . esc_html__( 'Open the Frenet panel', 'woo-shipping-gateway' ) . '</a></p>';
		echo '</div>';
	}
}
