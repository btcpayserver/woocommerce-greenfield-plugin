<?php
/**
 * Plugin Name:     BTCPay For Woocommerce V2
 * Plugin URI:      https://wordpress.org/plugins/btcpay-greenfield-for-woocommerce/
 * Description:     BTCPay Server is a free and open-source bitcoin payment processor which allows you to receive payments in Bitcoin and altcoins directly, with no fees, transaction cost or a middleman.
 * Author:          BTCPay Server
 * Author URI:      https://btcpayserver.org
 * Text Domain:     btcpay-greenfield-for-woocommerce
 * Domain Path:     /languages
 * Version:         2.8.10
 * Requires PHP:    8.0
 * Tested up to:    7.2
 * Requires at least: 6.2
 * Requires Plugins: woocommerce
 * WC requires at least: 7.0
 * WC tested up to: 11.3
 */

use BTCPayServer\WC\Admin\Notice;
use BTCPayServer\WC\Gateway\DefaultGateway;
use BTCPayServer\WC\Gateway\SeparateGateways;
use BTCPayServer\WC\Helper\GreenfieldApiAuthorization;
use BTCPayServer\WC\Helper\GreenfieldApiWebhook;
use BTCPayServer\WC\Helper\OrderReturn;
use BTCPayServer\WC\Helper\SatsMode;
use BTCPayServer\WC\Helper\GreenfieldApiHelper;
use BTCPayServer\WC\Helper\Logger;

defined( 'ABSPATH' ) || exit();

define( 'BTCPAYSERVER_VERSION', '2.8.10' );
define( 'BTCPAYSERVER_VERSION_KEY', 'btcpay_gf_version' );
define( 'BTCPAYSERVER_PLUGIN_FILE_PATH', plugin_dir_path( __FILE__ ) );
define( 'BTCPAYSERVER_PLUGIN_URL', plugin_dir_url(__FILE__ ) );
define( 'BTCPAYSERVER_PLUGIN_ID', 'btcpay-greenfield-for-woocommerce' );

class BTCPayServerWCPlugin {

	private static $instance;

	public function __construct() {
		$this->includes();
		OrderReturn::register();

		add_action( 'woocommerce_thankyou_btcpaygf_default', ['BTCPayServerWCPlugin', 'orderStatusThankYouPage'], 10, 1);
		add_action( 'woocommerce_order_details_after_order_table', ['BTCPayServerWCPlugin', 'orderDetailsCheckoutLink'], 10, 1);
		add_action( 'wp_ajax_btcpaygf_modal_checkout', [$this, 'processAjaxModalCheckout'] );
		add_action( 'wp_ajax_btcpaygf_notifications', [$this, 'processAjaxNotification'] );
		add_action( 'wp_ajax_nopriv_btcpaygf_modal_checkout', [$this, 'processAjaxModalCheckout'] );
		add_action( 'admin_enqueue_scripts', [$this, 'enqueueAdminScripts'] );

		// Run the updates.
		\BTCPayServer\WC\Helper\UpdateManager::processUpdates();

		if (is_admin()) {
			// Register our custom global settings page.
			add_filter(
				'woocommerce_get_settings_pages',
				function ($settings) {
					$settings[] = new \BTCPayServer\WC\Admin\GlobalSettings();

					return $settings;
				}
			);
			add_action( 'wp_ajax_handle_ajax_api_url', [$this, 'processAjaxApiUrl'] );

			// Notifications run on admin_init so translation loading is not triggered
			// while the plugin is still being loaded (WP 6.7 _load_textdomain_just_in_time).
			add_action('admin_init', [$this, 'registerAdminNotifications']);
		}
	}

	/**
	 * Registers the admin dashboard notifications.
	 */
	public function registerAdminNotifications(): void {
		$this->dependenciesNotification();
		$this->legacyPluginNotification();
		$this->notConfiguredNotification();
		$this->submitReviewNotification();
		$this->debugNotification();
	}

