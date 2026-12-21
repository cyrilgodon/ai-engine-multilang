<?php
if ( PHP_SAPI !== 'cli' ) { exit; } // test CLI seulement, jamais servi par le web (ai-engine-tools#17, L10)
/**
 * Tests de Elevatio_Collecte_R6_V1 (ai-engine-tools#17, L6a). Sans WordPress : doublures dans doublures-collecte.inc.
 * Usage : php tests/test-collecte-r6.php [chemin/vers/includes]  → rc 0 si tout passe.
 * L'état des doublures (transients, utilisateur, lignes R4) vit dans $GLOBALS['r6_*'] et se lit par fonction.
 */

define( 'ABSPATH', __DIR__ );
require __DIR__ . '/doublures-collecte.inc';

$dir = $argv[1] ?? __DIR__ . '/../includes';
require $dir . '/class-journal-r4.php';
require $dir . '/class-collecte-r6.php';

$GLOBALS['r6_utilisateur'] = 7;
Elevatio_Journal_R4_V1::definir_ecrivain(
	static function ( string $ligne ): void {
		$GLOBALS['r6_lignes'][]  = json_decode( $ligne, true );
		$GLOBALS['r6_tailles'][] = strlen( $ligne );
	}
);

/** Remet à zéro transients, durées et lignes R4. */
function raz(): void {
	$GLOBALS['r6_transients'] = array();
	$GLOBALS['r6_durees']     = array();
	$GLOBALS['r6_lignes']     = array();
	$GLOBALS['r6_tailles']    = array();
}
/** Site simulé : options du site et du réseau, rôle et compte courant (0 = anonyme), filtres. */
function site( array $options = array(), string $role = 'subscriber', int $compte = 7, array $reseau = array(), array $filtres = array() ): void {
	$GLOBALS['r6_options']        = $options;
	$GLOBALS['r6_options_reseau'] = $reseau;
	$GLOBALS['r6_multisite']      = array() !== $reseau;
	$GLOBALS['r6_role']           = $role;
	$GLOBALS['r6_utilisateur']    = $compte;
	$GLOBALS['r6_filtres']        = $filtres;
}
/** Code HTTP que WordPress sert après le permission_callback : 200 si autorisé, sinon 401/403. */
function acces(): int {
	return Elevatio_Collecte_R6_V1::permission() ? 200 : rest_authorization_required_code();
}
/** @return int[] tailles en octets des lignes R4 écrites depuis la dernière remise à zéro. */
function tailles(): array {
	return $GLOBALS['r6_tailles'] ?? array();
}
/** @return array<int, mixed> lignes R4 écrites depuis la dernière remise à zéro. */
function lignes(): array {
	return $GLOBALS['r6_lignes'] ?? array();
}
/** @return array<string, mixed> durées passées à set_transient. */
function durees(): array {
	return $GLOBALS['r6_durees'] ?? array();
}

$echecs = 0;
$total  = 0;
function verifie( bool $ok, string $quoi ): void {
	global $echecs, $total;
	++$total;
	if ( ! $ok ) {
		++$echecs;
		echo "[KO] {$quoi}\n";
	}
}
/** Bilan lu par fonction : les compteurs sont modifiés par verifie() via global. */
function bilan(): array {
	global $echecs, $total;
	return array( (int) $echecs, (int) $total );
}
/** Statut HTTP d'un retour de la classe : WP_Error (data.status), WP_REST_Response, sinon -1. */
function statut( $r ): int {
	if ( $r instanceof WP_Error ) {
		$donnees = $r->get_error_data();
		return is_array( $donnees ) ? (int) ( $donnees['status'] ?? -1 ) : -1;
	}
	return $r instanceof WP_REST_Response ? $r->get_status() : -1;
}
/**
 * Requête REST nominale vers la route, modifiable par $m (route, ct, body, query, post, origin).
 * @param array<string, mixed> $m
 */
function requete( array $m = array() ): WP_REST_Request {
	$r = new WP_REST_Request( 'POST', $m['route'] ?? Elevatio_Collecte_R6_V1::ROUTE );
	$ct = $m['ct'] ?? 'application/json';
	if ( '' !== $ct ) {
		$r->set_header( 'Content-Type', $ct );
	}
	if ( isset( $m['origin'] ) ) {
		$r->set_header( 'Origin', $m['origin'] );
	}
	$r->set_body( $m['body'] ?? '{"type":"erreur"}' );
	$r->set_query_params( $m['query'] ?? array() );
	$r->set_body_params( $m['post'] ?? array() );
	return $r;
}

$C  = 'Elevatio_Collecte_R6_V1';
$OS = array( 'https://site.exemple' );
$J  = '{"type":"erreur"}';

