<?php
/**
 * Pruefbericht Nr. 16: Nur eine Ablehnung der Anfrage selbst (400) gilt als endgueltig. Abgelehnter
 * Schluessel (401, 403) und zu viele Anfragen (429) sind Stoerungen: Pause und spaeter noch einmal.
 *
 * @package FinesFinestBooking
 */

require_once __DIR__ . '/support/BrevoTestCase.php';

class BrevoScheduleErrorsTest extends FFBooking_Brevo_Test_Case {

	#[PHPUnit\Framework\Attributes\DataProvider( 'stoerungen' )]
	public function test_stoerung_markiert_die_buchung_nicht_als_abgelehnt( $status, $mail ) {
		$this->choose( array( 'reminder' => 12 ) );
		$GLOBALS['ffbooking_test_http'] = array( array( $status, array( 'message' => 'Key not found' ) ) );

		$this->assertFalse( FFBooking_Brevo_Mails::maybe_schedule( $this->booking(), PlaceholdersTest::event() ) );

		$last = end( $this->db->updates );
		$this->assertSame( 'open', $last['data']['reminder_state'] );
		$this->assertSame( '', $last['data']['brevo_reminder_id'], 'Nicht "rejected": Nach der Pause versucht der Cron es wieder.' );
		$this->assertTrue( FFBooking_Brevo_Mails::paused(), 'Pause, damit ein Lauf nicht 50 Buchungen nacheinander versucht.' );
		$this->assertCount( $mail ? 1 : 0, $GLOBALS['ffbooking_test_mails'] );
		if ( $mail ) {
			$this->assertStringContainsString( 'Brevo does not accept the API key', $this->mail_subjects()[0] );
			$this->assertStringContainsString( 'Key not found', $GLOBALS['ffbooking_test_mails'][0]['body'] );
		}
	}

	public static function stoerungen() {
		return array(
			'401 Schluessel ungueltig'  => array( 401, true ),
			'403 IP nicht freigegeben'  => array( 403, true ),
			'429 zu viele Anfragen'     => array( 429, false ),
		);
	}

	public function test_400_bleibt_eine_endgueltige_ablehnung() {
		$this->choose( array( 'reminder' => 12 ) );
		$GLOBALS['ffbooking_test_http'] = array( array( 400, array( 'message' => 'scheduledAt is too far in the future' ) ) );

		FFBooking_Brevo_Mails::maybe_schedule( $this->booking(), PlaceholdersTest::event() );

		$this->assertSame( 'rejected', end( $this->db->updates )['data']['brevo_reminder_id'] );
		$this->assertFalse( FFBooking_Brevo_Mails::paused() );
		$this->assertSame( array(), $GLOBALS['ffbooking_test_mails'] );
	}

	/**
	 * Nachpruefung: 402 und 404 (etwa geloeschte Vorlage, leeres Guthaben) gelten wie 400 als Ablehnung
	 * dieser Anfrage. Sonst liefe jeder Cron-Lauf in dieselbe Pause und alle Mails gingen so lange als
	 * Plugin-Mail raus.
	 */
	#[PHPUnit\Framework\Attributes\DataProvider( 'ablehnungen' )]
	public function test_andere_4xx_sind_eine_ablehnung_ohne_pause( $status ) {
		$this->choose( array( 'reminder' => 12 ) );
		$GLOBALS['ffbooking_test_http'] = array( array( $status, array( 'message' => 'nope' ) ) );

		FFBooking_Brevo_Mails::maybe_schedule( $this->booking(), PlaceholdersTest::event() );

		$this->assertSame( 'rejected', end( $this->db->updates )['data']['brevo_reminder_id'] );
		$this->assertFalse( FFBooking_Brevo_Mails::paused() );
	}

	public static function ablehnungen() {
		return array( array( 400 ), array( 402 ), array( 404 ), array( 422 ) );
	}

	public function test_serverfehler_bleibt_eine_stoerung() {
		$this->choose( array( 'reminder' => 12 ) );
		$GLOBALS['ffbooking_test_http'] = array( array( 503, array( 'message' => 'down' ) ) );

		FFBooking_Brevo_Mails::maybe_schedule( $this->booking(), PlaceholdersTest::event() );

		$this->assertSame( '', end( $this->db->updates )['data']['brevo_reminder_id'] );
		$this->assertTrue( FFBooking_Brevo_Mails::paused() );
	}

	/**
	 * Ein Cron-Lauf bricht nach der ersten Stoerung ab, statt jede Buchung zu markieren.
	 */
	public function test_cron_bricht_nach_der_ersten_stoerung_ab() {
		$this->choose( array( 'reminder' => 12 ) );
		$this->db->results              = array( array( $this->booking( array( 'id' => 1 ) ), $this->booking( array( 'id' => 2 ) ), $this->booking( array( 'id' => 3 ) ) ) );
		$this->db->row                  = $this->event_row();
		$GLOBALS['ffbooking_test_http'] = array( array( 401, array( 'message' => 'Key not found' ) ) );

		FFBooking_Brevo_Mails::cron();

		$this->assertCount( 1, $this->calls(), 'Eine Anfrage, dann Pause.' );
		$rejected = array_filter( $this->db->updates, static function ( $u ) { return isset( $u['data']['brevo_reminder_id'] ) && 'rejected' === $u['data']['brevo_reminder_id']; } );
		$this->assertSame( array(), $rejected );
	}
}
