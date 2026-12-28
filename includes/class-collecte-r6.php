<?php
/**
 * Collecte R6 des erreurs du navigateur, commune aux plugins AI Engine (ai-engine-tools#17, lot L6a).
 *
 * Standard gestion des erreurs v0.1.2, R6 : une erreur JS non attrapée laisse une ligne R4 côté
 * serveur. Route POST /wp-json/elevatio-r6/v1/journal-client, réservée aux utilisateurs connectés
 * (et capables, si le site est ouvert à l'inscription), plafonnée par minute et par jour.
 * Spec : ai-engine-tools docs/spec-l6-erreurs-navigateur-17.md (v2). Ordre WordPress : nonce
 * (403), puis rest_pre_dispatch (nos 403/413/415/400 ici, AVANT le décodage JSON), puis
 * permission (401), puis callback (schéma 400, débit 429, 204).
 * Standard v0.3, R6 (spec v4) : `source` passe une liste fermée, revérifiée ici. Seul le chemin
 * d'un fichier .js de nos plugins est gardé ; tout le reste devient une catégorie, sans position.
 * Lot L6c (spec docs/spec-l6c-route-commune-17.md) : un visiteur que permission() refuse, sur une
 * page publique, reçoit le filet en mode `commune`. Ses erreurs (nos fichiers seulement) partent vers
 * la route commune de la plateforme (standard v0.3.2 R6), jamais vers ce site. Filtre
 * `elevatio_r6_route_commune` : '' coupe L6c ; une valeur qui n'est pas https://hôte/chemin aussi.
 *
 * Usage, dans le fichier principal du plugin, après class-journal-r4.php :
 *   require_once __DIR__ . '/includes/class-collecte-r6.php';
 *   Elevatio_Collecte_R6_V1::brancher( plugins_url( 'assets/js/erreurs-r6.js', __FILE__ ), '1' );
 * Le premier plugin qui branche gagne ; les suivants ne font rien (une route, un script).
 *
 * COPIE IDENTIQUE dans chaque plugin (source canonique : ai-engine-elevatio-project,
 * ai-engine-elevatio/includes/class-collecte-r6.php). Requiert class-journal-r4.php.
 * Évolution incompatible = nouvelle classe _V2. PHP >= 7.4.
 */

