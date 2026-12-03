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

		nocache_headers();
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

		$token = self::cancel_token();
		if ( '' === $token ) {
			return;
		}

		if ( self::is_booking_page_request() && ! post_password_required() ) {
			return;
		}

		self::render_standalone_cancel( $token );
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
	 * Liefert die eigenstaendige Absage-Seite aus und beendet die Anfrage.
	 *
	 * @param string $token Token aus dem Mail-Link.
	 */
	protected static function render_standalone_cancel( $token ) {
		nocache_headers();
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
	/* translators: %s: site name */
	echo esc_html( sprintf( __( 'Cancel appointment - %s', 'fines-finest-booking' ), get_bloginfo( 'name' ) ) );
	?>
	</title>
	<?php
	// Stylesheet und Skript laufen ueber die WordPress-Warteschlange, wie auf der Buchungsseite.
	self::enqueue();
	// Die zwei Regeln fuer diese Seite haengen am Stylesheet, wie die Farben auch. Kein eigenes style-Element.
	wp_add_inline_style( 'ffbooking-frontend', 'body{margin:0;padding:3rem 1.25rem;background:' . ffbooking_get_color( 'color_bg_deep' ) . ';}.ffb{max-width:560px;}' );
	wp_print_styles( array( 'ffbooking-frontend' ) );
	?>
</head>
<body>
	<?php echo wp_kses( self::render_cancel( $token ), self::cancel_html() ); ?>
	<?php wp_print_scripts( array( 'ffbooking-frontend' ) ); ?>
</body>
</html>
		<?php
		exit;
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
			self::enqueue();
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
				'noSlots'         => __( 'No appointments are available right now. Send me an email and we will find one.', 'fines-finest-booking' ),
				/* translators: %d: number of free slots on a day */
				'slotOne'         => _n( '%d slot', '%d slots', 1, 'fines-finest-booking' ),
				/* translators: %d: number of free slots on a day */
				'slotMany'        => _n( '%d slot', '%d slots', 2, 'fines-finest-booking' ),
				'yourAppointment' => __( 'Your appointment', 'fines-finest-booking' ),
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
			),
		);

		// Nur in der Vorschau: Mit dem REST-Nonce erkennt die Schnittstelle den angemeldeten Admin.
		if ( self::preview_event() ) {
			$config['nonce'] = wp_create_nonce( 'wp_rest' );
		}

		return $config;
	}

	/**
	 * Inline-CSS mit den Farbwerten aus den Einstellungen.
	 *
	 * @return string
	 */
	protected static function inline_vars() {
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

		self::enqueue();

		// Storno-Ansicht, wenn der Mail-Link aufgerufen wurde.
		$cancel_token = self::cancel_token();
		if ( $cancel_token ) {
			return self::render_cancel( $cancel_token );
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
		foreach ( $active as $event ) {
			$by_slug[ $event['slug'] ] = $event;
		}

		$out = array();
		foreach ( $slugs as $slug ) {
			if ( isset( $by_slug[ $slug ] ) ) {
				$out[] = $by_slug[ $slug ];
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
		$notify = (string) ffbooking_get_setting( 'notify_email' );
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
				'data-*' => true,
			),
			'h2'     => array( 'class' => true ),
			'p'      => array( 'class' => true ),
			'strong' => array(),
			'br'     => array(),
			'button' => array(
				'type'   => true,
				'class'  => true,
				'data-*' => true,
			),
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
		$when  = FFBooking_Mailer::format_datetime( $booking['start_utc'] );
		$past  = strtotime( $booking['start_utc'] . ' UTC' ) < time();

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
					<p><?php esc_html_e( 'Do you want to cancel the appointment? The slot becomes available again.', 'fines-finest-booking' ); ?></p>
					<button type="button" class="ffb-btn ffb-btn--primary" data-ffb-cancel-confirm><?php esc_html_e( 'Yes, cancel appointment', 'fines-finest-booking' ); ?></button>
					<div class="ffb-message" data-ffb-cancel-message hidden></div>
				<?php endif; ?>
			</div>
		</div>
		<?php
		return (string) ob_get_clean();
	}
}
