<?php
/**
 * Tests fuer Paket 4: Verschieben und Absage durch die Betreiber*in.
 *
 * Verfuegbarkeit ohne Selbstblockade, Grenzen, Schluessel, Datenschutz der Verschieben-Seite,
 * SEQUENCE-Zaehler und die Aktionen fuer das Brevo-Paket.
 *
 * @package FinesFinestBooking
 */

use PHPUnit\Framework\TestCase;

// Die wenigen WordPress-Funktionen, die nur diese Tests brauchen. Mit Pruefung, falls ein anderes Paket sie auch anlegt.
if ( ! function_exists( 'esc_html_e' ) ) {
	function esc_html_e( $text, $domain = 'default' ) {
		echo htmlspecialchars( (string) $text, ENT_QUOTES, 'UTF-8' ); // phpcs:ignore WordPress.Security.EscapeOutput -- Testersatz.
	}
}
if ( ! function_exists( 'sanitize_textarea_field' ) ) {
	function sanitize_textarea_field( $text ) {
		return is_scalar( $text ) ? trim( strip_tags( (string) $text ) ) : '';
	}
}

/**
 * Fake-Datenbank, die Buchung und Termintyp getrennt liefert.
 */
class FFBooking_Reschedule_Wpdb extends FFBooking_Fake_Wpdb {

	/**
	 * Buchung fuer Abfragen auf die Buchungstabelle.
	 *
	 * @var array|null
	 */
	public $booking = null;

	/**
	 * Termintypen nach ID.
	 *
	 * @var array
	 */
	public $types = array();

	public function get_row( $query, $output = null ) {
		$this->queries[] = $query;
		if ( false !== strpos( $query, 'ffbooking_event_types' ) ) {
			if ( preg_match( "/id = '?(\d+)/", $query, $m ) && isset( $this->types[ (int) $m[1] ] ) ) {
				return $this->types[ (int) $m[1] ];
			}
			if ( preg_match( "/slug = '([^']+)'/", $query, $m ) ) {
				foreach ( $this->types as $type ) {
					if ( $type['slug'] === $m[1] ) {
						return $type;
					}
				}
			}
			return null;
		}

		return $this->booking;
	}
}

class RescheduleTest extends TestCase {

	/**
	 * Fake-Datenbank.
	 *
	 * @var FFBooking_Reschedule_Wpdb
	 */
	protected $db;

	protected function setUp(): void {
		$this->db                          = new FFBooking_Reschedule_Wpdb();
		$GLOBALS['wpdb']                   = $this->db;
		$GLOBALS['ffbooking_test_options'] = array( 'admin_email' => 'fine@example.com' );
		$GLOBALS['ffbooking_test_mails']   = array();
		$GLOBALS['ffbooking_test_actions'] = array();
		$GLOBALS['ffbooking_test_settings'] = array( 'notify_email' => 'fine@example.com' );
	}

	protected function tearDown(): void {
		unset( $GLOBALS['wpdb'], $GLOBALS['ffbooking_test_settings'], $GLOBALS['ffbooking_test_actions'], $GLOBALS['ffbooking_test_mails'] );
		$GLOBALS['ffbooking_test_options'] = array();
		$_GET                              = array();
	}

	/**
	 * Termintyp als Datenbankzeile (JSON-Spalten als Text).
	 *
	 * @param array $overrides Abweichungen.
	 * @return array
	 */
	private function type_row( array $overrides = array() ) {
		return array_merge(
			array(
				'id'               => '1',
				'slug'             => 'erstgespraech',
				'title'            => 'Erstgespräch',
				'description'      => '',
				'duration'         => '30',
				'slot_step'        => '15',
				'buffer_before'    => '15',
				'buffer_after'     => '15',
				'min_notice'       => '720',
				'max_days'         => '45',
				'daily_limit'      => '1',
				'location'         => 'meet',
				'location_note'    => '',
				'calendar_title'   => '',
				'calendar_buffers' => '1',
				'active'           => '1',
				'sort_order'       => '0',
				'availability'     => json_encode( array( '1' => array( array( '09:00', '12:00' ) ) ) ),
				'blackouts'        => '[]',
				'questions'        => json_encode(
					array(
						array(
							'key'      => 'thema',
							'label'    => 'Worum geht es?',
							'type'     => 'textarea',
							'required' => 1,
						),
					)
				),
				'allow_reschedule' => '1',
				'allow_switch_to'  => '1',
			),
			$overrides
		);
	}

