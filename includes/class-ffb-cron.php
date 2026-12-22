<?php
/**
 * Geplante Aufgaben: Erinnerungen und Aufraeumen.
 *
 * @package FinesFinestBooking
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * WP-Cron-Anbindung.
 */
class FFBooking_Cron {

	const HOOK_REMINDERS = 'ffbooking_send_reminders';
	const HOOK_CLEANUP   = 'ffbooking_cleanup';

	/**
	 * Eigenes Intervall der Erinnerungsaufgabe: alle 15 Minuten.
	 */
	const INTERVAL = 'ffbooking_15min';

	/**
	 * Option mit dem Zeitstempel des letzten Erinnerungslaufs.
	 */
	const LAST_RUN_OPTION = 'ffbooking_reminders_last_run';

	/**
	 * Erinnerungszeit ab Werk: 24 Stunden vor dem Termin.
	 */
	const DEFAULT_REMINDER_MINUTES = 1440;

	/**
	 * Grenzen der Erinnerungszeit: mindestens 5 Minuten, hoechstens 30 Tage.
	 */
	const MIN_REMINDER_MINUTES = 5;
	const MAX_REMINDER_MINUTES = 43200;

	/**
	 * Zustaende in der Spalte reminder_state.
	 *
	 * open: wartet auf den Cron. scheduled: bei Brevo eingeplant (Paket Brevo). sent: verschickt.
	 * off: keine Erinnerung (abgeschaltet, kurzfristig gebucht oder Termintyp fehlt).
	 */
	const STATE_OPEN      = 'open';
	const STATE_SCHEDULED = 'scheduled';
	const STATE_SENT      = 'sent';
	const STATE_OFF       = 'off';

	/**
	 * Hoechstens so viele Erinnerungen je Lauf. Der Rest kommt 15 Minuten spaeter.
	 */
	const BATCH = 50;

	/**
	 * So oft versucht der Cron den Versand einer Erinnerung, bevor er aufgibt und den Fehler meldet.
	 * Gezaehlt wird je Buchung in einem Transient (ffbooking_reminder_tries_<ID>).
	 */
	const MAX_TRIES = 3;

	/**
	 * Zustand der Erinnerungsaufgabe fuer den Einrichtungsstand.
	 *
	 * @return array next (Zeitstempel des naechsten Laufs, 0 wenn nicht eingeplant),
	 *               last (Zeitstempel des letzten Laufs, 0 wenn nie),
	 *               disabled (WP-Cron per Konstante abgeschaltet),
	 *               state (ok, missing oder overdue).
	 */
	public static function status() {
		$next = (int) wp_next_scheduled( self::HOOK_REMINDERS );

		return array(
			'next'     => $next,
			'last'     => (int) get_option( self::LAST_RUN_OPTION, 0 ),
			'disabled' => defined( 'DISABLE_WP_CRON' ) && DISABLE_WP_CRON,
			'state'    => self::evaluate( $next, time() ),
		);
	}

	/**
	 * Bewertet den Zeitplan der Erinnerungsaufgabe.
	 *
	 * WP-Cron laeuft nur bei Seitenaufrufen und darf deshalb etwas spaet dran sein.
	 * Mehr als eine Stunde Verzug heisst aber: Niemand stoesst den Cron an, und
	 * Erinnerungen bleiben liegen.
	 *
	 * @param int $next Zeitstempel des naechsten geplanten Laufs, 0 wenn keiner.
	 * @param int $now  Jetzt.
	 * @return string ok, missing oder overdue.
	 */
	public static function evaluate( $next, $now ) {
		if ( (int) $next <= 0 ) {
			return 'missing';
		}
		if ( (int) $now - (int) $next > HOUR_IN_SECONDS ) {
			return 'overdue';
		}

		return 'ok';
	}

	/**
	 * Bringt eine Erinnerungszeit in die erlaubten Grenzen.
	 *
	 * @param mixed $minutes Minuten vor dem Termin.
	 * @return int
	 */
	public static function clamp_minutes( $minutes ) {
		$minutes = (int) $minutes;
		if ( $minutes <= 0 ) {
			return self::DEFAULT_REMINDER_MINUTES;
		}

		return max( self::MIN_REMINDER_MINUTES, min( self::MAX_REMINDER_MINUTES, $minutes ) );
	}

