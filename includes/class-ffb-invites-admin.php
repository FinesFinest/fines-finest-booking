<?php
/**
 * Reiter "Einrichtung per Link" in den Einstellungen.
 *
 * Je Aufgabe (Google, Brevo, ganztaegige Eintraege) waehlt die Webdesignerin "Mach ich selbst"
 * (Backend wie bisher) oder "Per Link verschicken". Gemischt geht. Je Link gibt es eine Ergaenzung
 * zur Anleitung und eine Vorschau der Einrichtungsseite. Erstellen, Schicken und
 * Widerrufen pruefen manage_options und je Aktion ein eigenes Nonce.
 *
 * @package FinesFinestBooking
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Backend der Einladungslinks.
 */
class FFBooking_Invites_Admin {

	/**
	 * Hooks registrieren.
	 */
	public static function init() {
		add_filter( 'ffbooking_admin_notices', array( __CLASS__, 'notices' ) );
	}

	/**
	 * Name einer Aufgabe.
	 *
	 * @param string $kind Art.
	 * @return string
	 */
	public static function label( $kind ) {
		$namen = array(
			'google' => __( 'Link 1: Google Calendar', 'fines-finest-booking' ),
			'brevo'  => __( 'Link 2: Brevo key', 'fines-finest-booking' ),
			'allday' => __( 'Link 3: All-day entries', 'fines-finest-booking' ),
		);

		return isset( $namen[ $kind ] ) ? $namen[ $kind ] : $kind;
	}

	/**
	 * Name einer Aufgabe ohne Linknummer.
	 *
	 * @param string $kind Art.
	 * @return string
	 */
	public static function task( $kind ) {
		$namen = array(
			'google' => __( 'Connect Google Calendar', 'fines-finest-booking' ),
			'brevo'  => __( 'Enter Brevo key', 'fines-finest-booking' ),
			'allday' => __( 'Decide on all-day entries', 'fines-finest-booking' ),
		);

		return isset( $namen[ $kind ] ) ? $namen[ $kind ] : $kind;
	}

	/**
	 * Hinweise oben auf der Seite.
	 *
	 * @param array $map Bisherige Hinweise.
	 * @return array
	 */
	public static function notices( $map ) {
		$map['invite_saved']   = array( 'success', __( 'Saved.', 'fines-finest-booking' ) );
		$map['invite_sent']    = array( 'success', __( 'Link sent by email.', 'fines-finest-booking' ) );
		$map['invite_created'] = array( 'success', __( 'Link created. Copy it now, it is shown only this once.', 'fines-finest-booking' ) );
		$map['invite_revoked'] = array( 'success', __( 'Link revoked. Data that was already saved stays.', 'fines-finest-booking' ) );
		$map['invite_mailerr'] = array( 'error', __( 'The email could not be sent. The link was created anyway. Copy it below and send it yourself.', 'fines-finest-booking' ) );
		$map['invite_https']   = array( 'error', __( 'Setup by link only works when your website can be reached over https.', 'fines-finest-booking' ) );
		$map['invite_done']    = array( 'warning', __( 'This task is already done. No link was created.', 'fines-finest-booking' ) );
		$map['invite_noemail'] = array( 'error', __( 'Enter the email address for the links at the top first and save.', 'fines-finest-booking' ) );
		$map['invite_note']    = array( 'success', __( 'Addition to the instructions saved.', 'fines-finest-booking' ) );
		$map['invite_google']  = array( 'error', __( 'Link 3 only works once Google is connected.', 'fines-finest-booking' ) );

		return $map;
	}

	/**
	 * Zurueck in den Reiter mit einem Hinweis.
	 *
	 * @param string $notice Hinweis.
	 */
	protected static function back( $notice ) {
		wp_safe_redirect( admin_url( 'admin.php?page=ffbooking-settings&ffbooking_notice=' . $notice . '#ffb-tab-invite' ) );
		exit;
	}

