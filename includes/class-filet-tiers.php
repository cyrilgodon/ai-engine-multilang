<?php
/**
 * Filet R3 des filtres posés sur les hooks d'un tiers (AI Engine : mwai_*, mwainotif_*) :
 * ai-engine-tools#17, lot L10 (D3). Spec : docs/spec-l10-reste-17.md (dépôt ai-engine-tools).
 *
 * Un filtre qui lève ne doit ni casser la chaîne du tiers (Elevatio_Filet_R5_V1::observateur rend
 * null), ni exposer ce que son traitement devait cacher (message brut du fournisseur, balise interne).
 * Sur Throwable : journal R4 SANS le message (classe et code seulement : un filtre IA voit du contenu
 * de conversation), puis repli : $repli( ...$args ) s'il est donné, sinon le 1er argument inchangé.
 * Les sorties wp_die (exceptions de test ou de gestionnaire dédié) sont relancées.
 *
 * RÈGLE : ce filet est pour des TRANSFORMATIONS. Une garde d'accès (quota, droit) ne passe jamais
 * par lui : elle doit échouer fermée, alors que ce filet échoue ouvert.
 *
 * Usage :
 *   add_filter( 'mwai_ai_instructions', Elevatio_Filet_Tiers_V1::filtre( 'ai-engine-elevatio', array( $this, 'h' ) ), 900, 2 );
 *   add_filter( 'mwai_ai_exception', Elevatio_Filet_Tiers_V1::filtre( 'ai-engine-elevatio', array( $this, 'h' ), array( $this, 'repli' ) ), 10, 1 );
 * Un lecteur de $wp_filter déballe la cible : is_object( $f ) && method_exists( $f, 'cible' ) ? $f->cible() : $f.
 *
 * COPIE IDENTIQUE dans chaque plugin qui filtre un hook d'AI Engine (source canonique :
 * ai-engine-elevatio-project, ai-engine-elevatio/includes/class-filet-tiers.php). Requiert
 * class-journal-r4.php. API publique figée (verif-erreurs.sh) : évolution = nouvelle classe _V2. PHP >= 7.4.
 */

if ( ! class_exists( 'Elevatio_Filet_Tiers_V1', false ) ) {
	final class Elevatio_Filet_Tiers_V1 {

		/** @var string */
		private $service;
		/** @var mixed */
		private $handler;
		/** @var mixed */
		private $repli;

		/**
		 * @param mixed $handler Callback du filtre.
		 * @param mixed $repli   Callback de repli (mêmes arguments), ou null : 1er argument inchangé.
		 */
		public static function filtre( string $service, $handler, $repli = null ): self {
			return new self( $service, $handler, $repli );
		}

		/**
		 * @param mixed $handler
		 * @param mixed $repli
		 */
		private function __construct( string $service, $handler, $repli ) {
			$this->service = $service;
			$this->handler = $handler;
			$this->repli   = $repli;
		}

		/**
		 * @param mixed ...$args
		 * @return mixed
		 */
		public function __invoke( ...$args ) {
			try {
				return self::appeler( $this->handler, $args );
			} catch ( \Throwable $e ) {
				self::relancer_si_sortie_wp( $e );
				$this->journaliser( 'filtre_exception_non_traitee', $e );
			}
			$entree = array_key_exists( 0, $args ) ? $args[0] : null;
			if ( null === $this->repli ) {
				return $entree;
			}
			try {
				return self::appeler( $this->repli, $args );
			} catch ( \Throwable $e ) {
				self::relancer_si_sortie_wp( $e );
				$this->journaliser( 'filtre_repli_exception', $e );
			}
			return $entree;
		}

		/** @return mixed Le handler enveloppé (débogueur de prompts, pipeline). */
		public function cible() {
			return $this->handler;
		}

		/**
		 * @param mixed $handler
		 * @return mixed
		 */
		private static function appeler( $handler, array $args ) {
			if ( ! is_callable( $handler ) ) {
				throw new \LogicException( 'handler non appelable' );
			}
			return call_user_func_array( $handler, $args );
		}

		private function journaliser( string $code, \Throwable $e ): void {
			Elevatio_Journal_R4_V1::pour( $this->service )->erreur(
				$code,
				self::nom( $this->handler ),
				null,
				array(
					'entree'           => 'filtre',
					'classe_exception' => get_class( $e ),
					'code_exception'   => is_int( $e->getCode() ) ? $e->getCode() : 0,
				)
			);
		}

		/** wp_die() en test ou sous un gestionnaire dédié lève une exception : ce n'est pas une erreur. */
		private static function relancer_si_sortie_wp( \Throwable $e ): void {
			$sortie_wp = false; // drapeau : is_a() ne doit pas rétrécir $e vers une classe inconnue hors WordPress (PHPStan)
			foreach ( array( 'WPDieException', 'WPAjaxDieContinueException', 'WPAjaxDieStopException' ) as $classe ) {
				$sortie_wp = $sortie_wp || is_a( $e, $classe );
			}
			if ( $sortie_wp ) {
				throw $e;
			}
		}

		/** @param mixed $handler */
		private static function nom( $handler ): string {
			if ( is_string( $handler ) ) {
				return $handler;
			}
			if ( is_array( $handler ) && 2 === count( $handler ) ) {
				$cible = reset( $handler );
				$nom   = is_object( $cible ) ? get_class( $cible ) : (string) $cible;
				return $nom . '::' . (string) end( $handler );
			}
			return $handler instanceof \Closure ? 'closure' : 'inconnu';
		}
	}
}
