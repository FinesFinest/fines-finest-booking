<?php
/**
 * Tests fuer die Platzhalter der Buchungs-Mails.
 *
 * @package FinesFinestBooking
 */

use PHPUnit\Framework\TestCase;

class PlaceholdersTest extends TestCase {

	protected function setUp(): void {
		$GLOBALS['ffbooking_test_settings'] = array();
		$GLOBALS['ffbooking_test_filters']  = array();
	}

	protected function tearDown(): void {
		unset( $GLOBALS['ffbooking_test_settings'], $GLOBALS['ffbooking_test_filters'] );
	}

	/**
	 * Termintyp wie aus FFBooking_Event_Types::get().
	 *
	 * @return array
	 */
	public static function event( $overrides = array() ) {
		return array_merge(
			array(
				'id'               => 3,
				'title'            => 'Kennenlernen',
				'description'      => '',
				'duration'         => 30,
				'location'         => 'meet',
				'location_note'    => '',
				'mail_texts'       => array(),
				'mail_language'    => '',
				'reminder_minutes' => 1440,
				'allow_reschedule' => 1,
				'allow_switch_to'  => 1,
			),
			$overrides
		);
	}

	/**
	 * Buchung am Dienstag, 3. Maerz 2026, 10:00 Uhr Berliner Zeit.
	 *
	 * @return array
	 */
	public static function booking( $overrides = array() ) {
		return array_merge(
			array(
				'id'             => 42,
				'event_type_id'  => 3,
				'start_utc'      => '2026-03-03 09:00:00',
				'end_utc'        => '2026-03-03 09:30:00',
				'name'           => 'Sophie Beispiel',
				'email'          => 'sophie@example.com',
				'phone'          => '+49 30 123',
				'source'         => 'instagram',
				'answers'        => '{"Worum geht es?":"Website\nund Shop"}',
				'token'          => str_repeat( 'a', 48 ),
				'operator_token' => str_repeat( 'b', 48 ),
				'meet_url'       => 'https://meet.google.com/abc-defg-hij',
				'ics_sequence'   => 0,
			),
			$overrides
		);
	}

	/**
	 * Die Grundwerte stimmen und sind roh, ohne Escaping.
	 */
	public function test_grundwerte() {
		$v = FFBooking_Placeholders::values( self::booking(), 'confirmation', array( 'event' => self::event() ) );

		$this->assertSame( 'Sophie', $v['vorname'] );
		$this->assertSame( 'Sophie Beispiel', $v['name'] );
		$this->assertSame( 'Kennenlernen', $v['termintyp'] );
		$this->assertSame( 'Tuesday, March 3, 2026', $v['datum'] );
		$this->assertSame( '10:00 am', $v['uhrzeit'] );
		$this->assertSame( '30 minutes', $v['dauer'] );
		$this->assertSame( 'Google Meet', $v['ort'] );
		$this->assertSame( 'https://meet.google.com/abc-defg-hij', $v['meet_link'] );
		$this->assertSame( 'https://example.com/?ffbooking_cancel=' . str_repeat( 'a', 48 ), $v['absage_link'] );
		$this->assertSame( '', $v['verschieben_link'], 'Leer, solange Verschieben nicht verfuegbar ist (siehe PlaceholderToleranceTest).' );
		$this->assertSame( 'https://example.com/', $v['buchungsseite'] );
		$this->assertSame( 'Fines Finest', $v['website'] );
		$this->assertStringStartsWith( 'https://outlook.live.com/calendar/0/deeplink/compose?', $v['outlook_link'] );
	}

	/**
	 * Mit Endzeiten zeigt {uhrzeit} Start und Ende.
	 */
	public function test_uhrzeit_mit_ende() {
		$GLOBALS['ffbooking_test_settings']['show_end_time'] = 1;
		$v = FFBooking_Placeholders::values( self::booking(), 'confirmation', array( 'event' => self::event() ) );

		$this->assertSame( '10:00 am–10:30 am', $v['uhrzeit'] );
	}

