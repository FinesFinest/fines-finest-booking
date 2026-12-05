<?php
/**
 * Tests fuer die Brevo-Vorlagen (Paket 3): Auswahl, Versand mit Rueckfall, eingeplante Erinnerung,
 * Startvorlage, Kontaktattribute. Brevo antwortet hier nur gestellt, nichts geht ins Netz.
 *
 * @package FinesFinestBooking
 */

use PHPUnit\Framework\TestCase;

require_once ABSPATH . 'includes/class-ffb-brevo-mails.php';

if ( ! function_exists( 'wp_remote_request' ) ) {
	/**
	 * Gestellte Antworten von Brevo: $GLOBALS['ffbooking_test_http'] der Reihe nach, je Eintrag
	 * [ Status, Inhalt ] oder ein WP_Error. Jeder Aufruf landet in $GLOBALS['ffbooking_test_http_calls'].
	 */
	function wp_remote_request( $url, $args = array() ) {
		$GLOBALS['ffbooking_test_http_calls'][] = array(
			'method' => isset( $args['method'] ) ? $args['method'] : 'GET',
			'url'    => $url,
			'args'   => $args,
			// Brevo bekommt JSON-Text. Der Widerruf bei Google schickt ein Feld, das bleibt, wie es ist.
			'body'   => isset( $args['body'] ) ? ( is_string( $args['body'] ) ? json_decode( $args['body'], true ) : $args['body'] ) : null,
		);

		$next = $GLOBALS['ffbooking_test_http'] ? array_shift( $GLOBALS['ffbooking_test_http'] ) : array( 500, array( 'message' => 'no answer prepared' ) );
		if ( $next instanceof WP_Error ) {
			return $next;
		}

		return array(
			'response' => array( 'code' => $next[0] ),
			'body'     => null === $next[1] ? '' : json_encode( $next[1] ),
			'headers'  => array(),
		);
	}
}

/**
 * Fake-Datenbank mit mehreren Antworten fuer get_row() der Reihe nach.
 */
class FFBooking_Brevo_Mails_Wpdb extends FFBooking_Fake_Wpdb {

	/**
	 * Antworten fuer get_row(), danach gilt $row.
	 *
	 * @var array
	 */
	public $rows = array();

	public function get_row( $query, $output = null ) {
		$this->queries[] = $query;

		return $this->rows ? array_shift( $this->rows ) : $this->row;
	}
}

class BrevoMailsTest extends TestCase {

	/**
	 * Fake-Datenbank.
	 *
	 * @var FFBooking_Brevo_Mails_Wpdb
	 */
	protected $db;

	protected function setUp(): void {
		$this->db                                = new FFBooking_Brevo_Mails_Wpdb();
		$GLOBALS['wpdb']                         = $this->db;
		$GLOBALS['ffbooking_test_options']       = array( 'admin_email' => 'tech@example.com' );
		$GLOBALS['ffbooking_test_transients']    = array();
		$GLOBALS['ffbooking_test_settings']      = array( 'brevo_api_key' => 'xkeysib-test' );
		$GLOBALS['ffbooking_test_filters']       = array();
		$GLOBALS['ffbooking_test_mails']         = array();
		$GLOBALS['ffbooking_test_http']          = array();
		$GLOBALS['ffbooking_test_http_calls']    = array();
		$GLOBALS['ffbooking_test_now']           = $this->utc( '2026-03-01 12:00:00' );
	}

	protected function tearDown(): void {
		unset( $GLOBALS['wpdb'], $GLOBALS['ffbooking_test_now'], $GLOBALS['ffbooking_test_settings'], $GLOBALS['ffbooking_test_filters'], $GLOBALS['ffbooking_test_mails'] );
		$GLOBALS['ffbooking_test_options']    = array();
		$GLOBALS['ffbooking_test_transients'] = array();
		$GLOBALS['ffbooking_test_http']       = array();
		$GLOBALS['ffbooking_test_http_calls'] = array();
	}

	private function utc( $when ) {
		return ( new DateTimeImmutable( $when, new DateTimeZone( 'UTC' ) ) )->getTimestamp();
	}

	private function choose( $global = array(), $events = array() ) {
		update_option(
			FFBooking_Brevo_Mails::OPTION,
			array(
				'global' => $global,
				'events' => $events,
			)
		);
	}

	private function event_row() {
		return array_merge(
			PlaceholdersTest::event(),
			array(
				'mail_texts'   => null,
				'availability' => '[]',
				'blackouts'    => '[]',
				'questions'    => '[]',
			)
		);
	}

	private function calls() {
		return $GLOBALS['ffbooking_test_http_calls'];
	}

	/**
	 * Buchung mit offener Erinnerung am 2. Maerz 9:00 UTC, also 21 Stunden nach "jetzt".
	 */
	private function booking( $overrides = array() ) {
		return PlaceholdersTest::booking(
			array_merge(
				array(
					'status'            => 'confirmed',
					'reminder_at'       => '2026-03-02 09:00:00',
					'reminder_state'    => 'open',
					'brevo_reminder_id' => '',
				),
				$overrides
			)
		);
	}

	private function updates_with( $field ) {
		return array_values(
			array_filter(
				$this->db->updates,
				static function ( $u ) use ( $field ) {
					return array_key_exists( $field, $u['data'] );
				}
			)
		);
	}

	/*
	 * Auswahl
	 */

	public function test_wirksame_vorlage_termintyp_vor_global() {
		$this->assertSame( 0, FFBooking_Brevo_Mails::template_for( 'confirmation', 3 ), 'Ab Werk Plugin-Mail.' );

		$this->choose( array( 'confirmation' => 11, 'reminder' => 12 ), array( 3 => array( 'confirmation' => 21, 'reminder' => 0 ) ) );

		$this->assertSame( 21, FFBooking_Brevo_Mails::template_for( 'confirmation', 3 ) );
		$this->assertSame( 0, FFBooking_Brevo_Mails::template_for( 'reminder', PlaceholdersTest::event() ), '0 beim Termintyp heisst Plugin-Mail, nicht wie global.' );
		$this->assertSame( 11, FFBooking_Brevo_Mails::template_for( 'confirmation', 4 ), 'Anderer Termintyp erbt global.' );
		$this->assertSame( 0, FFBooking_Brevo_Mails::template_for( 'cancellation', 3 ) );
		$this->assertSame( 0, FFBooking_Brevo_Mails::template_for( 'operator_new', 3 ), 'Mails an die Betreiber*in nie ueber Brevo.' );
		$this->assertNull( FFBooking_Brevo_Mails::choice( 'cancellation', 3 ) );

		$GLOBALS['ffbooking_test_settings'] = array();
		$this->assertSame( 0, FFBooking_Brevo_Mails::template_for( 'confirmation', 3 ), 'Ohne Schluessel immer Plugin-Mail.' );
	}