	/**
	 * Buchung als Datenbankzeile, Montag 2. November 2026, 10:00 bis 10:30 Uhr in Berlin.
	 *
	 * @param array $overrides Abweichungen.
	 * @return array
	 */
	private function booking( array $overrides = array() ) {
		return array_merge(
			array(
				'id'               => '5',
				'event_type_id'    => '1',
				'start_utc'        => '2026-11-02 09:00:00',
				'end_utc'          => '2026-11-02 09:30:00',
				'name'             => 'Maria Muster-Beispiel',
				'email'            => 'maria@kundin.example',
				'phone'            => '+49 171 5550123',
				'answers'          => json_encode( array( 'Worum geht es?' => 'Geheime Antwort zur Website' ) ),
				'status'           => 'confirmed',
				'token'            => str_repeat( 'ab', 24 ),
				'operator_token'   => str_repeat( 'cd', 24 ),
				'source'           => 'Startseite',
				'meet_url'         => 'https://meet.google.com/abc-defg-hij',
				'google_event_id'  => 'g1',
				'google_before_id' => 'g0',
				'google_after_id'  => 'g2',
				'ics_sequence'     => '0',
				'reminder_state'   => 'open',
				'rescheduled_from' => '',
				'rescheduled_at'   => null,
				'cancel_message'   => '',
				'cancelled_by'     => '',
			),
			$overrides
		);
	}

	/**
	 * Termintyp wie aus FFBooking_Event_Types::get().
	 *
	 * @param array $overrides Abweichungen an der Zeile.
	 * @return array
	 */
	private function type( array $overrides = array() ) {
		$row                                     = $this->type_row( $overrides );
		$this->db->types[ (int) $row['id'] ] = $row;

		return FFBooking_Event_Types::get( (int) $row['id'] );
	}

	private function ts( $utc ) {
		return ( new DateTimeImmutable( $utc, new DateTimeZone( 'UTC' ) ) )->getTimestamp();
	}

	/* ---------- Verfuegbarkeit ohne Selbstblockade ---------- */

	public function test_zeitraeume_herausnehmen() {
		$busy = array( array( 100, 200 ), array( 300, 400 ) );

		$this->assertSame( array( array( 100, 140 ), array( 160, 200 ), array( 300, 400 ) ), FFBooking_Availability::subtract_spans( $busy, array( array( 140, 160 ) ) ), 'Ein Schnitt in der Mitte teilt den Block.' );
		$this->assertSame( array( array( 300, 400 ) ), FFBooking_Availability::subtract_spans( $busy, array( array( 90, 210 ) ) ), 'Ganz ueberdeckt: Block faellt weg.' );
		$this->assertSame( $busy, FFBooking_Availability::subtract_spans( $busy, array( array( 200, 300 ) ) ), 'Angrenzend aendert nichts.' );
		$this->assertSame( array( array( 150, 200 ), array( 300, 400 ) ), FFBooking_Availability::subtract_spans( $busy, array( array( 100, 150 ) ) ) );
	}

	public function test_eigene_google_eintraege_mit_und_ohne_sperrzeiten() {
		$type    = $this->type();
		$booking = $this->booking();
		$start   = $this->ts( '2026-11-02 09:00:00' );
		$end     = $this->ts( '2026-11-02 09:30:00' );

		$this->assertSame(
			array( array( $start, $end ), array( $start - 900, $start ), array( $end, $end + 900 ) ),
			FFBooking_Availability::own_google_spans( $booking, $type )
		);

		$ohne = $this->booking(
			array(
				'google_before_id' => '',
				'google_after_id'  => '',
			)
		);
		$this->assertSame( array( array( $start, $end ) ), FFBooking_Availability::own_google_spans( $ohne, $type ), 'Ohne Sperrzeiten im Kalender bleibt der Puffer dort, was er ist.' );

		$nicht_im_kalender = $this->booking(
			array(
				'google_event_id'  => '',
				'google_before_id' => '',
				'google_after_id'  => '',
			)
		);
		$this->assertSame( array(), FFBooking_Availability::own_google_spans( $nicht_im_kalender, $type ), 'Steht nichts im Kalender, wird auch nichts freigegeben.' );
	}

