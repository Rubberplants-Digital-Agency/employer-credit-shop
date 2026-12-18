(function ($) {
	'use strict';

	// Inline shopping-cart SVG shown on the add-to-cart buttons (matches the
	// server-rendered markup in class-ecs-token-display.php).
	var ECS_CART_ICON = '<svg viewBox="0 0 24 24" width="18" height="18" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" focusable="false"><circle cx="9" cy="21" r="1"></circle><circle cx="20" cy="21" r="1"></circle><path d="M1 1h4l2.68 13.39a2 2 0 0 0 2 1.61h9.72a2 2 0 0 0 2-1.61L23 6H6"></path></svg>';

	var ECSShop = {

		currentPage: 1,

		init: function () {
			this.bindEvents();
			if ($('#ecs-products-grid').length) {
				this.loadProducts(1);
			}
			this.refreshDrawer();
		},

		/* --------------------------------------------------
		 * Event binding
		 * ------------------------------------------------ */

		bindEvents: function () {
			// Shop page: add to cart, filters, pagination.
			$(document).on('click', '.ecs-add-to-cart', this.addToCart.bind(this));
			$(document).on('click', '.ecs-filters__toggle', this.toggleCategoryBranch.bind(this));
			$(document).on('click', '.ecs-filters__item', this.selectCategory.bind(this));
			$('#ecs-price-slider').on('change', this.onPriceChange.bind(this));
			$('#ecs-price-slider').on('input', this.onPriceSlide.bind(this));
			$('#ecs-filters-apply').on('click', this.onApplyFilters.bind(this));
			$('#ecs-filters-clear').on('click', this.clearFilters.bind(this));
			$('#ecs-sort').on('change', this.onSortChange.bind(this));
			$(document).on('click', '.ecs-pagination__btn', this.onPageClick.bind(this));

			// Drawer open/close.
			$(document).on('click', '#ecs-header-balance', this.openDrawer.bind(this));
			$(document).on('click', '#ecs-drawer-close, #ecs-drawer-continue', this.closeDrawer.bind(this));
			$(document).on('click', '#ecs-drawer-overlay', this.closeDrawer.bind(this));
			$(document).on('keydown', this.onKeyDown.bind(this));

			// Drawer item actions (delegated — body HTML gets swapped on refresh).
			$(document).on('click', '.ecs-drawer__qty-btn', this.onQtyClick.bind(this));
			$(document).on('click', '.ecs-drawer__item-remove', this.onRemoveClick.bind(this));
			$(document).on('click', '#ecs-drawer-donate', this.donateRemainder.bind(this));

			// "Empty cart & shop here" button on the cross-shop notice.
			$(document).on('click', '#ecs-empty-cart-btn', this.emptyCart.bind(this));

			// Block checkout navigation while the cart isn't a valid balance.
			$(document).on('click', '.ecs-drawer__checkout.is-disabled', function (e) { e.preventDefault(); });

			// WC triggers refresh.
			$(document.body).on('added_to_cart removed_from_cart updated_cart_totals', this.refreshDrawer.bind(this));

			// Single-product add-to-cart — intercept the form submit so Flatsome's
			// off-canvas doesn't open. Capture phase guarantees we run before any
			// bubble-phase handler regardless of script load order.
			var self = this;
			document.addEventListener('submit', function (e) {
				var target = e.target;
				if (!target || target.nodeType !== 1 || !target.matches('form.cart')) return;
				self.onProductFormSubmit(e);
			}, true);
		},

		/* --------------------------------------------------
		 * Drawer: open / close / refresh
		 * ------------------------------------------------ */

		openDrawer: function (e) {
			if (e) e.preventDefault();
			$('#ecs-drawer, #ecs-drawer-overlay').addClass('is-open').attr('aria-hidden', 'false');
			$('body').addClass('ecs-drawer-open');
		},

		closeDrawer: function (e) {
			if (e) e.preventDefault();
			$('#ecs-drawer, #ecs-drawer-overlay').removeClass('is-open').attr('aria-hidden', 'true');
			$('body').removeClass('ecs-drawer-open');
		},

		onKeyDown: function (e) {
			if (e.key === 'Escape' && $('#ecs-drawer').hasClass('is-open')) {
				this.closeDrawer();
			}
		},

		refreshDrawer: function () {
			$.post(ecsShop.ajaxUrl, {
				action:  'ecs_get_drawer_state',
				nonce:   ecsShop.nonce,
				shop_id: ecsShop.shopId || 0
			}, function (r) {
				if (r && r.success) ECSShop.applyState(r.data);
			});
		},

		applyState: function (d) {
			// Drawer body.
			$('#ecs-drawer-body').html(d.body_html);

			// Drawer header + footer numbers.
			var itemLabel = (d.count === 1) ? ecsShop.i18n.item : ecsShop.i18n.items;
			$('#ecs-drawer-count').text(d.count + ' ' + itemLabel);
			$('#ecs-drawer-remaining').text(d.remaining);
			$('#ecs-drawer-balance').text(d.balance);
			$('#ecs-drawer-bar').css('width', d.remaining_pct + '%');

			var totalLabel = (d.cart_tokens === 1) ? ecsShop.i18n.credit : ecsShop.i18n.credits;
			$('#ecs-drawer-total-value').text(d.cart_tokens + ' ' + totalLabel);

			// Checkout button state: require a balanced, non-empty cart.
			var checkoutDisabled = (d.remaining !== 0) || (d.count === 0);
			$('#ecs-drawer-checkout')
				.toggleClass('is-disabled', checkoutDisabled)
				.attr('aria-disabled', checkoutDisabled ? 'true' : 'false');

			// Shop page: header balance + sidebar stats + progress bar.
			$('#ecs-header-balance-text').text(
				d.remaining + ' / ' + d.balance + ' ' + ecsShop.i18n.tokensRemaining
			);
			$('#ecs-stat-total').text(d.balance);
			$('#ecs-stat-spent').text(d.cart_tokens);
			$('#ecs-stat-remaining').text(d.remaining);
			var spentPct = d.balance > 0 ? Math.min(100, Math.round((d.cart_tokens / d.balance) * 100)) : 0;
			$('#ecs-progress-fill').css('width', spentPct + '%');
			$('#ecs-progress-text').text(d.cart_tokens + ' ' + ecsShop.i18n.spent);
		},

		/* --------------------------------------------------
		 * Drawer: qty stepper / remove / donate
		 * ------------------------------------------------ */

		onQtyClick: function (e) {
			e.preventDefault();
			var $btn  = $(e.currentTarget);
			var key   = $btn.data('key');
			var delta = parseInt($btn.data('delta'), 10);
			var $val  = $btn.siblings('.ecs-drawer__qty-value');
			var next  = Math.max(0, parseInt($val.text(), 10) + delta);

			$btn.prop('disabled', true);
			$.post(ecsShop.ajaxUrl, {
				action:        'ecs_update_cart_qty',
				nonce:         ecsShop.nonce,
				cart_item_key: key,
				quantity:      next,
				shop_id:       ecsShop.shopId || 0
			}, function (r) {
				if (r && r.success) {
					ECSShop.applyState(r.data);
					$(document.body).trigger('wc_fragment_refresh');
				}
			}).always(function () { $btn.prop('disabled', false); });
		},

		onRemoveClick: function (e) {
			e.preventDefault();
			var $btn = $(e.currentTarget);
			var key  = $btn.data('key');
			$btn.prop('disabled', true);

			$.post(ecsShop.ajaxUrl, {
				action:        'ecs_remove_cart_item',
				nonce:         ecsShop.nonce,
				cart_item_key: key,
				shop_id:       ecsShop.shopId || 0
			}, function (r) {
				if (r && r.success) {
					ECSShop.applyState(r.data);
					$(document.body).trigger('wc_fragment_refresh');
				}
			}).always(function () { $btn.prop('disabled', false); });
		},

		emptyCart: function (e) {
			e.preventDefault();
			var $btn = $(e.currentTarget);
			$btn.prop('disabled', true);

			$.post(ecsShop.ajaxUrl, {
				action:  'ecs_empty_cart',
				nonce:   ecsShop.nonce,
				shop_id: ecsShop.shopId || 0
			}, function (r) {
				if (r && r.success) {
					// Cart shop is now released; reload so the page renders
					// as "this shop, empty cart" without the cross-shop notice.
					window.location.reload();
				} else {
					$btn.prop('disabled', false);
				}
			}).fail(function () { $btn.prop('disabled', false); });
		},

		donateRemainder: function (e) {
			e.preventDefault();
			var $btn = $(e.currentTarget);
			$btn.prop('disabled', true).text(ecsShop.i18n.donating);

			var charityId = $('input[name="ecs-charity-choice"]:checked').val() || '';

			$.post(ecsShop.ajaxUrl, {
				action:     'ecs_donate_remainder',
				nonce:      ecsShop.nonce,
				charity_id: charityId
			}, function (r) {
				if (r && r.success) {
					ECSShop.refreshDrawer();
					$(document.body).trigger('wc_fragment_refresh');
				} else {
					$btn.prop('disabled', false).text(ecsShop.i18n.donate);
				}
			});
		},

		/* --------------------------------------------------
		 * Shop page: product grid
		 * ------------------------------------------------ */

		loadProducts: function (page) {
			var self     = this;
			var $grid    = $('#ecs-products-grid');
			var category = $('.ecs-filters__item--active').data('category') || 'all';
			var maxPrice = parseInt($('#ecs-price-slider').val(), 10) || 0;
			var sort     = $('#ecs-sort').val() || 'name_asc';

			this.currentPage = page;
			$grid.css('opacity', '0.5');

			$.post(ecsShop.ajaxUrl, {
				action:    'ecs_load_products',
				nonce:     ecsShop.nonce,
				shop_id:   ecsShop.shopId,
				page:      page,
				category:  category,
				max_price: maxPrice,
				sort:      sort
			}, function (response) {
				$grid.css('opacity', '1');

				if (!response.success) return;

				var d = response.data;

				if (d.html) {
					$grid.html(d.html);
				} else {
					$grid.html('<div class="ecs-no-results">' + ecsShop.i18n.noResults + '</div>');
				}

				$('#ecs-products-count').text(d.total + ' ' + (d.total === 1 ? ecsShop.i18n.item : ecsShop.i18n.items));

				if (category !== 'all') {
					var catName = $('.ecs-filters__item--active .ecs-filters__item-label').clone().children().remove().end().text().trim();
					$('#ecs-products-title').text(catName);
				} else {
					$('#ecs-products-title').text(ecsShop.i18n.allProducts);
				}

				self.renderPagination(d.page, d.pages);

				if (page > 1) {
					$('html, body').animate({
						scrollTop: $('.ecs-products__header').offset().top - 80
					}, 300);
				}
			}).fail(function () {
				$grid.css('opacity', '1');
			});
		},

		renderPagination: function (current, total) {
			var $pag = $('#ecs-pagination');
			if (total <= 1) { $pag.empty(); return; }

			var html  = '';
			var start = Math.max(1, current - 2);
			var end   = Math.min(total, current + 2);

			if (current > 1) {
				html += '<button type="button" class="ecs-pagination__btn ecs-pagination__prev" data-page="' + (current - 1) + '">&laquo;</button>';
			}
			if (start > 1) {
				html += '<button type="button" class="ecs-pagination__btn" data-page="1">1</button>';
				if (start > 2) html += '<span class="ecs-pagination__dots">&hellip;</span>';
			}
			for (var i = start; i <= end; i++) {
				var active = (i === current) ? ' ecs-pagination__btn--active' : '';
				html += '<button type="button" class="ecs-pagination__btn' + active + '" data-page="' + i + '">' + i + '</button>';
			}
			if (end < total) {
				if (end < total - 1) html += '<span class="ecs-pagination__dots">&hellip;</span>';
				html += '<button type="button" class="ecs-pagination__btn" data-page="' + total + '">' + total + '</button>';
			}
			if (current < total) {
				html += '<button type="button" class="ecs-pagination__btn ecs-pagination__next" data-page="' + (current + 1) + '">&raquo;</button>';
			}

			$pag.html(html);
		},

		onPageClick: function (e) {
			e.preventDefault();
			var page = $(e.currentTarget).data('page');
			if (page && page !== this.currentPage) this.loadProducts(page);
		},

		selectCategory: function (e) {
			e.preventDefault();
			var $item       = $(e.currentTarget);
			var wasActive   = $item.hasClass('ecs-filters__item--active');
			var hasChildren = $item.hasClass('ecs-filters__item--has-children');

			// Clicking the already-active parent again just toggles its collapse state.
			if (wasActive && hasChildren) {
				var open = !$item.hasClass('is-open');
				$item.toggleClass('is-open', open);
				$item.find('> .ecs-filters__toggle').attr('aria-expanded', open ? 'true' : 'false');
				return; // don't re-filter — already filtered to this cat.
			}

			$('.ecs-filters__item').removeClass('ecs-filters__item--active');
			$item.addClass('ecs-filters__item--active');

			// Newly selected parent: auto-expand.
			if (hasChildren && !$item.hasClass('is-open')) {
				$item.addClass('is-open');
				$item.find('> .ecs-filters__toggle').attr('aria-expanded', 'true');
			}

			this.loadProducts(1);
		},

		toggleCategoryBranch: function (e) {
			e.preventDefault();
			e.stopPropagation();
			var $btn  = $(e.currentTarget);
			var $item = $btn.closest('.ecs-filters__item');
			var open  = !$item.hasClass('is-open');
			$item.toggleClass('is-open', open);
			$btn.attr('aria-expanded', open ? 'true' : 'false');
		},

		onPriceSlide: function () {
			$('#ecs-price-display').text($('#ecs-price-slider').val());
		},

		onPriceChange: function () {
			$('#ecs-price-display').text($('#ecs-price-slider').val());
			this.loadProducts(1);
		},

		onApplyFilters: function () { this.loadProducts(1); },

		onSortChange: function () { this.loadProducts(1); },

		clearFilters: function () {
			$('.ecs-filters__item').removeClass('ecs-filters__item--active');
			$('.ecs-filters__item[data-category="all"]').addClass('ecs-filters__item--active');
			var $slider = $('#ecs-price-slider');
			if ($slider.length) {
				$slider.val($slider.attr('max'));
				$('#ecs-price-display').text($slider.attr('max'));
			}
			this.loadProducts(1);
		},

		/* --------------------------------------------------
		 * Add to cart
		 * ------------------------------------------------ */

		onProductFormSubmit: function (e) {
			var $form = $(e.target);
			var $btn  = $form.find('button[name="add-to-cart"]');
			if (!$btn.length) return;

			e.preventDefault();
			e.stopImmediatePropagation();

			var self      = this;
			var productId = $btn.val();

			var params = $form.serializeArray().filter(function (p) {
				return p.name !== 'add-to-cart';
			});
			params.push({ name: 'action', value: 'woocommerce_add_to_cart' });
			params.push({ name: 'product_id', value: productId });

			$btn.prop('disabled', true).addClass('loading');

			$.post(ecsShop.ajaxUrl, $.param(params), function (response) {
				$btn.prop('disabled', false).removeClass('loading');

				if (response && response.error) {
					if (response.product_url) {
						window.location.href = response.product_url;
					}
					return;
				}

				self.refreshDrawer();
				self.openDrawer();
				$(document.body).trigger('wc_fragment_refresh');
			}).fail(function () {
				$btn.prop('disabled', false).removeClass('loading');
			});
		},

		addToCart: function (e) {
			e.preventDefault();

			var self      = this;
			var $btn      = $(e.currentTarget);
			var productId = $btn.data('product-id');

			if ($btn.prop('disabled') || $btn.hasClass('added')) return;

			$btn.prop('disabled', true).html('<span class="ecs-product-card__add-icon">…</span> <span class="ecs-product-card__label">' + ecsShop.i18n.adding + '</span>');

			$.post(ecsShop.ajaxUrl, {
				action:     'woocommerce_add_to_cart',
				product_id: productId,
				quantity:   1
			}, function (response) {
				// WC surfaces server-side rejections (like our cart-isolation
				// notice) as {error: true, product_url: '…'} — mirror the
				// single-product-form handler so the grid button doesn't
				// falsely claim success.
				if (response && response.error) {
					$btn.prop('disabled', false)
						.html('<span class="ecs-product-card__add-icon">' + ECS_CART_ICON + '</span> <span class="ecs-product-card__label">' + ecsShop.i18n.addToCart + '</span>');
					if (response.product_url) {
						window.location.href = response.product_url;
					}
					return;
				}

				$btn.html('<span class="ecs-product-card__add-icon">&#10003;</span> <span class="ecs-product-card__label">' + ecsShop.i18n.added + '</span>').addClass('added');

				setTimeout(function () {
					$btn.prop('disabled', false).removeClass('added')
						.html('<span class="ecs-product-card__add-icon">' + ECS_CART_ICON + '</span> <span class="ecs-product-card__label">' + ecsShop.i18n.addToCart + '</span>');
				}, 1500);

				self.refreshDrawer();
				self.openDrawer();
				$(document.body).trigger('wc_fragment_refresh');
			}).fail(function () {
				$btn.prop('disabled', false)
					.html('<span class="ecs-product-card__add-icon">' + ECS_CART_ICON + '</span> <span class="ecs-product-card__label">' + ecsShop.i18n.addToCart + '</span>');
			});
		}
	};

	$(document).ready(function () { ECSShop.init(); });

})(jQuery);
