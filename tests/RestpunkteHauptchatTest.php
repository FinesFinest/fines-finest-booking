<?php
/**
 * Restpunkte der Pruefrunde 1.9.0, Nachzug im Hauptchat (05.12.2026).
 */

use PHPUnit\Framework\TestCase;

class RestpunkteHauptchatTest extends TestCase {

	/**
	 * Die Datenschutz-Loeschung loescht im Kalender der Buchung und reiht bei einer Stoerung ein.
	 */
	public function test_datenschutz_loescht_im_kalender_der_buchung() {
		$code = file_get_contents( ABSPATH . 'includes/class-ffb-privacy.php' );
		$this->assertStringContainsString( 'FFBooking_Google::delete_or_queue( $event_id, FFBooking_Google::calendar_of( $row ), $row );', $code );
		$this->assertStringNotContainsString( 'FFBooking_Google::delete_event( $event_id );', $code );
		// Keine feste Spaltenliste: Fehlt google_calendar_id nach einem gescheiterten Update, faende die
		// Abfrage sonst gar keine Buchung und nichts wuerde geloescht.
		$this->assertStringContainsString( '"SELECT * FROM {$wpdb->prefix}ffbooking_bookings WHERE email = %s"', $code );
	}

	/**
	 * Der Teil nach dem Komma ist nur dann der Vorname, wenn davor ein Nachname steht.
	 */
	public function test_vorname_nach_komma_nur_hinter_einem_nachnamen() {
		$this->assertSame( 'Anna', FFBooking_Placeholders::first_name( 'Anna Schmidt, Berlin' ) );
		$this->assertSame( 'Anna', FFBooking_Placeholders::first_name( 'Müller, Anna' ) );
		$this->assertSame( 'Anna', FFBooking_Placeholders::first_name( 'von Meier, Anna' ) );
		$this->assertSame( 'Anna', FFBooking_Placeholders::first_name( 'Van der Berg, Anna Maria' ) );
	}

	/**
	 * Letzte Gegenlesung: ungueltiges UTF-8 im Namen wirft keine Warnung, eine von Brevo ohne Kennung
	 * angenommene Erinnerung bleibt eingeplant, und das Trennen von Google nennt wartende Loeschungen.
	 */
	public function test_letzte_gegenlesung() {
		$this->assertSame( "Anna\xC3\x28 Schmidt", FFBooking_Placeholders::first_name( "Anna\xC3\x28 Schmidt" ) );

		$brevo = file_get_contents( ABSPATH . 'includes/class-ffb-brevo-mails.php' );
		$this->assertStringContainsString( '$ref = self::NO_REF;', $brevo );
		$this->assertNotSame( '', FFBooking_Brevo_Mails::NO_REF );
		$this->assertNotSame( FFBooking_Brevo_Mails::REJECTED, FFBooking_Brevo_Mails::NO_REF );

		$google = file_get_contents( ABSPATH . 'includes/class-ffb-google.php' );
		$this->assertTrue( strpos( $google, 'Google was disconnected while calendar entries were still waiting' ) < strpos( $google, "delete_option( self::PENDING_OPTION );\n		delete_transient( self::RETRY_TRANSIENT );" ) );
	}

	/**
	 * Eine geloeschte Brevo-Vorlage zaehlt nicht als "Brevo verschickt", und lehnt Brevo die eigene
	 * Kennung ab, plant das Plugin einmal ohne sie ein.
	 */
	public function test_brevo_geloeschte_vorlage_und_kennung_ohne_batch() {
		$code = file_get_contents( ABSPATH . 'includes/class-ffb-brevo-mails.php' );
		$this->assertStringContainsString( '(string) $value !== $gone', $code );
		$this->assertStringContainsString( "unset( \$payload['batchId'] );", $code );
		$this->assertStringContainsString( "if ( '' !== \$batch && self::outcome_unclear( \$result ) ) {", $code );
	}
}
