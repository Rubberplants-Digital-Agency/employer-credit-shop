/**
 * Reusable admin modal — drop-in replacement for window.confirm/prompt with
 * styling, type-to-confirm verification, and optional embedded fields.
 *
 * Usage:
 *   ECSModal.confirm({
 *       title:        'Close shop',
 *       body:         'HTML string — emphasise with <strong>…</strong>',
 *       danger:       true,
 *       confirmLabel: 'Close shop',
 *       cancelLabel:  'Cancel',
 *       requireType:  'Acme',                 // optional: type-to-confirm
 *       typeLabel:    'Type the shop name:',  // shown above the input
 *       fields: [                              // optional: extra inputs
 *           { type: 'checkbox', name: 'resend', label: 'Also send email', checked: true }
 *       ],
 *       onConfirm: function (values) {
 *           // values = { resend: true|false, ... }
 *           // Return a Promise to keep the modal open with a loading spinner
 *           // until it resolves (close) or rejects with a string (show error).
 *           return new Promise(function (resolve, reject) {
 *               // ...AJAX...
 *           });
 *       }
 *   });
 */
(function ($) {
	'use strict';

	var $overlay = null;

	function build() {
		if ($overlay && $overlay.length) {
			return $overlay;
		}
		$overlay = $(
			'<div class="ecs-modal-overlay" hidden>' +
				'<div class="ecs-modal" role="dialog" aria-modal="true" aria-labelledby="ecs-modal-title">' +
					'<header class="ecs-modal__header">' +
						'<h2 id="ecs-modal-title" class="ecs-modal__title"></h2>' +
						'<button type="button" class="ecs-modal__close" aria-label="Close">&times;</button>' +
					'</header>' +
					'<div class="ecs-modal__body">' +
						'<div class="ecs-modal__text"></div>' +
						'<div class="ecs-modal__fields"></div>' +
						'<div class="ecs-modal__type"></div>' +
						'<div class="ecs-modal__error" hidden></div>' +
					'</div>' +
					'<footer class="ecs-modal__footer">' +
						'<button type="button" class="ecs-modal__cancel button"></button>' +
						'<button type="button" class="ecs-modal__confirm button button-primary"></button>' +
					'</footer>' +
				'</div>' +
			'</div>'
		);
		$('body').append($overlay);
		return $overlay;
	}

	function closeModal() {
		if (!$overlay) return;
		$overlay.attr('hidden', true);
		$('body').removeClass('ecs-modal-open');
		$overlay.off('.ecsmodal');
		$overlay.find('*').off('.ecsmodal');
		$(document).off('keydown.ecsmodal');
	}

	function openModal(opts) {
		opts = opts || {};
		build();

		var $modal   = $overlay.find('.ecs-modal');
		var $confirm = $modal.find('.ecs-modal__confirm');
		var $cancel  = $modal.find('.ecs-modal__cancel');
		var $error   = $modal.find('.ecs-modal__error');

		$modal.toggleClass('ecs-modal--danger', !!opts.danger);
		$modal.removeClass('ecs-modal--loading');

		$modal.find('.ecs-modal__title').text(opts.title || '');
		$modal.find('.ecs-modal__text').html(opts.body || '');
		$cancel.text(opts.cancelLabel || 'Cancel');
		$confirm.text(opts.confirmLabel || 'OK');
		$error.hide().text('');

		// Extra fields (checkboxes only for now — extend if other types are needed).
		var $fields = $modal.find('.ecs-modal__fields').empty();
		(opts.fields || []).forEach(function (f) {
			if (f.type === 'checkbox') {
				var $row = $('<label class="ecs-modal__field"></label>');
				var $cb  = $('<input type="checkbox">').attr('name', f.name).prop('checked', !!f.checked);
				$row.append($cb).append($('<span></span>').text(f.label));
				$fields.append($row);
			}
		});

		// Type-to-confirm input.
		var $typeWrap  = $modal.find('.ecs-modal__type').empty();
		var $typeInput = null;
		if (opts.requireType) {
			$typeWrap.append($('<label class="ecs-modal__type-label"></label>').text(opts.typeLabel || 'Type to confirm:'));
			$typeInput = $('<input type="text" class="ecs-modal__type-input" autocomplete="off" spellcheck="false">');
			$typeWrap.append($typeInput);
		}

		function syncConfirmState() {
			if (opts.requireType) {
				$confirm.prop('disabled', ($typeInput.val() || '') !== opts.requireType);
			} else {
				$confirm.prop('disabled', false);
			}
		}
		syncConfirmState();
		if ($typeInput) {
			$typeInput.on('input.ecsmodal', syncConfirmState);
		}

		// Close interactions: overlay click, close button, cancel, Escape.
		$overlay.on('click.ecsmodal', function (e) {
			if (e.target === $overlay[0]) closeModal();
		});
		$modal.find('.ecs-modal__close').on('click.ecsmodal', closeModal);
		$cancel.on('click.ecsmodal', closeModal);
		$(document).on('keydown.ecsmodal', function (e) {
			if (e.key === 'Escape') closeModal();
		});

		// Confirm.
		$confirm.on('click.ecsmodal', function () {
			if ($confirm.prop('disabled')) return;

			var values = {};
			(opts.fields || []).forEach(function (f) {
				var $input = $fields.find('[name="' + f.name + '"]');
				if (f.type === 'checkbox') values[f.name] = $input.is(':checked');
			});

			var result;
			try {
				result = opts.onConfirm ? opts.onConfirm(values) : undefined;
			} catch (err) {
				closeModal();
				return;
			}

			// Promise: stay open with loading spinner; close on resolve, show error on reject.
			if (result && typeof result.then === 'function') {
				$modal.addClass('ecs-modal--loading');
				$confirm.prop('disabled', true);
				result.then(
					function () { closeModal(); },
					function (err) {
						$modal.removeClass('ecs-modal--loading');
						syncConfirmState();
						var msg = (typeof err === 'string') ? err : (err && err.message) || 'An error occurred.';
						$error.text(msg).show();
					}
				);
			} else if (result !== false) {
				closeModal();
			}
		});

		$overlay.removeAttr('hidden');
		$('body').addClass('ecs-modal-open');

		// Focus management.
		setTimeout(function () {
			if ($typeInput) {
				$typeInput.focus();
			} else {
				$cancel.focus();
			}
		}, 50);
	}

	window.ECSModal = {
		confirm: openModal,
		close:   closeModal
	};

})(jQuery);
