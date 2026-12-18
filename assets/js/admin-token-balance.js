/**
 * Quick-save the shop's credit balance and re-query the ACF relationship
 * fields so the budget filter re-runs against the new value — without
 * triggering a full post save.
 */
(function ($) {
	'use strict';

	if (typeof acf === 'undefined' || !window.ecsTokenBalance) return;

	$(document).on('click', '#ecs-save-token-balance', function (e) {
		e.preventDefault();

		var $btn   = $(this);
		var $saved = $('#ecs-token-balance-saved');
		var $input = $('.acf-field[data-key="field_ecs_token_balance"] input').first();
		if (!$input.length) return;

		var value         = parseInt($input.val(), 10) || 0;
		var originalLabel = $btn.text();

		$btn.prop('disabled', true).text(ecsTokenBalance.i18n.saving);

		$.post(ecsTokenBalance.ajaxUrl, {
			action:  'ecs_save_token_balance',
			nonce:   ecsTokenBalance.nonce,
			shop_id: ecsTokenBalance.shopId,
			balance: value
		}, function (response) {
			$btn.prop('disabled', false).text(originalLabel);

			if (!response.success) {
				alert((response.data && response.data.message) || ecsTokenBalance.i18n.error);
				return;
			}

			$saved.fadeIn(200);
			setTimeout(function () { $saved.fadeOut(300); }, 2500);

			// Force the ACF relationship fields to re-query their choices list
			// so the budget filter re-evaluates against the new balance.
			(ecsTokenBalance.relationshipKeys || []).forEach(function (key) {
				var fields = acf.getFields({ key: key });
				fields.forEach(function (f) {
					if (f && typeof f.fetch === 'function') {
						f.fetch();
					}
				});
			});
		}).fail(function () {
			$btn.prop('disabled', false).text(originalLabel);
			alert(ecsTokenBalance.i18n.error);
		});
	});

})(jQuery);
