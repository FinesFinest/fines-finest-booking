<?php
/**
 * Version 1.10, BP-75: Termin im Backend selbst eintragen.
 *
 * @package FinesFinestBooking
 */

use PHPUnit\Framework\Attributes\DataProvider;

require_once __DIR__ . '/HistoryTest.php';

if ( ! function_exists( 'current_user_can' ) ) {
	function current_user_can( $cap ) {
		return ! empty( $GLOBALS['ffbooking_test_can'] );
	}
}
if ( ! function_exists( 'get_current_user_id' ) ) {
	function get_current_user_id() {
		return isset( $GLOBALS['ffbooking_test_user_id'] ) ? (int) $GLOBALS['ffbooking_test_user_id'] : 1;
	}
}
if ( ! function_exists( 'check_admin_referer' ) ) {
	/**
	 * Wie WordPress: Ohne gueltiges Nonce endet der Aufruf, hier mit einer Ausnahme.
	 */
	function check_admin_referer( $action ) {
		if ( ! isset( $_POST['_wpnonce'] ) || 'gut-' . $action !== $_POST['_wpnonce'] ) {
			throw new RuntimeException( 'nonce' );
		}
		return 1;
	}
}
if ( ! function_exists( 'wp_nonce_field' ) ) {
	function wp_nonce_field( $action ) {
		echo '<input type="hidden" name="_wpnonce" value="gut-' . esc_attr( $action ) . '">';
	}
}
if ( ! function_exists( 'wp_safe_redirect' ) ) {
	/**
	 * Wirft, damit der Test das exit dahinter nicht erreicht.
	 */
	function wp_safe_redirect( $url ) {
		throw new RuntimeException( 'redirect ' . $url );
	}
}

class ManualAdminTest extends FFBooking_Nachpruefung_Test_Case {

	protected function setUp(): void {
		parent::setUp();
		$this->db        = new FFBooking_History_Wpdb();
		$GLOBALS['wpdb'] = $this->db;
		$this->type();
		// Ein fester Zeitpunkt: Sonntag, 1. Maerz 2026, 13 Uhr in Berlin.
		$GLOBALS['ffbooking_test_now'] = $this->utc( '2026-03-01 12:00:00' );
		update_option( FFBooking_Google::OPTION, array() );
		unset( $GLOBALS['ffbooking_test_settings']['brevo_api_key'] );
		$GLOBALS['ffbooking_test_can'] = true;
	}

	protected function tearDown(): void {
		unset( $GLOBALS['ffbooking_test_can'], $GLOBALS['ffbooking_test_mail_fail'], $GLOBALS['ffbooking_test_upload_basedir'] );
		$_POST = array();
		unset( $_SERVER['REQUEST_METHOD'] );
		parent::tearDown();
	}

	private function post( array $fields = array() ) {
		return array_merge(
			array(
				'ffb_manual'     => '1',
				'ffb_do'         => 'save',
				'ffb_type'       => '1',
				'ffb_shown_type' => '1',
				'ffb_date'       => '2026-03-04',
				'ffb_time'       => '10:00',
				'ffb_name'       => 'Maria Muster',
				'ffb_email'      => 'maria@kundin.example',
				'ffb_send'       => '1',
			),
			$fields
		);
	}

	private function send( array $fields = array() ) {
		return FFBooking_Manual_Admin::process( FFBooking_Manual_Admin::read_values( $this->post( $fields ) ) );
	}

	/**
	 * Zweiter Schritt: "Trotzdem eintragen" mit dem, was die Seite nach den Warnungen mitschickt.
	 */
	private function anyway( array $result, array $fields = array() ) {
		$values = $result['values'];
		$event  = FFBooking_Event_Types::get( $values['type'] );
		$start  = FFBooking_Manual_Admin::resolve_start( $values['date'], $values['time'], $values['fold'] );
		$seen   = implode( ',', array_keys( $result['warnings'] ) );

		return $this->send(
			array_merge(
				array(
					'ffb_do'   => 'anyway',
					'ffb_seen' => $seen,
					'ffb_sig'  => FFBooking_Manual_Admin::signature( $event, $start, $seen ),
				),
				$fields
			)
		);
	}

