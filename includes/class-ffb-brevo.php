<?php
/**
 * Brevo-Anbindung: legt Kontakte an oder aktualisiert sie.
 *
 * @package FinesFinestBooking
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Schlanker Client fuer die Brevo-Kontakt-API.
 */
class FFBooking_Brevo {

	const ENDPOINT = 'https://api.brevo.com/v3/contacts';

	/**
	 * Eigene Kontakt-Attribute des Plugins. Brevo ignoriert Attribute, die im Konto nicht angelegt sind.
	 */
	const OWN_ATTRIBUTES = array( 'FFB_TERMINTYP', 'FFB_TERMIN_AM', 'FFB_QUELLE' );

	/**
	 * Attribute fuer eigene Brevo-Automationen, mit ihrem Typ in Brevo. Beide beziehen sich auf den
	 * naechsten offenen Termin des Kontakts.
	 */
	const STATUS_ATTRIBUTES = array(
		'FFB_TERMIN_DATUM' => 'date',
		'FFB_STATUS'       => 'text',
	);

	/**
	 * Werte fuer FFB_STATUS. Fest und deutsch wie die Attributnamen, damit Automationen in Brevo
	 * nicht von der Sprache der Website abhaengen.
	 */
	const STATUS_BOOKED      = 'gebucht';
	const STATUS_RESCHEDULED = 'verschoben';
	const STATUS_CANCELLED   = 'abgesagt';

	/**
	 * Option mit den Namensfeldern des Kontos: deutsche Konten haben VORNAME und NACHNAME,
	 * englische FIRSTNAME und LASTNAME.
	 */
	const NAME_OPTION = 'ffbooking_brevo_name_keys';

	/**
	 * Ist Brevo eingerichtet?
	 *
	 * @return bool
	 */
	public static function is_configured() {
		return (bool) ffbooking_get_setting( 'brevo_api_key' );
	}

	/**
	 * Legt einen Kontakt an bzw. aktualisiert ihn.
	 *
	 * @param array $booking Buchungsdaten.
	 * @param array $event   Termintyp.
	 * @return true|WP_Error
	 */
	public static function upsert_contact( $booking, $event ) {
		if ( ! self::is_configured() ) {
			return new WP_Error( 'ffbooking_brevo_off', __( 'Brevo is not set up.', 'fines-finest-booking' ) );
		}
		if ( ! self::wants_contact( $booking ) ) {
			return true;
		}

		$name  = trim( (string) $booking['name'] );
		$parts = preg_split( '/\s+/', $name );
		$first = array_shift( $parts );
		$last  = $parts ? implode( ' ', $parts ) : '';

		$keys = self::name_keys();

		$attributes = array(
			$keys[0]        => $first,
			$keys[1]        => $last,
			'FFB_TERMINTYP' => $event['title'],
			'FFB_TERMIN_AM' => $booking['start_local_date'],
			'FFB_QUELLE'    => ! empty( $booking['source'] ) ? $booking['source'] : __( 'Website booking', 'fines-finest-booking' ),
		);
		// Alle vier Terminfelder beziehen sich auf denselben Termin: den naechsten offenen dieses Kontakts.
		// Hat die Person schon einen frueheren Termin, bleiben Termintyp und Tag bei dem, sonst passten
		// FFB_TERMINTYP und FFB_TERMIN_AM (neuer Termin) nicht zu FFB_TERMIN_DATUM und FFB_STATUS (naechster).
		$next       = self::next_open( (string) $booking['email'] );
		$attributes = array_merge( $attributes, self::status_attributes( (string) $booking['email'], $booking, $next ) );
		if ( is_array( $next ) && ! empty( $next['start_utc'] ) ) {
			$next_event = FFBooking_Event_Types::get( (int) $next['event_type_id'] );
			if ( $next_event && isset( $next_event['title'] ) ) {
				$attributes['FFB_TERMINTYP'] = (string) $next_event['title'];
			}
			$attributes['FFB_TERMIN_AM'] = self::local_date( $next['start_utc'] );
		}

		$nr = isset( $booking['id'] ) ? (int) $booking['id'] : 0;

		if ( ! empty( $booking['phone'] ) ) {
			$sms = self::normalize_phone( $booking['phone'] );
			if ( '' === $sms ) {
				FFBooking_Google::log(
					sprintf(
						/* translators: %d: booking ID */
						__( 'Brevo, booking #%d: the phone number could not be converted to international format and was not passed on.', 'fines-finest-booking' ),
						$nr
					)
				);
			} else {
				$attributes['SMS'] = $sms;
			}
		}

		$result = self::send_contact( $booking['email'], $attributes );

		// Brevo lehnt die Nummer ab, etwa weil sie schon bei einem anderen Kontakt steht: noch einmal ohne Nummer.
		if ( is_wp_error( $result ) && isset( $attributes['SMS'] ) && 400 === (int) $result->get_error_data() ) {
			FFBooking_Google::log(
				sprintf(
					/* translators: 1: booking ID, 2: error message from Brevo */
					__( 'Brevo, booking #%1$d: phone number rejected (%2$s). Second attempt without the number.', 'fines-finest-booking' ),
					$nr,
					$result->get_error_message()
				)
			);
			unset( $attributes['SMS'] );
			$result = self::send_contact( $booking['email'], $attributes );
		}

		return $result;
	}

