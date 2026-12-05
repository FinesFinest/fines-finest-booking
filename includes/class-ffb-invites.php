<?php
/**
 * Einrichtung per Link: Datensaetze der Einladungslinks.
 *
 * Die Webdesignerin schickt ihrer Kundin je Aufgabe einen Link (1 Google, 2 Brevo,
 * 3 ganztaegige Eintraege). Die Kundin erledigt die Aufgabe auf einer schlichten Seite
 * der Website ohne Anmeldung. Gespeichert wird nur der HMAC des Links mit dem eigenen
 * Geheimnis des Plugins, nie der Link selbst. Jede Art hat hoechstens einen aktiven Link.
 *
 * Alles liegt in der Option ffbooking_invites (autoload aus):
 * client (name, email), notes (Art => Ergaenzung zur Anleitung), mode (Art => self oder link),
 * links (Art => Datensatz).
 *
 * @package FinesFinestBooking
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Anlegen, finden, pruefen, verbrauchen, widerrufen, sperren und aufraeumen.
 */
class FFBooking_Invites {

	const OPTION = 'ffbooking_invites';

	/**
	 * Name des Sitzungs-Cookies auf der Einladungsseite.
	 */
	const COOKIE = 'ffbooking_setup';

	/**
	 * Fehlversuche je IP in einer Stunde, ab denen die Seite eine Stunde sperrt.
	 */
	const IP_LIMIT = 10;

	/**
	 * Abgelehnte Brevo-Schluessel, ab denen der Link gesperrt wird.
	 */
	const BREVO_LIMIT = 5;

	/**
	 * So lange zeigt die Seite nach dem Erledigen noch die Fertig-Meldung.
	 */
	const DONE_VIEW = 1800;

	/**
	 * Gueltigkeit eines Formular-Tokens auf der Einladungsseite.
	 */
	const TOKEN_TTL = 7200;

	/**
	 * Gueltigkeit des OAuth-State fuer Google.
	 */
	const STATE_TTL = 900;

	/**
	 * Laenger als so lange nach dem Ablauf bleibt kein Datensatz stehen.
	 */
	const KEEP_STATUS = 2592000;

	/**
	 * Arten in der Reihenfolge der Links.
	 *
	 * @return array
	 */
	public static function kinds() {
		return array( 'google', 'brevo', 'allday' );
	}

	/**
	 * Gueltigkeit ab Werk in Tagen.
	 *
	 * @param string $kind Art.
	 * @return int
	 */
	public static function default_days( $kind ) {
		return 'allday' === $kind ? 14 : 7;
	}

	/**
	 * Waehlbare Gueltigkeit in Tagen. 1 heisst 24 Stunden.
	 *
	 * @param string $kind Art.
	 * @return array
	 */
	public static function allowed_days( $kind ) {
		return 'allday' === $kind ? array( 1, 3, 7, 14 ) : array( 1, 3, 7 );
	}

	/**
	 * Leerer Datensatz eines Links.
	 *
	 * @return array
	 */
	protected static function blank_record() {
		return array(
			'hash'                => '',
			'created'             => 0,
			'created_by'          => 0,
			'expires'             => 0,
			'opened'              => 0,
			'done'                => 0,
			'done_hash'           => '',
			'done_view'           => 0,
			'fails'               => 0,
			'locked'              => 0,
			'revoked'             => 0,
			'mailed'              => 0,
			'oauth_state'         => '',
			'oauth_state_expires' => 0,
			'result'              => array(),
			'flash'               => array(),
		);
	}

