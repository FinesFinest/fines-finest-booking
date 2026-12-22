<?php
/**
 * Platzhalter in den Texten der Buchungs-Mails.
 *
 * @package FinesFinestBooking
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Baut die Werte der Platzhalter einer Buchung und setzt sie in Texte ein.
 *
 * values() liefert rohe Werte (ohne Escaping). Erst replace() escapt, je nach Art des
 * Platzhalters: Adressen mit esc_url(), alles andere mit esc_html(). So passen dieselben
 * Werte fuer HTML, Betreff (replace_plain) und Brevo (brevo_params).
 */
class FFBooking_Placeholders {

	/**
	 * Platzhalter, deren Wert eine Adresse ist.
	 *
	 * @var string[]
	 */
	protected static $url_keys = array( 'meet_link', 'absage_link', 'verschieben_link', 'buchungsseite', 'google_link', 'apple_link', 'outlook_link', 'microsoft365_link' );

	/**
	 * Platzhalter mit Angaben der buchenden Person, die nur die Betreiber*in bekommt.
	 *
	 * @var string[]
	 */
	protected static $operator_only = array( 'email', 'telefon', 'quelle', 'antworten' );

	/**
	 * Links der Endkund*in. In Mails an die Betreiber*in gibt es sie nicht: Ein Klick dort sagte den
	 * Termin im Namen der Kund*in ab oder verschoebe ihn.
	 *
	 * @var string[]
	 */
	protected static $customer_only = array( 'absage_link', 'verschieben_link' );

	/**
	 * Mails mit der Frist einer offenen Anfrage. Nur dort gibt es {frist}.
	 *
	 * @var string[]
	 */
	protected static $with_deadline = array( 'request_received', 'operator_request' );

	/**
	 * Platzhalter im Text. Gross- und Kleinschreibung, Bindestrich statt Unterstrich und Leerzeichen
	 * in der Klammer zaehlen nicht: {Vorname}, {meet-link} und { vorname } gelten wie {vorname}, {meet_link}.
	 */
	const PATTERN = '/\{\s*([A-Za-z][A-Za-z0-9_\-]*)\s*\}/';

	/**
	 * Name eines Platzhalters in der gespeicherten Schreibweise.
	 *
	 * @param string $name Name aus dem Text.
	 * @return string
	 */
	public static function normalize( $name ) {
		return strtolower( str_replace( '-', '_', trim( (string) $name ) ) );
	}

	/**
	 * Platzhalter, die eine Mail kennt, in der Reihenfolge fuer die Leiste im Editor.
	 *
	 * @param string $mail_key Mail-Schluessel.
	 * @return string[] Namen ohne geschweifte Klammern.
	 */
	public static function names( $mail_key ) {
		$names = array( 'vorname', 'name', 'termintyp', 'datum', 'uhrzeit', 'dauer', 'wann', 'ort', 'meet_link', 'absage_link', 'verschieben_link', 'buchungsseite', 'website' );

		if ( in_array( $mail_key, FFBooking_Mail_Texts::REQUEST_KEYS, true ) ) {
			// Eine Anfrage hat keinen Meet-Link und laesst sich nicht verschieben. absage_link zieht sie zurueck
			// und steht nur in "Anfrage erhalten", danach gibt es nichts mehr zurueckzuziehen.
			$names = array_values( array_diff( $names, array( 'meet_link', 'verschieben_link' ), 'request_received' === $mail_key ? array() : array( 'absage_link' ) ) );
		}
		if ( 'followup' === $mail_key ) {
			// Der Termin ist vorbei: nichts zum Absagen, Verschieben oder Beitreten.
			$names = array_values( array_diff( $names, array( 'meet_link', 'absage_link', 'verschieben_link' ) ) );
		}
		if ( in_array( $mail_key, self::$with_deadline, true ) ) {
			$names[] = 'frist';
		}
		if ( 'confirmation' === $mail_key ) {
			array_push( $names, 'google_link', 'apple_link', 'outlook_link', 'microsoft365_link' );
		}
		if ( in_array( $mail_key, array( 'cancellation', 'operator_cancellation', 'request_declined' ), true ) ) {
			$names[] = 'nachricht';
		}
		if ( in_array( $mail_key, array( 'rescheduled', 'operator_rescheduled' ), true ) ) {
			$names[] = 'alter_termin';
		}
		if ( FFBooking_Mail_Texts::is_operator( $mail_key ) ) {
			$names = array_merge( array_values( array_diff( $names, self::$customer_only ) ), self::$operator_only );
		}

		return $names;
	}

