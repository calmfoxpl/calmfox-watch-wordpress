/**
 * Calmfox Watch: strażnik koszyka i formularzy.
 *
 * Wtyczka wkleja ten plik do <head> jako skrypt inline, przed skryptami strony.
 * Tylko wtedy zobaczy błąd, który skrypt dodany do koszyka rzuca przy wczytaniu.
 *
 * Co zbiera: treść błędu JS, plik i wiersz, w którym padł, nieudane żądania
 * koszyka, zamówienia i formularzy (kod odpowiedzi i ścieżka bez parametrów)
 * oraz raz na dobę spis skryptów na stronach sklepu. Czego NIE zbiera:
 * wartości pól, treści formularzy, ciasteczek, adresów z parametrami.
 *
 * Wszystko jest w try/catch i nie zmienia działania strony. Strażnik, który
 * sam wysypuje koszyk, byłby gorszy niż jego brak.
 */
(function (w, d) {
	'use strict';
	var cfg = w.calmfoxWatchFront;
	if (!cfg || !cfg.url || !w.JSON || !w.URL) {
		return;
	}

	var MAX_REPORTS = 10;
	var ACTIONS = /(wc-ajax=|\/wp-json\/wc\/store|\/wc\/store\/|admin-ajax\.php|\/wp-json\/contact-form-7\/|\/wp-json\/wpforms|\/wp-json\/gf\/|\/wp-json\/fluentform|\/wp-json\/elementor)/;
	var FORMS = '.wpcf7,.gform_wrapper,.wpforms-container,.elementor-form,.frm-fluent-form,.fluentform,.frm_forms';
	var queue = [];
	var seen = {};
	var reported = 0;
	var scripts = null;
	var timer = null;

	function pageType() {
		if (cfg.page && cfg.page !== 'other') {
			return cfg.page;
		}
		try {
			if (d.querySelector(FORMS)) {
				return 'form';
			}
		} catch (e) {}

		return 'other';
	}

	/** Host i ścieżka, bez parametrów. Z parametrów zostaje tylko akcja WooCommerce. */
	function clean(url) {
		try {
			var u = new URL(url, w.location.href);
			var action = u.searchParams.get('wc-ajax');

			return (u.host === w.location.host ? '' : u.host) + u.pathname + (action ? '?wc-ajax=' + action : '');
		} catch (e) {
			return '';
		}
	}

	function push(kind, message, source) {
		if (reported >= MAX_REPORTS) {
			return;
		}
		message = String(message || '').slice(0, 200);
		source = String(source || '').slice(0, 200);
		var key = kind + '|' + message + '|' + source;
		if (seen[key]) {
			return;
		}
		seen[key] = 1;
		reported++;
		queue.push({k: kind, m: message, s: source});
		clearTimeout(timer);
		timer = setTimeout(flush, 3000);
	}

	/** Czy z tej strony w ogóle zgłaszamy: moduły ochrony wyznaczają zakres. */
	function watched(page) {
		return !!cfg.pages && cfg.pages.indexOf(page) !== -1;
	}

	function flush() {
		if (!queue.length && !scripts) {
			return;
		}
		var page = pageType();
		if (!watched(page)) {
			queue = [];
			scripts = null;
			return;
		}
		var report = {t: cfg.token, p: page, e: queue};
		if (scripts) {
			report.s = scripts;
		}
		queue = [];
		scripts = null;
		var body = JSON.stringify(report);
		try {
			if (w.navigator.sendBeacon && w.navigator.sendBeacon(cfg.url, body)) {
				return;
			}
		} catch (e) {}
		try {
			nativeFetch && nativeFetch.call(w, cfg.url, {method: 'POST', body: body, keepalive: true, credentials: 'omit'});
		} catch (e) {}
	}

	// Błędy skryptów. Nasłuch w fazie przechwytywania łapie też skrypt, który nie
	// wczytał się wcale (zdarzenie `error` na elemencie <script> nie bąbelkuje).
	w.addEventListener('error', function (ev) {
		try {
			var target = ev.target;
			if (target && target !== w && target.tagName) {
				if (target.tagName === 'SCRIPT' && target.src) {
					push('load', 'Skrypt się nie wczytał', clean(target.src));
				}
				return;
			}
			var file = ev.filename || '';
			if (/^(chrome|moz|safari|safari-web|ms-browser)-extension:/.test(file)) {
				return; // rozszerzenie przeglądarki odwiedzającego, nie strona
			}
			push('js', ev.message || 'Script error.', file ? clean(file) + ':' + (ev.lineno || 0) : '');
		} catch (e) {}
	}, true);

	w.addEventListener('unhandledrejection', function (ev) {
		try {
			var reason = ev.reason;
			var message = reason && reason.message ? reason.message : String(reason);
			var at = reason && reason.stack ? String(reason.stack).match(/(https?:\/\/[^\s)]+):(\d+):\d+/) : null;
			push('promise', message, at ? clean(at[1]) + ':' + at[2] : '');
		} catch (e) {}
	});

	function watchRequest(method, url, status) {
		if (!ACTIONS.test(url)) {
			return;
		}
		var u = new URL(url, w.location.href);
		if (u.host !== w.location.host) {
			return;
		}
		if (status === 0 || status >= 400) {
			push('request', (status ? 'HTTP ' + status : 'Brak odpowiedzi') + ' ' + method, clean(url));
		}
	}

	// Żądania koszyka i formularzy: jQuery (WooCommerce, CF7) idzie przez XHR,
	// koszyk blokowy i nowsze formularze przez fetch.
	var X = w.XMLHttpRequest;
	if (X && X.prototype) {
		var open = X.prototype.open;
		var send = X.prototype.send;
		X.prototype.open = function (method, url) {
			try {
				this.__cfw = [String(method || 'GET').toUpperCase(), String(url || '')];
			} catch (e) {}

			return open.apply(this, arguments);
		};
		X.prototype.send = function () {
			var xhr = this;
			try {
				if (xhr.__cfw && ACTIONS.test(xhr.__cfw[1])) {
					xhr.addEventListener('load', function () {
						try { watchRequest(xhr.__cfw[0], xhr.__cfw[1], xhr.status); } catch (e) {}
					});
					var lost = function () {
						try { watchRequest(xhr.__cfw[0], xhr.__cfw[1], 0); } catch (e) {}
					};
					xhr.addEventListener('error', lost);
					xhr.addEventListener('timeout', lost);
				}
			} catch (e) {}

			return send.apply(this, arguments);
		};
	}

	var nativeFetch = w.fetch;
	if (nativeFetch) {
		w.fetch = function (input, init) {
			var promise = nativeFetch.apply(w, arguments);
			try {
				var url = typeof input === 'string' ? input : (input && input.url) || String(input);
				if (ACTIONS.test(url)) {
					var method = String((init && init.method) || (input && input.method) || 'GET').toUpperCase();
					promise.then(function (response) {
						try { watchRequest(method, url, response.status); } catch (e) {}
					}, function (error) {
						try {
							if (!error || error.name !== 'AbortError') {
								watchRequest(method, url, 0);
							}
						} catch (e) {}
					});
				}
			} catch (e) {}

			return promise;
		};
	}

	// Spis skryptów na stronach sklepu i formularzy, raz na dobę z jednej przeglądarki.
	// Po nim zdarzenie mówi „od wczoraj na koszyku jest nowy skrypt X".
	w.addEventListener('load', function () {
		setTimeout(function () {
			try {
				var page = pageType();
				if (!watched(page)) {
					return;
				}
				var day = new Date().toISOString().slice(0, 10);
				try {
					if (w.localStorage.getItem('cfw-scripts-' + page) === day) {
						return;
					}
					w.localStorage.setItem('cfw-scripts-' + page, day);
				} catch (e) {
					if (Math.random() > 0.05) {
						return; // bez pamięci przeglądarki: co dwudziesta wizyta
					}
				}
				var list = [];
				var known = {};
				for (var i = 0; i < d.scripts.length && list.length < 60; i++) {
					var src = d.scripts[i].src;
					var item = src ? clean(src) : '';
					if (item && !known[item]) {
						known[item] = 1;
						list.push(item);
					}
				}
				scripts = list;
				flush();
			} catch (e) {}
		}, 2000);
	});

	w.addEventListener('pagehide', flush);
})(window, document);