	private function seed( $status, $start, $end, array $extra = array() ) {
		$this->db->put(
			array_merge(
				$this->row(
					array(
						'id'        => (string) ( count( $this->db->rows ) + 1 ),
						'status'    => $status,
						'start_utc' => $start,
						'end_utc'   => $end,
						'email'     => 'andere@kundin.example',
					)
				),
				$extra
			)
		);
	}

	private function codes( array $result ) {
		return array_keys( $result['warnings'] );
	}

	public function test_eintrag_gilt_sofort_ohne_einwilligung_und_ohne_meldung_an_die_betreiberin() {
		$this->type( array( 'requires_approval' => '1' ) );
		$result = $this->send();

		$this->assertSame( array( 'notice' => 'manual_sent' ), $result );
		$row = $this->db->rows[1];
		$this->assertSame( 'confirmed', $row['status'] );
		$this->assertNull( $row['consent_at'] );
		$this->assertNull( $row['hold_until'] );
		$this->assertSame( '1', $row['created_by'] );
		$this->assertSame( '2026-03-04 09:00:00', $row['start_utc'] );
		$this->assertSame( 'Entered by hand', $row['source'] );
		$this->assertSame( array( 'maria@kundin.example' ), array_column( $GLOBALS['ffbooking_test_mails'], 'to' ) );
		$this->assertSame( 'added', $this->db->history[0]['event'] );
		$this->assertSame( array(), $this->calls(), 'Weder Google noch Brevo.' );
	}

	public function test_ohne_kaestchen_keine_mail() {
		$result = $this->send( array( 'ffb_send' => '' ) );

		$this->assertSame( array( 'notice' => 'manual_none' ), $result );
		$this->assertSame( array(), $GLOBALS['ffbooking_test_mails'] );
	}

	public function test_gescheiterte_mail_steht_in_der_meldung() {
		$GLOBALS['ffbooking_test_mail_fail'] = true;

		$this->assertSame( array( 'notice' => 'manual_failed' ), $this->send() );
		$this->assertCount( 1, $this->db->rows );
	}

	public function test_alle_meldungen_sind_angemeldet() {
		$map = FFBooking_Manual_Admin::notices( array() );
		foreach ( array( 'sent', 'none', 'failed', 'unknown' ) as $mail ) {
			$this->assertArrayHasKey( 'manual_' . $mail, $map );
			$this->assertArrayHasKey( 'manual_' . $mail . '_google', $map );
		}
		$this->assertArrayHasKey( 'manual_exists', $map );
	}

	public static function overlaps() {
		return array(
			'bestaetigt, gleich'   => array( 'confirmed', '09:00:00', '09:30:00', array() ),
			'bestaetigt, halb'     => array( 'confirmed', '09:15:00', '09:45:00', array() ),
			'offene Anfrage'       => array( 'pending', '08:45:00', '09:15:00', array( 'hold_until' => '2026-03-03 00:00:00' ) ),
		);
	}

	#[DataProvider( 'overlaps' )]
	public function test_ueberschneidung_geht_nie_auch_nicht_mit_trotzdem( $status, $from, $to, $extra ) {
		$this->seed( $status, '2026-03-04 ' . $from, '2026-03-04 ' . $to, $extra );

		$result = $this->send();
		$this->assertCount( 1, $result['errors'] );
		$this->assertSame( array(), $result['warnings'] );

		$start = FFBooking_Manual_Admin::resolve_start( '2026-03-04', '10:00' );
		$seen  = 'hours,notice,limit,buffer,google,google_down,blackout';
		$again = $this->send(
			array(
				'ffb_do'   => 'anyway',
				'ffb_seen' => $seen,
				'ffb_sig'  => FFBooking_Manual_Admin::signature( $this->type(), $start, $seen ),
			)
		);
		$this->assertCount( 1, $again['errors'] );
		$this->assertCount( 1, $this->db->rows );
		$this->assertSame( array(), $GLOBALS['ffbooking_test_mails'] );
	}

