<?php
/**
 * Reiter E-Mails und Abschnitt E-Mails beim Termintyp: Karten je Mail mit Editor,
 * Live-Vorschau, Test-Mail und Zuruecksetzen.
 *
 * Vorschau und Test-Mail bauen die Mail mit FFBooking_Mailer::render(), also genau wie der
 * Versand. Noch nicht gespeicherte Eingaben kommen ueber Filter auf die Optionen dazu.
 *
 * @package FinesFinestBooking
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Oberflaeche fuer die Buchungs-Mails.
 */
class FFBooking_Mails_Admin {

	/**
	 * Sprachen der Mails beim Termintyp. Leer heisst wie die Website.
	 *
	 * @return array Locale => Beschriftung.
	 */
	public static function languages() {
		return array(
			''      => __( 'Same as the website', 'fines-finest-booking' ),
			'de_DE' => __( 'German', 'fines-finest-booking' ),
			'en_US' => __( 'English', 'fines-finest-booking' ),
		);
	}

	/**
	 * Hooks fuer Vorschau und Test-Mail.
	 */
	public static function init() {
		add_action( 'wp_ajax_ffbooking_mail_preview', array( __CLASS__, 'ajax_preview' ) );
		add_action( 'wp_ajax_ffbooking_mail_test', array( __CLASS__, 'ajax_test' ) );
	}

	/**
	 * Texte fuer ffb-admin.js.
	 *
	 * @return array
	 */
	public static function script_texts() {
		return array(
			'nonce'        => wp_create_nonce( 'ffbooking_mail' ),
			'loading'      => __( 'Building preview …', 'fines-finest-booking' ),
			'error'        => __( 'The preview could not be loaded.', 'fines-finest-booking' ),
			/* translators: %s: list of placeholders like {foo}, {bar} */
			'unknown'      => __( 'Unknown placeholder: %s. It stays in the email as plain text.', 'fines-finest-booking' ),
			'resetConfirm' => __( 'Reset the texts of this email to the standard? Your own texts for this email are removed when you save.', 'fines-finest-booking' ),
			'resetDone'    => __( 'Reset. Save to keep it.', 'fines-finest-booking' ),
			'sending'      => __( 'Sending …', 'fines-finest-booking' ),
			'linkPrompt'   => __( 'Address of the link (https://…)', 'fines-finest-booking' ),
			'linkText'     => __( 'Link text', 'fines-finest-booking' ),
			'subject'      => __( 'Subject:', 'fines-finest-booking' ),
		);
	}

	/**
	 * Zeile "Technische Hinweise an" im Reiter E-Mails.
	 */
	public static function render_tech_row() {
		$saved = (string) ffbooking_get_setting( 'tech_email', '' );
		?>
		<tr>
			<th scope="row">
				<label for="ffb-techmail"><?php esc_html_e( 'Technical notices to', 'fines-finest-booking' ); ?></label>
				<?php self::question( __( 'Brevo errors, Google interruptions and reminders that could not be deleted go here. The person who gets the bookings only receives emails about bookings. Empty means the administration address of WordPress.', 'fines-finest-booking' ) ); ?>
			</th>
			<td>
				<input id="ffb-techmail" name="ffb[tech_email]" type="email" class="regular-text" value="<?php echo esc_attr( $saved ); ?>" placeholder="<?php echo esc_attr( get_option( 'admin_email' ) ); ?>">
				<p class="description"><?php esc_html_e( 'Usually the address of the person who looks after the website.', 'fines-finest-booking' ); ?></p>
			</td>
		</tr>
		<?php
	}

	/**
	 * Reiter E-Mails unter den bisherigen Feldern: Gestaltung und die Karten.
	 */
	public static function render_global_section() {
		$font    = (string) ffbooking_get_setting( 'mail_font', 'helvetica' );
		$corners = (string) ffbooking_get_setting( 'mail_corners', 'round' );
		$footer  = (string) ffbooking_get_setting( 'mail_footer', '' );
		$logo    = FFBooking_Mailer::logo_position();
		?>
		<h3><?php esc_html_e( 'Look of the emails', 'fines-finest-booking' ); ?></h3>
		<table class="form-table" role="presentation" data-ffb-mail-design>
			<tr>
				<th scope="row"><label for="ffb-mailfont"><?php esc_html_e( 'Font', 'fines-finest-booking' ); ?></label></th>
				<td>
					<select id="ffb-mailfont" name="ffb[mail_font]">
						<?php foreach ( FFBooking_Mailer::fonts() as $key => $info ) : ?>
							<option value="<?php echo esc_attr( $key ); ?>" style="font-family:<?php echo esc_attr( $info['stack'] ); ?>;" <?php selected( $font, $key ); ?>><?php echo esc_html( $info['label'] ); ?></option>
						<?php endforeach; ?>
					</select>
					<p class="description"><?php esc_html_e( 'Only fonts that almost every mail program shows.', 'fines-finest-booking' ); ?></p>
				</td>
			</tr>
			<tr>
				<th scope="row"><?php esc_html_e( 'Corners', 'fines-finest-booking' ); ?></th>
				<td>
					<fieldset class="ffb-choice">
						<legend class="screen-reader-text"><?php esc_html_e( 'Corners', 'fines-finest-booking' ); ?></legend>
						<label><input type="radio" name="ffb[mail_corners]" value="round" <?php checked( 'square' !== $corners ); ?>> <span class="ffb-corner ffb-corner--round" aria-hidden="true"></span> <?php esc_html_e( 'Round', 'fines-finest-booking' ); ?></label>
						<label><input type="radio" name="ffb[mail_corners]" value="square" <?php checked( 'square' === $corners ); ?>> <span class="ffb-corner ffb-corner--square" aria-hidden="true"></span> <?php esc_html_e( 'Square', 'fines-finest-booking' ); ?></label>
					</fieldset>
					<p class="description"><?php esc_html_e( 'For the card and the buttons in the emails.', 'fines-finest-booking' ); ?></p>
				</td>
			</tr>
			<tr>
				<th scope="row"><?php esc_html_e( 'Logo in the emails', 'fines-finest-booking' ); ?></th>
				<td>
					<fieldset class="ffb-choice">
						<legend class="screen-reader-text"><?php esc_html_e( 'Logo in the emails', 'fines-finest-booking' ); ?></legend>
						<label><input type="radio" name="ffb[mail_logo_position]" value="top" <?php checked( 'bottom' !== $logo ); ?>> <?php esc_html_e( 'At the top', 'fines-finest-booking' ); ?></label>
						<label><input type="radio" name="ffb[mail_logo_position]" value="bottom" <?php checked( 'bottom' === $logo ); ?>> <?php esc_html_e( 'At the bottom', 'fines-finest-booking' ); ?></label>
					</fieldset>
					<p class="description">
					<?php
					echo wp_kses(
						sprintf(
							/* translators: %s: link to the tab "Design" */
							__( 'At the bottom it replaces the name of the website, your own footer follows below it. The logo links to your website. You choose it in the tab %s.', 'fines-finest-booking' ),
							'<a href="#ffb-tab-design">' . esc_html__( 'Design', 'fines-finest-booking' ) . '</a>'
						),
						array( 'a' => array( 'href' => array() ) )
					);
					?>
					</p>
				</td>
			</tr>
			<tr>
				<th scope="row">
					<label for="ffb-mailfooter"><?php esc_html_e( 'Footer', 'fines-finest-booking' ); ?></label>
					<?php self::question( __( 'Business emails may need legal details such as company name and address, depending on the legal form. The plugin does not check this.', 'fines-finest-booking' ) ); ?>
				</th>
				<td>
					<?php self::toolbar( false ); ?>
					<textarea id="ffb-mailfooter" name="ffb[mail_footer]" rows="3" class="large-text ffb-mail-text" placeholder="<?php echo esc_attr( wp_specialchars_decode( (string) get_bloginfo( 'name' ), ENT_QUOTES ) ); ?>"><?php echo esc_textarea( FFBooking_Mail_Texts::for_field( $footer ) ); ?></textarea>
					<p class="description"><?php esc_html_e( 'Signature, imprint or contact. Empty shows the name of the website or the logo, if it is at the bottom.', 'fines-finest-booking' ); ?></p>
				</td>
			</tr>
		</table>

		<h3 class="ffb-mails-title">
			<?php esc_html_e( 'The emails', 'fines-finest-booking' ); ?>
			<?php self::question( self::what_the_plugin_sets(), __( 'What the plugin always adds', 'fines-finest-booking' ) ); ?>
		</h3>
		<p class="description"><?php esc_html_e( 'Click an email to edit it. Empty fields use the standard text.', 'fines-finest-booking' ); ?></p>
		<?php
		self::render_cards( 0, null );
	}

