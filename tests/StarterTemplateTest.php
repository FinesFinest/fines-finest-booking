<?php
/**
 * Pruefbericht Nr. 32: Startvorlage fuer Brevo.
 *
 * @package FinesFinestBooking
 */

require_once __DIR__ . '/support/BrevoTestCase.php';

class StarterTemplateTest extends FFBooking_Brevo_Test_Case {

	protected function tearDown(): void {
		parent::tearDown();
		$GLOBALS['ffbooking_test_locale']       = 'de_DE';
		$GLOBALS['ffbooking_test_locale_stack'] = array();
	}

	private function listed( $templates ) {
		return array( 200, array( 'templates' => $templates ) );
	}

	/**
	 * Gibt es die Startvorlage schon, nimmt das Plugin sie. Vorher legte jeder Klick eine weitere an.
	 */
	public function test_vorhandene_startvorlage_wird_wiederverwendet() {
		$GLOBALS['ffbooking_test_http'] = array(
			$this->listed( array( array( 'id' => 31, 'name' => 'Fines Finest Booking: Confirmation', 'isActive' => true ), array( 'id' => 5, 'name' => 'Newsletter', 'isActive' => true ) ) ),
		);

		$this->assertSame( 31, FFBooking_Brevo_Mails::create_start_template( 'confirmation' ) );
		$this->assertTrue( FFBooking_Brevo_Mails::$reused );
		$this->assertSame( array( 'GET' ), array_column( $this->calls(), 'method' ), 'Kein POST, nichts Neues in Brevo.' );
	}

	public function test_neue_startvorlage_wenn_es_keine_gibt() {
		$GLOBALS['ffbooking_test_http'] = array( $this->listed( array() ), array( 201, array( 'id' => 40 ) ) );

		$this->assertSame( 40, FFBooking_Brevo_Mails::create_start_template( 'reminder' ) );
		$this->assertFalse( FFBooking_Brevo_Mails::$reused );
		$this->assertSame( 'Fines Finest Booking: Reminder', $this->calls()[1]['body']['templateName'] );
	}

	/**
	 * Die Texte der Vorlage entstehen in der Sprache der Website, nicht in der Profilsprache der Person im Backend.
	 */
	public function test_texte_in_der_sprache_der_website() {
		$code  = file_get_contents( ABSPATH . 'includes/class-ffb-brevo-mails.php' );
		$start = strpos( $code, 'public static function create_start_template' );
		$body  = substr( $code, $start, strpos( $code, 'public static function to_params' ) - $start );

		$this->assertStringContainsString( 'switch_to_locale( get_locale() )', $body );
		$this->assertStringContainsString( 'restore_previous_locale()', $body );
		$this->assertLessThan( strpos( $body, 'restore_previous_locale()' ), strpos( $body, 'FFBooking_Mail_Texts::defaults( $key )' ), 'Die Texte entstehen innerhalb des Sprachwechsels.' );
	}

	/**
	 * Zeitzone in Worten, Fusszeile aus den Einstellungen, Kalender-Links nur in der Bestaetigung.
	 */
	public function test_inhalt_der_startvorlage() {
		$html = FFBooking_Brevo_Mails::start_template_html( 'confirmation' );
		$this->assertStringContainsString( '{{ params.DATUM }}, {{ params.UHRZEIT }} (Berlin time)', $html );
		foreach ( array( 'GOOGLE_LINK' => 'Google', 'APPLE_LINK' => 'Apple', 'OUTLOOK_LINK' => 'Outlook\.com', 'MICROSOFT365_LINK' => 'Outlook at work \(Microsoft 365\)' ) as $param => $name ) {
			$this->assertMatchesRegularExpression( '#<a href="\{\{ params\.' . $param . ' \}\}"[^>]*>' . $name . '</a>#', $html );
			$this->assertStringNotContainsString( $param, FFBooking_Brevo_Mails::start_template_html( 'rescheduled' ) );
		}
		$this->assertMatchesRegularExpression( '#\{% if params\.GOOGLE_LINK %\}<a [^>]*>Google</a> · \{% endif %\}<a [^>]*>Apple</a> · #u', $html, 'Ohne Google-Link bleibt kein Punkt stehen.' );
		$this->assertStringContainsString( '>Fines Finest</a>', $html, 'Ohne eigene Fusszeile der Name der Website.' );

		$GLOBALS['ffbooking_test_settings']['mail_footer'] = "Fines Finest\nMusterstr. 1, Berlin";
		$html = FFBooking_Brevo_Mails::start_template_html( 'reminder' );
		$this->assertStringContainsString( 'Musterstr. 1, Berlin', $html );
		$this->assertStringNotContainsString( '>Fines Finest</a>', $html );
	}

