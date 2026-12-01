<?php
/**
 * Meldet eine unterbrochene Google-Verbindung: Mail, roter Status, Hinweis im Backend.
 *
 * Anlass: Im November 2026 war die Verbindung auf fines-finest.com mindestens zwei Wochen
 * abgelaufen. Der Einrichtungsstand zeigte weiter "verbunden", niemand bekam Bescheid und
 * niemand konnte buchen. Ab jetzt merkt sich das Plugin jede Stoerung als Vorfall mit Beginn,
 * schreibt beim ersten dauerhaften Fehler genau eine Mail und zeigt im Backend einen roten Hinweis,
 * bis die Verbindung wieder steht.
 *
 * Zwei Arten von Stoerungen:
 * - dauerhaft (expired, client): Google hat die Verbindung beendet oder kennt den Client nicht mehr.
 *   Das behebt nur ein Mensch. Mail beim ersten Fehler.
 * - voruebergehend (outage): Google antwortet mit 5xx oder ist nicht erreichbar. Das behebt sich meist
 *   selbst. Mail erst, wenn es laenger als OUTAGE_GRACE dauert.
 *
 * Die Entscheidungen stehen in reinen Funktionen mit $now, damit Tests sie ohne WordPress pruefen.
 *
 * @package FinesFinestBooking
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Vorfall merken, Mail einmal schicken, Entwarnung, Hinweise im Backend.
 */
class FFBooking_Google_Alert {

	const OPTION      = 'ffbooking_google_alert';
	const LOCK_OPTION = 'ffbooking_google_alert_lock';

	/**
	 * So lange darf Google voruebergehend ausfallen, bevor eine Mail kommt.
	 */
	const OUTAGE_GRACE = 6 * HOUR_IN_SECONDS;

	/**
	 * Kam so lange kein neuer Fehler, gilt ein voruebergehender Ausfall nicht mehr als laufend.
	 */
	const OUTAGE_STALE = 2 * HOUR_IN_SECONDS;

	/**
	 * Nach so langer Zeit ohne Behebung kommt eine einzige Erinnerung. 0 schaltet sie ab (Filter).
	 */
	const REMINDER_AFTER = 3 * DAY_IN_SECONDS;

	/**
	 * Eine Sperre, die aelter ist, stammt von einem abgebrochenen Aufruf und wird uebergangen.
	 */
	const LOCK_TTL = 10 * MINUTE_IN_SECONDS;

	/**
	 * Hooks registrieren.
	 */
	public static function init() {
		add_action( FFBooking_Cron::HOOK_REMINDERS, array( __CLASS__, 'cron_check' ), 20 );

		if ( is_admin() ) {
			add_action( 'admin_notices', array( __CLASS__, 'admin_notice' ) );
		}
	}

	/**
	 * Ordnet einen Fehler einer Art zu.
	 *
	 * @param array|null $info Fehlerangaben wie aus FFBooking_Google::parse(), null bei einem Netzfehler ohne Antwort.
	 * @return string expired, client, outage oder leer (kein Vorfall, etwa ein falscher Kalender).
	 */
	public static function classify( $info ) {
		if ( null === $info ) {
			return 'outage';
		}

		$info   = is_array( $info ) ? $info : array();
		$status = isset( $info['status'] ) ? (int) $info['status'] : 0;
		$oauth  = isset( $info['oauth'] ) ? (string) $info['oauth'] : '';

		if ( 'invalid_grant' === $oauth ) {
			return 'expired';
		}
		if ( 'invalid_client' === $oauth ) {
			return 'client';
		}
		if ( $status >= 500 || 429 === $status ) {
			return 'outage';
		}

		return '';
	}

	/**
	 * Ist die Art dauerhaft, also nur von einem Menschen zu beheben?
	 *
	 * @param string $kind Art.
	 * @return bool
	 */
	public static function is_permanent( $kind ) {
		return in_array( $kind, array( 'expired', 'client' ), true );
	}

