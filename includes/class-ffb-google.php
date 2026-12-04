<?php
/**
 * Google-Kalender-Anbindung ueber OAuth 2.0.
 *
 * @package FinesFinestBooking
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * OAuth, FreeBusy, Termine anlegen und loeschen.
 */
class FFBooking_Google {

	const OPTION     = 'ffbooking_google_tokens';
	const AUTH_URL   = 'https://accounts.google.com/o/oauth2/v2/auth';
	const TOKEN_URL  = 'https://oauth2.googleapis.com/token';
	const REVOKE_URL = 'https://oauth2.googleapis.com/revoke';
	const API_BASE   = 'https://www.googleapis.com/calendar/v3';
	const SCOPE      = 'https://www.googleapis.com/auth/calendar.events https://www.googleapis.com/auth/calendar.readonly';

	/**
	 * Redirect-URI fuer die Google-Cloud-Konsole.
	 *
	 * @return string
	 */
	public static function redirect_uri() {
		return admin_url( 'admin.php?page=ffbooking-settings' );
	}

	/**
	 * Gespeicherte Token, entschluesselt.
	 *
	 * @return array
	 */
	public static function tokens() {
		return FFBooking_Secrets::open_tokens( get_option( self::OPTION, array() ) );
	}

	/**
	 * Speichert Token verschluesselt.
	 *
	 * @param array $tokens Token im Klartext.
	 */
	protected static function save_tokens( $tokens ) {
		update_option( self::OPTION, FFBooking_Secrets::seal_tokens( $tokens ), false );
		FFBooking_Secrets::clear_problem( 'google_tokens' );
	}

	/**
	 * Ist eine Verbindung eingerichtet?
	 *
	 * @return bool
	 */
	public static function is_connected() {
		$tokens = self::tokens();

		return ! empty( $tokens['refresh_token'] );
	}

	/**
	 * Mailadresse des verbundenen Kontos.
	 *
	 * @return string
	 */
	public static function connected_account() {
		$tokens = self::tokens();

		return isset( $tokens['account'] ) ? (string) $tokens['account'] : '';
	}

	/**
	 * Link zum Verbinden.
	 *
	 * Ohne Angaben fuer das Backend. Die Einladungsseite gibt ihre eigene Weiterleitungs-URI und
	 * den State ihres Links mit, damit Backend und Einladung sich nicht gegenseitig stoeren.
	 *
	 * @param string|null $redirect Weiterleitungs-URI.
	 * @param string|null $state    State.
	 * @return string
	 */
	public static function auth_url( $redirect = null, $state = null ) {
		$client_id = ffbooking_get_setting( 'google_client_id' );
		if ( ! $client_id ) {
			return '';
		}

		if ( null === $state ) {
			// Zufaelliger State, 15 Minuten gueltig. Ein noch gueltiger wird weiterverwendet,
			// damit zwei offene Einstellungsseiten sich nicht gegenseitig ungueltig machen.
			$state = get_transient( 'ffbooking_oauth_state' );
			if ( ! is_string( $state ) || '' === $state ) {
				$state = wp_generate_password( 32, false );
				set_transient( 'ffbooking_oauth_state', $state, 15 * MINUTE_IN_SECONDS );
			}
		}

		return add_query_arg(
			array(
				'client_id'              => rawurlencode( $client_id ),
				'redirect_uri'           => rawurlencode( null === $redirect ? self::redirect_uri() : $redirect ),
				'response_type'          => 'code',
				'scope'                  => rawurlencode( self::SCOPE ),
				'access_type'            => 'offline',
				'prompt'                 => 'consent',
				'include_granted_scopes' => 'true',
				'state'                  => $state,
			),
			self::AUTH_URL
		);
	}

