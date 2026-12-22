<?php
/**
 * Testumgebung ohne WordPress.
 *
 * Die geprueften Klassen rechnen mit reinem PHP. Hier stehen nur die wenigen
 * WordPress-Funktionen und -Konstanten, die sie beim Laden oder in den
 * getesteten Pfaden brauchen, in bewusst schlichter Form.
 *
 * @package FinesFinestBooking
 */

date_default_timezone_set( 'UTC' ); // WordPress rechnet intern in UTC.

// Ohne die PHP-Erweiterung sodium laedt WordPress seinen Ersatz sodium_compat. Lokal den Pfad zu
// wp-includes/sodium_compat/autoload.php in FFBOOKING_SODIUM_COMPAT angeben, sonst werden die
// Tests der Verschluesselung uebersprungen.
if ( ! function_exists( 'sodium_crypto_secretbox' ) && getenv( 'FFBOOKING_SODIUM_COMPAT' ) && is_file( getenv( 'FFBOOKING_SODIUM_COMPAT' ) ) ) {
	require_once getenv( 'FFBOOKING_SODIUM_COMPAT' );
}

define( 'ABSPATH', dirname( __DIR__ ) . '/' );
define( 'MINUTE_IN_SECONDS', 60 );
define( 'HOUR_IN_SECONDS', 3600 );
define( 'DAY_IN_SECONDS', 86400 );

/**
 * Sprache der Website in den Tests, umschaltbar pro Fall.
 *
 * @var string
 */
$GLOBALS['ffbooking_test_locale'] = 'de_DE';

/**
 * Zeitzone der Website in den Tests.
 *
 * @return DateTimeZone
 */
function ffbooking_timezone() {
	return new DateTimeZone( 'Europe/Berlin' );
}

/**
 * Einstellungen der Tests: ein Wert unter $GLOBALS['ffbooking_test_settings'][ Schluessel ] ersetzt den Rueckfallwert.
 */
function ffbooking_get_setting( $key, $default = '' ) {
	if ( isset( $GLOBALS['ffbooking_test_settings'] ) && array_key_exists( $key, $GLOBALS['ffbooking_test_settings'] ) ) {
		return $GLOBALS['ffbooking_test_settings'][ $key ];
	}
	return $default;
}

/**
 * Jetzt in UTC, in den Tests ueber $GLOBALS['ffbooking_test_now'] (Zeitstempel) setzbar.
 *
 * @return DateTimeImmutable
 */
function ffbooking_now_utc() {
	$now = isset( $GLOBALS['ffbooking_test_now'] ) ? '@' . (int) $GLOBALS['ffbooking_test_now'] : 'now';
	return ( new DateTimeImmutable( $now ) )->setTimezone( new DateTimeZone( 'UTC' ) );
}

/**
 * Kein Upload-Ordner in den Tests: Mails gehen ohne Kalenderdatei raus. Ein Test, der einen braucht,
 * setzt $GLOBALS['ffbooking_test_upload_basedir'].
 *
 * @return array
 */
function wp_upload_dir() {
	if ( isset( $GLOBALS['ffbooking_test_upload_basedir'] ) ) {
		return array(
			'basedir' => (string) $GLOBALS['ffbooking_test_upload_basedir'],
			'error'   => false,
		);
	}
	return array( 'error' => 'no uploads in tests' );
}

function trailingslashit( $value ) {
	return rtrim( (string) $value, "/" . chr( 92 ) ) . "/";
}

function wp_clear_scheduled_hook( $hook, $args = array() ) {
	$GLOBALS['ffbooking_test_cleared_hooks'][] = $hook;
	return 0;
}

function delete_site_transient( $name ) {
	$GLOBALS['ffbooking_test_site_transients_gone'][] = $name;
	return true;
}

/**
 * Logo-Adresse in den Tests, pro Fall ueber $GLOBALS['ffbooking_test_logo'] setzbar.
 *
 * @param string $size Bildgroesse.
 * @return string
 */
