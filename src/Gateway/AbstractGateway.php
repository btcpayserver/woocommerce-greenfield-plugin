<?php

declare( strict_types=1 );

namespace BTCPayServer\WC\Gateway;

use BTCPayServer\Client\Invoice;
use BTCPayServer\Client\InvoiceCheckoutOptions;
use BTCPayServer\Client\PullPayment;
use BTCPayServer\Result\Invoice as InvoiceResult;
use BTCPayServer\Util\PreciseNumber;
use BTCPayServer\WC\Helper\GreenfieldApiHelper;
use BTCPayServer\WC\Helper\GreenfieldApiWebhook;
use BTCPayServer\WC\Helper\Logger;
use BTCPayServer\WC\Helper\OrderReturn;
use BTCPayServer\WC\Helper\OrderStates;

abstract class AbstractGateway extends \WC_Payment_Gateway {
	const ICON_MEDIA_OPTION = 'icon_media_id';
	const DEFAULT_DESCRIPTION = 'You will be redirected to BTCPay to complete your purchase.';
	private const MAX_WEBHOOK_BODY_BYTES = 262144;
	private const WEBHOOK_DELIVERY_LOCK_TTL = 300;

	// Results of claimWebhookDelivery(): the request owns the delivery, another
	// request owns it, or the claim could not be written (database error).
	protected const DELIVERY_CLAIM_ACQUIRED = 'acquired';
	protected const DELIVERY_CLAIM_BUSY = 'busy';
	protected const DELIVERY_CLAIM_ERROR = 'error';
	public $tokenType;
	public $primaryPaymentMethod;
	protected $apiHelper;
	protected $debug_php_version;
	protected $debug_plugin_version;

	public function __construct() {
		// General gateway setup.
		$this->icon              = $this->getIcon();
		$this->has_fields        = false;
		$this->order_button_text = __( 'Proceed to BTCPay', 'btcpay-greenfield-for-woocommerce' );

		// Load the settings.
		$this->init_form_fields();
		$this->init_settings();

		// Define user facing set variables.
		$this->title        = $this->getTitle();
		$this->description  = $this->getDescription();

		$this->apiHelper = new GreenfieldApiHelper();
		// Debugging & informational settings.
		$this->debug_php_version    = PHP_MAJOR_VERSION . '.' . PHP_MINOR_VERSION;
		$this->debug_plugin_version = BTCPAYSERVER_VERSION;

		// Actions.
		add_action('admin_enqueue_scripts', [$this, 'addAdminScripts']);
		add_action('wp_enqueue_scripts', [$this, 'addPublicScripts']);
		add_action('woocommerce_update_options_payment_gateways_' . $this->getId(), [$this, 'process_admin_options']);

		// Supported features.
		$this->supports = [
			'products',
			'refunds'
		];
	}

	/**
	 * Keep legacy custom checkout text while letting previously saved defaults inherit.
	 */
	public function init_settings() {
		parent::init_settings();

		if (!isset($this->settings['checkout_text_version'])) {
			if (
				!array_key_exists('use_default_description', $this->settings) &&
				($this->settings['description'] ?? '') === self::DEFAULT_DESCRIPTION
			) {
				// Older versions saved the built-in text even when it was not customized.
				$this->settings['description'] = '';
			}
			// Persisted on the next settings save, so explicitly entered stock text stays custom.
			$this->settings['checkout_text_version'] = 1;
		}
		// The text field alone now determines whether the default is overridden.
		unset($this->settings['use_default_description']);
	}

	/**
	 * Initialise Gateway Settings Form Fields
	 */
	public function init_form_fields() {
		$this->form_fields = [
			'enabled' => [
				'title'       => __( 'Enabled/Disabled', 'btcpay-greenfield-for-woocommerce' ),
				'type'        => 'checkbox',
				'label'       => __( 'Enable this payment gateway.', 'btcpay-greenfield-for-woocommerce' ),
				'default'     => 'no',
				'value'       => 'yes',
				'desc_tip'    => false,
			],
			'title'       => [
				'title'       => __( 'Title', 'btcpay-greenfield-for-woocommerce' ),
				'type'        => 'text',
				'description' => __( 'Controls the name of this payment method as displayed to the customer during checkout.', 'btcpay-greenfield-for-woocommerce' ),
				'default'     => $this->getTitle(),
				'desc_tip'    => true,
			],
			'description' => [
				'title'       => __( 'Custom checkout text', 'btcpay-greenfield-for-woocommerce' ),
				'type'        => 'textarea',
				'description' => __( 'Overrides the default checkout text from BTCPay settings. Leave empty to use the default.', 'btcpay-greenfield-for-woocommerce' ),
				'default'     => '',
				'desc_tip'    => false,
			],
			'icon_upload' => [
				'type'        => 'icon_upload',
			],
		];
	}

	/**
	 * @inheritDoc
	 */
	public function process_payment( $orderId ) {
		if ( ! $this->apiHelper->configured ) {
			Logger::debug( 'BTCPay Server API connection not configured, aborting. Please go to BTCPay Server settings and set it up.' );
			// todo: show error notice/make sure it fails
			throw new \Exception( __( "Can't process order. Please contact us if the problem persists.", 'btcpay-greenfield-for-woocommerce' ) );
		}

		// Load the order and check it.
		$order = new \WC_Order( $orderId );
		if ( $order->get_id() === 0 ) {
			$message = 'Could not load order id ' . $orderId . ', aborting.';
			Logger::debug( $message, true );
			throw new \Exception( $message );
		}

		if (isset($_POST['action'])) {
			$action = wc_clean( wp_unslash( $_POST['action'] ) );
			if ( $action === 'btcpaygf_modal_checkout' ) {
				Logger::debug( 'process_payment called via modal checkout.' );
			}
		}

		// Determine if modal checkout is enabled.
		$isModal = false;
		if ( get_option('btcpay_gf_modal_checkout') === 'yes' ) {
			$isModal = true;
		}

		// Check for existing invoice and redirect instead.
		if ( $this->validInvoiceExists( $orderId ) ) {
			$existingInvoiceId = $order->get_meta( 'BTCPay_id' );
			Logger::debug( 'Found existing BTCPay Server invoice and redirecting to it. Invoice id: ' . $existingInvoiceId );

			$response =  [
				'result' => 'success',
				'invoiceId' => $existingInvoiceId,
				'orderCompleteLink' => OrderReturn::withCurrentHost( $order->get_checkout_order_received_url() ),
				'redirect' => '',
			];

			if (!$isModal) {
				$response['redirect'] = $this->apiHelper->getInvoiceRedirectUrl( $existingInvoiceId );
			}

			return $response;
		}

		// Create an invoice.
		Logger::debug( 'Creating invoice on BTCPay Server' );
		if ( $invoice = $this->createInvoice( $order ) ) {

			// Todo: update order status and BTCPay meta data.

			Logger::debug( 'Invoice creation successful, redirecting user.' );

			$url = $invoice->getData()['checkoutLink'];
			// Todo: needs testing, support for .onion URLs, see https://github.com/btcpayserver/woocommerce-greenfield-plugin/issues/4
			/* if ( preg_match( "/^([a-zA-Z0-9][a-zA-Z0-9-]{1,61}[a-zA-Z0-9]\.)?[a-zA-Z0-9][a-zA-Z0-9-]{1,61}[a-zA-Z0-9]\.onion$/", $_SERVER['SERVER_NAME'] ) ){
				$url = str_replace($this->apiHelper->url, $_SERVER['SERVER_NAME'], $url);
			} */

			$response = [
				'result' => 'success',
				'invoiceId' => $invoice->getData()['id'],
				'orderCompleteLink' => OrderReturn::withCurrentHost( $order->get_checkout_order_received_url() ),
				'redirect' => '',
			];

			if (!$isModal) {
				$response['redirect'] = $url;
			}

			return $response;
		}
	}

	public function process_refund( $order_id, $amount = null, $reason = '' ) {
		// Check if the BTCPay Server version used supports refunds.
		if (!$this->apiHelper->serverSupportsRefunds()) {
			$errServer = 'Your BTCPay Server does not support refunds. Make sure to run a BTCPay Server v1.7.6 or newer.';
			Logger::debug($errServer);
			return new \WP_Error('1', $errServer);
		}

		// Check if the api key has support for refunds, abort if not.
		if (!$this->apiHelper->apiKeyHasRefundPermission()) {
			$errKeyInfo = 'Your current API key does not support refunds. You will need to create a new one with the required permission. See our upgrade guide https://docs.btcpayserver.org/WooCommerce/#create-a-new-api-key';
			Logger::debug(__METHOD__ . ' : The current api key does not support refunds.' );
			return new \WP_Error('1', $errKeyInfo);
		}

		// Abort if no amount.
		if (is_null($amount)) {
			$errAmount = __METHOD__ . ': refund amount is empty, aborting.';
			Logger::debug($errAmount);
			return new \WP_Error('1', $errAmount);
		}

		// Abort if the amount is not a positive number.
		if (!is_numeric($amount) || (float) $amount <= 0) {
			$errAmount = __METHOD__ . ': refund amount must be a number greater than zero, aborting.';
			Logger::debug($errAmount);
			return new \WP_Error('1', $errAmount);
		}

		$order = wc_get_order($order_id);

		// Defense-in-depth: make sure the refund does not exceed the refundable order total.
		// WC core already validates this in wc_create_refund() and the current refund is already
		// reflected in the refunded total when process_refund is called, so this should never trigger.
		if ((float) $order->get_total() - $order->get_total_refunded() < 0) {
			$errOverRefund = __METHOD__ . ': refund would exceed the refundable order total, aborting.';
			Logger::debug($errOverRefund);
			return new \WP_Error('1', $errOverRefund);
		}

		$refundAmount = PreciseNumber::parseString($amount);
		$currency = $order->get_currency();
		$originalCurrency = $order->get_currency();
		$orignalPaymentMethod = $order->get_payment_method();

		// Check if order has invoice id.
		if (!$invoiceId = $order->get_meta('BTCPay_id')) {
			$errNoBtcpayId = __METHOD__ . ': no BTCPay invoice id found, aborting.';
			Logger::debug($errNoBtcpayId);
			return new \WP_Error('1', $errNoBtcpayId);
		}

		// Create the payout on BTCPay Server.
		// Handle Sats-mode.
		if ($currency === 'SAT') {
			$currency = 'BTC';
			$amountBTC = bcdiv($refundAmount->__toString(), '100000000', 8);
			$refundAmount = PreciseNumber::parseString($amountBTC);
		}

		// Get payment methods.
		$paymentMethods = $this->getPaymentMethods();
		// Remove unsupported payment methods for refunds.
		// Normalize to underscore format before comparing to handle both BTC-LNURLPAY and BTC_LNURLPAY forms.
		$unsupportedPaymentMethods = ['BTC_LNURLPAY', 'BTC_LNURL', 'XMR_CHAIN'];
		$paymentMethods = array_values(array_filter($paymentMethods, function($pm) use ($unsupportedPaymentMethods) {
			return !in_array(str_replace('-', '_', $pm), $unsupportedPaymentMethods);
		}));

		// Refund name is limited for 50 chars, but we do not have description field available until php lib v3 is out.
		$refundName = __('Refund of order ', 'btcpay-greenfield-for-woocommerce') . $order->get_order_number() . '; ' . $reason;
		$refundName = substr($refundName, 0, 50);

		// Log for debugging.
		Logger::debug( 'Refund: Order payment method: ' . $orignalPaymentMethod );
		Logger::debug( 'Refund: Available payment methods: ' . print_r($paymentMethods, true) );

		// Create the payout.
		try {
			$client = new PullPayment( $this->apiHelper->url, $this->apiHelper->apiKey);
			// todo: add reason to description with upcoming php lib v3
			$pullPayment = $client->createPullPayment(
				$this->apiHelper->storeId,
				$refundName,
				$refundAmount,
				$currency,
				null,
				null,
				false, // use setting
				null,
				null,
				array_values($paymentMethods)
			);

			if (!empty($pullPayment)) {
				$refundMsg = "PullPayment ID: " . $pullPayment->getId() . "\n";
				$refundMsg .= "Link: " . $pullPayment->getViewLink() . "\n";
				$refundMsg .= "Amount: " . $amount . " " . $originalCurrency . "\n";
				$refundMsg .= "Reason: " . $reason;
				$successMsg = 'Successfully created refund: ' . $refundMsg;

				Logger::debug($successMsg);

				// Add public or private order note.
				if (get_option('btcpay_gf_refund_note_visible') === 'yes') {
					$order->add_order_note($successMsg, 1);
				} else {
					$order->add_order_note($successMsg);
				}

				// Use add_meta_data to allow for partial refunds.
				$order->add_meta_data('BTCPay_refund', $refundMsg, false);
				$order->save();
				return true;
			} else {
				$errEmptyPullPayment = 'Error creating pull payment. Make sure you have the correct api key permissions.';
				Logger::debug($errEmptyPullPayment, true);
				return new \WP_Error('1', $errEmptyPullPayment);
			}
		} catch (\Throwable $e) {
			$errException = 'Exception creating pull payment: ' . $e->getMessage();
			Logger::debug($errException,true);
			return new \WP_Error('1', $errException);
		}

		return new \WP_Error('1', 'Error processing the refund, please check logs.');
	}

