<?php
/**
 * DSGVO: Datenauskunft, Loeschung, Hinweistext.
 *
 * @package FinesFinestBooking
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Haengt sich in die WordPress-Datenschutz-Werkzeuge.
 */
class FFBooking_Privacy {

	/**
	 * Hooks registrieren.
	 */
	public static function init() {
		add_filter( 'wp_privacy_personal_data_exporters', array( __CLASS__, 'register_exporter' ) );
		add_filter( 'wp_privacy_personal_data_erasers', array( __CLASS__, 'register_eraser' ) );
		add_action( 'admin_init', array( __CLASS__, 'add_policy_text' ) );
	}

	/**
	 * Exporter registrieren.
	 *
	 * @param array $exporters Liste.
	 * @return array
	 */
	public static function register_exporter( $exporters ) {
		$exporters['fines-finest-booking'] = array(
			'exporter_friendly_name' => __( 'Appointment bookings', 'fines-finest-booking' ),
			'callback'               => array( __CLASS__, 'export' ),
		);

		return $exporters;
	}

	/**
	 * Eraser registrieren.
	 *
	 * @param array $erasers Liste.
	 * @return array
	 */
	public static function register_eraser( $erasers ) {
		$erasers['fines-finest-booking'] = array(
			'eraser_friendly_name' => __( 'Appointment bookings', 'fines-finest-booking' ),
			'callback'             => array( __CLASS__, 'erase' ),
		);

		return $erasers;
	}

