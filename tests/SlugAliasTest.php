<?php
/**
 * BP-36: Alte Slugs bleiben nach einer Umbenennung gueltig.
 *
 * @package FinesFinestBooking
 */

use PHPUnit\Framework\TestCase;

/**
 * Ersatz-wpdb mit einer kleinen Termintyp-Tabelle im Speicher.
 */
class FFBooking_Slug_Wpdb extends FFBooking_Fake_Wpdb {

	/**
	 * Zeilen nach ID.
	 *
	 * @var array
	 */
	public $types = array();

	public $posts = 'wp_posts';

	public $post_rows = array();

	public $postmeta = 'wp_postmeta';

	public $meta_rows = array();

	public function get_row( $query, $output = null ) {
		$this->queries[] = $query;
		if ( preg_match( "/WHERE slug = '([^']*)'/", $query, $m ) ) {
			foreach ( $this->types as $row ) {
				if ( $row['slug'] === $m[1] ) {
					return $row;
				}
			}
			return null;
		}
		if ( preg_match( "/WHERE id = '(\d+)'/", $query, $m ) ) {
			return $this->types[ (int) $m[1] ] ?? null;
		}

		return null;
	}

	public function get_results( $query, $output = null ) {
		$this->queries[] = $query;

		return false !== strpos( $query, $this->postmeta ) ? $this->meta_rows : $this->post_rows;
	}

	public function update( $table, $data, $where, $format = null, $where_format = null ) {
		$id = (int) $where['id'];
		if ( isset( $this->types[ $id ] ) ) {
			$this->types[ $id ] = array_merge( $this->types[ $id ], $data );
		}

		return 1;
	}

	public function insert( $table, $data, $format = null ) {
		$this->insert_id                = count( $this->types ) ? max( array_keys( $this->types ) ) + 1 : 1;
		$this->types[ $this->insert_id ] = array_merge( array( 'id' => $this->insert_id ), $data );

		return 1;
	}

	public function delete( $table, $where, $where_format = null ) {
		unset( $this->types[ (int) $where['id'] ] );

		return 1;
	}

	public function get_var( $query ) {
		$this->queries[] = $query;
		if ( preg_match( "/WHERE slug = '([^']*)' AND id <> '(\d+)'/", $query, $m ) ) {
			foreach ( $this->types as $row ) {
				if ( $row['slug'] === $m[1] && (int) $row['id'] !== (int) $m[2] ) {
					return $row['id'];
				}
			}
		}

		return null;
	}
}

class SlugAliasTest extends TestCase {

	protected function setUp(): void {
		$GLOBALS['wpdb']                   = new FFBooking_Slug_Wpdb();
		$GLOBALS['ffbooking_test_options'] = array();
	}

	protected function tearDown(): void {
		unset( $GLOBALS['wpdb'] );
		$GLOBALS['ffbooking_test_options'] = array();
	}

	/**
	 * Legt einen Termintyp an und gibt die ID zurueck.
	 */
	private function create( $title, $slug = '' ) {
		return FFBooking_Event_Types::save( array( 'title' => $title, 'slug' => $slug ) );
	}

	public function test_neuer_termintyp_hat_keine_alten_slugs() {
		$id = $this->create( 'Impfung' );
		$this->assertSame( array(), FFBooking_Event_Types::aliases() );
		$this->assertSame( 'impfung', FFBooking_Event_Types::get( $id )['slug'] );
	}

	public function test_alter_slug_wird_nach_umbenennen_aufgeloest() {
		$id = $this->create( 'Impfung' );
		FFBooking_Event_Types::save( array( 'title' => 'Impfung', 'slug' => 'impftermin' ), $id );

		$this->assertSame( array( 'impfung' => $id ), FFBooking_Event_Types::aliases() );
		$this->assertSame( array( 'impfung' ), FFBooking_Event_Types::aliases_for( $id ) );
		$this->assertSame( $id, FFBooking_Event_Types::get_by_slug( 'impfung' )['id'] );
		$this->assertSame( 'impftermin', FFBooking_Event_Types::get_by_slug( 'impfung' )['slug'] );
		$this->assertSame( $id, FFBooking_Event_Types::get_by_slug( 'impftermin' )['id'] );
		$this->assertNull( FFBooking_Event_Types::get_by_slug( 'gibt-es-nicht' ) );
	}