	/**
	 * Abschnitt E-Mails im Formular eines Termintyps.
	 *
	 * @param array $event Termintyp (oder Standardwerte fuer einen neuen).
	 * @param int   $id    ID, 0 fuer neu.
	 */
	public static function render_event_section( $event, $id ) {
		$event    = is_array( $event ) ? $event : array();
		$language = isset( $event['mail_language'] ) ? (string) $event['mail_language'] : '';
		$minutes  = isset( $event['reminder_minutes'] ) ? (int) $event['reminder_minutes'] : FFBooking_Cron::DEFAULT_REMINDER_MINUTES;
		$minutes  = FFBooking_Cron::clamp_minutes( $minutes );
		$hours    = intdiv( $minutes, 60 );
		$rest     = $minutes % 60;
		$move     = ! isset( $event['allow_reschedule'] ) || (int) $event['allow_reschedule'];
		$switch   = ! isset( $event['allow_switch_to'] ) || (int) $event['allow_switch_to'];
		$after    = FFBooking_Event_Types::clamp_followup_minutes( isset( $event['followup_minutes'] ) ? $event['followup_minutes'] : 0 );
		?>
		<div class="ffb-event-mails" data-ffb-no-slots>
		<input type="hidden" name="ffb[mail_section]" value="1">
		<h2><?php esc_html_e( 'Emails', 'fines-finest-booking' ); ?></h2>
		<table class="form-table" role="presentation">
			<tr>
				<th scope="row">
					<label for="ffb-maillang"><?php esc_html_e( 'Language of the emails', 'fines-finest-booking' ); ?></label>
					<?php self::question( __( 'Standard texts, date and month names follow this language. Your own texts in the tab Emails only apply with "Same as the website". For another language, enter your own texts below in that language. The emails to you stay in the language of the website.', 'fines-finest-booking' ) ); ?>
				</th>
				<td>
					<select id="ffb-maillang" name="ffb[mail_language]" data-ffb-mail-language>
						<?php foreach ( self::languages() as $code => $label ) : ?>
							<option value="<?php echo esc_attr( $code ); ?>" <?php selected( $language, $code ); ?>><?php echo esc_html( $label ); ?></option>
						<?php endforeach; ?>
						<?php if ( '' !== $language && ! array_key_exists( $language, self::languages() ) ) : ?>
							<option value="<?php echo esc_attr( $language ); ?>" selected><?php echo esc_html( $language ); ?></option>
						<?php endif; ?>
					</select>
					<?php if ( '' !== $language && ! self::language_available( $language ) ) : ?>
						<p class="description ffb-warn"><?php esc_html_e( 'The language files for this language are missing on this website, so the emails stay in English. Install the language under Settings, General.', 'fines-finest-booking' ); ?></p>
					<?php else : ?>
						<p class="description"><?php esc_html_e( 'For the emails to the person who books.', 'fines-finest-booking' ); ?></p>
					<?php endif; ?>
				</td>
			</tr>
			<tr>
				<th scope="row">
					<?php esc_html_e( 'Reminder', 'fines-finest-booking' ); ?>
					<?php self::question( self::cron_explanation() ); ?>
				</th>
				<td>
					<fieldset class="ffb-reminder-time">
						<legend class="screen-reader-text"><?php esc_html_e( 'Reminder', 'fines-finest-booking' ); ?></legend>
						<label><input name="ffb[reminder_hours]" type="number" min="0" max="720" class="small-text" value="<?php echo (int) $hours; ?>"> <?php esc_html_e( 'hrs.', 'fines-finest-booking' ); ?></label>
						<label><input name="ffb[reminder_mins]" type="number" min="0" max="59" class="small-text" value="<?php echo (int) $rest; ?>"> <?php esc_html_e( 'min. before the appointment', 'fines-finest-booking' ); ?></label>
					</fieldset>
					<?php if ( self::reminder_via_brevo( $id ) ) : ?>
						<p class="description"><?php esc_html_e( 'Between 5 minutes and 30 days. Brevo sends the reminder on time.', 'fines-finest-booking' ); ?></p>
					<?php else : ?>
						<p class="description"><?php echo esc_html( self::cron_sentence() ); ?></p>
					<?php endif; ?>
				</td>
			</tr>
			<tr>
				<th scope="row">
					<?php esc_html_e( 'Email after the appointment', 'fines-finest-booking' ); ?>
				</th>
				<td>
					<fieldset class="ffb-reminder-time">
						<legend class="screen-reader-text"><?php esc_html_e( 'Email after the appointment', 'fines-finest-booking' ); ?></legend>
						<label><input name="ffb[followup_hours]" type="number" min="0" max="720" class="small-text" value="<?php echo (int) intdiv( $after, 60 ); ?>"> <?php esc_html_e( 'hrs.', 'fines-finest-booking' ); ?></label>
						<label><input name="ffb[followup_mins]" type="number" min="0" max="59" class="small-text" value="<?php echo (int) ( $after % 60 ); ?>"> <?php esc_html_e( 'min. after the appointment ends', 'fines-finest-booking' ); ?></label>
					</fieldset>
					<p class="description"><?php esc_html_e( 'Between 5 minutes and 30 days.', 'fines-finest-booking' ); ?></p>
					<p>
						<strong><?php echo esc_html( FFBooking_Followup::enabled( $event ) ? __( 'Currently on.', 'fines-finest-booking' ) : __( 'Currently off.', 'fines-finest-booking' ) ); ?></strong>
						<a href="#ffb-card-followup" data-ffb-open-card><?php echo esc_html( FFBooking_Followup::enabled( $event ) ? __( 'Switch it off in the card “After the appointment”', 'fines-finest-booking' ) : __( 'Switch it on in the card “After the appointment”', 'fines-finest-booking' ) ); ?></a>
					</p>
				</td>
			</tr>
			<tr>
				<th scope="row">
					<?php esc_html_e( 'Rescheduling', 'fines-finest-booking' ); ?>
					<?php self::question( __( 'The emails then contain a link "Reschedule". The person picks a new time without cancelling and booking again. If they may also switch the appointment type, they only see types that allow it here.', 'fines-finest-booking' ) ); ?>
				</th>
				<td>
					<label><input type="checkbox" name="ffb[allow_reschedule]" value="1" <?php checked( $move ); ?>> <?php esc_html_e( 'Allow rescheduling', 'fines-finest-booking' ); ?></label><br>
					<label><input type="checkbox" name="ffb[allow_switch_to]" value="1" <?php checked( $switch ); ?>> <?php esc_html_e( 'Allow switching to this appointment type when rescheduling', 'fines-finest-booking' ); ?></label>
					<p class="description" data-ffb-approval-note<?php echo empty( $event['requires_approval'] ) ? ' hidden' : ''; ?>><?php esc_html_e( 'Both have no effect as long as “Confirm bookings first” is on: the person can cancel these appointments, but not move them, and nobody can switch to this appointment type.', 'fines-finest-booking' ); ?></p>
				</td>
			</tr>
		</table>

		<h3 class="ffb-mails-title"><?php esc_html_e( 'Own texts for this appointment type', 'fines-finest-booking' ); ?></h3>
		<p class="description">
		<?php
		echo wp_kses(
			sprintf(
				/* translators: %s: link to the tab "Emails" in the settings */
				__( 'Empty fields use the texts from the tab %s.', 'fines-finest-booking' ),
				'<a href="' . esc_url( admin_url( 'admin.php?page=ffbooking-settings#ffb-tab-mails' ) ) . '">' . esc_html__( 'Emails', 'fines-finest-booking' ) . '</a>'
			),
			array( 'a' => array( 'href' => array() ) )
		);
		?>
		</p>
		<?php self::render_cards( $id, $event ); ?>
		</div>
		<?php
	}

