<?php
/**
 * Tests fuer die Meldung einer gestoerten Google-Verbindung (BP-20).
 *
 * Geprueft werden die Entscheidungen ohne Netz und ohne Mailversand: Art des Fehlers,
 * Stand des Vorfalls, faellige Mail, Sichtbarkeit und die Sperre gegen doppelten Versand.
 *
 * @package FinesFinestBooking
 */

use PHPUnit\Framework\TestCase;

class GoogleAlertTest extends TestCase {

	const T0 = 1795000000;

	protected function setUp(): void {
		$GLOBALS['ffbooking_test_options'] = array();
		$GLOBALS['ffbooking_test_race']    = array();
		unset( $GLOBALS['ffbooking_test_mail'] );
	}

	/**
	 * So meldete Google den Ausfall auf fines-finest.com ab dem 15.11.2026.
	 */
	public function test_abgelaufenes_token_ist_dauerhaft() {
		$info = array(
			'status'  => 400,
			'oauth'   => 'invalid_grant',
			'reason'  => '',
			'message' => 'Token has been expired or revoked.',
		);

		$this->assertSame( 'expired', FFBooking_Google_Alert::classify( $info ) );
		$this->assertTrue( FFBooking_Google_Alert::is_permanent( 'expired' ) );
	}

	public function test_geloeschter_client_ist_dauerhaft() {
		$this->assertSame( 'client', FFBooking_Google_Alert::classify( array( 'status' => 401, 'oauth' => 'invalid_client' ) ) );
	}

	public function test_5xx_429_und_netzfehler_sind_voruebergehend() {
		$this->assertSame( 'outage', FFBooking_Google_Alert::classify( array( 'status' => 500 ) ) );
		$this->assertSame( 'outage', FFBooking_Google_Alert::classify( array( 'status' => 503 ) ) );
		$this->assertSame( 'outage', FFBooking_Google_Alert::classify( array( 'status' => 429 ) ) );
		$this->assertSame( 'outage', FFBooking_Google_Alert::classify( null ) );
		$this->assertFalse( FFBooking_Google_Alert::is_permanent( 'outage' ) );
	}

	public function test_andere_fehler_sind_kein_vorfall() {
		$this->assertSame( '', FFBooking_Google_Alert::classify( array( 'status' => 400, 'message' => 'Bad Request' ) ) );
		$this->assertSame( '', FFBooking_Google_Alert::classify( array( 'status' => 404, 'reason' => 'notFound' ) ) );
		$this->assertSame( '', FFBooking_Google_Alert::classify( array() ) );
	}

	public function test_erster_fehler_legt_vorfall_an() {
		$state = FFBooking_Google_Alert::next_state( null, 'expired', 'Token has been expired or revoked.', self::T0 );

		$this->assertSame( 'expired', $state['kind'] );
		$this->assertSame( self::T0, $state['since'] );
		$this->assertSame( 1, $state['count'] );
		$this->assertSame( 0, $state['mailed'] );
	}

	public function test_weitere_fehler_behalten_den_beginn() {
		$state = FFBooking_Google_Alert::next_state( null, 'expired', 'x', self::T0 );
		$state = FFBooking_Google_Alert::next_state( $state, 'expired', 'x', self::T0 + DAY_IN_SECONDS );

		$this->assertSame( self::T0, $state['since'] );
		$this->assertSame( self::T0 + DAY_IN_SECONDS, $state['last'] );
		$this->assertSame( 2, $state['count'] );
	}

	public function test_dauerhafter_fehler_verdraengt_ausfall() {
		$state = FFBooking_Google_Alert::next_state( null, 'outage', '503', self::T0 );
		$state = FFBooking_Google_Alert::next_state( $state, 'expired', 'x', self::T0 + 60 );

		$this->assertSame( 'expired', $state['kind'] );
		$this->assertSame( self::T0 + 60, $state['since'] );
	}

	public function test_ausfall_aendert_dauerhaften_vorfall_nicht() {
		$state = FFBooking_Google_Alert::next_state( null, 'expired', 'Token has been expired or revoked.', self::T0 );
		$state = FFBooking_Google_Alert::next_state( $state, 'outage', '503', self::T0 + 60 );

		$this->assertSame( 'expired', $state['kind'] );
		$this->assertSame( 'Token has been expired or revoked.', $state['detail'] );
		$this->assertSame( self::T0, $state['since'] );
	}

	public function test_alter_ausfall_ohne_mail_wird_neu_gezaehlt() {
		$state = FFBooking_Google_Alert::next_state( null, 'outage', '503', self::T0 );
		$state = FFBooking_Google_Alert::next_state( $state, 'outage', '503', self::T0 + FFBooking_Google_Alert::OUTAGE_STALE + 1 );

		$this->assertSame( self::T0 + FFBooking_Google_Alert::OUTAGE_STALE + 1, $state['since'] );
		$this->assertSame( 1, $state['count'] );
	}

	public function test_dauerhaft_mail_sofort() {
		$state = FFBooking_Google_Alert::next_state( null, 'expired', 'x', self::T0 );

		$this->assertSame( 'first', FFBooking_Google_Alert::due_mail( $state, self::T0 ) );
	}

