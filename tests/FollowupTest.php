<?php
/**
 * Version 1.10, BP-74: Mail nach dem Termin. Ab Werk aus, Planung, Versand, Abschalten je Termin.
 *
 * @package FinesFinestBooking
 */

use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;

require_once __DIR__ . '/HistoryTest.php';

if ( ! defined( 'FFBOOKING_DB_VERSION' ) ) {
	define( 'FFBOOKING_DB_VERSION', 6 );
}

/**
 * Buchungen im Speicher, dazu eine Stelle zwischen Lesen und Beanspruchen fuer zwei gleichzeitige Laeufe.
 */
class FFBooking_Followup_Wpdb extends FFBooking_History_Wpdb {

	/**
	 * Laeuft einmal, nachdem die faelligen Mails gelesen sind.
	 *
	 * @var callable|null
	 */
	public $after_due = null;

	public function get_results( $query, $output = null ) {
		// Die Erinnerung rechnet mit IN (...), das kann die Speicher-Datenbank nicht. Hier geht es nicht um sie.
		if ( false !== strpos( $query, 'reminder_state IN' ) ) {
			$this->queries[] = $query;
			return array();
		}
		$rows = parent::get_results( $query, $output );
		if ( null !== $this->after_due && false !== strpos( $query, "followup_state = 'open' AND followup_at IS NOT NULL" ) ) {
			$other           = $this->after_due;
			$this->after_due = null;
			$other();
		}

		return $rows;
	}
}

class FollowupTest extends FFBooking_Nachpruefung_Test_Case {

	const ON = '{"followup":{"send":"on"}}';

	protected function setUp(): void {
		parent::setUp();
		$this->db                                = new FFBooking_Followup_Wpdb();
		$GLOBALS['wpdb']                         = $this->db;
		$GLOBALS['ffbooking_test_hooks']         = array();
		$GLOBALS['ffbooking_test_transients']    = array();
		$GLOBALS['ffbooking_test_mails']         = array();
		update_option( 'ffbooking_db_version', FFBOOKING_DB_VERSION );
		update_option( FFBooking_Install::REVISION_OPTION, FFBooking_Install::SCHEMA_REVISION );
		update_option( FFBooking_Mail_Texts::OPTION, array() );
		update_option( FFBooking_Google::OPTION, array() );
		unset( $GLOBALS['ffbooking_test_settings']['brevo_api_key'] );
		$GLOBALS['ffbooking_test_settings']['booking_page_url'] = 'https://example.com/termin/';
		$this->type();
		FFBooking_Followup::init();
	}

	protected function tearDown(): void {
		unset( $GLOBALS['ffbooking_test_mail_fail'], $GLOBALS['ffbooking_test_now'] );
		parent::tearDown();
	}

	/*
	 * Helfer.
	 */

	private function on( array $overrides = array() ) {
		return $this->type( array_merge( array( 'mail_texts' => self::ON ), $overrides ) );
	}

	private function create( $days = 0, array $args = array() ) {
		return FFBooking_Bookings::create(
			FFBooking_Event_Types::get( 1 ),
			$this->start()->modify( '+' . $days . ' days' ),
			array(
				'name'    => 'Maria Muster',
				'email'   => 'maria@kundin.example',
				'phone'   => '',
				'answers' => array(),
				'consent' => true,
			),
			$args
		);
	}

	/**
	 * Gibt die aufgezeichneten Aktionen an das weiter, was sich in init() angemeldet hat, wie WordPress.
	 */
	private function fire() {
		$actions                           = (array) $GLOBALS['ffbooking_test_actions'];
		$GLOBALS['ffbooking_test_actions'] = array();
		foreach ( $actions as $action ) {
			foreach ( (array) ( $GLOBALS['ffbooking_test_hooks'][ $action[0] ] ?? array() ) as $callback ) {
				if ( is_array( $callback ) && 'FFBooking_Followup' === $callback[0] ) {
					call_user_func_array( $callback, $action[1] );
				}
			}
		}
	}

	/**
	 * Online gebucht: anlegen, abschliessen, Aktionen ausloesen.
	 */
	private function book( $days = 0 ) {
		$id = $this->create( $days );
		FFBooking_Bookings::complete( $this->db->rows[ $id ], FFBooking_Event_Types::get( 1 ) );
		$this->fire();
		$GLOBALS['ffbooking_test_mails'] = array();

		return $id;
	}