	/**
	 * {wann}: heute, morgen oder Wochentag mit Datum, in Berliner Zeit.
	 */
	public function test_wann() {
		$montag_abend = ( new DateTimeImmutable( '2026-03-02 22:30:00', new DateTimeZone( 'UTC' ) ) )->getTimestamp(); // 23:30 in Berlin.
		$dienstag_frueh = ( new DateTimeImmutable( '2026-03-03 06:00:00', new DateTimeZone( 'UTC' ) ) )->getTimestamp();
		$eine_woche_vorher = ( new DateTimeImmutable( '2026-02-24 09:00:00', new DateTimeZone( 'UTC' ) ) )->getTimestamp();

		$this->assertSame( 'tomorrow at 10:00 am', FFBooking_Placeholders::when( '2026-03-03 09:00:00', $montag_abend ) );
		$this->assertSame( 'today at 10:00 am', FFBooking_Placeholders::when( '2026-03-03 09:00:00', $dienstag_frueh ) );
		$this->assertSame( 'on Tuesday, March 3, at 10:00 am', FFBooking_Placeholders::when( '2026-03-03 09:00:00', $eine_woche_vorher ) );

		$v = FFBooking_Placeholders::values( self::booking(), 'reminder', array( 'event' => self::event(), 'now' => $montag_abend ) );
		$this->assertSame( 'tomorrow at 10:00 am', $v['wann'] );
	}

	/**
	 * Angaben der buchenden Person gibt es nur in Mails an die Betreiber*in.
	 */
	public function test_angaben_nur_fuer_betreiberin() {
		$kunde = FFBooking_Placeholders::values( self::booking(), 'confirmation', array( 'event' => self::event() ) );
		foreach ( array( 'email', 'telefon', 'quelle', 'antworten' ) as $key ) {
			$this->assertArrayNotHasKey( $key, $kunde, $key . ' darf nicht an die Endkund*in.' );
		}

		$betrieb = FFBooking_Placeholders::values( self::booking(), 'operator_new', array( 'event' => self::event() ) );
		$this->assertSame( 'sophie@example.com', $betrieb['email'] );
		$this->assertSame( '+49 30 123', $betrieb['telefon'] );
		$this->assertSame( 'instagram', $betrieb['quelle'] );
		$this->assertSame( "Worum geht es?: Website\nund Shop", $betrieb['antworten'] );
	}

	/**
	 * Werte werden beim Einsetzen escapt, Adressen mit esc_url, Text mit esc_html. Unbekanntes bleibt stehen.
	 */
	public function test_einsetzen_escapt_und_laesst_unbekanntes() {
		$values = array(
			'name'        => '<script>alert(1)</script> "Anna"',
			'absage_link' => 'https://example.com/?a=1',
			'antworten'   => "Zeile 1\n<b>Zeile 2</b>",
		);

		$out = FFBooking_Placeholders::replace( 'Hallo {name}, <a href="{absage_link}">absagen</a>. {antworten} {tippfehler}', $values );

		$this->assertStringNotContainsString( '<script>', $out );
		$this->assertStringContainsString( '&lt;script&gt;alert(1)&lt;/script&gt; &quot;Anna&quot;', $out );
		$this->assertStringContainsString( '<a href="https://example.com/?a=1">', $out );
		$this->assertStringContainsString( 'Zeile 1<br>&lt;b&gt;Zeile 2&lt;/b&gt;', $out );
		$this->assertStringContainsString( '{tippfehler}', $out );
	}

	/**
	 * Werte werden nicht noch einmal nach Platzhaltern durchsucht.
	 */
	public function test_keine_doppelte_ersetzung() {
		$out = FFBooking_Placeholders::replace(
			'{name}',
			array(
				'name'    => '{geheim}',
				'geheim'  => 'X',
			)
		);
		$this->assertSame( '{geheim}', $out );
	}

	/**
	 * Im Betreff: kein HTML, keine Zeilenumbrueche, kein Escaping.
	 */
	public function test_betreff_als_reiner_text() {
		$out = FFBooking_Placeholders::replace_plain( "Termin: {name}\r\nBcc: x@example.com <b>!</b>", array( 'name' => 'Anna & Ben' ) );

		$this->assertSame( 'Termin: Anna & Ben Bcc: x@example.com !', $out );
	}