	/**
	 * Erinnerungszeit eines Termintyps in Minuten vor dem Termin.
	 *
	 * @param array|null $event Termintyp.
	 * @return int
	 */
	public static function reminder_minutes( $event ) {
		return is_array( $event ) && isset( $event['reminder_minutes'] ) ? self::clamp_minutes( $event['reminder_minutes'] ) : self::DEFAULT_REMINDER_MINUTES;
	}

	/**
	 * Versandzeitpunkt der Erinnerung in UTC.
	 *
	 * @param DateTimeInterface|string $start Start des Termins (UTC).
	 * @param array|int|null           $event Termintyp oder Minuten.
	 * @return DateTimeImmutable
	 */
	public static function reminder_at( $start, $event ) {
		$minutes = is_array( $event ) || null === $event ? self::reminder_minutes( $event ) : self::clamp_minutes( $event );
		if ( ! $start instanceof DateTimeInterface ) {
			$start = new DateTimeImmutable( (string) $start, new DateTimeZone( 'UTC' ) );
		}

		return ( new DateTimeImmutable( '@' . $start->getTimestamp() ) )->modify( '-' . $minutes . ' minutes' );
	}

	/**
	 * Braucht eine Buchung mit diesem Start noch eine Erinnerung?
	 *
	 * Nein, wenn der Abstand kleiner ist als die Erinnerungszeit plus eine Stunde: Die
	 * Bestaetigung ist dann gerade erst angekommen, eine zweite Mail kurz darauf waere
	 * nur laestig. Ab Werk (24 Stunden) also wie bis 1.8 bei 25 Stunden.
	 *
	 * @param DateTimeInterface $start   Start des Termins.
	 * @param int|null          $now     Jetzt als Zeitstempel, nur fuer Tests.
	 * @param int               $minutes Erinnerungszeit des Termintyps.
	 * @return bool
	 */
	public static function reminder_needed( $start, $now = null, $minutes = self::DEFAULT_REMINDER_MINUTES ) {
		$now = null === $now ? time() : (int) $now;

		return ( $start->getTimestamp() - $now ) >= self::clamp_minutes( $minutes ) * MINUTE_IN_SECONDS + HOUR_IN_SECONDS;
	}

	/**
	 * Erinnerungsfelder fuer eine neue Buchung.
	 *
	 * @param array             $event Termintyp.
	 * @param DateTimeInterface $start Start (UTC).
	 * @param int|null          $now   Jetzt als Zeitstempel, nur fuer Tests.
	 * @return array reminder_at (UTC, Y-m-d H:i:s) und reminder_state.
	 */
	public static function initial_fields( $event, $start, $now = null ) {
		$minutes = self::reminder_minutes( $event );
		$on      = FFBooking_Mail_Texts::enabled( 'reminder', $event ) && self::reminder_needed( $start, $now, $minutes );

		return array(
			'reminder_at'    => self::reminder_at( $start, $minutes )->format( 'Y-m-d H:i:s' ),
			'reminder_state' => $on ? self::STATE_OPEN : self::STATE_OFF,
		);
	}

	/**
	 * Hooks registrieren.
	 */
	public static function init() {
		add_filter( 'cron_schedules', array( __CLASS__, 'add_interval' ) ); // phpcs:ignore WordPress.WP.CronInterval -- 15 Minuten sind Absicht, siehe INTERVAL.
		add_action( self::HOOK_REMINDERS, array( __CLASS__, 'send_reminders' ) );
		add_action( self::HOOK_CLEANUP, array( __CLASS__, 'cleanup' ) );

		// Bis 1.8 lief die Erinnerung stuendlich. Steht sie noch so, auf das neue Intervall umstellen.
		$schedule = wp_get_schedule( self::HOOK_REMINDERS );
		if ( false !== $schedule && self::INTERVAL !== $schedule ) {
			wp_clear_scheduled_hook( self::HOOK_REMINDERS );
		}

		if ( ! wp_next_scheduled( self::HOOK_REMINDERS ) ) {
			self::schedule();
		}
	}

	/**
	 * Eigenes Intervall fuer WP-Cron.
	 *
	 * @param array $schedules Bekannte Intervalle.
	 * @return array
	 */
	public static function add_interval( $schedules ) {
		$schedules[ self::INTERVAL ] = array(
			'interval' => 15 * MINUTE_IN_SECONDS,
			'display'  => 'Fines Finest Booking: every 15 minutes',
		);

		return $schedules;
	}