	/**
	 * Die Karten, eine je Mail, gruppiert nach Empfaenger*in.
	 *
	 * @param int        $event_id Termintyp-ID, 0 global.
	 * @param array|null $event    Termintyp, null global.
	 */
	protected static function render_cards( $event_id, $event ) {
		$groups = array(
			array( __( 'To the person who books', 'fines-finest-booking' ), FFBooking_Mail_Texts::CUSTOMER_KEYS ),
			array( __( 'To you', 'fines-finest-booking' ), FFBooking_Mail_Texts::OPERATOR_KEYS ),
		);

		foreach ( $groups as $group ) {
			echo '<h4 class="ffb-mail-group">' . esc_html( $group[0] ) . '</h4>';
			echo '<div class="ffb-mail-cards">';
			foreach ( $group[1] as $key ) {
				self::render_card( $key, $event_id, $event );
			}
			echo '</div>';
		}
	}

	/**
	 * Eine Karte: Kopf mit Name und Zustand, darin Editor, Vorschau und Knoepfe.
	 *
	 * @param string     $key      Mail-Schluessel.
	 * @param int        $event_id Termintyp-ID, 0 global.
	 * @param array|null $event    Termintyp, null global.
	 */
	protected static function render_card( $key, $event_id, $event ) {
		$is_event = null !== $event;
		$prefix   = $is_event ? 'ffb[mail_texts][' . $key . ']' : 'ffb_mail[' . $key . ']';
		$own      = $is_event ? FFBooking_Mail_Texts::event_texts( $event ) : FFBooking_Mail_Texts::global_texts();
		$own      = isset( $own[ $key ] ) ? $own[ $key ] : array();
		$inherit  = self::inherited_texts( $key, $event );
		$id_base  = 'ffb-mail-' . $key . '-' . (int) $event_id;
		$state    = self::card_state( $key, $own, $is_event );

		$labels = array(
			'subject' => __( 'Subject', 'fines-finest-booking' ),
			'heading' => __( 'Heading', 'fines-finest-booking' ),
			'intro'   => __( 'Text above the details', 'fines-finest-booking' ),
			'outro'   => __( 'Text below the details', 'fines-finest-booking' ),
		);
		// Diese Mail hat keinen Block mit Termindaten.
		if ( 'followup' === $key ) {
			$labels['intro'] = __( 'Text', 'fines-finest-booking' );
			$labels['outro'] = __( 'More text, for example links to documents', 'fines-finest-booking' );
		}
		?>
		<details class="ffb-mail-card" id="ffb-card-<?php echo esc_attr( $key ); ?>" data-ffb-mail="<?php echo esc_attr( $key ); ?>" data-ffb-event="<?php echo (int) $event_id; ?>">
			<summary>
				<span class="ffb-mail-card__name"><?php echo esc_html( FFBooking_Mail_Texts::label( $key ) ); ?></span>
				<span class="ffb-mail-card__state ffb-mail-card__state--<?php echo esc_attr( $state[0] ); ?>"><?php echo esc_html( $state[1] ); ?></span>
			</summary>
			<div class="ffb-mail-card__body">
				<?php
				/**
				 * In jeder Karte nach der Wahl des Wegs. Paket 3 zeigt hier die Brevo-Auswahl.
				 * Danach kommt "Diese E-Mail verschicken", dann die Texte der Plugin-Mail in .ffb-mail-fallback.
				 *
				 * @param string $key           Mail-Schluessel.
				 * @param int    $event_type_id Termintyp-ID, 0 global oder ein neuer Termintyp.
				 * @param bool   $is_event      Karte eines Termintyps. Mit ID 0 ist es das Formular "Neuer Termintyp".
				 */
				do_action( 'ffbooking_mail_card_after_mode', $key, (int) $event_id, $is_event );
				?>
				<?php
				// Ausserhalb des Blocks mit den Texten: Der Haken gilt auch, wenn Brevo verschickt.
				if ( FFBooking_Mail_Texts::is_switchable( $key ) ) {
					self::render_send_field( $key, $prefix, $own, $is_event, $id_base );
				}
				if ( 'followup' === $key ) {
					echo '<p class="description">' . esc_html__( 'Off until you switch it on. Thanks and documents belong to the appointment. Offers or asking for a review can count as advertising and may need consent.', 'fines-finest-booking' ) . '</p>';
					if ( ! $is_event ) {
						echo '<p class="description">' . esc_html__( 'How long after the appointment it goes out is set for each appointment type, in the section Emails.', 'fines-finest-booking' )
							. ' <a href="' . esc_url( admin_url( 'admin.php?page=ffbooking-event-types' ) ) . '">' . esc_html__( 'Open appointment types', 'fines-finest-booking' ) . '</a></p>';
					}
				}
				// Wann die Erinnerung rausgeht, steht nicht hier, sondern beim Termintyp. Der Link fuehrt direkt dorthin.
				if ( 'reminder' === $key && ! $is_event ) {
					echo '<p class="description">' . esc_html__( 'When the reminder goes out is set for each appointment type, in the section Emails.', 'fines-finest-booking' )
						. ' <a href="' . esc_url( admin_url( 'admin.php?page=ffbooking-event-types' ) ) . '">' . esc_html__( 'Open appointment types', 'fines-finest-booking' ) . '</a></p>';
				}
				?>
				<div class="ffb-mail-card__grid">
					<div class="ffb-mail-plugin-fields">
						<?php // Offen, solange das Plugin verschickt. Bei einer Brevo-Vorlage klappt das Skript von Paket 3 den Block zu. ?>
						<details class="ffb-mail-fallback" open>
						<?php // Gilt auch, wenn die gewaehlte Brevo-Vorlage geloescht ist: Dann geht ebenfalls diese Mail raus. ?>
						<?php if ( in_array( $key, FFBooking_Mail_Texts::REQUEST_KEYS, true ) ) : ?>
							<summary><?php esc_html_e( 'Texts of this email. It only goes out for appointment types whose bookings you confirm first.', 'fines-finest-booking' ); ?></summary>
						<?php else : ?>
							<summary><?php esc_html_e( 'Texts of the plugin email. It goes out whenever Brevo does not send this email.', 'fines-finest-booking' ); ?></summary>
						<?php endif; ?>

						<?php foreach ( array( 'subject', 'heading' ) as $field ) : ?>
							<p class="ffb-mail-field">
								<label for="<?php echo esc_attr( $id_base . '-' . $field ); ?>"><?php echo esc_html( $labels[ $field ] ); ?></label>
								<input id="<?php echo esc_attr( $id_base . '-' . $field ); ?>" type="text" class="large-text" name="<?php echo esc_attr( $prefix . '[' . $field . ']' ); ?>" value="<?php echo esc_attr( isset( $own[ $field ] ) ? $own[ $field ] : '' ); ?>" placeholder="<?php echo esc_attr( $inherit[ $field ] ); ?>" data-ffb-mail-field="<?php echo esc_attr( $field ); ?>">
							</p>
						<?php endforeach; ?>

						<div class="ffb-mail-placeholders" role="group" aria-label="<?php esc_attr_e( 'Insert placeholder', 'fines-finest-booking' ); ?>">
							<span class="ffb-mail-placeholders__label"><?php esc_html_e( 'Insert:', 'fines-finest-booking' ); ?></span>
							<?php
							$names = FFBooking_Placeholders::labels();
							foreach ( FFBooking_Placeholders::names( $key ) as $name ) :
								?>
								<button type="button" class="button button-small" data-ffb-insert="<?php echo esc_attr( '{' . $name . '}' ); ?>" title="<?php echo esc_attr( '{' . $name . '}' ); ?>"><?php echo esc_html( isset( $names[ $name ] ) ? $names[ $name ] : $name ); ?></button>
							<?php endforeach; ?>
						</div>

						<?php foreach ( array( 'intro', 'outro' ) as $field ) : ?>
							<div class="ffb-mail-field">
								<label for="<?php echo esc_attr( $id_base . '-' . $field ); ?>"><?php echo esc_html( $labels[ $field ] ); ?></label>
								<?php self::toolbar( true ); ?>
								<textarea id="<?php echo esc_attr( $id_base . '-' . $field ); ?>" rows="4" class="large-text ffb-mail-text" name="<?php echo esc_attr( $prefix . '[' . $field . ']' ); ?>" placeholder="<?php echo esc_attr( $inherit[ $field ] ); ?>" data-ffb-mail-field="<?php echo esc_attr( $field ); ?>"><?php echo esc_textarea( FFBooking_Mail_Texts::for_field( isset( $own[ $field ] ) ? $own[ $field ] : '' ) ); ?></textarea>
							</div>
						<?php endforeach; ?>
						<p class="description"><?php esc_html_e( 'An empty line starts a new paragraph. An empty field uses the standard text. To leave a text out, type a single hyphen (-).', 'fines-finest-booking' ); ?></p>
						<p class="ffb-mail-unknown ffb-warn" data-ffb-mail-unknown hidden></p>

						<p class="ffb-mail-actions">
							<button type="button" class="button" data-ffb-mail-test><?php esc_html_e( 'Test email to me', 'fines-finest-booking' ); ?></button>
							<button type="button" class="button-link button-link-delete" data-ffb-mail-reset><?php esc_html_e( 'Reset to standard', 'fines-finest-booking' ); ?></button>
							<span class="ffb-mail-status" data-ffb-mail-status role="status"></span>
						</p>
						</details>
					</div>
					<?php
					// allow-same-origin nur fuer das Logo: Ohne es gilt die Vorschau als fremde Seite und Server, die Bilder
					// nur der eigenen Website geben (Cross-Origin-Resource-Policy), sperren es. Skripte bleiben gesperrt und duerfen es
					// auch nie sein: Beides zusammen machte die Sandbox wirkungslos.
					?>
					<div class="ffb-mail-preview">
						<p class="ffb-mail-preview__subject" data-ffb-mail-subject></p>
						<iframe class="ffb-mail-preview__frame" title="<?php echo esc_attr( sprintf( /* translators: %s: name of the email */ __( 'Preview: %s', 'fines-finest-booking' ), FFBooking_Mail_Texts::label( $key ) ) ); ?>" sandbox="allow-same-origin" data-ffb-mail-frame></iframe>
						<p class="description"><?php esc_html_e( 'Sample data. The preview is built exactly like the real email.', 'fines-finest-booking' ); ?></p>
					</div>
				</div>
			</div>
		</details>
		<?php
	}

