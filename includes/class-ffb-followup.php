<?php
/**
 * Mail nach dem Termin (BP-74).
 *
 * @package FinesFinestBooking
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Plant und verschickt die Mail nach dem Termin.
 *
 * Die Mail ist ab Werk aus. Geplant wird in den Spalten followup_at (UTC, Terminende plus
 * followup_minutes des Termintyps) und followup_state:
 *
 * ''     nichts geplant (Mail aus, Termin aus der Zeit vor dem Einschalten, Anfrage)
 * open   wartet auf den 15-Minuten-Dienst
 * sent   verschickt oder als erledigt geschlossen
 * off    fuer diesen Termin abgeschaltet (von Hand in der Buchungsliste, oder abgesagt)
 *
 * off und sent bleiben, auch nach Verschieben oder geaenderter Einstellung.
 */
class FFBooking_Followup {

	/**
	 * Mail-Schluessel.
	 */
	const KEY = 'followup';

	const STATE_NONE = '';
	const STATE_OPEN = 'open';
	const STATE_SENT = 'sent';
	const STATE_OFF  = 'off';

	/**
	 * Mehr als so viele Sekunden ueberfaellig geht keine Mail mehr raus, etwa wenn der Cron lange stand.
	 */
	const MAX_OVERDUE = 3 * DAY_IN_SECONDS;

	/**
	 * Hooks registrieren. Laeuft auf plugins_loaded, nur wenn die Tabellen stehen.
	 */
	public static function init() {
		add_action( 'ffbooking_booking_ready', array( __CLASS__, 'on_ready' ), 10, 2 );
		add_action( 'ffbooking_booking_rescheduled', array( __CLASS__, 'on_rescheduled' ), 10, 2 );
		add_action( 'ffbooking_booking_cancelled', array( __CLASS__, 'on_cancelled' ), 10, 2 );
		add_action( 'ffbooking_bookings_row_actions', array( __CLASS__, 'row_action' ), 10, 3 );
		add_action( 'ffbooking_admin_action', array( __CLASS__, 'handle_action' ) );
		add_filter( 'ffbooking_admin_notices', array( __CLASS__, 'notices' ) );
	}

	/**
	 * Ist die Mail fuer diesen Termintyp an?
	 *
	 * @param array|null $event Termintyp.
	 * @return bool
	 */
	public static function enabled( $event ) {
		return is_array( $event ) && FFBooking_Mail_Texts::enabled( self::KEY, $event );
	}

	/**
	 * Sendezeit: Terminende plus die Zeit des Termintyps.
	 *
	 * @param array      $booking Buchung mit end_utc.
	 * @param array|null $event   Termintyp.
	 * @return int Zeitstempel, 0 ohne lesbares Ende.
	 */
	public static function send_time( $booking, $event ) {
		$end = ! empty( $booking['end_utc'] ) ? strtotime( $booking['end_utc'] . ' UTC' ) : false;
		if ( false === $end ) {
			return 0;
		}
		$minutes = FFBooking_Event_Types::clamp_followup_minutes( is_array( $event ) && isset( $event['followup_minutes'] ) ? $event['followup_minutes'] : 0 );

		return (int) $end + $minutes * MINUTE_IN_SECONDS;
	}

	/**
	 * Gleicht die Planung einer bestaetigten Buchung mit der Einstellung ab.
	 *
	 * Neu geplant wird nur ein Termin, der noch nicht begonnen hat. Was schon offen ist, bekommt die neue
	 * Zeit oder faellt weg, wenn die Mail aus ist. Die Aenderung greift nur, wenn der Zustand noch so steht
	 * wie gelesen: So ueberschreibt sie keinen Klick auf "keine Mail", der gleichzeitig kam.
	 *
	 * @param array      $booking Buchung als Datenbankzeile.
	 * @param array|null $event   Termintyp.
	 * @return bool Ob sich etwas geaendert hat.
	 */
	public static function sync( $booking, $event ) {
		if ( ! $event || ! FFBooking_Bookings::is_confirmed( $booking ) ) {
			return false;
		}
		$state = isset( $booking['followup_state'] ) ? (string) $booking['followup_state'] : '';
		if ( self::STATE_NONE !== $state && self::STATE_OPEN !== $state ) {
			return false;
		}

		if ( ! self::enabled( $event ) ) {
			return self::STATE_OPEN === $state && self::write( (int) $booking['id'], self::STATE_NONE, $state, null );
		}

		// Ohne Adresse, etwa bei einem eigenen Eintrag, gibt es niemanden zu schreiben.
		$at = '' === trim( (string) ( isset( $booking['email'] ) ? $booking['email'] : '' ) ) ? 0 : self::send_time( $booking, $event );
		if ( $at <= 0 ) {
			return false;
		}
		if ( self::STATE_NONE === $state && strtotime( $booking['start_utc'] . ' UTC' ) <= ffbooking_now_utc()->getTimestamp() ) {
			return false;
		}

		$at = gmdate( 'Y-m-d H:i:s', $at );
		if ( self::STATE_OPEN === $state && isset( $booking['followup_at'] ) && $at === (string) $booking['followup_at'] ) {
			return false;
		}

		return self::write( (int) $booking['id'], self::STATE_OPEN, $state, $at );
	}

