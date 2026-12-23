/**
 * "Importar Cloud SMTP": reads a .txt/.csv exported by the Link Nacional panel
 * and fills the SMTP fields, without saving anything by itself.
 *
 * Accepted shapes:
 *   host=smtp.linknacional.com.br          (key=value, one per line)
 *   smtp.linknacional.com.br               (one value per line, 4 lines)
 *   host;usuario;senha;porta  +  value row (CSV with header or without)
 *
 * @package WcForceAuth
 */
(function ($) {
	'use strict';

	var FIELDS = ['host', 'usuario', 'senha', 'porta'];
	var MAP = { host: 'smtp_host', usuario: 'smtp_user', user: 'smtp_user', senha: 'smtp_password', password: 'smtp_password', porta: 'smtp_port', port: 'smtp_port' };

	function normalizeKey(raw) {
		return String(raw || '')
			.trim()
			.toLowerCase()
			.replace(/[áàâã]/g, 'a')
			.replace(/[éê]/g, 'e')
			.replace(/[íî]/g, 'i')
			.replace(/[óô]/g, 'o')
			.replace(/[úû]/g, 'u')
			.replace(/[^a-z]/g, '');
	}

	function parse(content) {
		var out = {};
		var lines = String(content)
			.replace(/^\uFEFF/, '')
			.split(/\r\n|\n|\r/)
			.map(function (line) {
				return line.trim();
			})
			.filter(Boolean);

		if (!lines.length) {
			return out;
		}

		// key=value lines
		var kvHits = 0;
		lines.forEach(function (line) {
			var m = line.match(/^([^=:;]+)\s*[=:]\s*(.*)$/);
			if (!m) {
				return;
			}
			var key = normalizeKey(m[1]);
			if (MAP[key]) {
				out[MAP[key]] = m[2].trim().replace(/^["']|["']$/g, '');
				kvHits++;
			}
		});
		if (kvHits) {
			return out;
		}

		// CSV: header row names the columns (order-free)
		var first = lines[0].split(/[;,]/);
		if (lines.length > 1) {
			var headerKeys = first.map(normalizeKey);
			var isHeader = headerKeys.length && headerKeys.every(function (k) {
				return MAP[k] || (FIELDS.indexOf(k) !== -1);
			});

			if (isHeader) {
				var values = lines[1].split(/[;,]/);
				headerKeys.forEach(function (key, i) {
					if (MAP[key] && typeof values[i] !== 'undefined') {
						out[MAP[key]] = values[i].trim().replace(/^["']|["']$/g, '');
					}
				});
				return out;
			}
		}

		// Plain: one value per line, in the field order.
		var order = ['smtp_host', 'smtp_user', 'smtp_password', 'smtp_port'];
		lines.slice(0, order.length).forEach(function (line, i) {
			out[order[i]] = line.replace(/^["']|["']$/g, '');
		});

		return out;
	}

	$(document).on('click', '[data-wcfa-smtp-import]', function (e) {
		e.preventDefault();
		$(this).closest('.wcfa-smtp-import').find('.wcfa-smtp-import__file').trigger('click');
	});

	$(document).on('change', '.wcfa-smtp-import__file', function () {
		var input = this;
		var $wrap = $(input).closest('.wcfa-smtp-import');
		var $status = $wrap.find('.wcfa-smtp-import__status');
		var file = input.files && input.files[0];

		if (!file) {
			return;
		}

		var reader = new FileReader();

		reader.onload = function () {
			var values = parse(reader.result);
			var filled = 0;
			var prefix = (window.wcForceAuthSettings && window.wcForceAuthSettings.prefix) || 'wc_force_auth_otp_';

			Object.keys(values).forEach(function (key) {
				var $field = $('[name="' + prefix + key + '"]');
				if (!$field.length || '' === values[key]) {
					return;
				}
				$field.val(values[key]).trigger('change');
				filled++;
			});

			$status
				.removeClass('is-error')
				.text(filled ? file.name + ' — ' + filled + ' campo(s) preenchido(s). Revise e clique em "Salvar alterações".' : 'Nenhum campo reconhecido no arquivo.');

			input.value = '';
		};

		reader.onerror = function () {
			$status.addClass('is-error').text('Não foi possível ler o arquivo.');
		};

		reader.readAsText(file);
	});

	// The selection card needs the checked state mirrored while the user clicks.
	$(document).on('change', '.wcfa-choice-card__input', function () {
		var name = this.name;
		$('.wcfa-choice-card__input').filter(function () {
			return this.name === name;
		}).each(function () {
			$(this).closest('.wcfa-choice-card').toggleClass('is-selected', this.checked);
		});
	});

	// "Testar envio": saves the form first, since the test endpoint reads the
	// stored settings and not what is currently on screen.
	$(document).on('click', '.wcfa-smtp-test', function (e) {
		e.preventDefault();

		var config = window.wcForceAuthSettings || {};
		var $btn = $(this);
		var label = $btn.text();

		if (!config.testAction || !config.testNonce) {
			return;
		}

		$btn.prop('disabled', true).text('Enviando...');

		function runTest() {
			$.post(config.ajaxUrl || window.ajaxurl, {
				action: config.testAction,
				_ajax_nonce: config.testNonce,
			})
				.done(function (response) {
					var ok = response && response.success;
					var message = (response && response.data && response.data.message) || '';
					window.Swal.fire({
						icon: ok ? 'success' : 'error',
						title: ok ? 'Teste enviado' : 'Falha no teste',
						text: message,
					});
				})
				.fail(function (xhr) {
					var message = xhr.responseJSON && xhr.responseJSON.data ? xhr.responseJSON.data.message : '';
					window.Swal.fire({ icon: 'error', title: 'Falha no teste', text: message || 'Não foi possível enviar o e-mail de teste.' });
				})
				.always(function () {
					$btn.prop('disabled', false).text(label);
				});
		}

		if (typeof window.wcForceAuthSaveSettings !== 'function') {
			runTest();
			return;
		}

		var save = window.wcForceAuthSaveSettings({ silent: true });

		if (!save) {
			$btn.prop('disabled', false).text(label);
			return;
		}

		save
			.done(function (response) {
				if (!response || !response.success) {
					$btn.prop('disabled', false).text(label);
					window.Swal.fire({
						icon: 'error',
						title: 'Falha ao salvar',
						text: (response && response.data && response.data.message) || '',
					});
					return;
				}

				runTest();
			})
			.fail(function (xhr) {
				$btn.prop('disabled', false).text(label);
				var message = xhr.responseJSON && xhr.responseJSON.data ? xhr.responseJSON.data.message : '';
				window.Swal.fire({ icon: 'error', title: 'Falha ao salvar', text: message || '' });
			});
	});
})(jQuery);

/**
 * "Choose plan": the multi-step purchase dialog opened by a plan card.
 *
 * Steps: identity -> confirm e-mail -> domain -> country -> finish. The
 * identity is validated by the Link Nacional API when the customer continues;
 * the domain is normalized to the bare root host on the client and again on the
 * server; the final button submits the encrypted token as a form POST to the
 * Link Nacional endpoint, in a new tab.
 */
(function ($) {
	'use strict';

	function planConfig() {
		return (window.wcForceAuthSettings && window.wcForceAuthSettings.planCheckout) || {};
	}

	/**
	 * Strip scheme, path, query, fragment and port, leaving the root host.
	 */
	function normalizeDomain(raw) {
		var value = String(raw || '').trim();

		if (!value || /\s/.test(value)) {
			return '';
		}

		value = value.replace(/^[a-z][a-z0-9+.-]*:\/\//i, '');
		value = value.split('/')[0].split('?')[0].split('#')[0];
		value = value.replace(/:\d+$/, '');
		value = value.toLowerCase().replace(/\.$/, '');

		if (!/^[a-z0-9]([a-z0-9-]*[a-z0-9])?(\.[a-z0-9]([a-z0-9-]*[a-z0-9])?)+$/.test(value)) {
			return '';
		}

		return value;
	}

	function isEmail(value) {
		return /^[^\s@]+@[^\s@]+\.[^\s@]+$/.test(String(value || '').trim());
	}

	var watchTimer = null;
	var CHECKOUT_KEY = 'wcfaPlanCheckoutUrl';

	function storeGet() {
		try {
			return window.sessionStorage || null;
		} catch (e) {
			return null;
		}
	}

	function rememberCheckout(payload) {
		var store = storeGet();

		if (!store) {
			return;
		}

		if (payload) {
			store.setItem(CHECKOUT_KEY, JSON.stringify(payload));
		} else {
			store.removeItem(CHECKOUT_KEY);
		}
	}

	function rememberedCheckout() {
		var store = storeGet();
		var raw = (store && store.getItem(CHECKOUT_KEY)) || '';

		if (!raw) {
			return null;
		}

		try {
			var parsed = JSON.parse(raw);

			return parsed && parsed.productId ? parsed : null;
		} catch (e) {
			return null;
		}
	}

	/**
	 * Shows the spinner in the delivery card header while the watch is active,
	 * and the shortcut button back to the dialog once a link has been generated.
	 */
	function setWatchIndicator(active) {
		$('[data-wcfa-plan-watch]').prop('hidden', !active);
	}

	function setReopenVisible(visible) {
		var i18n = planConfig().i18n || {};
		var $btn = $('[data-wcfa-plan-reopen]');

		$btn.prop('hidden', !visible);

		if (visible) {
			$btn.attr({ 'aria-label': i18n.openCheckout || '', title: i18n.openCheckout || '' });
		}
	}

	function watchStop() {
		if (watchTimer) {
			clearInterval(watchTimer);
			watchTimer = null;
		}
	}

	/**
	 * One asterisk per stored character.
	 *
	 * @param {number} length Length.
	 * @return {string} Mask.
	 */
	function passwordMask(length) {
		var n = parseInt(length, 10) || 0;

		return new Array(n + 1).join('*');
	}

	/**
	 * Marks the password field as filled (light blue background + mask) while
	 * its value is empty and a stored password exists.
	 *
	 * @param {jQuery} $input Password input.
	 */
	function passwordRefresh($input) {
		var length = parseInt($input.attr('data-wcfa-password-length'), 10) || 0;
		var empty = '' === String($input.val() || '');

		if (length > 0 && empty) {
			$input.attr({
				'data-wcfa-password-saved': '1',
				placeholder: passwordMask(length),
			});
			return;
		}

		$input.attr({
			'data-wcfa-password-saved': '0',
			placeholder: '',
		});
	}

	// Focusing drops the filled-like look so the user sees the empty field;
	// leaving it empty (or deleting what was typed) brings the mask back.
	$(document).on('focus', '[data-wcfa-password-length]', function () {
		$(this).attr({
			'data-wcfa-password-saved': '0',
			placeholder: '',
		});
	});

	$(document).on('blur', '[data-wcfa-password-length]', function () {
		passwordRefresh($(this));
	});

	$(document).on('input', '[data-wcfa-password-length]', function () {
		passwordRefresh($(this));
	});

	// Initial state of the password field: only the stored length comes from the
	// screen config, never the secret itself.
	$(function () {
		var config = window.wcForceAuthSettings || {};
		var prefix = config.prefix || 'wc_force_auth_otp_';
		var $password = $('[name="' + prefix + 'smtp_password"]');

		if (!$password.length) {
			return;
		}

		if (!$password.attr('data-wcfa-password-length')) {
			var length = (window.wcForceAuthSettings && window.wcForceAuthSettings.passwordLength) || 0;

			$password.attr('data-wcfa-password-length', String(parseInt(length, 10) || 0));
		}

		passwordRefresh($password);
	});

	/**
	 * Mirrors the credentials delivered by the webhook into the SMTP form.
	 */
	function watchApply(cfg, values, hasPassword, passwordLength) {
		var prefix = (window.wcForceAuthSettings && window.wcForceAuthSettings.prefix) || 'wc_force_auth_otp_';
		var map = { delivery: 'mail_delivery', host: 'smtp_host', user: 'smtp_user', port: 'smtp_port' };

		// The password never comes back in the payload: the field only learns
		// how long the stored secret is, so it can look filled without exposing it.
		var $password = $('[name="' + prefix + 'smtp_password"]');

		if ($password.length) {
			var length = hasPassword ? (parseInt(passwordLength, 10) || 0) : 0;

			$password.attr('data-wcfa-password-length', String(length));
			passwordRefresh($password);
		}

		Object.keys(map).forEach(function (key) {
			if (typeof values[key] === 'undefined' || '' === values[key]) {
				return;
			}

			var $field = $('[name="' + prefix + map[key] + '"]');

			if (!$field.length) {
				return;
			}

			if ('delivery' === key) {
				$field.filter('[value="' + values[key] + '"]').prop('checked', true).trigger('change');
				return;
			}

			$field.val(values[key]).trigger('change');
		});
	}

	function watchPoll(cfg, context) {
		if (!cfg.watchAction || !cfg.watchNonce) {
			return;
		}

		post(cfg.ajaxUrl, {
			action: cfg.watchAction,
			_ajax_nonce: cfg.watchNonce,
			scope: cfg.scope || 'store',
			context: context,
		}, function (response) {
			var data = response && response.success ? response.data : null;

			if (!data) {
				watchStop();
				return;
			}

			if (data.done) {
				watchStop();
				setWatchIndicator(false);
				rememberCheckout('');
				setReopenVisible(false);
				watchApply(cfg, data.values || {}, !!data.hasPassword, data.passwordLength || 0);
				return;
			}

			if (!data.active) {
				watchStop();
				setWatchIndicator(false);
				rememberCheckout('');
				setReopenVisible(false);
				return;
			}

			setWatchIndicator(true);

			if (!watchTimer) {
				watchTimer = setInterval(function () {
					watchPoll(cfg, context);
				}, cfg.watchInterval || 10000);
			}
		});
	}

	function watchStart(cfg, context) {
		watchStop();

		if (!cfg.watchAction || !cfg.watchNonce) {
			return;
		}

		post(cfg.ajaxUrl, {
			action: cfg.watchAction,
			_ajax_nonce: cfg.watchNonce,
			scope: cfg.scope || 'store',
			context: context,
			start: 1,
		}, function (response) {
			var data = response && response.success ? response.data : null;

			if (!data || !data.active) {
				setWatchIndicator(false);
				return;
			}

			setWatchIndicator(true);

			if (!watchTimer) {
				watchTimer = setInterval(function () {
					watchPoll(cfg, context);
				}, cfg.watchInterval || 10000);
			}
		});
	}

	// A refresh on the page that started the watch resumes it while the flag lasts.
	$(function () {
		var cfg = planConfig();

		if (rememberedCheckout()) {
			setReopenVisible(true);
		}

		if (cfg.watchAction) {
			watchPoll(cfg, 'store');
		}
	});

	function post(url, body, onDone) {
		$.ajax({
			url: url || window.ajaxurl,
			type: 'POST',
			data: body,
			dataType: 'json',
		})
			.done(function (response) {
				onDone(response || null);
			})
			.fail(function (xhr) {
				var data = xhr.responseJSON && xhr.responseJSON.data ? xhr.responseJSON.data : {};
				onDone({ success: false, data: data });
			});
	}

	function closeModal($modal) {
		$modal.remove();
		$('body').removeClass('wcfa-plan-modal-open');
	}

	function escapeHtml(value) {
		return String(value === null || typeof value === 'undefined' ? '' : value)
			.replace(/&/g, '&amp;')
			.replace(/</g, '&lt;')
			.replace(/>/g, '&gt;')
			.replace(/"/g, '&quot;')
			.replace(/'/g, '&#39;');
	}

	function countryOptions(cfg, selected) {
		var countries = cfg.countries || {};
		var out = '<option value="">' + escapeHtml((cfg.i18n || {}).labelCountry || '') + '</option>';

		Object.keys(countries).forEach(function (code) {
			var value = String(code).toUpperCase();
			out += '<option value="' + escapeHtml(value) + '"' + (value === selected ? ' selected' : '') + '>' + escapeHtml(countries[code]) + '</option>';
		});

		return out;
	}

	var planSteps = ['identity', 'confirm', 'domain', 'country', 'link'];

	function stepsMarkup(step, i18n) {
		var stepLabels = {
			identity: i18n.labelStepIdentity || '',
			confirm: i18n.labelStepConfirm || '',
			domain: i18n.labelStepDomain || '',
			country: i18n.labelStepCountry || '',
			link: i18n.labelStepLink || '',
		};
		var current = planSteps.indexOf(step);

		return planSteps.map(function (key, i) {
			var cls = 'wcfa-plan-modal__step-item' + (i === current ? ' is-current' : (i < current ? ' is-done' : ''));

			return (
				'<li class="' + cls + '">' +
					'<span class="wcfa-plan-modal__step-num">' + (i + 1) + '</span>' +
					'<span class="wcfa-plan-modal__step-name">' + escapeHtml(stepLabels[key] || '') + '</span>' +
				'</li>'
			);
		}).join('');
	}

	function summaryRow(label, value) {
		if (!value) {
			return '';
		}

		return (
			'<div class="wcfa-plan-modal__summary-row">' +
				'<span class="wcfa-plan-modal__summary-label">' + escapeHtml(label || '') + '</span>' +
				'<span class="wcfa-plan-modal__summary-value">' + escapeHtml(value) + '</span>' +
			'</div>'
		);
	}

	function summaryMarkup(i18n, cfg, state) {
		var countries = cfg.countries || {};
		var country = String(state.country || '').toUpperCase();

		return (
			'<div class="wcfa-plan-modal__summary">' +
				summaryRow(i18n.labelPlan, state.planName) +
				summaryRow(i18n.labelEmail, state.email) +
				summaryRow(i18n.labelDomain, state.domain) +
				summaryRow(i18n.labelCountry, countries[country] || country) +
			'</div>'
		);
	}

	function stepMarkup(step, i18n, cfg, state) {
		var userEmail = cfg.userEmail || '';
		var hasLogin = userEmail || cfg.firstName || cfg.lastName;

		if (step === 'identity') {
			return (
				'<label class="wcfa-plan-modal__label">' + i18n.labelFirstName + '</label>' +
				'<input type="text" class="wcfa-plan-modal__input" data-field="firstname" placeholder="' + i18n.firstNamePlaceholder + '" />' +
				'<label class="wcfa-plan-modal__label">' + i18n.labelLastName + '</label>' +
				'<input type="text" class="wcfa-plan-modal__input" data-field="lastname" placeholder="' + i18n.lastNamePlaceholder + '" />' +
				'<label class="wcfa-plan-modal__label">' + i18n.labelEmail + '</label>' +
				'<input type="email" class="wcfa-plan-modal__input" data-field="email" placeholder="' + i18n.emailPlaceholder + '" />' +
				(hasLogin ? '<button type="button" class="wcfa-plan-modal__prefill" data-action="use-login">' + i18n.useLogin + '</button>' : '')
			);
		}

		if (step === 'confirm') {
			return (
				'<p class="wcfa-plan-modal__question">' + i18n.confirmQuestion + '</p>' +
				'<p class="wcfa-plan-modal__value" data-field="confirm-email"></p>'
			);
		}

		if (step === 'domain') {
			var site = cfg.siteDomain || '';
			return (
				'<input type="text" class="wcfa-plan-modal__input" data-field="domain" placeholder="' + i18n.domainPlaceholder + '" />' +
				(site ? '<button type="button" class="wcfa-plan-modal__prefill" data-action="use-site">' + i18n.useSite + '</button>' : '')
			);
		}

		if (step === 'country') {
			return (
				'<label class="wcfa-plan-modal__label">' + i18n.labelCountry + '</label>' +
				'<select class="wcfa-plan-modal__input" data-field="country">' + countryOptions(cfg, '') + '</select>'
			);
		}

		return (
			summaryMarkup(i18n, cfg, state) +
			'<form class="wcfa-plan-modal__form" data-field="checkout-form" method="POST" referrerpolicy="no-referrer">' +
				'<input type="hidden" name="domain" />' +
				'<input type="hidden" name="email" />' +
				'<input type="hidden" name="token" />' +
				'<button type="submit" class="button button-primary wcfa-plan-modal__finish" data-field="checkout-submit">' + i18n.finish + '</button>' +
			'</form>'
		);
	}

	$(document).on('click', '[data-wcfa-plan-cta], [data-wcfa-plan-reopen]', function (e) {
		e.preventDefault();

		var cfg = planConfig();
		var i18n = cfg.i18n || {};
		var reopen = $(this).is('[data-wcfa-plan-reopen]');
		var stored = reopen ? rememberedCheckout() : null;

		reopen = reopen && !!stored;

		var state = {
			step: reopen ? 'link' : 'identity',
			productId: String($(this).data('plan-id') || (stored && stored.productId) || ''),
			planName: String($(this).data('plan-name') || (stored && stored.planName) || ''),
			domain: (stored && stored.domain) || '',
			email: (stored && stored.email) || '',
			firstName: '',
			lastName: '',
			country: String(cfg.country || '').toUpperCase(),
			action: '',
			busy: false,
		};

		$('.wcfa-plan-modal').remove();

		var titles = {
			identity: i18n.stepIdentity || '',
			confirm: i18n.stepConfirm || '',
			domain: i18n.stepDomain || '',
			country: i18n.stepCountry || '',
			link: i18n.linkReady || '',
		};

		var subtitles = {
			identity: i18n.identityHint || '',
			confirm: i18n.confirmHint || '',
			domain: i18n.domainHint || '',
			country: i18n.countryHint || '',
			link: '',
		};

		var $modal = $(
			'<div class="wcfa-plan-modal" role="dialog" aria-modal="true">' +
				'<div class="wcfa-plan-modal__dialog">' +
					'<div class="wcfa-plan-modal__head">' +
						'<div class="wcfa-plan-modal__heading">' +
							'<h3 class="wcfa-plan-modal__title"></h3>' +
							'<p class="wcfa-plan-modal__subtitle"></p>' +
						'</div>' +
						'<button type="button" class="wcfa-plan-modal__close" aria-label="' + (i18n.cancel || '') + '">&times;</button>' +
					'</div>' +
					'<hr class="wcfa-plan-modal__rule" />' +
					'<ol class="wcfa-plan-modal__steps" aria-label="' + escapeHtml(i18n.title || '') + '"></ol>' +
					'<div class="wcfa-plan-modal__body"></div>' +
					'<p class="wcfa-plan-modal__error" role="alert"></p>' +
					'<div class="wcfa-plan-modal__actions"></div>' +
				'</div>' +
			'</div>'
		);

		$('body').append($modal).addClass('wcfa-plan-modal-open');

		var lastStep = null;

		function render() {
			var $body = $modal.find('.wcfa-plan-modal__body');
			var $actions = $modal.find('.wcfa-plan-modal__actions');
			var $dialog = $modal.find('.wcfa-plan-modal__dialog');

			$modal.find('.wcfa-plan-modal__title').text(titles[state.step] || '');
			$modal.find('.wcfa-plan-modal__subtitle').text(subtitles[state.step] || '');
			$modal.find('.wcfa-plan-modal__steps').html(stepsMarkup(state.step, i18n));
			$body.html(stepMarkup(state.step, i18n, cfg, state));

			// Half a turn only when the step really changes: re-rendering the
			// same step (a prefill, for example) must not animate.
			if (lastStep !== null && lastStep !== state.step) {
				$dialog.removeClass('is-flip');
				void $dialog[0].offsetWidth;
				$dialog.addClass('is-flip');
			}

			lastStep = state.step;

			if (state.step === 'identity') {
				$modal.find('[data-field="firstname"]').val(state.firstName);
				$modal.find('[data-field="lastname"]').val(state.lastName);
				$modal.find('[data-field="email"]').val(state.email);
			}

			if (state.step === 'confirm') {
				$modal.find('[data-field="confirm-email"]').text(state.email);
			}

			if (state.step === 'domain') {
				$modal.find('[data-field="domain"]').val(state.domain);
			}

			if (state.step === 'country') {
				$modal.find('[data-field="country"]').val(state.country);
			}

			if (state.step === 'link') {
				var $form = $modal.find('[data-field="checkout-form"]');

				$form.attr('action', state.action || '');
				$form.find('[name="domain"]').val(state.domain);
				$form.find('[name="email"]').val(state.email);
			}

			$modal.find('.wcfa-plan-modal__error').text('');
			$actions.html('');

			if (state.step === 'confirm') {
				$actions.append('<button type="button" class="button" data-action="reject">' + (i18n.confirmNo || '') + '</button>');
				$actions.append('<button type="button" class="button button-primary" data-action="accept">' + (i18n.confirmYes || '') + '</button>');
				return;
			}

			if (state.step !== 'link') {
				$actions.append('<button type="button" class="button" data-action="cancel">' + (i18n.cancel || '') + '</button>');
			}

			if (state.step === 'domain' || state.step === 'country') {
				$actions.append('<button type="button" class="button" data-action="back">' + (i18n.back || '') + '</button>');
			}

			if (state.step === 'identity' || state.step === 'domain' || state.step === 'country') {
				$actions.append('<button type="button" class="button button-primary" data-action="next">' + (i18n.continue || '') + '</button>');
			}
		}

		function fail(message) {
			$modal.find('.wcfa-plan-modal__error').text(message || i18n.error || '');
		}

		function busy(on) {
			state.busy = on;
			$modal.find('button').prop('disabled', on);
		}

		function checkEmail() {
			busy(true);

			post(cfg.ajaxUrl, {
				action: cfg.checkAction,
				_ajax_nonce: cfg.checkNonce,
				scope: cfg.scope,
				email: state.email,
				firstname: state.firstName,
				lastname: state.lastName,
			}, function (response) {
				busy(false);

				if (!response || !response.success) {
					fail(response && response.data && response.data.message ? response.data.message : i18n.error);
					return;
				}

				if (response.data && response.data.email) {
					state.email = response.data.email;
				}

				state.step = 'confirm';
				render();
			});
		}

		function submitToAction(payload) {
			var form = document.createElement('form');
			var fields = {
				domain: payload.domain,
				email: payload.email,
				token: payload.token
			};

			form.method = 'POST';
			form.action = payload.action;
			form.target = 'wcfaPlanCheckout';
			form.referrerPolicy = 'no-referrer';
			form.style.display = 'none';

			Object.keys(fields).forEach(function (name) {
				var input = document.createElement('input');

				input.type = 'hidden';
				input.name = name;
				input.value = String(fields[name] || '');
				form.appendChild(input);
			});

			document.body.appendChild(form);
			form.submit();

			window.setTimeout(function () {
				if (form.parentNode) {
					form.parentNode.removeChild(form);
				}
			}, 100);

			rememberCheckout({
				domain: state.domain,
				email: state.email,
				productId: state.productId,
				planName: state.planName,
			});
			setReopenVisible(true);
			markChosen(state.productId, state.planName);
			watchStart(cfg, 'store');
			closeModal($modal);
		}

		function markChosen(productId, planName) {
			var hasChoice = !!productId;

			$('[data-wcfa-plan-cta]').each(function () {
				var $cta = $(this);
				var $card = $cta.closest('.wcfa-plan');
				var isChosen = hasChoice && String($cta.data('plan-id')) === String(productId);

				$card.toggleClass('wcfa-plan--chosen', isChosen);
				$card.toggleClass('wcfa-plan--locked', hasChoice && !isChosen);
				$cta.prop('disabled', hasChoice);
				$cta.text(isChosen ? (cfg.i18n && cfg.i18n.activePlan ? cfg.i18n.activePlan : '') : (cfg.i18n && cfg.i18n.choosePlan ? cfg.i18n.choosePlan : ''));
			});

			var $bar = $('.wcfa-plans__detail, [data-wcfa-plan-chosen]');
			var $cards = $('.wcfa-plans');

			if (!$bar.length) {
				return;
			}

			if (productId) {
				$bar.find('[data-field="chosen-name"]').text((cfg.i18n && cfg.i18n.chosenPlan ? cfg.i18n.chosenPlan : '') + (planName ? ': ' + planName : ''));
				$bar.prop('hidden', false);
				$cards.prop('hidden', true);
			} else {
				$bar.prop('hidden', true);
				$cards.prop('hidden', false);
			}
		}

		function validateEmail() {
			busy(true);

			post(cfg.ajaxUrl, {
				action: cfg.validateAction,
				_ajax_nonce: cfg.validateNonce,
				scope: cfg.scope,
				product_id: state.productId,
				domain: state.domain,
				email: state.email,
				firstname: state.firstName,
				lastname: state.lastName,
				country: state.country,
			}, function (response) {
				busy(false);

				if (!response || !response.success) {
					fail(response && response.data && response.data.message ? response.data.message : i18n.error);
					return;
				}

				if (response.data && response.data.domain) {
					state.domain = response.data.domain;
				}

				submitToAction({
					action: (response.data && response.data.action) || '',
					domain: (response.data && response.data.domain) || state.domain,
					email: state.email,
					token: (response.data && response.data.token) || '',
				});
			});
		}

		$modal.on('click', '.wcfa-plan-modal__close, [data-action="cancel"]', function () {
			closeModal($modal);
		});

		$modal.on('click', '[data-action="use-login"]', function () {
			state.firstName = String(cfg.firstName || '');
			state.lastName = String(cfg.lastName || '');
			state.email = String(cfg.userEmail || '');
			render();
		});

		$modal.on('click', '[data-action="use-site"]', function () {
			state.domain = normalizeDomain(cfg.siteDomain || '');
			$modal.find('[data-field="domain"]').val(state.domain).trigger('focus');
		});

		$modal.on('click', '[data-action="accept"]', function () {
			state.step = 'domain';
			render();
		});

		$modal.on('click', '[data-action="reject"]', function () {
			state.step = 'identity';
			render();
			$modal.find('[data-field="email"]').trigger('focus');
		});

		$modal.on('click', '[data-field="checkout-submit"]', function (e) {
			e.preventDefault();

			if (state.busy) {
				return;
			}

			// The new tab is opened inside the click so the browser does not
			// treat it as a popup; it receives the form POST once the token
			// is ready.
			window.open('', 'wcfaPlanCheckout');

			validateEmail();
		});

		$modal.on('click', '[data-action="back"]', function () {
			state.step = state.step === 'country' ? 'domain' : 'confirm';
			render();
		});

		$modal.on('click', '[data-action="next"]', function () {
			if (state.busy) {
				return;
			}

			if (state.step === 'identity') {
				var first = String($modal.find('[data-field="firstname"]').val() || '').trim();
				var last = String($modal.find('[data-field="lastname"]').val() || '').trim();
				var email = String($modal.find('[data-field="email"]').val() || '').trim();

				if (!first || !last) {
					fail(i18n.errorName);
					return;
				}

				if (!isEmail(email)) {
					fail(i18n.errorEmail);
					return;
				}

				state.firstName = first;
				state.lastName = last;
				state.email = email;
				checkEmail();
				return;
			}

			if (state.step === 'domain') {
				var domain = normalizeDomain($modal.find('[data-field="domain"]').val());

				if (!domain) {
					fail(i18n.errorDomain);
					return;
				}

				state.domain = domain;
				state.step = 'country';
				render();
				return;
			}

			if (state.step === 'country') {
				var country = String($modal.find('[data-field="country"]').val() || '').trim().toUpperCase();

				if (!/^[A-Z]{2}$/.test(country)) {
					fail(i18n.errorCountry);
					return;
				}

				state.country = country;
				state.step = 'link';
				render();
				$modal.find('[data-field="checkout-submit"]').trigger('focus');
			}
		});

		render();

		if (!reopen) {
			$modal.find('[data-field="firstname"]').trigger('focus');
		} else {
			$modal.find('[data-field="checkout-submit"]').trigger('focus');
		}
	});

	$(document).on('click', '[data-wcfa-plan-cancel]', function (e) {
		e.preventDefault();

		var cfg = planConfig();

		if (!cfg.cancelAction || !cfg.cancelNonce) {
			return;
		}

		post(cfg.ajaxUrl, {
			action: cfg.cancelAction,
			_ajax_nonce: cfg.cancelNonce,
			scope: cfg.scope || 'store',
		}, function (response) {
			if (!response || !response.success) {
				return;
			}

			$('.wcfa-plan').removeClass('wcfa-plan--chosen').removeClass('wcfa-plan--locked');
			$('[data-wcfa-plan-cta]')
				.prop('disabled', false)
				.text(cfg.i18n && cfg.i18n.choosePlan ? cfg.i18n.choosePlan : '');
			$('.wcfa-plans__detail, [data-wcfa-plan-chosen]').prop('hidden', true);
			$('.wcfa-plans').prop('hidden', false);
			rememberCheckout('');
			setReopenVisible(false);
		});
	});
})(jQuery);
