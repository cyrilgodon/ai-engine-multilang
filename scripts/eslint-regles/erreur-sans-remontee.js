/**
 * R7 (ai-engine-tools#17, L10, resserrée par L13) : un catch ou un callback d'erreur doit faire remonter l'erreur.
 * Remonte : throw, ou appel direct à signaler / echecAjax / reject (Promise.reject compris). Un appel qui
 * reçoit l'erreur sans être l'un d'eux (log(e), rappel(e), x.error(e)) ne remonte pas (doctrine erreurs-r6.js).
 * Contrôlés : catch, .catch / .fail, 2e argument de .then, propriété error: d'un objet passé à un appel,
 * écouteur addEventListener('error', <fonction écrite sur place>).
 * Exemption : « ignore-erreur: <motif> » sur la ligne du catch (ou du callback) ou sur la 1re ligne du corps. Motif non vide obligatoire.
 * Copie identique dans les 5 dépôts (scripts/eslint-regles/).
 */
'use strict';

const REMONTEES = new Set(['signaler', 'echecAjax', 'reject']);

function nomAppele(callee) {
	if (!callee) return '';
	if (callee.type === 'Identifier') return callee.name;
	if (callee.type === 'MemberExpression' && !callee.computed && callee.property.type === 'Identifier') {
		return callee.property.name;
	}
	return '';
}

/** Cherche une remontée dans tout le sous-arbre, fonctions imbriquées comprises (remise différée). */
function remonte(corps) {
	let trouve = false;
	const visiter = (n) => {
		if (trouve || !n || typeof n.type !== 'string') return;
		if (n.type === 'ThrowStatement') { trouve = true; return; }
		if ((n.type === 'CallExpression' || n.type === 'NewExpression') && REMONTEES.has(nomAppele(n.callee))) {
			trouve = true;
			return;
		}
		for (const cle of Object.keys(n)) {
			if (cle === 'parent') continue;
			const v = n[cle];
			if (Array.isArray(v)) v.forEach(visiter);
			else if (v && typeof v.type === 'string') visiter(v);
		}
	};
	visiter(corps);
	return trouve;
}

function estFonction(n) {
	return n && (n.type === 'FunctionExpression' || n.type === 'ArrowFunctionExpression');
}

function estLitteral(n, valeur) {
	return !!n && n.type === 'Literal' && n.value === valeur;
}

module.exports = {
	meta: {
		type: 'problem',
		docs: { description: 'catch ou callback d\'erreur sans remontée (R6/R7, ai-engine-tools#17)' },
		schema: [],
		messages: {
			catch: 'catch sans remontée : signaler(e, code), throw, ou « ignore-erreur: <motif> » (R7 #17)',
			callback: 'callback d\'erreur sans remontée : echecAjax/signaler, ou « ignore-erreur: <motif> » (R7 #17)',
		},
	},
	create(context) {
		const source = context.sourceCode || context.getSourceCode();

		/** Marqueur sur la ligne du nœud, sur celle de l'accolade ouvrante, ou sur la ligne qui la suit. */
		function exempte(noeud, corps) {
			const debut = corps.loc.start.line;
			const lignes = new Set([noeud.loc.start.line, debut, debut + 1]);
			return source.getAllComments().some((c) => /ignore-erreur:\s*[^\s*]/.test(c.value) && lignes.has(c.loc.start.line));
		}

		function verifierCallback(fn) {
			if (!estFonction(fn)) return;
			if (remonte(fn.body) || exempte(fn, fn.body)) return;
			context.report({ node: fn, messageId: 'callback' });
		}

		return {
			CatchClause(n) {
				if (remonte(n.body) || exempte(n, n.body)) return;
				context.report({ node: n, messageId: 'catch' });
			},
			CallExpression(n) {
				const nom = nomAppele(n.callee);
				if (n.callee.type !== 'MemberExpression') return;
				if (nom === 'catch' || nom === 'fail') verifierCallback(n.arguments[0]);
				else if (nom === 'then' && n.arguments.length >= 2) verifierCallback(n.arguments[1]);
				else if (nom === 'addEventListener' && estLitteral(n.arguments[0], 'error')) verifierCallback(n.arguments[1]);
			},
			Property(n) {
				if (n.key && ((n.key.type === 'Identifier' && n.key.name === 'error') || estLitteral(n.key, 'error'))
					&& n.parent && n.parent.type === 'ObjectExpression' && n.parent.parent && n.parent.parent.type === 'CallExpression') {
					verifierCallback(n.value);
				}
			},
		};
	},
};
