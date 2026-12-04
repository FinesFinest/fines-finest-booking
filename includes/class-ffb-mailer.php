<?php
/**
 * Mailversand: Bestaetigung, Benachrichtigung, Erinnerung, Storno.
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
	 * Standard-Header.
	 *
	 * @return array
	 */
	protected static function headers() {
		$from_name = ffbooking_get_setting( 'from_name', get_bloginfo( 'name' ) );

		return array(
			'Content-Type: text/html; charset=UTF-8',
			sprintf( 'From: %s <%s>', $from_name, ffbooking_from_email() ),
		);
	}

	/**
	 * Standard-Header plus Reply-To auf die Person, die gebucht hat.
	 *
	 * Fuer Mails an die Betreiberin: Ein Klick auf Antworten geht an die Kundin, nicht an
	 * die eigene Adresse. Ohne Reply-To sind Absender und Empfaenger oft gleich, das
	 * kostet bei Spamfiltern Punkte.
	 *
	 * @param array $booking Buchung.
	 * @return array
	 */
	public static function headers_reply_to( $booking ) {
		$headers = self::headers();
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

		// Links: Beschriftung und Adresse, bei gleichem Text nur die Adresse.
		$text = preg_replace_callback( '#<a\s[^>]*?href\s*=\s*(["\'])(.*?)\1[^>]*>(.*?)</a>#is', array( __CLASS__, 'text_link' ), $text );

		// Beschriftung und Wert einer Zeile mit Doppelpunkt trennen.
		$text = preg_replace( '#</td>\s*<td[^>]*>#i', ': ', $text );

		// Absaetze und Ueberschriften enden mit einer Leerzeile, Tabellenzeilen und Listenpunkte mit einem Umbruch.
		$text = preg_replace( '#</(p|div|h[1-6])\s*>#i', "\n\n", $text );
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
		$label = html_entity_decode( wp_strip_all_tags( $match[3] ), ENT_QUOTES, 'UTF-8' );
		$label = trim( preg_replace( '/\s+/', ' ', $label ) );

		if ( 0 === stripos( $url, 'mailto:' ) ) {
			$url = substr( $url, 7 );
		}
		if ( '' === $label || $label === $url ) {
			return $url;
		}

		return $label . ' (' . $url . ')';
	}

	/**
	 * Verschickt eine eigene HTML-Mail ueber wp_mail().
	 *
	 * Die Markierung sorgt dafuer, dass add_plain_text() nur Mails dieses Plugins anfasst.
	 *
	 * @param string     $to          Empfaenger.
	 * @param string     $subject     Betreff.
	 * @param string     $html        HTML der Mail.
	 * @param array      $attachments Anhaenge.
	 * @param array|null $headers     Header, ohne Angabe die Standard-Header.
	 * @return bool Ob wp_mail() den Versand angenommen hat.
	 */
	public static function dispatch( $to, $subject, $html, $attachments = array(), $headers = null ) {
		self::$own_mail = true;

		try {
			return (bool) wp_mail( $to, $subject, $html, null === $headers ? self::headers() : $headers, $attachments );
		} finally {
			self::$own_mail = false;
		}
	}

	/**
	 * Testmail aus den Einstellungen.
	 *
	 * Gleicher Rahmen wie bei den echten Mails, damit der Spam-Test etwas ueber sie sagt.
	 * Die Absenderadresse steht drin, weil an ihr die meisten Zustellprobleme haengen.
	 *
	 * @param string $to Empfaenger.
	 * @return bool Ob wp_mail() den Versand angenommen hat.
	 */
	public static function send_test( $to ) {
		$content  = '<p>' . esc_html__( 'This email comes from the booking plugin. If you can read it, sending works.', 'fines-finest-booking' ) . '</p>';
		$content .= '<p>' . esc_html__( 'Please also check whether it landed in your spam folder.', 'fines-finest-booking' ) . '</p>';
		$content .= self::detail_block(
			array(
				__( 'Sender address', 'fines-finest-booking' ) => ffbooking_from_email(),
				__( 'Sent at', 'fines-finest-booking' )        => self::format_datetime( gmdate( 'Y-m-d H:i:s' ) ) . ' (' . ffbooking_timezone()->getName() . ')',
			)
		);

		return self::dispatch(
			$to,
			__( 'Test email from Fines Finest Booking', 'fines-finest-booking' ),
			self::wrap( __( 'Test email', 'fines-finest-booking' ), $content )
		);
	}

	/**
	 * Mail an die Benachrichtigungsadresse, wenn die Google-Verbindung gestoert ist oder wieder steht.
	 *
	 * @param string $art   first, reminder oder all_clear.
	 * @param array  $state Stand des Vorfalls aus FFBooking_Google_Alert.
	 * @return bool Ob wp_mail() den Versand angenommen hat.
	 */
	public static function send_google_alert( $art, $state ) {
		$to = ffbooking_get_setting( 'notify_email', get_option( 'admin_email' ) );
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

			return self::dispatch( $to, $subject, self::wrap( $title, $content ) );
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

		return self::dispatch( $to, $subject, self::wrap( $title, $content ) );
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
	 * Rahmen fuer alle HTML-Mails.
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
		$site    = get_bloginfo( 'name' );
		$logo    = ffbooking_logo_url( 'medium' );

		// Die Stile der Mail duerfen durch wp_kses(), auch in aelteren WordPress-Versionen.
		add_filter( 'safe_style_css', array( __CLASS__, 'safe_styles' ) );

		ob_start();
		?>
<!DOCTYPE html>
<html lang="<?php echo esc_attr( get_bloginfo( 'language' ) ); ?>">
<head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"></head>
<body style="margin:0;padding:0;background:<?php echo esc_attr( $bg ); ?>;">
<table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="background:<?php echo esc_attr( $bg ); ?>;padding:32px 16px;">
<tr><td align="center">
<table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="max-width:560px;background:<?php echo esc_attr( $surface ); ?>;border-radius:8px;overflow:hidden;">
<tr><td style="height:4px;background:<?php echo esc_attr( $accent ); ?>;"></td></tr>
<?php if ( '' !== $logo ) : ?>
<tr><td style="padding:28px 32px 0;"><img src="<?php echo esc_url( $logo ); ?>" alt="<?php echo esc_attr( $site ); ?>" style="display:block;max-width:200px;max-height:64px;width:auto;height:auto;border:0;"></td></tr>
<?php endif; ?>
<tr><td style="padding:32px 32px 8px;">
<h1 style="margin:0 0 16px;font-family:Helvetica,Arial,sans-serif;font-size:22px;line-height:1.3;color:<?php echo esc_attr( $text ); ?>;"><?php echo esc_html( $title ); ?></h1>
</td></tr>
<tr><td style="padding:0 32px 32px;font-family:Helvetica,Arial,sans-serif;font-size:15px;line-height:1.6;color:<?php echo esc_attr( $muted ); ?>;">
<?php echo wp_kses( $content, self::allowed_html(), array( 'http', 'https', 'mailto' ) ); ?>
</td></tr>
<tr><td style="padding:16px 32px 24px;border-top:1px solid <?php echo esc_attr( $bg ); ?>;font-family:Helvetica,Arial,sans-serif;font-size:12px;color:<?php echo esc_attr( $muted ); ?>;">
<a href="<?php echo esc_url( home_url() ); ?>" style="color:<?php echo esc_attr( $accent ); ?>;text-decoration:none;"><?php echo esc_html( '' !== trim( (string) $site ) ? $site : __( 'Website', 'fines-finest-booking' ) ); ?></a>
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
	 * Erlaubtes HTML im Inhalt der Mails, fuer wp_kses().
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
				'style'  => true,
				'align'  => true,
				'width'  => true,
				'valign' => true,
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
			array( 'display', 'letter-spacing', 'text-transform', 'vertical-align', 'border-radius', 'font-family', 'font-size', 'font-weight', 'line-height', 'text-decoration', 'margin', 'padding', 'width', 'height', 'color', 'background', 'background-color' )
		);
	}

	/**
	 * Baut einen Datenblock.
	 *
	 * @param array $rows Zeilen als Label => Wert.
	 * @return string
	 */
	protected static function detail_block( $rows ) {
		$text  = ffbooking_get_color( 'color_text' );
		$muted = ffbooking_get_color( 'color_muted' );
		$out   = '<table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="margin:16px 0 24px;">';

		foreach ( $rows as $label => $value ) {
			if ( '' === $value ) {
				continue;
			}
			$out .= '<tr><td style="padding:6px 0;font-family:Helvetica,Arial,sans-serif;font-size:12px;letter-spacing:0.12em;text-transform:uppercase;color:' . esc_attr( $muted ) . ';width:38%;vertical-align:top;">' . esc_html( $label ) . '</td>';
			$out .= '<td style="padding:6px 0;font-family:Helvetica,Arial,sans-serif;font-size:15px;color:' . esc_attr( $text ) . ';">' . wp_kses_post( $value ) . '</td></tr>';
		}

		return $out . '</table>';
	}

	/**
	 * Baut einen Button.
	 *
	 * @param string $url   Ziel.
	 * @param string $label Beschriftung.
	 * @return string
	 */
	protected static function button( $url, $label ) {
		$accent  = ffbooking_get_color( 'color_accent' );
		$schrift = FFBooking_Css::on_color( $accent );

		return '<p style="margin:0 0 20px;"><a href="' . esc_url( $url ) . '" style="display:inline-block;padding:14px 26px;background:' . esc_attr( $accent ) . ';color:' . esc_attr( $schrift ) . ';font-family:Helvetica,Arial,sans-serif;font-size:15px;font-weight:bold;text-decoration:none;border-radius:4px;">' . esc_html( $label ) . '</a></p>';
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
	 * Storno-Link einer Buchung.
	 *
	 * @param array $booking Buchung.
	 * @return string
	 */
	public static function cancel_url( $booking ) {
		$base = ffbooking_get_setting( 'booking_page_url' );
		if ( ! $base ) {
			$base = home_url( '/' );
		}

		return add_query_arg( 'ffbooking_cancel', $booking['token'], $base );
	}

	/**
	 * Erzeugt eine ICS-Datei und gibt den Pfad zurueck.
	 *
	 * @param array  $booking Buchung.
	 * @param array  $event   Termintyp.
	 * @param string $method  REQUEST oder CANCEL.
	 * @return string Pfad oder leerer String.
	 */
	protected static function build_ics( $booking, $event, $method = 'REQUEST' ) {
		$upload = wp_upload_dir();
		if ( ! empty( $upload['error'] ) ) {
			return '';
		}

		$dir = trailingslashit( $upload['basedir'] ) . 'ffb-tmp';
		if ( ! file_exists( $dir ) ) {
			wp_mkdir_p( $dir );
			// Verzeichnis vor direktem Zugriff schuetzen.
			@file_put_contents( $dir . '/index.html', '' ); // phpcs:ignore
			@file_put_contents( $dir . '/.htaccess', "Order allow,deny\nDeny from all\n" ); // phpcs:ignore
		}

		$location = '';
		if ( ! empty( $booking['meet_url'] ) ) {
			$location = $booking['meet_url'];
		} elseif ( 'phone' === $event['location'] ) {
			$location = __( 'Phone', 'fines-finest-booking' );
		} elseif ( $event['location_note'] ) {
			$location = $event['location_note'];
		}

		$description = wp_strip_all_tags( (string) $event['description'] );
		if ( ! empty( $booking['meet_url'] ) ) {
			/* translators: %s: video call link */
			$description .= "\n\n" . sprintf( __( 'Video call: %s', 'fines-finest-booking' ), $booking['meet_url'] );
		}

		$from_name = ffbooking_get_setting( 'from_name', get_bloginfo( 'name' ) );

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
			/* translators: 1: appointment type, 2: name of the host */
			'SUMMARY:' . self::ics_escape( sprintf( __( '%1$s with %2$s', 'fines-finest-booking' ), $event['title'], $from_name ) ),
			'DESCRIPTION:' . self::ics_escape( $description ),
			'LOCATION:' . self::ics_escape( $location ),
			'ORGANIZER;CN=' . self::ics_escape( $from_name ) . ':mailto:' . ffbooking_from_email(),
			'STATUS:' . ( 'CANCEL' === $method ? 'CANCELLED' : 'CONFIRMED' ),
			'SEQUENCE:' . ( 'CANCEL' === $method ? '1' : '0' ),
			'END:VEVENT',
			'END:VCALENDAR',
		);

		$file = $dir . '/termin-' . (int) $booking['id'] . '-' . substr( md5( $booking['token'] . $method ), 0, 8 ) . '.ics';

		if ( false === file_put_contents( $file, implode( "\r\n", $lines ) ) ) { // phpcs:ignore WordPress.WP.AlternativeFunctions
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
	 * Bestaetigung an die Person, die gebucht hat.
	 *
	 * @param array $booking Buchung.
	 * @param array $event   Termintyp.
	 * @return bool Ob wp_mail() den Versand angenommen hat.
	 */
	public static function send_confirmation( $booking, $event ) {
		$when     = self::format_datetime( $booking['start_utc'] );
		$duration = (int) $event['duration'];

		$rows = array(
			__( 'Appointment', 'fines-finest-booking' ) => $event['title'],
			__( 'When', 'fines-finest-booking' )        => $when . ' (' . ffbooking_timezone()->getName() . ')',
			/* translators: %d: duration in minutes */
			__( 'Duration', 'fines-finest-booking' )    => sprintf( _n( '%d minute', '%d minutes', $duration, 'fines-finest-booking' ), $duration ),
		);

		if ( ! empty( $booking['meet_url'] ) ) {
			$rows[ __( 'Where', 'fines-finest-booking' ) ] = self::link( $booking['meet_url'], 'Google Meet' );
		} elseif ( 'phone' === $event['location'] ) {
			$rows[ __( 'Where', 'fines-finest-booking' ) ] = $booking['phone']
				/* translators: %s: phone number */
				? sprintf( __( 'I will call you: %s', 'fines-finest-booking' ), $booking['phone'] )
				: __( 'I will call you', 'fines-finest-booking' );
		} elseif ( $event['location_note'] ) {
			$rows[ __( 'Where', 'fines-finest-booking' ) ] = $event['location_note'];
		}

		/* translators: %s: first name */
		$content  = '<p>' . esc_html( sprintf( __( 'Hello %s,', 'fines-finest-booking' ), self::first_name( $booking['name'] ) ) ) . '</p>';
		$content .= '<p>' . esc_html__( 'Your appointment is booked. Here are the details:', 'fines-finest-booking' ) . '</p>';
		$content .= self::detail_block( $rows );

		if ( ! empty( $booking['meet_url'] ) ) {
			$content .= self::button( $booking['meet_url'], __( 'Join video call', 'fines-finest-booking' ) );
		}

		$content .= '<p>' . esc_html__( 'The appointment is attached as a calendar file so you can add it to your calendar.', 'fines-finest-booking' ) . '</p>';
		$content .= '<p>' . sprintf(
			/* translators: %s: link with the text "Cancel appointment" */
			esc_html__( 'If it no longer fits, please cancel in time: %s', 'fines-finest-booking' ),
			self::link( self::cancel_url( $booking ), __( 'Cancel appointment', 'fines-finest-booking' ) )
		) . '</p>';
		$content .= '<p>' . esc_html__( 'See you then.', 'fines-finest-booking' ) . '</p>';

		$ics = self::build_ics( $booking, $event, 'REQUEST' );

		$sent = self::dispatch(
			$booking['email'],
			/* translators: 1: appointment type, 2: date and time */
			sprintf( __( 'Appointment confirmed: %1$s on %2$s', 'fines-finest-booking' ), $event['title'], $when ),
			self::wrap( __( 'Appointment confirmed', 'fines-finest-booking' ), $content ),
			$ics ? array( $ics ) : array()
		);

		self::cleanup( $ics );

		return (bool) $sent;
	}

	/**
	 * Benachrichtigung an die Person, die die Website betreibt.
	 *
	 * @param array $booking Buchung.
	 * @param array $event   Termintyp.
	 */
	public static function send_notification( $booking, $event ) {
		$to = ffbooking_get_setting( 'notify_email', get_option( 'admin_email' ) );
		if ( ! is_email( $to ) ) {
			return;
		}

		$when = self::format_datetime( $booking['start_utc'] );

		$rows = array(
			__( 'Appointment', 'fines-finest-booking' ) => $event['title'],
			__( 'When', 'fines-finest-booking' )        => $when,
			__( 'Name', 'fines-finest-booking' )        => $booking['name'],
			__( 'Email', 'fines-finest-booking' )       => self::link( 'mailto:' . $booking['email'], $booking['email'] ),
			__( 'Phone', 'fines-finest-booking' )       => $booking['phone'],
			__( 'Source', 'fines-finest-booking' )      => isset( $booking['source'] ) ? $booking['source'] : '',
		);

		foreach ( (array) $booking['answers'] as $label => $value ) {
			$rows[ $label ] = nl2br( esc_html( $value ) );
		}

		if ( ! empty( $booking['meet_url'] ) ) {
			// Nie die Adresse als Linktext: Leitet ein Versanddienst die Links um, wirkt das auf Spamfilter wie Phishing.
			$rows['Google Meet'] = self::link( $booking['meet_url'], __( 'Open Google Meet', 'fines-finest-booking' ) );
		}

		$content  = '<p>' . esc_html__( 'New booking through the website.', 'fines-finest-booking' ) . '</p>';
		$content .= self::detail_block( $rows );
		$content .= self::button( admin_url( 'admin.php?page=ffbooking-bookings' ), __( 'View bookings', 'fines-finest-booking' ) );

		self::dispatch(
			$to,
			/* translators: 1: name of the person who booked, 2: date and time */
			sprintf( __( 'New booking: %1$s on %2$s', 'fines-finest-booking' ), $booking['name'], $when ),
			self::wrap( __( 'New booking', 'fines-finest-booking' ), $content ),
			array(),
			self::headers_reply_to( $booking )
		);
	}

	/**
	 * Erinnerung am Tag vor dem Termin. Laeuft der Cron spaeter, auch am Tag selbst.
	 *
	 * @param array $booking Buchung.
	 * @param array $event   Termintyp.
	 */
	public static function send_reminder( $booking, $event ) {
		$when = self::format_datetime( $booking['start_utc'] );
		$time = self::time_only( $booking['start_utc'] );
		$day  = self::relative_day( $booking['start_utc'] );

		if ( 'today' === $day ) {
			$sentence = __( 'A quick reminder: our appointment is today.', 'fines-finest-booking' );
			$title    = __( 'Today is the day', 'fines-finest-booking' );
			/* translators: 1: appointment type, 2: time of day */
			$subject = sprintf( __( 'Reminder: %1$s today at %2$s', 'fines-finest-booking' ), $event['title'], $time );
		} elseif ( 'tomorrow' === $day ) {
			$sentence = __( 'A quick reminder: our appointment is tomorrow.', 'fines-finest-booking' );
			$title    = __( 'Tomorrow is the day', 'fines-finest-booking' );
			/* translators: 1: appointment type, 2: time of day */
			$subject = sprintf( __( 'Reminder: %1$s tomorrow at %2$s', 'fines-finest-booking' ), $event['title'], $time );
		} else {
			$sentence = __( 'A quick reminder of our appointment.', 'fines-finest-booking' );
			$title    = __( 'Your appointment is coming up', 'fines-finest-booking' );
			/* translators: 1: appointment type, 2: date and time */
			$subject = sprintf( __( 'Reminder: %1$s on %2$s', 'fines-finest-booking' ), $event['title'], $when );
		}

		/* translators: %s: first name */
		$content  = '<p>' . esc_html( sprintf( __( 'Hello %s,', 'fines-finest-booking' ), self::first_name( $booking['name'] ) ) ) . '</p>';
		$content .= '<p>' . esc_html( $sentence ) . '</p>';
		$content .= self::detail_block(
			array(
				__( 'Appointment', 'fines-finest-booking' ) => $event['title'],
				__( 'When', 'fines-finest-booking' )        => $when . ' (' . ffbooking_timezone()->getName() . ')',
			)
		);

		if ( ! empty( $booking['meet_url'] ) ) {
			$content .= self::button( $booking['meet_url'], __( 'Join video call', 'fines-finest-booking' ) );
		}

		$content .= '<p>' . sprintf(
			/* translators: %s: link with the text "Cancel here" */
			esc_html__( 'Does it no longer fit? %s', 'fines-finest-booking' ),
			self::link( self::cancel_url( $booking ), __( 'Cancel here', 'fines-finest-booking' ) )
		) . '</p>';

		self::dispatch( $booking['email'], $subject, self::wrap( $title, $content ) );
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
	 * Stornobestaetigung.
	 *
	 * @param array $booking Buchung.
	 */
	public static function send_cancellation( $booking ) {
		$event = FFBooking_Event_Types::get( $booking['event_type_id'] );
		$title = $event ? $event['title'] : __( 'Appointment', 'fines-finest-booking' );
		$when  = self::format_datetime( $booking['start_utc'] );

		/* translators: %s: first name */
		$content  = '<p>' . esc_html( sprintf( __( 'Hello %s,', 'fines-finest-booking' ), self::first_name( $booking['name'] ) ) ) . '</p>';
		/* translators: %s: date and time */
		$content .= '<p>' . esc_html( sprintf( __( 'Your appointment on %s is cancelled. The slot is available again.', 'fines-finest-booking' ), $when ) ) . '</p>';
		$content .= '<p>' . esc_html__( 'If you would like a new appointment, just book one.', 'fines-finest-booking' ) . '</p>';

		$page = ffbooking_get_setting( 'booking_page_url' );
		if ( $page ) {
			$content .= self::button( $page, __( 'Book a new appointment', 'fines-finest-booking' ) );
		}

		self::dispatch(
			$booking['email'],
			/* translators: %s: appointment type */
			sprintf( __( 'Appointment cancelled: %s', 'fines-finest-booking' ), $title ),
			self::wrap( __( 'Appointment cancelled', 'fines-finest-booking' ), $content )
		);

		$to = ffbooking_get_setting( 'notify_email', get_option( 'admin_email' ) );
		if ( is_email( $to ) ) {
			self::dispatch(
				$to,
				/* translators: 1: name of the person who booked, 2: date and time */
				sprintf( __( 'Cancellation: %1$s on %2$s', 'fines-finest-booking' ), $booking['name'], $when ),
				self::wrap(
					__( 'Appointment cancelled', 'fines-finest-booking' ),
					'<p>' . esc_html(
						sprintf(
							/* translators: 1: name, 2: email address, 3: date and time */
							__( '%1$s (%2$s) has cancelled the appointment on %3$s.', 'fines-finest-booking' ),
							$booking['name'],
							$booking['email'],
							$when
						)
					) . '</p>'
				),
				array(),
				self::headers_reply_to( $booking )
			);
		}
	}

	/**
	 * Vorname aus dem vollen Namen.
	 *
	 * @param string $name Name.
	 * @return string
	 */
	protected static function first_name( $name ) {
		$parts = preg_split( '/\s+/', trim( (string) $name ) );

		return $parts ? $parts[0] : $name;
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