	private function at( $id ) {
		return $this->db->rows[ $id ]['followup_at'];
	}

	private function state( $id ) {
		return $this->db->rows[ $id ]['followup_state'];
	}

	/**
	 * Sendezeit, wie sie sein soll: Ende plus Minuten.
	 */
	private function due( $id, $minutes = 1440 ) {
		return gmdate( 'Y-m-d H:i:s', strtotime( $this->db->rows[ $id ]['end_utc'] . ' UTC' ) + 60 * $minutes );
	}

	private function jump( $id, $seconds = 60 ) {
		$GLOBALS['ffbooking_test_now'] = strtotime( $this->at( $id ) . ' UTC' ) + $seconds;
	}

	private function mails() {
		return $GLOBALS['ffbooking_test_mails'];
	}

	/*
	 * 1. Ab Werk aus.
	 */

	public function test_nach_dem_update_bekommt_niemand_eine_mail() {
		$this->assertFalse( FFBooking_Mail_Texts::enabled( 'followup' ) );
		$this->assertFalse( FFBooking_Mail_Texts::enabled( 'followup', FFBooking_Event_Types::get( 1 ) ) );
		foreach ( array( 'reminder', 'operator_new', 'operator_rescheduled', 'operator_cancellation', 'operator_withdrawn' ) as $key ) {
			$this->assertTrue( FFBooking_Mail_Texts::enabled( $key ), $key . ' bleibt ab Werk an.' );
		}
		$this->assertSame( 'off', FFBooking_Mails_Admin::card_state( 'followup', array(), false )[0] );
		$this->assertSame( array( 'on', 'On' ), FFBooking_Mails_Admin::card_state( 'followup', array( 'send' => true, 'intro' => 'Danke' ), false ) );
		$this->assertSame( 'inherit', FFBooking_Mails_Admin::card_state( 'followup', array(), true )[0] );
		$this->assertSame( 'standard', FFBooking_Mails_Admin::card_state( 'reminder', array(), false )[0] );

		// Bestandsbuchung aus der Zeit davor, vergangen und kuenftig.
		$old    = $this->book();
		$future = $this->book( 1 );
		$this->assertSame( array( '', '' ), array( $this->state( $old ), $this->state( $future ) ) );
		$this->assertNull( $this->at( $old ) );

		// Speichern von Einstellungen und Termintyp ohne Haken plant nichts.
		FFBooking_Mails_Admin::save_global( array( 'reminder' => array( 'send' => '1' ), 'followup' => array( 'send' => '0' ) ) );
		FFBooking_Mails_Admin::after_event_saved( 1 );
		$GLOBALS['ffbooking_test_now'] = time() + 30 * DAY_IN_SECONDS;
		FFBooking_Cron::send_reminders();

		$this->assertSame( array( '', '' ), array( $this->state( $old ), $this->state( $future ) ) );
		$this->assertSame( array(), $this->mails() );
	}

	/*
	 * 2. Planen.
	 */

	public function test_buchung_plant_ende_plus_zeit_des_termintyps() {
		$this->on();
		$id = $this->book();

		$this->assertSame( 'open', $this->state( $id ) );
		$this->assertSame( $this->due( $id ), $this->at( $id ) );

		$this->on( array( 'followup_minutes' => '120' ) );
		$second = $this->book( 1 );
		$this->assertSame( $this->due( $second, 120 ), $this->at( $second ) );
	}

	public function test_anfrage_bekommt_erst_nach_der_bestaetigung_eine() {
		$this->on( array( 'requires_approval' => '1', 'hold_hours' => '48' ) );
		$id = $this->create( 0, array( 'status' => 'pending' ) );

		// Weder die Aktion noch ein Abgleich noch der Dienst fassen eine Anfrage an.
		FFBooking_Followup::on_ready( $this->db->rows[ $id ], FFBooking_Event_Types::get( 1 ) );
		FFBooking_Followup::recalculate( 1 );
		$this->assertSame( '', $this->state( $id ) );

		// Selbst eine von Hand auf offen gesetzte Anfrage bekommt nie eine.
		$this->db->rows[ $id ]['followup_state'] = 'open';
		$this->db->rows[ $id ]['followup_at']    = gmdate( 'Y-m-d H:i:s', time() - 60 );
		foreach ( array( 'pending', 'declined', 'expired', 'withdrawn', 'cancelled' ) as $status ) {
			$this->db->rows[ $id ]['status'] = $status;
			FFBooking_Followup::send_due();
		}
		$this->assertSame( array(), $this->mails() );

		$this->db->rows[ $id ]['status']         = 'pending';
		$this->db->rows[ $id ]['followup_state'] = '';
		$this->db->rows[ $id ]['followup_at']    = null;
		$booking                                 = FFBooking_Bookings::confirm_pending( $id );
		FFBooking_Bookings::complete( $booking, FFBooking_Event_Types::get( 1 ) );
		$this->fire();
		$this->assertSame( array( 'open', $this->due( $id ) ), array( $this->state( $id ), $this->at( $id ) ) );
	}