	/**
	 * Haken "verschicken" (global) oder Auswahl mit drei Stufen (Termintyp).
	 *
	 * @param string $key      Mail-Schluessel.
	 * @param string $prefix   Feldname bis zur Mail.
	 * @param array  $own      Gespeicherte Werte dieser Mail.
	 * @param bool   $is_event Beim Termintyp.
	 * @param string $id_base  Grundlage fuer IDs.
	 */
	protected static function render_send_field( $key, $prefix, $own, $is_event, $id_base ) {
		if ( ! $is_event ) {
			$on = isset( $own['send'] ) ? (bool) $own['send'] : FFBooking_Mail_Texts::default_on( $key );
			?>
			<p class="ffb-mail-field ffb-mail-send">
				<input type="hidden" name="<?php echo esc_attr( $prefix . '[send]' ); ?>" value="0">
				<label><input type="checkbox" name="<?php echo esc_attr( $prefix . '[send]' ); ?>" value="1" <?php checked( $on ); ?> data-ffb-mail-send> <?php esc_html_e( 'Send this email', 'fines-finest-booking' ); ?></label>
			</p>
			<?php
			return;
		}

		$value  = isset( $own['send'] ) ? (string) $own['send'] : '';
		$global = FFBooking_Mail_Texts::enabled( $key, 0 );
		?>
		<p class="ffb-mail-field ffb-mail-send">
			<label for="<?php echo esc_attr( $id_base . '-send' ); ?>"><?php esc_html_e( 'Send this email', 'fines-finest-booking' ); ?></label>
			<select id="<?php echo esc_attr( $id_base . '-send' ); ?>" name="<?php echo esc_attr( $prefix . '[send]' ); ?>" data-ffb-mail-send>
				<option value="" <?php selected( $value, '' ); ?>><?php echo esc_html( $global ? __( 'As in the settings (on)', 'fines-finest-booking' ) : __( 'As in the settings (off)', 'fines-finest-booking' ) ); ?></option>
				<option value="on" <?php selected( $value, 'on' ); ?>><?php esc_html_e( 'On', 'fines-finest-booking' ); ?></option>
				<option value="off" <?php selected( $value, 'off' ); ?>><?php esc_html_e( 'Off', 'fines-finest-booking' ); ?></option>
			</select>
		</p>
		<?php
	}

	/**
	 * Kleine Leiste fuer Fett, Kursiv und Link. Wirkt auf das naechste Textfeld.
	 *
	 * @param bool $italic Mit Kursiv.
	 */
	protected static function toolbar( $italic ) {
		?>
		<span class="ffb-mail-toolbar" role="group" aria-label="<?php esc_attr_e( 'Formatting', 'fines-finest-booking' ); ?>">
			<button type="button" class="button button-small" data-ffb-format="strong" aria-label="<?php esc_attr_e( 'Bold', 'fines-finest-booking' ); ?>"><strong>B</strong></button>
			<?php if ( $italic ) : ?>
				<button type="button" class="button button-small" data-ffb-format="em" aria-label="<?php esc_attr_e( 'Italic', 'fines-finest-booking' ); ?>"><em>I</em></button>
			<?php endif; ?>
			<button type="button" class="button button-small" data-ffb-format="a"><?php esc_html_e( 'Link', 'fines-finest-booking' ); ?></button>
		</span>
		<?php
	}

	/**
	 * Fragezeichen, das einen Hinweis aufklappt. Geht ohne JavaScript und mit Tastatur.
	 *
	 * @param string $text  Hinweis, einfaches HTML erlaubt.
	 * @param string $title Name des Knopfs fuer Screenreader.
	 */
	public static function question( $text, $title = '' ) {
		if ( '' === $title ) {
			$title = __( 'Show explanation', 'fines-finest-booking' );
		}
		?>
		<details class="ffb-q">
			<summary title="<?php echo esc_attr( $title ); ?>"><span aria-hidden="true">?</span><span class="screen-reader-text"><?php echo esc_html( $title ); ?></span></summary>
			<div class="ffb-q__text"><?php echo wp_kses_post( wpautop( $text ) ); ?></div>
		</details>
		<?php
	}

