<?php
/**
 * Veritabanı şeması testleri.
 *
 * @package MhmTemzilo\Tests
 */

namespace MhmTemzilo\Tests\Db;

use MhmTemzilo\Db\Schema;
use MhmTemzilo\Tests\Support\TemziloTestCase;
use MhmTemzilo\Tests\Support\WcLogCapture;

class SchemaTest extends TemziloTestCase {

	use WcLogCapture;


	public function test_tables_created_innodb(): void {
		global $wpdb;
		foreach ( array( 'reservations', 'occupancy', 'exceptions', 'events' ) as $short ) {
			$table = Schema::table( $short );
			$this->assertSame( $wpdb->prefix . 'mhmappt_' . $short, $table );
			$status = $wpdb->get_row( $wpdb->prepare( 'SHOW TABLE STATUS LIKE %s', $wpdb->esc_like( $table ) ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- şema denetimi.
			$this->assertNotNull( $status, "{$table} yok" );
			$this->assertSame( 'InnoDB', $status->Engine, "{$table} InnoDB değil" ); // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- MySQL sütun adı.
		}
	}

	/**
	 * Kalıcı adlar yansız önekte: tablolar `{prefix}mhmappt_*`, benzersiz anahtar `mhmappt_unit`, sürüm seçeneği `mhmappt_db_version`.
	 */
	public function test_tables_use_neutral_prefix(): void {
		global $wpdb;
		foreach ( Schema::SHORT_NAMES as $short ) {
			$this->assertSame( $wpdb->prefix . 'mhmappt_' . $short, Schema::table( $short ) );
		}
		$this->assertSame( 'mhmappt_unit', Schema::UNIQUE_KEY );
		$rows = $wpdb->get_results( 'SHOW INDEX FROM ' . Schema::table( 'occupancy' ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery -- tablo adı Schema'dan.
		$this->assertContains( 'mhmappt_unit', array_column( (array) $rows, 'Key_name' ) );
		$this->assertTrue( Schema::install() );
		$this->assertSame( Schema::VERSION, get_option( 'mhmappt_db_version' ) );
	}

	/**
	 * Eski adlı dört tablo ve seçenekler önceden varken (aynı veritabanı, göç YOK) etkinleştirme yeni tabloları kurar,
	 * eskilere dokunmaz ve sihirbaz yönlendirmesini kurar.
	 */
	public function test_fresh_install_ignores_foreign_tables(): void {
		global $wpdb;
		$old     = strrev( 'avitols' );
		$foreign = array();
		foreach ( Schema::SHORT_NAMES as $short ) {
			$foreign[ $short ] = $wpdb->prefix . $old . '_' . $short;
		}
		$admin = self::factory()->user->create( array( 'role' => 'administrator' ) );
		wp_set_current_user( $admin );
		// WP test kütüphanesi CREATE/DROP TABLE'ı geçici tabloya çevirir; gerçek tablolar için süzgeçleri kaldır.
		remove_filter( 'query', array( $this, '_create_temporary_tables' ) );
		remove_filter( 'query', array( $this, '_drop_temporary_tables' ) );
		try {
			foreach ( Schema::SHORT_NAMES as $short ) {
				$wpdb->query( 'DROP TABLE IF EXISTS ' . Schema::table( $short ) ); // phpcs:ignore WordPress.DB -- test DDL.
				$wpdb->query( "DROP TABLE IF EXISTS {$foreign[ $short ]}" ); // phpcs:ignore WordPress.DB -- test DDL (önceki şema kalıntısı).
				$wpdb->query( "CREATE TABLE {$foreign[ $short ]} (id INT NOT NULL PRIMARY KEY, marker VARCHAR(20) NOT NULL) ENGINE=InnoDB" ); // phpcs:ignore WordPress.DB -- test DDL.
				$wpdb->query( "INSERT INTO {$foreign[ $short ]} (id, marker) VALUES (1, 'kalir')" ); // phpcs:ignore WordPress.DB -- test verisi.
			}
			update_option( $old . '_db_version', '4' );
			update_option( $old . '_rules', array( 'deleteDataOnUninstall' => true ) );
			delete_option( 'mhmappt_db_version' );
			delete_option( 'mhmappt_setup_redirect' );

			do_action( 'activate_' . plugin_basename( MHMTEMZILO_FILE ), false ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- çekirdeğin etkinleştirme kancası (eklenti dosyasına göre).

			foreach ( Schema::SHORT_NAMES as $short ) {
				$table = Schema::table( $short );
				$this->assertSame( $table, $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $table ) ) ), "{$table} kurulmadı" ); // phpcs:ignore WordPress.DB -- şema denetimi.
				$this->assertSame( 'kalir', $wpdb->get_var( "SELECT marker FROM {$foreign[ $short ]}" ), "{$foreign[ $short ]} değişti" ); // phpcs:ignore WordPress.DB -- test okuması.
			}
			$this->assertNull( Schema::verify() );
			$this->assertSame( Schema::VERSION, get_option( 'mhmappt_db_version' ) );
			$this->assertSame( '4', get_option( $old . '_db_version' ), 'eski seçenek değişmez' );
			$this->assertSame( array( 'deleteDataOnUninstall' => true ), get_option( $old . '_rules' ) );
			$this->assertSame( $admin, (int) get_option( 'mhmappt_setup_redirect' ), 'sihirbaz yönlendirmesi kurulur' );
		} finally {
			foreach ( $foreign as $table ) {
				$wpdb->query( "DROP TABLE IF EXISTS {$table}" ); // phpcs:ignore WordPress.DB -- test DDL.
			}
			Schema::install();
			add_filter( 'query', array( $this, '_create_temporary_tables' ) );
			add_filter( 'query', array( $this, '_drop_temporary_tables' ) );
		}
	}

	public function test_unknown_short_name_rejected(): void {
		$this->expectException( \InvalidArgumentException::class );
		Schema::table( 'nope' );
	}

	public function test_occupancy_unique_key(): void {
		global $wpdb;
		$table = Schema::table( 'occupancy' );
		$row   = array(
			'resource_id'    => 1,
			'unit_start'     => '2026-12-01 09:00:00',
			'seat'           => 1,
			'reservation_id' => 10,
		);
		$wpdb->suppress_errors( true );
		$this->assertSame( 1, $wpdb->insert( $table, $row ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- tablo adı beyaz listeden.
		$row['reservation_id'] = 11;
		$this->assertFalse( $wpdb->insert( $table, $row ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- tablo adı beyaz listeden.
		$this->assertStringContainsString( 'Duplicate entry', $wpdb->last_error );
		$wpdb->suppress_errors( false );
	}

	public function test_exceptions_columns_named_from_time_to_time(): void {
		global $wpdb;
		$columns = $wpdb->get_col( 'SHOW COLUMNS FROM ' . Schema::table( 'exceptions' ), 0 ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery -- tablo adı Schema::table() beyaz listesinden.
		$this->assertContains( 'from_time', $columns );
		$this->assertContains( 'to_time', $columns );
		$this->assertNotContains( 'from', $columns );
		$this->assertNotContains( 'to', $columns );
	}

	public function test_reservations_has_spec_columns_and_sequence(): void {
		global $wpdb;
		$columns = $wpdb->get_col( 'SHOW COLUMNS FROM ' . Schema::table( 'reservations' ), 0 ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery -- tablo adı Schema::table() beyaz listesinden.
		foreach ( array( 'id', 'resource_id', 'product_id', 'variation_id', 'order_id', 'order_item_id', 'starts_at', 'ends_at', 'status', 'payment_state', 'hold_expires_at', 'customer_name', 'customer_email', 'customer_phone', 'location_text', 'reschedule_count', 'token', 'sequence', 'created_at', 'updated_at' ) as $name ) {
			$this->assertContains( $name, $columns, "reservations.{$name} yok" );
		}
	}

	public function test_install_idempotent(): void {
		$this->assertTrue( Schema::install() );
		$this->assertTrue( Schema::install() );
		$this->assertSame( '', $GLOBALS['wpdb']->last_error );
		$this->assertSame( Schema::VERSION, get_option( 'mhmappt_db_version' ) );
		$this->assertSame( '5', Schema::VERSION );
		$this->assertNull( Schema::verify() );
	}

	public function test_occupancy_unique_key_is_named_mhmappt_unit(): void {
		global $wpdb;
		$rows = $wpdb->get_results( 'SHOW INDEX FROM ' . Schema::table( 'occupancy' ) . " WHERE Key_name = 'mhmappt_unit'", ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery -- tablo adı Schema'dan.
		$this->assertSame( array( 'resource_id', 'unit_start', 'seat' ), array_column( $rows, 'Column_name' ) );
		$this->assertSame( array( '0', '0', '0' ), array_map( 'strval', array_column( $rows, 'Non_unique' ) ) );
	}

	public function test_reservations_v2_columns_and_indexes(): void {
		global $wpdb;
		$cols = array();
		foreach ( (array) $wpdb->get_results( 'SHOW COLUMNS FROM ' . Schema::table( 'reservations' ), ARRAY_A ) as $c ) { // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery -- tablo adı Schema'dan.
			$cols[ $c['Field'] ] = $c;
		}
		$this->assertSame( 'NO', $cols['product_name']['Null'] );
		$this->assertSame( 'char(32)', strtolower( $cols['session_hash']['Type'] ) );
		$this->assertSame( 'YES', $cols['session_hash']['Null'] );
		$this->assertSame( 'char(32)', strtolower( $cols['ip_hash']['Type'] ) );
		$keys = array_column( (array) $wpdb->get_results( 'SHOW INDEX FROM ' . Schema::table( 'reservations' ), ARRAY_A ), 'Key_name' ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery -- tablo adı Schema'dan.
		$this->assertContains( 'ip_hash', $keys );
		$this->assertContains( 'session_hash', $keys );
	}

	public function test_reservations_capacity_column_snapshot_default_one(): void {
		global $wpdb;
		$res = Schema::table( 'reservations' );
		$col = $wpdb->get_row( "SHOW COLUMNS FROM {$res} LIKE 'capacity'", ARRAY_A ); // phpcs:ignore WordPress.DB -- şema denetimi.
		$this->assertIsArray( $col, 'reservations.capacity yok' );
		$this->assertSame( 'smallint unsigned', strtolower( (string) preg_replace( '/\(\d+\)/', '', $col['Type'] ) ) );
		$this->assertSame( 'NO', $col['Null'] );
		$this->assertSame( '1', (string) $col['Default'] );
		$wpdb->query( "INSERT INTO {$res} (starts_at, ends_at, token, created_at, updated_at) VALUES ('2031-07-14 09:00:00', '2031-07-14 09:45:00', REPEAT('b', 32), NOW(), NOW())" ); // phpcs:ignore WordPress.DB -- test verisi.
		$this->assertSame( '1', (string) $wpdb->get_var( "SELECT capacity FROM {$res}" ) ); // phpcs:ignore WordPress.DB -- test okuması.
	}

	public function test_verify_reports_missing_capacity_column(): void {
		global $wpdb;
		$res = Schema::table( 'reservations' );
		$wpdb->query( "ALTER TABLE {$res} DROP COLUMN capacity" ); // phpcs:ignore WordPress.DB -- test DDL.
		$this->assertStringContainsString( 'capacity', (string) Schema::verify() );
		$this->assertTrue( Schema::install() );
		$this->assertNull( Schema::verify() );
	}

	public function test_install_does_not_write_version_when_verification_fails(): void {
		global $wpdb;
		$occ = Schema::table( 'occupancy' );
		$wpdb->query( "ALTER TABLE {$occ} DROP INDEX mhmappt_unit" ); // phpcs:ignore WordPress.DB -- test DDL.
		delete_option( 'mhmappt_db_version' );
		$logger   = self::capture_wc_log();
		$break    = static fn( string $q ): string => str_contains( $q, 'mhmappt_unit' ) && str_starts_with( ltrim( $q ), 'ALTER' ) ? 'ALTER TABLE mhmtemzilo_no_such_table ADD x INT' : $q;
		add_filter( 'query', $break );
		$suppress = $wpdb->suppress_errors( true );
		try {
			$this->assertFalse( Schema::install() );
		} finally {
			$wpdb->suppress_errors( $suppress );
			remove_filter( 'query', $break );
			self::release_wc_log();
		}
		$this->assertFalse( get_option( 'mhmappt_db_version' ) );
		$this->assertStringContainsString( 'mhmappt_unit', (string) Schema::verify() );
		$this->assertCount( 1, $logger->lines, 'tek kayıt, WooCommerce günlüğüne (error_log değil)' );
		$this->assertSame( 'error', $logger->lines[0]['level'] );
		$this->assertSame( 'mhm-temzilo', $logger->lines[0]['context']['source'] ?? null );
		$this->assertStringContainsString( 'mhmappt_unit', $logger->lines[0]['message'] );
		$this->assertStringContainsString( 'mhmtemzilo_no_such_table', $logger->lines[0]['message'] ); // $wpdb->last_error günlükte.

		// Engel kalkınca kurulum kendini onarır.
		$this->assertTrue( Schema::install() );
		$this->assertSame( Schema::VERSION, get_option( 'mhmappt_db_version' ) );
		$this->assertNull( Schema::verify() );
	}

	public function test_base_class_restores_options_snapshot(): void {
		update_option( 'mhmappt_probe', 'x' );
		$this->assertSame( 'x', get_option( 'mhmappt_probe' ) );
	}

	public function test_base_class_leaves_no_probe_option(): void {
		// Önceki test `mhmappt_probe` yazdı; tear_down silmiş olmalı (sıra bağımlı değil: yoksa da geçer).
		$this->assertFalse( get_option( 'mhmappt_probe' ) );
	}
}
