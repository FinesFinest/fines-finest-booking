<?php
/**
 * Einladungsseite der Einrichtung per Link: ?ffbooking_setup=<Schluessel>.
 *
 * Eine schlichte Seite des Plugins ohne Anmeldung, nicht in wp-admin (viele Sicherheits-Plugins
 * sperren wp-admin fuer Besucher*innen). Beim ersten Aufruf setzt die Seite ein Sitzungs-Cookie
 * mit dem Schluessel und leitet auf ?ffbooking_setup=1 um. So verschwindet der Schluessel aus
 * Adressleiste, Verlauf und Server-Logs. Google kommt nach der Anmeldung auf
 * ?ffbooking_setup=google zurueck (zweite Weiterleitungs-URI).
 *
 * Kein WordPress-Nonce: Besucher*innen ohne Anmeldung teilen sich Nonces. Die Formulare tragen
 * stattdessen ein HMAC-Token aus dem Link-Hash (siehe FFBooking_Invites::form_token()), dasselbe
 * Muster wie Buchung und Absage. Die Seite darf nur die Werte aus
 * FFBooking_Invites::allowed_writes() schreiben, dazu die Google-Token nach der Rueckkehr.
 *
 * Vorschau fuer das Backend: ?ffbooking_setup=preview&kind=<Art> mit Nonce und manage_options zeigt
 * dieselbe Anleitung ohne Link. Formulare und Buttons sind darin ausgeschaltet, nichts wird gespeichert.
 *
 * @package FinesFinestBooking
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Ausgabe und Verarbeitung der Einladungsseite.
 */
class FFBooking_Setup_Page {

	/**
	 * Link der gerade angezeigten Seite: kind, view, hash.
	 *
	 * @var array
	 */
	protected static $found = array();

	/**
	 * Vorschau fuer das Backend: Formulare aus, keine gespeicherten Werte.
	 *
	 * @var bool
	 */
	protected static $preview = false;

	/**
	 * Hooks registrieren.
	 */
	public static function init() {
		add_action( 'template_redirect', array( __CLASS__, 'maybe_handle' ), 0 );
	}

	/**
	 * Uebernimmt die Anfrage, wenn ffbooking_setup in der Adresse steht.
	 */
	public static function maybe_handle() {
		// phpcs:disable WordPress.Security.NonceVerification -- Seite ohne Anmeldung: Schutz durch Link-Schluessel, Cookie und HMAC-Token, siehe Kopf der Datei.
		if ( is_admin() || ! isset( $_GET['ffbooking_setup'] ) ) {
			return;
		}
		$param = is_string( $_GET['ffbooking_setup'] ) ? sanitize_key( wp_unslash( $_GET['ffbooking_setup'] ) ) : '';
		// phpcs:enable

		self::send_headers();

		if ( 'preview' === $param ) {
			self::render_preview();
		}

		if ( ! is_ssl() && ! self::is_local() ) {
			if ( 0 === strpos( (string) home_url(), 'https://' ) && isset( $_SERVER['HTTP_HOST'], $_SERVER['REQUEST_URI'] ) ) {
				$host = sanitize_text_field( wp_unslash( $_SERVER['HTTP_HOST'] ) );
				$uri  = esc_url_raw( wp_unslash( $_SERVER['REQUEST_URI'] ) );
				wp_safe_redirect( 'https://' . $host . $uri );
				exit;
			}
			self::render_message( 'error', __( 'This page only works when the website can be reached over https.', 'fines-finest-booking' ) );
		}

		if ( FFBooking_Invites::ip_locked() ) {
			self::render_message( 'error', __( 'Too many attempts. Please try again in an hour.', 'fines-finest-booking' ) );
		}

		// Erster Aufruf mit Schluessel: Cookie setzen und den Schluessel aus der Adresse nehmen.
		if ( FFBooking_Invites::is_key_format( $param ) ) {
			if ( ! FFBooking_Invites::find( $param ) ) {
				FFBooking_Invites::count_ip_failure();
				self::render_invalid( null );
			}
			self::set_cookie( $param );
			wp_safe_redirect( FFBooking_Invites::page_url() );
			exit;
		}

		$key = isset( $_COOKIE[ FFBooking_Invites::COOKIE ] ) && is_string( $_COOKIE[ FFBooking_Invites::COOKIE ] ) ? sanitize_key( wp_unslash( $_COOKIE[ FFBooking_Invites::COOKIE ] ) ) : '';
		if ( '' === $key ) {
			// Kein Cookie: anderer Browser, Cookies gesperrt oder Sitzung zu Ende. Kein Fehlversuch.
			self::render_invalid( null, true );
		}

		$found = FFBooking_Invites::find( $key );
		if ( ! $found ) {
			FFBooking_Invites::count_ip_failure();
			self::clear_cookie();
			self::render_invalid( null );
		}
		self::$found = $found;
		$kind        = $found['kind'];

		if ( 'done' === $found['view'] ) {
			if ( 'POST' === self::method() ) {
				self::handle_done_post( $found );
			}
			self::render_done( $kind );
		}

		$status = FFBooking_Invites::current_status( $kind );
		if ( 'obsolete' === $status ) {
			self::render_message( 'ok', __( 'This is already done. You do not need to do anything.', 'fines-finest-booking' ) );
		}
		if ( 'locked' === $status ) {
			self::render_locked( $kind );
		}
		if ( ! FFBooking_Invites::usable( $status ) ) {
			self::render_invalid( FFBooking_Invites::record( $kind ) );
		}

		FFBooking_Invites::mark_opened( $kind );

		if ( 'google' === $param ) {
			self::handle_google_return( $found );
		}
		if ( 'POST' === self::method() ) {
			self::handle_post( $found );
		}

		self::render_task( $kind );
	}

	/**
	 * Laeuft die Website in der Umgebung local (Testseite)?
	 *
	 * @return bool
	 */
	protected static function is_local() {
		return function_exists( 'wp_get_environment_type' ) && 'local' === wp_get_environment_type();
	}

