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
		// Ohne Zugriff auf den Kalender gibt es nichts mehr zu loeschen oder zu uebernehmen. Was noch wartete,
		// steht aber weiter im Kalender und sperrt dort Zeiten: einmal ins Protokoll, damit es jemand sieht.
		$waiting = array();
		foreach ( (array) get_option( self::PENDING_OPTION, array() ) as $item ) {
			if ( is_array( $item ) && ! empty( $item['booking'] ) ) {
				$waiting[] = '#' . (int) $item['booking'];
			}
		}
		if ( $waiting ) {
			self::log(
				sprintf(
					/* translators: %s: list of booking numbers, e.g. "#12, #15" */
					__( 'Google was disconnected while calendar entries were still waiting to be deleted (bookings %s). Please check Google Calendar and delete these entries by hand.', 'fines-finest-booking' ),
					implode( ', ', array_unique( $waiting ) )
				)
			);
		}
		delete_option( self::PENDING_OPTION );
		delete_transient( self::RETRY_TRANSIENT );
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
		// Bei einem Serverfehler schickt Google mitunter eine ganze HTML-Seite. Die gehoert weder ins Log noch in eine Mail.
		$message = self::short_error( $message );

		// Die Angaben zum Fehler bleiben am WP_Error, damit die Einstellungsseite ihn in einfachen Worten erklaeren kann.
		$info = array(
			'status'  => $code,
			'oauth'   => ( is_array( $data ) && isset( $data['error'] ) && is_string( $data['error'] ) ) ? $data['error'] : '',
			'reason'  => '',
			'message' => $message,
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
	 * Fehlertext fuer Log und Hinweis-Mail: ohne HTML, in einer Zeile, hoechstens 300 Zeichen.
	 *
	 * @param mixed $text Fehlertext, etwa der Inhalt einer Fehlerantwort.
	 * @return string
	 */
	public static function short_error( $text ) {
		$text = is_scalar( $text ) ? trim( (string) preg_replace( '/\s+/', ' ', wp_strip_all_tags( (string) $text ) ) ) : '';

		return mb_strlen( $text ) > 300 ? mb_substr( $text, 0, 300 ) . '...' : $text;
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
	 * Name des Zwischenspeichers fuer die belegten Zeiten eines Zeitraums.
	 *
	 * @param DateTimeInterface $from Start (UTC).
	 * @param DateTimeInterface $to   Ende (UTC).
	 * @return string
	 */
	protected static function busy_cache_key( $from, $to ) {
		$version = (int) get_option( 'ffbooking_busy_cache_version', 1 );
		$allday  = FFBooking_Allday::enabled();

		return 'ffbooking_busy_' . md5( $version . $from->format( 'c' ) . $to->format( 'c' ) . implode( ',', self::busy_calendar_ids() ) . ( $allday ? '|allday|' . wp_json_encode( array( FFBooking_Allday::rules(), FFBooking_Allday::choices() ) ) : '' ) );
	}

	/**
	 * Kommt get_busy() fuer diesen Zeitraum ohne Anfrage bei Google aus? Ja ohne Verbindung und solange die
	 * belegten Zeiten im Zwischenspeicher stehen. Das Limit der Terminabfrage zaehlt nur die anderen Abrufe.
	 *
	 * @param DateTimeInterface $from Start (UTC).
	 * @param DateTimeInterface $to   Ende (UTC).
	 * @return bool
	 */
	public static function busy_cached( $from, $to ) {
		return ! self::is_connected() || is_array( get_transient( self::busy_cache_key( $from, $to ) ) );
	}

	/**
	 * Holt belegte Zeiten aus Google.
	 *
	 * @param DateTimeInterface $from  Start (UTC).
	 * @param DateTimeInterface $to    Ende (UTC).
	 * @param bool              $fresh Zwischenspeicher uebergehen und Google jetzt fragen. Beim Buchen und Verschieben,
	 *                                 damit ein eben von Hand eingetragener Termin zaehlt. Das Ergebnis wird gespeichert.
	 * @return array|WP_Error Liste aus [start_ts, end_ts]. Fehler, wenn Google nicht antwortet
	 *                        oder den Zielkalender nicht liefert: Dann ist unbekannt, was belegt ist.
	 */
	public static function get_busy( $from, $to, $fresh = false ) {
		if ( ! self::is_connected() ) {
			return array();
		}

		$allday    = FFBooking_Allday::enabled();
		$cache_key = self::busy_cache_key( $from, $to );
		$cached    = $fresh ? false : get_transient( $cache_key );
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
	 * @return array|WP_Error Array mit id, meet_url und calendar_id.
	 */
	public static function create_event( $booking, $event ) {
		if ( ! self::is_connected() ) {
			return new WP_Error( 'ffbooking_not_connected', __( 'Google Calendar is not connected.', 'fines-finest-booking' ) );
		}

		$calendar_id = self::target_calendar_id();
		$tz          = ffbooking_timezone();

		// Ohne Token geht keine Anfrage an den Kalender raus. Dann kann dort auch nichts entstanden sein.
		$token = self::access_token();
		if ( is_wp_error( $token ) ) {
			self::log( 'events.insert: ' . $token->get_error_message() );
			return $token;
		}

		// Die ID vergibt das Plugin selbst. Antwortet Google nicht rechtzeitig und legt den Eintrag trotzdem
		// an, ist er ueber diese ID zu finden und wird wieder geloescht (siehe unten).
		$event_id = self::new_event_id();

		$payload = array(
			'id'          => $event_id,
			'summary'     => self::build_summary( $booking, $event ),
			'description' => self::build_description( $booking ),
			'start'       => self::time_field( $booking['start_local'], $tz ),
			'end'         => self::time_field( $booking['end_local'], $tz ),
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

			// Keine Antwort oder ein Serverfehler: unklar, ob der Eintrag entstanden ist. Die Buchung gilt vorerst
			// als "ohne Kalendereintrag", die ID kommt auf die Warteliste. Der Cron sieht bei Google nach: Gibt es
			// den Eintrag und passt die Buchung noch dazu, bekommt sie ihn samt Meet-Link zurueck. Gibt es ihn
			// nicht, ist die Sache erledigt. Passt die Buchung nicht mehr, wird er geloescht (retry_deletes()).
			if ( self::outcome_unclear( $result ) ) {
				self::queue_delete( $event_id, $calendar_id, $booking, true );
			}

			return $result;
		}

		return array(
			'id'          => isset( $result['id'] ) && '' !== (string) $result['id'] ? (string) $result['id'] : $event_id,
			'meet_url'    => self::meet_from_result( $result ),
			'calendar_id' => $calendar_id,
		);
	}

	/**
	 * Zielkalender aus den Einstellungen.
	 *
	 * @return string
	 */
	public static function target_calendar_id() {
		$id = (string) ffbooking_get_setting( 'google_calendar_id', 'primary' );

		return '' !== $id ? $id : 'primary';
	}

	/**
	 * Kalender, in dem die Google-Eintraege einer Buchung stehen.
	 *
	 * Seit 1.9.0 merkt sich jede Buchung ihren Kalender. Wechselt die Betreiber*in spaeter den Zielkalender,
	 * finden Absage und Verschieben die alten Eintraege weiter. Leer (aeltere Buchungen) heisst: Zielkalender.
	 *
	 * @param array|null $booking Buchung mit google_calendar_id.
	 * @return string
	 */
	public static function calendar_of( $booking ) {
		$id = is_array( $booking ) && isset( $booking['google_calendar_id'] ) ? (string) $booking['google_calendar_id'] : '';

		return '' !== $id ? $id : self::target_calendar_id();
	}

	/**
	 * Neue ID fuer einen Kalendereintrag: "ffb" und 32 zufaellige Hex-Zeichen.
	 *
	 * Google erlaubt eigene IDs aus den Zeichen a bis v und 0 bis 9 (base32hex), 5 bis 1024 Zeichen lang.
	 * Hex-Zeichen liegen darin. Jeder Versuch bekommt eine neue ID: Google vergibt die ID eines geloeschten
	 * Eintrags nicht noch einmal, eine feste ID je Buchung scheiterte beim Neuanlegen nach dem Verschieben.
	 *
	 * @return string
	 */
	public static function new_event_id() {
		return 'ffb' . bin2hex( random_bytes( 16 ) );
	}

	/**
	 * Ist nach diesem Fehler unklar, ob Google die Anfrage ausgefuehrt hat?
	 *
	 * Ja bei einem Fehler ohne HTTP-Status (Zeitueberschreitung, Verbindung abgebrochen) und bei 5xx.
	 * Bei 4xx hat Google die Anfrage abgelehnt.
	 *
	 * @param WP_Error $error Fehler aus request().
	 * @return bool
	 */
	public static function outcome_unclear( $error ) {
		$status = self::error_status( $error );

		return 0 === $status || $status >= 500;
	}

	/**
	 * HTTP-Status eines Fehlers aus request(), 0 ohne Antwort von Google.
	 *
	 * @param WP_Error $error Fehler.
	 * @return int
	 */
	public static function error_status( $error ) {
		$info = is_wp_error( $error ) ? $error->get_error_data() : null;

		return is_array( $info ) && isset( $info['status'] ) ? (int) $info['status'] : 0;
	}

	/**
	 * Zeitangabe fuer start und end eines Kalendereintrags.
	 *
	 * Google verlangt in timeZone einen IANA-Namen wie Europe/Berlin. Steht die Website auf einem festen
	 * Abstand zu UTC ("UTC+2"), heisst die Zeitzone in PHP "+02:00", das lehnt Google ab. Bei vollen
	 * Stunden gibt es dafuer die Namen Etc/GMT, mit umgekehrtem Vorzeichen: UTC+2 ist Etc/GMT-2. Bei
	 * halben Stunden gibt es keinen Namen, dann steht der Abstand in dateTime und timeZone entfaellt.
	 *
	 * @param string       $local Ortszeit, Y-m-d\TH:i:s.
	 * @param DateTimeZone $tz    Zeitzone der Website.
	 * @return array dateTime und, wenn es einen gueltigen Namen gibt, timeZone.
	 */
	public static function time_field( $local, $tz ) {
		$name = $tz->getName();

		if ( ! preg_match( '/^([+-])(\d{1,2}):?(\d{2})$/', $name, $m ) ) {
			return array(
				'dateTime' => (string) $local,
				'timeZone' => $name,
			);
		}

		$hours   = (int) $m[2];
		$minutes = (int) $m[3];

		if ( 0 === $minutes && 0 === $hours ) {
			return array(
				'dateTime' => (string) $local,
				'timeZone' => 'UTC',
			);
		}

		// Etc/GMT gibt es von Etc/GMT-14 (UTC+14) bis Etc/GMT+12 (UTC-12).
		if ( 0 === $minutes && $hours <= ( '+' === $m[1] ? 14 : 12 ) ) {
			return array(
				'dateTime' => (string) $local,
				'timeZone' => 'Etc/GMT' . ( '+' === $m[1] ? '-' : '+' ) . $hours,
			);
		}

		return array(
			'dateTime' => (string) $local . sprintf( '%s%02d:%02d', $m[1], $hours, $minutes ),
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
			// Die interne Notiz eines eigenen Eintrags bleibt weg: Die Person ist im Kalendereintrag Gast und liest mit.
			if ( ! FFBooking_Manual_Admin::is_note( $label ) ) {
				$lines[] = $label . ': ' . $value;
			}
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
				'start'        => self::time_field( $span[1]->setTimezone( $tz )->format( 'Y-m-d\TH:i:s' ), $tz ),
				'end'          => self::time_field( $span[2]->setTimezone( $tz )->format( 'Y-m-d\TH:i:s' ), $tz ),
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

		$calendar_id = self::target_calendar_id();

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
	 * @return array|WP_Error id, meet_url, calendar_id, before_id, after_id. Fehler, wenn der Termin nicht im Kalender steht.
	 */
	public static function move_event( $booking, $event, $old, $old_event ) {
		if ( ! self::is_connected() ) {
			return new WP_Error( 'ffbooking_not_connected', __( 'Google Calendar is not connected.', 'fines-finest-booking' ) );
		}

		// Die alten Eintraege stehen in dem Kalender, der beim Buchen Zielkalender war. Ist inzwischen ein
		// anderer eingestellt, zieht der Termin um: neuer Eintrag im neuen Kalender, der alte wird geloescht.
		$calendar_id  = self::target_calendar_id();
		$old_calendar = self::calendar_of( $old );
		$tz           = ffbooking_timezone();
		$old_id       = isset( $old['google_event_id'] ) ? (string) $old['google_event_id'] : '';
		$same_place   = is_array( $old_event ) && $old_event['location'] === $event['location'];
		$result       = null;

		if ( '' !== $old_id && $same_place && $old_calendar === $calendar_id ) {
			$patch = array(
				'summary'     => self::build_summary( $booking, $event ),
				'description' => self::build_description( $booking ),
				'start'       => self::time_field( $booking['start_local'], $tz ),
				'end'         => self::time_field( $booking['end_local'], $tz ),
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
					'id'          => $old_id,
					'meet_url'    => '' !== $meet ? $meet : ( isset( $old['meet_url'] ) ? (string) $old['meet_url'] : '' ),
					'calendar_id' => $calendar_id,
				);
			}
		}

		if ( null === $result ) {
			$created = self::create_event( $booking, $event );
			if ( is_wp_error( $created ) ) {
				return $created;
			}
			if ( '' !== $old_id ) {
				self::delete_or_queue( $old_id, $old_calendar, $old );
			}
			$result = $created;
		}

		foreach ( array( 'google_before_id', 'google_after_id' ) as $column ) {
			if ( ! empty( $old[ $column ] ) ) {
				self::delete_or_queue( (string) $old[ $column ], $old_calendar, $old );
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
	 * @param string $event_id    Google-Event-ID.
	 * @param string $calendar_id Kalender des Eintrags, leer fuer den Zielkalender aus den Einstellungen.
	 * @return bool True auch, wenn Google den Eintrag nicht mehr kennt (404, 410): Dann ist er schon weg.
	 */
	public static function delete_event( $event_id, $calendar_id = '' ) {
		if ( ! self::is_connected() || ! $event_id ) {
			return false;
		}

		$calendar_id = '' !== (string) $calendar_id ? (string) $calendar_id : self::target_calendar_id();
		$result      = self::request( 'DELETE', '/calendars/' . rawurlencode( $calendar_id ) . '/events/' . rawurlencode( $event_id ), null, array( 'sendUpdates' => 'none' ) );

		if ( is_wp_error( $result ) ) {
			if ( in_array( self::error_status( $result ), array( 404, 410 ), true ) ) {
				return true;
			}
			self::log( 'events.delete: ' . $result->get_error_message() );
			return false;
		}

		return true;
	}

	/*
	 * ------------------------------------------------------------------
	 * Warteliste: Eintraege, die Google noch loeschen muss
	 * ------------------------------------------------------------------
	 */

	/**
	 * Option mit den Kalendereintraegen, deren Loeschen bei Google gescheitert ist.
	 */
	const PENDING_OPTION = 'ffbooking_google_pending_deletes';

	/**
	 * Transient: Das Loeschen wird hoechstens einmal je Stunde wiederholt.
	 */
	const RETRY_TRANSIENT = 'ffbooking_google_retry_deletes';

	/**
	 * Hoechstens so viele Eintraege je Lauf, so viele Versuche je Eintrag und so lange auf der Liste.
	 */
	const DELETE_BATCH     = 10;
	const DELETE_MAX_TRIES = 10;
	const DELETE_MAX_AGE   = 7 * DAY_IN_SECONDS;

	/**
	 * Loescht einen Eintrag. Scheitert das (Serverfehler, Zeitueberschreitung, Token), kommt er auf die
	 * Warteliste und der Cron versucht es stuendlich wieder. Sonst bliebe er im Kalender und sperrte die Zeit.
	 *
	 * @param string     $event_id    Google-Event-ID.
	 * @param string     $calendar_id Kalender des Eintrags, leer fuer den Zielkalender.
	 * @param array|null $booking     Buchung, fuer Nummer und Zeit im Hinweis.
	 * @return bool Ob der Eintrag jetzt weg ist.
	 */
	public static function delete_or_queue( $event_id, $calendar_id = '', $booking = null ) {
		$event_id = (string) $event_id;
		// Ohne Verbindung gibt es nichts zu wiederholen: Das Plugin hat keinen Zugriff mehr auf den Kalender.
		if ( '' === $event_id || ! self::is_connected() ) {
			return false;
		}

		$calendar_id = '' !== (string) $calendar_id ? (string) $calendar_id : self::target_calendar_id();
		if ( self::delete_event( $event_id, $calendar_id ) ) {
			return true;
		}

		self::queue_delete( $event_id, $calendar_id, $booking );

		return false;
	}

	/**
	 * Setzt einen Eintrag auf die Warteliste zum Loeschen.
	 *
	 * @param string     $event_id    Google-Event-ID.
	 * @param string     $calendar_id Kalender des Eintrags.
	 * @param array|null $booking     Buchung, fuer Nummer und Zeit im Hinweis.
	 * @param bool       $adopt       Unklar, ob der Eintrag beim Anlegen entstanden ist: vor dem Loeschen nachsehen
	 *                                und ihn der Buchung zurueckgeben, wenn sie noch dazu passt.
	 */
	public static function queue_delete( $event_id, $calendar_id, $booking = null, $adopt = false ) {
		$event_id = (string) $event_id;
		if ( '' === $event_id ) {
			return;
		}
		$calendar_id = '' !== (string) $calendar_id ? (string) $calendar_id : self::target_calendar_id();

		$key  = md5( $calendar_id . '|' . $event_id );
		$item = array(
			'event'    => $event_id,
			'calendar' => $calendar_id,
			'time'     => ffbooking_now_utc()->getTimestamp(),
			'tries'    => 0,
			'booking'  => is_array( $booking ) && isset( $booking['id'] ) ? (int) $booking['id'] : 0,
			'start'    => is_array( $booking ) && isset( $booking['start_utc'] ) ? (string) $booking['start_utc'] : '',
		);
		if ( $adopt ) {
			$item['adopt'] = true;
		}

		self::with_list_lock(
			static function () use ( $key, $item ) {
				$pending = self::fresh_list( self::PENDING_OPTION );
				if ( ! isset( $pending[ $key ] ) ) {
					$pending[ $key ] = $item;
					update_option( self::PENDING_OPTION, $pending, false );
				}
			}
		);
	}

	/**
	 * Fuehrt das Lesen, Aendern und Schreiben einer Warteliste unter einer kurzen Datenbanksperre aus.
	 *
	 * Der Cron und eine Absage schreiben sonst gleichzeitig, und wer zuletzt speichert, verwirft den Eintrag
	 * des anderen. Die Sperre gilt fuer die Wartelisten von Google und Brevo. Kommt sie nach drei Sekunden
	 * nicht oder kennt die Datenbank keine Sperren, laeuft der Aufruf trotzdem. Netzanfragen gehoeren nicht
	 * hinein, und der Aufruf darf nicht unter der Buchungssperre stehen: Aeltere MySQL-Fassungen halten je
	 * Verbindung nur eine benannte Sperre.
	 *
	 * @param callable $callback Liest die Liste frisch (fresh_list()), aendert und speichert sie.
	 * @return mixed Rueckgabe von $callback.
	 */
	public static function with_list_lock( $callback ) {
		global $wpdb;

		$name = '';
		if ( is_object( $wpdb ) ) {
			$name     = 'ffbooking_lists_' . md5( $wpdb->dbname . '|' . $wpdb->prefix );
			$suppress = method_exists( $wpdb, 'suppress_errors' ) ? $wpdb->suppress_errors() : null;
			$got      = $wpdb->get_var( $wpdb->prepare( 'SELECT GET_LOCK(%s, %d)', $name, 3 ) ); // phpcs:ignore WordPress.DB
			if ( null !== $suppress ) {
				$wpdb->suppress_errors( $suppress );
			}
			if ( 1 !== (int) $got ) {
				$name = '';
			}
		}

		try {
			return call_user_func( $callback );
		} finally {
			if ( '' !== $name ) {
				$wpdb->get_var( $wpdb->prepare( 'SELECT RELEASE_LOCK(%s)', $name ) ); // phpcs:ignore WordPress.DB
			}
		}
	}

	/**
	 * Liest eine Warteliste aus der Datenbank, nicht aus dem Zwischenspeicher dieses Aufrufs.
	 *
	 * @param string $option Optionsname.
	 * @return array
	 */
	public static function fresh_list( $option ) {
		FFBooking_Install::forget_option_cache( array( $option ) );
		$list = get_option( $option, array() );

		return is_array( $list ) ? $list : array();
	}

	/**
	 * Warteliste der Eintraege, die Google noch loeschen muss.
	 *
	 * @return array Schluessel => [ event, calendar, time, tries, booking, start, adopt ].
	 */
	public static function pending_deletes() {
		$pending = get_option( self::PENDING_OPTION, array() );

		return is_array( $pending ) ? $pending : array();
	}

	/**
	 * Arbeitet die Warteliste ab: hoechstens einmal je Stunde, hoechstens zehn Eintraege je Lauf.
	 *
	 * Nach zehn Versuchen oder sieben Tagen gibt das Plugin einen Eintrag auf, schreibt das ins Log
	 * und meldet es der technischen Adresse. Laeuft im Erinnerungs-Cron. Die Anfragen an Google laufen
	 * ohne Sperre, erst das Zurueckschreiben liest die Liste frisch und steht unter der Sperre.
	 *
	 * @param bool $force Stundensperre uebergehen (Tests).
	 */
	public static function retry_deletes( $force = false ) {
		$pending = self::pending_deletes();
		if ( ! $pending ) {
			return;
		}
		if ( ! $force && get_transient( self::RETRY_TRANSIENT ) ) {
			return;
		}
		set_transient( self::RETRY_TRANSIENT, time(), HOUR_IN_SECONDS - MINUTE_IN_SECONDS );

		$now       = ffbooking_now_utc()->getTimestamp();
		$connected = self::is_connected();
		$started   = time();
		$done      = array(); // Schluessel der erledigten oder aufgegebenen Eintraege.
		$kept      = array(); // Schluessel => Eintrag mit neuem Zaehler.
		$given_up  = array();

		foreach ( $pending as $key => $item ) {
			// Antwortet Google langsam, wartet jede Anfrage bis zu 20 Sekunden. Nach 15 Sekunden ist fuer
			// diesen Lauf Schluss, der Rest kommt beim naechsten dran.
			if ( count( $done ) + count( $kept ) >= self::DELETE_BATCH || time() - $started >= 15 ) {
				break;
			}

			if ( ! is_array( $item ) || ! isset( $item['event'] ) || '' === (string) $item['event'] ) {
				$done[] = $key;
				continue;
			}

			if ( $connected && self::settle_pending( $item ) ) {
				$done[] = $key;
				continue;
			}

			$item['tries'] = ( isset( $item['tries'] ) ? (int) $item['tries'] : 0 ) + ( $connected ? 1 : 0 );
			$age           = $now - ( isset( $item['time'] ) ? (int) $item['time'] : $now );

			if ( $item['tries'] >= self::DELETE_MAX_TRIES || $age >= self::DELETE_MAX_AGE ) {
				$given_up[] = $item;
				$done[]     = $key;
				continue;
			}

			$kept[ $key ] = $item;
		}

		// Die Anfragen an Google haben gedauert. Was in der Zeit auf die Liste kam (eine Absage, ein Verschieben),
		// steht nur in der Datenbank. Darum die Liste frisch lesen und nur die bearbeiteten Eintraege aendern.
		self::with_list_lock(
			static function () use ( $done, $kept ) {
				$fresh = self::fresh_list( self::PENDING_OPTION );
				foreach ( $done as $key ) {
					unset( $fresh[ $key ] );
				}
				foreach ( $kept as $key => $item ) {
					// Ans Ende der Liste: Beim naechsten Lauf kommen zuerst die, die noch nicht dran waren.
					// Steht der Eintrag nicht mehr auf der Liste (Verbindung getrennt), bleibt er weg.
					if ( isset( $fresh[ $key ] ) ) {
						unset( $fresh[ $key ] );
						$fresh[ $key ] = $item;
					}
				}

				if ( $fresh ) {
					update_option( self::PENDING_OPTION, $fresh, false );
				} else {
					delete_option( self::PENDING_OPTION );
				}
			}
		);

		if ( $given_up ) {
			self::give_up_deletes( $given_up );
		}
	}

	/**
	 * Erledigt einen Eintrag der Warteliste bei Google.
	 *
	 * Normalfall: loeschen. Bei einem Eintrag, dessen Anlegen unklar ausging (adopt), erst nachsehen. Gibt es
	 * ihn nicht, ist nichts zu tun. Gibt es ihn und ist die Buchung noch bestaetigt, zur selben Zeit und ohne
	 * Kalendereintrag, bekommt sie ihn samt Meet-Link. In jedem anderen Fall (abgesagt, verschoben, anderer
	 * Eintrag) wird er geloescht.
	 *
	 * @param array $item Eintrag der Warteliste.
	 * @return bool Ob der Eintrag erledigt ist.
	 */
	protected static function settle_pending( $item ) {
		$event_id = (string) $item['event'];
		$calendar = isset( $item['calendar'] ) && '' !== (string) $item['calendar'] ? (string) $item['calendar'] : self::target_calendar_id();

		if ( empty( $item['adopt'] ) ) {
			return self::delete_event( $event_id, $calendar );
		}

		$found = self::request( 'GET', '/calendars/' . rawurlencode( $calendar ) . '/events/' . rawurlencode( $event_id ) );
		if ( is_wp_error( $found ) ) {
			// 404: Google hat den Eintrag nie angelegt. Alles andere: beim naechsten Lauf noch einmal nachsehen.
			return in_array( self::error_status( $found ), array( 404, 410 ), true );
		}
		if ( isset( $found['status'] ) && 'cancelled' === $found['status'] ) {
			return true;
		}

		$booking = ! empty( $item['booking'] ) ? FFBooking_Bookings::get( (int) $item['booking'] ) : null;
		if (
			is_array( $booking )
			&& 'confirmed' === $booking['status']
			&& empty( $booking['google_event_id'] )
			&& isset( $item['start'] ) && (string) $booking['start_utc'] === (string) $item['start']
		) {
			FFBooking_Bookings::set_google(
				(int) $booking['id'],
				$event_id,
				self::meet_from_result( $found ),
				isset( $booking['google_before_id'] ) ? (string) $booking['google_before_id'] : '',
				isset( $booking['google_after_id'] ) ? (string) $booking['google_after_id'] : '',
				$calendar
			);
			FFBooking_History::record( (int) $booking['id'], FFBooking_History::GOOGLE_LINKED );
			self::log(
				sprintf(
					/* translators: %d: booking ID */
					__( 'Booking #%d: Google created the calendar entry after all. It is linked to the booking again.', 'fines-finest-booking' ),
					(int) $booking['id']
				)
			);

			return true;
		}

		return self::delete_event( $event_id, $calendar );
	}

	/**
	 * Eintraege liessen sich nach allen Versuchen nicht loeschen: je Eintrag eine Zeile im Log, je Lauf ein
	 * Hinweis an die technische Adresse mit allen Buchungsnummern.
	 *
	 * @param array $items Eintraege der Warteliste.
	 */
	protected static function give_up_deletes( $items ) {
		$numbers = array();
		foreach ( $items as $item ) {
			$nr        = isset( $item['booking'] ) ? (int) $item['booking'] : 0;
			$numbers[] = $nr;

			self::log(
				sprintf(
					/* translators: 1: booking ID, 2: calendar ID */
					__( 'Booking #%1$d: the calendar entry in "%2$s" could not be deleted at Google. The plugin has stopped trying. Please check Google Calendar and delete the entry by hand.', 'fines-finest-booking' ),
					$nr,
					isset( $item['calendar'] ) ? (string) $item['calendar'] : ''
				)
			);
		}

		$numbers = array_values( array_unique( $numbers ) );

		if ( count( $numbers ) > 1 ) {
			// Die Buchungsnummern stehen im Betreff: notify_tech() drosselt je Betreff auf eine Mail am Tag.
			$list = '#' . implode( ', #', $numbers );
			FFBooking_Mailer::notify_tech(
				sprintf(
					/* translators: %s: booking numbers, e.g. "#12, #15" */
					__( 'Calendar entries could not be deleted (bookings %s)', 'fines-finest-booking' ),
					$list
				),
				sprintf(
					/* translators: %s: booking numbers, e.g. "#12, #15" */
					__( 'The booking plugin tried several times to delete Google Calendar entries for these bookings and has stopped trying: %s.', 'fines-finest-booking' ),
					$list
				) . "\n\n" . __( 'The entries may still be in your calendar and block those times for new bookings. Please check Google Calendar and delete the entries by hand.', 'fines-finest-booking' )
			);

			return;
		}

		$item = $items[0];
		$nr   = $numbers[0];
		$when = ! empty( $item['start'] ) ? FFBooking_Mailer::format_datetime( (string) $item['start'] ) : '';

		// Die Buchungsnummer steht im Betreff: notify_tech() drosselt je Betreff auf eine Mail am Tag.
		FFBooking_Mailer::notify_tech(
			sprintf(
				/* translators: %d: booking ID */
				__( 'Calendar entry could not be deleted (booking #%d)', 'fines-finest-booking' ),
				$nr
			),
			( '' !== $when
				? sprintf(
					/* translators: 1: booking ID, 2: date and time of the appointment */
					__( 'The booking plugin tried several times to delete a Google Calendar entry for booking #%1$d (%2$s) and has stopped trying.', 'fines-finest-booking' ),
					$nr,
					$when
				)
				: sprintf(
					/* translators: %d: booking ID */
					__( 'The booking plugin tried several times to delete a Google Calendar entry for booking #%d and has stopped trying.', 'fines-finest-booking' ),
					$nr
				)
			) . "\n\n" . __( 'The entry may still be in your calendar and block that time for new bookings. Please check Google Calendar and delete the entry by hand. You get this email at most once a day.', 'fines-finest-booking' )
		);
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
