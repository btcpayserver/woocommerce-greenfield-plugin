jQuery(document).ready(function($) {
	var processingSelect = $('select[name="btcpay_gf_order_states[Processing]"]');
	var protectOrdersCheckbox = $('#btcpay_gf_protect_order_status');
	var defaultValue = 'wc-on-hold';
	var warningId = 'btcpay-processing-state-warning';

	function updateWarning() {
		$('#' + warningId).remove();

		var warningText = '';
		if (protectOrdersCheckbox.length && !protectOrdersCheckbox.is(':checked')) {
			// Protection disabled: webhook events may change paid order statuses.
			warningText = BTCPayOrderStatesWarning.protectWarningText;
		} else if (processingSelect.val() !== defaultValue) {
			// Protection enabled and the Processing event maps to a non-default status.
			warningText = BTCPayOrderStatesWarning.warningText;
		}

		if (warningText) {
			var warning = '<div id="' + warningId + '" class="btcpay-processing-warning" style="color: #d63638; margin-top: 5px;">' +
				warningText +
				'</div>';
			processingSelect.after(warning);
		}
	}

	processingSelect.on('change', updateWarning);
	protectOrdersCheckbox.on('change', updateWarning);

	// Check on page load.
	updateWarning();
});