	/**
	 * HTTP-Methode der Anfrage.
	 *
	 * @return string
	 */
	protected static function method() {
		return isset( $_SERVER['REQUEST_METHOD'] ) ? strtoupper( sanitize_key( wp_unslash( $_SERVER['REQUEST_METHOD'] ) ) ) : 'GET';
	}

	/**
	 * Kopfzeilen: nicht speichern, nicht indexieren, nicht einbetten, keinen Referrer weitergeben.
	 */
	protected static function send_headers() {
		// Cache-Plugins halten sich an diese Konstante, auch wenn sie die Kopfzeilen uebergehen.
		if ( ! defined( 'DONOTCACHEPAGE' ) ) {
			define( 'DONOTCACHEPAGE', true );
		}
		nocache_headers();
		if ( headers_sent() ) {
			return;
		}
		header( 'X-Robots-Tag: noindex, nofollow' );
		header( 'Referrer-Policy: no-referrer' );
		header( 'X-Frame-Options: DENY' );
		header( 'X-Content-Type-Options: nosniff' );
	}

	/**
	 * Setzt das Sitzungs-Cookie mit dem Schluessel. HttpOnly, SameSite=Lax (Google kommt per
	 * Weiterleitung zurueck), Secure bei https.
	 *
	 * @param string $key Schluessel.
	 */
	protected static function set_cookie( $key ) {
		if ( headers_sent() ) {
			return;
		}
		setcookie(
			FFBooking_Invites::COOKIE,
			$key,
			array(
				'expires'  => 0,
				'path'     => self::cookie_path(),
				'secure'   => is_ssl(),
				'httponly' => true,
				'samesite' => 'Lax',
			)
		);
		$_COOKIE[ FFBooking_Invites::COOKIE ] = $key;
	}

	/**
	 * Loescht das Cookie.
	 */
	protected static function clear_cookie() {
		if ( headers_sent() ) {
			return;
		}
		setcookie(
			FFBooking_Invites::COOKIE,
			'',
			array(
				'expires'  => time() - HOUR_IN_SECONDS,
				'path'     => self::cookie_path(),
				'secure'   => is_ssl(),
				'httponly' => true,
				'samesite' => 'Lax',
			)
		);
		unset( $_COOKIE[ FFBooking_Invites::COOKIE ] );
	}

	/**
	 * Pfad des Cookies: der Pfad der Startseite.
	 *
	 * @return string
	 */
	protected static function cookie_path() {
		$path = (string) wp_parse_url( home_url( '/' ), PHP_URL_PATH );

		return '' !== $path ? $path : '/';
	}

	/**
	 * Formular-Schutz: verstecktes Token aus dem Link-Hash.
	 *
	 * @param string $action Aktion des Formulars.
	 */
	public static function form_fields( $action ) {
		if ( self::$preview ) {
			return;
		}
		$issued = time();
		$hash   = isset( self::$found['hash'] ) ? self::$found['hash'] : '';
		?>
		<input type="hidden" name="ffb_setup_action" value="<?php echo esc_attr( $action ); ?>">
		<input type="hidden" name="ffb_issued" value="<?php echo esc_attr( (string) $issued ); ?>">
		<input type="hidden" name="ffb_token" value="<?php echo esc_attr( FFBooking_Invites::form_token( $hash, $issued ) ); ?>">
		<?php
	}

	/**
	 * Prueft das Token eines abgeschickten Formulars.
	 *
	 * @param array $found Link.
	 * @return string Aktion oder leer, wenn das Token nicht passt.
	 */
	protected static function posted_action( $found ) {
		// phpcs:disable WordPress.Security.NonceVerification.Missing -- Statt Nonce prueft check_token() das HMAC-Token.
		$issued = isset( $_POST['ffb_issued'] ) ? absint( wp_unslash( $_POST['ffb_issued'] ) ) : 0;
		$token  = isset( $_POST['ffb_token'] ) && is_string( $_POST['ffb_token'] ) ? sanitize_text_field( wp_unslash( $_POST['ffb_token'] ) ) : '';
		$action = isset( $_POST['ffb_setup_action'] ) && is_string( $_POST['ffb_setup_action'] ) ? sanitize_key( wp_unslash( $_POST['ffb_setup_action'] ) ) : '';
		// phpcs:enable

		return FFBooking_Invites::check_token( $found['hash'], $issued, $token ) ? $action : '';
	}

	/**
	 * Zurueck auf die Seite (nach dem Absenden), mit optionalen Werten in der Adresse.
	 *
	 * @param array $args Zusatzwerte.
	 */
	protected static function back( $args = array() ) {
		$url = FFBooking_Invites::page_url();
		if ( $args ) {
			$url = add_query_arg( $args, $url );
		}
		wp_safe_redirect( $url );
		exit;
	}

	/**
	 * Verarbeitet die Formulare eines offenen Links.
	 *
	 * @param array $found Link.
	 */
	protected static function handle_post( $found ) {
		$kind   = $found['kind'];
		$action = self::posted_action( $found );

		if ( '' === $action ) {
			FFBooking_Invites::flash( $kind, 'error', self::expired_text( $kind ) );
			self::back();
		}

		// Jeder Link kann nur seine eigene Aufgabe.
		if ( 'google' === $kind && 'google_save' === $action ) {
			self::save_google();
		} elseif ( 'brevo' === $kind && 'brevo_save' === $action ) {
			self::save_brevo();
		} elseif ( 'allday' === $kind && 'allday_save' === $action ) {
			self::save_allday();
		} elseif ( 'allday' === $kind && 'allday_done' === $action ) {
			self::finish_allday();
		}

		self::back();
	}