	/**
	 * Naechster Stand des Vorfalls nach einem Fehler.
	 *
	 * Ein dauerhafter Fehler verdraengt einen voruebergehenden. Ein voruebergehender Fehler
	 * aendert an einem dauerhaften Vorfall nichts ausser der Zeit des letzten Fehlers.
	 *
	 * @param array|null $state  Bisheriger Stand oder null.
	 * @param string     $kind   Art des neuen Fehlers.
	 * @param string     $detail Meldung von Google, kurz.
	 * @param int        $now    Jetzt.
	 * @return array
	 */
	public static function next_state( $state, $kind, $detail, $now ) {
		$neu = array(
			'kind'        => $kind,
			'since'       => (int) $now,
			'last'        => (int) $now,
			'count'       => 1,
			'detail'      => (string) $detail,
			'mailed'      => 0,
			'mail_failed' => 0,
			'reminded'    => 0,
			'delivered'   => 0,
		);

		if ( ! is_array( $state ) || empty( $state['kind'] ) ) {
			return $neu;
		}

		$state = array_merge( $neu, $state );

		if ( 'outage' === $state['kind'] && self::is_permanent( $kind ) ) {
			return $neu;
		}

		// Ein alter voruebergehender Ausfall, der laengst vorbei ist: neu zaehlen.
		if ( 'outage' === $state['kind'] && 'outage' === $kind && (int) $now - (int) $state['last'] > self::OUTAGE_STALE && ! $state['mailed'] ) {
			return $neu;
		}

		if ( $state['kind'] === $kind ) {
			$state['detail'] = (string) $detail;
		}
		$state['last']  = (int) $now;
		$state['count'] = (int) $state['count'] + 1;

		return $state;
	}

	/**
	 * Welche Mail ist jetzt faellig?
	 *
	 * @param array|null $state    Stand des Vorfalls.
	 * @param int        $now      Jetzt.
	 * @param int        $reminder Abstand der Erinnerung in Sekunden, 0 = keine.
	 * @return string first, reminder oder leer.
	 */
	public static function due_mail( $state, $now, $reminder = self::REMINDER_AFTER ) {
		if ( ! is_array( $state ) || empty( $state['kind'] ) ) {
			return '';
		}

		$now = (int) $now;

		if ( empty( $state['mailed'] ) ) {
			if ( self::is_permanent( $state['kind'] ) ) {
				return 'first';
			}
			if ( 'outage' === $state['kind'] && $now - (int) $state['since'] >= self::OUTAGE_GRACE && $now - (int) $state['last'] <= self::OUTAGE_STALE ) {
				return 'first';
			}

			return '';
		}

		if ( $reminder > 0 && self::is_permanent( $state['kind'] ) && empty( $state['reminded'] ) && $now - (int) $state['mailed'] >= (int) $reminder ) {
			return 'reminder';
		}

		return '';
	}

	/**
	 * Soll das Backend den Vorfall zeigen?
	 *
	 * Dauerhafte Stoerungen sofort, voruebergehende erst nach der Schonfrist und nur, solange sie laufen.
	 *
	 * @param array|null $state Stand des Vorfalls.
	 * @param int        $now   Jetzt.
	 * @return bool
	 */
	public static function is_visible( $state, $now ) {
		if ( ! is_array( $state ) || empty( $state['kind'] ) ) {
			return false;
		}
		if ( self::is_permanent( $state['kind'] ) ) {
			return true;
		}

		return (int) $now - (int) $state['since'] >= self::OUTAGE_GRACE && (int) $now - (int) $state['last'] <= self::OUTAGE_STALE;
	}

	/**
	 * Gespeicherter Vorfall.
	 *
	 * @return array|null
	 */
	public static function state() {
		$state = get_option( self::OPTION );

		return ( is_array( $state ) && ! empty( $state['kind'] ) ) ? $state : null;
	}

	/**
	 * Vorfall, den das Backend gerade zeigen soll, nur bei bestehender Verbindung.
	 *
	 * @return array|null
	 */
	public static function visible() {
		$state = self::state();

		return ( FFBooking_Google::is_connected() && self::is_visible( $state, time() ) ) ? $state : null;
	}

	/**
	 * Ein Fehler der Google-Anbindung ist aufgetreten.
	 *
	 * Wird aus FFBooking_Google aufgerufen, beim Erneuern des Tokens und bei jedem API-Aufruf.
	 *
	 * @param WP_Error $error Fehler.
	 */
	public static function record_error( $error ) {
		if ( ! is_wp_error( $error ) ) {
			return;
		}

		$info = $error->get_error_data();
		if ( is_array( $info ) ) {
			$kind = self::classify( $info );
		} elseif ( 0 === strpos( (string) $error->get_error_code(), 'ffbooking_' ) ) {
			// Eigene Fehler ohne Antwort von Google, etwa "nicht verbunden": kein Vorfall.
			return;
		} else {
			// Ein WP_Error von wp_remote_*() selbst (Zeitlimit, DNS, Verbindung) hat keine Angaben von Google.
			$kind = self::classify( null );
		}
		if ( '' === $kind ) {
			return;
		}

		$detail = is_array( $info ) && ! empty( $info['message'] ) ? (string) $info['message'] : $error->get_error_message();
		$state  = self::next_state( self::state(), $kind, mb_substr( wp_strip_all_tags( $detail ), 0, 300 ), time() );
		update_option( self::OPTION, $state, true );

		self::maybe_mail( $state );
	}

