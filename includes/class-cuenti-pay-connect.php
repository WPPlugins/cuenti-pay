<?php
/**
 * Admin connection: «Conectar con Cuenti» (start, PKCE S256), the return callback, «Pegar código de conexión»,
 * «Desconectar», the domain-proof route `POST /wp-json/cuenti-pay/v1/verify` and the admin notices. Every admin action
 * needs `manage_woocommerce` and a nonce. Design §6.4, §6.7.
 *
 * One pending connect attempt per site: the transient `cuenti_pay_connect_pending` holds `{state, verifier, user_id,
 * created}` for 10 minutes. It stays during the exchange (Cuenti calls `/verify` while the exchange request is open)
 * and is deleted right after it, whatever the answer (the code is single use).
 *
 * @package CuentiPay
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class Cuenti_Pay_Connect {

	const PENDING_TRANSIENT = 'cuenti_pay_connect_pending';
	const STATE_TTL         = 600;
	const VERIFY_MAX_BODY   = 1024;
	const NONCE_START       = 'cuenti_pay_connect_start';
	const NONCE_CALLBACK    = 'cuenti_pay_connect_callback';
	const NONCE_PASTE       = 'cuenti_pay_connect_paste';
	const NONCE_DISCONNECT  = 'cuenti_pay_disconnect';
	const NONCE_FIELD       = 'cuenti_pay_nonce';
	const SETTINGS_OPTION   = 'woocommerce_cuenti_pay_settings';

	public static function init() {
		add_action( 'admin_post_cuenti_pay_connect', array( __CLASS__, 'start' ) );
		add_action( 'admin_post_cuenti_pay_paste', array( __CLASS__, 'paste' ) );
		add_action( 'admin_post_cuenti_pay_disconnect', array( __CLASS__, 'disconnect' ) );
		add_action( 'admin_init', array( __CLASS__, 'maybe_callback' ) );
		add_action( 'admin_notices', array( __CLASS__, 'admin_notice' ) );
		add_action( 'rest_api_init', array( __CLASS__, 'register_routes' ) );
	}

	public static function settings_url( array $args = array() ) {
		return add_query_arg( $args, admin_url( 'admin.php?page=wc-settings&tab=checkout&section=' . CUENTI_PAY_GATEWAY_ID ) );
	}

	private static function portal() {
		return Cuenti_Pay_Connect_Url::portal_base( defined( 'CUENTI_PAY_PORTAL_URL' ) ? CUENTI_PAY_PORTAL_URL : '', Cuenti_Pay_Connection::debug_mode() );
	}

	private static function require_capability() {
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			wp_die( esc_html__( 'No tienes permiso para hacer esto.', 'cuenti-pay' ), '', array( 'response' => 403 ) );
		}
	}

	private static function finish( $notice ) {
		wp_safe_redirect( self::settings_url( array( 'cuenti_pay_notice' => $notice ) ) );
		exit;
	}

	/** The pending connect attempt of this site, or null. */
	private static function pending() {
		return Cuenti_Pay_Pkce::valid_pending( get_transient( self::PENDING_TRANSIENT ), time(), self::STATE_TTL );
	}

	/** «Conectar con Cuenti»: new state + PKCE verifier (10 minutes, one attempt per site), then the portal page. */
	public static function start() {
		self::require_capability();
		check_admin_referer( self::NONCE_START );
		$portal = self::portal();
		if ( null === $portal ) {
			self::finish( 'portal_invalid' );
		}
		if ( '' === (string) get_option( 'permalink_structure' ) ) {
			self::finish( 'permalinks_required' ); // Cuenti checks the site at /wp-json/...: it needs pretty permalinks.
		}
		$state    = Cuenti_Pay_Connect_Url::generate_state();
		$verifier = Cuenti_Pay_Pkce::generate_verifier();
		set_transient(
			self::PENDING_TRANSIENT,
			array(
				'state'    => $state,
				'verifier' => $verifier,
				'user_id'  => get_current_user_id(),
				'created'  => time(),
			),
			self::STATE_TTL
		);
		$return_url = self::settings_url(
			array(
				'cuenti_connect' => '1',
				'_cpnonce'       => wp_create_nonce( self::NONCE_CALLBACK ),
			)
		);
		$url        = Cuenti_Pay_Connect_Url::connect_url( $portal, untrailingslashit( home_url() ), $return_url, $state, Cuenti_Pay_Pkce::challenge( $verifier ) );
		wp_redirect( $url ); // phpcs:ignore WordPress.Security.SafeRedirect.wp_redirect_wp_redirect -- the portal is another host on purpose.
		exit;
	}

	/** Return from the portal: `...&cuenti_connect=1&_cpnonce=...&cuenti_code=ccc_...&state=...`. */
	public static function maybe_callback() {
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- the nonce is checked right below.
		if ( ! isset( $_GET['page'], $_GET['cuenti_connect'], $_GET['cuenti_code'] ) || 'wc-settings' !== $_GET['page'] ) {
			return;
		}
		self::require_capability();
		$nonce = isset( $_GET['_cpnonce'] ) ? sanitize_text_field( wp_unslash( $_GET['_cpnonce'] ) ) : '';
		if ( ! wp_verify_nonce( $nonce, self::NONCE_CALLBACK ) ) {
			self::finish( 'state_mismatch' );
		}
		$code  = sanitize_text_field( wp_unslash( $_GET['cuenti_code'] ) );
		$state = isset( $_GET['state'] ) ? sanitize_text_field( wp_unslash( $_GET['state'] ) ) : '';
		// phpcs:enable
		self::finish( self::complete( $code, $state ) );
	}

	/** «Pegar código de conexión»: the code shown by the portal, checked against the pending attempt's state. */
	public static function paste() {
		self::require_capability();
		check_admin_referer( self::NONCE_PASTE, self::NONCE_FIELD );
		$code    = isset( $_POST['cuenti_pay_code'] ) ? sanitize_text_field( wp_unslash( $_POST['cuenti_pay_code'] ) ) : '';
		$pending = self::pending();
		self::finish( self::complete( $code, null !== $pending ? $pending['state'] : '' ) );
	}

	/**
	 * State check (the attempt must be this administrator's), then the server-to-server exchange with the PKCE verifier.
	 *
	 * @return string Notice code.
	 */
	private static function complete( $code, $received_state ) {
		$pending = self::pending();
		if ( null === $pending || (int) $pending['user_id'] !== get_current_user_id() ) {
			return 'state_missing';
		}
		$check = Cuenti_Pay_Connect_Url::check_callback( $pending['state'], $received_state, $code );
		if ( 'ok' !== $check ) {
			return $check;
		}
		$portal = self::portal();
		if ( null === $portal ) {
			return 'portal_invalid';
		}
		if ( ! Cuenti_Pay_Crypto::available() ) {
			return 'crypto_unavailable';
		}
		// The pending attempt must stay readable while the exchange runs: Cuenti calls /verify before answering.
		$response = Cuenti_Pay_Api::exchange( $portal, Cuenti_Pay_Connect_Url::clean_code( $code ), $received_state, $pending['verifier'] );
		delete_transient( self::PENDING_TRANSIENT ); // One exchange per attempt: the code is burned whatever the answer.
		if ( 0 === $response['status'] ) {
			return 'network';
		}
		if ( 409 === $response['status'] && 'DOMAIN_PROOF_FAILED' === $response['code'] ) {
			Cuenti_Pay_Logger::error( 'Connection exchange answered 409 DOMAIN_PROOF_FAILED' );
			return 'domain_proof_failed';
		}
		if ( 200 !== $response['status'] || ! is_array( $response['body'] ) ) {
			Cuenti_Pay_Logger::error( sprintf( 'Connection exchange answered %d %s', $response['status'], (string) $response['code'] ) );
			return 'exchange_failed';
		}
		$connection = Cuenti_Pay_Connect_Url::parse_exchange( $response['body'], Cuenti_Pay_Connection::debug_mode(), time() );
		if ( null === $connection ) {
			Cuenti_Pay_Logger::error( 'Connection exchange answer refused (shape or unsafe api_base)' );
			return 'exchange_failed';
		}
		$previous = Cuenti_Pay_Connection::get();
		if ( null !== $previous && $previous['connection_id'] !== $connection['connection_id'] ) {
			// D5: a new connection replaces the old one; the old key and webhook are released (best effort).
			$old = Cuenti_Pay_Api::disconnect( $previous );
			Cuenti_Pay_Logger::debug( sprintf( 'Previous connection %s released: %d', $previous['connection_id'], $old['status'] ) );
		}
		$previous_methods = null !== $previous && isset( $previous['payment_methods'] ) && is_array( $previous['payment_methods'] ) ? $previous['payment_methods'] : array();
		if ( ! Cuenti_Pay_Connection::save( $connection ) ) {
			Cuenti_Pay_Logger::error( sprintf( 'Connection %s could not be encrypted: not stored', $connection['connection_id'] ) );
			return 'crypto_unavailable';
		}
		self::set_description( Cuenti_Pay_Description::on_connect( self::stored_description(), $connection['payment_methods'], $previous_methods ) );
		Cuenti_Pay_Logger::debug( sprintf( 'Connected as %s, branch %s', $connection['connection_id'], $connection['branch_code'] ) );
		return 'connected';
	}

	public static function register_routes() {
		register_rest_route(
			'cuenti-pay/v1',
			'/verify',
			array(
				'methods'             => 'POST',
				'callback'            => array( __CLASS__, 'verify' ),
				'permission_callback' => '__return_true', // Answers only an HMAC, and only while a connect attempt is pending.
			)
		);
	}

	/**
	 * Domain proof (design §6.4): `{"challenge": "<base64url>"}` -> `200 {"proof": hex(HMAC-SHA256(verifier, challenge))}`
	 * while a connect attempt is pending; `404` otherwise. The verifier itself is never returned.
	 */
	public static function verify( WP_REST_Request $request ) {
		$pending = self::pending();
		if ( null === $pending ) {
			return self::no_store( new WP_REST_Response( array( 'ok' => false ), 404 ) );
		}
		$raw = (string) $request->get_body();
		if ( strlen( $raw ) > self::VERIFY_MAX_BODY ) {
			return self::no_store( new WP_REST_Response( array( 'ok' => false ), 400 ) );
		}
		$body  = json_decode( $raw, true );
		$proof = Cuenti_Pay_Pkce::proof( $pending['verifier'], is_array( $body ) && isset( $body['challenge'] ) ? $body['challenge'] : null );
		if ( null === $proof ) {
			return self::no_store( new WP_REST_Response( array( 'ok' => false ), 400 ) );
		}
		Cuenti_Pay_Logger::debug( 'Domain proof answered' );
		return self::no_store( new WP_REST_Response( array( 'proof' => $proof ), 200 ) );
	}

	private static function no_store( WP_REST_Response $response ) {
		$response->header( 'Cache-Control', 'no-store' );
		return $response;
	}

	/** S26: the stored checkout description (null when the gateway settings were never saved). */
	private static function stored_description() {
		$settings = get_option( self::SETTINGS_OPTION, array() );
		return is_array( $settings ) && isset( $settings['description'] ) && is_string( $settings['description'] ) ? $settings['description'] : null;
	}

	/** S26: stores a generated description; null = keep the merchant's text. */
	private static function set_description( $description ) {
		if ( null === $description ) {
			return;
		}
		$settings = get_option( self::SETTINGS_OPTION, array() );
		if ( ! is_array( $settings ) ) {
			$settings = array();
		}
		$settings['description'] = $description;
		update_option( self::SETTINGS_OPTION, $settings );
	}

	/** «Desconectar»: 200 or 401 forget the connection, anything else keeps it. */
	public static function disconnect() {
		self::require_capability();
		check_admin_referer( self::NONCE_DISCONNECT, self::NONCE_FIELD );
		$connection = Cuenti_Pay_Connection::get();
		if ( null === $connection ) {
			Cuenti_Pay_Connection::forget();
			Cuenti_Pay_Connection::clear_invalid();
			self::finish( 'disconnected' );
		}
		$response = Cuenti_Pay_Api::disconnect( $connection );
		if ( 200 === $response['status'] || 401 === $response['status'] ) {
			$methods = isset( $connection['payment_methods'] ) && is_array( $connection['payment_methods'] ) ? $connection['payment_methods'] : array();
			self::set_description( Cuenti_Pay_Description::on_disconnect( self::stored_description(), $methods ) );
			Cuenti_Pay_Connection::forget();
			Cuenti_Pay_Connection::clear_invalid(); // A key Cuenti no longer knows is already gone: nothing to warn about.
			Cuenti_Pay_Logger::debug( sprintf( 'Disconnected %s (%d)', $connection['connection_id'], $response['status'] ) );
			self::finish( 'disconnected' );
		}
		Cuenti_Pay_Logger::error( sprintf( 'Disconnect of %s answered %d %s', $connection['connection_id'], $response['status'], (string) $response['code'] ) );
		self::finish( 'disconnect_failed' );
	}

	/** Messages after an action (fixed texts, chosen by a sanitized key). */
	private static function notice_messages() {
		return array(
			'connected'         => array( 'success', __( 'Listo. Tu tienda quedó conectada con Cuenti Pay.', 'cuenti-pay' ) ),
			'disconnected'      => array( 'success', __( 'Desconectamos tu tienda de Cuenti Pay.', 'cuenti-pay' ) ),
			'disconnect_failed' => array( 'error', __( 'No pudimos desconectar. Intenta de nuevo.', 'cuenti-pay' ) ),
			'state_missing'     => array( 'error', __( 'La conexión venció o no empezó en esta tienda. Haz clic de nuevo en «Conectar con Cuenti».', 'cuenti-pay' ) ),
			'state_mismatch'    => array( 'error', __( 'No pudimos confirmar que la conexión empezó en esta tienda. Haz clic de nuevo en «Conectar con Cuenti».', 'cuenti-pay' ) ),
			'code_invalid'      => array( 'error', __( 'El código de conexión no es válido. Cópialo de nuevo desde Cuenti.', 'cuenti-pay' ) ),
			'exchange_failed'   => array( 'error', __( 'No pudimos completar la conexión. El código dura 5 minutos y sirve una sola vez: haz clic de nuevo en «Conectar con Cuenti».', 'cuenti-pay' ) ),
			'network'           => array( 'error', __( 'No pudimos comunicarnos con Cuenti. Intenta de nuevo en un momento.', 'cuenti-pay' ) ),
			'portal_invalid'    => array( 'error', __( 'La dirección de Cuenti configurada en CUENTI_PAY_PORTAL_URL no es válida (debe empezar por https://).', 'cuenti-pay' ) ),
			'domain_proof_failed' => array( 'error', __( 'Cuenti no pudo comprobar que esta tienda es la que autorizaste. Revisa que la tienda se abra desde internet en la misma dirección y haz clic de nuevo en «Conectar con Cuenti».', 'cuenti-pay' ) ),
			'permalinks_required' => array( 'error', __( 'Para conectar, activa los enlaces permanentes (Ajustes > Enlaces permanentes, cualquier opción menos «Simple») y haz clic de nuevo en «Conectar con Cuenti».', 'cuenti-pay' ) ),
			'crypto_unavailable'  => array( 'error', __( 'Tu servidor no puede guardar la conexión cifrada (falta OpenSSL con AES-256-GCM). Pídele a tu proveedor de hosting que lo active.', 'cuenti-pay' ) ),
		);
	}

	/** The connection box of the settings page (inside WooCommerce's settings form: actions use `formaction`). */
	public static function render_box() {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- display only.
		$notice   = isset( $_GET['cuenti_pay_notice'] ) ? sanitize_key( wp_unslash( $_GET['cuenti_pay_notice'] ) ) : '';
		$messages = self::notice_messages();
		if ( isset( $messages[ $notice ] ) ) {
			list( $type, $text ) = $messages[ $notice ];
			echo '<div class="notice notice-' . esc_attr( $type ) . ' inline"><p>' . esc_html( $text ) . '</p></div>';
		}

		$connection = Cuenti_Pay_Connection::get();
		echo '<div class="cuenti-pay-connection" style="background:#fff;border:1px solid #c3c4c7;padding:16px 20px;max-width:720px">';
		if ( null !== $connection ) {
			echo '<p style="font-size:14px;margin-top:0"><strong>'
				/* translators: 1: merchant name, 2: branch name. */
				. esc_html(
					'' !== (string) $connection['merchant_name']
						/* translators: 1: merchant name, 2: branch name. */
						? sprintf( __( 'Conectado como %1$s · Sucursal %2$s', 'cuenti-pay' ), $connection['merchant_name'], $connection['branch_name'] )
						/* translators: %s: branch name. */
						: sprintf( __( 'Conectado · Sucursal %s', 'cuenti-pay' ), $connection['branch_name'] )
				)
				. '</strong></p>';
			$limits = self::limits_line( $connection );
			if ( null !== $limits ) {
				echo '<p>' . esc_html( $limits ) . '</p>';
			}
			/* translators: %s: currency code. */
			echo '<p>' . esc_html( sprintf( __( 'Moneda: %s', 'cuenti-pay' ), $connection['currency'] ) ) . '</p>';
			$reason = Cuenti_Pay_Gateway::unavailable_reason();
			if ( 'currency' === $reason ) {
				echo '<p class="description" style="color:#b32d2e">' . esc_html( self::currency_message( $connection['currency'] ) ) . '</p>';
			}
			if ( '' === (string) get_option( 'permalink_structure' ) ) {
				echo '<p class="description" style="color:#b32d2e">' . esc_html__( 'Activa los enlaces permanentes (Ajustes > Enlaces permanentes) para que Cuenti pueda avisar los pagos al instante. Mientras tanto la tienda revisa los pagos cada 5 minutos.', 'cuenti-pay' ) . '</p>';
			}
			wp_nonce_field( self::NONCE_DISCONNECT, self::NONCE_FIELD, false );
			echo '<button type="submit" class="button" formnovalidate formmethod="post" formaction="'
				. esc_url( admin_url( 'admin-post.php?action=cuenti_pay_disconnect' ) ) . '">'
				. esc_html__( 'Desconectar', 'cuenti-pay' ) . '</button>';
		} else {
			if ( Cuenti_Pay_Connection::was_invalidated() ) {
				echo '<div class="notice notice-error inline"><p>' . esc_html( self::invalid_message() ) . '</p></div>';
			}
			$start = wp_nonce_url( admin_url( 'admin-post.php?action=cuenti_pay_connect' ), self::NONCE_START );
			echo '<p style="margin-top:0"><a class="button button-primary button-hero" href="' . esc_url( $start ) . '">'
				. esc_html__( 'Conectar con Cuenti', 'cuenti-pay' ) . '</a></p>';
			echo '<p class="description">' . esc_html__( 'Se abre Cuenti para que inicies sesión y autorices la tienda. Solo un administrador de la empresa en Cuenti puede autorizar.', 'cuenti-pay' ) . '</p>';
			echo '<details style="margin-top:12px"><summary style="cursor:pointer">' . esc_html__( 'Pegar código de conexión', 'cuenti-pay' ) . '</summary>';
			echo '<p class="description">' . esc_html__( 'Si Cuenti no te devolvió a la tienda, copia el código que te muestra y pégalo aquí (dura 5 minutos).', 'cuenti-pay' ) . '</p>';
			wp_nonce_field( self::NONCE_PASTE, self::NONCE_FIELD, false );
			echo '<p><input type="text" name="cuenti_pay_code" class="regular-text" autocomplete="off" spellcheck="false" placeholder="ccc_..." aria-label="'
				. esc_attr__( 'Código de conexión', 'cuenti-pay' ) . '" /> ';
			echo '<button type="submit" class="button" formnovalidate formmethod="post" formaction="'
				. esc_url( admin_url( 'admin-post.php?action=cuenti_pay_paste' ) ) . '">'
				. esc_html__( 'Conectar con el código', 'cuenti-pay' ) . '</button></p></details>';
		}
		echo '<p class="description" style="margin-bottom:0">' . esc_html__( 'Los reembolsos se hacen fuera de Cuenti. Los valores se leen de la pasarela de pago; no se verifican con el banco.', 'cuenti-pay' ) . '</p>';
		echo '</div>';
	}

	/** «Hasta $5.000.000 por pedido y $20.000.000 por día», or null when Cuenti did not send readable limits. */
	private static function limits_line( array $connection ) {
		$limits = isset( $connection['limits'] ) && is_array( $connection['limits'] ) ? $connection['limits'] : array();
		$per    = Cuenti_Pay_Connect_Url::format_amount( isset( $limits['max_amount_per_link'] ) ? $limits['max_amount_per_link'] : null, $connection['currency'] );
		$day    = Cuenti_Pay_Connect_Url::format_amount( isset( $limits['max_amount_per_day'] ) ? $limits['max_amount_per_day'] : null, $connection['currency'] );
		if ( null === $per || null === $day ) {
			return null;
		}
		/* translators: 1: maximum amount per order, 2: maximum amount per day. */
		return sprintf( __( 'Hasta %1$s por pedido y %2$s por día', 'cuenti-pay' ), $per, $day );
	}

	private static function invalid_message() {
		return __( 'La conexión con Cuenti ya no es válida. Conecta de nuevo.', 'cuenti-pay' );
	}

	private static function currency_message( $connected ) {
		return sprintf(
			/* translators: 1: connected currency, 2: store currency. */
			__( 'Cuenti Pay está conectado en %1$s y tu tienda usa %2$s, por eso no aparece en el pago. Cambia la moneda de la tienda o vuelve a conectar con la moneda correcta.', 'cuenti-pay' ),
			$connected,
			get_woocommerce_currency()
		);
	}

	/**
	 * Explains, outside the settings section, why the method is not offered. Shown only on the Plugins screen and the
	 * WooCommerce settings (never the dashboard or other screens, Plugin Directory guideline 11), only to store managers,
	 * and only while something must be fixed: it disappears once the store is connected or the method is disabled.
	 */
	public static function admin_notice() {
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			return;
		}
		$screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
		if ( ! $screen || ! in_array( $screen->id, array( 'plugins', 'woocommerce_page_wc-settings' ), true ) ) {
			return;
		}
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- display only.
		if ( isset( $_GET['section'] ) && CUENTI_PAY_GATEWAY_ID === $_GET['section'] ) {
			return; // The connection box already says it.
		}
		$settings = get_option( 'woocommerce_cuenti_pay_settings', array() );
		if ( is_array( $settings ) && isset( $settings['enabled'] ) && 'no' === $settings['enabled'] ) {
			return;
		}
		$reason = Cuenti_Pay_Gateway::unavailable_reason();
		if ( null === $reason ) {
			return;
		}
		if ( 'not_connected' === $reason && Cuenti_Pay_Connection::was_invalidated() ) {
			echo '<div class="notice notice-error"><p>' . esc_html( self::invalid_message() ) . ' <a href="' . esc_url( self::settings_url() ) . '">'
				. esc_html__( 'Ir a Cuenti Pay', 'cuenti-pay' ) . '</a></p></div>';
			return;
		}
		$text = 'currency' === $reason
			? self::currency_message( Cuenti_Pay_Connection::currency() )
			: __( 'Cuenti Pay todavía no está conectado, por eso no aparece en el pago.', 'cuenti-pay' );
		echo '<div class="notice notice-warning"><p>' . esc_html( $text ) . ' <a href="' . esc_url( self::settings_url() ) . '">'
			. esc_html__( 'Ir a Cuenti Pay', 'cuenti-pay' ) . '</a></p></div>';
	}
}