	/**
	 * Darf das Plugin den Brevo-Kontakt zu dieser Buchung anlegen oder nachziehen?
	 *
	 * Nein bei einem eigenen Eintrag ohne den Haken "Als Kontakt in Brevo anlegen": Dann geht zum Kontakt nichts
	 * an Brevo, auch nicht bei Absage oder Verschieben. Mails ueber eine Brevo-Vorlage sind davon nicht beruehrt.
	 *
	 * @param array|null $booking Buchung. Ohne die Angabe (Buchung ueber die Website) ja.
	 * @return bool
	 */
	public static function wants_contact( $booking ) {
		return ! is_array( $booking ) || empty( $booking['brevo_off'] );
	}

	/**
	 * Schickt einen Kontakt an Brevo.
	 *
	 * @param string $email      Mailadresse.
	 * @param array  $attributes Attribute.
	 * @return true|WP_Error Bei einer Ablehnung steht der HTTP-Status in den Fehlerdaten.
	 */
	protected static function send_contact( $email, $attributes ) {
		$payload = array(
			'email'         => $email,
			'attributes'    => $attributes,
			'updateEnabled' => true,
		);

		$list_id = (int) ffbooking_get_setting( 'brevo_list_id' );
		if ( $list_id > 0 ) {
			$payload['listIds'] = array( $list_id );
		}

		$response = wp_remote_post(
			self::ENDPOINT,
			array(
				'timeout' => 20,
				'headers' => array(
					'api-key'      => ffbooking_get_setting( 'brevo_api_key' ),
					'Content-Type' => 'application/json',
					'accept'       => 'application/json',
				),
				'body'    => wp_json_encode( $payload ),
			)
		);

		if ( is_wp_error( $response ) ) {
			FFBooking_Google::log( 'Brevo: ' . $response->get_error_message() );
			return $response;
		}

		$code = (int) wp_remote_retrieve_response_code( $response );
		if ( $code >= 200 && $code < 300 ) {
			return true;
		}

		$body    = wp_remote_retrieve_body( $response );
		$decoded = json_decode( $body, true );
		$message = isset( $decoded['message'] ) ? $decoded['message'] : $body;

		FFBooking_Google::log( 'Brevo (' . $code . '): ' . $message );

		return new WP_Error( 'ffbooking_brevo_http_' . $code, $message, $code );
	}

