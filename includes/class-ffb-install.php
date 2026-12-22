<?php
/**
 * Installation, Tabellen, Upgrade.
 *
 * @package FinesFinestBooking
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Legt Tabellen an, pflegt das Schema und stellt aeltere Installationen um.
 */
class FFBooking_Install {

	/**
	 * Schemaversion-Option bis Version 1.2.6. Wird nur noch gelesen, um eine
	 * bestehende Installation auf das Praefix ffbooking umzustellen.
	 */
	const LEGACY_DB_VERSION_OPTION = 'ffb_db_version';

	/**
	 * Option mit dem Grund, wenn die Umstellung der Tabellen nicht gelang.
	 */
	const MIGRATION_ERROR_OPTION = 'ffbooking_migration_error';

	/**
	 * Option fuer den Hinweis auf die geaenderte Weiterleitungs-URI der Google-Verbindung.
	 */
	const REDIRECT_NOTICE_OPTION = 'ffbooking_notice_redirect_uri';

	/**
	 * Option mit dem Grund, wenn die Tabellen nicht angelegt werden konnten.
	 */
	const INSTALL_ERROR_OPTION = 'ffbooking_install_error';

	/**
	 * Stand der Spalten innerhalb einer Schemaversion.
	 *
	 * Schema 6 (Version 1.9.0) bekam vor der Veroeffentlichung noch die Spalte google_calendar_id. Eine
	 * Installation, die schon auf Schema 6 stand (Testseiten mit einer Vorabfassung), haette sie nie
	 * bekommen, weil das Upgrade nur bei einer anderen Schemaversion laeuft. Darum zaehlt zusaetzlich
	 * dieser Stand: Ist er aelter als SCHEMA_REVISION, laeuft dbDelta noch einmal. Kommt innerhalb einer
	 * Schemaversion wieder eine Spalte dazu, hier um eins erhoehen. Stand 3: brevo_off in Schema 7.
	 */
	const REVISION_OPTION = 'ffbooking_db_revision';
	const SCHEMA_REVISION = 3;

	/**
	 * Ergebnis von maybe_upgrade() in diesem Aufruf. Null heisst: noch nicht gelaufen.
	 *
	 * @var bool|null
	 */
	protected static $ready = null;

	/**
	 * Tabellenname der Termintypen.
	 *
	 * @return string
	 */
	public static function table_event_types() {
		global $wpdb;
		return $wpdb->prefix . 'ffbooking_event_types';
	}

	/**
	 * Tabellenname der Buchungen.
	 *
	 * @return string
	 */
	public static function table_bookings() {
		global $wpdb;
		return $wpdb->prefix . 'ffbooking_bookings';
	}

	/**
	 * Tabellenname des Verlaufs (ab Schema 7).
	 *
	 * @return string
	 */
	public static function table_history() {
		global $wpdb;
		return $wpdb->prefix . 'ffbooking_history';
	}

	/**
	 * Aktivierung.
	 */
	public static function activate() {
		// Eine Installation bis 1.2.6 erst umstellen. Sonst entstuenden leere neue Tabellen neben den alten.
		// maybe_upgrade() legt danach die Tabellen an, prueft sie und speichert erst dann die Schemaversion.
		$ready = self::maybe_upgrade( true );

		// Einstellungen und Cron haengen nicht an den Tabellen. Sie stehen auch dann, wenn das Anlegen scheitert.
		$settings = get_option( 'ffbooking_settings' );
		if ( ! is_array( $settings ) ) {
			add_option( 'ffbooking_settings', ffbooking_default_settings(), '', false );
		}
		FFBooking_Cron::schedule();
		flush_rewrite_rules();

		if ( ! $ready ) {
			return; // Der Grund steht im Backend. Der naechste Aufruf versucht es erneut.
		}

		self::seed_defaults();
		set_transient( 'ffbooking_just_activated', 1, 60 );
	}

	/**
	 * Deaktivierung.
	 */
	public static function deactivate() {
		FFBooking_Cron::unschedule();
		flush_rewrite_rules();
	}

	/**
	 * Schema-Upgrade bei Versionssprung. Laeuft auf plugins_loaded, vor jeder Abfrage.
	 *
	 * Die Schemaversion wird erst gespeichert, wenn beide Tabellen wirklich da sind. Fehlt eine,
	 * landet der Grund in einer Option, erscheint im Backend, und der naechste Aufruf versucht es erneut.
	 *
	 * @param bool $force Auch dann neu pruefen, wenn in diesem Aufruf schon ein Ergebnis vorliegt.
	 * @return bool Ob Tabellen und Schema stehen.
	 */
	public static function maybe_upgrade( $force = false ) {
		if ( null === self::$ready || $force ) {
			self::$ready = self::upgrade();
		}
		return self::$ready;
	}

	/**
	 * Stehen Tabellen und Schema? Nur dann greift das Plugin auf seine Tabellen zu.
	 *
	 * @return bool
	 */
	public static function ready() {
		return self::maybe_upgrade();
	}

	/**
	 * Fuehrt Umstellung und Schema-Upgrade aus.
	 *
	 * @return bool Ob Tabellen und Schema stehen.
	 */
	protected static function upgrade() {
		if ( self::is_current( (int) get_option( 'ffbooking_db_version', 0 ) ) ) {
			return true;
		}

		// Solange die Version alt ist, kaeme jeder gleichzeitige Seitenaufruf hier an und stellte dieselben
		// Tabellen um. Nur einer arbeitet, die anderen ueberspringen und sehen beim naechsten Aufruf nach.
		$lock = self::acquire_upgrade_lock();
		if ( false === $lock ) {
			return false;
		}

		try {
			return self::run_upgrade();
		} finally {
			if ( true === $lock ) {
				self::release_upgrade_lock();
			}
		}
	}