	public function test_mehrfach_umbenennen_merkt_alle_alten_slugs() {
		$id = $this->create( 'Impfung' );
		FFBooking_Event_Types::save( array( 'title' => 'Impfung', 'slug' => 'b' ), $id );
		FFBooking_Event_Types::save( array( 'title' => 'Impfung', 'slug' => 'c' ), $id );

		$this->assertSame( array( 'impfung', 'b' ), FFBooking_Event_Types::aliases_for( $id ) );
		$this->assertSame( $id, FFBooking_Event_Types::get_by_slug( 'impfung' )['id'] );
		$this->assertSame( $id, FFBooking_Event_Types::get_by_slug( 'b' )['id'] );
	}

	public function test_speichern_ohne_slugwechsel_aendert_nichts() {
		$id = $this->create( 'Impfung' );
		FFBooking_Event_Types::save( array( 'title' => 'Impfung neu', 'slug' => 'impfung' ), $id );

		$this->assertSame( array(), FFBooking_Event_Types::aliases() );
		$this->assertArrayNotHasKey( 'ffbooking_slug_aliases', $GLOBALS['ffbooking_test_options'] );
	}

	public function test_rueckkehr_zum_alten_slug_loescht_den_merkeintrag() {
		$id = $this->create( 'Impfung' );
		FFBooking_Event_Types::save( array( 'title' => 'Impfung', 'slug' => 'b' ), $id );
		FFBooking_Event_Types::save( array( 'title' => 'Impfung', 'slug' => 'impfung' ), $id );

		$this->assertSame( array( 'b' ), FFBooking_Event_Types::aliases_for( $id ) );
		$this->assertSame( $id, FFBooking_Event_Types::get_by_slug( 'impfung' )['id'] );
	}

	public function test_aktueller_slug_verdraengt_nie_einen_alten() {
		// Termintyp 1 hiess "impfung" und heisst jetzt "b". Termintyp 2 bekommt "impfung" neu.
		$eins = $this->create( 'Impfung' );
		FFBooking_Event_Types::save( array( 'title' => 'Impfung', 'slug' => 'b' ), $eins );
		$zwei = $this->create( 'Impfung' );

		$this->assertSame( 'impfung', FFBooking_Event_Types::get( $zwei )['slug'] );
		$this->assertSame( $zwei, FFBooking_Event_Types::get_by_slug( 'impfung' )['id'], 'Der neue Besitzer gilt.' );
		$this->assertSame( array(), FFBooking_Event_Types::aliases_for( $eins ), 'Der Merkeintrag ist weg.' );
		$this->assertArrayNotHasKey( 'ffbooking_slug_aliases', $GLOBALS['ffbooking_test_options'] );
	}

	public function test_umbenennen_auf_alten_slug_eines_anderen_gibt_ihn_dem_neuen_besitzer() {
		$eins = $this->create( 'A', 'a' );
		FFBooking_Event_Types::save( array( 'title' => 'A', 'slug' => 'a2' ), $eins );
		$zwei = $this->create( 'B', 'b' );
		FFBooking_Event_Types::save( array( 'title' => 'B', 'slug' => 'a' ), $zwei );

		$this->assertSame( $zwei, FFBooking_Event_Types::get_by_slug( 'a' )['id'] );
		$this->assertSame( array(), FFBooking_Event_Types::aliases_for( $eins ) );
		$this->assertSame( array( 'b' ), FFBooking_Event_Types::aliases_for( $zwei ) );
	}

