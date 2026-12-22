<?php
/**
 * Pruefbericht Nr. 21 und 22: Kalenderdatei der Absage, Kalender-Links (seit 1.10 Google, Apple, Outlook, Microsoft 365).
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
	 * Nr. 22: Die Kalender-Links stehen nur in der Bestaetigung. In "Verschoben" legte der Klick einen
	 * zweiten Eintrag an, der alte bliebe.
	 */
	public function test_kalender_links_nur_in_der_bestaetigung() {
		$event = $this->event();

		$confirmation = FFBooking_Mailer::render( 'confirmation', PlaceholdersTest::booking(), array( 'event' => $event ) );
		$this->assertMatchesRegularExpression( '#It works in any calendar\.<br>Add to calendar: <a [^>]*>Google</a> · <a [^>]*>Apple</a> · <a [^>]*>Outlook\.com</a> · <a [^>]*>Outlook at work \(Microsoft 365\)</a></p>#', $confirmation['html'] );
		$this->assertStringNotContainsString( 'so you can add it to your calendar', $confirmation['html'], 'Der Satz zur Kalenderdatei steht nur einmal da.' );
		$this->assertStringStartsWith( 'https://calendar.google.com/calendar/render?action=TEMPLATE&', $confirmation['values']['google_link'] );
		$this->assertSame( 'https://example.com/?ffbooking_ics=' . str_repeat( 'a', 48 ), $confirmation['values']['apple_link'] );
		$this->assertStringStartsWith( 'https://outlook.live.com/', $confirmation['values']['outlook_link'] );
		$this->assertSame( str_replace( 'outlook.live.com', 'outlook.office.com', $confirmation['values']['outlook_link'] ), $confirmation['values']['microsoft365_link'] );
		$this->assertStringContainsString( 'Apple (https://example.com/?ffbooking_ics=', $confirmation['text'], 'Auch in der Textfassung.' );

		$moved = FFBooking_Mailer::render( 'rescheduled', PlaceholdersTest::booking(), array( 'event' => $event ) );
		$this->assertStringNotContainsString( 'Add to calendar:', $moved['html'] );
		$this->assertStringContainsString( 'so you can add it to your calendar', $moved['html'] );

		foreach ( array_keys( FFBooking_Mailer::CALENDARS ) as $name ) {
			$this->assertSame( '', $moved['values'][ $name ], 'Auch eine Brevo-Vorlage bekommt ihn dann nicht.' );
			$this->assertContains( $name, FFBooking_Placeholders::names( 'confirmation' ) );
			$this->assertNotContains( $name, FFBooking_Placeholders::names( 'rescheduled' ) );
			$this->assertArrayHasKey( $name, FFBooking_Placeholders::labels() );
		}
	}

	/**
	 * Google: Zeiten in UTC, Titel, Ort und Beschreibung. Umbrueche ueberstehen esc_url().
	 */
	public function test_google_link() {
		$url = FFBooking_Mailer::google_url( PlaceholdersTest::booking(), $this->event() );
		parse_str( (string) parse_url( $url, PHP_URL_QUERY ), $q );

		$this->assertSame( 'TEMPLATE', $q['action'] );
		$this->assertSame( '20260303T090000Z/20260303T093000Z', $q['dates'] );
		$this->assertSame( 'Kennenlernen with Fines Finest', $q['text'] );
		$this->assertSame( 'https://meet.google.com/abc-defg-hij', $q['location'] );
		$this->assertStringStartsWith( 'Erste Zeile<br>Zweite Zeile<br><br>Video call:', $q['details'] );
		$this->assertStringNotContainsString( 'sophie', strtolower( $url ), 'Keine Daten der Kund*in im Link.' );

		$GLOBALS['ffbooking_test_real_esc_url'] = true;
		$this->assertStringContainsString( 'Erste%20Zeile%3Cbr%3EZweite%20Zeile', esc_url( $url ) );
	}

	/**
	 * Wer mit Gmail bucht und als Gast im Google-Termin steht, bekommt keinen Google-Link. Sonst staenden zwei
	 * Eintraege im Kalender. Ohne Google-Termin oder mit anderer Adresse bleibt der Link.
	 */
	public function test_kein_google_link_fuer_gmail_gaeste() {
		$faelle = array(
			array( 'sophie@gmail.com', 'abc', false ),
			array( 'Sophie@GoogleMail.com', 'abc', false ),
			array( 'sophie@gmail.com', '', true ),
			array( 'sophie@example.com', 'abc', true ),
			array( 'sophie@gmail.com.example.com', 'abc', true ),
			array( 'sophie@notgmail.com', 'abc', true ),
		);
		foreach ( $faelle as list( $email, $event_id, $erwartet ) ) {
			$booking = PlaceholdersTest::booking( array( 'email' => $email, 'google_event_id' => $event_id ) );
			$mail    = FFBooking_Mailer::render( 'confirmation', $booking, array( 'event' => $this->event() ) );

			$this->assertSame( $erwartet, '' !== $mail['values']['google_link'], $email . '/' . $event_id );
			$this->assertSame( $erwartet, false !== strpos( $mail['html'], '>Google</a>' ), $email . '/' . $event_id );
			$this->assertStringContainsString( '>Apple</a>', $mail['html'] );
		}
	}

	/**
	 * Der Platzhalter mit Ziffern im Namen funktioniert im Text und als Brevo-Parameter.
	 */
	public function test_platzhalter_microsoft365() {
		$values = array( 'microsoft365_link' => 'https://outlook.office.com/x' );
		$this->assertSame( 'https://outlook.office.com/x', FFBooking_Placeholders::replace( '{microsoft365-link}', $values ) );
		$this->assertSame( array(), FFBooking_Placeholders::unknown( '{microsoft365_link}', 'confirmation' ) );
		$this->assertSame( '{{ params.MICROSOFT365_LINK }}', FFBooking_Brevo_Mails::to_params( '{microsoft365_link}' ) );
		$this->assertSame( array( 'MICROSOFT365_LINK' => 'https://outlook.office.com/x' ), FFBooking_Placeholders::brevo_params( $values ) );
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
