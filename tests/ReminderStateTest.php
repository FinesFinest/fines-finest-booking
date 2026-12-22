<?php
/**
 * Tests fuer Schema 6: Umstellung von reminder_sent, Erinnerungszeitpunkt je Termintyp, Cron.
 *
 * @package FinesFinestBooking
 */

use PHPUnit\Framework\TestCase;

class ReminderStateTest extends TestCase {

	/**
	 * Fake-Datenbank.
	 *
	 * @var FFBooking_Fake_Wpdb
	 */
	protected $db;

	protected function setUp(): void {
		$this->db                          = new FFBooking_Fake_Wpdb();
		$GLOBALS['wpdb']                   = $this->db;
		$GLOBALS['ffbooking_test_options'] = array( 'admin_email' => 'fine@example.com' );
		$GLOBALS['ffbooking_test_mails']   = array();
	}

	protected function tearDown(): void {
		unset( $GLOBALS['wpdb'], $GLOBALS['ffbooking_test_now'], $GLOBALS['ffbooking_test_mails'] );
		$GLOBALS['ffbooking_test_options'] = array();
	}

	/**
	 * Zeitstempel eines UTC-Zeitpunkts.
	 *
	 * @param string $when Datum und Uhrzeit in UTC.
	 * @return int
	 */
	private function utc( $when ) {
		return ( new DateTimeImmutable( $when, new DateTimeZone( 'UTC' ) ) )->getTimestamp();
	}

	/**
	 * Umstellung: reminder_sent = 1 wird verschickt, sonst offen. Zeitpunkt nach dem Termintyp.
	 */
	public function test_umstellung_der_felder() {
		$this->assertSame(
			array(
				'reminder_state' => 'sent',
				'reminder_at'    => '2026-03-02 09:00:00',
			),
			FFBooking_Install::legacy_reminder_fields( '2026-03-03 09:00:00', 1, 1440 )
		);
		$this->assertSame(
			array(
				'reminder_state' => 'open',
				'reminder_at'    => '2026-03-03 08:00:00',
			),
			FFBooking_Install::legacy_reminder_fields( '2026-03-03 09:00:00', 0, 60 )
		);
		$this->assertSame( '2026-03-02 09:00:00', FFBooking_Install::legacy_reminder_fields( '2026-03-03 09:00:00', 0, null )['reminder_at'], 'Ohne Termintyp: 24 Stunden.' );
		$this->assertSame( 'open', FFBooking_Install::legacy_reminder_fields( 'kaputt', 0 )['reminder_state'] );
		$this->assertNull( FFBooking_Install::legacy_reminder_fields( 'kaputt', 0 )['reminder_at'], 'Kaputtes Datum: kein Zeitpunkt, der Cron fasst es nicht an.' );
	}

	/**
	 * Die Umstellung fasst nur Zeilen ohne Zustand an und loescht nichts.
	 */
	public function test_umstellung_der_buchungen() {
		// Seit den Restpunkten der Pruefrunde 1.9.0 (R3) in Mengen-UPDATEs je Termintyp statt Zeile fuer Zeile.
		// Die Einzelheiten prueft tests/RestpunkteServerInstallTest.php.
		$this->db->results = array(
			array(
				array(
					'id'               => '1',
					'reminder_minutes' => '60',
				),
			),
		);

		$this->assertTrue( FFBooking_Install::migrate_reminders() );
		$this->assertStringNotContainsString( 'DELETE', implode( ' ', $this->db->queries ) );
		$this->assertSame( array(), $this->db->updates, 'Keine Zeile wird einzeln geschrieben.' );

		$updates = array_values(
			array_filter(
				$this->db->queries,
				static function ( $q ) {
					return 0 === strpos( $q, 'UPDATE wp_ffbooking_bookings' );
				}
			)
		);
		$this->assertCount( 4, $updates, 'Je Termintyp verschickt und offen, dazu zweimal der Rest ohne Termintyp.' );
		foreach ( $updates as $sql ) {
			$this->assertStringContainsString( "WHERE reminder_state = ''", $sql, 'Nur, wenn noch nicht umgestellt.' );
			$this->assertStringNotContainsString( 'reminder_sent =', strstr( $sql, 'WHERE', true ), 'Das alte Feld bleibt, wie es ist.' );
		}
		$this->assertStringContainsString( "reminder_state = 'sent'", $updates[0] );
		$this->assertMatchesRegularExpression( "/INTERVAL '?60'? MINUTE/", $updates[0], 'Zeitpunkt nach dem Termintyp.' );
		$this->assertMatchesRegularExpression( "/reminder_sent = 1 AND \( '?1'? = 0 OR event_type_id = '?1'? \)$/", $updates[0] );
		$this->assertStringContainsString( "reminder_state = 'open'", $updates[1] );
		$this->assertMatchesRegularExpression( "/reminder_sent <> 1 AND \( '?1'? = 0 OR event_type_id = '?1'? \)$/", $updates[1] );
		$this->assertMatchesRegularExpression( "/INTERVAL '?1440'? MINUTE/", $updates[2], 'Ohne Termintyp: 24 Stunden.' );
		// Nummer 0 heisst: alle, die noch ohne Zustand sind ("0 = 0" macht die Bedingung zum Termintyp wahr).
		$this->assertMatchesRegularExpression( "/AND \( '?0'? = 0 OR event_type_id = '?0'? \)$/", $updates[2] );
	}