	public function test_speichern_nur_mit_absage_link() {
		$GLOBALS['ffbooking_test_http'] = array(
			array( 200, array( 'id' => 7, 'isActive' => true, 'htmlContent' => '<p>Hallo {{params.VORNAME}}</p>' ) ),
			array( 200, array( 'id' => 8, 'isActive' => true, 'htmlContent' => '<a href="{{ params.ABSAGE_LINK }}">Absagen</a>' ) ),
		);

		$result = FFBooking_Brevo_Mails::save_choice( 'confirmation', 0, 7 );
		$this->assertInstanceOf( WP_Error::class, $result );
		$this->assertSame( 'ffbooking_brevo_template_no_cancel', $result->get_error_code() );
		$this->assertStringContainsString( 'params.ABSAGE_LINK', $result->get_error_message() );
		$this->assertSame( 0, FFBooking_Brevo_Mails::choice( 'confirmation' ), 'Nicht gespeichert.' );

		$this->assertTrue( FFBooking_Brevo_Mails::save_choice( 'confirmation', 0, 8 ) );
		$this->assertSame( 8, FFBooking_Brevo_Mails::choice( 'confirmation' ) );
		$this->assertSame( 'https://api.brevo.com/v3/smtp/templates/8', $this->calls()[1]['url'] );
		$this->assertSame( 'xkeysib-test', $this->calls()[1]['args']['headers']['api-key'] );
	}

	public function test_absage_braucht_keinen_absage_link() {
		$GLOBALS['ffbooking_test_http'] = array( array( 200, array( 'id' => 9, 'isActive' => true, 'htmlContent' => '<p>Schade</p>' ) ) );

		$this->assertTrue( FFBooking_Brevo_Mails::save_choice( 'cancellation', 3, 9 ) );
		$this->assertSame( 9, FFBooking_Brevo_Mails::choice( 'cancellation', 3 ) );
	}

	public function test_inaktive_und_geloeschte_vorlage_nicht_speichern() {
		$GLOBALS['ffbooking_test_http'] = array(
			array( 200, array( 'id' => 5, 'isActive' => false, 'htmlContent' => '{{ params.ABSAGE_LINK }}' ) ),
			array( 404, array( 'code' => 'document_not_found', 'message' => 'Template ID does not exist' ) ),
		);

		$this->assertSame( 'ffbooking_brevo_template_inactive', FFBooking_Brevo_Mails::save_choice( 'reminder', 0, 5 )->get_error_code() );
		$this->assertSame( 'ffbooking_brevo_template_missing', FFBooking_Brevo_Mails::save_choice( 'reminder', 0, 6 )->get_error_code() );
		$this->assertSame( array(), get_option( FFBooking_Brevo_Mails::OPTION, array() ) );
	}

	public function test_plugin_mail_und_wie_global_ohne_brevo_anfrage() {
		$this->choose( array( 'reminder' => 12 ), array( 3 => array( 'reminder' => 12 ) ) );

		$this->assertTrue( FFBooking_Brevo_Mails::save_choice( 'reminder', 3, 0 ) );
		$this->assertSame( 0, FFBooking_Brevo_Mails::choice( 'reminder', 3 ) );
		$this->assertTrue( FFBooking_Brevo_Mails::save_choice( 'reminder', 3, 'inherit' ) );
		$this->assertNull( FFBooking_Brevo_Mails::choice( 'reminder', 3 ) );
		$this->assertTrue( FFBooking_Brevo_Mails::save_choice( 'reminder', 0, 0 ) );
		$this->assertSame( 0, FFBooking_Brevo_Mails::choice( 'reminder' ) );

		$this->assertInstanceOf( WP_Error::class, FFBooking_Brevo_Mails::save_choice( 'reminder', 0, 'inherit' ) );
		$this->assertInstanceOf( WP_Error::class, FFBooking_Brevo_Mails::save_choice( 'operator_new', 0, 5 ) );
		$this->assertSame( array(), $this->calls() );
	}

	public function test_vorlagenliste_wird_zwischengespeichert() {
		$GLOBALS['ffbooking_test_http'] = array(
			array(
				200,
				array(
					'count'     => 2,
					'templates' => array(
						array( 'id' => 8, 'name' => 'Fines Finest Booking: Bestätigung', 'subject' => 'Termin', 'isActive' => true ),
						array( 'id' => 4, 'name' => 'Alt', 'subject' => 'x', 'isActive' => false ),
					),
				),
			),
			array( 200, array( 'templates' => array() ) ),
		);

		$list = FFBooking_Brevo_Mails::templates();
		$this->assertSame( array( 8 ), array_keys( $list ) );
		$this->assertSame( 'Fines Finest Booking: Bestätigung', $list[8]['name'] );
		$this->assertStringContainsString( '/smtp/templates?templateStatus=true', $this->calls()[0]['url'] );

		FFBooking_Brevo_Mails::templates();
		$this->assertCount( 1, $this->calls(), 'Zweiter Aufruf aus dem Zwischenspeicher.' );

		$this->assertSame( array(), FFBooking_Brevo_Mails::templates( true ), '"Neu laden" holt frisch.' );
		$this->assertCount( 2, $this->calls() );
	}

