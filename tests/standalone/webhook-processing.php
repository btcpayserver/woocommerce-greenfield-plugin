<?php

declare(strict_types=1);

// Replace only the request input/headers; exercise the real webhook handler and signature check.
namespace BTCPayServer\WC\Gateway {
	function file_get_contents(...$args) {
		\WebhookProcessingState::$inputReads++;
		\WebhookProcessingState::$inputReadArguments = $args;
		if (count($args) >= 5) {
			return substr(\WebhookProcessingState::$payload, 0, $args[4]);
		}
		return \WebhookProcessingState::$payload;
	}
	function getallheaders() {
		\WebhookProcessingState::$headerReads++;
		if (\WebhookProcessingState::$signatureMode === 'missing') {
			return [];
		}
		if (\WebhookProcessingState::$signatureMode === 'bad') {
			return ['Btcpay-Sig' => 'sha256=' . str_repeat('0', 64)];
		}
		return ['Btcpay-Sig' => 'sha256=' . hash_hmac('sha256', \WebhookProcessingState::$payload, \WebhookProcessingState::SECRET)];
	}
	function header($value) { \WebhookProcessingState::$responseHeaders[] = $value; }
	function wc_get_order($id) {
		return \WebhookProcessingState::$wcGetOrder ?? \WebhookProcessingState::$order;
	}
}

namespace {
	require __DIR__ . '/bootstrap.php';

	use BTCPayServer\Http\CurlClient;
	use BTCPayServer\WC\Gateway\AbstractGateway;
	use BTCPayServer\WC\Helper\GreenfieldApiHelper;

	class WebhookProcessingState {
		const SECRET = 'J3qpYr5MkuZ8tNb2Af6HxV9sDc4L';
		public static string $payload;
		public static array $orders = [];
		public static WC_Order $order;
		public static string $signatureMode = 'valid';
		public static int $inputReads = 0;
	public static array $inputReadArguments = [];
		public static int $headerReads = 0;
		public static int $orderLookups = 0;
		public static array $responseHeaders = [];
		public static ?WC_Order $wcGetOrder = null;
		}

	class WC_Payment_Gateway {
		// Declared on WooCommerce's real base class in production.
		public $id = null;
	}
	class WC_Order {
		public string $status = 'on-hold';
		public string $paymentMethod = 'btcpaygf_default';
		public array $meta = ['BTCPay_id' => 'invoice-a'];
		public string $total = '100.00';
		public string $currency = 'USD';
		public array $items = [];
		public array $notes = [];
		public int $completions = 0;
		public function get_payment_method() { return $this->paymentMethod; }
		public function get_status() { return $this->status; }
		public function has_status($statuses) { return in_array($this->status, (array) $statuses, true); }
		public function add_order_note($note) { $this->notes[] = $note; }
		public function get_id() { return 42; }
		public function get_meta($key, $single = true) {
			$value = $this->meta[$key] ?? '';
			if (!$single) {
				if ($value === '' || $value === null) {
					return [];
				}
				// Non-single meta values are WC_Meta_Data-like row objects, as on
				// WooCommerce's actual storage implementations.
				$rows = is_array($value) ? $value : [$value];
				return array_map(static fn($row) => (object) ['value' => $row], $rows);
			}
			// The former-invoice IDs are scalar values in repeated rows. Return the
			// first one when asked for a single value, just like WooCommerce.
			if ($key === 'BTCPay_former_id' && is_array($value)) {
				return $value[0] ?? '';
			}
			// Other meta entries (e.g. processed deliveries) are a serialized array
			// stored as the value of one row and must remain an array.
			return $value;
		}
		public function update_meta_data($key, $value) { $this->meta[$key] = $value; }
		// Emulate WooCommerce meta rows: BTCPay_former_id is appended as separate rows.
		public function add_meta_data($key, $value, $unique = true) {
			if ($key === 'BTCPay_former_id' && !$unique) {
				$rows = $this->meta[$key] ?? '';
				$rows = is_array($rows) ? $rows : (is_string($rows) && $rows !== '' ? [$rows] : []);
				$rows[] = $value;
				$this->meta[$key] = count($rows) === 1 ? $rows[0] : $rows;
			} else {
				$this->meta[$key] = $value;
			}
		}
		public function delete_meta_data($key) { unset($this->meta[$key]); }
		public function save() {}
		public function get_total() { return $this->total; }
		public function get_currency() { return $this->currency; }
		public function get_order_number() { return (string) $this->get_id(); }
		public function get_cart_tax() { return '0'; }
		public function get_edit_order_url() { return 'https://shop.example/wp-admin/post.php?post=' . $this->get_id(); }
		public function get_customer_id() { return 1; }
		public function get_items() {
			return array_map(static fn($qty) => new WC_Order_Item($qty), $this->items);
		}
		public function update_status($status) { $this->status = str_replace('wc-', '', $status); }
		public function payment_complete() {
			if (in_array($this->status, ['pending', 'on-hold', 'failed', 'cancelled'], true)) {
				$this->completions++;
				$this->status = 'processing';
			}
		}
	}
	class WC_Order_Item {
		public function __construct(public int $quantity) {}
		public function get_quantity() { return $this->quantity; }
	}
	class WebhookProcessingGateway extends AbstractGateway {
		/** Test seams: simulate another request holding the delivery claim or a DB error. */
		public static bool $claimBusy = false;
		public static bool $claimError = false;
		public static array $deliveryClaims = [];
		public function __construct() { $this->apiHelper = new GreenfieldApiHelper(); }
		public function getPaymentMethods(): array { return ['BTC']; }
		// Wp/Payment gateway setting access is not under test.
		public function get_option($key, $default = false) { return $default; }
		protected function claimWebhookDelivery(int $orderId, string $deliveryId): string {
			if (self::$claimError) {
				return self::DELIVERY_CLAIM_ERROR;
			}
			if (self::$claimBusy) {
				return self::DELIVERY_CLAIM_BUSY;
			}
			self::$deliveryClaims[] = $orderId . ':' . $deliveryId;
			return self::DELIVERY_CLAIM_ACQUIRED;
		}
		protected function releaseWebhookDeliveryClaim(int $orderId, string $deliveryId): void {
			self::$deliveryClaims = array_values(array_diff(self::$deliveryClaims, [$orderId . ':' . $deliveryId]));
		}
	}
	class LegacyPromotionGateway extends WebhookProcessingGateway {
		public function __construct() {
			parent::__construct();
			$this->id = 'btcpaygf_btc_ln';
			$this->primaryPaymentMethod = 'BTC-LN';
		}
		public function getTokenType(): string { return 'promotion'; }
	}