	/**
	 * Tauscht den Code gegen Tokens.
	 *
	 * @param string      $code     Autorisierungscode.
	 * @param string|null $redirect Weiterleitungs-URI, ohne Angabe die des Backends.
	 * @return true|WP_Error
	 */
	public static function exchange_code( $code, $redirect = null ) {
		$response = wp_remote_post(
			self::TOKEN_URL,
			array(
				'timeout' => 20,
				'body'    => array(
					'code'          => $code,
					'client_id'     => ffbooking_get_setting( 'google_client_id' ),
					'client_secret' => ffbooking_get_setting( 'google_client_secret' ),
					'redirect_uri'  => null === $redirect ? self::redirect_uri() : $redirect,
					'grant_type'    => 'authorization_code',
				),
			)
		);

		$body = self::parse( $response );
		if ( is_wp_error( $body ) ) {
			return $body;
		}

		// Auf Googles Zustimmungsseite lassen sich einzelne Haken abwaehlen. Dann kommt ein Token ohne Kalenderzugriff.
		$fehlend = FFBooking_Google_Check::missing_scopes( isset( $body['scope'] ) ? $body['scope'] : null );
		if ( $fehlend ) {
			if ( ! empty( $body['refresh_token'] ) ) {
				wp_remote_post(
					self::REVOKE_URL,
					array(
						'timeout' => 15,
						'body'    => array( 'token' => $body['refresh_token'] ),
					)
				);
			}

			return new WP_Error( 'ffbooking_scope_missing', __( 'Google did not give the plugin access to the calendar. On the Google consent screen, tick every checkbox for the calendar, then connect again.', 'fines-finest-booking' ) );
		}

		if ( empty( $body['refresh_token'] ) ) {
			return new WP_Error( 'ffbooking_no_refresh', __( 'Google did not send a refresh token. Remove the app at myaccount.google.com/permissions and connect it again.', 'fines-finest-booking' ) );
		}

		$tokens = array(
			'refresh_token' => $body['refresh_token'],
			'access_token'  => isset( $body['access_token'] ) ? $body['access_token'] : '',
			'expires_at'    => time() + (int) ( $body['expires_in'] ?? 3500 ) - 60,
			'account'       => '',
		);

		self::save_tokens( $tokens );
		FFBooking_Google_Check::forget();
		FFBooking_Google_Alert::record_success();

		$profile = self::request( 'GET', '/calendars/primary' );
		if ( ! is_wp_error( $profile ) && ! empty( $profile['id'] ) ) {
			$tokens['account'] = $profile['id'];
			self::save_tokens( $tokens );
		}

		update_option( 'ffbooking_busy_cache_version', (int) get_option( 'ffbooking_busy_cache_version', 1 ) + 1, false );

		return true;
	}

	/**
	 * Trennt die Verbindung.
	 */
	public static function disconnect() {
		$tokens = self::tokens();

		if ( ! empty( $tokens['refresh_token'] ) ) {
			wp_remote_post(
				self::REVOKE_URL,
				array(
					'timeout' => 15,
					'body'    => array( 'token' => $tokens['refresh_token'] ),
				)
			);
		}

		delete_option( self::OPTION );
		FFBooking_Secrets::clear_problem( 'google_tokens' );
		FFBooking_Google_Check::forget();
		update_option( 'ffbooking_busy_cache_version', (int) get_option( 'ffbooking_busy_cache_version', 1 ) + 1, false );
	}

	/**
	 * Gueltiges Access-Token, bei Bedarf erneuert.
	 *
	 * @return string|WP_Error
	 */
	protected static function access_token() {
		$tokens = self::tokens();

		if ( empty( $tokens['refresh_token'] ) ) {
			return new WP_Error( 'ffbooking_not_connected', __( 'Google Calendar is not connected.', 'fines-finest-booking' ) );
		}

		if ( ! empty( $tokens['access_token'] ) && ! empty( $tokens['expires_at'] ) && $tokens['expires_at'] > time() ) {
			return $tokens['access_token'];
		}

		$response = wp_remote_post(
			self::TOKEN_URL,
			array(
				'timeout' => 20,
				'body'    => array(
					'refresh_token' => $tokens['refresh_token'],
					'client_id'     => ffbooking_get_setting( 'google_client_id' ),
					'client_secret' => ffbooking_get_setting( 'google_client_secret' ),
					'grant_type'    => 'refresh_token',
				),
			)
		);

		$body = self::parse( $response );
		if ( is_wp_error( $body ) ) {
			$info = $body->get_error_data();
			if ( is_array( $info ) ) {
				FFBooking_Google_Check::remember_problem( $info );
			}
			FFBooking_Google_Alert::record_error( $body );

			return $body;
		}

		if ( empty( $body['access_token'] ) ) {
			return new WP_Error( 'ffbooking_refresh_failed', __( 'The Google token could not be renewed.', 'fines-finest-booking' ) );
		}

		$tokens['access_token'] = $body['access_token'];
		$tokens['expires_at']   = time() + (int) ( $body['expires_in'] ?? 3500 ) - 60;
		self::save_tokens( $tokens );
		delete_option( FFBooking_Google_Check::PROBLEM_OPTION );
		FFBooking_Google_Alert::record_success();

		return $tokens['access_token'];
	}

	/**
	 * Fuehrt einen API-Aufruf aus.
	 *
	 * @param string $method HTTP-Methode.
	 * @param string $path   Pfad ab API_BASE.
	 * @param array  $body   Request-Body.
	 * @param array  $query  Query-Parameter.
	 * @return array|WP_Error
	 */
	protected static function request( $method, $path, $body = null, $query = array() ) {
		$token = self::access_token();
		if ( is_wp_error( $token ) ) {
			return $token;
		}

		$url = self::API_BASE . $path;
		if ( $query ) {
			$url = add_query_arg( $query, $url );
		}

		$args = array(
			'method'  => $method,
			'timeout' => 20,
			'headers' => array(
				'Authorization' => 'Bearer ' . $token,
				'Content-Type'  => 'application/json',
			),
		);

		if ( null !== $body ) {
			$args['body'] = wp_json_encode( $body );
		}

		$result = self::parse( wp_remote_request( $url, $args ) );

		// Jede Antwort zaehlt fuer die Meldung einer Stoerung: Fehler merken, Erfolg beendet den Vorfall.
		if ( is_wp_error( $result ) ) {
			FFBooking_Google_Alert::record_error( $result );
		} else {
			FFBooking_Google_Alert::record_success();
		}

		return $result;
	}

