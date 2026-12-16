<?php
/**
 * A small mysqli-based stand-in for WordPress's $wpdb, enough for SimpleEventRSVP\DB.
 * prepare() follows WordPress: %d, %f, %s (quoted and escaped) and %i (identifier), in order.
 *
 * Connection from the environment:
 *   SERV_TEST_DB_HOST (default 127.0.0.1), SERV_TEST_DB_PORT (3306),
 *   SERV_TEST_DB_USER, SERV_TEST_DB_PASSWORD, SERV_TEST_DB_NAME
 * Without SERV_TEST_DB_NAME the integration tests are skipped.
 */

declare(strict_types=1);

final class Test_WPDB {

	public string $prefix = 'wptest_';
	public string $options;
	public string $postmeta;
	public int $insert_id = 0;
	public string $last_error = '';
	private bool $suppress = false;

	public function __construct( public mysqli $db ) {
		$this->options  = $this->prefix . 'options';
		$this->postmeta = $this->prefix . 'postmeta';
	}

	public static function connect(): mysqli {
		mysqli_report( MYSQLI_REPORT_OFF );
		$db = new mysqli(
			getenv( 'SERV_TEST_DB_HOST' ) ?: '127.0.0.1',
			(string) getenv( 'SERV_TEST_DB_USER' ),
			(string) getenv( 'SERV_TEST_DB_PASSWORD' ),
			(string) getenv( 'SERV_TEST_DB_NAME' ),
			(int) ( getenv( 'SERV_TEST_DB_PORT' ) ?: 3306 )
		);
		if ( $db->connect_errno ) {
			throw new RuntimeException( 'DB connection failed: ' . $db->connect_error );
		}
		$db->set_charset( 'utf8mb4' );
		return $db;
	}

	public function prepare( string $sql, mixed ...$args ): string {
		if ( 1 === count( $args ) && is_array( $args[0] ) ) {
			$args = $args[0];
		}
		$i = 0;
		return (string) preg_replace_callback(
			'/%[dfsi]/',
			function ( array $m ) use ( &$i, $args ): string {
				$v = $args[ $i++ ] ?? '';
				return match ( $m[0] ) {
					'%d' => (string) (int) $v,
					'%f' => (string) (float) $v,
					'%i' => '`' . str_replace( '`', '``', (string) $v ) . '`',
					default => "'" . $this->db->real_escape_string( (string) $v ) . "'",
				};
			},
			$sql
		);
	}

	public function esc_like( string $text ): string {
		return addcslashes( $text, '_%\\' );
	}

	public function suppress_errors( bool $suppress = true ): bool {
		$old            = $this->suppress;
		$this->suppress = $suppress;
		return $old;
	}

	public function get_charset_collate(): string {
		return 'DEFAULT CHARSET=utf8mb4';
	}

	public function query( string $sql ): int|bool {
		$result = $this->db->query( $sql );
		if ( false === $result ) {
			$this->last_error = $this->db->error;
			if ( ! $this->suppress ) {
				fwrite( STDERR, "SQL error: {$this->db->error}\n  in: {$sql}\n" );
			}
			return false;
		}
		$this->insert_id = (int) $this->db->insert_id;
		if ( $result instanceof mysqli_result ) {
			$n = $result->num_rows;
			$result->free();
			return $n;
		}
		return $this->db->affected_rows;
	}

	private function rows( string $sql ): array {
		$result = $this->db->query( $sql );
		if ( ! $result instanceof mysqli_result ) {
			$this->last_error = $this->db->error;
			if ( ! $this->suppress ) {
				fwrite( STDERR, "SQL error: {$this->db->error}\n  in: {$sql}\n" );
			}
			return [];
		}
		$rows = $result->fetch_all( MYSQLI_ASSOC );
		$result->free();
		return $rows;
	}

	public function get_var( string $sql ): ?string {
		$row = $this->rows( $sql )[0] ?? null;
		if ( null === $row ) {
			return null;
		}
		$v = reset( $row );
		return null === $v ? null : (string) $v;
	}

	public function get_row( string $sql, string $output = 'ARRAY_A' ): ?array {
		return $this->rows( $sql )[0] ?? null;
	}

	public function get_results( string $sql, string $output = 'ARRAY_A' ): array {
		return $this->rows( $sql );
	}

	public function insert( string $table, array $data, array $formats = [] ): int|false {
		$cols = '`' . implode( '`,`', array_keys( $data ) ) . '`';
		$vals = implode( ',', array_map( fn( $v ) => null === $v ? 'NULL' : "'" . $this->db->real_escape_string( (string) $v ) . "'", $data ) );
		return $this->query( "INSERT INTO `{$table}` ({$cols}) VALUES ({$vals})" );
	}

	public function update( string $table, array $data, array $where ): int|false {
		$set = implode( ',', array_map( fn( $k, $v ) => "`{$k}` = " . ( null === $v ? 'NULL' : "'" . $this->db->real_escape_string( (string) $v ) . "'" ), array_keys( $data ), $data ) );
		return $this->query( "UPDATE `{$table}` SET {$set} WHERE " . $this->where( $where ) );
	}

	public function delete( string $table, array $where, array $formats = [] ): int|false {
		return $this->query( "DELETE FROM `{$table}` WHERE " . $this->where( $where ) );
	}

	private function where( array $where ): string {
		return implode( ' AND ', array_map( fn( $k, $v ) => "`{$k}` = '" . $this->db->real_escape_string( (string) $v ) . "'", array_keys( $where ), $where ) );
	}
}
