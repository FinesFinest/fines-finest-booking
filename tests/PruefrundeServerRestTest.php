<?php
/**
 * Pruefrunde 05.12.2026, Serverseite der REST-Schnittstelle: Schluessel in der Kopfzeile (S1), Absage
 * vergangener Termine (S3), Cache-Kopfzeilen (S4), Eingaben (S9), Rate-Limit hinter Proxy (S13),
 * Mailfehler im Log (S14) und Kontaktadresse in den Meldungen (S15).
 *
 * @package FinesFinestBooking
 */

require_once __DIR__ . '/support/PruefrundeServer.php';

class PruefrundeServerRestTest extends FFBooking_Brevo_Test_Case {

	protected function setUp(): void {
		parent::setUp();
		$this->db                            = new FFBooking_Server_Wpdb();
		$GLOBALS['wpdb']                     = $this->db;
		$GLOBALS['ffbooking_test_actions']   = array();
		$GLOBALS['ffbooking_test_settings']  = array( 'notify_email' => 'fine@example.com' );
		$this->db->types[3]                  = $this->event_row();
		$_SERVER['REMOTE_ADDR']              = '10.0.0.1';
	}

	protected function tearDown(): void {
		parent::tearDown();
		unset( $GLOBALS['ffbooking_test_actions'], $GLOBALS['ffbooking_test_mail_fail'], $_SERVER['REMOTE_ADDR'] );
	}

	private function log_texts() {
		return array_column( (array) get_option( 'ffbooking_google_log', array() ), 'text' );
	}

	/*
	 * S1: Der Schluessel zum Verschieben kommt aus der Kopfzeile, der Parameter gilt weiter.
	 */

	public function test_s1_schluessel_aus_der_kopfzeile_sonst_aus_dem_parameter() {
		$kopf  = str_repeat( 'a', 48 );
		$param = str_repeat( 'b', 48 );

		$this->assertSame( $kopf, FFBooking_Rest::reschedule_key( new WP_REST_Request( array( 'reschedule' => $param ), array( 'X-FFB-Reschedule' => $kopf ) ) ), 'Die Kopfzeile geht vor.' );
		$this->assertSame( $param, FFBooking_Rest::reschedule_key( new WP_REST_Request( array( 'reschedule' => $param ) ) ), 'Seiten mit altem Skript schicken weiter den Parameter.' );
		$this->assertSame( '', FFBooking_Rest::reschedule_key( new WP_REST_Request( array( 'reschedule' => array( 'x' ) ) ) ), 'Ein Feld ist kein Schluessel.' );
		$this->assertSame( '', FFBooking_Rest::reschedule_key( new WP_REST_Request() ) );
	}

	public function test_s1_slots_sucht_die_buchung_zum_schluessel_aus_der_kopfzeile() {
		$kopf = str_repeat( 'a', 48 );

		FFBooking_Rest::slots( new WP_REST_Request( array( 'event' => 'gibt-es-nicht' ), array( 'X-FFB-Reschedule' => $kopf ) ) );

		$this->assertNotEmpty( preg_grep( "/ffbooking_bookings WHERE token = '" . $kopf . "'/", $this->db->queries ), 'Ohne den Blick in die Kopfzeile liefe die Abfrage wie eine neue Buchung.' );
	}

	/*
	 * S3: Ein Termin, der vorbei ist, laesst sich auch ueber den Link der Endkund*in nicht mehr absagen.
	 */

	public function test_s3_vergangener_termin_wird_nicht_abgesagt() {
		$this->db->booking             = $this->booking();
		$GLOBALS['ffbooking_test_now'] = $this->utc( '2026-03-03 09:05:00' ); // Fuenf Minuten nach Beginn.

		$result = FFBooking_Rest::cancel( new WP_REST_Request( array_merge( FFBooking_Rest_Probe::guard(), array( 'cancel_token' => str_repeat( 'a', 48 ) ) ) ) );

		$this->assertInstanceOf( WP_Error::class, $result );
		$this->assertSame( 'ffbooking_past', $result->get_error_code() );
		$this->assertSame( array( 'status' => 409 ), $result->get_error_data() );
		$this->assertSame( array(), $this->db->updates, 'Nichts wird geaendert.' );
		$this->assertSame( array(), $GLOBALS['ffbooking_test_mails'], 'Keine Absage-Mail.' );
	}

	public function test_s3_kuenftiger_termin_wird_weiter_abgesagt() {
		$this->db->booking             = $this->booking();
		$GLOBALS['ffbooking_test_now'] = $this->utc( '2026-03-03 08:55:00' );

		$result = FFBooking_Rest::cancel( new WP_REST_Request( array_merge( FFBooking_Rest_Probe::guard(), array( 'cancel_token' => str_repeat( 'a', 48 ) ) ) ) );

		$this->assertInstanceOf( WP_REST_Response::class, $result );
		$this->assertSame( 'cancelled', $this->db->updates[0]['data']['status'] );
	}