	/**
	 * Wertet eine HTTP-Antwort aus.
	 *
	 * @param array|WP_Error $response Antwort.
	 * @return array|WP_Error
	 */
	protected static function parse( $response ) {
		if ( is_wp_error( $response ) ) {
			return $response;
		}

		$code = (int) wp_remote_retrieve_response_code( $response );
		$raw  = wp_remote_retrieve_body( $response );
		$data = json_decode( $raw, true );

		if ( $code >= 200 && $code < 300 ) {
			return is_array( $data ) ? $data : array();
		}

		$message = isset( $data['error']['message'] ) ? $data['error']['message'] : ( isset( $data['error_description'] ) ? $data['error_description'] : $raw );

		// Die Angaben zum Fehler bleiben am WP_Error, damit die Einstellungsseite ihn in einfachen Worten erklaeren kann.
		$info = array(
			'status'  => $code,
			'oauth'   => ( is_array( $data ) && isset( $data['error'] ) && is_string( $data['error'] ) ) ? $data['error'] : '',
			'reason'  => '',
			'message' => is_string( $message ) ? $message : '',
		);
		if ( isset( $data['error']['errors'][0]['reason'] ) ) {
			$info['reason'] = (string) $data['error']['errors'][0]['reason'];
		} elseif ( isset( $data['error']['details'][0]['reason'] ) ) {
			$info['reason'] = (string) $data['error']['details'][0]['reason'];
		}

		return new WP_Error(
			'ffbooking_google_http_' . $code,
			sprintf(
				/* translators: 1: HTTP status code, 2: error message from Google */
				__( 'Google API (%1$d): %2$s', 'fines-finest-booking' ),
				$code,
				$message
			),
			$info
		);
	}

	/**
	 * Kalender-IDs, die auf Belegung geprueft werden.
	 *
	 * @return array
	 */
	protected static function busy_calendar_ids() {
		$ids = array( ffbooking_get_setting( 'google_calendar_id', 'primary' ) );

		$extra = ffbooking_get_setting( 'google_busy_calendars' );
		if ( $extra ) {
			foreach ( preg_split( '/[\s,;]+/', $extra ) as $id ) {
				$id = trim( $id );
				if ( $id ) {
					$ids[] = $id;
				}
			}
		}

		return array_values( array_unique( array_filter( $ids ) ) );
	}

	/**
	 * Listet die Kalender, die das verbundene Konto sehen darf.
	 *
	 * Genau diese koennen abgefragt werden. Ein Kalender aus einem anderen
	 * Google-Konto taucht hier nur auf, wenn er mit diesem Konto geteilt wurde.
	 *
	 * @param bool $force Cache uebergehen.
	 * @return array|WP_Error Liste aus id => array( name, schreiben, primaer ).
	 */
	public static function get_calendars( $force = false ) {
		if ( ! self::is_connected() ) {
			return new WP_Error( 'ffbooking_not_connected', __( 'Google Calendar is not connected.', 'fines-finest-booking' ) );
		}

		$cache_key = 'ffbooking_calendar_list_' . (int) get_option( 'ffbooking_busy_cache_version', 1 );

		if ( ! $force ) {
			$cached = get_transient( $cache_key );
			if ( is_array( $cached ) ) {
				return $cached;
			}
		}

		$result = self::request(
			'GET',
			'/users/me/calendarList',
			null,
			array(
				'maxResults'    => 250,
				'minAccessRole' => 'freeBusyReader',
			)
		);

		if ( is_wp_error( $result ) ) {
			return $result;
		}

		$calendars = array();
		foreach ( (array) ( $result['items'] ?? array() ) as $item ) {
			if ( empty( $item['id'] ) ) {
				continue;
			}
			$rolle = isset( $item['accessRole'] ) ? $item['accessRole'] : '';

			$calendars[ $item['id'] ] = array(
				'name'      => isset( $item['summary'] ) ? $item['summary'] : $item['id'],
				'schreiben' => in_array( $rolle, array( 'owner', 'writer' ), true ),
				'lesen'     => in_array( $rolle, array( 'owner', 'writer', 'reader' ), true ),
				'primaer'   => ! empty( $item['primary'] ),
			);
		}

		set_transient( $cache_key, $calendars, 10 * MINUTE_IN_SECONDS );

		return $calendars;
	}

