<?php
/**
 * REST-Endpunkte fuer Slots, Buchung und Storno.
 *
 * @package FinesFinestBooking
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Oeffentliche Schnittstelle des Buchungsformulars.
 */
class FFBooking_Rest {

	const NS = 'ffbooking/v1';

	/**
	 * Hooks registrieren.
	 */
	public static function init() {
		add_action( 'rest_api_init', array( __CLASS__, 'register_routes' ) );
		add_filter( 'rest_allowed_cors_headers', array( __CLASS__, 'allow_reschedule_header' ) );
	}

	/**
	 * Erlaubt die Kopfzeile X-FFB-Reschedule, wenn die REST-Adresse auf einer anderen Herkunft liegt als die
	 * Seite (mit und ohne www, Domain-Mapping). Sonst scheitert die Voranfrage des Browsers und beim
	 * Verschieben laden keine freien Zeiten.
	 *
	 * @param string[] $headers Erlaubte Kopfzeilen.
	 * @return string[]
	 */
	public static function allow_reschedule_header( $headers ) {
		$headers   = is_array( $headers ) ? $headers : array();
		$headers[] = 'X-FFB-Reschedule';

		return $headers;
	}

	/**
	 * Routen registrieren.
	 */
	public static function register_routes() {
		register_rest_route(
			self::NS,
			'/session',
			array(
				'methods'             => 'GET',
				'callback'            => array( __CLASS__, 'session' ),
				'permission_callback' => '__return_true',
			)
		);

		register_rest_route(
			self::NS,
			'/slots',
			array(
				'methods'             => 'GET',
				'callback'            => array( __CLASS__, 'slots' ),
				'permission_callback' => '__return_true',
				'args'                => array(
					'event' => array(
						'required' => true,
						'type'     => 'string',
					),
					'from'  => array(
						'required' => false,
						'type'     => 'string',
					),
					'days'  => array(
						'required' => false,
						'type'     => 'integer',
					),
				),
			)
		);

		register_rest_route(
			self::NS,
			'/book',
			array(
				'methods'             => 'POST',
				'callback'            => array( __CLASS__, 'book' ),
				'permission_callback' => '__return_true',
			)
		);

		register_rest_route(
			self::NS,
			'/cancel',
			array(
				'methods'             => 'POST',
				'callback'            => array( __CLASS__, 'cancel' ),
				'permission_callback' => '__return_true',
			)
		);

		// Der Schluessel aus dem Mail-Link ist der Schutz, wie bei der Absage.
		register_rest_route(
			self::NS,
			'/reschedule',
			array(
				'methods'             => 'POST',
				'callback'            => array( __CLASS__, 'reschedule' ),
				'permission_callback' => '__return_true',
			)
		);

		register_rest_route(
			self::NS,
			'/operator-cancel',
			array(
				'methods'             => 'POST',
				'callback'            => array( __CLASS__, 'operator_cancel' ),
				'permission_callback' => '__return_true',
			)
		);
	}

	/**
	 * Liefert ein frisches Formular-Token. Wird nie gecacht.
	 *
	 * @return WP_REST_Response
	 */
	public static function session() {
		$issued = time();

		return self::no_store(
			new WP_REST_Response(
				array(
					'token'  => self::make_token( $issued ),
					'issued' => $issued,
				),
				200
			)
		);
	}

	/**
	 * Verbietet Zwischenspeichern der Antwort.
	 *
	 * WordPress schickt diese Kopfzeilen bei REST nur fuer Angemeldete. Ein Cache, der REST-GETs vorhaelt,
	 * gaebe sonst allen Besucher*innen dasselbe Formular-Token und veraltete freie Zeiten. Fehler werden
	 * dafuer in eine Antwort gewandelt, so wie es der REST-Server danach selbst taete.
	 *
	 * @param WP_REST_Response|WP_Error $response Antwort.
	 * @return WP_REST_Response|WP_Error
	 */
	public static function no_store( $response ) {
		if ( is_wp_error( $response ) && function_exists( 'rest_convert_error_to_response' ) ) {
			$response = rest_convert_error_to_response( $response );
		}
		if ( ! is_object( $response ) || ! method_exists( $response, 'header' ) ) {
			return $response;
		}

		$headers = function_exists( 'wp_get_nocache_headers' ) ? (array) wp_get_nocache_headers() : array();
		foreach ( $headers as $name => $value ) {
			// Last-Modified steht dort als false: Die Zeile soll fehlen, nicht leer mitgehen.
			if ( is_string( $value ) && '' !== $value ) {
				$response->header( $name, $value );
			}
		}
		$response->header( 'Cache-Control', 'no-store, no-cache, must-revalidate, max-age=0, private' );
		$response->header( 'Vary', 'X-FFB-Reschedule' );

		return $response;
	}

	/**
	 * Parameter als Text. Felder (name[]=a) und andere Nicht-Texte zaehlen als leer, statt zu "Array" zu werden.
	 *
	 * @param WP_REST_Request $request Anfrage.
	 * @param string          $key     Name des Parameters.
	 * @return string
	 */
	protected static function text_param( $request, $key ) {
		$value = $request->get_param( $key );

		return is_scalar( $value ) ? (string) $value : '';
	}

	/**
	 * Schluessel zum Verschieben bei der Abfrage der freien Zeiten.
	 *
	 * Das Formular schickt ihn in der Kopfzeile X-FFB-Reschedule, damit er nicht in Server-Logs und im
	 * Verlauf landet. Der Parameter reschedule gilt weiter, etwa fuer eine noch offene Seite mit altem Skript.
	 *
	 * @param WP_REST_Request $request Anfrage.
	 * @return string
	 */
	public static function reschedule_key( $request ) {
		$header = method_exists( $request, 'get_header' ) ? $request->get_header( 'X-FFB-Reschedule' ) : '';
		if ( is_string( $header ) && '' !== trim( $header ) ) {
			return trim( $header );
		}

		return self::text_param( $request, 'reschedule' );
	}