	public function includes(): void {
		$autoloader = BTCPAYSERVER_PLUGIN_FILE_PATH . 'vendor/autoload.php';
		if (file_exists($autoloader)) {
			/** @noinspection PhpIncludeInspection */
			require_once $autoloader;
		}

		if (get_option('btcpay_gf_separate_gateways') === 'yes' && is_dir(SeparateGateways::GENERATED_PATH)) {
			$generatedFiles = glob(SeparateGateways::GENERATED_PATH . DIRECTORY_SEPARATOR . GreenfieldApiHelper::PM_CLASS_NAME_PREFIX . '*.php');
			foreach($generatedFiles as $file) {
				require_once $file;
			}
		}

		// Make sure WP internal functions are available.
		if ( ! function_exists('is_plugin_active') ) {
			include_once ABSPATH . 'wp-admin/includes/plugin.php';
		}

		// Setup other dependencies.
		// Make SAT / Sats as currency available.
		if (get_option('btcpay_gf_sats_mode') === 'yes') {
			SatsMode::instance();
		}
	}

	/**
	 * Add scripts to admin pages.
	 */
	public function enqueueAdminScripts(): void {
		wp_register_script('btcpaygf-notifications', plugin_dir_url(__FILE__) . 'assets/js/backend/notifications.js', ['jquery'], BTCPAYSERVER_VERSION);
		wp_enqueue_script('btcpaygf-notifications');
		wp_localize_script('btcpaygf-notifications', 'BTCPayNotifications', [
			'ajax_url' => admin_url('admin-ajax.php'),
			'nonce' => wp_create_nonce('btcpaygf-notifications-nonce')
		]);
	}

	public static function initPaymentGateways($gateways): array {
		// We always load the default gateway that covers all payment methods available on BTCPayServer.
		$gateways[] = DefaultGateway::class;

		// Load payment methods from BTCPay Server as separate gateways.
		if (get_option('btcpay_gf_separate_gateways') === 'yes') {
			// Call init separate payment gateways here.
			if ($separateGateways = \BTCPayServer\WC\Helper\GreenfieldApiHelper::supportedPaymentMethods()) {

				\BTCPayServer\WC\Gateway\SeparateGateways::generateClasses();

				foreach ($separateGateways as $gw) {
					$gateways[] = $gw['className'];
					// Thank you page overrides.
					add_action('woocommerce_thankyou_btcpaygf_' . strtolower($gw['symbol']), ['BTCPayServerWCPlugin', 'orderStatusThankYouPage'], 10, 1);
				}
			}
		}

		return $gateways;
	}

	/**
	 * Displays notice (and link to config page) on admin dashboard if the plugin is not configured yet.
	 */
	public function notConfiguredNotification(): void {
		if (!\BTCPayServer\WC\Helper\GreenfieldApiHelper::getConfig()) {
			$message = sprintf(
				/* translators: 1: Opening link to the plugin settings, 2: Closing link tag. */
				esc_html__(
					'Plugin not configured yet, please %1$sconfigure the plugin here%2$s',
					'btcpay-greenfield-for-woocommerce'
				),
				'<a href="' . esc_url(admin_url('admin.php?page=wc-settings&tab=btcpay_settings')) . '">',
				'</a>'
			);

			Notice::addNotice('error', $message);
		}
	}

