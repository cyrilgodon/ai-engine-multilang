/**
 * R7 (ai-engine-tools#17, L10) : un appel ajax jQuery gère son échec.
 * Visé : $.ajax / $.post / $.get / $.getJSON (ou jQuery.*) sans « error: » dans ses options et sans
 * .fail / .catch / .then(a, b) dans la chaîne. Un appel rendu, attendu ou affecté n'est pas signalé :
 * l'appelant gère (limite écrite dans la spec L10).
 * Exemption : « ignore-erreur: <motif> » sur la ligne de l'appel. Motif obligatoire (L13).
 * Copie identique dans les 5 dépôts (scripts/eslint-regles/).
 */
'use strict';

const OBJETS = new Set(['$', 'jQuery', 'jq']);
const METHODES = new Set(['ajax', 'post', 'get', 'getJSON']);

function estAjax(n) {
	const c = n.callee;
	return c && c.type === 'MemberExpression' && !c.computed
		&& c.object.type === 'Identifier' && OBJETS.has(c.object.name)
		&& c.property.type === 'Identifier' && METHODES.has(c.property.name);
}

function optionsAvecError(n) {
	return n.arguments.some((a) => a.type === 'ObjectExpression' && a.properties.some((p) => p.type === 'Property'
		&& ((p.key.type === 'Identifier' && p.key.name === 'error') || (p.key.type === 'Literal' && p.key.value === 'error'))));
}

/** Remonte la chaîne .done().always()… : vrai si un maillon gère l'échec ; rend aussi le sommet. */
function chaine(n) {
	let courant = n;
	let gere = false;
	while (courant.parent && courant.parent.type === 'MemberExpression' && courant.parent.object === courant
		&& courant.parent.parent && courant.parent.parent.type === 'CallExpression' && courant.parent.parent.callee === courant.parent) {
		const appel = courant.parent.parent;
		const nom = courant.parent.property && courant.parent.property.name;
		if (nom === 'fail' || nom === 'catch' || (nom === 'then' && appel.arguments.length >= 2)) gere = true;
		courant = appel;
	}
	return { gere, sommet: courant };
}

function lu(sommet) {
	const p = sommet.parent;
	if (!p) return false;
	return p.type === 'ReturnStatement' || p.type === 'AwaitExpression' || p.type === 'VariableDeclarator'
		|| p.type === 'AssignmentExpression' || (p.type === 'ArrowFunctionExpression' && p.body === sommet)
		|| p.type === 'ArrayExpression' || (p.type === 'CallExpression' && p.callee !== sommet)
		|| p.type === 'Property' || p.type === 'YieldExpression';
}

module.exports = {
	meta: {
		type: 'problem',
		docs: { description: 'ajax jQuery sans gestion d\'échec (R7, ai-engine-tools#17)' },
		schema: [],
		messages: { ajax: 'ajax sans gestion d\'échec : error: ou .fail avec R6().echecAjax(xhr, texte) (R7 #17)' },
	},
	create(context) {
		const source = context.sourceCode || context.getSourceCode();
		return {
			CallExpression(n) {
				if (!estAjax(n) || optionsAvecError(n)) return;
				const { gere, sommet } = chaine(n);
				if (gere || lu(sommet)) return;
				const ligne = n.loc.start.line;
				if (source.getAllComments().some((c) => /ignore-erreur:\s*[^\s*]/.test(c.value) && c.loc.start.line === ligne)) return;
				context.report({ node: n, messageId: 'ajax' });
			},
		};
	},
};
