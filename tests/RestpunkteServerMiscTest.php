<?php
/**
 * Restpunkte der Pruefrunde 1.9.0, Mails und Schnittstelle: Zeitueberschreitung bei Brevo (R1), Limit und
 * Stufen der Terminabfrage (R4), Absage ohne Termintyp (R8), Vorname (R9), Adresse hinter Proxy auf der
 * Einrichtungsseite (R11) und Mailfehler im Log (R12).
 *
 * @package FinesFinestBooking
 */

require_once __DIR__ . '/support/PruefrundeServer.php';
require_once ABSPATH . 'includes/class-ffb-admin.php';

if ( ! function_exists( 'wpautop' ) ) {
	function wpautop( $text ) {
		return '' === trim( (string) $text ) ? '' : '<p>' . $text . '</p>';
	}
}

/**
 * Oeffnet das Limit der Terminabfrage fuer die Tests.
 */
class FFBooking_Restpunkte_Rest_Probe extends FFBooking_Rest {

	public static function slots_limit() {
		return self::check_slots_limit();
	}
}

class RestpunkteServerMiscTest extends FFBooking_Brevo_Test_Case {

	protected function setUp(): void {
		parent::setUp();
		$GLOBALS['ffbooking_test_actions'] = array();
		$_SERVER['REMOTE_ADDR']            = '10.0.0.1';
	}

	protected function tearDown(): void {
		parent::tearDown();
		unset( $GLOBALS['ffbooking_test_actions'], $GLOBALS['ffbooking_test_mail_fail'], $_SERVER['REMOTE_ADDR'] );
	}

	private function log_texts() {
		return array_column( (array) get_option( 'ffbooking_google_log', array() ), 'text' );
	}

	/*
	 * R1 (A): Sofort-Mail. Der Rueckfall bleibt, der moegliche Doppelversand steht im Log.
	 */

	public function test_r1a_zeitueberschreitung_plugin_mail_bleibt_und_log_nennt_den_doppelversand() {
		$this->choose( array( 'confirmation' => 8 ) );
		$GLOBALS['ffbooking_test_http'] = array( new WP_Error( 'http_request_failed', 'cURL error 28: Operation timed out after 8001 milliseconds with 0 bytes received' ) );

		$event   = PlaceholdersTest::event();
		$booking = PlaceholdersTest::booking();
		$mail    = FFBooking_Mailer::render( 'confirmation', $booking, array( 'event' => $event ) );

		$this->assertFalse( FFBooking_Brevo_Mails::transport( false, 'confirmation', $booking, $mail, array( 'event' => $event ) ), 'False heisst: Die Plugin-Mail geht raus. Keine Bestaetigung waere schlimmer als zwei.' );
		$this->assertSame( 8, $this->calls()[0]['args']['timeout'] );
		$this->assertStringContainsString( 'Brevo, Confirmation for booking #42: Brevo did not answer in time. It may have sent the email anyway, so the customer may have received it twice.', implode( "\n", $this->log_texts() ) );
	}

	public function test_r1a_anderer_fehler_ohne_hinweis_auf_doppelversand() {
		$this->choose( array( 'confirmation' => 8 ) );
		$event   = PlaceholdersTest::event();
		$booking = PlaceholdersTest::booking();
		$mail    = FFBooking_Mailer::render( 'confirmation', $booking, array( 'event' => $event ) );

		$GLOBALS['ffbooking_test_http'] = array( array( 400, array( 'code' => 'invalid_parameter', 'message' => 'template missing' ) ) );
		$this->assertFalse( FFBooking_Brevo_Mails::transport( false, 'confirmation', $booking, $mail, array( 'event' => $event ) ) );

		delete_transient( FFBooking_Brevo_Mails::PAUSE_TRANSIENT );
		$GLOBALS['ffbooking_test_http'] = array( new WP_Error( 'http_request_failed', 'cURL error 6: Could not resolve host: api.brevo.com' ) );
		$this->assertFalse( FFBooking_Brevo_Mails::transport( false, 'confirmation', $booking, $mail, array( 'event' => $event ) ) );

		$this->assertStringNotContainsString( 'twice', implode( "\n", $this->log_texts() ), 'Brevo hat abgelehnt oder war gar nicht erreichbar: keine zweite Mail moeglich.' );

		$this->assertTrue( FFBooking_Brevo_Mails::is_timeout( new WP_Error( 'x', 'Brevo could not be reached: Operation timed out' ) ) );
		$this->assertFalse( FFBooking_Brevo_Mails::is_timeout( new WP_Error( 'x', 'cURL error 7: Failed to connect' ) ) );
	}