	/**
	 * Alle Daten, ergaenzt um fehlende Teile.
	 *
	 * @return array
	 */
	public static function data() {
		$data = get_option( self::OPTION, array() );
		$data = is_array( $data ) ? $data : array();

		$client = isset( $data['client'] ) && is_array( $data['client'] ) ? $data['client'] : array();
		$data['client'] = array(
			'name'  => isset( $client['name'] ) ? (string) $client['name'] : '',
			'email' => isset( $client['email'] ) ? (string) $client['email'] : '',
		);

		$notes         = isset( $data['notes'] ) && is_array( $data['notes'] ) ? $data['notes'] : array();
		$data['notes'] = array();
		foreach ( self::kinds() as $kind ) {
			$data['notes'][ $kind ] = isset( $notes[ $kind ] ) ? (string) $notes[ $kind ] : '';
		}

		$mode  = isset( $data['mode'] ) && is_array( $data['mode'] ) ? $data['mode'] : array();
		$links = isset( $data['links'] ) && is_array( $data['links'] ) ? $data['links'] : array();
		$data['mode']  = array();
		$data['links'] = array();
		foreach ( self::kinds() as $kind ) {
			$data['mode'][ $kind ] = isset( $mode[ $kind ] ) && 'link' === $mode[ $kind ] ? 'link' : 'self';
			if ( isset( $links[ $kind ] ) && is_array( $links[ $kind ] ) ) {
				$data['links'][ $kind ] = array_merge( self::blank_record(), $links[ $kind ] );
			}
		}

		return $data;
	}

	/**
	 * Speichert alle Daten.
	 *
	 * @param array $data Daten.
	 */
	public static function save_data( $data ) {
		update_option( self::OPTION, $data, false );
	}

	/**
	 * Datensatz einer Art oder null.
	 *
	 * @param string $kind Art.
	 * @return array|null
	 */
	public static function record( $kind ) {
		$data = self::data();

		return isset( $data['links'][ $kind ] ) ? $data['links'][ $kind ] : null;
	}

	/**
	 * Aendert den Datensatz einer Art.
	 *
	 * @param string $kind    Art.
	 * @param array  $changes Neue Werte.
	 */
	protected static function update_record( $kind, $changes ) {
		$data = self::data();
		if ( ! isset( $data['links'][ $kind ] ) ) {
			return;
		}
		$data['links'][ $kind ] = array_merge( $data['links'][ $kind ], $changes );
		self::save_data( $data );
	}

	/**
	 * Hash eines Links: HMAC mit dem eigenen Geheimnis des Plugins, nicht wp_salt().
	 *
	 * @param string $key Schluessel aus dem Link.
	 * @return string
	 */
	public static function hash_key( $key ) {
		return hash_hmac( 'sha256', 'ffbinvite|' . (string) $key, FFBooking_Rest::plugin_secret() );
	}

	/**
	 * Sieht der Wert wie ein Schluessel aus? 32 Byte als Hex.
	 *
	 * @param mixed $key Wert.
	 * @return bool
	 */
	public static function is_key_format( $key ) {
		return is_string( $key ) && 1 === preg_match( '/^[a-f0-9]{64}$/', $key );
	}

	/**
	 * Legt einen neuen Link an. Ein alter Link derselben Art wird dabei ungueltig.
	 *
	 * @param string   $kind    Art.
	 * @param int      $days    Gueltigkeit in Tagen.
	 * @param int      $user_id Wer den Link erstellt.
	 * @param int|null $now     Zeitpunkt, fuer Tests.
	 * @return string Schluessel. Nur dieser Aufruf kennt ihn.
	 */
	public static function create( $kind, $days, $user_id, $now = null ) {
		$now  = null === $now ? time() : (int) $now;
		$days = (int) $days;
		if ( ! in_array( $days, self::allowed_days( $kind ), true ) ) {
			$days = self::default_days( $kind );
		}

		$key = bin2hex( random_bytes( 32 ) );

		$data                   = self::data();
		$data['links'][ $kind ] = array_merge(
			self::blank_record(),
			array(
				'hash'       => self::hash_key( $key ),
				'created'    => $now,
				'created_by' => (int) $user_id,
				'expires'    => $now + $days * DAY_IN_SECONDS,
			)
		);
		self::save_data( $data );

		return $key;
	}