function ffbooking_logo_url( $size = 'medium' ) {
	return isset( $GLOBALS['ffbooking_test_logo'] ) ? (string) $GLOBALS['ffbooking_test_logo'] : '';
}

function ffbooking_from_email() {
	return 'termine@example.com';
}

/**
 * Titel der Website, pro Fall ueber $GLOBALS['ffbooking_test_blogname'] setzbar. WordPress liefert ihn fuer HTML maskiert.
 */
function get_bloginfo( $show = '' ) {
	return isset( $GLOBALS['ffbooking_test_blogname'] ) ? (string) $GLOBALS['ffbooking_test_blogname'] : 'Fines Finest';
}

function sanitize_email( $email ) {
	return trim( (string) $email );
}

function is_email( $email ) {
	return (bool) filter_var( $email, FILTER_VALIDATE_EMAIL );
}

function get_locale() {
	return $GLOBALS['ffbooking_test_locale'];
}

/**
 * Sprachwechsel wie in WordPress: switch_to_locale() legt die bisherige Sprache auf einen Stapel,
 * restore_previous_locale() holt sie zurueck. Uebersetzt wird in den Tests nichts, aber wer umschaltet
 * und wieder zurueck, laesst sich so pruefen.
 */
$GLOBALS['ffbooking_test_locale_stack'] = array();

function determine_locale() {
	return $GLOBALS['ffbooking_test_locale'];
}

function switch_to_locale( $locale ) {
	$GLOBALS['ffbooking_test_locale_stack'][] = $GLOBALS['ffbooking_test_locale'];
	$GLOBALS['ffbooking_test_locale']         = (string) $locale;
	return true;
}

function restore_previous_locale() {
	if ( ! $GLOBALS['ffbooking_test_locale_stack'] ) {
		return false;
	}
	$GLOBALS['ffbooking_test_locale'] = array_pop( $GLOBALS['ffbooking_test_locale_stack'] );
	return $GLOBALS['ffbooking_test_locale'];
}

/**
 * Filter der Tests: Ein Wert unter $GLOBALS['ffbooking_test_filters'][ Hook ] ersetzt den Standard.
 */
function apply_filters( $hook, $value ) {
	if ( isset( $GLOBALS['ffbooking_test_filters'] ) && array_key_exists( $hook, $GLOBALS['ffbooking_test_filters'] ) ) {
		return $GLOBALS['ffbooking_test_filters'][ $hook ];
	}
	return $value;
}

/**
 * Jeder add_filter() und add_action() landet in $GLOBALS['ffbooking_test_hooks'][ Hook ], damit Tests
 * pruefen koennen, dass eine Klasse sich angemeldet hat. Ausgefuehrt wird hier nichts.
 */
$GLOBALS['ffbooking_test_hooks'] = array();

function add_filter( $hook, $callback, $priority = 10, $args = 1 ) {
	$GLOBALS['ffbooking_test_hooks'][ $hook ][] = $callback;
	return true;
}

function add_action( $hook, $callback, $priority = 10, $args = 1 ) {
	return add_filter( $hook, $callback, $priority, $args );
}

function is_admin() {
	return false;
}

function esc_textarea( $text ) {
	return htmlspecialchars( (string) $text, ENT_QUOTES, 'UTF-8' );
}

function esc_html_e( $text, $domain = 'default' ) {
	echo esc_html( $text );
}

function esc_attr_e( $text, $domain = 'default' ) {
	echo esc_attr( $text );
}

function checked( $checked, $current = true, $display = true ) {
	$out = (string) $checked === (string) $current ? " checked='checked'" : '';
	if ( $display ) {
		echo $out;
	}
	return $out;
}

function selected( $selected, $current = true, $display = true ) {
	$out = (string) $selected === (string) $current ? " selected='selected'" : '';
	if ( $display ) {
		echo $out;
	}
	return $out;
}

function remove_filter( $hook, $callback, $priority = 10 ) {
	return true;
}

