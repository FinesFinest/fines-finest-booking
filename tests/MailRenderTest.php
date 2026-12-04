<?php
/**
 * Tests fuer render() und den Versand der sieben Buchungs-Mails.
 *
 * @package FinesFinestBooking
 */

use PHPUnit\Framework\TestCase;

class MailRenderTest extends TestCase {

	protected function setUp(): void {
		$GLOBALS['ffbooking_test_options']    = array( 'admin_email' => 'fine@example.com' );
		$GLOBALS['ffbooking_test_transients'] = array();
		$GLOBALS['ffbooking_test_settings']   = array();
		$GLOBALS['ffbooking_test_filters']    = array();
		$GLOBALS['ffbooking_test_mails']      = array();
	}

	protected function tearDown(): void {
		$GLOBALS['ffbooking_test_options'] = array();
		unset( $GLOBALS['ffbooking_test_settings'], $GLOBALS['ffbooking_test_filters'], $GLOBALS['ffbooking_test_mails'] );
	}

	/**
	 * Baut eine Mail mit Testdaten.
	 *
	 * @param string $key     Mail-Schluessel.
	 * @param array  $booking Abweichungen der Buchung.
	 * @param array  $extra   Zusatzangaben.
	 * @return array
	 */
	protected function render( $key, $booking = array(), $extra = array() ) {
		$extra = array_merge( array( 'event' => PlaceholdersTest::event() ), $extra );

		return FFBooking_Mailer::render( $key, PlaceholdersTest::booking( $booking ), $extra );
	}

	/**
	 * Die Bestaetigung sieht inhaltlich aus wie bis 1.8: Betreff, Gruss, Datenblock, Meet, Kalenderdatei, Absage-Link.
	 */
	public function test_bestaetigung_wie_bisher() {
		$mail = $this->render( 'confirmation' );

		$this->assertSame( 'Appointment confirmed: Kennenlernen on Tuesday, March 3, 2026, 10:00 am', $mail['subject'] );
		$this->assertSame( 'sophie@example.com', $mail['to'] );
		$this->assertStringContainsString( '<p>Hello Sophie,</p><p>Your appointment is booked. Here are the details:</p>', $mail['html'] );
		$this->assertStringContainsString( 'Tuesday, March 3, 2026, 10:00 am (Berlin time)', $mail['html'], 'Zeitzone in Worten.' );
		$this->assertStringNotContainsString( 'Europe/Berlin', $mail['html'] );
		$this->assertStringContainsString( '30 minutes', $mail['html'] );
		$this->assertStringContainsString( 'Join video call', $mail['html'] );
		$this->assertStringContainsString( 'ffbooking_cancel=' . str_repeat( 'a', 48 ), $mail['html'] );
		$this->assertStringContainsString( 'Add to Outlook calendar', $mail['html'] );
		$this->assertStringNotContainsString( 'calendar.google.com', $mail['html'], 'Kein Google-Knopf.' );
		$this->assertStringContainsString( 'See you then.', $mail['html'] );

		// Reihenfolge: Text oben, fester Teil, Text unten.
		$this->assertLessThan( strpos( $mail['html'], 'Join video call' ), strpos( $mail['html'], 'Here are the details' ) );
		$this->assertLessThan( strpos( $mail['html'], 'See you then.' ), strpos( $mail['html'], 'Cancel appointment' ) );

		$this->assertStringContainsString( 'Cancel appointment (https://example.com/?ffbooking_cancel=', $mail['text'], 'Absage-Link auch in der Textfassung.' );
		$this->assertStringContainsString( 'METHOD:REQUEST', $mail['ics'] );
		$this->assertStringContainsString( 'SEQUENCE:0', $mail['ics'] );
		$this->assertSame( 'Sophie', $mail['values']['vorname'], 'Werte fuer Brevo gehen mit.' );
	}

