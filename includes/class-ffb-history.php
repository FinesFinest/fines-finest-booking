<?php
/**
 * Verlauf je Buchung: was wann passiert ist (BP-85).
 *
 * @package FinesFinestBooking
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Schreibt und liest die Tabelle ffbooking_history.
 *
 * Gespeichert werden nur kurze Codes und wenige gepruefte Angaben (siehe clean_detail()), nie Namen,
 * Adressen, Mailtexte oder Fehlermeldungen. Die Saetze entstehen erst beim Anzeigen. Alles hier scheitert
 * still: Der Verlauf haelt nie eine Buchung auf und gibt nie etwas aus, auch ohne Tabelle.
 */
class FFBooking_History {

	/** Ereignisse (Spalte event). */
	const BOOKED           = 'booked';           // Online gebucht.
	const ADDED            = 'added';            // Im Backend eingetragen.
	const REQUESTED        = 'requested';        // Angefragt.
	const CONFIRMED        = 'confirmed';        // Anfrage bestaetigt.
	const DECLINED         = 'declined';         // Anfrage abgelehnt.
	const EXPIRED          = 'expired';          // Anfrage verfallen.
	const WITHDRAWN        = 'withdrawn';        // Anfrage zurueckgezogen.
	const MOVED            = 'moved';            // Verschoben. detail: from, to, from_type, to_type.
	const CANCELLED        = 'cancelled';        // Abgesagt.
	const MAIL_SENT        = 'mail_sent';        // Mail angenommen. detail: mail, via.
	const MAIL_FAILED      = 'mail_failed';      // Mail nicht angenommen. detail: mail, via (leer ohne Versandversuch).
	const REMINDER_PLANNED = 'reminder_planned'; // Erinnerung bei Brevo eingeplant. detail: at.
	const REMINDER_REMOVED = 'reminder_removed'; // Eingeplante Erinnerung bei Brevo geloescht.
	const GOOGLE_FAILED    = 'google_failed';    // Google hat nicht bestaetigt. detail: op (create, move, delete).
	const GOOGLE_LINKED    = 'google_linked';    // Der Kalendereintrag ist nachtraeglich doch da.

	/** Wer (Spalte actor). */
	const ACTOR_OPERATOR = 'operator'; // Betreiber*in.
	const ACTOR_PERSON   = 'person';   // Die Person, die gebucht hat.
	const ACTOR_PLUGIN   = 'plugin';

	/** Wege einer Mail (detail: via). */
	const VIA_WEBSITE  = 'website';
	const VIA_OWN      = 'own';
	const VIA_FALLBACK = 'fallback';
	const VIA_BREVO    = 'brevo';

	/**
	 * Hooks registrieren. Laeuft auf plugins_loaded, nur wenn die Tabellen stehen.
	 *
	 * Der Verlauf wird direkt an den Stellen geschrieben, an denen etwas passiert, nicht ueber Hooks.
	 */
	public static function init() {
	}

	/**
	 * Schreibt einen Eintrag. Ohne die Buchung in der Datenbank entsteht keiner, so bleibt nach einer
	 * Loeschung nichts zurueck.
	 *
	 * @param int    $booking_id Buchungs-ID.
	 * @param string $event      Eine der Ereignis-Konstanten.
	 * @param string $actor      Eine der ACTOR_-Konstanten.
	 * @param array  $detail     Angaben, siehe clean_detail().
	 */
	public static function record( $booking_id, $event, $actor = self::ACTOR_PLUGIN, $detail = array() ) {
		global $wpdb;

		$booking_id = (int) $booking_id;
		if ( $booking_id <= 0 || ! in_array( $event, self::events(), true ) ) {
			return;
		}
		if ( ! in_array( $actor, array( self::ACTOR_OPERATOR, self::ACTOR_PERSON, self::ACTOR_PLUGIN ), true ) ) {
			$actor = self::ACTOR_PLUGIN;
		}
		$detail = self::clean_detail( $detail );

		$quiet = self::quiet();
		try {
			$wpdb->query( // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- eigene Tabelle.
				$wpdb->prepare(
					"INSERT INTO {$wpdb->prefix}ffbooking_history (booking_id, created_at, event, actor, detail) SELECT id, %s, %s, %s, %s FROM {$wpdb->prefix}ffbooking_bookings WHERE id = %d",
					ffbooking_now_utc()->format( 'Y-m-d H:i:s' ),
					$event,
					$actor,
					$detail ? (string) wp_json_encode( $detail ) : '',
					$booking_id
				)
			);
		} catch ( Throwable $e ) {
			unset( $e ); // Der Verlauf haelt nichts auf.
		}
		self::loud( $quiet );
	}