// 1. Contrôles avant décodage.
verifie( null === $C::controle_avant( 'POST', 'application/json', $J, false, null, $OS ), 'requête nominale passe' );
verifie( null === $C::controle_avant( 'POST', 'application/json', $J, false, 'https://SITE.exemple:443', $OS ), 'même origine normalisée passe' );
verifie( array( 403, 'r6_origine_refusee' ) === $C::controle_avant( 'POST', 'application/json', $J, false, 'https://autre.exemple', $OS ), 'autre origine → 403' );
verifie( 403 === $C::controle_avant( 'POST', 'application/json', $J, false, 'null', $OS )[0], 'Origin null → 403' );
verifie( 403 === $C::controle_avant( 'POST', 'application/json', $J, false, 'https://site.exemple:8443', $OS )[0], 'autre port → 403' );
verifie( 403 === $C::controle_avant( 'OPTIONS', '', '', false, 'https://autre.exemple', $OS )[0], 'préflight OPTIONS → 403' );
verifie( 403 === $C::controle_avant( 'OPTIONS', '', '', false, null, $OS )[0], 'OPTIONS sans Origin → 403' );
verifie( null === $C::controle_avant( 'POST', 'application/json', str_repeat( 'a', 1024 ), false, null, $OS ), '1024 octets passent' );
verifie( array( 413, 'r6_corps_trop_grand' ) === $C::controle_avant( 'POST', 'application/json', str_repeat( 'a', 1025 ), false, null, $OS ), '1025 octets → 413' );
verifie( 413 === $C::controle_avant( 'POST', 'text/plain', str_repeat( 'a', 5000 ), false, null, $OS )[0], '413 avant 415' );
verifie( array( 415, 'r6_type_contenu' ) === $C::controle_avant( 'POST', 'text/plain', $J, false, null, $OS ), 'text/plain → 415' );
verifie( 415 === $C::controle_avant( 'POST', 'application/merge-patch+json', $J, false, null, $OS )[0], '*+json → 415' );
verifie( 415 === $C::controle_avant( 'POST', '', $J, false, null, $OS )[0], 'sans Content-Type → 415' );
verifie( array( 400, 'r6_nonce_en_parametre' ) === $C::controle_avant( 'POST', 'application/json', $J, true, null, $OS ), '_wpnonce en paramètre → 400' );

// 2. Schéma.
$complet = array( 'type' => 'erreur', 'plugin' => 'ai-engine-audits', 'source' => '/wp-content/plugins/ai-engine-audits/assets/js/admin.js', 'ligne' => 12, 'colonne' => 1000000, 'type_erreur' => 'TypeError', 'page' => 'admin', 'ecran' => 'ai-engine-elevatio-documents' );
verifie( $complet === $C::valider( $complet ), 'événement complet accepté tel quel' );
verifie( array( 'type' => 'rejet' ) === $C::valider( array( 'type' => 'rejet' ) ), 'type seul accepté' );
verifie( array( 'type' => 'erreur', 'plugin' => 'autre' ) === $C::valider( array( 'type' => 'erreur', 'plugin' => 'autre' ) ), 'plugin autre accepté' );
$refus = array(
	'type absent'              => array( 'plugin' => 'autre' ),
	'type inconnu'             => array( 'type' => 'info' ),
	'clé inconnue'             => array( 'type' => 'erreur', 'message' => 'x' ),
	'clé pile'                 => array( 'type' => 'erreur', 'pile' => 'x' ),
	'liste'                    => array( 'erreur' ),
	'plugin inconnu'           => array( 'type' => 'erreur', 'plugin' => 'woocommerce' ),
	'source nombre'            => array( 'type' => 'erreur', 'source' => 12 ),
	'source liste'             => array( 'type' => 'erreur', 'source' => array( 'page' ) ),
	'source nulle'             => array( 'type' => 'erreur', 'source' => null ),
	'ligne négative'           => array( 'type' => 'erreur', 'ligne' => -1 ),
	'ligne trop grande'        => array( 'type' => 'erreur', 'ligne' => 1000001 ),
	'ligne texte'              => array( 'type' => 'erreur', 'ligne' => '12' ),
	'colonne flottant'         => array( 'type' => 'erreur', 'colonne' => 1.5 ),
	'type_erreur libre'        => array( 'type' => 'erreur', 'type_erreur' => 'MonErreur' ),
	'page inconnue'            => array( 'type' => 'erreur', 'page' => 'login' ),
	'ecran 32 caractères'      => array( 'type' => 'erreur', 'ecran' => str_repeat( 'a', 32 ) ),
	'ecran majuscules'         => array( 'type' => 'erreur', 'ecran' => 'Dashboard' ),
	'ecran vide'               => array( 'type' => 'erreur', 'ecran' => '' ),
);
foreach ( $refus as $quoi => $d ) {
	verifie( null === $C::valider( $d ), "schéma refuse : {$quoi}" );
}
verifie( null !== $C::valider( array( 'type' => 'erreur', 'ecran' => str_repeat( 'a', 31 ) ) ), 'ecran 31 caractères accepté' );