	/**
	 * Meldung, wenn das Formular-Token abgelaufen ist: sagt, dass nichts gespeichert wurde und was jetzt zu tun ist.
	 * Der Name des Buttons kommt aus derselben Uebersetzung wie der Button selbst.
	 *
	 * @param string $kind Art des Links: google, brevo oder allday.
	 * @return string
	 */
	public static function expired_text( $kind ) {
		if ( 'allday' === $kind ) {
			return __( 'The page was open for too long, so nothing was saved. Please make your choice again and save once more.', 'fines-finest-booking' );
		}

		return sprintf(
			/* translators: %s: label of the button, e.g. "Check and save" */
			__( 'The page was open for too long, so nothing was saved. Please enter the values again and click "%s" once more.', 'fines-finest-booking' ),
			__( 'Check and save', 'fines-finest-booking' )
		);
	}

	/**
	 * Schlusssatz der Fertig-Ansicht, je nach Aufgabe des Links.
	 *
	 * Nur der Link fuer die ganztaegigen Eintraege ist der letzte Schritt der Einrichtung. Nach Google und
	 * Brevo ist erst dieser Teil erledigt, "Dein Buchungskalender ist eingerichtet" stimmt dort noch nicht.
	 *
	 * @param string $kind Art des Links: google, brevo oder allday.
	 * @return string
	 */
	public static function done_text( $kind ) {
		if ( 'google' === $kind ) {
			return __( 'That was the Google part. You can close this window.', 'fines-finest-booking' );
		}
		if ( 'brevo' === $kind ) {
			return __( 'Done. You can close this window.', 'fines-finest-booking' );
		}

		return __( 'Your booking calendar is set up. You can close this window.', 'fines-finest-booking' );
	}

	/**
	 * Skriptdaten fuer die Seite ohne Anmeldung: ohne Adresse und Nonces des Backends.
	 *
	 * Die Seite laedt ffb-admin.js nur fuer Kopier-Buttons und die Liste der ganztaegigen Eintraege. Die
	 * Vorschau und die Mail-Karten, zu denen die Nonces gehoeren, gibt es hier nicht.
	 *
	 * @param array $texts Ergebnis von FFBooking_Admin::script_texts().
	 * @return array
	 */
	public static function public_script_texts( $texts ) {
		$texts = (array) $texts;
		unset( $texts['ajaxUrl'], $texts['previewNonce'] );
		if ( isset( $texts['mail'] ) && is_array( $texts['mail'] ) ) {
			unset( $texts['mail']['nonce'] );
		}

		return $texts;
	}

	/**
	 * Link 1: Client-ID und Secret speichern und sofort bei Google pruefen.
	 */
	protected static function save_google() {
		// phpcs:disable WordPress.Security.NonceVerification.Missing -- Token geprueft in handle_post().
		$client_id = isset( $_POST['ffb_client_id'] ) && is_string( $_POST['ffb_client_id'] ) ? FFBooking_Google_Check::clean( sanitize_text_field( wp_unslash( $_POST['ffb_client_id'] ) ) ) : '';
		$secret    = isset( $_POST['ffb_client_secret'] ) && is_string( $_POST['ffb_client_secret'] ) ? FFBooking_Google_Check::clean( sanitize_text_field( wp_unslash( $_POST['ffb_client_secret'] ) ) ) : '';
		// phpcs:enable

		$werte = array();
		if ( '' !== $client_id ) {
			$werte['google_client_id'] = $client_id;
		}
		if ( '' !== $secret ) {
			$werte['google_client_secret'] = $secret;
		}
		if ( ! $werte && ! FFBooking_Secrets::has( 'google_client_secret' ) ) {
			FFBooking_Invites::flash( 'google', 'error', __( 'Enter the client ID and the client secret.', 'fines-finest-booking' ) );
			return;
		}

		// Vor dem Speichern auf offensichtliche Fehler schauen, etwa vertauschte Felder.
		$format = FFBooking_Google_Check::format_check(
			'' !== $client_id ? $client_id : (string) ffbooking_get_setting( 'google_client_id' ),
			'' !== $secret ? $secret : (string) ffbooking_get_setting( 'google_client_secret' )
		);
		if ( 'ok' !== $format['state'] ) {
			$texte = 'empty' === $format['state'] ? array( __( 'Enter the client ID and the client secret.', 'fines-finest-booking' ) ) : $format['problems'];
			FFBooking_Invites::flash( 'google', 'error', implode( ' ', $texte ) );
			return;
		}

		if ( $werte ) {
			FFBooking_Invites::write_settings( 'google', $werte );
		}

		$ergebnis = FFBooking_Google_Check::run_credentials_check( FFBooking_Invites::google_redirect_uri(), false );
		self::store_check( $ergebnis );

		$fehler = false;
		foreach ( $ergebnis['items'] as $item ) {
			if ( 'error' === $item['status'] ) {
				$fehler = true;
			}
		}
		if ( $fehler ) {
			FFBooking_Invites::flash( 'google', 'error', __( 'Saved, but Google reports a problem. The details are in step 5.', 'fines-finest-booking' ) );
		} else {
			FFBooking_Invites::flash( 'google', 'ok', __( 'Saved and checked. Now carry on with step 6.', 'fines-finest-booking' ) );
		}
	}

	/**
	 * Haelt das Pruefergebnis im Datensatz von Link 1 fest, damit die Seite es zeigt.
	 *
	 * @param array $ergebnis Ergebnis aus FFBooking_Google_Check.
	 */
	protected static function store_check( $ergebnis ) {
		$data = FFBooking_Invites::data();
		if ( isset( $data['links']['google'] ) ) {
			$data['links']['google']['check'] = array(
				'time'        => (int) $ergebnis['time'],
				'items'       => $ergebnis['items'],
				'fingerprint' => self::client_fingerprint(),
			);
			FFBooking_Invites::save_data( $data );
		}
	}

