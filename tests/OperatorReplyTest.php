<?php
/**
 * Tests fuer die Meldungen an die Betreiber*in mit eigener Absenderadresse (BP-90): Antwortadresse,
 * Knopf "Antworten", Ersatzweg und Testmail.
 *
 * @package FinesFinestBooking
 */

use PHPUnit\Framework\TestCase;

require_once ABSPATH . 'includes/class-ffb-admin.php';

class OperatorReplyTest extends TestCase {

	const KEYS = array( 'operator_new', 'operator_rescheduled', 'operator_cancellation' );

	protected function setUp(): void {
		$GLOBALS['ffbooking_test_options']    = array( 'admin_email' => 'fine@example.com' );
		$GLOBALS['ffbooking_test_transients'] = array();
		$GLOBALS['ffbooking_test_settings']   = array( 'from_email' => 'termine@example.com', 'from_name' => 'Studio' );
		$GLOBALS['ffbooking_test_filters']    = array();
		$GLOBALS['ffbooking_test_mails']      = array();
		$this->reset_mail_globals();
	}

	protected function tearDown(): void {
		$this->reset_mail_globals();
		unset( $GLOBALS['ffbooking_test_settings'], $_GET['ffbooking_notice'] );
		$GLOBALS['ffbooking_test_transients'] = array();
		$GLOBALS['ffbooking_test_mails']      = array();
	}

	private function reset_mail_globals() {
		unset(
			$GLOBALS['ffbooking_test_mail_fail'],
			$GLOBALS['ffbooking_test_mail_fail_from'],
			$GLOBALS['ffbooking_test_mail_rejected'],
			$GLOBALS['ffbooking_test_mail_error'],
			$GLOBALS['ffbooking_test_real_esc_url']
		);
	}

	private function own_address() {
		$GLOBALS['ffbooking_test_settings']['notify_from_email'] = 'meldung@example.com';
	}

	private function render( $key, $booking = array() ) {
		return FFBooking_Mailer::render( $key, array_merge( PlaceholdersTest::booking(), $booking ), array( 'event' => PlaceholdersTest::event() ) );
	}

	/**
	 * Alle mailto-Ziele im HTML.
	 */
	private function mailtos( $html ) {
		preg_match_all( '/href="(mailto:[^"]*)"/', $html, $found );
		return array_map( 'html_entity_decode', $found[1] );
	}

	private function reply_links( $html ) {
		return array_values( preg_grep( '/\?subject=/', $this->mailtos( $html ) ) );
	}

	public function test_knopf_und_hinweis_in_allen_drei_meldungen() {
		$this->own_address();

		foreach ( self::KEYS as $key ) {
			$mail  = $this->render( $key );
			$links = $this->reply_links( $mail['html'] );
			$this->assertCount( 1, $links, $key );
			$this->assertStringStartsWith( 'mailto:sophie@example.com?subject=Appointment%3A%20', $links[0], $key );
			$this->assertStringContainsString( '>Reply</a>', $mail['html'], $key );
			$this->assertStringContainsString( 'your answer goes to meldung@example.com.', $mail['html'], $key );
			// Die Textfassung zeigt nur die Adresse, ohne kodierten Betreff.
			$this->assertStringContainsString( 'Reply (sophie@example.com)', $mail['text'], $key );
			$this->assertStringNotContainsString( 'subject=', $mail['text'], $key );
		}
	}

	public function test_ohne_eigene_adresse_kein_knopf_und_antwortadresse_wie_bisher() {
		foreach ( self::KEYS as $key ) {
			$mail = $this->render( $key );
			$this->assertContains( 'Reply-To: Sophie Beispiel <sophie@example.com>', $mail['headers'], $key );
			$this->assertSame( array(), $this->reply_links( $mail['html'] ), $key );
			$this->assertSame( array(), $mail['fallback'], $key );
		}
	}

