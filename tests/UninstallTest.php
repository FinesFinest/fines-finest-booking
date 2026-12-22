<?php
/**
 * Pruefbericht Nr. 13: Mit dem Haken "alles loeschen" bleibt nach der Deinstallation nichts zurueck.
 *
 * Der Test sammelt die Optionsnamen aus dem Code selbst. Kommt eine neue Option dazu und fehlt sie
 * in uninstall.php, wird er rot.
 *
 * @package FinesFinestBooking
 */

use PHPUnit\Framework\TestCase;

class UninstallTest extends TestCase {

	/**
	 * Ordner fuer den Upload-Ersatz.
	 *
	 * @var string
	 */
	protected $dir = '';

	protected function setUp(): void {
		$GLOBALS['wpdb']                                 = new FFBooking_Fake_Wpdb();
		$GLOBALS['ffbooking_test_options']               = array();
		$GLOBALS['ffbooking_test_site_transients_gone']  = array();
		$GLOBALS['ffbooking_test_cleared_hooks']         = array();
		$this->dir                                       = sys_get_temp_dir() . '/ffbooking-uninstall-' . uniqid();
		mkdir( $this->dir . '/ffb-tmp', 0777, true );
		$GLOBALS['ffbooking_test_upload_basedir'] = $this->dir;
	}

	protected function tearDown(): void {
		unset( $GLOBALS['wpdb'], $GLOBALS['ffbooking_test_upload_basedir'] );
		$GLOBALS['ffbooking_test_options'] = array();
		foreach ( array( '/ffb-tmp/.htaccess', '/ffb-tmp/invite.ics' ) as $file ) {
			if ( is_file( $this->dir . $file ) ) {
				unlink( $this->dir . $file );
			}
		}
		if ( is_dir( $this->dir . '/ffb-tmp' ) ) {
			rmdir( $this->dir . '/ffb-tmp' );
		}
		if ( is_dir( $this->dir ) ) {
			rmdir( $this->dir );
		}
	}

	/**
	 * Alle festen Optionsnamen, die der Code liest oder schreibt.
	 *
	 * @return string[]
	 */
	private function option_names() {
		$names = array();
		$files = array_merge( glob( ABSPATH . 'includes/*.php' ), array( ABSPATH . 'fines-finest-booking.php' ) );
		foreach ( $files as $file ) {
			$code = file_get_contents( $file );
			if ( preg_match_all( "/\b(?:get|update|add|delete)_option\(\s*'(ffbooking_[a-z0-9_]+)'/", $code, $m ) ) {
				$names = array_merge( $names, $m[1] );
			}
			if ( preg_match_all( "/const\s+[A-Z_]*OPTION[A-Z_]*\s*=\s*'(ffbooking_[a-z0-9_]+)'/", $code, $m ) ) {
				$names = array_merge( $names, $m[1] );
			}
		}
		$names = array_values( array_unique( $names ) );
		sort( $names );

		return $names;
	}

	private function uninstall() {
		if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
			define( 'WP_UNINSTALL_PLUGIN', 'fines-finest-booking/fines-finest-booking.php' );
		}
		include ABSPATH . 'uninstall.php';
	}

	public function test_alle_optionen_und_dateien_weg() {
		$names = $this->option_names();
		$this->assertContains( 'ffbooking_brevo_templates', $names, 'Die Sammlung findet die Konstanten.' );
		$this->assertContains( 'ffbooking_db_version', $names, 'Die Sammlung findet die festen Namen.' );
		$this->assertGreaterThan( 20, count( $names ) );

		foreach ( $names as $name ) {
			$GLOBALS['ffbooking_test_options'][ $name ] = 'x';
		}
		$GLOBALS['ffbooking_test_options']['ffbooking_settings'] = array( 'delete_on_uninstall' => 1 );
		$GLOBALS['ffbooking_test_options']['fremde_option']      = 'bleibt';
		file_put_contents( $this->dir . '/ffb-tmp/.htaccess', 'deny from all' );
		file_put_contents( $this->dir . '/ffb-tmp/invite.ics', 'BEGIN:VCALENDAR' );

		$this->uninstall();

		$this->assertSame( array( 'fremde_option' ), array_keys( $GLOBALS['ffbooking_test_options'] ), 'Keine Option des Plugins bleibt.' );
		$this->assertContains( 'ffbooking_github_release', $GLOBALS['ffbooking_test_site_transients_gone'], 'Zwischenspeicher des Updaters.' );
		$this->assertFileDoesNotExist( $this->dir . '/ffb-tmp/.htaccess' );
		$this->assertDirectoryDoesNotExist( $this->dir . '/ffb-tmp' );
		$this->assertContains( 'ffbooking_send_reminders', $GLOBALS['ffbooking_test_cleared_hooks'] );

		$drops = array_filter( $GLOBALS['wpdb']->queries, function ( $q ) { return 0 === strpos( $q, 'DROP TABLE' ); } );
		$this->assertCount( 5, $drops );
		$this->assertContains( 'DROP TABLE IF EXISTS wp_ffbooking_history', $drops, 'Der Verlauf geht mit (ab Schema 7).' );
	}

	public function test_ohne_haken_bleibt_alles() {
		$GLOBALS['ffbooking_test_options'] = array(
			'ffbooking_settings'        => array( 'delete_on_uninstall' => 0 ),
			'ffbooking_brevo_templates' => array( 'global' => array( 'reminder' => 12 ) ),
		);
		file_put_contents( $this->dir . '/ffb-tmp/.htaccess', 'deny from all' );

		$this->uninstall();

		$this->assertCount( 2, $GLOBALS['ffbooking_test_options'] );
		$this->assertFileExists( $this->dir . '/ffb-tmp/.htaccess' );
		$this->assertSame( array(), $GLOBALS['wpdb']->queries );
	}
}
