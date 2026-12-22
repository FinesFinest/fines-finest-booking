<?php
/**
 * Termin im Backend selbst eintragen (BP-75), etwa nach einem Telefonat.
 *
 * Seite "admin.php?page=ffbooking-add", erreichbar ueber den Knopf ueber der Buchungsliste. Alles geht ohne
 * Skript: Das Formular schickt an sich selbst. Ueberschneidungen mit anderen Buchungen und offenen Anfragen
 * gehen nie, alles andere (Buchungszeiten, Vorlaufzeit, Tageslimit, Puffer, Google-Kalender) warnt und laesst
 * sich mit "Trotzdem eintragen" uebergehen.
 *
 * @package FinesFinestBooking
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Formular fuer eigene Eintraege.
 */
class FFBooking_Manual_Admin {

	const PAGE  = 'ffbooking-add';
	const NONCE = 'ffbooking_manual';

	/**
	 * Unsichtbares Zeichen vor der Beschriftung der Notiz unter den Antworten. So laesst sich die Notiz in jeder
	 * Sprache wiedererkennen und nie mit einer Frage der Terminart verwechseln.
	 */
	const NOTE_MARK = "\u{2063}";

	/**
	 * Stand nach dem Absenden fuer die erneute Anzeige: values, errors, warnings.
	 *
	 * @var array|null
	 */
	protected static $state = null;

	/**
	 * Hooks registrieren. Laeuft auf plugins_loaded, nur wenn die Tabellen stehen.
	 */
	public static function init() {
		add_action( 'ffbooking_bookings_above_list', array( __CLASS__, 'button' ) );
		add_action( 'admin_menu', array( __CLASS__, 'menu' ), 20 );
		add_action( 'admin_head', array( __CLASS__, 'hide_menu_entry' ) );
		add_filter( 'submenu_file', array( __CLASS__, 'submenu_file' ) );
		add_filter( 'ffbooking_admin_notices', array( __CLASS__, 'notices' ) );
	}