	/**
	 * Aufgaben einplanen.
	 */
	public static function schedule() {
		// Auch bei der Aktivierung, wenn init() noch nicht lief.
		add_filter( 'cron_schedules', array( __CLASS__, 'add_interval' ) ); // phpcs:ignore WordPress.WP.CronInterval

		if ( ! wp_next_scheduled( self::HOOK_REMINDERS ) ) {
			wp_schedule_event( time() + 300, self::INTERVAL, self::HOOK_REMINDERS );
		}
		if ( ! wp_next_scheduled( self::HOOK_CLEANUP ) ) {
			wp_schedule_event( time() + 600, 'daily', self::HOOK_CLEANUP );
		}
	}

	/**
	 * Plant die Erinnerungsaufgabe neu, naechster Lauf in 15 Minuten.
	 *
	 * Macht nach einem Lauf von Hand dasselbe, was WP-Cron nach einem eigenen Lauf
	 * tut. Bleibt der Cron danach wieder liegen, zeigt der Einrichtungsstand das
	 * nach einer Stunde Verzug erneut an.
	 */
	public static function reschedule_reminders() {
		add_filter( 'cron_schedules', array( __CLASS__, 'add_interval' ) ); // phpcs:ignore WordPress.WP.CronInterval
		wp_clear_scheduled_hook( self::HOOK_REMINDERS );
		wp_schedule_event( time() + 15 * MINUTE_IN_SECONDS, self::INTERVAL, self::HOOK_REMINDERS );
	}

	/**
	 * Aufgaben entfernen.
	 */
	public static function unschedule() {
		wp_clear_scheduled_hook( self::HOOK_REMINDERS );
		wp_clear_scheduled_hook( self::HOOK_CLEANUP );
	}

	/**
	 * Verschickt alle faelligen Erinnerungen.
	 *
	 * Faellig heisst: Zustand offen, Zeitpunkt erreicht, Termin noch nicht vorbei. Der Cron
	 * faengt so verspaetete Laeufe auf, ohne ein festes Fenster, das Termine still
	 * ueberspringen koennte. Jede Buchung wird vor dem Versand auf "verschickt" gesetzt,
	 * und nur wer das schafft, verschickt. Zwei gleichzeitige Laeufe schicken so nie doppelt.
	 */
	public static function send_reminders() {
		global $wpdb;

		update_option( self::LAST_RUN_OPTION, time(), false );

		// Anfragen, deren Frist vorbei ist. Vor den Erinnerungen, damit die Absage nicht hinter 50 Mails wartet.
		FFBooking_Requests::expire_due();

		$now = ffbooking_now_utc()->format( 'Y-m-d H:i:s' );

		self::close_scheduled( $now );

		$rows = $wpdb->get_results( // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- eigene Tabelle.
			$wpdb->prepare(
				"SELECT * FROM {$wpdb->prefix}ffbooking_bookings WHERE status = 'confirmed' AND reminder_state = %s AND reminder_sent = 0 AND reminder_at IS NOT NULL AND reminder_at <= %s AND start_utc > %s ORDER BY reminder_at ASC LIMIT %d",
				self::STATE_OPEN,
				$now,
				$now,
				self::BATCH
			),
			ARRAY_A
		);

		foreach ( (array) $rows as $booking ) {
			$event = FFBooking_Event_Types::get( $booking['event_type_id'] );

			if ( ! $event ) {
				// Nicht still ueberspringen: einmal melden und die Erinnerung abschalten.
				FFBooking_Google::log(
					sprintf(
						/* translators: %d: booking ID */
						__( 'Reminder for booking #%d not sent: the appointment type no longer exists.', 'fines-finest-booking' ),
						(int) $booking['id']
					)
				);
				self::set_state( (int) $booking['id'], self::STATE_OFF, self::STATE_OPEN );
				continue;
			}

			if ( ! FFBooking_Mail_Texts::enabled( 'reminder', $event ) ) {
				self::set_state( (int) $booking['id'], self::STATE_OFF, self::STATE_OPEN );
				continue;
			}

			// Erst beanspruchen, dann senden. Hat ein anderer Lauf die Buchung schon, nichts tun. Wurde sie seit
			// der Abfrage oben verschoben, passen Termin und Erinnerungszeit nicht mehr: Dann bleibt sie offen
			// und kommt mit den neuen Zeiten wieder dran, statt mit der alten Zeit rauszugehen.
			$read = array(
				'reminder_at' => isset( $booking['reminder_at'] ) ? (string) $booking['reminder_at'] : '',
				'start_utc'   => isset( $booking['start_utc'] ) ? (string) $booking['start_utc'] : '',
			);
			if ( ! self::set_state( (int) $booking['id'], self::STATE_SENT, self::STATE_OPEN, $read ) ) {
				continue;
			}

			$sent  = FFBooking_Mailer::send_reminder( $booking, $event );
			$tries = 'ffbooking_reminder_tries_' . (int) $booking['id'];
			if ( $sent ) {
				delete_transient( $tries );
			} else {
				// Der Versand kann kurz haken (Mailserver nicht erreichbar). Die Buchung wird wieder offen, der
				// naechste Lauf versucht es noch einmal. Nach dem dritten Fehlschlag bleibt sie auf "verschickt".
				$count = (int) get_transient( $tries ) + 1;
				if ( $count < self::MAX_TRIES && self::set_state( (int) $booking['id'], self::STATE_OPEN, self::STATE_SENT ) ) {
					set_transient( $tries, $count, DAY_IN_SECONDS );
					continue;
				}
				delete_transient( $tries );

				FFBooking_Google::log(
					sprintf(
						/* translators: %d: booking ID */
						__( 'Reminder for booking #%d could not be sent. Check email sending in the settings.', 'fines-finest-booking' ),
						(int) $booking['id']
					)
				);
			}
		}

		// Mail nach dem Termin, nach den Erinnerungen, die eiliger sind.
		FFBooking_Followup::send_due();

		// Nach den Erinnerungen, die eiliger sind: Kalendereintraege, deren Loeschen bei Google gescheitert
		// ist, noch einmal versuchen. Hoechstens einmal je Stunde, siehe FFBooking_Google::retry_deletes().
		FFBooking_Google::retry_deletes();
	}