	/**
	 * Kalender, die das Plugin auf belegte Zeiten prueft: Zielkalender und die angehakten.
	 *
	 * @return array
	 */
	public static function checked_calendar_ids() {
		return self::busy_calendar_ids();
	}

	/**
	 * Darf das Plugin einzelne Eintraege dieses Kalenders lesen, nicht nur "frei oder belegt"?
	 *
	 * Ohne Kalenderliste wird es versucht, ein Fehler faellt dann auf freeBusy zurueck.
	 *
	 * @param string $calendar_id Kalender.
	 * @return bool
	 */
	public static function can_read_details( $calendar_id ) {
		if ( 'primary' === $calendar_id ) {
			return true;
		}
		$kalender = self::get_calendars();
		if ( ! is_array( $kalender ) || ! isset( $kalender[ $calendar_id ] ) ) {
			return true;
		}

		// Aeltere Zwischenspeicher ohne "lesen": dann versuchen.
		return ! isset( $kalender[ $calendar_id ]['lesen'] ) || $kalender[ $calendar_id ]['lesen'];
	}

	/**
	 * Eintraege eines Kalenders ueber events.list, alle Seiten.
	 *
	 * @param string $calendar_id Kalender.
	 * @param array  $query       Zusaetzliche Parameter (timeMin, timeMax, singleEvents).
	 * @return array|WP_Error Liste der Eintraege.
	 */
	public static function list_events( $calendar_id, $query ) {
		$items = array();
		$token = '';

		// Hoechstens 20 Seiten zu je 2500 Eintraegen, damit ein riesiger Kalender die Seite nicht aufhaelt.
		for ( $seite = 0; $seite < 20; $seite++ ) {
			$params = array_merge(
				array(
					'maxResults'  => 2500,
					'showDeleted' => 'false',
					'fields'      => 'nextPageToken,items(id,status,summary,start,end,transparency,recurrence,recurringEventId,attendees(self,responseStatus))',
				),
				$query
			);
			if ( '' !== $token ) {
				$params['pageToken'] = $token;
			}

			$result = self::request( 'GET', '/calendars/' . rawurlencode( $calendar_id ) . '/events', null, $params );
			if ( is_wp_error( $result ) ) {
				return $result;
			}

			$items = array_merge( $items, (array) ( $result['items'] ?? array() ) );
			$token = isset( $result['nextPageToken'] ) ? (string) $result['nextPageToken'] : '';
			if ( '' === $token ) {
				break;
			}
		}

		return $items;
	}

	/**
	 * Kalender, die eingetragen sind, aber von Google nicht geliefert werden.
	 *
	 * @return array Liste der IDs.
	 */
	public static function unreachable_busy_calendars() {
		$kalender = self::get_calendars();
		if ( is_wp_error( $kalender ) ) {
			return array();
		}

		$fehlend = array();
		foreach ( self::busy_calendar_ids() as $id ) {
			if ( 'primary' === $id ) {
				continue;
			}
			if ( ! isset( $kalender[ $id ] ) ) {
				$fehlend[] = $id;
			}
		}

		return $fehlend;
	}

