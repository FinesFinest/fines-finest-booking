<?php
/**
 * Pruefrunde 1.9.1: Kurzname-Hinweise, Seitensuche ueber alle frueheren Kurznamen, Uebernahme eines
 * frueheren Kurznamens, Loeschen, Testmail und Rueckfall beim Absender, noscript-Adresse.
 *
 * @package FinesFinestBooking
 */

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/SlugAliasTest.php';
require_once ABSPATH . 'includes/class-ffb-admin.php';

/**
 * Ersatz-wpdb, bei dem das Loeschen scheitern kann.
 */
class FFBooking_Slug_Wpdb_191 extends FFBooking_Slug_Wpdb {

	public $delete_fails = false;

	public function delete( $table, $where, $where_format = null ) {
		if ( $this->delete_fails ) {
			return 0;
		}

		return parent::delete( $table, $where, $where_format );
	}
}

class Pruefrunde191Test extends TestCase {

	protected function setUp(): void {
		$GLOBALS['wpdb']                      = new FFBooking_Slug_Wpdb_191();
		$GLOBALS['ffbooking_test_options']    = array( 'admin_email' => 'fine@example.com' );
		$GLOBALS['ffbooking_test_transients'] = array();
		$GLOBALS['ffbooking_test_filters']    = array();
		$GLOBALS['ffbooking_test_mails']      = array();
		$GLOBALS['ffbooking_test_settings']   = array( 'from_email' => 'termine@example.com', 'from_name' => 'Studio' );
		unset( $GLOBALS['ffbooking_test_mail_fail'], $GLOBALS['ffbooking_test_mail_fail_from'], $GLOBALS['ffbooking_test_mail_rejected'] );
	}

	protected function tearDown(): void {
		unset( $GLOBALS['wpdb'], $GLOBALS['ffbooking_test_settings'], $GLOBALS['ffbooking_test_mail_fail_from'], $GLOBALS['ffbooking_test_mail_rejected'], $_GET['ffbooking_notice'] );
		$GLOBALS['ffbooking_test_options']    = array();
		$GLOBALS['ffbooking_test_transients'] = array();
		$GLOBALS['ffbooking_test_mails']      = array();
	}

	private function create( $title, $slug = '' ) {
		return FFBooking_Event_Types::save( array( 'title' => $title, 'slug' => $slug ) );
	}

	private function notice_html( $notice ) {
		$_GET['ffbooking_notice'] = $notice;
		$method                   = new ReflectionMethod( 'FFBooking_Admin', 'notices' );
		$method->setAccessible( true );
		ob_start();
		$method->invoke( null );

		return (string) ob_get_clean();
	}

	// Fund 2: gelb nur mit Seiten, sonst gruen.

	public function test_kurzname_geaendert_ohne_seiten_ist_erfolg() {
		$html = $this->notice_html( 'saved_slug' );
		$this->assertStringContainsString( 'notice-success', $html );
		$this->assertStringContainsString( 'No published page uses the old one.', $html );
	}

	public function test_kurzname_geaendert_mit_seiten_ist_hinweis_mit_links_und_shortcode() {
		set_transient(
			'ffbooking_admin_error',
			array(
				'pages'     => array(
					array( 'id' => 12, 'title' => 'Termin <buchen>' ),
					array( 'id' => 0, 'title' => 'Ohne ID' ),
				),
				'shortcode' => 'neu',
				'notes'     => array( 'Erinnerung <b>angepasst</b>.' ),
			),
			60
		);
		$html = $this->notice_html( 'saved_slug_pages' );

		$this->assertStringContainsString( 'notice-warning', $html );
		$this->assertStringContainsString( 'Pages with the old shortcode keep working.', $html );
		$this->assertStringContainsString( '<a href="https://example.com/wp-admin/post.php?post=12&action=edit">Termin &lt;buchen&gt;</a>', $html );
		$this->assertStringContainsString( ', Ohne ID.', $html );
		$this->assertStringContainsString( 'New shortcode: <code>[ffbooking event="neu"]</code>', $html );
		$this->assertStringContainsString( 'Erinnerung &lt;b&gt;angepasst&lt;/b&gt;.', $html );
		$this->assertStringNotContainsString( '<code>Termin', $html, 'Seitenliste nicht in code.' );
		$this->assertFalse( get_transient( 'ffbooking_admin_error' ) );
	}