	/**
	 * Fingerabdruck der Google-Eintraege, damit ein altes Pruefergebnis nach einer Aenderung verfaellt.
	 *
	 * @return string
	 */
	protected static function client_fingerprint() {
		return hash( 'sha256', ffbooking_get_setting( 'google_client_id' ) . '|' . ffbooking_get_setting( 'google_client_secret' ) );
	}

	/**
	 * Link 2: Brevo-Schluessel pruefen und erst dann verschluesselt speichern.
	 */
	protected static function save_brevo() {
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- Token geprueft in handle_post().
		$key = isset( $_POST['ffb_brevo_key'] ) && is_string( $_POST['ffb_brevo_key'] ) ? trim( sanitize_text_field( wp_unslash( $_POST['ffb_brevo_key'] ) ) ) : '';
		if ( '' === $key ) {
			FFBooking_Invites::flash( 'brevo', 'error', __( 'Paste the key into the field first.', 'fines-finest-booking' ) );
			return;
		}

		$ok = FFBooking_Brevo::check_key( $key );
		if ( is_wp_error( $ok ) ) {
			if ( 'ffbooking_brevo_rejected' === $ok->get_error_code() && FFBooking_Invites::count_brevo_failure() ) {
				$rec      = FFBooking_Invites::record( 'brevo' );
				$designer = FFBooking_Invites::designer( $rec );
				FFBooking_Mailer::send_invite_notice( 'brevo_locked', $designer['email'], array( 'who' => self::client_label() ) );
				self::back();
			}
			FFBooking_Invites::flash( 'brevo', 'error', $ok->get_error_message() );
			return;
		}

		FFBooking_Invites::write_settings( 'brevo', array( 'brevo_api_key' => $key ) );

		// Wie der Test im Backend: fehlende Kontaktfelder in Brevo anlegen. Scheitert das, bleibt der Schluessel trotzdem.
		FFBooking_Brevo::ensure_attributes();

		$rec = FFBooking_Invites::record( 'brevo' );
		FFBooking_Invites::complete( 'brevo', array( 'key_end' => strlen( $key ) >= 12 ? substr( $key, -4 ) : '' ) );
		$designer = FFBooking_Invites::designer( $rec );
		FFBooking_Mailer::send_invite_notice( 'brevo_done', $designer['email'], array( 'who' => self::client_label() ) );
	}

	/**
	 * Link 3: Grundeinstellung und Liste speichern.
	 */
	protected static function save_allday() {
		if ( ! FFBooking_Google::is_connected() ) {
			return;
		}
		// phpcs:disable WordPress.Security.NonceVerification.Missing -- Token geprueft in handle_post().
		$serie   = ! empty( $_POST['ffb_allday_recurring'] );
		$einmal  = ! empty( $_POST['ffb_allday_single'] );
		$posted  = isset( $_POST['ffb_allday'] ) && is_array( $_POST['ffb_allday'] ) ? wp_unslash( $_POST['ffb_allday'] ) : array(); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput -- Werte prueft merge_choices() gegen block und free, Schluessel gegen die geladene Liste.
		$shown   = isset( $_POST['ffb_allday_shown'] ) && is_array( $_POST['ffb_allday_shown'] ) ? wp_unslash( $_POST['ffb_allday_shown'] ) : array(); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput -- Nur Vergleich mit $posted.
		$reset   = isset( $_POST['ffb_allday_reset'] ) && is_array( $_POST['ffb_allday_reset'] ) ? array_keys( array_filter( wp_unslash( $_POST['ffb_allday_reset'] ) ) ) : array(); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput -- Nur die Schluessel recurring und single zaehlen, reset_choices() prueft sie.
		$zurueck = array();
		foreach ( array( 'ffb_s', 'ffb_f', 'ffb_n', 'ffb_p' ) as $feld ) {
			if ( isset( $_POST[ $feld ] ) && is_string( $_POST[ $feld ] ) && '' !== $_POST[ $feld ] ) {
				$zurueck[ $feld ] = sanitize_text_field( wp_unslash( $_POST[ $feld ] ) );
			}
		}
		// phpcs:enable

		FFBooking_Allday::save_input( $serie, $einmal, $posted, $shown, $reset, true );
		FFBooking_Invites::flash( 'allday', 'ok', __( 'Saved. You can carry on or click "Done" at the bottom.', 'fines-finest-booking' ) );
		self::back( $zurueck );
	}

	/**
	 * Link 3: "Fertig" verbraucht den Link.
	 */
	protected static function finish_allday() {
		$rec   = FFBooking_Invites::record( 'allday' );
		$liste = FFBooking_Google::is_connected() ? FFBooking_Allday::load_entries() : array( 'entries' => array() );
		FFBooking_Invites::complete( 'allday', array( 'count' => count( $liste['entries'] ) ) );
		$designer = FFBooking_Invites::designer( $rec );
		FFBooking_Mailer::send_invite_notice( 'allday_done', $designer['email'], array( 'who' => self::client_label() ) );
	}

	/**
	 * Formulare der Fertig-Ansicht: Von Link 1 direkt zu den ganztaegigen Eintraegen.
	 *
	 * @param array $found Link.
	 */
	protected static function handle_done_post( $found ) {
		$action = self::posted_action( $found );
		if ( 'google' !== $found['kind'] || 'allday_start' !== $action || ! self::allday_offer() ) {
			self::back();
		}

		$google = FFBooking_Invites::record( 'google' );
		$key    = FFBooking_Invites::create( 'allday', FFBooking_Invites::default_days( 'allday' ), $google ? (int) $google['created_by'] : 0 );
		FFBooking_Invites::mark_opened( 'allday' );
		self::set_cookie( $key );
		self::back();
	}

