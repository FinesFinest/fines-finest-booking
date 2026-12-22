<?php
/**
 * Version 1.10, Grundlage: Anfragen blockieren ihre Zeit auf Frist, werden genau einmal bestaetigt und
 * bleiben bis dahin ohne Erinnerung, Google-Eintrag und Brevo-Kontakt.
 *
 * Die Fake-Datenbank wertet die Bedingungen der Abfragen aus, siehe tests/support/MemoryWpdb.php.
 *
 * @package FinesFinestBooking
 */

require_once __DIR__ . '/support/NachpruefungRest.php';
require_once __DIR__ . '/support/MemoryWpdb.php';

class PendingBookingsTest extends FFBooking_Nachpruefung_Test_Case {

	/**
	 * Jetzt ist Montag, 2. November 2026, 08:00 UTC (9 Uhr in Berlin).
	 */
	const NOW = '2026-11-02 08:00:00';

	protected function setUp(): void {
		parent::setUp();
		$this->db        = new FFBooking_Memory_Wpdb();
		$GLOBALS['wpdb'] = $this->db;
		$this->now( self::NOW );
		$this->type();
	}

	private function now( $when ) {
		$GLOBALS['ffbooking_test_now'] = $this->utc( $when );
	}

	private function at( $when ) {
		return new DateTimeImmutable( $when, new DateTimeZone( 'UTC' ) );
	}

	private function data( array $overrides = array() ) {
		return array_merge(
			array(
				'name'    => 'Tom Test',
				'email'   => 'tom@example.com',
				'phone'   => '',
				'source'  => 'Startseite',
				'answers' => array( 'Anliegen' => 'Neue Website' ),
				'consent' => true,
			),
			$overrides
		);
	}

	private function create( $when, array $args = array(), array $data = array(), array $type = array() ) {
		return FFBooking_Bookings::create( $this->type( $type ), $this->at( $when ), $this->data( $data ), $args );
	}

	private function ask( $when, array $type = array() ) {
		return $this->create( $when, array( 'status' => 'pending' ), array(), $type );
	}

	private function code( $result ) {
		return is_wp_error( $result ) ? $result->get_error_code() : $result;
	}

	/*
	 * Anlegen.
	 */

	public function test_anfrage_wird_mit_frist_und_ohne_erinnerung_gespeichert() {
		$id  = $this->ask( '2026-11-20 09:00:00' );
		$row = $this->db->rows[ $id ];

		$this->assertSame( 'pending', $row['status'] );
		$this->assertSame( '2026-11-05 08:00:00', $row['hold_until'], '72 Stunden ab Werk.' );
		$this->assertNull( $row['confirmed_at'] );
		$this->assertSame( 'off', $row['reminder_state'] );
		$this->assertSame( '1', $row['reminder_sent'], 'Auch 1.8 schickt keine Erinnerung.' );
		$this->assertSame( '0', $row['created_by'] );
		$this->assertSame( array(), $this->calls(), 'Kein Aufruf an Google oder Brevo.' );
		$this->assertSame( array(), $GLOBALS['ffbooking_test_mails'] );
	}

	public function test_frist_folgt_dem_termintyp_und_endet_spaetestens_zwoelf_stunden_vor_beginn() {
		$id = $this->ask( '2026-11-20 09:00:00', array( 'hold_hours' => '24' ) );
		$this->assertSame( '2026-11-03 08:00:00', $this->db->rows[ $id ]['hold_until'] );

		$id = $this->ask( '2026-11-03 13:00:00' );
		$this->assertSame( '2026-11-03 01:00:00', $this->db->rows[ $id ]['hold_until'] );
	}

