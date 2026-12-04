<?php
/**
 * Tests fuer ganztaegige Eintraege: Regel, Entscheidung, Liste, Suche, Filter, Blaettern.
 *
 * Zeitzone Europe/Berlin. Geburtstag "Oma" als jaehrliche Serie, Urlaub als einmaliger
 * Eintrag ueber drei Tage, ein Termin mit Uhrzeit.
 *
 * @package FinesFinestBooking
 */

use PHPUnit\Framework\TestCase;

class AlldayTest extends TestCase {

	/**
	 * Geburtstage frei, Urlaub gesperrt: der Fall, fuer den die Funktion gebaut ist.
	 */
	const GEBURTSTAGE_FREI = array(
		'recurring' => false,
		'single'    => true,
	);

	protected function setUp(): void {
		unset( $GLOBALS['ffbooking_test_options']['ffbooking_settings'], $GLOBALS['ffbooking_test_options']['ffbooking_allday_choices'] );
	}

	/**
	 * Berlin.
	 *
	 * @return DateTimeZone
	 */
	private function tz() {
		return new DateTimeZone( 'Europe/Berlin' );
	}

	/**
	 * Zeitstempel in Berliner Zeit.
	 *
	 * @param string $when Datum und Uhrzeit.
	 * @return int
	 */
	private function ts( $when ) {
		return ( new DateTimeImmutable( $when, $this->tz() ) )->getTimestamp();
	}

	/**
	 * Eine Wiederholung eines Geburtstags, so wie events.list mit singleEvents=true sie liefert.
	 */
	private function geburtstag_instanz() {
		return array(
			'id'               => 'oma_20261210',
			'recurringEventId' => 'oma',
			'summary'          => 'Geburtstag Oma',
			'start'            => array( 'date' => '2026-12-10' ),
			'end'              => array( 'date' => '2026-12-11' ),
		);
	}

	/**
	 * Urlaub, einmalig, drei Tage (10. bis 12.12., Ende exklusiv am 13.).
	 */
	private function urlaub() {
		return array(
			'id'      => 'urlaub1',
			'summary' => 'Urlaub Sylt',
			'start'   => array( 'date' => '2026-12-10' ),
			'end'     => array( 'date' => '2026-12-13' ),
		);
	}

	public function test_serie_sperrt_nach_regel_nicht() {
		$busy = FFBooking_Allday::busy_from_events( 'privat', array( $this->geburtstag_instanz() ), array(), $this->tz(), self::GEBURTSTAGE_FREI );
		$this->assertSame( array(), $busy );
	}

	public function test_einmaliger_mehrtaegiger_eintrag_sperrt_ganze_tage() {
		$busy = FFBooking_Allday::busy_from_events( 'privat', array( $this->urlaub() ), array(), $this->tz(), self::GEBURTSTAGE_FREI );
		$this->assertSame( array( array( $this->ts( '2026-12-10 00:00' ), $this->ts( '2026-12-13 00:00' ) ) ), $busy );
		// Drei volle Tage, Winterzeit: 72 Stunden.
		$this->assertSame( 72 * 3600, $busy[0][1] - $busy[0][0] );
	}

	public function test_ueber_zeitumstellung_bleiben_es_ganze_tage() {
		$e    = array(
			'id'    => 'u2',
			'start' => array( 'date' => '2027-03-27' ),
			'end'   => array( 'date' => '2027-03-29' ),
		);
		$busy = FFBooking_Allday::busy_from_events( 'p', array( $e ), array(), $this->tz(), self::GEBURTSTAGE_FREI );
		// 28.03.2027 hat nur 23 Stunden.
		$this->assertSame( 47 * 3600, $busy[0][1] - $busy[0][0] );
		$this->assertSame( $this->ts( '2027-03-29 00:00' ), $busy[0][1] );
	}

	public function test_entscheidung_gilt_fuer_ganze_serie() {
		$choices = array( 'privat|oma' => 'block' );
		$busy    = FFBooking_Allday::busy_from_events( 'privat', array( $this->geburtstag_instanz() ), $choices, $this->tz(), self::GEBURTSTAGE_FREI );
		$this->assertSame( array( array( $this->ts( '2026-12-10 00:00' ), $this->ts( '2026-12-11 00:00' ) ) ), $busy );
	}

