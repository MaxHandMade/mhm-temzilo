<?php
/**
 * Hizmetin kendi haftalık saatleri (`_mhmappt_hours`): okuma, kurallar ve saat gösteren ya da kabul eden her yol.
 *
 * Mağaza (`DefaultsSeed`): Berlin (yazın UTC+2), süre 30 dk, ara 0. Genel saatler burada hafta içi 09:00–17:00; Salı 07-15
 * 10:00–11:00 kapalı, Çarşamba 07-16 kapalı, Perşembe 07-17 17:00–19:00 ve Cumartesi 07-19 10:00–13:00 ek saat. Saatler yerel yazılır.
 *
 * @package MhmTemzilo\Tests
 */

namespace MhmTemzilo\Tests\Schedule;

use Automattic\WooCommerce\StoreApi\Exceptions\RouteException;
use MhmTemzilo\Availability\HoursSource;
use MhmTemzilo\Availability\SlotCalculator;
use MhmTemzilo\Db\Schema;
use MhmTemzilo\Product\BookableProduct;
use MhmTemzilo\Reservation\ReservationRepository;
use MhmTemzilo\Schedule\ExceptionRepository;
use MhmTemzilo\Schedule\OwnHours;
use MhmTemzilo\Schedule\Rules;
use MhmTemzilo\Tests\Support\CheckoutFixtures;
use MhmTemzilo\Tests\Support\DefaultsSeed;
use MhmTemzilo\Tests\Support\TemziloTestCase;
use MhmTemzilo\Tests\Support\TestCardGateway;

// phpcs:disable WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- Reservation alanları sözleşmeyle camelCase.

class OwnHoursTest extends TemziloTestCase {

	use CheckoutFixtures;

	private const MON = DefaultsSeed::MONDAY;
	private const TUE = DefaultsSeed::TUESDAY;
	private const THU = DefaultsSeed::THURSDAY;
	private const SAT = DefaultsSeed::SATURDAY;

	/**
	 * Çekirdek seçenekleri yedeği.
	 *
	 * @var array<string,mixed>
	 */
	private array $core_options = array();

	private int $product;

	public function set_up(): void {
		parent::set_up();
		$this->core_options = DefaultsSeed::core_options();
		$this->set_up_checkout();
		DefaultsSeed::shop( 0 );
		$this->general( self::week( array_fill( 0, 5, array( '09:00-17:00' ) ) ) );
		$this->product = DefaultsSeed::product( 1 );
	}

	public function tear_down(): void {
		wp_set_current_user( 0 );
		$this->tear_down_checkout();
		DefaultsSeed::restore_core_options( $this->core_options );
		parent::tear_down();
	}

	// ------------------------------------------------------------------------------------------------ yardımcılar

	/**
	 * Hafta düzeni.
	 *
	 * @param array<int,string[]> $days Gün (0 = Pazartesi) → aralıklar ("09:00-17:00"); verilmeyen gün kapalı.
	 * @return list<list<array{from:string,to:string}>>
	 */
	private static function week( array $days ): array {
		$out = array_fill( 0, 7, array() );
		foreach ( $days as $day => $ranges ) {
			foreach ( $ranges as $range ) {
				[ $from, $to ] = explode( '-', $range );
				$out[ $day ][] = array(
					'from' => $from,
					'to'   => $to,
				);
			}
		}
		return $out;
	}

	/**
	 * Genel çalışma saatleri.
	 *
	 * @param list<list<array{from:string,to:string}>> $week Hafta.
	 * @return array<string,mixed> `PUT /schedule` yanıtı.
	 */
	private function general( array $week ): array { // phpcs:ignore Squiz.Commenting.FunctionComment.IncorrectTypeHint -- list<> sözdizimi.
		return DefaultsSeed::admin( 'PUT', '/schedule', array( 'days' => $week ) );
	}

	/**
	 * Ürüne kendi saatlerini verir.
	 *
	 * @param int                 $product Ürün.
	 * @param array<int,string[]> $days    Bkz. week().
	 */
	private static function own( int $product, array $days ): void {
		$p = wc_get_product( $product );
		$p->update_meta_data( OwnHours::META, (string) wp_json_encode( self::week( $days ) ) );
		$p->save();
		do_action( 'mhmtemzilo_flush_availability' );
	}

