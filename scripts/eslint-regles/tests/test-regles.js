/**
 * Tests des règles R7 locales (ai-engine-tools#17, L10) : node scripts/eslint-regles/tests/test-regles.js
 * Requiert ESLint 8 (npm ci --prefix tools/eslint). rc 0 si tout passe.
 */
'use strict';

const path = require('path');
const racine = path.resolve(__dirname, '..', '..', '..');
let eslint;
try {
	eslint = require(path.join(racine, 'tools', 'eslint', 'node_modules', 'eslint'));
} catch {
	eslint = require('eslint'); // ignore-erreur: repli sur l'eslint du PATH node
}
const { RuleTester } = eslint;

let cas = 0;
RuleTester.describe = (texte, fn) => fn();
RuleTester.it = (texte, fn) => {
	cas++;
	try {
		fn();
	} catch (e) {
		console.error('[KO] ' + texte + ' : ' + e.message.split('\n')[0]);
		process.exitCode = 1;
	}
};
RuleTester.itOnly = RuleTester.it;

const testeur = new RuleTester({ parserOptions: { ecmaVersion: 2020, sourceType: 'script' } });
const regle = (nom) => require(path.join(__dirname, '..', nom));

testeur.run('erreur-sans-remontee', regle('erreur-sans-remontee'), {
	valid: [
		'try { f(); } catch (e) { R6().signaler(e, "x"); }',
		'try { f(); } catch (e) { throw e; }',
		'try { f(); } catch (e) { reject(e); }',
		'function s() { try { f(); } catch (e) { // ignore-erreur: sonde JSON\n return null; } }',
		'try { f(); } catch (e) { /* ignore-erreur: optionnel */ }',
		'p.catch(function (e) { R6().signaler(e, "x"); });',
		'p.catch((e) => reject(e));',
		'p.then(ok, function (e) { throw e; });',
		'$.ajax({ url: u, error: function (xhr) { afficher(R6().echecAjax(xhr, "t")); } });',
		'd.fail(function (xhr) { R6().echecAjax(xhr, "t"); });',
		'p.catch(function (e) { // ignore-erreur: NotAllowedError\n });',
		'var o = { error: 1 };',
		'es.addEventListener("error", function () { R6().signaler(new Error("x"), "c"); });',
		'racine.addEventListener("error", filet.surErreur);',
		'el.addEventListener("click", function () {});',
		'es.addEventListener("error", function () { // ignore-erreur: outil de débogage\n console.log(1); });',
		'd.fail(function (xhr) { alert(R6().messageAjax(xhr, "t")); R6().signaler(xhr, "ajax"); });',
	],
	invalid: [
		{ code: 'try { f(); } catch (e) { console.error(e); }', errors: [{ messageId: 'catch' }] },
		{ code: 'try { f(); } catch (e) { window.console.warn(e); }', errors: [{ messageId: 'catch' }] },
		{ code: 'try { f(); } catch (e) { alert("non"); }', errors: [{ messageId: 'catch' }] },
		{ code: 'try { f(); } catch (e) { x = 0; }', errors: [{ messageId: 'catch' }] },
		{ code: 'try { f(); } catch (e) { // muet\n }', errors: [{ messageId: 'catch' }] },
		{ code: 'try { f(); } catch { x = 0; }', errors: [{ messageId: 'catch' }] },
		{ code: 'p.catch(function (e) { console.error(e); });', errors: [{ messageId: 'callback' }] },
		{ code: 'p.catch(() => null);', errors: [{ messageId: 'callback' }] },
		{ code: 'd.fail(function () { alert("erreur"); });', errors: [{ messageId: 'callback' }] },
		{ code: 'p.then(ok, function () {});', errors: [{ messageId: 'callback' }] },
		{ code: '$.ajax({ url: u, error: function (xhr, s, err) { console.log(err); } });', errors: [{ messageId: 'callback' }] },
		{ code: 'try { f(); } catch (e) {\n r = 1;\n s = 2;\n // ignore-erreur: trop loin\n }', errors: [{ messageId: 'catch' }] },
		// L13 : un appel qui reçoit l'erreur sans être signaler/echecAjax/reject ne remonte pas.
		{ code: 'try { f(); } catch (e) { rappel(e); }', errors: [{ messageId: 'catch' }] },
		{ code: 'try { f(); } catch (e) { log("x", e); }', errors: [{ messageId: 'catch' }] },
		{ code: 'try { f(); } catch (e) { controller.error(e); }', errors: [{ messageId: 'catch' }] },
		{ code: '$.ajax({ url: u, error: function (xhr) { alert(message(xhr)); } });', errors: [{ messageId: 'callback' }] },
		{ code: 'es.addEventListener("error", function (ev) { console.log(ev); });', errors: [{ messageId: 'callback' }] },
		{ code: 'es.addEventListener(\'error\', (ev) => { etat = 0; });', errors: [{ messageId: 'callback' }] },
		{ code: 'd.fail(function (xhr) { eaiMessageAjax(xhr); });', errors: [{ messageId: 'callback' }] },
		{ code: 'try { f(); } catch (e) { log(); }', errors: [{ messageId: 'catch' }] },
		// L13 : « ignore-erreur: » sans motif n'exempte pas.
		{ code: 'try { f(); } catch (e) { // ignore-erreur:\n }', errors: [{ messageId: 'catch' }] },
		{ code: 'p.catch(function () { /* ignore-erreur: */ });', errors: [{ messageId: 'callback' }] },
	],
});

