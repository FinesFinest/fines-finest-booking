<?php
/**
 * Tests fuer die Kennung aus Anzeigenlinks (utm_source, utm_content) in der Herkunft.
 *
 * @package FinesFinestBooking
 */

use PHPUnit\Framework\TestCase;

class CampaignTest extends TestCase {

	/**
	 * Erlaubt sind Buchstaben, Ziffern und Bindestrich.
	 */
	public function test_bereinigt_auf_kurztext() {
		$this->assertSame( 'anzeige-03', FFBooking_Campaign::clean( 'anzeige-03' ) );
		$this->assertSame( 'anzeige-03', FFBooking_Campaign::clean( 'anzeige_03' ), 'Unterstrich wird Bindestrich.' );
		$this->assertSame( 'Anzeige-03', FFBooking_Campaign::clean( ' Anzeige 03 ' ), 'Leerzeichen wird Bindestrich, Schreibweise bleibt.' );
		$this->assertSame( 'meta', FFBooking_Campaign::clean( 'meta' ) );
		$this->assertSame( 'ig-bio', FFBooking_Campaign::clean( 'ig.bio' ) );
		$this->assertSame( 'Frühling-ä', FFBooking_Campaign::clean( 'Frühling ä' ), 'Umlaute sind Buchstaben.' );
		$this->assertSame( 'a-b', FFBooking_Campaign::clean( 'a---b' ), 'Mehrere Bindestriche werden einer.' );
		$this->assertSame( 'ab', FFBooking_Campaign::clean( '-ab-' ), 'Kein Bindestrich am Rand.' );
	}

	/**
	 * Fremde Zeichen und Code fallen weg.
	 */
	public function test_entfernt_alles_andere() {
		$this->assertSame( 'alert1', FFBooking_Campaign::clean( '<script>alert(1)</script>' ) );
		$this->assertSame( 'x-onerror', FFBooking_Campaign::clean( '"x onerror="' ) );
		$this->assertSame( 'a-b', FFBooking_Campaign::clean( "a\nb" ) );
		$this->assertSame( 'httpsexample-com', FFBooking_Campaign::clean( 'https://example.com' ) );
		$this->assertSame( '', FFBooking_Campaign::clean( '%%%' ) );
		$this->assertSame( '', FFBooking_Campaign::clean( '' ) );
		$this->assertSame( '', FFBooking_Campaign::clean( null ) );
		$this->assertSame( '', FFBooking_Campaign::clean( array( 'meta' ) ), 'Felder aus der Adresse (utm_source[]=x) zaehlen nicht.' );
		$this->assertSame( '', FFBooking_Campaign::clean( "\xC3\x28" ), 'Kaputtes UTF-8 ergibt nichts.' );
	}

	/**
	 * Hoechstens 40 Zeichen, auch bei Umlauten, ohne Bindestrich am Ende.
	 */
	public function test_hoechstens_40_zeichen() {
		$this->assertSame( str_repeat( 'a', 40 ), FFBooking_Campaign::clean( str_repeat( 'a', 60 ) ) );
		$this->assertSame( str_repeat( 'ü', 40 ), FFBooking_Campaign::clean( str_repeat( 'ü', 41 ) ) );
		$this->assertSame( str_repeat( 'a', 39 ), FFBooking_Campaign::clean( str_repeat( 'a', 39 ) . '-b' ), 'Abgeschnittener Bindestrich am Ende faellt weg.' );
	}

	/**
	 * Das Beispiel aus der Kampagne: Plattform steht schon in der Quelle.
	 */
	public function test_doppeltes_faellt_weg() {
		$this->assertSame( 'Anzeige Meta / anzeige-03', FFBooking_Campaign::compose( 'Anzeige Meta', 'meta', 'anzeige-03' ) );
		$this->assertSame( 'Anzeige Meta / anzeige-03', FFBooking_Campaign::compose( 'Anzeige Meta', 'META', 'anzeige-03' ), 'Gross- und Kleinschreibung egal.' );
		$this->assertSame( 'Meta-Anzeige / anzeige-03', FFBooking_Campaign::compose( 'Meta-Anzeige', 'meta', 'anzeige-03' ) );
	}

	/**
	 * Nur ganze Woerter zaehlen als doppelt.
	 */
	public function test_nur_ganze_woerter() {
		$this->assertSame( 'Metalfestival / meta / anzeige-03', FFBooking_Campaign::compose( 'Metalfestival', 'meta', 'anzeige-03' ) );
		$this->assertSame( 'Erstgespräch-Seite / meta / anzeige-03', FFBooking_Campaign::compose( 'Erstgespräch-Seite', 'meta', 'anzeige-03' ) );
		$this->assertSame( 'Meta Ads Kampagne / anzeige-01', FFBooking_Campaign::compose( 'Meta Ads Kampagne', 'meta_ads', 'anzeige-01' ), 'Wortfolge aus Bindestrich-Wert.' );
	}

	/**
	 * Einzelne Werte fehlen.
	 */
	public function test_teilweise_werte() {
		$this->assertSame( 'Startseite / instagram', FFBooking_Campaign::compose( 'Startseite', 'instagram', '' ) );
		$this->assertSame( 'Startseite / bio-link', FFBooking_Campaign::compose( 'Startseite', '', 'bio-link' ) );
		$this->assertSame( 'Startseite', FFBooking_Campaign::compose( 'Startseite', '', '' ) );
		$this->assertSame( 'Startseite', FFBooking_Campaign::compose( 'Startseite', '<>', '%%' ), 'Nur Sonderzeichen: Quelle bleibt unveraendert.' );
		$this->assertSame( 'meta / anzeige-03', FFBooking_Campaign::compose( '', 'meta', 'anzeige-03' ), 'Ohne Quelle nur die Kennung.' );
		$this->assertSame( 'Seite / meta', FFBooking_Campaign::compose( 'Seite', 'meta', 'Meta' ), 'Gleiche Werte nur einmal.' );
	}

	/**
	 * Zu lang: gekuerzt wird die Quelle, die Kennung bleibt ganz.
	 */
	public function test_laenge_der_quelle() {
		$quelle   = str_repeat( 'x', 150 );
		$ergebnis = FFBooking_Campaign::compose( $quelle, 'meta', 'anzeige-03' );

		$this->assertSame( 150, mb_strlen( $ergebnis ) );
		$this->assertStringEndsWith( ' / meta / anzeige-03', $ergebnis );

		$lang     = str_repeat( 'a', 40 );
		$ergebnis = FFBooking_Campaign::compose( $quelle, $lang, str_repeat( 'b', 41 ) );
		$this->assertLessThanOrEqual( 150, mb_strlen( $ergebnis ) );
		$this->assertStringEndsWith( $lang . ' / ' . str_repeat( 'b', 40 ), $ergebnis );

		$this->assertSame( str_repeat( 'x', 150 ), FFBooking_Campaign::compose( str_repeat( 'x', 200 ), '', '' ) );
	}
}
