<?php
/**
 * Buchung als Anfrage: annehmen, ablehnen, verfallen, zurueckziehen (BP-86).
 *
 * @package FinesFinestBooking
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Ablauf und Mails der Anfragen, dazu die Seite, auf der die Betreiber*in entscheidet.
 *
 * Den Zustand aendert nur FFBooking_Bookings (confirm_pending(), end_pending()), unter der Buchungssperre.
 * Google und Mails kommen hier danach dran, nie unter der Sperre. confirm(), decline() und withdraw() wissen
 * nichts von der Seite, das Backend ruft sie genauso auf.
 */
class FFBooking_Requests {

	/**
	 * Parameter im Link der Mail "Neue Anfrage": ?ffbooking_request=<Schluessel der Betreiber*in>.
	 */
	const PARAM = 'ffbooking_request';

	/**
	 * Steht auf der Seite zum Zurueckziehen vor dem Schluessel der Person. So weiss der Endpunkt /cancel, dass
	 * sie eine Anfrage zurueckziehen wollte und keinen bestaetigten Termin absagen.
	 */
	const WITHDRAW_PREFIX = 'r-';

	/**
	 * So viele Anfragen laesst ein Lauf des Cron hoechstens verfallen.
	 */
	const BATCH = 50;

	/**
	 * Aufrufe der Entscheidungsseite je Adresse in zehn Minuten.
	 */
	const PAGE_LIMIT = 60;

	/**
	 * Hooks registrieren. Laeuft auf plugins_loaded, nur wenn die Tabellen stehen.
	 *
	 * Prioritaet 0: vor den Weiterleitungen von WordPress und vor dem Theme, wie bei der Kalenderdatei.
	 */
	public static function init() {
		add_action( 'template_redirect', array( __CLASS__, 'maybe_serve' ), 0 );
	}

	/**
	 * Verschickt die beiden Mails zu einer neuen Anfrage. Kein Google, kein Brevo: Die kommen erst mit der
	 * Bestaetigung.
	 *
	 * @param array $booking Buchung als Datenbankzeile, Zustand pending.
	 * @param array $event   Termintyp.
	 */
	public static function received( $booking, $event ) {
		FFBooking_Mailer::send_request_mail( 'request_received', $booking, $event );
		FFBooking_Mailer::send_request_mail( 'operator_request', $booking, $event );
	}

	/**
	 * Bestaetigt eine Anfrage. Danach laeuft alles wie bei einer normalen Buchung (FFBooking_Bookings::complete()).
	 *
	 * @param int  $id    Buchungs-ID.
	 * @param bool $force Auch bestaetigen, wenn im Google Kalender inzwischen etwas liegt.
	 * @return array|WP_Error Buchung nach der Bestaetigung. Jeder Fehler hat einen Text fuer die Betreiber*in.
	 *                        Codes: ffbooking_google_conflict (mit $force geht es weiter), sonst wie bei
	 *                        FFBooking_Bookings::confirm_pending().
	 */
	public static function confirm( $id, $force = false ) {
		$booking = FFBooking_Bookings::get( $id );

		// Nur eine offene Anfrage fragt Google. Eine Ueberschneidung im Plugin zuerst: Die laesst sich nicht
		// uebergehen, eine Frage nach "Trotzdem bestaetigen" fuehrte ins Leere.
		if (
			! $force && $booking
			&& FFBooking_Bookings::STATUS_PENDING === FFBooking_Bookings::current_state( $booking )
			&& ! FFBooking_Bookings::overlaps_other( $booking )
			&& self::google_conflict( $booking )
		) {
			return self::with_text( new WP_Error( 'ffbooking_google_conflict', '', array( 'status' => FFBooking_Bookings::STATUS_PENDING ) ) );
		}

		$confirmed = FFBooking_Bookings::confirm_pending( $id );
		if ( is_wp_error( $confirmed ) ) {
			return self::with_text( $confirmed );
		}

		FFBooking_Bookings::complete( $confirmed, FFBooking_Event_Types::get( (int) $confirmed['event_type_id'] ) );
		$fresh = FFBooking_Bookings::get( $id );

		return $fresh ? $fresh : $confirmed;
	}

