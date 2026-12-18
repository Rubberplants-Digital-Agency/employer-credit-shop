/**
 * ACF Relationship helpers — "Add all visible" (choices pane) and
 * "Remove all" (values pane). Only attach to the field keys listed in
 * ecsAcfRelAddAll.keys.
 */
(function ($) {
	'use strict';

	if (typeof acf === 'undefined' || !window.ecsAcfRelAddAll) return;

	var targetKeys  = window.ecsAcfRelAddAll.keys || [];
	var label       = window.ecsAcfRelAddAll.label || 'Add all visible';
	var removeLabel = window.ecsAcfRelAddAll.removeLabel || 'Remove all';

	function shouldHandle($field) {
		return targetKeys.indexOf($field.data('key')) !== -1;
	}

	function injectAddAllButton(field) {
		var $field = field.$el;
		if (!shouldHandle($field)) return;
		if ($field.find('.ecs-add-all-btn').length) return;

		var $choices = $field.find('.choices').first();
		if (!$choices.length) return;

		var $actions = $choices.find('.acf-actions').first();
		if (!$actions.length) {
			$actions = $('<div class="acf-actions" />').prependTo($choices);
		}

		var $btn = $('<a href="#" class="acf-button button ecs-add-all-btn" style="margin-left:auto;"></a>')
			.text(label)
			.on('click', function (e) {
				e.preventDefault();

				var $values = $field.find('.values .values-list').first();
				if (!$values.length) return;

				var $items = $choices.find('.choices-list .acf-rel-item:visible');
				if (!$items.length) return;

				// Click each choice item that isn't already in the values list.
				$items.each(function () {
					var id = $(this).data('id');
					if (id == null) return;
					if ($values.find('.acf-rel-item[data-id="' + id + '"]').length) return;
					$(this).trigger('click');
				});
			});

		$actions.append($btn);
	}

	function injectRemoveAllButton(field) {
		var $field = field.$el;
		if (!shouldHandle($field)) return;
		if ($field.find('.ecs-remove-all-btn').length) return;

		var $values = $field.find('.values').first();
		if (!$values.length) return;

		var $actions = $values.find('.acf-actions').first();
		if (!$actions.length) {
			$actions = $('<div class="acf-actions" />').prependTo($values);
		}

		var $btn = $('<a href="#" class="acf-button button ecs-remove-all-btn" style="margin-left:auto;"></a>')
			.text(removeLabel)
			.on('click', function (e) {
				e.preventDefault();

				// Each value-list item carries its own remove icon; ACF binds the
				// removal handler on that icon (clicking the item label is a no-op).
				// Iterate in reverse so the list shrinks from the bottom up.
				var $removeIcons = $values.find('.values-list .acf-rel-item .acf-icon[data-name="remove_item"]');
				if (!$removeIcons.length) return;

				$($removeIcons.get().reverse()).each(function () {
					$(this).trigger('click');
				});
			});

		$actions.append($btn);
	}

	function inject(field) {
		injectAddAllButton(field);
		injectRemoveAllButton(field);
	}

	acf.addAction('ready_field/type=relationship', inject);
	acf.addAction('append_field/type=relationship', inject);
})(jQuery);
