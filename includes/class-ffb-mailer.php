<?php
/**
 * Mailversand: die Buchungs-Mails aus Textbausteinen, Technik-Mails, Einladungen.
 *
 * @package FinesFinestBooking
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Baut und verschickt die Mails inklusive ICS-Anhang.
 */
class FFBooking_Mailer {

	/**
	 * Ist gerade eine Mail dieses Plugins im Versand? Nur dann fasst add_plain_text() sie an.
	 *
	 * @var bool
	 */
	protected static $own_mail = false;

	/**
	 * Ergebnis des letzten dispatch(), siehe last_dispatch().
	 *
	 * @var array
	 */
	protected static $last_dispatch = array(
		'sent'  => false,
		'route' => '',
		'error' => '',
	);

	/**
	 * Fehlermeldung des letzten gescheiterten wp_mail() waehrend dispatch().
	 *
	 * @var string
	 */
	protected static $mail_error = '';

	/**
	 * Vom Plugin gebaute mailto-Links, Link => Adresse. Die Textfassung zeigt dafuer nur die Adresse.
	 *
	 * @var array
	 */
	protected static $mailto_links = array();

	/**
	 * Absendername: die Einstellung, sonst der Titel der Website. WordPress liefert den Titel fuer HTML
	 * maskiert ("Mueller &amp; Co"). In Absender, Kalenderdatei und Betreff steht er als Text, darum zurueckgewandelt.
	 *
	 * @return string
	 */
	public static function from_name() {
		$name = (string) ffbooking_get_setting( 'from_name', '' );
		if ( '' === trim( $name ) ) {
			$name = (string) get_bloginfo( 'name' );
		}

		return trim( wp_specialchars_decode( $name, ENT_QUOTES ) );
	}

	/**
	 * Standard-Header.
	 *
	 * @return array
	 */
	protected static function headers() {
		$from_name = self::from_name();

		return array(
			'Content-Type: text/html; charset=UTF-8',
			sprintf( 'From: %s <%s>', $from_name, ffbooking_from_email() ),
		);
	}

	/**
	 * Eigene Absenderadresse fuer Benachrichtigungen an die Betreiber*in, geprueft.
	 *
	 * @return string Leer, wenn keine oder keine gueltige Adresse hinterlegt ist.
	 */
	public static function notify_from_email() {
		$email = sanitize_email( (string) ffbooking_get_setting( 'notify_from_email', '' ) );

		return is_email( $email ) ? $email : '';
	}

	/**
	 * Header fuer Mails an die Betreiber*in (Benachrichtigungen, technische Hinweise).
	 *
	 * Ist eine eigene Absenderadresse hinterlegt, steht sie im From-Header. SMTP-Plugins
	 * wie Fluent SMTP waehlen ihre Verbindung nach dieser Adresse. Ohne Eintrag gelten
	 * die Standard-Header. Der Name verliert Zeilenumbrueche und Zeichen, die den Header stoeren.
	 *
	 * @return array
	 */
	public static function headers_notify() {
		$headers = self::headers();
		$email   = self::notify_from_email();
		if ( '' === $email ) {
			return $headers;
		}

		$name = (string) ffbooking_get_setting( 'notify_from_name', '' );
		$name = trim( preg_replace( '/\s+/', ' ', preg_replace( '/[\r\n"<>,;:\\\\]+/', ' ', wp_specialchars_decode( $name, ENT_QUOTES ) ) ) );
		if ( '' === $name ) {
			$name = trim( preg_replace( '/\s+/', ' ', preg_replace( '/[\r\n"<>,;:\\\\]+/', ' ', self::from_name() ) ) );
		}

		$headers[1] = '' !== $name ? sprintf( 'From: %s <%s>', $name, $email ) : 'From: ' . $email;

		return $headers;
	}

	/**
	 * Standard-Header plus Reply-To auf die Person, die gebucht hat.
	 *
	 * Nie fuer die Mail "Neue Anfrage" (operator_request): Sie enthaelt den Link zur Entscheidung. Eine Antwort
	 * mit Zitat schickte ihn an die Person, und sie koennte sich selbst bestaetigen.
	 *
	 * Fuer Mails an die Betreiberin: Ein Klick auf Antworten geht an die Kundin, nicht an
	 * die eigene Adresse. Ohne Reply-To sind Absender und Empfaenger oft gleich, das
	 * kostet bei Spamfiltern Punkte.
	 *
	 * @param array $booking  Buchung.
	 * @param bool  $notify   True bei Mails an die Betreiber*in: dann gilt deren eigene Absenderadresse, falls hinterlegt.
	 * @return array
	 */
	public static function headers_reply_to( $booking, $notify = false ) {
		$headers = $notify ? self::headers_notify() : self::headers();
		$email   = isset( $booking['email'] ) ? sanitize_email( $booking['email'] ) : '';
		if ( ! is_email( $email ) ) {
			return $headers;
		}

		// Zeichen, die einen Header brechen oder die Adressangabe stoeren, fliegen raus.
		$name = isset( $booking['name'] ) ? trim( preg_replace( '/[\r\n"<>,;:\\\\]+/', ' ', (string) $booking['name'] ) ) : '';
		$name = trim( preg_replace( '/\s+/', ' ', $name ) );

		// Ohne Anfuehrungszeichen: wp_mail() reicht den Namen samt Anfuehrungszeichen an PHPMailer weiter,
		// der sie dann maskiert. Das Quoting uebernimmt PHPMailer selbst.
		$headers[] = '' !== $name ? sprintf( 'Reply-To: %s <%s>', $name, $email ) : 'Reply-To: ' . $email;

		return $headers;
	}

	/**
	 * Haengt an jede eigene HTML-Mail eine Nur-Text-Fassung.
	 *
	 * Reines HTML ohne Textteil kostet bei Spamfiltern Punkte. Der Hook fasst nur
	 * Mails an, die dieses Plugin selbst verschickt (siehe dispatch()), nie die
	 * anderer Plugins.
	 *
	 * Mit der Textfassung stellt er auch den Typ auf multipart/alternative. PHPMailer
	 * tut das beim Senden selbst. Mail-Plugins mit eigener Schnittstelle zum Anbieter
	 * lesen den Typ aber vorher: Fluent SMTP schickt bei Brevo die Textfassung nur
	 * mit, wenn dort multipart/alternative steht. Bis Version 1.3.0 liess es sie still weg.
	 *
	 * @param PHPMailer $mailer Mailer-Objekt.
	 */
	public static function add_plain_text( $mailer ) {
		if ( ! self::$own_mail || ! is_object( $mailer ) || empty( $mailer->Body ) ) {
			return;
		}
		if ( ! empty( $mailer->AltBody ) ) {
			return;
		}
		if ( 'text/html' !== strtolower( (string) $mailer->ContentType ) ) {
			return;
		}

		$text = self::html_to_text( $mailer->Body );
		if ( '' === $text ) {
			return;
		}

		$mailer->AltBody     = $text;
		$mailer->ContentType = 'multipart/alternative';
	}

	/**
	 * Macht aus dem HTML einer Mail eine lesbare Nur-Text-Fassung.
	 *
	 * Links erscheinen mit ihrer Adresse, sonst fehlt in der Textfassung zum Beispiel der
	 * Absage-Link. Die Zellen einer Tabellenzeile stehen mit Doppelpunkt hintereinander,
	 * jede Zeile und jeder Absatz beginnt neu.
	 *
	 * @param string $html HTML der Mail.
	 * @return string
	 */
	public static function html_to_text( $html ) {
		$text = (string) $html;

		// Kopfbereich, Stile und Skripte tragen keinen Text.
		$text = preg_replace( '#<(head|style|script)[^>]*>.*?</\1>#is', '', $text );

		// Das Logo ueber der Ueberschrift faellt weg, die Textfassung beginnt mit der Ueberschrift.
		$text = preg_replace( '#<a\s[^>]*>\s*<img\s[^>]*>\s*</a>(?=\s*</td>\s*</tr>\s*<tr>\s*<td[^>]*>\s*<h1)#i', '', $text );

		// Links: Beschriftung und Adresse, bei gleichem Text nur die Adresse.
		$text = preg_replace_callback( '#<a\s[^>]*?href\s*=\s*(["\'])(.*?)\1[^>]*>(.*?)</a>#is', array( __CLASS__, 'text_link' ), $text );

		// Beschriftung und Wert einer Zeile mit Doppelpunkt trennen.
		$text = preg_replace( '#</td>\s*<td[^>]*>#i', ': ', $text );

		// Absaetze und Ueberschriften enden mit einer Leerzeile, Tabellenzeilen und Listenpunkte mit einem Umbruch.
		$text = preg_replace( '#</(p|div|h[1-6]|table)\s*>#i', "\n\n", $text );
		$text = preg_replace( '#<br\s*/?>|</(tr|li)\s*>#i', "\n", $text );

		$text = wp_strip_all_tags( $text );
		$text = html_entity_decode( $text, ENT_QUOTES, 'UTF-8' );
		$text = preg_replace( "/[ \t]+/", ' ', $text );
		$text = preg_replace( "/ *\n */", "\n", $text );
		$text = preg_replace( "/\n{3,}/", "\n\n", $text );

		return trim( $text );
	}

	/**
	 * Ein Link fuer die Textfassung: "Beschriftung (Adresse)".
	 *
	 * @param array $match Treffer aus html_to_text().
	 * @return string
	 */
	protected static function text_link( $match ) {
		$url   = trim( html_entity_decode( $match[2], ENT_QUOTES, 'UTF-8' ) );
		// Ein verlinktes Bild (Logo im Fuss) steht mit seinem Alternativtext da, in einer eigenen Zeile.
		$label = preg_replace( '#<img\s[^>]*?alt\s*=\s*(["\'])(.*?)\1[^>]*>#is', '$2', $match[3], -1, $images );
		$label = html_entity_decode( wp_strip_all_tags( $label ), ENT_QUOTES, 'UTF-8' );
		$label = trim( preg_replace( '/\s+/', ' ', $label ) );

		if ( isset( self::$mailto_links[ $url ] ) ) {
			// Ohne die Kodierung und den Betreff des Links.
			$url = self::$mailto_links[ $url ];
		} elseif ( 0 === stripos( $url, 'mailto:' ) ) {
			$url = substr( $url, 7 );
		}
		if ( '' === $label || $label === $url ) {
			return $url;
		}

		return $label . ' (' . $url . ')' . ( $images ? "\n\n" : '' );
	}

	/**
	 * Verschickt eine eigene HTML-Mail ueber wp_mail().
	 *
	 * Die Markierung sorgt dafuer, dass add_plain_text() nur Mails dieses Plugins anfasst.
	 * Welchen Weg die Mail genommen hat, steht danach in last_dispatch().
	 *
	 * @param string     $to          Empfaenger.
	 * @param string     $subject     Betreff.
	 * @param string     $html        HTML der Mail.
	 * @param array      $attachments Anhaenge.
	 * @param array|null $headers     Header, ohne Angabe die Standard-Header.
	 * @param array      $fallback    headers und html fuer den Ersatzweg, wenn die eigene Absenderadresse fuer
	 *                                Benachrichtigungen abgelehnt wird. Ohne Angabe wird nur der Absender getauscht.
	 * @return bool Ob wp_mail() den Versand angenommen hat.
	 */
	public static function dispatch( $to, $subject, $html, $attachments = array(), $headers = null, $fallback = array() ) {
		self::$own_mail   = true;
		self::$mail_error = '';
		$headers          = null === $headers ? self::headers() : (array) $headers;

		// route: notify (eigene Absenderadresse), fallback (Ersatzweg), standard (normaler Absender).
		$route = self::uses_notify_from( $headers ) ? 'notify' : 'standard';
		$error = '';
		$sent  = false;

		add_action( 'wp_mail_failed', array( __CLASS__, 'capture_mail_error' ) );

		try {
			$sent = (bool) wp_mail( $to, $subject, $html, $headers, $attachments );

			// Mit eigener Absenderadresse fuer Benachrichtigungen abgelehnt (etwa weil das SMTP-Plugin
			// sie nicht kennt): einmal mit dem normalen Absender und der Antwortadresse der Person.
			$retry = $sent ? null : self::standard_from_fallback( $headers );
			if ( null !== $retry ) {
				$error            = self::$mail_error;
				self::$mail_error = '';
				$route            = 'fallback';
				$sent             = (bool) wp_mail(
					$to,
					$subject,
					isset( $fallback['html'] ) ? $fallback['html'] : $html,
					isset( $fallback['headers'] ) ? $fallback['headers'] : $retry,
					$attachments
				);
			}

			return $sent;
		} finally {
			// Bei Erfolg ueber den Ersatzweg zaehlt, warum der erste Versuch scheiterte.
			self::$last_dispatch = array(
				'sent'  => $sent,
				'route' => $route,
				'error' => $sent ? $error : ( '' !== self::$mail_error ? self::$mail_error : $error ),
			);
			self::$own_mail      = false;
			remove_filter( 'wp_mail_failed', array( __CLASS__, 'capture_mail_error' ) );
		}
	}

	/**
	 * Wie der letzte Versand lief.
	 *
	 * @return array sent (bool), route (notify, fallback, standard oder leer), error (Meldung des Versands oder leer).
	 */
	public static function last_dispatch() {
		return self::$last_dispatch;
	}

