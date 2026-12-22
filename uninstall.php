<?php
/**
 * Deinstallation. Loescht nur, wenn das in den Einstellungen erlaubt wurde.
 *
 * Raeumt auch die Namen bis Version 1.2.6 (Praefix ffb) weg, falls eine
 * Installation nie auf 1.3.0 umgestellt wurde.
 *
 * In einem Netzwerk (Multisite) laeuft das Aufraeumen ueber alle Websites. Jede Website
 * entscheidet mit ihrer eigenen Einstellung, ob ihre Daten geloescht werden.
 *
 * @package FinesFinestBooking
 */

if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
	exit;
}

if ( ! function_exists( 'ffbooking_uninstall_site' ) ) {

	/**
	 * Meldet die Website bei Brevo und Google ab, bevor ihre Daten verschwinden.
	 *
	 * Bei Brevo eingeplante Erinnerungen warten dort bis zu 72 Stunden und gingen sonst noch raus,
	 * obwohl es das Plugin nicht mehr gibt. Das Google-Token bliebe gueltig, bis es jemand im
	 * Google-Konto von Hand entfernt. Beides braucht die Klassen des Plugins und die gespeicherten
	 * Zugangsdaten, darum vor dem Loeschen. Ein Fehler hier haelt die Deinstallation nicht auf.
	 */
	function ffbooking_uninstall_remote() {
		// Zeitbudget: Ist Brevo oder Google nicht erreichbar, darf das Warten die Deinstallation nicht in
		// die Zeitgrenze von PHP treiben. Jede Anfrage wartet hoechstens 3 Sekunden, nach 15 Sekunden je
		// Website geht keine mehr raus.
		$ffbooking_deadline = time() + 15;
		$ffbooking_budget   = static function ( $pre ) use ( $ffbooking_deadline ) {
			return time() > $ffbooking_deadline ? new WP_Error( 'ffbooking_uninstall_budget', 'uninstall time budget used up' ) : $pre;
		};
		$ffbooking_timeout  = static function ( $args ) {
			$args['timeout'] = isset( $args['timeout'] ) ? min( 3, (float) $args['timeout'] ) : 3;
			return $args;
		};
		add_filter( 'pre_http_request', $ffbooking_budget, 5 );
		add_filter( 'http_request_args', $ffbooking_timeout, 99 );

		try {
			// Bei der Deinstallation ist das Plugin nicht geladen.
			if ( ! function_exists( 'ffbooking_get_setting' ) ) {
				require_once __DIR__ . '/fines-finest-booking.php';
			}
			// Nur wenn die Klasse fehlt: Laeuft eine zweite Kopie des Plugins, gibt es sie schon, und ein
			// zweites Laden waere ein Fehler, den kein catch faengt.
			if ( ! class_exists( 'FFBooking_Brevo_Mails' ) ) {
				require_once __DIR__ . '/includes/class-ffb-brevo-mails.php';
			}

			if ( class_exists( 'FFBooking_Brevo_Mails' ) && FFBooking_Brevo::is_configured() ) {
				FFBooking_Brevo_Mails::release_scheduled();
			}
		} catch ( Throwable $e ) {
			unset( $e );
		}

		try {
			if ( class_exists( 'FFBooking_Google' ) && FFBooking_Google::is_connected() ) {
				// Widerruft das Token bei Google und loescht es hier.
				FFBooking_Google::disconnect();
			}
		} catch ( Throwable $e ) {
			unset( $e );
		}

		remove_filter( 'pre_http_request', $ffbooking_budget, 5 );
		remove_filter( 'http_request_args', $ffbooking_timeout, 99 );
	}

	/**
	 * Raeumt die aktuelle Website auf, wenn sie das Loeschen erlaubt hat.
	 */
	function ffbooking_uninstall_site() {
		global $wpdb;

		$settings = get_option( 'ffbooking_settings', null );
		if ( null === $settings ) {
			$settings = get_option( 'ffb_settings', array() );
		}

		if ( empty( $settings['delete_on_uninstall'] ) ) {
			return;
		}

		ffbooking_uninstall_remote();

		$wpdb->query( "DROP TABLE IF EXISTS {$wpdb->prefix}ffbooking_bookings" ); // phpcs:ignore WordPress.DB
		$wpdb->query( "DROP TABLE IF EXISTS {$wpdb->prefix}ffbooking_event_types" ); // phpcs:ignore WordPress.DB
		$wpdb->query( "DROP TABLE IF EXISTS {$wpdb->prefix}ffbooking_history" ); // phpcs:ignore WordPress.DB
		$wpdb->query( "DROP TABLE IF EXISTS {$wpdb->prefix}ffb_bookings" ); // phpcs:ignore WordPress.DB
		$wpdb->query( "DROP TABLE IF EXISTS {$wpdb->prefix}ffb_event_types" ); // phpcs:ignore WordPress.DB

		$options = array( 'settings', 'google_tokens', 'google_log', 'db_version', 'mail_tested', 'busy_cache_version', 'consent_text_refreshed', 'reminders_last_run', 'auto_update_enabled', 'secret', 'allday_choices', 'mail_texts' );
		foreach ( $options as $option ) {
			delete_option( 'ffbooking_' . $option );
			delete_option( 'ffb_' . $option );
		}
		delete_option( 'ffbooking_migration_error' );
		delete_option( 'ffbooking_install_error' );
		delete_option( 'ffbooking_google_check' );
		delete_option( 'ffbooking_google_problem' );
		delete_option( 'ffbooking_google_alert' );
		delete_option( 'ffbooking_google_alert_lock' );
		delete_option( 'ffbooking_notice_redirect_uri' );
		delete_option( 'ffbooking_brevo_name_keys' );
		delete_option( 'ffbooking_secrets_encrypted' );
		delete_option( 'ffbooking_secrets_problem' );
		delete_option( 'ffbooking_invites' );
		delete_option( 'ffbooking_google_setup_redirect' );
		// Brevo-Vorlagen ab 1.9.0. Die Namen stehen als Konstanten in FFBooking_Brevo_Mails (OPTION, STATUS_OPTION,
		// PENDING_OPTION). Hier ausgeschrieben, damit die Liste auch stimmt, wenn die Klassen nicht geladen werden konnten.
		// tests/UninstallTest.php vergleicht diese Liste mit allen Optionsnamen im Code.
		delete_option( 'ffbooking_brevo_templates' );
		delete_option( 'ffbooking_brevo_mail_status' );
		delete_option( 'ffbooking_brevo_pending_deletes' );
		// Warteliste der Kalendereintraege, die Google noch loeschen muss (FFBooking_Google::PENDING_OPTION), und
		// der Stand der Spalten innerhalb der Schemaversion (FFBooking_Install::REVISION_OPTION).
		delete_option( 'ffbooking_google_pending_deletes' );
		delete_option( 'ffbooking_db_revision' );
		// Fruehere Slugs der Termintypen (FFBooking_Event_Types::ALIAS_OPTION).
		delete_option( 'ffbooking_slug_aliases' );
		// Zwischenspeicher des Updaters der GitHub-Fassung.
		delete_site_transient( 'ffbooking_github_release' );

		foreach ( array( 'ffbooking_send_reminders', 'ffbooking_cleanup', 'ffb_send_reminders', 'ffb_cleanup' ) as $hook ) {
			wp_clear_scheduled_hook( $hook );
		}

		// Transients mit neuem oder altem Praefix.
		$wpdb->query( // phpcs:ignore WordPress.DB
			$wpdb->prepare(
				"DELETE FROM {$wpdb->options} WHERE option_name LIKE %s OR option_name LIKE %s OR option_name LIKE %s OR option_name LIKE %s",
				$wpdb->esc_like( '_transient_ffbooking_' ) . '%',
				$wpdb->esc_like( '_transient_timeout_ffbooking_' ) . '%',
				$wpdb->esc_like( '_transient_ffb_' ) . '%',
				$wpdb->esc_like( '_transient_timeout_ffb_' ) . '%'
			)
		);

		$upload = wp_upload_dir();
		if ( empty( $upload['basedir'] ) ) {
			return;
		}
		$dir = trailingslashit( $upload['basedir'] ) . 'ffb-tmp';

		if ( is_dir( $dir ) ) {
			// glob( '*' ) findet keine Dateien mit Punkt am Anfang, die .htaccess darum eigens.
			foreach ( array_merge( (array) glob( $dir . '/*' ), array( $dir . '/.htaccess' ) ) as $file ) {
				if ( is_file( $file ) ) {
					@unlink( $file ); // phpcs:ignore
				}
			}
			@rmdir( $dir ); // phpcs:ignore
		}
	}
}

if ( function_exists( 'is_multisite' ) && is_multisite() && function_exists( 'get_sites' ) ) {
	$ffbooking_sites = get_sites(
		array(
			'fields' => 'ids',
			'number' => 0,
		)
	);
	foreach ( (array) $ffbooking_sites as $ffbooking_site ) {
		switch_to_blog( (int) $ffbooking_site );
		ffbooking_uninstall_site();
		restore_current_blog();
	}
} else {
	ffbooking_uninstall_site();
}