	/**
	 * Lehnt eine Anfrage ab und schreibt der Person.
	 *
	 * @param int    $id      Buchungs-ID.
	 * @param string $message Nachricht an die Person, leer ohne. Reiner Text, hoechstens 1000 Zeichen.
	 * @return array|WP_Error Buchung nach der Ablehnung, dazu mail_sent (bool). Fehler wie bei confirm().
	 */
	public static function decline( $id, $message = '' ) {
		return self::end( $id, FFBooking_Bookings::STATUS_DECLINED, 'request_declined', $message );
	}

	/**
	 * Zieht eine Anfrage fuer die Person zurueck und meldet es der Betreiber*in.
	 *
	 * @param int $id Buchungs-ID.
	 * @return array|WP_Error Buchung danach, dazu mail_sent (bool). Fehler wie bei confirm().
	 */
	public static function withdraw( $id ) {
		return self::end( $id, FFBooking_Bookings::STATUS_WITHDRAWN, 'operator_withdrawn' );
	}

	/**
	 * Laesst alle Anfragen verfallen, deren Frist vorbei ist. Laeuft alle 15 Minuten im Cron.
	 *
	 * Erst der Zustand, dann die Mail: Nur wer den Zustand geaendert hat, verschickt. So geht auch bei zwei
	 * gleichzeitigen Laeufen genau eine Mail raus. Scheitert sie, bleibt die Anfrage verfallen.
	 *
	 * @return int So viele sind verfallen.
	 */
	public static function expire_due() {
		$count = 0;
		foreach ( FFBooking_Bookings::due_requests( self::BATCH ) as $id ) {
			$result = self::end( $id, FFBooking_Bookings::STATUS_EXPIRED, 'request_expired' );
			if ( ! is_wp_error( $result ) ) {
				++$count;
			} elseif ( 'ffbooking_locked' === $result->get_error_code() ) {
				break; // Jeder Versuch wartet einige Sekunden auf die Sperre. Der naechste Lauf holt den Rest nach.
			}
		}

		return $count;
	}

	/**
	 * Beendet eine Anfrage und verschickt danach genau eine Mail.
	 *
	 * @param int    $id       Buchungs-ID.
	 * @param string $status   Neuer Zustand.
	 * @param string $mail_key Mail-Schluessel.
	 * @param string $message  Nachricht zur Ablehnung.
	 * @return array|WP_Error
	 */
	protected static function end( $id, $status, $mail_key, $message = '' ) {
		$booking = FFBooking_Bookings::end_pending( $id, $status, $message );
		if ( is_wp_error( $booking ) ) {
			return self::with_text( $booking );
		}
		$booking['mail_sent'] = FFBooking_Mailer::send_request_mail( $mail_key, $booking );

		return $booking;
	}

