<?php
/**
 * Pruefbericht Nr. 17: Vorlage der Erinnerung gewechselt.
 *
 * @package FinesFinestBooking
 */

require_once __DIR__ . '/support/BrevoTestCase.php';

class BrevoReplanTest extends FFBooking_Brevo_Test_Case {

	private function template( $id ) {
		return array( 200, array( 'id' => $id, 'isActive' => true, 'htmlContent' => '<a href="{{ params.ABSAGE_LINK }}">x</a>' ) );
	}

	/**
	 * Nr. 17: Neue Vorlage fuer die Erinnerung. Was bei Brevo eingeplant ist, wird geloescht und mit der
	 * neuen Vorlage neu eingeplant. Vorher blieb die alte Vorlage stehen.
	 */
	public function test_neue_vorlage_plant_eingeplantes_neu() {
		$this->choose( array( 'reminder' => 12 ) );
		$this->db->results              = array( array( $this->booking( array( 'reminder_state' => 'scheduled', 'brevo_reminder_id' => 'm-alt' ) ) ) );
		$this->db->row                  = $this->event_row();
		$GLOBALS['ffbooking_test_http'] = array(
			$this->template( 15 ),
			array( 204, null ),
			array( 202, array( 'messageId' => 'm-neu' ) ),
		);

		$this->assertTrue( FFBooking_Brevo_Mails::save_choice( 'reminder', 0, 15 ) );

		$this->assertSame( array( 'GET', 'DELETE', 'POST' ), array_column( $this->calls(), 'method' ) );
		$this->assertStringEndsWith( '/smtp/email/m-alt', $this->calls()[1]['url'] );
		$this->assertSame( 15, $this->calls()[2]['body']['templateId'], 'Mit der neuen Vorlage.' );
		$this->assertSame( 'm-neu', end( $this->db->updates )['data']['brevo_reminder_id'] );
	}

	/**
	 * Nr. 17: Zurueck auf Plugin-Mail. Eingeplantes wird geloescht, die Buchung ist wieder offen und der
	 * Cron verschickt selbst.
	 */
	public function test_zurueck_auf_plugin_mail_loescht_eingeplantes() {
		$this->choose( array( 'reminder' => 12 ) );
		$this->db->results              = array( array( $this->booking( array( 'reminder_state' => 'scheduled', 'brevo_reminder_id' => 'm-alt' ) ) ) );
		$this->db->row                  = $this->event_row();
		$GLOBALS['ffbooking_test_http'] = array( array( 204, null ) );

		FFBooking_Brevo_Mails::save_choice( 'reminder', 0, 0 );

		$this->assertSame( array( 'DELETE' ), array_column( $this->calls(), 'method' ) );
		$this->assertSame( array( 'reminder_state' => 'open', 'reminder_sent' => 0, 'brevo_reminder_id' => '' ), end( $this->db->updates )['data'] );
	}

	/**
	 * Nr. 17: Global geaendert, der Termintyp hat eine eigene Wahl. Dort aendert sich nichts.
	 * Und: Andere Mails als die Erinnerung planen nichts neu.
	 */
	public function test_eigene_wahl_und_andere_mails_bleiben() {
		$this->choose( array( 'reminder' => 12 ), array( 3 => array( 'reminder' => 12 ) ) );
		$this->db->results              = array( array( $this->booking( array( 'reminder_state' => 'scheduled', 'brevo_reminder_id' => 'm-alt' ) ) ) );
		$GLOBALS['ffbooking_test_http'] = array( $this->template( 15 ), $this->template( 16 ) );

		FFBooking_Brevo_Mails::save_choice( 'reminder', 0, 15 );
		$this->assertSame( array( 'GET' ), array_column( $this->calls(), 'method' ) );

		FFBooking_Brevo_Mails::save_choice( 'confirmation', 0, 16 );
		$this->assertSame( array( 'GET', 'GET' ), array_column( $this->calls(), 'method' ) );
		$this->assertSame( array(), $this->db->updates );
	}
}