if ( ! class_exists( 'Elevatio_Collecte_R6_V1', false ) ) {

	final class Elevatio_Collecte_R6_V1 {

		const ESPACE     = 'elevatio-r6/v1';
		const ROUTE      = '/elevatio-r6/v1/journal-client';
		const HANDLE     = 'elevatio-erreurs-r6';
		const MAX_CORPS  = 1024;
		const MAX_COMPTE = 10;
		const MAX_SITE   = 120;
		const MAX_JOUR   = 1000;
		const MAX_NOMBRE = 1000000;
		const MAX_SOURCE = 120;
		const BASE_DEFAUT = '/wp-content/plugins';
		const CAPACITE   = 'edit_posts';
		const DUREE_MIN  = 120;
		const DUREE_JOUR = 172800;
		/** Route commune des erreurs navigateur (standard v0.3.2 R6, aristote#10038). */
		const ROUTE_COMMUNE = 'https://api.elevatio.fr/v1/erreurs-navigateur';

		/** Options WooCommerce qui créent des comptes « client » sans passer par users_can_register. */
		const OPTIONS_INSCRIPTION_WC = array( 'woocommerce_enable_myaccount_registration', 'woocommerce_enable_signup_and_login_from_checkout' );

		const PLUGINS      = array( 'ai-engine-elevatio', 'ai-engine-audits', 'ai-engine-dynamic-quick-actions', 'ai-engine-multilang', 'ai-engine-message-reactions', 'reflexivo-engagement-tracker' );
		const TYPES_ERREUR = array( 'Error', 'TypeError', 'ReferenceError', 'SyntaxError', 'RangeError', 'URIError', 'EvalError', 'AggregateError', 'DOMException', 'autre' );
		const CLES         = array( 'type', 'plugin', 'source', 'ligne', 'colonne', 'type_erreur', 'page', 'ecran' );
		/** Catégories de `source` quand ce n'est pas un fichier de nos plugins (standard v0.3, R6). */
		const CATEGORIES = array( 'page', 'extension', 'blob', 'data', 'tiers', 'autre' );

		/** @var bool */
		private static $branche = false;
		/** @var bool */
		private static $js_charge = false;
		/** @var string */
		private static $url_js = '';
		/** @var string */
		private static $version = '';

		// ------------------------------------------------------------------
		// Branchement WordPress
		// ------------------------------------------------------------------

		public static function brancher( string $url_js, string $version ): void {
			if ( self::$branche ) {
				return;
			}
			self::$branche = true;
			self::$url_js  = $url_js;
			self::$version = $version;
			add_action( 'rest_api_init', array( __CLASS__, 'enregistrer_route' ) );
			// Avant rest_handle_options_request (priorité 10) : le préflight passe aussi par nous.
			add_filter( 'rest_pre_dispatch', array( __CLASS__, 'filtrer_avant' ), 5, 3 );
			// Après rest_send_cors_headers (priorité 10).
			add_filter( 'rest_pre_serve_request', array( __CLASS__, 'retirer_cors' ), 11, 4 );
			add_action( 'admin_enqueue_scripts', array( __CLASS__, 'charger_js' ), 1 );
			add_action( 'wp_enqueue_scripts', array( __CLASS__, 'charger_js' ), 1 );
		}

		public static function enregistrer_route(): void {
			register_rest_route(
				self::ESPACE,
				'/journal-client',
				array(
					'methods'             => 'POST',
					'callback'            => array( __CLASS__, 'recevoir' ),
					'permission_callback' => array( __CLASS__, 'permission' ),
				)
			);
		}

		/**
		 * Qui peut écrire (aristote#9987, MUST 1) : un utilisateur connecté ; si le site est ouvert à
		 * l'inscription, il doit aussi avoir la capacité exigée, sinon n'importe qui s'inscrit et écrit.
		 * Refus : WordPress répond 401 (non connecté) ou 403 (connecté), rest_authorization_required_code().
		 */
		public static function permission(): bool {
			$connecte = is_user_logged_in();
			$ouverte  = $connecte && self::inscription_ouverte();
			return self::autorise( $connecte, $ouverte, $ouverte && current_user_can( self::capacite() ) );
		}

		/**
		 * Inscription ouverte : WordPress (users_can_register, ou option réseau `registration` en
		 * multisite) ou WooCommerce. Filtre `elevatio_r6_inscription_ouverte` pour une autre voie
		 * d'inscription (extension d'adhésion...) : la déclarer ouverte.
		 */
		public static function inscription_ouverte(): bool {
			$ouverte = is_multisite()
				? in_array( get_site_option( 'registration' ), array( 'user', 'all' ), true )
				: (bool) get_option( 'users_can_register' );
			foreach ( self::OPTIONS_INSCRIPTION_WC as $option ) {
				$ouverte = $ouverte || 'yes' === get_option( $option );
			}
			return (bool) apply_filters( 'elevatio_r6_inscription_ouverte', $ouverte );
		}

		/** Capacité exigée sur un site ouvert (défaut edit_posts, filtre `elevatio_r6_capacite`). */
		public static function capacite(): string {
			$capacite = apply_filters( 'elevatio_r6_capacite', self::CAPACITE );
			return is_string( $capacite ) ? $capacite : self::CAPACITE;
		}

		/**
		 * @param mixed $resultat
		 * @param mixed $serveur
		 * @param mixed $requete
		 * @return mixed
		 */
		public static function filtrer_avant( $resultat, $serveur, $requete ) {
			if ( null !== $resultat || ! $requete instanceof \WP_REST_Request || self::ROUTE !== $requete->get_route() ) {
				return $resultat;
			}
			$type_contenu    = $requete->get_content_type();
			$nonce_parametre = array_key_exists( '_wpnonce', (array) $requete->get_query_params() )
				|| array_key_exists( '_wpnonce', (array) $requete->get_body_params() );
			$refus           = self::controle_avant(
				(string) $requete->get_method(),
				is_array( $type_contenu ) ? (string) ( $type_contenu['value'] ?? '' ) : '',
				(string) $requete->get_body(),
				$nonce_parametre,
				$requete->get_header( 'origin' ),
				self::origines_site()
			);
			return null === $refus ? $resultat : self::refus( $refus[0], $refus[1] );
		}

		/**
		 * @param mixed $servi
		 * @param mixed $reponse
		 * @param mixed $requete
		 * @param mixed $serveur
		 * @return mixed
		 */
		public static function retirer_cors( $servi, $reponse, $requete, $serveur ) {
			if ( $requete instanceof \WP_REST_Request && self::ROUTE === $requete->get_route() ) {
				foreach ( array( 'Access-Control-Allow-Origin', 'Access-Control-Allow-Credentials' ) as $entete ) {
					if ( is_object( $serveur ) && method_exists( $serveur, 'remove_header' ) ) {
						$serveur->remove_header( $entete );
					} elseif ( ! headers_sent() ) {
						header_remove( $entete );
					}
				}
			}
			return $servi;
		}

		/**
		 * @param mixed $requete
		 * @return mixed WP_REST_Response 204, ou WP_Error 400 / 429 / 500.
		 */
		public static function recevoir( $requete ) {
			try {
				$donnees = json_decode( (string) $requete->get_body(), true, 4 );
				$champs  = is_array( $donnees ) ? self::valider( $donnees, self::base_plugins() ) : null;
				if ( null === $champs ) {
					return self::refus( 400, 'r6_schema' );
				}
				$compte  = (int) get_current_user_id();
				$verdict = self::debit( $compte, time(), 'get_transient', 'set_transient' );
				if ( 'ok' !== $verdict['etat'] ) {
					if ( $verdict['alerte'] ) {
						Elevatio_Journal_R4_V1::pour( 'navigateur' )->avertissement(
							'client_js_debit_depasse',
							'collecte',
							null,
							array( 'compte' => $compte, 'portee' => $verdict['etat'] )
						);
					}
					return self::refus( 429, 'r6_debit' );
				}
				$ligne = self::ligne( $champs, $compte );
				Elevatio_Journal_R4_V1::pour( 'navigateur' )->erreur( $ligne['code'], 'navigateur', null, $ligne['champs'] );
				return new \WP_REST_Response( null, 204 );
			} catch ( \Throwable $e ) {
				Elevatio_Journal_R4_V1::pour( 'navigateur' )->erreur( 'collecte_r6_echec', 'collecte', $e );
				return self::refus( 500, 'r6_interne' );
			}
		}

		public static function charger_js(): void {
			if ( self::$js_charge || '' === self::$url_js ) {
				return;
			}
			$admin = is_admin();
			$mode  = self::mode_filet( self::permission(), $admin );
			if ( 'site' === $mode ) {
				$ecran = '';
				if ( $admin && function_exists( 'get_current_screen' ) ) {
					$ecran_wp = get_current_screen();
					$ecran    = $ecran_wp ? self::ecran( (string) $ecran_wp->id ) : '';
				}
				$config = array(
					'url'     => esc_url_raw( rest_url( self::ESPACE . '/journal-client' ) ),
					'nonce'   => wp_create_nonce( 'wp_rest' ),
					'page'    => $admin ? 'admin' : 'public',
					'ecran'   => $ecran,
					'plugins' => self::PLUGINS,
					'base'    => self::base_plugins(),
				);
			} elseif ( 'commune' === $mode ) {
				$url = self::url_commune( apply_filters( 'elevatio_r6_route_commune', self::ROUTE_COMMUNE ) );
				if ( '' === $url ) {
					return;
				}
				// Ni nonce, ni page, ni écran : rien de propre au visiteur (page cachable, R6).
				$config = array(
					'mode'    => 'commune',
					'url'     => $url,
					'plugins' => self::PLUGINS,
					'base'    => self::base_plugins(),
				);
			} else {
				return;
			}
			self::$js_charge = true;
			// En tête de page : le filet doit écouter avant que les autres scripts ne s'exécutent.
			wp_enqueue_script( self::HANDLE, self::$url_js, array(), self::$version, false );
			wp_add_inline_script( self::HANDLE, 'window.ElevatioR6Config=' . wp_json_encode( $config ) . ';', 'before' );
		}

		// ------------------------------------------------------------------
		// Logique pure (testée sans WordPress : tests/test-collecte-r6.php)
		// ------------------------------------------------------------------

		/**
		 * Quel filet charger (L6c) : `site` si permission() est vrai (route du site, L6a) ; `commune` pour
		 * un visiteur non autorisé sur une page publique ; '' (rien) pour un non-autorisé en admin.
		 */
		public static function mode_filet( bool $autorise, bool $admin ): string {
			if ( $autorise ) {
				return 'site';
			}
			return $admin ? '' : 'commune';
		}

		/**
		 * URL de la route commune, ou '' (L6c coupé, fermé par défaut). Acceptée seulement :
		 * `https://hôte[:port]/chemin`, sans identifiants, query ni fragment, 200 caractères au plus.
		 * Hôte = nom DNS d'au moins deux labels valides (1 à 63 caractères, ni tiret au bord), dernier label
		 * non numérique (une IP est refusée) ; port de 1 à 65535 sans zéro de tête ; chemin sans segment `.` ni `..`.
		 *
		 * @param mixed $valeur Sortie du filtre `elevatio_r6_route_commune`.
		 */
		public static function url_commune( $valeur ): string {
			if ( ! is_string( $valeur ) ) {
				return '';
			}
			$url = trim( $valeur );
			if ( '' === $url || strlen( $url ) > 200
				|| 1 !== preg_match( '#^https://([A-Za-z0-9.-]+)(?::([1-9][0-9]{0,4}))?(/[A-Za-z0-9._~/-]*)$#D', $url, $m ) ) {
				return '';
			}
			$labels = explode( '.', $m[1] );
			if ( count( $labels ) < 2 || 1 === preg_match( '#^[0-9]+$#D', (string) end( $labels ) ) ) {
				return '';
			}
			foreach ( $labels as $label ) {
				if ( 1 !== preg_match( '#^[A-Za-z0-9](?:[A-Za-z0-9-]{0,61}[A-Za-z0-9])?$#D', $label ) ) {
					return '';
				}
			}
			if ( '' !== $m[2] && (int) $m[2] > 65535 ) {
				return '';
			}
			if ( 1 === preg_match( '#/\.{1,2}(?:/|$)#D', $m[3] ) ) {
				return '';
			}
			return $url;
		}

		/** Connecté, et capable si l'inscription est ouverte (un abonné tout juste inscrit n'écrit pas). */
		public static function autorise( bool $connecte, bool $inscription_ouverte, bool $capable ): bool {
			return $connecte && ( ! $inscription_ouverte || $capable );
		}

		/**
		 * Contrôles faits avant le décodage du corps.
		 *
		 * @param string[] $origines_site
		 * @return array{0:int,1:string}|null [statut, code] du refus, ou null si la requête passe.
		 */
		public static function controle_avant( string $methode, string $type_contenu, string $corps, bool $nonce_parametre, ?string $origine, array $origines_site ): ?array {
			if ( 'POST' !== strtoupper( $methode ) ) {
				return array( 403, 'r6_methode_refusee' );
			}
			if ( null !== $origine && ! in_array( self::origine( $origine ), $origines_site, true ) ) {
				return array( 403, 'r6_origine_refusee' );
			}
			if ( strlen( $corps ) > self::MAX_CORPS ) {
				return array( 413, 'r6_corps_trop_grand' );
			}
			if ( 'application/json' !== strtolower( trim( $type_contenu ) ) ) {
				return array( 415, 'r6_type_contenu' );
			}
			if ( $nonce_parametre ) {
				return array( 400, 'r6_nonce_en_parametre' );
			}
			return null;
		}

		/**
		 * Schéma strict : clé inconnue, `type` absent ou valeur hors alphabet ⇒ null (400).
		 * `source` (texte) n'est jamais refusé mais classé : un chemin conforme est gardé et fixe
		 * `plugin` ; sinon catégorie, `plugin` = autre, `ligne` et `colonne` retirées.
		 *
		 * @param array<mixed> $d
		 * @param string       $base Chemin de plugins_url(), sans « / » final.
		 * @return array<string, int|string>|null
		 */
		public static function valider( array $d, string $base = self::BASE_DEFAUT ): ?array {
			foreach ( array_keys( $d ) as $cle ) {
				if ( ! is_string( $cle ) || ! in_array( $cle, self::CLES, true ) ) {
					return null;
				}
			}
			if ( ! isset( $d['type'] ) || ! in_array( $d['type'], array( 'erreur', 'rejet' ), true ) ) {
				return null;
			}
			$sortie = array( 'type' => $d['type'] );
			if ( array_key_exists( 'plugin', $d ) ) {
				if ( ! in_array( $d['plugin'], self::PLUGINS, true ) && 'autre' !== $d['plugin'] ) {
					return null;
				}
				$sortie['plugin'] = $d['plugin'];
			}
			$position = false;
			if ( array_key_exists( 'source', $d ) ) {
				if ( ! is_string( $d['source'] ) ) {
					return null;
				}
				$classe           = self::classer_source( $d['source'], $base );
				$sortie['plugin'] = $classe['plugin'];
				$sortie['source'] = $classe['source'];
				$position         = $classe['position'];
			}
			foreach ( array( 'ligne', 'colonne' ) as $cle ) {
				if ( array_key_exists( $cle, $d ) ) {
					if ( ! is_int( $d[ $cle ] ) || $d[ $cle ] < 0 || $d[ $cle ] > self::MAX_NOMBRE ) {
						return null;
					}
					if ( $position ) {
						$sortie[ $cle ] = $d[ $cle ];
					}
				}
			}
			if ( array_key_exists( 'type_erreur', $d ) ) {
				if ( ! in_array( $d['type_erreur'], self::TYPES_ERREUR, true ) ) {
					return null;
				}
				$sortie['type_erreur'] = $d['type_erreur'];
			}
			if ( array_key_exists( 'page', $d ) ) {
				if ( ! in_array( $d['page'], array( 'admin', 'public' ), true ) ) {
					return null;
				}
				$sortie['page'] = $d['page'];
			}
			if ( array_key_exists( 'ecran', $d ) ) {
				if ( ! is_string( $d['ecran'] ) || 1 !== preg_match( '/^[a-z0-9_-]{1,31}$/D', $d['ecran'] ) ) {
					return null;
				}
				$sortie['ecran'] = $d['ecran'];
			}
			return $sortie;
		}

		/**
		 * Code et champs de la ligne R4. Le service est toujours `navigateur` (pas au choix du client).
		 *
		 * @param array<string, int|string> $champs Sortie de valider().
		 * @return array{code:string, champs:array<string, int|string>}
		 */
		public static function ligne( array $champs, int $compte ): array {
			$code = 'rejet' === $champs['type'] ? 'client_js_rejet' : 'client_js_erreur';
			unset( $champs['type'] );
			$champs['compte'] = $compte;
			return array( 'code' => $code, 'champs' => $champs );
		}

		/**
		 * Débit et volume en fenêtres FIXES (la clé change à chaque fenêtre, la durée n'est jamais
		 * prolongée) : 10/min par compte, 120/min par site, 1000/jour UTC par site (aristote#9987,
		 * MUST 2 : le journal reste borné). Compteurs en transients, partagés entre processus PHP.
		 * Non atomique : un léger dépassement en rafale est admis.
		 * Plafond du jour atteint : une alerte par jour, et plus d'alerte à la minute.
		 *
		 * @param callable $lire   function ( string $cle ) : mixed (false si absent)
		 * @param callable $ecrire function ( string $cle, mixed $valeur, int $duree )
		 * @return array{etat:string, alerte:bool} etat : ok | compte | site | jour.
		 */
		public static function debit( int $compte, int $maintenant, callable $lire, callable $ecrire ): array {
			$minute = intdiv( $maintenant, 60 );
			$jour   = intdiv( $maintenant, 86400 );
			$cle_c  = 'elevatio_r6_c_' . $compte . '_' . $minute;
			$cle_s  = 'elevatio_r6_s_' . $minute;
			$cle_j  = 'elevatio_r6_j_' . $jour;
			$n_c    = (int) $lire( $cle_c );
			$n_s    = (int) $lire( $cle_s );
			$n_j    = (int) $lire( $cle_j );
			if ( $n_j >= self::MAX_JOUR ) {
				$etat  = 'jour';
				$cle_a = 'elevatio_r6_alerte_j_' . $jour;
				$duree = self::DUREE_JOUR;
			} elseif ( $n_c < self::MAX_COMPTE && $n_s < self::MAX_SITE ) {
				$ecrire( $cle_c, $n_c + 1, self::DUREE_MIN );
				$ecrire( $cle_s, $n_s + 1, self::DUREE_MIN );
				$ecrire( $cle_j, $n_j + 1, self::DUREE_JOUR );
				return array( 'etat' => 'ok', 'alerte' => false );
			} else {
				$etat  = $n_c >= self::MAX_COMPTE ? 'compte' : 'site';
				$cle_a = 'elevatio_r6_alerte_' . $minute;
				$duree = self::DUREE_MIN;
			}
			$alerte = false === $lire( $cle_a );
			if ( $alerte ) {
				$ecrire( $cle_a, 1, $duree );
			}
			return array( 'etat' => $etat, 'alerte' => $alerte );
		}

		/**
		 * Liste fermée de `source` (standard v0.3, R6), revérifiée au serveur : le navigateur n'est pas fiable.
		 * Gardé tel quel : chemin seul `<base>/<slug de nos plugins>/<segments>.js|.mjs`, 120 caractères au
		 * plus, segments sans « . » initial (ni `..`, ni fichier caché) et non vides (ni `//`). Une catégorie
		 * reste elle-même ; tout le reste est réécrit en `autre`. Position seulement pour un chemin.
		 *
		 * @return array{source:string, plugin:string, position:bool}
		 */
		public static function classer_source( string $source, string $base ): array {
			if ( in_array( $source, self::CATEGORIES, true ) ) {
				return array( 'source' => $source, 'plugin' => 'autre', 'position' => false );
			}
			$segment = '[A-Za-z0-9_-][A-Za-z0-9._-]*';
			if ( strlen( $source ) <= self::MAX_SOURCE
				&& 1 === preg_match( '#^(/[A-Za-z0-9._-]+)*$#D', $base )
				&& 1 === preg_match( '#^' . preg_quote( $base, '#' ) . '/([a-z0-9_-]+)/(?:' . $segment . '/)*' . $segment . '\.m?js$#D', $source, $m )
				&& in_array( $m[1], self::PLUGINS, true ) ) {
				return array( 'source' => $source, 'plugin' => $m[1], 'position' => true );
			}
			return array( 'source' => 'autre', 'plugin' => 'autre', 'position' => false );
		}

		/** Chemin de plugins_url() sans « / » final (motif de `source`), défaut WordPress hors WordPress. */
		public static function base_plugins(): string {
			if ( ! function_exists( 'plugins_url' ) || ! function_exists( 'wp_parse_url' ) ) {
				return self::BASE_DEFAUT;
			}
			$chemin = wp_parse_url( (string) plugins_url(), PHP_URL_PATH );
			return is_string( $chemin ) ? rtrim( $chemin, '/' ) : '';
		}

		/** Origine normalisée « schéma://hôte[:port] » (port par défaut omis), '' si illisible. */
		public static function origine( string $url ): string {
			$p = parse_url( trim( $url ) );
			if ( ! is_array( $p ) || empty( $p['scheme'] ) || empty( $p['host'] ) ) {
				return '';
			}
			$schema = strtolower( $p['scheme'] );
			$hote   = strtolower( $p['host'] );
			if ( isset( $p['port'] ) && ! ( ( 'https' === $schema && 443 === $p['port'] ) || ( 'http' === $schema && 80 === $p['port'] ) ) ) {
				$hote .= ':' . $p['port'];
			}
			return $schema . '://' . $hote;
		}

		/**
		 * Identifiant d'écran admin court : préfixe jusqu'à « _page_ » retiré, alphabet [a-z0-9_-],
		 * 31 caractères au plus (à 32, masquer() du journal R4 le remplacerait par <masqué>).
		 */
		public static function ecran( string $id ): string {
			$id  = strtolower( $id );
			$pos = strpos( $id, '_page_' );
			if ( false !== $pos ) {
				$id = substr( $id, $pos + 6 );
			}
			return substr( (string) preg_replace( '/[^a-z0-9_-]/', '', $id ), 0, 31 );
		}

		/** @return string[] */
		private static function origines_site(): array {
			$origines = array( self::origine( (string) home_url() ), self::origine( (string) site_url() ) );
			return array_values( array_unique( array_filter( $origines ) ) );
		}

		/** @return \WP_Error */
		private static function refus( int $statut, string $code ) {
			return new \WP_Error( $code, 'Requête refusée.', array( 'status' => $statut ) );
		}
	}
}
