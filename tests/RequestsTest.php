<?php
/**
 * Version 1.10, BP-86: Buchung als Anfrage. Annehmen, entscheiden, zurueckziehen, verfallen, samt Mails.
 *
 * Zu jeder Zeile aus Abschnitt 3 von docs/PLAN-1.10.md steht hier oder in PendingBookingsTest ein Test.
 *
 * @package FinesFinestBooking
 */

require_once __DIR__ . '/HistoryTest.php';

class RequestsTest extends FFBooking_Nachpruefung_Test_Case {

	const APPROVAL = array(
		'requires_approval' => '1',
		'hold_hours'        => '48',
	);

	protected function setUp(): void {
		parent::setUp();
		$this->db                               = new FFBooking_History_Wpdb();
		$GLOBALS['wpdb']                        = $this->db;
		$GLOBALS['ffbooking_test_locale']       = 'de_DE';
		$GLOBALS['ffbooking_test_locale_stack'] = array();
		update_option( 'ffbooking_db_version', FFBOOKING_DB_VERSION );
		update_option( FFBooking_Install::REVISION_OPTION, FFBooking_Install::SCHEMA_REVISION );
		$GLOBALS['ffbooking_test_settings']['booking_page_url'] = 'https://example.com/termin/';
		$this->type( self::APPROVAL );
		// Ohne Google, wo ein Test es nicht ausdruecklich braucht.
		update_option( FFBooking_Google::OPTION, array() );
	}

	protected function tearDown(): void {
		unset( $GLOBALS['ffbooking_test_mail_fail'], $GLOBALS['ffbooking_test_upload_basedir'] );
		$GLOBALS['ffbooking_test_locale']       = 'de_DE';
		$GLOBALS['ffbooking_test_locale_stack'] = array();
		parent::tearDown();
	}

	/*
	 * Helfer.
	 */

	private function ask( $days = 0, array $data = array() ) {
		$id = FFBooking_Bookings::create(
			FFBooking_Event_Types::get( 1 ),
			$this->start()->modify( '+' . $days . ' days' ),
			array_merge(
				array(
					'name'    => 'Maria Muster',
					'email'   => 'maria@kundin.example',
					'phone'   => '0151 2345678',
					'source'  => 'Startseite',
					'answers' => array( 'Anliegen' => 'Neue Website' ),
					'consent' => true,
				),
				$data
			),
			array( 'status' => 'pending' )
		);

		return $id;
	}

	private function booking_row( $id = 1 ) {
		return $this->db->rows[ $id ];
	}

	/**
	 * Laesst die Frist einer Anfrage ablaufen.
	 */
	private function run_out( $id = 1, $minutes = 1 ) {
		$this->db->rows[ $id ]['hold_until'] = gmdate( 'Y-m-d H:i:s', time() - 60 * $minutes );
	}

	private function book( array $params = array() ) {
		return FFBooking_Rest::book(
			new WP_REST_Request(
				array_merge(
					FFBooking_Rest_Probe::guard(),
					array(
						'event'   => 'erstgespraech',
						'start'   => $this->start()->format( 'Y-m-d\TH:i:s\Z' ),
						'name'    => 'Maria Muster',
						'email'   => 'maria@kundin.example',
						'consent' => true,
					),
					$params
				)
			)
		);
	}

	private function cancel_request( $key ) {
		return FFBooking_Rest::cancel( new WP_REST_Request( array_merge( FFBooking_Rest_Probe::guard(), array( 'cancel_token' => $key ) ) ) );
	}

	private function get_page( $key ) {
		return FFBooking_Requests::page( 'GET', $key );
	}

	private function post_page( $key, $do, $message = '', $age = 10 ) {
		$guard = FFBooking_Rest_Probe::guard( $age );

		return FFBooking_Requests::page(
			'POST',
			$key,
			array(
				'do'      => $do,
				'issued'  => (string) $guard['issued'],
				'token'   => $guard['token'],
				'message' => $message,
			)
		);
	}

	private function code( $result ) {
		return is_wp_error( $result ) ? $result->get_error_code() : $result;
	}

	private function status_of( $id = 1 ) {
		return $this->db->rows[ $id ]['status'];
	}

	private function recipients() {
		return array_column( $GLOBALS['ffbooking_test_mails'], 'to' );
	}

	private function subjects() {
		return array_column( $GLOBALS['ffbooking_test_mails'], 'subject' );
	}

	private function reset_mails() {
		$GLOBALS['ffbooking_test_mails'] = array();
	}

	/**
	 * Verlauf als "ereignis wer mail".
	 */
	private function history() {
		return array_map(
			static function ( $row ) {
				$detail = '' !== $row['detail'] ? json_decode( $row['detail'], true ) : array();
				return trim( $row['event'] . ' ' . $row['actor'] . ' ' . ( isset( $detail['mail'] ) ? $detail['mail'] : '' ) );
			},
			$this->db->history
		);
	}

	/*
	 * 1. Buchen als Anfrage (Abschnitt 3: rest book(), create()).
	 */

	public function test_buchung_mit_anfrage_ohne_google_eintrag_und_ohne_brevo_kontakt() {
		$this->connect();
		$GLOBALS['ffbooking_test_http'] = array( $this->free() );

		$response = $this->book();

		$this->assertSame( 201, $response->get_status() );
		$row = $this->booking_row();
		$this->assertSame(
			array(
				'ok'       => true,
				'request'  => true,
				'when'     => FFBooking_Mailer::format_datetime( $row['start_utc'] ),
				'deadline' => FFBooking_Mailer::format_datetime( $row['hold_until'] ),
				'meet_url' => '',
				'email'    => 'maria@kundin.example',
				'location' => 'meet',
			),
			$response->get_data()
		);
		$this->assertSame( 'pending', $row['status'] );
		$this->assertSame( '', $row['google_event_id'] );
		$this->assertCount( 1, $this->calls(), 'Nur die Frage nach freien Zeiten.' );
		$this->assertStringContainsString( '/freeBusy', $this->calls()[0]['url'] );
		$this->assertSame( array( 'maria@kundin.example', 'fine@example.com' ), $this->recipients() );
		$this->assertSame( array( 'requested person', 'mail_sent plugin request_received', 'mail_sent plugin operator_request' ), $this->history() );
		foreach ( array( 'ffbooking_booking_ready', 'ffbooking_booking_created' ) as $hook ) {
			$this->assertStringNotContainsString( $hook, (string) json_encode( $GLOBALS['ffbooking_test_actions'] ) );
		}
		$this->assertStringNotContainsString( $row['operator_token'], (string) json_encode( $response->get_data() ) );
		$this->assertStringNotContainsString( $row['token'], (string) json_encode( $response->get_data() ) );
	}

	public function test_termintyp_ohne_anfrage_bucht_wie_vorher() {
		$this->type();
		$this->connect();
		$GLOBALS['ffbooking_test_http'] = array(
			$this->free(),
			array( 200, array( 'id' => 'g77', 'hangoutLink' => 'https://meet.google.com/abc-defg-hij' ) ),
			array( 201, array( 'id' => 1 ) ),
		);

		$response = $this->book();

		$this->assertSame( array( 'ok', 'when', 'meet_url', 'email', 'location' ), array_keys( $response->get_data() ), 'Antwort ohne neue Felder.' );
		$this->assertSame( 'https://meet.google.com/abc-defg-hij', $response->get_data()['meet_url'] );
		$this->assertSame( 'confirmed', $this->status_of() );
		$this->assertNull( $this->booking_row()['hold_until'] );
		$this->assertCount( 3, $this->calls(), 'Freie Zeiten, Google-Eintrag, Brevo-Kontakt.' );
		$this->assertSame( array( 'maria@kundin.example', 'fine@example.com' ), $this->recipients() );
		$this->assertStringContainsString( 'mail_sent plugin confirmation', implode( "\n", $this->history() ) );
	}

	public function test_scheitern_beide_mails_bleibt_die_anfrage() {
		$GLOBALS['ffbooking_test_mail_fail'] = true;
		$this->assertSame( 201, $this->book()->get_status() );
		$this->assertSame( 'pending', $this->status_of() );
		$this->assertContains( 'mail_failed plugin operator_request', $this->history() );
	}

	/*
	 * 8. Hoechstens drei offene Anfragen je Mailadresse.
	 */

