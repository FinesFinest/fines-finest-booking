<?php
/**
 * Pruefbericht Nr. 28, 29 und 30: "&" im Textfeld, Text leer lassen, angepasste Erinnerungszeit melden.
 *
 * @package FinesFinestBooking
 */

use PHPUnit\Framework\TestCase;

class MailTextFieldsTest extends TestCase {

	protected function setUp(): void {
		$GLOBALS['ffbooking_test_options'] = array( 'admin_email' => 'fine@example.com' );
	}

	protected function tearDown(): void {
		$GLOBALS['ffbooking_test_options'] = array();
	}

	private function card( $key ) {
		$render = new ReflectionMethod( 'FFBooking_Mails_Admin', 'render_card' );
		$render->setAccessible( true );
		ob_start();
		$render->invoke( null, $key, 0, null );

		return ob_get_clean();
	}

	/**
	 * Nr. 28: Gespeichert ist HTML, "&" steht dort als "&amp;". Im Feld steht nach dem Speichern wieder "&".
	 */
	public function test_und_zeichen_im_feld() {
		$this->assertSame( 'Tom & Jerry <strong>fett</strong>', FFBooking_Mail_Texts::for_field( 'Tom &amp; Jerry <strong>fett</strong>' ) );
		$this->assertSame( 'Ich <3 Kaffee, 2 > 1', FFBooking_Mail_Texts::for_field( 'Ich &lt;3 Kaffee, 2 &gt; 1' ), 'Nachpruefung: auch < und >.' );
		$this->assertSame( 'Schreib &lt; so', FFBooking_Mail_Texts::for_field( 'Schreib &amp;lt; so' ), 'Ein getipptes &lt; bleibt Text.' );

		$GLOBALS['ffbooking_test_options']['ffbooking_mail_texts'] = array( 'confirmation' => array( 'intro' => 'Tom &amp; Jerry freuen sich' ) );
		$html = $this->card( 'confirmation' );

		$this->assertStringContainsString( '>Tom &amp; Jerry freuen sich</textarea>', $html, 'Einmal maskiert: Der Browser zeigt "&".' );
		$this->assertStringNotContainsString( '&amp;amp;', $html );
	}

	/**
	 * Nr. 29: Ein einzelner Bindestrich laesst den Text ueber oder unter den Termindaten weg. Ein leeres
	 * Feld heisst weiter Standardtext.
	 */
	public function test_text_leer_lassen() {
		$event = PlaceholdersTest::event();
		$html  = FFBooking_Mailer::render( 'confirmation', PlaceholdersTest::booking(), array( 'event' => $event ) )['html'];
		$this->assertStringContainsString( 'See you then.', $html, 'Standardtext.' );

		$GLOBALS['ffbooking_test_options']['ffbooking_mail_texts'] = array( 'confirmation' => array( 'outro' => '-', 'subject' => '-' ) );
		$texts = FFBooking_Mail_Texts::get( 'confirmation' );
		$this->assertSame( '', $texts['outro'] );
		$this->assertSame( '-', $texts['subject'], 'Betreff und Ueberschrift lassen sich nicht leeren.' );
		$this->assertNotSame( '', $texts['intro'], 'Leeres Feld: Standardtext.' );

		$html = FFBooking_Mailer::render( 'confirmation', PlaceholdersTest::booking(), array( 'event' => $event ) )['html'];
		$this->assertStringNotContainsString( 'See you then.', $html );

		// Beim Termintyp: "-" schlaegt auch den globalen eigenen Text.
		$GLOBALS['ffbooking_test_options']['ffbooking_mail_texts'] = array( 'confirmation' => array( 'outro' => 'Bis bald, Fine' ) );
		$own = PlaceholdersTest::event( array( 'mail_texts' => array( 'confirmation' => array( 'outro' => '-' ) ) ) );
		$this->assertSame( '', FFBooking_Mail_Texts::get( 'confirmation', $own )['outro'] );
		$this->assertSame( 'Bis bald, Fine', FFBooking_Mail_Texts::get( 'confirmation', $event )['outro'] );

		$this->assertStringContainsString( 'type a single hyphen (-)', $this->card( 'confirmation' ), 'Die Karte sagt, wie es geht.' );
	}

	/**
	 * Nr. 30: 0 Std. 0 Min. wird 5 Minuten, 999 Std. werden 30 Tage. Beides steht nach dem Speichern da.
	 */
	public function test_angepasste_erinnerungszeit_wird_gemeldet() {
		$low = FFBooking_Mails_Admin::reminder_note( array( 'reminder_hours' => '0', 'reminder_mins' => '0' ) );
		$this->assertStringContainsString( 'is now 5 minutes before', $low );
		$this->assertStringContainsString( 'Send this email', $low, 'Sagt, wie man abschaltet.' );

		$this->assertStringContainsString( 'is now 30 days before', FFBooking_Mails_Admin::reminder_note( array( 'reminder_hours' => '999', 'reminder_mins' => '0' ) ) );

		$this->assertSame( '', FFBooking_Mails_Admin::reminder_note( array( 'reminder_hours' => '24', 'reminder_mins' => '0' ) ) );
		$this->assertSame( '', FFBooking_Mails_Admin::reminder_note( array( 'reminder_hours' => '0', 'reminder_mins' => '5' ) ) );
		$this->assertSame( '', FFBooking_Mails_Admin::reminder_note( array( 'reminder_hours' => '720', 'reminder_mins' => '0' ) ) );
		$this->assertSame( '', FFBooking_Mails_Admin::reminder_note( array( 'title' => 'ohne Abschnitt E-Mails' ) ) );

		$code = file_get_contents( ABSPATH . 'includes/class-ffb-admin.php' );
		$this->assertStringContainsString( 'FFBooking_Mails_Admin::reminder_note( (array) $input )', $code, 'Das Speichern des Termintyps zeigt den Hinweis.' );
	}
}
