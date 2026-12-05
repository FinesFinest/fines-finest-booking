<?php
/**
 * Pruefrunde 1.9.0, Nachpruefung der Reparaturen (05.12.2026): F1 bis F7.
 */

use PHPUnit\Framework\TestCase;

class PruefrundeNachpruefungTest extends TestCase {

	private function rest() {
		return file_get_contents( ABSPATH . 'includes/class-ffb-rest.php' );
	}

	/**
	 * F1: Auch Adressen ohne "www." und ohne Protokoll gelten als Webadresse, normale Namen nicht.
	 */
	public function test_f1_namen_mit_nackter_adresse_fallen_auf() {
		$this->assertSame( 1, preg_match( "/preg_match\\( '([^']+)', \\\$name \\)/", $this->rest(), $m ), 'Das Muster steht in der Namenspruefung.' );
		$pattern = $m[1];

		foreach ( array( 'bit.ly', 'Paket: dhl-zustellung.info', 'beispiel.de Max', 'Jörg müller.de' ) as $bad ) {
			$this->assertSame( 1, preg_match( $pattern, $bad ), $bad );
		}
		foreach ( array( 'Dr. Max Müller', 'J. R. R. Tolkien', 'Anna-Lena O\'Brien', 'Müller, Anna', 'Max M.' ) as $good ) {
			$this->assertSame( 0, preg_match( $pattern, $good ), $good );
		}
		$this->assertStringContainsString( "false !== strpos( \$name, '/' )", $this->rest() );
	}

	/**
	 * F2: Keine Angabe aus der Anfrage laeuft mehr ueber einen blossen (string)-Cast.
	 */
	public function test_f2_kein_string_cast_auf_parameter() {
		$this->assertSame( 0, preg_match( '/\(string\) \$request->get_param\(/', $this->rest() ) );
	}

	/**
	 * F6 und F7: Die eigene Kopfzeile ist fuer fremde Herkunft erlaubt und trennt die Antworten in Caches.
	 */
	public function test_f6_f7_kopfzeile_erlaubt_und_vary() {
		$this->assertContains( 'X-FFB-Reschedule', FFBooking_Rest::allow_reschedule_header( array( 'Authorization' ) ) );
		$this->assertContains( 'Authorization', FFBooking_Rest::allow_reschedule_header( array( 'Authorization' ) ) );
		$this->assertStringContainsString( "add_filter( 'rest_allowed_cors_headers'", $this->rest() );
		$this->assertStringContainsString( "\$response->header( 'Vary', 'X-FFB-Reschedule' );", $this->rest() );
	}

	/**
	 * F5: Das Einplanen bei Brevo beansprucht mit den gelesenen Zeiten.
	 */
	public function test_f5_einplanen_vergleicht_zeiten() {
		$code = file_get_contents( ABSPATH . 'includes/class-ffb-brevo-mails.php' );
		$this->assertStringContainsString( 'FFBooking_Cron::set_state( $id, FFBooking_Cron::STATE_SCHEDULED, FFBooking_Cron::STATE_OPEN, $read )', $code );
		$this->assertStringNotContainsString( 'FFBooking_Cron::set_state( $id, FFBooking_Cron::STATE_SCHEDULED, FFBooking_Cron::STATE_OPEN )', $code );
	}

	/**
	 * F3 und F4: Die Deinstallation laedt keine Klasse doppelt und wartet nicht unbegrenzt auf Brevo und Google.
	 */
	public function test_f3_f4_deinstallation_ohne_doppeltes_laden_und_mit_zeitbudget() {
		$code = file_get_contents( ABSPATH . 'uninstall.php' );
		$this->assertSame( 1, preg_match( "/if \\( ! class_exists\\( 'FFBooking_Brevo_Mails' \\) \\) \\{\\s+require_once __DIR__ \\. '\\/includes\\/class-ffb-brevo-mails\\.php';/", $code ) );
		$this->assertStringContainsString( "add_filter( 'pre_http_request', \$ffbooking_budget, 5 );", $code );
		$this->assertStringContainsString( "remove_filter( 'pre_http_request', \$ffbooking_budget, 5 );", $code );
		$this->assertStringContainsString( 'min( 3, (float) $args[\'timeout\'] )', $code );
	}
}
