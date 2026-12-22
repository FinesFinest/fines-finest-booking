<?php
/**
 * Shortcodes und Frontend-Assets.
 *
 * @package FinesFinestBooking
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Rendert die Buchungsstrecke.
 */
class FFBooking_Shortcode {

	/**
	 * Wurde ein Shortcode auf der Seite gerendert?
	 *
	 * @var bool
	 */
	protected static $rendered = false;

	/**
	 * Hooks registrieren.
	 */
	public static function init() {
		add_shortcode( 'ffbooking', array( __CLASS__, 'render' ) );
		// Name bis Version 1.2.6. Bleibt, damit bestehende Seiten weiter funktionieren.
		add_shortcode( 'ff_booking', array( __CLASS__, 'render' ) );
		add_action( 'init', array( __CLASS__, 'register_assets' ) );
		add_action( 'wp_enqueue_scripts', array( __CLASS__, 'enqueue_for_content' ) );
		// Prioritaet 1: vor den Weiterleitungen von WordPress, die einen alten Link sonst umbiegen oder verlieren.
		add_action( 'template_redirect', array( __CLASS__, 'maybe_standalone_cancel' ), 1 );
		add_action( 'template_redirect', array( __CLASS__, 'maybe_standalone_preview' ), 1 );
		// Prioritaet 0: Die Kopfzeilen muessen raus, bevor das Theme etwas ausgibt. Der Shortcode kommt dafuer zu spaet.
		add_action( 'template_redirect', array( __CLASS__, 'maybe_private_headers' ), 0 );
		// Ab jetzt gibt es die Verschieben-Seite: Die Mails zeigen den Link, wenn der Termintyp es erlaubt.
		add_filter( 'ffbooking_reschedule_available', array( __CLASS__, 'reschedule_available' ), 10, 3 );
	}

	/**
	 * Filter ffbooking_reschedule_available: Verschieben-Link nur, wenn der Termintyp es erlaubt. Nie bei
	 * Termintypen, die eine Bestaetigung verlangen, und nie bei Anfragen.
	 *
	 * @param bool       $available Bisheriger Wert.
	 * @param array      $booking   Buchung.
	 * @param array|null $event     Termintyp.
	 * @return bool
	 */
	public static function reschedule_available( $available, $booking, $event ) {
		return is_array( $event ) && ! empty( $event['allow_reschedule'] ) && empty( $event['requires_approval'] ) && ! empty( $booking['token'] ) && ! self::is_request( $booking );
	}

	/**
	 * Ist oder war die Buchung eine Anfrage, die nie bestaetigt wurde?
	 *
	 * @param array $booking Buchung. Ohne status (Daten direkt nach dem Buchen) gilt sie als Termin.
	 * @return bool
	 */
	protected static function is_request( $booking ) {
		return isset( $booking['status'] ) && in_array(
			$booking['status'],
			array( FFBooking_Bookings::STATUS_PENDING, FFBooking_Bookings::STATUS_DECLINED, FFBooking_Bookings::STATUS_EXPIRED, FFBooking_Bookings::STATUS_WITHDRAWN ),
			true
		);
	}

	/**
	 * Termintyp fuer die Vorschau aus dem Backend, nur fuer angemeldete Admins.
	 *
	 * @return array|null
	 */
	public static function preview_event() {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Nur Anzeige, geschuetzt durch die Rechtepruefung.
		$id = isset( $_GET['ffbooking_preview'] ) ? absint( wp_unslash( $_GET['ffbooking_preview'] ) ) : 0;
		if ( ! $id || ! current_user_can( 'manage_options' ) || ! FFBooking_Install::ready() ) {
			return null;
		}

		return FFBooking_Event_Types::get( $id );
	}

	/**
	 * Steht ein Schluessel aus einem Mail-Link in der Adresse?
	 *
	 * @return bool
	 */
	public static function has_link_key() {
		return '' !== self::cancel_token() || '' !== self::reschedule_token() || '' !== self::operator_token();
	}

	/**
	 * Kopfzeilen fuer Seiten mit einem Schluessel in der Adresse.
	 *
	 * Kein Referrer: Ein Klick auf einen Link der Seite (Datenschutz, Video-Call) traegt die Adresse samt
	 * Schluessel nicht weiter. Kein Cache: Die Seite gehoert genau einer Buchung und landet nie in einem
	 * Seiten-Cache, aus dem sie andere bekaemen. DONOTCACHEPAGE beachten die gaengigen Cache-Plugins.
	 */
	public static function private_headers() {
		if ( ! defined( 'DONOTCACHEPAGE' ) ) {
			define( 'DONOTCACHEPAGE', true );
		}
		if ( headers_sent() ) {
			return;
		}
		if ( function_exists( 'nocache_headers' ) ) {
			nocache_headers();
		}
		header( 'Referrer-Policy: no-referrer' );
	}

	/**
	 * Aktion template_redirect: Kopfzeilen setzen, wenn ein Link aus einer Mail aufgerufen wird.
	 * Gilt auch auf der Buchungsseite im Design der Website, wo der Shortcode erst spaet rendert.
	 */
	public static function maybe_private_headers() {
		if ( is_admin() || ! self::has_link_key() ) {
			return;
		}
		self::private_headers();
	}

