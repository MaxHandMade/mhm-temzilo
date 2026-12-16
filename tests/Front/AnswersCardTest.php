<?php
/**
 * Müşteri kartında "Your answers" (tuval 18): öz hizmet kapalıyken de görünür; cevapsız kart 1.2.1 ile bayt eşit.
 *
 * @package MhmTemzilo\Tests
 */

namespace MhmTemzilo\Tests\Front;

use MhmTemzilo\Db\Schema;
use MhmTemzilo\Front\OrderDisplay;
use MhmTemzilo\Schedule\Rules;
use MhmTemzilo\Tests\Support\CheckoutFixtures;
use MhmTemzilo\Tests\Support\LifecycleFixtures;
use MhmTemzilo\Tests\Support\SelfServiceFixtures;
use MhmTemzilo\Tests\Support\TemziloTestCase;

class AnswersCardTest extends TemziloTestCase {

	use SelfServiceFixtures;

	public function set_up(): void {
		parent::set_up();
		$this->set_up_self_service();
		wp_dequeue_script( 'mhmtemzilo-manage' );
		wp_deregister_script( 'mhmtemzilo-manage' );
	}

	public function tear_down(): void {
		$this->tear_down_self_service();
		parent::tear_down();
	}

	/**
	 * Cevapları satırlara yazar.
	 *
	 * @param array<int,int> $ids Satırlar.
	 */
	private function store( array $ids ): void {
		global $wpdb;
		$json = (string) wp_json_encode(
			array(
				array(
					'id'    => 'rooms',
					'label' => 'How many rooms?',
					'type'  => 'select',
					'value' => '3',
				),
				array(
					'id'    => 'pets',
					'label' => 'Pets <u>x</u>',
					'type'  => 'checkbox',
					'value' => true,
				),
				array(
					'id'    => 'notes',
					'label' => 'Notes',
					'type'  => 'textarea',
					'value' => "line1\nline2 <i>z</i>",
				),
			)
		);
		foreach ( $ids as $id ) {
			$wpdb->update( Schema::table( 'reservations' ), array( 'answers' => $json ), array( 'id' => $id ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- test.
		}
	}

	private function page( int $oid ): string {
		ob_start();
		OrderDisplay::render( $this->order( $oid ) );
		return (string) ob_get_clean();
	}

	public function test_answers_show_when_self_service_is_disabled(): void {
		Rules::save( array( 'selfServiceOn' => false ) );
		[ $oid, $ids ] = $this->guest_booking();
		$before        = $this->page( $oid );
		$this->store( $ids );
		$html = $this->page( $oid );
		$this->assertStringNotContainsString( 'Your answers', $before );
		$this->assertStringContainsString( '<details class="mhmtemzilo-appointment__answers" open>', $html );
		$this->assertStringContainsString( '<summary>Your answers</summary>', $html );
		$this->assertStringContainsString( '<dt>How many rooms?</dt><dd>3</dd>', $html );
		$this->assertStringContainsString( '<dt>Pets &lt;u&gt;x&lt;/u&gt;</dt><dd>Yes</dd>', $html );
		// WP 7.2 wp_kses rewrites nl2br's "<br />" as "<br>"; both are the same line break.
		$this->assertMatchesRegularExpression( '#line1<br ?/?>#', $html );
		$this->assertStringContainsString( 'line2 &lt;i&gt;z&lt;/i&gt;', $html );
		$this->assertStringNotContainsString( 'mhmtemzilo-manage', $html, 'gri kutu / düğme yok' );
	}

	public function test_same_snapshot_on_two_rows_prints_once(): void {
		Rules::save( array( 'selfServiceOn' => false ) );
		[ $oid, $ids ] = $this->guest_booking( array( '2026-11-17T07:00:00Z', '2026-11-17T08:00:00Z' ) );
		$this->store( $ids );
		$this->assertSame( 1, substr_count( $this->page( $oid ), '<summary>Your answers</summary>' ) );
	}

	public function test_card_without_answers_is_unchanged_when_disabled(): void {
		Rules::save( array( 'selfServiceOn' => false ) );
		[ $oid ] = $this->guest_booking();
		$html    = $this->page( $oid );
		$this->assertStringEndsWith( '</section>', trim( $html ) );
		$this->assertStringNotContainsString( '<details', $html );
	}
}
