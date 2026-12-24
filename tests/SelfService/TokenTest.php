<?php
/**
 * Siparişe bağlı HMAC belirteci testleri (1.3.0, spec §3.2.6).
 *
 * @package MhmTemzilo\Tests
 */

// phpcs:disable WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode, WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- belirteç URL güvenli taşıma; kod gizleme yok.

namespace MhmTemzilo\Tests\SelfService;

use MhmTemzilo\Db\Schema;
use MhmTemzilo\Reservation\ReservationRepository;
use MhmTemzilo\SelfService\Token;
use MhmTemzilo\Support\Clock;
use MhmTemzilo\Tests\Support\TemziloTestCase;

// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- test yardımcıları özel tabloları doğrudan yazar.

class TokenTest extends TemziloTestCase {

	public function tear_down(): void {
		remove_all_filters( 'salt' );
		Clock::freeze( null );
		parent::tear_down();
	}

	private static function utc( string $s ): \DateTimeImmutable {
		return new \DateTimeImmutable( $s, new \DateTimeZone( 'UTC' ) );
	}

	/**
	 * Misafir sipariş + n rezervasyon satırı.
	 *
	 * @param int $n Satır sayısı.
	 * @return array{0:\WC_Order,1:list<int>}
	 */
	private function booked( int $n = 2 ): array {
		$o = wc_create_order();
		$o->set_billing_email( 'ayse@example.test' );
		$o->save();
		$ids = array();
		for ( $i = 0; $i < $n; $i++ ) {
			$ids[] = $this->row( $o->get_id(), 9100, self::next_day() );
		}
		return array( $o, $ids );
	}

	/**
	 * Her satır ayrı güne düşer (aynı kaynakta çakışma olmasın).
	 */
	private static function next_day(): int {
		static $d = 0;
		return ++$d;
	}

	private function row( int $order_id, int $product_id, int $day ): int {
		$res = ReservationRepository::claim(
			array(
				'product_id'    => $product_id,
				'order_id'      => $order_id,
				'order_item_id' => 1,
				'calendars'     => array( 1 ),
				'slots'         => array( self::utc( sprintf( '2027-%02d-%02d 10:00:00', 1 + intdiv( $day, 28 ), 1 + ( $day % 28 ) ) ) ),
				'duration'      => 60,
				'buffer'        => 0,
				'status'        => 'confirmed',
				'payment_state' => 'paid',
			)
		);
		return (int) $res[0];
	}

	private function bump( int $id ): void {
		global $wpdb;
		$wpdb->query( $wpdb->prepare( 'UPDATE %i SET sequence = sequence + 1 WHERE id = %d', Schema::table( 'reservations' ), $id ) );
	}

	private static function b64u( string $raw ): string {
		return rtrim( strtr( base64_encode( $raw ), '+/', '-_' ), '=' );
	}

	public function test_round_trip(): void {
		list( $o ) = $this->booked();
		$auth      = Token::issue( $o );
		$this->assertTrue( Token::verify( $auth, $o ) );
		$this->assertSame( $o->get_id(), Token::orderIdOf( $auth ) );
		$this->assertDoesNotMatchRegularExpression( '/[+\/=]/', $auth );
	}

	public function test_expired(): void {
		list( $o ) = $this->booked();
		Clock::freeze( self::utc( '2026-12-01 10:00:00' ) );
		$auth = Token::issue( $o );
		Clock::freeze( self::utc( '2026-12-01 10:30:00' ) );
		$this->assertTrue( Token::verify( $auth, $o ) );
		Clock::freeze( self::utc( '2026-12-01 10:30:01' ) );
		$this->assertFalse( Token::verify( $auth, $o ) );
	}

	public function test_sequence_change_invalidates(): void {
		list( $o, $ids ) = $this->booked();
		$auth            = Token::issue( $o );
		$this->bump( $ids[1] );
		$this->assertFalse( Token::verify( $auth, $o ) );
	}

	public function test_row_added_or_removed_invalidates(): void {
		list( $o, $ids ) = $this->booked();
		$auth            = Token::issue( $o );
		$this->row( $o->get_id(), 9100, self::next_day() );
		$this->assertFalse( Token::verify( $auth, $o ) );

		list( $o2, $ids2 ) = $this->booked();
		$auth2             = Token::issue( $o2 );
		global $wpdb;
		$wpdb->delete( Schema::table( 'reservations' ), array( 'id' => $ids2[0] ) );
		$this->assertFalse( Token::verify( $auth2, $o2 ) );
	}

	public function test_prefix_domain_separation(): void {
		list( $o ) = $this->booked();
		$exp       = Clock::now()->getTimestamp() + 600;
		$fp        = Token::fingerprint( $o->get_id() );
		$sig       = hash_hmac( 'sha256', $o->get_id() . '.' . $exp . '|' . $fp . '|' . $o->get_order_key(), wp_salt( 'auth' ) );
		$auth      = self::b64u( $o->get_id() . '.' . $exp . '.' . $sig );
		$this->assertFalse( Token::verify( $auth, $o ) );
	}