	/**
	 * Schreibt das Ergebnis eines Versands.
	 *
	 * Wiederholt das Plugin eine gescheiterte Mail von selbst (Erinnerung im naechsten Cron-Lauf), bleibt es
	 * bei einem Eintrag. Ein neuer Versuch der Betreiber*in zaehlt fuer sich.
	 *
	 * @param int    $booking_id Buchungs-ID.
	 * @param string $mail_key   Mail-Schluessel.
	 * @param bool   $sent       Angenommen?
	 * @param string $via        Eine der VIA_-Konstanten, leer ohne Versandversuch.
	 * @param string $actor      Wer den Versand ausgeloest hat.
	 */
	public static function record_mail( $booking_id, $mail_key, $sent, $via = '', $actor = self::ACTOR_PLUGIN ) {
		if ( ! $sent && self::ACTOR_PLUGIN === $actor && self::failed_already( (int) $booking_id, (string) $mail_key ) ) {
			return;
		}
		self::record(
			$booking_id,
			$sent ? self::MAIL_SENT : self::MAIL_FAILED,
			$actor,
			array(
				'mail' => $mail_key,
				'via'  => $via,
			)
		);
	}

	/**
	 * Steht schon ein Fehlschlag dieser Mail da, ohne dass seither etwas anderes mit der Buchung passiert ist?
	 *
	 * @param int    $booking_id Buchungs-ID.
	 * @param string $mail_key   Mail-Schluessel.
	 * @return bool
	 */
	protected static function failed_already( $booking_id, $mail_key ) {
		$entries = self::for_bookings( array( $booking_id ) );
		$entries = isset( $entries[ $booking_id ] ) ? $entries[ $booking_id ] : array();

		foreach ( array_reverse( $entries ) as $entry ) {
			if ( self::MAIL_SENT !== $entry['event'] && self::MAIL_FAILED !== $entry['event'] ) {
				return false;
			}
			if ( isset( $entry['detail']['mail'] ) && $entry['detail']['mail'] === $mail_key ) {
				return self::MAIL_FAILED === $entry['event'];
			}
		}

		return false;
	}

	/**
	 * Eintraege vieler Buchungen in einer Abfrage.
	 *
	 * @param array $booking_ids Buchungs-IDs.
	 * @return array Buchungs-ID => Eintraege (booking_id, created_at in UTC, event, actor, detail als Feld),
	 *               aelteste zuerst. Buchungen ohne Eintrag fehlen. Leer, wenn die Tabelle fehlt.
	 */
	public static function for_bookings( $booking_ids ) {
		global $wpdb;

		$ids = array_values( array_unique( array_filter( array_map( 'intval', (array) $booking_ids ) ) ) );
		if ( ! $ids ) {
			return array();
		}

		$out   = array();
		$quiet = self::quiet();
		try {
			$marks = implode( ',', array_fill( 0, count( $ids ), '%d' ) );
			// phpcs:disable WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders -- eigene Tabelle, $marks besteht nur aus %d, je ID eines.
			$rows = $wpdb->get_results(
				$wpdb->prepare( "SELECT booking_id, created_at, event, actor, detail FROM {$wpdb->prefix}ffbooking_history WHERE booking_id IN ({$marks}) ORDER BY created_at ASC, id ASC", $ids ),
				ARRAY_A
			);
			// phpcs:enable

			foreach ( (array) $rows as $row ) {
				if ( ! is_array( $row ) || empty( $row['booking_id'] ) || empty( $row['event'] ) ) {
					continue;
				}
				$detail        = ! empty( $row['detail'] ) ? json_decode( (string) $row['detail'], true ) : array();
				$row['detail'] = is_array( $detail ) ? $detail : array();

				$out[ (int) $row['booking_id'] ][] = $row;
			}
		} catch ( Throwable $e ) {
			unset( $e );
			$out = array();
		}
		self::loud( $quiet );

		return $out;
	}