	public function test_entscheidung_gilt_nur_im_eigenen_kalender() {
		$choices = array( 'anderer|oma' => 'block' );
		$busy    = FFBooking_Allday::busy_from_events( 'privat', array( $this->geburtstag_instanz() ), $choices, $this->tz(), self::GEBURTSTAGE_FREI );
		$this->assertSame( array(), $busy );
	}

	public function test_urlaub_kann_freigegeben_werden() {
		$busy = FFBooking_Allday::busy_from_events( 'privat', array( $this->urlaub() ), array( 'privat|urlaub1' => 'free' ), $this->tz(), self::GEBURTSTAGE_FREI );
		$this->assertSame( array(), $busy );
	}

	public function test_verfuegbar_abgesagt_und_storniert_sperren_nie() {
		$frei                 = $this->urlaub();
		$frei['transparency'] = 'transparent';
		$abgesagt              = $this->urlaub();
		$abgesagt['attendees'] = array(
			array( 'email' => 'x@example.com', 'responseStatus' => 'accepted' ),
			array( 'self' => true, 'responseStatus' => 'declined' ),
		);
		$storniert           = $this->urlaub();
		$storniert['status'] = 'cancelled';
		// Auch eine Entscheidung "sperrt" aendert daran nichts.
		$busy = FFBooking_Allday::busy_from_events( 'privat', array( $frei, $abgesagt, $storniert ), array( 'privat|urlaub1' => 'block' ), $this->tz(), self::GEBURTSTAGE_FREI );
		$this->assertSame( array(), $busy );
	}

	public function test_termin_mit_uhrzeit_sperrt_wie_bisher() {
		$e    = array(
			'id'               => 'jour',
			'recurringEventId' => 'jourfixe',
			'start'            => array( 'dateTime' => '2026-12-10T09:00:00+01:00' ),
			'end'              => array( 'dateTime' => '2026-12-10T10:30:00+01:00' ),
		);
		$busy = FFBooking_Allday::busy_from_events( 'privat', array( $e ), array( 'privat|jourfixe' => 'free' ), $this->tz(), self::GEBURTSTAGE_FREI );
		$this->assertSame( array( array( $this->ts( '2026-12-10 09:00' ), $this->ts( '2026-12-10 10:30' ) ) ), $busy );
	}

	public function test_naechster_geburtstag() {
		$this->assertSame( '2026-12-10', FFBooking_Allday::next_yearly( '1950-12-10', '2026-12-04' ) );
		$this->assertSame( '2026-12-04', FFBooking_Allday::next_yearly( '1950-12-04', '2026-12-04' ) );
		$this->assertSame( '2027-12-03', FFBooking_Allday::next_yearly( '1950-12-03', '2026-12-04' ) );
		$this->assertSame( '2027-02-28', FFBooking_Allday::next_yearly( '1980-02-29', '2026-12-04' ) );
		$this->assertSame( '2027-05-01', FFBooking_Allday::next_yearly( '2027-05-01', '2026-12-04' ) );
	}

	/**
	 * Antwort von events.list mit singleEvents=false.
	 */
	private function liste_roh() {
		return array(
			array(
				'id'         => 'oma',
				'summary'    => 'Geburtstag Oma',
				'start'      => array( 'date' => '1950-12-10' ),
				'end'        => array( 'date' => '1950-12-11' ),
				'recurrence' => array( 'RRULE:FREQ=YEARLY' ),
			),
			// Verschobene Wiederholung der Serie: erscheint nicht doppelt.
			array(
				'id'               => 'oma_20271210',
				'recurringEventId' => 'oma',
				'summary'          => 'Geburtstag Oma',
				'start'            => array( 'date' => '2027-12-11' ),
				'end'              => array( 'date' => '2027-12-12' ),
			),
			$this->urlaub(),
			array(
				'id'    => 'ohne',
				'start' => array( 'date' => '2026-12-24' ),
				'end'   => array( 'date' => '2026-12-25' ),
				'transparency' => 'transparent',
			),
			array(
				'id'    => 'termin',
				'start' => array( 'dateTime' => '2026-12-10T09:00:00+01:00' ),
				'end'   => array( 'dateTime' => '2026-12-10T10:00:00+01:00' ),
			),
		);
	}

