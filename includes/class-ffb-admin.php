<?php
/**
 * Backend: Buchungen, Termintypen, Einstellungen.
 *
 * @package FinesFinestBooking
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Adminoberflaeche.
 */
class FFBooking_Admin {

	/**
	 * Wochentage 1 (Montag) bis 7 (Sonntag) in der Sprache der Website.
	 *
	 * @return array
	 */
	public static function weekdays() {
		global $wp_locale;

		$out = array();
		for ( $day = 1; $day <= 7; $day++ ) {
			// WordPress zaehlt 0 = Sonntag bis 6 = Samstag.
			$out[ $day ] = $wp_locale->get_weekday( $day % 7 );
		}

		return $out;
	}

	/**
	 * Hooks registrieren.
	 */
	public static function init() {
		add_action( 'admin_menu', array( __CLASS__, 'menu' ) );
		add_action( 'admin_init', array( __CLASS__, 'handle_actions' ) );
		add_action( 'admin_enqueue_scripts', array( __CLASS__, 'assets' ) );
		add_action( 'wp_ajax_ffbooking_preview_slots', array( __CLASS__, 'ajax_preview_slots' ) );
		FFBooking_Mails_Admin::init();
		add_action( 'admin_notices', array( __CLASS__, 'activation_notice' ) );
		add_action( 'admin_notices', array( 'FFBooking_Install', 'admin_notices' ) );
		add_action( 'admin_notices', array( 'FFBooking_Requests', 'admin_notice' ) );
		add_action( 'admin_notices', array( __CLASS__, 'secrets_notice' ) );
		add_filter( 'plugin_action_links_' . plugin_basename( FFBOOKING_FILE ), array( __CLASS__, 'plugin_links' ) );
		add_filter( 'plugin_row_meta', array( __CLASS__, 'plugin_row_meta' ), 10, 2 );
	}

	/**
	 * Links "Einstellungen", "Termintypen" und "Spende" in der Pluginliste.
	 *
	 * @param array $links Bisherige Links.
	 * @return array
	 */
	public static function plugin_links( $links ) {
		$own = array(
			'<a href="' . esc_url( admin_url( 'admin.php?page=ffbooking-settings' ) ) . '">' . esc_html__( 'Settings', 'fines-finest-booking' ) . '</a>',
			'<a href="' . esc_url( admin_url( 'admin.php?page=ffbooking-event-types' ) ) . '">' . esc_html__( 'Appointment types', 'fines-finest-booking' ) . '</a>',
		);

		// Kaffeekasse, nur mit hinterlegter Adresse.
		if ( FFBOOKING_DONATE_URL ) {
			$own[] = '<a href="' . esc_url( FFBOOKING_DONATE_URL ) . '" target="_blank" rel="noopener"><strong>' . esc_html__( 'Donate', 'fines-finest-booking' ) . '</strong></a>';
		}

		return array_merge( $own, (array) $links );
	}

	/**
	 * Adresse der Anleitung. Auf deutschen Websites die ausfuehrliche deutsche Anleitung,
	 * sonst der Abschnitt "Installation" im WordPress-Verzeichnis.
	 *
	 * @return string
	 */
	public static function guide_url() {
		$url = 0 === strpos( (string) get_user_locale(), 'de' )
			? 'https://github.com/FinesFinest/fines-finest-booking/blob/main/docs/INSTALL.md'
			: 'https://wordpress.org/plugins/fines-finest-booking/#installation';

		/**
		 * Adresse hinter dem Link "Anleitung" in der Pluginliste.
		 *
		 * @param string $url Adresse.
		 */
		return (string) apply_filters( 'ffbooking_guide_url', $url );
	}

	/**
	 * Adresse fuer Fragen zum Plugin: das Support-Forum im WordPress-Verzeichnis.
	 *
	 * @return string
	 */
	public static function support_url() {
		/**
		 * Adresse hinter dem Link "Support" in der Pluginliste.
		 *
		 * @param string $url Adresse.
		 */
		return (string) apply_filters( 'ffbooking_support_url', 'https://wordpress.org/support/plugin/fines-finest-booking/' );
	}

	/**
	 * Links "Anleitung" und "Support" in der Zeile mit Version und Autorin.
	 *
	 * @param array  $links Bisherige Links.
	 * @param string $file  Plugin, zu dem die Zeile gehoert.
	 * @return array
	 */
	public static function plugin_row_meta( $links, $file ) {
		if ( plugin_basename( FFBOOKING_FILE ) !== $file ) {
			return $links;
		}

		$links   = (array) $links;
		$links[] = '<a href="' . esc_url( self::guide_url() ) . '" target="_blank" rel="noopener">' . esc_html__( 'Setup guide', 'fines-finest-booking' ) . '</a>';
		$links[] = '<a href="' . esc_url( self::support_url() ) . '" target="_blank" rel="noopener">' . esc_html__( 'Support', 'fines-finest-booking' ) . '</a>';

		return $links;
	}

	/**
	 * Adminstyles laden.
	 *
	 * @param string $hook Aktuelle Seite.
	 */
	public static function assets( $hook ) {
		if ( false === strpos( $hook, 'ffbooking-' ) && 'toplevel_page_ffb-bookings' !== $hook ) {
			return;
		}
		wp_enqueue_style( 'ffbooking-admin', FFBOOKING_URL . 'assets/ffb-admin.css', array(), FFBOOKING_VERSION );
		wp_enqueue_script( 'ffbooking-admin', FFBOOKING_URL . 'assets/ffb-admin.js', array(), FFBOOKING_VERSION, true );

		// Einstellungen: Mediathek fuer das Logo und das CSS des Frontends fuer die Vorschau im Reiter Design.
		if ( false !== strpos( $hook, 'ffbooking-settings' ) ) {
			wp_enqueue_media();
			wp_enqueue_style( 'ffbooking-frontend', FFBOOKING_URL . 'assets/ffb-frontend.css', array(), FFBOOKING_VERSION );
		}
		wp_localize_script( 'ffbooking-admin', 'FFBOOKING_ADMIN', self::script_texts() );
	}

	/**
	 * Texte fuer ffb-admin.js. Auch die Einladungsseite nutzt das Skript (Kopierknoepfe, Pruefung der
	 * Google-Felder, ganztaegige Eintraege).
	 *
	 * @return array
	 */
	public static function script_texts() {
		return array(
			'copied'         => __( 'Copied', 'fines-finest-booking' ),
			/* translators: %s: the ending of every Google client ID */
			'idSuffix'       => sprintf( __( 'The client ID ends with %s. Copy it again in full.', 'fines-finest-booking' ), FFBooking_Google_Check::CLIENT_SUFFIX ),
			'idSwapped'      => __( 'This looks like the client secret. Enter the client ID here and the secret in the field below.', 'fines-finest-booking' ),
			'secretIsId'     => __( 'This looks like the client ID. Enter the client secret here, it usually starts with GOCSPX-.', 'fines-finest-booking' ),
			'spaces'         => __( 'There is a space or line break in it. Copy the value again.', 'fines-finest-booking' ),
			'ajaxUrl'        => admin_url( 'admin-ajax.php' ),
			'previewNonce'   => wp_create_nonce( 'ffbooking_preview' ),
			'previewLoading' => __( 'Calculating free times …', 'fines-finest-booking' ),
			'previewError'   => __( 'The preview could not be loaded.', 'fines-finest-booking' ),
			'hoursCopied'    => __( 'Business hours copied. Save to keep them.', 'fines-finest-booking' ),
			'logoTitle'      => __( 'Choose logo', 'fines-finest-booking' ),
			'logoButton'     => __( 'Use as logo', 'fines-finest-booking' ),
			'colorsDone'     => __( 'Colours calculated. Check the preview and save.', 'fines-finest-booking' ),
			/* translators: 1: number of start times, 2: list of times like "09:00, 09:15, 09:30" */
			'stepPreview'    => __( 'Example for 9:00 to 12:00: %1$d start times, %2$s', 'fines-finest-booking' ),
			'stepNone'       => __( 'Example for 9:00 to 12:00: the appointment is longer than three hours, so this window has no start time.', 'fines-finest-booking' ),
			'stepGap'        => __( 'Start times are further apart than the appointment lasts. Free gaps stay between the appointments.', 'fines-finest-booking' ),
			/* translators: 1: number of entries, 2: entry titles, comma separated */
			'alldayKeepOne'  => _n( '%1$d entry you changed individually stays as it is: %2$s', '%1$d entries you changed individually stay as they are: %2$s', 1, 'fines-finest-booking' ),
			/* translators: 1: number of entries, 2: entry titles, comma separated */
			'alldayKeepMore' => _n( '%1$d entry you changed individually stays as it is: %2$s', '%1$d entries you changed individually stay as they are: %2$s', 2, 'fines-finest-booking' ),
			'mail'           => FFBooking_Mails_Admin::script_texts(),
		);
	}

	/**
	 * Menue aufbauen.
	 */
	public static function menu() {
		add_menu_page( __( 'Bookings', 'fines-finest-booking' ), __( 'Bookings', 'fines-finest-booking' ), 'manage_options', 'ffbooking-bookings', array( __CLASS__, 'page_bookings' ), 'dashicons-calendar-alt', 26 );
		add_submenu_page( 'ffbooking-bookings', __( 'Bookings', 'fines-finest-booking' ), __( 'Bookings', 'fines-finest-booking' ), 'manage_options', 'ffbooking-bookings', array( __CLASS__, 'page_bookings' ) );
		add_submenu_page( 'ffbooking-bookings', __( 'Appointment types', 'fines-finest-booking' ), __( 'Appointment types', 'fines-finest-booking' ), 'manage_options', 'ffbooking-event-types', array( __CLASS__, 'page_event_types' ) );
		add_submenu_page( 'ffbooking-bookings', __( 'Settings', 'fines-finest-booking' ), __( 'Settings', 'fines-finest-booking' ), 'manage_options', 'ffbooking-settings', array( __CLASS__, 'page_settings' ) );
		self::menu_bubble();
	}

	/**
	 * Zahl offener Anfragen am Menuepunkt.
	 *
	 * Erst nach der Anmeldung der Seiten an den Titel gehaengt: WordPress baut die Namen der Unterseiten
	 * aus dem Menuetitel, mit der Zahl im Titel wuerden sie sich bei jeder Anfrage aendern.
	 */
	public static function menu_bubble() {
		global $menu;

		if ( ! is_array( $menu ) || ! current_user_can( 'manage_options' ) || ! FFBooking_Install::ready() ) {
			return;
		}
		$count = FFBooking_Bookings::count_pending();
		if ( $count < 1 ) {
			return;
		}
		foreach ( $menu as $key => $item ) {
			if ( isset( $item[2] ) && 'ffbooking-bookings' === $item[2] ) {
				$menu[ $key ][0] .= ' ' . self::count_bubble( $count ); // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- so haengt auch WordPress selbst seine Zahlen an.
			}
		}
	}

	/**
	 * Zahl im Stil von WordPress, fuer Screenreader mit Worten.
	 *
	 * @param int $count Anzahl offener Anfragen, groesser 0.
	 * @return string HTML.
	 */
	protected static function count_bubble( $count ) {
		/* translators: %s: number of open requests */
		$words = sprintf( _n( '%s open request', '%s open requests', $count, 'fines-finest-booking' ), number_format_i18n( $count ) );

		return sprintf(
			'<span class="awaiting-mod count-%1$d"><span class="pending-count" aria-hidden="true">%2$s</span><span class="screen-reader-text">%3$s</span></span>',
			(int) $count,
			esc_html( number_format_i18n( $count ) ),
			esc_html( $words )
		);
	}

	/**
	 * Formulare und Links verarbeiten.
	 */
	public static function handle_actions() {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}

		// OAuth-Rueckkehr von Google.
		if ( isset( $_GET['page'] ) && 'ffbooking-settings' === $_GET['page'] && ( isset( $_GET['code'] ) || isset( $_GET['error'] ) ) ) { // phpcs:ignore WordPress.Security.NonceVerification
			self::handle_google_return();
		}

		if ( isset( $_POST['ffbooking_action'] ) ) {
			$action = sanitize_key( wp_unslash( $_POST['ffbooking_action'] ) );
			check_admin_referer( 'ffbooking_' . $action );

			if ( 'save_settings' === $action ) {
				self::save_settings();
			} elseif ( 'save_event_type' === $action && FFBooking_Install::ready() ) {
				self::save_event_type();
			} elseif ( 'confirm_request' === $action && FFBooking_Install::ready() ) {
				self::confirm_request();
			} elseif ( 'decline_request' === $action && FFBooking_Install::ready() ) {
				self::decline_request();
			} elseif ( 'save_allday' === $action ) {
				self::save_allday();
			} elseif ( 'invite_save' === $action || 'invite_create' === $action ) {
				FFBooking_Invites_Admin::handle_post( $action );
			}
		}

