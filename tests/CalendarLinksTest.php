<?php
/**
 * Pruefbericht Nr. 21 und 22: Kalenderdatei der Absage, Outlook-Link.
 *
 * @package FinesFinestBooking
 */

use PHPUnit\Framework\TestCase;

class CalendarLinksTest extends TestCase {

	protected function setUp(): void {
		$GLOBALS['ffbooking_test_options'] = array( 'admin_email' => 'fine@example.com' );
	}

	protected function tearDown(): void {
		$GLOBALS['ffbooking_test_options'] = array();
		unset( $GLOBALS['ffbooking_test_real_esc_url'] );
	}

	private function event() {
		return PlaceholdersTest::event( array( 'description' => "Erste Zeile\nZweite Zeile" ) );
	}

	/**
	 * Nr. 21: Die Absage an die Kund*in traegt eine Kalenderdatei mit METHOD:CANCEL. Wer die Datei der
	 * Bestaetigung importiert hat, bekommt den Termin damit wieder aus dem Kalender.
	 */
	public function test_absage_hat_kalenderdatei_mit_cancel() {
		$booking = PlaceholdersTest::booking( array( 'status' => 'cancelled', 'ics_sequence' => 2 ) );
		$mail    = FFBooking_Mailer::render( 'cancellation', $booking, array( 'event' => $this->event() ) );

		$this->assertSame( 'CANCEL', $mail['ics_method'] );
		$this->assertStringContainsString( "METHOD:CANCEL\r\n", $mail['ics'] );
		$this->assertStringContainsString( "STATUS:CANCELLED\r\n", $mail['ics'] );
		$this->assertStringContainsString( "SEQUENCE:2\r\n", $mail['ics'] );
		$this->assertStringContainsString( 'UID:ffb-42@example.com', $mail['ics'], 'Gleiche UID wie die Bestaetigung.' );

		$confirmation = FFBooking_Mailer::render( 'confirmation', PlaceholdersTest::booking(), array( 'event' => $this->event() ) );
		$this->assertSame( 'REQUEST', $confirmation['ics_method'] );
		$this->assertStringContainsString( 'UID:ffb-42@example.com', $confirmation['ics'] );
	}

	/**
	 * Nr. 21: Erinnerung und die Mails an die Betreiber*in bleiben ohne Kalenderdatei.
	 */
	public function test_andere_mails_ohne_kalenderdatei() {
		foreach ( array( 'reminder', 'operator_new', 'operator_rescheduled', 'operator_cancellation' ) as $key ) {
			$mail = FFBooking_Mailer::render( $key, PlaceholdersTest::booking(), array( 'event' => $this->event() ) );
			$this->assertSame( '', $mail['ics'], $key );
		}
	}

	/**
	 * Nr. 22: Der Outlook-Link steht nur in der Bestaetigung. In "Verschoben" legte der Klick einen
	 * zweiten Eintrag an, der alte bliebe.
	 */
	public function test_outlook_link_nur_in_der_bestaetigung() {
		$event = $this->event();

		$confirmation = FFBooking_Mailer::render( 'confirmation', PlaceholdersTest::booking(), array( 'event' => $event ) );
		$this->assertStringContainsString( 'Add to Outlook calendar', $confirmation['html'] );
		$this->assertStringStartsWith( 'https://outlook.live.com/', $confirmation['values']['outlook_link'] );

		$moved = FFBooking_Mailer::render( 'rescheduled', PlaceholdersTest::booking(), array( 'event' => $event ) );
		$this->assertStringNotContainsString( 'Add to Outlook calendar', $moved['html'] );
		$this->assertSame( '', $moved['values']['outlook_link'], 'Auch eine Brevo-Vorlage bekommt ihn dann nicht.' );

		$this->assertContains( 'outlook_link', FFBooking_Placeholders::names( 'confirmation' ) );
		$this->assertNotContains( 'outlook_link', FFBooking_Placeholders::names( 'rescheduled' ) );
	}

	/**
	 * Nr. 22: Umbrueche der Beschreibung gehen als <br> in den Link. Ein kodierter Umbruch (%0A) verschwindet
	 * in esc_url(), der Text klebte dann zusammen.
	 */
	public function test_outlook_link_behaelt_die_umbrueche() {
		$url = FFBooking_Mailer::outlook_url( PlaceholdersTest::booking(), $this->event() );

		$this->assertStringNotContainsStringIgnoringCase( '%0A', $url );
		$this->assertStringContainsString( 'Erste%20Zeile%3Cbr%3EZweite%20Zeile', $url );

		$GLOBALS['ffbooking_test_real_esc_url'] = true;
		$this->assertStringContainsString( 'Erste%20Zeile%3Cbr%3EZweite%20Zeile', esc_url( $url ), 'Uebersteht esc_url().' );
	}
}