	/**
	 * Merkt sich, was wp_mail() zu einem gescheiterten Versand meldet (Hook wp_mail_failed).
	 *
	 * @param WP_Error $error Fehler.
	 */
	public static function capture_mail_error( $error ) {
		if ( self::$own_mail && is_wp_error( $error ) ) {
			$message          = FFBooking_Mail_Texts::sanitize_line( $error->get_error_message() );
			self::$mail_error = function_exists( 'mb_substr' ) ? mb_substr( $message, 0, 300 ) : substr( $message, 0, 300 );
		}
	}

	/**
	 * Steht in den Headern die eigene Absenderadresse fuer Benachrichtigungen?
	 *
	 * @param array $headers Header.
	 * @return bool
	 */
	protected static function uses_notify_from( array $headers ) {
		$notify = self::notify_from_email();
		if ( '' === $notify ) {
			return false;
		}

		foreach ( $headers as $line ) {
			if ( self::from_line_uses( (string) $line, $notify ) ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Header mit dem normalen Absender statt der eigenen Absenderadresse fuer Benachrichtigungen.
	 *
	 * @param array $headers Header des gescheiterten Versands.
	 * @return array|null Null, wenn die Header die eigene Absenderadresse nicht nutzen.
	 */
	protected static function standard_from_fallback( array $headers ) {
		$notify = self::notify_from_email();
		if ( '' === $notify ) {
			return null;
		}

		$standard = self::headers();
		if ( self::from_line_uses( $standard[1], $notify ) ) {
			return null;
		}

		foreach ( $headers as $index => $line ) {
			if ( self::from_line_uses( (string) $line, $notify ) ) {
				$headers[ $index ] = $standard[1];
				return $headers;
			}
		}

		return null;
	}

	/**
	 * Ob eine Headerzeile die From-Zeile mit dieser Adresse ist, mit Namen ("Name <a@b>") oder ohne ("a@b").
	 *
	 * @param string $line    Headerzeile.
	 * @param string $address E-Mail-Adresse.
	 * @return bool
	 */
	protected static function from_line_uses( $line, $address ) {
		if ( 0 !== stripos( $line, 'From:' ) ) {
			return false;
		}
		$value = trim( substr( $line, 5 ) );
		return false !== stripos( $value, '<' . $address . '>' ) || 0 === strcasecmp( $value, $address );
	}

	/**
	 * Testmail aus den Einstellungen.
	 *
	 * Gebaut wie "Neue Buchung" mit den Beispieldaten der Vorschau und ueber denselben Weg verschickt.
	 * Nur so sagt sie etwas darueber, ob echte Meldungen durch den Spamfilter kommen.
	 *
	 * @param string $to Empfaenger.
	 * @return bool Ob wp_mail() den Versand angenommen hat. Den Weg nennt last_dispatch().
	 */
	public static function send_test( $to ) {
		self::$last_dispatch = array(
			'sent'  => false,
			'route' => '',
			'error' => '',
		);

		$event   = array(
			'id'            => 0,
			'title'         => __( 'Getting to know each other', 'fines-finest-booking' ),
			'duration'      => 30,
			'location'      => 'meet',
			'location_note' => '',
			'mail_texts'    => array(),
			'mail_language' => '',
		);
		$booking = FFBooking_Mails_Admin::sample_booking( $event );
		$mail    = self::render(
			'operator_new',
			$booking,
			array(
				'event' => $event,
				'to'    => (string) $to,
			)
		);

		$mail['subject'] = '[Test] ' . $mail['subject'];

		return self::deliver( $mail, $booking );
	}

	/**
	 * Mail an die Adresse fuer technische Hinweise, wenn die Google-Verbindung gestoert ist oder wieder steht.
	 *
	 * Bis 1.8 ging sie an die Benachrichtigungsadresse, also oft an die Betreiber*in.
	 *
	 * @param string $art   first, reminder oder all_clear.
	 * @param array  $state Stand des Vorfalls aus FFBooking_Google_Alert.
	 * @return bool Ob wp_mail() den Versand angenommen hat.
	 */
	public static function send_google_alert( $art, $state ) {
		$to = self::tech_email();
		if ( ! is_email( $to ) ) {
			return false;
		}

		$site      = wp_parse_url( home_url(), PHP_URL_HOST );
		$seit      = FFBooking_Google_Alert::format_time( $state['since'] );
		$link      = admin_url( 'admin.php?page=ffbooking-settings#ffb-google' );
		$dauerhaft = FFBooking_Google_Alert::is_permanent( $state['kind'] );
		$konto     = FFBooking_Google::connected_account();

		if ( 'all_clear' === $art ) {
			/* translators: %s: host name of the website */
			$subject = sprintf( __( '[%s] Google Calendar works again', 'fines-finest-booking' ), $site );
			$title   = __( 'Google Calendar works again', 'fines-finest-booking' );
			$content = '<p>' . esc_html(
				sprintf(
					/* translators: 1: host name of the website, 2: date and time when the problem began */
					__( 'The booking plugin on %1$s reaches your Google Calendar again. The booking page offers appointments again. The interruption began on %2$s.', 'fines-finest-booking' ),
					$site,
					$seit
				)
			) . '</p>';
			$content .= '<p>' . esc_html__( 'Please check whether someone wanted to book in the meantime. Contact them if needed.', 'fines-finest-booking' ) . '</p>';

			return self::dispatch( $to, $subject, self::wrap( $title, $content ), array(), self::headers_notify() );
		}

		$erklaer = FFBooking_Google_Alert::explain( $state );

		if ( $dauerhaft ) {
			/* translators: %s: host name of the website */
			$subject = sprintf( __( '[%s] Google Calendar disconnected: nobody can book', 'fines-finest-booking' ), $site );
			$title   = __( 'Google Calendar disconnected', 'fines-finest-booking' );
			$satz    = sprintf(
				/* translators: 1: date and time when the problem began, 2: host name of the website */
				__( 'Since %1$s the booking plugin on %2$s cannot reach your Google Calendar. Until you fix this, the booking page offers no appointments.', 'fines-finest-booking' ),
				$seit,
				$site
			);
		} else {
			/* translators: %s: host name of the website */
			$subject = sprintf( __( '[%s] Google Calendar has not been answering for hours', 'fines-finest-booking' ), $site );
			$title   = __( 'Google Calendar is not answering', 'fines-finest-booking' );
			$satz    = sprintf(
				/* translators: 1: date and time when the problem began, 2: host name of the website */
				__( 'Since %1$s Google has not been answering the booking plugin on %2$s reliably. While this lasts, the booking page offers no appointments.', 'fines-finest-booking' ),
				$seit,
				$site
			);
		}

		if ( 'reminder' === $art ) {
			/* translators: %s: subject of the email */
			$subject = sprintf( __( 'Reminder: %s', 'fines-finest-booking' ), $subject );
		}

		$content  = '<p>' . esc_html( $satz ) . '</p>';
		$content .= '<p>' . esc_html( $erklaer['text'] ) . '</p>';

		if ( $dauerhaft ) {
			$schritt = '' !== $konto
				/* translators: %s: email address of the connected Google account */
				? sprintf( __( 'How to fix it: open the Google settings of the plugin, click Disconnect, then Connect with Google, and choose the account %s.', 'fines-finest-booking' ), $konto )
				: __( 'How to fix it: open the Google settings of the plugin, click Disconnect, then Connect with Google.', 'fines-finest-booking' );
			$content .= '<p>' . esc_html( $schritt ) . '</p>';
		}

		$content .= self::detail_block(
			array(
				__( 'Interrupted since', 'fines-finest-booking' ) => $seit,
				__( 'Google reports', 'fines-finest-booking' )    => esc_html( (string) $state['detail'] ),
			)
		);
		$content .= self::button( $link, __( 'Open Google settings', 'fines-finest-booking' ) );
		$content .= '<p>' . esc_html__( 'Until the connection works again, the plugin shows a red notice in the dashboard. You do not get an email for every single error.', 'fines-finest-booking' ) . '</p>';

		return self::dispatch( $to, $subject, self::wrap( $title, $content ), array(), self::headers_notify() );
	}

	/**
	 * Adresse fuer technische Hinweise (Google-Stoerung, Brevo-Fehler). Ab Werk die Adresse der Verwaltung.
	 *
	 * @return string
	 */
	public static function tech_email() {
		$to = (string) ffbooking_get_setting( 'tech_email', get_option( 'admin_email' ) );

		return is_email( $to ) ? $to : (string) get_option( 'admin_email' );
	}

	/**
	 * Adresse fuer Mails zu Buchungen an die Betreiber*in.
	 *
	 * @return string
	 */
	public static function operator_email() {
		return (string) ffbooking_get_setting( 'notify_email', get_option( 'admin_email' ) );
	}

	/**
	 * Technischer Hinweis an die Adresse fuer technische Hinweise, hoechstens einmal am Tag je Betreff.
	 *
	 * @param string $subject Betreff, ohne Praefix. Gleicher Betreff heisst gleicher Hinweis.
	 * @param string $message Text, Leerzeile heisst neuer Absatz. Wird escapt.
	 * @return bool Ob die Mail jetzt rausging. False auch, wenn heute schon eine ging.
	 */
	public static function notify_tech( $subject, $message ) {
		$to = self::tech_email();
		if ( ! is_email( $to ) ) {
			return false;
		}

		$key = 'ffbooking_tech_' . md5( (string) $subject );
		if ( get_transient( $key ) ) {
			return false;
		}

		$site = (string) wp_parse_url( home_url(), PHP_URL_HOST );
		$sent = self::dispatch(
			$to,
			'[' . $site . '] ' . FFBooking_Mail_Texts::sanitize_line( $subject ),
			self::wrap( FFBooking_Mail_Texts::sanitize_line( $subject ), FFBooking_Mail_Texts::paragraphs( esc_html( (string) $message ) ) ),
			array(),
			self::headers_notify()
		);

		if ( $sent ) {
			set_transient( $key, time(), DAY_IN_SECONDS );
		}

		return $sent;
	}

	/**
	 * Formatiert einen UTC-Zeitpunkt lesbar in der Sprache und Zeitzone der Website.
	 *
	 * @param string $utc UTC-Zeit.
	 * @return string
	 */
	public static function format_datetime( $utc ) {
		$timestamp = strtotime( $utc . ' UTC' );

		/* translators: PHP date format for a full date with weekday and time, e.g. "Tuesday, March 3, 2026, 3:00 pm". See https://www.php.net/manual/datetime.format.php */
		return wp_date( __( 'l, F j, Y, g:i a', 'fines-finest-booking' ), $timestamp, ffbooking_timezone() );
	}

	/**
	 * Nur das Datum mit Wochentag, in der Sprache und Zeitzone der Website.
	 *
	 * @param string $utc UTC-Zeit.
	 * @return string
	 */
	public static function date_only( $utc ) {
		$timestamp = strtotime( $utc . ' UTC' );

		/* translators: PHP date format for a full date with weekday, e.g. "Tuesday, March 3, 2026". See https://www.php.net/manual/datetime.format.php */
		return wp_date( __( 'l, F j, Y', 'fines-finest-booking' ), $timestamp, ffbooking_timezone() );
	}

	/**
	 * Nur die Uhrzeit, in der Sprache und Zeitzone der Website.
	 *
	 * @param string $utc UTC-Zeit.
	 * @return string
	 */
	public static function time_only( $utc ) {
		$timestamp = strtotime( $utc . ' UTC' );

		/* translators: PHP date format for a time of day, e.g. "3:00 pm". See https://www.php.net/manual/datetime.format.php */
		return wp_date( __( 'g:i a', 'fines-finest-booking' ), $timestamp, ffbooking_timezone() );
	}

	/**
	 * Zeitzone in Worten, etwa "Berlin time" statt "Europe/Berlin".
	 *
	 * @return string
	 */
	public static function timezone_label() {
		$name = ffbooking_timezone()->getName();

		if ( preg_match( '#/([^/]+)$#', $name, $m ) ) {
			/* translators: %s: city of the time zone, e.g. Berlin */
			return sprintf( __( '%s time', 'fines-finest-booking' ), str_replace( '_', ' ', $m[1] ) );
		}

		return 0 === strpos( $name, '+' ) || 0 === strpos( $name, '-' ) ? 'UTC' . $name : $name;
	}

	/**
	 * Mailsichere Schriften fuer die Auswahl im Reiter E-Mails.
	 *
	 * Ohne Anfuehrungszeichen: Die Stile im Inhalt laufen durch wp_kses(), und das verwirft
	 * Angaben mit kodierten Anfuehrungszeichen.
	 *
	 * @return array Schluessel => array( label, stack ).
	 */
	public static function fonts() {
		return array(
			'helvetica' => array(
				'label' => 'Helvetica, Arial',
				'stack' => 'Helvetica,Arial,sans-serif',
			),
			'georgia'   => array(
				'label' => 'Georgia',
				'stack' => 'Georgia,Times New Roman,serif',
			),
			'verdana'   => array(
				'label' => 'Verdana',
				'stack' => 'Verdana,Geneva,sans-serif',
			),
			'trebuchet' => array(
				'label' => 'Trebuchet MS',
				'stack' => 'Trebuchet MS,Helvetica,sans-serif',
			),
			'tahoma'    => array(
				'label' => 'Tahoma',
				'stack' => 'Tahoma,Verdana,sans-serif',
			),
		);
	}

	/**
	 * Schrift der Mails aus der Einstellung mail_font.
	 *
	 * @return string Wert fuer font-family.
	 */
	public static function font_stack() {
		$fonts = self::fonts();
		$key   = (string) ffbooking_get_setting( 'mail_font', 'helvetica' );

		return isset( $fonts[ $key ] ) ? $fonts[ $key ]['stack'] : $fonts['helvetica']['stack'];
	}

	/**
	 * Eckenradius aus der Einstellung mail_corners.
	 *
	 * @param string $what card oder button.
	 * @return string Wert fuer border-radius.
	 */
	public static function radius( $what = 'card' ) {
		if ( 'square' === ffbooking_get_setting( 'mail_corners', 'round' ) ) {
			return '0';
		}

		return 'button' === $what ? '4px' : '8px';
	}

	/**
	 * Rahmen fuer alle HTML-Mails.
	 *
	 * Helle Flaechen mit fester Textfarbe und color-scheme light, damit der dunkle Modus von
	 * Apple Mail und Gmail keine helle Schrift auf hellem Grund erzeugt.
	 *
	 * @param string $title   Ueberschrift.
	 * @param string $content Inhalt.
	 * @return string
	 */
	protected static function wrap( $title, $content ) {
		$accent  = ffbooking_get_color( 'color_accent' );
		$bg      = ffbooking_get_color( 'color_bg_deep' );
		$surface = ffbooking_get_color( 'color_bg' );
		$text    = ffbooking_get_color( 'color_text' );
		$muted   = ffbooking_get_color( 'color_muted' );
		$logo    = self::logo_html();
		$bottom  = '' !== $logo && 'bottom' === self::logo_position();
		$font    = self::font_stack();
		$radius  = self::radius( 'card' );
		$footer  = self::footer_html( $accent, $bottom );

		// Die Stile der Mail duerfen durch wp_kses(), auch in aelteren WordPress-Versionen.
		add_filter( 'safe_style_css', array( __CLASS__, 'safe_styles' ) );

		ob_start();
		?>
<!DOCTYPE html>
<html lang="<?php echo esc_attr( get_bloginfo( 'language' ) ); ?>">
<head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><meta name="color-scheme" content="light"><meta name="supported-color-schemes" content="light"></head>
<body style="margin:0;padding:0;background:<?php echo esc_attr( $bg ); ?>;color:<?php echo esc_attr( $text ); ?>;">
<table role="presentation" width="100%" cellpadding="0" cellspacing="0" bgcolor="<?php echo esc_attr( $bg ); ?>" style="background:<?php echo esc_attr( $bg ); ?>;padding:32px 16px;">
<tr><td align="center">
<table role="presentation" width="100%" cellpadding="0" cellspacing="0" bgcolor="<?php echo esc_attr( $surface ); ?>" style="max-width:560px;background:<?php echo esc_attr( $surface ); ?>;border-radius:<?php echo esc_attr( $radius ); ?>;overflow:hidden;">
<tr><td style="height:4px;background:<?php echo esc_attr( $accent ); ?>;"></td></tr>
<?php if ( '' !== $logo && ! $bottom ) : ?>
<tr><td style="padding:28px 32px 0;"><?php echo wp_kses( $logo, self::allowed_logo_html(), array( 'http', 'https' ) ); ?></td></tr>
<?php endif; ?>
<tr><td style="padding:32px 32px 8px;">
<h1 style="margin:0 0 16px;font-family:<?php echo esc_attr( $font ); ?>;font-size:22px;line-height:1.3;color:<?php echo esc_attr( $text ); ?>;"><?php echo esc_html( $title ); ?></h1>
</td></tr>
<tr><td style="padding:0 32px 32px;font-family:<?php echo esc_attr( $font ); ?>;font-size:15px;line-height:1.6;color:<?php echo esc_attr( $muted ); ?>;">
<?php echo wp_kses( $content, self::allowed_html(), array( 'http', 'https', 'mailto' ) ); ?>
</td></tr>
<tr><td style="padding:16px 32px 24px;border-top:1px solid <?php echo esc_attr( $bg ); ?>;font-family:<?php echo esc_attr( $font ); ?>;font-size:12px;line-height:1.5;color:<?php echo esc_attr( $muted ); ?>;">
<?php echo $bottom ? wp_kses( $logo, self::allowed_logo_html(), array( 'http', 'https' ) ) : ''; ?>
<?php echo wp_kses( $footer, self::allowed_html(), array( 'http', 'https', 'mailto' ) ); ?>
</td></tr>
</table>
</td></tr>
</table>
</body>
</html>
		<?php
		$html = (string) ob_get_clean();

		remove_filter( 'safe_style_css', array( __CLASS__, 'safe_styles' ) );

		return $html;
	}

	/**
	 * Wo das Logo in den Mails steht.
	 */
	const LOGO_POSITIONS = array( 'top', 'bottom' );

	/**
	 * Prueft die Position des Logos gegen die feste Liste.
	 *
	 * @param mixed $value Eingabe.
	 * @return string top oder bottom, bei allem anderen top.
	 */
	public static function clean_logo_position( $value ) {
		return in_array( $value, self::LOGO_POSITIONS, true ) ? $value : 'top';
	}

	/**
	 * Eingestellte Position des Logos in den Mails.
	 *
	 * @return string top oder bottom.
	 */
	public static function logo_position() {
		return self::clean_logo_position( ffbooking_get_setting( 'mail_logo_position', 'top' ) );
	}

	/**
	 * Logo mit Link zur Website, fuer die Plugin-Mails und die Brevo-Startvorlage.
	 *
	 * @return string HTML, leer ohne Logo.
	 */
	public static function logo_html() {
		$logo = ffbooking_logo_url( 'medium' );
		if ( '' === $logo ) {
			return '';
		}

		$site = trim( (string) get_bloginfo( 'name' ) );
		$site = '' !== $site ? $site : __( 'Website', 'fines-finest-booking' );
		$size = self::logo_size();

		// Outlook am Desktop kennt weder max-width noch max-height und zeigte das Bild sonst in voller Groesse.
		$attributes = $size ? ' width="' . (int) $size[0] . '" height="' . (int) $size[1] . '"' : '';

		// Schrift und Farbe gelten fuer den Alternativtext, solange das Mailprogramm keine Bilder laedt.
		return '<a href="' . esc_url( home_url() ) . '" style="display:inline-block;color:' . esc_attr( ffbooking_get_color( 'color_accent' ) ) . ';font-family:' . esc_attr( self::font_stack() ) . ';font-size:15px;text-decoration:none;">'
			. '<img src="' . esc_url( $logo ) . '" alt="' . esc_attr( $site ) . '"' . $attributes . ' style="display:block;max-width:200px;max-height:64px;width:auto;height:auto;border:0;"></a>';
	}

	/**
	 * Groesse des Logos in der Mail nach den Massen aus der Mediathek.
	 *
	 * @return int[] Breite und Hoehe, leer wenn die Mediathek keine kennt (etwa bei SVG).
	 */
	protected static function logo_size() {
		$id    = (int) ffbooking_get_setting( 'logo_id', 0 );
		$image = $id > 0 && function_exists( 'wp_get_attachment_image_src' ) ? wp_get_attachment_image_src( $id, 'medium' ) : false;

		return is_array( $image ) && isset( $image[1], $image[2] ) ? self::fit_logo( $image[1], $image[2] ) : array();
	}

	/**
	 * Passt Masse in 200 x 64 Pixel ein, ohne zu vergroessern. Dieselbe Grenze wie im Stil des Bildes.
	 *
	 * @param int $width  Breite.
	 * @param int $height Hoehe.
	 * @return int[] Breite und Hoehe, leer bei unbrauchbaren Massen.
	 */
	public static function fit_logo( $width, $height ) {
		$width  = (int) $width;
		$height = (int) $height;
		if ( $width <= 1 || $height <= 1 ) {
			return array();
		}
		$scale = min( 1, 200 / $width, 64 / $height );

		return array( max( 1, (int) round( $width * $scale ) ), max( 1, (int) round( $height * $scale ) ) );
	}

	/**
	 * Erlaubtes HTML fuer logo_html(). Bewusst eine eigene Liste: Inhalt und Fusszeile der Mails (Nutzertexte)
	 * duerfen weiter keine Bilder enthalten.
	 *
	 * @return array
	 */
	protected static function allowed_logo_html() {
		return array(
			'a'   => array(
				'href'  => true,
				'style' => true,
			),
			'img' => array(
				'src'    => true,
				'alt'    => true,
				'width'  => true,
				'height' => true,
				'style'  => true,
			),
		);
	}

	/**
	 * Fusszeile: eigener Text aus mail_footer, sonst der Name der Website als Link wie bis 1.8.
	 *
	 * @param string $accent    Akzentfarbe fuer den Standard-Link.
	 * @param bool   $with_logo Steht das Logo darueber? Dann ersetzt es den Namen der Website.
	 * @return string HTML.
	 */
	protected static function footer_html( $accent, $with_logo = false ) {
		$own = FFBooking_Mail_Texts::sanitize_text( (string) ffbooking_get_setting( 'mail_footer', '' ) );
		if ( '' !== $own ) {
			$own = FFBooking_Mail_Texts::paragraphs( $own, 'margin:0 0 6px;' );
			return $with_logo ? '<table role="presentation" width="100%" cellpadding="0" cellspacing="0"><tr><td style="padding:12px 0 0;">' . $own . '</td></tr></table>' : $own;
		}
		if ( $with_logo ) {
			return '';
		}

		$site = (string) get_bloginfo( 'name' );

		return '<a href="' . esc_url( home_url() ) . '" style="color:' . esc_attr( $accent ) . ';text-decoration:none;">' . esc_html( '' !== trim( $site ) ? $site : __( 'Website', 'fines-finest-booking' ) ) . '</a>';
	}

	/**
	 * Erlaubtes HTML im Inhalt der Mails, fuer wp_kses(). Die Liste fuer Nutzertexte ist schmaler,
	 * siehe FFBooking_Mail_Texts::allowed_user_html().
	 *
	 * @return array
	 */
	protected static function allowed_html() {
		return array(
			'p'      => array( 'style' => true ),
			'a'      => array(
				'href'  => true,
				'style' => true,
			),
			'br'     => array(),
			'strong' => array(),
			'em'     => array(),
			'span'   => array( 'style' => true ),
			'table'  => array(
				'role'        => true,
				'width'       => true,
				'cellpadding' => true,
				'cellspacing' => true,
				'style'       => true,
			),
			'tbody'  => array(),
			'tr'     => array(),
			'td'     => array(
				'style'   => true,
				'align'   => true,
				'width'   => true,
				'valign'  => true,
				'bgcolor' => true,
			),
		);
	}

	/**
	 * Stil-Eigenschaften, die der Rahmen der Mails braucht. Haengt wrap() kurz an safe_style_css.
	 *
	 * @param array $styles Bisher erlaubte Eigenschaften.
	 * @return array
	 */
	public static function safe_styles( $styles ) {
		return array_merge(
			(array) $styles,
			array( 'display', 'letter-spacing', 'text-transform', 'vertical-align', 'border-radius', 'border-left', 'font-family', 'font-size', 'font-weight', 'line-height', 'text-decoration', 'margin', 'padding', 'width', 'height', 'color', 'background', 'background-color' )
		);
	}

	/**
	 * Baut einen Datenblock.
	 *
	 * @param array $rows Zeilen als Label => Wert (HTML, laeuft durch wp_kses_post()).
	 * @return string
	 */
	protected static function detail_block( $rows ) {
		$text  = ffbooking_get_color( 'color_text' );
		$muted = ffbooking_get_color( 'color_muted' );
		$font  = self::font_stack();
		$out   = '<table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="margin:16px 0 24px;">';

		foreach ( $rows as $label => $value ) {
			// Zeilen als Paar [ Beschriftung, Inhalt ]: So ueberschreibt eine gleich beschriftete Zeile keine andere.
			if ( is_array( $value ) ) {
				$label = isset( $value[0] ) ? (string) $value[0] : '';
				$value = isset( $value[1] ) ? (string) $value[1] : '';
			}
			if ( '' === $value ) {
				continue;
			}
			$out .= '<tr><td style="padding:6px 0;font-family:' . esc_attr( $font ) . ';font-size:12px;letter-spacing:0.12em;text-transform:uppercase;color:' . esc_attr( $muted ) . ';width:38%;vertical-align:top;">' . esc_html( $label ) . '</td>';
			$out .= '<td style="padding:6px 0;font-family:' . esc_attr( $font ) . ';font-size:15px;color:' . esc_attr( $text ) . ';">' . wp_kses_post( $value ) . '</td></tr>';
		}

		return $out . '</table>';
	}

	/**
	 * Baut einen Button als Tabelle, damit Outlook ihn richtig zeigt. 44 px hoch (14 + 16 + 14).
	 *
	 * @param string $url   Ziel.
	 * @param string $label Beschriftung.
	 * @return string
	 */
	protected static function button( $url, $label ) {
		$accent  = ffbooking_get_color( 'color_accent' );
		$schrift = FFBooking_Css::on_color( $accent );
		$radius  = self::radius( 'button' );

		return '<table role="presentation" cellpadding="0" cellspacing="0" style="margin:0 0 20px;"><tr><td bgcolor="' . esc_attr( $accent ) . '" style="border-radius:' . esc_attr( $radius ) . ';background:' . esc_attr( $accent ) . ';">'
			. '<a href="' . esc_url( $url ) . '" style="display:inline-block;padding:14px 26px;line-height:16px;background:' . esc_attr( $accent ) . ';color:' . esc_attr( $schrift ) . ';font-family:' . esc_attr( self::font_stack() ) . ';font-size:15px;font-weight:bold;text-decoration:none;border-radius:' . esc_attr( $radius ) . ';">' . esc_html( $label ) . '</a>'
			. '</td></tr></table>';
	}

	/**
	 * Textlink in der Zweitfarbe.
	 *
	 * @param string $url   Ziel.
	 * @param string $label Beschriftung.
	 * @return string
	 */
	protected static function link( $url, $label ) {
		return '<a href="' . esc_url( $url ) . '" style="color:' . esc_attr( ffbooking_get_color( 'color_secondary' ) ) . ';">' . esc_html( $label ) . '</a>';
	}

	/**
	 * Seite, auf der Absage- und Verschieben-Links landen.
	 *
	 * @return string
	 */
	protected static function link_base() {
		$base = ffbooking_get_setting( 'booking_page_url' );

		return $base ? (string) $base : home_url( '/' );
	}

	/**
	 * Storno-Link einer Buchung.
	 *
	 * @param array $booking Buchung.
	 * @return string
	 */
	public static function cancel_url( $booking ) {
		return add_query_arg( 'ffbooking_cancel', $booking['token'], self::link_base() );
	}

	/**
	 * Verschieben-Link einer Buchung: dasselbe Token wie die Absage, Parameter ffbooking_reschedule.
	 *
	 * @param array $booking Buchung.
	 * @return string
	 */
	public static function reschedule_url( $booking ) {
		return add_query_arg( 'ffbooking_reschedule', $booking['token'], self::link_base() );
	}

	/**
	 * Absage-Link fuer die Betreiber*in mit eigenem Schluessel (operator_token). Leer ohne Schluessel.
	 *
	 * @param array $booking Buchung.
	 * @return string
	 */
	public static function operator_cancel_url( $booking ) {
		if ( empty( $booking['operator_token'] ) ) {
			return '';
		}

		return add_query_arg( 'ffbooking_operator_cancel', $booking['operator_token'], self::link_base() );
	}

	/**
	 * Link zur Entscheidung ueber eine Anfrage, mit dem Schluessel der Betreiber*in. Leer ohne Schluessel.
	 *
	 * Steht nur in der Mail "Neue Anfrage". Wer den Link hat, bestaetigt oder lehnt ab. Er gehoert darum nie in
	 * eine Mail oder Antwort an die Person.
	 *
	 * @param array $booking Buchung.
	 * @return string
	 */
	public static function decision_url( $booking ) {
		if ( empty( $booking['operator_token'] ) ) {
			return '';
		}

		return add_query_arg( FFBooking_Requests::PARAM, $booking['operator_token'], self::link_base() );
	}

	/**
	 * Zeigen die Mails den Link "Termin verschieben"?
	 *
	 * Ab Werk nein. Das Paket Verschieben schaltet ihn ueber den Filter ffbooking_reschedule_available
	 * ein, sobald es die Seite dazu gibt, und beachtet dort allow_reschedule des Termintyps.
	 *
	 * @param array $booking Buchung.
	 * @param array $event   Termintyp.
	 * @return bool
	 */
	public static function reschedule_available( $booking, $event ) {
		return (bool) apply_filters( 'ffbooking_reschedule_available', false, $booking, $event );
	}

	/**
	 * Angaben fuer Kalenderdatei und Kalender-Links.
	 *
	 * @param array $booking Buchung.
	 * @param array $event   Termintyp.
	 * @return array summary, location, description.
	 */
	protected static function calendar_details( $booking, $event ) {
		$location = '';
		if ( ! empty( $booking['meet_url'] ) ) {
			$location = $booking['meet_url'];
		} elseif ( isset( $event['location'] ) && 'phone' === $event['location'] ) {
			$location = __( 'Phone', 'fines-finest-booking' );
		} elseif ( ! empty( $event['location_note'] ) ) {
			$location = $event['location_note'];
		}

		$description = wp_strip_all_tags( isset( $event['description'] ) ? (string) $event['description'] : '' );
		if ( ! empty( $booking['meet_url'] ) ) {
			/* translators: %s: video call link */
			$description .= "\n\n" . sprintf( __( 'Video call: %s', 'fines-finest-booking' ), $booking['meet_url'] );
		}

		$from_name = self::from_name();

		return array(
			/* translators: 1: appointment type, 2: name of the host */
			'summary'     => sprintf( __( '%1$s with %2$s', 'fines-finest-booking' ), isset( $event['title'] ) ? $event['title'] : '', $from_name ),
			'location'    => (string) $location,
			'description' => trim( $description ),
		);
	}

	/**
	 * Start und Ende einer Buchung als Zeitstempel. Ohne Ende gilt der Start.
	 *
	 * @param array $booking Buchung.
	 * @return int[]
	 */
	protected static function start_end( $booking ) {
		$start = strtotime( $booking['start_utc'] . ' UTC' );

		return array( $start, ! empty( $booking['end_utc'] ) ? strtotime( $booking['end_utc'] . ' UTC' ) : $start );
	}

	/**
	 * Steht die buchende Person mit einer Gmail-Adresse als Gast im Google-Termin?
	 *
	 * Dann fehlt der Link "Google" in der Bestaetigung: Der Termin kommt ueber die Einladung in ihren Kalender,
	 * der Klick legte einen zweiten Eintrag an, der nach Absage oder Verschieben stehen bliebe. Google-Konten
	 * mit eigener Domain lassen sich an der Adresse nicht erkennen.
	 *
	 * @param array $booking Buchung.
	 * @return bool
	 */
	public static function is_gmail_guest( $booking ) {
		return ! empty( $booking['google_event_id'] )
			&& isset( $booking['email'] )
			&& 1 === preg_match( '/@(gmail|googlemail)\.com\z/i', trim( (string) $booking['email'] ) );
	}

	/**
	 * Link "Google" zum Eintragen. Nichts geht an Google, bevor die Endkund*in klickt.
	 *
	 * @param array $booking Buchung.
	 * @param array $event   Termintyp.
	 * @return string
	 */
	public static function google_url( $booking, $event ) {
		$details             = self::calendar_details( $booking, $event );
		list( $start, $end ) = self::start_end( $booking );

		$params = array(
			'action'   => 'TEMPLATE',
			'text'     => $details['summary'],
			'dates'    => gmdate( 'Ymd\THis\Z', $start ) . '/' . gmdate( 'Ymd\THis\Z', $end ),
			// Google zeigt die Beschreibung als HTML. Umbrueche als <br>, siehe microsoft_url().
			'details'  => str_replace( array( "\r\n", "\n", "\r" ), '<br>', $details['description'] ),
			'location' => $details['location'],
		);

		return 'https://calendar.google.com/calendar/render?' . http_build_query( $params, '', '&', PHP_QUERY_RFC3986 );
	}

	/**
	 * Link "Outlook" zum Eintragen, fuer private Konten (outlook.com, hotmail, live).
	 *
	 * @param array $booking Buchung.
	 * @param array $event   Termintyp.
	 * @return string
	 */
	public static function outlook_url( $booking, $event ) {
		return self::microsoft_url( 'outlook.live.com', $booking, $event );
	}

	/**
	 * Link "Microsoft 365" zum Eintragen, fuer Konten von Firmen und Schulen.
	 *
	 * @param array $booking Buchung.
	 * @param array $event   Termintyp.
	 * @return string
	 */
	public static function microsoft365_url( $booking, $event ) {
		return self::microsoft_url( 'outlook.office.com', $booking, $event );
	}

	/**
	 * Adresse zum Eintragen in Outlook im Web. Nichts geht an Microsoft, bevor die Endkund*in klickt.
	 *
	 * @param string $host    outlook.live.com oder outlook.office.com.
	 * @param array  $booking Buchung.
	 * @param array  $event   Termintyp.
	 * @return string
	 */
	protected static function microsoft_url( $host, $booking, $event ) {
		$details             = self::calendar_details( $booking, $event );
		list( $start, $end ) = self::start_end( $booking );

		$params = array(
			'path'     => '/calendar/action/compose',
			'rru'      => 'addevent',
			'subject'  => $details['summary'],
			'startdt'  => gmdate( 'Y-m-d\TH:i:s\Z', $start ),
			'enddt'    => gmdate( 'Y-m-d\TH:i:s\Z', $end ),
			'location' => $details['location'],
			// Outlook im Web zeigt den Text als HTML. Ein kodierter Umbruch (%0A) ginge ausserdem in esc_url() verloren.
			'body'     => str_replace( array( "\r\n", "\n", "\r" ), '<br>', $details['description'] ),
		);

		return 'https://' . $host . '/calendar/0/deeplink/compose?' . http_build_query( $params, '', '&', PHP_QUERY_RFC3986 );
	}

	/**
	 * Inhalt einer Kalenderdatei.
	 *
	 * Gleiche UID fuer alle Fassungen eines Termins. SEQUENCE kommt aus dem Zaehler ics_sequence
	 * der Buchung, der bei jedem Verschieben und bei der Absage steigt (Paket Verschieben). Eine
	 * Absage hat mindestens SEQUENCE 1, so wie bis 1.8.
	 *
	 * @param array  $booking Buchung.
	 * @param array  $event   Termintyp.
	 * @param string $method  REQUEST oder CANCEL im Anhang der Mails, PUBLISH beim Abruf ueber den Link
	 *                        (FFBooking_Calendar_File).
	 * @return string
	 */
	public static function ics_content( $booking, $event, $method = 'REQUEST' ) {
		$details   = self::calendar_details( $booking, $event );
		$from_name = self::from_name();
		$sequence  = isset( $booking['ics_sequence'] ) ? (int) $booking['ics_sequence'] : 0;
		if ( 'CANCEL' === $method ) {
			$sequence = max( 1, $sequence );
		}

		$lines = array(
			'BEGIN:VCALENDAR',
			'VERSION:2.0',
			'PRODID:-//Fines Finest Booking//EN',
			'CALSCALE:GREGORIAN',
			'METHOD:' . $method,
			'BEGIN:VEVENT',
			'UID:ffb-' . $booking['id'] . '@' . wp_parse_url( home_url(), PHP_URL_HOST ),
			'DTSTAMP:' . gmdate( 'Ymd\THis\Z' ),
			'DTSTART:' . gmdate( 'Ymd\THis\Z', strtotime( $booking['start_utc'] . ' UTC' ) ),
			'DTEND:' . gmdate( 'Ymd\THis\Z', strtotime( $booking['end_utc'] . ' UTC' ) ),
			'SUMMARY:' . self::ics_escape( $details['summary'] ),
			'DESCRIPTION:' . self::ics_escape( $details['description'] ),
			'LOCATION:' . self::ics_escape( $details['location'] ),
			// CN in Anfuehrungszeichen: Ein Doppelpunkt oder Komma im Namen braeche sonst die Zeile.
			'ORGANIZER;CN="' . str_replace( array( '"', "\r", "\n" ), array( "'", ' ', ' ' ), (string) $from_name ) . '":mailto:' . ffbooking_from_email(),
			'STATUS:' . ( 'CANCEL' === $method ? 'CANCELLED' : 'CONFIRMED' ),
			'SEQUENCE:' . $sequence,
			'END:VEVENT',
			'END:VCALENDAR',
		);

		// Zeilen nach 75 Oktetten falten und mit CRLF abschliessen, wie RFC 5545 es verlangt.
		return implode( "\r\n", array_map( array( __CLASS__, 'ics_fold' ), $lines ) ) . "\r\n";
	}

	/**
	 * Stehen in der Buchung die Angaben, die eine Kalenderdatei mindestens braucht: Nummer (fuer die UID),
	 * Start und Ende?
	 *
	 * @param array $booking Buchung.
	 * @return bool
	 */
	protected static function has_ics_basics( $booking ) {
		return ! empty( $booking['id'] )
			&& ! empty( $booking['start_utc'] ) && false !== strtotime( $booking['start_utc'] . ' UTC' )
			&& ! empty( $booking['end_utc'] ) && false !== strtotime( $booking['end_utc'] . ' UTC' );
	}

	/**
	 * Faltet eine Zeile der Kalenderdatei: hoechstens 75 Oktette, Fortsetzungen beginnen mit einem Leerzeichen.
	 * Geteilt wird nie mitten in einem UTF-8-Zeichen.
	 *
	 * @param string $line Zeile ohne Umbruch.
	 * @return string
	 */
	public static function ics_fold( $line ) {
		$line = (string) $line;
		if ( strlen( $line ) <= 75 ) {
			return $line;
		}

		$parts = array();
		$limit = 75;
		while ( strlen( $line ) > $limit ) {
			$cut = $limit;
			// Nicht mitten in einem Mehrbyte-Zeichen teilen: Folgebytes haben die Form 10xxxxxx.
			while ( $cut > 1 && 0x80 === ( ord( $line[ $cut ] ) & 0xC0 ) ) {
				$cut--;
			}
			$parts[] = substr( $line, 0, $cut );
			$line    = substr( $line, $cut );
			$limit   = 74; // Das Leerzeichen am Zeilenanfang zaehlt mit.
		}
		$parts[] = $line;

		return implode( "\r\n ", $parts );
	}

	/**
	 * Inhalt der .htaccess im Zwischenordner: sperrt den Zugriff in Apache 2.4 (mod_authz_core) und in 2.2.
	 *
	 * @return string
	 */
	public static function htaccess_content() {
		return "<IfModule mod_authz_core.c>\n\tRequire all denied\n</IfModule>\n<IfModule !mod_authz_core.c>\n\tOrder allow,deny\n\tDeny from all\n</IfModule>\n";
	}

	/**
	 * Legt die .htaccess im Zwischenordner an und erneuert eine alte, die nur die Schreibweise von Apache 2.2 kennt.
	 *
	 * @param string $dir Ordner.
	 */
	public static function protect_dir( $dir ) {
		$file = $dir . '/.htaccess';
		$have = is_file( $file ) ? (string) @file_get_contents( $file ) : ''; // phpcs:ignore

		// Eine Datei, die Apache 2.4 schon bedient, bleibt, auch wenn jemand sie von Hand ergaenzt hat.
		if ( false === strpos( $have, 'Require all denied' ) ) {
			@file_put_contents( $file, self::htaccess_content() ); // phpcs:ignore
		}
	}

	/**
	 * Schreibt eine Kalenderdatei in den geschuetzten Ordner und gibt den Pfad zurueck.
	 *
	 * @param array  $booking Buchung.
	 * @param string $content Inhalt aus ics_content().
	 * @param string $method  REQUEST oder CANCEL. Seit dem zufaelligen Dateinamen ohne Wirkung, bleibt fuer bestehende Aufrufe.
	 * @return string Pfad oder leerer String.
	 */
	protected static function write_ics( $booking, $content, $method = 'REQUEST' ) {
		$upload = wp_upload_dir();
		if ( ! empty( $upload['error'] ) ) {
			return '';
		}

		$dir = trailingslashit( $upload['basedir'] ) . 'ffb-tmp';
		if ( ! file_exists( $dir ) ) {
			wp_mkdir_p( $dir );
			// Verzeichnis vor direktem Zugriff schuetzen.
			@file_put_contents( $dir . '/index.html', '' ); // phpcs:ignore
		}
		self::protect_dir( $dir );

		// 32 Zeichen Zufall: Wo die .htaccess nicht greift (nginx), laesst sich der Dateiname nicht erraten.
		$file = $dir . '/termin-' . (int) $booking['id'] . '-' . bin2hex( random_bytes( 16 ) ) . '.ics';

		if ( false === file_put_contents( $file, $content ) ) { // phpcs:ignore WordPress.WP.AlternativeFunctions
			return '';
		}

		return $file;
	}

	/**
	 * Escaped Text fuer ICS.
	 *
	 * @param string $text Text.
	 * @return string
	 */
	protected static function ics_escape( $text ) {
		$text = str_replace( array( "\\", ';', ',' ), array( "\\\\", '\\;', '\\,' ), (string) $text );
		$text = str_replace( array( "\r\n", "\n", "\r" ), '\\n', $text );

		return $text;
	}

	/**
	 * Loescht eine temporaere ICS-Datei.
	 *
	 * @param string $file Pfad.
	 */
	protected static function cleanup( $file ) {
		if ( $file && file_exists( $file ) ) {
			@unlink( $file ); // phpcs:ignore
		}
	}

	/**
	 * Sprache einer Mail: die des Termintyps fuer Mails an die Endkund*in, sonst die der Website.
	 *
	 * @param string     $mail_key Mail-Schluessel.
	 * @param array|null $event    Termintyp.
	 * @return string Locale, etwa de_DE.
	 */
	public static function mail_locale( $mail_key, $event ) {
		$site = self::site_locale();
		if ( FFBooking_Mail_Texts::is_operator( $mail_key ) || ! is_array( $event ) ) {
			return $site;
		}

		$language = isset( $event['mail_language'] ) ? (string) $event['mail_language'] : '';

		return preg_match( '/^[a-z]{2,3}(_[A-Z]{2})?$/', $language ) ? $language : $site;
	}

	/**
	 * Sprache der Website, wenn gerade jemand auf die Sprache eines Termintyps umgeschaltet hat.
	 * FFBooking_Rest::in_booking_locale() merkt sie hier vor dem Umschalten und nimmt sie danach zurueck.
	 *
	 * @var string|null
	 */
	public static $site_locale = null;

	/**
	 * Sprache der Website. get_locale() liefert nach switch_to_locale() die umgeschaltete Sprache, die Mails
	 * an die Betreiber*in kaemen dann in der Sprache des Termintyps. Darum zaehlt zuerst die gemerkte Sprache.
	 *
	 * @return string Locale, etwa de_DE.
	 */
	public static function site_locale() {
		if ( is_string( self::$site_locale ) && '' !== self::$site_locale ) {
			return self::$site_locale;
		}

		return function_exists( 'get_locale' ) ? (string) get_locale() : 'en_US';
	}

	/**
	 * Baut eine Buchungs-Mail fertig, ohne sie zu verschicken. Versand und Vorschau nutzen genau das.
	 *
	 * Schaltet fuer die Dauer des Bauens auf die Sprache der Mail um (switch_to_locale), damit
	 * Standardtexte, Datum und Monatsnamen passen. Auch im Backend mit anderer Profilsprache.
	 *
	 * @param string $mail_key Einer der Mail-Schluessel aus FFBooking_Mail_Texts::keys().
	 * @param array  $booking  Buchung (Datenbankzeile oder Daten aus der Buchung).
	 * @param array  $extra    event (Termintyp, sonst gelesen), texts (Felder, die die gespeicherten
	 *                         Texte ersetzen, fuer die Live-Vorschau), message, old_booking, old_event,
	 *                         to (anderer Empfaenger, etwa fuer die Test-Mail), now (nur Tests).
	 * @return array subject, html, text, to, headers, fallback (headers und html fuer den Ersatzweg oder leer),
	 *               ics (Inhalt oder leer), ics_method, values
	 *               (rohe Platzhalterwerte fuer Brevo), locale, mail_key.
	 */
	public static function render( $mail_key, $booking, $extra = array() ) {
		$event = isset( $extra['event'] ) && is_array( $extra['event'] ) ? $extra['event'] : FFBooking_Event_Types::get( isset( $booking['event_type_id'] ) ? (int) $booking['event_type_id'] : 0 );
		$event = is_array( $event ) ? $event : array();

		$locale   = self::mail_locale( $mail_key, $event ? $event : null );
		$switched = false;
		if ( function_exists( 'switch_to_locale' ) && function_exists( 'determine_locale' ) && determine_locale() !== $locale ) {
			$switched = switch_to_locale( $locale );
		}

		try {
			$extra['event'] = $event;
			$values         = FFBooking_Placeholders::values( $booking, $mail_key, $extra );
			if ( '' === $values['termintyp'] ) {
				$values['termintyp'] = __( 'Appointment', 'fines-finest-booking' );
			}

			$texts = FFBooking_Mail_Texts::get( $mail_key, $event ? $event : 0 );
			if ( ! empty( $extra['texts'] ) && is_array( $extra['texts'] ) ) {
				$preview = FFBooking_Mail_Texts::sanitize( array( $mail_key => $extra['texts'] ) );
				foreach ( FFBooking_Mail_Texts::FIELDS as $field ) {
					if ( isset( $preview[ $mail_key ][ $field ] ) && '' !== $preview[ $mail_key ][ $field ] ) {
						$texts[ $field ] = $preview[ $mail_key ][ $field ];
					}
				}
			}

			$subject = FFBooking_Placeholders::replace_plain( $texts['subject'], $values );
			$heading = FFBooking_Placeholders::replace_plain( $texts['heading'], $values );
			$intro   = FFBooking_Mail_Texts::paragraphs( FFBooking_Placeholders::replace( FFBooking_Mail_Texts::sanitize_text( $texts['intro'] ), $values ) );
			$outro   = FFBooking_Mail_Texts::paragraphs( FFBooking_Placeholders::replace( FFBooking_Mail_Texts::sanitize_text( $texts['outro'] ), $values ) );
			$parts   = self::fixed_parts( $mail_key, $booking, $event, $values );

			$html = self::wrap( $heading, $intro . $parts['block'] . $outro . $parts['actions'] );

			// Mit eigener Absenderadresse steht in Meldungen an die Betreiber*in keine fremde Antwortadresse im
			// Kopf. Der Ersatzweg hat sie wieder, dort entfaellt darum der Hinweis neben dem Knopf. "Neue Anfrage"
			// hat sie nie, siehe headers_reply_to(). Ihr Hinweis nennt im Ersatzweg den normalen Absender.
			$operator  = FFBooking_Mail_Texts::is_operator( $mail_key );
			$own_from  = $operator && '' !== self::notify_from_email();
			$no_answer = 'operator_request' === $mail_key;
			$fallback  = array();
			if ( $own_from ) {
				$hint     = self::reply_hint( $mail_key );
				$instead  = $no_answer ? self::reply_hint( $mail_key, ffbooking_from_email() ) : '';
				$fallback = array(
					'headers' => $no_answer ? self::headers() : self::headers_reply_to( $booking ),
					'html'    => self::wrap( $heading, $intro . str_replace( $hint, $instead, $parts['block'] ) . $outro . str_replace( $hint, $instead, $parts['actions'] ) ),
				);
			}
			if ( $own_from ) {
				$headers = self::headers_notify();
			} else {
				$headers = $operator && ! $no_answer ? self::headers_reply_to( $booking, true ) : self::headers();
			}

			// Bestaetigung und Verschoben tragen den Termin, die Absage nimmt ihn mit METHOD:CANCEL wieder aus dem
			// Kalender. Wer die Datei der Bestaetigung importiert hat, behielte den Termin sonst.
			$ics_method = '';
			$ics_event  = $event;
			if ( $event && in_array( $mail_key, array( 'confirmation', 'rescheduled' ), true ) ) {
				$ics_method = 'REQUEST';
			} elseif ( 'cancellation' === $mail_key && ( $event || self::has_ics_basics( $booking ) ) ) {
				// Die Absage braucht nur UID, Zeiten und SEQUENCE, und die stehen in der Buchung. Sie geht darum auch
				// raus, wenn es den Termintyp nicht mehr gibt. Sonst bliebe der Termin im Kalender der Endkund*in.
				$ics_method = 'CANCEL';
				if ( ! $event ) {
					$ics_event = array( 'title' => $values['termintyp'] );
				}
			}
			$ics        = '' !== $ics_method ? self::ics_content( $booking, $ics_event, $ics_method ) : '';

			if ( isset( $extra['to'] ) ) {
				$to = (string) $extra['to'];
			} else {
				$to = $operator ? self::operator_email() : ( isset( $booking['email'] ) ? (string) $booking['email'] : '' );
			}

			$mail = array(
				'mail_key'   => $mail_key,
				'subject'    => $subject,
				'heading'    => $heading,
				'html'       => $html,
				'text'       => self::html_to_text( $html ),
				'to'         => $to,
				'headers'    => $headers,
				'fallback'   => $fallback,
				'ics'        => $ics,
				'ics_method' => $ics_method,
				'values'     => $values,
				'locale'     => $locale,
			);
		} finally {
			if ( $switched && function_exists( 'restore_previous_locale' ) ) {
				restore_previous_locale();
			}
		}

		return $mail;
	}

	/**
	 * Der feste Teil einer Mail, den das Plugin immer selbst setzt.
	 *
	 * block steht zwischen Text oben und Text unten, actions nach Text unten.
	 *
	 * @param string $mail_key Mail-Schluessel.
	 * @param array  $booking  Buchung.
	 * @param array  $event    Termintyp.
	 * @param array  $values   Rohe Platzhalterwerte.
	 * @return array block und actions (HTML).
	 */
	protected static function fixed_parts( $mail_key, $booking, $event, $values ) {
		$block   = '';
		$actions = '';
		$meet    = ! empty( $booking['meet_url'] ) ? (string) $booking['meet_url'] : '';

		switch ( $mail_key ) {
			case 'confirmation':
			case 'rescheduled':
				$block .= self::detail_block( self::customer_rows( $mail_key, $booking, $event, $values ) );
				if ( '' !== $meet ) {
					$block .= self::button( $meet, __( 'Join video call', 'fines-finest-booking' ) );
				}
				// Nur in der Bestaetigung: Nach dem Verschieben legte der Klick einen zweiten Eintrag an, der alte bliebe.
				$links  = 'confirmation' === $mail_key ? self::calendar_links( $values ) : '';
				$block .= '<p>';
				if ( '' !== $links ) {
					$block .= esc_html__( 'The appointment is also attached as a calendar file. It works in any calendar.', 'fines-finest-booking' ) . '<br>' . $links;
				} else {
					$block .= esc_html__( 'The appointment is attached as a calendar file so you can add it to your calendar.', 'fines-finest-booking' );
				}
				$block .= '</p>';
				$block .= '<p>' . self::cancel_line( $booking, $event, 'confirmation' ) . '</p>';
				break;

			case 'reminder':
				$block .= self::detail_block(
					array(
						__( 'Appointment', 'fines-finest-booking' ) => esc_html( $values['termintyp'] ),
						__( 'When', 'fines-finest-booking' )        => esc_html( self::when_with_zone( $values ) ),
					)
				);
				if ( '' !== $meet ) {
					$block .= self::button( $meet, __( 'Join video call', 'fines-finest-booking' ) );
				}
				$block .= '<p>' . self::cancel_line( $booking, $event, 'reminder' ) . '</p>';
				break;

			case 'request_received':
				$rows = self::customer_rows( $mail_key, $booking, $event, $values );
				$rows[ __( 'Answer by', 'fines-finest-booking' ) ] = esc_html( $values['frist'] );
				$block .= self::detail_block( $rows );
				if ( ! empty( $booking['token'] ) ) {
					$block .= '<p>' . sprintf(
						/* translators: %s: link with the text "Withdraw request" */
						esc_html__( 'You no longer need the appointment? %s', 'fines-finest-booking' ),
						self::link( self::cancel_url( $booking ), __( 'Withdraw request', 'fines-finest-booking' ) )
					) . '</p>';
				}
				break;

			case 'followup':
				// Nur der Weg zum naechsten Termin: kein Datenblock, kein Absage- oder Verschieben-Link.
				$page = (string) ffbooking_get_setting( 'booking_page_url', '' );
				if ( '' !== $page ) {
					$actions .= self::button( $page, __( 'Book a new appointment', 'fines-finest-booking' ) );
				}
				break;

			case 'cancellation':
			case 'request_declined':
			case 'request_expired':
				if ( '' !== $values['nachricht'] && 'request_expired' !== $mail_key ) {
					$block .= '<p style="padding:12px 16px;border-left:3px solid ' . esc_attr( ffbooking_get_color( 'color_accent' ) ) . ';">' . FFBooking_Placeholders::line_breaks( $values['nachricht'] ) . '</p>';
				}
				$page = (string) ffbooking_get_setting( 'booking_page_url', '' );
				if ( '' !== $page ) {
					$actions .= self::button( $page, 'cancellation' === $mail_key ? __( 'Book a new appointment', 'fines-finest-booking' ) : __( 'Request another time', 'fines-finest-booking' ) );
				}
				break;

			case 'operator_new':
			case 'operator_rescheduled':
				$block .= self::detail_block( self::operator_rows( $mail_key, $booking, $values ) );
				$block .= self::reply_block( $mail_key, $booking, $event );
				$block .= self::button( admin_url( 'admin.php?page=ffbooking-bookings' ), __( 'View bookings', 'fines-finest-booking' ) );
				$operator_cancel = self::operator_cancel_url( $booking );
				// Auch in "Verschoben": Wer nach dem Verschieben absagen will, hat sonst nur die alte Mail.
				if ( '' !== $operator_cancel ) {
					$block .= '<p>' . sprintf(
						/* translators: %s: link with the text "Cancel appointment" */
						esc_html__( 'Need to call it off? %s', 'fines-finest-booking' ),
						self::link( $operator_cancel, __( 'Cancel appointment', 'fines-finest-booking' ) )
					) . '</p>';
				}
				break;

			case 'operator_request':
				$rows   = self::operator_rows( $mail_key, $booking, $values );
				$rows[] = array( __( 'Answer by', 'fines-finest-booking' ), esc_html( $values['frist'] ) );
				$block .= self::detail_block( $rows );
				$decide = self::decision_url( $booking );
				if ( '' !== $decide ) {
					// Der Link oeffnet nur eine Seite. Entschieden wird dort mit einem Knopf, sonst loeste ein Virenscanner etwas aus.
					$block .= self::button( $decide, __( 'Confirm or decline', 'fines-finest-booking' ) );
					$block .= '<p style="font-size:13px;">' . esc_html__( 'This link is only for you. Whoever has it can decide about the request, so please do not forward this email.', 'fines-finest-booking' ) . '</p>';
				}
				$block .= self::reply_block( $mail_key, $booking, $event );
				break;

			case 'operator_cancellation':
			case 'operator_withdrawn':
				$block .= self::reply_block( $mail_key, $booking, $event );
				break;
		}

		/**
		 * Fester Teil einer Mail, bevor er in den Rahmen kommt.
		 *
		 * @param array  $parts    block und actions (HTML, laeuft danach durch wp_kses()).
		 * @param string $mail_key Mail-Schluessel.
		 * @param array  $booking  Buchung.
		 * @param array  $event    Termintyp.
		 * @param array  $values   Rohe Platzhalterwerte.
		 */
		return (array) apply_filters(
			'ffbooking_mail_fixed_parts',
			array(
				'block'   => $block,
				'actions' => $actions,
			),
			$mail_key,
			$booking,
			$event,
			$values
		);
	}

	/**
	 * Kalender in der Zeile "In Kalender eintragen", Platzhalter => Name. Marken bleiben unuebersetzt, den Namen
	 * fuer Microsoft 365 liefert calendar_name() in der Sprache der Mail.
	 */
	const CALENDARS = array(
		'google_link'       => 'Google',
		'apple_link'        => 'Apple',
		'outlook_link'      => 'Outlook.com',
		'microsoft365_link' => 'Outlook at work (Microsoft 365)',
	);

	/**
	 * Name eines Kalenders. Outlook gibt es zweimal, privat und im Buero, und jeder Link geht nur mit seinem Konto.
	 *
	 * @param string $key Schluessel aus CALENDARS.
	 * @return string
	 */
	public static function calendar_name( $key ) {
		return 'microsoft365_link' === $key ? __( 'Outlook at work (Microsoft 365)', 'fines-finest-booking' ) : self::CALENDARS[ $key ];
	}

	/**
	 * Zeile "In Kalender eintragen" mit einem Textlink je Kalender.
	 *
	 * @param array $values Rohe Platzhalterwerte.
	 * @return string HTML, leer ohne Links.
	 */
	protected static function calendar_links( $values ) {
		$links = array();
		foreach ( array_keys( self::CALENDARS ) as $key ) {
			// Ein Filter auf die Platzhalter kann einen Kalender leeren, dann fehlt er in der Zeile.
			if ( ! empty( $values[ $key ] ) ) {
				$links[] = self::link( $values[ $key ], self::calendar_name( $key ) );
			}
		}
		if ( ! $links ) {
			return '';
		}

		/* translators: %s: links with the names of the calendars, e.g. "Google · Apple · Outlook" */
		return sprintf( esc_html__( 'Add to calendar: %s', 'fines-finest-booking' ), implode( ' · ', $links ) );
	}

	/**
	 * Datum, Uhrzeit und Zeitzone in Worten fuer den Datenblock.
	 *
	 * @param array $values Rohe Platzhalterwerte.
	 * @return string
	 */
	protected static function when_with_zone( $values ) {
		return $values['datum'] . ', ' . $values['uhrzeit'] . ' (' . self::timezone_label() . ')';
	}

	/**
	 * Zeilen des Datenblocks fuer Bestaetigung, Verschoben und "Anfrage erhalten" an die Endkund*in.
	 *
	 * Eine Anfrage nennt nur die Art des Ortes. Der Link zum Videocall kommt erst mit der Bestaetigung.
	 *
	 * @param string $mail_key Mail-Schluessel.
	 * @param array  $booking  Buchung.
	 * @param array  $event    Termintyp.
	 * @param array  $values   Rohe Platzhalterwerte.
	 * @return array Label => HTML.
	 */
	protected static function customer_rows( $mail_key, $booking, $event, $values ) {
		$rows = array(
			__( 'Appointment', 'fines-finest-booking' ) => esc_html( $values['termintyp'] ),
			__( 'When', 'fines-finest-booking' )        => esc_html( self::when_with_zone( $values ) ),
			__( 'Duration', 'fines-finest-booking' )    => esc_html( $values['dauer'] ),
		);

		if ( 'rescheduled' === $mail_key && '' !== $values['alter_termin'] ) {
			$rows[ __( 'Previously', 'fines-finest-booking' ) ] = esc_html( $values['alter_termin'] );
		}

		$request  = 'request_received' === $mail_key;
		$location = isset( $event['location'] ) ? (string) $event['location'] : '';
		$note     = isset( $event['location_note'] ) ? (string) $event['location_note'] : '';

		if ( $request && 'meet' === $location ) {
			$rows[ __( 'Where', 'fines-finest-booking' ) ] = 'Google Meet';
		} elseif ( $request && preg_match( '#://|www\.#i', $note ) ) {
			$rows[ __( 'Where', 'fines-finest-booking' ) ] = esc_html__( 'Online, you get the link with the confirmation', 'fines-finest-booking' );
		} elseif ( $request && 'inperson' === $location && '' === trim( $note ) ) {
			$rows[ __( 'Where', 'fines-finest-booking' ) ] = esc_html__( 'In person', 'fines-finest-booking' );
		} elseif ( ! $request && ! empty( $booking['meet_url'] ) ) {
			$rows[ __( 'Where', 'fines-finest-booking' ) ] = self::link( $booking['meet_url'], 'Google Meet' );
		} elseif ( isset( $event['location'] ) && 'phone' === $event['location'] ) {
			$rows[ __( 'Where', 'fines-finest-booking' ) ] = esc_html(
				! empty( $booking['phone'] )
					/* translators: %s: phone number */
					? sprintf( __( 'I will call you: %s', 'fines-finest-booking' ), $booking['phone'] )
					: __( 'I will call you', 'fines-finest-booking' )
			);
		} elseif ( ! empty( $event['location_note'] ) ) {
			$rows[ __( 'Where', 'fines-finest-booking' ) ] = esc_html( $event['location_note'] );
		}

		return $rows;
	}

	/**
	 * Zeilen des Datenblocks fuer Mails an die Betreiber*in.
	 *
	 * @param string $mail_key Mail-Schluessel.
	 * @param array  $booking  Buchung.
	 * @param array  $values   Rohe Platzhalterwerte.
	 * @return array Label => HTML.
	 */
	protected static function operator_rows( $mail_key, $booking, $values ) {
		$email = isset( $booking['email'] ) ? (string) $booking['email'] : '';

		// Als Liste von Paaren, nicht mit der Beschriftung als Schluessel: Eine Zusatzfrage "Telefon", "Name"
		// oder "Quelle" ersetzte sonst die gleichnamige feste Zeile.
		$rows = array(
			array( __( 'Appointment', 'fines-finest-booking' ), esc_html( $values['termintyp'] ) ),
			array( __( 'When', 'fines-finest-booking' ), esc_html( $values['datum'] . ', ' . $values['uhrzeit'] ) ),
		);
		if ( 'operator_rescheduled' === $mail_key && '' !== $values['alter_termin'] ) {
			$rows[] = array( __( 'Previously', 'fines-finest-booking' ), esc_html( $values['alter_termin'] ) );
		}
		$rows[] = array( __( 'Name', 'fines-finest-booking' ), esc_html( $values['name'] ) );
		$rows[] = array( __( 'Email', 'fines-finest-booking' ), '' !== $email ? self::link( self::mailto_url( $email ), $email ) : '' );
		$rows[] = array( __( 'Phone', 'fines-finest-booking' ), esc_html( isset( $booking['phone'] ) ? (string) $booking['phone'] : '' ) );
		$rows[] = array( __( 'Source', 'fines-finest-booking' ), esc_html( isset( $booking['source'] ) ? (string) $booking['source'] : '' ) );

		$answers = isset( $booking['answers'] ) ? $booking['answers'] : array();
		if ( is_string( $answers ) ) {
			$answers = json_decode( $answers, true );
		}
		foreach ( (array) $answers as $label => $value ) {
			// Die interne Notiz steht in keiner Mail: Auch diese hier wird weitergeleitet oder beim Antworten zitiert.
			if ( ! FFBooking_Manual_Admin::is_note( $label ) ) {
				$rows[] = array( (string) $label, FFBooking_Placeholders::line_breaks( $value ) );
			}
		}

		if ( ! empty( $booking['meet_url'] ) ) {
			// Nie die Adresse als Linktext: Leitet ein Versanddienst die Links um, wirkt das auf Spamfilter wie Phishing.
			$rows[] = array( 'Google Meet', self::link( $booking['meet_url'], __( 'Open Google Meet', 'fines-finest-booking' ) ) );
		}

		return $rows;
	}

	/**
	 * mailto-Link an eine Adresse von Fremden. Adresse und Betreff sind kodiert: ?, &, = und % in der Adresse
	 * koennen so keine Felder wie cc, bcc oder body anhaengen.
	 *
	 * @param string $email   Adresse.
	 * @param string $subject Betreff oder leer.
	 * @return string
	 */
	public static function mailto_url( $email, $subject = '' ) {
		$url = 'mailto:' . str_replace( '%40', '@', rawurlencode( (string) $email ) );
		if ( '' !== $subject ) {
			$url .= '?subject=' . rawurlencode( FFBooking_Mail_Texts::sanitize_line( $subject ) );
		}

		self::$mailto_links[ $url ] = (string) $email;

		return $url;
	}

	/**
	 * Betreff der Antwort an die buchende Person, in der Sprache ihres Termintyps.
	 *
	 * @param array $booking Buchung.
	 * @param array $event   Termintyp.
	 * @return string
	 */
	protected static function reply_subject( $booking, $event ) {
		$locale   = self::mail_locale( 'confirmation', $event ? $event : null );
		$switched = false;
		if ( function_exists( 'switch_to_locale' ) && function_exists( 'determine_locale' ) && determine_locale() !== $locale ) {
			$switched = switch_to_locale( $locale );
		}

		try {
			$title = isset( $event['title'] ) ? trim( wp_specialchars_decode( (string) $event['title'], ENT_QUOTES ) ) : '';

			return sprintf(
				/* translators: 1: appointment type, 2: date and time. Subject of the reply to the person who booked. */
				__( 'Appointment: %1$s on %2$s', 'fines-finest-booking' ),
				'' !== $title ? $title : __( 'Appointment', 'fines-finest-booking' ),
				self::format_datetime( $booking['start_utc'] )
			);
		} finally {
			if ( $switched && function_exists( 'restore_previous_locale' ) ) {
				restore_previous_locale();
			}
		}
	}

	/**
	 * Knopf "Antworten" mit Hinweis fuer die Meldungen an die Betreiber*in. Nur, wo die Antwortadresse im Kopf
	 * fehlt: mit eigener Absenderadresse und immer in "Neue Anfrage".
	 *
	 * @param string $mail_key Mail-Schluessel.
	 * @param array  $booking  Buchung.
	 * @param array  $event    Termintyp.
	 * @return string HTML, leer, wenn der Knopf nicht gebraucht wird oder die Person keine gueltige Adresse hat.
	 */
	protected static function reply_block( $mail_key, $booking, $event ) {
		$email  = isset( $booking['email'] ) ? trim( (string) $booking['email'] ) : '';
		$needed = 'operator_request' === $mail_key || '' !== self::notify_from_email();
		if ( ! $needed || ! is_email( $email ) || empty( $booking['start_utc'] ) ) {
			return '';
		}

		return self::button( self::mailto_url( $email, self::reply_subject( $booking, $event ) ), __( 'Reply', 'fines-finest-booking' ) )
			. self::reply_hint( $mail_key );
	}

	/**
	 * Hinweis neben dem Knopf "Antworten": an wen er schreibt und wohin eine normale Antwort geht.
	 *
	 * @param string $mail_key Mail-Schluessel.
	 * @param string $sender   Absender der Mail. Ab Werk die eigene Absenderadresse, sonst der normale Absender.
	 * @return string HTML.
	 */
	protected static function reply_hint( $mail_key, $sender = '' ) {
		if ( '' === $sender ) {
			$sender = '' !== self::notify_from_email() ? self::notify_from_email() : ffbooking_from_email();
		}
		$text = in_array( $mail_key, array( 'operator_request', 'operator_withdrawn' ), true )
			/* translators: %s: sender address of the email */
			? __( 'The button writes to the person who sent the request. If you use “Reply” in your email program instead, your answer goes to %s.', 'fines-finest-booking' )
			/* translators: %s: your own sender address for notifications */
			: __( 'The button writes to the person who booked. If you use “Reply” in your email program instead, your answer goes to %s.', 'fines-finest-booking' );

		return '<p style="font-size:13px;">' . esc_html( sprintf( $text, $sender ) ) . '</p>';
	}

	/**
	 * Zeile mit Absage-Link und, wenn verfuegbar, Verschieben-Link.
	 *
	 * @param array  $booking Buchung.
	 * @param array  $event   Termintyp.
	 * @param string $style   confirmation (laengerer Satz) oder reminder (kurz).
	 * @return string HTML.
	 */
	protected static function cancel_line( $booking, $event, $style ) {
		$cancel = self::cancel_url( $booking );

		if ( self::reschedule_available( $booking, $event ) ) {
			$move = self::reschedule_url( $booking );
			if ( 'reminder' === $style ) {
				return sprintf(
					/* translators: 1: link with the text "Reschedule here", 2: link with the text "Cancel here" */
					esc_html__( 'Does it no longer fit? %1$s or %2$s', 'fines-finest-booking' ),
					self::link( $move, __( 'Reschedule here', 'fines-finest-booking' ) ),
					self::link( $cancel, __( 'Cancel here', 'fines-finest-booking' ) )
				);
			}
			return sprintf(
				/* translators: 1: link with the text "Reschedule appointment", 2: link with the text "Cancel appointment" */
				esc_html__( 'If it no longer fits, please change it in time: %1$s or %2$s', 'fines-finest-booking' ),
				self::link( $move, __( 'Reschedule appointment', 'fines-finest-booking' ) ),
				self::link( $cancel, __( 'Cancel appointment', 'fines-finest-booking' ) )
			);
		}

		if ( 'reminder' === $style ) {
			return sprintf(
				/* translators: %s: link with the text "Cancel here" */
				esc_html__( 'Does it no longer fit? %s', 'fines-finest-booking' ),
				self::link( $cancel, __( 'Cancel here', 'fines-finest-booking' ) )
			);
		}

		return sprintf(
			/* translators: %s: link with the text "Cancel appointment" */
			esc_html__( 'If it no longer fits, please cancel in time: %s', 'fines-finest-booking' ),
			self::link( $cancel, __( 'Cancel appointment', 'fines-finest-booking' ) )
		);
	}

	/**
	 * Verschickt eine Buchungs-Mail.
	 *
	 * Ablauf: abgeschaltet? Dann nichts. Sonst render(), dann der Filter ffbooking_mail_transport.
	 * Gibt ein Paket dort true zurueck (etwa Brevo), hat es die Mail selbst verschickt. Sonst geht
	 * die Plugin-Mail ueber wp_mail() raus, mit Kalenderdatei als Anhang.
	 *
	 * @param string $mail_key Mail-Schluessel.
	 * @param array  $booking  Buchung.
	 * @param array  $extra    Wie bei render(). Dazu actor: wer den Versand ausgeloest hat, fuer den Verlauf
	 *                         (FFBooking_History::ACTOR_-Konstanten, ab Werk plugin).
	 * @return bool Ob die Mail angenommen wurde. False auch, wenn sie abgeschaltet ist.
	 */
	public static function send( $mail_key, $booking, $extra = array() ) {
		if ( ! isset( $extra['event'] ) || ! is_array( $extra['event'] ) ) {
			$extra['event'] = FFBooking_Event_Types::get( isset( $booking['event_type_id'] ) ? (int) $booking['event_type_id'] : 0 );
		}

		if ( ! FFBooking_Mail_Texts::enabled( $mail_key, is_array( $extra['event'] ) ? $extra['event'] : 0 ) ) {
			return false;
		}

		// Jeder Versand einer Buchungs-Mail steht im Verlauf. Testmails laufen ueber deliver() und zaehlen nicht.
		$history_id = isset( $booking['id'] ) ? (int) $booking['id'] : 0;
		$actor      = isset( $extra['actor'] ) ? (string) $extra['actor'] : FFBooking_History::ACTOR_PLUGIN;

		$mail = self::render( $mail_key, $booking, $extra );
		if ( ! is_email( $mail['to'] ) ) {
			FFBooking_History::record_mail( $history_id, $mail_key, false, '', $actor );
			return false;
		}

		/**
		 * Vor dem Versand einer Buchungs-Mail. True heisst: schon verschickt, die Plugin-Mail entfaellt.
		 *
		 * @param bool   $handled  Bisher false.
		 * @param string $mail_key Mail-Schluessel.
		 * @param array  $booking  Buchung.
		 * @param array  $mail     Ergebnis von render().
		 * @param array  $extra    Zusatzangaben.
		 */
		if ( true === apply_filters( 'ffbooking_mail_transport', false, $mail_key, $booking, $mail, $extra ) ) {
			FFBooking_History::record_mail( $history_id, $mail_key, true, FFBooking_History::VIA_BREVO, $actor );
			return true;
		}

		$file = '' !== $mail['ics'] ? self::write_ics( $booking, $mail['ics'], $mail['ics_method'] ) : '';
		$sent = self::dispatch( $mail['to'], $mail['subject'], $mail['html'], $file ? array( $file ) : array(), $mail['headers'], isset( $mail['fallback'] ) ? (array) $mail['fallback'] : array() );
		self::cleanup( $file );

		$ways = array(
			'notify'   => FFBooking_History::VIA_OWN,
			'fallback' => FFBooking_History::VIA_FALLBACK,
			'standard' => FFBooking_History::VIA_WEBSITE,
		);
		$last = self::last_dispatch();
		FFBooking_History::record_mail( $history_id, $mail_key, $sent, isset( $ways[ $last['route'] ] ) ? $ways[ $last['route'] ] : '', $actor );

		return $sent;
	}

	/**
	 * Verschickt eine fertig gebaute Mail aus render() als Plugin-Mail, mit Kalenderdatei.
	 * Ohne Pruefung auf enabled() und ohne den Filter ffbooking_mail_transport. Fuer die
	 * Test-Mail im Reiter E-Mails (Paket 2).
	 *
	 * @param array $mail    Ergebnis von render().
	 * @param array $booking Buchung, fuer den Namen der Kalenderdatei (id, token).
	 * @return bool Ob wp_mail() den Versand angenommen hat.
	 */
	public static function deliver( $mail, $booking ) {
		if ( empty( $mail['to'] ) || ! is_email( $mail['to'] ) ) {
			return false;
		}

		$file = '' !== $mail['ics'] ? self::write_ics( $booking, $mail['ics'], $mail['ics_method'] ) : '';
		$sent = self::dispatch( $mail['to'], $mail['subject'], $mail['html'], $file ? array( $file ) : array(), $mail['headers'], isset( $mail['fallback'] ) ? (array) $mail['fallback'] : array() );
		self::cleanup( $file );

		return $sent;
	}

	/**
	 * Bestaetigung an die Person, die gebucht hat.
	 *
	 * @param array $booking Buchung.
	 * @param array  $event   Termintyp.
	 * @param string $actor   Wer den Versand ausgeloest hat, fuer den Verlauf.
	 * @return bool Ob die Mail angenommen wurde.
	 */
	public static function send_confirmation( $booking, $event, $actor = 'plugin' ) {
		return self::send(
			'confirmation',
			$booking,
			array(
				'event' => $event,
				'actor' => $actor,
			)
		);
	}

	/**
	 * Benachrichtigung an die Person, die die Website betreibt.
	 *
	 * @param array $booking Buchung.
	 * @param array $event   Termintyp.
	 * @return bool Ob die Mail angenommen wurde.
	 */
	public static function send_notification( $booking, $event ) {
		return self::send( 'operator_new', $booking, array( 'event' => $event ) );
	}

	/**
	 * Erinnerung vor dem Termin.
	 *
	 * @param array $booking Buchung.
	 * @param array $event   Termintyp.
	 * @return bool Ob die Mail angenommen wurde.
	 */
	public static function send_reminder( $booking, $event ) {
		return self::send( 'reminder', $booking, array( 'event' => $event ) );
	}

	/**
	 * Mail nach dem Termin. Ab Werk aus, send() prueft das.
	 *
	 * @param array $booking Buchung.
	 * @param array $event   Termintyp.
	 * @return bool Ob die Mail angenommen wurde.
	 */
	public static function send_followup( $booking, $event ) {
		return self::send( 'followup', $booking, array( 'event' => $event ) );
	}

	/**
	 * Absage an die Endkund*in und, wenn sie selbst abgesagt hat, an die Betreiber*in.
	 *
	 * @param array $booking Buchung.
	 * @param array $extra   by (client oder operator, sonst cancelled_by der Buchung), message.
	 * @return bool Ob die Mail an die Endkund*in angenommen wurde.
	 */
	public static function send_cancellation( $booking, $extra = array() ) {
		$by = isset( $extra['by'] ) ? (string) $extra['by'] : ( isset( $booking['cancelled_by'] ) ? (string) $booking['cancelled_by'] : '' );

		$sent = self::send_logged( 'cancellation', $booking, $extra );

		// Wer selbst absagt, braucht keine Mail an sich selbst.
		if ( 'operator' !== $by ) {
			self::send_logged( 'operator_cancellation', $booking, $extra );
		}

		return $sent;
	}

	/**
	 * Verschickt eine Buchungs-Mail und schreibt ins Log-Fenster, wenn der Mailversand sie nicht annimmt.
	 * So wie FFBooking_Rest::send_booking_mails() es fuer Bestaetigung und Benachrichtigung tut. Eine
	 * abgeschaltete Mail ist kein Fehler.
	 *
	 * @param string $mail_key Mail-Schluessel.
	 * @param array  $booking  Buchung.
	 * @param array  $extra    Wie bei render().
	 * @return bool Ob die Mail angenommen wurde.
	 */
	protected static function send_logged( $mail_key, $booking, $extra = array() ) {
		if ( ! isset( $extra['event'] ) || ! is_array( $extra['event'] ) ) {
			$extra['event'] = FFBooking_Event_Types::get( isset( $booking['event_type_id'] ) ? (int) $booking['event_type_id'] : 0 );
		}

		$sent = self::send( $mail_key, $booking, $extra );

		if ( ! $sent && FFBooking_Mail_Texts::enabled( $mail_key, is_array( $extra['event'] ) ? $extra['event'] : 0 ) ) {
			FFBooking_Google::log(
				sprintf(
					/* translators: 1: name of the email, e.g. "Cancellation", 2: booking ID */
					__( 'Email "%1$s" for booking #%2$d could not be sent. Check email sending in the settings.', 'fines-finest-booking' ),
					FFBooking_Mail_Texts::label( $mail_key ),
					isset( $booking['id'] ) ? (int) $booking['id'] : 0
				)
			);
		}

		return $sent;
	}

	/**
	 * Mail zu einer Anfrage. Nimmt der Mailversand sie nicht an, steht das im Log-Fenster, die Anfrage bleibt,
	 * wie sie ist.
	 *
	 * @param string     $mail_key Einer der Schluessel aus FFBooking_Mail_Texts::REQUEST_KEYS.
	 * @param array      $booking  Buchung als Datenbankzeile.
	 * @param array|null $event    Termintyp, sonst gelesen.
	 * @return bool Ob die Mail angenommen wurde.
	 */
	public static function send_request_mail( $mail_key, $booking, $event = null ) {
		return in_array( $mail_key, FFBooking_Mail_Texts::REQUEST_KEYS, true ) && self::send_logged( $mail_key, $booking, array( 'event' => $event ) );
	}

	/**
	 * Verschoben: Mail an die Endkund*in mit neuer Kalenderdatei und an die Betreiber*in.
	 *
	 * @param array $booking     Buchung nach dem Verschieben (ics_sequence schon erhoeht).
	 * @param array $old_booking Buchung vor dem Verschieben.
	 * @param array $extra       Wie bei render().
	 * @return bool Ob die Mail an die Endkund*in angenommen wurde.
	 */
	public static function send_rescheduled( $booking, $old_booking, $extra = array() ) {
		$extra['old_booking'] = $old_booking;

		$sent = self::send_logged( 'rescheduled', $booking, $extra );
		self::send_logged( 'operator_rescheduled', $booking, $extra );

		return $sent;
	}

	/**
	 * Liegt ein Zeitpunkt heute oder morgen? Gerechnet in der Zeitzone der Website.
	 *
	 * @param string   $utc UTC-Zeit.
	 * @param int|null $now Jetzt als Zeitstempel, nur fuer Tests.
	 * @return string 'today', 'tomorrow' oder leer.
	 */
	public static function relative_day( $utc, $now = null ) {
		$tz    = ffbooking_timezone();
		$day   = ( new DateTimeImmutable( $utc, new DateTimeZone( 'UTC' ) ) )->setTimezone( $tz )->format( 'Y-m-d' );
		$today = null === $now ? new DateTimeImmutable( 'now', $tz ) : ( new DateTimeImmutable( '@' . (int) $now ) )->setTimezone( $tz );

		if ( $day === $today->format( 'Y-m-d' ) ) {
			return 'today';
		}
		if ( $day === $today->modify( '+1 day' )->format( 'Y-m-d' ) ) {
			return 'tomorrow';
		}

		return '';
	}

	/**
	 * Vorname aus dem vollen Namen.
	 *
	 * @param string $name Name.
	 * @return string
	 */
	protected static function first_name( $name ) {
		return FFBooking_Placeholders::first_name( $name );
	}

	/**
	 * Zeitpunkt fuer Mails und Status: Datum und Uhrzeit in der Sprache der Website.
	 *
	 * @param int $timestamp Zeitstempel.
	 * @return string
	 */
	public static function format_timestamp( $timestamp ) {
		return wp_date( get_option( 'date_format' ) . ', ' . get_option( 'time_format' ), (int) $timestamp );
	}

	/**
	 * Einladungsmail an die Kundin: Betreff und HTML. Dient auch der Vorschau im Backend.
	 *
	 * Die Ergaenzung zur Anleitung steht als reiner Text darin, sie kann keine
	 * Links oder HTML einschmuggeln.
	 *
	 * @param string $kind    google, brevo oder allday.
	 * @param array  $client  name, email, note (Ergaenzung zur Anleitung).
	 * @param string $url     Link.
	 * @param int    $expires Ablaufzeit.
	 * @return array subject und html.
	 */
	public static function invite_mail( $kind, $client, $url, $expires ) {
		$site  = wp_specialchars_decode( (string) get_bloginfo( 'name' ), ENT_QUOTES );
		$name  = isset( $client['name'] ) ? trim( (string) $client['name'] ) : '';
		$bis   = self::format_timestamp( $expires );
		$teile = array();

		if ( 'google' === $kind ) {
			/* translators: %s: name of the website */
			$subject = sprintf( __( 'Connect your Google Calendar with %s', 'fines-finest-booking' ), $site );
			$title   = __( 'Connect your Google Calendar', 'fines-finest-booking' );
			$teile[] = __( 'I have prepared the booking calendar on your website. So that bookings end up in your Google Calendar, you set up access once in your Google account. The page behind the link guides you step by step.', 'fines-finest-booking' );
			$teile[] = __( 'It takes about 15 minutes, best at a computer. The access belongs to you, not to me.', 'fines-finest-booking' );
			$knopf   = __( 'Connect Google', 'fines-finest-booking' );
		} elseif ( 'brevo' === $kind ) {
			/* translators: %s: name of the website */
			$subject = sprintf( __( 'Enter your Brevo key for %s', 'fines-finest-booking' ), $site );
			$title   = __( 'Enter your Brevo key', 'fines-finest-booking' );
			$teile[] = __( 'So that bookings end up as contacts in your Brevo account, the website needs a key from Brevo. The page behind the link shows you where to find it.', 'fines-finest-booking' );
			$teile[] = __( 'It takes about five minutes. Nobody gets to see the key, not even me.', 'fines-finest-booking' );
			$knopf   = __( 'Enter Brevo key', 'fines-finest-booking' );
		} else {
			$subject = __( 'Which all-day entries should prevent bookings?', 'fines-finest-booking' );
			$title   = __( 'All-day entries in your calendar', 'fines-finest-booking' );
			$teile[] = __( 'There are all-day entries in your calendar, for example birthdays or holidays. You decide on which days people can still book.', 'fines-finest-booking' );
			$knopf   = __( 'View entries', 'fines-finest-booking' );
		}

		/* translators: %s: first name of the customer */
		$content = '<p>' . esc_html( '' !== $name ? sprintf( __( 'Hello %s,', 'fines-finest-booking' ), self::first_name( $name ) ) : __( 'Hello,', 'fines-finest-booking' ) ) . '</p>';
		if ( ! empty( $client['note'] ) ) {
			$content .= '<p style="padding:12px 16px;border-left:3px solid ' . esc_attr( ffbooking_get_color( 'color_accent' ) ) . ';">' . nl2br( esc_html( (string) $client['note'] ) ) . '</p>';
		}
		foreach ( $teile as $teil ) {
			$content .= '<p>' . esc_html( $teil ) . '</p>';
		}
		$content .= self::button( $url, $knopf );
		/* translators: %s: date and time until the link is valid */
		$content .= '<p>' . esc_html( sprintf( __( 'The link is valid until %s and only for you. Please do not forward it.', 'fines-finest-booking' ), $bis ) ) . '</p>';
		$content .= '<p>' . esc_html__( 'If you get stuck, reply to this email. Then we do it together on screen.', 'fines-finest-booking' ) . '</p>';
		$content .= '<p style="font-size:13px;">' . esc_html__( 'If the button does not work, copy this address into your browser:', 'fines-finest-booking' ) . '<br>' . self::link( $url, $url ) . '</p>';

		return array(
			'subject' => $subject,
			'html'    => self::wrap( $title, $content ),
		);
	}

	/**
	 * Schickt einen Einladungslink an die Kundin. Absender ist die Website, Antwort geht an die Webdesignerin.
	 *
	 * @param string $kind     Art.
	 * @param array  $client   name, email, note.
	 * @param string $url      Link.
	 * @param int    $expires  Ablaufzeit.
	 * @param array  $designer name und email der Webdesignerin.
	 * @return bool Ob wp_mail() den Versand angenommen hat.
	 */
	public static function send_invite( $kind, $client, $url, $expires, $designer ) {
		if ( empty( $client['email'] ) || ! is_email( $client['email'] ) ) {
			return false;
		}
		$mail    = self::invite_mail( $kind, $client, $url, $expires );
		$headers = self::headers_reply_to(
			array(
				'name'  => isset( $designer['name'] ) ? $designer['name'] : '',
				'email' => isset( $designer['email'] ) ? $designer['email'] : '',
			)
		);

		return self::dispatch( $client['email'], $mail['subject'], $mail['html'], array(), $headers );
	}

	/**
	 * Mail an die Webdesignerin: Link erledigt, gesperrt oder (bei Google) verschickt.
	 *
	 * @param string $event google_done, brevo_done, allday_done, brevo_locked oder google_sent.
	 * @param string $to    Empfaenger.
	 * @param array  $args  who (Name oder Adresse der Kundin), account, until.
	 * @return bool Ob wp_mail() den Versand angenommen hat.
	 */
	public static function send_invite_notice( $event, $to, $args = array() ) {
		if ( ! is_email( $to ) ) {
			return false;
		}
		$site  = (string) wp_parse_url( home_url(), PHP_URL_HOST );
		$who   = isset( $args['who'] ) && '' !== $args['who'] ? (string) $args['who'] : __( 'The person with the link', 'fines-finest-booking' );
		$link  = admin_url( 'admin.php?page=ffbooking-settings#ffb-tab-invite' );
		$knopf = __( 'Open setup by link', 'fines-finest-booking' );
		$teile = array();

		if ( 'google_done' === $event ) {
			/* translators: %s: host name of the website */
			$subject = sprintf( __( '%s: Google Calendar is connected', 'fines-finest-booking' ), $site );
			$title   = __( 'Google Calendar is connected', 'fines-finest-booking' );
			/* translators: 1: name or email of the customer, 2: email address of the Google account */
			$teile[] = sprintf( __( '%1$s connected Google, account %2$s.', 'fines-finest-booking' ), $who, isset( $args['account'] ) ? $args['account'] : '' );
		} elseif ( 'brevo_done' === $event ) {
			/* translators: %s: host name of the website */
			$subject = sprintf( __( '%s: Brevo key is saved', 'fines-finest-booking' ), $site );
			$title   = __( 'Brevo key is saved', 'fines-finest-booking' );
			/* translators: %s: name or email of the customer */
			$teile[] = sprintf( __( '%s entered the Brevo key. Now choose the list in the Brevo tab. That works with the saved key, you do not get to see it.', 'fines-finest-booking' ), $who );
			$link    = admin_url( 'admin.php?page=ffbooking-settings#ffb-tab-brevo' );
			$knopf   = __( 'Open Brevo settings', 'fines-finest-booking' );
		} elseif ( 'allday_done' === $event ) {
			/* translators: %s: host name of the website */
			$subject = sprintf( __( '%s: All-day entries are decided', 'fines-finest-booking' ), $site );
			$title   = __( 'All-day entries are decided', 'fines-finest-booking' );
			/* translators: %s: name or email of the customer */
			$teile[] = sprintf( __( '%s decided which all-day entries prevent bookings.', 'fines-finest-booking' ), $who );
		} elseif ( 'brevo_locked' === $event ) {
			/* translators: %s: host name of the website */
			$subject = sprintf( __( '%s: Brevo link locked', 'fines-finest-booking' ), $site );
			$title   = __( 'Brevo link locked', 'fines-finest-booking' );
			/* translators: %s: name or email of the customer */
			$teile[] = sprintf( __( 'Brevo rejected the key five times. The link is locked. Talk to %s and send a new link if needed.', 'fines-finest-booking' ), $who );
		} else {
			/* translators: %s: host name of the website */
			$subject = sprintf( __( '%s: Google link sent', 'fines-finest-booking' ), $site );
			$title   = __( 'Google link sent', 'fines-finest-booking' );
			/* translators: 1: name or email of the customer, 2: date and time until the link is valid */
			$teile[] = sprintf( __( 'The link for Google went to %1$s and is valid until %2$s.', 'fines-finest-booking' ), $who, isset( $args['until'] ) ? $args['until'] : '' );
			$teile[] = __( 'Important: The Google client is created in the Google account that owns the calendar. This redirect URI must be entered in that client exactly as shown. The setup page shows it with a copy button:', 'fines-finest-booking' );
			$teile[] = FFBooking_Invites::google_redirect_uri();
		}

		$content = '';
		foreach ( $teile as $teil ) {
			$content .= '<p>' . esc_html( $teil ) . '</p>';
		}
		$content .= self::button( $link, $knopf );

		return self::dispatch( $to, $subject, self::wrap( $title, $content ) );
	}
}