	/*
	 * R1 (B): Eingeplante Erinnerung. Die eigene Kennung macht eine trotzdem angenommene Erinnerung loeschbar.
	 */

	public function test_r1b_einplanen_schickt_eine_eigene_kennung_mit() {
		$this->choose( array( 'reminder' => 12 ) );
		$GLOBALS['ffbooking_test_http'] = array( array( 202, array( 'messageId' => '<sched-1@smtp-relay.mailin.fr>' ) ) );

		$this->assertTrue( FFBooking_Brevo_Mails::maybe_schedule( $this->booking(), PlaceholdersTest::event() ) );

		$this->assertMatchesRegularExpression( '/^[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/', $this->calls()[0]['body']['batchId'], 'UUIDv4, wie Brevo sie verlangt.' );
		$this->assertSame( array(), FFBooking_Brevo_Mails::pending(), 'Alles gut gegangen: nichts zu loeschen.' );
		$last = end( $this->db->updates );
		$this->assertSame( '<sched-1@smtp-relay.mailin.fr>', $last['data']['brevo_reminder_id'], 'Gespeichert wird wie bisher die Kennung aus der Antwort.' );
	}

	public function test_r1b_zeitueberschreitung_loescht_die_einplanung_bevor_neu_geplant_wird() {
		$this->choose( array( 'reminder' => 12 ) );
		set_transient( FFBooking_Brevo_Mails::RETRY_TRANSIENT, time() );
		$GLOBALS['ffbooking_test_http'] = array( new WP_Error( 'http_request_failed', 'cURL error 28: Operation timed out after 5001 milliseconds' ) );

		$this->assertFalse( FFBooking_Brevo_Mails::maybe_schedule( $this->booking(), PlaceholdersTest::event() ) );

		$batch   = $this->calls()[0]['body']['batchId'];
		$pending = FFBooking_Brevo_Mails::pending();
		$this->assertSame( array( $batch ), array_keys( $pending ), 'Genau die Kennung, die Brevo bekommen hat.' );
		$this->assertSame( 42, $pending[ $batch ]['booking'] );
		$this->assertSame( $this->utc( '2026-03-02 09:00:00' ), $pending[ $batch ]['at'] );
		$this->assertFalse( get_transient( FFBooking_Brevo_Mails::RETRY_TRANSIENT ), 'Der naechste Cron-Lauf loescht, nicht erst der in einer Stunde.' );

		$last = end( $this->db->updates );
		$this->assertSame( 'open', $last['data']['reminder_state'], 'Die Buchung ist wieder offen.' );
		$this->assertSame( '', $last['data']['brevo_reminder_id'] );

		// Naechster Lauf: Brevo ist wieder da und loescht die Einplanung von vorhin.
		$GLOBALS['ffbooking_test_http'] = array( array( 204, null ) );
		FFBooking_Brevo_Mails::retry_deletes();

		$this->assertSame( 'DELETE', $this->calls()[1]['method'] );
		$this->assertSame( 'https://api.brevo.com/v3/smtp/email/' . rawurlencode( $batch ), $this->calls()[1]['url'] );
		$this->assertSame( array(), FFBooking_Brevo_Mails::pending() );
	}

	public function test_r1b_hat_brevo_nichts_angenommen_ist_der_eintrag_mit_404_erledigt() {
		$this->choose( array( 'reminder' => 12 ) );
		$GLOBALS['ffbooking_test_http'] = array( array( 502, array( 'message' => 'Bad Gateway' ) ), array( 404, array( 'message' => 'not found' ) ) );

		FFBooking_Brevo_Mails::maybe_schedule( $this->booking(), PlaceholdersTest::event() );
		$this->assertCount( 1, FFBooking_Brevo_Mails::pending(), 'Auch bei einem Serverfehler ist offen, ob Brevo angenommen hat.' );

		FFBooking_Brevo_Mails::retry_deletes();
		$this->assertSame( array(), FFBooking_Brevo_Mails::pending() );
		$this->assertSame( array(), $GLOBALS['ffbooking_test_mails'], 'Kein Hinweis, es ist ja nichts rausgegangen.' );
	}

