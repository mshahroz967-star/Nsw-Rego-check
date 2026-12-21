(function () {
	'use strict';

	function ready(fn) {
		if (document.readyState === 'loading') {
			document.addEventListener('DOMContentLoaded', fn);
		} else {
			fn();
		}
	}

	function qs(root, selector) {
		return root.querySelector(selector);
	}

	function qsa(root, selector) {
		return Array.prototype.slice.call(root.querySelectorAll(selector));
	}

	function escapeHtml(value) {
		return String(value == null ? '' : value)
			.replace(/&/g, '&amp;')
			.replace(/</g, '&lt;')
			.replace(/>/g, '&gt;')
			.replace(/"/g, '&quot;')
			.replace(/'/g, '&#39;');
	}

	function request(widget, action, params) {
		var body = new URLSearchParams();
		body.set('action', action);
		body.set('nonce', widget.getAttribute('data-nonce') || '');
		Object.keys(params).forEach(function (key) {
			body.set(key, params[key]);
		});

		return fetch(widget.getAttribute('data-ajax-url'), {
			method: 'POST',
			credentials: 'same-origin',
			headers: { 'Content-Type': 'application/x-www-form-urlencoded; charset=UTF-8' },
			body: body.toString()
		}).then(function (response) {
			return response.json().then(function (payload) {
				if (!response.ok || !payload || !payload.success) {
					var message = payload && payload.data && payload.data.message
						? payload.data.message
						: 'Die Fahrplanabfrage ist fehlgeschlagen.';
					throw new Error(message);
				}
				return payload.data;
			});
		});
	}

	function setStatus(widget, message, isError) {
		var status = qs(widget, '.dbf-status');
		status.textContent = message || '';
		status.classList.toggle('is-error', !!isError);
	}

	function currentMode(widget) {
		return widget.getAttribute('data-mode') || 'connections';
	}

	function setMode(widget, mode) {
		var title = qs(widget, '.dbf-widget__title');
		var form = qs(widget, '.dbf-form');
		widget.setAttribute('data-mode', mode);
		qsa(widget, '.dbf-tab').forEach(function (tab) {
			tab.classList.toggle('is-active', tab.getAttribute('data-mode') === mode);
		});
		qs(widget, '.dbf-form__connections').classList.toggle('is-hidden', mode !== 'connections');
		qs(widget, '.dbf-form__board').classList.toggle('is-hidden', mode === 'connections');
		if (title && widget.getAttribute('data-compact') !== '1') {
			title.textContent = mode === 'departures' ? 'Abfahrten' : (mode === 'arrivals' ? 'Ankünfte' : 'Zugverbindungen');
		}
		if (mode !== 'connections' && form.elements.station && !form.elements.station.value && form.elements.from) {
			form.elements.station.value = form.elements.from.value;
		}
	}

	function delayLabel(item) {
		if (item.cancelled) {
			return '<span class="dbf-cancel">Ausfall</span>';
		}
		if (item.delay > 0) {
			return '<span class="dbf-delay">+' + escapeHtml(item.delay) + '</span>';
		}
		return '<span class="dbf-delay is-ontime">pünktlich</span>';
	}

	function timeCell(item) {
		var planned = item.planned || '';
		var actual = item.actual || planned;
		if (item.delay > 0 && planned && actual && planned !== actual) {
			return '<div class="dbf-time"><s>' + escapeHtml(planned) + '</s>' + escapeHtml(actual) + delayLabel(item) + '</div>';
		}
		return '<div class="dbf-time">' + escapeHtml(actual || planned) + delayLabel(item) + '</div>';
	}

	function platformCell(item) {
		if (item.platform_changed && item.planned_platform) {
			return '<div class="dbf-platform"><s>' + escapeHtml(item.planned_platform) + '</s> ' + escapeHtml(item.platform || '–') + '</div>';
		}
		return '<div class="dbf-platform">' + escapeHtml(item.platform || '–') + '</div>';
	}

	function messages(item) {
		var html = '';
		if (item.via) {
			html += '<span class="dbf-via">Über ' + escapeHtml(item.via) + '</span>';
		}
		(item.messages || []).forEach(function (message) {
			html += '<span class="dbf-msg">' + escapeHtml(message) + '</span>';
		});
		return html;
	}

	function renderBoard(widget, data) {
		var isArrival = data.mode === 'arrivals';
		var title = (isArrival ? 'Ankünfte in ' : 'Abfahrten in ') + data.station.name;
		var rows = (data.items || []).map(function (item) {
			return (
				'<tr class="dbf-row' + (item.cancelled ? ' is-cancelled' : '') + '">' +
					'<td data-label="Zeit">' + timeCell(item) + '</td>' +
					'<td data-label="Zug"><span class="dbf-train">' + escapeHtml(item.train) + '</span>' + messages(item) + '</td>' +
					'<td data-label="' + (isArrival ? 'Von' : 'Nach') + '">' + escapeHtml(item.destination || '–') + '</td>' +
					'<td data-label="Gleis">' + platformCell(item) + '</td>' +
				'</tr>'
			);
		}).join('');

		if (!rows) {
			rows = '<tr><td colspan="4">Keine Fahrten in diesem Zeitraum gefunden.</td></tr>';
		}

		return (
			'<div class="dbf-results__head">' +
				'<h3>' + escapeHtml(title) + '</h3>' +
				'<a href="' + escapeHtml(data.bahn_url) + '" target="_blank" rel="noopener noreferrer">Auf bahn.de öffnen</a>' +
			'</div>' +
			'<table class="dbf-table">' +
				'<thead><tr><th>Zeit</th><th>Zug</th><th>' + (isArrival ? 'Von' : 'Nach') + '</th><th>Gleis</th></tr></thead>' +
				'<tbody>' + rows + '</tbody>' +
			'</table>' +
			'<p class="dbf-source">' + escapeHtml(data.source || '') + '</p>'
		);
	}

	function renderConnections(widget, data) {
		var title = data.from.name + ' → ' + data.to.name;
		var rows = (data.items || []).map(function (item) {
			var arrival = item.arrival ? escapeHtml(item.arrival) : '–';
			var duration = item.duration ? escapeHtml(item.duration) + ' Std.' : 'Direkt';
			return (
				'<tr class="dbf-row' + (item.cancelled ? ' is-cancelled' : '') + '">' +
					'<td data-label="Abfahrt">' + timeCell(item) + '</td>' +
					'<td data-label="Ankunft"><div class="dbf-time">' + arrival + '</div></td>' +
					'<td data-label="Dauer">' + duration + '</td>' +
					'<td data-label="Zug"><span class="dbf-train">' + escapeHtml(item.train) + '</span>' + messages(item) + '</td>' +
					'<td data-label="Gleis">' + platformCell(item) + '</td>' +
				'</tr>'
			);
		}).join('');

		if (!rows) {
			rows = '<tr><td colspan="5">Keine Direktverbindung in diesem Zeitraum gefunden. Umsteigeverbindungen findest du auf bahn.de.</td></tr>';
		}

		return (
			'<div class="dbf-results__head">' +
				'<h3>' + escapeHtml(title) + '</h3>' +
				'<a href="' + escapeHtml(data.bahn_url) + '" target="_blank" rel="noopener noreferrer">Alle Verbindungen auf bahn.de</a>' +
			'</div>' +
			'<p class="dbf-note">' + escapeHtml(data.note || '') + '</p>' +
			'<table class="dbf-table">' +
				'<thead><tr><th>Abfahrt</th><th>Ankunft</th><th>Dauer</th><th>Zug</th><th>Gleis</th></tr></thead>' +
				'<tbody>' + rows + '</tbody>' +
			'</table>' +
			'<p class="dbf-source">' + escapeHtml(data.source || '') + '</p>'
		);
	}

	function bindSuggest(widget, input) {
		var list = input.parentNode.querySelector('.dbf-suggest');
		var timer = null;

		function hide() {
			list.hidden = true;
			list.innerHTML = '';
		}

		input.addEventListener('input', function () {
			var query = input.value.trim();
			window.clearTimeout(timer);
			if (query.length < 2) {
				hide();
				return;
			}
			timer = window.setTimeout(function () {
				request(widget, 'dbf_stations', { q: query }).then(function (data) {
					var stations = data.stations || [];
					if (!stations.length) {
						hide();
						return;
					}
					list.innerHTML = stations.map(function (station) {
						return '<li><button type="button" data-name="' + escapeHtml(station.name) + '">' + escapeHtml(station.name) + '</button></li>';
					}).join('');
					list.hidden = false;
				}).catch(function () {
					hide();
				});
			}, 220);
		});

		list.addEventListener('click', function (event) {
			var button = event.target.closest('button[data-name]');
			if (!button) {
				return;
			}
			input.value = button.getAttribute('data-name');
			hide();
		});

		input.addEventListener('blur', function () {
			window.setTimeout(hide, 150);
		});
	}

	function search(widget) {
		var form = qs(widget, '.dbf-form');
		var results = qs(widget, '.dbf-results');
		var mode = currentMode(widget);
		var datetime = form.elements.datetime.value;
		var limit = widget.getAttribute('data-limit') || '8';

		setStatus(widget, 'Fahrplan wird geladen …', false);
		results.hidden = true;

		var pending;
		if (mode === 'connections') {
			pending = request(widget, 'dbf_connections', {
				from: form.elements.from.value,
				to: form.elements.to.value,
				datetime: datetime,
				limit: limit
			}).then(function (data) {
				results.innerHTML = renderConnections(widget, data);
			});
		} else {
			pending = request(widget, 'dbf_board', {
				station: form.elements.station.value,
				mode: mode,
				datetime: datetime,
				limit: limit
			}).then(function (data) {
				results.innerHTML = renderBoard(widget, data);
			});
		}

		pending.then(function () {
			results.hidden = false;
			setStatus(widget, '', false);
		}).catch(function (error) {
			setStatus(widget, error.message, true);
		});
	}

	function initWidget(widget) {
		var form = qs(widget, '.dbf-form');
		setMode(widget, currentMode(widget));

		qsa(widget, '.dbf-tab').forEach(function (tab) {
			tab.addEventListener('click', function () {
				setMode(widget, tab.getAttribute('data-mode'));
				search(widget);
			});
		});

		qsa(widget, '[data-station-input]').forEach(function (input) {
			bindSuggest(widget, input);
		});

		var swap = qs(widget, '.dbf-swap');
		if (swap) {
			swap.addEventListener('click', function () {
				var from = form.elements.from.value;
				form.elements.from.value = form.elements.to.value;
				form.elements.to.value = from;
			});
		}

		form.addEventListener('submit', function (event) {
			event.preventDefault();
			search(widget);
		});

		search(widget);
	}

	ready(function () {
		qsa(document, '.dbf-widget').forEach(initWidget);
	});
})();
