/**
 * "See details": smoothly scrolls to the Cloud SMTP plans block.
 *
 * @package WcForceAuth
 */
(function ($) {
	'use strict';

	$(document).on('click', '[data-wcfa-cloud-details]', function (e) {
		e.preventDefault();

		var $plans = $('.wcfa-plans').first();
		var $target = $plans.length ? $plans : $('[data-wcfa-field="wc_force_auth_otp_plans"]').first();

		if ($target.length) {
			$target[0].scrollIntoView({ behavior: 'smooth', block: 'start' });
		}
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

	/**
	 * Every field of the purchase form is filled and coherent: the finish
	 * button stays disabled while one is missing, so a click never starts a
	 * checkout with empty data.
	 */
	/**
	 * Steps already resolved, in flow order, as the CSV the server stores.
	 */
	function resolvedList(state) {
		return planSteps.filter(function (key) {
			return !!(state.resolved && state.resolved[key]);
		}).join(',');
	}

	/**
	 * Rebuilds the resolved map from the stored form: the steps the customer
	 * finished stay reachable in any direction after a refresh.
	 */
	function resolvedFromStored(stored) {
		var out = {};
		var raw = stored && stored.resolved;

		// A record written before the map existed, or the plan card filled by
		// the purchase itself, carries no list: the whole flow was already
		// walked, so every step stays reachable in any direction.
		if (raw === undefined || raw === null) {
			planSteps.forEach(function (key) {
				out[key] = true;
			});

			return out;
		}

		var list = typeof raw === 'string' ? raw.split(',') : (raw || []);

		list.forEach(function (key) {
			var clean = String(key || '').trim();

			if (clean) {
				out[clean] = true;
			}
		});

		return out;
	}

	function planComplete(state) {
		return !!(
			String(state.productId || '').trim() &&
			String(state.firstName || '').trim() &&
			String(state.lastName || '').trim() &&
			isEmail(state.email) &&
			normalizeDomain(state.domain) &&
			/^[A-Z]{2}$/.test(String(state.country || '').toUpperCase())
		);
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

	/**
	 * The three Cloud SMTP credentials of the form: with all of them filled the
	 * customer already received the plan data, so the Finish Order shortcut
	 * steps out.
	 */
	function cloudCredentialsFilled() {
		var prefix = (window.wcForceAuthSettings && window.wcForceAuthSettings.prefix) || 'wc_force_auth_otp_';
		var host = String($('[name="' + prefix + 'smtp_host"]').val() || '').trim();
		var user = String($('[name="' + prefix + 'smtp_user"]').val() || '').trim();
		var $password = $('[name="' + prefix + 'smtp_password"]');
		var password = String($password.val() || '').trim();
		var stored = parseInt($password.attr('data-wcfa-password-length'), 10) || 0;

		return !!host && !!user && (!!password || stored > 0);
	}

	function setFinishOrderVisible(visible) {
		var show = !!visible && !cloudCredentialsFilled();
		var i18n = planConfig().i18n || {};

		$('[data-wcfa-plan-finish-order]')
			.text(i18n.finishOrder || '')
			.prop('hidden', !show);
		$('[data-wcfa-plan-finish-sep]').prop('hidden', !show);
	}

	/**
	 * A purchase was started and the credentials have not arrived yet: both
	 * shortcuts (the header popup and Finish Order) are the way back to it.
	 *
	 * The chosen plan is written as soon as the purchase attempt starts, the
	 * last form right after: either one proves a purchase is still open, so a
	 * missing form record never takes the way back away.
	 */
	function purchasePending(cfg) {
		var chosen = cfg && cfg.chosen ? cfg.chosen.product_id : '';
		var resumed = cfg && cfg.resumed ? cfg.resumed.product_id : '';

		return !!(chosen || resumed) && !cloudCredentialsFilled();
	}

	/**
	 * Draws both shortcuts from the current state, so neither a refresh nor an
	 * expired watch takes the way back to the checkout away.
	 */
	function refreshShortcuts(cfg) {
		var current = cfg || planConfig();
		var pending = purchasePending(current);

		$('[data-wcfa-plan-finish-order]')
			.text((planConfig().i18n || {}).finishOrder || '');

		setReopenVisible(!!rememberedCheckout() || pending);
		setFinishOrderVisible(pending);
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
				watchApply(cfg, data.values || {}, !!data.hasPassword, data.passwordLength || 0);
				refreshShortcuts(cfg);
				return;
			}

			if (!data.active) {
				watchStop();
				setWatchIndicator(false);
				refreshShortcuts(cfg);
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

	// Only the Cloud SMTP flow waits for the webhook: with an external SMTP the
	// credentials are typed by the store itself. A chosen plan is already a
	// Cloud SMTP purchase, even before the source radios were saved.
	function watchAllowed(cfg) {
		return 'cloud' === String(cfg.source || 'external') || !! (cfg.chosen && cfg.chosen.product_id);
	}

	function watchStart(cfg, context) {
		watchStop();

		if (!watchAllowed(cfg)) {
			return;
		}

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

		refreshShortcuts(cfg);

		$(document).on('input change blur', '[name$="smtp_host"], [name$="smtp_user"], [name$="smtp_password"]', function () {
			refreshShortcuts(planConfig());
		});

		if (cfg.watchAction && watchAllowed(cfg)) {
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

	/**
	 * Checks that the checkout destination answers before leaving the site.
	 *
	 * A broken certificate, a wrong host or an offline network makes the
	 * browser block the redirect: probing first keeps the dialog open and shows
	 * the reason instead of closing as if the purchase had been concluded.
	 *
	 * @param {string} url Destination of the form POST.
	 * @return {Promise<boolean>} True when the destination can be reached.
	 */
	function probeRedirect(url) {
		if (!url || !window.fetch) {
			return Promise.resolve(true);
		}

		return new Promise(function (resolve) {
			var settled = false;

			var finish = function (ok) {
				if (!settled) {
					settled = true;
					resolve(ok);
				}
			};

			window.setTimeout(function () {
				finish(true);
			}, 15000);

			window
				.fetch(url, { method: 'GET', mode: 'no-cors', cache: 'no-store', credentials: 'omit' })
				.then(function () {
					finish(true);
				})
				.catch(function () {
					finish(false);
				});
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

	var planSteps = ['identity', 'confirm', 'domain', 'domainConfirm', 'country', 'link'];

	function stepsMarkup(step, i18n, resolved) {
		var resolvedSteps = resolved || {};
		var stepLabels = {
			identity: i18n.labelStepIdentity || '',
			confirm: i18n.labelStepConfirm || '',
			domain: i18n.labelStepDomain || '',
			domainConfirm: i18n.labelStepConfirmDomain || '',
			country: i18n.labelStepCountry || '',
			link: i18n.labelStepLink || '',
		};
		var current = planSteps.indexOf(step);

		return planSteps.map(function (key, i) {
			var done = i < current || !!resolvedSteps[key];
			var cls = 'wcfa-plan-modal__step-item' + (i === current ? ' is-current' : (done ? ' is-done' : ''));

			if (done) {
				cls += ' is-clickable';
			}

			return (
				'<li class="' + cls + '" data-step="' + escapeHtml(key) + '">' +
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

	function cardMarkup(label, value, action) {
		return (
			'<div class="wcfa-plan-modal__card">' +
				'<div class="wcfa-plan-modal__card-body">' +
					(!label ? '' : '<span class="wcfa-plan-modal__card-label">' + escapeHtml(label) + '</span>') +
					value +
				'</div>' +
				(action || '') +
			'</div>'
		);
	}

	function stepMarkup(step, i18n, cfg, state) {
		if (step === 'identity') {
			return (
				'<label class="wcfa-plan-modal__label">' + i18n.labelFirstName + '</label>' +
				'<input type="text" class="wcfa-plan-modal__input" data-field="firstname" placeholder="' + i18n.firstNamePlaceholder + '" />' +
				'<label class="wcfa-plan-modal__label">' + i18n.labelLastName + '</label>' +
				'<input type="text" class="wcfa-plan-modal__input" data-field="lastname" placeholder="' + i18n.lastNamePlaceholder + '" />' +
				'<label class="wcfa-plan-modal__label">' + i18n.labelEmail + '</label>' +
				'<input type="email" class="wcfa-plan-modal__input" data-field="email" placeholder="' + i18n.emailPlaceholder + '" />' +
				'<button type="button" class="wcfa-plan-modal__prefill" data-action="clear-identity">' + i18n.clearFields + '</button>'
			);
		}

		if (step === 'confirm') {
			return (
				'<p class="wcfa-plan-modal__question">' + i18n.confirmQuestion + '</p>' +
				cardMarkup(i18n.labelEmail, '<span class="wcfa-plan-modal__card-value" data-field="confirm-email"></span>')
			);
		}

		if (step === 'domain') {
			if (state.domainMode === 'edit') {
				return (
					'<label class="wcfa-plan-modal__label">' + i18n.labelDomain + '</label>' +
					'<input type="text" class="wcfa-plan-modal__input" data-field="domain" placeholder="' + i18n.domainPlaceholder + '" />'
				);
			}

			if (state.domainMode === 'confirm') {
				return (
					cardMarkup(i18n.labelDomain, '<span class="wcfa-plan-modal__card-value" data-field="domain-value"></span>') +
					'<p class="wcfa-plan-modal__question" data-field="confirm-edit-domain">' + i18n.confirmEditDomainQuestion + '</p>'
				);
			}

			return cardMarkup(
				i18n.labelDomain,
				'<span class="wcfa-plan-modal__card-value" data-field="domain-value"></span>',
				'<button type="button" class="wcfa-plan-modal__card-action" data-action="edit-domain">' + i18n.editDomain + '</button>'
			);
		}

		if (step === 'domainConfirm') {
			return (
				'<p class="wcfa-plan-modal__question">' + i18n.confirmDomainQuestion + '</p>' +
				cardMarkup(i18n.labelDomain, '<span class="wcfa-plan-modal__card-value" data-field="confirm-domain"></span>')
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

	$(document).on('click', '[data-wcfa-plan-cta], [data-wcfa-plan-reopen], [data-wcfa-plan-finish-order]', function (e) {
		e.preventDefault();

		var cfg = planConfig();
		var i18n = cfg.i18n || {};
		var reopen = $(this).is('[data-wcfa-plan-reopen]') || $(this).is('[data-wcfa-plan-finish-order]');
		var stored = reopen ? rememberedCheckout() : null;

		// The form stored on the server survives a refresh; the session copy
		// only lives while the tab stays open. Without a saved form the chosen
		// plan still carries the same data, so the dialog opens on the finish
		// step instead of asking everything again.
		if (reopen && !stored && cfg.resumed && cfg.resumed.product_id) {
			stored = {
				productId: String(cfg.resumed.product_id || ''),
				planName: String(cfg.resumed.plan_name || ''),
				domain: String(cfg.resumed.domain || ''),
				email: String(cfg.resumed.email || ''),
				firstName: String(cfg.resumed.firstname || ''),
				lastName: String(cfg.resumed.lastname || ''),
				country: String(cfg.resumed.country || ''),
				resolved: cfg.resumed.resolved,
			};
		}

		if (reopen && !stored && cfg.chosen && cfg.chosen.product_id) {
			stored = {
				productId: String(cfg.chosen.product_id || ''),
				planName: String(cfg.chosen.name || ''),
				domain: String(cfg.chosen.domain || ''),
				email: String(cfg.chosen.email || ''),
				firstName: String(cfg.chosen.firstname || ''),
				lastName: String(cfg.chosen.lastname || ''),
				country: String(cfg.chosen.country || ''),
				resolved: cfg.chosen.resolved,
			};
		}

		reopen = reopen && !!stored;

		var state = {
			step: reopen ? 'link' : 'identity',
			productId: String($(this).data('plan-id') || (stored && stored.productId) || ''),
			planName: String($(this).data('plan-name') || (stored && stored.planName) || ''),
			domain: (stored && stored.domain) || normalizeDomain(cfg.siteDomain || ''),
			domainMode: (stored && stored.domain) || normalizeDomain(cfg.siteDomain || '') ? 'locked' : 'edit',
			email: (stored && stored.email) || String(cfg.userEmail || ''),
			firstName: String((stored && stored.firstName) || cfg.firstName || ''),
			lastName: String((stored && stored.lastName) || cfg.lastName || ''),
			country: String((stored && stored.country) || cfg.country || '').toUpperCase(),
			action: '',
			tab: null,
			busy: false,
			resolved: {},
		};

		// The steps the customer finished come back from the stored form: after
		// a refresh they stay reachable in both directions. A first-time dialog
		// starts empty, even with the fields prefilled.
		if (reopen) {
			state.resolved = resolvedFromStored(stored);
		}

		$('.wcfa-plan-modal').remove();

		var titles = {
			identity: i18n.stepIdentity || '',
			confirm: i18n.stepConfirm || '',
			domain: i18n.stepDomain || '',
			domainConfirm: i18n.stepConfirmDomain || '',
			country: i18n.stepCountry || '',
			link: i18n.linkReady || '',
		};

		var subtitles = {
			identity: i18n.identityHint || '',
			confirm: i18n.confirmHint || '',
			domain: i18n.domainHint || '',
			domainConfirm: i18n.confirmDomainHint || '',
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
			$modal.find('.wcfa-plan-modal__steps').html(stepsMarkup(state.step, i18n, state.resolved));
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
				$modal.find('[data-field="domain-value"]').text(state.domain);
			}

			if (state.step === 'domainConfirm') {
				$modal.find('[data-field="confirm-domain"]').text(state.domain);
			}

			if (state.step === 'country') {
				$modal.find('[data-field="country"]').val(state.country);
			}

			if (state.step === 'link') {
				var complete = planComplete(state);
				var $form = $modal.find('[data-field="checkout-form"]');

				$form.attr('action', state.action || '');
				$form.find('[name="domain"]').val(state.domain);
				$form.find('[name="email"]').val(state.email);

				$modal.find('[data-field="checkout-submit"]').prop('disabled', !complete);
			}

			$modal.find('.wcfa-plan-modal__error').text('');
			$actions.html('');

			if (state.step === 'confirm') {
				$actions.append('<button type="button" class="button" data-action="reject">' + (i18n.confirmNo || '') + '</button>');
				$actions.append('<button type="button" class="button button-primary" data-action="accept">' + (i18n.confirmYes || '') + '</button>');
				return;
			}

			if (state.step === 'domainConfirm') {
				$actions.append('<button type="button" class="button" data-action="reject-domain">' + (i18n.confirmDomainNo || '') + '</button>');
				$actions.append('<button type="button" class="button button-primary" data-action="accept-domain">' + (i18n.confirmDomainYes || '') + '</button>');
				return;
			}

			if (state.step === 'domain' && state.domainMode === 'confirm') {
				$actions.append('<button type="button" class="button" data-action="cancel-edit-domain">' + (i18n.confirmEditDomainNo || '') + '</button>');
				$actions.append('<button type="button" class="button button-primary" data-action="accept-edit-domain">' + (i18n.confirmEditDomainYes || '') + '</button>');
				return;
			}

			if (state.step === 'domain' && state.domainMode === 'edit') {
				$actions.append('<button type="button" class="button" data-action="cancel-edit-domain">' + (i18n.cancel || '') + '</button>');
				$actions.append('<button type="button" class="button button-primary" data-action="confirm-domain-edit">' + (i18n.confirmEditDomainSave || '') + '</button>');
				return;
			}

			if (state.step !== 'link') {
				$actions.append('<button type="button" class="button wcfa-plan-modal__cancel" data-action="cancel">' + (i18n.cancel || '') + '</button>');
			}

			if (state.step === 'domain' || state.step === 'domainConfirm' || state.step === 'country' || state.step === 'link') {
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

				state.resolved['identity'] = true;
				state.step = 'confirm';
				render();
			});
		}

		function abandonTab() {
			if (state.tab && !state.tab.closed) {
				state.tab.close();
			}

			state.tab = null;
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
				resolved: resolvedList(state),
			});
			setReopenVisible(true);
			markChosen(state.productId, state.planName, state);
			watchStart(cfg, 'store');
			closeModal($modal);
		}

		function markChosen(productId, planName, data) {
			var $bar = $('.wcfa-plans__detail, [data-wcfa-plan-chosen]');
			var $cards = $('.wcfa-plans');
			var info = data || {};

			// The Cloud SMTP block trades its link for the credential fields the
			// moment a purchase attempt exists on this screen.
			$('[data-wcfa-cloud-field]').toggle(!!productId);
			$('[data-wcfa-field="wc_force_auth_otp_smtp_details"]').toggle(!productId);

			if (!$bar.length) {
				return;
			}

			if (productId) {
				var countries = cfg.countries || {};
				var country = String(info.country || '').toUpperCase();

				$bar.find('[data-field="chosen-name"]').text((cfg.i18n && cfg.i18n.chosenPlan ? cfg.i18n.chosenPlan : '') + (planName ? ': ' + planName : ''));
				$bar.find('[data-field="chosen-firstname"]').text(info.firstName || '');
				$bar.find('[data-field="chosen-lastname"]').text(info.lastName || '');
				$bar.find('[data-field="chosen-email"]').text(info.email || '');
				$bar.find('[data-field="chosen-domain"]').text(info.domain || '');
				$bar.find('[data-field="chosen-country"]').text(countries[country] || country);
				$bar.prop('hidden', false);
				$bar.find('[data-wcfa-plan-switch]').text(cfg.i18n && cfg.i18n.switchPlans ? cfg.i18n.switchPlans : '');
				$cards.prop('hidden', true);
			} else {
				$bar.prop('hidden', true);
				$bar.find('[data-wcfa-plan-switch]').text(cfg.i18n && cfg.i18n.switchPlans ? cfg.i18n.switchPlans : '');
				$cards.prop('hidden', false);
			}
		}

		function saveResume(cfg, state) {
			if (!cfg.resumeAction || !cfg.resumeNonce) {
				return;
			}

			post(cfg.ajaxUrl, {
				action: cfg.resumeAction,
				_ajax_nonce: cfg.resumeNonce,
				scope: cfg.scope,
				product_id: state.productId,
				plan_name: state.planName,
				firstname: state.firstName,
				lastname: state.lastName,
				email: state.email,
				domain: state.domain,
				country: state.country,
				resolved: resolvedList(state),
			}, function (response) {
				if (!response || !response.success) {
					return;
				}

				cfg.resumed = (response.data && response.data.resumed) || {};

				if (response.data && response.data.resumed) {
					response.data.resumed.product_id = cfg.resumed.product_id || state.productId;
				}

				refreshShortcuts(cfg);
			});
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
					abandonTab();
					fail(response && response.data && response.data.message ? response.data.message : i18n.error);
					return;
				}

				if (response.data && response.data.domain) {
					state.domain = response.data.domain;
				}

				var action = (response.data && response.data.action) || '';

				// The destination is probed before the POST: a blocked cert or
				// an offline host would otherwise close the dialog silently.
				probeRedirect(action).then(function (reachable) {
					if (!reachable) {
						abandonTab();
						fail(i18n.errorRedirect || i18n.error);
						return;
					}

					submitToAction({
						action: action,
						domain: (response.data && response.data.domain) || state.domain,
						email: state.email,
						token: (response.data && response.data.token) || '',
					});
				});
			});
		}

		// A native submit (Enter, keyboard activation) must never leave the page
		// with the hidden fields empty: the flow always goes through the token.
		$modal.on('submit', '[data-field="checkout-form"]', function (e) {
			e.preventDefault();

			if (!planComplete(state)) {
				return;
			}

			$modal.find('[data-field="checkout-submit"]').trigger('click');
		});

		$modal.on('click', '.wcfa-plan-modal__close, [data-action="cancel"]', function () {
			closeModal($modal);
		});

		$modal.on('click', '[data-action="clear-identity"]', function () {
			state.firstName = '';
			state.lastName = '';
			state.email = '';
			render();
		});

		$modal.on('click', '[data-action="accept"]', function () {
			state.resolved['confirm'] = true;
			state.step = 'domain';
			render();
		});

		$modal.on('click', '[data-action="accept-domain"]', function () {
			state.resolved['domainConfirm'] = true;
			state.step = 'country';
			render();
		});

		$modal.on('click', '[data-action="reject-domain"]', function () {
			state.step = 'domain';
			render();
			$modal.find('[data-field="domain"]').trigger('focus');
		});

		$modal.on('click', '[data-action="reject"]', function () {
			state.step = 'identity';
			render();
			$modal.find('[data-field="email"]').trigger('focus');
		});

		$modal.on('click', '[data-field="checkout-submit"]', function (e) {
			e.preventDefault();

			if (state.busy || !planComplete(state)) {
				return;
			}

			if (!window.confirm(i18n.confirmFinish || '')) {
				return;
			}

			// The last form is stored right away: even a blocked redirect
			// leaves the way back to the checkout next to the plans switch.
			saveResume(cfg, state);

			// The new tab is opened inside the click so the browser does not
			// treat it as a popup; it receives the form POST once the token
			// is ready.
			state.tab = window.open('', 'wcfaPlanCheckout');

			validateEmail();
		});

		$modal.on('click', '[data-action="edit-domain"]', function () {
			state.domainMode = 'confirm';
			render();
		});

		$modal.on('click', '[data-action="cancel-edit-domain"]', function () {
			state.domainMode = 'locked';
			render();
		});

		$modal.on('click', '[data-action="accept-edit-domain"]', function () {
			state.domainMode = 'edit';
			render();
			$modal.find('[data-field="domain"]').trigger('focus');
		});

		$modal.on('click', '[data-action="confirm-domain-edit"]', function () {
			if (state.busy) {
				return;
			}

			var edited = normalizeDomain($modal.find('[data-field="domain"]').val());

			if (!edited) {
				fail(i18n.errorDomain);
				return;
			}

			state.domain = edited;
			state.domainMode = 'locked';
			state.resolved['domain'] = true;
			state.step = 'domainConfirm';
			render();
		});

		$modal.on('click', '[data-action="back"]', function () {
			state.step = state.step === 'link' ? 'country' : (state.step === 'country' ? 'domainConfirm' : (state.step === 'domainConfirm' ? 'domain' : 'confirm'));
			render();
		});

		// A reached step in the breadcrumb goes back to it; the steps ahead stay
		// out of reach so a validation is never skipped.
		$modal.on('click', '.wcfa-plan-modal__step-item.is-clickable', function () {
			var target = String($(this).attr('data-step') || '');
			var pos = planSteps.indexOf(target);

			if (state.busy || pos < 0) {
				return;
			}

			// A step ahead is reachable only when it is already resolved: coming
			// back to review a field never costs walking the whole flow again.
			if (pos > planSteps.indexOf(state.step) && !state.resolved[target]) {
				return;
			}

			state.step = target;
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
				var domain = state.domainMode === 'edit'
					? normalizeDomain($modal.find('[data-field="domain"]').val())
					: state.domain;

				if (!domain) {
					fail(i18n.errorDomain);
					return;
				}

				state.domain = domain;
				state.resolved['domain'] = true;
				state.step = 'domainConfirm';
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
				state.resolved['country'] = true;
				state.resolved['link'] = true;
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

	$(document).on('click', '[data-wcfa-plan-switch]', function (e) {
		e.preventDefault();

		var $switch = $(this);
		var cfg = planConfig();
		var show = !$('.wcfa-plans').length ? false : !!$('.wcfa-plans').prop('hidden');

		$('.wcfa-plans').prop('hidden', !show);
		$switch.text(
			show
				? (cfg.i18n && cfg.i18n.switchPlansHide ? cfg.i18n.switchPlansHide : '')
				: (cfg.i18n && cfg.i18n.switchPlans ? cfg.i18n.switchPlans : '')
		);
	});
})(jQuery);