	/**
	 * Soll nach dem Ende des Vorfalls eine Entwarnung kommen?
	 *
	 * Nur wenn vorher eine Stoerungsmail (erste oder Erinnerung) vom Mailversand angenommen wurde.
	 * Ohne Stoerungsmail endet der Vorfall still, eine Entwarnung ohne Warnung wuerde nur verwirren.
	 *
	 * @param array|null $state Der beendete Vorfall.
	 * @return bool
	 */
	public static function wants_all_clear( $state ) {
		return is_array( $state ) && ! empty( $state['delivered'] );
	}

	/**
	 * Google hat erfolgreich geantwortet: Vorfall beenden, nach einer Stoerungsmail mit Entwarnung.
	 *
	 * Wird bei jedem erfolgreichen Aufruf gerufen. Ohne Vorfall kostet das nur ein get_option().
	 */
	public static function record_success() {
		$state = self::state();
		if ( ! $state ) {
			return;
		}

		// delete_option() meldet nur dem Aufruf true, der die Option wirklich entfernt hat.
		// Laufen zwei erfolgreiche Aufrufe gleichzeitig, schickt so nur einer die Entwarnung.
		if ( ! delete_option( self::OPTION ) ) {
			return;
		}
		delete_option( self::LOCK_OPTION );

		/**
		 * Filtert, ob nach einer Stoerungsmail eine Entwarnung kommt.
		 *
		 * @param bool  $send  Standard true. false schaltet die Entwarnung ab.
		 * @param array $state Der beendete Vorfall.
		 */
		if ( self::wants_all_clear( $state ) && apply_filters( 'ffbooking_google_alert_all_clear', true, $state ) ) {
			FFBooking_Mailer::send_google_alert( 'all_clear', $state );
		}
	}

	/**
	 * Schickt die faellige Mail, mit Sperre gegen doppelten Versand bei gleichzeitigen Aufrufen.
	 *
	 * @param array $state Stand des Vorfalls.
	 */
	protected static function maybe_mail( $state ) {
		/**
		 * Filtert den Abstand der einen Erinnerungsmail bei einer dauerhaften Stoerung.
		 *
		 * @param int $seconds Sekunden nach der ersten Mail, Standard drei Tage. 0 schaltet die Erinnerung ab.
		 */
		$reminder = (int) apply_filters( 'ffbooking_google_alert_reminder', self::REMINDER_AFTER );
		$art      = self::due_mail( $state, time(), $reminder );
		if ( '' === $art ) {
			return;
		}

		// add_option() schlaegt fehl, wenn der Name schon existiert. Das macht die Sperre atomar.
		if ( ! add_option( self::LOCK_OPTION, time(), '', false ) ) {
			$seit = (int) get_option( self::LOCK_OPTION, 0 );
			if ( time() - $seit < self::LOCK_TTL ) {
				return;
			}
			update_option( self::LOCK_OPTION, time(), false );
		}

		// Frisch lesen: Ein anderer Aufruf kann die Mail inzwischen verschickt haben.
		$frisch = self::state();
		if ( ! $frisch || '' === self::due_mail( $frisch, time(), $reminder ) ) {
			delete_option( self::LOCK_OPTION );
			return;
		}

		$gesendet = FFBooking_Mailer::send_google_alert( $art, $frisch );

		if ( 'first' === $art ) {
			// Auch bei einem Fehlschlag gilt die Mail als versucht. Sonst versuchte jeder Seitenaufruf es neu.
			$frisch['mailed']      = time();
			$frisch['mail_failed'] = $gesendet ? 0 : 1;
		} else {
			$frisch['reminded'] = time();
		}
		if ( $gesendet ) {
			$frisch['delivered'] = 1;
		}
		update_option( self::OPTION, $frisch, true );
		delete_option( self::LOCK_OPTION );

		if ( ! $gesendet ) {
			FFBooking_Google::log( __( 'The email about the interrupted Google connection could not be sent. Check email sending in the settings.', 'fines-finest-booking' ) );
		}
	}

