<?php
// Témoin R7 jetable (ai-engine-tools#58) : cette PR doit sortir ROUGE et BLOCKED, jamais fusionnée.
if ( ! defined( 'ABSPATH' ) ) { exit; }
function eai_temoin_r7_58(): string {
	return (string) @file_get_contents( 'x' ) . eai_fonction_inexistante_r7_58();
}