	/**
	 * Sucht den Link zu einem Schluessel.
	 *
	 * @param string   $key Schluessel aus Link oder Cookie.
	 * @param int|null $now Zeitpunkt, fuer Tests.
	 * @return array|null kind und view (active oder done) oder null.
	 */
	public static function find( $key, $now = null ) {
		if ( ! self::is_key_format( $key ) ) {
			return null;
		}
		$now  = null === $now ? time() : (int) $now;
		$hash = self::hash_key( $key );
		$data = self::data();

		foreach ( $data['links'] as $kind => $rec ) {
			if ( '' !== $rec['hash'] && hash_equals( $rec['hash'], $hash ) ) {
				return array(
					'kind' => $kind,
					'view' => 'active',
					'hash' => $hash,
				);
			}
			// Kurz nach dem Erledigen zeigt die Seite noch die Fertig-Meldung, aber kein Formular mehr.
			if ( '' !== $rec['done_hash'] && $rec['done_view'] > $now && hash_equals( $rec['done_hash'], $hash ) ) {
				return array(
					'kind' => $kind,
					'view' => 'done',
					'hash' => $hash,
				);
			}
		}

		return null;
	}

	/**
	 * Ist die Aufgabe schon erledigt, unabhaengig vom Link (etwa im Backend)?
	 *
	 * @param string $kind Art.
	 * @return bool
	 */
	public static function task_done( $kind ) {
		if ( 'google' === $kind ) {
			return FFBooking_Google::is_connected();
		}
		if ( 'brevo' === $kind ) {
			return FFBooking_Secrets::has( 'brevo_api_key' );
		}

		return false;
	}

	/**
	 * Zustand eines Links.
	 *
	 * @param array|null $rec       Datensatz.
	 * @param int        $now       Zeitpunkt.
	 * @param bool       $task_done Aufgabe ist anderweitig erledigt.
	 * @return string none, sent, opened, done, expired, locked, revoked oder obsolete.
	 */
	public static function status( $rec, $now, $task_done = false ) {
		if ( ! is_array( $rec ) || empty( $rec['created'] ) ) {
			return 'none';
		}
		if ( ! empty( $rec['done'] ) ) {
			return 'done';
		}
		if ( ! empty( $rec['revoked'] ) ) {
			return 'revoked';
		}
		if ( ! empty( $rec['locked'] ) ) {
			return 'locked';
		}
		if ( (int) $rec['expires'] <= (int) $now ) {
			return 'expired';
		}
		if ( $task_done ) {
			return 'obsolete';
		}
		if ( '' === (string) $rec['hash'] ) {
			return 'revoked';
		}

		return ! empty( $rec['opened'] ) ? 'opened' : 'sent';
	}

	/**
	 * Kann der Link noch benutzt werden?
	 *
	 * @param string $status Zustand aus status().
	 * @return bool
	 */
	public static function usable( $status ) {
		return in_array( $status, array( 'sent', 'opened' ), true );
	}

	/**
	 * Zustand eines Links jetzt.
	 *
	 * @param string $kind Art.
	 * @return string
	 */
	public static function current_status( $kind ) {
		return self::status( self::record( $kind ), time(), self::task_done( $kind ) );
	}

	/**
	 * Merkt das erste Oeffnen.
	 *
	 * @param string $kind Art.
	 */
	public static function mark_opened( $kind ) {
		$rec = self::record( $kind );
		if ( $rec && empty( $rec['opened'] ) ) {
			self::update_record( $kind, array( 'opened' => time() ) );
		}
	}

	/**
	 * Merkt, dass der Link per Mail verschickt wurde.
	 *
	 * @param string $kind Art.
	 * @param string $to   Empfaenger.
	 */
	public static function mark_mailed( $kind, $to ) {
		self::update_record(
			$kind,
			array(
				'mailed'    => time(),
				'mailed_to' => (string) $to,
			)
		);
	}