	/*
	 * 3. Versand.
	 */

	public function test_dienst_verschickt_zur_faelligen_zeit_einmal() {
		$this->on();
		$id = $this->book();

		$this->jump( $id, -60 );
		FFBooking_Cron::send_reminders();
		$this->assertSame( array(), $this->mails(), 'Noch nicht faellig.' );

		$this->jump( $id );
		FFBooking_Cron::send_reminders();
		FFBooking_Cron::send_reminders();

		$this->assertCount( 1, $this->mails() );
		$this->assertSame( 'maria@kundin.example', $this->mails()[0]['to'] );
		$this->assertStringContainsString( 'Thank you: Erstgespräch', $this->mails()[0]['subject'] );
		$this->assertSame( 'sent', $this->state( $id ) );
		$this->assertSame( 'followup', json_decode( end( $this->db->history )['detail'], true )['mail'] );
	}

	/**
	 * B1: Steht die Sendezeit aus irgendeinem Grund vor dem Ende, geht nichts raus. Der Dienst plant neu.
	 */
	public function test_nie_solange_der_termin_nicht_vorbei_ist() {
		$this->on();
		$id   = $this->book();
		$want = $this->due( $id );

		foreach ( array( 60, 5 * DAY_IN_SECONDS ) as $late ) {
			$this->db->rows[ $id ]['followup_at'] = gmdate( 'Y-m-d H:i:s', time() - $late );
			FFBooking_Followup::send_due();
			$this->assertSame( array(), $this->mails() );
			$this->assertSame( array( 'open', $want ), array( $this->state( $id ), $this->at( $id ) ), 'Neu geplant, nicht erledigt.' );
		}

		$this->jump( $id );
		FFBooking_Followup::send_due();
		$this->assertCount( 1, $this->mails() );
	}

	public function test_zwei_gleichzeitige_laeufe_schicken_eine_mail() {
		$this->on();
		$id = $this->book();
		$this->jump( $id );

		$this->db->after_due = array( 'FFBooking_Followup', 'send_due' );
		FFBooking_Followup::send_due();

		$this->assertNull( $this->db->after_due, 'Der zweite Lauf lief zwischen Lesen und Senden.' );
		$this->assertCount( 1, $this->mails() );
		$this->assertSame( 'sent', $this->state( $id ) );
	}

	public function test_mehr_als_drei_tage_ueberfaellig_geht_nichts_raus() {
		$this->on();
		$late  = $this->book();
		$fresh = $this->book( 2 );

		// Der erste ist gut drei Tage ueberfaellig, der zweite gut einen.
		$this->jump( $late, 3 * DAY_IN_SECONDS + 60 );
		FFBooking_Followup::send_due();

		$this->assertCount( 1, $this->mails() );
		$this->assertSame( array( 'sent', 'sent' ), array( $this->state( $late ), $this->state( $fresh ) ) );
		$this->assertNotContains( 'followup', array_map( static function ( $row ) use ( $late ) {
			$detail = json_decode( (string) $row['detail'], true );
			return (int) $row['booking_id'] === $late && isset( $detail['mail'] ) ? $detail['mail'] : '';
		}, $this->db->history ) );
	}

	public function test_gescheiterte_mail_dreimal_dann_schluss() {
		$this->on();
		$id = $this->book();
		$this->jump( $id );
		$GLOBALS['ffbooking_test_mail_fail'] = true;

		FFBooking_Followup::send_due();
		$this->assertSame( 'open', $this->state( $id ), 'Der naechste Lauf versucht es wieder.' );
		FFBooking_Followup::send_due();
		FFBooking_Followup::send_due();
		$this->assertSame( 'sent', $this->state( $id ), 'Nach dem dritten Fehlschlag bleibt es dabei.' );
		$this->assertStringContainsString( 'could not be sent', $this->log_text() );

		unset( $GLOBALS['ffbooking_test_mail_fail'] );
		FFBooking_Followup::send_due();
		$this->assertSame( array(), $this->mails() );
	}

