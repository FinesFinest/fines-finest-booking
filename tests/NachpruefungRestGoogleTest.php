<?php
/**
 * Nachpruefung 1.9.0, Google Kalender: Limit der Terminabfrage nur fuer Abrufe bei Google (B), Warteliste
 * ohne verlorene Eintraege (C), unklarer Ausgang beim Anlegen (D) und Hinweise (G).
 *
 * @package FinesFinestBooking
 */

require_once __DIR__ . '/support/NachpruefungRest.php';
require_once ABSPATH . 'includes/class-ffb-admin.php';

class NachpruefungRestGoogleTest extends FFBooking_Nachpruefung_Test_Case {

	private function pending() {
		return array_values( FFBooking_Google::pending_deletes() );
	}

	/**
	 * Legt Eintraege auf die Warteliste.
	 */
	private function queue( $count, array $overrides = array() ) {
		$list = array();
		for ( $i = 1; $i <= $count; $i++ ) {
			$list[ 'k' . $i ] = array_merge(
				array(
					'event'    => 'g' . $i,
					'calendar' => self::CALENDAR,
					'time'     => time(),
					'tries'    => 0,
					'booking'  => 4 + $i,
					'start'    => '2026-11-02 09:00:00',
				),
				$overrides
			);
		}
		update_option( FFBooking_Google::PENDING_OPTION, $list );
	}

	private function slots_request() {
		return new WP_REST_Request(
			array(
				'event' => 'erstgespraech',
				'days'  => 7,
			)
		);
	}

	private function slot_counters() {
		return array_values( preg_grep( '/^ffbooking_rl_slots_/', array_keys( $GLOBALS['ffbooking_test_transients'] ) ) );
	}

	private function forget_busy_cache() {
		foreach ( preg_grep( '/^ffbooking_busy_/', array_keys( $GLOBALS['ffbooking_test_transients'] ) ) as $name ) {
			delete_transient( $name );
		}
	}

	/*
	 * B: Das Limit zaehlt nur Abrufe, die Google fragen. Hinter einem Proxy teilen sich alle eine Adresse.
	 */

	public function test_b_treffer_im_zwischenspeicher_zaehlen_nicht_und_schreiben_keinen_zaehler() {
		$this->type();
		$GLOBALS['ffbooking_test_filters']['ffbooking_slots_rate_limit'] = 1;
		$GLOBALS['ffbooking_test_http']                                  = array( $this->free() );

		$this->assertSame( 200, FFBooking_Rest::slots( $this->slots_request() )->get_status() );
		$this->assertCount( 1, $this->calls(), 'Der erste Abruf fragt Google.' );
		$counters = $this->slot_counters();
		$this->assertCount( 1, $counters );
		$this->assertSame( 1, $GLOBALS['ffbooking_test_transients'][ $counters[0] ]['count'] );

		// Dieselbe Adresse (alle Besucher*innen hinter dem Proxy), das Limit von 1 ist erreicht.
		for ( $i = 0; $i < 5; $i++ ) {
			$this->assertSame( 200, FFBooking_Rest::slots( $this->slots_request() )->get_status(), 'Aus dem Zwischenspeicher gibt es weiter Antwort.' );
		}
		$this->assertCount( 1, $this->calls(), 'Google wurde nicht noch einmal gefragt.' );
		$this->assertSame( 1, $GLOBALS['ffbooking_test_transients'][ $counters[0] ]['count'], 'Kein Abruf aus dem Zwischenspeicher hat gezaehlt.' );
	}

	public function test_b_limit_erreicht_und_google_muesste_gefragt_werden() {
		$this->type();
		$GLOBALS['ffbooking_test_filters']['ffbooking_slots_rate_limit'] = 1;
		$GLOBALS['ffbooking_test_http']                                  = array( $this->free(), $this->free() );

		FFBooking_Rest::slots( $this->slots_request() );
		$this->forget_busy_cache();

		$blocked = FFBooking_Rest::slots( $this->slots_request() );
		$this->assertSame( 429, $blocked->get_status() );
		$this->assertSame( 'ffbooking_rate', $blocked->get_data()['code'] );
		$this->assertCount( 1, $this->calls(), 'Abgelehnt, bevor Google gefragt wird.' );

		// Ein anderer Zeitraum steht nicht im Zwischenspeicher und zaehlt darum auch.
		$other = new WP_REST_Request(
			array(
				'event' => 'erstgespraech',
				'days'  => 7,
				'from'  => ( new DateTimeImmutable( 'now', ffbooking_timezone() ) )->modify( '+10 days' )->format( 'Y-m-d' ),
			)
		);
		$this->assertSame( 429, FFBooking_Rest::slots( $other )->get_status() );
	}