	public function test_text_als_detail_bleibt_wie_bisher() {
		set_transient( 'ffbooking_admin_error', 'Fehler <x>', 60 );
		$html = $this->notice_html( 'error' );
		$this->assertStringContainsString( ' <code>Fehler &lt;x&gt;</code>', $html );
	}

	// Fund 4: Seitensuche ueber den bisherigen und alle frueheren Kurznamen.

	public function test_seitensuche_ueber_mehrere_kurznamen() {
		$GLOBALS['wpdb']->meta_rows = array(
			array( 'ID' => 1, 'post_title' => 'Seite A', 'content' => '[ffbooking event="a"]' ),
			array( 'ID' => 2, 'post_title' => 'Seite B', 'content' => '[ffbooking event="b"]' ),
			array( 'ID' => 3, 'post_title' => 'Seite C', 'content' => '[ffbooking event="c"]' ),
			array( 'ID' => 4, 'post_title' => 'Seite AB', 'content' => '[ffbooking events="a,b"]' ),
		);

		$this->assertSame(
			array(
				array( 'id' => 1, 'title' => 'Seite A' ),
				array( 'id' => 4, 'title' => 'Seite AB' ),
				array( 'id' => 2, 'title' => 'Seite B' ),
			),
			FFBooking_Event_Types::pages_using_slugs( array( 'a', 'b', 'a' ) )
		);
		$this->assertSame( array(), FFBooking_Event_Types::pages_using_slugs( array( '', ' ' ) ) );
	}

	public function test_seitensuche_ueber_mehrere_kurznamen_hoechstens_zehn() {
		$rows = array();
		for ( $i = 1; $i <= 8; $i++ ) {
			$rows[] = array( 'ID' => $i, 'post_title' => 'A' . $i, 'content' => '[ffbooking event="a"]' );
			$rows[] = array( 'ID' => 100 + $i, 'post_title' => 'B' . $i, 'content' => '[ffbooking event="b"]' );
		}
		$GLOBALS['wpdb']->meta_rows = $rows;

		$this->assertCount( 10, FFBooking_Event_Types::pages_using_slugs( array( 'a', 'b' ) ) );
	}

	// Fund 6: Uebernahme eines frueheren Kurznamens eines anderen Termintyps.

	public function test_uebernahme_beim_bearbeiten_wird_gemeldet() {
		$eins = $this->create( 'Erstgespraech', 'a' );
		FFBooking_Event_Types::save( array( 'title' => 'Erstgespraech', 'slug' => 'a2' ), $eins );
		$zwei = $this->create( 'Coaching', 'b' );
		$this->assertNull( FFBooking_Event_Types::taken_alias() );

		FFBooking_Event_Types::save( array( 'title' => 'Coaching', 'slug' => 'a' ), $zwei );
		$this->assertSame( array( 'slug' => 'a', 'from' => $eins ), FFBooking_Event_Types::taken_alias() );

		// Naechstes Speichern ohne Uebernahme setzt zurueck.
		FFBooking_Event_Types::save( array( 'title' => 'Coaching', 'slug' => 'a' ), $zwei );
		$this->assertNull( FFBooking_Event_Types::taken_alias() );
	}

	public function test_uebernahme_beim_anlegen_wird_gemeldet() {
		$eins = $this->create( 'Erstgespraech', 'a' );
		FFBooking_Event_Types::save( array( 'title' => 'Erstgespraech', 'slug' => 'a2' ), $eins );
		$this->create( 'Neu', 'a' );

		$this->assertSame( array( 'slug' => 'a', 'from' => $eins ), FFBooking_Event_Types::taken_alias() );
	}

