<?php
/**
 * Version 1.10, Paket 10: Datenauskunft und Loeschung fuer die neuen Spalten, Textbaustein.
 *
 * @package FinesFinestBooking
 */

require_once __DIR__ . '/HistoryTest.php';
require_once ABSPATH . 'includes/class-ffb-privacy.php';

class Privacy110Test extends FFBooking_Nachpruefung_Test_Case {

	protected function setUp(): void {
		parent::setUp();
		$this->db        = new FFBooking_History_Wpdb();
		$GLOBALS['wpdb'] = $this->db;
		update_option( 'ffbooking_db_version', FFBOOKING_DB_VERSION );
		update_option( FFBooking_Install::REVISION_OPTION, FFBooking_Install::SCHEMA_REVISION );
		update_option( FFBooking_Google::OPTION, array() );
		unset( $GLOBALS['ffbooking_test_settings']['brevo_api_key'] );
	}

	/**
	 * Eine selbst eingetragene Buchung mit allen neuen Spalten.
	 */
	private function full_row( array $overrides = array() ) {
		return $this->row(
			array_merge(
				array(
					'email'          => 'maria@kundin.example',
					'answers'        => wp_json_encode(
						array(
							'Anliegen'                                              => 'Neue Website',
							FFBooking_Manual_Admin::NOTE_MARK . 'Internal note' => 'Ruft lieber abends an.',
						)
					),
					'consent_at'     => '',
					'created_by'     => '7',
					'hold_until'     => '2026-03-01 10:00:00',
					'confirmed_at'   => '2026-03-01 11:00:00',
					'followup_at'    => '2026-03-03 09:30:00',
					'followup_state' => 'open',
				),
				$overrides
			)
		);
	}

	private function export_values() {
		$data = FFBooking_Privacy::export( 'maria@kundin.example' )['data'][0]['data'];

		return array_column( $data, 'value', 'name' );
	}

	public function test_auskunft_nennt_die_neuen_spalten() {
		$this->type();
		$this->db->put( $this->full_row() );
		$values = $this->export_values();

		$this->assertSame( FFBooking_Mailer::format_datetime( '2026-03-01 10:00:00' ), $values['Time held for the request until'] );
		$this->assertSame( FFBooking_Mailer::format_datetime( '2026-03-01 11:00:00' ), $values['Confirmed on'] );
		$this->assertSame( 'the host', $values['Entered by'] );
		$this->assertSame( 'planned', $values['Email after the appointment'] );
		$this->assertSame( FFBooking_Mailer::format_datetime( '2026-03-03 09:30:00' ), $values['Planned time of the email after the appointment'] );
		$this->assertNotContains( '7', array_values( $values ), 'Nie die ID oder der Name des Benutzerkontos.' );
	}

	public function test_auskunft_laesst_leere_werte_weg() {
		$this->type();
		$this->db->put(
			$this->full_row(
				array(
					'created_by'     => '0',
					'hold_until'     => null,
					'confirmed_at'   => null,
					'followup_at'    => null,
					'followup_state' => '',
				)
			)
		);
		$values = $this->export_values();

		foreach ( array( 'Time held for the request until', 'Confirmed on', 'Entered by', 'Email after the appointment', 'Planned time of the email after the appointment', 'Consent given on' ) as $name ) {
			$this->assertArrayNotHasKey( $name, $values, $name );
		}
	}

	public function test_auskunft_zeigt_die_notiz_ohne_unsichtbares_zeichen() {
		$this->type();
		$this->db->put( $this->full_row() );
		$values = $this->export_values();

		$this->assertSame( 'Ruft lieber abends an.', $values['Internal note'] );
		$this->assertSame( 'Neue Website', $values['Anliegen'] );
		foreach ( array_keys( $values ) as $name ) {
			$this->assertStringNotContainsString( FFBooking_Manual_Admin::NOTE_MARK, $name );
		}
	}

	public function test_loeschung_nimmt_die_zeile_mit_allen_spalten_und_den_verlauf_mit() {
		$this->type();
		$this->db->put( $this->full_row() );
		FFBooking_History::record( 5, FFBooking_History::ADDED, FFBooking_History::ACTOR_OPERATOR );
		$this->assertNotEmpty( FFBooking_History::for_bookings( array( 5 ) ) );

		$result = FFBooking_Privacy::erase( 'maria@kundin.example' );

		$this->assertSame( 1, $result['items_removed'] );
		$this->assertArrayNotHasKey( 5, $this->db->rows );
		$this->assertEmpty( FFBooking_History::for_bookings( array( 5 ) ) );
	}

	public function test_textbaustein_nennt_verlauf_und_eigene_eintraege_immer() {
		$this->type();
		$text = FFBooking_Privacy::policy_text();

		$this->assertStringContainsString( 'This history contains no email texts', $text );
		$this->assertStringContainsString( 'I enter it myself', $text );
		$this->assertStringNotContainsString( 'confirm each booking myself', $text );
		$this->assertStringNotContainsString( 'After the appointment I may send', $text );
		$this->assertStringNotContainsString( 'Brevo', $text );
	}

	public function test_textbaustein_nennt_anfragen_und_mail_nach_dem_termin_wenn_genutzt() {
		$this->type(
			array(
				'requires_approval' => '1',
				'hold_hours'        => '48',
				'mail_texts'        => wp_json_encode( array( 'followup' => array( 'send' => 'on' ) ) ),
			)
		);
		$GLOBALS['ffbooking_test_settings']['brevo_api_key'] = 'xkeysib-test';
		$text = FFBooking_Privacy::policy_text();

		$this->assertStringContainsString( 'confirm each booking myself', $text );
		$this->assertStringContainsString( 'not stored as a contact with Brevo before that either', $text );
		$this->assertStringContainsString( 'After the appointment I may send', $text );
		$this->assertStringContainsString( 'only stored as a contact with Brevo if you agreed', $text );
	}
}
