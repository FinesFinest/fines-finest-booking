<?php
/**
 * Geheime Zugangsdaten verschluesselt speichern.
 *
 * Client-Secret, Brevo-Schluessel und die Google-Token liegen verschluesselt in der Datenbank
 * (sodium secretbox). Der Schluessel kommt aus der Konstante FFBOOKING_ENCRYPTION_KEY in
 * wp-config.php, sonst aus dem eigenen Geheimnis des Plugins (Option ffbooking_secret).
 * Nur mit der Konstante schuetzt das einen gestohlenen Datenbank-Auszug wirklich. Wer volle
 * Admin-Rechte hat, kommt immer an die Werte, das kann kein Plugin verhindern.
 *
 * Die Konstanten FFBOOKING_GOOGLE_CLIENT_SECRET und FFBOOKING_BREVO_API_KEY ersetzen das
 * jeweilige Feld ganz. Dann steht der Wert gar nicht in der Datenbank.
 *
 * @package FinesFinestBooking
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Verschluesseln, entschluesseln, umstellen.
 */
class FFBooking_Secrets {

	/**
	 * Kennung vor jedem verschluesselten Wert.
	 */
	const PREFIX = 'ffbenc1:';

	/**
	 * Merker, mit welcher Schluesselquelle zuletzt verschluesselt wurde: config oder database.
	 */
	const STATE_OPTION = 'ffbooking_secrets_encrypted';

	/**
	 * Merker fuer Werte, die sich nicht mehr entschluesseln lassen.
	 */
	const PROBLEM_OPTION = 'ffbooking_secrets_problem';

	/**
	 * Geheime Einstellungen und die Konstante, die sie ersetzen kann.
	 *
	 * @return array
	 */
	public static function setting_keys() {
		return array(
			'google_client_secret' => 'FFBOOKING_GOOGLE_CLIENT_SECRET',
			'brevo_api_key'        => 'FFBOOKING_BREVO_API_KEY',
		);
	}

	/**
	 * Geheime Felder in den Google-Token.
	 *
	 * @return array
	 */
	public static function token_keys() {
		return array( 'refresh_token', 'access_token' );
	}

	/**
	 * Kann verschluesselt werden? WordPress bringt seit 5.2 einen Ersatz fuer die Erweiterung mit.
	 *
	 * @return bool
	 */
	public static function available() {
		return function_exists( 'sodium_crypto_secretbox' ) && function_exists( 'sodium_crypto_secretbox_open' ) && function_exists( 'sodium_crypto_generichash' );
	}

	/**
	 * Woher der Schluessel kommt.
	 *
	 * @return string config oder database.
	 */
	public static function key_source() {
		return self::config_key() ? 'config' : 'database';
	}

	/**
	 * Wert der Konstante FFBOOKING_ENCRYPTION_KEY, wenn sie lang genug ist.
	 *
	 * @return string
	 */
	protected static function config_key() {
		if ( defined( 'FFBOOKING_ENCRYPTION_KEY' ) && is_string( FFBOOKING_ENCRYPTION_KEY ) && strlen( FFBOOKING_ENCRYPTION_KEY ) >= 16 ) {
			return FFBOOKING_ENCRYPTION_KEY;
		}

		return '';
	}

	/**
	 * Steht die Konstante da, ist aber zu kurz?
	 *
	 * @return bool
	 */
	public static function config_key_too_short() {
		return defined( 'FFBOOKING_ENCRYPTION_KEY' ) && '' === self::config_key();
	}

	/**
	 * Gilt der Schluessel aus wp-config.php, ist aber kuerzer als 32 Zeichen?
	 * Die Mindestlaenge bleibt 16, sonst liessen sich gespeicherte Zugaenge nicht mehr entschluesseln.
	 * Das Backend zeigt bei true nur einen ruhigen Hinweis.
	 *
	 * @return bool
	 */
	public static function key_is_short() {
		$config = self::config_key();
		return '' !== $config && strlen( $config ) < 32;
	}