	public function process_admin_options() {
		// Store media id.
		$iconFieldName = 'woocommerce_' . $this->getId() . '_' . self::ICON_MEDIA_OPTION;
		if ($mediaId = sanitize_key($_POST[$iconFieldName])) {
			if ($mediaId !== $this->get_option(self::ICON_MEDIA_OPTION)) {
				$this->update_option(self::ICON_MEDIA_OPTION, $mediaId);
			}
		} else {
			// Reset to empty otherwise.
			$this->update_option(self::ICON_MEDIA_OPTION, '');
		}
		return parent::process_admin_options();
	}

	/**
	 * Generate html for handling icon uploads with media manager.
	 *
	 * Note: `generate_$type_html()` is a pattern you can use from WooCommerce Settings API to render custom fields.
	 */
	public function generate_icon_upload_html() {
		$mediaId = $this->get_option(self::ICON_MEDIA_OPTION);
		$mediaSrc = '';
		if ($mediaId) {
			$mediaSrc = wp_get_attachment_image_src($mediaId)[0];
		}
		$iconFieldName = 'woocommerce_' . $this->getId() . '_' . self::ICON_MEDIA_OPTION;

		ob_start();
		?>
		<tr valign="top">
			<th scope="row" class="titledesc"><?php echo __('Gateway Icon:', 'btcpay-greenfield-for-woocommerce'); ?></th>
			<td class="forminp" id="btcpay_gf_icon">
				<div id="btcpay_gf_icon_container">
					<input class="btcpay-gf-icon-button" type="button"
						   name="woocommerce_btcpaygf_icon_upload_button"
						   value="<?php echo __('Upload or select icon', 'btcpay-greenfield-for-woocommerce'); ?>"
						   style="<?php echo $mediaId ? 'display:none;' : ''; ?>"
					/>
					<img class="btcpay-gf-icon-image" src="<?php echo esc_url($mediaSrc); ?>" style="<?php echo esc_attr($mediaId) ? '' : 'display:none;'; ?>" />
					<input class="btcpay-gf-icon-remove" type="button"
						   name="woocommerce_btcpaygf_icon_button_remove"
						   value="<?php echo __('Remove image', 'btcpay-greenfield-for-woocommerce'); ?>"
						   style="<?php echo $mediaId ? '' : 'display:none;'; ?>"
					/>
					<input class="input-text regular-input btcpay-gf-icon-value" type="hidden"
						   name="<?php echo esc_attr($iconFieldName); ?>"
						   id="<?php echo esc_attr($iconFieldName); ?>"
						   value="<?php echo esc_attr($mediaId); ?>"
					/>
				</div>
			</td>
		</tr>
        <?php
		return ob_get_clean();
	}

	public function getId(): string {
		return $this->id;
	}

	/**
	 * Get custom gateway icon, if any.
	 */
	public function getIcon(): string {
		$icon = null;
		if ($mediaId = $this->get_option(self::ICON_MEDIA_OPTION)) {
			if ($customIcon = wp_get_attachment_image_src($mediaId)[0]) {
				$icon = $customIcon;
			}
		}

		return $icon ?? BTCPAYSERVER_PLUGIN_URL . 'assets/images/btcpay-logo.png';
	}

	/**
	 * Add scripts.
	 */
	public function addAdminScripts($hook_suffix) {
		if ($hook_suffix === 'woocommerce_page_wc-settings') {
			wp_enqueue_media();
			wp_register_script(
				'btcpay_gf_abstract_gateway',
				BTCPAYSERVER_PLUGIN_URL . 'assets/js/backend/gatewayIconMedia.js',
				['jquery'],
				BTCPAYSERVER_VERSION
			);
			wp_enqueue_script('btcpay_gf_abstract_gateway');
			wp_localize_script(
				'btcpay_gf_abstract_gateway',
				'btcpaygfGatewayData',
				[
					'buttonText' => __('Use this image', 'btcpay-greenfield-for-woocommerce'),
					'titleText' => __('Insert image', 'btcpay-greenfield-for-woocommerce'),
				]
			);
		}
	}

	public function addPublicScripts() {
		// We only load the modal checkout scripts when enabled.
		if (get_option('btcpay_gf_modal_checkout') !== 'yes') {
			return;
		}

		if ($this->apiHelper->configured === false) {
			return;
		}

		// Load BTCPay modal JS.
		wp_enqueue_script( 'btcpay_gf_modal_js', $this->apiHelper->url . '/modal/btcpay.js', [], BTCPAYSERVER_VERSION );

		// Check if the checkout page uses the new woocommerce blocks.
		$isBlockCheckout = false;

		// 1. Try WooCommerce utility (handles block themes with DB-customized templates + page content).
		if ( class_exists( '\Automattic\WooCommerce\Blocks\Utils\CartCheckoutUtils' )
			&& method_exists( '\Automattic\WooCommerce\Blocks\Utils\CartCheckoutUtils', 'is_checkout_block_default' ) ) {
			$isBlockCheckout = \Automattic\WooCommerce\Blocks\Utils\CartCheckoutUtils::is_checkout_block_default();
		}

		// 2. Fallback: directly check the checkout page content for the block.
		if ( ! $isBlockCheckout ) {
			$checkoutPageId = wc_get_page_id( 'checkout' );
			$isBlockCheckout = $checkoutPageId && has_block( 'woocommerce/checkout', $checkoutPageId );
		}

		// 3. Block themes with WooCommerce Blocks always use block-based checkout via templates,
		//    even if the checkout page content doesn't contain the block directly and the
		//    template hasn't been customized (saved to DB). The WC utility misses this case.
		if ( ! $isBlockCheckout && function_exists( 'wp_is_block_theme' ) && wp_is_block_theme()
			&& class_exists( '\Automattic\WooCommerce\Blocks\Package' ) ) {
			$isBlockCheckout = true;
		}
		if ($isBlockCheckout) {
			$scriptName = 'btcpay_gf_modal_blocks_checkout';
			$scriptFile = BTCPAYSERVER_PLUGIN_URL . 'assets/js/frontend/blocksModalCheckout.js';
		} else {
			$scriptName = 'btcpay_gf_modal_checkout';
			$scriptFile = BTCPAYSERVER_PLUGIN_URL . 'assets/js/frontend/modalCheckout.js';
		}

		// Register modal script.
		$scriptDeps = [ 'jquery', 'wp-data' ];
		if ($isBlockCheckout) {
			$scriptDeps[] = 'wc-blocks-data-store';
		}
		wp_register_script(
			$scriptName,
			$scriptFile,
			$scriptDeps,
			BTCPAYSERVER_VERSION,
			true
		);

		// Pass object BTCPayWP to be available on the frontend.
		wp_localize_script( $scriptName, 'BTCPayWP', [
			'modalEnabled' => get_option( 'btcpay_gf_modal_checkout' ) === 'yes',
			'debugEnabled' => get_option( 'btcpay_gf_debug' ) === 'yes',
			'url' => admin_url( 'admin-ajax.php' ),
			'apiUrl' => $this->apiHelper->url,
			'apiNonce' => wp_create_nonce( 'btcpay-nonce' ),
			'isChangePaymentPage' => isset( $_GET['change_payment_method'] ) ? 'yes' : 'no',
			'isPayForOrderPage' => is_wc_endpoint_url( 'order-pay' ) ? 'yes' : 'no',
			'isAddPaymentMethodPage' => is_add_payment_method_page() ? 'yes' : 'no',
			'textInvoiceExpired' => _x( 'The invoice expired. Please try again, choose a different payment method or contact us if you paid but the payment did not confirm in time.', 'js', 'btcpay-greenfield-for-woocommerce' ),
			'textInvoiceInvalid' => _x( 'The invoice is invalid. Please try again, choose a different payment method or contact us if you paid but the payment did not confirm in time.', 'js', 'btcpay-greenfield-for-woocommerce' ),
			'textModalClosed' => _x( 'Payment aborted by you. Please try again or choose a different payment method.', 'js', 'btcpay-greenfield-for-woocommerce' ),
			'textProcessingError' => _x( 'Error processing checkout. Please try again or choose another payment option.', 'js', 'btcpay-greenfield-for-woocommerce' ),
			'textProcessingButton' => _x( 'Processing…', 'js', 'btcpay-greenfield-for-woocommerce' ),
		] );
		// Add the registered modal blocks script to frontend.
		wp_enqueue_script( $scriptName );
	}