	/**
	 * Um 15 Minuten verschieben: Ohne Ausnahme blockiert der alte Termin samt Puffer die neue Zeit.
	 */
	public function test_eigene_buchung_blockiert_nicht() {
		$type  = $this->type( array( 'daily_limit' => '2' ) );
		$other = $this->booking(
			array(
				'id'        => '9',
				'start_utc' => '2026-11-02 10:30:00',
				'end_utc'   => '2026-11-02 11:00:00',
			)
		);
		$own   = $this->booking();
		$from  = new DateTimeImmutable( '2026-11-01 23:00:00', new DateTimeZone( 'UTC' ) );
		$to    = new DateTimeImmutable( '2026-11-02 23:00:00', new DateTimeZone( 'UTC' ) );

		// booked_spans(): erst Termintypen, dann Buchungen.
		$this->db->results = array( array( $this->type_row() ), array( $own, $other ) );
		$with_own          = FFBooking_Availability::booked_spans( $from, $to );
		$this->db->results = array( array( $this->type_row() ), array( $own, $other ) );
		$without_own       = FFBooking_Availability::booked_spans( $from, $to, 5 );

		$this->assertCount( 2, $with_own );
		$this->assertCount( 1, $without_own, 'Die eigene Buchung faellt heraus, die andere bleibt.' );

		$now    = new DateTimeImmutable( '2026-11-01 12:00:00', new DateTimeZone( 'Europe/Berlin' ) );
		$range  = FFBooking_Availability::range( $type, $now, '2026-11-02', 1 );
		$global = array(
			'enforce'    => false,
			'hours'      => array(),
			'min_notice' => 0,
			'blackouts'  => array(),
		);

		$slots = function ( $busy, $count ) use ( $type, $now, $range, $global ) {
			$data = FFBooking_Availability::compute( $type, $now, $range, $busy, $count, $global );
			$out  = array();
			foreach ( $data['days'] as $day ) {
				foreach ( $day['slots'] as $slot ) {
					$out[] = $slot['label'];
				}
			}
			return $out;
		};

		$this->assertSame( array(), $slots( $with_own, array( '2026-11-02' => 2 ) ), 'Ohne Ausnahme: Tageslimit 2 ist voll, nichts frei.' );
		$this->assertNotContains( '10:15', $slots( $with_own, array() ), 'Ohne Ausnahme blockiert der alte Termin die Zeit 15 Minuten spaeter.' );

		$free = $slots( $without_own, array( '2026-11-02' => 1 ) );
		$this->assertContains( '10:15', $free, '15 Minuten spaeter geht, obwohl der alte Termin dort lag.' );
		$this->assertContains( '09:45', $free );
		$this->assertNotContains( '11:30', $free, 'Die fremde Buchung (11:30 Uhr) blockiert weiter.' );
		$this->assertNotContains( '10:45', $free, 'Puffer zur fremden Buchung bleibt.' );
		$this->assertContains( '10:30', $free );
	}

	public function test_google_belegung_ohne_eigene_eintraege() {
		$type    = $this->type();
		$booking = $this->booking();
		$start   = $this->ts( '2026-11-02 09:00:00' );
		$end     = $this->ts( '2026-11-02 09:30:00' );

		// freeBusy fasst Sperrzeit, Termin, Sperrzeit und einen fremden Eintrag direkt danach zu einem Block zusammen.
		$google = array( array( $start - 900, $end + 1800 ) );
		$rest   = FFBooking_Availability::subtract_spans( $google, FFBooking_Availability::own_google_spans( $booking, $type ) );

		$this->assertSame( array( array( $end + 900, $end + 1800 ) ), $rest, 'Nur der fremde Teil bleibt belegt.' );
	}

	/* ---------- Grenzen ---------- */

