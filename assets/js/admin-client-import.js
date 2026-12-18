/**
 * Klantimport: houdt de voortgangsbalk bij door de importstatus te pollen.
 *
 * Pollt elke paar seconden zolang er een run loopt (of direct na een
 * geslaagde start) en stopt zodra de run klaar of inactief is. De server
 * rendert de beginstand; dit script werkt dezelfde elementen bij.
 */
(function () {
	'use strict';

	var cfg  = window.ecsClientImport;
	var root = document.getElementById('ecs-client-import');
	if (!cfg || !root) return;

	var MAX_FAILURES = 5;

	var el = {
		status:    root.querySelector('.ecs-import-status'),
		phase:     root.querySelector('[data-ecs-import="phase"]'),
		track:     root.querySelector('.ecs-import-progress__track'),
		fill:      root.querySelector('.ecs-import-progress__fill'),
		percent:   root.querySelector('[data-ecs-import="percent"]'),
		processed: root.querySelector('[data-ecs-import="processed"]'),
		counts:    root.querySelector('[data-ecs-import="counts"]'),
		activity:  root.querySelector('[data-ecs-import="last-activity"]'),
		stalled:   document.getElementById('ecs-import-stalled'),
		notices:   document.getElementById('ecs-import-notices'),
		form:      document.getElementById('ecs-run-import-form'),
		button:    document.getElementById('ecs-run-import')
	};

	// Ook na een "gestart"-redirect: is de run bij de eerste poll al klaar,
	// dan is dat een echte afronding en hoort daar de melding bij.
	var wasRunning = !!cfg.poll;
	var failures   = 0;

	/* --------------------------------------------------------
	 * Helpers
	 * ------------------------------------------------------ */

	// Minimale sprintf voor de vertaalde strings: %1$s-stijl en losse %s/%d.
	function format(str, args) {
		var i = 0;
		return String(str).replace(/%(?:(\d+)\$)?[sd]/g, function (match, pos) {
			var value = pos ? args[parseInt(pos, 10) - 1] : args[i++];
			return value === undefined ? match : String(value);
		});
	}

	function number(n) {
		var lang = document.documentElement.lang || undefined;
		try {
			return Number(n || 0).toLocaleString(lang);
		} catch (e) {
			return String(n || 0);
		}
	}

	function setText(node, text) {
		if (node) node.textContent = text;
	}

	function notice(type, text) {
		if (!el.notices) return;
		var div = document.createElement('div');
		var p   = document.createElement('p');
		div.className = 'notice notice-' + type;
		p.textContent = text;
		div.appendChild(p);
		el.notices.innerHTML = '';
		el.notices.appendChild(div);
	}

	function setButton(running) {
		if (!el.button) return;
		el.button.disabled = !!running;
		el.button.value = running ? cfg.i18n.busyLabel : cfg.i18n.runLabel;
	}

	/* --------------------------------------------------------
	 * Weergave
	 * ------------------------------------------------------ */

	function render(s) {
		var percent = Math.max(0, Math.min(100, parseInt(s.percent, 10) || 0));

		setText(el.phase, cfg.i18n.phases[s.phase] || '');
		setText(el.percent, percent + '%');
		if (el.fill) el.fill.style.width = percent + '%';
		if (el.track) el.track.setAttribute('aria-valuenow', String(percent));

		setText(el.processed, format(cfg.i18n.processed, [number(s.processed), number(s.total)]));
		setText(el.counts, format(cfg.i18n.counts, [
			number(s.created), number(s.updated), number(s.skipped), number(s.deleted)
		]));
		setText(el.activity, s.last_activity || '—');

		if (el.stalled) el.stalled.hidden = !s.stalled;
		if (el.status) {
			el.status.classList.toggle('is-running', !!s.running);
			el.status.classList.toggle('is-done', !s.running && s.phase === 'done');
		}

		setButton(s.running);
	}

	// Productlijsten opnieuw ophalen; de server rendert (en escapet) de HTML.
	function refreshItems() {
		var target = document.getElementById('ecs-import-items');
		if (!target) return;

		var body = new URLSearchParams();
		body.append('action', 'ecs_client_import_items');
		body.append('nonce', cfg.nonce);

		fetch(cfg.ajaxUrl, { method: 'POST', credentials: 'same-origin', body: body })
			.then(function (response) {
				return response.json();
			})
			.then(function (res) {
				if (res && res.success && res.data && typeof res.data.html === 'string') {
					target.innerHTML = res.data.html;
				}
			})
			.catch(function () {
				// Niet erg: de oude lijsten blijven staan tot de volgende pageload.
			});
	}

	function finished(s) {
		refreshItems();

		if (s.phase === 'done') {
			notice('success', format(cfg.i18n.finished, [
				number(s.created), number(s.updated), number(s.skipped), number(s.deleted)
			]));
		} else {
			notice('warning', cfg.i18n.stopped);
		}
	}

	/* --------------------------------------------------------
	 * Pollen
	 * ------------------------------------------------------ */

	function schedule() {
		window.setTimeout(poll, cfg.interval);
	}

	function poll() {
		var body = new URLSearchParams();
		body.append('action', 'ecs_client_import_status');
		body.append('nonce', cfg.nonce);

		fetch(cfg.ajaxUrl, { method: 'POST', credentials: 'same-origin', body: body })
			.then(function (response) {
				return response.json();
			})
			.then(function (res) {
				// Een verlopen nonce geeft -1 terug, een onbekende actie 0.
				if (!res || !res.success) {
					notice('error', (res && res.data && res.data.message) || cfg.i18n.statusError);
					return;
				}

				failures = 0;
				render(res.data);

				if (res.data.running) {
					wasRunning = true;
					schedule();
				} else if (wasRunning) {
					wasRunning = false;
					finished(res.data);
				}
			})
			.catch(function () {
				// Netwerkhapering: gewoon opnieuw proberen, maar niet eindeloos.
				failures++;
				if (failures >= MAX_FAILURES) {
					notice('error', cfg.i18n.statusError);
					return;
				}
				schedule();
			});
	}

	// Dubbel klikken voorkomen; de server weigert een tweede run ook al.
	if (el.form && el.button) {
		el.form.addEventListener('submit', function () {
			el.button.disabled = true;
		});
	}

	if (cfg.poll && el.status) {
		schedule();
	}

})();