	/**
	 * FFB_TERMIN_DATUM und FFB_STATUS fuer einen Kontakt, bezogen auf seinen naechsten offenen Termin.
	 *
	 * Gibt es einen, zaehlt dessen Tag, Status gebucht oder verschoben. Gibt es keinen mehr (alle
	 * abgesagt oder vorbei), steht abgesagt und der Tag der zuletzt betroffenen Buchung. Eine Anfrage, die nie
	 * bestaetigt wurde, schreibt nichts.
	 *
	 * @param string     $email   Mailadresse des Kontakts.
	 * @param array|null $booking Zuletzt betroffene Buchung, als Rueckfall.
	 * @param array|null $next    Naechster offener Termin, sonst wird er gelesen (Tests).
	 * @return array Attributname => Wert. Leer, wenn es nichts zu sagen gibt.
	 */
	public static function status_attributes( $email, $booking = null, $next = false ) {
		if ( false === $next ) {
			$next = self::next_open( $email );
		}

		if ( is_array( $next ) && ! empty( $next['start_utc'] ) ) {
			return array(
				'FFB_TERMIN_DATUM' => self::local_date( $next['start_utc'] ),
				'FFB_STATUS'       => ! empty( $next['rescheduled_at'] ) ? self::STATUS_RESCHEDULED : self::STATUS_BOOKED,
			);
		}

		if ( ! is_array( $booking ) || empty( $booking['start_utc'] ) ) {
			return array();
		}

		// Ohne Zustand sind es die Buchungsdaten direkt beim Anlegen (FFBooking_Bookings::complete()), also bestaetigt.
		$status = isset( $booking['status'] ) ? (string) $booking['status'] : FFBooking_Bookings::STATUS_CONFIRMED;
		if ( FFBooking_Bookings::STATUS_CONFIRMED === $status ) {
			// Die Buchung laeuft noch, next_open() hat sie aber nicht gefunden.
			return array(
				'FFB_TERMIN_DATUM' => self::local_date( $booking['start_utc'] ),
				'FFB_STATUS'       => ! empty( $booking['rescheduled_at'] ) ? self::STATUS_RESCHEDULED : self::STATUS_BOOKED,
			);
		}
		if ( FFBooking_Bookings::STATUS_CANCELLED !== $status ) {
			// Offene, abgelehnte, verfallene oder zurueckgezogene Anfrage: Es gab nie einen Termin.
			return array();
		}

		return array(
			'FFB_TERMIN_DATUM' => self::local_date( $booking['start_utc'] ),
			'FFB_STATUS'       => self::STATUS_CANCELLED,
		);
	}

	/**
	 * Naechster bestaetigter, kuenftiger Termin einer Mailadresse. Eigene Eintraege ohne den Haken fuer Brevo
	 * zaehlen nicht: Ihr Tag kaeme sonst ueber eine andere Buchung derselben Person doch zu Brevo.
	 *
	 * @param string $email Mailadresse.
	 * @return array|null
	 */
	public static function next_open( $email ) {
		global $wpdb;
		if ( '' === (string) $email || ! isset( $wpdb ) ) {
			return null;
		}

		$row = $wpdb->get_row( // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- eigene Tabelle.
			$wpdb->prepare(
				"SELECT * FROM {$wpdb->prefix}ffbooking_bookings WHERE email = %s AND status = 'confirmed' AND brevo_off = 0 AND start_utc > %s ORDER BY start_utc ASC LIMIT 1",
				(string) $email,
				ffbooking_now_utc()->format( 'Y-m-d H:i:s' )
			),
			ARRAY_A
		);

		return is_array( $row ) ? $row : null;
	}

	/**
	 * Tag eines UTC-Zeitpunkts in der Zeitzone der Website, im Format von Brevo fuer Datumsattribute.
	 *
	 * @param string $utc UTC-Zeit.
	 * @return string YYYY-MM-DD.
	 */
	public static function local_date( $utc ) {
		$date = new DateTimeImmutable( (string) $utc, new DateTimeZone( 'UTC' ) );

		return $date->setTimezone( ffbooking_timezone() )->format( 'Y-m-d' );
	}

