<?php
/**
 * Tests fuer die Einrichtung per Link: Hash, Ablauf, Einmaligkeit, Widerruf, Sperren, Token und
 * was die Einladungsseite schreiben darf.
 *
 * @package FinesFinestBooking
 */

use PHPUnit\Framework\TestCase;

class InvitesTest extends TestCase {

	const NOW = 1800000000;

	protected function setUp(): void {
		$GLOBALS['ffbooking_test_options']    = array( 'ffbooking_secret' => str_repeat( 'b', 64 ) );
		$GLOBALS['ffbooking_test_race']       = array();
		$GLOBALS['ffbooking_test_transients'] = array();
		$GLOBALS['ffbooking_test_users']      = array();
		unset( $GLOBALS['ffbooking_test_env'], $GLOBALS['ffbooking_test_home'] );
	}

	protected function tearDown(): void {
		unset( $GLOBALS['ffbooking_test_env'], $GLOBALS['ffbooking_test_home'] );
	}

	/**
	 * Gespeicherter Datensatz einer Art.
	 *
	 * @param string $kind Art.
	 * @return array|null
	 */
	protected function rec( $kind ) {
		return FFBooking_Invites::record( $kind );
	}

	public function test_create_stores_only_hash_not_key() {
		$key = FFBooking_Invites::create( 'brevo', 7, 1, self::NOW );

		$this->assertTrue( FFBooking_Invites::is_key_format( $key ) );
		$gespeichert = serialize( $GLOBALS['ffbooking_test_options']['ffbooking_invites'] );
		$this->assertStringNotContainsString( $key, $gespeichert );
		$this->assertSame( FFBooking_Invites::hash_key( $key ), $this->rec( 'brevo' )['hash'] );
	}

	public function test_hash_depends_on_plugin_secret() {
		$hash1 = FFBooking_Invites::hash_key( str_repeat( 'a', 64 ) );
		$GLOBALS['ffbooking_test_options']['ffbooking_secret'] = str_repeat( 'c', 64 );
		$hash2 = FFBooking_Invites::hash_key( str_repeat( 'a', 64 ) );

		$this->assertNotSame( $hash1, $hash2 );
		$this->assertSame( 64, strlen( $hash1 ) );
	}

	public function test_keys_are_random() {
		$a = FFBooking_Invites::create( 'google', 7, 1, self::NOW );
		$b = FFBooking_Invites::create( 'brevo', 7, 1, self::NOW );

		$this->assertNotSame( $a, $b );
	}

	public function test_find_rejects_wrong_format_and_unknown_key() {
		FFBooking_Invites::create( 'google', 7, 1, self::NOW );

		$this->assertNull( FFBooking_Invites::find( 'abc', self::NOW ) );
		$this->assertNull( FFBooking_Invites::find( str_repeat( 'A', 64 ), self::NOW ) );
		$this->assertNull( FFBooking_Invites::find( array( 'x' ), self::NOW ) );
		$this->assertNull( FFBooking_Invites::find( str_repeat( 'f', 64 ), self::NOW ) );
	}

	public function test_find_returns_kind_for_valid_key() {
		$key   = FFBooking_Invites::create( 'allday', 14, 1, self::NOW );
		$found = FFBooking_Invites::find( $key, self::NOW );

		$this->assertSame( 'allday', $found['kind'] );
		$this->assertSame( 'active', $found['view'] );
	}

	public function test_default_and_allowed_days() {
		$this->assertSame( 7, FFBooking_Invites::default_days( 'google' ) );
		$this->assertSame( 7, FFBooking_Invites::default_days( 'brevo' ) );
		$this->assertSame( 14, FFBooking_Invites::default_days( 'allday' ) );

		FFBooking_Invites::create( 'brevo', 99, 1, self::NOW );
		$this->assertSame( self::NOW + 7 * DAY_IN_SECONDS, $this->rec( 'brevo' )['expires'] );

		FFBooking_Invites::create( 'google', 1, 1, self::NOW );
		$this->assertSame( self::NOW + DAY_IN_SECONDS, $this->rec( 'google' )['expires'] );

		FFBooking_Invites::create( 'google', 14, 1, self::NOW );
		$this->assertSame( self::NOW + 7 * DAY_IN_SECONDS, $this->rec( 'google' )['expires'], '14 Tage gibt es nur fuer ganztaegige Eintraege.' );
	}

