<?php
if ( PHP_SAPI !== 'cli' ) { exit; } // test CLI seulement, jamais servi par le web (ai-engine-tools#17, L10)
/**
 * Tests de eai_ml_avertir_borne() (ai-engine-tools#17, L6). Sans WordPress, sans dépendance.
 * Usage : php tests/test-journal-borne.php  → rc 0 si tout passe.
 */

define( 'ABSPATH', __DIR__ );
define( 'HOUR_IN_SECONDS', 3600 );

$transients = array();
$durees     = array();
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
function wp_json_encode( $valeur ) {
	return json_encode( $valeur );
}

require __DIR__ . '/../includes/class-journal-r4.php';
require __DIR__ . '/../includes/journal-borne.php';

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

// 1. Premier appel : une ligne, niveau avertissement, champs conservés.
eai_ml_avertir_borne( 'multilang_dependance_absente', 'eai_ml_init', array( 'dependance' => 'polylang' ) );
verifie( 1 === count( $lignes ), 'premier appel : une ligne' );
verifie( 'multilang_dependance_absente' === ( $lignes[0]['code'] ?? null ), 'code transmis' );
verifie( 'ai-engine-multilang' === ( $lignes[0]['service'] ?? null ), 'service multilang' );
verifie( 'polylang' === ( $lignes[0]['dependance'] ?? null ), 'champ dependance conservé' );
verifie( false === stripos( (string) ( $lignes[0]['niveau'] ?? '' ), 'err' ), 'niveau avertissement par défaut' );

// 2. Même code, mêmes champs : rien de plus (borné).
for ( $i = 0; $i < 50; $i++ ) {
	eai_ml_avertir_borne( 'multilang_dependance_absente', 'eai_ml_init', array( 'dependance' => 'polylang' ) );
}
verifie( 1 === count( $lignes ), '50 répétitions : toujours une ligne' );

// 3. Mêmes code, autres champs : clé distincte, une ligne de plus.
eai_ml_avertir_borne( 'multilang_dependance_absente', 'eai_ml_init', array( 'dependance' => 'ai_engine' ) );
verifie( 2 === count( $lignes ), 'autre dépendance : nouvelle ligne' );

// 4. Durée de la borne : une heure.
verifie( array( 3600 ) === array_values( array_unique( $durees ) ), 'borne d\'une heure' );

// 5. Niveau erreur sur demande.
eai_ml_avertir_borne( 'multilang_script_absent', 'm', array( 'fichier' => 'x.min.js' ), true );
verifie( 3 === count( $lignes ), 'script absent : une ligne' );
verifie( false !== stripos( (string) ( $lignes[2]['niveau'] ?? '' ), 'err' ), 'niveau erreur demandé' );

// 6. Borne expirée (transient effacé) : une ligne de nouveau.
$transients = array();
eai_ml_avertir_borne( 'multilang_dependance_absente', 'eai_ml_init', array( 'dependance' => 'polylang' ) );
verifie( 4 === count( $lignes ), 'après expiration : nouvelle ligne' );

/** Bilan lu par fonction : les compteurs sont modifiés par verifie() via global. */
function bilan(): array {
	global $echecs, $n;
	return array( (int) $echecs, (int) $n );
}
list( $nb_echecs, $nb_total ) = bilan();
echo $nb_echecs > 0 ? "[KO] journal borné : {$nb_echecs}/{$nb_total} en échec\n" : "[OK] journal borné : {$nb_total} vérifications\n";
exit( $nb_echecs > 0 ? 1 : 0 );
