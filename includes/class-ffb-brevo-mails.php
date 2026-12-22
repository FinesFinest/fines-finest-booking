<?php
/**
 * Brevo-Vorlagen fuer die fuenf Mails an die Endkund*in: Auswahl, Versand mit Rueckfall,
 * eingeplante Erinnerung und Startvorlagen.
 *
 * @package FinesFinestBooking
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Versand ueber Brevo-Vorlagen.
 *
 * Gewaehlt wird je Mail, global und je Termintyp. Ohne gespeicherten Brevo-Schluessel ist hier
 * alles aus und die Plugin-Mail geht raus. Scheitert Brevo, geht ebenfalls die Plugin-Mail raus.
 */
class FFBooking_Brevo_Mails {

	const API = 'https://api.brevo.com/v3';

	/**
	 * Gewaehlte Vorlagen: global => [ Mail => ID ], events => [ Termintyp-ID => [ Mail => ID ] ].
	 * Beim Termintyp heisst ein fehlender Eintrag "wie global", 0 heisst Plugin-Mail.
	 */
	const OPTION = 'ffbooking_brevo_templates';

	/**
	 * Letzter Fehler beim Versand ueber Brevo, fuer den gelben Hinweis. Leer, sobald es wieder klappt.
	 */
	const STATUS_OPTION = 'ffbooking_brevo_mail_status';

	/**
	 * Eingeplante Erinnerungen, die Brevo noch loeschen muss, weil das erste Loeschen scheiterte.
	 */
	const PENDING_OPTION = 'ffbooking_brevo_pending_deletes';

	/**
	 * Nach einem Fehler 15 Minuten lang gar nicht erst Brevo versuchen.
	 */
	const PAUSE_TRANSIENT = 'ffbooking_brevo_pause';

	/**
	 * Hoechstens einmal je Stunde das Loeschen wiederholen.
	 */
	const RETRY_TRANSIENT = 'ffbooking_brevo_retry_deletes';

	/**
	 * Hoechstens so viele Eintraege der Loeschliste je Lauf.
	 */
	const DELETE_BATCH = 10;

	/**
	 * Erinnerungen plant das Plugin bei Brevo ein, sobald der Versand hoechstens so weit entfernt ist.
	 */
	const SCHEDULE_WINDOW = 72 * HOUR_IN_SECONDS;

	/**
	 * Zeitueberschreitung beim Versand, damit das Buchungsformular nicht haengt.
	 */
	const TIMEOUT = 5;

	/**
	 * Zeitueberschreitung fuer Mails, die sofort rausgehen (Bestaetigung, Verschoben, Absage, faellige Erinnerung).
	 * Etwas laenger: Antwortet Brevo erst nach Ablauf, hat es die Mail oft trotzdem angenommen, und die
	 * Plugin-Mail geht zusaetzlich raus. Jede Sekunde mehr macht diese doppelte Mail seltener.
	 */
	const SEND_TIMEOUT = 8;

	/**
	 * Markiert eine Erinnerung, die Brevo nicht einplanen wollte. Der Cron verschickt sie dann zum Zeitpunkt.
	 */
	const REJECTED = 'rejected';

	/**
	 * Kennung fuer eine Erinnerung, die Brevo angenommen hat, ohne eine Kennung zu nennen. Loeschen bei Brevo
	 * geht damit nicht (404 gilt als erledigt), die Buchung bleibt aber sauber auf "eingeplant".
	 */
	const NO_REF = 'accepted-without-id';

	/**
	 * Mails, fuer die es eine Brevo-Vorlage geben kann. Die Mails an die Betreiber*in bleiben Plugin-Mails.
	 */
	const KEYS = array( 'confirmation', 'reminder', 'rescheduled', 'cancellation', 'followup' );

	/**
	 * Diese Vorlagen muessen den Absage-Link enthalten.
	 */
	const NEEDS_CANCEL_LINK = array( 'confirmation', 'reminder', 'rescheduled' );

	/**
	 * Hooks registrieren. Laeuft nur, wenn die Tabellen stehen.
	 */
	public static function init() {
		add_filter( 'ffbooking_mail_transport', array( __CLASS__, 'transport' ), 10, 5 );
		add_action( 'ffbooking_booking_ready', array( __CLASS__, 'on_created' ), 10, 2 );
		add_action( 'ffbooking_booking_cancelled', array( __CLASS__, 'on_cancelled' ), 10, 2 );
		add_action( 'ffbooking_booking_rescheduled', array( __CLASS__, 'on_rescheduled' ), 10, 2 );
		add_action( 'ffbooking_reminder_changed', array( __CLASS__, 'on_reminder_changed' ), 10, 3 );
		// Vor dem Versand der faelligen Erinnerungen, die Reihenfolge ist aber egal: Eingeplant wird nur Kuenftiges.
		add_action( FFBooking_Cron::HOOK_REMINDERS, array( __CLASS__, 'cron' ), 5 );
		add_action( 'ffbooking_mail_card_after_mode', array( __CLASS__, 'render_card' ), 10, 3 );
		// Paket 2 speichert die Karten im Formular der Einstellungen bzw. des Termintyps und meldet das hier.
		add_action( 'ffbooking_mail_texts_saved', array( __CLASS__, 'save_from_form' ), 10, 1 );
		// Paket 2 fragt hier nach: Hinweis zu WP-Cron beim Erinnerungsfeld, Zeile "E-Mails" im Einrichtungsstand.
		add_filter( 'ffbooking_reminder_via_brevo', array( __CLASS__, 'filter_reminder_via_brevo' ), 10, 2 );
		add_filter( 'ffbooking_mail_brevo_count', array( __CLASS__, 'filter_brevo_count' ) );

		if ( is_admin() ) {
			add_action( 'wp_ajax_ffbooking_brevo_template', array( __CLASS__, 'ajax' ) );
			add_action( 'admin_enqueue_scripts', array( __CLASS__, 'assets' ), 20 );
			add_action( 'admin_notices', array( __CLASS__, 'admin_notice' ) );
		}
	}

	/*
	 * ------------------------------------------------------------------
	 * Auswahl speichern und lesen
	 * ------------------------------------------------------------------
	 */

	/**
	 * Gespeicherte Auswahl, bereinigt.
	 *
	 * @return array global und events.
	 */
	public static function choices() {
		$raw = get_option( self::OPTION, array() );
		$raw = is_array( $raw ) ? $raw : array();

		$out = array(
			'global' => array(),
			'events' => array(),
		);
		foreach ( self::KEYS as $key ) {
			if ( isset( $raw['global'][ $key ] ) && (int) $raw['global'][ $key ] > 0 ) {
				$out['global'][ $key ] = (int) $raw['global'][ $key ];
			}
		}
		foreach ( (array) ( isset( $raw['events'] ) ? $raw['events'] : array() ) as $id => $list ) {
			if ( (int) $id <= 0 || ! is_array( $list ) ) {
				continue;
			}
			foreach ( self::KEYS as $key ) {
				if ( isset( $list[ $key ] ) && (int) $list[ $key ] >= 0 ) {
					$out['events'][ (int) $id ][ $key ] = (int) $list[ $key ];
				}
			}
		}

		return $out;
	}

	/**
	 * Gespeicherte Auswahl fuer eine Stelle, ohne Vererbung.
	 *
	 * @param string $key           Mail-Schluessel.
	 * @param int    $event_type_id 0 heisst global.
	 * @return int|null Vorlagen-ID, 0 fuer Plugin-Mail, null fuer "wie global" (nur beim Termintyp).
	 */
	public static function choice( $key, $event_type_id = 0 ) {
		$choices = self::choices();
		if ( (int) $event_type_id <= 0 ) {
			return isset( $choices['global'][ $key ] ) ? $choices['global'][ $key ] : 0;
		}

		return isset( $choices['events'][ (int) $event_type_id ][ $key ] ) ? $choices['events'][ (int) $event_type_id ][ $key ] : null;
	}

	/**
	 * Uebernimmt die Vorlagenwahl eines Termintyps fuer einen anderen, etwa beim Duplizieren.
	 * Ohne eigene Wahl an der Quelle bleibt das Ziel bei "wie global".
	 *
	 * @param int $from Quelle.
	 * @param int $to   Ziel.
	 * @return bool Ob etwas kopiert wurde.
	 */
	public static function copy_choices( $from, $to ) {
		$from = (int) $from;
		$to   = (int) $to;
		$raw  = get_option( self::OPTION, array() );
		if ( $from <= 0 || $to <= 0 || $from === $to || ! is_array( $raw ) || empty( $raw['events'][ $from ] ) || ! is_array( $raw['events'][ $from ] ) ) {
			return false;
		}

		$raw['events'][ $to ] = $raw['events'][ $from ];
		update_option( self::OPTION, $raw, false );

		return true;
	}

	/**
	 * Wirksame Vorlage einer Mail: Termintyp vor global. 0 heisst Plugin-Mail.
	 *
	 * Ohne Brevo-Schluessel immer 0, auch wenn noch eine Auswahl gespeichert ist.
	 *
	 * @param string    $key   Mail-Schluessel.
	 * @param array|int $event Termintyp oder seine ID.
	 * @return int
	 */
	public static function template_for( $key, $event = 0 ) {
		if ( ! in_array( $key, self::KEYS, true ) || ! FFBooking_Brevo::is_configured() ) {
			return 0;
		}

		$id = is_array( $event ) ? ( isset( $event['id'] ) ? (int) $event['id'] : 0 ) : (int) $event;
		if ( $id > 0 ) {
			$own = self::choice( $key, $id );
			if ( null !== $own ) {
				return (int) $own;
			}
		}

		return (int) self::choice( $key, 0 );
	}

	/**
	 * Filter ffbooking_reminder_via_brevo: Verschickt Brevo die Erinnerung dieses Termintyps?
	 *
	 * @param bool $via_brevo Bisheriger Wert.
	 * @param int  $event_id  Termintyp-ID, 0 fuer einen neuen (erbt die globale Einstellung).
	 * @return bool
	 */
	public static function filter_reminder_via_brevo( $via_brevo, $event_id = 0 ) {
		return self::template_for( 'reminder', (int) $event_id ) > 0;
	}

	/**
	 * Filter ffbooking_mail_brevo_count: Wie viele Mails gehen nach der globalen Einstellung ueber eine Brevo-Vorlage?
	 *
	 * @param int $count Bisheriger Wert.
	 * @return int
	 */
	public static function filter_brevo_count( $count = 0 ) {
		$count = 0;
		foreach ( self::KEYS as $key ) {
			if ( self::template_for( $key, 0 ) > 0 ) {
				$count++;
			}
		}

		return $count;
	}