	public function test_status_runs_from_sent_to_expired() {
		FFBooking_Invites::create( 'brevo', 3, 1, self::NOW );
		$rec = $this->rec( 'brevo' );

		$this->assertSame( 'sent', FFBooking_Invites::status( $rec, self::NOW ) );
		$rec['opened'] = self::NOW + 10;
		$this->assertSame( 'opened', FFBooking_Invites::status( $rec, self::NOW + 20 ) );
		$this->assertSame( 'opened', FFBooking_Invites::status( $rec, self::NOW + 3 * DAY_IN_SECONDS - 1 ) );
		$this->assertSame( 'expired', FFBooking_Invites::status( $rec, self::NOW + 3 * DAY_IN_SECONDS ) );
		$this->assertFalse( FFBooking_Invites::usable( 'expired' ) );
		$this->assertTrue( FFBooking_Invites::usable( 'opened' ) );
	}

	public function test_status_none_without_record() {
		$this->assertSame( 'none', FFBooking_Invites::status( null, self::NOW ) );
	}

	public function test_task_done_elsewhere_makes_link_obsolete() {
		FFBooking_Invites::create( 'google', 7, 1, self::NOW );

		$this->assertSame( 'obsolete', FFBooking_Invites::status( $this->rec( 'google' ), self::NOW, true ) );
		$this->assertFalse( FFBooking_Invites::usable( 'obsolete' ) );
	}

	public function test_complete_uses_up_link_once() {
		$key = FFBooking_Invites::create( 'brevo', 7, 1, self::NOW );
		FFBooking_Invites::complete( 'brevo', array( 'key_end' => 'ab12' ), self::NOW + 100 );

		$rec = $this->rec( 'brevo' );
		$this->assertSame( '', $rec['hash'] );
		$this->assertSame( 'done', FFBooking_Invites::status( $rec, self::NOW + 200 ) );
		$this->assertSame( 'ab12', $rec['result']['key_end'] );

		// Kurz danach zeigt der Link nur noch die Fertig-Ansicht.
		$found = FFBooking_Invites::find( $key, self::NOW + 200 );
		$this->assertSame( 'done', $found['view'] );

		// Nach Ablauf der Fertig-Ansicht ist er unbekannt.
		$this->assertNull( FFBooking_Invites::find( $key, self::NOW + 100 + FFBooking_Invites::DONE_VIEW + 1 ) );
	}

	public function test_new_link_replaces_old_one() {
		$alt = FFBooking_Invites::create( 'google', 7, 1, self::NOW );
		$neu = FFBooking_Invites::create( 'google', 7, 1, self::NOW + 10 );

		$this->assertNull( FFBooking_Invites::find( $alt, self::NOW + 20 ) );
		$this->assertSame( 'google', FFBooking_Invites::find( $neu, self::NOW + 20 )['kind'] );
	}

	public function test_revoke_invalidates_link() {
		$key = FFBooking_Invites::create( 'allday', 14, 1, self::NOW );
		FFBooking_Invites::revoke( 'allday' );

		$this->assertNull( FFBooking_Invites::find( $key, self::NOW ) );
		$this->assertSame( 'revoked', FFBooking_Invites::status( $this->rec( 'allday' ), self::NOW ) );
	}

	public function test_revoke_keeps_done_link_done() {
		FFBooking_Invites::create( 'brevo', 7, 1, self::NOW );
		FFBooking_Invites::complete( 'brevo', array(), self::NOW );
		FFBooking_Invites::revoke( 'brevo' );

		$this->assertSame( 'done', FFBooking_Invites::status( $this->rec( 'brevo' ), self::NOW ) );
	}

	public function test_switching_mode_to_self_revokes_open_link() {
		FFBooking_Invites::set_modes(
			array(
				'google' => 'link',
				'brevo'  => 'link',
			)
		);
		$key = FFBooking_Invites::create( 'brevo', 7, 1, self::NOW );
		FFBooking_Invites::set_modes( array( 'brevo' => 'self' ) );

		$data = FFBooking_Invites::data();
		$this->assertSame( 'self', $data['mode']['brevo'] );
		$this->assertSame( 'link', $data['mode']['google'] );
		$this->assertNull( FFBooking_Invites::find( $key, self::NOW ) );
	}

	public function test_mode_accepts_only_self_or_link() {
		FFBooking_Invites::set_modes( array( 'allday' => 'irgendwas' ) );

		$this->assertSame( 'self', FFBooking_Invites::data()['mode']['allday'] );
	}