	/**
	 * Rechnet FFB_TERMIN_DATUM und FFB_STATUS eines Kontakts neu, etwa nach Absage oder Verschieben.
	 *
	 * Aendert nur einen Kontakt, den es in Brevo schon gibt (PUT). Gibt es ihn nicht, legt das Plugin
	 * keinen an: Eine Absage soll niemanden in eine Liste bringen. Laeuft der naechste Termin noch,
	 * kommen auch Termintyp und Datum als Text dazu.
	 *
	 * @param string     $email   Mailadresse.
	 * @param array|null $booking Zuletzt betroffene Buchung.
	 * @return true|WP_Error
	 */
	public static function refresh_status( $email, $booking = null ) {
		if ( ! self::is_configured() || ! is_email( $email ) ) {
			return new WP_Error( 'ffbooking_brevo_off', __( 'Brevo is not set up.', 'fines-finest-booking' ) );
		}
		if ( ! self::wants_contact( $booking ) ) {
			return true;
		}

		$next       = self::next_open( $email );
		$attributes = self::status_attributes( $email, $booking, $next );
		if ( ! $attributes ) {
			return true;
		}
		if ( is_array( $next ) ) {
			$event = FFBooking_Event_Types::get( (int) $next['event_type_id'] );
			if ( $event && isset( $event['title'] ) ) {
				$attributes['FFB_TERMINTYP'] = (string) $event['title'];
			}
			$attributes['FFB_TERMIN_AM'] = self::local_date( $next['start_utc'] );
		}

		$response = wp_remote_request(
			self::ENDPOINT . '/' . rawurlencode( (string) $email ),
			array(
				'method'  => 'PUT',
				'timeout' => 5,
				'headers' => array(
					'api-key'      => ffbooking_get_setting( 'brevo_api_key' ),
					'Content-Type' => 'application/json',
					'accept'       => 'application/json',
				),
				'body'    => wp_json_encode( array( 'attributes' => $attributes ) ),
			)
		);

		if ( is_wp_error( $response ) ) {
			FFBooking_Google::log( 'Brevo: ' . $response->get_error_message() );
			return $response;
		}

		$code = (int) wp_remote_retrieve_response_code( $response );
		if ( ( $code >= 200 && $code < 300 ) || 404 === $code ) {
			return true;
		}

		$decoded = json_decode( (string) wp_remote_retrieve_body( $response ), true );
		$message = isset( $decoded['message'] ) ? (string) $decoded['message'] : (string) $code;
		FFBooking_Google::log( 'Brevo (' . $code . '): ' . $message );

		return new WP_Error( 'ffbooking_brevo_http_' . $code, $message, $code );
	}

	/**
	 * Bringt eine Telefonnummer in das Format, das Brevo fuer das SMS-Attribut
	 * verlangt: Laendervorwahl und Nummer, nur Ziffern, ohne Plus oder 00.
	 *
	 * "0171 1234567" wird auf einer deutschen Website zu "491711234567",
	 * "+41 79 123 45 67" zu "41791234567". Was sich nicht eindeutig umwandeln
	 * laesst, ergibt einen leeren String.
	 *
	 * @param string $raw Eingabe aus dem Formular.
	 * @return string
	 */
	public static function normalize_phone( $raw ) {
		$raw = trim( (string) $raw );
		if ( '' === $raw ) {
			return '';
		}

		// "(0)" nach der Vorwahl ist eine Schreibkonvention, keine Ziffer.
		$raw    = preg_replace( '/\(\s*0\s*\)/', '', $raw );
		$digits = preg_replace( '/\D+/', '', $raw );

		if ( 0 === strpos( $raw, '+' ) || 0 === strpos( $digits, '00' ) ) {
			$digits = preg_replace( '/^00/', '', $digits );
		} elseif ( 0 === strpos( $digits, '0' ) ) {
			$country = self::country_code();
			if ( '' === $country ) {
				return '';
			}
			$digits = $country . substr( $digits, 1 );
		}

		// E.164 erlaubt hoechstens 15 Ziffern, unter 8 ist es keine vollstaendige Nummer.
		$length = strlen( $digits );
		if ( $length < 8 || $length > 15 ) {
			return '';
		}

		return $digits;
	}

	/**
	 * Laendervorwahl fuer Nummern ohne Vorwahl, abgeleitet aus der Sprache der Website.
	 *
	 * @return string Nur Ziffern, etwa "49". Leer, wenn die Sprache keine Zuordnung hat.
	 */
	protected static function country_code() {
		$map = array(
			'de_DE'          => '49',
			'de_DE_formal'   => '49',
			'de_AT'          => '43',
			'de_CH'          => '41',
			'de_CH_informal' => '41',
			'en_GB'          => '44',
			'fr_FR'          => '33',
			'it_IT'          => '39',
			'es_ES'          => '34',
			'nl_NL'          => '31',
		);

		$locale = get_locale();
		$code   = isset( $map[ $locale ] ) ? $map[ $locale ] : '';

		/**
		 * Laendervorwahl fuer Telefonnummern, die ohne Vorwahl eingegeben wurden.
		 *
		 * @param string $code   Vorwahl aus der Sprache der Website, nur Ziffern, etwa "49".
		 * @param string $locale Sprache der Website.
		 */
		$code = apply_filters( 'ffbooking_phone_country_code', $code, $locale );

		return preg_replace( '/\D+/', '', (string) $code );
	}