	/**
	 * Stehen Schemaversion und Stand der Spalten auf dem dieser Plugin-Fassung?
	 *
	 * @param int $installed Gespeicherte Schemaversion.
	 * @return bool
	 */
	protected static function is_current( $installed ) {
		return FFBOOKING_DB_VERSION === (int) $installed && (int) get_option( self::REVISION_OPTION, 0 ) >= self::SCHEMA_REVISION;
	}

	/**
	 * Name der Datenbanksperre fuer das Schema-Upgrade, je Datenbank und Tabellenpraefix.
	 *
	 * @return string
	 */
	protected static function upgrade_lock_name() {
		global $wpdb;

		return 'ffbooking_upgrade_' . md5( $wpdb->dbname . '|' . $wpdb->prefix );
	}

	/**
	 * Holt die Sperre fuer das Schema-Upgrade, ohne zu warten.
	 *
	 * Eine benannte MySQL-Sperre wie bei der Buchung (siehe FFBooking_Bookings::acquire_lock()): atomar, und
	 * die Datenbank gibt sie selbst frei, wenn der Aufruf abbricht. Es bleibt also nie eine Sperre haengen.
	 *
	 * @return bool|null True: Sperre geholt. False: Ein anderer Aufruf stellt gerade um. Null: Die Datenbank
	 *                   kennt keine Sperren, dann laeuft das Upgrade wie bisher ohne.
	 */
	protected static function acquire_upgrade_lock() {
		global $wpdb;

		$suppress = method_exists( $wpdb, 'suppress_errors' ) ? $wpdb->suppress_errors() : null;
		$result   = $wpdb->get_var( $wpdb->prepare( 'SELECT GET_LOCK(%s, %d)', self::upgrade_lock_name(), 0 ) ); // phpcs:ignore WordPress.DB
		if ( null !== $suppress ) {
			$wpdb->suppress_errors( $suppress );
		}

		if ( null === $result ) {
			return null;
		}

		return 1 === (int) $result;
	}

	/**
	 * Gibt die Sperre fuer das Schema-Upgrade frei.
	 */
	protected static function release_upgrade_lock() {
		global $wpdb;

		$wpdb->get_var( $wpdb->prepare( 'SELECT RELEASE_LOCK(%s)', self::upgrade_lock_name() ) ); // phpcs:ignore WordPress.DB
	}

	/**
	 * Verwirft, was WordPress in diesem Aufruf zu den genannten Optionen zwischengespeichert hat. Das naechste
	 * get_option() liest sie dann aus der Datenbank, mit dem Stand, den ein anderer Aufruf inzwischen gespeichert hat.
	 *
	 * @param string[] $names Optionsnamen.
	 */
	public static function forget_option_cache( $names ) {
		if ( ! function_exists( 'wp_cache_delete' ) || ! function_exists( 'wp_cache_get' ) || ! function_exists( 'wp_cache_set' ) ) {
			return;
		}

		// Automatisch geladene Optionen stehen gesammelt unter alloptions, die anderen einzeln. Optionen, die es
		// beim letzten Lesen nicht gab, merkt sich WordPress unter notoptions.
		wp_cache_delete( 'alloptions', 'options' );
		$missing = wp_cache_get( 'notoptions', 'options' );
		$changed = false;
		foreach ( (array) $names as $name ) {
			wp_cache_delete( $name, 'options' );
			if ( is_array( $missing ) && isset( $missing[ $name ] ) ) {
				unset( $missing[ $name ] );
				$changed = true;
			}
		}
		if ( $changed ) {
			wp_cache_set( 'notoptions', $missing, 'options' );
		}
	}

