<?php
/**
 * Updates ueber GitHub-Releases.
 *
 * WordPress fragt fuer Plugins mit "Update URI" im Kopf nicht das Verzeichnis,
 * sondern den Filter update_plugins_{host}. Hier liefern wir das neueste
 * Release aus dem GitHub-Repository; den Rest (Herunterladen, Entpacken,
 * automatische Aktualisierung) macht WordPress wie bei jedem anderen Plugin.
 *
 * @package FinesFinestBooking
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Verbindet die WordPress-Updateprüfung mit den GitHub-Releases.
 */
class FFBooking_Updater {

	const REPO       = 'FinesFinest/fines-finest-booking';
	const ASSET      = 'fines-finest-booking.zip';
	const CACHE      = 'ffbooking_github_release';
	const CACHE_TIME = 6 * HOUR_IN_SECONDS;

	/**
	 * Hooks registrieren.
	 */
	public static function init() {
		add_filter( 'update_plugins_github.com', array( __CLASS__, 'check' ), 10, 3 );
		add_filter( 'pre_set_site_transient_update_plugins', array( __CLASS__, 'inject_update' ) );
		add_filter( 'plugins_api', array( __CLASS__, 'details' ), 10, 3 );
		add_filter( 'upgrader_source_selection', array( __CLASS__, 'fix_folder_name' ), 10, 4 );
		add_action( 'admin_init', array( __CLASS__, 'enable_auto_update_once' ) );
		// Prioritaet 1: der Kern prueft die Plugins auf dieser Seite bei 10, der Cache muss vorher weg sein.
		add_action( 'load-update-core.php', array( __CLASS__, 'maybe_clear_cache' ), 1 );

		// Oberflaeche in den Einstellungen: Statuszeile, Knopf "Jetzt nach Updates suchen" und die Hinweise dazu.
		// Alles dazu liegt hier, damit die Fassung fuer das WordPress-Verzeichnis ohne diese Datei nichts davon enthaelt.
		add_action( 'ffbooking_admin_action', array( __CLASS__, 'handle_admin_action' ) );
		add_action( 'ffbooking_status_box_extra', array( __CLASS__, 'render_status_line' ) );
		add_filter( 'ffbooking_admin_notices', array( __CLASS__, 'add_notices' ) );
		add_filter( 'ffbooking_admin_notice_link', array( __CLASS__, 'notice_link' ), 10, 2 );
		// Nach den Links des Plugins selbst (Prioritaet 10), damit die Reihenfolge stimmt.
		add_filter( 'plugin_row_meta', array( __CLASS__, 'row_meta' ), 20, 2 );
	}

	/**
	 * Link "Auf Aktualisierungen pruefen" in der Pluginliste. Er loest dieselbe Pruefung aus
	 * wie der Knopf in den Einstellungen und fuehrt mit dem Ergebnis dorthin.
	 *
	 * @param array  $links Bisherige Links.
	 * @param string $file  Plugin, zu dem die Zeile gehoert.
	 * @return array
	 */
	public static function row_meta( $links, $file ) {
		if ( self::basename() !== $file || ! current_user_can( 'update_plugins' ) ) {
			return $links;
		}

		$links   = (array) $links;
		$links[] = '<a href="' . esc_url( wp_nonce_url( admin_url( 'admin.php?page=ffbooking-settings&ffbooking_do=check_updates' ), 'ffbooking_check_updates' ) ) . '">' . esc_html__( 'Check for updates', 'fines-finest-booking' ) . '</a>';

		return $links;
	}

	/**
	 * Plugin-Basename, etwa fines-finest-booking/fines-finest-booking.php.
	 *
	 * @return string
	 */
	public static function basename() {
		return plugin_basename( FFBOOKING_FILE );
	}

	/**
	 * Adresse des Repositories.
	 *
	 * @return string
	 */
	public static function repo_url() {
		return 'https://github.com/' . self::REPO;
	}

	/**
	 * Liefert WordPress die Daten des neuesten Releases.
	 *
	 * @param array|false $update      Bisheriges Ergebnis.
	 * @param array       $plugin_data Kopfdaten des Plugins.
	 * @param string      $plugin_file Basename.
	 * @return array|false
	 */
	public static function check( $update, $plugin_data, $plugin_file ) {
		if ( self::basename() !== $plugin_file ) {
			return $update;
		}

		$release = self::latest_release();
		if ( is_wp_error( $release ) ) {
			return $update;
		}

		// WordPress vergleicht die Versionen selbst und sortiert in "Update" oder "kein Update".
		return array(
			'id'           => self::repo_url(),
			'slug'         => 'fines-finest-booking',
			'plugin'       => $plugin_file,
			'version'      => $release['version'],
			'url'          => $release['url'],
			'package'      => $release['package'],
			'requires_php' => '7.4',
			'icons'        => array(),
			'banners'      => array(),
		);
	}

