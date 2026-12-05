<?php
/**
 * Restpunkte der Pruefrunde 1.9.0, Google Kalender: Warteliste fuer gescheitertes Loeschen (R2), Kalender
 * je Buchung (R2b), frische Abfrage beim Buchen (R5), Zeitzonen mit festem Abstand (R6), eigene ID des
 * Kalendereintrags (R7) und Hinweis an die technische Adresse (R10).
 *
 * @package FinesFinestBooking
 */

require_once __DIR__ . '/support/PruefrundeServer.php';
require_once ABSPATH . 'includes/class-ffb-admin.php';

/**
 * Fake-Datenbank, die einen Termintyp auch ueber seinen Slug findet.
 */
class FFBooking_Restpunkte_Wpdb extends FFBooking_Server_Wpdb {

	public function get_row( $query, $output = null ) {
		if ( false !== strpos( $query, 'ffbooking_event_types' ) && preg_match( "/slug = '([^']*)'/", $query, $m ) ) {
			$this->queries[] = $query;
			foreach ( $this->types as $type ) {
				if ( isset( $type['slug'] ) && $type['slug'] === $m[1] ) {
					return $type;
				}
			}
			return null;
		}

		return parent::get_row( $query, $output );
	}
}

class RestpunkteServerGoogleTest extends FFBooking_Brevo_Test_Case {

	protected function setUp(): void {
		parent::setUp();
		$this->db                           = new FFBooking_Restpunkte_Wpdb();
		$GLOBALS['wpdb']                    = $this->db;
		$GLOBALS['ffbooking_test_actions']  = array();
		$GLOBALS['ffbooking_test_settings'] = array(
			'notify_email'       => 'fine@example.com',
			'google_calendar_id' => 'neu@group.calendar.google.com',
		);
		$_SERVER['REMOTE_ADDR']             = '10.0.0.9';
		unset( $GLOBALS['ffbooking_test_now'] );
		update_option(
			FFBooking_Google::OPTION,
			array(
				'refresh_token' => 'r',
				'access_token'  => 'a',
				'expires_at'    => time() + 3000,
			)
		);
	}

	protected function tearDown(): void {
		parent::tearDown();
		unset( $GLOBALS['ffbooking_test_actions'], $_SERVER['REMOTE_ADDR'] );
	}

	/**
	 * Termintyp, an jedem Wochentag von 9 bis 17 Uhr buchbar.
	 *
	 * @param array $overrides Abweichungen.
	 * @return array
	 */
	private function type( array $overrides = array() ) {
		$hours = array();
		for ( $day = 1; $day <= 7; $day++ ) {
			$hours[ (string) $day ] = array( array( '09:00', '17:00' ) );
		}
		$this->db->types[1] = array_merge(
			array(
				'id'               => '1',
				'slug'             => 'erstgespraech',
				'title'            => 'Erstgespräch',
				'description'      => '',
				'duration'         => '30',
				'slot_step'        => '30',
				'buffer_before'    => '0',
				'buffer_after'     => '0',
				'min_notice'       => '0',
				'max_days'         => '45',
				'daily_limit'      => '0',
				'location'         => 'meet',
				'location_note'    => '',
				'calendar_title'   => '',
				'calendar_buffers' => '0',
				'active'           => '1',
				'sort_order'       => '0',
				'availability'     => json_encode( $hours ),
				'blackouts'        => '[]',
				'questions'        => '[]',
				'mail_texts'       => '',
				'mail_language'    => '',
				'reminder_minutes' => '1440',
				'allow_reschedule' => '1',
				'allow_switch_to'  => '1',
			),
			$overrides
		);

		return FFBooking_Event_Types::get( 1 );
	}

	private function row( array $overrides = array() ) {
		return array_merge(
			array(
				'id'                 => '5',
				'event_type_id'      => '1',
				'start_utc'          => '2026-11-02 09:00:00',
				'end_utc'            => '2026-11-02 09:30:00',
				'name'               => 'Maria Muster',
				'email'              => 'maria@kundin.example',
				'phone'              => '',
				'answers'            => '{}',
				'status'             => 'confirmed',
				'token'              => str_repeat( 'ab', 24 ),
				'operator_token'     => str_repeat( 'cd', 24 ),
				'source'             => 'Startseite',
				'meet_url'           => 'https://meet.google.com/abc-defg-hij',
				'google_event_id'    => 'g1',
				'google_before_id'   => '',
				'google_after_id'    => '',
				'google_calendar_id' => 'alt@group.calendar.google.com',
				'ics_sequence'       => '0',
				'reminder_state'     => 'off',
				'reminder_at'        => '2026-11-01 09:00:00',
				'rescheduled_from'   => '',
				'rescheduled_at'     => null,
				'cancel_message'     => '',
				'cancelled_by'       => '',
				'brevo_reminder_id'  => '',
			),
			$overrides
		);
	}