	/**
	 * Checks and displays notice on admin dashboard if PHP version is too low or WooCommerce not installed.
	 */
	public function dependenciesNotification() {
		// Check PHP version.
		if ( version_compare( PHP_VERSION, '8.0', '<' ) ) {
			$versionMessage = sprintf(
				/* translators: %s: Current PHP version. */
				__( 'Your PHP version is %s but BTCPay Greenfield Payment plugin requires version 8.0+.', 'btcpay-greenfield-for-woocommerce' ),
				PHP_VERSION
			);
			Notice::addNotice('error', $versionMessage);
		}

		// Check if WooCommerce is installed.
		if ( ! is_plugin_active('woocommerce/woocommerce.php') ) {
			$wcMessage = __('WooCommerce seems to be not installed. Make sure you do before you activate BTCPayServer Payment Gateway.', 'btcpay-greenfield-for-woocommerce');
			Notice::addNotice('error', $wcMessage);
		}

		// Check if PHP cURL is available.
		if ( ! function_exists('curl_init') ) {
			$curlMessage = __('The PHP cURL extension is not installed. Make sure it is available otherwise this plugin will not work.', 'btcpay-greenfield-for-woocommerce');
			Notice::addNotice('error', $curlMessage);
		}
	}

	/**
	 * Checks and displays notice on admin dashboard if the legacy BTCPay plugin is installed.
	 */
	public function legacyPluginNotification() {
		if ( is_plugin_active('btcpay-for-woocommerce/class-wc-gateway-btcpay.php') ) {
			$legacyMessage = __('Seems you have the old BTCPay for WooCommerce plugin installed. While it should work it is strongly recommended to not run both versions but rely on the maintained version (BTCPay Greenfield for WooCommerce).', 'btcpay-greenfield-for-woocommerce');
			Notice::addNotice('warning', $legacyMessage, true);
		}
	}

	/**
	 * Shows a notice on the admin dashboard to periodically ask for a review.
	 */
	public function submitReviewNotification() {
		if (!get_option('btcpay_gf_review_dismissed_forever') && !get_transient('btcpay_gf_review_dismissed')) {
			$reviewMessage = sprintf(
				/* translators: 1: Opening review link, 2: Closing link tag, 3: Opening "Remind me later" button, 4: Closing button tag, 5: Opening "Stop reminding me forever" button, 6: Closing button tag. */
				__( 'Thank you for using BTCPay for WooCommerce! If you like the plugin, we would love if you %1$sleave us a review%2$s. %3$sRemind me later%4$s %5$sStop reminding me forever!%6$s', 'btcpay-greenfield-for-woocommerce' ),
				'<a href="https://wordpress.org/support/plugin/btcpay-greenfield-for-woocommerce/reviews/?filter=5#new-post" target="_blank">',
				'</a>',
				'<button class="btcpay-review-dismiss">',
				'</button>',
				'<button class="btcpay-review-dismiss-forever">',
				'</button>'
			);

			Notice::addNotice('info', $reviewMessage, false, 'btcpay-review-notice');
		}
	}

	/**
	 * Handles the AJAX callback from the GlobalSettings form. Unfortunately with namespaces it seems to not work
	 * to have this method on the GlobalSettings class. So keeping it here for the time being.
	 */
	public function processAjaxApiUrl() {
		$nonce = $_POST['apiNonce'];
		if ( ! wp_verify_nonce( $nonce, 'btcpaygf-api-url-nonce' ) ) {
			wp_die('Unauthorized!', '', ['response' => 401]);
		}

		if ( current_user_can( 'manage_options' ) ) {
			$host = filter_var($_POST['host'], FILTER_VALIDATE_URL);

			if ($host === false || (substr( $host, 0, 7 ) !== "http://" && substr( $host, 0, 8 ) !== "https://")) {
				wp_send_json_error("Error validating BTCPayServer URL.");
			}

			$permissions = array_merge(GreenfieldApiAuthorization::REQUIRED_PERMISSIONS, GreenfieldApiAuthorization::OPTIONAL_PERMISSIONS);

			try {
				$state = GreenfieldApiHelper::createApiSetupState($host);
				$callbackUrl = add_query_arg(
					[
						'btcpay-settings-callback' => '1',
						'state' => $state,
					],
					home_url('/')
				);

				// Create the redirect url to BTCPay instance.
				$url = \BTCPayServer\Client\ApiKey::getAuthorizeUrl(
					$host,
					$permissions,
					'WooCommerce',
					true,
					true,
					$callbackUrl,
					null
				);

				// Return the redirect url.
				wp_send_json_success(['url' => $url]);
			} catch (\Throwable $e) {
				Logger::debug('Error fetching redirect url from BTCPay Server.');
			}
		}

		wp_send_json_error("Error processing Ajax request.");
	}

