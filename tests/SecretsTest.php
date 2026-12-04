<?php
/**
 * Tests fuer das verschluesselte Speichern von Client-Secret, Brevo-Schluessel und Google-Token.
 *
 * Konstanten lassen sich in PHP nicht wieder entfernen. Faelle mit Konstanten laufen deshalb
 * in einem eigenen Prozess.
 *
 * @package FinesFinestBooking
 */

use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\TestCase;

require_once ABSPATH . 'includes/class-ffb-admin.php';

class SecretsTest extends TestCase {

	protected function setUp(): void {
		if ( ! FFBooking_Secrets::available() ) {
			$this->markTestSkipped( 'Weder die Erweiterung sodium noch sodium_compat ist geladen (FFBOOKING_SODIUM_COMPAT).' );
		}
		$GLOBALS['ffbooking_test_options'] = array( 'ffbooking_secret' => str_repeat( 'a', 64 ) );
		$GLOBALS['ffbooking_test_race']    = array();
	}

	/**
	 * Ruft eine geschuetzte Methode der Admin-Klasse auf.
	 *
	 * @param string $name Methode.
	 * @param array  $args Argumente.
	 * @return mixed
	 */
	protected function admin( $name, $args ) {
		$method = new ReflectionMethod( 'FFBooking_Admin', $name );
		$method->setAccessible( true );

		return $method->invokeArgs( null, $args );
	}

	public function test_verschluesseln_und_entschluesseln() {
		$geheim = 'GOCSPX-abcdefghijklmnop1234';
		$box    = FFBooking_Secrets::encrypt( $geheim );

		$this->assertStringStartsWith( 'ffbenc1:', $box );
		$this->assertStringNotContainsString( $geheim, $box );
		$this->assertSame( $geheim, FFBooking_Secrets::decrypt( $box ) );
		$this->assertNotSame( $box, FFBooking_Secrets::encrypt( $geheim ), 'Jedes Mal eine neue Nonce.' );
	}

	public function test_leer_bleibt_leer_und_nichts_doppelt() {
		$this->assertSame( '', FFBooking_Secrets::encrypt( '' ) );
		$box = FFBooking_Secrets::encrypt( 'xyz' );
		$this->assertSame( $box, FFBooking_Secrets::encrypt( $box ), 'Schon verschluesselt wird nicht noch einmal verschluesselt.' );
	}

	public function test_klartext_aus_alten_versionen_wird_gelesen() {
		$this->assertSame( 'alter-klartext', FFBooking_Secrets::decrypt( 'alter-klartext' ) );
		$this->assertSame( '', FFBooking_Secrets::decrypt( null ) );
	}

	public function test_falscher_schluessel_gibt_false_und_meldet() {
		$box = FFBooking_Secrets::encrypt( 'brevo-key-1234567890' );
		$GLOBALS['ffbooking_test_options']['ffbooking_secret']   = str_repeat( 'b', 64 );
		$GLOBALS['ffbooking_test_options']['ffbooking_settings'] = array( 'brevo_api_key' => $box );

		$this->assertFalse( FFBooking_Secrets::decrypt( $box ) );
		$this->assertSame( '', FFBooking_Secrets::setting( 'brevo_api_key' ) );
		$this->assertSame( array( 'brevo_api_key' ), FFBooking_Secrets::problems() );
		$this->assertStringContainsString( 'Brevo API key', FFBooking_Secrets::problem_text() );

		FFBooking_Secrets::clear_problem( 'brevo_api_key' );
		$this->assertSame( '', FFBooking_Secrets::problem_text() );
		$this->assertArrayNotHasKey( 'ffbooking_secrets_problem', $GLOBALS['ffbooking_test_options'] );
	}

	public function test_kaputter_wert_gibt_false() {
		$this->assertFalse( FFBooking_Secrets::decrypt( 'ffbenc1:kein-base64!!' ) );
		$this->assertFalse( FFBooking_Secrets::decrypt( 'ffbenc1:' . base64_encode( 'zu kurz' ) ) );
	}