	/*
	 * S4: Formular-Token und freie Zeiten duerfen in keinem Cache landen.
	 */

	public function test_s4_session_verbietet_zwischenspeichern() {
		$headers = FFBooking_Rest::session()->get_headers();

		$this->assertStringContainsString( 'no-store', $headers['Cache-Control'] );
		$this->assertStringContainsString( 'max-age=0', $headers['Cache-Control'] );
		$this->assertSame( 'Wed, 11 Jan 1984 05:00:00 GMT', $headers['Expires'], 'Dazu, was nocache_headers() sonst setzt.' );
		$this->assertArrayNotHasKey( 'Last-Modified', $headers, 'Kein leerer Wert als Kopfzeile.' );
	}

	public function test_s4_slots_verbietet_zwischenspeichern_auch_bei_fehlern() {
		$result = FFBooking_Rest::slots( new WP_REST_Request( array( 'event' => 'gibt-es-nicht' ) ) );

		$this->assertInstanceOf( WP_REST_Response::class, $result, 'Der Fehler wird zur Antwort, damit er Kopfzeilen tragen kann.' );
		$this->assertSame( 404, $result->get_status() );
		$this->assertSame( 'ffbooking_unknown_event', $result->get_data()['code'] );
		$this->assertStringContainsString( 'no-store', $result->get_headers()['Cache-Control'] );

		$code = file_get_contents( ABSPATH . 'includes/class-ffb-rest.php' );
		$this->assertStringContainsString( 'return self::no_store( self::slots_in_locale( $request ) );', $code, 'Jede Antwort von /slots laeuft durch no_store().' );
	}

	/*
	 * S9: Eingaben der Buchung.
	 */

	private function contact( array $overrides = array() ) {
		return FFBooking_Rest::contact_fields(
			new WP_REST_Request(
				array_merge(
					array(
						'name'  => 'Sophie Beispiel',
						'email' => 'sophie@example.com',
						'phone' => '+49 30 123',
					),
					$overrides
				)
			)
		);
	}

	public function test_s9_gute_eingaben_gehen_durch() {
		$this->assertSame(
			array(
				'name'  => 'Sophie Beispiel',
				'email' => 'sophie@example.com',
				'phone' => '+49 30 123',
			),
			$this->contact()
		);
		$this->assertIsArray( $this->contact( array( 'name' => str_repeat( 'ä', 120 ) ) ), 'Genau 120 Zeichen gehen, gezaehlt in Zeichen, nicht in Bytes.' );
		$this->assertIsArray( $this->contact( array( 'phone' => str_repeat( '1', 60 ) ) ) );
		$this->assertIsArray( $this->contact( array( 'phone' => '' ) ), 'Die Telefonnummer bleibt freiwillig.' );
	}

	public function test_s9_felder_statt_text_zaehlen_als_leer() {
		$name = $this->contact( array( 'name' => array( 'a' ) ) );
		$this->assertSame( 'ffbooking_name', $name->get_error_code(), 'name[]=a ergab den Namen "Array".' );

		$mail = $this->contact( array( 'email' => array( 'a@example.com' ) ) );
		$this->assertSame( 'ffbooking_email', $mail->get_error_code() );

		$this->assertSame( '', $this->contact( array( 'phone' => array( '1' ) ) )['phone'] );

		$code = file_get_contents( ABSPATH . 'includes/class-ffb-rest.php' );
		$this->assertStringContainsString( "isset( \$raw[ \$question['key'] ] ) && is_scalar( \$raw[ \$question['key'] ] )", $code, 'Auch die Antworten auf die Fragen.' );
	}

	public function test_s9_zu_lange_eingaben_werden_mit_400_abgelehnt() {
		$name = $this->contact( array( 'name' => str_repeat( 'a', 121 ) ) );
		$this->assertSame( 'ffbooking_name', $name->get_error_code() );
		$this->assertSame( array( 'status' => 400 ), $name->get_error_data() );
		$this->assertStringContainsString( '120', $name->get_error_message() );

		$mail = $this->contact( array( 'email' => str_repeat( 'a', 60 ) . '@' . str_repeat( 'b', 60 ) . '.' . str_repeat( 'c', 60 ) . '.' . str_repeat( 'd', 30 ) . '.example' ) );
		$this->assertSame( 'ffbooking_email', $mail->get_error_code() );
		$this->assertSame( array( 'status' => 400 ), $mail->get_error_data() );

		$phone = $this->contact( array( 'phone' => str_repeat( '1', 61 ) ) );
		$this->assertSame( 'ffbooking_phone', $phone->get_error_code() );
		$this->assertSame( array( 'status' => 400 ), $phone->get_error_data() );
	}

