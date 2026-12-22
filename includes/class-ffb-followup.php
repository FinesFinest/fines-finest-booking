<?php
/**
 * Mail nach dem Termin (BP-74).
 *
 * @package FinesFinestBooking
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Plant und verschickt die Mail nach dem Termin. Noch ohne Inhalt, kommt mit Paket 09 von Version 1.10.
 */
class FFBooking_Followup {

	/**
	 * Hooks registrieren. Laeuft auf plugins_loaded, nur wenn die Tabellen stehen.
	 */
	public static function init() {
	}
}