	/**
	 * Yerel an (UTC nesnesi).
	 *
	 * @param string $date Gün.
	 * @param string $time Saat.
	 */
	private static function moment( string $date, string $time ): \DateTimeImmutable {
		return ( new \DateTimeImmutable( $date . ' ' . $time, new \DateTimeZone( DefaultsSeed::TIMEZONE ) ) )->setTimezone( new \DateTimeZone( 'UTC' ) );
	}

	private static function iso( string $date, string $time ): string {
		return self::moment( $date, $time )->format( 'Y-m-d\TH:i:s\Z' );
	}

	/**
	 * Günün açık aralıkları.
	 *
	 * @param int    $product Ürün.
	 * @param string $date    Gün.
	 * @return string[]
	 */
	private static function open( int $product, string $date ): array {
		$clock = static fn( int $m ): string => sprintf( '%02d:%02d', intdiv( $m, 60 ), $m % 60 );
		return array_map(
			static fn( array $r ): string => $clock( $r[0] ) . '-' . $clock( $r[1] ),
			( new HoursSource( $date, $date ) )->for( $product, 1 )->ranges( new \DateTimeImmutable( $date, wp_timezone() ) )
		);
	}

	/**
	 * `mhmtemzilo/v1` isteği, şimdiki kullanıcıyla.
	 *
	 * @param string              $method Yöntem.
	 * @param string              $path   Yol.
	 * @param array<string,mixed> $params Parametreler.
	 */
	private function rest( string $method, string $path, array $params ): \WP_REST_Response {
		$req = new \WP_REST_Request( $method, '/mhmtemzilo/v1' . $path );
		if ( 'GET' === $method ) {
			$req->set_query_params( $params );
		} else {
			$req->set_header( 'Content-Type', 'application/json' );
			$req->set_body( (string) wp_json_encode( $params ) );
		}
		return rest_do_request( $req );
	}

	/**
	 * Bir seçicinin o gün sunduğu saatler (yerel).
	 *
	 * @param string              $path   Yol.
	 * @param array<string,mixed> $params Parametreler.
	 * @param string              $date   Gün.
	 * @return string[]
	 */
	private function times( string $path, array $params, string $date = self::MON ): array {
		$res = $this->rest( 'GET', $path, $params + array( 'day' => $date ) );
		$this->assertSame( 200, $res->get_status(), (string) wp_json_encode( $res->get_data() ) );
		return array_column( $res->get_data()['slots'], 'label' );
	}

	/**
	 * Ödeme bloğundan sipariş.
	 *
	 * @param string $iso       Başlangıç.
	 * @param int    $product   Ürün.
	 * @param int    $variation Varyasyon (0 = yok).
	 */
	private function buy( string $iso, int $product, int $variation = 0 ): \WP_REST_Response {
		WC()->session->set( 'store_api_draft_order', null );
		WC()->session->set( 'order_awaiting_payment', null );
		WC()->cart->empty_cart();
		$this->assertIsString( WC()->cart->add_to_cart( $product, 1, $variation ) );
		$this->settle_session();
		return $this->checkout( array( $iso ), TestCardGateway::ID );
	}

	private function as_admin(): void {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
	}

	/**
	 * Kapıda ödemeli, onaylı üye randevusu (müşteri taşıyabilir).
	 *
	 * @param string $time Pazartesi, yerel saat.
	 */
	private function member_booking( string $time ): int {
		$order = DefaultsSeed::order( $this->product, array( self::iso( self::MON, $time ) ), 'cod', DefaultsSeed::customer() );
		$order->update_status( 'processing' );
		return (int) DefaultsSeed::rows( $order->get_id() )[0]['id'];
	}

	// ------------------------------------------------------------------------------------------------ okuma

	/**
	 * Okunamayan değer = genel saatler.
	 *
	 * @dataProvider unreadable
	 * @param mixed $stored Kayıtlı değer.
	 */
	public function test_unreadable_value_means_general_hours( mixed $stored ): void {
		$this->assertNull( OwnHours::parse( $stored ) );
	}

