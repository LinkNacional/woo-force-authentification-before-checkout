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
 * Steps: domain -> e-mail -> code -> link. The domain is normalized to the
 * bare root host on the client and again on the server; the code proves the
 * e-mail belongs to the customer; the link carries a single-use token.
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

	function rememberCheckout(url) {
		var store = storeGet();

		if (!store) {
			return;
		}

		if (url) {
			store.setItem(CHECKOUT_KEY, url);
		} else {
			store.removeItem(CHECKOUT_KEY);
		}
	}

	function rememberedCheckout() {
		var store = storeGet();

		return (store && store.getItem(CHECKOUT_KEY)) || '';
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

	function stepMarkup(step, i18n, cfg) {
		if (step === 'domain') {
			var site = cfg.siteDomain || '';
			return (
				'<h3 class="wcfa-plan-modal__title">' + i18n.stepDomain + '</h3>' +
				'<p class="wcfa-plan-modal__hint">' + i18n.domainHint + '</p>' +
				'<input type="text" class="wcfa-plan-modal__input" data-field="domain" placeholder="' + i18n.domainPlaceholder + '" />' +
				(site ? '<button type="button" class="wcfa-plan-modal__prefill" data-action="use-site">' + i18n.useSite + '</button>' : '')
			);
		}

		if (step === 'email') {
			var userEmail = cfg.userEmail || '';
			return (
				'<h3 class="wcfa-plan-modal__title">' + i18n.stepEmail + '</h3>' +
				'<p class="wcfa-plan-modal__hint">' + i18n.emailHint + '</p>' +
				'<input type="email" class="wcfa-plan-modal__input" data-field="email" placeholder="' + i18n.emailPlaceholder + '" />' +
				(userEmail ? '<button type="button" class="wcfa-plan-modal__prefill" data-action="use-email">' + i18n.useEmail + '</button>' : '')
			);
		}

		if (step === 'code') {
			return (
				'<h3 class="wcfa-plan-modal__title">' + i18n.stepCode + '</h3>' +
				'<p class="wcfa-plan-modal__hint">' + i18n.codeHint + '</p>' +
				'<label class="wcfa-plan-modal__label">' + i18n.codeLabel + '</label>' +
				'<input type="text" inputmode="numeric" maxlength="6" class="wcfa-plan-modal__input" data-field="code" />'
			);
		}

		return (
			'<h3 class="wcfa-plan-modal__title">' + i18n.linkReady + '</h3>' +
			'<a class="wcfa-plan-modal__link" data-field="checkout-link" href="#" target="_blank" rel="noopener noreferrer">' + i18n.openCheckout + '</a>'
		);
	}

	$(document).on('click', '[data-wcfa-plan-cta], [data-wcfa-plan-reopen]', function (e) {
		e.preventDefault();

		var cfg = planConfig();
		var i18n = cfg.i18n || {};
		var reopen = $(this).is('[data-wcfa-plan-reopen]');
		var stored = reopen ? rememberedCheckout() : '';
		reopen = reopen && !!stored;
		var state = {
			step: reopen ? 'link' : 'domain',
			productId: String($(this).data('plan-id') || ''),
			domain: '',
			email: '',
			code: '',
			url: stored,
			busy: false,
		};

		$('.wcfa-plan-modal').remove();

		var $modal = $(
			'<div class="wcfa-plan-modal" role="dialog" aria-modal="true">' +
				'<div class="wcfa-plan-modal__dialog">' +
					'<button type="button" class="wcfa-plan-modal__close" aria-label="' + (i18n.cancel || '') + '">&times;</button>' +
					'<div class="wcfa-plan-modal__body"></div>' +
					'<p class="wcfa-plan-modal__error" role="alert"></p>' +
					'<div class="wcfa-plan-modal__actions"></div>' +
				'</div>' +
			'</div>'
		);

		$('body').append($modal).addClass('wcfa-plan-modal-open');

		function render() {
			var $body = $modal.find('.wcfa-plan-modal__body');
			var $actions = $modal.find('.wcfa-plan-modal__actions');

			$body.html(stepMarkup(state.step, i18n, cfg));

			if (state.step === 'link') {
				$modal.find('[data-field="checkout-link"]').attr('href', state.url || '#');
			}

			$modal.find('.wcfa-plan-modal__error').text('');
			$actions.html('');

			if (state.step !== 'link') {
				$actions.append('<button type="button" class="button" data-action="cancel">' + (i18n.cancel || '') + '</button>');
			}

			if (state.step === 'email' || state.step === 'code') {
				$actions.append('<button type="button" class="button" data-action="back">' + (i18n.back || '') + '</button>');
			}

			if (state.step === 'domain') {
				$actions.append('<button type="button" class="button button-primary" data-action="next">' + (i18n.continue || '') + '</button>');
			} else if (state.step === 'email') {
				$actions.append('<button type="button" class="button button-primary" data-action="next">' + (i18n.continue || '') + '</button>');
			} else if (state.step === 'code') {
				$actions.append('<button type="button" class="button button-primary" data-action="next">' + (i18n.confirm || '') + '</button>');
			}

			if (state.step === 'code') {
				$modal.find('[data-field="code"]').val(state.code).trigger('focus');
			}
		}

		function fail(message) {
			$modal.find('.wcfa-plan-modal__error').text(message || i18n.error || '');
		}

		function busy(on) {
			state.busy = on;
			$modal.find('button').prop('disabled', on);
		}

		function sendCode() {
			busy(true);

			post(cfg.ajaxUrl, {
				action: cfg.sendAction,
				_ajax_nonce: cfg.sendNonce,
				scope: cfg.scope,
				product_id: state.productId,
				domain: state.domain,
				email: state.email,
			}, function (response) {
				busy(false);

				if (!response || !response.success) {
					fail(response && response.data && response.data.message ? response.data.message : i18n.error);
					return;
				}

				if (response.data && response.data.domain) {
					state.domain = response.data.domain;
				}

				state.step = 'code';
				render();
			});
		}

		function verifyCode() {
			busy(true);

			post(cfg.ajaxUrl, {
				action: cfg.verifyAction,
				_ajax_nonce: cfg.verifyNonce,
				scope: cfg.scope,
				product_id: state.productId,
				domain: state.domain,
				email: state.email,
				code: state.code,
			}, function (response) {
				busy(false);

				if (!response || !response.success) {
					fail(response && response.data && response.data.message ? response.data.message : i18n.error);
					return;
				}

				state.url = (response.data && response.data.url) || '';
				state.step = 'link';
				render();

				$modal.find('[data-field="checkout-link"]').attr('href', state.url).trigger('focus');
			});
		}

		$modal.on('click', '.wcfa-plan-modal__close, [data-action="cancel"]', function () {
			closeModal($modal);
		});

		$modal.on('click', function (e) {
			if (e.target === $modal[0]) {
				closeModal($modal);
			}
		});

		$modal.on('click', '[data-action="use-site"]', function () {
			state.domain = normalizeDomain(cfg.siteDomain || '');
			$modal.find('[data-field="domain"]').val(state.domain).trigger('focus');
		});

		$modal.on('click', '[data-action="use-email"]', function () {
			state.email = String(cfg.userEmail || '').trim();
			$modal.find('[data-field="email"]').val(state.email).trigger('focus');
		});

		$modal.on('click', '[data-field="checkout-link"]', function () {
			if (state.url) {
				rememberCheckout(state.url);
				setReopenVisible(true);
			}

			watchStart(cfg, 'store');
			closeModal($modal);
		});

		$modal.on('click', '[data-action="back"]', function () {
			state.step = state.step === 'code' ? 'email' : 'domain';
			render();
		});

		$modal.on('click', '[data-action="next"]', function () {
			if (state.busy) {
				return;
			}

			if (state.step === 'domain') {
				var domain = normalizeDomain($modal.find('[data-field="domain"]').val());

				if (!domain) {
					fail(i18n.errorDomain);
					return;
				}

				state.domain = domain;
				state.step = 'email';
				render();
				return;
			}

			if (state.step === 'email') {
				if (!isEmail($modal.find('[data-field="email"]').val())) {
					fail(i18n.errorEmail);
					return;
				}

				state.email = String($modal.find('[data-field="email"]').val()).trim();
				sendCode();
				return;
			}

			if (state.step === 'code') {
				var code = String($modal.find('[data-field="code"]').val() || '').replace(/\D/g, '');

				if (!/^\d{6}$/.test(code)) {
					fail(i18n.errorCode);
					return;
				}

				state.code = code;
				verifyCode();
			}
		});

		$modal.on('keydown', function (e) {
			if (e.key === 'Escape') {
				closeModal($modal);
			}
		});

		render();

		if (!reopen) {
			$modal.find('[data-field="domain"]').trigger('focus');
		}
	});
})(jQuery);