	/**
	 * Holt belegte Zeiten aus Google.
	 *
	 * @param DateTimeInterface $from Start (UTC).
	 * @param DateTimeInterface $to   Ende (UTC).
	 * @return array|WP_Error Liste aus [start_ts, end_ts]. Fehler, wenn Google nicht antwortet
	 *                        oder den Zielkalender nicht liefert: Dann ist unbekannt, was belegt ist.
	 */
	public static function get_busy( $from, $to ) {
		if ( ! self::is_connected() ) {
			return array();
		}

		$version   = (int) get_option( 'ffbooking_busy_cache_version', 1 );
		$allday    = FFBooking_Allday::enabled();
		$cache_key = 'ffbooking_busy_' . md5( $version . $from->format( 'c' ) . $to->format( 'c' ) . implode( ',', self::busy_calendar_ids() ) . ( $allday ? '|allday|' . wp_json_encode( array( FFBooking_Allday::rules(), FFBooking_Allday::choices() ) ) : '' ) );
		$cached    = get_transient( $cache_key );
		if ( is_array( $cached ) ) {
			return $cached;
		}

		$ziel     = (string) ffbooking_get_setting( 'google_calendar_id', 'primary' );
		$busy     = array();
		$fb_ids   = array();
		$time_min = gmdate( 'Y-m-d\TH:i:s\Z', $from->getTimestamp() );
		$time_max = gmdate( 'Y-m-d\TH:i:s\Z', $to->getTimestamp() );

		foreach ( self::busy_calendar_ids() as $id ) {
			// Weicht die Grundeinstellung fuer ganztaegige Eintraege ab: die Eintraege selbst lesen.
			if ( $allday && self::can_read_details( $id ) ) {
				$events = self::list_events(
					$id,
					array(
						'singleEvents' => 'true',
						'timeMin'      => $time_min,
						'timeMax'      => $time_max,
					)
				);
				if ( ! is_wp_error( $events ) ) {
					$busy = array_merge( $busy, FFBooking_Allday::busy_from_events( $id, $events, FFBooking_Allday::choices(), ffbooking_timezone(), FFBooking_Allday::rules() ) );
					continue;
				}
				// Kein Einblick in Einzelheiten: wie bisher ueber freeBusy, dort zaehlen ganztaegige Eintraege als belegt.
			}
			$fb_ids[] = $id;
		}

		if ( ! $fb_ids ) {
			set_transient( $cache_key, $busy, 120 );
			return $busy;
		}

		$items = array();
		foreach ( $fb_ids as $id ) {
			$items[] = array( 'id' => $id );
		}

		$result = self::request(
			'POST',
			'/freeBusy',
			array(
				'timeMin' => $time_min,
				'timeMax' => $time_max,
				'items'   => $items,
			)
		);

		if ( is_wp_error( $result ) ) {
			self::log(
				sprintf(
					/* translators: %s: error message */
					__( 'freeBusy: %s No slots are offered until this is resolved.', 'fines-finest-booking' ),
					$result->get_error_message()
				)
			);
			return $result;
		}

		if ( ! empty( $result['calendars'] ) && is_array( $result['calendars'] ) ) {
			foreach ( $result['calendars'] as $kalender_id => $calendar ) {
				// Google meldet Probleme pro Kalender, nicht als HTTP-Fehler.
				if ( ! empty( $calendar['errors'] ) ) {
					$gruende = array();
					foreach ( (array) $calendar['errors'] as $fehler ) {
						$gruende[] = isset( $fehler['reason'] ) ? $fehler['reason'] : __( 'unknown', 'fines-finest-booking' );
					}
					$gruende = implode( ', ', $gruende );

					// Ohne den Zielkalender ist unbekannt, was belegt ist: lieber keine Termine anbieten.
					if ( (string) $kalender_id === $ziel ) {
						self::log(
							sprintf(
								/* translators: 1: calendar ID, 2: reasons reported by Google */
								__( 'Target calendar "%1$s" could not be read (%2$s). No slots are offered until this is resolved.', 'fines-finest-booking' ),
								$kalender_id,
								$gruende
							)
						);
						return new WP_Error(
							'ffbooking_calendar_unreadable',
							sprintf(
								/* translators: %s: reasons reported by Google */
								__( 'The target calendar could not be read (%s).', 'fines-finest-booking' ),
								$gruende
							)
						);
					}

					self::log(
						sprintf(
							/* translators: 1: calendar ID, 2: reasons reported by Google */
							__( 'Calendar "%1$s" was not checked (%2$s). It does not block any slots.', 'fines-finest-booking' ),
							$kalender_id,
							$gruende
						)
					);
					continue;
				}

				if ( empty( $calendar['busy'] ) ) {
					continue;
				}
				foreach ( $calendar['busy'] as $block ) {
					$start = strtotime( $block['start'] );
					$end   = strtotime( $block['end'] );
					if ( $start && $end ) {
						$busy[] = array( $start, $end );
					}
				}
			}
		}

		set_transient( $cache_key, $busy, 120 );

		return $busy;
	}

	/**
	 * Legt einen Termin im Kalender an.
	 *
	 * @param array $booking Buchungsdaten.
	 * @param array $event   Termintyp.
	 * @return array|WP_Error Array mit id und meet_url.
	 */
	public static function create_event( $booking, $event ) {
		if ( ! self::is_connected() ) {
			return new WP_Error( 'ffbooking_not_connected', __( 'Google Calendar is not connected.', 'fines-finest-booking' ) );
		}

		$calendar_id = ffbooking_get_setting( 'google_calendar_id', 'primary' );
		$tz          = ffbooking_timezone()->getName();

		$payload = array(
			'summary'     => self::build_summary( $booking, $event ),
			'description' => self::build_description( $booking ),
			'start'       => array(
				'dateTime' => $booking['start_local'],
				'timeZone' => $tz,
			),
			'end'         => array(
				'dateTime' => $booking['end_local'],
				'timeZone' => $tz,
			),
			'attendees'   => array(
				array(
					'email'       => $booking['email'],
					'displayName' => $booking['name'],
				),
			),
			'reminders'   => array(
				'useDefault' => false,
				'overrides'  => array(
					array(
						'method'  => 'popup',
						'minutes' => 30,
					),
				),
			),
		);

		$query = array( 'sendUpdates' => 'none' );

		if ( 'meet' === $event['location'] ) {
			$payload['conferenceData'] = array(
				'createRequest' => array(
					'requestId'             => 'ffb-' . wp_generate_uuid4(),
					'conferenceSolutionKey' => array( 'type' => 'hangoutsMeet' ),
				),
			);
			$query['conferenceDataVersion'] = 1;
		} else {
			$location = self::location_text( $booking, $event );
			if ( '' !== $location ) {
				$payload['location'] = $location;
			}
		}

		$result = self::request( 'POST', '/calendars/' . rawurlencode( $calendar_id ) . '/events', $payload, $query );

		if ( is_wp_error( $result ) ) {
			self::log( 'events.insert: ' . $result->get_error_message() );
			return $result;
		}

		return array(
			'id'       => isset( $result['id'] ) ? $result['id'] : '',
			'meet_url' => self::meet_from_result( $result ),
		);
	}

