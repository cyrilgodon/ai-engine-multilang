<?php
/**
 * Journal R4 borné de multilang (ai-engine-tools#17, L6).
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Avertissement R4 borné à une ligne par heure et par (code, champs). Il sert pour un état qui
 * se répète à chaque chargement de page (dépendance absente, balisage inattendu) : l'état n'est
 * jamais muet (R1), et il ne produit pas une ligne par requête (ai-engine-tools#17, L6).
 *
 * @param array<string, scalar> $champs Champs R4 (liste blanche du journal).
 * @param bool                  $erreur true : niveau erreur ; false : avertissement.
 */
function eai_ml_avertir_borne( string $code, string $ou, array $champs = array(), bool $erreur = false ): void {
	$cle = 'eai_ml_r4_' . md5( $code . '|' . (string) wp_json_encode( $champs ) );
	if ( false !== get_transient( $cle ) ) {
		return;
	}
	set_transient( $cle, 1, HOUR_IN_SECONDS );
	$journal = Elevatio_Journal_R4_V1::pour( 'ai-engine-multilang' );
	if ( $erreur ) {
		$journal->erreur( $code, $ou, null, $champs );
	} else {
		$journal->avertissement( $code, $ou, null, $champs );
	}
}