	public function test_hoechstens_drei_offene_anfragen_je_adresse() {
		$this->assertSame( 3, FFBooking_Bookings::MAX_OPEN_REQUESTS );
		for ( $i = 0; $i < 3; $i++ ) {
			$this->assertIsInt( $this->ask( $i, array( 'email' => 0 === $i ? 'MARIA@Kundin.example' : 'maria@kundin.example' ) ) );
		}
		$fourth = $this->ask( 3, array( 'email' => 'Maria@kundin.EXAMPLE' ) );

		$this->assertSame( 'ffbooking_too_many_requests', $this->code( $fourth ), 'Gross- und Kleinschreibung zaehlt nicht.' );
		$this->assertNotSame( '', $fourth->get_error_message() );
		$this->assertCount( 3, $this->db->rows );
		$this->assertFalse( $this->db->locked, 'Die Sperre ist wieder frei.' );
		$this->assertIsInt( $this->ask( 3, array( 'email' => 'andere@kundin.example' ) ), 'Andere Adresse.' );

		$this->run_out( 1 );
		$this->assertIsInt( $this->ask( 4 ), 'Eine abgelaufene zaehlt nicht mehr.' );
	}

	public function test_limit_gilt_auch_ueber_die_schnittstelle_und_nicht_fuer_termine() {
		for ( $i = 1; $i <= 3; $i++ ) {
			$this->ask( $i );
		}
		$this->assertSame( 'ffbooking_too_many_requests', $this->code( $this->book() ) );
		$this->assertSame( array(), $GLOBALS['ffbooking_test_mails'] );

		$this->type();
		$GLOBALS['ffbooking_test_http'] = array( array( 201, array( 'id' => 1 ) ) );
		$this->assertSame( 201, $this->book()->get_status(), 'Eine normale Buchung geht weiter.' );
	}

	/*
	 * 2. Entscheidungsseite.
	 */

	public function test_oeffnen_aendert_nichts() {
		$id  = $this->ask();
		$row = $this->booking_row();
		$this->connect();
		$history = $this->db->history;

		foreach ( array( 'GET', 'HEAD' ) as $method ) {
			// Auch mit den Feldern des Formulars in der Anfrage: Nur POST entscheidet.
			$page = FFBooking_Requests::page( $method, $row['operator_token'], array_merge( array_map( 'strval', FFBooking_Rest_Probe::guard() ), array( 'do' => 'confirm', 'message' => '' ) ) );
			$this->assertSame( 200, $page['status'] );
		}

		$this->assertSame( $row, $this->booking_row( $id ) );
		$this->assertSame( $history, $this->db->history );
		$this->assertSame( array(), $this->calls() );
		$this->assertSame( array(), $GLOBALS['ffbooking_test_mails'] );

		$html = $page['html'];
		$this->assertSame( 2, substr_count( $html, '<form method="post"' ) );
		foreach ( array( 'Erstgespräch', 'Maria Muster', 'maria@kundin.example', '0151 2345678', 'Anliegen', 'Neue Website', FFBooking_Mailer::format_datetime( $row['hold_until'] ), 'value="confirm"', 'value="decline"' ) as $text ) {
			$this->assertStringContainsString( $text, $html );
		}
		$this->assertStringNotContainsString( $row['token'], $html, 'Der Schluessel der Person gehoert nicht hierher.' );
	}

	public function test_falsche_schluessel_werden_abgewiesen() {
		$this->ask();
		$row  = $this->booking_row();
		$good = $row['operator_token'];

		$keys = array(
			'leer'              => '',
			'fremd'             => str_repeat( 'e', 48 ),
			'der Person'        => $row['token'],
			'mit Anhang'        => $good . 'a',
			'Zeilenumbruch'     => $good . "\n",
			'Grossbuchstaben'   => strtoupper( $good ) === $good ? 'X' . $good : strtoupper( $good ),
			'mit Fremdzeichen'  => substr( $good, 0, 24 ) . '-' . substr( $good, 24 ),
			'Kuerzung'          => substr( $good, 0, 47 ),
			'Praefix'           => 'r-' . $good,
			'kein Text'         => array( $good ),
		);
		$body = null;
		foreach ( $keys as $name => $key ) {
			foreach ( array( $this->get_page( $key ), $this->post_page( $key, 'confirm' ), $this->post_page( $key, 'decline' ) ) as $page ) {
				$this->assertSame( 404, $page['status'], $name );
				$body = null === $body ? $page['html'] : $body;
				$this->assertSame( $body, $page['html'], 'Alle bekommen dieselbe Antwort: ' . $name );
			}
		}
		$this->assertStringNotContainsString( 'Maria', $body );
		$this->assertSame( $row, $this->booking_row() );
		$this->assertSame( array(), $GLOBALS['ffbooking_test_mails'] );
	}

	public function test_schluessel_der_betreiberin_zieht_nichts_zurueck() {
		$this->ask();
		$row = $this->booking_row();
		foreach ( array( $row['operator_token'], 'r-' . $row['operator_token'], '', 'r-', 'r-' . substr( $row['token'], 0, 20 ) . '-' . substr( $row['token'], 20 ) ) as $key ) {
			$this->assertSame( 'ffbooking_not_found', $this->code( $this->cancel_request( $key ) ), $key );
		}
		$this->assertSame( $row, $this->booking_row() );
	}

	public function test_kopfzeilen_andere_methoden_und_begrenzung() {
		$this->ask();
		$key = $this->booking_row()['operator_token'];

		foreach ( array( $this->get_page( $key ), $this->get_page( 'x' ), FFBooking_Requests::page( 'PUT', $key ) ) as $page ) {
			$this->assertStringContainsString( 'no-store', $page['headers']['Cache-Control'] );
			$this->assertStringContainsString( 'noindex', $page['headers']['X-Robots-Tag'] );
			$this->assertSame( 'no-referrer', $page['headers']['Referrer-Policy'] );
			$this->assertSame( 'DENY', $page['headers']['X-Frame-Options'] );
		}
		$this->assertSame( 405, $page['status'] );

		$GLOBALS['ffbooking_test_transients'] = array();
		for ( $i = 0; $i < FFBooking_Requests::PAGE_LIMIT; $i++ ) {
			$this->assertSame( 404, $this->get_page( str_repeat( 'e', 48 ) )['status'] );
		}
		$this->assertSame( 429, $this->get_page( str_repeat( 'e', 48 ) )['status'] );
		$this->assertSame( 429, $this->post_page( str_repeat( 'e', 48 ), 'confirm' )['status'] );

		// Hinter einem Proxy teilen sich alle eine Adresse. Fremde duerfen die Betreiber*in nicht aussperren.
		for ( $i = 0; $i < 3; $i++ ) {
			$this->assertSame( 200, $this->get_page( $key )['status'], 'Ein richtiger Schluessel geht immer durch.' );
		}
	}

	/**
	 * C12: Nach dem Zurueckziehen und in den Mails "Abgelehnt" und "Verfallen" geht es zur Buchungsseite.
	 */
	public function test_andere_zeit_anfragen() {
		$GLOBALS['ffbooking_test_settings']['booking_page_url'] = 'https://example.com/termin/';
		$this->ask();
		$row  = $this->booking_row();
		$link = '<a href="https://example.com/termin/">Request another time</a>';

		$html = FFBooking_Shortcode::render_cancel( $row['token'] );
		$this->assertStringContainsString( 'data-ffb-after hidden><p>' . $link, $html, 'Erst nach dem Zurueckziehen sichtbar.' );
		$this->db->rows[ (int) $row['id'] ]['status'] = 'withdrawn';
		$this->assertStringContainsString( 'data-ffb-after><p>' . $link, FFBooking_Shortcode::render_cancel( $row['token'] ) );

		$event = FFBooking_Event_Types::get( 1 );
		foreach ( array( 'request_declined' => 'Request another time', 'request_expired' => 'Request another time', 'cancellation' => 'Book a new appointment' ) as $key => $button ) {
			$this->assertStringContainsString( '>' . $button . '</a>', FFBooking_Mailer::render( $key, $row, array( 'event' => $event ) )['html'], $key );
		}
	}