	/**
	 * Formulare des Reiters. Nonce und Rechte prueft FFBooking_Admin::handle_actions().
	 *
	 * @param string $action invite_save oder invite_create.
	 */
	public static function handle_post( $action ) {
		// phpcs:disable WordPress.Security.NonceVerification.Missing -- Nonce prueft FFBooking_Admin::handle_actions() mit check_admin_referer().
		if ( 'invite_save' === $action ) {
			$name    = isset( $_POST['ffb_invite_name'] ) ? sanitize_text_field( wp_unslash( $_POST['ffb_invite_name'] ) ) : '';
			$email   = isset( $_POST['ffb_invite_email'] ) ? sanitize_email( wp_unslash( $_POST['ffb_invite_email'] ) ) : '';
			$modes   = isset( $_POST['ffb_invite_mode'] ) && is_array( $_POST['ffb_invite_mode'] ) ? array_map( 'sanitize_key', wp_unslash( $_POST['ffb_invite_mode'] ) ) : array();

			FFBooking_Invites::save_client( $name, is_email( $email ) ? $email : '' );
			FFBooking_Invites::set_modes( $modes );
			self::back( 'invite_saved' );
		}

		$kind = isset( $_POST['ffb_invite_kind'] ) ? sanitize_key( wp_unslash( $_POST['ffb_invite_kind'] ) ) : '';
		$days = isset( $_POST['ffb_invite_days'] ) ? absint( wp_unslash( $_POST['ffb_invite_days'] ) ) : 0;
		$wie  = isset( $_POST['ffb_invite_send'] ) ? sanitize_key( wp_unslash( $_POST['ffb_invite_send'] ) ) : '';
		$send = 'mail' === $wie;
		$note = isset( $_POST['ffb_invite_note'] ) ? sanitize_textarea_field( wp_unslash( $_POST['ffb_invite_note'] ) ) : null;
		// phpcs:enable

		if ( ! in_array( $kind, FFBooking_Invites::kinds(), true ) ) {
			self::back( 'error' );
		}
		// Die Ergaenzung zaehlt immer, auch wenn danach kein Link entsteht.
		if ( null !== $note ) {
			FFBooking_Invites::save_note( $kind, $note );
		}
		if ( 'save' === $wie ) {
			self::back( 'invite_note' );
		}
		if ( ! FFBooking_Invites::https_ok() ) {
			self::back( 'invite_https' );
		}
		if ( FFBooking_Invites::task_done( $kind ) ) {
			self::back( 'invite_done' );
		}
		if ( 'allday' === $kind && ! FFBooking_Google::is_connected() ) {
			self::back( 'invite_google' );
		}

		$data = FFBooking_Invites::data();
		if ( $send && ! is_email( $data['client']['email'] ) ) {
			self::back( 'invite_noemail' );
		}

		$key = FFBooking_Invites::create( $kind, $days, get_current_user_id() );
		$url = FFBooking_Invites::setup_url( $key );
		$rec = FFBooking_Invites::record( $kind );

		if ( ! $send ) {
			self::remember_link( $kind, $url );
			self::back( 'invite_created' );
		}

		$designer = FFBooking_Invites::designer( $rec );
		$client   = $data['client'];
		$client['note'] = $data['notes'][ $kind ];
		$ok       = FFBooking_Mailer::send_invite( $kind, $client, $url, (int) $rec['expires'], $designer );
		if ( ! $ok ) {
			self::remember_link( $kind, $url );
			self::back( 'invite_mailerr' );
		}

		FFBooking_Invites::mark_mailed( $kind, $data['client']['email'] );
		if ( 'google' === $kind ) {
			// Kopie an die Webdesignerin mit der Weiterleitungs-URI, die im Client der Kundin stehen muss.
			FFBooking_Mailer::send_invite_notice(
				'google_sent',
				$designer['email'],
				array(
					'who'   => '' !== $data['client']['name'] ? $data['client']['name'] : $data['client']['email'],
					'until' => FFBooking_Mailer::format_timestamp( (int) $rec['expires'] ),
				)
			);
		}
		self::back( 'invite_sent' );
	}

