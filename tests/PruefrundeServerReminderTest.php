<?php
/**
 * Pruefrunde 05.12.2026, Erinnerungen: Absage oder Verschieben waehrend der Anfrage an Brevo (S5),
 * Verschieben zwischen Abfrage und Versand im Cron und zweiter Versuch nach einem Mailfehler (S6).
 *
 * @package FinesFinestBooking
 */

require_once __DIR__ . '/support/PruefrundeServer.php';

class PruefrundeServerReminderTest extends FFBooking_Brevo_Test_Case {

	protected function tearDown(): void {
		parent::tearDown();
		unset( $GLOBALS['ffbooking_test_mail_fail'] );
	}

	private function log_texts() {
		return array_column( (array) get_option( 'ffbooking_google_log', array() ), 'text' );
	}

	/*
	 * S5: Die Kennung von Brevo wird nur gespeichert, wenn die Buchung noch so dasteht wie beim Beanspruchen.
	 */

	public function test_s5_kennung_nur_bei_unveraenderter_buchung() {
		$this->choose( array( 'reminder' => 12 ) );
		$GLOBALS['ffbooking_test_http'] = array( array( 202, array( 'messageId' => 'm-neu' ) ) );

		$this->assertTrue( FFBooking_Brevo_Mails::maybe_schedule( $this->booking(), PlaceholdersTest::event() ) );

		$this->assertSame(
			array(
				'id'             => 42,
				'status'         => 'confirmed',
				'reminder_state' => 'scheduled',
				'reminder_at'    => '2026-03-02 09:00:00',
			),
			$this->db->updates[1]['where'],
			'Bestaetigt, noch eingeplant, Zeitpunkt wie geplant.'
		);
		$this->assertSame( 'm-neu', $this->db->updates[1]['data']['brevo_reminder_id'] );
		$this->assertCount( 1, $this->calls(), 'Kein Loeschen, wenn alles passt.' );
	}

	public function test_s5_absage_waehrend_der_anfrage_loescht_die_einplanung_bei_brevo() {
		$this->choose( array( 'reminder' => 12 ) );
		$GLOBALS['ffbooking_test_http'] = array(
			array( 202, array( 'messageId' => 'm-neu' ) ),
			array( 204, null ),
		);
		// Das Beanspruchen klappt. Bis Brevo antwortet, ist die Buchung abgesagt: Das Speichern der Kennung trifft keine Zeile.
		$this->db->update_result = static function ( $data, $where ) {
			return isset( $data['brevo_reminder_id'] ) ? 0 : 1;
		};

		$this->assertFalse( FFBooking_Brevo_Mails::maybe_schedule( $this->booking(), PlaceholdersTest::event() ) );

		$this->assertSame( array( 'POST', 'DELETE' ), array_column( $this->calls(), 'method' ) );
		$this->assertStringEndsWith( '/smtp/email/m-neu', $this->calls()[1]['url'], 'Die eben angelegte Einplanung ist wieder weg.' );
		$this->assertCount( 2, $this->db->updates, 'Kein unbedingtes Zurueckschreiben von Zustand oder Kennung.' );
		$this->assertSame( array(), FFBooking_Brevo_Mails::pending() );
	}

	public function test_s5_scheitert_das_loeschen_kommt_die_kennung_auf_die_warteliste() {
		$this->choose( array( 'reminder' => 12 ) );
		$GLOBALS['ffbooking_test_http'] = array(
			array( 202, array( 'messageId' => 'm-neu' ) ),
			array( 500, array( 'message' => 'kaputt' ) ),
		);
		$this->db->update_result = static function ( $data, $where ) {
			return isset( $data['brevo_reminder_id'] ) ? 0 : 1;
		};

		$this->assertFalse( FFBooking_Brevo_Mails::maybe_schedule( $this->booking(), PlaceholdersTest::event() ) );

		$pending = FFBooking_Brevo_Mails::pending();
		$this->assertArrayHasKey( 'm-neu', $pending );
		$this->assertSame( 42, $pending['m-neu']['booking'] );
		$this->assertSame( $this->utc( '2026-03-02 09:00:00' ), $pending['m-neu']['at'] );
	}

	/*
	 * S6 a: Wurde die Buchung zwischen Abfrage und Beanspruchen verschoben, geht nichts mit der alten Zeit raus.
	 */