	/**
	 * C12: "Anfrage erhalten" nennt die Art des Ortes, nie einen Link.
	 */
	public function test_anfrage_erhalten_nennt_den_ort_ohne_link() {
		$this->ask();
		$row  = $this->booking_row();
		$html = function ( $location, $note = '' ) use ( $row ) {
			$event = array_merge( FFBooking_Event_Types::get( 1 ), array( 'location' => $location, 'location_note' => $note ) );
			return FFBooking_Mailer::render( 'request_received', $row, array( 'event' => $event ) )['html'];
		};
		$this->assertStringContainsString( 'Google Meet', $html( 'meet' ) );
		$this->assertStringContainsString( 'In person', $html( 'inperson' ) );
		$this->assertStringContainsString( 'Musterweg 1', $html( 'inperson', 'Musterweg 1' ) );
		$zoom = $html( 'custom', 'https://zoom.example/j/123' );
		$this->assertStringNotContainsString( 'zoom.example', $zoom );
		$this->assertStringContainsString( 'you get the link with the confirmation', $zoom );
	}

	/**
	 * C2: Vor dem Absenden ist klar, dass es eine Anfrage ist.
	 */
	public function test_auswahl_kennzeichnet_terminarten_auf_anfrage() {
		$event   = array_merge( FFBooking_Event_Types::get( 1 ), array( 'requires_approval' => 1 ) );
		$other   = array_merge( $event, array( 'slug' => 'sofort', 'title' => 'Sofort', 'requires_approval' => 0 ) );
		$chooser = new ReflectionMethod( 'FFBooking_Shortcode', 'render_chooser' );
		$chooser->setAccessible( true );
		$html = $chooser->invoke( null, array( $event, $other ), 30, 'Test' );
		$this->assertSame( 1, substr_count( $html, 'on request' ) );

		$script = file_get_contents( dirname( __DIR__ ) . '/assets/ffb-frontend.js' );
		$php    = file_get_contents( dirname( __DIR__ ) . '/includes/class-ffb-shortcode.php' );
		foreach ( array( 'yourRequest', 'requestNote' ) as $text ) {
			$this->assertStringContainsString( "t( '" . $text . "'", $script );
			$this->assertStringContainsString( "'" . $text . "'", $php );
		}
	}

	public function test_richtiger_schluessel_zaehlt_nicht_als_fehlversuch() {
		$this->ask();
		$key                                  = $this->booking_row()['operator_token'];
		$GLOBALS['ffbooking_test_transients'] = array();
		for ( $i = 0; $i <= FFBooking_Requests::PAGE_LIMIT; $i++ ) {
			$this->assertSame( 200, $this->get_page( $key )['status'] );
		}
		$this->assertSame( 404, $this->get_page( str_repeat( 'e', 48 ) )['status'] );
	}

	/**
	 * A4: Der Name steht nur da, solange etwas zu entscheiden ist. Verfallen: naechster Schritt.
	 */
	public function test_name_nur_bei_offener_anfrage_und_naechster_schritt_nach_verfall() {
		$this->ask();
		$row = $this->booking_row();
		$key = $row['operator_token'];
		$this->assertStringContainsString( $row['name'], $this->get_page( $key )['html'] );

		$this->db->rows[ (int) $row['id'] ]['hold_until'] = '2020-01-01 00:00:00';
		$html = $this->get_page( $key )['html'];
		$this->assertStringNotContainsString( $row['name'], $html );
		$this->assertStringContainsString( 'enter it yourself under Bookings, Add appointment.', $html );

		$this->db->rows[ (int) $row['id'] ]['status'] = 'declined';
		$html = $this->get_page( $key )['html'];
		$this->assertStringNotContainsString( $row['name'], $html );
		$this->assertStringNotContainsString( 'enter it yourself', $html );
	}

	/**
	 * B2: Scheitert "Neue Anfrage" an die Betreiber*in, steht es im Backend, bis die Anfrage entschieden ist.
	 */
	public function test_hinweis_im_backend_wenn_die_mail_neue_anfrage_scheitert() {
		$this->ask();
		$id   = (int) $this->booking_row()['id'];
		$show = static function () {
			return FFBooking_Requests::notice_html( count( FFBooking_Requests::without_mail() ) );
		};
		$this->assertSame( array(), FFBooking_Requests::without_mail() );

		FFBooking_History::record_mail( $id, 'operator_request', false, '', 'plugin' );
		$this->assertSame( array( $id ), FFBooking_Requests::without_mail() );
		$html = $show();
		$this->assertStringContainsString( 'notice-error', $html );
		$this->assertStringContainsString( 'about 1 open request', $html );
		$this->assertStringContainsString( 'page=ffbooking-bookings&scope=requests', html_entity_decode( $html ) );

		$before = $this->db->rows[ $id ];
		$this->db->rows[ $id ]['hold_until'] = '2020-01-01 00:00:00';
		$this->assertSame( '', $show(), 'Verfallen: kein Hinweis mehr.' );
		$this->db->rows[ $id ] = array_merge( $before, array( 'status' => 'confirmed' ) );
		$this->assertSame( '', $show(), 'Entschieden: kein Hinweis mehr.' );

		$this->db->rows[ $id ] = $before;
		FFBooking_History::record_mail( $id, 'operator_request', true, '', 'plugin' );
		$this->assertSame( '', $show(), 'Spaeter doch angekommen.' );
	}

	public function test_formular_nur_von_dieser_seite_und_hoechstens_zwei_stunden_alt() {
		$this->ask();
		$row = $this->booking_row();

		$forged = array(
			$this->post_page( $row['operator_token'], 'confirm', '', 7300 ),
			FFBooking_Requests::page( 'POST', $row['operator_token'], array( 'do' => 'confirm' ) ),
			FFBooking_Requests::page( 'POST', $row['operator_token'], array( 'do' => 'confirm', 'issued' => (string) time(), 'token' => str_repeat( 'a', 64 ) ) ),
		);
		foreach ( $forged as $page ) {
			$this->assertStringContainsString( 'open for too long', $page['html'] );
			$this->assertStringContainsString( 'value="confirm"', $page['html'], 'Das Formular steht noch da, mit frischem Token.' );
		}
		$this->assertStringContainsString( 'Tut mir leid', $this->post_page( $row['operator_token'], 'decline', 'Tut mir leid', 7300 )['html'], 'Die Nachricht geht nicht verloren.' );
		$this->assertStringContainsString( 'Invalid request.', $this->post_page( $row['operator_token'], 'loeschen' )['html'] );
		$this->assertSame( $row, $this->booking_row() );
	}

	public function test_alles_wird_maskiert() {
		$this->type( array_merge( self::APPROVAL, array( 'title' => 'Typ<script>1</script>' ) ) );
		$bad = '"><script>alert(1)</script>';
		$this->ask( 0, array( 'name' => $bad, 'phone' => $bad, 'answers' => array( 'Frage' . $bad => 'Antwort' . $bad ) ) );
		$key = $this->booking_row()['operator_token'];

		foreach ( array( $this->get_page( $key ), $this->post_page( $key, 'decline', '</textarea>' . $bad, 7300 ) ) as $page ) {
			$this->assertStringNotContainsString( '<script', $page['html'] );
			$this->assertStringContainsString( '&lt;script&gt;', $page['html'] );
			$this->assertSame( 1, substr_count( $page['html'], '</textarea>' ) );
		}
		$token = $this->booking_row()['token'];
		$this->assertStringNotContainsString( '<script', FFBooking_Shortcode::render_cancel( $token ) );
		$this->assertStringNotContainsString( '<script', FFBooking_Shortcode::render_operator_cancel( $key ) );
	}

	public function test_bestaetigen_ueber_die_seite() {
		$this->ask();
		$this->connect();
		$GLOBALS['ffbooking_test_http'] = array(
			$this->free(),
			array( 200, array( 'id' => 'g77', 'hangoutLink' => 'https://meet.google.com/abc-defg-hij' ) ),
			array( 201, array( 'id' => 1 ) ),
		);

		$page = $this->post_page( $this->booking_row()['operator_token'], 'confirm' );

		$this->assertStringContainsString( 'The appointment is confirmed.', $page['html'] );
		$this->assertStringNotContainsString( '<form', $page['html'] );
		$this->assertStringContainsString( 'ffbooking_operator_cancel=', $page['html'], 'Absagen geht ab jetzt ueber den gewohnten Weg.' );
		$row = $this->booking_row();
		$this->assertSame( 'confirmed', $row['status'] );
		$this->assertSame( 'g77', $row['google_event_id'] );
		$this->assertCount( 3, $this->calls(), 'Belegte Zeiten frisch, Google-Eintrag, Brevo-Kontakt.' );
		$this->assertSame( array( 'maria@kundin.example', 'fine@example.com' ), $this->recipients() );
		$this->assertSame( array( 'requested person', 'confirmed operator', 'mail_sent plugin confirmation', 'mail_sent plugin operator_new' ), $this->history() );

		// Noch einmal abgeschickt: kein zweiter Eintrag, keine zweite Mail.
		$again = $this->post_page( $row['operator_token'], 'confirm' );
		$this->assertStringContainsString( 'This request has been confirmed.', $again['html'] );
		$this->assertCount( 3, $this->calls() );
		$this->assertCount( 2, $GLOBALS['ffbooking_test_mails'] );
	}