	/**
	 * Mails fuer Handy, dunklen Modus und Outlook: color-scheme, Button als Tabelle mit 44 px.
	 */
	public function test_gestaltung_handy_dunkel_outlook() {
		$html = $this->render( 'confirmation' )['html'];

		$this->assertStringContainsString( '<meta name="color-scheme" content="light">', $html );
		$this->assertMatchesRegularExpression( '#<table role="presentation" cellpadding="0" cellspacing="0" style="margin:0 0 20px;"><tr><td bgcolor="\#123456"[^>]*><a href="https://meet\.google\.com/abc-defg-hij" style="display:inline-block;padding:14px 26px;line-height:16px;#', $html );
		$this->assertStringContainsString( 'font-family:Helvetica,Arial,sans-serif', $html );
		$this->assertStringContainsString( 'border-radius:8px', $html );
		$this->assertStringContainsString( '>Fines Finest</a>', $html, 'Fusszeile ab Werk: Name der Website.' );
	}

	/**
	 * Schrift, eckige Ecken und eigene Fusszeile aus den Einstellungen.
	 */
	public function test_schrift_ecken_fusszeile() {
		$GLOBALS['ffbooking_test_settings'] = array(
			'mail_font'    => 'georgia',
			'mail_corners' => 'square',
			'mail_footer'  => "Fines Finest · Musterstr. 1\n\n<a href=\"https://example.com/impressum\">Impressum</a>",
		);
		$html = $this->render( 'confirmation' )['html'];

		$this->assertStringContainsString( 'font-family:Georgia,Times New Roman,serif', $html );
		$this->assertStringNotContainsString( 'border-radius:8px', $html );
		$this->assertStringNotContainsString( 'border-radius:4px', $html );
		$this->assertStringContainsString( '<p style="margin:0 0 6px;">Fines Finest · Musterstr. 1</p>', $html );
		$this->assertStringContainsString( 'Impressum', $html );

		$GLOBALS['ffbooking_test_settings'] = array( 'mail_font' => 'comic-sans' );
		$this->assertStringContainsString( 'font-family:Helvetica,Arial,sans-serif', $this->render( 'confirmation' )['html'], 'Unbekannte Schrift: Standard.' );
	}

	/**
	 * Werte aus der Buchung kommen escapt in die Mail, auch im Betreff bleibt kein HTML.
	 */
	public function test_werte_escapt() {
		$mail = $this->render( 'operator_new', array( 'name' => '<img src=x onerror=alert(1)> Eve' ) );

		$this->assertStringNotContainsString( '<img src=x', $mail['html'] );
		$this->assertStringContainsString( '&lt;img src=x onerror=alert(1)&gt; Eve', $mail['html'] );
		$this->assertStringNotContainsString( '<img', $mail['subject'] );
	}

	/**
	 * Eigene Texte und Vorschau-Texte aus dem Editor ersetzen die Standardtexte. Der feste Teil bleibt.
	 */
	public function test_eigene_texte_und_vorschau() {
		FFBooking_Mail_Texts::save_global(
			array(
				'confirmation' => array(
					'subject' => 'Gebucht: {termintyp}',
					'intro'   => "Liebe {vorname},\n\n<strong>schön</strong>, dass du da bist.",
				),
			)
		);

		$mail = $this->render( 'confirmation' );
		$this->assertSame( 'Gebucht: Kennenlernen', $mail['subject'] );
		$this->assertStringContainsString( '<p>Liebe Sophie,</p><p><strong>schön</strong>, dass du da bist.</p>', $mail['html'] );
		$this->assertStringContainsString( 'ffbooking_cancel=', $mail['html'], 'Der Absage-Link steht immer drin.' );

		$vorschau = $this->render( 'confirmation', array(), array( 'texts' => array( 'subject' => 'Vorschau {vorname}', 'intro' => '' ) ) );
		$this->assertSame( 'Vorschau Sophie', $vorschau['subject'] );
		$this->assertStringContainsString( 'Liebe Sophie', $vorschau['html'], 'Leeres Vorschaufeld heisst: gespeicherter Text.' );
	}