	public function test_ip_lock_after_ten_failures() {
		for ( $i = 1; $i < FFBooking_Invites::IP_LIMIT; $i++ ) {
			FFBooking_Invites::count_ip_failure( '203.0.113.5' );
		}
		$this->assertFalse( FFBooking_Invites::ip_locked( '203.0.113.5' ) );

		FFBooking_Invites::count_ip_failure( '203.0.113.5' );
		$this->assertTrue( FFBooking_Invites::ip_locked( '203.0.113.5' ) );
		$this->assertFalse( FFBooking_Invites::ip_locked( '203.0.113.6' ), 'Andere IP bleibt frei.' );
	}

	public function test_ip_key_does_not_contain_ip() {
		$key = FFBooking_Invites::ip_key( '203.0.113.5' );

		$this->assertStringStartsWith( 'ffbooking_rl_invite_', $key );
		$this->assertStringNotContainsString( '203.0.113.5', $key );
		$this->assertLessThanOrEqual( 172, strlen( '_transient_timeout_' . $key ) );
	}

	public function test_brevo_lock_after_five_rejected_keys() {
		$key = FFBooking_Invites::create( 'brevo', 7, 1, self::NOW );

		for ( $i = 1; $i < FFBooking_Invites::BREVO_LIMIT; $i++ ) {
			$this->assertFalse( FFBooking_Invites::count_brevo_failure() );
		}
		$this->assertTrue( FFBooking_Invites::count_brevo_failure() );

		$this->assertSame( 'locked', FFBooking_Invites::status( $this->rec( 'brevo' ), self::NOW ) );
		$this->assertFalse( FFBooking_Invites::usable( 'locked' ) );
		// Der Link wird noch erkannt, damit die Seite "gesperrt" zeigen kann.
		$this->assertSame( 'brevo', FFBooking_Invites::find( $key, self::NOW )['kind'] );
	}

	public function test_form_token_valid_for_two_hours_and_bound_to_link() {
		$hash  = str_repeat( '1', 64 );
		$token = FFBooking_Invites::form_token( $hash, self::NOW );

		$this->assertTrue( FFBooking_Invites::check_token( $hash, self::NOW, $token, self::NOW + 60 ) );
		$this->assertTrue( FFBooking_Invites::check_token( $hash, self::NOW, $token, self::NOW + FFBooking_Invites::TOKEN_TTL ) );
		$this->assertFalse( FFBooking_Invites::check_token( $hash, self::NOW, $token, self::NOW + FFBooking_Invites::TOKEN_TTL + 1 ) );
		$this->assertFalse( FFBooking_Invites::check_token( str_repeat( '2', 64 ), self::NOW, $token, self::NOW ), 'Token eines anderen Links.' );
		$this->assertFalse( FFBooking_Invites::check_token( $hash, self::NOW + 5, $token, self::NOW + 10 ), 'Zeitpunkt veraendert.' );
		$this->assertFalse( FFBooking_Invites::check_token( $hash, self::NOW, '', self::NOW ) );
		$this->assertFalse( FFBooking_Invites::check_token( $hash, self::NOW, array( $token ), self::NOW ) );
		$this->assertFalse( FFBooking_Invites::check_token( '', self::NOW, $token, self::NOW ) );
		$this->assertFalse( FFBooking_Invites::check_token( $hash, self::NOW + 600, FFBooking_Invites::form_token( $hash, self::NOW + 600 ), self::NOW ), 'Aus der Zukunft.' );
	}

	public function test_oauth_state_valid_once() {
		FFBooking_Invites::create( 'google', 7, 1, self::NOW );
		$state = FFBooking_Invites::oauth_state( self::NOW );

		$this->assertSame( 32, strlen( $state ) );
		$this->assertSame( $state, FFBooking_Invites::oauth_state( self::NOW + 60 ), 'Ein gueltiger State wird weiterverwendet.' );
		$this->assertFalse( FFBooking_Invites::check_oauth_state( 'falsch', self::NOW ) );
		$this->assertTrue( FFBooking_Invites::check_oauth_state( $state, self::NOW + 60 ) );
		$this->assertFalse( FFBooking_Invites::check_oauth_state( $state, self::NOW + 61 ), 'Zweites Mal.' );
	}

