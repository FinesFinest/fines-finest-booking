<?php
/**
 * Nachpruefung 1.9.0, Schnittstelle, Brevo, Datenbank und Platzhalter: Versuche beim Verschieben (A),
 * Loeschliste bei Brevo (C), Einplanung ohne Kennung (E), Upgrade unter der Sperre (F) und Vorname (H).
 *
 * @package FinesFinestBooking
 */

require_once __DIR__ . '/support/NachpruefungRest.php';
require_once ABSPATH . 'includes/class-ffb-admin.php';

if ( ! defined( 'FFBOOKING_DB_VERSION' ) ) {
	define( 'FFBOOKING_DB_VERSION', 6 );
}

class NachpruefungRestMiscTest extends FFBooking_Nachpruefung_Test_Case {

	/**
	 * Uhr der Brevo-Tests: 1. Maerz 2026, 12 Uhr UTC. Die Beispielbuchung erinnert am 2. Maerz um 9 Uhr.
	 */
	private function brevo_clock() {
		$GLOBALS['ffbooking_test_now'] = $this->utc( '2026-03-01 12:00:00' );
	}

	private function brevo_list( $count, $at = null ) {
		$list = array();
		for ( $i = 1; $i <= $count; $i++ ) {
			$list[ 'm-' . $i ] = array(
				'booking' => $i,
				'at'      => null === $at ? $this->utc( '2026-03-02 09:00:00' ) : $at,
			);
		}
		update_option( FFBooking_Brevo_Mails::PENDING_OPTION, $list );
	}

	/*
	 * A: Jeder Versuch zu verschieben zaehlt, bevor Google gefragt wird.
	 */

	public function test_a_versuche_mit_ungueltiger_zeit_sind_begrenzt() {
		$this->type();
		$this->db->booking = $this->row();
		// Drei Uhr nachts liegt ausserhalb der buchbaren Zeiten.
		$night   = ( new DateTimeImmutable( 'now', ffbooking_timezone() ) )->modify( '+4 days' )->setTime( 3, 0, 0 )->setTimezone( new DateTimeZone( 'UTC' ) );
		$request = new WP_REST_Request(
			array_merge(
				FFBooking_Rest_Probe::guard(),
				array(
					'reschedule_token' => str_repeat( 'ab', 24 ),
					'event'            => 'erstgespraech',
					'start'            => $night->format( 'Y-m-d\TH:i:s\Z' ),
				)
			)
		);

		$GLOBALS['ffbooking_test_http'] = array_fill( 0, FFBooking_Rest::MOVE_TRY_LIMIT + 5, $this->free() );
		for ( $i = 0; $i < FFBooking_Rest::MOVE_TRY_LIMIT; $i++ ) {
			$result = FFBooking_Rest::reschedule( $request );
			$this->assertInstanceOf( WP_Error::class, $result );
			$this->assertSame( 'ffbooking_slot_gone', $result->get_error_code() );
		}
		$this->assertCount( FFBooking_Rest::MOVE_TRY_LIMIT, $this->calls(), 'Jeder Versuch hat Google frisch gefragt.' );

		$blocked = FFBooking_Rest::reschedule( $request );
		$this->assertSame( 'ffbooking_rate', $blocked->get_error_code() );
		$this->assertSame( array( 'status' => 429 ), $blocked->get_error_data() );
		$this->assertStringStartsWith( 'Too many attempts to move this appointment. Please try again in an hour or get in touch directly: ', $blocked->get_error_message() );
		$this->assertCount( FFBooking_Rest::MOVE_TRY_LIMIT, $this->calls(), 'Abgelehnt, bevor Google gefragt wird.' );
		$this->assertSame( array(), $this->db->updates, 'Verschoben wurde nichts.' );

		// Eine Stunde spaeter ist wieder Platz. Der Zaehler gilt je Buchung, nicht je Adresse.
		$GLOBALS['ffbooking_test_now'] = time() + HOUR_IN_SECONDS + 1;
		$this->assertSame( 'ffbooking_slot_gone', FFBooking_Rest::reschedule( $request )->get_error_code() );
		$this->assertSame( 1, get_transient( 'ffbooking_rl_movetry_5' )['count'] );
	}

