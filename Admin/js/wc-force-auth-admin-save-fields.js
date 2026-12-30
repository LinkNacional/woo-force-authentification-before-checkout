/**
 * Saves a plugin settings screen via Ajax and gives feedback with SweetAlert2.
 *
 * @package WcForceAuth
 */
(function ($) {
	'use strict';

	function showError(message) {
		var i18n = (window.wcForceAuthSettings && window.wcForceAuthSettings.i18n) || {};

		window.Swal.fire({
			icon: 'error',
			title: 'Error',
			text: message || i18n.error || 'An error occurred while saving the settings.',
		});
	}

	/**
	 * Saves the whole settings form via Ajax.
	 *
	 * Exposed as `window.wcForceAuthSaveSettings` so other actions on the same
	 * screen (the "Send test" button) persist the form before needing the stored
	 * values. The endpoint reads the saved options, not what is on screen.
	 *
	 * @param {Object} [options]        Options.
	 * @param {boolean} [options.silent] Skip the success alert.
	 * @return {jQuery.Deferred|null} Promise for the save request, or null when
	 *                                the form is invalid or the security data is missing.
	 */
	window.wcForceAuthSaveSettings = function (options) {
		options = options || {};

		var config = window.wcForceAuthSettings || {};
		var form = document.getElementById('wcfa-settings-form');

		// Native HTML5 validation first.
		if (form && form.checkValidity && !form.checkValidity()) {
			var invalid = form.querySelector(':invalid');
			if (invalid) {
				invalid.scrollIntoView({ block: 'center' });
				setTimeout(function () {
					invalid.reportValidity();
				}, 200);
			}
			return null;
		}

		if (!config.action || !config.nonce) {
			showError(config.i18n ? config.i18n.security : null);
			return null;
		}

		var prefix = config.prefix || 'wc_force_auth_';
		var settings = {};

		$(form).find('[name^="' + prefix + '"]').each(function () {
			var name = $(this).attr('name');
			var type = $(this).attr('type');

			if (type === 'checkbox') {
				settings[name] = $(this).is(':checked') ? 'yes' : 'no';
			} else if (type === 'radio') {
				if ($(this).is(':checked')) {
					settings[name] = $(this).val();
				}
			} else {
				settings[name] = $(this).val();
			}
		});

		var formData = new FormData();
		formData.append('action', config.action);
		formData.append('_ajax_nonce', config.nonce);
		formData.append('settings', JSON.stringify(settings));

		var request = $.ajax({
			url: config.ajaxUrl || window.ajaxurl,
			type: 'POST',
			data: formData,
			processData: false,
			contentType: false,
		});

		request
			.done(function (response) {
				if (!options.silent && response && response.success) {
					window.Swal.fire({
						icon: 'success',
						title: (response.data && response.data.message) || (config.i18n && config.i18n.saved) || 'Saved!',
					});
				}
			})
			.fail(function (xhr) {
				if (!options.silent) {
					var message = xhr.responseJSON && xhr.responseJSON.data ? xhr.responseJSON.data.message : null;
					showError(message);
				}
			});

		return request;
	};

	$(document).on('click', '.admin-layout-submit-wrapper button', function (e) {
		e.preventDefault();

		var $button = $(this);
		var request = window.wcForceAuthSaveSettings({ silent: true });

		if (!request) {
			return;
		}

		$button.prop('disabled', true);

		request
			.done(function (response) {
				if (response && response.success) {
					var config = window.wcForceAuthSettings || {};
					window.Swal.fire({
						icon: 'success',
						title: (response.data && response.data.message) || (config.i18n && config.i18n.saved) || 'Saved!',
					});
				} else {
					showError(response && response.data ? response.data.message : null);
				}
			})
			.fail(function (xhr) {
				var message = xhr.responseJSON && xhr.responseJSON.data ? xhr.responseJSON.data.message : null;
				showError(message);
			})
			.always(function () {
				$button.prop('disabled', false);
			});
	});

	// Avoid accidental submits via Enter inside the settings form.
	$(document).on('keydown', '#wcfa-settings-form', function (e) {
		if (e.key === 'Enter' && e.target && e.target.tagName !== 'TEXTAREA') {
			e.preventDefault();
		}
	});

	// Joined fields controlled by a parent field:
	//  - data-wcfa-show-when="custom": show the child only when the parent value
	//    matches (used by the URL fields hidden behind a "Custom" mode).
	//  - data-wcfa-dim-when="no": dim the child when the parent value matches
	//    (used by the "Display" Show/Hide toggles). The input is NOT actually
	//    disabled — a real `disabled` would drop its value from the POST.
	$(function () {
		var appliers = [];

		$('[data-wcfa-controlled-by]').each(function () {
			var $child = $(this);
			var name = $child.attr('data-wcfa-controlled-by');
			var $parent = $('[name="' + name + '"]');

			if (!$parent.length || !name) {
				return;
			}

			var showWhen = $child.attr('data-wcfa-show-when');
			var dimWhen = $child.attr('data-wcfa-dim-when');
			var warningWhen = $child.attr('data-wcfa-warning-when');

			function currentValue() {
				var $checked = $parent.filter(':checked');
				if ($checked.length) {
					return $checked.val();
				}
				return $parent.val();
			}

			function apply() {
				var value = currentValue();

				// The controller may itself be hidden by another choice (the Cloud
				// blocks hang off the SMTP source, which only exists under
				// Authenticated SMTP). A hidden controller hides its dependents too,
				// or they would show up under WordPress default just because the
				// stored source is still "cloud".
				//
				// Only the inline display counts: the tabs hide the whole block
				// through CSS, and this script runs before the tab script opens the
				// requested tab — asking the layout instead would read a visible
				// controller as hidden and hide everything under it.
				var $controller = $parent.first().closest('.admin-layout-field-parent-flex');
				var controllerHidden = $controller.length && 'none' === $controller[0].style.display;

				if (typeof showWhen !== 'undefined') {
					$child.toggle(value === showWhen && !controllerHidden);
				}
				if (typeof dimWhen !== 'undefined') {
					$child.toggleClass('wcfa-child--disabled', value === dimWhen);
				}
				if (typeof warningWhen !== 'undefined') {
					var visible = value === warningWhen;
					$child.prop('hidden', !visible).toggle(visible);
				}
			}

			$parent.on('change', apply);
			appliers.push(apply);
			apply();
		});

		// A controller toggled by another field (mail_delivery toggles the SMTP
		// source) must re-run the dependents too, even when its own value did not
		// change. Order matters: a parent applies before its dependents, so the
		// second pass sees the controller already hidden.
		$('#wcfa-settings-form').on('change', function () {
			appliers.forEach(function (apply) {
				apply();
			});
			appliers.forEach(function (apply) {
				apply();
			});
		});
	});
})(jQuery);