	/**
	 * Was nicht immer da ist, steht in einer Bedingung. Brevo versteht {% if params.X %}, ein leerer Wert
	 * gilt als falsch (in der Vorschau einer Testvorlage geprueft). Vorher stand der Button zum Videocall
	 * auch bei Telefon oder vor Ort da, mit leerem Link, und der Verschieben-Link fehlte ganz.
	 */
	public function test_bedingungen_in_der_startvorlage() {
		$meet = '{% if params.MEET_LINK %}';
		foreach ( array( 'confirmation', 'reminder', 'rescheduled' ) as $key ) {
			$html  = FFBooking_Brevo_Mails::start_template_html( $key );
			$start = strpos( $html, $meet );
			$this->assertNotFalse( $start, $key );
			$end = strpos( $html, '{% endif %}', $start );
			$this->assertStringContainsString( 'href="{{ params.MEET_LINK }}"', substr( $html, $start, $end - $start ), 'Der Button steht in der Bedingung.' );

			$this->assertStringContainsString( '{% if params.VERSCHIEBEN_LINK %}', $html, $key );
			$this->assertStringContainsString( 'href="{{ params.VERSCHIEBEN_LINK }}"', $html );
			$this->assertStringContainsString( '{% else %}If it no longer fits, please cancel in time:', $html, 'Ohne Verschieben nur der Absage-Link.' );
			$this->assertSame( 2, substr_count( $html, 'href="{{ params.ABSAGE_LINK }}"' ), 'In beiden Zweigen.' );
			$this->assertTrue( FFBooking_Brevo_Mails::has_cancel_link( $html ) );
			$this->assertSame( substr_count( $html, '{% if ' ), substr_count( $html, '{% endif %}' ), 'Jede Bedingung ist geschlossen.' );
		}

		$html = FFBooking_Brevo_Mails::start_template_html( 'cancellation' );
		$this->assertStringContainsString( '{% if params.NACHRICHT %}<p', $html, 'Ohne Nachricht kein leerer Absatz.' );
		$this->assertStringContainsString( '{% if params.BUCHUNGSSEITE %}', $html );
		$this->assertStringNotContainsString( 'MEET_LINK', $html );
		$this->assertSame( substr_count( $html, '{% if ' ), substr_count( $html, '{% endif %}' ) );
	}

	/**
	 * Ist Brevo nicht erreichbar, fragt nicht jede Karte neu: Der Fehler gilt eine Minute.
	 */
	public function test_fehler_beim_laden_wird_kurz_gemerkt() {
		$GLOBALS['ffbooking_test_http'] = array( new WP_Error( 'http_request_failed', 'cURL error 28' ) );

		$this->assertInstanceOf( 'WP_Error', FFBooking_Brevo_Mails::templates() );
		$second = FFBooking_Brevo_Mails::templates();
		$this->assertInstanceOf( 'WP_Error', $second );
		$this->assertStringContainsString( 'cURL error 28', $second->get_error_message() );
		$this->assertCount( 1, $this->calls(), 'Zweite Karte: keine neue Anfrage.' );

		// "Neu laden" fragt trotzdem, und ein Erfolg raeumt den gemerkten Fehler weg.
		$GLOBALS['ffbooking_test_http'] = array( $this->listed( array() ) );
		$this->assertSame( array(), FFBooking_Brevo_Mails::templates( true ) );
		$this->assertSame( array(), FFBooking_Brevo_Mails::templates() );
		$this->assertCount( 2, $this->calls() );
	}
}
