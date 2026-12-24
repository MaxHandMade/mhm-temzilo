<?php
/**
 * Birden çok takvim, okuma tarafı: hangi takvimler sorulur (`mhmtemzilo_calendars`), saatler nasıl birleşir.
 *
 * Çalışma saati: hafta içi 10:00–12:00 İstanbul, süre 30 dk, ara 0; Salı 2026-11-17 10:00 yerel = 07:00Z. Takvim 2'nin satırları
 * doğrudan yazılır.
 *
 * @package MhmTemzilo\Tests
 */

namespace MhmTemzilo\Tests\Availability;

use MhmTemzilo\Availability\Calendars;
use MhmTemzilo\Availability\SlotCalculator;
use MhmTemzilo\Availability\Units;
use MhmTemzilo\Db\Schema;
use MhmTemzilo\Product\BookableProduct;
use MhmTemzilo\Reservation\Breaks;
use MhmTemzilo\Reservation\Reservation;
use MhmTemzilo\Reservation\ReservationRepository;
use MhmTemzilo\Schedule\Rules;
use MhmTemzilo\Schedule\WeeklySchedule;
use MhmTemzilo\Support\Clock;
use MhmTemzilo\Tests\Support\TemziloTestCase;

class CalendarsTest extends TemziloTestCase {

	private const DAY = '2026-11-17';
	private const ALL = array( '10:00', '10:30', '11:00', '11:30' );

	/**
	 * Süzgece gelen bağlamlar.
	 *
	 * @var list<array<string,mixed>>
	 */
	private array $asked = array();

	/**
	 * Test öncesi saat dilimi seçenekleri.
	 *
	 * @var array<string,mixed>
	 */
	private array $tz_backup = array();

