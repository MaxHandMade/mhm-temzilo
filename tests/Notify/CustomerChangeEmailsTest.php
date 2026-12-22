<?php
/**
 * 1.3.0 e-postaları: yönetici "müşteri değişikliği", müşteri iptal metni, "View or change" bağlantısı (spec §3.2.9).
 *
 * @package MhmTemzilo\Tests
 */

namespace MhmTemzilo\Tests\Notify;

use MhmTemzilo\Notify\Emails;
use MhmTemzilo\Notify\Format;
use MhmTemzilo\Reservation\ReservationRepository;
use MhmTemzilo\Schedule\Rules;
use MhmTemzilo\Tests\Support\CheckoutFixtures;
use MhmTemzilo\Tests\Support\LifecycleFixtures;
use MhmTemzilo\Tests\Support\MailFixtures;
use MhmTemzilo\Tests\Support\TemziloTestCase;

// phpcs:disable WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- Reservation alanları sözleşmeyle camelCase.

class CustomerChangeEmailsTest extends TemziloTestCase {

	use CheckoutFixtures;
	use LifecycleFixtures;
	use MailFixtures;

	public function set_up(): void {
		parent::set_up();
		$this->set_up_checkout();
		$this->set_up_lifecycle();
		$this->set_up_mail();
		update_option( 'admin_email', 'admin@example.org' );
	}

	public function tear_down(): void {
		remove_all_filters( 'mhmtemzilo_self_service_allowed' );
		$this->tear_down_mail();
		$this->tear_down_lifecycle();
		$this->tear_down_checkout();
		parent::tear_down();
	}

	private function self_service_on(): void {
		Rules::save(
			array(
				'selfServiceOn' => true,
				'selfCancelOn'  => true,
			)
		);
	}

	public function test_pay_on_site_cancel_mail_has_no_refund_sentence(): void {
		[ , $ids ]  = $this->booked_order( 'cod', 'confirmed', 'on_site', null );
		$this->sent = array();
		$this->assertTrue( ReservationRepository::setStatus( $ids[0], 'cancelled', null, array( 'reason' => 'customer' ) ) );
		$mail = $this->sent_of( 'mhmappt_customer_cancelled' );
		$this->assertCount( 1, $mail );
		$this->assertStringContainsString( 'You cancelled your booking.', $mail[0]['body'] );
		$this->assertStringNotContainsString( 'refund', $mail[0]['body'] );
	}