	/**
	 * Widerruft einen Link. Nonce und Rechte prueft FFBooking_Admin::handle_actions().
	 *
	 * @param string $kind Art.
	 */
	public static function revoke( $kind ) {
		if ( in_array( $kind, FFBooking_Invites::kinds(), true ) ) {
			FFBooking_Invites::revoke( $kind );
		}
		self::back( 'invite_revoked' );
	}

	/**
	 * Haelt den frischen Link fuer genau eine Anzeige fest, nur fuer die Person, die ihn erstellt hat.
	 * Verschluesselt, denn bis zur Anzeige liegt er in der Datenbank (oder im Objekt-Cache).
	 *
	 * @param string $kind Art.
	 * @param string $url  Link.
	 */
	protected static function remember_link( $kind, $url ) {
		set_transient(
			'ffbooking_invite_link_' . get_current_user_id(),
			array(
				'kind' => $kind,
				'url'  => FFBooking_Secrets::encrypt( $url ),
			),
			10 * MINUTE_IN_SECONDS
		);
	}

	/**
	 * Holt den frischen Link einmal ab und loescht ihn. Laesst er sich nicht entschluesseln, gibt es keinen.
	 *
	 * @return array|null kind und url im Klartext.
	 */
	public static function take_link() {
		$name   = 'ffbooking_invite_link_' . get_current_user_id();
		$frisch = get_transient( $name );
		if ( ! is_array( $frisch ) ) {
			return null;
		}
		delete_transient( $name );

		$url = isset( $frisch['url'] ) ? FFBooking_Secrets::decrypt( $frisch['url'] ) : false;
		if ( ! is_string( $url ) || '' === $url || empty( $frisch['kind'] ) ) {
			return null;
		}

		return array(
			'kind' => (string) $frisch['kind'],
			'url'  => $url,
		);
	}

	/**
	 * Zustand eines Links in Worten, fuer Reiter und Einrichtungsstand.
	 *
	 * @param string $kind Art.
	 * @return string
	 */
	public static function status_text( $kind ) {
		$rec    = FFBooking_Invites::record( $kind );
		$status = FFBooking_Invites::current_status( $kind );

		switch ( $status ) {
			case 'sent':
				$text = ! empty( $rec['mailed'] )
					/* translators: %s: date and time */
					? sprintf( __( 'Sent on %s. Not opened yet.', 'fines-finest-booking' ), FFBooking_Mailer::format_timestamp( (int) $rec['mailed'] ) )
					/* translators: %s: date and time */
					: sprintf( __( 'Link created on %s. Not opened yet.', 'fines-finest-booking' ), FFBooking_Mailer::format_timestamp( (int) $rec['created'] ) );
				break;
			case 'opened':
				/* translators: %s: date and time */
				$text = sprintf( __( 'Opened on %s. Not done yet.', 'fines-finest-booking' ), FFBooking_Mailer::format_timestamp( (int) $rec['opened'] ) );
				break;
			case 'done':
				/* translators: %s: date and time */
				$text = sprintf( __( 'Done on %s.', 'fines-finest-booking' ), FFBooking_Mailer::format_timestamp( (int) $rec['done'] ) );
				break;
			case 'expired':
				$text = __( 'Expired.', 'fines-finest-booking' );
				break;
			case 'locked':
				$text = __( 'Locked after too many failed attempts.', 'fines-finest-booking' );
				break;
			case 'revoked':
				$text = __( 'Revoked.', 'fines-finest-booking' );
				break;
			case 'obsolete':
				$text = __( 'Done in the backend. The link no longer works.', 'fines-finest-booking' );
				break;
			default:
				$text = FFBooking_Invites::task_done( $kind ) ? __( 'Already done. No link needed.', 'fines-finest-booking' ) : __( 'No link sent yet.', 'fines-finest-booking' );
		}

		return $text;
	}