	/**
	 * Traegt ein bekanntes neueres Release in die Update-Liste von WordPress ein.
	 *
	 * wp_update_plugins() fragt zuerst api.wordpress.org. Scheitert diese Anfrage, speichert
	 * WordPress die alte Liste nur mit neuer Uhrzeit und ruft check() gar nicht auf. Dann
	 * meldet das Plugin "neues Release 1.6.1", WordPress zeigt aber kein Update (gesehen am
	 * 30.11.2026 auf fines-finest.com). Dieser Filter laeuft bei jedem Speichern der Liste
	 * und nutzt nur das zwischengespeicherte Release, fragt GitHub hier also nie selbst.
	 *
	 * @param mixed $transient Update-Liste.
	 * @return mixed
	 */
	public static function inject_update( $transient ) {
		if ( ! is_object( $transient ) ) {
			return $transient;
		}

		$file = self::basename();

		// Ein alter Eintrag fuer die schon installierte Version zeigt sonst ein Update auf sich selbst.
		if ( isset( $transient->response[ $file ]->new_version ) && ! version_compare( $transient->response[ $file ]->new_version, FFBOOKING_VERSION, '>' ) ) {
			unset( $transient->response[ $file ] );
		}

		$release = get_site_transient( self::CACHE );
		if ( ! is_array( $release ) || empty( $release['version'] ) || empty( $release['package'] ) ) {
			return $transient;
		}
		if ( ! version_compare( $release['version'], FFBOOKING_VERSION, '>' ) ) {
			return $transient;
		}

		if ( ! isset( $transient->response ) || ! is_array( $transient->response ) ) {
			$transient->response = array();
		}
		if ( isset( $transient->response[ $file ]->new_version ) && version_compare( $transient->response[ $file ]->new_version, $release['version'], '>=' ) ) {
			return $transient;
		}

		$transient->response[ $file ] = (object) array(
			'id'           => self::repo_url(),
			'slug'         => 'fines-finest-booking',
			'plugin'       => $file,
			'new_version'  => $release['version'],
			'version'      => $release['version'],
			'url'          => $release['url'],
			'package'      => $release['package'],
			'requires_php' => '7.4',
			'icons'        => array(),
			'banners'      => array(),
		);
		if ( isset( $transient->no_update ) && is_array( $transient->no_update ) ) {
			unset( $transient->no_update[ $file ] );
		}

		return $transient;
	}

	/**
	 * Fuellt das Fenster "Details anzeigen" in der Pluginliste.
	 *
	 * @param false|object|array $result Bisheriges Ergebnis.
	 * @param string             $action Aktion.
	 * @param object             $args   Argumente mit slug.
	 * @return false|object
	 */
	public static function details( $result, $action, $args ) {
		if ( 'plugin_information' !== $action || empty( $args->slug ) || 'fines-finest-booking' !== $args->slug ) {
			return $result;
		}

		$release = self::latest_release();
		if ( is_wp_error( $release ) ) {
			return $result;
		}

		$info                = new stdClass();
		$info->name          = 'Fines Finest Booking';
		$info->slug          = 'fines-finest-booking';
		$info->version       = $release['version'];
		$info->author        = '<a href="https://fines-finest.com">Fines Finest</a>';
		$info->homepage      = self::repo_url();
		$info->requires      = '6.0';
		$info->requires_php  = '7.4';
		$info->last_updated  = $release['published'];
		$info->download_link = $release['package'];
		$info->sections      = array(
			'changelog' => wpautop( esc_html( $release['notes'] ) ),
		);

		return $info;
	}