	/**
	 * Pruefbericht Nr. 5: Fehlen die neuen Spalten, scheitert schon das Lesen. wpdb gibt dann ein
	 * leeres Feld zurueck, nie null, und die Meldung steht in last_error. Das ist ein Fehler,
	 * die Schemaversion bleibt alt.
	 */
	public function test_umstellung_meldet_fehlende_spalte_beim_lesen() {
		$this->db->results    = array();
		$this->db->last_error = "Unknown column 'b.reminder_state' in 'where clause'";

		$result = FFBooking_Install::migrate_reminders();

		$this->assertInstanceOf( 'WP_Error', $result );
		$this->assertSame( "Unknown column 'b.reminder_state' in 'where clause'", $result->get_error_data()['error'] );
		$this->assertSame( array(), $this->db->updates );
	}

	/**
	 * Pruefbericht Nr. 5: Vor dem Speichern der Schemaversion muessen die Spalten von Schema 6 da sein.
	 * dbDelta kann teilweise scheitern: Tabelle da, neue Spalten nicht.
	 */
	public function test_fehlende_spalten_werden_erkannt() {
		$types = array( 'id', 'slug', 'title', 'mail_texts', 'mail_language', 'reminder_minutes', 'allow_reschedule', 'allow_switch_to', 'requires_approval', 'hold_hours', 'followup_minutes' );
		$books = array( 'id', 'start_utc', 'reminder_sent', 'reminder_at', 'reminder_state', 'brevo_reminder_id', 'ics_sequence', 'rescheduled_from', 'rescheduled_at', 'cancel_message', 'cancelled_by', 'operator_token', 'google_calendar_id', 'hold_until', 'confirmed_at', 'created_by', 'followup_at', 'followup_state', 'brevo_off' );

		$this->db->cols = array( $types, $books );
		$this->assertSame( array(), FFBooking_Install::missing_columns() );
		$this->assertStringContainsString( 'SHOW COLUMNS FROM wp_ffbooking_event_types', $this->db->queries[0] );
		$this->assertStringContainsString( 'SHOW COLUMNS FROM wp_ffbooking_bookings', $this->db->queries[1] );

		$this->db->cols = array( $types, array( 'id', 'start_utc', 'reminder_sent' ) );
		$missing        = FFBooking_Install::missing_columns();
		$this->assertContains( 'wp_ffbooking_bookings.reminder_state', $missing );
		$this->assertContains( 'wp_ffbooking_bookings.operator_token', $missing );
		$this->assertContains( 'wp_ffbooking_bookings.google_calendar_id', $missing, 'Restpunkte R2b: Kalender je Buchung.' );
		$this->assertCount( 16, $missing, 'Zehn aus Schema 6, sechs aus Schema 7.' );

		$this->db->cols = array( array( 'id', 'slug', 'title' ), $books );
		$this->assertSame(
			array(
				'wp_ffbooking_event_types.mail_texts',
				'wp_ffbooking_event_types.mail_language',
				'wp_ffbooking_event_types.reminder_minutes',
				'wp_ffbooking_event_types.allow_reschedule',
				'wp_ffbooking_event_types.allow_switch_to',
				'wp_ffbooking_event_types.requires_approval',
				'wp_ffbooking_event_types.hold_hours',
				'wp_ffbooking_event_types.followup_minutes',
			),
			FFBooking_Install::missing_columns()
		);
	}

