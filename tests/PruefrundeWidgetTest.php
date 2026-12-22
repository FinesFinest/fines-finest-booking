<?php
/**
 * Pruefrunde 1.9.0, Funde W1 bis W13: Widget, Link-Seiten, Texte im Backend, Einladungslinks, Google-Assistent.
 *
 * Wie in TextsAndPackageTest pruefen die Tests fuer JavaScript und CSS den Quelltext.
 *
 * @package FinesFinestBooking
 */

use PHPUnit\Framework\TestCase;

require_once ABSPATH . 'includes/class-ffb-invites-admin.php';
require_once ABSPATH . 'includes/class-ffb-google-wizard.php';

if ( ! function_exists( 'get_current_user_id' ) ) {
	function get_current_user_id() {
		return isset( $GLOBALS['ffbooking_test_user_id'] ) ? (int) $GLOBALS['ffbooking_test_user_id'] : 1;
	}
}

/**
 * Fake-Datenbank fuer die Absage-Seite: Termintypen nach ID, sonst die Buchung.
 */
class FFBooking_Pruefrunde_Wpdb extends FFBooking_Fake_Wpdb {

	/**
	 * Buchung.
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
			return null;
		}

		return $this->booking;
	}
}

class PruefrundeWidgetTest extends TestCase {

	/**
	 * Quelltext des Frontend-Skripts.
	 *
	 * @var string
	 */
	private $js;

	protected function setUp(): void {
		$this->js                            = file_get_contents( ABSPATH . 'assets/ffb-frontend.js' );
		$GLOBALS['ffbooking_test_options']    = array(
			'admin_email'      => 'fine@example.com',
			'ffbooking_secret' => str_repeat( 'a', 64 ),
		);
		$GLOBALS['ffbooking_test_settings']   = array( 'notify_email' => 'fine@example.com' );
		$GLOBALS['ffbooking_test_transients'] = array();
	}

	protected function tearDown(): void {
		unset( $GLOBALS['wpdb'], $GLOBALS['ffbooking_test_settings'] );
		$GLOBALS['ffbooking_test_options']    = array();
		$GLOBALS['ffbooking_test_transients'] = array();
		$_GET                                 = array();
	}

	private function code( $file ) {
		return file_get_contents( ABSPATH . $file );
	}

	/* ---------- W1: einfache Permalinks ---------- */

	public function test_w1_adresse_mit_rest_route_bekommt_kein_zweites_fragezeichen() {
		$this->assertStringContainsString( 'function apiUrl( path )', $this->js );
		$this->assertStringContainsString( "if ( -1 !== root.indexOf( '?' ) ) {\n\t\t\tpath = path.replace( '?', '&' );", $this->js );
		$this->assertStringContainsString( 'fetch( apiUrl( path ), options )', $this->js );
		$this->assertStringNotContainsString( 'config.root + path', $this->js, 'Kein Aufruf baut die Adresse mehr selbst.' );

		// Alle Aufrufe gehen ueber api() und beginnen mit einem Pfad, nur /slots traegt Parameter.
		preg_match_all( "/api\( '([^']+)'/", $this->js, $m );
		$this->assertSame( array( '/session', '/reschedule', '/book', '/cancel', '/operator-cancel' ), $m[1] );
		$this->assertStringContainsString( "var path = '/slots?event='", $this->js );
	}

	/* ---------- W2: Schluessel in der Adresse ---------- */

	public function test_w2_skript_nimmt_die_schluessel_aus_der_adresse() {
		foreach ( array( 'ffbooking_cancel', 'ffb_cancel', 'ffbooking_reschedule', 'ffbooking_operator_cancel' ) as $key ) {
			$this->assertStringContainsString( "'" . $key . "'", $this->js, $key );
			$this->assertStringNotContainsString( "get( '" . $key . "' )", $this->js, 'Kein Code liest den Schluessel spaeter aus der Adresse.' );
		}
		$this->assertStringContainsString( 'window.history.replaceState(', $this->js );
		$this->assertStringContainsString( "\n\thideLinkKeys();\n", $this->js, 'Laeuft gleich beim Start, nicht erst nach dem Laden.' );
	}

	public function test_w2_verschieben_schluessel_als_header() {
		$this->assertStringContainsString( "options.headers[ 'X-FFB-Reschedule' ] = this.reschedule;", $this->js );
		$this->assertStringNotContainsString( "'&reschedule='", $this->js );
		$this->assertStringNotContainsString( 'encodeURIComponent( this.reschedule )', $this->js );
	}

