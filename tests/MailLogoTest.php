<?php
/**
 * Einstellung "Logo in den Mails": oben oder unten, in Plugin-Mail, Brevo-Startvorlage und Vorschau.
 *
 * @package FinesFinestBooking
 */

use PHPUnit\Framework\TestCase;

class MailLogoTest extends TestCase {

	const LOGO = 'https://example.com/wp-content/uploads/logo.png';

	protected function setUp(): void {
		$GLOBALS['ffbooking_test_options']  = array( 'admin_email' => 'fine@example.com' );
		$GLOBALS['ffbooking_test_settings'] = array();
		$GLOBALS['ffbooking_test_logo']     = self::LOGO;
	}

	protected function tearDown(): void {
		$GLOBALS['ffbooking_test_options'] = array();
		unset( $GLOBALS['ffbooking_test_settings'], $GLOBALS['ffbooking_test_logo'], $GLOBALS['ffbooking_test_blogname'] );
	}

	private function mail() {
		return FFBooking_Mailer::render( 'confirmation', PlaceholdersTest::booking(), array( 'event' => PlaceholdersTest::event() ) );
	}

	/**
	 * Plugin-Mail und Brevo-Startvorlage verhalten sich gleich.
	 */
	private function both() {
		return array(
			'plugin' => $this->mail()['html'],
			'brevo'  => FFBooking_Brevo_Mails::start_template_html( 'confirmation' ),
		);
	}

	private function footer( $html ) {
		return substr( $html, strpos( $html, 'border-top:1px solid' ) );
	}

	public function test_ab_werk_oben_und_der_fuss_bleibt() {
		foreach ( $this->both() as $where => $html ) {
			$this->assertSame( 1, substr_count( $html, '<img' ), $where );
			$this->assertLessThan( strpos( $html, '<h1' ), strpos( $html, '<img' ), $where );
			$this->assertStringContainsString( '>Fines Finest</a>', $this->footer( $html ), $where );
			$this->assertMatchesRegularExpression( '#<a href="https://example\.com"[^>]*><img src="' . preg_quote( self::LOGO, '#' ) . '" alt="Fines Finest"#', $html, $where );
		}
	}

	public function test_unten_ersetzt_den_namen_und_oben_steht_keins() {
		$GLOBALS['ffbooking_test_settings']['mail_logo_position'] = 'bottom';
		foreach ( $this->both() as $where => $html ) {
			$this->assertSame( 1, substr_count( $html, '<img' ), $where );
			$footer = $this->footer( $html );
			$this->assertMatchesRegularExpression( '#<a href="https://example\.com"[^>]*><img src="' . preg_quote( self::LOGO, '#' ) . '" alt="Fines Finest"[^>]*></a>#', $footer, $where );
			$this->assertStringNotContainsString( '>Fines Finest</a>', $footer, $where );
		}
	}

	public function test_unten_steht_der_eigene_fusstext_unter_dem_logo() {
		$GLOBALS['ffbooking_test_settings'] = array( 'mail_logo_position' => 'bottom', 'mail_footer' => 'Musterstr. 1, Berlin' );
		foreach ( $this->both() as $where => $html ) {
			$footer = $this->footer( $html );
			$this->assertNotFalse( strpos( $footer, '<img' ), $where );
			$this->assertGreaterThan( strpos( $footer, '<img' ), strpos( $footer, 'Musterstr. 1, Berlin' ), $where );
		}
	}

	public function test_unten_ohne_logo_bleibt_der_fuss_wie_bisher() {
		unset( $GLOBALS['ffbooking_test_logo'] );
		$top = $this->both();
		$GLOBALS['ffbooking_test_settings']['mail_logo_position'] = 'bottom';
		$this->assertSame( $top, $this->both() );
		$this->assertStringContainsString( '>Fines Finest</a>', $this->footer( $top['plugin'] ) );
	}