	/**
	 * Beschriftungen der Platzhalter fuer die Leiste im Editor.
	 *
	 * @return array Name => Beschriftung.
	 */
	public static function labels() {
		return array(
			'vorname'          => __( 'First name', 'fines-finest-booking' ),
			'name'             => __( 'Full name', 'fines-finest-booking' ),
			'termintyp'        => __( 'Appointment type', 'fines-finest-booking' ),
			'datum'            => __( 'Date', 'fines-finest-booking' ),
			'uhrzeit'          => __( 'Time', 'fines-finest-booking' ),
			'dauer'            => __( 'Duration', 'fines-finest-booking' ),
			'wann'             => __( 'When (today, tomorrow or date)', 'fines-finest-booking' ),
			'ort'              => __( 'Location', 'fines-finest-booking' ),
			'meet_link'        => __( 'Video call link', 'fines-finest-booking' ),
			'absage_link'      => __( 'Cancel link', 'fines-finest-booking' ),
			'verschieben_link' => __( 'Reschedule link', 'fines-finest-booking' ),
			'buchungsseite'    => __( 'Booking page', 'fines-finest-booking' ),
			'website'          => __( 'Website name', 'fines-finest-booking' ),
			'google_link'      => __( 'Google calendar link', 'fines-finest-booking' ),
			'apple_link'       => __( 'Apple calendar link', 'fines-finest-booking' ),
			'outlook_link'     => __( 'Outlook calendar link', 'fines-finest-booking' ),
			'microsoft365_link' => __( 'Microsoft 365 calendar link', 'fines-finest-booking' ),
			'nachricht'        => __( 'Message from the host', 'fines-finest-booking' ),
			'alter_termin'     => __( 'Previous appointment', 'fines-finest-booking' ),
			'frist'            => __( 'Deadline for the answer', 'fines-finest-booking' ),
			'email'            => __( 'Email', 'fines-finest-booking' ),
			'telefon'          => __( 'Phone', 'fines-finest-booking' ),
			'quelle'           => __( 'Source', 'fines-finest-booking' ),
			'antworten'        => __( 'Answers', 'fines-finest-booking' ),
		);
	}

