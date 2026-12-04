<?php
/**
 * Tests fuer die Kontakt-Attribute in Brevo.
 *
 * @package FinesFinestBooking
 */

use PHPUnit\Framework\TestCase;

class BrevoAttributesTest extends TestCase {

	protected function tearDown(): void {
		delete_option( FFBooking_Brevo::NAME_OPTION );
	}

	/**
	 * Ein deutsches Konto ohne die Felder des Plugins: nur die drei FFB_-Felder fehlen.
	 */
	public function test_deutsches_konto_ohne_eigene_felder() {
		$plan = FFBooking_Brevo::plan_attributes( array( 'EMAIL', 'VORNAME', 'NACHNAME', 'SMS' ) );

		$this->assertSame( array( 'VORNAME', 'NACHNAME' ), $plan['names'] );
		$this->assertSame( array( 'FFB_TERMINTYP', 'FFB_TERMIN_AM', 'FFB_QUELLE', 'FFB_TERMIN_DATUM', 'FFB_STATUS' ), $plan['create'] );
	}

	/**
	 * Ein englisches Konto behaelt FIRSTNAME und LASTNAME, es entstehen keine doppelten Namensfelder.
	 */
	public function test_englisches_konto_nutzt_firstname() {
		$plan = FFBooking_Brevo::plan_attributes( array( 'FIRSTNAME', 'LASTNAME', 'FFB_QUELLE' ) );

		$this->assertSame( array( 'FIRSTNAME', 'LASTNAME' ), $plan['names'] );
		$this->assertSame( array( 'FFB_TERMINTYP', 'FFB_TERMIN_AM', 'FFB_TERMIN_DATUM', 'FFB_STATUS' ), $plan['create'] );
	}

	/**
	 * Alles da: nichts anzulegen. Kleinschreibung aus der Antwort zaehlt mit.
	 */
	public function test_alles_vorhanden() {
		$plan = FFBooking_Brevo::plan_attributes( array( 'vorname', 'NACHNAME', 'FFB_TERMINTYP', 'FFB_TERMIN_AM', 'FFB_QUELLE', 'FFB_TERMIN_DATUM', 'ffb_status' ) );

		$this->assertSame( array(), $plan['create'] );
	}

	/**
	 * Ein Konto ganz ohne Namensfelder bekommt VORNAME und NACHNAME.
	 */
	public function test_konto_ohne_namensfelder() {
		$plan = FFBooking_Brevo::plan_attributes( array( 'EMAIL' ) );

		$this->assertSame( array( 'VORNAME', 'NACHNAME', 'FFB_TERMINTYP', 'FFB_TERMIN_AM', 'FFB_QUELLE', 'FFB_TERMIN_DATUM', 'FFB_STATUS' ), $plan['create'] );
	}

	/**
	 * Gemerkte Namensfelder gelten beim Anlegen der Kontakte, Unsinn in der Option nicht.
	 */
	public function test_gemerkte_namensfelder() {
		$this->assertSame( array( 'VORNAME', 'NACHNAME' ), FFBooking_Brevo::name_keys(), 'Werkzustand' );

		update_option( FFBooking_Brevo::NAME_OPTION, array( 'FIRSTNAME', 'LASTNAME' ) );
		$this->assertSame( array( 'FIRSTNAME', 'LASTNAME' ), FFBooking_Brevo::name_keys() );

		update_option( FFBooking_Brevo::NAME_OPTION, array( 'FIRST NAME;', 'x' ) );
		$this->assertSame( array( 'VORNAME', 'NACHNAME' ), FFBooking_Brevo::name_keys() );
	}
}