	public function test_s9_name_mit_webadresse_wird_abgelehnt() {
		foreach ( array( 'Gewinn https://boese.example', 'Besuch www.boese.example', 'WWW.BOESE.EXAMPLE', 'ftp://x' ) as $name ) {
			$result = $this->contact( array( 'name' => $name ) );
			$this->assertInstanceOf( WP_Error::class, $result, $name );
			$this->assertSame( 'ffbooking_name', $result->get_error_code(), $name );
			$this->assertSame( array( 'status' => 400 ), $result->get_error_data(), $name );
		}
		$this->assertIsArray( $this->contact( array( 'name' => 'Dr. Anna-Lena O\'Neil jr.' ) ), 'Punkte, Bindestriche und Apostrophe bleiben erlaubt.' );
	}

	/*
	 * S13: Rate-Limit hinter Proxy oder CDN.
	 */

	public function test_s13_filter_fuer_die_adresse_der_besucherin() {
		$this->assertSame( '10.0.0.1', FFBooking_Rest::client_ip(), 'Ab Werk REMOTE_ADDR.' );

		$GLOBALS['ffbooking_test_filters']['ffbooking_client_ip'] = '203.0.113.7';
		$this->assertSame( '203.0.113.7', FFBooking_Rest::client_ip() );

		$GLOBALS['ffbooking_test_filters']['ffbooking_client_ip'] = array( 'kaputt' );
		$this->assertSame( '', FFBooking_Rest::client_ip(), 'Ein Filter, der keinen Text liefert, bringt nichts zum Absturz.' );
	}

	public function test_s13_limit_zaehlt_je_gefilterter_adresse() {
		$GLOBALS['ffbooking_test_settings']['rate_limit'] = 1;

		$GLOBALS['ffbooking_test_filters']['ffbooking_client_ip'] = '203.0.113.7';
		$this->assertTrue( FFBooking_Rest_Probe::rate_limit() );
		$this->assertInstanceOf( WP_Error::class, FFBooking_Rest_Probe::rate_limit(), 'Zweiter Versuch derselben Adresse.' );

		// Gleiche Adresse des Proxys in REMOTE_ADDR, andere Besucher*in.
		$GLOBALS['ffbooking_test_filters']['ffbooking_client_ip'] = '203.0.113.8';
		$this->assertTrue( FFBooking_Rest_Probe::rate_limit() );

		$this->assertStringContainsString( 'ffbooking_client_ip', file_get_contents( ABSPATH . 'readme.txt' ), 'Der Hinweis fuer Websites hinter Proxy oder CDN.' );
	}

	/*
	 * S14: Nimmt der Mailversand Bestaetigung oder Benachrichtigung nicht an, steht das im Log.
	 */

	public function test_s14_mailfehler_stehen_im_log() {
		$GLOBALS['ffbooking_test_mail_fail'] = true;

		FFBooking_Rest::send_booking_mails( FFBooking_Bookings::payload( $this->booking() ), FFBooking_Event_Types::get( 3 ) );

		$log = implode( "\n", $this->log_texts() );
		$this->assertStringContainsString( 'Confirmation email for booking #42 could not be sent', $log );
		$this->assertStringContainsString( 'Notification email about booking #42 could not be sent', $log );
	}

	public function test_s14_ohne_fehler_und_bei_abgeschalteter_mail_kein_eintrag() {
		FFBooking_Rest::send_booking_mails( FFBooking_Bookings::payload( $this->booking() ), FFBooking_Event_Types::get( 3 ) );
		$this->assertCount( 2, $GLOBALS['ffbooking_test_mails'] );
		$this->assertSame( array(), $this->log_texts() );

		// Benachrichtigung abgeschaltet: send() meldet false, das ist kein Fehler.
		$GLOBALS['ffbooking_test_options']['ffbooking_mail_texts'] = array( 'operator_new' => array( 'send' => false ) );
		$GLOBALS['ffbooking_test_mails']                           = array();
		FFBooking_Rest::send_booking_mails( FFBooking_Bookings::payload( $this->booking() ), FFBooking_Event_Types::get( 3 ) );
		$this->assertCount( 1, $GLOBALS['ffbooking_test_mails'] );
		$this->assertSame( array(), $this->log_texts() );
	}

	/*
	 * S15: Die Meldungen nennen die Adresse, an die man sich wenden kann.
	 */

	public function test_s15_meldungen_nennen_die_kontaktadresse() {
		$GLOBALS['ffbooking_test_settings']['rate_limit'] = 1;
		FFBooking_Rest_Probe::rate_limit();
		$error = FFBooking_Rest_Probe::rate_limit();

		$this->assertSame( 'ffbooking_rate', $error->get_error_code() );
		$this->assertStringEndsWith( 'send me an email: fine@example.com', $error->get_error_message() );

		$code = file_get_contents( ABSPATH . 'includes/class-ffb-rest.php' );
		$this->assertStringContainsString( "get in touch directly: %s', 'fines-finest-booking' ),\n\t\t\t\t\tFFBooking_Shortcode::contact_email()", str_replace( "\r\n", "\n", $code ), 'Auch beim Limit fuers Verschieben.' );
	}
}