// 2 bis. Liste fermée de `source` (standard v0.3 R6, spec v4) : revérifiée ici, jamais crue.
$P = '/wp-content/plugins/';
foreach ( $C::CATEGORIES as $cat ) {
	verifie( array( 'type' => 'erreur', 'plugin' => 'autre', 'source' => $cat ) === $C::valider( array( 'type' => 'erreur', 'plugin' => 'ai-engine-audits', 'source' => $cat, 'ligne' => 3, 'colonne' => 4 ) ), "catégorie {$cat} : gardée, plugin autre, sans position" );
}
$ok = array(
	'chemin simple'        => $P . 'ai-engine-elevatio/a.js',
	'chemin profond'       => $P . 'ai-engine-audits/assets/js/admin.min.js',
	'module .mjs'          => $P . 'ai-engine-multilang/assets/x.mjs',
	'majuscules du nom'    => $P . 'ai-engine-audits/assets/Admin_2.js',
	'120 caractères'       => $P . 'ai-engine-dynamic-quick-actions/' . str_repeat( 'a', 120 - strlen( $P . 'ai-engine-dynamic-quick-actions/' ) - 3 ) . '.js',
);
foreach ( $ok as $quoi => $src ) {
	$v = $C::valider( array( 'type' => 'erreur', 'source' => $src, 'ligne' => 3, 'colonne' => 4 ) );
	verifie( is_array( $v ) && $src === ( $v['source'] ?? null ) && 3 === ( $v['ligne'] ?? null ) && 4 === ( $v['colonne'] ?? null ), "chemin gardé avec position : {$quoi}" );
}
verifie( 'autre' === ( $C::valider( array( 'type' => 'erreur', 'source' => '/x/ai-engine-elevatio/a.jsx' ) , '/x' )['source'] ?? null ), 'fin du motif ancrée (.jsx refusé)' );
$jeton     = 'idtest4242';
$reecrites = array(
	'chemin de page avec identifiant' => '/compte/' . $jeton . '/tableau',
	'page de plugin en .php'          => $P . 'ai-engine-elevatio/' . $jeton . '.php',
	'URL complète'                    => 'https://site.exemple' . $P . 'ai-engine-elevatio/a.js',
	'origine relative au schéma'      => '//site.exemple' . $P . 'ai-engine-elevatio/a.js',
	'query'                           => $P . 'ai-engine-elevatio/a.js?' . $jeton,
	'fragment'                        => $P . 'ai-engine-elevatio/a.js#' . $jeton,
	'remontée ..'                     => $P . 'ai-engine-elevatio/../../../' . $jeton . '/a.js',
	'segment caché'                   => $P . 'ai-engine-elevatio/.' . $jeton . '/a.js',
	'segment vide //'                 => $P . 'ai-engine-elevatio//a.js',
	'slug étranger'                   => $P . 'woocommerce/assets/' . $jeton . '.js',
	'slug en majuscules'              => $P . 'AI-ENGINE-ELEVATIO/a.js',
	'autre base'                      => '/' . $jeton . $P . 'ai-engine-elevatio/a.js',
	'extension .JS'                   => $P . 'ai-engine-elevatio/a.JS',
	'121 caractères'                  => $P . 'ai-engine-dynamic-quick-actions/' . str_repeat( 'a', 121 - strlen( $P . 'ai-engine-dynamic-quick-actions/' ) - 3 ) . '.js',
	'fin de ligne'                    => $P . "ai-engine-elevatio/a.js\n",
	'courriel'                        => $P . 'ai-engine-elevatio/a@' . $jeton . '.fr.js',
	'extension navigateur'            => 'chrome-extension://' . $jeton . '/x.js',
	'blob'                            => 'blob:https://site.exemple/' . $jeton,
	'data'                            => 'data:text/javascript,' . $jeton,
	'vide'                            => '',
	'catégorie en majuscules'         => 'PAGE',
);
foreach ( $reecrites as $quoi => $src ) {
	verifie( array( 'type' => 'rejet', 'plugin' => 'autre', 'source' => 'autre' ) === $C::valider( array( 'type' => 'rejet', 'plugin' => 'ai-engine-elevatio', 'source' => $src, 'ligne' => 3, 'colonne' => 4 ) ), "réécrit en autre, sans position : {$quoi}" );
}
$v = $C::valider( array( 'type' => 'erreur', 'plugin' => 'ai-engine-audits', 'source' => $P . 'ai-engine-elevatio/a.js' ) );
verifie( 'ai-engine-elevatio' === ( $v['plugin'] ?? null ), 'plugin contredit par le chemin : recalculé depuis le chemin' );
verifie( array( 'type' => 'erreur' ) === $C::valider( array( 'type' => 'erreur', 'ligne' => 3 ) ), 'sans source : position retirée (position seulement avec un chemin)' );
$v = $C::valider( array( 'type' => 'erreur', 'source' => '/blog' . $P . 'ai-engine-elevatio/a.js' ), '/blog/wp-content/plugins' );
verifie( '/blog' . $P . 'ai-engine-elevatio/a.js' === ( $v['source'] ?? null ), 'base d\'un site en sous-dossier' );
verifie( 'autre' === ( $C::valider( array( 'type' => 'erreur', 'source' => $P . 'ai-engine-elevatio/a.js' ), '/blog/wp-content/plugins' )['source'] ?? null ), 'chemin hors de la base du site → autre' );
verifie( 'autre' === ( $C::valider( array( 'type' => 'erreur', 'source' => '/a b/ai-engine-elevatio/a.js' ), '/a b' )['source'] ?? null ), 'base hors alphabet → aucun chemin gardé' );
verifie( 'autre' === ( $C::valider( array( 'type' => 'erreur', 'source' => '/x/ai-engine-elevatio/a.js' ), '/x.' )['source'] ?? null ) && 'autre' === ( $C::valider( array( 'type' => 'erreur', 'source' => '/xy/ai-engine-elevatio/a.js' ), '/x.' )['source'] ?? null ), 'base citée littéralement (le point n\'est pas un joker)' );
verifie( '/wp-content/plugins' === $C::base_plugins(), 'base par défaut hors WordPress' );

