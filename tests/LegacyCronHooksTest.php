<?php
/**
 * Die alten Cron-Hooks ffb_send_reminders und ffb_cleanup verschwinden im Upgrade, auch auf Seiten,
 * deren Umstellung schon lief.
 *
 * @package FinesFinestBooking
 */

use PHPUnit\Framework\TestCase;

if ( ! defined( 'FFBOOKING_DB_VERSION' ) ) {
	define( 'FFBOOKING_DB_VERSION', 6 );
}

class LegacyCronHooksTest extends TestCase {

	protected function setUp(): void {
		$GLOBALS['ffbooking_test_options']       = array();
		$GLOBALS['ffbooking_test_cleared_hooks'] = array();
	}

	protected function tearDown(): void {
		unset( $GLOBALS['ffbooking_test_cleared_hooks'], $GLOBALS['wpdb'], $GLOBALS['ffbooking_test_dbdelta'] );
		$GLOBALS['ffbooking_test_options'] = array();
	}

	public function test_upgrade_raeumt_die_alten_cron_hooks_auch_bei_laufender_umstellung_auf() {
		require_once __DIR__ . '/RestpunkteServerInstallTest.php';

		$GLOBALS['wpdb']                   = new FFBooking_Install_Wpdb();
		$GLOBALS['ffbooking_test_dbdelta'] = array();
		// Stand der Live-Seite: Schema 6, Spaltenstand 1, Umstellung lief schon.
		update_option( 'ffbooking_db_version', 6 );
		update_option( FFBooking_Install::REVISION_OPTION, 1 );

		$this->assertTrue( FFBooking_Install::maybe_upgrade( true ) );

		$this->assertContains( 'ffb_send_reminders', $GLOBALS['ffbooking_test_cleared_hooks'] );
		$this->assertContains( 'ffb_cleanup', $GLOBALS['ffbooking_test_cleared_hooks'] );
		$this->assertSame( FFBooking_Install::SCHEMA_REVISION, get_option( FFBooking_Install::REVISION_OPTION ) );
	}

	public function test_aktueller_stand_raeumt_nicht_bei_jedem_aufruf_auf() {
		require_once __DIR__ . '/RestpunkteServerInstallTest.php';

		$GLOBALS['wpdb'] = new FFBooking_Install_Wpdb();
		update_option( 'ffbooking_db_version', 6 );
		update_option( FFBooking_Install::REVISION_OPTION, FFBooking_Install::SCHEMA_REVISION );

		$this->assertTrue( FFBooking_Install::maybe_upgrade( true ) );

		$this->assertSame( array(), $GLOBALS['ffbooking_test_cleared_hooks'] );
	}
}
