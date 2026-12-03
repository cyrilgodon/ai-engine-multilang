<?php
/**
 * Journal d'erreurs R4 commun aux plugins AI Engine (ai-engine-tools#17, lot L3).
 *
 * Standard gestion des erreurs v0.1.2, R4 : une erreur = UNE ligne JSON qui porte
 * ts, niveau, service, env, code, ou, correlation, cause, plus des champs ajoutés PAR NOM.
 *
 * - Liste blanche : aucun objet arbitraire n'est sérialisé (ni requête, ni réponse, ni
 *   config, ni exception entière). Un champ ajouté doit avoir un nom simple, hors liste
 *   des noms interdits (cookie, authorization, token, email…), et une valeur scalaire.
 * - cause = type + message masqué + pile (fichier:ligne fonction, JAMAIS les arguments),
 *   chaîne des exceptions précédentes comprise.
 * - Neutralisation à l'écriture : retours à la ligne, caractères de contrôle, ANSI ;
 *   URL sans query string ni fragment ; courriels, jetons Bearer, JWT et longues chaînes
 *   opaques masqués.
 *
 * COPIE IDENTIQUE dans chaque plugin (source canonique : ai-engine-elevatio-project,
 * ai-engine-elevatio/includes/class-journal-r4.php). Le nom de classe est versionné :
 * le premier plugin chargé la définit, les autres réutilisent la même. Toute évolution
 * incompatible = nouvelle classe _V2, jamais une modification en place.
 *
 * Usage :
 *   $journal = Elevatio_Journal_R4_V1::pour( 'ai-engine-audits' );
 *   $journal->erreur( 'audit_execution_echec', __METHOD__, $e, array( 'audit_id' => $id ) );
 *   $journal->avertissement( 'audit_reponse_vide', __METHOD__, null, array( 'audit_id' => $id ) );
 *   Elevatio_Journal_R4_V1::correlation(); // id à rendre à l'appelant (R5)
 *   $tableau = $journal->json_tableau( $ligne->extra, __METHOD__ ) ?? array(); // R1 json_decode
 *   if ( $journal->echec_bdd( $wpdb->insert( $table, $donnees ), 'x_insert_echec', __METHOD__ ) ) { return false; }
 *
 * PHP >= 7.4, sans mbstring obligatoire.
 */

