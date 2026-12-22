<?php
/**
 * Version 1.10, BP-86: Anfragen im Backend. Rechte, Nonce, Meldungen, Maskierung, Zahl am Menue,
 * Felder im Termintyp.
 *
 * Jeder Test laeuft in einem eigenen Prozess: Die Ersatzfunktionen der Verwaltung sollen keinen
 * anderen Test beruehren.
 *
 * @package FinesFinestBooking
 */

use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

require_once __DIR__ . '/HistoryTest.php';

if ( ! defined( 'FFBOOKING_DB_VERSION' ) ) {
	define( 'FFBOOKING_DB_VERSION', 6 );
}

/**
 * Ersatz fuer wp_safe_redirect(): haelt den Ablauf an, bevor exit kommt.
 */
class FFBooking_Test_Redirect extends Exception {}

/**
 * Ersatz fuer die Ablehnung durch check_admin_referer().
 */
class FFBooking_Test_Nonce extends Exception {}

#[RunTestsInSeparateProcesses]
#[PreserveGlobalState( false )]
class RequestsAdminTest extends FFBooking_Nachpruefung_Test_Case {

	protected function setUp(): void {
		parent::setUp();
		$this->stubs();
		$this->db                               = new FFBooking_History_Wpdb();
		$GLOBALS['wpdb']                        = $this->db;
		$GLOBALS['ffbooking_test_locale']       = 'de_DE';
		$GLOBALS['ffbooking_test_locale_stack'] = array();
		$GLOBALS['ffbooking_test_can']          = true;
		$_GET                                   = array();
		$_POST                                  = array();
		update_option( 'ffbooking_db_version', FFBOOKING_DB_VERSION );
		update_option( FFBooking_Install::REVISION_OPTION, FFBooking_Install::SCHEMA_REVISION );
		$this->type(
			array(
				'requires_approval' => '1',
				'hold_hours'        => '48',
			)
		);
		update_option( FFBooking_Google::OPTION, array() );
	}

	private function stubs() {
		if ( function_exists( 'wp_safe_redirect' ) ) {
			return;
		}
		$GLOBALS['wp_locale'] = new class() {
			public function get_weekday( $day ) {
				return 'Tag' . $day;
			}
		};
		function absint( $value ) {
			return abs( (int) $value );
		}
		function current_user_can( $cap ) {
			return $GLOBALS['ffbooking_test_can'];
		}
		function check_admin_referer( $action ) {
			if ( ( $_POST['_wpnonce'] ?? '' ) !== 'nonce-' . $action ) {
				throw new FFBooking_Test_Nonce( $action );
			}
			return 1;
		}
		function wp_nonce_field( $action ) {
			echo '<input type="hidden" name="_wpnonce" value="nonce-' . $action . '">';
		}
		function wp_nonce_url( $url, $action ) {
			return $url . '&_wpnonce=nonce-' . $action;
		}
		function wp_safe_redirect( $url ) {
			throw new FFBooking_Test_Redirect( $url );
		}
		function _n_noop( $single, $plural ) {
			return array( $single, $plural );
		}
		function number_format_i18n( $number ) {
			return (string) $number;
		}
		function esc_html_x( $text, $context, $domain = 'default' ) {
			return esc_html( $text );
		}
		function esc_attr__( $text, $domain = 'default' ) {
			return esc_attr( $text );
		}
		function esc_js( $text ) {
			return $text;
		}
		function wp_trim_words( $text, $words = 55 ) {
			return $text;
		}
		function paginate_links( $args ) {
			return '';
		}
		function submit_button() {}
		function disabled( $value ) {}
	}

	private function ask( array $data = array(), $days = 0 ) {
		return FFBooking_Bookings::create(
			FFBooking_Event_Types::get( 1 ),
			$this->start()->modify( '+' . $days . ' days' ),
			array_merge(
				array(
					'name'    => 'Maria Muster',
					'email'   => 'maria@kundin.example',
					'phone'   => '',
					'answers' => array(),
					'consent' => true,
				),
				$data
			),
			array( 'status' => 'pending' )
		);
	}

	/**
	 * Schickt ein Formular an handle_actions() und gibt die Adresse der Weiterleitung zurueck, leer ohne.
	 */
	private function post( $action, array $fields = array(), $nonce = null ) {
		$_POST = array_merge(
			array(
				'ffbooking_action' => $action,
				'_wpnonce'         => null === $nonce ? 'nonce-ffbooking_' . $action : $nonce,
				'ffbooking_id'     => '1',
			),
			$fields
		);
		try {
			FFBooking_Admin::handle_actions();
		} catch ( FFBooking_Test_Redirect $redirect ) {
			return $redirect->getMessage();
		}
		return '';
	}

