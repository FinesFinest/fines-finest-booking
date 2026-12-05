<?php
/**
 * Grundlage fuer die Tests der Nachpruefung 1.9.0 (Restpunkte A bis H).
 *
 * @package FinesFinestBooking
 */

require_once __DIR__ . '/PruefrundeServer.php';

if ( ! class_exists( 'FFBooking_Test_Answer' ) ) {
	/**
	 * Gestellte Antwort fuer wp_remote_request() der Tests, bei der waehrend der "Anfrage" etwas passiert.
	 *
	 * Die Ersatzfunktionen lesen eine Antwort als Feld [ Status, Inhalt ]. Dieses Objekt verhaelt sich so und
	 * ruft beim ersten Lesen des Status einmal $during auf: So laesst sich nachstellen, dass ein anderer Aufruf
	 * etwas speichert, waehrend dieser auf Google oder Brevo wartet.
	 */
	class FFBooking_Test_Answer implements ArrayAccess {

		private $answer;
		private $during;

		public function __construct( array $answer, callable $during ) {
			$this->answer = $answer;
			$this->during = $during;
		}

		public function offsetExists( $offset ): bool {
			return isset( $this->answer[ $offset ] );
		}

		#[\ReturnTypeWillChange]
		public function offsetGet( $offset ) {
			if ( null !== $this->during ) {
				$during       = $this->during;
				$this->during = null;
				$during();
			}

			return $this->answer[ $offset ];
		}

		public function offsetSet( $offset, $value ): void {
			$this->answer[ $offset ] = $value;
		}

		public function offsetUnset( $offset ): void {
			unset( $this->answer[ $offset ] );
		}
	}
}

if ( ! class_exists( 'FFBooking_Nachpruefung_Wpdb' ) ) {
	/**
	 * Fake-Datenbank, die einen Termintyp auch ueber seinen Slug findet und Sperren vergibt.
	 *
	 * lock: Antwort auf GET_LOCK (1 geholt, 0 belegt, null keine Sperren).
	 */
	class FFBooking_Nachpruefung_Wpdb extends FFBooking_Server_Wpdb {

		public $lock = 1;

		public function get_var( $query ) {
			$this->queries[] = $query;

			return false !== strpos( $query, 'GET_LOCK' ) ? $this->lock : null;
		}

		public function get_row( $query, $output = null ) {
			if ( false !== strpos( $query, 'ffbooking_event_types' ) && preg_match( "/slug = '([^']*)'/", $query, $m ) ) {
				$this->queries[] = $query;
				foreach ( $this->types as $type ) {
					if ( isset( $type['slug'] ) && $type['slug'] === $m[1] ) {
						return $type;
					}
				}
				return null;
			}

			return parent::get_row( $query, $output );
		}
	}
}

/**
 * Gemeinsame Grundlage: Google verbunden, ein Termintyp, eine Buchung in drei Tagen.
 */
abstract class FFBooking_Nachpruefung_Test_Case extends FFBooking_Brevo_Test_Case {

	const CALENDAR = 'ziel@group.calendar.google.com';

	protected function setUp(): void {
		parent::setUp();
		$this->db                                = new FFBooking_Nachpruefung_Wpdb();
		$GLOBALS['wpdb']                         = $this->db;
		$GLOBALS['ffbooking_test_actions']       = array();
		$GLOBALS['ffbooking_test_cache_deletes'] = array();
		$GLOBALS['ffbooking_test_db_options']    = array();
		$GLOBALS['ffbooking_test_settings']      = array(
			'notify_email'       => 'fine@example.com',
			'google_calendar_id' => self::CALENDAR,
			'brevo_api_key'      => 'xkeysib-test',
		);
		$_SERVER['REMOTE_ADDR']                  = '10.0.0.9';
		unset( $GLOBALS['ffbooking_test_now'] );
		$this->connect();
	}

	protected function tearDown(): void {
		parent::tearDown();
		$GLOBALS['ffbooking_test_db_options'] = array();
		unset( $GLOBALS['ffbooking_test_actions'], $_SERVER['REMOTE_ADDR'] );
	}

