<?php
/**
 * BP-29: oeffentliche Kontaktadresse statt Benachrichtigungsadresse im Quelltext.
 *
 * @package FinesFinestBooking
 */

use PHPUnit\Framework\TestCase;

if ( ! defined( 'FFBOOKING_DB_VERSION' ) ) {
	define( 'FFBOOKING_DB_VERSION', 6 );
}

class PublicContactTest extends TestCase {

	protected function setUp(): void {
		$GLOBALS['ffbooking_test_settings']     = array( 'notify_email' => 'intern@example.com' );
		$GLOBALS['ffbooking_test_options']      = array();
	}

	protected function tearDown(): void {
		unset( $GLOBALS['ffbooking_test_settings'], $GLOBALS['wpdb'], $GLOBALS['ffbooking_test_dbdelta'] );
		$GLOBALS['ffbooking_test_options'] = array();
	}

	private function widget() {
		$method = new ReflectionMethod( 'FFBooking_Shortcode', 'render_widget' );
		$method->setAccessible( true );

		return (string) $method->invoke(
			null,
			array(
				'slug'   => 'erstgespraech',
				'active' => 1,
			),
			45,
			'test'
		);
	}

	public function test_ohne_oeffentliche_adresse_steht_die_benachrichtigungsadresse_im_noscript() {
		$html = $this->widget();

		$this->assertStringContainsString( 'mailto:intern@example.com', $html );
		$this->assertSame( 'intern@example.com', FFBooking_Shortcode::contact_email() );
		$this->assertSame( '', FFBooking_Shortcode::public_email() );
	}

	public function test_mit_oeffentlicher_adresse_steht_nur_sie_im_noscript() {
		$GLOBALS['ffbooking_test_settings']['public_email'] = 'hallo@example.com';

		$html = $this->widget();

		$this->assertStringContainsString( 'mailto:hallo@example.com', $html );
		$this->assertStringNotContainsString( 'intern@example.com', $html );
		$this->assertSame( 'hallo@example.com', FFBooking_Shortcode::contact_email() );
	}

	public function test_ungueltige_oeffentliche_adresse_faellt_auf_die_benachrichtigungsadresse_zurueck() {
		$GLOBALS['ffbooking_test_settings']['public_email'] = 'kein-mail';

		$this->assertStringContainsString( 'mailto:intern@example.com', $this->widget() );
		$this->assertSame( 'intern@example.com', FFBooking_Shortcode::contact_email() );
	}

	public function test_einstellung_hat_leeren_standardwert_und_wird_als_mail_gespeichert() {
		$this->assertStringContainsString( "'public_email'          => ''", file_get_contents( ABSPATH . 'fines-finest-booking.php' ) );
		$admin = file_get_contents( ABSPATH . 'includes/class-ffb-admin.php' );
		$this->assertMatchesRegularExpression( "/in_array\( \\\$key, array\( [^)]*'public_email'[^)]*\), true \) \) \{\s*\\\$clean\[ \\\$key \] = sanitize_email/", $admin );
		$this->assertStringContainsString( 'name="ffb[public_email]"', $admin );
	}
}
