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

	// 10. messageAjax.
	var M = R6.messageAjax;
	verifie(M({ responseJSON: { data: { message: 'Erreur interne (réf. a1).' } } }, 'D') === 'Erreur interne (réf. a1).', 'messageAjax admin-ajax');
	verifie(M({ responseJSON: { code: 'x', message: 'Erreur interne (réf. b2).' } }, 'D') === 'Erreur interne (réf. b2).', 'messageAjax REST');
	verifie(M({ responseText: '<b>fatal</b>' }, 'D') === 'D' && M(null, 'D') === 'D', 'messageAjax : défaut sans JSON');

	if (echecs > 0) { console.log('[KO] filet R6 : ' + echecs + '/' + n + ' en échec'); process.exit(1); }
	console.log('[OK] filet R6 : ' + n + ' vérifications');
}()).catch(function (e) { console.log('[KO] exception : ' + e.message); process.exit(1); });
