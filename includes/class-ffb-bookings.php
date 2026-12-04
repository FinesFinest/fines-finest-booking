<?php
/**
 * Buchungen: lesen, anlegen, stornieren.
 *
 * @package FinesFinestBooking
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Datenzugriff fuer Buchungen.
 */
class FFBooking_Bookings {

	/**
	 * Bestaetigte Buchungen in einem Zeitraum.
	 *
	 * @param DateTimeInterface $from          Start (UTC).
	 * @param DateTimeInterface $to            Ende (UTC).
	 * @param int               $event_type_id Nur dieser Termintyp; 0 fuer alle.
	 * @return array
	 */
	public static function in_range( $from, $to, $event_type_id = 0 ) {
		global $wpdb;

		if ( $event_type_id > 0 ) {
			$rows = $wpdb->get_results( // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- eigene Tabelle.
				$wpdb->prepare(
					"SELECT * FROM {$wpdb->prefix}ffbooking_bookings WHERE status = 'confirmed' AND event_type_id = %d AND end_utc > %s AND start_utc < %s ORDER BY start_utc ASC",
					(int) $event_type_id,
					$from->format( 'Y-m-d H:i:s' ),
					$to->format( 'Y-m-d H:i:s' )
				),
				ARRAY_A
			);
		} else {
			$rows = $wpdb->get_results( // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- eigene Tabelle.
				$wpdb->prepare(
					"SELECT * FROM {$wpdb->prefix}ffbooking_bookings WHERE status = 'confirmed' AND end_utc > %s AND start_utc < %s ORDER BY start_utc ASC",
					$from->format( 'Y-m-d H:i:s' ),
					$to->format( 'Y-m-d H:i:s' )
				),
				ARRAY_A
			);
		}

		return (array) $rows;
	}

