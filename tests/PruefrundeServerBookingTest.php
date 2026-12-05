<?php
/**
 * Pruefrunde 05.12.2026, Buchen und Verschieben: Tageslimit unter der Buchungssperre (S7) und
 * Verschieben, waehrend Google nicht antwortet (S8).
 *
 * @package FinesFinestBooking
 */

require_once __DIR__ . '/support/PruefrundeServer.php';

class PruefrundeServerBookingTest extends FFBooking_Brevo_Test_Case {

	protected function setUp(): void {
		parent::setUp();
		$this->db                           = new FFBooking_Server_Wpdb();
		$GLOBALS['wpdb']                    = $this->db;
		$GLOBALS['ffbooking_test_actions']  = array();
		$GLOBALS['ffbooking_test_settings'] = array( 'notify_email' => 'fine@example.com' );
	}

	protected function tearDown(): void {
		parent::tearDown();
		unset( $GLOBALS['ffbooking_test_actions'] );
	}

	/**
	 * Termintyp mit Tageslimit, wie aus FFBooking_Event_Types::get().
	 *
	 * @param int $limit Tageslimit.
	 * @return array
	 */
	private function type( $limit ) {
		$this->db->types[1] = array(
			'id'               => '1',
			'slug'             => 'erstgespraech',
			'title'            => 'Erstgespräch',
			'description'      => '',
			'duration'         => '30',
			'slot_step'        => '15',
			'buffer_before'    => '0',
			'buffer_after'     => '0',
			'min_notice'       => '0',
			'max_days'         => '45',
			'daily_limit'      => (string) $limit,
			'location'         => 'meet',
			'location_note'    => '',
			'calendar_title'   => '',
			'calendar_buffers' => '0',
			'active'           => '1',
			'sort_order'       => '0',
			'availability'     => '{}',
			'blackouts'        => '[]',
			'questions'        => '[]',
			'mail_texts'       => '',
			'mail_language'    => '',
			'reminder_minutes' => '1440',
			'allow_reschedule' => '1',
			'allow_switch_to'  => '1',
		);

		return FFBooking_Event_Types::get( 1 );
	}

	/**
	 * Buchung am Montag, 2. November 2026 in Berlin (UTC+1).
	 *
	 * @param array $overrides Abweichungen.
	 * @return array
	 */
	private function row( array $overrides = array() ) {
		return array_merge(
			array(
				'id'               => '5',
				'event_type_id'    => '1',
				'start_utc'        => '2026-11-02 09:00:00',
				'end_utc'          => '2026-11-02 09:30:00',
				'name'             => 'Maria Muster',
				'email'            => 'maria@kundin.example',
				'phone'            => '',
				'answers'          => '{}',
				'status'           => 'confirmed',
				'token'            => str_repeat( 'ab', 24 ),
				'operator_token'   => str_repeat( 'cd', 24 ),
				'source'           => 'Startseite',
				'meet_url'         => 'https://meet.google.com/abc-defg-hij',
				'google_event_id'  => 'g1',
				'google_before_id' => '',
				'google_after_id'  => '',
				'ics_sequence'     => '0',
				'reminder_state'   => 'open',
				'reminder_at'      => '2026-11-01 09:00:00',
				'rescheduled_from' => '',
				'rescheduled_at'   => null,
				'cancel_message'   => '',
				'cancelled_by'     => '',
			),
			$overrides
		);
	}

	private function at( $when ) {
		return new DateTimeImmutable( $when, new DateTimeZone( 'UTC' ) );
	}

	private function data() {
		return array(
			'name'    => 'Tom Test',
			'email'   => 'tom@example.com',
			'phone'   => '',
			'source'  => '',
			'answers' => array(),
		);
	}

	/*
	 * S7: Das Tageslimit gilt auch fuer zwei gleichzeitige Buchungen auf verschiedene Zeiten desselben Tages.
	 */

	public function test_s7_tageslimit_zaehlt_nach_dem_tag_der_website() {
		$type = $this->type( 2 );

		$this->db->day_rows = array( $this->row() );
		$this->assertFalse( FFBooking_Bookings::daily_limit_reached( $type, $this->at( '2026-11-02 13:00:00' ) ), 'Eine von zwei.' );

		$this->db->day_rows = array( $this->row(), $this->row( array( 'id' => '6', 'start_utc' => '2026-11-02 11:00:00', 'end_utc' => '2026-11-02 11:30:00' ) ) );
		$this->assertTrue( FFBooking_Bookings::daily_limit_reached( $type, $this->at( '2026-11-02 13:00:00' ) ) );
		$this->assertFalse( FFBooking_Bookings::daily_limit_reached( $type, $this->at( '2026-11-02 13:00:00' ), 6 ), 'Beim Verschieben zaehlt die eigene Buchung nicht.' );

		// Abgefragt wird der Kalendertag in Berlin: 1. November 23:00 UTC bis 2. November 23:00 UTC.
		$query = end( $this->db->queries );
		$this->assertStringContainsString( "end_utc > '2026-11-01 23:00:00' AND start_utc < '2026-11-02 23:00:00'", $query );

		// Eine Buchung, die am Vortag kurz vor Mitternacht beginnt und in den Tag hineinreicht, gehoert zum Vortag.
		$this->db->day_rows = array( $this->row(), $this->row( array( 'id' => '7', 'start_utc' => '2026-11-01 22:45:00', 'end_utc' => '2026-11-01 23:15:00' ) ) );
		$this->assertFalse( FFBooking_Bookings::daily_limit_reached( $type, $this->at( '2026-11-02 13:00:00' ) ) );

		$this->assertFalse( FFBooking_Bookings::daily_limit_reached( $this->type( 0 ), $this->at( '2026-11-02 13:00:00' ) ), '0 heisst kein Limit.' );
	}

