<?php
/**
 * Textbausteine der Buchungs-Mails: Standardtexte, eigene Texte global und je Termintyp.
 *
 * @package FinesFinestBooking
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Liest, speichert und saeubert die Textbausteine.
 *
 * Je Mail gibt es vier Felder: Betreff, Ueberschrift, Text oben, Text unten. Leer heisst
 * Standardtext. Die Standardtexte stehen nur im Code und sind uebersetzt, so bleiben Mails
 * nach einem Update mit besseren Standardtexten aktuell, solange niemand sie geaendert hat.
 *
 * Speicher: Option ffbooking_mail_texts (global) und Spalte mail_texts am Termintyp (JSON,
 * nur Abweichungen). Gleiche Form in beiden: Mail-Schluessel => Feld => Text, dazu send.
 */
class FFBooking_Mail_Texts {

	/**
	 * Option mit den globalen Texten.
	 */
	const OPTION = 'ffbooking_mail_texts';

	/**
	 * Mails an die Endkund*in.
	 *
	 * @var string[]
	 */
	const CUSTOMER_KEYS = array( 'confirmation', 'reminder', 'rescheduled', 'cancellation', 'followup', 'request_received', 'request_declined', 'request_expired' );

	/**
	 * Mails an die Betreiber*in.
	 *
	 * @var string[]
	 */
	const OPERATOR_KEYS = array( 'operator_new', 'operator_rescheduled', 'operator_cancellation', 'operator_request', 'operator_withdrawn' );

	/**
	 * Mails zu Anfragen (Termintypen, die erst bestaetigt werden). Sie gehen immer als Plugin-Mail raus, nie als
	 * Brevo-Vorlage.
	 *
	 * @var string[]
	 */
	const REQUEST_KEYS = array( 'request_received', 'request_declined', 'request_expired', 'operator_request', 'operator_withdrawn' );

	/**
	 * Mails, die sich abschalten lassen. Bestaetigung, Verschoben und Absage an die Endkund*in
	 * nicht: Sonst fehlt der Absage-Link. "Neue Anfrage" auch nicht: Sonst verfallen Anfragen ungesehen.
	 *
	 * @var string[]
	 */
	const SWITCHABLE_KEYS = array( 'reminder', 'followup', 'operator_new', 'operator_rescheduled', 'operator_cancellation', 'operator_withdrawn' );

	/**
	 * Abschaltbare Mails, die ab Werk aus sind. Alle anderen sind ab Werk an. "Nach dem Termin" darf nach einem
	 * Update niemanden ungefragt erreichen.
	 *
	 * @var string[]
	 */
	const DEFAULT_OFF_KEYS = array( 'followup' );

	/**
	 * Bearbeitbare Felder je Mail.
	 *
	 * @var string[]
	 */
	const FIELDS = array( 'subject', 'heading', 'intro', 'outro' );

	/**
	 * Alle Mail-Schluessel.
	 *
	 * @return string[]
	 */
	public static function keys() {
		return array_merge( self::CUSTOMER_KEYS, self::OPERATOR_KEYS );
	}

	/**
	 * Geht die Mail an die Betreiber*in?
	 *
	 * @param string $mail_key Mail-Schluessel.
	 * @return bool
	 */
	public static function is_operator( $mail_key ) {
		return in_array( $mail_key, self::OPERATOR_KEYS, true );
	}

	/**
	 * Laesst sich die Mail abschalten?
	 *
	 * @param string $mail_key Mail-Schluessel.
	 * @return bool
	 */
	public static function is_switchable( $mail_key ) {
		return in_array( $mail_key, self::SWITCHABLE_KEYS, true );
	}

	/**
	 * Geht die Mail ohne eigene Einstellung raus?
	 *
	 * @param string $mail_key Mail-Schluessel.
	 * @return bool
	 */
	public static function default_on( $mail_key ) {
		return ! in_array( $mail_key, self::DEFAULT_OFF_KEYS, true );
	}

