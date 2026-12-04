<?php
/**
 * Ürün bazlı kendi kendine hizmet geçersiz kılma testleri (1.3.0).
 *
 * @package MhmTemzilo\Tests
 */

namespace MhmTemzilo\Tests\Product;

use MhmTemzilo\Product\BookableProduct;
use MhmTemzilo\Product\ProductTab;
use MhmTemzilo\Schedule\Rules;
use MhmTemzilo\Tests\Support\TemziloTestCase;

// phpcs:disable WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase, WordPress.NamingConventions.ValidVariableName.PropertyNotSnakeCase, WordPress.NamingConventions.ValidVariableName.VariableNotSnakeCase -- alan adları sözleşmeyle camelCase (spec §5).

class BookableProductSelfServiceTest extends TemziloTestCase {

	/**
	 * Ürün oluşturur.
	 *
	 * @param array<string,string> $meta Ek meta.
	 */
	private function make( array $meta = array() ): BookableProduct {
		$p = new \WC_Product_Simple();
		$p->set_name( 'Danışmanlık' );
		$p->set_regular_price( '100' );
		$p->update_meta_data( '_mhmappt_enabled', 'yes' );
		foreach ( $meta as $k => $v ) {
			$p->update_meta_data( $k, $v );
		}
		$p->save();
		$b = BookableProduct::from( wc_get_product( $p->get_id() ) );
		$this->assertNotNull( $b );
		return $b;
	}

	public function test_product_override_yes_no_empty(): void {
		$this->assertTrue( $this->make( array( '_mhmappt_self_service' => 'yes' ) )->selfService );
		$this->assertFalse( $this->make( array( '_mhmappt_self_service' => 'no' ) )->selfService );
		$this->assertNull( $this->make( array( '_mhmappt_self_service' => '' ) )->selfService );
		$this->assertNull( $this->make()->selfService );
	}

	public function test_product_cutoff_empty_falls_back_to_rule(): void {
		Rules::save(
			array(
				'cancelCutoffHours'     => 36,
				'rescheduleCutoffHours' => 6,
			)
		);
		$b = $this->make();
		$this->assertSame( 36, $b->cancelCutoffHours );
		$this->assertSame( 6, $b->rescheduleCutoffHours );
		$b = $this->make(
			array(
				'_mhmappt_cancel_cutoff_hours'     => '48',
				'_mhmappt_reschedule_cutoff_hours' => '0',
			)
		);
		$this->assertSame( 48, $b->cancelCutoffHours );
		$this->assertSame( 0, $b->rescheduleCutoffHours );
	}

	public function test_tab_save_writes_three_metas_and_rejects_bad_without_writing(): void {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$p = new \WC_Product_Simple();
		$p->set_name( 'X' );
		$p->set_regular_price( '10' );
		$p->save();
		$id     = $p->get_id();
		$base   = array(
			'_mhmappt_enabled'   => 'yes',
			'_mhmappt_duration'  => '30',
			'_mhmappt_min_slots' => '1',
			'_mhmappt_max_slots' => '1',
		);
		$submit = static function ( int $id, array $post ): void {
			$_POST = $post + array( 'woocommerce_meta_nonce' => wp_create_nonce( 'woocommerce_save_data' ) );
			ProductTab::save( $id );
			$_POST = array();
		};
		$submit(
			$id,
			$base + array(
				'_mhmappt_self_service'            => 'yes',
				'_mhmappt_cancel_cutoff_hours'     => '12',
				'_mhmappt_reschedule_cutoff_hours' => '',
			)
		);
		$q = wc_get_product( $id );
		$this->assertSame( 'yes', $q->get_meta( '_mhmappt_self_service' ) );
		$this->assertSame( '12', $q->get_meta( '_mhmappt_cancel_cutoff_hours' ) );
		$this->assertSame( '', $q->get_meta( '_mhmappt_reschedule_cutoff_hours' ) );
		$submit(
			$id,
			$base + array(
				'_mhmappt_self_service'        => 'no',
				'_mhmappt_cancel_cutoff_hours' => '721',
			)
		);
		$q = wc_get_product( $id );
		$this->assertSame( 'yes', $q->get_meta( '_mhmappt_self_service' ) );
		$this->assertSame( '12', $q->get_meta( '_mhmappt_cancel_cutoff_hours' ) );
		wp_set_current_user( 0 );
	}

	public function test_absent_fields_keep_overrides_and_present_empty_clears(): void {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$p = new \WC_Product_Simple();
		$p->set_name( 'Y' );
		$p->set_regular_price( '10' );
		$p->update_meta_data( '_mhmappt_self_service', 'yes' );
		$p->update_meta_data( '_mhmappt_cancel_cutoff_hours', '12' );
		$p->update_meta_data( '_mhmappt_reschedule_cutoff_hours', '6' );
		$p->save();
		$id     = $p->get_id();
		$base   = array(
			'_mhmappt_enabled'   => 'yes',
			'_mhmappt_duration'  => '30',
			'_mhmappt_min_slots' => '1',
			'_mhmappt_max_slots' => '1',
		);
		$submit = static function ( int $id, array $post ): void {
			$_POST = $post + array( 'woocommerce_meta_nonce' => wp_create_nonce( 'woocommerce_save_data' ) );
			ProductTab::save( $id );
			$_POST = array();
		};
		$submit( $id, $base );
		$q = wc_get_product( $id );
		$this->assertSame( 'yes', $q->get_meta( '_mhmappt_self_service' ) );
		$this->assertSame( '12', $q->get_meta( '_mhmappt_cancel_cutoff_hours' ) );
		$this->assertSame( '6', $q->get_meta( '_mhmappt_reschedule_cutoff_hours' ) );
		$submit(
			$id,
			$base + array(
				'_mhmappt_self_service'            => '',
				'_mhmappt_cancel_cutoff_hours'     => '',
				'_mhmappt_reschedule_cutoff_hours' => '',
			)
		);
		$q = wc_get_product( $id );
		$this->assertSame( '', $q->get_meta( '_mhmappt_self_service' ) );
		$this->assertSame( '', $q->get_meta( '_mhmappt_cancel_cutoff_hours' ) );
		$this->assertSame( '', $q->get_meta( '_mhmappt_reschedule_cutoff_hours' ) );
		wp_set_current_user( 0 );
	}
}