	private function at( $when ) {
		return new DateTimeImmutable( $when, new DateTimeZone( 'UTC' ) );
	}

	private function down() {
		return array( 503, array( 'error' => array( 'message' => 'Backend Error' ) ) );
	}

	private function log_text() {
		return implode( "\n", array_column( (array) get_option( 'ffbooking_google_log', array() ), 'text' ) );
	}

	private function pending() {
		return array_values( FFBooking_Google::pending_deletes() );
	}

	/**
	 * Legt Eintraege auf die Warteliste.
	 *
	 * @param int   $count     Anzahl.
	 * @param array $overrides Abweichungen je Eintrag.
	 */
	private function queue( $count, array $overrides = array() ) {
		$list = array();
		for ( $i = 1; $i <= $count; $i++ ) {
			$list[ 'k' . $i ] = array_merge(
				array(
					'event'    => 'g' . $i,
					'calendar' => 'alt@group.calendar.google.com',
					'time'     => time(),
					'tries'    => 0,
					'booking'  => 5,
					'start'    => '2026-11-02 09:00:00',
				),
				$overrides
			);
		}
		update_option( FFBooking_Google::PENDING_OPTION, $list );
	}

	/*
	 * R2: Scheitert das Loeschen bei Google, bleibt der Eintrag nicht fuer immer im Kalender.
	 */

	public function test_r2_absage_merkt_gescheitertes_loeschen_und_der_cron_holt_es_nach() {
		$this->type();
		$this->db->booking              = $this->row( array( 'google_before_id' => 'gb', 'google_after_id' => 'ga' ) );
		$GLOBALS['ffbooking_test_http'] = array( $this->down(), array( 204, null ), new WP_Error( 'http_request_failed', 'cURL error 28: Operation timed out' ) );

		$this->assertTrue( FFBooking_Bookings::cancel( 5, false ) );

		$this->assertSame( array( 'DELETE', 'DELETE', 'DELETE' ), array_column( $this->calls(), 'method' ), 'Termin und beide Sperrzeiten.' );
		$pending = $this->pending();
		$this->assertSame( array( 'g1', 'ga' ), array_column( $pending, 'event' ), 'Was nicht geloescht werden konnte, steht auf der Warteliste.' );
		$this->assertSame( 'alt@group.calendar.google.com', $pending[0]['calendar'] );
		$this->assertSame( 5, $pending[0]['booking'] );
		$this->assertSame( 0, $pending[0]['tries'] );

		// Der Erinnerungs-Cron arbeitet die Liste ab.
		$GLOBALS['ffbooking_test_http_calls'] = array();
		$GLOBALS['ffbooking_test_http']       = array( array( 204, null ), array( 404, array( 'error' => array( 'message' => 'Not Found' ) ) ) );
		FFBooking_Cron::send_reminders();

		$this->assertCount( 2, $this->calls() );
		$this->assertStringContainsString( '/calendars/' . rawurlencode( 'alt@group.calendar.google.com' ) . '/events/g1', $this->calls()[0]['url'] );
		$this->assertSame( array(), $this->pending(), 'Geloescht, und 404 heisst: schon weg.' );
		$this->assertFalse( get_option( FFBooking_Google::PENDING_OPTION ) );
	}

	public function test_r2_schon_geloeschter_eintrag_kommt_nicht_auf_die_warteliste() {
		$this->type();
		$this->db->booking              = $this->row();
		$GLOBALS['ffbooking_test_http'] = array( array( 410, array( 'error' => array( 'message' => 'Resource has been deleted' ) ) ) );

		$this->assertTrue( FFBooking_Bookings::cancel( 5, false ) );
		$this->assertSame( array(), $this->pending() );
	}