	/**
	 * Was das Plugin in jede Mail setzt, fuer den Hinweis ueber den Karten.
	 *
	 * @return string HTML.
	 */
	protected static function what_the_plugin_sets() {
		return '<p>' . esc_html__( 'Logo, colour bar, the block with date, time, duration and location, the video call button, the cancel and reschedule links and the footer. The confirmation, the rescheduled and the cancellation email to the person who books also carry a calendar file. So the confirmation, the reminder and the rescheduled email always contain a cancel link.', 'fines-finest-booking' ) . '</p>'
			. '<p>' . esc_html__( 'The email after the appointment carries the logo, a button to book again and the footer, but no appointment block and no cancel link.', 'fines-finest-booking' ) . '</p>'
			. '<p>' . esc_html__( 'If emails go out through Brevo (also through an SMTP plugin), Brevo counts opens and clicks. Only the Enterprise plan can switch this off. The cancel link stays safe: nothing is cancelled until the person clicks "Yes, cancel appointment".', 'fines-finest-booking' ) . '</p>';
	}

	/**
	 * Hinweis zu WP-Cron beim Erinnerungsfeld.
	 *
	 * @return string
	 */
	protected static function cron_sentence() {
		return sprintf(
			/* translators: %s: address of wp-cron.php */
			__( 'WordPress only sends the reminder when someone visits the website. For reminders on time, ask your host to call the address %s automatically every 15 minutes (a so-called cron job), or choose a Brevo template for the reminder.', 'fines-finest-booking' ),
			function_exists( 'site_url' ) ? site_url( 'wp-cron.php' ) : 'wp-cron.php'
		);
	}

	/**
	 * Meldung, wenn die Test-Mail nicht rausging. Fuer den Knopf in der Karte und den in den Einstellungen.
	 *
	 * @return string
	 */
	public static function test_mail_failed_text() {
		return __( 'The test email could not be sent. Your website cannot send emails right now. This is usually down to the hosting. Ask your host whether the website may send emails, or set up a plugin for sending email, for example WP Mail SMTP. Then send the test email again.', 'fines-finest-booking' );
	}

	/**
	 * Ausfuehrlicher Hinweis zur Erinnerung mit dem letzten Lauf.
	 *
	 * @return string HTML.
	 */
	protected static function cron_explanation() {
		$last = (int) get_option( FFBooking_Cron::LAST_RUN_OPTION, 0 );
		$text = '<p>' . esc_html__( 'Between 5 minutes and 30 days before the appointment. A new value applies to all appointments of this type that have not been reminded yet. Whoever books later than that gets no reminder. To switch the reminder off, use "Send this email" in the card Reminder below.', 'fines-finest-booking' ) . '</p>';

		if ( $last ) {
			/* translators: %s: date and time of the last run */
			$text .= '<p>' . esc_html( sprintf( __( 'Last run of the reminder task: %s.', 'fines-finest-booking' ), wp_date( get_option( 'date_format' ) . ', ' . get_option( 'time_format' ), $last ) ) ) . '</p>';
		} else {
			$text .= '<p>' . esc_html__( 'The reminder task has not run yet.', 'fines-finest-booking' ) . '</p>';
		}

		return $text;
	}

	/**
	 * Verschickt Brevo die Erinnerung dieses Termintyps? Paket 3 antwortet ueber den Filter.
	 *
	 * @param int $event_id Termintyp-ID.
	 * @return bool
	 */
	protected static function reminder_via_brevo( $event_id ) {
		/**
		 * Ob die Erinnerung des Termintyps als Brevo-Vorlage rausgeht. Dann entfaellt der Hinweis zu WP-Cron.
		 *
		 * @param bool $via_brevo Standard false.
		 * @param int  $event_id  Termintyp-ID, 0 fuer einen neuen.
		 */
		return (bool) apply_filters( 'ffbooking_reminder_via_brevo', false, (int) $event_id );
	}

