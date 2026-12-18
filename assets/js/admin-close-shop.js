/**
 * Close shop button → ECSModal with type-the-shop-name verification.
 * On success: redirect to the Shops list (a transient-backed admin notice
 * renders there with the deletion/unlink counts).
 */
(function ($) {
	'use strict';

	if (!window.ecsCloseShop || !window.ECSModal) return;

	$(document).on('click', '#ecs-close-shop-btn', function (e) {
		e.preventDefault();

		var $box     = $('#ecs-close-shop-box');
		var shopId   = parseInt($box.data('shop-id'), 10) || 0;
		var shopName = String($box.data('shop-name') || '');

		if (!shopId || !shopName) return;

		ECSModal.confirm({
			title:        ecsCloseShop.i18n.title,
			body:         ecsCloseShop.i18n.body,
			danger:       true,
			confirmLabel: ecsCloseShop.i18n.confirmLabel,
			cancelLabel:  ecsCloseShop.i18n.cancelLabel,
			requireType:  shopName,
			typeLabel:    ecsCloseShop.i18n.typeLabel.replace('%s', shopName),
			onConfirm:    function () {
				return new Promise(function (resolve, reject) {
					$.post(ecsCloseShop.ajaxUrl, {
						action:  'ecs_close_shop',
						nonce:   ecsCloseShop.nonce,
						shop_id: shopId
					}, function (response) {
						if (response.success) {
							window.location.href = ecsCloseShop.listUrl;
							resolve();
						} else {
							reject((response.data && response.data.message) || ecsCloseShop.i18n.error);
						}
					}).fail(function () {
						reject(ecsCloseShop.i18n.error);
					});
				});
			}
		});
	});

})(jQuery);