	public function test_w2_kopfzeilen_auf_seiten_mit_schluessel() {
		$php = $this->code( 'includes/class-ffb-shortcode.php' );

		$this->assertStringContainsString( "header( 'Referrer-Policy: no-referrer' );", $php );
		$this->assertStringContainsString( "array( __CLASS__, 'maybe_private_headers' ), 0 );", $php, 'Frueh, bevor das Theme etwas ausgibt.' );
		$this->assertSame( 4, substr_count( $php, 'self::private_headers();' ), 'template_redirect, eigenstaendige Absage-Seite, Vorschau-Seite und Shortcode.' );
		$this->assertStringNotContainsString( "\t\tnocache_headers();\n\t\tstatus_header", $php );

		$_GET = array();
		$this->assertFalse( FFBooking_Shortcode::has_link_key() );
		foreach ( array( 'ffbooking_cancel', 'ffb_cancel', 'ffbooking_reschedule', 'ffbooking_operator_cancel' ) as $key ) {
			$_GET = array( $key => str_repeat( 'ab', 24 ) );
			$this->assertTrue( FFBooking_Shortcode::has_link_key(), $key );
		}

		FFBooking_Shortcode::maybe_private_headers();
		$this->assertTrue( defined( 'DONOTCACHEPAGE' ), 'Seiten-Caches lassen die Seite aus.' );
	}

	/* ---------- W3: Fehlerbehandlung ---------- */

	public function test_w3_sitzung_nach_fehler_verwerfen() {
		$this->assertMatchesRegularExpression( '/\}, function \( error \) \{\s*\/\/[^\n]*\n\s*sessionPromise = null;\s*throw error;/', $this->js );
	}

	public function test_w3_html_antwort_ergibt_neutrale_meldung() {
		$this->assertStringContainsString( 'return response.json().catch( function () {', $this->js );
		$this->assertStringContainsString( "if ( ! response.ok || ! body ) {", $this->js );
		$this->assertSame( 2, substr_count( $this->js, "t( 'genericError', 'Something went wrong.' )" ), 'Fehlerstatus oder HTML-Antwort ohne Meldung, dazu Netzfehler.' );
	}

	public function test_w3_abgelaufenes_token_still_erneuern() {
		$this->assertStringContainsString( "'ffbooking_expired' !== error.code && 'ffbooking_token' !== error.code", $this->js );
		$this->assertSame( 4, substr_count( $this->js, 'withSession( function ( data ) {' ), 'Buchen, Verschieben, Absage, Absage durch die Betreiber*in.' );
		$this->assertStringContainsString( '}, 3500 )', $this->js, 'Beim Buchen lehnt der Server ein Token unter 3 Sekunden ab.' );
		$this->assertStringNotContainsString( "getSession()\n\t\t\t.then(", $this->js );
		$this->assertStringNotContainsString( "getSession()\n\t\t\t\t.then(", $this->js );

		// Die Codes gibt es auf dem Server wirklich.
		$rest = $this->code( 'includes/class-ffb-rest.php' );
		$this->assertStringContainsString( "'ffbooking_expired'", $rest );
		$this->assertStringContainsString( "'ffbooking_token'", $rest );
	}

	public function test_w3_alle_unterstriche_der_zeitzone() {
		$this->assertStringContainsString( "data.timezone.replace( /_/g, ' ' )", $this->js );
		$this->assertStringNotContainsString( "replace( '_', ' ' )", $this->js );
	}

	/* ---------- W4: Tastatur und Screenreader ---------- */

	public function test_w4_fokus_bleibt_nach_dem_neuaufbau() {
		$this->assertStringContainsString( "self.render( 'day' );", $this->js );
		$this->assertStringContainsString( "self.render( 'slot' );", $this->js );
		$this->assertStringContainsString( 'target.focus( { preventScroll: true } );', $this->js );
		$this->assertStringContainsString( "button.setAttribute( 'aria-pressed', chosen ? 'true' : 'false' );", $this->js, 'Uhrzeiten wie Tage mit aria-pressed.' );
		$this->assertStringContainsString( 'self.render();', $this->js, 'Beim ersten Laden ohne Fokus.' );
	}

