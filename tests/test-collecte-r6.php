<?php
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
		$GLOBALS['r6_lignes'][] = json_decode( $ligne, true );
	}
);

/** Remet à zéro transients, durées et lignes R4. */
function raz(): void {
	$GLOBALS['r6_transients'] = array();
	$GLOBALS['r6_durees']     = array();
	$GLOBALS['r6_lignes']     = array();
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
$complet = array( 'type' => 'erreur', 'plugin' => 'ai-engine-audits', 'source' => 'admin.js', 'ligne' => 12, 'colonne' => 1000000, 'type_erreur' => 'TypeError', 'page' => 'admin', 'ecran' => 'ai-engine-elevatio-documents' );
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
	'source sans plugin'       => array( 'type' => 'erreur', 'source' => 'a.js' ),
	'source plugin autre'      => array( 'type' => 'erreur', 'plugin' => 'autre', 'source' => 'a.js' ),
	'source majuscules'        => array( 'type' => 'erreur', 'plugin' => 'ai-engine-audits', 'source' => 'Admin.js' ),
	'source chemin'            => array( 'type' => 'erreur', 'plugin' => 'ai-engine-audits', 'source' => '../x/admin.js' ),
	'source avec requête'      => array( 'type' => 'erreur', 'plugin' => 'ai-engine-audits', 'source' => 'admin.js?ver=1' ),
	'source fin de ligne'      => array( 'type' => 'erreur', 'plugin' => 'ai-engine-audits', 'source' => "admin.js\n" ),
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
verifie( array( 120 ) === array_values( array_unique( durees() ) ), 'durée des clés : 120 s' );
raz();
$etat = '';
for ( $c = 1; $c <= 13; $c++ ) {
	for ( $i = 0; $i < 10; $i++ ) {
		$etat = $C::debit( $c, $t0, 'get_transient', 'set_transient' )['etat'];
	}
}
verifie( 'site' === $etat, '13 comptes × 10 → plafond site (120)' );
verifie( 120 === get_transient( 'elevatio_r6_s_' . intdiv( $t0, 60 ) ), 'compteur site arrêté à 120' );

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
$corps = json_encode( array( 'type' => 'erreur', 'plugin' => 'ai-engine-audits', 'source' => 'admin.js', 'ligne' => 3, 'page' => 'admin', 'ecran' => 'ai-engine-elevatio-documents' ) );
$rep   = $C::recevoir( requete( array( 'body' => $corps ) ) );
verifie( 204 === statut( $rep ) && $rep instanceof WP_REST_Response && null === $rep->get_data(), 'recevoir : 204 sans corps' );
verifie( 1 === count( lignes() ), 'recevoir : une ligne R4' );
$l0 = lignes()[0] ?? array();
verifie( 'navigateur' === ( $l0['service'] ?? null ) && 'client_js_erreur' === ( $l0['code'] ?? null ), 'ligne : service navigateur, code client_js_erreur' );
verifie( 7 === ( $l0['compte'] ?? null ) && 'admin.js' === ( $l0['source'] ?? null ) && 3 === ( $l0['ligne'] ?? null ), 'ligne : compte, source, ligne' );
verifie( 'ai-engine-elevatio-documents' === ( $l0['ecran'] ?? null ), 'ligne : écran non masqué par R4' );
verifie( ! isset( $l0['champs_refuses'] ) && ! isset( $l0['type'] ), 'ligne : aucun champ refusé, pas de type' );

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

list( $nb_echecs, $nb_total ) = bilan();
echo $nb_echecs > 0 ? "[KO] collecte R6 : {$nb_echecs}/{$nb_total} en échec\n" : "[OK] collecte R6 : {$nb_total} vérifications\n";
exit( $nb_echecs > 0 ? 1 : 0 );