	function wc_get_orders($query) {
		WebhookProcessingState::$orderLookups++;
		// Emulate the lookups from processWebhook: first the active invoice id
		// (BTCPay_id), then superseded ids stored as individual BTCPay_former_id rows.
		$metaKey = $query['meta_key'] ?? null;
		if ($metaKey === null) {
			return WebhookProcessingState::$orders;
		}
		$invoiceId = (string) $query['meta_value'];
		$matches = [];
		foreach (WebhookProcessingState::$orders as $order) {
			if ($metaKey === 'BTCPay_id') {
				if ($order->get_meta('BTCPay_id') === $invoiceId) {
					$matches[] = $order;
				}
			} elseif ($metaKey === 'BTCPay_former_id') {
				$former = $order->get_meta('BTCPay_former_id');
				$rows = is_array($former) ? $former : (is_string($former) && $former !== '' ? [$former] : []);
				if (in_array($invoiceId, $rows, true)) {
					$matches[] = $order;
				}
			}
		}
		return $matches;
	}
	function home_url($path = '') { return 'https://shop.example/' . ltrim((string) $path, '/'); }
	function add_query_arg(...$args) { return $args[2] . '?' . $args[0] . '=' . $args[1]; }
	function apply_filters($tag, $value, ...$args) { return $value; }
	function finishWebhook(int $status): void {
		echo json_encode([
			'response' => $status,
			'order' => WebhookProcessingState::$order,
			'requests' => CurlClient::$requests,
			'logs' => WebhookTestState::$logs,
			'unexpectedRequests' => CurlClient::$unexpectedRequests,
			'inputReads' => WebhookProcessingState::$inputReads,
			'inputReadArguments' => WebhookProcessingState::$inputReadArguments,
			'headerReads' => WebhookProcessingState::$headerReads,
			'orderLookups' => WebhookProcessingState::$orderLookups,
			'responseHeaders' => WebhookProcessingState::$responseHeaders,
			'claims' => WebhookProcessingGateway::$deliveryClaims,
		], JSON_THROW_ON_ERROR);
		exit;
	}
	// Exit for real: throwing here would be swallowed by processWebhook's outer catch
	// and would not test WordPress's terminating response behavior.
	function wp_die($message = '', $title = '', $args = []) { finishWebhook($args['response'] ?? 500); }
	function wp_send_json_success() { finishWebhook(200); }

	if (($argv[1] ?? '') === '--request') {
		$fixture = json_decode(file_get_contents('php://stdin'), true, 512, JSON_THROW_ON_ERROR);
		if (($fixture['method'] ?? null) === 'unset') {
			unset($_SERVER['REQUEST_METHOD']);
		} else {
			$_SERVER['REQUEST_METHOD'] = $fixture['method'] ?? 'POST';
		}
		WebhookProcessingState::$signatureMode = $fixture['signature'] ?? 'valid';
		WebhookTestState::$options = [
			'btcpay_gf_url' => 'https://btcpay.example',
			'btcpay_gf_api_key' => 'test-key',
			'btcpay_gf_store_id' => 'store-a',
			'btcpay_gf_webhook' => ['secret' => WebhookProcessingState::SECRET],
			'btcpay_gf_protect_order_status' => $fixture['protect'] ?? 'yes',
		];
		$order = new WC_Order();
		foreach ($fixture['order'] ?? [] as $key => $value) {
			$order->$key = $value;
		}
		WebhookProcessingState::$order = $order;
		WebhookProcessingState::$orders = ($fixture['missingOrder'] ?? false) ? [] : [$order];
		WebhookProcessingState::$wcGetOrder = null;
		if (isset($fixture['reloadedOrder']) && is_array($fixture['reloadedOrder'])) {
			$reloaded = new WC_Order();
			foreach ($fixture['reloadedOrder'] as $key => $value) {
				$reloaded->$key = $value;
			}
			WebhookProcessingState::$wcGetOrder = $reloaded;
		}
		WebhookProcessingState::$payload = json_encode($fixture['payload'] ?? [
			'type' => 'InvoiceSettled', 'invoiceId' => 'invoice-a', 'deliveryId' => 'delivery-a',
		], JSON_THROW_ON_ERROR);
		if (array_key_exists('rawBody', $fixture)) {
			WebhookProcessingState::$payload = $fixture['rawBody'];
		}
		if (!($fixture['missingContentLength'] ?? false)) {
			$_SERVER['CONTENT_LENGTH'] = (string) strlen(WebhookProcessingState::$payload);
		}
		if (array_key_exists('orderStates', $fixture)) {
			WebhookTestState::$options['btcpay_gf_order_states'] = $fixture['orderStates'];
		}
		\BtcpayTestPaymentGateways::$gateways = ['btcpaygf_btc_ln' => new LegacyPromotionGateway()];
		WebhookProcessingGateway::$claimBusy = $fixture['claimBusy'] ?? false;
		WebhookProcessingGateway::$claimError = $fixture['claimError'] ?? false;
		WebhookProcessingGateway::$deliveryClaims = [];
		CurlClient::$invoiceData = $fixture['invoice'] ?? ['status' => 'Settled', 'additionalStatus' => 'None', 'amount' => '100.00', 'currency' => 'USD'];
		CurlClient::$invoiceStatus = $fixture['apiStatus'] ?? 200;
		CurlClient::$invoiceTimeout = $fixture['timeout'] ?? false;
		CurlClient::$markInvalidStatus = $fixture['markInvalidStatus'] ?? 200;
		CurlClient::$markInvalidTimeout = $fixture['markInvalidTimeout'] ?? false;
		(new WebhookProcessingGateway())->processWebhook();
		finishWebhook(200);
	}

