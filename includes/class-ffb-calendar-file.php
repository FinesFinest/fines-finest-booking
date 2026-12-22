<?php
/**
 * Kalenderdatei zum Abrufen: der Link "Apple" in der Bestaetigung.
 *
 * @package FinesFinestBooking
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Liefert die Kalenderdatei einer Buchung unter ?ffbooking_ics=<Schluessel>.
 *
 * Apple hat keine Webadresse zum Eintragen wie Google und Microsoft. iPhone und Mac oeffnen den Kalender,
 * sobald eine Adresse text/calendar liefert.
 *
 * Kein REST-Endpunkt, sondern derselbe Weg wie die Links zum Absagen und Verschieben (template_redirect):
 * Die Adresse oeffnet ein Mensch im Browser. Ist der Termin abgesagt oder vorbei, braucht er eine lesbare
 * Seite in den Farben der Website. REST lieferte JSON, und die Ausgabe der Datei liesse sich dort nur ueber
 * rest_pre_serve_request am JSON vorbeischleusen.
 *
 * Der Schluessel ist derselbe wie fuer Absage und Verschieben. Die Datei enthaelt nichts, was nicht schon
 * im Anhang der Mail steht.
 */
class FFBooking_Calendar_File {

	const PARAM = 'ffbooking_ics';

	/**
	 * Hooks registrieren. Prioritaet 0: vor den Weiterleitungen von WordPress und vor dem Theme.
	 */
	public static function init() {
		add_action( 'template_redirect', array( __CLASS__, 'maybe_serve' ), 0 );
	}

	/**
	 * Adresse der Kalenderdatei. Immer ueber die Startseite: Sie bleibt, auch wenn die Buchungsseite umzieht.
	 *
	 * @param array $booking Buchung.
	 * @return string Leer ohne Schluessel.
	 */
	public static function url( $booking ) {
		return ! empty( $booking['token'] ) ? add_query_arg( self::PARAM, $booking['token'], home_url( '/' ) ) : '';
	}

	/**
	 * Aktion template_redirect: Antwort ausgeben, wenn der Parameter in der Adresse steht.
	 */
	public static function maybe_serve() {
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- Der Link kommt aus einer Mail, ohne Formular. Der Schluessel selbst ist der Schutz.
		if ( is_admin() || ! isset( $_GET[ self::PARAM ] ) ) {
			return;
		}
		// Ein Feld (ffbooking_ics[]=x) ist kein Schluessel und bekommt dieselbe Antwort wie ein falscher.
		$token = is_string( $_GET[ self::PARAM ] ) ? sanitize_text_field( wp_unslash( $_GET[ self::PARAM ] ) ) : '';
		// phpcs:enable
		$method = isset( $_SERVER['REQUEST_METHOD'] ) ? sanitize_text_field( wp_unslash( $_SERVER['REQUEST_METHOD'] ) ) : '';

		$response = self::response( $method, $token );

		if ( ! defined( 'DONOTCACHEPAGE' ) ) {
			define( 'DONOTCACHEPAGE', true );
		}
		if ( ! headers_sent() ) {
			nocache_headers();
			status_header( $response['status'] );
			foreach ( $response['headers'] as $name => $value ) {
				header( $name . ': ' . $value );
			}
		}

		if ( 200 === $response['status'] ) {
			echo $response['body']; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Kalenderdatei als text/calendar, ics_content() maskiert nach RFC 5545.
			exit;
		}

		// Nur zu einer gefundenen Buchung gibt es eine Sprache, alles andere kommt in der Sprache der Website.
		FFBooking_Rest::in_booking_locale(
			410 === $response['status'] ? $token : '',
			static function () use ( $response ) {
				FFBooking_Shortcode::note_page( __( 'Appointment', 'fines-finest-booking' ), self::message( $response['reason'] ) );
			}
		);
		exit;
	}