	/**
	 * Loescht den Verlauf einer Buchung.
	 *
	 * @param int $booking_id Buchungs-ID.
	 */
	public static function delete_for( $booking_id ) {
		global $wpdb;

		$quiet = self::quiet();
		$wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->prefix}ffbooking_history WHERE booking_id = %d", (int) $booking_id ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- eigene Tabelle.
		self::loud( $quiet );
	}

	/**
	 * Loescht Eintraege, deren Buchung es nicht mehr gibt, egal auf welchem Weg sie verschwunden ist.
	 */
	public static function delete_orphans() {
		global $wpdb;

		$quiet = self::quiet();
		$wpdb->query( "DELETE FROM {$wpdb->prefix}ffbooking_history WHERE booking_id NOT IN ( SELECT id FROM {$wpdb->prefix}ffbooking_bookings )" ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- eigene Tabelle, ohne Eingaben.
		self::loud( $quiet );
	}

	/**
	 * Verlauf einer Buchung fuer die Anzeige.
	 *
	 * Bei Buchungen aus der Zeit vor 1.10 fehlt der Anfang. Was an der Buchung selbst steht, wird ergaenzt:
	 * gebucht, letzte Verschiebung, abgesagt (ohne Zeitpunkt, der wurde nie gespeichert).
	 *
	 * @param array $booking Buchung als Datenbankzeile.
	 * @param array $stored  Eintraege dieser Buchung aus for_bookings().
	 * @return array entries (Eintraege, created_at leer ohne bekannten Zeitpunkt) und complete (bool).
	 */
	public static function timeline( $booking, $stored ) {
		$stored = array_values( (array) $stored );
		$known  = array_column( $stored, 'event' );
		if ( array_intersect( $known, array( self::BOOKED, self::ADDED, self::REQUESTED ) ) ) {
			return array(
				'entries'  => $stored,
				'complete' => true,
			);
		}

		$entries = $stored;
		if ( ! empty( $booking['created_at'] ) ) {
			$entries[] = self::entry( (string) $booking['created_at'], self::BOOKED, self::ACTOR_PERSON );
		}
		$previous = FFBooking_Bookings::decode_previous( $booking );
		if ( $previous && ! empty( $booking['rescheduled_at'] ) && ! in_array( self::MOVED, $known, true ) ) {
			$entries[] = self::entry(
				(string) $booking['rescheduled_at'],
				self::MOVED,
				self::ACTOR_PERSON,
				array(
					'from'      => $previous['start_utc'],
					'to'        => (string) $booking['start_utc'],
					'from_type' => $previous['event_type_id'],
					'to_type'   => (int) $booking['event_type_id'],
				)
			);
		}
		// Stabil nach Zeit sortiert, Eintraege ohne Zeit kommen danach.
		usort(
			$entries,
			static function ( $a, $b ) {
				return strcmp( (string) $a['created_at'], (string) $b['created_at'] );
			}
		);
		if ( isset( $booking['status'] ) && FFBooking_Bookings::STATUS_CANCELLED === $booking['status'] && ! in_array( self::CANCELLED, $known, true ) ) {
			$by        = isset( $booking['cancelled_by'] ) ? (string) $booking['cancelled_by'] : '';
			$actor     = 'operator' === $by ? self::ACTOR_OPERATOR : ( 'client' === $by ? self::ACTOR_PERSON : '' );
			$entries[] = self::entry( '', self::CANCELLED, $actor );
		}

		return array(
			'entries'  => $entries,
			'complete' => false,
		);
	}

	/**
	 * Ein Eintrag in der Form von for_bookings().
	 *
	 * @param string $at     Zeitpunkt (UTC) oder leer.
	 * @param string $event  Ereignis.
	 * @param string $actor  Wer.
	 * @param array  $detail Angaben.
	 * @return array
	 */
	protected static function entry( $at, $event, $actor, $detail = array() ) {
		return array(
			'created_at' => $at,
			'event'      => $event,
			'actor'      => $actor,
			'detail'     => $detail,
		);
	}

	/**
	 * Satz zu einem Eintrag, in der gerade aktiven Sprache. Unmaskiert, beim Ausgeben maskieren.
	 *
	 * @param array $entry Eintrag aus for_bookings() oder timeline().
	 * @return string
	 */
	public static function text( $entry ) {
		$event  = isset( $entry['event'] ) ? (string) $entry['event'] : '';
		$detail = isset( $entry['detail'] ) && is_array( $entry['detail'] ) ? $entry['detail'] : array();

		switch ( $event ) {
			case self::BOOKED:
				return __( 'Booked', 'fines-finest-booking' );
			case self::ADDED:
				return __( 'Entered in the backend', 'fines-finest-booking' );
			case self::REQUESTED:
				return __( 'Requested', 'fines-finest-booking' );
			case self::CONFIRMED:
				return __( 'Request confirmed', 'fines-finest-booking' );
			case self::DECLINED:
				return __( 'Request declined', 'fines-finest-booking' );
			case self::EXPIRED:
				return __( 'Request expired without an answer', 'fines-finest-booking' );
			case self::WITHDRAWN:
				return __( 'Request withdrawn', 'fines-finest-booking' );
			case self::CANCELLED:
				return __( 'Cancelled', 'fines-finest-booking' );
			case self::MOVED:
				return self::moved_text( $detail );
			case self::MAIL_SENT:
			case self::MAIL_FAILED:
				return self::mail_text( self::MAIL_SENT === $event, $detail );
			case self::REMINDER_PLANNED:
				return empty( $detail['at'] )
					? __( 'Reminder scheduled at Brevo', 'fines-finest-booking' )
					: sprintf(
						/* translators: %s: date and time */
						__( 'Reminder scheduled at Brevo for %s', 'fines-finest-booking' ),
						FFBooking_Mailer::format_datetime( $detail['at'] )
					);
			case self::REMINDER_REMOVED:
				return __( 'Scheduled reminder deleted at Brevo', 'fines-finest-booking' );
			case self::GOOGLE_FAILED:
				$op = isset( $detail['op'] ) ? $detail['op'] : '';
				if ( 'move' === $op ) {
					return __( 'Google did not confirm the new time in the calendar', 'fines-finest-booking' );
				}
				if ( 'delete' === $op ) {
					return __( 'Google did not confirm that the calendar entry is deleted', 'fines-finest-booking' );
				}
				return __( 'Google did not confirm the calendar entry', 'fines-finest-booking' );
			case self::GOOGLE_LINKED:
				return __( 'The calendar entry was created after all', 'fines-finest-booking' );
		}

		return $event;
	}

	/**
	 * Satz zum Verschieben, mit alter und neuer Zeit und bei einem Wechsel den Termintypen.
	 *
	 * @param array $detail Angaben.
	 * @return string
	 */
	protected static function moved_text( $detail ) {
		if ( empty( $detail['from'] ) || empty( $detail['to'] ) ) {
			return __( 'Moved', 'fines-finest-booking' );
		}
		$switched = ! empty( $detail['from_type'] ) && ! empty( $detail['to_type'] ) && (int) $detail['from_type'] !== (int) $detail['to_type'];
		$times    = array();
		foreach ( array( 'from', 'to' ) as $side ) {
			$time = FFBooking_Mailer::format_datetime( $detail[ $side ] );
			$type = $switched ? FFBooking_Event_Types::get( (int) $detail[ $side . '_type' ] ) : null;

			$times[] = $type ? $type['title'] . ', ' . $time : $time;
		}

		return sprintf(
			/* translators: 1: previous appointment, 2: new appointment */
			__( 'Moved from %1$s to %2$s', 'fines-finest-booking' ),
			$times[0],
			$times[1]
		);
	}

	/**
	 * Satz zu einer Mail, mit Art und Weg.
	 *
	 * @param bool  $sent   Angenommen?
	 * @param array $detail mail und via.
	 * @return string
	 */
	protected static function mail_text( $sent, $detail ) {
		$label = FFBooking_Mail_Texts::label( isset( $detail['mail'] ) ? (string) $detail['mail'] : '' );
		$ways  = array(
			self::VIA_WEBSITE  => __( 'via the website', 'fines-finest-booking' ),
			self::VIA_OWN      => __( 'via your own address', 'fines-finest-booking' ),
			self::VIA_FALLBACK => __( 'via the fallback way', 'fines-finest-booking' ),
			self::VIA_BREVO    => __( 'via Brevo', 'fines-finest-booking' ),
		);
		$via   = isset( $detail['via'] ) && isset( $ways[ $detail['via'] ] ) ? $ways[ $detail['via'] ] : '';

		if ( $sent ) {
			/* translators: %s: name of the email, e.g. "Confirmation" */
			$text = sprintf( __( 'Email "%s" sent', 'fines-finest-booking' ), $label );
		} else {
			/* translators: %s: name of the email, e.g. "Confirmation" */
			$text = sprintf( __( 'Email "%s" could not be sent', 'fines-finest-booking' ), $label );
		}

		return '' !== $via ? $text . ' (' . $via . ')' : $text;
	}

	/**
	 * Wer es ausgeloest hat, als Wort.
	 *
	 * @param string $actor   Eine der ACTOR_-Konstanten, leer wenn unbekannt.
	 * @param bool   $neutral Fuer die Datenauskunft: Dort liest die Person mit, "du" waere falsch.
	 * @return string
	 */
	public static function actor_label( $actor, $neutral = false ) {
		if ( self::ACTOR_OPERATOR === $actor ) {
			return $neutral ? __( 'the host', 'fines-finest-booking' ) : __( 'you', 'fines-finest-booking' );
		}
		if ( self::ACTOR_PERSON === $actor ) {
			return $neutral ? __( 'the person who booked', 'fines-finest-booking' ) : __( 'the person', 'fines-finest-booking' );
		}

		return self::ACTOR_PLUGIN === $actor ? __( 'the plugin', 'fines-finest-booking' ) : '';
	}

	/**
	 * Ist die letzte Bestaetigungsmail dieser Buchung gescheitert? Ohne Verlauf gilt sie als verschickt.
	 *
	 * @param int $id Buchungs-ID.
	 * @return bool
	 */
	public static function confirmation_failed( $id ) {
		return array() !== self::mail_failed( array( $id ), 'confirmation' );
	}

	/**
	 * Bei welchen Buchungen ist der letzte Versand dieser Mail gescheitert?
	 *
	 * @param int[]  $ids      Buchungs-IDs.
	 * @param string $mail_key Mail-Schluessel.
	 * @return int[] Die IDs, bei denen er gescheitert ist.
	 */
	public static function mail_failed( $ids, $mail_key ) {
		$failed = array();
		foreach ( self::for_bookings( $ids ) as $id => $entries ) {
			foreach ( array_reverse( $entries ) as $entry ) {
				$mail = isset( $entry['detail']['mail'] ) ? $entry['detail']['mail'] : '';
				if ( $mail_key === $mail && in_array( $entry['event'], array( self::MAIL_SENT, self::MAIL_FAILED ), true ) ) {
					if ( self::MAIL_FAILED === $entry['event'] ) {
						$failed[] = (int) $id;
					}
					break;
				}
			}
		}

		return $failed;
	}

	/**
	 * Alle Ereignis-Codes.
	 *
	 * @return array
	 */
	public static function events() {
		return array(
			self::BOOKED,
			self::ADDED,
			self::REQUESTED,
			self::CONFIRMED,
			self::DECLINED,
			self::EXPIRED,
			self::WITHDRAWN,
			self::MOVED,
			self::CANCELLED,
			self::MAIL_SENT,
			self::MAIL_FAILED,
			self::REMINDER_PLANNED,
			self::REMINDER_REMOVED,
			self::GOOGLE_FAILED,
			self::GOOGLE_LINKED,
		);
	}

	/**
	 * Laesst nur die bekannten Angaben in der bekannten Form durch. So kann kein Name, keine Adresse und
	 * keine Fehlermeldung in den Verlauf geraten.
	 *
	 * @param array $detail mail, via, op, from, to, at (UTC), from_type, to_type.
	 * @return array
	 */
	protected static function clean_detail( $detail ) {
		$patterns = array(
			'mail' => '/^[a-z_]{1,40}$/D',
			'via'  => '/^(website|own|fallback|brevo)$/D',
			'op'   => '/^(create|move|delete)$/D',
			'from' => '/^\d{4}-\d\d-\d\d \d\d:\d\d:\d\d$/D',
			'to'   => '/^\d{4}-\d\d-\d\d \d\d:\d\d:\d\d$/D',
			'at'   => '/^\d{4}-\d\d-\d\d \d\d:\d\d:\d\d$/D',
		);
		$clean    = array();
		foreach ( (array) $detail as $key => $value ) {
			if ( ( 'from_type' === $key || 'to_type' === $key ) && is_numeric( $value ) ) {
				$clean[ $key ] = (int) $value;
			} elseif ( isset( $patterns[ $key ] ) && is_string( $value ) && preg_match( $patterns[ $key ], $value ) ) {
				$clean[ $key ] = $value;
			}
		}

		return $clean;
	}

	/**
	 * Schaltet die Ausgabe von Datenbankfehlern ab, etwa wenn die Tabelle fehlt.
	 *
	 * @return bool|null Vorheriger Wert fuer loud().
	 */
	protected static function quiet() {
		global $wpdb;

		return is_object( $wpdb ) && method_exists( $wpdb, 'suppress_errors' ) ? $wpdb->suppress_errors( true ) : null;
	}

	/**
	 * Stellt den vorherigen Wert wieder her.
	 *
	 * @param bool|null $before Ergebnis von quiet().
	 */
	protected static function loud( $before ) {
		global $wpdb;

		if ( null !== $before ) {
			$wpdb->suppress_errors( $before );
		}
	}
}