	/**
	 * Aktion ffbooking_booking_ready: Termin ist bestaetigt (online, bestaetigte Anfrage, eigener Eintrag).
	 *
	 * @param array      $booking Buchung als Datenbankzeile.
	 * @param array|null $event   Termintyp.
	 */
	public static function on_ready( $booking, $event = null ) {
		self::sync( $booking, $event );
	}

	/**
	 * Aktion ffbooking_booking_rescheduled: Sendezeit nach dem neuen Termin, auch nach dem neuen Termintyp.
	 *
	 * @param array $booking Buchung nach dem Verschieben.
	 * @param array $old     Buchung vor dem Verschieben.
	 */
	public static function on_rescheduled( $booking, $old = array() ) {
		self::sync( $booking, FFBooking_Event_Types::get( (int) $booking['event_type_id'] ) );
	}

	/**
	 * Aktion ffbooking_booking_cancelled: Was noch offen ist, geht nicht raus.
	 *
	 * @param array  $booking Buchung.
	 * @param string $by      client oder operator.
	 */
	public static function on_cancelled( $booking, $by = '' ) {
		if ( ! empty( $booking['id'] ) ) {
			self::write( (int) $booking['id'], self::STATE_OFF, self::STATE_OPEN, null );
		}
	}

	/**
	 * Gleicht alle Termine eines Termintyps ab, nach dem Speichern von Schalter oder Zeit.
	 *
	 * @param int        $event_type_id Termintyp-ID.
	 * @param array|null $event         Termintyp, sonst gelesen.
	 * @return int Anzahl geaenderter Buchungen.
	 */
	public static function recalculate( $event_type_id, $event = null ) {
		global $wpdb;

		if ( null === $event ) {
			$event = FFBooking_Event_Types::get( (int) $event_type_id );
		}
		if ( ! $event ) {
			return 0;
		}

		// Ohne Grenze: Jede offene Zeile und jeder kuenftige Termin, sonst bliebe ein Teil beim alten Stand.
		$rows = $wpdb->get_results( // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- eigene Tabelle.
			$wpdb->prepare(
				"SELECT * FROM {$wpdb->prefix}ffbooking_bookings WHERE status = 'confirmed' AND event_type_id = %d AND ( followup_state = 'open' OR ( followup_state = '' AND start_utc > %s ) )",
				(int) $event_type_id,
				ffbooking_now_utc()->format( 'Y-m-d H:i:s' )
			),
			ARRAY_A
		);

		$count = 0;
		foreach ( (array) $rows as $booking ) {
			$count += self::sync( $booking, $event ) ? 1 : 0;
		}

		return $count;
	}

	/**
	 * Verschickt die faelligen Mails. Laeuft im 15-Minuten-Dienst, siehe FFBooking_Cron::send_reminders().
	 *
	 * Wie bei der Erinnerung: erst auf "verschickt" setzen, dann senden, so schicken zwei gleichzeitige
	 * Laeufe nie doppelt. Scheitert der Versand, wird die Buchung wieder offen, hoechstens MAX_TRIES Mal.
	 */
	public static function send_due() {
		global $wpdb;

		$now    = ffbooking_now_utc();
		$cutoff = gmdate( 'Y-m-d H:i:s', $now->getTimestamp() - self::MAX_OVERDUE );

		$rows = $wpdb->get_results( // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- eigene Tabelle.
			$wpdb->prepare(
				"SELECT * FROM {$wpdb->prefix}ffbooking_bookings WHERE status = 'confirmed' AND followup_state = %s AND followup_at IS NOT NULL AND followup_at <= %s ORDER BY followup_at ASC LIMIT %d",
				self::STATE_OPEN,
				$now->format( 'Y-m-d H:i:s' ),
				FFBooking_Cron::BATCH
			),
			ARRAY_A
		);

		foreach ( (array) $rows as $booking ) {
			// Der Termin laeuft noch oder kommt erst: Die gespeicherte Sendezeit passt nicht zum Ende. Nie senden,
			// sondern nach dem Ende neu planen.
			if ( strtotime( $booking['end_utc'] . ' UTC' ) > $now->getTimestamp() ) {
				$at = self::send_time( $booking, FFBooking_Event_Types::get( (int) $booking['event_type_id'] ) );
				self::write( (int) $booking['id'], self::STATE_OPEN, self::STATE_OPEN, gmdate( 'Y-m-d H:i:s', $at ) );
				continue;
			}
			// Zu lange liegen geblieben: als erledigt schliessen, nichts mehr schicken. Die aeltesten kommen zuerst.
			if ( (string) $booking['followup_at'] < $cutoff ) {
				self::write( (int) $booking['id'], self::STATE_SENT, self::STATE_OPEN, null );
				continue;
			}
			self::send_one( $booking );
		}
	}