	public function test_konflikt_bei_google_warnt_und_trotzdem_bestaetigen_geht() {
		$this->ask();
		$row = $this->booking_row();
		$this->connect();
		$busy = array( 200, array( 'calendars' => array( self::CALENDAR => array( 'busy' => array( array( 'start' => str_replace( ' ', 'T', $row['start_utc'] ) . 'Z', 'end' => str_replace( ' ', 'T', $row['end_utc'] ) . 'Z' ) ) ) ) ) );

		$GLOBALS['ffbooking_test_http'] = array( $busy );
		$page                           = $this->post_page( $row['operator_token'], 'confirm' );
		$this->assertStringContainsString( 'Your Google Calendar now has an entry at this time.', $page['html'] );
		$this->assertStringContainsString( 'value="force"', $page['html'] );
		$this->assertStringContainsString( 'Confirm anyway', $page['html'] );
		$this->assertSame( $row, $this->booking_row() );
		$this->assertCount( 1, $this->calls() );

		$GLOBALS['ffbooking_test_http'] = array( array( 200, array( 'id' => 'g77' ) ), array( 201, array( 'id' => 1 ) ) );
		$this->assertStringContainsString( 'The appointment is confirmed.', $this->post_page( $row['operator_token'], 'force' )['html'] );
		$this->assertSame( 'confirmed', $this->status_of() );
		$this->assertCount( 3, $this->calls(), 'Beim zweiten Mal keine Frage nach belegten Zeiten.' );
	}

	public function test_eintrag_direkt_davor_oder_danach_ist_kein_konflikt() {
		$this->ask();
		$row = $this->booking_row();
		$this->connect();
		$start = strtotime( $row['start_utc'] . ' UTC' );
		$end   = strtotime( $row['end_utc'] . ' UTC' );
		$iso   = static function ( $ts ) {
			return gmdate( 'Y-m-d\TH:i:s\Z', $ts );
		};
		$GLOBALS['ffbooking_test_http'] = array( array( 200, array( 'calendars' => array( self::CALENDAR => array( 'busy' => array( array( 'start' => $iso( $start - 1800 ), 'end' => $iso( $start ) ), array( 'start' => $iso( $end ), 'end' => $iso( $end + 1800 ) ) ) ) ) ) ) );
		$this->assertFalse( FFBooking_Requests::google_conflict( $row ) );
	}

	public function test_antwortet_google_nicht_gilt_die_bestaetigung_trotzdem() {
		$this->ask();
		$this->connect();
		$GLOBALS['ffbooking_test_http'] = array( $this->down(), $this->down(), $this->down(), $this->down() );

		$page = $this->post_page( $this->booking_row()['operator_token'], 'confirm' );

		$this->assertSame( 'confirmed', $this->status_of() );
		$this->assertStringContainsString( 'The appointment is confirmed.', $page['html'] );
		$this->assertStringContainsString( 'Google Calendar did not accept the entry.', $page['html'] );
		$this->assertStringContainsString( 'ffb-message--warn', $page['html'] );
		$this->assertContains( 'maria@kundin.example', $this->recipients() );
	}

	public function test_ueberschneidung_im_plugin_wird_nie_bestaetigt() {
		$id  = $this->ask();
		$row = $this->booking_row();
		$this->connect();
		// Version 1.9.1 kennt Anfragen nicht und hat die Zeit noch einmal vergeben.
		$this->db->put( $this->row( array( 'id' => '50', 'start_utc' => $row['start_utc'], 'end_utc' => $row['end_utc'] ) ) );

		foreach ( array( false, true ) as $force ) {
			$result = FFBooking_Requests::confirm( $id, $force );
			$this->assertSame( 'ffbooking_taken', $this->code( $result ) );
			$this->assertStringContainsString( 'Another booking is already on this time.', $result->get_error_message() );
		}
		$this->assertSame( 'pending', $this->status_of() );
		$this->assertSame( array(), $this->calls() );
		$this->assertFalse( $this->db->locked );

		// Kommt sie erst dazu, waehrend dieser Aufruf auf die Sperre wartet, zaehlt die Pruefung unter der Sperre.
		unset( $this->db->rows[50] );
		update_option( FFBooking_Google::OPTION, array() );
		$other             = $this->row( array( 'id' => '51', 'start_utc' => $row['start_utc'], 'end_utc' => $row['end_utc'] ) );
		$this->db->on_lock = static function ( $db ) use ( $other ) {
			$db->put( $other );
		};
		$this->assertSame( 'ffbooking_taken', $this->code( FFBooking_Requests::confirm( $id ) ) );
		$this->assertSame( array(), $GLOBALS['ffbooking_test_mails'] );
	}

	public function test_ablehnen_mit_nachricht() {
		$this->ask();
		$row  = $this->booking_row();
		$page = $this->post_page( $row['operator_token'], 'decline', "Da bin ich <b>unterwegs</b>.\nPasst die Woche danach?" );

		$this->assertStringContainsString( 'The request is declined. The person has been informed by email.', $page['html'] );
		$this->assertStringNotContainsString( '<form', $page['html'] );
		$this->assertStringNotContainsString( 'maria@kundin.example', $page['html'], 'Nach der Entscheidung keine Kontaktdaten mehr.' );
		$this->assertSame( 'declined', $this->status_of() );
		$this->assertSame( '', $this->booking_row()['cancelled_by'] );
		$this->assertSame( array( 'maria@kundin.example' ), $this->recipients() );
		$this->assertSame( array(), $this->calls(), 'Weder Google noch Brevo.' );
		$this->assertSame( array( 'requested person', 'declined operator', 'mail_sent plugin request_declined' ), $this->history() );

		$html = FFBooking_Mailer::render( 'request_declined', $this->booking_row() )['html'];
		$this->assertStringContainsString( 'Passt die Woche danach?', $html );
		$this->assertStringNotContainsString( '<b>unterwegs', $html );
		$this->assertStringContainsString( 'https://example.com/termin/', $html, 'Link zur Buchungsseite.' );

		$this->assertStringContainsString( 'This request has been declined.', $this->post_page( $row['operator_token'], 'confirm' )['html'] );
		$this->assertSame( 'declined', $this->status_of() );
		$this->assertCount( 1, $GLOBALS['ffbooking_test_mails'] );
	}

	public function test_bestaetigen_ohne_mail_sagt_es() {
		$this->ask();
		$GLOBALS['ffbooking_test_mail_fail'] = true;
		$page = $this->post_page( $this->booking_row()['operator_token'], 'confirm' );
		unset( $GLOBALS['ffbooking_test_mail_fail'] );

		$this->assertSame( 'confirmed', $this->status_of() );
		$this->assertStringContainsString( 'The appointment is confirmed, but the email could not be sent.', $page['html'] );
		$this->assertStringNotContainsString( 'The person gets an email', $page['html'] );
		$this->assertStringContainsString( 'ffb-message--warn', $page['html'] );
	}

	public function test_ablehnen_ohne_mail_sagt_es() {
		$this->ask();
		$GLOBALS['ffbooking_test_mail_fail'] = true;
		$page                                = $this->post_page( $this->booking_row()['operator_token'], 'decline' );
		$this->assertStringContainsString( 'the email could not be sent', $page['html'] );
		$this->assertSame( 'declined', $this->status_of() );
	}

	/*
	 * 3. Zurueckziehen durch die Person (Abschnitt 3: rest do_cancel(), shortcode Absage-Seiten).
	 */