	public function test_abgelaufene_anfrage_und_absage_blockieren_nicht() {
		$this->seed( 'pending', '2026-03-04 09:00:00', '2026-03-04 09:30:00', array( 'hold_until' => '2026-03-01 00:00:00' ) );
		$this->seed( 'cancelled', '2026-03-04 09:00:00', '2026-03-04 09:30:00' );

		$this->assertSame( array( 'notice' => 'manual_sent' ), $this->send() );
	}

	public function test_vergangenheit_geht_nicht() {
		$result = $this->send( array( 'ffb_date' => '2026-02-27' ) );

		$this->assertSame( array( 'This time is in the past.' ), $result['errors'] );
		$this->assertCount( 0, $this->db->rows );
	}

	private function assert_warns_then_saves( $code, array $fields = array() ) {
		$before = count( $this->db->rows );
		$result = $this->send( $fields );

		$this->assertContains( $code, $this->codes( $result ) );
		$this->assertCount( $before, $this->db->rows, 'Ohne Bestaetigung wird nichts gespeichert.' );
		$this->assertSame( 'Maria Muster', $result['values']['name'], 'Die Eingaben bleiben.' );

		$this->assertArrayHasKey( 'notice', $this->anyway( $result, $fields ) );
		$this->assertCount( $before + 1, $this->db->rows );
	}

	public function test_warnung_ausserhalb_der_buchungszeiten() {
		$this->assert_warns_then_saves( 'hours', array( 'ffb_time' => '19:00' ) );
	}

	public function test_warnung_gesperrter_tag() {
		$GLOBALS['ffbooking_test_settings']['global_blackouts'] = '2026-03-04';
		$this->assert_warns_then_saves( 'blackout' );
	}

	public function test_warnung_vorlaufzeit() {
		$this->type( array( 'min_notice' => '10000' ) );
		$this->assert_warns_then_saves( 'notice' );
	}

	public function test_warnung_tageslimit() {
		$this->type( array( 'daily_limit' => '1' ) );
		$this->seed( 'confirmed', '2026-03-04 13:00:00', '2026-03-04 13:30:00' );
		$this->assert_warns_then_saves( 'limit' );
	}

	public function test_warnung_puffer() {
		$this->type( array( 'buffer_before' => '30' ) );
		$this->seed( 'confirmed', '2026-03-04 08:30:00', '2026-03-04 08:50:00' );
		$this->assert_warns_then_saves( 'buffer' );
	}

	public function test_warnung_google_eintrag() {
		$this->connect();
		$busy = array( 200, array( 'calendars' => array( self::CALENDAR => array( 'busy' => array( array( 'start' => '2026-03-04T09:00:00Z', 'end' => '2026-03-04T10:00:00Z' ) ) ) ) ) );
		$GLOBALS['ffbooking_test_http'] = array(
			$busy,
			$busy,
			array( 200, array( 'id' => 'g1', 'hangoutLink' => 'https://meet.google.com/abc-defg-hij' ) ),
		);

		$this->assert_warns_then_saves( 'google' );
	}

	public function test_google_antwortet_nicht_warnt_und_meldet_den_fehlenden_eintrag() {
		$this->connect();
		$GLOBALS['ffbooking_test_http'] = array( $this->down(), $this->down(), $this->down(), $this->down() );

		$result = $this->send();
		$this->assertSame( array( 'google_down' ), $this->codes( $result ) );
		$this->assertCount( 0, $this->db->rows );

		$this->assertSame( array( 'notice' => 'manual_sent_google' ), $this->anyway( $result ) );
		$this->assertCount( 1, $this->db->rows );
	}