	public function test_auswahl_in_der_karte() {
		$this->choose( array( 'confirmation' => 8 ), array( 3 => array( 'confirmation' => 99 ) ) );
		set_transient( 'ffbooking_brevo_tpl_' . substr( md5( 'xkeysib-test' ), 0, 12 ), array( 8 => array( 'name' => 'Start', 'subject' => '' ) ) );

		$global = FFBooking_Brevo_Mails::selector_html( 'confirmation', 0 );
		$this->assertStringContainsString( '<option value="8" data-ffb-brevo="1" selected>Brevo: Start (#8)</option>', $global );
		$this->assertStringContainsString( '<option value="0">Plugin email</option>', $global );
		$this->assertStringNotContainsString( 'inherit', $global, 'Global gibt es kein "wie global".' );

		$event = FFBooking_Brevo_Mails::selector_html( 'confirmation', 3 );
		$this->assertStringContainsString( 'As in the global setting (Brevo: Start)', $event );
		$this->assertStringContainsString( '<option value="99" selected>Brevo: #99 (deleted or inactive)</option>', $event );
		$this->assertStringContainsString( 'color:#b32d2e;">The chosen template is deleted or inactive', $event, 'Geloeschte Vorlage rot.' );

		$this->assertSame( '', FFBooking_Brevo_Mails::selector_html( 'operator_new', 0 ) );
		$GLOBALS['ffbooking_test_settings'] = array();
		$this->assertSame( '', FFBooking_Brevo_Mails::selector_html( 'confirmation', 0 ), 'Ohne Schluessel unsichtbar.' );
	}

	/**
	 * Pruefbericht Nr. 6: Im Formular "Neuer Termintyp" (ID 0) gibt es die Auswahl noch nicht. Sonst
	 * zeigt sie die globale Einstellung und speichert jede Aenderung sofort global.
	 */
	public function test_neuer_termintyp_zeigt_keine_auswahl() {
		$this->choose( array( 'confirmation' => 8 ) );
		set_transient( 'ffbooking_brevo_tpl_' . substr( md5( 'xkeysib-test' ), 0, 12 ), array( 8 => array( 'name' => 'Start', 'subject' => '' ) ) );

		ob_start();
		FFBooking_Brevo_Mails::render_card( 'confirmation', 0, true );
		$neu = ob_get_clean();

		$this->assertStringNotContainsString( '<select', $neu );
		$this->assertStringNotContainsString( 'data-ffb-brevo-key', $neu, 'Nichts, woran das Skript speichern koennte.' );
		$this->assertStringContainsString( 'Save the appointment type first', $neu );

		ob_start();
		FFBooking_Brevo_Mails::render_card( 'operator_new', 0, true );
		$this->assertSame( '', ob_get_clean(), 'Mails an die Betreiber*in: kein Hinweis.' );

		ob_start();
		FFBooking_Brevo_Mails::render_card( 'confirmation', 0, false );
		$this->assertStringContainsString( '<select', ob_get_clean(), 'Global bleibt die Auswahl.' );

		ob_start();
		FFBooking_Brevo_Mails::render_card( 'confirmation', 3, true );
		$this->assertStringContainsString( 'As in the global setting (Brevo: Start)', ob_get_clean() );
	}

	/**
	 * Pruefbericht Nr. 7: Die beiden Filter aus Paket 2 haben eine Antwort.
	 */
	public function test_filter_fuer_einrichtungsstand_und_erinnerungshinweis() {
		$GLOBALS['ffbooking_test_hooks'] = array();
		FFBooking_Brevo_Mails::init();
		$this->assertArrayHasKey( 'ffbooking_reminder_via_brevo', $GLOBALS['ffbooking_test_hooks'] );
		$this->assertArrayHasKey( 'ffbooking_mail_brevo_count', $GLOBALS['ffbooking_test_hooks'] );
		$via   = $GLOBALS['ffbooking_test_hooks']['ffbooking_reminder_via_brevo'][0];
		$count = $GLOBALS['ffbooking_test_hooks']['ffbooking_mail_brevo_count'][0];

		$this->assertFalse( call_user_func( $via, false, 3 ) );
		$this->assertSame( 0, call_user_func( $count, 0 ) );

		$this->choose( array( 'confirmation' => 8, 'reminder' => 12, 'cancellation' => 9 ), array( 3 => array( 'reminder' => 0 ), 4 => array( 'reminder' => 15 ) ) );
		$this->assertSame( 3, call_user_func( $count, 0 ), 'Zaehlt die globale Auswahl.' );
		$this->assertTrue( call_user_func( $via, false, 0 ), 'Neuer Termintyp erbt global.' );
		$this->assertFalse( call_user_func( $via, false, 3 ), 'Termintyp 3 verschickt selbst.' );
		$this->assertTrue( call_user_func( $via, false, 4 ) );

		$GLOBALS['ffbooking_test_settings'] = array();
		$this->assertSame( 0, call_user_func( $count, 0 ), 'Ohne Schluessel verschickt Brevo nichts.' );
		$this->assertFalse( call_user_func( $via, false, 4 ) );
	}

	public function test_speichern_ueber_das_formular_von_paket_2() {
		$this->choose( array( 'confirmation' => 8 ), array( 3 => array( 'reminder' => 12 ) ) );
		$GLOBALS['ffbooking_test_http'] = array(
			array( 200, array( 'id' => 7, 'isActive' => true, 'htmlContent' => 'ohne Link' ) ),
			array( 200, array( 'id' => 9, 'isActive' => true, 'htmlContent' => 'egal' ) ),
		);

		$errors = FFBooking_Brevo_Mails::save_from_input(
			3,
			array(
				'confirmation' => '7',
				'reminder'     => 'inherit',
				'rescheduled'  => 'inherit',
				'cancellation' => '9',
				'operator_new' => '5',
			)
		);

		$this->assertSame( array( 'Confirmation: Not saved: the template has no cancellation link. Add {{ params.ABSAGE_LINK }} to the template in Brevo, for example as a link "Cancel appointment". Without it nobody could cancel from this email.' ), $errors );
		$this->assertNull( FFBooking_Brevo_Mails::choice( 'confirmation', 3 ), 'Abgelehnt: bleibt wie global.' );
		$this->assertNull( FFBooking_Brevo_Mails::choice( 'reminder', 3 ) );
		$this->assertSame( 9, FFBooking_Brevo_Mails::choice( 'cancellation', 3 ) );
		$this->assertCount( 2, $this->calls(), 'Unveraendertes geht nicht zu Brevo.' );

		$this->assertSame( array(), FFBooking_Brevo_Mails::save_from_input( 3, array( 'cancellation' => '9' ) ) );
		$this->assertCount( 2, $this->calls() );
	}