	/**
	 * Handles the modal AJAX callback from the checkout page.
	 */
	public function processAjaxModalCheckout() {

		Logger::debug('Entering ' . __METHOD__);

		$nonce = sanitize_text_field($_POST['apiNonce']);
		if ( ! wp_verify_nonce( $nonce, 'btcpay-nonce' ) ) {
			wp_die('Unauthorized!', '', ['response' => 401]);
		}

		if ( get_option('btcpay_gf_modal_checkout') !== 'yes' ) {
			wp_die('Modal checkout mode not enabled.', '', ['response' => 400]);
		}

		// Log the request data after validation and with sensitive values redacted.
		Logger::debug('$_POST (redacted): ' . Logger::redactArray($_POST));

		wc_maybe_define_constant( 'WOOCOMMERCE_CHECKOUT', true );

		try {
			WC()->checkout()->process_checkout();
		} catch (\Throwable $e) {
			Logger::debug('Error processing modal checkout ajax callback: ' . $e->getMessage());
		}
	}

	/**
	 * Shows a warning notice on the admin dashboard while debug logging is enabled.
	 *
	 * Debug logs may contain sensitive customer data, so remind merchants to turn
	 * debugging off again. Dismissal is stored for 7 days, after that the reminder
	 * reappears as long as debug logging is still enabled.
	 */
	public function debugNotification() {
		if ( get_option('btcpay_gf_debug') === 'yes' && ! get_transient('btcpay_gf_debug_dismissed') ) {
			$debugMessage = sprintf(
				/* translators: 1: Opening link to the plugin settings, 2: Closing link tag, 3: Opening "Remind me in 7 days" button, 4: Closing button tag. */
				__( 'Debug logging is currently enabled. Debug logs may contain sensitive customer data, so please remember to disable it after debugging. You can turn it off in the %1$splugin settings%2$s. %3$sRemind me in 7 days%4$s', 'btcpay-greenfield-for-woocommerce' ),
				'<a href="' . esc_url(admin_url('admin.php?page=wc-settings&tab=btcpay_settings')) . '">',
				'</a>',
				'<button class="btcpay-debug-dismiss">',
				'</button>'
			);

			Notice::addNotice('warning', $debugMessage, false, 'btcpay-debug-notice');
		}
	}

	/**
	 * Handles the AJAX callback to dismiss review notification.
	 */
	public function processAjaxNotification() {
		if ( ! check_ajax_referer( 'btcpaygf-notifications-nonce', 'nonce' ) ) {
			wp_die( 'Unauthorized!', '', [ 'response' => 401 ] );
		}

		// Only users who can manage options (administrators) may dismiss notices.
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( 'Unauthorized!', '', [ 'response' => 403 ] );
		}

		// Handle dismissal of the debug log reminder notice.
		if ( isset($_POST['notice']) && $_POST['notice'] === 'debug' ) {
			set_transient('btcpay_gf_debug_dismissed', true, DAY_IN_SECONDS * 7);
			wp_send_json_success();
		}

		$dismissForever = filter_var($_POST['dismiss_forever'], FILTER_VALIDATE_BOOL);

		if ($dismissForever) {
			update_option('btcpay_gf_review_dismissed_forever', true);
		} else {
			// Dismiss review notice for 30 days.
			set_transient('btcpay_gf_review_dismissed', true, DAY_IN_SECONDS * 30);
		}