	public function test_nach_der_mail_keine_zweite() {
		$state           = FFBooking_Google_Alert::next_state( null, 'expired', 'x', self::T0 );
		$state['mailed'] = self::T0;

		$this->assertSame( '', FFBooking_Google_Alert::due_mail( $state, self::T0 + 60 ) );
		$this->assertSame( '', FFBooking_Google_Alert::due_mail( $state, self::T0 + 2 * DAY_IN_SECONDS ) );
	}

	public function test_eine_erinnerung_nach_drei_tagen() {
		$state           = FFBooking_Google_Alert::next_state( null, 'expired', 'x', self::T0 );
		$state['mailed'] = self::T0;

		$this->assertSame( 'reminder', FFBooking_Google_Alert::due_mail( $state, self::T0 + 3 * DAY_IN_SECONDS ) );

		$state['reminded'] = self::T0 + 3 * DAY_IN_SECONDS;
		$this->assertSame( '', FFBooking_Google_Alert::due_mail( $state, self::T0 + 30 * DAY_IN_SECONDS ) );
	}

	public function test_erinnerung_abschaltbar() {
		$state           = FFBooking_Google_Alert::next_state( null, 'expired', 'x', self::T0 );
		$state['mailed'] = self::T0;

		$this->assertSame( '', FFBooking_Google_Alert::due_mail( $state, self::T0 + 30 * DAY_IN_SECONDS, 0 ) );
	}

	public function test_ausfall_mail_erst_nach_schonfrist() {
		$grace = FFBooking_Google_Alert::OUTAGE_GRACE;
		$state = FFBooking_Google_Alert::next_state( null, 'outage', '503', self::T0 );

		$this->assertSame( '', FFBooking_Google_Alert::due_mail( $state, self::T0 ) );
		$this->assertFalse( FFBooking_Google_Alert::is_visible( $state, self::T0 + $grace - 1 ) );

		// Die stuendliche Pruefung scheitert weiter, der Ausfall laeuft durch.
		for ( $t = self::T0 + HOUR_IN_SECONDS; $t < self::T0 + $grace; $t += HOUR_IN_SECONDS ) {
			$state = FFBooking_Google_Alert::next_state( $state, 'outage', '503', $t );
		}
		$this->assertSame( self::T0, $state['since'] );
		$this->assertSame( 'first', FFBooking_Google_Alert::due_mail( $state, self::T0 + $grace ) );
		$this->assertTrue( FFBooking_Google_Alert::is_visible( $state, self::T0 + $grace ) );
	}

	public function test_vorbeier_ausfall_loest_nichts_aus() {
		$state = FFBooking_Google_Alert::next_state( null, 'outage', '503', self::T0 );

		// Letzter Fehler liegt laenger zurueck als OUTAGE_STALE: Der Ausfall ist vermutlich vorbei.
		$spaeter = self::T0 + FFBooking_Google_Alert::OUTAGE_GRACE + FFBooking_Google_Alert::OUTAGE_STALE + 1;
		$this->assertSame( '', FFBooking_Google_Alert::due_mail( $state, $spaeter ) );
		$this->assertFalse( FFBooking_Google_Alert::is_visible( $state, $spaeter ) );
	}

	public function test_ausfall_bekommt_keine_erinnerung() {
		$state           = FFBooking_Google_Alert::next_state( null, 'outage', '503', self::T0 );
		$state['mailed'] = self::T0;

		$this->assertSame( '', FFBooking_Google_Alert::due_mail( $state, self::T0 + 30 * DAY_IN_SECONDS ) );
	}

	public function test_dauerhaft_sofort_sichtbar() {
		$state = FFBooking_Google_Alert::next_state( null, 'client', 'x', self::T0 );

		$this->assertTrue( FFBooking_Google_Alert::is_visible( $state, self::T0 ) );
		$this->assertFalse( FFBooking_Google_Alert::is_visible( null, self::T0 ) );
	}

	/**
	 * Haelt ein gleichzeitiger Aufruf die Sperre, verschickt dieser Aufruf nichts.
	 */
	public function test_sperre_verhindert_doppelte_mail() {
		$GLOBALS['ffbooking_test_race'][ FFBooking_Google_Alert::LOCK_OPTION ] = time();

		$fehler = new WP_Error(
			'ffbooking_google_http_400',
			'Google API (400): Token has been expired or revoked.',
			array(
				'status'  => 400,
				'oauth'   => 'invalid_grant',
				'reason'  => '',
				'message' => 'Token has been expired or revoked.',
			)
		);
		FFBooking_Google_Alert::record_error( $fehler );

		$state = FFBooking_Google_Alert::state();
		$this->assertSame( 'expired', $state['kind'] );
		$this->assertSame( 0, $state['mailed'] );
		$this->assertArrayNotHasKey( 'ffbooking_test_mail', $GLOBALS );
	}

	public function test_eigene_fehler_ohne_google_sind_kein_vorfall() {
		FFBooking_Google_Alert::record_error( new WP_Error( 'ffbooking_not_connected', 'Google Calendar is not connected.' ) );

		$this->assertNull( FFBooking_Google_Alert::state() );
	}

	public function test_erfolg_ohne_mail_beendet_still() {
		update_option(
			FFBooking_Google_Alert::OPTION,
			FFBooking_Google_Alert::next_state( null, 'outage', '503', self::T0 )
		);

		FFBooking_Google_Alert::record_success();

		$this->assertNull( FFBooking_Google_Alert::state() );
		$this->assertArrayNotHasKey( 'ffbooking_test_mail', $GLOBALS );
	}
}
