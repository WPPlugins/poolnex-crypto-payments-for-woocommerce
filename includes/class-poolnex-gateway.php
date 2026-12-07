<?php
/**
 * The WooCommerce payment method.
 *
 * @package Poolnex_Payments
 */

defined( 'ABSPATH' ) || exit;

/**
 * Crypto through Poolnex: the customer pays on Poolnex's page and comes back.
 */
class Poolnex_Gateway extends WC_Payment_Gateway {

	const ID             = 'poolnex';
	const ACCOUNT_OPTION = 'poolnex_payments_account';
	const ACCOUNT_TTL    = DAY_IN_SECONDS;
	const SITE           = 'https://poolnex.com';

	public function __construct() {
		$this->id                 = self::ID;
		$this->has_fields         = false;
		$this->method_title       = __( 'Poolnex crypto payments', 'poolnex-crypto-payments-for-woocommerce' );
		$this->method_description = __( 'Customers pay in crypto on the Poolnex payment page. The order is marked paid once Poolnex confirms it.', 'poolnex-crypto-payments-for-woocommerce' );
		$this->supports           = array( 'products' );

		$this->init_form_fields();
		$this->init_settings();
		$this->title       = $this->get_option( 'title' );
		$this->description = $this->get_option( 'description' );

		add_action( 'woocommerce_update_options_payment_gateways_' . $this->id, array( $this, 'process_admin_options' ) );
		add_action( 'woocommerce_thankyou_' . $this->id, array( $this, 'thankyou' ) );
	}

	public function init_form_fields() {
		$this->form_fields = array(
			'enabled'     => array(
				'title'   => __( 'Enable', 'poolnex-crypto-payments-for-woocommerce' ),
				'type'    => 'checkbox',
				'label'   => __( 'Take crypto payments through Poolnex', 'poolnex-crypto-payments-for-woocommerce' ),
				'default' => 'no',
			),
			'title'       => array(
				'title'   => __( 'Title', 'poolnex-crypto-payments-for-woocommerce' ),
				'type'    => 'text',
				'default' => __( 'Crypto', 'poolnex-crypto-payments-for-woocommerce' ),
			),
			'description' => array(
				'title'       => __( 'Description', 'poolnex-crypto-payments-for-woocommerce' ),
				'type'        => 'textarea',
				'description' => __( 'Shown under the title when the customer picks this payment method.', 'poolnex-crypto-payments-for-woocommerce' ),
				'default'     => __( 'Pay with USDT, USDC, Bitcoin, Ethereum or Litecoin. You choose the coin on the next page and pay from any wallet or exchange.', 'poolnex-crypto-payments-for-woocommerce' ),
			),
			'show_icons'  => array(
				'title'   => __( 'Coin icons', 'poolnex-crypto-payments-for-woocommerce' ),
				'type'    => 'checkbox',
				'label'   => __( 'Show the coin icons next to the title at checkout', 'poolnex-crypto-payments-for-woocommerce' ),
				'default' => 'yes',
			),
			'secret_key'  => array(
				'title'       => __( 'Secret key', 'poolnex-crypto-payments-for-woocommerce' ),
				'type'        => 'password',
				'description' => __( 'From your Poolnex account: Business, Settings, Online shop, Create a key. It starts with sk_live_ and is shown only once.', 'poolnex-crypto-payments-for-woocommerce' ),
				'default'     => '',
			),
			'api_url'     => array(
				'title'       => __( 'API address', 'poolnex-crypto-payments-for-woocommerce' ),
				'type'        => 'text',
				'description' => __( 'Advanced. Leave as it is unless Poolnex tells you otherwise.', 'poolnex-crypto-payments-for-woocommerce' ),
				'default'     => Poolnex_API::DEFAULT_URL,
			),
		);
	}

	public static function settings() {
		$settings = get_option( 'woocommerce_' . self::ID . '_settings', array() );
		return is_array( $settings ) ? $settings : array();
	}

	public static function api() {
		$settings = self::settings();
		return new Poolnex_API( trim( $settings['api_url'] ?? '' ), trim( $settings['secret_key'] ?? '' ) );
	}

