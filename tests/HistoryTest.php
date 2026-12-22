<?php
/**
 * Version 1.10, BP-85: Verlauf je Buchung. Jedes Ereignis genau ein Eintrag, keine Angaben zur Person,
 * eine fehlende Tabelle haelt nichts auf, Loeschung und Auskunft erfassen den Verlauf.
 *
 * @package FinesFinestBooking
 */

require_once __DIR__ . '/support/NachpruefungRest.php';
require_once __DIR__ . '/support/MemoryWpdb.php';
require_once dirname( __DIR__ ) . '/includes/class-ffb-privacy.php';
require_once dirname( __DIR__ ) . '/includes/class-ffb-admin.php';

/**
 * Speicherdatenbank, die zusaetzlich die Tabelle des Verlaufs fuehrt.
 */
class FFBooking_History_Wpdb extends FFBooking_Memory_Wpdb {

	public $history = array();

	/**
	 * Fehlt die Tabelle des Verlaufs?
	 */
	public $missing = false;

	public function query( $query ) {
		if ( false === strpos( $query, 'ffbooking_history' ) ) {
			if ( preg_match( "/^DELETE FROM wp_ffbooking_bookings WHERE start_utc < '([^']+)'/", $query, $m ) ) {
				$this->queries[] = $query;
				$this->rows      = array_filter(
					$this->rows,
					static function ( $row ) use ( $m ) {
						return $row['start_utc'] >= $m[1];
					}
				);
				return 1;
			}
			return parent::query( $query );
		}
		$this->queries[] = $query;
		if ( $this->missing ) {
			$this->last_error = "Table 'wp_ffbooking_history' doesn't exist";
			return false;
		}
		if ( preg_match( "/^INSERT INTO .*SELECT id, '([^']*)', '([^']*)', '([^']*)', '([^']*)' FROM wp_ffbooking_bookings WHERE id = '?(\d+)'?$/s", $query, $m ) ) {
			if ( ! isset( $this->rows[ (int) $m[5] ] ) ) {
				return 0;
			}
			$this->history[] = array(
				'booking_id' => $m[5],
				'created_at' => $m[1],
				'event'      => $m[2],
				'actor'      => $m[3],
				'detail'     => $m[4],
			);
			return 1;
		}
		if ( preg_match( "/WHERE booking_id = '?(\d+)'?$/", $query, $m ) ) {
			return $this->drop(
				static function ( $row ) use ( $m ) {
					return $row['booking_id'] === $m[1];
				}
			);
		}
		if ( false !== strpos( $query, 'booking_id NOT IN' ) ) {
			$rows = $this->rows;
			return $this->drop(
				static function ( $row ) use ( $rows ) {
					return ! isset( $rows[ (int) $row['booking_id'] ] );
				}
			);
		}
		throw new LogicException( 'Unbekannte Abfrage: ' . $query );
	}

	public function get_results( $query, $output = null ) {
		if ( false !== strpos( $query, 'FROM wp_ffbooking_history' ) ) {
			$this->queries[] = $query;
			if ( $this->missing || ! preg_match( "/booking_id IN \\(([\\d,']+)\\)/", $query, $m ) ) {
				return array();
			}
			$ids = explode( ',', str_replace( "'", '', $m[1] ) );

			return array_values(
				array_filter(
					$this->history,
					static function ( $row ) use ( $ids ) {
						return in_array( $row['booking_id'], $ids, true );
					}
				)
			);
		}

		return parent::get_results( $query, $output );
	}

	public function delete( $table, $where, $where_format = null ) {
		parent::delete( $table, $where, $where_format );
		if ( isset( $where['email'] ) ) {
			$this->rows = array_filter(
				$this->rows,
				static function ( $row ) use ( $where ) {
					return $row['email'] !== $where['email'];
				}
			);
		}

		return 1;
	}

	private function drop( callable $match ) {
		$before        = count( $this->history );
		$this->history = array_values(
			array_filter(
				$this->history,
				static function ( $row ) use ( $match ) {
					return ! $match( $row );
				}
			)
		);

		return $before - count( $this->history );
	}
}

