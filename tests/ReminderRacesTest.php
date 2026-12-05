<?php
/**
 * Pruefbericht Nr. 18: Luecken im Zeitablauf zwischen Cron, Absage, Buchung und Verschieben.
 *
 * @package FinesFinestBooking
 */

require_once __DIR__ . '/support/BrevoTestCase.php';

class ReminderRacesTest extends FFBooking_Brevo_Test_Case {

	/**
	 * Nr. 18: Wer eine offene Erinnerung beansprucht, um zu verschicken oder einzuplanen, schafft das nur
	 * bei einer bestaetigten Buchung. Kommt die Absage zwischen Abfrage und Versand, geht nichts raus.
	 */
	public function test_beanspruchen_nur_bei_bestaetigter_buchung() {
		FFBooking_Cron::set_state( 42, 'sent', 'open' );
		FFBooking_Cron::set_state( 42, 'scheduled', 'open' );
		FFBooking_Cron::set_state( 42, 'off', 'open' );
		FFBooking_Cron::set_state( 42, 'sent', 'scheduled' );

		$this->assertSame( array( 'id' => 42, 'reminder_state' => 'open', 'status' => 'confirmed' ), $this->db->updates[0]['where'] );
		$this->assertSame( array( 'id' => 42, 'reminder_state' => 'open', 'status' => 'confirmed' ), $this->db->updates[1]['where'] );
		$this->assertSame( array( 'id' => 42, 'reminder_state' => 'open' ), $this->db->updates[2]['where'], 'Abschalten geht auch bei abgesagten.' );
		$this->assertSame( array( 'id' => 42, 'reminder_state' => 'scheduled' ), $this->db->updates[3]['where'] );
	}

	/**
	 * Nr. 18: Der Cron plant nur ein, was seit zwei Minuten weder gebucht noch verschoben wurde. Sonst
	 * erwischt er eine Buchung mitten in der Anfrage, ohne Meet-Link oder mit alter Zeit.
	 */
	public function test_cron_laesst_frische_buchungen_liegen() {
		$this->choose( array( 'reminder' => 12 ) );

		FFBooking_Brevo_Mails::cron();

		$this->assertStringContainsString( "created_at <= '2026-03-01 11:58:00'", $this->db->queries[0] );
		$this->assertStringContainsString( "( rescheduled_at IS NULL OR rescheduled_at <= '2026-03-01 11:58:00' )", $this->db->queries[0] );
	}

	/**
	 * Nr. 18: Hat ein Cron-Lauf waehrend des Verschiebens schon neu eingeplant, steht in der Buchung eine
	 * zweite Kennung. Beide werden bei Brevo geloescht, danach genau eine neue Einplanung.
	 */
	public function test_verschieben_loescht_auch_die_kennung_aus_dem_cron_lauf() {
		$this->choose( array( 'reminder' => 12 ) );
		$GLOBALS['ffbooking_test_now']  = $this->utc( '2026-02-28 12:00:00' );
		$old                            = $this->booking( array( 'reminder_state' => 'scheduled', 'brevo_reminder_id' => 'm-alt' ) );
		$moved                          = $this->booking( array( 'start_utc' => '2026-03-02 15:00:00', 'end_utc' => '2026-03-02 15:30:00', 'reminder_state' => 'scheduled', 'brevo_reminder_id' => 'm-cron' ) );
		$this->db->rows                 = array( $moved, $this->event_row() );
		$GLOBALS['ffbooking_test_http'] = array(
			array( 204, null ),
			array( 204, null ),
			array( 202, array( 'messageId' => 'm-neu' ) ),
			array( 204, null ),
		);

		FFBooking_Brevo_Mails::on_rescheduled( $moved, $old );

		$this->assertSame( array( 'DELETE', 'DELETE', 'POST' ), array_slice( array_column( $this->calls(), 'method' ), 0, 3 ) );
		$this->assertStringEndsWith( '/smtp/email/m-alt', $this->calls()[0]['url'] );
		$this->assertStringEndsWith( '/smtp/email/m-cron', $this->calls()[1]['url'] );
		$this->assertArrayHasKey( 'scheduledAt', $this->calls()[2]['body'] );
	}

	/**
	 * Nr. 18: Das Verschieben leert die alte Kennung gleich mit, sie gehoert zum alten Termin.
	 */
	public function test_verschieben_leert_die_alte_kennung() {
		$code  = file_get_contents( ABSPATH . 'includes/class-ffb-bookings.php' );
		$start = strpos( $code, 'public static function reschedule( $booking, $event, $start, $answers )' );
		$body  = substr( $code, $start, strpos( $code, 'self::release_lock();', strpos( $code, '$updated = $wpdb->update(', $start ) ) - $start );

		$this->assertStringContainsString( "'brevo_reminder_id' => ''", $body );
	}
}