	public function test_r1b_ablehnung_braucht_kein_loeschen() {
		$this->choose( array( 'reminder' => 12 ) );

		foreach ( array( 400, 401, 429 ) as $status ) {
			delete_transient( FFBooking_Brevo_Mails::PAUSE_TRANSIENT );
			$GLOBALS['ffbooking_test_http'] = array( array( $status, array( 'message' => 'no' ) ) );
			FFBooking_Brevo_Mails::maybe_schedule( $this->booking(), PlaceholdersTest::event() );
		}

		$this->assertSame( array(), FFBooking_Brevo_Mails::pending(), 'Brevo hat geantwortet und abgelehnt: Dort wartet nichts.' );
	}

	/*
	 * R4: Die Terminabfrage hat wenige Stufen und ein Limit je Adresse.
	 */

	public function test_r4_tage_werden_auf_feste_stufen_aufgerundet() {
		$this->assertSame( 7, FFBooking_Rest::round_days( 1 ) );
		$this->assertSame( 7, FFBooking_Rest::round_days( 7 ) );
		$this->assertSame( 14, FFBooking_Rest::round_days( 8 ) );
		$this->assertSame( 30, FFBooking_Rest::round_days( '15' ) );
		$this->assertSame( 45, FFBooking_Rest::round_days( 45 ), 'Der Wert des Formulars ab Werk.' );
		$this->assertSame( 60, FFBooking_Rest::round_days( 46 ) );
		$this->assertSame( 60, FFBooking_Rest::round_days( 5000 ) );
		$this->assertSame( 14, FFBooking_Rest::round_days( 0 ), 'Ohne Angabe wie bisher 14.' );
		$this->assertSame( 14, FFBooking_Rest::round_days( array( 3 ) ) );

		$steps = array();
		for ( $days = -5; $days <= 400; $days++ ) {
			$steps[ FFBooking_Rest::round_days( $days ) ] = true;
			if ( $days >= 1 && $days <= 60 ) {
				$this->assertGreaterThanOrEqual( $days, FFBooking_Rest::round_days( $days ), 'Nie weniger, als gefragt wurde.' );
			}
		}
		$this->assertCount( 5, $steps, 'Fuenf Stufen statt beliebig vieler Zwischenspeicher.' );
	}

	public function test_r4_geliefert_werden_nur_die_gefragten_tage() {
		$event = array( 'max_days' => 45 );
		$today = new DateTimeImmutable( 'now', ffbooking_timezone() );
		$days  = array();
		for ( $i = 0; $i < 14; $i++ ) {
			$days[] = array(
				'date'  => $today->modify( '+' . $i . ' days' )->format( 'Y-m-d' ),
				'slots' => array( array( 'start' => 'x' ) ),
			);
		}

		$kept = FFBooking_Rest::trim_days( $days, $event, '', 10 );
		$this->assertCount( 10, $kept, 'Gerechnet mit 14, gefragt nach 10.' );
		$this->assertSame( $today->modify( '+9 days' )->format( 'Y-m-d' ), end( $kept )['date'] );

		$this->assertCount( 14, FFBooking_Rest::trim_days( $days, $event, '', 14 ) );

		$from = $today->modify( '+5 days' )->format( 'Y-m-d' );
		$this->assertCount( 7, FFBooking_Rest::trim_days( array_slice( $days, 5 ), $event, $from, 7 ) );
	}

	public function test_r4_limit_je_adresse() {
		for ( $i = 0; $i < FFBooking_Rest::SLOTS_LIMIT; $i++ ) {
			$this->assertTrue( FFBooking_Restpunkte_Rest_Probe::slots_limit() );
		}

		$error = FFBooking_Restpunkte_Rest_Probe::slots_limit();
		$this->assertInstanceOf( WP_Error::class, $error );
		$this->assertSame( array( 'status' => 429 ), $error->get_error_data() );
		$this->assertSame( 'Too many requests from your connection. Please wait a few minutes and try again.', $error->get_error_message() );

		// Andere Adresse, auch ueber den Filter fuer Websites hinter einem Proxy.
		$GLOBALS['ffbooking_test_filters']['ffbooking_client_ip'] = '203.0.113.7';
		$this->assertTrue( FFBooking_Restpunkte_Rest_Probe::slots_limit() );
		unset( $GLOBALS['ffbooking_test_filters']['ffbooking_client_ip'] );
		$this->assertInstanceOf( WP_Error::class, FFBooking_Restpunkte_Rest_Probe::slots_limit() );

		// Nach zehn Minuten faengt das Fenster neu an.
		foreach ( $GLOBALS['ffbooking_test_transients'] as $name => $value ) {
			if ( 0 === strpos( $name, 'ffbooking_rl_slots_' ) ) {
				$this->assertStringNotContainsString( '10.0.0.1', $name, 'Die Adresse steht nicht im Klartext in der Datenbank.' );
				$value['start']                                 = time() - FFBooking_Rest::SLOTS_WINDOW - 1;
				$GLOBALS['ffbooking_test_transients'][ $name ] = $value;
			}
		}
		$this->assertTrue( FFBooking_Restpunkte_Rest_Probe::slots_limit() );

		// Abschaltbar.
		$GLOBALS['ffbooking_test_filters']['ffbooking_slots_rate_limit'] = 0;
		for ( $i = 0; $i < 200; $i++ ) {
			$this->assertTrue( FFBooking_Restpunkte_Rest_Probe::slots_limit() );
		}
	}