	public function test_customer_cancel_mail_only_triggering_row(): void {
		[ $oid, $ids ] = $this->booked_order( 'bacs', 'confirmed', 'paid', null, array( '2026-11-17T07:00:00Z', '2026-11-17T07:30:00Z' ) );
		$this->assertTrue( ReservationRepository::setStatus( $ids[1], 'cancelled', null, array( 'reason' => 'admin', 'notify' => false ) ) ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing.AssociativeArrayFound
		$this->sent = array();
		$this->assertTrue( ReservationRepository::setStatus( $ids[0], 'cancelled', null, array( 'reason' => 'customer' ) ) );

		$mail = $this->sent_of( 'mhmappt_customer_cancelled' );
		$this->assertCount( 1, $mail );
		$this->assertStringContainsString( '10:00–10:30', $mail[0]['body'] );
		$this->assertStringNotContainsString( '10:30–11:00', $mail[0]['body'], 'kardeş satır bu e-postada yok' );
		$this->assertStringContainsString( 'You cancelled your booking.', $mail[0]['body'] );
		$this->assertStringContainsString( 'Your payment is not refunded automatically. Please contact the shop about any refund.', $mail[0]['body'] );
		$this->assertGreaterThan( 0, $oid );
	}

	public function test_free_booking_cancel_mail_has_no_refund_sentence(): void {
		[ $oid, $ids ] = $this->booked_order( 'bacs', 'confirmed', 'free', null );
		$o             = wc_get_order( $oid );
		$o->set_total( '0' );
		$o->save();
		foreach ( array( 'html', 'plain' ) as $type ) {
			$r = ReservationRepository::find( $ids[0] );
			$this->assertNotNull( $r );
			$html = wc_get_template_html(
				( 'plain' === $type ? 'emails/plain/' : 'emails/' ) . 'mhmtemzilo-customer-cancelled.php',
				array(
					'email_heading'      => 'H',
					'additional_content' => '',
					'bookings'           => array( Format::row( $r, $o ) ),
					'order'              => $o,
					'order_number'       => (string) $oid,
					'order_url'          => '',
					'reason'             => 'customer',
					'refund_note'        => false,
					'has_ics'            => false,
					'sent_to_admin'      => false,
					'plain_text'         => 'plain' === $type,
					'email'              => WC()->mailer()->get_emails()['Temzilo_Customer_Cancelled'],
				),
				'',
				MHMTEMZILO_DIR . '/templates/'
			);
			$this->assertStringContainsString( 'You cancelled your booking.', $html, $type );
			$this->assertStringNotContainsString( 'refund', $html, $type );
		}
		$this->sent = array();
		$this->assertTrue( ReservationRepository::setStatus( $ids[0], 'cancelled', null, array( 'reason' => 'customer' ) ) );
		$mail = $this->sent_of( 'mhmappt_customer_cancelled' );
		$this->assertCount( 1, $mail );
		$this->assertStringNotContainsString( 'refund', $mail[0]['body'] );
	}

	public function test_other_reasons_text_unchanged(): void {
		[ $oid ]    = $this->booked_order( 'cod', 'confirmed', 'on_site', null );
		$this->sent = array();
		wc_get_order( $oid )->update_status( 'cancelled' );
		$mail = $this->sent_of( 'mhmappt_customer_cancelled' );
		$this->assertCount( 1, $mail );
		$this->assertStringContainsString( 'Your booking has been cancelled.', $mail[0]['body'] );
		$this->assertStringNotContainsString( 'You cancelled your booking.', $mail[0]['body'] );
		$this->assertStringNotContainsString( 'not refunded automatically', $mail[0]['body'] );
	}

	public function test_admin_customer_change_cancel_and_move_bodies(): void {
		[ , $ids ] = $this->booked_order( 'cod', 'confirmed', 'on_site', null );
		$r         = ReservationRepository::find( $ids[0] );
		$this->assertNotNull( $r );

		Emails::customerChanged( $r, 'cancel', null );
		$cancel = $this->sent_of( 'mhmappt_admin_customer_change' );
		$this->assertCount( 1, $cancel );
		$this->assertSame( 'admin@example.org', $cancel[0]['to'] );
		$this->assertStringContainsString( 'Customer cancelled: ', $cancel[0]['subject'] );
		$this->assertStringContainsString( '(order #', $cancel[0]['subject'] );
		$this->assertStringContainsString( 'The customer cancelled this booking. No payment will be collected on site.', $cancel[0]['body'] );
		$this->assertStringNotContainsStringIgnoringCase( 'refund', $cancel[0]['body'], 'işletmede ödenecek randevuda iade istenmez' );

		$this->sent = array();
		$from       = new \DateTimeImmutable( '2026-11-18T08:00:00Z' );
		Emails::customerChanged( $r, 'reschedule', $from );
		$move = $this->sent_of( 'mhmappt_admin_customer_change' );
		$this->assertCount( 1, $move );
		$this->assertStringContainsString( 'Customer moved: ', $move[0]['subject'] );
		$this->assertStringContainsString( 'The customer moved this booking from ' . Format::whenAt( $from ) . ' to ' . Format::when( $r ) . '.', $move[0]['body'] );
		$this->assertStringNotContainsString( 'refund it in WooCommerce', $move[0]['body'] );
	}

	public function test_admin_customer_cancel_mail_follows_the_payment_state(): void {
		[ , $paid ] = $this->booked_order( 'bacs', 'confirmed', 'paid', null );
		Emails::customerChanged( ReservationRepository::find( $paid[0] ), 'cancel', null );
		$this->assertStringContainsString( 'The customer paid for this booking. Refund it in WooCommerce if your policy allows it.', $this->sent_of( 'mhmappt_admin_customer_change' )[0]['body'] );

		$this->sent     = array();
		[ $oid, $free ] = $this->booked_order( 'bacs', 'confirmed', 'free', null, array( '2026-11-17T08:00:00Z' ) );
		$order          = wc_get_order( $oid );
		$order->set_total( '0' );
		$order->save();
		Emails::customerChanged( ReservationRepository::find( $free[0] ), 'cancel', null );
		$body = $this->sent_of( 'mhmappt_admin_customer_change' )[0]['body'];
		$this->assertStringContainsString( 'No payment was taken for this booking, so there is nothing to refund.', $body );
		$this->assertStringNotContainsString( 'Refund it in WooCommerce', $body );
	}

	public function test_view_or_change_text_only_when_can_manage(): void {
		[ $oid, $ids ] = $this->booked_order( 'cod', 'confirmed', 'on_site', null );
		$r             = ReservationRepository::find( $ids[0] );
		$order         = wc_get_order( $oid );
		$this->assertNotNull( $r );

		Emails::send( 'Temzilo_Customer_Confirmed', array( $r ), $order );
		$off = $this->sent_of( 'mhmappt_customer_confirmed' );
		$this->assertStringContainsString( 'View order #', $off[0]['body'] );
		$this->assertStringNotContainsString( 'View or change your booking', $off[0]['body'] );

		$this->self_service_on();
		$this->sent = array();
		Emails::send( 'Temzilo_Customer_Confirmed', array( $r ), $order );
		$on = $this->sent_of( 'mhmappt_customer_confirmed' );
		$this->assertStringContainsString( 'View or change your booking #', $on[0]['body'] );
		$this->assertStringNotContainsString( 'View order #', $on[0]['body'] );

		// Yönetici e-postası etkilenmez.
		$this->sent = array();
		Emails::send( 'Temzilo_Admin_New', array( $r ), $order );
		$admin = $this->sent_of( 'mhmappt_admin_new' );
		$this->assertStringNotContainsString( 'View or change', $admin[0]['body'] );
	}

	public function test_format_row_has_no_policy_call(): void {
		[ $oid, $ids ] = $this->booked_order( 'cod', 'confirmed', 'on_site', null );
		$r             = ReservationRepository::find( $ids[0] );
		$this->assertNotNull( $r );
		$this->self_service_on();
		$calls = 0;
		add_filter(
			'mhmtemzilo_self_service_allowed',
			static function ( $allowed ) use ( &$calls ) {
				++$calls;
				return $allowed;
			}
		);
		$row = Format::row( $r, wc_get_order( $oid ) );
		$this->assertSame( 0, $calls, 'Format::row politika sorgusu yapmaz' );
		$this->assertArrayNotHasKey( 'can_manage', $row );

		Emails::send( 'Temzilo_Customer_Confirmed', array( $r ), wc_get_order( $oid ) );
		$this->assertGreaterThan( 0, $calls, 'can_manage yalnız müşteri e-postası şablon verisinde hesaplanır' );

		$calls = 0;
		Rules::save( array( 'selfServiceOn' => false ) );
		Emails::send( 'Temzilo_Customer_Confirmed', array( $r ), wc_get_order( $oid ) );
		$this->assertSame( 0, $calls, 'kapalıyken Policy::decide çağrılmaz' );
	}
}