	public function test_grenzen_beim_verschieben() {
		$type    = $this->type();
		$booking = $this->booking();
		$start   = $this->ts( '2026-11-02 09:00:00' );

		$this->assertSame( 'ok', FFBooking_Bookings::reschedule_state( $booking, $type, $start - 720 * 60 ), 'Genau an der Vorlaufzeit geht es noch.' );
		$this->assertSame( 'too_late', FFBooking_Bookings::reschedule_state( $booking, $type, $start - 720 * 60 + 1 ) );
		$this->assertSame( 'past', FFBooking_Bookings::reschedule_state( $booking, $type, $start ) );
		$this->assertSame( 'cancelled', FFBooking_Bookings::reschedule_state( $this->booking( array( 'status' => 'cancelled' ) ), $type, $start - 86400 ) );
		$this->assertSame( 'not_allowed', FFBooking_Bookings::reschedule_state( $booking, $this->type( array( 'allow_reschedule' => '0' ) ), $start - 86400 ) );
		$this->assertSame( 'not_allowed', FFBooking_Bookings::reschedule_state( $booking, null, $start - 86400 ), 'Termintyp geloescht.' );

		$GLOBALS['ffbooking_test_settings']['global_min_notice'] = 2880;
		$this->assertSame( 'too_late', FFBooking_Bookings::reschedule_state( $booking, $this->type(), $start - 86400 ), 'Die globale Vorlaufzeit gilt, wenn sie laenger ist.' );
	}

	public function test_text_zu_kurzfristig_nennt_die_adresse() {
		$this->assertStringContainsString( 'fine@example.com', FFBooking_Shortcode::reschedule_state_text( 'too_late' ) );
		$this->assertStringContainsString( 'too short notice', FFBooking_Shortcode::reschedule_state_text( 'too_late' ) );

		$GLOBALS['ffbooking_test_settings']['notify_email'] = '';
		$this->assertStringContainsString( 'termine@example.com', FFBooking_Shortcode::reschedule_state_text( 'too_late' ), 'Ohne Benachrichtigungsadresse: Absender der Mails.' );
	}

	public function test_wechsel_nur_wenn_erlaubt() {
		$booking = $this->booking();
		$own     = $this->type( array( 'allow_switch_to' => '0' ) );
		$paid    = $this->type(
			array(
				'id'              => '2',
				'slug'            => 'bezahlt',
				'allow_switch_to' => '0',
			)
		);
		$free    = $this->type(
			array(
				'id'   => '3',
				'slug' => 'kurz',
			)
		);
		$off     = $this->type(
			array(
				'id'     => '4',
				'slug'   => 'aus',
				'active' => '0',
			)
		);

		$this->assertTrue( FFBooking_Rest::check_target( $booking, $own ), 'Der eigene Termintyp geht immer.' );
		$this->assertTrue( FFBooking_Rest::check_target( $booking, $free ) );
		$this->assertSame( 'ffbooking_no_switch', FFBooking_Rest::check_target( $booking, $paid )->get_error_code() );
		$this->assertSame( 'ffbooking_unknown_event', FFBooking_Rest::check_target( $booking, $off )->get_error_code() );
		$this->assertSame( 'ffbooking_unknown_event', FFBooking_Rest::check_target( $booking, null )->get_error_code() );

		$targets = FFBooking_Shortcode::switch_targets( $booking, array( $paid, $free, $own ), null );
		$this->assertSame( array( 1, 3 ), array_map( 'intval', array_column( $targets, 'id' ) ), 'Eigener zuerst, gesperrter Typ fehlt.' );

		$targets = FFBooking_Shortcode::switch_targets( $booking, array( $paid, $free, $own ), array( 'erstgespraech' ) );
		$this->assertSame( array( 1 ), array_map( 'intval', array_column( $targets, 'id' ) ), 'Nur Typen dieser Seite.' );
	}