	public function test_trotzdem_gilt_nur_fuer_die_gepruefte_zeit_und_terminart() {
		$result = $this->send( array( 'ffb_time' => '19:00' ) );
		$seen   = implode( ',', $this->codes( $result ) );
		$sig    = FFBooking_Manual_Admin::signature( $this->type(), FFBooking_Manual_Admin::resolve_start( '2026-03-04', '19:00' ), $seen );
		$fields = array(
			'ffb_do'   => 'anyway',
			'ffb_seen' => $seen,
			'ffb_sig'  => $sig,
		);

		$other_time = $this->send( array_merge( $fields, array( 'ffb_time' => '20:00' ) ) );
		$this->assertContains( 'hours', $this->codes( $other_time ) );

		$this->db->types[2] = array_merge( $this->db->types[1], array( 'id' => '2', 'slug' => 'zweite' ) );
		$other_type         = $this->send( array_merge( $fields, array( 'ffb_time' => '19:00', 'ffb_type' => '2' ) ) );
		$this->assertContains( 'hours', $this->codes( $other_type ) );

		$forged = $this->send( array_merge( $fields, array( 'ffb_time' => '19:00', 'ffb_sig' => 'x' ) ) );
		$this->assertContains( 'hours', $this->codes( $forged ) );
		$this->assertCount( 0, $this->db->rows );
	}

	public function test_neue_warnung_nach_der_bestaetigung_fragt_noch_einmal() {
		$result = $this->send( array( 'ffb_time' => '19:00' ) );
		$this->seed( 'confirmed', '2026-03-04 18:30:00', '2026-03-04 18:40:00' );
		$this->type( array( 'buffer_before' => '30' ) );

		$again = $this->anyway( $result, array( 'ffb_time' => '19:00' ) );
		$this->assertContains( 'buffer', $this->codes( $again ) );
		$this->assertCount( 1, $this->db->rows );
	}

	public function test_doppeltes_absenden_ergibt_einen_termin() {
		$this->type( array( 'daily_limit' => '1', 'buffer_after' => '30' ) );

		$this->assertSame( array( 'notice' => 'manual_sent' ), $this->send() );
		$this->assertSame( array( 'notice' => 'manual_exists' ), $this->send( array( 'ffb_email' => 'Maria@Kundin.example' ) ) );
		$this->assertCount( 1, $this->db->rows );
		$this->assertCount( 1, $GLOBALS['ffbooking_test_mails'] );
	}

	public function test_doppeltes_absenden_waehrend_der_erste_noch_speichert() {
		// Der erste Aufruf speichert, nachdem der zweite schon geprueft hat und auf die Sperre wartet.
		$this->db->on_lock = function ( $db ) {
			$start = FFBooking_Manual_Admin::resolve_start( '2026-03-04', '10:00' );
			$this->seed( 'confirmed', $start->format( 'Y-m-d H:i:s' ), '2026-03-04 09:30:00', array( 'email' => 'maria@kundin.example', 'created_by' => '1' ) );
		};

		$this->assertSame( array( 'notice' => 'manual_exists' ), $this->send() );
		$this->assertCount( 1, $this->db->rows );
	}

	public function test_online_buchung_derselben_person_ist_eine_ueberschneidung() {
		$this->seed( 'confirmed', '2026-03-04 09:00:00', '2026-03-04 09:30:00', array( 'email' => 'maria@kundin.example', 'created_by' => '0' ) );

		$this->assertCount( 1, $this->send()['errors'] );
	}

	private function form( array $fields = array() ) {
		$state = new ReflectionProperty( 'FFBooking_Manual_Admin', 'state' );
		$state->setAccessible( true );
		$state->setValue( null, $fields ? $this->send( $fields ) : null );
		ob_start();
		FFBooking_Manual_Admin::page();
		$html = (string) ob_get_clean();
		$state->setValue( null, null );

		return $html;
	}