	/**
	 * Holt die Kontaktlisten des Kontos, damit im Backend ausgewaehlt statt
	 * eine ID abgetippt werden kann. Ergebnis wird kurz zwischengespeichert.
	 *
	 * @param bool $force Cache uebergehen.
	 * @return array|WP_Error Liste aus id => name.
	 */
	public static function get_lists( $force = false ) {
		if ( ! self::is_configured() ) {
			return new WP_Error( 'ffbooking_brevo_off', __( 'No API key saved.', 'fines-finest-booking' ) );
		}

		$cache_key = 'ffbooking_brevo_lists_' . substr( md5( (string) ffbooking_get_setting( 'brevo_api_key' ) ), 0, 12 );

		if ( ! $force ) {
			$cached = get_transient( $cache_key );
			if ( is_array( $cached ) ) {
				return $cached;
			}
		}

		$response = wp_remote_get(
			'https://api.brevo.com/v3/contacts/lists?limit=50&sort=desc',
			array(
				'timeout' => 15,
				'headers' => array(
					'api-key' => ffbooking_get_setting( 'brevo_api_key' ),
					'accept'  => 'application/json',
				),
			)
		);

		if ( is_wp_error( $response ) ) {
			return $response;
		}

		$code = (int) wp_remote_retrieve_response_code( $response );
		$body = json_decode( wp_remote_retrieve_body( $response ), true );

		if ( $code < 200 || $code >= 300 ) {
			// Abgelehnter Schluessel oder gesperrte IP: der verstaendliche Text statt Brevos Rohtext ("Key not found").
			$problem = self::key_problem( $code, (string) wp_remote_retrieve_body( $response ) );
			if ( $problem ) {
				return $problem;
			}

			/* translators: %d: HTTP status code */
			$message = isset( $body['message'] ) ? $body['message'] : sprintf( __( 'Brevo responded with status %d.', 'fines-finest-booking' ), $code );
			return new WP_Error( 'ffbooking_brevo_http_' . $code, $message );
		}

		$lists = array();
		foreach ( (array) ( $body['lists'] ?? array() ) as $list ) {
			if ( isset( $list['id'], $list['name'] ) ) {
				$lists[ (int) $list['id'] ] = (string) $list['name'];
			}
		}

		set_transient( $cache_key, $lists, 10 * MINUTE_IN_SECONDS );

		return $lists;
	}

	/**
	 * Testet den API-Key.
	 *
	 * @return true|WP_Error
	 */
	public static function test() {
		if ( ! self::is_configured() ) {
			return new WP_Error( 'ffbooking_brevo_off', __( 'No API key saved.', 'fines-finest-booking' ) );
		}

		$result = self::check_key( (string) ffbooking_get_setting( 'brevo_api_key' ) );
		// Abgelehnter Schluessel, gesperrte IP und "nicht erreichbar" haben schon einen klaren Text und gehen so durch.
		if ( is_wp_error( $result ) && ! in_array( $result->get_error_code(), array( 'ffbooking_brevo_ip', 'ffbooking_brevo_rejected', 'ffbooking_brevo_unreachable' ), true ) ) {
			$data = $result->get_error_data();
			$code = is_array( $data ) && isset( $data['status'] ) ? (int) $data['status'] : 0;
			/* translators: %d: HTTP status code */
			return new WP_Error( 'ffbooking_brevo_http_' . $code, sprintf( __( 'Brevo responded with status %d.', 'fines-finest-booking' ), $code ) );
		}

		return $result;
	}