	public function test_typen_der_seite_aus_dem_shortcode() {
		$this->assertSame( array( 'a', 'b' ), FFBooking_Shortcode::slugs_from_atts( '', 'a, b' ) );
		$this->assertSame( array( 'a' ), FFBooking_Shortcode::slugs_from_atts( 'a', '' ) );
		$this->assertNull( FFBooking_Shortcode::slugs_from_atts( '', '' ), 'Ohne Angabe: alle buchbaren.' );
		$this->assertSame( array(), FFBooking_Shortcode::slugs_from_content( '<p>Kein Shortcode</p>' ), 'Ohne Shortcode: kein Wechsel.' );
	}

	/* ---------- Fragen beim Wechsel ---------- */

	public function test_fragen_beim_verschieben() {
		$booking = $this->booking();
		$same    = $this->type();
		$this->assertSame( array(), FFBooking_Bookings::questions_to_ask( $booking, $same ), 'Gleicher Typ: nichts neu abfragen.' );

		$other = $this->type(
			array(
				'id'        => '3',
				'slug'      => 'kurz',
				'questions' => json_encode(
					array(
						array(
							'key'      => 'x',
							'label'    => 'Worum geht es?',
							'type'     => 'textarea',
							'required' => 1,
						),
						array(
							'key'      => 'firma',
							'label'    => 'Firma',
							'type'     => 'text',
							'required' => 0,
						),
					)
				),
			)
		);
		$this->assertSame( array( 'firma' ), FFBooking_Bookings::questions_to_ask( $booking, $other ), 'Gleiche Frage wird uebernommen, neue abgefragt.' );

		$merged = FFBooking_Bookings::merge_answers( $booking, $other, array( 'firma' => 'ACME', 'x' => 'Versuch, die Antwort zu ueberschreiben' ) );
		$this->assertSame(
			array(
				'Worum geht es?' => 'Geheime Antwort zur Website',
				'Firma'          => 'ACME',
			),
			$merged,
			'Bekannte Antworten kommen vom Server, nicht aus der Eingabe.'
		);

		$required = $this->type(
			array(
				'id'        => '6',
				'slug'      => 'pflicht',
				'questions' => json_encode(
					array(
						array(
							'key'      => 'budget',
							'label'    => 'Budget',
							'type'     => 'text',
							'required' => 1,
						),
					)
				),
			)
		);
		$this->assertSame( 'ffbooking_required', FFBooking_Bookings::merge_answers( $booking, $required, array() )->get_error_code() );
	}

	/* ---------- Schluessel ---------- */

	public function test_schluessel_aus_der_adresse() {
		$_GET = array( 'ffbooking_reschedule' => ' <b>abc123</b> ' );
		$this->assertSame( 'abc123', FFBooking_Shortcode::reschedule_token() );
		$_GET = array( 'ffbooking_operator_cancel' => array( 'x' ) );
		$this->assertSame( '', FFBooking_Shortcode::operator_token(), 'Ein Array ist kein Schluessel.' );
		$_GET = array( 'ffbooking_operator_cancel' => 'def456' );
		$this->assertSame( 'def456', FFBooking_Shortcode::operator_token() );
	}

	public function test_kurzer_oder_falscher_schluessel_fragt_die_datenbank_nicht() {
		$this->db->booking = $this->booking();

		$this->assertNull( FFBooking_Bookings::get_by_operator_token( 'abc' ) );
		$this->assertNull( FFBooking_Bookings::get_by_token( 'zzzzzzzzzzzzzzzzzzzzzzzzzzzzzz' ), 'Kein Hex: nach dem Saeubern zu kurz.' );
		$this->assertSame( array(), $this->db->queries );
	}

	public function test_verschieben_link_nur_wenn_der_termintyp_es_erlaubt() {
		$booking = $this->booking();
		$this->assertTrue( FFBooking_Shortcode::reschedule_available( false, $booking, $this->type() ) );
		$this->assertFalse( FFBooking_Shortcode::reschedule_available( true, $booking, $this->type( array( 'allow_reschedule' => '0' ) ) ) );
		$this->assertFalse( FFBooking_Shortcode::reschedule_available( true, $booking, null ) );
	}

	/* ---------- Datenschutz der Seite ---------- */

