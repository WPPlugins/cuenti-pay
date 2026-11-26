<?php
/**
 * Plugin Name:          Cuenti Pay
 * Plugin URI:           https://app-paylite.cuenti.co
 * Description:          Accept WooCommerce orders with a Cuenti Pay payment link. One-click connection.
 * Version:              1.3.6
 * Author:               Cuenti
 * Author URI:           https://cuenti.co
 * License:              GPLv2 or later
 * License URI:          https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:          cuenti-pay
 * Domain Path:          /languages
 * Requires at least:    6.0
 * Requires PHP:         7.4
 * Requires Plugins:     woocommerce
 * WC requires at least: 8.0
 * WC tested up to:      11.3
 *
 * @package CuentiPay
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

define( 'CUENTI_PAY_VERSION', '1.3.6' );
define( 'CUENTI_PAY_FILE', __FILE__ );
define( 'CUENTI_PAY_DIR', plugin_dir_path( __FILE__ ) );
define( 'CUENTI_PAY_URL', plugin_dir_url( __FILE__ ) );
define( 'CUENTI_PAY_GATEWAY_ID', 'cuenti_pay' );
define( 'CUENTI_PAY_CRON_HOOK', 'cuenti_pay_reconcile' );

require_once CUENTI_PAY_DIR . 'includes/pure/class-cuenti-pay-signature.php';
require_once CUENTI_PAY_DIR . 'includes/pure/class-cuenti-pay-payload.php';
require_once CUENTI_PAY_DIR . 'includes/pure/class-cuenti-pay-status.php';
require_once CUENTI_PAY_DIR . 'includes/pure/class-cuenti-pay-connect-url.php';
require_once CUENTI_PAY_DIR . 'includes/pure/class-cuenti-pay-pkce.php';
require_once CUENTI_PAY_DIR . 'includes/pure/class-cuenti-pay-crypto.php';
require_once CUENTI_PAY_DIR . 'includes/pure/class-cuenti-pay-description.php';
require_once CUENTI_PAY_DIR . 'includes/pure/class-cuenti-pay-methods.php';
require_once CUENTI_PAY_DIR . 'includes/class-cuenti-pay-connection.php';
require_once CUENTI_PAY_DIR . 'includes/class-cuenti-pay-logger.php';
require_once CUENTI_PAY_DIR . 'includes/class-cuenti-pay-api.php';
require_once CUENTI_PAY_DIR . 'includes/class-cuenti-pay-orders.php';
require_once CUENTI_PAY_DIR . 'includes/class-cuenti-pay-connect.php';
require_once CUENTI_PAY_DIR . 'includes/class-cuenti-pay-webhook.php';
require_once CUENTI_PAY_DIR . 'includes/class-cuenti-pay-cron.php';

// HPOS (custom order tables) and Cart/Checkout Blocks compatibility.
add_action(
	'before_woocommerce_init',
	function () {
		if ( class_exists( '\Automattic\WooCommerce\Utilities\FeaturesUtil' ) ) {
			\Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility( 'custom_order_tables', CUENTI_PAY_FILE, true );
			\Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility( 'cart_checkout_blocks', CUENTI_PAY_FILE, true );
		}
	}
);

add_filter( 'cron_schedules', array( 'Cuenti_Pay_Cron', 'add_schedule' ) );
register_activation_hook( __FILE__, array( 'Cuenti_Pay_Cron', 'schedule' ) );
register_deactivation_hook( __FILE__, array( 'Cuenti_Pay_Cron', 'unschedule' ) );

add_action(
	'plugins_loaded',
	function () {
		if ( ! class_exists( 'WC_Payment_Gateway' ) ) {
			add_action(
				'admin_notices',
				function () {
					// Plugins screen only (Plugin Directory guideline 11): that is where WooCommerce gets activated.
					$screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
					if ( $screen && 'plugins' === $screen->id && current_user_can( 'activate_plugins' ) ) {
						echo '<div class="notice notice-error"><p>' . esc_html__( 'Cuenti Pay necesita WooCommerce activo.', 'cuenti-pay' ) . '</p></div>';
					}
				}
			);
			return;
		}

		require_once CUENTI_PAY_DIR . 'includes/class-cuenti-pay-gateway.php';
		require_once CUENTI_PAY_DIR . 'includes/class-cuenti-pay-method-gateways.php';

		add_filter(
			'woocommerce_payment_gateways',
			function ( $gateways ) {
				$gateways[] = 'Cuenti_Pay_Gateway';
				// 1.3.5: the methods a paid order can end with; 1.3.6: Yappy and Tarjeta also at checkout when the connection offers them.
				$gateways[] = 'Cuenti_Pay_Gateway_Yappy';
				$gateways[] = 'Cuenti_Pay_Gateway_Card';
				$gateways[] = 'Cuenti_Pay_Gateway_Clave';
				return $gateways;
			}
		);

		Cuenti_Pay_Connect::init();
		Cuenti_Pay_Webhook::init();
		Cuenti_Pay_Cron::init();
		Cuenti_Pay_Orders::init();

		add_action(
			'woocommerce_blocks_payment_method_type_registration',
			function ( $registry ) {
				if ( ! class_exists( '\Automattic\WooCommerce\Blocks\Payments\Integrations\AbstractPaymentMethodType' ) ) {
					return;
				}
				require_once CUENTI_PAY_DIR . 'includes/class-cuenti-pay-blocks.php';
				foreach ( Cuenti_Pay_Blocks::ids() as $id ) { // 1.3.6: one per checkout method (S5).
					$registry->register( new Cuenti_Pay_Blocks( $id ) );
				}
			}
		);

		add_filter(
			'plugin_action_links_' . plugin_basename( CUENTI_PAY_FILE ),
			function ( $links ) {
				$url = Cuenti_Pay_Connect::settings_url();
				array_unshift( $links, '<a href="' . esc_url( $url ) . '">' . esc_html__( 'Ajustes', 'cuenti-pay' ) . '</a>' );
				return $links;
			}
		);
	}
);
