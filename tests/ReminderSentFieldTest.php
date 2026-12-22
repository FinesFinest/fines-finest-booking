<?php
/**
 * Pruefbericht Nr. 34 bis 36: Aktion fuer die fertige Buchung, altes Feld reminder_sent, Duplizieren.
 *
 * @package FinesFinestBooking
 */

require_once __DIR__ . '/support/BrevoTestCase.php';

class ReminderSentFieldTest extends FFBooking_Brevo_Test_Case {

	/**
	 * Nr. 34: Die Aktion mit der Datenbankzeile heisst ffbooking_booking_ready. ffbooking_booking_created
	 * feuert nur noch einmal je Buchung, mit den Buchungsdaten wie seit 1.x.
	 */
	public function test_eine_aktion_je_form() {
		$files = '';
		foreach ( glob( ABSPATH . 'includes/*.php' ) as $file ) {
			$files .= file_get_contents( $file );
		}

		$this->assertSame( 1, substr_count( $files, "do_action( 'ffbooking_booking_created'" ) );
		$this->assertSame( 1, substr_count( $files, "do_action( 'ffbooking_booking_ready'" ) );

		$GLOBALS['ffbooking_test_hooks'] = array();
		FFBooking_Brevo_Mails::init();
		$this->assertArrayHasKey( 'ffbooking_booking_ready', $GLOBALS['ffbooking_test_hooks'], 'Das Brevo-Paket hoert auf die Datenbankzeile.' );
		$this->assertArrayNotHasKey( 'ffbooking_booking_created', $GLOBALS['ffbooking_test_hooks'] );
	}

	/**
	 * Nr. 35: reminder_sent (Feld von 1.8) folgt dem Zustand: offen 0, alles andere 1.
	 */
	public function test_reminder_sent_folgt_dem_zustand() {
		foreach ( array( 'open' => 0, 'off' => 1, 'scheduled' => 1, 'sent' => 1 ) as $state => $sent ) {
			$this->db->updates = array();
			FFBooking_Cron::set_state( 42, $state );
			FFBooking_Bookings::set_reminder( 42, $state, '' );

			$this->assertSame( $sent, $this->db->updates[0]['data']['reminder_sent'], 'set_state ' . $state );
			$this->assertSame( $sent, $this->db->updates[1]['data']['reminder_sent'], 'set_reminder ' . $state );
		}
	}

	/**
	 * Nr. 35: Der Cron verschickt und plant nur, wo reminder_sent 0 ist. Hat 1.8 zwischendurch erinnert,
	 * kommt nach dem Wiederhochgehen keine zweite Erinnerung.
	 */
	public function test_cron_fragt_reminder_sent_ab() {
		$this->choose( array( 'reminder' => 12 ) );
		FFBooking_Brevo_Mails::cron();
		$this->assertStringContainsString( 'reminder_sent = 0', $this->db->queries[0] );

		$this->db->queries = array();
		FFBooking_Cron::send_reminders();
		$select = array_values( array_filter( $this->db->queries, static function ( $q ) { return 0 === strpos( $q, 'SELECT' ); } ) );
		$this->assertStringContainsString( "reminder_state = 'open' AND reminder_sent = 0", $select[1], 'Seit 1.10 kommt davor die Abfrage der abgelaufenen Anfragen.' );
	}

	/**
	 * Nr. 35: Auch das Neurechnen haelt das Feld nach.
	 */
	public function test_neu_rechnen_haelt_reminder_sent_nach() {
		$GLOBALS['ffbooking_test_now'] = $this->utc( '2026-03-01 09:00:00' );
		$off                           = PlaceholdersTest::event( array( 'mail_texts' => array( 'reminder' => array( 'send' => 'off' ) ) ) );
		$this->db->results             = array( array( $this->booking( array( 'reminder_state' => 'open' ) ) ) );

		FFBooking_Cron::recalculate( 3, $off );
		$this->assertSame( array( 'reminder_at' => '2026-03-02 09:00:00', 'reminder_state' => 'off', 'reminder_sent' => 1 ), $this->db->updates[0]['data'] );

		$this->db->updates = array();
		$this->db->results = array( array( $this->booking( array( 'reminder_state' => 'off' ) ) ) );
		FFBooking_Cron::recalculate( 3, PlaceholdersTest::event() );
		$this->assertSame( 0, $this->db->updates[0]['data']['reminder_sent'], 'Wieder offen: 1.8 duerfte wieder erinnern.' );
	}

	/**
	 * Nr. 36: Duplizieren uebernimmt die Wahl der Brevo-Vorlagen.
	 */
	public function test_duplizieren_kopiert_die_vorlagenwahl() {
		$this->choose( array( 'confirmation' => 8 ), array( 3 => array( 'reminder' => 12, 'cancellation' => 0 ) ) );

		$this->assertTrue( FFBooking_Brevo_Mails::copy_choices( 3, 9 ) );
		$this->assertSame( 12, FFBooking_Brevo_Mails::choice( 'reminder', 9 ) );
		$this->assertSame( 0, FFBooking_Brevo_Mails::choice( 'cancellation', 9 ), 'Auch "Plugin-Mail" ist eine eigene Wahl.' );
		$this->assertNull( FFBooking_Brevo_Mails::choice( 'confirmation', 9 ), 'Ohne eigene Wahl weiter wie global.' );
		$this->assertSame( 12, FFBooking_Brevo_Mails::choice( 'reminder', 3 ), 'Die Quelle bleibt.' );

		$this->assertFalse( FFBooking_Brevo_Mails::copy_choices( 4, 10 ), 'Quelle ohne eigene Wahl: nichts zu kopieren.' );
		$this->assertFalse( FFBooking_Brevo_Mails::copy_choices( 3, 3 ) );

		$code = file_get_contents( ABSPATH . 'includes/class-ffb-admin.php' );
		$this->assertStringContainsString( "FFBooking_Brevo_Mails::copy_choices( (int) \$quelle['id'], (int) \$neu )", $code );
	}
}