	/**
	 * Name der Mail fuer die Oberflaeche.
	 *
	 * @param string $mail_key Mail-Schluessel.
	 * @return string
	 */
	public static function label( $mail_key ) {
		$labels = array(
			'confirmation'          => __( 'Confirmation', 'fines-finest-booking' ),
			'reminder'              => __( 'Reminder', 'fines-finest-booking' ),
			'rescheduled'           => __( 'Rescheduled', 'fines-finest-booking' ),
			'cancellation'          => __( 'Cancellation', 'fines-finest-booking' ),
			'followup'              => __( 'After the appointment', 'fines-finest-booking' ),
			'operator_new'          => __( 'New booking (to you)', 'fines-finest-booking' ),
			'operator_rescheduled'  => __( 'Rescheduled (to you)', 'fines-finest-booking' ),
			'operator_cancellation' => __( 'Cancellation (to you)', 'fines-finest-booking' ),
			'request_received'      => __( 'Request received', 'fines-finest-booking' ),
			'request_declined'      => __( 'Request declined', 'fines-finest-booking' ),
			'request_expired'       => __( 'Request expired', 'fines-finest-booking' ),
			'operator_request'      => __( 'New request (to you)', 'fines-finest-booking' ),
			'operator_withdrawn'    => __( 'Request withdrawn (to you)', 'fines-finest-booking' ),
		);

		return isset( $labels[ $mail_key ] ) ? $labels[ $mail_key ] : (string) $mail_key;
	}