	/**
	 * C3: Frist je nach Abstand zum Termin. Jetzt, Beginn, erwartete Frist (alles UTC).
	 */
	public function test_frist_bei_nahem_termin() {
		$cases = array(
			'fern: volle 72 Stunden, auf die Stunde abgerundet' => array( '2026-11-02 08:20:00', '2026-11-20 09:00:00', '2026-11-05 08:00:00' ),
			'30 Stunden: 12 Stunden vor Beginn'                 => array( '2026-11-02 08:00:00', '2026-11-03 14:00:00', '2026-11-03 02:00:00' ),
			'genau 24 Stunden: beide Regeln gleich'             => array( '2026-11-02 08:00:00', '2026-11-03 08:00:00', '2026-11-02 20:00:00' ),
			'13 Stunden: Haelfte der Zeit'                      => array( '2026-11-02 08:00:00', '2026-11-02 21:00:00', '2026-11-02 14:00:00' ),
			'2 Stunden: Haelfte, volle Stunde'                  => array( '2026-11-02 08:00:00', '2026-11-02 10:00:00', '2026-11-02 09:00:00' ),
			'90 Minuten: volle Stunde waere sofort vorbei'      => array( '2026-11-02 08:00:00', '2026-11-02 09:30:00', '2026-11-02 08:45:00' ),
			'20 Minuten: Beginn als Grenze'                     => array( '2026-11-02 08:00:00', '2026-11-02 08:20:00', '2026-11-02 08:20:00' ),
		);
		foreach ( $cases as $name => list( $now, $start, $want ) ) {
			$GLOBALS['ffbooking_test_now'] = $this->at( $now )->getTimestamp();
			$this->assertSame( $want, FFBooking_Bookings::hold_until( array( 'hold_hours' => 72 ), $this->at( $start ) ), $name );
		}
	}

	/**
	 * C3: Ueber einen ganzen Tag und die Umstellung der Uhr hinweg nie sofort vorbei und nie nach Beginn.
	 */
	public function test_frist_bleibt_immer_in_den_grenzen() {
		foreach ( array( '2026-03-28 20:07:00', '2026-10-24 21:07:00', '2026-11-02 08:59:00' ) as $now ) {
			$GLOBALS['ffbooking_test_now'] = $this->at( $now )->getTimestamp();
			for ( $minutes = 1; $minutes <= 3000; $minutes += 13 ) {
				$start = $this->at( $now )->modify( '+' . $minutes . ' minutes' );
				$until = $this->at( FFBooking_Bookings::hold_until( array( 'hold_hours' => 72 ), $start ) );
				$left  = ( $until->getTimestamp() - $this->at( $now )->getTimestamp() ) / 60;
				$this->assertLessThanOrEqual( $start->getTimestamp(), $until->getTimestamp(), $now . ' +' . $minutes );
				if ( $minutes >= 30 ) {
					$this->assertGreaterThanOrEqual( 15, $left, $now . ' +' . $minutes );
				}
				if ( $minutes >= 24 * 60 ) {
					$this->assertGreaterThanOrEqual( 12 * 3600, $start->getTimestamp() - $until->getTimestamp(), $now . ' +' . $minutes );
				}
				if ( $minutes >= 240 ) {
					$this->assertSame( '00', $until->setTimezone( ffbooking_timezone() )->format( 'i' ), $now . ' +' . $minutes );
				}
			}
		}
	}

	public function test_abstand_vor_dem_termin_laesst_sich_aendern() {
		$GLOBALS['ffbooking_test_filters']['ffbooking_hold_margin_hours'] = 0;
		$this->assertSame( '2026-11-03 13:00:00', FFBooking_Bookings::hold_until( array( 'hold_hours' => 72 ), $this->at( '2026-11-03 13:00:00' ) ) );
	}

	public function test_normale_buchung_ist_sofort_bestaetigt() {
		$row = $this->db->rows[ $this->create( '2026-11-20 09:00:00' ) ];

		$this->assertSame( 'confirmed', $row['status'] );
		$this->assertNull( $row['hold_until'] );
		$this->assertSame( $row['created_at'], $row['confirmed_at'] );
		$this->assertSame( 'open', $row['reminder_state'] );
		$this->assertSame( $row['created_at'], $row['consent_at'] );
	}