	/**
	 * Adresse der Besucher*in fuer das Rate-Limit.
	 *
	 * Hinter einem Proxy oder CDN steht in REMOTE_ADDR dessen Adresse, alle Besucher*innen teilen sich dann
	 * ein Limit. Solche Websites reichen die echte Adresse ueber den Filter ffbooking_client_ip durch.
	 *
	 * @return string
	 */
	public static function client_ip() {
		$ip = isset( $_SERVER['REMOTE_ADDR'] ) ? sanitize_text_field( wp_unslash( $_SERVER['REMOTE_ADDR'] ) ) : '';

		/**
		 * Adresse der Besucher*in fuer das Rate-Limit der Buchung.
		 *
		 * @param string $ip Adresse aus REMOTE_ADDR.
		 */
		$ip = apply_filters( 'ffbooking_client_ip', $ip );

		return is_scalar( $ip ) ? sanitize_text_field( (string) $ip ) : '';
	}

	/**
	 * Geheimnis dieses Plugins fuer Formular-Token und IP-Hash.
	 *
	 * Wird beim ersten Gebrauch zufaellig erzeugt und in der Datenbank abgelegt. Es hat nichts mit den
	 * Schluesseln und Salzen von WordPress zu tun, die der Anmeldung vorbehalten bleiben.
	 *
	 * @return string
	 */
	protected static function secret() {
		return self::plugin_secret();
	}

	/**
	 * Geheimnis des Plugins fuer andere Klassen, etwa die Verschluesselung der Zugangsdaten.
	 *
	 * @return string
	 */
	public static function plugin_secret() {
		$secret = get_option( 'ffbooking_secret' );
		if ( is_string( $secret ) && strlen( $secret ) >= 32 ) {
			return $secret;
		}

		$secret = wp_generate_password( 64, true, true );

		// Waren zwei Aufrufe gleichzeitig dran, gilt der Wert, der zuerst gespeichert wurde.
		if ( ! add_option( 'ffbooking_secret', $secret, '', false ) ) {
			$stored = get_option( 'ffbooking_secret' );
			if ( is_string( $stored ) && strlen( $stored ) >= 32 ) {
				$secret = $stored;
			}
		}

		return $secret;
	}

	/**
	 * Erzeugt ein HMAC-Token.
	 *
	 * @param int $issued Zeitstempel.
	 * @return string
	 */
	protected static function make_token( $issued ) {
		return hash_hmac( 'sha256', 'ffb|' . $issued, self::secret() );
	}

	/**
	 * Prueft Token, Alter und Honeypot.
	 *
	 * @param WP_REST_Request $request Anfrage.
	 * @param int             $min_age Mindestalter des Tokens in Sekunden.
	 * @return true|WP_Error
	 */
	protected static function check_guard( $request, $min_age = 3 ) {
		$issued = (int) $request->get_param( 'issued' );
		$token  = self::text_param( $request, 'token' );
		$trap   = self::text_param( $request, 'website_url' );

		if ( '' !== trim( $trap ) ) {
			return new WP_Error( 'ffbooking_bot', __( 'Invalid request.', 'fines-finest-booking' ), array( 'status' => 400 ) );
		}

		if ( ! $issued || ! $token || ! hash_equals( self::make_token( $issued ), $token ) ) {
			return new WP_Error( 'ffbooking_token', __( 'Your session has expired. Please reload the page.', 'fines-finest-booking' ), array( 'status' => 403 ) );
		}

		$age = time() - $issued;
		if ( $min_age > 0 && $age < $min_age ) {
			return new WP_Error( 'ffbooking_too_fast', __( 'That was too fast. Please try again.', 'fines-finest-booking' ), array( 'status' => 400 ) );
		}
		if ( $age > 7200 ) {
			return new WP_Error( 'ffbooking_expired', __( 'Your session has expired. Please reload the page.', 'fines-finest-booking' ), array( 'status' => 403 ) );
		}

		return true;
	}

	/**
	 * Zeitstempel und HMAC-Token fuer ein Formular ohne Skript (Entscheidung ueber eine Anfrage).
	 *
	 * @return array issued und token.
	 */
	public static function form_guard() {
		$issued = time();

		return array(
			'issued' => $issued,
			'token'  => self::make_token( $issued ),
		);
	}

	/**
	 * Stammt ein Formular von dieser Website und ist es hoechstens zwei Stunden alt?
	 *
	 * @param int    $issued Zeitstempel aus form_guard().
	 * @param string $token  Token aus form_guard().
	 * @return bool
	 */
	public static function check_form( $issued, $token ) {
		$age = time() - (int) $issued;

		return (int) $issued > 0 && hash_equals( self::make_token( (int) $issued ), (string) $token ) && $age >= 0 && $age <= 7200;
	}

	/**
	 * Einfaches Rate-Limit pro IP.
	 *
	 * @return true|WP_Error
	 */
	protected static function check_rate_limit() {
		$limit = (int) ffbooking_get_setting( 'rate_limit', 5 );
		if ( $limit <= 0 ) {
			return true;
		}

		$key = 'ffbooking_rl_' . hash_hmac( 'sha256', self::client_ip(), self::secret() );

		$count = (int) get_transient( $key );
		if ( $count >= $limit ) {
			return new WP_Error(
				'ffbooking_rate',
				sprintf(
					/* translators: %s: email address */
					__( 'Too many booking attempts. Please try again in an hour or send me an email: %s', 'fines-finest-booking' ),
					FFBooking_Shortcode::contact_email()
				),
				array( 'status' => 429 )
			);
		}

		set_transient( $key, $count + 1, HOUR_IN_SECONDS );

		return true;
	}

	/**
	 * Abrufe der freien Zeiten je Adresse in zehn Minuten. Grosszuegig: Das Formular fragt je Seitenaufruf
	 * und je Wechsel des Termintyps einmal. Wer in einer Schleife fragt, loest sonst jedes Mal Abfragen
	 * bei Google aus.
	 */
	const SLOTS_LIMIT  = 120;
	const SLOTS_WINDOW = 600;

	/**
	 * Feste Stufen fuer den Parameter days. Jede Stufe hat bei Google einen eigenen Zwischenspeicher,
	 * mit wenigen Stufen laesst sich der nicht mit beliebig vielen Zeitraeumen umgehen.
	 */
	const DAY_STEPS = array( 7, 14, 30, 45, 60 );