	public function test_liste_zeigt_nur_ganztaegige_und_serie_einmal() {
		$e = FFBooking_Allday::entries_from_items( 'privat', 'Privat', $this->liste_roh(), '2026-12-04' );
		$this->assertCount( 3, $e );
		$r = self::GEBURTSTAGE_FREI;

		$this->assertSame( 'privat|oma', $e[0]['key'] );
		$this->assertSame( '2026-12-10', $e[0]['next'] );
		$this->assertSame( 'every year', $e[0]['rule'] );
		$this->assertTrue( $e[0]['recurring'] );
		$this->assertFalse( FFBooking_Allday::entry_default( $e[0], $r ) );
		$this->assertTrue( FFBooking_Allday::entry_default( $e[0], array( 'recurring' => true, 'single' => true ) ) );
		$this->assertSame( 'Privat', $e[0]['calendar_nm'] );

		$this->assertSame( 'privat|urlaub1', $e[1]['key'] );
		$this->assertSame( 3, $e[1]['days'] );
		$this->assertSame( '', $e[1]['rule'] );
		$this->assertTrue( FFBooking_Allday::entry_default( $e[1], $r ) );
		$this->assertFalse( FFBooking_Allday::entry_default( $e[1], array( 'recurring' => true, 'single' => false ) ) );

		$this->assertSame( '(no title)', $e[2]['title'] );
		$this->assertTrue( $e[2]['transparent'] );
		$this->assertFalse( FFBooking_Allday::entry_blocks( $e[2], array( 'privat|ohne' => 'block' ), $r ) );
	}

	public function test_suche_und_filter() {
		$e       = FFBooking_Allday::entries_from_items( 'privat', 'Privat', $this->liste_roh(), '2026-12-04' );
		$choices = array();

		$this->assertCount( 1, FFBooking_Allday::filter_entries( $e, 'oma', 'all', $choices, self::GEBURTSTAGE_FREI ) );
		$this->assertCount( 1, FFBooking_Allday::filter_entries( $e, 'SYLT', 'all', $choices, self::GEBURTSTAGE_FREI ) );
		$this->assertCount( 0, FFBooking_Allday::filter_entries( $e, 'Hochzeit', 'all', $choices, self::GEBURTSTAGE_FREI ) );
		$this->assertCount( 3, FFBooking_Allday::filter_entries( $e, '  ', 'all', $choices, self::GEBURTSTAGE_FREI ) );

		$sperrt = FFBooking_Allday::filter_entries( $e, '', 'block', $choices, self::GEBURTSTAGE_FREI );
		$this->assertSame( array( 'privat|urlaub1' ), array_column( $sperrt, 'key' ) );
		$frei = FFBooking_Allday::filter_entries( $e, '', 'free', $choices, self::GEBURTSTAGE_FREI );
		$this->assertSame( array( 'privat|oma', 'privat|ohne' ), array_column( $frei, 'key' ) );

		// Nach der Entscheidung "Oma sperrt" wandert sie in den anderen Filter.
		$choices = array( 'privat|oma' => 'block' );
		$this->assertSame( array( 'privat|oma', 'privat|urlaub1' ), array_column( FFBooking_Allday::filter_entries( $e, '', 'block', $choices, self::GEBURTSTAGE_FREI ), 'key' ) );
	}