	public function test_r2_hoechstens_zehn_je_lauf_und_einmal_je_stunde() {
		$this->queue( 12 );
		$GLOBALS['ffbooking_test_http'] = array_fill( 0, 12, array( 204, null ) );

		FFBooking_Google::retry_deletes();
		$this->assertCount( 10, $this->calls() );
		$this->assertSame( array( 'g11', 'g12' ), array_column( $this->pending(), 'event' ) );

		FFBooking_Google::retry_deletes();
		$this->assertCount( 10, $this->calls(), 'In derselben Stunde kein zweiter Lauf.' );

		FFBooking_Google::retry_deletes( true );
		$this->assertSame( array(), $this->pending() );
	}

	public function test_r2_fehlversuch_zaehlt_und_rueckt_ans_ende() {
		$this->queue( 2 );
		$GLOBALS['ffbooking_test_http'] = array( $this->down(), $this->down() );

		FFBooking_Google::retry_deletes( true );

		$pending = $this->pending();
		$this->assertSame( array( 1, 1 ), array_column( $pending, 'tries' ) );
		$this->assertSame( array(), $GLOBALS['ffbooking_test_mails'], 'Noch kein Hinweis.' );
	}

	public function test_r2_nach_zehn_versuchen_aufgeben_mit_log_und_hinweis() {
		$this->queue( 1, array( 'tries' => 9 ) );
		$GLOBALS['ffbooking_test_http'] = array( $this->down() );

		FFBooking_Google::retry_deletes( true );

		$this->assertSame( array(), $this->pending() );
		$this->assertStringContainsString( 'Booking #5: the calendar entry in "alt@group.calendar.google.com" could not be deleted at Google. The plugin has stopped trying.', $this->log_text() );
		$mail = end( $GLOBALS['ffbooking_test_mails'] );
		$this->assertSame( 'tech@example.com', $mail['to'] );
		$this->assertStringContainsString( 'Calendar entry could not be deleted (booking #5)', $mail['subject'] );
		$this->assertStringContainsString( 'delete the entry by hand', $mail['body'] );
	}

	public function test_r2_nach_sieben_tagen_aufgeben_auch_ohne_verbindung() {
		$this->queue( 1, array( 'time' => time() - 8 * DAY_IN_SECONDS ) );
		delete_option( FFBooking_Google::OPTION );

		FFBooking_Google::retry_deletes( true );

		$this->assertSame( array(), $this->calls(), 'Ohne Verbindung keine Anfrage.' );
		$this->assertSame( array(), $this->pending() );
		$this->assertStringContainsString( 'stopped trying', $this->log_text() );
	}

	public function test_r2_ohne_verbindung_bleibt_ein_junger_eintrag_stehen() {
		$this->queue( 1 );
		delete_option( FFBooking_Google::OPTION );

		FFBooking_Google::retry_deletes( true );

		$this->assertSame( array( 0 ), array_column( $this->pending(), 'tries' ), 'Kein Versuch, kein Zaehlen.' );
	}

	/*
	 * R2b: Die Eintraege einer Buchung werden in dem Kalender gesucht, in dem sie angelegt wurden.
	 */

	public function test_r2b_loeschen_nimmt_den_kalender_der_buchung_sonst_den_zielkalender() {
		$GLOBALS['ffbooking_test_http'] = array( array( 204, null ), array( 204, null ) );

		$this->assertSame( 'alt@group.calendar.google.com', FFBooking_Google::calendar_of( $this->row() ) );
		$this->assertSame( 'neu@group.calendar.google.com', FFBooking_Google::calendar_of( $this->row( array( 'google_calendar_id' => '' ) ) ), 'Leere Spalte: Einstellung wie bisher.' );
		$this->assertSame( 'neu@group.calendar.google.com', FFBooking_Google::calendar_of( array( 'id' => 1 ) ), 'Buchung von vor 1.9.0.' );

		$this->assertTrue( FFBooking_Google::delete_event( 'g1', 'alt@group.calendar.google.com' ) );
		$this->assertTrue( FFBooking_Google::delete_event( 'g1' ) );
		$this->assertStringContainsString( '/calendars/' . rawurlencode( 'alt@group.calendar.google.com' ) . '/events/g1', $this->calls()[0]['url'] );
		$this->assertStringContainsString( '/calendars/' . rawurlencode( 'neu@group.calendar.google.com' ) . '/events/g1', $this->calls()[1]['url'] );
	}