	/**
	 * Umstellung und Schema-Upgrade, unter der Sperre aus upgrade().
	 *
	 * @return bool Ob Tabellen und Schema stehen.
	 */
	protected static function run_upgrade() {
		// Die Pruefung vor der Sperre hat den Stand aus dem Zwischenspeicher dieses Aufrufs gelesen. Hat ein
		// anderer Aufruf das Upgrade inzwischen beendet, steht dort noch die alte Version und alles liefe ein
		// zweites Mal. Darum unter der Sperre frisch aus der Datenbank lesen.
		self::forget_option_cache( array( 'ffbooking_db_version', self::REVISION_OPTION, self::LEGACY_DB_VERSION_OPTION ) );
		if ( self::is_current( (int) get_option( 'ffbooking_db_version', 0 ) ) ) {
			return true;
		}

		$installed = (int) get_option( 'ffbooking_db_version', 0 );

		if ( 0 === $installed && (int) get_option( self::LEGACY_DB_VERSION_OPTION, 0 ) > 0 ) {
			// Installation bis 1.2.6: Tabellen und Optionen tragen noch das Praefix ffb.
			if ( ! self::migrate_legacy_names() ) {
				return false;
			}
			$installed = (int) get_option( 'ffbooking_db_version', 0 );
		}

		if ( self::is_current( $installed ) ) {
			return true;
		}

		$result = self::create_tables();
		if ( is_wp_error( $result ) ) {
			self::remember_error( self::INSTALL_ERROR_OPTION, $result );
			return false;
		}

		// dbDelta kann teilweise scheitern: Tabelle da, neue Spalten nicht. Ohne die Spalten scheitern
		// jede Buchung und der Cron, darum die Schemaversion erst speichern, wenn sie da sind.
		$missing = self::missing_columns();
		if ( $missing ) {
			self::remember_error(
				self::INSTALL_ERROR_OPTION,
				new WP_Error(
					'columns_missing',
					'',
					array(
						'missing' => $missing,
						'error'   => '',
					)
				)
			);
			return false;
		}

		// Ab Schema 6: Erinnerung mit Zeitpunkt und Zustand statt reminder_sent. Erst umstellen, dann die
		// Schemaversion speichern. Scheitert es, versucht es der naechste Aufruf erneut.
		if ( $installed > 0 && $installed < 6 ) {
			$migrated = self::migrate_reminders();
			if ( is_wp_error( $migrated ) ) {
				self::remember_error( self::INSTALL_ERROR_OPTION, $migrated );
				return false;
			}
		}

		// Revision 2: Die alten Cron-Hooks ffb_send_reminders und ffb_cleanup standen auf Seiten, deren
		// Umstellung schon lief, noch im Plan. Einmal entfernen, auch dort. Laeuft nur im Upgrade.
		self::clear_legacy_cron_hooks();

		if ( false !== get_option( self::INSTALL_ERROR_OPTION ) ) {
			delete_option( self::INSTALL_ERROR_OPTION );
		}
		update_option( 'ffbooking_db_version', FFBOOKING_DB_VERSION, true );
		update_option( self::REVISION_OPTION, self::SCHEMA_REVISION, true );

		if ( 0 === $installed ) {
			// Erste Einrichtung, auch nach einer zuvor gescheiterten Aktivierung. Der Beispiel-Termintyp
			// braucht Uebersetzungen, darum nicht vor init.
			if ( did_action( 'init' ) ) {
				self::seed_defaults();
			} else {
				add_action( 'init', array( __CLASS__, 'seed_defaults' ), 20 );
			}
		}

		return true;
	}

	/**
	 * Entfernt die Cron-Eintraege mit den Hook-Namen bis 1.2.6.
	 *
	 * @return void
	 */
	protected static function clear_legacy_cron_hooks() {
		wp_clear_scheduled_hook( 'ffb_send_reminders' );
		wp_clear_scheduled_hook( 'ffb_cleanup' );
	}

	/**
	 * Erinnerungsfelder einer Buchung aus der Zeit vor Schema 6.
	 *
	 * reminder_sent = 1 heisst verschickt (oder bei kurzfristiger Buchung bewusst keine), sonst offen.
	 * Der Zeitpunkt ist Start minus Erinnerungszeit des Termintyps, ab Werk 24 Stunden.
	 *
	 * @param string   $start_utc     Start der Buchung in UTC.
	 * @param int      $reminder_sent Altes Feld, 0 oder 1.
	 * @param int|null $minutes       Erinnerungszeit des Termintyps in Minuten, null ohne Termintyp.
	 * @return array reminder_state und reminder_at (UTC, Y-m-d H:i:s, oder null).
	 */
	public static function legacy_reminder_fields( $start_utc, $reminder_sent, $minutes = null ) {
		$minutes = null === $minutes ? FFBooking_Cron::DEFAULT_REMINDER_MINUTES : FFBooking_Cron::clamp_minutes( $minutes );
		$at      = null;

		try {
			$start = new DateTimeImmutable( (string) $start_utc, new DateTimeZone( 'UTC' ) );
			$at    = $start->modify( '-' . $minutes . ' minutes' )->format( 'Y-m-d H:i:s' );
		} catch ( Exception $e ) {
			$at = null; // Kaputtes Datum: Zustand trotzdem setzen, der Cron fasst die Buchung ohne Zeitpunkt nicht an.
		}

		return array(
			'reminder_state' => 1 === (int) $reminder_sent ? FFBooking_Cron::STATE_SENT : FFBooking_Cron::STATE_OPEN,
			'reminder_at'    => $at,
		);
	}

