<?php
/**
 * Pruefrunde 05.12.2026, Rest der Serverseite: Deinstallation (S2), Setup-Seite (S4b, S11, S17),
 * Datenschutztext (S10), Zwischenordner der Kalenderdateien (S12), Meldungen zum Brevo-Schluessel (S16)
 * und das Skript der Vorlagenauswahl (S18).
 *
 * @package FinesFinestBooking
 */

require_once __DIR__ . '/support/PruefrundeServer.php';
require_once ABSPATH . 'includes/class-ffb-privacy.php';
require_once ABSPATH . 'includes/class-ffb-setup-page.php';

/**
 * Datenbank, deren Abfrage der eingeplanten Erinnerungen scheitert.
 */
class FFBooking_Broken_Wpdb extends FFBooking_Fake_Wpdb {

	public function get_results( $query, $output = null ) {
		throw new RuntimeException( 'Tabelle fehlt' );
	}
}

class PruefrundeServerMiscTest extends FFBooking_Brevo_Test_Case {

	/**
	 * Ordner fuer den Upload-Ersatz.
	 *
	 * @var string
	 */
	protected $dir = '';

	protected function setUp(): void {
		parent::setUp();
		$GLOBALS['ffbooking_test_site_transients_gone'] = array();
		$GLOBALS['ffbooking_test_cleared_hooks']        = array();
		$this->dir                                      = sys_get_temp_dir() . '/ffbooking-pruefrunde-' . uniqid();
	}

	protected function tearDown(): void {
		parent::tearDown();
		unset( $GLOBALS['ffbooking_test_upload_basedir'], $GLOBALS['ffbooking_test_sites'], $GLOBALS['ffbooking_test_blog'], $GLOBALS['ffbooking_test_blog_stack'] );
		if ( is_dir( $this->dir . '/ffb-tmp' ) ) {
			foreach ( array_merge( (array) glob( $this->dir . '/ffb-tmp/*' ), array( $this->dir . '/ffb-tmp/.htaccess' ) ) as $file ) {
				if ( is_file( $file ) ) {
					unlink( $file );
				}
			}
			rmdir( $this->dir . '/ffb-tmp' );
		}
		if ( is_dir( $this->dir ) ) {
			rmdir( $this->dir );
		}
	}

