<?php
/**
 * Termintypen: lesen, speichern, loeschen.
 *
 * @package FinesFinestBooking
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Datenzugriff fuer Termintypen.
 */
class FFBooking_Event_Types {

	/**
	 * Option mit den frueheren Slugs: alter Slug => ID des Termintyps. Kein Schema, damit die
	 * Tabelle unveraendert bleibt.
	 */
	const ALIAS_OPTION = 'ffbooking_slug_aliases';

	/**
	 * Frist einer Anfrage in Stunden, ab Werk und hoechstens (30 Tage).
	 */
	const DEFAULT_HOLD_HOURS = 72;
	const MAX_HOLD_HOURS     = 720;

	/**
	 * Mail nach dem Termin: Minuten nach Terminende, ab Werk (ein Tag) und hoechstens (30 Tage).
	 */
	const DEFAULT_FOLLOWUP_MINUTES = 1440;
	const MAX_FOLLOWUP_MINUTES     = 43200;

	/**
	 * Beim letzten save(): frueherer Slug eines anderen Termintyps, den der gespeicherte jetzt traegt.
	 *
	 * @var array|null array( 'slug' => Slug, 'from' => ID des anderen Termintyps ) oder null.
	 */
	protected static $taken_alias = null;

	/**
	 * Hat das letzte save() einen frueheren Slug eines anderen Termintyps uebernommen?
	 *
	 * Seiten mit diesem Shortcode zeigen dann den gespeicherten Termintyp statt des anderen.
	 *
	 * @return array|null array( 'slug' => Slug, 'from' => ID des anderen Termintyps ) oder null.
	 */
	public static function taken_alias() {
		return self::$taken_alias;
	}

	/**
	 * Alle Termintypen.
	 *
	 * @param bool $only_active Nur aktive.
	 * @return array
	 */
	public static function all( $only_active = false ) {
		global $wpdb;

		if ( $only_active ) {
			$rows = $wpdb->get_results( "SELECT * FROM {$wpdb->prefix}ffbooking_event_types WHERE active = 1 ORDER BY sort_order ASC, id ASC", ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- eigene Tabelle.
		} else {
			$rows = $wpdb->get_results( "SELECT * FROM {$wpdb->prefix}ffbooking_event_types ORDER BY sort_order ASC, id ASC", ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- eigene Tabelle.
		}

		return array_map( array( __CLASS__, 'hydrate' ), (array) $rows );
	}

	/**
	 * Einen Termintyp per ID holen.
	 *
	 * @param int $id ID.
	 * @return array|null
	 */
	public static function get( $id ) {
		global $wpdb;
		$row = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$wpdb->prefix}ffbooking_event_types WHERE id = %d", (int) $id ), ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- eigene Tabelle.

		return $row ? self::hydrate( $row ) : null;
	}

	/**
	 * Einen Termintyp per Slug holen.
	 *
	 * Ein aktueller Slug gilt immer zuerst. Nur wenn kein Termintyp ihn heute traegt, wird ein frueherer
	 * Slug (nach einer Umbenennung) auf den Termintyp aufgeloest, damit alte Shortcodes weiter laufen.
	 *
	 * @param string $slug Slug.
	 * @return array|null
	 */
	public static function get_by_slug( $slug ) {
		global $wpdb;
		$slug = sanitize_title( $slug );
		$row  = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$wpdb->prefix}ffbooking_event_types WHERE slug = %s", $slug ), ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- eigene Tabelle.

		if ( $row ) {
			return self::hydrate( $row );
		}

		$aliases = self::aliases();

		return '' !== $slug && isset( $aliases[ $slug ] ) ? self::get( $aliases[ $slug ] ) : null;
	}

	/**
	 * Alle gemerkten frueheren Slugs: alter Slug => Termintyp-ID.
	 *
	 * @return array<string,int>
	 */
	public static function aliases() {
		$out = array();
		foreach ( (array) get_option( self::ALIAS_OPTION, array() ) as $slug => $id ) {
			if ( '' !== (string) $slug && (int) $id > 0 ) {
				$out[ (string) $slug ] = (int) $id;
			}
		}

		return $out;
	}

