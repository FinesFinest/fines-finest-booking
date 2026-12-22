<?php
/**
 * Pruefbericht Nr. 37 bis 39: Texte nach dem Code, Absage-Link in "Verschoben" an die Betreiber*in,
 * Spendenlink und Paketinhalt fuer wordpress.org.
 *
 * @package FinesFinestBooking
 */

use PHPUnit\Framework\TestCase;

class TextsAndPackageTest extends TestCase {

	protected function setUp(): void {
		$GLOBALS['ffbooking_test_options'] = array( 'admin_email' => 'fine@example.com' );
	}

	protected function tearDown(): void {
		$GLOBALS['ffbooking_test_options'] = array();
	}

	private function card( $key, $event_id = 0, $event = null ) {
		$render = new ReflectionMethod( 'FFBooking_Mails_Admin', 'render_card' );
		$render->setAccessible( true );
		ob_start();
		$render->invoke( null, $key, $event_id, $event );

		return ob_get_clean();
	}

	/**
	 * Nr. 37: Der Brevo-Reiter kennt die Vorlagen und alle sieben Kontaktfelder.
	 */
	public function test_brevo_reiter_nennt_vorlagen_und_alle_felder() {
		$code = file_get_contents( ABSPATH . 'includes/class-ffb-admin.php' );

		$this->assertStringNotContainsString( 'the reminder and the cancellation email itself, with or without Brevo.', $code, 'Der alte Satz kannte die Vorlagen nicht.' );
		$this->assertStringContainsString( 'go out as your own Brevo templates instead. You choose them in the tab Emails.', $code );
		$this->assertStringContainsString( 'date of the next appointment and status.', $code );
		$this->assertStringNotContainsString( 'No contacts are created this way', $code, 'Der Einrichtungsstand sagte das Gegenteil des Codes.' );
	}

	/**
	 * Nr. 37: Die Karte Erinnerung sagt, wo der Zeitpunkt steht. Beim Termintyp steht er direkt darueber.
	 */
	public function test_karte_erinnerung_nennt_den_ort_des_zeitpunkts() {
		// Seit den Restpunkten der Pruefrunde (O4) mit direktem Link statt Klickweg.
		$hint = 'When the reminder goes out is set for each appointment type';

		$this->assertStringContainsString( $hint, $this->card( 'reminder' ) );
		$this->assertStringContainsString( 'admin.php?page=ffbooking-event-types">Open appointment types</a>', $this->card( 'reminder' ) );
		$this->assertStringNotContainsString( $hint, $this->card( 'confirmation' ) );
		$this->assertStringNotContainsString( $hint, $this->card( 'reminder', 3, PlaceholdersTest::event() ) );
	}

	/**
	 * Nr. 37: Die Anleitung widerspricht der Funktion nicht mehr.
	 */
	public function test_anleitung_passt_zur_funktion() {
		$doc = file_get_contents( ABSPATH . 'docs/INSTALL.md' );

		$this->assertStringNotContainsString( 'der stündlich `wp-cron.php` aufruft', $doc );
		$this->assertStringNotContainsString( 'Brevo-Vorlage (5d)', $doc );
		$this->assertStringNotContainsString( 'legt das Plugin keine Kontakte an', $doc );
		$this->assertStringNotContainsString( 'Schalte es in Brevo ab', $doc );
		$this->assertStringNotContainsString( 'das Klick- und Öffnungs-Tracking ab', $doc, 'Abschalten geht nur im Enterprise-Tarif.' );
		$this->assertStringNotContainsString( 'legt fehlende als **Text** an', $doc, 'FFB_TERMIN_DATUM entsteht als Datum.' );
		$this->assertStringContainsString( '„Neue Buchung“ und „Verschoben“ an dich', $doc );
		$this->assertStringContainsString( 'Bestätigung, Erinnerung, Verschoben und Absage', $doc, 'Vier Vorlagen, nicht drei.' );
		$this->assertStringContainsString( '**Verschieben und Absagen.**', $doc );
		$this->assertStringContainsString( '**Reiter E-Mails (ab 1.9.0).**', $doc );
		$this->assertStringContainsString( '`FFB_STATUS`', $doc );
	}