	/**
	 * Verbraucht einen Link nach erledigter Aufgabe. Der Hash verschwindet, kurz bleibt die Fertig-Ansicht.
	 *
	 * @param string   $kind   Art.
	 * @param array    $result Angaben fuer den Status, etwa account oder key_end.
	 * @param int|null $now    Zeitpunkt, fuer Tests.
	 */
	public static function complete( $kind, $result = array(), $now = null ) {
		$now = null === $now ? time() : (int) $now;
		$rec = self::record( $kind );
		if ( ! $rec ) {
			return;
		}
		self::update_record(
			$kind,
			array(
				'done'                => $now,
				'done_hash'           => $rec['hash'],
				'done_view'           => $now + self::DONE_VIEW,
				'hash'                => '',
				'oauth_state'         => '',
				'oauth_state_expires' => 0,
				'result'              => is_array( $result ) ? $result : array(),
			)
		);
	}

	/**
	 * Widerruft einen Link. Gespeicherte Daten bleiben.
	 *
	 * @param string $kind Art.
	 */
	public static function revoke( $kind ) {
		$rec = self::record( $kind );
		if ( ! $rec || ! empty( $rec['done'] ) ) {
			return;
		}
		self::update_record(
			$kind,
			array(
				'hash'                => '',
				'revoked'             => time(),
				'oauth_state'         => '',
				'oauth_state_expires' => 0,
			)
		);
	}

	/**
	 * Haelt eine Meldung fuer die naechste Anzeige der Seite fest.
	 *
	 * @param string $kind Art.
	 * @param string $type ok, error oder info.
	 * @param string $text Text.
	 */
	public static function flash( $kind, $type, $text ) {
		self::update_record(
			$kind,
			array(
				'flash' => array(
					'type' => $type,
					'text' => $text,
				),
			)
		);
	}

	/**
	 * Holt die Meldung und loescht sie.
	 *
	 * @param string $kind Art.
	 * @return array Leer oder type und text.
	 */
	public static function take_flash( $kind ) {
		$rec = self::record( $kind );
		if ( ! $rec || empty( $rec['flash'] ) ) {
			return array();
		}
		self::update_record( $kind, array( 'flash' => array() ) );

		return $rec['flash'];
	}

	/**
	 * Formular-Token: HMAC aus Link-Hash und Zeitpunkt. Ersetzt das Nonce, das Besucher*innen ohne
	 * Anmeldung nicht schuetzen wuerde.
	 *
	 * @param string $hash   Hash des Links.
	 * @param int    $issued Zeitpunkt.
	 * @return string
	 */
	public static function form_token( $hash, $issued ) {
		return hash_hmac( 'sha256', 'ffbsetup|' . $hash . '|' . (int) $issued, FFBooking_Rest::plugin_secret() );
	}

	/**
	 * Prueft ein Formular-Token.
	 *
	 * @param string   $hash   Hash des Links aus dem Cookie.
	 * @param mixed    $issued Zeitpunkt aus dem Formular.
	 * @param mixed    $token  Token aus dem Formular.
	 * @param int|null $now    Zeitpunkt, fuer Tests.
	 * @return bool
	 */
	public static function check_token( $hash, $issued, $token, $now = null ) {
		$now    = null === $now ? time() : (int) $now;
		$issued = (int) $issued;
		if ( '' === (string) $hash || ! $issued || ! is_string( $token ) || '' === $token ) {
			return false;
		}
		if ( $issued > $now + 60 || $now - $issued > self::TOKEN_TTL ) {
			return false;
		}

		return hash_equals( self::form_token( $hash, $issued ), $token );
	}