	/**
	 * Okunamayan değerler.
	 *
	 * @return array<string,array{0:mixed}>
	 */
	public static function unreadable(): array {
		return array(
			'empty'      => array( '' ),
			'not json'   => array( '{oops' ),
			'empty list' => array( '[]' ),
			'six days'   => array( '[[],[],[],[],[],[]]' ),
			'eight days' => array( '[[],[],[],[],[],[],[],[]]' ),
			'named days' => array( '{"mon":[]}' ),
			'bad range'  => array( '[[{"from":"10:00","to":"09:00"}],[],[],[],[],[],[]]' ),
			'array'      => array( array() ),
			'null'       => array( null ),
			'false'      => array( false ),
			'day text'   => array( '["09:00",[],[],[],[],[],[]]' ),
		);
	}

	/** Depodaki bozuk değer satışı durdurmaz: hizmet genel saatlerle satılır. */
	public function test_broken_meta_sells_by_general_hours(): void {
		foreach ( array( '[]', '{oops', '[[{"from":"10:00","to":"09:00"}],[],[],[],[],[],[]]' ) as $stored ) {
			update_post_meta( $this->product, OwnHours::META, $stored );
			$this->assertNull( OwnHours::of( $this->product ), $stored );
			$this->assertSame( array( '09:00-17:00' ), self::open( $this->product, self::MON ), $stored );
		}
		update_post_meta( $this->product, OwnHours::META, array( array() ) );
		$this->assertNull( OwnHours::of( $this->product ) );
		$this->assertNull( OwnHours::of( 0 ) );
	}

	/** Sırasız ve tek haneli saatler okunurken düzelir; 24:00 kalır. */
	public function test_parse_normalises(): void {
		$week = OwnHours::parse( '[[{"from":"14:00","to":"24:00"},{"from":"9:00","to":"10:00"}],[],[],[],[],[],[]]' );
		$this->assertSame( self::week( array( array( '09:00-10:00', '14:00-24:00' ) ) ), $week );
	}

	public function test_seven_empty_days_mean_never_open(): void {
		$this->assertSame( array_fill( 0, 7, array() ), OwnHours::parse( '[[],[],[],[],[],[],[]]' ) );
		self::own( $this->product, array() );
		$bp = BookableProduct::from( wc_get_product( $this->product ) );
		foreach ( SlotCalculator::days( $bp, array( 1 ), self::MON, DefaultsSeed::SUNDAY ) as $day ) {
			$this->assertSame( array( false, 0 ), array( $day['open'], $day['free'] ), $day['date'] );
		}
		$this->assertSame( '', SlotCalculator::firstOpenDay( $bp, 1, self::MON, DefaultsSeed::SUNDAY ) );
		$this->assertSame( array(), $this->times( '/availability', array( 'product' => $this->product ) ) );
		$res = $this->buy( self::iso( self::MON, '10:00' ), $this->product );
		$this->assertSame( array( 400, 'mhmtemzilo_not_bookable' ), array( $res->get_status(), self::code( $res ) ) );
	}

	// ------------------------------------------------------------------------------------------------ kurallar

	/** Kendi saatleri genelin yerine geçer; kapalı gün ve saat uygulanır, ek saat uygulanmaz. */
	public function test_rules_table(): void {
		$general = DefaultsSeed::product( 1 );
		self::own(
			$this->product,
			array(
				1 => array( '09:00-12:00', '14:00-18:00' ),
				2 => array( '14:00-18:00' ),
				3 => array( '14:00-18:00' ),
			)
		);
		foreach ( array(
			array( self::MON, array(), array( '09:00-17:00' ), 'hafta içi: kendi saati yoksa kapalı' ),
			array( self::TUE, array( '09:00-10:00', '11:00-12:00', '14:00-18:00' ), array( '09:00-10:00', '11:00-17:00' ), 'kapalı saat ikisinde de' ),
			array( DefaultsSeed::WEDNESDAY, array(), array(), 'kapalı gün ikisinde de' ),
			array( self::THU, array( '14:00-18:00' ), array( '09:00-19:00' ), 'ek saat yalnız genelde' ),
			array( self::SAT, array(), array( '10:00-13:00' ), 'ek gün yalnız genelde' ),
		) as [ $date, $own, $other, $why ] ) {
			$this->assertSame( $own, self::open( $this->product, $date ), $why );
			$this->assertSame( $other, self::open( $general, $date ), $why . ' (genel)' );
		}

		self::own(
			$this->product,
			array(
				1 => array( '14:00-18:00' ),
				3 => array( '14:00-18:00' ),
			)
		);
		$bp = BookableProduct::from( wc_get_product( $this->product ) );
		$this->assertSame( self::TUE, SlotCalculator::firstOpenDay( $bp, 1, self::MON, DefaultsSeed::SUNDAY ) );
		$this->assertSame( '14:00', $this->times( '/availability', array( 'product' => $this->product ), self::TUE )[0] );
		$this->assertSame( array( '10:00', '10:30', '11:00', '11:30', '12:00', '12:30' ), $this->times( '/availability', array( 'product' => $general ), self::SAT ) );
	}