	/**
	 * Rundet die gewuenschte Zahl der Tage auf die naechste Stufe auf. Das Formular bekommt so immer
	 * mindestens, was es anfragt. Der Buchungshorizont des Termintyps begrenzt das Ergebnis wie bisher.
	 *
	 * @param mixed $days Parameter days der Anfrage.
	 * @return int
	 */
	public static function round_days( $days ) {
		$days = is_scalar( $days ) ? (int) $days : 0;
		if ( $days < 1 ) {
			$days = 14;
		}

		foreach ( self::DAY_STEPS as $step ) {
			if ( $days <= $step ) {
				return $step;
			}
		}

		return 60;
	}

	/**
	 * Laesst von den berechneten Tagen nur die im gewuenschten Zeitraum uebrig.
	 *
	 * @param array  $days   Tage aus FFBooking_Availability::get_slots(), je mit date (Y-m-d).
	 * @param array  $event  Termintyp.
	 * @param string $from   Startdatum Y-m-d, leer fuer heute.
	 * @param int    $wanted Gewuenschte Zahl der Tage.
	 * @return array
	 */
	public static function trim_days( $days, $event, $from, $wanted ) {
		// Dieselbe Uhr wie FFBooking_Availability::get_slots().
		$range = FFBooking_Availability::range( $event, new DateTimeImmutable( 'now', ffbooking_timezone() ), $from, $wanted );
		$end   = $range['end']->format( 'Y-m-d' );

		return array_values(
			array_filter(
				(array) $days,
				static function ( $day ) use ( $end ) {
					return isset( $day['date'] ) && (string) $day['date'] < $end;
				}
			)
		);
	}

	/**
	 * Limit fuer die Abfrage der freien Zeiten je Adresse: 120 Abrufe in zehn Minuten. Gezaehlt werden nur
	 * Abrufe, die eine Anfrage bei Google ausloesen, siehe do_slots().
	 *
	 * Die Adresse kommt aus client_ip(), hinter einem Proxy also ueber den Filter ffbooking_client_ip.
	 *
	 * @return true|WP_Error
	 */
	protected static function check_slots_limit() {
		/**
		 * Abrufe der freien Zeiten je Adresse in zehn Minuten. 0 schaltet das Limit ab.
		 *
		 * @param int $limit Ab Werk 120.
		 */
		return self::check_window_limit( 'slots', (int) apply_filters( 'ffbooking_slots_rate_limit', self::SLOTS_LIMIT ) );
	}

	/**
	 * Limit je Adresse in zehn Minuten, mit eigenem Zaehler je Zweck.
	 *
	 * @param string $name  Zweck: slots (freie Zeiten), ics (Kalenderdatei) oder request (Entscheidung ueber eine Anfrage).
	 *                      Bei ics und request zaehlen nur falsche Schluessel.
	 * @param int    $limit Abrufe in zehn Minuten, 0 schaltet das Limit ab.
	 * @return true|WP_Error
	 */
	public static function check_window_limit( $name, $limit ) {
		if ( $limit <= 0 ) {
			return true;
		}

		$key   = 'ffbooking_rl_' . $name . '_' . substr( hash_hmac( 'sha256', self::client_ip(), self::secret() ), 0, 32 );
		$now   = time();
		$state = get_transient( $key );
		// Beginn des Fensters und Zaehler. So faengt das Fenster nicht mit jedem Abruf neu an.
		if ( ! is_array( $state ) || ! isset( $state['start'], $state['count'] ) || $now - (int) $state['start'] >= self::SLOTS_WINDOW ) {
			$state = array(
				'start' => $now,
				'count' => 0,
			);
		}

		if ( (int) $state['count'] >= $limit ) {
			return new WP_Error( 'ffbooking_rate', __( 'Too many requests from your connection. Please wait a few minutes and try again.', 'fines-finest-booking' ), array( 'status' => 429 ) );
		}

		++$state['count'];
		set_transient( $key, $state, max( 1, self::SLOTS_WINDOW - ( $now - (int) $state['start'] ) ) );

		return true;
	}

	/**
	 * So oft laesst sich eine Buchung je Stunde verschieben. Jedes Verschieben loest zwei Mails und
	 * Anfragen an Google und Brevo aus, wer den Link hat, soll das nicht in einer Schleife tun koennen.
	 */
	const MOVE_LIMIT = 5;

	/**
	 * Ist das Limit fuers Verschieben dieser Buchung erreicht?
	 *
	 * @param int $booking_id Buchungs-ID.
	 * @return bool
	 */
	public static function move_limit_reached( $booking_id ) {
		return count( self::recent_moves( $booking_id ) ) >= self::MOVE_LIMIT;
	}

	/**
	 * Zeitpunkte, zu denen die Buchung in der letzten Stunde verschoben wurde.
	 *
	 * Gemerkt werden die Zeitpunkte, nicht nur eine Zahl: Sonst finge die Stunde mit jedem Verschieben
	 * neu an und fuenf Mal ueber einen Tag verteilt sperrten auch.
	 *
	 * @param int $booking_id Buchungs-ID.
	 * @return int[] Zeitstempel.
	 */
	protected static function recent_moves( $booking_id ) {
		$moves = get_transient( 'ffbooking_rl_move_' . (int) $booking_id );
		$since = ffbooking_now_utc()->getTimestamp() - HOUR_IN_SECONDS;

		return array_values(
			array_filter(
				is_array( $moves ) ? array_map( 'intval', $moves ) : array(),
				static function ( $time ) use ( $since ) {
					return $time > $since;
				}
			)
		);
	}

	/**
	 * Zaehlt ein gelungenes Verschieben, eine Stunde lang.
	 *
	 * @param int $booking_id Buchungs-ID.
	 */
	public static function count_move( $booking_id ) {
		$moves   = self::recent_moves( $booking_id );
		$moves[] = ffbooking_now_utc()->getTimestamp();
		set_transient( 'ffbooking_rl_move_' . (int) $booking_id, $moves, HOUR_IN_SECONDS );
	}

	/**
	 * So viele Versuche je Buchung und Stunde, ob gelungen oder nicht. Jeder Versuch fragt Google frisch nach
	 * den belegten Zeiten. Wer den Link hat, soll mit ungueltigen Zeiten nicht in einer Schleife Googles
	 * Kontingent verbrauchen koennen.
	 */
	const MOVE_TRY_LIMIT = 20;

