<?php
/**
 * Pruefbericht Nr. 23: Platzhalter tolerant lesen, Links der Endkund*in nicht in Mails an die Betreiber*in,
 * kein Verschieben-Link, wo Verschieben nicht geht.
 *
 * @package FinesFinestBooking
 */

use PHPUnit\Framework\TestCase;

class PlaceholderToleranceTest extends TestCase {

	protected function tearDown(): void {
		unset( $GLOBALS['ffbooking_test_filters'] );
	}

	private function values( $key = 'confirmation' ) {
		return FFBooking_Placeholders::values( PlaceholdersTest::booking(), $key, array( 'event' => PlaceholdersTest::event() ) );
	}

	/**
	 * {Vorname}, { vorname }, {VORNAME} und {meet-link} gelten wie {vorname} und {meet_link}. Vorher stand
	 * "Hallo {Vorname}," in der Mail.
	 */
	public function test_schreibweise_zaehlt_nicht() {
		$values = $this->values();

		$this->assertSame( 'Hallo Sophie, Sophie, Sophie', FFBooking_Placeholders::replace( 'Hallo {Vorname}, { vorname }, {VORNAME}', $values ) );
		$this->assertSame( 'https://meet.google.com/abc-defg-hij', FFBooking_Placeholders::replace( '{meet-link}', $values ) );
		$this->assertSame( 'Termin: Kennenlernen fuer Sophie', FFBooking_Placeholders::replace_plain( 'Termin: {Termintyp} fuer { Vorname }', $values ) );
		$this->assertSame( 'gibts_nicht', FFBooking_Placeholders::normalize( ' Gibts-Nicht ' ) );
	}

	public function test_unbekannte_fallen_weiter_auf() {
		$this->assertSame( array(), FFBooking_Placeholders::unknown( '{Vorname} {meet-link} { datum }', 'confirmation' ) );
		$this->assertSame( array( 'gibts_nicht', 'vornahme' ), FFBooking_Placeholders::unknown( '{Gibts-Nicht} {vornahme} {vornahme}', 'confirmation' ) );
		$this->assertSame( 'Hallo {vornahme}', FFBooking_Placeholders::replace( 'Hallo {vornahme}', $this->values() ), 'Bleibt stehen, damit der Tippfehler auffaellt.' );
		$this->assertSame( 'a { } b {1} c', FFBooking_Placeholders::replace( 'a { } b {1} c', $this->values() ), 'Kein Platzhalter.' );
	}

	/**
	 * Absage- und Verschieben-Link der Endkund*in stehen in Mails an die Betreiber*in nicht zur Wahl.
	 * Ein Klick dort sagte im Namen der Kund*in ab.
	 */
	public function test_links_der_endkundin_nicht_in_betreiber_mails() {
		foreach ( array( 'operator_new', 'operator_rescheduled', 'operator_cancellation' ) as $key ) {
			$names = FFBooking_Placeholders::names( $key );
			$this->assertNotContains( 'absage_link', $names, $key );
			$this->assertNotContains( 'verschieben_link', $names, $key );
			$this->assertContains( 'antworten', $names, $key );

			$values = $this->values( $key );
			$this->assertArrayNotHasKey( 'absage_link', $values, $key );
			$this->assertSame( 'Link: {absage_link}', FFBooking_Placeholders::replace( 'Link: {absage_link}', $values ), 'Bleibt als Text stehen.' );
			$this->assertSame( array( 'absage_link' ), FFBooking_Placeholders::unknown( '{absage_link}', $key ), 'Und faellt in der Vorschau auf.' );
		}

		$this->assertContains( 'absage_link', FFBooking_Placeholders::names( 'confirmation' ) );
		$this->assertContains( 'verschieben_link', FFBooking_Placeholders::names( 'reminder' ) );
	}

	/**
	 * {verschieben_link} ist leer, wenn sich die Buchung nicht verschieben laesst. Sonst fuehrt er ins Leere.
	 */
	public function test_verschieben_link_nur_wenn_verschieben_geht() {
		$this->assertSame( '', $this->values()['verschieben_link'], 'In den Tests ist Verschieben ab Werk nicht verfuegbar.' );
		$this->assertNotSame( '', $this->values()['absage_link'] );

		$GLOBALS['ffbooking_test_filters'] = array( 'ffbooking_reschedule_available' => true );
		$this->assertStringContainsString( 'ffbooking_reschedule=', $this->values()['verschieben_link'] );
	}
}