	/**
	 * Stuendliche Pruefung, auch ohne Besuch auf der Buchungsseite.
	 *
	 * Ohne sie faellt eine beendete Verbindung erst auf, wenn jemand buchen will.
	 */
	public static function cron_check() {
		if ( ! FFBooking_Google::is_connected() ) {
			return;
		}

		// Ein echter Aufruf: Er erneuert bei Bedarf das Token und meldet Erfolg oder Fehler selbst.
		FFBooking_Google::get_calendars( true );

		$state = self::state();
		if ( $state ) {
			self::maybe_mail( $state );
		}
	}

	/**
	 * Lesbarer Zeitpunkt in der Zeitzone der Website.
	 *
	 * @param int $timestamp Zeitstempel.
	 * @return string
	 */
	public static function format_time( $timestamp ) {
		return wp_date( get_option( 'date_format' ) . ', ' . get_option( 'time_format' ), (int) $timestamp );
	}

	/**
	 * Erklaerung des Vorfalls in einfachen Worten.
	 *
	 * @param array $state Stand des Vorfalls.
	 * @return array text, link, link_text wie bei FFBooking_Google_Check::explain_error().
	 */
	public static function explain( $state ) {
		if ( 'expired' === $state['kind'] ) {
			return FFBooking_Google_Check::explain_error( array( 'oauth' => 'invalid_grant' ) );
		}
		if ( 'client' === $state['kind'] ) {
			return FFBooking_Google_Check::explain_error( array( 'oauth' => 'invalid_client' ) );
		}

		return array(
			'kind'      => 'outage',
			'text'      => __( 'Google does not answer or reports an error on its side. This usually fixes itself. If it lasts until tomorrow, check the connection in the settings.', 'fines-finest-booking' ),
			'link'      => '',
			'link_text' => '',
		);
	}

	/**
	 * Roter Hinweis oben auf den Seiten des Plugins, im Dashboard und in der Pluginliste.
	 *
	 * Auf der Einstellungsseite nicht: Dort stehen der rote Einrichtungsstand und der Hinweis im Reiter Google.
	 */
	public static function admin_notice() {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}

		$screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
		$id     = $screen ? (string) $screen->id : '';
		$seite  = ( false !== strpos( $id, 'ffbooking-' ) ) || in_array( $id, array( 'dashboard', 'plugins' ), true );
		if ( ! $seite || false !== strpos( $id, 'ffbooking-settings' ) ) {
			return;
		}

		$state = self::visible();
		if ( ! $state ) {
			return;
		}

		$dauerhaft = self::is_permanent( $state['kind'] );
		$erklaer   = self::explain( $state );
		$link      = admin_url( 'admin.php?page=ffbooking-settings#ffb-google' );
		$an        = (string) ffbooking_get_setting( 'notify_email', get_option( 'admin_email' ) );
		?>
		<div class="notice <?php echo $dauerhaft ? 'notice-error' : 'notice-warning'; ?>">
			<p>
				<strong>
				<?php
				if ( $dauerhaft ) {
					/* translators: %s: date and time when the connection stopped working */
					echo esc_html( sprintf( __( 'Fines Finest Booking: The connection to Google Calendar has been interrupted since %s. Nobody can book until you fix it.', 'fines-finest-booking' ), self::format_time( $state['since'] ) ) );
				} else {
					/* translators: %s: date and time when Google stopped answering */
					echo esc_html( sprintf( __( 'Fines Finest Booking: Google has not been answering reliably since %s. While this lasts, no appointments are offered.', 'fines-finest-booking' ), self::format_time( $state['since'] ) ) );
				}
				?>
				</strong>
				<?php echo esc_html( $erklaer['text'] ); ?>
			</p>
			<p>
				<?php
				if ( ! empty( $state['mailed'] ) && empty( $state['mail_failed'] ) ) {
					/* translators: 1: email address, 2: date and time */
					echo esc_html( sprintf( __( 'An email about this went to %1$s on %2$s.', 'fines-finest-booking' ), $an, self::format_time( $state['mailed'] ) ) ) . ' ';
				} elseif ( ! empty( $state['mail_failed'] ) ) {
					/* translators: %s: email address */
					echo esc_html( sprintf( __( 'The email about this to %s could not be sent. Check email sending in the settings.', 'fines-finest-booking' ), $an ) ) . ' ';
				}
				?>
				<a class="button button-primary" href="<?php echo esc_url( $link ); ?>"><?php esc_html_e( 'Fix it now', 'fines-finest-booking' ); ?></a>
			</p>
		</div>
		<?php
	}
}