	/**
	 * What the key's account says (business, currencies, domains, webhook
	 * secret), as last read. Read again once a day, or when the key changes.
	 */
	public static function account( $refresh = false ) {
		$settings = self::settings();
		$key      = trim( $settings['secret_key'] ?? '' );
		$account  = get_option( self::ACCOUNT_OPTION );
		$for      = hash( 'sha256', $key . '|' . ( $settings['api_url'] ?? '' ) );
		if ( '' === $key ) {
			return null;
		}
		$mine  = is_array( $account ) && ( $account['for'] ?? '' ) === $for;
		$valid = $mine && empty( $account['refused'] );
		if ( ! $refresh && $mine ) {
			$age = time() - (int) ( $account['read_at'] ?? 0 );
			if ( $valid && $age < self::ACCOUNT_TTL ) {
				return $account;
			}
			// A refused key is asked about again after 10 minutes, not on every page.
			if ( ! $valid && $age < 10 * MINUTE_IN_SECONDS ) {
				return null;
			}
		}
		if ( ! $refresh && get_transient( 'poolnex_payments_account_wait' ) ) {
			return $valid ? $account : null;
		}

		$response = self::api()->account();
		if ( ! Poolnex_API::ok( $response ) ) {
			self::log( 'Reading the Poolnex account failed: ' . Poolnex_API::error_code( $response ), 'error' );
			// Unreachable: keep what was read for this key, ask again in a minute.
			if ( 0 === $response['status'] || 429 === $response['status'] || $response['status'] >= 500 ) {
				set_transient( 'poolnex_payments_account_wait', 1, MINUTE_IN_SECONDS );
				return $valid ? $account : null;
			}
			update_option( self::ACCOUNT_OPTION, array( 'for' => $for, 'read_at' => time(), 'refused' => true ), false );
			return null;
		}

		$data    = $response['data'];
		$account = array(
			'for'             => $for,
			'read_at'         => time(),
			'business_name'   => (string) ( $data['business_name'] ?? '' ),
			'fiat_currencies' => array_map( 'strtolower', (array) ( $data['fiat_currencies'] ?? array() ) ),
			'allowed_domains' => array_map( 'strtolower', (array) ( $data['allowed_domains'] ?? array() ) ),
			'webhook_secret'  => (string) ( $data['webhook_secret'] ?? '' ),
		);
		update_option( self::ACCOUNT_OPTION, $account, false );
		return $account;
	}

	public function process_admin_options() {
		$saved = parent::process_admin_options();
		$url   = trim( $this->get_option( 'api_url' ) );
		if ( ! Poolnex_API::url_is_safe( $url ) ) {
			WC_Admin_Settings::add_error( __( 'The API address must start with https://.', 'poolnex-crypto-payments-for-woocommerce' ) );
		} elseif ( '' !== trim( $this->get_option( 'secret_key' ) ) && ! self::account( true ) ) {
			WC_Admin_Settings::add_error( __( 'Poolnex did not accept the secret key. Check it, or make a new one in Business, Settings, Online shop.', 'poolnex-crypto-payments-for-woocommerce' ) );
		}
		return $saved;
	}

	/**
	 * The coins customers can pay with, for the icons: file => name.
	 */
	public static function coins() {
		return array(
			'usdt' => 'USDT',
			'usdc' => 'USDC',
			'btc'  => 'Bitcoin',
			'eth'  => 'Ethereum',
			'ltc'  => 'Litecoin',
		);
	}

	/**
	 * Icon URLs and names, for the classic and the block checkout.
	 */
	public static function coin_icons() {
		$icons = array();
		foreach ( self::coins() as $file => $name ) {
			$icons[] = array(
				'src' => plugins_url( 'assets/coins/' . $file . '.svg', POOLNEX_PAYMENTS_FILE ),
				'alt' => $name,
			);
		}
		return $icons;
	}

	/**
	 * The icons as HTML: one labelled group, so a screen reader says the list once.
	 */
	public static function coins_html() {
		$names = wp_list_pluck( self::coin_icons(), 'alt' );
		$html  = '<span class="poolnex-coins" role="img" aria-label="' . esc_attr( implode( ', ', $names ) ) . '">';
		foreach ( self::coin_icons() as $icon ) {
			$html .= '<img src="' . esc_url( $icon['src'] ) . '" alt="" width="22" height="22" loading="lazy" decoding="async" />';
		}
		return $html . '</span>';
	}

	public static function show_icons() {
		return 'no' !== ( self::settings()['show_icons'] ?? 'yes' );
	}

