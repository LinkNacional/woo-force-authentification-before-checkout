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

	// "Testar envio"
	$(document).on('click', '.wcfa-smtp-test', function (e) {
		e.preventDefault();

		var config = window.wcForceAuthSettings || {};
		var $btn = $(this);
		var label = $btn.text();

		if (!config.testAction || !config.testNonce) {
			return;
		}

		$btn.prop('disabled', true).text('Enviando...');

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
	});
})(jQuery);
