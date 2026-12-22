<?php
/**
 * Version 1.10, Grundlage: Der Weg einer normalen Online-Buchung bleibt, wie er in 1.9.1 war.
 *
 * Entstanden vor dem Aufteilen von FFBooking_Rest::book() und gegen den alten Code gruen: Reihenfolge der
 * Schritte, Buchungsdaten im Hook, Antwort an den Browser.
 *
 * @package FinesFinestBooking
 */

require_once __DIR__ . '/support/NachpruefungRest.php';
require_once __DIR__ . '/support/MemoryWpdb.php';


class BookingFlowTest extends FFBooking_Nachpruefung_Test_Case {

	protected function setUp(): void {
		parent::setUp();
		$this->db        = new FFBooking_Memory_Wpdb();
		$GLOBALS['wpdb'] = $this->db;
		$this->type(
			array(
				'questions' => json_encode(
					array(
						array(
							'key'      => 'anliegen',
							'label'    => 'Anliegen',
							'type'     => 'textarea',
							'required' => 1,
						),
					)
				),
			)
		);
	}

	private function request( array $overrides = array() ) {
		return new WP_REST_Request(
			array_merge(
				FFBooking_Rest_Probe::guard(),
				array(
					'event'   => 'erstgespraech',
					'name'    => 'Tom Test',
					'email'   => 'tom@example.com',
					'phone'   => '',
					'source'  => 'Startseite',
					'answers' => array( 'anliegen' => 'Neue Website' ),
					'consent' => 1,
					'start'   => $this->start()->format( 'Y-m-d\TH:i:s\Z' ),
				),
				$overrides
			)
		);
	}

	private function created() {
		return array(
			200,
			array(
				'id'          => 'g77',
				'hangoutLink' => 'https://meet.google.com/abc-defg-hij',
			),
		);
	}

	public function test_normale_buchung_antwort_payload_und_reihenfolge() {
		$GLOBALS['ffbooking_test_http'] = array( $this->free(), $this->created(), array( 201, array( 'id' => 1 ) ) );

		$response = FFBooking_Rest::book( $this->request() );

		$this->assertInstanceOf( WP_REST_Response::class, $response );
		$this->assertSame( 201, $response->get_status() );
		$start = $this->start();
		$this->assertSame(
			array(
				'ok'       => true,
				'when'     => FFBooking_Mailer::format_datetime( $start->format( 'Y-m-d H:i:s' ) ),
				'meet_url' => 'https://meet.google.com/abc-defg-hij',
				'email'    => 'tom@example.com',
				'location' => 'meet',
			),
			$response->get_data()
		);

		$row = $this->db->rows[1];
		$this->assertSame( 'confirmed', $row['status'] );
		$this->assertNotNull( $row['consent_at'], 'Das Kaestchen war angehakt.' );
		$this->assertSame( 'g77', $row['google_event_id'] );

		// Google fragen, Google eintragen, Brevo-Kontakt.
		$urls = array_column( $this->calls(), 'url' );
		$this->assertCount( 3, $urls );
		$this->assertStringContainsString( 'freeBusy', $urls[0] );
		$this->assertStringContainsString( '/events', $urls[1] );
		$this->assertStringContainsString( 'brevo.com', $urls[2] );

		// Erst die Bestaetigung, dann die Meldung.
		$this->assertSame( array( 'tom@example.com', 'fine@example.com' ), array_column( $GLOBALS['ffbooking_test_mails'], 'to' ) );

		// Erst ffbooking_booking_ready mit der Zeile, dann ffbooking_booking_created mit den Buchungsdaten.
		$actions = array_values(
			array_filter(
				$GLOBALS['ffbooking_test_actions'],
				static function ( $action ) {
					return 0 === strpos( $action[0], 'ffbooking_booking_' );
				}
			)
		);
		$this->assertSame( array( 'ffbooking_booking_ready', 'ffbooking_booking_created' ), array_column( $actions, 0 ) );
		$this->assertSame( 'g77', $actions[0][1][0]['google_event_id'] );

		$local = $start->setTimezone( ffbooking_timezone() );
		$this->assertSame(
			array(
				'id'               => 1,
				'name'             => 'Tom Test',
				'email'            => 'tom@example.com',
				'phone'            => '',
				'source'           => 'Startseite',
				'answers'          => array( 'Anliegen' => 'Neue Website' ),
				'token'            => $row['token'],
				'operator_token'   => $row['operator_token'],
				'event_type_id'    => 1,
				'start_utc'        => $row['start_utc'],
				'end_utc'          => $row['end_utc'],
				'start_local'      => $local->format( 'Y-m-d\TH:i:s' ),
				'end_local'        => $local->modify( '+30 minutes' )->format( 'Y-m-d\TH:i:s' ),
				'start_local_date' => $local->format( 'Y-m-d' ),
				'meet_url'         => 'https://meet.google.com/abc-defg-hij',
				'google_event_id'  => 'g77',
			),
			$actions[1][1][0]
		);
		$this->assertSame( 'erstgespraech', $actions[1][1][1]['slug'] );
	}

	public function test_google_stoerung_laesst_die_buchung_gelten() {
		$GLOBALS['ffbooking_test_http'] = array( $this->free(), $this->down(), array( 201, array( 'id' => 1 ) ) );

		$response = FFBooking_Rest::book( $this->request() );

		$this->assertSame( 201, $response->get_status() );
		$this->assertSame( '', $response->get_data()['meet_url'] );
		$this->assertCount( 2, $GLOBALS['ffbooking_test_mails'] );
		$this->assertStringContainsString( 'Booking #1 saved without a calendar entry', $this->log_text() );

		$created = array_values(
			array_filter(
				$GLOBALS['ffbooking_test_actions'],
				static function ( $action ) {
					return 'ffbooking_booking_created' === $action[0];
				}
			)
		);
		$this->assertArrayNotHasKey( 'google_event_id', $created[0][1][0], 'Ohne Eintrag bleibt der Google-Link in der Bestaetigung.' );
	}

	public function test_ohne_einwilligung_und_ohne_pflichtantwort_keine_buchung() {
		$this->assertSame( 'ffbooking_consent', FFBooking_Rest::book( $this->request( array( 'consent' => 0 ) ) )->get_error_code() );
		$this->assertSame( 'ffbooking_required', FFBooking_Rest::book( $this->request( array( 'answers' => array() ) ) )->get_error_code() );
		$this->assertSame( array(), $this->db->rows );
	}
}
