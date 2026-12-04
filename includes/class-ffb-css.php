<?php
/**
 * CSS-sichere Werte aus den Einstellungen.
 *
 * Farben und Schriften landen in Stilregeln und Mails. Darum kommt nur an, was in
 * einen Farb- oder Schriftwert gehoert. Alles andere faellt weg, schon beim Speichern
 * und noch einmal beim Ausgeben.
 *
 * @package FinesFinestBooking
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Prueft Farben und Schriftlisten.
 */
class FFBooking_Css {

	/**
	 * Mehr als so viele Schriften in einer Liste braucht niemand.
	 */
	const MAX_FAMILIES = 8;

	/**
	 * Schriftliste fuer font-family.
	 *
	 * Erlaubt sind Buchstaben, Ziffern, Leerzeichen, Bindestrich und Unterstrich in jedem
	 * Schriftnamen, dazu ein einzelnes var(--name) fuer eine CSS-Variable des Themes. Namen mit
	 * Leerzeichen oder einer Ziffer am Anfang bekommen Anfuehrungszeichen. Bleibt nichts
	 * Brauchbares uebrig, gilt inherit.
	 *
	 * @param mixed $value Eingabe aus den Einstellungen.
	 * @return string
	 */
	public static function font( $value ) {
		$value = trim( (string) $value );
		if ( function_exists( 'mb_substr' ) ) {
			$value = mb_substr( $value, 0, 200, 'UTF-8' );
		} else {
			$value = substr( $value, 0, 200 );
		}

		if ( '' === $value || 0 === strcasecmp( $value, 'inherit' ) ) {
			return 'inherit';
		}

		$families = array();

		foreach ( explode( ',', $value ) as $part ) {
			if ( preg_match( '/^\s*var\(\s*(--[A-Za-z0-9_-]+)\s*\)\s*$/', $part, $match ) ) {
				$families[] = 'var(' . $match[1] . ')';
				continue;
			}

			$name = preg_replace( '/[^\p{L}\p{N} _-]+/u', '', $part );
			if ( ! is_string( $name ) ) {
				continue; // Kein gueltiges UTF-8.
			}

			$name = trim( (string) preg_replace( '/\s+/u', ' ', $name ) );
			if ( '' === $name ) {
				continue;
			}

			if ( false !== strpos( $name, ' ' ) || preg_match( '/^\d/', $name ) ) {
				$name = '"' . $name . '"';
			}

			$families[] = $name;

			if ( count( $families ) >= self::MAX_FAMILIES ) {
				break;
			}
		}

		return $families ? implode( ', ', $families ) : 'inherit';
	}

	/**
	 * Farbe als Hex-Wert.
	 *
	 * @param mixed  $value    Eingabe aus den Einstellungen.
	 * @param string $fallback Ersatz, wenn die Eingabe keine Hex-Farbe ist.
	 * @return string
	 */
	public static function color( $value, $fallback ) {
		$color = sanitize_hex_color( (string) $value );

		return $color ? $color : $fallback;
	}

	/**
	 * Lesbare Schriftfarbe auf einer Flaeche, etwa auf dem Buchungsknopf.
	 *
	 * Gewaehlt wird die Farbe mit dem hoeheren Kontrast nach WCAG: Weiss auf
	 * dunklen und kraeftigen Farben, fast Schwarz auf hellen wie Tuerkis oder Gelb.
	 *
	 * @param string $background Hex-Farbe der Flaeche.
	 * @return string #ffffff oder #111111.
	 */
	public static function on_color( $background ) {
		$hell   = '#ffffff';
		$dunkel = '#111111';

		$lum = self::luminance( $background );
		if ( null === $lum ) {
			return $hell;
		}

		$kontrast_hell   = 1.05 / ( $lum + 0.05 );
		$kontrast_dunkel = ( $lum + 0.05 ) / ( self::luminance( $dunkel ) + 0.05 );

		return $kontrast_hell >= $kontrast_dunkel ? $hell : $dunkel;
	}

	/**
	 * Relative Leuchtdichte einer Hex-Farbe nach WCAG 2.
	 *
	 * @param string $hex Farbe wie #ff1493 oder #fff.
	 * @return float|null Null, wenn es keine Hex-Farbe ist.
	 */
	public static function luminance( $hex ) {
		$hex = ltrim( trim( (string) $hex ), '#' );
		if ( 3 === strlen( $hex ) ) {
			$hex = $hex[0] . $hex[0] . $hex[1] . $hex[1] . $hex[2] . $hex[2];
		}
		if ( ! preg_match( '/^[0-9a-fA-F]{6}$/', $hex ) ) {
			return null;
		}

		$kanal = array();
		foreach ( array( 0, 2, 4 ) as $start ) {
			$c       = hexdec( substr( $hex, $start, 2 ) ) / 255;
			$kanal[] = $c <= 0.03928 ? $c / 12.92 : pow( ( $c + 0.055 ) / 1.055, 2.4 );
		}

		return 0.2126 * $kanal[0] + 0.7152 * $kanal[1] + 0.0722 * $kanal[2];
	}
}