	/**
	 * Rohe Werte aller Platzhalter einer Mail.
	 *
	 * @param array  $booking  Buchung (Datenbankzeile oder Daten aus der Buchung, answers als Feld oder JSON).
	 * @param string $mail_key Mail-Schluessel.
	 * @param array  $extra    event (Termintyp, sonst gelesen), message (Nachricht bei Absage),
	 *                         old_booking (Buchung vor dem Verschieben), old_event (deren Termintyp),
	 *                         now (Zeitstempel fuer {wann}: gesetzt, wenn die Mail erst spaeter rausgeht, etwa bei Brevo eingeplant).
	 * @return array Name => Wert, ohne Escaping.
	 */
	public static function values( $booking, $mail_key, $extra = array() ) {
		$event = isset( $extra['event'] ) && is_array( $extra['event'] ) ? $extra['event'] : FFBooking_Event_Types::get( isset( $booking['event_type_id'] ) ? (int) $booking['event_type_id'] : 0 );
		$event = is_array( $event ) ? $event : array();
		$now   = isset( $extra['now'] ) ? (int) $extra['now'] : null;
		$start = isset( $booking['start_utc'] ) ? (string) $booking['start_utc'] : '';
		$end   = isset( $booking['end_utc'] ) ? (string) $booking['end_utc'] : '';
		$name  = isset( $booking['name'] ) ? trim( (string) $booking['name'] ) : '';

		$values = array(
			'vorname'          => self::first_name( $name ),
			'name'             => $name,
			'termintyp'        => isset( $event['title'] ) ? (string) $event['title'] : '',
			'datum'            => '' !== $start ? FFBooking_Mailer::date_only( $start ) : '',
			'uhrzeit'          => '' !== $start ? self::time_range( $start, $end ) : '',
			'dauer'            => self::duration( $event, $start, $end ),
			'wann'             => '' !== $start ? self::when( $start, $now ) : '',
			'ort'              => self::location( $booking, $event ),
			'meet_link'        => isset( $booking['meet_url'] ) ? (string) $booking['meet_url'] : '',
			'absage_link'      => ! empty( $booking['token'] ) ? FFBooking_Mailer::cancel_url( $booking ) : '',
			'verschieben_link' => ! empty( $booking['token'] ) ? FFBooking_Mailer::reschedule_url( $booking ) : '',
			'buchungsseite'    => self::booking_page(),
			'website'          => wp_specialchars_decode( (string) get_bloginfo( 'name' ), ENT_QUOTES ),
			// Nur fuer die Bestaetigung, siehe unten.
			'google_link'      => '',
			'apple_link'       => '',
			'outlook_link'     => '',
			'microsoft365_link' => '',
			'nachricht'        => '',
			'alter_termin'     => '',
		);

		// Kalender-Links nur in der Bestaetigung. In spaeteren Mails legte der Klick einen zweiten Eintrag an.
		if ( 'confirmation' === $mail_key && '' !== $start ) {
			$values['google_link']       = FFBooking_Mailer::is_gmail_guest( $booking ) ? '' : FFBooking_Mailer::google_url( $booking, $event );
			$values['apple_link']        = FFBooking_Calendar_File::url( $booking );
			$values['outlook_link']      = FFBooking_Mailer::outlook_url( $booking, $event );
			$values['microsoft365_link'] = FFBooking_Mailer::microsoft365_url( $booking, $event );
		}

		if ( isset( $extra['message'] ) ) {
			$values['nachricht'] = trim( (string) $extra['message'] );
		} elseif ( ! empty( $booking['cancel_message'] ) ) {
			$values['nachricht'] = trim( (string) $booking['cancel_message'] );
		}

		if ( ! empty( $extra['old_booking'] ) && is_array( $extra['old_booking'] ) ) {
			$values['alter_termin'] = self::old_appointment( $extra['old_booking'], isset( $extra['old_event'] ) ? $extra['old_event'] : null, $event );
		} elseif ( ! empty( $booking['rescheduled_from'] ) ) {
			// Paket Verschieben speichert JSON (FFBooking_Bookings::encode_previous()), sonst steht Text drin.
			$previous               = FFBooking_Bookings::decode_previous( $booking );
			$values['alter_termin'] = $previous ? self::old_appointment( $previous, null, $event ) : (string) $booking['rescheduled_from'];
		}

		// Ohne Verschieben (Termintyp erlaubt es nicht, zu kurzfristig) kein Link, der ins Leere fuehrt.
		if ( '' !== $values['verschieben_link'] && ! FFBooking_Mailer::reschedule_available( $booking, $event ) ) {
			$values['verschieben_link'] = '';
		}

		if ( in_array( $mail_key, self::$with_deadline, true ) ) {
			$values['frist'] = ! empty( $booking['hold_until'] ) ? FFBooking_Mailer::format_datetime( (string) $booking['hold_until'] ) : '';
		}
		if ( in_array( $mail_key, FFBooking_Mail_Texts::REQUEST_KEYS, true ) ) {
			// Was names() fuer diese Mail nicht nennt, bleibt im Text stehen und faellt in der Vorschau auf.
			unset( $values['meet_link'], $values['verschieben_link'] );
			if ( 'request_received' !== $mail_key ) {
				unset( $values['absage_link'] );
			}
		}

		if ( 'followup' === $mail_key ) {
			// Wie in names(): Die Links zum Termin gibt es nach dem Termin nicht.
			unset( $values['meet_link'], $values['absage_link'], $values['verschieben_link'] );
		}

		if ( FFBooking_Mail_Texts::is_operator( $mail_key ) ) {
			// Die Links der Endkund*in gibt es hier nicht, sie bleiben als Text stehen und fallen in der Vorschau auf.
			foreach ( self::$customer_only as $name ) {
				unset( $values[ $name ] );
			}
			$values['email']     = isset( $booking['email'] ) ? (string) $booking['email'] : '';
			$values['telefon']   = isset( $booking['phone'] ) ? (string) $booking['phone'] : '';
			$values['quelle']    = isset( $booking['source'] ) ? (string) $booking['source'] : '';
			$values['antworten'] = self::answers_text( isset( $booking['answers'] ) ? $booking['answers'] : array() );
		}

		/**
		 * Werte der Platzhalter vor dem Einsetzen, roh und ohne Escaping.
		 *
		 * @param array  $values   Name => Wert.
		 * @param array  $booking  Buchung.
		 * @param string $mail_key Mail-Schluessel.
		 * @param array  $extra    Zusatzangaben.
		 */
		return (array) apply_filters( 'ffbooking_placeholder_values', $values, $booking, $mail_key, $extra );
	}

