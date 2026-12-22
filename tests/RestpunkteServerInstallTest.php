<?php
/**
 * Restpunkte der Pruefrunde 1.9.0, Datenbank: Spalte google_calendar_id auch fuer Installationen, die schon
 * auf Schema 6 stehen (R2b), Umstellung der Erinnerungen in Mengen-UPDATEs (R3a) und Sperre um das
 * Schema-Upgrade (R3b).
 *
 * @package FinesFinestBooking
 */

use PHPUnit\Framework\TestCase;

if ( ! defined( 'FFBOOKING_DB_VERSION' ) ) {
	define( 'FFBOOKING_DB_VERSION', 6 );
}

if ( ! function_exists( 'dbDelta' ) ) {
	/**
	 * dbDelta der Tests: merkt sich nur, was angelegt werden soll.
	 */
	function dbDelta( $sql ) {
		$GLOBALS['ffbooking_test_dbdelta'][] = $sql;

		return array();
	}
}

/**
 * Fake-Datenbank fuer das Upgrade: Tabellen sind da, Spalten und Sperre einstellbar.
 *
 * lock: Antwort auf GET_LOCK (1 geholt, 0 belegt, null keine Sperren). query_result: Rueckgabe von query().
 */
class FFBooking_Install_Wpdb extends FFBooking_Fake_Wpdb {

	public $lock         = 1;
	public $query_result = 1;
	public $types        = array( 'id', 'mail_texts', 'mail_language', 'reminder_minutes', 'allow_reschedule', 'allow_switch_to', 'requires_approval', 'hold_hours', 'followup_minutes' );
	public $books        = array( 'id', 'reminder_at', 'reminder_state', 'brevo_reminder_id', 'ics_sequence', 'rescheduled_from', 'rescheduled_at', 'cancel_message', 'cancelled_by', 'operator_token', 'google_calendar_id', 'hold_until', 'confirmed_at', 'created_by', 'followup_at', 'followup_state', 'brevo_off' );

	public function get_var( $query ) {
		$this->queries[] = $query;
		if ( false !== strpos( $query, 'GET_LOCK' ) ) {
			return $this->lock;
		}
		if ( false !== strpos( $query, 'SHOW TABLES' ) ) {
			return 'da';
		}

		return null;
	}

	public function get_col( $query, $x = 0 ) {
		$this->queries[] = $query;

		return false !== strpos( $query, 'ffbooking_event_types' ) ? $this->types : $this->books;
	}

	public function query( $query ) {
		$this->queries[] = $query;

		return $this->query_result;
	}

	public function suppress_errors( $suppress = true ) {
		return false;
	}

	public function get_charset_collate() {
		return '';
	}
}

class RestpunkteServerInstallTest extends TestCase {

	/**
	 * Fake-Datenbank.
	 *
	 * @var FFBooking_Install_Wpdb
	 */
	protected $db;

	protected function setUp(): void {
		$this->db                          = new FFBooking_Install_Wpdb();
		$GLOBALS['wpdb']                   = $this->db;
		$GLOBALS['ffbooking_test_options'] = array();
		$GLOBALS['ffbooking_test_dbdelta'] = array();
	}

	protected function tearDown(): void {
		unset( $GLOBALS['wpdb'], $GLOBALS['ffbooking_test_dbdelta'] );
		$GLOBALS['ffbooking_test_options'] = array();
	}

	private function queries( $pattern ) {
		return array_values( preg_grep( $pattern, $this->db->queries ) );
	}

	/*
	 * R2b: Die neue Spalte gehoert zu Schema 6. Eine Installation, die schon auf 6 steht, bekommt sie trotzdem.
	 */

	public function test_r2b_schema_6_ohne_spaltenstand_laeuft_noch_einmal_durch_dbdelta() {
		update_option( 'ffbooking_db_version', 6 );

		$this->assertTrue( FFBooking_Install::maybe_upgrade( true ) );

		$this->assertCount( 3, $GLOBALS['ffbooking_test_dbdelta'], 'Alle Tabellen gehen durch dbDelta, ab Schema 7 auch der Verlauf.' );
		$this->assertStringContainsString( "google_calendar_id varchar(255) NOT NULL DEFAULT ''", $GLOBALS['ffbooking_test_dbdelta'][1] );
		$this->assertSame( FFBooking_Install::SCHEMA_REVISION, get_option( FFBooking_Install::REVISION_OPTION ) );
		$this->assertSame( 6, get_option( 'ffbooking_db_version' ) );
		$this->assertSame( array(), $this->queries( '/^UPDATE /' ), 'Die Erinnerungen sind auf Schema 6 schon umgestellt.' );
	}