	public function test_w4_meldungen_mit_rolle() {
		$this->assertStringContainsString( "node.setAttribute( 'role', isError ? 'alert' : 'status' );", $this->js );
		$this->assertStringContainsString( "box.setAttribute( 'role', 'alert' );", $this->js, 'Fehler beim Laden.' );
		$this->assertStringContainsString( "none.setAttribute( 'role', 'status' );", $this->js, 'Keine freien Termine.' );
		$this->assertSame( 2, substr_count( $this->js, 'var message = messageBox();' ) );
		$this->assertSame( 2, substr_count( $this->js, "box.setAttribute( 'role', 'status' );\n\t\tbox.tabIndex = -1;" ), 'Erfolg nach Buchen und Verschieben.' );
		$this->assertSame( 2, substr_count( $this->js, 'box.focus( { preventScroll: true } );' ) );

		$php = $this->code( 'includes/class-ffb-shortcode.php' );
		$this->assertSame( 3, substr_count( $php, '<div class="ffb-message" role="status" data-ffb-cancel-message hidden></div>' ), 'Zwei Absage-Seiten, seit 1.10 auch das Zurueckziehen einer Anfrage.' );
		$this->assertMatchesRegularExpression( "/'div'\s*=> array\(\s*'class'\s*=> true,\s*'hidden' => true,\s*'role'\s*=> true,/", $php, 'wp_kses laesst role auf der eigenstaendigen Seite stehen.' );
	}

	public function test_w4_pflichtfelder_fuer_screenreader() {
		$this->assertStringContainsString( "input.setAttribute( 'aria-required', 'true' );", $this->js );
		$this->assertStringContainsString( "consentBox.setAttribute( 'aria-required', 'true' );", $this->js );
		$this->assertStringNotContainsString( 'input.required', $this->js, 'Kein natives required, die eigene Pruefung bleibt.' );
		$this->assertStringContainsString( "input.setAttribute( 'aria-invalid', 'true' );", $this->js );
		$this->assertStringContainsString( "input.setAttribute( 'aria-describedby', message.id );", $this->js );
		$this->assertSame( 2, substr_count( $this->js, 'markInvalid( input, message, empty );' ), 'Buchen und Verschieben.' );
		$this->assertStringContainsString( "markInvalid( consentBox, message, true );", $this->js );
		$this->assertStringContainsString( 'consentBox.focus();', $this->js );
	}

	public function test_w4_sichtbarer_fokusrahmen() {
		$css = $this->code( 'assets/ffb-frontend.css' );

		foreach ( array( '.ffb-day:focus-visible', '.ffb-slot:focus-visible', '.ffb-btn:focus-visible', '.ffb-field__input:focus-visible' ) as $selector ) {
			$this->assertStringContainsString( $selector, $css );
		}
		$this->assertMatchesRegularExpression( '/\.ffb-field__input:focus-visible \{\s*outline: 2px solid var\(--ffb-accent\);\s*outline-offset: 2px;/', $css );
		// Die Regel fuer :focus-visible steht nach outline: none, sonst gewinnt die alte.
		$this->assertGreaterThan( strpos( $css, ".ffb-field__input:focus {\n\toutline: none;" ), strpos( $css, '.ffb-field__input:focus-visible {' ) );
	}

	/* ---------- W5: Handy ---------- */

	public function test_w5_felder_mindestens_16_pixel_und_lange_woerter() {
		$css = $this->code( 'assets/ffb-frontend.css' );

		$this->assertMatchesRegularExpression( '/\.ffb-field__input \{[^}]*font-size: max\(1rem, 16px\);/', $css );
		$this->assertDoesNotMatchRegularExpression( '/\.ffb-field__input \{[^}]*font-size: 0\.95rem;/', $css );
		$this->assertMatchesRegularExpression( '/\.ffb-head__desc,\s*\.ffb-success,\s*\.ffb-message,\s*\.ffb-note,\s*\.ffb-cancel__meta \{\s*overflow-wrap: break-word;\s*overflow-wrap: anywhere;/', $css );
	}

	/* ---------- W6: Honeypot ---------- */