	/**
	 * Standardtexte einer Mail, in der gerade aktiven Sprache.
	 *
	 * Leerzeile heisst neuer Absatz, wie in den Feldern im Editor.
	 *
	 * @param string $mail_key Mail-Schluessel.
	 * @return array subject, heading, intro, outro. Leeres Feld bei unbekannter Mail.
	 */
	public static function defaults( $mail_key ) {
		$hello = __( 'Hello {vorname},', 'fines-finest-booking' );

		switch ( $mail_key ) {
			case 'confirmation':
				return array(
					'subject' => __( 'Appointment confirmed: {termintyp} on {datum}, {uhrzeit}', 'fines-finest-booking' ),
					'heading' => __( 'Appointment confirmed', 'fines-finest-booking' ),
					'intro'   => $hello . "\n\n" . __( 'Your appointment is booked. Here are the details:', 'fines-finest-booking' ),
					'outro'   => __( 'See you then.', 'fines-finest-booking' ),
				);
			case 'reminder':
				return array(
					'subject' => __( 'Reminder: {termintyp} {wann}', 'fines-finest-booking' ),
					'heading' => __( 'Your appointment is coming up', 'fines-finest-booking' ),
					'intro'   => $hello . "\n\n" . __( 'A quick reminder: our appointment is {wann}.', 'fines-finest-booking' ),
					'outro'   => '',
				);
			case 'rescheduled':
				return array(
					'subject' => __( 'Appointment moved: {termintyp} on {datum}, {uhrzeit}', 'fines-finest-booking' ),
					'heading' => __( 'Appointment moved', 'fines-finest-booking' ),
					'intro'   => $hello . "\n\n" . __( 'Your appointment has been moved. Here are the new details:', 'fines-finest-booking' ),
					'outro'   => __( 'See you then.', 'fines-finest-booking' ),
				);
			case 'cancellation':
				return array(
					'subject' => __( 'Appointment cancelled: {termintyp}', 'fines-finest-booking' ),
					'heading' => __( 'Appointment cancelled', 'fines-finest-booking' ),
					'intro'   => $hello . "\n\n" . __( 'Your appointment on {datum}, {uhrzeit} is cancelled. The slot is available again.', 'fines-finest-booking' ),
					'outro'   => __( 'If you would like a new appointment, just book one.', 'fines-finest-booking' ),
				);
			case 'followup':
				return array(
					'subject' => __( 'Thank you: {termintyp} on {datum}', 'fines-finest-booking' ),
					'heading' => __( 'Thank you for your time', 'fines-finest-booking' ),
					'intro'   => $hello . "\n\n" . __( 'Thank you for our appointment on {datum}.', 'fines-finest-booking' ),
					'outro'   => '',
				);
			case 'operator_new':
				return array(
					'subject' => __( 'New booking: {name} on {datum}, {uhrzeit}', 'fines-finest-booking' ),
					'heading' => __( 'New booking', 'fines-finest-booking' ),
					'intro'   => __( 'New booking through the website.', 'fines-finest-booking' ),
					'outro'   => '',
				);
			case 'operator_rescheduled':
				return array(
					'subject' => __( 'Appointment moved: {name} on {datum}, {uhrzeit}', 'fines-finest-booking' ),
					'heading' => __( 'Appointment moved', 'fines-finest-booking' ),
					'intro'   => __( '{name} has moved the appointment. Previously: {alter_termin}.', 'fines-finest-booking' ),
					'outro'   => '',
				);
			case 'operator_cancellation':
				return array(
					'subject' => __( 'Cancellation: {name} on {datum}, {uhrzeit}', 'fines-finest-booking' ),
					'heading' => __( 'Appointment cancelled', 'fines-finest-booking' ),
					'intro'   => __( '{name} ({email}) has cancelled the appointment on {datum}, {uhrzeit}.', 'fines-finest-booking' ),
					'outro'   => '',
				);
			case 'request_received':
				return array(
					'subject' => __( 'Request received: {termintyp} on {datum}, {uhrzeit}', 'fines-finest-booking' ),
					'heading' => __( 'Your request has arrived', 'fines-finest-booking' ),
					'intro'   => $hello . "\n\n" . __( 'Thank you for your request. The appointment is not confirmed yet. I am holding the time for you until {frist}.', 'fines-finest-booking' ),
					'outro'   => __( 'You will get an email as soon as I have confirmed or declined your request.', 'fines-finest-booking' ),
				);
			case 'request_declined':
				return array(
					'subject' => __( 'Request declined: {termintyp} on {datum}, {uhrzeit}', 'fines-finest-booking' ),
					'heading' => __( 'The appointment does not work out', 'fines-finest-booking' ),
					'intro'   => $hello . "\n\n" . __( 'I cannot confirm your request for {datum}, {uhrzeit}. The appointment does not take place.', 'fines-finest-booking' ),
					'outro'   => __( 'If another time suits you, just send a new request.', 'fines-finest-booking' ),
				);
			case 'request_expired':
				return array(
					'subject' => __( 'Request expired: {termintyp} on {datum}, {uhrzeit}', 'fines-finest-booking' ),
					'heading' => __( 'Your request has expired', 'fines-finest-booking' ),
					'intro'   => $hello . "\n\n" . __( 'I did not answer your request for {datum}, {uhrzeit} in time. It has expired and the appointment does not take place.', 'fines-finest-booking' ),
					'outro'   => __( 'If another time suits you, just send a new request.', 'fines-finest-booking' ),
				);
			case 'operator_request':
				return array(
					'subject' => __( 'New request: {name} on {datum}, {uhrzeit}', 'fines-finest-booking' ),
					'heading' => __( 'New request', 'fines-finest-booking' ),
					'intro'   => __( 'New request through the website. Please confirm or decline it by {frist}, then it expires.', 'fines-finest-booking' ),
					'outro'   => '',
				);
			case 'operator_withdrawn':
				return array(
					'subject' => __( 'Request withdrawn: {name} on {datum}, {uhrzeit}', 'fines-finest-booking' ),
					'heading' => __( 'Request withdrawn', 'fines-finest-booking' ),
					'intro'   => __( '{name} ({email}) has withdrawn the request for {datum}, {uhrzeit}. The time is available again.', 'fines-finest-booking' ),
					'outro'   => '',
				);
		}

		return array_fill_keys( self::FIELDS, '' );
	}

	/**
	 * Gespeicherte globale Texte, gesaeubert.
	 *
	 * @return array Mail-Schluessel => Feld => Text, dazu send (bool) bei abschaltbaren Mails.
	 */
	public static function global_texts() {
		$stored = get_option( self::OPTION, array() );

		return self::sanitize( is_array( $stored ) ? $stored : array(), false );
	}

