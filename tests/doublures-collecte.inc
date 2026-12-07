<?php
/**
 * Doublures WordPress pour tests/test-collecte-r6.php (sans WordPress), ai-engine-tools#17 L6a.
 * Extension .inc : hors analyse PHPStan, pour laquelle les stubs WordPress font foi.
 * Signatures et comportements calqués sur WordPress ; l'état vit dans $GLOBALS['r6_*'].
 */

if ( ! function_exists( 'get_transient' ) ) {
	function get_transient( $transient ) {
		$t = $GLOBALS['r6_transients'] ?? array();
		return array_key_exists( $transient, $t ) ? $t[ $transient ] : false;
	}
}

if ( ! function_exists( 'set_transient' ) ) {
	function set_transient( $transient, $value, $expiration = 0 ) {
		$GLOBALS['r6_transients'][ $transient ] = $value;
		$GLOBALS['r6_durees'][ $transient ]     = $expiration;
		return true;
	}
}

if ( ! function_exists( 'get_current_user_id' ) ) {
	function get_current_user_id() {
		return (int) ( $GLOBALS['r6_utilisateur'] ?? 0 );
	}
}

if ( ! function_exists( 'is_user_logged_in' ) ) {
	function is_user_logged_in() {
		return get_current_user_id() > 0;
	}
}

if ( ! function_exists( 'current_user_can' ) ) {
	/** Capacités des rôles WordPress par défaut (et `customer` de WooCommerce), rôle dans $GLOBALS['r6_role']. */
	function current_user_can( $capability, ...$args ) {
		$roles = array(
			'subscriber'    => array( 'read' ),
			'customer'      => array( 'read' ),
			'contributor'   => array( 'read', 'edit_posts' ),
			'author'        => array( 'read', 'edit_posts', 'publish_posts' ),
			'editor'        => array( 'read', 'edit_posts', 'publish_posts', 'edit_others_posts' ),
			'administrator' => array( 'read', 'edit_posts', 'publish_posts', 'edit_others_posts', 'manage_options' ),
		);
		return is_user_logged_in() && in_array( $capability, $roles[ $GLOBALS['r6_role'] ?? '' ] ?? array(), true );
	}
}

if ( ! function_exists( 'get_option' ) ) {
	function get_option( $option, $default_value = false ) {
		$o = $GLOBALS['r6_options'] ?? array();
		return array_key_exists( $option, $o ) ? $o[ $option ] : $default_value;
	}
}

if ( ! function_exists( 'get_site_option' ) ) {
	function get_site_option( $option, $default_value = false, $deprecated = true ) {
		$o = $GLOBALS['r6_options_reseau'] ?? array();
		return array_key_exists( $option, $o ) ? $o[ $option ] : $default_value;
	}
}

if ( ! function_exists( 'is_multisite' ) ) {
	function is_multisite() {
		return ! empty( $GLOBALS['r6_multisite'] );
	}
}

if ( ! function_exists( 'apply_filters' ) ) {
	/** Un seul rappel par crochet, dans $GLOBALS['r6_filtres'][ $hook_name ]. */
	function apply_filters( $hook_name, $value, ...$args ) {
		$rappel = $GLOBALS['r6_filtres'][ $hook_name ] ?? null;
		return is_callable( $rappel ) ? $rappel( $value, ...$args ) : $value;
	}
}

if ( ! function_exists( 'rest_authorization_required_code' ) ) {
	function rest_authorization_required_code() {
		return is_user_logged_in() ? 403 : 401;
	}
}

if ( ! function_exists( 'home_url' ) ) {
	function home_url( $path = '', $scheme = null ) {
		return 'https://site.exemple' . $path;
	}
}

if ( ! function_exists( 'site_url' ) ) {
	function site_url( $path = '', $scheme = null ) {
		return 'https://site.exemple/wp' . $path;
	}
}

// Doublures de charger_js() (L6c) : page admin dans $GLOBALS['r6_admin'], scripts posés dans $GLOBALS['r6_scripts'].
if ( ! function_exists( 'is_admin' ) ) {
	function is_admin() {
		return ! empty( $GLOBALS['r6_admin'] );
	}
}

if ( ! function_exists( 'add_action' ) ) {
	function add_action( $hook_name, $callback, $priority = 10, $accepted_args = 1 ) {
		return true;
	}
}