	public function test_r2b_kalender_wird_an_der_buchung_gespeichert() {
		FFBooking_Bookings::set_google( 5, 'g9', 'https://meet.google.com/x', '', '', 'neu@group.calendar.google.com' );
		$this->assertSame( 'neu@group.calendar.google.com', $this->db->updates[0]['data']['google_calendar_id'] );

		FFBooking_Bookings::set_google( 5, 'g9', '' );
		$this->assertArrayNotHasKey( 'google_calendar_id', $this->db->updates[1]['data'], 'Ohne Angabe bleibt die Spalte, wie sie ist.' );
	}

	public function test_r2b_verschieben_nach_kalenderwechsel_zieht_den_eintrag_um() {
		$type              = $this->type();
		$this->db->booking = $this->row();
		// Neuer Eintrag im neuen Kalender, alter Eintrag im alten Kalender geloescht.
		$GLOBALS['ffbooking_test_http'] = array(
			array( 200, array( 'id' => 'vergeben', 'hangoutLink' => 'https://meet.google.com/neu-link' ) ),
			array( 204, null ),
		);

		$moved = FFBooking_Bookings::reschedule( $this->row(), $type, $this->at( '2026-11-02 13:00:00' ), array() );

		$this->assertIsArray( $moved );
		$calls = $this->calls();
		$this->assertSame( array( 'POST', 'DELETE' ), array_column( $calls, 'method' ), 'Kein PATCH in einem Kalender, der nicht mehr Zielkalender ist.' );
		$this->assertStringContainsString( '/calendars/' . rawurlencode( 'neu@group.calendar.google.com' ) . '/events', $calls[0]['url'] );
		$this->assertStringContainsString( '/calendars/' . rawurlencode( 'alt@group.calendar.google.com' ) . '/events/g1', $calls[1]['url'] );

		$google = array_values(
			array_filter(
				$this->db->updates,
				static function ( $update ) {
					return array_key_exists( 'google_event_id', $update['data'] );
				}
			)
		);
		$this->assertSame( 'neu@group.calendar.google.com', $google[0]['data']['google_calendar_id'] );
		$this->assertSame( 'vergeben', $google[0]['data']['google_event_id'] );
	}

	public function test_r2b_verschieben_im_selben_kalender_aendert_den_eintrag() {
		$type                           = $this->type();
		$this->db->booking              = $this->row( array( 'google_calendar_id' => '' ) );
		$GLOBALS['ffbooking_test_http'] = array( array( 200, array( 'id' => 'g1' ) ) );

		FFBooking_Bookings::reschedule( $this->db->booking, $type, $this->at( '2026-11-02 13:00:00' ), array() );

		$this->assertSame( array( 'PATCH' ), array_column( $this->calls(), 'method' ) );
		$this->assertStringContainsString( '/calendars/' . rawurlencode( 'neu@group.calendar.google.com' ) . '/events/g1', $this->calls()[0]['url'] );
	}

	/*
	 * R5: Beim Buchen und Verschieben zaehlt, was jetzt im Kalender steht.
	 */

	public function test_r5_buchen_fragt_google_frisch_die_terminliste_nimmt_den_zwischenspeicher() {
		$type  = $this->type();
		$start = ( new DateTimeImmutable( 'now', ffbooking_timezone() ) )->modify( '+3 days' )->setTime( 10, 0, 0 )->setTimezone( new DateTimeZone( 'UTC' ) );
		$frei  = array( 200, array( 'calendars' => array( 'neu@group.calendar.google.com' => array( 'busy' => array() ) ) ) );
		$voll  = array(
			200,
			array(
				'calendars' => array(
					'neu@group.calendar.google.com' => array(
						'busy' => array(
							array(
								'start' => $start->format( 'Y-m-d\TH:i:s\Z' ),
								'end'   => $start->modify( '+30 minutes' )->format( 'Y-m-d\TH:i:s\Z' ),
							),
						),
					),
				),
			),
		);

		$GLOBALS['ffbooking_test_http'] = array( $frei, $voll, $voll );

		$this->assertTrue( FFBooking_Availability::validate_slot( $type, $start ) );
		$this->assertCount( 1, $this->calls() );
		// Jetzt traegt jemand von Hand einen Termin ein. Der Zwischenspeicher weiss davon nichts.
		$this->assertTrue( FFBooking_Availability::validate_slot( $type, $start ), 'Ohne frische Abfrage gilt 120 Sekunden lang der alte Stand.' );
		$this->assertCount( 1, $this->calls() );

		$result = FFBooking_Availability::validate_slot( $type, $start, null, true );
		$this->assertCount( 2, $this->calls(), 'Frisch heisst: Google wird gefragt.' );
		$this->assertInstanceOf( WP_Error::class, $result );
		$this->assertSame( 'ffbooking_slot_gone', $result->get_error_code() );

		// Die frische Antwort steht danach auch im Zwischenspeicher.
		$this->assertInstanceOf( WP_Error::class, FFBooking_Availability::validate_slot( $type, $start ) );
		$this->assertCount( 2, $this->calls() );
	}