	public function test_r2b_fehlt_die_spalte_danach_bleibt_der_stand_alt_und_der_hinweis_nennt_sie() {
		update_option( 'ffbooking_db_version', 6 );
		$this->db->books = array_diff( $this->db->books, array( 'google_calendar_id' ) );

		$this->assertFalse( FFBooking_Install::maybe_upgrade( true ) );

		$this->assertFalse( get_option( FFBooking_Install::REVISION_OPTION ), 'Der naechste Aufruf versucht es erneut.' );
		$error = FFBooking_Install::install_error();
		$this->assertSame( 'columns_missing', $error['code'] );
		$this->assertSame( array( 'wp_ffbooking_bookings.google_calendar_id' ), array_values( $error['data']['missing'] ) );
	}

	public function test_r2b_aktueller_stand_fragt_die_datenbank_nicht() {
		update_option( 'ffbooking_db_version', 6 );
		update_option( FFBooking_Install::REVISION_OPTION, FFBooking_Install::SCHEMA_REVISION );

		$this->assertTrue( FFBooking_Install::maybe_upgrade( true ) );
		$this->assertSame( array(), $this->db->queries );
		$this->assertSame( array(), $GLOBALS['ffbooking_test_dbdelta'] );
	}

	public function test_r2b_update_von_schema_5_legt_die_spalte_an_und_stellt_die_erinnerungen_um() {
		update_option( 'ffbooking_db_version', 5 );

		$this->assertTrue( FFBooking_Install::maybe_upgrade( true ) );

		$this->assertStringContainsString( 'google_calendar_id', $GLOBALS['ffbooking_test_dbdelta'][1] );
		$this->assertNotEmpty( $this->queries( '/^UPDATE wp_ffbooking_bookings SET reminder_state/' ) );
		$this->assertSame( 6, get_option( 'ffbooking_db_version' ) );
		$this->assertSame( FFBooking_Install::SCHEMA_REVISION, get_option( FFBooking_Install::REVISION_OPTION ) );
	}

	public function test_r2b_spalte_steht_in_der_pruefung_und_der_deinstallation() {
		$this->db->books = array( 'id' );
		$this->assertContains( 'wp_ffbooking_bookings.google_calendar_id', FFBooking_Install::missing_columns() );

		$uninstall = file_get_contents( ABSPATH . 'uninstall.php' );
		$this->assertStringContainsString( "delete_option( '" . FFBooking_Install::REVISION_OPTION . "' )", $uninstall );
		$this->assertStringContainsString( "delete_option( '" . FFBooking_Google::PENDING_OPTION . "' )", $uninstall );
	}

	/*
	 * R3a: Die Umstellung laedt keine Buchungen und schreibt nicht Zeile fuer Zeile.
	 */

	public function test_r3a_umstellung_in_mengen_updates_mit_demselben_ergebnis() {
		// Die Fake-Datenbank setzt in prepare() auch Zahlen in Anfuehrungszeichen, das echte wpdb nicht.
		// Zwei Termintypen: 60 Minuten, und 0 (ungueltig, gilt wie in clamp_minutes() als 24 Stunden).
		$this->db->results = array(
			array(
				array(
					'id'               => '1',
					'reminder_minutes' => '60',
				),
				array(
					'id'               => '2',
					'reminder_minutes' => '0',
				),
			),
		);

		$this->assertTrue( FFBooking_Install::migrate_reminders() );

		$this->assertSame( 'SELECT id, reminder_minutes FROM wp_ffbooking_event_types', $this->db->queries[0], 'Gelesen werden nur die Termintypen, keine Buchung.' );
		$this->assertSame( array(), $this->queries( '/SELECT .* FROM wp_ffbooking_bookings/' ) );
		$this->assertSame( array(), $this->db->updates );

		$updates = $this->queries( '/^UPDATE wp_ffbooking_bookings/' );
		$this->assertCount( 6, $updates, 'Zwei je Termintyp, zwei fuer Buchungen ohne Termintyp.' );
		$this->assertSame(
			"UPDATE wp_ffbooking_bookings SET reminder_state = 'sent', reminder_at = IF(start_utc > '1000-01-01 00:00:00', DATE_SUB(start_utc, INTERVAL '60' MINUTE), NULL) WHERE reminder_state = '' AND reminder_sent = 1 AND ( '1' = 0 OR event_type_id = '1' )",
			$updates[0]
		);
		$this->assertSame(
			"UPDATE wp_ffbooking_bookings SET reminder_state = 'open', reminder_at = IF(start_utc > '1000-01-01 00:00:00', DATE_SUB(start_utc, INTERVAL '60' MINUTE), NULL) WHERE reminder_state = '' AND reminder_sent <> 1 AND ( '1' = 0 OR event_type_id = '1' )",
			$updates[1]
		);
		$this->assertStringContainsString( "INTERVAL '1440' MINUTE", $updates[2] );
		$this->assertStringContainsString( "event_type_id = '2'", $updates[2] );
		// Der Rest zuletzt und ohne Bedingung auf den Termintyp: alles, was noch ohne Zustand ist.
		$this->assertSame(
			"UPDATE wp_ffbooking_bookings SET reminder_state = 'open', reminder_at = IF(start_utc > '1000-01-01 00:00:00', DATE_SUB(start_utc, INTERVAL '1440' MINUTE), NULL) WHERE reminder_state = '' AND reminder_sent <> 1 AND ( '0' = 0 OR event_type_id = '0' )",
			$updates[5]
		);

		// Dasselbe Ergebnis wie die Rechnung je Zeile.
		$this->assertSame( array( 'reminder_state' => 'sent', 'reminder_at' => '2026-03-03 08:00:00' ), FFBooking_Install::legacy_reminder_fields( '2026-03-03 09:00:00', 1, 60 ) );
		$this->assertSame( '2026-03-02 09:00:00', FFBooking_Install::legacy_reminder_fields( '2026-03-03 09:00:00', 0, 0 )['reminder_at'] );
	}