class HistoryTest extends FFBooking_Nachpruefung_Test_Case {

	protected function setUp(): void {
		parent::setUp();
		$this->db        = new FFBooking_History_Wpdb();
		$GLOBALS['wpdb'] = $this->db;
		$this->type();
		// Ohne Google und Brevo, wo ein Test sie nicht ausdruecklich braucht.
		update_option( FFBooking_Google::OPTION, array() );
		unset( $GLOBALS['ffbooking_test_settings']['brevo_api_key'] );
	}

	protected function tearDown(): void {
		unset( $GLOBALS['ffbooking_test_mail_fail'], $GLOBALS['ffbooking_test_upload_basedir'] );
		parent::tearDown();
	}

	private function create( array $args = array(), $days = 0 ) {
		return FFBooking_Bookings::create(
			$this->type(),
			$this->start()->modify( '+' . $days . ' days' ),
			array(
				'name'    => 'Maria Muster',
				'email'   => 'maria@kundin.example',
				'phone'   => '0151 2345678',
				'answers' => array(),
				'consent' => true,
			),
			$args
		);
	}

	/**
	 * Eintraege als "event actor", bei Mails mit Art und Weg.
	 */
	private function log( $id = null ) {
		$out = array();
		foreach ( $this->db->history as $row ) {
			if ( null !== $id && (int) $row['booking_id'] !== (int) $id ) {
				continue;
			}
			$detail = '' !== $row['detail'] ? json_decode( $row['detail'], true ) : array();
			$line   = trim( $row['event'] . ' ' . $row['actor'] . ' ' . ( isset( $detail['mail'] ) ? $detail['mail'] : '' ) . ' ' . ( isset( $detail['via'] ) ? $detail['via'] : '' ) . ( isset( $detail['op'] ) ? $detail['op'] : '' ) );
			$out[]  = preg_replace( '/ +/', ' ', $line );
		}

		return $out;
	}

	public function test_anlegen_je_ein_eintrag_nach_art() {
		$booked    = $this->create();
		$requested = $this->create( array( 'status' => 'pending' ), 1 );
		$added     = $this->create( array( 'created_by' => 3 ), 2 );

		$this->assertSame( array( 'booked person' ), $this->log( $booked ) );
		$this->assertSame( array( 'requested person' ), $this->log( $requested ) );
		$this->assertSame( array( 'added operator' ), $this->log( $added ) );

		$this->assertSame( 'ffbooking_taken', $this->create()->get_error_code() );
		$this->assertCount( 3, $this->db->history, 'Eine abgelehnte Buchung steht nirgends.' );
	}

	public function test_online_buchung_mit_beiden_mails() {
		$id      = $this->create();
		$booking = FFBooking_Bookings::get( $id );
		FFBooking_Bookings::complete( $booking, $this->type() );

		$this->assertSame(
			array( 'booked person', 'mail_sent plugin confirmation website', 'mail_sent plugin operator_new website' ),
			$this->log()
		);
	}

	public function test_zweimal_bestaetigen_und_zweimal_absagen() {
		$id = $this->create( array( 'status' => 'pending' ) );
		FFBooking_Bookings::confirm_pending( $id );
		FFBooking_Bookings::confirm_pending( $id );
		$this->assertSame( array( 'requested person', 'confirmed operator' ), $this->log() );

		$this->assertTrue( FFBooking_Bookings::cancel( $id, true, 'client' ) );
		$this->assertFalse( FFBooking_Bookings::cancel( $id, true, 'client' ) );
		$this->assertSame(
			array(
				'requested person',
				'confirmed operator',
				'cancelled person',
				'mail_sent plugin cancellation website',
				'mail_sent plugin operator_cancellation website',
			),
			$this->log()
		);
	}

