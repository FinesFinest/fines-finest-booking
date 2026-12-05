<?php
/**
 * Pruefbericht Nr. 19: Verschieben hat ein Limit je Buchung, fuenf Mal je Stunde.
 *
 * @package FinesFinestBooking
 */

use PHPUnit\Framework\TestCase;

class RescheduleLimitTest extends TestCase {

	protected function setUp(): void {
		$GLOBALS['ffbooking_test_transients'] = array();
	}

	protected function tearDown(): void {
		$GLOBALS['ffbooking_test_transients'] = array();
	}

	public function test_fuenf_mal_je_stunde_und_buchung() {
		$this->assertSame( 5, FFBooking_Rest::MOVE_LIMIT );
		$this->assertFalse( FFBooking_Rest::move_limit_reached( 42 ) );

		for ( $i = 0; $i < 4; $i++ ) {
			FFBooking_Rest::count_move( 42 );
		}
		$this->assertFalse( FFBooking_Rest::move_limit_reached( 42 ), 'Vier Mal verschoben: das fuenfte Mal geht noch.' );

		FFBooking_Rest::count_move( 42 );
		$this->assertTrue( FFBooking_Rest::move_limit_reached( 42 ) );
		$this->assertFalse( FFBooking_Rest::move_limit_reached( 43 ), 'Andere Buchungen sind nicht betroffen.' );
	}

	/**
	 * Der REST-Weg prueft das Limit vor dem Verschieben und zaehlt erst, wenn es geklappt hat.
	 */
	public function test_rest_weg_prueft_und_zaehlt() {
		$code  = file_get_contents( ABSPATH . 'includes/class-ffb-rest.php' );
		$check = strpos( $code, 'self::move_limit_reached( (int) $booking[\'id\'] )' );
		$move  = strpos( $code, 'FFBooking_Bookings::reschedule( $booking, $event, $start, $answers )' );
		$count = strpos( $code, 'self::count_move( (int) $booking[\'id\'] )' );

		$this->assertNotFalse( $check );
		$this->assertNotFalse( $count );
		$this->assertTrue( $check < $move && $move < $count );
	}
}
