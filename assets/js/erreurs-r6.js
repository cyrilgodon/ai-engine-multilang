/**
 * Filet navigateur R6 commun aux plugins AI Engine (ai-engine-tools#17, lot L6a).
 *
 * Une erreur JS non attrapée (window error, unhandledrejection) envoie une description FERMÉE
 * (type, plugin, source, ligne, colonne, type d'erreur, page, écran) à la route
 * POST /wp-json/elevatio-r6/v1/journal-client. Jamais de message, de pile, d'URL ni de contenu.
 * `source` = liste fermée (standard v0.3 R6) : chemin seul d'un fichier .js de nos plugins sur la
 * même origine, sinon une catégorie (page, extension, blob, data, tiers, autre), sans position.
 * Au plus 5 envois par page, une fois par signature ; muet après 401/403/429 ; ne boucle jamais.
 * Expose window.ElevatioR6 (API version 2, lot L10) :
 * - messageAjax(xhr, defaut) : message du serveur (admin-ajax ou REST), sinon le texte par défaut ;
 * - signaler(err, code) : une erreur ATTRAPÉE remonte comme une erreur non attrapée, située au SITE D'APPEL
 *   (premier cadre de la pile hors de ce module), jamais au point de levée (jQuery, module) ; au plus 4 envois,
 *   le 5e reste au filet ; écrit aussi console.error ; `code` ne sert qu'à la console ;
 * - echecAjax(xhr, defaut) : rend messageAjax ; signale l'échec sauf si le corps porte data.correlation
 *   (le filet serveur L4 l'a déjà journalisé) ; un statut 0 après pagehide (sortie de page) n'est pas signalé.
 * L'appelant appelle signaler/echecAjax DIRECTEMENT (jamais via une fonction locale qui les enveloppe).
 * Spec : docs/spec-l10-reste-17.md (dépôt ai-engine-tools).
 *
 * COPIE IDENTIQUE dans chaque plugin (source canonique : ai-engine-elevatio-project,
 * ai-engine-elevatio/assets/js/erreurs-r6.js). Handle unique : elevatio-erreurs-r6.
 * Configuration : window.ElevatioR6Config { url, nonce, page, ecran, plugins, base }, posée par le serveur.
 *
 * Mode « commune » (lot L6c, standard v0.3.2 R6, aristote#10038) : pour un visiteur que la route du site
 * n'autorise pas, config { mode: 'commune', url, plugins, base }. Seules NOS erreurs (source = fichier de
 * nos plugins) partent vers la route commune de la flotte, en { code, type_erreur, ou, niveau }, par
 * fetch text/plain no-cors, sans cookie ni Referer (jamais sendBeacon : il porterait les cookies du domaine
 * de la route et le Referer de la page). Réponse jamais lue. Spec : docs/spec-l6c-route-commune-17.md.
 */