	public function test_verschieben_mit_alter_und_neuer_zeit() {
		$id  = $this->create();
		$old = $this->db->rows[ $id ]['start_utc'];
		$new = $this->start()->modify( '+1 day' );
		FFBooking_Bookings::reschedule( FFBooking_Bookings::get( $id ), $this->type(), $new, array() );

		$moved = $this->db->history[1];
		$this->assertSame( 'moved', $moved['event'] );
		$this->assertSame( 'person', $moved['actor'] );
		$detail = json_decode( $moved['detail'], true );
		$this->assertSame( $old, $detail['from'] );
		$this->assertSame( $new->format( 'Y-m-d H:i:s' ), $detail['to'] );

		// Noch einmal dieselbe Zeit: kein zweiter Eintrag "verschoben".
		FFBooking_Bookings::reschedule( FFBooking_Bookings::get( $id ), $this->type(), $new, array() );
		$this->assertCount( 1, preg_grep( '/^moved/', $this->log() ) );
	}

	public function test_mail_gescheitert_nur_einmal_je_wiederholung() {
		$id                                  = $this->create();
		$GLOBALS['ffbooking_test_mail_fail'] = true;
		$booking                             = FFBooking_Bookings::get( $id );
		for ( $i = 0; $i < 3; $i++ ) {
			FFBooking_Mailer::send_reminder( $booking, $this->type() );
		}
		$this->assertSame( array( 'booked person', 'mail_failed plugin reminder website' ), $this->log() );

		// Die Betreiberin versucht es selbst: Jeder Versuch steht da.
		FFBooking_Mailer::send_confirmation( $booking, $this->type(), 'operator' );
		FFBooking_Mailer::send_confirmation( $booking, $this->type(), 'operator' );
		$this->assertCount( 2, preg_grep( '/^mail_failed operator confirmation/', $this->log() ) );

		unset( $GLOBALS['ffbooking_test_mail_fail'] );
		FFBooking_Mailer::send_reminder( $booking, $this->type() );
		$this->assertSame( 'mail_sent plugin reminder website', $this->log()[4] );
	}

	public function test_wege_eigene_adresse_ersatzweg_und_brevo() {
		$id      = $this->create();
		$booking = FFBooking_Bookings::get( $id );

		$GLOBALS['ffbooking_test_settings']['notify_from_email'] = 'booking@example.com';
		FFBooking_Mailer::send_notification( $booking, $this->type() );
		$GLOBALS['ffbooking_test_mail_fail_from'] = 'booking@example.com';
		FFBooking_Mailer::send_notification( $booking, $this->type() );
		unset( $GLOBALS['ffbooking_test_mail_fail_from'] );

		$GLOBALS['ffbooking_test_filters']['ffbooking_mail_transport'] = true;
		FFBooking_Mailer::send_confirmation( $booking, $this->type() );

		$this->assertSame(
			array(
				'booked person',
				'mail_sent plugin operator_new own',
				'mail_sent plugin operator_new fallback',
				'mail_sent plugin confirmation brevo',
			),
			$this->log()
		);
	}

	public function test_abgeschaltete_mail_und_testmail_schreiben_nichts() {
		$id    = $this->create();
		$event = $this->type( array( 'mail_texts' => json_encode( array( 'reminder' => array( 'send' => 'off' ) ) ) ) );
		$this->assertFalse( FFBooking_Mail_Texts::enabled( 'reminder', $event ) );
		FFBooking_Mailer::send_reminder( FFBooking_Bookings::get( $id ), $event );
		FFBooking_Mailer::send_test( 'fine@example.com' );

		$this->assertSame( array( 'booked person' ), $this->log() );
	}

	public function test_google_fehler_beim_anlegen_und_loeschen() {
		$this->connect();
		$id                                = $this->create();
		$GLOBALS['ffbooking_test_http']    = array( array( 500, array() ) );
		FFBooking_Bookings::complete( FFBooking_Bookings::get( $id ), $this->type(), array( 'mail_client' => false, 'mail_operator' => false ) );
		$this->assertSame( array( 'booked person', 'google_failed plugin create' ), $this->log() );

		$this->db->rows[ $id ]['google_event_id']  = 'ev1';
		$this->db->rows[ $id ]['google_before_id'] = 'ev2';
		$GLOBALS['ffbooking_test_http']            = array( array( 500, array() ), array( 500, array() ) );
		FFBooking_Bookings::cancel( $id, false, 'operator' );
		$this->assertSame(
			array( 'booked person', 'google_failed plugin create', 'cancelled operator', 'google_failed plugin delete' ),
			$this->log(),
			'Zwei Eintraege im Kalender, ein Eintrag im Verlauf.'
		);
	}