	/*
	 * 4. Verschieben, Absagen.
	 */

	public function test_verschieben_rechnet_neu() {
		$this->on();
		$id     = $this->book();
		$before = $this->at( $id );

		$moved = FFBooking_Bookings::reschedule( $this->db->rows[ $id ], FFBooking_Event_Types::get( 1 ), $this->start()->modify( '+4 days' ), array() );
		$this->assertIsArray( $moved );
		$this->fire();

		$this->assertNotSame( $before, $this->at( $id ) );
		$this->assertSame( $this->due( $id ), $this->at( $id ) );
		$this->assertSame( 'open', $this->state( $id ) );
	}

	public function test_absagen_schaltet_ab() {
		$this->on();
		$id = $this->book();

		$this->assertTrue( FFBooking_Bookings::cancel( $id, false, 'operator' ) );
		$this->fire();
		$this->assertSame( 'off', $this->state( $id ) );

		$GLOBALS['ffbooking_test_now'] = time() + 30 * DAY_IN_SECONDS;
		FFBooking_Followup::send_due();
		$this->assertSame( array(), $this->mails() );
	}

	/*
	 * 5. Je Termin abschalten.
	 */

	public function test_off_bleibt_off() {
		$this->on();
		$id = $this->book();
		$this->assertTrue( FFBooking_Followup::set_off( $id, true ) );
		$this->assertSame( 'off', $this->state( $id ) );

		FFBooking_Bookings::reschedule( $this->db->rows[ $id ], FFBooking_Event_Types::get( 1 ), $this->start()->modify( '+4 days' ), array() );
		$this->fire();
		$this->assertSame( 'off', $this->state( $id ), 'Nach dem Verschieben.' );

		$this->on( array( 'followup_minutes' => '60' ) );
		FFBooking_Followup::recalculate( 1 );
		$this->type();
		FFBooking_Followup::recalculate( 1 );
		$this->on();
		FFBooking_Followup::recalculate( 1 );
		$this->assertSame( 'off', $this->state( $id ), 'Nach geaenderter Einstellung.' );

		// Die Mails zum Verschieben zaehlen hier nicht.
		$GLOBALS['ffbooking_test_mails'] = array();
		$this->jump_past( $id );
		FFBooking_Followup::send_due();
		$this->assertSame( array(), $this->mails() );
	}

	private function jump_past( $id ) {
		$GLOBALS['ffbooking_test_now'] = strtotime( $this->db->rows[ $id ]['end_utc'] . ' UTC' ) + 2 * DAY_IN_SECONDS;
	}

	public function test_wieder_einschalten_nur_solange_die_zeit_nicht_vorbei_ist() {
		$this->on();
		$id = $this->book();
		FFBooking_Followup::set_off( $id, true );

		// Termin vorbei, Sendezeit noch nicht: geht.
		$GLOBALS['ffbooking_test_now'] = strtotime( $this->db->rows[ $id ]['end_utc'] . ' UTC' ) + 60;
		$this->assertTrue( FFBooking_Followup::set_off( $id, false ) );
		$this->assertSame( array( 'open', $this->due( $id ) ), array( $this->state( $id ), $this->at( $id ) ) );

		FFBooking_Followup::set_off( $id, true );
		$this->jump_past( $id );
		$this->assertFalse( FFBooking_Followup::set_off( $id, false ) );
		$this->assertSame( 'off', $this->state( $id ) );

		// Mail fuer den Termintyp aus: nichts einzuschalten.
		unset( $GLOBALS['ffbooking_test_now'] );
		$this->type();
		$this->assertFalse( FFBooking_Followup::set_off( $id, false ) );
	}

	/*
	 * 6. Einstellung aendern.
	 */