	/**
	 * C5: Pflichtfelder, Dauer, Hinweise nur, wo sie stimmen.
	 */
	public function test_formular_kennzeichnet_pflichtfelder_und_nennt_die_dauer() {
		$html = $this->form();
		foreach ( array( 'date', 'time', 'name', 'email' ) as $field ) {
			$this->assertMatchesRegularExpression( '#<label for="ffb-' . $field . '">[^<]+ <span class="ffb-required" aria-hidden="true">\*</span></label>#', $html, $field );
		}
		$this->assertStringNotContainsString( '<label for="ffb-phone">Phone <span', $html );
		$this->assertStringContainsString( ', 30 min', $html );
		$this->assertStringContainsString( 'The confirmation and the reminder go to this address.', $html );
		$this->assertStringNotContainsString( 'You can pick a free time above', $html, 'Noch keine Zeiten geladen.' );
		$this->assertStringNotContainsString( 'Google', $html, 'Google ist nicht verbunden.' );

		$html = $this->form( array( 'ffb_do' => 'show' ) );
		$this->assertStringContainsString( 'name="ffb_pick"', $html );
		$this->assertStringContainsString( 'You can pick a free time above', $html );
	}

	/**
	 * C12: Warnungen nennen die Zahl, um die es geht.
	 */
	public function test_warnungen_mit_zahlen() {
		$this->type( array( 'min_notice' => '10080', 'daily_limit' => '1' ) );
		$this->seed( 'confirmed', '2026-03-04 14:00:00', '2026-03-04 14:30:00' );
		$warnings = $this->send()['warnings'];
		$this->assertStringContainsString( 'minimum notice of 7 days.', $warnings['notice'] );
		$this->assertStringContainsString( 'daily limit of 1 appointment ', $warnings['limit'] );
		$this->assertSame( array( '1 day', '36 hours', '90 minutes' ), array_map( array( 'FFBooking_Manual_Admin', 'span_text' ), array( 1440, 2160, 90 ) ) );
	}

	public function test_brevo_nur_mit_kaestchen() {
		$GLOBALS['ffbooking_test_settings']['brevo_api_key'] = 'xkeysib-test';
		$this->send( array( 'ffb_send' => '' ) );
		$this->assertSame( array(), $this->calls() );

		$GLOBALS['ffbooking_test_http'] = array( array( 201, array( 'id' => 1 ) ) );
		$this->send( array( 'ffb_send' => '', 'ffb_brevo' => '1', 'ffb_time' => '11:00' ) );
		$this->assertCount( 1, $this->calls() );
		$this->assertStringContainsString( '/contacts', $this->calls()[0]['url'] );
	}

	/**
	 * Verschiebt die Person den Termin spaeter selbst, bleibt die Notiz intern und Brevo bekommt keinen neuen Kontakt.
	 */
	public function test_verschieben_haelt_die_notiz_intern_und_legt_keinen_brevo_kontakt_an() {
		$GLOBALS['ffbooking_test_settings']['brevo_api_key'] = 'xkeysib-test';
		$this->send( array( 'ffb_send' => '', 'ffb_note' => 'GEHEIM' ) );
		$booking = $this->db->rows[1];
		$this->assertStringNotContainsString( 'GEHEIM', FFBooking_Google::build_description( $booking ) );
		$this->assertStringContainsString( 'Anliegen: Website', FFBooking_Google::build_description( array( 'answers' => array( 'Anliegen' => 'Website' ) ) ) );

		$moved = FFBooking_Bookings::reschedule( $booking, FFBooking_Event_Types::get( 1 ), new DateTimeImmutable( '2026-03-05 09:00:00', new DateTimeZone( 'UTC' ) ), FFBooking_Bookings::merge_answers( $booking, FFBooking_Event_Types::get( 1 ), array() ) );
		$this->assertIsArray( $moved );
		$this->assertStringContainsString( 'GEHEIM', $moved['answers'] );
		$this->assertNotSame( array(), $GLOBALS['ffbooking_test_mails'], 'Verschoben, auch an die Betreiber*in.' );
		$this->assertStringNotContainsString( 'GEHEIM', json_encode( $GLOBALS['ffbooking_test_mails'] ) );
		$this->assertSame( 'Anliegen: Website', FFBooking_Placeholders::answers_text( array( 'Anliegen' => 'Website', FFBooking_Manual_Admin::note_label() => 'GEHEIM' ) ) );
		$this->assertSame( array(), $this->calls(), 'Ohne Haken geht nichts an Brevo, auch keine Adresse per PUT.' );
	}