	public function test_ohne_tabelle_geht_die_buchung_durch_und_nichts_wird_ausgegeben() {
		$this->db->missing = true;
		$this->expectOutputString( '' );

		$id = $this->create();
		$this->assertSame( 1, $id );
		$payload = FFBooking_Bookings::complete( FFBooking_Bookings::get( $id ), $this->type() );
		$this->assertSame( 1, $payload['id'] );
		$this->assertCount( 2, $GLOBALS['ffbooking_test_mails'] );
		$this->assertSame( array(), FFBooking_History::for_bookings( array( $id ) ) );
		$this->assertTrue( FFBooking_Bookings::cancel( $id ) );
	}

	public function test_nur_gepruefte_angaben_werden_gespeichert() {
		$id = $this->create();
		FFBooking_History::record(
			$id,
			FFBooking_History::MAIL_FAILED,
			'Maria Muster',
			array(
				'mail'  => 'confirmation',
				'via'   => 'maria@kundin.example',
				'error' => '550 maria@kundin.example unknown',
				'from'  => 'Maria',
			)
		);
		FFBooking_History::record( $id, 'etwas anderes' );
		FFBooking_History::record( 99, FFBooking_History::BOOKED );

		$this->assertCount( 2, $this->db->history );
		$this->assertSame( '{"mail":"confirmation"}', $this->db->history[1]['detail'] );
		$this->assertSame( 'plugin', $this->db->history[1]['actor'] );
		$this->assertStringNotContainsString( 'maria', strtolower( json_encode( $this->db->history ) ) );
	}

	public function test_lesen_ist_eine_abfrage_fuer_viele_buchungen() {
		$a                 = $this->create();
		$b                 = $this->create( array(), 1 );
		$this->db->queries = array();

		$read = FFBooking_History::for_bookings( array( $a, $b, 99 ) );

		$this->assertCount( 1, $this->db->queries );
		$this->assertSame( array( $a, $b ), array_keys( $read ) );
		$this->assertSame( array(), FFBooking_History::for_bookings( array() ) );
	}

	public function test_taegliche_loeschung_nimmt_den_verlauf_mit() {
		$GLOBALS['ffbooking_test_upload_basedir'] = sys_get_temp_dir() . '/ffb-none';
		$old  = $this->create();
		$keep = $this->create( array(), 1 );

		$this->db->rows[ $old ]['start_utc'] = '2020-01-01 09:00:00';
		FFBooking_Cron::cleanup();

		$this->assertSame( array(), $this->log( $old ) );
		$this->assertSame( array( 'booked person' ), $this->log( $keep ) );
	}

	public function test_datenschutz_auskunft_und_loeschung() {
		$id = $this->create();
		FFBooking_History::record( $id, FFBooking_History::CANCELLED, FFBooking_History::ACTOR_OPERATOR );

		$export = FFBooking_Privacy::export( 'maria@kundin.example' );
		$lines  = array();
		foreach ( $export['data'][0]['data'] as $field ) {
			if ( 'History' === $field['name'] ) {
				$lines[] = $field['value'];
			}
		}
		$this->assertCount( 2, $lines );
		$this->assertStringContainsString( 'Booked (the person who booked)', $lines[0] );
		$this->assertStringContainsString( 'Cancelled (the host)', $lines[1] );

		FFBooking_Privacy::erase( 'maria@kundin.example' );
		$this->assertSame( array(), $this->db->history );
		$this->assertSame( array(), $this->db->rows );
	}

