<?php
/**
 * Abruf der Kalenderdatei ueber den Link "Apple" in der Bestaetigung.
 *
 * @package FinesFinestBooking
 */

require_once __DIR__ . '/support/NachpruefungRest.php';

class CalendarFileTest extends FFBooking_Nachpruefung_Test_Case {

	protected function setUp(): void {
		parent::setUp();
		$GLOBALS['ffbooking_test_transients'] = array();
		update_option( 'ffbooking_db_version', FFBOOKING_DB_VERSION );
		update_option( FFBooking_Install::REVISION_OPTION, FFBooking_Install::SCHEMA_REVISION );
		$this->type( array( 'description' => "Erste Zeile\nZweite Zeile" ) );
	}

	protected function tearDown(): void {
		parent::tearDown();
		$GLOBALS['ffbooking_test_locale']       = 'de_DE';
		$GLOBALS['ffbooking_test_locale_stack'] = array();
	}

	private function token() {
		return str_repeat( 'ab', 24 );
	}

	private function get( $token = null ) {
		return FFBooking_Calendar_File::response( 'GET', null === $token ? $this->token() : $token );
	}

	public function test_gueltiger_schluessel_liefert_die_datei() {
		$this->db->booking = $this->row( array( 'ics_sequence' => '2', 'meet_url' => 'https://meet.google.com/abc' ) );
		$r                 = $this->get();

		$this->assertSame( 200, $r['status'] );
		$this->assertStringStartsWith( "BEGIN:VCALENDAR\r\n", $r['body'] );
		$this->assertStringContainsString( "METHOD:PUBLISH\r\n", $r['body'] );
		$this->assertStringContainsString( "UID:ffb-5@example.com\r\n", $r['body'], 'Gleiche UID wie im Anhang der Mail.' );
		$this->assertStringContainsString( "SEQUENCE:2\r\n", $r['body'] );
		$this->assertStringContainsString( "STATUS:CONFIRMED\r\n", $r['body'] );
		$this->assertStringContainsString( 'DTSTART:' . $this->start()->format( 'Ymd\THis\Z' ), $r['body'] );
		$this->assertStringNotContainsString( 'ATTENDEE', $r['body'] );
	}

	/**
	 * Nur METHOD unterscheidet die Datei vom Anhang der Mail, also auch keine weiteren Personendaten.
	 */
	public function test_nichts_ausser_dem_inhalt_des_anhangs() {
		$row               = $this->row( array( 'phone' => '+49 30 123', 'answers' => '{"Frage":"Antwort"}' ) );
		$this->db->booking = $row;
		$body              = $this->get()['body'];
		$attachment        = FFBooking_Mailer::render( 'confirmation', $row )['ics'];

		$clean = static function ( $ics ) {
			return preg_replace( array( '/^DTSTAMP:.*$/m', '/^METHOD:.*$/m' ), '', $ics );
		};
		$this->assertSame( $clean( $attachment ), $clean( $body ) );
		foreach ( array( 'Maria', 'maria@kundin.example', '+49 30 123', 'Antwort', $this->token() ) as $private ) {
			$this->assertStringNotContainsString( $private, $body );
		}
	}

	public function test_kopfzeilen() {
		$this->db->booking = $this->row( array( 'name' => "Eve\r\nX-Boese: 1" ) );
		$this->type( array( 'title' => "Termin\"\r\nX-Boese: 1" ) );
		$headers = $this->get()['headers'];

		$this->assertSame( 'text/calendar; charset=utf-8', $headers['Content-Type'] );
		$this->assertMatchesRegularExpression( '/\Ainline; filename="termin-\d{4}-\d\d-\d\d\.ics"\z/', $headers['Content-Disposition'] );
		$this->assertSame( 'nosniff', $headers['X-Content-Type-Options'] );
		$this->assertStringContainsString( 'no-store', $headers['Cache-Control'] );
		$this->assertStringContainsString( 'noindex', $headers['X-Robots-Tag'] );
		$this->assertDoesNotMatchRegularExpression( '/[\r\n]/', implode( '', $headers ) );
	}