	public function test_b_ohne_google_gibt_es_nichts_zu_drosseln() {
		$this->type();
		delete_option( FFBooking_Google::OPTION );
		$GLOBALS['ffbooking_test_filters']['ffbooking_slots_rate_limit'] = 1;

		for ( $i = 0; $i < 5; $i++ ) {
			$this->assertSame( 200, FFBooking_Rest::slots( $this->slots_request() )->get_status() );
		}
		$this->assertSame( array(), $this->slot_counters() );
		$this->assertSame( array(), $this->calls() );
	}

	public function test_b_busy_cached() {
		$from = new DateTimeImmutable( '@' . ( time() + DAY_IN_SECONDS ) );
		$to   = new DateTimeImmutable( '@' . ( time() + 2 * DAY_IN_SECONDS ) );

		$this->assertFalse( FFBooking_Google::busy_cached( $from, $to ) );

		$GLOBALS['ffbooking_test_http'] = array( $this->free() );
		$this->assertSame( array(), FFBooking_Google::get_busy( $from, $to ) );
		$this->assertTrue( FFBooking_Google::busy_cached( $from, $to ), 'Auch ein leeres Ergebnis ist ein Treffer.' );
		$this->assertFalse( FFBooking_Google::busy_cached( $from, $to->modify( '+1 day' ) ) );

		delete_option( FFBooking_Google::OPTION );
		$this->assertTrue( FFBooking_Google::busy_cached( $from, $to->modify( '+1 day' ) ), 'Ohne Verbindung fragt get_busy() nie.' );
	}

	/*
	 * C: Was waehrend eines Cron-Laufs auf die Warteliste kommt, bleibt darauf.
	 */

	public function test_c_eintrag_waehrend_des_cron_laufs_geht_nicht_verloren() {
		$this->queue( 2 );
		$booking = $this->row( array( 'id' => '9' ) );
		// Waehrend der ersten Anfrage an Google sagt jemand ab, das Loeschen scheitert, der Eintrag kommt auf die Liste.
		$GLOBALS['ffbooking_test_http'] = array(
			new FFBooking_Test_Answer(
				array( 204, null ),
				static function () use ( $booking ) {
					FFBooking_Google::queue_delete( 'neu', self::CALENDAR, $booking );
				}
			),
			$this->down(),
		);

		FFBooking_Google::retry_deletes( true );

		$pending = $this->pending();
		$this->assertSame( array( 'neu', 'g2' ), array_column( $pending, 'event' ), 'g1 ist geloescht, der neue Eintrag steht noch da, der gescheiterte rueckt ans Ende.' );
		$this->assertSame( array( 0, 1 ), array_column( $pending, 'tries' ) );
		$this->assertSame( 9, $pending[0]['booking'] );
	}

	public function test_c_lesen_und_schreiben_unter_der_sperre_und_frisch_aus_der_datenbank() {
		// Die Datenbank kennt schon einen Eintrag, den dieser Aufruf noch nicht gelesen hat.
		$GLOBALS['ffbooking_test_db_options'][ FFBooking_Google::PENDING_OPTION ] = array(
			'alt' => array(
				'event'    => 'g-alt',
				'calendar' => self::CALENDAR,
				'time'     => time(),
				'tries'    => 0,
				'booking'  => 3,
				'start'    => '',
			),
		);

		FFBooking_Google::queue_delete( 'g-neu', self::CALENDAR, $this->row() );

		$this->assertSame( array( 'g-alt', 'g-neu' ), array_column( $this->pending(), 'event' ) );
		$this->assertContains( 'options:' . FFBooking_Google::PENDING_OPTION, $GLOBALS['ffbooking_test_cache_deletes'] );
		$locks = $this->lock_queries();
		$this->assertCount( 2, $locks );
		$this->assertMatchesRegularExpression( '/GET_LOCK\(\'ffbooking_lists_[0-9a-f]{32}\', \'?3\'?\)/', $locks[0], 'Eigener Name, wenige Sekunden warten.' );
		$this->assertStringContainsString( 'RELEASE_LOCK', $locks[1] );
	}