	/**
	 * Fuer Brevo mit eingeschaltetem Maskieren: Grossbuchstaben, Text mit esc_html(), Links ueber brevo_link().
	 */
	public function test_brevo_params() {
		$GLOBALS['ffbooking_test_filters'] = array( 'ffbooking_brevo_escape_params' => true );
		$values = array(
			'vorname'       => 'Anna & Ben',
			'name'          => '<b>x</b> <a href="https://evil.example">Klick</a>',
			'nachricht'     => "Zeile 1\n<script>alert(1)</script>",
			'absage_link'   => 'https://example.com/?a=1&b=2',
			'buchungsseite' => 'https://example.com/termin',
		);

		try {
			$params = FFBooking_Placeholders::brevo_params( $values );
		} finally {
			unset( $GLOBALS['ffbooking_test_filters'] );
		}

		$this->assertSame( 'Anna &amp; Ben', $params['VORNAME'] );
		$this->assertSame( '&lt;b&gt;x&lt;/b&gt; &lt;a href=&quot;https://evil.example&quot;&gt;Klick&lt;/a&gt;', $params['NAME'], 'Kein fremder Link in der Mail.' );
		$this->assertStringNotContainsString( '<script', $params['NACHRICHT'] );
		$this->assertStringContainsString( "Zeile 1\n", $params['NACHRICHT'], 'Umbrueche bleiben.' );
		$this->assertSame( 'https://example.com/?a=1&b=2', $params['ABSAGE_LINK'], 'Links werden nicht fuer HTML maskiert.' );
		$this->assertSame( array( 'VORNAME', 'NAME', 'NACHRICHT', 'ABSAGE_LINK', 'BUCHUNGSSEITE' ), array_keys( $params ) );
	}

	/**
	 * Nachpruefung Nr. 9: Links gehen unveraendert an Brevo. esc_url() und esc_url_raw() veraendern beide den
	 * Outlook-Link ("&" wird "&#038;", %0A verschwindet). brevo_link() ruft keine WordPress-Funktion, der
	 * Test prueft also echten Code und keine Attrappe. Zur Sicherheit verhaelt sich esc_url() hier wie in
	 * WordPress und esc_url_raw() entfernt die Umbrueche: Mit beiden waere der Test rot.
	 */
	public function test_brevo_params_lassen_links_heil() {
		$GLOBALS['ffbooking_test_real_esc_url'] = true;
		try {
			$params = FFBooking_Placeholders::brevo_params(
				array(
					'outlook_link' => 'https://outlook.office.com/calendar/0/deeplink/compose?subject=Termin&body=Zeile%201%0AZeile%202',
					'absage_link'  => 'https://example.com/?ffbooking_cancel=abc&x=1',
					'name'         => 'Anna & Ben',
				)
			);
		} finally {
			unset( $GLOBALS['ffbooking_test_real_esc_url'] );
		}

		$this->assertSame( 'https://outlook.office.com/calendar/0/deeplink/compose?subject=Termin&body=Zeile%201%0AZeile%202', $params['OUTLOOK_LINK'] );
		$this->assertSame( 'https://example.com/?ffbooking_cancel=abc&x=1', $params['ABSAGE_LINK'] );
		$this->assertSame( 'Anna & Ben', $params['NAME'], 'Text geht ab Werk roh raus, Brevo maskiert selbst.' );
	}

	/**
	 * brevo_link(): nur http und https, nichts, was aus einem href ausbricht.
	 */
	public function test_brevo_link() {
		$this->assertSame( '', FFBooking_Placeholders::brevo_link( 'javascript:alert(1)' ) );
		$this->assertSame( '', FFBooking_Placeholders::brevo_link( 'data:text/html,x' ) );
		$this->assertSame( '', FFBooking_Placeholders::brevo_link( '' ) );
		$this->assertSame( 'https://example.com/?a=1&b=2', FFBooking_Placeholders::brevo_link( ' https://example.com/?a=1&b=2 ' ) );
		$this->assertSame( 'https://example.com/%22%3E%3Cb%3Ex', FFBooking_Placeholders::brevo_link( 'https://example.com/"><b>x' ) );
		$this->assertSame( 'https://example.com/a%20b%0Ac', FFBooking_Placeholders::brevo_link( "https://example.com/a b\nc" ) );
		$this->assertSame( 'HTTPS://example.com/%27', FFBooking_Placeholders::brevo_link( "HTTPS://example.com/'" ) );
	}