	/**
	 * Kein Unterschied zwischen falscher Form, unbekanntem Schluessel und einem Treffer, der nicht genau passt.
	 */
	public function test_falsche_schluessel_bekommen_alle_dieselbe_404() {
		$unknown = $this->get( str_repeat( 'cd', 24 ) );
		$this->assertSame( 404, $unknown['status'] );
		$this->assertSame( '', $unknown['body'] );

		$this->db->booking = $this->row();
		$wrong             = array( '', 'abc', strtoupper( $this->token() ), $this->token() . "\n", $this->token() . '0', substr( $this->token(), 1 ), 'xx' . $this->token(), array( 'x' ), str_repeat( 'cd', 24 ) );
		foreach ( $wrong as $token ) {
			$this->assertSame( $unknown, $this->get( $token ) );
		}
	}

	public function test_falsche_form_fragt_die_datenbank_nicht() {
		$this->db->queries = array();
		$this->get( "' OR 1=1" );
		$this->assertSame( array(), preg_grep( '/ffbooking_bookings/', $this->db->queries ) );
	}

	public function test_abgesagt_und_vergangen_ohne_datei() {
		$this->db->booking = $this->row( array( 'status' => 'cancelled' ) );
		$r                 = $this->get();
		$this->assertSame( array( 410, 'cancelled', '' ), array( $r['status'], $r['reason'], $r['body'] ) );
		$this->assertSame( 'text/html; charset=utf-8', $r['headers']['Content-Type'] );
		$this->assertSame( 'This appointment has already been cancelled.', FFBooking_Calendar_File::message( 'cancelled' ) );

		$this->db->booking = $this->row( array( 'start_utc' => '2020-01-01 09:00:00', 'end_utc' => '2020-01-01 09:30:00' ) );
		$r                 = $this->get();
		$this->assertSame( array( 410, 'past', '' ), array( $r['status'], $r['reason'], $r['body'] ) );
		$this->assertSame( 'This appointment is in the past.', FFBooking_Calendar_File::message( 'past' ) );
	}

	public function test_nur_get() {
		$this->db->booking = $this->row();
		foreach ( array( 'POST', 'HEAD', 'PUT', 'DELETE', '' ) as $method ) {
			$r = FFBooking_Calendar_File::response( $method, $this->token() );
			$this->assertSame( 405, $r['status'], $method );
			$this->assertSame( 'GET', $r['headers']['Allow'] );
			$this->assertSame( '', $r['body'] );
		}
	}

	/**
	 * Eigener Zaehler: Die Abfrage der freien Zeiten leidet nicht unter Abrufen der Datei. Nur falsche Schluessel
	 * zaehlen, ein richtiger geht auch nach zu vielen Fehlversuchen durch (gemeinsame Adresse hinter einem Proxy).
	 */
	public function test_nur_falsche_schluessel_zaehlen() {
		for ( $i = 0; $i < FFBooking_Rest::SLOTS_LIMIT; $i++ ) {
			$this->db->booking = $this->row();
			$this->assertSame( 200, $this->get()['status'] );
			$this->db->booking = null;
			$this->assertSame( 404, $this->get()['status'] );
		}
		$this->assertSame( 429, $this->get()['status'] );
		$this->assertTrue( FFBooking_Rest::check_window_limit( 'slots', FFBooking_Rest::SLOTS_LIMIT ) );

		$this->db->booking = $this->row();
		$this->assertSame( 200, $this->get()['status'], 'Ein richtiger Schluessel wird nie ausgesperrt.' );

		$this->db->booking      = null;
		$_SERVER['REMOTE_ADDR'] = '10.0.0.10';
		$this->assertSame( 404, $this->get()['status'] );
	}

	public function test_termintyp_geloescht() {
		$this->db->types   = array();
		$this->db->booking = $this->row();
		$r                 = $this->get();
		$this->assertSame( 200, $r['status'] );
		$this->assertStringContainsString( 'SUMMARY:Appointment with Fines Finest', $r['body'] );
	}

	public function test_sprache_des_termintyps_und_zurueck() {
		$this->type( array( 'mail_language' => 'en_US' ) );
		$this->db->booking = $this->row();
		$this->get();
		$this->assertSame( 'de_DE', $GLOBALS['ffbooking_test_locale'] );
		$this->assertSame( array(), $GLOBALS['ffbooking_test_locale_stack'] );
	}

	public function test_adresse() {
		$this->assertSame( 'https://example.com/?ffbooking_ics=' . $this->token(), FFBooking_Calendar_File::url( $this->row() ) );
		$this->assertSame( '', FFBooking_Calendar_File::url( array() ) );
	}
}