	public function test_c_ohne_sperre_wird_trotzdem_gearbeitet() {
		foreach ( array( '0', null ) as $lock ) {
			$this->db->lock    = $lock;
			$this->db->queries = array();
			delete_option( FFBooking_Google::PENDING_OPTION );

			FFBooking_Google::queue_delete( 'g1', self::CALENDAR, $this->row() );
			$GLOBALS['ffbooking_test_http'] = array( array( 204, null ) );
			FFBooking_Google::retry_deletes( true );

			$this->assertSame( array(), $this->pending() );
			$this->assertSame( array(), array_values( preg_grep( '/RELEASE_LOCK/', $this->db->queries ) ), 'Nichts geholt, nichts freizugeben.' );
		}
	}

	public function test_c_netzanfragen_laufen_ausserhalb_der_sperre() {
		$this->queue( 1 );
		$db                             = $this->db;
		$held                           = null;
		$GLOBALS['ffbooking_test_http'] = array(
			new FFBooking_Test_Answer(
				array( 204, null ),
				static function () use ( $db, &$held ) {
					$held = count( preg_grep( '/GET_LOCK/', $db->queries ) ) - count( preg_grep( '/RELEASE_LOCK/', $db->queries ) );
				}
			),
		);

		FFBooking_Google::retry_deletes( true );

		$this->assertSame( 0, $held, 'Waehrend der Anfrage an Google haelt der Lauf keine Sperre.' );
		$this->assertCount( 2, $this->lock_queries(), 'Geholt wird sie erst zum Zurueckschreiben.' );
	}

	/*
	 * D: Unklarer Ausgang beim Anlegen. Der Cron sieht nach, bevor er loescht.
	 */

	/**
	 * Legt den Kalendereintrag an, Google antwortet nicht. Liefert die eigene ID des Eintrags.
	 */
	private function unclear_insert( array $booking ) {
		$type                           = $this->type();
		$GLOBALS['ffbooking_test_http'] = array( $this->timeout() );

		$this->assertInstanceOf( WP_Error::class, FFBooking_Google::create_event( FFBooking_Bookings::payload( $booking ), $type ) );

		$pending = $this->pending();
		$this->assertCount( 1, $pending );
		$this->assertTrue( $pending[0]['adopt'] );
		$this->assertSame( 5, $pending[0]['booking'] );
		$this->assertSame( $booking['start_utc'], $pending[0]['start'] );
		$GLOBALS['ffbooking_test_http_calls'] = array();

		return $pending[0]['event'];
	}

	private function google_updates() {
		return array_values(
			array_filter(
				$this->db->updates,
				static function ( $update ) {
					return array_key_exists( 'google_event_id', $update['data'] );
				}
			)
		);
	}

	public function test_d_doch_angelegter_eintrag_wird_uebernommen_statt_geloescht() {
		$this->db->booking = $this->row();
		$event_id          = $this->unclear_insert( $this->db->booking );

		$GLOBALS['ffbooking_test_http'] = array(
			array(
				200,
				array(
					'id'          => $event_id,
					'status'      => 'confirmed',
					'hangoutLink' => 'https://meet.google.com/doch-noch-da',
				),
			),
		);
		FFBooking_Google::retry_deletes( true );

		$this->assertSame( array( 'GET' ), $this->methods(), 'Nachsehen, nicht loeschen.' );
		$this->assertStringContainsString( '/calendars/' . rawurlencode( self::CALENDAR ) . '/events/' . $event_id, $this->calls()[0]['url'] );
		$updates = $this->google_updates();
		$this->assertCount( 1, $updates );
		$this->assertSame( array( 'id' => 5 ), $updates[0]['where'] );
		$this->assertSame( $event_id, $updates[0]['data']['google_event_id'] );
		$this->assertSame( 'https://meet.google.com/doch-noch-da', $updates[0]['data']['meet_url'] );
		$this->assertSame( self::CALENDAR, $updates[0]['data']['google_calendar_id'] );
		$this->assertSame( array(), $this->pending() );
		$this->assertStringContainsString( 'Booking #5: Google created the calendar entry after all. It is linked to the booking again.', $this->log_text() );
	}