	public function test_r4_die_terminabfrage_prueft_das_limit() {
		$this->db           = new FFBooking_Restpunkte_Misc_Wpdb();
		$GLOBALS['wpdb']    = $this->db;
		$this->db->types[1] = array(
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
			'availability'     => '{"1":[["09:00","17:00"]],"2":[["09:00","17:00"]],"3":[["09:00","17:00"]],"4":[["09:00","17:00"]],"5":[["09:00","17:00"]],"6":[["09:00","17:00"]],"7":[["09:00","17:00"]]}',
			'blackouts'        => '[]',
			'questions'        => '[]',
			'mail_texts'       => '',
			'mail_language'    => '',
			'reminder_minutes' => '1440',
			'allow_reschedule' => '1',
			'allow_switch_to'  => '1',
		);

		$request = new WP_REST_Request( array( 'event' => 'erstgespraech', 'days' => 9 ) );

		// Seit der Nachpruefung (Punkt B) zaehlt das Limit nur Abrufe, die Google fragen. Darum mit Verbindung.
		$GLOBALS['ffbooking_test_settings']['google_calendar_id'] = 'primary';
		update_option(
			FFBooking_Google::OPTION,
			array(
				'refresh_token' => 'r',
				'access_token'  => 'a',
				'expires_at'    => time() + 3000,
			)
		);
		$GLOBALS['ffbooking_test_http'] = array( array( 200, array( 'calendars' => array( 'primary' => array( 'busy' => array() ) ) ) ) );

		$ok = FFBooking_Rest::slots( $request );
		$this->assertSame( 200, $ok->get_status() );
		$dates = array_column( $ok->get_data()['days'], 'date' );
		$this->assertNotEmpty( $dates );
		$this->assertLessThan( ( new DateTimeImmutable( 'now', ffbooking_timezone() ) )->modify( '+9 days' )->format( 'Y-m-d' ), max( $dates ), 'Neun Tage gefragt, neun Tage geliefert, auch wenn mit 14 gerechnet wird.' );

		$GLOBALS['ffbooking_test_filters']['ffbooking_slots_rate_limit'] = 1;
		// Der Zwischenspeicher der belegten Zeiten ist abgelaufen, der naechste Abruf muesste Google fragen.
		foreach ( array_keys( $GLOBALS['ffbooking_test_transients'] ) as $name ) {
			if ( 0 === strpos( $name, 'ffbooking_busy_' ) ) {
				delete_transient( $name );
			}
		}
		$blocked = FFBooking_Rest::slots( $request );
		$this->assertSame( 429, $blocked->get_status() );
		$this->assertSame( 'ffbooking_rate', $blocked->get_data()['code'] );
	}

	/*
	 * R8: Die Absage nimmt den Termin auch dann aus dem Kalender der Endkund*in, wenn es den Termintyp nicht mehr gibt.
	 */

