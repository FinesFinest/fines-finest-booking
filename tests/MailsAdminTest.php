<?php
/**
 * Tests fuer den Reiter E-Mails und den Abschnitt E-Mails beim Termintyp (Paket 2).
 *
 * @package FinesFinestBooking
 */

use PHPUnit\Framework\TestCase;

class MailsAdminTest extends TestCase {

	protected function setUp(): void {
		$GLOBALS['ffbooking_test_options']  = array( 'admin_email' => 'fine@example.com' );
		$GLOBALS['ffbooking_test_settings'] = array();
		$GLOBALS['ffbooking_test_filters']  = array();
	}

	protected function tearDown(): void {
		$GLOBALS['ffbooking_test_options'] = array();
		unset( $GLOBALS['ffbooking_test_settings'], $GLOBALS['ffbooking_test_filters'] );
	}

	/**
	 * Erinnerung in Std. und Min. wird zu Minuten, begrenzt auf 5 Minuten bis 30 Tage.
	 */
	public function test_erinnerung_stunden_und_minuten() {
		$data = FFBooking_Mails_Admin::event_data_from_input( array( 'reminder_hours' => '2', 'reminder_mins' => '30' ) );
		$this->assertSame( 150, $data['reminder_minutes'] );

		$data = FFBooking_Mails_Admin::event_data_from_input( array( 'reminder_hours' => '0', 'reminder_mins' => '0' ) );
		$this->assertSame( 5, $data['reminder_minutes'], '0 Min. wird zur Untergrenze, nicht zum Standard.' );

		$data = FFBooking_Mails_Admin::event_data_from_input( array( 'reminder_hours' => '900', 'reminder_mins' => '0' ) );
		$this->assertSame( 43200, $data['reminder_minutes'], 'Hoechstens 30 Tage.' );

		$data = FFBooking_Mails_Admin::event_data_from_input( array( 'reminder_hours' => '-3', 'reminder_mins' => '10' ) );
		$this->assertSame( 10, $data['reminder_minutes'] );
	}

	/**
	 * Haken fuer Verschieben: fehlt das Feld, ist es aus (nicht angehakt).
	 */
	public function test_verschieben_haken() {
		$data = FFBooking_Mails_Admin::event_data_from_input( array( 'allow_reschedule' => '1' ) );
		$this->assertTrue( $data['allow_reschedule'] );
		$this->assertFalse( $data['allow_switch_to'] );
	}

	/**
	 * Sprache: nur leer oder ein Locale.
	 */
	public function test_sprache() {
		$this->assertSame( 'de_DE', FFBooking_Event_Types::clean_language( 'de_DE' ) );
		$this->assertSame( '', FFBooking_Event_Types::clean_language( '' ) );
		$this->assertSame( '', FFBooking_Event_Types::clean_language( 'de_DE"><script>' ) );
		$data = FFBooking_Mails_Admin::event_data_from_input( array( 'mail_language' => 'xx-evil' ) );
		$this->assertSame( '', $data['mail_language'] );
	}

	/**
	 * mail_fields(): nur mitgeschickte Spalten, Texte als JSON nur mit Abweichungen.
	 */
	public function test_mail_fields() {
		$this->assertSame( array(), FFBooking_Event_Types::mail_fields( array( 'title' => 'X' ) ), 'Ohne Felder bleibt die Spalte unberuehrt.' );

		$out = FFBooking_Event_Types::mail_fields(
			array(
				'mail_texts'       => array(
					'confirmation' => array( 'subject' => 'Hallo {vorname}', 'heading' => '', 'intro' => '', 'outro' => '' ),
					'reminder'     => array( 'send' => 'off', 'subject' => '' ),
					'cancellation' => array( 'subject' => '', 'heading' => '' ),
				),
				'mail_language'    => 'de_DE',
				'reminder_minutes' => 90,
				'allow_reschedule' => false,
				'allow_switch_to'  => true,
			)
		);

		$this->assertSame( array( 'confirmation' => array( 'subject' => 'Hallo {vorname}' ), 'reminder' => array( 'send' => 'off' ) ), json_decode( $out['mail_texts'], true ) );
		$this->assertSame( 'de_DE', $out['mail_language'] );
		$this->assertSame( 90, $out['reminder_minutes'] );
		$this->assertSame( 0, $out['allow_reschedule'] );
		$this->assertSame( 1, $out['allow_switch_to'] );

		$leer = FFBooking_Event_Types::mail_fields( array( 'mail_texts' => array() ) );
		$this->assertSame( '{}', $leer['mail_texts'] );

		// Duplizieren liefert mail_texts als Feld aus get(), auch JSON geht.
		$json = FFBooking_Event_Types::mail_fields( array( 'mail_texts' => '{"reminder":{"send":"on"}}' ) );
		$this->assertSame( '{"reminder":{"send":"on"}}', $json['mail_texts'] );
	}

