<?php
/**
 * Pruefrunde 1.9.0, Restpunkte O1 bis O9: Tagesleiste, Tabellen am Handy, Einrichtungsstand,
 * Erinnerung, Google-Schritte, Schluessellaenge und Texte.
 *
 * Wie in PruefrundeWidgetTest pruefen die Tests fuer JavaScript, CSS und Markup grossteils den Quelltext.
 * Faelle mit der Konstante FFBOOKING_ENCRYPTION_KEY laufen in einem eigenen Prozess.
 *
 * @package FinesFinestBooking
 */

use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\TestCase;

require_once ABSPATH . 'includes/class-ffb-admin.php';
require_once ABSPATH . 'includes/class-ffb-invites-admin.php';
require_once ABSPATH . 'includes/class-ffb-google-wizard.php';

class RestpunkteOberflaecheTest extends TestCase {

	protected function setUp(): void {
		$GLOBALS['ffbooking_test_options'] = array( 'ffbooking_secret' => str_repeat( 'a', 64 ) );
	}

	protected function tearDown(): void {
		$GLOBALS['ffbooking_test_options'] = array();
	}

	private function code( $file ) {
		return file_get_contents( ABSPATH . $file );
	}

	/**
	 * Quelltext einer Methode, damit die Pruefung nicht in andere Stellen der Datei rutscht.
	 */
	private function method_code( $class, $method ) {
		$ref   = new ReflectionMethod( $class, $method );
		$lines = file( $ref->getFileName() );

		return implode( '', array_slice( $lines, $ref->getStartLine() - 1, $ref->getEndLine() - $ref->getStartLine() + 1 ) );
	}

	/* ---------- O1: Knoepfe an der Tagesleiste ---------- */

	public function test_o1_tagesleiste_hat_knoepfe_mit_namen() {
		$js = $this->code( 'assets/ffb-frontend.js' );

		$this->assertStringContainsString( "t( 'earlierDays', 'Earlier days' )", $js );
		$this->assertStringContainsString( "t( 'laterDays', 'Later days' )", $js );
		$this->assertStringContainsString( "button.setAttribute( 'aria-label', label );", $js );
		$this->assertStringContainsString( "icon.setAttribute( 'aria-hidden', 'true' );", $js, 'Das Pfeilzeichen liest der Screenreader nicht vor.' );

		$php = $this->code( 'includes/class-ffb-shortcode.php' );
		$this->assertStringContainsString( "'earlierDays'     => __( 'Earlier days', 'fines-finest-booking' ),", $php );
		$this->assertStringContainsString( "'laterDays'       => __( 'Later days', 'fines-finest-booking' ),", $php );
	}

	public function test_o1_schieben_um_eine_breite_ohne_animation_bei_wunsch() {
		$js = $this->code( 'assets/ffb-frontend.js' );

		$this->assertStringContainsString( 'dayList.clientWidth - 90', $js, 'Etwa eine sichtbare Breite, ein Tag bleibt zur Orientierung stehen.' );
		$this->assertStringContainsString( "window.matchMedia( '(prefers-reduced-motion: reduce)' ).matches", $js );
		$this->assertStringContainsString( "dayList.scrollBy( { left: step, behavior: still ? 'auto' : 'smooth' } );", $js );
	}

	public function test_o1_knoepfe_nur_bei_ueberlauf_und_fokus_bleibt() {
		$js = $this->code( 'assets/ffb-frontend.js' );

		$this->assertStringContainsString( 'var overflow = dayList.scrollWidth - dayList.clientWidth;', $js );
		$this->assertStringContainsString( "prevDays.hidden = true;\n\t\t\tnextDays.hidden = true;", $js, 'Passen alle Tage hinein, gibt es keine Knoepfe.' );
		$this->assertStringContainsString( "prevDays.setAttribute( 'aria-disabled', position <= 6 ? 'true' : 'false' );", $js );
		$this->assertStringContainsString( "nextDays.setAttribute( 'aria-disabled', position >= overflow - 6 ? 'true' : 'false' );", $js );
		// aria-disabled statt disabled: Ein gesperrter Knopf wuerde den Tastaturfokus verlieren.
		$this->assertStringNotContainsString( 'prevDays.disabled', $js );
		$this->assertStringNotContainsString( 'nextDays.disabled', $js );
		$this->assertStringContainsString( "if ( 'true' === button.getAttribute( 'aria-disabled' ) ) {", $js );
	}