	/**
	 * Liegt im Google Kalender inzwischen etwas auf der angefragten Zeit? Fragt Google frisch.
	 *
	 * Eine Anfrage hat selbst keinen Eintrag bei Google. Antwortet Google nicht, gibt es keine Warnung: Der
	 * Termin gilt dann trotzdem, wie bei einer Online-Buchung, und der Grund steht im Log.
	 *
	 * @param array $booking Buchung.
	 * @return bool
	 */
	public static function google_conflict( $booking ) {
		$utc   = new DateTimeZone( 'UTC' );
		$start = new DateTimeImmutable( $booking['start_utc'], $utc );
		$end   = new DateTimeImmutable( $booking['end_utc'], $utc );
		$busy  = FFBooking_Google::get_busy( $start, $end, true );

		if ( is_wp_error( $busy ) ) {
			return false;
		}
		foreach ( $busy as $span ) {
			if ( $span[0] < $end->getTimestamp() && $span[1] > $start->getTimestamp() ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Stand einer Anfrage als Satz. Passt fuer beide Seiten, die Sprache ist die gerade aktive.
	 *
	 * @param string $state Ergebnis von FFBooking_Bookings::current_state().
	 * @return string
	 */
	public static function state_text( $state ) {
		switch ( $state ) {
			case FFBooking_Bookings::STATUS_PENDING:
				return __( 'This request has not been confirmed yet.', 'fines-finest-booking' );
			case FFBooking_Bookings::STATUS_CONFIRMED:
				return __( 'This request has been confirmed.', 'fines-finest-booking' );
			case FFBooking_Bookings::STATUS_DECLINED:
				return __( 'This request has been declined.', 'fines-finest-booking' );
			case FFBooking_Bookings::STATUS_EXPIRED:
				return __( 'This request has expired.', 'fines-finest-booking' );
			case FFBooking_Bookings::STATUS_WITHDRAWN:
				return __( 'This request has been withdrawn.', 'fines-finest-booking' );
		}

		return __( 'This appointment has already been cancelled.', 'fines-finest-booking' );
	}

	/**
	 * Stand einer Anfrage fuer die Betreiber*in. Bei einer verfallenen steht dabei, wie es weitergeht.
	 *
	 * @param string $state Ergebnis von FFBooking_Bookings::current_state().
	 * @return string
	 */
	public static function operator_state_text( $state ) {
		if ( FFBooking_Bookings::STATUS_EXPIRED === $state ) {
			return self::state_text( $state ) . ' ' . __( 'If you still want the appointment, enter it yourself under Bookings, Add appointment.', 'fines-finest-booking' );
		}

		return self::state_text( $state );
	}

	/**
	 * Hoechstens so viele offene Anfragen prueft der Hinweis auf gescheiterte Mails.
	 */
	const NOTICE_LIMIT = 200;

	/**
	 * Offene Anfragen, deren Mail "Neue Anfrage" an die Betreiber*in gescheitert ist.
	 *
	 * Entschiedene und verfallene fallen von selbst heraus, weil nur offene geprueft werden.
	 *
	 * @return int[] Buchungs-IDs.
	 */
	public static function without_mail() {
		$open = FFBooking_Bookings::open_request_ids( self::NOTICE_LIMIT );

		return $open ? FFBooking_History::mail_failed( $open, 'operator_request' ) : array();
	}

	/**
	 * Hinweis im Backend: Von diesen Anfragen weiss die Betreiber*in sonst nichts, die Mail kam nie an.
	 */
	public static function admin_notice() {
		if ( current_user_can( 'manage_options' ) && FFBooking_Install::ready() ) {
			echo wp_kses_post( self::notice_html( count( self::without_mail() ) ) );
		}
	}

	/**
	 * Text des Hinweises mit Zahl und Link zu den Anfragen.
	 *
	 * @param int $count Anfragen ohne Mail.
	 * @return string HTML, leer bei 0.
	 */
	public static function notice_html( $count ) {
		if ( $count < 1 ) {
			return '';
		}

		return sprintf(
			'<div class="notice notice-error"><p><strong>%1$s</strong> %2$s <a href="%3$s">%4$s</a></p></div>',
			esc_html(
				sprintf(
					/* translators: %d: number of requests */
					_n( 'Fines Finest Booking: The email about %d open request could not be sent to you.', 'Fines Finest Booking: The emails about %d open requests could not be sent to you.', $count, 'fines-finest-booking' ),
					$count
				)
			),
			esc_html__( 'Please decide in the booking list before the time runs out, and check email sending in the settings.', 'fines-finest-booking' ),
			esc_url( admin_url( 'admin.php?page=ffbooking-bookings&scope=requests' ) ),
			esc_html__( 'Open the requests', 'fines-finest-booking' )
		);
	}

	/**
	 * Gibt einem Fehler ohne Text einen Satz fuer die Betreiber*in. Code und Daten bleiben.
	 *
	 * @param WP_Error $error Fehler aus FFBooking_Bookings.
	 * @return WP_Error
	 */
	protected static function with_text( $error ) {
		if ( '' !== (string) $error->get_error_message() ) {
			return $error;
		}

		$data = $error->get_error_data();
		$code = $error->get_error_code();
		switch ( $code ) {
			case 'ffbooking_google_conflict':
				$text = __( 'Your Google Calendar now has an entry at this time. You can still confirm the request.', 'fines-finest-booking' );
				break;
			case 'ffbooking_taken':
				$text = __( 'Another booking is already on this time. The request cannot be confirmed any more. Please decline it.', 'fines-finest-booking' );
				break;
			case 'ffbooking_not_found':
				$text = __( 'There is no request for this link. Maybe it has already been deleted.', 'fines-finest-booking' );
				break;
			case 'ffbooking_not_pending':
				$text = self::operator_state_text( isset( $data['status'] ) ? $data['status'] : '' );
				break;
			case 'ffbooking_expired':
				$text = self::operator_state_text( FFBooking_Bookings::STATUS_EXPIRED );
				break;
			case 'ffbooking_unknown_event':
				$text = __( 'This appointment type does not exist.', 'fines-finest-booking' );
				break;
			default:
				$text = __( 'That did not work. Please try again in a moment.', 'fines-finest-booking' );
		}

		return new WP_Error( $code, $text, $data );
	}

	/**
	 * Aktion template_redirect: Entscheidungsseite ausgeben, wenn der Parameter in der Adresse steht.
	 *
	 * Immer als eigene, schlanke Seite, auch wenn der Link auf die Buchungsseite zeigt: Ein Formular ohne Skript
	 * braucht so weder Theme noch Shortcode, und keine fremden Skripte sehen den Schluessel.
	 */
	public static function maybe_serve() {
		// phpcs:disable WordPress.Security.NonceVerification -- Der Link kommt aus einer Mail, ohne Anmeldung. Der Schluessel ist der Schutz, dazu prueft page() Herkunft und Alter des Formulars.
		if ( is_admin() || ! isset( $_GET[ self::PARAM ] ) ) {
			return;
		}
		// Ein Feld (ffbooking_request[]=x) ist kein Schluessel und bekommt dieselbe Antwort wie ein falscher.
		$key    = is_string( $_GET[ self::PARAM ] ) ? sanitize_text_field( wp_unslash( $_GET[ self::PARAM ] ) ) : '';
		$method = isset( $_SERVER['REQUEST_METHOD'] ) ? sanitize_text_field( wp_unslash( $_SERVER['REQUEST_METHOD'] ) ) : '';
		$input  = array();
		foreach ( array( 'do', 'issued', 'token', 'message' ) as $field ) {
			$input[ $field ] = isset( $_POST[ 'ffbooking_' . $field ] ) && is_string( $_POST[ 'ffbooking_' . $field ] ) ? sanitize_textarea_field( wp_unslash( $_POST[ 'ffbooking_' . $field ] ) ) : '';
		}
		// phpcs:enable

		$page = self::page( $method, $key, $input );

		FFBooking_Shortcode::private_headers();
		if ( ! headers_sent() ) {
			status_header( $page['status'] );
			foreach ( $page['headers'] as $name => $value ) {
				header( $name . ': ' . $value );
			}
		}
		FFBooking_Shortcode::standalone_page( __( 'Appointment request', 'fines-finest-booking' ), $page['html'] );
		exit;
	}

	/**
	 * Entscheidungsseite, ohne etwas auszugeben. Nur POST mit gueltigem Formular aendert etwas.
	 *
	 * @param string $method Methode der Anfrage.
	 * @param string $key    Schluessel aus der Adresse.
	 * @param array  $input  Formularfelder do (confirm, force oder decline), issued, token, message.
	 * @return array status, headers (Name => Wert), html (fertig maskiert).
	 */
	public static function page( $method, $key, $input = array() ) {
		if ( ! in_array( $method, array( 'GET', 'HEAD', 'POST' ), true ) ) {
			$refused                     = self::refuse( 405, __( 'Invalid request.', 'fines-finest-booking' ) );
			$refused['headers']['Allow'] = 'GET, HEAD, POST';
			return $refused;
		}

		$unknown = __( 'There is no request for this link. Maybe it has already been deleted.', 'fines-finest-booking' );
		// Genau die Form aus FFBooking_Bookings::create(). get_by_operator_token() ist nachsichtiger.
		if ( ! is_string( $key ) || 1 !== preg_match( '/\A[a-f0-9]{48}\z/', $key ) ) {
			return self::refuse( 404, $unknown );
		}

		// Gesucht wird nur in der Spalte der Betreiber*in. Der Schluessel der Person findet hier nichts.
		$booking = FFBooking_Bookings::get_by_operator_token( $key );
		if ( ! $booking || ! hash_equals( (string) $booking['operator_token'], $key ) ) {
			/**
			 * Wie viele falsche Schluessel eine Adresse auf der Entscheidungsseite in zehn Minuten probieren darf.
			 *
			 * Ein richtiger Schluessel zaehlt nicht und geht immer durch: Hinter einem Proxy oder CDN teilen sich
			 * alle Besucher*innen eine Adresse, Fremde koennten die Betreiber*in sonst aussperren.
			 * Vor dem Raten schuetzt der Schluessel selbst (192 Bit Zufall), das Limit haelt nur Last fern.
			 *
			 * @param int $limit Fehlversuche, 0 schaltet das Limit ab.
			 */
			$limit = FFBooking_Rest::check_window_limit( 'request', (int) apply_filters( 'ffbooking_request_rate_limit', self::PAGE_LIMIT ) );

			return is_wp_error( $limit ) ? self::refuse( 429, $limit->get_error_message() ) : self::refuse( 404, $unknown );
		}

		$view = array(
			'notice'  => '',
			'error'   => false,
			'warn'    => false,
			'force'   => false,
			'message' => '',
		);
		if ( 'POST' === $method ) {
			$view    = array_merge( $view, self::decide( (int) $booking['id'], $input ) );
			$fresh   = FFBooking_Bookings::get( (int) $booking['id'] );
			$booking = $fresh ? $fresh : $booking;
		}

		return array(
			'status'  => 200,
			'headers' => self::headers(),
			'html'    => self::render( $booking, $view ),
		);
	}

	/**
	 * Fuehrt die Entscheidung aus dem Formular aus.
	 *
	 * @param int   $id    Buchungs-ID.
	 * @param array $input Formularfelder, siehe page().
	 * @return array notice (Meldung), error (bool), warn (erledigt, aber Mail oder Kalender fehlt),
	 *               force ("Trotzdem bestaetigen" anbieten), message (Eingabe behalten).
	 */
	protected static function decide( $id, $input ) {
		$input = array_merge( array_fill_keys( array( 'do', 'issued', 'token', 'message' ), '' ), $input );
		$out   = array(
			'error'   => true,
			'message' => $input['message'],
		);

		if ( ! FFBooking_Rest::check_form( (int) $input['issued'], (string) $input['token'] ) ) {
			$out['notice'] = __( 'This page was open for too long. Please choose again.', 'fines-finest-booking' );
			return $out;
		}

		switch ( $input['do'] ) {
			case 'confirm':
			case 'force':
				$result = self::confirm( $id, 'force' === $input['do'] );
				break;
			case 'decline':
				$result = self::decline( $id, $input['message'] );
				break;
			default:
				$out['notice'] = __( 'Invalid request.', 'fines-finest-booking' );
				return $out;
		}

		if ( is_wp_error( $result ) ) {
			$out['notice'] = $result->get_error_message();
			$out['force']  = 'ffbooking_google_conflict' === $result->get_error_code();
			return $out;
		}

		$out['error'] = false;
		if ( 'decline' === $input['do'] ) {
			$out['warn']   = ! $result['mail_sent'];
			$out['notice'] = $result['mail_sent']
				? __( 'The request is declined. The person has been informed by email.', 'fines-finest-booking' )
				: __( 'The request is declined, but the email could not be sent. Please get in touch with the person yourself.', 'fines-finest-booking' );
			return $out;
		}

		$out['warn']   = FFBooking_History::confirmation_failed( $id );
		$out['notice'] = $out['warn']
			? __( 'The appointment is confirmed, but the email could not be sent. Please get in touch with the person yourself.', 'fines-finest-booking' )
			: __( 'The appointment is confirmed. The person gets an email with all the details.', 'fines-finest-booking' );
		if ( FFBooking_Google::is_connected() && empty( $result['google_event_id'] ) ) {
			$out['warn']    = true;
			$out['notice'] .= ' ' . __( 'Google Calendar did not accept the entry. Please check your calendar and add the appointment by hand if it is missing.', 'fines-finest-booking' );
		}

		return $out;
	}

	/**
	 * Inhalt der Entscheidungsseite. Name, Kontaktdaten und Antworten nur, solange es etwas zu entscheiden gibt.
	 *
	 * @param array $booking Buchung als Datenbankzeile.
	 * @param array $view    notice, error, warn, force, message.
	 * @return string HTML, alle Werte maskiert.
	 */
	protected static function render( $booking, $view ) {
		$event = FFBooking_Event_Types::get( (int) $booking['event_type_id'] );
		$title = $event ? $event['title'] : __( 'Appointment', 'fines-finest-booking' );
		$state = FFBooking_Bookings::current_state( $booking );
		$open  = FFBooking_Bookings::STATUS_PENDING === $state;
		$first = FFBooking_Placeholders::first_name( (string) $booking['name'] );
		$email = (string) $booking['email'];

		ob_start();
		?>
		<div class="ffb">
			<div class="ffb-cancel">
				<h2 class="ffb-cancel__title"><?php esc_html_e( 'Appointment request', 'fines-finest-booking' ); ?></h2>
				<p class="ffb-cancel__meta"><strong><?php echo esc_html( $title ); ?></strong><br><?php echo esc_html( FFBooking_Mailer::format_datetime( $booking['start_utc'] ) ); ?><?php echo $open ? '<br>' . esc_html( (string) $booking['name'] ) : ''; ?></p>

				<?php if ( '' !== $view['notice'] ) : ?>
					<div class="ffb-message <?php echo $view['error'] ? 'ffb-message--error' : ( $view['warn'] ? 'ffb-message--warn' : 'ffb-message--ok' ); ?>" role="<?php echo $view['error'] || $view['warn'] ? 'alert' : 'status'; ?>"><?php echo esc_html( $view['notice'] ); ?></div>
				<?php elseif ( ! $open ) : ?>
					<p class="ffb-note"><?php echo esc_html( self::operator_state_text( $state ) ); ?></p>
				<?php endif; ?>

				<?php if ( $open ) : ?>
					<p>
						<a href="<?php echo esc_url( FFBooking_Mailer::mailto_url( $email ) ); ?>"><?php echo esc_html( $email ); ?></a>
						<?php if ( '' !== (string) $booking['phone'] ) : ?>
							<br><?php echo esc_html( (string) $booking['phone'] ); ?>
						<?php endif; ?>
					</p>
					<?php foreach ( FFBooking_Bookings::answers_of( $booking ) as $label => $answer ) : ?>
						<p><strong><?php echo esc_html( (string) $label ); ?></strong><br><?php echo wp_kses( FFBooking_Placeholders::line_breaks( is_scalar( $answer ) ? (string) $answer : '' ), array( 'br' => array() ) ); ?></p>
					<?php endforeach; ?>
					<p>
					<?php
					/* translators: %s: date and time */
					echo esc_html( sprintf( __( 'Please decide by %s. After that the request expires and the time is available again.', 'fines-finest-booking' ), FFBooking_Mailer::format_datetime( $booking['hold_until'] ) ) );
					?>
					</p>

					<form method="post" action="<?php echo esc_url( FFBooking_Mailer::decision_url( $booking ) ); ?>">
						<?php self::guard_fields(); ?>
						<button type="submit" class="ffb-btn ffb-btn--primary" name="ffbooking_do" value="<?php echo $view['force'] ? 'force' : 'confirm'; ?>"><?php echo esc_html( $view['force'] ? __( 'Confirm anyway', 'fines-finest-booking' ) : __( 'Confirm appointment', 'fines-finest-booking' ) ); ?></button>
					</form>

					<form method="post" action="<?php echo esc_url( FFBooking_Mailer::decision_url( $booking ) ); ?>" class="ffb-decline">
						<?php self::guard_fields(); ?>
						<div class="ffb-field">
							<label class="ffb-field__label" for="ffb-decline-message">
							<?php
							/* translators: %s: first name of the person who sent the request */
							echo esc_html( sprintf( __( 'Decline, with a message to %s (optional)', 'fines-finest-booking' ), '' !== $first ? $first : __( 'the person', 'fines-finest-booking' ) ) );
							?>
							</label>
							<textarea class="ffb-field__input" id="ffb-decline-message" name="ffbooking_message" rows="4" maxlength="1000"><?php echo esc_textarea( $view['message'] ); ?></textarea>
						</div>
						<button type="submit" class="ffb-btn" name="ffbooking_do" value="decline"><?php esc_html_e( 'Decline and send email', 'fines-finest-booking' ); ?></button>
					</form>
				<?php elseif ( FFBooking_Bookings::STATUS_CONFIRMED === $state && strtotime( $booking['start_utc'] . ' UTC' ) > ffbooking_now_utc()->getTimestamp() ) : ?>
					<p><?php esc_html_e( 'Need to call it off?', 'fines-finest-booking' ); ?> <a href="<?php echo esc_url( FFBooking_Mailer::operator_cancel_url( $booking ) ); ?>"><?php esc_html_e( 'Cancel appointment', 'fines-finest-booking' ); ?></a></p>
				<?php endif; ?>
			</div>
		</div>
		<?php
		return (string) ob_get_clean();
	}

	/**
	 * Versteckte Felder, an denen page() Herkunft und Alter des Formulars erkennt.
	 */
	protected static function guard_fields() {
		$guard = FFBooking_Rest::form_guard();
		?>
		<input type="hidden" name="ffbooking_issued" value="<?php echo esc_attr( (string) $guard['issued'] ); ?>">
		<input type="hidden" name="ffbooking_token" value="<?php echo esc_attr( $guard['token'] ); ?>">
		<?php
	}

	/**
	 * Seite nur mit einem Hinweis.
	 *
	 * @param int    $status  HTTP-Status.
	 * @param string $message Hinweis.
	 * @return array
	 */
	protected static function refuse( $status, $message ) {
		return array(
			'status'  => $status,
			'headers' => self::headers(),
			'html'    => '<div class="ffb ffb-note">' . esc_html( $message ) . '</div>',
		);
	}

	/**
	 * Kopfzeilen jeder Antwort: nirgends speichern, nicht in Suchmaschinen, Schluessel nicht weitergeben, nicht in
	 * fremde Seiten einbetten.
	 *
	 * @return array Name => Wert.
	 */
	protected static function headers() {
		return array(
			'Content-Type'            => 'text/html; charset=utf-8',
			'Cache-Control'           => 'no-store, no-cache, must-revalidate, max-age=0, private',
			'X-Robots-Tag'            => 'noindex, nofollow',
			'X-Content-Type-Options'  => 'nosniff',
			'Referrer-Policy'         => 'no-referrer',
			'X-Frame-Options'         => 'DENY',
			'Content-Security-Policy' => "frame-ancestors 'none'",
		);
	}
}