	/**
	 * Fruehere Slugs eines Termintyps.
	 *
	 * @param int $id Termintyp-ID.
	 * @return string[]
	 */
	public static function aliases_for( $id ) {
		$out = array();
		foreach ( self::aliases() as $slug => $alias_id ) {
			if ( (int) $alias_id === (int) $id ) {
				$out[] = (string) $slug;
			}
		}

		return $out;
	}

	/**
	 * Schreibt die Merkliste. Leer heisst: Option weg.
	 *
	 * @param array<string,int> $aliases Liste.
	 */
	protected static function store_aliases( array $aliases ) {
		if ( $aliases === self::aliases() ) {
			return;
		}
		if ( empty( $aliases ) ) {
			delete_option( self::ALIAS_OPTION );
			return;
		}
		update_option( self::ALIAS_OPTION, $aliases, false );
	}

	/**
	 * Pflegt die Merkliste nach dem Speichern.
	 *
	 * Der neue Slug gehoert dem Termintyp: Ein Merkeintrag mit diesem Namen faellt weg, egal bei wem er
	 * stand. Ein geaenderter Slug wird als frueherer Slug dieses Termintyps gemerkt.
	 *
	 * @param int    $id       Termintyp-ID.
	 * @param string $old_slug Slug vor dem Speichern, leer bei neuem Termintyp.
	 * @param string $new_slug Slug nach dem Speichern.
	 */
	protected static function track_slug( $id, $old_slug, $new_slug ) {
		$aliases = self::aliases();
		if ( isset( $aliases[ $new_slug ] ) && (int) $aliases[ $new_slug ] !== (int) $id ) {
			self::$taken_alias = array(
				'slug' => (string) $new_slug,
				'from' => (int) $aliases[ $new_slug ],
			);
		}
		unset( $aliases[ $new_slug ] );

		if ( '' !== $old_slug && $old_slug !== $new_slug ) {
			$aliases[ $old_slug ] = (int) $id;
		}

		self::store_aliases( $aliases );
	}


	/**
	 * Veroeffentlichte Seiten, Beitraege und Oxygen-Vorlagen, die den Slug in einem ffbooking-Shortcode nennen.
	 *
	 * Sucht im Inhalt und in den Postmeta-Feldern von Oxygen (dort steht der Shortcode, nicht im Inhalt).
	 *
	 * @param string $slug  Slug.
	 * @param int    $limit Hoechstzahl.
	 * @return string[] Titel, jede Seite einmal.
	 */
	public static function pages_using_slug( $slug, $limit = 10 ) {
		return array_column( self::pages_using_slugs( array( $slug ), $limit ), 'title' );
	}

	/**
	 * Wie pages_using_slug(), aber fuer mehrere Slugs (etwa alle frueheren eines Termintyps) und mit ID.
	 *
	 * @param string[] $slugs Slugs.
	 * @param int      $limit Hoechstzahl.
	 * @return array[] Je Seite array( 'id' => ID oder 0, 'title' => Titel ), jede Seite einmal.
	 */
	public static function pages_using_slugs( array $slugs, $limit = 10 ) {
		$found = array();
		foreach ( array_unique( array_filter( array_map( 'sanitize_title', $slugs ) ) ) as $slug ) {
			self::search_slug( $slug, $found );
			if ( count( $found ) >= $limit ) {
				break;
			}
		}

		$out = array();
		foreach ( $found as $key => $title ) {
			$out[] = array(
				'id'    => 0 === strpos( (string) $key, 'id' ) ? (int) substr( (string) $key, 2 ) : 0,
				'title' => '' !== $title ? $title : __( '(no title)', 'fines-finest-booking' ),
			);
			if ( count( $out ) >= $limit ) {
				break;
			}
		}

		return $out;
	}