	public function test_seite_zum_zurueckziehen() {
		$this->ask();
		$row  = $this->booking_row();
		$html = FFBooking_Shortcode::render_cancel( $row['token'] );

		$this->assertStringContainsString( 'data-token="r-' . $row['token'] . '"', $html );
		$this->assertStringContainsString( 'Yes, withdraw request', $html );
		$this->assertStringContainsString( 'data-ffb-cancel-confirm', $html );
		$this->assertStringNotContainsString( 'Cancel appointment', $html );
		$this->assertStringNotContainsString( 'ffbooking_reschedule', $html );
		$this->assertStringNotContainsString( $row['operator_token'], $html );
		$this->assertSame( $row, $this->booking_row(), 'Das Oeffnen aendert nichts.' );
	}

	public function test_zurueckziehen_ueber_die_schnittstelle() {
		$this->ask();
		$row = $this->booking_row();

		$response = $this->cancel_request( 'r-' . $row['token'] );
		$this->assertSame( 200, $response->get_status() );
		$this->assertStringContainsString( 'Your request is withdrawn.', $response->get_data()['message'] );
		$this->assertSame( 'withdrawn', $this->status_of() );
		$this->assertSame( array( 'fine@example.com' ), $this->recipients(), 'Nur die Betreiber*in, die Person hat es eben selbst getan.' );
		$this->assertStringContainsString( 'Request withdrawn: Maria Muster', $this->subjects()[0] );
		$this->assertSame( array(), $this->calls() );
		$this->assertSame( array( 'requested person', 'withdrawn person', 'mail_sent plugin operator_withdrawn' ), $this->history() );
		$this->assertStringNotContainsString( 'cancelled', (string) json_encode( $GLOBALS['ffbooking_test_actions'] ), 'on_cancelled() laeuft fuer Anfragen nicht.' );

		$again = $this->cancel_request( 'r-' . $row['token'] );
		$this->assertSame( 'This request has been withdrawn.', $again->get_data()['message'] );
		$this->assertCount( 1, $GLOBALS['ffbooking_test_mails'] );
	}

	public function test_zurueckziehen_auch_ohne_praefix_solange_offen() {
		$this->ask();
		$this->assertSame( 200, $this->cancel_request( $this->booking_row()['token'] )->get_status() );
		$this->assertSame( 'withdrawn', $this->status_of() );
	}

	public function test_zurueckziehen_sagt_keinen_bestaetigten_termin_ab() {
		$id  = $this->ask();
		$row = $this->booking_row();
		FFBooking_Bookings::confirm_pending( $id );

		$result = $this->cancel_request( 'r-' . $row['token'] );
		$this->assertSame( 'ffbooking_confirmed', $this->code( $result ) );
		$this->assertSame( 'confirmed', $this->status_of() );

		$this->assertSame( 200, $this->cancel_request( $row['token'] )->get_status(), 'Die Absage selbst geht wie immer.' );
		$this->assertSame( 'cancelled', $this->status_of() );
	}

	public function test_absage_seite_und_schnittstelle_nennen_den_stand() {
		$this->ask();
		$row   = $this->booking_row();
		$texts = array(
			'declined'  => 'This request has been declined.',
			'expired'   => 'This request has expired.',
			'withdrawn' => 'This request has been withdrawn.',
		);
		foreach ( $texts as $status => $text ) {
			$this->db->rows[1]['status'] = $status;
			foreach ( array( FFBooking_Shortcode::render_cancel( $row['token'] ), FFBooking_Shortcode::render_operator_cancel( $row['operator_token'] ) ) as $html ) {
				$this->assertStringContainsString( $text, $html );
				$this->assertStringNotContainsString( '<button', $html );
			}
			$this->assertSame( $text, $this->cancel_request( $row['token'] )->get_data()['message'] );
			$operator = FFBooking_Rest::operator_cancel( new WP_REST_Request( array_merge( FFBooking_Rest_Probe::guard(), array( 'operator_token' => $row['operator_token'] ) ) ) );
			$this->assertSame( $text, $operator->get_data()['message'] );
			$this->assertSame( $status, $this->status_of() );
		}

		// Frist vorbei, der Dienst lief noch nicht: zaehlt schon als verfallen.
		$this->db->rows[1]['status'] = 'pending';
		$this->run_out();
		$this->assertStringContainsString( 'This request has expired.', FFBooking_Shortcode::render_cancel( $row['token'] ) );
		$this->assertStringContainsString( 'This request has expired.', $this->get_page( $row['operator_token'] )['html'] );
		$this->assertStringContainsString( 'This request has expired.', $this->post_page( $row['operator_token'], 'confirm' )['html'] );
		$this->assertStringContainsString( 'This request has expired.', $this->post_page( $row['operator_token'], 'decline' )['html'] );
		$this->assertSame( 'This request has expired.', $this->cancel_request( 'r-' . $row['token'] )->get_data()['message'] );
		$this->assertSame( 'pending', $this->status_of(), 'Verfallen laesst nur der Dienst, dann mit Mail.' );
		$this->assertSame( array(), $GLOBALS['ffbooking_test_mails'] );
	}

	public function test_absage_durch_die_betreiberin_fuehrt_zur_entscheidung() {
		$this->ask();
		$row  = $this->booking_row();
		$html = FFBooking_Shortcode::render_operator_cancel( $row['operator_token'] );
		$this->assertStringContainsString( 'ffbooking_request=' . $row['operator_token'], $html );
		$this->assertStringNotContainsString( '<button', $html );

		$result = FFBooking_Rest::operator_cancel( new WP_REST_Request( array_merge( FFBooking_Rest_Probe::guard(), array( 'operator_token' => $row['operator_token'] ) ) ) );
		$this->assertSame( 'ffbooking_pending', $this->code( $result ) );
		$this->assertSame( $row, $this->booking_row() );
	}

	/**
	 * Entscheidungslink und Absage-Link der Betreiber*in tragen denselben Schluessel. Darum gilt auch hier:
	 * Der Name steht nur da, solange es etwas abzusagen gibt.
	 */
	public function test_absage_seite_der_betreiberin_zeigt_den_namen_nur_bei_kommenden_terminen() {
		$this->ask();
		$row = $this->booking_row();
		$id  = (int) $row['id'];
		$key = $row['operator_token'];

		$this->db->rows[ $id ]['status']    = 'confirmed';
		$this->db->rows[ $id ]['start_utc'] = gmdate( 'Y-m-d H:i:s', time() + DAY_IN_SECONDS );
		$this->assertStringContainsString( $row['name'], FFBooking_Shortcode::render_operator_cancel( $key ) );

		$this->db->rows[ $id ]['start_utc'] = '2020-01-01 09:00:00';
		$html = FFBooking_Shortcode::render_operator_cancel( $key );
		$this->assertStringContainsString( 'This appointment is in the past.', $html );
		$this->assertStringNotContainsString( $row['name'], $html );

		$this->db->rows[ $id ]['status'] = 'cancelled';
		$html = FFBooking_Shortcode::render_operator_cancel( $key );
		$this->assertStringContainsString( 'This appointment has already been cancelled.', $html );
		$this->assertStringNotContainsString( $row['name'], $html );
	}

	public function test_absage_seite_eines_termins_bleibt_wie_sie_war() {
		$this->type();
		$this->db->put( $this->row() );
		$html = FFBooking_Shortcode::render_cancel( str_repeat( 'ab', 24 ) );
		$this->assertStringContainsString( 'data-token="' . str_repeat( 'ab', 24 ) . '"', $html );
		$this->assertStringContainsString( 'ffbooking_reschedule=', $html );
	}

	/*
	 * 4. Gleichzeitige Aufrufe.
	 */

