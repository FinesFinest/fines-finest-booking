<?php
/**
 * Kennung aus Anzeigenlinks (utm_source, utm_content) an die Herkunft einer Buchung haengen.
 *
 * Das Widget liest die Werte im Browser aus der Adresse, so darf die Seite im Cache liegen.
 * Gespeichert wird nur ein bereinigter Kurztext. Die Funktion ist ab Werk aus und laeuft erst
 * mit dem Haken "Kennung aus Anzeigenlinks uebernehmen" in den Einstellungen.
 *
 * @package FinesFinestBooking
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Bereinigt Anzeigen-Kennungen und setzt die Herkunft zusammen.
 */
class FFBooking_Campaign {

	/**
	 * Hoechstlaenge eines einzelnen Werts (utm_source oder utm_content).
	 */
	const MAX_VALUE = 40;

	/**
	 * Hoechstlaenge der ganzen Herkunft. Die Spalte fasst 190 Zeichen.
	 */
	const MAX_SOURCE = 150;

	/**
	 * Schluessel im sessionStorage des Browsers.
	 */
	const STORAGE_KEY = 'ffbooking_utm';

	/**
	 * Hooks registrieren.
	 */
	public static function init() {
		add_action( 'wp_enqueue_scripts', array( __CLASS__, 'enqueue_memory' ) );
	}

	/**
	 * Ist die Uebernahme eingeschaltet?
	 *
	 * @return bool
	 */
	public static function enabled() {
		return (bool) (int) ffbooking_get_setting( 'utm_tracking', 0 );
	}

	/**
	 * Kleines Skript auf allen Seiten der Website: merkt sich die Kennung im Tab,
	 * damit sie auch dann ankommt, wenn erst auf einer anderen Seite gebucht wird.
	 * Nur mit eingeschalteter Einstellung. Kein Cookie, der Wert verschwindet mit dem Tab.
	 */
	public static function enqueue_memory() {
		if ( ! self::enabled() ) {
			return;
		}

		wp_register_script( 'ffbooking-utm', false, array(), FFBOOKING_VERSION, true );
		wp_enqueue_script( 'ffbooking-utm' );
		wp_add_inline_script( 'ffbooking-utm', self::memory_script() );
	}

	/**
	 * Das Skript zum Merken. Liest nur die Adresse und schreibt nur, wenn ein Wert da ist.
	 *
	 * @return string
	 */
	public static function memory_script() {
		return '(function(){try{var p=new URLSearchParams(window.location.search),s=p.get("utm_source")||"",c=p.get("utm_content")||"";'
			. 'if(s||c){window.sessionStorage.setItem(' . wp_json_encode( self::STORAGE_KEY ) . ',JSON.stringify({source:s.slice(0,100),content:c.slice(0,100)}));}}catch(e){}})();';
	}

	/**
	 * Bereinigt einen einzelnen Wert: Buchstaben, Ziffern und Bindestrich, hoechstens 40 Zeichen.
	 *
	 * Leerzeichen, Unterstriche, Punkte und Pluszeichen werden zum Bindestrich,
	 * alles andere faellt weg. Gross- und Kleinschreibung bleibt.
	 *
	 * @param mixed $value Rohwert aus der Anfrage.
	 * @return string
	 */
	public static function clean( $value ) {
		if ( ! is_scalar( $value ) ) {
			return '';
		}

		$value = sanitize_text_field( (string) $value );
		if ( '' === $value || ! preg_match( '//u', $value ) ) {
			return '';
		}

		$value = (string) preg_replace( '/[\s_.+]+/u', '-', $value );
		$value = (string) preg_replace( '/[^\p{L}\p{N}\-]+/u', '', $value );
		$value = (string) preg_replace( '/-{2,}/', '-', $value );
		$value = trim( $value, '-' );
		$value = mb_substr( $value, 0, self::MAX_VALUE );

		return trim( $value, '-' );
	}

	/**
	 * Haengt die Kennung an die Herkunft: "Herkunft / utm_source / utm_content".
	 *
	 * Steht utm_source (oder utm_content) als eigenes Wort schon in der Herkunft,
	 * faellt er weg. Aus "Anzeige Meta" mit meta und anzeige-03 wird
	 * "Anzeige Meta / anzeige-03". Wird es zu lang, kuerzt die Funktion die
	 * Herkunft und nicht die Kennung.
	 *
	 * @param string $source      Herkunft aus Shortcode oder Seitentitel.
	 * @param mixed  $utm_source  Wert aus utm_source.
	 * @param mixed  $utm_content Wert aus utm_content.
	 * @return string
	 */
	public static function compose( $source, $utm_source, $utm_content ) {
		$source = trim( (string) $source );
		$extra  = array();

		foreach ( array( self::clean( $utm_source ), self::clean( $utm_content ) ) as $value ) {
			if ( '' === $value || self::contains_word( $source, $value ) || in_array( mb_strtolower( $value ), array_map( 'mb_strtolower', $extra ), true ) ) {
				continue;
			}
			$extra[] = $value;
		}

		if ( ! $extra ) {
			return mb_substr( $source, 0, self::MAX_SOURCE );
		}

		$suffix = implode( ' / ', $extra );
		if ( '' === $source ) {
			return $suffix;
		}

		$room   = self::MAX_SOURCE - mb_strlen( $suffix ) - 3;
		$source = trim( mb_substr( $source, 0, max( 0, $room ) ) );

		return '' === $source ? $suffix : $source . ' / ' . $suffix;
	}

	/**
	 * Steht der Wert als eigenes Wort (oder Wortfolge) in der Herkunft?
	 *
	 * @param string $haystack Herkunft.
	 * @param string $needle   Bereinigter Wert.
	 * @return bool
	 */
	protected static function contains_word( $haystack, $needle ) {
		$normalize = function ( $text ) {
			$text = mb_strtolower( (string) $text );
			$text = (string) preg_replace( '/[^\p{L}\p{N}]+/u', ' ', $text );
			return ' ' . trim( $text ) . ' ';
		};

		$needle = trim( $normalize( $needle ) );
		if ( '' === $needle ) {
			return false;
		}

		return false !== mb_strpos( $normalize( $haystack ), ' ' . $needle . ' ' );
	}
}