	/**
	 * Abweichende Texte eines Termintyps.
	 *
	 * @param array|null $event Termintyp, mail_texts als Feld oder JSON.
	 * @return array Mail-Schluessel => Feld => Text, dazu send ('', 'on', 'off').
	 */
	public static function event_texts( $event ) {
		if ( ! is_array( $event ) || empty( $event['mail_texts'] ) ) {
			return array();
		}
		$raw = $event['mail_texts'];
		if ( is_string( $raw ) ) {
			$raw = json_decode( $raw, true );
		}

		return self::sanitize( is_array( $raw ) ? $raw : array(), true );
	}

	/**
	 * Wirksame Texte einer Mail: Abweichung des Termintyps, sonst globaler Text, sonst Standard.
	 *
	 * Globale eigene Texte gelten nur fuer Termintypen in der Sprache der Website. Ein Termintyp
	 * mit anderer Sprache bekommt die uebersetzten Standardtexte und seine eigenen Abweichungen.
	 *
	 * @param string    $mail_key Mail-Schluessel.
	 * @param int|array $event    Termintyp-ID oder Termintyp, 0 fuer nur global.
	 * @return array subject, heading, intro, outro (gesaeubert, Platzhalter noch nicht ersetzt).
	 */
	public static function get( $mail_key, $event = 0 ) {
		$event    = self::resolve_event( $event );
		$defaults = self::defaults( $mail_key );
		$global   = self::uses_global( $event ) ? self::global_texts() : array();
		$own      = self::event_texts( $event );
		$out      = array();

		foreach ( self::FIELDS as $field ) {
			if ( isset( $own[ $mail_key ][ $field ] ) && '' !== $own[ $mail_key ][ $field ] ) {
				$out[ $field ] = $own[ $mail_key ][ $field ];
			} elseif ( isset( $global[ $mail_key ][ $field ] ) && '' !== $global[ $mail_key ][ $field ] ) {
				$out[ $field ] = $global[ $mail_key ][ $field ];
			} else {
				$out[ $field ] = $defaults[ $field ];
			}
			// Ein einzelner Bindestrich heisst "leer lassen". Nur fuer die Texte ueber und unter den Termindaten,
			// Betreff und Ueberschrift braucht jede Mail.
			if ( in_array( $field, self::EMPTYABLE, true ) && self::LEAVE_EMPTY === trim( (string) $out[ $field ] ) ) {
				$out[ $field ] = '';
			}
		}

		return $out;
	}

	/**
	 * Geht diese Mail raus? Beim Termintyp "wie global" (leer), "an" oder "aus".
	 *
	 * @param string    $mail_key Mail-Schluessel.
	 * @param int|array $event    Termintyp-ID oder Termintyp, 0 fuer nur global.
	 * @return bool
	 */
	public static function enabled( $mail_key, $event = 0 ) {
		if ( ! self::is_switchable( $mail_key ) ) {
			return true;
		}

		$own = self::event_texts( self::resolve_event( $event ) );
		if ( isset( $own[ $mail_key ]['send'] ) && '' !== $own[ $mail_key ]['send'] ) {
			return 'on' === $own[ $mail_key ]['send'];
		}

		$global = self::global_texts();

		return isset( $global[ $mail_key ]['send'] ) ? (bool) $global[ $mail_key ]['send'] : self::default_on( $mail_key );
	}

	/**
	 * Speichert die globalen Texte. Saeubert vorher, leere Felder fallen weg.
	 *
	 * @param array $input Mail-Schluessel => Feld => Text, dazu send.
	 * @return array Was gespeichert wurde.
	 */
	public static function save_global( $input ) {
		$clean = self::compact( self::sanitize( (array) $input, false ) );
		update_option( self::OPTION, $clean, false );

		return $clean;
	}