	public function test_karte_kennt_ihr_feld_und_die_brevo_werte() {
		$this->choose( array( 'reminder' => 8 ) );
		set_transient( 'ffbooking_brevo_tpl_' . substr( md5( 'xkeysib-test' ), 0, 12 ), array( 8 => array( 'name' => 'Start', 'subject' => '' ) ) );

		$html = FFBooking_Brevo_Mails::selector_html( 'reminder', 3 );

		$this->assertStringContainsString( 'name="ffb_brevo_mail[reminder]"', $html );
		$this->assertStringContainsString( '<option value="inherit" data-ffb-brevo="1" selected>', $html, 'Global Brevo: die Karte klappt die Texte der Plugin-Mail ein.' );
		$this->assertStringContainsString( '<option value="0">Plugin email</option>', $html );
		$this->assertStringContainsString( '<option value="8" data-ffb-brevo="1">', $html );
	}
	public function test_speichern_ueber_die_karte_sagt_rot_warum() {
		$GLOBALS['ffbooking_test_http'] = array( array( 200, array( 'id' => 7, 'isActive' => true, 'htmlContent' => 'ohne Link' ) ) );
		set_transient( 'ffbooking_brevo_tpl_' . substr( md5( 'xkeysib-test' ), 0, 12 ), array( 7 => array( 'name' => 'Eigene', 'subject' => '' ) ) );

		$html = FFBooking_Brevo_Mails::handle( 'save', 'reminder', 0, '7' );

		$this->assertStringContainsString( 'color:#b32d2e;">Not saved: the template has no cancellation link.', $html );
		$this->assertStringContainsString( '<option value="0" selected>', $html, 'Alte Auswahl bleibt.' );
	}

	/*
	 * Versand
	 */

	public function test_versand_ueber_brevo_201() {
		$this->choose( array( 'confirmation' => 8 ) );
		$GLOBALS['ffbooking_test_http'] = array( array( 201, array( 'messageId' => '<abc@smtp-relay.mailin.fr>' ) ) );
		update_option( FFBooking_Brevo_Mails::STATUS_OPTION, array( 'time' => 1, 'message' => 'alt' ) );

		$event   = PlaceholdersTest::event();
		$booking = PlaceholdersTest::booking();
		$mail    = FFBooking_Mailer::render( 'confirmation', $booking, array( 'event' => $event ) );

		$this->assertTrue( FFBooking_Brevo_Mails::transport( false, 'confirmation', $booking, $mail, array( 'event' => $event ) ) );

		$call = $this->calls()[0];
		$this->assertSame( 'POST', $call['method'] );
		$this->assertSame( 'https://api.brevo.com/v3/smtp/email', $call['url'] );
		$this->assertSame( FFBooking_Brevo_Mails::SEND_TIMEOUT, $call['args']['timeout'], 'Sofort-Mails warten etwas laenger als das Einplanen.' );
		$this->assertSame( 8, $call['body']['templateId'] );
		$this->assertSame( array( array( 'email' => 'sophie@example.com', 'name' => 'Sophie Beispiel' ) ), $call['body']['to'] );
		$this->assertSame( 'Sophie', $call['body']['params']['VORNAME'] );
		$this->assertStringContainsString( 'ffbooking_cancel=', $call['body']['params']['ABSAGE_LINK'] );
		$this->assertSame( '', $call['body']['params']['VERSCHIEBEN_LINK'], 'Ohne Verschieben-Seite kein Link.' );
		$this->assertSame( array( 'ffbooking', 'confirmation' ), $call['body']['tags'] );
		$this->assertSame( 'invite.ics', $call['body']['attachment'][0]['name'] );
		$this->assertStringContainsString( 'METHOD:REQUEST', base64_decode( $call['body']['attachment'][0]['content'] ) );
		$this->assertFalse( get_option( FFBooking_Brevo_Mails::STATUS_OPTION, false ), 'Gelber Hinweis verschwindet.' );
	}

	public function test_zeitueberschreitung_plugin_mail_pause_hinweis() {
		$this->choose( array( 'confirmation' => 8 ) );
		$GLOBALS['ffbooking_test_http'] = array( new WP_Error( 'http_request_failed', 'cURL error 28: Operation timed out after 5000 milliseconds' ) );

		$event   = PlaceholdersTest::event();
		$booking = PlaceholdersTest::booking();
		$mail    = FFBooking_Mailer::render( 'confirmation', $booking, array( 'event' => $event ) );
		$GLOBALS['ffbooking_test_mails'] = array();

		$this->assertFalse( FFBooking_Brevo_Mails::transport( false, 'confirmation', $booking, $mail, array( 'event' => $event ) ), 'Rueckfall auf die Plugin-Mail.' );

		$this->assertTrue( FFBooking_Brevo_Mails::paused() );
		$log = get_option( 'ffbooking_google_log' );
		$this->assertStringContainsString( 'Brevo, Confirmation for booking #42: Brevo could not be reached: cURL error 28', $log[1]['text'] );
		$this->assertStringContainsString( 'may have received it twice', $log[0]['text'], 'Bei einer Zeitueberschreitung steht der moegliche Doppelversand im Log.' );
		$this->assertSame( 'tech@example.com', $GLOBALS['ffbooking_test_mails'][0]['to'] );
		$this->assertStringContainsString( 'Brevo template could not be sent', $GLOBALS['ffbooking_test_mails'][0]['subject'] );
		$this->assertIsArray( get_option( FFBooking_Brevo_Mails::STATUS_OPTION ) );

		// Waehrend der Pause gar nicht erst Brevo fragen.
		$this->assertFalse( FFBooking_Brevo_Mails::transport( false, 'confirmation', $booking, $mail, array( 'event' => $event ) ) );
		$this->assertCount( 1, $this->calls() );

		// Zweiter Fehler am selben Tag: keine zweite Mail an die technische Adresse.
		delete_transient( FFBooking_Brevo_Mails::PAUSE_TRANSIENT );
		$GLOBALS['ffbooking_test_http'] = array( array( 400, array( 'code' => 'not_enough_credits', 'message' => 'Not enough credits' ) ) );
		$this->assertFalse( FFBooking_Brevo_Mails::transport( false, 'confirmation', $booking, $mail, array( 'event' => $event ) ) );
		$this->assertCount( 1, $GLOBALS['ffbooking_test_mails'] );
		$this->assertStringContainsString( 'Not enough credits (not_enough_credits)', get_option( 'ffbooking_google_log' )[0]['text'] );
	}