	public function test_bestaetigen_und_zurueckziehen_gleichzeitig_ergibt_ein_ergebnis() {
		// Die Person zieht zurueck, waehrend das Bestaetigen auf die Sperre wartet.
		$id                = $this->ask();
		$this->db->on_lock = static function ( $db ) use ( $id ) {
			$db->locked = false; // Der andere Aufruf laeuft vor diesem durch.
			FFBooking_Requests::withdraw( $id );
			$db->locked = true;
		};
		$result = FFBooking_Requests::confirm( $id );
		$this->assertSame( 'ffbooking_not_pending', $this->code( $result ) );
		$this->assertSame( 'This request has been withdrawn.', $result->get_error_message() );
		$this->assertSame( 'withdrawn', $this->status_of( $id ) );
		$this->assertSame( array( 'fine@example.com' ), $this->recipients(), 'Nur die Mail zum Zurueckziehen.' );

		// Umgekehrt: Bestaetigt, waehrend das Zurueckziehen wartet.
		$this->reset_mails();
		$id2                            = $this->ask( 1 );
		$GLOBALS['ffbooking_test_http'] = array( array( 201, array( 'id' => 1 ) ) );
		$this->db->on_lock              = static function ( $db ) use ( $id2 ) {
			FFBooking_Requests::confirm( $id2 );
			$db->locked = true;
		};
		$this->assertSame( 'ffbooking_not_pending', $this->code( FFBooking_Requests::withdraw( $id2 ) ) );
		$this->assertSame( 'confirmed', $this->status_of( $id2 ) );
		$this->assertSame( array( 'maria@kundin.example', 'fine@example.com' ), $this->recipients(), 'Nur die beiden Mails zur Bestaetigung.' );
	}

	public function test_ohne_sperren_entscheidet_die_bedingung_im_update() {
		// Kennt die Datenbank kein GET_LOCK, liest ein Aufruf womoeglich noch pending, obwohl schon entschieden ist.
		$this->db->lock = null;
		foreach ( array( 'decline', 'withdraw' ) as $days => $action ) {
			$id    = $this->ask( $days );
			$stale = $this->booking_row( $id );
			$db    = new class() extends FFBooking_History_Wpdb {
				public $stale = null;
				public function get_row( $query, $output = null ) {
					$row = parent::get_row( $query, $output );
					if ( $this->stale && false !== strpos( $query, 'ffbooking_bookings' ) ) {
						$row         = $this->stale;
						$this->stale = null;
					}
					return $row;
				}
			};
			$db->lock                         = null;
			$db->types                        = $this->db->types;
			$db->rows                         = array( $id => array_merge( $stale, array( 'status' => 'confirmed' ) ) );
			$db->stale                        = $stale;
			$GLOBALS['wpdb']                  = $db;
			$this->assertSame( 'ffbooking_not_pending', $this->code( FFBooking_Requests::$action( $id ) ), $action );
			$this->assertSame( 'confirmed', $db->rows[ $id ]['status'] );
			$this->assertSame( array(), $db->history );
			$GLOBALS['wpdb'] = $this->db;
		}
		$this->assertSame( array(), $GLOBALS['ffbooking_test_mails'] );
	}

	public function test_beenden_nur_unter_der_sperre_und_nur_aus_offen() {
		$id = $this->ask();
		$this->assertSame( 0, $this->db->unlocked_writes );
		FFBooking_Requests::decline( $id, 'Nein' );
		$this->assertSame( 0, $this->db->unlocked_writes );
		$this->assertFalse( $this->db->locked );

		$this->reset_mails();
		foreach ( array( 'confirmed', 'cancelled', 'declined', 'expired', 'withdrawn' ) as $status ) {
			$this->db->rows[ $id ]['status'] = $status;
			foreach ( array( 'declined', 'withdrawn', 'expired' ) as $to ) {
				$this->assertSame( 'ffbooking_not_pending', $this->code( FFBooking_Bookings::end_pending( $id, $to ) ) );
			}
			$this->assertSame( $status, $this->status_of( $id ) );
		}
		$this->assertSame( 'ffbooking_db', $this->code( FFBooking_Bookings::end_pending( $id, 'confirmed' ) ), 'Nur die drei Enden einer Anfrage.' );
		$this->assertSame( 'ffbooking_not_found', $this->code( FFBooking_Requests::withdraw( 99 ) ) );
		$this->assertNotSame( '', FFBooking_Requests::withdraw( 99 )->get_error_message() );

		$open           = $this->ask( 1 );
		$this->db->lock = 0;
		foreach ( array( FFBooking_Requests::confirm( $open ), FFBooking_Requests::decline( $open ), FFBooking_Requests::withdraw( $open ) ) as $result ) {
			$this->assertSame( 'ffbooking_locked', $this->code( $result ) );
			$this->assertNotSame( '', $result->get_error_message() );
		}
		$blocked = $this->cancel_request( 'r-' . $this->booking_row( $open )['token'] );
		$this->assertSame( array( 'status' => 503 ), $blocked->get_error_data(), 'Die Person sieht keinen Erfolg, solange die Anfrage steht.' );
		$this->assertSame( array(), $GLOBALS['ffbooking_test_mails'] );
	}

	/*
	 * 5. Verfall im 15-Minuten-Dienst (Abschnitt 3: 15-Minuten-Dienst, count_upcoming(), in_range()).
	 */

	public function test_verfall_schickt_genau_eine_mail() {
		$id = $this->ask();
		$this->ask( 1 );
		$this->run_out( $id );

		FFBooking_Cron::send_reminders();
		FFBooking_Cron::send_reminders();

		$this->assertSame( 'expired', $this->status_of( $id ) );
		$this->assertSame( 'pending', $this->status_of( 2 ), 'Die andere laeuft weiter.' );
		$this->assertSame( array( 'maria@kundin.example' ), $this->recipients() );
		$this->assertStringContainsString( 'Request expired', $this->subjects()[0] );
		$this->assertSame( array(), $this->calls() );
		$this->assertSame( array( 'requested person', 'requested person', 'expired plugin', 'mail_sent plugin request_expired' ), $this->history() );
	}

	public function test_gescheiterte_mail_oeffnet_die_anfrage_nicht_wieder() {
		$id = $this->ask();
		$this->run_out( $id );
		$GLOBALS['ffbooking_test_mail_fail'] = true;
		FFBooking_Cron::send_reminders();
		$this->assertSame( 'expired', $this->status_of( $id ) );
		unset( $GLOBALS['ffbooking_test_mail_fail'] );

		FFBooking_Cron::send_reminders();
		$this->assertSame( array(), $GLOBALS['ffbooking_test_mails'], 'Auch der naechste Lauf holt sie nicht nach.' );
		$this->assertContains( 'mail_failed plugin request_expired', $this->history() );
	}

	public function test_hoechstens_fuenfzig_je_lauf_die_aeltesten_zuerst() {
		$this->ask();
		$row            = $this->booking_row();
		$this->db->rows = array();
		for ( $i = 1; $i <= 53; $i++ ) {
			$this->db->put( array_merge( $row, array( 'id' => (string) $i ) ) );
			$this->run_out( $i, $i );
		}

		$this->assertSame( 50, FFBooking_Requests::expire_due() );
		$this->assertSame( array( 1, 2, 3 ), array_keys( array_filter( $this->db->rows, static function ( $r ) { return 'pending' === $r['status']; } ) ) );
		$this->assertCount( 50, $GLOBALS['ffbooking_test_mails'] );
		$this->assertSame( 3, FFBooking_Requests::expire_due() );
		$this->assertSame( 0, FFBooking_Requests::expire_due() );
	}

	public function test_zwei_laeufe_gleichzeitig_eine_mail() {
		$id = $this->ask();
		$this->run_out( $id );
		$this->db->on_lock = static function ( $db ) {
			FFBooking_Requests::expire_due(); // Der andere Lauf ist schneller.
			$db->locked = true;
		};
		$this->assertSame( 0, FFBooking_Requests::expire_due() );
		$this->assertCount( 1, $GLOBALS['ffbooking_test_mails'] );
	}

	public function test_belegte_sperre_beendet_den_lauf_ohne_zu_warten() {
		foreach ( array( 0, 1, 2 ) as $days ) {
			$this->run_out( $this->ask( $days ) );
		}
		$this->db->lock    = 0;
		$this->db->queries = array();
		$this->assertSame( 0, FFBooking_Requests::expire_due() );
		$this->assertCount( 1, preg_grep( '/GET_LOCK/', $this->db->queries ), 'Nur ein Versuch, jeder wartet fuenf Sekunden.' );
	}

	public function test_vor_der_frist_verfaellt_nichts() {
		$id = $this->ask();
		$this->assertSame( 0, FFBooking_Requests::expire_due() );
		$this->assertSame( 'ffbooking_not_due', $this->code( FFBooking_Bookings::end_pending( $id, 'expired' ) ) );
		$this->db->rows[ $id ]['hold_until'] = null;
		$this->assertSame( 1, FFBooking_Requests::expire_due(), 'Eine Anfrage ohne Frist blockiert nichts und bleibt nicht liegen.' );
	}

