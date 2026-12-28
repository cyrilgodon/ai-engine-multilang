<?php
/**
 * Tests du filet des filtres d'un tiers (ai-engine-tools#17, lot L10 D3). Sans WordPress.
 * Usage : php tests/test-filet-tiers.php [class-journal-r4.php] [class-filet-tiers.php]  → rc 0 si tout passe.
 */

if ( 'cli' !== PHP_SAPI ) {
	exit; // Jamais par HTTP : le dossier tests/ peut partir dans le zip du plugin.
}

$journal = isset( $argv[1] ) ? $argv[1] : __DIR__ . '/../includes/class-journal-r4.php';
$filet   = isset( $argv[2] ) ? $argv[2] : __DIR__ . '/../includes/class-filet-tiers.php';
require $journal;
require $filet;

if ( ! class_exists( 'WPDieException', false ) ) {
	/** Levée par wp_die() sous les tests WordPress (absente des stubs PHPStan). */
	class WPDieException extends \Exception {}
}

$lignes = array();
Elevatio_Journal_R4_V1::definir_ecrivain(
	static function ( string $ligne ) use ( &$lignes ) {
		$lignes[] = $ligne;
	}
);
function tiers_lignes(): array {
	global $lignes;
	return (array) $lignes;
}
function tiers_vider(): void {
	global $lignes;
	$lignes = array();
}
function tiers_derniere(): array {
	$l = tiers_lignes();
	$d = json_decode( (string) end( $l ), true );
	return is_array( $d ) ? $d : array();
}

$echecs = 0;
$total  = 0;
function verifier( bool $ok, string $nom ): void {
	global $echecs, $total;
	$total++;
	if ( ! $ok ) {
		$echecs++;
		echo '[KO] ' . $nom . "\n";
	}
}

/** Filtres de test : un objet, comme les handlers réels. */
final class Filtres_Test {
	public function ajoute( string $s, $autre = null ): string {
		return $s . '+' . ( null === $autre ? '' : (string) $autre );
	}
	public function leve( string $s ): string {
		throw new \RuntimeException( 'contenu de conversation sensible', 42 );
	}
	public function leve_type( $s ) {
		throw new \TypeError( 'contenu' );
	}
	public function repli( string $s ): string {
		return 'générique';
	}
	public function repli_leve( string $s ): string {
		throw new \LogicException( 'repli cassé aussi' );
	}
	public function sortie_wp( string $s ): string {
		throw new \WPDieException( 'sortie' );
	}
	public function quatre( $a, $b, $c, $d ): string {
		return $a . $b . $c . $d;
	}
}
$t = new Filtres_Test();

// 1. Sans levée : résultat du handler, tous les arguments transmis, aucune ligne.
tiers_vider();
$f = Elevatio_Filet_Tiers_V1::filtre( 'ai-engine-elevatio', array( $t, 'ajoute' ) );
verifier( 'a+b' === $f( 'a', 'b' ), 'sans levée : résultat du handler, 2 arguments transmis' );
verifier( 'abcd' === Elevatio_Filet_Tiers_V1::filtre( 's', array( $t, 'quatre' ) )( 'a', 'b', 'c', 'd' ), '4 arguments transmis (mwai_chatbot_reply)' );
verifier( 0 === count( tiers_lignes() ), 'sans levée : aucune ligne de journal' );
verifier( 'a+b' === call_user_func_array( $f, array( 'a', 'b' ) ), 'l\'enveloppe est appelable comme WP_Hook l\'appelle' );
verifier( array( $t, 'ajoute' ) === $f->cible(), 'cible() rend le handler (débogueur de prompts, pipeline)' );