	/*
	 * C: Loeschliste bei Brevo.
	 */

	public function test_c_brevo_eintrag_waehrend_des_cron_laufs_geht_nicht_verloren() {
		$this->brevo_clock();
		$this->brevo_list( 1 );
		$booking = $this->booking(
			array(
				'id'                => 77,
				'status'            => 'cancelled',
				'brevo_reminder_id' => 'm-neu',
			)
		);
		// Waehrend der Cron auf Brevo wartet, scheitert bei einer Absage das Loeschen ihrer Erinnerung.
		$GLOBALS['ffbooking_test_http'] = array(
			new FFBooking_Test_Answer(
				array( 204, null ),
				static function () use ( $booking ) {
					FFBooking_Brevo_Mails::forget_reminder( $booking );
				}
			),
			array( 500, array( 'message' => 'Internal error' ) ),
		);

		FFBooking_Brevo_Mails::retry_deletes( true );

		$pending = FFBooking_Brevo_Mails::pending();
		$this->assertSame( array( 'm-neu' ), array_keys( $pending ), 'm-1 ist geloescht, der neue Eintrag steht noch da.' );
		$this->assertSame( 77, $pending['m-neu']['booking'] );
		$this->assertContains( 'options:' . FFBooking_Brevo_Mails::PENDING_OPTION, $GLOBALS['ffbooking_test_cache_deletes'], 'Frisch gelesen.' );
		$this->assertCount( 4, $this->lock_queries(), 'Einreihen und Zurueckschreiben je unter der Sperre.' );
	}

	public function test_c_brevo_hoechstens_zehn_je_lauf() {
		$this->brevo_clock();
		$this->brevo_list( 12 );
		$GLOBALS['ffbooking_test_http'] = array_fill( 0, 12, array( 204, null ) );

		FFBooking_Brevo_Mails::retry_deletes( true );

		$this->assertCount( FFBooking_Brevo_Mails::DELETE_BATCH, $this->calls() );
		$this->assertSame( array( 'm-11', 'm-12' ), array_keys( FFBooking_Brevo_Mails::pending() ) );
	}

	public function test_c_brevo_ohne_antwort_ist_fuer_diesen_lauf_schluss() {
		$this->brevo_clock();
		$this->brevo_list( 3 );
		$GLOBALS['ffbooking_test_http'] = array( new WP_Error( 'http_request_failed', 'cURL error 28: Operation timed out after 5001 milliseconds' ) );

		FFBooking_Brevo_Mails::retry_deletes( true );

		$this->assertCount( 1, $this->calls(), 'Bei einem Ausfall wartet der Cron nur eine Zeitueberschreitung lang.' );
		$this->assertSame( array( 'm-2', 'm-3', 'm-1' ), array_keys( FFBooking_Brevo_Mails::pending() ), 'Der versuchte Eintrag rueckt ans Ende.' );
		$this->assertSame( array(), $GLOBALS['ffbooking_test_mails'] );
	}

	public function test_c_brevo_antwortet_mit_fehler_geht_der_lauf_weiter() {
		$this->brevo_clock();
		$this->brevo_list( 3 );
		$GLOBALS['ffbooking_test_http'] = array(
			array( 500, array( 'message' => 'Internal error' ) ),
			array( 204, null ),
			array( 404, array( 'message' => 'not found' ) ),
		);

		FFBooking_Brevo_Mails::retry_deletes( true );

		$this->assertCount( 3, $this->calls() );
		$this->assertSame( array( 'm-1' ), array_keys( FFBooking_Brevo_Mails::pending() ) );
	}

