/**
 * Cliquet ESLint R7 (ai-engine-tools#17, L10). Lit la sortie « eslint -f json » sur stdin et la compare
 * à scripts/eslint-erreurs-baseline.json : { "<fichier relatif>": { "<règle>": <compte> } }.
 * Un compte au-dessus de la baseline échoue (rc 1) ; ce qui n'est pas dans la baseline vaut 0.
 * Une erreur fatale (analyse impossible) échoue toujours. Un compte sous la baseline est signalé
 * (à resserrer), sans échec.
 * Usage : eslint -f json … | node scripts/eslint-cliquet.js [--baseline <fichier>] [--generer]
 *   --generer : écrit la baseline des comptes actuels sur stdout (relecture humaine avant commit).
 */
'use strict';

const fs = require('fs');
const path = require('path');

const args = process.argv.slice(2);
const iBase = args.indexOf('--baseline');
const fichierBase = iBase >= 0 ? args[iBase + 1] : path.join(__dirname, 'eslint-erreurs-baseline.json');
const generer = args.includes('--generer');
const racine = process.cwd();

let entree = '';
process.stdin.setEncoding('utf8');
process.stdin.on('data', (morceau) => { entree += morceau; });
process.stdin.on('end', () => {
	let resultats;
	try {
		resultats = JSON.parse(entree);
	} catch (e) {
		console.error('[KO] cliquet eslint : sortie eslint illisible (' + e.name + ')');
		process.exit(1);
	}
	let baseline = {};
	if (!generer && fs.existsSync(fichierBase)) {
		try {
			baseline = JSON.parse(fs.readFileSync(fichierBase, 'utf8'));
		} catch (e) {
			console.error('[KO] cliquet eslint : baseline illisible ' + fichierBase + ' (' + e.name + ')');
			process.exit(1);
		}
	}

	const comptes = {};
	const lignes = {};
	let fatales = 0;
	for (const r of resultats) {
		const rel = path.relative(racine, r.filePath).split(path.sep).join('/');
		for (const m of r.messages) {
			if (m.fatal || !m.ruleId) {
				fatales++;
				console.error('[KO] ' + rel + ':' + (m.line || 0) + ' analyse impossible : ' + m.message);
				continue;
			}
			if (m.severity < 2) continue;
			comptes[rel] = comptes[rel] || {};
			comptes[rel][m.ruleId] = (comptes[rel][m.ruleId] || 0) + 1;
			lignes[rel + '|' + m.ruleId] = (lignes[rel + '|' + m.ruleId] || []).concat(rel + ':' + m.line + ':' + m.column + ' ' + m.ruleId + ' — ' + m.message);
		}
	}

	if (generer) {
		const trie = {};
		for (const f of Object.keys(comptes).sort()) {
			trie[f] = {};
			for (const regle of Object.keys(comptes[f]).sort()) trie[f][regle] = comptes[f][regle];
		}
		process.stdout.write(JSON.stringify(trie, null, 2) + '\n');
		process.exit(fatales ? 1 : 0);
	}

	let depasse = 0;
	let tolere = 0;
	for (const f of Object.keys(comptes)) {
		for (const regle of Object.keys(comptes[f])) {
			const n = comptes[f][regle];
			const max = (baseline[f] && baseline[f][regle]) || 0;
			if (n > max) {
				depasse++;
				console.error('[KO] ' + f + ' ' + regle + ' : ' + n + ' (baseline ' + max + ')');
				for (const l of lignes[f + '|' + regle]) console.error('     ' + l);
			} else {
				tolere += n;
			}
		}
	}
	const analyses = new Set(resultats.map((r) => path.relative(racine, r.filePath).split(path.sep).join('/')));
	for (const f of Object.keys(baseline)) {
		if (!analyses.has(f)) continue;
		for (const regle of Object.keys(baseline[f])) {
			const n = (comptes[f] && comptes[f][regle]) || 0;
			if (n < baseline[f][regle]) console.log('[INFO] ' + f + ' ' + regle + ' : ' + n + ' < baseline ' + baseline[f][regle] + ' (resserrer la baseline)');
		}
	}
	if (depasse || fatales) process.exit(1);
	console.log('[OK] eslint R7 : aucune erreur au-dessus de la baseline' + (tolere ? ' (' + tolere + ' en baseline)' : ''));
});