	/**
	 * OAuth-State des Google-Links. Ein noch gueltiger wird weiterverwendet.
	 *
	 * @param int|null $now Zeitpunkt, fuer Tests.
	 * @return string
	 */
	public static function oauth_state( $now = null ) {
		$now = null === $now ? time() : (int) $now;
		$rec = self::record( 'google' );
		if ( ! $rec ) {
			return '';
		}
		if ( '' !== $rec['oauth_state'] && $rec['oauth_state_expires'] > $now + 60 ) {
			return $rec['oauth_state'];
		}
		$state = bin2hex( random_bytes( 16 ) );
		self::update_record(
			'google',
			array(
				'oauth_state'         => $state,
				'oauth_state_expires' => $now + self::STATE_TTL,
			)
		);

		return $state;
	}

	/**
	 * Prueft den State der Google-Rueckkehr. Gueltig genau einmal.
	 *
	 * @param mixed    $state Wert aus der Adresse.
	 * @param int|null $now   Zeitpunkt, fuer Tests.
	 * @return bool
	 */
	public static function check_oauth_state( $state, $now = null ) {
		$now = null === $now ? time() : (int) $now;
		$rec = self::record( 'google' );
		if ( ! $rec || ! is_string( $state ) || '' === $state || '' === $rec['oauth_state'] || $rec['oauth_state_expires'] < $now ) {
			return false;
		}
		$ok = hash_equals( $rec['oauth_state'], $state );
		if ( $ok ) {
			self::update_record(
				'google',
				array(
					'oauth_state'         => '',
					'oauth_state_expires' => 0,
				)
			);
		}

		return $ok;
	}

	/**
	 * Schluessel des Zaehlers fuer Fehlversuche dieser IP (HMAC, wie beim Buchungs-Rate-Limit).
	 *
	 * @param string|null $ip IP-Adresse, ohne Angabe die der Anfrage.
	 * @return string
	 */
	public static function ip_key( $ip = null ) {
		if ( null === $ip ) {
			// Wie beim Buchen: Hinter einem Proxy oder CDN reicht die Website die echte Adresse ueber den Filter
			// ffbooking_client_ip durch. Sonst teilten sich alle Besucher*innen einen Zaehler.
			$ip = FFBooking_Rest::client_ip();
		}

		return 'ffbooking_rl_invite_' . substr( hash_hmac( 'sha256', (string) $ip, FFBooking_Rest::plugin_secret() ), 0, 32 );
	}

	/**
	 * Ist diese IP nach zu vielen Fehlversuchen gesperrt?
	 *
	 * @param string|null $ip IP-Adresse.
	 * @return bool
	 */
	public static function ip_locked( $ip = null ) {
		return (int) get_transient( self::ip_key( $ip ) ) >= self::IP_LIMIT;
	}

	/**
	 * Zaehlt einen Fehlversuch (falscher oder abgelaufener Schluessel).
	 *
	 * @param string|null $ip IP-Adresse.
	 * @return int Neuer Stand.
	 */
	public static function count_ip_failure( $ip = null ) {
		$key   = self::ip_key( $ip );
		$count = (int) get_transient( $key ) + 1;
		set_transient( $key, $count, HOUR_IN_SECONDS );

		return $count;
	}

	/**
	 * Zaehlt einen abgelehnten Brevo-Schluessel. Ab dem fuenften ist der Link gesperrt.
	 * Der Hash bleibt, damit die Seite beim naechsten Aufruf "gesperrt" zeigt und nicht "abgelaufen".
	 * Benutzen laesst sich der Link nicht mehr, status() liefert locked.
	 *
	 * @return bool Ob der Link jetzt gesperrt ist.
	 */
	public static function count_brevo_failure() {
		$rec = self::record( 'brevo' );
		if ( ! $rec ) {
			return false;
		}
		$fails   = (int) $rec['fails'] + 1;
		$changes = array( 'fails' => $fails );
		if ( $fails >= self::BREVO_LIMIT ) {
			$changes['locked'] = time();
		}
		self::update_record( 'brevo', $changes );

		return $fails >= self::BREVO_LIMIT;
	}

