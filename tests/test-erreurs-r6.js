/**
 * Tests du filet navigateur R6 (ai-engine-tools#17, L6a). Node, sans dépendance.
 * Usage : node tests/test-erreurs-r6.js [chemin/vers/erreurs-r6.js]  → rc 0 si tout passe.
 */
'use strict';
var chemin = process.argv[2] || require('path').join(__dirname, '../assets/js/erreurs-r6.js');
var R6 = require(chemin);

var echecs = 0, n = 0;
function verifie(ok, quoi) { n++; if (!ok) { echecs++; console.log('[KO] ' + quoi); } }

var W = { nom: 'fenetre', location: { href: 'https://site.exemple/wp-admin/admin.php?page=documents', origin: 'https://site.exemple' } };
var P = '/wp-content/plugins/';
var B = 'https://site.exemple' + P;
var CFG = { url: '/wp-json/elevatio-r6/v1/journal-client', nonce: 'n1', page: 'admin', ecran: 'ai-engine-elevatio-documents', plugins: ['ai-engine-elevatio', 'ai-engine-audits'], base: '/wp-content/plugins' };

function banc(statut, entete) {
	var envois = [];
	var promesses = [];
	var filet = R6.creer(W, CFG, function (url, opts) {
		envois.push({ url: url, opts: opts, corps: JSON.parse(opts.body) });
		var p = Promise.resolve({ status: statut || 204, headers: { get: function (h) { return h === 'X-WP-Nonce' ? (entete || null) : null; } } });
		promesses.push(p);
		return p;
	});
	return { filet: filet, envois: envois, fin: function () { return Promise.all(promesses).then(function () { return new Promise(function (r) { setImmediate(r); }); }); } };
}
function erreurEv(fichier, ligne, colonne, err) {
	return { target: W, filename: fichier, lineno: ligne, colno: colonne, message: 'secret du DOM', error: err };
}

