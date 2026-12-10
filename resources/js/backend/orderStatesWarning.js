jQuery(document).ready(function($) {
	var processingSelect = $('select[name="btcpay_gf_order_states[Processing]"]');
	var defaultValue = 'wc-on-hold';
	var warningId = 'btcpay-processing-state-warning';

	function updateWarning() {
		$('#' + warningId).remove();

		// Order-status protection is always enforced, so mapping the Processing event
		// to a paid status means that status also occurs on unpaid orders.
		if (processingSelect.length && processingSelect.val() !== defaultValue) {
			var warning = '<div id="' + warningId + '" class="btcpay-processing-warning" style="color: #d63638; margin-top: 5px;">' +
				BTCPayOrderStatesWarning.warningText +
				'</div>';
			processingSelect.after(warning);
		}
	}

	processingSelect.on('change', updateWarning);

	// Check on page load.
	updateWarning();
});