	public function test_rueckkehr_zum_eigenen_frueheren_kurznamen_ist_keine_uebernahme() {
		$id = $this->create( 'Erstgespraech', 'a' );
		FFBooking_Event_Types::save( array( 'title' => 'Erstgespraech', 'slug' => 'b' ), $id );
		FFBooking_Event_Types::save( array( 'title' => 'Erstgespraech', 'slug' => 'a' ), $id );

		$this->assertNull( FFBooking_Event_Types::taken_alias() );
	}

	public function test_uebernahme_hinweis_nennt_kurznamen_und_anderen_termintyp() {
		$this->assertSame(
			'Saved. Pages with the shortcode "a" now show this appointment type. Before, they showed "Erstgespraech".',
			FFBooking_Admin::taken_alias_text( 'a', 'Erstgespraech' )
		);

		set_transient( 'ffbooking_admin_error', array( 'message' => FFBooking_Admin::taken_alias_text( 'a', 'Erst <x>' ) ), 60 );
		$html = $this->notice_html( 'saved_slug_taken' );
		$this->assertStringContainsString( 'notice-warning', $html );
		$this->assertStringContainsString( 'Before, they showed &quot;Erst &lt;x&gt;&quot;.', $html );
		$this->assertStringNotContainsString( 'Saved.Saved', str_replace( ' ', '', $html ) );
	}

	// Fund 7: Aliase nur nach erfolgreichem Loeschen bereinigen.

	public function test_gescheitertes_loeschen_laesst_fruehere_kurznamen_stehen() {
		$id = $this->create( 'A', 'a' );
		FFBooking_Event_Types::save( array( 'title' => 'A', 'slug' => 'a2' ), $id );

		$GLOBALS['wpdb']->delete_fails = true;
		$this->assertFalse( FFBooking_Event_Types::delete( $id ) );
		$this->assertSame( array( 'a' => $id ), FFBooking_Event_Types::aliases() );

		$GLOBALS['wpdb']->delete_fails = false;
		$this->assertTrue( FFBooking_Event_Types::delete( $id ) );
		$this->assertSame( array(), FFBooking_Event_Types::aliases() );
	}

	// Fund 8: Testmail mit dem Absender der Benachrichtigungen.

	public function test_testmail_nutzt_absender_fuer_benachrichtigungen() {
		$GLOBALS['ffbooking_test_settings']['notify_from_email'] = 'meldung@example.com';

		$this->assertTrue( FFBooking_Mailer::send_test( 'fine@example.com' ) );
		$mail = end( $GLOBALS['ffbooking_test_mails'] );
		$this->assertContains( 'From: Studio <meldung@example.com>', $mail['headers'] );
		$this->assertStringContainsString( 'meldung@example.com', $mail['body'] );
		$this->assertStringNotContainsString( 'termine@example.com', $mail['body'] );
		$this->assertSame( 'notify', FFBooking_Mailer::last_dispatch()['route'] );
	}

	public function test_testmail_ohne_eigenen_absender_geht_mit_standard_raus() {
		$this->assertTrue( FFBooking_Mailer::send_test( 'fine@example.com' ) );
		$mail = end( $GLOBALS['ffbooking_test_mails'] );
		$this->assertContains( 'From: Studio <termine@example.com>', $mail['headers'] );
		$this->assertSame( 'standard', FFBooking_Mailer::last_dispatch()['route'] );

		$GLOBALS['ffbooking_test_settings']['notify_from_email'] = 'kaputt';
		FFBooking_Mailer::send_test( 'fine@example.com' );
		$mail = end( $GLOBALS['ffbooking_test_mails'] );
		$this->assertContains( 'From: Studio <termine@example.com>', $mail['headers'] );
		$this->assertStringNotContainsString( 'kaputt', $mail['body'] );
	}

	// Fund 9: Rueckfall auf den normalen Absender.