	/**
	 * Zieht bei Brevo eingeplante Erinnerungen auf "verschickt", sobald ihr Zeitpunkt vorbei ist.
	 *
	 * Brevo meldet den Versand nicht zurueck. Ohne diesen Schritt bliebe die Buchung fuer immer
	 * "eingeplant" und eine spaeter geaenderte Erinnerungszeit wuerde eine zweite Erinnerung ausloesen.
	 *
	 * Eine Zeile ohne Kennung hat Brevo nicht angenommen, oder das Plugin weiss es nicht. Ist ihr Zeitpunkt
	 * erreicht und der Termin noch nicht vorbei, wird sie wieder offen, und dieser Lauf verschickt die
	 * Erinnerung selbst. Eine Einplanung, die gerade laeuft, hat ihren Zeitpunkt in der Zukunft und bleibt unberuehrt.
	 *
	 * @param string $now Jetzt in UTC, Y-m-d H:i:s.
	 */
	protected static function close_scheduled( $now ) {
		global $wpdb;

		$wpdb->query( // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- eigene Tabelle.
			$wpdb->prepare(
				"UPDATE {$wpdb->prefix}ffbooking_bookings SET reminder_state = %s, reminder_sent = 0 WHERE status = 'confirmed' AND reminder_state = %s AND reminder_at IS NOT NULL AND reminder_at <= %s AND start_utc > %s AND ( brevo_reminder_id IS NULL OR brevo_reminder_id = '' )",
				self::STATE_OPEN,
				self::STATE_SCHEDULED,
				$now,
				$now
			)
		);

		$wpdb->query( // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- eigene Tabelle.
			$wpdb->prepare(
				"UPDATE {$wpdb->prefix}ffbooking_bookings SET reminder_state = %s, reminder_sent = 1 WHERE reminder_state = %s AND reminder_at IS NOT NULL AND reminder_at <= %s AND brevo_reminder_id IS NOT NULL AND brevo_reminder_id <> ''",
				self::STATE_SENT,
				self::STATE_SCHEDULED,
				$now
			)
		);
	}