	/** Süzgeçler son sözü söyler: hizmetin kendi haftasını ve ek saatleri ayıklanmış istisnaları alır. */
	public function test_filters_get_the_own_hours(): void {
		self::own( $this->product, array( 3 => array( '14:00-18:00' ) ) );
		$asked = array();
		$log   = static function ( $value, $context ) use ( &$asked ) {
			$asked[ $context['product_id'] ][] = $value;
			return $value;
		};
		add_filter( 'mhmtemzilo_weekly_hours', $log, 10, 2 );
		add_filter( 'mhmtemzilo_date_exceptions', $log, 10, 2 );
		$source  = new HoursSource( self::TUE, self::SAT );
		$general = DefaultsSeed::product( 1 );
		$source->for( $this->product, 1 );
		$source->for( $general, 1 );
		remove_filter( 'mhmtemzilo_weekly_hours', $log );
		remove_filter( 'mhmtemzilo_date_exceptions', $log );
		$this->assertSame( self::week( array( 3 => array( '14:00-18:00' ) ) ), $asked[ $this->product ][0] );
		$this->assertSame( array( 'closed', 'closed' ), array_column( $asked[ $this->product ][1], 'type' ) );
		$this->assertSame( array( 'closed', 'closed', 'open', 'open' ), array_column( $asked[ $general ][1], 'type' ) );

		$extra = static fn( array $rows ): array => array_merge(
			$rows,
			array(
				array(
					'date'      => DefaultsSeed::SATURDAY,
					'from_time' => '08:00',
					'to_time'   => '09:00',
					'type'      => 'open',
				),
			)
		);
		add_filter( 'mhmtemzilo_date_exceptions', $extra );
		$open  = self::open( $this->product, self::SAT );
		remove_filter( 'mhmtemzilo_date_exceptions', $extra );
		$this->assertSame( array( '08:00-09:00' ), $open, 'eklentinin kendi eklediği geçer' );
	}

	// ------------------------------------------------------------------------------------------------ seçici = yazma

	/**
	 * Yazma yolları.
	 *
	 * @return array<string,array{0:string}>
	 */
	public static function writing_paths(): array {
		$paths = array( 'checkout', 'order_pay', 'admin_add', 'admin_move', 'customer_move' );
		return array_combine( $paths, array_map( static fn( string $p ): array => array( $p ), $paths ) );
	}

