<?php
/**
 * Tests de Elevatio_Collecte_R6_V1 (ai-engine-tools#17, L6a). Sans WordPress : stubs minimaux.
 * Usage : php tests/test-collecte-r6.php [chemin/vers/includes]  → rc 0 si tout passe.
 */

define( 'ABSPATH', __DIR__ );

$transients = array();
$durees     = array();
$utilisateur = 7;
function get_transient( $cle ) {
	global $transients;
	return array_key_exists( $cle, $transients ) ? $transients[ $cle ] : false;
}
function set_transient( $cle, $valeur, $duree ) {
	global $transients, $durees;
	$transients[ $cle ] = $valeur;
	$durees[ $cle ]     = $duree;
	return true;
}
function get_current_user_id() {
	global $utilisateur;
	return $utilisateur;
}
function home_url() {
	return 'https://site.exemple';
}
function site_url() {
	return 'https://site.exemple/wp';
}

class WP_Error {
	public $code;
	public $data;
	public function __construct( $code, $message, $data ) {
		$this->code = $code;
		$this->data = $data;
	}
}
class WP_REST_Response {
	public $status;
	public $data;
	public function __construct( $data, $status ) {
		$this->data   = $data;
		$this->status = $status;
	}
}
class WP_REST_Request {
	public $m = 'POST';
	public $route = '/elevatio-r6/v1/journal-client';
	public $ct = 'application/json';
	public $body = '{"type":"erreur"}';
	public $query = array();
	public $post = array();
	public $origin = null;
	public function get_method() { return $this->m; }
	public function get_route() { return $this->route; }
	public function get_content_type() { return '' === $this->ct ? null : array( 'value' => $this->ct ); }
	public function get_body() { return $this->body; }
	public function get_query_params() { return $this->query; }
	public function get_body_params() { return $this->post; }
	public function get_header( $nom ) { return 'origin' === $nom ? $this->origin : null; }
}

$dir = $argv[1] ?? __DIR__ . '/../includes';
require $dir . '/class-journal-r4.php';
require $dir . '/class-collecte-r6.php';

$lignes = array();
Elevatio_Journal_R4_V1::definir_ecrivain(
	static function ( string $ligne ) use ( &$lignes ) {
		$lignes[] = json_decode( $ligne, true );
	}
);

