<?php
/**
 * Tests fuer die Mails bei gestoerter Google-Verbindung (BP-20, Entscheidung Fine 01.12.2026):
 * erste Mail, eine Erinnerung nach drei Tagen, solange die Verbindung kaputt ist,
 * und eine Entwarnung, sobald sie wieder laeuft.
 *
 * Die Tests gehen den ganzen Weg ueber record_error() und record_success() bis wp_mail().
 *
 * @package FinesFinestBooking
 */

use PHPUnit\Framework\TestCase;

class GoogleAlertMailTest extends TestCase {

	protected function setUp(): void {
		$GLOBALS['ffbooking_test_options'] = array(
			'date_format'           => 'd.m.Y',
			'time_format'           => 'H:i',
			'admin_email'           => 'fine@example.com',
			FFBooking_Google::OPTION => array(
				'refresh_token' => 'r',
				'account'       => 'fine@example.com',
			),
		);
		$GLOBALS['ffbooking_test_race']    = array();
		$GLOBALS['ffbooking_test_filters'] = array();
		$GLOBALS['ffbooking_test_mails']   = array();
		unset( $GLOBALS['ffbooking_test_mail'], $GLOBALS['ffbooking_test_mail_fail'] );
	}

	protected function tearDown(): void {
		$GLOBALS['ffbooking_test_filters'] = array();
		unset( $GLOBALS['ffbooking_test_mail_fail'] );
	}

	/**
	 * Der Fehler, mit dem Google ab dem 15.11.2026 auf fines-finest.com antwortete.
	 */
	private function abgelaufen() {
		return new WP_Error(
			'ffbooking_google_http_400',
			'Google API (400): Token has been expired or revoked.',
			array(
				'status'  => 400,
				'oauth'   => 'invalid_grant',
				'reason'  => '',
				'message' => 'Token has been expired or revoked.',
			)
		);
	}

	private function ausfall() {
		return new WP_Error( 'ffbooking_google_http_503', 'Google API (503): Backend Error', array( 'status' => 503, 'message' => 'Backend Error' ) );
	}

	private function betreffe() {
		return array_column( $GLOBALS['ffbooking_test_mails'], 'subject' );
	}

	/**
	 * Vorfall so verschieben, als laege die erste Mail $sekunden zurueck.
	 */
	private function zurueckdrehen( $sekunden ) {
		$state           = FFBooking_Google_Alert::state();
		$state['since'] -= $sekunden;
		$state['mailed'] -= $sekunden;
		update_option( FFBooking_Google_Alert::OPTION, $state );
	}

	public function test_erste_mail_beim_ersten_fehler() {
		FFBooking_Google_Alert::record_error( $this->abgelaufen() );

		$this->assertSame( array( '[example.com] Google Calendar disconnected: nobody can book' ), $this->betreffe() );
		$this->assertSame( 'fine@example.com', $GLOBALS['ffbooking_test_mails'][0]['to'] );

		$body = $GLOBALS['ffbooking_test_mails'][0]['body'];
		$this->assertStringContainsString( 'Interrupted since', $body );
		$this->assertStringContainsString( 'Token has been expired or revoked.', $body );
		$this->assertStringContainsString( 'choose the account fine@example.com', $body );
		$this->assertStringContainsString( 'https://example.com/wp-admin/admin.php?page=ffbooking-settings#ffb-google', $body );

		$state = FFBooking_Google_Alert::state();
		$this->assertGreaterThan( 0, $state['mailed'] );
		$this->assertSame( 1, $state['delivered'] );
	}

	public function test_weitere_fehler_ohne_weitere_mail() {
		for ( $i = 0; $i < 50; $i++ ) {
			FFBooking_Google_Alert::record_error( $this->abgelaufen() );
		}

		$this->assertCount( 1, $GLOBALS['ffbooking_test_mails'] );
		$this->assertSame( 50, FFBooking_Google_Alert::state()['count'] );
	}