	/**
	 * Escapt mehrzeiligen Text und macht aus jedem Umbruch ein br.
	 *
	 * @param string $text Rohtext.
	 * @return string
	 */
	public static function line_breaks( $text ) {
		return str_replace( array( "\r\n", "\n", "\r" ), '<br>', esc_html( (string) $text ) );
	}

	/**
	 * Setzt Werte in HTML ein. Adressen mit esc_url(), Text mit esc_html(), Antworten mit Zeilenumbruechen.
	 *
	 * Unbekannte Platzhalter bleiben stehen, damit Tippfehler auffallen.
	 *
	 * @param string $text   Text mit Platzhaltern.
	 * @param array  $values Rohe Werte aus values().
	 * @return string
	 */
	public static function replace( $text, $values ) {
		return (string) preg_replace_callback(
			self::PATTERN,
			static function ( $m ) use ( $values ) {
				$name = self::normalize( $m[1] );
				if ( ! array_key_exists( $name, $values ) ) {
					return $m[0];
				}
				$value = (string) $values[ $name ];
				if ( in_array( $name, self::$url_keys, true ) ) {
					return esc_url( $value );
				}
				if ( 'antworten' === $name || 'nachricht' === $name ) {
					return self::line_breaks( $value );
				}
				return esc_html( $value );
			},
			(string) $text
		);
	}

	/**
	 * Setzt Werte in reinen Text ein, etwa in den Betreff. Ohne HTML, ohne Zeilenumbrueche.
	 *
	 * @param string $text   Text mit Platzhaltern.
	 * @param array  $values Rohe Werte aus values().
	 * @return string
	 */
	public static function replace_plain( $text, $values ) {
		$text = (string) preg_replace_callback(
			self::PATTERN,
			static function ( $m ) use ( $values ) {
				$name = self::normalize( $m[1] );
				return array_key_exists( $name, $values ) ? (string) $values[ $name ] : $m[0];
			},
			(string) $text
		);
		$text = wp_strip_all_tags( $text );
		$text = preg_replace( '/[\r\n\t]+/', ' ', $text );

		return trim( (string) preg_replace( '/ {2,}/', ' ', $text ) );
	}