	/**
	 * Ab Werk aus (BP-59: Brevo maskiert selbst). Text geht roh raus, Links bleiben auf http und https begrenzt.
	 */
	public function test_brevo_params_roh_wenn_abgeschaltet() {
		$this->assertFalse( FFBooking_Placeholders::brevo_escape(), 'Ab Werk aus.' );
		$this->assertSame( array( 'ABSAGE_LINK' => '' ), FFBooking_Placeholders::brevo_params( array( 'absage_link' => 'javascript:alert(1)' ) ), 'Fremde Protokolle fallen auch ohne Maskieren weg.' );

		$GLOBALS['ffbooking_test_filters'] = array( 'ffbooking_brevo_escape_params' => false );
		try {
			$this->assertFalse( FFBooking_Placeholders::brevo_escape() );
			$this->assertSame(
				array(
					'VORNAME'     => 'Anna & Ben',
					'NAME'        => '<b>x</b>',
					'ABSAGE_LINK' => 'https://example.com/?a=1&b=2',
				),
				FFBooking_Placeholders::brevo_params(
					array(
						'vorname'     => 'Anna & Ben',
						'name'        => '<b>x</b>',
						'absage_link' => 'https://example.com/?a=1&b=2',
					)
				)
			);
		} finally {
			unset( $GLOBALS['ffbooking_test_filters'] );
		}
	}

	/**
	 * Unbekannte Platzhalter werden gemeldet, auch Angaben, die eine Mail nicht kennt.
	 */
	public function test_unbekannte_platzhalter() {
		$this->assertSame( array( 'vornam', 'antworten' ), FFBooking_Placeholders::unknown( 'Hallo {vornam}, {vorname} {antworten} {vornam}', 'confirmation' ) );
		$this->assertSame( array(), FFBooking_Placeholders::unknown( '{antworten} {email}', 'operator_new' ) );
		$this->assertSame( array( 'nachricht' ), FFBooking_Placeholders::unknown( '{nachricht}', 'reminder' ) );
		$this->assertSame( array(), FFBooking_Placeholders::unknown( '{nachricht}', 'cancellation' ) );
		$this->assertSame( array(), FFBooking_Placeholders::unknown( '{alter_termin}', 'rescheduled' ) );
	}

	/**
	 * {nachricht} aus der Absage, {alter_termin} beim Verschieben, mit Termintyp bei einem Wechsel.
	 */
	public function test_nachricht_und_alter_termin() {
		$v = FFBooking_Placeholders::values( self::booking(), 'cancellation', array( 'event' => self::event(), 'message' => '  Ich bin krank.  ' ) );
		$this->assertSame( 'Ich bin krank.', $v['nachricht'] );

		$v = FFBooking_Placeholders::values( self::booking( array( 'cancel_message' => 'Aus der Datenbank' ) ), 'cancellation', array( 'event' => self::event() ) );
		$this->assertSame( 'Aus der Datenbank', $v['nachricht'] );

		$alt = self::booking( array( 'start_utc' => '2026-03-02 13:00:00', 'end_utc' => '2026-03-02 13:30:00' ) );
		$v   = FFBooking_Placeholders::values( self::booking(), 'rescheduled', array( 'event' => self::event(), 'old_booking' => $alt ) );
		$this->assertSame( 'Monday, March 2, 2026, 2:00 pm', $v['alter_termin'] );

		$alt_typ = self::booking( array( 'event_type_id' => 7, 'start_utc' => '2026-03-02 13:00:00' ) );
		$v       = FFBooking_Placeholders::values(
			self::booking(),
			'rescheduled',
			array(
				'event'       => self::event(),
				'old_booking' => $alt_typ,
				'old_event'   => self::event( array( 'id' => 7, 'title' => 'Strategie' ) ),
			)
		);
		$this->assertSame( 'Strategie, Monday, March 2, 2026, 2:00 pm', $v['alter_termin'] );
	}

	/**
	 * Ort bei Telefon und Ortsangabe, Vorname bei einem einzigen Wort.
	 */
	public function test_ort_und_vorname() {
		$v = FFBooking_Placeholders::values( self::booking( array( 'meet_url' => '' ) ), 'confirmation', array( 'event' => self::event( array( 'location' => 'phone' ) ) ) );
		$this->assertSame( 'Phone', $v['ort'] );

		$v = FFBooking_Placeholders::values( self::booking( array( 'meet_url' => '' ) ), 'confirmation', array( 'event' => self::event( array( 'location' => 'inperson', 'location_note' => 'Hauptstr. 1' ) ) ) );
		$this->assertSame( 'Hauptstr. 1', $v['ort'] );

		$this->assertSame( 'Cher', FFBooking_Placeholders::first_name( '  Cher ' ) );
	}
}