	public function test_w6_passwortmanager_lassen_den_honeypot_aus() {
		$this->assertStringContainsString( "trapInput.name = 'website_url';", $this->js, 'Der Name bleibt, der Server prueft ihn.' );
		foreach ( array( "'autocomplete', 'off'", "'aria-hidden', 'true'", "'data-lpignore', 'true'", "'data-1p-ignore', ''", "'data-bwignore', ''" ) as $attr ) {
			$this->assertStringContainsString( 'trapInput.setAttribute( ' . $attr . ' );', $this->js, $attr );
		}
		$this->assertStringContainsString( 'trapInput.tabIndex = -1;', $this->js );
	}

	/* ---------- W8: Test-Mail gescheitert ---------- */

	public function test_w8_verstaendliche_meldung_ohne_wp_mail() {
		$text = FFBooking_Mails_Admin::test_mail_failed_text();

		$this->assertStringStartsWith( 'The test email could not be sent.', $text );
		$this->assertStringContainsString( 'WP Mail SMTP', $text );
		foreach ( array( 'includes/class-ffb-admin.php', 'includes/class-ffb-mails-admin.php' ) as $file ) {
			$code = $this->code( $file );
			$this->assertStringNotContainsString( 'wp_mail() returned false', $code, $file );
			$this->assertStringContainsString( 'test_mail_failed_text()', $code, $file );
		}
	}

	/* ---------- W9: Kontaktadresse ---------- */

	public function test_w9_keine_termine_nennt_die_adresse() {
		$this->assertSame( 'No appointments are available right now. Send me an email at fine@example.com and we will find one.', FFBooking_Shortcode::no_slots_text() );
		$this->assertStringContainsString( "'noSlots'         => self::no_slots_text(),", $this->code( 'includes/class-ffb-shortcode.php' ) );
	}

	/* ---------- W10: Einladungen ---------- */

	public function test_w10_texte_der_einladungen() {
		$code = $this->code( 'includes/class-ffb-invites-admin.php' );

		$this->assertStringContainsString( "esc_html_e( 'Create and show link', 'fines-finest-booking' )", $code );
		$this->assertStringNotContainsString( "'Copy link'", $code );
		$this->assertStringContainsString( "'Revoke the link? It will stop working. Data already saved stays.'", $code );
		$this->assertStringContainsString( 'in their Google client in step 4.', $code );
		$this->assertStringNotContainsString( 'This second redirect URI must be in the Google client.', $code );
	}

	public function test_w10_frischer_link_liegt_verschluesselt() {
		if ( ! FFBooking_Secrets::available() ) {
			$this->markTestSkipped( 'Weder die Erweiterung sodium noch sodium_compat ist geladen (FFBOOKING_SODIUM_COMPAT).' );
		}
		$url      = 'https://example.com/?ffbooking_setup=' . str_repeat( 'e', 64 );
		$remember = new ReflectionMethod( 'FFBooking_Invites_Admin', 'remember_link' );
		$remember->setAccessible( true );
		$remember->invoke( null, 'google', $url );

		$stored = $GLOBALS['ffbooking_test_transients']['ffbooking_invite_link_1'];
		$this->assertSame( 'google', $stored['kind'] );
		$this->assertStringNotContainsString( str_repeat( 'e', 64 ), $stored['url'], 'Kein Klartext in der Datenbank.' );
		$this->assertTrue( FFBooking_Secrets::is_encrypted( $stored['url'] ) );

		$this->assertSame(
			array(
				'kind' => 'google',
				'url'  => $url,
			),
			FFBooking_Invites_Admin::take_link()
		);
		$this->assertNull( FFBooking_Invites_Admin::take_link(), 'Nur einmal zu sehen.' );

		// Laesst sich der Wert nicht entschluesseln, gibt es keinen Link.
		$GLOBALS['ffbooking_test_transients']['ffbooking_invite_link_1'] = array(
			'kind' => 'google',
			'url'  => 'ffbenc1:kaputt',
		);
		$this->assertNull( FFBooking_Invites_Admin::take_link() );
		$this->assertArrayNotHasKey( 'ffbooking_invite_link_1', $GLOBALS['ffbooking_test_transients'] );
	}

	/* ---------- W11: Google-Assistent ---------- */