// 3. Ligne R4.
$l = $C::ligne( array( 'type' => 'rejet', 'plugin' => 'autre' ), 7 );
verifie( 'client_js_rejet' === $l['code'] && array( 'plugin' => 'autre', 'compte' => 7 ) === $l['champs'], 'rejet : code et champs (type retiré, compte ajouté)' );
verifie( 'client_js_erreur' === $C::ligne( array( 'type' => 'erreur' ), 1 )['code'], 'erreur : code' );

// 4. Débit (fenêtre fixe).
raz();
$t0 = 6000000; // début de minute (multiple de 60)
$etats = array();
for ( $i = 0; $i < 10; $i++ ) {
	$etats[] = $C::debit( 1, $t0 + $i, 'get_transient', 'set_transient' )['etat'];
}
verifie( array_fill( 0, 10, 'ok' ) === $etats, '10 envois du compte passent, chacun' );
$v = $C::debit( 1, $t0 + 30, 'get_transient', 'set_transient' );
verifie( 'compte' === $v['etat'] && true === $v['alerte'], '11e envoi → plafond compte, alerte' );
$v = $C::debit( 1, $t0 + 31, 'get_transient', 'set_transient' );
verifie( 'compte' === $v['etat'] && false === $v['alerte'], '12e envoi → une seule alerte par minute' );
verifie( 'ok' === $C::debit( 1, $t0 + 60, 'get_transient', 'set_transient' )['etat'], 'minute suivante : le compte repasse (fenêtre fixe)' );
$durees_ok = true;
foreach ( durees() as $cle => $duree ) {
	$durees_ok = $durees_ok && ( 0 === strpos( $cle, 'elevatio_r6_j_' ) ? 172800 : 120 ) === $duree;
}
verifie( $durees_ok && array() !== durees(), 'durée des clés : 120 s à la minute, 2 jours pour le jour' );
raz();
$etat = '';
for ( $c = 1; $c <= 13; $c++ ) {
	for ( $i = 0; $i < 10; $i++ ) {
		$etat = $C::debit( $c, $t0, 'get_transient', 'set_transient' )['etat'];
	}
}
verifie( 'site' === $etat, '13 comptes × 10 → plafond site (120)' );
verifie( 120 === get_transient( 'elevatio_r6_s_' . intdiv( $t0, 60 ) ), 'compteur site arrêté à 120' );
verifie( 120 === get_transient( 'elevatio_r6_j_' . intdiv( $t0, 86400 ) ), 'compteur du jour : seuls les envois acceptés comptent' );

// 4 bis. Volume du jour (aristote#9987, MUST 2) : 1000 lignes par jour UTC et par site.
raz();
$cle_j = 'elevatio_r6_j_' . intdiv( $t0, 86400 );
set_transient( $cle_j, 999, 172800 );
verifie( 'ok' === $C::debit( 1, $t0, 'get_transient', 'set_transient' )['etat'], '1000e envoi du jour passe' );
$v = $C::debit( 2, $t0 + 60, 'get_transient', 'set_transient' );
verifie( 'jour' === $v['etat'] && true === $v['alerte'], '1001e envoi → plafond du jour, alerte (autre compte, autre minute)' );
$v = $C::debit( 3, $t0 + 3600, 'get_transient', 'set_transient' );
verifie( 'jour' === $v['etat'] && false === $v['alerte'], 'plafond du jour : une seule alerte par jour' );
verifie( 1000 === get_transient( $cle_j ), 'compteur du jour arrêté à 1000' );
verifie( 172800 === ( durees()[ 'elevatio_r6_alerte_j_' . intdiv( $t0, 86400 ) ] ?? null ), 'alerte du jour gardée 2 jours' );
verifie( false === get_transient( 'elevatio_r6_c_2_' . intdiv( $t0 + 60, 60 ) ), 'plafond du jour : rien compté à la minute' );
verifie( 'ok' === $C::debit( 1, $t0 + 86400, 'get_transient', 'set_transient' )['etat'], 'jour suivant : le site repasse' );
raz();
$minuit = ( intdiv( $t0, 86400 ) + 1 ) * 86400;
set_transient( 'elevatio_r6_j_' . intdiv( $minuit - 1, 86400 ), 1000, 172800 );
verifie( 'jour' === $C::debit( 1, $minuit - 1, 'get_transient', 'set_transient' )['etat'], 'dernière seconde du jour UTC : encore plafonné' );
verifie( 'ok' === $C::debit( 1, $minuit, 'get_transient', 'set_transient' )['etat'], 'minuit UTC : nouveau jour, le site repasse' );
raz();
set_transient( $cle_j, 1000, 172800 );
for ( $i = 0; $i < 11; $i++ ) {
	$v = $C::debit( 1, $t0, 'get_transient', 'set_transient' );
}
verifie( 'jour' === $v['etat'] && false === get_transient( 'elevatio_r6_alerte_' . intdiv( $t0, 60 ) ), 'plafond du jour prime sur la minute : pas d\'alerte à la minute' );

