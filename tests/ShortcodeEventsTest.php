<?php
/**
 * Tests fuer die Auswahl bestimmter Terminarten im Shortcode (events="...").
 *
 * @package FinesFinestBooking
 */

use PHPUnit\Framework\TestCase;

class ShortcodeEventsTest extends TestCase {

	/**
	 * Drei aktive Termintypen in ihrer Reihenfolge aus dem Backend.
	 *
	 * @return array
	 */
	private function active() {
		return array(
			array( 'slug' => 'erstuntersuchung', 'title' => 'Erstuntersuchung' ),
			array( 'slug' => 'nachsorge', 'title' => 'Nachsorge' ),
			array( 'slug' => 'impfung', 'title' => 'Impfung' ),
		);
	}

	public function test_liste_wird_zerlegt() {
		$this->assertSame( array( 'impfung', 'nachsorge' ), FFBooking_Shortcode::parse_slugs( 'impfung, nachsorge' ) );
		$this->assertSame( array( 'impfung', 'nachsorge' ), FFBooking_Shortcode::parse_slugs( ' impfung;nachsorge ,impfung ' ), 'Doppelte fallen weg.' );
		$this->assertSame( array(), FFBooking_Shortcode::parse_slugs( '' ) );
		$this->assertSame( array(), FFBooking_Shortcode::parse_slugs( ' , ' ) );
	}

	public function test_ohne_liste_bleiben_alle() {
		$this->assertSame( $this->active(), FFBooking_Shortcode::filter_events( $this->active(), array() ) );
	}

	public function test_liste_bestimmt_auswahl_und_reihenfolge() {
		$out = FFBooking_Shortcode::filter_events( $this->active(), array( 'impfung', 'nachsorge' ) );
		$this->assertSame( array( 'impfung', 'nachsorge' ), array_column( $out, 'slug' ) );
	}

	public function test_unbekannte_oder_inaktive_fallen_weg() {
		$out = FFBooking_Shortcode::filter_events( $this->active(), array( 'gibt-es-nicht', 'nachsorge' ) );
		$this->assertSame( array( 'nachsorge' ), array_column( $out, 'slug' ) );

		$this->assertSame( array(), FFBooking_Shortcode::filter_events( $this->active(), array( 'gibt-es-nicht' ) ) );
	}
}