	/**
	 * Zaehlt einen Versuch, die Buchung zu verschieben, und meldet, ob das Limit schon erreicht war.
	 *
	 * @param int $booking_id Buchungs-ID.
	 * @return bool True: Limit erreicht, dieser Versuch laeuft nicht mehr.
	 */
	protected static function move_tries_reached( $booking_id ) {
		$key   = 'ffbooking_rl_movetry_' . (int) $booking_id;
		$now   = ffbooking_now_utc()->getTimestamp();
		$state = get_transient( $key );
		// Beginn des Fensters und Zaehler, wie beim Limit der Terminabfrage.
		if ( ! is_array( $state ) || ! isset( $state['start'], $state['count'] ) || $now - (int) $state['start'] >= HOUR_IN_SECONDS ) {
			$state = array(
				'start' => $now,
				'count' => 0,
			);
		}

		if ( (int) $state['count'] >= self::MOVE_TRY_LIMIT ) {
			return true;
		}

		++$state['count'];
		set_transient( $key, $state, max( 1, HOUR_IN_SECONDS - ( $now - (int) $state['start'] ) ) );

		return false;
	}

	/**
	 * Fuehrt etwas in der Sprache aus, in der die Endkund*in ihre Mails bekommt (Sprache des Termintyps).
	 *
	 * Die Seiten zum Absagen und Verschieben schalten selbst um. Ihre REST-Antworten (Erfolgsmeldung,
	 * Datum, Fehlermeldungen) kaemen sonst in der Sprache der Website. Ohne Link, ohne Buchung oder bei
	 * gleicher Sprache laeuft der Aufruf unveraendert. Die Wege der Betreiber*in rufen das nicht auf.
	 *
	 * @param string   $token    Schluessel der Endkund*in aus dem Link, leer ohne Link.
	 * @param callable $callback Was ausgefuehrt wird.
	 * @return mixed Rueckgabe von $callback.
	 */
	public static function in_booking_locale( $token, $callback ) {
		$switched = false;
		$before   = null;
		$token    = (string) $token;

		if ( '' !== $token && function_exists( 'switch_to_locale' ) && function_exists( 'determine_locale' ) ) {
			$booking = FFBooking_Bookings::get_by_token( $token );
			if ( $booking ) {
				$locale = FFBooking_Mailer::mail_locale( 'rescheduled', FFBooking_Event_Types::get( (int) $booking['event_type_id'] ) );
				if ( determine_locale() !== $locale ) {
					// Die Sprache der Website merken: Mails an die Betreiber*in bleiben in ihr, auch wenn
					// der Aufruf gleich in der Sprache des Termintyps laeuft.
					$before                        = FFBooking_Mailer::$site_locale;
					FFBooking_Mailer::$site_locale = FFBooking_Mailer::site_locale();
					$switched                      = switch_to_locale( $locale );
					if ( ! $switched ) {
						FFBooking_Mailer::$site_locale = $before;
					}
				}
			}
		}

		try {
			return call_user_func( $callback );
		} finally {
			if ( $switched ) {
				FFBooking_Mailer::$site_locale = $before;
				if ( function_exists( 'restore_previous_locale' ) ) {
					restore_previous_locale();
				}
			}
		}
	}

	/**
	 * Antwort, wenn belegte Zeiten nicht ermittelt werden koennen. Der Grund steht im Fehlerprotokoll.
	 *
	 * @return WP_Error
	 */
	protected static function busy_unavailable_error() {
		return new WP_Error( 'ffbooking_busy_unavailable', __( 'Available times cannot be loaded right now. Please try again in a few minutes.', 'fines-finest-booking' ), array( 'status' => 503 ) );
	}

	/**
	 * Freie Slots.
	 *
	 * @param WP_REST_Request $request Anfrage.
	 * @return WP_REST_Response|WP_Error
	 */
	public static function slots( $request ) {
		return self::no_store( self::slots_in_locale( $request ) );
	}

	/**
	 * Freie Zeiten in der Sprache der Buchung, wenn der Aufruf vom Verschieben kommt.
	 *
	 * @param WP_REST_Request $request Anfrage.
	 * @return WP_REST_Response|WP_Error
	 */
	protected static function slots_in_locale( $request ) {
		return self::in_booking_locale(
			self::reschedule_key( $request ),
			static function () use ( $request ) {
				return self::do_slots( $request );
			}
		);
	}

	/**
	 * Freie Zeiten, siehe slots().
	 *
	 * @param WP_REST_Request $request Anfrage.
	 * @return WP_REST_Response|WP_Error
	 */
	protected static function do_slots( $request ) {
		$event = FFBooking_Event_Types::get_by_slug( self::text_param( $request, 'event' ) );

		// Die Vorschau aus dem Backend zeigt auch Termintypen, die noch nicht buchbar sind.
		// Das gilt nur fuer angemeldete Admins, die Anfrage traegt dafuer den REST-Nonce.
		$preview = $request->get_param( 'preview' ) && current_user_can( 'manage_options' );

		if ( ! $event || ( ! $event['active'] && ! $preview ) ) {
			return new WP_Error( 'ffbooking_unknown_event', __( 'This appointment type does not exist.', 'fines-finest-booking' ), array( 'status' => 404 ) );
		}

		$from = self::text_param( $request, 'from' );
		if ( $from && ! preg_match( '/^\d{4}-\d{2}-\d{2}$/', $from ) ) {
			$from = '';
		}

		// Gerechnet wird mit einer festen Stufe (wenige Zwischenspeicher bei Google), geliefert werden danach
		// nur die Tage, nach denen gefragt wurde.
		$wanted = is_scalar( $request->get_param( 'days' ) ) ? (int) $request->get_param( 'days' ) : 0;
		if ( $wanted < 1 ) {
			$wanted = 14;
		}
		$days = self::round_days( $wanted );

		// Das Limit zaehlt nur Abrufe, die eine Anfrage bei Google ausloesen. Stehen die belegten Zeiten im
		// Zwischenspeicher (oder ist Google nicht verbunden), kostet der Abruf nichts und schreibt keinen
		// Zaehler. Hinter einem Proxy oder CDN teilen sich alle Besucher*innen eine Adresse: So bekommen sie
		// auch bei erreichtem Limit weiter Antwort, solange der Zwischenspeicher sie hergibt.
		if ( ! $preview && FFBooking_Availability::asks_google( $event, $from, $days ) ) {
			$limit = self::check_slots_limit();
			if ( is_wp_error( $limit ) ) {
				return $limit;
			}
		}

		// Beim Verschieben zaehlt die eigene Buchung nicht als belegt.
		$ignore = null;
		$token  = self::reschedule_key( $request );
		if ( '' !== $token ) {
			$ignore = self::reschedulable( $token );
			if ( is_wp_error( $ignore ) ) {
				return $ignore;
			}
			$allowed = self::check_target( $ignore, $event );
			if ( is_wp_error( $allowed ) ) {
				return $allowed;
			}
		}

		$data = FFBooking_Availability::get_slots( $event, $from, $days, null, $ignore );
		if ( is_wp_error( $data ) ) {
			return self::busy_unavailable_error();
		}
		$data['days'] = self::trim_days( $data['days'], $event, $from, $wanted );

		if ( $ignore ) {
			// Nur die Schluessel der offenen Fragen. Alte Antworten verlassen den Server nie.
			$data['reschedule'] = array( 'ask' => FFBooking_Bookings::questions_to_ask( $ignore, $event ) );
		}

		$data['event'] = array(
			'slug'        => $event['slug'],
			'title'       => $event['title'],
			'description' => wpautop( $event['description'] ),
			'duration'    => $event['duration'],
			'location'    => $event['location'],
			'questions'   => $event['questions'],
		);
		if ( ! empty( $event['requires_approval'] ) ) {
			// Das Formular nennt den Knopf dann "Termin anfragen". Ohne Anfrage bleibt die Antwort wie bisher.
			$data['event']['requires_approval'] = true;
		}

		return new WP_REST_Response( $data, 200 );
	}

