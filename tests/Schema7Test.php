<?php
/**
 * Version 1.10, Datenbank Version 7: neue Spalten, Indizes und die Tabelle fuer den Verlauf.
 *
 * Das echte Update mit MySQL laeuft von Hand auf der Testseite. Hier steht, was angelegt und geprueft wird.
 *
 * @package FinesFinestBooking
 */

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/RestpunkteServerInstallTest.php';

/**
 * Fake-Datenbank, in der die Tabelle fuer den Verlauf nie entsteht.
 */
class FFBooking_No_History_Wpdb extends FFBooking_Install_Wpdb {

	public function get_var( $query ) {
		if ( false !== strpos( $query, 'SHOW TABLES' ) && false !== strpos( $query, 'history' ) ) {
			$this->queries[] = $query;
			return null;
		}

		return parent::get_var( $query );
	}
}

class Schema7Test extends TestCase {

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

	public function test_plugin_steht_auf_schema_7_und_bindet_die_neuen_klassen_ein() {
		$main = file_get_contents( ABSPATH . 'fines-finest-booking.php' );
		$this->assertStringContainsString( "define( 'FFBOOKING_DB_VERSION', 7 );", $main );

		foreach ( array( 'history' => 'History', 'requests' => 'Requests', 'manual-admin' => 'Manual_Admin', 'followup' => 'Followup' ) as $file => $class ) {
			$this->assertStringContainsString( "require_once FFBOOKING_DIR . 'includes/class-ffb-$file.php';", $main );
			$this->assertStringContainsString( "FFBooking_$class::init();", $main );
			$this->assertTrue( method_exists( "FFBooking_$class", 'init' ) );
		}
	}

	public function test_spalten_mit_den_werten_fuer_vorhandene_zeilen() {
		$this->assertTrue( FFBooking_Install::create_tables() );
		list( $types, $books, $history ) = $GLOBALS['ffbooking_test_dbdelta'];

		$this->assertStringContainsString( 'requires_approval tinyint(1) NOT NULL DEFAULT 0,', $types );
		$this->assertStringContainsString( 'hold_hours smallint(5) unsigned NOT NULL DEFAULT 72,', $types );
		$this->assertStringContainsString( 'followup_minutes int(10) unsigned NOT NULL DEFAULT 1440,', $types );

		$this->assertStringContainsString( 'hold_until datetime NULL,', $books );
		$this->assertStringContainsString( 'confirmed_at datetime NULL,', $books );
		$this->assertStringContainsString( 'created_by bigint(20) unsigned NOT NULL DEFAULT 0,', $books );
		$this->assertStringContainsString( 'followup_at datetime NULL,', $books );
		$this->assertStringContainsString( "followup_state varchar(20) NOT NULL DEFAULT '',", $books );
		$this->assertStringContainsString( 'brevo_off tinyint(1) NOT NULL DEFAULT 0,', $books );
		$this->assertStringContainsString( 'KEY hold (status,hold_until)', $books );
		$this->assertStringContainsString( 'KEY followup (followup_state,followup_at)', $books );

		$this->assertStringContainsString( 'CREATE TABLE wp_ffbooking_history (', $history );
		foreach ( array( 'booking_id bigint(20)', 'created_at datetime', 'event varchar(40)', 'actor varchar(20)', 'detail text', 'KEY booking_id (booking_id)' ) as $part ) {
			$this->assertStringContainsString( $part, $history );
		}
	}

	public function test_jede_neue_spalte_wird_nach_dem_update_geprueft() {
		foreach ( array( 'hold_until', 'confirmed_at', 'created_by', 'followup_at', 'followup_state', 'brevo_off' ) as $column ) {
			$db              = new FFBooking_Install_Wpdb();
			$db->books       = array_diff( $db->books, array( $column ) );
			$GLOBALS['wpdb'] = $db;
			$this->assertSame( array( 'wp_ffbooking_bookings.' . $column ), FFBooking_Install::missing_columns() );
		}
		foreach ( array( 'requires_approval', 'hold_hours', 'followup_minutes' ) as $column ) {
			$db              = new FFBooking_Install_Wpdb();
			$db->types       = array_diff( $db->types, array( $column ) );
			$GLOBALS['wpdb'] = $db;
			$this->assertSame( array( 'wp_ffbooking_event_types.' . $column ), FFBooking_Install::missing_columns() );
		}
	}

	public function test_ohne_tabelle_fuer_den_verlauf_laufen_die_buchungen() {
		$GLOBALS['wpdb'] = new FFBooking_No_History_Wpdb();
		$this->assertTrue( FFBooking_Install::create_tables() );
	}

	public function test_termintyp_liest_und_speichert_die_neuen_felder() {
		$raw = array(
			'id'           => '1',
			'slug'         => 'x',
			'title'        => 'X',
			'availability' => '[]',
			'blackouts'    => '[]',
			'questions'    => '[]',
		);

		$this->db->row = $raw;
		$event         = FFBooking_Event_Types::get( 1 );
		$this->assertSame( array( 0, 72, 1440 ), array( $event['requires_approval'], $event['hold_hours'], $event['followup_minutes'] ), 'Spalten fehlen noch: Werte ab Werk.' );

		$this->db->row = $raw + array(
			'requires_approval' => '1',
			'hold_hours'        => '24',
			'followup_minutes'  => '120',
		);
		$event         = FFBooking_Event_Types::get( 1 );
		$this->assertSame( array( 1, 24, 120 ), array( $event['requires_approval'], $event['hold_hours'], $event['followup_minutes'] ) );

		$this->assertSame( array(), FFBooking_Event_Types::mail_fields( array( 'title' => 'X' ) ), 'Was nicht mitkommt, bleibt gespeichert.' );
		$this->assertSame(
			array(
				'requires_approval' => 1,
				'hold_hours'        => 720,
				'followup_minutes'  => 1440,
			),
			FFBooking_Event_Types::mail_fields(
				array(
					'requires_approval' => 'on',
					'hold_hours'        => '99999',
					'followup_minutes'  => '-5',
				)
			)
		);
	}
}