	public function test_betreiberin_und_plugin_mail_bleiben_beim_plugin() {
		$this->choose( array( 'confirmation' => 8, 'reminder' => 0 ) );

		$this->assertFalse( FFBooking_Brevo_Mails::transport( false, 'operator_new', array(), array(), array() ) );
		$this->assertFalse( FFBooking_Brevo_Mails::transport( false, 'reminder', PlaceholdersTest::booking(), array(), array( 'event' => PlaceholdersTest::event() ) ) );
		$this->assertTrue( FFBooking_Brevo_Mails::transport( true, 'confirmation', array(), array(), array() ), 'Schon erledigt bleibt erledigt.' );
		$this->assertSame( array(), $this->calls() );
	}

	/*
	 * Erinnerung einplanen
	 */

	public function test_erinnerung_im_fenster_einplanen_202() {
		$this->choose( array( 'reminder' => 12 ) );
		$GLOBALS['ffbooking_test_http'] = array( array( 202, array( 'messageId' => '<sched-1@smtp-relay.mailin.fr>' ) ) );

		$this->assertTrue( FFBooking_Brevo_Mails::maybe_schedule( $this->booking(), PlaceholdersTest::event() ) );

		$call = $this->calls()[0];
		$this->assertSame( '2026-03-02T09:00:00.000Z', $call['body']['scheduledAt'] );
		$this->assertSame( 12, $call['body']['templateId'] );
		$this->assertArrayNotHasKey( 'attachment', $call['body'], 'Erinnerung ohne Kalenderdatei.' );

		// Erst beanspruchen (offen -> eingeplant), dann die Kennung speichern.
		$this->assertSame( array( 'reminder_state' => 'scheduled', 'reminder_sent' => 1 ), $this->db->updates[0]['data'] );
		$this->assertSame( 'open', $this->db->updates[0]['where']['reminder_state'] );
		$this->assertSame( '<sched-1@smtp-relay.mailin.fr>', $this->db->updates[1]['data']['brevo_reminder_id'] );
		$this->assertSame( 'scheduled', $this->db->updates[1]['data']['reminder_state'] );
	}

	/**
	 * Pruefbericht Nr. 3: {wann} gilt fuer den Tag, an dem Brevo verschickt, nicht fuer den Tag des Einplanens.
	 * Termin am 3. Maerz 10:00 Berlin, Erinnerung zwei Stunden vorher, eingeplant am 1. Maerz.
	 */
	public function test_eingeplante_erinnerung_rechnet_wann_ab_versand() {
		$this->choose( array( 'reminder' => 12 ) );
		$GLOBALS['ffbooking_test_http'] = array( array( 202, array( 'messageId' => 'm-1' ) ) );

		$this->assertTrue( FFBooking_Brevo_Mails::maybe_schedule( $this->booking( array( 'reminder_at' => '2026-03-03 07:00:00' ) ), PlaceholdersTest::event( array( 'reminder_minutes' => 120 ) ) ) );

		$this->assertSame( 'today at 10:00 am', $this->calls()[0]['body']['params']['WANN'] );
	}

	/**
	 * Pruefbericht Nr. 4: Die Datenschutz-Loeschung loescht auch die bei Brevo eingeplante Erinnerung.
	 */
	public function test_datenschutz_loeschung_loescht_eingeplante_erinnerung() {
		require_once ABSPATH . 'includes/class-ffb-privacy.php';

		$this->db->results              = array(
			array(
				array( 'id' => '42', 'google_event_id' => '', 'google_before_id' => '', 'google_after_id' => '', 'reminder_at' => '2026-03-02 09:00:00', 'reminder_state' => 'scheduled', 'brevo_reminder_id' => 'm-1' ),
				array( 'id' => '43', 'google_event_id' => '', 'google_before_id' => '', 'google_after_id' => '', 'reminder_at' => '2026-03-02 09:00:00', 'reminder_state' => 'open', 'brevo_reminder_id' => '' ),
			),
		);
		$GLOBALS['ffbooking_test_http'] = array( array( 204, null ) );

		$result = FFBooking_Privacy::erase( 'sophie@example.com' );

		$this->assertStringContainsString( 'ffbooking_bookings WHERE email', $this->db->queries[0] );
		$this->assertCount( 1, $this->calls() );
		$this->assertSame( 'DELETE', $this->calls()[0]['method'] );
		$this->assertStringEndsWith( '/smtp/email/m-1', $this->calls()[0]['url'] );
		$this->assertSame( 1, $result['items_removed'] );
		$this->assertCount( 1, $result['messages'], 'Hinweis: Der Kontakt bei Brevo bleibt.' );
		$this->assertStringContainsString( 'so are reminders scheduled at Brevo', $result['messages'][0] );

		// Lehnt Brevo das Loeschen ab, sagt die Meldung das und die Kennung wartet auf die Wiederholung.
		$this->db->results              = array(
			array(
				array( 'id' => '44', 'google_event_id' => '', 'google_before_id' => '', 'google_after_id' => '', 'reminder_at' => '2026-03-02 09:00:00', 'brevo_reminder_id' => 'm-2' ),
			),
		);
		$GLOBALS['ffbooking_test_http'] = array( array( 500, array( 'message' => 'down' ) ) );

		$result = FFBooking_Privacy::erase( 'sophie@example.com' );

		$this->assertStringContainsString( 'did not delete a scheduled reminder yet', $result['messages'][0] );
		$this->assertArrayHasKey( 'm-2', FFBooking_Brevo_Mails::pending() );
	}