	/**
	 * Bietet die Fertig-Seite von Link 1 die ganztaegigen Eintraege an?
	 * Nur, wenn die Webdesignerin diese Aufgabe per Link gewaehlt hat und Google verbunden ist.
	 *
	 * @return bool
	 */
	protected static function allday_offer() {
		$data = FFBooking_Invites::data();
		if ( 'link' !== $data['mode']['allday'] || ! FFBooking_Google::is_connected() ) {
			return false;
		}

		return ! FFBooking_Invites::usable( FFBooking_Invites::current_status( 'allday' ) ) && 'done' !== FFBooking_Invites::current_status( 'allday' );
	}

	/**
	 * Rueckkehr von Google auf ?ffbooking_setup=google.
	 *
	 * @param array $found Link.
	 */
	protected static function handle_google_return( $found ) {
		if ( 'google' !== $found['kind'] ) {
			self::back();
		}

		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- Der OAuth-State des Links uebernimmt die Rolle des Nonce.
		if ( isset( $_GET['error'] ) ) {
			$grund = sanitize_text_field( wp_unslash( $_GET['error'] ) );
			FFBooking_Invites::flash(
				'google',
				'error',
				sprintf(
					/* translators: %s: error code reported by Google */
					__( 'Google cancelled the sign-in (%s). Nothing was changed. Click "Connect with Google" again and allow access to the calendar.', 'fines-finest-booking' ),
					$grund
				)
			);
			self::back();
		}

		$state = isset( $_GET['state'] ) ? sanitize_text_field( wp_unslash( $_GET['state'] ) ) : '';
		$code  = isset( $_GET['code'] ) ? sanitize_text_field( wp_unslash( $_GET['code'] ) ) : '';
		// phpcs:enable

		if ( ! FFBooking_Invites::check_oauth_state( $state ) ) {
			FFBooking_Invites::flash( 'google', 'error', __( 'The Google sign-in has expired or did not come from this page. Click "Connect with Google" again.', 'fines-finest-booking' ) );
			self::back();
		}

		$result = FFBooking_Google::exchange_code( $code, FFBooking_Invites::google_redirect_uri() );
		if ( is_wp_error( $result ) ) {
			FFBooking_Invites::flash( 'google', 'error', $result->get_error_message() );
			self::back();
		}

		$rec     = FFBooking_Invites::record( 'google' );
		$account = FFBooking_Google::connected_account();
		FFBooking_Invites::complete( 'google', array( 'account' => $account ) );
		$designer = FFBooking_Invites::designer( $rec );
		FFBooking_Mailer::send_invite_notice(
			'google_done',
			$designer['email'],
			array(
				'who'     => self::client_label(),
				'account' => $account,
			)
		);

		self::back();
	}

	/**
	 * Adresse der Vorschau einer Anleitung, nur fuer das Backend.
	 *
	 * @param string $kind Art.
	 * @return string
	 */
	public static function preview_url( $kind ) {
		return wp_nonce_url(
			add_query_arg(
				array(
					'ffbooking_setup' => 'preview',
					'kind'            => $kind,
				),
				home_url( '/' )
			),
			'ffbooking_setup_preview'
		);
	}

	/**
	 * Vorschau einer Anleitung fuer die Webdesignerin. Ohne Link, ohne Speichern.
	 */
	protected static function render_preview() {
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- Nonce wird hier geprueft.
		$nonce = isset( $_GET['_wpnonce'] ) && is_string( $_GET['_wpnonce'] ) ? sanitize_text_field( wp_unslash( $_GET['_wpnonce'] ) ) : '';
		$kind  = isset( $_GET['kind'] ) && is_string( $_GET['kind'] ) ? sanitize_key( wp_unslash( $_GET['kind'] ) ) : '';
		// phpcs:enable
		if ( ! current_user_can( 'manage_options' ) || ! wp_verify_nonce( $nonce, 'ffbooking_setup_preview' ) || ! in_array( $kind, FFBooking_Invites::kinds(), true ) ) {
			self::render_message( 'error', __( 'This preview only works for administrators who are logged in. Open it again from the backend.', 'fines-finest-booking' ) );
		}

		self::$preview = true;
		self::page_start();
		self::notice( 'info', __( 'Preview. This is the page the link opens. Fields and buttons are switched off here, nothing is saved.', 'fines-finest-booking' ) );
		self::render_personal_message( $kind );
		if ( 'google' === $kind ) {
			self::render_google( array() );
		} elseif ( 'brevo' === $kind ) {
			self::render_brevo();
		} else {
			self::render_allday();
		}
		?>
		<p class="ffb-setup__muted">
		<?php
		/* translators: %s: date and time until the link is valid */
		echo esc_html( sprintf( __( 'This link is valid until %s.', 'fines-finest-booking' ), FFBooking_Mailer::format_timestamp( time() + FFBooking_Invites::default_days( $kind ) * DAY_IN_SECONDS ) ) );
		?>
		</p>
		<?php
		self::page_end();
	}

	/**
	 * Schaltet Felder und Buttons in der Vorschau aus.
	 */
	protected static function off() {
		if ( self::$preview ) {
			echo ' disabled';
		}
	}

	/**
	 * Name oder Adresse der Kundin fuer die Mails an die Webdesignerin.
	 *
	 * @return string
	 */
	protected static function client_label() {
		$data = FFBooking_Invites::data();

		return '' !== $data['client']['name'] ? $data['client']['name'] : $data['client']['email'];
	}