	/**
	 * Vorschau-Adresse ausserhalb der Buchungsseite: eigene, schlanke Seite.
	 * Auf der Buchungsseite zeigt der Shortcode die Vorschau im Design der Website.
	 */
	public static function maybe_standalone_preview() {
		if ( is_admin() ) {
			return;
		}
		$event = self::preview_event();
		if ( ! $event || ( self::is_booking_page_request() && ! post_password_required() ) ) {
			return;
		}

		self::private_headers();
		status_header( 200 );
		header( 'Content-Type: text/html; charset=utf-8' );
		?>
<!DOCTYPE html>
<html <?php language_attributes(); ?>>
<head>
	<meta charset="<?php bloginfo( 'charset' ); ?>">
	<meta name="viewport" content="width=device-width, initial-scale=1">
	<meta name="robots" content="noindex, nofollow">
	<title>
	<?php
	/* translators: %s: name of the appointment type */
	echo esc_html( sprintf( __( 'Preview: %s', 'fines-finest-booking' ), $event['title'] ) );
	?>
	</title>
	<?php
	self::enqueue();
	wp_add_inline_style( 'ffbooking-frontend', 'body{margin:0;padding:3rem 1.25rem;background:' . ffbooking_get_color( 'color_bg_deep' ) . ';}.ffb{max-width:760px;margin:0 auto;}' );
	wp_print_styles( array( 'ffbooking-frontend' ) );
	?>
</head>
<body>
	<?php echo self::render_widget( $event, 45, '', true ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- render_widget() escaped jede Ausgabe selbst. ?>
	<?php wp_print_scripts( array( 'ffbooking-frontend' ) ); ?>
</body>
</html>
		<?php
		exit;
	}

	/**
	 * Faengt jeden Absage-Link ab, der nicht auf der Buchungsseite landet.
	 *
	 * Auf der eingetragenen Buchungsseite rendert der Shortcode die Absage im
	 * Design der Website. Ueberall sonst liefert das Plugin eine eigene, schlanke
	 * Seite aus: wenn die Buchungsseite umbenannt oder geloescht wurde (404), wenn
	 * keine eingetragen ist (Link zeigt auf die Startseite), wenn sie
	 * passwortgeschuetzt ist oder wenn der Link zu keinem Termin passt. Alte Links
	 * aus verschickten Mails laufen so nie ins Leere.
	 */
	public static function maybe_standalone_cancel() {
		if ( is_admin() || ! FFBooking_Install::ready() ) {
			return;
		}

		if ( '' === self::cancel_token() && '' === self::reschedule_token() && '' === self::operator_token() ) {
			return;
		}

		if ( self::is_booking_page_request() && ! post_password_required() ) {
			return;
		}

		self::render_standalone_cancel();
	}

	/**
	 * Liest einen Schluessel aus der Adresse.
	 *
	 * @param string $key Parameter.
	 * @return string Leer, wenn keiner mitkommt.
	 */
	protected static function link_param( $key ) {
		// phpcs:disable WordPress.Security.NonceVerification -- Der Link kommt aus einer Mail, ohne Formular. Der Schluessel selbst ist der Schutz.
		if ( isset( $_GET[ $key ] ) && is_string( $_GET[ $key ] ) ) {
			return sanitize_text_field( wp_unslash( $_GET[ $key ] ) );
		}
		// phpcs:enable

		return '';
	}

	/**
	 * Schluessel aus dem Link "Termin verschieben" (derselbe wie fuer die Absage).
	 *
	 * @return string
	 */
	public static function reschedule_token() {
		return self::link_param( 'ffbooking_reschedule' );
	}

	/**
	 * Schluessel aus dem Absage-Link der Betreiber*in (Mail "Neue Buchung").
	 *
	 * @return string
	 */
	public static function operator_token() {
		return self::link_param( 'ffbooking_operator_cancel' );
	}

	/**
	 * Schaltet fuer Absage- und Verschieben-Seite der Endkund*in auf die Sprache des Termintyps.
	 *
	 * Die Seite der Betreiber*in bleibt in der Sprache der Website, wie ihre Mails.
	 *
	 * @return bool Ob umgeschaltet wurde. Dann danach restore_previous_locale() aufrufen.
	 */
	protected static function switch_locale_for_link() {
		if ( ! function_exists( 'switch_to_locale' ) || ! function_exists( 'determine_locale' ) ) {
			return false;
		}
		$token = self::reschedule_token();
		if ( '' === $token ) {
			$token = self::cancel_token();
		}
		if ( '' === $token || '' !== self::operator_token() ) {
			return false;
		}

		$booking = FFBooking_Bookings::get_by_token( $token );
		if ( ! $booking ) {
			return false;
		}
		$locale = FFBooking_Mailer::mail_locale( 'rescheduled', FFBooking_Event_Types::get( (int) $booking['event_type_id'] ) );

		return determine_locale() !== $locale ? switch_to_locale( $locale ) : false;
	}

	/**
	 * Inhalt fuer einen der Links aus den Mails, leer ohne Link.
	 *
	 * @param array|null $slugs Termintypen der Seite fuer den Wechsel beim Verschieben, null fuer alle.
	 * @param int        $days  Vorschau-Tage.
	 * @return string
	 */
	protected static function render_link_view( $slugs = null, $days = 45 ) {
		$operator = self::operator_token();
		if ( '' !== $operator ) {
			return self::render_operator_cancel( $operator );
		}
		$move = self::reschedule_token();
		if ( '' !== $move ) {
			return self::render_reschedule( $move, $slugs, $days );
		}
		$cancel = self::cancel_token();
		if ( '' !== $cancel ) {
			return self::render_cancel( $cancel );
		}

		return '';
	}

	/**
	 * Liest das Absage-Token aus der Adresse.
	 *
	 * ffbooking_cancel ist der aktuelle Parameter. ffb_cancel steht in Mails, die
	 * bis Version 1.2.6 verschickt wurden, und gilt weiter.
	 *
	 * @return string Leer, wenn kein Token mitkommt.
	 */
	public static function cancel_token() {
		// phpcs:disable WordPress.Security.NonceVerification -- Der Link kommt aus einer Mail, ohne Formular. Das Token selbst ist der Schutz.
		foreach ( array( 'ffbooking_cancel', 'ffb_cancel' ) as $key ) {
			if ( isset( $_GET[ $key ] ) && is_string( $_GET[ $key ] ) ) {
				$token = sanitize_text_field( wp_unslash( $_GET[ $key ] ) );
				if ( '' !== $token ) {
					return $token;
				}
			}
		}
		// phpcs:enable

		return '';
	}

	/**
	 * Ist die aktuelle Anfrage die in den Einstellungen eingetragene Buchungsseite?
	 *
	 * @return bool
	 */
	protected static function is_booking_page_request() {
		$configured = (string) ffbooking_get_setting( 'booking_page_url' );
		if ( '' === $configured || is_404() ) {
			return false;
		}

		$page_id = (int) url_to_postid( $configured );
		if ( $page_id > 0 ) {
			return is_singular() && (int) get_queried_object_id() === $page_id;
		}

		// Kein WordPress-Beitrag hinter der Adresse, etwa eine Builder-Vorlage: Pfad vergleichen.
		$current = isset( $_SERVER['REQUEST_URI'] ) ? (string) wp_unslash( $_SERVER['REQUEST_URI'] ) : ''; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput

		if ( '' === trim( (string) wp_parse_url( $configured, PHP_URL_PATH ), '/' ) ) {
			return is_front_page();
		}

		return self::same_path( $configured, $current );
	}

	/**
	 * Vergleicht zwei Adressen allein anhand des Pfads. Schema, Host, Parameter
	 * und ein Schraegstrich am Ende spielen keine Rolle.
	 *
	 * Eine eingetragene Adresse mit Parametern (etwa ?page_id=4) oder ohne Pfad
	 * (die Startseite) laesst sich so nicht sicher vergleichen und ergibt false.
	 *
	 * @param string $configured Eingetragene Buchungsseite.
	 * @param string $current    Aktuelle Anfrage.
	 * @return bool
	 */
	public static function same_path( $configured, $current ) {
		$a = wp_parse_url( (string) $configured );
		$b = wp_parse_url( (string) $current );

		if ( ! is_array( $a ) || ! is_array( $b ) || ! empty( $a['query'] ) ) {
			return false;
		}

		$path_a = trim( isset( $a['path'] ) ? $a['path'] : '', '/' );
		$path_b = trim( isset( $b['path'] ) ? $b['path'] : '', '/' );

		return '' !== $path_a && $path_a === $path_b;
	}

	/**
	 * Liefert die eigenstaendige Seite fuer Absage, Verschieben oder Absage der Betreiber*in aus
	 * und beendet die Anfrage.
	 */
	protected static function render_standalone_cancel() {
		$switched = self::switch_locale_for_link();
		$moving   = '' !== self::reschedule_token() && '' === self::operator_token();
		$title    = $moving ? __( 'Reschedule appointment', 'fines-finest-booking' ) : __( 'Cancel appointment', 'fines-finest-booking' );
		$booking  = '' !== self::operator_token() ? FFBooking_Bookings::get_by_operator_token( self::operator_token() ) : FFBooking_Bookings::get_by_token( $moving ? self::reschedule_token() : self::cancel_token() );
		if ( $booking && self::is_request( $booking ) ) {
			$title = __( 'Appointment request', 'fines-finest-booking' );
		}

		self::private_headers();
		status_header( 200 );

		header( 'Content-Type: text/html; charset=utf-8' );
		?>
<!DOCTYPE html>
<html <?php language_attributes(); ?>>
<head>
	<meta charset="<?php bloginfo( 'charset' ); ?>">
	<meta name="viewport" content="width=device-width, initial-scale=1">
	<meta name="robots" content="noindex, nofollow">
	<title>
	<?php
	/* translators: 1: page title like "Cancel appointment", 2: site name */
	echo esc_html( sprintf( __( '%1$s - %2$s', 'fines-finest-booking' ), $title, get_bloginfo( 'name' ) ) );
	?>
	</title>
	<?php
	// Stylesheet und Skript laufen ueber die WordPress-Warteschlange, wie auf der Buchungsseite.
	self::enqueue();
	// Die zwei Regeln fuer diese Seite haengen am Stylesheet, wie die Farben auch. Kein eigenes style-Element.
	wp_add_inline_style( 'ffbooking-frontend', 'body{margin:0;padding:3rem 1.25rem;background:' . ffbooking_get_color( 'color_bg_deep' ) . ';}.ffb{max-width:' . ( $moving ? '760px' : '560px' ) . ';margin:0 auto;}' );
	wp_print_styles( array( 'ffbooking-frontend' ) );
	?>
</head>
<body>
	<?php echo wp_kses( self::render_link_view( self::booking_page_slugs() ), self::cancel_html() ); ?>
	<?php wp_print_scripts( array( 'ffbooking-frontend' ) ); ?>
</body>
</html>
		<?php
		if ( $switched ) {
			restore_previous_locale();
		}
		exit;
	}

	/**
	 * Schlanke Seite mit einem Hinweis, im Aussehen der Absage-Seite. Kopfzeilen und Status setzt der Aufrufer.
	 *
	 * @param string $title   Titel.
	 * @param string $message Hinweis.
	 */
	public static function note_page( $title, $message ) {
		self::standalone_page( $title, '<div class="ffb ffb-note">' . esc_html( $message ) . '</div>' );
	}

	/**
	 * Schlanke Seite ohne Theme und ohne Skript. Kopfzeilen und Status setzt der Aufrufer.
	 *
	 * @param string $title Titel.
	 * @param string $html  Inhalt, Werte schon maskiert. Laeuft hier noch einmal durch wp_kses().
	 */
	public static function standalone_page( $title, $html ) {
		$allowed           = self::cancel_html();
		$allowed['form']   = array(
			'method' => true,
			'action' => true,
			'class'  => true,
		);
		$allowed['input']  = array(
			'type'  => true,
			'name'  => true,
			'value' => true,
		);
		$allowed['button'] = array(
			'type'  => true,
			'class' => true,
			'name'  => true,
			'value' => true,
		);

		self::enqueue();
		wp_add_inline_style( 'ffbooking-frontend', 'body{margin:0;font-family:system-ui,-apple-system,"Segoe UI",Roboto,sans-serif;padding:3rem 1.25rem;background:' . ffbooking_get_color( 'color_bg_deep' ) . ';}.ffb{max-width:560px;margin:0 auto;}.ffb-cancel form{margin:1.5rem 0 0;}.ffb-cancel form+form{margin-top:2rem;padding-top:1.5rem;border-top:1px solid var(--ffb-line);}.ffb-decline .ffb-btn{background:transparent;color:inherit;border:1px solid currentColor;}' );
		?>
<!DOCTYPE html>
<html <?php language_attributes(); ?>>
<head>
	<meta charset="<?php bloginfo( 'charset' ); ?>">
	<meta name="viewport" content="width=device-width, initial-scale=1">
	<meta name="robots" content="noindex, nofollow">
	<title>
	<?php
	/* translators: 1: page title like "Cancel appointment", 2: site name */
	echo esc_html( sprintf( __( '%1$s - %2$s', 'fines-finest-booking' ), $title, wp_specialchars_decode( (string) get_bloginfo( 'name' ), ENT_QUOTES ) ) );
	?>
	</title>
	<?php wp_print_styles( array( 'ffbooking-frontend' ) ); ?>
</head>
<body>
	<?php echo wp_kses( $html, $allowed ); ?>
</body>
</html>
		<?php
	}

	/**
	 * Termintypen auf der eingetragenen Buchungsseite, fuer den Wechsel beim Verschieben ausserhalb der Seite.
	 *
	 * Liest den Shortcode aus dem Inhalt der Seite. Steht er dort nicht (etwa in einem Builder-Baustein),
	 * ist die Liste leer: Dann bleibt beim Verschieben nur der eigene Termintyp.
	 *
	 * @return array|null Slugs, null heisst alle buchbaren.
	 */
	protected static function booking_page_slugs() {
		$url  = (string) ffbooking_get_setting( 'booking_page_url' );
		$post = '' !== $url ? get_post( (int) url_to_postid( $url ) ) : null;
		if ( ! $post || ! function_exists( 'get_shortcode_regex' ) ) {
			return array();
		}

		return self::slugs_from_content( (string) $post->post_content );
	}

	/**
	 * Termintypen aus dem ersten Buchungs-Shortcode in einem Text.
	 *
	 * @param string $content Inhalt einer Seite.
	 * @return array|null Slugs, null heisst alle buchbaren, leer heisst kein Shortcode gefunden.
	 */
	public static function slugs_from_content( $content ) {
		if ( ! preg_match( '/\[(ffbooking|ff_booking)(\s[^\]]*)?\]/', (string) $content, $match ) ) {
			return array();
		}
		$atts = function_exists( 'shortcode_parse_atts' ) && isset( $match[2] ) ? shortcode_parse_atts( trim( $match[2] ) ) : array();
		$atts = is_array( $atts ) ? $atts : array();

		return self::slugs_from_atts( isset( $atts['event'] ) ? $atts['event'] : '', isset( $atts['events'] ) ? $atts['events'] : '' );
	}

	/**
	 * Termintypen eines Shortcodes aus seinen Angaben event und events.
	 *
	 * @param string $event  Angabe event.
	 * @param string $events Angabe events.
	 * @return array|null Slugs, null heisst alle buchbaren.
	 */
	public static function slugs_from_atts( $event, $events ) {
		$list = self::parse_slugs( '' !== trim( (string) $events ) ? $events : ( false !== strpos( (string) $event, ',' ) ? $event : '' ) );
		if ( $list ) {
			return $list;
		}
		$slug = sanitize_title( (string) $event );

		return '' !== $slug ? array( $slug ) : null;
	}

	/**
	 * Assets registrieren. Laeuft frueh auf init, nicht erst in wp_enqueue_scripts.
	 *
	 * Block-Themes rendern den Seiteninhalt, bevor wp_head() und damit
	 * wp_enqueue_scripts laufen. Der Shortcode wuerde dann Konfiguration und
	 * Farben an noch nicht registrierte Handles haengen, und WordPress wirft
	 * beides stillschweigend weg. Mit der fruehen Registrierung klappt es auf
	 * klassischen Themes, in Oxygen-Codebloecken und auf Block-Themes.
	 */
	public static function register_assets() {
		wp_register_style( 'ffbooking-frontend', FFBOOKING_URL . 'assets/ffb-frontend.css', array(), FFBOOKING_VERSION );
		wp_register_script( 'ffbooking-frontend', FFBOOKING_URL . 'assets/ffb-frontend.js', array(), FFBOOKING_VERSION, true );
	}

	/**
	 * Steht der Shortcode im Beitragsinhalt, laden wir die Assets schon im Kopfbereich.
	 * In Oxygen-Codebloecken greift stattdessen der Aufruf beim Rendern.
	 */
	public static function enqueue_for_content() {
		if ( ! FFBooking_Install::ready() ) {
			return;
		}
		$post = get_post();
		if ( $post && ( has_shortcode( (string) $post->post_content, 'ffbooking' ) || has_shortcode( (string) $post->post_content, 'ff_booking' ) ) ) {
			// Die Texte fuer das Skript entstehen hier. Auf Absage- und Verschieben-Seite in der Sprache des Termintyps.
			$switched = self::switch_locale_for_link();
			self::enqueue();
			if ( $switched ) {
				restore_previous_locale();
			}
		}
	}

	/**
	 * Laedt Stylesheet und Skript samt Konfiguration.
	 */
	protected static function enqueue() {
		if ( ! wp_script_is( 'ffbooking-frontend', 'registered' ) ) {
			self::register_assets();
		}

		wp_enqueue_style( 'ffbooking-frontend' );
		wp_enqueue_script( 'ffbooking-frontend' );
		self::attach_data();
	}

	/**
	 * Haengt Farben und Konfiguration an die Assets. Laeuft nur einmal.
	 */
	protected static function attach_data() {
		if ( self::$rendered ) {
			return;
		}

		wp_add_inline_style( 'ffbooking-frontend', self::inline_vars() );
		wp_localize_script( 'ffbooking-frontend', 'FFBOOKING_CONFIG', self::frontend_config() );

		self::$rendered = true;
	}

	/**
	 * Konfiguration und Texte fuer das Frontend-Skript.
	 *
	 * Alle sichtbaren Texte kommen von hier, damit sie ueber die normalen
	 * Sprachdateien uebersetzt werden. Monats- und Wochentagsnamen liefert WordPress.
	 *
	 * @return array
	 */
	public static function frontend_config() {
		global $wp_locale;

		$months         = array();
		$months_short   = array();
		$weekdays       = array();
		$weekdays_short = array();

		for ( $month = 1; $month <= 12; $month++ ) {
			$name           = $wp_locale->get_month( $month );
			$months[]       = $name;
			$months_short[] = $wp_locale->get_month_abbrev( $name );
		}
		for ( $day = 0; $day <= 6; $day++ ) {
			$name             = $wp_locale->get_weekday( $day );
			$weekdays[]       = $name;
			$weekdays_short[] = $wp_locale->get_weekday_abbrev( $name );
		}

		$config = array(
			'root'          => esc_url_raw( rest_url( FFBooking_Rest::NS ) ),
			'consentText'   => ffbooking_get_setting( 'consent_text' ),
			// Ohne eigene Adresse gilt die Datenschutzseite aus Einstellungen, Datenschutz.
			'privacyUrl'    => ffbooking_get_setting( 'privacy_url' ) ? ffbooking_get_setting( 'privacy_url' ) : get_privacy_policy_url(),
			'utm'           => FFBooking_Campaign::enabled(),
			'utmKey'        => FFBooking_Campaign::STORAGE_KEY,
			'showEnd'       => (bool) ffbooking_get_setting( 'show_end_time' ),
			'months'        => $months,
			'monthsShort'   => $months_short,
			'weekdays'      => $weekdays,
			'weekdaysShort' => $weekdays_short,
			'i18n'          => array(
				'loading'         => __( 'Loading appointments …', 'fines-finest-booking' ),
				'genericError'    => __( 'Something went wrong.', 'fines-finest-booking' ),
				/* translators: %d: duration in minutes */
				'minutes'         => _n( '%d minute', '%d minutes', 2, 'fines-finest-booking' ),
				'meet'            => __( 'Google Meet', 'fines-finest-booking' ),
				'phone'           => __( 'Phone', 'fines-finest-booking' ),
				'noSlots'         => self::no_slots_text(),
				/* translators: %d: number of free slots on a day */
				'slotOne'         => _n( '%d slot', '%d slots', 1, 'fines-finest-booking' ),
				/* translators: %d: number of free slots on a day */
				'slotMany'        => _n( '%d slot', '%d slots', 2, 'fines-finest-booking' ),
				'earlierDays'     => __( 'Earlier days', 'fines-finest-booking' ),
				'laterDays'       => __( 'Later days', 'fines-finest-booking' ),
				'yourAppointment'=> __( 'Your appointment', 'fines-finest-booking' ),
				// Termintypen, die erst bestaetigt werden: Schon vor dem Absenden ist klar, dass es eine Anfrage ist.
				'yourRequest'     => __( 'Your preferred time', 'fines-finest-booking' ),
				'requestNote'     => __( 'This is a request. The appointment is only fixed once I confirm it. You will get an email about it.', 'fines-finest-booking' ),
				/* translators: 1: date like "Tuesday, March 3", 2: time like "15:00" */
				'summary'         => __( '%1$s, %2$s', 'fines-finest-booking' ),
				/* translators: 1: start time like "11:00", 2: end time like "11:45" */
				'timeRange'       => __( '%1$s–%2$s', 'fines-finest-booking' ),
				'name'            => __( 'Name', 'fines-finest-booking' ),
				'email'           => __( 'Email', 'fines-finest-booking' ),
				'phoneOptional'   => __( 'Phone (optional)', 'fines-finest-booking' ),
				'consentFallback' => __( 'I agree to the processing of my data.', 'fines-finest-booking' ),
				'privacyPolicy'   => __( 'Privacy policy', 'fines-finest-booking' ),
				'submit'          => __( 'Book appointment', 'fines-finest-booking' ),
				'fillRequired'    => __( 'Please fill in the required fields.', 'fines-finest-booking' ),
				'consentRequired' => __( 'Without your consent to data processing I cannot set up the appointment.', 'fines-finest-booking' ),
				'booking'         => __( 'Booking …', 'fines-finest-booking' ),
				'successTitle'    => __( 'Your appointment is booked.', 'fines-finest-booking' ),
				/* translators: %s: email address */
				'successMail'     => __( 'I have sent a confirmation to %s, with a calendar file to add the appointment.', 'fines-finest-booking' ),
				'toVideoCall'     => __( 'Join video call', 'fines-finest-booking' ),
				'willCall'        => __( 'I will call you at the agreed time.', 'fines-finest-booking' ),
				'cancelling'      => __( 'Cancelling …', 'fines-finest-booking' ),
				'cancelConfirm'   => __( 'Yes, cancel appointment', 'fines-finest-booking' ),
				/* translators: 1: weekday name, 2: day of month, 3: month name */
				'longDate'        => __( '%1$s, %3$s %2$d', 'fines-finest-booking' ),
				'previewSubmit'   => __( 'Preview: booking is switched off', 'fines-finest-booking' ),
				'moveSubmit'      => __( 'Move appointment', 'fines-finest-booking' ),
				'moving'          => __( 'Moving …', 'fines-finest-booking' ),
				'moveTitle'       => __( 'Your appointment has been moved.', 'fines-finest-booking' ),
				'moveMail'        => __( 'You will get an email with the new time shortly.', 'fines-finest-booking' ),
				'moveIntro'       => __( 'Please answer these questions for the new appointment type.', 'fines-finest-booking' ),
				'opCancelling'    => __( 'Cancelling …', 'fines-finest-booking' ),
				// Termintypen, die erst bestaetigt werden (event.requires_approval bei den freien Zeiten, request in der Antwort).
				'requestSubmit'   => __( 'Request appointment', 'fines-finest-booking' ),
				'requesting'      => __( 'Sending request …', 'fines-finest-booking' ),
				'requestTitle'    => __( 'Your request has arrived.', 'fines-finest-booking' ),
				/* translators: 1: date and time, 2: email address */
				'requestMail'     => __( 'The appointment is not confirmed yet. You get an answer by %1$s at the latest, sent to %2$s.', 'fines-finest-booking' ),
				'withdrawing'     => __( 'Withdrawing …', 'fines-finest-booking' ),
			),
		);

		// Nur in der Vorschau: Mit dem REST-Nonce erkennt die Schnittstelle den angemeldeten Admin.
		if ( self::preview_event() ) {
			$config['nonce'] = wp_create_nonce( 'wp_rest' );
		}

		return $config;
	}

	/**
	 * Text, wenn es gerade keine freien Termine gibt. Mit der Kontaktadresse, damit die Besucher*in weiss, wohin.
	 *
	 * @return string
	 */
	public static function no_slots_text() {
		$email = self::contact_email();
		if ( '' === $email ) {
			return __( 'No appointments are available right now. Send me an email and we will find one.', 'fines-finest-booking' );
		}

		/* translators: %s: email address */
		return sprintf( __( 'No appointments are available right now. Send me an email at %s and we will find one.', 'fines-finest-booking' ), $email );
	}

	/**
	 * Inline-CSS mit den Farbwerten aus den Einstellungen.
	 *
	 * @return string
	 */
	public static function inline_vars() {
		$map = array(
			'--ffb-accent'       => 'color_accent',
			'--ffb-accent-soft'  => 'color_accent_soft',
			'--ffb-secondary'    => 'color_secondary',
			'--ffb-success'      => 'color_success',
			'--ffb-bg'           => 'color_bg',
			'--ffb-bg-deep'      => 'color_bg_deep',
			'--ffb-surface'      => 'color_surface',
			'--ffb-text'         => 'color_text',
			'--ffb-muted'        => 'color_muted',
			'--ffb-font-display' => 'font_display',
			'--ffb-font-body'    => 'font_body',
		);

		$out = '';
		foreach ( $map as $var => $key ) {
			$value = 0 === strpos( $key, 'font_' ) ? ffbooking_get_font( $key ) : ffbooking_get_color( $key );
			$out  .= $var . ':' . $value . ';';
		}

		// Schrift auf dem Buchungsknopf und dem gewaehlten Slot: weiss oder dunkel, je nach Akzentfarbe.
		$out .= '--ffb-on-accent:' . FFBooking_Css::on_color( ffbooking_get_color( 'color_accent' ) ) . ';';

		return '.ffb{' . wp_strip_all_tags( $out ) . '}';
	}

	/**
	 * Logo ueber dem Buchungsfeld, wenn es in den Einstellungen gewaehlt und eingeschaltet ist.
	 *
	 * @return string
	 */
	public static function logo_html() {
		if ( ! (int) ffbooking_get_setting( 'logo_widget' ) ) {
			return '';
		}

		$url = ffbooking_logo_url( 'medium' );
		if ( '' === $url ) {
			return '';
		}

		return '<div class="ffb-logo"><img src="' . esc_url( $url ) . '" alt="' . esc_attr( get_bloginfo( 'name' ) ) . '"></div>';
	}

	/**
	 * Shortcode-Ausgabe.
	 *
	 * @param array $atts Attribute.
	 * @return string
	 */
	public static function render( $atts ) {
		$atts = shortcode_atts(
			array(
				'event'        => '',
				'events'       => '',
				'days'         => 45,
				'quelle'       => '',
				'ueberschrift' => null,
			),
			$atts,
			'ffbooking'
		);

		// Fehlen die Tabellen, gibt es nichts zu buchen. Den Grund nennt das Backend.
		if ( ! FFBooking_Install::ready() ) {
			return '<div class="ffb ffb-note">' . esc_html__( 'No appointment type can be booked right now.', 'fines-finest-booking' ) . '</div>';
		}

		// Absage, Verschieben oder Absage der Betreiber*in, wenn ein Link aus einer Mail aufgerufen wurde.
		$switched = self::switch_locale_for_link();
		self::enqueue();
		$view = self::render_link_view( self::slugs_from_atts( $atts['event'], $atts['events'] ), (int) $atts['days'] );
		if ( $switched ) {
			restore_previous_locale();
		}
		if ( '' !== $view ) {
			// Meist schon auf template_redirect gesetzt. Hier fuer Builder, die anders laden: DONOTCACHEPAGE
			// wirkt auch jetzt noch, die Kopfzeilen nur, solange keine Ausgabe raus ist.
			self::private_headers();
			return $view;
		}

		// Vorschau aus dem Backend: zeigt den gewaehlten Termintyp, auch wenn er noch nicht buchbar ist.
		$preview = self::preview_event();
		if ( $preview ) {
			return self::render_widget( $preview, (int) $atts['days'], '', true );
		}

		// events="a,b" zeigt nur diese Terminarten zur Auswahl. Ein Komma in event wirkt genauso.
		$list = self::parse_slugs( '' !== trim( (string) $atts['events'] ) ? $atts['events'] : ( false !== strpos( (string) $atts['event'], ',' ) ? $atts['event'] : '' ) );
		$slug = $list ? '' : sanitize_title( $atts['event'] );

		if ( ! $slug ) {
			$active = self::filter_events( FFBooking_Event_Types::all( true ), $list );
			if ( empty( $active ) ) {
				return '<div class="ffb ffb-note">' . esc_html__( 'No appointment type can be booked right now.', 'fines-finest-booking' ) . '</div>';
			}
			if ( count( $active ) === 1 ) {
				$slug = $active[0]['slug'];
			} else {
				return self::render_chooser( $active, (int) $atts['days'], $atts['quelle'], $atts['ueberschrift'] );
			}
		}

		$event = FFBooking_Event_Types::get_by_slug( $slug );
		if ( ! $event || ! $event['active'] ) {
			return '<div class="ffb ffb-note">' . esc_html__( 'This appointment type cannot be booked right now.', 'fines-finest-booking' ) . '</div>';
		}

		return self::render_widget( $event, (int) $atts['days'], $atts['quelle'] );
	}

	/**
	 * Zerlegt eine Liste von Slugs aus dem Shortcode, etwa "impfung, nachsorge".
	 *
	 * @param string $value Wert aus dem Shortcode.
	 * @return string[] Slugs in der angegebenen Reihenfolge, ohne Doppelte.
	 */
	public static function parse_slugs( $value ) {
		$out = array();
		foreach ( preg_split( '/[\s,;]+/', (string) $value ) as $part ) {
			$slug = sanitize_title( $part );
			if ( '' !== $slug && ! in_array( $slug, $out, true ) ) {
				$out[] = $slug;
			}
		}

		return $out;
	}

	/**
	 * Beschraenkt die aktiven Termintypen auf die Slugs aus dem Shortcode.
	 *
	 * Ohne Liste bleiben alle in ihrer Reihenfolge. Mit Liste gilt die
	 * Reihenfolge aus dem Shortcode. Unbekannte oder inaktive Slugs fallen weg.
	 *
	 * @param array    $active Aktive Termintypen.
	 * @param string[] $slugs  Slugs aus dem Shortcode.
	 * @return array
	 */
	public static function filter_events( array $active, array $slugs ) {
		if ( empty( $slugs ) ) {
			return array_values( $active );
		}

		$by_slug = array();
		$by_id   = array();
		foreach ( $active as $event ) {
			$by_slug[ $event['slug'] ] = $event;
			if ( isset( $event['id'] ) ) {
				$by_id[ (int) $event['id'] ] = $event;
			}
		}

		// Frueherer Slug nach einer Umbenennung: gilt nur, wenn kein Termintyp den Slug heute traegt.
		$aliases = FFBooking_Event_Types::aliases();

		$out  = array();
		$seen = array();
		foreach ( $slugs as $slug ) {
			$event = null;
			if ( isset( $by_slug[ $slug ] ) ) {
				$event = $by_slug[ $slug ];
			} elseif ( isset( $aliases[ $slug ], $by_id[ $aliases[ $slug ] ] ) ) {
				$event = $by_id[ $aliases[ $slug ] ];
			}
			if ( $event && ! in_array( $event['slug'], $seen, true ) ) {
				$seen[] = $event['slug'];
				$out[]  = $event;
			}
		}

		return $out;
	}

	/**
	 * Bestimmt die Herkunft einer Buchung.
	 *
	 * Steht im Shortcode ein quelle="..."-Attribut, gilt das. Sonst nimmt das
	 * Plugin den Titel der Seite, auf der das Widget steht.
	 *
	 * @param string $quelle Wert aus dem Shortcode.
	 * @return string
	 */
	protected static function resolve_source( $quelle ) {
		$quelle = trim( (string) $quelle );

		if ( '' === $quelle ) {
			$titel = get_the_title();
			if ( is_string( $titel ) ) {
				$quelle = trim( wp_strip_all_tags( $titel ) );
			}
		}

		return mb_substr( sanitize_text_field( $quelle ), 0, 150 );
	}

	/**
	 * Auswahl mehrerer Termintypen.
	 *
	 * @param array       $events  Termintypen.
	 * @param int         $days    Vorschau-Tage.
	 * @param string      $quelle  Herkunft aus dem Shortcode.
	 * @param string|null $heading Ueberschrift aus dem Shortcode. null: Standardtext, leer: keine.
	 * @return string
	 */
	protected static function render_chooser( $events, $days, $quelle = '', $heading = null ) {
		static $count = 0;
		$count++;
		$heading_id = 'ffb-chooser-heading-' . $count;

		if ( null === $heading ) {
			$heading = __( 'Choose your appointment type', 'fines-finest-booking' );
		}
		$heading = trim( sanitize_text_field( (string) $heading ) );

		ob_start();
		?>
		<div class="ffb ffb-chooser">
			<?php echo self::logo_html(); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- logo_html() escapt selbst. ?>
			<?php if ( '' !== $heading ) : ?>
				<h3 class="ffb-chooser__heading" id="<?php echo esc_attr( $heading_id ); ?>"><?php echo esc_html( $heading ); ?></h3>
			<?php endif; ?>
			<div class="ffb-chooser__grid" role="group"<?php echo '' !== $heading ? ' aria-labelledby="' . esc_attr( $heading_id ) . '"' : ''; ?>>
				<?php foreach ( $events as $event ) : ?>
					<button type="button" class="ffb-chooser__card" aria-pressed="false" data-ffb-pick="<?php echo esc_attr( $event['slug'] ); ?>">
						<span class="ffb-chooser__title"><?php echo esc_html( $event['title'] ); ?></span>
						<span class="ffb-chooser__meta">
						<?php
						/* translators: %d: duration in minutes */
						echo esc_html( sprintf( _n( '%d minute', '%d minutes', (int) $event['duration'], 'fines-finest-booking' ), (int) $event['duration'] ) );
						if ( ! empty( $event['requires_approval'] ) ) {
							echo ', ' . esc_html__( 'on request', 'fines-finest-booking' );
						}
						?>
						</span>
						<?php if ( $event['description'] ) : ?>
							<span class="ffb-chooser__desc"><?php echo esc_html( wp_trim_words( wp_strip_all_tags( $event['description'] ), 24 ) ); ?></span>
						<?php endif; ?>
					</button>
				<?php endforeach; ?>
			</div>
			<div class="ffb-widget" data-ffb-widget data-event="" data-days="<?php echo (int) $days; ?>" data-quelle="<?php echo esc_attr( self::resolve_source( $quelle ) ); ?>" hidden></div>
		</div>
		<?php
		return (string) ob_get_clean();
	}

	/**
	 * Buchungs-Widget.
	 *
	 * @param array  $event  Termintyp.
	 * @param int    $days   Vorschau-Tage.
	 * @param string $quelle Herkunft aus dem Shortcode.
	 * @param bool   $preview Vorschau aus dem Backend: zeigt einen Hinweis, Buchen ist gesperrt.
	 * @return string
	 */
	protected static function render_widget( $event, $days, $quelle = '', $preview = false ) {
		$notify = self::contact_email();
		$link   = '<a href="mailto:' . esc_attr( $notify ) . '">' . esc_html( $notify ) . '</a>';

		ob_start();
		?>
		<div class="ffb">
			<?php echo self::logo_html(); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- logo_html() escapt selbst. ?>
			<?php if ( $preview ) : ?>
				<p class="ffb-note ffb-preview-note">
				<?php
				echo esc_html(
					$event['active']
						? __( 'Preview for you as admin. Visitors see the same calendar. Nothing can be booked here.', 'fines-finest-booking' )
						: __( 'Preview for you as admin. This appointment type is not bookable yet, visitors do not see it. Nothing can be booked here.', 'fines-finest-booking' )
				);
				?>
				</p>
			<?php endif; ?>
			<div class="ffb-widget" data-ffb-widget data-event="<?php echo esc_attr( $event['slug'] ); ?>" data-days="<?php echo (int) max( 7, $days ); ?>" data-quelle="<?php echo esc_attr( self::resolve_source( $quelle ) ); ?>"<?php echo $preview ? ' data-preview="1"' : ''; ?>>
				<div class="ffb-loading"><?php echo esc_html__( 'Loading appointments …', 'fines-finest-booking' ); ?></div>
			</div>
			<noscript>
				<p class="ffb-note">
				<?php
				echo wp_kses(
					sprintf(
						/* translators: %s: email address as link */
						__( 'Booking an appointment needs JavaScript. Otherwise just send me an email at %s.', 'fines-finest-booking' ),
						$link
					),
					array( 'a' => array( 'href' => array() ) )
				);
				?>
				</p>
			</noscript>
		</div>
		<?php
		return (string) ob_get_clean();
	}

	/**
	 * Erlaubtes HTML der Absage-Ansicht, fuer wp_kses().
	 *
	 * @return array
	 */
	protected static function cancel_html() {
		return array(
			'div'    => array(
				'class'  => true,
				'hidden' => true,
				'role'   => true,
				'data-*' => true,
			),
			'h2'       => array( 'class' => true ),
			'p'        => array(
				'class'  => true,
				'data-*' => true,
			),
			'strong'   => array(),
			'br'       => array(),
			'span'     => array( 'class' => true ),
			'a'        => array(
				'href'  => true,
				'class' => true,
			),
			'img'      => array(
				'src' => true,
				'alt' => true,
			),
			'details'  => array( 'class' => true ),
			'summary'  => array( 'class' => true ),
			'label'    => array(
				'class' => true,
				'for'   => true,
			),
			'textarea' => array(
				'class'     => true,
				'id'        => true,
				'name'      => true,
				'rows'      => true,
				'maxlength' => true,
				'data-*'    => true,
			),
			'button'   => array(
				'type'         => true,
				'class'        => true,
				'aria-pressed' => true,
				'data-*'       => true,
			),
		);
	}

	/**
	 * Text, wenn ein Termin sich nicht (mehr) verschieben laesst.
	 *
	 * @param string $state Ergebnis von FFBooking_Bookings::reschedule_state().
	 * @return string
	 */
	public static function reschedule_state_text( $state ) {
		switch ( $state ) {
			case 'cancelled':
				return __( 'This appointment has already been cancelled.', 'fines-finest-booking' );
			case 'past':
				return __( 'This appointment is in the past.', 'fines-finest-booking' );
			case 'not_allowed':
				/* translators: %s: email address */
				return sprintf( __( 'This appointment cannot be moved online. Please get in touch directly: %s', 'fines-finest-booking' ), self::contact_email() );
			case 'too_late':
				/* translators: %s: email address */
				return sprintf( __( 'It is too short notice to move the appointment. Please get in touch directly: %s', 'fines-finest-booking' ), self::contact_email() );
			case 'pending':
				return __( 'This request has not been confirmed yet and cannot be moved. Withdraw it and send a new request for another time.', 'fines-finest-booking' );
			case 'declined':
			case 'expired':
			case 'withdrawn':
				return FFBooking_Requests::state_text( $state );
		}

		return '';
	}

	/**
	 * Die eingestellte oeffentliche Kontaktadresse, leer wenn keine gesetzt oder sie ungueltig ist.
	 *
	 * @return string
	 */
	public static function public_email() {
		$public = (string) ffbooking_get_setting( 'public_email' );

		return is_email( $public ) ? $public : '';
	}

	/**
	 * Adresse, an die sich die Endkund*in wenden kann: die oeffentliche Kontaktadresse, sonst die
	 * Benachrichtigungsadresse, sonst der Absender der Mails.
	 *
	 * @return string
	 */
	public static function contact_email() {
		$public = self::public_email();
		if ( '' !== $public ) {
			return $public;
		}

		$notify = (string) ffbooking_get_setting( 'notify_email' );

		return is_email( $notify ) ? $notify : ffbooking_from_email();
	}

	/**
	 * Termintypen, auf die eine Buchung beim Verschieben wechseln darf, der eigene zuerst. Termintypen, die eine
	 * Bestaetigung verlangen, stehen nicht zur Auswahl (FFBooking_Rest::check_target() lehnt sie auch ab).
	 *
	 * @param array      $booking Buchung.
	 * @param array      $active  Buchbare Termintypen.
	 * @param array|null $slugs   Termintypen der Seite, null heisst alle buchbaren.
	 * @return array
	 */
	public static function switch_targets( $booking, $active, $slugs ) {
		$own_id = (int) $booking['event_type_id'];
		$list   = null === $slugs ? array_values( $active ) : self::filter_events( $active, $slugs );
		$own    = array();
		$others = array();

		foreach ( $active as $event ) {
			if ( (int) $event['id'] === $own_id ) {
				$own[] = $event;
			}
		}
		foreach ( $list as $event ) {
			if ( (int) $event['id'] !== $own_id && ! empty( $event['allow_switch_to'] ) && empty( $event['requires_approval'] ) ) {
				$others[] = $event;
			}
		}

		return array_merge( $own, $others );
	}

	/**
	 * Verschieben-Seite fuer die Endkund*in.
	 *
	 * Zeigt nur Vorname, Termintyp, Datum und Uhrzeit. E-Mail, Telefon und Antworten bleiben auf
	 * dem Server, denn der Link kann weitergeleitet werden.
	 *
	 * @param string     $token Schluessel aus dem Mail-Link.
	 * @param array|null $slugs Termintypen der Seite, null heisst alle buchbaren.
	 * @param int        $days  Vorschau-Tage.
	 * @return string
	 */
	public static function render_reschedule( $token, $slugs = null, $days = 45 ) {
		$booking = FFBooking_Bookings::get_by_token( $token );

		if ( ! $booking ) {
			return '<div class="ffb ffb-note">' . esc_html__( 'There is no appointment for this link. Maybe it has already been deleted.', 'fines-finest-booking' ) . '</div>';
		}

		$event   = FFBooking_Event_Types::get( (int) $booking['event_type_id'] );
		$title   = $event ? $event['title'] : __( 'Appointment', 'fines-finest-booking' );
		$state   = FFBooking_Bookings::reschedule_state( $booking, $event );
		$first   = FFBooking_Placeholders::first_name( (string) $booking['name'] );
		$targets = 'ok' === $state ? self::switch_targets( $booking, FFBooking_Event_Types::all( true ), $slugs ) : array();

		if ( 'ok' === $state && empty( $targets ) ) {
			// Der eigene Termintyp ist nicht mehr buchbar und es gibt keinen anderen: wie nicht erlaubt.
			$state = 'not_allowed';
		}

		ob_start();
		?>
		<div class="ffb ffb-reschedule">
			<?php // data-ffb-ask: Nach dem Verschieben nimmt das Skript diesen Kasten weg, er nennt dann den alten Termin. ?>
			<div class="ffb-cancel" data-ffb-ask>
				<h2 class="ffb-cancel__title"><?php esc_html_e( 'Reschedule appointment', 'fines-finest-booking' ); ?></h2>
				<p class="ffb-cancel__meta">
					<?php
					/* translators: %s: first name */
					echo esc_html( '' !== $first ? sprintf( __( 'Hello %s, your appointment:', 'fines-finest-booking' ), $first ) : __( 'Your appointment:', 'fines-finest-booking' ) );
					?>
					<br><strong><?php echo esc_html( $title ); ?></strong><br><?php echo esc_html( FFBooking_Mailer::format_datetime( $booking['start_utc'] ) ); ?>
				</p>
				<?php if ( 'ok' !== $state ) : ?>
					<p class="ffb-note"><?php echo esc_html( self::reschedule_state_text( $state ) ); ?></p>
				<?php else : ?>
					<p><?php esc_html_e( 'Pick a new time. Your old slot becomes free and you get an email with the new appointment.', 'fines-finest-booking' ); ?></p>
				<?php endif; ?>
			</div>
			<?php if ( 'ok' === $state ) : ?>
				<div class="ffb-chooser">
					<?php if ( count( $targets ) > 1 ) : ?>
						<details class="ffb-switch">
							<summary class="ffb-switch__toggle"><?php esc_html_e( 'Choose a different appointment type', 'fines-finest-booking' ); ?></summary>
							<div class="ffb-chooser__grid">
								<?php foreach ( $targets as $target ) : ?>
									<?php $is_own = (int) $target['id'] === (int) $booking['event_type_id']; ?>
									<button type="button" class="ffb-chooser__card<?php echo $is_own ? ' is-active' : ''; ?>" aria-pressed="<?php echo $is_own ? 'true' : 'false'; ?>" data-ffb-pick="<?php echo esc_attr( $target['slug'] ); ?>">
										<span class="ffb-chooser__title"><?php echo esc_html( $target['title'] ); ?></span>
										<span class="ffb-chooser__meta">
										<?php
										/* translators: %d: duration in minutes */
										echo esc_html( sprintf( _n( '%d minute', '%d minutes', (int) $target['duration'], 'fines-finest-booking' ), (int) $target['duration'] ) );
										?>
										</span>
									</button>
								<?php endforeach; ?>
							</div>
						</details>
					<?php endif; ?>
					<div class="ffb-widget" data-ffb-widget data-event="<?php echo esc_attr( $targets[0]['slug'] ); ?>" data-days="<?php echo (int) max( 7, $days ); ?>" data-quelle="" data-reschedule="<?php echo esc_attr( $booking['token'] ); ?>">
						<div class="ffb-loading"><?php esc_html_e( 'Loading appointments …', 'fines-finest-booking' ); ?></div>
					</div>
				</div>
			<?php endif; ?>
		</div>
		<?php
		return (string) ob_get_clean();
	}

	/**
	 * Absage-Seite fuer die Betreiber*in, aus dem Link in der Mail "Neue Buchung".
	 *
	 * Der Aufruf allein sagt nichts ab, erst der Knopf. So loest ein Link-Scanner im Postfach nichts aus.
	 *
	 * @param string $token Schluessel der Betreiber*in.
	 * @return string
	 */
	public static function render_operator_cancel( $token ) {
		$booking = FFBooking_Bookings::get_by_operator_token( $token );

		if ( ! $booking ) {
			return '<div class="ffb ffb-note">' . esc_html__( 'There is no appointment for this link. Maybe it has already been deleted.', 'fines-finest-booking' ) . '</div>';
		}

		$event = FFBooking_Event_Types::get( (int) $booking['event_type_id'] );
		$title = $event ? $event['title'] : __( 'Appointment', 'fines-finest-booking' );
		$first = FFBooking_Placeholders::first_name( (string) $booking['name'] );
		$past  = strtotime( $booking['start_utc'] . ' UTC' ) < time();
		// Der Name nur, solange es etwas abzusagen gibt. Dieselbe Regel wie auf der Entscheidungsseite, der Schluessel ist derselbe.
		$open  = 'cancelled' !== $booking['status'] && ! $past;
		$field = 'ffb-op-message-' . substr( md5( (string) $booking['operator_token'] ), 0, 8 );

		if ( self::is_request( $booking ) ) {
			// Ueber eine offene Anfrage entscheidet nur die Entscheidungsseite, hier gibt es nichts abzusagen.
			$state = FFBooking_Bookings::current_state( $booking );

			return self::request_box(
				$title,
				$booking,
				'<p class="ffb-note">' . esc_html( FFBooking_Requests::state_text( $state ) ) . '</p>'
				. ( FFBooking_Bookings::STATUS_PENDING === $state ? '<p><a href="' . esc_url( FFBooking_Mailer::decision_url( $booking ) ) . '">' . esc_html__( 'Confirm or decline', 'fines-finest-booking' ) . '</a></p>' : '' )
			);
		}

		ob_start();
		?>
		<div class="ffb">
			<div class="ffb-cancel" data-ffb-operator-cancel data-token="<?php echo esc_attr( $booking['operator_token'] ); ?>">
				<h2 class="ffb-cancel__title"><?php esc_html_e( 'Cancel appointment', 'fines-finest-booking' ); ?></h2>
				<p class="ffb-cancel__meta"><strong><?php echo esc_html( $title ); ?></strong><br><?php echo esc_html( FFBooking_Mailer::format_datetime( $booking['start_utc'] ) ); ?><?php echo $open ? '<br>' . esc_html( (string) $booking['name'] ) : ''; ?></p>

				<?php if ( 'cancelled' === $booking['status'] ) : ?>
					<p class="ffb-note"><?php esc_html_e( 'This appointment has already been cancelled.', 'fines-finest-booking' ); ?></p>
				<?php elseif ( $past ) : ?>
					<p class="ffb-note"><?php esc_html_e( 'This appointment is in the past.', 'fines-finest-booking' ); ?></p>
				<?php else : ?>
					<p data-ffb-ask><?php esc_html_e( 'The person gets an email with your message and a link to book a new appointment.', 'fines-finest-booking' ); ?></p>
					<div class="ffb-field">
						<label class="ffb-field__label" for="<?php echo esc_attr( $field ); ?>">
						<?php
						/* translators: %s: first name of the person who booked */
						echo esc_html( sprintf( __( 'Message to %s (optional)', 'fines-finest-booking' ), '' !== $first ? $first : __( 'the person', 'fines-finest-booking' ) ) );
						?>
						</label>
						<textarea class="ffb-field__input" id="<?php echo esc_attr( $field ); ?>" name="message" rows="4" maxlength="1000" data-ffb-operator-message></textarea>
					</div>
					<button type="button" class="ffb-btn ffb-btn--primary" data-ffb-operator-confirm><?php esc_html_e( 'Cancel and send email', 'fines-finest-booking' ); ?></button>
					<div class="ffb-message" role="status" data-ffb-cancel-message hidden></div>
				<?php endif; ?>
			</div>
		</div>
		<?php
		return (string) ob_get_clean();
	}

	/**
	 * Kasten zu einer Anfrage: Termintyp und Zeit, darunter der Inhalt.
	 *
	 * @param string $title   Name des Termintyps.
	 * @param array  $booking Buchung.
	 * @param string $content Inhalt, Werte schon maskiert.
	 * @param string $token   Schluessel fuer das Skript, leer ohne Knopf.
	 * @return string
	 */
	protected static function request_box( $title, $booking, $content, $token = '' ) {
		return '<div class="ffb"><div class="ffb-cancel"' . ( '' !== $token ? ' data-ffb-cancel data-token="' . esc_attr( $token ) . '"' : '' ) . '>'
			. '<h2 class="ffb-cancel__title">' . esc_html__( 'Appointment request', 'fines-finest-booking' ) . '</h2>'
			. '<p class="ffb-cancel__meta"><strong>' . esc_html( $title ) . '</strong><br>' . esc_html( FFBooking_Mailer::format_datetime( $booking['start_utc'] ) ) . '</p>'
			. $content . '</div></div>';
	}

	/**
	 * Link "Andere Zeit anfragen" zur Buchungsseite, wenn eine Anfrage beendet ist.
	 *
	 * @param bool $hidden Noch verborgen: Das Skript zeigt ihn, sobald die Anfrage zurueckgezogen ist.
	 * @return string HTML, leer ohne Buchungsseite in den Einstellungen.
	 */
	protected static function other_time_link( $hidden = false ) {
		$page = (string) ffbooking_get_setting( 'booking_page_url', '' );
		if ( '' === $page ) {
			return '';
		}

		return '<div class="ffb-cancel__move" data-ffb-after' . ( $hidden ? ' hidden' : '' ) . '><p><a href="' . esc_url( $page ) . '">' . esc_html__( 'Request another time', 'fines-finest-booking' ) . '</a></p></div>';
	}

	/**
	 * Seite zum Zurueckziehen einer Anfrage. Derselbe Link und dasselbe Skript wie bei der Absage: Erst der Knopf
	 * loest etwas aus. Beendete Anfragen zeigen nur ihren Stand.
	 *
	 * @param array  $booking Buchung.
	 * @param string $title   Name des Termintyps.
	 * @return string
	 */
	protected static function render_withdraw( $booking, $title ) {
		$state = FFBooking_Bookings::current_state( $booking );
		if ( FFBooking_Bookings::STATUS_PENDING !== $state ) {
			return self::request_box( $title, $booking, '<p class="ffb-note">' . esc_html( FFBooking_Requests::state_text( $state ) ) . '</p>' . self::other_time_link() );
		}

		return self::request_box(
			$title,
			$booking,
			'<p data-ffb-ask>' . esc_html__( 'Your request has not been confirmed yet. Do you want to withdraw it? The time becomes available again.', 'fines-finest-booking' ) . '</p>'
			. '<button type="button" class="ffb-btn ffb-btn--primary" data-ffb-cancel-confirm>' . esc_html__( 'Yes, withdraw request', 'fines-finest-booking' ) . '</button>'
			. '<div class="ffb-message" role="status" data-ffb-cancel-message hidden></div>'
			. self::other_time_link( true ),
			FFBooking_Requests::WITHDRAW_PREFIX . $booking['token']
		);
	}

	/**
	 * Storno-Ansicht.
	 *
	 * @param string $token Token aus dem Mail-Link.
	 * @return string
	 */
	public static function render_cancel( $token ) {
		$booking = FFBooking_Bookings::get_by_token( $token );

		if ( ! $booking ) {
			return '<div class="ffb ffb-note">' . esc_html__( 'There is no appointment for this link. Maybe it has already been deleted.', 'fines-finest-booking' ) . '</div>';
		}

		$event = FFBooking_Event_Types::get( $booking['event_type_id'] );
		$title = $event ? $event['title'] : __( 'Appointment', 'fines-finest-booking' );

		if ( self::is_request( $booking ) ) {
			return self::render_withdraw( $booking, $title );
		}

		$when  = FFBooking_Mailer::format_datetime( $booking['start_utc'] );
		$past  = strtotime( $booking['start_utc'] . ' UTC' ) < time();
		// Dieselbe Pruefung wie auf der Verschieben-Seite: erlaubt, bestaetigt, nicht zu kurzfristig.
		$move  = 'ok' === FFBooking_Bookings::reschedule_state( $booking, $event ) ? FFBooking_Mailer::reschedule_url( $booking ) : '';

		ob_start();
		?>
		<div class="ffb">
			<div class="ffb-cancel" data-ffb-cancel data-token="<?php echo esc_attr( $booking['token'] ); ?>">
				<h2 class="ffb-cancel__title"><?php esc_html_e( 'Cancel appointment', 'fines-finest-booking' ); ?></h2>
				<p class="ffb-cancel__meta"><strong><?php echo esc_html( $title ); ?></strong><br><?php echo esc_html( $when ); ?></p>

				<?php if ( 'cancelled' === $booking['status'] ) : ?>
					<p class="ffb-note"><?php esc_html_e( 'This appointment has already been cancelled.', 'fines-finest-booking' ); ?></p>
				<?php elseif ( $past ) : ?>
					<p class="ffb-note"><?php esc_html_e( 'This appointment is in the past.', 'fines-finest-booking' ); ?></p>
				<?php else : ?>
					<p data-ffb-ask><?php esc_html_e( 'Do you want to cancel the appointment? The slot becomes available again.', 'fines-finest-booking' ); ?></p>
					<?php if ( '' !== $move ) : ?>
						<?php // Auch dieser Hinweis verschwindet nach der Absage. ?>
						<p class="ffb-cancel__move" data-ffb-ask><?php esc_html_e( 'Prefer another time?', 'fines-finest-booking' ); ?> <a href="<?php echo esc_url( $move ); ?>"><?php esc_html_e( 'Reschedule the appointment', 'fines-finest-booking' ); ?></a></p>
					<?php endif; ?>
					<button type="button" class="ffb-btn ffb-btn--primary" data-ffb-cancel-confirm><?php esc_html_e( 'Yes, cancel appointment', 'fines-finest-booking' ); ?></button>
					<div class="ffb-message" role="status" data-ffb-cancel-message hidden></div>
				<?php endif; ?>
			</div>
		</div>
		<?php
		return (string) ob_get_clean();
	}
}