	/**
	 * Erinnerung mit {wann}: morgen um 10:00.
	 */
	public function test_erinnerung_mit_wann() {
		$montag = ( new DateTimeImmutable( '2026-03-02 15:00:00', new DateTimeZone( 'UTC' ) ) )->getTimestamp();
		$mail   = $this->render( 'reminder', array(), array( 'now' => $montag ) );

		$this->assertSame( 'Reminder: Kennenlernen tomorrow at 10:00 am', $mail['subject'] );
		$this->assertStringContainsString( 'A quick reminder: our appointment is tomorrow at 10:00 am.', $mail['html'] );
		$this->assertStringContainsString( 'Cancel here', $mail['html'] );
		$this->assertSame( '', $mail['ics'], 'Die Erinnerung hat wie bisher keine Kalenderdatei.' );
	}

	/**
	 * Der Link "Verschieben" erscheint erst, wenn das Paket Verschieben ihn freischaltet.
	 */
	public function test_verschieben_link_nur_wenn_freigeschaltet() {
		$this->assertStringNotContainsString( 'ffbooking_reschedule=', $this->render( 'confirmation' )['html'] );

		$GLOBALS['ffbooking_test_filters']['ffbooking_reschedule_available'] = true;
		$html = $this->render( 'confirmation' )['html'];
		$this->assertStringContainsString( 'ffbooking_reschedule=' . str_repeat( 'a', 48 ), $html );
		$this->assertStringContainsString( 'Reschedule appointment', $html );
		$this->assertStringContainsString( 'Reschedule here', $this->render( 'reminder' )['html'] );
	}

	/**
	 * Neue Buchung an die Betreiber*in: Antworten, Reply-To, Absage-Link mit eigenem Schluessel.
	 */
	public function test_neue_buchung_an_betreiberin() {
		$mail = $this->render( 'operator_new' );

		$this->assertSame( 'fine@example.com', $mail['to'] );
		$this->assertSame( 'New booking: Sophie Beispiel on Tuesday, March 3, 2026, 10:00 am', $mail['subject'] );
		$this->assertContains( 'Reply-To: Sophie Beispiel <sophie@example.com>', $mail['headers'] );
		$this->assertStringContainsString( 'Website<br>und Shop', $mail['html'] );
		$this->assertStringContainsString( 'mailto:sophie@example.com', $mail['html'] );
		$this->assertStringContainsString( 'ffbooking_operator_cancel=' . str_repeat( 'b', 48 ), $mail['html'] );
		$this->assertStringNotContainsString( 'ffbooking_cancel=', $mail['html'], 'Nicht der Schluessel der Endkund*in.' );
		$this->assertSame( '', $this->render( 'operator_new', array( 'operator_token' => '' ) )['values']['nachricht'] );
		$this->assertStringNotContainsString( 'ffbooking_operator_cancel', $this->render( 'operator_new', array( 'operator_token' => '' ) )['html'], 'Alte Buchungen ohne Schluessel: kein Link.' );
	}

	/**
	 * Absage mit Nachricht der Betreiber*in: Nachricht escapt ueber dem Button, keine Mail an sie selbst.
	 */
	public function test_absage_mit_nachricht() {
		$GLOBALS['ffbooking_test_settings']['booking_page_url'] = 'https://example.com/termin/';

		$mail = $this->render( 'cancellation', array(), array( 'message' => "Ich bin krank.\n<b>Sorry</b>" ) );
		$this->assertSame( 'Appointment cancelled: Kennenlernen', $mail['subject'] );
		$this->assertStringContainsString( 'Ich bin krank.<br>&lt;b&gt;Sorry&lt;/b&gt;', $mail['html'] );
		$this->assertLessThan( strpos( $mail['html'], 'Book a new appointment' ), strpos( $mail['html'], 'Ich bin krank.' ) );

		FFBooking_Mailer::send_cancellation( PlaceholdersTest::booking(), array( 'event' => PlaceholdersTest::event(), 'by' => 'operator', 'message' => 'x' ) );
		$this->assertSame( array( 'sophie@example.com' ), array_column( $GLOBALS['ffbooking_test_mails'], 'to' ) );

		$GLOBALS['ffbooking_test_mails'] = array();
		FFBooking_Mailer::send_cancellation( PlaceholdersTest::booking(), array( 'event' => PlaceholdersTest::event() ) );
		$this->assertSame( array( 'sophie@example.com', 'fine@example.com' ), array_column( $GLOBALS['ffbooking_test_mails'], 'to' ) );
		$this->assertSame( 'Cancellation: Sophie Beispiel on Tuesday, March 3, 2026, 10:00 am', $GLOBALS['ffbooking_test_mails'][1]['subject'] );
	}