	/**
	 * Kopf der Seite.
	 */
	protected static function page_start() {
		if ( ! headers_sent() ) {
			status_header( 200 );
			header( 'Content-Type: text/html; charset=utf-8' );
		}

		FFBooking_Shortcode::register_assets();
		wp_register_style( 'ffbooking-setup', FFBOOKING_URL . 'assets/ffb-setup.css', array( 'dashicons' ), FFBOOKING_VERSION );
		wp_add_inline_style( 'ffbooking-setup', FFBooking_Shortcode::inline_vars() );
		wp_register_script( 'ffbooking-setup', FFBOOKING_URL . 'assets/ffb-admin.js', array(), FFBOOKING_VERSION, true );
		// Ohne Adresse und Nonces des Backends (Vorschau, Mail-Karten), die braucht die Seite nicht.
		wp_localize_script( 'ffbooking-setup', 'FFBOOKING_ADMIN', self::public_script_texts( FFBooking_Admin::script_texts() ) );

		$logo = ffbooking_logo_url( 'medium' );
		$site = (string) get_bloginfo( 'name' );
		?>
<!DOCTYPE html>
<html <?php language_attributes(); ?>>
<head>
	<meta charset="<?php bloginfo( 'charset' ); ?>">
	<meta name="viewport" content="width=device-width, initial-scale=1">
	<meta name="robots" content="noindex, nofollow">
	<meta name="referrer" content="no-referrer">
	<title>
	<?php
	/* translators: %s: site name */
	echo esc_html( sprintf( __( 'Set up the booking calendar - %s', 'fines-finest-booking' ), $site ) );
	?>
	</title>
	<?php wp_print_styles( array( 'ffbooking-setup' ) ); ?>
</head>
<body class="ffb-setup-body">
<main class="ffb ffb-setup">
	<header class="ffb-setup__head">
		<?php if ( '' !== $logo ) : ?>
			<img class="ffb-setup__logo" src="<?php echo esc_url( $logo ); ?>" alt="<?php echo esc_attr( $site ); ?>">
		<?php else : ?>
			<p class="ffb-setup__site"><?php echo esc_html( $site ); ?></p>
		<?php endif; ?>
		<h1><?php esc_html_e( 'Set up the booking calendar', 'fines-finest-booking' ); ?></h1>
	</header>
		<?php
	}

	/**
	 * Fuss der Seite.
	 */
	protected static function page_end() {
		?>
</main>
		<?php wp_print_scripts( array( 'ffbooking-setup' ) ); ?>
</body>
</html>
		<?php
		exit;
	}

	/**
	 * Eine Meldung als Kasten.
	 *
	 * @param string $type ok, error oder info.
	 * @param string $text Text.
	 */
	protected static function notice( $type, $text ) {
		$klasse = array(
			'ok'    => 'is-ok',
			'error' => 'is-error',
			'info'  => 'is-info',
		);
		?>
		<div class="ffb-setup__notice <?php echo esc_attr( isset( $klasse[ $type ] ) ? $klasse[ $type ] : 'is-info' ); ?>" role="<?php echo 'error' === $type ? 'alert' : 'status'; ?>"><p><?php echo esc_html( $text ); ?></p></div>
		<?php
	}

	/**
	 * Seite nur mit einer Meldung.
	 *
	 * @param string $type ok, error oder info.
	 * @param string $text Text.
	 */
	protected static function render_message( $type, $text ) {
		self::page_start();
		?>
		<section class="ffb-setup__card">
			<?php self::notice( $type, $text ); ?>
		</section>
		<?php
		self::page_end();
	}

	/**
	 * Link unbekannt, abgelaufen, widerrufen oder schon benutzt.
	 *
	 * @param array|null $rec       Datensatz, wenn bekannt.
	 * @param bool       $no_cookie Seite ohne Cookie aufgerufen.
	 */
	protected static function render_invalid( $rec, $no_cookie = false ) {
		$designer = $rec ? FFBooking_Invites::designer( $rec ) : null;
		$wer      = $designer ? ( '' !== $designer['name'] ? $designer['name'] : $designer['email'] ) : '';

		if ( '' !== $wer ) {
			/* translators: %s: name or email of the person who sent the link */
			$text = sprintf( __( 'This link has expired or has already been used. Please ask %s for a new one.', 'fines-finest-booking' ), $wer );
		} else {
			$text = __( 'This link has expired or has already been used. Please ask the person who sent it to you for a new one.', 'fines-finest-booking' );
		}

		self::page_start();
		?>
		<section class="ffb-setup__card">
			<?php self::notice( 'error', $text ); ?>
			<?php if ( $no_cookie ) : ?>
				<p class="ffb-setup__muted"><?php esc_html_e( 'If you opened the link a moment ago: open it again from the email, in the same browser. The page needs a cookie for the time of the setup.', 'fines-finest-booking' ); ?></p>
			<?php endif; ?>
		</section>
		<?php
		self::page_end();
	}

	/**
	 * Link nach zu vielen abgelehnten Schluesseln gesperrt.
	 *
	 * @param string $kind Art.
	 */
	protected static function render_locked( $kind ) {
		$designer = FFBooking_Invites::designer( FFBooking_Invites::record( $kind ) );
		$wer      = '' !== $designer['name'] ? $designer['name'] : $designer['email'];
		/* translators: %s: name or email of the person who sent the link */
		self::render_message( 'error', sprintf( __( 'This link is locked after too many failed attempts. Please ask %s for a new one.', 'fines-finest-booking' ), $wer ) );
	}

	/**
	 * Ergaenzung zur Anleitung, nur als Text.
	 *
	 * @param string $kind Art.
	 */
	protected static function render_personal_message( $kind ) {
		$note = FFBooking_Invites::note( $kind );
		if ( '' === trim( $note ) ) {
			return;
		}
		?>
		<blockquote class="ffb-setup__message"><p><?php echo nl2br( esc_html( $note ) ); ?></p></blockquote>
		<?php
	}

	/**
	 * Seite mit der Aufgabe eines offenen Links.
	 *
	 * @param string $kind Art.
	 */
	protected static function render_task( $kind ) {
		$flash = FFBooking_Invites::take_flash( $kind );
		$rec   = FFBooking_Invites::record( $kind );

		self::page_start();
		self::render_personal_message( $kind );
		if ( $flash ) {
			self::notice( $flash['type'], $flash['text'] );
		}

		if ( 'google' === $kind ) {
			self::render_google( $rec );
		} elseif ( 'brevo' === $kind ) {
			self::render_brevo();
		} else {
			self::render_allday();
		}
		?>
		<p class="ffb-setup__muted">
		<?php
		/* translators: %s: date and time until the link is valid */
		echo esc_html( sprintf( __( 'This link is valid until %s.', 'fines-finest-booking' ), FFBooking_Mailer::format_timestamp( (int) $rec['expires'] ) ) );
		?>
		</p>
		<?php
		self::page_end();
	}