// 5. Origine et écran.
verifie( 'https://site.exemple' === $C::origine( 'https://Site.Exemple:443/x?y' ), 'origine : port par défaut omis, casse' );
verifie( 'http://site.exemple:8080' === $C::origine( 'http://site.exemple:8080' ), 'origine : port explicite gardé' );
verifie( '' === $C::origine( 'null' ), 'origine illisible → vide' );
verifie( 'ai-engine-elevatio-documents' === $C::ecran( 'ai-engine_page_ai-engine-elevatio-documents' ), 'écran : préfixe _page_ retiré' );
verifie( 'meowapps-main-menu' === $C::ecran( 'toplevel_page_meowapps-main-menu' ), 'écran : toplevel retiré' );
verifie( 31 === strlen( $C::ecran( str_repeat( 'b', 50 ) ) ), 'écran : coupé à 31' );
verifie( 'edit-post' === $C::ecran( 'edit-post' ), 'écran sans préfixe inchangé' );

// 6. Bout en bout : filtrer_avant puis recevoir.
verifie( null === $C::filtrer_avant( null, null, requete() ), 'filtre : requête nominale laissée à WordPress' );
verifie( null === $C::filtrer_avant( null, null, requete( array( 'route' => '/autre/v1/x', 'ct' => 'text/plain' ) ) ), 'filtre : autre route ignorée' );
verifie( null === $C::filtrer_avant( null, null, requete( array( 'ct' => 'application/json; charset=UTF-8' ) ) ), 'filtre : JSON avec charset accepté' );
verifie( 400 === statut( $C::filtrer_avant( null, null, requete( array( 'query' => array( '_wpnonce' => 'x' ) ) ) ) ), 'filtre : _wpnonce en query → 400' );
verifie( 400 === statut( $C::filtrer_avant( null, null, requete( array( 'post' => array( '_wpnonce' => 'x' ) ) ) ) ), 'filtre : _wpnonce en corps de formulaire → 400' );
verifie( 403 === statut( $C::filtrer_avant( null, null, requete( array( 'origin' => 'https://autre.exemple' ) ) ) ), 'filtre : autre origine → 403' );
verifie( 413 === statut( $C::filtrer_avant( null, null, requete( array( 'body' => '{' . str_repeat( ' ', 2000 ) . '}' ) ) ) ), 'filtre : corps trop grand → 413' );
verifie( 415 === statut( $C::filtrer_avant( null, null, requete( array( 'ct' => '' ) ) ) ), 'filtre : sans Content-Type → 415' );

raz();
$corps = json_encode( array( 'type' => 'erreur', 'plugin' => 'ai-engine-audits', 'source' => '/wp-content/plugins/ai-engine-audits/assets/js/admin.js', 'ligne' => 3, 'page' => 'admin', 'ecran' => 'ai-engine-elevatio-documents' ) );
$rep   = $C::recevoir( requete( array( 'body' => $corps ) ) );
verifie( 204 === statut( $rep ) && $rep instanceof WP_REST_Response && null === $rep->get_data(), 'recevoir : 204 sans corps' );
verifie( 1 === count( lignes() ), 'recevoir : une ligne R4' );
$l0 = lignes()[0] ?? array();
verifie( 'navigateur' === ( $l0['service'] ?? null ) && 'client_js_erreur' === ( $l0['code'] ?? null ), 'ligne : service navigateur, code client_js_erreur' );
verifie( 7 === ( $l0['compte'] ?? null ) && '/wp-content/plugins/ai-engine-audits/assets/js/admin.js' === ( $l0['source'] ?? null ) && 3 === ( $l0['ligne'] ?? null ), 'ligne : compte, source (chemin non masqué par R4), ligne' );
verifie( 'ai-engine-elevatio-documents' === ( $l0['ecran'] ?? null ), 'ligne : écran non masqué par R4' );
verifie( ! isset( $l0['champs_refuses'] ) && ! isset( $l0['type'] ), 'ligne : aucun champ refusé, pas de type' );

// Essai direct contre la route (skill v0.3, étape 4) : `source` hors liste → réécrit ; l'identifiant n'est pas journalisé.
raz();
foreach ( array( '/compte/' . $jeton . '/tableau', 'https://autre.exemple/' . $jeton . '.js', 'chrome-extension://' . $jeton . '/x.js', $P . 'ai-engine-elevatio/../' . $jeton . '.js' ) as $i => $src ) {
	$rep = $C::recevoir( requete( array( 'body' => json_encode( array( 'type' => 'erreur', 'plugin' => 'ai-engine-elevatio', 'source' => $src, 'ligne' => $i, 'colonne' => 9 ) ) ) ) );
	verifie( 204 === statut( $rep ), "recevoir : source hors liste n°{$i} → 204 (réécrit, pas refusé)" );
}
$brut = implode( "\n", array_map( 'json_encode', lignes() ) );
verifie( 4 === count( lignes() ) && 0 === substr_count( $brut, $jeton ), 'recevoir : 4 lignes, identifiant de test compté 0 fois' );
verifie( 4 === count( array_filter( lignes(), static function ( $l ): bool { return is_array( $l ) && 'autre' === ( $l['source'] ?? '' ) && 'autre' === ( $l['plugin'] ?? '' ) && ! isset( $l['ligne'] ) && ! isset( $l['colonne'] ); } ) ), 'recevoir : source autre, plugin autre, sans position' );