	/**
	 * A1: "Neue Anfrage" traegt den Link zur Entscheidung. Eine Antwort mit Zitat darf nie an die Person gehen.
	 */
	public function test_neue_anfrage_nie_mit_antwortadresse_der_person() {
		$booking = array( 'status' => 'pending', 'operator_token' => str_repeat( 'b', 48 ), 'hold_until' => '2026-03-02 09:00:00' );

		foreach ( array( 'termine@example.com', 'meldung@example.com' ) as $sender ) {
			if ( 'meldung@example.com' === $sender ) {
				$this->own_address();
			}
			$mail = $this->render( 'operator_request', $booking );
			$this->assertStringContainsString( str_repeat( 'b', 48 ), $mail['html'] );
			$this->assertSame( array(), preg_grep( '/^Reply-To:/i', $mail['headers'] ), $sender );
			$this->assertStringNotContainsString( 'sophie@', implode( "\n", $mail['headers'] ), $sender );
			$this->assertCount( 1, $this->reply_links( $mail['html'] ), $sender );
			$this->assertStringContainsString( 'to the person who sent the request.', $mail['html'] );
			$this->assertStringContainsString( 'your answer goes to ' . $sender . '.', $mail['html'] );
			$this->assertStringContainsString( 'This link is only for you.', $mail['html'] );
		}

		// Ersatzweg: weiter ohne Antwortadresse, der Hinweis nennt den Absender, der dann gilt.
		$this->assertSame( array(), preg_grep( '/^Reply-To:/i', $mail['fallback']['headers'] ) );
		$this->assertStringContainsString( 'your answer goes to termine@example.com.', $mail['fallback']['html'] );
		$this->assertStringNotContainsString( 'meldung@example.com', $mail['fallback']['html'] );
	}

	public function test_zurueckgezogen_spricht_von_der_anfrage() {
		$this->own_address();
		$this->assertStringContainsString( 'to the person who sent the request.', $this->render( 'operator_withdrawn' )['html'] );
		$this->assertStringContainsString( 'to the person who booked.', $this->render( 'operator_new' )['html'] );
	}

	public function test_mails_an_kundin_ohne_knopf() {
		$this->own_address();

		foreach ( array( 'confirmation', 'rescheduled', 'reminder', 'cancellation' ) as $key ) {
			$mail = $this->render( $key );
			$this->assertSame( array(), $this->reply_links( $mail['html'] ), $key );
			$this->assertStringNotContainsString( 'your answer goes to', $mail['html'], $key );
			$this->assertSame( array(), $mail['fallback'], $key );
		}
	}

	public function test_ersatzweg_hat_antwortadresse_und_keinen_falschen_hinweis() {
		$this->own_address();
		$GLOBALS['ffbooking_test_mail_fail_from'] = 'meldung@example.com';
		$GLOBALS['ffbooking_test_mail_error']     = '554 5.7.1 Spam message rejected';

		foreach ( self::KEYS as $key ) {
			$GLOBALS['ffbooking_test_mails'] = array();
			$this->assertTrue( FFBooking_Mailer::send( $key, PlaceholdersTest::booking(), array( 'event' => PlaceholdersTest::event() ) ), $key );

			$this->assertCount( 1, $GLOBALS['ffbooking_test_mails'], $key );
			$mail = $GLOBALS['ffbooking_test_mails'][0];
			$this->assertContains( 'From: Studio <termine@example.com>', $mail['headers'], $key );
			$this->assertContains( 'Reply-To: Sophie Beispiel <sophie@example.com>', $mail['headers'], $key );
			$this->assertCount( 1, $this->reply_links( $mail['body'] ), $key );
			$this->assertStringNotContainsString( 'your answer goes to', $mail['body'], $key );
			$this->assertSame(
				array(
					'sent'  => true,
					'route' => 'fallback',
					'error' => '554 5.7.1 Spam message rejected',
				),
				FFBooking_Mailer::last_dispatch(),
				$key
			);
		}
	}

	public function test_eigener_weg_ohne_antwortadresse_im_versand() {
		$this->own_address();

		$this->assertTrue( FFBooking_Mailer::send( 'operator_new', PlaceholdersTest::booking(), array( 'event' => PlaceholdersTest::event() ) ) );
		$mail = end( $GLOBALS['ffbooking_test_mails'] );
		$this->assertSame( array(), preg_grep( '/^Reply-To:/i', $mail['headers'] ) );
		$this->assertSame( 'notify', FFBooking_Mailer::last_dispatch()['route'] );
	}

	public function test_manipulierte_adresse_und_name_haengen_nichts_an() {
		$this->own_address();
		$GLOBALS['ffbooking_test_real_esc_url'] = true;

		// Alle Zeichen sind in einer Adresse erlaubt.
		$boese = 'opfer?bcc=angreifer%40evil.example&body=x#@example.com';
		foreach ( self::KEYS as $key ) {
			$mail = $this->render(
				$key,
				array(
					'email' => $boese,
					'name'  => "Eva?cc=x@evil.example&bcc=y@evil.example\r\nBcc: z@evil.example",
				)
			);

			$links = $this->mailtos( $mail['html'] );
			$this->assertNotEmpty( $links, $key );
			foreach ( $links as $link ) {
				$teile = explode( '?', $link );
				$this->assertLessThanOrEqual( 2, count( $teile ), $key );
				$this->assertSame( $boese, rawurldecode( substr( $teile[0], 7 ) ), $key );
				$this->assertStringNotContainsString( '&', $link, $key );
				$this->assertStringNotContainsString( '#', $link, $key );
				$this->assertStringNotContainsStringIgnoringCase( '%0a', str_replace( '%25', '', $teile[0] ), $key );
				if ( isset( $teile[1] ) ) {
					$this->assertMatchesRegularExpression( '/^subject=[A-Za-z0-9%._~-]*$/', $teile[1], $key );
					$this->assertStringNotContainsString( 'evil', $teile[1], $key );
				}
			}
		}
	}