	/**
	 * A3: Der Haken steht an der Buchung. Ohne ihn erfaehrt Brevo auf keinem Weg etwas zum Kontakt.
	 */
	public function test_ohne_haken_geht_bei_absage_und_ueber_andere_termine_nichts_an_brevo() {
		$GLOBALS['ffbooking_test_settings']['brevo_api_key'] = 'xkeysib-test';
		$this->send( array( 'ffb_send' => '' ) );
		$manual = $this->db->rows[1];
		$this->assertSame( '1', $manual['brevo_off'] );

		$this->assertFalse( FFBooking_Brevo::wants_contact( $manual ) );
		$this->assertTrue( FFBooking_Brevo::upsert_contact( $manual, FFBooking_Event_Types::get( 1 ) ) );
		$this->assertTrue( FFBooking_Brevo::refresh_status( 'maria@kundin.example', $manual ) );
		FFBooking_Brevo_Mails::on_cancelled( array_merge( $manual, array( 'status' => 'cancelled' ) ) );
		$this->assertSame( array(), $this->calls() );

		// Eine andere Buchung derselben Person ueber die Website: Der eigene Eintrag kommt darin nicht vor.
		$next = new ReflectionMethod( 'FFBooking_Brevo', 'next_open' );
		$next->setAccessible( true );
		$this->assertNull( $next->invoke( null, 'maria@kundin.example' ) );
	}

	public function test_mit_haken_wie_eine_normale_buchung() {
		$GLOBALS['ffbooking_test_settings']['brevo_api_key'] = 'xkeysib-test';
		$GLOBALS['ffbooking_test_http']                      = array( array( 201, array( 'id' => 1 ) ), array( 204, null ), array( 204, null ) );
		$this->send( array( 'ffb_send' => '', 'ffb_brevo' => '1' ) );
		$booking = $this->db->rows[1];
		$this->assertSame( '0', $booking['brevo_off'] );
		$this->assertCount( 1, $this->calls() );

		$moved = FFBooking_Bookings::reschedule( $booking, FFBooking_Event_Types::get( 1 ), new DateTimeImmutable( '2026-03-05 09:00:00', new DateTimeZone( 'UTC' ) ), FFBooking_Bookings::merge_answers( $booking, FFBooking_Event_Types::get( 1 ), array() ) );
		$this->assertIsArray( $moved );
		$this->assertCount( 2, $this->calls(), 'Genau ein Aufruf beim Verschieben.' );
		$this->assertStringContainsString( '/contacts', $this->calls()[1]['url'] );
	}

	public function test_notiz_bleibt_beim_wechsel_der_terminart() {
		$note   = FFBooking_Manual_Admin::note_label();
		$merged = FFBooking_Bookings::merge_answers(
			array( 'event_type_id' => 1, 'answers' => array( 'Alte Frage' => 'x', $note => 'GEHEIM' ) ),
			array( 'id' => 2, 'questions' => array() ),
			array()
		);
		$this->assertSame( array( $note => 'GEHEIM' ), $merged );
	}

	public function test_notiz_steht_an_der_buchung_aber_nicht_bei_google_und_nicht_in_der_mail() {
		$this->type( array( 'questions' => json_encode( array( array( 'label' => 'Anliegen', 'type' => 'text', 'required' => true ) ) ) ) );
		$this->connect();
		$GLOBALS['ffbooking_test_http'] = array(
			$this->free(),
			array( 200, array( 'id' => 'g1', 'hangoutLink' => 'https://meet.google.com/abc-defg-hij' ) ),
		);

		$result = $this->send( array( 'ffb_note' => "Ruft wegen Relaunch an\nGEHEIM" ) );

		$this->assertSame( array( 'notice' => 'manual_sent' ), $result, 'Die leere Pflichtfrage haelt nichts auf.' );
		$answers = json_decode( $this->db->rows[1]['answers'], true );
		$this->assertSame( "Ruft wegen Relaunch an\nGEHEIM", $answers[ FFBooking_Manual_Admin::note_label() ] );
		$this->assertStringNotContainsString( 'GEHEIM', json_encode( $this->calls() ) );
		$this->assertStringNotContainsString( 'GEHEIM', json_encode( $GLOBALS['ffbooking_test_mails'] ) );
	}

