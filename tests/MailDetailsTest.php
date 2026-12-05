<?php
/**
 * Pruefbericht Nr. 24, 26 und 27: Zeilen der Betreiber-Mail, Format der Kalenderdatei, Absendername.
 *
 * @package FinesFinestBooking
 */

use PHPUnit\Framework\TestCase;

class MailDetailsTest extends TestCase {

	protected function setUp(): void {
		$GLOBALS['ffbooking_test_options'] = array( 'admin_email' => 'fine@example.com' );
	}

	protected function tearDown(): void {
		$GLOBALS['ffbooking_test_options'] = array();
		unset( $GLOBALS['ffbooking_test_settings'], $GLOBALS['ffbooking_test_blogname'] );
	}

	/**
	 * Nr. 24: Eine Zusatzfrage, die wie eine feste Zeile heisst, ersetzt diese nicht mehr.
	 */
	public function test_antworten_ueberschreiben_keine_festen_zeilen() {
		$booking = PlaceholdersTest::booking( array( 'answers' => '{"Phone":"lieber abends","Name":"Spitzname Sopherl","Source":"Empfehlung von Tom"}' ) );
		$html    = FFBooking_Mailer::render( 'operator_new', $booking, array( 'event' => PlaceholdersTest::event() ) )['html'];

		foreach ( array( '+49 30 123', 'lieber abends', 'Sophie Beispiel', 'Spitzname Sopherl', 'instagram', 'Empfehlung von Tom' ) as $text ) {
			$this->assertStringContainsString( $text, $html, $text );
		}
		$this->assertSame( 2, substr_count( $html, '>Phone</td>' ), 'Feste Zeile und Antwort stehen beide da.' );
	}

	/**
	 * Nr. 26: Zeilen der Kalenderdatei haben hoechstens 75 Oktette, Fortsetzungen beginnen mit Leerzeichen,
	 * kein Zeichen wird zerteilt, die Datei endet mit CRLF.
	 */
	public function test_kalenderdatei_faltet_zeilen() {
		$line   = 'DESCRIPTION:' . str_repeat( 'Größe ä ', 40 );
		$folded = FFBooking_Mailer::ics_fold( $line );

		foreach ( explode( "\r\n", $folded ) as $i => $part ) {
			$this->assertLessThanOrEqual( 75, strlen( $part ), 'Zeile ' . $i );
			$this->assertTrue( mb_check_encoding( $part, 'UTF-8' ), 'Kein zerteiltes Zeichen in Zeile ' . $i );
			if ( $i > 0 ) {
				$this->assertSame( ' ', $part[0] );
			}
		}
		$this->assertSame( $line, str_replace( "\r\n ", '', $folded ), 'Entfaltet wieder das Original.' );
		$this->assertSame( 'KURZ:x', FFBooking_Mailer::ics_fold( 'KURZ:x' ) );

		$event = PlaceholdersTest::event( array( 'description' => str_repeat( 'Wir sprechen über deine Website und den Shop. ', 6 ) ) );
		$ics   = FFBooking_Mailer::ics_content( PlaceholdersTest::booking(), $event );

		$this->assertStringEndsWith( "END:VCALENDAR\r\n", $ics );
		foreach ( explode( "\r\n", $ics ) as $part ) {
			$this->assertLessThanOrEqual( 75, strlen( $part ) );
		}
	}

	/**
	 * Nr. 26: Doppelpunkt oder Komma im Absendernamen brechen die Zeile ORGANIZER nicht mehr.
	 */
	public function test_absendername_in_der_kalenderdatei_steht_in_anfuehrungszeichen() {
		$GLOBALS['ffbooking_test_settings'] = array( 'from_name' => 'Praxis Dr. "Tom": Beratung, Köln' );

		$ics = str_replace( "\r\n ", '', FFBooking_Mailer::ics_content( PlaceholdersTest::booking(), PlaceholdersTest::event() ) );

		$this->assertStringContainsString( "ORGANIZER;CN=\"Praxis Dr. 'Tom': Beratung, Köln\":mailto:termine@example.com\r\n", $ics );
	}

	/**
	 * Nr. 27: Der Titel der Website kommt von WordPress fuer HTML maskiert. In Absender, Kalenderdatei
	 * und Outlook-Betreff steht er als Text.
	 */
	public function test_absendername_ohne_html_maskierung() {
		$GLOBALS['ffbooking_test_blogname'] = 'Müller &amp; Co';

		$this->assertSame( 'Müller & Co', FFBooking_Mailer::from_name() );

		$mail = FFBooking_Mailer::render( 'confirmation', PlaceholdersTest::booking(), array( 'event' => PlaceholdersTest::event() ) );
		$this->assertContains( 'From: Müller & Co <termine@example.com>', $mail['headers'] );
		$this->assertStringContainsString( 'SUMMARY:Kennenlernen with Müller & Co', str_replace( "\r\n ", '', $mail['ics'] ) );
		$this->assertStringContainsString( rawurlencode( 'Kennenlernen with Müller & Co' ), $mail['values']['outlook_link'] );

		$GLOBALS['ffbooking_test_settings'] = array( 'from_name' => 'Fine von Fines Finest' );
		$this->assertSame( 'Fine von Fines Finest', FFBooking_Mailer::from_name(), 'Der eigene Absendername gilt zuerst.' );
		$GLOBALS['ffbooking_test_settings'] = array( 'from_name' => '  ' );
		$this->assertSame( 'Müller & Co', FFBooking_Mailer::from_name(), 'Leer heisst: Titel der Website.' );
	}
}