	public function test_s7_buchen_prueft_das_tageslimit_unter_der_sperre() {
		$type               = $this->type( 1 );
		$this->db->day_rows = array( $this->row() ); // Die andere Buchung desselben Tages, eben gespeichert.

		$result = FFBooking_Bookings::create( $type, $this->at( '2026-11-02 13:00:00' ), $this->data() );

		$this->assertInstanceOf( WP_Error::class, $result );
		$this->assertSame( 'ffbooking_slot_gone', $result->get_error_code(), 'Bei diesem Code laedt das Formular die freien Zeiten neu.' );
		$this->assertSame( array(), $this->db->inserts, 'Nichts gespeichert.' );

		$queries = array_values( $this->db->queries );
		$lock    = key( preg_grep( '/GET_LOCK/', $queries ) );
		$count   = key( preg_grep( "/status = 'confirmed' AND event_type_id =/", $queries ) );
		$release = key( preg_grep( '/RELEASE_LOCK/', $queries ) );
		$this->assertTrue( $lock < $count && $count < $release, 'Gezaehlt wird zwischen Sperre und Freigabe, und die Sperre wird wieder frei.' );
	}

	public function test_s7_buchen_geht_weiter_solange_das_limit_nicht_erreicht_ist() {
		$type               = $this->type( 2 );
		$this->db->day_rows = array( $this->row() );

		$this->assertSame( 77, FFBooking_Bookings::create( $type, $this->at( '2026-11-02 13:00:00' ), $this->data() ) );
		$this->assertCount( 1, $this->db->inserts );
	}

	public function test_s7_verschieben_prueft_das_tageslimit_ohne_die_eigene_buchung() {
		$type              = $this->type( 1 );
		$this->db->booking = $this->row();

		// Nur die eigene Buchung an dem Tag: Verschieben innerhalb des Tages geht.
		$this->db->day_rows = array( $this->row() );
		$this->assertIsArray( FFBooking_Bookings::reschedule( $this->row(), $type, $this->at( '2026-11-02 13:00:00' ), array() ) );

		// Am Zieltag steht schon eine andere Buchung dieses Typs.
		$this->db->updates  = array();
		$this->db->day_rows = array( $this->row( array( 'id' => '9', 'start_utc' => '2026-11-03 09:00:00', 'end_utc' => '2026-11-03 09:30:00' ) ) );
		$result             = FFBooking_Bookings::reschedule( $this->row(), $type, $this->at( '2026-11-03 13:00:00' ), array() );

		$this->assertInstanceOf( WP_Error::class, $result );
		$this->assertSame( 'ffbooking_slot_gone', $result->get_error_code() );
		$this->assertSame( array(), $this->db->updates, 'Die Buchung bleibt, wo sie war.' );
	}

	/*
	 * S8: Antwortet Google beim Verschieben nicht, bleiben die IDs und der Meet-Link des alten Eintrags.
	 */

	public function test_s8_google_stoerung_beim_verschieben_behaelt_ids_und_meet_link() {
		$type              = $this->type( 0 );
		$this->db->booking = $this->row();
		update_option(
			FFBooking_Google::OPTION,
			array(
				'refresh_token' => 'r',
				'access_token'  => 'a',
				'expires_at'    => time() + 3000,
			)
		);
		// Aendern scheitert, Neuanlegen scheitert.
		$GLOBALS['ffbooking_test_http'] = array(
			array( 503, array( 'error' => array( 'message' => 'Backend Error' ) ) ),
			array( 503, array( 'error' => array( 'message' => 'Backend Error' ) ) ),
		);

		$moved = FFBooking_Bookings::reschedule( $this->row(), $type, $this->at( '2026-11-02 13:00:00' ), array() );

		$this->assertIsArray( $moved, 'Die Buchung ist trotzdem verschoben.' );
		$this->assertSame( array( 'PATCH', 'POST' ), array_column( $this->calls(), 'method' ), 'Der alte Eintrag wird nicht geloescht.' );

		$google = array_filter(
			$this->db->updates,
			static function ( $update ) {
				return array_key_exists( 'google_event_id', $update['data'] ) || array_key_exists( 'meet_url', $update['data'] );
			}
		);
		$this->assertSame( array(), $google, 'IDs und Meet-Link bleiben an der Buchung, der Eintrag existiert ja noch.' );

		$log = implode( "\n", array_column( (array) get_option( 'ffbooking_google_log', array() ), 'text' ) );
		$this->assertStringContainsString( 'Booking #5 was moved, but the calendar entry could not be moved', $log );
		$this->assertStringContainsString( 'by hand', $log );
	}
}