	public function test_antworten_werden_bereinigt_gespeichert() {
		$this->type( array( 'questions' => json_encode( array( array( 'label' => 'Anliegen', 'type' => 'text', 'key' => 'anliegen' ) ) ) ) );
		$this->send( array( 'ffb_q' => array( 'anliegen' => '<script>x</script>Neue Website' ) ) );

		$this->assertSame( array( 'Anliegen' => 'xNeue Website' ), json_decode( $this->db->rows[1]['answers'], true ) );
	}

	public function test_gewechselte_terminart_zeigt_erst_ihre_fragen() {
		$this->type( array( 'questions' => json_encode( array( array( 'label' => 'Anliegen', 'type' => 'text' ) ) ) ) );

		$result = $this->send( array( 'ffb_shown_type' => '9' ) );
		$this->assertCount( 1, $result['errors'] );
		$this->assertCount( 0, $this->db->rows );
	}

	public function test_abgeschaltete_terminart_ist_waehlbar() {
		$this->type( array( 'active' => '0' ) );
		$this->assertSame( array( 'notice' => 'manual_sent' ), $this->send() );
	}

	public function test_fehlende_angaben() {
		$result = $this->send( array( 'ffb_name' => 'M', 'ffb_email' => 'keine', 'ffb_time' => '' ) );
		$this->assertCount( 3, $result['errors'] );
		$this->assertCount( 0, $this->db->rows );
	}

	public function test_sommer_und_winterzeit() {
		$utc = static function ( $result ) {
			return is_wp_error( $result ) ? $result->get_error_code() : $result->format( 'Y-m-d H:i' );
		};

		$this->assertSame( '2026-01-15 09:00', $utc( FFBooking_Manual_Admin::resolve_start( '2026-01-15', '10:00' ) ) );
		$this->assertSame( '2026-07-15 08:00', $utc( FFBooking_Manual_Admin::resolve_start( '2026-07-15', '10:00' ) ) );
		// 29. Maerz 2026: 2 Uhr wird 3 Uhr.
		$this->assertSame( 'ffbooking_gap', $utc( FFBooking_Manual_Admin::resolve_start( '2026-03-29', '02:30' ) ) );
		$this->assertSame( '2026-03-29 00:59', $utc( FFBooking_Manual_Admin::resolve_start( '2026-03-29', '01:59' ) ) );
		$this->assertSame( '2026-03-29 01:00', $utc( FFBooking_Manual_Admin::resolve_start( '2026-03-29', '03:00' ) ) );
		// 25. Oktober 2026: 3 Uhr wird 2 Uhr.
		$this->assertSame( 'ffbooking_double', $utc( FFBooking_Manual_Admin::resolve_start( '2026-10-25', '02:30' ) ) );
		$this->assertSame( '2026-10-25 00:30', $utc( FFBooking_Manual_Admin::resolve_start( '2026-10-25', '02:30', 'first' ) ) );
		$this->assertSame( '2026-10-25 01:30', $utc( FFBooking_Manual_Admin::resolve_start( '2026-10-25', '02:30', 'second' ) ) );
		$this->assertSame( 'ffbooking_date', $utc( FFBooking_Manual_Admin::resolve_start( '2026-02-30', '10:00' ) ) );
	}

	public function test_doppelte_uhrzeit_fragt_nach() {
		$result = $this->send( array( 'ffb_date' => '2026-10-25', 'ffb_time' => '02:30' ) );
		$this->assertCount( 1, $result['errors'] );

		$html = $this->render( $result );
		$this->assertStringContainsString( 'name="ffb_fold" value="second"', $html );
	}