	/**
	 * Das neueste Release aus GitHub, sechs Stunden zwischengespeichert.
	 *
	 * @param bool $force Cache uebergehen.
	 * @return array|WP_Error version, package, url, notes, published.
	 */
	public static function latest_release( $force = false ) {
		$cached = get_site_transient( self::CACHE );
		if ( ! $force && is_array( $cached ) ) {
			return $cached;
		}

		$response = wp_remote_get(
			'https://api.github.com/repos/' . self::REPO . '/releases/latest',
			array(
				'timeout' => 15,
				'headers' => array(
					'Accept'     => 'application/vnd.github+json',
					'User-Agent' => 'FinesFinestBooking/' . FFBOOKING_VERSION . ' (' . home_url() . ')',
				),
			)
		);

		if ( is_wp_error( $response ) ) {
			self::log( $response->get_error_message() );
			return $response;
		}

		$code = (int) wp_remote_retrieve_response_code( $response );
		$body = json_decode( wp_remote_retrieve_body( $response ), true );

		if ( 200 !== $code || empty( $body['tag_name'] ) ) {
			$message = isset( $body['message'] ) ? $body['message'] : (string) $code;
			/* translators: %s: error message or HTTP status from GitHub */
			$error = new WP_Error( 'ffbooking_github_http', sprintf( __( 'GitHub did not deliver a release: %s', 'fines-finest-booking' ), $message ) );
			self::log( $error->get_error_message() );
			return $error;
		}

		$package = '';
		foreach ( (array) ( $body['assets'] ?? array() ) as $asset ) {
			if ( isset( $asset['name'], $asset['browser_download_url'] ) && self::ASSET === $asset['name'] ) {
				$package = $asset['browser_download_url'];
				break;
			}
		}

		if ( '' === $package ) {
			/* translators: 1: release tag, 2: expected file name */
			$error = new WP_Error( 'ffbooking_github_asset', sprintf( __( 'Release %1$s has no %2$s attached.', 'fines-finest-booking' ), $body['tag_name'], self::ASSET ) );
			self::log( $error->get_error_message() );
			return $error;
		}

		$release = array(
			'version'   => ltrim( (string) $body['tag_name'], 'vV' ),
			'package'   => $package,
			'url'       => isset( $body['html_url'] ) ? $body['html_url'] : self::repo_url(),
			'notes'     => isset( $body['body'] ) ? (string) $body['body'] : '',
			'published' => isset( $body['published_at'] ) ? (string) $body['published_at'] : '',
		);

		set_site_transient( self::CACHE, $release, self::CACHE_TIME );

		return $release;
	}

	/**
	 * Sorgt dafuer, dass das entpackte Paket "fines-finest-booking" heisst.
	 *
	 * Unser Release-ZIP ist schon richtig benannt. Laedt jemand stattdessen das
	 * Quell-ZIP von GitHub hoch, heisst der Ordner "fines-finest-booking-1.2.0"
	 * und WordPress wuerde das Plugin daneben installieren statt es zu ersetzen.
	 *
	 * @param string      $source        Entpackter Ordner.
	 * @param string      $remote_source Oberordner.
	 * @param WP_Upgrader $upgrader      Upgrader.
	 * @param array       $hook_extra    Kontext.
	 * @return string|WP_Error
	 */
	public static function fix_folder_name( $source, $remote_source, $upgrader, $hook_extra ) {
		global $wp_filesystem;

		if ( empty( $hook_extra['plugin'] ) || self::basename() !== $hook_extra['plugin'] ) {
			return $source;
		}

		$wanted = trailingslashit( $remote_source ) . 'fines-finest-booking/';
		if ( untrailingslashit( $source ) === untrailingslashit( $wanted ) ) {
			return $source;
		}

		if ( $wp_filesystem && $wp_filesystem->move( $source, $wanted ) ) {
			return $wanted;
		}

		return $source;
	}

	/**
	 * Schaltet die automatische Aktualisierung einmalig ein. Abschalten geht
	 * danach wie bei jedem Plugin in der Pluginliste.
	 */
	public static function enable_auto_update_once() {
		if ( get_option( 'ffbooking_auto_update_enabled' ) ) {
			return;
		}

		$list = (array) get_site_option( 'auto_update_plugins', array() );
		if ( ! in_array( self::basename(), $list, true ) ) {
			$list[] = self::basename();
			update_site_option( 'auto_update_plugins', array_values( array_unique( $list ) ) );
		}

		update_option( 'ffbooking_auto_update_enabled', 1, true );
	}

	/**
	 * Ist die automatische Aktualisierung fuer dieses Plugin an?
	 *
	 * @return bool
	 */
	public static function auto_update_active() {
		return in_array( self::basename(), (array) get_site_option( 'auto_update_plugins', array() ), true );
	}

	/**
	 * Fragt GitHub sofort neu ab, laesst WordPress die Pluginliste neu pruefen
	 * und sagt, ob ein Update ansteht. Fuer den Knopf in den Einstellungen.
	 *
	 * @return array|WP_Error installed, latest, update (bool).
	 */
	public static function check_now() {
		delete_site_transient( self::CACHE );
		$release = self::latest_release( true );
		if ( is_wp_error( $release ) ) {
			return $release;
		}

		// WordPress soll das Ergebnis sofort in Pluginliste und Update-Seite zeigen,
		// nicht erst beim naechsten planmaessigen Lauf. Bestehende Daten bleiben erhalten.
		$current = get_site_transient( 'update_plugins' );
		if ( ! is_object( $current ) ) {
			$current = new stdClass();
		}
		$current->last_checked = 0;
		set_site_transient( 'update_plugins', $current );
		wp_update_plugins();

		return array(
			'installed' => FFBOOKING_VERSION,
			'latest'    => $release['version'],
			'update'    => version_compare( $release['version'], FFBOOKING_VERSION, '>' ),
		);
	}