	/**
	 * Link 1: Google-Projekt anlegen, Zugang eintragen, verbinden.
	 *
	 * @param array $rec Datensatz.
	 */
	protected static function render_google( $rec ) {
		$client_id = self::$preview ? '' : (string) ffbooking_get_setting( 'google_client_id' );
		$secret    = self::$preview ? '' : (string) ffbooking_get_setting( 'google_client_secret' );
		$format    = FFBooking_Google_Check::format_check( $client_id, $secret );
		$check     = ! self::$preview && isset( $rec['check'] ) && is_array( $rec['check'] ) && isset( $rec['check']['fingerprint'] ) && hash_equals( (string) $rec['check']['fingerprint'], self::client_fingerprint() ) ? $rec['check'] : null;
		$fehler    = false;
		if ( $check ) {
			foreach ( $check['items'] as $item ) {
				if ( 'error' === $item['status'] ) {
					$fehler = true;
				}
			}
		}
		$bereit   = 'ok' === $format['state'] && ! $fehler;
		$state5   = $check ? ( $fehler ? 'problem' : 'done' ) : ( 'problem' === $format['state'] ? 'problem' : 'open' );
		$auth_url = $bereit ? FFBooking_Google::auth_url( FFBooking_Invites::google_redirect_uri(), FFBooking_Invites::oauth_state() ) : '';
		?>
		<section class="ffb-setup__card">
			<h2><?php esc_html_e( 'Connect your Google Calendar', 'fines-finest-booking' ); ?></h2>
			<p><?php esc_html_e( 'Sign in with the Google account whose calendar should receive the appointments. Google asks whether the website may read your calendar and add appointments. Leave both checkboxes ticked.', 'fines-finest-booking' ); ?></p>
			<p class="ffb-setup__muted"><?php esc_html_e( 'It takes about 15 minutes. Best at a computer, not on a phone. The Google project and the access belong to you.', 'fines-finest-booking' ); ?></p>
			<ol class="ffb-steps">
				<?php FFBooking_Google_Wizard::render_console_steps( true ); ?>

				<?php FFBooking_Google_Wizard::step_open( 5, __( 'Enter client ID and client secret', 'fines-finest-booking' ), $state5 ); ?>
				<p><?php esc_html_e( 'Copy both values from Google into these fields. The plugin then asks Google straight away whether they fit.', 'fines-finest-booking' ); ?></p>
				<form method="post" action="<?php echo esc_url( FFBooking_Invites::page_url() ); ?>" class="ffb-setup__form" autocomplete="off">
					<?php self::form_fields( 'google_save' ); ?>
					<p>
						<label for="ffb-cid"><?php esc_html_e( 'Client ID', 'fines-finest-booking' ); ?></label>
						<input id="ffb-cid" name="ffb_client_id" type="text" value="<?php echo esc_attr( $client_id ); ?>" spellcheck="false"<?php self::off(); ?>>
					</p>
					<p>
						<label for="ffb-cs"><?php esc_html_e( 'Client secret', 'fines-finest-booking' ); ?></label>
						<input id="ffb-cs" name="ffb_client_secret" type="password" value="" autocomplete="new-password" spellcheck="false" placeholder="<?php echo esc_attr( ! self::$preview && FFBooking_Secrets::has( 'google_client_secret' ) ? __( 'Saved. Leave empty to keep it.', 'fines-finest-booking' ) : '' ); ?>"<?php self::off(); ?>>
					</p>
					<p><button type="submit" class="button button-primary"<?php self::off(); ?>><?php esc_html_e( 'Check and save', 'fines-finest-booking' ); ?></button></p>
				</form>
				<?php
				if ( $check ) {
					FFBooking_Google_Wizard::render_result( $check );
				}
				?>
				<?php FFBooking_Google_Wizard::step_close(); ?>

				<?php FFBooking_Google_Wizard::render_publish_step( 6, true ); ?>

				<?php FFBooking_Google_Wizard::step_open( 7, __( 'Connect', 'fines-finest-booking' ), $bereit ? 'open' : '' ); ?>
				<p><?php esc_html_e( 'Google shows a warning that the app is not verified. That is normal here, because the app only exists for your website. Click Advanced, then continue. On the next screen, leave every checkbox for the calendar ticked.', 'fines-finest-booking' ); ?></p>
				<?php if ( '' !== $auth_url ) : ?>
					<p><a class="button button-primary" href="<?php echo esc_url( $auth_url ); ?>"><?php esc_html_e( 'Connect with Google', 'fines-finest-booking' ); ?></a></p>
				<?php else : ?>
					<p><button type="button" class="button button-primary" disabled><?php esc_html_e( 'Connect with Google', 'fines-finest-booking' ); ?></button></p>
					<p class="ffb-setup__muted"><?php esc_html_e( 'Available as soon as step 5 is done.', 'fines-finest-booking' ); ?></p>
				<?php endif; ?>
				<?php FFBooking_Google_Wizard::step_close(); ?>
			</ol>
		</section>
		<?php
	}

