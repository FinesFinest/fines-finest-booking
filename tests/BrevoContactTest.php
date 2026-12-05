<?php
/**
 * Pruefbericht Nr. 31: Bei der zweiten Buchung desselben Kontakts beziehen sich alle vier Terminfelder
 * auf denselben Termin, den naechsten offenen.
 *
 * @package FinesFinestBooking
 */

require_once __DIR__ . '/support/BrevoTestCase.php';

class BrevoContactTest extends FFBooking_Brevo_Test_Case {

	private function payload() {
		return array(
			'id'               => 50,
			'name'             => 'Sophie Beispiel',
			'email'            => 'sophie@example.com',
			'phone'            => '',
			'source'           => 'instagram',
			'start_utc'        => '2026-03-10 09:00:00',
			'start_local_date' => '2026-03-10',
			'status'           => 'confirmed',
		);
	}

	public function test_zweite_buchung_alle_felder_vom_naechsten_offenen_termin() {
		// Es gibt schon einen frueheren Termin am 3. Maerz mit einem anderen Termintyp.
		$earlier        = $this->booking( array( 'id' => 42, 'event_type_id' => 7, 'start_utc' => '2026-03-03 09:00:00' ) );
		$this->db->rows = array( $earlier, array_merge( $this->event_row(), array( 'id' => 7, 'title' => 'Erstgespraech' ) ) );
		$GLOBALS['ffbooking_test_http'] = array( array( 201, array( 'id' => 1 ) ) );

		$this->assertTrue( FFBooking_Brevo::upsert_contact( $this->payload(), array( 'id' => 3, 'title' => 'Strategie-Termin' ) ) );

		$attributes = $this->calls()[0]['body']['attributes'];
		$this->assertSame( 'Erstgespraech', $attributes['FFB_TERMINTYP'], 'Vorher stand hier der neue Termintyp neben dem Datum des alten Termins.' );
		$this->assertSame( '2026-03-03', $attributes['FFB_TERMIN_AM'] );
		$this->assertSame( '2026-03-03', $attributes['FFB_TERMIN_DATUM'] );
		$this->assertSame( 'gebucht', $attributes['FFB_STATUS'] );
		$this->assertSame( 'instagram', $attributes['FFB_QUELLE'], 'Die Quelle bleibt die der neuen Buchung.' );
	}

	public function test_erste_buchung_bleibt_wie_bisher() {
		$this->db->rows = array( null );
		$this->db->row  = null;
		$GLOBALS['ffbooking_test_http'] = array( array( 201, array( 'id' => 1 ) ) );

		FFBooking_Brevo::upsert_contact( $this->payload(), array( 'id' => 3, 'title' => 'Strategie-Termin' ) );

		$attributes = $this->calls()[0]['body']['attributes'];
		$this->assertSame( 'Strategie-Termin', $attributes['FFB_TERMINTYP'] );
		$this->assertSame( '2026-03-10', $attributes['FFB_TERMIN_AM'] );
		$this->assertSame( '2026-03-10', $attributes['FFB_TERMIN_DATUM'] );
	}
}
