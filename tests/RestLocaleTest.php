<?php
/**
 * Pruefbericht Nr. 20: Die REST-Antworten beim Absagen und Verschieben kommen in der Sprache des Termintyps.
 *
 * @package FinesFinestBooking
 */

require_once __DIR__ . '/support/BrevoTestCase.php';

class RestLocaleTest extends FFBooking_Brevo_Test_Case {

	protected function setUp(): void {
		parent::setUp();
		$GLOBALS['ffbooking_test_locale']       = 'de_DE';
		$GLOBALS['ffbooking_test_locale_stack'] = array();
	}

	protected function tearDown(): void {
		parent::tearDown();
		$GLOBALS['ffbooking_test_locale']       = 'de_DE';
		$GLOBALS['ffbooking_test_locale_stack'] = array();
	}

	private function event_in( $language ) {
		return array_merge( $this->event_row(), array( 'mail_language' => $language ) );
	}

	public function test_schaltet_auf_die_sprache_des_termintyps_und_zurueck() {
		$this->db->rows = array( $this->booking(), $this->event_in( 'en_US' ) );

		$inside = FFBooking_Rest::in_booking_locale(
			str_repeat( 'a', 48 ),
			static function () {
				return determine_locale();
			}
		);

		$this->assertSame( 'en_US', $inside );
		$this->assertSame( 'de_DE', determine_locale(), 'Danach wieder die Sprache der Website.' );
		$this->assertSame( array(), $GLOBALS['ffbooking_test_locale_stack'] );
	}

	public function test_zurueck_auch_nach_einem_fehler() {
		$this->db->rows = array( $this->booking(), $this->event_in( 'en_US' ) );

		try {
			FFBooking_Rest::in_booking_locale(
				str_repeat( 'a', 48 ),
				static function () {
					throw new RuntimeException( 'kaputt' );
				}
			);
			$this->fail( 'Der Fehler muss durchgereicht werden.' );
		} catch ( RuntimeException $e ) {
			$this->assertSame( 'kaputt', $e->getMessage() );
		}

		$this->assertSame( 'de_DE', determine_locale() );
	}

	public function test_ohne_link_gleiche_sprache_oder_unbekannte_buchung_bleibt_alles() {
		$probe = static function () {
			return determine_locale() . '|' . count( $GLOBALS['ffbooking_test_locale_stack'] );
		};

		$this->assertSame( 'de_DE|0', FFBooking_Rest::in_booking_locale( '', $probe ), 'Ohne Link keine Abfrage.' );
		$this->assertSame( array(), $this->db->queries );

		$this->db->rows = array( $this->booking(), $this->event_in( '' ) );
		$this->assertSame( 'de_DE|0', FFBooking_Rest::in_booking_locale( str_repeat( 'a', 48 ), $probe ), 'Wie die Website: kein Umschalten.' );

		$this->db->rows = array();
		$this->db->row  = null;
		$this->assertSame( 'de_DE|0', FFBooking_Rest::in_booking_locale( str_repeat( 'c', 48 ), $probe ), 'Unbekannter Link.' );
	}

	/**
	 * Absage, Verschieben und die freien Zeiten beim Verschieben laufen durch den Sprachwechsel,
	 * die Absage durch die Betreiber*in nicht.
	 */
	public function test_die_drei_wege_der_endkundin_schalten_um() {
		$code = file_get_contents( ABSPATH . 'includes/class-ffb-rest.php' );

		$this->assertSame( 3, substr_count( $code, 'return self::in_booking_locale(' ) );
		foreach ( array( 'do_slots', 'do_cancel', 'do_reschedule' ) as $method ) {
			$this->assertStringContainsString( 'return self::' . $method . '( $request );', $code );
		}

		$operator = substr( $code, strpos( $code, 'public static function operator_cancel' ) );
		$this->assertStringNotContainsString( 'in_booking_locale', $operator );
	}
}