	/**
	 * Buchung per ID.
	 *
	 * @param int $id ID.
	 * @return array|null
	 */
	public static function get( $id ) {
		global $wpdb;

		return $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$wpdb->prefix}ffbooking_bookings WHERE id = %d", (int) $id ), ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- eigene Tabelle.
	}

	/**
	 * Buchung per Storno-Token.
	 *
	 * @param string $token Token.
	 * @return array|null
	 */
	public static function get_by_token( $token ) {
		global $wpdb;
		$token = preg_replace( '/[^a-f0-9]/i', '', (string) $token );

		if ( strlen( $token ) < 20 ) {
			return null;
		}

		return $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$wpdb->prefix}ffbooking_bookings WHERE token = %s", $token ), ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- eigene Tabelle.
	}

	/**
	 * Prueft, ob ein Slot noch frei ist, und legt die Buchung an.
	 * Eine Datenbanksperre sorgt dafuer, dass zwei gleichzeitige Buchungen nicht denselben Slot bekommen.
	 *
	 * @param array             $event Termintyp.
	 * @param DateTimeImmutable $start Start (UTC).
	 * @param array             $data  Formulardaten.
	 * @return int|WP_Error
	 */
	public static function create( $event, $start, $data ) {
		global $wpdb;
		$table = FFBooking_Install::table_bookings();

		$lock = self::acquire_lock();
		if ( is_wp_error( $lock ) ) {
			return $lock;
		}

		$end = $start->modify( '+' . (int) $event['duration'] . ' minutes' );

		$conflict = (int) $wpdb->get_var( // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- eigene Tabelle, unter der Buchungssperre.
			$wpdb->prepare(
				"SELECT COUNT(*) FROM {$wpdb->prefix}ffbooking_bookings WHERE status = 'confirmed' AND start_utc < %s AND end_utc > %s",
				$end->format( 'Y-m-d H:i:s' ),
				$start->format( 'Y-m-d H:i:s' )
			)
		);

		// Erst die reine Ueberschneidung, dann der Abstand samt Puffer beider Seiten.
		if ( $conflict > 0 || FFBooking_Availability::conflicts_with_bookings( $event, $start, $end ) ) {
			self::release_lock();
			return new WP_Error( 'ffbooking_taken', __( 'This slot has just been taken. Please pick another one.', 'fines-finest-booking' ) );
		}

		$token          = bin2hex( random_bytes( 24 ) );
		$operator_token = bin2hex( random_bytes( 24 ) );

		// Erinnerung: Zeitpunkt nach dem Termintyp. Wer kurzfristig bucht, hat die Bestaetigung gerade
		// erst bekommen und braucht keine Erinnerung mehr (Zustand aus, siehe FFBooking_Cron::initial_fields()).
		$reminder = FFBooking_Cron::initial_fields( $event, $start );

		$inserted = $wpdb->insert( // phpcs:ignore WordPress.DB
			$table,
			array(
				'event_type_id'  => (int) $event['id'],
				'start_utc'      => $start->format( 'Y-m-d H:i:s' ),
				'end_utc'        => $end->format( 'Y-m-d H:i:s' ),
				'name'           => $data['name'],
				'email'          => $data['email'],
				'phone'          => $data['phone'],
				'answers'        => wp_json_encode( $data['answers'] ),
				'status'         => 'confirmed',
				'token'          => $token,
				'source'         => isset( $data['source'] ) ? $data['source'] : '',
				'consent_at'     => current_time( 'mysql', true ),
				// Altes Feld, weiter gepflegt, falls jemand auf 1.8 zurueckgeht.
				'reminder_sent'  => FFBooking_Cron::STATE_OPEN === $reminder['reminder_state'] ? 0 : 1,
				'reminder_at'    => $reminder['reminder_at'],
				'reminder_state' => $reminder['reminder_state'],
				'operator_token' => $operator_token,
				'created_at'     => current_time( 'mysql', true ),
			),
			array( '%d', '%s', '%s', '%s', '%s', '%s', '%s', '%s', '%s', '%s', '%s', '%d', '%s', '%s', '%s', '%s' )
		);

		self::release_lock();

		if ( ! $inserted ) {
			return new WP_Error( 'ffbooking_db', __( 'The booking could not be saved.', 'fines-finest-booking' ) );
		}

		return (int) $wpdb->insert_id;
	}

	/**
	 * Meldet eine fertige Buchung: nach Google-Termin und Mails, mit allen Angaben aus der Datenbank.
	 *
	 * Loest die Aktion ffbooking_booking_created aus. Darauf hoert etwa das Brevo-Paket, um die
	 * Erinnerung einzuplanen. Absichtlich nicht in create(): Dort fehlen Meet-Link und Google-IDs noch.
	 *
	 * @param int        $id    Buchungs-ID.
	 * @param array|null $event Termintyp, sonst wird er gelesen.
	 */
	public static function announce_created( $id, $event = null ) {
		$booking = self::get( $id );
		if ( ! $booking ) {
			return;
		}
		if ( ! is_array( $event ) ) {
			$event = FFBooking_Event_Types::get( (int) $booking['event_type_id'] );
		}

		/**
		 * Eine Buchung ist angelegt, Google-Termin und Mails sind erledigt.
		 *
		 * @param array      $booking Buchung als Datenbankzeile (answers als JSON-Text).
		 * @param array|null $event   Termintyp.
		 */
		do_action( 'ffbooking_booking_created', $booking, $event );
	}

	/**
	 * Buchung per Schluessel der Betreiber*in (Absage-Link aus der Mail "Neue Buchung").
	 *
	 * @param string $token Schluessel.
	 * @return array|null
	 */
	public static function get_by_operator_token( $token ) {
		global $wpdb;
		$token = preg_replace( '/[^a-f0-9]/i', '', (string) $token );

		if ( strlen( $token ) < 20 ) {
			return null;
		}

		return $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$wpdb->prefix}ffbooking_bookings WHERE operator_token = %s", $token ), ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- eigene Tabelle.
	}

	/**
	 * Setzt Erinnerungszustand und, wenn angegeben, die Kennung der bei Brevo eingeplanten Mail.
	 *
	 * @param int         $id                Buchungs-ID.
	 * @param string      $state             Eine der FFBooking_Cron::STATE_-Konstanten.
	 * @param string|null $brevo_reminder_id messageId oder batchId von Brevo, '' zum Leeren, null laesst sie stehen.
	 * @return bool
	 */
	public static function set_reminder( $id, $state, $brevo_reminder_id = null ) {
		global $wpdb;

		$fields  = array( 'reminder_state' => (string) $state );
		$formats = array( '%s' );
		if ( FFBooking_Cron::STATE_SENT === $state ) {
			$fields['reminder_sent'] = 1;
			$formats[]               = '%d';
		}
		if ( null !== $brevo_reminder_id ) {
			$fields['brevo_reminder_id'] = (string) $brevo_reminder_id;
			$formats[]                   = '%s';
		}

		return false !== $wpdb->update( FFBooking_Install::table_bookings(), $fields, array( 'id' => (int) $id ), $formats, array( '%d' ) ); // phpcs:ignore WordPress.DB
	}

	/**
	 * Erhoeht den SEQUENCE-Zaehler der Kalenderdatei. Bei jedem Verschieben und bei der Absage aufrufen,
	 * bevor die Mail gebaut wird, sonst verwerfen Kalenderprogramme die Aenderung.
	 *
	 * @param int $id Buchungs-ID.
	 * @return int Neuer Wert.
	 */
	public static function bump_ics_sequence( $id ) {
		global $wpdb;

		$wpdb->query( $wpdb->prepare( "UPDATE {$wpdb->prefix}ffbooking_bookings SET ics_sequence = ics_sequence + 1 WHERE id = %d", (int) $id ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- eigene Tabelle.

		return (int) $wpdb->get_var( $wpdb->prepare( "SELECT ics_sequence FROM {$wpdb->prefix}ffbooking_bookings WHERE id = %d", (int) $id ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- eigene Tabelle.
	}

	/**
	 * Name der Datenbanksperre. Enthaelt Datenbank und Tabellenpraefix, damit sich
	 * mehrere WordPress-Installationen auf demselben Datenbankserver nicht gegenseitig blockieren.
	 *
	 * @return string
	 */
	protected static function lock_name() {
		global $wpdb;

		return 'ffbooking_booking_' . md5( $wpdb->dbname . '|' . $wpdb->prefix );
	}

	/**
	 * Holt die Sperre fuer das Anlegen einer Buchung.
	 *
	 * Eine benannte MySQL-Sperre (GET_LOCK) ist atomar, gilt ueber alle Termintypen
	 * hinweg und wird von der Datenbank selbst freigegeben, wenn der Request abbricht.
	 * Eine Sperre ueber add_option() reicht dafuer nicht: WordPress schreibt dort mit
	 * INSERT ... ON DUPLICATE KEY UPDATE, zwei gleichzeitige Aufrufe melden also beide Erfolg.
	 *
	 * @return true|WP_Error
	 */
	protected static function acquire_lock() {
		global $wpdb;

		$result = $wpdb->get_var( $wpdb->prepare( 'SELECT GET_LOCK(%s, %d)', self::lock_name(), 5 ) ); // phpcs:ignore WordPress.DB

		if ( null === $result ) {
			// Die Datenbank liefert keine Sperre. Buchen geht weiter, aber nicht still.
			FFBooking_Google::log(
				sprintf(
					/* translators: %s: database error message in parentheses, may be empty */
					__( 'Booking lock unavailable%s. The booking was saved without a lock.', 'fines-finest-booking' ),
					$wpdb->last_error ? ' (' . $wpdb->last_error . ')' : ''
				)
			);
			return true;
		}

		if ( 1 === (int) $result ) {
			return true;
		}

		return new WP_Error( 'ffbooking_locked', __( 'Someone else is booking this slot right now. Please try again in a moment.', 'fines-finest-booking' ) );
	}

	/**
	 * Gibt die Sperre wieder frei.
	 */
	protected static function release_lock() {
		global $wpdb;

		$wpdb->get_var( $wpdb->prepare( 'SELECT RELEASE_LOCK(%s)', self::lock_name() ) ); // phpcs:ignore WordPress.DB
	}

	/**
	 * Schreibt Google-Daten an eine Buchung.
	 *
	 * @param int    $id        Buchungs-ID.
	 * @param string $event_id  Google-Event-ID.
	 * @param string $meet_url  Meet-Link.
	 * @param string $before_id Google-Event-ID der Sperrzeit vor dem Termin, leer ohne.
	 * @param string $after_id  Google-Event-ID der Sperrzeit nach dem Termin, leer ohne.
	 */
	public static function set_google( $id, $event_id, $meet_url, $before_id = '', $after_id = '' ) {
		global $wpdb;
		$wpdb->update( // phpcs:ignore WordPress.DB
			FFBooking_Install::table_bookings(),
			array(
				'google_event_id'  => (string) $event_id,
				'meet_url'         => esc_url_raw( (string) $meet_url ),
				'google_before_id' => (string) $before_id,
				'google_after_id'  => (string) $after_id,
			),
			array( 'id' => (int) $id ),
			array( '%s', '%s', '%s', '%s' ),
			array( '%d' )
		);
	}

	/**
	 * Google-Event-IDs einer Buchung: Termin und, falls angelegt, die beiden Sperrzeiten.
	 *
	 * @param array $booking Buchung.
	 * @return array
	 */
	public static function google_event_ids( $booking ) {
		$ids = array();
		foreach ( array( 'google_event_id', 'google_before_id', 'google_after_id' ) as $column ) {
			if ( ! empty( $booking[ $column ] ) ) {
				$ids[] = (string) $booking[ $column ];
			}
		}

		return $ids;
	}

	/**
	 * Storniert eine Buchung inklusive Google-Termin.
	 *
	 * @param int  $id            Buchungs-ID.
	 * @param bool $notify_client Kund*in benachrichtigen.
	 * @return bool
	 */
	public static function cancel( $id, $notify_client = true ) {
		global $wpdb;

		$booking = self::get( $id );
		if ( ! $booking || 'cancelled' === $booking['status'] ) {
			return false;
		}

		$wpdb->update( // phpcs:ignore WordPress.DB
			FFBooking_Install::table_bookings(),
			array( 'status' => 'cancelled' ),
			array( 'id' => (int) $id ),
			array( '%s' ),
			array( '%d' )
		);

		foreach ( self::google_event_ids( $booking ) as $event_id ) {
			FFBooking_Google::delete_event( $event_id );
		}

		if ( $notify_client ) {
			FFBooking_Mailer::send_cancellation( $booking );
		}

		return true;
	}

	/**
	 * Zaehlt bestaetigte, kuenftige Buchungen eines Termintyps.
	 *
	 * @param int $event_type_id Termintyp-ID.
	 * @return int
	 */
	public static function count_upcoming( $event_type_id ) {
		global $wpdb;

		return (int) $wpdb->get_var( // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- eigene Tabelle.
			$wpdb->prepare(
				"SELECT COUNT(*) FROM {$wpdb->prefix}ffbooking_bookings WHERE status = 'confirmed' AND event_type_id = %d AND start_utc > %s",
				(int) $event_type_id,
				ffbooking_now_utc()->format( 'Y-m-d H:i:s' )
			)
		);
	}

	/**
	 * Buchungen fuer die Adminliste.
	 *
	 * @param string $scope    upcoming, past oder cancelled.
	 * @param int    $per_page Eintraege pro Seite.
	 * @param int    $page     Seite.
	 * @return array
	 */
	public static function query( $scope = 'upcoming', $per_page = 30, $page = 1 ) {
		global $wpdb;
		$now      = ffbooking_now_utc()->format( 'Y-m-d H:i:s' );
		$per_page = max( 1, min( 200, (int) $per_page ) );
		$offset   = max( 0, ( (int) $page - 1 ) * $per_page );

		// Drei feste Abfragen statt eines zusammengesetzten WHERE: so bleibt jede komplett in prepare().
		if ( 'past' === $scope ) {
			$sql   = $wpdb->prepare( "SELECT * FROM {$wpdb->prefix}ffbooking_bookings WHERE status = 'confirmed' AND start_utc < %s ORDER BY start_utc DESC LIMIT %d OFFSET %d", $now, $per_page, $offset );
			$count = $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->prefix}ffbooking_bookings WHERE status = 'confirmed' AND start_utc < %s", $now );
		} elseif ( 'cancelled' === $scope ) {
			$sql   = $wpdb->prepare( "SELECT * FROM {$wpdb->prefix}ffbooking_bookings WHERE status = %s ORDER BY start_utc DESC LIMIT %d OFFSET %d", 'cancelled', $per_page, $offset );
			$count = $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->prefix}ffbooking_bookings WHERE status = %s", 'cancelled' );
		} else {
			$sql   = $wpdb->prepare( "SELECT * FROM {$wpdb->prefix}ffbooking_bookings WHERE status = 'confirmed' AND start_utc >= %s ORDER BY start_utc ASC LIMIT %d OFFSET %d", $now, $per_page, $offset );
			$count = $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->prefix}ffbooking_bookings WHERE status = 'confirmed' AND start_utc >= %s", $now );
		}

		$rows  = $wpdb->get_results( $sql, ARRAY_A ); // phpcs:ignore WordPress.DB -- eigene Tabelle, Abfrage oben mit prepare() gebaut.
		$total = (int) $wpdb->get_var( $count ); // phpcs:ignore WordPress.DB -- eigene Tabelle, Abfrage oben mit prepare() gebaut.

		return array(
			'rows'  => (array) $rows,
			'total' => $total,
		);
	}
}