	/**
	 * Gewaehlter Weg in Worten, fuer den Einrichtungsstand.
	 *
	 * @param string $kind Art.
	 * @return string
	 */
	public static function way_text( $kind ) {
		$data = FFBooking_Invites::data();
		if ( 'link' !== $data['mode'][ $kind ] ) {
			return __( 'I do it myself', 'fines-finest-booking' );
		}

		/* translators: %s: status of the link, for example "Sent on 4 December 2026, 10:00. Not opened yet." */
		return sprintf( __( 'By link: %s', 'fines-finest-booking' ), self::status_text( $kind ) );
	}

	/**
	 * Bei "Mach ich selbst": Sprungziel und Beschriftung fuer den passenden Reiter.
	 * Ganztaegige Eintraege haben erst mit verbundenem Google einen Reiter.
	 *
	 * @param string $kind Art.
	 * @return array|null href und text, oder null ohne Ziel.
	 */
	public static function self_target( $kind ) {
		if ( 'google' === $kind ) {
			return array(
				'href' => '#ffb-google',
				'text' => __( 'Go to the Google Calendar tab', 'fines-finest-booking' ),
			);
		}
		if ( 'brevo' === $kind ) {
			return array(
				'href' => '#ffb-tab-brevo',
				'text' => __( 'Go to the Brevo tab', 'fines-finest-booking' ),
			);
		}
		if ( 'allday' === $kind && FFBooking_Google::is_connected() ) {
			return array(
				'href' => '#ffb-tab-allday',
				'text' => __( 'Go to the All-day entries tab', 'fines-finest-booking' ),
			);
		}

		return null;
	}

	/**
	 * Zeile "Einrichtung per Link" im Einrichtungsstand: Weg und Stand je Aufgabe.
	 */
	public static function render_status_overview() {
		$data = FFBooking_Invites::data();

		// Nutzt niemand Links, reicht ein Satz mit Sprung zum Reiter statt drei Zeilen "Mach ich selbst".
		if ( ! in_array( 'link', $data['mode'], true ) ) {
			?>
			<p class="ffb-status__invite ffb-status__invite--none">
				<?php esc_html_e( 'Should someone else connect Google or enter the Brevo key? You can arrange that in the Setup by link tab.', 'fines-finest-booking' ); ?>
				<a class="button button-small" href="#ffb-tab-invite"><?php esc_html_e( 'Go to setup by link', 'fines-finest-booking' ); ?></a>
			</p>
			<?php
			return;
		}
		?>
		<div class="ffb-status__invite">
			<p><strong><?php esc_html_e( 'Setup by link', 'fines-finest-booking' ); ?></strong>
			<a class="button button-small" href="#ffb-tab-invite"><?php esc_html_e( 'Go to setup by link', 'fines-finest-booking' ); ?></a></p>
			<ul>
				<?php
				foreach ( FFBooking_Invites::kinds() as $kind ) :
					$ziel = 'self' === $data['mode'][ $kind ] ? self::self_target( $kind ) : null;
					?>
					<li><?php echo esc_html( self::task( $kind ) . ': ' . self::way_text( $kind ) ); ?>
					<?php if ( $ziel ) : ?>
						<a href="<?php echo esc_attr( $ziel['href'] ); ?>"><?php echo esc_html( $ziel['text'] ); ?></a>
					<?php endif; ?>
					</li>
				<?php endforeach; ?>
			</ul>
			<p class="description"><?php esc_html_e( 'Whether you do a task yourself or send it by link is decided in the Setup by link tab under "Who does what?".', 'fines-finest-booking' ); ?></p>
		</div>
		<?php
	}