	/**
	 * Setzt den Erinnerungszustand einer Buchung.
	 *
	 * Mit $only_if nur dann, wenn der bisherige Zustand passt. Das alte Feld reminder_sent folgt
	 * dem Zustand (offen 0, sonst 1), damit eine Rueckkehr auf 1.8 keine Erinnerung doppelt schickt.
	 *
	 * @param int         $booking_id Buchungs-ID.
	 * @param string      $state      Neuer Zustand, eine der STATE_-Konstanten.
	 * @param string|null $only_if    Nur aendern, wenn der Zustand bisher so lautet.
	 * @param array       $read       Nur aendern, wenn diese Spalten noch so stehen wie gelesen: reminder_at, start_utc.
	 * @return bool Ob genau diese Buchung geaendert wurde.
	 */
	public static function set_state( $booking_id, $state, $only_if = null, $read = array() ) {
		global $wpdb;

		// reminder_sent ist das Feld von 1.8: 0 heisst dort "Erinnerung noch schicken". Es folgt dem Zustand,
		// damit ein Zurueck auf 1.8 und wieder hoch keine zweite Erinnerung ausloest.
		$fields  = array(
			'reminder_state' => (string) $state,
			'reminder_sent'  => self::STATE_OPEN === $state ? 0 : 1,
		);
		$formats = array( '%s', '%d' );

		$where        = array( 'id' => (int) $booking_id );
		$where_format = array( '%d' );
		if ( null !== $only_if ) {
			$where['reminder_state'] = (string) $only_if;
			$where_format[]          = '%s';
			// Wer beansprucht, um zu verschicken oder einzuplanen, tut das nur fuer eine bestaetigte Buchung.
			// Sonst ginge eine Erinnerung raus, wenn die Absage zwischen Abfrage und Versand kam.
			if ( in_array( $state, array( self::STATE_SENT, self::STATE_SCHEDULED ), true ) && self::STATE_OPEN === $only_if ) {
				$where['status'] = 'confirmed';
				$where_format[]  = '%s';
			}
		}
		foreach ( array( 'reminder_at', 'start_utc' ) as $column ) {
			if ( isset( $read[ $column ] ) && '' !== (string) $read[ $column ] ) {
				$where[ $column ] = (string) $read[ $column ];
				$where_format[]   = '%s';
			}
		}

		$changed = $wpdb->update( FFBooking_Install::table_bookings(), $fields, $where, $formats, $where_format ); // phpcs:ignore WordPress.DB

		return 1 === (int) $changed;
	}