	protected function connect() {
		update_option(
			FFBooking_Google::OPTION,
			array(
				'refresh_token' => 'r',
				'access_token'  => 'a',
				'expires_at'    => time() + 3000,
			)
		);
	}

	/**
	 * Termintyp, an jedem Wochentag von 9 bis 17 Uhr buchbar.
	 */
	protected function type( array $overrides = array() ) {
		$hours = array();
		for ( $day = 1; $day <= 7; $day++ ) {
			$hours[ (string) $day ] = array( array( '09:00', '17:00' ) );
		}
		$this->db->types[1] = array_merge(
			array(
				'id'               => '1',
				'slug'             => 'erstgespraech',
				'title'            => 'Erstgespräch',
				'description'      => '',
				'duration'         => '30',
				'slot_step'        => '30',
				'buffer_before'    => '0',
				'buffer_after'     => '0',
				'min_notice'       => '0',
				'max_days'         => '45',
				'daily_limit'      => '0',
				'location'         => 'meet',
				'location_note'    => '',
				'calendar_title'   => '',
				'calendar_buffers' => '0',
				'active'           => '1',
				'sort_order'       => '0',
				'availability'     => json_encode( $hours ),
				'blackouts'        => '[]',
				'questions'        => '[]',
				'mail_texts'       => '',
				'mail_language'    => '',
				'reminder_minutes' => '1440',
				'allow_reschedule' => '1',
				'allow_switch_to'  => '1',
			),
			$overrides
		);

		return FFBooking_Event_Types::get( 1 );
	}

	/**
	 * Start der Beispielbuchung: in drei Tagen um 10 Uhr Ortszeit, als UTC.
	 */
	protected function start() {
		return ( new DateTimeImmutable( 'now', ffbooking_timezone() ) )->modify( '+3 days' )->setTime( 10, 0, 0 )->setTimezone( new DateTimeZone( 'UTC' ) );
	}

	/**
	 * Bestaetigte Buchung ohne Kalendereintrag.
	 */
	protected function row( array $overrides = array() ) {
		$start = $this->start();

		return array_merge(
			array(
				'id'                 => '5',
				'event_type_id'      => '1',
				'start_utc'          => $start->format( 'Y-m-d H:i:s' ),
				'end_utc'            => $start->modify( '+30 minutes' )->format( 'Y-m-d H:i:s' ),
				'name'               => 'Maria Muster',
				'email'              => 'maria@kundin.example',
				'phone'              => '',
				'answers'            => '{}',
				'status'             => 'confirmed',
				'token'              => str_repeat( 'ab', 24 ),
				'operator_token'     => str_repeat( 'cd', 24 ),
				'source'             => 'Startseite',
				'meet_url'           => '',
				'google_event_id'    => '',
				'google_before_id'   => '',
				'google_after_id'    => '',
				'google_calendar_id' => '',
				'ics_sequence'       => '0',
				'reminder_state'     => 'off',
				'reminder_at'        => null,
				'rescheduled_from'   => '',
				'rescheduled_at'     => null,
				'cancel_message'     => '',
				'cancelled_by'       => '',
				'brevo_reminder_id'  => '',
			),
			$overrides
		);
	}

	protected function down() {
		return array( 503, array( 'error' => array( 'message' => 'Backend Error' ) ) );
	}

	protected function free() {
		return array( 200, array( 'calendars' => array( self::CALENDAR => array( 'busy' => array() ) ) ) );
	}

	protected function timeout() {
		return new WP_Error( 'http_request_failed', 'cURL error 28: Operation timed out after 20001 milliseconds' );
	}

	protected function log_text() {
		return implode( "\n", array_column( (array) get_option( 'ffbooking_google_log', array() ), 'text' ) );
	}

	protected function methods() {
		return array_column( $this->calls(), 'method' );
	}

	protected function lock_queries() {
		return array_values( preg_grep( '/GET_LOCK|RELEASE_LOCK/', $this->db->queries ) );
	}
}

if ( ! function_exists( 'wpautop' ) ) {
	function wpautop( $text ) {
		return '' === trim( (string) $text ) ? '' : '<p>' . $text . '</p>';
	}
}
