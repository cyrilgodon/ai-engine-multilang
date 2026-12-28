/**
 * R7 (ai-engine-tools#17, L10) : un catch ou un callback d'erreur doit faire remonter l'erreur.
 * Remonte : throw, appel à signaler / echecAjax / reject / Promise.reject, ou appel (hors console.*)
 * qui reçoit l'erreur en argument. Une console, une alerte ou une valeur par défaut ne remontent pas.
 * Exemption : « ignore-erreur: <motif> » sur la ligne du catch (ou du callback) ou sur la 1re ligne du corps.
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

function estConsole(callee) {
	let o = callee;
	while (o && o.type === 'MemberExpression') o = o.object;
	return !!o && o.type === 'Identifier' && o.name === 'console'
		|| (callee && callee.type === 'MemberExpression' && callee.object.type === 'MemberExpression'
			&& callee.object.property && callee.object.property.name === 'console');
}

/** Cherche une remontée dans tout le sous-arbre, fonctions imbriquées comprises (remise différée). */
function remonte(corps, nomsErreur) {
	let trouve = false;
	const visiter = (n) => {
		if (trouve || !n || typeof n.type !== 'string') return;
		if (n.type === 'ThrowStatement') { trouve = true; return; }
		if (n.type === 'CallExpression' || n.type === 'NewExpression') {
			const nom = nomAppele(n.callee);
			if (REMONTEES.has(nom)) { trouve = true; return; }
			if (!estConsole(n.callee) && n.arguments.some((a) => a.type === 'Identifier' && nomsErreur.has(a.name))) {
				trouve = true;
				return;
			}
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

function nomsParametres(params) {
	const noms = new Set();
	for (const p of params || []) {
		if (p && p.type === 'Identifier') noms.add(p.name);
		if (p && p.type === 'AssignmentPattern' && p.left.type === 'Identifier') noms.add(p.left.name);
	}
	return noms;
}

function estFonction(n) {
	return n && (n.type === 'FunctionExpression' || n.type === 'ArrowFunctionExpression');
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
			return source.getAllComments().some((c) => c.value.includes('ignore-erreur:') && lignes.has(c.loc.start.line));
		}

		function verifierCallback(fn) {
			if (!estFonction(fn)) return;
			if (remonte(fn.body, nomsParametres(fn.params)) || exempte(fn, fn.body)) return;
			context.report({ node: fn, messageId: 'callback' });
		}

		return {
			CatchClause(n) {
				const noms = nomsParametres(n.param ? [n.param] : []);
				if (remonte(n.body, noms) || exempte(n, n.body)) return;
				context.report({ node: n, messageId: 'catch' });
			},
			CallExpression(n) {
				const nom = nomAppele(n.callee);
				if (n.callee.type !== 'MemberExpression') return;
				if (nom === 'catch' || nom === 'fail') verifierCallback(n.arguments[0]);
				else if (nom === 'then' && n.arguments.length >= 2) verifierCallback(n.arguments[1]);
			},
			Property(n) {
				if (n.key && ((n.key.type === 'Identifier' && n.key.name === 'error') || (n.key.type === 'Literal' && n.key.value === 'error'))
					&& n.parent && n.parent.type === 'ObjectExpression' && n.parent.parent && n.parent.parent.type === 'CallExpression') {
					verifierCallback(n.value);
				}
			},
		};
	},
};
