<?php
/**
 * Pruefbericht Nr. 15: Der Brevo-Schluessel fehlt oder wird entfernt, waehrend Erinnerungen bei Brevo warten.
 *
 * @package FinesFinestBooking
 */

require_once __DIR__ . '/support/BrevoTestCase.php';

class BrevoKeyRemovedTest extends FFBooking_Brevo_Test_Case {

	/**
	 * Ohne Schluessel laesst sich bei Brevo nichts loeschen. Die Kennung bleibt stehen und die technische
	 * Adresse bekommt Bescheid. Vorher wurde die Kennung still geleert.
	 */
	public function test_absage_ohne_schluessel_behaelt_die_kennung_und_meldet() {
		$GLOBALS['ffbooking_test_settings'] = array();

		FFBooking_Brevo_Mails::on_cancelled( $this->booking( array( 'status' => 'cancelled', 'reminder_state' => 'scheduled', 'brevo_reminder_id' => 'm-1' ) ), 'client' );

		$this->assertSame( array(), $this->calls(), 'Keine Anfrage ohne Schluessel.' );
		$this->assertCount( 1, $this->db->updates );
		$this->assertSame( array( 'reminder_state' => 'off', 'reminder_sent' => 1 ), $this->db->updates[0]['data'], 'Die Kennung bleibt in der Buchung.' );
		$this->assertCount( 1, $GLOBALS['ffbooking_test_mails'] );
		$this->assertSame( 'tech@example.com', $GLOBALS['ffbooking_test_mails'][0]['to'] );
		$this->assertStringContainsString( 'Reminder still scheduled at Brevo', $this->mail_subjects()[0] );
		$this->assertStringContainsString( '#42', $GLOBALS['ffbooking_test_mails'][0]['body'] );
		$this->assertStringContainsString( '(booking #42)', $this->mail_subjects()[0], 'Nummer im Betreff: Ein zweiter Fall am selben Tag wird nicht gedrosselt.' );
		$this->assertStringNotContainsString( 'cancel once more', $GLOBALS['ffbooking_test_mails'][0]['body'], 'Den Weg gibt es nicht.' );

		// Zweiter Fall am selben Tag: eigene Mail.
		FFBooking_Brevo_Mails::on_cancelled( $this->booking( array( 'id' => 43, 'status' => 'cancelled', 'reminder_state' => 'scheduled', 'brevo_reminder_id' => 'm-2' ) ), 'client' );
		$this->assertCount( 2, $GLOBALS['ffbooking_test_mails'] );
	}

	public function test_verschieben_ohne_schluessel_meldet() {
		$GLOBALS['ffbooking_test_settings'] = array();

		FFBooking_Brevo_Mails::on_rescheduled( $this->booking(), $this->booking( array( 'reminder_state' => 'scheduled', 'brevo_reminder_id' => 'm-1' ) ) );

		$this->assertSame( array(), $this->calls() );
		$this->assertCount( 1, $GLOBALS['ffbooking_test_mails'] );

		// Ohne eingeplante Erinnerung gibt es nichts zu melden.
		$GLOBALS['ffbooking_test_mails'] = array();
		FFBooking_Brevo_Mails::on_rescheduled( $this->booking(), $this->booking() );
		FFBooking_Brevo_Mails::on_cancelled( $this->booking( array( 'status' => 'cancelled', 'brevo_reminder_id' => 'rejected' ) ) );
		$this->assertSame( array(), $GLOBALS['ffbooking_test_mails'] );
	}

