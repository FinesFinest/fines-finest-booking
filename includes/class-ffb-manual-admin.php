<?php
/**
 * Termin im Backend selbst eintragen (BP-75).
 *
 * @package FinesFinestBooking
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Formular fuer eigene Eintraege. Noch ohne Inhalt, kommt mit Paket 08 von Version 1.10.
 */
class FFBooking_Manual_Admin {

	/**
	 * Hooks registrieren. Laeuft auf plugins_loaded, nur wenn die Tabellen stehen.
	 */
	public static function init() {
	}
}
