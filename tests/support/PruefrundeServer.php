<?php
/**
 * Grundlage fuer die Tests der Pruefrunde vom 05.12.2026 (Serverseite): schlichte Ersatzklassen fuer
 * REST-Anfrage und -Antwort, ein Netzwerk aus mehreren Websites und eine Fake-Datenbank, die
 * Buchungen und Termintypen getrennt liefert.
 *
 * Alles mit Pruefung, ob es schon da ist, falls ein anderes Paket dasselbe anlegt.
 *
 * @package FinesFinestBooking
 */

require_once __DIR__ . '/BrevoTestCase.php';

if ( ! class_exists( 'WP_REST_Request' ) ) {
	/**
	 * Anfrage mit Parametern und Kopfzeilen.
	 */
	class WP_REST_Request {

		public $params  = array();
		public $headers = array();

		public function __construct( $params = array(), $headers = array() ) {
			$this->params = $params;
			foreach ( $headers as $name => $value ) {
				$this->headers[ self::canonical( $name ) ] = $value;
			}
		}

		public static function canonical( $name ) {
			return str_replace( '-', '_', strtolower( (string) $name ) );
		}

		public function get_param( $key ) {
			return array_key_exists( $key, $this->params ) ? $this->params[ $key ] : null;
		}

		public function get_header( $name ) {
			$name = self::canonical( $name );

			return isset( $this->headers[ $name ] ) ? $this->headers[ $name ] : null;
		}
	}
}

if ( ! class_exists( 'WP_REST_Response' ) ) {
	/**
	 * Antwort mit Daten, Status und Kopfzeilen.
	 */
	class WP_REST_Response {

		public $data;
		public $status;
		public $headers = array();

		public function __construct( $data = null, $status = 200 ) {
			$this->data   = $data;
			$this->status = $status;
		}

		public function header( $key, $value ) {
			$this->headers[ $key ] = $value;
		}

		public function get_headers() {
			return $this->headers;
		}

		public function get_data() {
			return $this->data;
		}

		public function get_status() {
			return $this->status;
		}
	}
}

if ( ! function_exists( 'rest_convert_error_to_response' ) ) {
	function rest_convert_error_to_response( $error ) {
		$data   = $error->get_error_data();
		$status = is_array( $data ) && isset( $data['status'] ) ? (int) $data['status'] : 500;

		return new WP_REST_Response(
			array(
				'code'    => $error->get_error_code(),
				'message' => $error->get_error_message(),
			),
			$status
		);
	}
}

if ( ! function_exists( 'wp_get_nocache_headers' ) ) {
	/**
	 * Wie WordPress 6.0: ohne no-store, Last-Modified als false.
	 */
	function wp_get_nocache_headers() {
		return array(
			'Expires'       => 'Wed, 11 Jan 1984 05:00:00 GMT',
			'Cache-Control' => 'no-cache, must-revalidate, max-age=0',
			'Last-Modified' => false,
		);
	}
}

if ( ! function_exists( 'sanitize_textarea_field' ) ) {
	function sanitize_textarea_field( $text ) {
		return is_scalar( $text ) ? trim( strip_tags( (string) $text ) ) : '';
	}
}

if ( ! function_exists( 'wp_mkdir_p' ) ) {
	function wp_mkdir_p( $dir ) {
		return is_dir( $dir ) || mkdir( $dir, 0777, true );
	}
}

if ( ! function_exists( 'wp_generate_uuid4' ) ) {
	function wp_generate_uuid4() {
		return '00000000-0000-4000-8000-' . bin2hex( random_bytes( 6 ) );
	}
}

if ( ! function_exists( 'wp_remote_request' ) ) {
	/**
	 * Gestellte Antworten wie in tests/BrevoMailsTest.php: $GLOBALS['ffbooking_test_http'] der Reihe nach,
	 * je Eintrag [ Status, Inhalt ] oder ein WP_Error. Jeder Aufruf landet in $GLOBALS['ffbooking_test_http_calls'].
	 */
	function wp_remote_request( $url, $args = array() ) {
		$GLOBALS['ffbooking_test_http_calls'][] = array(
			'method' => isset( $args['method'] ) ? $args['method'] : 'GET',
			'url'    => $url,
			'args'   => $args,
			'body'   => isset( $args['body'] ) ? ( is_string( $args['body'] ) ? json_decode( $args['body'], true ) : $args['body'] ) : null,
		);

		$next = ! empty( $GLOBALS['ffbooking_test_http'] ) ? array_shift( $GLOBALS['ffbooking_test_http'] ) : array( 500, array( 'message' => 'no answer prepared' ) );
		if ( $next instanceof WP_Error ) {
			return $next;
		}

		return array(
			'response' => array( 'code' => $next[0] ),
			'body'     => null === $next[1] ? '' : json_encode( $next[1] ),
			'headers'  => array(),
		);
	}
}