	public function test_oauth_state_expires() {
		FFBooking_Invites::create( 'google', 7, 1, self::NOW );
		$state = FFBooking_Invites::oauth_state( self::NOW );

		$this->assertFalse( FFBooking_Invites::check_oauth_state( $state, self::NOW + FFBooking_Invites::STATE_TTL + 1 ) );
	}

	public function test_oauth_state_without_google_link() {
		$this->assertSame( '', FFBooking_Invites::oauth_state( self::NOW ) );
		$this->assertFalse( FFBooking_Invites::check_oauth_state( '', self::NOW ) );
	}

	public function test_write_settings_only_whitelist() {
		$GLOBALS['ffbooking_test_options']['ffbooking_settings'] = array( 'admin_email' => 'alt@example.com' );

		$this->assertInstanceOf( 'WP_Error', FFBooking_Invites::write_settings( 'brevo', array( 'notify_email' => 'x@example.com' ) ) );
		$this->assertInstanceOf( 'WP_Error', FFBooking_Invites::write_settings( 'brevo', array( 'google_client_id' => 'x' ) ) );
		$this->assertInstanceOf( 'WP_Error', FFBooking_Invites::write_settings( 'google', array( 'google_client_id' => 'x', 'delete_on_uninstall' => 1 ) ) );
		$this->assertInstanceOf( 'WP_Error', FFBooking_Invites::write_settings( 'admin', array( 'google_client_id' => 'x' ) ) );
		$this->assertInstanceOf( 'WP_Error', FFBooking_Invites::write_settings( 'allday', array() ) );

		// Nichts davon wurde geschrieben, auch nicht teilweise.
		$this->assertSame( array( 'admin_email' => 'alt@example.com' ), $GLOBALS['ffbooking_test_options']['ffbooking_settings'] );
	}

	public function test_write_settings_allday_flags() {
		$this->assertTrue( FFBooking_Invites::write_settings( 'allday', array( 'allday_recurring_block' => 'ja', 'allday_single_block' => '' ) ) );

		$settings = $GLOBALS['ffbooking_test_options']['ffbooking_settings'];
		$this->assertSame( 1, $settings['allday_recurring_block'] );
		$this->assertSame( 0, $settings['allday_single_block'] );
	}

	public function test_write_settings_encrypts_secrets() {
		if ( ! FFBooking_Secrets::available() ) {
			$this->markTestSkipped( 'Weder die Erweiterung sodium noch sodium_compat ist geladen (FFBOOKING_SODIUM_COMPAT).' );
		}

		$this->assertTrue( FFBooking_Invites::write_settings( 'brevo', array( 'brevo_api_key' => 'xkeysib-geheim-1234' ) ) );
		$gespeichert = $GLOBALS['ffbooking_test_options']['ffbooking_settings']['brevo_api_key'];

		$this->assertStringNotContainsString( 'geheim', $gespeichert );
		$this->assertSame( 'xkeysib-geheim-1234', FFBooking_Secrets::setting( 'brevo_api_key' ) );
		$this->assertTrue( FFBooking_Invites::task_done( 'brevo' ) );

		$this->assertTrue( FFBooking_Invites::write_settings( 'google', array( 'google_client_id' => 'id.apps.googleusercontent.com', 'google_client_secret' => 'GOCSPX-geheim' ) ) );
		$settings = $GLOBALS['ffbooking_test_options']['ffbooking_settings'];
		$this->assertSame( 'id.apps.googleusercontent.com', $settings['google_client_id'] );
		$this->assertStringNotContainsString( 'geheim', $settings['google_client_secret'] );
	}

	public function test_allday_task_never_done_elsewhere() {
		$this->assertFalse( FFBooking_Invites::task_done( 'allday' ) );
	}

	public function test_message_clipped_to_thousand_characters() {
		FFBooking_Invites::save_note( 'brevo', str_repeat( 'ä', 1200 ) );

		$this->assertSame( 1000, mb_strlen( FFBooking_Invites::note( 'brevo' ) ) );
		$this->assertSame( '', FFBooking_Invites::note( 'google' ) );
	}

	public function test_note_only_for_known_kinds() {
		FFBooking_Invites::save_note( 'anything', 'Hallo' );

		$this->assertArrayNotHasKey( 'anything', FFBooking_Invites::data()['notes'] );
	}