(async function () {
	// 1. Erreur dans un de nos plugins : description fermée, rien d'autre.
	var b = banc();
	var err = new TypeError('valeur du client');
	b.filet.surErreur(erreurEv(B + 'ai-engine-audits/assets/js/admin.js?ver=1.2#x', 12, 34, err));
	verifie(b.envois.length === 1, 'une erreur → un envoi');
	var e = b.envois[0] || { corps: {}, opts: { headers: {} } };
	var attendu = { type: 'erreur', plugin: 'ai-engine-audits', source: P + 'ai-engine-audits/assets/js/admin.js', ligne: 12, colonne: 34, type_erreur: 'TypeError', page: 'admin', ecran: 'ai-engine-elevatio-documents' };
	verifie(JSON.stringify(e.corps) === JSON.stringify(attendu), 'corps exact (chemin seul : ni schéma, ni hôte, ni ?ver, ni fragment)');
	verifie(e.opts.body.indexOf('secret') < 0 && e.opts.body.indexOf('valeur du client') < 0 && e.opts.body.indexOf('http') < 0 && e.opts.body.indexOf('site.exemple') < 0, 'ni message, ni URL, ni hôte dans le corps');
	verifie(e.opts.method === 'POST' && e.opts.keepalive === true && e.opts.credentials === 'same-origin', 'POST keepalive same-origin');
	verifie(e.opts.headers['Content-Type'] === 'application/json' && e.opts.headers['X-WP-Nonce'] === 'n1', 'en-têtes JSON et nonce');
	verifie(e.opts.body.length <= 1024, 'corps sous 1024 octets');

	// 2. Dédoublonnage et plafond de 5.
	b.filet.surErreur(erreurEv(B + 'ai-engine-audits/assets/js/admin.js', 12, 34, err));
	verifie(b.envois.length === 1, 'même signature → pas de second envoi');
	for (var i = 0; i < 10; i++) { b.filet.surErreur(erreurEv(B + 'ai-engine-audits/assets/js/admin.js', 100 + i, 1, err)); }
	verifie(b.envois.length === 5, 'plafond de 5 envois par page');

	// 3. Script d'un autre plugin (même origine) : source autre, sans position.
	b = banc();
	b.filet.surErreur(erreurEv(B + 'woocommerce/assets/js/cart.js', 5, 6, new Error('x')));
	verifie(JSON.stringify(b.envois[0].corps) === JSON.stringify({ type: 'erreur', plugin: 'autre', source: 'autre', type_erreur: 'Error', page: 'admin', ecran: 'ai-engine-elevatio-documents' }), 'autre plugin : source autre, sans position');
	b.filet.surErreur(erreurEv(B + 'jetpack/x.js', 9, 9, new Error('y')));
	verifie(b.envois.length === 1, 'tiers : une seule signature « autre » par page');
	b = banc();
	b.filet.surErreur({ target: W, filename: '', lineno: 0, colno: 0, message: 'Script error.', error: null });
	verifie(b.envois.length === 1 && JSON.stringify(b.envois[0].corps) === JSON.stringify({ type: 'erreur', plugin: 'autre', source: 'autre', page: 'admin', ecran: 'ai-engine-elevatio-documents' }), 'Script error. cross-origin : envoi minimal, sans type_erreur');

	// 4. Normalisation des nombres et types d'erreur.
	b = banc();
	b.filet.surErreur(erreurEv(B + 'ai-engine-elevatio/x.min.js', 3, 5000000, { name: 'MonErreur' }));
	verifie(b.envois[0].corps.colonne === 1000000, 'colonne bornée à 1 000 000');
	verifie(b.envois[0].corps.type_erreur === 'autre', 'type d\'erreur inconnu → autre');
	b.filet.surErreur(erreurEv(B + 'ai-engine-elevatio/y.js', -4, 'abc', null));
	verifie(b.envois[1].corps.ligne === undefined && b.envois[1].corps.colonne === undefined, 'ligne négative et colonne non numérique omises');

	// 5. Erreur de ressource (cible ≠ fenêtre) ignorée.
	b = banc();
	b.filet.surErreur({ target: { tagName: 'IMG' }, filename: '', error: null });
	verifie(b.envois.length === 0, 'erreur de chargement de ressource ignorée');

	// 6. Rejet : situé par la pile, la pile ne part pas.
	b = banc();
	var rej = new RangeError('donnée');
	rej.stack = 'RangeError: donnée\n    at f (' + B + 'ai-engine-elevatio/assets/js/chat.js?ver=2:40:7)\n    at g (' + B + 'autre/z.js:1:1)';
	b.filet.surRejet({ reason: rej });
	verifie(JSON.stringify(b.envois[0].corps) === JSON.stringify({ type: 'rejet', plugin: 'ai-engine-elevatio', source: P + 'ai-engine-elevatio/assets/js/chat.js', ligne: 40, colonne: 7, type_erreur: 'RangeError', page: 'admin', ecran: 'ai-engine-elevatio-documents' }), 'rejet situé par le premier cadre');
	verifie(b.envois[0].opts.body.indexOf('donnée') < 0 && b.envois[0].opts.body.indexOf('at f') < 0, 'rejet : ni message ni pile');
	b.filet.surRejet({ reason: 'chaîne libre' });
	verifie(b.envois.length === 2 && JSON.stringify(b.envois[1].corps) === JSON.stringify({ type: 'rejet', plugin: 'autre', source: 'autre', page: 'admin', ecran: 'ai-engine-elevatio-documents' }), 'rejet d\'une chaîne : rien de la chaîne');

	// 7. Silence après 403, nonce frais repris.
	b = banc(403);
	b.filet.surErreur(erreurEv(B + 'ai-engine-elevatio/a.js', 1, 1, null));
	await b.fin();
	b.filet.surErreur(erreurEv(B + 'ai-engine-elevatio/a.js', 2, 1, null));
	verifie(b.envois.length === 1 && b.filet.etat().muet === true, 'après 403 : muet');
	b = banc(204, 'n2');
	b.filet.surErreur(erreurEv(B + 'ai-engine-elevatio/a.js', 1, 1, null));
	await b.fin();
	b.filet.surErreur(erreurEv(B + 'ai-engine-elevatio/a.js', 2, 1, null));
	verifie(b.envois[1] && b.envois[1].opts.headers['X-WP-Nonce'] === 'n2', 'nonce frais repris de la réponse');

	// 8. Un envoi qui échoue ne boucle pas.
	var appels = 0;
	var f = R6.creer(W, CFG, function () { appels++; return Promise.reject(new Error('réseau')); });
	f.surErreur(erreurEv(B + 'ai-engine-elevatio/a.js', 1, 1, null));
	await new Promise(function (r) { setImmediate(r); });
	verifie(appels === 1, 'échec réseau : un seul appel, pas de boucle');
	var g = R6.creer(W, CFG, function () { throw new Error('fetch absent'); });
	g.surErreur(erreurEv(B + 'ai-engine-elevatio/a.js', 1, 1, null));
	verifie(true, 'exception de fetch avalée');

	// 9. Écran hors alphabet non envoyé ; sans url, rien.
	var h = R6.creer(W, { url: '/r', ecran: 'A'.repeat(40), page: 'x', plugins: [] }, function (u, o) { h.dernier = JSON.parse(o.body); return Promise.resolve({ status: 204 }); });
	h.surErreur(erreurEv('', 0, 0, null));
	verifie(h.dernier && h.dernier.ecran === undefined && h.dernier.page === undefined, 'écran et page hors alphabet omis');
	var appelsSansUrl = 0;
	R6.creer(W, { plugins: [] }, function () { appelsSansUrl++; return Promise.resolve({}); }).surErreur(erreurEv('', 0, 0, null));
	verifie(appelsSansUrl === 0, 'sans url configurée : aucun envoi');

	// 9 bis. Liste fermée de source (standard v0.3 R6, spec v4).
	var JETON = 'idtest4242';
	function un(fichier, ligne, w, cfg) {
		var corps = null, brut = '';
		R6.creer(w || W, cfg || CFG, function (u, o) { brut = o.body; corps = JSON.parse(o.body); return Promise.resolve({ status: 204 }); })
			.surErreur({ target: w || W, filename: fichier, lineno: ligne, colno: 3, error: new Error('x') });
		return { corps: corps || {}, brut: brut };
	}
	function categorie(fichier, attendue, quoi) {
		var r = un(fichier, 7);
		verifie(r.corps.source === attendue && r.corps.plugin === 'autre' && r.corps.ligne === undefined && r.corps.colonne === undefined && r.brut.indexOf(JETON) < 0, quoi + ' → ' + attendue + ', sans position ni identifiant');
	}
	var pg = un('https://site.exemple/compte/' + JETON + '/tableau?onglet=' + JETON, 5);
	verifie(pg.corps.source === 'page' && pg.corps.ligne === undefined && pg.brut.split(JETON).length - 1 === 0, 'script en ligne, chemin de page avec identifiant → page, identifiant compté 0 fois');
	categorie('https://site.exemple/wp-admin/admin.php', 'page', 'page d\'admin');
	categorie(B + 'ai-engine-elevatio/' + JETON + '.php', 'page', 'page PHP sous un plugin');
	categorie('blob:https://site.exemple/' + JETON, 'blob', 'blob');
	categorie('data:text/javascript,' + JETON, 'data', 'data');
	categorie('chrome-extension://' + JETON + '/x.js', 'extension', 'extension Chrome');
	categorie('moz-extension://' + JETON + '/x.js', 'extension', 'extension Firefox');
	categorie('https://cdn.' + JETON + '.exemple' + P + 'ai-engine-elevatio/a.js', 'tiers', 'même chemin, autre origine');
	categorie('//cdn.' + JETON + '.exemple' + P + 'ai-engine-elevatio/a.js', 'tiers', 'autre origine relative au schéma');
	categorie('http://site.exemple' + P + 'ai-engine-elevatio/a.js', 'tiers', 'même hôte en http (autre origine)');
	categorie('https://site.exemple/wp-includes/js/' + JETON + '.js', 'autre', 'script du cœur');
	categorie(B + 'ai-engine-elevatio/../../../' + JETON + '/a.js', 'autre', 'remontée .. normalisée hors des plugins');
	categorie(B + 'ai-engine-elevatio/.' + JETON + '/a.js', 'autre', 'segment caché');
	categorie(B + 'ai-engine-elevatio/' + 'a'.repeat(120) + '.js', 'autre', 'chemin de plus de 120 caractères');
	categorie(B + 'ai-engine-elevatio/' + JETON + '.JS', 'autre', 'extension .JS');
	categorie('javascript:' + JETON, 'autre', 'schéma javascript:');
	categorie('ht tp://' + JETON, 'page', 'URL illisible résolue comme chemin relatif de page');
	var mjs = un(B + 'ai-engine-elevatio/assets/x.mjs', 8);
	verifie(mjs.corps.source === P + 'ai-engine-elevatio/assets/x.mjs' && mjs.corps.ligne === 8, 'module .mjs de nos plugins : chemin et position');
	var rel = un(P + 'ai-engine-audits/a.js', 9);
	verifie(rel.corps.source === P + 'ai-engine-audits/a.js' && rel.corps.plugin === 'ai-engine-audits', 'URL relative résolue sur la page');
	var sansBase = un(B + 'ai-engine-elevatio/a.js', 9, W, { url: '/r', plugins: ['ai-engine-elevatio'] });
	verifie(sansBase.corps.source === 'autre' && sansBase.corps.ligne === undefined, 'sans base configurée : aucun chemin gardé');
	var baseFausse = un(B + 'ai-engine-elevatio/a.js', 9, W, { url: '/r', plugins: ['ai-engine-elevatio'], base: '/wp-content/plugins/(.*)' });
	verifie(baseFausse.corps.source === 'autre', 'base hors alphabet : ignorée');
	var alternance = un('https://site.exemple/ai-engine-elevatio/' + JETON + '/a.js', 9, W, { url: '/r', plugins: ['ai-engine-elevatio'], base: '/x|' });
	verifie(alternance.corps.source === 'autre' && alternance.brut.indexOf(JETON) < 0, 'base avec alternance regex : ignorée, identifiant compté 0 fois');
	var point = un('https://site.exemple/xzy/plugins/ai-engine-elevatio/a.js', 9, W, { url: '/r', plugins: ['ai-engine-elevatio'], base: '/x.y/plugins' });
	verifie(point.corps.source === 'autre', 'le point de la base est littéral');
	var long121 = un(B + 'ai-engine-elevatio/' + 'a'.repeat(121 - (P + 'ai-engine-elevatio/').length - 3) + '.js', 9);
	verifie(long121.corps.source === 'autre' && (P + 'ai-engine-elevatio/' + 'a'.repeat(121 - (P + 'ai-engine-elevatio/').length - 3) + '.js').length === 121, 'chemin de 121 caractères → autre');
	var long120 = un(B + 'ai-engine-elevatio/' + 'a'.repeat(120 - (P + 'ai-engine-elevatio/').length - 3) + '.js', 9);
	verifie(long120.corps.source.length === 120, 'chemin de 120 caractères gardé');
	var sousDossier = un('https://site.exemple/blog' + P + 'ai-engine-elevatio/a.js', 9, W, { url: '/r', plugins: ['ai-engine-elevatio'], base: '/blog/wp-content/plugins' });
	verifie(sousDossier.corps.source === '/blog' + P + 'ai-engine-elevatio/a.js', 'site en sous-dossier');
	var sansLoc = un(B + 'ai-engine-elevatio/a.js', 9, { nom: 'sans location' });
	verifie(sansLoc.corps.source === 'autre', 'fenêtre sans location : autre, sans lever');
	var bx = banc();
	var rx = new TypeError('x');
	rx.stack = 'TypeError: x\n    at f (chrome-extension://' + JETON + '/c.js:3:4)';
	bx.filet.surRejet({ reason: rx });
	verifie(bx.envois[0] && bx.envois[0].corps.source === 'extension' && bx.envois[0].opts.body.indexOf(JETON) < 0, 'rejet venu d\'une extension (par la pile) → extension');

	// 11. Mode « commune » (L6c, route commune de la flotte, aristote#10038).
	var WP = { nom: 'publique', location: { href: 'https://site.exemple/formation/' + JETON + '/?q=courriel@x.fr#f', origin: 'https://site.exemple' } };
	var CC = { mode: 'commune', url: 'https://api.elevatio.fr/v1/erreurs-navigateur', plugins: ['ai-engine-elevatio', 'ai-engine-audits'], base: '/wp-content/plugins' };
	function bancC(cfg) {
		var envois = [];
		var filet = R6.creer(WP, cfg || CC, function (url, texte) { envois.push({ url: url, texte: texte, corps: JSON.parse(texte) }); });
		return { filet: filet, envois: envois };
	}
	var c1 = bancC();
	c1.filet.surErreur({ target: WP, filename: B + 'ai-engine-elevatio/assets/js/chat.js?ver=3', lineno: 41, colno: 7, message: 'courriel@x.fr', error: new TypeError('courriel@x.fr') });
	verifie(c1.envois.length === 1 && c1.envois[0].url === CC.url, 'commune : une erreur de nos plugins → un envoi vers la route commune');
	verifie(c1.envois[0] && c1.envois[0].texte === JSON.stringify({ code: 'client_js_erreur', type_erreur: 'TypeError', ou: P + 'ai-engine-elevatio/assets/js/chat.js:41:7', niveau: 'error' }), 'commune : corps exact {code, type_erreur, ou, niveau}');
	verifie(c1.envois[0] && c1.envois[0].texte.indexOf('courriel') < 0 && c1.envois[0].texte.indexOf(JETON) < 0 && c1.envois[0].texte.indexOf('http') < 0 && c1.envois[0].texte.indexOf('ver=') < 0, 'commune : ni message, ni page, ni URL, ni query');
	verifie(c1.envois[0] && c1.envois[0].texte.length <= 4096, 'commune : corps sous 4 Ko');
	c1.filet.surErreur({ target: WP, filename: B + 'woocommerce/assets/js/cart.js', lineno: 5, colno: 6, error: new Error('x') });
	c1.filet.surErreur({ target: WP, filename: 'https://cdn.tiers.exemple/a.js', lineno: 5, colno: 6, error: new Error('x') });
	c1.filet.surErreur({ target: WP, filename: WP.location.href, lineno: 5, colno: 6, error: new Error('x') });
	c1.filet.surErreur({ target: WP, filename: '', lineno: 0, colno: 0, message: 'Script error.', error: null });
	c1.filet.surRejet({ reason: 'chaîne' });
	verifie(c1.envois.length === 1, 'commune : autre plugin, tiers, page, Script error. et rejet sans pile → rien envoyé');
	for (var k = 0; k < 10; k++) { c1.filet.surErreur({ target: WP, filename: B + 'ai-engine-audits/a.js', lineno: 200 + k, colno: 1, error: new Error('x') }); }
	verifie(c1.envois.length === 5, 'commune : plafond de 5 envois, les erreurs ignorées ne le consomment pas');
	var c2 = bancC();
	var rj = new RangeError('r');
	rj.stack = 'RangeError: r\n    at g (' + B + 'ai-engine-audits/assets/js/x.js?ver=2:8:9)';
	c2.filet.surRejet({ reason: rj });
	verifie(c2.envois[0] && c2.envois[0].texte === JSON.stringify({ code: 'client_js_rejet', type_erreur: 'RangeError', ou: P + 'ai-engine-audits/assets/js/x.js:8:9', niveau: 'error' }), 'commune : rejet situé par la pile → client_js_rejet');
	var c3 = bancC();
	c3.filet.surErreur({ target: WP, filename: B + 'ai-engine-elevatio/a.js', lineno: 3, colno: 4, error: { name: 'Bizarre' } });
	verifie(c3.envois[0] && c3.envois[0].texte === JSON.stringify({ code: 'client_js_erreur', type_erreur: 'autre', ou: P + 'ai-engine-elevatio/a.js:3:4', niveau: 'error' }), 'commune : type hors liste → autre');
	var c4 = bancC();
	c4.filet.surErreur({ target: WP, filename: B + 'ai-engine-elevatio/a.js', error: null });
	verifie(c4.envois[0] && c4.envois[0].corps.ou === P + 'ai-engine-elevatio/a.js' && c4.envois[0].corps.type_erreur === undefined, 'commune : sans position → chemin seul, sans type_erreur');
	var c5 = bancC({ mode: 'commune', url: '', plugins: ['ai-engine-elevatio'], base: '/wp-content/plugins' });
	c5.filet.surErreur({ target: WP, filename: B + 'ai-engine-elevatio/a.js', lineno: 1, colno: 1, error: new Error('x') });
	verifie(c5.envois.length === 0, 'commune : sans url, rien');
	var c6 = R6.creer(WP, CC, function () { throw new Error('boum'); });
	var leve = false;
	try { c6.surErreur({ target: WP, filename: B + 'ai-engine-elevatio/a.js', lineno: 1, colno: 1, error: new Error('x') }); } catch { leve = true; }
	verifie(!leve, 'commune : un transport qui lève ne fait pas lever le filet');

	// 12. Transport de la route commune : fetch seul, sans cookie ni Referer, jamais sendBeacon.
	var T = R6.transporterCommune;
	var optsF = null, urlF = null, beacon = 0;
	var wF = { navigator: { sendBeacon: function () { beacon++; return true; } }, Blob: function () {}, fetch: function (u, o) { urlF = u; optsF = o; return Promise.reject(new Error('réseau')); } };
	verifie(T(wF, CC.url, '{"a":1}') === 'fetch' && urlF === CC.url && optsF.body === '{"a":1}', 'transport : fetch vers la route commune');
	verifie(beacon === 0, 'transport : jamais sendBeacon (cookies du domaine, Referer)');
	verifie(optsF.method === 'POST' && optsF.mode === 'no-cors' && optsF.credentials === 'omit' && optsF.referrerPolicy === 'no-referrer' && optsF.keepalive === true, 'transport : POST no-cors, sans cookie, sans Referer, keepalive');
	verifie(Object.keys(optsF.headers).join() === 'Content-Type' && optsF.headers['Content-Type'] === 'text/plain', 'transport : seul en-tête text/plain (requête simple, ni nonce ni préflight)');
	verifie(T({}, CC.url, '{}') === '' && T(null, CC.url, '{}') === '', 'transport : sans fetch → rien, sans lever');
	verifie(T({ fetch: function () { throw new Error('x'); } }, CC.url, '{}') === '', 'transport : fetch qui lève → rien, sans lever');
	verifie(T({ fetch: function () { return undefined; } }, CC.url, '{}') === 'fetch', 'transport : fetch sans promesse → sans lever');
	var c7 = bancC();
	var rm = new Error('m');
	rm.stack = 'Error: m\n    at h (' + B + 'ai-engine-elevatio/assets/js/mod.mjs:5:6)';
	c7.filet.surRejet({ reason: rm });
	verifie(c7.envois[0] && c7.envois[0].corps.ou === P + 'ai-engine-elevatio/assets/js/mod.mjs:5:6', 'commune : rejet venu d\'un .mjs situé');
	var c8 = bancC();
	c8.filet.surErreur({ target: WP, filename: B + 'ai-engine-elevatio/a.js', lineno: 7, error: new Error('x') });
	verifie(c8.envois[0] && c8.envois[0].corps.ou === P + 'ai-engine-elevatio/a.js:7', 'commune : ligne sans colonne → chemin:ligne');
	var bL = banc();
	bL.filet.surErreur(erreurEv(B + 'ai-engine-audits/a.js', 3, 4, new Error('x')));
	verifie(bL.envois.length === 1 && bL.envois[0].corps.type === 'erreur' && bL.envois[0].opts.headers['X-WP-Nonce'] === 'n1', 'mode absent → comportement L6a inchangé');
	var bI = R6.creer(W, Object.assign({}, CFG, { mode: 'inconnu' }), function (u, o) { bI.v = o; return Promise.resolve({ status: 204 }); });
	bI.surErreur(erreurEv(B + 'ai-engine-audits/a.js', 3, 4, new Error('x')));
	verifie(bI.v && bI.v.headers['X-WP-Nonce'] === 'n1', 'mode inconnu → comportement L6a');
	await new Promise(function (r) { setImmediate(r); });

	// 13. Relecture L6c : cadre de pile, position du même fichier, filet qui ne lève jamais, dédoublonnage commune.
	var NOTRE = B + 'ai-engine-elevatio/assets/js/chat.js';
	function rejetC(pile, err) {
		var bc = bancC();
		var r = err || new TypeError('x');
		r.stack = pile;
		bc.filet.surRejet({ reason: r });
		return bc.envois;
	}
	verifie(rejetC('TypeError: x\n    at <anonymous>:1:5\n    at f (' + NOTRE + ':3:4)').length === 0, 'pile : premier cadre positionné <anonymous> → pas à nous, rien ne part');
	verifie(rejetC('TypeError: x\n    at g (https://www.googletagmanager.com/gtag/js?id=G-1:10:20)\n    at f (' + NOTRE + ':3:4)').length === 0, 'pile : premier cadre gtag/js?… (sans .js) → tiers, rien ne part');
	verifie(rejetC('g@' + WP.location.href + ':12:3\nf@' + NOTRE + ':3:4').length === 0, 'pile Firefox : premier cadre inline de la page → rien ne part');
	verifie(rejetC('TypeError: x\n    at eval (eval at f (' + NOTRE + ':3:4), <anonymous>:2:2)').length === 0, 'pile : cadre eval situé par sa dernière position (<anonymous>) → rien');
	var nat = rejetC('TypeError: x\n    at new Promise (<anonymous>)\n    at Array.map (native)\n    at f (' + NOTRE + '?ver=2:3:4)');
	verifie(nat.length === 1 && nat[0].corps.ou === P + 'ai-engine-elevatio/assets/js/chat.js:3:4', 'pile : cadres natifs sans position sautés, le nôtre situé');
	var ff = rejetC('f@' + NOTRE + '?ver=2:8:9\n@' + B + 'autre/z.js:1:1\n');
	verifie(ff.length === 1 && ff[0].corps.ou === P + 'ai-engine-elevatio/assets/js/chat.js:8:9', 'pile Firefox : premier cadre à nous → situé');
	var forge = new Error('at f (' + NOTRE + ':1:1)\n    at f (' + NOTRE + ':1:1)');
	verifie(rejetC('Error: ' + forge.message + '\n    at <anonymous>:2:2', forge).length === 0, 'pile : un message qui imite un cadre à nous ne situe rien');
	var bm = banc();
	var em = new Error('x');
	em.stack = 'Error: x\n    at f (' + B + 'ai-engine-elevatio/b.js:3:4)';
	bm.filet.surErreur(erreurEv(B + 'ai-engine-elevatio/a.js', 0, 0, em));
	verifie(bm.envois[0] && bm.envois[0].corps.source === P + 'ai-engine-elevatio/a.js' && bm.envois[0].corps.ligne === undefined && bm.envois[0].corps.colonne === undefined, 'erreur sans position : la pile d\'un AUTRE fichier ne la complète pas');
	var bs = banc();
	var es = new Error('x');
	es.stack = 'Error: x\n    at f (' + B + 'ai-engine-elevatio/a.js?ver=1:3:4)';
	bs.filet.surErreur(erreurEv(B + 'ai-engine-elevatio/a.js?ver=1', 0, 0, es));
	verifie(bs.envois[0] && bs.envois[0].corps.ligne === 3 && bs.envois[0].corps.colonne === 4, 'erreur sans position : la pile du même fichier la complète');
	var piege = { get stack() { throw new Error('getter'); }, get name() { throw new Error('getter'); } };
	var rev = Proxy.revocable({}, {});
	rev.revoke();
	var evRev = Proxy.revocable({}, {});
	evRev.revoke();
	var bt = banc(), leveT = false;
	try {
		bt.filet.surErreur(erreurEv(B + 'ai-engine-elevatio/a.js', 1, 1, piege));
		bt.filet.surErreur(erreurEv(B + 'ai-engine-elevatio/a.js', 2, 1, rev.proxy));
		bt.filet.surRejet({ reason: piege });
		bt.filet.surRejet({ reason: rev.proxy });
		bt.filet.surErreur(evRev.proxy);
		bt.filet.surRejet(evRev.proxy);
	} catch { leveT = true; }
	verifie(!leveT, 'getter qui lève, Proxy révoqué (erreur ou événement) : l\'écouteur ne lève jamais');
	var cd = bancC();
	for (var d = 0; d < 3; d++) { cd.filet.surErreur({ target: WP, filename: NOTRE, lineno: 5, colno: 6, error: new TypeError('message ' + d) }); }
	cd.filet.surErreur({ target: WP, filename: NOTRE, lineno: 5, colno: 7, error: new TypeError('y') });
	verifie(cd.envois.length === 2, 'commune : une seule fois par signature, quel que soit le message');

	// 14. Mise en route dans une page (vm) : écouteurs, mode, garde de double chargement.
	var vm = require('vm');
	var SRC = require('fs').readFileSync(chemin, 'utf8');
	function page(cfg, avecFetch, deja) {
		var ecoute = {}, appels = [];
		var win = { location: { href: 'https://site.exemple/p/', origin: 'https://site.exemple' }, ElevatioR6Config: cfg,
			addEventListener: function (t, f) { ecoute[t] = (ecoute[t] || 0) + 1; win['sur_' + t] = f; },
			navigator: { sendBeacon: function () { appels.push('beacon'); return true; } } };
		if (avecFetch) { win.fetch = function (u, o) { appels.push({ url: u, opts: o }); return Promise.resolve({ status: 204, headers: { get: function () { return null; } } }); }; }
		if (deja) { win.ElevatioR6 = { version: 1 }; }
		vm.runInNewContext(SRC, { window: win, URL: URL });
		if (win.sur_error) { win.sur_error({ target: win, filename: 'https://site.exemple/wp-content/plugins/ai-engine-elevatio/a.js', lineno: 1, colno: 2, error: new Error('x') }); }
		return { win: win, ecoute: ecoute, appels: appels };
	}
	var CCv = { mode: 'commune', url: CC.url, plugins: ['ai-engine-elevatio'], base: '/wp-content/plugins' };
	var p1 = page(CCv, true);
	verifie(p1.ecoute.error === 1 && p1.ecoute.unhandledrejection === 1 && p1.win.ElevatioR6.version === 2 && typeof p1.win.ElevatioR6.messageAjax === 'function' && typeof p1.win.ElevatioR6.signaler === 'function' && typeof p1.win.ElevatioR6.echecAjax === 'function' && p1.ecoute.pagehide === 1, 'mise en route commune : 2 écouteurs, ElevatioR6 exposé');
	verifie(p1.appels.length === 1 && p1.appels[0].url === CC.url && p1.appels[0].opts.mode === 'no-cors' && p1.appels[0].opts.credentials === 'omit', 'mise en route commune : erreur → fetch no-cors sans cookie');
	var p2 = page(CCv, false);
	verifie(p2.appels.length === 0, 'mise en route commune sans fetch : rien ne part (jamais sendBeacon), sans lever');
	var p3 = page({ url: '/wp-json/x', nonce: 'n', plugins: ['ai-engine-elevatio'], base: '/wp-content/plugins', page: 'public' }, true);
	verifie(p3.appels.length === 1 && p3.appels[0].url === '/wp-json/x' && p3.appels[0].opts.headers['X-WP-Nonce'] === 'n', 'mise en route L6a : route du site avec nonce');
	var p4 = page({ url: '/wp-json/x', plugins: [] }, false);
	verifie(!p4.ecoute.error && p4.win.ElevatioR6.version === 2, 'mise en route L6a sans fetch : aucun écouteur, API v2 exposée');
	var leveP = false;
	try { p4.win.ElevatioR6.signaler(new Error('x'), 'c'); p5ApiTest(p4.win); } catch { leveP = true; }
	verifie(!leveP && p4.appels.length === 0, 'sans filet : signaler et echecAjax ne lèvent pas et n\'envoient rien');
	function p5ApiTest(win) { win.ElevatioR6.echecAjax({ status: 0 }, 'D'); }
	var p5 = page(undefined, true);
	var p6 = page({ mode: 'commune', plugins: [] }, true);
	verifie(!p5.ecoute.error && !p6.ecoute.error, 'mise en route sans config ou sans url : aucun écouteur');
	var p7 = page(CCv, true, true);
	verifie(!p7.ecoute.error && p7.appels.length === 0, 'mise en route : un filet déjà chargé (autre copie) → aucun second écouteur');
	await new Promise(function (r) { setImmediate(r); });

	// 15. signaler et echecAjax (L10) : situés au site d'appel, bornés à 4, jamais de levée.
	// Appelant simulé : un script de notre plugin, exécuté sous son URL (la pile porte ce fichier).
	function appelant(fichier, corps) {
		return vm.runInNewContext('(function (R6) {\n' + corps + '\n})', {}, { filename: fichier });
	}
	var A = B + 'ai-engine-elevatio/assets/js/discussions-manager.js';
	var b15 = banc();
	var deuxSites = appelant(A, 'R6.signaler(new TypeError("valeur du client"), "c1");\nR6.signaler("chaîne libre", "c2");');
	deuxSites(b15.filet);
	verifie(b15.envois.length === 2, 'signaler : 2 sites d\'un même fichier → 2 signatures');
	var s1 = b15.envois[0] ? b15.envois[0].corps : {};
	var s2 = b15.envois[1] ? b15.envois[1].corps : {};
	verifie(s1.source === P + 'ai-engine-elevatio/assets/js/discussions-manager.js' && s1.ligne === 2 && s1.type === 'erreur' && s1.type_erreur === 'TypeError', 'signaler : position = site d\'appel (ligne 2), type_erreur gardé');
	verifie(s2.ligne === 3 && s2.type_erreur === undefined, 'signaler d\'une chaîne : site d\'appel, sans type_erreur');
	verifie(b15.envois.every(function (e) { return e.opts.body.indexOf('valeur du client') < 0 && e.opts.body.indexOf('chaîne libre') < 0 && e.opts.body.indexOf('c1') < 0 && e.opts.body.indexOf(' at ') < 0; }), 'signaler : ni message, ni code, ni pile dans le corps');
	// Erreur née dans jQuery (tiers) : la position reste celle de l'appel.
	var b15b = banc();
	var tiers = new Error('x');
	tiers.stack = 'Error: x\n    at k (https://site.exemple/wp-includes/js/jquery/jquery.min.js:2:100)';
	appelant(A, 'R6.signaler(arguments[1]);')(b15b.filet, tiers);
	verifie(b15b.envois.length === 1 && b15b.envois[0].corps.source === P + 'ai-engine-elevatio/assets/js/discussions-manager.js', 'signaler : erreur levée dans jQuery → située à l\'appel, pas dans jQuery');
	// Borne : 4 signalements au plus, le 5e envoi reste au filet.
	var b15c = banc();
	var rafale = appelant(A, 'R6.signaler(new Error("a"));\nR6.signaler(new Error("b"));\nR6.signaler(new Error("c"));\nR6.signaler(new Error("d"));\nR6.signaler(new Error("e"));\nR6.signaler(new Error("f"));');
	rafale(b15c.filet);
	verifie(b15c.envois.length === 4, 'signaler : au plus 4 envois');
	b15c.filet.surErreur(erreurEv(B + 'ai-engine-elevatio/a.js', 9, 9, new Error('z')));
	verifie(b15c.envois.length === 5, 'le 5e envoi reste à une erreur non attrapée');
	// echecAjax.
	var b15d = banc();
	var aj = appelant(A, 'return [\nR6.echecAjax({ status: 500, responseJSON: { success: false, data: { erreur: "erreur_interne", correlation: "k1", message: "Erreur interne (réf. k1)." } } }, "D"),\nR6.echecAjax({ status: 403, responseJSON: -1, responseText: "-1" }, "D"),\nR6.echecAjax({ status: 0 }, "Réseau"),\nR6.echecAjax({ status: 400, responseJSON: { code: "rest_cookie_invalid_nonce", message: "M", data: { status: 403 } } }, "D")\n];');
	var rendus = aj(b15d.filet);
	verifie(rendus[0] === 'Erreur interne (réf. k1).' && rendus[1] === 'D' && rendus[2] === 'Réseau' && rendus[3] === 'M', 'echecAjax : rend le message du serveur, sinon le défaut');
	verifie(b15d.envois.length === 3, 'echecAjax : rien si data.correlation (déjà au journal), signal pour -1, statut 0 et erreur REST du cœur');
	verifie(b15d.envois.map(function (e) { return e.corps.ligne; }).join(',') === '4,5,6', 'echecAjax : chaque appel situé à sa ligne');
	verifie(b15d.envois.every(function (e) { return e.opts.body.indexOf('ajax_') < 0 && e.opts.body.indexOf('k1') < 0; }), 'echecAjax : ni statut ni corrélation dans le corps');
	var b15e = banc();
	b15e.filet.sortir();
	appelant(A, 'R6.echecAjax({ status: 0 }, "D");\nR6.echecAjax({ status: 502 }, "D");')(b15e.filet);
	verifie(b15e.envois.length === 1 && b15e.envois[0].corps.ligne === 3, 'echecAjax : statut 0 après pagehide ignoré, 502 signalé');
	// Jamais de levée, même sur des entrées piégées.
	var leve15 = false;
	try {
		b15.filet.signaler(piege); b15.filet.signaler(rev.proxy); b15.filet.signaler(null); b15.filet.signaler(undefined, {});
		b15.filet.echecAjax(piege, 'D'); b15.filet.echecAjax(rev.proxy, 'D'); b15.filet.echecAjax(null, 'D');
	} catch { leve15 = true; }
	verifie(!leve15, 'signaler et echecAjax : getter qui lève, Proxy révoqué, null → jamais de levée');
	verifie(b15.filet.echecAjax(rev.proxy, 'D') === 'D', 'echecAjax : entrée piégée → texte par défaut');
	// Copie minifiée du module sautée aussi.
	var pc = R6.premierCadre('Error\n    at s (' + B + 'ai-engine-audits/assets/js/erreurs-r6.min.js?ver=3:1:50)\n    at f (' + A + ':10:2)', /\/erreurs-r6(?:\.min)?\.js(?:[?#].*)?$/);
	verifie(pc.ligne === '10', 'cadre du module (copie minifiée, autre plugin) sauté');

	// 10. messageAjax.
	var M = R6.messageAjax;
	verifie(M({ responseJSON: { data: { message: 'Erreur interne (réf. a1).' } } }, 'D') === 'Erreur interne (réf. a1).', 'messageAjax admin-ajax');
	verifie(M({ responseJSON: { code: 'x', message: 'Erreur interne (réf. b2).' } }, 'D') === 'Erreur interne (réf. b2).', 'messageAjax REST');
	verifie(M({ responseText: '<b>fatal</b>' }, 'D') === 'D' && M(null, 'D') === 'D', 'messageAjax : défaut sans JSON');

	if (echecs > 0) { console.log('[KO] filet R6 : ' + echecs + '/' + n + ' en échec'); process.exit(1); }
	console.log('[OK] filet R6 : ' + n + ' vérifications');
}()).catch(function (e) { console.log('[KO] exception : ' + e.message); process.exit(1); });