	public function test_w11_zustand_des_schritts_auch_als_wort() {
		foreach ( array( 'done' => '(done)', 'problem' => '(problem)', 'open' => '(open)' ) as $state => $word ) {
			ob_start();
			FFBooking_Google_Wizard::step_open( 5, 'Client', $state );
			$html = ob_get_clean();
			// Seit den Restpunkten der Pruefrunde h3 statt h4 (O5), die Schritte stehen direkt unter einer h2.
			$this->assertStringContainsString( '<h3 class="ffb-step__title">Client <span class="screen-reader-text">' . $word . '</span></h3>', $html, $state );
		}

		ob_start();
		FFBooking_Google_Wizard::step_open( 1, 'Projekt', '' );
		$html = ob_get_clean();
		$this->assertStringContainsString( '<h3 class="ffb-step__title">Projekt</h3>', $html, 'Ohne Zustand kein Zusatz.' );

		$this->assertStringContainsString( '.ffb-setup .screen-reader-text {', $this->code( 'assets/ffb-setup.css' ), 'Die Einrichtungsseite blendet den Text aus.' );
	}

	/* ---------- W12: Fachwoerter ---------- */

	public function test_w12_cron_in_alltagssprache() {
		$sentence = new ReflectionMethod( 'FFBooking_Mails_Admin', 'cron_sentence' );
		$sentence->setAccessible( true );
		$text = $sentence->invoke( null );

		$this->assertStringContainsString( 'ask your host to call the address', $text );
		$this->assertStringContainsString( 'wp-cron.php', $text );
		$this->assertStringContainsString( '(a so-called cron job)', $text );

		$admin = $this->code( 'includes/class-ffb-admin.php' );
		$this->assertStringNotContainsString( 'A real cron job at your host must call', $admin );
		$this->assertStringNotContainsString( 'set up a real cron job at your host', $admin );
		$this->assertStringContainsString( '(DISABLE_WP_CRON in wp-config.php). Ask your host to call the address %s automatically every 15 minutes (a so-called cron job). Then reminders go out on time.', $admin );
	}

	/* ---------- W13: Absage-Seite mit Verschieben ---------- */

	private function cancel_page( $allow ) {
		$db                = new FFBooking_Pruefrunde_Wpdb();
		$GLOBALS['wpdb']   = $db;
		$db->types[1]      = array(
			'id'               => '1',
			'slug'             => 'erstgespraech',
			'title'            => 'Erstgespräch',
			'description'      => '',
			'duration'         => '30',
			'slot_step'        => '15',
			'buffer_before'    => '0',
			'buffer_after'     => '0',
			'min_notice'       => '720',
			'max_days'         => '45',
			'daily_limit'      => '0',
			'location'         => 'meet',
			'location_note'    => '',
			'calendar_title'   => '',
			'calendar_buffers' => '1',
			'active'           => '1',
			'sort_order'       => '0',
			'availability'     => '{}',
			'blackouts'        => '[]',
			'questions'        => '[]',
			'allow_reschedule' => $allow ? '1' : '0',
			'allow_switch_to'  => '1',
		);
		$db->booking       = array(
			'id'             => '5',
			'event_type_id'  => '1',
			'start_utc'      => gmdate( 'Y-m-d H:i:s', time() + 10 * 86400 ),
			'end_utc'        => gmdate( 'Y-m-d H:i:s', time() + 10 * 86400 + 1800 ),
			'name'           => 'Maria Muster',
			'email'          => 'maria@kundin.example',
			'status'         => 'confirmed',
			'token'          => str_repeat( 'ab', 24 ),
			'operator_token' => str_repeat( 'cd', 24 ),
		);
		$GLOBALS['ffbooking_test_settings']['booking_page_url'] = 'https://example.com/termin/';

		return FFBooking_Shortcode::render_cancel( str_repeat( 'ab', 24 ) );
	}

	public function test_w13_absage_seite_bietet_verschieben_an() {
		$html = $this->cancel_page( true );

		$this->assertStringContainsString( '<p class="ffb-cancel__move" data-ffb-ask>Prefer another time? <a href="', $html );
		$this->assertStringContainsString( 'ffbooking_reschedule=' . str_repeat( 'ab', 24 ), $html );
		$this->assertStringContainsString( '>Reschedule the appointment</a>', $html );
		$this->assertLessThan( strpos( $html, 'data-ffb-cancel-confirm' ), strpos( $html, 'ffb-cancel__move' ), 'Unter der Frage, vor dem Knopf.' );

		$this->assertStringNotContainsString( 'Reschedule the appointment', $this->cancel_page( false ), 'Nur wenn der Termintyp Verschieben erlaubt.' );
	}
}
