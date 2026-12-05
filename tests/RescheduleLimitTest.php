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
	 * Nachpruefung: Gezaehlt wird die letzte Stunde. Vorher fing die Stunde mit jedem Verschieben neu an,
	 * fuenf Mal ueber einen Tag verteilt sperrten auch.
	 */
	public function test_nur_die_letzte_stunde_zaehlt() {
		$start = ( new DateTimeImmutable( '2026-03-01 08:00:00', new DateTimeZone( 'UTC' ) ) )->getTimestamp();
		try {
			foreach ( array( 0, 50, 100, 150 ) as $minutes ) {
				$GLOBALS['ffbooking_test_now'] = $start + $minutes * 60;
				FFBooking_Rest::count_move( 42 );
			}
			// 08:00, 08:50, 09:40, 10:30. Um 10:31 liegen nur 09:40 und 10:30 in der letzten Stunde.
			$GLOBALS['ffbooking_test_now'] = $start + 151 * 60;
			$this->assertFalse( FFBooking_Rest::move_limit_reached( 42 ) );

			for ( $i = 0; $i < 3; $i++ ) {
				FFBooking_Rest::count_move( 42 );
			}
			$this->assertTrue( FFBooking_Rest::move_limit_reached( 42 ), 'Fuenf in der letzten Stunde.' );

			$GLOBALS['ffbooking_test_now'] = $start + 212 * 60;
			$this->assertFalse( FFBooking_Rest::move_limit_reached( 42 ), 'Eine Stunde spaeter ist wieder Platz.' );
		} finally {
			unset( $GLOBALS['ffbooking_test_now'] );
		}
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