	/**
	 * Nr. 38: Auch die Mail "Verschoben" an die Betreiber*in hat den Link "Termin absagen".
	 */
	public function test_absage_link_auch_in_verschoben_an_die_betreiberin() {
		$booking = PlaceholdersTest::booking();
		$extra   = array( 'event' => PlaceholdersTest::event() );

		foreach ( array( 'operator_new', 'operator_rescheduled' ) as $key ) {
			$html = FFBooking_Mailer::render( $key, $booking, $extra )['html'];
			$this->assertStringContainsString( 'Need to call it off?', $html, $key );
			$this->assertStringContainsString( str_repeat( 'b', 48 ), $html, 'Mit dem Schluessel der Betreiber*in, nicht dem der Kund*in.' );
			$this->assertStringNotContainsString( 'ffbooking_cancel=' . str_repeat( 'a', 48 ), $html );
		}

		$this->assertStringNotContainsString( 'Need to call it off?', FFBooking_Mailer::render( 'operator_cancellation', $booking, $extra )['html'] );
	}

	/**
	 * Klicktest 05.12.2026: Nach dem Verschieben und nach einer Absage verschwinden Frage und Hinweis von
	 * davor. Vorher stand ueber "Dein Termin ist verschoben" noch der alte Termin mit "Waehl eine neue Zeit".
	 */
	public function test_hinweise_verschwinden_nach_erledigter_aktion() {
		$php = file_get_contents( ABSPATH . 'includes/class-ffb-shortcode.php' );
		$js  = file_get_contents( ABSPATH . 'assets/ffb-frontend.js' );

		$this->assertSame( 5, substr_count( $php, 'data-ffb-ask>' ), 'Verschieben, Absage (Frage und Link zum Verschieben), Absage durch die Betreiber*in, seit 1.10 Anfrage zurueckziehen.' );
		$this->assertSame( 3, substr_count( $js, 'removeAsk( ' ) - 1, 'Drei Aufrufe neben der Funktion selbst.' );
		$this->assertStringContainsString( "t( 'moveMail'", $js );
		$this->assertStringContainsString( "'moveMail'", $php );
		$this->assertStringNotContainsString( "box.appendChild( el( 'p', null, result.message ) );\n		if ( result.meet_url )", $js, 'Der Satz der Ueberschrift steht nicht noch einmal darunter.' );
	}

	/**
	 * Nr. 39: Der Spendenlink steht nicht mehr unter jedem Reiter, nur in der Pluginliste und im Reiter
	 * "About & feedback". Arbeitsunterlagen gehen nicht mit ins Paket.
	 */
	public function test_spendenlink_zweimal_und_docs_nicht_im_paket() {
		$code = file_get_contents( ABSPATH . 'includes/class-ffb-admin.php' );

		$this->assertStringNotContainsString( 'class="ffb-coffee"', $code );
		$this->assertSame( 2, substr_count( $code, 'esc_url( FFBOOKING_DONATE_URL )' ) );

		$attributes = file_get_contents( ABSPATH . '.gitattributes' );
		foreach ( array( 'docs/PLAN-*.md', 'docs/BAU-*.md', 'docs/PRUEFUNG-*.md', 'docs/NACHPRUEFUNG-*.md' ) as $pattern ) {
			$this->assertMatchesRegularExpression( '/^' . preg_quote( $pattern, '/' ) . '\s+export-ignore$/m', $attributes, $pattern );
		}
		$this->assertDoesNotMatchRegularExpression( '#^docs/INSTALL\S*\s+export-ignore#m', $attributes, 'Die Anleitung bleibt im Paket.' );
	}
}