	/**
	 * Textfassung: unten steht der Name der Website mit Adresse, oben beginnt sie wie bisher mit der Ueberschrift.
	 */
	public function test_textfassung() {
		$top = $this->mail()['text'];
		$this->assertStringStartsWith( 'Appointment confirmed', $top );
		$this->assertSame( 1, substr_count( $top, 'Fines Finest (https://example.com)' ) );

		$GLOBALS['ffbooking_test_settings']['mail_logo_position'] = 'bottom';
		$this->assertSame( $top, $this->mail()['text'] );

		$GLOBALS['ffbooking_test_settings']['mail_footer'] = 'Musterstr. 1, Berlin';
		$this->assertStringEndsWith( "Fines Finest (https://example.com)\n\nMusterstr. 1, Berlin", $this->mail()['text'] );
	}

	public function test_name_der_website_maskiert() {
		$GLOBALS['ffbooking_test_blogname'] = 'A "B" <C>';
		$this->assertStringContainsString( 'alt="A &quot;B&quot; &lt;C&gt;"', FFBooking_Mailer::logo_html() );
		$GLOBALS['ffbooking_test_blogname'] = '';
		$this->assertStringContainsString( 'alt="Website"', FFBooking_Mailer::logo_html() );
	}

	public function test_masse_fuer_outlook() {
		$this->assertSame( array( 160, 64 ), FFBooking_Mailer::fit_logo( 300, 120 ) );
		$this->assertSame( array( 200, 50 ), FFBooking_Mailer::fit_logo( 400, 100 ) );
		$this->assertSame( array( 80, 40 ), FFBooking_Mailer::fit_logo( 80, 40 ), 'Kleine Logos werden nicht groesser.' );
		$this->assertSame( array(), FFBooking_Mailer::fit_logo( 0, 0 ), 'SVG ohne Masse.' );
		$this->assertSame( array(), FFBooking_Mailer::fit_logo( 1, 1 ) );
	}

	public function test_nur_werte_aus_der_liste() {
		$this->assertSame( 'bottom', FFBooking_Mailer::clean_logo_position( 'bottom' ) );
		foreach ( array( 'top', '', 'middle', array( 'bottom' ), null, 0, true, '"><script>' ) as $value ) {
			$this->assertSame( 'top', FFBooking_Mailer::clean_logo_position( $value ) );
		}
		$this->assertStringContainsString( 'FFBooking_Mailer::clean_logo_position( $value )', file_get_contents( ABSPATH . 'includes/class-ffb-admin.php' ) );
	}

	/**
	 * Nutzertexte und der Inhalt der Mail duerfen weiter keine Bilder enthalten.
	 */
	public function test_bilder_nur_fuer_das_logo() {
		$this->assertArrayNotHasKey( 'img', FFBooking_Mail_Texts::allowed_user_html() );
		$allowed = new ReflectionMethod( 'FFBooking_Mailer', 'allowed_html' );
		$allowed->setAccessible( true );
		$this->assertArrayNotHasKey( 'img', $allowed->invoke( null ) );
	}

	/**
	 * Vorschau vor dem Speichern: Das Feld steht im Bereich Gestaltung, das Skript schickt es mit, der Filter setzt es ein.
	 */
	public function test_vorschau_kennt_die_position_vor_dem_speichern() {
		ob_start();
		FFBooking_Mails_Admin::render_global_section();
		$html = ob_get_clean();
		$this->assertMatchesRegularExpression( '/name="ffb\[mail_logo_position\]" value="top"\s+checked/', $html );
		$this->assertStringContainsString( "'mail_corners', 'mail_logo_position'", file_get_contents( ABSPATH . 'assets/ffb-admin.js' ) );

		$GLOBALS['ffbooking_test_hooks'] = array();
		FFBooking_Mails_Admin::build_from_request( array( 'mail_key' => 'confirmation', 'design' => array( 'mail_logo_position' => 'bottom' ) ) );
		$filter = $GLOBALS['ffbooking_test_hooks']['option_ffbooking_settings'][0];
		$this->assertSame( 'bottom', $filter( array() )['mail_logo_position'] );
	}
}