	public function test_c_schluessel_entfernt_versucht_die_ganze_liste() {
		$this->brevo_clock();
		$this->brevo_list( 12 );
		$GLOBALS['ffbooking_test_http'] = array_fill( 0, 12, array( 204, null ) );

		$this->assertSame( array(), FFBooking_Brevo_Mails::release_scheduled(), 'Der letzte Versuch mit dem alten Schluessel gilt allen Eintraegen.' );
		$this->assertCount( 12, $this->calls() );
	}

	/*
	 * E: Brevo nimmt die Erinnerung an, nennt aber keine Kennung.
	 */

	public function test_e_ohne_kennung_in_der_antwort_gilt_die_eigene() {
		$this->brevo_clock();
		$this->choose( array( 'reminder' => 12 ) );
		$GLOBALS['ffbooking_test_http'] = array( array( 201, array() ) );

		$this->assertTrue( FFBooking_Brevo_Mails::maybe_schedule( $this->booking(), PlaceholdersTest::event() ) );

		$batch = $this->calls()[0]['body']['batchId'];
		$last  = end( $this->db->updates );
		$this->assertNotSame( '', $batch );
		$this->assertSame( $batch, $last['data']['brevo_reminder_id'], 'Sonst stuende die Buchung auf eingeplant ohne Kennung.' );
		$this->assertSame( 'scheduled', $last['data']['reminder_state'] );
	}

	public function test_e_kennung_aus_der_antwort_geht_weiter_vor() {
		$this->brevo_clock();
		$this->choose( array( 'reminder' => 12 ) );
		$GLOBALS['ffbooking_test_http'] = array( array( 201, array( 'messageId' => '<sched-1@smtp-relay.mailin.fr>' ) ) );

		FFBooking_Brevo_Mails::maybe_schedule( $this->booking(), PlaceholdersTest::event() );

		$this->assertSame( '<sched-1@smtp-relay.mailin.fr>', end( $this->db->updates )['data']['brevo_reminder_id'] );
	}

	public function test_e_cron_oeffnet_eingeplante_ohne_kennung_wenn_der_zeitpunkt_erreicht_ist() {
		$GLOBALS['ffbooking_test_now'] = $this->utc( '2026-03-02 09:05:00' );

		FFBooking_Cron::send_reminders();

		$queries = array_values( preg_grep( '/^(UPDATE|SELECT \*)/', $this->db->queries ) );
		$this->assertSame(
			"UPDATE wp_ffbooking_bookings SET reminder_state = 'open', reminder_sent = 0 WHERE status = 'confirmed' AND reminder_state = 'scheduled' AND reminder_at IS NOT NULL AND reminder_at <= '2026-03-02 09:05:00' AND start_utc > '2026-03-02 09:05:00' AND ( brevo_reminder_id IS NULL OR brevo_reminder_id = '' )",
			$queries[0],
			'Nur bestaetigte, faellige, kuenftige Termine ohne Kennung. Eine laufende Einplanung hat reminder_at in der Zukunft.'
		);
		$this->assertStringStartsWith( 'SELECT * FROM wp_ffbooking_bookings', $queries[2], 'Danach die Abfrage der faelligen: Derselbe Lauf verschickt.' );
		$this->assertStringContainsString( "reminder_state = 'open'", $queries[2] );
	}

	/*
	 * F: Nach dem Holen der Sperre zaehlt der Stand der Datenbank, nicht der Zwischenspeicher.
	 */

