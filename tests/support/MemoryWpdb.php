<?php
/**
 * Fake-Datenbank, die Buchungen wirklich speichert und die Bedingungen der Abfragen auswertet.
 *
 * Damit pruefen die Tests, was eine Abfrage trifft, statt ihren Wortlaut zu vergleichen: Eine offene Anfrage
 * blockiert, eine abgelaufene nicht. Versteht nur, was das Plugin benutzt: AND, OR, Klammern, Vergleiche einer
 * Spalte mit einem Wert, IS NULL, LOWER() und FIND_IN_SET(). Unbekanntes bricht den Test ab, statt still zu treffen.
 *
 * @package FinesFinestBooking
 */

require_once __DIR__ . '/PruefrundeServer.php';

/**
 * Buchungen nach ID in $rows, Termintypen nach ID in $types.
 */
class FFBooking_Memory_Wpdb extends FFBooking_Server_Wpdb {

	/**
	 * Gespeicherte Buchungen: ID => Zeile.
	 *
	 * @var array
	 */
	public $rows = array();

	/**
	 * Antwort auf GET_LOCK: 1 geholt, 0 belegt, null keine Sperren.
	 *
	 * @var int|null
	 */
	public $lock = 1;

	/**
	 * Schreibzugriffe auf Buchungen, bei denen die Sperre nicht gehalten wurde (nur Zustandswechsel und insert).
	 *
	 * @var int
	 */
	public $unlocked_writes = 0;

	/**
	 * Wird einmal aufgerufen, direkt nachdem die Sperre geholt ist: Stand, den ein anderer Aufruf eben schrieb.
	 *
	 * @var callable|null
	 */
	public $on_lock = null;

	/**
	 * Haelt dieser Aufruf die Buchungssperre?
	 *
	 * @var bool
	 */
	public $locked = false;

	/**
	 * Werte der Spalten, die insert() nicht nennt.
	 *
	 * @var array
	 */
	private $defaults = array(
		'phone'              => '',
		'answers'            => '[]',
		'source'             => '',
		'google_event_id'    => '',
		'google_before_id'   => '',
		'google_after_id'    => '',
		'google_calendar_id' => '',
		'meet_url'           => '',
		'consent_at'         => null,
		'reminder_at'        => null,
		'reminder_state'     => '',
		'reminder_sent'      => '0',
		'brevo_reminder_id'  => '',
		'ics_sequence'       => '0',
		'rescheduled_from'   => '',
		'rescheduled_at'     => null,
		'cancel_message'     => null,
		'cancelled_by'       => '',
		'hold_until'         => null,
		'confirmed_at'       => null,
		'created_by'         => '0',
		'followup_at'        => null,
		'followup_state'     => '',
		'brevo_off'          => '0',
	);

	/**
	 * Legt eine Buchung direkt ab.
	 *
	 * @param array $row Zeile mit id.
	 */
	public function put( array $row ) {
		$this->rows[ (int) $row['id'] ] = array_merge( $this->defaults, $row );
	}

	public function get_row( $query, $output = null ) {
		if ( false !== strpos( $query, 'ffbooking_event_types' ) ) {
			if ( preg_match( "/slug = '([^']*)'/", $query, $m ) ) {
				$this->queries[] = $query;
				foreach ( $this->types as $type ) {
					if ( $type['slug'] === $m[1] ) {
						return $type;
					}
				}
				return null;
			}
			return parent::get_row( $query, $output );
		}
		$this->queries[] = $query;
		$found           = $this->select( $query );

		return $found ? $found[0] : null;
	}

	public function get_results( $query, $output = null ) {
		if ( false !== strpos( $query, 'ffbooking_event_types' ) ) {
			return parent::get_results( $query, $output );
		}
		$this->queries[] = $query;

		return $this->select( $query );
	}

	/**
	 * Eine Spalte, sortiert und begrenzt wie in der Abfrage (ORDER BY spalte ASC LIMIT n).
	 */
	public function get_col( $query, $x = 0 ) {
		$this->queries[] = $query;
		if ( ! preg_match( "/^SELECT (\w+) FROM .* ORDER BY (\w+) ASC LIMIT '(\d+)'$/s", $query, $m ) ) {
			throw new LogicException( 'Unbekannte Abfrage: ' . $query );
		}
		$found = $this->select( $query );
		usort(
			$found,
			static function ( $a, $b ) use ( $m ) {
				return strcmp( (string) $a[ $m[2] ], (string) $b[ $m[2] ] );
			}
		);

		return array_slice( array_column( $found, $m[1] ), 0, (int) $m[3] );
	}

	public function get_var( $query ) {
		$this->queries[] = $query;
		if ( false !== strpos( $query, 'GET_LOCK' ) ) {
			$this->locked = 1 === $this->lock;
			if ( null !== $this->on_lock ) {
				$on_lock       = $this->on_lock;
				$this->on_lock = null;
				$on_lock( $this );
			}
			return $this->lock;
		}
		if ( false !== strpos( $query, 'RELEASE_LOCK' ) ) {
			$this->locked = false;
			return 1;
		}
		if ( 0 === strpos( $query, 'SELECT COUNT(*)' ) ) {
			return (string) count( $this->select( $query ) );
		}
		if ( preg_match( '/^SELECT (\w+) FROM/', $query, $m ) ) {
			$found = $this->select( $query );
			return $found ? $found[0][ $m[1] ] : null;
		}

		return null;
	}

