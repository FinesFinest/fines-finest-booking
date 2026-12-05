<?php
/**
 * Pruefbericht Nr. 33: Datenschutz-Export mit den neuen Feldern, Textbaustein nach dem Code.
 *
 * @package FinesFinestBooking
 */

require_once __DIR__ . '/support/BrevoTestCase.php';
require_once ABSPATH . 'includes/class-ffb-privacy.php';

class PrivacyTextTest extends FFBooking_Brevo_Test_Case {

	private function field( $item, $name ) {
		foreach ( $item['data'] as $entry ) {
			if ( $name === $entry['name'] ) {
				return $entry['value'];
			}
		}

		return null;
	}

	public function test_export_enthaelt_quelle_verschieben_und_absage() {
		$row = $this->booking(
			array(
				'status'           => 'cancelled',
				'consent_at'       => '2026-02-20 10:00:00',
				'source'           => 'Startseite / meta / anzeige-01',
				'rescheduled_at'   => '2026-02-25 08:00:00',
				'rescheduled_from' => '{"start_utc":"2026-03-02 09:00:00","end_utc":"2026-03-02 09:30:00","event_type_id":3}',
				'cancelled_by'     => 'operator',
				'cancel_message'   => 'Ich bin leider krank.',
			)
		);
		$this->db->results = array( array( $row ) );
		$this->db->row     = $this->event_row();

		$item = FFBooking_Privacy::export( 'sophie@example.com' )['data'][0];

		$this->assertSame( 'Startseite / meta / anzeige-01', $this->field( $item, 'Source' ) );
		$this->assertSame( FFBooking_Mailer::format_datetime( '2026-02-25 08:00:00' ), $this->field( $item, 'Rescheduled on' ), 'Wie die anderen Zeiten in der Zeitzone der Website, nicht roh in UTC.' );
		$this->assertNotSame( '2026-02-25 08:00:00', $this->field( $item, 'Rescheduled on' ) );
		$this->assertNotNull( $this->field( $item, 'Previous appointment' ) );
		$this->assertSame( 'the host', $this->field( $item, 'Cancelled by' ) );
		$this->assertSame( 'Ich bin leider krank.', $this->field( $item, 'Message with the cancellation' ) );
		$this->assertSame( "Website\nund Shop", $this->field( $item, 'Worum geht es?' ), 'Antworten wie bisher.' );
	}

	public function test_export_ohne_die_felder_bleibt_schlank() {
		$this->db->results = array( array( $this->booking( array( 'source' => '', 'consent_at' => '' ) ) ) );
		$this->db->row     = $this->event_row();

		$item = FFBooking_Privacy::export( 'sophie@example.com' )['data'][0];

		foreach ( array( 'Source', 'Rescheduled on', 'Previous appointment', 'Cancelled by', 'Message with the cancellation' ) as $name ) {
			$this->assertNull( $this->field( $item, $name ), $name );
		}
	}

	/**
	 * Der Textbaustein nennt den Kontakt bei Brevo, sagt beim Tracking nichts Falsches und kennt die
	 * Aufbewahrung 0 (nichts wird automatisch geloescht).
	 */
	public function test_textbaustein() {
		$GLOBALS['ffbooking_test_settings']['retention_days'] = 730;
		$text = FFBooking_Privacy::policy_text();
		$this->assertStringContainsString( 'stored as a contact with Brevo', $text );
		$this->assertStringContainsString( 'the page or ad you booked from', $text, 'Die Quelle geht als FFB_QUELLE an Brevo.' );
		$this->assertStringContainsString( 'Brevo measures whether the email was opened', $text );
		$this->assertStringNotContainsString( 'if this is switched on', $text );
		$this->assertStringContainsString( 'after 730 days', $text );

		$GLOBALS['ffbooking_test_settings']['retention_days'] = 0;
		$text = FFBooking_Privacy::policy_text();
		$this->assertStringNotContainsString( 'after 0 days', $text );
		$this->assertStringContainsString( 'is not deleted automatically', $text );

		$GLOBALS['ffbooking_test_settings'] = array( 'retention_days' => 30 );
		$this->assertStringNotContainsString( 'Brevo', FFBooking_Privacy::policy_text(), 'Ohne Brevo-Schluessel kein Wort zu Brevo.' );
	}
}