	/**
	 * Stellt alle Buchungen ohne Erinnerungszustand auf Schema 6 um.
	 *
	 * Fasst nur Zeilen mit leerem reminder_state an und laesst sich darum gefahrlos wiederholen.
	 * Loescht nichts, auch reminder_sent bleibt stehen (falls jemand auf 1.8 zurueckgeht).
	 *
	 * Arbeitet in wenigen Mengen-UPDATEs statt Zeile fuer Zeile: je Termintyp eines fuer verschickte und
	 * eines fuer offene Erinnerungen, am Ende zwei fuer Buchungen, deren Termintyp es nicht mehr gibt.
	 * So laedt der erste Seitenaufruf nach dem Update nicht alle Buchungen in den Speicher. Das Ergebnis
	 * je Buchung ist dasselbe wie in legacy_reminder_fields().
	 *
	 * @return true|WP_Error
	 */
	public static function migrate_reminders() {
		global $wpdb;

		$books = self::table_bookings();
		$types = self::table_event_types();

		// phpcs:disable WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Eigene Tabellen, Namen aus $wpdb->prefix, einmalig beim Update.
		$rows = $wpdb->get_results( "SELECT id, reminder_minutes FROM {$types}", ARRAY_A );

		// Bei einem SQL-Fehler gibt wpdb hier ein leeres Feld zurueck, nie null. Die Meldung zaehlt.
		if ( '' !== (string) $wpdb->last_error ) {
			return new WP_Error(
				'columns_missing',
				'',
				array(
					'missing' => array( $types ),
					'error'   => (string) $wpdb->last_error,
				)
			);
		}

		// Erst die Buchungen mit Termintyp, dann der Rest (Termintyp geloescht) mit 24 Stunden. Die Reihenfolge
		// zaehlt: Der letzte Schritt nimmt alles, was noch ohne Zustand ist.
		$steps = array();
		foreach ( (array) $rows as $row ) {
			$steps[] = array( (int) $row['id'], FFBooking_Cron::clamp_minutes( isset( $row['reminder_minutes'] ) ? $row['reminder_minutes'] : 0 ) );
		}
		$steps[] = array( 0, FFBooking_Cron::DEFAULT_REMINDER_MINUTES );

		// Ein leeres Datum (0000-00-00) bekommt keinen Zeitpunkt. Der Cron fasst die Buchung dann nicht an.
		// Die Abfragen stehen ausgeschrieben in prepare(): Der Plugin Check von wordpress.org nimmt keine
		// Abfrage an, die als Variable an query() geht. "%d = 0 OR event_type_id = %d" deckt beide Faelle ab,
		// mit Termintyp und (Nummer 0) den Rest.
		foreach ( $steps as $step ) {
			// reminder_sent = 1 heisst verschickt, alles andere offen.
			$sent = $wpdb->query(
				$wpdb->prepare(
					"UPDATE {$wpdb->prefix}ffbooking_bookings SET reminder_state = %s, reminder_at = IF(start_utc > '1000-01-01 00:00:00', DATE_SUB(start_utc, INTERVAL %d MINUTE), NULL) WHERE reminder_state = '' AND reminder_sent = 1 AND ( %d = 0 OR event_type_id = %d )",
					FFBooking_Cron::STATE_SENT,
					$step[1],
					$step[0],
					$step[0]
				)
			);
			$open = false === $sent ? false : $wpdb->query(
				$wpdb->prepare(
					"UPDATE {$wpdb->prefix}ffbooking_bookings SET reminder_state = %s, reminder_at = IF(start_utc > '1000-01-01 00:00:00', DATE_SUB(start_utc, INTERVAL %d MINUTE), NULL) WHERE reminder_state = '' AND reminder_sent <> 1 AND ( %d = 0 OR event_type_id = %d )",
					FFBooking_Cron::STATE_OPEN,
					$step[1],
					$step[0],
					$step[0]
				)
			);

			if ( false === $sent || false === $open ) {
				return new WP_Error(
					'columns_missing',
					'',
					array(
						'missing' => array( $books ),
						'error'   => (string) $wpdb->last_error,
					)
				);
			}
		}
		// phpcs:enable

		return true;
	}

	/**
	 * Stellt eine Installation bis Version 1.2.6 auf das Praefix ffbooking um.
	 *
	 * Reihenfolge: Optionen unter dem neuen Namen speichern und die alten loeschen,
	 * alte Transients und Cron-Eintraege entfernen, Tabellen umbenennen, Schemaversion
	 * uebernehmen. Laesst sich eine Tabelle nicht umbenennen, wird sie kopiert. Scheitert auch das, bleibt alles wie es ist: Der Grund landet
	 * in einer Option, erscheint im Backend, und der naechste Aufruf versucht es
	 * erneut. Geloescht wird dann nichts.
	 *
	 * Keine Uebersetzungen hier: Das laeuft auf plugins_loaded, vor init.
	 *
	 * @return bool Ob die Umstellung abgeschlossen ist.
	 */
	protected static function migrate_legacy_names() {
		global $wpdb;

		// Optionen zuerst. Scheitert danach das Umbenennen einer Tabelle, liest das Plugin seine
		// Einstellungen trotzdem schon unter dem neuen Namen, und beim naechsten Versuch fehlt nichts.
		// Alter Name => neuer Name und Autoload, so wie das Plugin die Option sonst anlegt.
		$options = array(
			'ffb_settings'               => array( 'ffbooking_settings', false ),
			'ffb_google_tokens'          => array( 'ffbooking_google_tokens', false ),
			'ffb_google_log'             => array( 'ffbooking_google_log', false ),
			'ffb_mail_tested'            => array( 'ffbooking_mail_tested', false ),
			'ffb_busy_cache_version'     => array( 'ffbooking_busy_cache_version', false ),
			'ffb_consent_text_refreshed' => array( 'ffbooking_consent_text_refreshed', true ),
			'ffb_reminders_last_run'     => array( 'ffbooking_reminders_last_run', false ),
			'ffb_auto_update_enabled'    => array( 'ffbooking_auto_update_enabled', true ),
		);
		foreach ( $options as $old => $target ) {
			$value = get_option( $old, null );
			if ( null === $value ) {
				continue;
			}
			if ( null === get_option( $target[0], null ) ) {
				update_option( $target[0], $value, $target[1] );
			}
			delete_option( $old );
		}

		// Alte Transients loeschen. In einem externen Objekt-Cache laufen sie von selbst ab, spaetestens nach sechs Stunden.
		$wpdb->query( // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Aufraeumen, einmalig beim Update.
			$wpdb->prepare(
				"DELETE FROM {$wpdb->options} WHERE option_name LIKE %s OR option_name LIKE %s",
				$wpdb->esc_like( '_transient_ffb_' ) . '%',
				$wpdb->esc_like( '_transient_timeout_ffb_' ) . '%'
			)
		);

		// Cron-Eintraege mit den alten Hook-Namen entfernen, die neuen einplanen.
		self::clear_legacy_cron_hooks();
		FFBooking_Cron::schedule();

		// Tabellen zuletzt. Hier kann es an fehlenden Rechten scheitern, darum steht alles andere schon.
		foreach ( array( 'event_types', 'bookings' ) as $name ) {
			$result = self::move_table( $wpdb->prefix . 'ffb_' . $name, $wpdb->prefix . 'ffbooking_' . $name );
			if ( is_wp_error( $result ) ) {
				self::remember_error( self::MIGRATION_ERROR_OPTION, $result );
				return false;
			}
		}

		update_option( 'ffbooking_db_version', (int) get_option( self::LEGACY_DB_VERSION_OPTION, 0 ), true );
		delete_option( self::LEGACY_DB_VERSION_OPTION );
		delete_option( self::MIGRATION_ERROR_OPTION );

		// Die Weiterleitungs-URI der Google-Verbindung endet jetzt auf page=ffbooking-settings. Die bestehende
		// Verbindung laeuft weiter, erst ein erneutes Verbinden braucht die neue Adresse in der Cloud Console.
		if ( '' !== (string) ffbooking_get_setting( 'google_client_id' ) ) {
			update_option( self::REDIRECT_NOTICE_OPTION, 1, true );
		}

		return true;
	}

