<?php
/**
 * Tests fuer die eigene Absenderadresse der Mails an die Betreiber*in (BP-41 Punkt 3).
 *
 * @package FinesFinestBooking
 */

use PHPUnit\Framework\TestCase;

class NotifyFromTest extends TestCase {

	protected function setUp(): void {
		$GLOBALS['ffbooking_test_options']    = array(
			'admin_email'            => 'fine@example.com',
			FFBooking_Google::OPTION => array(
				'refresh_token' => 'r',
				'account'       => 'fine@example.com',
			),
		);
		$GLOBALS['ffbooking_test_transients'] = array();
		$GLOBALS['ffbooking_test_settings']   = array( 'from_email' => 'termine@example.com', 'from_name' => 'Studio' );
		$GLOBALS['ffbooking_test_filters']    = array();
		$GLOBALS['ffbooking_test_mails']      = array();
		unset( $GLOBALS['ffbooking_test_mail'], $GLOBALS['ffbooking_test_mail_fail'] );
	}

	protected function tearDown(): void {
		unset( $GLOBALS['ffbooking_test_settings'], $GLOBALS['ffbooking_test_mails'] );
	}

	private function render( $key ) {
		return FFBooking_Mailer::render( $key, PlaceholdersTest::booking(), array( 'event' => PlaceholdersTest::event() ) );
	}

	public function test_ohne_einstellung_wie_bisher() {
		$mail = $this->render( 'operator_new' );
		$this->assertContains( 'From: Studio <termine@example.com>', $mail['headers'] );
		$this->assertContains( 'Reply-To: Sophie Beispiel <sophie@example.com>', $mail['headers'] );
	}

	public function test_mit_einstellung_eigener_absender_ohne_fremde_antwortadresse() {
		$GLOBALS['ffbooking_test_settings']['notify_from_email'] = 'meldung@example.com';
		$GLOBALS['ffbooking_test_settings']['notify_from_name']  = 'Buchungsmeldung';

		foreach ( array( 'operator_new', 'operator_rescheduled', 'operator_cancellation' ) as $key ) {
			$mail = $this->render( $key );
			$this->assertSame( 'fine@example.com', $mail['to'], $key );
			$this->assertContains( 'From: Buchungsmeldung <meldung@example.com>', $mail['headers'], $key );
			$this->assertNotContains( 'From: Studio <termine@example.com>', $mail['headers'], $key );
			$this->assertSame( array(), preg_grep( '/^Reply-To:/i', $mail['headers'] ), $key );
			$this->assertContains( 'Reply-To: Sophie Beispiel <sophie@example.com>', $mail['fallback']['headers'], $key );
		}
	}

	public function test_ohne_eigenen_namen_gilt_der_absendername() {
		$GLOBALS['ffbooking_test_settings']['notify_from_email'] = 'meldung@example.com';
		$this->assertContains( 'From: Studio <meldung@example.com>', FFBooking_Mailer::headers_notify() );
	}

	public function test_mails_an_kundin_bleiben_unveraendert() {
		$GLOBALS['ffbooking_test_settings']['notify_from_email'] = 'meldung@example.com';
		foreach ( array( 'confirmation', 'reminder', 'cancellation' ) as $key ) {
			$mail = $this->render( $key );
			$this->assertSame( 'sophie@example.com', $mail['to'], $key );
			$this->assertContains( 'From: Studio <termine@example.com>', $mail['headers'], $key );
			$this->assertNotContains( 'From: Studio <meldung@example.com>', $mail['headers'], $key );
		}
	}

	public function test_header_ohne_einschleusen() {
		$GLOBALS['ffbooking_test_settings']['notify_from_email'] = 'meldung@example.com';
		$GLOBALS['ffbooking_test_settings']['notify_from_name']  = "Evil\r\nBcc: x@example.com \"<a>\"";
		$headers = FFBooking_Mailer::headers_notify();
		foreach ( $headers as $zeile ) {
			$this->assertStringNotContainsString( "\r", $zeile );
			$this->assertStringNotContainsString( "\n", $zeile );
		}
		$this->assertSame( 'From: Evil Bcc x@example.com a <meldung@example.com>', $headers[1] );

		$GLOBALS['ffbooking_test_settings']['notify_from_email'] = "meldung@example.com\r\nBcc: x@example.com";
		$this->assertSame( 'From: Studio <termine@example.com>', FFBooking_Mailer::headers_notify()[1], 'Ungueltige Adresse: Standard.' );
		$GLOBALS['ffbooking_test_settings']['notify_from_email'] = 'keine-adresse';
		$this->assertSame( 'From: Studio <termine@example.com>', FFBooking_Mailer::headers_notify()[1] );
	}

	public function test_technische_hinweise_und_google_stoerung() {
		$GLOBALS['ffbooking_test_settings']['notify_from_email'] = 'meldung@example.com';

		FFBooking_Mailer::notify_tech( 'Brevo problem', 'Text' );
		FFBooking_Google_Alert::record_error(
			new WP_Error( 'ffbooking_google_http_400', 'Google API (400)', array( 'status' => 400, 'oauth' => 'invalid_grant', 'reason' => '', 'message' => 'x' ) )
		);

		$this->assertGreaterThanOrEqual( 2, count( $GLOBALS['ffbooking_test_mails'] ) );
		foreach ( $GLOBALS['ffbooking_test_mails'] as $mail ) {
			$this->assertContains( 'From: Studio <meldung@example.com>', $mail['headers'] );
		}

		$GLOBALS['ffbooking_test_mails']  = array();
		$GLOBALS['ffbooking_test_transients'] = array();
		unset( $GLOBALS['ffbooking_test_settings']['notify_from_email'] );
		FFBooking_Mailer::notify_tech( 'Brevo problem', 'Text' );
		$this->assertContains( 'From: Studio <termine@example.com>', $GLOBALS['ffbooking_test_mails'][0]['headers'] );
	}
}
