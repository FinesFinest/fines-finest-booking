<?php
/**
 * Ersatz fuer $wpdb in den Tests: liefert vorbereitete Zeilen und merkt sich Schreibzugriffe.
 *
 * @package FinesFinestBooking
 */

/**
 * Schlichter Ersatz fuer wpdb.
 *
 * results: Antworten fuer get_results() der Reihe nach (Feld je Aufruf), cols genauso fuer get_col().
 * row: Antwort fuer get_row(). update_result: Rueckgabe von update(), Zahl oder Callable.
 * updates: alle update()-Aufrufe mit Tabelle, Feldern und Bedingung.
 */
class FFBooking_Fake_Wpdb {

	public $prefix        = 'wp_';
	public $options       = 'wp_options';
	public $dbname        = 'test';
	public $last_error    = '';
	public $insert_id     = 0;
	public $results       = array();
	public $row           = null;
	public $update_result = 1;
	public $updates       = array();
	public $queries       = array();
	public $deletes       = array();
	public $cols          = array();

	public function prepare( $query, ...$args ) {
		if ( 1 === count( $args ) && is_array( $args[0] ) ) {
			$args = $args[0];
		}
		$query = str_replace( array( '%d', '%s' ), array( '%s', "'%s'" ), $query );

		return vsprintf( $query, array_map( 'strval', $args ) );
	}

	public function get_results( $query, $output = null ) {
		$this->queries[] = $query;
		if ( ! $this->results ) {
			return array();
		}

		return array_shift( $this->results );
	}

	public function get_col( $query, $x = 0 ) {
		$this->queries[] = $query;
		if ( ! $this->cols ) {
			return array();
		}

		return array_shift( $this->cols );
	}

	public function get_row( $query, $output = null ) {
		$this->queries[] = $query;

		return $this->row;
	}

	public function get_var( $query ) {
		$this->queries[] = $query;

		return null;
	}

	public function query( $query ) {
		$this->queries[] = $query;

		return 1;
	}

	public function update( $table, $data, $where, $format = null, $where_format = null ) {
		$this->updates[] = array(
			'table' => $table,
			'data'  => $data,
			'where' => $where,
		);

		return is_callable( $this->update_result ) ? call_user_func( $this->update_result, $data, $where ) : $this->update_result;
	}

	public function delete( $table, $where, $where_format = null ) {
		$this->deletes[] = array(
			'table' => $table,
			'where' => $where,
		);

		return 1;
	}

	public function esc_like( $text ) {
		return addcslashes( (string) $text, '_%\\' );
	}
}