	/**
	 * Sucht einen Slug in Inhalt und Oxygen-Daten und ergaenzt die Treffer.
	 *
	 * @param string $slug  Slug, schon bereinigt.
	 * @param array  $found Schluessel => Titel, wird ergaenzt.
	 */
	protected static function search_slug( $slug, array &$found ) {
		global $wpdb;

		// Deckt [ffbooking] und den alten Namen [ff_booking] ab, die Regex in collect_slug_hits() prueft genau.
		$code_like = '%' . $wpdb->esc_like( 'booking' ) . '%';
		$slug_like = '%' . $wpdb->esc_like( $slug ) . '%';

		$rows = $wpdb->get_results( // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- einmalige Suche nach dem Speichern.
			$wpdb->prepare(
				"SELECT ID, post_title, post_content AS content FROM {$wpdb->posts} WHERE post_status = 'publish' AND post_type IN ('page','post') AND post_content LIKE %s AND post_content LIKE %s LIMIT 100",
				$code_like,
				$slug_like
			),
			ARRAY_A
		);
		self::collect_slug_hits( (array) $rows, $slug, $found );

		// Oxygen 4 (_ct_builder_json) und aeltere Fassungen (ct_builder_shortcodes, _ct_builder_shortcodes).
		$rows = $wpdb->get_results( // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- einmalige Suche nach dem Speichern.
			$wpdb->prepare(
				"SELECT p.ID, p.post_title, m.meta_value AS content FROM {$wpdb->posts} p INNER JOIN {$wpdb->postmeta} m ON m.post_id = p.ID WHERE p.post_status = 'publish' AND p.post_type IN ('page','post','ct_template') AND m.meta_key IN ('_ct_builder_json','ct_builder_shortcodes','_ct_builder_shortcodes') AND m.meta_value LIKE %s AND m.meta_value LIKE %s LIMIT 100",
				$code_like,
				$slug_like
			),
			ARRAY_A
		);
		self::collect_slug_hits( (array) $rows, $slug, $found );
	}

	/**
	 * Prueft Treffer der Seitensuche per Regex und sammelt die Titel nach ID.
	 *
	 * @param array  $rows  Zeilen mit ID, post_title und content.
	 * @param string $slug  Slug.
	 * @param array  $found ID => Titel, wird ergaenzt.
	 */
	protected static function collect_slug_hits( array $rows, $slug, array &$found ) {
		foreach ( $rows as $index => $row ) {
			$key = isset( $row['ID'] ) ? 'id' . (int) $row['ID'] : 'row' . count( $found ) . '-' . $index;
			if ( isset( $found[ $key ] ) ) {
				continue;
			}

			// Im JSON von Oxygen sind Anfuehrungszeichen maskiert (\" oder \u0022).
			$content = str_replace( array( '\\u0022', '\\u0027' ), array( '"', "'" ), (string) $row['content'] );
			$content = str_replace( '\\', '', $content );

			if ( ! preg_match_all( '/\[ff_?booking\b[^\]]*\]/', $content, $codes ) ) {
				continue;
			}
			foreach ( $codes[0] as $code ) {
				if ( preg_match( '/\bevents?\s*=\s*["\']?([^"\'\]]*)/', $code, $m ) && in_array( $slug, FFBooking_Shortcode::parse_slugs( $m[1] ), true ) ) {
					$found[ $key ] = (string) $row['post_title'];
					break;
				}
			}
		}
	}

	/**
	 * Wandelt JSON-Spalten in Arrays.
	 *
	 * @param array $row Datenbankzeile.
	 * @return array
	 */
	protected static function hydrate( $row ) {
		$row['availability'] = self::normalize_availability( json_decode( (string) $row['availability'], true ) );
		$row['blackouts']    = array_values( array_filter( (array) json_decode( (string) $row['blackouts'], true ) ) );
		$row['questions']    = self::normalize_questions( json_decode( (string) $row['questions'], true ) );

		foreach ( array( 'id', 'duration', 'slot_step', 'buffer_before', 'buffer_after', 'min_notice', 'max_days', 'daily_limit', 'calendar_buffers', 'active', 'sort_order' ) as $int_key ) {
			$row[ $int_key ] = isset( $row[ $int_key ] ) ? (int) $row[ $int_key ] : 0;
		}

		// Ab Schema 6. Fehlt eine Spalte (etwa vor dem Update), gelten die Werte ab Werk.
		$texts                   = isset( $row['mail_texts'] ) ? json_decode( (string) $row['mail_texts'], true ) : array();
		$row['mail_texts']       = is_array( $texts ) ? $texts : array();
		$row['mail_language']    = isset( $row['mail_language'] ) ? (string) $row['mail_language'] : '';
		$row['reminder_minutes'] = isset( $row['reminder_minutes'] ) ? (int) $row['reminder_minutes'] : 1440;
		$row['allow_reschedule'] = isset( $row['allow_reschedule'] ) ? (int) $row['allow_reschedule'] : 1;
		$row['allow_switch_to']  = isset( $row['allow_switch_to'] ) ? (int) $row['allow_switch_to'] : 1;

		// Ab Schema 7.
		$row['requires_approval'] = isset( $row['requires_approval'] ) ? (int) $row['requires_approval'] : 0;
		$row['hold_hours']        = self::clamp_hold_hours( isset( $row['hold_hours'] ) ? $row['hold_hours'] : 0 );
		$row['followup_minutes']  = self::clamp_followup_minutes( isset( $row['followup_minutes'] ) ? $row['followup_minutes'] : 0 );

		return $row;
	}