	/**
	 * Hoechstlaengen der Kontaktfelder. Die Spalten fassen mehr (name und email 200, phone 60), ein Name
	 * ueber 120 Zeichen ist aber keiner. Ohne Pruefung scheitert das Speichern im strikten MySQL-Modus
	 * erst in der Datenbank, mit einer Meldung, die niemandem hilft.
	 */
	const MAX_NAME  = 120;
	const MAX_EMAIL = 200;
	const MAX_PHONE = 60;

	/**
	 * Liest und prueft Name, Mailadresse und Telefonnummer einer Buchung.
	 *
	 * @param WP_REST_Request $request Anfrage.
	 * @return array|WP_Error name, email, phone.
	 */
	public static function contact_fields( $request ) {
		$name  = sanitize_text_field( self::text_param( $request, 'name' ) );
		$email = sanitize_email( self::text_param( $request, 'email' ) );
		$phone = sanitize_text_field( self::text_param( $request, 'phone' ) );

		if ( mb_strlen( $name ) < 2 ) {
			return new WP_Error( 'ffbooking_name', __( 'Please enter your name.', 'fines-finest-booking' ), array( 'status' => 400 ) );
		}
		if ( mb_strlen( $name ) > self::MAX_NAME ) {
			return new WP_Error(
				'ffbooking_name',
				sprintf(
					/* translators: %d: maximum number of characters */
					__( 'This name is too long. Please use at most %d characters.', 'fines-finest-booking' ),
					self::MAX_NAME
				),
				array( 'status' => 400 )
			);
		}
		// Der Name steht in der Anrede der Bestaetigung. Mit einer Webadresse darin ginge ein fremder Link
		// im Namen dieser Website an eine beliebige Mailadresse.
		// Auch "bit.ly/x" oder "beispiel.info": Mailprogramme machen daraus von selbst einen Link.
		// "Dr. Max" und "J. R. R. Tolkien" bleiben erlaubt, weil nach dem Punkt ein Leerzeichen folgt.
		if ( false !== strpos( $name, '://' ) || false !== stripos( $name, 'www.' ) || false !== strpos( $name, '/' ) || preg_match( '/[\p{L}\p{N}-]\.\p{L}{2,}/u', $name ) ) {
			return new WP_Error( 'ffbooking_name', __( 'Please enter your name without a web address.', 'fines-finest-booking' ), array( 'status' => 400 ) );
		}
		if ( ! is_email( $email ) ) {
			return new WP_Error( 'ffbooking_email', __( 'This email address does not look right.', 'fines-finest-booking' ), array( 'status' => 400 ) );
		}
		if ( strlen( $email ) > self::MAX_EMAIL ) {
			return new WP_Error( 'ffbooking_email', __( 'This email address is too long.', 'fines-finest-booking' ), array( 'status' => 400 ) );
		}
		if ( mb_strlen( $phone ) > self::MAX_PHONE ) {
			return new WP_Error(
				'ffbooking_phone',
				sprintf(
					/* translators: %d: maximum number of characters */
					__( 'This phone number is too long. Please use at most %d characters.', 'fines-finest-booking' ),
					self::MAX_PHONE
				),
				array( 'status' => 400 )
			);
		}

		return array(
			'name'  => $name,
			'email' => $email,
			'phone' => $phone,
		);
	}

	/**
	 * Verschickt Bestaetigung und Benachrichtigung zu einer neuen Buchung.
	 *
	 * Nimmt der Mailversand eine der beiden nicht an, steht das im Log-Fenster, so wie bei der Erinnerung.
	 * Die Buchung bleibt gueltig. Eine abgeschaltete Mail ist kein Fehler.
	 *
	 * @param array $payload  Buchungsdaten.
	 * @param array $event    Termintyp.
	 * @param bool  $client   Bestaetigung an die Person schicken.
	 * @param bool  $operator Meldung an die Betreiber*in schicken.
	 */
	public static function send_booking_mails( $payload, $event, $client = true, $operator = true ) {
		$id = isset( $payload['id'] ) ? (int) $payload['id'] : 0;

		if ( $client && ! FFBooking_Mailer::send_confirmation( $payload, $event ) && FFBooking_Mail_Texts::enabled( 'confirmation', $event ) ) {
			FFBooking_Google::log(
				sprintf(
					/* translators: %d: booking ID */
					__( 'Confirmation email for booking #%d could not be sent. Check email sending in the settings.', 'fines-finest-booking' ),
					$id
				)
			);
		}
		if ( $operator && ! FFBooking_Mailer::send_notification( $payload, $event ) && FFBooking_Mail_Texts::enabled( 'operator_new', $event ) ) {
			FFBooking_Google::log(
				sprintf(
					/* translators: %d: booking ID */
					__( 'Notification email about booking #%d could not be sent. Check email sending in the settings.', 'fines-finest-booking' ),
					$id
				)
			);
		}
	}