raz();
verifie( 400 === statut( $C::recevoir( requete( array( 'body' => '{"type":"erreur","message":"secret"}' ) ) ) ) && array() === lignes(), 'recevoir : clé inconnue → 400, rien journalisé' );
verifie( 400 === statut( $C::recevoir( requete( array( 'body' => '{"type":' ) ) ) ) && array() === lignes(), 'recevoir : JSON invalide → 400' );
verifie( 400 === statut( $C::recevoir( requete( array( 'body' => '"erreur"' ) ) ) ), 'recevoir : JSON scalaire → 400' );
verifie( 400 === statut( $C::recevoir( requete( array( 'body' => '{"type":"erreur","plugin":{"a":{"b":{"c":1}}}}' ) ) ) ), 'recevoir : profondeur excessive → 400' );

raz();
$rep = null;
for ( $i = 0; $i < 12; $i++ ) {
	$rep = $C::recevoir( requete( array( 'body' => '{"type":"rejet"}' ) ) );
}
verifie( 429 === statut( $rep ), 'recevoir : 12e envoi → 429' );
$alertes = array_values(
	array_filter(
		lignes(),
		static function ( $l ): bool {
			return is_array( $l ) && 'client_js_debit_depasse' === ( $l['code'] ?? '' );
		}
	)
);
verifie( 1 === count( $alertes ) && 7 === ( $alertes[0]['compte'] ?? null ) && 'compte' === ( $alertes[0]['portee'] ?? null ), 'recevoir : une seule ligne de dépassement, avec compte et portée' );
verifie( 11 === count( lignes() ), 'recevoir : 10 lignes rejet + 1 alerte' );

raz();
set_transient( 'elevatio_r6_j_' . intdiv( time(), 86400 ), 1000, 172800 );
$rep = $C::recevoir( requete() );
$C::recevoir( requete() );
$l0  = lignes()[0] ?? array();
verifie( 429 === statut( $rep ) && 'r6_debit' === $rep->get_error_code(), 'recevoir : plafond du jour → 429' );
verifie( 1 === count( lignes() ) && 'client_js_debit_depasse' === ( $l0['code'] ?? null ) && 'jour' === ( $l0['portee'] ?? null ), 'recevoir : plafond du jour → une seule ligne d\'alerte, portée jour' );

// Volume au pire : la ligne la plus longue que le schéma permet tient en 512 octets.
raz();
$long = json_encode( array( 'type' => 'erreur', 'plugin' => 'ai-engine-dynamic-quick-actions', 'source' => $ok['120 caractères'], 'ligne' => 1000000, 'colonne' => 1000000, 'type_erreur' => 'AggregateError', 'page' => 'public', 'ecran' => str_repeat( 'e', 31 ) ) );
$GLOBALS['r6_utilisateur'] = PHP_INT_MAX;
$C::recevoir( requete( array( 'body' => $long ) ) );
$GLOBALS['r6_utilisateur'] = 7;
verifie( 1 === count( tailles() ) && max( tailles() ) <= 512, 'ligne la plus longue ≤ 512 octets (mesuré : ' . implode( ',', tailles() ) . ')' );

// 7. Permission (aristote#9987, MUST 1) : « connecté » ne veut pas dire « inscrit par soi-même ».
verifie( array( false, false, false, false, true, false, true, true ) === array( $C::autorise( false, false, false ), $C::autorise( false, false, true ), $C::autorise( false, true, false ), $C::autorise( false, true, true ), $C::autorise( true, false, false ), $C::autorise( true, true, false ), $C::autorise( true, true, true ), $C::autorise( true, false, true ) ), 'autorise : table de vérité' );
site( array(), 'subscriber', 0 );
verifie( 401 === acces(), 'anonyme, site fermé → 401' );
site( array( 'users_can_register' => '1' ), 'subscriber', 0 );
verifie( 401 === acces(), 'anonyme, site ouvert → 401' );
site( array( 'users_can_register' => '0' ) );
verifie( 200 === acces(), 'abonné, site fermé → autorisé' );
site( array( 'users_can_register' => '1' ) );
verifie( 403 === acces(), 'abonné fraîchement inscrit, site ouvert → 403 (capacité exigée)' );
site( array( 'users_can_register' => '1' ), 'contributor' );
verifie( 200 === acces(), 'contributeur, site ouvert → autorisé (edit_posts)' );
site( array( 'woocommerce_enable_myaccount_registration' => 'yes' ), 'customer' );
verifie( 403 === acces(), 'client WooCommerce, inscription « mon compte » ouverte → 403' );
site( array( 'woocommerce_enable_signup_and_login_from_checkout' => 'yes' ), 'customer' );
verifie( 403 === acces(), 'client WooCommerce, compte créé au paiement → 403' );
site( array( 'woocommerce_enable_myaccount_registration' => 'no', 'woocommerce_enable_signup_and_login_from_checkout' => 'no' ), 'customer' );
verifie( 200 === acces(), 'client WooCommerce, inscriptions WooCommerce fermées → autorisé' );
site( array( 'users_can_register' => '0' ), 'subscriber', 7, array( 'registration' => 'user' ) );
verifie( 403 === acces(), 'multisite, inscription réseau « user » → 403' );
site( array( 'users_can_register' => '0' ), 'subscriber', 7, array( 'registration' => 'all' ) );
verifie( 403 === acces(), 'multisite, inscription réseau « all » → 403' );
site( array( 'users_can_register' => '1' ), 'subscriber', 7, array( 'registration' => 'blog' ) );
verifie( 200 === acces(), 'multisite, réseau « blog » (pas de compte nouveau) : l\'option du site est ignorée → autorisé' );
$capacite_admin = static function (): string {
	return 'manage_options';
};
site( array( 'users_can_register' => '1' ), 'contributor', 7, array(), array( 'elevatio_r6_capacite' => $capacite_admin ) );
verifie( 403 === acces(), 'filtre capacité manage_options : contributeur → 403' );
site( array( 'users_can_register' => '1' ), 'administrator', 7, array(), array( 'elevatio_r6_capacite' => $capacite_admin ) );
verifie( 200 === acces(), 'filtre capacité manage_options : administrateur → autorisé' );
site( array( 'users_can_register' => '1' ), 'subscriber', 7, array(), array( 'elevatio_r6_capacite' => static function () { return null; } ) );
verifie( 'edit_posts' === $C::capacite() && 403 === acces(), 'filtre capacité invalide → edit_posts par défaut' );
site( array(), 'subscriber', 7, array(), array( 'elevatio_r6_inscription_ouverte' => static function (): bool { return true; } ) );
verifie( 403 === acces(), 'filtre : autre voie d\'inscription déclarée ouverte → 403' );
site();