	public function test_umstellung_verschluesselt_klartext_einmal() {
		$GLOBALS['ffbooking_test_options']['ffbooking_settings']      = array(
			'google_client_secret' => 'GOCSPX-klartext-123456',
			'brevo_api_key'        => '',
			'title'                => 'Termin',
		);
		$GLOBALS['ffbooking_test_options']['ffbooking_google_tokens'] = array(
			'refresh_token' => '1//refresh',
			'access_token'  => 'ya29.access',
			'expires_at'    => 123,
			'account'       => 'kundin@example.com',
		);

		FFBooking_Secrets::maybe_migrate();

		$settings = $GLOBALS['ffbooking_test_options']['ffbooking_settings'];
		$tokens   = $GLOBALS['ffbooking_test_options']['ffbooking_google_tokens'];
		$this->assertStringStartsWith( 'ffbenc1:', $settings['google_client_secret'] );
		$this->assertSame( '', $settings['brevo_api_key'], 'Leere Felder bleiben leer.' );
		$this->assertSame( 'Termin', $settings['title'] );
		$this->assertStringStartsWith( 'ffbenc1:', $tokens['refresh_token'] );
		$this->assertStringStartsWith( 'ffbenc1:', $tokens['access_token'] );
		$this->assertSame( 'kundin@example.com', $tokens['account'] );
		$this->assertSame( 'database', $GLOBALS['ffbooking_test_options']['ffbooking_secrets_encrypted'] );

		$this->assertSame( 'GOCSPX-klartext-123456', FFBooking_Secrets::setting( 'google_client_secret' ) );
		$offen = FFBooking_Secrets::open_tokens( $tokens );
		$this->assertSame( '1//refresh', $offen['refresh_token'] );
		$this->assertSame( 'ya29.access', $offen['access_token'] );

		// Ein zweiter Lauf aendert nichts mehr.
		FFBooking_Secrets::maybe_migrate();
		$this->assertSame( $settings, $GLOBALS['ffbooking_test_options']['ffbooking_settings'] );
	}

	public function test_umstellung_merkt_sich_nichts_bei_unlesbarem_wert() {
		$box = FFBooking_Secrets::encrypt( 'brevo-key-1234567890' );
		$GLOBALS['ffbooking_test_options']['ffbooking_secret']   = str_repeat( 'c', 64 );
		$GLOBALS['ffbooking_test_options']['ffbooking_settings'] = array( 'brevo_api_key' => $box );

		FFBooking_Secrets::maybe_migrate();

		$this->assertArrayNotHasKey( 'ffbooking_secrets_encrypted', $GLOBALS['ffbooking_test_options'] );
		$this->assertSame( $box, $GLOBALS['ffbooking_test_options']['ffbooking_settings']['brevo_api_key'], 'Nichts wird geloescht.' );
		$this->assertSame( array( 'brevo_api_key' ), FFBooking_Secrets::problems() );
	}

	public function test_hinweis_verschwindet_wenn_der_alte_schluessel_zurueck_ist() {
		$box = FFBooking_Secrets::encrypt( 'brevo-key-1234567890' );
		$GLOBALS['ffbooking_test_options']['ffbooking_secrets_encrypted'] = 'database';
		$GLOBALS['ffbooking_test_options']['ffbooking_settings']          = array( 'brevo_api_key' => $box );

		$GLOBALS['ffbooking_test_options']['ffbooking_secret'] = str_repeat( 'd', 64 );
		$this->assertSame( '', FFBooking_Secrets::setting( 'brevo_api_key' ), 'Beim Lesen faellt es auf.' );
		FFBooking_Secrets::maybe_migrate();
		$this->assertSame( array( 'brevo_api_key' ), FFBooking_Secrets::problems() );

		$GLOBALS['ffbooking_test_options']['ffbooking_secret'] = str_repeat( 'a', 64 );
		FFBooking_Secrets::maybe_migrate();
		$this->assertSame( array(), FFBooking_Secrets::problems() );
		$this->assertSame( $box, $GLOBALS['ffbooking_test_options']['ffbooking_settings']['brevo_api_key'] );
	}

	public function test_hinweis_zeigt_nur_die_letzten_vier_zeichen() {
		$GLOBALS['ffbooking_test_options']['ffbooking_settings'] = array(
			'brevo_api_key'        => FFBooking_Secrets::encrypt( 'xkeysib-1234567890-ABCD' ),
			'google_client_secret' => FFBooking_Secrets::encrypt( 'kurz' ),
		);

		$this->assertSame( 'ABCD', FFBooking_Secrets::hint( 'brevo_api_key' ) );
		$this->assertSame( '', FFBooking_Secrets::hint( 'google_client_secret' ), 'Kurze Werte verraten nichts.' );
		$this->assertTrue( FFBooking_Secrets::has( 'google_client_secret' ) );
	}

	public function test_eingabe_leer_behaelt_den_gespeicherten_wert() {
		$box   = FFBooking_Secrets::encrypt( 'xkeysib-alt-123456' );
		$clean = array( 'brevo_api_key' => $box );

		$this->assertSame( $box, $this->admin( 'secret_from_input', array( 'brevo_api_key', '', array( 'brevo_api_key' => '' ), $clean ) ) );
	}