	/**
	 * Bringt die Frist einer Anfrage in die erlaubten Grenzen.
	 *
	 * @param mixed $hours Stunden, 0 oder leer heisst ab Werk.
	 * @return int
	 */
	public static function clamp_hold_hours( $hours ) {
		$hours = (int) $hours;

		return $hours <= 0 ? self::DEFAULT_HOLD_HOURS : min( self::MAX_HOLD_HOURS, $hours );
	}

	/**
	 * Bringt die Zeit der Mail nach dem Termin in die erlaubten Grenzen.
	 *
	 * @param mixed $minutes Minuten nach Terminende, 0 oder leer heisst ab Werk.
	 * @return int
	 */
	public static function clamp_followup_minutes( $minutes ) {
		$minutes = (int) $minutes;

		return $minutes <= 0 ? self::DEFAULT_FOLLOWUP_MINUTES : min( self::MAX_FOLLOWUP_MINUTES, $minutes );
	}

	/**
	 * Bringt die Wochenverfuegbarkeit in eine feste Form.
	 *
	 * @param mixed $raw Rohwert.
	 * @return array
	 */
	public static function normalize_availability( $raw ) {
		$out = array();
		for ( $day = 1; $day <= 7; $day++ ) {
			$key      = (string) $day;
			$windows  = array();
			$provided = isset( $raw[ $key ] ) ? (array) $raw[ $key ] : array();

			foreach ( $provided as $window ) {
				if ( ! is_array( $window ) || count( $window ) < 2 ) {
					continue;
				}
				$start = self::clean_time( $window[0] );
				$end   = self::clean_time( $window[1] );
				if ( '' === $start || '' === $end || $start >= $end ) {
					continue;
				}
				$windows[] = array( $start, $end );
			}

			usort(
				$windows,
				static function ( $a, $b ) {
					return strcmp( $a[0], $b[0] );
				}
			);

			$out[ $key ] = $windows;
		}

		return $out;
	}

	/**
	 * Prueft ein HH:MM-Format.
	 *
	 * @param mixed $value Wert.
	 * @return string
	 */
	public static function clean_time( $value ) {
		$value = trim( (string) $value );
		if ( ! preg_match( '/^([01]?\d|2[0-3]):([0-5]\d)$/', $value, $m ) ) {
			return '';
		}

		return sprintf( '%02d:%02d', (int) $m[1], (int) $m[2] );
	}

	/**
	 * Bringt die Zusatzfragen in eine feste Form.
	 *
	 * @param mixed $raw Rohwert.
	 * @return array
	 */
	public static function normalize_questions( $raw ) {
		$out   = array();
		$index = 0;

		foreach ( (array) $raw as $question ) {
			if ( empty( $question['label'] ) ) {
				continue;
			}
			$index++;
			$type = isset( $question['type'] ) ? $question['type'] : 'text';
			if ( ! in_array( $type, array( 'text', 'textarea', 'tel', 'url' ), true ) ) {
				$type = 'text';
			}
			$key = isset( $question['key'] ) && $question['key'] ? sanitize_key( $question['key'] ) : 'frage_' . $index;

			$out[] = array(
				'key'      => $key,
				'label'    => sanitize_text_field( $question['label'] ),
				'type'     => $type,
				'required' => ! empty( $question['required'] ) ? 1 : 0,
			);
		}

		return $out;
	}