	/**
	 * Zusatz zum Status: Konto, Schluesselende, Anzahl, Versand und Ablauf.
	 *
	 * @param string $kind Art.
	 * @return array Zeilen.
	 */
	protected static function status_details( $kind ) {
		$rec    = FFBooking_Invites::record( $kind );
		$status = FFBooking_Invites::current_status( $kind );
		$zeilen = array();

		if ( 'google' === $kind && FFBooking_Google::is_connected() && FFBooking_Google::connected_account() ) {
			/* translators: %s: email address of the connected Google account */
			$zeilen[] = sprintf( __( 'Connected as %s', 'fines-finest-booking' ), FFBooking_Google::connected_account() );
		}
		if ( 'brevo' === $kind && FFBooking_Brevo::is_configured() ) {
			$ende     = FFBooking_Secrets::hint( 'brevo_api_key' );
			/* translators: %s: last four characters of the key */
			$zeilen[] = '' !== $ende ? sprintf( __( 'Key saved, ends in …%s', 'fines-finest-booking' ), $ende ) : __( 'Key saved.', 'fines-finest-booking' );
		}
		if ( 'allday' === $kind && $rec && 'done' === $status && isset( $rec['result']['count'] ) ) {
			$zahl     = (int) $rec['result']['count'];
			/* translators: %d: number of all-day entries */
			$zeilen[] = sprintf( _n( '%d entry decided', '%d entries decided', $zahl, 'fines-finest-booking' ), $zahl );
		}
		if ( $rec && ! empty( $rec['mailed'] ) && ! empty( $rec['mailed_to'] ) ) {
			/* translators: 1: email address, 2: date and time */
			$zeilen[] = sprintf( __( 'Sent to %1$s on %2$s.', 'fines-finest-booking' ), $rec['mailed_to'], FFBooking_Mailer::format_timestamp( (int) $rec['mailed'] ) );
		}
		if ( $rec && FFBooking_Invites::usable( $status ) ) {
			/* translators: %s: date and time */
			$zeilen[] = sprintf( __( 'Valid until %s.', 'fines-finest-booking' ), FFBooking_Mailer::format_timestamp( (int) $rec['expires'] ) );
		}

		return $zeilen;
	}

	/**
	 * Auswahl der Gueltigkeit.
	 *
	 * @param string $kind Art.
	 */
	protected static function days_select( $kind ) {
		$namen = array(
			1  => __( '24 hours', 'fines-finest-booking' ),
			3  => __( '3 days', 'fines-finest-booking' ),
			7  => __( '7 days', 'fines-finest-booking' ),
			14 => __( '14 days', 'fines-finest-booking' ),
		);
		?>
		<label><?php esc_html_e( 'Valid for', 'fines-finest-booking' ); ?>
			<select name="ffb_invite_days">
				<?php foreach ( FFBooking_Invites::allowed_days( $kind ) as $tage ) : ?>
					<option value="<?php echo (int) $tage; ?>" <?php selected( $tage, FFBooking_Invites::default_days( $kind ) ); ?>><?php echo esc_html( $namen[ $tage ] ); ?></option>
				<?php endforeach; ?>
			</select>
		</label>
		<?php
	}