	public function test_loeschen_entfernt_nur_die_eigenen_merkeintraege() {
		$eins = $this->create( 'A', 'a' );
		FFBooking_Event_Types::save( array( 'title' => 'A', 'slug' => 'a2' ), $eins );
		$zwei = $this->create( 'B', 'b' );
		FFBooking_Event_Types::save( array( 'title' => 'B', 'slug' => 'b2' ), $zwei );

		FFBooking_Event_Types::delete( $eins );

		$this->assertSame( array( 'b' => $zwei ), FFBooking_Event_Types::aliases() );
		$this->assertNull( FFBooking_Event_Types::get_by_slug( 'a' ), 'Nichts zeigt mehr auf den geloeschten Termintyp.' );
		$this->assertSame( $zwei, FFBooking_Event_Types::get_by_slug( 'b' )['id'] );

		FFBooking_Event_Types::delete( $zwei );
		$this->assertArrayNotHasKey( 'ffbooking_slug_aliases', $GLOBALS['ffbooking_test_options'] );
	}

	public function test_merkeintrag_auf_geloeschten_termintyp_findet_nichts() {
		update_option( 'ffbooking_slug_aliases', array( 'alt' => 99 ) );
		$this->assertNull( FFBooking_Event_Types::get_by_slug( 'alt' ) );
	}

	public function test_kaputte_option_wird_ignoriert() {
		update_option( 'ffbooking_slug_aliases', 'quatsch' );
		$this->assertSame( array(), FFBooking_Event_Types::aliases() );
		update_option( 'ffbooking_slug_aliases', array( '' => 3, 'x' => 0, 'y' => '4' ) );
		$this->assertSame( array( 'y' => 4 ), FFBooking_Event_Types::aliases() );
	}

	public function test_shortcode_liste_nimmt_alte_slugs_an() {
		$id = $this->create( 'Impfung' );
		FFBooking_Event_Types::save( array( 'title' => 'Impfung', 'slug' => 'impftermin' ), $id );
		$aktiv = FFBooking_Event_Types::all( true );
		$aktiv = array(
			array( 'id' => $id, 'slug' => 'impftermin' ),
			array( 'id' => 77, 'slug' => 'nachsorge' ),
		);

		$out = FFBooking_Shortcode::filter_events( $aktiv, array( 'nachsorge', 'impfung' ) );
		$this->assertSame( array( 'nachsorge', 'impftermin' ), array_column( $out, 'slug' ) );

		// Alter und neuer Slug zusammen ergeben den Termintyp nur einmal.
		$out = FFBooking_Shortcode::filter_events( $aktiv, array( 'impfung', 'impftermin' ) );
		$this->assertSame( array( 'impftermin' ), array_column( $out, 'slug' ) );
	}

	public function test_shortcode_liste_alter_slug_hat_keinen_vorrang_vor_aktuellem() {
		update_option( 'ffbooking_slug_aliases', array( 'impfung' => 5 ) );
		$aktiv = array(
			array( 'id' => 5, 'slug' => 'b' ),
			array( 'id' => 6, 'slug' => 'impfung' ),
		);

		$out = FFBooking_Shortcode::filter_events( $aktiv, array( 'impfung' ) );
		$this->assertSame( array( 6 ), array_column( $out, 'id' ) );
	}

	public function test_shortcode_liste_alter_slug_eines_inaktiven_typs_faellt_weg() {
		update_option( 'ffbooking_slug_aliases', array( 'impfung' => 5 ) );
		$aktiv = array( array( 'id' => 6, 'slug' => 'nachsorge' ) );

		$this->assertSame( array(), FFBooking_Shortcode::filter_events( $aktiv, array( 'impfung' ) ) );
	}

	public function test_seitensuche_findet_nur_den_slug_im_shortcode() {
		$GLOBALS['wpdb']->post_rows = array(
			array( 'post_title' => 'Termin', 'content' => 'Text [ffbooking event="impfung"] Ende' ),
			array( 'post_title' => 'Liste', 'content' => "[ffbooking events='nachsorge, impfung' days=\"30\"]" ),
			array( 'post_title' => 'Nur Text', 'content' => '[ffbooking event="nachsorge"] Wir bieten Impfung an.' ),
			array( 'post_title' => 'Aehnlich', 'content' => '[ffbooking event="impfung-kinder"]' ),
			array( 'post_title' => '', 'content' => '[ffbooking event=impfung]' ),
		);

		$titel = FFBooking_Event_Types::pages_using_slug( 'impfung' );
		$this->assertSame( array( 'Termin', 'Liste', '(no title)' ), $titel );

		$sql = end( $GLOBALS['wpdb']->queries );
		$this->assertStringContainsString( "post_status = 'publish'", $sql );
		$this->assertSame( array(), FFBooking_Event_Types::pages_using_slug( '' ) );
	}