	public function test_einwilligung_nur_wenn_sie_gegeben_wurde() {
		$id  = $this->create( '2026-11-20 09:00:00', array( 'created_by' => 3 ), array( 'consent' => false ) );
		$row = $this->db->rows[ $id ];
		$this->assertNull( $row['consent_at'] );
		$this->assertSame( '3', $row['created_by'] );

		$data = $this->data();
		unset( $data['consent'] );
		$id = FFBooking_Bookings::create( $this->type(), $this->at( '2026-11-21 09:00:00' ), $data );
		$this->assertNull( $this->db->rows[ $id ]['consent_at'], 'Fehlt die Angabe, gilt sie als nicht gegeben.' );
	}

	public function test_keine_buchung_faengt_beendet_an() {
		foreach ( array( 'cancelled', 'declined', 'expired', 'withdrawn', 'quatsch', '' ) as $status ) {
			$this->assertSame( 'ffbooking_db', $this->code( $this->create( '2026-11-20 09:00:00', array( 'status' => $status ) ) ), $status );
		}
		$this->assertSame( array(), $this->db->rows );
	}

	/*
	 * Blockieren und freigeben.
	 */

	public function test_anfrage_blockiert_die_zeit_und_gibt_sie_nach_der_frist_frei() {
		$this->ask( '2026-11-20 09:00:00' );
		$from = $this->at( '2026-11-20 00:00:00' );
		$to   = $this->at( '2026-11-21 00:00:00' );

		$this->assertSame( 'ffbooking_taken', $this->code( $this->create( '2026-11-20 09:15:00' ) ) );
		$this->assertSame( 'ffbooking_taken', $this->code( $this->ask( '2026-11-20 09:00:00' ) ), 'Auch fuer eine zweite Anfrage.' );
		$this->assertCount( 1, FFBooking_Bookings::in_range( $from, $to ) );
		$this->assertCount( 1, FFBooking_Bookings::in_range( $from, $to, 1 ) );
		$this->assertCount( 0, FFBooking_Bookings::in_range( $from, $to, 2 ), 'Anderer Termintyp.' );
		$this->assertCount( 1, FFBooking_Availability::booked_spans( $from, $to ) );

		$this->now( '2026-11-05 07:59:59' );
		$this->assertCount( 1, FFBooking_Bookings::in_range( $from, $to ), 'Eine Sekunde vor Ablauf.' );

		// Der Cron hat nichts getan, die Zeile steht noch auf pending.
		$this->now( '2026-11-05 08:00:00' );
		$this->assertCount( 0, FFBooking_Bookings::in_range( $from, $to ) );
		$this->assertCount( 0, FFBooking_Bookings::in_range( $from, $to, 1 ) );
		$this->assertSame( 2, $this->create( '2026-11-20 09:00:00' ), 'Die Zeit ist wieder buchbar.' );
	}

	public function test_beendete_zustaende_blockieren_nie() {
		foreach ( array( 'cancelled', 'declined', 'expired', 'withdrawn' ) as $i => $status ) {
			$this->db->put( $this->row( array( 'id' => (string) ( 10 + $i ), 'status' => $status, 'start_utc' => '2026-11-20 09:00:00', 'end_utc' => '2026-11-20 09:30:00', 'hold_until' => '2026-11-19 09:00:00' ) ) );
		}
		$this->assertSame( 0, FFBooking_Bookings::count_upcoming( 1 ) );
		$this->assertIsInt( $this->create( '2026-11-20 09:00:00' ) );
	}