	public function set_up(): void {
		parent::set_up();
		$this->tz_backup = array(
			'timezone_string' => get_option( 'timezone_string' ),
			'gmt_offset'      => get_option( 'gmt_offset' ),
		);
		update_option( 'timezone_string', 'Europe/Istanbul' );
		update_option( 'gmt_offset', 0 );
		update_option( 'time_format', 'H:i' );
		Clock::freeze( new \DateTimeImmutable( '2026-11-16T06:00:00Z' ) );
		$hours = array(
			array(
				'from' => '10:00',
				'to'   => '12:00',
			),
		);
		WeeklySchedule::save( array_fill( 0, 5, $hours ) );
		Rules::save(
			array(
				'leadHours'   => 0,
				'horizonDays' => 30,
				'bufferMin'   => 0,
			)
		);
		$_SERVER['REMOTE_ADDR'] = '203.0.113.' . wp_rand( 1, 254 );
		$this->asked            = array();

		global $wp_rest_server; // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- çekirdek küresel.
		$wp_rest_server = new \WP_REST_Server(); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound
		do_action( 'rest_api_init' ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- çekirdek kancası.
	}

	public function tear_down(): void {
		remove_all_filters( 'mhmtemzilo_calendars' );
		wp_set_current_user( 0 );
		global $wp_rest_server; // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- çekirdek küresel.
		$wp_rest_server = null; // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound
		unset( $_SERVER['REMOTE_ADDR'] );
		update_option( 'timezone_string', $this->tz_backup['timezone_string'] );
		update_option( 'gmt_offset', $this->tz_backup['gmt_offset'] );
		parent::tear_down();
	}

	// ------------------------------------------------------------------------------------------------ yardımcılar

	/**
	 * Süzgecin yanıtını belirler; önceki yanıtın yerine geçer.
	 *
	 * @param mixed $answer Yanıt.
	 */
	private function answer( $answer ): void {
		remove_all_filters( 'mhmtemzilo_calendars' );
		add_filter(
			'mhmtemzilo_calendars',
			function ( $calendars, $context ) use ( $answer ) {
				$this->assertSame( array( Calendars::DEFAULT_ID ), $calendars );
				$this->asked[] = $context;
				return $answer;
			},
			10,
			2
		);
	}

	private function product( int $capacity = 1 ): int {
		$p = new \WC_Product_Simple();
		$p->set_name( 'Ders' );
		$p->set_regular_price( '100' );
		$p->set_status( 'publish' );
		$p->update_meta_data( '_mhmappt_enabled', 'yes' );
		$p->update_meta_data( '_mhmappt_duration', '30' );
		$p->update_meta_data( '_mhmappt_horizon_days', '30' );
		$id = $p->save();
		$this->set_capacity( $id, $capacity );
		return $id;
	}

	private static function bookable( int $pid ): BookableProduct {
		return BookableProduct::from( wc_get_product( $pid ) );
	}

	/**
	 * Onaylı, 30 dakikalık randevuyu birimleriyle doğrudan yazar.
	 *
	 * @param int      $calendar Takvim.
	 * @param int      $pid      Ürün.
	 * @param string   $time     UTC saat ("07:00").
	 * @param int      $capacity Kapasite anlık görüntüsü.
	 * @param int      $seat     Koltuk.
	 * @param int|null $order    Sipariş.
	 * @param int      $units    Birim sayısı (2 = molasız).
	 */
	private function row( int $calendar, int $pid, string $time, int $capacity = 1, int $seat = 1, ?int $order = null, int $units = 2 ): Reservation {
		global $wpdb;
		$start = new \DateTimeImmutable( self::DAY . ' ' . $time . ':00', new \DateTimeZone( 'UTC' ) );
		$wpdb->insert( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- test verisi.
			Schema::table( 'reservations' ),
			array(
				'resource_id'   => $calendar,
				'product_id'    => $pid,
				'product_name'  => 'Ders',
				'order_id'      => $order,
				'starts_at'     => $start->format( Units::FORMAT ),
				'ends_at'       => $start->modify( '+30 minutes' )->format( Units::FORMAT ),
				'status'        => 'confirmed',
				'payment_state' => 'manual',
				'token'         => md5( uniqid( '', true ) ),
				'capacity'      => $capacity,
				'created_at'    => '2026-11-16 06:00:00',
				'updated_at'    => '2026-11-16 06:00:00',
			)
		);
		$id = (int) $wpdb->insert_id;
		foreach ( Units::span( $start, $units * 15, 0 ) as $unit ) {
			$wpdb->insert( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- test verisi.
				Schema::table( 'occupancy' ),
				array(
					'resource_id'    => $calendar,
					'unit_start'     => $unit->format( Units::FORMAT ),
					'seat'           => $seat,
					'reservation_id' => $id,
				)
			);
		}
		$r = ReservationRepository::find( $id );
		$this->assertNotNull( $r );
		return $r;
	}

	/**
	 * REST yanıtı (200).
	 *
	 * @param string              $route Uç.
	 * @param array<string,mixed> $query Sorgu.
	 * @return array<string,mixed>
	 */
	private function get( string $route, array $query ): array {
		$req = new \WP_REST_Request( 'GET', '/mhmtemzilo/v1' . $route );
		$req->set_query_params( $query );
		$res = rest_do_request( $req );
		$this->assertSame( 200, $res->get_status(), wp_json_encode( $res->get_data() ) );
		return (array) json_decode( (string) wp_json_encode( $res->get_data() ), true );
	}

	/**
	 * Müşteri ucunun yanıtı.
	 *
	 * @param int $pid Ürün.
	 * @return array<string,mixed>
	 */
	private function customer( int $pid ): array {
		return $this->get(
			'/availability',
			array(
				'product' => $pid,
				'day'     => self::DAY,
			)
		);
	}

	private function log_in_admin(): void {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
	}

	/**
	 * İşin eklenti tablolarına yaptığı sorgular, tablo başına.
	 *
	 * @param callable $work İş.
	 * @return array<string,int>
	 */
	private static function queries( callable $work ): array {
		$seen   = array();
		$listen = static function ( $query ) use ( &$seen ) {
			if ( preg_match( '/mhmappt_(reservations|occupancy|exceptions|events)\b/', (string) preg_replace( '/JOIN .*/', '', (string) $query ), $m ) ) {
				$seen[ $m[1] ] = ( $seen[ $m[1] ] ?? 0 ) + 1;
			}
			return $query;
		};
		add_filter( 'query', $listen );
		$work();
		remove_filter( 'query', $listen );
		ksort( $seen );
		return $seen;
	}

	// ------------------------------------------------------------------------------------------------ aday listesi

	/**
	 * Süzgecin yanıtı → liste.
	 *
	 * @return array<string,array{0:mixed,1:list<int>}>
	 */
	public static function answers(): array {
		return array(
			'sıra korunur'      => array( array( 2, 1 ), array( 2, 1 ) ),
			'çöp ve yinelenen'  => array( array( '2', 1, 2, 0, -3, 1.5, 'x', null, array( 4 ) ), array( 2, 1 ) ),
			'boş liste'         => array( array(), array() ),
			'yalnız çöp'        => array( array( 0, 'x', true, '1.5', ' 2' ), array() ),
			'anahtarlar atılır' => array( array( 'a' => 3 ), array( 3 ) ),
			'dizi değil: metin' => array( '2', array( 1 ) ),
			'dizi değil: null'  => array( null, array( 1 ) ),
			'dizi değil: nesne' => array( new \stdClass(), array( 1 ) ),
			'ilk yirmi'         => array( range( 1, 25 ), range( 1, 20 ) ),
			'çöp yer kaplamaz'  => array( array_merge( array( 0, 1, 1 ), range( 2, 25 ) ), range( 1, 20 ) ),
		);
	}

	/**
	 * Yanıt ayıklanır.
	 *
	 * @dataProvider answers
	 * @param mixed $answer   Süzgecin yanıtı.
	 * @param int[] $expected Liste.
	 */
	public function test_filter_answer( $answer, array $expected ): void {
		$this->answer( $answer );
		$this->assertSame( $expected, Calendars::candidates( array( 'product_id' => 5 ) ) );
	}

	public function test_without_a_callback_there_is_one_calendar(): void {
		$this->assertSame( array( 1 ), Calendars::candidates( array( 'product_id' => 5 ) ) );
	}

	public function test_context_always_has_the_same_keys(): void {
		$this->answer( array( 1 ) );
		Calendars::candidates( array() );
		Calendars::candidates(
			array(
				'purpose'    => 'admin',
				'product_id' => 5,
				'other'      => 1,
			)
		);
		$empty = array(
			'product_id'   => 0,
			'variation_id' => 0,
			'purpose'      => 'customer',
			'request'      => null,
			'order'        => null,
		);
		$this->assertSame(
			array(
				$empty,
				array_merge(
					$empty,
					array(
						'product_id' => 5,
						'purpose'    => 'admin',
					)
				),
			),
			$this->asked
		);
	}

	public function test_both_pickers_say_who_asks(): void {
		$pid = $this->product();
		$this->answer( array( 1 ) );
		$this->customer( $pid );
		$this->log_in_admin();
		$this->get(
			'/admin/availability',
			array(
				'product' => $pid,
				'day'     => self::DAY,
			)
		);
		$this->assertSame( array( 'customer', 'admin' ), array_column( $this->asked, 'purpose' ) );
		foreach ( $this->asked as $context ) {
			$this->assertSame( $pid, $context['product_id'] );
			$this->assertSame( 0, $context['variation_id'] );
			$this->assertInstanceOf( \WP_REST_Request::class, $context['request'] );
			$this->assertSame( $pid, (int) $context['request']['product'] );
			$this->assertNull( $context['order'] );
		}
	}

	/** Varyasyon seçiliyse iki yol da onun kimliğini verir. */
	public function test_both_pickers_name_the_variation(): void {
		$variable  = new \WC_Product_Variable();
		$attribute = new \WC_Product_Attribute();
		$attribute->set_name( 'Tür' );
		$attribute->set_options( array( 'Yüz yüze' ) );
		$attribute->set_variation( true );
		$variable->set_name( 'Danışmanlık' );
		$variable->set_attributes( array( $attribute ) );
		$variable->set_status( 'publish' );
		$variable->update_meta_data( '_mhmappt_enabled', 'yes' );
		$variable->update_meta_data( '_mhmappt_duration', '30' );
		$variable->update_meta_data( '_mhmappt_horizon_days', '30' );
		$variable->save();
		$variation = new \WC_Product_Variation();
		$variation->set_parent_id( $variable->get_id() );
		$variation->set_attributes( array( 'tur' => 'Yüz yüze' ) );
		$variation->set_regular_price( '50' );
		$variation->save();

		$this->answer( array( 1 ) );
		$query = array(
			'product'   => $variable->get_id(),
			'variation' => $variation->get_id(),
			'day'       => self::DAY,
		);
		$this->log_in_admin();
		foreach ( array( '/availability', '/admin/availability' ) as $route ) {
			$this->asked = array();
			$this->get( $route, $query );
			$this->assertSame( array( array( $variable->get_id(), $variation->get_id() ) ), array_map( static fn( array $c ): array => array( $c['product_id'], $c['variation_id'] ), $this->asked ), $route );
		}
	}

	// ------------------------------------------------------------------------------------------------ birleşen saatler

	/** Saat, takvimlerden en az birinde yer varsa sunulur. */
	public function test_time_is_offered_when_one_calendar_is_free(): void {
		$pid = $this->product();
		$this->row( 1, $pid, '07:00' );
		$this->assertSame( array( '10:30', '11:00', '11:30' ), array_column( $this->customer( $pid )['slots'], 'label' ), 'eklentisiz mağaza' );

		$this->answer( array( 1, 2 ) );
		$data = $this->customer( $pid );
		$this->assertSame( self::ALL, array_column( $data['slots'], 'label' ), 'saat sırasıyla, her biri bir kez' );
		$this->assertSame( 4, $data['days'][0]['free'] );
		$this->assertSame( self::ALL, array_values( array_intersect( array_column( SlotCalculator::adminSlots( 30, 0, self::DAY, $pid, array( 1, 2 ) ), 'label' ), self::ALL ) ) );
	}

	public function test_time_is_gone_when_both_are_taken(): void {
		$pid = $this->product();
		$this->row( 1, $pid, '07:00' );
		$this->row( 2, $pid, '07:00' );
		$this->answer( array( 1, 2 ) );
		$data = $this->customer( $pid );
		$this->assertSame( array( '10:30', '11:00', '11:30' ), array_column( $data['slots'], 'label' ) );
		$this->assertSame( 3, $data['days'][0]['free'] );
		$this->assertNotContains( '10:00', array_column( SlotCalculator::adminSlots( 30, 0, self::DAY, $pid, array( 1, 2 ) ), 'label' ) );
	}

	public function test_seats_left_is_the_best_calendar(): void {
		$pid = $this->product( 5 );
		foreach ( array( 1, 2, 3, 4 ) as $seat ) {
			$this->row( 1, $pid, '07:00', 5, $seat );
		}
		foreach ( array( 1, 2 ) as $seat ) {
			$this->row( 2, $pid, '07:00', 5, $seat );
		}
		foreach ( array( array( 1, 2 ), array( 2, 1 ) ) as $calendars ) {
			$this->answer( $calendars );
			$slots = $this->customer( $pid )['slots'];
			$this->assertSame( array( 3, 5, 5, 5 ), array_column( $slots, 'seatsLeft' ), 'tek takvimin yeri; toplanmaz' );
			$admin = array_column( SlotCalculator::adminSlots( 30, 0, self::DAY, $pid, $calendars ), 'seatsLeft', 'label' );
			$this->assertSame( 3, $admin['10:00'] );
		}
	}

	public function test_free_days_count_united_times_once(): void {
		$pid = $this->product();
		$p   = self::bookable( $pid );
		$day = static fn( array $calendars ): array => SlotCalculator::days( $p, $calendars, self::DAY, self::DAY )[0];
		$this->assertSame( 4, $day( array( 1, 2 ) )['free'], 'iki takvim de boş' );
		$this->row( 1, $pid, '07:00' );
		$this->row( 1, $pid, '07:30' );
		$this->row( 2, $pid, '07:30' );
		$this->row( 2, $pid, '08:00' );
		$this->assertSame( 2, $day( array( 1 ) )['free'] );
		$this->assertSame( 2, $day( array( 2 ) )['free'] );
		$this->assertSame( 3, $day( array( 1, 2 ) )['free'], '10:30 ikisinde de dolu' );
	}

	public function test_empty_list_offers_nothing(): void {
		$pid = $this->product();
		$this->answer( array() );
		$data = $this->customer( $pid );
		$this->assertSame(
			array(
				array(
					'date' => self::DAY,
					'open' => false,
					'free' => 0,
				),
			),
			$data['days']
		);
		$this->assertSame( array(), $data['slots'] );

		$this->log_in_admin();
		$admin = $this->get(
			'/admin/availability',
			array(
				'product' => $pid,
				'day'     => self::DAY,
			)
		);
		$this->assertSame( array(), $admin['slots'] );
	}

	public function test_one_calendar_costs_the_same_queries_as_before(): void {
		$p     = self::bookable( $this->product() );
		$days  = static fn( array $calendars ): callable => static fn() => SlotCalculator::days( $p, $calendars, self::DAY, '2026-12-10' );
		$slots = static fn( array $calendars ): callable => static fn() => SlotCalculator::seatSlots( $p, $calendars, self::DAY );
		foreach ( array( $days, $slots ) as $call ) {
			$this->assertSame(
				array(
					'exceptions' => 1,
					'occupancy'  => 1,
				),
				self::queries( $call( array( 1 ) ) )
			);
			$this->assertSame(
				array(
					'exceptions' => 1,
					'occupancy'  => 2,
				),
				self::queries( $call( array( 1, 2 ) ) )
			);
		}
	}

	public function test_cache_key_differs_by_list(): void {
		$pid = $this->product();
		$this->row( 1, $pid, '07:00' );
		$seen = array();
		foreach ( array( array( 1 ), array( 1, 2 ), array( 2, 1 ) ) as $calendars ) {
			$name = implode( ',', $calendars );
			$this->answer( $calendars );
			$first = self::queries(
				function () use ( $pid, $name, &$seen ): void {
					$seen[ $name ] = $this->customer( $pid );
				}
			);
			$this->assertArrayHasKey( 'occupancy', $first, $name . ': başka listenin yanıtı verilmez' );
			$again = self::queries( fn() => $this->assertSame( $seen[ $name ], $this->customer( $pid ) ) );
			$this->assertSame( array(), $again, $name . ': aynı liste yeniden hesaplanmaz' );
		}
		$this->assertCount( 3, $seen['1']['slots'] );
		$this->assertCount( 4, $seen['1,2']['slots'] );
		$this->assertCount( 4, $seen['2,1']['slots'] );
	}

	/** Kayıtlı randevu için takvim sorulmaz: kendi takvimindeki doluluk sayılır. */
	public function test_moving_uses_the_calendar_of_the_booking(): void {
		$pid    = $this->product();
		$moving = $this->row( 2, $pid, '07:00' );
		$this->row( 2, $pid, '08:00' );
		$this->row( 1, $pid, '08:30' );
		$this->answer( array( 1 ) );
		$this->log_in_admin();
		$data = $this->get(
			'/admin/availability',
			array(
				'exclude_reservation' => $moving->id,
				'day'                 => self::DAY,
			)
		);
		$this->assertSame( array(), $this->asked );
		$this->assertSame( array( '10:00', '10:15', '10:30', '11:30' ), array_column( $data['slots'], 'label' ) );
	}

	// ------------------------------------------------------------------------------------------------ mola ve sayım

	/** Mola tek takvime aittir: aynı siparişin öteki takvimdeki komşu saati molayı kaldırmaz, kısaltmaz, devralmaz. */
	public function test_neighbour_on_another_calendar_takes_no_break_away(): void {
		$start = static fn( string $time ): \DateTimeImmutable => new \DateTimeImmutable( self::DAY . ' ' . $time . ':00', new \DateTimeZone( 'UTC' ) );
		foreach ( array( 2, 1 ) as $calendar ) {
			$same  = 2 === $calendar;
			$order = 900 + $calendar;
			$at    = $calendar . '. takvimdeki komşu';
			$r     = $this->row( 2, 41, '07:00', 5, $calendar, $order, 3 );
			$next  = $this->row( $calendar, 41, '07:30', 5, 5 );
			$rows  = array( $r, $next );
			$this->assertSame( $same ? 0 : null, Breaks::gapAfter( $r, $rows ), $at );
			$this->assertCount( $same ? 2 : 3, Breaks::spans( array( $r ), array( $next ), 15 )[ $r->id ], $at );

			$before = Breaks::place( $r, $rows, $start( '07:00' ), 3, 15 );
			$this->assertSame( $same ? 30 : 45, $before['minutes'], $at . ': hemen önü' );
			$behind = Breaks::place( $r, $rows, $start( '08:00' ), 3, 15 );
			$this->assertSame( $same ? $next->id : null, $behind['before'] ? $behind['before']->id : null, $at . ': hemen arkası' );
		}
	}

	/** Boşalan saatin molası yalnız aynı takvimdeki öncekine kalır; birimler de o takvimde aranır. */
	public function test_break_is_handed_over_within_one_calendar(): void {
		$freed    = $this->row( 2, 41, '07:30', 1, 1, 901, 3 );
		$previous = $this->row( 2, 41, '07:00', 1, 1, 901 );
		$other    = $this->row( 1, 41, '07:00', 1, 1, 901 );
		$this->row( 1, 42, '07:30' ); // Aynı birimler, öteki takvim, başka müşteri.
		$this->assertNull( Breaks::handover( $freed, array( $other ), 15 ) );
		$plan = Breaks::handover( $freed, array( $other, $previous ), 15 );
		$this->assertNotNull( $plan );
		$this->assertSame( $previous->id, $plan['to']->id );
		$this->assertSame( array( self::DAY . ' 07:30:00' ), $plan['units'] );
	}

	public function test_admin_list_counts_each_calendar(): void {
		$pid  = $this->product( 2 );
		$rows = array(
			$this->row( 1, $pid, '07:00', 2, 1 )->id => array( 2, 1 ),
			$this->row( 1, $pid, '07:00', 2, 2 )->id => array( 2, 1 ),
			$this->row( 2, $pid, '07:00', 2, 1 )->id => array( 1, 2 ),
		);
		$this->log_in_admin();
		$items = $this->get( '/admin/appointments', array( 'tab' => 'upcoming' ) )['items'];
		$this->assertCount( 3, $items );
		foreach ( $items as $item ) {
			$this->assertSame( $rows[ $item['id'] ], array( $item['booked'], $item['calendar'] ) );
			$detail = $this->get( '/admin/appointments/' . $item['id'], array() );
			$this->assertSame( $rows[ $item['id'] ], array( $detail['booked'], $detail['calendar'] ), 'ayrıntı' );
		}
		$this->assertSame( 0, ReservationRepository::slotsOverCapacity( $pid, 2 ), 'üç randevu, ama takvim başına en çok iki' );
		$this->assertSame( 1, ReservationRepository::slotsOverCapacity( $pid, 1 ) );
	}
}
