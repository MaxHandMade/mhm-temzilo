<?php
/**
 * Siparişte düzeltilen iletişim bilgisi (1.4.1): e-posta, takvim dosyası, yönetici ekranı, CSV ve kişisel veri araçları
 * siparişin güncel bilgisini kullanır; silinmiş kişinin bilgisi siparişten geri gelmez.
 *
 * @package MhmTemzilo\Tests
 */

namespace MhmTemzilo\Tests\Notify;

use MhmTemzilo\Admin\Csv;
use MhmTemzilo\Admin\RestController;
use MhmTemzilo\Db\Schema;
use MhmTemzilo\Notify\Format;
use MhmTemzilo\Notify\Ics;
use MhmTemzilo\Privacy\Eraser;
use MhmTemzilo\Privacy\Exporter;
use MhmTemzilo\Reservation\ReservationRepository;
use MhmTemzilo\Tests\Support\CheckoutFixtures;
use MhmTemzilo\Tests\Support\LifecycleFixtures;
use MhmTemzilo\Tests\Support\MailFixtures;
use MhmTemzilo\Tests\Support\TemziloTestCase;

// phpcs:disable WordPress.DB.DirectDatabaseQuery -- test kurgusu özel tabloyu doğrudan yazar.

// phpcs:disable WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- Reservation alanları sözleşmeyle camelCase.

class CorrectedContactTest extends TemziloTestCase {

	use CheckoutFixtures;
	use LifecycleFixtures;
	use MailFixtures;

	public function set_up(): void {
		parent::set_up();
		$this->set_up_checkout();
		$this->set_up_lifecycle();
		$this->set_up_mail();
	}

	public function tear_down(): void {
		$this->tear_down_mail();
		$this->tear_down_lifecycle();
		$this->tear_down_checkout();
		parent::tear_down();
	}

	/**
	 * Yanlış bilgiyle alınmış, siparişte sonradan düzeltilmiş randevu.
	 *
	 * @return array{0:int,1:int} [sipariş, rezervasyon]
	 */
	private function corrected(): array {
		global $wpdb;
		[ $oid, $ids ] = $this->booked_order( 'bacs', 'confirmed', 'paid', null, array( '2026-11-25T07:00:00Z' ) );
		$wpdb->update(
			Schema::table( 'reservations' ),
			array(
				'customer_name'  => 'Ayse Yanlis',
				'customer_email' => 'yanlis@example.test',
				'customer_phone' => '111',
			),
			array( 'id' => $ids[0] )
		);
		$o = $this->order( $oid );
		$o->set_billing_first_name( 'Ayşe' );
		$o->set_billing_last_name( 'Doğru' );
		$o->set_billing_phone( '222' );
		$o->set_billing_email( 'dogru@example.test' );
		$o->save();
		return array( $oid, $ids[0] );
	}

	public function test_every_reader_uses_the_corrected_details(): void {
		[ $oid, $id ] = $this->corrected();
		reset_phpmailer_instance();
		ReservationRepository::reschedule( $id, new \DateTimeImmutable( '2026-11-25T08:00:00Z' ), false, true );
		$to = array();
		foreach ( tests_retrieve_phpmailer_instance()->mock_sent as $mail ) {
			foreach ( $mail['to'] as $address ) {
				$to[] = $address[0];
			}
		}
		$this->assertContains( 'dogru@example.test', $to );
		$this->assertNotContains( 'yanlis@example.test', $to );

		$r   = $this->row( $id );
		$row = Format::row( $r, $this->order( $oid ) );
		$this->assertSame( array( 'Ayşe Doğru', 'dogru@example.test', '222' ), array( $row['customer_name'], $row['customer_email'], $row['customer_phone'] ) );
		$this->assertSame(
			array(
				'name'  => 'Ayşe Doğru',
				'phone' => '222',
				'email' => 'dogru@example.test',
			),
			RestController::dto( $r )['customer']
		);
		$ics = str_replace( "\r\n ", '', Ics::build( $r, 'REQUEST' ) );
		$this->assertStringContainsString( 'mailto:dogru@example.test', $ics );
		$csv = Csv::build( array() );
		$this->assertStringContainsString( 'dogru@example.test', $csv );
		$this->assertStringNotContainsString( 'yanlis', $csv );
	}

	public function test_privacy_tools_find_the_row_by_the_corrected_address(): void {
		[ , $id ] = $this->corrected();
		$items    = Exporter::export( 'dogru@example.test' )['data'];
		$this->assertContains( 'mhmtemzilo-reservation-' . $id, array_column( $items, 'item_id' ) );
		$this->assertContains( 'mhmtemzilo-events', array_column( $items, 'group_id' ) );
		$this->assertSame( array(), Exporter::export( 'ilgisiz@example.test' )['data'] );

		$out = Eraser::erase( 'dogru@example.test' );
		$this->assertTrue( $out['items_removed'] );
		$this->assertTrue( $out['done'] );
		$r = $this->row( $id );
		$this->assertSame( array( '', '', '' ), array( $r->customerName, $r->customerEmail, $r->customerPhone ) );
		$this->assertFalse( Eraser::erase( 'dogru@example.test' )['items_removed'], 'boşaltılmış satır yeniden eşleşmez' );
	}

	public function test_erased_or_anonymised_details_never_come_back_from_the_order(): void {
		[ $oid, $id ] = $this->corrected();
		$o            = $this->order( $oid );
		$o->update_meta_data( '_anonymized', 'yes' );
		$o->set_billing_email( 'deleted@site.invalid' );
		$o->save();
		$this->assertSame( 'yanlis@example.test', RestController::dto( $this->row( $id ) )['customer']['email'], 'WC anonim siparişinin yer tutucusu kullanılmaz' );
		$o->delete_meta_data( '_anonymized' );
		$o->set_billing_email( 'dogru@example.test' );
		$o->save();
		ReservationRepository::scrubPersonal( array( $id ) );
		$this->assertSame(
			array(
				'name'  => '',
				'phone' => '',
				'email' => '',
			),
			RestController::dto( $this->row( $id ) )['customer']
		);
		$this->assertStringNotContainsString( 'dogru@example.test', Csv::build( array() ) );
		$this->assertStringNotContainsString( 'ATTENDEE', Ics::build( $this->row( $id ), 'REQUEST' ) );
	}
}