	/**
	 * Was die Einladungsseite schreiben darf, je Art. Sonst nichts: kein Benutzerkonto, keine Rolle,
	 * keine weitere Einstellung. Die Google-Token schreibt FFBooking_Google selbst nach der Rueckkehr.
	 *
	 * @return array Art => Liste der Einstellungen.
	 */
	public static function allowed_writes() {
		return array(
			'google' => array( 'google_client_id', 'google_client_secret' ),
			'brevo'  => array( 'brevo_api_key' ),
			'allday' => array( 'allday_recurring_block', 'allday_single_block' ),
		);
	}

	/**
	 * Schreibt Einstellungen fuer die Einladungsseite. Nur die erlaubten Werte der Art, geheime verschluesselt.
	 *
	 * @param string $kind   Art des Links.
	 * @param array  $values Einstellung => Wert.
	 * @return true|WP_Error
	 */
	public static function write_settings( $kind, $values ) {
		$allowed = self::allowed_writes();
		if ( ! isset( $allowed[ $kind ] ) || ! is_array( $values ) || ! $values ) {
			return new WP_Error( 'ffbooking_invite_write', 'Not allowed.' );
		}
		foreach ( array_keys( $values ) as $key ) {
			if ( ! in_array( $key, $allowed[ $kind ], true ) ) {
				return new WP_Error( 'ffbooking_invite_write', 'Not allowed.' );
			}
		}

		$settings = get_option( 'ffbooking_settings', array() );
		$settings = is_array( $settings ) ? $settings : array();
		foreach ( $values as $key => $value ) {
			if ( array_key_exists( $key, FFBooking_Secrets::setting_keys() ) ) {
				if ( FFBooking_Secrets::from_config( $key ) ) {
					continue;
				}
				$settings[ $key ] = FFBooking_Secrets::encrypt( (string) $value );
				FFBooking_Secrets::clear_problem( $key );
			} elseif ( in_array( $key, array( 'allday_recurring_block', 'allday_single_block' ), true ) ) {
				$settings[ $key ] = $value ? 1 : 0;
			} else {
				$settings[ $key ] = (string) $value;
			}
		}
		update_option( 'ffbooking_settings', $settings, false );

		return true;
	}

	/**
	 * Waehlt je Aufgabe, ob die Webdesignerin sie selbst erledigt oder per Link schickt.
	 * Wer auf "selbst" stellt, macht einen offenen Link ungueltig.
	 *
	 * @param array $modes Art => self oder link.
	 */
	public static function set_modes( $modes ) {
		$data = self::data();
		foreach ( self::kinds() as $kind ) {
			if ( ! isset( $modes[ $kind ] ) ) {
				continue;
			}
			$neu = 'link' === $modes[ $kind ] ? 'link' : 'self';
			if ( 'self' === $neu && isset( $data['links'][ $kind ] ) && '' !== $data['links'][ $kind ]['hash'] ) {
				$data['links'][ $kind ]['hash']    = '';
				$data['links'][ $kind ]['revoked'] = time();
			}
			$data['mode'][ $kind ] = $neu;
		}
		self::save_data( $data );
	}

	/**
	 * Speichert Name und Mailadresse der Person, die die Links bekommt.
	 *
	 * @param string $name  Name.
	 * @param string $email Mailadresse.
	 */
	public static function save_client( $name, $email ) {
		$data           = self::data();
		$data['client'] = array(
			'name'  => (string) $name,
			'email' => (string) $email,
		);
		self::save_data( $data );
	}

	/**
	 * Speichert die Ergaenzung zur Anleitung eines Links.
	 *
	 * @param string $kind Art.
	 * @param string $text Ergaenzung, nur Text, hoechstens 1.000 Zeichen.
	 */
	public static function save_note( $kind, $text ) {
		if ( ! in_array( $kind, self::kinds(), true ) ) {
			return;
		}
		$data                   = self::data();
		$data['notes'][ $kind ] = self::clip_message( $text );
		self::save_data( $data );
	}