function home_url( $path = '' ) {
	$base = isset( $GLOBALS['ffbooking_test_home'] ) ? (string) $GLOBALS['ffbooking_test_home'] : 'https://example.com';
	return $base . ( '' !== $path ? '/' . ltrim( $path, '/' ) : '' );
}

function admin_url( $path = '' ) {
	return 'https://example.com/wp-admin/' . ltrim( $path, '/' );
}

/**
 * esc_url() reicht in den Tests durch. Mit $GLOBALS['ffbooking_test_real_esc_url'] verhaelt es sich an den
 * zwei Stellen wie WordPress, die Links veraendern: "&" wird "&#038;", kodierte Umbrueche verschwinden.
 * esc_url_raw() entfernt dann ebenfalls die Umbrueche.
 */
function esc_url( $url ) {
	$url = (string) $url;
	if ( ! empty( $GLOBALS['ffbooking_test_real_esc_url'] ) ) {
		$url = str_ireplace( array( '%0d', '%0a' ), '', $url );
		$url = str_replace( '&', '&#038;', $url );
	}
	return $url;
}

function esc_url_raw( $url ) {
	$url = (string) $url;
	if ( ! empty( $GLOBALS['ffbooking_test_real_esc_url'] ) ) {
		$url = str_ireplace( array( '%0d', '%0a' ), '', $url );
	}
	return $url;
}

function esc_attr( $text ) {
	return htmlspecialchars( (string) $text, ENT_QUOTES, 'UTF-8' );
}

function get_edit_post_link( $id = 0, $context = 'display' ) {
	return (int) $id > 0 ? 'https://example.com/wp-admin/post.php?post=' . (int) $id . '&action=edit' : null;
}

function wp_kses( $content, $allowed_html, $allowed_protocols = array() ) {
	return (string) $content;
}

function ffbooking_get_color( $key ) {
	return '#123456';
}

function wp_date( $format, $timestamp = null ) {
	$date = new DateTime( '@' . (int) $timestamp );
	$date->setTimezone( ffbooking_timezone() );
	return $date->format( $format );
}

function current_time( $type ) {
	return gmdate( 'Y-m-d H:i:s' );
}

function __( $text, $domain = 'default' ) {
	return $text;
}

function esc_html__( $text, $domain = 'default' ) {
	return $text;
}

function _x( $text, $context, $domain = 'default' ) {
	return $text;
}

function _n( $single, $plural, $number, $domain = 'default' ) {
	return 1 === (int) $number ? $single : $plural;
}

function esc_html( $text ) {
	return htmlspecialchars( (string) $text, ENT_QUOTES, 'UTF-8' );
}

function sanitize_key( $key ) {
	return preg_replace( '/[^a-z0-9_\-]/', '', strtolower( (string) $key ) );
}

function sanitize_text_field( $text ) {
	if ( is_array( $text ) || is_object( $text ) ) {
		return ''; // Wie WordPress: kein Text, kein Ergebnis.
	}
	return trim( strip_tags( (string) $text ) );
}

function wp_unslash( $value ) {
	return is_array( $value ) ? array_map( 'wp_unslash', $value ) : stripslashes( (string) $value );
}

function sanitize_title( $title ) {
	$title = strtolower( trim( (string) $title ) );
	$title = preg_replace( '/[^a-z0-9]+/', '-', $title );
	return trim( $title, '-' );
}

function wp_kses_post( $text ) {
	return $text;
}

function wp_strip_all_tags( $text, $remove_breaks = false ) {
	$text = preg_replace( '@<(script|style)[^>]*?>.*?</\\1>@si', '', (string) $text );
	$text = strip_tags( $text );
	if ( $remove_breaks ) {
		$text = preg_replace( '/[\\r\\n\\t ]+/', ' ', $text );
	}

	return trim( $text );
}