	public function test_verschieben_seite_zeigt_keine_personendaten() {
		$this->type();
		$this->db->booking = $this->booking(
			array(
				'start_utc' => gmdate( 'Y-m-d H:i:s', time() + 10 * 86400 ),
				'end_utc'   => gmdate( 'Y-m-d H:i:s', time() + 10 * 86400 + 1800 ),
			)
		);
		$this->db->results = array( array( $this->type_row() ) );

		$html = FFBooking_Shortcode::render_reschedule( str_repeat( 'ab', 24 ) );

		$this->assertStringContainsString( 'data-ffb-widget', $html, 'Kalender wird gezeigt.' );

		$this->assertStringContainsString( 'Maria', $html, 'Vorname steht drin.' );
		$this->assertStringContainsString( 'Erstgespräch', $html );
		$this->assertStringContainsString( 'data-reschedule="' . str_repeat( 'ab', 24 ) . '"', $html );
		foreach ( array( 'Muster-Beispiel', 'maria@kundin.example', '5550123', 'Geheime Antwort', 'Startseite', 'meet.google.com', str_repeat( 'cd', 24 ) ) as $secret ) {
			$this->assertStringNotContainsString( $secret, $html, $secret . ' darf nicht auf der Seite stehen.' );
		}
	}

	public function test_verschieben_seite_zu_kurzfristig() {
		$this->type();
		$this->db->booking = $this->booking(
			array(
				'start_utc' => gmdate( 'Y-m-d H:i:s', time() + 3600 ),
				'end_utc'   => gmdate( 'Y-m-d H:i:s', time() + 5400 ),
			)
		);
		$html = FFBooking_Shortcode::render_reschedule( str_repeat( 'ab', 24 ) );

		$this->assertStringContainsString( 'too short notice', $html );
		$this->assertStringContainsString( 'fine@example.com', $html );
		$this->assertStringNotContainsString( 'data-ffb-widget', $html, 'Kein Kalender, wenn es zu spaet ist.' );
	}

	public function test_absage_seite_der_betreiberin_sagt_beim_oeffnen_nichts_ab() {
		$this->type();
		$this->db->booking = $this->booking(
			array(
				'start_utc' => gmdate( 'Y-m-d H:i:s', time() + 86400 ),
				'end_utc'   => gmdate( 'Y-m-d H:i:s', time() + 88200 ),
			)
		);
		$html = FFBooking_Shortcode::render_operator_cancel( str_repeat( 'cd', 24 ) );

		$this->assertStringContainsString( 'Message to Maria (optional)', $html );
		$this->assertStringContainsString( 'data-ffb-operator-confirm', $html );
		$this->assertSame( array(), $this->db->updates, 'Nur Anzeigen, keine Aenderung.' );
	}

	/* ---------- Absage und Sequenz ---------- */

	public function test_absage_durch_betreiberin() {
		$this->type();
		$this->db->booking = $this->booking();

		$this->assertTrue( FFBooking_Bookings::cancel( 5, true, 'operator', "Ich bin krank.\nMelde dich gern." ) );

		$update = $this->db->updates[0];
		$this->assertSame( 'cancelled', $update['data']['status'] );
		$this->assertSame( 'operator', $update['data']['cancelled_by'] );
		$this->assertSame( "Ich bin krank.\nMelde dich gern.", $update['data']['cancel_message'] );
		$this->assertSame( 'confirmed', $update['where']['status'], 'Nur eine bestaetigte Buchung wird abgesagt.' );

		$this->assertNotEmpty( preg_grep( '/ics_sequence = ics_sequence \+ 1/', $this->db->queries ), 'SEQUENCE steigt vor der Absage-Mail.' );

		$to = array_column( $GLOBALS['ffbooking_test_mails'], 'to' );
		$this->assertContains( 'maria@kundin.example', $to );
		$this->assertNotContains( 'fine@example.com', $to, 'Keine Absage-Mail an die Betreiber*in selbst.' );

		$last = end( $GLOBALS['ffbooking_test_actions'] );
		$this->assertSame( 'ffbooking_booking_cancelled', $last[0] );
		$this->assertSame( 'operator', $last[1][1] );
	}