	public function test_r5_die_buchung_ueber_rest_umgeht_den_zwischenspeicher() {
		$type  = $this->type();
		$start = ( new DateTimeImmutable( 'now', ffbooking_timezone() ) )->modify( '+3 days' )->setTime( 10, 0, 0 )->setTimezone( new DateTimeZone( 'UTC' ) );
		$frei  = array( 200, array( 'calendars' => array( 'neu@group.calendar.google.com' => array( 'busy' => array() ) ) ) );
		$voll  = array(
			200,
			array(
				'calendars' => array(
					'neu@group.calendar.google.com' => array(
						'busy' => array(
							array(
								'start' => $start->format( 'Y-m-d\TH:i:s\Z' ),
								'end'   => $start->modify( '+30 minutes' )->format( 'Y-m-d\TH:i:s\Z' ),
							),
						),
					),
				),
			),
		);

		$GLOBALS['ffbooking_test_http'] = array( $frei, $voll );
		$this->assertTrue( FFBooking_Availability::validate_slot( $type, $start ), 'Zwischenspeicher gefuellt: frei.' );

		$result = FFBooking_Rest::book(
			new WP_REST_Request(
				array_merge(
					FFBooking_Rest_Probe::guard(),
					array(
						'event'   => 'erstgespraech',
						'name'    => 'Tom Test',
						'email'   => 'tom@example.com',
						'consent' => 1,
						'start'   => $start->format( 'Y-m-d\TH:i:s\Z' ),
					)
				)
			)
		);

		$this->assertCount( 2, $this->calls(), 'Die Buchung fragt Google selbst.' );
		$this->assertInstanceOf( WP_Error::class, $result );
		$this->assertSame( 'ffbooking_slot_gone', $result->get_error_code() );
		$this->assertSame( array(), $this->db->inserts, 'Keine Buchung auf eine Zeit, die im Kalender belegt ist.' );

		$code = file_get_contents( ABSPATH . 'includes/class-ffb-rest.php' );
		$this->assertStringContainsString( 'validate_slot( $event, $start, $booking, true )', $code, 'Auch das Verschieben fragt frisch.' );
	}

	/*
	 * R6: Steht die Website auf "UTC+2", bekommt Google einen gueltigen Zeitzonennamen.
	 */

	public function test_r6_zeitzone_mit_festem_abstand() {
		$local = '2026-11-02T10:00:00';

		$this->assertSame( array( 'dateTime' => $local, 'timeZone' => 'Europe/Berlin' ), FFBooking_Google::time_field( $local, new DateTimeZone( 'Europe/Berlin' ) ) );
		$this->assertSame( array( 'dateTime' => $local, 'timeZone' => 'Etc/GMT-2' ), FFBooking_Google::time_field( $local, new DateTimeZone( '+02:00' ) ), 'Bei Etc/GMT ist das Vorzeichen umgekehrt.' );
		$this->assertSame( array( 'dateTime' => $local, 'timeZone' => 'Etc/GMT+5' ), FFBooking_Google::time_field( $local, new DateTimeZone( '-05:00' ) ) );
		$this->assertSame( array( 'dateTime' => $local . '+05:30' ), FFBooking_Google::time_field( $local, new DateTimeZone( '+05:30' ) ), 'Halbe Stunde: Abstand in dateTime, kein timeZone.' );
		$this->assertSame( array( 'dateTime' => $local . '-03:30' ), FFBooking_Google::time_field( $local, new DateTimeZone( '-03:30' ) ) );
		$this->assertSame( array( 'dateTime' => $local, 'timeZone' => 'UTC' ), FFBooking_Google::time_field( $local, new DateTimeZone( '+00:00' ) ) );
		$this->assertSame( array( 'dateTime' => $local, 'timeZone' => 'UTC' ), FFBooking_Google::time_field( $local, new DateTimeZone( 'UTC' ) ) );
		$this->assertSame( array( 'dateTime' => $local . '-13:00' ), FFBooking_Google::time_field( $local, new DateTimeZone( '-13:00' ) ), 'Etc/GMT+13 gibt es nicht.' );

		// Die Namen gibt es wirklich, und sie meinen denselben Zeitpunkt.
		$this->assertSame( ( new DateTimeImmutable( $local, new DateTimeZone( '+02:00' ) ) )->getTimestamp(), ( new DateTimeImmutable( $local, new DateTimeZone( 'Etc/GMT-2' ) ) )->getTimestamp() );
		$this->assertSame( ( new DateTimeImmutable( $local, new DateTimeZone( '-05:00' ) ) )->getTimestamp(), ( new DateTimeImmutable( $local, new DateTimeZone( 'Etc/GMT+5' ) ) )->getTimestamp() );
		$this->assertSame( ( new DateTimeImmutable( $local, new DateTimeZone( '+05:30' ) ) )->getTimestamp(), ( new DateTimeImmutable( $local . '+05:30' ) )->getTimestamp() );
	}