	/*
	 * 6. Mails.
	 */

	public function test_mail_an_die_person() {
		$this->ask();
		$row  = $this->booking_row();
		$mail = FFBooking_Mailer::render( 'request_received', $row );

		$this->assertStringContainsString( 'The appointment is not confirmed yet.', $mail['html'] );
		$this->assertStringContainsString( FFBooking_Mailer::format_datetime( $row['hold_until'] ), $mail['html'] );
		$this->assertStringContainsString( 'ffbooking_cancel=' . $row['token'], $mail['html'] );
		$this->assertStringContainsString( 'Withdraw request', $mail['html'] );
		$this->assertTrue( empty( $mail['ics'] ), 'Keine Kalenderdatei.' );
		foreach ( array( 'ffbooking_reschedule', 'ffbooking_ics', 'calendar.google.com', 'ffbooking_request' ) as $link ) {
			$this->assertStringNotContainsString( $link, $mail['html'] );
		}
	}

	public function test_schluessel_der_betreiberin_steht_in_keiner_mail_an_die_person() {
		$this->ask();
		$row = $this->booking_row();
		foreach ( FFBooking_Mail_Texts::CUSTOMER_KEYS as $key ) {
			$mail = FFBooking_Mailer::render( $key, $row, array( 'old_booking' => $row ) );
			$this->assertStringNotContainsString( $row['operator_token'], (string) json_encode( $mail ), $key );
		}
		$mail = FFBooking_Mailer::render( 'operator_request', $row );
		$this->assertStringContainsString( 'ffbooking_request=' . $row['operator_token'], $mail['html'] );
		$this->assertStringNotContainsString( $row['token'], (string) json_encode( $mail ) );
		$this->assertStringNotContainsString( $row['operator_token'], FFBooking_Mailer::render( 'operator_withdrawn', $row )['html'] );
	}

	public function test_mail_an_die_betreiberin() {
		$this->ask();
		$row  = $this->booking_row();
		$mail = FFBooking_Mailer::render( 'operator_request', $row );
		$this->assertStringContainsString( 'New request: Maria Muster', $mail['subject'] );
		foreach ( array( 'Confirm or decline', 'Neue Website', '0151 2345678', FFBooking_Mailer::format_datetime( $row['hold_until'] ) ) as $text ) {
			$this->assertStringContainsString( $text, $mail['html'] );
		}
	}

	public function test_neue_mails_nur_teilweise_abschaltbar_und_mit_namen() {
		foreach ( FFBooking_Mail_Texts::REQUEST_KEYS as $key ) {
			$this->assertNotSame( $key, FFBooking_Mail_Texts::label( $key ) );
			$this->assertSame( 'operator_withdrawn' === $key, FFBooking_Mail_Texts::is_switchable( $key ), $key );
		}
	}

	public function test_texte_und_sprache_je_termintyp() {
		$this->type(
			array_merge(
				self::APPROVAL,
				array(
					'mail_texts'    => json_encode( array( 'request_received' => array( 'subject' => 'Danke {vorname}, Antwort bis {frist}' ) ) ),
					'mail_language' => 'en_US',
				)
			)
		);
		$this->ask();
		$row  = $this->booking_row();
		$mail = FFBooking_Mailer::render( 'request_received', $row );
		$this->assertStringStartsWith( 'Danke Maria, Antwort bis ', $mail['subject'] );
		$this->assertStringNotContainsString( '{frist}', $mail['subject'] );
		$event = FFBooking_Event_Types::get( 1 );
		foreach ( array( 'request_received', 'request_declined', 'request_expired' ) as $key ) {
			$this->assertSame( 'en_US', FFBooking_Mailer::mail_locale( $key, $event ), $key );
		}
		foreach ( array( 'operator_request', 'operator_withdrawn' ) as $key ) {
			$this->assertSame( 'de_DE', FFBooking_Mailer::mail_locale( $key, $event ), $key );
		}
		$this->assertSame( 'de_DE', get_locale(), 'Danach gilt wieder die Sprache der Website.' );
	}

	public function test_anfrage_mails_gehen_nie_ueber_brevo() {
		$this->choose( array( 'confirmation' => 11, 'reminder' => 12, 'rescheduled' => 13, 'cancellation' => 14, 'request_received' => 15 ) );
		$this->ask();
		foreach ( FFBooking_Mail_Texts::REQUEST_KEYS as $key ) {
			$this->assertTrue( FFBooking_Mailer::send_request_mail( $key, $this->booking_row() ), $key );
		}
		$this->assertSame( array(), $this->calls() );
		$this->assertCount( 5, $GLOBALS['ffbooking_test_mails'] );
		$this->assertFalse( FFBooking_Mailer::send_request_mail( 'confirmation', $this->booking_row() ) );
	}

	public function test_vorschau_der_neuen_mails() {
		foreach ( FFBooking_Mail_Texts::REQUEST_KEYS as $key ) {
			$mail = FFBooking_Mails_Admin::build_from_request( array( 'mail_key' => $key ) );
			$this->assertIsArray( $mail, $key );
			$this->assertSame( array(), $mail['unknown'], $key );
			$this->assertDoesNotMatchRegularExpression( '/\{[a-z_]+\}/', $mail['subject'] . strip_tags( $mail['html'] ), $key );
			$this->assertStringNotContainsString( 'meet.google.com', $mail['html'], $key );
		}
		$this->assertSame( 'confirmed', FFBooking_Mails_Admin::sample_booking( array() )['status'], 'Beispiel der anderen Mails wie bisher.' );
	}

	public function test_einrichtungsstand_zaehlt_nur_mails_die_brevo_kann() {
		$GLOBALS['ffbooking_test_filters']['ffbooking_mail_brevo_count'] = 2;
		$this->assertStringContainsString( 'Brevo template for 2 of 8', FFBooking_Mails_Admin::status_row()['gut'] );
	}

	/*
	 * 7. Uebrige Stellen aus Abschnitt 3.
	 */

	public function test_reschedule_state_nennt_den_zustand() {
		$this->ask();
		$event = $this->type();
		foreach ( array( 'pending', 'declined', 'expired', 'withdrawn', 'cancelled' ) as $status ) {
			$row = array_merge( $this->booking_row(), array( 'status' => $status ) );
			$this->assertSame( $status, FFBooking_Bookings::reschedule_state( $row, $event ) );
			$this->assertNotSame( '', FFBooking_Shortcode::reschedule_state_text( $status ) );
		}
		$this->assertSame( 'ok', FFBooking_Bookings::reschedule_state( $this->row(), $event ), 'Termin ohne Anfrage wie bisher.' );
	}

	public function test_kein_selbstverschieben_bei_terminarten_mit_anfrage() {
		$approval = FFBooking_Event_Types::get( 1 );
		$row      = $this->row(); // Bestaetigter Termin.
		$this->db->put( $row );
		$this->assertSame( 'not_allowed', FFBooking_Bookings::reschedule_state( $row, $approval ) );
		$this->assertFalse( FFBooking_Shortcode::reschedule_available( true, $row, $approval ) );

		$plain = array_merge( $approval, array( 'requires_approval' => 0 ) );
		$this->assertTrue( FFBooking_Shortcode::reschedule_available( true, $row, $plain ) );
		unset( $row['status'] );
		$this->assertTrue( FFBooking_Shortcode::reschedule_available( true, $row, $plain ), 'Daten direkt nach dem Buchen haben keinen Zustand.' );
		$this->assertFalse( FFBooking_Shortcode::reschedule_available( true, array_merge( $row, array( 'status' => 'pending' ) ), $plain ) );
		$this->assertStringNotContainsString( 'ffbooking_reschedule', FFBooking_Mailer::render( 'confirmation', $this->row() )['html'] );

		$result = FFBooking_Rest::reschedule(
			new WP_REST_Request(
				array_merge(
					FFBooking_Rest_Probe::guard(),
					array(
						'reschedule_token' => str_repeat( 'ab', 24 ),
						'event'            => 'erstgespraech',
						'start'            => $this->start()->modify( '+1 day' )->format( 'Y-m-d\TH:i:s\Z' ),
					)
				)
			)
		);
		$this->assertInstanceOf( WP_Error::class, $result );
		$this->assertSame( $this->row()['start_utc'], $this->booking_row( 5 )['start_utc'] );
	}