	/**
	 * Verschoben: alter Termin in beiden Mails, neue Kalenderdatei mit hoeherer SEQUENCE.
	 */
	public function test_verschoben() {
		$alt  = PlaceholdersTest::booking( array( 'start_utc' => '2026-03-02 13:00:00', 'end_utc' => '2026-03-02 13:30:00' ) );
		$mail = $this->render( 'rescheduled', array( 'ics_sequence' => 2 ), array( 'old_booking' => $alt ) );

		$this->assertStringContainsString( 'Monday, March 2, 2026, 2:00 pm', $mail['html'] );
		$this->assertStringContainsString( 'SEQUENCE:2', $mail['ics'] );
		$this->assertStringContainsString( 'UID:ffb-42@example.com', $mail['ics'], 'Gleiche UID, damit der Kalender den Termin verschiebt.' );

		FFBooking_Mailer::send_rescheduled( PlaceholdersTest::booking(), $alt, array( 'event' => PlaceholdersTest::event() ) );
		$this->assertSame( array( 'sophie@example.com', 'fine@example.com' ), array_column( $GLOBALS['ffbooking_test_mails'], 'to' ) );
		$this->assertStringContainsString( 'Previously: Monday, March 2, 2026, 2:00 pm', $GLOBALS['ffbooking_test_mails'][1]['body'] );
	}

	/**
	 * Eine Absage in der Kalenderdatei hat mindestens SEQUENCE 1.
	 */
	public function test_sequence_bei_absage() {
		$this->assertStringContainsString( 'SEQUENCE:1', FFBooking_Mailer::ics_content( PlaceholdersTest::booking(), PlaceholdersTest::event(), 'CANCEL' ) );
		$this->assertStringContainsString( 'SEQUENCE:3', FFBooking_Mailer::ics_content( PlaceholdersTest::booking( array( 'ics_sequence' => 3 ) ), PlaceholdersTest::event(), 'CANCEL' ) );
	}

	/**
	 * Outlook-Link: richtige Zeiten in UTC, Titel und Ort, sauber kodiert.
	 */
	public function test_outlook_link() {
		$url = FFBooking_Mailer::outlook_url( PlaceholdersTest::booking(), PlaceholdersTest::event() );
		parse_str( (string) parse_url( $url, PHP_URL_QUERY ), $q );

		$this->assertSame( '2026-03-03T09:00:00Z', $q['startdt'] );
		$this->assertSame( '2026-03-03T09:30:00Z', $q['enddt'] );
		$this->assertSame( 'Kennenlernen with Fines Finest', $q['subject'] );
		$this->assertSame( 'https://meet.google.com/abc-defg-hij', $q['location'] );
		$this->assertStringNotContainsString( ' ', $url );
	}

	/**
	 * Filter ffbooking_mail_transport: true heisst, ein Paket hat die Mail selbst verschickt.
	 */
	public function test_transport_filter() {
		$GLOBALS['ffbooking_test_filters']['ffbooking_mail_transport'] = true;
		$this->assertTrue( FFBooking_Mailer::send_confirmation( PlaceholdersTest::booking(), PlaceholdersTest::event() ) );
		$this->assertSame( array(), $GLOBALS['ffbooking_test_mails'], 'Keine Plugin-Mail.' );

		unset( $GLOBALS['ffbooking_test_filters']['ffbooking_mail_transport'] );
		$this->assertTrue( FFBooking_Mailer::send_confirmation( PlaceholdersTest::booking(), PlaceholdersTest::event() ) );
		$this->assertCount( 1, $GLOBALS['ffbooking_test_mails'] );
	}