	private function booking_state() {
		return $this->db->rows[1]['status'];
	}

	private function page( $scope ) {
		$_GET = array(
			'page'  => 'ffbooking-bookings',
			'scope' => $scope,
		) + $_GET;
		ob_start();
		FFBooking_Admin::page_bookings();
		return ob_get_clean();
	}

	/**
	 * C10: Leere Reiter sagen, was als Naechstes geht.
	 */
	public function test_leere_listen_nennen_den_naechsten_schritt() {
		$html = $this->page( 'requests' );
		$this->assertStringContainsString( 'No open requests. Requests come in when you switch on “Confirm bookings first”', $html );
		$this->assertStringContainsString( 'page=ffbooking-event-types', $html );
		$html = $this->page( 'upcoming' );
		$this->assertStringContainsString( 'No upcoming appointments yet.', $html );
		$this->assertStringContainsString( 'page=' . FFBooking_Manual_Admin::PAGE, $html );
		$this->assertStringContainsString( 'No past appointments yet.', $this->page( 'past' ) );
		$this->assertStringContainsString( 'No cancelled or declined appointments.', $this->page( 'cancelled' ) );
	}

	/**
	 * C1, C9, C12: Quelle bei den Angaben, Satz zum Mailserver im Verlauf, kein doppeltes Satzzeichen.
	 */
	public function test_liste_quelle_verlauf_und_satzzeichen() {
		$this->ask( array( 'answers' => array( 'Worum geht es?' => 'Website', 'Firma' => 'Muster' ), 'source' => 'Startseite' ) );
		$html = $this->page( 'requests' );

		$this->assertStringContainsString( '<strong>Worum geht es?</strong> Website', $html );
		$this->assertStringContainsString( '<strong>Firma:</strong> Muster', $html );
		$this->assertStringContainsString( '<strong>Source:</strong> Startseite', $html );
		$this->assertStringNotContainsString( 'ffb-col-source', $html );
		$this->assertGreaterThan( strpos( $html, '<details class="ffb-history">' ), strpos( $html, 'means that the mail server accepted' ) );
		$this->assertStringContainsString( 'Cancelled and declined', $html );
	}

	public function test_ohne_recht_passiert_nichts() {
		$this->ask();
		$GLOBALS['ffbooking_test_can'] = false;

		$this->assertSame( '', $this->post( 'confirm_request' ) );
		$this->assertSame( '', $this->post( 'decline_request' ) );
		$this->assertSame( 'pending', $this->booking_state() );
		$this->assertSame( array(), $GLOBALS['ffbooking_test_mails'] );
	}

	public function test_ohne_nonce_passiert_nichts() {
		$this->ask();

		foreach ( array( 'confirm_request', 'decline_request' ) as $action ) {
			// Auch der Nonce der jeweils anderen Aktion gilt nicht.
			foreach ( array( '', 'nonce-ffbooking_save_settings' ) as $nonce ) {
				try {
					$this->post( $action, array( 'ffbooking_force' => '1' ), $nonce );
					$this->fail( 'Ohne Nonce abgewiesen.' );
				} catch ( FFBooking_Test_Nonce $refused ) {
					$this->assertSame( 'ffbooking_' . $action, $refused->getMessage() );
				}
			}
		}
		$this->assertSame( 'pending', $this->booking_state() );
		$this->assertSame( array(), $GLOBALS['ffbooking_test_mails'] );
	}

	public function test_get_aendert_nichts() {
		$this->ask();
		$_GET = array(
			'ffbooking_action' => 'confirm_request',
			'ffbooking_id'     => '1',
		);
		FFBooking_Admin::handle_actions();

		$this->assertSame( 'pending', $this->booking_state() );
	}

	public function test_bestaetigen_meldet_das_ergebnis() {
		$this->ask();

		$url = $this->post( 'confirm_request' );

		$this->assertStringContainsString( 'scope=requests&ffbooking_notice=request_confirmed', $url );
		$this->assertStringNotContainsString( 'nomail', $url );
		$this->assertSame( 'confirmed', $this->booking_state() );
	}