	public function test_o1_scrollposition_bleibt_und_knoepfe_folgen() {
		$js = $this->code( 'assets/ffb-frontend.js' );

		$this->assertStringContainsString( "dayList.scrollLeft = scrollLeft;\n\t\tupdateDayNav();", $js, 'Erst die alte Position, dann der Zustand der Knoepfe.' );
		$this->assertStringContainsString( "dayList.addEventListener( 'scroll', updateDayNav, { passive: true } );", $js );
		$this->assertStringContainsString( 'this.dayNavObserver.disconnect();', $js, 'Beim Neuaufbau beobachtet nur die neue Leiste.' );
		// Die Leiste wird weiter ueber .ffb-days gefunden, die Knoepfe liegen daneben.
		$this->assertStringContainsString( "var oldDays = this.root.querySelector( '.ffb-days' );", $js );
	}

	public function test_o1_css_knopfgroesse_und_handy() {
		$css = $this->code( 'assets/ffb-frontend.css' );

		$this->assertMatchesRegularExpression( '/\.ffb-days-nav__btn \{[^}]*width: 44px;[^}]*height: 44px;/s', $css );
		$this->assertStringContainsString( ".ffb-days-nav__btn[hidden] {\n\tdisplay: none;\n}", $css, 'Sonst gewinnt display: inline-flex gegen hidden.' );
		$this->assertStringContainsString( '.ffb-days-nav__btn:focus-visible', $css );

		// Am Handy blendet das CSS die Knoepfe aus.
		$mobile = substr( $css, strpos( $css, '/* ---------- Responsive ---------- */' ) );
		$this->assertStringContainsString( ".ffb-days-nav__btn,\n\t.ffb-days-nav__btn[hidden] {\n\t\tdisplay: none;", $mobile );
	}

	/* ---------- O2: Tabellen am Handy ---------- */

	public function test_o2_tabellen_klappen_nach_wordpress_muster_auf() {
		foreach ( array( 'page_bookings', 'page_event_types' ) as $method ) {
			$code = $this->method_code( 'FFBooking_Admin', $method );

			$this->assertStringContainsString( 'class="column-primary', $code, $method );
			$this->assertStringContainsString( 'self::toggle_row_button();', $code, $method );
			$this->assertStringContainsString( 'data-colname="<?php echo esc_attr( $spalten[', $code, $method );
			$this->assertStringNotContainsString( 'style="width:', $code, $method . ': feste Breiten nur im CSS fuer breite Bildschirme.' );
		}

		ob_start();
		$button = new ReflectionMethod( 'FFBooking_Admin', 'toggle_row_button' );
		$button->setAccessible( true );
		$button->invoke( null );
		$html = ob_get_clean();
		$this->assertStringContainsString( '<button type="button" class="toggle-row"><span class="screen-reader-text">Show more details</span></button>', $html );

		$css = $this->code( 'assets/ffb-admin.css' );
		$this->assertStringContainsString( "@media (min-width: 783px) {\n\t/* Die Angaben bekommen, was uebrig bleibt. Name und Mailadresse behalten ueberall mindestens ein Viertel. */\n\t.ffb-admin .ffb-bookings-table .ffb-col-when { width: 130px; }", $css );
	}

	/**
	 * C14: Das Logo in der Mailvorschau laedt auch, wenn der Server Bilder nur der eigenen Website gibt. Skripte bleiben gesperrt.
	 */
	public function test_mailvorschau_zeigt_das_logo_und_sperrt_skripte() {
		foreach ( array( 'includes/class-ffb-mails-admin.php', 'includes/class-ffb-invites-admin.php' ) as $file ) {
			$code = $this->code( $file );
			$this->assertStringContainsString( 'sandbox="allow-same-origin"', $code, $file );
			$this->assertStringNotContainsString( 'allow-scripts', $code, $file );
		}
	}