	public function test_r3a_umstellung_ist_wiederholbar_und_meldet_fehler() {
		$this->assertTrue( FFBooking_Install::migrate_reminders() );
		$this->assertTrue( FFBooking_Install::migrate_reminders(), 'Ein zweiter Lauf findet nur noch Zeilen ohne Zustand.' );
		foreach ( $this->queries( '/^UPDATE/' ) as $sql ) {
			$this->assertStringContainsString( "WHERE reminder_state = ''", $sql );
		}

		$this->db->query_result = false;
		$this->db->last_error   = '';
		$result                 = FFBooking_Install::migrate_reminders();
		$this->assertInstanceOf( WP_Error::class, $result, 'Scheitert ein UPDATE, bleibt die Schemaversion alt.' );
		$this->assertSame( 'columns_missing', $result->get_error_code() );
	}

	/*
	 * R3b: Nur ein Seitenaufruf stellt um.
	 */

	public function test_r3b_ohne_sperre_wird_uebersprungen() {
		update_option( 'ffbooking_db_version', 5 );
		$this->db->lock = '0'; // Ein anderer Aufruf haelt die Sperre.

		$this->assertFalse( FFBooking_Install::maybe_upgrade( true ) );

		$this->assertSame( array(), $GLOBALS['ffbooking_test_dbdelta'], 'Kein zweites Upgrade nebenher.' );
		$this->assertSame( array(), $this->queries( '/^UPDATE|SHOW COLUMNS|RELEASE_LOCK/' ) );
		$this->assertSame( 5, get_option( 'ffbooking_db_version' ), 'Der naechste Aufruf sieht nach.' );
		$this->assertNull( FFBooking_Install::install_error(), 'Warten ist kein Fehler.' );
	}

	public function test_r3b_sperre_wird_geholt_und_wieder_freigegeben() {
		update_option( 'ffbooking_db_version', 5 );

		$this->assertTrue( FFBooking_Install::maybe_upgrade( true ) );

		$queries = array_values( $this->db->queries );
		$lock    = key( preg_grep( '/GET_LOCK\(\'ffbooking_upgrade_[0-9a-f]{32}\', \'?0\'?\)/', $queries ) );
		$update  = key( preg_grep( '/^UPDATE wp_ffbooking_bookings/', $queries ) );
		$release = key( preg_grep( '/RELEASE_LOCK/', $queries ) );
		$this->assertSame( 0, $lock, 'Zuerst die Sperre, ohne zu warten.' );
		$this->assertTrue( $lock < $update && $update < $release, 'Umgestellt wird zwischen Sperre und Freigabe.' );
	}

	public function test_r3b_sperre_wird_auch_nach_einem_fehler_frei() {
		update_option( 'ffbooking_db_version', 5 );
		$this->db->books = array( 'id' );

		$this->assertFalse( FFBooking_Install::maybe_upgrade( true ) );
		$this->assertCount( 1, $this->queries( '/RELEASE_LOCK/' ) );
	}

	public function test_r3b_datenbank_ohne_sperren_stellt_trotzdem_um() {
		update_option( 'ffbooking_db_version', 5 );
		$this->db->lock = null;

		$this->assertTrue( FFBooking_Install::maybe_upgrade( true ) );
		$this->assertSame( 6, get_option( 'ffbooking_db_version' ) );
		$this->assertSame( array(), $this->queries( '/RELEASE_LOCK/' ), 'Nichts geholt, nichts freizugeben.' );
	}
}