	/**
	 * Link 2: Brevo-Schluessel eintragen.
	 */
	protected static function render_brevo() {
		?>
		<section class="ffb-setup__card">
			<h2><?php esc_html_e( 'Enter your Brevo key', 'fines-finest-booking' ); ?></h2>
			<p><?php esc_html_e( 'You find the key in Brevo under Settings, SMTP & API, tab API keys. Click "Generate a new API key", name it for example "Website booking" and copy it into this field. Brevo shows the key only once.', 'fines-finest-booking' ); ?></p>
			<p><a class="button" href="https://app.brevo.com/settings/keys/api" target="_blank" rel="noopener noreferrer"><?php esc_html_e( 'Open API keys in Brevo', 'fines-finest-booking' ); ?></a></p>
			<form method="post" action="<?php echo esc_url( FFBooking_Invites::page_url() ); ?>" class="ffb-setup__form" autocomplete="off">
				<?php self::form_fields( 'brevo_save' ); ?>
				<p>
					<label for="ffb-brevo-key"><?php esc_html_e( 'Brevo API key', 'fines-finest-booking' ); ?></label>
					<input id="ffb-brevo-key" name="ffb_brevo_key" type="password" value="" autocomplete="new-password" spellcheck="false"<?php self::off(); ?>>
				</p>
				<p><button type="submit" class="button button-primary"<?php self::off(); ?>><?php esc_html_e( 'Check and save', 'fines-finest-booking' ); ?></button></p>
			</form>
			<p class="ffb-setup__muted"><?php esc_html_e( 'The plugin first asks Brevo whether the key works. Only then does it save it, encrypted. Nobody gets to see it afterwards.', 'fines-finest-booking' ); ?></p>
		</section>
		<?php
	}

	/**
	 * Link 3: Ganztaegige Eintraege entscheiden, derselbe Code wie im Backend.
	 */
	protected static function render_allday() {
		?>
		<section class="ffb-setup__card">
			<h2><?php esc_html_e( 'All-day entries in your calendar', 'fines-finest-booking' ); ?></h2>
			<?php if ( self::$preview ) : ?>
				<p><?php esc_html_e( 'Google marks all-day entries as busy. A birthday then prevents bookings for the whole day. Here you decide which all-day entries prevent bookings. Entries with a time always prevent bookings at their time. Your Google Calendar stays as it is.', 'fines-finest-booking' ); ?></p>
				<p class="ffb-setup__muted"><?php esc_html_e( 'Here follows the list of all-day entries from the Google Calendar, the same as in the All-day entries tab. For each entry or each recurring series a switch decides whether it prevents bookings.', 'fines-finest-booking' ); ?></p>
				<p><?php esc_html_e( 'Saved everything? Then click Done. The link stops working afterwards.', 'fines-finest-booking' ); ?></p>
				<p><button type="button" class="button" disabled><?php esc_html_e( 'Done', 'fines-finest-booking' ); ?></button></p>
			<?php elseif ( ! FFBooking_Google::is_connected() ) : ?>
				<?php self::notice( 'error', __( 'Your Google Calendar is not connected right now. This step only works with the connection. Please contact the person who sent you the link.', 'fines-finest-booking' ) ); ?>
			<?php else : ?>
				<p><?php esc_html_e( 'Google marks all-day entries as busy. A birthday then prevents bookings for the whole day. Here you decide which all-day entries prevent bookings. Entries with a time always prevent bookings at their time. Your Google Calendar stays as it is.', 'fines-finest-booking' ); ?></p>
				<?php
				FFBooking_Admin::render_allday_panel(
					array(
						'invite'      => true,
						'base'        => FFBooking_Invites::page_url(),
						'get_hidden'  => array( 'ffbooking_setup' => '1' ),
						'post_url'    => FFBooking_Invites::page_url(),
						'post_fields' => static function () {
							self::form_fields( 'allday_save' );
						},
						'anchor'      => '',
						'refresh_url' => '',
					)
				);
				?>
				<form method="post" action="<?php echo esc_url( FFBooking_Invites::page_url() ); ?>" class="ffb-setup__done">
					<?php self::form_fields( 'allday_done' ); ?>
					<p><?php esc_html_e( 'Saved everything? Then click Done. The link stops working afterwards.', 'fines-finest-booking' ); ?></p>
					<p><button type="submit" class="button"><?php esc_html_e( 'Done', 'fines-finest-booking' ); ?></button></p>
				</form>
			<?php endif; ?>
		</section>
		<?php
	}

	/**
	 * Fertig-Ansicht kurz nach dem Erledigen.
	 *
	 * @param string $kind Art.
	 */
	protected static function render_done( $kind ) {
		$rec   = FFBooking_Invites::record( $kind );
		$flash = FFBooking_Invites::take_flash( $kind );
		self::page_start();
		if ( $flash && 'error' === $flash['type'] ) {
			self::notice( $flash['type'], $flash['text'] );
		}
		?>
		<section class="ffb-setup__card">
			<?php
			if ( 'google' === $kind ) {
				$konto = isset( $rec['result']['account'] ) ? (string) $rec['result']['account'] : '';
				/* translators: %s: email address of the Google account */
				self::notice( 'ok', '' !== $konto ? sprintf( __( 'Your Google Calendar is connected, account %s.', 'fines-finest-booking' ), $konto ) : __( 'Your Google Calendar is connected.', 'fines-finest-booking' ) );
			} elseif ( 'brevo' === $kind ) {
				self::notice( 'ok', __( 'Done. Brevo accepted the key.', 'fines-finest-booking' ) );
			} else {
				self::notice( 'ok', __( 'Done. Your choice for the all-day entries is saved.', 'fines-finest-booking' ) );
			}
			?>
			<?php if ( 'google' === $kind && self::allday_offer() ) : ?>
				<form method="post" action="<?php echo esc_url( FFBooking_Invites::page_url() ); ?>">
					<?php self::form_fields( 'allday_start' ); ?>
					<p><?php esc_html_e( 'Do you want to decide right away which all-day entries prevent bookings, for example birthdays or holidays?', 'fines-finest-booking' ); ?></p>
					<p><button type="submit" class="button button-primary"><?php esc_html_e( 'Decide now', 'fines-finest-booking' ); ?></button></p>
				</form>
			<?php endif; ?>
			<p><?php echo esc_html( self::done_text( $kind ) ); ?></p>
		</section>
		<?php
		self::page_end();
	}
}