// ---------------------------------------------------------------------------
// L6c : route commune pour un visiteur non autorisé sur une page publique
// ---------------------------------------------------------------------------
verifie( 'https://api.elevatio.fr/v1/erreurs-navigateur' === $C::url_commune( $C::ROUTE_COMMUNE ), 'L6c : route commune du standard R6, acceptée par défaut' );
verifie( 'https://autre.exemple/v1/x' === $C::url_commune( '  https://autre.exemple/v1/x ' ), 'L6c : autre instance https acceptée, espaces retirés' );
verifie( 'https://h.exemple:8443/v1/x' === $C::url_commune( 'https://h.exemple:8443/v1/x' ), 'L6c : port explicite accepté' );
verifie( 'https://api.elevatio.fr/v1/x' === $C::url_commune( "https://api.elevatio.fr/v1/x\n" ), 'L6c : saut de ligne final retiré par trim' );
foreach ( array(
	'https://h.exemple:1/v1/x'                         => 'port 1',
	'https://h.exemple:65535/v1/x'                     => 'port 65535',
	'https://a-b.c-d.exemple/x'                        => 'tirets internes',
	'https://' . str_repeat( 'a', 63 ) . '.exemple/x'  => 'label de 63 caractères',
	'https://h.exemple/v1/..x/.y'                      => 'segments qui commencent par un point',
	'https://H.Exemple/x'                              => 'hôte en majuscules',
	'https://h.exemple/'                               => 'chemin racine',
	'https://a.b/x'                                    => 'labels d\'un caractère',
) as $url => $cas ) {
	verifie( $url === $C::url_commune( $url ), "L6c : url_commune accepte : {$cas}" );
}
foreach ( array(
	'http://api.elevatio.fr/v1/erreurs-navigateur'      => 'http',
	'HTTPS://api.elevatio.fr/v1/erreurs-navigateur'     => 'schéma en majuscules',
	'https://api.elevatio.fr/v1/erreurs-navigateur?a=1' => 'query',
	'https://api.elevatio.fr/v1/erreurs-navigateur?'    => 'query vide',
	'https://api.elevatio.fr/v1/erreurs-navigateur#f'   => 'fragment',
	'https://u:p@api.elevatio.fr/v1/x'                  => 'identifiants',
	'https://api.elevatio.fr'                           => 'sans chemin',
	'https:///v1/x'                                     => 'sans hôte',
	'//api.elevatio.fr/v1/x'                            => 'sans schéma',
	'https://api.elevatio.fr/v1/x y'                    => 'espace interne',
	"https://api.elevatio.fr/v1/x\ny"                   => 'saut de ligne interne',
	'javascript:alert(1)'                               => 'pseudo-schéma',
	''                                                  => 'vide',
	'   '                                               => 'blanc',
	'https://h.exemple/' . str_repeat( 'a', 200 )       => 'trop long',
	'https://./x'                                       => 'hôte « . »',
	'https://-/x'                                       => 'hôte « - »',
	'https://a..b.exemple/x'                            => 'label vide',
	'https://.h.exemple/x'                              => 'point en tête',
	'https://h.exemple./x'                              => 'point final',
	'https://-a.exemple/x'                              => 'tiret en tête de label',
	'https://a-.exemple/x'                              => 'tiret en fin de label',
	'https://' . str_repeat( 'a', 64 ) . '.exemple/x'   => 'label de 64 caractères',
	'https://localhost/x'                               => 'hôte sans point',
	'https://127.0.0.1/x'                               => 'IPv4',
	'https://h.exemple:0/x'                             => 'port 0',
	'https://h.exemple:65536/x'                         => 'port 65536',
	'https://h.exemple:99999/x'                         => 'port 99999',
	'https://h.exemple:08443/x'                         => 'port à zéro de tête',
	'https://h.exemple:/x'                              => 'port vide',
	'https://h.exemple/../x'                            => 'segment ..',
	'https://h.exemple/./x'                             => 'segment .',
	'https://h.exemple/v1/..'                           => 'segment .. final',
	'https://h.exemple/v1/.'                            => 'segment . final',
) as $url => $cas ) {
	verifie( '' === $C::url_commune( $url ), "L6c : url_commune refuse : {$cas}" );
}
foreach ( array( null, false, 0, array( 'https://api.elevatio.fr/v1/erreurs-navigateur' ) ) as $valeur ) {
	verifie( '' === $C::url_commune( $valeur ), 'L6c : url_commune refuse une non-chaîne (' . gettype( $valeur ) . ')' );
}
verifie( 'site' === $C::mode_filet( true, false ) && 'site' === $C::mode_filet( true, true ), 'L6c : autorisé → route du site (L6a), admin ou publique' );
verifie( 'commune' === $C::mode_filet( false, false ), 'L6c : non autorisé, page publique → route commune' );
verifie( '' === $C::mode_filet( false, true ), 'L6c : non autorisé, admin → rien' );