	/**
	 * Maskiert das Plugin die Textwerte, bevor sie als params an Brevo gehen?
	 *
	 * Ab Werk nein. Brevo maskiert {{ params.X }} selbst (Test BP-59 am 05.12.2026: "<b>x</b>" kam als
	 * Text an, ein vorab maskiertes "&amp;" wurde doppelt maskiert und stand sichtbar in der Mail).
	 * Wer in einer Vorlage den Brevo-Filter "safe" benutzt, schaltet die Maskierung von Brevo dort ab
	 * und kann sie hier einschalten: Konstante FFBOOKING_BREVO_ESCAPE auf true (fines-finest-booking.php
	 * oder wp-config.php) oder der Filter ffbooking_brevo_escape_params.
	 * Links laufen unabhaengig davon immer ueber brevo_link().
	 *
	 * @return bool
	 */
	public static function brevo_escape() {
		$on = defined( 'FFBOOKING_BREVO_ESCAPE' ) && FFBOOKING_BREVO_ESCAPE;

		/**
		 * Ob die Werte fuer Brevo-Vorlagen maskiert werden.
		 *
		 * @param bool $on Standard nach der Konstante FFBOOKING_BREVO_ESCAPE.
		 */
		return (bool) apply_filters( 'ffbooking_brevo_escape_params', $on );
	}

	/**
	 * Link fuer eine Brevo-Vorlage: nur http und https, sonst leer. Der Rest bleibt, wie er ist.
	 *
	 * esc_url() macht aus "&" ein "&#038;", esc_url() und esc_url_raw() entfernen beide kodierte Umbrueche
	 * (%0A). Die Kalender-Links brauchen beides unveraendert. Zeichen, die aus einem href ausbrechen koennten
	 * (Anfuehrungszeichen, spitze Klammern, Leerraum, Steuerzeichen), werden prozentkodiert.
	 *
	 * @param string $url Adresse.
	 * @return string
	 */
	public static function brevo_link( $url ) {
		$url = trim( (string) $url );
		if ( ! preg_match( '#^https?://#i', $url ) ) {
			return '';
		}

		return (string) preg_replace_callback(
			'/[\x00-\x20\x7f"\'<>`]/',
			static function ( $m ) {
				return rawurlencode( $m[0] );
			},
			$url
		);
	}

	/**
	 * Werte fuer eine Brevo-Vorlage: params.VORNAME usw.
	 *
	 * Links laufen immer ueber brevo_link(). Textwerte gehen roh raus, Brevo maskiert sie selbst.
	 * Nur mit brevo_escape() maskiert das Plugin sie zusaetzlich mit esc_html().
	 *
	 * @param array $values Rohe Werte aus values().
	 * @return array GROSSER_NAME => Wert.
	 */
	public static function brevo_params( $values ) {
		$escape = self::brevo_escape();
		$params = array();
		foreach ( (array) $values as $key => $value ) {
			$key   = (string) $key;
			$value = (string) $value;
			if ( 'buchungsseite' === $key || '_link' === substr( $key, -5 ) ) {
				$value = self::brevo_link( $value );
			} elseif ( $escape ) {
				$value = esc_html( $value );
			}
			$params[ strtoupper( $key ) ] = $value;
		}

		return $params;
	}

	/**
	 * Platzhalter im Text, die diese Mail nicht kennt. Fuer die rote Markierung in der Vorschau.
	 *
	 * @param string $text     Text.
	 * @param string $mail_key Mail-Schluessel.
	 * @return string[] Namen ohne Klammern, ohne Doppelte.
	 */
	public static function unknown( $text, $mail_key ) {
		if ( ! preg_match_all( self::PATTERN, (string) $text, $m ) ) {
			return array();
		}

		return array_values( array_unique( array_diff( array_map( array( __CLASS__, 'normalize' ), $m[1] ), self::names( $mail_key ) ) ) );
	}