	public function test_erinnerung_ausserhalb_des_fensters_oder_ohne_vorlage() {
		$this->choose( array( 'reminder' => 12 ) );

		$this->assertFalse( FFBooking_Brevo_Mails::maybe_schedule( $this->booking( array( 'reminder_at' => '2026-03-05 09:00:00' ) ), PlaceholdersTest::event() ), 'Mehr als 72 Stunden: spaeter durch den Cron.' );
		$this->assertFalse( FFBooking_Brevo_Mails::maybe_schedule( $this->booking( array( 'reminder_at' => '2026-03-01 11:00:00' ) ), PlaceholdersTest::event() ), 'Schon faellig: Cron verschickt sofort.' );
		$this->assertFalse( FFBooking_Brevo_Mails::maybe_schedule( $this->booking( array( 'reminder_state' => 'sent' ) ), PlaceholdersTest::event() ) );
		$this->assertFalse( FFBooking_Brevo_Mails::maybe_schedule( $this->booking( array( 'brevo_reminder_id' => 'rejected' ) ), PlaceholdersTest::event() ) );

		$this->choose( array( 'reminder' => 0 ) );
		$this->assertFalse( FFBooking_Brevo_Mails::maybe_schedule( $this->booking(), PlaceholdersTest::event() ), 'Plugin-Mail: der Cron verschickt.' );

		$this->assertSame( array(), $this->calls() );
		$this->assertSame( array(), $this->db->updates );
	}

	public function test_erinnerung_abgelehnt_faellt_auf_den_cron_zurueck() {
		$this->choose( array( 'reminder' => 12 ) );
		$GLOBALS['ffbooking_test_http'] = array( array( 400, array( 'code' => 'invalid_parameter', 'message' => 'scheduledAt is too far in the future' ) ) );

		$this->assertFalse( FFBooking_Brevo_Mails::maybe_schedule( $this->booking(), PlaceholdersTest::event() ) );

		$last = end( $this->db->updates );
		$this->assertSame( 'open', $last['data']['reminder_state'], 'Wieder offen: der Cron verschickt zum Zeitpunkt.' );
		$this->assertSame( 'rejected', $last['data']['brevo_reminder_id'], 'Nicht noch einmal einplanen.' );
		$this->assertFalse( FFBooking_Brevo_Mails::paused(), 'Eine Ablehnung ist keine Stoerung.' );
		$this->assertStringContainsString( 'scheduledAt is too far in the future', get_option( 'ffbooking_google_log' )[0]['text'] );
	}

	public function test_erinnerung_zeitueberschreitung_spaeter_noch_einmal() {
		$this->choose( array( 'reminder' => 12 ) );
		$GLOBALS['ffbooking_test_http'] = array( new WP_Error( 'http_request_failed', 'cURL error 28' ) );

		$this->assertFalse( FFBooking_Brevo_Mails::maybe_schedule( $this->booking(), PlaceholdersTest::event() ) );

		$last = end( $this->db->updates );
		$this->assertSame( 'open', $last['data']['reminder_state'] );
		$this->assertSame( '', $last['data']['brevo_reminder_id'] );
		$this->assertTrue( FFBooking_Brevo_Mails::paused() );
	}

	public function test_cron_plant_ein() {
		$this->choose( array( 'reminder' => 12 ) );
		$this->db->results              = array( array( $this->booking() ) );
		$this->db->row                  = $this->event_row();
		$GLOBALS['ffbooking_test_http'] = array( array( 202, array( 'messageId' => 'm-1' ) ) );

		FFBooking_Brevo_Mails::cron();

		$this->assertStringContainsString( "reminder_at <= '2026-03-04 12:00:00'", $this->db->queries[0], '72-Stunden-Fenster.' );
		$this->assertCount( 1, $this->calls() );
		$this->assertSame( 'm-1', end( $this->db->updates )['data']['brevo_reminder_id'] );
	}

	public function test_cron_ohne_brevo_erinnerung_fragt_nichts_ab() {
		FFBooking_Brevo_Mails::cron();

		$this->assertSame( array(), $this->db->queries );
		$this->assertSame( array(), $this->calls() );
	}

	/*
	 * Absage, Verschieben, geaenderter Zeitpunkt
	 */

	public function test_absage_loescht_eingeplante_erinnerung_204() {
		$GLOBALS['ffbooking_test_http'] = array(
			array( 204, null ),
			array( 204, null ),
		);

		FFBooking_Brevo_Mails::on_cancelled(
			$this->booking(
				array(
					'status'            => 'cancelled',
					'reminder_state'    => 'scheduled',
					'brevo_reminder_id' => '<sched-1@x>',
				)
			),
			'client'
		);

		$this->assertSame( 'DELETE', $this->calls()[0]['method'] );
		$this->assertSame( 'https://api.brevo.com/v3/smtp/email/' . rawurlencode( '<sched-1@x>' ), $this->calls()[0]['url'] );
		$this->assertSame( array( 'reminder_state' => 'off', 'reminder_sent' => 1, 'brevo_reminder_id' => '' ), $this->updates_with( 'brevo_reminder_id' )[0]['data'] );
		$this->assertSame( array(), FFBooking_Brevo_Mails::pending() );

		// Danach die Kontaktattribute: kein offener Termin mehr, also abgesagt.
		$this->assertSame( 'PUT', $this->calls()[1]['method'] );
		$this->assertSame( 'https://api.brevo.com/v3/contacts/sophie%40example.com', $this->calls()[1]['url'] );
		$this->assertSame(
			array(
				'FFB_TERMIN_DATUM' => '2026-03-03',
				'FFB_STATUS'       => 'abgesagt',
			),
			$this->calls()[1]['body']['attributes']
		);
	}