	public function test_r6_termin_und_sperrzeiten_nutzen_die_zeitangabe() {
		$type                           = $this->type( array( 'buffer_before' => '15', 'buffer_after' => '15' ) );
		$booking                        = FFBooking_Bookings::payload( $this->row() );
		$GLOBALS['ffbooking_test_http'] = array( array( 200, array( 'id' => 'x' ) ) );

		FFBooking_Google::create_event( $booking, $type );
		$body = $this->calls()[0]['body'];
		$this->assertSame( array( 'dateTime' => '2026-11-02T10:00:00', 'timeZone' => 'Europe/Berlin' ), $body['start'] );
		$this->assertSame( array( 'dateTime' => '2026-11-02T10:30:00', 'timeZone' => 'Europe/Berlin' ), $body['end'] );

		$buffers = FFBooking_Google::buffer_payloads( $booking, $type );
		$this->assertSame( array( 'dateTime' => '2026-11-02T09:45:00', 'timeZone' => 'Europe/Berlin' ), $buffers['before']['start'] );
		$this->assertSame( array( 'dateTime' => '2026-11-02T10:45:00', 'timeZone' => 'Europe/Berlin' ), $buffers['after']['end'] );
	}

	/*
	 * R7: Antwortet Google nicht, bleibt kein Eintrag ohne Buchung im Kalender.
	 */

	public function test_r7_eigene_id_wird_mitgeschickt_und_gespeichert() {
		$type                           = $this->type();
		$GLOBALS['ffbooking_test_http'] = array( array( 200, array( 'hangoutLink' => 'https://meet.google.com/abc' ) ) );

		$result = FFBooking_Google::create_event( FFBooking_Bookings::payload( $this->row() ), $type );

		$sent = $this->calls()[0]['body']['id'];
		$this->assertMatchesRegularExpression( '/^ffb[0-9a-f]{32}$/', $sent, 'Nur Zeichen, die Google in einer ID erlaubt (a bis v, 0 bis 9).' );
		$this->assertSame( $sent, $result['id'], 'Nennt Google die ID nicht noch einmal, gilt die eigene.' );
		$this->assertSame( 'neu@group.calendar.google.com', $result['calendar_id'] );
		$this->assertSame( array(), $this->pending() );
		$this->assertNotSame( $sent, FFBooking_Google::new_event_id(), 'Jeder Versuch bekommt eine neue ID.' );
	}