	/**
	 * Ist fuer die Erinnerung irgendwo eine Brevo-Vorlage gewaehlt? Spart dem Cron die Abfrage.
	 *
	 * @return bool
	 */
	public static function any_reminder_template() {
		if ( ! FFBooking_Brevo::is_configured() ) {
			return false;
		}
		$choices = self::choices();
		if ( ! empty( $choices['global']['reminder'] ) ) {
			return true;
		}
		foreach ( $choices['events'] as $list ) {
			if ( ! empty( $list['reminder'] ) ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Speichert eine Auswahl. Vorlagen fuer Bestaetigung, Erinnerung und Verschoben muessen den
	 * Absage-Link enthalten, sonst bleibt die alte Auswahl stehen.
	 *
	 * @param string     $key           Mail-Schluessel.
	 * @param int        $event_type_id 0 heisst global.
	 * @param int|string $value         Vorlagen-ID, 0 fuer Plugin-Mail, 'inherit' fuer "wie global".
	 * @return true|WP_Error
	 */
	public static function save_choice( $key, $event_type_id, $value ) {
		if ( ! in_array( $key, self::KEYS, true ) ) {
			return new WP_Error( 'ffbooking_brevo_key', __( 'This email cannot use a Brevo template.', 'fines-finest-booking' ) );
		}

		$event_type_id = max( 0, (int) $event_type_id );
		$inherit       = 'inherit' === $value;
		$id            = $inherit ? 0 : max( 0, (int) $value );

		if ( $inherit && 0 === $event_type_id ) {
			return new WP_Error( 'ffbooking_brevo_inherit', __( 'The global setting cannot inherit from anything.', 'fines-finest-booking' ) );
		}

		if ( $id > 0 ) {
			$check = self::check_template( $key, $id );
			if ( is_wp_error( $check ) ) {
				return $check;
			}
		}

		$raw = get_option( self::OPTION, array() );
		$raw = is_array( $raw ) ? $raw : array();

		if ( 0 === $event_type_id ) {
			if ( $id > 0 ) {
				$raw['global'][ $key ] = $id;
			} else {
				unset( $raw['global'][ $key ] );
			}
		} elseif ( $inherit ) {
			unset( $raw['events'][ $event_type_id ][ $key ] );
			if ( empty( $raw['events'][ $event_type_id ] ) ) {
				unset( $raw['events'][ $event_type_id ] );
			}
		} else {
			$raw['events'][ $event_type_id ][ $key ] = $id;
		}

		$before = 'reminder' === $key ? self::choices() : array();
		update_option( self::OPTION, $raw, false );

		if ( 'reminder' === $key && self::choices() !== $before ) {
			self::replan_scheduled( $event_type_id );
		}

		return true;
	}

	/**
	 * Die Vorlage der Erinnerung hat sich geaendert: Was bei Brevo eingeplant ist, traegt noch die alte.
	 * Betroffene Buchungen bei Brevo loeschen und mit der neuen Wahl neu einplanen. Steht die Wahl jetzt
	 * auf Plugin-Mail, bleiben sie offen und der Cron verschickt selbst.
	 *
	 * @param int $event_type_id Geaenderte Stelle, 0 heisst global (gilt fuer Termintypen ohne eigene Wahl).
	 * @return int Anzahl neu geplanter Buchungen.
	 */
	public static function replan_scheduled( $event_type_id = 0 ) {
		global $wpdb;

		if ( ! FFBooking_Brevo::is_configured() ) {
			return 0;
		}

		$rows = $wpdb->get_results( // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- eigene Tabelle.
			$wpdb->prepare(
				"SELECT * FROM {$wpdb->prefix}ffbooking_bookings WHERE status = 'confirmed' AND reminder_state = %s AND reminder_at > %s ORDER BY reminder_at ASC LIMIT %d",
				FFBooking_Cron::STATE_SCHEDULED,
				ffbooking_now_utc()->format( 'Y-m-d H:i:s' ),
				200
			),
			ARRAY_A
		);

		$count = 0;
		foreach ( (array) $rows as $booking ) {
			$id = (int) $booking['event_type_id'];
			if ( (int) $event_type_id > 0 ? $id !== (int) $event_type_id : null !== self::choice( 'reminder', $id ) ) {
				continue; // Anderer Termintyp, oder global geaendert und der Termintyp hat eine eigene Wahl.
			}
			$event = FFBooking_Event_Types::get( $id );
			if ( ! $event ) {
				continue;
			}
			self::on_reminder_changed( $booking, $event, FFBooking_Mail_Texts::enabled( 'reminder', $event ) );
			$count++;
		}

		return $count;
	}

	/**
	 * Prueft eine Vorlage bei Brevo: vorhanden, aktiv und, wo noetig, mit Absage-Link.
	 *
	 * @param string $key Mail-Schluessel.
	 * @param int    $id  Vorlagen-ID.
	 * @return true|WP_Error
	 */
	public static function check_template( $key, $id ) {
		$result = self::request( 'GET', '/smtp/templates/' . (int) $id, null, 15 );
		if ( is_wp_error( $result ) ) {
			return $result;
		}

		if ( 404 === $result['status'] ) {
			return new WP_Error( 'ffbooking_brevo_template_missing', __( 'Brevo does not know this template. It may have been deleted. Reload the list and pick another one.', 'fines-finest-booking' ) );
		}
		if ( $result['status'] < 200 || $result['status'] >= 300 ) {
			return self::http_error( $result );
		}

		$template = $result['body'];
		if ( isset( $template['isActive'] ) && ! $template['isActive'] ) {
			return new WP_Error( 'ffbooking_brevo_template_inactive', __( 'This template is not active in Brevo. Activate it in Brevo first, then pick it here.', 'fines-finest-booking' ) );
		}

		if ( in_array( $key, self::NEEDS_CANCEL_LINK, true ) && ! self::has_cancel_link( isset( $template['htmlContent'] ) ? $template['htmlContent'] : '' ) ) {
			return new WP_Error( 'ffbooking_brevo_template_no_cancel', __( 'Not saved: the template has no cancellation link. Add {{ params.ABSAGE_LINK }} to the template in Brevo, for example as a link "Cancel appointment". Without it nobody could cancel from this email.', 'fines-finest-booking' ) );
		}

		return true;
	}

	/**
	 * Steht der Absage-Link in der Vorlage? Erlaubt Leerzeichen und Filter wie {{ params.ABSAGE_LINK | default:'' }}.
	 *
	 * @param string $html Inhalt der Vorlage.
	 * @return bool
	 */
	public static function has_cancel_link( $html ) {
		return (bool) preg_match( '/\{\{\s*params\.ABSAGE_LINK\b/', (string) $html );
	}

	/*
	 * ------------------------------------------------------------------
	 * Vorlagen aus dem Konto
	 * ------------------------------------------------------------------
	 */

	/**
	 * Aktive Vorlagen des Kontos, 10 Minuten zwischengespeichert.
	 *
	 * @param bool $force Zwischenspeicher uebergehen ("Neu laden").
	 * @return array|WP_Error ID => [ name, subject ].
	 */
	public static function templates( $force = false ) {
		if ( ! FFBooking_Brevo::is_configured() ) {
			return new WP_Error( 'ffbooking_brevo_off', __( 'No API key saved.', 'fines-finest-booking' ) );
		}

		$cache = self::cache_key();
		if ( ! $force ) {
			$cached = get_transient( $cache );
			if ( is_array( $cached ) ) {
				return $cached;
			}
			// Brevo war eben nicht erreichbar: Die naechste Karte fragt nicht gleich wieder 15 Sekunden lang.
			$failed = get_transient( $cache . '_err' );
			if ( is_string( $failed ) && '' !== $failed ) {
				return new WP_Error( 'ffbooking_brevo_unreachable', $failed );
			}
		}

		$result = self::request( 'GET', '/smtp/templates?templateStatus=true&limit=1000&offset=0&sort=desc', null, 15 );
		if ( ! is_wp_error( $result ) && ( $result['status'] < 200 || $result['status'] >= 300 ) ) {
			$result = self::http_error( $result );
		}
		if ( is_wp_error( $result ) ) {
			set_transient( $cache . '_err', $result->get_error_message(), MINUTE_IN_SECONDS );
			return $result;
		}
		delete_transient( $cache . '_err' );

		$list = array();
		foreach ( (array) ( isset( $result['body']['templates'] ) ? $result['body']['templates'] : array() ) as $template ) {
			if ( ! isset( $template['id'] ) ) {
				continue;
			}
			if ( isset( $template['isActive'] ) && ! $template['isActive'] ) {
				continue;
			}
			$list[ (int) $template['id'] ] = array(
				'name'    => isset( $template['name'] ) ? (string) $template['name'] : '',
				'subject' => isset( $template['subject'] ) ? (string) $template['subject'] : '',
			);
		}

		set_transient( $cache, $list, 10 * MINUTE_IN_SECONDS );

		return $list;
	}

	/**
	 * Name des Zwischenspeichers, je Schluessel ein eigener.
	 *
	 * @return string
	 */
	protected static function cache_key() {
		return 'ffbooking_brevo_tpl_' . substr( md5( (string) ffbooking_get_setting( 'brevo_api_key' ) ), 0, 12 );
	}

	/**
	 * Legt eine Startvorlage im Konto an: Aufbau der Plugin-Mail, Farben und Logo aus dem Design-Reiter,
	 * alle Platzhalter der Mail.
	 *
	 * @param string $key Mail-Schluessel.
	 * @return int|WP_Error ID der neuen Vorlage.
	 */
	public static function create_start_template( $key ) {
		if ( ! in_array( $key, self::KEYS, true ) ) {
			return new WP_Error( 'ffbooking_brevo_key', __( 'This email cannot use a Brevo template.', 'fines-finest-booking' ) );
		}
		if ( ! FFBooking_Brevo::is_configured() ) {
			return new WP_Error( 'ffbooking_brevo_off', __( 'No API key saved.', 'fines-finest-booking' ) );
		}

		self::$reused = false;

		// Die Vorlage geht an die Kund*innen: Texte in der Sprache der Website, nicht in der Profilsprache
		// der Person, die gerade im Backend klickt.
		$switched = false;
		if ( function_exists( 'switch_to_locale' ) && function_exists( 'determine_locale' ) && function_exists( 'get_locale' ) && determine_locale() !== get_locale() ) {
			$switched = switch_to_locale( get_locale() );
		}
		try {
			$texts = FFBooking_Mail_Texts::defaults( $key );
			/* translators: %s: name of the email, e.g. "Confirmation" */
			$name    = sprintf( __( 'Fines Finest Booking: %s', 'fines-finest-booking' ), FFBooking_Mail_Texts::label( $key ) );
			$subject = self::to_params( $texts['subject'] );
			$html    = self::start_template_html( $key );
		} finally {
			if ( $switched && function_exists( 'restore_previous_locale' ) ) {
				restore_previous_locale();
			}
		}

		// Gibt es die Startvorlage in Brevo schon, nimmt das Plugin sie. Sonst legte jeder Klick eine weitere an.
		$existing = self::templates( true );
		if ( is_array( $existing ) ) {
			foreach ( $existing as $id => $template ) {
				if ( $name === $template['name'] ) {
					self::$reused = true;
					return (int) $id;
				}
			}
		}

		$body = array(
			'templateName' => $name,
			'subject'      => $subject,
			'htmlContent'  => $html,
			'sender'       => array(
				'name'  => FFBooking_Mailer::from_name(),
				'email' => ffbooking_from_email(),
			),
			'isActive'     => true,
		);

		$result = self::request( 'POST', '/smtp/templates', $body, 15 );
		if ( is_wp_error( $result ) ) {
			return $result;
		}
		if ( $result['status'] < 200 || $result['status'] >= 300 || empty( $result['body']['id'] ) ) {
			return self::http_error( $result );
		}

		delete_transient( self::cache_key() );

		return (int) $result['body']['id'];
	}

	/**
	 * Hat create_start_template() zuletzt eine vorhandene Vorlage genommen statt eine neue anzulegen?
	 *
	 * @var bool
	 */
	public static $reused = false;

	/**
	 * Macht aus {vorname} die Schreibweise von Brevo, {{ params.VORNAME }}.
	 *
	 * @param string $text Text mit Platzhaltern des Plugins.
	 * @return string
	 */
	public static function to_params( $text ) {
		return (string) preg_replace_callback(
			'/\{([a-z0-9_]+)\}/',
			static function ( $m ) {
				return '{{ params.' . strtoupper( $m[1] ) . ' }}';
			},
			(string) $text
		);
	}

	/**
	 * HTML der Startvorlage. Wie die Plugin-Mail gebaut, die Werte kommen als params von Brevo.
	 *
	 * Was nicht immer da ist, steht in einer Bedingung: der Button zum Videocall (nur mit Meet-Link),
	 * der Verschieben-Link (nur wenn die Buchung sich verschieben laesst), die Nachricht zur Absage und
	 * der Button zur Buchungsseite. Brevo versteht {% if params.X %} … {% else %} … {% endif %}, ein leerer
	 * Wert gilt als falsch (geprueft am 05.12.2026 ueber die Vorschau einer Testvorlage in Brevo).
	 *
	 * @param string $key Mail-Schluessel.
	 * @return string
	 */
	public static function start_template_html( $key ) {
		$texts   = FFBooking_Mail_Texts::defaults( $key );
		$accent  = ffbooking_get_color( 'color_accent' );
		$bg      = ffbooking_get_color( 'color_bg_deep' );
		$surface = ffbooking_get_color( 'color_bg' );
		$text    = ffbooking_get_color( 'color_text' );
		$muted   = ffbooking_get_color( 'color_muted' );
		$link    = ffbooking_get_color( 'color_secondary' );
		$on      = class_exists( 'FFBooking_Css' ) ? FFBooking_Css::on_color( $accent ) : '#ffffff';
		$font    = FFBooking_Mailer::font_stack();
		$radius  = FFBooking_Mailer::radius( 'card' );
		$bradius = FFBooking_Mailer::radius( 'button' );
		$logo    = FFBooking_Mailer::logo_html();
		$bottom  = '' !== $logo && 'bottom' === FFBooking_Mailer::logo_position();
		$site    = FFBooking_Mailer::from_name();

		$p   = 'margin:0 0 16px;';
		$out = FFBooking_Mail_Texts::paragraphs( esc_html( self::to_params( $texts['intro'] ) ), $p );

		// "Nach dem Termin": nur Text und Knopf zum naechsten Termin, keine Termindaten und keine Links zum Termin.
		$rows = array();
		if ( 'cancellation' !== $key && 'followup' !== $key ) {
			$rows[ __( 'Appointment', 'fines-finest-booking' ) ] = '{{ params.TERMINTYP }}';
			$zone = FFBooking_Mailer::timezone_label();
			$rows[ __( 'When', 'fines-finest-booking' ) ] = '{{ params.DATUM }}, {{ params.UHRZEIT }}' . ( '' !== $zone ? ' (' . esc_html( $zone ) . ')' : '' );
			if ( 'reminder' !== $key ) {
				$rows[ __( 'Duration', 'fines-finest-booking' ) ] = '{{ params.DAUER }}';
			}
			if ( 'rescheduled' === $key ) {
				$rows[ __( 'Previously', 'fines-finest-booking' ) ] = '{{ params.ALTER_TERMIN }}';
			}
			$rows[ __( 'Where', 'fines-finest-booking' ) ] = '{{ params.ORT }}';
		}

		if ( $rows ) {
			$out .= '<table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="margin:0 0 20px;">';
			foreach ( $rows as $label => $value ) {
				$out .= '<tr><td style="padding:6px 0;font-family:' . esc_attr( $font ) . ';font-size:12px;letter-spacing:0.12em;text-transform:uppercase;color:' . esc_attr( $muted ) . ';width:38%;vertical-align:top;">' . esc_html( $label ) . '</td>'
					. '<td style="padding:6px 0;font-family:' . esc_attr( $font ) . ';font-size:15px;color:' . esc_attr( $text ) . ';">' . $value . '</td></tr>';
			}
			$out .= '</table>';
		}

		$button = static function ( $url, $label ) use ( $accent, $on, $font, $bradius ) {
			return '<table role="presentation" cellpadding="0" cellspacing="0" style="margin:0 0 20px;"><tr><td bgcolor="' . esc_attr( $accent ) . '" style="border-radius:' . esc_attr( $bradius ) . ';background:' . esc_attr( $accent ) . ';">'
				. '<a href="' . $url . '" style="display:inline-block;padding:14px 26px;line-height:16px;background:' . esc_attr( $accent ) . ';color:' . esc_attr( $on ) . ';font-family:' . esc_attr( $font ) . ';font-size:15px;font-weight:bold;text-decoration:none;border-radius:' . esc_attr( $bradius ) . ';">' . esc_html( $label ) . '</a>'
				. '</td></tr></table>';
		};
		$a = static function ( $url, $label ) use ( $link ) {
			return '<a href="' . $url . '" style="color:' . esc_attr( $link ) . ';">' . esc_html( $label ) . '</a>';
		};

		if ( 'cancellation' === $key ) {
			// Ohne Nachricht kein leerer Absatz.
			$out .= '{% if params.NACHRICHT %}<p style="' . $p . '">{{ params.NACHRICHT }}</p>{% endif %}';
		} elseif ( 'followup' !== $key ) {
			// Nur bei einem Videocall. Bei Telefon oder vor Ort ist der Link leer, der Button fuehrte ins Leere.
			$out .= '{% if params.MEET_LINK %}' . $button( '{{ params.MEET_LINK }}', __( 'Join video call', 'fines-finest-booking' ) ) . '{% endif %}';
		}

		if ( in_array( $key, array( 'confirmation', 'rescheduled' ), true ) ) {
			$out .= '<p style="' . $p . '">';
			// Wie in der Plugin-Mail: Kalender-Links nur in der Bestaetigung.
			if ( 'confirmation' === $key ) {
				$calendars = array();
				foreach ( array_keys( FFBooking_Mailer::CALENDARS ) as $placeholder ) {
					$calendars[ $placeholder ] = $a( '{{ params.' . strtoupper( $placeholder ) . ' }}', FFBooking_Mailer::calendar_name( $placeholder ) );
				}
				// Bei Gmail-Adressen kann GOOGLE_LINK leer sein, siehe FFBooking_Mailer::is_gmail_guest().
				$google = '{% if params.GOOGLE_LINK %}' . $calendars['google_link'] . ' · {% endif %}';
				unset( $calendars['google_link'] );
				$out .= esc_html__( 'The appointment is also attached as a calendar file. It works in any calendar.', 'fines-finest-booking' ) . '<br>'
					/* translators: %s: links with the names of the calendars, e.g. "Google · Apple · Outlook" */
					. sprintf( esc_html__( 'Add to calendar: %s', 'fines-finest-booking' ), $google . implode( ' · ', $calendars ) );
			} else {
				$out .= esc_html__( 'The appointment is attached as a calendar file so you can add it to your calendar.', 'fines-finest-booking' );
			}
			$out .= '</p>';
		}
		if ( in_array( $key, self::NEEDS_CANCEL_LINK, true ) ) {
			$cancel = $a( '{{ params.ABSAGE_LINK }}', __( 'Cancel appointment', 'fines-finest-booking' ) );
			// Wie in der Plugin-Mail: mit Verschieben-Link, wenn die Buchung sich verschieben laesst. Das Plugin
			// schickt VERSCHIEBEN_LINK sonst leer.
			$out .= '<p style="' . $p . '">{% if params.VERSCHIEBEN_LINK %}' . sprintf(
				/* translators: 1: link with the text "Reschedule appointment", 2: link with the text "Cancel appointment" */
				esc_html__( 'If it no longer fits, please change it in time: %1$s or %2$s', 'fines-finest-booking' ),
				$a( '{{ params.VERSCHIEBEN_LINK }}', __( 'Reschedule appointment', 'fines-finest-booking' ) ),
				$cancel
			) . '{% else %}' . sprintf(
				/* translators: %s: link with the text "Cancel appointment" */
				esc_html__( 'If it no longer fits, please cancel in time: %s', 'fines-finest-booking' ),
				$cancel
			) . '{% endif %}</p>';
		}

		$out .= FFBooking_Mail_Texts::paragraphs( esc_html( self::to_params( $texts['outro'] ) ), $p );

		if ( 'cancellation' === $key || 'followup' === $key ) {
			$out .= '{% if params.BUCHUNGSSEITE %}' . $button( '{{ params.BUCHUNGSSEITE }}', __( 'Book a new appointment', 'fines-finest-booking' ) ) . '{% endif %}';
		}

		// Fusszeile wie in der Plugin-Mail: eigener Text aus den Einstellungen, sonst der Name der Website als Link.
		// Steht das Logo unten, ersetzt es den Namen, der eigene Text folgt darunter.
		$own_footer = FFBooking_Mail_Texts::sanitize_text( (string) ffbooking_get_setting( 'mail_footer', '' ) );
		if ( '' !== $own_footer ) {
			$footer = FFBooking_Mail_Texts::paragraphs( $own_footer, 'margin:0 0 8px;' );
			$footer = $bottom ? $logo . '<table role="presentation" width="100%" cellpadding="0" cellspacing="0"><tr><td style="padding:12px 0 0;">' . $footer . '</td></tr></table>' : $footer;
		} else {
			$footer = $bottom ? $logo : $a( esc_url( home_url() ), '' !== trim( $site ) ? $site : __( 'Website', 'fines-finest-booking' ) );
		}

		$logo_row = '' !== $logo && ! $bottom ? '<tr><td style="padding:28px 32px 0;">' . $logo . '</td></tr>' : '';

		return '<!DOCTYPE html><html><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><meta name="color-scheme" content="light"><meta name="supported-color-schemes" content="light"></head>'
			. '<body style="margin:0;padding:0;background:' . esc_attr( $bg ) . ';color:' . esc_attr( $text ) . ';">'
			. '<table role="presentation" width="100%" cellpadding="0" cellspacing="0" bgcolor="' . esc_attr( $bg ) . '" style="background:' . esc_attr( $bg ) . ';padding:32px 16px;"><tr><td align="center">'
			. '<table role="presentation" width="100%" cellpadding="0" cellspacing="0" bgcolor="' . esc_attr( $surface ) . '" style="max-width:560px;background:' . esc_attr( $surface ) . ';border-radius:' . esc_attr( $radius ) . ';overflow:hidden;">'
			. '<tr><td style="height:4px;background:' . esc_attr( $accent ) . ';"></td></tr>'
			. $logo_row
			. '<tr><td style="padding:32px 32px 8px;"><h1 style="margin:0 0 16px;font-family:' . esc_attr( $font ) . ';font-size:22px;line-height:1.3;color:' . esc_attr( $text ) . ';">' . esc_html( self::to_params( $texts['heading'] ) ) . '</h1></td></tr>'
			. '<tr><td style="padding:0 32px 32px;font-family:' . esc_attr( $font ) . ';font-size:15px;line-height:1.6;color:' . esc_attr( $muted ) . ';">' . $out . '</td></tr>'
			. '<tr><td style="padding:16px 32px 24px;border-top:1px solid ' . esc_attr( $bg ) . ';font-family:' . esc_attr( $font ) . ';font-size:12px;line-height:1.5;color:' . esc_attr( $muted ) . ';">' . $footer . '</td></tr>'
			. '</table></td></tr></table></body></html>';
	}

	/*
	 * ------------------------------------------------------------------
	 * Versand
	 * ------------------------------------------------------------------
	 */

	/**
	 * Filter ffbooking_mail_transport: verschickt ueber Brevo, wenn fuer die Mail eine Vorlage gewaehlt ist.
	 *
	 * @param bool   $handled Hat schon jemand verschickt?
	 * @param string $key     Mail-Schluessel.
	 * @param array  $booking Buchung.
	 * @param array  $mail    Ergebnis von FFBooking_Mailer::render().
	 * @param array  $extra   Zusatzangaben.
	 * @return bool True heisst: Brevo hat verschickt, keine Plugin-Mail.
	 */
	public static function transport( $handled, $key, $booking, $mail, $extra ) {
		if ( $handled || ! in_array( $key, self::KEYS, true ) ) {
			return (bool) $handled;
		}

		$event       = isset( $extra['event'] ) && is_array( $extra['event'] ) ? $extra['event'] : array();
		$template_id = self::template_for( $key, $event ? $event : ( isset( $booking['event_type_id'] ) ? (int) $booking['event_type_id'] : 0 ) );
		if ( $template_id <= 0 || self::paused() ) {
			return false;
		}

		$payload = self::payload( $template_id, $key, $booking, $mail, $event );
		$result  = self::request( 'POST', '/smtp/email', $payload, self::SEND_TIMEOUT );

		if ( ! is_wp_error( $result ) && 201 === $result['status'] ) {
			self::mark_ok();
			return true;
		}

		self::fail( $key, $booking, is_wp_error( $result ) ? $result : self::http_error( $result ) );

		// Keine Antwort in der Zeit heisst nicht, dass Brevo die Mail nicht angenommen hat. Die Plugin-Mail geht
		// trotzdem raus (keine Mail waere schlimmer als zwei), der moegliche Doppelversand steht aber im Log.
		if ( is_wp_error( $result ) && self::is_timeout( $result ) ) {
			FFBooking_Google::log(
				sprintf(
					/* translators: 1: name of the email, 2: booking ID */
					__( 'Brevo, %1$s for booking #%2$d: Brevo did not answer in time. It may have sent the email anyway, so the customer may have received it twice.', 'fines-finest-booking' ),
					FFBooking_Mail_Texts::label( $key ),
					isset( $booking['id'] ) ? (int) $booking['id'] : 0
				)
			);
		}

		return false;
	}

	/**
	 * Ist der Fehler eine Zeitueberschreitung? Dann ist offen, ob Brevo die Anfrage noch ausgefuehrt hat.
	 *
	 * WordPress meldet sie als "cURL error 28: Operation timed out ...", ohne cURL als "timed out".
	 *
	 * @param WP_Error $error Fehler aus request().
	 * @return bool
	 */
	public static function is_timeout( $error ) {
		return is_wp_error( $error ) && 1 === preg_match( '/cURL error 28\b|timed out|timeout/i', (string) $error->get_error_message() );
	}

	/**
	 * Ist nach diesem Ergebnis unklar, ob Brevo die Anfrage ausgefuehrt hat? Ja, wenn keine Antwort kam
	 * (Zeitueberschreitung, Verbindung abgebrochen) oder Brevo mit einem Serverfehler antwortet.
	 *
	 * @param array|WP_Error $result Ergebnis von request().
	 * @return bool
	 */
	public static function outcome_unclear( $result ) {
		if ( is_wp_error( $result ) ) {
			return 'ffbooking_brevo_unreachable' === $result->get_error_code();
		}

		return isset( $result['status'] ) && (int) $result['status'] >= 500;
	}

	/**
	 * Anfrage fuer POST /v3/smtp/email.
	 *
	 * @param int    $template_id Vorlagen-ID.
	 * @param string $key         Mail-Schluessel.
	 * @param array  $booking     Buchung.
	 * @param array  $mail        Ergebnis von render().
	 * @param array  $event       Termintyp.
	 * @return array
	 */
	public static function payload( $template_id, $key, $booking, $mail, $event ) {
		$params = FFBooking_Placeholders::brevo_params( isset( $mail['values'] ) ? $mail['values'] : array() );

		// Kein Verschieben-Link, wo das Verschieben nicht geht. Sonst fuehrt eine eigene Vorlage ins Leere.
		if ( isset( $params['VERSCHIEBEN_LINK'] ) && ! FFBooking_Mailer::reschedule_available( $booking, $event ) ) {
			$params['VERSCHIEBEN_LINK'] = '';
		}

		$to   = array( 'email' => (string) $mail['to'] );
		$name = isset( $booking['name'] ) ? trim( preg_replace( '/[\r\n]+/', ' ', (string) $booking['name'] ) ) : '';
		if ( '' !== $name ) {
			$to['name'] = $name;
		}

		$payload = array(
			'templateId' => (int) $template_id,
			'to'         => array( $to ),
			'params'     => (object) $params,
			'tags'       => array( 'ffbooking', $key ),
		);

		if ( ! empty( $mail['ics'] ) ) {
			$payload['attachment'] = array(
				array(
					'content' => base64_encode( (string) $mail['ics'] ), // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- Brevo verlangt Anhaenge als base64.
					'name'    => 'cancellation' === $key ? 'cancel.ics' : 'invite.ics',
				),
			);
		}

		return $payload;
	}

	/**
	 * Laeuft gerade die Pause nach einem Fehler?
	 *
	 * @return bool
	 */
	public static function paused() {
		return (bool) get_transient( self::PAUSE_TRANSIENT );
	}

	/**
	 * Merkt sich einen Fehler beim Versand: Pause, Eintrag in "Letzte Fehler", Hinweis an die technische Adresse.
	 *
	 * @param string   $key     Mail-Schluessel.
	 * @param array    $booking Buchung.
	 * @param WP_Error $error   Fehler.
	 */
	protected static function fail( $key, $booking, $error ) {
		set_transient( self::PAUSE_TRANSIENT, time(), 15 * MINUTE_IN_SECONDS );

		$nr      = isset( $booking['id'] ) ? (int) $booking['id'] : 0;
		$message = $error->get_error_message();

		FFBooking_Google::log(
			sprintf(
				/* translators: 1: name of the email, 2: booking ID, 3: error message */
				__( 'Brevo, %1$s for booking #%2$d: %3$s. The plugin email went out instead. For the next 15 minutes the plugin sends its own emails.', 'fines-finest-booking' ),
				FFBooking_Mail_Texts::label( $key ),
				$nr,
				$message
			)
		);

		update_option(
			self::STATUS_OPTION,
			array(
				'time'    => time(),
				'message' => $message,
			),
			false
		);

		FFBooking_Mailer::notify_tech(
			__( 'Brevo template could not be sent', 'fines-finest-booking' ),
			sprintf(
				/* translators: 1: name of the email, 2: error message */
				__( 'The booking plugin could not send the email "%1$s" through your Brevo template. Brevo reports: %2$s', 'fines-finest-booking' ),
				FFBooking_Mail_Texts::label( $key ),
				$message
			) . "\n\n" . __( 'The plugin email went out instead, so the customer got the email. Please check the template and the API key in Brevo. You get this email at most once a day.', 'fines-finest-booking' )
		);
	}

	/**
	 * Versand ueber Brevo klappt wieder: gelben Hinweis entfernen.
	 */
	protected static function mark_ok() {
		if ( false !== get_option( self::STATUS_OPTION, false ) ) {
			delete_option( self::STATUS_OPTION );
		}
	}

	/*
	 * ------------------------------------------------------------------
	 * Erinnerung bei Brevo einplanen
	 * ------------------------------------------------------------------
	 */

	/**
	 * Plant die Erinnerung einer Buchung bei Brevo ein, wenn alles passt.
	 *
	 * Passt heisst: Erinnerung offen und an, Brevo-Vorlage gewaehlt, keine Pause, Versand in der
	 * Zukunft und hoechstens 72 Stunden entfernt. Die Buchung wird erst auf "eingeplant" gesetzt,
	 * dann geht die Anfrage raus. So plant ein zweiter Lauf nicht doppelt.
	 *
	 * @param array      $booking Buchung (Datenbankzeile).
	 * @param array|null $event   Termintyp.
	 * @return bool Ob Brevo die Erinnerung angenommen hat.
	 */
	public static function maybe_schedule( $booking, $event = null ) {
		if ( ! is_array( $booking ) || empty( $booking['id'] ) ) {
			return false;
		}
		if ( ! is_array( $event ) ) {
			$event = FFBooking_Event_Types::get( (int) $booking['event_type_id'] );
		}
		if ( ! $event || 'confirmed' !== ( isset( $booking['status'] ) ? $booking['status'] : '' ) ) {
			return false;
		}
		if ( FFBooking_Cron::STATE_OPEN !== ( isset( $booking['reminder_state'] ) ? $booking['reminder_state'] : '' ) ) {
			return false;
		}
		if ( self::REJECTED === ( isset( $booking['brevo_reminder_id'] ) ? (string) $booking['brevo_reminder_id'] : '' ) ) {
			return false;
		}
		if ( ! FFBooking_Mail_Texts::enabled( 'reminder', $event ) || self::template_for( 'reminder', $event ) <= 0 || self::paused() ) {
			return false;
		}
		if ( empty( $booking['reminder_at'] ) ) {
			return false;
		}

		$at  = strtotime( $booking['reminder_at'] . ' UTC' );
		$now = ffbooking_now_utc()->getTimestamp();
		// Schon faellig oder gleich so weit: Das erledigt der Cron mit sofortigem Versand.
		if ( ! $at || $at <= $now + MINUTE_IN_SECONDS || $at > $now + self::SCHEDULE_WINDOW ) {
			return false;
		}

		$id = (int) $booking['id'];
		// Mit den gelesenen Zeiten: Wurde die Buchung inzwischen verschoben, gilt diese Zeile nicht mehr.
		// Ohne den Vergleich bliebe sie auf "eingeplant" ohne Kennung haengen und bekaeme nie eine Erinnerung.
		$read = array(
			'reminder_at' => isset( $booking['reminder_at'] ) ? (string) $booking['reminder_at'] : '',
			'start_utc'   => isset( $booking['start_utc'] ) ? (string) $booking['start_utc'] : '',
		);
		if ( ! FFBooking_Cron::set_state( $id, FFBooking_Cron::STATE_SCHEDULED, FFBooking_Cron::STATE_OPEN, $read ) ) {
			return false;
		}

		// {wann} gilt fuer den Moment, in dem Brevo verschickt, nicht fuer jetzt.
		$mail = FFBooking_Mailer::render(
			'reminder',
			$booking,
			array(
				'event' => $event,
				'now'   => $at,
			)
		);
		if ( ! is_email( $mail['to'] ) ) {
			FFBooking_Bookings::set_reminder( $id, FFBooking_Cron::STATE_OPEN );
			return false;
		}

		$payload                = self::payload( self::template_for( 'reminder', $event ), 'reminder', $booking, $mail, $event );
		$payload['scheduledAt'] = gmdate( 'Y-m-d\TH:i:s', $at ) . '.000Z';
		// Eigene Kennung fuer diese Einplanung (Brevo nimmt bei eingeplanten Mails eine batchId als UUIDv4 an
		// und loescht auch danach). Kommt keine Antwort, kennt das Plugin sonst keine Kennung und koennte eine
		// trotzdem angenommene Erinnerung nie mehr loeschen.
		$batch              = wp_generate_uuid4();
		$payload['batchId'] = $batch;

		$result = self::request( 'POST', '/smtp/email', $payload, self::TIMEOUT );

		// Lehnt Brevo genau die eigene Kennung ab, einmal ohne sie einplanen. Dann gilt wie vor dieser
		// Aenderung die Kennung aus Brevos Antwort.
		if ( ! is_wp_error( $result ) && 400 === (int) $result['status'] && false !== stripos( (string) wp_json_encode( isset( $result['body'] ) ? $result['body'] : '' ), 'batch' ) ) {
			unset( $payload['batchId'] );
			$batch  = '';
			$result = self::request( 'POST', '/smtp/email', $payload, self::TIMEOUT );
		}

		if ( ! is_wp_error( $result ) && in_array( $result['status'], array( 201, 202 ), true ) ) {
			$ref = '';
			if ( ! empty( $result['body']['messageId'] ) ) {
				$ref = (string) $result['body']['messageId'];
			} elseif ( ! empty( $result['body']['batchId'] ) ) {
				$ref = (string) $result['body']['batchId'];
			} elseif ( ! empty( $result['body']['messageIds'][0] ) ) {
				$ref = (string) $result['body']['messageIds'][0];
			}
			// Angenommen, aber ohne Kennung in der Antwort: Dann gilt die eigene. Ohne Kennung bliebe die Buchung
			// auf "eingeplant" stehen, und eine Absage koennte die Erinnerung bei Brevo nicht mehr loeschen.
			if ( '' === $ref ) {
				$ref = $batch;
			}
			// Auch die eigene Kennung fehlt (Brevo hat sie abgelehnt und ohne sie angenommen): Platzhalter statt
			// leer. Sonst setzte der Cron die Buchung zum Zeitpunkt zurueck auf offen und das Plugin verschickte
			// die Erinnerung ein zweites Mal neben Brevo.
			if ( '' === $ref ) {
				$ref = self::NO_REF;
			}
			self::mark_ok();

			// Die Kennung nur speichern, wenn die Buchung noch so dasteht wie beim Beanspruchen. Kam waehrend der
			// Anfrage an Brevo eine Absage oder wurde verschoben, gehoert die Einplanung zu einem alten Stand:
			// gleich wieder loeschen, sonst verschickt Brevo eine Erinnerung fuer einen Termin, den es so nicht mehr gibt.
			if ( '' !== $ref && ! FFBooking_Bookings::confirm_scheduled( $id, gmdate( 'Y-m-d H:i:s', $at ), $ref ) ) {
				// Galt nie fuer diesen Stand: weder "eingeplant" noch "geloescht" in den Verlauf.
				self::forget_reminder(
					array(
						'id'                => $id,
						'brevo_reminder_id' => $ref,
						'reminder_at'       => $booking['reminder_at'],
					),
					false
				);
				return false;
			}

			FFBooking_History::record( $id, FFBooking_History::REMINDER_PLANNED, FFBooking_History::ACTOR_PLUGIN, array( 'at' => gmdate( 'Y-m-d H:i:s', $at ) ) );

			return true;
		}

		// Zurueck auf offen: Der Cron verschickt die Erinnerung zum Zeitpunkt selbst.
		$error = is_wp_error( $result ) ? $result : self::http_error( $result );
		$status = is_wp_error( $result ) ? 0 : (int) $result['status'];
		if ( $status >= 400 && $status < 500 && ! in_array( $status, array( 401, 403, 429 ), true ) ) {
			// Brevo lehnt genau diese Anfrage ab, etwa weil der Zeitpunkt zu weit in der Zukunft liegt oder die
			// Vorlage fehlt. Nicht noch einmal versuchen, der Cron verschickt selbst. Nur ein abgelehnter
			// Schluessel (401, 403), zu viele Anfragen (429) und Serverfehler gelten als Stoerung mit Pause.
			FFBooking_Bookings::set_reminder( $id, FFBooking_Cron::STATE_OPEN, self::REJECTED );
			FFBooking_Google::log(
				sprintf(
					/* translators: 1: booking ID, 2: error message */
					__( 'Brevo did not accept the reminder for booking #%1$d in advance (%2$s). The plugin sends it at the reminder time itself.', 'fines-finest-booking' ),
					$id,
					$error->get_error_message()
				)
			);
		} else {
			// Nicht erreichbar, Schluessel abgelehnt (401, 403) oder zu viele Anfragen (429): Das liegt nicht an
			// dieser Buchung. Pause, beim naechsten Lauf nach der Pause noch einmal.
			if ( '' !== $batch && self::outcome_unclear( $result ) ) {
				// Keine Antwort oder Serverfehler: Brevo kann die Erinnerung trotzdem angenommen haben. Bevor die
				// Buchung wieder offen ist und spaeter noch einmal eingeplant oder vom Plugin verschickt wird,
				// kommt die eigene Kennung auf die Liste zum Loeschen. Der naechste Cron-Lauf loescht sie bei
				// Brevo. Hat Brevo nichts angenommen, antwortet es mit 404 und der Eintrag ist erledigt.
				// Die Stundensperre faellt dafuer weg: Liegt der Versand weniger als eine Stunde entfernt, kaeme
				// das Loeschen sonst zu spaet. Haelt der Ausfall an, kostet das je Lauf hoechstens eine
				// Zeitueberschreitung, siehe retry_deletes().
				self::queue_delete(
					$batch,
					array(
						'id'          => $id,
						'reminder_at' => $booking['reminder_at'],
					),
					false
				);
				delete_transient( self::RETRY_TRANSIENT );
			}
			FFBooking_Bookings::set_reminder( $id, FFBooking_Cron::STATE_OPEN, '' );
			set_transient( self::PAUSE_TRANSIENT, time(), 15 * MINUTE_IN_SECONDS );
			if ( ! is_wp_error( $result ) && in_array( (int) $result['status'], array( 401, 403 ), true ) ) {
				FFBooking_Mailer::notify_tech(
					__( 'Brevo does not accept the API key', 'fines-finest-booking' ),
					sprintf(
						/* translators: %s: error message */
						__( 'The booking plugin could not schedule a reminder at Brevo. Brevo reports: %s', 'fines-finest-booking' ),
						$error->get_error_message()
					) . "\n\n" . __( 'Until this is fixed, the plugin sends reminders itself at the reminder time. Please check the API key and the setting "Authorised IPs" in Brevo. You get this email at most once a day.', 'fines-finest-booking' )
				);
			}
			FFBooking_Google::log(
				sprintf(
					/* translators: 1: booking ID, 2: error message */
					__( 'Brevo could not schedule the reminder for booking #%1$d (%2$s). The plugin tries again later or sends it itself.', 'fines-finest-booking' ),
					$id,
					$error->get_error_message()
				)
			);
		}

		return false;
	}

	/**
	 * Loescht eine eingeplante Mail bei Brevo.
	 *
	 * @param string $ref messageId oder batchId.
	 * @return bool True auch, wenn Brevo die Mail nicht mehr kennt (schon verschickt oder geloescht).
	 */
	public static function delete_scheduled( $ref ) {
		return true === self::delete_outcome( $ref );
	}

	/**
	 * Loescht eine eingeplante Mail bei Brevo und sagt, ob Brevo ueberhaupt geantwortet hat.
	 *
	 * @param string $ref messageId oder batchId.
	 * @return bool|null True: geloescht oder Brevo kennt die Mail nicht mehr. False: Brevo hat abgelehnt.
	 *                   Null: keine Antwort (Zeitueberschreitung, nicht erreichbar).
	 */
	protected static function delete_outcome( $ref ) {
		$ref = (string) $ref;
		if ( '' === $ref || self::REJECTED === $ref ) {
			return true;
		}

		$result = self::request( 'DELETE', '/smtp/email/' . rawurlencode( $ref ), null, self::TIMEOUT );
		if ( is_wp_error( $result ) ) {
			return 'ffbooking_brevo_unreachable' === $result->get_error_code() ? null : false;
		}

		return in_array( $result['status'], array( 200, 204, 404 ), true );
	}

	/**
	 * Loescht die eingeplante Erinnerung einer Buchung. Scheitert das, landet sie in der Liste zum Wiederholen.
	 *
	 * @param array $booking Buchung mit brevo_reminder_id und reminder_at.
	 * @param bool  $planned Stand die Einplanung im Verlauf? Sonst steht auch das Loeschen nicht darin.
	 * @return bool Ob sie jetzt geloescht ist.
	 */
	public static function forget_reminder( $booking, $planned = true ) {
		$ref = isset( $booking['brevo_reminder_id'] ) ? (string) $booking['brevo_reminder_id'] : '';
		if ( '' === $ref || self::REJECTED === $ref ) {
			return true;
		}

		if ( self::delete_scheduled( $ref ) ) {
			if ( $planned ) {
				self::history_removed(
					isset( $booking['id'] ) ? (int) $booking['id'] : 0,
					$ref,
					! empty( $booking['reminder_at'] ) ? (int) strtotime( $booking['reminder_at'] . ' UTC' ) : 0
				);
			}
			return true;
		}

		self::queue_delete( $ref, $booking, $planned );

		FFBooking_Google::log(
			sprintf(
				/* translators: %d: booking ID */
				__( 'Brevo, booking #%d: the scheduled reminder could not be deleted. The plugin tries again every hour.', 'fines-finest-booking' ),
				isset( $booking['id'] ) ? (int) $booking['id'] : 0
			)
		);

		return false;
	}

	/**
	 * Verlauf: eingeplante Erinnerung geloescht. Nur, solange ihr Zeitpunkt noch nicht vorbei ist. Danach hat
	 * Brevo sie verschickt, und "nicht mehr da" hiesse nicht "geloescht".
	 *
	 * @param int    $booking_id Buchungs-ID.
	 * @param string $ref        Kennung bei Brevo.
	 * @param int    $at         Geplanter Versand als Zeitstempel.
	 */
	protected static function history_removed( $booking_id, $ref, $at ) {
		if ( self::NO_REF !== $ref && $at > ffbooking_now_utc()->getTimestamp() ) {
			FFBooking_History::record( $booking_id, FFBooking_History::REMINDER_REMOVED );
		}
	}

	/**
	 * Setzt eine Kennung auf die Liste der Erinnerungen, die Brevo noch loeschen muss.
	 *
	 * @param string $ref     messageId oder batchId.
	 * @param array  $booking Buchung mit id und reminder_at.
	 * @param bool   $planned Stand die Einplanung im Verlauf?
	 */
	protected static function queue_delete( $ref, $booking, $planned = true ) {
		$ref = (string) $ref;
		if ( '' === $ref || self::REJECTED === $ref ) {
			return;
		}

		$item = array(
			'booking' => isset( $booking['id'] ) ? (int) $booking['id'] : 0,
			'at'      => ! empty( $booking['reminder_at'] ) ? (int) strtotime( $booking['reminder_at'] . ' UTC' ) : 0,
		);
		if ( ! $planned ) {
			$item['quiet'] = 1;
		}

		// Unter der Sperre und frisch gelesen: Arbeitet der Cron die Liste gerade ab, geht der Eintrag nicht verloren.
		FFBooking_Google::with_list_lock(
			static function () use ( $ref, $item ) {
				$pending         = FFBooking_Google::fresh_list( self::PENDING_OPTION );
				$pending[ $ref ] = $item;
				update_option( self::PENDING_OPTION, $pending, false );
			}
		);
	}

	/**
	 * Hinweis an die technische Adresse: Bei Brevo wartet noch eine Erinnerung, die sich ohne
	 * API-Schluessel nicht loeschen laesst.
	 *
	 * @param array $booking Buchung mit brevo_reminder_id.
	 */
	protected static function warn_orphan( $booking ) {
		$nr = isset( $booking['id'] ) ? (int) $booking['id'] : 0;

		FFBooking_Google::log(
			sprintf(
				/* translators: %d: booking ID */
				__( 'Brevo, booking #%d: a reminder is still scheduled at Brevo, but no API key is saved, so the plugin cannot delete it.', 'fines-finest-booking' ),
				$nr
			)
		);
		// Die Buchungsnummer steht im Betreff: notify_tech() drosselt je Betreff, ein zweiter Fall am selben
		// Tag bekaeme sonst keine Mail.
		FFBooking_Mailer::notify_tech(
			sprintf(
				/* translators: %d: booking ID */
				__( 'Reminder still scheduled at Brevo (booking #%d)', 'fines-finest-booking' ),
				$nr
			),
			sprintf(
				/* translators: %d: booking ID */
				__( 'Booking #%d was cancelled or moved. A reminder for it is still scheduled at Brevo, but no Brevo API key is saved, so the plugin cannot delete it.', 'fines-finest-booking' ),
				$nr
			) . "\n\n" . __( 'Please delete the scheduled email in Brevo under Transactional, Logs. Otherwise the reminder goes out with the old details.', 'fines-finest-booking' )
		);
	}

	/**
	 * Der Brevo-Schluessel wird gleich geloescht oder ersetzt: alles Eingeplante jetzt bei Brevo loeschen,
	 * solange der alte Schluessel noch gilt. Die Buchungen werden wieder offen, der Cron verschickt die
	 * Erinnerung dann als Plugin-Mail (oder plant sie mit dem neuen Schluessel neu ein).
	 *
	 * @return int[] Buchungen, deren Erinnerung sich nicht loeschen liess.
	 */
	public static function release_scheduled() {
		global $wpdb;

		if ( ! FFBooking_Brevo::is_configured() ) {
			return array();
		}

		$now  = ffbooking_now_utc()->format( 'Y-m-d H:i:s' );
		$rows = $wpdb->get_results( // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- eigene Tabelle.
			$wpdb->prepare(
				"SELECT id, status, reminder_at, reminder_state, brevo_reminder_id FROM {$wpdb->prefix}ffbooking_bookings WHERE reminder_state = %s AND reminder_at > %s AND brevo_reminder_id <> '' AND brevo_reminder_id <> %s ORDER BY reminder_at ASC LIMIT %d",
				FFBooking_Cron::STATE_SCHEDULED,
				$now,
				self::REJECTED,
				200
			),
			ARRAY_A
		);

		$failed = array();
		foreach ( (array) $rows as $row ) {
			if ( self::delete_scheduled( (string) $row['brevo_reminder_id'] ) ) {
				FFBooking_Bookings::set_reminder( (int) $row['id'], FFBooking_Cron::STATE_OPEN, '' );
				self::history_removed( (int) $row['id'], (string) $row['brevo_reminder_id'], (int) strtotime( $row['reminder_at'] . ' UTC' ) );
			} else {
				// Kennung bleibt stehen. Mit dem neuen oder ohne Schluessel laesst sie sich nicht mehr loeschen.
				$failed[] = (int) $row['id'];
			}
		}
		// Die Warteliste gehoert zum alten Schluessel: ein letzter Loeschversuch, solange er noch gilt.
		// Was dann noch wartet, laesst sich nicht mehr loeschen und wird mit gemeldet.
		self::retry_deletes( true, 200 );
		foreach ( self::pending() as $item ) {
			if ( ! empty( $item['booking'] ) ) {
				$failed[] = (int) $item['booking'];
			}
		}
		$failed = array_values( array_unique( $failed ) );
		delete_option( self::PENDING_OPTION );

		if ( $failed ) {
			FFBooking_Mailer::notify_tech(
				__( 'Reminder still scheduled at Brevo', 'fines-finest-booking' ),
				sprintf(
					/* translators: %s: booking numbers, e.g. "#12, #15" */
					__( 'The Brevo API key was removed or replaced. Brevo did not delete the scheduled reminders for these bookings: %s. Brevo will still send them.', 'fines-finest-booking' ),
					'#' . implode( ', #', $failed )
				)
			);
		}

		return $failed;
	}

	/**
	 * Liste der Erinnerungen, die Brevo noch loeschen muss.
	 *
	 * @return array Kennung => [ booking, at ].
	 */
	public static function pending() {
		$pending = get_option( self::PENDING_OPTION, array() );

		return is_array( $pending ) ? $pending : array();
	}

	/**
	 * Wiederholt das Loeschen, hoechstens einmal je Stunde. Ist der Versandzeitpunkt vorbei, geht ein
	 * Hinweis an die technische Adresse, dass eine Erinnerung zu einem abgesagten Termin rausgegangen sein kann.
	 *
	 * Je Lauf hoechstens DELETE_BATCH Eintraege und 15 Sekunden. Antwortet Brevo auf eine Anfrage gar nicht,
	 * ist fuer diesen Lauf Schluss: Bei einem laengeren Ausfall wartet der Cron so hoechstens eine
	 * Zeitueberschreitung lang, auch wenn maybe_schedule() die Stundensperre aufhebt. Die Anfragen laufen ohne
	 * Sperre, erst das Zurueckschreiben liest die Liste frisch und steht unter der Sperre.
	 *
	 * @param bool $force Stundensperre uebergehen (Tests).
	 * @param int  $max   Hoechstens so viele Eintraege in diesem Lauf.
	 */
	public static function retry_deletes( $force = false, $max = self::DELETE_BATCH ) {
		$pending = self::pending();
		if ( ! $pending ) {
			return;
		}
		if ( ! $force && get_transient( self::RETRY_TRANSIENT ) ) {
			return;
		}
		set_transient( self::RETRY_TRANSIENT, time(), HOUR_IN_SECONDS - MINUTE_IN_SECONDS );

		$now     = ffbooking_now_utc()->getTimestamp();
		$started = time();
		$late    = array();
		$held    = array(); // Zu spaet: Kennung => Eintrag mit Vermerk.
		$done    = array(); // Bei Brevo geloescht.
		$tried   = array(); // Nicht geloescht und noch nicht zu spaet: rueckt ans Ende.
		foreach ( $pending as $ref => $item ) {
			if ( count( $done ) + count( $held ) + count( $tried ) >= $max || time() - $started >= 15 ) {
				break;
			}

			// Schon als "zu spaet" gemerkt, der Hinweis ging aber noch nicht raus: nicht noch einmal loeschen
			// (Brevo antwortet dann mit 404 und der Eintrag verschwaende ohne Hinweis), nur melden.
			$outcome = empty( $item['late'] ) ? self::delete_outcome( $ref ) : false;
			if ( true === $outcome ) {
				$done[] = $ref;
				if ( empty( $item['quiet'] ) ) {
					self::history_removed( (int) $item['booking'], $ref, isset( $item['at'] ) ? (int) $item['at'] : 0 );
				}
				continue;
			}
			if ( ! empty( $item['late'] ) || ( ! empty( $item['at'] ) && (int) $item['at'] <= $now ) ) {
				$late[]       = '#' . (int) $item['booking'];
				$held[ $ref ] = array_merge( $item, array( 'late' => 1 ) );
			} else {
				$tried[] = $ref;
			}
			if ( null === $outcome ) {
				break;
			}
		}

		$sent = false;
		if ( $late ) {
			$sent = FFBooking_Mailer::notify_tech(
				__( 'Reminder for a cancelled appointment may have been sent', 'fines-finest-booking' ),
				sprintf(
					/* translators: %s: booking numbers, e.g. "#12, #15" */
					__( 'Brevo could not delete the scheduled reminder for these cancelled or moved bookings: %s. The reminder may have gone out with the old details.', 'fines-finest-booking' ),
					implode( ', ', $late )
				) . "\n\n" . __( 'Please contact the customers if needed. In Brevo, Transactional, Logs shows what was sent.', 'fines-finest-booking' )
			);
		}

		// Ging der Hinweis nicht raus (heute gab es schon einen), bleiben die Eintraege bis zum naechsten Lauf
		// stehen. Nach einer Woche ohne Hinweis faellt ein Eintrag weg, sonst bliebe er fuer immer.
		$keep = array();
		if ( ! $sent ) {
			foreach ( $held as $ref => $item ) {
				if ( empty( $item['at'] ) || (int) $item['at'] > $now - 7 * DAY_IN_SECONDS ) {
					$keep[ $ref ] = $item;
				}
			}
		}

		// Die Anfragen an Brevo haben gedauert. Was in der Zeit auf die Liste kam, steht nur in der Datenbank.
		// Darum die Liste frisch lesen und nur die bearbeiteten Eintraege aendern.
		FFBooking_Google::with_list_lock(
			static function () use ( $done, $held, $keep, $tried ) {
				$fresh = FFBooking_Google::fresh_list( self::PENDING_OPTION );
				foreach ( array_merge( $done, array_keys( $held ) ) as $ref ) {
					unset( $fresh[ $ref ] );
				}
				foreach ( $keep as $ref => $item ) {
					$fresh[ $ref ] = $item;
				}
				// Ans Ende der Liste: Beim naechsten Lauf kommen zuerst die, die noch nicht dran waren.
				foreach ( $tried as $ref ) {
					if ( isset( $fresh[ $ref ] ) ) {
						$item = $fresh[ $ref ];
						unset( $fresh[ $ref ] );
						$fresh[ $ref ] = $item;
					}
				}

				if ( $fresh ) {
					update_option( self::PENDING_OPTION, $fresh, false );
				} else {
					delete_option( self::PENDING_OPTION );
				}
			}
		);
	}

	/**
	 * Lauf des Erinnerungs-Crons: Loeschen wiederholen, Erinnerungen im 72-Stunden-Fenster einplanen.
	 */
	public static function cron() {
		self::retry_deletes();

		if ( ! self::any_reminder_template() || self::paused() ) {
			return;
		}

		global $wpdb;
		$now = ffbooking_now_utc();

		$rows = $wpdb->get_results( // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- eigene Tabelle.
			$wpdb->prepare(
				"SELECT * FROM {$wpdb->prefix}ffbooking_bookings WHERE status = 'confirmed' AND reminder_state = %s AND reminder_sent = 0 AND reminder_at > %s AND reminder_at <= %s AND ( brevo_reminder_id IS NULL OR brevo_reminder_id <> %s ) AND created_at <= %s AND ( confirmed_at IS NULL OR confirmed_at <= %s ) AND ( rescheduled_at IS NULL OR rescheduled_at <= %s ) ORDER BY reminder_at ASC LIMIT %d",
				FFBooking_Cron::STATE_OPEN,
				$now->format( 'Y-m-d H:i:s' ),
				$now->modify( '+' . ( self::SCHEDULE_WINDOW / HOUR_IN_SECONDS ) . ' hours' )->format( 'Y-m-d H:i:s' ),
				self::REJECTED,
				// Frisch gebucht, bestaetigt oder verschoben: Der Aufruf laeuft womoeglich noch (Meet-Link, neue Zeit).
				// Neue Buchungen und das Verschieben planen selbst ein, der Cron ist nur das Netz dahinter.
				// confirmed_at ist bei Buchungen aus der Zeit vor 1.10 leer.
				$now->modify( '-2 minutes' )->format( 'Y-m-d H:i:s' ),
				$now->modify( '-2 minutes' )->format( 'Y-m-d H:i:s' ),
				$now->modify( '-2 minutes' )->format( 'Y-m-d H:i:s' ),
				FFBooking_Cron::BATCH
			),
			ARRAY_A
		);

		foreach ( (array) $rows as $booking ) {
			self::maybe_schedule( $booking );
			if ( self::paused() ) {
				break;
			}
		}
	}

	/**
	 * Neue Buchung: bei kurzfristigen Terminen gleich einplanen.
	 *
	 * @param array      $booking Buchung (Datenbankzeile).
	 * @param array|null $event   Termintyp.
	 */
	public static function on_created( $booking, $event ) {
		self::maybe_schedule( $booking, $event );
	}

	/**
	 * Absage: eingeplante Erinnerung loeschen, Kontaktattribute neu rechnen.
	 *
	 * @param array  $booking Buchung (nach der Absage).
	 * @param string $by      client oder operator.
	 */
	public static function on_cancelled( $booking, $by = '' ) {
		if ( ! is_array( $booking ) ) {
			return;
		}

		$ref = isset( $booking['brevo_reminder_id'] ) ? (string) $booking['brevo_reminder_id'] : '';
		if ( FFBooking_Brevo::is_configured() ) {
			self::forget_reminder( $booking );
		} elseif ( '' !== $ref && self::REJECTED !== $ref ) {
			// Ohne Schluessel laesst sich bei Brevo nichts loeschen. Die Kennung bleibt stehen, damit man sie
			// in Brevo findet, und die technische Adresse erfaehrt davon.
			self::warn_orphan( $booking );
			if ( ! empty( $booking['id'] ) ) {
				FFBooking_Bookings::set_reminder( (int) $booking['id'], FFBooking_Cron::STATE_OFF );
			}
			return;
		}
		if ( ! empty( $booking['id'] ) && ( FFBooking_Cron::STATE_SCHEDULED === ( isset( $booking['reminder_state'] ) ? $booking['reminder_state'] : '' ) || '' !== $ref ) ) {
			FFBooking_Bookings::set_reminder( (int) $booking['id'], FFBooking_Cron::STATE_OFF, '' );
		}

		if ( FFBooking_Brevo::is_configured() && ! empty( $booking['email'] ) ) {
			FFBooking_Brevo::refresh_status( $booking['email'], $booking );
		}
	}

	/**
	 * Verschoben: alte Erinnerung loeschen, neue nach dem neuen Termin rechnen und einplanen. Der Kontakt ist da
	 * schon nachgezogen, siehe FFBooking_Bookings::reschedule().
	 *
	 * @param array $booking     Buchung nach dem Verschieben.
	 * @param array $old_booking Buchung vor dem Verschieben.
	 */
	public static function on_rescheduled( $booking, $old_booking ) {
		if ( ! is_array( $booking ) || empty( $booking['id'] ) ) {
			return;
		}
		if ( ! FFBooking_Brevo::is_configured() ) {
			$stale = is_array( $old_booking ) && ! empty( $old_booking['brevo_reminder_id'] ) ? (string) $old_booking['brevo_reminder_id'] : '';
			if ( '' !== $stale && self::REJECTED !== $stale ) {
				self::warn_orphan( $old_booking );
			}
			return;
		}

		$old_ref = is_array( $old_booking ) && ! empty( $old_booking['brevo_reminder_id'] ) ? (string) $old_booking['brevo_reminder_id'] : '';
		if ( '' === $old_ref && ! empty( $booking['brevo_reminder_id'] ) ) {
			$old_ref = (string) $booking['brevo_reminder_id'];
		}
		if ( '' !== $old_ref ) {
			self::forget_reminder( array_merge( is_array( $old_booking ) ? $old_booking : $booking, array( 'brevo_reminder_id' => $old_ref ) ) );
		}

		$fresh = FFBooking_Bookings::get( (int) $booking['id'] );
		$fresh = is_array( $fresh ) ? $fresh : $booking;
		$event = FFBooking_Event_Types::get( (int) $fresh['event_type_id'] );

		// Lief waehrend des Verschiebens ein Cron-Lauf, steht hier schon eine zweite Kennung. Auch die loeschen.
		$late_ref = ! empty( $fresh['brevo_reminder_id'] ) ? (string) $fresh['brevo_reminder_id'] : '';
		if ( '' !== $late_ref && $late_ref !== $old_ref && self::REJECTED !== $late_ref ) {
			self::forget_reminder( $fresh );
			$old_ref = $late_ref;
		}

		if ( $event && ( '' !== $old_ref || self::template_for( 'reminder', $event ) > 0 ) && ! empty( $fresh['start_utc'] ) ) {
			// Erinnerung nach dem neuen Termin, wie bei einer neuen Buchung. Eine eingeplante gibt es nicht mehr.
			$start  = new DateTimeImmutable( $fresh['start_utc'], new DateTimeZone( 'UTC' ) );
			$fields = FFBooking_Cron::initial_fields( $event, $start, ffbooking_now_utc()->getTimestamp() );
			self::write_reminder_fields( (int) $fresh['id'], $fields );
			$fresh = array_merge( $fresh, $fields, array( 'brevo_reminder_id' => '' ) );
			self::maybe_schedule( $fresh, $event );
		}
		// Den Kontakt hat FFBooking_Bookings::reschedule() davor schon nachgezogen, mit denselben Angaben.
	}

	/**
	 * Erinnerungszeitpunkt beim Termintyp geaendert oder abgeschaltet: bei Brevo loeschen und neu einplanen.
	 *
	 * @param array $booking Buchung mit neuem reminder_at, Zustand noch "eingeplant".
	 * @param array $event   Termintyp.
	 * @param bool  $enabled Ob die Erinnerung an ist.
	 */
	public static function on_reminder_changed( $booking, $event, $enabled ) {
		if ( ! is_array( $booking ) || empty( $booking['id'] ) ) {
			return;
		}

		self::forget_reminder( $booking );

		if ( ! $enabled ) {
			FFBooking_Bookings::set_reminder( (int) $booking['id'], FFBooking_Cron::STATE_OFF, '' );
			return;
		}

		FFBooking_Bookings::set_reminder( (int) $booking['id'], FFBooking_Cron::STATE_OPEN, '' );
		$booking['reminder_state']    = FFBooking_Cron::STATE_OPEN;
		$booking['brevo_reminder_id'] = '';
		self::maybe_schedule( $booking, $event );
	}

	/**
	 * Schreibt reminder_at, reminder_state und leert die Brevo-Kennung.
	 *
	 * @param int   $id     Buchungs-ID.
	 * @param array $fields reminder_at und reminder_state.
	 */
	protected static function write_reminder_fields( $id, $fields ) {
		global $wpdb;

		$wpdb->update( // phpcs:ignore WordPress.DB
			FFBooking_Install::table_bookings(),
			array(
				'reminder_at'       => $fields['reminder_at'],
				'reminder_state'    => $fields['reminder_state'],
				'reminder_sent'     => FFBooking_Cron::STATE_OPEN === $fields['reminder_state'] ? 0 : 1,
				'brevo_reminder_id' => '',
			),
			array( 'id' => (int) $id ),
			array( '%s', '%s', '%d', '%s' ),
			array( '%d' )
		);
	}

	/*
	 * ------------------------------------------------------------------
	 * Oberflaeche
	 * ------------------------------------------------------------------
	 */

	/**
	 * Aktion ffbooking_mail_card_after_mode: gibt die Auswahl in der Karte einer Mail aus.
	 *
	 * Ein neuer Termintyp hat noch keine ID. Mit der ID 0 wuerde die Auswahl die globale Einstellung
	 * zeigen und jede Aenderung sofort global speichern. Darum gibt es sie erst nach dem ersten Speichern,
	 * bis dahin erbt der Termintyp die globale Einstellung.
	 *
	 * @param string $key           Mail-Schluessel.
	 * @param int    $event_type_id 0 heisst global oder ein neuer Termintyp.
	 * @param bool   $is_event      Karte eines Termintyps.
	 */
	public static function render_card( $key, $event_type_id = 0, $is_event = false ) {
		if ( $is_event && (int) $event_type_id <= 0 ) {
			if ( in_array( $key, self::KEYS, true ) && FFBooking_Brevo::is_configured() ) {
				echo '<p class="description ffb-brevo-choice-later">' . esc_html__( 'Brevo template: Save the appointment type first, then you can choose one here. Until then the global setting applies.', 'fines-finest-booking' ) . '</p>';
			}
			return;
		}

		echo self::selector_html( $key, (int) $event_type_id ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- selector_html() escapt jeden Wert selbst.
	}

	/**
	 * Auswahl der Brevo-Vorlage fuer eine Mail. Leer ohne Brevo-Schluessel und bei Mails an die Betreiber*in.
	 *
	 * @param string $key           Mail-Schluessel.
	 * @param int    $event_type_id 0 heisst global.
	 * @param string $message       Meldung nach dem Speichern.
	 * @param bool   $is_error      Meldung rot statt gruen.
	 * @param bool   $force         Vorlagenliste frisch holen.
	 * @return string HTML.
	 */
	public static function selector_html( $key, $event_type_id = 0, $message = '', $is_error = false, $force = false ) {
		if ( ! in_array( $key, self::KEYS, true ) || ! FFBooking_Brevo::is_configured() ) {
			return '';
		}

		$event_type_id = max( 0, (int) $event_type_id );
		$current       = self::choice( $key, $event_type_id );
		$templates     = self::templates( $force );
		$field_id      = 'ffb-brevo-' . $key . '-' . $event_type_id;
		$problem       = '';

		$options = array();
		// Werte, bei denen Brevo verschickt: Die Karte klappt dann die Texte der Plugin-Mail ein (Rueckfall).
		$brevo   = array();
		if ( $event_type_id > 0 ) {
			$global = self::choice( $key, 0 );
			if ( $global > 0 ) {
				$brevo[] = 'inherit';
				$global_name = is_array( $templates ) && isset( $templates[ $global ] ) ? $templates[ $global ]['name'] : '#' . $global;
				/* translators: %s: name of the Brevo template */
				$options['inherit'] = sprintf( __( 'As in the global setting (Brevo: %s)', 'fines-finest-booking' ), $global_name );
			} else {
				$options['inherit'] = __( 'As in the global setting (plugin email)', 'fines-finest-booking' );
			}
		}
		$options['0'] = __( 'Plugin email', 'fines-finest-booking' );

		if ( is_wp_error( $templates ) ) {
			/* translators: %s: error message */
			$problem = sprintf( __( 'Could not load the templates from Brevo: %s', 'fines-finest-booking' ), $templates->get_error_message() );
		} else {
			foreach ( $templates as $id => $template ) {
				/* translators: 1: name of the Brevo template, 2: template ID */
				$options[ (string) $id ] = sprintf( __( 'Brevo: %1$s (#%2$d)', 'fines-finest-booking' ), $template['name'], $id );
			}
		}

		if ( null !== $current && $current > 0 && ! isset( $options[ (string) $current ] ) ) {
			/* translators: %d: template ID */
			$options[ (string) $current ] = sprintf( __( 'Brevo: #%d (deleted or inactive)', 'fines-finest-booking' ), $current );
			$gone                           = is_wp_error( $templates ) ? '' : (string) $current;
			if ( ! is_wp_error( $templates ) ) {
				$problem = __( 'The chosen template is deleted or inactive in Brevo. Until you pick another one, the plugin sends its own email.', 'fines-finest-booking' );
			}
		}

		$selected = null === $current ? 'inherit' : (string) $current;
		foreach ( array_keys( $options ) as $value ) {
			// Eine geloeschte Vorlage verschickt nichts: Die Karte zeigt dann weiter die Texte der Plugin-Mail.
			if ( (int) $value > 0 && ( ! isset( $gone ) || (string) $value !== $gone ) ) {
				$brevo[] = (string) $value;
			}
		}

		$out  = '<div class="ffb-brevo-choice" data-ffb-brevo-key="' . esc_attr( $key ) . '" data-ffb-brevo-event="' . esc_attr( (string) $event_type_id ) . '" data-ffb-brevo-nonce="' . esc_attr( function_exists( 'wp_create_nonce' ) ? wp_create_nonce( 'ffbooking_brevo_template' ) : '' ) . '" data-ffb-brevo-failed="' . esc_attr( __( 'That did not work. Reload the page and try again.', 'fines-finest-booking' ) ) . '">';
		$out .= '<p><label for="' . esc_attr( $field_id ) . '"><strong>' . esc_html__( 'Send with', 'fines-finest-booking' ) . '</strong></label><br>';
		$out .= '<select id="' . esc_attr( $field_id ) . '" name="' . esc_attr( 'ffb_brevo_mail[' . $key . ']' ) . '" data-ffb-brevo-select>';
		foreach ( $options as $value => $label ) {
			$out .= '<option value="' . esc_attr( (string) $value ) . '"' . ( in_array( (string) $value, $brevo, true ) ? ' data-ffb-brevo="1"' : '' ) . ( (string) $value === $selected ? ' selected' : '' ) . '>' . esc_html( $label ) . '</option>';
		}
		$out .= '</select> ';
		$out .= '<button type="button" class="button button-small" data-ffb-brevo-do="reload">' . esc_html__( 'Reload', 'fines-finest-booking' ) . '</button> ';
		$out .= '<button type="button" class="button button-small" data-ffb-brevo-do="create">' . esc_html__( 'Create starter template in Brevo', 'fines-finest-booking' ) . '</button></p>';

		if ( '' !== $problem ) {
			$out .= '<p class="ffb-brevo-choice__problem" style="color:#b32d2e;">' . esc_html( $problem ) . '</p>';
		}
		if ( '' !== $message ) {
			$out .= '<p class="ffb-brevo-choice__msg" role="status" style="color:' . ( $is_error ? '#b32d2e' : '#00a32a' ) . ';">' . esc_html( $message ) . '</p>';
		}

		$out .= '<p class="description">' . esc_html__( 'If Brevo fails, the plugin email with the texts below goes out instead.', 'fines-finest-booking' ) . '</p>';
		$out .= '<details class="ffb-help"><summary>' . esc_html__( 'What to know about Brevo templates', 'fines-finest-booking' ) . '</summary>';
		$out .= '<p>' . esc_html__( 'Use the values as {{ params.VORNAME }}, {{ params.DATUM }} and so on. The confirmation, reminder and rescheduled templates must contain {{ params.ABSAGE_LINK }}, otherwise the plugin does not save them.', 'fines-finest-booking' ) . '</p>';
		$out .= '<p>' . esc_html__( 'Brevo counts opens and clicks, also for booking emails. Only the Enterprise plan can switch that off. The cancellation link stays safe: nothing is cancelled until the customer clicks "Yes, cancel appointment".', 'fines-finest-booking' ) . '</p>';
		if ( 'reminder' === $key ) {
			$out .= '<p>' . esc_html__( 'With a Brevo template the plugin schedules the reminder at Brevo up to 72 hours ahead. Brevo then sends it on time, even if nobody visits the website.', 'fines-finest-booking' ) . '</p>';
		}
		$out .= '</details>';
		$out .= '</div>';

		return $out;
	}

	/**
	 * AJAX: speichern, neu laden, Startvorlage anlegen. Antwortet mit dem neuen HTML der Auswahl.
	 */
	public static function ajax() {
		check_ajax_referer( 'ffbooking_brevo_template', 'nonce' );
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( array( 'message' => __( 'You are not allowed to do this.', 'fines-finest-booking' ) ), 403 );
		}

		$do    = isset( $_POST['do'] ) ? sanitize_key( wp_unslash( $_POST['do'] ) ) : '';
		$key   = isset( $_POST['key'] ) ? sanitize_key( wp_unslash( $_POST['key'] ) ) : '';
		$event = isset( $_POST['event'] ) ? absint( wp_unslash( $_POST['event'] ) ) : 0;
		$value = isset( $_POST['value'] ) ? sanitize_text_field( wp_unslash( $_POST['value'] ) ) : '0';

		wp_send_json_success( array( 'html' => self::handle( $do, $key, $event, $value ) ) );
	}

	/**
	 * Fuehrt eine Aktion der Auswahl aus, ohne WordPress-AJAX drumherum.
	 *
	 * @param string $do    save, reload oder create.
	 * @param string $key   Mail-Schluessel.
	 * @param int    $event Termintyp-ID, 0 heisst global.
	 * @param string $value Neuer Wert bei save.
	 * @return string HTML der Auswahl.
	 */
	public static function handle( $do, $key, $event, $value ) {
		$message  = '';
		$is_error = false;
		$force    = false;

		if ( 'save' === $do ) {
			$result = self::save_choice( $key, $event, 'inherit' === $value ? 'inherit' : (int) $value );
			if ( is_wp_error( $result ) ) {
				$message  = $result->get_error_message();
				$is_error = true;
			} else {
				$message = __( 'Saved.', 'fines-finest-booking' );
			}
		} elseif ( 'reload' === $do ) {
			$force = true;
		} elseif ( 'create' === $do ) {
			$id = self::create_start_template( $key );
			if ( is_wp_error( $id ) ) {
				/* translators: %s: error message */
				$message  = sprintf( __( 'Brevo did not create the template: %s', 'fines-finest-booking' ), $id->get_error_message() );
				$is_error = true;
			} else {
				$saved = self::save_choice( $key, $event, $id );
				$force = true;
				if ( is_wp_error( $saved ) ) {
					/* translators: 1: template ID, 2: error message */
					$message  = sprintf( __( 'Template #%1$d created in Brevo, but not selected: %2$s', 'fines-finest-booking' ), $id, $saved->get_error_message() );
					$is_error = true;
				} else {
					$message = self::$reused
						/* translators: %d: template ID */
						? sprintf( __( 'Template #%d already exists in Brevo and is now selected.', 'fines-finest-booking' ), $id )
						/* translators: %d: template ID */
						: sprintf( __( 'Template #%d created in Brevo and selected. You can change its design in the Brevo editor.', 'fines-finest-booking' ), $id );
				}
			}
		}

		return self::selector_html( $key, $event, $message, $is_error, $force );
	}

	/**
	 * Aktion ffbooking_mail_texts_saved: speichert die Auswahl aus dem Formular von Paket 2.
	 *
	 * Nonce und Recht hat das Formular schon geprueft, bevor es die Aktion ausloest. Fehler
	 * (etwa Vorlage ohne Absage-Link) zeigt der naechste Seitenaufruf rot an.
	 *
	 * @param int $event_type_id 0 heisst global.
	 */
	public static function save_from_form( $event_type_id = 0 ) {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- geprueft im Formular, das die Aktion ausloest.
		$input = isset( $_POST['ffb_brevo_mail'] ) && is_array( $_POST['ffb_brevo_mail'] ) ? map_deep( wp_unslash( $_POST['ffb_brevo_mail'] ), 'sanitize_text_field' ) : array();

		$errors = self::save_from_input( (int) $event_type_id, $input );
		if ( $errors ) {
			set_transient( 'ffbooking_brevo_save_errors_' . get_current_user_id(), $errors, 5 * MINUTE_IN_SECONDS );
		}
	}

	/**
	 * Speichert die Auswahl aller Mails aus einem Formular. Nur Geaendertes geht zu Brevo.
	 *
	 * @param int   $event_type_id 0 heisst global.
	 * @param array $input         Mail-Schluessel => Wert (ID, '0' oder 'inherit').
	 * @return string[] Fehlermeldungen, je mit dem Namen der Mail vorn.
	 */
	public static function save_from_input( $event_type_id, $input ) {
		if ( ! FFBooking_Brevo::is_configured() ) {
			return array();
		}

		$errors = array();
		foreach ( self::KEYS as $key ) {
			if ( ! isset( $input[ $key ] ) ) {
				continue;
			}
			$value   = 'inherit' === $input[ $key ] ? 'inherit' : max( 0, (int) $input[ $key ] );
			$current = self::choice( $key, $event_type_id );
			$now     = null === $current ? 'inherit' : (int) $current;
			if ( $now === $value ) {
				continue;
			}

			$result = self::save_choice( $key, $event_type_id, $value );
			if ( is_wp_error( $result ) ) {
				$errors[] = FFBooking_Mail_Texts::label( $key ) . ': ' . $result->get_error_message();
			}
		}

		return $errors;
	}

	/**
	 * Kleines Skript fuer die Auswahl, haengt am Admin-Skript des Plugins.
	 *
	 * @param string $hook Aktuelle Seite.
	 */
	public static function assets( $hook ) {
		if ( false === strpos( (string) $hook, 'ffbooking' ) || ! FFBooking_Brevo::is_configured() || ! wp_script_is( 'ffbooking-admin', 'enqueued' ) ) {
			return;
		}

		$script = <<<'JS'
(function () {
	function send(box, data) {
		var body = new FormData();
		body.append('action', 'ffbooking_brevo_template');
		body.append('nonce', box.getAttribute('data-ffb-brevo-nonce'));
		body.append('key', box.getAttribute('data-ffb-brevo-key'));
		body.append('event', box.getAttribute('data-ffb-brevo-event'));
		Object.keys(data).forEach(function (k) { body.append(k, data[k]); });
		// Wo stand der Tastaturfokus? Der Kasten wird gleich gesperrt und danach ersetzt, der Fokus ginge verloren.
		var held = box.contains(document.activeElement) ? document.activeElement : null;
		var back = '';
		if (held && held.hasAttribute('data-ffb-brevo-select')) { back = '[data-ffb-brevo-select]'; }
		if (held && held.getAttribute('data-ffb-brevo-do')) { back = '[data-ffb-brevo-do="' + held.getAttribute('data-ffb-brevo-do') + '"]'; }
		function refocus(target) {
			// Nur zurueckholen, wenn der Fokus inzwischen nirgends anders hingewandert ist.
			var now = document.activeElement;
			var free = !now || now === document.body || box.contains(now);
			var el = back && free ? target.querySelector(back) : null;
			if (el) { el.focus(); }
		}
		box.setAttribute('aria-busy', 'true');
		box.querySelectorAll('select,button').forEach(function (el) { el.disabled = true; });
		fetch(window.ajaxurl, { method: 'POST', credentials: 'same-origin', body: body })
			.then(function (r) { return r.json(); })
			.then(function (r) {
				if (r && r.success && r.data && r.data.html) {
					var wrap = document.createElement('div');
					wrap.innerHTML = r.data.html;
					var fresh = wrap.firstElementChild;
					if (fresh) {
						var free = !document.activeElement || document.activeElement === document.body || box.contains(document.activeElement);
						box.replaceWith(fresh);
						var s = fresh.querySelector('[data-ffb-brevo-select]');
						if (s) { mark(s); }
						var el = back && free ? fresh.querySelector(back) : null;
						if (el) { el.focus(); }
						return;
					}
				}
				throw new Error('bad answer');
			})
			.catch(function () {
				box.removeAttribute('aria-busy');
				box.querySelectorAll('select,button').forEach(function (el) { el.disabled = false; });
				var p = document.createElement('p');
				p.style.color = '#b32d2e';
				p.setAttribute('role', 'alert');
				p.textContent = box.getAttribute('data-ffb-brevo-failed') || 'Error';
				box.appendChild(p);
				refocus(box);
			});
	}
	function save(sel) {
		sel.removeAttribute('data-ffb-brevo-pending');
		send(sel.closest('.ffb-brevo-choice'), { do: 'save', value: sel.value });
	}
	function pick(e) {
		return e.target && e.target.closest ? e.target.closest('[data-ffb-brevo-select]') : null;
	}
	function mark(sel) {
		var card = sel.closest('.ffb-mail-card');
		var opt = sel.options[sel.selectedIndex];
		if (!card) { return; }
		var brevo = !!(opt && opt.getAttribute('data-ffb-brevo'));
		var was = card.classList.contains('ffb-mail-card--brevo');
		var first = !card.hasAttribute('data-ffb-brevo-marked');
		card.classList.toggle('ffb-mail-card--brevo', brevo);
		card.setAttribute('data-ffb-brevo-marked', '1');
		// Texte der Plugin-Mail: bei Brevo eingeklappt (Rueckfall), sonst offen. Nur beim Wechsel, damit ein
		// von Hand geoeffneter Block nach "Neu laden" offen bleibt.
		var texts = card.querySelector('.ffb-mail-fallback');
		if (texts && (first || brevo !== was)) { texts.open = !brevo; }
	}
	function markAll() { document.querySelectorAll('[data-ffb-brevo-select]').forEach(mark); }
	if (document.readyState === 'loading') { document.addEventListener('DOMContentLoaded', markAll); } else { markAll(); }
	// Mit der Maus gewaehlt: sofort speichern. Mit der Tastatur aendert jede Pfeiltaste den Wert, darum erst
	// speichern, wenn die Auswahl den Fokus verliert oder Enter kommt. Sonst liefe je Tastendruck eine Anfrage.
	document.addEventListener('keydown', function (e) {
		var sel = pick(e);
		if (!sel) { return; }
		sel.setAttribute('data-ffb-brevo-keys', '1');
		if (e.key === 'Enter' && sel.hasAttribute('data-ffb-brevo-pending')) { e.preventDefault(); save(sel); }
	});
	document.addEventListener('keyup', function (e) {
		// Enter in der aufgeklappten Liste: Der Wert aendert sich erst nach dem Tastendruck.
		var sel = pick(e);
		if (sel && e.key === 'Enter' && sel.hasAttribute('data-ffb-brevo-pending')) { save(sel); }
	});
	['mousedown', 'touchstart'].forEach(function (name) {
		document.addEventListener(name, function (e) {
			var sel = pick(e);
			if (sel) { sel.removeAttribute('data-ffb-brevo-keys'); }
		}, { passive: true });
	});
	document.addEventListener('change', function (e) {
		var sel = pick(e);
		if (!sel) { return; }
		mark(sel);
		if (sel.hasAttribute('data-ffb-brevo-keys') && document.activeElement === sel) {
			sel.setAttribute('data-ffb-brevo-pending', '1');
			return;
		}
		save(sel);
	});
	document.addEventListener('focusout', function (e) {
		var sel = pick(e);
		if (!sel || !sel.hasAttribute('data-ffb-brevo-pending')) { return; }
		// Geht der Fokus auf einen Button desselben Kastens, uebernimmt dessen Klick das Speichern.
		var next = e.relatedTarget && e.relatedTarget.closest ? e.relatedTarget.closest('[data-ffb-brevo-do]') : null;
		if (next && next.closest('.ffb-brevo-choice') === sel.closest('.ffb-brevo-choice')) { return; }
		save(sel);
	});
	document.addEventListener('click', function (e) {
		var btn = e.target.closest ? e.target.closest('[data-ffb-brevo-do]') : null;
		if (!btn) { return; }
		e.preventDefault();
		var box = btn.closest('.ffb-brevo-choice');
		var todo = btn.getAttribute('data-ffb-brevo-do');
		var open = box.querySelector('[data-ffb-brevo-select][data-ffb-brevo-pending]');
		// Eine noch nicht gespeicherte Auswahl geht bei "Neu laden" nicht verloren.
		if (open && todo === 'reload') { save(open); return; }
		send(box, { do: todo });
	});
})();
JS;

		wp_add_inline_script( 'ffbooking-admin', $script );
	}

	/**
	 * Gelber Hinweis, solange der letzte Versand ueber Brevo gescheitert ist.
	 */
	public static function admin_notice() {
		if ( ! current_user_can( 'manage_options' ) || ! FFBooking_Brevo::is_configured() ) {
			return;
		}
		$screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
		$id     = $screen ? (string) $screen->id : '';

		$saved = 'ffbooking_brevo_save_errors_' . get_current_user_id();
		$fails = get_transient( $saved );
		if ( is_array( $fails ) && $fails ) {
			delete_transient( $saved );
			echo '<div class="notice notice-error"><p>' . esc_html__( 'These Brevo templates were not saved:', 'fines-finest-booking' ) . '</p><ul>';
			foreach ( $fails as $fail ) {
				echo '<li>' . esc_html( (string) $fail ) . '</li>';
			}
			echo '</ul></div>';
		}

		if ( 'dashboard' !== $id && false === strpos( $id, 'ffbooking' ) ) {
			return;
		}

		$status = get_option( self::STATUS_OPTION, false );
		if ( ! is_array( $status ) || empty( $status['time'] ) ) {
			return;
		}

		printf(
			'<div class="notice notice-warning"><p>%s</p></div>',
			esc_html(
				sprintf(
					/* translators: 1: date and time, 2: error message */
					__( 'Fines Finest Booking: Brevo could not send a booking email on %1$s (%2$s). The plugin email went out instead. This notice disappears as soon as sending through Brevo works again.', 'fines-finest-booking' ),
					wp_date( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), (int) $status['time'] ),
					(string) $status['message']
				)
			)
		);
	}

	/*
	 * ------------------------------------------------------------------
	 * HTTP
	 * ------------------------------------------------------------------
	 */

	/**
	 * Anfrage an Brevo.
	 *
	 * @param string     $method  GET, POST oder DELETE.
	 * @param string     $path    Pfad ab /v3, etwa /smtp/email.
	 * @param array|null $body    Inhalt als Feld, wird JSON.
	 * @param int        $timeout Sekunden.
	 * @return array|WP_Error status (int) und body (Feld aus dem JSON).
	 */
	public static function request( $method, $path, $body = null, $timeout = self::TIMEOUT ) {
		if ( ! FFBooking_Brevo::is_configured() ) {
			return new WP_Error( 'ffbooking_brevo_off', __( 'No API key saved.', 'fines-finest-booking' ) );
		}

		$args = array(
			'method'  => $method,
			'timeout' => $timeout,
			'headers' => array(
				'api-key' => (string) ffbooking_get_setting( 'brevo_api_key' ),
				'accept'  => 'application/json',
			),
		);
		if ( null !== $body ) {
			$args['headers']['Content-Type'] = 'application/json';
			$args['body']                    = wp_json_encode( $body );
		}

		$response = wp_remote_request( self::API . $path, $args );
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

		$decoded = json_decode( (string) wp_remote_retrieve_body( $response ), true );

		return array(
			'status' => (int) wp_remote_retrieve_response_code( $response ),
			'body'   => is_array( $decoded ) ? $decoded : array(),
		);
	}

	/**
	 * Fehler aus einer Antwort von Brevo, mit Meldung und Code von Brevo.
	 *
	 * @param array $result Ergebnis von request().
	 * @return WP_Error
	 */
	public static function http_error( $result ) {
		$status  = (int) $result['status'];
		$message = isset( $result['body']['message'] ) ? (string) $result['body']['message'] : '';
		$code    = isset( $result['body']['code'] ) ? (string) $result['body']['code'] : '';

		if ( '' === $message ) {
			/* translators: %d: HTTP status code */
			$message = sprintf( __( 'Brevo responded with status %d.', 'fines-finest-booking' ), $status );
		} elseif ( '' !== $code ) {
			$message .= ' (' . $code . ')';
		}

		return new WP_Error( 'ffbooking_brevo_http_' . $status, $message, $status );
	}
}
