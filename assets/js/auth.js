(function ($) {
	'use strict';

	var ECSAuthForm = {

		init: function () {
			this.$form      = $('#ecs-auth-form');
			this.$email     = $('#ecs-auth-email');
			this.$submit    = $('#ecs-auth-submit');
			this.$error     = $('#ecs-auth-error');

			if (!this.$form.length) {
				return;
			}

			this.bindEvents();
			this.$email.trigger('focus');
		},

		bindEvents: function () {
			this.$form.on('submit', this.handleSubmit.bind(this));
		},

		/* --------------------------------------------------
		 * Submit email — a match logs the shopper in and
		 * returns the shop URL to land on.
		 * ------------------------------------------------ */

		handleSubmit: function (e) {
			e.preventDefault();

			var email = $.trim(this.$email.val());

			// Basic client-side validation.
			if (!email || !this.isValidEmail(email)) {
				this.showError(ecsAuth.i18n.invalidEmail);
				return;
			}

			this.hideError();
			this.$submit.prop('disabled', true).text(ecsAuth.i18n.sending);

			var self = this;

			$.post(ecsAuth.ajaxUrl, {
				action: 'ecs_verify_email',
				nonce:  ecsAuth.nonce,
				email:  email
			}, function (response) {
				if (response.success && response.data && response.data.redirect) {
					// Keep the button disabled: the auth cookie is already set,
					// so the only thing left is the navigation. Re-enabling it
					// would invite a second submit against a spent session.
					window.location.href = response.data.redirect;
					return;
				}

				self.$submit.prop('disabled', false).text(ecsAuth.i18n.verify);
				self.showError((response.data && response.data.message) || ecsAuth.i18n.error);

				// Not a shopper account: the invite does not log it in. Offer
				// the normal login, which returns the visitor to the shop.
				if (response.data && response.data.login_url) {
					self.$error.append(
						$('<a>').addClass('ecs-auth-login-link').attr('href', response.data.login_url).text(ecsAuth.i18n.logIn)
					);
				}
			}).fail(function () {
				self.$submit.prop('disabled', false).text(ecsAuth.i18n.verify);
				self.showError(ecsAuth.i18n.error);
			});
		},

		/* --------------------------------------------------
		 * Error display
		 * ------------------------------------------------ */

		showError: function (message) {
			this.$error.text(message).slideDown(150);
		},

		hideError: function () {
			this.$error.slideUp(150);
		},

		/* --------------------------------------------------
		 * Helpers
		 * ------------------------------------------------ */

		isValidEmail: function (email) {
			return /^[^\s@]+@[^\s@]+\.[^\s@]+$/.test(email);
		}
	};

	$(document).ready(function () {
		ECSAuthForm.init();
	});

})(jQuery);