if ( ! function_exists( 'add_filter' ) ) {
	function add_filter( $hook_name, $callback, $priority = 10, $accepted_args = 1 ) {
		return true;
	}
}

if ( ! function_exists( 'rest_url' ) ) {
	function rest_url( $path = '', $scheme = 'rest' ) {
		return 'https://site.exemple/wp-json/' . $path;
	}
}

if ( ! function_exists( 'esc_url_raw' ) ) {
	function esc_url_raw( $url, $protocols = null ) {
		return $url;
	}
}

if ( ! function_exists( 'wp_create_nonce' ) ) {
	function wp_create_nonce( $action = -1 ) {
		return 'nonce-de-test';
	}
}

if ( ! function_exists( 'wp_json_encode' ) ) {
	function wp_json_encode( $value, $flags = 0, $depth = 512 ) {
		return json_encode( $value, $flags, $depth );
	}
}

if ( ! function_exists( 'wp_enqueue_script' ) ) {
	function wp_enqueue_script( $handle, $src = '', $deps = array(), $ver = false, $args = array() ) {
		$GLOBALS['r6_scripts'][] = array( 'handle' => $handle, 'version' => $ver );
	}
}

if ( ! function_exists( 'wp_add_inline_script' ) ) {
	function wp_add_inline_script( $handle, $data, $position = 'after' ) {
		$GLOBALS['r6_scripts'][] = array( 'inline' => $data, 'ou' => $position );
		return true;
	}
}

if ( ! class_exists( 'WP_Error', false ) ) {
	class WP_Error {
		private $code;
		private $message;
		private $data;
		public function __construct( $code = '', $message = '', $data = '' ) {
			$this->code    = $code;
			$this->message = $message;
			$this->data    = $data;
		}
		public function get_error_code() {
			return $this->code;
		}
		public function get_error_message( $code = '' ) {
			return $this->message;
		}
		public function get_error_data( $code = '' ) {
			return $this->data;
		}
	}
}

if ( ! class_exists( 'WP_REST_Response', false ) ) {
	class WP_REST_Response {
		private $data;
		private $status;
		public function __construct( $data = null, $status = 200, $headers = array() ) {
			$this->data   = $data;
			$this->status = (int) $status;
		}
		public function get_data() {
			return $this->data;
		}
		public function get_status() {
			return $this->status;
		}
	}
}

if ( ! class_exists( 'WP_REST_Request', false ) ) {
	class WP_REST_Request {
		private $method;
		private $route;
		private $headers = array();
		private $body    = '';
		private $query   = array();
		private $post    = array();
		public function __construct( $method = '', $route = '', $attributes = array() ) {
			$this->method = strtoupper( $method );
			$this->route  = $route;
		}
		/** Comme WordPress : clé en minuscules, tirets en soulignés. */
		public static function canonicalize_header_name( $key ) {
			return str_replace( '-', '_', strtolower( $key ) );
		}
		public function set_header( $key, $value ) {
			$this->headers[ self::canonicalize_header_name( $key ) ] = array( $value );
		}
		public function get_header( $key ) {
			$k = self::canonicalize_header_name( $key );
			return isset( $this->headers[ $k ] ) ? implode( ',', $this->headers[ $k ] ) : null;
		}
		/** Comme WordPress : null sans en-tête, sinon value / type / subtype / parameters. */
		public function get_content_type() {
			$valeur = $this->get_header( 'content-type' );
			if ( null === $valeur ) {
				return null;
			}
			$parametres = '';
			if ( strpos( $valeur, ';' ) ) {
				list( $valeur, $parametres ) = explode( ';', $valeur, 2 );
			}
			$valeur = strtolower( $valeur );
			if ( false === strpos( $valeur, '/' ) ) {
				return null;
			}
			list( $type, $sous_type ) = explode( '/', $valeur, 2 );
			return array_map( 'trim', array( 'value' => $valeur, 'type' => $type, 'subtype' => $sous_type, 'parameters' => $parametres ) );
		}
		public function get_method() {
			return $this->method;
		}
		public function get_route() {
			return $this->route;
		}
		public function set_body( $data ) {
			$this->body = $data;
		}
		public function get_body() {
			return $this->body;
		}
		public function set_query_params( $params ) {
			$this->query = $params;
		}
		public function get_query_params() {
			return $this->query;
		}
		public function set_body_params( $params ) {
			$this->post = $params;
		}
		public function get_body_params() {
			return $this->post;
		}
	}
}