	public function get_icon() {
		$icon = self::show_icons() ? self::coins_html() : '';
		// WooCommerce's own filter, applied as WC_Payment_Gateway::get_icon() does, so themes can still change it.
		return apply_filters( 'woocommerce_gateway_icon', $icon, $this->id ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound
	}

	/**
	 * Poolnex's site for the links on the settings page: the API address's
	 * own site, so a key for another Poolnex server links to that one.
	 */
	public static function site() {
		$url   = trim( self::settings()['api_url'] ?? '' );
		$parts = $url ? wp_parse_url( $url ) : array();
		if ( empty( $parts['host'] ) || ! Poolnex_API::url_is_safe( $url ) ) {
			return self::SITE;
		}
		return $parts['scheme'] . '://' . $parts['host'] . ( empty( $parts['port'] ) ? '' : ':' . $parts['port'] );
	}

	/**
	 * The settings page: a step-by-step guide until a key works, then what
	 * is ready and what still stands in the way of taking a payment.
	 */
	public function admin_options() {
		$key     = trim( $this->get_option( 'secret_key' ) );
		$account = '' === $key ? null : self::account();
		$site    = self::site();
		$host    = strtolower( (string) wp_parse_url( home_url(), PHP_URL_HOST ) );

		echo '<div class="poolnex-admin">';
		echo '<div class="poolnex-admin__head"><h2>' . esc_html( $this->get_method_title() ) . '</h2>' . self::coins_html() . '</div>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- built from escaped parts.
		echo '<p>' . esc_html__( 'Your customers pick Crypto at checkout, pay on the secure Poolnex payment page and come back to your shop. The order is marked paid once the payment is confirmed, and the money is credited to your Poolnex business account.', 'poolnex-crypto-payments-for-woocommerce' ) . '</p>';

		if ( $account ) {
			$this->status_card( $account );
		} else {
			if ( '' !== $key ) {
				$this->notice( 'error', __( 'Not connected: Poolnex did not accept this secret key. Check that you copied all of it, or create a new one in Business, Settings, Online shop.', 'poolnex-crypto-payments-for-woocommerce' ) );
			}
			$this->setup_card( $site, $host );
		}
		$this->preview_card();
		$this->how_it_works_card( $site );
		echo '</div>';

		echo '<h3>' . esc_html__( 'Settings', 'poolnex-crypto-payments-for-woocommerce' ) . '</h3>';
		echo '<table class="form-table">';
		$this->generate_settings_html();
		echo '</table>';
	}

	/**
	 * For a shop with no working key: from no Poolnex account to a paid order.
	 */
	private function setup_card( $site, $host ) {
		$steps = array(
			array(
				__( 'Open a free Poolnex account', 'poolnex-crypto-payments-for-woocommerce' ),
				__( 'Sign up with your email address and confirm it. Already have an account? Sign in.', 'poolnex-crypto-payments-for-woocommerce' ),
				array(
					array( __( 'Create an account', 'poolnex-crypto-payments-for-woocommerce' ), $site . '/signup', true ),
					array( __( 'Sign in', 'poolnex-crypto-payments-for-woocommerce' ), $site . '/signin', false ),
				),
			),
			array(
				__( 'Turn on business mode', 'poolnex-crypto-payments-for-woocommerce' ),
				__( 'In Poolnex, open Profile, Business mode, Set up, and enter your business name. It is free, and it is the same account: payments are credited to your balance.', 'poolnex-crypto-payments-for-woocommerce' ),
				array( array( __( 'Open Business mode', 'poolnex-crypto-payments-for-woocommerce' ), $site . '/profile#business-account', false ) ),
			),
			array(
				__( 'Create a secret key and add your shop', 'poolnex-crypto-payments-for-woocommerce' ),
				sprintf(
					/* translators: %s: the shop's domain name */
					__( 'Open Business, Settings, Online shop (set a PIN first if asked). Create a key and copy it: it is shown only once. Under Shop domains, add %s.', 'poolnex-crypto-payments-for-woocommerce' ),
					$host
				),
				array( array( __( 'Open Online shop', 'poolnex-crypto-payments-for-woocommerce' ), $site . '/business/developers', false ) ),
			),
			array(
				__( 'Paste the key here', 'poolnex-crypto-payments-for-woocommerce' ),
				__( 'In Settings below: paste it into Secret key, tick Enable and save. This page then shows your business name and anything still to fix.', 'poolnex-crypto-payments-for-woocommerce' ),
				array(),
			),
			array(
				__( 'Place a small test order', 'poolnex-crypto-payments-for-woocommerce' ),
				__( 'Buy something cheap in your own shop and pay it in crypto. There is no test mode, so it is a real payment.', 'poolnex-crypto-payments-for-woocommerce' ),
				array(),
			),
		);

		echo '<div class="poolnex-card"><h3>' . esc_html__( 'Get started', 'poolnex-crypto-payments-for-woocommerce' ) . '</h3>';
		echo '<p class="poolnex-card__lead">' . esc_html__( 'About ten minutes. You need a Poolnex account with business mode, and your shop on https://.', 'poolnex-crypto-payments-for-woocommerce' ) . '</p>';
		echo '<ol class="poolnex-steps">';
		foreach ( $steps as $index => $step ) {
			echo '<li class="' . ( 0 === $index ? 'is-next' : '' ) . '"><strong>' . esc_html( $step[0] ) . '</strong><p>' . esc_html( $step[1] ) . '</p>';
			foreach ( $step[2] as $link ) {
				echo '<a class="button' . ( $link[2] ? ' button-primary' : '' ) . '" href="' . esc_url( $link[1] ) . '" target="_blank" rel="noopener noreferrer">' . esc_html( $link[0] ) . '</a>';
			}
			echo '</li>';
		}
		echo '</ol></div>';
	}

	/**
	 * Each thing checkout needs: [ ok|bad|info, what, what to do ].
	 */
	public static function checks( array $account, $enabled ) {
		$host     = strtolower( (string) wp_parse_url( home_url(), PHP_URL_HOST ) );
		$currency = strtoupper( get_woocommerce_currency() );
		$checks   = array();

		/* translators: %s: the business name on the Poolnex account */
		$checks[] = array( 'ok', sprintf( __( 'Connected to Poolnex as %s', 'poolnex-crypto-payments-for-woocommerce' ), $account['business_name'] ), '' );

		$checks[] = in_array( strtolower( $currency ), $account['fiat_currencies'], true )
			/* translators: %s: the shop's currency code */
			? array( 'ok', sprintf( __( 'Your shop currency, %s, is accepted', 'poolnex-crypto-payments-for-woocommerce' ), $currency ), '' )
			: array(
				'bad',
				/* translators: %s: the shop's currency code */
				sprintf( __( 'Your shop currency, %s, is not accepted', 'poolnex-crypto-payments-for-woocommerce' ), $currency ),
				/* translators: %s: the currency codes Poolnex takes */
				sprintf( __( 'Crypto stays hidden at checkout. Poolnex takes: %s.', 'poolnex-crypto-payments-for-woocommerce' ), strtoupper( implode( ', ', $account['fiat_currencies'] ) ) ),
			);

		$checks[] = self::host_allowed( $host, $account['allowed_domains'] )
			/* translators: %s: the shop's domain name */
			? array( 'ok', sprintf( __( '%s is one of your shop domains', 'poolnex-crypto-payments-for-woocommerce' ), $host ), '' )
			: array(
				'bad',
				/* translators: %s: the shop's domain name */
				sprintf( __( 'Add %s to your shop domains', 'poolnex-crypto-payments-for-woocommerce' ), $host ),
				__( 'In Poolnex: Business, Settings, Online shop, Shop domains. Until then payments are refused.', 'poolnex-crypto-payments-for-woocommerce' ),
			);

		$local    = in_array( $host, array( '127.0.0.1', 'localhost' ), true );
		$checks[] = ( 'https' === wp_parse_url( home_url(), PHP_URL_SCHEME ) || $local )
			? array( 'ok', __( 'Your shop uses https://', 'poolnex-crypto-payments-for-woocommerce' ), '' )
			: array( 'bad', __( 'Your shop does not use https://', 'poolnex-crypto-payments-for-woocommerce' ), __( 'Poolnex refuses return and update addresses without it.', 'poolnex-crypto-payments-for-woocommerce' ) );

		$checks[] = $enabled
			? array( 'ok', __( 'Crypto is on at checkout', 'poolnex-crypto-payments-for-woocommerce' ), '' )
			: array( 'bad', __( 'Crypto is off at checkout', 'poolnex-crypto-payments-for-woocommerce' ), __( 'Tick Enable below and save.', 'poolnex-crypto-payments-for-woocommerce' ) );

		$checks[] = array(
			'info',
			__( 'Payment updates', 'poolnex-crypto-payments-for-woocommerce' ),
			sprintf(
				/* translators: %s: the shop's webhook address */
				__( 'Poolnex tells your shop at %s, and the plugin also checks each waiting order every 5 minutes, so orders update even if your server blocks these calls.', 'poolnex-crypto-payments-for-woocommerce' ),
				Poolnex_Webhook::url()
			),
		);
		return $checks;
	}

	/**
	 * With a working key: each thing checkout needs, done or what to do.
	 */
	private function status_card( array $account ) {
		$checks = self::checks( $account, 'yes' === $this->get_option( 'enabled' ) );
		$ready  = ! in_array( 'bad', wp_list_pluck( $checks, 0 ), true );
		echo '<div class="poolnex-card"><h3>' . esc_html( $ready ? __( 'Ready to take crypto', 'poolnex-crypto-payments-for-woocommerce' ) : __( 'Almost there', 'poolnex-crypto-payments-for-woocommerce' ) ) . '</h3>';
		echo '<p class="poolnex-card__lead">' . esc_html( $ready ? __( 'Place a small real order to see it work end to end: there is no test mode.', 'poolnex-crypto-payments-for-woocommerce' ) : __( 'Fix the points marked in red, then come back to this page.', 'poolnex-crypto-payments-for-woocommerce' ) ) . '</p>';
		echo '<ul class="poolnex-checks">';
		$icons = array( 'ok' => 'yes-alt', 'bad' => 'warning', 'info' => 'info-outline' );
		foreach ( $checks as $check ) {
			echo '<li class="is-' . esc_attr( $check[0] ) . '"><span class="dashicons dashicons-' . esc_attr( $icons[ $check[0] ] ) . '" aria-hidden="true"></span><span>' . esc_html( $check[1] );
			if ( '' !== $check[2] ) {
				echo '<small>' . esc_html( $check[2] ) . '</small>';
			}
			echo '</span></li>';
		}
		echo '</ul></div>';
	}

	/**
	 * Pictures of a real payment: what the customer sees, and the order after.
	 */
	private function preview_card() {
		$pictures = array(
			array( 'checkout', __( 'Your checkout', 'poolnex-crypto-payments-for-woocommerce' ), __( 'Crypto sits next to your other payment methods, with the coins it takes.', 'poolnex-crypto-payments-for-woocommerce' ) ),
			array( 'payment', __( 'The payment page', 'poolnex-crypto-payments-for-woocommerce' ), __( 'Your customer picks a coin and pays the amount shown, by QR code or address.', 'poolnex-crypto-payments-for-woocommerce' ) ),
			array( 'order', __( 'Your order', 'poolnex-crypto-payments-for-woocommerce' ), __( 'Marked paid by itself once the payment confirms, with a note of what arrived.', 'poolnex-crypto-payments-for-woocommerce' ) ),
		);
		echo '<div class="poolnex-card"><h3>' . esc_html__( 'What you and your customers get', 'poolnex-crypto-payments-for-woocommerce' ) . '</h3>';
		echo '<p class="poolnex-card__lead">' . esc_html__( 'From a real payment. Select a picture to see it full size.', 'poolnex-crypto-payments-for-woocommerce' ) . '</p>';
		echo '<div class="poolnex-preview">';
		foreach ( $pictures as $picture ) {
			$src = plugins_url( 'assets/preview/' . $picture[0] . '.webp', POOLNEX_PAYMENTS_FILE );
			echo '<figure><a href="' . esc_url( $src ) . '" target="_blank" rel="noopener noreferrer"><img src="' . esc_url( $src ) . '" alt="' . esc_attr( $picture[1] ) . '" loading="lazy" decoding="async" /></a>';
			echo '<figcaption><strong>' . esc_html( $picture[1] ) . '</strong>' . esc_html( $picture[2] ) . '</figcaption></figure>';
		}
		echo '</div></div>';
	}

	/**
	 * What happens to an order, and where the money goes.
	 */
	private function how_it_works_card( $site ) {
		$points = array(
			array( __( 'At checkout', 'poolnex-crypto-payments-for-woocommerce' ), __( 'The customer picks Crypto and is sent to the Poolnex payment page. Prices stay in your shop currency; the coin amount is fixed for a few minutes while they pay.', 'poolnex-crypto-payments-for-woocommerce' ) ),
			array( __( 'Your orders', 'poolnex-crypto-payments-for-woocommerce' ), __( 'Paid orders move to Processing by themselves. A part payment, or one still being checked, puts the order On hold with a note. Unpaid ones are cancelled.', 'poolnex-crypto-payments-for-woocommerce' ) ),
			array( __( 'Your money', 'poolnex-crypto-payments-for-woocommerce' ), __( 'Credited to your Poolnex business account. Keep it in crypto, turn on auto-convert to receive one currency, or withdraw to your bank.', 'poolnex-crypto-payments-for-woocommerce' ) ),
			array( __( 'Refunds', 'poolnex-crypto-payments-for-woocommerce' ), __( 'Made by hand from your Poolnex account. The WooCommerce refund button does not send money back.', 'poolnex-crypto-payments-for-woocommerce' ) ),
		);
		echo '<div class="poolnex-card"><h3>' . esc_html__( 'How it works', 'poolnex-crypto-payments-for-woocommerce' ) . '</h3>';
		echo '<p class="poolnex-card__lead">';
		printf(
			/* translators: %s: link to Poolnex's merchant payments page */
			esc_html__( 'More on %s.', 'poolnex-crypto-payments-for-woocommerce' ),
			'<a href="' . esc_url( $site . '/services/merchant-payments' ) . '" target="_blank" rel="noopener noreferrer">' . esc_html__( 'Poolnex merchant payments', 'poolnex-crypto-payments-for-woocommerce' ) . '</a>'
		);
		echo '</p><div class="poolnex-grid">';
		foreach ( $points as $point ) {
			echo '<div><h4>' . esc_html( $point[0] ) . '</h4><p>' . esc_html( $point[1] ) . '</p></div>';
		}
		echo '</div></div>';
	}

	/**
	 * Why checkout would refuse this shop, in words for its owner (the
	 * status card's red points, without the Enable box).
	 */
	public static function problems( array $account ) {
		$problems = array();
		foreach ( self::checks( $account, true ) as $check ) {
			if ( 'bad' === $check[0] ) {
				$problems[] = $check[1] . '. ' . $check[2];
			}
		}
		return $problems;
	}

	private static function host_allowed( $host, array $domains ) {
		foreach ( $domains as $domain ) {
			if ( $host === $domain || substr( $host, -strlen( '.' . $domain ) ) === '.' . $domain ) {
				return true;
			}
		}
		return false;
	}

	private function notice( $type, $text ) {
		echo '<div class="inline notice notice-' . esc_attr( $type ) . '"><p>' . esc_html( $text ) . '</p></div>';
	}

	/**
	 * Shown only with a key that works and a currency Poolnex prices.
	 */
	public function is_available() {
		if ( ! parent::is_available() ) {
			return false;
		}
		$account = self::account();
		return $account && in_array( strtolower( get_woocommerce_currency() ), $account['fiat_currencies'], true );
	}

	public function process_payment( $order_id ) {
		$order = wc_get_order( $order_id );
		if ( ! $order ) {
			return array( 'result' => 'failure' );
		}
		try {
			return array(
				'result'   => 'success',
				'redirect' => Poolnex_Orders::start_payment( $order, self::api() ),
			);
		} catch ( Poolnex_Customer_Error $e ) {
			wc_add_notice( $e->getMessage(), 'error' );
			return array( 'result' => 'failure' );
		}
	}

	/**
	 * Back from the payment page: ask the API (never the address bar) and
	 * say where the order stands.
	 */
	public function thankyou( $order_id ) {
		$order = wc_get_order( $order_id );
		if ( ! $order ) {
			return;
		}
		if ( $order->has_status( array( 'pending', 'on-hold' ) ) ) {
			Poolnex_Orders::sync( $order, self::api() );
			$order = wc_get_order( $order_id );
		}
		if ( $order->has_status( 'pending' ) ) {
			echo '<p>' . esc_html__( 'We are waiting for your crypto payment to be confirmed. You will get an email once the order is paid; there is no need to pay again.', 'poolnex-crypto-payments-for-woocommerce' ) . '</p>';
		} elseif ( $order->has_status( 'on-hold' ) ) {
			echo '<p>' . esc_html__( 'Your payment has reached us and is being checked. You will get an email once the order is confirmed.', 'poolnex-crypto-payments-for-woocommerce' ) . '</p>';
		}
	}

	public static function log( $message, $level = 'info' ) {
		if ( function_exists( 'wc_get_logger' ) ) {
			wc_get_logger()->log( $level, $message, array( 'source' => 'poolnex-crypto-payments-for-woocommerce' ) );
		}
	}
}