	/**
	 * Nimmt eine Buchung entgegen.
	 *
	 * Verlangt der Termintyp eine Bestaetigung, entsteht eine Anfrage: Google bekommt keinen Eintrag und Brevo
	 * keinen Kontakt. Die Antwort traegt dann request (true) und deadline (Frist als Text), meet_url ist leer.
	 *
	 * @param WP_REST_Request $request Anfrage.
	 * @return WP_REST_Response|WP_Error
	 */
	public static function book( $request ) {
		$guard = self::check_guard( $request );
		if ( is_wp_error( $guard ) ) {
			return $guard;
		}

		$limit = self::check_rate_limit();
		if ( is_wp_error( $limit ) ) {
			return $limit;
		}

		$event = FFBooking_Event_Types::get_by_slug( self::text_param( $request, 'event' ) );
		if ( ! $event || ! $event['active'] ) {
			return new WP_Error( 'ffbooking_unknown_event', __( 'This appointment type does not exist.', 'fines-finest-booking' ), array( 'status' => 404 ) );
		}

		$contact = self::contact_fields( $request );
		if ( is_wp_error( $contact ) ) {
			return $contact;
		}
		$name   = $contact['name'];
		$email  = $contact['email'];
		$phone  = $contact['phone'];
		$source = mb_substr( sanitize_text_field( self::text_param( $request, 'source' ) ), 0, 150 );
		if ( FFBooking_Campaign::enabled() ) {
			// Kennung aus dem Anzeigenlink, bereinigt auf einen Kurztext. Nur mit Haken in den Einstellungen.
			$source = FFBooking_Campaign::compose( $source, $request->get_param( 'utm_source' ), $request->get_param( 'utm_content' ) );
		}

		if ( ! $request->get_param( 'consent' ) ) {
			return new WP_Error( 'ffbooking_consent', __( 'Without your consent to data processing I cannot set up the appointment.', 'fines-finest-booking' ), array( 'status' => 400 ) );
		}

		$answers = array();
		$raw     = (array) $request->get_param( 'answers' );

		foreach ( $event['questions'] as $question ) {
			$value = isset( $raw[ $question['key'] ] ) && is_scalar( $raw[ $question['key'] ] ) ? (string) $raw[ $question['key'] ] : '';
			$value = 'textarea' === $question['type'] ? sanitize_textarea_field( $value ) : sanitize_text_field( $value );

			if ( $question['required'] && '' === trim( $value ) ) {
				return new WP_Error(
					'ffbooking_required',
					sprintf(
						/* translators: %s: label of the form field */
						__( 'Please fill in the field "%s".', 'fines-finest-booking' ),
						$question['label']
					),
					array( 'status' => 400 )
				);
			}
			if ( '' !== $value ) {
				$answers[ $question['label'] ] = mb_substr( $value, 0, 2000 );
			}
		}

		$start_raw = self::text_param( $request, 'start' );
		try {
			$start = new DateTimeImmutable( $start_raw, new DateTimeZone( 'UTC' ) );
			$start = $start->setTimezone( new DateTimeZone( 'UTC' ) );
			$start = $start->setTime( (int) $start->format( 'H' ), (int) $start->format( 'i' ), 0 );
		} catch ( Exception $e ) {
			return new WP_Error( 'ffbooking_start', __( 'The selected time is invalid.', 'fines-finest-booking' ), array( 'status' => 400 ) );
		}

		// Mit frischer Abfrage bei Google: Ein eben von Hand eingetragener Termin zaehlt sofort, nicht erst
		// nach Ablauf des Zwischenspeichers.
		$valid = FFBooking_Availability::validate_slot( $event, $start, null, true );
		if ( is_wp_error( $valid ) ) {
			if ( 'ffbooking_slot_gone' === $valid->get_error_code() ) {
				return new WP_Error( $valid->get_error_code(), $valid->get_error_message(), array( 'status' => 409 ) );
			}

			// Google antwortet nicht: lieber keine Buchung als eine, die mit dem Kalender kollidiert.
			return self::busy_unavailable_error();
		}

		$is_request = ! empty( $event['requires_approval'] );
		$booking_id = FFBooking_Bookings::create(
			$event,
			$start,
			array(
				'name'    => $name,
				'email'   => $email,
				'phone'   => $phone,
				'source'  => $source,
				'answers' => $answers,
				'consent' => true, // Oben geprueft.
			),
			array( 'status' => $is_request ? FFBooking_Bookings::STATUS_PENDING : FFBooking_Bookings::STATUS_CONFIRMED )
		);

		if ( is_wp_error( $booking_id ) ) {
			return new WP_Error( $booking_id->get_error_code(), $booking_id->get_error_message(), array( 'status' => 409 ) );
		}

		$booking = FFBooking_Bookings::get( $booking_id );

		if ( $is_request ) {
			FFBooking_Requests::received( $booking, $event );

			return new WP_REST_Response(
				array(
					'ok'       => true,
					'request'  => true,
					'when'     => FFBooking_Mailer::format_datetime( $booking['start_utc'] ),
					'deadline' => FFBooking_Mailer::format_datetime( $booking['hold_until'] ),
					'meet_url' => '',
					'email'    => $email,
					'location' => $event['location'],
				),
				201
			);
		}

		$payload = FFBooking_Bookings::complete( $booking, $event );

		return new WP_REST_Response(
			array(
				'ok'       => true,
				'when'     => FFBooking_Mailer::format_datetime( $booking['start_utc'] ),
				'meet_url' => isset( $payload['meet_url'] ) ? $payload['meet_url'] : '',
				'email'    => $email,
				'location' => $event['location'],
			),
			201
		);
	}

	/**
	 * Storniert eine Buchung per Token.
	 *
	 * @param WP_REST_Request $request Anfrage.
	 * @return WP_REST_Response|WP_Error
	 */
	public static function cancel( $request ) {
		return self::in_booking_locale(
			self::text_param( $request, 'cancel_token' ),
			static function () use ( $request ) {
				return self::do_cancel( $request );
			}
		);
	}