	public function test_eingabe_neu_ersetzt_und_verschluesselt() {
		$clean = array( 'brevo_api_key' => FFBooking_Secrets::encrypt( 'xkeysib-alt-123456' ) );
		FFBooking_Secrets::flag_problem( 'brevo_api_key' );

		$neu = $this->admin( 'secret_from_input', array( 'brevo_api_key', '  xkeysib-neu-654321 ', array(), $clean ) );

		$this->assertStringStartsWith( 'ffbenc1:', $neu );
		$this->assertSame( 'xkeysib-neu-654321', FFBooking_Secrets::decrypt( $neu ) );
		$this->assertSame( array(), FFBooking_Secrets::problems(), 'Neue Eingabe loest das Problem.' );
	}

	public function test_eingabe_haken_loescht() {
		$clean = array( 'brevo_api_key' => FFBooking_Secrets::encrypt( 'xkeysib-alt-123456' ) );

		$this->assertSame( '', $this->admin( 'secret_from_input', array( 'brevo_api_key', 'egal', array( 'brevo_api_key_delete' => '1' ), $clean ) ) );
	}

	/**
	 * Mit FFBOOKING_ENCRYPTION_KEY wird umgeschluesselt, alte Werte bleiben lesbar.
	 */
	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	public function test_schluessel_aus_wp_config_schluesselt_um() {
		$alt = FFBooking_Secrets::encrypt( 'GOCSPX-vorher-123456' );
		$GLOBALS['ffbooking_test_options']['ffbooking_settings']          = array( 'google_client_secret' => $alt );
		$GLOBALS['ffbooking_test_options']['ffbooking_secrets_encrypted'] = 'database';

		define( 'FFBOOKING_ENCRYPTION_KEY', 'ein-langer-zufaelliger-schluessel-fuer-tests' );
		$this->assertSame( 'config', FFBooking_Secrets::key_source() );

		$stale = null;
		$this->assertSame( 'GOCSPX-vorher-123456', FFBooking_Secrets::decrypt( $alt, $stale ) );
		$this->assertTrue( $stale );

		FFBooking_Secrets::maybe_migrate();

		$neu = $GLOBALS['ffbooking_test_options']['ffbooking_settings']['google_client_secret'];
		$this->assertNotSame( $alt, $neu );
		$this->assertSame( 'GOCSPX-vorher-123456', FFBooking_Secrets::decrypt( $neu, $stale ) );
		$this->assertFalse( $stale );
		$this->assertSame( 'config', $GLOBALS['ffbooking_test_options']['ffbooking_secrets_encrypted'] );
	}

	/**
	 * Ein zu kurzer Schluessel gilt nicht und wird gemeldet.
	 */
	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	public function test_zu_kurzer_schluessel_wird_ignoriert() {
		define( 'FFBOOKING_ENCRYPTION_KEY', 'kurz' );

		$this->assertSame( 'database', FFBooking_Secrets::key_source() );
		$this->assertTrue( FFBooking_Secrets::config_key_too_short() );
	}

	/**
	 * Konstanten fuer Client-Secret und Brevo-Schluessel ersetzen das Feld.
	 */
	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	public function test_konstanten_ersetzen_die_felder() {
		$gespeichert = FFBooking_Secrets::encrypt( 'xkeysib-datenbank-123' );
		$GLOBALS['ffbooking_test_options']['ffbooking_settings'] = array( 'brevo_api_key' => $gespeichert );

		define( 'FFBOOKING_BREVO_API_KEY', ' xkeysib-aus-wp-config-999 ' );
		define( 'FFBOOKING_GOOGLE_CLIENT_SECRET', 'GOCSPX-aus-wp-config' );

		$this->assertTrue( FFBooking_Secrets::from_config( 'brevo_api_key' ) );
		$this->assertSame( 'xkeysib-aus-wp-config-999', FFBooking_Secrets::setting( 'brevo_api_key' ) );
		$this->assertSame( 'GOCSPX-aus-wp-config', FFBooking_Secrets::setting( 'google_client_secret' ) );
		$this->assertTrue( FFBooking_Secrets::has( 'google_client_secret' ) );

		// Speichern laesst den Datenbankwert unberuehrt.
		$clean = array( 'brevo_api_key' => $gespeichert );
		$this->assertSame( $gespeichert, $this->admin( 'secret_from_input', array( 'brevo_api_key', 'neu-eingetippt', array( 'brevo_api_key_delete' => '1' ), $clean ) ) );
	}
}
