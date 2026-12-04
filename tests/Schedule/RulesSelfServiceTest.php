<?php
/**
 * Kendi kendine hizmet kuralları testleri (1.3.0).
 *
 * @package MhmTemzilo\Tests
 */

namespace MhmTemzilo\Tests\Schedule;

use MhmTemzilo\Schedule\Rules;
use MhmTemzilo\Tests\Support\TemziloTestCase;

// phpcs:disable WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase, WordPress.NamingConventions.ValidVariableName.PropertyNotSnakeCase, WordPress.NamingConventions.ValidVariableName.VariableNotSnakeCase -- alan adları sözleşmeyle camelCase (spec §5).

class RulesSelfServiceTest extends TemziloTestCase {

	public function test_defaults(): void {
		$r = Rules::load();
		$this->assertFalse( $r->selfServiceOn );
		$this->assertTrue( $r->selfCancelOn );
		$this->assertSame( 24, $r->cancelCutoffHours );
		$this->assertSame( 24, $r->rescheduleCutoffHours );
		$this->assertSame( 1, $r->maxCustomerReschedules );
	}

	public function test_bounds_rejected(): void {
		$this->assertWPError( Rules::save( array( 'cancelCutoffHours' => 721 ) ) );
		$this->assertWPError( Rules::save( array( 'cancelCutoffHours' => -1 ) ) );
		$this->assertWPError( Rules::save( array( 'rescheduleCutoffHours' => 721 ) ) );
		$this->assertWPError( Rules::save( array( 'rescheduleCutoffHours' => -1 ) ) );
		$this->assertWPError( Rules::save( array( 'maxCustomerReschedules' => 11 ) ) );
		$this->assertWPError( Rules::save( array( 'maxCustomerReschedules' => -1 ) ) );
		$this->assertSame( 24, Rules::load()->cancelCutoffHours );
		$this->assertNotWPError(
			Rules::save(
				array(
					'cancelCutoffHours'      => 720,
					'rescheduleCutoffHours'  => 0,
					'maxCustomerReschedules' => 10,
				)
			)
		);
	}

	public function test_put_admin_rules_accepts_new_fields(): void {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$put = static function ( array $body ): \WP_REST_Response {
			$r = new \WP_REST_Request( 'PUT', '/mhmtemzilo/v1/admin/rules' );
			$r->set_header( 'Content-Type', 'application/json' );
			$r->set_body( (string) wp_json_encode( $body ) );
			return rest_do_request( $r );
		};
		$res = $put(
			array(
				'selfServiceOn'          => true,
				'selfCancelOn'           => false,
				'cancelCutoffHours'      => 48,
				'rescheduleCutoffHours'  => 12,
				'maxCustomerReschedules' => 3,
			)
		);
		$this->assertSame( 200, $res->get_status() );
		$d = $res->get_data();
		$this->assertTrue( $d['selfServiceOn'] );
		$this->assertFalse( $d['selfCancelOn'] );
		$this->assertSame( 48, $d['cancelCutoffHours'] );
		$r = Rules::load();
		$this->assertSame( 12, $r->rescheduleCutoffHours );
		$this->assertSame( 3, $r->maxCustomerReschedules );
		$this->assertSame( 400, $put( array( 'cancelCutoffHours' => 721 ) )->get_status() );
		wp_set_current_user( 0 );
	}

	public function test_old_saved_option_gets_defaults(): void {
		update_option( Rules::OPTION, array( 'leadHours' => 5 ) );
		$r = Rules::load();
		$this->assertSame( 5, $r->leadHours );
		$this->assertFalse( $r->selfServiceOn );
		$this->assertTrue( $r->selfCancelOn );
		$this->assertSame( 24, $r->cancelCutoffHours );
		$this->assertSame( 1, $r->maxCustomerReschedules );
	}
}