/**
 * Optionen der Tests, als Feld statt Datenbank. Wer einen gleichzeitigen Aufruf nachstellen will,
 * legt unter $GLOBALS['ffbooking_test_race'][ Name ] den Wert ab, den der "andere" Aufruf schon gespeichert hat.
 */
$GLOBALS['ffbooking_test_options'] = array();
$GLOBALS['ffbooking_test_race']    = array();

function get_option( $name, $default = false ) {
	return array_key_exists( $name, $GLOBALS['ffbooking_test_options'] ) ? $GLOBALS['ffbooking_test_options'][ $name ] : $default;
}

function update_option( $name, $value, $autoload = null ) {
	$GLOBALS['ffbooking_test_options'][ $name ] = $value;
	return true;
}

function delete_option( $name ) {
	if ( ! array_key_exists( $name, $GLOBALS['ffbooking_test_options'] ) ) {
		return false;
	}
	unset( $GLOBALS['ffbooking_test_options'][ $name ] );
	return true;
}

function add_option( $name, $value = '', $deprecated = '', $autoload = 'yes' ) {
	if ( isset( $GLOBALS['ffbooking_test_race'][ $name ] ) ) {
		$GLOBALS['ffbooking_test_options'][ $name ] = $GLOBALS['ffbooking_test_race'][ $name ];
		return false;
	}
	if ( array_key_exists( $name, $GLOBALS['ffbooking_test_options'] ) ) {
		return false;
	}
	$GLOBALS['ffbooking_test_options'][ $name ] = $value;
	return true;
}

/**
 * Objekt-Cache der Tests. Die Optionen oben kennen keinen Zwischenspeicher, darum merken sich diese
 * Funktionen nur die Aufrufe ($GLOBALS['ffbooking_test_cache_deletes']). Wer nachstellen will, dass ein
 * anderer Aufruf inzwischen etwas gespeichert hat, das dieser Aufruf noch nicht sieht, legt den Stand der
 * Datenbank unter $GLOBALS['ffbooking_test_db_options'][ Name ] ab: Er wird sichtbar, sobald der
 * Zwischenspeicher fuer diese Option (oder alloptions) verworfen wird.
 */
$GLOBALS['ffbooking_test_cache_deletes'] = array();
$GLOBALS['ffbooking_test_db_options']    = array();

function wp_cache_delete( $key, $group = '' ) {
	$GLOBALS['ffbooking_test_cache_deletes'][] = $group . ':' . $key;
	if ( 'options' === $group ) {
		foreach ( (array) $GLOBALS['ffbooking_test_db_options'] as $name => $value ) {
			if ( 'alloptions' === $key || $name === $key ) {
				$GLOBALS['ffbooking_test_options'][ $name ] = $value;
				unset( $GLOBALS['ffbooking_test_db_options'][ $name ] );
			}
		}
	}
	return true;
}

function wp_cache_get( $key, $group = '' ) {
	return false;
}

function wp_cache_set( $key, $value, $group = '', $expire = 0 ) {
	return true;
}

/**
 * Transients in den Tests: ohne Ablauf, im selben Speicher wie die Optionen, aber getrennt.
 */
$GLOBALS['ffbooking_test_transients'] = array();

function get_transient( $name ) {
	return array_key_exists( $name, $GLOBALS['ffbooking_test_transients'] ) ? $GLOBALS['ffbooking_test_transients'][ $name ] : false;
}

function set_transient( $name, $value, $expiration = 0 ) {
	$GLOBALS['ffbooking_test_transients'][ $name ] = $value;
	return true;
}

function delete_transient( $name ) {
	unset( $GLOBALS['ffbooking_test_transients'][ $name ] );
	return true;
}

/**
 * Umgebung der Website in den Tests, pro Fall ueber $GLOBALS['ffbooking_test_env'] setzbar.
 *
 * @return string
 */
function wp_get_environment_type() {
	return isset( $GLOBALS['ffbooking_test_env'] ) ? (string) $GLOBALS['ffbooking_test_env'] : 'production';
}

