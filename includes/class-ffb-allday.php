<?php
/**
 * Ganztaegige Eintraege einzeln entscheiden.
 *
 * Google meldet ueber freeBusy nur "belegt", ohne zu sagen, ob ein Eintrag ganztaegig ist.
 * Ein Geburtstag im privaten Kalender sperrt dann den ganzen Tag. Ist die Einstellung an,
 * liest das Plugin die Eintraege einzeln: Eintraege mit Uhrzeit sperren wie bisher,
 * ganztaegige nach einer Regel (Serie sperrt nicht, einmalig sperrt) oder nach der
 * Entscheidung im Reiter "Ganztaegige Eintraege". Google selbst bleibt unveraendert.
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
	 * Gespeichert wird nur, was von der Regel abweicht. Keine Titel, nur Kennungen.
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
	 * Ist die Einstellung an?
	 *
	 * @return bool
	 */
	public static function enabled() {
		return (bool) (int) ffbooking_get_setting( 'allday_smart', 0 );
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
	 * Regel ab Werk: Serien (Geburtstage, Jahrestage) sperren nicht, einmalige Eintraege (Urlaub) schon.
	 *
	 * @param array $event Eintrag.
	 * @return bool Sperrt der Eintrag?
	 */
	public static function default_blocks( $event ) {
		return ! self::is_recurring( $event );
	}

	/**
	 * Sperrt dieser ganztaegige Eintrag? Erst die Entscheidung, sonst die Regel.
	 *
	 * @param string $calendar_id Kalender.
	 * @param array  $event       Eintrag.
	 * @param array  $choices     Entscheidungen.
	 * @return bool
	 */
	public static function blocks( $calendar_id, $event, $choices ) {
		$key = self::key( $calendar_id, $event );
		if ( isset( $choices[ $key ] ) ) {
			return 'block' === $choices[ $key ];
		}

		return self::default_blocks( $event );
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
	 * @return array Liste aus [start_ts, end_ts].
	 */
	public static function busy_from_events( $calendar_id, $items, $choices, $tz ) {
		$busy = array();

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
				if ( ! self::blocks( $calendar_id, $event, $choices ) ) {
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
				'default'     => self::default_blocks( $event ),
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
	 * Sperrt ein Eintrag aus der Liste, mit Entscheidung?
	 *
	 * @param array $entry   Eintrag aus entries_from_items().
	 * @param array $choices Entscheidungen.
	 * @return bool
	 */
	public static function entry_blocks( $entry, $choices ) {
		if ( ! empty( $entry['transparent'] ) ) {
			return false;
		}
		if ( isset( $choices[ $entry['key'] ] ) ) {
			return 'block' === $choices[ $entry['key'] ];
		}

		return ! empty( $entry['default'] );
	}

	/**
	 * Filtert nach Titel und nach "sperrt" oder "sperrt nicht".
	 *
	 * @param array  $entries Eintraege.
	 * @param string $search  Suchtext, Gross- und Kleinschreibung egal.
	 * @param string $filter  all, block oder free.
	 * @param array  $choices Entscheidungen.
	 * @return array
	 */
	public static function filter_entries( $entries, $search, $filter, $choices ) {
		$search = trim( (string) $search );
		$out    = array();

		foreach ( (array) $entries as $entry ) {
			if ( '' !== $search && false === ( function_exists( 'mb_stripos' ) ? mb_stripos( $entry['title'], $search ) : stripos( $entry['title'], $search ) ) ) {
				continue;
			}
			$sperrt = self::entry_blocks( $entry, $choices );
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
	 * Neue Entscheidungen aus dem Formular uebernehmen.
	 *
	 * Gespeichert wird nur, was von der Regel abweicht. Wer zur Regel zurueckstellt, loescht den Eintrag.
	 *
	 * @param array $choices  Bisherige Entscheidungen.
	 * @param array $posted   Schluessel => block oder free, nur die Zeilen der Seite.
	 * @param array $defaults Schluessel => Regel (true = sperrt).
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