	public function test_alte_buchung_zeigt_was_bekannt_ist() {
		$row = array(
			'event_type_id'    => '1',
			'start_utc'        => '2026-12-10 09:00:00',
			'status'           => 'cancelled',
			'cancelled_by'     => 'operator',
			'created_at'       => '2026-11-01 08:00:00',
			'rescheduled_at'   => '2026-11-03 08:00:00',
			'rescheduled_from' => '{"start_utc":"2026-12-09 09:00:00","end_utc":"2026-12-09 09:30:00","event_type_id":1}',
		);

		$timeline = FFBooking_History::timeline( $row, array() );
		$this->assertFalse( $timeline['complete'] );
		$this->assertSame( array( 'booked', 'moved', 'cancelled' ), array_column( $timeline['entries'], 'event' ) );
		$this->assertSame( '', $timeline['entries'][2]['created_at'] );
		$this->assertSame( 'operator', $timeline['entries'][2]['actor'] );

		// Nach dem Update abgesagt: Der gespeicherte Eintrag ersetzt den ergaenzten.
		$stored   = array(
			array(
				'created_at' => '2026-12-01 08:00:00',
				'event'      => 'cancelled',
				'actor'      => 'operator',
				'detail'     => array(),
			),
		);
		$timeline = FFBooking_History::timeline( $row, $stored );
		$this->assertSame( array( 'booked', 'moved', 'cancelled' ), array_column( $timeline['entries'], 'event' ) );
		$this->assertSame( '2026-12-01 08:00:00', $timeline['entries'][2]['created_at'] );

		$stored[0]['event'] = 'booked';
		$this->assertTrue( FFBooking_History::timeline( $row, $stored )['complete'] );
	}

	public function test_jedes_ereignis_hat_einen_satz() {
		foreach ( FFBooking_History::events() as $event ) {
			$text = FFBooking_History::text( array( 'event' => $event ) );
			$this->assertNotSame( '', $text );
			$this->assertNotSame( $event, $text, $event );
		}
	}

	public function test_anzeige_maskiert_alles() {
		$id  = $this->create();
		$row = array_merge( $this->db->rows[ $id ], array( 'name' => '<script>x</script>' ) );

		ob_start();
		FFBooking_Admin::history_box( $row, FFBooking_History::for_bookings( array( $id ) )[ $id ] );
		$html = ob_get_clean();

		$this->assertStringContainsString( '<details class="ffb-history">', $html );
		$this->assertStringContainsString( '<summary>', $html );
		$this->assertStringContainsString( 'Booked', $html );
		$this->assertStringNotContainsString( '<script>', $html );
		$this->assertStringNotContainsString( 'part of the history', $html );
	}

	public function test_eingeplante_und_geloeschte_erinnerung() {
		$GLOBALS['ffbooking_test_settings']['brevo_api_key'] = 'xkeysib-test';
		$id = $this->create();
		$this->choose( array( 'reminder' => 7 ) );
		$this->db->rows[ $id ]['reminder_at']    = gmdate( 'Y-m-d H:i:s', time() + 3600 * 20 );
		$this->db->rows[ $id ]['reminder_state'] = 'open';

		$GLOBALS['ffbooking_test_http'] = array( array( 202, array( 'messageId' => 'm-1' ) ) );
		$this->assertTrue( FFBooking_Brevo_Mails::maybe_schedule( FFBooking_Bookings::get( $id ), $this->type() ) );

		$GLOBALS['ffbooking_test_http'] = array( array( 204, array() ) );
		FFBooking_Brevo_Mails::forget_reminder( FFBooking_Bookings::get( $id ) );
		$this->assertSame( array( 'booked person', 'reminder_planned plugin', 'reminder_removed plugin' ), $this->log() );

		// Zeitpunkt vorbei: Brevo hat verschickt, "geloescht" waere falsch.
		$GLOBALS['ffbooking_test_http'] = array( array( 404, array() ) );
		FFBooking_Brevo_Mails::forget_reminder(
			array(
				'id'                => $id,
				'brevo_reminder_id' => 'm-1',
				'reminder_at'       => '2020-01-01 09:00:00',
			)
		);
		$this->assertCount( 3, $this->db->history );
	}
}