	public function test_blaettern() {
		$e = array();
		for ( $i = 1; $i <= 45; $i++ ) {
			$e[] = array( 'key' => 'k' . $i );
		}

		$s = FFBooking_Allday::paginate( $e, 1, 20 );
		$this->assertSame( array( 45, 3, 1, 20 ), array( $s['total'], $s['pages'], $s['page'], $s['per_page'] ) );
		$this->assertSame( 'k1', $s['items'][0]['key'] );

		$s = FFBooking_Allday::paginate( $e, 3, 20 );
		$this->assertCount( 5, $s['items'] );
		$this->assertSame( 'k41', $s['items'][0]['key'] );

		$s = FFBooking_Allday::paginate( $e, 9, 10 );
		$this->assertSame( 5, $s['page'] );
		$this->assertSame( 'k41', $s['items'][0]['key'] );

		$s = FFBooking_Allday::paginate( $e, 1, 50 );
		$this->assertCount( 45, $s['items'] );

		// Unerlaubte Zahl fuehrt zu 20, leere Liste zu einer Seite.
		$this->assertSame( 20, FFBooking_Allday::paginate( $e, 1, 999 )['per_page'] );
		$leer = FFBooking_Allday::paginate( array(), 4, 10 );
		$this->assertSame( array( 0, 1, 1 ), array( $leer['total'], $leer['pages'], $leer['page'] ) );
	}

	public function test_gespeichert_wird_nur_die_abweichung() {
		$defaults = array(
			'privat|oma'     => false,
			'privat|urlaub1' => true,
		);

		$c = FFBooking_Allday::merge_choices( array(), array( 'privat|oma' => 'block', 'privat|urlaub1' => 'block' ), $defaults );
		$this->assertSame( array( 'privat|oma' => 'block' ), $c );

		// Zurueck zur Regel loescht die Entscheidung. Unbekannte Schluessel und Werte werden ignoriert.
		$c = FFBooking_Allday::merge_choices( $c, array( 'privat|oma' => 'free', 'fremd|x' => 'block', 'privat|urlaub1' => 'quatsch' ), $defaults );
		$this->assertSame( array(), $c );

		// Entscheidungen fuer Eintraege, die nicht auf der Seite stehen, bleiben.
		$c = FFBooking_Allday::merge_choices( array( 'privat|alt' => 'free' ), array( 'privat|urlaub1' => 'free' ), $defaults );
		$this->assertSame( array( 'privat|alt' => 'free', 'privat|urlaub1' => 'free' ), $c );
	}
	public function test_ab_werk_verhindern_alle_ganztaegigen_eintraege_buchungen() {
		$this->assertSame( array( 'recurring' => true, 'single' => true ), FFBooking_Allday::rules() );
		$this->assertFalse( FFBooking_Allday::enabled() );
		$busy = FFBooking_Allday::busy_from_events( 'privat', array( $this->geburtstag_instanz(), $this->urlaub() ), array(), $this->tz() );
		$this->assertCount( 2, $busy );
	}

	public function test_beide_haken_aus_nichts_ganztaegiges_verhindert_buchungen() {
		$busy = FFBooking_Allday::busy_from_events( 'privat', array( $this->geburtstag_instanz(), $this->urlaub() ), array(), $this->tz(), array( 'recurring' => false, 'single' => false ) );
		$this->assertSame( array(), $busy );
	}

	public function test_schalter_aus_180_wird_zu_geburtstage_frei() {
		update_option( 'ffbooking_settings', array( 'allday_smart' => 1 ) );
		$this->assertSame( self::GEBURTSTAGE_FREI, FFBooking_Allday::rules() );
		$this->assertTrue( FFBooking_Allday::enabled() );

		update_option( 'ffbooking_settings', array( 'allday_smart' => 0 ) );
		$this->assertSame( array( 'recurring' => true, 'single' => true ), FFBooking_Allday::rules() );

		// Gespeicherte Haken haben Vorrang vor dem alten Schalter.
		update_option( 'ffbooking_settings', array( 'allday_smart' => 1, 'allday_recurring_block' => 1, 'allday_single_block' => 0 ) );
		$this->assertSame( array( 'recurring' => true, 'single' => false ), FFBooking_Allday::rules() );
	}

	public function test_einzelne_entscheidung_schaltet_einzeln_lesen_ein() {
		update_option( 'ffbooking_allday_choices', array( 'privat|urlaub1' => 'free' ) );
		$this->assertTrue( FFBooking_Allday::enabled() );
	}

