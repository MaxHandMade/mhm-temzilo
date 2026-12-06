<?php
/**
 * Yönetim bağlantısı e-postası (1.3.0, spec §3.2.9 / §3.2.6).
 *
 * @package MhmTemzilo\Tests
 */

namespace MhmTemzilo\Tests\SelfService;

use MhmTemzilo\Db\Schema;
use MhmTemzilo\Notify\Emails;
use MhmTemzilo\Tests\Support\CheckoutFixtures;
use MhmTemzilo\Tests\Support\LifecycleFixtures;
use MhmTemzilo\Tests\Support\MailFixtures;
use MhmTemzilo\Tests\Support\TemziloTestCase;

// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- test: özel tabloyu doğrudan yazar.

class ManageLinkEmailTest extends TemziloTestCase {

	use CheckoutFixtures;
	use LifecycleFixtures;
	use MailFixtures;

	private const URL = 'https://example.test/manage/?t=abc';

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

	public function test_goes_to_billing_email_not_snapshot(): void {
		global $wpdb;
		[ $oid, $ids ] = $this->booked_order( 'cod', 'confirmed', 'on_site', null );
		$wpdb->update( Schema::table( 'reservations' ), array( 'customer_email' => 'snapshot@example.test' ), array( 'id' => $ids[0] ) );
		$this->assertTrue( Emails::manageLink( wc_get_order( $oid ), self::URL ) );
		$mail = $this->sent_of( 'mhmappt_customer_manage_link' );
		$this->assertCount( 1, $mail );
		$this->assertSame( 'ayse@example.test', $mail[0]['to'] );
		$this->assertSame( array(), $mail[0]['ics'], 'ek yok' );
		$this->assertSame( 'Your link to change or cancel your booking', $mail[0]['subject'] );
	}

	public function test_body_has_url_and_30_minute_line(): void {
		[ $oid ] = $this->booked_order( 'cod', 'confirmed', 'on_site', null );
		$this->assertTrue( Emails::manageLink( wc_get_order( $oid ), self::URL ) );
		$body = $this->sent_of( 'mhmappt_customer_manage_link' )[0]['body'];
		$this->assertStringContainsString( self::URL, $body );
		$this->assertStringContainsString( 'The link works for 30 minutes and only once.', $body );
		$this->assertStringContainsString( '10:00–10:30', $body, 'ortak ayrıntı tablosu' );
	}

	public function test_manage_link_returns_false_when_email_disabled(): void {
		[ $oid ]    = $this->booked_order( 'cod', 'confirmed', 'on_site', null );
		$this->sent = array(); // Kurgu onay e-postalarını zaten gönderdi.
		$this->assertTrue( Emails::isEnabled( 'Temzilo_Customer_Manage_Link' ) );
		$email          = WC()->mailer()->get_emails()['Temzilo_Customer_Manage_Link'];
		$email->enabled = 'no'; // WC ayarı (`enabled`) kurucuda bu özelliğe okunur.
		$this->assertFalse( Emails::isEnabled( 'Temzilo_Customer_Manage_Link' ) );
		$this->assertFalse( Emails::manageLink( wc_get_order( $oid ), self::URL ) );
		$this->assertSame( array(), $this->sent );
		$email->enabled = 'yes';
	}
}