	/**
	 * Knopf ueber der Buchungsliste.
	 */
	public static function button() {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}
		printf(
			'<p><a class="button button-primary" href="%s">%s</a></p>',
			esc_url( admin_url( 'admin.php?page=' . self::PAGE ) ),
			esc_html__( 'Add appointment', 'fines-finest-booking' )
		);
	}

	/**
	 * Seite anmelden. Ihr Menuepunkt verschwindet in hide_menu_entry() wieder.
	 */
	public static function menu() {
		$title = __( 'Add appointment', 'fines-finest-booking' );
		$hook  = add_submenu_page( 'ffbooking-bookings', $title, $title, 'manage_options', self::PAGE, array( __CLASS__, 'page' ) );
		if ( $hook ) {
			add_action( 'load-' . $hook, array( __CLASS__, 'handle' ) );
		}
	}

	/**
	 * Nimmt den Menuepunkt heraus, erst nach der Rechtepruefung und dem Seitentitel.
	 */
	public static function hide_menu_entry() {
		remove_submenu_page( 'ffbooking-bookings', self::PAGE );
	}

	/**
	 * Auf der Seite bleibt "Buchungen" im Menue markiert.
	 *
	 * @param string|null $file Markierter Unterpunkt.
	 * @return string|null
	 */
	public static function submenu_file( $file ) {
		global $plugin_page;

		return self::PAGE === $plugin_page ? 'ffbooking-bookings' : $file;
	}

	/**
	 * Meldungen nach dem Speichern.
	 *
	 * @param array $map Bisherige Hinweise.
	 * @return array
	 */
	public static function notices( $map ) {
		$mail   = array(
			'sent'    => __( 'The confirmation is on its way to the person.', 'fines-finest-booking' ),
			'none'    => __( 'No confirmation was sent.', 'fines-finest-booking' ),
			'failed'  => __( 'The confirmation email could not be sent. Check email sending in the settings.', 'fines-finest-booking' ),
			'unknown' => __( 'Please check in the history of the appointment whether the confirmation went out.', 'fines-finest-booking' ),
		);
		$google = __( 'Google did not confirm the calendar entry. Please check your Google Calendar.', 'fines-finest-booking' );
		$added  = __( 'Appointment added.', 'fines-finest-booking' );

		foreach ( $mail as $key => $text ) {
			$map[ 'manual_' . $key ]             = array( 'failed' === $key ? 'warning' : 'success', $added . ' ' . $text );
			$map[ 'manual_' . $key . '_google' ] = array( 'warning', $added . ' ' . $text . ' ' . $google );
		}
		$map['manual_exists'] = array( 'info', __( 'This appointment is already entered. Nothing was saved or sent twice. Its history shows whether the email and the calendar entry worked.', 'fines-finest-booking' ) );

		return $map;
	}

	/**
	 * Nimmt das Formular an, vor jeder Ausgabe. Nach dem Speichern wird weitergeleitet.
	 */
	public static function handle() {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}
		if ( ! isset( $_SERVER['REQUEST_METHOD'] ) || 'post' !== sanitize_key( wp_unslash( $_SERVER['REQUEST_METHOD'] ) ) || ! isset( $_POST['ffb_manual'] ) ) {
			return;
		}
		check_admin_referer( self::NONCE );

		// Ein Doppelklick bricht den ersten Aufruf im Browser ab. Google und Mail sollen trotzdem fertig werden.
		ignore_user_abort( true );

		$result = self::process( self::read_values( wp_unslash( $_POST ) ) ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- read_values() bereinigt jedes Feld.

		if ( isset( $result['notice'] ) ) {
			wp_safe_redirect( admin_url( 'admin.php?page=ffbooking-bookings&ffbooking_notice=' . $result['notice'] ) );
			exit;
		}
		self::$state = $result;
	}

	/**
	 * Bereinigt die Eingaben.
	 *
	 * @param array $post Eingaben ohne Slashes.
	 * @return array
	 */
	public static function read_values( $post ) {
		$text = static function ( $key ) use ( $post ) {
			return isset( $post[ $key ] ) && is_scalar( $post[ $key ] ) ? sanitize_text_field( (string) $post[ $key ] ) : '';
		};

		$answers = array();
		if ( isset( $post['ffb_q'] ) && is_array( $post['ffb_q'] ) ) {
			foreach ( $post['ffb_q'] as $key => $value ) {
				if ( is_scalar( $value ) ) {
					$answers[ sanitize_key( $key ) ] = mb_substr( sanitize_textarea_field( (string) $value ), 0, 2000 );
				}
			}
		}

		$pick = $text( 'ffb_pick' );

		return array(
			'do'         => '' !== $pick ? 'show' : $text( 'ffb_do' ),
			'type'       => (int) $text( 'ffb_type' ),
			'shown_type' => (int) $text( 'ffb_shown_type' ),
			'date'       => $text( 'ffb_date' ),
			'time'       => '' !== $pick ? $pick : $text( 'ffb_time' ),
			'fold'       => $text( 'ffb_fold' ),
			'name'       => $text( 'ffb_name' ),
			'email'      => $text( 'ffb_email' ),
			'phone'      => $text( 'ffb_phone' ),
			'answers'    => $answers,
			'note'       => isset( $post['ffb_note'] ) && is_scalar( $post['ffb_note'] ) ? mb_substr( sanitize_textarea_field( (string) $post['ffb_note'] ), 0, 2000 ) : '',
			'confirm'    => ! empty( $post['ffb_send'] ),
			'brevo'      => ! empty( $post['ffb_brevo'] ),
			'seen'       => $text( 'ffb_seen' ),
			'sig'        => $text( 'ffb_sig' ),
		);
	}

	/**
	 * Prueft und speichert. Rechte und Nonce prueft handle() davor.
	 *
	 * @param array $values Aus read_values().
	 * @return array notice (gespeichert oder schon vorhanden) oder values, errors und warnings (Code => Satz)
	 *               fuer die erneute Anzeige.
	 */
	public static function process( $values ) {
		$again = array(
			'values'   => $values,
			'errors'   => array(),
			'warnings' => array(),
		);
		if ( 'save' !== $values['do'] && 'anyway' !== $values['do'] ) {
			return $again;
		}

		$event = FFBooking_Event_Types::get( $values['type'] );
		if ( ! $event ) {
			$again['errors'][] = __( 'Please choose an appointment type.', 'fines-finest-booking' );
			return $again;
		}

		$errors = array();
		$start  = self::resolve_start( $values['date'], $values['time'], $values['fold'] );
		if ( is_wp_error( $start ) ) {
			$errors[] = $start->get_error_message();
			$start    = null;
		}
		if ( mb_strlen( $values['name'] ) < 2 || mb_strlen( $values['name'] ) > FFBooking_Rest::MAX_NAME ) {
			$errors[] = __( 'Please enter a name with at least 2 and at most 120 characters.', 'fines-finest-booking' );
		}
		$email = sanitize_email( $values['email'] );
		if ( ! is_email( $email ) || strlen( $email ) > FFBooking_Rest::MAX_EMAIL ) {
			$errors[] = __( 'This email address does not look right.', 'fines-finest-booking' );
		}
		if ( mb_strlen( $values['phone'] ) > FFBooking_Rest::MAX_PHONE ) {
			$errors[] = __( 'This phone number is too long.', 'fines-finest-booking' );
		}
		if ( $errors ) {
			$again['errors'] = $errors;
			return $again;
		}

		// Zweites Absenden (Doppelklick, Zurueck im Browser): vor allen Warnungen, der erste Eintrag loest sonst
		// selbst welche aus.
		if ( self::already_added( $event, $start, $email ) ) {
			return array( 'notice' => 'manual_exists' );
		}

		// Wurde die Terminart gewechselt, hat die Seite die neuen Fragen noch nicht gezeigt.
		if ( $values['shown_type'] !== (int) $event['id'] && ! empty( $event['questions'] ) ) {
			$again['errors'][] = __( 'You changed the appointment type. Please check its questions below, then add the appointment.', 'fines-finest-booking' );
			return $again;
		}

		if ( $start->getTimestamp() <= ffbooking_now_utc()->getTimestamp() ) {
			$again['errors'][] = __( 'This time is in the past.', 'fines-finest-booking' );
			return $again;
		}

		$end = $start->modify( '+' . (int) $event['duration'] . ' minutes' );
		if ( self::overlaps( $start, $end ) ) {
			$again['errors'][] = __( 'This time overlaps with another appointment or an open request. Please choose a different time.', 'fines-finest-booking' );
			return $again;
		}

		$warnings  = self::warnings( $event, $start, $end );
		$confirmed = array();
		if ( 'anyway' === $values['do'] && hash_equals( self::signature( $event, $start, $values['seen'] ), $values['sig'] ) ) {
			$confirmed = explode( ',', $values['seen'] );
		}
		if ( array_diff( array_keys( $warnings ), $confirmed ) ) {
			// Ein gleichzeitiger zweiter Aufruf sieht sonst den Eintrag des ersten als Warnung.
			if ( self::already_added( $event, $start, $email ) ) {
				return array( 'notice' => 'manual_exists' );
			}
			$again['warnings'] = $warnings;
			return $again;
		}

		$answers = array();
		foreach ( $event['questions'] as $question ) {
			$value = isset( $values['answers'][ $question['key'] ] ) ? $values['answers'][ $question['key'] ] : '';
			if ( 'textarea' !== $question['type'] ) {
				$value = sanitize_text_field( $value );
			}
			if ( '' !== $value ) {
				$answers[ $question['label'] ] = $value;
			}
		}
		if ( '' !== $values['note'] ) {
			$answers[ self::note_label() ] = $values['note'];
		}

		// Kein consent: Niemand hat das Kaestchen angeklickt, consent_at bleibt leer.
		$id = FFBooking_Bookings::create(
			$event,
			$start,
			array(
				'name'    => $values['name'],
				'email'   => $email,
				'phone'   => $values['phone'],
				'source'  => __( 'Entered by hand', 'fines-finest-booking' ),
				'answers' => $answers,
			),
			array(
				// Puffer und Tageslimit nur uebergehen, wenn die Warnung dazu bestaetigt ist.
				'skip_limits' => isset( $warnings['buffer'] ) || isset( $warnings['limit'] ),
				'created_by'  => max( 1, (int) get_current_user_id() ),
				'brevo_off'   => ! $values['brevo'],
			)
		);

		if ( is_wp_error( $id ) ) {
			if ( self::already_added( $event, $start, $email ) ) {
				return array( 'notice' => 'manual_exists' );
			}
			// Inzwischen hat sich etwas geaendert: neu pruefen und zeigen, was jetzt gilt.
			$again['warnings'] = self::overlaps( $start, $end ) ? array() : self::warnings( $event, $start, $end );
			if ( ! $again['warnings'] ) {
				$again['errors'][] = $id->get_error_message();
			}
			return $again;
		}

		$booking = FFBooking_Bookings::get( $id );
		if ( ! $booking ) {
			$again['errors'][] = __( 'The booking could not be saved.', 'fines-finest-booking' );
			return $again;
		}

		// Die Notiz bleibt in der Datenbank. Google (die Person ist dort Gast) und die Mails bekommen sie nicht.
		$public            = $booking;
		$public_answers    = $answers;
		unset( $public_answers[ self::note_label() ] );
		$public['answers'] = wp_json_encode( $public_answers );

		$payload = FFBooking_Bookings::complete(
			$public,
			$event,
			array(
				'mail_client'   => $values['confirm'],
				'mail_operator' => false,
				'brevo_contact' => $values['brevo'],
			)
		);

		$notice = 'manual_' . ( $values['confirm'] ? self::confirmation_result( $id ) : 'none' );
		if ( FFBooking_Google::is_connected() && empty( $payload['google_event_id'] ) ) {
			$notice .= '_google';
		}

		return array( 'notice' => $notice );
	}

	/**
	 * Beschriftung der Notiz unter den Antworten.
	 *
	 * @return string
	 */
	public static function note_label() {
		return self::NOTE_MARK . __( 'Internal note', 'fines-finest-booking' );
	}

	/**
	 * Ist das die Beschriftung einer internen Notiz?
	 *
	 * @param string|int $label Beschriftung unter den Antworten.
	 * @return bool
	 */
	public static function is_note( $label ) {
		return 0 === strpos( (string) $label, self::NOTE_MARK );
	}

	/**
	 * Macht aus Tag und Uhrzeit der Website den Start in UTC.
	 *
	 * @param string $date Y-m-d.
	 * @param string $time HH:MM.
	 * @param string $fold Bei einer doppelten Uhrzeit (Ende der Sommerzeit): first oder second.
	 * @return DateTimeImmutable|WP_Error Fehlercode ffbooking_double, wenn die Wahl fehlt.
	 */
	public static function resolve_start( $date, $time, $fold = '' ) {
		if ( ! preg_match( '/^(\d{4})-(\d\d)-(\d\d)$/D', (string) $date, $m ) || ! checkdate( (int) $m[2], (int) $m[3], (int) $m[1] ) ) {
			return new WP_Error( 'ffbooking_date', __( 'Please choose a date.', 'fines-finest-booking' ) );
		}
		$time = FFBooking_Event_Types::clean_time( $time );
		if ( '' === $time ) {
			return new WP_Error( 'ffbooking_time', __( 'Please enter a time, for example 14:30.', 'fines-finest-booking' ) );
		}

		$instants = self::instants( $date, $time );
		if ( ! $instants ) {
			return new WP_Error( 'ffbooking_gap', __( 'This time does not exist on that day, because the clocks go forward. Please choose a different time.', 'fines-finest-booking' ) );
		}
		if ( count( $instants ) > 1 && 'first' !== $fold && 'second' !== $fold ) {
			return new WP_Error( 'ffbooking_double', __( 'This time happens twice on that day, because the clocks go back. Please choose which one you mean.', 'fines-finest-booking' ) );
		}

		return $instants[ count( $instants ) > 1 && 'second' === $fold ? 1 : 0 ];
	}

	/**
	 * Alle Zeitpunkte, an denen die Uhr der Website diesen Stand zeigt: keiner, einer oder zwei.
	 *
	 * @param string $date Y-m-d.
	 * @param string $time HH:MM.
	 * @return DateTimeImmutable[] In UTC, der fruehere zuerst.
	 */
	protected static function instants( $date, $time ) {
		$zone = ffbooking_timezone();
		$utc  = new DateTimeZone( 'UTC' );
		$wall = new DateTimeImmutable( $date . ' ' . $time . ':00', $utc );
		$out  = array();

		// Die Abstaende zu UTC, die rund um diesen Tag gelten.
		foreach ( array( -86400, 0, 86400 ) as $shift ) {
			$offset = $zone->getOffset( new DateTimeImmutable( '@' . ( $wall->getTimestamp() + $shift ) ) );
			$ts     = $wall->getTimestamp() - $offset;
			$there  = ( new DateTimeImmutable( '@' . $ts ) )->setTimezone( $zone );
			if ( $there->format( 'Y-m-d H:i' ) === $date . ' ' . $time ) {
				$out[ $ts ] = ( new DateTimeImmutable( '@' . $ts ) )->setTimezone( $utc );
			}
		}
		ksort( $out );

		return array_values( $out );
	}

	/**
	 * Liegt eine bestaetigte Buchung oder offene Anfrage auf der Zeit? Ohne Puffer.
	 *
	 * @param DateTimeImmutable $start Start (UTC).
	 * @param DateTimeImmutable $end   Ende (UTC).
	 * @return bool
	 */
	protected static function overlaps( $start, $end ) {
		return FFBooking_Bookings::overlaps_other(
			array(
				'id'        => 0,
				'start_utc' => $start->format( 'Y-m-d H:i:s' ),
				'end_utc'   => $end->format( 'Y-m-d H:i:s' ),
			)
		);
	}

	/**
	 * Steht genau dieser eigene Eintrag schon da?
	 *
	 * @param array             $event Termintyp.
	 * @param DateTimeImmutable $start Start (UTC).
	 * @param string            $email Mailadresse.
	 * @return bool
	 */
	protected static function already_added( $event, $start, $email ) {
		global $wpdb;

		return (int) $wpdb->get_var( // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- eigene Tabelle.
			$wpdb->prepare(
				"SELECT id FROM {$wpdb->prefix}ffbooking_bookings WHERE status = 'confirmed' AND created_by > 0 AND event_type_id = %d AND start_utc = %s AND LOWER(email) = %s",
				(int) $event['id'],
				$start->format( 'Y-m-d H:i:s' ),
				mb_strtolower( $email )
			)
		) > 0;
	}

	/**
	 * Was gegen die Zeit spricht, sich aber uebergehen laesst.
	 *
	 * @param array             $event Termintyp.
	 * @param DateTimeImmutable $start Start (UTC).
	 * @param DateTimeImmutable $end   Ende (UTC).
	 * @return array Code => Satz.
	 */
	public static function warnings( $event, $start, $end ) {
		$out    = array();
		$local  = $start->setTimezone( ffbooking_timezone() );
		$day    = $local->format( 'Y-m-d' );
		$global = FFBooking_Availability::global_limits();

		if ( in_array( $day, (array) $event['blackouts'], true ) || in_array( $day, (array) $global['blackouts'], true ) ) {
			$out['blackout'] = __( 'This day is marked as closed.', 'fines-finest-booking' );
		}

		$weekday = (string) (int) $local->format( 'N' );
		$windows = isset( $event['availability'][ $weekday ] ) ? $event['availability'][ $weekday ] : array();
		if ( ! empty( $global['enforce'] ) ) {
			$windows = FFBooking_Availability::intersect_windows( $windows, isset( $global['hours'][ $weekday ] ) ? $global['hours'][ $weekday ] : array() );
		}
		// In Minuten der Wanduhr, wie die Slotberechnung.
		$from   = (int) $local->format( 'G' ) * 60 + (int) $local->format( 'i' );
		$to     = $from + (int) $event['duration'];
		$inside = false;
		foreach ( $windows as $window ) {
			if ( $from >= self::minutes( $window[0] ) && $to <= self::minutes( $window[1] ) ) {
				$inside = true;
				break;
			}
		}
		if ( ! $inside ) {
			$out['hours'] = __( 'This time is outside your booking hours.', 'fines-finest-booking' );
		}

		$notice = max( (int) $event['min_notice'], (int) $global['min_notice'] );
		if ( $start->getTimestamp() < ffbooking_now_utc()->getTimestamp() + $notice * 60 ) {
			$out['notice'] = sprintf(
				/* translators: %s: length of time, e.g. "2 days" */
				__( 'This time is closer than your minimum notice of %s.', 'fines-finest-booking' ),
				self::span_text( $notice )
			);
		}

		if ( FFBooking_Bookings::daily_limit_reached( $event, $start ) ) {
			$max          = (int) $event['daily_limit'];
			$out['limit'] = sprintf(
				/* translators: %d: number of appointments per day */
				_n( 'The daily limit of %d appointment of this type is already reached on this day.', 'The daily limit of %d appointments of this type is already reached on this day.', $max, 'fines-finest-booking' ),
				$max
			);
		}

		if ( FFBooking_Availability::conflicts_with_bookings( $event, $start, $end ) ) {
			$out['buffer'] = __( 'This time falls into the buffer of another appointment.', 'fines-finest-booking' );
		}

		if ( FFBooking_Google::is_connected() ) {
			$busy_from = new DateTimeImmutable( '@' . ( $start->getTimestamp() - max( 0, (int) $event['buffer_before'] ) * 60 ) );
			$busy_to   = new DateTimeImmutable( '@' . ( $end->getTimestamp() + max( 0, (int) $event['buffer_after'] ) * 60 ) );
			$busy      = FFBooking_Google::get_busy( $busy_from, $busy_to, true );

			if ( is_wp_error( $busy ) ) {
				$out['google_down'] = __( 'Google did not answer. I could not check your calendar.', 'fines-finest-booking' );
			} else {
				foreach ( $busy as $block ) {
					if ( $busy_from->getTimestamp() < $block[1] && $busy_to->getTimestamp() > $block[0] ) {
						$out['google'] = __( 'There is an entry in your Google Calendar at this time (buffer included).', 'fines-finest-booking' );
						break;
					}
				}
			}
		}

		return $out;
	}

	/**
	 * Zeitspanne in Worten, in der groessten Einheit, die aufgeht.
	 *
	 * @param int $minutes Minuten.
	 * @return string
	 */
	public static function span_text( $minutes ) {
		$minutes = max( 0, (int) $minutes );
		if ( $minutes > 0 && 0 === $minutes % 1440 ) {
			$number = intdiv( $minutes, 1440 );
			/* translators: %d: number of days. Used in: "your minimum notice of 2 days" */
			return sprintf( _n( '%d day', '%d days', $number, 'fines-finest-booking' ), $number );
		}
		if ( $minutes > 0 && 0 === $minutes % 60 ) {
			$number = intdiv( $minutes, 60 );
			/* translators: %d: number of hours */
			return sprintf( _n( '%d hour', '%d hours', $number, 'fines-finest-booking' ), $number );
		}

		/* translators: %d: number of minutes */
		return sprintf( _n( '%d minute', '%d minutes', $minutes, 'fines-finest-booking' ), $minutes );
	}

	/**
	 * "HH:MM" in Minuten.
	 *
	 * @param string $time Uhrzeit.
	 * @return int
	 */
	protected static function minutes( $time ) {
		$parts = explode( ':', (string) $time );

		return (int) $parts[0] * 60 + ( isset( $parts[1] ) ? (int) $parts[1] : 0 );
	}

	/**
	 * Bindet "Trotzdem eintragen" an Terminart, Zeit und die gezeigten Warnungen.
	 *
	 * @param array             $event Termintyp.
	 * @param DateTimeImmutable $start Start (UTC).
	 * @param string            $seen  Gezeigte Codes, mit Komma.
	 * @return string
	 */
	public static function signature( $event, $start, $seen ) {
		return hash_hmac( 'sha256', 'manual|' . (int) $event['id'] . '|' . $start->getTimestamp() . '|' . (int) $event['duration'] . '|' . $seen, FFBooking_Rest::plugin_secret() );
	}

	/**
	 * Ging die Bestaetigung raus? Steht im Verlauf der Buchung.
	 *
	 * @param int $id Buchungs-ID.
	 * @return string sent, failed oder unknown.
	 */
	protected static function confirmation_result( $id ) {
		$entries = FFBooking_History::for_bookings( array( $id ) );
		$result  = 'unknown';

		foreach ( isset( $entries[ $id ] ) ? $entries[ $id ] : array() as $entry ) {
			if ( isset( $entry['detail']['mail'] ) && 'confirmation' === $entry['detail']['mail'] ) {
				$result = FFBooking_History::MAIL_SENT === $entry['event'] ? 'sent' : 'failed';
			}
		}

		return $result;
	}

	/**
	 * Terminarten fuer die Auswahl: erst die online buchbaren, dann die abgeschalteten.
	 *
	 * Abgeschaltete bleiben waehlbar: "nicht buchbar" heisst nur, dass sie nicht auf der Website stehen. Am
	 * Telefon kann genau so eine Art gemeint sein, etwa eine interne.
	 *
	 * @return array
	 */
	protected static function choices() {
		$all      = FFBooking_Event_Types::all();
		$active   = array();
		$inactive = array();
		foreach ( $all as $type ) {
			if ( $type['active'] ) {
				$active[] = $type;
			} else {
				$inactive[] = $type;
			}
		}

		return array_merge( $active, $inactive );
	}

	/**
	 * Freie Zeiten eines Tages als Vorschlag.
	 *
	 * @param array  $event Termintyp.
	 * @param string $date  Y-m-d.
	 * @return array|WP_Error Uhrzeiten HH:MM.
	 */
	protected static function suggestions( $event, $date ) {
		$data = FFBooking_Availability::get_slots( $event, $date, 1, ffbooking_now_utc() );
		if ( is_wp_error( $data ) ) {
			return $data;
		}
		$out = array();
		foreach ( $data['days'] as $day ) {
			// Liegt der Tag in der Vergangenheit, liefert get_slots() den heutigen.
			if ( $day['date'] === $date ) {
				$out = array_column( $day['slots'], 'label' );
			}
		}

		return $out;
	}

	/**
	 * Gibt die Seite aus.
	 */
	public static function page() {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}
		$state  = self::$state;
		$values = $state ? $state['values'] : self::read_values( array() );
		if ( ! $state ) {
			$values['confirm'] = true;
		}
		$types = self::choices();
		?>
		<div class="wrap ffb-admin">
			<h1><?php esc_html_e( 'Add appointment', 'fines-finest-booking' ); ?></h1>
			<p><a href="<?php echo esc_url( admin_url( 'admin.php?page=ffbooking-bookings' ) ); ?>"><?php esc_html_e( 'Back to the bookings', 'fines-finest-booking' ); ?></a></p>
			<?php
			if ( ! $types ) {
				echo '<p>' . esc_html__( 'Create an appointment type first.', 'fines-finest-booking' ) . '</p></div>';
				return;
			}
			self::form( $types, $values, $state );
			?>
		</div>
		<?php
	}

	/**
	 * Das Formular.
	 *
	 * @param array      $types  Terminarten.
	 * @param array      $values Eingaben.
	 * @param array|null $state  Ergebnis von process().
	 */
	protected static function form( $types, $values, $state ) {
		$event = null;
		foreach ( $types as $type ) {
			if ( (int) $type['id'] === $values['type'] ) {
				$event = $type;
			}
		}
		if ( ! $event ) {
			$event = $types[0];
		}

		$start    = '' !== $values['date'] && '' !== $values['time'] ? self::resolve_start( $values['date'], $values['time'], $values['fold'] ) : null;
		// Die Wahl bei doppelter Uhrzeit bleibt stehen, auch wenn sie schon getroffen ist.
		$check    = '' !== $values['date'] && '' !== $values['time'] ? self::resolve_start( $values['date'], $values['time'] ) : null;
		$double   = is_wp_error( $check ) && 'ffbooking_double' === $check->get_error_code();
		$warnings = $state ? $state['warnings'] : array();
		?>
		<?php // Der Anker fuehrt nach dem Neuladen zu den Warnungen, sie stehen unten. Ohne Warnung bleibt die Seite oben. ?>
		<form method="post" action="<?php echo esc_url( admin_url( 'admin.php?page=' . self::PAGE ) . '#ffb-warnings' ); ?>">
			<?php wp_nonce_field( self::NONCE ); ?>
			<input type="hidden" name="ffb_manual" value="1">
			<input type="hidden" name="ffb_shown_type" value="<?php echo esc_attr( $event['id'] ); ?>">
			<?php // Erster Knopf im Formular: Die Eingabetaste prueft und traegt ein, statt freie Zeiten zu laden oder Warnungen zu uebergehen. ?>
			<button type="submit" name="ffb_do" value="save" class="screen-reader-text" tabindex="-1" aria-hidden="true"><?php esc_html_e( 'Add appointment', 'fines-finest-booking' ); ?></button>

			<?php if ( $state && $state['errors'] ) : ?>
				<div class="notice notice-error inline" role="alert">
					<?php foreach ( $state['errors'] as $error ) : ?>
						<p><?php echo esc_html( $error ); ?></p>
					<?php endforeach; ?>
				</div>
			<?php endif; ?>

			<p class="description">
				<?php
				/* translators: %s: the asterisk that marks a required field */
				echo wp_kses( sprintf( esc_html__( 'Fields with %s are required.', 'fines-finest-booking' ), '<span class="ffb-required">*</span>' ), array( 'span' => array( 'class' => array() ) ) );
				?>
			</p>
			<table class="form-table" role="presentation">
				<tr>
					<th scope="row"><label for="ffb-type"><?php esc_html_e( 'Appointment type', 'fines-finest-booking' ); ?></label></th>
					<td>
						<select id="ffb-type" name="ffb_type">
							<?php foreach ( $types as $type ) : ?>
								<option value="<?php echo esc_attr( $type['id'] ); ?>" <?php selected( (int) $type['id'], (int) $event['id'] ); ?>>
									<?php
									/* translators: %d: duration in minutes, abbreviated */
									echo esc_html( $type['title'] . ', ' . sprintf( __( '%d min', 'fines-finest-booking' ), (int) $type['duration'] ) );
									if ( ! $type['active'] ) {
										echo ' ' . esc_html__( '(not bookable online)', 'fines-finest-booking' );
									}
									?>
								</option>
							<?php endforeach; ?>
						</select>
					</td>
				</tr>
				<tr>
					<th scope="row"><label for="ffb-date"><?php esc_html_e( 'Date', 'fines-finest-booking' ); ?><?php self::required_star(); ?></label></th>
					<td>
						<input type="date" id="ffb-date" name="ffb_date" value="<?php echo esc_attr( $values['date'] ); ?>" required>
						<button type="submit" name="ffb_do" value="show" class="button" formnovalidate><?php esc_html_e( 'Show free times', 'fines-finest-booking' ); ?></button>
						<?php $listed = self::suggestion_list( $event, $values['date'] ); ?>
					</td>
				</tr>
				<tr>
					<th scope="row"><label for="ffb-time"><?php esc_html_e( 'Time', 'fines-finest-booking' ); ?><?php self::required_star(); ?></label></th>
					<td>
						<input type="time" id="ffb-time" name="ffb_time" value="<?php echo esc_attr( $values['time'] ); ?>" required>
						<p class="description">
							<?php
							echo esc_html(
								sprintf(
									/* translators: %s: time zone, e.g. Berlin time */
									$listed ? __( 'You can pick a free time above or type any other (%s).', 'fines-finest-booking' ) : __( 'Time zone: %s.', 'fines-finest-booking' ),
									FFBooking_Mailer::timezone_label()
								)
							);
							?>
						</p>
						<?php if ( $double ) : ?>
							<fieldset>
								<legend><?php esc_html_e( 'This time happens twice on that day, because the clocks go back.', 'fines-finest-booking' ); ?></legend>
								<label><input type="radio" name="ffb_fold" value="first" <?php checked( $values['fold'], 'first' ); ?>> <?php esc_html_e( 'The first one, still summer time', 'fines-finest-booking' ); ?></label><br>
								<label><input type="radio" name="ffb_fold" value="second" <?php checked( $values['fold'], 'second' ); ?>> <?php esc_html_e( 'The second one, one hour later', 'fines-finest-booking' ); ?></label>
							</fieldset>
						<?php endif; ?>
					</td>
				</tr>
				<tr>
					<th scope="row"><label for="ffb-name"><?php esc_html_e( 'Name', 'fines-finest-booking' ); ?><?php self::required_star(); ?></label></th>
					<td><input type="text" class="regular-text" id="ffb-name" name="ffb_name" value="<?php echo esc_attr( $values['name'] ); ?>" maxlength="120" required autocomplete="off"></td>
				</tr>
				<tr>
					<th scope="row"><label for="ffb-email"><?php esc_html_e( 'Email', 'fines-finest-booking' ); ?><?php self::required_star(); ?></label></th>
					<td><input type="email" class="regular-text" id="ffb-email" name="ffb_email" value="<?php echo esc_attr( $values['email'] ); ?>" maxlength="200" required autocomplete="off" aria-describedby="ffb-email-help">
						<p class="description" id="ffb-email-help"><?php esc_html_e( 'The confirmation and the reminder go to this address.', 'fines-finest-booking' ); ?></p></td>
				</tr>
				<tr>
					<th scope="row"><label for="ffb-phone"><?php esc_html_e( 'Phone', 'fines-finest-booking' ); ?></label></th>
					<td><input type="tel" class="regular-text" id="ffb-phone" name="ffb_phone" value="<?php echo esc_attr( $values['phone'] ); ?>" maxlength="60" autocomplete="off"></td>
				</tr>
				<?php foreach ( $event['questions'] as $question ) : ?>
					<?php $answer = isset( $values['answers'][ $question['key'] ] ) ? $values['answers'][ $question['key'] ] : ''; ?>
					<tr>
						<th scope="row"><label for="ffb-q-<?php echo esc_attr( $question['key'] ); ?>"><?php echo esc_html( $question['label'] ); ?></label></th>
						<td>
							<?php if ( 'textarea' === $question['type'] ) : ?>
								<textarea class="large-text" rows="3" id="ffb-q-<?php echo esc_attr( $question['key'] ); ?>" name="ffb_q[<?php echo esc_attr( $question['key'] ); ?>]"><?php echo esc_textarea( $answer ); ?></textarea>
							<?php else : ?>
								<input type="text" class="regular-text" id="ffb-q-<?php echo esc_attr( $question['key'] ); ?>" name="ffb_q[<?php echo esc_attr( $question['key'] ); ?>]" value="<?php echo esc_attr( $answer ); ?>">
							<?php endif; ?>
						</td>
					</tr>
				<?php endforeach; ?>
				<tr>
					<th scope="row"><label for="ffb-note"><?php esc_html_e( 'Internal note', 'fines-finest-booking' ); ?></label></th>
					<td>
						<textarea class="large-text" rows="3" id="ffb-note" name="ffb_note"><?php echo esc_textarea( $values['note'] ); ?></textarea>
						<p class="description">
							<?php
							echo esc_html(
								FFBooking_Google::is_connected()
									? __( 'Shown in the booking list, and part of a data export for this person. It is not sent to the person and not written to the Google entry.', 'fines-finest-booking' )
									: __( 'Shown in the booking list, and part of a data export for this person. It is not sent to the person.', 'fines-finest-booking' )
							);
							?>
						</p>
					</td>
				</tr>
				<tr>
					<th scope="row"><?php esc_html_e( 'After adding', 'fines-finest-booking' ); ?></th>
					<td>
						<label><input type="checkbox" name="ffb_send" value="1" <?php checked( ! empty( $values['confirm'] ) ); ?>> <?php esc_html_e( 'Send a confirmation to the person', 'fines-finest-booking' ); ?></label>
						<p class="description"><?php esc_html_e( 'The reminder before the appointment goes out as usual, also without this box.', 'fines-finest-booking' ); ?></p>
						<?php if ( FFBooking_Brevo::is_configured() ) : ?>
							<p><label><input type="checkbox" name="ffb_brevo" value="1" <?php checked( ! empty( $values['brevo'] ) ); ?>> <?php esc_html_e( 'Create as a contact in Brevo', 'fines-finest-booking' ); ?></label></p>
							<p class="description"><?php esc_html_e( 'Only tick this if the person has agreed to it.', 'fines-finest-booking' ); ?> <?php esc_html_e( 'Emails that use one of your Brevo templates are sent through Brevo either way.', 'fines-finest-booking' ); ?></p>
						<?php endif; ?>
					</td>
				</tr>
			</table>

			<?php if ( $warnings && $start && ! is_wp_error( $start ) ) : ?>
				<?php $seen = implode( ',', array_keys( $warnings ) ); ?>
				<div id="ffb-warnings" class="notice notice-warning inline" role="alert" tabindex="-1">
					<p><strong><?php esc_html_e( 'Please check before adding:', 'fines-finest-booking' ); ?></strong></p>
					<ul class="ul-disc">
						<?php foreach ( $warnings as $warning ) : ?>
							<li><?php echo esc_html( $warning ); ?></li>
						<?php endforeach; ?>
					</ul>
					<input type="hidden" name="ffb_seen" value="<?php echo esc_attr( $seen ); ?>">
					<input type="hidden" name="ffb_sig" value="<?php echo esc_attr( self::signature( $event, $start, $seen ) ); ?>">
					<p><button type="submit" name="ffb_do" value="anyway" class="button button-primary"><?php esc_html_e( 'Add anyway', 'fines-finest-booking' ); ?></button></p>
				</div>
			<?php else : ?>
				<p class="submit"><button type="submit" name="ffb_do" value="save" class="button button-primary"><?php esc_html_e( 'Add appointment', 'fines-finest-booking' ); ?></button></p>
			<?php endif; ?>
		</form>
		<?php
	}

	/**
	 * Stern hinter der Beschriftung eines Pflichtfelds. Vorlesen muss ihn niemand, das Feld traegt required.
	 */
	protected static function required_star() {
		echo ' <span class="ffb-required" aria-hidden="true">*</span>';
	}

	/**
	 * Vorschlaege unter dem Datum. Ein Klick schreibt die Uhrzeit ins Feld.
	 *
	 * @param array  $event Termintyp.
	 * @param string $date  Y-m-d oder leer.
	 * @return bool Ob freie Zeiten zur Auswahl stehen.
	 */
	protected static function suggestion_list( $event, $date ) {
		if ( ! preg_match( '/^\d{4}-\d\d-\d\d$/D', $date ) ) {
			return false;
		}
		$times = self::suggestions( $event, $date );

		if ( is_wp_error( $times ) ) {
			echo '<p class="description">' . esc_html__( 'Free times cannot be loaded, Google did not answer. You can still type a time.', 'fines-finest-booking' ) . '</p>';
			return false;
		}
		if ( ! $times ) {
			echo '<p class="description">' . esc_html__( 'No free times to suggest on this day. You can still type a time.', 'fines-finest-booking' ) . '</p>';
			return false;
		}
		echo '<p>';
		foreach ( $times as $time ) {
			printf( '<button type="submit" name="ffb_pick" value="%1$s" class="button button-small" formnovalidate>%2$s</button> ', esc_attr( $time ), esc_html( $time ) );
		}
		echo '</p>';

		return true;
	}
}