	/**
	 * Benennt eine Tabelle um. Geht das nicht, legt sie eine Kopie an und laesst das Original stehen.
	 *
	 * @param string $old Bisheriger Name mit Praefix.
	 * @param string $new Neuer Name mit Praefix.
	 * @return true|WP_Error Fehler mit Code und Daten, ohne uebersetzten Text.
	 */
	protected static function move_table( $old, $new ) {
		global $wpdb;

		// phpcs:disable WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Eigene Tabellen, Namen aus $wpdb->prefix und festem Text.
		if ( ! self::table_exists( $old ) ) {
			return true; // Nichts zu uebernehmen, dbDelta legt die neue Tabelle an.
		}

		$suppress = $wpdb->suppress_errors();

		try {
			if ( self::table_exists( $new ) ) {
				$rows = (int) $wpdb->get_var( "SELECT COUNT(*) FROM `{$new}`" );
				if ( $rows > 0 ) {
					return new WP_Error( 'table_exists', '', compact( 'old', 'new', 'rows' ) );
				}
				// Leere neue Tabelle, etwa aus einem abgebrochenen Versuch: entfernen, dann umbenennen.
				if ( false === $wpdb->query( "DROP TABLE `{$new}`" ) ) {
					return new WP_Error( 'drop_failed', '', array( 'new' => $new, 'error' => $wpdb->last_error ) );
				}
			}

			// RENAME liefert bei Erfolg 0, bei einem Fehler false.
			if ( false !== $wpdb->query( "RENAME TABLE `{$old}` TO `{$new}`" ) ) {
				return true;
			}
			$rename_error = $wpdb->last_error;

			// Umbenennen nicht erlaubt: Kopie anlegen und fuellen.
			$created = $wpdb->query( "CREATE TABLE `{$new}` LIKE `{$old}`" );
			$copied  = false === $created ? false : $wpdb->query( "INSERT INTO `{$new}` SELECT * FROM `{$old}`" );
			if ( false === $created || false === $copied ) {
				$copy_error = $wpdb->last_error;
				if ( false !== $created ) {
					$wpdb->query( "DROP TABLE IF EXISTS `{$new}`" );
				}
				return new WP_Error( 'copy_failed', '', compact( 'old', 'new', 'rename_error', 'copy_error' ) );
			}

			$old_rows = (int) $wpdb->get_var( "SELECT COUNT(*) FROM `{$old}`" );
			$new_rows = (int) $wpdb->get_var( "SELECT COUNT(*) FROM `{$new}`" );
			if ( $old_rows !== $new_rows ) {
				$wpdb->query( "DROP TABLE IF EXISTS `{$new}`" );
				return new WP_Error( 'copy_incomplete', '', compact( 'old', 'new', 'old_rows', 'new_rows' ) );
			}

			return true;
		} finally {
			$wpdb->suppress_errors( $suppress );
		}
		// phpcs:enable
	}