	/**
	 * Vorname: das erste Wort des Namens, das kein Titel ist.
	 *
	 * "Dr. Anna Schmidt" ergibt Anna, "Prof. Dr. med. Jo Weber" ergibt Jo. Bei "Schmidt, Anna" zaehlt der
	 * Teil nach dem Komma. Satzzeichen am Ende fallen weg. Bleibt nichts uebrig (etwa "Dr."), kommt der
	 * ganze Name zurueck, damit die Anrede nie leer ist. Steht neben Anrede oder Titel nur ein einziges Wort
	 * ("Herr Müller", "Frau Dr. Meier"), ist es meist der Nachname: Dann kommt ebenfalls der ganze Name
	 * zurueck, die Anrede lautet "Hallo Herr Müller" statt "Hallo Müller". Woerter ohne Buchstaben (Emojis,
	 * Zeichen) zaehlen nicht.
	 *
	 * @param string $name Name.
	 * @return string
	 */
	public static function first_name( $name ) {
		$full = trim( (string) $name );
		$rest = $full;

		if ( self::has_title( $full ) && 1 === count( self::name_words( $full ) ) ) {
			return $full;
		}

		// "Nachname, Vorname": der Teil nach dem ersten Komma, wenn davor ein Nachname steht
		// ("Mueller, Anna", "von Meier, Anna"). Titel und Kuerzel
		// zaehlen nicht mit: Bei "Anna Schmidt, M.A." und "Schmidt, M.A." folgt nach dem Komma kein Vorname.
		$comma = strpos( $rest, ',' );
		if ( false !== $comma ) {
			$after  = count( self::name_words( substr( $rest, $comma + 1 ) ) );
			$before = self::name_words( substr( $rest, 0, $comma ) );
			// Vor dem Komma muss ein Nachname stehen: ein Wort, davor hoechstens Namenszusaetze wie "von".
			// Sonst wuerde aus "Anna Schmidt, Berlin" die Anrede "Hallo Berlin".
			$surname = count( $before ) >= 1;
			foreach ( array_slice( $before, 0, -1 ) as $word ) {
				if ( ! in_array( strtolower( $word ), array( 'von', 'van', 'de', 'der', 'den', 'zu', 'zur', 'vom', 'la', 'le', 'di', 'da', 'del', 'ten', 'ter' ), true ) ) {
					$surname = false;
				}
			}
			if ( $after >= 1 && $surname ) {
				$rest = substr( $rest, $comma + 1 );
			}
		}

		$parts = preg_split( '/\s+/u', trim( $rest ), -1, PREG_SPLIT_NO_EMPTY );
		// Bei ungueltigem UTF-8 liefert preg_split false: dann den Namen lassen, wie er ist.
		if ( ! is_array( $parts ) ) {
			return $full;
		}
		foreach ( (array) $parts as $part ) {
			// Titel, Zusaetze in Klammern wie "(FH)" und Woerter ohne Buchstaben ueberspringen.
			if ( self::is_title( $part ) || '(' === $part[0] || 1 !== preg_match( '/\p{L}/u', $part ) ) {
				continue;
			}
			$part = rtrim( $part, ',;:.!?' );
			if ( '' !== $part ) {
				return $part;
			}
		}

		return $full;
	}

	/**
	 * Woerter eines Namens oder Namensteils, die Vor- oder Nachname sein koennen: mit Buchstaben, kein Titel,
	 * kein Zusatz in Klammern und kein Kuerzel mit Punkten wie "M.A." oder "B.Sc.".
	 *
	 * @param string $text Name oder Teil davon.
	 * @return string[]
	 */
	protected static function name_words( $text ) {
		$words = array();
		foreach ( ( preg_split( '/[\s,]+/u', (string) $text, -1, PREG_SPLIT_NO_EMPTY ) ?: array() ) as $word ) {
			if ( self::is_title( $word ) || '(' === $word[0] || 1 !== preg_match( '/\p{L}/u', $word ) ) {
				continue;
			}
			// Kuerzel: ein Punkt mitten im Wort ("M.A.", "M.Sc") oder ein einzelner Buchstabe mit Punkt ("A.").
			if ( 1 === preg_match( '/^\p{L}\.$|\.\p{L}/u', $word ) ) {
				continue;
			}
			$words[] = $word;
		}

		return $words;
	}