	/**
	 * Antwort auf einen Abruf, ohne etwas auszugeben.
	 *
	 * @param string $method Methode der Anfrage.
	 * @param string $token  Schluessel aus der Adresse.
	 * @return array status, reason (leer bei 200), headers (Name => Wert), body (nur bei 200).
	 */
	public static function response( $method, $token ) {
		if ( 'GET' !== $method ) {
			$refused                     = self::refuse( 405, 'method' );
			$refused['headers']['Allow'] = 'GET';
			return $refused;
		}

		// Genau die Form aus FFBooking_Bookings::create(). get_by_token() ist nachsichtiger und wirft fremde Zeichen weg.
		if ( ! is_string( $token ) || 1 !== preg_match( '/\A[a-f0-9]{48}\z/', $token ) || ! FFBooking_Install::ready() ) {
			return self::refuse( 404, 'not_found' );
		}

		$booking = FFBooking_Bookings::get_by_token( $token );
		if ( ! $booking || ! hash_equals( (string) $booking['token'], $token ) ) {
			/**
			 * Wie viele falsche Schluessel eine Adresse bei der Kalenderdatei in zehn Minuten probieren darf. Eigener
			 * Zaehler neben dem der freien Zeiten. Ein richtiger Schluessel zaehlt nicht und geht immer durch.
			 *
			 * @param int $limit Fehlversuche, 0 schaltet das Limit ab.
			 */
			$limit = (int) apply_filters( 'ffbooking_ics_rate_limit', FFBooking_Rest::SLOTS_LIMIT );

			return is_wp_error( FFBooking_Rest::check_window_limit( 'ics', $limit ) ) ? self::refuse( 429, 'rate' ) : self::refuse( 404, 'not_found' );
		}
		if ( 'confirmed' !== $booking['status'] ) {
			// Auch die offene Anfrage bekommt 410: maybe_serve() zeigt die Seite dann in der Sprache der Buchung.
			$state = FFBooking_Bookings::current_state( $booking );
			return self::refuse( 410, in_array( $state, array( 'pending', 'declined', 'expired', 'withdrawn' ), true ) ? $state : 'cancelled' );
		}
		// Dieselbe Grenze wie bei der Absage: Mit dem Beginn ist der Termin vorbei.
		if ( strtotime( $booking['start_utc'] . ' UTC' ) < ffbooking_now_utc()->getTimestamp() ) {
			return self::refuse( 410, 'past' );
		}

		$body = FFBooking_Rest::in_booking_locale(
			$token,
			static function () use ( $booking ) {
				$event = FFBooking_Event_Types::get( (int) $booking['event_type_id'] );
				if ( ! is_array( $event ) ) {
					$event = array( 'title' => __( 'Appointment', 'fines-finest-booking' ) );
				}

				// PUBLISH statt REQUEST: REQUEST ist nach RFC 5546 eine Einladung und verlangt Eingeladene (ATTENDEE).
				// Die stehen in dieser Datei nicht. Apple Kalender behandelte sie als Einladung mit Zu- und Absage.
				return FFBooking_Mailer::ics_content( $booking, $event, 'PUBLISH' );
			}
		);

		$headers                        = self::headers();
		$headers['Content-Type']        = 'text/calendar; charset=utf-8';
		// inline: Das iPhone zeigt den Termin direkt an, statt die Datei in "Downloads" abzulegen. Der Name besteht
		// nur aus Ziffern des Datums, es kommt nichts aus der Buchung in die Kopfzeile.
		$headers['Content-Disposition'] = 'inline; filename="termin-' . wp_date( 'Y-m-d', strtotime( $booking['start_utc'] . ' UTC' ), ffbooking_timezone() ) . '.ics"';

		return array(
			'status'  => 200,
			'reason'  => '',
			'headers' => $headers,
			'body'    => $body,
		);
	}

	/**
	 * Antwort ohne Kalenderdatei.
	 *
	 * @param int    $status HTTP-Status.
	 * @param string $reason Grund, siehe message().
	 * @return array
	 */
	protected static function refuse( $status, $reason ) {
		$headers                 = self::headers();
		$headers['Content-Type'] = 'text/html; charset=utf-8';

		return array(
			'status'  => $status,
			'reason'  => $reason,
			'headers' => $headers,
			'body'    => '',
		);
	}

	/**
	 * Kopfzeilen jeder Antwort: nirgends speichern, nicht in Suchmaschinen, Typ nicht raten, Schluessel nicht weitergeben.
	 *
	 * @return array Name => Wert.
	 */
	protected static function headers() {
		return array(
			'Cache-Control'          => 'no-store, no-cache, must-revalidate, max-age=0, private',
			'X-Robots-Tag'           => 'noindex, nofollow',
			'X-Content-Type-Options' => 'nosniff',
			'Referrer-Policy'        => 'no-referrer',
		);
	}

	/**
	 * Text der Seite, wenn es keine Kalenderdatei gibt.
	 *
	 * @param string $reason Grund aus response().
	 * @return string
	 */
	public static function message( $reason ) {
		switch ( $reason ) {
			case 'cancelled':
				return __( 'This appointment has already been cancelled.', 'fines-finest-booking' );
			case 'past':
				return __( 'This appointment is in the past.', 'fines-finest-booking' );
			case 'pending':
			case 'declined':
			case 'expired':
			case 'withdrawn':
				return FFBooking_Requests::state_text( $reason );
			case 'rate':
				return __( 'Too many requests from your connection. Please wait a few minutes and try again.', 'fines-finest-booking' );
			case 'method':
				return __( 'Invalid request.', 'fines-finest-booking' );
		}

		return __( 'There is no appointment for this link. Maybe it has already been deleted.', 'fines-finest-booking' );
	}
}