	/**
	 * Erinnerungszeit je Termintyp: ab Werk 24 Stunden, mindestens 5 Minuten, hoechstens 30 Tage.
	 */
	public function test_erinnerungszeit_grenzen() {
		$this->assertSame( 1440, FFBooking_Cron::reminder_minutes( array() ) );
		$this->assertSame( 1440, FFBooking_Cron::reminder_minutes( null ) );
		$this->assertSame( 10, FFBooking_Cron::reminder_minutes( array( 'reminder_minutes' => 10 ) ) );
		$this->assertSame( 5, FFBooking_Cron::clamp_minutes( 1 ) );
		$this->assertSame( 43200, FFBooking_Cron::clamp_minutes( 999999 ) );
		$this->assertSame( 1440, FFBooking_Cron::clamp_minutes( 0 ), 'Kein Wert: ab Werk.' );

		$start = new DateTimeImmutable( '2026-03-03 09:00:00', new DateTimeZone( 'UTC' ) );
		$this->assertSame( '2026-03-03 08:50:00', FFBooking_Cron::reminder_at( $start, array( 'reminder_minutes' => 10 ) )->format( 'Y-m-d H:i:s' ) );
		$this->assertSame( '2026-03-02 09:00:00', FFBooking_Cron::reminder_at( '2026-03-03 09:00:00', null )->format( 'Y-m-d H:i:s' ) );
	}

	/**
	 * Kurzfristig gebucht heisst: Erinnerungszeit plus eine Stunde. Bei 10 Minuten also 70 Minuten.
	 */
	public function test_kurzfristig_mit_eigener_erinnerungszeit() {
		$now   = $this->utc( '2026-03-03 07:00:00' );
		$start = new DateTimeImmutable( '2026-03-03 08:10:00', new DateTimeZone( 'UTC' ) );

		$this->assertTrue( FFBooking_Cron::reminder_needed( $start, $now, 10 ), 'Genau 70 Minuten.' );
		$this->assertFalse( FFBooking_Cron::reminder_needed( $start->modify( '-1 second' ), $now, 10 ) );
	}

	/**
	 * Neue Buchung: offen mit Zeitpunkt, kurzfristig oder abgeschaltet aus.
	 */
	public function test_felder_fuer_neue_buchung() {
		$event = PlaceholdersTest::event();
		$now   = $this->utc( '2026-03-01 09:00:00' );
		$start = new DateTimeImmutable( '2026-03-03 09:00:00', new DateTimeZone( 'UTC' ) );

		$this->assertSame(
			array(
				'reminder_at'    => '2026-03-02 09:00:00',
				'reminder_state' => 'open',
			),
			FFBooking_Cron::initial_fields( $event, $start, $now )
		);

		$this->assertSame( 'off', FFBooking_Cron::initial_fields( $event, $start, $this->utc( '2026-03-02 09:00:00' ) )['reminder_state'], 'Kurzfristig gebucht.' );

		$aus = PlaceholdersTest::event( array( 'mail_texts' => array( 'reminder' => array( 'send' => 'off' ) ) ) );
		$this->assertSame( 'off', FFBooking_Cron::initial_fields( $aus, $start, $now )['reminder_state'], 'Erinnerung beim Termintyp aus.' );
	}

	/**
	 * Eigenes Intervall von 15 Minuten fuer WP-Cron.
	 */
	public function test_intervall_15_minuten() {
		$schedules = FFBooking_Cron::add_interval( array( 'hourly' => array( 'interval' => 3600 ) ) );

		$this->assertSame( 900, $schedules['ffbooking_15min']['interval'] );
		$this->assertArrayHasKey( 'hourly', $schedules, 'Andere Intervalle bleiben.' );
	}

	/**
	 * Der Cron fragt nur offene, faellige Erinnerungen zu kuenftigen Terminen ab und verschickt sie.
	 */
	public function test_cron_verschickt_faellige() {
		$GLOBALS['ffbooking_test_now'] = $this->utc( '2026-03-02 09:05:00' );

		$booking           = PlaceholdersTest::booking( array( 'reminder_state' => 'open', 'reminder_at' => '2026-03-02 09:00:00', 'status' => 'confirmed' ) );
		$this->db->results = array( array( $booking ) );
		$this->db->row     = $this->event_row();

		FFBooking_Cron::send_reminders();

		$query = $this->db->queries[3]; // Abfrage 0 sucht abgelaufene Anfragen (1.10), 1 und 2 raeumen bei Brevo Eingeplantes auf (wieder offen, verschickt).
		$this->assertStringContainsString( "reminder_state = 'open'", $query );
		$this->assertStringContainsString( "reminder_at <= '2026-03-02 09:05:00'", $query );
		$this->assertStringContainsString( "start_utc > '2026-03-02 09:05:00'", $query, 'Vergangene Termine bekommen keine Erinnerung.' );

		$this->assertSame( array( 'reminder_state' => 'sent', 'reminder_sent' => 1 ), $this->db->updates[0]['data'] );
		// Seit der Pruefrunde vom 05.12.2026 (S6) gehoeren auch die gelesenen Zeiten zur Bedingung: Wurde die
		// Buchung zwischen Abfrage und Beanspruchen verschoben, geht keine Erinnerung mit der alten Zeit raus.
		$this->assertSame( array( 'id' => 42, 'reminder_state' => 'open', 'status' => 'confirmed', 'reminder_at' => '2026-03-02 09:00:00', 'start_utc' => '2026-03-03 09:00:00' ), $this->db->updates[0]['where'], 'Erst beanspruchen, dann senden, und nur bei bestaetigter Buchung.' );
		$this->assertCount( 1, $GLOBALS['ffbooking_test_mails'] );
		$this->assertSame( 'sophie@example.com', $GLOBALS['ffbooking_test_mails'][0]['to'] );
	}