	/**
	 * Process webhooks from BTCPay.
	 */
	public function processWebhook() {
		if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
			header('Allow: POST');
			wp_die('Method not allowed.', '', ['response' => 405]);
		}

		$contentLength = $_SERVER['CONTENT_LENGTH'] ?? null;
		if (is_string($contentLength) && ctype_digit($contentLength) && (int) $contentLength > self::MAX_WEBHOOK_BODY_BYTES) {
			wp_die('Webhook request body is too large.', '', ['response' => 413]);
		}
		// A missing or untrusted length must not turn into an unbounded allocation.
		// Read one overflow byte and never authenticate a truncated body.
		$rawPostData = file_get_contents('php://input', false, null, 0, self::MAX_WEBHOOK_BODY_BYTES + 1);
		if (is_string($rawPostData) && strlen($rawPostData) > self::MAX_WEBHOOK_BODY_BYTES) {
			wp_die('Webhook request body is too large.', '', ['response' => 413]);
		}

		if ($rawPostData) {
			// Validate webhook request.
			// Note: getallheaders() CamelCases all headers for PHP-FPM/Nginx but for others maybe not, so "BTCPay-Sig" may becomes "Btcpay-Sig".
			$headers = getallheaders();
			foreach ($headers as $key => $value) {
				if (strtolower($key) === 'btcpay-sig') {
					$signature = $value;
				}
			}

			if (!isset($signature) || !$this->apiHelper->validWebhookRequest($signature, $rawPostData)) {
				Logger::debug('Failed to validate signature of webhook request.');
				wp_die('Webhook request validation failed.', '', ['response' => 400]);
			}

			try {
				$postData = json_decode($rawPostData, false, 512, JSON_THROW_ON_ERROR);

				if (!isset($postData->invoiceId)) {
					Logger::debug('No BTCPay invoiceId provided, aborting.');
					wp_die('No BTCPay invoiceId provided, aborting.');
				}

				// Load the order by metadata field BTCPay_id. Superseded invoices are stored
				// as individual BTCPay_former_id rows, so deliveries for a replaced invoice
				// still resolve their order instead of being silently dropped. The lookups
				// use the same meta_key/meta_value primitive as before (reliable on both
				// legacy order storage and HPOS); exact matches, no serialized-array LIKE.
				$orders = wc_get_orders([
					'meta_key' => 'BTCPay_id',
					'meta_value' => $postData->invoiceId
				]);
				if (count($orders) === 0) {
					$orders = wc_get_orders([
						'meta_key' => 'BTCPay_former_id',
						'meta_value' => $postData->invoiceId
					]);
				}

				// Abort if no orders found.
				if (count($orders) === 0) {
					Logger::debug('Could not load order by BTCPay invoiceId: ' . $postData->invoiceId);
					// Note: we return status 200 here for wp_die() which seems counter intuative but needs to be done
					// to not clog up the BTCPay servers webhook processing queue until it is fixed there.
					wp_die('No order found for this invoiceId.', '', ['response' => 200]);
				}

				// Abort on multiple orders found.
				if (count($orders) > 1) {
					Logger::debug('Found multiple orders for invoiceId: ' . $postData->invoiceId);
					Logger::debug(print_r($orders, true));
					wp_die('Multiple orders found for this invoiceId, aborting.');
				}

				// Only continue if the order payment method contains string "btcpaygf_" to avoid processing other gateways.
				if (strpos($orders[0]->get_payment_method(), 'btcpaygf_') === false) {
					Logger::debug('Order payment method does not contain "btcpaygf_", aborting.');
					wp_send_json_success(); // return 200 OK to not mess up BTCPay queue
				}

				// A delivery for a superseded invoice only matters if money actually arrived
				// on it: lifecycle events of a replaced invoice (e.g. a later InvoiceExpired
				// for an invoice invalidated on re-checkout) must not move the order status,
				// but a late settlement still belongs to the order and completes it.
				if (
					$orders[0]->get_meta('BTCPay_id') !== $postData->invoiceId &&
					!in_array($postData->type ?? null, ['InvoiceSettled', 'InvoicePaymentSettled'], true)
				) {
					Logger::debug('Ignoring lifecycle event ' . ($postData->type ?? 'unknown') .
						' for superseded invoice ' . $postData->invoiceId . '.');
					wp_send_json_success(); // return 200 OK to not mess up BTCPay queue
				}

				// Idempotency: skip deliveries that were already processed. BTCPay keeps the
				// originalDeliveryId stable when redelivering an event, so this catches both
				// replayed requests and BTCPay's own (automatic) redeliveries.
				// Normalize defensively: only a non-empty string is a usable delivery ID.
				// With strict_types a truthy non-string (e.g. int) would throw a TypeError
				// in the helpers below and silently drop the event, while falsy junk
				// like '' or '0' would silently disable idempotency.
				$deliveryId = $postData->originalDeliveryId ?? $postData->deliveryId ?? null;
				if (!is_string($deliveryId) || $deliveryId === '') {
					$deliveryId = null;
				}
				if ($deliveryId && $this->isDeliveryProcessed($orders[0], $deliveryId)) {
					Logger::debug('Webhook delivery ' . $deliveryId . ' was already processed, skipping.');
					wp_send_json_success(); // return 200 OK to not mess up BTCPay queue
				}

				// Atomically claim the delivery before processing it. A concurrent duplicate
				// delivery (e.g. BTCPay's redelivery overlapping a still-running request)
				// loses the claim and must NOT get a 200: the in-flight request may still
				// fail, so a 503 keeps the delivery retryable (Warden 3bepur, review P1).
				// Only deliveries that are already fully processed are acknowledged with
				// 200 (checked above and again after acquiring the claim). The claim is
				// released when the request ends (shutdown), including wp_die()/fatal
				// exits, so failed deliveries remain retryable.
				if ($deliveryId) {
					$claimOrderId = (int) $orders[0]->get_id();
					$claimResult = $this->claimWebhookDelivery($claimOrderId, $deliveryId);
					if ($claimResult !== self::DELIVERY_CLAIM_ACQUIRED) {
						Logger::debug('Webhook delivery ' . $deliveryId . ' could not be claimed (' . $claimResult . '), asking BTCPay to retry.');
						wp_die('Webhook delivery could not be claimed, please retry.', '', ['response' => 503]);
					}
					register_shutdown_function(function () use ($claimOrderId, $deliveryId) {
						$this->releaseWebhookDeliveryClaim($claimOrderId, $deliveryId);
					});

					// Re-check idempotency after acquiring the claim: a concurrent request may
					// have finished processing this delivery between the check above and our
					// claim. Reload the order so its meta reflects that completed request
					// (review P1: the check-then-act gap between check and lock).
					$reloadedOrder = wc_get_order($claimOrderId);
					if ($reloadedOrder instanceof \WC_Order) {
						$orders[0] = $reloadedOrder;
					}
					if ($this->isDeliveryProcessed($orders[0], $deliveryId)) {
						Logger::debug('Webhook delivery ' . $deliveryId . ' was processed by another request, skipping.');
						wp_send_json_success(); // return 200 OK: delivery is fully processed
					}
				}

				$handled = $this->processOrderStatus($orders[0], $postData);

				// Remember the delivery so it won't be processed again. Only deliveries that
				// were fully handled are remembered, so deferred events can still be retried.
				if ($deliveryId && $handled) {
					$this->markDeliveryProcessed($orders[0], $deliveryId);
				}

			} catch (\Throwable $e) {
				Logger::debug('Webhook processing error: ' . $e->getMessage());
				Logger::debug(print_r($postData ?? null, true));

				// Unexpected errors must not be acknowledged with HTTP 200: BTCPay would treat
				// the delivery as done and never redeliver, silently dropping the event (e.g. a
				// settled invoice leaving the order unpaid). Answer 503 like the InvoiceSettled
				// verification path does; the delivery was not marked processed above, so a
				// redelivery reprocesses the event.
				wp_die('Webhook processing error.', '', ['response' => 503]);
			}
		} else {
			wp_die('Empty webhook request.', '', ['response' => 400]);
		}
	}

	/**
	 * Updates the order status according to the received webhook event.
	 *
	 * @return bool True if the event was fully handled and can be remembered as processed,
	 *              false if it was deferred (e.g. BTCPay invoice could not be verified yet)
	 *              and should be allowed to be retried.
	 */
	protected function processOrderStatus(\WC_Order $order, \stdClass $webhookData): bool {
		if (!in_array($webhookData->type, GreenfieldApiWebhook::WEBHOOK_EVENTS)) {
			Logger::debug('Webhook event received but ignored: ' . $webhookData->type);
			return true;
		}

		Logger::debug('Updating order status with webhook event received for processing: ' . $webhookData->type);
		// Get configured order states merged over the defaults per key, so a saved mapping
		// that is missing a key (e.g. stored by an older plugin version) can never produce
		// a null status that would fatal under strict_types and drop the event.
		$configuredOrderStates = (new OrderStates())->getDefaultOrderStateMappings();
		$savedOrderStates = get_option('btcpay_gf_order_states');
		if (is_array($savedOrderStates)) {
			$configuredOrderStates = array_merge($configuredOrderStates, $savedOrderStates);
		}

		// Order-status protection is configurable (btcpay_gf_protect_order_status, default
		// on): it guards the order status of orders that are in a paid status WITHOUT
		// BTCPay settlement evidence (set manually or paid via another gateway). Webhook
		// integrity is always enforced regardless: an order that BTCPay itself settled
		// (BTCPay_payment_settled marker) must never be moved by earlier lifecycle
		// events, and double-payment protection, the payment reference, amount
		// verification and replay protection are not affected by this option.
		$protectOrders = get_option('btcpay_gf_protect_order_status', 'yes') === 'yes';

		// Never let events describing earlier lifecycle stages move orders out of paid
		// statuses. This protects paid orders from webhook replays and out-of-order
		// deliveries (e.g. a settled order resting in 'processing' being cancelled by a
		// late InvoiceExpired).
		// Note: transitions from cancelled/failed need to stay possible (late payments after
		// expiration, see InvoicePaymentSettled below), so those are not guarded here.
		// A configured WooCommerce status alone is no proof of payment: if a merchant maps
		// both a pre-settlement event (e.g. "Processing") and a settled event to the same
		// status, that status also occurs on unpaid orders. Statuses mapped from
		// pre-settlement events are therefore excluded from the paid set, and a persisted
		// settlement marker (stored when this plugin completes the payment) acts as
		// additional evidence.
		$paidStatuses = ['processing', 'completed', 'refunded'];
		$earlyLifecycleStatuses = [];
		foreach ([OrderStates::NEW, OrderStates::PROCESSING, OrderStates::EXPIRED_PAID_PARTIAL] as $earlyState) {
			$mappedStatus = (string) $configuredOrderStates[$earlyState];
			if ($mappedStatus !== OrderStates::IGNORE) {
				$earlyLifecycleStatuses[] = str_replace('wc-', '', $mappedStatus);
			}
		}
		$settledMappedStatuses = [];
		foreach ([OrderStates::SETTLED, OrderStates::SETTLED_PAID_OVER, OrderStates::EXPIRED_PAID_LATE] as $paidState) {
			$mappedStatus = (string) $configuredOrderStates[$paidState];
			if ($mappedStatus !== OrderStates::IGNORE) {
				$settledMappedStatuses[] = str_replace('wc-', '', $mappedStatus);
			}
		}
		// Payment-proof set: statuses that count as "paid" for the money guard and
		// the repeat-settlement checks. A status alone is no proof of payment when a
		// pre-settlement event maps to it too, so overlapping statuses are excluded.
		$paidStatuses = array_values(array_unique(array_diff(
			array_merge(['processing', 'completed', 'refunded'], $settledMappedStatuses),
			$earlyLifecycleStatuses
		)));
		// Protected set for the configurable "Protect order status" option: with the
		// option enabled, the master guard semantics apply — processing/completed/
		// refunded and all configured settled statuses are protected even when one
		// of them also serves as an early-lifecycle mapping. The option exists to opt
		// out of exactly this protection (PR #65 workflow).
		$protectedStatuses = array_values(array_unique(array_merge(
			['processing', 'completed', 'refunded'],
			$settledMappedStatuses
		)));
		$orderPaymentWasSettled = (string) $order->get_meta('BTCPay_payment_settled') === '1';

		// Lifecycle events on paid orders:
		// - With BTCPay settlement evidence the order is protected unconditionally
		//   (stale/out-of-order events must not move it, non-configurable).
		// - Without evidence the status was set manually or by another gateway;
		//   protection then follows the "Protect order status" option. When
		//   disabled, lifecycle events may update the status per mapping (e.g. the
		//   documented workflow of mapping Processing to processing and letting
		//   InvoiceExpired/Invalid cancel unconfirmed orders, see PR #65).
		if (
			in_array($webhookData->type, ['InvoiceReceivedPayment', 'InvoiceProcessing', 'InvoiceExpired', 'InvoiceInvalid'], true) &&
			($orderPaymentWasSettled || ($protectOrders && $order->has_status($protectedStatuses)))
		) {
			$note = sprintf(
				/* translators: %s: BTCPay webhook event type. */
				__('Webhook (%s) received from BTCPay, but the order is already paid (processing, completed, refunded or a configured settled status), skipping to update order status. Please manually check if everything is alright.', 'btcpay-greenfield-for-woocommerce'),
				$webhookData->type
			);
			$order->add_order_note($note);
			return true;
		}

		// Money-arriving events on an already-paid order must not overwrite the
		// recorded payment reference or complete the order twice. A settlement of a
		// DIFFERENT invoice (or an order paid without a recorded reference) is
		// documented as a probable double payment for manual reconciliation.
		// A repeat settlement of the SAME recorded invoice falls through: the regular
		// settlement path is idempotent for already-processed steps and finishes any
		// remaining ones (e.g. payment_complete() after a paid-late registration, or
		// status/payment-data updates after a mid-processing failure). Replays of an
		// identical delivery are caught by the delivery idempotency before this point.
		if (
			in_array($webhookData->type, ['InvoiceSettled', 'InvoicePaymentSettled'], true) &&
			($order->has_status($paidStatuses) || $orderPaymentWasSettled)
		) {
			$paidInvoiceId = (string) $order->get_meta('BTCPay_paid_invoice_id');
			if ($paidInvoiceId !== $webhookData->invoiceId) {
				if ($paidInvoiceId !== '') {
					$order->add_order_note(
						sprintf(
							/* translators: 1: BTCPay invoice ID, 2: Invoice ID of the recorded payment. */
							__('Payment for BTCPay invoice %1$s received, but the order was already paid with invoice %2$s. This looks like a double payment: please verify and refund or adjust manually. The payment reference was not changed.', 'btcpay-greenfield-for-woocommerce'),
							$webhookData->invoiceId,
							$paidInvoiceId
						)
					);
				} else {
					$order->add_order_note(
						sprintf(
							/* translators: %s: BTCPay invoice ID. */
							__('Payment for BTCPay invoice %s received, but the order is already paid. This looks like a double payment: please verify and refund or adjust manually. The payment reference was not changed.', 'btcpay-greenfield-for-woocommerce'),
							$webhookData->invoiceId
						)
					);
				}
				Logger::debug('Order ' . $order->get_id() . ' is already paid; settlement of invoice ' . $webhookData->invoiceId . ' documented without state changes.');
				return true;
			}
		}

		switch ($webhookData->type) {
			case 'InvoiceReceivedPayment':
				if (!empty($webhookData->afterExpiration)) {
					$this->updateWCOrderStatus($order, $configuredOrderStates[OrderStates::EXPIRED_PAID_PARTIAL]);
					$order->add_order_note(__('Invoice (partial) payment incoming (unconfirmed) after invoice was already expired.', 'btcpay-greenfield-for-woocommerce'));
				} else {
					// No need to change order status here, only leave a note.
					$order->add_order_note(__('Invoice (partial) payment incoming (unconfirmed). Waiting for settlement.', 'btcpay-greenfield-for-woocommerce'));
				}

				// Store payment data (exchange rate, address).
				$this->updateWCOrderPayments($order);

				break;
			case 'InvoicePaymentSettled':
				// We can't use $webhookData->afterExpiration here as there is a bug affecting all version prior to
				// BTCPay Server v1.7.0.0, see https://github.com/btcpayserver/btcpayserver/issues/
				// Therefore we check if the invoice is in expired or expired paid partial status, instead.
				// A settlement on a SUPERSEDED invoice must be checked regardless of the
				// order status: after a re-checkout the order is back in pending/on-hold,
				// but a late (full) payment of the old invoice still belongs to the order.
				$orderStatus = $order->get_status();
				$orderIsExpiredMapped =
					$orderStatus === str_replace('wc-', '', $configuredOrderStates[OrderStates::EXPIRED]) ||
					$orderStatus === str_replace('wc-', '', $configuredOrderStates[OrderStates::EXPIRED_PAID_PARTIAL]);
				$invoiceIsSuperseded = $webhookData->invoiceId !== (string) $order->get_meta('BTCPay_id');

				if ($orderIsExpiredMapped || $invoiceIsSuperseded) {
					// Fetch the invoice directly: the paid amount check and the settlement
					// check need the same invoice data, and an API failure must defer the
					// decision (503) instead of misclassifying the order.
					try {
						$paidLateInvoice = (new Invoice($this->apiHelper->url, $this->apiHelper->apiKey))
							->getInvoice($this->apiHelper->storeId, $webhookData->invoiceId);
						$invoiceFullyPaid = $paidLateInvoice->isSettled();
					} catch (\Throwable $e) {
						Logger::debug(
							'Could not verify paid-late BTCPay invoice ' . $webhookData->invoiceId . ': ' . $e->getMessage()
						);
						$order->add_order_note(
							sprintf(
								/* translators: %s: BTCPay invoice ID. */
								__('InvoicePaymentSettled webhook received, but BTCPay invoice %s could not be verified to check the paid amount. The order status was not updated. Please retry the webhook or check the invoice manually.', 'btcpay-greenfield-for-woocommerce'),
								$webhookData->invoiceId
							)
						);
						wp_die('Could not verify the invoice payment.', '', ['response' => 503]);
					}

					// The paid amount must cover the current order; a cheaper stale or
					// superseded invoice must not move the order into a paid status.
					if (!$this->invoiceAmountMatchesOrder($order, $paidLateInvoice->getData(), $webhookData->invoiceId)) {
						$order->add_order_note(
							sprintf(
								/* translators: %s: BTCPay invoice ID. */
								__('InvoicePaymentSettled webhook received, but the BTCPay invoice %s does not match the current order total or currency (the order may have been changed after the invoice was created). The order status was not updated. Please check the invoice manually.', 'btcpay-greenfield-for-woocommerce'),
								$webhookData->invoiceId
							)
						);
						Logger::debug('Paid-late invoice ' . $webhookData->invoiceId . ' does not match the current order total/currency.');
						return false;
					}

					if ($invoiceFullyPaid) {
						// Only a full settlement may change the invoice reference. A partial
						// payment on a superseded invoice must not invalidate the current
						// replacement invoice (it can still receive the remaining amount).
						$this->adoptPaidInvoice($order, $webhookData->invoiceId, $paidLateInvoice->getData());

						Logger::debug('Invoice fully paid.');
						if ($order->has_status($paidStatuses)) {
							// Already paid (e.g. a redelivery after manual completion): never
							// downgrade the status via the paid-late mapping.
							$order->add_order_note(
								sprintf(
									/* translators: %s: BTCPay invoice ID. */
									__('BTCPay invoice %s settled fully, but the order is already paid. The order status was not changed.', 'btcpay-greenfield-for-woocommerce'),
									$webhookData->invoiceId
								)
							);
						} else {
							// Persist the settlement evidence for the paid-order guard and the
							// immutable payment reference for double-payment detection.
							$order->update_meta_data('BTCPay_payment_settled', '1');
							$this->rememberPaidInvoice($order, $webhookData->invoiceId);
							$order->save();
							$this->updateWCOrderStatus($order, $configuredOrderStates[OrderStates::EXPIRED_PAID_LATE]);
							$order->add_order_note(__('Invoice fully settled after invoice was already expired. Needs manual checking.', 'btcpay-greenfield-for-woocommerce'));
							//$order->payment_complete();
						}
					} elseif ($orderIsExpiredMapped && !$order->has_status($paidStatuses)) {
						Logger::debug('Invoice NOT fully paid.');
						$this->updateWCOrderStatus($order, $configuredOrderStates[OrderStates::EXPIRED_PAID_PARTIAL]);
						$order->add_order_note(__('(Partial) payment settled but invoice not settled yet (could be more transactions incoming). Needs manual checking.', 'btcpay-greenfield-for-woocommerce'));
					} elseif ($orderIsExpiredMapped) {
						$order->add_order_note(__('(Partial) payment settled but invoice not settled yet. The order is already paid, so the status was not changed.', 'btcpay-greenfield-for-woocommerce'));
					} else {
						// Partial payment on a superseded invoice while a replacement is
						// active: the replacement stays payable, only document the money
						// that arrived on the old invoice.
						$order->add_order_note(
							sprintf(
								/* translators: %s: BTCPay invoice ID. */
								__('A (partial) payment settled on superseded BTCPay invoice %s, but the invoice is not fully settled yet. The current invoice of this order remains payable. Please check the payment manually.', 'btcpay-greenfield-for-woocommerce'),
								$webhookData->invoiceId
							)
						);
					}
				} else {
					// No need to change order status here, only leave a note.
					$order->add_order_note(__('Invoice (partial) payment settled.', 'btcpay-greenfield-for-woocommerce'));
				}

				// Store payment data (exchange rate, address).
				$this->updateWCOrderPayments($order);

				break;
			case 'InvoiceProcessing': // The invoice is paid in full.
				$this->updateWCOrderStatus($order, $configuredOrderStates[OrderStates::PROCESSING]);
				if (isset($webhookData->overPaid) && $webhookData->overPaid) {
					$order->add_order_note(__('Invoice payment received fully with overpayment, waiting for settlement.', 'btcpay-greenfield-for-woocommerce'));
				} else {
					$order->add_order_note(__('Invoice payment received fully, waiting for settlement.', 'btcpay-greenfield-for-woocommerce'));
				}
				break;
			case 'InvoiceInvalid':
				$this->updateWCOrderStatus($order, $configuredOrderStates[OrderStates::INVALID]);
				if (!empty($webhookData->manuallyMarked)) {
					$order->add_order_note(__('Invoice manually marked invalid.', 'btcpay-greenfield-for-woocommerce'));
				} else {
					$order->add_order_note(__('Invoice became invalid.', 'btcpay-greenfield-for-woocommerce'));
				}
				break;
			case 'InvoiceExpired':
				if (!empty($webhookData->partiallyPaid)) {
					$this->updateWCOrderStatus($order, $configuredOrderStates[OrderStates::EXPIRED_PAID_PARTIAL]);
					$order->add_order_note(__('Invoice expired but was paid partially, please check.', 'btcpay-greenfield-for-woocommerce'));
				} else {
					$this->updateWCOrderStatus($order, $configuredOrderStates[OrderStates::EXPIRED]);
					$order->add_order_note(__('Invoice expired.', 'btcpay-greenfield-for-woocommerce'));
				}
				break;
			case 'InvoiceSettled':
				try {
					$client = new Invoice($this->apiHelper->url, $this->apiHelper->apiKey);
					$invoice = $client->getInvoice($this->apiHelper->storeId, $webhookData->invoiceId);
					$invoiceStatus = $invoice->getStatus();
					$invoiceAdditionalStatus = $invoice->getData()['additionalStatus'] ?? null;
				} catch (\Throwable $e) {
					Logger::debug(
						'Could not verify settled BTCPay invoice ' . $webhookData->invoiceId . ': ' . $e->getMessage()
					);
					$order->add_order_note(
						sprintf(
							/* translators: %s: BTCPay invoice ID. */
							__('InvoiceSettled webhook received, but BTCPay invoice %s could not be verified. The order was not marked as paid. Please retry the webhook or check the invoice manually.', 'btcpay-greenfield-for-woocommerce'),
							$webhookData->invoiceId
						)
					);
					// Request redelivery only on verification errors. Unmatched orders and
					// verified, non-settled invoices must still receive HTTP 200.
					wp_die('Could not verify the settled invoice.', '', ['response' => 503]);
				}

				// PaidOver is an additional invoice status. Marked is a settlement explicitly
				// confirmed by a merchant in BTCPay; older invoices may have no additional
				// status at all. Still reject PaidLate and unconcluded settlement states.
				// Do not use InvoiceResult::isSettled() here because the client also treats PaidLate as settled.
				$allowedAdditionalStatuses = [
					'None',
					InvoiceResult::ADDITIONAL_STATUS_PAID_OVER,
					InvoiceResult::ADDITIONAL_STATUS_MARKED,
				];
				$invoiceIsOverpaid = $invoiceAdditionalStatus === InvoiceResult::ADDITIONAL_STATUS_PAID_OVER;

				if (
					$invoiceStatus !== InvoiceResult::STATUS_SETTLED ||
					($invoiceAdditionalStatus !== null && !in_array($invoiceAdditionalStatus, $allowedAdditionalStatuses, true))
				) {
					$additionalStatusForLog = $invoiceAdditionalStatus ?? 'Unknown';
					Logger::debug(
						'InvoiceSettled webhook ignored for invoice ' . $webhookData->invoiceId .
						' because the API returned status ' . $invoiceStatus .
						' and additional status ' . $additionalStatusForLog . '.'
					);
					$order->add_order_note(
						sprintf(
							/* translators: 1: BTCPay invoice ID, 2: Invoice status, 3: Additional invoice status. */
							__('InvoiceSettled webhook received, but BTCPay invoice %1$s has status %2$s (%3$s). The order was not marked as paid. Please check the invoice manually.', 'btcpay-greenfield-for-woocommerce'),
							$webhookData->invoiceId,
							$invoiceStatus,
							$additionalStatusForLog
						)
					);
					return false;
				}

				// Defense-in-depth: the settled invoice must still match the order total and
				// currency. If the order total was changed after the invoice was created,
				// the order must not be completed by paying the stale invoice.
				if (!$this->invoiceAmountMatchesOrder($order, $invoice->getData(), $webhookData->invoiceId)) {
					Logger::debug(
						'Settled invoice ' . $webhookData->invoiceId . ' does not match the current order total/currency, not completing the order.'
					);
					$order->add_order_note(
						sprintf(
							/* translators: %s: BTCPay invoice ID. */
							__('InvoiceSettled webhook received, but the settled BTCPay invoice %s does not match the current order total or currency (the order may have been changed after the invoice was created). The order was not marked as paid. Please check the invoice manually.', 'btcpay-greenfield-for-woocommerce'),
							$webhookData->invoiceId
						)
					);
					return false;
				}

				// If the settlement arrived on a superseded invoice, make it the order's
				// active invoice again so payment data and refunds reference the invoice
				// that actually carries the funds, and invalidate the still-payable one.
				$this->adoptPaidInvoice($order, $webhookData->invoiceId, $invoice->getData());

				if ($order->has_status($paidStatuses)) {
					// A repeat settlement of the recorded invoice on an already-paid order
					// must not downgrade the status (payment_complete() would re-fire the
					// payment hooks and can move completed/refunded orders back to
					// processing) or re-run the configured settled mapping.
					$order->add_order_note(
						sprintf(
							/* translators: %s: BTCPay invoice ID. */
							__('Settlement of BTCPay invoice %s received, but the order is already paid. The order status was not changed.', 'btcpay-greenfield-for-woocommerce'),
							$webhookData->invoiceId
						)
					);
					Logger::debug('Order ' . $order->get_id() . ' is already paid; repeat settlement of invoice ' . $webhookData->invoiceId . ' did not change the order.');
				} else {
					$order->payment_complete();
					// Persist the settlement evidence for the paid-order guard and the
					// immutable payment reference for double-payment detection.
					$order->update_meta_data('BTCPay_payment_settled', '1');
					$this->rememberPaidInvoice($order, $webhookData->invoiceId);
					$order->save();
					if ($invoiceIsOverpaid) {
						$order->add_order_note(__('Invoice payment settled but was overpaid.', 'btcpay-greenfield-for-woocommerce'));
						$this->updateWCOrderStatus($order, $configuredOrderStates[OrderStates::SETTLED_PAID_OVER]);
					} else {
						$order->add_order_note(__('Invoice payment settled.', 'btcpay-greenfield-for-woocommerce'));
						$this->updateWCOrderStatus($order, $configuredOrderStates[OrderStates::SETTLED]);
					}
				}

				// Store payment data (exchange rate, address).
				$this->updateWCOrderPayments($order);
				break;
		}

		return true;
	}

	/**
	 * Checks if a webhook delivery was already processed for this order.
	 */
	protected function isDeliveryProcessed(\WC_Order $order, string $deliveryId): bool {
		$processed = $order->get_meta('BTCPay_processed_deliveries');
		return is_array($processed) && in_array($deliveryId, $processed, true);
	}

	/**
	 * Remembers a processed webhook delivery on the order, so redeliveries and replays of
	 * the same event are skipped. The list is bounded, oldest entries are dropped first.
	 */
	protected function markDeliveryProcessed(\WC_Order $order, string $deliveryId): void {
		$processed = $order->get_meta('BTCPay_processed_deliveries');
		if (!is_array($processed)) {
			$processed = [];
		}

		$processed[] = $deliveryId;
		if (count($processed) > 20) {
			$processed = array_slice($processed, -20);
		}

		$order->update_meta_data('BTCPay_processed_deliveries', $processed);
		$order->save();
	}

	/**
	 * Atomically claims a webhook delivery for processing. Uses an INSERT IGNORE lock
	 * row in the options table (the same pattern as WP_Upgrader::create_lock()): the
	 * unique option_name is the compare-and-swap, so only one concurrent request can
	 * own a given delivery. A claim older than WEBHOOK_DELIVERY_LOCK_TTL seconds is
	 * considered abandoned (crashed request) and is taken over once.
	 *
	 * @return string One of DELIVERY_CLAIM_ACQUIRED, DELIVERY_CLAIM_BUSY (another
	 *                request owns the delivery) or DELIVERY_CLAIM_ERROR (database
	 *                error — the caller must not acknowledge the delivery).
	 */
	protected function claimWebhookDelivery(int $orderId, string $deliveryId): string {
		global $wpdb;

		if (!is_object($wpdb) || empty($wpdb->options)) {
			// No WordPress database layer available (e.g. unit-test harness).
			return self::DELIVERY_CLAIM_ACQUIRED;
		}

		$lockName = $this->getWebhookDeliveryLockName($orderId, $deliveryId);
		$insertSql = "INSERT IGNORE INTO {$wpdb->options} (option_name, option_value, autoload) VALUES (%s, %s, 'off')";

		$inserted = $wpdb->query($wpdb->prepare($insertSql, $lockName, (string) time()));
		if ($inserted === false) {
			return self::DELIVERY_CLAIM_ERROR;
		}
		if ($inserted > 0) {
			return self::DELIVERY_CLAIM_ACQUIRED;
		}

		// A claim exists. Take it over only when it is stale.
		$claimedAt = $wpdb->get_var($wpdb->prepare("SELECT option_value FROM {$wpdb->options} WHERE option_name = %s", $lockName));
		if ($claimedAt === null) {
			if (!empty($wpdb->last_error)) {
				return self::DELIVERY_CLAIM_ERROR;
			}
			// The row disappeared between INSERT IGNORE and SELECT (the owner just
			// released it): try to claim again once.
			$inserted = $wpdb->query($wpdb->prepare($insertSql, $lockName, (string) time()));
			if ($inserted === false) {
				return self::DELIVERY_CLAIM_ERROR;
			}
			return $inserted > 0 ? self::DELIVERY_CLAIM_ACQUIRED : self::DELIVERY_CLAIM_BUSY;
		}
		if ((int) $claimedAt > time() - self::WEBHOOK_DELIVERY_LOCK_TTL) {
			return self::DELIVERY_CLAIM_BUSY;
		}

		$deleted = $wpdb->query(
			$wpdb->prepare(
				"DELETE FROM {$wpdb->options} WHERE option_name = %s AND option_value = %s",
				$lockName,
				(string) $claimedAt
			)
		);
		if ($deleted === false) {
			return self::DELIVERY_CLAIM_ERROR;
		}
		if (!$deleted) {
			return self::DELIVERY_CLAIM_BUSY;
		}

		$inserted = $wpdb->query($wpdb->prepare($insertSql, $lockName, (string) time()));
		if ($inserted === false) {
			return self::DELIVERY_CLAIM_ERROR;
		}

		return $inserted > 0 ? self::DELIVERY_CLAIM_ACQUIRED : self::DELIVERY_CLAIM_BUSY;
	}

	/**
	 * Releases the webhook delivery claim acquired by claimWebhookDelivery().
	 */
	protected function releaseWebhookDeliveryClaim(int $orderId, string $deliveryId): void {
		global $wpdb;

		if (!is_object($wpdb) || empty($wpdb->options)) {
			return;
		}

		$wpdb->delete(
			$wpdb->options,
			['option_name' => $this->getWebhookDeliveryLockName($orderId, $deliveryId)],
			['%s']
		);
	}

	/**
	 * Options-table row name used as the delivery claim for this order + delivery.
	 */
	protected function getWebhookDeliveryLockName(int $orderId, string $deliveryId): string {
		return 'btcpay_gf_whdl_' . hash('sha256', $orderId . '|' . $deliveryId);
	}

	/**
	 * Checks if the order has already a BTCPay invoice set and checks if it is still
	 * valid to avoid creating multiple invoices for the same order on BTCPay Server end.
	 *
	 * @param int $orderId
	 *
	 * @return mixed Returns false if no valid invoice found or the invoice id.
	 */
	protected function validInvoiceExists( int $orderId ): bool {
		// Check order metadata for BTCPay_id.
		$order = wc_get_order($orderId);
		if ( $invoiceId = $order->get_meta( 'BTCPay_id' ) ) {
			// Validate the order status on BTCPay server.
			$client = new Invoice( $this->apiHelper->url, $this->apiHelper->apiKey );
			try {
				Logger::debug( 'Trying to fetch existing invoice from BTCPay Server.' );
				$invoice = $client->getInvoice( $this->apiHelper->storeId, $invoiceId );
				$invalidStates = [ 'Expired', 'Invalid' ];
				if ( in_array( $invoice->getData()['status'], $invalidStates ) ) {
					return false;
				} else {
					// The invoice must still match the order total and currency: if the order was
					// changed after the invoice was created, the stale invoice must not be reused.
					if ( ! $this->invoiceAmountMatchesOrder( $order, $invoice->getData(), $invoiceId ) ) {
						Logger::debug( 'Existing invoice ' . $invoiceId . ' does not match the current order, invalidating it.' );
						if ( ! $this->markInvoiceInvalid( $invoiceId ) ) {
							$order->add_order_note(
								sprintf(
									/* translators: %s: BTCPay invoice ID. */
									__( 'The BTCPay invoice %s no longer matches the current order total (the order may have been changed after the invoice was created), but it could not be invalidated automatically and is still payable. Please check it manually to avoid double payments.', 'btcpay-greenfield-for-woocommerce' ),
									$invoiceId
								)
							);
							// Do not create a second payable invoice next to a still-valid one;
							// abort checkout so the invalidation can be retried.
							throw new \Exception(
								__( 'We could not invalidate your previous BTCPay invoice. Please try again or contact us if the problem persists.', 'btcpay-greenfield-for-woocommerce' )
							);
						}
						$order->add_order_note( __( 'The BTCPay invoice amount no longer matches the current order total (the order may have been changed after the invoice was created). The old invoice was invalidated and a new one will be created.', 'btcpay-greenfield-for-woocommerce' ) );
						return false;
					}

					// Check also if the payment methods match, only needed if separate payment methods enabled.
					if (get_option('btcpay_gf_separate_gateways') === 'yes') {
						$pmInvoice = $invoice->getData()['checkout']['paymentMethods'];
						$pmInvoice = str_replace('-', '_', $pmInvoice);
						sort($pmInvoice);
						$pm = array_map(function($p) { return str_replace('-', '_', $p); }, $this->getPaymentMethods());
						sort($pm);
						Logger::debug( 'validInvoiceExists: pmInvoice: ' . print_r($pmInvoice, true) . ' pm: ' . print_r($pm, true) . ' match: ' . ($pm === $pmInvoice ? 'yes' : 'no') );
						if ($pm === $pmInvoice) {
							return true;
						}
						// Mark existing invoice as invalid.
						$order = wc_get_order($orderId);
						$order->add_order_note(__('BTCPay invoice manually set to invalid because customer went back to checkout and changed payment gateway.', 'btcpay-greenfield-for-woocommerce'));
						if (!$this->markInvoiceInvalid($invoiceId)) {
							// The old invoice is still payable: do not create a second one
							// next to it, abort checkout so the invalidation can be retried.
							throw new \Exception(
								__( 'We could not invalidate your previous BTCPay invoice. Please try again or contact us if the problem persists.', 'btcpay-greenfield-for-woocommerce' )
							);
						}
						return false;
					}
					return true;
				}
			} catch ( \Throwable $e ) {
				Logger::debug( $e->getMessage() );

				// Do not fall through to invoice creation: silently creating a second
				// payable invoice would orphan the first one (its webhook can no longer
				// resolve the order, so a payment on it would be lost). Abort checkout so
				// the customer can retry instead.
				throw new \Exception(
					__( 'We could not verify your existing BTCPay invoice. Please try again or contact us if the problem persists.', 'btcpay-greenfield-for-woocommerce' )
				);
			}
		}

		return false;
	}

	/**
	 * Checks whether a BTCPay invoice's amount and currency are valid for this order.
	 *
	 * Every invoice created by this plugin version gets a creation-time snapshot
	 * (updateOrderMetadata) stored per invoice id, so verification works for the
	 * active invoice AND superseded ones: the settled/checked invoice must exactly
	 * match the amount and currency that was created for this order (numerically,
	 * via bccomp), and the order must be unchanged since (same total or item
	 * quantity). This needs no gateway context in the webhook (promotion token
	 * types and Sats-Mode are captured in the snapshot) and is immune to BTCPay's
	 * server-side rounding of the invoice price.
	 *
	 * Orders created before the snapshot existed are verified against what the
	 * order currently requires: a payment on a replaced invoice may only act on
	 * the order if it covers the current order total.
	 */
	protected function invoiceAmountMatchesOrder( \WC_Order $order, array $invoiceData, string $forInvoiceId ): bool {
		$invoiceAmount = isset($invoiceData['amount']) && (is_string($invoiceData['amount']) || is_numeric($invoiceData['amount']))
			? (string) $invoiceData['amount']
			: '';
		$invoiceCurrency = isset($invoiceData['currency']) && is_string($invoiceData['currency'])
			? strtoupper($invoiceData['currency'])
			: '';

		// The API client library requires ext-bcmath; without it amounts cannot be
		// compared safely. Refuse to match rather than falling back to floats
		// (a float tolerance can accept differences of several Satoshis).
		if ($invoiceAmount === '' || $invoiceCurrency === '' || !function_exists('bccomp')) {
			Logger::debug('Invoice amount verification is impossible (missing data or bcmath), refusing to match.');
			return false;
		}

		// Creation-time snapshot of this exact invoice (active and superseded).
		$snapshot = $this->getInvoiceSnapshot($order, $forInvoiceId);
		if ($snapshot !== null) {
			[$snapshotAmount, $snapshotCurrency, $snapshotBasis] = $snapshot;
			if (bccomp($snapshotAmount, $invoiceAmount, 12) !== 0 || strtoupper($snapshotCurrency) !== $invoiceCurrency) {
				Logger::debug('Invoice ' . $forInvoiceId . ' does not match the invoice created for this order.');
				return false;
			}
			if ($this->orderBasisChanged($order, $snapshotBasis)) {
				Logger::debug('Order ' . $order->get_id() . ' was changed after the invoice was created.');
				return false;
			}
			return true;
		}

		if ($forInvoiceId === (string) $order->get_meta('BTCPay_id')) {
			$storedAmount = (string) $order->get_meta('BTCPay_invoice_amount');
			$storedCurrency = (string) $order->get_meta('BTCPay_invoice_currency');
			$storedBasis = (string) $order->get_meta('BTCPay_amount_basis');

			if ($storedAmount !== '' && $storedCurrency !== '') {
				if (bccomp($storedAmount, $invoiceAmount, 12) !== 0 || strtoupper($storedCurrency) !== $invoiceCurrency) {
					Logger::debug('Invoice ' . $forInvoiceId . ' does not match the invoice created for this order.');
					return false;
				}
				if ($this->orderBasisChanged($order, $storedBasis !== '' ? $storedBasis : null)) {
					Logger::debug('Order ' . $order->get_id() . ' was changed after the invoice was created.');
					return false;
				}
				return true;
			}
			// No snapshot (order created before this version): fall through to the
			// current-order comparison below.
		}

		// Fallback: verify against what the order currently requires.
		$basis = $this->getInvoiceAmountBasis($order);
		$amountsMatch = bccomp($basis['amount'], $invoiceAmount, 12) === 0;

		// Promo token basis currencies cannot always be recomputed in the webhook
		// context (the event is handled by the default gateway); the amount (item
		// quantity) is the actual payment basis there.
		$currenciesMatch = $basis['currency'] === '' || strtoupper($basis['currency']) === $invoiceCurrency;

		return $amountsMatch && $currenciesMatch;
	}

	/**
	 * Creation-time snapshot for one invoice: [amount, currency, basis string],
	 * or null when this invoice has none (orders created before snapshots existed).
	 */
	protected function getInvoiceSnapshot( \WC_Order $order, string $invoiceId ): ?array {
		if ($invoiceId === '') {
			return null;
		}
		$raw = $order->get_meta('BTCPay_snapshot_' . $invoiceId);
		if (!is_string($raw) || $raw === '') {
			return null;
		}
		$parts = explode('|', $raw, 3);
		if (count($parts) !== 3) {
			return null;
		}
		[$amount, $currency, $basis] = $parts;
		if ($amount === '' || !is_numeric($amount) || $currency === '') {
			return null;
		}
		return [$amount, $currency, $basis];
	}

	/**
	 * The order-derived amount basis a BTCPay invoice is created for: the order total
	 * (converted to BTC for Sats-Mode at creation time) or, for "promotion" token
	 * types, one token per item quantity.
	 */
	protected function getInvoiceAmountBasis( \WC_Order $order ): array {
		// Resolve the gateway that created the invoice (the customer's payment method),
		// not just the gateway handling the webhook. This preserves the promotion token
		// behavior for older orders that do not have a creation snapshot.
		$orderGateway = $this->getOrderGateway($order);
		if ($orderGateway->getTokenType() === 'promotion') {
			return [
				'measure' => 'quantity',
				'amount' => (string) $orderGateway->getOrderTotalItemsQuantity($order),
				'currency' => strtoupper((string) ($orderGateway->primaryPaymentMethod ?? '')),
			];
		}

		if ($order->get_currency() === 'SAT') {
			return [
				'measure' => 'total',
				// Sats-Mode invoices are created as BTC with the total divided by
				// 100000000; using the same conversion also for the fallback keeps
				// verification consistent with createInvoice().
				'amount' => bcdiv((string) $order->get_total(), '100000000', 8),
				'currency' => 'BTC',
			];
		}

		return [
			'measure' => 'total',
			'amount' => (string) $order->get_total(),
			'currency' => strtoupper((string) $order->get_currency()),
		];
	}

	/**
	 * Returns the gateway instance used by an order, falling back to the current
	 * instance when gateways cannot be resolved in lightweight test contexts.
	 */
	protected function getOrderGateway( \WC_Order $order ): AbstractGateway {
		$paymentMethod = (string) $order->get_payment_method();
		if ($paymentMethod !== '' && function_exists('WC')) {
			try {
				$gateways = WC()->payment_gateways->payment_gateways();
				$orderGateway = $gateways[$paymentMethod] ?? null;
				if ($orderGateway instanceof AbstractGateway) {
					return $orderGateway;
				}
			} catch (\Throwable $e) {
				Logger::debug('Could not resolve gateway from order payment method: ' . $e->getMessage());
			}
		}

		return $this;
	}

	/**
	 * Whether the order's amount basis has changed since the given snapshot basis
	 * was stored. Uses only order data (total/currency or item quantity) so it works
	 * in webhook context regardless of which gateway instance handles the event.
	 * Amounts are compared numerically (bccomp), so different decimal representations
	 * of the same value (e.g. '100' vs '100.00') do not count as a change.
	 */
	protected function orderBasisChanged( \WC_Order $order, ?string $snapshotBasis = null ): bool {
		if ($snapshotBasis === null) {
			$snapshotBasis = (string) $order->get_meta('BTCPay_amount_basis');
		}
		if ($snapshotBasis === '') {
			// No snapshot basis stored: cannot confirm the order is unchanged.
			return true;
		}
		$parts = explode(':', $snapshotBasis, 3) + ['', '', ''];
		[$measure, $value, $currency] = $parts;
		if ($measure === 'quantity') {
			return self::amountsDiffer((string) $this->getOrderTotalItemsQuantity($order), $value);
		}
		$basis = $this->getInvoiceAmountBasis($order);
		return self::amountsDiffer($basis['amount'], $value) || $basis['currency'] !== $currency;
	}

	/**
	 * Numeric decimal comparison for money amounts, falling back to a plain string
	 * comparison for non-numeric values (e.g. corrupted snapshots).
	 */
	private static function amountsDiffer(string $a, string $b): bool {
		if (is_numeric($a) && is_numeric($b) && function_exists('bccomp')) {
			return bccomp($a, $b, 12) !== 0;
		}
		return $a !== $b;
	}

	/**
	 * If money arrived on a superseded invoice, make that invoice the order's active
	 * invoice again: payment data and refunds then reference the invoice that actually
	 * carries the funds, and the still-payable replacement invoice gets invalidated so
	 * it cannot be paid a second time.
	 *
	 * The order's payment reference (BTCPay_paid_invoice_id) is never overwritten:
	 * once a payment was recorded for the order, settlements of other invoices are
	 * documented as double payments by the callers instead.
	 */
	protected function adoptPaidInvoice( \WC_Order $order, string $invoiceId, array $invoiceData ): void {
		$paidInvoiceId = (string) $order->get_meta('BTCPay_paid_invoice_id');
		if ($paidInvoiceId !== '' && $paidInvoiceId !== $invoiceId) {
			Logger::debug('Order ' . $order->get_id() . ' was already paid with invoice ' . $paidInvoiceId . ', not adopting invoice ' . $invoiceId . '.');
			return;
		}

		$currentInvoiceId = (string) $order->get_meta('BTCPay_id');
		if ($currentInvoiceId === '' || $currentInvoiceId === $invoiceId) {
			return;
		}

		Logger::debug('Payment arrived on superseded invoice ' . $invoiceId . ', making it the active order invoice again.');
		$this->rememberFormerInvoiceId($order, $currentInvoiceId);
		$order->update_meta_data('BTCPay_id', $invoiceId);
		$order->update_meta_data('BTCPay_invoice_amount', isset($invoiceData['amount']) && (is_string($invoiceData['amount']) || is_numeric($invoiceData['amount'])) ? (string) $invoiceData['amount'] : '');
		$order->update_meta_data('BTCPay_invoice_currency', isset($invoiceData['currency']) && is_string($invoiceData['currency']) ? strtoupper($invoiceData['currency']) : '');
		// Keep the adopted invoice's creation-time basis so later verifications compare
		// against the right values (BTCPay-rounded, Sats-Mode, promotion quantity).
		// Without a snapshot (pre-snapshot invoice) the recomputed current basis is the
		// best available approximation.
		$adoptedSnapshot = $this->getInvoiceSnapshot($order, $invoiceId);
		if ($adoptedSnapshot !== null) {
			$order->update_meta_data('BTCPay_amount_basis', $adoptedSnapshot[2]);
		} else {
			$basis = $this->getInvoiceAmountBasis($order);
			$order->update_meta_data('BTCPay_amount_basis', $basis['measure'] . ':' . $basis['amount'] . ':' . $basis['currency']);
		}
		if (!$this->markInvoiceInvalid($currentInvoiceId)) {
			$order->add_order_note(
				sprintf(
					/* translators: %s: BTCPay invoice ID. */
					__('Payment was made on a superseded BTCPay invoice. The current invoice %s could not be invalidated automatically and is still payable. Please check it manually to avoid double payments.', 'btcpay-greenfield-for-woocommerce'),
					$currentInvoiceId
				)
			);
		}
		$order->save();
	}

	/**
	 * Records which invoice actually paid the order, exactly once. Later settlements
	 * of other invoices must never overwrite this reference (double payments are
	 * documented instead so they can be reconciled manually).
	 */
	protected function rememberPaidInvoice( \WC_Order $order, string $invoiceId ): void {
		$existing = (string) $order->get_meta('BTCPay_paid_invoice_id');
		if ($existing !== '') {
			return;
		}
		$order->update_meta_data('BTCPay_paid_invoice_id', $invoiceId);
	}

	/**
	 * Stores a superseded invoice id as an individual BTCPay_former_id meta row so
	 * webhook deliveries for it can still resolve the order via an exact match
	 * (works on both legacy order storage and HPOS). The history is kept without a
	 * cap: payment references must never be dropped, and invoice ids are tiny.
	 */
	protected function rememberFormerInvoiceId( \WC_Order $order, string $invoiceId ): void {
		// get_meta() returns only the first row by default; ask for all rows to
		// deduplicate the actual history.
		$existing = $order->get_meta('BTCPay_former_id', false);
		$rows = [];
		foreach ((array) $existing as $row) {
			// On legacy storage and HPOS the non-single form contains
			// WC_Meta_Data objects; unwrap values without mixing objects
			// into the strict string comparison below.
			if (is_object($row) && isset($row->value)) {
				$row = $row->value;
			}
			if (is_string($row) && $row !== '') {
				$rows[] = $row;
			}
		}
		if (in_array($invoiceId, $rows, true)) {
			return;
		}

		$order->add_meta_data('BTCPay_former_id', $invoiceId, false);
	}

	/**
	 * Marks a BTCPay invoice as invalid on the server. Returns whether the API call
	 * succeeded so callers can avoid creating a replacement invoice next to one that
	 * is still payable.
	 */
	public function markInvoiceInvalid($invoiceId): bool {
		Logger::debug( 'Marking invoice as invalid: ' . $invoiceId);
		try {
			$client = new Invoice( $this->apiHelper->url, $this->apiHelper->apiKey );
			$client->markInvoiceStatus($this->apiHelper->storeId, $invoiceId, 'Invalid');
			return true;
		} catch (\Throwable $e) {
			Logger::debug('Error marking invoice invalid: ' . $e->getMessage());
			return false;
		}
	}

	/**
	 * Update WC order status (if a valid mapping is set).
	 */
	public function updateWCOrderStatus(\WC_Order $order, string $status): void {
		if ($status !== OrderStates::IGNORE) {
			Logger::debug('Updating order status from ' . $order->get_status() . ' to ' . $status);
			$order->update_status($status);
		}
	}

	public function updateWCOrderPayments(\WC_Order $order): void {
		// Load payment data from API.
		try {
			$client = new Invoice( $this->apiHelper->url, $this->apiHelper->apiKey );
			$allPaymentData = $client->getPaymentMethods($this->apiHelper->storeId, $order->get_meta('BTCPay_id'));

			foreach ($allPaymentData as $payment) {
				// Only continue if the payment method has payments made.
				if ((float) $payment->getPaymentMethodPaid() > 0.0) {
					$paymentMethodName = $payment->getPaymentMethod();
					// Update order meta data with payment methods and transactions.
					$order->update_meta_data( "BTCPay_{$paymentMethodName}_total_paid", $payment->getTotalPaid() ?? '' );
					$order->update_meta_data( "BTCPay_{$paymentMethodName}_total_amount", $payment->getAmount() ?? '' );
					$order->update_meta_data( "BTCPay_{$paymentMethodName}_total_due", $payment->getDue() ?? '' );
					$order->update_meta_data( "BTCPay_{$paymentMethodName}_total_fee", $payment->getNetworkFee() ?? '' );
					$order->update_meta_data( "BTCPay_{$paymentMethodName}_rate", $payment->getRate() ?? '' );
					if ((float) $payment->getRate() > 0.0) {
						$formattedRate = number_format((float) $payment->getRate(), wc_get_price_decimals(), wc_get_price_decimal_separator(), wc_get_price_thousand_separator());
						$order->update_meta_data( "BTCPay_{$paymentMethodName}_rateFormatted", $formattedRate );
					}

					// For each actual payment make a separate entry to make sense of it.
					foreach ($payment->getPayments() as $index => $trx) {
						$order->update_meta_data( "BTCPay_{$paymentMethodName}_{$index}_id", $trx->getTransactionId() ?? '' );
						$order->update_meta_data( "BTCPay_{$paymentMethodName}_{$index}_timestamp", $trx->getReceivedTimestamp() ?? '' );
						$order->update_meta_data( "BTCPay_{$paymentMethodName}_{$index}_destination", $trx->getDestination() ?? '' );
						$order->update_meta_data( "BTCPay_{$paymentMethodName}_{$index}_amount", $trx->getValue() ?? '' );
						$order->update_meta_data( "BTCPay_{$paymentMethodName}_{$index}_status", $trx->getStatus() ?? '' );
						$order->update_meta_data( "BTCPay_{$paymentMethodName}_{$index}_networkFee", $trx->getFee() ?? '' );
					}

					// Save the order.
					$order->save();
				}
			}
		} catch (\Throwable $e) {
			Logger::debug( 'Error processing payment data for invoice: ' . $order->get_meta('BTCPay_id') . ' and order ID: ' . $order->get_id() );
			Logger::debug($e->getMessage());
		}
	}

	/**
	 * Create an invoice on BTCPay Server.
	 */
	public function createInvoice( \WC_Order $order ): ?\BTCPayServer\Result\Invoice {
		// In case some plugins customizing the order number we need to pass that along, defaults to internal ID.
		$orderNumber = $order->get_order_number();
		Logger::debug( 'Got order number: ' . $orderNumber . ' and order ID: ' . $order->get_id() );

		// BTCPay checkout status is public, so never add customer data or order access credentials here.
		$metadata = [];

		// Set included tax amount.
		$metadata['taxIncluded'] = $order->get_cart_tax();

		// Non-secret operational metadata.
		$metadata['posData'] = $this->preparePosMetadata( $order );

		// Add orderUrl to make order id clickable and leading to the order edit page.
		$metadata['orderUrl'] = $order->get_edit_order_url();

		// Checkout options.
		$checkoutOptions = new InvoiceCheckoutOptions();
		$redirectUrl     = OrderReturn::createUrl( $order );
		$checkoutOptions->setRedirectURL( $redirectUrl );
		Logger::debug( 'Set a temporary WooCommerce return URL for the BTCPay invoice.' );

		// Transaction speed.
		$transactionSpeed   = get_option( 'btcpay_gf_transaction_speed', 'default' );
		$allowedSpeedValues = [
			$checkoutOptions::SPEED_HIGH,
			$checkoutOptions::SPEED_MEDIUM,
			$checkoutOptions::SPEED_LOWMEDIUM,
			$checkoutOptions::SPEED_LOW
		];
		if ( $transactionSpeed !== 'default' && in_array($transactionSpeed, $allowedSpeedValues)) {
			$checkoutOptions->setSpeedPolicy( $transactionSpeed );
		} else {
			Logger::debug('Did not set transaction speed setting, using BTCPay Server store config instead. Invalid value given: ' . $transactionSpeed);
		}

		// Payment methods.
		if ($paymentMethods = $this->getPaymentMethods()) {
			$checkoutOptions->setPaymentMethods($paymentMethods);
		}

		// Handle payment methods of type "promotion".
		// Promotion type set 1 token per each quantity.
		if ($this->getTokenType() === 'promotion') {
			$currency = $this->primaryPaymentMethod ?? null;
			$totalItemsQuantity = $this->getOrderTotalItemsQuantity($order);

			// Abort if the total item quantity is not positive, we can't create an invoice otherwise.
			if ($totalItemsQuantity <= 0) {
				$message = __METHOD__ . ': total item quantity of the order is not greater than zero, aborting invoice creation.';
				Logger::debug($message, true);
				throw new \Exception( __( "Can't process order. Please contact us if the problem persists.", 'btcpay-greenfield-for-woocommerce' ) );
			}

			$amount = PreciseNumber::parseInt( $totalItemsQuantity );
		} else { // Defaults.
			$currency = $order->get_currency();

			// Abort if the order total is not positive, we can't create an invoice otherwise.
			if ((float) $order->get_total() <= 0) {
				$message = __METHOD__ . ': order total is not greater than zero, aborting invoice creation.';
				Logger::debug($message, true);
				throw new \Exception( __( "Can't process order. Please contact us if the problem persists.", 'btcpay-greenfield-for-woocommerce' ) );
			}

			$amount = PreciseNumber::parseString( $order->get_total() ); // unlike method signature suggests, it returns string.
		}

		// Handle Sats-mode.
		// Because BTCPay does not understand SAT as a currency we need to change to BTC and adjust the amount.
		if ($currency === 'SAT') {
			$currency = 'BTC';
			$amountBTC = bcdiv($amount->__toString(), '100000000', 8);
			$amount = PreciseNumber::parseString($amountBTC);
		}

		// Compute the order's amount basis BEFORE the API request: the snapshot must
		// describe what the invoice was created for. Re-computing it after the request
		// (which can take seconds) would let a concurrent order change store a basis
		// that no longer belongs to the created invoice.
		$basis = $this->getInvoiceAmountBasis( $order );

		// Create the invoice on BTCPay Server.
		$client = new Invoice( $this->apiHelper->url, $this->apiHelper->apiKey );
		try {
			$invoice = $client->createInvoice(
				$this->apiHelper->storeId,
				$currency,
				$amount,
				$orderNumber,
				null, // this is null here as we handle it in the metadata.
				$metadata,
				$checkoutOptions
			);

			$this->updateOrderMetadata( $order->get_id(), $invoice, $basis );

			return $invoice;

		} catch ( \Throwable $e ) {
			Logger::debug( $e->getMessage(), true );
			// todo: should we throw exception here to make sure there is an visible error on the page and not silently failing?
		}

		return null;
	}

	/**
	 * Maps POS metadata.
	 */
	protected function preparePosMetadata( $order ): string {
		$posData = [
			'WooCommerce' => [
				'Order ID'       => $order->get_id(),
				'Order Number'   => $order->get_order_number(),
				'Order URL'      => $order->get_edit_order_url(),
				'Plugin Version' => constant( 'BTCPAYSERVER_VERSION' )
			]
		];

		return json_encode( $posData, JSON_THROW_ON_ERROR );
	}

	/**
	 * References WC order metadata with BTCPay invoice data.
	 *
	 * @param array|null $amountBasis Amount basis computed before the invoice creation
	 *                                request (createInvoice); re-computed only as a
	 *                                fallback for external callers.
	 */
	protected function updateOrderMetadata( int $orderId, \BTCPayServer\Result\Invoice $invoice, ?array $amountBasis = null ) {
		// Store relevant BTCPay invoice data.
		$order = wc_get_order($orderId);
		$invoiceData = $invoice->getData();

		// Remember superseded invoice ids as individual rows, so webhooks for a
		// replaced invoice still resolve this order instead of being dropped.
		$newInvoiceId = $invoiceData['id'];
		$previousInvoiceId = $order->get_meta( 'BTCPay_id' );
		if ($previousInvoiceId && $previousInvoiceId !== $newInvoiceId) {
			$this->rememberFormerInvoiceId( $order, $previousInvoiceId );
		}

		// Snapshot the created invoice's amount/currency and the order's amount basis
		// (total/currency or item quantity). Later webhook verification compares
		// against this snapshot, which is independent of the gateway instance handling
		// the webhook (promotion token types, Sats-Mode) and immune to BTCPay's
		// server-side rounding of the invoice price.
		$snapshotAmount = isset($invoiceData['amount']) && (is_string($invoiceData['amount']) || is_numeric($invoiceData['amount'])) ? (string) $invoiceData['amount'] : '';
		$snapshotCurrency = isset($invoiceData['currency']) && is_string($invoiceData['currency']) ? strtoupper($invoiceData['currency']) : '';
		$order->update_meta_data( 'BTCPay_invoice_amount', $snapshotAmount );
		$order->update_meta_data( 'BTCPay_invoice_currency', $snapshotCurrency );
		if ($amountBasis === null) {
			$amountBasis = $this->getInvoiceAmountBasis( $order );
		}
		$basisString = $amountBasis['measure'] . ':' . $amountBasis['amount'] . ':' . $amountBasis['currency'];
		$order->update_meta_data( 'BTCPay_amount_basis', $basisString );

		// Per-invoice snapshot: verification for ANY invoice of this order — including
		// superseded ones — can use the exact values captured at creation time, instead
		// of falling back to a raw comparison against the live order total (which breaks
		// on BTCPay's server-side rounding).
		$order->update_meta_data( 'BTCPay_snapshot_' . $newInvoiceId, $snapshotAmount . '|' . $snapshotCurrency . '|' . $basisString );

		$order->update_meta_data( 'BTCPay_redirect', $invoiceData['checkoutLink'] );
		$order->update_meta_data( 'BTCPay_id', $newInvoiceId );
		$order->save();
	}

	/**
	 * Return the total quantity of the whole order for all line items.
	 */
	public function getOrderTotalItemsQuantity(\WC_Order $order): int {
		$total = 0;
		foreach ($order->get_items() as $item ) {
			$total += $item->get_quantity();
		}

		return $total;
	}

	/**
	 * Get customer visible gateway title.
	 */
	public function getTitle(): string {
		return $this->get_option('title', 'BTCPay (Bitcoin, Lightning Network, ...)');
	}

	/**
	 * Get customer-facing checkout text, falling back to the global default when empty.
	 */
	public function getDescription(): string {
		$description = (string) $this->get_option('description', '');
		if (trim($description) !== '') {
			return $description;
		}

		return (string) get_option(
			'btcpay_gf_default_description',
			_x('You will be redirected to BTCPay to complete your purchase.', 'global_settings', 'btcpay-greenfield-for-woocommerce')
		);
	}

	/**
	 * Get type of BTCPay payment method/token as configured. Can be payment or promotion.
	 */
	public function getTokenType(): string {
		return $this->get_option('token_type', 'payment');
	}

	/**
	 * Get allowed BTCPay payment methods (needed for limiting invoices to specific payment methods).
	 */
	abstract public function getPaymentMethods(): array;
}
