/**
 * R7 (ai-engine-tools#17, L10) : une promesse n'est pas laissée sans lecteur.
 * Visé, en instruction nue : une chaîne fetch(…) ou ….then(…) dont aucun maillon n'est .catch ou .then(a, b),
 * et l'appel d'une fonction async déclarée dans le même fichier. « void » devant = décision explicite.
 * Hors de portée (sans types) : une promesse rendue par une fonction d'un autre fichier ; le filet
 * unhandledrejection du module R6 la remonte à l'exécution (limite écrite dans la spec L10).
 * Exemption : « ignore-erreur: <motif> » sur la ligne de l'instruction. Motif obligatoire (L13).
 * Copie identique dans les 5 dépôts (scripts/eslint-regles/).
 */
'use strict';

function nomAppele(callee) {
	if (callee.type === 'Identifier') return callee.name;
	if (callee.type === 'MemberExpression' && !callee.computed && callee.property.type === 'Identifier') return callee.property.name;
	return '';
}

/** Descend la chaîne a().b().c() jusqu'à l'appel racine. */
function racine(appel) {
	let c = appel;
	while (c.type === 'CallExpression' && c.callee.type === 'MemberExpression' && c.callee.object.type === 'CallExpression') {
		c = c.callee.object;
	}
	return c;
}

/** Parcourt les maillons de la chaîne : y a-t-il un then, et un maillon qui gère le rejet ? */
function maillons(appel) {
	let c = appel;
	let then = false;
	let gere = false;
	while (c && c.type === 'CallExpression') {
		const nom = nomAppele(c.callee);
		if (nom === 'then') then = true;
		if (nom === 'catch' || (nom === 'then' && c.arguments.length >= 2)) gere = true;
		c = c.callee.type === 'MemberExpression' ? c.callee.object : null;
	}
	return { then, gere };
}

module.exports = {
	meta: {
		type: 'problem',
		docs: { description: 'promesse flottante (R7, ai-engine-tools#17)' },
		schema: [],
		messages: { flottante: 'promesse sans lecteur : finir par .catch(e => R6().signaler(e, code)), await, ou void (R7 #17)' },
	},
	create(context) {
		const source = context.sourceCode || context.getSourceCode();
		const asynchrones = new Set();
		const instructions = [];

		function marquer(nom, fn) {
			if (nom && fn && fn.async) asynchrones.add(nom);
		}

		return {
			FunctionDeclaration(n) { marquer(n.id && n.id.name, n); },
			VariableDeclarator(n) { marquer(n.id.type === 'Identifier' ? n.id.name : '', n.init); },
			ExpressionStatement(n) {
				if (n.expression.type === 'CallExpression') instructions.push(n);
			},
			'Program:exit'() {
				const commentaires = source.getAllComments().filter((c) => /ignore-erreur:\s*[^\s*]/.test(c.value));
				for (const n of instructions) {
					const appel = n.expression;
					const { then, gere } = maillons(appel);
					if (gere) continue;
					const r = racine(appel);
					const nomRacine = r.callee.type === 'Identifier' ? r.callee.name : '';
					const vise = nomRacine === 'fetch' || then
						|| (r === appel && asynchrones.has(nomRacine));
					if (!vise) continue;
					if (commentaires.some((c) => c.loc.start.line === n.loc.start.line)) continue;
					context.report({ node: n, messageId: 'flottante' });
				}
			},
		};
	},
};