	public function test_o2_leere_liste_bleibt_eine_zeile() {
		$this->assertStringContainsString( '<tr class="no-items"><td colspan="4">', $this->method_code( 'FFBooking_Admin', 'page_bookings' ) );
	}

	/* ---------- O3: Einrichtung per Link im Einrichtungsstand ---------- */

	public function test_o3_ohne_links_nur_ein_satz() {
		ob_start();
		FFBooking_Invites_Admin::render_status_overview();
		$html = ob_get_clean();

		$this->assertStringContainsString( 'Should someone else connect Google or enter the Brevo key? You can arrange that in the Setup by link tab.', $html );
		$this->assertStringContainsString( 'href="#ffb-tab-invite"', $html );
		$this->assertStringNotContainsString( 'I do it myself', $html );
		$this->assertStringNotContainsString( 'Who does what?', $html );
		$this->assertStringNotContainsString( '<ul>', $html );
	}

	public function test_o3_mit_link_die_ganze_uebersicht() {
		$GLOBALS['ffbooking_test_options'][ FFBooking_Invites::OPTION ] = array( 'mode' => array( 'brevo' => 'link' ) );

		$code = $this->method_code( 'FFBooking_Invites_Admin', 'render_status_overview' );
		$this->assertStringContainsString( "if ( ! in_array( 'link', \$data['mode'], true ) ) {", $code );
		$this->assertStringContainsString( 'Whether you do a task yourself or send it by link', $code, 'Mit Links bleibt der Block wie bisher.' );
		$this->assertContains( 'link', FFBooking_Invites::data()['mode'] );
	}

	/* ---------- O4: Erinnerung mit Link zu den Termintypen ---------- */

	public function test_o4_link_statt_klickweg() {
		$php = $this->code( 'includes/class-ffb-mails-admin.php' );

		$this->assertStringNotContainsString( 'Appointment types, edit, section Emails', $php );
		$this->assertStringContainsString( "esc_html__( 'When the reminder goes out is set for each appointment type, in the section Emails.', 'fines-finest-booking' )", $php );
		$this->assertStringContainsString( "admin_url( 'admin.php?page=ffbooking-event-types' ) ) . '\">' . esc_html__( 'Open appointment types', 'fines-finest-booking' )", $php );
	}

	/* ---------- O5: Zustand der Google-Schritte sichtbar ohne Farbe ---------- */

	public function test_o5_haken_und_ausrufezeichen_statt_nur_farbe() {
		$faelle = array(
			'done'    => "\u{2713}",
			'problem' => '!',
			'open'    => '5',
			''        => '5',
		);
		foreach ( $faelle as $state => $zeichen ) {
			ob_start();
			FFBooking_Google_Wizard::step_open( 5, 'Client', $state );
			$html = ob_get_clean();
			$this->assertStringContainsString( '<span class="ffb-step__nr" aria-hidden="true">' . $zeichen . '</span>', $html, (string) $state );
			$this->assertStringContainsString( '<h3 class="ffb-step__title">Client', $html, 'Schritt-Titel als h3 unter der h2.' );
		}
	}

	public function test_o5_titel_sehen_aus_wie_vorher() {
		$this->assertStringContainsString( '.ffb-admin .ffb-step__body .ffb-step__title { font-size: 1em; margin: 0.2em 0 0.5em; }', $this->code( 'assets/ffb-admin.css' ) );
		$this->assertStringContainsString( '.ffb-setup .ffb-step__body .ffb-step__title { font-size: 1rem; margin: 0.2rem 0 0.5rem; }', $this->code( 'assets/ffb-setup.css' ) );
		$this->assertStringNotContainsString( '<h4', $this->code( 'includes/class-ffb-google-wizard.php' ) );
	}

	/* ---------- O6: kurzer Schluessel in wp-config.php ---------- */