	/**
	 * Ort des Kalendereintrags bei Telefon oder freiem Ort. Leer bei Google Meet.
	 *
	 * @param array $booking Buchungsdaten.
	 * @param array $event   Termintyp.
	 * @return string
	 */
	protected static function location_text( $booking, $event ) {
		if ( 'phone' === $event['location'] ) {
			/* translators: %s: phone number */
			return ! empty( $booking['phone'] ) ? sprintf( __( 'Phone: %s', 'fines-finest-booking' ), $booking['phone'] ) : __( 'Phone', 'fines-finest-booking' );
		}
		if ( 'meet' !== $event['location'] && ! empty( $event['location_note'] ) ) {
			return (string) $event['location_note'];
		}

		return '';
	}

	/**
	 * Meet-Link aus der Antwort von Google.
	 *
	 * @param array $result Antwort von events.insert oder events.patch.
	 * @return string
	 */
	protected static function meet_from_result( $result ) {
		if ( ! empty( $result['hangoutLink'] ) ) {
			return (string) $result['hangoutLink'];
		}
		if ( ! empty( $result['conferenceData']['entryPoints'] ) ) {
			foreach ( $result['conferenceData']['entryPoints'] as $entry ) {
				if ( isset( $entry['entryPointType'] ) && 'video' === $entry['entryPointType'] && ! empty( $entry['uri'] ) ) {
					return (string) $entry['uri'];
				}
			}
		}

		return '';
	}

	/**
	 * Beschreibung des Kalendereintrags: Kontakt, Antworten, Herkunft.
	 *
	 * @param array $booking Buchungsdaten, answers als Feld.
	 * @return string
	 */
	public static function build_description( $booking ) {
		$lines = array();
		if ( ! empty( $booking['email'] ) ) {
			/* translators: %s: email address */
			$lines[] = sprintf( __( 'Email: %s', 'fines-finest-booking' ), $booking['email'] );
		}
		if ( ! empty( $booking['phone'] ) ) {
			/* translators: %s: phone number */
			$lines[] = sprintf( __( 'Phone: %s', 'fines-finest-booking' ), $booking['phone'] );
		}
		$answers = isset( $booking['answers'] ) ? $booking['answers'] : array();
		if ( is_string( $answers ) ) {
			$answers = json_decode( $answers, true );
		}
		foreach ( (array) $answers as $label => $value ) {
			$lines[] = $label . ': ' . $value;
		}
		if ( ! empty( $booking['source'] ) ) {
			/* translators: %s: page or source the booking was made on */
			$lines[] = sprintf( __( 'Booked on: %s', 'fines-finest-booking' ), $booking['source'] );
		}
		$lines[] = '';
		/* translators: %s: website address */
		$lines[] = sprintf( __( 'Booked via %s', 'fines-finest-booking' ), home_url() );

		return implode( "\n", $lines );
	}

