<?php
/**
 * Şema v4 → v5 göçü: `answers` sütunu eklenir, satırlar korunur (spec §3.0.1).
 *
 * @package MhmTemzilo\Tests
 */

namespace MhmTemzilo\Tests\Db;

use MhmTemzilo\Db\Schema;
use MhmTemzilo\Tests\Support\TemziloTestCase;

// phpcs:disable WordPress.DB -- test DDL/okuması; tablo adı Schema::table() beyaz listesinden.

class SchemaV5MigrationTest extends TemziloTestCase {

	public function tear_down(): void {
		// Test sütunu düşürmüş olabilir; sonraki testler için şemayı geri kur.
		Schema::install();
		Schema::flushColumnsReady();
		parent::tear_down();
	}

	public function test_v4_rows_survive_and_answers_is_null(): void {
		global $wpdb;
		$res = Schema::table( 'reservations' );
		$wpdb->query( "ALTER TABLE {$res} DROP COLUMN answers" );

		foreach ( array( 'a', 'b', 'c' ) as $i => $name ) {
			$wpdb->insert(
				$res,
				array(
					'starts_at'     => '2026-11-17 07:00:00',
					'ends_at'       => '2026-11-17 07:30:00',
					'token'         => str_repeat( (string) $i, 32 ),
					'created_at'    => '2026-11-16 06:00:00',
					'updated_at'    => '2026-11-16 06:00:00',
					'customer_name' => $name,
					'capacity'      => 2,
				)
			);
		}
		$before = $wpdb->get_results( "SELECT * FROM {$res} ORDER BY id", ARRAY_A );
		$this->assertCount( 3, $before );

		update_option( 'mhmappt_db_version', '4' );
		Schema::maybe_install();

		$this->assertNotNull( $wpdb->get_row( $wpdb->prepare( 'SHOW COLUMNS FROM %i LIKE %s', $res, 'answers' ) ), 'answers sütunu eklendi' );
		$after = $wpdb->get_results( "SELECT * FROM {$res} ORDER BY id", ARRAY_A );
		$this->assertCount( 3, $after, 'satır sayısı aynı' );
		foreach ( $after as $i => $row ) {
			$this->assertNull( $row['answers'], 'eski satırda answers NULL' );
			unset( $row['answers'] );
			$this->assertSame( $before[ $i ], $row, 'diğer sütunlar aynı' );
		}
		$this->assertNull( Schema::verify() );
		$this->assertSame( '5', get_option( 'mhmappt_db_version' ) );
	}
}