	function requestWebhook(array $fixture = []): array {
		$process = proc_open([PHP_BINARY, __FILE__, '--request'], [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
		fwrite($pipes[0], json_encode($fixture, JSON_THROW_ON_ERROR));
		fclose($pipes[0]);
		$output = stream_get_contents($pipes[1]);
		$error = stream_get_contents($pipes[2]);
		fclose($pipes[1]);
		fclose($pipes[2]);
		if (proc_close($process) !== 0 || $error !== '') {
			throw new RuntimeException('Request failed: ' . $error . $output);
		}
		$result = json_decode($output, true, 512, JSON_THROW_ON_ERROR);
		checkSame([], $result['unexpectedRequests'], 'No unexpected API requests');
		return $result;
	}
	function checkSame($expected, $actual, string $message): void {
		if ($expected !== $actual) {
			throw new RuntimeException($message . ': expected ' . var_export($expected, true) . ', got ' . var_export($actual, true));
		}
	}

	foreach (['GET', 'HEAD', 'PUT', 'PATCH', 'DELETE', 'OPTIONS', 'post', 'unset'] as $method) {
		$result = requestWebhook(['method' => $method]);
		checkSame(405, $result['response'], 'Non-POST method rejected');
		checkSame(['Allow: POST'], $result['responseHeaders'], 'Allowed method advertised');
		checkSame(0, $result['inputReads'], 'Method rejected before reading input');
		checkSame(0, $result['headerReads'], 'Method rejected before checking signature headers');
		checkSame(0, $result['orderLookups'], 'Method rejected before order lookup');
		checkSame([], $result['requests'], 'Non-POST request never contacts API');
		checkSame(0, $result['order']['completions'], 'Non-POST request cannot complete payment');
	}
	foreach (['missing', 'bad'] as $signature) {
		$result = requestWebhook(['signature' => $signature]);
		checkSame(400, $result['response'], 'Invalid signature is a client error');
		checkSame(0, $result['orderLookups'], 'Bad signature rejected before order lookup');
		checkSame([], $result['requests'], 'Bad signature never contacts API');
		checkSame(0, $result['order']['completions'], 'Bad signature cannot complete payment');
	}
	$result = requestWebhook(['rawBody' => 'wc-api=btcpaygf_default', 'signature' => 'missing']);
	checkSame(400, $result['response'], 'Unsigned form body is rejected');
	checkSame(0, $result['orderLookups'], 'Unsigned form body never looks up orders');
	checkSame([], $result['requests'], 'Unsigned form body never contacts API');
	// LOW-04: reject an oversized payload before reading or authenticating it;
	// chunks without a declared size must still get a finite read limit.
	$result = requestWebhook(['rawBody' => str_repeat('x', 262145), 'signature' => 'missing']);
	checkSame(413, $result['response'], 'Oversized webhook body is rejected');
	checkSame(0, $result['inputReads'], 'Oversized declared body is rejected before reading');
	checkSame(0, $result['headerReads'], 'Oversized body is rejected before signature handling');
	$result = requestWebhook(['rawBody' => str_repeat('x', 262145), 'signature' => 'missing', 'missingContentLength' => true]);
	checkSame(413, $result['response'], 'Oversized chunk without declared length is rejected');
	checkSame('php://input', $result['inputReadArguments'][0], 'Read raw webhook bytes');
	checkSame(262145, $result['inputReadArguments'][4] ?? null, 'Unknown-size body is capped at 256 KiB plus overflow byte');

	$result = requestWebhook(['rawBody' => '']);
	checkSame(400, $result['response'], 'Empty POST is a client error');
	checkSame(0, $result['orderLookups'], 'Empty POST rejected before order lookup');
	checkSame([], $result['requests'], 'Empty POST never contacts API');

	foreach (['pending', 'on-hold'] as $status) {
		foreach ([['apiStatus' => 503], ['apiStatus' => 403], ['apiStatus' => 404], ['timeout' => true]] as $failure) {
			$failed = requestWebhook($failure + ['order' => ['status' => $status]]);
			checkSame(503, $failed['response'], 'Failed verification requests redelivery');
			checkSame($status, $failed['order']['status'], 'Failed verification preserves order status');
			checkSame(0, $failed['order']['completions'], 'Failed verification does not complete payment');
			checkSame(false, isset($failed['order']['meta']['BTCPay_processed_deliveries']), 'Failed delivery is not remembered');
			checkSame(1, count($failed['order']['notes']), 'Failed verification adds a note');
			$retry = requestWebhook(['order' => $failed['order'], 'payload' => [
				'type' => 'InvoiceSettled', 'invoiceId' => 'invoice-a', 'deliveryId' => 'retry-a', 'originalDeliveryId' => 'delivery-a',
			]]);
			checkSame(200, $retry['response'], 'Recovered verification succeeds');
			checkSame('processing', $retry['order']['status'], 'Redelivery completes payment');
			checkSame(1, $retry['order']['completions'], 'Payment completed once');
			checkSame(['delivery-a'], $retry['order']['meta']['BTCPay_processed_deliveries'], 'Original delivery remembered after success');
			$duplicate = requestWebhook(['order' => $retry['order'], 'apiStatus' => 503]);
			checkSame(200, $duplicate['response'], 'Duplicate acknowledged even during API outage');
			checkSame($retry['order'], $duplicate['order'], 'Duplicate has no order side effects');
			checkSame([], $duplicate['requests'], 'Duplicate does not contact API');
		}
	}

	foreach ([['missingOrder' => true], ['order' => ['paymentMethod' => 'other_gateway']]] as $ignored) {
		$result = requestWebhook($ignored + ['apiStatus' => 503]);
		checkSame(200, $result['response'], 'Unmatched orders and other gateways remain acknowledged');
		checkSame([], $result['requests'], 'Unmatched orders and other gateways never fetch invoice');
		checkSame(0, $result['order']['completions'], 'Ignored delivery does not complete payment');
	}
	foreach ([['status' => 'Processing', 'additionalStatus' => 'None'], ['status' => 'Settled', 'additionalStatus' => 'PaidLate']] as $invoice) {
		$result = requestWebhook(['invoice' => $invoice]);
		checkSame(200, $result['response'], 'Verified but disallowed invoice stays acknowledged');
		checkSame('on-hold', $result['order']['status'], 'Disallowed invoice does not complete payment');
		checkSame(false, isset($result['order']['meta']['BTCPay_processed_deliveries']), 'Deferred invoice remains retryable manually');
	}
	$result = requestWebhook(['invoice' => ['status' => 'Settled', 'additionalStatus' => 'PaidOver', 'amount' => '100.00', 'currency' => 'USD']]);
	checkSame(200, $result['response'], 'Overpaid settlement succeeds');
	checkSame(1, $result['order']['completions'], 'Overpaid settlement completes payment');
	// LOW-07: a merchant may confirm settlement manually in BTCPay. Those
	// settlements must follow the same verified amount/currency checks and complete.
	foreach (['Marked', null] as $additionalStatus) {
		$result = requestWebhook(['invoice' => [
			'status' => 'Settled', 'additionalStatus' => $additionalStatus, 'amount' => '100.00', 'currency' => 'USD',
		]]);
		checkSame(200, $result['response'], 'Manually marked or legacy settled invoice is acknowledged');
		checkSame(1, $result['order']['completions'], 'Manually marked or missing additional status still settles');
	}
	foreach (['processing', 'completed'] as $status) {
		$result = requestWebhook(['order' => ['status' => $status], 'protect' => 'yes', 'apiStatus' => 503]);
		checkSame(200, $result['response'], 'Protected order stays acknowledged');
		checkSame([], $result['requests'], 'Protected order does not contact API');
		checkSame($status, $result['order']['status'], 'Protected order state preserved');
	}
	$result = requestWebhook(['payload' => ['type' => 'InvoiceProcessing', 'invoiceId' => 'invoice-a', 'deliveryId' => 'delivery-a'], 'apiStatus' => 503]);
	checkSame(200, $result['response'], 'Other events retain success response');
	checkSame([], $result['requests'], 'Processing event does not verify settlement');
	$result = requestWebhook(['payload' => ['type' => 'InvoiceSettled', 'invoiceId' => 'invoice-a']]);
	checkSame(200, $result['response'], 'Legacy payload without delivery ID succeeds');
	checkSame(1, $result['order']['completions'], 'Legacy payload completes payment');
	$result = requestWebhook(['payload' => ['type' => 'InvoiceSettled', 'invoiceId' => 'invoice-a'], 'apiStatus' => 503]);
	checkSame(503, $result['response'], 'Legacy payload also requests redelivery after verification failure');

	// MEDIUM-03: a settled invoice whose amount or currency does not match the current
	// order total must never complete the order.
	foreach ([
		'amount mismatch' => ['status' => 'Settled', 'additionalStatus' => 'None', 'amount' => '50.00', 'currency' => 'USD'],
		'currency mismatch' => ['status' => 'Settled', 'additionalStatus' => 'None', 'amount' => '100.00', 'currency' => 'EUR'],
	] as $name => $invoice) {
		$result = requestWebhook(['invoice' => $invoice]);
		checkSame(200, $result['response'], $name . ' stays acknowledged');
		checkSame(0, $result['order']['completions'], $name . ' does not complete payment');
		checkSame('on-hold', $result['order']['status'], $name . ' preserves order status');
		checkSame(1, count($result['order']['notes']), $name . ' adds a manual check note');
		checkSame(false, isset($result['order']['meta']['BTCPay_processed_deliveries']), $name . ' remains retryable');
	}
	// Denormalized amounts (e.g. "100.0000") still match.
	$result = requestWebhook(['invoice' => ['status' => 'Settled', 'additionalStatus' => 'None', 'amount' => '100.00000000', 'currency' => 'USD']]);
	checkSame(1, $result['order']['completions'], 'Extra decimal places still settle');

	// MEDIUM-01 / LOW-05: lifecycle events of a replaced invoice and replays against
	// paid orders must not regress order statuses.
	$result = requestWebhook([
		'order' => ['status' => 'processing'],
		'payload' => ['type' => 'InvoiceExpired', 'invoiceId' => 'invoice-a', 'deliveryId' => 'delivery-exp'],
	]);
	checkSame(200, $result['response'], 'Late InvoiceExpired on a processing order stays acknowledged');
	checkSame('processing', $result['order']['status'], 'Paid processing order is not cancelled');
	checkSame(['delivery-exp'], $result['order']['meta']['BTCPay_processed_deliveries'] ?? null, 'Guarded replay is still remembered');
	$result = requestWebhook([
		'order' => ['status' => 'paid-custom'],
		'orderStates' => ['Settled' => 'wc-paid-custom'],
		'payload' => ['type' => 'InvoiceInvalid', 'invoiceId' => 'invoice-a', 'deliveryId' => 'delivery-inv'],
	]);
	checkSame(200, $result['response'], 'InvoiceInvalid on a configured settled status stays acknowledged');
	checkSame('paid-custom', $result['order']['status'], 'Custom mapped paid status is preserved');

	// Review round 5: order-status protection is configurable again. With the
	// protection disabled, lifecycle events may update the status per mapping (the
	// documented PR #65 workflow: Processing mapped to processing, unconfirmed
	// orders cancelled by InvoiceExpired/Invalid).
	$result = requestWebhook([
		'order' => ['status' => 'processing'],
		'protect' => 'no',
		'payload' => ['type' => 'InvoiceExpired', 'invoiceId' => 'invoice-a', 'deliveryId' => 'delivery-exp-unprotected'],
	]);
	checkSame(200, $result['response'], 'Lifecycle event with disabled protection is acknowledged');
	checkSame('cancelled', $result['order']['status'], 'Disabled protection lets InvoiceExpired cancel the order (PR #65 workflow)');

	// Webhook integrity is independent of the option: a stale lifecycle event must
	// not move an order that BTCPay itself settled, even with protection disabled.
	$result = requestWebhook([
		'order' => ['status' => 'processing', 'meta' => ['BTCPay_id' => 'invoice-a', 'BTCPay_payment_settled' => '1']],
		'protect' => 'no',
		'payload' => ['type' => 'InvoiceExpired', 'invoiceId' => 'invoice-a', 'deliveryId' => 'delivery-exp-stale'],
	]);
	checkSame(200, $result['response'], 'Stale lifecycle event with disabled protection stays acknowledged');
	checkSame('processing', $result['order']['status'], 'Settlement evidence protects the order even with disabled protection');

	// The money guard is also independent of the option: a different invoice
	// settling on a paid order is still documented as a double payment.
	$result = requestWebhook([
		'order' => ['status' => 'processing', 'meta' => [
			'BTCPay_id' => 'invoice-a',
			'BTCPay_former_id' => 'invoice-b',
			'BTCPay_paid_invoice_id' => 'invoice-a',
			'BTCPay_payment_settled' => '1',
		]],
		'protect' => 'no',
		'payload' => ['type' => 'InvoiceSettled', 'invoiceId' => 'invoice-b', 'deliveryId' => 'delivery-double-unprotected'],
		'invoice' => ['status' => 'Settled', 'additionalStatus' => 'None', 'amount' => '100.00', 'currency' => 'USD'],
	]);
	checkSame(200, $result['response'], 'Double payment with disabled protection stays acknowledged');
	checkSame([], $result['requests'], 'Double payment with disabled protection does not contact the API');
	checkSame('processing', $result['order']['status'], 'Double payment with disabled protection preserves the order status');
	checkSame('invoice-a', $result['order']['meta']['BTCPay_paid_invoice_id'], 'Payment reference stays immutable with disabled protection');
	checkSame(1, count($result['order']['notes']), 'Double payment with disabled protection adds a reconciliation note');

	// Review round 6: overlapping mappings (Processing -> processing, the PR #65
	// configuration). With protection ENABLED the master guard semantics apply — the
	// status is still protected even though it doubles as an early-lifecycle status.
	$overlap = ['Processing' => 'wc-processing'];
	$result = requestWebhook([
		'order' => ['status' => 'processing'],
		'orderStates' => $overlap,
		'protect' => 'yes',
		'payload' => ['type' => 'InvoiceExpired', 'invoiceId' => 'invoice-a', 'deliveryId' => 'delivery-exp-overlap-protected'],
	]);
	checkSame(200, $result['response'], 'Overlap mapping with enabled protection stays acknowledged');
	checkSame('processing', $result['order']['status'], 'Enabled protection keeps an overlapped processing status protected');
	checkSame(1, count($result['order']['notes']), 'Overlap mapping with enabled protection adds the paid-order note');

	// With protection DISABLED the same overlapping configuration lets InvoiceExpired
	// cancel the order (PR #65 workflow).
	$result = requestWebhook([
		'order' => ['status' => 'processing'],
		'orderStates' => $overlap,
		'protect' => 'no',
		'payload' => ['type' => 'InvoiceExpired', 'invoiceId' => 'invoice-a', 'deliveryId' => 'delivery-exp-overlap-unprotected'],
	]);
	checkSame(200, $result['response'], 'Overlap mapping with disabled protection is acknowledged');
	checkSame('cancelled', $result['order']['status'], 'Disabled protection lets InvoiceExpired cancel an overlapped processing status');

	// The money path is unaffected by the overlap: the status alone is no payment
	// proof, so a settlement of the recorded invoice is processed normally (not
	// short-circuited as a double payment): invoice verified, settlement evidence
	// stored and the payment reference recorded.
	$result = requestWebhook([
		'order' => ['status' => 'processing'],
		'orderStates' => $overlap,
		'protect' => 'yes',
		'payload' => ['type' => 'InvoiceSettled', 'invoiceId' => 'invoice-a', 'deliveryId' => 'delivery-settled-overlap'],
	]);
	checkSame(200, $result['response'], 'Settlement with overlapping mapping is acknowledged');
	checkSame(2, count($result['requests']), 'Settlement with overlapping mapping verifies the invoice instead of treating it as a double payment');
	checkSame(['Invoice payment settled.'], $result['order']['notes'], 'Settlement with overlapping mapping follows the regular settlement note');
	checkSame('invoice-a', $result['order']['meta']['BTCPay_paid_invoice_id'], 'Settlement with overlapping mapping records the payment reference');
	checkSame('1', $result['order']['meta']['BTCPay_payment_settled'] ?? null, 'Settlement with overlapping mapping stores the settlement marker');

	// MEDIUM-04: webhooks for a superseded invoice still resolve the order; only
	// money-arriving events act on it, lifecycle events are ignored.
	$formerOrder = ['meta' => ['BTCPay_id' => 'invoice-b', 'BTCPay_former_id' => 'invoice-a']];
	$result = requestWebhook([
		'order' => $formerOrder,
		'payload' => ['type' => 'InvoiceExpired', 'invoiceId' => 'invoice-a', 'deliveryId' => 'delivery-old'],
	]);
	checkSame(200, $result['response'], 'Lifecycle event for a superseded invoice stays acknowledged');
	checkSame([], $result['requests'], 'Superseded lifecycle event does not contact the API');
	checkSame('invoice-b', $result['order']['meta']['BTCPay_id'], 'Superseded lifecycle event does not switch the order invoice');
	checkSame(false, isset($result['order']['meta']['BTCPay_processed_deliveries']), 'Superseded lifecycle event is not remembered');
	$result = requestWebhook([
		'order' => $formerOrder,
		'payload' => ['type' => 'InvoiceSettled', 'invoiceId' => 'invoice-a', 'deliveryId' => 'delivery-late'],
		'invoice' => ['status' => 'Settled', 'additionalStatus' => 'None', 'amount' => '100.00', 'currency' => 'USD'],
	]);
	checkSame(200, $result['response'], 'Late settlement of a superseded invoice succeeds');
	checkSame(1, $result['order']['completions'], 'Payment on a superseded invoice completes the order');
	checkSame('invoice-a', $result['order']['meta']['BTCPay_id'], 'Paid superseded invoice becomes the order invoice again (refunds/payment data)');
	checkSame(['invoice-a', 'invoice-b'], $result['order']['meta']['BTCPay_former_id'], 'Both replaced invoices are remembered as superseded');
	checkSame('1', $result['order']['meta']['BTCPay_payment_settled'] ?? '', 'Settlement evidence is persisted');
	checkSame(['GET', 'POST', 'GET'], array_column($result['requests'], 'method'), 'Verify, invalidate the replaced invoice, load payment data');

	// If the invalidation of the still-payable replacement fails, the order still
	// completes, but a warning notes the double-payment risk.
	$result = requestWebhook([
		'order' => $formerOrder,
		'payload' => ['type' => 'InvoiceSettled', 'invoiceId' => 'invoice-a', 'deliveryId' => 'delivery-late2'],
		'invoice' => ['status' => 'Settled', 'additionalStatus' => 'None', 'amount' => '100.00', 'currency' => 'USD'],
		'markInvalidStatus' => 500,
	]);
	checkSame(200, $result['response'], 'Failed invalidation of the replacement still settles the paid invoice');
	checkSame(1, $result['order']['completions'], 'Settlement is not blocked by a failed invalidation');
	checkSame(2, count($result['order']['notes']), 'A warning is added about the still-payable replacement');

	// Review: promotions and currency rounding are covered by the creation-time
	// snapshot; the snapshot path needs no gateway context and tolerates BTCPay's
	// server-side rounding of the invoice price.
	$result = requestWebhook([
		'order' => ['meta' => [
			'BTCPay_id' => 'invoice-a',
			'BTCPay_invoice_amount' => '100.00000000',
			'BTCPay_invoice_currency' => 'USD',
			'BTCPay_amount_basis' => 'total:100.00:USD',
		]],
		'payload' => ['type' => 'InvoiceSettled', 'invoiceId' => 'invoice-a', 'deliveryId' => 'delivery-snap'],
		'invoice' => ['status' => 'Settled', 'additionalStatus' => 'None', 'amount' => '100.00000000', 'currency' => 'USD'],
	]);
	checkSame(1, $result['order']['completions'], 'Matching creation snapshot settles the order');
	$result = requestWebhook([
		'order' => ['total' => '19.994', 'currency' => 'EUR', 'meta' => [
			'BTCPay_id' => 'invoice-a',
			'BTCPay_invoice_amount' => '19.99',
			'BTCPay_invoice_currency' => 'EUR',
			'BTCPay_amount_basis' => 'total:19.994:EUR',
		]],
		'payload' => ['type' => 'InvoiceSettled', 'invoiceId' => 'invoice-a', 'deliveryId' => 'delivery-round'],
		'invoice' => ['status' => 'Settled', 'additionalStatus' => 'None', 'amount' => '19.99', 'currency' => 'EUR'],
	]);
	checkSame(1, $result['order']['completions'], 'BTCPay-rounded invoice price still matches the snapshot');
	$result = requestWebhook([
		'order' => ['total' => '150.00', 'meta' => [
			'BTCPay_id' => 'invoice-a',
			'BTCPay_invoice_amount' => '100.00',
			'BTCPay_invoice_currency' => 'USD',
			'BTCPay_amount_basis' => 'total:100.00:USD',
		]],
		'payload' => ['type' => 'InvoiceSettled', 'invoiceId' => 'invoice-a', 'deliveryId' => 'delivery-changed'],
		'invoice' => ['status' => 'Settled', 'additionalStatus' => 'None', 'amount' => '100.00', 'currency' => 'USD'],
	]);
	checkSame(200, $result['response'], 'Order changed after creation stays acknowledged');
	checkSame(0, $result['order']['completions'], 'Changing the order total blocks completion by the stale invoice');
	checkSame(false, isset($result['order']['meta']['BTCPay_processed_deliveries']), 'Changed-order delivery stays retryable');
	// The amount basis can also be a promotion item quantity, resolvable without
	// gateway context in the webhook.
	$result = requestWebhook([
		'order' => ['items' => [1, 1], 'meta' => [
			'BTCPay_id' => 'invoice-a',
			'BTCPay_invoice_amount' => '2',
			'BTCPay_invoice_currency' => 'BTC',
			'BTCPay_amount_basis' => 'quantity:2:',
		]],
		'payload' => ['type' => 'InvoiceSettled', 'invoiceId' => 'invoice-a', 'deliveryId' => 'delivery-promo'],
		'invoice' => ['status' => 'Settled', 'additionalStatus' => 'None', 'amount' => '2', 'currency' => 'BTC'],
	]);
	checkSame(1, $result['order']['completions'], 'Promotion (token quantity) snapshot settles without gateway context');

	// Review: a cheap superseded invoice must not move a paid-late order into a paid
	// status either (InvoicePaymentSettled amount check).
	$result = requestWebhook([
		'order' => $formerOrder + ['status' => 'cancelled'],
		'payload' => ['type' => 'InvoicePaymentSettled', 'invoiceId' => 'invoice-a', 'deliveryId' => 'delivery-cheap'],
		'invoice' => ['status' => 'Settled', 'additionalStatus' => 'None', 'amount' => '50.00', 'currency' => 'USD'],
	]);
	checkSame(200, $result['response'], 'Cheap superseded paid-late invoice stays acknowledged');
	checkSame('cancelled', $result['order']['status'], 'Cheap superseded invoice does not move the order to a paid status');
	checkSame(false, isset($result['order']['meta']['BTCPay_processed_deliveries']), 'Cheap superseded paid-late delivery is not remembered');

	// Review: the persisted settlement evidence protects orders even when a status
	// mapping would otherwise hide the payment state.
	$result = requestWebhook([
		'order' => ['status' => 'on-hold', 'meta' => ['BTCPay_id' => 'invoice-a', 'BTCPay_payment_settled' => '1']],
		'payload' => ['type' => 'InvoiceExpired', 'invoiceId' => 'invoice-a', 'deliveryId' => 'delivery-marker'],
	]);
	checkSame(200, $result['response'], 'Marker-guarded order stays acknowledged');
	checkSame('on-hold', $result['order']['status'], 'Settled-marker guard prevents regression even on early-lifecycle statuses');
	checkSame(['delivery-marker'], $result['order']['meta']['BTCPay_processed_deliveries'] ?? null, 'Marker-guarded delivery is remembered');


	// LOW-06: an unverifiable paid amount defers the decision instead of misclassifying
	// a paid-late order as partially paid.
	$result = requestWebhook([
		'order' => ['status' => 'cancelled'],
		'payload' => ['type' => 'InvoicePaymentSettled', 'invoiceId' => 'invoice-a', 'deliveryId' => 'delivery-ps'],
		'apiStatus' => 503,
	]);
	checkSame(503, $result['response'], 'Unverifiable paid amount requests redelivery');
	checkSame('cancelled', $result['order']['status'], 'Unverifiable paid amount preserves order status');
	checkSame(false, isset($result['order']['meta']['BTCPay_processed_deliveries']), 'Unverifiable paid amount is not remembered');
	checkSame(1, count($result['order']['notes']), 'Unverifiable paid amount adds a note');
	$result = requestWebhook([
		'order' => ['status' => 'cancelled'],
		'payload' => ['type' => 'InvoicePaymentSettled', 'invoiceId' => 'invoice-a', 'deliveryId' => 'delivery-ps2'],
	]);
	checkSame(200, $result['response'], 'Verifiable paid-late settlement succeeds');
	checkSame('processing', $result['order']['status'], 'Paid-late order moves to the paid-late mapping');
	checkSame(['delivery-ps2'], $result['order']['meta']['BTCPay_processed_deliveries'] ?? null, 'Paid-late delivery remembered');

	// MEDIUM-05: a partial saved order-state mapping cannot produce a null status, and
	// an invalid mapping value triggers redelivery instead of a silent 200 drop.
	$result = requestWebhook([
		'order' => ['status' => 'on-hold'],
		'orderStates' => ['New' => 'wc-pending'],
		'payload' => ['type' => 'InvoiceExpired', 'invoiceId' => 'invoice-a', 'deliveryId' => 'delivery-partial'],
	]);
	checkSame(200, $result['response'], 'Partial mapping without fatal is acknowledged');
	checkSame('cancelled', $result['order']['status'], 'Missing mapping keys fall back to defaults');
	$result = requestWebhook([
		'order' => ['status' => 'on-hold'],
		'orderStates' => ['Expired' => []],
		'payload' => ['type' => 'InvoiceExpired', 'invoiceId' => 'invoice-a', 'deliveryId' => 'delivery-broken'],
	]);
	checkSame(503, $result['response'], 'Invalid mapping value requests redelivery');
	checkSame(false, isset($result['order']['meta']['BTCPay_processed_deliveries']), 'Invalid mapping value is not remembered');

	// Regression: existing Sats-Mode orders without a creation snapshot use the same
	// deterministic SAT -> BTC conversion as invoice creation.
	$result = requestWebhook([
		'order' => ['total' => '12345', 'currency' => 'SAT'],
		'invoice' => ['status' => 'Settled', 'additionalStatus' => 'None', 'amount' => '0.00012345', 'currency' => 'BTC'],
	]);
	checkSame(200, $result['response'], 'Legacy SAT order settles');
	checkSame(1, $result['order']['completions'], 'Legacy SAT amount converts correctly');
	// And the snapshot path is consistent with the fallback conversion.
	$result = requestWebhook([
		'order' => ['total' => '12345', 'currency' => 'SAT', 'meta' => [
			'BTCPay_id' => 'invoice-a',
			'BTCPay_invoice_amount' => '0.00012345',
			'BTCPay_invoice_currency' => 'BTC',
			'BTCPay_amount_basis' => 'total:0.00012345:BTC',
		]],
		'invoice' => ['status' => 'Settled', 'additionalStatus' => 'None', 'amount' => '0.00012345', 'currency' => 'BTC'],
	]);
	checkSame(1, $result['order']['completions'], 'SAT snapshot remains internally consistent');

	// Regression: existing promotion orders resolve token type from the gateway
	// associated with the order, not from the default gateway handling webhooks.
	$result = requestWebhook([
		'order' => [
			'paymentMethod' => 'btcpaygf_btc_ln',
			'total' => '200.00',
			'items' => [1, 1],
		],
		'invoice' => ['status' => 'Settled', 'additionalStatus' => 'None', 'amount' => '2', 'currency' => 'BTC-LN'],
	]);
	checkSame(200, $result['response'], 'Legacy promotion order settles via the customer gateway');
	checkSame(1, $result['order']['completions'], 'Legacy promotion invoice validates item quantity');

	// Partial money on an old invoice must not invalidate the current replacement
	// or change the payment reference; only a full settlement may adopt an invoice.
	$result = requestWebhook([
		'order' => $formerOrder + ['status' => 'cancelled'],
		'payload' => ['type' => 'InvoicePaymentSettled', 'invoiceId' => 'invoice-a', 'deliveryId' => 'delivery-partial'],
		'invoice' => ['status' => 'Processing', 'additionalStatus' => 'None', 'amount' => '100.00', 'currency' => 'USD'],
	]);
	checkSame(200, $result['response'], 'Partial payment on a superseded invoice retains current processing behavior');
	checkSame('failed', $result['order']['status'], 'Partial paid-late still follows partial mapping');
	checkSame('invoice-b', $result['order']['meta']['BTCPay_id'], 'Partial settlement never swaps the invoice reference');
	checkSame('invoice-a', $result['order']['meta']['BTCPay_former_id'], 'Partial settlement preserves former meta');
	checkSame(false, in_array('POST', array_column($result['requests'], 'method'), true), 'Partial settlement does not invalidate the replacement');
	checkSame(false, isset($result['order']['meta']['BTCPay_payment_settled']), 'Partial settlement does not mark the order paid');

	// Review the actual WooCommerce meta semantics: get_meta() returns only the first
	// row by default; the helper must read all rows to deduplicate and cap history.
	$historyOrder = new WC_Order();
	$historyOrder->meta = ['BTCPay_id' => 'current-invoice'];
	$historyGateway = new WebhookProcessingGateway();
	$rememberMethod = (new ReflectionClass($historyGateway))->getMethod('rememberFormerInvoiceId');
	$rememberMethod->setAccessible(true);
	foreach (range(0, 11) as $historyIndex) {
	    $rememberMethod->invoke($historyGateway, $historyOrder, 'past-' . $historyIndex);
	}
	$rememberMethod->invoke($historyGateway, $historyOrder, 'past-5');
	$history = $historyOrder->get_meta('BTCPay_former_id', false);
	$historyValues = array_map(static fn($row) => is_object($row) ? $row->value : $row, $history);
	$historyValues = array_values($historyValues);
	sort($historyValues);
	$expectedHistory = array_map(static fn($i) => 'past-' . $i, range(0, 11));
	sort($expectedHistory);
	checkSame(12, count($historyValues), 'Former-invoice history is not capped (payment references must not be dropped)');
	checkSame($expectedHistory, $historyValues, 'History retains every former invoice id');
	checkSame(['past-5'], array_values(array_filter($historyValues, static fn($id) => $id === 'past-5')), 'Former IDs are not duplicated on re-adoption');

	// Review: numerically identical amounts with different decimal representations
	// must not be rejected (the previous hash_equals on money strings was too strict).
	$result = requestWebhook([
		'order' => ['total' => '100.00', 'meta' => [
			'BTCPay_id' => 'invoice-a',
			'BTCPay_snapshot_invoice-a' => '100.00|USD|total:100:USD',
		]],
		'payload' => ['type' => 'InvoiceSettled', 'invoiceId' => 'invoice-a', 'deliveryId' => 'delivery-numeric'],
		'invoice' => ['status' => 'Settled', 'additionalStatus' => 'None', 'amount' => '100', 'currency' => 'USD'],
	]);
	checkSame(1, $result['order']['completions'], 'Numerically identical amounts with different representations settle');

	// Review: the per-invoice creation snapshot captures the basis at creation time,
	// so an order change while the creation request was in flight cannot make the
	// stale invoice pass verification.
	$result = requestWebhook([
		'order' => ['total' => '150.00', 'meta' => [
			'BTCPay_id' => 'invoice-a',
			'BTCPay_snapshot_invoice-a' => '100.00|USD|total:100.00:USD',
		]],
		'payload' => ['type' => 'InvoiceSettled', 'invoiceId' => 'invoice-a', 'deliveryId' => 'delivery-race'],
		'invoice' => ['status' => 'Settled', 'additionalStatus' => 'None', 'amount' => '100.00', 'currency' => 'USD'],
	]);
	checkSame(200, $result['response'], 'Race-condition snapshot stays acknowledged');
	checkSame(0, $result['order']['completions'], 'Creation-time basis blocks a stale payment after a concurrent order change');

	// Review: superseded invoices verify against their own snapshot, so BTCPay's
	// rounded invoice price no longer breaks their verification.
	$result = requestWebhook([
		'order' => ['total' => '19.994', 'currency' => 'EUR', 'meta' => [
			'BTCPay_id' => 'invoice-b',
			'BTCPay_former_id' => 'invoice-a',
			'BTCPay_snapshot_invoice-a' => '19.99|EUR|total:19.994:EUR',
		]],
		'payload' => ['type' => 'InvoiceSettled', 'invoiceId' => 'invoice-a', 'deliveryId' => 'delivery-round-former'],
		'invoice' => ['status' => 'Settled', 'additionalStatus' => 'None', 'amount' => '19.99', 'currency' => 'EUR'],
	]);
	checkSame(1, $result['order']['completions'], 'Rounded superseded invoice settles via its per-invoice snapshot');
	checkSame('invoice-a', $result['order']['meta']['BTCPay_id'], 'Paid superseded invoice becomes active');
	checkSame('total:19.994:EUR', $result['order']['meta']['BTCPay_amount_basis'], 'Adoption keeps the adopted invoice snapshot basis');

	// Review: a late FULL payment on a superseded invoice completes the order even
	// after a re-checkout put it back into pending (previously skipped entirely).
	$result = requestWebhook([
		'order' => $formerOrder + ['status' => 'pending'],
		'payload' => ['type' => 'InvoicePaymentSettled', 'invoiceId' => 'invoice-a', 'deliveryId' => 'delivery-late-full'],
		'invoice' => ['status' => 'Settled', 'additionalStatus' => 'PaidLate', 'amount' => '100.00', 'currency' => 'USD'],
	]);
	checkSame(200, $result['response'], 'Late full payment on a superseded invoice after re-checkout is acknowledged');
	checkSame('processing', $result['order']['status'], 'Late full payment moves the pending order to the paid-late mapping');
	checkSame('invoice-a', $result['order']['meta']['BTCPay_id'], 'Late payment adopts the superseded invoice despite pending status');
	checkSame('1', $result['order']['meta']['BTCPay_payment_settled'] ?? '', 'Settlement evidence recorded');
	checkSame('invoice-a', $result['order']['meta']['BTCPay_paid_invoice_id'] ?? '', 'Immutable payment reference recorded');

	// Review: partial money on a superseded invoice while a replacement is active only
	// documents the payment; the replacement stays payable and the order untouched.
	$result = requestWebhook([
		'order' => $formerOrder + ['status' => 'pending'],
		'payload' => ['type' => 'InvoicePaymentSettled', 'invoiceId' => 'invoice-a', 'deliveryId' => 'delivery-late-partial'],
		'invoice' => ['status' => 'Processing', 'additionalStatus' => 'None', 'amount' => '100.00', 'currency' => 'USD'],
	]);
	checkSame(200, $result['response'], 'Partial money on a superseded invoice stays acknowledged');
	checkSame('pending', $result['order']['status'], 'Partial superseded payment does not change the pending order');
	checkSame('invoice-b', $result['order']['meta']['BTCPay_id'], 'Partial superseded payment keeps the replacement active');
	checkSame(false, isset($result['order']['meta']['BTCPay_payment_settled']), 'Partial superseded payment does not mark the order settled');
	checkSame(false, isset($result['order']['meta']['BTCPay_paid_invoice_id']), 'Partial superseded payment records no payment reference');
	checkSame(['GET', 'GET'], array_column($result['requests'], 'method'), 'Partial superseded payment fetches the invoice and payment data only');
	checkSame(true, str_contains($result['requests'][0]['url'], '/invoices/invoice-a'), 'Partial superseded payment fetches the superseded invoice');

	// Review: a second settled invoice on an already-paid order is documented as a
	// double payment instead of overwriting the payment reference or re-completing.
	$result = requestWebhook([
		'order' => ['status' => 'processing', 'meta' => [
			'BTCPay_id' => 'invoice-a',
			'BTCPay_former_id' => 'invoice-b',
			'BTCPay_paid_invoice_id' => 'invoice-a',
			'BTCPay_payment_settled' => '1',
		]],
		'payload' => ['type' => 'InvoiceSettled', 'invoiceId' => 'invoice-b', 'deliveryId' => 'delivery-double'],
		'invoice' => ['status' => 'Settled', 'additionalStatus' => 'None', 'amount' => '100.00', 'currency' => 'USD'],
	]);
	checkSame(200, $result['response'], 'Double payment stays acknowledged');
	checkSame([], $result['requests'], 'Double payment does not contact the API');
	checkSame('processing', $result['order']['status'], 'Double payment preserves the order status');
	checkSame('invoice-a', $result['order']['meta']['BTCPay_id'], 'Double payment does not swap the invoice reference');
	checkSame('invoice-a', $result['order']['meta']['BTCPay_paid_invoice_id'], 'Payment reference is immutable');
	checkSame(0, $result['order']['completions'], 'Double payment does not complete the order again');
	checkSame(1, count($result['order']['notes']), 'Double payment adds a reconciliation note');

	// Review round 3: a paid-late order left in an unpaid status (e.g. on-hold or an
	// ignored paid-late mapping) must still reach payment_complete() when the regular
	// InvoiceSettled event for the SAME recorded invoice arrives afterwards.
	$result = requestWebhook([
		'order' => ['status' => 'on-hold', 'meta' => [
			'BTCPay_id' => 'invoice-a',
			'BTCPay_payment_settled' => '1',
			'BTCPay_paid_invoice_id' => 'invoice-a',
			'BTCPay_snapshot_invoice-a' => '100.00|USD|total:100.00:USD',
		]],
		'payload' => ['type' => 'InvoiceSettled', 'invoiceId' => 'invoice-a', 'deliveryId' => 'delivery-followup'],
		'invoice' => ['status' => 'Settled', 'additionalStatus' => 'None', 'amount' => '100.00', 'currency' => 'USD'],
	]);
	checkSame(200, $result['response'], 'Follow-up settlement of the recorded invoice is acknowledged');
	checkSame(1, $result['order']['completions'], 'Follow-up settlement completes payment for a paid-late on-hold order');
	checkSame('processing', $result['order']['status'], 'Follow-up settlement moves the unpaid paid-late order into the paid mapping');
	checkSame(['GET', 'GET'], array_column($result['requests'], 'method'), 'Follow-up settlement verifies and stores payment data');

	// Review round 3: the settlement marker must not swallow redeliveries after a
	// mid-processing failure — the repeat settlement falls through to verification
	// (a blocked repeat would answer 200 without any API contact).
	$result = requestWebhook([
		'order' => ['status' => 'processing', 'meta' => [
			'BTCPay_id' => 'invoice-a',
			'BTCPay_payment_settled' => '1',
			'BTCPay_paid_invoice_id' => 'invoice-a',
			'BTCPay_snapshot_invoice-a' => '100.00|USD|total:100.00:USD',
		]],
		'payload' => ['type' => 'InvoiceSettled', 'invoiceId' => 'invoice-a', 'deliveryId' => 'delivery-recover'],
		'apiStatus' => 503,
	]);
	checkSame(503, $result['response'], 'Repeat settlement of the recorded invoice still requests redelivery on verification failure');
	checkSame(false, isset($result['order']['meta']['BTCPay_processed_deliveries']), 'Failed repeat settlement is not remembered');

	// Review round 4: a repeat settlement of the recorded invoice on an already-paid
	// order must not downgrade the status (completed -> processing via
	// payment_complete) or re-run the settled status mapping.
	foreach (['completed', 'refunded'] as $paidStatus) {
		$result = requestWebhook([
			'order' => ['status' => $paidStatus, 'meta' => [
				'BTCPay_id' => 'invoice-a',
				'BTCPay_payment_settled' => '1',
				'BTCPay_paid_invoice_id' => 'invoice-a',
				'BTCPay_snapshot_invoice-a' => '100.00|USD|total:100.00:USD',
			]],
			'payload' => ['type' => 'InvoiceSettled', 'invoiceId' => 'invoice-a', 'deliveryId' => 'delivery-repeat-' . $paidStatus],
			'invoice' => ['status' => 'Settled', 'additionalStatus' => 'None', 'amount' => '100.00', 'currency' => 'USD'],
		]);
		checkSame(200, $result['response'], 'Repeat settlement of a ' . $paidStatus . ' order is acknowledged');
		checkSame($paidStatus, $result['order']['status'], 'Repeat settlement does not downgrade the ' . $paidStatus . ' status');
		checkSame(0, $result['order']['completions'], 'Repeat settlement does not re-run payment_complete for a ' . $paidStatus . ' order');
		checkSame('invoice-a', $result['order']['meta']['BTCPay_paid_invoice_id'], 'Repeat settlement keeps the payment reference');
	}

	// Warden 3bepur + review P1: a request that cannot claim the delivery (another
	// request is still processing it, or the claim hit a database error) must get a
	// 503 so BTCPay keeps the delivery retryable — never a 200.
	$result = requestWebhook([
		'claimBusy' => true,
		'payload' => ['type' => 'InvoiceSettled', 'invoiceId' => 'invoice-a', 'deliveryId' => 'delivery-concurrent'],
	]);
	checkSame(503, $result['response'], 'Busy delivery claim asks BTCPay to retry');
	checkSame(0, $result['order']['completions'], 'Concurrent duplicate delivery does not complete payment twice');
	checkSame([], $result['requests'], 'Concurrent duplicate delivery does not contact the API');
	checkSame(false, isset($result['order']['meta']['BTCPay_processed_deliveries']), 'Concurrent duplicate delivery is not marked processed by the waiting request');
	checkSame([], $result['claims'] ?? null, 'A lost delivery claim is not recorded as owned');

	$result = requestWebhook([
		'claimError' => true,
		'payload' => ['type' => 'InvoiceSettled', 'invoiceId' => 'invoice-a', 'deliveryId' => 'delivery-db-error'],
	]);
	checkSame(503, $result['response'], 'Database error while claiming asks BTCPay to retry');
	checkSame(0, $result['order']['completions'], 'Claim database error does not process the event');
	checkSame([], $result['requests'], 'Claim database error does not contact the API');
	checkSame([], $result['claims'] ?? null, 'A failed claim is not recorded as owned');

	// Review P1: the idempotency check runs again after the claim, on a reloaded
	// order, so a request that claims after a concurrent request already finished
	// this delivery skips processing and answers 200.
	$result = requestWebhook([
		'payload' => ['type' => 'InvoiceSettled', 'invoiceId' => 'invoice-a', 'deliveryId' => 'delivery-raced'],
		'reloadedOrder' => ['meta' => ['BTCPay_id' => 'invoice-a', 'BTCPay_processed_deliveries' => ['delivery-raced']]],
	]);
	checkSame(200, $result['response'], 'Delivery finished concurrently is acknowledged with 200');
	checkSame(0, $result['order']['completions'], 'Delivery finished concurrently is not processed again');
	checkSame([], $result['requests'], 'Delivery finished concurrently does not contact the API');
	checkSame(['42:delivery-raced'], $result['claims'] ?? null, 'The claiming request owns the claim until shutdown');

	// The normal processing path claims the delivery before processing.
	$result = requestWebhook([
		'payload' => ['type' => 'InvoiceSettled', 'invoiceId' => 'invoice-a', 'deliveryId' => 'delivery-claimed'],
	]);
	checkSame(200, $result['response'], 'Claimed delivery is acknowledged');
	checkSame(1, $result['order']['completions'], 'Claimed delivery completes payment');
	checkSame(['42:delivery-claimed'], $result['claims'] ?? null, 'Processing request owns the delivery claim');
	checkSame(['delivery-claimed'], $result['order']['meta']['BTCPay_processed_deliveries'] ?? null, 'Claimed delivery is remembered as processed');

	// Legacy payloads without a delivery id cannot be claimed and still process.
	$result = requestWebhook([
		'payload' => ['type' => 'InvoiceSettled', 'invoiceId' => 'invoice-a'],
	]);
	checkSame(1, $result['order']['completions'], 'Legacy delivery without id completes payment');
	checkSame([], $result['claims'] ?? null, 'Legacy delivery without id takes no claim');

	// P1-1: the snapshot basis is captured BEFORE the invoice creation request, so a
	// concurrent order change during the API call cannot store a mismatched basis.
	WebhookTestState::$options = [
		'btcpay_gf_url' => 'https://btcpay.example',
		'btcpay_gf_api_key' => 'test-key',
		'btcpay_gf_store_id' => 'store-a',
	];
	$raceOrder = new WC_Order();
	$raceOrder->status = 'pending';
	$raceOrder->meta = [];
	$raceOrder->total = '100.00';
	$raceOrder->currency = 'USD';
	WebhookProcessingState::$wcGetOrder = $raceOrder;
	CurlClient::$createdInvoiceData = ['id' => 'invoice-created', 'amount' => '100.00', 'currency' => 'USD', 'checkoutLink' => 'https://pay.example/i/created'];
	CurlClient::$midRequestHook = static function () use ($raceOrder) { $raceOrder->total = '150.00'; };
	$raceGateway = new WebhookProcessingGateway();
	$raceGateway->createInvoice($raceOrder);
	checkSame('total:100.00:USD', $raceOrder->meta['BTCPay_amount_basis'] ?? '', 'Snapshot basis is captured before the API request, not re-computed after');
	checkSame('100.00|USD|total:100.00:USD', $raceOrder->meta['BTCPay_snapshot_invoice-created'] ?? '', 'Per-invoice snapshot is written at creation');
	CurlClient::$midRequestHook = null;
	CurlClient::$createdInvoiceData = null;
	WebhookProcessingState::$wcGetOrder = null;

	echo "PASS: method/signature rejection, verification failures, recovery, duplicates and legacy acknowledgement behavior\n";
}