	public function test_blocks_rechnet_wie_die_abfragen() {
		$now = $this->utc( self::NOW );
		$this->assertTrue( FFBooking_Bookings::blocks( array( 'status' => 'confirmed', 'hold_until' => null ), $now ) );
		$this->assertTrue( FFBooking_Bookings::blocks( array( 'status' => 'pending', 'hold_until' => '2026-11-02 08:00:01' ), $now ) );
		$this->assertFalse( FFBooking_Bookings::blocks( array( 'status' => 'pending', 'hold_until' => self::NOW ), $now ) );
		$this->assertFalse( FFBooking_Bookings::blocks( array( 'status' => 'pending', 'hold_until' => null ), $now ) );
		$this->assertFalse( FFBooking_Bookings::blocks( array( 'status' => 'expired', 'hold_until' => '2026-12-01 08:00:00' ), $now ) );
		$this->assertFalse( FFBooking_Bookings::is_confirmed( array( 'status' => 'pending' ) ) );
	}

	public function test_anfrage_zaehlt_fuers_tageslimit_und_schuetzt_den_termintyp() {
		$limit = array( 'daily_limit' => '1' );
		$this->ask( '2026-11-20 09:00:00', $limit );

		$this->assertSame( 'ffbooking_slot_gone', $this->code( $this->create( '2026-11-20 13:00:00', array(), array(), $limit ) ) );
		$this->assertSame( 1, FFBooking_Bookings::count_upcoming( 1 ) );

		$this->now( '2026-11-06 08:00:00' );
		$this->assertSame( 0, FFBooking_Bookings::count_upcoming( 1 ), 'Abgelaufen.' );
		$this->assertIsInt( $this->create( '2026-11-20 13:00:00', array(), array(), $limit ) );
	}

	public function test_verschieben_auf_die_zeit_einer_anfrage_geht_nicht() {
		$this->ask( '2026-11-20 09:00:00' );
		$id   = $this->create( '2026-11-21 09:00:00' );
		$type = $this->type();

		$result = FFBooking_Bookings::reschedule( $this->db->rows[ $id ], $type, $this->at( '2026-11-20 09:00:00' ), array() );
		$this->assertSame( 'ffbooking_taken', $this->code( $result ) );

		update_option( FFBooking_Google::OPTION, array() );
		$GLOBALS['ffbooking_test_http'] = array( array( 201, array( 'id' => 1 ) ) );
		$this->now( '2026-11-06 08:00:00' );
		$result = FFBooking_Bookings::reschedule( $this->db->rows[ $id ], $type, $this->at( '2026-11-20 09:00:00' ), array() );
		$this->assertSame( '2026-11-20 09:00:00', $result['start_utc'], 'Nach der Frist ist die Zeit frei.' );
	}

	public function test_eine_anfrage_laesst_sich_nicht_verschieben_und_nicht_absagen() {
		$id  = $this->ask( '2026-11-20 09:00:00' );
		$row = $this->db->rows[ $id ];

		$this->assertSame( 'ffbooking_not_found', $this->code( FFBooking_Bookings::reschedule( $row, $this->type(), $this->at( '2026-11-21 09:00:00' ), array() ) ) );
		$this->assertNotSame( 'ok', FFBooking_Bookings::reschedule_state( $row, $this->type(), $this->utc( self::NOW ) ) );
		$this->assertFalse( FFBooking_Bookings::cancel( $id ) );
		$this->assertSame( $row, $this->db->rows[ $id ] );
		$this->assertSame( array(), $GLOBALS['ffbooking_test_mails'] );
	}

	/*
	 * Schalter fuer eigene Eintraege.
	 */

