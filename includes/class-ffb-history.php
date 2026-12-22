<?php
/**
 * Verlauf je Buchung: was wann passiert ist (BP-85).
 *
 * @package FinesFinestBooking
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Schreibt und liest die Tabelle ffbooking_history. Noch ohne Inhalt, kommt mit Paket 05 von Version 1.10.
 */
class FFBooking_History {

	/**
	 * Hooks registrieren. Laeuft auf plugins_loaded, nur wenn die Tabellen stehen.
	 */
	public static function init() {
	}
}