	public function test_kein_wechsel_zu_einer_terminart_mit_anfrage_auch_nicht_an_der_seite_vorbei() {
		$approval = $this->db->types[1];
		$this->type();
		$this->db->types[2] = array_merge( $approval, array( 'id' => '2', 'slug' => 'workshop', 'title' => 'Workshop' ) );
		$this->db->put( $this->row() );

		$result = FFBooking_Rest::reschedule(
			new WP_REST_Request(
				array_merge(
					FFBooking_Rest_Probe::guard(),
					array(
						'reschedule_token' => str_repeat( 'ab', 24 ),
						'event'            => 'workshop',
						'start'            => $this->start()->modify( '+1 day' )->format( 'Y-m-d\TH:i:s\Z' ),
					)
				)
			)
		);
		$this->assertSame( 'ffbooking_no_switch', $this->code( $result ) );
		$this->assertSame( '1', $this->booking_row( 5 )['event_type_id'] );

		$targets = FFBooking_Shortcode::switch_targets( $this->row(), array( FFBooking_Event_Types::get( 1 ), FFBooking_Event_Types::get( 2 ) ), null );
		$this->assertNotContains( 'workshop', array_column( $targets, 'slug' ) );
	}

	public function test_kalenderdatei_noch_nicht_bestaetigt() {
		$this->ask();
		$row = $this->booking_row();
		foreach ( array( 'pending' => 'This request has not been confirmed yet.', 'declined' => 'This request has been declined.', 'expired' => 'This request has expired.', 'withdrawn' => 'This request has been withdrawn.' ) as $status => $text ) {
			$this->db->rows[1]['status'] = $status;
			$response                    = FFBooking_Calendar_File::response( 'GET', $row['token'] );
			$this->assertSame( 410, $response['status'] );
			$this->assertSame( $status, $response['reason'] );
			$this->assertStringNotContainsString( 'BEGIN:VCALENDAR', (string) json_encode( $response ) );
			$message = new ReflectionMethod( 'FFBooking_Calendar_File', 'message' );
			$message->setAccessible( true );
			$this->assertSame( $text, $message->invoke( null, $status ) );
		}
		$this->db->rows[1]['status'] = 'cancelled';
		$this->assertSame( 'cancelled', FFBooking_Calendar_File::response( 'GET', $row['token'] )['reason'] );
	}

	public function test_datenauskunft_nennt_den_status_als_wort() {
		$this->ask();
		$words = array(
			'pending'   => 'Open request',
			'declined'  => 'Request declined',
			'expired'   => 'Request expired',
			'withdrawn' => 'Request withdrawn',
			'confirmed' => 'Confirmed',
			'cancelled' => 'Cancelled',
		);
		$this->db->rows[1]['cancel_message'] = 'Leider nein.';
		foreach ( $words as $status => $word ) {
			$row   = array_merge( $this->booking_row(), array( 'status' => $status ) );
			$found = new class( $row ) extends FFBooking_Fake_Wpdb {
				private $found;
				public function __construct( $found ) {
					$this->found = $found;
				}
				public function get_results( $query, $output = null ) {
					return false !== strpos( $query, 'ffbooking_bookings' ) ? array( $this->found ) : array();
				}
			};
			$GLOBALS['wpdb'] = $found;
			$data            = FFBooking_Privacy::export( 'maria@kundin.example' )['data'][0]['data'];
			$GLOBALS['wpdb'] = $this->db;
			$values          = array_column( $data, 'value', 'name' );
			$this->assertSame( $word, $values['Status'] );
			$this->assertArrayHasKey( 'declined' === $status ? 'Message with the decline' : 'Message with the cancellation', $values );
		}
	}

	public function test_auswahl_anfragen_und_abgesagt() {
		foreach ( array( 'confirmed', 'pending', 'cancelled', 'declined', 'expired', 'withdrawn' ) as $i => $status ) {
			$this->db->put( $this->row( array( 'id' => (string) ( $i + 1 ), 'status' => $status, 'hold_until' => gmdate( 'Y-m-d H:i:s', time() + 3600 ) ) ) );
		}
		$seen = array();
		foreach ( array( 'requests', 'cancelled', 'upcoming' ) as $scope ) {
			$list           = FFBooking_Bookings::query( $scope );
			$seen[ $scope ] = $list['total'];
			$this->assertCount( $list['total'], $list['rows'] );
		}
		$this->assertSame( array( 'requests' => 1, 'cancelled' => 4, 'upcoming' => 1 ), $seen );
		$this->assertSame( 1, FFBooking_Bookings::count_pending() );
	}

	public function test_erinnerungen_google_und_brevo_uebergehen_anfragen() {
		$this->ask();
		$row = $this->booking_row();
		// Selbst wenn reminder_state faelschlich offen steht: Beansprucht wird nur eine bestaetigte Buchung.
		$this->db->rows[1]['reminder_state'] = 'open';
		$this->db->rows[1]['reminder_sent']  = '0';
		$this->db->rows[1]['reminder_at']    = gmdate( 'Y-m-d H:i:s', time() - 60 );
		$this->assertFalse( FFBooking_Cron::set_state( 1, 'sent', 'open' ) );
		FFBooking_Cron::send_reminders();
		$this->assertSame( array(), $GLOBALS['ffbooking_test_mails'] );
		$this->assertSame( 'open', $this->booking_row()['reminder_state'] );

		// Naechster Termin im Brevo-Kontakt nur bestaetigt.
		$this->assertNull( FFBooking_Brevo::next_open( 'maria@kundin.example' ) );

		$this->choose( array( 'reminder' => 12 ) );
		$this->assertFalse( (bool) FFBooking_Brevo_Mails::maybe_schedule( $row, FFBooking_Event_Types::get( 1 ) ) );
		$this->assertSame( array(), $this->calls() );
	}

	public function test_eingeplante_erinnerungen_schliessen_laesst_anfragen_in_ruhe() {
		$this->ask();
		$row = $this->booking_row();
		$this->assertSame( 'off', $row['reminder_state'] );
		FFBooking_Cron::send_reminders();
		$this->assertSame( $row, $this->booking_row() );
	}

	public function test_spaeter_google_eintrag_haengt_sich_nicht_an_eine_anfrage() {
		$this->ask();
		$row = $this->booking_row();
		$this->connect();
		$GLOBALS['ffbooking_test_http'] = array( array( 200, array( 'id' => 'spaet', 'status' => 'confirmed' ) ), array( 204, null ) );
		$settle                         = new ReflectionMethod( 'FFBooking_Google', 'settle_pending' );
		$settle->setAccessible( true );
		$settle->invoke( null, array( 'event' => 'spaet', 'calendar' => self::CALENDAR, 'adopt' => 1, 'booking' => 1, 'start' => $row['start_utc'] ) );
		$this->assertSame( '', $this->booking_row()['google_event_id'] );
		$this->assertSame( array( 'GET', 'DELETE' ), $this->methods(), 'Der Eintrag gehoert zu keinem Termin und wird geloescht.' );
	}

	public function test_bestaetigung_erneut_senden_nur_fuer_termine() {
		$code = (string) file_get_contents( ABSPATH . 'includes/class-ffb-admin.php' );
		$this->assertStringContainsString( "if ( ! \$booking || ! \$event || 'confirmed' !== \$booking['status'] ) {", $code );
	}

	public function test_taegliche_loeschung_nimmt_anfragen_mit_verlauf_mit() {
		$this->ask();
		$this->db->rows[1]['start_utc']                       = '2020-01-01 09:00:00';
		$GLOBALS['ffbooking_test_settings']['retention_days'] = 30;
		$GLOBALS['ffbooking_test_upload_basedir']             = sys_get_temp_dir() . '/ffb-none';
		FFBooking_Cron::cleanup();
		$this->assertSame( array(), $this->db->rows );
		$this->assertSame( array(), $this->db->history );
	}

	public function test_freie_zeiten_nennen_die_anfrage_nur_wenn_sie_gilt() {
		$slots = function () {
			$response = FFBooking_Rest::slots( new WP_REST_Request( array( 'event' => 'erstgespraech', 'from' => gmdate( 'Y-m-d' ), 'days' => 7 ) ) );
			return $response->get_data()['event'];
		};
		$this->assertTrue( $slots()['requires_approval'] );
		$this->type();
		$this->assertArrayNotHasKey( 'requires_approval', $slots() );
	}
}