	/**
	 * Seite mit dem Stand nach dem Absenden.
	 */
	private function render( $state ) {
		$property = new ReflectionProperty( FFBooking_Manual_Admin::class, 'state' );
		$property->setAccessible( true );
		$property->setValue( null, $state );
		ob_start();
		FFBooking_Manual_Admin::page();
		$html = ob_get_clean();
		$property->setValue( null, null );

		return $html;
	}

	public function test_seite_maskiert_eingaben_und_zeigt_brevo_nur_eingerichtet() {
		$result = $this->send( array( 'ffb_time' => '19:00', 'ffb_name' => 'Ma"ria <b>', 'ffb_note' => '</textarea><i>' ) );
		$html   = $this->render( $result );

		$this->assertStringContainsString( 'value="Ma&quot;ria"', $html );
		$this->assertStringNotContainsString( '</textarea><i>', $html );
		$this->assertStringContainsString( 'value="anyway"', $html );
		$this->assertStringContainsString( 'page=ffbooking-add#ffb-warnings"', $html, 'Nach dem Absenden springt die Seite zu den Warnungen.' );
		$this->assertStringContainsString( 'id="ffb-warnings"', $html );
		$this->assertStringNotContainsString( 'ffb_brevo', $html );

		$GLOBALS['ffbooking_test_settings']['brevo_api_key'] = 'xkeysib-test';
		$html = $this->render( null );
		$this->assertMatchesRegularExpression( '/name="ffb_brevo" value="1" ?>/', $html, 'Ab Werk ohne Haken.' );
		$this->assertStringContainsString( "name=\"ffb_send\" value=\"1\"  checked='checked'", $html );
	}

	public function test_freie_zeiten_nur_zum_gewaehlten_tag() {
		$html = $this->render( $this->send( array( 'ffb_do' => 'show' ) ) );
		$this->assertStringContainsString( 'name="ffb_pick" value="09:00"', $html );

		$past = $this->render( $this->send( array( 'ffb_do' => 'show', 'ffb_date' => '2026-02-20' ) ) );
		$this->assertStringNotContainsString( 'name="ffb_pick"', $past );
	}

	public function test_vorschlag_fuellt_die_uhrzeit_ohne_zu_speichern() {
		$result = $this->send( array( 'ffb_pick' => '14:30', 'ffb_do' => '' ) );

		$this->assertSame( '14:30', $result['values']['time'] );
		$this->assertCount( 0, $this->db->rows );
	}

	private function submit( $nonce ) {
		$_SERVER['REQUEST_METHOD'] = 'POST';
		$_POST                     = array_merge( $this->post(), array( '_wpnonce' => $nonce ) );
		FFBooking_Manual_Admin::handle();
	}

	public function test_ohne_recht_passiert_nichts() {
		$GLOBALS['ffbooking_test_can'] = false;
		$this->submit( 'gut-' . FFBooking_Manual_Admin::NONCE );

		$this->assertCount( 0, $this->db->rows );
		ob_start();
		FFBooking_Manual_Admin::page();
		FFBooking_Manual_Admin::button();
		$this->assertSame( '', ob_get_clean() );
	}

	public function test_ohne_nonce_passiert_nichts() {
		try {
			$this->submit( 'falsch' );
			$this->fail();
		} catch ( RuntimeException $e ) {
			$this->assertSame( 'nonce', $e->getMessage() );
		}
		$this->assertCount( 0, $this->db->rows );
	}

	public function test_mit_recht_und_nonce_wird_weitergeleitet() {
		try {
			$this->submit( 'gut-' . FFBooking_Manual_Admin::NONCE );
			$this->fail();
		} catch ( RuntimeException $e ) {
			$this->assertStringEndsWith( 'admin.php?page=ffbooking-bookings&ffbooking_notice=manual_sent', $e->getMessage() );
		}
		$this->assertCount( 1, $this->db->rows );
	}
}