	/**
	 * Legt einen Termintyp an oder aktualisiert ihn.
	 *
	 * @param array $data Daten.
	 * @param int   $id   ID, 0 fuer neu.
	 * @return int|WP_Error
	 */
	public static function save( $data, $id = 0 ) {
		global $wpdb;
		self::$taken_alias = null;
		$table = FFBooking_Install::table_event_types();

		$title = isset( $data['title'] ) ? sanitize_text_field( $data['title'] ) : '';
		if ( '' === $title ) {
			return new WP_Error( 'ffbooking_no_title', __( 'The appointment type needs a title.', 'fines-finest-booking' ) );
		}

		$slug = isset( $data['slug'] ) && $data['slug'] ? sanitize_title( $data['slug'] ) : sanitize_title( $title );
		$slug = self::unique_slug( $slug, (int) $id );

		$location = isset( $data['location'] ) ? sanitize_key( $data['location'] ) : 'meet';
		if ( ! in_array( $location, array( 'meet', 'phone', 'inperson', 'custom' ), true ) ) {
			$location = 'meet';
		}

		$fields = array(
			'slug'             => $slug,
			'title'            => $title,
			'description'      => isset( $data['description'] ) ? wp_kses_post( $data['description'] ) : '',
			'duration'         => max( 5, (int) ( $data['duration'] ?? 30 ) ),
			'slot_step'        => max( 5, (int) ( $data['slot_step'] ?? 30 ) ),
			'buffer_before'    => max( 0, (int) ( $data['buffer_before'] ?? 0 ) ),
			'buffer_after'     => max( 0, (int) ( $data['buffer_after'] ?? 0 ) ),
			'min_notice'       => max( 0, (int) ( $data['min_notice'] ?? 720 ) ),
			'max_days'         => max( 1, (int) ( $data['max_days'] ?? 45 ) ),
			'daily_limit'      => max( 0, (int) ( $data['daily_limit'] ?? 0 ) ),
			'location'         => $location,
			'location_note'    => isset( $data['location_note'] ) ? sanitize_text_field( $data['location_note'] ) : '',
			'calendar_title'   => isset( $data['calendar_title'] ) ? sanitize_text_field( $data['calendar_title'] ) : '',
			'calendar_buffers' => empty( $data['calendar_buffers'] ) ? 0 : 1,
			'availability'     => wp_json_encode( self::normalize_availability( $data['availability'] ?? array() ) ),
			'blackouts'        => wp_json_encode( self::clean_blackouts( $data['blackouts'] ?? array() ) ),
			'questions'        => wp_json_encode( self::normalize_questions( $data['questions'] ?? array() ) ),
			'active'           => empty( $data['active'] ) ? 0 : 1,
			'sort_order'       => (int) ( $data['sort_order'] ?? 0 ),
		);

		$formats = array( '%s', '%s', '%s', '%d', '%d', '%d', '%d', '%d', '%d', '%d', '%s', '%s', '%s', '%d', '%s', '%s', '%s', '%d', '%d' );

		// Felder ab Schema 6, nur wenn sie mitkommen. Fehlen sie, bleibt der gespeicherte Wert.
		foreach ( self::mail_fields( $data ) as $column => $value ) {
			$fields[ $column ] = $value;
			$formats[]         = is_int( $value ) ? '%d' : '%s';
		}

		if ( $id > 0 ) {
			$before = self::get( $id );
			$wpdb->update( $table, $fields, array( 'id' => (int) $id ), $formats, array( '%d' ) ); // phpcs:ignore WordPress.DB
			self::track_slug( (int) $id, $before ? (string) $before['slug'] : '', $slug );
			return (int) $id;
		}

		$fields['created_at'] = current_time( 'mysql', true );
		$formats[]            = '%s';

		$wpdb->insert( $table, $fields, $formats ); // phpcs:ignore WordPress.DB

		self::track_slug( (int) $wpdb->insert_id, '', $slug );

		return (int) $wpdb->insert_id;
	}