/**
 * Benutzer*innen in den Tests: $GLOBALS['ffbooking_test_users'][ ID ] = Objekt.
 *
 * @param int $id ID.
 * @return object|false
 */
function get_userdata( $id ) {
	return isset( $GLOBALS['ffbooking_test_users'][ $id ] ) ? $GLOBALS['ffbooking_test_users'][ $id ] : false;
}

function wp_generate_password( $length = 12, $special_chars = true, $extra_special_chars = false ) {
	$chars = 'abcdefghijklmnopqrstuvwxyzABCDEFGHIJKLMNOPQRSTUVWXYZ0123456789';
	$out   = '';
	for ( $i = 0; $i < $length; $i++ ) {
		$out .= $chars[ random_int( 0, strlen( $chars ) - 1 ) ];
	}
	return $out;
}

/**
 * UUIDv4 wie in WordPress. Das Brevo-Paket vergibt damit die batchId einer eingeplanten Erinnerung.
 */
if ( ! function_exists( 'wp_generate_uuid4' ) ) {
	function wp_generate_uuid4() {
		return '00000000-0000-4000-8000-' . bin2hex( random_bytes( 6 ) );
	}
}

function sanitize_hex_color( $color ) {
	if ( '' === $color ) {
		return '';
	}
	if ( preg_match( '|^#([A-Fa-f0-9]{3}){1,2}$|', (string) $color ) ) {
		return $color;
	}
	return null;
}

/**
 * wp_mail() der Tests: nimmt die Mail an, laesst den Hook phpmailer_init laufen (hier nur die Textfassung)
 * und legt das Ergebnis in $GLOBALS['ffbooking_test_mail'] ab. Jede Mail landet ausserdem mit Empfaenger
 * und Betreff in $GLOBALS['ffbooking_test_mails']. Mit $GLOBALS['ffbooking_test_mail_fail'] scheitert der Versand.
 */
function wp_mail( $to, $subject, $message, $headers = '', $attachments = array() ) {
	if ( ! empty( $GLOBALS['ffbooking_test_mail_fail'] ) ) {
		return false;
	}
	// Scheitern nur mit einem bestimmten Absender, etwa wenn das SMTP-Plugin die Adresse nicht kennt.
	if ( ! empty( $GLOBALS['ffbooking_test_mail_fail_from'] ) ) {
		foreach ( (array) $headers as $zeile ) {
			if ( 0 === stripos( (string) $zeile, 'From:' ) && false !== strpos( (string) $zeile, $GLOBALS['ffbooking_test_mail_fail_from'] ) ) {
				$GLOBALS['ffbooking_test_mail_rejected'][] = $headers;
				// Wie WordPress: Der Grund geht an den Hook wp_mail_failed.
				if ( isset( $GLOBALS['ffbooking_test_mail_error'] ) ) {
					foreach ( (array) ( $GLOBALS['ffbooking_test_hooks']['wp_mail_failed'] ?? array() ) as $hook ) {
						$hook( new WP_Error( 'wp_mail_failed', $GLOBALS['ffbooking_test_mail_error'] ) );
					}
				}
				return false;
			}
		}
	}

	$GLOBALS['ffbooking_test_mails'][] = array(
		'to'      => $to,
		'subject' => $subject,
		'body'    => $message,
		'headers' => $headers,
	);

	$mailer              = new stdClass();
	$mailer->Body        = $message;
	$mailer->AltBody     = '';
	$mailer->ContentType = 'text/html';

	FFBooking_Mailer::add_plain_text( $mailer );

	$GLOBALS['ffbooking_test_mail'] = $mailer;

	return true;
}

function wp_parse_url( $url, $component = -1 ) {
	return parse_url( $url, $component ); // phpcs:ignore WordPress.WP.AlternativeFunctions.parse_url_parse_url
}

/**
 * Minimaler Ersatz fuer WP_Error.
 */
class WP_Error {
	public $code;
	public $message;
	public $data;