	public function test_vor_drei_tagen_keine_erinnerung() {
		FFBooking_Google_Alert::record_error( $this->abgelaufen() );
		$this->zurueckdrehen( 3 * DAY_IN_SECONDS - HOUR_IN_SECONDS );

		FFBooking_Google_Alert::record_error( $this->abgelaufen() );

		$this->assertCount( 1, $GLOBALS['ffbooking_test_mails'] );
	}

	public function test_erinnerung_nach_drei_tagen_genau_einmal() {
		FFBooking_Google_Alert::record_error( $this->abgelaufen() );
		$this->zurueckdrehen( 3 * DAY_IN_SECONDS );

		FFBooking_Google_Alert::record_error( $this->abgelaufen() );

		$this->assertSame(
			array(
				'[example.com] Google Calendar disconnected: nobody can book',
				'Reminder: [example.com] Google Calendar disconnected: nobody can book',
			),
			$this->betreffe()
		);
		$this->assertGreaterThan( 0, FFBooking_Google_Alert::state()['reminded'] );

		// Auch Wochen spaeter keine zweite Erinnerung.
		$this->zurueckdrehen( 30 * DAY_IN_SECONDS );
		FFBooking_Google_Alert::record_error( $this->abgelaufen() );

		$this->assertCount( 2, $GLOBALS['ffbooking_test_mails'] );
	}

	public function test_erinnerung_per_filter_abschaltbar() {
		$GLOBALS['ffbooking_test_filters']['ffbooking_google_alert_reminder'] = 0;

		FFBooking_Google_Alert::record_error( $this->abgelaufen() );
		$this->zurueckdrehen( 10 * DAY_IN_SECONDS );
		FFBooking_Google_Alert::record_error( $this->abgelaufen() );

		$this->assertCount( 1, $GLOBALS['ffbooking_test_mails'] );
	}

	public function test_entwarnung_wenn_die_verbindung_wieder_laeuft() {
		FFBooking_Google_Alert::record_error( $this->abgelaufen() );
		$seit = FFBooking_Google_Alert::format_time( FFBooking_Google_Alert::state()['since'] );

		FFBooking_Google_Alert::record_success();

		$this->assertNull( FFBooking_Google_Alert::state() );
		$this->assertSame( '[example.com] Google Calendar works again', $this->betreffe()[1] );
		$this->assertStringContainsString( 'The interruption began on ' . $seit . '.', $GLOBALS['ffbooking_test_mails'][1]['body'] );
		$this->assertStringContainsString( 'Please check whether someone wanted to book in the meantime.', $GLOBALS['ffbooking_test_mails'][1]['body'] );
	}

	public function test_entwarnung_auch_nach_der_erinnerung_nur_einmal() {
		FFBooking_Google_Alert::record_error( $this->abgelaufen() );
		$this->zurueckdrehen( 3 * DAY_IN_SECONDS );
		FFBooking_Google_Alert::record_error( $this->abgelaufen() );

		FFBooking_Google_Alert::record_success();
		FFBooking_Google_Alert::record_success();

		$this->assertCount( 3, $GLOBALS['ffbooking_test_mails'] );
		$this->assertSame( '[example.com] Google Calendar works again', $this->betreffe()[2] );
	}

	public function test_entwarnung_per_filter_abschaltbar() {
		$GLOBALS['ffbooking_test_filters']['ffbooking_google_alert_all_clear'] = false;

		FFBooking_Google_Alert::record_error( $this->abgelaufen() );
		FFBooking_Google_Alert::record_success();

		$this->assertCount( 1, $GLOBALS['ffbooking_test_mails'] );
		$this->assertNull( FFBooking_Google_Alert::state() );
	}

