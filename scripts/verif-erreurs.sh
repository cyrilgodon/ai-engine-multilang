#!/usr/bin/env bash
# Contrôles statiques R7 du standard gestion des erreurs (ai-engine-tools#17, lots L8 et L10).
#
# Appelé par le hook pre-push versionné (scripts/hooks/pre-push) et, à terme, par la CI.
# Cliquet : par défaut, seuls les fichiers modifiés depuis la base (merge-base avec
# origin/main) sont contrôlés. Un fichier touché doit sortir propre. --tout contrôle
# tout le dépôt (rejeu d'audit, la dette existante y apparaît).
#
# Usage : scripts/verif-erreurs.sh [--tout | <base>]
# Exception sur une ligne : commentaire « ignore-erreur: <motif> » sur la ligne même.
set -Eeuo pipefail
trap 'echo "[ERR] code=verif_echec_interne ligne=${LINENO} commande=${BASH_COMMAND}" >&2' ERR

ROOT="$(git rev-parse --show-toplevel)"
cd "${ROOT}"
EXCLU='(^|/)(node_modules|vendor|dist|archives)/|\.min\.js$|(^|/)Parsedown[^/]*\.php$'

if [ "${1:-}" = "--tout" ]; then
	mapfile -t FICHIERS < <(git ls-files | grep -vE "${EXCLU}" || [ $? -eq 1 ])
else
	BASE="${1:-$(git merge-base HEAD origin/main)}"
	mapfile -t FICHIERS < <(git diff --name-only --diff-filter=ACMR "${BASE}" HEAD | grep -vE "${EXCLU}" || [ $? -eq 1 ])
fi

ECHECS=0
echec() { echo "[KO] $*" >&2; ECHECS=$((ECHECS + 1)); }