	/**
	 * Rechnet die Erinnerungen eines Termintyps neu, etwa nach geaenderter Erinnerungszeit.
	 *
	 * Gilt fuer alle kuenftigen, bestaetigten Buchungen, die noch nicht erinnert sind:
	 * - offen: neuer Zeitpunkt, bei abgeschalteter Erinnerung aus.
	 * - aus: wird wieder offen, wenn die Erinnerung an ist und der neue Zeitpunkt mehr als
	 *   eine Stunde in der Zukunft liegt (kurzfristige Buchungen bleiben ohne Erinnerung).
	 * - bei Brevo eingeplant: neuer Zeitpunkt, dazu die Aktion ffbooking_reminder_changed,
	 *   damit das Brevo-Paket neu einplant oder loescht. Bei abgeschalteter Erinnerung kommt die
	 *   Aktion auch ohne neuen Zeitpunkt, sonst verschickt Brevo das Eingeplante trotzdem.
	 *   Ist der alte Zeitpunkt schon vorbei, hat Brevo verschickt: Die Buchung wird "verschickt".
	 *
	 * @param int        $event_type_id Termintyp-ID.
	 * @param array|null $event         Termintyp, sonst wird er gelesen.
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

		$now     = ffbooking_now_utc();
		$enabled = FFBooking_Mail_Texts::enabled( 'reminder', $event );
		$minutes = self::reminder_minutes( $event );
		$count   = 0;

		$rows = $wpdb->get_results( // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- eigene Tabelle.
			$wpdb->prepare(
				"SELECT * FROM {$wpdb->prefix}ffbooking_bookings WHERE status = 'confirmed' AND event_type_id = %d AND start_utc > %s AND reminder_state IN (%s, %s, %s)",
				(int) $event_type_id,
				$now->format( 'Y-m-d H:i:s' ),
				self::STATE_OPEN,
				self::STATE_OFF,
				self::STATE_SCHEDULED
			),
			ARRAY_A
		);

		foreach ( (array) $rows as $booking ) {
			$at    = self::reminder_at( $booking['start_utc'], $minutes );
			$state = $booking['reminder_state'];

			// Bei Brevo eingeplant und der alte Zeitpunkt ist vorbei: Brevo hat verschickt.
			// Die Buchung gilt als erinnert, ein neuer Zeitpunkt oeffnet sie nicht noch einmal.
			if ( self::STATE_SCHEDULED === $state && ! empty( $booking['reminder_at'] ) && strtotime( $booking['reminder_at'] . ' UTC' ) <= $now->getTimestamp() ) {
				if ( self::set_state( (int) $booking['id'], self::STATE_SENT, self::STATE_SCHEDULED ) ) {
					$count++;
				}
				continue;
			}

			if ( self::STATE_OPEN === $state && ! $enabled ) {
				$state = self::STATE_OFF;
			} elseif ( self::STATE_OFF === $state && $enabled && $at->getTimestamp() > $now->getTimestamp() + HOUR_IN_SECONDS ) {
				$state = self::STATE_OPEN;
			}

			$fields = array(
				'reminder_at'    => $at->format( 'Y-m-d H:i:s' ),
				'reminder_state' => $state,
				'reminder_sent'  => self::STATE_OPEN === $state ? 0 : 1,
			);
			$changed = $fields['reminder_at'] !== (string) $booking['reminder_at'] || $state !== $booking['reminder_state'];
			// Bei Brevo eingeplant und jetzt abgeschaltet: Der Zeitpunkt bleibt gleich, Brevo muss trotzdem loeschen.
			$drop = self::STATE_SCHEDULED === $state && ! $enabled;
			if ( ! $changed && ! $drop ) {
				continue;
			}

			if ( $changed ) {
				$wpdb->update( FFBooking_Install::table_bookings(), $fields, array( 'id' => (int) $booking['id'] ), array( '%s', '%s', '%d' ), array( '%d' ) ); // phpcs:ignore WordPress.DB
			}
			$count++;

			if ( self::STATE_SCHEDULED === $state ) {
				/**
				 * Eine bei Brevo eingeplante Erinnerung hat einen neuen Zeitpunkt oder ist abgeschaltet.
				 *
				 * @param array $booking Buchung mit neuem reminder_at.
				 * @param array $event   Termintyp.
				 * @param bool  $enabled Ob die Erinnerung fuer diesen Termintyp an ist.
				 */
				do_action( 'ffbooking_reminder_changed', array_merge( $booking, $fields ), $event, $enabled );
			}
		}

		return $count;
	}

	/**
	 * Loescht alte Buchungen und temporaere Dateien.
	 */
	public static function cleanup() {
		global $wpdb;

		$days = (int) ffbooking_get_setting( 'retention_days', 730 );

		if ( $days > 0 ) {
			$cutoff = ffbooking_now_utc()->modify( '-' . $days . ' days' )->format( 'Y-m-d H:i:s' );

			$wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->prefix}ffbooking_bookings WHERE start_utc < %s", $cutoff ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- eigene Tabelle.
		}

		// Der Verlauf geht mit seiner Buchung, auch wenn sie auf einem anderen Weg verschwunden ist.
		FFBooking_History::delete_orphans();

		// Abgelaufene Einladungslinks verlieren ihren Hash, alte Datensaetze verschwinden.
		FFBooking_Invites::cleanup();

		// Reste der Buchungssperre ueber Optionen, die bis Version 1.1.1 genutzt wurde.
		$wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->options} WHERE option_name LIKE %s", $wpdb->esc_like( 'ffbooking_lock_' ) . '%' ) ); // phpcs:ignore WordPress.DB

		$upload = wp_upload_dir();
		$dir    = trailingslashit( $upload['basedir'] ) . 'ffb-tmp';

		if ( is_dir( $dir ) ) {
			foreach ( (array) glob( $dir . '/*.ics' ) as $file ) {
				if ( is_file( $file ) && filemtime( $file ) < time() - DAY_IN_SECONDS ) {
					@unlink( $file ); // phpcs:ignore
				}
			}
		}
	}
}