	/**
	 * Kam die Warnung nie an, waere eine Entwarnung nur verwirrend.
	 */
	public function test_keine_entwarnung_wenn_die_warnung_scheiterte() {
		$GLOBALS['ffbooking_test_mail_fail'] = true;
		FFBooking_Google_Alert::record_error( $this->abgelaufen() );

		$state = FFBooking_Google_Alert::state();
		$this->assertSame( 1, $state['mail_failed'] );
		$this->assertSame( 0, $state['delivered'] );
		$this->assertStringContainsString( 'could not be sent', get_option( 'ffbooking_google_log' )[0]['text'] );

		unset( $GLOBALS['ffbooking_test_mail_fail'] );
		FFBooking_Google_Alert::record_success();

		$this->assertSame( array(), $GLOBALS['ffbooking_test_mails'] );
	}

	public function test_entwarnung_wenn_nur_die_erinnerung_ankam() {
		$GLOBALS['ffbooking_test_mail_fail'] = true;
		FFBooking_Google_Alert::record_error( $this->abgelaufen() );
		unset( $GLOBALS['ffbooking_test_mail_fail'] );

		$this->zurueckdrehen( 3 * DAY_IN_SECONDS );
		FFBooking_Google_Alert::record_error( $this->abgelaufen() );
		FFBooking_Google_Alert::record_success();

		$this->assertSame(
			array(
				'Reminder: [example.com] Google Calendar disconnected: nobody can book',
				'[example.com] Google Calendar works again',
			),
			$this->betreffe()
		);
	}

	public function test_kurzer_ausfall_endet_still() {
		FFBooking_Google_Alert::record_error( $this->ausfall() );
		FFBooking_Google_Alert::record_success();

		$this->assertSame( array(), $GLOBALS['ffbooking_test_mails'] );
		$this->assertNull( FFBooking_Google_Alert::state() );
	}

	public function test_langer_ausfall_mail_und_entwarnung() {
		FFBooking_Google_Alert::record_error( $this->ausfall() );

		// Seit sieben Stunden gestoert, der letzte Fehler eine Stunde her.
		$state          = FFBooking_Google_Alert::state();
		$state['since'] = time() - 7 * HOUR_IN_SECONDS;
		$state['last']  = time() - HOUR_IN_SECONDS;
		update_option( FFBooking_Google_Alert::OPTION, $state );

		FFBooking_Google_Alert::record_error( $this->ausfall() );
		FFBooking_Google_Alert::record_success();

		$this->assertSame(
			array(
				'[example.com] Google Calendar has not been answering for hours',
				'[example.com] Google Calendar works again',
			),
			$this->betreffe()
		);
		$this->assertStringNotContainsString( 'How to fix it', $GLOBALS['ffbooking_test_mails'][0]['body'] );
	}

	public function test_langer_ausfall_bekommt_keine_erinnerung() {
		FFBooking_Google_Alert::record_error( $this->ausfall() );
		$state          = FFBooking_Google_Alert::state();
		$state['since'] = time() - 7 * HOUR_IN_SECONDS;
		update_option( FFBooking_Google_Alert::OPTION, $state );
		FFBooking_Google_Alert::record_error( $this->ausfall() );

		$this->zurueckdrehen( 4 * DAY_IN_SECONDS );
		$state         = FFBooking_Google_Alert::state();
		$state['last'] = time();
		update_option( FFBooking_Google_Alert::OPTION, $state );
		FFBooking_Google_Alert::record_error( $this->ausfall() );

		$this->assertCount( 1, $GLOBALS['ffbooking_test_mails'] );
	}

	public function test_wants_all_clear() {
		$this->assertFalse( FFBooking_Google_Alert::wants_all_clear( null ) );
		$this->assertFalse( FFBooking_Google_Alert::wants_all_clear( array( 'kind' => 'expired', 'mailed' => 1, 'delivered' => 0 ) ) );
		$this->assertTrue( FFBooking_Google_Alert::wants_all_clear( array( 'kind' => 'expired', 'mailed' => 1, 'delivered' => 1 ) ) );
	}
}