	private function uninstall() {
		if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
			define( 'WP_UNINSTALL_PLUGIN', 'fines-finest-booking/fines-finest-booking.php' );
		}
		include ABSPATH . 'uninstall.php';
	}

	private function code( $file ) {
		return str_replace( "\r\n", "\n", file_get_contents( ABSPATH . $file ) );
	}

	/**
	 * Optionen einer Website mit Haken "Daten loeschen", verbundenem Google-Konto und einer fremden Option.
	 *
	 * @param int $delete Haken gesetzt?
	 * @return array
	 */
	private function site_options( $delete = 1 ) {
		return array(
			'ffbooking_settings'      => array( 'delete_on_uninstall' => $delete ),
			'ffbooking_db_version'    => 6,
			FFBooking_Google::OPTION  => array( 'refresh_token' => 'r-token' ),
			'fremde_option'           => 'bleibt',
		);
	}

	/*
	 * S2: Vor dem Loeschen gibt die Deinstallation die Erinnerungen bei Brevo frei und widerruft das Google-Token.
	 */

	public function test_s2_deinstallation_loescht_bei_brevo_und_widerruft_bei_google() {
		$GLOBALS['ffbooking_test_options'] = $this->site_options();
		$this->db->results                 = array(
			array(
				array(
					'id'                => 7,
					'status'            => 'confirmed',
					'reminder_at'       => '2026-03-02 09:00:00',
					'reminder_state'    => 'scheduled',
					'brevo_reminder_id' => 'm-7',
				),
			),
		);
		$GLOBALS['ffbooking_test_http'] = array( array( 204, null ), array( 200, array() ) );

		$this->uninstall();

		$calls = $this->calls();
		$this->assertSame( 'DELETE', $calls[0]['method'] );
		$this->assertStringEndsWith( '/smtp/email/m-7', $calls[0]['url'], 'Die eingeplante Erinnerung ist bei Brevo geloescht.' );
		$this->assertSame( FFBooking_Google::REVOKE_URL, $calls[1]['url'] );
		$this->assertSame( array( 'token' => 'r-token' ), $calls[1]['body'], 'Das Token ist bei Google widerrufen.' );

		$this->assertSame( array( 'fremde_option' ), array_keys( $GLOBALS['ffbooking_test_options'] ) );
		$this->assertCount( 4, preg_grep( '/^DROP TABLE/', $this->db->queries ) );

		$select = key( preg_grep( '/^SELECT id, status, reminder_at/', $this->db->queries ) );
		$drop   = key( preg_grep( '/^DROP TABLE/', $this->db->queries ) );
		$this->assertTrue( $select < $drop, 'Erst freigeben, dann loeschen.' );
	}

	public function test_s2_fehler_bei_brevo_und_google_halten_die_deinstallation_nicht_auf() {
		$this->db                          = new FFBooking_Broken_Wpdb();
		$GLOBALS['wpdb']                   = $this->db;
		$GLOBALS['ffbooking_test_options'] = $this->site_options();
		$GLOBALS['ffbooking_test_http']    = array( new WP_Error( 'http_request_failed', 'Zeit abgelaufen' ) );

		$this->uninstall();

		$this->assertSame( array( 'fremde_option' ), array_keys( $GLOBALS['ffbooking_test_options'] ) );
		$this->assertCount( 4, preg_grep( '/^DROP TABLE/', $this->db->queries ) );
	}

	public function test_s2_ohne_haken_geht_nichts_raus() {
		$GLOBALS['ffbooking_test_options'] = $this->site_options( 0 );

		$this->uninstall();

		$this->assertSame( array(), $this->calls(), 'Weder Brevo noch Google werden angesprochen.' );
		$this->assertSame( array(), $this->db->queries );
		$this->assertCount( 4, $GLOBALS['ffbooking_test_options'], 'Alles bleibt, wie bisher.' );
	}

	/*
	 * S2b: In einem Netzwerk laeuft das Aufraeumen ueber alle Websites, jede mit ihrer eigenen Einstellung.
	 */

	public function test_s2b_multisite_raeumt_jede_website_nach_ihrer_einstellung_auf() {
		$GLOBALS['ffbooking_test_settings'] = array(); // Kein Brevo-Schluessel, es geht um die Websites.
		$GLOBALS['ffbooking_test_sites']    = array(
			1 => array_diff_key( $this->site_options( 1 ), array( FFBooking_Google::OPTION => 1 ) ),
			2 => array_diff_key( $this->site_options( 0 ), array( FFBooking_Google::OPTION => 1 ) ),
			3 => array_diff_key( $this->site_options( 1 ), array( FFBooking_Google::OPTION => 1 ) ),
			4 => array( 'fremde_option' => 'Website ohne das Plugin' ),
		);
		$GLOBALS['ffbooking_test_options']  = $GLOBALS['ffbooking_test_sites'][1];

		$this->uninstall();

		$sites = $GLOBALS['ffbooking_test_sites'];
		$this->assertSame( array( 'fremde_option' ), array_keys( $sites[1] ) );
		$this->assertArrayHasKey( 'ffbooking_settings', $sites[2], 'Ohne Haken bleibt die Website unberuehrt.' );
		$this->assertArrayHasKey( 'ffbooking_db_version', $sites[2] );
		$this->assertSame( array( 'fremde_option' ), array_keys( $sites[3] ) );
		$this->assertSame( array( 'fremde_option' => 'Website ohne das Plugin' ), $sites[4] );

		$drops = implode( "\n", preg_grep( '/^DROP TABLE/', $this->db->queries ) );
		$this->assertStringContainsString( 'DROP TABLE IF EXISTS wp_ffbooking_bookings', $drops );
		$this->assertStringContainsString( 'DROP TABLE IF EXISTS wp_3_ffbooking_bookings', $drops );
		$this->assertStringNotContainsString( 'wp_2_', $drops );
		$this->assertStringNotContainsString( 'wp_4_', $drops );
		$this->assertSame( 'wp_', $this->db->prefix, 'Am Ende wieder auf der Ausgangs-Website.' );
	}

	/*
	 * S4b und S11 und S17: Setup-Seite.
	 */

	public function test_s4b_setup_seite_setzt_donotcachepage() {
		$code  = $this->code( 'includes/class-ffb-setup-page.php' );
		$start = strpos( $code, 'protected static function send_headers()' );
		$body  = substr( $code, $start, strpos( $code, 'nocache_headers();', $start ) - $start );

		$this->assertStringContainsString( "if ( ! defined( 'DONOTCACHEPAGE' ) ) {\n\t\t\tdefine( 'DONOTCACHEPAGE', true );", $body );
	}

	public function test_s11_kein_nonce_des_backends_auf_der_seite_ohne_anmeldung() {
		// Jeder Nonce, den die Skripttexte des Backends tragen, muss auf der Setup-Seite fehlen.
		$top = array();
		preg_match_all( "/'(\w+)'\s*=>\s*wp_create_nonce\(/", $this->code( 'includes/class-ffb-admin.php' ), $m );
		foreach ( $m[1] as $key ) {
			$top[ $key ] = 'nonce-' . $key;
		}
		$mail = array( 'loading' => 'Building preview …' );
		preg_match_all( "/'(\w+)'\s*=>\s*wp_create_nonce\(/", $this->code( 'includes/class-ffb-mails-admin.php' ), $m );
		foreach ( $m[1] as $key ) {
			$mail[ $key ] = 'nonce-' . $key;
		}
		$this->assertArrayHasKey( 'nonce', $mail, 'Die Suche findet den Nonce der Mail-Karten.' );

		$out = FFBooking_Setup_Page::public_script_texts(
			array_merge(
				$top,
				array(
					'ajaxUrl' => 'https://example.com/wp-admin/admin-ajax.php',
					'copied'  => 'Copied',
					'mail'    => $mail,
				)
			)
		);

		$this->assertStringNotContainsString( 'nonce-', wp_json_encode( $out ) );
		$this->assertArrayNotHasKey( 'ajaxUrl', $out );
		$this->assertSame( 'Copied', $out['copied'], 'Die Texte bleiben.' );
		$this->assertSame( array( 'loading' => 'Building preview …' ), $out['mail'] );

		$this->assertStringContainsString( "wp_localize_script( 'ffbooking-setup', 'FFBOOKING_ADMIN', self::public_script_texts( FFBooking_Admin::script_texts() ) );", $this->code( 'includes/class-ffb-setup-page.php' ) );
	}

	public function test_s17_schlusssatz_passt_zur_aufgabe_des_links() {
		$this->assertSame( 'That was the Google part. You can close this window.', FFBooking_Setup_Page::done_text( 'google' ) );
		$this->assertSame( 'Done. You can close this window.', FFBooking_Setup_Page::done_text( 'brevo' ) );
		$this->assertSame( 'Your booking calendar is set up. You can close this window.', FFBooking_Setup_Page::done_text( 'allday' ), 'Erst der letzte Schritt richtet den Kalender fertig ein.' );

		$code  = $this->code( 'includes/class-ffb-setup-page.php' );
		$start = strpos( $code, 'protected static function render_done( $kind )' );
		$body  = substr( $code, $start );
		$this->assertSame( 1, substr_count( $code, 'Your booking calendar is set up.' ), 'Der Satz steht nicht mehr fest in der Fertig-Ansicht.' );
		$this->assertTrue( strpos( $body, "self::form_fields( 'allday_start' )" ) < strpos( $body, 'self::done_text( $kind )' ), 'Mit Angebot steht der Satz unter dem Button.' );
	}

	public function test_s17_meldung_nach_abgelaufener_seite_sagt_was_zu_tun_ist() {
		$text = FFBooking_Setup_Page::expired_text( 'google' );
		$this->assertStringContainsString( 'nothing was saved', $text );
		$this->assertStringContainsString( '"Check and save"', $text, 'Mit der Beschriftung des Buttons.' );
		$this->assertSame( $text, FFBooking_Setup_Page::expired_text( 'brevo' ) );
		$this->assertStringNotContainsString( 'Check and save', FFBooking_Setup_Page::expired_text( 'allday' ), 'Dort heisst der Button anders.' );
		$this->assertStringContainsString( 'nothing was saved', FFBooking_Setup_Page::expired_text( 'allday' ) );

		$code = $this->code( 'includes/class-ffb-setup-page.php' );
		$this->assertStringNotContainsString( 'Please enter it again.', $code );
		$this->assertSame( 2, substr_count( $code, "esc_html_e( 'Check and save', 'fines-finest-booking' )" ), 'Die Buttons heissen so, wie die Meldung sie nennt.' );
	}

	/*
	 * S10: Der Datenschutztext nennt alles, was an Google geht.
	 */

	public function test_s10_datenschutztext_nennt_telefon_und_quelle_bei_google() {
		$text = FFBooking_Privacy::policy_text();

		$this->assertStringContainsString( 'Your name, your email address, your phone number if given, your answers from the form and the page or ad you booked from are transmitted to Google', $text );

		// Der Text folgt dem Code: Beides steht in der Beschreibung des Kalendereintrags.
		$description = FFBooking_Google::build_description( FFBooking_Bookings::payload( $this->booking() ) );
		$this->assertStringContainsString( 'Phone: +49 30 123', $description );
		$this->assertStringContainsString( 'Booked on: instagram', $description );
	}

	/*
	 * S12: Zwischenordner der Kalenderdateien.
	 */

	private function write_ics() {
		$method = new ReflectionMethod( 'FFBooking_Mailer', 'write_ics' );
		$method->setAccessible( true );

		return $method->invoke( null, $this->booking(), 'BEGIN:VCALENDAR', 'REQUEST' );
	}

	public function test_s12_htaccess_sperrt_auch_in_apache_24() {
		$GLOBALS['ffbooking_test_upload_basedir'] = $this->dir;

		$file = $this->write_ics();

		$this->assertFileExists( $file );
		$htaccess = file_get_contents( $this->dir . '/ffb-tmp/.htaccess' );
		$this->assertStringContainsString( "<IfModule mod_authz_core.c>\n\tRequire all denied\n</IfModule>", $htaccess );
		$this->assertStringContainsString( "<IfModule !mod_authz_core.c>\n\tOrder allow,deny\n\tDeny from all\n</IfModule>", $htaccess );
	}

	public function test_s12_alte_htaccess_wird_erneuert_eine_angepasste_bleibt() {
		$GLOBALS['ffbooking_test_upload_basedir'] = $this->dir;
		mkdir( $this->dir . '/ffb-tmp', 0777, true );
		file_put_contents( $this->dir . '/ffb-tmp/.htaccess', "Order allow,deny\nDeny from all\n" );

		$this->write_ics();
		$this->assertSame( FFBooking_Mailer::htaccess_content(), file_get_contents( $this->dir . '/ffb-tmp/.htaccess' ), 'Die Datei aus 1.8 kannte nur Apache 2.2.' );

		$eigen = "# von Hand\nRequire all denied\n";
		file_put_contents( $this->dir . '/ffb-tmp/.htaccess', $eigen );
		$this->write_ics();
		$this->assertSame( $eigen, file_get_contents( $this->dir . '/ffb-tmp/.htaccess' ) );
	}

	public function test_s12_dateiname_mit_32_zeichen_zufall() {
		$GLOBALS['ffbooking_test_upload_basedir'] = $this->dir;

		$a = $this->write_ics();
		$b = $this->write_ics();

		$this->assertMatchesRegularExpression( '/termin-42-[a-f0-9]{32}\.ics$/', $a );
		$this->assertNotSame( $a, $b );
	}

	/*
	 * S16: Klare Meldungen, wenn Brevo den Schluessel ablehnt oder die IP sperrt.
	 */

	public function test_s16_test_reicht_die_klaren_fehler_durch() {
		$GLOBALS['ffbooking_test_http'] = array( array( 401, array( 'message' => 'Key not found', 'code' => 'unauthorized' ) ) );
		$error                          = FFBooking_Brevo::test();
		$this->assertSame( 'ffbooking_brevo_rejected', $error->get_error_code() );
		$this->assertSame( 'Brevo rejected the key. Check that you copied all of it and try again.', $error->get_error_message() );

		$GLOBALS['ffbooking_test_http'] = array( array( 401, array( 'message' => 'We have detected you are using an unrecognised IP address 203.0.113.7.' ) ) );
		$error                          = FFBooking_Brevo::test();
		$this->assertSame( 'ffbooking_brevo_ip', $error->get_error_code() );
		$this->assertStringContainsString( 'Authorised IPs', $error->get_error_message() );

		$GLOBALS['ffbooking_test_http'] = array( array( 500, array( 'message' => 'kaputt' ) ) );
		$error                          = FFBooking_Brevo::test();
		$this->assertSame( 'ffbooking_brevo_http_500', $error->get_error_code(), 'Alles andere wie bisher.' );
		$this->assertSame( 'Brevo responded with status 500.', $error->get_error_message() );

		$GLOBALS['ffbooking_test_http'] = array( array( 200, array( 'email' => 'fine@example.com' ) ) );
		$this->assertTrue( FFBooking_Brevo::test() );
	}

	public function test_s16_listen_zeigen_keinen_rohtext_bei_abgelehntem_schluessel() {
		foreach ( array( 401, 403 ) as $status ) {
			$GLOBALS['ffbooking_test_http'] = array( array( $status, array( 'message' => 'Key not found' ) ) );
			$error                          = FFBooking_Brevo::get_lists( true );
			$this->assertSame( 'ffbooking_brevo_rejected', $error->get_error_code() );
			$this->assertStringNotContainsString( 'Key not found', $error->get_error_message() );
			$this->assertStringContainsString( 'Brevo rejected the key', $error->get_error_message() );
		}

		$GLOBALS['ffbooking_test_http'] = array( array( 500, array( 'message' => 'kaputt' ) ) );
		$error                          = FFBooking_Brevo::get_lists( true );
		$this->assertSame( 'ffbooking_brevo_http_500', $error->get_error_code() );
		$this->assertSame( 'kaputt', $error->get_error_message(), 'Andere Fehler wie bisher.' );

		$GLOBALS['ffbooking_test_http'] = array( array( 200, array( 'lists' => array( array( 'id' => 4, 'name' => 'Kundinnen' ) ) ) ) );
		$this->assertSame( array( 4 => 'Kundinnen' ), FFBooking_Brevo::get_lists( true ) );
	}

	/*
	 * S18: Das Skript der Vorlagenauswahl haelt den Fokus und speichert nicht bei jedem Pfeiltastendruck.
	 */

	public function test_s18_skript_haelt_den_fokus_und_wartet_bei_tastaturbedienung() {
		$code   = $this->code( 'includes/class-ffb-brevo-mails.php' );
		$start  = strpos( $code, "<<<'JS'" );
		$script = substr( $code, $start, strpos( $code, "\nJS;", $start ) - $start );

		$this->assertStringContainsString( 'box.replaceWith(fresh);', $script );
		$this->assertTrue( strpos( $script, 'box.replaceWith(fresh);' ) < strpos( $script, 'if (el) { el.focus(); }', strpos( $script, 'box.replaceWith(fresh);' ) ), 'Nach dem Ersetzen kommt der Fokus zurueck.' );
		$this->assertStringContainsString( "back = '[data-ffb-brevo-select]'", $script, 'Ziel ist die Auswahl im neuen Kasten.' );

		$change = substr( $script, strpos( $script, "document.addEventListener('change'" ) );
		$change = substr( $change, 0, strpos( $change, '});' ) );
		$this->assertStringContainsString( "sel.setAttribute('data-ffb-brevo-pending', '1');\n\t\t\treturn;", $change, 'Mit der Tastatur geaendert: merken statt speichern.' );
		$this->assertStringContainsString( "document.addEventListener('focusout'", $script, 'Gespeichert wird, wenn die Auswahl den Fokus verliert.' );
		$this->assertStringContainsString( "e.key === 'Enter' && sel.hasAttribute('data-ffb-brevo-pending')", $script, 'Oder mit Enter.' );
		$this->assertSame( 1, substr_count( $script, "{ do: 'save', value: sel.value }" ), 'Ein einziger Weg zum Speichern.' );
	}
}