	public function test_r8_absage_ohne_termintyp_traegt_die_kalenderdatei() {
		$booking = PlaceholdersTest::booking( array( 'event_type_id' => 99, 'ics_sequence' => 2, 'status' => 'cancelled' ) );

		$mail = FFBooking_Mailer::render( 'cancellation', $booking );

		$this->assertSame( 'CANCEL', $mail['ics_method'] );
		$this->assertStringContainsString( 'METHOD:CANCEL', $mail['ics'] );
		$this->assertStringContainsString( 'UID:ffb-42@example.com', $mail['ics'], 'Dieselbe UID wie in der Bestaetigung.' );
		$this->assertStringContainsString( 'DTSTART:20260303T090000Z', $mail['ics'] );
		$this->assertStringContainsString( 'DTEND:20260303T093000Z', $mail['ics'] );
		$this->assertStringContainsString( 'SEQUENCE:2', $mail['ics'] );
		$this->assertStringContainsString( 'STATUS:CANCELLED', $mail['ics'] );
		$this->assertStringContainsString( 'SUMMARY:Appointment with', $mail['ics'] );
	}

	public function test_r8_ohne_zeiten_keine_kalenderdatei_und_andere_mails_wie_bisher() {
		$ohne = PlaceholdersTest::booking( array( 'event_type_id' => 99, 'end_utc' => '' ) );
		$this->assertSame( '', FFBooking_Mailer::render( 'cancellation', $ohne )['ics'] );

		$booking = PlaceholdersTest::booking( array( 'event_type_id' => 99 ) );
		$this->assertSame( '', FFBooking_Mailer::render( 'confirmation', $booking )['ics'], 'Eine Einladung ohne Termintyp gibt es weiter nicht.' );
		$this->assertSame( '', FFBooking_Mailer::render( 'operator_cancellation', $booking )['ics'] );

		$mit = FFBooking_Mailer::render( 'cancellation', PlaceholdersTest::booking(), array( 'event' => PlaceholdersTest::event() ) );
		$this->assertStringContainsString( 'SUMMARY:Kennenlernen with', $mit['ics'], 'Mit Termintyp unveraendert.' );
	}

	/*
	 * R9: {vorname} ueberspringt Titel und versteht "Nachname, Vorname".
	 */

	public function test_r9_vorname() {
		$cases = array(
			'Anna Schmidt'                => 'Anna',
			'  Cher '                     => 'Cher',
			'Dr. Anna Schmidt'            => 'Anna',
			'Dr Anna Schmidt'             => 'Anna',
			'Prof. Dr. med. Jo Weber'     => 'Jo',
			'Prof. Dr. h.c. Eva Lang'     => 'Eva',
			'Dipl.-Ing. Max Mustermann'   => 'Max',
			'Dr.-Ing. Max Mustermann'     => 'Max',
			'Dipl.-Ing. (FH) Max Muster'  => 'Max',
			'Mag. Lena Huber'             => 'Lena',
			'Ing. Tom Berger'             => 'Tom',
			'Frau Dr. Petra Klein'        => 'Petra',
			'Müller, Anna'                => 'Anna',
			'Müller, Dr. Anna'            => 'Anna',
			'Dr. Müller, Anna'            => 'Anna',
			'Müller,'                     => 'Müller',
			'Anna.'                       => 'Anna',
			'Anna Schmidt, M.A.'          => 'Anna',
			'Anne-Marie Dupont'           => 'Anne-Marie',
			'Ing Wong'                    => 'Ing',
			'Dr.'                         => 'Dr.',
			'Prof. Dr.'                   => 'Prof. Dr.',
			''                            => '',
		);

		foreach ( $cases as $name => $first ) {
			$this->assertSame( $first, FFBooking_Placeholders::first_name( $name ), 'Name: "' . $name . '"' );
		}

		$values = FFBooking_Placeholders::values( PlaceholdersTest::booking( array( 'name' => 'Dr. Anna Schmidt' ) ), 'confirmation', array( 'event' => PlaceholdersTest::event() ) );
		$this->assertSame( 'Anna', $values['vorname'] );
		$this->assertSame( 'Dr. Anna Schmidt', $values['name'], 'Der ganze Name bleibt, wie er eingegeben wurde.' );
	}

	/*
	 * R11: Die Einrichtungsseite zaehlt Fehlversuche je echter Adresse, auch hinter einem Proxy.
	 */