	/**
	 * Hat ein anderer Lauf die Buchung schon beansprucht, geht keine zweite Erinnerung raus.
	 */
	public function test_cron_schickt_nie_doppelt() {
		$GLOBALS['ffbooking_test_now'] = $this->utc( '2026-03-02 09:05:00' );

		$this->db->results       = array( array( PlaceholdersTest::booking( array( 'reminder_state' => 'open' ) ) ) );
		$this->db->row           = $this->event_row();
		$this->db->update_result = 0;

		FFBooking_Cron::send_reminders();

		$this->assertSame( array(), $GLOBALS['ffbooking_test_mails'] );
	}

	/**
	 * Ist die Erinnerung inzwischen abgeschaltet, wird die Buchung aus statt verschickt.
	 */
	public function test_cron_abgeschaltet() {
		$GLOBALS['ffbooking_test_now']                            = $this->utc( '2026-03-02 09:05:00' );
		$GLOBALS['ffbooking_test_options']['ffbooking_mail_texts'] = array( 'reminder' => array( 'send' => false ) );

		$this->db->results = array( array( PlaceholdersTest::booking( array( 'reminder_state' => 'open' ) ) ) );
		$this->db->row     = $this->event_row();

		FFBooking_Cron::send_reminders();

		$this->assertSame( array( 'reminder_state' => 'off', 'reminder_sent' => 1 ), $this->db->updates[0]['data'] );
		$this->assertSame( array(), $GLOBALS['ffbooking_test_mails'] );
	}

	/**
	 * Neue Erinnerungszeit am Termintyp: offene Buchungen bekommen den neuen Zeitpunkt, bei Brevo
	 * eingeplante loesen die Aktion zum neu Einplanen aus.
	 */
	public function test_neu_rechnen() {
		$GLOBALS['ffbooking_test_now']     = $this->utc( '2026-03-01 09:00:00' );
		$GLOBALS['ffbooking_test_actions'] = array();

		$event             = PlaceholdersTest::event( array( 'reminder_minutes' => 60 ) );
		$this->db->results = array(
			array(
				PlaceholdersTest::booking( array( 'id' => 1, 'reminder_state' => 'open', 'reminder_at' => '2026-03-02 09:00:00' ) ),
				PlaceholdersTest::booking( array( 'id' => 2, 'reminder_state' => 'scheduled', 'reminder_at' => '2026-03-02 09:00:00' ) ),
				PlaceholdersTest::booking( array( 'id' => 3, 'reminder_state' => 'off', 'reminder_at' => '2026-03-02 09:00:00' ) ),
			),
		);

		$this->assertSame( 3, FFBooking_Cron::recalculate( 3, $event ) );

		$this->assertSame( array( 'reminder_at' => '2026-03-03 08:00:00', 'reminder_state' => 'open', 'reminder_sent' => 0 ), $this->db->updates[0]['data'] );
		$this->assertSame( array( 'reminder_at' => '2026-03-03 08:00:00', 'reminder_state' => 'scheduled', 'reminder_sent' => 1 ), $this->db->updates[1]['data'] );
		$this->assertSame( 'open', $this->db->updates[2]['data']['reminder_state'], 'Aus wird wieder offen, wenn der Zeitpunkt weit genug weg ist.' );

		$aktionen = array_values( array_filter( $GLOBALS['ffbooking_test_actions'], function ( $a ) { return 'ffbooking_reminder_changed' === $a[0]; } ) );
		$this->assertCount( 1, $aktionen );
		$this->assertSame( 2, $aktionen[0][1][0]['id'] );
	}