	public function test_skip_limits_uebergeht_puffer_und_tageslimit_aber_nie_die_ueberschneidung() {
		$type = array( 'buffer_after' => '30', 'daily_limit' => '1' );
		$skip = array( 'skip_limits' => true );
		$this->create( '2026-11-20 09:00:00', array(), array(), $type );

		$this->assertSame( 'ffbooking_taken', $this->code( $this->create( '2026-11-20 09:30:00', array(), array(), $type ) ), 'Ohne Schalter zaehlt der Puffer.' );
		$this->assertSame( 'ffbooking_slot_gone', $this->code( $this->create( '2026-11-20 13:00:00', array(), array(), $type ) ), 'Ohne Schalter zaehlt das Tageslimit.' );
		$this->assertIsInt( $this->create( '2026-11-20 09:30:00', $skip, array(), $type ), 'Mit Schalter geht beides, direkt im Anschluss.' );

		$this->assertSame( 'ffbooking_taken', $this->code( $this->create( '2026-11-20 09:15:00', $skip, array(), $type ) ), 'Ueberschneidung mit einem Termin.' );
		$this->ask( '2026-11-24 09:00:00' );
		$this->assertSame( 'ffbooking_taken', $this->code( $this->create( '2026-11-24 09:15:00', $skip, array(), $type ) ), 'Ueberschneidung mit einer offenen Anfrage.' );
	}

	/*
	 * Bestaetigen.
	 */

	public function test_bestaetigen_macht_einen_termin_mit_erinnerung() {
		$id = $this->ask( '2026-11-20 09:00:00' );
		$this->now( '2026-11-03 10:00:00' );

		$booking = FFBooking_Bookings::confirm_pending( $id );

		$this->assertSame( 'confirmed', $booking['status'] );
		$this->assertSame( '2026-11-03 10:00:00', $booking['confirmed_at'] );
		$this->assertSame( 'open', $booking['reminder_state'] );
		$this->assertSame( '0', $booking['reminder_sent'] );
		$this->assertSame( '2026-11-19 09:00:00', $booking['reminder_at'] );
		$this->assertFalse( $this->db->locked, 'Die Sperre ist wieder frei.' );
		$this->assertSame( 0, $this->db->unlocked_writes, 'Geschrieben wurde nur unter der Sperre.' );
		$this->assertSame( array(), $this->calls(), 'Google und Brevo kommen erst mit complete().' );

		$this->now( '2026-11-10 08:00:00' );
		$this->assertSame( 'ffbooking_taken', $this->code( $this->create( '2026-11-20 09:00:00' ) ), 'Blockiert jetzt ohne Frist.' );
	}

	public function test_kurzfristig_bestaetigt_heisst_keine_erinnerung() {
		$id = $this->ask( '2026-11-04 09:00:00' );
		$this->now( '2026-11-03 12:00:00' );
		$this->assertSame( 'off', FFBooking_Bookings::confirm_pending( $id )['reminder_state'] );
	}

	public function test_zwei_bestaetigungen_ergeben_einen_termin() {
		$id = $this->ask( '2026-11-20 09:00:00' );

		$this->assertIsArray( FFBooking_Bookings::confirm_pending( $id ) );
		$row    = $this->db->rows[ $id ];
		$second = FFBooking_Bookings::confirm_pending( $id );

		$this->assertSame( 'ffbooking_not_pending', $this->code( $second ) );
		$this->assertSame( array( 'status' => 'confirmed' ), $second->get_error_data() );
		$this->assertSame( $row, $this->db->rows[ $id ] );
		$this->assertCount( 1, $this->db->rows );
	}

	public function test_wer_auf_die_sperre_wartet_sieht_den_neuen_stand() {
		$id                = $this->ask( '2026-11-20 09:00:00' );
		$this->db->on_lock = static function ( $db ) use ( $id ) {
			$db->rows[ $id ]['status'] = 'withdrawn'; // Zurueckgezogen, waehrend dieser Aufruf wartete.
		};

		$result = FFBooking_Bookings::confirm_pending( $id );
		$this->assertSame( 'ffbooking_not_pending', $this->code( $result ) );
		$this->assertSame( array( 'status' => 'withdrawn' ), $result->get_error_data() );
		$this->assertFalse( $this->db->locked );
	}