	/**
	 * Prueft einen Schluessel bei Brevo, bevor er gespeichert wird (GET /v3/account).
	 *
	 * @param string $key API-Schluessel.
	 * @return true|WP_Error Fehlercodes: ffbooking_brevo_ip (Brevo sperrt die IP der Website),
	 *                       ffbooking_brevo_rejected (Schluessel falsch), ffbooking_brevo_unreachable, ffbooking_brevo_http.
	 */
	public static function check_key( $key ) {
		$response = wp_remote_get(
			'https://api.brevo.com/v3/account',
			array(
				'timeout' => 15,
				'headers' => array(
					'api-key' => (string) $key,
					'accept'  => 'application/json',
				),
			)
		);

		if ( is_wp_error( $response ) ) {
			return new WP_Error(
				'ffbooking_brevo_unreachable',
				sprintf(
					/* translators: %s: error message */
					__( 'Brevo could not be reached: %s', 'fines-finest-booking' ),
					$response->get_error_message()
				)
			);
		}

		$status = (int) wp_remote_retrieve_response_code( $response );
		$body   = (string) wp_remote_retrieve_body( $response );
		$daten  = array( 'status' => $status );

		if ( 'ok' === self::interpret_key_response( $status, $body ) ) {
			return true;
		}
		$problem = self::key_problem( $status, $body );
		if ( $problem ) {
			return $problem;
		}

		/* translators: %d: HTTP status code */
		return new WP_Error( 'ffbooking_brevo_http', sprintf( __( 'Brevo responded with status %d.', 'fines-finest-booking' ), $status ), $daten );
	}

	/**
	 * Fehler mit verstaendlichem Text, wenn Brevo den Schluessel ablehnt oder die IP der Website sperrt.
	 *
	 * @param int    $status HTTP-Status.
	 * @param string $body   Antworttext.
	 * @return WP_Error|null Null bei jeder anderen Antwort.
	 */
	public static function key_problem( $status, $body ) {
		$art   = self::interpret_key_response( $status, $body );
		$daten = array( 'status' => (int) $status );

		if ( 'ip' === $art ) {
			return new WP_Error( 'ffbooking_brevo_ip', __( 'Brevo knows the key but blocks requests from this website, because the website\'s IP address is not on the list of authorised IP addresses in Brevo. In Brevo, open Security, Authorised IPs, and either add the IP address from the Brevo email or switch the IP blocking off. Then try again.', 'fines-finest-booking' ), $daten );
		}
		if ( 'rejected' === $art ) {
			return new WP_Error( 'ffbooking_brevo_rejected', __( 'Brevo rejected the key. Check that you copied all of it and try again.', 'fines-finest-booking' ), $daten );
		}

		return null;
	}

	/**
	 * Wertet die Antwort von GET /v3/account aus, ohne Netzzugriff.
	 *
	 * Sperrt Brevo unbekannte IP-Adressen (Einstellung "Autorisierte IPs"), kommt 401 mit einem Text,
	 * der die IP-Adresse nennt. Ein falscher Schluessel kommt als 401 mit "Key not found".
	 *
	 * @param int    $status HTTP-Status.
	 * @param string $body   Antworttext.
	 * @return string ok, ip, rejected oder error.
	 */
	public static function interpret_key_response( $status, $body ) {
		$status = (int) $status;
		if ( $status >= 200 && $status < 300 ) {
			return 'ok';
		}

		$data    = json_decode( (string) $body, true );
		$message = is_array( $data ) && isset( $data['message'] ) && is_string( $data['message'] ) ? $data['message'] : (string) $body;
		$klein   = strtolower( $message );

		if ( in_array( $status, array( 401, 403 ), true ) && ( false !== strpos( $klein, 'ip address' ) || false !== strpos( $klein, 'authorised_ips' ) || false !== strpos( $klein, 'authorized_ips' ) || false !== strpos( $klein, 'unrecognised ip' ) || false !== strpos( $klein, 'unrecognized ip' ) ) ) {
			return 'ip';
		}
		if ( 401 === $status || 403 === $status ) {
			return 'rejected';
		}

		return 'error';
	}

	/**
	 * Namensfelder fuer Vor- und Nachname, wie sie beim letzten Test im Konto gefunden wurden.
	 *
	 * @return array Zwei Attributnamen, ab Werk VORNAME und NACHNAME.
	 */
	public static function name_keys() {
		$keys = get_option( self::NAME_OPTION );
		if ( is_array( $keys ) && 2 === count( $keys ) && preg_match( '/^[A-Z0-9_]+$/', implode( '_', $keys ) ) ) {
			return array_values( $keys );
		}

		return array( 'VORNAME', 'NACHNAME' );
	}

