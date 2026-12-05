<?php
/**
 * Pruefbericht Nr. 14: Der Link zum Feedback-Formular erscheint erst, wenn es eine eigene Seite dafuer gibt.
 *
 * @package FinesFinestBooking
 */

use PHPUnit\Framework\TestCase;

require_once ABSPATH . 'includes/class-ffb-admin.php';

class AboutPanelTest extends TestCase {

	public function test_startseite_gilt_als_noch_keine_adresse() {
		$this->assertSame( '', FFBooking_Admin::feedback_url( 'https://fines-finest.com/' ) );
		$this->assertSame( '', FFBooking_Admin::feedback_url( 'https://fines-finest.com' ) );
		$this->assertSame( '', FFBooking_Admin::feedback_url( '' ) );
		$this->assertSame( '', FFBooking_Admin::feedback_url( 'kein-link' ) );
	}

	public function test_eigene_seite_wird_gezeigt() {
		$this->assertSame( 'https://fines-finest.com/feedback/', FFBooking_Admin::feedback_url( 'https://fines-finest.com/feedback/' ) );
		$this->assertSame( 'https://fines-finest.com/?p=12', FFBooking_Admin::feedback_url( 'https://fines-finest.com/?p=12' ) );
	}

	/**
	 * BP-57: Die Formularseite steht als Adresse im Plugin, der Link traegt nur die Version.
	 */
	public function test_adresse_des_formulars_steht_im_plugin() {
		$main = file_get_contents( ABSPATH . 'fines-finest-booking.php' );
		$this->assertStringContainsString( "define( 'FFBOOKING_FEEDBACK_URL', 'https://fines-finest.com/booking-feedback/' );", $main );
		$this->assertSame( 'https://fines-finest.com/booking-feedback/', FFBooking_Admin::feedback_url( 'https://fines-finest.com/booking-feedback/' ) );

		$code = file_get_contents( ABSPATH . 'includes/class-ffb-admin.php' );
		$this->assertStringContainsString( "add_query_arg( 'v', rawurlencode( FFBOOKING_VERSION ), \$feedback_url )", $code );
		$this->assertSame( 1, substr_count( $code, 'add_query_arg( \'v\'' ), 'Ausser der Version haengt nichts am Link.' );
	}

	/**
	 * Der Reiter fragt die Adresse ueber feedback_url() ab und zeigt Link und Satz nur mit Adresse.
	 */
	public function test_reiter_haengt_den_link_an_die_adresse() {
		$code = file_get_contents( ABSPATH . 'includes/class-ffb-admin.php' );

		$this->assertSame( 1, substr_count( $code, '(string) FFBOOKING_FEEDBACK_URL' ), 'Die Konstante wird nur in feedback_url() gelesen.' );
		$this->assertStringNotContainsString( 'esc_url( FFBOOKING_FEEDBACK_URL )', $code );

		$start = strpos( $code, "<?php if ( '' !== \$feedback_url ) :" );
		$link  = strpos( $code, 'Go to the feedback form' );
		$end   = strpos( $code, '<?php endif; ?>', (int) $start );
		$this->assertNotFalse( $start );
		$this->assertTrue( $start < $link && $link < $end, 'Der Link steht in der Bedingung.' );
	}
}