	/**
	 * Absage, siehe cancel().
	 *
	 * @param WP_REST_Request $request Anfrage.
	 * @return WP_REST_Response|WP_Error
	 */
	protected static function do_cancel( $request ) {
		$guard = self::check_guard( $request, 0 );
		if ( is_wp_error( $guard ) ) {
			return $guard;
		}

		$key      = self::text_param( $request, 'cancel_token' );
		$withdraw = 0 === strpos( $key, FFBooking_Requests::WITHDRAW_PREFIX );
		if ( $withdraw ) {
			$key = substr( $key, strlen( FFBooking_Requests::WITHDRAW_PREFIX ) );
		}
		$booking = FFBooking_Bookings::get_by_token( $key );

		if ( ! $booking ) {
			return new WP_Error( 'ffbooking_not_found', __( 'There is no appointment for this link.', 'fines-finest-booking' ), array( 'status' => 404 ) );
		}
		if ( $withdraw || ! in_array( $booking['status'], array( FFBooking_Bookings::STATUS_CONFIRMED, FFBooking_Bookings::STATUS_CANCELLED ), true ) ) {
			return self::do_withdraw( $booking, $key );
		}
		if ( 'cancelled' === $booking['status'] ) {
			return new WP_REST_Response(
				array(
					'ok'      => true,
					'message' => __( 'This appointment had already been cancelled.', 'fines-finest-booking' ),
				),
				200
			);
		}
		// Wie bei der Absage durch die Betreiber*in: Ein Termin, der schon begonnen hat, wird nicht mehr abgesagt.
		if ( strtotime( $booking['start_utc'] . ' UTC' ) < ffbooking_now_utc()->getTimestamp() ) {
			return new WP_Error( 'ffbooking_past', __( 'This appointment is in the past.', 'fines-finest-booking' ), array( 'status' => 409 ) );
		}

		FFBooking_Bookings::cancel( (int) $booking['id'], true );

		return new WP_REST_Response(
			array(
				'ok'      => true,
				'message' => __( 'The appointment is cancelled. You will get a confirmation by email shortly.', 'fines-finest-booking' ),
			),
			200
		);
	}

	/**
	 * Zieht eine Anfrage zurueck oder nennt ihren Stand, wenn sie schon beendet oder bestaetigt ist.
	 *
	 * Hat die Betreiber*in in der Zwischenzeit bestaetigt, sagt dieser Aufruf den Termin nicht ab: Die Person
	 * hat auf "Anfrage zurueckziehen" gedrueckt und soll erst den neuen Stand sehen.
	 *
	 * @param array  $booking Buchung zum Schluessel.
	 * @param string $key     Schluessel der Person, wie er kam.
	 * @return WP_REST_Response|WP_Error
	 */
	protected static function do_withdraw( $booking, $key ) {
		// get_by_token() wirft fremde Zeichen weg. Hier zaehlt nur der Schluessel genau so, wie er in der Mail steht.
		if ( ! hash_equals( (string) $booking['token'], (string) $key ) ) {
			return new WP_Error( 'ffbooking_not_found', __( 'There is no appointment for this link.', 'fines-finest-booking' ), array( 'status' => 404 ) );
		}

		$result = FFBooking_Requests::withdraw( (int) $booking['id'] );
		if ( ! is_wp_error( $result ) ) {
			return new WP_REST_Response(
				array(
					'ok'      => true,
					'message' => __( 'Your request is withdrawn. The appointment does not take place.', 'fines-finest-booking' ),
				),
				200
			);
		}

		$fresh = FFBooking_Bookings::get( (int) $booking['id'] );
		$state = $fresh ? FFBooking_Bookings::current_state( $fresh ) : '';
		if ( FFBooking_Bookings::STATUS_CONFIRMED === $state ) {
			return new WP_Error( 'ffbooking_confirmed', __( 'Your request has been confirmed in the meantime. If you want to cancel the appointment, please reload this page.', 'fines-finest-booking' ), array( 'status' => 409 ) );
		}
		if ( '' === $state || FFBooking_Bookings::STATUS_PENDING === $state ) {
			// Sperre belegt oder Datenbankfehler: Die Anfrage steht noch.
			return new WP_Error( 'ffbooking_db', __( 'That did not work. Please try again in a moment.', 'fines-finest-booking' ), array( 'status' => 503 ) );
		}

		return new WP_REST_Response(
			array(
				'ok'      => true,
				'message' => FFBooking_Requests::state_text( $state ),
			),
			200
		);
	}
	/**
	 * Buchung zum Verschieben-Link, wenn sie sich jetzt verschieben laesst.
	 *
	 * @param string $token Schluessel aus dem Link (derselbe wie fuer die Absage).
	 * @return array|WP_Error
	 */
	protected static function reschedulable( $token ) {
		$booking = FFBooking_Bookings::get_by_token( $token );
		if ( ! $booking ) {
			return new WP_Error( 'ffbooking_not_found', __( 'There is no appointment for this link.', 'fines-finest-booking' ), array( 'status' => 404 ) );
		}

		$state = FFBooking_Bookings::reschedule_state( $booking, FFBooking_Event_Types::get( (int) $booking['event_type_id'] ) );
		if ( 'ok' !== $state ) {
			return new WP_Error( 'ffbooking_reschedule_' . $state, FFBooking_Shortcode::reschedule_state_text( $state ), array( 'status' => 409 ) );
		}

		return $booking;
	}

	/**
	 * Darf die Buchung auf diesen Termintyp wechseln? Gleicher Typ immer, ein anderer nur,
	 * wenn er buchbar ist und den Wechsel beim Verschieben erlaubt. Verlangt das Ziel eine Bestaetigung, geht es
	 * nie: Der Termin gaelte sonst sofort, ohne dass die Betreiber*in zugestimmt hat.
	 *
	 * @param array      $booking Buchung.
	 * @param array|null $event   Ziel-Termintyp.
	 * @return true|WP_Error
	 */
	public static function check_target( $booking, $event ) {
		if ( ! is_array( $event ) || empty( $event['active'] ) ) {
			return new WP_Error( 'ffbooking_unknown_event', __( 'This appointment type does not exist.', 'fines-finest-booking' ), array( 'status' => 404 ) );
		}
		if ( ! empty( $event['requires_approval'] ) || ( (int) $event['id'] !== (int) $booking['event_type_id'] && empty( $event['allow_switch_to'] ) ) ) {
			return new WP_Error( 'ffbooking_no_switch', __( 'You cannot switch to this appointment type.', 'fines-finest-booking' ), array( 'status' => 403 ) );
		}

		return true;
	}