	/**
	 * Sunulan her saat o yoldan yazılır, sunulmayan hiçbir çeyrek yazılmaz. Pazartesi 10:15–12:00 ve 17:30–19:00: ızgara genel
	 * saatlerden kayık, ikinci aralık genel saatlerin dışında.
	 *
	 * @dataProvider writing_paths
	 * @param string $path Yol.
	 */
	public function test_picker_equals_write_with_own_hours( string $path ): void {
		Rules::save( array( 'maxCustomerReschedules' => 10 ) );
		self::own( $this->product, array( array( '10:15-12:00', '17:30-19:00' ) ) );
		$moving = str_ends_with( $path, '_move' ) ? $this->member_booking( '10:15' ) : 0;
		if ( 'customer_move' === $path ) {
			wp_set_current_user( DefaultsSeed::customer() );
			$offered = $this->times( "/manage/{$moving}/slots", array() );
		} elseif ( str_starts_with( $path, 'admin' ) ) {
			$this->as_admin();
			$offered = $this->times( '/admin/availability', $moving ? array( 'exclude_reservation' => $moving ) : array( 'product' => $this->product ) );
		} else {
			$offered = $this->times( '/availability', array( 'product' => $this->product ) );
		}
		$grid = array( '10:15', '10:45', '11:15', '17:30', '18:00', '18:30' );
		$this->assertSame(
			match ( $path ) {
				'admin_add', 'admin_move' => array( '10:15', '10:30', '10:45', '11:00', '11:15', '11:30', '17:30', '17:45', '18:00', '18:15', '18:30' ),
				'customer_move'           => array_slice( $grid, 1 ),
				default                   => $grid,
			},
			$offered
		);

		$written = array();
		for ( $m = 9 * 60; $m < 20 * 60; $m += 15 ) {
			$time = sprintf( '%02d:%02d', intdiv( $m, 60 ), $m % 60 );
			$iso  = self::iso( self::MON, $time );
			if ( $moving && 'customer_move' === $path && '10:15' === $time ) {
				continue; // Kendi saati müşteriye sunulmaz.
			}
			if ( 'order_pay' === $path ) {
				try {
					DefaultsSeed::order( $this->product, array( $iso ) );
					$written[] = $time;
				} catch ( RouteException $e ) {
					$this->assertSame( 'mhmtemzilo_not_bookable', $e->getErrorCode(), $time );
				}
			} else {
				$body = array(
					'start'           => $iso,
					'expect_sequence' => $moving ? ReservationRepository::find( $moving )->sequence : 0,
				);
				$res  = match ( $path ) {
					'checkout'      => $this->buy( $iso, $this->product ),
					'admin_add'     => $this->rest(
						'POST',
						'/admin/appointments',
						array(
							'product_id' => $this->product,
							'slot'       => $iso,
							'customer'   => array( 'name' => 'Fixture Müşteri' ),
						)
					),
					'admin_move'    => $this->rest( 'POST', "/admin/appointments/{$moving}/reschedule", $body ),
					'customer_move' => $this->rest( 'POST', "/manage/{$moving}/reschedule", $body ),
				};
				if ( $res->get_status() < 300 ) {
					$written[] = $time;
				} else {
					$this->assertSame( 400, $res->get_status(), $time . ' ' . wp_json_encode( $res->get_data() ) );
				}
			}
			if ( ! $moving ) {
				foreach ( DefaultsSeed::rows() as $r ) {
					ReservationRepository::release( (int) $r['id'], 'cancelled' );
				}
			} else {
				$GLOBALS['wpdb']->query( "DELETE FROM {$GLOBALS['wpdb']->options} WHERE option_name LIKE '%mwrite%'" ); // phpcs:ignore WordPress.DB -- test: yazma sayacı bu testin konusu değil.
				wp_cache_flush();
			}
		}
		$this->assertSame( $offered, $written );
	}

	/** Varyasyon ebeveynin saatlerini kullanır: seçicide ve ödemede. Varyasyondaki değer okunmaz. */
	public function test_variation_uses_the_parent_hours(): void {
		$parent = new \WC_Product_Variable();
		$parent->set_name( 'Fixture Paket' );
		$parent->set_status( 'publish' );
		foreach ( array(
			'_mhmappt_enabled'  => 'yes',
			'_mhmappt_duration' => '30',
			OwnHours::META      => (string) wp_json_encode( self::week( array( array( '18:00-19:00' ) ) ) ),
		) as $key => $value ) {
			$parent->update_meta_data( $key, $value );
		}
		$pid       = $parent->save();
		$variation = new \WC_Product_Variation();
		$variation->set_parent_id( $pid );
		$variation->set_regular_price( '100' );
		$variation->set_virtual( true );
		$variation->set_status( 'publish' );
		$variation->update_meta_data( OwnHours::META, (string) wp_json_encode( self::week( array( array( '10:00-11:00' ) ) ) ) );
		$vid = $variation->save();
		\WC_Product_Variable::sync( $pid );

		$params = array(
			'product'   => $pid,
			'variation' => $vid,
		);
		$this->assertSame( array( '18:00', '18:30' ), $this->times( '/availability', $params ) );
		$this->as_admin();
		$this->assertSame( array( '18:00', '18:15', '18:30' ), $this->times( '/admin/availability', $params ) );
		wp_set_current_user( 0 );

		foreach ( array( '10:00', '12:00' ) as $closed ) {
			$res = $this->buy( self::iso( self::MON, $closed ), $pid, $vid );
			$this->assertSame( array( 400, 'mhmtemzilo_not_bookable' ), array( $res->get_status(), self::code( $res ) ), $closed );
		}
		$res = $this->buy( self::iso( self::MON, '18:00' ), $pid, $vid );
		$this->assertSame( 200, $res->get_status(), (string) wp_json_encode( $res->get_data() ) );
		$row = DefaultsSeed::rows()[0];
		$this->assertSame( array( $pid, $vid ), array( (int) $row['product_id'], (int) $row['variation_id'] ) );
	}