	public function test_r11_einrichtungsseite_nimmt_die_adresse_aus_dem_filter() {
		$proxy = FFBooking_Invites::ip_key();
		$this->assertSame( FFBooking_Invites::ip_key( '10.0.0.1' ), $proxy, 'Ab Werk REMOTE_ADDR.' );

		$GLOBALS['ffbooking_test_filters']['ffbooking_client_ip'] = '203.0.113.7';
		$this->assertSame( FFBooking_Invites::ip_key( '203.0.113.7' ), FFBooking_Invites::ip_key() );
		$this->assertNotSame( $proxy, FFBooking_Invites::ip_key(), 'Nicht mehr ein Zaehler fuer alle hinter dem Proxy.' );

		// Eine Besucher*in sperrt sich aus, die naechste hinter demselben Proxy nicht.
		for ( $i = 0; $i < FFBooking_Invites::IP_LIMIT; $i++ ) {
			FFBooking_Invites::count_ip_failure();
		}
		$this->assertTrue( FFBooking_Invites::ip_locked() );

		$GLOBALS['ffbooking_test_filters']['ffbooking_client_ip'] = '203.0.113.8';
		$this->assertFalse( FFBooking_Invites::ip_locked() );
	}

	/*
	 * R12: Nimmt der Mailversand eine Absage- oder Verschoben-Mail nicht an, steht das im Log.
	 */

	public function test_r12_absage_mails_im_log() {
		$GLOBALS['ffbooking_test_mail_fail'] = true;
		$booking                             = PlaceholdersTest::booking( array( 'status' => 'cancelled' ) );

		$this->assertFalse( FFBooking_Mailer::send_cancellation( $booking, array( 'event' => PlaceholdersTest::event(), 'by' => 'client' ) ) );

		$log = implode( "\n", $this->log_texts() );
		$this->assertStringContainsString( 'Email "Cancellation" for booking #42 could not be sent. Check email sending in the settings.', $log );
		$this->assertStringContainsString( 'Email "Cancellation (to you)" for booking #42 could not be sent.', $log );
	}

	public function test_r12_verschoben_mails_im_log() {
		$GLOBALS['ffbooking_test_mail_fail'] = true;
		$booking                             = PlaceholdersTest::booking();
		$old                                 = PlaceholdersTest::booking( array( 'start_utc' => '2026-03-02 09:00:00', 'end_utc' => '2026-03-02 09:30:00' ) );

		$this->assertFalse( FFBooking_Mailer::send_rescheduled( $booking, $old, array( 'event' => PlaceholdersTest::event(), 'old_event' => PlaceholdersTest::event() ) ) );

		$log = implode( "\n", $this->log_texts() );
		$this->assertStringContainsString( 'Email "Rescheduled" for booking #42 could not be sent.', $log );
		$this->assertStringContainsString( 'Email "Rescheduled (to you)" for booking #42 could not be sent.', $log );
	}

	public function test_r12_gelungener_versand_und_abgeschaltete_mail_ohne_logeintrag() {
		$booking = PlaceholdersTest::booking( array( 'status' => 'cancelled' ) );

		$this->assertTrue( FFBooking_Mailer::send_cancellation( $booking, array( 'event' => PlaceholdersTest::event(), 'by' => 'client' ) ) );
		$this->assertSame( array(), $this->log_texts(), 'Kein Fehler, kein Eintrag.' );

		FFBooking_Mail_Texts::save_global( array( 'operator_cancellation' => array( 'send' => 0 ) ) );
		$this->assertFalse( FFBooking_Mail_Texts::enabled( 'operator_cancellation', PlaceholdersTest::event() ), 'Vorbedingung: Die Mail an die Betreiber*in ist abgeschaltet.' );

		$GLOBALS['ffbooking_test_mail_fail'] = true;
		FFBooking_Mailer::send_cancellation( $booking, array( 'event' => PlaceholdersTest::event(), 'by' => 'client' ) );

		$log = implode( "\n", $this->log_texts() );
		$this->assertStringContainsString( 'Email "Cancellation" for booking #42', $log );
		$this->assertStringNotContainsString( 'Cancellation (to you)', $log, 'Eine abgeschaltete Mail ist kein Fehler.' );
	}

	public function test_r12_eigene_absage_der_betreiberin_ohne_mail_an_sie() {
		$GLOBALS['ffbooking_test_mail_fail'] = true;
		$booking                             = PlaceholdersTest::booking( array( 'status' => 'cancelled' ) );

		FFBooking_Mailer::send_cancellation( $booking, array( 'event' => PlaceholdersTest::event(), 'by' => 'operator' ) );

		$this->assertCount( 1, $this->log_texts(), 'Nur die Mail an die Endkund*in wurde versucht.' );
	}
}

/**
 * Fake-Datenbank, die einen Termintyp auch ueber seinen Slug findet.
 */
class FFBooking_Restpunkte_Misc_Wpdb extends FFBooking_Server_Wpdb {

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
