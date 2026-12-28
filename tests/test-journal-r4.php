<?php
if ( PHP_SAPI !== 'cli' ) { exit; } // test CLI seulement, jamais servi par le web (ai-engine-tools#17, L10)
/**
 * Tests du journal R4 commun (ai-engine-tools#17, lot L3). Sans WordPress, sans dépendance.
 * Usage : php tests/test-journal-r4.php [chemin/vers/class-journal-r4.php]  → rc 0 si tout passe.
 */

$source = isset( $argv[1] ) ? $argv[1] : __DIR__ . '/../includes/class-journal-r4.php';
require $source;

$lignes = array();
Elevatio_Journal_R4_V1::definir_ecrivain(
	static function ( string $ligne ) use ( &$lignes ) {
		$lignes[] = $ligne;
	}
);

$echecs = 0;
$total  = 0;
function verifier( bool $ok, string $nom ): void {
	global $echecs, $total;
	$total++;
	if ( ! $ok ) {
		$echecs++;
		fwrite( STDERR, "[KO] $nom\n" );
	}
}
function derniere( array $lignes ): array {
	$d = json_decode( end( $lignes ), true );
	return is_array( $d ) ? $d : array();
}

// Valeurs factices fabriquées pour le test : aucune n'est un vrai secret.
$faux_jeton   = str_repeat( 'Ab9', 15 );
$faux_jwt     = 'eyJhbGciOiJIUzI1NiJ9.eyJzdWIiOiJ0ZXN0In0.c2lnbmF0dXJlZmF1c3Nl';
$faux_mdp     = 'mdp-factice-' . 'NE-DOIT-PAS-SORTIR';
$faux_courriel = 'personne.test@exemple.invalid';

function echoue_avec_argument( string $mot_de_passe ): void {
	throw new RuntimeException( 'connexion refusée' );
}
function relance_logique( string $message, Throwable $precedente ): void {
	throw new LogicException( $message, 0, $precedente );
}

$j = Elevatio_Journal_R4_V1::pour( 'ai-engine-test' );

// 1. Erreur avec exception chaînée.
try {
	try {
		echoue_avec_argument( $faux_mdp );
	} catch ( RuntimeException $e ) {
		relance_logique(
			"échec pour $faux_courriel\nligne injectée \e[31mrouge\e[0m https://exemple.invalid/reset?token=$faux_jeton#frag Bearer $faux_jeton $faux_jwt",
			$e
		);
	}
} catch ( LogicException $e ) {
	$j->erreur( 'test_echec_connexion', 'test::cas1', $e, array( 'audit_id' => 42, 'nombre' => 3, 'description_courte' => 'ok' ) );
}
$brut = end( $lignes );
$l    = derniere( $lignes );
verifier( 1 === count( $lignes ), 'une seule écriture' );
verifier( false === strpos( $brut, "\n" ), 'une seule ligne physique' );
foreach ( array( 'ts', 'niveau', 'service', 'env', 'code', 'ou', 'correlation', 'cause' ) as $champ ) {
	verifier( isset( $l[ $champ ] ), "champ R4 présent : $champ" );
}
verifier( 'error' === $l['niveau'] && 'ai-engine-test' === $l['service'] && 'test_echec_connexion' === $l['code'], 'niveau, service, code' );
verifier( 'inconnu' === $l['env'], 'env sans WordPress = inconnu' );
verifier( 1 === preg_match( '/^\d{4}-\d\d-\d\dT\d\d:\d\d:\d\d\.\d{3}Z$/', $l['ts'] ), 'ts ISO 8601 UTC ms' );
verifier( 'LogicException' === $l['cause']['type'], 'cause.type' );
verifier( isset( $l['cause']['pile'] ) && count( $l['cause']['pile'] ) > 0, 'pile présente en error' );
verifier( isset( $l['cause']['precedentes'][0]['type'] ) && 'RuntimeException' === $l['cause']['precedentes'][0]['type'], 'chaîne des causes' );
verifier( false === strpos( $brut, $faux_mdp ), 'argument de fonction absent de la pile' );
verifier( false === strpos( $brut, $faux_jeton ), 'jeton masqué (query, Bearer, chaîne longue)' );
verifier( false === strpos( $brut, $faux_jwt ) && false === strpos( $brut, 'eyJhbGci' ), 'JWT masqué' );
verifier( false === strpos( $brut, $faux_courriel ), 'courriel masqué' );
verifier( false === strpos( $brut, '?token' ) && false === strpos( $brut, '#frag' ), 'URL sans query ni fragment' );
verifier( false !== strpos( $l['cause']['message'], 'https://exemple.invalid/reset' ), 'URL gardée sans sa query' );
verifier( false === strpos( $brut, "\e" ) && false === strpos( $brut, '\u001b' ), 'séquences ANSI retirées' );
verifier( false === strpos( $l['cause']['message'], "\n" ), 'retour à la ligne neutralisé dans le message' );
verifier( 42 === $l['audit_id'] && 3 === $l['nombre'] && 'ok' === $l['description_courte'], 'champs nommés admis (nombre, description_courte)' );
verifier( ! isset( $l['champs_refuses'] ), 'aucun refus quand tout est admis' );
$c1 = $l['correlation'];