	public function test_loeschen_scheitert_wiederholen_und_hinweis() {
		$GLOBALS['ffbooking_test_http'] = array(
			array( 500, array( 'message' => 'Internal error' ) ),
			array( 404, array( 'message' => 'Contact does not exist' ) ),
		);

		FFBooking_Brevo_Mails::on_cancelled( $this->booking( array( 'status' => 'cancelled', 'reminder_state' => 'scheduled', 'brevo_reminder_id' => 'm-7' ) ), 'operator' );

		$this->assertSame( array( 'm-7' => array( 'booking' => 42, 'at' => $this->utc( '2026-03-02 09:00:00' ) ) ), FFBooking_Brevo_Mails::pending() );
		$this->assertStringContainsString( 'tries again every hour', get_option( 'ffbooking_google_log' )[0]['text'] );

		// Stundensperre: der naechste Cron-Lauf versucht es nicht sofort wieder.
		FFBooking_Brevo_Mails::retry_deletes();
		$GLOBALS['ffbooking_test_http'] = array( new WP_Error( 'http_request_failed', 'down' ) );
		FFBooking_Brevo_Mails::retry_deletes();
		$this->assertCount( 3, $this->calls(), 'Erster Wiederholversuch lief, zweiter nicht.' );

		// Zeitpunkt vorbei und immer noch nicht geloescht: Hinweis an die technische Adresse.
		$GLOBALS['ffbooking_test_now']  = $this->utc( '2026-03-02 10:00:00' );
		$GLOBALS['ffbooking_test_http'] = array( new WP_Error( 'http_request_failed', 'down' ) );
		$GLOBALS['ffbooking_test_mails'] = array();
		FFBooking_Brevo_Mails::retry_deletes( true );

		$this->assertSame( array(), FFBooking_Brevo_Mails::pending() );
		$this->assertSame( 'tech@example.com', $GLOBALS['ffbooking_test_mails'][0]['to'] );
		$this->assertStringContainsString( 'Reminder for a cancelled appointment may have been sent', $GLOBALS['ffbooking_test_mails'][0]['subject'] );
		$this->assertStringContainsString( '#42', $GLOBALS['ffbooking_test_mails'][0]['body'] );
	}

	public function test_wiederholung_klappt() {
		update_option( FFBooking_Brevo_Mails::PENDING_OPTION, array( 'm-9' => array( 'booking' => 5, 'at' => $this->utc( '2026-03-02 09:00:00' ) ) ) );
		$GLOBALS['ffbooking_test_http'] = array( array( 204, null ) );

		FFBooking_Brevo_Mails::retry_deletes( true );

		$this->assertSame( array(), FFBooking_Brevo_Mails::pending() );
		$this->assertSame( array(), $GLOBALS['ffbooking_test_mails'] );
	}

	public function test_verschieben_loescht_und_plant_neu() {
		$this->choose( array( 'reminder' => 12 ) );
		$old   = $this->booking( array( 'reminder_state' => 'scheduled', 'brevo_reminder_id' => 'm-old' ) );
		$moved = $this->booking(
			array(
				'start_utc'         => '2026-03-02 10:00:00',
				'end_utc'           => '2026-03-02 10:30:00',
				'reminder_state'    => 'scheduled',
				'brevo_reminder_id' => 'm-old',
				'rescheduled_at'    => '2026-03-01 11:59:00',
			)
		);
		$this->db->rows = array(
			$moved,                                   // FFBooking_Bookings::get().
			$this->event_row(), // Termintyp.
		);
		$this->db->row = null;                       // Kein weiterer offener Termin in der Datenbank.
		$GLOBALS['ffbooking_test_http'] = array(
			array( 204, null ), // Alte Erinnerung loeschen.
			array( 204, null ), // Kontakt.
		);

		FFBooking_Brevo_Mails::on_rescheduled( $moved, $old );

		$this->assertSame( 'DELETE', $this->calls()[0]['method'] );
		$this->assertStringEndsWith( '/smtp/email/m-old', $this->calls()[0]['url'] );

		// Neuer Termin 2. Maerz 10:00 UTC, 22 Std. nach jetzt. Zu kurzfristig fuer eine Erinnerung
		// (24 Std. plus 1 Std.), also aus und nichts eingeplant.
		$fields = $this->updates_with( 'reminder_at' )[0]['data'];
		$this->assertSame( '2026-03-01 10:00:00', $fields['reminder_at'] );
		$this->assertSame( 'off', $fields['reminder_state'] );
		$this->assertSame( '', $fields['brevo_reminder_id'] );
		$this->assertSame( 'PUT', $this->calls()[1]['method'], 'Kein Einplanen, gleich die Kontaktattribute.' );
		$this->assertSame( 'verschoben', $this->calls()[1]['body']['attributes']['FFB_STATUS'] );
	}

	public function test_verschieben_mit_neuer_erinnerung_im_fenster() {
		$this->choose( array( 'reminder' => 12 ) );
		$GLOBALS['ffbooking_test_now'] = $this->utc( '2026-02-28 12:00:00' );
		$moved                         = $this->booking( array( 'start_utc' => '2026-03-02 15:00:00', 'end_utc' => '2026-03-02 15:30:00', 'brevo_reminder_id' => 'm-old', 'reminder_state' => 'scheduled' ) );
		$this->db->rows                = array( $moved, $this->event_row() );
		$GLOBALS['ffbooking_test_http'] = array(
			array( 204, null ),
			array( 202, array( 'messageId' => 'm-new' ) ),
			array( 204, null ),
		);

		FFBooking_Brevo_Mails::on_rescheduled( $moved, $moved );

		$this->assertSame( '2026-03-01T15:00:00.000Z', $this->calls()[1]['body']['scheduledAt'] );
		$this->assertSame( 'm-new', end( $this->db->updates )['data']['brevo_reminder_id'] );
	}

	public function test_geaenderter_zeitpunkt_und_abgeschaltet() {
		$this->choose( array( 'reminder' => 12 ) );
		$GLOBALS['ffbooking_test_http'] = array(
			array( 204, null ),
			array( 202, array( 'messageId' => 'm-2' ) ),
			array( 204, null ),
		);

		FFBooking_Brevo_Mails::on_reminder_changed( $this->booking( array( 'reminder_state' => 'scheduled', 'brevo_reminder_id' => 'm-1', 'reminder_at' => '2026-03-02 21:00:00' ) ), PlaceholdersTest::event(), true );

		$this->assertSame( 'DELETE', $this->calls()[0]['method'] );
		$this->assertSame( '2026-03-02T21:00:00.000Z', $this->calls()[1]['body']['scheduledAt'] );
		$this->assertSame( 'm-2', end( $this->db->updates )['data']['brevo_reminder_id'] );

		$this->db->updates = array();
		FFBooking_Brevo_Mails::on_reminder_changed( $this->booking( array( 'reminder_state' => 'scheduled', 'brevo_reminder_id' => 'm-2' ) ), PlaceholdersTest::event(), false );

		$this->assertSame( 'DELETE', $this->calls()[2]['method'] );
		$this->assertCount( 3, $this->calls(), 'Abgeschaltet: nicht neu einplanen.' );
		$this->assertSame( array( 'reminder_state' => 'off', 'reminder_sent' => 1, 'brevo_reminder_id' => '' ), $this->db->updates[0]['data'] );
	}