	// ------------------------------------------------------------------------------------------------ var olan randevular

	/** Satıştan kaldırılan hizmetin verilmiş randevuları kendi saatlerinde taşınır. */
	public function test_product_switched_off_or_trashed_keeps_hours_for_moves(): void {
		self::own( $this->product, array( array( '18:00-19:00' ) ) );
		$id = DefaultsSeed::manual( $this->product, self::iso( self::MON, '18:00' ) );
		$this->as_admin();
		$move = fn( string $time ): int => $this->rest(
			'POST',
			"/admin/appointments/{$id}/reschedule",
			array(
				'start'           => self::iso( self::MON, $time ),
				'expect_sequence' => ReservationRepository::find( $id )->sequence,
			)
		)->get_status();

		update_post_meta( $this->product, '_mhmappt_enabled', 'no' );
		foreach ( array( 'kapalı', 'çöpte' ) as $state ) {
			if ( 'çöpte' === $state ) {
				wp_trash_post( $this->product );
			}
			$this->assertSame( array( '18:00', '18:15', '18:30' ), $this->times( '/admin/availability', array( 'exclude_reservation' => $id ) ), $state );
			$this->assertSame( 400, $move( '10:00' ), $state );
			$this->assertSame( 200, $move( 'kapalı' === $state ? '18:30' : '18:15' ), $state );
			$this->assertSame( array(), $this->general( self::week( array( array( '09:00-12:00' ) ) ) )['outside_hours'], $state );
		}
	}

	public function test_deleted_product_uses_general_hours(): void {
		self::own( $this->product, array( array( '18:00-19:00' ) ) );
		$id = DefaultsSeed::manual( $this->product, self::iso( self::MON, '18:00' ) );
		wp_delete_post( $this->product, true );
		$this->assertNull( OwnHours::of( $this->product ) );
		$this->as_admin();
		$offered = $this->times( '/admin/availability', array( 'exclude_reservation' => $id ) );
		$this->assertSame( array( '09:00', '16:30' ), array( $offered[0], end( $offered ) ) );
		$this->assertSame( array( $id ), $this->general( self::week( array_fill( 0, 5, array( '09:00-17:00' ) ) ) )['outside_hours'] );
	}

	/** Geç ödeme gruba katılırken ŞİMDİKİ saatlerle denetlenir, genel saatlerde olduğu gibi: ızgarada değilse çakışma. */
	public function test_group_paid_late_after_hours_changed_is_a_conflict(): void {
		foreach ( array(
			'confirmed' => array( '18:00-20:00' ),
			'conflict'  => array( '18:15-20:15' ),
		) as $expected => $now ) {
			$product = DefaultsSeed::product( 5 );
			$time    = 'confirmed' === $expected ? '18:00' : '19:00';
			self::own( $product, array( array( '18:00-20:00' ) ) );
			$res = $this->buy( self::iso( self::MON, $time ), $product );
			$this->assertSame( 200, $res->get_status(), (string) wp_json_encode( $res->get_data() ) );
			$order = (int) $res->get_data()['order_id'];
			$id    = (int) DefaultsSeed::rows( $order )[0]['id'];
			$this->assertTrue( ReservationRepository::release( $id, 'expired' ) );
			DefaultsSeed::manual( $product, self::iso( self::MON, $time ) );
			self::own( $product, array( $now ) );
			wc_get_order( $order )->payment_complete();
			$this->assertSame( $expected, ReservationRepository::find( $id )->status );
		}
	}

	// ------------------------------------------------------------------------------------------------ uyarı