if ( ! class_exists( 'Elevatio_Journal_R4_V1', false ) ) {

	final class Elevatio_Journal_R4_V1 {

		/** Champs imposés par R4 : un champ ajouté ne peut pas les écraser. */
		const CHAMPS_R4 = array( 'ts', 'niveau', 'service', 'env', 'code', 'ou', 'correlation', 'cause', 'detail', 'champs_refuses' );

		/** Fragments interdits n'importe où dans le nom d'un champ ajouté (R4, « ne s'écrivent jamais »). */
		const FRAGMENTS_INTERDITS = '/(cookie|authori[sz]|token|jeton|jwt|bearer|passw|mot_?de_?passe|secret|api_?key|session|csrf|nonce|dsn|header|entete|payload|email|courriel|phone|telephone)/';

		/** Mots courts interdits comme SEGMENT du nom (séparé par « _ ») : « nom_fichier » refusé, « nombre » admis. */
		const SEGMENTS_INTERDITS = array( 'ip', 'tel', 'nom', 'prenom', 'name', 'key', 'cle', 'url', 'uri', 'body', 'corps', 'mail', 'query', 'requete', 'reponse', 'request', 'response', 'config', 'env', 'contenu', 'content', 'message', 'prompt' );

		const MAX_MESSAGE = 300;
		const MAX_VALEUR  = 120;
		const MAX_PILE    = 15;
		const MAX_CAUSES  = 5;
		const MAX_CHAMPS  = 20;

		/** @var array<string, Elevatio_Journal_R4_V1> */
		private static $instances = array();

		/** @var string|null */
		private static $correlation = null;

		/** @var callable|null Écrivain substituable (tests) ; défaut : error_log. */
		private static $ecrivain = null;

		/** @var string */
		private $service;

		private function __construct( string $service ) {
			$this->service = self::code_valide( $service, 'service_invalide' );
		}

		/** Journal d'un service (slug du plugin). */
		public static function pour( string $service ): self {
			if ( ! isset( self::$instances[ $service ] ) ) {
				self::$instances[ $service ] = new self( $service );
			}
			return self::$instances[ $service ];
		}

		/**
		 * Id de corrélation de la requête, du cron ou du process courant : stable pour toute
		 * l'exécution. Reprend X-Request-Id posé par le bord s'il est bien formé.
		 */
		public static function correlation(): string {
			if ( null === self::$correlation ) {
				$entrant = isset( $_SERVER['HTTP_X_REQUEST_ID'] ) ? (string) $_SERVER['HTTP_X_REQUEST_ID'] : '';
				if ( 1 === preg_match( '/^[A-Za-z0-9-]{8,64}$/', $entrant ) ) {
					self::$correlation = $entrant;
				} else {
					try {
						self::$correlation = bin2hex( random_bytes( 8 ) );
					} catch ( \Throwable $e ) { // ignore-erreur: repli sans aléa crypto, l'id reste unique en pratique
						self::$correlation = str_replace( '.', '', uniqid( '', true ) );
					}
				}
			}
			return self::$correlation;
		}

		/** Ligne de niveau error (pile incluse). */
		public function erreur( string $code, string $ou, ?\Throwable $cause = null, array $champs = array() ): void {
			$this->ecrire( 'error', $code, $ou, $cause, $champs );
		}

		/** Ligne de niveau warn (pile omise). */
		public function avertissement( string $code, string $ou, ?\Throwable $cause = null, array $champs = array() ): void {
			$this->ecrire( 'warn', $code, $ou, $cause, $champs );
		}

		/**
		 * Pont pour les anciens helpers en texte libre (logger.php, EAI_Logger, log_error privés) :
		 * le texte part dans « detail », masqué et borné. Le code générique (ex. « elevatio_non_code »)
		 * rend la dette cherchable ; un nouvel appel passe par erreur() avec un code propre.
		 */
		public function erreur_texte( string $code, string $ou, string $detail, array $champs = array() ): void {
			$this->ecrire( 'error', $code, $ou, null, $champs, $detail );
		}

		/** Pendant de erreur_texte() en niveau warn. */
		public function avertissement_texte( string $code, string $ou, string $detail, array $champs = array() ): void {
			$this->ecrire( 'warn', $code, $ou, null, $champs, $detail );
		}

		/**
		 * R1 pour json_decode (lot L5) : rend le tableau décodé, ou null si le texte est invalide
		 * ou n'est pas un objet/tableau JSON, après UNE ligne warn qui porte la raison
		 * (json_last_error_msg), jamais le texte. Vide, null ou « null » : array() sans ligne
		 * (colonne vide = état normal). L'appelant décide du repli : `?? array()` s'il peut
		 * continuer, sinon il rend une erreur.
		 *
		 * @param mixed $json
		 * @return array<mixed>|null
		 */
		public function json_tableau( $json, string $ou, string $code = 'json_invalide', array $champs = array() ): ?array {
			if ( is_array( $json ) ) {
				return $json;
			}
			if ( null === $json || '' === $json ) {
				return array();
			}
			if ( ! is_string( $json ) ) {
				$this->ecrire( 'warn', $code, $ou, null, $champs, 'type inattendu : ' . gettype( $json ) );
				return null;
			}
			$valeur = json_decode( $json, true );
			if ( is_array( $valeur ) ) {
				return $valeur;
			}
			if ( JSON_ERROR_NONE === json_last_error() ) {
				if ( null === $valeur ) {
					return array();
				}
				$this->ecrire( 'warn', $code, $ou, null, $champs, 'JSON valide mais pas un tableau : ' . gettype( $valeur ) );
				return null;
			}
			$this->ecrire( 'warn', $code, $ou, null, $champs, json_last_error_msg() );
			return null;
		}

		/**
		 * R1 pour $wpdb (lot L5) : vrai si l'opération a échoué (résultat false), après UNE ligne
		 * error. Le texte de $wpdb->last_error n'est PAS journalisé (il peut porter les valeurs de
		 * la requête) : seul le numéro d'erreur SQL l'est, s'il est lisible.
		 * Usage : if ( $journal->echec_bdd( $wpdb->insert( ... ), 'x_insert_echec', __METHOD__ ) ) { ... }
		 *
		 * @param mixed $resultat
		 */
		public function echec_bdd( $resultat, string $code, string $ou, array $champs = array() ): bool {
			if ( false !== $resultat ) {
				return false;
			}
			$bdd = isset( $GLOBALS['wpdb'] ) && is_object( $GLOBALS['wpdb'] ) && isset( $GLOBALS['wpdb']->dbh ) ? $GLOBALS['wpdb']->dbh : null;
			if ( $bdd instanceof \mysqli ) {
				$champs['errno_sql'] = (int) mysqli_errno( $bdd );
			}
			$this->ecrire( 'error', $code, $ou, null, $champs );
			return true;
		}

		/**
		 * « ou » pour un helper qui ne le connaît pas : la fonction qui a appelé le helper.
		 * $saut = nombre de niveaux de helper entre l'appelant voulu et ici (1 = l'appelant direct
		 * de la fonction qui appelle appelant()). Pile lue SANS les arguments.
		 */
		public static function appelant( int $saut = 1 ): string {
			$pile  = debug_backtrace( DEBUG_BACKTRACE_IGNORE_ARGS, $saut + 2 );
			$cadre = isset( $pile[ $saut + 1 ] ) ? $pile[ $saut + 1 ] : array();
			if ( empty( $cadre['function'] ) ) {
				return 'global';
			}
			return ( isset( $cadre['class'] ) ? $cadre['class'] . '::' : '' ) . $cadre['function'];
		}

		/** Tests seulement : remplace error_log par un écrivain (null = rétablir). */
		public static function definir_ecrivain( ?callable $ecrivain ): void {
			self::$ecrivain = $ecrivain;
		}

		/** Tests seulement : oublie la corrélation courante. */
		public static function reinitialiser_correlation(): void {
			self::$correlation = null;
		}

		/**
		 * Masque appliqué à tout texte venu de l'extérieur (message d'exception, valeur de champ).
		 */
		public static function masquer( string $texte, int $max = self::MAX_MESSAGE ): string {
			$texte = (string) preg_replace( '/\e\[[0-9;?]*[ -\/]*[@-~]/', '', $texte );
			$texte = (string) preg_replace( '/[\x00-\x1F\x7F]+/', ' ', $texte );
			// URL : ni query string ni fragment (jetons, liens signés).
			$texte = (string) preg_replace( '#\b((?:https?|ftp)://[^\s?\#"\'<>]*)[?\#][^\s"\'<>]*#i', '$1', $texte );
			$texte = (string) preg_replace( '/\bBearer\s+[A-Za-z0-9._~+\/=-]+/i', 'Bearer <masqué>', $texte );
			$texte = (string) preg_replace( '/\beyJ[A-Za-z0-9_-]{5,}\.[A-Za-z0-9_-]{5,}\.[A-Za-z0-9_-]*/', '<jwt masqué>', $texte );
			$texte = (string) preg_replace( '/[A-Za-z0-9._%+-]+@[A-Za-z0-9.-]+\.[A-Za-z]{2,}/', '<courriel>', $texte );
			$texte = (string) preg_replace( '/(?<![A-Za-z0-9_\/.-])[A-Za-z0-9+\/_-]{32,}={0,2}(?![A-Za-z0-9_\/.-])/', '<masqué>', $texte );
			return self::couper( trim( $texte ), $max );
		}

		private function ecrire( string $niveau, string $code, string $ou, ?\Throwable $cause, array $champs, string $detail = '' ): void {
			$ligne = array(
				'ts'          => self::horodatage(),
				'niveau'      => $niveau,
				'service'     => $this->service,
				'env'         => self::environnement(),
				'code'        => self::code_valide( $code, 'code_invalide' ),
				'ou'          => self::masquer( $ou, self::MAX_VALEUR ),
				'correlation' => self::correlation(),
			);
			if ( null !== $cause ) {
				$ligne['cause'] = self::cause( $cause, 'error' === $niveau );
			}
			if ( '' !== $detail ) {
				$ligne['detail'] = self::masquer( $detail );
			}
			$refuses = 0;
			foreach ( array_slice( $champs, 0, self::MAX_CHAMPS, true ) as $nom => $valeur ) {
				$nom = (string) $nom;
				if ( 1 !== preg_match( '/^[a-z][a-z0-9_]{0,39}$/', $nom )
					|| in_array( $nom, self::CHAMPS_R4, true )
					|| 1 === preg_match( self::FRAGMENTS_INTERDITS, $nom )
					|| array() !== array_intersect( explode( '_', $nom ), self::SEGMENTS_INTERDITS ) ) {
					$refuses++;
					continue;
				}
				$ligne[ $nom ] = self::valeur( $valeur );
			}
			$refuses += max( 0, count( $champs ) - self::MAX_CHAMPS );
			if ( $refuses > 0 ) {
				$ligne['champs_refuses'] = $refuses;
			}

			$json = json_encode( $ligne, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE | JSON_PARTIAL_OUTPUT_ON_ERROR );
			if ( false === $json ) {
				$json = '{"niveau":"error","service":"' . $this->service . '","code":"journal_r4_encodage_echec","correlation":"' . self::correlation() . '"}';
			}
			if ( null !== self::$ecrivain ) {
				call_user_func( self::$ecrivain, $json );
				return;
			}
			error_log( $json );
		}

		/** @return array<string, mixed> */
		private static function cause( \Throwable $e, bool $avec_pile ): array {
			$chaine = array();
			$courante = $e;
			while ( null !== $courante && count( $chaine ) < self::MAX_CAUSES ) {
				$maillon = array(
					'type'    => get_class( $courante ),
					'message' => self::masquer( (string) $courante->getMessage() ),
					'lieu'    => self::fichier_court( (string) $courante->getFile() ) . ':' . (int) $courante->getLine(),
				);
				if ( $avec_pile && empty( $chaine ) ) {
					$maillon['pile'] = self::pile( $courante );
				}
				$chaine[]  = $maillon;
				$courante  = $courante->getPrevious();
			}
			$cause = $chaine[0];
			if ( count( $chaine ) > 1 ) {
				$cause['precedentes'] = array_slice( $chaine, 1 );
			}
			return $cause;
		}

		/**
		 * Pile sans arguments : getTraceAsString() peut imprimer les valeurs passées
		 * (mot de passe, requête) quand zend.exception_ignore_args vaut 0.
		 *
		 * @return string[]
		 */
		private static function pile( \Throwable $e ): array {
			$pile = array();
			foreach ( array_slice( $e->getTrace(), 0, self::MAX_PILE ) as $cadre ) {
				$fonction = ( isset( $cadre['class'] ) ? $cadre['class'] . ( isset( $cadre['type'] ) ? $cadre['type'] : '::' ) : '' )
					. $cadre['function'];
				$lieu = isset( $cadre['file'] ) ? self::fichier_court( (string) $cadre['file'] ) . ':' . ( isset( $cadre['line'] ) ? (int) $cadre['line'] : 0 ) : '[interne]';
				$pile[] = $lieu . ' ' . $fonction;
			}
			return $pile;
		}

		/** @param mixed $valeur @return int|float|bool|string|null */
		private static function valeur( $valeur ) {
			if ( null === $valeur || is_bool( $valeur ) || is_int( $valeur ) ) {
				return $valeur;
			}
			if ( is_float( $valeur ) ) {
				return is_finite( $valeur ) ? $valeur : (string) $valeur;
			}
			if ( is_string( $valeur ) ) {
				return self::masquer( $valeur, self::MAX_VALEUR );
			}
			return '<refusé:' . gettype( $valeur ) . '>';
		}

		private static function code_valide( string $code, string $repli ): string {
			return 1 === preg_match( '/^[a-z0-9][a-z0-9_.-]{0,63}$/', $code ) ? $code : $repli;
		}

		/** Trois derniers segments du chemin : lisible, sans exposer l'arborescence du serveur. */
		private static function fichier_court( string $fichier ): string {
			$segments = explode( '/', str_replace( '\\', '/', $fichier ) );
			return self::masquer( implode( '/', array_slice( $segments, -3 ) ), self::MAX_VALEUR );
		}

		private static function horodatage(): string {
			$t = microtime( true );
			return gmdate( 'Y-m-d\TH:i:s', (int) $t ) . sprintf( '.%03dZ', (int) ( ( $t - floor( $t ) ) * 1000 ) );
		}

		private static function environnement(): string {
			if ( function_exists( 'wp_get_environment_type' ) ) {
				return (string) wp_get_environment_type();
			}
			return 'inconnu';
		}

		private static function couper( string $texte, int $max ): string {
			if ( strlen( $texte ) <= $max ) {
				return $texte;
			}
			if ( function_exists( 'mb_strcut' ) ) {
				return mb_strcut( $texte, 0, $max, 'UTF-8' ) . '…';
			}
			// Sans mbstring : ne pas couper au milieu d'un caractère UTF-8.
			$coupe = substr( $texte, 0, $max );
			return (string) preg_replace( '/[\xC0-\xFF][\x80-\xBF]*$/', '', $coupe ) . '…';
		}
	}
}