	public function query( $query ) {
		$this->queries[] = $query;
		if ( ! preg_match( '/^UPDATE wp_ffbooking_bookings SET (.*?) WHERE (.*)$/s', $query, $m ) ) {
			return 0;
		}
		$changed = 0;
		foreach ( $this->rows as $id => $row ) {
			if ( ! $this->matches( $m[2], $row ) ) {
				continue;
			}
			if ( 'ics_sequence = ics_sequence + 1' === $m[1] ) {
				$this->rows[ $id ]['ics_sequence'] = (string) ( 1 + (int) $row['ics_sequence'] );
			} else {
				preg_match_all( "/(\w+) = '([^']*)'/", $m[1], $sets, PREG_SET_ORDER );
				foreach ( $sets as $set ) {
					$this->rows[ $id ][ $set[1] ] = $set[2];
				}
				$this->unlocked_writes += $this->locked ? 0 : 1;
			}
			++$changed;
		}

		return $changed;
	}

	public function insert( $table, $data, $format = null ) {
		parent::insert( $table, $data, $format );
		$id              = $this->rows ? max( array_keys( $this->rows ) ) + 1 : 1;
		$this->insert_id = $id;
		$row             = array( 'id' => (string) $id );
		foreach ( $data as $column => $value ) {
			$row[ $column ] = null === $value ? null : (string) $value;
		}
		$this->put( $row );
		$this->unlocked_writes += $this->locked ? 0 : 1;

		return 1;
	}

	public function update( $table, $data, $where, $format = null, $where_format = null ) {
		parent::update( $table, $data, $where, $format, $where_format );
		$changed = 0;
		foreach ( $this->rows as $id => $row ) {
			foreach ( $where as $column => $value ) {
				if ( (string) $row[ $column ] !== (string) $value ) {
					continue 2;
				}
			}
			foreach ( $data as $column => $value ) {
				$this->rows[ $id ][ $column ] = null === $value ? null : (string) $value;
			}
			++$changed;
		}

		return $changed;
	}

	/**
	 * Zeilen, die die Bedingung der Abfrage erfuellen, nach Start sortiert.
	 */
	private function select( $query ) {
		if ( ! preg_match( '/FROM wp_ffbooking_bookings WHERE (.*?)(?: ORDER BY .*)?$/s', $query, $m ) ) {
			throw new LogicException( 'Unbekannte Abfrage: ' . $query );
		}
		$found = array();
		foreach ( $this->rows as $row ) {
			if ( $this->matches( $m[1], $row ) ) {
				$found[] = $row;
			}
		}
		usort(
			$found,
			static function ( $a, $b ) {
				return strcmp( $a['start_utc'], $b['start_utc'] );
			}
		);

		return $found;
	}

	/**
	 * Erfuellt die Zeile die Bedingung?
	 */
	private function matches( $where, array $row ) {
		preg_match_all( "/'[^']*'|<>|<=|>=|[=<>(),]|\w+/", $where, $m );
		$tokens = $m[0];
		$result = $this->any( $tokens, $row );
		if ( $tokens ) {
			throw new LogicException( 'Rest nicht verstanden: ' . implode( ' ', $tokens ) );
		}

		return $result;
	}

	private function any( array &$tokens, array $row ) {
		$result = $this->all( $tokens, $row );
		while ( $tokens && 'OR' === $tokens[0] ) {
			array_shift( $tokens );
			$next   = $this->all( $tokens, $row );
			$result = $result || $next;
		}

		return $result;
	}

	private function all( array &$tokens, array $row ) {
		$result = $this->single( $tokens, $row );
		while ( $tokens && 'AND' === $tokens[0] ) {
			array_shift( $tokens );
			$next   = $this->single( $tokens, $row );
			$result = $result && $next;
		}

		return $result;
	}

	private function single( array &$tokens, array $row ) {
		$first = array_shift( $tokens );
		if ( '(' === $first ) {
			$result = $this->any( $tokens, $row );
			$this->expect( $tokens, ')' );
			return $result;
		}
		if ( 'FIND_IN_SET' === $first ) {
			$this->expect( $tokens, '(' );
			$value = $this->column( $row, array_shift( $tokens ) );
			$this->expect( $tokens, ',' );
			$list = trim( array_shift( $tokens ), "'" );
			$this->expect( $tokens, ')' );
			return null !== $value && in_array( $value, explode( ',', $list ), true );
		}

		if ( 'LOWER' === $first ) {
			$this->expect( $tokens, '(' );
			$value = strtolower( (string) $this->column( $row, array_shift( $tokens ) ) );
			$this->expect( $tokens, ')' );
		} else {
			$value = $this->column( $row, $first );
		}
		$op    = array_shift( $tokens );
		if ( 'IS' === $op ) {
			$not = 'NOT' === $tokens[0];
			if ( $not ) {
				array_shift( $tokens );
			}
			$this->expect( $tokens, 'NULL' );
			return $not ? null !== $value : null === $value;
		}

		$want = trim( (string) array_shift( $tokens ), "'" );
		if ( null === $value ) {
			return false; // Wie in SQL: Ein Vergleich mit NULL trifft nie.
		}
		$order = is_numeric( $value ) && is_numeric( $want ) ? $value <=> $want : strcmp( $value, $want );
		switch ( $op ) {
			case '=':
				return 0 === $order;
			case '<>':
				return 0 !== $order;
			case '<':
				return $order < 0;
			case '>':
				return $order > 0;
			case '<=':
				return $order <= 0;
			case '>=':
				return $order >= 0;
		}
		throw new LogicException( 'Unbekannter Vergleich: ' . $op );
	}

	private function expect( array &$tokens, $token ) {
		if ( array_shift( $tokens ) !== $token ) {
			throw new LogicException( 'Erwartet: ' . $token );
		}
	}

	private function column( array $row, $name ) {
		if ( ! array_key_exists( $name, $row ) ) {
			throw new LogicException( 'Unbekannte Spalte: ' . $name );
		}

		return $row[ $name ];
	}
}