if ( ! function_exists( 'wp_remote_get' ) ) {
	function wp_remote_get( $url, $args = array() ) {
		$args['method'] = 'GET';

		return wp_remote_request( $url, $args );
	}
}

/*
 * Netzwerk aus mehreren Websites: $GLOBALS['ffbooking_test_sites'][ ID ] = Optionen dieser Website.
 * switch_to_blog() tauscht die Optionen und das Tabellenpraefix, restore_current_blog() stellt beides zurueck.
 */
if ( ! function_exists( 'is_multisite' ) ) {
	function is_multisite() {
		return ! empty( $GLOBALS['ffbooking_test_sites'] );
	}

	function get_sites( $args = array() ) {
		return array_keys( $GLOBALS['ffbooking_test_sites'] );
	}

	function switch_to_blog( $id ) {
		$GLOBALS['ffbooking_test_blog_stack'][] = array( $GLOBALS['ffbooking_test_options'], $GLOBALS['wpdb']->prefix, isset( $GLOBALS['ffbooking_test_blog'] ) ? $GLOBALS['ffbooking_test_blog'] : 1 );
		$GLOBALS['ffbooking_test_options']      = $GLOBALS['ffbooking_test_sites'][ $id ];
		$GLOBALS['ffbooking_test_blog']         = $id;
		$GLOBALS['wpdb']->prefix                = 1 === (int) $id ? 'wp_' : 'wp_' . (int) $id . '_';

		return true;
	}

	function restore_current_blog() {
		$GLOBALS['ffbooking_test_sites'][ $GLOBALS['ffbooking_test_blog'] ] = $GLOBALS['ffbooking_test_options'];
		list( $options, $prefix, $blog )                                   = array_pop( $GLOBALS['ffbooking_test_blog_stack'] );
		$GLOBALS['ffbooking_test_options']                                 = $options;
		$GLOBALS['ffbooking_test_blog']                                    = $blog;
		$GLOBALS['wpdb']->prefix                                           = $prefix;

		return true;
	}
}

/**
 * Oeffnet die geschuetzten Helfer von FFBooking_Rest fuer die Tests.
 */
class FFBooking_Rest_Probe extends FFBooking_Rest {

	/**
	 * Gueltige Formularwerte (issued, token) fuer eine Anfrage.
	 *
	 * @param int $age Alter des Tokens in Sekunden.
	 * @return array
	 */
	public static function guard( $age = 10 ) {
		$issued = time() - $age;

		return array(
			'issued' => $issued,
			'token'  => self::make_token( $issued ),
		);
	}

	public static function rate_limit() {
		return self::check_rate_limit();
	}
}

/**
 * Fake-Datenbank fuer Buchen und Verschieben: Termintypen und Buchung getrennt, dazu insert().
 *
 * types: Termintyp-Zeilen nach ID. booking: Antwort auf Abfragen einer einzelnen Buchung.
 * day_rows: Antwort auf FFBooking_Bookings::in_range() mit Termintyp (Zaehlung fuer das Tageslimit).
 * Alle anderen Abfragen der Buchungstabelle laufen wie in FFBooking_Fake_Wpdb ueber results.
 */
class FFBooking_Server_Wpdb extends FFBooking_Fake_Wpdb {

	public $types    = array();
	public $booking  = null;
	public $day_rows = array();
	public $inserts  = array();

	public function get_row( $query, $output = null ) {
		$this->queries[] = $query;
		if ( false !== strpos( $query, 'ffbooking_event_types' ) ) {
			if ( preg_match( "/id = '?(\d+)/", $query, $m ) && isset( $this->types[ (int) $m[1] ] ) ) {
				return $this->types[ (int) $m[1] ];
			}
			return null;
		}

		return $this->booking;
	}

	public function get_results( $query, $output = null ) {
		if ( false !== strpos( $query, 'ffbooking_event_types' ) ) {
			$this->queries[] = $query;
			return array_values( $this->types );
		}
		if ( false !== strpos( $query, "status = 'confirmed' AND event_type_id =" ) && false !== strpos( $query, 'end_utc >' ) ) {
			$this->queries[] = $query;
			return $this->day_rows;
		}

		return parent::get_results( $query, $output );
	}

	public function insert( $table, $data, $format = null ) {
		$this->inserts[] = array(
			'table' => $table,
			'data'  => $data,
		);
		$this->insert_id = 77;

		return 1;
	}
}