	public function test_titel_mit_sonderzeichen_bleibt_im_betreff() {
		$this->own_address();
		$event          = PlaceholdersTest::event();
		$event['title'] = "Kaffee &amp; Kuchen?\r\nbcc=x@evil.example";

		$mail  = FFBooking_Mailer::render( 'operator_new', PlaceholdersTest::booking(), array( 'event' => $event ) );
		$links = $this->reply_links( $mail['html'] );
		$this->assertCount( 1, $links );
		$this->assertSame( 1, substr_count( $links[0], '=' ) );
		$this->assertStringNotContainsString( '&', $links[0] );
		$this->assertStringNotContainsString( '%0A', $links[0] );
		$this->assertStringContainsString( 'Kaffee & Kuchen? bcc=x@evil.example', rawurldecode( $links[0] ) );
	}

	public function test_testmail_ist_wie_neue_buchung() {
		$this->assertTrue( FFBooking_Mailer::send_test( 'fine@example.com' ) );
		$mail = end( $GLOBALS['ffbooking_test_mails'] );
		$this->assertSame( 'fine@example.com', $mail['to'] );
		$this->assertStringStartsWith( '[Test] ', $mail['subject'] );
		$this->assertStringContainsString( 'Sophie Beispiel', $mail['subject'] );
		$this->assertContains( 'Reply-To: Sophie Beispiel <sophie@example.com>', $mail['headers'] );
		$this->assertStringContainsString( 'View bookings', $mail['body'] );

		$this->own_address();
		$this->assertTrue( FFBooking_Mailer::send_test( 'fine@example.com' ) );
		$mail = end( $GLOBALS['ffbooking_test_mails'] );
		$this->assertSame( array(), preg_grep( '/^Reply-To:/i', $mail['headers'] ) );
		$this->assertCount( 1, $this->reply_links( $mail['body'] ) );
	}

	/**
	 * Schickt die Testmail und zeigt den Hinweis, wie es der Knopf in den Einstellungen tut.
	 */
	private function test_notice() {
		$sent   = FFBooking_Mailer::send_test( 'fine@example.com' );
		$notice = new ReflectionMethod( 'FFBooking_Admin', 'test_mail_notice' );
		$notice->setAccessible( true );
		$key = $notice->invoke( null, $sent );

		$_GET['ffbooking_notice'] = $key;
		$show                     = new ReflectionMethod( 'FFBooking_Admin', 'notices' );
		$show->setAccessible( true );
		ob_start();
		$show->invoke( null );

		return array( $key, (string) ob_get_clean() );
	}

	public function test_hinweis_nennt_den_weg() {
		list( $key ) = $this->test_notice();
		$this->assertSame( 'mail_ok', $key );

		$this->own_address();
		list( $key, $html ) = $this->test_notice();
		$this->assertSame( 'mail_ok_notify', $key );
		$this->assertStringContainsString( 'sent from your own address', $html );
		$this->assertStringContainsString( 'notice-success', $html );
	}

	public function test_hinweis_bei_ablehnung_mit_maskierter_fehlermeldung() {
		$this->own_address();
		$GLOBALS['ffbooking_test_mail_fail_from'] = 'meldung@example.com';
		$GLOBALS['ffbooking_test_mail_error']     = '554 rejected <script>alert(1)</script> "x" & <b>y</b>';

		list( $key, $html ) = $this->test_notice();
		$this->assertSame( 'mail_ok_fallback', $key );
		$this->assertStringContainsString( 'notice-warning', $html );
		$this->assertStringContainsString( 'fallback way', $html );
		$this->assertStringContainsString( 'Error message: 554 rejected', $html );
		$this->assertStringNotContainsString( '<script', $html );
		$this->assertStringNotContainsString( '<b>', $html );
	}

	public function test_hinweis_wenn_beide_wege_scheitern() {
		$this->own_address();
		$GLOBALS['ffbooking_test_mail_fail_from'] = '@example.com';
		$GLOBALS['ffbooking_test_mail_error']     = 'Could not authenticate.';

		list( $key, $html ) = $this->test_notice();
		$this->assertSame( 'mail_error', $key );
		$this->assertStringContainsString( 'Error message: Could not authenticate.', $html );
	}
}
