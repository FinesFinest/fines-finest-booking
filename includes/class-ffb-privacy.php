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
				array(
					'name'  => __( 'Consent given on', 'fines-finest-booking' ),
					'value' => (string) $row['consent_at'],
				),
			);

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
			foreach ( $more as $label => $value ) {
				$data[] = array(
					'name'  => $label,
					'value' => $value,
				);
			}

			foreach ( (array) json_decode( (string) $row['answers'], true ) as $label => $value ) {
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

		$days = (int) ffbooking_get_setting( 'retention_days', 730 );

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
}