	/**
	 * Verschiebt eine Buchung per Schluessel aus dem Mail-Link.
	 *
	 * @param WP_REST_Request $request Anfrage.
	 * @return WP_REST_Response|WP_Error
	 */
	public static function reschedule( $request ) {
		return self::in_booking_locale(
			self::text_param( $request, 'reschedule_token' ),
			static function () use ( $request ) {
				return self::do_reschedule( $request );
			}
		);
	}

	/**
	 * Verschieben, siehe reschedule().
	 *
	 * @param WP_REST_Request $request Anfrage.
	 * @return WP_REST_Response|WP_Error
	 */
	protected static function do_reschedule( $request ) {
		$guard = self::check_guard( $request, 0 );
		if ( is_wp_error( $guard ) ) {
			return $guard;
		}

		$booking = self::reschedulable( self::text_param( $request, 'reschedule_token' ) );
		if ( is_wp_error( $booking ) ) {
			return $booking;
		}

		$event   = FFBooking_Event_Types::get_by_slug( self::text_param( $request, 'event' ) );
		$allowed = self::check_target( $booking, $event );
		if ( is_wp_error( $allowed ) ) {
			return $allowed;
		}

		if ( self::move_limit_reached( (int) $booking['id'] ) ) {
			return new WP_Error(
				'ffbooking_rate',
				sprintf(
					/* translators: %s: email address */
					__( 'This appointment has been moved several times in the last hour. Please try again later or get in touch directly: %s', 'fines-finest-booking' ),
					FFBooking_Shortcode::contact_email()
				),
				array( 'status' => 429 )
			);
		}

		try {
			$start = new DateTimeImmutable( self::text_param( $request, 'start' ), new DateTimeZone( 'UTC' ) );
			$start = $start->setTimezone( new DateTimeZone( 'UTC' ) );
			$start = $start->setTime( (int) $start->format( 'H' ), (int) $start->format( 'i' ), 0 );
		} catch ( Exception $e ) {
			return new WP_Error( 'ffbooking_start', __( 'The selected time is invalid.', 'fines-finest-booking' ), array( 'status' => 400 ) );
		}

		$answers = FFBooking_Bookings::merge_answers( $booking, $event, (array) $request->get_param( 'answers' ) );
		if ( is_wp_error( $answers ) ) {
			return new WP_Error( $answers->get_error_code(), $answers->get_error_message(), array( 'status' => 400 ) );
		}

		// Jeder Versuch zaehlt, bevor Google gefragt wird, auch der mit einer Zeit, die es nicht gibt.
		if ( self::move_tries_reached( (int) $booking['id'] ) ) {
			return new WP_Error(
				'ffbooking_rate',
				sprintf(
					/* translators: %s: email address */
					__( 'Too many attempts to move this appointment. Please try again in an hour or get in touch directly: %s', 'fines-finest-booking' ),
					FFBooking_Shortcode::contact_email()
				),
				array( 'status' => 429 )
			);
		}

		// Wie beim Buchen mit frischer Abfrage bei Google.
		$valid = FFBooking_Availability::validate_slot( $event, $start, $booking, true );
		if ( is_wp_error( $valid ) ) {
			if ( 'ffbooking_slot_gone' === $valid->get_error_code() ) {
				return new WP_Error( $valid->get_error_code(), $valid->get_error_message(), array( 'status' => 409 ) );
			}
			return self::busy_unavailable_error();
		}

		$moved = FFBooking_Bookings::reschedule( $booking, $event, $start, $answers );
		if ( is_wp_error( $moved ) ) {
			return new WP_Error( $moved->get_error_code(), $moved->get_error_message(), array( 'status' => 409 ) );
		}
		self::count_move( (int) $booking['id'] );

		return new WP_REST_Response(
			array(
				'ok'       => true,
				'when'     => FFBooking_Mailer::format_datetime( $moved['start_utc'] ),
				'title'    => $event['title'],
				'meet_url' => isset( $moved['meet_url'] ) ? (string) $moved['meet_url'] : '',
				'message'  => __( 'Your appointment has been moved. You will get an email with the new time shortly.', 'fines-finest-booking' ),
			),
			200
		);
	}

	/**
	 * Absage durch die Betreiber*in per Link aus der Mail "Neue Buchung", mit optionaler Nachricht.
	 *
	 * @param WP_REST_Request $request Anfrage.
	 * @return WP_REST_Response|WP_Error
	 */
	public static function operator_cancel( $request ) {
		$guard = self::check_guard( $request, 0 );
		if ( is_wp_error( $guard ) ) {
			return $guard;
		}

		$booking = FFBooking_Bookings::get_by_operator_token( self::text_param( $request, 'operator_token' ) );
		if ( ! $booking ) {
			return new WP_Error( 'ffbooking_not_found', __( 'There is no appointment for this link.', 'fines-finest-booking' ), array( 'status' => 404 ) );
		}
		if ( 'cancelled' === $booking['status'] ) {
			return new WP_REST_Response(
				array(
					'ok'      => true,
					'message' => __( 'This appointment had already been cancelled.', 'fines-finest-booking' ),
				),
				200
			);
		}
		$state = FFBooking_Bookings::current_state( $booking );
		if ( FFBooking_Bookings::STATUS_PENDING === $state ) {
			return new WP_Error( 'ffbooking_pending', __( 'This is still a request. Please use “Confirm or decline” in the email about the new request.', 'fines-finest-booking' ), array( 'status' => 409 ) );
		}
		if ( FFBooking_Bookings::STATUS_CONFIRMED !== $state ) {
			return new WP_REST_Response(
				array(
					'ok'      => true,
					'message' => FFBooking_Requests::state_text( $state ),
				),
				200
			);
		}
		if ( strtotime( $booking['start_utc'] . ' UTC' ) < time() ) {
			return new WP_Error( 'ffbooking_past', __( 'This appointment is in the past.', 'fines-finest-booking' ), array( 'status' => 409 ) );
		}

		FFBooking_Bookings::cancel( (int) $booking['id'], true, 'operator', self::text_param( $request, 'message' ) );

		return new WP_REST_Response(
			array(
				'ok'      => true,
				'message' => __( 'The appointment is cancelled. The email has been sent.', 'fines-finest-booking' ),
			),
			200
		);
	}
}