	public function test_seitensuche_findet_oxygen_daten_in_postmeta() {
		$GLOBALS['wpdb']->post_rows = array(
			array( 'ID' => 1, 'post_title' => 'Im Inhalt', 'content' => '[ffbooking event="impfung"]' ),
		);
		$GLOBALS['wpdb']->meta_rows = array(
			// Oxygen 4: JSON mit maskierten Anfuehrungszeichen.
			array( 'ID' => 2, 'post_title' => 'Oxygen JSON', 'content' => '{"children":[{"options":{"ct_content":"[ffbooking event=\"impfung\"]"}}]}' ),
			// Unicode-Maskierung.
			array( 'ID' => 3, 'post_title' => 'Oxygen Unicode', 'content' => '{"ct_content":"[ffbooking events=\u0022nachsorge,impfung\u0022]"}' ),
			// Aeltere Fassung: rohe Shortcodes.
			array( 'ID' => 4, 'post_title' => 'Vorlage', 'content' => '[ct_code_block][ffbooking event="impfung"][/ct_code_block]' ),
			// Anderer Termintyp und aehnlicher Slug.
			array( 'ID' => 5, 'post_title' => 'Andere', 'content' => '{"ct_content":"[ffbooking event=\"impfung-kinder\"]"}' ),
			// Doppelte ID (zweiter Meta-Schluessel derselben Seite) und Seite aus dem Inhalt.
			array( 'ID' => 2, 'post_title' => 'Oxygen JSON', 'content' => '[ffbooking event="impfung"]' ),
			array( 'ID' => 1, 'post_title' => 'Im Inhalt', 'content' => '[ffbooking event="impfung"]' ),
		);

		$this->assertSame( array( 'Im Inhalt', 'Oxygen JSON', 'Oxygen Unicode', 'Vorlage' ), FFBooking_Event_Types::pages_using_slug( 'impfung' ) );

		$sql = end( $GLOBALS['wpdb']->queries );
		$this->assertStringContainsString( 'wp_postmeta', $sql );
		$this->assertStringContainsString( '_ct_builder_json', $sql );
		$this->assertStringContainsString( 'ct_builder_shortcodes', $sql );
		$this->assertStringContainsString( 'ct_template', $sql );
		$this->assertStringContainsString( "post_status = 'publish'", $sql );
	}

	public function test_seitensuche_findet_alten_shortcode_namen() {
		$GLOBALS['wpdb']->post_rows = array();
		$GLOBALS['wpdb']->meta_rows = array(
			// Wie /heydu auf fines-finest.com: alter Name ff_booking in Oxygen-JSON.
			array( 'ID' => 76, 'post_title' => 'Hey DU', 'content' => '{"ct_content":"[ff_booking event=\"impfung\" quelle=\"Hey DU\"]"}' ),
			// Anderer Shortcode, der nur aehnlich heisst.
			array( 'ID' => 77, 'post_title' => 'Fremd', 'content' => '[ff_bookings event="impfung"]' ),
		);

		$this->assertSame( array( 'Hey DU' ), FFBooking_Event_Types::pages_using_slug( 'impfung' ) );
	}

	public function test_seitensuche_hoechstens_zehn_titel() {
		$rows = array();
		for ( $i = 1; $i <= 15; $i++ ) {
			$rows[] = array( 'ID' => $i, 'post_title' => 'Seite ' . $i, 'content' => '[ffbooking event="impfung"]' );
		}
		$GLOBALS['wpdb']->meta_rows = $rows;

		$this->assertCount( 10, FFBooking_Event_Types::pages_using_slug( 'impfung' ) );
	}
}
