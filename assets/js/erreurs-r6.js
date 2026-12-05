/**
 * Filet navigateur R6 commun aux plugins AI Engine (ai-engine-tools#17, lot L6a).
 *
 * Une erreur JS non attrapée (window error, unhandledrejection) envoie une description FERMÉE
 * (type, plugin, source, ligne, colonne, type d'erreur, page, écran) à la route
 * POST /wp-json/elevatio-r6/v1/journal-client. Jamais de message, de pile, d'URL ni de contenu.
 * `source` = liste fermée (standard v0.3 R6) : chemin seul d'un fichier .js de nos plugins sur la
 * même origine, sinon une catégorie (page, extension, blob, data, tiers, autre), sans position.
 * Au plus 5 envois par page, une fois par signature ; muet après 401/403/429 ; ne boucle jamais.
 * Expose window.ElevatioR6.messageAjax(xhr, defaut) : message du serveur (admin-ajax ou REST),
 * sinon le texte par défaut.
 *
 * COPIE IDENTIQUE dans chaque plugin (source canonique : ai-engine-elevatio-project,
 * ai-engine-elevatio/assets/js/erreurs-r6.js). Handle unique : elevatio-erreurs-r6.
 * Configuration : window.ElevatioR6Config { url, nonce, page, ecran, plugins, base }, posée par le serveur.
 */