	/**
	 * Gibt es die Tabelle?
	 *
	 * @param string $table Name mit Praefix.
	 * @return bool
	 */
	protected static function table_exists( $table ) {
		global $wpdb;
		return null !== $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $table ) ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
	}

	/**
	 * Spalten, die Schema 6 (Version 1.9.0) und Schema 7 (Version 1.10) brauchen und die nach dem Update fehlen.
	 *
	 * @return string[] Eintraege der Form tabelle.spalte, leer, wenn alles da ist.
	 */
	public static function missing_columns() {
		global $wpdb;

		$needed = array(
			self::table_event_types() => array( 'mail_texts', 'mail_language', 'reminder_minutes', 'allow_reschedule', 'allow_switch_to', 'requires_approval', 'hold_hours', 'followup_minutes' ),
			self::table_bookings()    => array( 'reminder_at', 'reminder_state', 'brevo_reminder_id', 'ics_sequence', 'rescheduled_from', 'rescheduled_at', 'cancel_message', 'cancelled_by', 'operator_token', 'google_calendar_id', 'hold_until', 'confirmed_at', 'created_by', 'followup_at', 'followup_state', 'brevo_off' ),
		);
		$suppress = method_exists( $wpdb, 'suppress_errors' ) ? $wpdb->suppress_errors() : null;
		$have     = array(
			self::table_event_types() => (array) $wpdb->get_col( "SHOW COLUMNS FROM {$wpdb->prefix}ffbooking_event_types", 0 ), // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- eigene Tabelle, nur beim Update.
			self::table_bookings()    => (array) $wpdb->get_col( "SHOW COLUMNS FROM {$wpdb->prefix}ffbooking_bookings", 0 ), // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- eigene Tabelle, nur beim Update.
		);
		if ( null !== $suppress ) {
			$wpdb->suppress_errors( $suppress );
		}

		$missing = array();
		foreach ( $needed as $table => $columns ) {
			foreach ( array_diff( $columns, $have[ $table ] ) as $column ) {
				$missing[] = $table . '.' . $column;
			}
		}

		return $missing;
	}

	/**
	 * Merkt sich, woran Umstellung oder Anlegen gescheitert ist, fuer den Hinweis im Backend.
	 *
	 * @param string   $option Name der Option.
	 * @param WP_Error $error  Fehler aus move_table() oder create_tables().
	 */
	protected static function remember_error( $option, $error ) {
		$stored = array(
			'code' => $error->get_error_code(),
			'data' => (array) $error->get_error_data(),
		);
		if ( get_option( $option ) !== $stored ) {
			update_option( $option, $stored, true );
		}
	}

	/**
	 * Gescheitertes Anlegen der Tabellen, falls eines ansteht.
	 *
	 * @return array|null code und data, sonst null.
	 */
	public static function install_error() {
		$error = get_option( self::INSTALL_ERROR_OPTION );
		return is_array( $error ) && ! empty( $error['code'] ) ? $error : null;
	}

	/**
	 * Gescheiterte Umstellung, falls eine ansteht.
	 *
	 * @return array|null code und data, sonst null.
	 */
	public static function migration_error() {
		$error = get_option( self::MIGRATION_ERROR_OPTION );
		return is_array( $error ) && ! empty( $error['code'] ) ? $error : null;
	}

	/**
	 * Hinweise im Backend: gescheiterte Umstellung, geaenderte Weiterleitungs-URI.
	 */
	public static function admin_notices() {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}

		$error = self::migration_error();
		if ( $error ) {
			global $wpdb;
			echo '<div class="notice notice-error"><p><strong>' . esc_html__( 'Fines Finest Booking: the database tables could not be renamed for version 1.3.0.', 'fines-finest-booking' ) . '</strong><br>' . esc_html( self::describe_migration_error( $error ) ) . '</p><p>';
			echo esc_html(
				sprintf(
					/* translators: 1: old table name, 2: new table name, 3: old table name, 4: new table name */
					__( 'Nothing was deleted. The plugin tries again on every page load. Until it succeeds, bookings are not available. If your database user may not rename tables, rename them yourself: %1$s to %2$s and %3$s to %4$s.', 'fines-finest-booking' ),
					$wpdb->prefix . 'ffb_event_types',
					self::table_event_types(),
					$wpdb->prefix . 'ffb_bookings',
					self::table_bookings()
				)
			);
			echo '</p></div>';
		}

		$install_error = self::install_error();
		if ( $install_error ) {
			$data    = array_merge(
				array(
					'missing' => array(),
					'error'   => '',
				),
				$install_error['data']
			);
			$missing = implode( ', ', array_map( 'strval', (array) $data['missing'] ) );
			$columns = 'columns_missing' === $install_error['code'];
			echo '<div class="notice notice-error"><p><strong>' . ( $columns ? esc_html__( 'Fines Finest Booking: the database tables could not be updated for this version.', 'fines-finest-booking' ) : esc_html__( 'Fines Finest Booking: the database tables could not be created.', 'fines-finest-booking' ) ) . '</strong><br>';
			/* translators: %s: comma-separated names of tables or columns */
			echo esc_html( sprintf( __( 'Missing: %s.', 'fines-finest-booking' ), $missing ) );
			if ( '' !== (string) $data['error'] ) {
				/* translators: %s: error message of the database */
				echo ' ' . esc_html( sprintf( __( 'The database says: %s', 'fines-finest-booking' ), (string) $data['error'] ) );
			}
			echo '</p><p>' . ( $columns ? esc_html__( 'Nothing was deleted. The plugin tries again on every page load. Until it succeeds, bookings are not available. Please check that the database user of this website may change tables, or ask your host.', 'fines-finest-booking' ) : esc_html__( 'The plugin tries again on every page load. Until it succeeds, bookings are not available. Please check that the database user of this website may create tables, or ask your host.', 'fines-finest-booking' ) ) . '</p></div>';
		}

		if ( get_option( self::REDIRECT_NOTICE_OPTION ) ) {
			$dismiss = wp_nonce_url( admin_url( 'admin.php?page=ffbooking-settings&ffbooking_do=dismiss_redirect_notice' ), 'ffbooking_dismiss_redirect_notice' );
			echo '<div class="notice notice-warning"><p>';
			echo wp_kses(
				sprintf(
					/* translators: %s: redirect URI in code formatting */
					__( 'Fines Finest Booking 1.3.0 changed the redirect URI of the Google connection to %s. The current connection keeps working. Before you connect Google again, add this address in the Google Cloud Console under the OAuth client.', 'fines-finest-booking' ),
					'<code>' . esc_html( FFBooking_Google::redirect_uri() ) . '</code>'
				),
				array( 'code' => array() )
			);
			echo ' <a href="' . esc_url( $dismiss ) . '">' . esc_html__( 'Understood, hide this notice', 'fines-finest-booking' ) . '</a></p></div>';
		}
	}

	/**
	 * Uebersetzt den gespeicherten Fehler in einen Satz.
	 *
	 * @param array $error code und data.
	 * @return string
	 */
	protected static function describe_migration_error( $error ) {
		$d = array_merge(
			array(
				'old'          => '',
				'new'          => '',
				'rows'         => 0,
				'error'        => '',
				'rename_error' => '',
				'copy_error'   => '',
				'old_rows'     => 0,
				'new_rows'     => 0,
			),
			$error['data']
		);

		switch ( $error['code'] ) {
			case 'table_exists':
				/* translators: 1: new table name, 2: number of rows, 3: old table name */
				return sprintf( __( 'The table %1$s already exists and holds %2$d rows, so %3$s cannot be renamed. Remove or rename %1$s by hand.', 'fines-finest-booking' ), $d['new'], $d['rows'], $d['old'] );
			case 'drop_failed':
				/* translators: 1: table name, 2: database error */
				return sprintf( __( 'The empty table %1$s could not be removed: %2$s', 'fines-finest-booking' ), $d['new'], $d['error'] );
			case 'copy_failed':
				/* translators: 1: old table name, 2: new table name, 3: error when renaming, 4: error when copying */
				return sprintf( __( 'The table %1$s could not be renamed to %2$s (%3$s) and could not be copied either (%4$s).', 'fines-finest-booking' ), $d['old'], $d['new'], $d['rename_error'], $d['copy_error'] );
			case 'copy_incomplete':
				/* translators: 1: old table name, 2: new table name, 3: rows copied, 4: rows expected */
				return sprintf( __( 'Copying %1$s to %2$s was incomplete: %3$d rows instead of %4$d. The copy was removed, the original is untouched.', 'fines-finest-booking' ), $d['old'], $d['new'], $d['new_rows'], $d['old_rows'] );
		}

		return (string) $error['code'];
	}

	/**
	 * Legt die Tabellen an bzw. aktualisiert sie und prueft danach, ob Termintypen und Buchungen da sind.
	 *
	 * Datenbankfehler werden hier nicht ausgegeben, auch nicht mit WP_DEBUG. Eine Ausgabe
	 * waehrend der Aktivierung meldet WordPress als unerwartete Ausgabe. Der Fehler steht
	 * stattdessen im Rueckgabewert.
	 *
	 * @return true|WP_Error Fehler mit Code tables_missing und den Daten missing und error.
	 */
	public static function create_tables() {
		global $wpdb;

		if ( ! function_exists( 'dbDelta' ) ) {
			require_once ABSPATH . 'wp-admin/includes/upgrade.php';
		}

		$charset = $wpdb->get_charset_collate();
		$types   = self::table_event_types();
		$books   = self::table_bookings();
		$history = self::table_history();

		$sql_types = "CREATE TABLE {$types} (
			id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
			slug varchar(100) NOT NULL DEFAULT '',
			title varchar(200) NOT NULL DEFAULT '',
			description text NULL,
			duration smallint(5) unsigned NOT NULL DEFAULT 30,
			slot_step smallint(5) unsigned NOT NULL DEFAULT 30,
			buffer_before smallint(5) unsigned NOT NULL DEFAULT 0,
			buffer_after smallint(5) unsigned NOT NULL DEFAULT 15,
			min_notice int(10) unsigned NOT NULL DEFAULT 720,
			max_days smallint(5) unsigned NOT NULL DEFAULT 45,
			daily_limit smallint(5) unsigned NOT NULL DEFAULT 0,
			location varchar(20) NOT NULL DEFAULT 'meet',
			location_note varchar(255) NOT NULL DEFAULT '',
			calendar_title varchar(255) NOT NULL DEFAULT '',
			calendar_buffers tinyint(1) NOT NULL DEFAULT 0,
			availability longtext NULL,
			blackouts text NULL,
			questions longtext NULL,
			mail_texts longtext NULL,
			mail_language varchar(10) NOT NULL DEFAULT '',
			reminder_minutes int(10) unsigned NOT NULL DEFAULT 1440,
			allow_reschedule tinyint(1) NOT NULL DEFAULT 1,
			allow_switch_to tinyint(1) NOT NULL DEFAULT 1,
			requires_approval tinyint(1) NOT NULL DEFAULT 0,
			hold_hours smallint(5) unsigned NOT NULL DEFAULT 72,
			followup_minutes int(10) unsigned NOT NULL DEFAULT 1440,
			active tinyint(1) NOT NULL DEFAULT 1,
			sort_order smallint(5) NOT NULL DEFAULT 0,
			created_at datetime NOT NULL DEFAULT '0000-00-00 00:00:00',
			PRIMARY KEY  (id),
			UNIQUE KEY slug (slug),
			KEY active (active)
		) {$charset};";

		$sql_books = "CREATE TABLE {$books} (
			id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
			event_type_id bigint(20) unsigned NOT NULL DEFAULT 0,
			start_utc datetime NOT NULL DEFAULT '0000-00-00 00:00:00',
			end_utc datetime NOT NULL DEFAULT '0000-00-00 00:00:00',
			name varchar(200) NOT NULL DEFAULT '',
			email varchar(200) NOT NULL DEFAULT '',
			phone varchar(60) NOT NULL DEFAULT '',
			answers longtext NULL,
			status varchar(20) NOT NULL DEFAULT 'confirmed',
			google_event_id varchar(255) NOT NULL DEFAULT '',
			google_before_id varchar(255) NOT NULL DEFAULT '',
			google_after_id varchar(255) NOT NULL DEFAULT '',
			google_calendar_id varchar(255) NOT NULL DEFAULT '',
			meet_url varchar(255) NOT NULL DEFAULT '',
			token varchar(64) NOT NULL DEFAULT '',
			source varchar(190) NOT NULL DEFAULT '',
			consent_at datetime NULL,
			reminder_sent tinyint(1) NOT NULL DEFAULT 0,
			reminder_at datetime NULL,
			reminder_state varchar(20) NOT NULL DEFAULT '',
			brevo_reminder_id varchar(190) NOT NULL DEFAULT '',
			ics_sequence int(10) unsigned NOT NULL DEFAULT 0,
			rescheduled_from varchar(255) NOT NULL DEFAULT '',
			rescheduled_at datetime NULL,
			cancel_message text NULL,
			cancelled_by varchar(20) NOT NULL DEFAULT '',
			operator_token varchar(64) NOT NULL DEFAULT '',
			hold_until datetime NULL,
			confirmed_at datetime NULL,
			created_by bigint(20) unsigned NOT NULL DEFAULT 0,
			followup_at datetime NULL,
			followup_state varchar(20) NOT NULL DEFAULT '',
			brevo_off tinyint(1) NOT NULL DEFAULT 0,
			created_at datetime NOT NULL DEFAULT '0000-00-00 00:00:00',
			PRIMARY KEY  (id),
			KEY start_utc (start_utc),
			KEY status (status),
			KEY email (email),
			KEY token (token),
			KEY event_type_id (event_type_id),
			KEY reminder (reminder_state,reminder_at),
			KEY operator_token (operator_token),
			KEY hold (status,hold_until),
			KEY followup (followup_state,followup_at)
		) {$charset};";

		$sql_history = "CREATE TABLE {$history} (
			id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
			booking_id bigint(20) unsigned NOT NULL DEFAULT 0,
			created_at datetime NOT NULL DEFAULT '0000-00-00 00:00:00',
			event varchar(40) NOT NULL DEFAULT '',
			actor varchar(20) NOT NULL DEFAULT '',
			detail text NULL,
			PRIMARY KEY  (id),
			KEY booking_id (booking_id)
		) {$charset};";

		$suppress = $wpdb->suppress_errors();
		$db_error = '';
		$missing  = array();

		foreach ( array( $types => $sql_types, $books => $sql_books ) as $table => $sql ) {
			$wpdb->last_error = '';
			dbDelta( $sql );
			// Die Meldung der Datenbank jetzt festhalten, die naechste Abfrage leert sie.
			$last_error = (string) $wpdb->last_error;
			if ( ! self::table_exists( $table ) ) {
				$missing[] = $table;
				if ( '' === $db_error ) {
					$db_error = $last_error;
				}
			}
		}

		// Der Verlauf ist Beiwerk: Laesst sich seine Tabelle nicht anlegen, laufen die Buchungen trotzdem.
		// Darum steht sie nicht in $missing. Wer in den Verlauf schreibt, muss mit einer fehlenden Tabelle rechnen.
		dbDelta( $sql_history );

		$wpdb->suppress_errors( $suppress );

		if ( $missing ) {
			return new WP_Error(
				'tables_missing',
				'',
				array(
					'missing' => $missing,
					'error'   => $db_error,
				)
			);
		}

		return true;
	}

	/**
	 * Legt beim ersten Aktivieren einen neutralen Beispiel-Termintyp an.
	 */
	public static function seed_defaults() {
		global $wpdb;

		if ( ! self::table_exists( self::table_event_types() ) ) {
			return;
		}

		$count = (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->prefix}ffbooking_event_types" ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- eigene Tabelle, laeuft nur bei der Aktivierung.

		if ( $count > 0 ) {
			return;
		}

		$availability = array(
			'1' => array( array( '09:00', '12:00' ), array( '14:00', '17:00' ) ),
			'2' => array( array( '09:00', '12:00' ), array( '14:00', '17:00' ) ),
			'3' => array( array( '09:00', '12:00' ), array( '14:00', '17:00' ) ),
			'4' => array( array( '09:00', '12:00' ), array( '14:00', '17:00' ) ),
			'5' => array( array( '09:00', '13:00' ) ),
			'6' => array(),
			'7' => array(),
		);

		$questions = array(
			array(
				'key'      => 'anliegen',
				'label'    => __( 'What would you like to talk about?', 'fines-finest-booking' ),
				'type'     => 'textarea',
				'required' => 0,
			),
		);

		$title = __( 'Intro call', 'fines-finest-booking' );

		$wpdb->insert( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			self::table_event_types(),
			array(
				'slug'          => sanitize_title( $title ),
				'title'         => $title,
				'description'   => '',
				'duration'      => 30,
				'slot_step'     => 30,
				'buffer_before' => 0,
				'buffer_after'  => 15,
				'min_notice'    => 720,
				'max_days'      => 45,
				'daily_limit'   => 0,
				'location'      => 'meet',
				'location_note' => '',
				'availability'  => wp_json_encode( $availability ),
				'blackouts'     => wp_json_encode( array() ),
				'questions'     => wp_json_encode( $questions ),
				'active'        => 1,
				'sort_order'    => 0,
				'created_at'    => current_time( 'mysql', true ),
			),
			array( '%s', '%s', '%s', '%d', '%d', '%d', '%d', '%d', '%d', '%d', '%s', '%s', '%s', '%s', '%s', '%d', '%d', '%s' )
		);
	}
}