// 2. Champs refusés : noms interdits, réservés, mal formés ; valeurs non scalaires.
$j->avertissement(
	'test_champs',
	'test::cas2',
	null,
	array(
		'cookie'       => 'x',
		'user_email'   => $faux_courriel,
		'nom_fichier'  => 'a.txt',
		'code'         => 'ecrase',
		'Headers'      => 'x',
		'api_key_hash' => 'x',
		'requete'      => 'x',
		'tableau'      => array( 'secret' => $faux_mdp ),
		'objet'        => new stdClass(),
		'bot_id'       => 7,
	)
);
$brut = end( $lignes );
$l    = derniere( $lignes );
verifier( 'warn' === $l['niveau'] && ! isset( $l['cause'] ), 'warn sans cause' );
verifier( 7 === $l['bot_id'], 'bot_id admis' );
verifier( 'test_champs' === $l['code'], 'un champ ne peut pas écraser code' );
foreach ( array( 'cookie', 'user_email', 'nom_fichier', 'Headers', 'api_key_hash', 'requete' ) as $refuse ) {
	verifier( ! array_key_exists( $refuse, $l ), "champ refusé : $refuse" );
}
verifier( 7 === $l['champs_refuses'], 'compte des refus (7 noms)' );
verifier( '<refusé:array>' === $l['tableau'] && '<refusé:object>' === $l['objet'], 'valeur non scalaire refusée' );
verifier( false === strpos( $brut, $faux_mdp ) && false === strpos( $brut, $faux_courriel ), 'aucune valeur refusée ne sort' );
verifier( $c1 === $l['correlation'], 'corrélation stable dans la même exécution' );

// 3. Avertissement avec exception : pas de pile.
$j->avertissement( 'test_warn', 'test::cas3', new RuntimeException( 'x' ) );
$l = derniere( $lignes );
verifier( isset( $l['cause']['type'] ) && ! isset( $l['cause']['pile'] ), 'warn : cause sans pile' );

// 4. Code et service invalides.
$j->erreur( 'Code Libre !', 'test::cas4' );
verifier( 'code_invalide' === derniere( $lignes )['code'], 'code invalide remplacé' );
Elevatio_Journal_R4_V1::pour( 'Service Libre' )->erreur( 'x', 'y' );
verifier( 'service_invalide' === derniere( $lignes )['service'], 'service invalide remplacé' );

// 5. Texte libre (pont des anciens helpers), coupe UTF-8 sûre.
$j->erreur_texte( 'test_non_code', 'test::cas5', str_repeat( 'é', 400 ) . " $faux_courriel" );
$brut = end( $lignes );
$l    = derniere( $lignes );
verifier( isset( $l['detail'] ) && strlen( $l['detail'] ) <= Elevatio_Journal_R4_V1::MAX_MESSAGE + 3, 'detail borné' );
verifier( 1 === preg_match( '//u', $l['detail'] ) && false === strpos( $brut, '\ufffd' ), 'detail reste de l UTF-8 valide' );
verifier( false === strpos( $brut, $faux_courriel ), 'detail masqué' );

// 6. Corrélation : X-Request-Id bien formé repris, mal formé ignoré.
Elevatio_Journal_R4_V1::reinitialiser_correlation();
$_SERVER['HTTP_X_REQUEST_ID'] = 'abc-12345678-def';
verifier( 'abc-12345678-def' === Elevatio_Journal_R4_V1::correlation(), 'X-Request-Id repris' );
Elevatio_Journal_R4_V1::reinitialiser_correlation();
$_SERVER['HTTP_X_REQUEST_ID'] = "x\nfausse-ligne";
verifier( 1 === preg_match( '/^[0-9a-f]{16}$/', Elevatio_Journal_R4_V1::correlation() ), 'X-Request-Id mal formé ignoré' );

