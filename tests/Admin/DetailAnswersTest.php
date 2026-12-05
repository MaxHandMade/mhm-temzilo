<?php
/**
 * Yönetici ayrıntı yanıtında `answers` (liste yanıtında yok) ve sipariş kutusunda kısa liste.
 *
 * @package MhmTemzilo\Tests
 */

namespace MhmTemzilo\Tests\Admin;

use MhmTemzilo\Front\OrderDisplay;
use MhmTemzilo\Reservation\ReservationRepository;
use MhmTemzilo\Tests\Support\CheckoutFixtures;
use MhmTemzilo\Tests\Support\LifecycleFixtures;
use MhmTemzilo\Tests\Support\TemziloTestCase;

class DetailAnswersTest extends TemziloTestCase {

	use CheckoutFixtures;
	use LifecycleFixtures;

	private const NS = '/mhmtemzilo/v1/admin';

	public function set_up(): void {
		parent::set_up();
		$this->set_up_checkout();
		$this->set_up_lifecycle();
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
	}

	public function tear_down(): void {
		wp_set_current_user( 0 );
		$this->tear_down_lifecycle();
		$this->tear_down_checkout();
		parent::tear_down();
	}

	/**
	 * Cevaplar.
	 *
	 * @return list<array<string,mixed>>
	 */
	private static function answers(): array {
		return array(
			array(
				'id'    => 'rooms',
				'label' => 'How many rooms?',
				'type'  => 'select',
				'value' => '3',
			),
			array(
				'id'    => 'pets',
				'label' => 'Pets <u>here</u>',
				'type'  => 'checkbox',
				'value' => false,
			),
		);
	}

	/**
	 * Cevaplı onaylı sipariş randevusu.
	 *
	 * @return array{0:int,1:int}
	 */
	private function booked(): array {
		[ $oid, $ids ] = $this->booked_order( 'bacs', 'confirmed', 'paid', null );
		global $wpdb;
		$wpdb->update( \MhmTemzilo\Db\Schema::table( 'reservations' ), array( 'answers' => wp_json_encode( self::answers() ) ), array( 'id' => $ids[0] ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- test.
		return array( $oid, $ids[0] );
	}

	private function get( string $path ): array {
		$res = rest_do_request( new \WP_REST_Request( 'GET', self::NS . $path ) );
		$this->assertSame( 200, $res->get_status() );
		return (array) json_decode( (string) wp_json_encode( $res->get_data() ), true );
	}

	public function test_detail_has_answers_and_list_does_not(): void {
		[ , $id ] = $this->booked();
		$d        = $this->get( '/appointments/' . $id );
		$this->assertSame(
			array(
				array(
					'label' => 'How many rooms?',
					'value' => '3',
				),
				array(
					'label' => 'Pets <u>here</u>',
					'value' => 'No',
				),
			),
			$d['answers']
		);
		$list = $this->get( '/appointments' );
		foreach ( $list['items'] as $item ) {
			$this->assertArrayNotHasKey( 'answers', $item );
		}
	}

	public function test_detail_without_answers_returns_empty_list(): void {
		[ , $ids ] = $this->booked_order( 'bacs', 'confirmed', 'paid', null );
		$this->assertSame( array(), $this->get( '/appointments/' . $ids[0] )['answers'] );
	}

	public function test_metabox_prints_escaped_short_list(): void {
		[ $oid ] = $this->booked();
		ob_start();
		OrderDisplay::renderMetabox( wc_get_order( $oid ) );
		$html = (string) ob_get_clean();
		$this->assertStringContainsString( 'How many rooms?', $html );
		$this->assertStringContainsString( 'Pets &lt;u&gt;here&lt;/u&gt;', $html );
		$this->assertStringNotContainsString( '<u>', $html );
	}

	public function test_metabox_without_answers_has_no_list(): void {
		[ $oid ] = $this->booked_order( 'bacs', 'confirmed', 'paid', null );
		ob_start();
		OrderDisplay::renderMetabox( wc_get_order( $oid ) );
		$this->assertStringNotContainsString( 'mhmtemzilo-metabox-answers', (string) ob_get_clean() );
	}
}