// charger_js() de bout en bout : doublures d'enqueue dans doublures-collecte.inc, état statique remis à zéro par réflexion.
/** Lance charger_js() sur un état neuf ; rend la config injectée (tableau) ou null si rien n'est chargé. */
function charge( bool $admin ): ?array {
	foreach ( array( 'branche' => false, 'js_charge' => false, 'url_js' => '', 'version' => '' ) as $nom => $valeur ) {
		$prop = new ReflectionProperty( 'Elevatio_Collecte_R6_V1', $nom );
		$prop->setAccessible( true );
		$prop->setValue( null, $valeur );
	}
	Elevatio_Collecte_R6_V1::brancher( 'https://site.exemple/wp-content/plugins/ai-engine-elevatio/assets/js/erreurs-r6.js', '3.0.0' );
	$GLOBALS['r6_admin']   = $admin;
	$GLOBALS['r6_scripts'] = array();
	Elevatio_Collecte_R6_V1::charger_js();
	if ( array() === $GLOBALS['r6_scripts'] ) {
		return null;
	}
	$inline = $GLOBALS['r6_scripts'][1]['inline'];
	return json_decode( substr( $inline, strlen( 'window.ElevatioR6Config=' ), -1 ), true );
}
$lignes_avant = count( lignes() );
site( array(), 'subscriber', 0 );
$cfg = charge( false );
verifie( is_array( $cfg ) && array( 'mode', 'url', 'plugins', 'base' ) === array_keys( $cfg ), 'L6c : anonyme, page publique → config commune, 4 clés exactement' );
verifie( is_array( $cfg ) && 'commune' === $cfg['mode'] && $C::ROUTE_COMMUNE === $cfg['url'], 'L6c : mode commune vers la route commune' );
verifie( is_array( $cfg ) && $C::PLUGINS === $cfg['plugins'] && $C::BASE_DEFAUT === $cfg['base'], 'L6c : liste des plugins et base transmises au filet' );
verifie( false === strpos( (string) json_encode( $cfg ), 'nonce' ), 'L6c : aucun nonce dans la config commune' );
verifie( 'elevatio-erreurs-r6' === ( $GLOBALS['r6_scripts'][0]['handle'] ?? '' ) && '3.0.0' === $GLOBALS['r6_scripts'][0]['version'] && 'before' === $GLOBALS['r6_scripts'][1]['ou'], 'L6c : handle unique, version transmise, config avant le script' );
verifie( null === charge( true ), 'L6c : anonyme en admin → aucun filet' );
site( array( 'users_can_register' => '1' ), 'subscriber', 7 );
$cfg = charge( false );
verifie( is_array( $cfg ) && 'commune' === ( $cfg['mode'] ?? '' ), 'L6c : abonné d\'un site ouvert, page publique → commune' );
verifie( null === charge( true ), 'L6c : abonné d\'un site ouvert, en admin → aucun filet' );
site( array(), 'subscriber', 0, array(), array( 'elevatio_r6_route_commune' => static function (): string { return ''; } ) );
verifie( null === charge( false ), 'L6c : filtre route commune vide → L6c coupé, rien chargé' );
site( array(), 'subscriber', 0, array(), array( 'elevatio_r6_route_commune' => static function (): string { return 'http://api.elevatio.fr/v1/erreurs-navigateur'; } ) );
verifie( null === charge( false ), 'L6c : filtre route commune invalide → fermé par défaut' );
site( array(), 'subscriber', 0, array(), array( 'elevatio_r6_route_commune' => static function (): string { return 'https://autre.exemple/v1/erreurs'; } ) );
$cfg = charge( false );
verifie( is_array( $cfg ) && 'https://autre.exemple/v1/erreurs' === $cfg['url'], 'L6c : filtre vers une autre instance de la route' );
site( array(), 'subscriber', 7 );
$cfg = charge( false );
verifie( is_array( $cfg ) && ! array_key_exists( 'mode', $cfg ) && 'nonce-de-test' === $cfg['nonce'] && 'public' === $cfg['page'], 'L6a inchangé : autorisé → route du site avec nonce, sans mode' );
$cfg = charge( true );
verifie( is_array( $cfg ) && 'admin' === $cfg['page'], 'L6a inchangé : autorisé en admin → page admin' );
verifie( count( lignes() ) === $lignes_avant, 'L6c : charger le filet n\'écrit aucune ligne R4' );
site();

list( $nb_echecs, $nb_total ) = bilan();
echo $nb_echecs > 0 ? "[KO] collecte R6 : {$nb_echecs}/{$nb_total} en échec\n" : "[OK] collecte R6 : {$nb_total} vérifications\n";
exit( $nb_echecs > 0 ? 1 : 0 );