	public function test_bestaetigen_meldet_wenn_die_mail_nicht_rausging() {
		$this->ask();
		$GLOBALS['ffbooking_test_mail_fail'] = true;

		$url = $this->post( 'confirm_request' );
		unset( $GLOBALS['ffbooking_test_mail_fail'] );

		$this->assertStringContainsString( 'ffbooking_notice=request_confirmed_nomail', $url );
		$this->assertSame( 'confirmed', $this->booking_state() );
	}

	public function test_ablehnen_mit_text() {
		$this->ask();

		$url = $this->post( 'decline_request', array( 'ffbooking_message' => "Leider <b>nicht</b>.\nLG" ) );

		$this->assertStringContainsString( 'ffbooking_notice=request_declined', $url );
		$this->assertStringNotContainsString( 'nomail', $url );
		$this->assertSame( 'declined', $this->booking_state() );
		$this->assertSame( "Leider nicht.\nLG", $this->db->rows[1]['cancel_message'] );
	}

	public function test_ablehnen_meldet_wenn_die_mail_nicht_rausging() {
		$this->ask();
		$GLOBALS['ffbooking_test_mail_fail'] = true;

		$url = $this->post( 'decline_request' );
		unset( $GLOBALS['ffbooking_test_mail_fail'] );

		$this->assertStringContainsString( 'ffbooking_notice=request_declined_nomail', $url );
	}

	public function test_zweimal_entscheiden_zeigt_den_stand() {
		$this->ask();
		$this->post( 'decline_request' );

		$url = $this->post( 'confirm_request' );

		$this->assertStringContainsString( 'ffbooking_notice=request_error', $url );
		$this->assertSame( 'This request has been declined.', get_transient( 'ffbooking_admin_error' )['message'] );
		$this->assertSame( 'declined', $this->booking_state() );
	}

	public function test_google_konflikt_bietet_trotzdem_bestaetigen() {
		$this->ask();
		$this->connect();
		$row                            = $this->db->rows[1];
		$busy                           = array(
			'start' => str_replace( ' ', 'T', $row['start_utc'] ) . 'Z',
			'end'   => str_replace( ' ', 'T', $row['end_utc'] ) . 'Z',
		);
		$GLOBALS['ffbooking_test_http'] = array( array( 200, array( 'calendars' => array( self::CALENDAR => array( 'busy' => array( $busy ) ) ) ) ) );

		$url = $this->post( 'confirm_request' );

		$this->assertStringContainsString( 'ffbooking_notice=request_conflict&ffbooking_request_id=1', $url );
		$this->assertSame( 'pending', $this->booking_state() );

		$_GET  = array(
			'ffbooking_notice'     => 'request_conflict',
			'ffbooking_request_id' => '1',
		);
		$_POST = array();
		$html  = $this->page( 'requests' );
		$this->assertStringContainsString( 'Your Google Calendar now has an entry at this time.', $html );
		$this->assertStringContainsString( 'name="ffbooking_force" value="1"', $html );
		$this->assertStringContainsString( 'Confirm anyway', $html );

		$GLOBALS['ffbooking_test_http'] = array( array( 200, array( 'id' => 'g77' ) ), array( 201, array( 'id' => 1 ) ) );
		$url                            = $this->post( 'confirm_request', array( 'ffbooking_force' => '1' ) );
		$this->assertStringContainsString( 'ffbooking_notice=request_confirmed', $url );
		$this->assertSame( 'confirmed', $this->booking_state() );
	}

	public function test_liste_maskiert_alle_werte_und_zeigt_die_knoepfe() {
		$this->ask(
			array(
				'name'    => '"><script>n</script>',
				'phone'   => '<i>1</i>',
				'answers' => array( '<b>Frage</b>' => '<img src=x onerror=a>' ),
			)
		);

		$html = $this->page( 'requests' );

		$this->assertStringNotContainsString( '<script>n', $html );
		$this->assertStringNotContainsString( '<img src=x', $html );
		$this->assertStringNotContainsString( '<b>Frage', $html );
		$this->assertStringContainsString( 'value="confirm_request"', $html );
		$this->assertStringContainsString( 'value="decline_request"', $html );
		$this->assertStringContainsString( 'value="nonce-ffbooking_confirm_request"', $html );
		$this->assertStringContainsString( 'value="nonce-ffbooking_decline_request"', $html );
		$this->assertStringContainsString( 'Please decide by ', $html );
		$this->assertStringContainsString( '<span class="count">(1)</span>', $html );
		$this->assertStringNotContainsString( 'resend_confirmation', $html );
		$this->assertStringNotContainsString( 'cancel_booking', $html );
		$this->assertStringContainsString( '<tr class="ffb-history-row ffb-alt">', $html );
	}