	/**
	 * Der Reiter.
	 */
	public static function render_panel() {
		$data   = FFBooking_Invites::data();
		$https  = FFBooking_Invites::https_ok();
		$frisch = self::take_link();
		?>
		<div class="ffb-panel ffb-invite" data-ffb-panel="invite">
			<h2 id="ffb-invite"><?php esc_html_e( 'Setup by link', 'fines-finest-booking' ); ?></h2>
			<p style="max-width:52em;"><?php esc_html_e( 'Send a link instead of asking for credentials. Whoever gets the link connects the Google Calendar or enters the Brevo key on the page behind it. You do not get to see any credentials, only the status.', 'fines-finest-booking' ); ?></p>
			<p class="description" style="max-width:52em;"><?php esc_html_e( 'Anyone with admin access to this website can technically still read stored keys. The link prevents them from being sent by email or chat.', 'fines-finest-booking' ); ?></p>

			<?php if ( ! $https ) : ?>
				<div class="notice notice-error inline"><p><?php esc_html_e( 'Setup by link only works when your website can be reached over https.', 'fines-finest-booking' ); ?></p></div>
			<?php endif; ?>

			<?php if ( is_array( $frisch ) && ! empty( $frisch['url'] ) ) : ?>
				<div class="notice notice-success inline ffb-invite-once">
					<p><strong><?php echo esc_html( self::label( $frisch['kind'] ) ); ?></strong></p>
					<p><?php esc_html_e( 'Copy the link now. It is shown here only this once.', 'fines-finest-booking' ); ?></p>
					<p class="ffb-copyrow"><code id="ffb-invite-link"><?php echo esc_html( $frisch['url'] ); ?></code>
					<button type="button" class="button button-small ffb-copy" data-ffb-copy="#ffb-invite-link"><?php esc_html_e( 'Copy', 'fines-finest-booking' ); ?></button></p>
					<p class="description"><?php esc_html_e( 'Send it only to the person who should do the task, for example by email. Anyone with the link can do this task until it expires.', 'fines-finest-booking' ); ?></p>
				</div>
			<?php endif; ?>

			<form method="post" action="<?php echo esc_url( admin_url( 'admin.php?page=ffbooking-settings' ) ); ?>">
				<?php wp_nonce_field( 'ffbooking_invite_save' ); ?>
				<input type="hidden" name="ffbooking_action" value="invite_save">
				<h3><?php esc_html_e( 'Who gets the links?', 'fines-finest-booking' ); ?></h3>
				<table class="form-table" role="presentation">
					<tr>
						<th scope="row"><label for="ffb-invite-name"><?php esc_html_e( 'Name', 'fines-finest-booking' ); ?></label></th>
						<td><input id="ffb-invite-name" name="ffb_invite_name" type="text" class="regular-text" value="<?php echo esc_attr( $data['client']['name'] ); ?>"></td>
					</tr>
					<tr>
						<th scope="row"><label for="ffb-invite-email"><?php esc_html_e( 'Email', 'fines-finest-booking' ); ?></label></th>
						<td><input id="ffb-invite-email" name="ffb_invite_email" type="email" class="regular-text" value="<?php echo esc_attr( $data['client']['email'] ); ?>"></td>
					</tr>
</table>

				<h3><?php esc_html_e( 'Who does what?', 'fines-finest-booking' ); ?></h3>
				<table class="form-table" role="presentation">
					<?php foreach ( FFBooking_Invites::kinds() as $kind ) : ?>
						<tr>
							<th scope="row" id="ffb-invite-task-<?php echo esc_attr( $kind ); ?>"><?php echo esc_html( self::task( $kind ) ); ?></th>
							<td>
								<fieldset aria-labelledby="ffb-invite-task-<?php echo esc_attr( $kind ); ?>">
									<label style="margin-right:1.5em;"><input type="radio" name="ffb_invite_mode[<?php echo esc_attr( $kind ); ?>]" value="self" <?php checked( $data['mode'][ $kind ], 'self' ); ?>> <?php esc_html_e( 'I do it myself', 'fines-finest-booking' ); ?></label>
									<label><input type="radio" name="ffb_invite_mode[<?php echo esc_attr( $kind ); ?>]" value="link" <?php checked( $data['mode'][ $kind ], 'link' ); ?>> <?php esc_html_e( 'Send by link', 'fines-finest-booking' ); ?></label>
								</fieldset>
							</td>
						</tr>
					<?php endforeach; ?>
				</table>
				<p class="description"><?php esc_html_e( 'Switching a task back to "I do it myself" makes an open link for it stop working.', 'fines-finest-booking' ); ?></p>
				<?php submit_button( __( 'Save', 'fines-finest-booking' ), 'secondary', 'ffb-invite-save' ); ?>
			</form>

			<?php foreach ( FFBooking_Invites::kinds() as $kind ) : ?>
				<div class="ffb-invite-box">
					<h3><?php echo esc_html( self::label( $kind ) ); ?></h3>
					<?php if ( 'self' === $data['mode'][ $kind ] ) : ?>
						<?php $ziel = self::self_target( $kind ); ?>
						<p><?php esc_html_e( 'You do this yourself.', 'fines-finest-booking' ); ?>
						<?php if ( $ziel ) : ?>
							<a href="<?php echo esc_attr( $ziel['href'] ); ?>" class="ffb-invite-tablink"><?php echo esc_html( $ziel['text'] ); ?></a>
						<?php endif; ?>
						</p>
					<?php else : ?>
						<?php self::render_box( $kind, $data, $https ); ?>
					<?php endif; ?>
				</div>
			<?php endforeach; ?>
		</div>
		<?php
	}

