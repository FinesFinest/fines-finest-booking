<?php
/**
 * Pruefbericht Nr. 25: Der Hinweis "Erinnerung zu abgesagtem Termin" geht nicht verloren, wenn am selben
 * Tag schon einer rausging.
 *
 * @package FinesFinestBooking
 */

require_once __DIR__ . '/support/BrevoTestCase.php';

class BrevoLateNoticeTest extends FFBooking_Brevo_Test_Case {

	const SUBJECT = 'Reminder for a cancelled appointment may have been sent';

	private function throttle() {
		set_transient( 'ffbooking_tech_' . md5( self::SUBJECT ), time(), DAY_IN_SECONDS );
	}

	public function test_gedrosselter_hinweis_bleibt_in_der_liste() {
		$now = $this->utc( '2026-03-01 12:00:00' );
		update_option( FFBooking_Brevo_Mails::PENDING_OPTION, array( 'm-1' => array( 'booking' => 7, 'at' => $now - 60 ) ) );
		$GLOBALS['ffbooking_test_http'] = array( array( 500, array( 'message' => 'down' ) ) );
		$this->throttle();

		FFBooking_Brevo_Mails::retry_deletes( true );

		$this->assertSame( array(), $GLOBALS['ffbooking_test_mails'], 'Heute ging schon ein Hinweis raus.' );
		$pending = FFBooking_Brevo_Mails::pending();
		$this->assertArrayHasKey( 'm-1', $pending, 'Vorher war der Eintrag weg und niemand erfuhr davon.' );
		$this->assertSame( 1, $pending['m-1']['late'] );

		// Naechster Lauf, die Drossel ist abgelaufen: kein neuer Loeschversuch, aber der Hinweis geht raus.
		$GLOBALS['ffbooking_test_transients'] = array();
		FFBooking_Brevo_Mails::retry_deletes( true );

		$this->assertCount( 1, $this->calls(), 'Nicht noch einmal loeschen: Ein 404 liesse den Eintrag ohne Hinweis verschwinden.' );
		$this->assertCount( 1, $GLOBALS['ffbooking_test_mails'] );
		$this->assertStringContainsString( '#7', $GLOBALS['ffbooking_test_mails'][0]['body'] );
		$this->assertSame( array(), FFBooking_Brevo_Mails::pending() );
	}

	public function test_nach_einer_woche_ohne_hinweis_faellt_der_eintrag_weg() {
		$now = $this->utc( '2026-03-01 12:00:00' );
		update_option(
			FFBooking_Brevo_Mails::PENDING_OPTION,
			array(
				'm-alt'  => array( 'booking' => 3, 'at' => $now - 8 * DAY_IN_SECONDS, 'late' => 1 ),
				'm-offen' => array( 'booking' => 4, 'at' => $now + DAY_IN_SECONDS ),
			)
		);
		$GLOBALS['ffbooking_test_http'] = array( array( 500, array( 'message' => 'down' ) ) );
		$this->throttle();

		FFBooking_Brevo_Mails::retry_deletes( true );

		$this->assertSame( array( 'm-offen' ), array_keys( FFBooking_Brevo_Mails::pending() ), 'Die kuenftige bleibt und wird weiter versucht.' );
	}
}