	public function test_tampered_signature(): void {
		list( $o ) = $this->booked();
		$parts     = explode( '.', (string) base64_decode( strtr( Token::issue( $o ), '-_', '+/' ), true ) );
		$parts[2]  = ( 'a' === $parts[2][0] ? 'b' : 'a' ) . substr( $parts[2], 1 );
		$this->assertFalse( Token::verify( self::b64u( implode( '.', $parts ) ), $o ) );
		$this->assertFalse( Token::verify( '', $o ) );
		$this->assertFalse( Token::verify( '!!!', $o ) );
		$this->assertFalse( Token::verify( self::b64u( '1.2' ), $o ) );
		$parts    = explode( '.', (string) base64_decode( strtr( Token::issue( $o ), '-_', '+/' ), true ) );
		$parts[2] = strtoupper( $parts[2] );
		$this->assertFalse( Token::verify( self::b64u( implode( '.', $parts ) ), $o ) );
	}

	public function test_other_order_key(): void {
		list( $o ) = $this->booked();
		$auth      = Token::issue( $o );
		$o->set_order_key( 'wc_order_changedkey1' );
		$o->save();
		$this->assertFalse( Token::verify( $auth, $o ) );
	}

	public function test_order_id_mismatch(): void {
		list( $a ) = $this->booked();
		list( $b ) = $this->booked();
		$this->assertFalse( Token::verify( Token::issue( $a ), $b ) );
	}

	public function test_salt_change_invalidates(): void {
		list( $o ) = $this->booked();
		$auth      = Token::issue( $o );
		add_filter( 'salt', static fn( $salt ) => $salt . 'x' );
		$this->assertFalse( Token::verify( $auth, $o ) );
	}

	public function test_not_stored(): void {
		global $wpdb;
		list( $o ) = $this->booked();
		$auth      = Token::issue( $o );
		$sig       = explode( '.', (string) base64_decode( strtr( $auth, '-_', '+/' ), true ) )[2];
		$this->assertSame( 0, (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->options} WHERE option_value LIKE %s", '%' . $wpdb->esc_like( $sig ) . '%' ) ) );
		$this->assertSame( 0, (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->postmeta} WHERE meta_value LIKE %s", '%' . $wpdb->esc_like( $sig ) . '%' ) ) );
		$this->assertSame( 0, (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->prefix}wc_orders_meta WHERE meta_value LIKE %s", '%' . $wpdb->esc_like( $sig ) . '%' ) ) );
	}

	public function test_non_active_row_added_invalidates(): void {
		list( $o, $ids ) = $this->booked();
		$auth            = Token::issue( $o );
		$extra           = $this->row( $o->get_id(), 9100, self::next_day() );
		global $wpdb;
		$wpdb->update( Schema::table( 'reservations' ), array( 'status' => 'cancelled' ), array( 'id' => $extra ) );
		$this->assertFalse( Token::verify( $auth, $o ) );
	}

	public function test_canonical_encoding_only(): void {
		// Artık biti olan (bayt sayısı 3'ün katı olmayan) belirteç: exp 10 ya da 11 haneli olunca uzunluk 1 değişir, biri mutlaka uygundur.
		list( $o ) = $this->booked( 1 );
		$auth      = '';
		$raw       = '';
		foreach ( array( '2026-12-01 10:00:00', '2300-01-01 10:00:00' ) as $at ) {
			Clock::freeze( self::utc( $at ) );
			$auth = Token::issue( $o );
			$raw  = (string) base64_decode( strtr( $auth, '-_', '+/' ), true );
			if ( 0 !== strlen( $raw ) % 3 ) {
				break;
			}
		}
		if ( 0 === strlen( $raw ) % 3 ) {
			$this->fail( 'no usable token length' );
		}
		list( $id, $exp, $sig ) = explode( '.', $raw );
		$this->assertFalse( Token::verify( self::b64u( '0' . $id . '.' . $exp . '.' . $sig ), $o ) );
		$this->assertNull( Token::orderIdOf( self::b64u( '0' . $id . '.' . $exp . '.' . $sig ) ) );
		$this->assertFalse(
			Token::verify(
				self::b64u(
					$raw . '
'
				),
				$o
			)
		);
		$this->assertFalse( Token::verify( $auth . '=', $o ) );
		// Son karakterin artık bitleri değişmiş varyant: aynı baytlara çözülür ama kanonik değildir.
		$map = 'ABCDEFGHIJKLMNOPQRSTUVWXYZabcdefghijklmnopqrstuvwxyz0123456789-_';
		$pos = strpos( $map, substr( $auth, -1 ) );
		$alt = substr( $auth, 0, -1 ) . $map[ $pos ^ 1 ];
		$this->assertFalse( Token::verify( $alt, $o ) );
	}
}