	/**
	 * Eine faellige Mail.
	 *
	 * @param array $booking Buchung als Datenbankzeile, wie gelesen.
	 */
	protected static function send_one( $booking ) {
		$id    = (int) $booking['id'];
		$event = FFBooking_Event_Types::get( (int) $booking['event_type_id'] );

		if ( ! $event ) {
			FFBooking_Google::log(
				sprintf(
					/* translators: %d: booking ID */
					__( 'Email after the appointment for booking #%d not sent: the appointment type no longer exists.', 'fines-finest-booking' ),
					$id
				)
			);
			self::write( $id, self::STATE_NONE, self::STATE_OPEN, null );
			return;
		}
		if ( ! self::enabled( $event ) || '' === trim( (string) $booking['email'] ) ) {
			self::write( $id, self::STATE_NONE, self::STATE_OPEN, null );
			return;
		}

		// Beanspruchen: nur wenn sie noch bestaetigt und offen ist und Termin und Sendezeit wie gelesen.
		if ( ! self::claim( $booking ) ) {
			return;
		}

		$tries = 'ffbooking_followup_tries_' . $id;
		if ( FFBooking_Mailer::send_followup( $booking, $event ) ) {
			delete_transient( $tries );
			return;
		}

		$count = (int) get_transient( $tries ) + 1;
		if ( $count < FFBooking_Cron::MAX_TRIES && self::write( $id, self::STATE_OPEN, self::STATE_SENT, (string) $booking['followup_at'] ) ) {
			set_transient( $tries, $count, DAY_IN_SECONDS );
			return;
		}
		delete_transient( $tries );

		FFBooking_Google::log(
			sprintf(
				/* translators: %d: booking ID */
				__( 'Email after the appointment for booking #%d could not be sent. Check email sending in the settings.', 'fines-finest-booking' ),
				$id
			)
		);
	}

	/**
	 * Setzt eine offene Buchung auf "verschickt", bevor die Mail rausgeht.
	 *
	 * @param array $booking Buchung, wie gelesen.
	 * @return bool Ob dieser Lauf sie bekommen hat.
	 */
	protected static function claim( $booking ) {
		global $wpdb;

		return 1 === (int) $wpdb->update( // phpcs:ignore WordPress.DB
			FFBooking_Install::table_bookings(),
			array( 'followup_state' => self::STATE_SENT ),
			array(
				'id'             => (int) $booking['id'],
				'status'         => 'confirmed',
				'followup_state' => self::STATE_OPEN,
				'followup_at'    => (string) $booking['followup_at'],
				'start_utc'      => (string) $booking['start_utc'],
				'end_utc'        => (string) $booking['end_utc'],
			),
			array( '%s' ),
			array( '%d', '%s', '%s', '%s', '%s', '%s' )
		);
	}

	/**
	 * Schreibt Zustand und, wenn angegeben, Sendezeit. Nur, wenn der Zustand noch $only_if ist.
	 *
	 * @param int         $id      Buchungs-ID.
	 * @param string      $state   Neuer Zustand.
	 * @param string      $only_if Bisheriger Zustand.
	 * @param string|null $at      Neue Sendezeit (UTC) oder null: Spalte bleibt.
	 * @return bool Ob genau diese Buchung geaendert wurde.
	 */
	protected static function write( $id, $state, $only_if, $at ) {
		global $wpdb;

		$fields  = array( 'followup_state' => $state );
		$formats = array( '%s' );
		if ( null !== $at ) {
			$fields['followup_at'] = $at;
			$formats[]             = '%s';
		}

		return 1 === (int) $wpdb->update( // phpcs:ignore WordPress.DB
			FFBooking_Install::table_bookings(),
			$fields,
			array(
				'id'             => (int) $id,
				'followup_state' => $only_if,
			),
			$formats,
			array( '%d', '%s' )
		);
	}

	/*
	 * ------------------------------------------------------------------
	 * Buchungsliste
	 * ------------------------------------------------------------------
	 */