	public function test_abgelehnter_eigener_absender_geht_mit_standard_raus_reply_to_bleibt() {
		$GLOBALS['ffbooking_test_settings']['notify_from_email'] = 'meldung@example.com';
		$GLOBALS['ffbooking_test_mail_fail_from']                = 'meldung@example.com';

		$headers = FFBooking_Mailer::headers_reply_to( array( 'name' => 'Sophie', 'email' => 'sophie@example.com' ), true );
		$this->assertTrue( FFBooking_Mailer::dispatch( 'fine@example.com', 'Neue Buchung', '<p>x</p>', array(), $headers ) );

		$this->assertCount( 1, $GLOBALS['ffbooking_test_mail_rejected'] );
		$this->assertCount( 1, $GLOBALS['ffbooking_test_mails'] );
		$mail = $GLOBALS['ffbooking_test_mails'][0];
		$this->assertContains( 'From: Studio <termine@example.com>', $mail['headers'] );
		$this->assertContains( 'Reply-To: Sophie <sophie@example.com>', $mail['headers'] );
		$this->assertContains( 'Content-Type: text/html; charset=UTF-8', $mail['headers'] );
	}

	public function test_rueckfall_greift_auch_bei_from_zeile_ohne_namen() {
		$GLOBALS['ffbooking_test_settings']['notify_from_email'] = 'meldung@example.com';
		$GLOBALS['ffbooking_test_mail_fail_from']                = 'meldung@example.com';

		// From-Zeile ohne Namen und ohne spitze Klammern, wie bei leerem Absendernamen und Website-Titel.
		$headers = array( 'Content-Type: text/html; charset=UTF-8', 'From: meldung@example.com' );
		$this->assertTrue( FFBooking_Mailer::dispatch( 'fine@example.com', 'Neue Buchung', '<p>x</p>', array(), $headers ) );

		$this->assertCount( 1, $GLOBALS['ffbooking_test_mail_rejected'] );
		$this->assertContains( 'From: Studio <termine@example.com>', $GLOBALS['ffbooking_test_mails'][0]['headers'] );
	}

	public function test_kein_zweiter_versuch_ohne_eigenen_absender_oder_bei_mails_an_kundin() {
		// Ohne eigenen Absender: genau ein Versuch.
		$GLOBALS['ffbooking_test_mail_fail'] = true;
		$this->assertFalse( FFBooking_Mailer::dispatch( 'fine@example.com', 'x', '<p>x</p>' ) );
		unset( $GLOBALS['ffbooking_test_mail_fail'] );

		// Mail an die Kundin mit Standard-Absender scheitert: kein Rueckfall, nichts geht raus.
		$GLOBALS['ffbooking_test_settings']['notify_from_email'] = 'meldung@example.com';
		$GLOBALS['ffbooking_test_mail_fail_from']                = 'termine@example.com';
		$this->assertFalse( FFBooking_Mailer::dispatch( 'sophie@example.com', 'x', '<p>x</p>' ) );
		$this->assertCount( 1, $GLOBALS['ffbooking_test_mail_rejected'] );
		$this->assertSame( array(), $GLOBALS['ffbooking_test_mails'] );
	}

	public function test_beide_absender_scheitern_ergibt_false() {
		$GLOBALS['ffbooking_test_settings']['notify_from_email'] = 'meldung@example.com';
		$GLOBALS['ffbooking_test_mail_fail_from']                = '@example.com';

		$this->assertFalse( FFBooking_Mailer::dispatch( 'fine@example.com', 'x', '<p>x</p>', array(), FFBooking_Mailer::headers_notify() ) );
		$this->assertCount( 2, $GLOBALS['ffbooking_test_mail_rejected'] );
	}

	// Fund 13: noscript nimmt die geprufte Kontaktadresse.

	public function test_noscript_mit_ungueltiger_benachrichtigungsadresse_nimmt_den_absender() {
		$GLOBALS['ffbooking_test_settings']['notify_email'] = 'keine-adresse';

		$method = new ReflectionMethod( 'FFBooking_Shortcode', 'render_widget' );
		$method->setAccessible( true );
		$html = (string) $method->invoke( null, array( 'slug' => 'erstgespraech', 'active' => 1 ), 45, 'test' );

		$this->assertStringContainsString( 'mailto:termine@example.com', $html );
		$this->assertStringNotContainsString( 'keine-adresse', $html );
	}
}