	public function test_designer_falls_back_to_admin_email() {
		$GLOBALS['ffbooking_test_options']['admin_email'] = 'admin@example.com';
		$this->assertSame( 'admin@example.com', FFBooking_Invites::designer( array( 'created_by' => 7 ) )['email'] );

		$GLOBALS['ffbooking_test_users'][7] = (object) array(
			'user_email'   => 'web@example.com',
			'display_name' => 'Web',
		);
		$this->assertSame( 'web@example.com', FFBooking_Invites::designer( array( 'created_by' => 7 ) )['email'] );
	}

	public function test_https_required_except_local() {
		$this->assertTrue( FFBooking_Invites::https_ok(), 'https reicht.' );
		$GLOBALS['ffbooking_test_home'] = 'http://example.com';
		$this->assertFalse( FFBooking_Invites::https_ok(), 'http in production.' );
		$GLOBALS['ffbooking_test_env'] = 'local';
		$this->assertTrue( FFBooking_Invites::https_ok() );
	}

	public function test_setup_urls() {
		$this->assertStringContainsString( 'ffbooking_setup=google', FFBooking_Invites::google_redirect_uri() );
		$this->assertStringContainsString( 'ffbooking_setup=1', FFBooking_Invites::page_url() );
		$this->assertStringContainsString( 'ffbooking_setup=' . str_repeat( 'a', 64 ), FFBooking_Invites::setup_url( str_repeat( 'a', 64 ) ) );
	}

	public function test_cleanup_clears_expired_hash_and_old_records() {
		FFBooking_Invites::create( 'google', 1, 1, self::NOW );
		FFBooking_Invites::oauth_state( self::NOW );
		FFBooking_Invites::create( 'brevo', 7, 1, self::NOW );

		FFBooking_Invites::cleanup( self::NOW + 2 * DAY_IN_SECONDS );
		$this->assertSame( '', $this->rec( 'google' )['hash'] );
		$this->assertSame( '', $this->rec( 'google' )['oauth_state'] );
		$this->assertNotSame( '', $this->rec( 'brevo' )['hash'], 'Noch gueltiger Link bleibt.' );

		FFBooking_Invites::cleanup( self::NOW + DAY_IN_SECONDS + FFBooking_Invites::KEEP_STATUS + 1 );
		$this->assertNull( $this->rec( 'google' ), 'Alter Datensatz ist weg.' );
		$this->assertNotNull( $this->rec( 'brevo' ) );
	}

	public function test_cleanup_ends_done_view() {
		$key = FFBooking_Invites::create( 'brevo', 7, 1, self::NOW );
		FFBooking_Invites::complete( 'brevo', array(), self::NOW );
		FFBooking_Invites::cleanup( self::NOW + FFBooking_Invites::DONE_VIEW );

		$this->assertSame( '', $this->rec( 'brevo' )['done_hash'] );
		$this->assertNull( FFBooking_Invites::find( $key, self::NOW ) );
	}

	public function test_flash_shown_once() {
		FFBooking_Invites::create( 'brevo', 7, 1, self::NOW );
		FFBooking_Invites::flash( 'brevo', 'error', 'Falsch' );

		$this->assertSame( 'Falsch', FFBooking_Invites::take_flash( 'brevo' )['text'] );
		$this->assertSame( array(), FFBooking_Invites::take_flash( 'brevo' ) );
	}

	/**
	 * Antworten von Brevo auf die Schluesselpruefung.
	 *
	 * @return array
	 */
	public static function brevo_responses() {
		return array(
			'ok'                => array( 200, '{"email":"a@b.de"}', 'ok' ),
			'falscher Schluessel' => array( 401, '{"code":"unauthorized","message":"Key not found"}', 'rejected' ),
			'IP gesperrt'       => array( 401, '{"code":"unauthorized","message":"We have detected you are using an unrecognised IP address 203.0.113.5. If you performed this action make sure to add the new IP address in this link: https://app.brevo.com/security/authorised_ips"}', 'ip' ),
			'IP 403'            => array( 403, '{"message":"IP address not authorized_ips"}', 'ip' ),
			'Serverfehler'      => array( 500, 'oops', 'error' ),
			'Rate Limit'        => array( 429, '{"message":"Too many requests"}', 'error' ),
		);
	}

	/**
	 * @dataProvider brevo_responses
	 */
	#[\PHPUnit\Framework\Attributes\DataProvider( 'brevo_responses' )]
	public function test_brevo_interpret_key_response( $status, $body, $expected ) {
		$this->assertSame( $expected, FFBooking_Brevo::interpret_key_response( $status, $body ) );
	}
}