	public function test_d_meet_link_aus_den_einstiegspunkten() {
		$this->db->booking = $this->row();
		$event_id          = $this->unclear_insert( $this->db->booking );

		$GLOBALS['ffbooking_test_http'] = array(
			array(
				200,
				array(
					'id'             => $event_id,
					'conferenceData' => array(
						'entryPoints' => array(
							array(
								'entryPointType' => 'video',
								'uri'            => 'https://meet.google.com/ueber-entry',
							),
						),
					),
				),
			),
		);
		FFBooking_Google::retry_deletes( true );

		$this->assertSame( 'https://meet.google.com/ueber-entry', $this->google_updates()[0]['data']['meet_url'], 'Dieselbe Logik wie in create_event().' );
	}

	public function test_d_nie_angelegt_ist_erledigt() {
		$this->db->booking = $this->row();
		$this->unclear_insert( $this->db->booking );

		$GLOBALS['ffbooking_test_http'] = array( array( 404, array( 'error' => array( 'message' => 'Not Found' ) ) ) );
		FFBooking_Google::retry_deletes( true );

		$this->assertSame( array( 'GET' ), $this->methods() );
		$this->assertSame( array(), $this->google_updates() );
		$this->assertSame( array(), $this->pending() );
	}

	public function test_d_passt_die_buchung_nicht_mehr_wird_geloescht_wie_bisher() {
		$found = static function ( $id ) {
			return array(
				200,
				array(
					'id'          => $id,
					'hangoutLink' => 'https://meet.google.com/x',
				),
			);
		};
		$cases = array(
			'abgesagt'         => array( 'status' => 'cancelled' ),
			'verschoben'       => array( 'start_utc' => $this->start()->modify( '+1 day' )->format( 'Y-m-d H:i:s' ) ),
			'anderer Eintrag'  => array( 'google_event_id' => 'g-anderer' ),
		);

		foreach ( $cases as $label => $change ) {
			$this->db->updates = array();
			$this->db->booking = $this->row();
			$event_id          = $this->unclear_insert( $this->db->booking );
			$this->db->booking = $this->row( $change );

			$GLOBALS['ffbooking_test_http'] = array( $found( $event_id ), array( 204, null ) );
			FFBooking_Google::retry_deletes( true );

			$this->assertSame( array( 'GET', 'DELETE' ), $this->methods(), $label );
			$this->assertStringContainsString( '/events/' . $event_id, $this->calls()[1]['url'], $label );
			$this->assertSame( array(), $this->google_updates(), $label );
			$this->assertSame( array(), $this->pending(), $label );
		}

		// Die Buchung gibt es nicht mehr (aufgeraeumt): ebenfalls loeschen.
		$this->db->booking              = $this->row();
		$event_id                       = $this->unclear_insert( $this->db->booking );
		$this->db->booking              = null;
		$GLOBALS['ffbooking_test_http'] = array( $found( $event_id ), array( 204, null ) );
		FFBooking_Google::retry_deletes( true );
		$this->assertSame( array( 'GET', 'DELETE' ), $this->methods() );
	}

	public function test_d_antwortet_google_beim_nachsehen_nicht_bleibt_der_eintrag_stehen() {
		$this->db->booking = $this->row();
		$this->unclear_insert( $this->db->booking );

		$GLOBALS['ffbooking_test_http'] = array( $this->down() );
		FFBooking_Google::retry_deletes( true );

		$this->assertSame( array( 'GET' ), $this->methods(), 'Ohne Antwort wird nichts geloescht.' );
		$pending = $this->pending();
		$this->assertSame( array( 1 ), array_column( $pending, 'tries' ) );
		$this->assertTrue( $pending[0]['adopt'] );
	}