PHP=(); JS=(); SH=(); CONF_PHPSTAN=0
for f in "${FICHIERS[@]}"; do
	[ -f "${f}" ] || continue
	case "${f}" in
		phpstan*.neon*|tools/phpstan/composer.*) CONF_PHPSTAN=1 ;;
		*.php) PHP+=("${f}") ;;
		*.js) JS+=("${f}") ;;
		*.sh|*/hooks/*) SH+=("${f}") ;;
	esac
done
# JS construits (ai-engine-tools#56) : dist/ et *.min.js restent hors ESLint (sorties de build),
# mais un fichier suivi et cassé n'était vu par aucun contrôle avant le navigateur : syntaxe seule.
JS_BUILD_MOTIF='(^|/)dist/.*\.js$|\.min\.js$'
JS_BUILD_EXCLU='(^|/)(node_modules|vendor)/'
if [ "${1:-}" = "--tout" ]; then
	mapfile -t JS_BUILD < <(git ls-files | grep -E "${JS_BUILD_MOTIF}" | grep -vE "${JS_BUILD_EXCLU}" || [ $? -eq 1 ])
else
	mapfile -t JS_BUILD < <(git diff --name-only --diff-filter=ACMR "${BASE}" HEAD | grep -E "${JS_BUILD_MOTIF}" | grep -vE "${JS_BUILD_EXCLU}" || [ $? -eq 1 ])
fi
for f in "${JS_BUILD[@]}"; do
	[ -f "${f}" ] || continue
	node --check "${f}" >/dev/null 2>&1 || echec "js_build_syntaxe fichier=${f}"
done
echo "[INFO] fichiers contrôlés : php=${#PHP[@]} js=${#JS[@]} sh=${#SH[@]} js_build=${#JS_BUILD[@]}"

# Encodage : un fichier UTF-16 échappe à grep et aux linters (piège de l'audit #17).
for f in "${PHP[@]}" "${JS[@]}" "${SH[@]}"; do
	if head -c 2 -- "${f}" | od -An -tx1 | grep -qE 'ff fe|fe ff'; then
		echec "encodage=utf16 fichier=${f} (convertir en UTF-8)"
	fi
done

# PHP : syntaxe, puis aucun @ d'étouffement (R1/R7).
for f in "${PHP[@]}"; do
	# pas de « -- » : php lirait alors le script sur stdin et attendrait sans fin
	php -l "./${f}" >/dev/null 2>&1 </dev/null || echec "php_syntaxe fichier=${f}"
	while IFS= read -r l; do
		echec "php_arobase fichier=${f}:${l%%:*}"
	done < <(grep -nE "(^|[^A-Za-z0-9_'\"@.])@[[:space:]]*[\$a-zA-Z_]" -- "${f}" \
		| grep -vE "ignore-erreur:|^[0-9]+:[[:space:]]*(\*|//|#|/\*)|@(param|return|var|since|package|throws|see|link|global|subpackage|author|version|todo|deprecated|type|example|uses|access|internal|method|property|template|phpstan|psalm)\b|[A-Za-z0-9._%+-]@[A-Za-z0-9.-]" || [ $? -eq 1 ])
done

# PHP : aucun error_log() direct (R4/R7). Une trace passe par le journal R4 commun
# (Elevatio_Journal_R4_V1), seul puits autorisé avec les loggers R4 déclarés ci-dessous.
for f in "${PHP[@]}"; do
	case "${f}" in
		*class-journal-r4.php|*/includes/class-logger.php|*/includes/logger.php|tests/*|*/tests/*) continue ;;
	esac
	while IFS= read -r l; do
		echec "php_error_log_direct fichier=${f}:${l%%:*} (passer par Elevatio_Journal_R4_V1)"
	done < <(grep -nE "(^|[^A-Za-z0-9_>:\$'\"])error_log[[:space:]]*\(" -- "${f}" \
		| grep -vE "ignore-erreur:|^[0-9]+:[[:space:]]*(\*|//|#|/\*)" || [ $? -eq 1 ])
done
# PHP : aucune lecture $wpdb dont l'échec serait avalé (R1/R7, lot L5c). Une lecture
# get_results|get_row|get_var|get_col passe par le helper DU plugin du fichier,
# <prefixe>_bdd_lue( $wpdb->get_x( … ) ), qui journalise l'échec en R4. Le préfixe attendu est
# celui du includes/bdd-lue.php le plus proche en remontant : le helper d'un autre plugin
# serait une fonction indéfinie sur un site qui n'a pas cet autre plugin.
prefixe_bdd_lue() {
	local d
	d=$(dirname -- "$1")
	while :; do
		if [ -f "${d}/includes/bdd-lue.php" ]; then
			sed -nE "s/.*function_exists\( '([a-z][a-z0-9]*)_bdd_lue' \).*/\1/p" -- "${d}/includes/bdd-lue.php" | head -n 1
			return 0
		fi
		[ "${d}" = "." ] && return 0
		d=$(dirname -- "${d}")
	done
}
for f in "${PHP[@]}"; do
	case "${f}" in
		tests/*|*/tests/*|archives/*|*/archives/*) continue ;;
	esac
	p=$(prefixe_bdd_lue "${f}")
	while IFS=: read -r l motif; do
		case "${motif}" in
			sans_helper) echec "php_lecture_bdd_non_journalisee fichier=${f}:${l} (aucun includes/bdd-lue.php pour ce plugin)" ;;
			prefixe) echec "php_bdd_lue_autre_plugin fichier=${f}:${l} (attendu ${p:+${p}_bdd_lue}${p:-aucun helper : pas de includes/bdd-lue.php pour ce plugin})" ;;
			*) echec "php_lecture_bdd_non_journalisee fichier=${f}:${l} (envelopper dans ${p:-<prefixe>}_bdd_lue())" ;;
		esac
	done < <(awk -v p="${p}" '
		/ignore-erreur:/ { next }
		/^[[:space:]]*(\*|\/\/|#|\/\*)/ { next }
		{
			s = $0
			if (gsub(/[a-z][a-z0-9_]*_bdd_lue[[:space:]]*\(/, "&", s) > gsub(p "_bdd_lue[[:space:]]*\\(", "&", s) || (p == "" && s ~ /_bdd_lue[[:space:]]*\(/)) { print NR ":prefixe"; next }
			n = gsub(/\$wpdb->get_(results|row|var|col)[[:space:]]*\(/, "&")
			if (n == 0) next
			if (p == "") { print NR ":sans_helper"; next }
			m = gsub(p "_bdd_lue\\([[:space:]]*\\$wpdb->get_", "&")
			if (n > m) print NR ":lecture"
		}' "./${f}")
done
# PHP : API publique du journal V1 figée (R4/R7, lot L5c). Six copies de la classe vivent dans
# cinq plugins et la première chargée gagne (class_exists) : une méthode ajoutée ou changée sur
# place fait tomber en fatale le plugin qui l'appelle si un autre plugin a chargé l'ancienne copie.
# Changer l'API = nouvelle classe Elevatio_Journal_R4_V2, jamais la V1 modifiée sur place.
JOURNAL_V1_API=b5e7d0a90e7f0045e9bcf162d9b9b3f6add90d4ca4f8343941a1b021ba341e28
for f in "${PHP[@]}"; do
	case "${f}" in
		*class-journal-r4.php) ;;
		*) continue ;;
	esac
	grep -q "class Elevatio_Journal_R4_V1\b" -- "${f}" || continue
	api=$(grep -E '^[[:space:]]*public[[:space:]]+(static[[:space:]]+)?function[[:space:]]' -- "${f}" \
		| sed -E 's/[[:space:]]+/ /g; s/^ //; s/ ?\{ ?$//' | LC_ALL=C sort | sha256sum | cut -c1-64)
	[ "${api}" = "${JOURNAL_V1_API}" ] \
		|| echec "php_journal_v1_api_modifiee fichier=${f} (API publique figée : créer Elevatio_Journal_R4_V2)"
done
# Même règle pour le filet des hooks d'un tiers (L10, D3) : copies dans plusieurs plugins, API figée.
FILET_TIERS_V1_EMPREINTE=46326c80cdf3b4f31e1685f53acc28f0f1477f72720f3e863d0fc3716718c9e5
for f in "${PHP[@]}"; do
	case "${f}" in
		*class-filet-tiers.php) ;;
		*) continue ;;
	esac
	grep -q "class Elevatio_Filet_Tiers_V1\b" -- "${f}" || continue
	api=$(grep -E '^[[:space:]]*public[[:space:]]+(static[[:space:]]+)?function[[:space:]]' -- "${f}" \
		| sed -E 's/[[:space:]]+/ /g; s/^ //; s/ ?\{ ?$//' | LC_ALL=C sort | sha256sum | cut -c1-64)
	[ "${api}" = "${FILET_TIERS_V1_EMPREINTE}" ] \
		|| echec "php_filet_tiers_v1_api_modifiee fichier=${f} (API publique figée : créer Elevatio_Filet_Tiers_V2)"
done
# PHP : un hook d'AI Engine (mwai*) passe par un filet (R3/R7, L10 D3). Un filtre lève sans casser
# la chaîne du tiers : add_filter( 'mwai…', Elevatio_Filet_Tiers_V1::filtre( … ) ). Une action :
# add_action( 'mwai…', Elevatio_Filet_R5_V1::observateur( … ) ). L'appel est lu jusqu'à son « ; »,
# même sur plusieurs lignes ; les commentaires et tests/ sont sautés.
for f in "${PHP[@]}"; do
	case "${f}" in
		tests/*|*/tests/*|archives/*|*/archives/*) continue ;;
	esac
	while IFS=: read -r l genre; do
		echec "php_hook_tiers_sans_filet fichier=${f}:${l} (${genre})"
	done < <(awk '
		function evaluer(   b, sorte, attendu) {
			b = buf
			gsub(/[[:space:]]+/, " ", b)
			if (b ~ /ignore-erreur:/) return
			if (b !~ /add_(filter|action) ?\( ?["\047]mwai/) return
			sorte = (b ~ /add_filter ?\(/) ? "filter" : "action"
			sub(/^.*add_(filter|action) ?\( ?["\047][^"\047]*["\047] ?, ?/, "", b)
			attendu = (sorte == "filter") ? "Elevatio_Filet_Tiers_V1::filtre" : "Elevatio_Filet_R5_V1::observateur"
			if (index(b, attendu " (") != 1 && index(b, attendu "(") != 1 && index(b, "\\" attendu "(") != 1) {
				print debut ":" sorte " sans " attendu
			}
		}
		{
			if (buf == "") {
				if ($0 ~ /^[[:space:]]*(\*|\/\/|#|\/\*)/) next
				if ($0 !~ /add_(filter|action)[[:space:]]*\(/) next
				debut = NR
			}
			buf = buf " " $0
			if ($0 ~ /;/) { evaluer(); buf = "" }
		}' "./${f}")
done
# PHPStan niveau 5 + stubs WordPress (outillage isolé dans tools/phpstan/, jamais embarqué).
# Analyse tout le dépôt (une modification peut casser un autre fichier) ; la dette connue
# vit dans phpstan-baseline.neon : toute erreur hors baseline est refusée (cliquet).
PHPSTAN=tools/phpstan/vendor/bin/phpstan
if [ "${#PHP[@]}" -gt 0 ] || [ "${CONF_PHPSTAN}" -eq 1 ]; then
	if [ -x "${PHPSTAN}" ] && [ -f phpstan.neon.dist ]; then
		if php -d memory_limit=1G "${PHPSTAN}" analyse -c phpstan.neon.dist --no-progress --error-format=raw </dev/null; then
			echo "[OK] phpstan niveau 5 : aucune erreur hors baseline"
		else
			echec "phpstan niveau 5 (erreur hors baseline)"
		fi
		if [ "${1:-}" = "--tout" ]; then
			echo "[INFO] dette phpstan en baseline : $(awk '/count:/ {n += $2} END {print n + 0}' phpstan-baseline.neon) erreurs"
		fi
	elif [ "${R7_EXIGE_PHPSTAN:-0}" = "1" ]; then
		echec "phpstan absent alors que R7_EXIGE_PHPSTAN=1 (composer install -d tools/phpstan)"
	else
		echo "[NON COUVERT] PHPStan non installé ici : composer install -d tools/phpstan (bloquant en CI, ai-engine-tools#17)" >&2
	fi
fi

# JS : syntaxe et règles ESLint R7 (JavaScript sans TS).
if [ "${#JS[@]}" -gt 0 ]; then
	for f in "${JS[@]}"; do
		node --check "${f}" >/dev/null 2>&1 || echec "js_syntaxe fichier=${f}"
	done
	# Version exacte verrouillée dans tools/eslint/package-lock.json (npm ci --prefix tools/eslint),
	# la même en local et en CI ; à défaut, l'eslint du PATH.
	ESLINT=tools/eslint/node_modules/.bin/eslint
	[ -x "${ESLINT}" ] || ESLINT=eslint
	if command -v "${ESLINT}" >/dev/null 2>&1; then
		# Règles locales (scripts/eslint-regles/, L10) et cliquet : un compte (fichier, règle) au-dessus de
		# scripts/eslint-erreurs-baseline.json échoue. rc 1 d'ESLint = erreurs trouvées, le cliquet tranche ;
		# rc 2 = ESLint en panne, échec.
		if ! { "${ESLINT}" --no-eslintrc -c scripts/eslint-erreurs.json --rulesdir scripts/eslint-regles -f json -- "${JS[@]}" || [ $? -eq 1 ]; } \
			| node scripts/eslint-cliquet.js; then
			echec "eslint R7 (no-empty, no-unused-vars, prefer-promise-reject-errors, no-console, erreur-sans-remontee, ajax-sans-echec, promesse-flottante) au-dessus de la baseline"
		fi
	else
		echec "eslint absent : npm ci --prefix tools/eslint (contrôle R7 bloquant)"
	fi
fi

# sh : ShellCheck, en-tête strict, trap ERR.
for f in "${SH[@]}"; do
	shellcheck --severity=warning -- "${f}" || echec "shellcheck fichier=${f}"
	grep -qE '^set -E?euo pipefail' -- "${f}" || echec "sh_sans_set_euo_pipefail fichier=${f}"
	grep -qE "^trap .*ERR" -- "${f}" || echec "sh_sans_trap_err fichier=${f}"
done

if [ "${ECHECS}" -gt 0 ]; then
	echo "[ERR] code=verif_erreurs_ko echecs=${ECHECS} : push refusé (standard gestion des erreurs R7)" >&2
	exit 1
fi
echo "[OK] contrôles R7 verts"