// 2. Levée sans repli : entrée rendue inchangée, une ligne R4 sans le message.
tiers_vider();
$f = Elevatio_Filet_Tiers_V1::filtre( 'ai-engine-elevatio', array( $t, 'leve' ) );
verifier( 'entrée' === $f( 'entrée', 'x' ), 'levée sans repli : 1er argument rendu inchangé' );
$l = tiers_derniere();
verifier( 1 === count( tiers_lignes() ), 'levée : une ligne R4, une seule' );
verifier( 'filtre_exception_non_traitee' === ( $l['code'] ?? '' ) && 'error' === ( $l['niveau'] ?? '' ), 'ligne R4 : code et niveau erreur' );
verifier( 'Filtres_Test::leve' === ( $l['ou'] ?? '' ), 'ligne R4 : ou = nom du handler' );
verifier( 'RuntimeException' === ( $l['classe_exception'] ?? '' ) && 42 === ( $l['code_exception'] ?? null ), 'ligne R4 : classe et code de l\'exception' );
$brut = implode( "\n", tiers_lignes() );
verifier( false === strpos( $brut, 'sensible' ) && false === strpos( $brut, 'conversation' ), 'ligne R4 : jamais le message de l\'exception' );
verifier( ! isset( $l['cause'] ), 'ligne R4 : pas de cause (elle porterait le message)' );

// 3. Levée d'une Error (pas Exception) : attrapée aussi.
tiers_vider();
verifier( 'e' === Elevatio_Filet_Tiers_V1::filtre( 's', array( $t, 'leve_type' ) )( 'e' ), 'TypeError attrapée, entrée rendue' );
verifier( 'TypeError' === ( tiers_derniere()['classe_exception'] ?? '' ), 'TypeError journalisée' );

// 4. Repli donné : sa valeur, jamais l'entrée (message brut du fournisseur).
tiers_vider();
$f = Elevatio_Filet_Tiers_V1::filtre( 'ai-engine-elevatio', array( $t, 'leve' ), array( $t, 'repli' ) );
verifier( 'générique' === $f( 'message brut du fournisseur' ), 'repli donné : sa valeur est rendue' );
verifier( 1 === count( tiers_lignes() ), 'repli donné : une seule ligne (celle du handler)' );

// 5. Repli qui lève : entrée rendue, deux lignes.
tiers_vider();
$f = Elevatio_Filet_Tiers_V1::filtre( 'ai-engine-elevatio', array( $t, 'leve' ), array( $t, 'repli_leve' ) );
verifier( 'entrée' === $f( 'entrée' ), 'repli qui lève : entrée rendue' );
verifier( 2 === count( tiers_lignes() ) && 'filtre_repli_exception' === ( tiers_derniere()['code'] ?? '' ), 'repli qui lève : seconde ligne filtre_repli_exception' );

// 6. Sortie wp_die relancée, rien au journal.
tiers_vider();
$relancee = false;
try {
	Elevatio_Filet_Tiers_V1::filtre( 's', array( $t, 'sortie_wp' ) )( 'x' );
} catch ( \WPDieException $e ) {
	$relancee = true;
}
verifier( $relancee && 0 === count( tiers_lignes() ), 'sortie wp_die relancée, aucune ligne' );

// 7. Handler non appelable : journalisé, entrée rendue ; filtre sans argument : null.
tiers_vider();
verifier( 'x' === Elevatio_Filet_Tiers_V1::filtre( 's', 'fonction_qui_n_existe_pas_l10' )( 'x' ), 'handler non appelable : entrée rendue' );
verifier( 'LogicException' === ( tiers_derniere()['classe_exception'] ?? '' ), 'handler non appelable : journalisé' );
verifier( null === Elevatio_Filet_Tiers_V1::filtre( 's', array( $t, 'leve' ) )(), 'sans argument : null, sans avertissement' );

// 8. Closure : nommée « closure ».
tiers_vider();
Elevatio_Filet_Tiers_V1::filtre(
	's',
	static function ( $x ) {
		throw new \RuntimeException( 'x' );
	}
)( 1 );
verifier( 'closure' === ( tiers_derniere()['ou'] ?? '' ), 'closure : ou = closure' );

/** @return array{0:int,1:int} échecs et total, lus hors de la portée globale (PHPStan). */
function tiers_bilan(): array {
	global $echecs, $total;
	return array( (int) $echecs, (int) $total );
}
list( $nb_echecs, $nb_total ) = tiers_bilan();
if ( $nb_echecs > 0 ) {
	echo '[KO] filet tiers : ' . $nb_echecs . '/' . $nb_total . " en échec\n";
	exit( 1 );
}
echo '[OK] filet tiers : ' . $nb_total . " vérifications\n";