	public function test_abgesagt_kennzeichnet_beendete_anfragen_ohne_abgesagt_von() {
		$this->ask();
		$this->ask( array( 'email' => 'b@kundin.example' ), 1 );
		$this->ask( array( 'email' => 'c@kundin.example' ), 2 );
		$this->db->rows[1]['status']         = 'declined';
		$this->db->rows[1]['cancel_message'] = '<u>Nein</u>';
		$this->db->rows[2]['status']         = 'expired';
		$this->db->rows[3]['status']         = 'withdrawn';

		$html = $this->page( 'cancelled' );

		$this->assertStringContainsString( 'Request declined', $html );
		$this->assertStringContainsString( 'Request expired', $html );
		$this->assertStringContainsString( 'Request withdrawn', $html );
		$this->assertStringContainsString( '&lt;u&gt;Nein', $html );
		$this->assertStringNotContainsString( 'by you', $html );
		$this->assertStringNotContainsString( 'by the person', $html );
		$this->assertStringNotContainsString( 'resend_confirmation', $html );
		$this->assertStringNotContainsString( 'cancel_booking', $html );
		$this->assertStringNotContainsString( 'confirm_request', $html );
	}

	public function test_abgelaufene_anfrage_hat_keine_knoepfe() {
		$this->ask();
		$this->db->rows[1]['hold_until'] = gmdate( 'Y-m-d H:i:s', time() - 60 );

		$html = $this->page( 'requests' );

		$this->assertStringContainsString( 'Request expired', $html );
		$this->assertStringNotContainsString( 'confirm_request', $html );
		$this->assertStringNotContainsString( 'cancel_booking', $html );
		$this->assertStringNotContainsString( 'class="count"', $html );
	}

	public function test_zahl_am_menue() {
		$this->ask();
		$this->ask( array( 'email' => 'b@kundin.example' ), 1 );
		$this->ask( array( 'email' => 'c@kundin.example' ), 2 );
		$this->db->rows[2]['hold_until'] = gmdate( 'Y-m-d H:i:s', time() - 60 ); // abgelaufen
		$this->db->rows[3]['status']     = 'declined';

		$GLOBALS['menu'] = array(
			5  => array( 'Posts', 'edit_posts', 'edit.php' ),
			26 => array( 'Bookings', 'manage_options', 'ffbooking-bookings' ),
		);
		FFBooking_Admin::menu_bubble();

		$this->assertSame( 'Posts', $GLOBALS['menu'][5][0] );
		$this->assertSame( 'Bookings <span class="awaiting-mod count-1"><span class="pending-count" aria-hidden="true">1</span><span class="screen-reader-text">1 open request</span></span>', $GLOBALS['menu'][26][0] );
	}

	public function test_ohne_offene_anfragen_oder_recht_keine_zahl() {
		$GLOBALS['menu'] = array( 26 => array( 'Bookings', 'manage_options', 'ffbooking-bookings' ) );
		FFBooking_Admin::menu_bubble();
		$this->assertSame( 'Bookings', $GLOBALS['menu'][26][0] );

		$this->ask();
		$GLOBALS['ffbooking_test_can'] = false;
		FFBooking_Admin::menu_bubble();
		$this->assertSame( 'Bookings', $GLOBALS['menu'][26][0] );
	}

	public function test_termintyp_felder_anfrage() {
		$on = FFBooking_Admin::event_data_from_input(
			array(
				'approval_section'  => '1',
				'requires_approval' => '1',
				'hold_hours'        => '24',
			)
		);
		$this->assertTrue( $on['requires_approval'] );
		$this->assertSame( '24', $on['hold_hours'] );

		$off = FFBooking_Admin::event_data_from_input( array( 'approval_section' => '1' ) );
		$this->assertFalse( $off['requires_approval'], 'Leeres Kaestchen schaltet aus.' );
		$this->assertSame( 72, FFBooking_Event_Types::mail_fields( $off )['hold_hours'] );

		$without = FFBooking_Admin::event_data_from_input( array() );
		$this->assertArrayNotHasKey( 'requires_approval', $without, 'Ohne das Formular bleibt der gespeicherte Wert.' );
	}
}
