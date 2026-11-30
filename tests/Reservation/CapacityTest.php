<?php
/**
 * Kapasite kaynağı testleri: değer yalnız ürün alanından (`_mhmappt_capacity`) gelir, 1..50'ye sıkıştırılır.
 *
 * @package MhmTemzilo\Tests
 */

namespace MhmTemzilo\Tests\Reservation;

use MhmTemzilo\Reservation\Capacity;
use MhmTemzilo\Tests\Support\TemziloTestCase;

class CapacityTest extends TemziloTestCase {

	public function test_default_is_one(): void {
		$this->assertSame( 1, Capacity::forProduct( 123 ) );
	}

	public function test_capacity_reads_product_field(): void {
		$id = self::factory()->post->create( array( 'post_type' => 'product' ) );
		update_post_meta( $id, '_mhmappt_capacity', '8' );
		$this->assertSame( 8, Capacity::forProduct( $id ) );
	}

	public function test_capacity_clamps_1_to_50(): void {
		$id    = self::factory()->post->create( array( 'post_type' => 'product' ) );
		$cases = array(
			array( 0, 1 ),
			array( -3, 1 ),
			array( 'abc', 1 ),
			array( '', 1 ),
			array( 99, 50 ),
			array( 100000, 50 ),
			array( 50, 50 ),
			array( 1, 1 ),
		);
		foreach ( $cases as $case ) {
			update_post_meta( $id, '_mhmappt_capacity', $case[0] );
			$this->assertSame( $case[1], Capacity::forProduct( $id ), 'meta ' . wp_json_encode( $case[0] ) );
		}
	}

	public function test_no_filter_changes_capacity(): void {
		$id = self::factory()->post->create( array( 'post_type' => 'product' ) );
		update_post_meta( $id, '_mhmappt_capacity', 4 );
		add_filter( 'mhmtemzilo_product_capacity', static fn() => 9 );
		$this->assertSame( 4, Capacity::forProduct( $id ), 'süzgeç yok sayılır; değer meta' );
		remove_all_filters( 'mhmtemzilo_product_capacity' );
	}

	public function test_effective_helper_is_gone(): void {
		$this->assertFalse( method_exists( Capacity::class, 'effective' ) );
	}
}