	/**
	 * Baut die Kalendereintraege fuer die Puffer einer Buchung.
	 *
	 * Reines PHP ohne Google, damit die Tests die Zeiten nachrechnen koennen.
	 * Gerechnet wird auf den UTC-Zeitpunkten, so stimmt die Dauer auch ueber
	 * einen Sommerzeitwechsel. Ein Puffer von 0 Minuten ergibt keinen Eintrag.
	 *
	 * @param array $booking Buchung mit start_utc, end_utc, name, email, source.
	 * @param array $event   Termintyp mit buffer_before, buffer_after, title, calendar_title.
	 * @return array before und/oder after => Payload fuer events.insert.
	 */
	public static function buffer_payloads( $booking, $event ) {
		$tz      = ffbooking_timezone();
		$utc     = new DateTimeZone( 'UTC' );
		$start   = new DateTimeImmutable( $booking['start_utc'], $utc );
		$end     = new DateTimeImmutable( $booking['end_utc'], $utc );
		$summary = self::build_summary( $booking, $event );
		$before  = max( 0, (int) $event['buffer_before'] );
		$after   = max( 0, (int) $event['buffer_after'] );

		$spans = array();
		if ( $before > 0 ) {
			$spans['before'] = array(
				/* translators: %s: calendar title of the appointment */
				sprintf( __( 'Preparation: %s', 'fines-finest-booking' ), $summary ),
				$start->modify( '-' . $before . ' minutes' ),
				$start,
			);
		}
		if ( $after > 0 ) {
			$spans['after'] = array(
				/* translators: %s: calendar title of the appointment */
				sprintf( __( 'Follow-up: %s', 'fines-finest-booking' ), $summary ),
				$end,
				$end->modify( '+' . $after . ' minutes' ),
			);
		}

		$payloads = array();
		foreach ( $spans as $key => $span ) {
			$payloads[ $key ] = array(
				'summary'      => $span[0],
				'description'  => __( 'Buffer time for the appointment, entered by Fines Finest Booking. It is deleted together with the appointment.', 'fines-finest-booking' ),
				'start'        => array(
					'dateTime' => $span[1]->setTimezone( $tz )->format( 'Y-m-d\TH:i:s' ),
					'timeZone' => $tz->getName(),
				),
				'end'          => array(
					'dateTime' => $span[2]->setTimezone( $tz )->format( 'Y-m-d\TH:i:s' ),
					'timeZone' => $tz->getName(),
				),
				'transparency' => 'opaque',
				'reminders'    => array(
					'useDefault' => false,
					'overrides'  => array(),
				),
			);
		}

		return $payloads;
	}

	/**
	 * Traegt die Puffer einer Buchung als Sperrzeiten in den Zielkalender ein.
	 *
	 * Jeder Eintrag wird einzeln versucht. Scheitert einer, steht der Grund im
	 * Fehlerprotokoll; die Buchung und der Termineintrag bleiben bestehen.
	 *
	 * @param array $booking Buchungsdaten inklusive id.
	 * @param array $event   Termintyp.
	 * @return array before_id und after_id, leer, wenn nicht angelegt.
	 */
	public static function create_buffer_events( $booking, $event ) {
		$ids = array(
			'before_id' => '',
			'after_id'  => '',
		);

		if ( ! self::is_connected() ) {
			return $ids;
		}

		$calendar_id = ffbooking_get_setting( 'google_calendar_id', 'primary' );

		foreach ( self::buffer_payloads( $booking, $event ) as $key => $payload ) {
			$result = self::request( 'POST', '/calendars/' . rawurlencode( $calendar_id ) . '/events', $payload );

			if ( is_wp_error( $result ) || empty( $result['id'] ) ) {
				self::log(
					sprintf(
						/* translators: 1: booking ID, 2: title of the blocked time, 3: error message from Google */
						__( 'Booking #%1$d: blocked time "%2$s" was not created: %3$s', 'fines-finest-booking' ),
						(int) $booking['id'],
						$payload['summary'],
						is_wp_error( $result ) ? $result->get_error_message() : __( 'Google returned no event ID.', 'fines-finest-booking' )
					)
				);
				continue;
			}

			$ids[ $key . '_id' ] = (string) $result['id'];
		}

		return $ids;
	}

	/**
	 * Baut den Titel des Kalendereintrags aus der Vorlage des Termintyps.
	 *
	 * Platzhalter: {name}, {termintyp}, {quelle}, {datum}, {uhrzeit}, {email}
	 *
	 * @param array $booking Buchungsdaten.
	 * @param array $event   Termintyp.
	 * @return string
	 */
	public static function build_summary( $booking, $event ) {
		$vorlage = isset( $event['calendar_title'] ) ? trim( (string) $event['calendar_title'] ) : '';
		if ( '' === $vorlage ) {
			/* translators: default calendar title; keep the placeholders {termintyp} and {name} as they are */
			$vorlage = __( '{termintyp} with {name}', 'fines-finest-booking' );
		}

		$start = new DateTimeImmutable( $booking['start_utc'], new DateTimeZone( 'UTC' ) );
		$start = $start->setTimezone( ffbooking_timezone() );

		$ersetzungen = array(
			'{name}'      => $booking['name'],
			'{termintyp}' => $event['title'],
			'{quelle}'    => isset( $booking['source'] ) ? $booking['source'] : '',
			/* translators: PHP date format for the {datum} placeholder in calendar titles, see https://www.php.net/manual/datetime.format.php */
			'{datum}'     => $start->format( __( 'Y-m-d', 'fines-finest-booking' ) ),
			'{uhrzeit}'   => $start->format( 'H:i' ),
			'{email}'     => $booking['email'],
		);

		$titel = strtr( $vorlage, $ersetzungen );

		// Leere Platzhalter hinterlassen gern doppelte Trenner.
		$titel = preg_replace( '/\s*[-–|]\s*([-–|]\s*)+/u', ' - ', $titel );
		$titel = trim( preg_replace( '/\s{2,}/u', ' ', $titel ), " \t-–|" );

		return '' === $titel ? $event['title'] : $titel;
	}