// 6 bis. appelant() : nomme la fonction qui a appelé le helper, sans lire les arguments.
function helper_ancien_style( $m ) {
	return Elevatio_Journal_R4_V1::appelant();
}
class Appelant_Test {
	public function agir() {
		return helper_ancien_style( 'x' );
	}
}
verifier( 'Appelant_Test::agir' === ( new Appelant_Test() )->agir(), 'appelant() = méthode appelante' );
verifier( 'global' === helper_ancien_style( 'x' ), 'appelant() hors fonction = global' );

// 6 ter. json_tableau() (lot L5) : R1 pour json_decode, jamais le texte au journal.
$avant = count( $lignes );
verifier( array( 'a' => 1 ) === $j->json_tableau( '{"a":1}', 'test::json' ), 'json_tableau : objet décodé' );
verifier( array() === $j->json_tableau( null, 'test::json' ), 'json_tableau : null = tableau vide' );
verifier( array() === $j->json_tableau( '', 'test::json' ), 'json_tableau : vide = tableau vide' );
verifier( array() === $j->json_tableau( 'null', 'test::json' ), 'json_tableau : « null » = tableau vide' );
verifier( array( 2 ) === $j->json_tableau( array( 2 ), 'test::json' ), 'json_tableau : tableau déjà décodé rendu tel quel' );
verifier( count( $lignes ) === $avant, 'json_tableau : aucune ligne sur les cas valides' );
verifier( null === $j->json_tableau( '{"courriel":"' . $faux_courriel . '"', 'test::json', 'test_json_casse', array( 'audit_id' => 7 ) ), 'json_tableau : JSON cassé = null' );
$d = derniere( $lignes );
verifier( count( $lignes ) === $avant + 1, 'json_tableau : une ligne sur JSON cassé' );
verifier( 'warn' === ( $d['niveau'] ?? '' ) && 'test_json_casse' === ( $d['code'] ?? '' ) && 7 === ( $d['audit_id'] ?? 0 ), 'json_tableau : warn, code et champ' );
verifier( false === strpos( (string) end( $lignes ), 'exemple.invalid' ), 'json_tableau : le texte du JSON ne sort pas' );
verifier( '' !== (string) ( $d['detail'] ?? '' ), 'json_tableau : raison du rejet en detail' );
verifier( null === $j->json_tableau( '"chaine"', 'test::json' ), 'json_tableau : scalaire JSON = null' );
verifier( null === $j->json_tableau( 42, 'test::json' ), 'json_tableau : type non texte = null' );
verifier( count( $lignes ) === $avant + 3, 'json_tableau : une ligne par rejet' );

// 6 quater. echec_bdd() (lot L5) : R1 pour $wpdb, sans le texte de last_error.
$avant = count( $lignes );
verifier( false === $j->echec_bdd( 1, 'test_bdd', 'test::bdd' ), 'echec_bdd : 1 ligne touchée = succès' );
verifier( false === $j->echec_bdd( 0, 'test_bdd', 'test::bdd' ), 'echec_bdd : 0 ligne touchée = succès' );
verifier( count( $lignes ) === $avant, 'echec_bdd : aucune ligne sur succès' );
$GLOBALS['wpdb'] = (object) array( 'last_error' => "Duplicate entry '$faux_courriel' for key 'x'", 'dbh' => null );
verifier( true === $j->echec_bdd( false, 'test_bdd_echec', 'test::bdd', array( 'audit_id' => 9 ) ), 'echec_bdd : false = échec' );
$d = derniere( $lignes );
verifier( 'error' === ( $d['niveau'] ?? '' ) && 'test_bdd_echec' === ( $d['code'] ?? '' ) && 9 === ( $d['audit_id'] ?? 0 ), 'echec_bdd : error, code et champ' );
verifier( false === strpos( (string) end( $lignes ), 'exemple.invalid' ) && false === strpos( (string) end( $lignes ), 'Duplicate' ), 'echec_bdd : last_error ne sort pas' );
unset( $GLOBALS['wpdb'] );

// 7. Chaque écriture = exactement une ligne JSON valide.
foreach ( $lignes as $i => $ligne ) {
	verifier( false === strpos( $ligne, "\n" ) && is_array( json_decode( $ligne, true ) ), "ligne $i : JSON sur une ligne" );
}

/** Bilan lu par fonction : les compteurs sont modifiés par verifier() via global. */
function bilan(): array {
	global $echecs, $total;
	return array( (int) $echecs, (int) $total );
}
list( $nb_echecs, $nb_total ) = bilan();
echo $nb_echecs > 0 ? "[ERR] code=journal_r4_tests_ko echecs=$nb_echecs/$nb_total\n" : "[OK] journal R4 : $nb_total vérifications\n";
exit( $nb_echecs > 0 ? 1 : 0 );