	public function test_o6_ohne_konstante_kein_hinweis() {
		$this->assertFalse( FFBooking_Secrets::key_is_short() );
	}

	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	public function test_o6_kurzer_schluessel_gilt_und_wird_ruhig_gemeldet() {
		define( 'FFBOOKING_ENCRYPTION_KEY', str_repeat( 'k', 20 ) );

		$this->assertSame( 'config', FFBooking_Secrets::key_source(), 'Ab 16 Zeichen gilt der Schluessel weiter.' );
		$this->assertTrue( FFBooking_Secrets::key_is_short() );
		$this->assertFalse( FFBooking_Secrets::config_key_too_short() );

		if ( ! function_exists( 'current_user_can' ) ) {
			function current_user_can( $cap ) {
				return true;
			}
		}
		if ( ! function_exists( 'get_current_screen' ) ) {
			function get_current_screen() {
				return (object) array( 'id' => $GLOBALS['ffbooking_test_screen'] );
			}
		}

		$GLOBALS['ffbooking_test_screen'] = 'booking_page_ffbooking-settings';
		ob_start();
		FFBooking_Admin::secrets_notice();
		$html = ob_get_clean();
		$this->assertStringContainsString( 'notice notice-info', $html );
		$this->assertStringContainsString( 'is shorter than 32 characters', $html );

		$GLOBALS['ffbooking_test_screen'] = 'dashboard';
		ob_start();
		FFBooking_Admin::secrets_notice();
		$this->assertStringNotContainsString( 'shorter than 32 characters', ob_get_clean(), 'Nicht im Dashboard.' );
	}

	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	public function test_o6_langer_schluessel_ohne_hinweis() {
		define( 'FFBOOKING_ENCRYPTION_KEY', str_repeat( 'k', 32 ) );
		$this->assertFalse( FFBooking_Secrets::key_is_short() );
	}

	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	public function test_o6_zu_kurzer_schluessel_bleibt_beim_alten_hinweis() {
		define( 'FFBOOKING_ENCRYPTION_KEY', 'kurz' );
		$this->assertFalse( FFBooking_Secrets::key_is_short(), 'Unter 16 Zeichen gilt er nicht, dafuer gibt es die Fehlermeldung.' );
		$this->assertTrue( FFBooking_Secrets::config_key_too_short() );
	}

	/* ---------- O7 und O8: Texte ---------- */

	public function test_o7_kein_wp_cron_im_einrichtungsstand() {
		$code = $this->method_code( 'FFBooking_Admin', 'setup_state' );

		$this->assertStringNotContainsString( 'via WP-Cron', $code );
		$this->assertStringContainsString( "__( 'Runs every 15 minutes, as soon as someone visits the website.', 'fines-finest-booking' )", $code );
		$this->assertStringContainsString( "\$cron['disabled']\n\t\t\t? __( 'Runs every 15 minutes.', 'fines-finest-booking' )", $code, 'Ohne WP-Cron startet das Hosting die Aufgabe, nicht der Besuch.' );
	}

	public function test_o8_angaben_einheitlich() {
		$wizard = $this->code( 'includes/class-ffb-google-wizard.php' );
		$this->assertStringContainsString( 'it takes about 15 minutes', $wizard );
		$this->assertStringNotContainsString( 'ten minutes', $wizard );

		$mails = $this->code( 'includes/class-ffb-mails-admin.php' );
		$this->assertStringContainsString( 'until the person clicks "Yes, cancel appointment".', $mails );
		$this->assertStringContainsString( "'Yes, cancel appointment'", $this->code( 'includes/class-ffb-shortcode.php' ), 'So heisst der Knopf.' );

		$invites = $this->code( 'includes/class-ffb-invites-admin.php' );
		$this->assertSame( 2, substr_count( $invites, "'Setup by link only works when your website can be reached over https.'" ) );
		$this->assertStringNotContainsString( 'Setup links only work', $invites );
	}

	/* ---------- O9: Karte bei geloeschter Brevo-Vorlage ---------- */

	public function test_o9_texte_der_plugin_mail_ohne_falsches_nur() {
		$mails = $this->code( 'includes/class-ffb-mails-admin.php' );

		$this->assertStringNotContainsString( 'It goes out if Brevo fails.', $mails );
		$this->assertStringContainsString( "'Texts of the plugin email. It goes out whenever Brevo does not send this email.'", $mails );
	}
}