	/**
	 * Eine Aufgabe, die die Kundin per Link erledigt.
	 *
	 * @param string $kind  Art.
	 * @param array  $data  Alle Daten.
	 * @param bool   $https https vorhanden.
	 */
	protected static function render_box( $kind, $data, $https ) {
		$status   = FFBooking_Invites::current_status( $kind );
		$erledigt = FFBooking_Invites::task_done( $kind );
		$sperre   = '';
		if ( 'allday' === $kind && ! FFBooking_Google::is_connected() ) {
			$sperre = __( 'Available once Google is connected. The page at the end of link 1 also offers this step straight away.', 'fines-finest-booking' );
		} elseif ( $erledigt ) {
			$sperre = 'google' === $kind ? __( 'Google is already connected. No link needed.', 'fines-finest-booking' ) : __( 'A Brevo key is already saved. For a new key by link, delete the saved one in the Brevo tab first.', 'fines-finest-booking' );
		}
		?>
		<p><strong><?php echo esc_html( self::status_text( $kind ) ); ?></strong></p>
		<?php foreach ( self::status_details( $kind ) as $zeile ) : ?>
			<p class="description"><?php echo esc_html( $zeile ); ?></p>
		<?php endforeach; ?>

		<?php if ( 'google' === $kind && ! $erledigt ) : ?>
			<?php self::render_google_hint(); ?>
		<?php endif; ?>

		<h4><?php esc_html_e( 'Instructions', 'fines-finest-booking' ); ?></h4>
		<p class="description" style="max-width:52em;"><?php esc_html_e( 'The link opens a page with step-by-step instructions. The email and the page always contain these instructions. You can add something of your own.', 'fines-finest-booking' ); ?></p>
		<p><a class="button" href="<?php echo esc_url( FFBooking_Setup_Page::preview_url( $kind ) ); ?>" target="_blank" rel="noopener"><?php esc_html_e( 'View the instructions behind the link', 'fines-finest-booking' ); ?></a></p>

		<?php if ( '' !== $sperre ) : ?>
			<p class="description"><?php echo esc_html( $sperre ); ?></p>
		<?php elseif ( $https ) : ?>
			<form method="post" action="<?php echo esc_url( admin_url( 'admin.php?page=ffbooking-settings' ) ); ?>" class="ffb-invite-form">
				<?php wp_nonce_field( 'ffbooking_invite_create' ); ?>
				<input type="hidden" name="ffbooking_action" value="invite_create">
				<input type="hidden" name="ffb_invite_kind" value="<?php echo esc_attr( $kind ); ?>">
				<p><label for="ffb-invite-note-<?php echo esc_attr( $kind ); ?>"><strong><?php esc_html_e( 'Addition to the instructions', 'fines-finest-booking' ); ?></strong></label></p>
				<textarea id="ffb-invite-note-<?php echo esc_attr( $kind ); ?>" name="ffb_invite_note" rows="3" class="large-text" maxlength="1000"><?php echo esc_textarea( $data['notes'][ $kind ] ); ?></textarea>
				<p class="description"><?php esc_html_e( 'Optional, at most 1,000 characters, text only. It appears above the instructions in the email and on the page, for example "As discussed on the phone …".', 'fines-finest-booking' ); ?></p>
				<p class="ffb-invite-actions">
					<?php self::days_select( $kind ); ?>
					<button type="submit" class="button button-primary" name="ffb_invite_send" value="mail" <?php disabled( ! is_email( $data['client']['email'] ) ); ?>><?php esc_html_e( 'Send link', 'fines-finest-booking' ); ?></button>
					<?php // Kopiert nichts: legt einen neuen Link an und zeigt ihn nach dem Neuladen einmal zum Kopieren. ?>
					<button type="submit" class="button" name="ffb_invite_send" value="copy"><?php esc_html_e( 'Create and show link', 'fines-finest-booking' ); ?></button>
					<button type="submit" class="button" name="ffb_invite_send" value="save"><?php esc_html_e( 'Save addition only', 'fines-finest-booking' ); ?></button>
				</p>
				<?php if ( FFBooking_Invites::usable( $status ) ) : ?>
					<p class="description"><?php esc_html_e( 'A new link makes the current one stop working.', 'fines-finest-booking' ); ?></p>
				<?php endif; ?>
			</form>
			<?php if ( ! is_email( $data['client']['email'] ) ) : ?>
				<p class="description"><?php esc_html_e( 'To send the link by email, enter the email address for the links at the top and save.', 'fines-finest-booking' ); ?></p>
			<?php endif; ?>
		<?php endif; ?>

		<?php if ( FFBooking_Invites::usable( $status ) ) : ?>
			<p><a class="button button-link-delete" href="<?php echo esc_url( wp_nonce_url( admin_url( 'admin.php?page=ffbooking-settings&ffbooking_do=invite_revoke&kind=' . $kind ), 'ffbooking_invite_revoke' ) ); ?>" onclick="return confirm('<?php echo esc_js( __( 'Revoke the link? It will stop working. Data already saved stays.', 'fines-finest-booking' ) ); ?>');"><?php esc_html_e( 'Revoke link', 'fines-finest-booking' ); ?></a></p>
		<?php endif; ?>

		<?php
		$client         = $data['client'];
		$client['note'] = $data['notes'][ $kind ];
		$vorschau       = FFBooking_Mailer::invite_mail( $kind, $client, FFBooking_Invites::setup_url( str_repeat( '0', 64 ) ), time() + FFBooking_Invites::default_days( $kind ) * DAY_IN_SECONDS );
		?>
		<details class="ffb-invite-preview">
			<summary><?php esc_html_e( 'Preview of the email', 'fines-finest-booking' ); ?></summary>
			<p>
			<?php
			/* translators: %s: subject of the email */
			echo esc_html( sprintf( __( 'Subject: %s', 'fines-finest-booking' ), $vorschau['subject'] ) );
			?>
			</p>
			<?php // Skripte hier nie erlauben: Zusammen mit allow-same-origin waere die Sandbox wirkungslos. ?>
			<iframe title="<?php esc_attr_e( 'Preview of the email', 'fines-finest-booking' ); ?>" sandbox="allow-same-origin" srcdoc="<?php echo esc_attr( $vorschau['html'] ); ?>" style="width:100%;max-width:640px;height:620px;border:1px solid #c3c4c7;background:#fff;"></iframe>
			<p class="description"><?php esc_html_e( 'The email comes from your website. Replies go to your own email address. The preview shows the last saved addition.', 'fines-finest-booking' ); ?></p>
		</details>
		<?php
	}

	/**
	 * Hinweis zur zweiten Weiterleitungs-URI bei Link 1.
	 */
	protected static function render_google_hint() {
		$stand = FFBooking_Google_Check::setup_redirect_state();
		if ( 'missing' === $stand ) :
			?>
			<div class="notice notice-warning inline"><p><?php esc_html_e( 'Google did not find this address at the last check. The person with the link has to enter it exactly like this in their Google client in step 4. Without it, connecting will not work.', 'fines-finest-booking' ); ?></p></div>
		<?php else : ?>
			<p class="description" style="max-width:52em;"><?php esc_html_e( 'The Google client is created in the Google account that owns the calendar. The setup page shows this redirect URI with a copy button. It must be entered in that Google client exactly as shown:', 'fines-finest-booking' ); ?></p>
		<?php endif; ?>
		<p class="ffb-copyrow"><code id="ffb-invite-redirect"><?php echo esc_html( FFBooking_Invites::google_redirect_uri() ); ?></code>
		<button type="button" class="button button-small ffb-copy" data-ffb-copy="#ffb-invite-redirect"><?php esc_html_e( 'Copy', 'fines-finest-booking' ); ?></button></p>
		<?php
	}
}