	public function test_absage_durch_endkundin_meldet_sich_bei_der_betreiberin() {
		$this->type();
		$this->db->booking = $this->booking();

		$this->assertTrue( FFBooking_Bookings::cancel( 5, true, 'client', 'wird ignoriert' ) );
		$this->assertSame( '', $this->db->updates[0]['data']['cancel_message'], 'Nur die Betreiber*in schreibt eine Nachricht.' );
		$this->assertContains( 'fine@example.com', array_column( $GLOBALS['ffbooking_test_mails'], 'to' ) );

		$last = end( $GLOBALS['ffbooking_test_actions'] );
		$this->assertSame( array( 'ffbooking_booking_cancelled', 'client' ), array( $last[0], $last[1][1] ) );
	}

	public function test_doppelte_absage_schickt_nichts() {
		$this->type();
		$this->db->booking       = $this->booking();
		$this->db->update_result = 0;

		$this->assertFalse( FFBooking_Bookings::cancel( 5, true, 'operator' ) );
		$this->assertSame( array(), $GLOBALS['ffbooking_test_mails'] );
		$this->assertSame( array(), $GLOBALS['ffbooking_test_actions'] );
	}

	public function test_verschieben_speichert_alten_termin_und_erhoeht_die_sequenz() {
		$type              = $this->type();
		$this->db->booking = $this->booking();
		$start             = new DateTimeImmutable( '2026-11-02 09:15:00', new DateTimeZone( 'UTC' ) );

		$moved = FFBooking_Bookings::reschedule( $this->booking(), $type, $start, array( 'Worum geht es?' => 'Geheime Antwort zur Website' ) );
		$this->assertIsArray( $moved );

		$conflict = preg_grep( '/SELECT COUNT\(\*\).*id <> \'?5/', $this->db->queries );
		$this->assertNotEmpty( $conflict, 'Die eigene Buchung zaehlt bei der Pruefung unter der Sperre nicht.' );

		$update = $this->db->updates[0]['data'];
		$this->assertSame( '2026-11-02 09:15:00', $update['start_utc'] );
		$this->assertSame( '2026-11-02 09:45:00', $update['end_utc'] );
		$this->assertSame(
			array(
				'start_utc'     => '2026-11-02 09:00:00',
				'end_utc'       => '2026-11-02 09:30:00',
				'event_type_id' => 1,
			),
			json_decode( $update['rescheduled_from'], true )
		);
		$this->assertNotEmpty( $update['rescheduled_at'] );
		$this->assertArrayHasKey( 'reminder_at', $update );
		$this->assertNotEmpty( preg_grep( '/ics_sequence = ics_sequence \+ 1/', $this->db->queries ) );

		$to = array_column( $GLOBALS['ffbooking_test_mails'], 'to' );
		$this->assertContains( 'maria@kundin.example', $to );
		$this->assertContains( 'fine@example.com', $to );

		$last = end( $GLOBALS['ffbooking_test_actions'] );
		$this->assertSame( 'ffbooking_booking_rescheduled', $last[0] );
		$this->assertSame( '2026-11-02 09:00:00', $last[1][1]['start_utc'], 'Zweites Argument ist die Buchung vor dem Verschieben.' );
	}

	public function test_alter_termin_aus_der_spalte() {
		$this->type();
		$booking = $this->booking( array( 'rescheduled_from' => FFBooking_Bookings::encode_previous( $this->booking() ) ) );

		$this->assertSame( '2026-11-02 09:00:00', FFBooking_Bookings::decode_previous( $booking )['start_utc'] );
		$this->assertSame( array(), FFBooking_Bookings::decode_previous( $this->booking( array( 'rescheduled_from' => 'kaputt' ) ) ) );

		$values = FFBooking_Placeholders::values( $booking, 'rescheduled' );
		$this->assertStringNotContainsString( '{', $values['alter_termin'], 'Kein JSON in der Mail.' );
		$this->assertNotSame( '', $values['alter_termin'] );
	}

	public function test_nachricht_wird_gesaeubert_und_gekuerzt() {
		$this->assertSame( 'Hallo', FFBooking_Bookings::clean_message( '  <b>Hallo</b> ' ) );
		$this->assertSame( 1000, mb_strlen( FFBooking_Bookings::clean_message( str_repeat( 'ä', 1500 ) ) ) );
	}
}