	public function test_einschalten_plant_nur_kuenftige_termine_und_ausschalten_nimmt_sie_zurueck() {
		$past   = $this->book();
		$future = $this->book( 2 );
		// Der erste Termin ist vorbei, seine Sendezeit laege noch in der Zukunft.
		$GLOBALS['ffbooking_test_now'] = strtotime( $this->db->rows[ $past ]['end_utc'] . ' UTC' ) + 60;

		FFBooking_Mails_Admin::save_global( array( 'reminder' => array( 'send' => '1' ), 'followup' => array( 'send' => '1' ) ) );
		$this->assertSame( array( '', 'open' ), array( $this->state( $past ), $this->state( $future ) ) );
		$this->assertSame( $this->due( $future ), $this->at( $future ) );

		// Zeit geaendert: die geplanten passen sich an.
		$this->type( array( 'followup_minutes' => '180' ) );
		FFBooking_Mails_Admin::after_event_saved( 1 );
		$this->assertSame( $this->due( $future, 180 ), $this->at( $future ) );

		FFBooking_Mails_Admin::save_global( array( 'reminder' => array( 'send' => '1' ), 'followup' => array( 'send' => '0' ) ) );
		$this->assertSame( '', $this->state( $future ) );
		$this->jump_past( $future );
		FFBooking_Followup::send_due();
		$this->assertSame( array(), $this->mails() );
	}

	public function test_ohne_adresse_wird_nichts_geplant() {
		$this->on();
		$id = $this->create( 0, array() );
		$this->db->rows[ $id ]['email'] = '';
		FFBooking_Followup::on_ready( $this->db->rows[ $id ], FFBooking_Event_Types::get( 1 ) );

		$this->assertSame( '', $this->state( $id ) );
	}

	public function test_termintyp_aus_schlaegt_global_an() {
		update_option( FFBooking_Mail_Texts::OPTION, array( 'followup' => array( 'send' => true ) ) );
		$this->assertTrue( FFBooking_Followup::enabled( FFBooking_Event_Types::get( 1 ) ) );
		$off = $this->type( array( 'mail_texts' => '{"followup":{"send":"off"}}' ) );
		$this->assertFalse( FFBooking_Followup::enabled( $off ) );
		$this->assertSame( '', $this->state( $this->book() ) );
	}

	public function test_felder_im_termintyp() {
		$data = FFBooking_Mails_Admin::event_data_from_input( array( 'followup_hours' => '2', 'followup_mins' => '30' ) );
		$this->assertSame( 150, $data['followup_minutes'] );
		$this->assertSame( 5, FFBooking_Mails_Admin::event_data_from_input( array( 'followup_hours' => '0', 'followup_mins' => '0' ) )['followup_minutes'] );
		$this->assertArrayNotHasKey( 'followup_minutes', FFBooking_Mails_Admin::event_data_from_input( array() ) );
		$this->assertStringContainsString( 'below the minimum', FFBooking_Mails_Admin::reminder_note( array( 'followup_hours' => '0', 'followup_mins' => '0' ) ) );
		$this->assertSame( '', FFBooking_Mails_Admin::reminder_note( array( 'reminder_hours' => '24', 'followup_hours' => '24' ) ) );
	}

	/*
	 * 7. Inhalt der Mail.
	 */

	public function test_mail_ohne_absage_verschieben_video_und_kalenderdatei() {
		$this->on();
		$booking = array_merge( $this->row(), array( 'meet_url' => 'https://meet.google.com/abc-defg-hij' ) );
		$mail    = FFBooking_Mailer::render( 'followup', $booking, array( 'event' => FFBooking_Event_Types::get( 1 ) ) );

		$this->assertSame( '', $mail['ics'] );
		$this->assertStringNotContainsString( $booking['token'], $mail['html'] );
		$this->assertStringNotContainsString( 'meet.google.com', $mail['html'] );
		$this->assertStringContainsString( 'https://example.com/termin/', $mail['html'] );
		$this->assertStringContainsString( 'Thank you for our appointment on', $mail['html'] );
		foreach ( array( 'absage_link', 'verschieben_link', 'meet_link' ) as $name ) {
			$this->assertNotContains( $name, FFBooking_Placeholders::names( 'followup' ) );
			$this->assertArrayNotHasKey( $name, $mail['values'] );
			$this->assertSame( array( $name ), FFBooking_Placeholders::unknown( '{' . $name . '}', 'followup' ) );
		}
	}