	/**
	 * Verschiebt den Kalendereintrag einer Buchung samt Sperrzeiten.
	 *
	 * Bleibt die Art des Orts gleich, wandert derselbe Eintrag auf die neue Zeit: gleiche ID,
	 * gleicher Meet-Link. Wechselt sie (etwa von Meet zu Telefon) oder fehlt der alte Eintrag,
	 * entsteht ein neuer und der alte wird geloescht. Die Sperrzeiten werden immer neu angelegt,
	 * so passen sie auch zu den Puffern eines neuen Termintyps. Google schickt keine eigene Mail.
	 *
	 * @param array      $booking   Buchungsdaten nach dem Verschieben, wie fuer create_event() (mit id).
	 * @param array      $event     Neuer Termintyp.
	 * @param array      $old       Buchung vor dem Verschieben (Datenbankzeile).
	 * @param array|null $old_event Termintyp vor dem Verschieben.
	 * @return array|WP_Error id, meet_url, before_id, after_id. Fehler, wenn der Termin nicht im Kalender steht.
	 */
	public static function move_event( $booking, $event, $old, $old_event ) {
		if ( ! self::is_connected() ) {
			return new WP_Error( 'ffbooking_not_connected', __( 'Google Calendar is not connected.', 'fines-finest-booking' ) );
		}

		$calendar_id = ffbooking_get_setting( 'google_calendar_id', 'primary' );
		$tz          = ffbooking_timezone()->getName();
		$old_id      = isset( $old['google_event_id'] ) ? (string) $old['google_event_id'] : '';
		$same_place  = is_array( $old_event ) && $old_event['location'] === $event['location'];
		$result      = null;

		if ( '' !== $old_id && $same_place ) {
			$patch = array(
				'summary'     => self::build_summary( $booking, $event ),
				'description' => self::build_description( $booking ),
				'start'       => array(
					'dateTime' => $booking['start_local'],
					'timeZone' => $tz,
				),
				'end'         => array(
					'dateTime' => $booking['end_local'],
					'timeZone' => $tz,
				),
			);
			$location = self::location_text( $booking, $event );
			if ( 'meet' !== $event['location'] ) {
				$patch['location'] = $location;
			}

			$patched = self::request( 'PATCH', '/calendars/' . rawurlencode( $calendar_id ) . '/events/' . rawurlencode( $old_id ), $patch, array( 'sendUpdates' => 'none' ) );
			if ( is_wp_error( $patched ) ) {
				// Etwa im Kalender von Hand geloescht: dann einen neuen Eintrag anlegen.
				self::log( 'events.patch: ' . $patched->get_error_message() );
			} else {
				$meet   = self::meet_from_result( $patched );
				$result = array(
					'id'       => $old_id,
					'meet_url' => '' !== $meet ? $meet : ( isset( $old['meet_url'] ) ? (string) $old['meet_url'] : '' ),
				);
			}
		}

		if ( null === $result ) {
			$created = self::create_event( $booking, $event );
			if ( is_wp_error( $created ) ) {
				return $created;
			}
			if ( '' !== $old_id ) {
				self::delete_event( $old_id );
			}
			$result = $created;
		}

		foreach ( array( 'google_before_id', 'google_after_id' ) as $column ) {
			if ( ! empty( $old[ $column ] ) ) {
				self::delete_event( (string) $old[ $column ] );
			}
		}

		$buffers = ! empty( $event['calendar_buffers'] )
			? self::create_buffer_events( $booking, $event )
			: array(
				'before_id' => '',
				'after_id'  => '',
			);

		return array_merge( $result, $buffers );
	}

	/**
	 * Loescht einen Termin.
	 *
	 * @param string $event_id Google-Event-ID.
	 * @return bool
	 */
	public static function delete_event( $event_id ) {
		if ( ! self::is_connected() || ! $event_id ) {
			return false;
		}

		$calendar_id = ffbooking_get_setting( 'google_calendar_id', 'primary' );
		$result      = self::request( 'DELETE', '/calendars/' . rawurlencode( $calendar_id ) . '/events/' . rawurlencode( $event_id ), null, array( 'sendUpdates' => 'none' ) );

		if ( is_wp_error( $result ) ) {
			self::log( 'events.delete: ' . $result->get_error_message() );
			return false;
		}

		return true;
	}

	/**
	 * Schreibt eine Fehlermeldung ins Log-Fenster des Plugins.
	 *
	 * @param string $message Meldung.
	 */
	public static function log( $message ) {
		$log = get_option( 'ffbooking_google_log', array() );
		if ( ! is_array( $log ) ) {
			$log = array();
		}

		array_unshift(
			$log,
			array(
				'time' => current_time( 'mysql' ),
				'text' => (string) $message,
			)
		);

		update_option( 'ffbooking_google_log', array_slice( $log, 0, 20 ), false );
	}
}
