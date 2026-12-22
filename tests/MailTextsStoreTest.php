<?php
/**
 * Tests fuer Standardtexte, eigene Texte und den Haken "Diese E-Mail verschicken".
 *
 * @package FinesFinestBooking
 */

use PHPUnit\Framework\TestCase;

class MailTextsStoreTest extends TestCase {

	protected function setUp(): void {
		$GLOBALS['ffbooking_test_options'] = array();
	}

	protected function tearDown(): void {
		$GLOBALS['ffbooking_test_options'] = array();
	}

	/**
	 * Termintyp mit abweichenden Texten.
	 *
	 * @param array  $texts    Abweichungen.
	 * @param string $language Sprache der Mails.
	 * @return array
	 */
	protected function event( $texts = array(), $language = '' ) {
		return PlaceholdersTest::event(
			array(
				'mail_texts'    => $texts,
				'mail_language' => $language,
			)
		);
	}

	/**
	 * Zwoelf Mails (seit 1.10 fuenf fuer Anfragen), jede mit Betreff und Ueberschrift ab Werk. Der Absage-Link steckt nicht im Text, sondern im festen Teil.
	 */
	public function test_alle_mails_mit_standardtexten() {
		$this->assertSame( array( 'confirmation', 'reminder', 'rescheduled', 'cancellation', 'followup', 'request_received', 'request_declined', 'request_expired', 'operator_new', 'operator_rescheduled', 'operator_cancellation', 'operator_request', 'operator_withdrawn' ), FFBooking_Mail_Texts::keys() );

		foreach ( FFBooking_Mail_Texts::keys() as $key ) {
			$d = FFBooking_Mail_Texts::defaults( $key );
			$this->assertSame( array( 'subject', 'heading', 'intro', 'outro' ), array_keys( $d ), $key );
			$this->assertNotSame( '', $d['subject'], $key );
			$this->assertNotSame( '', $d['heading'], $key );
			$this->assertSame( array(), FFBooking_Placeholders::unknown( implode( ' ', $d ), $key ), 'Standardtexte nutzen nur Platzhalter, die ' . $key . ' kennt.' );
		}

		$this->assertStringContainsString( '{wann}', FFBooking_Mail_Texts::defaults( 'reminder' )['intro'] );
	}

	/**
	 * Ohne Eintrag gelten die Standardtexte.
	 */
	public function test_ohne_eigene_texte_standard() {
		$this->assertSame( FFBooking_Mail_Texts::defaults( 'confirmation' ), FFBooking_Mail_Texts::get( 'confirmation', $this->event() ) );
		$this->assertFalse( FFBooking_Mail_Texts::has_custom_global() );
	}

	/**
	 * Global vor Standard, Termintyp vor global. Leere Felder fallen auf die naechste Stufe zurueck.
	 */
	public function test_reihenfolge_termintyp_global_standard() {
		FFBooking_Mail_Texts::save_global(
			array(
				'confirmation' => array(
					'subject' => 'Global: {termintyp}',
					'intro'   => 'Hallo global',
					'outro'   => '',
				),
			)
		);

		$global = FFBooking_Mail_Texts::get( 'confirmation', $this->event() );
		$this->assertSame( 'Global: {termintyp}', $global['subject'] );
		$this->assertSame( 'Hallo global', $global['intro'] );
		$this->assertSame( FFBooking_Mail_Texts::defaults( 'confirmation' )['outro'], $global['outro'], 'Leer heisst Standard.' );
		$this->assertTrue( FFBooking_Mail_Texts::has_custom_global() );

		$eigen = FFBooking_Mail_Texts::get( 'confirmation', $this->event( array( 'confirmation' => array( 'intro' => 'Hallo Termintyp' ) ) ) );
		$this->assertSame( 'Global: {termintyp}', $eigen['subject'] );
		$this->assertSame( 'Hallo Termintyp', $eigen['intro'] );

		$json = FFBooking_Mail_Texts::get( 'confirmation', $this->event( '{"confirmation":{"subject":"Aus JSON"}}' ) );
		$this->assertSame( 'Aus JSON', $json['subject'], 'mail_texts darf auch als JSON-Text kommen.' );
	}

	/**
	 * Ein Termintyp in anderer Sprache als die Website bekommt keine globalen eigenen Texte.
	 */
	public function test_andere_sprache_ohne_globale_texte() {
		$GLOBALS['ffbooking_test_options']['WPLANG'] = 'de_DE';
		FFBooking_Mail_Texts::save_global( array( 'confirmation' => array( 'subject' => 'Deutsch global' ) ) );

		$this->assertSame( 'Deutsch global', FFBooking_Mail_Texts::get( 'confirmation', $this->event( array(), 'de_DE' ) )['subject'], 'Gleiche Sprache wie die Website.' );
		$this->assertSame( 'Deutsch global', FFBooking_Mail_Texts::get( 'confirmation', $this->event() )['subject'], 'Wie die Website.' );

		$englisch = FFBooking_Mail_Texts::get( 'confirmation', $this->event( array( 'confirmation' => array( 'heading' => 'Booked!' ) ), 'en_US' ) );
		$this->assertSame( FFBooking_Mail_Texts::defaults( 'confirmation' )['subject'], $englisch['subject'] );
		$this->assertSame( 'Booked!', $englisch['heading'], 'Eigene Texte des Termintyps gelten trotzdem.' );
	}