	/**
	 * Schluessel in der Reihenfolge, in der sie probiert werden. Der erste verschluesselt.
	 *
	 * @return array Liste aus 32-Byte-Schluesseln.
	 */
	protected static function keys() {
		$keys   = array();
		$config = self::config_key();
		if ( '' !== $config ) {
			$keys[] = sodium_crypto_generichash( 'ffbooking-secrets|' . $config, '', 32 );
		}
		$keys[] = sodium_crypto_generichash( 'ffbooking-secrets|' . FFBooking_Rest::plugin_secret(), '', 32 );

		return $keys;
	}

	/**
	 * Ist der Wert schon verschluesselt?
	 *
	 * @param mixed $value Wert.
	 * @return bool
	 */
	public static function is_encrypted( $value ) {
		return is_string( $value ) && 0 === strpos( $value, self::PREFIX );
	}

	/**
	 * Verschluesselt einen Wert. Leer bleibt leer.
	 *
	 * @param string $plain Klartext.
	 * @return string
	 */
	public static function encrypt( $plain ) {
		$plain = (string) $plain;
		if ( '' === $plain || self::is_encrypted( $plain ) || ! self::available() ) {
			return $plain;
		}

		$keys  = self::keys();
		$nonce = random_bytes( SODIUM_CRYPTO_SECRETBOX_NONCEBYTES );
		$box   = sodium_crypto_secretbox( $plain, $nonce, $keys[0] );

		return self::PREFIX . base64_encode( $nonce . $box ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- Binaerdaten fuer die Datenbank, keine Verschleierung von Code.
	}

	/**
	 * Entschluesselt einen Wert. Klartext aus aelteren Versionen kommt unveraendert zurueck.
	 *
	 * @param mixed $stored Gespeicherter Wert.
	 * @param bool  $stale  Wird true, wenn nur ein aelterer Schluessel passte.
	 * @return string|false Klartext oder false, wenn kein Schluessel passt.
	 */
	public static function decrypt( $stored, &$stale = null ) {
		$stale = false;
		if ( ! self::is_encrypted( $stored ) ) {
			return is_string( $stored ) ? $stored : '';
		}
		if ( ! self::available() ) {
			return false;
		}

		$raw = base64_decode( substr( $stored, strlen( self::PREFIX ) ), true ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode -- Gegenstueck zu encrypt().
		if ( false === $raw || strlen( $raw ) <= SODIUM_CRYPTO_SECRETBOX_NONCEBYTES + SODIUM_CRYPTO_SECRETBOX_MACBYTES ) {
			return false;
		}

		$nonce = substr( $raw, 0, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES );
		$box   = substr( $raw, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES );

		foreach ( self::keys() as $nr => $key ) {
			$plain = sodium_crypto_secretbox_open( $box, $nonce, $key );
			if ( false !== $plain ) {
				$stale = $nr > 0;
				return $plain;
			}
		}

		return false;
	}

	/**
	 * Steht der Wert als Konstante in wp-config.php?
	 *
	 * @param string $key Einstellung.
	 * @return bool
	 */
	public static function from_config( $key ) {
		$map = self::setting_keys();

		return isset( $map[ $key ] ) && defined( $map[ $key ] ) && is_string( constant( $map[ $key ] ) ) && '' !== constant( $map[ $key ] );
	}

	/**
	 * Klartext einer geheimen Einstellung: Konstante, sonst entschluesselter Wert.
	 *
	 * @param string $key Einstellung.
	 * @return string
	 */
	public static function setting( $key ) {
		if ( self::from_config( $key ) ) {
			$map = self::setting_keys();
			return trim( (string) constant( $map[ $key ] ) );
		}

		$settings = get_option( 'ffbooking_settings', array() );
		$stored   = is_array( $settings ) && isset( $settings[ $key ] ) ? $settings[ $key ] : '';
		$plain    = self::decrypt( $stored );
		if ( false === $plain ) {
			self::flag_problem( $key );
			return '';
		}

		return $plain;
	}

	/**
	 * Ist fuer die Einstellung etwas gespeichert (oder als Konstante gesetzt)?
	 *
	 * @param string $key Einstellung.
	 * @return bool
	 */
	public static function has( $key ) {
		if ( self::from_config( $key ) ) {
			return true;
		}
		$settings = get_option( 'ffbooking_settings', array() );

		return is_array( $settings ) && ! empty( $settings[ $key ] );
	}

	/**
	 * Letzte vier Zeichen zum Wiedererkennen, ohne den Wert zu verraten.
	 *
	 * @param string $key Einstellung.
	 * @return string Leer, wenn nichts gespeichert ist oder der Wert zu kurz ist.
	 */
	public static function hint( $key ) {
		$plain = self::setting( $key );

		return strlen( $plain ) >= 12 ? substr( $plain, -4 ) : '';
	}

	/**
	 * Google-Token mit entschluesselten Feldern.
	 *
	 * @param array $tokens Gespeicherte Token.
	 * @return array
	 */
	public static function open_tokens( $tokens ) {
		if ( ! is_array( $tokens ) ) {
			return array();
		}
		foreach ( self::token_keys() as $feld ) {
			if ( ! isset( $tokens[ $feld ] ) ) {
				continue;
			}
			$plain = self::decrypt( $tokens[ $feld ] );
			if ( false === $plain ) {
				self::flag_problem( 'google_tokens' );
				$plain = '';
			}
			$tokens[ $feld ] = $plain;
		}

		return $tokens;
	}

	/**
	 * Google-Token mit verschluesselten Feldern zum Speichern.
	 *
	 * @param array $tokens Token im Klartext.
	 * @return array
	 */
	public static function seal_tokens( $tokens ) {
		if ( ! is_array( $tokens ) ) {
			return array();
		}
		foreach ( self::token_keys() as $feld ) {
			if ( isset( $tokens[ $feld ] ) ) {
				$tokens[ $feld ] = self::encrypt( $tokens[ $feld ] );
			}
		}

		return $tokens;
	}

	/**
	 * Verschluesselt vorhandene Werte, wenn die Schluesselquelle neu ist (Update auf 1.9.0, neue
	 * Konstante in wp-config.php). Laeuft bei jedem Laden, arbeitet aber nur, wenn sich etwas
	 * geaendert hat oder ein Wert als unlesbar gemeldet ist. Nichts wird geloescht: Was sich nicht lesen laesst, bleibt stehen.
	 */
	public static function maybe_migrate() {
		if ( ! self::available() ) {
			return;
		}
		$quelle = self::key_source();
		// Gemeldete Probleme pruefen wir bei jedem Laden neu. So verschwindet der Hinweis, sobald der
		// alte Schluessel wieder in wp-config.php steht.
		if ( get_option( self::STATE_OPTION ) === $quelle && ! self::problems() ) {
			return;
		}

		$ok = true;

		$settings = get_option( 'ffbooking_settings', array() );
		if ( is_array( $settings ) ) {
			$geaendert = false;
			foreach ( array_keys( self::setting_keys() ) as $key ) {
				if ( empty( $settings[ $key ] ) ) {
					continue;
				}
				$neu = self::reseal( $settings[ $key ] );
				if ( false === $neu ) {
					$ok = false;
					self::flag_problem( $key );
					continue;
				}
				if ( $neu !== $settings[ $key ] ) {
					$settings[ $key ] = $neu;
					$geaendert        = true;
				}
			}
			if ( $geaendert ) {
				update_option( 'ffbooking_settings', $settings, false );
			}
		}

		$tokens = get_option( 'ffbooking_google_tokens', array() );
		if ( is_array( $tokens ) && $tokens ) {
			$geaendert = false;
			foreach ( self::token_keys() as $feld ) {
				if ( empty( $tokens[ $feld ] ) ) {
					continue;
				}
				$neu = self::reseal( $tokens[ $feld ] );
				if ( false === $neu ) {
					$ok = false;
					self::flag_problem( 'google_tokens' );
					continue;
				}
				if ( $neu !== $tokens[ $feld ] ) {
					$tokens[ $feld ] = $neu;
					$geaendert       = true;
				}
			}
			if ( $geaendert ) {
				update_option( 'ffbooking_google_tokens', $tokens, false );
			}
		}

		// Nur als erledigt merken, wenn alles lesbar war. Sonst versucht es der naechste Aufruf
		// wieder, etwa nachdem die alte Konstante zurueck in wp-config.php steht.
		if ( $ok ) {
			update_option( self::STATE_OPTION, $quelle, true );
			delete_option( self::PROBLEM_OPTION );
		}
	}

	/**
	 * Entschluesselt mit jedem bekannten Schluessel und verschluesselt mit dem aktuellen.
	 *
	 * @param string $stored Gespeicherter Wert.
	 * @return string|false Neuer Wert oder false, wenn er sich nicht lesen laesst.
	 */
	protected static function reseal( $stored ) {
		$stale = false;
		$plain = self::decrypt( $stored, $stale );
		if ( false === $plain ) {
			return false;
		}
		if ( self::is_encrypted( $stored ) && ! $stale ) {
			return $stored;
		}

		return self::encrypt( $plain );
	}

	/**
	 * Merkt sich, dass ein Wert unlesbar ist.
	 *
	 * @param string $what Einstellung oder google_tokens.
	 */
	public static function flag_problem( $what ) {
		$liste = get_option( self::PROBLEM_OPTION, array() );
		$liste = is_array( $liste ) ? $liste : array();
		if ( in_array( $what, $liste, true ) ) {
			return;
		}
		$liste[] = $what;
		update_option( self::PROBLEM_OPTION, $liste, false );
	}

	/**
	 * Vergisst das Problem fuer einen Wert, etwa nach neuer Eingabe.
	 *
	 * @param string $what Einstellung oder google_tokens.
	 */
	public static function clear_problem( $what ) {
		$liste = get_option( self::PROBLEM_OPTION, array() );
		if ( ! is_array( $liste ) || ! in_array( $what, $liste, true ) ) {
			return;
		}
		$liste = array_values( array_diff( $liste, array( $what ) ) );
		if ( $liste ) {
			update_option( self::PROBLEM_OPTION, $liste, false );
		} else {
			delete_option( self::PROBLEM_OPTION );
		}
	}

	/**
	 * Unlesbare Werte.
	 *
	 * @return array
	 */
	public static function problems() {
		$liste = get_option( self::PROBLEM_OPTION, array() );

		return is_array( $liste ) ? $liste : array();
	}

	/**
	 * Hinweis im Backend, wenn sich gespeicherte Zugangsdaten nicht mehr lesen lassen.
	 *
	 * @return string Leer, wenn alles in Ordnung ist.
	 */
	public static function problem_text() {
		$liste = self::problems();
		if ( ! $liste ) {
			return '';
		}

		$namen = array(
			'google_client_secret' => __( 'Google client secret', 'fines-finest-booking' ),
			'brevo_api_key'        => __( 'Brevo API key', 'fines-finest-booking' ),
			'google_tokens'        => __( 'Google connection', 'fines-finest-booking' ),
		);
		$teile = array();
		foreach ( $liste as $what ) {
			$teile[] = isset( $namen[ $what ] ) ? $namen[ $what ] : $what;
		}

		return sprintf(
			/* translators: %s: comma separated list such as "Brevo API key, Google connection" */
			__( 'These stored credentials can no longer be decrypted: %s. This happens when the key changed, for example when FFBOOKING_ENCRYPTION_KEY in wp-config.php was changed or removed. Put the old key back, or enter the values again and reconnect Google.', 'fines-finest-booking' ),
			implode( ', ', $teile )
		);
	}
}