		wp_send_json_success();
	}

	/**
	 * Displays the payment status on the thank you page.
	 */
	public static function orderStatusThankYouPage($order_id)
	{
		if (!$order = wc_get_order($order_id)) {
			return;
		}

		$title = _x('Payment Status', 'btcpay-greenfield-for-woocommerce');

		$orderData = $order->get_data();
		$status = $orderData['status'];

		switch ($status)
		{
			case 'on-hold':
				$statusDesc = _x('Waiting for payment settlement', 'btcpay-greenfield-for-woocommerce');
				break;
			case 'processing':
				$statusDesc = _x('Payment processing', 'btcpay-greenfield-for-woocommerce');
				break;
			case 'completed':
				$statusDesc = _x('Payment settled', 'btcpay-greenfield-for-woocommerce');
				break;
			case 'failed':
				$statusDesc = _x('Payment failed', 'btcpay-greenfield-for-woocommerce');
				break;
			default:
				$statusDesc = _x(ucfirst($status), 'btcpay-greenfield-for-woocommerce');
				break;
		}

		$checkoutLink = self::getCheckoutLink($order);

		echo "
		<section class='woocommerce-order-payment-status'>
		    <h2 class='woocommerce-order-payment-status-title'>{$title}</h2>
		    <p><strong>{$statusDesc}</strong></p>
		    {$checkoutLink}
		</section>
		";
	}

	/**
	 * Displays the BTCPay checkout link on the customer order details page (My Account).
	 */
	public static function orderDetailsCheckoutLink($order)
	{
		if (!$order instanceof \WC_Order) {
			return;
		}

		$payment_method = (string) $order->get_payment_method();
		if (strpos($payment_method, 'btcpaygf_') !== 0) {
			return;
		}

		$checkoutLink = self::getCheckoutLink($order);
		$refundLinks = self::getRefundLinks($order);

		if ($checkoutLink === '' && $refundLinks === '') {
			return;
		}

		$title = _x('Payment information', 'btcpay-greenfield-for-woocommerce');
		echo "
		<section class='woocommerce-order-payment-status'>
		    <h2 class='woocommerce-order-payment-status-title'>{$title}</h2>
		    {$checkoutLink}
		    {$refundLinks}
		</section>
		";
	}

	/**
	 * Returns the BTCPay checkout link HTML for unpaid orders.
	 */
	private static function getCheckoutLink(\WC_Order $order): string
	{
		$url = $order->get_meta('BTCPay_redirect');
		if (empty($url)) {
			return '';
		}

		$label = esc_html_x('BTCPay Invoice:', 'btcpay-greenfield-for-woocommerce');
		$escapedUrl = esc_url($url);
		return "<p>{$label} <a href='{$escapedUrl}' target='_blank' rel='noreferrer'>{$escapedUrl}</a></p>";
	}

	/**
	 * Returns refund link(s) HTML if the refund visibility setting is enabled.
	 */
	private static function getRefundLinks(\WC_Order $order): string
	{
		if (get_option('btcpay_gf_refund_note_visible') !== 'yes') {
			return '';
		}

		$refunds = $order->get_meta('BTCPay_refund', false);
		if (empty($refunds)) {
			return '';
		}

		$html = '';
		$label = esc_html_x('Refund:', 'btcpay-greenfield-for-woocommerce');
		foreach ($refunds as $refund) {
			$value = $refund->value;
			if (preg_match('/Link:\s*(.+)/i', $value, $matches)) {
				$url = esc_url(trim($matches[1]));
				if (!empty($url)) {
					$html .= "<p>{$label} <a href='{$url}' target='_blank' rel='noreferrer'>{$url}</a></p>";
				}
			}
		}

		return $html;
	}

	/**
	 * Register WooCommerce Blocks support.
	 */
	public static function blocksSupport() {
		if ( class_exists( '\Automattic\WooCommerce\Blocks\Payments\Integrations\AbstractPaymentMethodType' ) ) {
			add_action(
				'woocommerce_blocks_payment_method_type_registration',
				function( \Automattic\WooCommerce\Blocks\Payments\PaymentMethodRegistry $payment_method_registry ) {
					$payment_method_registry->register(new \BTCPayServer\WC\Blocks\DefaultGatewayBlocks());

					if (get_option('btcpay_gf_separate_gateways') === 'yes') {
						if ($separateGateways = \BTCPayServer\WC\Helper\GreenfieldApiHelper::supportedPaymentMethods()) {
							foreach ($separateGateways as $gw) {
								$gatewayId = 'btcpaygf_' . strtolower($gw['symbol']);
								$payment_method_registry->register(
									new \BTCPayServer\WC\Blocks\SeparateGatewayBlocks($gatewayId)
								);
							}
						}
					}
				}
			);
		}
	}

	/**
	 * Gets the main plugin loader instance.
	 *
	 * Ensures only one instance can be loaded.
	 */
	public static function instance(): \BTCPayServerWCPlugin {

		if ( null === self::$instance ) {
			self::$instance = new self();
		}

		return self::$instance;
	}
}