	/**
	 * Abgeschaltete Mails gehen nicht raus, die Bestaetigung immer.
	 */
	public function test_abgeschaltete_mail() {
		FFBooking_Mail_Texts::save_global(
			array(
				'reminder'     => array( 'send' => 0 ),
				'operator_new' => array( 'send' => 0 ),
			)
		);

		$this->assertFalse( FFBooking_Mailer::send_reminder( PlaceholdersTest::booking(), PlaceholdersTest::event() ) );
		$this->assertFalse( FFBooking_Mailer::send_notification( PlaceholdersTest::booking(), PlaceholdersTest::event() ) );
		$this->assertSame( array(), $GLOBALS['ffbooking_test_mails'] );
		$this->assertTrue( FFBooking_Mailer::send_confirmation( PlaceholdersTest::booking(), PlaceholdersTest::event() ) );
	}

	/**
	 * Mails an die Endkund*in in der Sprache des Termintyps, an die Betreiber*in in der Sprache der Website.
	 */
	public function test_sprache_je_termintyp() {
		$event = PlaceholdersTest::event( array( 'mail_language' => 'en_US' ) );

		$this->assertSame( 'en_US', FFBooking_Mailer::mail_locale( 'confirmation', $event ) );
		$this->assertSame( 'de_DE', FFBooking_Mailer::mail_locale( 'operator_new', $event ), 'Betreiber*in: Sprache der Website.' );
		$this->assertSame( 'de_DE', FFBooking_Mailer::mail_locale( 'confirmation', PlaceholdersTest::event() ), 'Leer heisst: wie die Website.' );
		$this->assertSame( 'de_DE', FFBooking_Mailer::mail_locale( 'confirmation', PlaceholdersTest::event( array( 'mail_language' => '../x' ) ) ) );
	}

	/**
	 * Technische Hinweise: an die eigene Adresse, hoechstens einmal am Tag je Betreff.
	 */
	public function test_technische_hinweise() {
		$GLOBALS['ffbooking_test_settings']['tech_email'] = 'technik@example.com';

		$this->assertTrue( FFBooking_Mailer::notify_tech( 'Brevo-Vorlage konnte nicht verschickt werden', "Zeile 1\n\n<b>Zeile 2</b>" ) );
		$this->assertFalse( FFBooking_Mailer::notify_tech( 'Brevo-Vorlage konnte nicht verschickt werden', 'nochmal' ), 'Am selben Tag nicht noch einmal.' );
		$this->assertTrue( FFBooking_Mailer::notify_tech( 'Anderer Hinweis', 'x' ) );

		$this->assertCount( 2, $GLOBALS['ffbooking_test_mails'] );
		$this->assertSame( 'technik@example.com', $GLOBALS['ffbooking_test_mails'][0]['to'] );
		$this->assertSame( '[example.com] Brevo-Vorlage konnte nicht verschickt werden', $GLOBALS['ffbooking_test_mails'][0]['subject'] );
		$this->assertStringContainsString( '&lt;b&gt;Zeile 2&lt;/b&gt;', $GLOBALS['ffbooking_test_mails'][0]['body'] );

		$GLOBALS['ffbooking_test_settings']['tech_email'] = 'keine-adresse';
		$this->assertSame( 'fine@example.com', FFBooking_Mailer::tech_email(), 'Ungueltig: Adresse der Verwaltung.' );
	}

	/**
	 * Alle sieben Mails lassen sich bauen, ohne Reste von Platzhaltern.
	 */
	public function test_alle_sieben_ohne_platzhalterreste() {
		foreach ( FFBooking_Mail_Texts::keys() as $key ) {
			$mail = $this->render( $key, array(), array( 'old_booking' => PlaceholdersTest::booking( array( 'start_utc' => '2026-03-02 13:00:00' ) ) ) );
			$this->assertDoesNotMatchRegularExpression( '/\{[a-z_]+\}/', $mail['subject'] . $mail['html'], $key );
			$this->assertNotSame( '', $mail['subject'], $key );
		}
	}
}