	public function test_abgelaufen_unbekannt_oder_ohne_sperre_wird_nichts_bestaetigt() {
		$id = $this->ask( '2026-11-20 09:00:00' );
		$this->assertSame( 'ffbooking_not_found', $this->code( FFBooking_Bookings::confirm_pending( 99 ) ) );

		$this->db->lock = 0;
		$this->assertSame( 'ffbooking_locked', $this->code( FFBooking_Bookings::confirm_pending( $id ) ) );
		$this->db->lock = 1;

		$types           = $this->db->types;
		$this->db->types = array();
		$this->assertSame( 'ffbooking_unknown_event', $this->code( FFBooking_Bookings::confirm_pending( $id ) ) );
		$this->db->types = $types;

		$this->now( '2026-11-05 08:00:00' );
		$this->assertSame( 'ffbooking_expired', $this->code( FFBooking_Bookings::confirm_pending( $id ) ) );
		$this->assertSame( 'pending', $this->db->rows[ $id ]['status'] );
		$this->assertFalse( $this->db->locked );

		foreach ( array( 'cancelled', 'declined', 'expired', 'withdrawn' ) as $status ) {
			$this->db->rows[ $id ]['status'] = $status;
			$this->assertSame( 'ffbooking_not_pending', $this->code( FFBooking_Bookings::confirm_pending( $id ) ), $status );
			$this->assertSame( $status, $this->db->rows[ $id ]['status'] );
		}
	}

	/*
	 * Nach der Bestaetigung.
	 */

	public function test_complete_nach_der_bestaetigung_wie_bei_einer_buchung() {
		$booking = FFBooking_Bookings::confirm_pending( $this->ask( '2026-11-20 09:00:00' ) );

		$GLOBALS['ffbooking_test_http'] = array(
			array( 200, array( 'id' => 'g77', 'hangoutLink' => 'https://meet.google.com/abc-defg-hij' ) ),
			array( 201, array( 'id' => 1 ) ),
		);
		$payload = FFBooking_Bookings::complete( $booking, $this->type() );

		$this->assertSame( 'https://meet.google.com/abc-defg-hij', $payload['meet_url'] );
		$this->assertSame( 'g77', $payload['google_event_id'] );
		$this->assertSame( 'g77', $this->db->rows[1]['google_event_id'] );
		$this->assertCount( 2, $this->calls(), 'Ein Google-Eintrag, ein Brevo-Kontakt.' );
		$this->assertSame( array( 'tom@example.com', 'fine@example.com' ), array_column( $GLOBALS['ffbooking_test_mails'], 'to' ) );
	}

	public function test_complete_mit_abgeschalteten_schritten() {
		$booking = $this->db->rows[ $this->create( '2026-11-20 09:00:00' ) ];

		$GLOBALS['ffbooking_test_http'] = array( array( 200, array( 'id' => 'g77' ) ) );
		FFBooking_Bookings::complete( $booking, $this->type(), array( 'mail_operator' => false, 'brevo_contact' => false ) );
		$this->assertCount( 1, $this->calls(), 'Nur Google.' );
		$this->assertSame( array( 'tom@example.com' ), array_column( $GLOBALS['ffbooking_test_mails'], 'to' ) );

		$GLOBALS['ffbooking_test_mails'] = array();
		$GLOBALS['ffbooking_test_http']  = array( array( 200, array( 'id' => 'g78' ) ) );
		FFBooking_Bookings::complete( $booking, $this->type(), array( 'mail_client' => false, 'brevo_contact' => false ) );
		$this->assertSame( array( 'fine@example.com' ), array_column( $GLOBALS['ffbooking_test_mails'], 'to' ) );
	}

	public function test_complete_fasst_eine_offene_anfrage_nicht_an() {
		$row                               = $this->db->rows[ $this->ask( '2026-11-20 09:00:00' ) ];
		$GLOBALS['ffbooking_test_actions'] = array();

		$this->assertSame( array(), FFBooking_Bookings::complete( $row, $this->type() ) );
		$this->assertSame( array(), $this->calls() );
		$this->assertSame( array(), $GLOBALS['ffbooking_test_mails'] );
		$this->assertSame( array(), $GLOBALS['ffbooking_test_actions'] );
	}