	/**
	 * Enthaelt der Name eine Anrede oder einen Titel?
	 *
	 * @param string $text Name.
	 * @return bool
	 */
	protected static function has_title( $text ) {
		foreach ( ( preg_split( '/[\s,]+/u', (string) $text, -1, PREG_SPLIT_NO_EMPTY ) ?: array() ) as $word ) {
			if ( self::is_title( $word ) ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Ist das Wort ein Titel oder eine Anrede vor dem Namen?
	 *
	 * Erkannt werden die gaengigen deutschen und englischen Formen mit und ohne Punkt, auch verbunden
	 * ("Dipl.-Ing.", "Dr.-Ing.") und Fachzusaetze nach dem Doktor ("med.", "rer.", "nat.", "h.c.").
	 *
	 * @param string $word Wort ohne Leerzeichen.
	 * @return bool
	 */
	public static function is_title( $word ) {
		$word = function_exists( 'mb_strtolower' ) ? mb_strtolower( (string) $word, 'UTF-8' ) : strtolower( (string) $word );
		$word = trim( $word, ',;:' );
		if ( '' === $word ) {
			return false;
		}

		// Mit Punkt geschrieben ist auch die Kurzform eindeutig ein Titel: "Dr.", "Prof.", "Dipl.-Ing.", "med.".
		$with_dot = array( 'dr', 'prof', 'dipl', 'mag', 'ing', 'med', 'dent', 'vet', 'rer', 'nat', 'phil', 'jur', 'iur', 'pol', 'oec', 'theol', 'habil', 'h.c', 'hc', 'e.h', 'univ', 'pd', 'priv', 'doz', 'lic', 'bakk', 'kfm', 'kffr', 'päd', 'paed', 'psych', 'inf', 'biol', 'chem', 'phys', 'math', 'wirt', 'wirtsch', 'soz', 'betriebsw', 'verw', 'fh', 'mr', 'mrs', 'ms', 'mx', 'herr', 'frau' );
		// Ohne Punkt nur, was kein Vorname sein kann.
		$without_dot = array( 'dr', 'prof', 'professor', 'professorin', 'doktor', 'herr', 'frau', 'mr', 'mrs', 'ms', 'mx', 'dipl', 'mag', 'pd' );

		// "Dipl.-Ing." und "Dr.-Ing.": jeder Teil muss fuer sich ein Titel sein.
		$pieces = preg_split( '/-/', $word, -1, PREG_SPLIT_NO_EMPTY );
		if ( ! $pieces ) {
			return false;
		}
		foreach ( $pieces as $piece ) {
			$dotted = '.' === substr( $piece, -1 );
			$bare   = rtrim( $piece, '.' );
			if ( '' === $bare ) {
				return false;
			}
			if ( ! in_array( $bare, $dotted ? $with_dot : $without_dot, true ) ) {
				return false;
			}
		}

		return true;
	}

	/**
	 * Uhrzeit, mit Ende, wenn die Website Endzeiten zeigt.
	 *
	 * @param string $start Start (UTC).
	 * @param string $end   Ende (UTC), darf leer sein.
	 * @return string
	 */
	public static function time_range( $start, $end ) {
		$out = FFBooking_Mailer::time_only( $start );
		if ( '' !== $end && ffbooking_get_setting( 'show_end_time', 0 ) ) {
			$out .= '–' . FFBooking_Mailer::time_only( $end );
		}

		return $out;
	}

	/**
	 * {wann}: heute um 10:00, morgen um 10:00 oder am Dienstag, 3. Maerz, um 10:00.
	 *
	 * @param string   $start Start (UTC).
	 * @param int|null $now   Jetzt als Zeitstempel, nur fuer Tests.
	 * @return string
	 */
	public static function when( $start, $now = null ) {
		$time = FFBooking_Mailer::time_only( $start );
		$day  = FFBooking_Mailer::relative_day( $start, $now );

		if ( 'today' === $day ) {
			/* translators: %s: time of day */
			return sprintf( __( 'today at %s', 'fines-finest-booking' ), $time );
		}
		if ( 'tomorrow' === $day ) {
			/* translators: %s: time of day */
			return sprintf( __( 'tomorrow at %s', 'fines-finest-booking' ), $time );
		}

		/* translators: PHP date format for weekday, month and day without year, e.g. "Tuesday, March 3". See https://www.php.net/manual/datetime.format.php */
		$date = wp_date( __( 'l, F j', 'fines-finest-booking' ), strtotime( $start . ' UTC' ), ffbooking_timezone() );

		/* translators: 1: weekday, month and day, 2: time of day */
		return sprintf( __( 'on %1$s, at %2$s', 'fines-finest-booking' ), $date, $time );
	}

	/**
	 * Dauer in Minuten als Text.
	 *
	 * @param array  $event Termintyp.
	 * @param string $start Start (UTC).
	 * @param string $end   Ende (UTC).
	 * @return string
	 */
	protected static function duration( $event, $start, $end ) {
		$minutes = isset( $event['duration'] ) ? (int) $event['duration'] : 0;
		if ( $minutes <= 0 && '' !== $start && '' !== $end ) {
			$minutes = (int) round( ( strtotime( $end . ' UTC' ) - strtotime( $start . ' UTC' ) ) / 60 );
		}
		if ( $minutes <= 0 ) {
			return '';
		}

		/* translators: %d: duration in minutes */
		return sprintf( _n( '%d minute', '%d minutes', $minutes, 'fines-finest-booking' ), $minutes );
	}

	/**
	 * Ort: Google Meet, Telefon oder die Ortsangabe des Termintyps.
	 *
	 * @param array $booking Buchung.
	 * @param array $event   Termintyp.
	 * @return string
	 */
	protected static function location( $booking, $event ) {
		if ( ! empty( $booking['meet_url'] ) ) {
			return 'Google Meet';
		}
		if ( isset( $event['location'] ) && 'phone' === $event['location'] ) {
			return __( 'Phone', 'fines-finest-booking' );
		}

		return isset( $event['location_note'] ) ? (string) $event['location_note'] : '';
	}

	/**
	 * Seite zum neu Buchen.
	 *
	 * @return string
	 */
	protected static function booking_page() {
		$page = (string) ffbooking_get_setting( 'booking_page_url', '' );

		return '' !== $page ? $page : home_url( '/' );
	}

	/**
	 * Alter Termin als Text, bei Wechsel des Termintyps mit dessen Titel.
	 *
	 * @param array      $old       Buchung vor dem Verschieben.
	 * @param array|null $old_event Deren Termintyp.
	 * @param array      $event     Neuer Termintyp.
	 * @return string
	 */
	public static function old_appointment( $old, $old_event, $event ) {
		$when = FFBooking_Mailer::date_only( (string) $old['start_utc'] ) . ', ' . self::time_range( (string) $old['start_utc'], isset( $old['end_utc'] ) ? (string) $old['end_utc'] : '' );

		$old_type = isset( $old['event_type_id'] ) ? (int) $old['event_type_id'] : 0;
		$new_type = isset( $event['id'] ) ? (int) $event['id'] : 0;
		if ( $old_type && $new_type && $old_type !== $new_type ) {
			if ( ! is_array( $old_event ) ) {
				$old_event = FFBooking_Event_Types::get( $old_type );
			}
			if ( is_array( $old_event ) && ! empty( $old_event['title'] ) ) {
				return $old_event['title'] . ', ' . $when;
			}
		}

		return $when;
	}

	/**
	 * Antworten der Zusatzfragen als Text, eine Zeile je Frage. Ohne die interne Notiz.
	 *
	 * @param array|string $answers Feld oder JSON aus der Datenbank.
	 * @return string
	 */
	public static function answers_text( $answers ) {
		if ( is_string( $answers ) ) {
			$answers = json_decode( $answers, true );
		}
		$lines = array();
		foreach ( (array) $answers as $label => $value ) {
			$value = trim( (string) $value );
			if ( '' !== $value && ! FFBooking_Manual_Admin::is_note( $label ) ) {
				$lines[] = $label . ': ' . $value;
			}
		}

		return implode( "\n", $lines );
	}
}