	public function test_fuenfte_brevo_vorlage_ohne_absage_link() {
		$this->assertContains( 'followup', FFBooking_Brevo_Mails::KEYS );
		$this->assertNotContains( 'followup', FFBooking_Brevo_Mails::NEEDS_CANCEL_LINK );
		$html = FFBooking_Brevo_Mails::start_template_html( 'followup' );
		$this->assertStringContainsString( '{% if params.BUCHUNGSSEITE %}', $html );
		foreach ( array( 'ABSAGE_LINK', 'VERSCHIEBEN_LINK', 'MEET_LINK', 'params.ORT', 'params.DAUER' ) as $missing ) {
			$this->assertStringNotContainsString( $missing, $html );
		}
	}

	/*
	 * 8. Knopf in der Buchungsliste: Recht und Nonce. In eigenem Prozess, weil die Ersatzfunktionen sonst
	 * fuer alle Tests gaelten.
	 */

	private function stubs() {
		// phpcs:ignore Squiz.PHP.Eval.Discouraged -- nur im Test.
		eval(
			'function current_user_can( $cap ) { return ! empty( $GLOBALS["ffb_cap"] ); }
			function check_admin_referer( $action ) { if ( ( $GLOBALS["ffb_nonce"] ?? "" ) !== $action ) { throw new RuntimeException( "nonce" ); } }
			function wp_safe_redirect( $url ) { throw new RuntimeException( $url ); }
			function wp_nonce_field( $action ) { echo "<input type=\"hidden\" name=\"_wpnonce\" value=\"" . $action . "\">"; }'
		);
	}

	private function press( $do ) {
		try {
			FFBooking_Followup::handle_action( $do );
		} catch ( RuntimeException $e ) {
			return $e->getMessage();
		}

		return '';
	}

	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	public function test_ohne_recht_nonce_oder_post_passiert_nichts() {
		$this->stubs();
		$this->on();
		$id                        = $this->book();
		$_GET['id']                = (string) $id;
		$_SERVER['REQUEST_METHOD'] = 'POST';
		$GLOBALS['ffb_nonce']      = 'ffbooking_followup_' . $id;
		$GLOBALS['ffb_cap']        = false;

		$this->assertSame( '', $this->press( 'followup_off' ) );
		$this->assertSame( 'open', $this->state( $id ), 'Ohne Recht.' );

		$GLOBALS['ffb_cap']   = true;
		$GLOBALS['ffb_nonce'] = 'ffbooking_followup_99';
		$this->assertSame( 'nonce', $this->press( 'followup_off' ) );
		$this->assertSame( 'open', $this->state( $id ), 'Mit falscher Nonce.' );

		$GLOBALS['ffb_nonce']      = 'ffbooking_followup_' . $id;
		$_SERVER['REQUEST_METHOD'] = 'GET';
		$this->assertSame( '', $this->press( 'followup_off' ) );
		$this->assertSame( 'open', $this->state( $id ), 'Ein blosser Link schaltet nichts.' );

		$_SERVER['REQUEST_METHOD'] = 'POST';
		$this->assertStringContainsString( 'ffbooking_notice=followup_off', $this->press( 'followup_off' ) );
		$this->assertSame( 'off', $this->state( $id ) );
		$this->assertStringContainsString( 'ffbooking_notice=followup_on', $this->press( 'followup_on' ) );
		$this->assertSame( 'open', $this->state( $id ) );
	}

	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	public function test_knopf_nur_wenn_die_mail_an_ist() {
		$this->stubs();
		$this->on();
		$id = $this->book();

		$out = function () use ( $id ) {
			ob_start();
			FFBooking_Followup::row_action( $this->db->rows[ $id ], FFBooking_Event_Types::get( 1 ), 'upcoming' );
			return ob_get_clean();
		};

		$this->assertStringContainsString( 'method="post"', $out() );
		$this->assertStringContainsString( 'ffbooking_do=followup_off', $out() );
		$this->assertStringContainsString( 'value="ffbooking_followup_' . $id . '"', $out() );

		FFBooking_Followup::set_off( $id, true );
		$this->assertStringContainsString( 'ffbooking_do=followup_on', $out() );
		$this->jump_past( $id );
		$this->assertStringNotContainsString( '<form', $out(), 'Zeit vorbei: nur der Hinweis.' );
		$this->assertStringContainsString( 'No email goes out', $out() );

		unset( $GLOBALS['ffbooking_test_now'] );
		$this->type();
		$this->assertSame( '', $out() );
	}
}