	/**
	 * Pruefbericht Nr. 1: Erinnerung abgeschaltet, Zeitpunkt unveraendert. Was bei Brevo eingeplant
	 * ist, muss trotzdem geloescht werden, also kommt die Aktion mit $enabled = false.
	 */
	public function test_abschalten_meldet_eingeplante_erinnerungen() {
		$GLOBALS['ffbooking_test_now']     = $this->utc( '2026-03-01 09:00:00' );
		$GLOBALS['ffbooking_test_actions'] = array();

		$event             = PlaceholdersTest::event( array( 'mail_texts' => array( 'reminder' => array( 'send' => 'off' ) ) ) );
		$this->db->results = array(
			array(
				PlaceholdersTest::booking( array( 'id' => 7, 'reminder_state' => 'scheduled', 'reminder_at' => '2026-03-02 09:00:00', 'brevo_reminder_id' => 'm-1' ) ),
			),
		);

		FFBooking_Cron::recalculate( 3, $event );

		$aktionen = array_values( array_filter( $GLOBALS['ffbooking_test_actions'], function ( $a ) { return 'ffbooking_reminder_changed' === $a[0]; } ) );
		$this->assertCount( 1, $aktionen, 'Auch ohne neuen Zeitpunkt.' );
		$this->assertSame( 7, $aktionen[0][1][0]['id'] );
		$this->assertFalse( $aktionen[0][1][2], 'Abgeschaltet.' );
	}

	/**
	 * Pruefbericht Nr. 2: Hat Brevo die eingeplante Erinnerung schon verschickt (Zeitpunkt vorbei),
	 * oeffnet eine neue Erinnerungszeit sie nicht noch einmal. Die Buchung gilt als erinnert.
	 */
	public function test_neu_rechnen_oeffnet_verschickte_brevo_erinnerung_nicht() {
		$GLOBALS['ffbooking_test_now']     = $this->utc( '2026-03-02 10:00:00' );
		$GLOBALS['ffbooking_test_actions'] = array();

		$event             = PlaceholdersTest::event( array( 'reminder_minutes' => 60 ) );
		$this->db->results = array(
			array(
				PlaceholdersTest::booking( array( 'id' => 8, 'reminder_state' => 'scheduled', 'reminder_at' => '2026-03-02 09:00:00', 'brevo_reminder_id' => 'm-1' ) ),
			),
		);

		FFBooking_Cron::recalculate( 3, $event );

		$this->assertCount( 1, $this->db->updates );
		$this->assertSame( array( 'reminder_state' => 'sent', 'reminder_sent' => 1 ), $this->db->updates[0]['data'] );
		$this->assertSame( array( 'id' => 8, 'reminder_state' => 'scheduled' ), $this->db->updates[0]['where'] );
		$aktionen = array_filter( $GLOBALS['ffbooking_test_actions'], function ( $a ) { return 'ffbooking_reminder_changed' === $a[0]; } );
		$this->assertSame( array(), $aktionen, 'Nichts neu einplanen.' );
	}

	/**
	 * Pruefbericht Nr. 2: Der Cron zieht bei Brevo eingeplante Erinnerungen nach dem Zeitpunkt auf verschickt.
	 */
	public function test_cron_zieht_eingeplante_nach_dem_zeitpunkt_auf_verschickt() {
		$GLOBALS['ffbooking_test_now'] = $this->utc( '2026-03-02 09:05:00' );

		FFBooking_Cron::send_reminders();

		$sweep = array_values( array_filter( $this->db->queries, function ( $q ) { return 0 === strpos( $q, 'UPDATE' ); } ) );
		// Seit der Nachpruefung (Punkt E) zwei: erst die ohne Kennung wieder oeffnen, dann die mit Kennung schliessen.
		$this->assertCount( 2, $sweep );
		$this->assertStringContainsString( "SET reminder_state = 'sent', reminder_sent = 1", $sweep[1] );
		$this->assertStringContainsString( "WHERE reminder_state = 'scheduled'", $sweep[1] );
		$this->assertStringContainsString( "reminder_at <= '2026-03-02 09:05:00'", $sweep[1] );
		$this->assertStringContainsString( "brevo_reminder_id <> ''", $sweep[1], 'Ohne Kennung hat Brevo nichts angenommen.' );
	}

	/**
	 * Termintyp-Zeile wie aus der Datenbank.
	 *
	 * @return array
	 */
	private function event_row() {
		return array(
			'id'               => '3',
			'slug'             => 'kennenlernen',
			'title'            => 'Kennenlernen',
			'description'      => '',
			'duration'         => '30',
			'location'         => 'meet',
			'location_note'    => '',
			'availability'     => '{}',
			'blackouts'        => '[]',
			'questions'        => '[]',
			'mail_texts'       => '',
			'mail_language'    => '',
			'reminder_minutes' => '1440',
		);
	}
}
