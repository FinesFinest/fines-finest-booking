<?php
/**
 * Ganztaegige Eintraege einzeln entscheiden.
 *
 * Google meldet ueber freeBusy nur "belegt", ohne zu sagen, ob ein Eintrag ganztaegig ist.
 * Ein Geburtstag im privaten Kalender verhindert dann Buchungen am ganzen Tag. Zwei Haken
 * (Grundeinstellung) legen fest, ob wiederkehrende und einmalige ganztaegige Eintraege
 * Buchungen verhindern, ab Werk beide an. Weicht etwas davon ab (Haken aus oder einzelner
 * Eintrag umgestellt), liest das Plugin die Eintraege einzeln. Eintraege mit Uhrzeit
 * verhindern Buchungen wie bisher. Google selbst bleibt unveraendert.
 *
 * @package FinesFinestBooking
 */

defined( 'ABSPATH' ) || exit;

/**
 * Ganztaegige Eintraege.
 */
class FFBooking_Allday {

	/**
	 * Option mit den Entscheidungen: Schluessel "Kalender|Eintrag" => block oder free.
	 * Gespeichert wird nur, was von der Grundeinstellung abweicht. Keine Titel, nur Kennungen.
	 */
	const CHOICES_OPTION = 'ffbooking_allday_choices';

	/**
	 * Transient mit der Liste fuer den Reiter (Titel, Daten), kurz zwischengespeichert.
	 */
	const LIST_CACHE = 'ffbooking_allday_list';

	/**
	 * Erlaubte Zahlen fuer Eintraege pro Seite.
	 */
	const PER_PAGE = array( 10, 20, 50 );

	/**
	 * Grundeinstellung: Verhindern wiederkehrende und einmalige ganztaegige Eintraege Buchungen?
	 *
	 * Ab Werk beide ja, wie vor 1.8.0. Wer in 1.8.0 den Schalter "einzeln entscheiden" an hatte
	 * (allday_smart), bekommt wiederkehrende Eintraege als "verhindern nicht".
	 *
	 * @return array Schluessel recurring und single, jeweils bool.
	 */
	public static function rules() {
		$raw = get_option( 'ffbooking_settings', array() );
		$raw = is_array( $raw ) ? $raw : array();

		if ( isset( $raw['allday_recurring_block'] ) ) {
			$serie = (bool) (int) $raw['allday_recurring_block'];
		} else {
			$serie = empty( $raw['allday_smart'] );
		}
		$einmal = isset( $raw['allday_single_block'] ) ? (bool) (int) $raw['allday_single_block'] : true;

		return array(
			'recurring' => $serie,
			'single'    => $einmal,
		);
	}

	/**
	 * Muss das Plugin Eintraege einzeln lesen? Nur wenn etwas vom Verhalten ab Werk abweicht.
	 *
	 * @return bool
	 */
	public static function enabled() {
		$rules = self::rules();

		return ! $rules['recurring'] || ! $rules['single'] || (bool) self::choices();
	}

	/**
	 * Gespeicherte Entscheidungen.
	 *
	 * @return array
	 */
	public static function choices() {
		$choices = get_option( self::CHOICES_OPTION, array() );

		return is_array( $choices ) ? $choices : array();
	}

	/**
	 * Ist der Eintrag ganztaegig? Google setzt dann start.date statt start.dateTime.
	 *
	 * @param array $event Eintrag aus der Google-API.
	 * @return bool
	 */
	public static function is_allday( $event ) {
		return isset( $event['start']['date'] ) && ! isset( $event['start']['dateTime'] );
	}

	/**
	 * Gehoert der Eintrag zu einer Serie?
	 *
	 * Einzelne Termine einer Serie tragen recurringEventId, die Serie selbst recurrence.
	 *
	 * @param array $event Eintrag.
	 * @return bool
	 */
	public static function is_recurring( $event ) {
		return ! empty( $event['recurringEventId'] ) || ! empty( $event['recurrence'] );
	}