	/*
	 * Startvorlage
	 */

	public function test_startvorlage_anlegen() {
		// Erst die Liste (keine Startvorlage da), dann das Anlegen.
		$GLOBALS['ffbooking_test_http'] = array( array( 200, array( 'templates' => array() ) ), array( 201, array( 'id' => 31 ) ) );

		$this->assertSame( 31, FFBooking_Brevo_Mails::create_start_template( 'confirmation' ) );

		$body = $this->calls()[1]['body'];
		$this->assertSame( 'https://api.brevo.com/v3/smtp/templates', $this->calls()[1]['url'] );
		$this->assertSame( 'Fines Finest Booking: Confirmation', $body['templateName'] );
		$this->assertSame( 'Appointment confirmed: {{ params.TERMINTYP }} on {{ params.DATUM }}, {{ params.UHRZEIT }}', $body['subject'] );
		$this->assertSame( array( 'name' => 'Fines Finest', 'email' => 'termine@example.com' ), $body['sender'] );
		$this->assertTrue( $body['isActive'] );
		$this->assertTrue( FFBooking_Brevo_Mails::has_cancel_link( $body['htmlContent'] ), 'Startvorlage besteht die eigene Pruefung.' );
		foreach ( array( 'VORNAME', 'TERMINTYP', 'DATUM', 'UHRZEIT', 'DAUER', 'ORT', 'MEET_LINK', 'OUTLOOK_LINK', 'ABSAGE_LINK' ) as $name ) {
			$this->assertStringContainsString( '{{ params.' . $name . ' }}', $body['htmlContent'] );
		}
		$this->assertStringContainsString( 'background:#123456', $body['htmlContent'], 'Farben aus dem Design-Reiter.' );
	}

	public function test_startvorlage_logo_und_absage() {
		$GLOBALS['ffbooking_test_logo'] = 'https://example.com/logo.png';
		$html                           = FFBooking_Brevo_Mails::start_template_html( 'cancellation' );
		unset( $GLOBALS['ffbooking_test_logo'] );

		$this->assertStringContainsString( '<img src="https://example.com/logo.png"', $html );
		$this->assertStringContainsString( '{{ params.NACHRICHT }}', $html );
		$this->assertStringContainsString( '{{ params.BUCHUNGSSEITE }}', $html );
		$this->assertStringNotContainsString( 'ABSAGE_LINK', $html );
	}

	public function test_startvorlage_ueber_die_karte_wird_gewaehlt() {
		$GLOBALS['ffbooking_test_http'] = array(
			array( 200, array( 'templates' => array() ) ),
			array( 201, array( 'id' => 31 ) ),
			array( 200, array( 'id' => 31, 'isActive' => true, 'htmlContent' => '<a href="{{ params.ABSAGE_LINK }}">x</a>' ) ),
			array( 200, array( 'templates' => array( array( 'id' => 31, 'name' => 'Fines Finest Booking: Reminder', 'isActive' => true ) ) ) ),
		);

		$html = FFBooking_Brevo_Mails::handle( 'create', 'reminder', 3, '' );

		$this->assertSame( 31, FFBooking_Brevo_Mails::choice( 'reminder', 3 ) );
		$this->assertStringContainsString( '<option value="31" data-ffb-brevo="1" selected>Brevo: Fines Finest Booking: Reminder (#31)</option>', $html );
		$this->assertStringContainsString( 'Template #31 created in Brevo and selected.', $html );
	}

	public function test_platzhalter_in_brevo_schreibweise() {
		$this->assertSame( 'Hallo {{ params.VORNAME }}, {{ params.MEET_LINK }} {X1}', FFBooking_Brevo_Mails::to_params( 'Hallo {vorname}, {meet_link} {X1}' ) );
		$this->assertTrue( FFBooking_Brevo_Mails::has_cancel_link( '{{params.ABSAGE_LINK}}' ) );
		$this->assertFalse( FFBooking_Brevo_Mails::has_cancel_link( '{{ params.ABSAGE_LINKS }}' ) );
	}

	/*
	 * Kontaktattribute
	 */

	public function test_status_bezieht_sich_auf_den_naechsten_offenen_termin() {
		$next = array(
			'start_utc'      => '2026-03-09 23:30:00',
			'rescheduled_at' => null,
		);
		$this->assertSame(
			array(
				'FFB_TERMIN_DATUM' => '2026-03-10',
				'FFB_STATUS'       => 'gebucht',
			),
			FFBooking_Brevo::status_attributes( 'a@example.com', array( 'status' => 'cancelled', 'start_utc' => '2026-03-03 09:00:00' ), $next ),
			'Einer von zwei Terminen abgesagt: der verbleibende zaehlt, Tag in Berliner Zeit.'
		);

		$next['rescheduled_at'] = '2026-03-01 10:00:00';
		$this->assertSame( 'verschoben', FFBooking_Brevo::status_attributes( 'a@example.com', null, $next )['FFB_STATUS'] );

		$this->assertSame( 'abgesagt', FFBooking_Brevo::status_attributes( 'a@example.com', array( 'status' => 'cancelled', 'start_utc' => '2026-03-03 09:00:00' ), null )['FFB_STATUS'] );
		$this->assertSame( 'gebucht', FFBooking_Brevo::status_attributes( 'a@example.com', array( 'status' => 'confirmed', 'start_utc' => '2026-03-03 09:00:00' ), null )['FFB_STATUS'], 'Beim Anlegen noch nicht in der Datenbank.' );
		$this->assertSame( array(), FFBooking_Brevo::status_attributes( 'a@example.com', null, null ) );
	}

	public function test_kontakt_aktualisieren_legt_keinen_an() {
		$GLOBALS['ffbooking_test_http'] = array( array( 404, array( 'code' => 'document_not_found', 'message' => 'Contact does not exist' ) ) );

		$this->assertTrue( FFBooking_Brevo::refresh_status( 'neu@example.com', array( 'status' => 'cancelled', 'start_utc' => '2026-03-03 09:00:00' ) ) );
		$this->assertSame( 'PUT', $this->calls()[0]['method'] );
		$this->assertArrayNotHasKey( 'listIds', $this->calls()[0]['body'] );
	}
}