	/**
	 * Liegen Sprachdateien fuer diese Sprache vor? Fuer den Hinweis beim Termintyp.
	 *
	 * @param string $locale Locale.
	 * @return bool
	 */
	public static function language_available( $locale ) {
		if ( '' === $locale || 0 === strpos( $locale, 'en_' ) ) {
			return true;
		}
		if ( ! function_exists( 'get_available_languages' ) || ! in_array( $locale, get_available_languages(), true ) ) {
			return false;
		}

		$file = 'fines-finest-booking-' . $locale;
		$dirs = array( FFBOOKING_DIR . 'languages/' );
		if ( defined( 'WP_LANG_DIR' ) ) {
			$dirs[] = trailingslashit( WP_LANG_DIR ) . 'plugins/';
		}
		foreach ( $dirs as $dir ) {
			if ( file_exists( $dir . $file . '.mo' ) || file_exists( $dir . $file . '.l10n.php' ) ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Texte, die gelten, wenn die Felder der Karte leer bleiben. Stehen grau in den Feldern.
	 *
	 * Global: Standardtexte in der Sprache der Website. Termintyp: globale Texte oder Standard,
	 * in der Sprache des Termintyps.
	 *
	 * @param string     $key   Mail-Schluessel.
	 * @param array|null $event Termintyp, null global.
	 * @return array subject, heading, intro, outro.
	 */
	public static function inherited_texts( $key, $event ) {
		$locale = null === $event ? FFBooking_Mailer::mail_locale( $key, null ) : FFBooking_Mailer::mail_locale( $key, $event );

		$switched = false;
		if ( function_exists( 'switch_to_locale' ) && function_exists( 'determine_locale' ) && determine_locale() !== $locale ) {
			$switched = switch_to_locale( $locale );
		}

		if ( null === $event ) {
			$texts = FFBooking_Mail_Texts::defaults( $key );
		} else {
			$event['mail_texts'] = array();
			$texts               = FFBooking_Mail_Texts::get( $key, $event );
		}

		if ( $switched && function_exists( 'restore_previous_locale' ) ) {
			restore_previous_locale();
		}

		return $texts;
	}

	/**
	 * Zustand im Kopf der Karte.
	 *
	 * @param string $key      Mail-Schluessel.
	 * @param array  $own      Gespeicherte Werte dieser Mail.
	 * @param bool   $is_event Beim Termintyp.
	 * @return array Klasse und Text.
	 */
	public static function card_state( $key, $own, $is_event ) {
		if ( FFBooking_Mail_Texts::is_switchable( $key ) && isset( $own['send'] ) ) {
			if ( $is_event && 'off' === $own['send'] ) {
				return array( 'off', __( 'Off', 'fines-finest-booking' ) );
			}
			if ( ! $is_event && false === $own['send'] ) {
				return array( 'off', __( 'Off', 'fines-finest-booking' ) );
			}
		}
		// Ab Werk aus: ohne gespeicherten Haken steht "Aus" im Kopf der globalen Karte.
		if ( ! $is_event && ! isset( $own['send'] ) && ! FFBooking_Mail_Texts::default_on( $key ) ) {
			return array( 'off', __( 'Off', 'fines-finest-booking' ) );
		}
		// Bei der Mail, die ab Werk aus ist, zaehlt zuerst, ob sie rausgeht, dann erst, woher der Text kommt.
		if ( ! $is_event && ! FFBooking_Mail_Texts::default_on( $key ) ) {
			return array( 'on', __( 'On', 'fines-finest-booking' ) );
		}

		foreach ( FFBooking_Mail_Texts::FIELDS as $field ) {
			if ( isset( $own[ $field ] ) && '' !== $own[ $field ] ) {
				return array( 'own', __( 'Own text', 'fines-finest-booking' ) );
			}
		}

		return $is_event
			? array( 'inherit', __( 'As in the settings', 'fines-finest-booking' ) )
			: array( 'standard', __( 'Standard text', 'fines-finest-booking' ) );
	}

	/**
	 * Felder des Abschnitts E-Mails aus dem Termintyp-Formular fuer FFBooking_Event_Types::save().
	 *
	 * @param array $input Rohes Formular-Array ffb, ohne Schraegstriche.
	 * @return array mail_texts, mail_language, reminder_minutes, allow_reschedule, allow_switch_to, dazu
	 *               followup_minutes, wenn die Felder mitgeschickt wurden.
	 */
	public static function event_data_from_input( $input ) {
		$hours   = isset( $input['reminder_hours'] ) ? max( 0, (int) $input['reminder_hours'] ) : 24;
		$minutes = isset( $input['reminder_mins'] ) ? max( 0, (int) $input['reminder_mins'] ) : 0;
		$total   = max( FFBooking_Cron::MIN_REMINDER_MINUTES, min( FFBooking_Cron::MAX_REMINDER_MINUTES, $hours * 60 + $minutes ) );

		$data = array(
			'mail_texts'       => isset( $input['mail_texts'] ) && is_array( $input['mail_texts'] ) ? $input['mail_texts'] : array(),
			'mail_language'    => FFBooking_Event_Types::clean_language( isset( $input['mail_language'] ) ? $input['mail_language'] : '' ),
			'reminder_minutes' => $total,
			'allow_reschedule' => ! empty( $input['allow_reschedule'] ),
			'allow_switch_to'  => ! empty( $input['allow_switch_to'] ),
		);

		// Ohne die Felder (alter Aufruf) bleibt die gespeicherte Zeit.
		if ( isset( $input['followup_hours'] ) || isset( $input['followup_mins'] ) ) {
			$data['followup_minutes'] = max( self::MIN_FOLLOWUP_MINUTES, min( FFBooking_Event_Types::MAX_FOLLOWUP_MINUTES, self::followup_input( $input ) ) );
		}

		return $data;
	}

	/**
	 * Kuerzeste Zeit zwischen Terminende und Mail.
	 */
	const MIN_FOLLOWUP_MINUTES = 5;

	/**
	 * Eingegebene Zeit nach Terminende in Minuten, ohne Grenzen.
	 *
	 * @param array $input Rohes Formular-Array ffb.
	 * @return int
	 */
	protected static function followup_input( $input ) {
		$hours   = isset( $input['followup_hours'] ) ? max( 0, (int) $input['followup_hours'] ) : 0;
		$minutes = isset( $input['followup_mins'] ) ? max( 0, (int) $input['followup_mins'] ) : 0;

		return $hours * 60 + $minutes;
	}

	/**
	 * Hinweis, wenn die Zeit der Mail nach dem Termin angepasst wurde.
	 *
	 * @param array $input Rohes Formular-Array ffb.
	 * @return string Leer, wenn nichts angepasst wurde.
	 */
	public static function followup_note( $input ) {
		if ( ! isset( $input['followup_hours'] ) && ! isset( $input['followup_mins'] ) ) {
			return '';
		}
		$total = self::followup_input( $input );

		if ( $total < self::MIN_FOLLOWUP_MINUTES ) {
			return sprintf(
				/* translators: %d: number of minutes */
				__( 'The time for the email after the appointment was below the minimum and is now %d minutes after it ends.', 'fines-finest-booking' ),
				self::MIN_FOLLOWUP_MINUTES
			);
		}
		if ( $total > FFBooking_Event_Types::MAX_FOLLOWUP_MINUTES ) {
			return sprintf(
				/* translators: %d: number of days */
				__( 'The time for the email after the appointment was above the maximum and is now %d days after it ends.', 'fines-finest-booking' ),
				(int) ( FFBooking_Event_Types::MAX_FOLLOWUP_MINUTES / 1440 )
			);
		}

		return '';
	}

	/**
	 * Hinweis, wenn die eingegebene Erinnerungszeit ausserhalb der Grenzen lag und angepasst wurde.
	 * Wer mit 0 abschalten wollte, erinnerte sonst still fuenf Minuten vorher.
	 *
	 * @param array $input Rohes Formular-Array ffb, ohne Schraegstriche.
	 * @return string Leer, wenn nichts angepasst wurde.
	 */
	public static function reminder_note( $input ) {
		return trim( self::reminder_time_note( $input ) . ' ' . self::followup_note( $input ) );
	}

	/**
	 * Teil von reminder_note() zur Erinnerung.
	 *
	 * @param array $input Rohes Formular-Array ffb.
	 * @return string
	 */
	protected static function reminder_time_note( $input ) {
		if ( ! isset( $input['reminder_hours'] ) && ! isset( $input['reminder_mins'] ) ) {
			return '';
		}
		$hours   = isset( $input['reminder_hours'] ) ? max( 0, (int) $input['reminder_hours'] ) : 0;
		$minutes = isset( $input['reminder_mins'] ) ? max( 0, (int) $input['reminder_mins'] ) : 0;
		$total   = $hours * 60 + $minutes;

		if ( $total < FFBooking_Cron::MIN_REMINDER_MINUTES ) {
			return sprintf(
				/* translators: %d: number of minutes */
				__( 'The reminder time was below the minimum and is now %d minutes before the appointment. To switch the reminder off, use "Send this email" in the card Reminder.', 'fines-finest-booking' ),
				FFBooking_Cron::MIN_REMINDER_MINUTES
			);
		}
		if ( $total > FFBooking_Cron::MAX_REMINDER_MINUTES ) {
			return sprintf(
				/* translators: %d: number of days */
				__( 'The reminder time was above the maximum and is now %d days before the appointment.', 'fines-finest-booking' ),
				(int) ( FFBooking_Cron::MAX_REMINDER_MINUTES / 1440 )
			);
		}

		return '';
	}

	/**
	 * Nach dem Speichern eines Termintyps: Erinnerungen neu rechnen, Paket 3 Bescheid geben.
	 *
	 * @param int $event_id Termintyp-ID.
	 */
	public static function after_event_saved( $event_id ) {
		if ( $event_id <= 0 ) {
			return;
		}
		FFBooking_Cron::recalculate( $event_id );
		FFBooking_Followup::recalculate( $event_id );

		/**
		 * Texte einer Mail-Ebene sind gespeichert, im selben Aufruf wie das Formular. Nonce und
		 * Rechte sind geprueft. Paket 3 speichert hier seine eigenen Felder aus den Karten.
		 *
		 * @param int $event_type_id Termintyp-ID, 0 global.
		 */
		do_action( 'ffbooking_mail_texts_saved', (int) $event_id );
	}

	/**
	 * Speichert die globalen Texte. Hat sich "Erinnerung verschicken" geaendert, rechnet das
	 * Plugin die Erinnerungen aller Termintypen neu.
	 *
	 * @param array $input ffb_mail aus dem Formular, ohne Schraegstriche.
	 */
	public static function save_global( $input ) {
		$before       = FFBooking_Mail_Texts::enabled( 'reminder', 0 );
		$after_before = FFBooking_Mail_Texts::enabled( 'followup', 0 );
		FFBooking_Mail_Texts::save_global( is_array( $input ) ? $input : array() );

		if ( FFBooking_Mail_Texts::enabled( 'reminder', 0 ) !== $before && FFBooking_Install::ready() ) {
			foreach ( FFBooking_Event_Types::all() as $event ) {
				FFBooking_Cron::recalculate( (int) $event['id'], $event );
			}
		}

		// Ein- oder ausgeschaltet: kuenftige Termine planen oder offene wieder herausnehmen.
		if ( FFBooking_Mail_Texts::enabled( 'followup', 0 ) !== $after_before && FFBooking_Install::ready() ) {
			foreach ( FFBooking_Event_Types::all() as $event ) {
				FFBooking_Followup::recalculate( (int) $event['id'], $event );
			}
		}

		/** This action is documented in includes/class-ffb-mails-admin.php */
		do_action( 'ffbooking_mail_texts_saved', 0 );
	}

	/**
	 * Zeile "E-Mails" im Einrichtungsstand.
	 *
	 * @return array Punkt fuer FFBooking_Admin::setup_state().
	 */
	public static function status_row() {
		/**
		 * Wie viele der Mails als Brevo-Vorlage rausgehen. Paket 3 setzt den Wert.
		 *
		 * @param int $count Standard 0.
		 */
		$brevo = (int) apply_filters( 'ffbooking_mail_brevo_count', 0 );
		// Die Mails zu Anfragen gehen immer als Plugin-Mail raus und zaehlen hier nicht mit.
		$all = count( array_diff( FFBooking_Mail_Texts::keys(), FFBooking_Mail_Texts::REQUEST_KEYS ) );

		if ( $brevo > 0 ) {
			/* translators: 1: number of emails sent as Brevo template, 2: number of all emails */
			$text = sprintf( __( 'Brevo template for %1$d of %2$d', 'fines-finest-booking' ), $brevo, $all );
		} elseif ( FFBooking_Mail_Texts::has_custom_global() ) {
			$text = __( 'Own texts', 'fines-finest-booking' );
		} else {
			$text = __( 'Standard texts', 'fines-finest-booking' );
		}

		return array(
			'ok'       => true,
			'titel'    => __( 'Emails', 'fines-finest-booking' ),
			'gut'      => $text . ' <a href="#ffb-tab-mails">' . esc_html__( 'Edit', 'fines-finest-booking' ) . '</a>',
			'schlecht' => '',
			'link'     => '#ffb-tab-mails',
			'aktion'   => __( 'Edit', 'fines-finest-booking' ),
		);
	}

	/**
	 * Warnung unter der Akzentfarbe, wenn die Schrift auf dem Button zu wenig Kontrast hat.
	 * ffb-admin.js aktualisiert sie beim Tippen.
	 */
	public static function render_contrast_warning() {
		$accent = ffbooking_get_color( 'color_accent' );
		$ratio  = self::contrast( $accent, FFBooking_Css::on_color( $accent ) );
		?>
		<p class="description ffb-warn" data-ffb-contrast-warn<?php echo $ratio < 4.5 ? '' : ' hidden'; ?>>
			<?php esc_html_e( 'The text on buttons in this colour is hard to read (contrast below 4.5 : 1). Choose a darker or lighter accent.', 'fines-finest-booking' ); ?>
		</p>
		<?php
	}

	/**
	 * Kontrast zweier Farben nach WCAG.
	 *
	 * @param string $a Farbe.
	 * @param string $b Farbe.
	 * @return float Verhaeltnis, 21 bei ungueltigen Werten (keine Warnung).
	 */
	public static function contrast( $a, $b ) {
		$la = FFBooking_Css::luminance( $a );
		$lb = FFBooking_Css::luminance( $b );
		if ( null === $la || null === $lb ) {
			return 21.0;
		}

		return ( max( $la, $lb ) + 0.05 ) / ( min( $la, $lb ) + 0.05 );
	}

	/**
	 * Beispielbuchung fuer Vorschau und Test-Mail: Sophie Beispiel, morgen 10 Uhr.
	 *
	 * @param array $event Termintyp.
	 * @return array
	 */
	public static function sample_booking( $event ) {
		$tz       = ffbooking_timezone();
		$duration = isset( $event['duration'] ) && (int) $event['duration'] > 0 ? (int) $event['duration'] : 30;
		$start    = ( new DateTimeImmutable( 'tomorrow 10:00', $tz ) )->setTimezone( new DateTimeZone( 'UTC' ) );
		$end      = $start->modify( '+' . $duration . ' minutes' );

		return array(
			'id'             => 0,
			'event_type_id'  => isset( $event['id'] ) ? (int) $event['id'] : 0,
			'start_utc'      => $start->format( 'Y-m-d H:i:s' ),
			'end_utc'        => $end->format( 'Y-m-d H:i:s' ),
			'name'           => 'Sophie Beispiel',
			'email'          => 'sophie@example.com',
			'phone'          => '+49 30 1234567',
			'source'         => __( 'Website', 'fines-finest-booking' ),
			'answers'        => array( __( 'What would you like to talk about?', 'fines-finest-booking' ) => __( 'My new website', 'fines-finest-booking' ) ),
			'token'          => 'preview' . str_repeat( '0', 41 ),
			'operator_token' => 'preview' . str_repeat( '1', 41 ),
			'meet_url'       => 'https://meet.google.com/abc-defg-hij',
			'status'         => 'confirmed',
			'ics_sequence'   => 0,
		);
	}

	/**
	 * Beispiel-Termintyp, wenn die Karte global ist oder der Termintyp neu.
	 *
	 * @return array
	 */
	protected static function sample_event() {
		return array(
			'id'               => 0,
			'title'            => __( 'Getting to know each other', 'fines-finest-booking' ),
			'duration'         => 30,
			'location'         => 'meet',
			'location_note'    => '',
			'mail_texts'       => array(),
			'mail_language'    => '',
			'reminder_minutes' => FFBooking_Cron::DEFAULT_REMINDER_MINUTES,
			'allow_reschedule' => 1,
			'allow_switch_to'  => 1,
		);
	}

	/**
	 * Baut die Mail einer Karte aus den Eingaben, ohne zu speichern.
	 *
	 * @param array $req mail_key, event_id, texts, language, design.
	 * @return array|WP_Error Ergebnis von render(), dazu unknown und booking.
	 */
	public static function build_from_request( $req ) {
		$key = isset( $req['mail_key'] ) ? (string) $req['mail_key'] : '';
		if ( ! in_array( $key, FFBooking_Mail_Texts::keys(), true ) ) {
			return new WP_Error( 'ffbooking_mail_key', __( 'Unknown email.', 'fines-finest-booking' ) );
		}

		$event_id = isset( $req['event_id'] ) ? (int) $req['event_id'] : 0;
		$texts    = isset( $req['texts'] ) && is_array( $req['texts'] ) ? $req['texts'] : array();
		$texts    = array_intersect_key( $texts, array_flip( FFBooking_Mail_Texts::FIELDS ) );
		$texts    = array_map( 'strval', array_filter( $texts, 'is_scalar' ) );
		$event    = $event_id > 0 && FFBooking_Install::ready() ? FFBooking_Event_Types::get( $event_id ) : null;
		$is_event = $event_id > 0 || ! empty( $req['is_event'] );
		$event    = is_array( $event ) ? $event : self::sample_event();

		// Global: die Texte der Karte gelten, als waeren sie schon gespeichert.
		$global_filter = null;
		if ( ! $is_event ) {
			$global_filter = static function ( $value ) use ( $key, $texts ) {
				$value         = is_array( $value ) ? $value : array();
				$send          = isset( $value[ $key ]['send'] ) ? array( 'send' => $value[ $key ]['send'] ) : array();
				$value[ $key ] = array_merge( $send, $texts );
				return $value;
			};
			add_filter( 'option_' . FFBooking_Mail_Texts::OPTION, $global_filter );
			add_filter( 'default_option_' . FFBooking_Mail_Texts::OPTION, $global_filter );
		} else {
			$own                 = FFBooking_Mail_Texts::event_texts( $event );
			$own[ $key ]         = $texts;
			$event['mail_texts'] = $own;
			if ( isset( $req['language'] ) ) {
				$event['mail_language'] = FFBooking_Event_Types::clean_language( $req['language'] );
			}
		}

		// Gestaltung aus dem Formular, auch wenn noch nicht gespeichert.
		$design_filter = null;
		if ( isset( $req['design'] ) && is_array( $req['design'] ) ) {
			$design        = $req['design'];
			$design_filter = static function ( $value ) use ( $design ) {
				$value = is_array( $value ) ? $value : array();
				if ( isset( $design['mail_font'] ) && array_key_exists( (string) $design['mail_font'], FFBooking_Mailer::fonts() ) ) {
					$value['mail_font'] = (string) $design['mail_font'];
				}
				if ( isset( $design['mail_corners'] ) ) {
					$value['mail_corners'] = 'square' === $design['mail_corners'] ? 'square' : 'round';
				}
				if ( isset( $design['mail_logo_position'] ) ) {
					$value['mail_logo_position'] = FFBooking_Mailer::clean_logo_position( $design['mail_logo_position'] );
				}
				if ( isset( $design['mail_footer'] ) && is_scalar( $design['mail_footer'] ) ) {
					$value['mail_footer'] = FFBooking_Mail_Texts::sanitize_text( $design['mail_footer'] );
				}
				return $value;
			};
			add_filter( 'option_ffbooking_settings', $design_filter );
		}

		$booking = self::sample_booking( $event );
		$extra   = array( 'event' => $event );
		if ( 'followup' === $key ) {
			// Der Beispieltermin liegt hier in der Vergangenheit.
			foreach ( array( 'start_utc', 'end_utc' ) as $field ) {
				$booking[ $field ] = gmdate( 'Y-m-d H:i:s', strtotime( $booking[ $field ] . ' UTC' ) - 2 * DAY_IN_SECONDS );
			}
		}
		if ( in_array( $key, array( 'cancellation', 'operator_cancellation' ), true ) ) {
			$extra['message'] = __( 'Unfortunately I am ill. Please book a new appointment.', 'fines-finest-booking' );
		}
		if ( in_array( $key, FFBooking_Mail_Texts::REQUEST_KEYS, true ) ) {
			// Eine Anfrage hat noch keinen Meet-Link, dafuer eine Frist.
			$booking['status']     = FFBooking_Bookings::STATUS_PENDING;
			$booking['meet_url']   = '';
			$booking['hold_until'] = gmdate( 'Y-m-d H:i:s', strtotime( $booking['start_utc'] . ' UTC' ) - HOUR_IN_SECONDS );
			if ( 'request_declined' === $key ) {
				$extra['message'] = __( 'I am travelling on that day. The week after works well for me.', 'fines-finest-booking' );
			}
		}
		if ( in_array( $key, array( 'rescheduled', 'operator_rescheduled' ), true ) ) {
			$old                  = $booking;
			$old['start_utc']     = gmdate( 'Y-m-d H:i:s', strtotime( $booking['start_utc'] . ' UTC' ) + 2 * DAY_IN_SECONDS + 4 * HOUR_IN_SECONDS );
			$old['end_utc']       = gmdate( 'Y-m-d H:i:s', strtotime( $booking['end_utc'] . ' UTC' ) + 2 * DAY_IN_SECONDS + 4 * HOUR_IN_SECONDS );
			$extra['old_booking'] = $old;
			$extra['old_event']   = $event;
		}
		if ( isset( $req['to'] ) ) {
			$extra['to'] = (string) $req['to'];
		}

		try {
			$mail = FFBooking_Mailer::render( $key, $booking, $extra );
		} finally {
			if ( $global_filter ) {
				remove_filter( 'option_' . FFBooking_Mail_Texts::OPTION, $global_filter );
				remove_filter( 'default_option_' . FFBooking_Mail_Texts::OPTION, $global_filter );
			}
			if ( $design_filter ) {
				remove_filter( 'option_ffbooking_settings', $design_filter );
			}
		}

		$unknown = array();
		foreach ( $texts as $text ) {
			$unknown = array_merge( $unknown, FFBooking_Placeholders::unknown( $text, $key ) );
		}
		$mail['unknown'] = array_values( array_unique( $unknown ) );
		$mail['booking'] = $booking;

		return $mail;
	}

	/**
	 * Markiert unbekannte Platzhalter in der Vorschau rot. Nur fuer die Vorschau, nie im Versand.
	 *
	 * @param string $html    HTML der Mail.
	 * @param array  $unknown Namen ohne Klammern.
	 * @return string
	 */
	public static function mark_unknown( $html, $unknown ) {
		foreach ( $unknown as $name ) {
			$token = '{' . $name . '}';
			$html  = str_replace( $token, '<span style="color:#b32d2e;background:#fde8e8;font-weight:bold;">' . esc_html( $token ) . '</span>', $html );
		}

		return $html;
	}

	/**
	 * Eingaben aus dem AJAX-Aufruf.
	 *
	 * @return array
	 */
	protected static function request() {
		// phpcs:disable WordPress.Security.NonceVerification.Missing -- Nonce pruefen ajax_preview() und ajax_test() vorher.
		$req = array(
			'mail_key' => isset( $_POST['mail_key'] ) ? sanitize_key( wp_unslash( $_POST['mail_key'] ) ) : '',
			'event_id' => isset( $_POST['event_id'] ) ? absint( wp_unslash( $_POST['event_id'] ) ) : 0,
			'is_event' => ! empty( $_POST['is_event'] ),
			'texts'    => isset( $_POST['texts'] ) && is_array( $_POST['texts'] ) ? wp_unslash( $_POST['texts'] ) : array(), // phpcs:ignore WordPress.Security.ValidatedSanitizedInput -- render() saeubert ueber FFBooking_Mail_Texts::sanitize().
		);
		if ( isset( $_POST['language'] ) ) {
			$req['language'] = sanitize_text_field( wp_unslash( $_POST['language'] ) );
		}
		if ( isset( $_POST['design'] ) && is_array( $_POST['design'] ) ) {
			$req['design'] = wp_unslash( $_POST['design'] ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput -- der Filter in build_from_request() prueft jeden Wert.
		}
		// phpcs:enable

		return $req;
	}

	/**
	 * Live-Vorschau einer Karte (admin-ajax).
	 */
	public static function ajax_preview() {
		check_ajax_referer( 'ffbooking_mail', 'nonce' );
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( array( 'message' => __( 'Not allowed.', 'fines-finest-booking' ) ), 403 );
		}

		$mail = self::build_from_request( self::request() );
		if ( is_wp_error( $mail ) ) {
			wp_send_json_error( array( 'message' => $mail->get_error_message() ) );
		}

		wp_send_json_success(
			array(
				'subject' => $mail['subject'],
				'html'    => self::mark_unknown( $mail['html'], $mail['unknown'] ),
				'unknown' => array_map(
					static function ( $name ) {
						return '{' . $name . '}';
					},
					$mail['unknown']
				),
			)
		);
	}

	/**
	 * Test-Mail an die angemeldete Person (admin-ajax).
	 */
	public static function ajax_test() {
		check_ajax_referer( 'ffbooking_mail', 'nonce' );
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( array( 'message' => __( 'Not allowed.', 'fines-finest-booking' ) ), 403 );
		}

		$user = wp_get_current_user();
		$to   = $user && is_email( $user->user_email ) ? $user->user_email : '';
		if ( '' === $to ) {
			wp_send_json_error( array( 'message' => __( 'Your user account has no valid email address.', 'fines-finest-booking' ) ) );
		}

		$req       = self::request();
		$req['to'] = $to;
		$mail      = self::build_from_request( $req );
		if ( is_wp_error( $mail ) ) {
			wp_send_json_error( array( 'message' => $mail->get_error_message() ) );
		}

		$mail['subject'] = '[Test] ' . $mail['subject'];
		if ( ! FFBooking_Mailer::deliver( $mail, $mail['booking'] ) ) {
			wp_send_json_error( array( 'message' => self::test_mail_failed_text() ) );
		}

		update_option( 'ffbooking_mail_tested', time(), false );

		wp_send_json_success(
			array(
				/* translators: %s: email address */
				'message' => sprintf( __( 'Sent to %s.', 'fines-finest-booking' ), $to ),
			)
		);
	}
}
