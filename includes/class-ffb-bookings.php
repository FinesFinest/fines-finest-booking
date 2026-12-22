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
	 * Zustaende einer Buchung (Spalte status). Bis 1.9 gab es nur confirmed und cancelled.
	 *
	 * pending: offene Anfrage. declined: Anfrage abgelehnt. expired: Anfrage verfallen, niemand hat geantwortet.
	 * withdrawn: Anfrage von der Person zurueckgezogen. cancelled gibt es nur fuer Termine, die bestaetigt waren.
	 */
	const STATUS_CONFIRMED = 'confirmed';
	const STATUS_CANCELLED = 'cancelled';
	const STATUS_PENDING   = 'pending';
	const STATUS_DECLINED  = 'declined';
	const STATUS_EXPIRED   = 'expired';
	const STATUS_WITHDRAWN = 'withdrawn';

	/**
	 * Zustaende, die eine Zeit nur auf Frist blockieren: solange hold_until in der Zukunft liegt.
	 *
	 * Das ist die eine Stelle fuer blockierende Zustaende. Zusammen mit confirmed (blockiert immer) lesen sie
	 * alle Abfragen und blocks() von hier. Fuer das Bezahlen (BP-77) kommt hier pending_payment dazu.
	 */
	const HELD_STATES = array( self::STATUS_PENDING );

	/**
	 * Zustaende, in denen eine Buchung beendet ist. Der Reiter "Abgesagt" zeigt sie alle.
	 */
	const ENDED_STATES = array( self::STATUS_CANCELLED, self::STATUS_DECLINED, self::STATUS_EXPIRED, self::STATUS_WITHDRAWN );

	/**
	 * So viele offene Anfragen darf eine Mailadresse gleichzeitig haben.
	 */
	const MAX_OPEN_REQUESTS = 3;

	/**
	 * Ist die Buchung ein bestaetigter Termin?
	 *
	 * @param array $booking Buchung.
	 * @return bool
	 */
	public static function is_confirmed( $booking ) {
		return isset( $booking['status'] ) && self::STATUS_CONFIRMED === $booking['status'];
	}

	/**
	 * Blockiert die Buchung ihre Zeit? Bestaetigt immer, eine Anfrage nur bis hold_until.
	 *
	 * Rechnet wie die Abfragen in in_range(), create(), reschedule() und count_upcoming(). Die Zeit wird damit
	 * puenktlich frei, auch wenn der Cron die Anfrage noch nicht auf expired gesetzt hat.
	 *
	 * @param array    $booking Buchung mit status und hold_until.
	 * @param int|null $now     Jetzt als Zeitstempel, nur fuer Tests.
	 * @return bool
	 */
	public static function blocks( $booking, $now = null ) {
		if ( self::is_confirmed( $booking ) ) {
			return true;
		}
		if ( ! isset( $booking['status'] ) || ! in_array( $booking['status'], self::HELD_STATES, true ) || empty( $booking['hold_until'] ) ) {
			return false;
		}
		$now = null === $now ? ffbooking_now_utc()->getTimestamp() : (int) $now;

		return strtotime( $booking['hold_until'] . ' UTC' ) > $now;
	}

	/**
	 * Zustand, der jetzt gilt: Eine offene Anfrage nach Ablauf der Frist zaehlt als verfallen, auch wenn der
	 * Cron sie noch nicht umgestellt hat. Fuer jede Anzeige und jede Entscheidung diese Funktion nehmen.
	 *
	 * @param array    $booking Buchung mit status und hold_until.
	 * @param int|null $now     Jetzt als Zeitstempel, nur fuer Tests.
	 * @return string Eine der STATUS_-Konstanten.
	 */
	public static function current_state( $booking, $now = null ) {
		$status = isset( $booking['status'] ) ? (string) $booking['status'] : '';

		return self::STATUS_PENDING === $status && ! self::blocks( $booking, $now ) ? self::STATUS_EXPIRED : $status;
	}

	/**
	 * Zustand als Wort, etwa fuer die Buchungsliste und die Datenauskunft.
	 *
	 * @param string $status Eine der STATUS_-Konstanten.
	 * @return string Unbekanntes kommt unveraendert zurueck.
	 */
	public static function status_label( $status ) {
		$labels = array(
			self::STATUS_CONFIRMED => __( 'Confirmed', 'fines-finest-booking' ),
			self::STATUS_CANCELLED => __( 'Cancelled', 'fines-finest-booking' ),
			self::STATUS_PENDING   => __( 'Open request', 'fines-finest-booking' ),
			self::STATUS_DECLINED  => __( 'Request declined', 'fines-finest-booking' ),
			self::STATUS_EXPIRED   => __( 'Request expired', 'fines-finest-booking' ),
			self::STATUS_WITHDRAWN => __( 'Request withdrawn', 'fines-finest-booking' ),
		);

		return isset( $labels[ $status ] ) ? $labels[ $status ] : (string) $status;
	}

	/**
	 * Zaehlt die offenen Anfragen einer Mailadresse. Gross- und Kleinschreibung zaehlt nicht.
	 *
	 * @param string $email Mailadresse.
	 * @return int
	 */
	public static function count_open_requests( $email ) {
		global $wpdb;

		return (int) $wpdb->get_var( // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- eigene Tabelle.
			$wpdb->prepare(
				"SELECT COUNT(*) FROM {$wpdb->prefix}ffbooking_bookings WHERE status = 'pending' AND hold_until > %s AND LOWER(email) = %s",
				ffbooking_now_utc()->format( 'Y-m-d H:i:s' ),
				mb_strtolower( trim( (string) $email ) )
			)
		);
	}

	/**
	 * Zaehlt alle offenen Anfragen, etwa fuer die Zahl am Menuepunkt.
	 *
	 * @return int
	 */
	public static function count_pending() {
		global $wpdb;

		return (int) $wpdb->get_var( // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- eigene Tabelle.
			$wpdb->prepare(
				"SELECT COUNT(*) FROM {$wpdb->prefix}ffbooking_bookings WHERE status = 'pending' AND hold_until > %s",
				ffbooking_now_utc()->format( 'Y-m-d H:i:s' )
			)
		);
	}

	/**
	 * HELD_STATES als Liste fuer FIND_IN_SET() in den Abfragen.
	 *
	 * @return string
	 */
	protected static function held_list() {
		return implode( ',', self::HELD_STATES );
	}

	/**
	 * IDs der offenen Anfragen, die mit der naechsten Frist zuerst.
	 *
	 * @param int $limit Hoechstens so viele.
	 * @return int[]
	 */
	public static function open_request_ids( $limit ) {
		global $wpdb;

		$ids = $wpdb->get_col( // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- eigene Tabelle.
			$wpdb->prepare(
				"SELECT id FROM {$wpdb->prefix}ffbooking_bookings WHERE status = 'pending' AND hold_until > %s ORDER BY hold_until ASC LIMIT %d",
				ffbooking_now_utc()->format( 'Y-m-d H:i:s' ),
				max( 1, (int) $limit )
			)
		);

		return array_map( 'intval', (array) $ids );
	}

	/**
	 * So viele Stunden vor dem Termin endet die Frist einer Anfrage spaetestens. Die Person soll nicht erst zum
	 * Beginn erfahren, ob der Termin stattfindet.
	 */
	const HOLD_MARGIN_HOURS = 12;

	/**
	 * Kuerzeste Frist in Sekunden. Was darunter laege, laeuft bis zum Terminbeginn.
	 */
	const MIN_HOLD = 15 * MINUTE_IN_SECONDS;

	/**
	 * Bis wann blockiert eine neue Anfrage ihre Zeit?
	 *
	 * Frist des Termintyps, spaetestens 12 Stunden vor dem Termin. Ist der Termin weniger als doppelt so weit weg,
	 * endet sie nach der Haelfte der Zeit bis zum Beginn. So wird die Frist mit naeherem Termin gleichmaessig
	 * kuerzer, ohne Sprung auf wenige Minuten kurz vor der Grenze. Das Ergebnis liegt auf einer vollen Stunde der
	 * Website, abgerundet, solange dabei mindestens die halbe Frist und 15 Minuten bleiben.
	 *
	 * @param array             $event Termintyp mit hold_hours.
	 * @param DateTimeInterface $start Start (UTC).
	 * @return string UTC, Y-m-d H:i:s.
	 */
	public static function hold_until( $event, $start ) {
		$now   = ffbooking_now_utc()->getTimestamp();
		$begin = $start->getTimestamp();
		$hours = FFBooking_Event_Types::clamp_hold_hours( isset( $event['hold_hours'] ) ? $event['hold_hours'] : 0 );

		/**
		 * So viele Stunden vor dem Termin endet die Frist einer Anfrage spaetestens.
		 *
		 * @param int   $margin Ab Werk 12. 0 heisst: spaetestens zum Terminbeginn.
		 * @param array $event  Termintyp.
		 */
		$margin = max( 0, (int) apply_filters( 'ffbooking_hold_margin_hours', self::HOLD_MARGIN_HOURS, $event ) );
		$latest = max( $begin - $margin * HOUR_IN_SECONDS, $now + intdiv( $begin - $now, 2 ) );
		$until  = min( $now + $hours * HOUR_IN_SECONDS, $latest );

		// Volle Stunde nach der Uhr der Website. Gerechnet wird mit Zeitstempeln und dem Abstand zu UTC an genau
		// diesem Punkt, damit die Umstellung der Uhr nichts verschiebt.
		$offset = ffbooking_timezone()->getOffset( new DateTimeImmutable( '@' . $until ) );
		$full   = $until - ( ( $until + $offset ) % HOUR_IN_SECONDS );
		if ( $full - $now >= max( self::MIN_HOLD, intdiv( $until - $now, 2 ) ) ) {
			$until = $full;
		}
		if ( $until - $now < self::MIN_HOLD ) {
			$until = $begin;
		}

		return gmdate( 'Y-m-d H:i:s', $until );
	}

	/**
	 * Buchungen in einem Zeitraum, die ihre Zeit blockieren: bestaetigte und offene Anfragen vor Ablauf der Frist.
	 *
	 * @param DateTimeInterface $from          Start (UTC).
	 * @param DateTimeInterface $to            Ende (UTC).
	 * @param int               $event_type_id Nur dieser Termintyp; 0 fuer alle.
	 * @return array
	 */
	public static function in_range( $from, $to, $event_type_id = 0 ) {
		global $wpdb;
		$now = ffbooking_now_utc()->format( 'Y-m-d H:i:s' );

		if ( $event_type_id > 0 ) {
			$rows = $wpdb->get_results( // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- eigene Tabelle.
				$wpdb->prepare(
					"SELECT * FROM {$wpdb->prefix}ffbooking_bookings WHERE ( status = 'confirmed' AND event_type_id = %d AND end_utc > %s AND start_utc < %s ) OR ( FIND_IN_SET( status, %s ) AND hold_until > %s AND event_type_id = %d AND end_utc > %s AND start_utc < %s ) ORDER BY start_utc ASC",
					(int) $event_type_id,
					$from->format( 'Y-m-d H:i:s' ),
					$to->format( 'Y-m-d H:i:s' ),
					self::held_list(),
					$now,
					(int) $event_type_id,
					$from->format( 'Y-m-d H:i:s' ),
					$to->format( 'Y-m-d H:i:s' )
				),
				ARRAY_A
			);
		} else {
			$rows = $wpdb->get_results( // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- eigene Tabelle.
				$wpdb->prepare(
					"SELECT * FROM {$wpdb->prefix}ffbooking_bookings WHERE ( status = 'confirmed' OR ( FIND_IN_SET( status, %s ) AND hold_until > %s ) ) AND end_utc > %s AND start_utc < %s ORDER BY start_utc ASC",
					self::held_list(),
					$now,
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
	 * @param array             $data  Formulardaten: name, email, phone, source, answers. consent nur dann wahr,
	 *                                 wenn die Person zugestimmt hat, sonst bleibt consent_at leer.
	 * @param array             $args  status: confirmed (ab Werk) oder ein Zustand aus HELD_STATES.
	 *                                 skip_limits: Puffer und Tageslimit uebergehen (eigener Eintrag im Backend).
	 *                                 Eine Ueberschneidung mit einer anderen Buchung geht nie.
	 *                                 created_by: Benutzer-ID bei einem Eintrag im Backend, 0 fuer online.
	 *                                 brevo_off: wahr bei einem eigenen Eintrag ohne den Haken fuer Brevo. Dann geht
	 *                                 zum Kontakt nie etwas an Brevo.
	 * @return int|WP_Error
	 */
	public static function create( $event, $start, $data, $args = array() ) {
		global $wpdb;
		$table = FFBooking_Install::table_bookings();
		$args  = array_merge(
			array(
				'status'      => self::STATUS_CONFIRMED,
				'skip_limits' => false,
				'created_by'  => 0,
				'brevo_off'   => false,
			),
			$args
		);
		$held  = in_array( $args['status'], self::HELD_STATES, true );

		if ( ! $held && self::STATUS_CONFIRMED !== $args['status'] ) {
			// Als abgesagt oder abgelehnt faengt keine Buchung an.
			return new WP_Error( 'ffbooking_db', __( 'The booking could not be saved.', 'fines-finest-booking' ) );
		}

		$lock = self::acquire_lock();
		if ( is_wp_error( $lock ) ) {
			return $lock;
		}

		// Eine Person soll nicht den ganzen Kalender mit Anfragen blockieren. Unter der Sperre, damit gleichzeitige
		// Anfragen nicht beide durchkommen.
		if ( self::STATUS_PENDING === $args['status'] && self::count_open_requests( $data['email'] ) >= self::MAX_OPEN_REQUESTS ) {
			self::release_lock();
			return new WP_Error( 'ffbooking_too_many_requests', __( 'You already have several open requests. Please wait for an answer or withdraw one of them first.', 'fines-finest-booking' ) );
		}

		$end = $start->modify( '+' . (int) $event['duration'] . ' minutes' );

		$conflict = (int) $wpdb->get_var( // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- eigene Tabelle, unter der Buchungssperre.
			$wpdb->prepare(
				"SELECT COUNT(*) FROM {$wpdb->prefix}ffbooking_bookings WHERE ( status = 'confirmed' OR ( FIND_IN_SET( status, %s ) AND hold_until > %s ) ) AND start_utc < %s AND end_utc > %s",
				self::held_list(),
				ffbooking_now_utc()->format( 'Y-m-d H:i:s' ),
				$end->format( 'Y-m-d H:i:s' ),
				$start->format( 'Y-m-d H:i:s' )
			)
		);

		// Erst die reine Ueberschneidung, dann der Abstand samt Puffer beider Seiten.
		if ( $conflict > 0 || ( ! $args['skip_limits'] && FFBooking_Availability::conflicts_with_bookings( $event, $start, $end ) ) ) {
			self::release_lock();
			return new WP_Error( 'ffbooking_taken', __( 'This slot has just been taken. Please pick another one.', 'fines-finest-booking' ) );
		}

		// Das Tageslimit noch einmal unter der Sperre: Zwei gleichzeitige Buchungen auf verschiedene Zeiten
		// desselben Tages bestehen sonst beide die Pruefung davor.
		if ( ! $args['skip_limits'] && self::daily_limit_reached( $event, $start ) ) {
			self::release_lock();
			return new WP_Error( 'ffbooking_slot_gone', __( 'This slot is no longer available. Please pick another one.', 'fines-finest-booking' ) );
		}

		$token          = bin2hex( random_bytes( 24 ) );
		$operator_token = bin2hex( random_bytes( 24 ) );

		// Erinnerung: Zeitpunkt nach dem Termintyp. Wer kurzfristig bucht, hat die Bestaetigung gerade
		// erst bekommen und braucht keine Erinnerung mehr (Zustand aus, siehe FFBooking_Cron::initial_fields()).
		$reminder = FFBooking_Cron::initial_fields( $event, $start, ffbooking_now_utc()->getTimestamp() );
		if ( $held ) {
			// Eine Anfrage bekommt keine Erinnerung. confirm_pending() rechnet sie bei der Bestaetigung aus.
			$reminder['reminder_state'] = FFBooking_Cron::STATE_OFF;
		}
		$created_at = current_time( 'mysql', true );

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
				'status'         => $args['status'],
				'token'          => $token,
				'source'         => isset( $data['source'] ) ? $data['source'] : '',
				'consent_at'     => empty( $data['consent'] ) ? null : $created_at,
				// Altes Feld, weiter gepflegt, falls jemand auf 1.8 zurueckgeht.
				'reminder_sent'  => FFBooking_Cron::STATE_OPEN === $reminder['reminder_state'] ? 0 : 1,
				'reminder_at'    => $reminder['reminder_at'],
				'reminder_state' => $reminder['reminder_state'],
				'operator_token' => $operator_token,
				'created_at'     => $created_at,
				'hold_until'     => $held ? self::hold_until( $event, $start ) : null,
				'confirmed_at'   => $held ? null : $created_at,
				'created_by'     => max( 0, (int) $args['created_by'] ),
				'brevo_off'      => empty( $args['brevo_off'] ) ? 0 : 1,
			),
			array( '%d', '%s', '%s', '%s', '%s', '%s', '%s', '%s', '%s', '%s', '%s', '%d', '%s', '%s', '%s', '%s', '%s', '%s', '%d', '%d' )
		);

		self::release_lock();

		if ( ! $inserted ) {
			return new WP_Error( 'ffbooking_db', __( 'The booking could not be saved.', 'fines-finest-booking' ) );
		}

		// Die ID vor dem Verlauf merken, sein Eintrag setzt insert_id neu.
		$id         = (int) $wpdb->insert_id;
		$event_code = $held ? FFBooking_History::REQUESTED : ( (int) $args['created_by'] > 0 ? FFBooking_History::ADDED : FFBooking_History::BOOKED );
		FFBooking_History::record( $id, $event_code, FFBooking_History::ADDED === $event_code ? FFBooking_History::ACTOR_OPERATOR : FFBooking_History::ACTOR_PERSON );

		return $id;
	}

	/**
	 * Macht aus einer offenen Anfrage einen bestaetigten Termin.
	 *
	 * Aendert nur eine Zeile, die noch pending und nicht abgelaufen ist. Bei zwei Klicks gewinnt der erste, der
	 * zweite bekommt einen Fehler. Rechnet die Erinnerung ab jetzt aus. Google, Mails und Brevo erledigt danach
	 * complete(), und nur, wenn hier die Buchung zurueckkommt:
	 *
	 *     $booking = FFBooking_Bookings::confirm_pending( $id );
	 *     if ( ! is_wp_error( $booking ) ) { FFBooking_Bookings::complete( $booking, $event ); }
	 *
	 * @param int $id Buchungs-ID.
	 * @return array|WP_Error Buchung nach der Bestaetigung. Fehler ohne Text, nur mit Code (dazu status in den
	 *                        Daten, wenn es die Buchung gibt): ffbooking_not_found, ffbooking_not_pending (schon
	 *                        entschieden), ffbooking_expired (Frist vorbei), ffbooking_taken (eine andere Buchung im
	 *                        Plugin liegt auf der Zeit), ffbooking_unknown_event, ffbooking_db.
	 *                        ffbooking_locked kommt mit Text aus der Sperre.
	 */
	public static function confirm_pending( $id ) {
		global $wpdb;

		$lock = self::acquire_lock();
		if ( is_wp_error( $lock ) ) {
			return $lock;
		}

		try {
			$booking = self::get( $id );
			if ( ! $booking ) {
				return new WP_Error( 'ffbooking_not_found' );
			}
			$state = array( 'status' => (string) $booking['status'] );
			if ( self::STATUS_PENDING !== $booking['status'] ) {
				return new WP_Error( 'ffbooking_not_pending', '', $state );
			}
			if ( ! self::blocks( $booking ) ) {
				return new WP_Error( 'ffbooking_expired', '', $state );
			}
			$event = FFBooking_Event_Types::get( (int) $booking['event_type_id'] );
			if ( ! $event ) {
				return new WP_Error( 'ffbooking_unknown_event', '', $state );
			}

			$now = ffbooking_now_utc();

			// Die Anfrage hat ihre Zeit blockiert. Eine andere Buchung kann trotzdem darauf liegen, etwa wenn
			// zwischendurch Version 1.9 lief, die Anfragen nicht kennt.
			if ( self::overlaps_other( $booking ) ) {
				return new WP_Error( 'ffbooking_taken', '', $state );
			}

			$start    = new DateTimeImmutable( $booking['start_utc'], new DateTimeZone( 'UTC' ) );
			$reminder = FFBooking_Cron::initial_fields( $event, $start, $now->getTimestamp() );

			// Zustand und Frist stehen noch einmal in der Bedingung: Kennt die Datenbank keine Sperren, entscheidet sie.
			$changed = $wpdb->query( // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- eigene Tabelle, unter der Buchungssperre.
				$wpdb->prepare(
					"UPDATE {$wpdb->prefix}ffbooking_bookings SET status = 'confirmed', confirmed_at = %s, reminder_at = %s, reminder_state = %s, reminder_sent = %d WHERE id = %d AND status = 'pending' AND hold_until > %s",
					$now->format( 'Y-m-d H:i:s' ),
					$reminder['reminder_at'],
					$reminder['reminder_state'],
					FFBooking_Cron::STATE_OPEN === $reminder['reminder_state'] ? 0 : 1,
					(int) $id,
					$now->format( 'Y-m-d H:i:s' )
				)
			);
			if ( false === $changed ) {
				return new WP_Error( 'ffbooking_db', '', $state );
			}

			$fresh = self::get( $id );
			if ( 1 !== (int) $changed || ! $fresh ) {
				// Ohne Sperre war ein anderer Aufruf schneller.
				return new WP_Error( 'ffbooking_not_pending', '', $fresh ? array( 'status' => (string) $fresh['status'] ) : $state );
			}

			// Bestaetigen kann nur die Betreiber*in.
			FFBooking_History::record( (int) $id, FFBooking_History::CONFIRMED, FFBooking_History::ACTOR_OPERATOR );

			return $fresh;
		} finally {
			self::release_lock();
		}
	}

	/**
	 * Liegt eine andere Buchung, die ihre Zeit blockiert, auf der Zeit dieser Buchung? Ohne Puffer.
	 *
	 * @param array $booking Buchung mit id, start_utc und end_utc.
	 * @return bool
	 */
	public static function overlaps_other( $booking ) {
		global $wpdb;

		return (int) $wpdb->get_var( // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- eigene Tabelle.
			$wpdb->prepare(
				"SELECT COUNT(*) FROM {$wpdb->prefix}ffbooking_bookings WHERE ( status = 'confirmed' OR ( FIND_IN_SET( status, %s ) AND hold_until > %s ) ) AND id <> %d AND start_utc < %s AND end_utc > %s",
				self::held_list(),
				ffbooking_now_utc()->format( 'Y-m-d H:i:s' ),
				(int) $booking['id'],
				$booking['end_utc'],
				$booking['start_utc']
			)
		) > 0;
	}

	/**
	 * Beendet eine offene Anfrage: abgelehnt, verfallen oder zurueckgezogen.
	 *
	 * Aendert nur eine Zeile, die noch pending ist. Ablehnen und Zurueckziehen gehen nur vor Ablauf der Frist,
	 * Verfallen nur danach. Bei gleichzeitigen Aufrufen gewinnt genau einer, die anderen bekommen einen Fehler.
	 * Mails verschickt FFBooking_Requests, nie diese Funktion.
	 *
	 * @param int    $id      Buchungs-ID.
	 * @param string $status  declined, expired oder withdrawn.
	 * @param string $message Nachricht der Betreiber*in zur Ablehnung, sonst leer. Steht danach in cancel_message.
	 * @return array|WP_Error Buchung nach der Aenderung. Fehlercodes wie bei confirm_pending(), dazu
	 *                        ffbooking_not_due (verfallen lassen vor Ablauf der Frist).
	 */
	public static function end_pending( $id, $status, $message = '' ) {
		global $wpdb;

		$codes = array(
			self::STATUS_DECLINED  => array( FFBooking_History::DECLINED, FFBooking_History::ACTOR_OPERATOR ),
			self::STATUS_EXPIRED   => array( FFBooking_History::EXPIRED, FFBooking_History::ACTOR_PLUGIN ),
			self::STATUS_WITHDRAWN => array( FFBooking_History::WITHDRAWN, FFBooking_History::ACTOR_PERSON ),
		);
		if ( ! isset( $codes[ $status ] ) ) {
			return new WP_Error( 'ffbooking_db' );
		}
		$message = self::STATUS_DECLINED === $status ? self::clean_message( $message ) : '';

		$lock = self::acquire_lock();
		if ( is_wp_error( $lock ) ) {
			return $lock;
		}

		try {
			$booking = self::get( $id );
			if ( ! $booking ) {
				return new WP_Error( 'ffbooking_not_found' );
			}
			$state = array( 'status' => (string) $booking['status'] );
			if ( self::STATUS_PENDING !== $booking['status'] ) {
				return new WP_Error( 'ffbooking_not_pending', '', $state );
			}

			$open = self::blocks( $booking );
			if ( self::STATUS_EXPIRED === $status && $open ) {
				return new WP_Error( 'ffbooking_not_due', '', $state );
			}
			if ( self::STATUS_EXPIRED !== $status && ! $open ) {
				return new WP_Error( 'ffbooking_expired', '', $state );
			}

			// Der Zustand steht noch einmal in der Bedingung: Kennt die Datenbank keine Sperren, entscheidet sie.
			$changed = $wpdb->query( // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- eigene Tabelle, unter der Buchungssperre.
				$wpdb->prepare(
					"UPDATE {$wpdb->prefix}ffbooking_bookings SET status = %s, cancel_message = %s WHERE id = %d AND status = 'pending'",
					$status,
					$message,
					(int) $id
				)
			);
			if ( false === $changed ) {
				return new WP_Error( 'ffbooking_db', '', $state );
			}

			$fresh = self::get( $id );
			if ( 1 !== (int) $changed || ! $fresh ) {
				// Ohne Sperre war ein anderer Aufruf schneller.
				return new WP_Error( 'ffbooking_not_pending', '', $fresh ? array( 'status' => (string) $fresh['status'] ) : $state );
			}

			FFBooking_History::record( (int) $id, $codes[ $status ][0], $codes[ $status ][1] );

			return $fresh;
		} finally {
			self::release_lock();
		}
	}

	/**
	 * Offene Anfragen, deren Frist vorbei ist, die aelteste zuerst.
	 *
	 * @param int $limit Hoechstens so viele.
	 * @return array IDs.
	 */
	public static function due_requests( $limit ) {
		global $wpdb;

		$ids = $wpdb->get_col( // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- eigene Tabelle.
			$wpdb->prepare(
				"SELECT id FROM {$wpdb->prefix}ffbooking_bookings WHERE status = 'pending' AND ( hold_until IS NULL OR hold_until <= %s ) ORDER BY hold_until ASC LIMIT %d",
				ffbooking_now_utc()->format( 'Y-m-d H:i:s' ),
				max( 1, (int) $limit )
			)
		);

		return array_map( 'intval', (array) $ids );
	}

	/**
	 * Alles, was nach der Bestaetigung eines Termins passiert: Google-Eintrag mit Meet-Link, Mails,
	 * Brevo-Kontakt, dann die Aktionen ffbooking_booking_ready und ffbooking_booking_created.
	 *
	 * Gemeinsam fuer Online-Buchung, bestaetigte Anfrage und eigenen Eintrag im Backend. Je Termin genau einmal
	 * aufrufen, direkt nach create() mit Zustand confirmed oder nach confirm_pending(). Scheitert Google, eine
	 * Mail oder Brevo, bleibt der Termin gueltig, der Grund steht im Log.
	 *
	 * @param array $booking Bestaetigte Buchung als Datenbankzeile.
	 * @param array $event   Termintyp.
	 * @param array $args    mail_client: Bestaetigung an die Person (ab Werk ja).
	 *                       mail_operator: Meldung "Neue Buchung" (ab Werk ja).
	 *                       brevo_contact: Kontakt in Brevo anlegen (ab Werk ja). Nie, wenn an der Buchung
	 *                       brevo_off steht.
	 * @return array Buchungsdaten, wie sie Google, Mails und Brevo bekommen, mit meet_url. Leer, wenn die Buchung
	 *               nicht bestaetigt ist, dann passiert nichts.
	 */
	public static function complete( $booking, $event, $args = array() ) {
		if ( ! self::is_confirmed( $booking ) ) {
			return array();
		}
		$args = array_merge(
			array(
				'mail_client'   => true,
				'mail_operator' => true,
				'brevo_contact' => true,
			),
			$args
		);

		$booking_id = (int) $booking['id'];
		$data       = self::payload( $booking );
		// Nur diese Felder, in dieser Form: So bekommt sie ffbooking_booking_created seit 1.x.
		$payload = array(
			'id'               => $booking_id,
			'name'             => $data['name'],
			'email'            => $data['email'],
			'phone'            => $data['phone'],
			'source'           => $data['source'],
			'answers'          => $data['answers'],
			'token'            => $data['token'],
			'operator_token'   => isset( $data['operator_token'] ) ? $data['operator_token'] : '',
			'event_type_id'    => $data['event_type_id'],
			'start_utc'        => $data['start_utc'],
			'end_utc'          => $data['end_utc'],
			'start_local'      => $data['start_local'],
			'end_local'        => $data['end_local'],
			'start_local_date' => $data['start_local_date'],
			'meet_url'         => '',
		);

		$google_error = '';
		if ( FFBooking_Google::is_connected() ) {
			$google = FFBooking_Google::create_event( $payload, $event );
			if ( is_wp_error( $google ) ) {
				$google_error = $google->get_error_message();
				FFBooking_History::record( $booking_id, FFBooking_History::GOOGLE_FAILED, FFBooking_History::ACTOR_PLUGIN, array( 'op' => 'create' ) );
			} else {
				$payload['meet_url'] = $google['meet_url'];

				// Sperrzeiten nur, wenn der Termin selbst im Kalender steht. Scheitert eine, bleibt die Buchung gueltig.
				$buffers = ! empty( $event['calendar_buffers'] )
					? FFBooking_Google::create_buffer_events( $payload, $event )
					: array(
						'before_id' => '',
						'after_id'  => '',
					);

				self::set_google( $booking_id, $google['id'], $google['meet_url'], $buffers['before_id'], $buffers['after_id'], isset( $google['calendar_id'] ) ? (string) $google['calendar_id'] : null );
				// Die Bestaetigung laesst bei Gmail-Adressen den Google-Link weg, wenn der Termin im Google Kalender steht.
				$payload['google_event_id'] = (string) $google['id'];
			}
		}

		FFBooking_Rest::send_booking_mails( $payload, $event, (bool) $args['mail_client'], (bool) $args['mail_operator'] );

		if ( $args['brevo_contact'] && FFBooking_Brevo::wants_contact( $booking ) && FFBooking_Brevo::is_configured() ) {
			FFBooking_Brevo::upsert_contact( $payload, $event );
		}

		self::announce_created( $booking_id, $event );

		if ( $google_error ) {
			FFBooking_Google::log(
				sprintf(
					/* translators: 1: booking ID, 2: error message from Google */
					__( 'Booking #%1$d saved without a calendar entry: %2$s', 'fines-finest-booking' ),
					$booking_id,
					$google_error
				)
			);
		}

		/**
		 * Nach erfolgreicher Buchung, mit den Buchungsdaten wie seit 1.x. Wer die Datenbankzeile braucht,
		 * nimmt ffbooking_booking_ready.
		 *
		 * @param array $payload Buchungsdaten.
		 * @param array $event   Termintyp.
		 */
		do_action( 'ffbooking_booking_created', $payload, $event );

		return $payload;
	}

	/**
	 * Ist das Tageslimit des Termintyps am Tag dieses Starts schon erreicht?
	 *
	 * Zaehlt wie FFBooking_Availability::count_per_day(): blockierende Buchungen dieses Termintyps, nach dem
	 * Kalendertag ihres Starts in der Zeitzone der Website. Gedacht fuer den Aufruf unter der Buchungssperre.
	 *
	 * @param array             $event     Termintyp mit id und daily_limit.
	 * @param DateTimeImmutable $start     Start (UTC).
	 * @param int               $ignore_id Buchung, die nicht zaehlt (Verschieben), 0 fuer keine.
	 * @return bool
	 */
	public static function daily_limit_reached( $event, $start, $ignore_id = 0 ) {
		$limit = isset( $event['daily_limit'] ) ? (int) $event['daily_limit'] : 0;
		if ( $limit <= 0 ) {
			return false;
		}

		$utc   = new DateTimeZone( 'UTC' );
		$day   = $start->setTimezone( ffbooking_timezone() )->setTime( 0, 0, 0 );
		$next  = $day->modify( '+1 day' );
		$count = 0;

		foreach ( self::in_range( $day->setTimezone( $utc ), $next->setTimezone( $utc ), (int) $event['id'] ) as $row ) {
			if ( $ignore_id > 0 && (int) $row['id'] === (int) $ignore_id ) {
				continue;
			}
			// in_range() liefert auch Buchungen, die am Vortag begonnen haben und in den Tag hineinreichen.
			$begin = strtotime( $row['start_utc'] . ' UTC' );
			if ( $begin >= $day->getTimestamp() && $begin < $next->getTimestamp() ) {
				++$count;
			}
		}

		return $count >= $limit;
	}

	/**
	 * Meldet eine fertige Buchung: nach Google-Termin und Mails, mit allen Angaben aus der Datenbank.
	 *
	 * Loest die Aktion ffbooking_booking_ready aus. Darauf hoert das Brevo-Paket, um die Erinnerung
	 * einzuplanen. Absichtlich nicht in create(): Dort fehlen Meet-Link und Google-IDs noch.
	 * Die aeltere Aktion ffbooking_booking_created (seit 1.x, mit den Buchungsdaten als $payload) feuert
	 * weiter einmal je Buchung aus complete(). Bis zur Pruefung von 1.9.0 trugen beide denselben Namen.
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
		 * Eine Buchung ist angelegt, Google-Termin und Mails sind erledigt. Mit der Datenbankzeile.
		 *
		 * @param array      $booking Buchung als Datenbankzeile (answers als JSON-Text).
		 * @param array|null $event   Termintyp.
		 */
		do_action( 'ffbooking_booking_ready', $booking, $event );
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

		// reminder_sent (Feld von 1.8) folgt dem Zustand: offen 0, sonst 1.
		$fields  = array(
			'reminder_state' => (string) $state,
			'reminder_sent'  => FFBooking_Cron::STATE_OPEN === $state ? 0 : 1,
		);
		$formats = array( '%s', '%d' );
		if ( null !== $brevo_reminder_id ) {
			$fields['brevo_reminder_id'] = (string) $brevo_reminder_id;
			$formats[]                   = '%s';
		}

		return false !== $wpdb->update( FFBooking_Install::table_bookings(), $fields, array( 'id' => (int) $id ), $formats, array( '%d' ) ); // phpcs:ignore WordPress.DB
	}

	/**
	 * Schreibt die Kennung einer eben bei Brevo eingeplanten Erinnerung an die Buchung, aber nur, wenn sich
	 * seit dem Beanspruchen nichts geaendert hat: Buchung bestaetigt, Zustand "eingeplant", Zeitpunkt wie geplant.
	 *
	 * Die Anfrage an Brevo dauert. Sagt die Endkund*in in dieser Zeit ab oder verschiebt, darf die Kennung
	 * den neuen Stand nicht ueberschreiben. Wer hier false bekommt, loescht die Einplanung bei Brevo wieder.
	 *
	 * @param int    $id                Buchungs-ID.
	 * @param string $reminder_at       Geplanter Zeitpunkt (UTC, Y-m-d H:i:s).
	 * @param string $brevo_reminder_id messageId oder batchId von Brevo.
	 * @return bool Ob die Kennung gespeichert wurde.
	 */
	public static function confirm_scheduled( $id, $reminder_at, $brevo_reminder_id ) {
		global $wpdb;

		$changed = $wpdb->update( // phpcs:ignore WordPress.DB
			FFBooking_Install::table_bookings(),
			array(
				'reminder_state'    => FFBooking_Cron::STATE_SCHEDULED,
				'reminder_sent'     => 1,
				'brevo_reminder_id' => (string) $brevo_reminder_id,
			),
			array(
				'id'             => (int) $id,
				'status'         => 'confirmed',
				'reminder_state' => FFBooking_Cron::STATE_SCHEDULED,
				'reminder_at'    => (string) $reminder_at,
			),
			array( '%s', '%d', '%s' ),
			array( '%d', '%s', '%s', '%s' )
		);

		return 1 === (int) $changed;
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
	 * @param string      $after_id    Google-Event-ID der Sperrzeit nach dem Termin, leer ohne.
	 * @param string|null $calendar_id Kalender, in dem die Eintraege stehen. Null laesst die Spalte, wie sie ist.
	 */
	public static function set_google( $id, $event_id, $meet_url, $before_id = '', $after_id = '', $calendar_id = null ) {
		global $wpdb;

		$fields  = array(
			'google_event_id'  => (string) $event_id,
			'meet_url'         => esc_url_raw( (string) $meet_url ),
			'google_before_id' => (string) $before_id,
			'google_after_id'  => (string) $after_id,
		);
		$formats = array( '%s', '%s', '%s', '%s' );
		if ( null !== $calendar_id ) {
			// Der Kalender steht an der Buchung: Wechselt spaeter der Zielkalender, finden Absage und
			// Verschieben die Eintraege weiter dort, wo sie angelegt wurden.
			$fields['google_calendar_id'] = (string) $calendar_id;
			$formats[]                    = '%s';
		}

		$wpdb->update( // phpcs:ignore WordPress.DB
			FFBooking_Install::table_bookings(),
			$fields,
			array( 'id' => (int) $id ),
			$formats,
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
	 * Erhoeht vor der Mail den SEQUENCE-Zaehler, damit Kalenderprogramme die Absage annehmen, und
	 * loest danach ffbooking_booking_cancelled aus. Sagt die Betreiber*in ab, geht an sie keine Mail.
	 *
	 * @param int    $id            Buchungs-ID.
	 * @param bool   $notify_client Kund*in benachrichtigen.
	 * @param string $by            client (Endkund*in) oder operator (Betreiber*in).
	 * @param string $message       Nachricht der Betreiber*in an die Endkund*in, leer ohne.
	 * @return bool
	 */
	public static function cancel( $id, $notify_client = true, $by = 'client', $message = '' ) {
		global $wpdb;

		$booking = self::get( $id );
		if ( ! $booking || 'cancelled' === $booking['status'] ) {
			return false;
		}

		$by      = 'operator' === $by ? 'operator' : 'client';
		$message = 'operator' === $by ? self::clean_message( $message ) : '';

		// Nur eine bestaetigte Buchung wird abgesagt. So schickt ein doppelter Klick keine zweite Mail.
		$changed = $wpdb->update( // phpcs:ignore WordPress.DB
			FFBooking_Install::table_bookings(),
			array(
				'status'         => 'cancelled',
				'cancelled_by'   => $by,
				'cancel_message' => $message,
			),
			array(
				'id'     => (int) $id,
				'status' => 'confirmed',
			),
			array( '%s', '%s', '%s' ),
			array( '%d', '%s' )
		);
		if ( ! $changed ) {
			return false;
		}

		FFBooking_History::record( $id, FFBooking_History::CANCELLED, 'operator' === $by ? FFBooking_History::ACTOR_OPERATOR : FFBooking_History::ACTOR_PERSON );

		// Termin und Sperrzeiten. Scheitert das Loeschen, versucht es der Cron stuendlich wieder.
		$left = false;
		foreach ( self::google_event_ids( $booking ) as $event_id ) {
			if ( ! FFBooking_Google::delete_or_queue( $event_id, FFBooking_Google::calendar_of( $booking ), $booking ) && FFBooking_Google::is_connected() ) {
				$left = true;
			}
		}
		if ( $left ) {
			FFBooking_History::record( $id, FFBooking_History::GOOGLE_FAILED, FFBooking_History::ACTOR_PLUGIN, array( 'op' => 'delete' ) );
		}

		self::bump_ics_sequence( $id );
		$fresh = self::get( $id );
		if ( $fresh ) {
			$booking = $fresh;
		}

		if ( $notify_client ) {
			FFBooking_Mailer::send_cancellation(
				$booking,
				array(
					'by'      => $by,
					'message' => $message,
				)
			);
		}

		/**
		 * Eine Buchung ist abgesagt, Google-Termin geloescht, Mails verschickt.
		 *
		 * @param array  $booking Buchung als Datenbankzeile nach der Absage.
		 * @param string $by      client oder operator.
		 */
		do_action( 'ffbooking_booking_cancelled', $booking, $by );

		return true;
	}

	/**
	 * Saeubert die Nachricht der Betreiber*in zur Absage: reiner Text, hoechstens 1000 Zeichen.
	 *
	 * @param string $message Eingabe.
	 * @return string
	 */
	public static function clean_message( $message ) {
		$message = sanitize_textarea_field( (string) $message );

		return trim( mb_substr( $message, 0, 1000 ) );
	}

	/**
	 * Darf diese Buchung jetzt noch verschoben werden?
	 *
	 * Grenze ist die Vorlaufzeit des Termintyps vor dem alten Termin, mindestens die globale. Verlangt der
	 * Termintyp eine Bestaetigung, verschiebt die Person nicht selbst: Sonst waere die Zustimmung umgangen.
	 *
	 * @param array      $booking Buchung.
	 * @param array|null $event   Termintyp der Buchung.
	 * @param int|null   $now     Jetzt als Zeitstempel, nur fuer Tests.
	 * @return string ok, cancelled, past, not_allowed oder too_late. Fuer Anfragen pending, declined, expired
	 *                oder withdrawn.
	 */
	public static function reschedule_state( $booking, $event, $now = null ) {
		$now   = null === $now ? time() : (int) $now;
		$start = strtotime( $booking['start_utc'] . ' UTC' );

		if ( ! self::is_confirmed( $booking ) ) {
			$state = self::current_state( $booking, $now );

			return in_array( $state, array( self::STATUS_PENDING, self::STATUS_DECLINED, self::STATUS_EXPIRED, self::STATUS_WITHDRAWN ), true ) ? $state : 'cancelled';
		}
		if ( $start <= $now ) {
			return 'past';
		}
		if ( ! is_array( $event ) || empty( $event['allow_reschedule'] ) || ! empty( $event['requires_approval'] ) ) {
			return 'not_allowed';
		}

		$notice = max( (int) $event['min_notice'], (int) ffbooking_get_setting( 'global_min_notice', 0 ) );
		if ( $now > $start - $notice * 60 ) {
			return 'too_late';
		}

		return 'ok';
	}

	/**
	 * Welche Fragen des Ziel-Termintyps muss die Endkund*in beim Verschieben beantworten?
	 *
	 * Antworten stehen unter der Beschriftung der Frage. Gleiche Beschriftung heisst gleiche Frage,
	 * ihre Antwort wird uebernommen, ohne sie auf der Seite zu zeigen. Bleibt der Termintyp, kommen
	 * nur Pflichtfragen ohne Antwort dazu (etwa neu angelegte). Beim Wechsel alle Fragen ohne Antwort.
	 *
	 * @param array $booking Buchung, answers als JSON oder Feld.
	 * @param array $event   Ziel-Termintyp.
	 * @return array Schluessel der Fragen, die abgefragt werden.
	 */
	public static function questions_to_ask( $booking, $event ) {
		$old  = self::answers_of( $booking );
		$same = (int) $booking['event_type_id'] === (int) $event['id'];
		$ask  = array();

		foreach ( (array) $event['questions'] as $question ) {
			$known = isset( $old[ $question['label'] ] ) && '' !== trim( (string) $old[ $question['label'] ] );
			if ( $known || ( $same && empty( $question['required'] ) ) ) {
				continue;
			}
			$ask[] = (string) $question['key'];
		}

		return $ask;
	}

	/**
	 * Antworten einer Buchung als Feld.
	 *
	 * @param array $booking Buchung.
	 * @return array Beschriftung => Antwort.
	 */
	public static function answers_of( $booking ) {
		$answers = isset( $booking['answers'] ) ? $booking['answers'] : array();
		if ( is_string( $answers ) ) {
			$answers = json_decode( $answers, true );
		}

		return is_array( $answers ) ? $answers : array();
	}

	/**
	 * Antworten fuer den neuen Termin: bekannte uebernehmen, abgefragte aus der Eingabe.
	 *
	 * @param array $booking Buchung vor dem Verschieben.
	 * @param array $event   Ziel-Termintyp.
	 * @param array $raw     Eingabe, Schluessel der Frage => Text.
	 * @return array|WP_Error Beschriftung => Antwort, Fehler bei fehlender Pflichtantwort.
	 */
	public static function merge_answers( $booking, $event, $raw ) {
		$old = self::answers_of( $booking );
		$ask = self::questions_to_ask( $booking, $event );
		$out = array();

		if ( (int) $booking['event_type_id'] === (int) $event['id'] ) {
			// Gleicher Termintyp: alle bisherigen Antworten bleiben, auch die zu inzwischen entfernten Fragen.
			$out = $old;
		} else {
			// Beim Wechsel bleibt nur die interne Notiz, sie gehoert zu keiner Frage.
			$out = array_filter( $old, array( 'FFBooking_Manual_Admin', 'is_note' ), ARRAY_FILTER_USE_KEY );
		}

		foreach ( (array) $event['questions'] as $question ) {
			$label = (string) $question['label'];
			if ( ! in_array( (string) $question['key'], $ask, true ) ) {
				if ( isset( $old[ $label ] ) && '' !== trim( (string) $old[ $label ] ) ) {
					$out[ $label ] = $old[ $label ];
				}
				continue;
			}

			$value = isset( $raw[ $question['key'] ] ) && is_scalar( $raw[ $question['key'] ] ) ? (string) $raw[ $question['key'] ] : '';
			$value = 'textarea' === $question['type'] ? sanitize_textarea_field( $value ) : sanitize_text_field( $value );

			if ( ! empty( $question['required'] ) && '' === trim( $value ) ) {
				return new WP_Error(
					'ffbooking_required',
					sprintf(
						/* translators: %s: label of the form field */
						__( 'Please fill in the field "%s".', 'fines-finest-booking' ),
						$label
					)
				);
			}
			if ( '' !== $value ) {
				$out[ $label ] = mb_substr( $value, 0, 2000 );
			}
		}

		return $out;
	}

	/**
	 * Alter Termin fuer die Spalte rescheduled_from: JSON mit start_utc, end_utc und event_type_id.
	 *
	 * @param array $booking Buchung vor dem Verschieben.
	 * @return string
	 */
	public static function encode_previous( $booking ) {
		return (string) wp_json_encode(
			array(
				'start_utc'     => (string) $booking['start_utc'],
				'end_utc'       => (string) $booking['end_utc'],
				'event_type_id' => (int) $booking['event_type_id'],
			)
		);
	}

	/**
	 * Liest rescheduled_from. Leer, wenn nichts oder etwas Unlesbares drinsteht.
	 *
	 * @param array $booking Buchung.
	 * @return array start_utc, end_utc, event_type_id oder leer.
	 */
	public static function decode_previous( $booking ) {
		$raw  = isset( $booking['rescheduled_from'] ) ? (string) $booking['rescheduled_from'] : '';
		$data = '' !== $raw ? json_decode( $raw, true ) : null;
		if ( ! is_array( $data ) || empty( $data['start_utc'] ) ) {
			return array();
		}

		return array(
			'start_utc'     => (string) $data['start_utc'],
			'end_utc'       => isset( $data['end_utc'] ) ? (string) $data['end_utc'] : '',
			'event_type_id' => isset( $data['event_type_id'] ) ? (int) $data['event_type_id'] : 0,
		);
	}

	/**
	 * Daten einer Buchung in der Form, die Google und Brevo bei der Buchung bekommen.
	 *
	 * @param array $booking Buchung als Datenbankzeile.
	 * @return array
	 */
	public static function payload( $booking ) {
		$tz      = ffbooking_timezone();
		$utc     = new DateTimeZone( 'UTC' );
		$local_s = ( new DateTimeImmutable( $booking['start_utc'], $utc ) )->setTimezone( $tz );
		$local_e = ( new DateTimeImmutable( $booking['end_utc'], $utc ) )->setTimezone( $tz );

		$payload                     = $booking;
		$payload['id']               = (int) $booking['id'];
		$payload['event_type_id']    = (int) $booking['event_type_id'];
		$payload['answers']          = self::answers_of( $booking );
		$payload['start_local']      = $local_s->format( 'Y-m-d\TH:i:s' );
		$payload['end_local']        = $local_e->format( 'Y-m-d\TH:i:s' );
		$payload['start_local_date'] = $local_s->format( 'Y-m-d' );

		return $payload;
	}

	/**
	 * Legt eine Buchung auf eine neue Zeit und, wenn gewaehlt, einen anderen Termintyp.
	 *
	 * Prueft unter derselben Sperre wie create(), ob die Zeit frei ist. Die eigene Buchung zaehlt dabei
	 * nicht. Danach: Google-Termin verschieben, SEQUENCE erhoehen, Mails an beide Seiten, Brevo-Kontakt
	 * aktualisieren und ffbooking_booking_rescheduled ausloesen.
	 *
	 * @param array             $booking Buchung vor dem Verschieben (Datenbankzeile).
	 * @param array             $event   Ziel-Termintyp.
	 * @param DateTimeImmutable $start   Neuer Start (UTC).
	 * @param array             $answers Antworten fuer den neuen Termin, Beschriftung => Text.
	 * @return array|WP_Error Buchung nach dem Verschieben.
	 */
	public static function reschedule( $booking, $event, $start, $answers ) {
		global $wpdb;

		$lock = self::acquire_lock();
		if ( is_wp_error( $lock ) ) {
			return $lock;
		}

		$old = self::get( (int) $booking['id'] );
		if ( ! $old || 'confirmed' !== $old['status'] ) {
			self::release_lock();
			return new WP_Error( 'ffbooking_not_found', FFBooking_Shortcode::reschedule_state_text( $old ? self::reschedule_state( $old, null ) : 'cancelled' ) );
		}

		$end = $start->modify( '+' . (int) $event['duration'] . ' minutes' );

		$conflict = (int) $wpdb->get_var( // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- eigene Tabelle, unter der Buchungssperre.
			$wpdb->prepare(
				"SELECT COUNT(*) FROM {$wpdb->prefix}ffbooking_bookings WHERE ( status = 'confirmed' OR ( FIND_IN_SET( status, %s ) AND hold_until > %s ) ) AND id <> %d AND start_utc < %s AND end_utc > %s",
				self::held_list(),
				ffbooking_now_utc()->format( 'Y-m-d H:i:s' ),
				(int) $old['id'],
				$end->format( 'Y-m-d H:i:s' ),
				$start->format( 'Y-m-d H:i:s' )
			)
		);

		if ( $conflict > 0 || FFBooking_Availability::conflicts_with_bookings( $event, $start, $end, (int) $old['id'] ) ) {
			self::release_lock();
			return new WP_Error( 'ffbooking_taken', __( 'This slot has just been taken. Please pick another one.', 'fines-finest-booking' ) );
		}

		// Tageslimit unter der Sperre, wie in create(). Die eigene Buchung zaehlt nicht mit.
		if ( self::daily_limit_reached( $event, $start, (int) $old['id'] ) ) {
			self::release_lock();
			return new WP_Error( 'ffbooking_slot_gone', __( 'This slot is no longer available. Please pick another one.', 'fines-finest-booking' ) );
		}

		$reminder = FFBooking_Cron::initial_fields( $event, $start );

		$updated = $wpdb->update( // phpcs:ignore WordPress.DB
			FFBooking_Install::table_bookings(),
			array(
				'event_type_id'    => (int) $event['id'],
				'start_utc'        => $start->format( 'Y-m-d H:i:s' ),
				'end_utc'          => $end->format( 'Y-m-d H:i:s' ),
				'answers'          => wp_json_encode( $answers ),
				'rescheduled_from' => self::encode_previous( $old ),
				'rescheduled_at'   => current_time( 'mysql', true ),
				'reminder_sent'    => FFBooking_Cron::STATE_OPEN === $reminder['reminder_state'] ? 0 : 1,
				'reminder_at'      => $reminder['reminder_at'],
				'reminder_state'   => $reminder['reminder_state'],
				// Die alte Kennung gehoert zum alten Termin. Das Brevo-Paket loescht sie ueber die alte Zeile ($old).
				'brevo_reminder_id' => '',
			),
			array(
				'id'     => (int) $old['id'],
				'status' => 'confirmed',
			),
			array( '%d', '%s', '%s', '%s', '%s', '%s', '%d', '%s', '%s', '%s' ),
			array( '%d', '%s' )
		);

		self::release_lock();

		if ( ! $updated ) {
			return new WP_Error( 'ffbooking_db', __( 'The appointment could not be moved. Please try again.', 'fines-finest-booking' ) );
		}

		$old_event = FFBooking_Event_Types::get( (int) $old['event_type_id'] );
		$moved     = self::get( (int) $old['id'] );
		$payload   = self::payload( $moved );

		// Verschieben geht nur ueber den Link der Person. Dieselbe Zeit noch einmal ist kein Ereignis.
		if ( (string) $old['start_utc'] !== $start->format( 'Y-m-d H:i:s' ) || (int) $old['event_type_id'] !== (int) $event['id'] ) {
			FFBooking_History::record(
				(int) $old['id'],
				FFBooking_History::MOVED,
				FFBooking_History::ACTOR_PERSON,
				array(
					'from'      => (string) $old['start_utc'],
					'to'        => $start->format( 'Y-m-d H:i:s' ),
					'from_type' => (int) $old['event_type_id'],
					'to_type'   => (int) $event['id'],
				)
			);
		}

		if ( FFBooking_Google::is_connected() ) {
			$google = FFBooking_Google::move_event( $payload, $event, $old, $old_event );
			if ( is_wp_error( $google ) ) {
				FFBooking_History::record( (int) $old['id'], FFBooking_History::GOOGLE_FAILED, FFBooking_History::ACTOR_PLUGIN, array( 'op' => 'move' ) );
				// Es steht kein neuer Eintrag. Der alte ist samt Meet-Link noch im Kalender, darum bleiben seine IDs
				// und der Link an der Buchung. So stimmt der Link in der Mail weiter. Eine spaetere Absage oder ein
				// weiteres Verschieben findet den Eintrag. Er zeigt aber noch die alte Zeit, das steht im Log.
				FFBooking_Google::log(
					sprintf(
						/* translators: 1: booking ID, 2: error message from Google */
						__( 'Booking #%1$d was moved, but the calendar entry could not be moved: %2$s. The entry still shows the old time. Please correct it in Google Calendar by hand.', 'fines-finest-booking' ),
						(int) $old['id'],
						FFBooking_Google::short_error( $google->get_error_message() )
					)
				);
				// Nicht nur im Log: Die Betreiber*in sieht im Kalender sonst die alte Zeit. Die Buchungsnummer
				// steht im Betreff, notify_tech() drosselt je Betreff auf eine Mail am Tag.
				FFBooking_Mailer::notify_tech(
					sprintf(
						/* translators: %d: booking ID */
						__( 'Calendar entry was not moved (booking #%d)', 'fines-finest-booking' ),
						(int) $old['id']
					),
					sprintf(
						/* translators: 1: booking ID, 2: new date and time, 3: error message from Google */
						__( 'Booking #%1$d was moved to %2$s, but the entry in Google Calendar could not be moved. Google reports: %3$s', 'fines-finest-booking' ),
						(int) $old['id'],
						FFBooking_Mailer::format_datetime( $moved['start_utc'] ),
						FFBooking_Google::short_error( $google->get_error_message() )
					) . "\n\n" . __( 'The calendar entry still shows the old time. Please correct it in Google Calendar by hand. You get this email at most once a day.', 'fines-finest-booking' )
				);
			} else {
				self::set_google( (int) $old['id'], $google['id'], $google['meet_url'], $google['before_id'], $google['after_id'], isset( $google['calendar_id'] ) ? (string) $google['calendar_id'] : null );
			}
		}

		self::bump_ics_sequence( (int) $old['id'] );
		$moved = self::get( (int) $old['id'] );

		FFBooking_Mailer::send_rescheduled(
			$moved,
			$old,
			array(
				'event'     => $event,
				'old_event' => $old_event,
			)
		);

		// Ein eigener Eintrag ohne den Haken fuer Brevo steht in brevo_off, dann passiert hier nichts.
		if ( FFBooking_Brevo::is_configured() ) {
			FFBooking_Brevo::upsert_contact( self::payload( $moved ), $event );
		}

		/**
		 * Eine Buchung ist verschoben, Google-Termin und Mails sind erledigt.
		 *
		 * @param array $moved Buchung nach dem Verschieben (Datenbankzeile).
		 * @param array $old   Buchung vor dem Verschieben (Datenbankzeile).
		 */
		do_action( 'ffbooking_booking_rescheduled', $moved, $old );

		return $moved;
	}

	/**
	 * Zaehlt kuenftige Buchungen eines Termintyps, die ihre Zeit blockieren: bestaetigte und offene Anfragen.
	 *
	 * @param int $event_type_id Termintyp-ID.
	 * @return int
	 */
	public static function count_upcoming( $event_type_id ) {
		global $wpdb;
		$now = ffbooking_now_utc()->format( 'Y-m-d H:i:s' );

		return (int) $wpdb->get_var( // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- eigene Tabelle.
			$wpdb->prepare(
				"SELECT COUNT(*) FROM {$wpdb->prefix}ffbooking_bookings WHERE ( status = 'confirmed' OR ( FIND_IN_SET( status, %s ) AND hold_until > %s ) ) AND event_type_id = %d AND start_utc > %s",
				self::held_list(),
				$now,
				(int) $event_type_id,
				$now
			)
		);
	}

	/**
	 * Buchungen fuer die Adminliste.
	 *
	 * @param string $scope    upcoming, past, requests (alle mit Zustand pending, die Anzeige nimmt
	 *                         current_state()) oder cancelled (alle beendeten Zustaende).
	 * @param int    $per_page Eintraege pro Seite.
	 * @param int    $page     Seite.
	 * @return array
	 */
	public static function query( $scope = 'upcoming', $per_page = 30, $page = 1 ) {
		global $wpdb;
		$now      = ffbooking_now_utc()->format( 'Y-m-d H:i:s' );
		$per_page = max( 1, min( 200, (int) $per_page ) );
		$offset   = max( 0, ( (int) $page - 1 ) * $per_page );

		// Feste Abfragen statt eines zusammengesetzten WHERE: so bleibt jede komplett in prepare().
		if ( 'past' === $scope ) {
			$sql   = $wpdb->prepare( "SELECT * FROM {$wpdb->prefix}ffbooking_bookings WHERE status = 'confirmed' AND start_utc < %s ORDER BY start_utc DESC LIMIT %d OFFSET %d", $now, $per_page, $offset );
			$count = $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->prefix}ffbooking_bookings WHERE status = 'confirmed' AND start_utc < %s", $now );
		} elseif ( 'cancelled' === $scope ) {
			$ended = implode( ',', self::ENDED_STATES );
			$sql   = $wpdb->prepare( "SELECT * FROM {$wpdb->prefix}ffbooking_bookings WHERE FIND_IN_SET( status, %s ) ORDER BY start_utc DESC LIMIT %d OFFSET %d", $ended, $per_page, $offset );
			$count = $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->prefix}ffbooking_bookings WHERE FIND_IN_SET( status, %s )", $ended );
		} elseif ( 'requests' === $scope ) {
			$sql   = $wpdb->prepare( "SELECT * FROM {$wpdb->prefix}ffbooking_bookings WHERE status = %s ORDER BY start_utc ASC LIMIT %d OFFSET %d", self::STATUS_PENDING, $per_page, $offset );
			$count = $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->prefix}ffbooking_bookings WHERE status = %s", self::STATUS_PENDING );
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