	/**
	 * Zustand im Kopf der Karte.
	 */
	public function test_kartenzustand() {
		$this->assertSame( 'standard', FFBooking_Mails_Admin::card_state( 'confirmation', array(), false )[0] );
		$this->assertSame( 'inherit', FFBooking_Mails_Admin::card_state( 'confirmation', array(), true )[0] );
		$this->assertSame( 'own', FFBooking_Mails_Admin::card_state( 'confirmation', array( 'intro' => 'Hi' ), true )[0] );
		$this->assertSame( 'off', FFBooking_Mails_Admin::card_state( 'reminder', array( 'send' => false ), false )[0] );
		$this->assertSame( 'off', FFBooking_Mails_Admin::card_state( 'reminder', array( 'send' => 'off' ), true )[0] );
		$this->assertSame( 'standard', FFBooking_Mails_Admin::card_state( 'reminder', array( 'send' => true ), false )[0] );
		// Nicht abschaltbare Mails kennen kein "aus".
		$this->assertSame( 'standard', FFBooking_Mails_Admin::card_state( 'confirmation', array( 'send' => false ), false )[0] );
	}

	/**
	 * Pruefbericht Nr. 8: "Diese E-Mail verschicken" steht ausserhalb des Blocks, den die Karte bei
	 * einer Brevo-Vorlage einklappt. Die Texte bleiben als Rueckfall-Texte erreichbar.
	 */
	public function test_verschicken_feld_bleibt_bei_brevo_sichtbar() {
		$render = new ReflectionMethod( 'FFBooking_Mails_Admin', 'render_card' );
		$render->setAccessible( true );

		foreach ( array( array( 0, null ), array( 3, PlaceholdersTest::event() ) ) as $fall ) {
			ob_start();
			$render->invoke( null, 'reminder', $fall[0], $fall[1] );
			$html = ob_get_clean();

			$send     = strpos( $html, 'data-ffb-mail-send' );
			$fallback = strpos( $html, '<details class="ffb-mail-fallback"' );
			$this->assertNotFalse( $send );
			$this->assertNotFalse( $fallback, 'Die Texte sitzen in einem aufklappbaren Block.' );
			$this->assertLessThan( $fallback, $send, 'Der Haken steht vor dem Block, nicht darin.' );
			$this->assertStringContainsString( 'Texts of the plugin email', $html );
			$this->assertGreaterThan( $fallback, strpos( $html, 'data-ffb-mail-field="subject"' ), 'Betreff im Block.' );
		}

		$css = file_get_contents( ABSPATH . 'assets/ffb-admin.css' );
		$this->assertDoesNotMatchRegularExpression( '/\.ffb-mail-card--brevo \.ffb-mail-plugin-fields\s*\{\s*display:\s*none/', $css, 'Nichts mehr ganz ausblenden.' );
	}

	/**
	 * Kontrast nach WCAG.
	 */
	public function test_kontrast() {
		$this->assertEqualsWithDelta( 21.0, FFBooking_Mails_Admin::contrast( '#000000', '#ffffff' ), 0.01 );
		$this->assertLessThan( 4.5, FFBooking_Mails_Admin::contrast( '#787878', FFBooking_Css::on_color( '#787878' ) ) );
		$this->assertGreaterThan( 4.5, FFBooking_Mails_Admin::contrast( '#1d4ed8', FFBooking_Css::on_color( '#1d4ed8' ) ) );
		$this->assertSame( 21.0, FFBooking_Mails_Admin::contrast( 'kaputt', '#ffffff' ), 'Ungueltig: keine Warnung.' );
	}

	/**
	 * Vorschau beim Termintyp: Texte der Karte gelten, Platzhalter werden ersetzt, Unbekannte gemeldet.
	 */
	public function test_vorschau_termintyp() {
		$mail = FFBooking_Mails_Admin::build_from_request(
			array(
				'mail_key' => 'confirmation',
				'event_id' => 0,
				'is_event' => true,
				'texts'    => array(
					'subject' => 'Hallo {vorname}, bis {wann}',
					'intro'   => 'Gruss {gibtsnicht} und <strong>fett</strong>',
				),
			)
		);

		$this->assertStringStartsWith( 'Hallo Sophie, bis tomorrow at', $mail['subject'] );
		$this->assertSame( array( 'gibtsnicht' ), $mail['unknown'] );
		$this->assertStringContainsString( '<strong>fett</strong>', $mail['html'] );
		$this->assertStringContainsString( 'https://meet.google.com/abc-defg-hij', $mail['html'] );
		$this->assertSame( 'sophie@example.com', $mail['to'] );

		$markiert = FFBooking_Mails_Admin::mark_unknown( $mail['html'], $mail['unknown'] );
		$this->assertStringContainsString( '#b32d2e;background:#fde8e8;font-weight:bold;">{gibtsnicht}</span>', $markiert );
	}

	/**
	 * Leere Felder: Standardtext. Test-Mail geht an die uebergebene Adresse.
	 */
	public function test_vorschau_standard_und_empfaenger() {
		$mail = FFBooking_Mails_Admin::build_from_request(
			array(
				'mail_key' => 'operator_rescheduled',
				'is_event' => true,
				'texts'    => array( 'subject' => '' ),
				'to'       => 'designer@example.com',
			)
		);

		$this->assertStringStartsWith( 'Appointment moved: Sophie Beispiel on', $mail['subject'] );
		$this->assertSame( 'designer@example.com', $mail['to'] );
		$this->assertStringContainsString( 'Previously:', $mail['html'], 'Beispiel fuer den alten Termin.' );
		$this->assertSame( array(), $mail['unknown'] );
	}

	/**
	 * Unbekannte Mail: Fehler statt Ausgabe.
	 */
	public function test_unbekannte_mail() {
		$this->assertInstanceOf( 'WP_Error', FFBooking_Mails_Admin::build_from_request( array( 'mail_key' => 'evil' ) ) );
	}
}
