<?php
/**
 * Buchung als Anfrage: annehmen, ablehnen, verfallen, zurueckziehen (BP-86).
 *
 * @package FinesFinestBooking
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Ablauf und Mails der Anfragen. Noch ohne Inhalt, kommt mit Paket 06 von Version 1.10.
 */
class FFBooking_Requests {

	/**
	 * Hooks registrieren. Laeuft auf plugins_loaded, nur wenn die Tabellen stehen.
	 */
	public static function init() {
	}
}