	/**
	 * Schaltet die Mail fuer einen Termin aus oder wieder ein.
	 *
	 * Aus geht nur, was noch offen ist. Wieder ein nur, wenn die Mail fuer den Termintyp an ist und die
	 * Sendezeit noch kommt.
	 *
	 * @param int  $id  Buchungs-ID.
	 * @param bool $off True: ausschalten.
	 * @return bool Ob sich etwas geaendert hat.
	 */
	public static function set_off( $id, $off ) {
		$booking = FFBooking_Bookings::get( (int) $id );
		if ( ! $booking || ! FFBooking_Bookings::is_confirmed( $booking ) ) {
			return false;
		}
		if ( $off ) {
			return self::write( (int) $id, self::STATE_OFF, self::STATE_OPEN, null );
		}

		$event = FFBooking_Event_Types::get( (int) $booking['event_type_id'] );
		if ( ! self::enabled( $event ) ) {
			return false;
		}
		$at = self::send_time( $booking, $event );
		if ( $at <= ffbooking_now_utc()->getTimestamp() ) {
			return false;
		}

		return self::write( (int) $id, self::STATE_OPEN, self::STATE_OFF, gmdate( 'Y-m-d H:i:s', $at ) );
	}

	/**
	 * Aktion ffbooking_bookings_row_actions: Knopf je Termin.
	 *
	 * @param array      $row   Buchung.
	 * @param array|null $event Termintyp.
	 * @param string     $scope Gezeigter Reiter.
	 */
	public static function row_action( $row, $event = null, $scope = 'upcoming' ) {
		if ( ! FFBooking_Bookings::is_confirmed( $row ) || ! self::enabled( $event ) ) {
			return;
		}
		$state = isset( $row['followup_state'] ) ? (string) $row['followup_state'] : '';

		if ( self::STATE_OPEN === $state ) {
			self::button_form( $row, 'followup_off', $scope, __( 'Switch off the email after the appointment', 'fines-finest-booking' ) );
			return;
		}
		if ( self::STATE_OFF !== $state ) {
			return;
		}

		echo '<br><span class="description">' . esc_html__( 'No email goes out after this appointment.', 'fines-finest-booking' ) . '</span>';
		if ( self::send_time( $row, $event ) > ffbooking_now_utc()->getTimestamp() ) {
			self::button_form( $row, 'followup_on', $scope, __( 'Switch the email after the appointment back on', 'fines-finest-booking' ) );
		}
	}

	/**
	 * Knopf als kleines Formular, per POST mit Nonce.
	 *
	 * @param array  $row   Buchung.
	 * @param string $do    followup_off oder followup_on.
	 * @param string $scope Gezeigter Reiter.
	 * @param string $label Beschriftung.
	 */
	protected static function button_form( $row, $do, $scope, $label ) {
		$id  = (int) $row['id'];
		$url = admin_url( 'admin.php?page=ffbooking-bookings&ffbooking_do=' . $do . '&id=' . $id . '&scope=' . sanitize_key( $scope ) );

		echo '<form method="post" action="' . esc_url( $url ) . '" class="ffb-followup-form">';
		wp_nonce_field( 'ffbooking_followup_' . $id );
		echo '<button type="submit" class="button button-small">' . esc_html( $label ) . '</button></form>';
	}

	/**
	 * Aktion ffbooking_admin_action: nimmt den Knopf entgegen. Nur per POST, mit Recht und Nonce.
	 *
	 * @param string $do Aktion.
	 */
	public static function handle_action( $do ) {
		if ( 'followup_off' !== $do && 'followup_on' !== $do ) {
			return;
		}
		if ( ! current_user_can( 'manage_options' ) || ! isset( $_SERVER['REQUEST_METHOD'] ) || 'POST' !== $_SERVER['REQUEST_METHOD'] ) {
			return;
		}
		$id = isset( $_GET['id'] ) ? max( 0, (int) $_GET['id'] ) : 0; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Nonce direkt darunter, er haengt an dieser ID.
		check_admin_referer( 'ffbooking_followup_' . $id );

		$notice = self::set_off( $id, 'followup_off' === $do ) ? $do : 'followup_error';
		$scope  = isset( $_GET['scope'] ) ? sanitize_key( wp_unslash( $_GET['scope'] ) ) : 'upcoming';

		wp_safe_redirect( admin_url( 'admin.php?page=ffbooking-bookings&scope=' . $scope . '&ffbooking_notice=' . $notice ) );
		exit;
	}

	/**
	 * Filter ffbooking_admin_notices.
	 *
	 * @param array $map Schluessel => Art und Text.
	 * @return array
	 */
	public static function notices( $map ) {
		$map['followup_error'] = array( 'error', __( 'The email after the appointment could not be changed. The time for it may have passed.', 'fines-finest-booking' ) );
		$map['followup_off']   = array( 'success', __( 'No email goes out after this appointment.', 'fines-finest-booking' ) );
		$map['followup_on']    = array( 'success', __( 'The email after the appointment is planned again.', 'fines-finest-booking' ) );

		return $map;
	}
}