	/**
	 * Schluessel fuer die Entscheidung. Bei Serien die Serie, damit sie fuer alle Wiederholungen gilt.
	 *
	 * @param string $calendar_id Kalender.
	 * @param array  $event       Eintrag.
	 * @return string
	 */
	public static function key( $calendar_id, $event ) {
		$id = ! empty( $event['recurringEventId'] ) ? $event['recurringEventId'] : ( isset( $event['id'] ) ? $event['id'] : '' );

		return (string) $calendar_id . '|' . (string) $id;
	}

	/**
	 * Grundeinstellung fuer diesen Eintrag.
	 *
	 * @param array      $event Eintrag.
	 * @param array|null $rules Grundeinstellung, sonst aus den Einstellungen.
	 * @return bool Verhindert der Eintrag Buchungen?
	 */
	public static function default_blocks( $event, $rules = null ) {
		$rules = null === $rules ? self::rules() : $rules;

		return self::is_recurring( $event ) ? ! empty( $rules['recurring'] ) : ! empty( $rules['single'] );
	}

	/**
	 * Sperrt dieser ganztaegige Eintrag? Erst die Entscheidung, sonst die Regel.
	 *
	 * @param string $calendar_id Kalender.
	 * @param array  $event       Eintrag.
	 * @param array  $choices     Entscheidungen.
	 * @param array  $rules       Grundeinstellung.
	 * @return bool
	 */
	public static function blocks( $calendar_id, $event, $choices, $rules = null ) {
		$key = self::key( $calendar_id, $event );
		if ( isset( $choices[ $key ] ) ) {
			return 'block' === $choices[ $key ];
		}

		return self::default_blocks( $event, $rules );
	}