	public function test_d_gewoehnliche_eintraege_werden_ohne_nachsehen_geloescht() {
		$this->queue( 1 );
		$GLOBALS['ffbooking_test_http'] = array( array( 204, null ) );

		FFBooking_Google::retry_deletes( true );

		$this->assertSame( array( 'DELETE' ), $this->methods() );
	}

	/*
	 * G: Hinweise.
	 */

	public function test_g_fehlerseite_von_google_wird_fuer_log_und_mail_gekuerzt() {
		$type = $this->type();
		$html = '<html><head><title>Error 502</title><style>body{color:red}</style></head><body><h1>Bad Gateway</h1><p>' . str_repeat( 'Lorem ipsum dolor sit amet. ', 300 ) . '</p></body></html>';

		$GLOBALS['ffbooking_test_http'] = array( array( 502, $html ) );
		$error                          = FFBooking_Google::create_event( FFBooking_Bookings::payload( $this->row() ), $type );

		$this->assertInstanceOf( WP_Error::class, $error );
		$this->assertLessThan( 340, mb_strlen( $error->get_error_message() ) );
		$this->assertStringNotContainsString( '<', $error->get_error_message() );
		$this->assertStringContainsString( 'Bad Gateway', $error->get_error_message() );
		$this->assertLessThanOrEqual( 303, mb_strlen( $error->get_error_data()['message'] ), 'Auch die Angabe fuer die Stoerungsmeldung.' );
		$this->assertSame( 502, $error->get_error_data()['status'] );
		$this->assertLessThan( 360, mb_strlen( get_option( 'ffbooking_google_log' )[0]['text'] ) );

		$this->assertSame( 'kurz', FFBooking_Google::short_error( " <b>kurz</b>\n" ) );
		$this->assertSame( str_repeat( 'ä', 300 ) . '...', FFBooking_Google::short_error( str_repeat( 'ä', 400 ) ) );
		$this->assertSame( '', FFBooking_Google::short_error( array( 'kein Text' ) ) );
		$this->assertStringContainsString( 'FFBooking_Google::short_error( $google->get_error_message() )', file_get_contents( ABSPATH . 'includes/class-ffb-bookings.php' ), 'Auch die Mail nach dem Verschieben kuerzt.' );
	}

	public function test_g_aufgeben_schickt_eine_sammelmail_je_lauf() {
		$this->queue( 3, array( 'tries' => 9 ) );
		$list                  = get_option( FFBooking_Google::PENDING_OPTION );
		$list['k3']['booking'] = 6; // Termin und Sperrzeit derselben Buchung.
		update_option( FFBooking_Google::PENDING_OPTION, $list );
		$GLOBALS['ffbooking_test_http'] = array( $this->down(), $this->down(), $this->down() );

		FFBooking_Google::retry_deletes( true );

		$this->assertSame( array(), $this->pending() );
		$this->assertCount( 1, $GLOBALS['ffbooking_test_mails'], 'Eine Mail fuer den ganzen Lauf.' );
		$mail = $GLOBALS['ffbooking_test_mails'][0];
		$this->assertSame( 'tech@example.com', $mail['to'] );
		$this->assertStringContainsString( 'Calendar entries could not be deleted (bookings #5, #6)', $mail['subject'] );
		$this->assertStringContainsString( 'for these bookings and has stopped trying: #5, #6.', $mail['body'] );
		$this->assertSame( 3, substr_count( $this->log_text(), 'The plugin has stopped trying.' ), 'Im Log steht weiter jeder Eintrag.' );
	}

	public function test_g_trennen_leert_die_warteliste() {
		$this->queue( 2 );
		set_transient( FFBooking_Google::RETRY_TRANSIENT, time() );
		$GLOBALS['ffbooking_test_http'] = array( array( 200, array() ) );

		FFBooking_Google::disconnect();

		$this->assertFalse( get_option( FFBooking_Google::PENDING_OPTION ) );
		$this->assertFalse( get_transient( FFBooking_Google::RETRY_TRANSIENT ) );
		$this->assertFalse( FFBooking_Google::is_connected() );
	}
}
