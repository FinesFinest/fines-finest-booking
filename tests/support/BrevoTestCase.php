<?php
/**
 * Gemeinsame Grundlage fuer Tests rund um Brevo-Vorlagen: Fake-Datenbank, gestellte Antworten
 * von Brevo (siehe wp_remote_request() in tests/BrevoMailsTest.php) und Beispielbuchungen.
 *
 * @package FinesFinestBooking
 */

use PHPUnit\Framework\TestCase;

require_once ABSPATH . 'includes/class-ffb-brevo-mails.php';

/**
 * Fake-Datenbank mit mehreren Antworten fuer get_row() der Reihe nach.
 */
class FFBooking_Rows_Wpdb extends FFBooking_Fake_Wpdb {

	/**
	 * Antworten fuer get_row(), danach gilt $row.
	 *
	 * @var array
	 */
	public $rows = array();

	public function get_row( $query, $output = null ) {
		$this->queries[] = $query;

		return $this->rows ? array_shift( $this->rows ) : $this->row;
	}
}

abstract class FFBooking_Brevo_Test_Case extends TestCase {

	/**
	 * Fake-Datenbank.
	 *
	 * @var FFBooking_Rows_Wpdb
	 */
	protected $db;

	protected function setUp(): void {
		$this->db                             = new FFBooking_Rows_Wpdb();
		$GLOBALS['wpdb']                      = $this->db;
		$GLOBALS['ffbooking_test_options']    = array( 'admin_email' => 'tech@example.com' );
		$GLOBALS['ffbooking_test_transients'] = array();
		$GLOBALS['ffbooking_test_settings']   = array( 'brevo_api_key' => 'xkeysib-test' );
		$GLOBALS['ffbooking_test_filters']    = array();
		$GLOBALS['ffbooking_test_mails']      = array();
		$GLOBALS['ffbooking_test_http']       = array();
		$GLOBALS['ffbooking_test_http_calls'] = array();
		$GLOBALS['ffbooking_test_now']        = $this->utc( '2026-03-01 12:00:00' );
	}

	protected function tearDown(): void {
		unset( $GLOBALS['wpdb'], $GLOBALS['ffbooking_test_now'], $GLOBALS['ffbooking_test_settings'], $GLOBALS['ffbooking_test_filters'], $GLOBALS['ffbooking_test_mails'] );
		$GLOBALS['ffbooking_test_options']    = array();
		$GLOBALS['ffbooking_test_transients'] = array();
		$GLOBALS['ffbooking_test_http']       = array();
		$GLOBALS['ffbooking_test_http_calls'] = array();
	}

	protected function utc( $when ) {
		return ( new DateTimeImmutable( $when, new DateTimeZone( 'UTC' ) ) )->getTimestamp();
	}

	protected function choose( $global = array(), $events = array() ) {
		update_option(
			FFBooking_Brevo_Mails::OPTION,
			array(
				'global' => $global,
				'events' => $events,
			)
		);
	}

	/**
	 * Termintyp-Zeile wie aus der Datenbank.
	 */
	protected function event_row() {
		return array_merge(
			PlaceholdersTest::event(),
			array(
				'mail_texts'   => null,
				'availability' => '[]',
				'blackouts'    => '[]',
				'questions'    => '[]',
			)
		);
	}

	protected function calls() {
		return $GLOBALS['ffbooking_test_http_calls'];
	}

	/**
	 * Buchung mit offener Erinnerung am 2. Maerz 9:00 UTC, also 21 Stunden nach "jetzt".
	 */
	protected function booking( $overrides = array() ) {
		return PlaceholdersTest::booking(
			array_merge(
				array(
					'status'            => 'confirmed',
					'reminder_at'       => '2026-03-02 09:00:00',
					'reminder_state'    => 'open',
					'brevo_reminder_id' => '',
				),
				$overrides
			)
		);
	}

	/**
	 * Betreffzeilen der verschickten Mails.
	 */
	protected function mail_subjects() {
		return array_map(
			static function ( $m ) {
				return $m['subject'];
			},
			$GLOBALS['ffbooking_test_mails']
		);
	}
}

if ( ! function_exists( 'wp_remote_post' ) ) {
	/**
	 * Wie wp_remote_request() der Tests, mit Methode POST. Der Kontakt-Abgleich nutzt wp_remote_post().
	 */
	function wp_remote_post( $url, $args = array() ) {
		$args['method'] = 'POST';

		return wp_remote_request( $url, $args );
	}
}