	public function test_s6_verschoben_zwischen_abfrage_und_versand() {
		$GLOBALS['ffbooking_test_now'] = $this->utc( '2026-03-02 09:05:00' );
		$this->db->results             = array( array( $this->booking() ) );
		$this->db->row                 = $this->event_row();
		// Die Zeile steht inzwischen mit neuer Zeit in der Datenbank: Die Bedingung auf die gelesenen Zeiten trifft nicht.
		$this->db->update_result = static function ( $data, $where ) {
			return isset( $where['start_utc'], $where['reminder_at'] ) ? 0 : 1;
		};

		FFBooking_Cron::send_reminders();

		$this->assertSame( '2026-03-02 09:00:00', $this->db->updates[0]['where']['reminder_at'] );
		$this->assertSame( '2026-03-03 09:00:00', $this->db->updates[0]['where']['start_utc'] );
		$this->assertSame( array(), $GLOBALS['ffbooking_test_mails'], 'Keine Erinnerung mit der alten Zeit.' );
		$this->assertCount( 1, $this->db->updates, 'Die Buchung bleibt offen und kommt mit den neuen Zeiten wieder dran.' );
	}

	/*
	 * S6 b: Scheitert der Versand, wird die Buchung wieder offen. Nach dem dritten Fehlschlag ist Schluss.
	 */

	public function test_s6_fehlschlag_macht_die_buchung_wieder_offen() {
		$GLOBALS['ffbooking_test_now']       = $this->utc( '2026-03-02 09:05:00' );
		$GLOBALS['ffbooking_test_mail_fail'] = true;
		$this->db->results                   = array( array( $this->booking() ) );
		$this->db->row                       = $this->event_row();

		FFBooking_Cron::send_reminders();

		$this->assertCount( 2, $this->db->updates );
		$this->assertSame( array( 'reminder_state' => 'open', 'reminder_sent' => 0 ), $this->db->updates[1]['data'], 'Zurueck auf offen, der naechste Lauf versucht es wieder.' );
		$this->assertSame( array( 'id' => 42, 'reminder_state' => 'sent' ), $this->db->updates[1]['where'] );
		$this->assertSame( 1, get_transient( 'ffbooking_reminder_tries_42' ) );
		$this->assertSame( array(), $this->log_texts(), 'Noch kein Eintrag, es folgt ein zweiter Versuch.' );
	}

	public function test_s6_nach_dem_dritten_fehlschlag_bleibt_sie_verschickt_und_steht_im_log() {
		$GLOBALS['ffbooking_test_now']       = $this->utc( '2026-03-02 09:05:00' );
		$GLOBALS['ffbooking_test_mail_fail'] = true;
		$this->db->row                       = $this->event_row();

		for ( $lauf = 1; $lauf <= 3; $lauf++ ) {
			$this->db->updates = array();
			$this->db->results = array( array( $this->booking() ) );
			FFBooking_Cron::send_reminders();
		}

		$this->assertSame( 3, FFBooking_Cron::MAX_TRIES );
		$this->assertCount( 1, $this->db->updates, 'Im dritten Lauf nur noch das Beanspruchen.' );
		$this->assertSame( 'sent', $this->db->updates[0]['data']['reminder_state'] );
		$this->assertFalse( get_transient( 'ffbooking_reminder_tries_42' ), 'Der Zaehler ist aufgeraeumt.' );
		$log = $this->log_texts();
		$this->assertCount( 1, $log, 'Genau ein Eintrag, nach dem letzten Versuch.' );
		$this->assertStringContainsString( 'Reminder for booking #42 could not be sent', $log[0] );
	}

	public function test_s6_erfolg_im_zweiten_versuch_raeumt_den_zaehler_auf() {
		$GLOBALS['ffbooking_test_now'] = $this->utc( '2026-03-02 09:05:00' );
		$this->db->results             = array( array( $this->booking() ) );
		$this->db->row                 = $this->event_row();
		set_transient( 'ffbooking_reminder_tries_42', 1 );

		FFBooking_Cron::send_reminders();

		$this->assertCount( 1, $GLOBALS['ffbooking_test_mails'] );
		$this->assertFalse( get_transient( 'ffbooking_reminder_tries_42' ) );
		$this->assertSame( array(), $this->log_texts() );
	}
}