	public function test_r7_zeitueberschreitung_setzt_die_id_auf_die_warteliste() {
		$type                           = $this->type();
		$GLOBALS['ffbooking_test_http'] = array( new WP_Error( 'http_request_failed', 'cURL error 28: Operation timed out after 20001 milliseconds' ) );

		$result = FFBooking_Google::create_event( FFBooking_Bookings::payload( $this->row() ), $type );

		$this->assertInstanceOf( WP_Error::class, $result );
		$pending = $this->pending();
		$this->assertCount( 1, $pending );
		$this->assertSame( $this->calls()[0]['body']['id'], $pending[0]['event'], 'Genau die ID, die Google bekommen hat.' );
		$this->assertSame( 'neu@group.calendar.google.com', $pending[0]['calendar'] );
		$this->assertSame( 5, $pending[0]['booking'] );

		// Seit der Nachpruefung (Punkt D) sieht der Cron erst nach, statt gleich zu loeschen. Gab es den
		// Eintrag nie, antwortet Google mit 404 und er ist erledigt. Die anderen Faelle: NachpruefungRestGoogleTest.
		$this->assertTrue( $pending[0]['adopt'] );
		$GLOBALS['ffbooking_test_http'] = array( array( 404, array( 'error' => array( 'message' => 'Not Found' ) ) ) );
		FFBooking_Google::retry_deletes( true );
		$this->assertSame( 'GET', $this->calls()[1]['method'] );
		$this->assertStringContainsString( '/events/' . $pending[0]['event'], $this->calls()[1]['url'] );
		$this->assertCount( 2, $this->calls(), 'Kein Loeschen.' );
		$this->assertSame( array(), $this->pending() );
	}

	public function test_r7_serverfehler_ja_ablehnung_nein() {
		$type    = $this->type();
		$booking = FFBooking_Bookings::payload( $this->row() );

		$GLOBALS['ffbooking_test_http'] = array( array( 403, array( 'error' => array( 'message' => 'Forbidden' ) ) ) );
		FFBooking_Google::create_event( $booking, $type );
		$this->assertSame( array(), $this->pending(), 'Google hat abgelehnt, es gibt keinen Eintrag.' );

		$GLOBALS['ffbooking_test_http'] = array( $this->down() );
		FFBooking_Google::create_event( $booking, $type );
		$this->assertCount( 1, $this->pending(), 'Bei 5xx ist offen, ob der Eintrag entstanden ist.' );
	}

	public function test_r7_ohne_token_geht_keine_anfrage_raus_und_nichts_auf_die_liste() {
		$type = $this->type();
		update_option( FFBooking_Google::OPTION, array( 'refresh_token' => 'r' ) );
		// Das Erneuern des Tokens scheitert.
		$GLOBALS['ffbooking_test_http'] = array( new WP_Error( 'http_request_failed', 'cURL error 28' ) );

		$result = FFBooking_Google::create_event( FFBooking_Bookings::payload( $this->row() ), $type );

		$this->assertInstanceOf( WP_Error::class, $result );
		$this->assertCount( 1, $this->calls(), 'Nur der Versuch, das Token zu erneuern.' );
		$this->assertSame( array(), $this->pending() );
	}

	/*
	 * R10: Scheitert Google beim Verschieben, erfaehrt es die technische Adresse.
	 */

	public function test_r10_hinweis_wenn_der_kalendereintrag_nicht_verschoben_wurde() {
		$type                           = $this->type();
		$this->db->booking              = $this->row( array( 'google_calendar_id' => '' ) );
		$GLOBALS['ffbooking_test_http'] = array( $this->down(), $this->down() );

		$moved = FFBooking_Bookings::reschedule( $this->db->booking, $type, $this->at( '2026-11-02 13:00:00' ), array() );
		$this->assertIsArray( $moved );

		$tech = array_values(
			array_filter(
				$GLOBALS['ffbooking_test_mails'],
				static function ( $mail ) {
					return 'tech@example.com' === $mail['to'];
				}
			)
		);
		$this->assertCount( 1, $tech );
		$this->assertStringContainsString( 'Calendar entry was not moved (booking #5)', $tech[0]['subject'] );
		$this->assertStringContainsString( 'Backend Error', $tech[0]['body'] );
		$this->assertStringContainsString( 'correct it in Google Calendar by hand', $tech[0]['body'] );

		// Gedrosselt wie die anderen Hinweise: am selben Tag keine zweite Mail zur selben Buchung.
		$GLOBALS['ffbooking_test_http'] = array( $this->down(), $this->down() );
		$GLOBALS['ffbooking_test_mails'] = array();
		FFBooking_Bookings::reschedule( $this->db->booking, $type, $this->at( '2026-11-02 14:00:00' ), array() );
		$this->assertSame(
			array(),
			array_filter(
				$GLOBALS['ffbooking_test_mails'],
				static function ( $mail ) {
					return 'tech@example.com' === $mail['to'];
				}
			)
		);
	}
}