	/**
	 * Bestaetigung, Verschoben und Absage an die Endkund*in lassen sich nicht abschalten.
	 * Die anderen folgen global, beim Termintyp "an" oder "aus" geht vor.
	 */
	public function test_verschicken_in_drei_stufen() {
		foreach ( array( 'confirmation', 'rescheduled', 'cancellation' ) as $key ) {
			FFBooking_Mail_Texts::save_global( array( $key => array( 'send' => 0 ) ) );
			$this->assertTrue( FFBooking_Mail_Texts::enabled( $key, $this->event( array( $key => array( 'send' => 'off' ) ) ) ), $key );
		}

		$this->assertTrue( FFBooking_Mail_Texts::enabled( 'reminder', $this->event() ), 'Ab Werk an.' );

		FFBooking_Mail_Texts::save_global( array( 'reminder' => array( 'send' => 0 ) ) );
		$this->assertFalse( FFBooking_Mail_Texts::enabled( 'reminder', $this->event() ), 'Global aus.' );
		$this->assertFalse( FFBooking_Mail_Texts::enabled( 'reminder', $this->event( array( 'reminder' => array( 'send' => '' ) ) ) ), 'Termintyp wie global.' );
		$this->assertTrue( FFBooking_Mail_Texts::enabled( 'reminder', $this->event( array( 'reminder' => array( 'send' => 'on' ) ) ) ), 'Termintyp an schlaegt global aus.' );

		FFBooking_Mail_Texts::save_global( array( 'reminder' => array( 'send' => 1 ) ) );
		$this->assertFalse( FFBooking_Mail_Texts::enabled( 'reminder', $this->event( array( 'reminder' => array( 'send' => 'off' ) ) ) ), 'Termintyp aus schlaegt global an.' );
	}

	/**
	 * Saeubern: unbekannte Mails und Felder fallen weg, Betreff wird eine Zeile ohne HTML, send wird eindeutig.
	 */
	public function test_saeubern() {
		$clean = FFBooking_Mail_Texts::sanitize(
			array(
				'confirmation' => array(
					'subject' => "Zeile 1\r\nBcc: x@example.com <b>fett</b>",
					'heading' => array( 'kein Text' ),
					'intro'   => "Absatz 1\r\n\r\nAbsatz 2",
					'extra'   => 'weg',
					'send'    => 0,
				),
				'reminder'     => array( 'send' => 'vielleicht' ),
				'unbekannt'    => array( 'subject' => 'weg' ),
			),
			true
		);

		$this->assertSame( array( 'confirmation', 'reminder' ), array_keys( $clean ) );
		$this->assertSame( 'Zeile 1 Bcc: x@example.com fett', $clean['confirmation']['subject'] );
		$this->assertArrayNotHasKey( 'heading', $clean['confirmation'] );
		$this->assertArrayNotHasKey( 'extra', $clean['confirmation'] );
		$this->assertArrayNotHasKey( 'send', $clean['confirmation'], 'Die Bestaetigung laesst sich nicht abschalten.' );
		$this->assertSame( "Absatz 1\n\nAbsatz 2", $clean['confirmation']['intro'] );
		$this->assertSame( '', $clean['reminder']['send'], 'Unbekannter Wert heisst beim Termintyp: wie global.' );

		$global = FFBooking_Mail_Texts::sanitize( array( 'reminder' => array( 'send' => '0' ) ), false );
		$this->assertFalse( $global['reminder']['send'] );
	}

	/**
	 * Die Filterliste fuer Nutzertexte ist schmal: kein style, keine class, keine Tabellen.
	 */
	public function test_schmale_filterliste() {
		$allowed = FFBooking_Mail_Texts::allowed_user_html();

		$this->assertSame( array( 'p', 'br', 'strong', 'em', 'a' ), array_keys( $allowed ) );
		$this->assertSame( array( 'href' => true ), $allowed['a'] );
		foreach ( $allowed as $tag => $attributes ) {
			$this->assertArrayNotHasKey( 'style', $attributes, $tag );
			$this->assertArrayNotHasKey( 'class', $attributes, $tag );
		}
	}

	/**
	 * Gespeichert werden nur Abweichungen. Beim Termintyp als JSON fuer die Spalte mail_texts.
	 */
	public function test_nur_abweichungen_speichern() {
		$saved = FFBooking_Mail_Texts::save_global(
			array(
				'confirmation' => array(
					'subject' => '',
					'intro'   => '',
				),
				'reminder'     => array(
					'subject' => 'Bis gleich',
					'send'    => 1,
				),
			)
		);

		$this->assertSame( array( 'reminder' => array( 'subject' => 'Bis gleich', 'send' => true ) ), $saved );
		$this->assertSame( $saved, $GLOBALS['ffbooking_test_options']['ffbooking_mail_texts'] );

		$this->assertSame( '{}', FFBooking_Mail_Texts::encode_event( array( 'confirmation' => array( 'subject' => '' ) ) ) );
		$this->assertSame( '{"reminder":{"send":"off"}}', FFBooking_Mail_Texts::encode_event( array( 'reminder' => array( 'send' => 'off' ) ) ) );
	}

	/**
	 * Leerzeile heisst neuer Absatz, ein einfacher Umbruch wird zu br. Fertige Absaetze bleiben.
	 */
	public function test_absaetze() {
		$this->assertSame( '<p>Hallo Sophie,</p><p>Zeile 1<br>Zeile 2</p>', FFBooking_Mail_Texts::paragraphs( "Hallo Sophie,\n\nZeile 1\nZeile 2" ) );
		$this->assertSame( '<p>Schon fertig</p>', FFBooking_Mail_Texts::paragraphs( '<p>Schon fertig</p>' ) );
		$this->assertSame( '<p style="margin:0;">A</p>', FFBooking_Mail_Texts::paragraphs( 'A', 'margin:0;' ) );
		$this->assertSame( '', FFBooking_Mail_Texts::paragraphs( "  \n " ) );
	}
}