	public function test_f_upgrade_laeuft_nicht_noch_einmal_wenn_ein_anderer_aufruf_fertig_ist() {
		$GLOBALS['ffbooking_test_dbdelta'] = array();
		// Dieser Aufruf hat den alten Stand gelesen. In der Datenbank steht schon der neue.
		update_option( 'ffbooking_db_version', 5 );
		$GLOBALS['ffbooking_test_db_options'] = array(
			'ffbooking_db_version'            => FFBOOKING_DB_VERSION,
			FFBooking_Install::REVISION_OPTION => FFBooking_Install::SCHEMA_REVISION,
		);

		$this->assertTrue( FFBooking_Install::maybe_upgrade( true ) );

		$this->assertContains( 'options:alloptions', $GLOBALS['ffbooking_test_cache_deletes'] );
		$this->assertSame( array(), $GLOBALS['ffbooking_test_dbdelta'], 'Kein zweites dbDelta.' );
		$this->assertSame( array(), array_values( preg_grep( '/SHOW|^UPDATE|^ALTER|^RENAME/', $this->db->queries ) ), 'Keine Arbeit an den Tabellen.' );
		$locks = $this->lock_queries();
		$this->assertCount( 2, $locks, 'Sperre geholt und wieder freigegeben.' );
		$this->assertStringContainsString( 'ffbooking_upgrade_', $locks[0] );
		$this->assertSame( FFBOOKING_DB_VERSION, get_option( 'ffbooking_db_version' ) );

		unset( $GLOBALS['ffbooking_test_dbdelta'] );
	}

	public function test_f_cache_verwerfen_raeumt_auch_einzeln_gespeicherte_optionen() {
		FFBooking_Install::forget_option_cache( array( 'ffbooking_eins', 'ffbooking_zwei' ) );

		$this->assertSame( array( 'options:alloptions', 'options:ffbooking_eins', 'options:ffbooking_zwei' ), $GLOBALS['ffbooking_test_cache_deletes'] );
	}

	/*
	 * H: Vorname.
	 */

	public function test_h_vorname() {
		$cases = array(
			// Neben Anrede oder Titel nur ein Wort: der ganze Name, "Hallo Herr Müller".
			'Herr Müller'                   => 'Herr Müller',
			'Frau Dr. Meier'                => 'Frau Dr. Meier',
			'Herr. Müller'                  => 'Herr. Müller',
			'Mr Smith'                      => 'Mr Smith',
			'Mrs. Smith'                    => 'Mrs. Smith',
			'Ms Jones'                      => 'Ms Jones',
			'Dr. Schmidt, M.A.'             => 'Dr. Schmidt, M.A.',
			// Woerter ohne Buchstaben zaehlen nicht.
			'😀 Anna'                        => 'Anna',
			'*** Anna Schmidt'              => 'Anna',
			'Herr 😀 Müller'                 => 'Herr 😀 Müller',
			'😀'                             => '😀',
			// Nach dem Komma nur Titel oder Kuerzel: keine Komma-Regel.
			'Schmidt, M.A.'                 => 'Schmidt',
			'Schmidt, B.Sc.'                => 'Schmidt',
			'Schmidt, Dr.'                  => 'Schmidt, Dr.',
			'Anna Schmidt, M.A.'            => 'Anna',
			// Genau ein Wort nach dem Komma: der Vorname, auch bei mehreren Woertern davor.
			'von Meier, Anna'               => 'Anna',
			'van der Berg, Dr. Jan'         => 'Jan',
			// Was vorher stimmte, stimmt weiter.
			'Dr. Anna Schmidt'              => 'Anna',
			'Müller, Anna'                  => 'Anna',
			'Müller, Anna Lena'             => 'Anna',
			'Anna-Lena Meier'               => 'Anna-Lena',
			'Prof. Dr. med. Max Mustermann' => 'Max',
			'Anna'                          => 'Anna',
			'Dipl.-Ing. Jo Weber'           => 'Jo',
			'Mag. Eva Huber'                => 'Eva',
			'Frau Dr. Petra Klein'          => 'Petra',
			'Müller,'                       => 'Müller',
			'Dr.'                           => 'Dr.',
			'Prof. Dr.'                     => 'Prof. Dr.',
			''                              => '',
		);

		foreach ( $cases as $name => $first ) {
			$this->assertSame( $first, FFBooking_Placeholders::first_name( $name ), 'Name: "' . $name . '"' );
		}

		$this->assertTrue( FFBooking_Placeholders::is_title( 'Herr' ) );
		$this->assertTrue( FFBooking_Placeholders::is_title( 'frau.' ) );
		$this->assertFalse( FFBooking_Placeholders::is_title( 'M.A.' ) );
	}
}
