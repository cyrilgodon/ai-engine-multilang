<?php
// Témoin R7 jetable (ai-engine-tools#17 §4) : cette PR doit sortir ROUGE et ne sera jamais mergée.
if ( ! defined( 'ABSPATH' ) ) { exit; }
function eai_temoin_r7_17(): string {
	return (string) @file_get_contents( 'x' ) . eai_fonction_inexistante_r7();
}