	/**
	 * Hat die Person, der der Kalender gehoert, abgesagt? Dann sperrt der Eintrag nicht, wie bei freeBusy.
	 *
	 * @param array $event Eintrag.
	 * @return bool
	 */
	public static function declined( $event ) {
		foreach ( (array) ( $event['attendees'] ?? array() ) as $teilnehmer ) {
			if ( ! empty( $teilnehmer['self'] ) && isset( $teilnehmer['responseStatus'] ) && 'declined' === $teilnehmer['responseStatus'] ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Belegte Zeiten aus einzelnen Eintraegen.
	 *
	 * @param string       $calendar_id Kalender.
	 * @param array        $items       Eintraege aus events.list (singleEvents=true).
	 * @param array        $choices     Entscheidungen.
	 * @param DateTimeZone $tz          Zeitzone fuer ganztaegige Eintraege.
	 * @param array|null   $rules       Grundeinstellung, sonst aus den Einstellungen.
	 * @return array Liste aus [start_ts, end_ts].
	 */
	public static function busy_from_events( $calendar_id, $items, $choices, $tz, $rules = null ) {
		$rules = null === $rules ? self::rules() : $rules;
		$busy  = array();

		foreach ( (array) $items as $event ) {
			if ( ! is_array( $event ) ) {
				continue;
			}
			if ( isset( $event['status'] ) && 'cancelled' === $event['status'] ) {
				continue;
			}
			// In Google als "verfuegbar" markiert: sperrt nie, wie bei freeBusy.
			if ( isset( $event['transparency'] ) && 'transparent' === $event['transparency'] ) {
				continue;
			}
			if ( self::declined( $event ) ) {
				continue;
			}

			if ( self::is_allday( $event ) ) {
				if ( ! self::blocks( $calendar_id, $event, $choices, $rules ) ) {
					continue;
				}
				$ende = isset( $event['end']['date'] ) ? $event['end']['date'] : $event['start']['date'];
				try {
					$start = new DateTimeImmutable( $event['start']['date'] . ' 00:00:00', $tz );
					$end   = new DateTimeImmutable( $ende . ' 00:00:00', $tz );
				} catch ( Exception $e ) {
					continue;
				}
				if ( $end <= $start ) {
					$end = $start->modify( '+1 day' );
				}
				$busy[] = array( $start->getTimestamp(), $end->getTimestamp() );
				continue;
			}

			$start = isset( $event['start']['dateTime'] ) ? strtotime( $event['start']['dateTime'] ) : false;
			$end   = isset( $event['end']['dateTime'] ) ? strtotime( $event['end']['dateTime'] ) : false;
			if ( $start && $end && $end > $start ) {
				$busy[] = array( $start, $end );
			}
		}

		return $busy;
	}

	/**
	 * Wiederholung lesbar, aus der RRULE der Serie.
	 *
	 * @param array $recurrence Zeilen aus event.recurrence.
	 * @return string Leer, wenn keine Serie.
	 */
	public static function rule_label( $recurrence ) {
		$freq = '';
		foreach ( (array) $recurrence as $zeile ) {
			if ( preg_match( '/^RRULE:.*FREQ=([A-Z]+)/', (string) $zeile, $m ) ) {
				$freq = $m[1];
				break;
			}
		}

		switch ( $freq ) {
			case 'YEARLY':
				return __( 'every year', 'fines-finest-booking' );
			case 'MONTHLY':
				return __( 'every month', 'fines-finest-booking' );
			case 'WEEKLY':
				return __( 'every week', 'fines-finest-booking' );
			case 'DAILY':
				return __( 'every day', 'fines-finest-booking' );
			case '':
				return empty( $recurrence ) ? '' : __( 'repeats', 'fines-finest-booking' );
			default:
				return __( 'repeats', 'fines-finest-booking' );
		}
	}

	/**
	 * Eintraege fuer den Reiter aus einer Antwort von events.list (singleEvents=false).
	 *
	 * @param string $calendar_id Kalender.
	 * @param string $name        Name des Kalenders.
	 * @param array  $items       Eintraege.
	 * @param string $today       Heute als Y-m-d, fuer das naechste Datum einer jaehrlichen Serie.
	 * @return array
	 */
	public static function entries_from_items( $calendar_id, $name, $items, $today = '' ) {
		$entries = array();
		$today   = '' !== $today ? $today : wp_date( 'Y-m-d' );

		foreach ( (array) $items as $event ) {
			if ( ! is_array( $event ) || ! self::is_allday( $event ) ) {
				continue;
			}
			if ( isset( $event['status'] ) && 'cancelled' === $event['status'] ) {
				continue;
			}
			// Ausnahmen einzelner Wiederholungen gehoeren zur Serie, die schon in der Liste steht.
			if ( ! empty( $event['recurringEventId'] ) ) {
				continue;
			}

			$ende = isset( $event['end']['date'] ) ? $event['end']['date'] : $event['start']['date'];
			$tage = max( 1, (int) round( ( strtotime( $ende ) - strtotime( $event['start']['date'] ) ) / DAY_IN_SECONDS ) );

			// Jaehrliche Serien (Geburtstage) beginnen oft vor Jahrzehnten. Gezeigt und sortiert wird das naechste Datum.
			$naechstes = (string) $event['start']['date'];
			if ( self::is_recurring( $event ) && preg_match( '/FREQ=YEARLY/', implode( ' ', (array) ( $event['recurrence'] ?? array() ) ) ) ) {
				$naechstes = self::next_yearly( $naechstes, $today );
			}

			$entries[] = array(
				'key'         => self::key( $calendar_id, $event ),
				'next'        => $naechstes,
				'calendar'    => (string) $calendar_id,
				'calendar_nm' => (string) $name,
				'title'       => isset( $event['summary'] ) && '' !== trim( (string) $event['summary'] ) ? (string) $event['summary'] : __( '(no title)', 'fines-finest-booking' ),
				'start'       => (string) $event['start']['date'],
				'days'        => $tage,
				'recurring'   => self::is_recurring( $event ),
				'rule'        => self::rule_label( $event['recurrence'] ?? array() ),
				'transparent' => isset( $event['transparency'] ) && 'transparent' === $event['transparency'],
			);
		}

		return $entries;
	}

	/**
	 * Naechstes Datum einer jaehrlichen Serie ab heute.
	 *
	 * @param string $first Erstes Datum (Y-m-d).
	 * @param string $today Heute (Y-m-d).
	 * @return string
	 */
	public static function next_yearly( $first, $today ) {
		if ( $first >= $today ) {
			return $first;
		}
		$md   = substr( $first, 5 );
		$jahr = (int) substr( $today, 0, 4 );
		if ( '02-29' === $md ) {
			$md = '02-28'; // Am 29. Februar geborene feiern in Nicht-Schaltjahren meist am 28.
		}
		$kandidat = $jahr . '-' . $md;

		return $kandidat >= $today ? $kandidat : ( $jahr + 1 ) . '-' . $md;
	}

	/**
	 * Grundeinstellung fuer einen Eintrag aus der Liste.
	 *
	 * @param array      $entry Eintrag aus entries_from_items().
	 * @param array|null $rules Grundeinstellung.
	 * @return bool
	 */
	public static function entry_default( $entry, $rules = null ) {
		$rules = null === $rules ? self::rules() : $rules;

		return ! empty( $entry['recurring'] ) ? ! empty( $rules['recurring'] ) : ! empty( $rules['single'] );
	}

	/**
	 * Verhindert ein Eintrag aus der Liste Buchungen, mit Entscheidung?
	 *
	 * @param array      $entry   Eintrag aus entries_from_items().
	 * @param array      $choices Entscheidungen.
	 * @param array|null $rules   Grundeinstellung.
	 * @return bool
	 */
	public static function entry_blocks( $entry, $choices, $rules = null ) {
		if ( ! empty( $entry['transparent'] ) ) {
			return false;
		}
		if ( isset( $choices[ $entry['key'] ] ) ) {
			return 'block' === $choices[ $entry['key'] ];
		}

		return self::entry_default( $entry, $rules );
	}

	/**
	 * Filtert nach Titel und nach "verhindert Buchungen" ja oder nein.
	 *
	 * @param array  $entries Eintraege.
	 * @param string $search  Suchtext, Gross- und Kleinschreibung egal.
	 * @param string $filter  all, block oder free.
	 * @param array  $choices Entscheidungen.
	 * @param array  $rules   Grundeinstellung.
	 * @return array
	 */
	public static function filter_entries( $entries, $search, $filter, $choices, $rules = null ) {
		$rules  = null === $rules ? self::rules() : $rules;
		$search = trim( (string) $search );
		$out    = array();

		foreach ( (array) $entries as $entry ) {
			if ( '' !== $search && false === ( function_exists( 'mb_stripos' ) ? mb_stripos( $entry['title'], $search ) : stripos( $entry['title'], $search ) ) ) {
				continue;
			}
			$sperrt = self::entry_blocks( $entry, $choices, $rules );
			if ( ( 'block' === $filter && ! $sperrt ) || ( 'free' === $filter && $sperrt ) ) {
				continue;
			}
			$out[] = $entry;
		}

		return $out;
	}

	/**
	 * Eine Seite der Liste.
	 *
	 * @param array $entries  Eintraege.
	 * @param int   $page     Gewuenschte Seite, ab 1.
	 * @param int   $per_page Eintraege pro Seite (10, 20 oder 50).
	 * @return array Schluessel items, total, pages, page, per_page.
	 */
	public static function paginate( $entries, $page, $per_page ) {
		$per_page = in_array( (int) $per_page, self::PER_PAGE, true ) ? (int) $per_page : self::PER_PAGE[1];
		$total    = count( $entries );
		$pages    = max( 1, (int) ceil( $total / $per_page ) );
		$page     = min( max( 1, (int) $page ), $pages );

		return array(
			'items'    => array_slice( array_values( $entries ), ( $page - 1 ) * $per_page, $per_page ),
			'total'    => $total,
			'pages'    => $pages,
			'page'     => $page,
			'per_page' => $per_page,
		);
	}

	/**
	 * Zeilen, die auf der Seite umgeklickt wurden: gesendeter Wert anders als der gezeigte.
	 *
	 * @param array $posted Schluessel => block oder free, wie gesendet.
	 * @param array $shown  Schluessel => block oder free, wie die Seite es gezeigt hat.
	 * @return array Bereinigt, nur die geaenderten Zeilen.
	 */
	public static function changed_rows( $posted, $shown ) {
		$out = array();
		foreach ( (array) $posted as $key => $wert ) {
			$key  = sanitize_text_field( (string) $key );
			$wert = sanitize_key( (string) $wert );
			$vor  = isset( $shown[ $key ] ) ? sanitize_key( (string) $shown[ $key ] ) : '';
			if ( $wert !== $vor ) {
				$out[ $key ] = $wert;
			}
		}

		return $out;
	}

	/**
	 * Neue Entscheidungen aus dem Formular uebernehmen.
	 *
	 * Gespeichert wird nur, was von der Grundeinstellung abweicht. Wer auf sie zurueckstellt, loescht den Eintrag.
	 *
	 * @param array $choices  Bisherige Entscheidungen.
	 * @param array $posted   Schluessel => block oder free, nur die Zeilen der Seite.
	 * @param array $defaults Schluessel => Grundeinstellung (true = verhindert Buchungen).
	 * @return array
	 */
	public static function merge_choices( $choices, $posted, $defaults ) {
		foreach ( (array) $posted as $key => $wert ) {
			$key = (string) $key;
			if ( ! isset( $defaults[ $key ] ) || ! in_array( $wert, array( 'block', 'free' ), true ) ) {
				continue;
			}
			$regel = $defaults[ $key ] ? 'block' : 'free';
			if ( $wert === $regel ) {
				unset( $choices[ $key ] );
			} else {
				$choices[ $key ] = $wert;
			}
		}

		return $choices;
	}

	/**
	 * Einzelne Entscheidungen einer Art auf die Grundeinstellung zuruecksetzen.
	 *
	 * @param array $choices Bisherige Entscheidungen.
	 * @param array $entries Eintraege aus load_entries().
	 * @param array $types   recurring und/oder single.
	 * @return array
	 */
	public static function reset_choices( $choices, $entries, $types ) {
		$types = array_intersect( (array) $types, array( 'recurring', 'single' ) );
		foreach ( (array) $entries as $entry ) {
			$art = ! empty( $entry['recurring'] ) ? 'recurring' : 'single';
			if ( in_array( $art, $types, true ) ) {
				unset( $choices[ $entry['key'] ] );
			}
		}

		return $choices;
	}

	/**
	 * Einzelne Entscheidungen je Art, fuer den Hinweis unter der Grundeinstellung.
	 *
	 * @param array $entries Eintraege aus load_entries().
	 * @param array $choices Entscheidungen.
	 * @return array recurring und single, je Liste aus k (Schluessel), t (Titel), c (block oder free).
	 */
	public static function exceptions_by_type( $entries, $choices ) {
		$out = array(
			'recurring' => array(),
			'single'    => array(),
		);
		foreach ( (array) $entries as $entry ) {
			if ( ! empty( $entry['transparent'] ) || ! isset( $choices[ $entry['key'] ] ) ) {
				continue;
			}
			$art           = ! empty( $entry['recurring'] ) ? 'recurring' : 'single';
			$out[ $art ][] = array(
				'k' => $entry['key'],
				't' => $entry['title'],
				'c' => 'block' === $choices[ $entry['key'] ] ? 'block' : 'free',
			);
		}

		return $out;
	}

	/**
	 * Speichert Grundeinstellung und umgestellte Zeilen. Gemeinsam fuer den Reiter im Backend und die
	 * Einladungsseite (Link 3). Als Entscheidung zaehlt nur, was auf der Seite umgeklickt wurde.
	 *
	 * @param bool  $serie  Wiederkehrende Eintraege verhindern Buchungen.
	 * @param bool  $einmal Einmalige Eintraege verhindern Buchungen.
	 * @param array $posted Gewaehlte Werte je Schluessel.
	 * @param array $shown  Werte, die die Seite gezeigt hat.
	 * @param array $reset  Arten, deren Einzelentscheidungen zurueckgesetzt werden.
	 * @param bool  $invite Kommt von der Einladungsseite (schreibt die Grundeinstellung ueber FFBooking_Invites).
	 */
	public static function save_input( $serie, $einmal, $posted, $shown, $reset, $invite = false ) {
		$werte = array(
			'allday_recurring_block' => $serie ? 1 : 0,
			'allday_single_block'    => $einmal ? 1 : 0,
		);
		if ( $invite ) {
			FFBooking_Invites::write_settings( 'allday', $werte );
		} else {
			$settings = get_option( 'ffbooking_settings', array() );
			$settings = is_array( $settings ) ? $settings : array();
			$settings = array_merge( $settings, $werte );
			unset( $settings['allday_smart'] );
			update_option( 'ffbooking_settings', $settings, false );
		}

		$geaendert = self::changed_rows( is_array( $posted ) ? $posted : array(), is_array( $shown ) ? $shown : array() );
		if ( $geaendert || $reset ) {
			$rules    = self::rules();
			$liste    = self::load_entries();
			$choices  = self::reset_choices( self::choices(), $liste['entries'], (array) $reset );
			$defaults = array();
			foreach ( $liste['entries'] as $entry ) {
				$defaults[ $entry['key'] ] = self::entry_default( $entry, $rules );
			}
			update_option( self::CHOICES_OPTION, self::merge_choices( $choices, $geaendert, $defaults ), false );
		}

		// Belegte Zeiten neu holen.
		update_option( 'ffbooking_busy_cache_version', (int) get_option( 'ffbooking_busy_cache_version', 1 ) + 1, false );
	}

	/**
	 * Alle ganztaegigen Eintraege ab heute aus den Kalendern, die das Plugin pruefen soll.
	 *
	 * @param bool $force Zwischenspeicher uebergehen.
	 * @return array Schluessel entries (Liste) und unreadable (Namen der Kalender ohne Einblick in Einzelheiten).
	 */
	public static function load_entries( $force = false ) {
		if ( ! $force ) {
			$cached = get_transient( self::LIST_CACHE );
			if ( is_array( $cached ) && isset( $cached['entries'] ) ) {
				return $cached;
			}
		}

		$kalender   = FFBooking_Google::get_calendars();
		$entries    = array();
		$unreadable = array();
		$fehler     = array();

		foreach ( FFBooking_Google::checked_calendar_ids() as $id ) {
			$name = ( is_array( $kalender ) && isset( $kalender[ $id ] ) ) ? $kalender[ $id ]['name'] : ( 'primary' === $id ? __( 'Primary calendar', 'fines-finest-booking' ) : $id );
			if ( ! FFBooking_Google::can_read_details( $id ) ) {
				$unreadable[] = $name;
				continue;
			}

			$items = FFBooking_Google::list_events(
				$id,
				array(
					'singleEvents' => 'false',
					'timeMin'      => gmdate( 'Y-m-d\TH:i:s\Z', time() - DAY_IN_SECONDS ),
				)
			);
			if ( is_wp_error( $items ) ) {
				$fehler[] = $name . ': ' . $items->get_error_message();
				continue;
			}

			$entries = array_merge( $entries, self::entries_from_items( $id, $name, $items ) );
		}

		usort(
			$entries,
			function ( $a, $b ) {
				return strcmp( $a['next'] . $a['title'], $b['next'] . $b['title'] );
			}
		);

		$result = array(
			'entries'    => $entries,
			'unreadable' => $unreadable,
			'errors'     => $fehler,
			'loaded'     => time(),
		);

		set_transient( self::LIST_CACHE, $result, 10 * MINUTE_IN_SECONDS );

		return $result;
	}
}