	/**
	 * Abweichende Texte eines Termintyps als JSON fuer die Spalte mail_texts.
	 *
	 * @param array $input Mail-Schluessel => Feld => Text, dazu send ('', 'on', 'off').
	 * @return string JSON, "{}" ohne Abweichungen.
	 */
	public static function encode_event( $input ) {
		$clean = self::compact( self::sanitize( (array) $input, true ) );

		return (string) wp_json_encode( $clean ? $clean : new stdClass() );
	}

	/**
	 * Saeubert Texte fuer den Speicher.
	 *
	 * Betreff und Ueberschrift: reiner Text, eine Zeile. Text oben und unten: nur die schmale
	 * Liste aus allowed_user_html(), Links nur mit http, https und mailto. Unbekannte Mails und
	 * Felder fallen weg. Platzhalter bleiben als Text stehen.
	 *
	 * @param array $input    Rohdaten.
	 * @param bool  $for_event Fuer einen Termintyp: send ist dann '', 'on' oder 'off'.
	 * @return array
	 */
	public static function sanitize( $input, $for_event = false ) {
		$out = array();

		foreach ( self::keys() as $key ) {
			if ( empty( $input[ $key ] ) || ! is_array( $input[ $key ] ) ) {
				continue;
			}
			$row   = $input[ $key ];
			$clean = array();

			foreach ( array( 'subject', 'heading' ) as $field ) {
				if ( isset( $row[ $field ] ) && is_scalar( $row[ $field ] ) ) {
					$clean[ $field ] = self::sanitize_line( $row[ $field ] );
				}
			}
			foreach ( array( 'intro', 'outro' ) as $field ) {
				if ( isset( $row[ $field ] ) && is_scalar( $row[ $field ] ) ) {
					$clean[ $field ] = self::sanitize_text( $row[ $field ] );
				}
			}

			if ( self::is_switchable( $key ) && array_key_exists( 'send', $row ) ) {
				if ( $for_event ) {
					$send          = is_scalar( $row['send'] ) ? (string) $row['send'] : '';
					$clean['send'] = in_array( $send, array( 'on', 'off' ), true ) ? $send : '';
				} else {
					$clean['send'] = ! empty( $row['send'] );
				}
			}

			if ( $clean ) {
				$out[ $key ] = $clean;
			}
		}

		return $out;
	}

	/**
	 * Eine Zeile reiner Text, etwa der Betreff.
	 *
	 * @param mixed $text Rohtext.
	 * @return string
	 */
	public static function sanitize_line( $text ) {
		$text = wp_strip_all_tags( (string) $text );
		$text = preg_replace( '/[\r\n\t]+/', ' ', $text );

		return trim( (string) preg_replace( '/ {2,}/', ' ', $text ) );
	}

	/**
	 * Wer in ein Textfeld nur dieses Zeichen schreibt, laesst den Text leer. Ein leeres Feld heisst
	 * "Standardtext", darum braucht es ein eigenes Zeichen fuer "kein Text".
	 */
	const LEAVE_EMPTY = '-';

	/**
	 * Felder, die leer bleiben duerfen.
	 */
	const EMPTYABLE = array( 'intro', 'outro' );

	/**
	 * Gespeicherter Text fuer ein Eingabefeld. Gespeichert ist HTML, "&", "<" und ">" stehen dort maskiert.
	 * Im Feld sollen wieder die Zeichen stehen, sonst sieht man nach dem Speichern "&amp;" oder "&lt;3".
	 *
	 * @param string $text Gespeicherter Text.
	 * @return string
	 */
	public static function for_field( $text ) {
		// Auch "<" und ">": Ein "<3" stand sonst nach dem Speichern als "&lt;3" im Feld. "&amp;" zuletzt,
		// damit ein getipptes "&lt;" (gespeichert als "&amp;lt;") nicht zum Zeichen wird.
		return str_replace( array( '&lt;', '&gt;', '&amp;' ), array( '<', '>', '&' ), (string) $text );
	}

	/**
	 * Text oben oder unten: nur die schmale Liste fuer Nutzertexte.
	 *
	 * @param mixed $text Rohtext.
	 * @return string
	 */
	public static function sanitize_text( $text ) {
		$text = str_replace( array( "\r\n", "\r" ), "\n", (string) $text );

		return trim( wp_kses( $text, self::allowed_user_html(), array( 'http', 'https', 'mailto' ) ) );
	}