	/**
	 * Bevor der Schluessel geloescht oder ersetzt wird, loescht das Plugin alles Eingeplante bei Brevo.
	 * Die Buchungen werden wieder offen, der Cron verschickt die Erinnerung dann selbst.
	 */
	public function test_vor_dem_loeschen_des_schluessels_wird_eingeplantes_geloescht() {
		$this->db->results              = array(
			array(
				array( 'id' => '5', 'status' => 'confirmed', 'reminder_at' => '2026-03-02 09:00:00', 'reminder_state' => 'scheduled', 'brevo_reminder_id' => 'm-5' ),
				array( 'id' => '6', 'status' => 'confirmed', 'reminder_at' => '2026-03-03 09:00:00', 'reminder_state' => 'scheduled', 'brevo_reminder_id' => 'm-6' ),
			),
		);
		// Zwei Buchungen (eine laesst sich loeschen, eine nicht), dazu zwei Eintraege in der Warteliste.
		$GLOBALS['ffbooking_test_http'] = array( array( 204, null ), array( 500, array( 'message' => 'down' ) ), array( 204, null ), array( 500, array( 'message' => 'down' ) ) );
		update_option(
			FFBooking_Brevo_Mails::PENDING_OPTION,
			array(
				'alt-weg'    => array( 'booking' => 1, 'at' => $this->utc( '2026-03-05 09:00:00' ) ),
				'alt-bleibt' => array( 'booking' => 2, 'at' => $this->utc( '2026-03-05 09:00:00' ) ),
			)
		);

		$failed = FFBooking_Brevo_Mails::release_scheduled();

		$this->assertSame( array( 6, 2 ), $failed, 'Auch was in der Warteliste nicht mehr zu loeschen war.' );
		$this->assertStringContainsString( "reminder_state = 'scheduled'", $this->db->queries[0] );
		$this->assertStringContainsString( "reminder_at > '2026-03-01 12:00:00'", $this->db->queries[0], 'Nur, was Brevo noch nicht verschickt hat.' );
		$this->assertSame( array( 'DELETE', 'DELETE', 'DELETE', 'DELETE' ), array_column( $this->calls(), 'method' ), 'Die Warteliste bekommt einen letzten Versuch.' );
		$this->assertStringEndsWith( '/smtp/email/alt-weg', $this->calls()[2]['url'] );
		$this->assertStringEndsWith( '/smtp/email/m-5', $this->calls()[0]['url'] );

		$this->assertCount( 1, $this->db->updates, 'Nur die geloeschte wird wieder offen.' );
		$this->assertSame( array( 'id' => 5 ), $this->db->updates[0]['where'] );
		$this->assertSame( array( 'reminder_state' => 'open', 'reminder_sent' => 0, 'brevo_reminder_id' => '' ), $this->db->updates[0]['data'] );

		$this->assertSame( array(), FFBooking_Brevo_Mails::pending(), 'Die Warteliste gehoerte zum alten Schluessel.' );
		$this->assertCount( 1, $GLOBALS['ffbooking_test_mails'] );
		$this->assertStringContainsString( '#6, #2', $GLOBALS['ffbooking_test_mails'][0]['body'] );
	}

	public function test_ohne_schluessel_gibt_es_nichts_freizugeben() {
		$GLOBALS['ffbooking_test_settings'] = array();

		$this->assertSame( array(), FFBooking_Brevo_Mails::release_scheduled() );
		$this->assertSame( array(), $this->db->queries );
	}

	/**
	 * Die Einstellungen rufen das Freigeben auf, bevor sie den Schluessel loeschen oder ersetzen.
	 */
	public function test_einstellungen_geben_vor_dem_loeschen_frei() {
		$code  = file_get_contents( ABSPATH . 'includes/class-ffb-admin.php' );
		$start = strpos( $code, 'protected static function secret_from_input' );
		$body  = substr( $code, $start, strpos( $code, "\n\t}\n", $start ) - $start );

		$this->assertSame( 2, substr_count( $body, 'FFBooking_Brevo_Mails::release_scheduled()' ), 'Beim Loeschen und beim Ersetzen.' );
		$this->assertLessThan( strpos( $body, "return '';" ), strpos( $body, 'FFBooking_Brevo_Mails::release_scheduled()' ), 'Vor dem Loeschen, solange der Schluessel noch gilt.' );
	}
}