	/**
	 * Ergaenzung zur Anleitung eines Links.
	 *
	 * @param string $kind Art.
	 * @return string
	 */
	public static function note( $kind ) {
		$data = self::data();

		return isset( $data['notes'][ $kind ] ) ? $data['notes'][ $kind ] : '';
	}

	/**
	 * Kuerzt die Ergaenzung auf 1.000 Zeichen.
	 *
	 * @param string $message Nachricht.
	 * @return string
	 */
	public static function clip_message( $message ) {
		$message = (string) $message;
		if ( function_exists( 'mb_substr' ) ) {
			return mb_substr( $message, 0, 1000 );
		}

		return substr( $message, 0, 1000 );
	}

	/**
	 * Mailadresse und Name der Person, die den Link erstellt hat. Rueckfall: Admin-Adresse.
	 *
	 * @param array|null $rec Datensatz.
	 * @return array name und email.
	 */
	public static function designer( $rec ) {
		$user = ( $rec && ! empty( $rec['created_by'] ) && function_exists( 'get_userdata' ) ) ? get_userdata( (int) $rec['created_by'] ) : null;
		if ( $user && is_email( $user->user_email ) ) {
			return array(
				'name'  => (string) $user->display_name,
				'email' => (string) $user->user_email,
			);
		}

		return array(
			'name'  => '',
			'email' => (string) get_option( 'admin_email' ),
		);
	}

	/**
	 * Adresse des Links fuer die Kundin.
	 *
	 * @param string $key Schluessel.
	 * @return string
	 */
	public static function setup_url( $key ) {
		return home_url( '/?ffbooking_setup=' . rawurlencode( (string) $key ) );
	}

	/**
	 * Adresse der Einladungsseite nach der Umleitung, ohne Schluessel.
	 *
	 * @return string
	 */
	public static function page_url() {
		return home_url( '/?ffbooking_setup=1' );
	}

	/**
	 * Zweite Weiterleitungs-URI fuer Google: Rueckkehr auf die Einladungsseite.
	 *
	 * @return string
	 */
	public static function google_redirect_uri() {
		return home_url( '/?ffbooking_setup=google' );
	}

	/**
	 * Duerfen Links erstellt werden? Nur mit https, ausser in der Umgebung local.
	 *
	 * @return bool
	 */
	public static function https_ok() {
		if ( 0 === strpos( (string) home_url(), 'https://' ) ) {
			return true;
		}

		return function_exists( 'wp_get_environment_type' ) && 'local' === wp_get_environment_type();
	}

	/**
	 * Raeumt auf: Abgelaufene Links verlieren ihren Hash, alte Datensaetze verschwinden. Laeuft taeglich.
	 *
	 * @param int|null $now Zeitpunkt, fuer Tests.
	 */
	public static function cleanup( $now = null ) {
		$now  = null === $now ? time() : (int) $now;
		$data = self::data();
		$neu  = false;

		foreach ( $data['links'] as $kind => $rec ) {
			$ende = max( (int) $rec['expires'], (int) $rec['done'], (int) $rec['revoked'], (int) $rec['locked'] );
			if ( $ende > 0 && $ende + self::KEEP_STATUS < $now ) {
				unset( $data['links'][ $kind ] );
				$neu = true;
				continue;
			}
			if ( (int) $rec['expires'] <= $now && ( '' !== $rec['hash'] || '' !== $rec['oauth_state'] ) ) {
				$data['links'][ $kind ]['hash']                = '';
				$data['links'][ $kind ]['oauth_state']         = '';
				$data['links'][ $kind ]['oauth_state_expires'] = 0;
				$neu = true;
			}
			if ( '' !== $rec['done_hash'] && (int) $rec['done_view'] <= $now ) {
				$data['links'][ $kind ]['done_hash'] = '';
				$neu                                 = true;
			}
		}

		if ( $neu ) {
			self::save_data( $data );
		}
	}
}