	/**
	 * Plant, welche Attribute fehlen, aus der Liste der vorhandenen Attribute.
	 *
	 * Fuer Vor- und Nachname nimmt das Plugin, was das Konto schon hat: VORNAME und NACHNAME
	 * oder FIRSTNAME und LASTNAME. Hat es keins von beiden, legt es VORNAME und NACHNAME an.
	 *
	 * @param array $existing Namen der vorhandenen Attribute.
	 * @return array Schluessel create (anzulegende Namen) und names (Vorname, Nachname).
	 */
	public static function plan_attributes( $existing ) {
		$existing = array_map( 'strtoupper', array_map( 'strval', (array) $existing ) );
		$has      = array_flip( $existing );

		if ( isset( $has['VORNAME'] ) || isset( $has['NACHNAME'] ) ) {
			$names = array( 'VORNAME', 'NACHNAME' );
		} elseif ( isset( $has['FIRSTNAME'] ) || isset( $has['LASTNAME'] ) ) {
			$names = array( 'FIRSTNAME', 'LASTNAME' );
		} else {
			$names = array( 'VORNAME', 'NACHNAME' );
		}

		$create = array();
		foreach ( array_merge( $names, self::OWN_ATTRIBUTES, array_keys( self::STATUS_ATTRIBUTES ) ) as $name ) {
			if ( ! isset( $has[ $name ] ) ) {
				$create[] = $name;
			}
		}

		return array(
			'create' => $create,
			'names'  => $names,
		);
	}

	/**
	 * Prueft die Kontakt-Attribute im Konto und legt fehlende als Text an.
	 *
	 * @return array|WP_Error Schluessel created (angelegt) und failed (Name => Fehlermeldung).
	 */
	public static function ensure_attributes() {
		if ( ! self::is_configured() ) {
			return new WP_Error( 'ffbooking_brevo_off', __( 'No API key saved.', 'fines-finest-booking' ) );
		}

		$headers = array(
			'api-key'      => ffbooking_get_setting( 'brevo_api_key' ),
			'Content-Type' => 'application/json',
			'accept'       => 'application/json',
		);

		$response = wp_remote_get(
			self::ENDPOINT . '/attributes',
			array(
				'timeout' => 15,
				'headers' => $headers,
			)
		);
		if ( is_wp_error( $response ) ) {
			return $response;
		}

		$code = (int) wp_remote_retrieve_response_code( $response );
		$body = json_decode( wp_remote_retrieve_body( $response ), true );
		if ( $code < 200 || $code >= 300 ) {
			/* translators: %d: HTTP status code */
			$message = isset( $body['message'] ) ? $body['message'] : sprintf( __( 'Brevo responded with status %d.', 'fines-finest-booking' ), $code );
			return new WP_Error( 'ffbooking_brevo_http_' . $code, $message, $code );
		}

		$existing = array();
		foreach ( (array) ( $body['attributes'] ?? array() ) as $attribute ) {
			if ( isset( $attribute['name'] ) ) {
				$existing[] = (string) $attribute['name'];
			}
		}

		$plan = self::plan_attributes( $existing );
		update_option( self::NAME_OPTION, $plan['names'], false );

		$created = array();
		$failed  = array();
		foreach ( $plan['create'] as $name ) {
			$result = wp_remote_post(
				self::ENDPOINT . '/attributes/normal/' . rawurlencode( $name ),
				array(
					'timeout' => 15,
					'headers' => $headers,
					'body'    => wp_json_encode( array( 'type' => isset( self::STATUS_ATTRIBUTES[ $name ] ) ? self::STATUS_ATTRIBUTES[ $name ] : 'text' ) ),
				)
			);

			if ( is_wp_error( $result ) ) {
				$failed[ $name ] = $result->get_error_message();
				continue;
			}

			$status = (int) wp_remote_retrieve_response_code( $result );
			if ( $status >= 200 && $status < 300 ) {
				$created[] = $name;
				continue;
			}

			$answer          = json_decode( wp_remote_retrieve_body( $result ), true );
			$failed[ $name ] = isset( $answer['message'] ) ? (string) $answer['message'] : (string) $status;
		}

		foreach ( $failed as $name => $message ) {
			FFBooking_Google::log( 'Brevo, ' . $name . ': ' . $message );
		}

		return array(
			'created' => $created,
			'failed'  => $failed,
		);
	}
}