testeur.run('ajax-sans-echec', regle('ajax-sans-echec'), {
	valid: [
		'$.ajax({ url: u, error: function (x) { R6().echecAjax(x, "t"); } });',
		'$.post(u, d).done(ok).fail(function (x) { R6().echecAjax(x, "t"); });',
		'jQuery.getJSON(u).then(ok, ko);',
		'$.get(u).catch(ko);',
		'function f() { return $.post(u, d); }',
		'var r = $.ajax({ url: u });',
		'async function f() { await $.post(u, d); }',
		'$.post(u, d, ok); // ignore-erreur: télémétrie au mieux',
		'$(sel).get(0);',
	],
	invalid: [
		{ code: '$.ajax({ url: u, success: ok });', errors: [{ messageId: 'ajax' }] },
		{ code: '$.post(u, d, ok);', errors: [{ messageId: 'ajax' }] },
		{ code: 'jQuery.get(u).done(ok).always(fin);', errors: [{ messageId: 'ajax' }] },
		{ code: '$.getJSON(u, ok);', errors: [{ messageId: 'ajax' }] },
		{ code: '$.post(u, d, ok); // ignore-erreur:', errors: [{ messageId: 'ajax' }] },
	],
});

testeur.run('promesse-flottante', regle('promesse-flottante'), {
	valid: [
		'fetch(u).then(ok).catch(ko);',
		'fetch(u).then(ok, ko);',
		'fetch(u).then(ok).catch(ko).finally(fin);',
		'async function f() { await fetch(u); }',
		'void fetch(u);',
		'var p = fetch(u);',
		'function g() { return fetch(u).then(ok); }',
		'async function charger() {} charger().catch(ko);',
		'function sync() {} sync();',
		'fetch(u).then(ok); // ignore-erreur: balise au mieux',
		'$(sel).on("click", f);',
	],
	invalid: [
		{ code: 'fetch(u);', errors: [{ messageId: 'flottante' }] },
		{ code: 'fetch(u).then(ok);', errors: [{ messageId: 'flottante' }] },
		{ code: 'p.then(ok).finally(fin);', errors: [{ messageId: 'flottante' }] },
		{ code: 'async function charger() {} charger();', errors: [{ messageId: 'flottante' }] },
		{ code: 'const charger = async () => {}; charger();', errors: [{ messageId: 'flottante' }] },
		{ code: 'fetch(u).then(ok); // ignore-erreur:   ', errors: [{ messageId: 'flottante' }] },
	],
});

console.log((process.exitCode ? '[KO]' : '[OK]') + ' règles R7 locales : ' + cas + ' cas');