// Start everything up.
function init_btcpay_greenfield() {
	\BTCPayServerWCPlugin::instance();
}

/**
 * Bootstrap stuff on init.
 */
add_action('init', function() {
	// Adding textdomain and translation support.
	load_plugin_textdomain('btcpay-greenfield-for-woocommerce', false, dirname( plugin_basename( __FILE__ ) ) . '/languages/');
	// Setting up and handling custom endpoint for api key redirect from BTCPay Server.
	add_rewrite_endpoint('btcpay-settings-callback', EP_ROOT);
	// Flush rewrite rules only once after activation.
	if ( ! get_option('btcpaygf_permalinks_flushed') ) {
		flush_rewrite_rules(false);
		update_option('btcpaygf_permalinks_flushed', 1);
	}
});

// Action links on plugin overview.
add_filter( 'plugin_action_links_btcpay-greenfield-for-woocommerce/btcpay-greenfield-for-woocommerce.php', function ( $links ) {

	// Settings link.
	$settings_url = esc_url( add_query_arg(
		[
		'page' => 'wc-settings',
		'tab' => 'btcpay_settings'
		],
		get_admin_url() . 'admin.php'
	) );

	$settings_link = "<a href='$settings_url'>" . __( 'Settings', 'btcpay-greenfield-for-woocommerce' ) . '</a>';

	$logs_link = "<a target='_blank' href='" . Logger::getLogFileUrl() . "'>" . __('Debug log', 'btcpay-greenfield-for-woocommerce') . "</a>";

	$docs_link = "<a target='_blank' href='". esc_url('https://docs.btcpayserver.org/WooCommerce/') . "'>" . __('Docs', 'btcpay-greenfield-for-woocommerce') . "</a>";

	$support_link = "<a target='_blank' href='". esc_url('https://chat.btcpayserver.org/') . "'>" . __('Support Chat', 'btcpay-greenfield-for-woocommerce') . "</a>";

	array_unshift(
		$links,
		$settings_link,
		$logs_link,
		$docs_link,
		$support_link
	);

	return $links;
} );

// To be able to use the endpoint without appended url segments we need to do this.
add_filter('request', function($vars) {
	if (isset($vars['btcpay-settings-callback'])) {
		$vars['btcpay-settings-callback'] = true;
	}
	return $vars;
});