	/**
	 * Exportiert alle Buchungen einer Mailadresse.
	 *
	 * @param string $email Adresse.
	 * @param int    $page  Seite.
	 * @return array
	 */
	public static function export( $email, $page = 1 ) {
		global $wpdb;

		$rows = $wpdb->get_results( $wpdb->prepare( "SELECT * FROM {$wpdb->prefix}ffbooking_bookings WHERE email = %s", $email ), ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- eigene Tabelle.

		$items     = array();
		$histories = FFBooking_History::for_bookings( array_column( (array) $rows, 'id' ) );

		foreach ( (array) $rows as $row ) {
			$event = FFBooking_Event_Types::get( $row['event_type_id'] );

			$data = array(
				array(
					'name'  => __( 'Appointment', 'fines-finest-booking' ),
					'value' => $event ? $event['title'] : '-',
				),
				array(
					'name'  => __( 'Date and time', 'fines-finest-booking' ),
					'value' => FFBooking_Mailer::format_datetime( $row['start_utc'] ),
				),
				array(
					'name'  => __( 'Name', 'fines-finest-booking' ),
					'value' => $row['name'],
				),
				array(
					'name'  => __( 'Email', 'fines-finest-booking' ),
					'value' => $row['email'],
				),
				array(
					'name'  => __( 'Phone', 'fines-finest-booking' ),
					'value' => $row['phone'],
				),
				array(
					'name'  => __( 'Status', 'fines-finest-booking' ),
					'value' => FFBooking_Bookings::status_label( FFBooking_Bookings::current_state( $row ) ),
				),
			);
			// Selbst eingetragene Termine haben keine Einwilligung: dann keine leere Zeile.
			if ( ! empty( $row['consent_at'] ) ) {
				$data[] = array(
					'name'  => __( 'Consent given on', 'fines-finest-booking' ),
					'value' => (string) $row['consent_at'],
				);
			}

			// Felder seit 1.6 und 1.9: Quelle, Verschieben, Absage.
			$more = array();
			if ( ! empty( $row['source'] ) ) {
				$more[ __( 'Source', 'fines-finest-booking' ) ] = (string) $row['source'];
			}
			if ( ! empty( $row['rescheduled_at'] ) ) {
				// Gespeichert in UTC, gezeigt wie die anderen Zeiten in der Zeitzone der Website.
				$more[ __( 'Rescheduled on', 'fines-finest-booking' ) ] = FFBooking_Mailer::format_datetime( (string) $row['rescheduled_at'] );
				$previous = FFBooking_Bookings::decode_previous( $row );
				if ( $previous ) {
					$more[ __( 'Previous appointment', 'fines-finest-booking' ) ] = FFBooking_Mailer::format_datetime( $previous['start_utc'] );
				}
			}
			if ( ! empty( $row['cancelled_by'] ) ) {
				$more[ __( 'Cancelled by', 'fines-finest-booking' ) ] = 'operator' === $row['cancelled_by'] ? __( 'the host', 'fines-finest-booking' ) : __( 'the person who booked', 'fines-finest-booking' );
			}
			if ( ! empty( $row['cancel_message'] ) ) {
				$label          = FFBooking_Bookings::STATUS_DECLINED === $row['status'] ? __( 'Message with the decline', 'fines-finest-booking' ) : __( 'Message with the cancellation', 'fines-finest-booking' );
				$more[ $label ] = (string) $row['cancel_message'];
			}
			foreach ( self::fields_since_110( $row ) as $label => $value ) {
				$more[ $label ] = $value;
			}
			foreach ( $more as $label => $value ) {
				$data[] = array(
					'name'  => $label,
					'value' => $value,
				);
			}

			foreach ( (array) json_decode( (string) $row['answers'], true ) as $label => $value ) {
				// Die interne Notiz traegt ein unsichtbares Zeichen vor der Beschriftung.
				if ( FFBooking_Manual_Admin::is_note( $label ) ) {
					$label = substr( (string) $label, strlen( FFBooking_Manual_Admin::NOTE_MARK ) );
				}
				$data[] = array(
					'name'  => $label,
					'value' => $value,
				);
			}

			// Verlauf ab 1.10: je Ereignis eine Zeile.
			foreach ( isset( $histories[ (int) $row['id'] ] ) ? $histories[ (int) $row['id'] ] : array() as $entry ) {
				$who    = FFBooking_History::actor_label( $entry['actor'], true );
				$data[] = array(
					'name'  => _x( 'History', 'what happened to a booking', 'fines-finest-booking' ),
					'value' => FFBooking_Mailer::format_datetime( $entry['created_at'] ) . ': ' . FFBooking_History::text( $entry ) . ( '' !== $who ? ' (' . $who . ')' : '' ),
				);
			}

			$items[] = array(
				'group_id'    => 'ffbooking-bookings',
				'group_label' => __( 'Appointment bookings', 'fines-finest-booking' ),
				'item_id'     => 'ffb-booking-' . $row['id'],
				'data'        => $data,
			);
		}

		return array(
			'data' => $items,
			'done' => true,
		);
	}

	/**
	 * Felder seit 1.10: Anfrage, selbst eingetragener Termin, E-Mail nach dem Termin. Leere fehlen.
	 *
	 * created_by ist die ID eines Benutzerkontos. Die Auskunft nennt nur, dass die Betreiber*in den
	 * Termin eingetragen hat, nie den Namen des Kontos.
	 *
	 * @param array $row Buchung.
	 * @return array Beschriftung => Wert.
	 */
	protected static function fields_since_110( $row ) {
		$more = array();

		if ( ! empty( $row['hold_until'] ) ) {
			$more[ __( 'Time held for the request until', 'fines-finest-booking' ) ] = FFBooking_Mailer::format_datetime( (string) $row['hold_until'] );
		}
		if ( ! empty( $row['confirmed_at'] ) ) {
			$more[ __( 'Confirmed on', 'fines-finest-booking' ) ] = FFBooking_Mailer::format_datetime( (string) $row['confirmed_at'] );
		}
		if ( ! empty( $row['created_by'] ) ) {
			$more[ __( 'Entered by', 'fines-finest-booking' ) ] = __( 'the host', 'fines-finest-booking' );
		}

		$states = array(
			FFBooking_Followup::STATE_OPEN => _x( 'planned', 'email after the appointment', 'fines-finest-booking' ),
			FFBooking_Followup::STATE_SENT => _x( 'done', 'email after the appointment', 'fines-finest-booking' ),
			FFBooking_Followup::STATE_OFF  => _x( 'switched off', 'email after the appointment', 'fines-finest-booking' ),
		);
		$state = isset( $row['followup_state'] ) ? (string) $row['followup_state'] : '';
		if ( isset( $states[ $state ] ) ) {
			$more[ __( 'Email after the appointment', 'fines-finest-booking' ) ] = $states[ $state ];
			if ( ! empty( $row['followup_at'] ) ) {
				$more[ __( 'Planned time of the email after the appointment', 'fines-finest-booking' ) ] = FFBooking_Mailer::format_datetime( (string) $row['followup_at'] );
			}
		}

		return $more;
	}

	/**
	 * Loescht alle Buchungen einer Mailadresse.
	 *
	 * @param string $email Adresse.
	 * @param int    $page  Seite.
	 * @return array
	 */
	public static function erase( $email, $page = 1 ) {
		global $wpdb;

		$table = FFBooking_Install::table_bookings();
		$rows  = $wpdb->get_results( $wpdb->prepare( "SELECT * FROM {$wpdb->prefix}ffbooking_bookings WHERE email = %s", $email ), ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- eigene Tabelle.
		$brevo   = class_exists( 'FFBooking_Brevo_Mails' ) && FFBooking_Brevo::is_configured();
		$waiting = false;

		foreach ( (array) $rows as $row ) {
			foreach ( FFBooking_Bookings::google_event_ids( $row ) as $event_id ) {
				// Im Kalender der Buchung, und bei einer Stoerung auf die Warteliste: Sonst bliebe der Eintrag
				// mit dem Namen der geloeschten Person im Kalender stehen.
				FFBooking_Google::delete_or_queue( $event_id, FFBooking_Google::calendar_of( $row ), $row );
			}
			// Eine bei Brevo eingeplante Erinnerung ginge sonst noch an die geloeschte Person.
			// Scheitert das Loeschen, wiederholt der Cron es stuendlich (Liste ohne Personendaten).
			if ( $brevo && ! empty( $row['brevo_reminder_id'] ) && ! FFBooking_Brevo_Mails::forget_reminder( $row ) ) {
				$waiting = true;
			}
		}

		// Nach Google und Brevo oben, damit auch deren letzte Eintraege mitgehen.
		foreach ( (array) $rows as $row ) {
			FFBooking_History::delete_for( (int) $row['id'] );
		}

		$removed  = (int) $wpdb->delete( $table, array( 'email' => $email ), array( '%s' ) ); // phpcs:ignore WordPress.DB
		$messages = array();
		if ( $brevo && $rows ) {
			$messages[] = $waiting
				? __( 'Fines Finest Booking: The bookings are deleted. Brevo did not delete a scheduled reminder yet, the plugin tries again every hour. The contact in your Brevo account stays. Delete it there if needed.', 'fines-finest-booking' )
				: __( 'Fines Finest Booking: The bookings are deleted, and so are reminders scheduled at Brevo. The contact in your Brevo account stays. Delete it there if needed.', 'fines-finest-booking' );
		}

		return array(
			'items_removed'  => $removed,
			'items_retained' => 0,
			'messages'       => $messages,
			'done'           => true,
		);
	}

	/**
	 * Textbaustein fuer die Datenschutzerklaerung.
	 */
	public static function add_policy_text() {
		if ( ! function_exists( 'wp_add_privacy_policy_content' ) ) {
			return;
		}

		wp_add_privacy_policy_content( 'Fines Finest Booking', wp_kses_post( self::policy_text() ) );
	}

	/**
	 * HTML des Textbausteins, nach dem, was das Plugin mit den aktuellen Einstellungen tut.
	 *
	 * @return string
	 */
	public static function policy_text() {

		$days  = (int) ffbooking_get_setting( 'retention_days', 730 );
		$types = FFBooking_Install::ready() ? FFBooking_Event_Types::all() : array();

		$content  = '<h3>' . esc_html__( 'Appointment booking', 'fines-finest-booking' ) . '</h3>';
		$content .= '<p>' . esc_html__( 'When you book an appointment through this website, I store your name, your email address, optionally your phone number, your answers to the questions in the booking form, and the date and time of the appointment. This data is kept in the database of this website.', 'fines-finest-booking' ) . '</p>';
		$content .= '<p>' . esc_html__( 'The legal basis is Art. 6 (1) (b) GDPR (steps prior to entering into a contract) and your consent under Art. 6 (1) (a) GDPR.', 'fines-finest-booking' ) . '</p>';
		$content .= '<p>' . esc_html__( 'The appointment is also added to my Google Calendar. Your name, your email address, your phone number if given, your answers from the form and the page or ad you booked from are transmitted to Google for this. The provider is Google Ireland Limited, Gordon House, Barrow Street, Dublin 4, Ireland. If the appointment takes place via Google Meet, a video call link is created as well.', 'fines-finest-booking' ) . '</p>';
		if ( FFBooking_Brevo::is_configured() ) {
			$content .= '<p>' . esc_html__( 'Your name, your email address, your phone number if given, the appointment type, the day of the appointment, its status and the page or ad you booked from are also stored as a contact with Brevo (Brevo SAS, Paris, France), the service I use for emails and contacts.', 'fines-finest-booking' ) . '</p>';
			$content .= '<p>' . esc_html__( 'If I send emails about your appointment through Brevo, your name, your email address and the appointment details are transmitted to Brevo for this. Brevo measures whether the email was opened and links were clicked. A reminder can be scheduled at Brevo ahead of time and is deleted there when you cancel or move the appointment.', 'fines-finest-booking' ) . '</p>';
		}
		if ( FFBooking_Campaign::enabled() ) {
			$content .= '<p>' . esc_html__( 'If you reach the booking page through a link from an ad or a social media profile, I store the identifier contained in the link (for example the name of the platform and of the ad) together with your booking. This shows me which ad or link led to the appointment. Your browser keeps the identifier only in the open tab until you close it. No cookie is set.', 'fines-finest-booking' ) . '</p>';
		}
		$content .= self::policy_requests( $types );
		$content .= '<p>' . esc_html__( 'For each booking I record what happened to it and when, for example that it was booked, confirmed, moved or cancelled, whether you, I or the website did this and whether an email about it could be sent. This history contains no email texts and is deleted together with the booking.', 'fines-finest-booking' ) . '</p>';
		$content .= '<p>' . esc_html__( 'If we arrange an appointment by phone, by email or in person, I enter it myself. I then store the same details as for a booking through the form, sometimes with an internal note. No consent is recorded for such an entry, because you did not tick a box on this website. The appointment is added to my Google Calendar like any other.', 'fines-finest-booking' );
		if ( FFBooking_Brevo::is_configured() ) {
			$content .= ' ' . esc_html__( 'You are only stored as a contact with Brevo if you agreed to that.', 'fines-finest-booking' );
		}
		$content .= '</p>';
		if ( self::followup_in_use( $types ) ) {
			$content .= '<p>' . esc_html__( 'After the appointment I may send you an email, for example to thank you or with links to documents. It goes to the email address you gave for the booking. If you do not want it, let me know.', 'fines-finest-booking' ) . '</p>';
		}
		if ( $days > 0 ) {
			$content .= '<p>' . esc_html(
				sprintf(
					/* translators: %d: number of days */
					_n( 'Booking data is deleted automatically after %d day. You can request access to or deletion of your data at any time.', 'Booking data is deleted automatically after %d days. You can request access to or deletion of your data at any time.', $days, 'fines-finest-booking' ),
					$days
				)
			) . '</p>';
		} else {
			// Aufbewahrung 0 heisst: Es wird nichts automatisch geloescht.
			$content .= '<p>' . esc_html__( 'Booking data is not deleted automatically. I delete it when it is no longer needed. You can request access to or deletion of your data at any time.', 'fines-finest-booking' ) . '</p>';
		}

		return $content;
	}

	/**
	 * Absatz zu Anfragen, nur wenn ein Termintyp Buchungen erst bestaetigt.
	 *
	 * @param array $types Termintypen.
	 * @return string HTML.
	 */
	protected static function policy_requests( $types ) {
		$used = false;
		foreach ( (array) $types as $type ) {
			$used = $used || ! empty( $type['requires_approval'] );
		}
		if ( ! $used ) {
			return '';
		}

		$text = esc_html__( 'For some appointment types I confirm each booking myself. Your booking is then a request first. I store it like a booking and hold the time for you until a deadline named in the email about your request. Nothing is entered in my Google Calendar before I confirm it.', 'fines-finest-booking' );
		if ( FFBooking_Brevo::is_configured() ) {
			$text .= ' ' . esc_html__( 'You are not stored as a contact with Brevo before that either.', 'fines-finest-booking' );
		}

		return '<p>' . $text . '</p><p>' . esc_html__( 'If I decline the request or do not answer in time, no appointment is made and you get an email. You can withdraw the request with the link in the first email. A message I send with a decline is stored with the request. Declined, expired and withdrawn requests are kept and deleted like bookings.', 'fines-finest-booking' ) . '</p>';
	}

	/**
	 * Ist die E-Mail nach dem Termin irgendwo eingeschaltet?
	 *
	 * @param array $types Termintypen.
	 * @return bool
	 */
	protected static function followup_in_use( $types ) {
		foreach ( (array) $types as $type ) {
			if ( FFBooking_Followup::enabled( $type ) ) {
				return true;
			}
		}

		return false;
	}
}