	/**
	 * Link zum Einspielen: direkt, wenn WordPress das Update schon kennt,
	 * sonst zur Update-Seite, die es beim Aufruf selbst findet.
	 *
	 * @return array url, text.
	 */
	public static function install_link() {
		$current = get_site_transient( 'update_plugins' );
		if ( is_object( $current ) && isset( $current->response[ self::basename() ] ) ) {
			return array(
				wp_nonce_url( self_admin_url( 'update.php?action=upgrade-plugin&plugin=' . self::basename() ), 'upgrade-plugin_' . self::basename() ),
				__( 'Install now', 'fines-finest-booking' ),
			);
		}

		return array( self_admin_url( 'update-core.php' ), __( 'Open the Updates page', 'fines-finest-booking' ) );
	}

	/**
	 * "Erneut pruefen" auf der Update-Seite soll auch unseren Cache leeren.
	 */
	public static function maybe_clear_cache() {
		if ( isset( $_GET['force-check'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification
			delete_site_transient( self::CACHE );
		}
	}

	/**
	 * Knopf "Jetzt nach Updates suchen" in den Einstellungen: fragt GitHub ab und
	 * leitet mit dem passenden Hinweis zurueck.
	 *
	 * @param string $do Aktion aus der Adresse (ffbooking_do).
	 */
	public static function handle_admin_action( $do ) {
		if ( 'check_updates' !== $do ) {
			return;
		}
		check_admin_referer( 'ffbooking_check_updates' );

		$ergebnis = self::check_now();
		if ( is_wp_error( $ergebnis ) ) {
			set_transient( 'ffbooking_admin_error', $ergebnis->get_error_message(), 60 );
			wp_safe_redirect( admin_url( 'admin.php?page=ffbooking-settings&ffbooking_notice=update_check_error' ) );
			exit;
		}

		set_transient( 'ffbooking_admin_error', $ergebnis['latest'], 60 );
		wp_safe_redirect( admin_url( 'admin.php?page=ffbooking-settings&ffbooking_notice=' . ( $ergebnis['update'] ? 'update_available' : 'update_none' ) ) );
		exit;
	}

	/**
	 * Zeile im Einrichtungsstand: Quelle der Updates, installierte und neueste Version, Knopf.
	 */
	public static function render_status_line() {
		$release = self::latest_release();
		$auto    = self::auto_update_active() ? __( 'enabled', 'fines-finest-booking' ) : __( 'disabled', 'fines-finest-booking' );
		?>
		<p class="ffb-status__tz">
		<?php
		if ( is_wp_error( $release ) ) {
			echo esc_html(
				sprintf(
					/* translators: 1: installed version, 2: error message, 3: enabled or disabled */
					__( 'Updates come from GitHub. Installed: %1$s. The latest release could not be read: %2$s Automatic updates: %3$s.', 'fines-finest-booking' ),
					FFBOOKING_VERSION,
					$release->get_error_message(),
					$auto
				)
			);
		} else {
			echo esc_html(
				sprintf(
					/* translators: 1: installed version, 2: latest release version, 3: enabled or disabled */
					__( 'Updates come from GitHub. Installed: %1$s, latest release: %2$s. Automatic updates: %3$s.', 'fines-finest-booking' ),
					FFBOOKING_VERSION,
					$release['version'],
					$auto
				)
			);
		}
		?>
			<a class="button button-small" href="<?php echo esc_url( wp_nonce_url( admin_url( 'admin.php?page=ffbooking-settings&ffbooking_do=check_updates' ), 'ffbooking_check_updates' ) ); ?>"><?php esc_html_e( 'Check for updates now', 'fines-finest-booking' ); ?></a>
		</p>
		<?php
	}

	/**
	 * Hinweistexte fuer die Ergebnisse des Knopfs.
	 *
	 * @param array $map Hinweise der Einstellungsseite, Schluessel => (Art, Text).
	 * @return array
	 */
	public static function add_notices( $map ) {
		$map['update_none']        = array( 'success', __( 'Checked GitHub just now. No update available. Latest release:', 'fines-finest-booking' ) );
		$map['update_available']   = array( 'success', __( 'A newer version is available:', 'fines-finest-booking' ) );
		$map['update_check_error'] = array( 'error', __( 'GitHub could not be checked:', 'fines-finest-booking' ) );

		return $map;
	}

	/**
	 * Bei einem gefundenen Update gleich der Weg zum Einspielen.
	 *
	 * @param array  $link   Bisheriger Link (url, text) oder leer.
	 * @param string $notice Schluessel des Hinweises.
	 * @return array
	 */
	public static function notice_link( $link, $notice ) {
		if ( 'update_available' === $notice ) {
			return self::install_link();
		}

		return $link;
	}

	/**
	 * Schreibt ins Fehlerprotokoll des Plugins.
	 *
	 * @param string $message Meldung.
	 */
	protected static function log( $message ) {
		FFBooking_Google::log( 'GitHub: ' . $message );
	}
}