	public function __construct( $code = '', $message = '', $data = '' ) {
		$this->code    = $code;
		$this->message = $message;
		$this->data    = $data;
	}

	public function get_error_code() {
		return $this->code;
	}

	public function get_error_message() {
		return $this->message;
	}

	public function get_error_data() {
		return $this->data;
	}
}

/**
 * Antworten von wp_remote_*() sind hier einfache Arrays: response.code, body und headers.
 */
function wp_remote_retrieve_response_code( $response ) {
	return isset( $response['response']['code'] ) ? $response['response']['code'] : '';
}

function wp_remote_retrieve_body( $response ) {
	return isset( $response['body'] ) ? $response['body'] : '';
}

function wp_remote_retrieve_header( $response, $header ) {
	return isset( $response['headers'][ $header ] ) ? $response['headers'][ $header ] : '';
}

function is_wp_error( $thing ) {
	return $thing instanceof WP_Error;
}

/**
 * Aktionen der Tests: jeder Aufruf landet mit Argumenten in $GLOBALS['ffbooking_test_actions'].
 */
function do_action( $hook, ...$args ) {
	$GLOBALS['ffbooking_test_actions'][] = array( $hook, $args );
}

function add_query_arg( $key, $value = null, $url = null ) {
	// Wie in WordPress auch mit einem Feld: add_query_arg( array( Name => Wert ), Adresse ).
	if ( is_array( $key ) ) {
		$url = (string) $value;
		foreach ( $key as $name => $single ) {
			$url .= ( false === strpos( $url, '?' ) ? '?' : '&' ) . $name . '=' . $single;
		}
		return $url;
	}
	return $url . ( false === strpos( $url, '?' ) ? '?' : '&' ) . $key . '=' . $value;
}

function wp_json_encode( $data ) {
	return json_encode( $data );
}

function wp_specialchars_decode( $text, $quote_style = ENT_NOQUOTES ) {
	return htmlspecialchars_decode( (string) $text, $quote_style );
}

if ( ! defined( 'ARRAY_A' ) ) {
	define( 'ARRAY_A', 'ARRAY_A' );
}
require_once __DIR__ . '/support/FakeWpdb.php';
require_once ABSPATH . 'includes/class-ffb-install.php';
require_once ABSPATH . 'includes/class-ffb-bookings.php';
require_once ABSPATH . 'includes/class-ffb-placeholders.php';
require_once ABSPATH . 'includes/class-ffb-mail-texts.php';
require_once ABSPATH . 'includes/class-ffb-event-types.php';
require_once ABSPATH . 'includes/class-ffb-availability.php';
require_once ABSPATH . 'includes/class-ffb-allday.php';
require_once ABSPATH . 'includes/class-ffb-google.php';
require_once ABSPATH . 'includes/class-ffb-google-check.php';
require_once ABSPATH . 'includes/class-ffb-google-alert.php';
require_once ABSPATH . 'includes/class-ffb-cron.php';
require_once ABSPATH . 'includes/class-ffb-mailer.php';
require_once ABSPATH . 'includes/class-ffb-brevo.php';
require_once ABSPATH . 'includes/class-ffb-shortcode.php';
require_once ABSPATH . 'includes/class-ffb-calendar-file.php';
require_once ABSPATH . 'includes/class-ffb-css.php';
require_once ABSPATH . 'includes/class-ffb-rest.php';
require_once ABSPATH . 'includes/class-ffb-campaign.php';
require_once ABSPATH . 'includes/class-ffb-secrets.php';
require_once ABSPATH . 'includes/class-ffb-invites.php';
require_once ABSPATH . 'includes/class-ffb-mails-admin.php';
require_once ABSPATH . 'includes/class-ffb-history.php';
require_once ABSPATH . 'includes/class-ffb-requests.php';
require_once ABSPATH . 'includes/class-ffb-manual-admin.php';
require_once ABSPATH . 'includes/class-ffb-followup.php';