$echecs = 0;
$n      = 0;
function verifie( bool $ok, string $quoi ): void {
	global $echecs, $n;
	++$n;
	if ( ! $ok ) {
		++$echecs;
		echo "[KO] {$quoi}\n";
	}
}
function statut( $r ): int {
	if ( $r instanceof WP_Error ) {
		return (int) $r->data['status'];
	}
	return $r instanceof WP_REST_Response ? (int) $r->status : -1;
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
$transients = array();
$t0         = 6000000; // début de minute (multiple de 60)
for ( $i = 0; $i < 10; $i++ ) {
	$v = $C::debit( 1, $t0 + $i, 'get_transient', 'set_transient' );
}
verifie( 'ok' === $v['etat'], '10 envois du compte passent' );
$v = $C::debit( 1, $t0 + 30, 'get_transient', 'set_transient' );
verifie( 'compte' === $v['etat'] && true === $v['alerte'], '11e envoi → plafond compte, alerte' );
$v = $C::debit( 1, $t0 + 31, 'get_transient', 'set_transient' );
verifie( 'compte' === $v['etat'] && false === $v['alerte'], '12e envoi → une seule alerte par minute' );
verifie( 'ok' === $C::debit( 1, $t0 + 60, 'get_transient', 'set_transient' )['etat'], 'minute suivante : le compte repasse (fenêtre fixe)' );
verifie( array( 120 ) === array_values( array_unique( $durees ) ), 'durée des clés : 120 s' );
$transients = array();
$etat       = '';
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
$r = new WP_REST_Request();
verifie( null === $C::filtrer_avant( null, null, $r ), 'filtre : requête nominale laissée à WordPress' );
$r->route = '/autre/v1/x';
$r->ct    = 'text/plain';
verifie( null === $C::filtrer_avant( null, null, $r ), 'filtre : autre route ignorée' );
$r        = new WP_REST_Request();
$r->query = array( '_wpnonce' => 'x' );
verifie( 400 === statut( $C::filtrer_avant( null, null, $r ) ), 'filtre : _wpnonce en query → 400' );
$r       = new WP_REST_Request();
$r->post = array( '_wpnonce' => 'x' );
verifie( 400 === statut( $C::filtrer_avant( null, null, $r ) ), 'filtre : _wpnonce en corps de formulaire → 400' );
$r         = new WP_REST_Request();
$r->origin = 'https://autre.exemple';
verifie( 403 === statut( $C::filtrer_avant( null, null, $r ) ), 'filtre : autre origine → 403' );
$r       = new WP_REST_Request();
$r->body = '{' . str_repeat( ' ', 2000 ) . '}';
verifie( 413 === statut( $C::filtrer_avant( null, null, $r ) ), 'filtre : corps trop grand → 413' );
$r     = new WP_REST_Request();
$r->ct = '';
verifie( 415 === statut( $C::filtrer_avant( null, null, $r ) ), 'filtre : sans Content-Type → 415' );

$transients = array();
$lignes     = array();
$r          = new WP_REST_Request();
$r->body    = json_encode( array( 'type' => 'erreur', 'plugin' => 'ai-engine-audits', 'source' => 'admin.js', 'ligne' => 3, 'page' => 'admin', 'ecran' => 'ai-engine-elevatio-documents' ) );
$rep        = $C::recevoir( $r );
verifie( 204 === statut( $rep ) && null === $rep->data, 'recevoir : 204 sans corps' );
verifie( 1 === count( $lignes ), 'recevoir : une ligne R4' );
$l0 = $lignes[0] ?? array();
verifie( 'navigateur' === ( $l0['service'] ?? null ) && 'client_js_erreur' === ( $l0['code'] ?? null ), 'ligne : service navigateur, code client_js_erreur' );
verifie( 7 === ( $l0['compte'] ?? null ) && 'admin.js' === ( $l0['source'] ?? null ) && 3 === ( $l0['ligne'] ?? null ), 'ligne : compte, source, ligne' );
verifie( 'ai-engine-elevatio-documents' === ( $l0['ecran'] ?? null ), 'ligne : écran non masqué par R4' );
verifie( ! isset( $l0['champs_refuses'] ) && ! isset( $l0['type'] ), 'ligne : aucun champ refusé, pas de type' );

$lignes  = array();
$r->body = '{"type":"erreur","message":"secret"}';
verifie( 400 === statut( $C::recevoir( $r ) ) && array() === $lignes, 'recevoir : clé inconnue → 400, rien journalisé' );
$r->body = '{"type":';
verifie( 400 === statut( $C::recevoir( $r ) ) && array() === $lignes, 'recevoir : JSON invalide → 400' );
$r->body = '"erreur"';
verifie( 400 === statut( $C::recevoir( $r ) ), 'recevoir : JSON scalaire → 400' );
$r->body = '{"type":"erreur","plugin":{"a":{"b":{"c":1}}}}';
verifie( 400 === statut( $C::recevoir( $r ) ), 'recevoir : profondeur excessive → 400' );

$transients = array();
$lignes     = array();
$r->body    = '{"type":"rejet"}';
for ( $i = 0; $i < 12; $i++ ) {
	$rep = $C::recevoir( $r );
}
verifie( 429 === statut( $rep ), 'recevoir : 12e envoi → 429' );
$alertes = array_values( array_filter( $lignes, static function ( $l ) { return 'client_js_debit_depasse' === ( $l['code'] ?? '' ); } ) );
verifie( 1 === count( $alertes ) && 7 === ( $alertes[0]['compte'] ?? null ) && 'compte' === ( $alertes[0]['portee'] ?? null ), 'recevoir : une seule ligne de dépassement, avec compte et portée' );
verifie( 11 === count( $lignes ), 'recevoir : 10 lignes rejet + 1 alerte' );

if ( $echecs > 0 ) {
	echo "[KO] collecte R6 : {$echecs}/{$n} en échec\n";
	exit( 1 );
}
echo "[OK] collecte R6 : {$n} vérifications\n";