	/**
	 * Gesaeuberte Werte der Spalten ab Schema 6 (Mails, Verschieben, Anfrage), nur fuer die Schluessel, die in $data stehen.
	 *
	 * @param array $data Daten aus dem Formular oder einem anderen Termintyp (Duplizieren).
	 * @return array Spalte => Wert.
	 */
	public static function mail_fields( $data ) {
		$out = array();

		if ( array_key_exists( 'mail_texts', $data ) ) {
			$texts = $data['mail_texts'];
			if ( is_string( $texts ) ) {
				$texts = json_decode( $texts, true );
			}
			$out['mail_texts'] = FFBooking_Mail_Texts::encode_event( is_array( $texts ) ? $texts : array() );
		}
		if ( array_key_exists( 'mail_language', $data ) ) {
			$out['mail_language'] = self::clean_language( $data['mail_language'] );
		}
		if ( array_key_exists( 'reminder_minutes', $data ) ) {
			$out['reminder_minutes'] = (int) FFBooking_Cron::clamp_minutes( $data['reminder_minutes'] );
		}
		foreach ( array( 'allow_reschedule', 'allow_switch_to', 'requires_approval' ) as $key ) {
			if ( array_key_exists( $key, $data ) ) {
				$out[ $key ] = empty( $data[ $key ] ) ? 0 : 1;
			}
		}
		if ( array_key_exists( 'hold_hours', $data ) ) {
			$out['hold_hours'] = self::clamp_hold_hours( $data['hold_hours'] );
		}
		if ( array_key_exists( 'followup_minutes', $data ) ) {
			$out['followup_minutes'] = self::clamp_followup_minutes( $data['followup_minutes'] );
		}

		return $out;
	}

	/**
	 * Sprache der Mails: leer (wie die Website) oder ein Locale wie de_DE.
	 *
	 * @param mixed $value Rohwert.
	 * @return string
	 */
	public static function clean_language( $value ) {
		$value = trim( (string) $value );

		return preg_match( '/^[a-z]{2,3}(_[A-Z]{2})?$/', $value ) ? $value : '';
	}

	/**
	 * Sorgt fuer einen eindeutigen Slug.
	 *
	 * @param string $slug Wunsch-Slug.
	 * @param int    $id   Eigene ID.
	 * @return string
	 */
	protected static function unique_slug( $slug, $id ) {
		global $wpdb;
		if ( '' === $slug ) {
			$slug = 'appointment';
		}

		$candidate = $slug;
		$suffix    = 2;

		while ( true ) {
			$exists = (int) $wpdb->get_var( $wpdb->prepare( "SELECT id FROM {$wpdb->prefix}ffbooking_event_types WHERE slug = %s AND id <> %d", $candidate, $id ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- eigene Tabelle.
			if ( ! $exists ) {
				return $candidate;
			}
			$candidate = $slug . '-' . $suffix;
			$suffix++;
		}
	}

	/**
	 * Saeubert Sperrtage.
	 *
	 * @param mixed $raw Rohwert.
	 * @return array
	 */
	public static function clean_blackouts( $raw ) {
		if ( is_string( $raw ) ) {
			$raw = preg_split( '/[\s,;]+/', $raw );
		}
		$out = array();
		foreach ( (array) $raw as $date ) {
			$date = trim( (string) $date );
			if ( preg_match( '/^\d{4}-\d{2}-\d{2}$/', $date ) ) {
				$out[] = $date;
			}
		}

		return array_values( array_unique( $out ) );
	}

	/**
	 * Loescht einen Termintyp.
	 *
	 * @param int $id ID.
	 * @return bool
	 */
	public static function delete( $id ) {
		global $wpdb;
		$table = FFBooking_Install::table_event_types();

		$deleted = (bool) $wpdb->delete( $table, array( 'id' => (int) $id ), array( '%d' ) ); // phpcs:ignore WordPress.DB

		if ( ! $deleted ) {
			return false;
		}

		// Die frueheren Slugs gehoeren zum Termintyp und gehen mit ihm.
		$rest = array();
		foreach ( self::aliases() as $slug => $alias_id ) {
			if ( (int) $alias_id !== (int) $id ) {
				$rest[ $slug ] = $alias_id;
			}
		}
		self::store_aliases( $rest );

		return $deleted;
	}
}