	/**
	 * Erlaubtes HTML in Nutzertexten. Absichtlich schmaler als die Liste des Mail-Rahmens:
	 * kein style, keine class, keine Tabellen.
	 *
	 * @return array Fuer wp_kses().
	 */
	public static function allowed_user_html() {
		return array(
			'p'      => array(),
			'br'     => array(),
			'strong' => array(),
			'em'     => array(),
			'a'      => array( 'href' => true ),
		);
	}

	/**
	 * Macht aus einem gesaeuberten Nutzertext Absaetze: Leerzeile heisst neuer Absatz,
	 * einfacher Umbruch wird zu br. Text, der schon Absaetze hat, bleibt wie er ist.
	 *
	 * @param string $text   Text (gesaeubert, Platzhalter schon ersetzt).
	 * @param string $pstyle Stil fuer die Absaetze, etwa margin.
	 * @return string
	 */
	public static function paragraphs( $text, $pstyle = '' ) {
		$text = trim( (string) $text );
		if ( '' === $text ) {
			return '';
		}
		$open = '' !== $pstyle ? '<p style="' . esc_attr( $pstyle ) . '">' : '<p>';

		if ( preg_match( '#<p[\s>]#i', $text ) ) {
			return '' !== $pstyle ? (string) preg_replace( '#<p>#i', $open, $text ) : $text;
		}

		$out = '';
		foreach ( preg_split( "/\n\s*\n/", $text ) as $block ) {
			$block = trim( $block );
			if ( '' !== $block ) {
				$out .= $open . str_replace( "\n", '<br>', $block ) . '</p>';
			}
		}

		return $out;
	}

	/**
	 * Hat jemand eigene Texte gespeichert? Fuer die Zeile im Einrichtungsstand.
	 *
	 * @return bool
	 */
	public static function has_custom_global() {
		foreach ( self::global_texts() as $row ) {
			foreach ( self::FIELDS as $field ) {
				if ( isset( $row[ $field ] ) && '' !== $row[ $field ] ) {
					return true;
				}
			}
		}

		return false;
	}

	/**
	 * Sprache der Website, ohne Umschalten durch switch_to_locale().
	 *
	 * @return string
	 */
	public static function site_locale() {
		$locale = (string) get_option( 'WPLANG', '' );

		return '' !== $locale ? $locale : 'en_US';
	}

	/**
	 * Gelten die globalen eigenen Texte fuer diesen Termintyp?
	 *
	 * @param array|null $event Termintyp.
	 * @return bool
	 */
	protected static function uses_global( $event ) {
		$language = is_array( $event ) && isset( $event['mail_language'] ) ? (string) $event['mail_language'] : '';

		return '' === $language || self::site_locale() === $language;
	}

	/**
	 * Termintyp aus ID oder Feld.
	 *
	 * @param int|array $event Termintyp-ID oder Termintyp.
	 * @return array|null
	 */
	protected static function resolve_event( $event ) {
		if ( is_array( $event ) ) {
			return $event;
		}
		if ( (int) $event > 0 && class_exists( 'FFBooking_Event_Types' ) ) {
			return FFBooking_Event_Types::get( (int) $event );
		}

		return null;
	}

	/**
	 * Entfernt leere Felder und leere Mails, damit nur Abweichungen gespeichert werden.
	 * Der Haken send bleibt immer stehen, er ist auch als false eine Aussage.
	 *
	 * @param array $texts Gesaeuberte Texte.
	 * @return array
	 */
	protected static function compact( $texts ) {
		$out = array();
		foreach ( $texts as $key => $row ) {
			$row = array_filter(
				$row,
				static function ( $value, $field ) {
					return 'send' === $field ? '' !== $value : '' !== $value && null !== $value;
				},
				ARRAY_FILTER_USE_BOTH
			);
			if ( $row ) {
				$out[ $key ] = $row;
			}
		}

		return $out;
	}
}
