(function ($) {
	'use strict';

	var ECSInvites = {

		init: function () {
			this.bindEvents();
			this.loadInvites();
		},

		/* --------------------------------------------------
		 * Event binding
		 * ------------------------------------------------ */

		bindEvents: function () {
			$('#ecs-send-invites').on('click', this.sendInvites.bind(this));
			$('#ecs-send-emails').on('change', this.toggleButtonLabel.bind(this));
			$('#ecs-save-invite-message').on('click', this.saveInviteMessage.bind(this));
			$(document).on('click', '.ecs-resend-invite', this.resendInvite.bind(this));
			$(document).on('click', '.ecs-delete-invite', this.deleteInvite.bind(this));
			$(document).on('click', '.ecs-revoke-invite', this.revokeInvite.bind(this));
			$(document).on('click', '.ecs-reset-invite', this.resetInvite.bind(this));
			$(document).on('click', '.ecs-filter-links a', this.filterInvites.bind(this));
		},

		saveInviteMessage: function (e) {
			e.preventDefault();

			var $btn   = $(e.currentTarget);
			var $saved = $('#ecs-invite-message-saved');

			$btn.prop('disabled', true);

			$.post(ecsAdmin.ajaxUrl, {
				action:  'ecs_save_invite_message',
				nonce:   ecsAdmin.nonce,
				shop_id: ecsAdmin.shopId,
				message: $('#ecs-invite-message').val()
			}, function (response) {
				$btn.prop('disabled', false);
				if (response.success) {
					$saved.fadeIn(200);
					setTimeout(function () {
						$saved.fadeOut(300);
					}, 2000);
				}
			}).fail(function () {
				$btn.prop('disabled', false);
			});
		},

		toggleButtonLabel: function () {
			var label = $('#ecs-send-emails').is(':checked')
				? ecsAdmin.i18n.saveAndSend
				: ecsAdmin.i18n.saveOnly;
			$('#ecs-send-invites').text(label);
		},

		/* --------------------------------------------------
		 * Load invites via AJAX
		 * ------------------------------------------------ */

		loadInvites: function () {
			var self = this;
			var $container = $('#ecs-invites-list');

			$container.addClass('ecs-loading');

			$.post(ecsAdmin.ajaxUrl, {
				action:  'ecs_load_invites',
				nonce:   ecsAdmin.nonce,
				shop_id: ecsAdmin.shopId
			}, function (response) {
				$container.removeClass('ecs-loading');
				if (response.success) {
					$container.html(response.data.html);
					self.updateStatsBar(response.data.counts);
				}
			}).fail(function () {
				$container.removeClass('ecs-loading');
			});
		},

		/* --------------------------------------------------
		 * Create / send invites
		 * ------------------------------------------------ */

		sendInvites: function (e) {
			e.preventDefault();

			var self      = this;
			var $btn      = $(e.currentTarget);
			var $textarea = $('#ecs-invite-emails');
			var raw       = $textarea.val().trim();

			if (!raw) {
				return;
			}

			var sendEmails = $('#ecs-send-emails').is(':checked') ? 1 : 0;

			$btn.prop('disabled', true).text(ecsAdmin.i18n.sending);
			$('#ecs-invites-list').addClass('ecs-loading');

			$.post(ecsAdmin.ajaxUrl, {
				action:      'ecs_create_invites',
				nonce:       ecsAdmin.nonce,
				shop_id:     ecsAdmin.shopId,
				emails:      raw,
				send_emails: sendEmails
			}, function (response) {
				$btn.prop('disabled', false).text(($('#ecs-send-emails').is(':checked') ? ecsAdmin.i18n.saveAndSend : ecsAdmin.i18n.saveOnly));
				$('#ecs-invites-list').removeClass('ecs-loading');

				if (response.success) {
					$textarea.val('');
					var d = response.data;

					var parts = [];
					if (d.created > 0) {
						parts.push(d.created + ' ' + ecsAdmin.i18n.created);
					}
					if (d.skipped > 0) {
						parts.push(d.skipped + ' ' + ecsAdmin.i18n.skipped);
					}
					if (parts.length) {
						self.showNotice(parts.join(', ') + '.', 'success');
					}
					if (d.errors && d.errors.length) {
						self.showNotice(d.errors.join('<br>'), 'error');
					}

					self.loadInvites();
				} else {
					self.showNotice(response.data.message || ecsAdmin.i18n.error, 'error');
				}
			}).fail(function () {
				$btn.prop('disabled', false).text(($('#ecs-send-emails').is(':checked') ? ecsAdmin.i18n.saveAndSend : ecsAdmin.i18n.saveOnly));
				$('#ecs-invites-list').removeClass('ecs-loading');
				self.showNotice(ecsAdmin.i18n.error, 'error');
			});
		},

		/* --------------------------------------------------
		 * Resend a single invite
		 * ------------------------------------------------ */

		resendInvite: function (e) {
			e.preventDefault();

			if (!confirm(ecsAdmin.i18n.confirmResend)) {
				return;
			}

			var self     = this;
			var $btn     = $(e.currentTarget);
			var inviteId = $btn.data('id');

			$btn.prop('disabled', true);

			$.post(ecsAdmin.ajaxUrl, {
				action:    'ecs_resend_invite',
				nonce:     ecsAdmin.nonce,
				invite_id: inviteId
			}, function (response) {
				$btn.prop('disabled', false);
				if (response.success) {
					self.showNotice(ecsAdmin.i18n.resent, 'success');
				} else {
					self.showNotice(response.data.message || ecsAdmin.i18n.error, 'error');
				}
			}).fail(function () {
				$btn.prop('disabled', false);
				self.showNotice(ecsAdmin.i18n.error, 'error');
			});
		},

		/* --------------------------------------------------
		 * Delete a single invite
		 * ------------------------------------------------ */

		deleteInvite: function (e) {
			e.preventDefault();

			if (!confirm(ecsAdmin.i18n.confirmDelete)) {
				return;
			}

			var self     = this;
			var $btn     = $(e.currentTarget);
			var inviteId = $btn.data('id');
			var $row     = $btn.closest('tr');

			$btn.prop('disabled', true);

			$.post(ecsAdmin.ajaxUrl, {
				action:    'ecs_delete_invite',
				nonce:     ecsAdmin.nonce,
				invite_id: inviteId
			}, function (response) {
				if (response.success) {
					$row.fadeOut(300, function () {
						$(this).remove();
					});
					self.updateStatsBar(response.data.counts);
				} else {
					$btn.prop('disabled', false);
					self.showNotice(response.data.message || ecsAdmin.i18n.error, 'error');
				}
			}).fail(function () {
				$btn.prop('disabled', false);
				self.showNotice(ecsAdmin.i18n.error, 'error');
			});
		},

		/* --------------------------------------------------
		 * Revoke an active invite
		 * ------------------------------------------------ */

		revokeInvite: function (e) {
			e.preventDefault();

			if (!confirm(ecsAdmin.i18n.confirmRevoke)) {
				return;
			}

			var self     = this;
			var $btn     = $(e.currentTarget);
			var inviteId = $btn.data('id');

			$btn.prop('disabled', true);

			$.post(ecsAdmin.ajaxUrl, {
				action:    'ecs_revoke_invite',
				nonce:     ecsAdmin.nonce,
				invite_id: inviteId
			}, function (response) {
				if (response.success) {
					self.showNotice(ecsAdmin.i18n.revoked, 'success');
					self.updateStatsBar(response.data.counts);
					self.loadInvites();
				} else {
					$btn.prop('disabled', false);
					self.showNotice(response.data.message || ecsAdmin.i18n.error, 'error');
				}
			}).fail(function () {
				$btn.prop('disabled', false);
				self.showNotice(ecsAdmin.i18n.error, 'error');
			});
		},

		/* --------------------------------------------------
		 * Reset a completed invite
		 * ------------------------------------------------ */

		resetInvite: function (e) {
			e.preventDefault();

			var self     = this;
			var $btn     = $(e.currentTarget);
			var inviteId = $btn.data('id');

			if (!window.ECSModal) return;

			ECSModal.confirm({
				title:        ecsAdmin.i18n.resetTitle,
				body:         ecsAdmin.i18n.resetBody,
				danger:       true,
				confirmLabel: ecsAdmin.i18n.resetConfirmLabel,
				cancelLabel:  ecsAdmin.i18n.resetCancelLabel,
				fields: [
					{ type: 'checkbox', name: 'resend', label: ecsAdmin.i18n.resetResendLabel, checked: true }
				],
				onConfirm: function (values) {
					$btn.prop('disabled', true);
					return new Promise(function (resolve, reject) {
						$.post(ecsAdmin.ajaxUrl, {
							action:       'ecs_reset_invite',
							nonce:        ecsAdmin.nonce,
							invite_id:    inviteId,
							resend_email: values.resend ? 1 : 0
						}, function (response) {
							if (response.success) {
								self.showNotice(ecsAdmin.i18n.resetDone, 'success');
								self.updateStatsBar(response.data.counts);
								self.loadInvites();
								resolve();
							} else {
								$btn.prop('disabled', false);
								reject((response.data && response.data.message) || ecsAdmin.i18n.error);
							}
						}).fail(function () {
							$btn.prop('disabled', false);
							reject(ecsAdmin.i18n.error);
						});
					});
				}
			});
		},

		/* --------------------------------------------------
		 * Client-side status filter
		 * ------------------------------------------------ */

		filterInvites: function (e) {
			e.preventDefault();

			var $link  = $(e.currentTarget);
			var status = $link.data('status');

			$('.ecs-filter-links a').removeClass('current');
			$link.addClass('current');

			if (status === 'all') {
				$('.ecs-invites-table tbody tr').show();
			} else {
				$('.ecs-invites-table tbody tr').hide();
				$('.ecs-invites-table tbody tr[data-status="' + status + '"]').show();
			}
		},

		/* --------------------------------------------------
		 * UI helpers
		 * ------------------------------------------------ */

		updateStatsBar: function (counts) {
			if (!counts) return;
			$('#ecs-count-total').text(counts.total);
			$('#ecs-count-invited').text(counts.invited);
			$('#ecs-count-active').text(counts.active);
			$('#ecs-count-completed').text(counts.completed);
		},

		showNotice: function (message, type) {
			var $notice = $('<div class="ecs-notice ecs-notice--' + type + '">' + message + '</div>');
			$('#ecs-notices').prepend($notice);

			if (type === 'success') {
				setTimeout(function () {
					$notice.fadeOut(300, function () {
						$(this).remove();
					});
				}, 4000);
			}
		}
	};

	$(document).ready(function () {
		if ($('#ecs-invites-metabox').length) {
			ECSInvites.init();
		}
	});

})(jQuery);