	/**
	 * Randevular (Pazartesiden sonra her gün 18:00 ve 10:00), ürünlere sırayla dağıtılır.
	 *
	 * @param list<int> $products Ürünler.
	 * @return array<int,array{0:int,1:string}> Kimlik → ürün, yerel saat.
	 */
	private static function bookings( array $products ): array { // phpcs:ignore Squiz.Commenting.FunctionComment.IncorrectTypeHint -- list<> sözdizimi.
		global $wpdb;
		$out = array();
		for ( $i = 0; $i < 30; $i++ ) {
			$time = $i % 3 ? '18:00' : '10:00';
			$at   = self::moment( self::MON, $time )->modify( '+' . $i . ' weeks' );
			$at   = self::moment( $at->format( 'Y-m-d' ), $time ); // Yaz saati bitince de yerel saat aynı.
			$wpdb->insert( // phpcs:ignore WordPress.DB -- test verisi.
				Schema::table( 'reservations' ),
				array(
					'resource_id'   => 1,
					'product_id'    => $products[ $i % count( $products ) ],
					'starts_at'     => $at->format( 'Y-m-d H:i:s' ),
					'ends_at'       => $at->modify( '+30 minutes' )->format( 'Y-m-d H:i:s' ),
					'status'        => 'confirmed',
					'payment_state' => 'manual',
					'token'         => md5( 'own' . $i ),
					'created_at'    => '2031-07-07 06:00:00',
					'updated_at'    => '2031-07-07 06:00:00',
				)
			);
			$out[ (int) $wpdb->insert_id ] = array( $products[ $i % count( $products ) ], $time );
		}
		return $out;
	}

	/** Her randevu kendi hizmetinin saatleriyle ölçülür; sorgu sayısı ürün sayısıyla artmaz (silinmiş ürünle de). */
	public function test_outside_hours_judges_each_product_by_its_own_hours(): void {
		global $wpdb;
		$general = self::week( array( array( '09:00-12:00' ) ) );
		$queries = array();
		foreach ( array( 2, 10 ) as $n ) {
			$wpdb->query( 'TRUNCATE TABLE ' . Schema::table( 'reservations' ) ); // phpcs:ignore WordPress.DB -- test.
			$own      = array();
			$products = array();
			for ( $i = 0; $i < $n; $i++ ) {
				$products[] = DefaultsSeed::product( 1 );
				if ( $i % 2 ) {
					$own[] = end( $products );
					self::own( end( $products ), array( array( '17:00-19:00' ) ) );
				}
			}
			wp_delete_post( $products[0], true );
			$expected = array();
			foreach ( self::bookings( $products ) as $id => [ $product, $time ] ) {
				if ( in_array( $product, $own, true ) ? '18:00' !== $time : '10:00' !== $time ) {
					$expected[] = $id;
				}
			}
			$this->general( $general ); // Kullanıcı ve seçenekler hazır olsun.
			wp_cache_flush();
			$before        = $wpdb->num_queries;
			$data          = $this->general( $general );
			$queries[ $n ] = $wpdb->num_queries - $before;
			$this->assertSame( $expected, $data['outside_hours'], $n . ' ürün' );
			$this->assertSame( count( $expected ), $data['affected'] );
			$this->assertNotEmpty( $expected );
			array_map( 'wp_delete_post', $products, array_fill( 0, $n, true ) );
		}
		$this->assertSame( $queries[2], $queries[10] );
	}

	/** Ek saat, kendi saatleri olan hizmetin randevusunu içeride tutmaz; kapalı gün dışarıda bırakır. */
	public function test_outside_hours_follows_the_exceptions_rule(): void {
		$general = DefaultsSeed::product( 1 );
		$inside  = DefaultsSeed::manual( $general, self::iso( self::SAT, '10:00' ) );
		$own     = DefaultsSeed::manual( $this->product, self::iso( self::SAT, '11:00' ) );
		$closed  = DefaultsSeed::manual( $this->product, self::iso( '2031-07-21', '10:00' ) );
		self::own( $this->product, array( array( '09:00-17:00' ) ) );
		$week = self::week( array_fill( 0, 5, array( '09:00-17:00' ) ) );
		$this->assertSame( array( $own ), $this->general( $week )['outside_hours'] );
		ExceptionRepository::add(
			array(
				'date' => '2031-07-21',
				'type' => 'closed',
			)
		);
		$this->assertSame( array( $own, $closed ), $this->general( $week )['outside_hours'] );
		$this->assertGreaterThan( 0, $inside );
	}
}