	/*
	 * Brevo.
	 */

	public function test_brevo_attribute_nur_fuer_termine() {
		$row = array( 'start_utc' => '2026-11-20 09:00:00' );
		foreach ( array( 'pending', 'declined', 'expired', 'withdrawn' ) as $status ) {
			$this->assertSame( array(), FFBooking_Brevo::status_attributes( 'tom@example.com', $row + array( 'status' => $status ), null ), $status );
			$this->assertTrue( FFBooking_Brevo::refresh_status( 'tom@example.com', $row + array( 'status' => $status ) ) );
		}
		$this->assertSame( array(), $this->calls(), 'Kein Aufruf an Brevo.' );
		$this->assertSame( 'gebucht', FFBooking_Brevo::status_attributes( 'tom@example.com', $row, null )['FFB_STATUS'], 'Buchungsdaten ohne Zustand: direkt beim Anlegen.' );
		$this->assertSame( 'abgesagt', FFBooking_Brevo::status_attributes( 'tom@example.com', $row + array( 'status' => 'cancelled' ), null )['FFB_STATUS'] );
	}

	public function test_cron_plant_erst_zwei_minuten_nach_der_bestaetigung_ein() {
		$this->choose( array( 'reminder' => 12 ) );
		$row = $this->row(
			array(
				'status'         => 'confirmed',
				'reminder_state' => 'open',
				'reminder_sent'  => '0',
				'start_utc'      => '2026-11-04 09:00:00',
				'end_utc'        => '2026-11-04 09:30:00',
				'reminder_at'    => '2026-11-03 09:00:00',
				'created_at'     => '2026-11-01 08:00:00',
			)
		);
		$planned = function ( $confirmed_at ) use ( $row ) {
			$this->db->rows = array();
			$this->db->put( array_merge( $row, array( 'confirmed_at' => $confirmed_at ) ) );
			$this->db->queries = array();
			FFBooking_Brevo_Mails::cron();
			$found = array_values( preg_grep( '/confirmed_at IS NULL/', $this->db->queries ) );
			return count( $this->db->get_results( $found[0] ) );
		};

		// Nur die Auswahl zaehlt hier, das Einplanen selbst prueft BrevoMailsTest. Darum die Abfrage vor dem Einplanen.
		$GLOBALS['ffbooking_test_http'] = array();
		$this->assertSame( 0, $planned( '2026-11-02 07:59:00' ), 'Vor einer Minute bestaetigt: Die Bestaetigung laeuft womoeglich noch.' );
		$this->assertSame( array(), $this->calls() );

		$planned( '2026-11-02 07:58:00' );
		$after_two = count( $this->calls() );
		$this->assertGreaterThan( 0, $after_two, 'Nach zwei Minuten plant der Cron ein.' );

		delete_option( FFBooking_Brevo_Mails::STATUS_OPTION );
		$GLOBALS['ffbooking_test_transients'] = array();
		$planned( null );
		$this->assertGreaterThan( $after_two, count( $this->calls() ), 'Buchungen von vor 1.10 haben kein confirmed_at.' );
	}

	public function test_offene_anfrage_faellt_in_keine_erinnerung() {
		$this->choose( array( 'reminder' => 12 ) );
		$id = $this->ask( '2026-11-04 09:00:00' );
		$this->now( '2026-11-03 09:30:00' );
		$row = $this->db->rows[ $id ];

		FFBooking_Cron::send_reminders();
		FFBooking_Brevo_Mails::cron();

		$this->assertSame( $row, $this->db->rows[ $id ] );
		$this->assertSame( array(), $GLOBALS['ffbooking_test_mails'] );
		$this->assertSame( array(), $this->calls() );
	}
}