(function (racine) {
	'use strict';

	var MAX_ENVOIS = 5;
	var MAX_NOMBRE = 1000000;
	var MAX_SOURCE = 120;
	var SEGMENT = '[A-Za-z0-9_-][A-Za-z0-9._-]*';
	var TYPES = ['Error', 'TypeError', 'ReferenceError', 'SyntaxError', 'RangeError', 'URIError', 'EvalError', 'AggregateError', 'DOMException'];

	function messageAjax(xhr, defaut) {
		var j = xhr && xhr.responseJSON;
		var data = j && j.data;
		var m = (data && data.message) || (j && j.message);
		return (typeof m === 'string' && m) ? m : defaut;
	}

	function creer(w, cfg, envoi) {
		cfg = cfg || {};
		var envoyes = 0;
		var vus = {};
		var muet = false;
		var nonce = typeof cfg.nonce === 'string' ? cfg.nonce : '';
		var plugins = Array.isArray(cfg.plugins) ? cfg.plugins : [];

		var base = typeof cfg.base === 'string' && /^(\/[A-Za-z0-9._-]+)*$/.test(cfg.base) ? cfg.base : null;
		var motif = base === null ? null : new RegExp('^' + base.replace(/\./g, '\\.') + '/([a-z0-9_-]+)/(?:' + SEGMENT + '/)*' + SEGMENT + '\\.m?js$');

		// Liste fermée (standard v0.3 R6) : le chemin d'un fichier de nos plugins, ou une catégorie.
		function classer(url) {
			var s = String(url || '');
			if (!s) { return { source: 'autre' }; }
			if (/^blob:/i.test(s)) { return { source: 'blob' }; }
			if (/^data:/i.test(s)) { return { source: 'data' }; }
			if (/^[a-z-]*extension:/i.test(s)) { return { source: 'extension' }; }
			var u;
			try { u = new URL(s, w.location.href); } catch { return { source: 'autre' }; }
			if (u.protocol !== 'http:' && u.protocol !== 'https:') { return { source: 'autre' }; }
			if (u.origin !== w.location.origin) { return { source: 'tiers' }; }
			var m = motif ? motif.exec(u.pathname) : null;
			if (m && plugins.indexOf(m[1]) >= 0 && u.pathname.length <= MAX_SOURCE) {
				return { source: u.pathname, plugin: m[1], position: true };
			}
			return { source: /\.m?js$/i.test(u.pathname) ? 'autre' : 'page' };
		}

		function nombre(n) {
			n = Number(n);
			if (!isFinite(n) || n < 0) { return undefined; }
			return Math.min(Math.floor(n), MAX_NOMBRE);
		}

		// Premier cadre « fichier.js:ligne:colonne » d'une pile : sert à situer, ne part jamais.
		function cadre(err) {
			var pile = err && typeof err.stack === 'string' ? err.stack : '';
			var m = /((?:[a-z][a-z0-9+.-]*:)?\/\/[^\s()]+?\.js)(?:\?[^\s():]*)?:(\d+):(\d+)/.exec(pile);
			return m ? { fichier: m[1], ligne: m[2], colonne: m[3] } : {};
		}

		function evenement(type, fichier, ligne, colonne, err) {
			var ev = { type: type };
			var cl = classer(fichier);
			ev.plugin = cl.plugin || 'autre';
			ev.source = cl.source;
			if (cl.position) {
				var l = nombre(ligne);
				var c = nombre(colonne);
				if (l !== undefined) { ev.ligne = l; }
				if (c !== undefined) { ev.colonne = c; }
			}
			var nom = err && typeof err.name === 'string' ? err.name : '';
			if (nom) { ev.type_erreur = TYPES.indexOf(nom) >= 0 ? nom : 'autre'; }
			if (cfg.page === 'admin' || cfg.page === 'public') { ev.page = cfg.page; }
			if (typeof cfg.ecran === 'string' && /^[a-z0-9_-]{1,31}$/.test(cfg.ecran)) { ev.ecran = cfg.ecran; }
			return ev;
		}

		function envoyer(ev) {
			if (muet || envoyes >= MAX_ENVOIS || !cfg.url) { return; }
			var sig = [ev.type, ev.plugin, ev.source, ev.ligne, ev.colonne].join('|');
			if (vus[sig]) { return; }
			vus[sig] = true;
			envoyes++;
			try {
				envoi(cfg.url, {
					method: 'POST',
					keepalive: true,
					credentials: 'same-origin',
					headers: { 'Content-Type': 'application/json', 'X-WP-Nonce': nonce },
					body: JSON.stringify(ev)
				}).then(function (r) {
					var frais = r && r.headers && typeof r.headers.get === 'function' ? r.headers.get('X-WP-Nonce') : null;
					if (frais) { nonce = frais; }
					if (r && (r.status === 401 || r.status === 403 || r.status === 429)) { muet = true; }
				}, function () { /* échec d'envoi ignoré : le filet ne boucle jamais */ });
			} catch { /* idem : le filet ne lève jamais */ }
		}

		function surErreur(e) {
			// Écouteur en phase de bouillonnement : les erreurs de chargement de ressource n'arrivent pas ici.
			if (!e || e.target && e.target !== w) { return; }
			var err = e.error;
			var c = cadre(err);
			envoyer(evenement('erreur', e.filename || c.fichier, e.lineno || c.ligne, e.colno || c.colonne, err));
		}

		function surRejet(e) {
			var err = e && e.reason;
			var c = cadre(err);
			envoyer(evenement('rejet', c.fichier, c.ligne, c.colonne, err instanceof Object ? err : null));
		}

		return { evenement: evenement, envoyer: envoyer, surErreur: surErreur, surRejet: surRejet, etat: function () { return { envoyes: envoyes, muet: muet, nonce: nonce }; } };
	}

	if (typeof module === 'object' && module.exports) {
		module.exports = { creer: creer, messageAjax: messageAjax };
		return;
	}
	if (!racine || (racine.ElevatioR6 && racine.ElevatioR6.version)) { return; }
	racine.ElevatioR6 = { version: 1, messageAjax: messageAjax };
	var cfg = racine.ElevatioR6Config;
	if (!cfg || !cfg.url || typeof racine.fetch !== 'function') { return; }
	var filet = creer(racine, cfg, function (url, opts) { return racine.fetch(url, opts); });
	racine.addEventListener('error', filet.surErreur);
	racine.addEventListener('unhandledrejection', filet.surRejet);
}(typeof window !== 'undefined' ? window : null));