		if ( isset( $_GET['ffbooking_do'] ) ) {
			$do = sanitize_key( wp_unslash( $_GET['ffbooking_do'] ) );

			if ( 'allday_refresh' === $do ) {
				check_admin_referer( 'ffbooking_allday_refresh' );
				delete_transient( FFBooking_Allday::LIST_CACHE );
				FFBooking_Google::get_calendars( true );
				wp_safe_redirect( admin_url( 'admin.php?page=ffbooking-settings#ffb-tab-allday' ) );
				exit;
			}

			if ( 'calendars_refresh' === $do ) {
				check_admin_referer( 'ffbooking_calendars_refresh' );
				FFBooking_Google::get_calendars( true );
				delete_transient( FFBooking_Allday::LIST_CACHE );
				wp_safe_redirect( admin_url( 'admin.php?page=ffbooking-settings#ffb-tab-google' ) );
				exit;
			}

			if ( 'disconnect' === $do ) {
				check_admin_referer( 'ffbooking_disconnect' );
				FFBooking_Google::disconnect();
				wp_safe_redirect( admin_url( 'admin.php?page=ffbooking-settings&ffbooking_notice=disconnected' ) );
				exit;
			}

			if ( 'check_google' === $do ) {
				check_admin_referer( 'ffbooking_check_google' );
				if ( FFBooking_Google::is_connected() ) {
					FFBooking_Google_Check::run_connection_check();
				} else {
					FFBooking_Google_Check::run_credentials_check();
				}
				wp_safe_redirect( admin_url( 'admin.php?page=ffbooking-settings&ffbooking_notice=check_done#ffb-wizard' ) );
				exit;
			}

			if ( 'invite_revoke' === $do ) {
				check_admin_referer( 'ffbooking_invite_revoke' );
				FFBooking_Invites_Admin::revoke( isset( $_GET['kind'] ) ? sanitize_key( wp_unslash( $_GET['kind'] ) ) : '' );
			}

			if ( 'dismiss_redirect_notice' === $do ) {
				check_admin_referer( 'ffbooking_dismiss_redirect_notice' );
				delete_option( FFBooking_Install::REDIRECT_NOTICE_OPTION );
				wp_safe_redirect( admin_url( 'admin.php?page=ffbooking-settings' ) );
				exit;
			}

			// Alles Weitere arbeitet mit den Tabellen des Plugins.
			if ( ! FFBooking_Install::ready() ) {
				return;
			}

			if ( 'cancel_booking' === $do ) {
				check_admin_referer( 'ffbooking_cancel_booking' );
				// Absage aus dem Backend kommt von der Betreiber*in: mit ihrer Nachricht, ohne Mail an sie selbst.
				$nachricht = isset( $_POST['cancel_message'] ) ? sanitize_textarea_field( wp_unslash( $_POST['cancel_message'] ) ) : '';
				FFBooking_Bookings::cancel( isset( $_GET['id'] ) ? absint( wp_unslash( $_GET['id'] ) ) : 0, true, 'operator', $nachricht );
				wp_safe_redirect( self::list_url( 'cancelled' ) );
				exit;
			}

			if ( 'delete_event_type' === $do ) {
				check_admin_referer( 'ffbooking_delete_event_type' );
				$id    = isset( $_GET['id'] ) ? absint( wp_unslash( $_GET['id'] ) ) : 0;
				$offen = FFBooking_Bookings::count_upcoming( $id );

				// Mit kuenftigen Terminen nicht loeschen: Die Buchungen verloeren sonst still ihre Erinnerung.
				if ( $offen > 0 ) {
					$meldung = sprintf(
						/* translators: %d: number of upcoming appointments */
						_n( 'This appointment type still has %d upcoming appointment.', 'This appointment type still has %d upcoming appointments.', $offen, 'fines-finest-booking' ),
						$offen
					);
					set_transient( 'ffbooking_admin_error', $meldung . ' ' . __( 'Cancel those appointments and decide open requests first, or untick "Bookable" on the appointment type until they are over.', 'fines-finest-booking' ), 60 );
					wp_safe_redirect( admin_url( 'admin.php?page=ffbooking-event-types&ffbooking_notice=not_deleted' ) );
					exit;
				}

				FFBooking_Event_Types::delete( $id );
				wp_safe_redirect( admin_url( 'admin.php?page=ffbooking-event-types&ffbooking_notice=deleted' ) );
				exit;
			}

			if ( 'create_page' === $do ) {
				check_admin_referer( 'ffbooking_create_page' );
				$title   = __( 'Book an appointment', 'fines-finest-booking' );
				$page_id = wp_insert_post(
					array(
						'post_type'    => 'page',
						'post_status'  => 'publish',
						'post_title'   => $title,
						'post_name'    => sanitize_title( $title ),
						'post_content' => '<!-- wp:shortcode -->[ffbooking]<!-- /wp:shortcode -->',
						'post_author'  => get_current_user_id(),
					),
					true
				);

				if ( is_wp_error( $page_id ) ) {
					set_transient( 'ffbooking_admin_error', $page_id->get_error_message(), 60 );
					wp_safe_redirect( admin_url( 'admin.php?page=ffbooking-settings&ffbooking_notice=error' ) );
					exit;
				}

				// Adresse merken, damit Absage-Links auf diese Seite fuehren.
				$settings                     = (array) get_option( 'ffbooking_settings', array() );
				$settings['booking_page_url'] = get_permalink( $page_id );
				update_option( 'ffbooking_settings', $settings );
				delete_transient( 'ffbooking_shortcode_found' );

				set_transient( 'ffbooking_admin_error', get_permalink( $page_id ), 60 );
				wp_safe_redirect( admin_url( 'admin.php?page=ffbooking-settings&ffbooking_notice=page_created' ) );
				exit;
			}

			if ( 'resend_confirmation' === $do ) {
				check_admin_referer( 'ffbooking_resend_confirmation' );
				$booking = FFBooking_Bookings::get( isset( $_GET['id'] ) ? absint( wp_unslash( $_GET['id'] ) ) : 0 );
				$event   = $booking ? FFBooking_Event_Types::get( $booking['event_type_id'] ) : null;

				if ( ! $booking || ! $event || 'confirmed' !== $booking['status'] ) {
					wp_safe_redirect( self::list_url( 'error' ) );
					exit;
				}

				// Die Mail erwartet die Antworten als Feld, nicht als JSON-Text aus der Datenbank.
				if ( is_string( $booking['answers'] ) ) {
					$booking['answers'] = (array) json_decode( $booking['answers'], true );
				}

				$gesendet = FFBooking_Mailer::send_confirmation( $booking, $event, FFBooking_History::ACTOR_OPERATOR );
				wp_safe_redirect( self::list_url( $gesendet ? 'resent' : 'resend_error' ) );
				exit;
			}

			if ( 'duplicate_event_type' === $do ) {
				check_admin_referer( 'ffbooking_duplicate_event_type' );
				$quelle = FFBooking_Event_Types::get( isset( $_GET['id'] ) ? absint( wp_unslash( $_GET['id'] ) ) : 0 );

				if ( ! $quelle ) {
					wp_safe_redirect( admin_url( 'admin.php?page=ffbooking-event-types&ffbooking_notice=error' ) );
					exit;
				}

				$daten = $quelle;
				unset( $daten['id'], $daten['created_at'] );
				/* translators: %s: title of the copied appointment type */
				$daten['title']  = sprintf( __( '%s (copy)', 'fines-finest-booking' ), $quelle['title'] );
				$daten['slug']   = '';
				$daten['active'] = 0; // Erst pruefen, dann freischalten.

				$neu = FFBooking_Event_Types::save( $daten );
				if ( is_wp_error( $neu ) ) {
					set_transient( 'ffbooking_admin_error', $neu->get_error_message(), 60 );
					wp_safe_redirect( admin_url( 'admin.php?page=ffbooking-event-types&ffbooking_notice=error' ) );
					exit;
				}

				// Auch die Wahl der Brevo-Vorlagen gehoert zur Kopie, sie steht nicht in der Tabelle der Termintypen.
				FFBooking_Brevo_Mails::copy_choices( (int) $quelle['id'], (int) $neu );

				wp_safe_redirect( admin_url( 'admin.php?page=ffbooking-event-types&edit=' . (int) $neu . '&ffbooking_notice=duplicated' ) );
				exit;
			}

			if ( 'test_mail' === $do ) {
				check_admin_referer( 'ffbooking_test_mail' );

				$an       = ffbooking_get_setting( 'notify_email', get_option( 'admin_email' ) );
				$gesendet = FFBooking_Mailer::send_test( $an );

				if ( $gesendet ) {
					update_option( 'ffbooking_mail_tested', time(), false );
				}
				wp_safe_redirect( admin_url( 'admin.php?page=ffbooking-settings&ffbooking_notice=' . self::test_mail_notice( $gesendet ) ) );
				exit;
			}

			if ( 'run_reminders' === $do ) {
				check_admin_referer( 'ffbooking_run_reminders' );
				FFBooking_Cron::send_reminders();
				FFBooking_Cron::reschedule_reminders();
				FFBooking_Cron::schedule();
				wp_safe_redirect( admin_url( 'admin.php?page=ffbooking-settings&ffbooking_notice=cron_ok' ) );
				exit;
			}

			if ( 'test_brevo' === $do ) {
				check_admin_referer( 'ffbooking_test_brevo' );
				$result = FFBooking_Brevo::test();
				if ( is_wp_error( $result ) ) {
					set_transient( 'ffbooking_admin_error', $result->get_error_message(), 60 );
					wp_safe_redirect( admin_url( 'admin.php?page=ffbooking-settings&ffbooking_notice=brevo_error' ) );
					exit;
				}

				// Fehlende Kontakt-Attribute gleich mit anlegen, damit Brevo keine Angaben stillschweigend verwirft.
				$felder = FFBooking_Brevo::ensure_attributes();
				if ( is_wp_error( $felder ) ) {
					set_transient( 'ffbooking_admin_error', implode( ', ', FFBooking_Brevo::OWN_ATTRIBUTES ) . ' (' . $felder->get_error_message() . ')', 60 );
					$notice = 'brevo_fields_error';
				} elseif ( $felder['failed'] ) {
					$teile = array();
					foreach ( $felder['failed'] as $name => $grund ) {
						$teile[] = $name . ' (' . $grund . ')';
					}
					set_transient( 'ffbooking_admin_error', implode( ', ', $teile ), 60 );
					$notice = 'brevo_fields_error';
				} elseif ( $felder['created'] ) {
					set_transient( 'ffbooking_admin_error', implode( ', ', $felder['created'] ), 60 );
					$notice = 'brevo_fields_created';
				} else {
					$notice = 'brevo_fields_ok';
				}
				wp_safe_redirect( admin_url( 'admin.php?page=ffbooking-settings&ffbooking_notice=' . $notice ) );
				exit;
			}

			// Aktionen aus Zusatzdateien, etwa der Knopf "Jetzt nach Updates suchen" der selbst gehosteten Fassung.
			do_action( 'ffbooking_admin_action', $do );
		}
	}

	/**
	 * Anfrage aus der Buchungsliste bestaetigen. Rechte und Nonce hat handle_actions() geprueft.
	 *
	 * Liegt inzwischen etwas im Google Kalender, fuehrt der Weg zurueck in den Reiter "Anfragen" mit
	 * "Trotzdem bestaetigen".
	 */
	protected static function confirm_request() {
		$id     = isset( $_POST['ffbooking_id'] ) ? absint( wp_unslash( $_POST['ffbooking_id'] ) ) : 0; // phpcs:ignore WordPress.Security.NonceVerification.Missing -- Nonce prueft handle_actions().
		$force  = ! empty( $_POST['ffbooking_force'] ); // phpcs:ignore WordPress.Security.NonceVerification.Missing -- Nonce prueft handle_actions().
		$result = FFBooking_Requests::confirm( $id, $force );

		if ( is_wp_error( $result ) ) {
			if ( 'ffbooking_google_conflict' === $result->get_error_code() ) {
				self::to_requests( 'request_conflict', array(), '&ffbooking_request_id=' . $id );
			}
			self::to_requests( 'request_error', array( 'message' => $result->get_error_message() ) );
		}

		$notice = 'request_confirmed';
		$notes  = array();
		if ( FFBooking_Google::is_connected() && empty( $result['google_event_id'] ) ) {
			$notice  = 'request_confirmed_nocal';
			$notes[] = __( 'Google Calendar did not accept the entry. Please check your calendar and add the appointment by hand if it is missing.', 'fines-finest-booking' );
		}
		if ( FFBooking_History::confirmation_failed( $id ) ) {
			$notice = 'request_confirmed_nomail';
		}
		self::to_requests( $notice, $notes ? array( 'notes' => $notes ) : array() );
	}

	/**
	 * Anfrage aus der Buchungsliste ablehnen. Rechte und Nonce hat handle_actions() geprueft.
	 */
	protected static function decline_request() {
		$id      = isset( $_POST['ffbooking_id'] ) ? absint( wp_unslash( $_POST['ffbooking_id'] ) ) : 0; // phpcs:ignore WordPress.Security.NonceVerification.Missing -- Nonce prueft handle_actions().
		$message = isset( $_POST['ffbooking_message'] ) ? sanitize_textarea_field( wp_unslash( $_POST['ffbooking_message'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Missing -- Nonce prueft handle_actions().
		$result  = FFBooking_Requests::decline( $id, $message );

		if ( is_wp_error( $result ) ) {
			self::to_requests( 'request_error', array( 'message' => $result->get_error_message() ) );
		}
		self::to_requests( $result['mail_sent'] ? 'request_declined' : 'request_declined_nomail' );
	}

	/**
	 * Gezeigter Reiter der Buchungsliste aus der Adresse, Unbekanntes wird "upcoming".
	 *
	 * @return string upcoming, requests, past oder cancelled.
	 */
	protected static function list_scope() {
		$scope = isset( $_GET['scope'] ) ? sanitize_key( wp_unslash( $_GET['scope'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- waehlt nur den Reiter.

		return in_array( $scope, array( 'requests', 'past', 'cancelled' ), true ) ? $scope : 'upcoming';
	}

	/**
	 * Adresse der Buchungsliste mit einer Meldung, im selben Reiter wie vorher.
	 *
	 * @param string $notice Schluessel der Meldung.
	 * @return string
	 */
	protected static function list_url( $notice ) {
		return admin_url( 'admin.php?page=ffbooking-bookings&scope=' . self::list_scope() . '&ffbooking_notice=' . $notice );
	}

	/**
	 * Zurueck in den Reiter "Anfragen" mit einer Meldung.
	 *
	 * @param string $notice Schluessel der Meldung.
	 * @param array  $detail message und notes, siehe notices().
	 * @param string $extra  Weitere Parameter der Adresse, mit & davor.
	 */
	protected static function to_requests( $notice, $detail = array(), $extra = '' ) {
		if ( $detail ) {
			set_transient( 'ffbooking_admin_error', $detail, 60 );
		}
		wp_safe_redirect( admin_url( 'admin.php?page=ffbooking-bookings&scope=requests&ffbooking_notice=' . $notice . $extra ) );
		exit;
	}

	/**
	 * Verarbeitet die Rueckkehr von Googles Anmeldeseite.
	 *
	 * Jeder Ausgang endet mit einer Meldung. Vorher liefen ein abgelaufener State
	 * und ein Abbruch bei Google stumm auf die Einstellungsseite zurueck.
	 */
	protected static function handle_google_return() {
		// phpcs:disable WordPress.Security.NonceVerification -- Der OAuth-State uebernimmt hier die Rolle des Nonce.
		if ( isset( $_GET['error'] ) ) {
			$grund = sanitize_text_field( wp_unslash( $_GET['error'] ) );
			self::google_return_error(
				sprintf(
					/* translators: %s: error code reported by Google */
					__( 'Google cancelled the sign-in (%s). Nothing was changed. Click "Connect with Google" again and allow access to the calendar.', 'fines-finest-booking' ),
					$grund
				)
			);
		}

		$state    = isset( $_GET['state'] ) ? sanitize_text_field( wp_unslash( $_GET['state'] ) ) : '';
		$expected = (string) get_transient( 'ffbooking_oauth_state' );

		if ( '' === $state || '' === $expected || ! hash_equals( $expected, $state ) ) {
			self::google_return_error( __( 'The Google sign-in has expired or did not come from this page. Click "Connect with Google" again.', 'fines-finest-booking' ) );
		}

		delete_transient( 'ffbooking_oauth_state' );
		$result = FFBooking_Google::exchange_code( sanitize_text_field( wp_unslash( $_GET['code'] ?? '' ) ) );
		// phpcs:enable

		if ( is_wp_error( $result ) ) {
			self::google_return_error( $result->get_error_message() );
		}

		wp_safe_redirect( admin_url( 'admin.php?page=ffbooking-settings&ffbooking_notice=google_ok' ) );
		exit;
	}

	/**
	 * Bricht die Google-Rueckkehr mit einer Meldung ab.
	 *
	 * @param string $message Meldung fuer den Hinweis.
	 */
	protected static function google_return_error( $message ) {
		set_transient( 'ffbooking_admin_error', $message, 60 );
		wp_safe_redirect( admin_url( 'admin.php?page=ffbooking-settings&ffbooking_notice=google_error' ) );
		exit;
	}

	/**
	 * Einstellungen speichern.
	 */
	protected static function save_settings() {
		$input = isset( $_POST['ffb'] ) ? wp_unslash( $_POST['ffb'] ) : array(); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput, WordPress.Security.NonceVerification.Missing -- Nonce prueft handle_actions(), die Werte werden unten einzeln bereinigt.

		// Geschaeftszeiten kommen als Von-Bis-Auswahl und werden hier zur gespeicherten Textform.
		foreach ( array_keys( self::weekdays() ) as $ffbooking_tag ) {
			$ffbooking_fenster                  = self::windows_from_selects( $input, 'hours_' . $ffbooking_tag );
			$input[ 'hours_' . $ffbooking_tag ] = self::windows_to_string( $ffbooking_fenster );
		}

		// Vorlaufzeit: Zahl mal Einheit.
		if ( isset( $input['global_min_notice'] ) ) {
			$ffbooking_einheit                = max( 1, (int) ( $input['global_min_notice_unit'] ?? 1 ) );
			$input['global_min_notice'] = max( 0, (int) $input['global_min_notice'] ) * $ffbooking_einheit;
		}

		$current  = get_option( 'ffbooking_settings', array() );
		$defaults = ffbooking_default_settings();
		$clean    = is_array( $current ) ? $current : array();

		foreach ( $defaults as $key => $default ) {
			if ( ! isset( $input[ $key ] ) ) {
				if ( in_array( $key, array( 'load_css', 'delete_on_uninstall', 'hours_enforce', 'utm_tracking', 'logo_widget', 'show_end_time' ), true ) ) {
					$clean[ $key ] = 0;
				}
				if ( 'google_busy_calendars' === $key && isset( $input['google_busy_calendars_vorhanden'] ) ) {
					$clean[ $key ] = '';
				}
				continue;
			}

			$value = $input[ $key ];

			if ( in_array( $key, array( 'load_css', 'delete_on_uninstall', 'hours_enforce', 'utm_tracking', 'logo_widget', 'show_end_time' ), true ) ) {
				$clean[ $key ] = $value ? 1 : 0;
			} elseif ( in_array( $key, array( 'retention_days', 'rate_limit', 'brevo_list_id', 'global_min_notice' ), true ) ) {
				$clean[ $key ] = (int) $value;
			} elseif ( 'logo_id' === $key ) {
				// Nur ein Bild aus der Mediathek, keine beliebige ID.
				$value         = absint( $value );
				$clean[ $key ] = ( $value && function_exists( 'wp_attachment_is_image' ) && wp_attachment_is_image( $value ) ) ? $value : 0;
			} elseif ( 'google_busy_calendars' === $key ) {
				$ids           = is_array( $value ) ? $value : preg_split( '/[\s,;]+/', (string) $value );
				$ids           = array_filter( array_map( 'sanitize_text_field', (array) $ids ) );
				$clean[ $key ] = implode( ', ', array_unique( $ids ) );
			} elseif ( in_array( $key, array( 'notify_email', 'public_email', 'from_email', 'tech_email', 'notify_from_email' ), true ) ) {
				$clean[ $key ] = sanitize_email( $value );
			} elseif ( 'mail_footer' === $key ) {
				// Fett, Kursiv und Link wie in den Mailtexten, Zeilenumbrueche bleiben.
				$clean[ $key ] = FFBooking_Mail_Texts::sanitize_text( $value );
			} elseif ( 'mail_font' === $key ) {
				$clean[ $key ] = array_key_exists( (string) $value, FFBooking_Mailer::fonts() ) ? (string) $value : 'helvetica';
			} elseif ( 'mail_corners' === $key ) {
				$clean[ $key ] = 'square' === $value ? 'square' : 'round';
			} elseif ( 'mail_logo_position' === $key ) {
				$clean[ $key ] = FFBooking_Mailer::clean_logo_position( $value );
			} elseif ( in_array( $key, array( 'privacy_url', 'booking_page_url' ), true ) ) {
				$clean[ $key ] = esc_url_raw( $value );
			} elseif ( 0 === strpos( $key, 'color_' ) ) {
				$clean[ $key ] = FFBooking_Css::color( $value, $defaults[ $key ] );
			} elseif ( in_array( $key, array( 'font_display', 'font_body' ), true ) ) {
				$clean[ $key ] = FFBooking_Css::font( $value );
			} elseif ( array_key_exists( $key, FFBooking_Secrets::setting_keys() ) ) {
				$clean[ $key ] = self::secret_from_input( $key, $value, $input, $clean );
			} elseif ( 'google_client_id' === $key ) {
				// Beim Kopieren aus der Cloud-Konsole kommen oft Leerzeichen oder ein Zeilenumbruch mit.
				$clean[ $key ] = FFBooking_Google_Check::clean( sanitize_text_field( $value ) );
			} else {
				$clean[ $key ] = sanitize_text_field( $value );
			}
		}

		update_option( 'ffbooking_settings', $clean, false );

		// Texte der Mails, nur wenn der Reiter E-Mails mitgeschickt wurde.
		if ( isset( $_POST['ffb_mail'] ) && is_array( $_POST['ffb_mail'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Missing -- Nonce prueft handle_actions().
			FFBooking_Mails_Admin::save_global( wp_unslash( $_POST['ffb_mail'] ) ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput, WordPress.Security.NonceVerification.Missing -- save_global() saeubert ueber FFBooking_Mail_Texts::sanitize().
		}

		wp_safe_redirect( admin_url( 'admin.php?page=ffbooking-settings&ffbooking_notice=saved' ) );
		exit;
	}

	/**
	 * Neuer gespeicherter Wert eines geheimen Feldes.
	 *
	 * Das Feld kommt immer leer auf die Seite. Leer heisst darum "bleibt", ein Haken loescht,
	 * ein neuer Wert ersetzt und wird verschluesselt. Steht der Wert in wp-config.php, aendert
	 * das Formular nichts.
	 *
	 * @param string $key     Einstellung.
	 * @param mixed  $value   Eingabe.
	 * @param array  $input   Alle Eingaben.
	 * @param array  $current Bisher gespeicherte Einstellungen.
	 * @return string
	 */
	protected static function secret_from_input( $key, $value, $input, $current ) {
		$bisher = isset( $current[ $key ] ) ? (string) $current[ $key ] : '';

		if ( FFBooking_Secrets::from_config( $key ) ) {
			return $bisher;
		}
		if ( ! empty( $input[ $key . '_delete' ] ) ) {
			if ( 'brevo_api_key' === $key && '' !== $bisher ) {
				// Solange der Schluessel noch gilt: bei Brevo eingeplante Erinnerungen loeschen.
				FFBooking_Brevo_Mails::release_scheduled();
			}
			FFBooking_Secrets::clear_problem( $key );
			return '';
		}

		$wert = sanitize_text_field( is_string( $value ) ? $value : '' );
		if ( 'google_client_secret' === $key ) {
			// Beim Kopieren aus der Cloud-Konsole kommen oft Leerzeichen oder ein Zeilenumbruch mit.
			$wert = FFBooking_Google_Check::clean( $wert );
		} else {
			$wert = trim( $wert );
		}
		if ( '' === $wert ) {
			return $bisher;
		}

		if ( 'brevo_api_key' === $key && '' !== $bisher && FFBooking_Secrets::setting( $key ) !== $wert ) {
			// Anderer Schluessel, womoeglich ein anderes Konto: Eingeplantes mit dem alten Schluessel loeschen.
			FFBooking_Brevo_Mails::release_scheduled();
		}

		FFBooking_Secrets::clear_problem( $key );

		return FFBooking_Secrets::encrypt( $wert );
	}

	/**
	 * Geheimes Feld: kommt nie mit dem gespeicherten Wert auf die Seite.
	 *
	 * @param string $id  HTML-ID.
	 * @param string $key Einstellung.
	 */
	protected static function render_secret_field( $id, $key ) {
		$map = FFBooking_Secrets::setting_keys();

		if ( FFBooking_Secrets::from_config( $key ) ) {
			?>
			<input id="<?php echo esc_attr( $id ); ?>" type="password" class="large-text" value="" disabled>
			<p class="description">
			<?php
			echo wp_kses(
				sprintf(
					/* translators: %s: name of the PHP constant in code formatting */
					__( 'Set in wp-config.php as %s. Change it there.', 'fines-finest-booking' ),
					'<code>' . esc_html( $map[ $key ] ) . '</code>'
				),
				array( 'code' => array() )
			);
			?>
			</p>
			<?php
			return;
		}

		$gespeichert = FFBooking_Secrets::has( $key );
		$ende        = $gespeichert ? FFBooking_Secrets::hint( $key ) : '';
		?>
		<input id="<?php echo esc_attr( $id ); ?>" name="ffb[<?php echo esc_attr( $key ); ?>]" type="password" class="large-text" autocomplete="new-password" value="" placeholder="<?php echo esc_attr( $gespeichert ? __( 'Saved. Leave empty to keep it.', 'fines-finest-booking' ) : '' ); ?>">
		<?php if ( $gespeichert ) : ?>
			<p class="description">
				<?php
				if ( '' !== $ende ) {
					/* translators: %s: last four characters of the stored value */
					echo esc_html( sprintf( __( 'Saved, ends in …%s. The plugin never shows the full value again. To replace it, enter the new one.', 'fines-finest-booking' ), $ende ) );
				} else {
					esc_html_e( 'Saved. The plugin never shows the full value again. To replace it, enter the new one.', 'fines-finest-booking' );
				}
				?>
			</p>
			<p><label><input type="checkbox" name="ffb[<?php echo esc_attr( $key ); ?>_delete]" value="1"> <?php esc_html_e( 'Delete the saved value', 'fines-finest-booking' ); ?></label></p>
		<?php endif; ?>
		<?php
	}

	/**
	 * Reiter "Ganztaegige Eintraege" speichern: Grundeinstellung und umgestellte Zeilen.
	 *
	 * Als Entscheidung zaehlt nur, was auf der Seite umgeklickt wurde. Die uebrigen Zeilen kommen
	 * mit dem Wert zurueck, den die Seite gezeigt hat, und folgen weiter der Grundeinstellung.
	 */
	protected static function save_allday() {
		// phpcs:disable WordPress.Security.NonceVerification.Missing -- Nonce prueft handle_actions().
		$serie  = ! empty( $_POST['ffb_allday_recurring'] );
		$einmal = ! empty( $_POST['ffb_allday_single'] );
		$posted = isset( $_POST['ffb_allday'] ) && is_array( $_POST['ffb_allday'] ) ? wp_unslash( $_POST['ffb_allday'] ) : array(); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput -- Werte prueft merge_choices() gegen block und free, Schluessel gegen die geladene Liste.
		$shown  = isset( $_POST['ffb_allday_shown'] ) && is_array( $_POST['ffb_allday_shown'] ) ? wp_unslash( $_POST['ffb_allday_shown'] ) : array(); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput -- Nur Vergleich mit $posted.
		$reset   = isset( $_POST['ffb_allday_reset'] ) && is_array( $_POST['ffb_allday_reset'] ) ? array_keys( array_filter( wp_unslash( $_POST['ffb_allday_reset'] ) ) ) : array(); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput -- Nur die Schluessel recurring und single zaehlen, reset_choices() prueft sie.
		$zurueck = array();
		foreach ( array( 'ffb_s', 'ffb_f', 'ffb_n', 'ffb_p' ) as $feld ) {
			if ( isset( $_POST[ $feld ] ) && '' !== $_POST[ $feld ] ) {
				$zurueck[ $feld ] = sanitize_text_field( wp_unslash( $_POST[ $feld ] ) );
			}
		}
		// phpcs:enable

		FFBooking_Allday::save_input( $serie, $einmal, $posted, $shown, $reset );

		$url = add_query_arg( array_merge( array( 'page' => 'ffbooking-settings', 'ffbooking_notice' => 'saved' ), $zurueck ), admin_url( 'admin.php' ) );
		wp_safe_redirect( $url . '#ffb-tab-allday' );
		exit;
	}
	/**
	 * Termintyp speichern.
	 */
	protected static function save_event_type() {
		$input = isset( $_POST['ffb'] ) ? wp_unslash( $_POST['ffb'] ) : array(); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput, WordPress.Security.NonceVerification.Missing -- Nonce prueft handle_actions(), die Werte werden unten einzeln bereinigt.
		$id    = isset( $_POST['ffbooking_id'] ) ? (int) $_POST['ffbooking_id'] : 0; // phpcs:ignore WordPress.Security.NonceVerification.Missing -- Nonce prueft handle_actions().

		$before = $id > 0 ? FFBooking_Event_Types::get( $id ) : null;
		$result = FFBooking_Event_Types::save( self::event_data_from_input( (array) $input ), $id );

		if ( is_wp_error( $result ) ) {
			set_transient( 'ffbooking_admin_error', $result->get_error_message(), 60 );
			wp_safe_redirect( admin_url( 'admin.php?page=ffbooking-event-types&ffbooking_notice=error' ) );
			exit;
		}

		$notice = 'saved';
		$detail = array();
		$after  = FFBooking_Event_Types::get( (int) $result );
		$taken  = FFBooking_Event_Types::taken_alias();

		// Kurzname geaendert: Der alte Shortcode laeuft weiter, die Seiten sollten trotzdem umgestellt werden.
		// Gesucht wird nach dem bisherigen und allen frueheren Kurznamen (Kette a, b, c).
		if ( $before && $after && (string) $before['slug'] !== (string) $after['slug'] ) {
			$old = array_merge( array( (string) $before['slug'] ), FFBooking_Event_Types::aliases_for( (int) $result ) );
			$old = array_values( array_diff( array_unique( $old ), array( (string) $after['slug'] ) ) );

			$detail['pages']     = FFBooking_Event_Types::pages_using_slugs( $old, 10 );
			$detail['shortcode'] = (string) $after['slug'];
			$notice              = $detail['pages'] ? 'saved_slug_pages' : 'saved_slug';
		}

		// Der neue Kurzname war frueher der eines anderen Termintyps: Dessen alte Shortcodes zeigen jetzt diesen.
		if ( $taken && $after ) {
			$other = FFBooking_Event_Types::get( (int) $taken['from'] );
			if ( $other ) {
				$notice            = 'saved_slug_taken';
				$detail['message'] = self::taken_alias_text( $taken['slug'], (string) $other['title'] );
			}
		}

		if ( isset( $input['mail_section'] ) ) {
			FFBooking_Mails_Admin::after_event_saved( (int) $result );
			// Angepasste Erinnerungszeit nicht still schlucken: Der Satz steht hinter "Gespeichert."
			$note = FFBooking_Mails_Admin::reminder_note( (array) $input );
			if ( '' !== $note ) {
				$detail['notes'] = array( $note );
			}
		}

		if ( $detail ) {
			set_transient( 'ffbooking_admin_error', $detail, 60 );
		}

		wp_safe_redirect( admin_url( 'admin.php?page=ffbooking-event-types&edit=' . (int) $result . '&ffbooking_notice=' . $notice ) );
		exit;
	}

	/**
	 * Hinweis, wenn der gespeicherte Termintyp den frueheren Kurznamen eines anderen uebernommen hat.
	 *
	 * @param string $slug  Uebernommener Kurzname.
	 * @param string $other Titel des anderen Termintyps.
	 * @return string
	 */
	public static function taken_alias_text( $slug, $other ) {
		return sprintf(
			/* translators: 1: short name used in the shortcode, 2: title of the other appointment type */
			__( 'Saved. Pages with the shortcode "%1$s" now show this appointment type. Before, they showed "%2$s".', 'fines-finest-booking' ),
			$slug,
			$other
		);
	}

	/**
	 * HTML hinter einem Hinweis aus strukturierten Angaben: Seiten mit Link zum Bearbeiten, neuer Shortcode, weitere Saetze.
	 *
	 * Alle Teile sind schon maskiert. Die Ausgabe laeuft trotzdem durch wp_kses() mit a und code.
	 *
	 * @param array $detail Angaben mit den Schluesseln pages, shortcode und notes, alle optional.
	 * @return string
	 */
	public static function notice_detail_html( array $detail ) {
		$html = '';

		if ( ! empty( $detail['pages'] ) && is_array( $detail['pages'] ) ) {
			$links = array();
			foreach ( $detail['pages'] as $page ) {
				$title = isset( $page['title'] ) ? (string) $page['title'] : '';
				$url   = ! empty( $page['id'] ) ? (string) get_edit_post_link( (int) $page['id'], 'raw' ) : '';
				$links[] = '' !== $url ? '<a href="' . esc_url( $url ) . '">' . esc_html( $title ) . '</a>' : esc_html( $title );
			}
			$html .= ' ' . esc_html__( 'Pages that still use an old short name:', 'fines-finest-booking' ) . ' ' . implode( ', ', $links ) . '.';
		}

		if ( isset( $detail['shortcode'] ) && '' !== (string) $detail['shortcode'] ) {
			$html .= ' ' . sprintf(
				/* translators: %s: the new shortcode */
				esc_html__( 'New shortcode: %s', 'fines-finest-booking' ),
				'<code>[ffbooking event="' . esc_html( (string) $detail['shortcode'] ) . '"]</code>'
			);
		}

		if ( ! empty( $detail['notes'] ) && is_array( $detail['notes'] ) ) {
			foreach ( $detail['notes'] as $note ) {
				$html .= ' ' . esc_html( (string) $note );
			}
		}

		return wp_kses(
			$html,
			array(
				'a'    => array( 'href' => array() ),
				'code' => array(),
			)
		);
	}

	/**
	 * Macht aus den Feldern des Termintyp-Formulars die Daten fuer FFBooking_Event_Types::save().
	 *
	 * Speichern und Vorschau nutzen dieselbe Umwandlung. So zeigt die Vorschau genau das,
	 * was nach dem Speichern gilt.
	 *
	 * @param array $input Rohes Formular-Array, bereits ohne Schraegstriche.
	 * @return array
	 */
	public static function event_data_from_input( $input ) {
		$availability = array();
		foreach ( array_keys( self::weekdays() ) as $day ) {
			$availability[ (string) $day ] = self::windows_from_selects( $input, 'day_' . $day );
		}

		// Vorlaufzeit: Zahl mal Einheit.
		if ( isset( $input['min_notice'] ) ) {
			$einheit             = max( 1, (int) ( $input['min_notice_unit'] ?? 1 ) );
			$input['min_notice'] = max( 0, (int) $input['min_notice'] ) * $einheit;
		}

		$questions = self::parse_questions( isset( $input['questions'] ) ? (string) $input['questions'] : '' );

		$data = array(
			'title'            => $input['title'] ?? '',
			'slug'             => $input['slug'] ?? '',
			'description'      => $input['description'] ?? '',
			'duration'         => $input['duration'] ?? 30,
			'slot_step'        => $input['slot_step'] ?? 30,
			'buffer_before'    => $input['buffer_before'] ?? 0,
			'buffer_after'     => $input['buffer_after'] ?? 0,
			'min_notice'       => $input['min_notice'] ?? 720,
			'max_days'         => $input['max_days'] ?? 45,
			'daily_limit'      => $input['daily_limit'] ?? 0,
			'location'         => $input['location'] ?? 'meet',
			'location_note'    => $input['location_note'] ?? '',
			'calendar_title'   => $input['calendar_title'] ?? '',
			'calendar_buffers' => ! empty( $input['calendar_buffers'] ),
			'availability'     => $availability,
			'blackouts'        => $input['blackouts'] ?? '',
			'questions'        => $questions,
			'active'           => ! empty( $input['active'] ),
			'sort_order'       => $input['sort_order'] ?? 0,
		);

		// Anfrage (BP-86). Die Markierung unterscheidet "Kaestchen leer" von "Formular ohne dieses Feld".
		if ( isset( $input['approval_section'] ) ) {
			$data['requires_approval'] = ! empty( $input['requires_approval'] );
			$data['hold_hours']        = $input['hold_hours'] ?? 0;
		}

		// Abschnitt E-Mails im Termintyp: Texte, Sprache, Erinnerung, Verschieben.
		if ( isset( $input['mail_section'] ) ) {
			$data = array_merge( $data, FFBooking_Mails_Admin::event_data_from_input( $input ) );
		}

		return $data;
	}

	/**
	 * Vorschau der freien Zeiten aus dem noch nicht gespeicherten Formular (admin-ajax).
	 *
	 * Rechnet mit denselben Regeln wie die Buchungsseite: Geschaeftszeiten, Vorlauf, Puffer,
	 * Sperrtage, belegte Zeiten aus Google und bestehende Buchungen. Speichert nichts.
	 */
	public static function ajax_preview_slots() {
		check_ajax_referer( 'ffbooking_preview', 'nonce' );
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( array( 'message' => __( 'You are not allowed to do this.', 'fines-finest-booking' ) ), 403 );
		}
		if ( ! FFBooking_Install::ready() ) {
			wp_send_json_error( array( 'message' => __( 'The database tables of the plugin are missing.', 'fines-finest-booking' ) ), 500 );
		}

		$input = isset( $_POST['ffb'] ) ? wp_unslash( $_POST['ffb'] ) : array(); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput -- Die Werte bereinigen event_data_from_input() und preview_event().
		$id    = isset( $_POST['ffbooking_id'] ) ? (int) $_POST['ffbooking_id'] : 0;

		$event = self::preview_event( self::event_data_from_input( (array) $input ), $id );
		$days  = 14;
		$data  = FFBooking_Availability::get_slots( $event, '', $days );

		if ( is_wp_error( $data ) ) {
			wp_send_json_error( array( 'message' => __( 'The busy times from Google Calendar could not be loaded, so no preview is possible right now. The reason is in the error log in the settings.', 'fines-finest-booking' ) ), 503 );
		}

		$out = array();
		foreach ( $data['days'] as $day ) {
			$date   = new DateTimeImmutable( $day['date'] . ' 12:00:00', ffbooking_timezone() );
			$labels = array();
			foreach ( $day['slots'] as $slot ) {
				$labels[] = $slot['label'];
			}
			$out[] = array(
				/* translators: date format for the slot preview, see https://www.php.net/manual/datetime.format.php */
				'label' => wp_date( __( 'D, M j', 'fines-finest-booking' ), $date->getTimestamp() ),
				'slots' => $labels,
			);
		}

		$notes = array();
		if ( ! FFBooking_Google::is_connected() ) {
			$notes[] = __( 'Google Calendar is not connected. Busy times from your calendar are not taken into account.', 'fines-finest-booking' );
		}
		if ( empty( $event['active'] ) ) {
			$notes[] = __( 'This appointment type is not bookable at the moment. On the booking page nobody sees these times yet.', 'fines-finest-booking' );
		}

		wp_send_json_success(
			array(
				'days'  => $out,
				'empty' => empty( $out ) ? self::preview_empty_reason( $event ) : '',
				'notes' => $notes,
			)
		);
	}

	/**
	 * Baut aus den Formulardaten einen Termintyp, wie ihn FFBooking_Event_Types::get() liefern wuerde.
	 *
	 * @param array $data Ergebnis von event_data_from_input().
	 * @param int   $id   ID des Termintyps, 0 fuer neu.
	 * @return array
	 */
	public static function preview_event( $data, $id ) {
		// Gleiche Untergrenzen wie FFBooking_Event_Types::save().
		$zahl = static function ( $value, $min ) {
			return max( $min, (int) $value );
		};

		return array(
			'id'            => (int) $id,
			'slug'          => '',
			'title'         => sanitize_text_field( (string) $data['title'] ),
			'duration'      => $zahl( $data['duration'], 5 ),
			'slot_step'     => $zahl( $data['slot_step'], 5 ),
			'buffer_before' => $zahl( $data['buffer_before'], 0 ),
			'buffer_after'  => $zahl( $data['buffer_after'], 0 ),
			'min_notice'    => $zahl( $data['min_notice'], 0 ),
			'max_days'      => $zahl( $data['max_days'], 1 ),
			'daily_limit'   => $zahl( $data['daily_limit'], 0 ),
			'availability'  => FFBooking_Event_Types::normalize_availability( $data['availability'] ),
			'blackouts'     => FFBooking_Event_Types::clean_blackouts( $data['blackouts'] ),
			'active'        => empty( $data['active'] ) ? 0 : 1,
		);
	}

	/**
	 * Nennt den wahrscheinlichsten Grund, warum die Vorschau keine Zeiten zeigt.
	 *
	 * @param array $event Termintyp aus preview_event().
	 * @return string
	 */
	public static function preview_empty_reason( $event ) {
		$has_windows = false;
		foreach ( $event['availability'] as $windows ) {
			if ( ! empty( $windows ) ) {
				$has_windows = true;
				break;
			}
		}
		if ( ! $has_windows ) {
			return __( 'No free times in the next 14 days: no time windows are set for any weekday.', 'fines-finest-booking' );
		}

		$global = FFBooking_Availability::global_limits();
		if ( $global['enforce'] ) {
			$overlap = false;
			foreach ( $event['availability'] as $day => $windows ) {
				$hours = isset( $global['hours'][ $day ] ) ? $global['hours'][ $day ] : array();
				if ( FFBooking_Availability::intersect_windows( $windows, $hours ) ) {
					$overlap = true;
					break;
				}
			}
			if ( ! $overlap ) {
				return __( 'No free times in the next 14 days: the time windows lie completely outside the business hours from the settings.', 'fines-finest-booking' );
			}
		}

		return __( 'No free times in the next 14 days. Check the minimum notice, the blocked days and your Google Calendar.', 'fines-finest-booking' );
	}

	/**
	 * Geschaeftszeiten aus den Einstellungen fuer den Knopf "Geschaeftszeiten uebernehmen".
	 *
	 * @return array Wochentag 1 bis 7 => Liste von [von, bis]. Leer, wenn keine eingetragen sind.
	 */
	public static function business_hours() {
		$hours = array();
		$any   = false;
		for ( $day = 1; $day <= 7; $day++ ) {
			$hours[ (string) $day ] = array_slice( self::parse_windows( ffbooking_get_setting( 'hours_' . $day, '' ) ), 0, 2 );
			if ( $hours[ (string) $day ] ) {
				$any = true;
			}
		}

		return $any ? $hours : array();
	}

	/**
	 * Adresse, unter der Fine den Buchungskalender eines Termintyps so sieht wie Kund*innen.
	 *
	 * Ist eine Buchungsseite eingetragen, zeigt sie die Vorschau im Design der Website.
	 * Sonst liefert das Plugin eine schlanke eigene Seite.
	 *
	 * @param int $id ID des Termintyps.
	 * @return string
	 */
	public static function preview_url( $id ) {
		$base = (string) ffbooking_get_setting( 'booking_page_url' );
		if ( '' === $base ) {
			$base = home_url( '/' );
		}

		return add_query_arg( 'ffbooking_preview', (int) $id, $base );
	}

	/**
	 * Auswahlfeld fuer Minuten im 5-Minuten-Takt, 0 bis 120.
	 *
	 * Ein gespeicherter Wert ausserhalb des Rasters bleibt als eigene Option
	 * erhalten, damit Speichern ihn nicht stillschweigend aendert.
	 *
	 * @param string $name  Feldname.
	 * @param int    $value Aktueller Wert in Minuten.
	 */
	public static function render_minutes_select( $name, $value ) {
		$value  = max( 0, (int) $value );
		$werte  = range( 0, 120, 5 );
		if ( ! in_array( $value, $werte, true ) ) {
			$werte[] = $value;
			sort( $werte );
		}

		echo '<select name="' . esc_attr( $name ) . '">';
		foreach ( $werte as $minuten ) {
			echo '<option value="' . (int) $minuten . '"' . selected( $value, (int) $minuten, false ) . '>' . (int) $minuten . ' ' . esc_html__( 'min', 'fines-finest-booking' ) . '</option>';
		}
		echo '</select>';
	}

	/**
	 * Uhrzeiten fuer die Auswahlfelder, in Viertelstundenschritten.
	 *
	 * @return array
	 */
	public static function time_options() {
		$zeiten = array();
		for ( $minute = 0; $minute < 24 * 60; $minute += 15 ) {
			$zeiten[] = sprintf( '%02d:%02d', intdiv( $minute, 60 ), $minute % 60 );
		}

		return $zeiten;
	}

	/**
	 * Zwei Paare Von-Bis-Felder fuer einen Wochentag.
	 *
	 * @param string $prefix  Feldname-Praefix, etwa "hours_1" oder "day_1".
	 * @param array  $windows Bestehende Fenster.
	 */
	public static function render_day_selects( $prefix, $windows ) {
		$zeiten  = self::time_options();
		$windows = array_values( (array) $windows );

		for ( $i = 0; $i < 2; $i++ ) {
			$von = isset( $windows[ $i ][0] ) ? $windows[ $i ][0] : '';
			$bis = isset( $windows[ $i ][1] ) ? $windows[ $i ][1] : '';
			?>
			<span style="display:inline-block;margin-right:1.2em;white-space:nowrap;">
				<select name="ffb[<?php echo esc_attr( $prefix . '_von_' . $i ); ?>]">
					<option value="">&mdash;</option>
					<?php foreach ( $zeiten as $z ) : ?>
						<option value="<?php echo esc_attr( $z ); ?>" <?php selected( $von, $z ); ?>><?php echo esc_html( $z ); ?></option>
					<?php endforeach; ?>
				</select>
				<?php echo esc_html_x( 'to', 'between two times of day, e.g. 09:00 to 12:00', 'fines-finest-booking' ); ?>
				<select name="ffb[<?php echo esc_attr( $prefix . '_bis_' . $i ); ?>]">
					<option value="">&mdash;</option>
					<?php foreach ( $zeiten as $z ) : ?>
						<option value="<?php echo esc_attr( $z ); ?>" <?php selected( $bis, $z ); ?>><?php echo esc_html( $z ); ?></option>
					<?php endforeach; ?>
				</select>
			</span>
			<?php
		}

		if ( count( $windows ) > 2 ) {
			echo '<span style="color:#996800;">' . esc_html__( 'This day had more than two time windows. On the next save only the first two are kept.', 'fines-finest-booking' ) . '</span>';
		}
	}

	/**
	 * Baut aus den Von-Bis-Feldern eines Tages die Fenster.
	 *
	 * Unvollstaendige oder verdrehte Paare werden verworfen. Dadurch kann kein
	 * Tippfehler mehr dazu fuehren, dass versehentlich rund um die Uhr buchbar ist.
	 *
	 * @param array  $input  Rohes Formular-Array.
	 * @param string $prefix Feldname-Praefix.
	 * @return array
	 */
	public static function windows_from_selects( $input, $prefix ) {
		$out = array();

		for ( $i = 0; $i < 2; $i++ ) {
			$von = FFBooking_Event_Types::clean_time( $input[ $prefix . '_von_' . $i ] ?? '' );
			$bis = FFBooking_Event_Types::clean_time( $input[ $prefix . '_bis_' . $i ] ?? '' );

			if ( '' === $von || '' === $bis || $von >= $bis ) {
				continue;
			}

			$out[] = array( $von, $bis );
		}

		usort(
			$out,
			static function ( $a, $b ) {
				return strcmp( $a[0], $b[0] );
			}
		);

		return $out;
	}

	/**
	 * Zerlegt Minuten in Wert und Einheit fuer die Anzeige.
	 *
	 * @param int $minuten Minuten.
	 * @return array wert, einheit
	 */
	public static function split_duration( $minuten ) {
		$minuten = max( 0, (int) $minuten );

		if ( $minuten > 0 && 0 === $minuten % 1440 ) {
			return array( $minuten / 1440, 1440 );
		}
		if ( $minuten > 0 && 0 === $minuten % 60 ) {
			return array( $minuten / 60, 60 );
		}

		return array( $minuten, 1 );
	}

	/**
	 * Auswahlfeld fuer die Einheit einer Dauer.
	 *
	 * @param string $name    Feldname.
	 * @param int    $einheit Aktuelle Einheit in Minuten.
	 */
	public static function render_unit_select( $name, $einheit ) {
		$einheiten = array(
			1    => __( 'minutes', 'fines-finest-booking' ),
			60   => __( 'hours', 'fines-finest-booking' ),
			1440 => __( 'days', 'fines-finest-booking' ),
		);
		?>
		<select name="ffb[<?php echo esc_attr( $name ); ?>]">
			<?php foreach ( $einheiten as $wert => $label ) : ?>
				<option value="<?php echo (int) $wert; ?>" <?php selected( (int) $einheit, (int) $wert ); ?>><?php echo esc_html( $label ); ?></option>
			<?php endforeach; ?>
		</select>
		<?php
	}

	/**
	 * Wandelt "09:00-12:00, 14:00-17:00" in Fenster.
	 *
	 * @param string $raw Eingabe.
	 * @return array
	 */
	public static function parse_windows( $raw ) {
		$out = array();

		foreach ( preg_split( '/[,;]+/', (string) $raw ) as $chunk ) {
			$chunk = trim( $chunk );
			if ( '' === $chunk ) {
				continue;
			}
			$parts = preg_split( '/\s*(?:-|–|bis|to)\s*/u', $chunk );
			if ( count( $parts ) < 2 ) {
				continue;
			}
			$start = FFBooking_Event_Types::clean_time( $parts[0] );
			$end   = FFBooking_Event_Types::clean_time( $parts[1] );
			if ( '' === $start || '' === $end ) {
				continue;
			}
			$out[] = array( $start, $end );
		}

		return $out;
	}

	/**
	 * Wandelt Fenster zurueck in eine Textzeile.
	 *
	 * @param array $windows Fenster.
	 * @return string
	 */
	public static function windows_to_string( $windows ) {
		$parts = array();
		foreach ( (array) $windows as $window ) {
			$parts[] = $window[0] . '-' . $window[1];
		}

		return implode( ', ', $parts );
	}

	/**
	 * Wort, das im Fragen-Feld eine Pflichtfrage markiert.
	 *
	 * @return string
	 */
	protected static function required_marker() {
		return _x( 'required', 'marker word in the questions field, lowercase', 'fines-finest-booking' );
	}

	/**
	 * Wandelt Fragen-Zeilen in Struktur.
	 *
	 * @param string $raw Eingabe.
	 * @return array
	 */
	public static function parse_questions( $raw ) {
		$out     = array();
		$index   = 0;
		$markers = array_unique( array( 'required', 'yes', '1', 'pflicht', 'ja', strtolower( self::required_marker() ) ) );

		foreach ( preg_split( '/\r\n|\r|\n/', (string) $raw ) as $line ) {
			$line = trim( $line );
			if ( '' === $line ) {
				continue;
			}
			$index++;
			$parts = array_map( 'trim', explode( '|', $line ) );

			$out[] = array(
				'key'      => 'frage_' . $index,
				'label'    => $parts[0],
				'type'     => isset( $parts[1] ) && $parts[1] ? $parts[1] : 'text',
				'required' => isset( $parts[2] ) && in_array( strtolower( $parts[2] ), $markers, true ) ? 1 : 0,
			);
		}

		return $out;
	}

	/**
	 * Wandelt Fragen zurueck in Text.
	 *
	 * @param array $questions Fragen.
	 * @return string
	 */
	public static function questions_to_string( $questions ) {
		$lines = array();
		foreach ( (array) $questions as $question ) {
			$lines[] = $question['label'] . ' | ' . $question['type'] . ( $question['required'] ? ' | ' . self::required_marker() : '' );
		}

		return implode( "\n", $lines );
	}

	/**
	 * Hinweis direkt nach der Aktivierung.
	 */
	public static function activation_notice() {
		if ( ! current_user_can( 'manage_options' ) || ! get_transient( 'ffbooking_just_activated' ) ) {
			return;
		}
		delete_transient( 'ffbooking_just_activated' );
		?>
		<div class="notice notice-info">
			<p>
				<strong><?php esc_html_e( 'Fines Finest Booking is active.', 'fines-finest-booking' ); ?></strong>
				<?php esc_html_e( 'Next step: connect your Google Calendar and work through the setup status.', 'fines-finest-booking' ); ?>
				<a href="<?php echo esc_url( admin_url( 'admin.php?page=ffbooking-settings' ) ); ?>"><?php esc_html_e( 'Set up now', 'fines-finest-booking' ); ?></a>
			</p>
		</div>
		<?php
	}

	/**
	 * Aufklappbarer Hilfetext hinter einer Beschriftung.
	 *
	 * Bewusst zum Anklicken statt beim Darueberfahren: Hover gibt es auf
	 * Touchgeraeten nicht und Screenreader kommen damit schlecht zurecht.
	 *
	 * @param string $text  Hilfetext, einfaches HTML erlaubt.
	 * @param string $titel Kurzer Titel fuer die Schaltflaeche.
	 */
	public static function hint( $text, $titel = '' ) {
		static $nr = 0;
		$nr++;
		$id = 'ffb-hint-' . $nr;
		if ( '' === $titel ) {
			$titel = __( 'Show explanation', 'fines-finest-booking' );
		}
		?>
		<button type="button" class="ffb-hint-toggle" aria-expanded="false" aria-controls="<?php echo esc_attr( $id ); ?>" title="<?php echo esc_attr( $titel ); ?>">?</button>
		<div class="ffb-hint" id="<?php echo esc_attr( $id ); ?>" hidden><?php echo wp_kses_post( $text ); ?></div>
		<?php
	}

	/**
	 * Zeitpunkt der letzten Testmail, lesbar.
	 *
	 * @return string
	 */
	protected static function mail_tested_label() {
		$value = get_option( 'ffbooking_mail_tested' );
		if ( is_numeric( $value ) ) {
			return wp_date( get_option( 'date_format' ) . ', ' . get_option( 'time_format' ), (int) $value );
		}

		// Aeltere Versionen speicherten einen fertigen Text.
		return (string) $value;
	}

	/**
	 * Sammelt den Einrichtungsstand.
	 *
	 * @return array
	 */
	public static function setup_state() {
		global $wpdb;

		$typen = FFBooking_Install::ready() ? FFBooking_Event_Types::all( true ) : array();

		$shortcode = get_transient( 'ffbooking_shortcode_found' );
		if ( false === $shortcode ) {
			$treffer   = (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->posts} WHERE post_status = 'publish' AND ( post_content LIKE '%[ffbooking%' OR post_content LIKE '%[ff_booking%' )" ); // phpcs:ignore WordPress.DB
			$shortcode = $treffer > 0 ? 'ja' : 'nein';
			set_transient( 'ffbooking_shortcode_found', $shortcode, 5 * MINUTE_IN_SECONDS );
		}

		$seite_bekannt = 'ja' === $shortcode || '' !== (string) ffbooking_get_setting( 'booking_page_url' );
		$anzahl        = count( $typen );

		// Zustand der Erinnerungsaufgabe.
		$cron     = FFBooking_Cron::status();
		$cron_url = '<code>' . esc_html( site_url( 'wp-cron.php' ) ) . '</code>';
		$format   = get_option( 'date_format' ) . ', ' . get_option( 'time_format' );
		$next     = $cron['next'] > time()
			/* translators: %s: human readable duration, e.g. "23 minutes" */
			? sprintf( __( 'in %s', 'fines-finest-booking' ), human_time_diff( time(), $cron['next'] ) )
			: __( 'at the next visit to the site', 'fines-finest-booking' );

		// Ohne Fachwort WP-Cron. Ist WP-Cron abgeschaltet, startet ein Auftrag beim Hosting die Aufgabe, nicht der Besuch.
		$cron_gut = $cron['disabled']
			? __( 'Runs every 15 minutes.', 'fines-finest-booking' )
			: __( 'Runs every 15 minutes, as soon as someone visits the website.', 'fines-finest-booking' );
		if ( $cron['last'] ) {
			/* translators: 1: date and time of the last run, 2: when the next run is due */
			$cron_gut .= ' ' . sprintf( __( 'Last run %1$s, next run %2$s.', 'fines-finest-booking' ), wp_date( $format, $cron['last'] ), $next );
		} else {
			/* translators: %s: when the next run is due */
			$cron_gut .= ' ' . sprintf( __( 'Not run yet, next run %s.', 'fines-finest-booking' ), $next );
		}

		if ( 'missing' === $cron['state'] ) {
			$cron_schlecht = __( 'The reminder task is not scheduled. Click the button to schedule it again and run it once.', 'fines-finest-booking' );
		} else {
			$cron_schlecht = sprintf(
				/* translators: 1: human readable duration, e.g. "3 hours", 2: URL of wp-cron.php in code formatting */
				__( 'The reminder task was due %1$s ago but has not run. WordPress only runs it when someone visits the website. On a quiet website, ask your host to call the address %2$s automatically every 15 minutes (a so-called cron job). Then reminders go out on time.', 'fines-finest-booking' ),
				human_time_diff( $cron['next'], time() ),
				$cron_url
			);
		}

		if ( $cron['disabled'] ) {
			/* translators: %s: URL of wp-cron.php in code formatting */
			$cron_hinweis   = sprintf( __( 'The automatic tasks of WordPress are switched off on this website (DISABLE_WP_CRON in wp-config.php). Ask your host to call the address %s automatically every 15 minutes (a so-called cron job). Then reminders go out on time.', 'fines-finest-booking' ), $cron_url );
			$cron_gut      .= ' ' . $cron_hinweis;
			$cron_schlecht .= ' ' . $cron_hinweis;
		}

		// Eine gestoerte Verbindung ist nicht "verbunden", auch wenn das Token noch gespeichert ist.
		$google_stoerung = FFBooking_Google_Alert::visible();
		$google_problem  = FFBooking_Google_Check::problem();
		if ( $google_stoerung ) {
			$google_schlecht = sprintf(
				/* translators: 1: date and time when the problem began, 2: explanation */
				__( 'Interrupted since %1$s. %2$s', 'fines-finest-booking' ),
				FFBooking_Google_Alert::format_time( $google_stoerung['since'] ),
				FFBooking_Google_Alert::explain( $google_stoerung )['text']
			);
		} elseif ( $google_problem ) {
			$google_schlecht = $google_problem['text'];
		} else {
			$google_schlecht = __( 'Without the connection, appointments are not added to your calendar and busy times are not checked.', 'fines-finest-booking' );
		}

		// Einrichtung per Link: Geht die Aufgabe per Link raus, zeigt der Punkt den Stand des Links und verweist auf den Reiter.
		$einladung   = FFBooking_Invites::data();
		$google_link = '#ffb-google';
		$google_tun  = __( 'Go to Google setup', 'fines-finest-booking' );
		if ( 'link' === $einladung['mode']['google'] && ! FFBooking_Google::is_connected() ) {
			$google_schlecht = FFBooking_Invites_Admin::way_text( 'google' );
			$google_link     = '#ffb-tab-invite';
			$google_tun      = __( 'Go to setup by link', 'fines-finest-booking' );
		}

		$punkte = array(
			array(
				'ok'       => FFBooking_Google::is_connected() && ! $google_problem && ! $google_stoerung,
				'fehler'   => (bool) ( $google_problem || ( $google_stoerung && FFBooking_Google_Alert::is_permanent( $google_stoerung['kind'] ) ) ),
				'titel'    => __( 'Google Calendar connected', 'fines-finest-booking' ),
				/* translators: %s: email address of the connected Google account */
				'gut'      => sprintf( __( 'Connected as %s', 'fines-finest-booking' ), FFBooking_Google::connected_account() ),
				'schlecht' => $google_schlecht,
				'link'     => $google_link,
				'aktion'   => $google_tun,
			),
			array(
				'ok'       => ! empty( $typen ),
				'titel'    => __( 'At least one appointment type active', 'fines-finest-booking' ),
				'gut'      => sprintf(
					/* translators: 1: number of active appointment types, 2: their titles, comma separated */
					_n( '%1$d active: %2$s', '%1$d active: %2$s', $anzahl, 'fines-finest-booking' ),
					$anzahl,
					implode( ', ', wp_list_pluck( $typen, 'title' ) )
				),
				'schlecht' => __( 'Without an active appointment type the booking widget shows nothing.', 'fines-finest-booking' ),
				'link'     => admin_url( 'admin.php?page=ffbooking-event-types' ),
				'aktion'   => __( 'Open appointment types', 'fines-finest-booking' ),
			),
			array(
				'ok'       => $seite_bekannt,
				'titel'    => __( 'Booking page set up', 'fines-finest-booking' ),
				'gut'      => __( 'Shortcode found or booking page saved.', 'fines-finest-booking' ),
				'schlecht' => __( 'One click creates a page with the booking widget and saves its address. Or put the shortcode on a page of your own and enter its address below.', 'fines-finest-booking' ),
				'link'     => wp_nonce_url( admin_url( 'admin.php?page=ffbooking-settings&ffbooking_do=create_page' ), 'ffbooking_create_page' ),
				'aktion'   => __( 'Create booking page', 'fines-finest-booking' ),
			),
			array(
				'ok'       => (bool) get_option( 'ffbooking_mail_tested' ),
				'titel'    => __( 'Email sending tested', 'fines-finest-booking' ),
				/* translators: %s: date and time of the last test email */
				'gut'      => sprintf( __( 'Last tested on %s', 'fines-finest-booking' ), esc_html( self::mail_tested_label() ) ),
				'schlecht' => __( 'Untested. Many hosts send emails unreliably, and you would only notice when someone does not show up.', 'fines-finest-booking' ),
				'link'     => '#ffb-mails',
				'aktion'   => __( 'Send test email', 'fines-finest-booking' ),
			),
			array(
				'ok'       => 'ok' === $cron['state'],
				'titel'    => __( 'Reminder task running', 'fines-finest-booking' ),
				'gut'      => $cron_gut,
				'schlecht' => $cron_schlecht,
				'link'     => wp_nonce_url( admin_url( 'admin.php?page=ffbooking-settings&ffbooking_do=run_reminders' ), 'ffbooking_run_reminders' ),
				'aktion'   => __( 'Run now', 'fines-finest-booking' ),
			),
			FFBooking_Mails_Admin::status_row(),
		);

		// Brevo und ganztaegige Eintraege sind freiwillig. Gehen sie per Link raus, stehen sie im Einrichtungsstand.
		if ( 'link' === $einladung['mode']['brevo'] ) {
			$punkte[] = array(
				'ok'       => FFBooking_Brevo::is_configured(),
				'titel'    => __( 'Brevo key entered', 'fines-finest-booking' ),
				'gut'      => __( 'Saved.', 'fines-finest-booking' ),
				'schlecht' => FFBooking_Invites_Admin::way_text( 'brevo' ),
				'link'     => '#ffb-tab-invite',
				'aktion'   => __( 'Go to setup by link', 'fines-finest-booking' ),
			);
		}
		if ( 'link' === $einladung['mode']['allday'] ) {
			$punkte[] = array(
				'ok'       => 'done' === FFBooking_Invites::current_status( 'allday' ),
				'titel'    => __( 'All-day entries decided', 'fines-finest-booking' ),
				'gut'      => FFBooking_Invites_Admin::way_text( 'allday' ),
				'schlecht' => FFBooking_Invites_Admin::way_text( 'allday' ),
				'link'     => '#ffb-tab-invite',
				'aktion'   => __( 'Go to setup by link', 'fines-finest-booking' ),
			);
		}

		return $punkte;
	}

	/**
	 * Ampelkasten mit dem Einrichtungsstand.
	 */
	public static function render_status_box() {
		$punkte = self::setup_state();
		$offen  = count(
			array_filter(
				$punkte,
				static function ( $p ) {
					return ! $p['ok'];
				}
			)
		);
		?>
		<div class="ffb-status">
			<h2>
			<?php
			if ( $offen ) {
				/* translators: %d: number of open setup steps */
				echo esc_html( sprintf( _n( 'Setup: %d step open', 'Setup: %d steps open', $offen, 'fines-finest-booking' ), $offen ) );
			} else {
				esc_html_e( 'Setup complete', 'fines-finest-booking' );
			}
			?>
			</h2>
			<ul>
				<?php foreach ( $punkte as $punkt ) : ?>
					<li class="<?php echo $punkt['ok'] ? 'is-ok' : ( empty( $punkt['fehler'] ) ? 'is-offen' : 'is-offen is-fehler' ); ?>">
						<span class="ffb-status__dot"></span>
						<strong><?php echo esc_html( $punkt['titel'] ); ?></strong>
						<span class="ffb-status__text"><?php echo wp_kses_post( $punkt['ok'] ? $punkt['gut'] : $punkt['schlecht'] ); ?></span>
						<?php if ( ! $punkt['ok'] ) : ?>
							<a class="button button-small" href="<?php echo esc_url( $punkt['link'] ); ?>"><?php echo esc_html( $punkt['aktion'] ); ?></a>
						<?php endif; ?>
					</li>
				<?php endforeach; ?>
			</ul>

			<?php
			FFBooking_Invites_Admin::render_status_overview();

			$zeitzone = wp_timezone_string();
			$utc_only = (bool) preg_match( '/^[+-]?\d{2}:\d{2}$|^UTC/i', $zeitzone );
			?>
			<p class="ffb-status__tz">
				<?php esc_html_e( 'Time zone of this website:', 'fines-finest-booking' ); ?> <code><?php echo esc_html( $zeitzone ); ?></code>
				<?php if ( $utc_only ) : ?>
					<span style="color:#b32d2e;"><?php esc_html_e( 'This is a fixed offset. When daylight saving time changes, all appointments shift by one hour. Choose a city under Settings, General, for example Berlin.', 'fines-finest-booking' ); ?></span>
				<?php endif; ?>
			</p>

			<?php
			// Zusatzzeilen aus Zusatzdateien, etwa die Updatezeile der selbst gehosteten Fassung.
			do_action( 'ffbooking_status_box_extra' );

			$fehlende = FFBooking_Google::is_connected() ? FFBooking_Google::unreachable_busy_calendars() : array();
			if ( $fehlende ) :
				?>
				<p class="ffb-status__warn">
				<?php
				echo wp_kses(
					sprintf(
						/* translators: %s: calendar IDs, comma separated */
						__( 'These calendars are configured but not visible to the connected account, so they do not block anything: %s', 'fines-finest-booking' ),
						'<code>' . esc_html( implode( ', ', $fehlende ) ) . '</code>'
					),
					array( 'code' => array() )
				);
				?>
				</p>
			<?php endif; ?>

			<?php if ( FFBooking_Brevo::is_configured() && ! (int) ffbooking_get_setting( 'brevo_list_id' ) ) : ?>
				<p class="ffb-status__warn"><?php esc_html_e( 'Brevo has an API key but no list. Contacts are created, but they are not added to any list.', 'fines-finest-booking' ); ?></p>
			<?php endif; ?>
		</div>
		<?php
	}

	/**
	 * Muster des Buchungsfelds fuer den Reiter Design. Nutzt die echten Klassen und das CSS
	 * des Frontends, die Farben setzt ffb-admin.js beim Tippen als CSS-Variablen.
	 */
	protected static function design_preview() {
		$tz    = ffbooking_timezone();
		$start = new DateTimeImmutable( 'tomorrow', $tz );
		$logo  = ffbooking_logo_url( 'medium' );
		$vars  = '';
		foreach ( array( 'accent', 'accent_soft', 'secondary', 'success', 'bg', 'bg_deep', 'surface', 'text', 'muted' ) as $name ) {
			$vars .= '--ffb-' . str_replace( '_', '-', $name ) . ':' . ffbooking_get_color( 'color_' . $name ) . ';';
		}
		$vars .= '--ffb-on-accent:' . FFBooking_Css::on_color( ffbooking_get_color( 'color_accent' ) ) . ';';
		$vars .= '--ffb-font-display:' . ffbooking_get_font( 'font_display' ) . ';';
		$vars .= '--ffb-font-body:' . ffbooking_get_font( 'font_body' ) . ';';
		?>
		<div class="ffb-design-stage" id="ffb-design-stage" style="background:<?php echo esc_attr( ffbooking_get_color( 'color_bg_deep' ) ); ?>;">
		<div class="ffb" id="ffb-design-preview" style="<?php echo esc_attr( $vars ); ?>">
			<div class="ffb-logo" id="ffb-preview-logo"<?php echo ( '' === $logo || ! (int) ffbooking_get_setting( 'logo_widget' ) ) ? ' hidden' : ''; ?>><img src="<?php echo esc_url( $logo ); ?>" alt=""></div>
			<div class="ffb-widget">
				<div class="ffb-head">
					<div class="ffb-head__title"><?php esc_html_e( 'Initial consultation', 'fines-finest-booking' ); ?></div>
					<p class="ffb-head__meta"><span class="ffb-chip"><?php esc_html_e( '30 minutes', 'fines-finest-booking' ); ?></span> <span class="ffb-chip">Google Meet</span></p>
				</div>
				<div class="ffb-picker">
					<div class="ffb-days">
						<?php for ( $i = 0; $i < 4; $i++ ) : ?>
							<?php $tag = $start->modify( '+' . $i . ' day' ); ?>
							<div class="ffb-day<?php echo 1 === $i ? ' is-active' : ''; ?>">
								<span class="ffb-day__weekday"><?php echo esc_html( wp_date( 'D', $tag->getTimestamp(), $tz ) ); ?></span>
								<span class="ffb-day__num"><?php echo esc_html( wp_date( 'j', $tag->getTimestamp(), $tz ) ); ?></span>
								<span class="ffb-day__month"><?php echo esc_html( wp_date( 'M', $tag->getTimestamp(), $tz ) ); ?></span>
								<span class="ffb-day__count">
								<?php
								/* translators: %d: number of free times on a day */
								echo esc_html( sprintf( _n( '%d free', '%d free', 4 - $i, 'fines-finest-booking' ), 4 - $i ) );
								?>
								</span>
							</div>
						<?php endfor; ?>
					</div>
					<div class="ffb-slots">
						<p class="ffb-slots__label"><?php esc_html_e( 'Free times', 'fines-finest-booking' ); ?></p>
						<div class="ffb-slots__grid">
							<?php foreach ( array( '09:00', '10:30', '13:00', '15:30' ) as $nr => $zeit ) : ?>
								<div class="ffb-slot<?php echo 1 === $nr ? ' is-active' : ''; ?>" style="text-align:center;"><?php echo esc_html( $zeit ); ?></div>
							<?php endforeach; ?>
						</div>
					</div>
				</div>
				<div class="ffb-form">
					<div class="ffb-summary">
						<span class="ffb-summary__label"><?php esc_html_e( 'Your appointment', 'fines-finest-booking' ); ?></span>
						<span class="ffb-summary__value"><?php echo esc_html( wp_date( 'l, j. F', $start->modify( '+1 day' )->getTimestamp(), $tz ) . ', 10:30' ); ?></span>
					</div>
					<div class="ffb-field">
						<span class="ffb-field__label"><?php esc_html_e( 'Name', 'fines-finest-booking' ); ?></span>
						<div class="ffb-field__input">Erika Mustermann</div>
					</div>
					<div class="ffb-field">
						<span class="ffb-field__label"><?php esc_html_e( 'Email', 'fines-finest-booking' ); ?></span>
						<div class="ffb-field__input" style="border-color:var(--ffb-accent);">erika@example.com</div>
					</div>
					<div class="ffb-consent"><input type="checkbox" checked tabindex="-1" onclick="return false;" aria-hidden="true"> <span><?php esc_html_e( 'I have read the privacy policy.', 'fines-finest-booking' ); ?> <a href="#" onclick="return false;"><?php esc_html_e( 'Privacy policy', 'fines-finest-booking' ); ?></a></span></div>
					<span class="ffb-btn ffb-btn--primary"><?php esc_html_e( 'Book appointment', 'fines-finest-booking' ); ?></span>
				</div>
			</div>
			<div class="ffb-success" style="margin-top:1rem;background:var(--ffb-bg);border:var(--ffb-border);border-radius:8px;padding:1.25rem;">
				<div class="ffb-success__title" style="font-size:1.4rem;"><?php esc_html_e( 'Booked!', 'fines-finest-booking' ); ?></div>
				<p style="margin:0;"><?php esc_html_e( 'This is how the confirmation after booking looks.', 'fines-finest-booking' ); ?></p>
			</div>
		</div>
		</div>
		<?php
	}

	/**
	 * Hinweis, wenn sich gespeicherte Zugangsdaten nicht entschluesseln lassen oder die
	 * Konstante fuer den Schluessel zu kurz ist. Verschwindet von selbst, sobald es behoben ist.
	 */
	public static function secrets_notice() {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}
		$screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
		$id     = $screen ? (string) $screen->id : '';
		if ( 'dashboard' !== $id && 'plugins' !== $id && false === strpos( $id, 'ffbooking' ) ) {
			return;
		}

		$texte = array();
		$text  = FFBooking_Secrets::problem_text();
		if ( '' !== $text ) {
			$texte[] = $text;
		}
		if ( FFBooking_Secrets::config_key_too_short() ) {
			$texte[] = __( 'FFBOOKING_ENCRYPTION_KEY in wp-config.php is shorter than 16 characters. The plugin ignores it and keeps using its own key. Use a long random value.', 'fines-finest-booking' );
		}
		foreach ( $texte as $text ) {
			?>
			<div class="notice notice-error">
				<p><strong>Fines Finest Booking:</strong> <?php echo esc_html( $text ); ?></p>
			</div>
			<?php
		}

		// Gueltiger, aber kurzer Schluessel: kein Fehler, nur ein ruhiger Hinweis und nur in den Einstellungen.
		if ( false !== strpos( $id, 'ffbooking-settings' ) && FFBooking_Secrets::key_is_short() ) {
			?>
			<div class="notice notice-info">
				<p><strong>Fines Finest Booking:</strong> <?php esc_html_e( 'The key FFBOOKING_ENCRYPTION_KEY in wp-config.php is shorter than 32 characters. A longer random value protects your credentials better. If you change it, enter the Google client secret and the Brevo key again afterwards.', 'fines-finest-booking' ); ?></p>
			</div>
			<?php
		}
	}


	/**
	 * Hinweis nach der Test-Mail: welchen Weg sie genommen hat und was der Versand gemeldet hat.
	 * Legt die Angaben fuer notices() ab, dort werden sie maskiert.
	 *
	 * @param bool $sent Ob wp_mail() den Versand angenommen hat.
	 * @return string Schluessel des Hinweises.
	 */
	protected static function test_mail_notice( $sent ) {
		$last  = FFBooking_Mailer::last_dispatch();
		$error = '' !== $last['error']
			/* translators: %s: error message of the email sending */
			? sprintf( __( 'Error message: %s', 'fines-finest-booking' ), $last['error'] )
			: '';

		delete_transient( 'ffbooking_admin_error' );

		if ( ! $sent ) {
			set_transient( 'ffbooking_admin_error', trim( FFBooking_Mails_Admin::test_mail_failed_text() . ' ' . $error ), 60 );
			return 'mail_error';
		}

		if ( 'fallback' === $last['route'] ) {
			if ( '' !== $error ) {
				set_transient( 'ffbooking_admin_error', $error, 60 );
			}
			return 'mail_ok_fallback';
		}

		return 'notify' === $last['route'] ? 'mail_ok_notify' : 'mail_ok';
	}

	/**
	 * Zeigt Hinweise oben auf der Seite.
	 */
	protected static function notices() {
		$notice = isset( $_GET['ffbooking_notice'] ) ? sanitize_key( wp_unslash( $_GET['ffbooking_notice'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification
		if ( ! $notice ) {
			return;
		}

		$map = array(
			'saved'              => array( 'success', __( 'Saved.', 'fines-finest-booking' ) ),
			'saved_slug'         => array( 'success', __( 'Saved. The short name changed. No published page uses the old one.', 'fines-finest-booking' ) ),
			'saved_slug_pages'   => array( 'warning', __( 'Saved. The short name changed. Pages with the old shortcode keep working. Switch them to the new short name when you get the chance.', 'fines-finest-booking' ) ),
			'saved_slug_taken'   => array( 'warning', __( 'Saved.', 'fines-finest-booking' ) ),
			'deleted'            => array( 'success', __( 'Appointment type deleted.', 'fines-finest-booking' ) ),
			'not_deleted'        => array( 'error', __( 'Appointment type not deleted.', 'fines-finest-booking' ) ),
			'request_confirmed'        => array( 'success', __( 'The appointment is confirmed. The person gets an email with all the details.', 'fines-finest-booking' ) ),
			'request_confirmed_nocal'  => array( 'warning', __( 'The appointment is confirmed. The person gets an email with all the details.', 'fines-finest-booking' ) ),
			'request_confirmed_nomail' => array( 'warning', __( 'The appointment is confirmed, but the email could not be sent. Please get in touch with the person yourself.', 'fines-finest-booking' ) ),
			'request_declined'         => array( 'success', __( 'The request is declined. The person has been informed by email.', 'fines-finest-booking' ) ),
			'request_declined_nomail'  => array( 'warning', __( 'The request is declined, but the email could not be sent. Please get in touch with the person yourself.', 'fines-finest-booking' ) ),
			'request_error'            => array( 'error', __( 'That did not work.', 'fines-finest-booking' ) ),
			'cancelled'          => array( 'success', __( 'Appointment cancelled.', 'fines-finest-booking' ) ),
			'google_ok'          => array( 'success', __( 'Google Calendar is connected.', 'fines-finest-booking' ) ),
			'disconnected'       => array( 'success', __( 'Google connection removed.', 'fines-finest-booking' ) ),
			'brevo_ok'           => array( 'success', __( 'Brevo responds. The API key is valid.', 'fines-finest-booking' ) ),
			'brevo_fields_ok'    => array( 'success', __( 'Brevo responds. The API key is valid and all contact fields the plugin fills are there.', 'fines-finest-booking' ) ),
			'brevo_fields_created' => array( 'success', __( 'Brevo responds. The API key is valid. These missing contact fields were created as text:', 'fines-finest-booking' ) ),
			'brevo_fields_error' => array( 'warning', __( 'Brevo responds, but the contact fields could not be checked or created. Create them in Brevo under Contacts, Settings, Contact attributes, type Text:', 'fines-finest-booking' ) ),
			'mail_ok'            => array( 'success', __( 'Test email sent. Check your inbox, including the spam folder.', 'fines-finest-booking' ) ),
			'mail_ok_notify'     => array( 'success', __( 'Test email sent from your own address. Check your inbox, including the spam folder. The sender there should be your address for notifications. Some email plugins replace it without telling you.', 'fines-finest-booking' ) ),
			'mail_ok_fallback'   => array( 'warning', __( 'Your own address was rejected. The test email went out the fallback way, from your normal sender address. Check your inbox, including the spam folder.', 'fines-finest-booking' ) ),
			'mail_error'         => array( 'error', __( 'The test email could not be sent.', 'fines-finest-booking' ) ),
			'cron_ok'            => array( 'success', __( 'Reminder task has run.', 'fines-finest-booking' ) ),
			'page_created'       => array( 'success', __( 'Booking page created and saved. Open it from the Pages menu to adjust text and design.', 'fines-finest-booking' ) ),
			'resent'             => array( 'success', __( 'Confirmation email sent again.', 'fines-finest-booking' ) ),
			'resend_error'       => array( 'error', __( 'The confirmation email could not be sent again.', 'fines-finest-booking' ) ),
			'duplicated'         => array( 'success', __( 'Appointment type duplicated. It stays inactive until you tick "Bookable" and save.', 'fines-finest-booking' ) ),
			'google_error'       => array( 'error', __( 'The Google connection did not work.', 'fines-finest-booking' ) ),
			'check_done'         => array( 'info', __( 'The check is finished. The result is in the Google setup assistant below.', 'fines-finest-booking' ) ),
			'brevo_error'        => array( 'error', __( 'Brevo rejected the request.', 'fines-finest-booking' ) ),
			'error'              => array( 'error', __( 'That did not work.', 'fines-finest-booking' ) ),
		);

		// Weitere Hinweise aus Zusatzdateien, etwa die Ergebnisse der Updatepruefung der selbst gehosteten Fassung.
		$map = (array) apply_filters( 'ffbooking_admin_notices', $map );

		if ( ! isset( $map[ $notice ] ) ) {
			return;
		}

		$detail = get_transient( 'ffbooking_admin_error' );
		delete_transient( 'ffbooking_admin_error' );

		// Strukturierte Angaben (Termintyp gespeichert) oder ein einzelner Text wie eine Fehlermeldung.
		$text  = (string) $map[ $notice ][1];
		$extra = '';
		if ( is_array( $detail ) ) {
			if ( ! empty( $detail['message'] ) ) {
				$text = (string) $detail['message'];
			}
			$extra = self::notice_detail_html( $detail );
		} elseif ( $detail ) {
			$extra = ' <code>' . esc_html( (string) $detail ) . '</code>';
		}

		// Zusatzlink hinter dem Hinweis, etwa der Weg zum Einspielen eines gefundenen Updates: (url, text) oder leer.
		$link = (array) apply_filters( 'ffbooking_admin_notice_link', array(), $notice );

		printf(
			'<div class="notice notice-%s is-dismissible"><p>%s%s%s</p></div>',
			esc_attr( $map[ $notice ][0] ),
			esc_html( $text ),
			$extra, // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- notice_detail_html() laeuft durch wp_kses(), der Text sonst durch esc_html().
			$link ? ' <a href="' . esc_url( $link[0] ) . '">' . esc_html( $link[1] ) . '</a>' : ''
		);
	}

	/**
	 * Fehlen die Tabellen, zeigt die Seite nur ihre Ueberschrift. Den Grund nennt der Hinweis darueber.
	 *
	 * @param string $title Ueberschrift der Seite.
	 * @return bool Ob die Tabellen fehlen.
	 */
	protected static function tables_missing( $title ) {
		if ( FFBooking_Install::ready() ) {
			return false;
		}
		echo '<div class="wrap ffb-admin"><h1>' . esc_html( $title ) . '</h1></div>';
		return true;
	}

	/**
	 * Zeile unter dem Termin in der Buchungsliste: verschoben am ..., vorher ...
	 *
	 * @param array $row Buchung.
	 * @return string HTML mit br und span.
	 */
	public static function booking_history( $row ) {
		$previous = FFBooking_Bookings::decode_previous( $row );
		if ( ! $previous || empty( $row['rescheduled_at'] ) ) {
			return '';
		}

		$before = FFBooking_Mailer::format_datetime( $previous['start_utc'] );
		if ( $previous['event_type_id'] && (int) $previous['event_type_id'] !== (int) $row['event_type_id'] ) {
			$old_type = FFBooking_Event_Types::get( $previous['event_type_id'] );
			if ( $old_type ) {
				$before = $old_type['title'] . ', ' . $before;
			}
		}

		return '<br><span class="description">' . esc_html(
			sprintf(
				/* translators: 1: date and time of the move, 2: previous appointment */
				__( 'moved on %1$s, previously %2$s', 'fines-finest-booking' ),
				FFBooking_Mailer::format_datetime( $row['rescheduled_at'] ),
				$before
			)
		) . '</span>';
	}

	/**
	 * Aufklappbarer Verlauf einer Buchung. details/summary geht ohne Skript und mit der Tastatur.
	 *
	 * @param array $row    Buchung.
	 * @param array $stored Eintraege aus FFBooking_History::for_bookings().
	 */
	public static function history_box( $row, $stored ) {
		$timeline = FFBooking_History::timeline( $row, $stored );
		?>
		<details class="ffb-history">
			<summary>
				<?php echo esc_html( _x( 'History', 'what happened to a booking', 'fines-finest-booking' ) ); ?>
				<span class="screen-reader-text"><?php echo esc_html( $row['name'] ); ?></span>
			</summary>
			<ol>
				<?php foreach ( $timeline['entries'] as $entry ) : ?>
					<?php $who = FFBooking_History::actor_label( $entry['actor'] ); ?>
					<li>
						<span class="ffb-history-time"><?php echo esc_html( '' !== (string) $entry['created_at'] ? FFBooking_Mailer::format_datetime( $entry['created_at'] ) : __( 'Time not recorded', 'fines-finest-booking' ) ); ?></span>
						<?php echo esc_html( FFBooking_History::text( $entry ) ); ?>
						<?php if ( '' !== $who ) : ?>
							<span class="ffb-history-who">
							<?php
							/* translators: %s: who did it: you, the person or the plugin */
							echo esc_html( sprintf( __( 'by: %s', 'fines-finest-booking' ), $who ) );
							?>
							</span>
						<?php endif; ?>
					</li>
				<?php endforeach; ?>
			</ol>
			<p class="description"><?php esc_html_e( 'In the history, "sent" means that the mail server accepted the email. The plugin cannot see whether it reached the inbox.', 'fines-finest-booking' ); ?></p>
			<?php if ( ! $timeline['complete'] ) : ?>
				<p class="description"><?php esc_html_e( 'Everything is recorded from version 1.10 on. For this booking only part of the history is known.', 'fines-finest-booking' ); ?></p>
			<?php endif; ?>
		</details>
		<?php
	}

	/**
	 * Termintyp und Meet-Link einer Buchung.
	 *
	 * @param array      $row   Buchung.
	 * @param array|null $event Termintyp.
	 */
	private static function type_and_link( array $row, $event ) {
		echo esc_html( $event ? $event['title'] : '-' );
		if ( $row['meet_url'] ) {
			echo '<br><a href="' . esc_url( $row['meet_url'] ) . '" target="_blank" rel="noopener">' . esc_html__( 'Meet link', 'fines-finest-booking' ) . '</a>';
		}
	}

	/**
	 * Satz fuer eine leere Liste, mit dem naechsten Schritt.
	 *
	 * @param string $scope Gezeigter Reiter.
	 * @return string HTML mit Links.
	 */
	public static function empty_list_text( $scope ) {
		switch ( $scope ) {
			case 'requests':
				return esc_html__( 'No open requests. Requests come in when you switch on “Confirm bookings first” for an appointment type.', 'fines-finest-booking' )
					. ' <a href="' . esc_url( admin_url( 'admin.php?page=ffbooking-event-types' ) ) . '">' . esc_html__( 'Open appointment types', 'fines-finest-booking' ) . '</a>';
			case 'past':
				return esc_html__( 'No past appointments yet.', 'fines-finest-booking' );
			case 'cancelled':
				return esc_html__( 'No cancelled or declined appointments.', 'fines-finest-booking' );
			default:
				return sprintf(
					/* translators: 1: link with the text "Add one yourself", 2: link with the text "put the booking calendar on your website" */
					esc_html__( 'No upcoming appointments yet. %1$s or %2$s.', 'fines-finest-booking' ),
					'<a href="' . esc_url( admin_url( 'admin.php?page=' . FFBooking_Manual_Admin::PAGE ) ) . '">' . esc_html__( 'Add one yourself', 'fines-finest-booking' ) . '</a>',
					'<a href="' . esc_url( admin_url( 'admin.php?page=ffbooking-event-types' ) ) . '">' . esc_html__( 'put the booking calendar on your website', 'fines-finest-booking' ) . '</a>'
				);
		}
	}

	/**
	 * Frage mit Doppelpunkt. Endet sie schon mit einem Satzzeichen, bleibt sie, wie sie ist.
	 *
	 * @param string $label Beschriftung.
	 * @return string
	 */
	public static function with_colon( $label ) {
		$label = trim( (string) $label );

		return preg_match( '/[?!:.…]$/u', $label ) ? $label : $label . ':';
	}

	/**
	 * Seite: Buchungen.
	 */
	public static function page_bookings() {
		if ( self::tables_missing( __( 'Bookings', 'fines-finest-booking' ) ) ) {
			return;
		}
		$scope = self::list_scope();
		$page  = isset( $_GET['paged'] ) ? max( 1, (int) $_GET['paged'] ) : 1; // phpcs:ignore WordPress.Security.NonceVerification
		$data    = FFBooking_Bookings::query( $scope, 30, $page );
		$pending = FFBooking_Bookings::count_pending();
		// Der Verlauf aller Zeilen in einer Abfrage.
		$histories = FFBooking_History::for_bookings( array_column( $data['rows'], 'id' ) );
		?>
		<div class="wrap ffb-admin">
			<h1><?php esc_html_e( 'Bookings', 'fines-finest-booking' ); ?></h1>
			<?php self::notices(); ?>
			<?php self::conflict_box(); ?>

			<?php
			/**
			 * Ueber der Buchungsliste, etwa fuer den Knopf "Termin eintragen".
			 *
			 * @param string $scope Gezeigter Reiter: upcoming, past oder cancelled.
			 */
			do_action( 'ffbooking_bookings_above_list', $scope );
			?>

			<ul class="subsubsub">
				<?php
				$tabs = array(
					'upcoming'  => __( 'Upcoming', 'fines-finest-booking' ),
					'requests'  => _x( 'Requests', 'tab in the booking list', 'fines-finest-booking' ),
					'past'      => __( 'Past', 'fines-finest-booking' ),
					'cancelled' => __( 'Cancelled and declined', 'fines-finest-booking' ),
				);
				$last = array_key_last( $tabs );
				foreach ( $tabs as $key => $label ) :
					?>
					<li>
						<a href="<?php echo esc_url( admin_url( 'admin.php?page=ffbooking-bookings&scope=' . $key ) ); ?>" class="<?php echo $scope === $key ? 'current' : ''; ?>"><?php echo esc_html( $label ); ?><?php echo 'requests' === $key && $pending > 0 ? ' <span class="count">(' . esc_html( number_format_i18n( $pending ) ) . ')</span>' : ''; ?></a>
						<?php echo $key === $last ? '' : ' |'; ?>
					</li>
				<?php endforeach; ?>
			</ul>

			<?php
			// Unter 782 px klappt WordPress die Zeilen auf: erste Spalte als column-primary mit Knopf,
			// die uebrigen Zellen bekommen ihre Ueberschrift aus data-colname. Breiten stehen im CSS, nur fuer breite Bildschirme.
			// Die Quelle steht bei den Angaben: Mit eigener Spalte blieb fuer Name und Mailadresse zu wenig Platz.
			$spalten = array(
				'who'    => __( 'Who', 'fines-finest-booking' ),
				'type'   => __( 'Appointment type', 'fines-finest-booking' ),
				'answer' => __( 'Details', 'fines-finest-booking' ),
				'action' => __( 'Action', 'fines-finest-booking' ),
			);
			?>
			<table class="wp-list-table widefat fixed striped ffb-bookings-table<?php echo 'requests' === $scope ? ' ffb-bookings-table--requests' : ''; ?>">
				<thead>
					<tr>
						<th scope="col" class="column-primary ffb-col-when"><?php esc_html_e( 'Appointment', 'fines-finest-booking' ); ?></th>
						<?php foreach ( $spalten as $spalte => $titel ) : ?>
							<th scope="col" class="ffb-col-<?php echo esc_attr( $spalte ); ?>"><?php echo esc_html( $titel ); ?></th>
						<?php endforeach; ?>
					</tr>
				</thead>
				<tbody>
				<?php if ( empty( $data['rows'] ) ) : ?>
					<tr class="no-items"><td colspan="4"><?php echo wp_kses( self::empty_list_text( $scope ), array( 'a' => array( 'href' => array() ) ) ); ?></td><td class="ffb-cell-type ffb-cell-fill" aria-hidden="true"></td></tr>
				<?php endif; ?>
				<?php foreach ( array_values( $data['rows'] ) as $index => $row ) : ?>
					<?php
					$event = FFBooking_Event_Types::get( $row['event_type_id'] );
					$state = FFBooking_Bookings::current_state( $row );
					// Jede Buchung hat zwei Zeilen. Die Streifen folgen der Buchung, nicht der Zeile.
					$stripe = 0 === $index % 2 ? ' ffb-alt' : '';
					?>
					<tr class="ffb-booking-row<?php echo esc_attr( $stripe ); ?>">
						<td class="column-primary">
							<strong><?php echo esc_html( FFBooking_Mailer::format_datetime( $row['start_utc'] ) ); ?></strong>
							<?php // Auf schmalen Fenstern faellt die Spalte Termintyp weg, dann steht er hier. ?>
							<span class="ffb-type-inline"><?php self::type_and_link( $row, $event ); ?></span>
							<?php echo wp_kses( self::booking_history( $row ), array( 'br' => array(), 'span' => array( 'class' => true ) ) ); ?>
							<?php self::toggle_row_button(); ?>
						</td>
						<td class="ffb-cell-who" data-colname="<?php echo esc_attr( $spalten['who'] ); ?>">
							<?php echo esc_html( $row['name'] ); ?><br>
							<a href="mailto:<?php echo esc_attr( $row['email'] ); ?>"><?php echo esc_html( $row['email'] ); ?></a>
							<?php if ( $row['phone'] ) : ?><br><?php echo esc_html( $row['phone'] ); ?><?php endif; ?>
						</td>
						<td class="ffb-cell-type" data-colname="<?php echo esc_attr( $spalten['type'] ); ?>"><?php self::type_and_link( $row, $event ); ?></td>
						<td data-colname="<?php echo esc_attr( $spalten['answer'] ); ?>">
							<?php foreach ( (array) json_decode( (string) $row['answers'], true ) as $label => $value ) : ?>
								<div><strong><?php echo esc_html( self::with_colon( $label ) ); ?></strong> <?php echo esc_html( wp_trim_words( $value, 30 ) ); ?></div>
							<?php endforeach; ?>
							<?php if ( isset( $row['source'] ) && '' !== (string) $row['source'] ) : ?>
								<div><strong><?php echo esc_html( self::with_colon( __( 'Source', 'fines-finest-booking' ) ) ); ?></strong> <?php echo esc_html( $row['source'] ); ?></div>
							<?php endif; ?>
						</td>
						<td class="ffb-cell-action" data-colname="<?php echo esc_attr( $spalten['action'] ); ?>">
							<?php if ( FFBooking_Bookings::STATUS_PENDING === $state ) : ?>
								<?php self::request_actions( $row ); ?>
							<?php elseif ( in_array( $state, array( FFBooking_Bookings::STATUS_DECLINED, FFBooking_Bookings::STATUS_EXPIRED, FFBooking_Bookings::STATUS_WITHDRAWN ), true ) ) : ?>
								<span class="ffb-badge"><?php echo esc_html( FFBooking_Bookings::status_label( $state ) ); ?></span>
								<?php if ( ! empty( $row['cancel_message'] ) ) : ?>
									<br><span class="description"><?php echo esc_html( wp_trim_words( $row['cancel_message'], 30 ) ); ?></span>
								<?php endif; ?>
							<?php elseif ( FFBooking_Bookings::STATUS_CONFIRMED === $state ) : ?>
								<details class="ffb-cancel-box">
									<summary class="button button-small"><?php echo esc_html_x( 'Cancel', 'cancel an appointment', 'fines-finest-booking' ); ?></summary>
									<form method="post" action="<?php echo esc_url( admin_url( 'admin.php?page=ffbooking-bookings&ffbooking_do=cancel_booking&scope=' . $scope . '&id=' . (int) $row['id'] ) ); ?>">
										<?php wp_nonce_field( 'ffbooking_cancel_booking' ); ?>
										<label for="ffb-cancel-message-<?php echo (int) $row['id']; ?>">
										<?php
										/* translators: %s: name of the person who booked */
										echo esc_html( sprintf( __( 'Message to %s (optional)', 'fines-finest-booking' ), $row['name'] ) );
										?>
										</label>
										<textarea id="ffb-cancel-message-<?php echo (int) $row['id']; ?>" name="cancel_message" rows="3" maxlength="1000" class="widefat"></textarea>
										<button type="submit" class="button button-primary button-small"><?php esc_html_e( 'Cancel and send email', 'fines-finest-booking' ); ?></button>
									</form>
								</details>
								<?php if ( strtotime( $row['start_utc'] . ' UTC' ) > time() ) : ?>
									<a class="button button-small" href="<?php echo esc_url( wp_nonce_url( admin_url( 'admin.php?page=ffbooking-bookings&ffbooking_do=resend_confirmation&scope=' . $scope . '&id=' . (int) $row['id'] ), 'ffbooking_resend_confirmation' ) ); ?>" title="<?php esc_attr_e( 'Sends the confirmation email with the calendar file again.', 'fines-finest-booking' ); ?>"><?php esc_html_e( 'Resend confirmation', 'fines-finest-booking' ); ?></a>
								<?php endif; ?>
							<?php else : ?>
								<span class="ffb-badge"><?php esc_html_e( 'cancelled', 'fines-finest-booking' ); ?></span>
								<?php if ( ! empty( $row['cancelled_by'] ) ) : ?>
									<br><span class="description"><?php echo esc_html( 'operator' === $row['cancelled_by'] ? __( 'by you', 'fines-finest-booking' ) : __( 'by the person', 'fines-finest-booking' ) ); ?></span>
								<?php endif; ?>
								<?php if ( ! empty( $row['cancel_message'] ) ) : ?>
									<br><span class="description"><?php echo esc_html( wp_trim_words( $row['cancel_message'], 30 ) ); ?></span>
								<?php endif; ?>
							<?php endif; ?>
							<?php
							/**
							 * Weitere Aktionen je Zeile der Buchungsliste, etwa "Keine Mail nach dem Termin".
							 * Die Ausgabe maskiert, wer sich einhaengt.
							 *
							 * @param array      $row   Buchung als Datenbankzeile.
							 * @param array|null $event Termintyp.
							 * @param string     $scope Gezeigter Reiter.
							 */
							do_action( 'ffbooking_bookings_row_actions', $row, $event, $scope );
							?>
						</td>
					</tr>
					<tr class="ffb-history-row<?php echo esc_attr( $stripe ); ?>">
						<?php // Vier plus Fuellzelle: Zwischen 783 und 1199 Pixeln faellt die Spalte Termintyp weg, die Fuellzelle mit ihr. ?>
						<td colspan="4">
							<?php self::history_box( $row, isset( $histories[ (int) $row['id'] ] ) ? $histories[ (int) $row['id'] ] : array() ); ?>
						</td>
						<td class="ffb-cell-type ffb-cell-fill" aria-hidden="true"></td>
					</tr>
				<?php endforeach; ?>
				</tbody>
			</table>

			<?php if ( $data['total'] > 30 ) : ?>
				<div class="tablenav"><div class="tablenav-pages">
					<?php
					echo wp_kses_post(
						paginate_links(
							array(
								'base'    => admin_url( 'admin.php?page=ffbooking-bookings&scope=' . $scope . '&paged=%#%' ),
								'format'  => '',
								'current' => $page,
								'total'   => (int) ceil( $data['total'] / 30 ),
							)
						)
					);
					?>
				</div></div>
			<?php endif; ?>
		</div>
		<?php
	}

	/**
	 * "Bestaetigen" und "Ablehnen" zu einer offenen Anfrage, mit der Frist. Beides per POST mit Nonce.
	 *
	 * @param array $row Buchung.
	 */
	protected static function request_actions( $row ) {
		$id    = (int) $row['id'];
		$url   = admin_url( 'admin.php?page=ffbooking-bookings' );
		$first = FFBooking_Placeholders::first_name( (string) $row['name'] );
		?>
		<p class="ffb-deadline">
		<?php
		/* translators: %s: date and time */
		echo esc_html( sprintf( __( 'Please decide by %s. After that the request expires and the time is available again.', 'fines-finest-booking' ), FFBooking_Mailer::format_datetime( $row['hold_until'] ) ) );
		?>
		</p>
		<form method="post" action="<?php echo esc_url( $url ); ?>" class="ffb-confirm-form">
			<?php wp_nonce_field( 'ffbooking_confirm_request' ); ?>
			<input type="hidden" name="ffbooking_action" value="confirm_request">
			<input type="hidden" name="ffbooking_id" value="<?php echo (int) $id; ?>">
			<button type="submit" class="button button-primary button-small"><?php esc_html_e( 'Confirm appointment', 'fines-finest-booking' ); ?><span class="screen-reader-text"> <?php echo esc_html( $row['name'] ); ?></span></button>
		</form>
		<details class="ffb-cancel-box ffb-decline-box">
			<summary class="button button-small"><?php echo esc_html_x( 'Decline', 'decline a request', 'fines-finest-booking' ); ?><span class="screen-reader-text"> <?php echo esc_html( $row['name'] ); ?></span></summary>
			<form method="post" action="<?php echo esc_url( $url ); ?>">
				<?php wp_nonce_field( 'ffbooking_decline_request' ); ?>
				<input type="hidden" name="ffbooking_action" value="decline_request">
				<input type="hidden" name="ffbooking_id" value="<?php echo (int) $id; ?>">
				<label for="ffb-decline-message-<?php echo (int) $id; ?>">
				<?php
				/* translators: %s: first name of the person who sent the request */
				echo esc_html( sprintf( __( 'Decline, with a message to %s (optional)', 'fines-finest-booking' ), '' !== $first ? $first : __( 'the person', 'fines-finest-booking' ) ) );
				?>
				</label>
				<textarea id="ffb-decline-message-<?php echo (int) $id; ?>" name="ffbooking_message" rows="3" maxlength="1000" class="widefat"></textarea>
				<button type="submit" class="button button-primary button-small"><?php esc_html_e( 'Decline and send email', 'fines-finest-booking' ); ?></button>
			</form>
		</details>
		<?php
	}

	/**
	 * Warnung nach "Bestaetigen", wenn im Google Kalender inzwischen etwas liegt, mit "Trotzdem bestaetigen".
	 * Nur fuer eine noch offene Anfrage, der Parameter allein bewirkt nichts.
	 */
	protected static function conflict_box() {
		// phpcs:disable WordPress.Security.NonceVerification -- zeigt nur an, der Knopf darunter traegt seinen Nonce.
		if ( ! isset( $_GET['ffbooking_notice'], $_GET['ffbooking_request_id'] ) || 'request_conflict' !== sanitize_key( wp_unslash( $_GET['ffbooking_notice'] ) ) ) {
			return;
		}
		$booking = FFBooking_Bookings::get( absint( wp_unslash( $_GET['ffbooking_request_id'] ) ) );
		// phpcs:enable
		if ( ! $booking || FFBooking_Bookings::STATUS_PENDING !== FFBooking_Bookings::current_state( $booking ) ) {
			return;
		}
		?>
		<div class="notice notice-warning" role="alert">
			<p><strong><?php echo esc_html( $booking['name'] . ', ' . FFBooking_Mailer::format_datetime( $booking['start_utc'] ) ); ?></strong><br>
			<?php esc_html_e( 'Your Google Calendar now has an entry at this time. You can still confirm the request.', 'fines-finest-booking' ); ?></p>
			<form method="post" action="<?php echo esc_url( admin_url( 'admin.php?page=ffbooking-bookings' ) ); ?>">
				<?php wp_nonce_field( 'ffbooking_confirm_request' ); ?>
				<input type="hidden" name="ffbooking_action" value="confirm_request">
				<input type="hidden" name="ffbooking_id" value="<?php echo (int) $booking['id']; ?>">
				<input type="hidden" name="ffbooking_force" value="1">
				<p><button type="submit" class="button button-primary"><?php esc_html_e( 'Confirm anyway', 'fines-finest-booking' ); ?></button></p>
			</form>
		</div>
		<?php
	}

	/**
	 * Knopf, mit dem WordPress unter 782 px eine Tabellenzeile aufklappt (wie in den Listen von WordPress).
	 * Das Aufklappen selbst erledigt common.js von WordPress.
	 */
	protected static function toggle_row_button() {
		?>
		<button type="button" class="toggle-row"><span class="screen-reader-text"><?php esc_html_e( 'Show more details', 'fines-finest-booking' ); ?></span></button>
		<?php
	}

	/**
	 * Seite: Termintypen.
	 */
	public static function page_event_types() {
		if ( self::tables_missing( __( 'Appointment types', 'fines-finest-booking' ) ) ) {
			return;
		}
		$edit_id = isset( $_GET['edit'] ) ? (int) $_GET['edit'] : 0; // phpcs:ignore WordPress.Security.NonceVerification
		$is_new  = isset( $_GET['new'] ); // phpcs:ignore WordPress.Security.NonceVerification

		if ( $edit_id || $is_new ) {
			self::render_event_form( $edit_id );
			return;
		}
		?>
		<div class="wrap ffb-admin">
			<h1><?php esc_html_e( 'Appointment types', 'fines-finest-booking' ); ?> <a href="<?php echo esc_url( admin_url( 'admin.php?page=ffbooking-event-types&new=1' ) ); ?>" class="page-title-action"><?php esc_html_e( 'Add new', 'fines-finest-booking' ); ?></a></h1>
			<?php self::notices(); ?>

			<?php
			// Wie bei den Buchungen: Unter 782 px klappt WordPress die Zeilen auf, Breiten stehen im CSS.
			$spalten = array(
				'shortcode' => __( 'Shortcode', 'fines-finest-booking' ),
				'duration'  => __( 'Duration', 'fines-finest-booking' ),
				'status'    => __( 'Status', 'fines-finest-booking' ),
				'action'    => __( 'Action', 'fines-finest-booking' ),
			);
			?>
			<table class="wp-list-table widefat fixed striped ffb-types-table">
				<thead>
					<tr>
						<th scope="col" class="column-primary ffb-col-title"><?php esc_html_e( 'Title', 'fines-finest-booking' ); ?></th>
						<?php foreach ( $spalten as $spalte => $titel ) : ?>
							<th scope="col" class="ffb-col-<?php echo esc_attr( $spalte ); ?>"><?php echo esc_html( $titel ); ?></th>
						<?php endforeach; ?>
					</tr>
				</thead>
				<tbody>
				<?php foreach ( FFBooking_Event_Types::all() as $event ) : ?>
					<tr>
						<td class="column-primary">
							<strong><a href="<?php echo esc_url( admin_url( 'admin.php?page=ffbooking-event-types&edit=' . $event['id'] ) ); ?>"><?php echo esc_html( $event['title'] ); ?></a></strong>
							<?php self::toggle_row_button(); ?>
						</td>
						<td data-colname="<?php echo esc_attr( $spalten['shortcode'] ); ?>"><code id="ffb-sc-<?php echo (int) $event['id']; ?>">[ffbooking event="<?php echo esc_html( $event['slug'] ); ?>"]</code> <button type="button" class="button button-small ffb-copy" data-ffb-copy="#ffb-sc-<?php echo (int) $event['id']; ?>"><?php esc_html_e( 'Copy', 'fines-finest-booking' ); ?></button></td>
						<td data-colname="<?php echo esc_attr( $spalten['duration'] ); ?>">
						<?php
						/* translators: %d: duration in minutes, abbreviated */
						echo esc_html( sprintf( __( '%d min', 'fines-finest-booking' ), (int) $event['duration'] ) );
						?>
						</td>
						<td data-colname="<?php echo esc_attr( $spalten['status'] ); ?>"><?php echo $event['active'] ? esc_html__( 'active', 'fines-finest-booking' ) : esc_html__( 'inactive', 'fines-finest-booking' ); ?><?php echo ! empty( $event['requires_approval'] ) ? '<br>' . esc_html__( 'on request', 'fines-finest-booking' ) : ''; ?></td>
						<td data-colname="<?php echo esc_attr( $spalten['action'] ); ?>">
							<a class="button button-small" href="<?php echo esc_url( admin_url( 'admin.php?page=ffbooking-event-types&edit=' . $event['id'] ) ); ?>"><?php esc_html_e( 'Edit', 'fines-finest-booking' ); ?></a>
							<a class="button button-small" href="<?php echo esc_url( wp_nonce_url( admin_url( 'admin.php?page=ffbooking-event-types&ffbooking_do=duplicate_event_type&id=' . $event['id'] ), 'ffbooking_duplicate_event_type' ) ); ?>"><?php esc_html_e( 'Duplicate', 'fines-finest-booking' ); ?></a>
							<a class="button button-small" href="<?php echo esc_url( wp_nonce_url( admin_url( 'admin.php?page=ffbooking-event-types&ffbooking_do=delete_event_type&id=' . $event['id'] ), 'ffbooking_delete_event_type' ) ); ?>" onclick="return confirm('<?php echo esc_js( __( 'Delete this appointment type? Past bookings are kept. If it still has upcoming appointments or open requests, it will not be deleted.', 'fines-finest-booking' ) ); ?>');"><?php esc_html_e( 'Delete', 'fines-finest-booking' ); ?></a>
						</td>
					</tr>
				<?php endforeach; ?>
				</tbody>
			</table>
		</div>
		<?php
	}

	/**
	 * Formular fuer einen Termintyp.
	 *
	 * @param int $id ID.
	 */
	protected static function render_event_form( $id ) {
		$event = $id ? FFBooking_Event_Types::get( $id ) : null;

		$defaults = array(
			'title'            => '',
			'slug'             => '',
			'description'      => '',
			'duration'         => 30,
			'slot_step'        => 30,
			'buffer_before'    => 0,
			'buffer_after'     => 15,
			'min_notice'       => 720,
			'max_days'         => 45,
			'daily_limit'      => 0,
			'location'         => 'meet',
			'location_note'    => '',
			'calendar_title'   => '',
			'calendar_buffers' => 0,
			'availability'     => FFBooking_Event_Types::normalize_availability( array() ),
			'blackouts'        => array(),
			'questions'        => array(),
			'active'           => 1,
			'sort_order'       => 0,
			'requires_approval' => 0,
			'hold_hours'        => FFBooking_Event_Types::DEFAULT_HOLD_HOURS,
		);

		$event = $event ? array_merge( $defaults, $event ) : $defaults;

		/* translators: default calendar title; keep the placeholders {termintyp} and {name} as they are */
		$default_title = __( '{termintyp} with {name}', 'fines-finest-booking' );
		?>
		<div class="wrap ffb-admin">
			<h1><?php echo $id ? esc_html__( 'Edit appointment type', 'fines-finest-booking' ) : esc_html__( 'New appointment type', 'fines-finest-booking' ); ?></h1>
			<?php self::notices(); ?>

			<form method="post" action="<?php echo esc_url( admin_url( 'admin.php?page=ffbooking-event-types' ) ); ?>">
				<?php wp_nonce_field( 'ffbooking_save_event_type' ); ?>
				<input type="hidden" name="ffbooking_action" value="save_event_type">
				<input type="hidden" name="ffbooking_id" value="<?php echo (int) $id; ?>">

				<table class="form-table" role="presentation">
					<tr>
						<th scope="row"><label for="ffb-title"><?php esc_html_e( 'Title', 'fines-finest-booking' ); ?></label></th>
						<td><input id="ffb-title" name="ffb[title]" type="text" class="regular-text" value="<?php echo esc_attr( $event['title'] ); ?>" required></td>
					</tr>
					<tr>
						<th scope="row"><label for="ffb-slug"><?php esc_html_e( 'Short name (slug)', 'fines-finest-booking' ); ?></label></th>
						<td>
							<input id="ffb-slug" name="ffb[slug]" type="text" class="regular-text" value="<?php echo esc_attr( $event['slug'] ); ?>">
							<p class="description"><?php esc_html_e( 'Used in the shortcode. Leave empty to generate it from the title.', 'fines-finest-booking' ); ?></p>
							<?php $old_slugs = $id ? FFBooking_Event_Types::aliases_for( $id ) : array(); ?>
							<?php if ( $old_slugs ) : ?>
								<p class="description">
									<?php esc_html_e( 'Former short names. Shortcodes with them keep working, no need to act:', 'fines-finest-booking' ); ?>
									<?php foreach ( $old_slugs as $i => $old_slug ) : ?>
										<?php echo $i ? ', ' : ''; ?><code><?php echo esc_html( $old_slug ); ?></code>
									<?php endforeach; ?>
								</p>
							<?php endif; ?>
						</td>
					</tr>
					<tr>
						<th scope="row"><label for="ffb-desc"><?php esc_html_e( 'Description', 'fines-finest-booking' ); ?></label></th>
						<td><textarea id="ffb-desc" name="ffb[description]" rows="4" class="large-text"><?php echo esc_textarea( $event['description'] ); ?></textarea></td>
					</tr>
					<tr>
						<th scope="row"><?php esc_html_e( 'Duration and start times', 'fines-finest-booking' ); ?></th>
						<td>
							<label><?php esc_html_e( 'Duration', 'fines-finest-booking' ); ?> <input name="ffb[duration]" type="number" min="5" step="5" value="<?php echo (int) $event['duration']; ?>" class="small-text" data-ffb-duration> <?php esc_html_e( 'min', 'fines-finest-booking' ); ?></label>
							&nbsp;&nbsp;
							<label><?php esc_html_e( 'Start times every', 'fines-finest-booking' ); ?> <input name="ffb[slot_step]" type="number" min="5" step="5" value="<?php echo (int) $event['slot_step']; ?>" class="small-text" data-ffb-step> <?php esc_html_e( 'min', 'fines-finest-booking' ); ?></label>
							<p class="description"><?php esc_html_e( 'Customers can start an appointment at these times. Shorter steps give more choice: 45 minutes with start times every 15 minutes offers both 11:00 and 11:15.', 'fines-finest-booking' ); ?></p>
							<p class="description ffb-step-preview" data-ffb-step-preview aria-live="polite"></p>
						</td>
					</tr>
					<tr>
						<th scope="row"><?php esc_html_e( 'Buffer', 'fines-finest-booking' ); ?></th>
						<td>
							<label><?php esc_html_e( 'before', 'fines-finest-booking' ); ?> <?php self::render_minutes_select( 'ffb[buffer_before]', (int) $event['buffer_before'] ); ?></label>
							&nbsp;&nbsp;
							<label><?php esc_html_e( 'after', 'fines-finest-booking' ); ?> <?php self::render_minutes_select( 'ffb[buffer_after]', (int) $event['buffer_after'] ); ?></label>
							<p class="description"><?php esc_html_e( 'The buffer before keeps preparation time free, the buffer after keeps follow-up time free. Between two bookings both add up.', 'fines-finest-booking' ); ?></p>
							<p><label><input name="ffb[calendar_buffers]" type="checkbox" value="1" <?php checked( ! empty( $event['calendar_buffers'] ) ); ?>> <?php esc_html_e( 'Enter the buffers in Google Calendar as blocked time', 'fines-finest-booking' ); ?></label></p>
							<p class="description"><?php esc_html_e( 'Creates two extra entries per booking, "Preparation" before and "Follow-up" after the appointment, marked as busy. They are deleted together with the appointment.', 'fines-finest-booking' ); ?></p>
						</td>
					</tr>
					<tr>
						<th scope="row"><?php esc_html_e( 'Time windows', 'fines-finest-booking' ); ?></th>
						<td>
							<p class="description" style="margin:0 0 1em;"><?php esc_html_e( 'When this appointment type can be booked. The business hours in the settings apply to all appointment types on top of this.', 'fines-finest-booking' ); ?></p>
							<?php $ffbooking_hours = self::business_hours(); ?>
							<p class="ffb-copy-hours">
								<button type="button" class="button" data-ffb-copy-hours="<?php echo esc_attr( wp_json_encode( $ffbooking_hours ) ); ?>" <?php disabled( empty( $ffbooking_hours ) ); ?>><?php esc_html_e( 'Copy business hours', 'fines-finest-booking' ); ?></button>
								<span class="description" data-ffb-copy-hours-status role="status">
								<?php
								if ( empty( $ffbooking_hours ) ) {
									echo wp_kses(
										sprintf(
											/* translators: %s: link "Times and limits" to the settings tab */
											__( 'No business hours are set yet. You can enter them under %s.', 'fines-finest-booking' ),
											'<a href="' . esc_url( admin_url( 'admin.php?page=ffbooking-settings#ffb-tab-limits' ) ) . '">' . esc_html__( 'Times and limits', 'fines-finest-booking' ) . '</a>'
										),
										array( 'a' => array( 'href' => array() ) )
									);
								} else {
									esc_html_e( 'Fills in the time windows below with the business hours from the settings. You can adjust them afterwards.', 'fines-finest-booking' );
								}
								?>
								</span>
							</p>
							<?php foreach ( self::weekdays() as $num => $label ) : ?>
								<p style="margin:0 0 .5em;">
									<label style="display:inline-block;width:110px;vertical-align:middle;"><?php echo esc_html( $label ); ?></label>
									<?php self::render_day_selects( 'day_' . $num, $event['availability'][ (string) $num ] ?? array() ); ?>
								</p>
							<?php endforeach; ?>
							<p class="description"><?php esc_html_e( 'Two windows per day are possible. Both fields set to "—" means: not bookable on this day.', 'fines-finest-booking' ); ?></p>
							<?php if ( (int) ffbooking_get_setting( 'hours_enforce' ) ) : ?>
								<p class="description" style="color:#996800;"><?php esc_html_e( 'Note: business hours are enforced in the settings. Anything outside of them is saved here but not offered.', 'fines-finest-booking' ); ?></p>
							<?php endif; ?>
						</td>
					</tr>
					<tr>
						<th scope="row"><?php esc_html_e( 'Limits', 'fines-finest-booking' ); ?></th>
						<td>
							<?php list( $ffbooking_nwert, $ffbooking_neinheit ) = self::split_duration( $event['min_notice'] ); ?>
							<label><?php esc_html_e( 'Minimum notice', 'fines-finest-booking' ); ?> <input name="ffb[min_notice]" type="number" min="0" value="<?php echo (int) $ffbooking_nwert; ?>" class="small-text"></label>
							<?php self::render_unit_select( 'min_notice_unit', $ffbooking_neinheit ); ?><br>
							<label><?php esc_html_e( 'Bookable up to', 'fines-finest-booking' ); ?> <input name="ffb[max_days]" type="number" min="1" value="<?php echo (int) $event['max_days']; ?>" class="small-text"> <?php esc_html_e( 'days ahead', 'fines-finest-booking' ); ?></label><br>
							<label><?php esc_html_e( 'At most', 'fines-finest-booking' ); ?> <input name="ffb[daily_limit]" type="number" min="0" value="<?php echo (int) $event['daily_limit']; ?>" class="small-text"> <?php esc_html_e( 'appointments of this type per day (0 = no limit)', 'fines-finest-booking' ); ?></label>
						</td>
					</tr>
					<tr>
						<th scope="row"><label for="ffb-caltitle"><?php esc_html_e( 'Title in calendar', 'fines-finest-booking' ); ?></label></th>
						<td>
							<input id="ffb-caltitle" name="ffb[calendar_title]" type="text" class="large-text" value="<?php echo esc_attr( $event['calendar_title'] ); ?>" placeholder="<?php echo esc_attr( $default_title ); ?>">
							<p class="description">
							<?php
							echo wp_kses(
								sprintf(
									/* translators: 1: list of placeholders, 2: default title */
									__( 'This is the title of the entry in your Google Calendar. Placeholders: %1$s. Leave empty for %2$s.', 'fines-finest-booking' ),
									'<code>{name}</code>, <code>{termintyp}</code>, <code>{quelle}</code>, <code>{datum}</code>, <code>{uhrzeit}</code>, <code>{email}</code>',
									'<code>' . esc_html( $default_title ) . '</code>'
								),
								array( 'code' => array() )
							);
							?>
							</p>
						</td>
					</tr>
					<tr>
						<th scope="row"><label for="ffb-blackouts"><?php esc_html_e( 'Blocked days', 'fines-finest-booking' ); ?></label></th>
						<td>
							<input id="ffb-blackouts" name="ffb[blackouts]" type="text" class="large-text" value="<?php echo esc_attr( implode( ', ', (array) $event['blackouts'] ) ); ?>" placeholder="2026-12-24, 2026-12-31">
							<p class="description"><?php esc_html_e( 'Single days in the format YYYY-MM-DD, separated by commas. For holidays, add an all-day event in your Google Calendar instead, it is taken into account automatically.', 'fines-finest-booking' ); ?></p>
						</td>
					</tr>
					<tr>
						<th scope="row"><?php esc_html_e( 'Location', 'fines-finest-booking' ); ?></th>
						<td>
							<select name="ffb[location]">
								<?php
								$locations = array(
									'meet'     => __( 'Google Meet (link is created automatically)', 'fines-finest-booking' ),
									'phone'    => __( 'Phone (I will call)', 'fines-finest-booking' ),
									'inperson' => __( 'In person', 'fines-finest-booking' ),
									'custom'   => __( 'Custom note', 'fines-finest-booking' ),
								);
								foreach ( $locations as $key => $label ) :
									?>
									<option value="<?php echo esc_attr( $key ); ?>" <?php selected( $event['location'], $key ); ?>><?php echo esc_html( $label ); ?></option>
								<?php endforeach; ?>
							</select>
							<p><input name="ffb[location_note]" type="text" class="regular-text" value="<?php echo esc_attr( $event['location_note'] ); ?>" placeholder="<?php esc_attr_e( 'Address or note', 'fines-finest-booking' ); ?>"></p>
						</td>
					</tr>
					<tr>
						<th scope="row"><label for="ffb-questions"><?php esc_html_e( 'Additional questions', 'fines-finest-booking' ); ?></label></th>
						<td>
							<textarea id="ffb-questions" name="ffb[questions]" rows="5" class="large-text" placeholder="<?php echo esc_attr( __( 'Your website | text', 'fines-finest-booking' ) . "\n" . __( 'What would you like to talk about? | textarea | required', 'fines-finest-booking' ) ); ?>"><?php echo esc_textarea( self::questions_to_string( $event['questions'] ) ); ?></textarea>
							<p class="description">
							<?php
							echo wp_kses(
								sprintf(
									/* translators: %s: example of the line format */
									__( 'One question per line: %s. Types: text, textarea, tel, url. Name and email are always asked.', 'fines-finest-booking' ),
									'<code>' . esc_html__( 'Label | type | required', 'fines-finest-booking' ) . '</code>'
								),
								array( 'code' => array() )
							);
							?>
							</p>
						</td>
					</tr>
					<tr>
						<th scope="row"><?php echo esc_html_x( 'Requests', 'setting of an appointment type', 'fines-finest-booking' ); ?></th>
						<td>
							<input type="hidden" name="ffb[approval_section]" value="1">
							<label><input type="checkbox" name="ffb[requires_approval]" value="1" data-ffb-approval aria-describedby="ffb-approval-help" <?php checked( ! empty( $event['requires_approval'] ) ); ?>> <?php esc_html_e( 'Confirm bookings first', 'fines-finest-booking' ); ?></label>
							<p class="description" id="ffb-approval-help"><?php esc_html_e( 'A booking is then only a request. The time is reserved, and you confirm or decline it by email or in the booking list.', 'fines-finest-booking' ); ?></p>
							<p>
								<label><?php esc_html_e( 'Time to decide', 'fines-finest-booking' ); ?> <input name="ffb[hold_hours]" type="number" min="1" max="<?php echo (int) FFBooking_Event_Types::MAX_HOLD_HOURS; ?>" value="<?php echo (int) $event['hold_hours']; ?>" class="small-text" aria-describedby="ffb-hold-help"> <?php esc_html_e( 'hrs.', 'fines-finest-booking' ); ?></label>
							</p>
							<p class="description" id="ffb-hold-help"><?php esc_html_e( 'If you do not decide in this time, the request expires: the person gets an email and the time is free again. It expires at the latest 12 hours before the appointment. If the appointment is less than 24 hours away, you have half of the remaining time.', 'fines-finest-booking' ); ?></p>
							<p class="description"><?php esc_html_e( 'Set the minimum notice above to a day or more, so that you have enough time to decide.', 'fines-finest-booking' ); ?></p>
							<p class="description"><?php esc_html_e( 'With this setting the person cannot reschedule the appointment, only cancel it. A change applies to new bookings only.', 'fines-finest-booking' ); ?></p>
						</td>
					</tr>
					<tr>
						<th scope="row"><?php esc_html_e( 'Status', 'fines-finest-booking' ); ?></th>
						<td>
							<label><input type="checkbox" name="ffb[active]" value="1" <?php checked( $event['active'], 1 ); ?>> <?php esc_html_e( 'Bookable', 'fines-finest-booking' ); ?></label>
							&nbsp;&nbsp;
							<label><?php esc_html_e( 'Order', 'fines-finest-booking' ); ?> <input name="ffb[sort_order]" type="number" value="<?php echo (int) $event['sort_order']; ?>" class="small-text"></label>
						</td>
					</tr>
					<tr>
						<th scope="row"><?php esc_html_e( 'Preview', 'fines-finest-booking' ); ?></th>
						<td>
							<div class="ffb-preview" data-ffb-preview>
								<p class="description"><?php esc_html_e( 'Free times of the next 14 days with the values in this form, even before saving. Business hours, buffers, minimum notice, blocked days, your Google Calendar and existing bookings are taken into account.', 'fines-finest-booking' ); ?></p>
								<div class="ffb-preview__list" data-ffb-preview-list aria-live="polite"></div>
								<p>
									<?php if ( $id ) : ?>
										<a class="button" href="<?php echo esc_url( self::preview_url( $id ) ); ?>" target="_blank" rel="noopener"><?php esc_html_e( 'View booking calendar', 'fines-finest-booking' ); ?></a>
										<span class="description"><?php esc_html_e( 'Opens a new tab with the booking calendar as visitors see it, in the saved state. Nothing can be booked there.', 'fines-finest-booking' ); ?></span>
									<?php else : ?>
										<span class="description"><?php esc_html_e( 'After the first save you can view the booking calendar here as visitors see it.', 'fines-finest-booking' ); ?></span>
									<?php endif; ?>
								</p>
							</div>
						</td>
					</tr>
				</table>

				<?php FFBooking_Mails_Admin::render_event_section( $event, (int) $id ); ?>

				<p class="submit">
					<?php submit_button( __( 'Save', 'fines-finest-booking' ), 'primary', 'submit', false ); ?>
					<a class="button button-secondary" style="margin-left:8px;" href="<?php echo esc_url( admin_url( 'admin.php?page=ffbooking-event-types' ) ); ?>"><?php echo esc_html_x( 'Cancel', 'abort editing', 'fines-finest-booking' ); ?></a>
				</p>
			</form>
		</div>
		<?php
	}

	/**
	 * Reiter "Ganztaegige Eintraege": Schalter, Suche, Filter, Liste mit Entscheidung je Eintrag.
	 *
	 * Dieselbe Ausgabe zeigt die Einladungsseite fuer Link 3. Dafuer kommen Adressen und der
	 * Formularschutz (dort ein HMAC-Token statt Nonce) als Zusammenhang mit.
	 *
	 * @param array $ctx Zusammenhang: invite (bool), base (Adresse fuer Suche und Seiten), get_hidden
	 *                   (versteckte Felder der Suche), post_url, post_fields (Funktion, gibt den
	 *                   Formularschutz aus), anchor, refresh_url (leer: kein Link "Neu aus Google laden").
	 */
	public static function render_allday_panel( $ctx = array() ) {
		$ctx = array_merge(
			array(
				'invite'      => false,
				'base'        => admin_url( 'admin.php' ),
				'get_hidden'  => array( 'page' => 'ffbooking-settings' ),
				'post_url'    => admin_url( 'admin.php?page=ffbooking-settings' ),
				'post_fields' => static function () {
					wp_nonce_field( 'ffbooking_save_allday' );
					echo '<input type="hidden" name="ffbooking_action" value="save_allday">';
				},
				'anchor'      => '#ffb-tab-allday',
				'refresh_url' => wp_nonce_url( admin_url( 'admin.php?page=ffbooking-settings&ffbooking_do=allday_refresh' ), 'ffbooking_allday_refresh' ),
			),
			(array) $ctx
		);
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- Nur Anzeige: Suche, Filter und Seite kommen aus der Adresse.
		$suche  = isset( $_GET['ffb_s'] ) ? sanitize_text_field( wp_unslash( $_GET['ffb_s'] ) ) : '';
		$filter = isset( $_GET['ffb_f'] ) ? sanitize_key( wp_unslash( $_GET['ffb_f'] ) ) : 'all';
		$filter = in_array( $filter, array( 'all', 'block', 'free' ), true ) ? $filter : 'all';
		$pro    = isset( $_GET['ffb_n'] ) ? absint( $_GET['ffb_n'] ) : 20;
		$seite  = isset( $_GET['ffb_p'] ) ? absint( $_GET['ffb_p'] ) : 1;
		// phpcs:enable

		$rules   = FFBooking_Allday::rules();
		$liste   = FFBooking_Allday::load_entries();
		$choices = FFBooking_Allday::choices();
		$treffer = FFBooking_Allday::filter_entries( $liste['entries'], $suche, $filter, $choices, $rules );
		$teil    = FFBooking_Allday::paginate( $treffer, $seite, $pro );
		$basis   = $ctx['base'];
		$params  = array_merge(
			$ctx['get_hidden'],
			array(
				'ffb_s' => $suche,
				'ffb_f' => $filter,
				'ffb_n' => $teil['per_page'],
			)
		);
		?>
		<div class="ffb-panel" data-ffb-panel="allday">
			<?php if ( ! $ctx['invite'] ) : ?>
			<h2 id="ffb-allday"><?php esc_html_e( 'All-day entries', 'fines-finest-booking' ); ?></h2>
			<p class="description" style="max-width:52em;"><?php esc_html_e( 'Google marks all-day entries as busy. A birthday then prevents bookings for the whole day. Here you decide which all-day entries prevent bookings. Entries with a time always prevent bookings at their time. Your Google Calendar stays as it is.', 'fines-finest-booking' ); ?></p>
			<?php endif; ?>

			<?php if ( $liste['unreadable'] ) : ?>
				<div class="notice notice-warning inline"><p>
				<?php
				if ( $ctx['invite'] ) {
					echo esc_html(
						sprintf(
							/* translators: 1: calendar names, comma separated, 2: email address of the connected Google account */
							__( 'For these calendars the plugin only sees when you are busy, not whether an entry is all-day: %1$s. They are shared with "See only free/busy". All-day entries in them therefore always prevent bookings. To change this, open Google Calendar with the account that owns the calendar, go to the settings of the calendar, and under "Share with specific people" set %2$s to "See all event details".', 'fines-finest-booking' ),
							implode( ', ', $liste['unreadable'] ),
							FFBooking_Google::connected_account()
						)
					);
				} else {
					echo esc_html(
						sprintf(
							/* translators: 1: calendar names, comma separated, 2: email address of the connected Google account */
							__( 'For these calendars the plugin only sees when you are busy, not whether an entry is all-day: %1$s. All-day entries in them therefore always prevent bookings. To change this, share the calendar in its Google account with %2$s and choose "See all event details". The instructions are in the Google Calendar tab.', 'fines-finest-booking' ),
							implode( ', ', $liste['unreadable'] ),
							FFBooking_Google::connected_account()
						)
					);
				}
				?>
				</p></div>
			<?php endif; ?>
			<?php foreach ( $liste['errors'] as $fehler ) : ?>
				<div class="notice notice-error inline"><p><?php echo esc_html( sprintf( /* translators: %s: calendar name and error message */ __( 'Could not be loaded: %s', 'fines-finest-booking' ), $fehler ) ); ?></p></div>
			<?php endforeach; ?>

			<form method="get" action="<?php echo esc_url( $basis . $ctx['anchor'] ); ?>" class="ffb-allday-filter" style="display:flex;flex-wrap:wrap;gap:.5em 1em;align-items:center;margin:1em 0;">
				<?php foreach ( $ctx['get_hidden'] as $ffbooking_feld => $ffbooking_wert ) : ?>
					<input type="hidden" name="<?php echo esc_attr( $ffbooking_feld ); ?>" value="<?php echo esc_attr( $ffbooking_wert ); ?>">
				<?php endforeach; ?>
				<label><span class="screen-reader-text"><?php esc_html_e( 'Search by title', 'fines-finest-booking' ); ?></span>
					<input type="search" name="ffb_s" value="<?php echo esc_attr( $suche ); ?>" placeholder="<?php esc_attr_e( 'Search by title', 'fines-finest-booking' ); ?>">
				</label>
				<label><?php esc_html_e( 'Show', 'fines-finest-booking' ); ?>
					<select name="ffb_f">
						<option value="all" <?php selected( $filter, 'all' ); ?>><?php esc_html_e( 'all', 'fines-finest-booking' ); ?></option>
						<option value="block" <?php selected( $filter, 'block' ); ?>><?php esc_html_e( 'only "yes"', 'fines-finest-booking' ); ?></option>
						<option value="free" <?php selected( $filter, 'free' ); ?>><?php esc_html_e( 'only "no"', 'fines-finest-booking' ); ?></option>
					</select>
				</label>
				<label><?php esc_html_e( 'Per page', 'fines-finest-booking' ); ?>
					<select name="ffb_n">
						<?php foreach ( FFBooking_Allday::PER_PAGE as $ffbooking_n ) : ?>
							<option value="<?php echo (int) $ffbooking_n; ?>" <?php selected( $teil['per_page'], $ffbooking_n ); ?>><?php echo (int) $ffbooking_n; ?></option>
						<?php endforeach; ?>
					</select>
				</label>
				<button type="submit" class="button"><?php esc_html_e( 'Apply', 'fines-finest-booking' ); ?></button>
				<?php if ( '' !== $ctx['refresh_url'] ) : ?>
					<a class="button-link" href="<?php echo esc_url( $ctx['refresh_url'] ); ?>"><?php esc_html_e( 'Reload from Google', 'fines-finest-booking' ); ?></a>
				<?php endif; ?>
			</form>

			<form method="post" action="<?php echo esc_url( $ctx['post_url'] ); ?>">
				<?php call_user_func( $ctx['post_fields'] ); ?>
				<?php foreach ( array( 'ffb_s' => $suche, 'ffb_f' => $filter, 'ffb_n' => $teil['per_page'], 'ffb_p' => $teil['page'] ) as $ffbooking_feld => $ffbooking_wert ) : ?>
					<input type="hidden" name="<?php echo esc_attr( $ffbooking_feld ); ?>" value="<?php echo esc_attr( $ffbooking_wert ); ?>">
				<?php endforeach; ?>

				<h3><?php esc_html_e( 'Default setting', 'fines-finest-booking' ); ?></h3>
				<p class="description"><?php esc_html_e( 'Applies to all all-day entries that you do not change individually below.', 'fines-finest-booking' ); ?></p>
				<?php
				$ffbooking_ausnahmen = FFBooking_Allday::exceptions_by_type( $liste['entries'], $choices );
				$ffbooking_regeln    = array(
					'recurring' => array(
						'name'  => 'ffb_allday_recurring',
						'label' => __( 'Recurring all-day entries prevent bookings', 'fines-finest-booking' ),
						'help'  => __( 'For example birthdays that repeat every year in Google. Untick this and bookings are possible on these days.', 'fines-finest-booking' ),
					),
					'single'    => array(
						'name'  => 'ffb_allday_single',
						'label' => __( 'One-time all-day entries prevent bookings', 'fines-finest-booking' ),
						'help'  => __( 'For example a holiday or a day off, also over several days. Untick this and bookings are possible on these days.', 'fines-finest-booking' ),
					),
				);
				?>
				<div class="ffb-allday-rules">
				<?php foreach ( $ffbooking_regeln as $ffbooking_art => $ffbooking_r ) : ?>
					<p><label><input type="checkbox" class="ffb-allday-rule" data-ffb-type="<?php echo esc_attr( $ffbooking_art ); ?>" name="<?php echo esc_attr( $ffbooking_r['name'] ); ?>" value="1" <?php checked( $rules[ $ffbooking_art ] ); ?>> <strong><?php echo esc_html( $ffbooking_r['label'] ); ?></strong></label><br>
					<span class="description"><?php echo esc_html( $ffbooking_r['help'] ); ?></span></p>
					<div class="notice notice-info inline ffb-allday-exceptions" data-ffb-type="<?php echo esc_attr( $ffbooking_art ); ?>" data-ffb-list="<?php echo esc_attr( wp_json_encode( $ffbooking_ausnahmen[ $ffbooking_art ] ) ); ?>" hidden>
						<p class="ffb-allday-exceptions-text"></p>
						<p><label><input type="checkbox" class="ffb-allday-reset" name="ffb_allday_reset[<?php echo esc_attr( $ffbooking_art ); ?>]" value="1"> <?php esc_html_e( 'Also set individually changed entries to the default setting', 'fines-finest-booking' ); ?></label></p>
					</div>
				<?php endforeach; ?>
				</div>

				<h3><?php esc_html_e( 'Individual all-day entries', 'fines-finest-booking' ); ?></h3>
				<p class="description" style="max-width:52em;"><?php esc_html_e( 'Here are all all-day entries from today onwards. Next to each one you see whether it prevents bookings. If that does not fit, change it. For birthdays and other recurring entries your choice applies to every year.', 'fines-finest-booking' ); ?></p>

				<?php if ( ! $liste['entries'] ) : ?>
					<p><?php esc_html_e( 'No all-day entries from today onwards in the checked calendars.', 'fines-finest-booking' ); ?></p>
				<?php elseif ( ! $teil['items'] ) : ?>
					<p><?php esc_html_e( 'No entries match the search or filter.', 'fines-finest-booking' ); ?></p>
				<?php else : ?>
					<p class="description">
					<?php
					echo esc_html(
						sprintf(
							/* translators: 1: number of entries shown by the filter, 2: number of all entries */
							_n( '%1$d entry of %2$d', '%1$d entries of %2$d', $teil['total'], 'fines-finest-booking' ),
							$teil['total'],
							count( $liste['entries'] )
						)
					);
					?>
					</p>
					<table class="wp-list-table widefat striped ffb-allday-table">
						<thead><tr>
							<th><?php esc_html_e( 'Date', 'fines-finest-booking' ); ?></th>
							<th><?php esc_html_e( 'Title', 'fines-finest-booking' ); ?></th>
							<th><?php esc_html_e( 'Calendar', 'fines-finest-booking' ); ?></th>
							<th><?php esc_html_e( 'Prevent bookings?', 'fines-finest-booking' ); ?></th>
						</tr></thead>
						<tbody>
						<?php foreach ( $teil['items'] as $ffbooking_e ) : ?>
							<?php
							$ffbooking_sperrt = FFBooking_Allday::entry_blocks( $ffbooking_e, $choices, $rules );
							$ffbooking_regel  = FFBooking_Allday::entry_default( $ffbooking_e, $rules );
							$ffbooking_ts     = strtotime( $ffbooking_e['next'] . ' 12:00:00' );
							$ffbooking_info   = array();
							if ( $ffbooking_e['rule'] ) {
								$ffbooking_info[] = $ffbooking_e['rule'];
							}
							if ( $ffbooking_e['days'] > 1 ) {
								/* translators: %d: number of days */
								$ffbooking_info[] = sprintf( _n( '%d day', '%d days', $ffbooking_e['days'], 'fines-finest-booking' ), $ffbooking_e['days'] );
							}
							?>
							<tr class="ffb-allday-row" data-ffb-type="<?php echo ! empty( $ffbooking_e['recurring'] ) ? 'recurring' : 'single'; ?>" data-ffb-key="<?php echo esc_attr( $ffbooking_e['key'] ); ?>" data-ffb-title="<?php echo esc_attr( $ffbooking_e['title'] ); ?>">
								<td><?php echo esc_html( $ffbooking_ts ? wp_date( get_option( 'date_format' ), $ffbooking_ts ) : $ffbooking_e['next'] ); ?>
									<?php if ( $ffbooking_info ) : ?><br><span class="description"><?php echo esc_html( implode( ', ', $ffbooking_info ) ); ?></span><?php endif; ?>
								</td>
								<td><?php echo esc_html( $ffbooking_e['title'] ); ?></td>
								<td><?php echo esc_html( $ffbooking_e['calendar_nm'] ); ?></td>
								<td>
									<?php if ( $ffbooking_e['transparent'] ) : ?>
										<?php esc_html_e( 'No. Marked as available in Google.', 'fines-finest-booking' ); ?>
									<?php else : ?>
										<fieldset>
											<legend class="screen-reader-text"><?php echo esc_html( $ffbooking_e['title'] ); ?></legend>
											<input type="hidden" name="ffb_allday_shown[<?php echo esc_attr( $ffbooking_e['key'] ); ?>]" value="<?php echo $ffbooking_sperrt ? 'block' : 'free'; ?>">
											<label style="margin-right:1em;"><input type="radio" name="ffb_allday[<?php echo esc_attr( $ffbooking_e['key'] ); ?>]" value="block" <?php checked( $ffbooking_sperrt ); ?>> <?php echo esc_html_x( 'yes', 'prevent bookings', 'fines-finest-booking' ); ?></label>
											<label><input type="radio" name="ffb_allday[<?php echo esc_attr( $ffbooking_e['key'] ); ?>]" value="free" <?php checked( ! $ffbooking_sperrt ); ?>> <?php echo esc_html_x( 'no', 'prevent bookings', 'fines-finest-booking' ); ?></label>
											<span class="description ffb-allday-marker" <?php echo $ffbooking_sperrt !== $ffbooking_regel ? '' : 'hidden'; ?>><br><?php esc_html_e( 'Changed by you, different from the default setting.', 'fines-finest-booking' ); ?></span>
										</fieldset>
									<?php endif; ?>
								</td>
							</tr>
						<?php endforeach; ?>
						</tbody>
					</table>

					<?php if ( $teil['pages'] > 1 ) : ?>
						<p class="ffb-allday-pages">
							<?php for ( $ffbooking_i = 1; $ffbooking_i <= $teil['pages']; $ffbooking_i++ ) : ?>
								<?php if ( $ffbooking_i === $teil['page'] ) : ?>
									<strong class="button button-small disabled" aria-current="page"><?php echo (int) $ffbooking_i; ?></strong>
								<?php else : ?>
									<a class="button button-small" href="<?php echo esc_url( add_query_arg( array_merge( $params, array( 'ffb_p' => $ffbooking_i ) ), $basis ) . $ctx['anchor'] ); ?>"><?php echo (int) $ffbooking_i; ?></a>
								<?php endif; ?>
							<?php endfor; ?>
						</p>
					<?php endif; ?>
				<?php endif; ?>

				<?php if ( $ctx['invite'] ) : ?>
					<p class="ffb-setup__actions"><button type="submit" class="button button-primary" name="ffb-allday-save" value="1"><?php esc_html_e( 'Save', 'fines-finest-booking' ); ?></button></p>
				<?php else : ?>
					<?php submit_button( __( 'Save', 'fines-finest-booking' ), 'primary', 'ffb-allday-save' ); ?>
				<?php endif; ?>
				<p class="description">
				<?php
				if ( $ctx['invite'] ) {
					/* translators: %s: date and time the list was loaded */
					$ffbooking_geladen = __( 'List loaded from Google at %s. Changes in Google show up here after at most ten minutes.', 'fines-finest-booking' );
				} else {
					/* translators: %s: date and time the list was loaded */
					$ffbooking_geladen = __( 'List loaded from Google at %s. Changes in Google show up here after at most ten minutes or with "Reload from Google".', 'fines-finest-booking' );
				}
				echo esc_html( sprintf( $ffbooking_geladen, wp_date( get_option( 'time_format' ), (int) $liste['loaded'] ) ) );
				?>
				</p>
			</form>
		</div>
		<?php
	}

	/**
	 * Seite: Einstellungen.
	 */
	public static function page_settings() {
		$connected = FFBooking_Google::is_connected();
		$auth_url  = FFBooking_Google::auth_url();
		$log       = get_option( 'ffbooking_google_log', array() );
		?>
		<div class="wrap ffb-admin">
			<h1><?php esc_html_e( 'Settings', 'fines-finest-booking' ); ?></h1>
			<?php self::notices(); ?>
			<?php self::render_status_box(); ?>

			<?php
			// Reiter. Ohne JavaScript bleibt die Leiste verborgen und alle Abschnitte stehen untereinander.
			$ffbooking_tabs = array(
				'google'  => __( 'Google Calendar', 'fines-finest-booking' ),
				'limits'  => __( 'Times and limits', 'fines-finest-booking' ),
				'mails'   => __( 'Emails', 'fines-finest-booking' ),
				'brevo'   => 'Brevo',
				'privacy' => __( 'Privacy', 'fines-finest-booking' ),
				'design'  => __( 'Design', 'fines-finest-booking' ),
			);
			if ( $connected ) {
				// Eigener Reiter nach Google, damit die lange Liste die Einstellungen nicht ueberlaedt.
				$ffbooking_tabs = array_slice( $ffbooking_tabs, 0, 1, true ) + array( 'allday' => __( 'All-day entries', 'fines-finest-booking' ) ) + array_slice( $ffbooking_tabs, 1, null, true );
			}
			$ffbooking_tabs['invite'] = __( 'Setup by link', 'fines-finest-booking' );
			if ( ! empty( $log ) ) {
				$ffbooking_tabs['log'] = __( 'Recent errors', 'fines-finest-booking' );
			}
			$ffbooking_tabs['about'] = __( 'About & feedback', 'fines-finest-booking' ); // Immer der letzte Reiter.
			?>
			<nav class="nav-tab-wrapper ffb-tabs" aria-label="<?php esc_attr_e( 'Settings sections', 'fines-finest-booking' ); ?>" hidden>
				<?php foreach ( $ffbooking_tabs as $ffbooking_key => $ffbooking_label ) : ?>
					<a class="nav-tab" href="#ffb-tab-<?php echo esc_attr( $ffbooking_key ); ?>" data-ffb-tab="<?php echo esc_attr( $ffbooking_key ); ?>"><?php echo esc_html( $ffbooking_label ); ?></a>
				<?php endforeach; ?>
			</nav>

			<div class="ffb-panel" data-ffb-panel="google">
			<h2 id="ffb-google"><?php esc_html_e( 'Google Calendar', 'fines-finest-booking' ); ?></h2>
			<?php FFBooking_Google_Wizard::render_problem(); ?>
			<?php FFBooking_Google_Wizard::render( $connected ); ?>
			<table class="form-table" role="presentation">
				<tr>
					<th scope="row"><?php esc_html_e( 'Status', 'fines-finest-booking' ); ?></th>
					<td>
						<?php
						$ffbooking_stoerung = $connected ? FFBooking_Google_Alert::visible() : null;
						if ( ! $ffbooking_stoerung && $connected && FFBooking_Google_Check::problem() ) {
							// Gemerktes Problem aus 1.4.0 ohne Vorfall, etwa direkt nach dem Update.
							$ffbooking_stoerung = array(
								'kind'  => (string) get_option( FFBooking_Google_Check::PROBLEM_OPTION, '' ),
								'since' => 0,
							);
						}
						?>
						<?php if ( $connected && $ffbooking_stoerung ) : ?>
							<p><span class="ffb-dot ffb-dot--error"></span>
							<strong>
							<?php
							if ( $ffbooking_stoerung['since'] ) {
								/* translators: %s: date and time when the problem began */
								echo esc_html( sprintf( __( 'Interrupted since %s', 'fines-finest-booking' ), FFBooking_Google_Alert::format_time( $ffbooking_stoerung['since'] ) ) );
							} else {
								esc_html_e( 'Interrupted', 'fines-finest-booking' );
							}
							?>
							</strong>
							<?php
							if ( FFBooking_Google::connected_account() ) {
								/* translators: %s: email address of the connected Google account */
								echo esc_html( sprintf( __( '(account %s)', 'fines-finest-booking' ), FFBooking_Google::connected_account() ) );
							}
							?>
							</p>
							<p class="description"><?php esc_html_e( 'Disconnect, then connect with Google again. Bookings that already exist stay.', 'fines-finest-booking' ); ?></p>
							<a class="button" href="<?php echo esc_url( wp_nonce_url( admin_url( 'admin.php?page=ffbooking-settings&ffbooking_do=disconnect' ), 'ffbooking_disconnect' ) ); ?>"><?php esc_html_e( 'Disconnect', 'fines-finest-booking' ); ?></a>
						<?php elseif ( $connected ) : ?>
							<p><span class="ffb-dot ffb-dot--on"></span>
							<?php
							if ( FFBooking_Google::connected_account() ) {
								echo wp_kses(
									sprintf(
										/* translators: %s: email address of the connected Google account */
										__( 'Connected as %s', 'fines-finest-booking' ),
										'<code>' . esc_html( FFBooking_Google::connected_account() ) . '</code>'
									),
									array( 'code' => array() )
								);
							} else {
								esc_html_e( 'Connected', 'fines-finest-booking' );
							}
							?>
							</p>
							<a class="button" href="<?php echo esc_url( wp_nonce_url( admin_url( 'admin.php?page=ffbooking-settings&ffbooking_do=disconnect' ), 'ffbooking_disconnect' ) ); ?>"><?php esc_html_e( 'Disconnect', 'fines-finest-booking' ); ?></a>
						<?php elseif ( $auth_url ) : ?>
							<p><span class="ffb-dot"></span> <?php esc_html_e( 'Not connected', 'fines-finest-booking' ); ?></p>
							<a class="button button-primary" href="<?php echo esc_url( $auth_url ); ?>"><?php esc_html_e( 'Connect with Google', 'fines-finest-booking' ); ?></a>
						<?php else : ?>
							<p><span class="ffb-dot"></span> <?php esc_html_e( 'Enter the client ID and client secret first and save.', 'fines-finest-booking' ); ?></p>
						<?php endif; ?>
					</td>
				</tr>
				<tr>
					<th scope="row"><?php esc_html_e( 'Redirect URI', 'fines-finest-booking' ); ?></th>
					<td>
						<code id="ffb-redirect"><?php echo esc_html( FFBooking_Google::redirect_uri() ); ?></code>
						<button type="button" class="button button-small ffb-copy" data-ffb-copy="#ffb-redirect"><?php esc_html_e( 'Copy', 'fines-finest-booking' ); ?></button>
						<p class="description">
						<?php
						echo wp_kses(
							sprintf(
								/* translators: %s: "www" in code formatting */
								__( 'Exactly this address must be entered in the Google Cloud Console as an authorised redirect URI. A missing %s is enough to break it.', 'fines-finest-booking' ),
								'<code>www</code>'
							),
							array( 'code' => array() )
						);
						?>
						</p>
					</td>
				</tr>
			</table>
			</div>

			<form method="post" action="<?php echo esc_url( admin_url( 'admin.php?page=ffbooking-settings' ) ); ?>">
				<?php wp_nonce_field( 'ffbooking_save_settings' ); ?>
				<input type="hidden" name="ffbooking_action" value="save_settings">

				<div class="ffb-panel" data-ffb-panel="google">

				<table class="form-table" role="presentation">
					<tr>
						<th scope="row"><label for="ffb-cid"><?php esc_html_e( 'Client ID', 'fines-finest-booking' ); ?></label></th>
						<td><input id="ffb-cid" name="ffb[google_client_id]" type="text" class="large-text" value="<?php echo esc_attr( ffbooking_get_setting( 'google_client_id' ) ); ?>"></td>
					</tr>
					<tr>
						<th scope="row"><label for="ffb-cs"><?php esc_html_e( 'Client secret', 'fines-finest-booking' ); ?></label></th>
						<td><?php self::render_secret_field( 'ffb-cs', 'google_client_secret' ); ?></td>
					</tr>
					<?php
					$ffbooking_kalender = $connected ? FFBooking_Google::get_calendars() : null;
					$ffbooking_ziel     = (string) ffbooking_get_setting( 'google_calendar_id', 'primary' );
					$ffbooking_busy_ids = array_filter( array_map( 'trim', preg_split( '/[\s,;]+/', (string) ffbooking_get_setting( 'google_busy_calendars' ) ) ) );
					?>
					<tr>
						<th scope="row"><label for="ffb-calid"><?php esc_html_e( 'Target calendar', 'fines-finest-booking' ); ?></label></th>
						<td>
							<?php if ( is_array( $ffbooking_kalender ) && $ffbooking_kalender ) : ?>
								<select id="ffb-calid" name="ffb[google_calendar_id]">
									<option value="primary" <?php selected( $ffbooking_ziel, 'primary' ); ?>><?php esc_html_e( 'Primary calendar', 'fines-finest-booking' ); ?></option>
									<?php
									foreach ( $ffbooking_kalender as $ffbooking_id => $ffbooking_cal ) :
										if ( ! $ffbooking_cal['schreiben'] || $ffbooking_cal['primaer'] ) {
											continue;
										}
										?>
										<option value="<?php echo esc_attr( $ffbooking_id ); ?>" <?php selected( $ffbooking_ziel, $ffbooking_id ); ?>><?php echo esc_html( $ffbooking_cal['name'] ); ?></option>
									<?php endforeach; ?>
								</select>
								<p class="description"><?php esc_html_e( 'Booked appointments go here. Only calendars you can write to are offered.', 'fines-finest-booking' ); ?></p>
							<?php else : ?>
								<input id="ffb-calid" name="ffb[google_calendar_id]" type="text" class="regular-text" value="<?php echo esc_attr( $ffbooking_ziel ); ?>">
								<p class="description">
								<?php
								echo wp_kses(
									sprintf(
										/* translators: %s: the word "primary" in code formatting */
										__( '%s is your primary calendar. After connecting you can choose here.', 'fines-finest-booking' ),
										'<code>primary</code>'
									),
									array( 'code' => array() )
								);
								?>
								</p>
							<?php endif; ?>
						</td>
					</tr>
					<tr>
						<th scope="row"><?php esc_html_e( 'Also check these calendars', 'fines-finest-booking' ); ?></th>
						<td>
							<input type="hidden" name="ffb[google_busy_calendars_vorhanden]" value="1">
							<?php if ( is_array( $ffbooking_kalender ) && $ffbooking_kalender ) : ?>
								<?php foreach ( $ffbooking_kalender as $ffbooking_id => $ffbooking_cal ) : ?>
									<?php
									if ( $ffbooking_cal['primaer'] ) {
										continue;
									}
									?>
									<p style="margin:0 0 .4em;">
										<label>
											<input type="checkbox" name="ffb[google_busy_calendars][]" value="<?php echo esc_attr( $ffbooking_id ); ?>" <?php checked( in_array( (string) $ffbooking_id, $ffbooking_busy_ids, true ) ); ?>>
											<?php echo esc_html( $ffbooking_cal['name'] ); ?>
											<span style="color:#787c82;">&nbsp;<?php echo esc_html( $ffbooking_id ); ?></span>
										</label>
									</p>
								<?php endforeach; ?>
								<p class="description"><?php esc_html_e( 'These calendars additionally block slots, nothing is written to them. The target calendar is always checked.', 'fines-finest-booking' ); ?></p>
								<?php
								$ffbooking_fehlend = array_diff( $ffbooking_busy_ids, array_map( 'strval', array_keys( $ffbooking_kalender ) ) );
								if ( $ffbooking_fehlend ) :
									?>
									<p class="description" style="color:#b32d2e;">
									<?php
									echo wp_kses(
										sprintf(
											/* translators: %s: calendar IDs, comma separated */
											__( 'Configured but not visible to this Google account: %s', 'fines-finest-booking' ),
											'<code>' . esc_html( implode( ', ', $ffbooking_fehlend ) ) . '</code>'
										),
										array( 'code' => array() )
									);
									echo '<br>';
									echo wp_kses(
										sprintf(
											/* translators: 1: the word "nothing" in bold, 2: email address of the connected Google account */
											__( 'These calendars block %1$s. To make them count, share them in the other Google account with %2$s, at least with "See only free/busy". They then appear in this list.', 'fines-finest-booking' ),
											'<strong>' . esc_html__( 'nothing', 'fines-finest-booking' ) . '</strong>',
											'<code>' . esc_html( FFBooking_Google::connected_account() ) . '</code>'
										),
										array(
											'strong' => array(),
											'code'   => array(),
										)
									);
									?>
									</p>
								<?php endif; ?>
							<?php elseif ( is_wp_error( $ffbooking_kalender ) ) : ?>
								<input name="ffb[google_busy_calendars]" type="text" class="large-text" value="<?php echo esc_attr( implode( ', ', $ffbooking_busy_ids ) ); ?>">
								<p class="description" style="color:#b32d2e;">
								<?php
								echo wp_kses(
									sprintf(
										/* translators: %s: error message */
										__( 'The calendar list could not be loaded: %s', 'fines-finest-booking' ),
										'<code>' . esc_html( $ffbooking_kalender->get_error_message() ) . '</code>'
									),
									array( 'code' => array() )
								);
								?>
								</p>
							<?php else : ?>
								<input name="ffb[google_busy_calendars]" type="text" class="large-text" value="<?php echo esc_attr( implode( ', ', $ffbooking_busy_ids ) ); ?>">
								<p class="description"><?php esc_html_e( 'After connecting you can tick the calendars here.', 'fines-finest-booking' ); ?></p>
							<?php endif; ?>
							<?php if ( $connected ) : ?>
								<details class="ffb-private-cal" style="margin-top:.8em;max-width:46em;">
									<summary><?php esc_html_e( 'Add a private calendar from another Google account', 'fines-finest-booking' ); ?></summary>
									<ol style="margin:.5em 0 .5em 1.5em;">
										<li><?php esc_html_e( 'Open Google Calendar in the private account. Go to Settings and click the calendar on the left.', 'fines-finest-booking' ); ?></li>
										<li>
										<?php
										echo wp_kses(
											sprintf(
												/* translators: %s: email address of the connected Google account */
												__( 'Under "Share with specific people", add %s.', 'fines-finest-booking' ),
												'<code>' . esc_html( FFBooking_Google::connected_account() ) . '</code>'
											),
											array( 'code' => array() )
										);
										?>
										</li>
										<li><?php esc_html_e( 'Choose "See all event details". Then you can decide all-day entries such as birthdays in the tab "All-day entries". "See only free/busy" works too, but then every all-day entry prevents bookings.', 'fines-finest-booking' ); ?></li>
										<li><?php esc_html_e( 'Reload the calendar list. The calendar then appears here. Tick it and save.', 'fines-finest-booking' ); ?></li>
									</ol>
									<p><a class="button button-small" href="<?php echo esc_url( wp_nonce_url( admin_url( 'admin.php?page=ffbooking-settings&ffbooking_do=calendars_refresh' ), 'ffbooking_calendars_refresh' ) ); ?>"><?php esc_html_e( 'Reload calendar list', 'fines-finest-booking' ); ?></a></p>
								</details>
							<?php endif; ?>
						</td>
					</tr>
				</table>
				</div>

				<div class="ffb-panel" data-ffb-panel="limits">
				<h2><?php esc_html_e( 'Limits for all appointment types', 'fines-finest-booking' ); ?></h2>
				<p class="description" style="max-width:46em;"><?php esc_html_e( 'These values apply in addition to the settings of the individual appointment types and can only restrict further, never extend. No appointment type can override them.', 'fines-finest-booking' ); ?></p>
				<p class="description" style="max-width:46em;"><?php esc_html_e( 'In each appointment type, the button "Copy business hours" takes over these times as its time windows with one click.', 'fines-finest-booking' ); ?></p>
				<table class="form-table" role="presentation">
					<tr>
						<th scope="row"><?php esc_html_e( 'Business hours', 'fines-finest-booking' ); ?></th>
						<td>
							<label><input type="checkbox" name="ffb[hours_enforce]" value="1" <?php checked( (int) ffbooking_get_setting( 'hours_enforce' ), 1 ); ?>> <?php esc_html_e( 'Enforce business hours', 'fines-finest-booking' ); ?></label>
							<p class="description"><?php esc_html_e( 'If unticked, only the time windows of the individual appointment types apply.', 'fines-finest-booking' ); ?></p>
							<div style="margin-top:1em;">
							<?php foreach ( self::weekdays() as $ffbooking_num => $ffbooking_label ) : ?>
								<p style="margin:0 0 .5em;">
									<label style="display:inline-block;width:110px;vertical-align:middle;"><?php echo esc_html( $ffbooking_label ); ?></label>
									<?php self::render_day_selects( 'hours_' . $ffbooking_num, self::parse_windows( ffbooking_get_setting( 'hours_' . $ffbooking_num, '' ) ) ); ?>
								</p>
							<?php endforeach; ?>
							</div>
							<p class="description">
							<?php
							echo wp_kses(
								sprintf(
									/* translators: %s: the sentence "Both fields set to — blocks the whole weekday" in bold */
									__( 'Two windows per day are possible, for example morning and afternoon. %s as soon as the box above is ticked. Incomplete or reversed pairs are discarded.', 'fines-finest-booking' ),
									'<strong>' . esc_html__( 'Both fields set to "—" block the whole weekday', 'fines-finest-booking' ) . '</strong>'
								),
								array( 'strong' => array() )
							);
							?>
							</p>
						</td>
					</tr>
					<tr>
						<th scope="row"><label for="ffb-globalnotice"><?php esc_html_e( 'Minimum notice', 'fines-finest-booking' ); ?></label></th>
						<td>
							<?php list( $ffbooking_wert, $ffbooking_einheit ) = self::split_duration( ffbooking_get_setting( 'global_min_notice' ) ); ?>
							<input id="ffb-globalnotice" name="ffb[global_min_notice]" type="number" min="0" class="small-text" value="<?php echo (int) $ffbooking_wert; ?>">
							<?php self::render_unit_select( 'global_min_notice_unit', $ffbooking_einheit ); ?>
							<p class="description"><?php esc_html_e( 'Lower limit for all appointment types. If an appointment type has a longer notice period, the longer one applies. 0 means no additional limit. Example: 2 days prevents bookings for the next 48 hours.', 'fines-finest-booking' ); ?></p>
						</td>
					</tr>
					<tr>
						<th scope="row"><label for="ffb-globalblackouts"><?php esc_html_e( 'Blocked days', 'fines-finest-booking' ); ?></label></th>
						<td>
							<input id="ffb-globalblackouts" name="ffb[global_blackouts]" type="text" class="large-text" value="<?php echo esc_attr( ffbooking_get_setting( 'global_blackouts', '' ) ); ?>" placeholder="2026-12-24, 2026-12-25, 2026-12-31">
							<p class="description"><?php esc_html_e( 'Applies to all appointment types, format YYYY-MM-DD. For holidays an all-day event in your Google Calendar is enough, it blocks automatically.', 'fines-finest-booking' ); ?></p>
						</td>
					</tr>
				</table>
				</div>

				<div class="ffb-panel" data-ffb-panel="mails">
				<h2 id="ffb-mails"><?php esc_html_e( 'Emails', 'fines-finest-booking' ); ?>
					<?php
					self::hint(
						'<p>' . wp_kses(
							sprintf(
								/* translators: %s: the function name wp_mail() in code formatting */
								__( 'WordPress sends emails through the %s function. Many hosts deliver them unreliably because the web server is not authorised as a sender for your domain. The result: confirmations land in spam or not at all.', 'fines-finest-booking' ),
								'<code>wp_mail()</code>'
							),
							array( 'code' => array() )
						) . '</p><p>' . esc_html__( 'The solution is an SMTP plugin that routes sending through an email service, for example Brevo. Use the test button below before you make the booking widget public.', 'fines-finest-booking' ) . '</p>',
						__( 'Why emails often do not arrive', 'fines-finest-booking' )
					);
					?>
				</h2>
				<table class="form-table" role="presentation">
					<tr>
						<th scope="row"><label for="ffb-notify"><?php esc_html_e( 'Notification to', 'fines-finest-booking' ); ?></label></th>
						<td>
							<input id="ffb-notify" name="ffb[notify_email]" type="email" class="regular-text" value="<?php echo esc_attr( ffbooking_get_setting( 'notify_email' ) ); ?>">
							<a class="button button-small" href="<?php echo esc_url( wp_nonce_url( admin_url( 'admin.php?page=ffbooking-settings&ffbooking_do=test_mail' ), 'ffbooking_test_mail' ) ); ?>"><?php esc_html_e( 'Send test email', 'fines-finest-booking' ); ?></a>
							<p class="description"><?php esc_html_e( 'Save first if you have just changed the address. The test email goes to the saved address.', 'fines-finest-booking' ); ?></p>
						</td>
					</tr>
					<tr>
						<th scope="row"><label for="ffb-publicmail"><?php esc_html_e( 'Public contact address', 'fines-finest-booking' ); ?></label></th>
						<td>
							<input id="ffb-publicmail" name="ffb[public_email]" type="email" class="regular-text" value="<?php echo esc_attr( ffbooking_get_setting( 'public_email' ) ); ?>" placeholder="<?php echo esc_attr( ffbooking_get_setting( 'notify_email' ) ); ?>">
							<p class="description"><?php esc_html_e( 'Visitors see this address on the booking page and in error messages. Your notification address then no longer shows on your website. Empty means visitors see the notification address.', 'fines-finest-booking' ); ?></p>
						</td>
					</tr>
					<tr>
						<th scope="row"><label for="ffb-fromname"><?php esc_html_e( 'Sender name', 'fines-finest-booking' ); ?></label></th>
						<td><input id="ffb-fromname" name="ffb[from_name]" type="text" class="regular-text" value="<?php echo esc_attr( ffbooking_get_setting( 'from_name' ) ); ?>"></td>
					</tr>
					<tr>
						<th scope="row"><label for="ffb-fromemail"><?php esc_html_e( 'Sender address', 'fines-finest-booking' ); ?></label></th>
						<td>
							<input id="ffb-fromemail" name="ffb[from_email]" type="email" class="regular-text" value="<?php echo esc_attr( ffbooking_get_setting( 'from_email' ) ); ?>" placeholder="<?php echo esc_attr( ffbooking_from_email() ); ?>">
							<p class="description"><?php esc_html_e( 'Must match your domain, otherwise emails land in spam. With Brevo as SMTP relay you are on the safe side.', 'fines-finest-booking' ); ?></p>
						</td>
					</tr>
					<tr>
						<th scope="row">
							<label for="ffb-notifyfrom"><?php esc_html_e( 'Sender address for notifications', 'fines-finest-booking' ); ?></label>
							<?php FFBooking_Mails_Admin::question( __( 'Useful if your email plugin (for example Fluent SMTP) sends this address through your own mailbox, so these emails skip the click counting of your newsletter service. If your email plugin forces one sender for all emails, this field has no effect. Empty means the sender address above. The email about a new request always has the button “Reply”, also without an address here.', 'fines-finest-booking' ) ); ?>
						</th>
						<td>
							<input id="ffb-notifyfrom" name="ffb[notify_from_email]" type="email" class="regular-text" value="<?php echo esc_attr( ffbooking_get_setting( 'notify_from_email' ) ); ?>" placeholder="<?php echo esc_attr( ffbooking_from_email() ); ?>">
							<p class="description"><?php esc_html_e( 'Optional, usually leave empty. With an address of its own, the emails to you get a button “Reply” that writes directly to the person. Use an address of your website\'s domain.', 'fines-finest-booking' ); ?></p>
							<p>
								<label for="ffb-notifyfromname"><?php esc_html_e( 'Sender name for notifications', 'fines-finest-booking' ); ?></label><br>
								<input id="ffb-notifyfromname" name="ffb[notify_from_name]" type="text" class="regular-text" value="<?php echo esc_attr( ffbooking_get_setting( 'notify_from_name' ) ); ?>" placeholder="<?php echo esc_attr( FFBooking_Mailer::from_name() ); ?>">
							</p>
						</td>
					</tr>
					<tr>
						<th scope="row"><label for="ffb-page"><?php esc_html_e( 'Booking page', 'fines-finest-booking' ); ?></label></th>
						<td>
							<input id="ffb-page" name="ffb[booking_page_url]" type="url" class="regular-text" value="<?php echo esc_attr( ffbooking_get_setting( 'booking_page_url' ) ); ?>" placeholder="<?php echo esc_attr( home_url( '/' . sanitize_title( __( 'Appointment', 'fines-finest-booking' ) ) . '/' ) ); ?>">
							<p class="description"><?php esc_html_e( 'The page with the shortcode. Cancellation links in the emails open it. Without it, or if the page disappears, they open a plain cancellation page instead.', 'fines-finest-booking' ); ?></p>
						</td>
					</tr>
					<?php FFBooking_Mails_Admin::render_tech_row(); ?>
				</table>
				<?php FFBooking_Mails_Admin::render_global_section(); ?>
				</div>

				<div class="ffb-panel" data-ffb-panel="brevo">
				<h2>Brevo</h2>
				<div class="ffb-infobox">
					<p><?php esc_html_e( 'Brevo is optional. The plugin sends all booking emails itself, with or without Brevo. If you like, the emails to the person who books go out as your own Brevo templates instead. You choose them in the tab Emails. The emails about requests always come from the plugin.', 'fines-finest-booking' ); ?></p>
					<p><?php esc_html_e( 'You do not need a form in Brevo. The booking form passes every contact straight to Brevo and adds it to the list you choose here. With requests this happens once you confirm them.', 'fines-finest-booking' ); ?></p>
					<p><?php esc_html_e( 'Test connection also checks the contact fields in your Brevo account and creates missing ones: first name, last name, appointment type, appointment date, source, date of the next appointment and status.', 'fines-finest-booking' ); ?></p>
				</div>
				<table class="form-table" role="presentation">
					<tr>
						<th scope="row"><label for="ffb-brevo"><?php esc_html_e( 'API key', 'fines-finest-booking' ); ?></label></th>
						<td>
							<?php self::render_secret_field( 'ffb-brevo', 'brevo_api_key' ); ?>
							<p class="description"><?php esc_html_e( 'In Brevo: Settings, then SMTP & API, then API keys. To switch the integration off, delete the saved key.', 'fines-finest-booking' ); ?></p>
						</td>
					</tr>
					<tr>
						<th scope="row"><label for="ffb-brevo-list"><?php esc_html_e( 'List', 'fines-finest-booking' ); ?></label></th>
						<td>
							<?php
							$ffbooking_gewaehlt = (int) ffbooking_get_setting( 'brevo_list_id' );
							$ffbooking_listen   = FFBooking_Brevo::is_configured() ? FFBooking_Brevo::get_lists() : null;

							if ( is_array( $ffbooking_listen ) && $ffbooking_listen ) :
								?>
								<select id="ffb-brevo-list" name="ffb[brevo_list_id]">
									<option value="0"><?php esc_html_e( '— please choose —', 'fines-finest-booking' ); ?></option>
									<?php foreach ( $ffbooking_listen as $ffbooking_id => $ffbooking_name ) : ?>
										<option value="<?php echo (int) $ffbooking_id; ?>" <?php selected( $ffbooking_gewaehlt, (int) $ffbooking_id ); ?>>
											<?php
											/* translators: 1: list name, 2: list ID */
											echo esc_html( sprintf( __( '%1$s (ID %2$d)', 'fines-finest-booking' ), $ffbooking_name, $ffbooking_id ) );
											?>
										</option>
									<?php endforeach; ?>
								</select>
								<a class="button button-small" href="<?php echo esc_url( wp_nonce_url( admin_url( 'admin.php?page=ffbooking-settings&ffbooking_do=test_brevo' ), 'ffbooking_test_brevo' ) ); ?>"><?php esc_html_e( 'Test connection', 'fines-finest-booking' ); ?></a>
								<?php if ( ! $ffbooking_gewaehlt ) : ?>
									<p class="description" style="color:#b32d2e;"><?php esc_html_e( 'Without a selected list the contact is created in Brevo, but it is not added to a list.', 'fines-finest-booking' ); ?></p>
								<?php endif; ?>
							<?php elseif ( is_wp_error( $ffbooking_listen ) ) : ?>
								<input id="ffb-brevo-list" name="ffb[brevo_list_id]" type="number" class="small-text" value="<?php echo esc_attr( $ffbooking_gewaehlt ); ?>">
								<p class="description" style="color:#b32d2e;">
								<?php
								echo wp_kses(
									sprintf(
										/* translators: %s: error message */
										__( 'The lists could not be loaded: %s Check whether the API key has the "Contacts" permission. Until then you can enter the ID by hand.', 'fines-finest-booking' ),
										'<code>' . esc_html( $ffbooking_listen->get_error_message() ) . '</code>'
									),
									array( 'code' => array() )
								);
								?>
								</p>
							<?php elseif ( is_array( $ffbooking_listen ) ) : ?>
								<input id="ffb-brevo-list" name="ffb[brevo_list_id]" type="number" class="small-text" value="<?php echo esc_attr( $ffbooking_gewaehlt ); ?>">
								<p class="description" style="color:#b32d2e;"><?php esc_html_e( 'Your Brevo account has no contact lists yet. Create one in Brevo under Contacts, Lists, then reload this page and pick it here.', 'fines-finest-booking' ); ?></p>
							<?php else : ?>
								<input id="ffb-brevo-list" name="ffb[brevo_list_id]" type="number" class="small-text" value="<?php echo esc_attr( $ffbooking_gewaehlt ); ?>">
								<p class="description"><?php esc_html_e( 'Enter the API key above and save. Then you can pick the list here.', 'fines-finest-booking' ); ?></p>
							<?php endif; ?>
							<p class="description"><?php esc_html_e( 'Contacts go into this list. Note: booking an appointment is not consent to a newsletter. Use a separate list for this.', 'fines-finest-booking' ); ?></p>
						</td>
					</tr>
				</table>
				</div>

				<div class="ffb-panel" data-ffb-panel="privacy">
				<h2><?php esc_html_e( 'Privacy', 'fines-finest-booking' ); ?></h2>
				<table class="form-table" role="presentation">
					<tr>
						<th scope="row"><label for="ffb-consent"><?php esc_html_e( 'Consent text', 'fines-finest-booking' ); ?></label></th>
						<td><textarea id="ffb-consent" name="ffb[consent_text]" rows="3" class="large-text"><?php echo esc_textarea( ffbooking_get_setting( 'consent_text' ) ); ?></textarea></td>
					</tr>
					<tr>
						<th scope="row"><label for="ffb-privacy"><?php esc_html_e( 'Link to privacy policy', 'fines-finest-booking' ); ?></label></th>
						<td>
							<input id="ffb-privacy" name="ffb[privacy_url]" type="url" class="regular-text" value="<?php echo esc_attr( ffbooking_get_setting( 'privacy_url' ) ); ?>" placeholder="<?php echo esc_attr( get_privacy_policy_url() ); ?>">
							<p class="description"><?php esc_html_e( 'Leave empty to use the privacy policy page from Settings, Privacy.', 'fines-finest-booking' ); ?></p>
						</td>
					</tr>
					<tr>
						<th scope="row"><label for="ffb-retention"><?php esc_html_e( 'Retention', 'fines-finest-booking' ); ?></label></th>
						<td>
							<input id="ffb-retention" name="ffb[retention_days]" type="number" min="0" class="small-text" value="<?php echo (int) ffbooking_get_setting( 'retention_days' ); ?>"> <?php esc_html_e( 'days', 'fines-finest-booking' ); ?>
							<p class="description"><?php esc_html_e( 'Older bookings are deleted automatically. 0 switches deletion off.', 'fines-finest-booking' ); ?></p>
						</td>
					</tr>
					<tr>
						<th scope="row"><label for="ffb-rate"><?php esc_html_e( 'Bookings per hour and IP address', 'fines-finest-booking' ); ?></label></th>
						<td><input id="ffb-rate" name="ffb[rate_limit]" type="number" min="0" class="small-text" value="<?php echo (int) ffbooking_get_setting( 'rate_limit' ); ?>"></td>
					</tr>
					<tr>
						<th scope="row"><?php esc_html_e( 'Ad links', 'fines-finest-booking' ); ?></th>
						<td>
							<label><input type="checkbox" name="ffb[utm_tracking]" value="1" <?php checked( (int) ffbooking_get_setting( 'utm_tracking' ), 1 ); ?>> <?php esc_html_e( 'Add the ad identifier from the link to the source', 'fines-finest-booking' ); ?></label>
							<p class="description"><?php esc_html_e( 'If someone arrives through a link with utm_source or utm_content, the booking source gets these values, for example "Landing page / meta / ad-03". Only letters, digits and hyphens are stored, at most 40 characters each. The browser remembers the values in the open tab until it is closed, so they also count when the booking happens on another page. No cookie is set.', 'fines-finest-booking' ); ?></p>
							<p class="description"><?php esc_html_e( 'Mention this in your privacy policy. The privacy policy guide under Settings, Privacy contains a suggested sentence.', 'fines-finest-booking' ); ?></p>
						</td>
					</tr>
					<tr>
						<th scope="row"><?php esc_html_e( 'On uninstall', 'fines-finest-booking' ); ?></th>
						<td><label><input type="checkbox" name="ffb[delete_on_uninstall]" value="1" <?php checked( (int) ffbooking_get_setting( 'delete_on_uninstall' ), 1 ); ?>> <?php esc_html_e( 'Also delete tables and settings', 'fines-finest-booking' ); ?></label></td>
					</tr>
				</table>
				</div>

				<div class="ffb-panel" data-ffb-panel="design">
				<h2><?php esc_html_e( 'Design', 'fines-finest-booking' ); ?></h2>
				<p class="description"><?php esc_html_e( 'Every change shows up in the preview at the bottom straight away. It only counts once you save.', 'fines-finest-booking' ); ?></p>
				<p class="description">
				<?php
				echo wp_kses(
					sprintf(
						/* translators: %s: link to the tab "Emails" */
						__( 'Logo and colours also apply to the emails. Position of the logo, font, corners and footer of the emails are in the tab %s.', 'fines-finest-booking' ),
						'<a href="#ffb-tab-mails">' . esc_html__( 'Emails', 'fines-finest-booking' ) . '</a>'
					),
					array( 'a' => array( 'href' => array() ) )
				);
				?>
				</p>

				<h3><?php esc_html_e( 'Logo', 'fines-finest-booking' ); ?></h3>
				<?php
				$ffbooking_logo_id  = (int) ffbooking_get_setting( 'logo_id' );
				$ffbooking_logo_url = ffbooking_logo_url( 'medium' );
				?>
				<table class="form-table" role="presentation">
					<tr>
						<th scope="row"><?php esc_html_e( 'Logo', 'fines-finest-booking' ); ?></th>
						<td>
							<input type="hidden" id="ffb-logo-id" name="ffb[logo_id]" value="<?php echo (int) $ffbooking_logo_id; ?>">
							<div class="ffb-logo-pick">
								<img id="ffb-logo-img" src="<?php echo esc_url( $ffbooking_logo_url ); ?>" alt=""<?php echo '' === $ffbooking_logo_url ? ' hidden' : ''; ?>>
							</div>
							<button type="button" class="button" id="ffb-logo-choose"><?php esc_html_e( 'Choose logo', 'fines-finest-booking' ); ?></button>
							<button type="button" class="button-link button-link-delete" id="ffb-logo-remove"<?php echo '' === $ffbooking_logo_url ? ' hidden' : ''; ?>><?php esc_html_e( 'Remove logo', 'fines-finest-booking' ); ?></button>
							<p class="description"><?php esc_html_e( 'From your media library. It appears in every email: confirmation, reminder, cancellation. You choose the position, top or bottom, in the tab Emails. Use a PNG or JPG, many mail programs do not show SVG and WebP. A transparent or white background and a width of about 400 pixels work best.', 'fines-finest-booking' ); ?></p>
							<p class="description"><?php esc_html_e( 'The logo in the Google Cloud only appears in the Google window where you allow access to your calendar. It does not reach the booking calendar or the emails.', 'fines-finest-booking' ); ?></p>
						</td>
					</tr>
					<tr>
						<th scope="row"><?php esc_html_e( 'Logo above the calendar', 'fines-finest-booking' ); ?></th>
						<td><label><input type="checkbox" id="ffb-logo-widget" name="ffb[logo_widget]" value="1" <?php checked( (int) ffbooking_get_setting( 'logo_widget' ), 1 ); ?>> <?php esc_html_e( 'Also show the logo above the booking calendar on the website', 'fines-finest-booking' ); ?></label>
						<p class="description"><?php esc_html_e( 'Leave it off if your page already shows the logo in the header.', 'fines-finest-booking' ); ?></p></td>
					</tr>
				</table>

				<h3><?php esc_html_e( 'Quick start: two colours', 'fines-finest-booking' ); ?></h3>
				<p class="description"><?php esc_html_e( 'Enter your main colour and the background of your page. The plugin calculates the nine colours below from them. You can then fine-tune each one.', 'fines-finest-booking' ); ?></p>
				<table class="form-table" role="presentation">
					<tr>
						<th scope="row"><label for="ffb-quick-main"><?php esc_html_e( 'Main colour', 'fines-finest-booking' ); ?></label></th>
						<td><input id="ffb-quick-main" type="text" class="small-text" value="<?php echo esc_attr( ffbooking_get_color( 'color_accent' ) ); ?>"> <input type="color" value="<?php echo esc_attr( ffbooking_get_color( 'color_accent' ) ); ?>" data-ffb-swatch="ffb-quick-main"></td>
					</tr>
					<tr>
						<th scope="row"><label for="ffb-quick-bg"><?php esc_html_e( 'Page background', 'fines-finest-booking' ); ?></label></th>
						<td>
							<input id="ffb-quick-bg" type="text" class="small-text" value="<?php echo esc_attr( ffbooking_get_color( 'color_bg' ) ); ?>"> <input type="color" value="<?php echo esc_attr( ffbooking_get_color( 'color_bg' ) ); ?>" data-ffb-swatch="ffb-quick-bg">
							<p><button type="button" class="button" id="ffb-quick-apply"><?php esc_html_e( 'Calculate all colours', 'fines-finest-booking' ); ?></button></p>
						</td>
					</tr>
				</table>

				<h3><?php esc_html_e( 'Colours and fonts in detail', 'fines-finest-booking' ); ?></h3>
				<table class="form-table" role="presentation">
					<?php
					$colors = array(
						'color_accent'      => array( __( 'Accent', 'fines-finest-booking' ), __( 'Selected day and time, booking button, frame of the input field you are typing in, coloured bar and button in the emails.', 'fines-finest-booking' ) ),
						'color_accent_soft' => array( __( 'Accent light', 'fines-finest-booking' ), __( 'Booking button while the mouse is over it.', 'fines-finest-booking' ) ),
						'color_secondary'   => array( __( 'Secondary', 'fines-finest-booking' ), __( 'Number of free times under each day, a time while the mouse is over it, links, line next to the summary, text links in the emails.', 'fines-finest-booking' ) ),
						'color_success'     => array( __( 'Success', 'fines-finest-booking' ), __( 'Heading after a successful booking and confirmation messages.', 'fines-finest-booking' ) ),
						'color_bg'          => array( __( 'Background', 'fines-finest-booking' ), __( 'Booking box and input fields, the card in the emails.', 'fines-finest-booking' ) ),
						'color_bg_deep'     => array( __( 'Background dark', 'fines-finest-booking' ), __( 'Area with the form, the background around the email card.', 'fines-finest-booking' ) ),
						'color_surface'     => array( __( 'Surface', 'fines-finest-booking' ), __( 'Day tiles and the cards for choosing an appointment type.', 'fines-finest-booking' ) ),
						'color_text'        => array( __( 'Text', 'fines-finest-booking' ), __( 'Headings, dates, times and what visitors type. Lines and frames are derived from it.', 'fines-finest-booking' ) ),
						'color_muted'       => array( __( 'Text muted', 'fines-finest-booking' ), __( 'Labels, descriptions, small print and the body text of the emails.', 'fines-finest-booking' ) ),
					);
					foreach ( $colors as $key => $info ) :
						?>
						<tr>
							<th scope="row"><label for="ffb-<?php echo esc_attr( $key ); ?>"><?php echo esc_html( $info[0] ); ?></label></th>
							<td>
								<input id="ffb-<?php echo esc_attr( $key ); ?>" name="ffb[<?php echo esc_attr( $key ); ?>]" type="text" class="small-text" value="<?php echo esc_attr( ffbooking_get_setting( $key ) ); ?>" data-ffb-color="<?php echo esc_attr( str_replace( '_', '-', substr( $key, 6 ) ) ); ?>"> <input type="color" value="<?php echo esc_attr( ffbooking_get_color( $key ) ); ?>" data-ffb-swatch="ffb-<?php echo esc_attr( $key ); ?>">
								<p class="description"><?php echo esc_html( $info[1] ); ?></p>
								<?php
								if ( 'color_accent' === $key ) {
									FFBooking_Mails_Admin::render_contrast_warning();
								}
								?>
							</td>
						</tr>
					<?php endforeach; ?>
					<tr>
						<th scope="row"><?php esc_html_e( 'Times', 'fines-finest-booking' ); ?></th>
						<td>
							<label><input type="checkbox" name="ffb[show_end_time]" value="1" <?php checked( (int) ffbooking_get_setting( 'show_end_time' ), 1 ); ?>> <?php esc_html_e( 'Show times with their end, for example 11:00–11:45', 'fines-finest-booking' ); ?></label>
							<p class="description"><?php esc_html_e( 'Without this, the time buttons only show the start, for example 11:00.', 'fines-finest-booking' ); ?></p>
						</td>
					</tr>
					<tr>
						<th scope="row"><label for="ffb-fd"><?php esc_html_e( 'Display font', 'fines-finest-booking' ); ?></label></th>
						<td><input id="ffb-fd" name="ffb[font_display]" type="text" class="regular-text" value="<?php echo esc_attr( ffbooking_get_setting( 'font_display' ) ); ?>" data-ffb-font="display">
						<p class="description"><?php esc_html_e( 'Headings, day numbers and the title of the appointment type. inherit takes the font of your page. Otherwise enter the font name exactly as your theme loads it, for example Bebas Neue.', 'fines-finest-booking' ); ?></p></td>
					</tr>
					<tr>
						<th scope="row"><label for="ffb-fb"><?php esc_html_e( 'Body font', 'fines-finest-booking' ); ?></label></th>
						<td><input id="ffb-fb" name="ffb[font_body]" type="text" class="regular-text" value="<?php echo esc_attr( ffbooking_get_setting( 'font_body' ) ); ?>" data-ffb-font="body">
						<p class="description"><?php esc_html_e( 'Everything else. The emails have their own font in the tab Emails, because mail programs rarely load web fonts.', 'fines-finest-booking' ); ?></p></td>
					</tr>
				</table>

				<h3><?php esc_html_e( 'Preview', 'fines-finest-booking' ); ?></h3>
				<p class="description"><?php esc_html_e( 'A sample with made-up times. On your page, your theme can still change details such as font sizes.', 'fines-finest-booking' ); ?></p>
				<?php self::design_preview(); ?>
				</div>

				<?php submit_button( __( 'Save', 'fines-finest-booking' ) ); ?>
			</form>

			<?php
			if ( $connected ) {
				self::render_allday_panel();
			}
			FFBooking_Invites_Admin::render_panel();
			?>

			<?php if ( ! empty( $log ) ) : ?>
				<div class="ffb-panel" data-ffb-panel="log">
				<h2><?php esc_html_e( 'Recent errors', 'fines-finest-booking' ); ?></h2>
				<table class="wp-list-table widefat striped">
					<thead><tr><th style="width:170px;"><?php esc_html_e( 'Time', 'fines-finest-booking' ); ?></th><th><?php esc_html_e( 'Message', 'fines-finest-booking' ); ?></th></tr></thead>
					<tbody>
					<?php foreach ( (array) $log as $entry ) : ?>
						<tr><td><?php echo esc_html( $entry['time'] ); ?></td><td><code><?php echo esc_html( $entry['text'] ); ?></code></td></tr>
					<?php endforeach; ?>
					</tbody>
				</table>
				</div>
			<?php endif; ?>

			<?php self::render_about_panel(); ?>

			<?php // Die Kaffeekasse steht in der Pluginliste und im Reiter "About & feedback". Unter jedem Reiter waere sie ein drittes Mal da. ?>
		</div>
		<?php
	}

	/**
	 * Adresse des Feedback-Formulars, leer, solange es keine eigene Seite gibt.
	 *
	 * Die Konstante FFBOOKING_FEEDBACK_URL zeigt bis zur fertigen Formularseite (BP-57) auf die Startseite.
	 * Eine Adresse ohne Pfad gilt darum als "noch keine", der Reiter zeigt den Link dann nicht.
	 *
	 * @param string|null $url Adresse, sonst die Konstante.
	 * @return string
	 */
	public static function feedback_url( $url = null ) {
		if ( null === $url ) {
			$url = defined( 'FFBOOKING_FEEDBACK_URL' ) ? (string) FFBOOKING_FEEDBACK_URL : '';
		}
		$url   = trim( (string) $url );
		$parts = '' !== $url ? wp_parse_url( $url ) : false;
		if ( ! is_array( $parts ) || empty( $parts['host'] ) ) {
			return '';
		}
		$path = isset( $parts['path'] ) ? trim( (string) $parts['path'], '/' ) : '';
		if ( '' === $path && empty( $parts['query'] ) ) {
			return '';
		}

		return $url;
	}

	/**
	 * Reiter "About & feedback". Nur Text und Links, es wird nichts gesendet.
	 * Erscheint nur, wenn man ihn anklickt: kein Hinweis im Dashboard, nichts im Frontend.
	 */
	public static function render_about_panel() {
		$review_url   = 'https://wordpress.org/support/plugin/fines-finest-booking/reviews/#new-post';
		$google_url   = 'https://share.google/FSGKjoGcEkldpiQUQ';
		$feedback_url = self::feedback_url();
		if ( '' !== $feedback_url ) {
			// Die Version reist im Link mit, damit eine Fehlermeldung ohne Rueckfrage einzuordnen ist. Sonst nichts.
			$feedback_url = add_query_arg( 'v', rawurlencode( FFBOOKING_VERSION ), $feedback_url );
		}
		?>
		<div class="ffb-panel ffb-about" data-ffb-panel="about">
			<h2 id="ffb-about"><?php esc_html_e( 'About & feedback', 'fines-finest-booking' ); ?></h2>
			<p style="max-width:52em;"><?php esc_html_e( 'Fines Finest Booking is built and maintained by Fine from Fines Finest, a one-woman business for websites and online marketing. The plugin is free and stays free.', 'fines-finest-booking' ); ?></p>

			<h3><?php esc_html_e( 'How do you like the plugin?', 'fines-finest-booking' ); ?></h3>
			<p>
				<a href="<?php echo esc_url( $review_url ); ?>" target="_blank" rel="noopener"><?php esc_html_e( 'Rate on wordpress.org', 'fines-finest-booking' ); ?></a>
				&middot;
				<a href="<?php echo esc_url( $google_url ); ?>" target="_blank" rel="noopener"><?php esc_html_e( 'Rate Fines Finest on Google', 'fines-finest-booking' ); ?></a>
			</p>

			<h3><?php esc_html_e( 'Wishes, ideas, bugs', 'fines-finest-booking' ); ?></h3>
			<?php if ( '' !== $feedback_url ) : // Erst mit eigener Formularseite, sonst fuehrt der Link nur auf die Startseite. ?>
				<p>
					<a href="<?php echo esc_url( $feedback_url ); ?>" target="_blank" rel="noopener"><?php esc_html_e( 'Go to the feedback form', 'fines-finest-booking' ); ?></a>
				</p>
				<p class="description" style="max-width:52em;"><?php esc_html_e( 'I read everything and look at every suggestion. I cannot answer every message, but good ideas end up in one of the next updates.', 'fines-finest-booking' ); ?></p>
			<?php endif; ?>
			<p style="max-width:52em;">
				<?php
				printf(
					/* translators: %s: link "support forum on wordpress.org" */
					esc_html__( 'For urgent bugs, please use the %s.', 'fines-finest-booking' ),
					'<a href="' . esc_url( self::support_url() ) . '" target="_blank" rel="noopener">' . esc_html__( 'support forum on wordpress.org', 'fines-finest-booking' ) . '</a>'
				);
				?>
			</p>

			<h3><?php esc_html_e( 'Links', 'fines-finest-booking' ); ?></h3>
			<p>
				<a href="https://fines-finest.com" target="_blank" rel="noopener"><?php esc_html_e( 'Website fines-finest.com', 'fines-finest-booking' ); ?></a>
				<?php if ( FFBOOKING_DONATE_URL ) : ?>
					&middot;
					<a href="<?php echo esc_url( FFBOOKING_DONATE_URL ); ?>" target="_blank" rel="noopener"><?php esc_html_e( 'Coffee fund via PayPal', 'fines-finest-booking' ); ?></a>
				<?php endif; ?>
			</p>

			<details>
				<summary><?php esc_html_e( 'Liability', 'fines-finest-booking' ); ?></summary>
				<p style="max-width:52em;"><?php esc_html_e( 'Free and without warranty. I test every version thoroughly, but I cannot be liable for outages or missed appointments. Please check important appointments yourself.', 'fines-finest-booking' ); ?></p>
			</details>
		</div>
		<?php
	}
}