// Adding template redirect handling for btcpay-settings-callback.
add_action( 'template_redirect', function() {
	global $wp_query;

	// Only continue on a btcpay-settings-callback request.
	if (! isset( $wp_query->query_vars['btcpay-settings-callback'] ) ) {
		return;
	}

	$btcPaySettingsUrl = admin_url('admin.php?page=wc-settings&tab=btcpay_settings');
	$redirectToSettings = static function () use ($btcPaySettingsUrl): void {
		wp_safe_redirect($btcPaySettingsUrl);
		exit;
	};

	$apiKey = isset($_POST['apiKey']) && is_string($_POST['apiKey'])
		? sanitize_text_field(wp_unslash($_POST['apiKey']))
		: '';
	// Validate that an API key was submitted before consuming the one-time setup
	// state: an empty/invalid callback must not burn the state the legitimate
	// BTCPay callback is about to use (Warden 1knlk69).
	if ($apiKey === '') {
		Notice::addNotice('error', __('No API key received. Please start the setup wizard again.', 'btcpay-greenfield-for-woocommerce'));
		$redirectToSettings();
	}

	$state = isset($_GET['state']) && is_string($_GET['state'])
		? sanitize_text_field(wp_unslash($_GET['state']))
		: null;
	$storedUrl = GreenfieldApiHelper::consumeApiSetupState($state);
	if ($storedUrl === null) {
		$messageAbort = __('Invalid or expired API setup request. Please start the setup wizard again.', 'btcpay-greenfield-for-woocommerce');
		Logger::debug($messageAbort, true);
		Notice::addNotice('error', $messageAbort);
		$redirectToSettings();
	}

	// Only trust permissions and store scope returned by the server selected during setup.
	try {
		$apiClient = new \BTCPayServer\Client\ApiKey($storedUrl, $apiKey);
		$apiData = new GreenfieldApiAuthorization($apiClient->getCurrent()->getData());
	} catch (\Throwable $e) {
		$messageAbort = __('Could not verify the API key with BTCPay Server. Previous settings were kept. Please try again or use manual setup.', 'btcpay-greenfield-for-woocommerce');
		Logger::debug($messageAbort, true);
		Notice::addNotice('error', $messageAbort);
		$redirectToSettings();
	}

	if (!$apiData->hasSingleStore() || !$apiData->hasRequiredPermissions()) {
		Notice::addNotice('error', __('The API key must have the required permissions for exactly one store. Previous settings were kept.', 'btcpay-greenfield-for-woocommerce'));
		$redirectToSettings();
	}

	$storeId = $apiData->getStoreID();
	if (!GreenfieldApiWebhook::registerWebhook($storedUrl, $apiKey, $storeId)) {
		$messageWebhookError = __('Could not register a webhook on the store. Previous settings were kept. Please try again or use manual setup.', 'btcpay-greenfield-for-woocommerce');
		Notice::addNotice('error', $messageWebhookError);
		Logger::debug($messageWebhookError, true);
		$redirectToSettings();
	}

	update_option('btcpay_gf_api_key', $apiKey);
	update_option('btcpay_gf_store_id', $storeId);
	update_option('btcpay_gf_url', $storedUrl);
	update_option('btcpay_gf_connection_details', 'yes');
	Notice::addNotice('success', __('Successfully received api key and store id from BTCPay Server API. Please finish setup by saving this settings form.', 'btcpay-greenfield-for-woocommerce'));
	$redirectToSettings();
});

// Installation routine.
register_activation_hook( __FILE__, function() {
	update_option('btcpaygf_permalinks_flushed', 0);
	update_option( BTCPAYSERVER_VERSION_KEY, BTCPAYSERVER_VERSION );
});

// Initialize payment gateways and plugin.
add_filter( 'woocommerce_payment_gateways', [ 'BTCPayServerWCPlugin', 'initPaymentGateways' ] );
add_action( 'plugins_loaded', 'init_btcpay_greenfield', 0 );

// Mark support for HPOS / COT.
add_action( 'before_woocommerce_init', function() {
	if ( class_exists( \Automattic\WooCommerce\Utilities\FeaturesUtil::class ) ) {
		\Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility( 'custom_order_tables', __FILE__, true );
		\Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility( 'cart_checkout_blocks', __FILE__, true );
	}
} );

// Register WooCommerce Blocks integration.
add_action( 'woocommerce_blocks_loaded', [ 'BTCPayServerWCPlugin', 'blocksSupport' ] );