	public function test_nur_umgeklickte_zeilen_zaehlen() {
		$posted = array( 'privat|oma' => 'block', 'privat|urlaub1' => 'free', 'privat|neu' => 'free' );
		$shown  = array( 'privat|oma' => 'block', 'privat|urlaub1' => 'block' );
		$this->assertSame( array( 'privat|urlaub1' => 'free', 'privat|neu' => 'free' ), FFBooking_Allday::changed_rows( $posted, $shown ) );
		$this->assertSame( array(), FFBooking_Allday::changed_rows( $shown, $shown ) );
	}

	/**
	 * Haken "wiederkehrende verhindern Buchungen" raus und gleichzeitig speichern:
	 * Die Zeilen der Seite kommen unveraendert zurueck und duerfen nicht als Entscheidung landen.
	 */
	public function test_haken_aendern_ohne_umklicken_speichert_keine_entscheidung() {
		$shown    = array( 'privat|oma' => 'block', 'privat|urlaub1' => 'block' );
		$posted   = $shown;
		$defaults = array( 'privat|oma' => false, 'privat|urlaub1' => true );
		$c        = FFBooking_Allday::merge_choices( array(), FFBooking_Allday::changed_rows( $posted, $shown ), $defaults );
		$this->assertSame( array(), $c );
	}

	/**
	 * Haken setzen, die Zeilen springen im Browser mit um: Sie kommen als geaendert zurueck,
	 * entsprechen aber der neuen Grundeinstellung und werden darum nicht gespeichert.
	 * Oma bleibt als Ausnahme stehen.
	 */
	public function test_haken_setzen_zeilen_folgen_ausnahme_bleibt() {
		$choices  = array( 'privat|oma' => 'free' );
		$shown    = array( 'privat|oma' => 'free', 'privat|tom' => 'free' );
		$posted   = array( 'privat|oma' => 'free', 'privat|tom' => 'block' );
		$defaults = array( 'privat|oma' => true, 'privat|tom' => true );
		$c        = FFBooking_Allday::merge_choices( $choices, FFBooking_Allday::changed_rows( $posted, $shown ), $defaults );
		$this->assertSame( array( 'privat|oma' => 'free' ), $c );
	}

	public function test_ausnahmen_zuruecksetzen_nur_fuer_die_art() {
		$entries = array(
			array( 'key' => 'privat|oma', 'title' => 'Geburtstag Oma', 'recurring' => true, 'transparent' => false ),
			array( 'key' => 'privat|urlaub1', 'title' => 'Urlaub', 'recurring' => false, 'transparent' => false ),
		);
		$choices = array( 'privat|oma' => 'free', 'privat|urlaub1' => 'free', 'alt|weg' => 'free' );
		$this->assertSame( array( 'privat|urlaub1' => 'free', 'alt|weg' => 'free' ), FFBooking_Allday::reset_choices( $choices, $entries, array( 'recurring' ) ) );
		$this->assertSame( array( 'alt|weg' => 'free' ), FFBooking_Allday::reset_choices( $choices, $entries, array( 'recurring', 'single' ) ) );
		$this->assertSame( $choices, FFBooking_Allday::reset_choices( $choices, $entries, array( 'quatsch' ) ) );
	}

	public function test_ausnahmen_je_art() {
		$entries = array(
			array( 'key' => 'privat|oma', 'title' => 'Geburtstag Oma', 'recurring' => true, 'transparent' => false ),
			array( 'key' => 'privat|tom', 'title' => 'Geburtstag Tom', 'recurring' => true, 'transparent' => false ),
			array( 'key' => 'privat|frei', 'title' => 'Feiertag', 'recurring' => false, 'transparent' => true ),
			array( 'key' => 'privat|urlaub1', 'title' => 'Urlaub', 'recurring' => false, 'transparent' => false ),
		);
		$choices = array( 'privat|oma' => 'free', 'privat|frei' => 'block', 'privat|urlaub1' => 'block' );
		$a       = FFBooking_Allday::exceptions_by_type( $entries, $choices );
		$this->assertSame( array( array( 'k' => 'privat|oma', 't' => 'Geburtstag Oma', 'c' => 'free' ) ), $a['recurring'] );
		$this->assertSame( array( array( 'k' => 'privat|urlaub1', 't' => 'Urlaub', 'c' => 'block' ) ), $a['single'] );
	}
}