(function (racine) {
	'use strict';

	var MAX_ENVOIS = 5;
	var MAX_NOMBRE = 1000000;
	var MAX_SOURCE = 120;
	var SEGMENT = '[A-Za-z0-9_-][A-Za-z0-9._-]*';
	// Cadre de ce module (toute copie, minifiée ou non) : sauté pour situer un signalement au site d'appel.
	var MODULE = /\/erreurs-r6(?:\.min)?\.js(?:[?#].*)?$/;
	var TYPES = ['Error', 'TypeError', 'ReferenceError', 'SyntaxError', 'RangeError', 'URIError', 'EvalError', 'AggregateError', 'DOMException'];

	function messageAjax(xhr, defaut) {
		try {
			var j = xhr && xhr.responseJSON;
			var data = j && j.data;
			var m = (data && data.message) || (j && j.message);
			return (typeof m === 'string' && m) ? m : defaut;
		} catch { return defaut; } // ignore-erreur: getter piégé, le texte par défaut suffit
	}

	// Premier cadre positionné (« …:ligne:colonne ») d'une pile, en sautant ceux dont le fichier vérifie `sauter`.
	// V8 « at f (url:l:c) » ou « at url:l:c » ; Firefox/Safari « f@url:l:c ». Position = la dernière de la ligne.
	function premierCadre(pile, sauter) {
		var lignes = pile.split('\n');
		for (var i = 0; i < lignes.length; i++) {
			var m = /(?:^\s*at\s.*?|@)([^\s()@]+):(\d+):(\d+)\)?\s*$/.exec(lignes[i]);
			if (m && !(sauter && sauter.test(m[1]))) { return { fichier: m[1], ligne: m[2], colonne: m[3] }; }
		}
		return {};
	}

	// Route commune : requête simple (text/plain, sans préflight), sans cookie ni Referer. Ne lève jamais.
	function transporterCommune(w, url, texte) {
		try {
			if (!w || typeof w.fetch !== 'function') { return ''; }
			var p = w.fetch(url, { method: 'POST', mode: 'no-cors', credentials: 'omit', referrerPolicy: 'no-referrer', keepalive: true, headers: { 'Content-Type': 'text/plain' }, body: texte });
			if (p && typeof p.then === 'function') { p.then(null, function () { /* ignore-erreur: échec d'envoi, le filet ne boucle jamais */ }); }
			return 'fetch';
		} catch { /* ignore-erreur: le filet ne lève jamais */ }
		return '';
	}

	function creer(w, cfg, envoi) {
		cfg = cfg || {};
		var commune = cfg.mode === 'commune';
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
			try { u = new URL(s, w.location.href); } catch { return { source: 'autre' }; } // ignore-erreur: URL illisible = catégorie autre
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

		// Objet de n'importe quel royaume (une erreur née dans une iframe échoue à `instanceof Object`).
		function objet(x) {
			return x !== null && (typeof x === 'object' || typeof x === 'function');
		}

		// Premier cadre positionné (« …:ligne:colonne ») d'une pile, QUELLE QUE SOIT son extension (inline,
		// <anonymous>, gtag/js?…) : c'est lui qui a levé ; il est classé ensuite, et s'il n'est pas à nous
		// rien ne part en commune. Les cadres natifs sans position sont sautés. Sert à situer, ne part jamais.
		// L'en-tête « Nom: message » (V8) est retiré d'abord : un message ne se fait pas passer pour un cadre.
		function cadre(err) {
			if (!objet(err)) { return {}; }
			var pile = typeof err.stack === 'string' ? err.stack : '';
			var nom = typeof err.name === 'string' ? err.name : '';
			var msg = typeof err.message === 'string' ? err.message : '';
			var tete = msg ? nom + ': ' + msg : nom;
			if (tete && pile.indexOf(tete) === 0) { pile = pile.slice(tete.length); }
			return premierCadre(pile, null);
		}

		// Site d'appel d'un signalement : premier cadre hors de ce module. Sans pile : {} (source « autre »).
		function cadreAppel() {
			var pile = new Error().stack;
			return typeof pile === 'string' ? premierCadre(pile, MODULE) : {};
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

		// Corps de la route commune : nos erreurs seulement, champs fermés, `ou` = chemin[:ligne:colonne].
		function corpsCommune(ev) {
			if (ev.plugin === 'autre' || ev.source.charAt(0) !== '/') { return null; }
			var c = { code: ev.type === 'rejet' ? 'client_js_rejet' : 'client_js_erreur' };
			if (ev.type_erreur) { c.type_erreur = ev.type_erreur; }
			c.ou = ev.source + (ev.ligne !== undefined ? ':' + ev.ligne + (ev.colonne !== undefined ? ':' + ev.colonne : '') : '');
			c.niveau = 'error';
			return c;
		}

		// `signale` : erreur attrapée, bornée à MAX_ENVOIS - 1 pour laisser le dernier envoi au filet.
		function envoyer(ev, signale) {
			if (muet || envoyes >= (signale ? MAX_ENVOIS - 1 : MAX_ENVOIS) || !cfg.url) { return; }
			var corps = commune ? corpsCommune(ev) : ev;
			if (!corps) { return; }
			var sig = [ev.type, ev.plugin, ev.source, ev.ligne, ev.colonne].join('|');
			if (vus[sig]) { return; }
			vus[sig] = true;
			envoyes++;
			if (commune) {
				try { envoi(cfg.url, JSON.stringify(corps)); } catch { /* ignore-erreur: le filet ne lève jamais */ }
				return;
			}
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
				}, function () { /* ignore-erreur: échec d'envoi, le filet ne boucle jamais */ });
			} catch { /* ignore-erreur: le filet ne lève jamais */ }
		}

		function surErreur(e) {
			// Écouteur en phase de bouillonnement : les erreurs de chargement de ressource n'arrivent pas ici.
			// try : un getter `stack`/`name` qui lève ou un Proxy révoqué ne font jamais lever l'écouteur.
			try {
				if (!e || e.target && e.target !== w) { return; }
				var err = objet(e.error) ? e.error : null;
				var c = cadre(err);
				var fichier = e.filename || c.fichier;
				// La position de la pile ne complète l'événement que si elle porte sur le même fichier.
				var meme = !e.filename || c.fichier === e.filename;
				var ligne = e.lineno || (meme ? c.ligne : undefined);
				var colonne = e.colno || (meme ? c.colonne : undefined);
				envoyer(evenement('erreur', fichier, ligne, colonne, err));
			} catch { /* ignore-erreur: le filet ne lève jamais */ }
		}

		function surRejet(e) {
			try {
				var err = e && objet(e.reason) ? e.reason : null;
				var c = cadre(err);
				envoyer(evenement('rejet', c.fichier, c.ligne, c.colonne, err));
			} catch { /* ignore-erreur: le filet ne lève jamais */ }
		}

		function consigner(err, code) {
			try {
				var c = w && w.console;
				// eslint-disable-next-line no-console -- ignore-erreur: sortie console du filet (le signal part au serveur)
				if (c && typeof c.error === 'function') { c.error('[elevatio-r6] ' + (typeof code === 'string' ? code : 'erreur'), err); }
			} catch { /* ignore-erreur: la console ne fait jamais lever le filet */ }
		}

		// Erreur attrapée : console + envoi situé au site d'appel. Ne lève jamais.
		function signaler(err, code) {
			consigner(err, code);
			try {
				var c = cadreAppel();
				envoyer(evenement('erreur', c.fichier, c.ligne, c.colonne, objet(err) ? err : null), true);
			} catch { /* ignore-erreur: le filet ne lève jamais */ }
		}

		// Échec ajax : message pour l'écran ; signal sauf si le serveur l'a déjà journalisé (data.correlation).
		function echecAjax(xhr, defaut) {
			var message = messageAjax(xhr, defaut);
			try {
				var j = xhr && xhr.responseJSON;
				var corr = j && j.data && j.data.correlation;
				if (typeof corr === 'string' && corr) { return message; }
				var statut = nombre(xhr && xhr.status);
				if (statut === undefined) { statut = 0; }
				if (statut === 0 && sortie) { return message; }
				var err = new Error('ajax_' + statut);
				consigner(err, 'ajax_' + statut);
				var c = cadreAppel();
				envoyer(evenement('erreur', c.fichier, c.ligne, c.colonne, err), true);
			} catch { /* ignore-erreur: le filet ne lève jamais */ }
			return message;
		}

		var sortie = false;

		return {
			evenement: evenement, envoyer: envoyer, surErreur: surErreur, surRejet: surRejet,
			signaler: signaler, echecAjax: echecAjax,
			sortir: function () { sortie = true; },
			etat: function () { return { envoyes: envoyes, muet: muet, nonce: nonce, sortie: sortie }; }
		};
	}

	if (typeof module === 'object' && module.exports) {
		module.exports = { creer: creer, messageAjax: messageAjax, transporterCommune: transporterCommune, premierCadre: premierCadre };
		return;
	}
	if (!racine || (racine.ElevatioR6 && racine.ElevatioR6.version)) { return; }
	var cfg = racine.ElevatioR6Config;
	var filet = null;
	if (cfg && cfg.url) {
		if (cfg.mode === 'commune') {
			filet = creer(racine, cfg, function (url, texte) { transporterCommune(racine, url, texte); });
		} else if (typeof racine.fetch === 'function') {
			filet = creer(racine, cfg, function (url, opts) { return racine.fetch(url, opts); });
		}
	}
	// Sans filet (pas de config, pas d'url, pas de fetch) : signaler et echecAjax écrivent en console seulement.
	var api = filet || creer(racine, {}, null);
	racine.ElevatioR6 = { version: 2, messageAjax: messageAjax, signaler: api.signaler, echecAjax: api.echecAjax };
	if (!filet) { return; }
	racine.addEventListener('error', filet.surErreur);
	racine.addEventListener('unhandledrejection', filet.surRejet);
	racine.addEventListener('pagehide', filet.sortir);
}(typeof window !== 'undefined' ? window : null));