// Render BTCPay / Lightning icons in a dedicated column on the orders list.
function btcpaygf_render_order_list_icons( $order ): string {
	if ( ! $order instanceof \WC_Abstract_Order ) {
		return '';
	}

	$payment_method = (string) $order->get_payment_method();
	if ( strpos( $payment_method, 'btcpaygf_' ) !== 0 ) {
		return '';
	}

	$bitcoin_icon = '<img src="' . esc_url( BTCPAYSERVER_PLUGIN_URL . 'assets/images/bitcoin.svg' ) . '" alt="Bitcoin" title="Bitcoin" style="width:16px;height:16px;vertical-align:middle;" />';
	$btcpay_icon  = '<img src="' . esc_url( BTCPAYSERVER_PLUGIN_URL . 'assets/images/btcpay-logo.svg' ) . '" alt="BTCPay" title="BTCPay" style="width:16px;height:16px;vertical-align:middle;" />';

	$ln_paid  = $order->get_meta( 'BTCPay_BTC-LN_total_paid' );
	$btc_paid = $order->get_meta( 'BTCPay_BTC_total_amount' );
	$redirect = (string) $order->get_meta( 'BTCPay_redirect' );

	$invoice_link = '';
	if ( $redirect !== '' ) {
		$invoice_url  = str_replace( '/i/', '/invoices/', $redirect );
		$receipt_svg  = '<svg xmlns="http://www.w3.org/2000/svg" width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" style="vertical-align:middle;"><path d="M4 2v20l3-2 3 2 3-2 3 2 3-2 3 2V2l-3 2-3-2-3 2-3-2-3 2-3-2z"/><path d="M8 9h8"/><path d="M8 13h8"/><path d="M8 17h5"/></svg>';
		$invoice_link = ' <a href="' . esc_url( $invoice_url ) . '" target="_blank" rel="noopener noreferrer" title="' . esc_attr__( 'Open BTCPay invoice', 'btcpay-greenfield-for-woocommerce' ) . '" style="text-decoration:none;color:inherit;">' . $receipt_svg . '</a>';
	}

	if ( $ln_paid !== '' && (float) $ln_paid > 0 ) {
		return $btcpay_icon . ' ' . $bitcoin_icon . ' <span title="Lightning Network">⚡</span>' . $invoice_link;
	}

	if ( $btc_paid !== '' ) {
		return $btcpay_icon . ' ' . $bitcoin_icon . $invoice_link;
	}

	return $btcpay_icon . $invoice_link;
}

// Insert a column right after "status" on both HPOS and legacy screens.
function btcpaygf_insert_icon_column( array $columns ): array {
	$new = [];
	foreach ( $columns as $key => $label ) {
		$new[ $key ] = $label;
		if ( 'order_status' === $key || 'status' === $key ) {
			$new['btcpaygf_icons'] = __( 'BTCPay', 'btcpay-greenfield-for-woocommerce' );
		}
	}
	if ( ! isset( $new['btcpaygf_icons'] ) ) {
		$new['btcpaygf_icons'] = __( 'BTCPay', 'btcpay-greenfield-for-woocommerce' );
	}
	return $new;
}

// HPOS orders list.
add_filter( 'woocommerce_shop_order_list_table_columns', 'btcpaygf_insert_icon_column' );
add_action( 'woocommerce_shop_order_list_table_custom_column', function( $column, $order ) {
	if ( 'btcpaygf_icons' === $column ) {
		echo btcpaygf_render_order_list_icons( $order );
	}
}, 10, 2 );

// Legacy (post-based) orders list.
add_filter( 'manage_edit-shop_order_columns', 'btcpaygf_insert_icon_column' );
add_action( 'manage_shop_order_posts_custom_column', function( $column, $post_id ) {
	if ( 'btcpaygf_icons' !== $column ) {
		return;
	}
	$order = wc_get_order( $post_id );
	if ( $order ) {
		echo btcpaygf_render_order_list_icons( $order );
	}
}, 10, 2 );
