<?php
/**
 * Task 14: tarafsız genişletme noktalarının sözleşme testleri (D6). Kanca adı, bağımsız değişken sayısı/türü ve
 * `docs/hooks.md` ile kaynak kodun birebir uyumu.
 *
 * @package MhmTemzilo\Tests
 */

namespace MhmTemzilo\Tests\Hooks;

use MhmTemzilo\Availability\RestController as AvailabilityRest;
use MhmTemzilo\Db\Schema;
use MhmTemzilo\Reservation\ReservationRepository;
use MhmTemzilo\Reservation\SlotTakenException;
use MhmTemzilo\Tests\Support\TemziloTestCase;

class HookContractTest extends TemziloTestCase {

	/**
	 * Yakalanan çağrılar: [kanca => list<args>].
	 *
	 * @var array<string,list<array<int,mixed>>>
	 */
	private array $calls = array();

	public function set_up(): void {
		parent::set_up();
		$this->calls = array();
	}

	public function tear_down(): void {
		$_POST = array();
		remove_all_filters( 'mhmtemzilo_availability_slot' );
		remove_all_actions( 'mhmtemzilo_after_booking_saved' );
		parent::tear_down();
	}

	/**
	 * Kancayı tüm bağımsız değişkenleriyle dinler.
	 *
	 * @param string $hook Kanca.
	 */
	private function spy( string $hook ): void {
		add_action(
			$hook,
			function ( ...$args ) use ( $hook ) {
				$this->calls[ $hook ][] = $args;
			},
			10,
			10
		);
	}

	private static function utc( string $s ): \DateTimeImmutable {
		return new \DateTimeImmutable( $s, new \DateTimeZone( 'UTC' ) );
	}

	/**
	 * Geçerli bir claim isteği.
	 *
	 * @param array<string,mixed> $over Ezmeler.
	 * @return array<string,mixed>
	 */
	private function req( array $over = array() ): array {
		return array_merge(
			array(
				'product_id'      => 11,
				'variation_id'    => 0,
				'order_id'        => 801,
				'order_item_id'   => 7,
				'calendars'       => array( 1 ),
				'slots'           => array( self::utc( '2026-11-17 07:00:00' ) ),
				'duration'        => 30,
				'buffer'          => 0,
				'status'          => 'confirmed',
				'payment_state'   => 'paid',
				'hold_expires_at' => null,
				'customer'        => array(
					'name'  => 'Ayşe Test',
					'email' => 'ayse@example.test',
					'phone' => '5550000000',
				),
				'location'        => 'Atölye',
			),
			$over
		);
	}

	/**
	 * Kaynakta bulunan sabit kanca adları: süzgeç/eylem çağrıları + COMMIT sonrası kuyruğa alınanlar.
	 *
	 * @return list<string>
	 */
	private function source_hooks(): array {
		$found = array();
		$it    = new \RecursiveIteratorIterator( new \RecursiveDirectoryIterator( dirname( __DIR__, 2 ) . '/src', \FilesystemIterator::SKIP_DOTS ) );
		foreach ( $it as $file ) {
			if ( 'php' !== $file->getExtension() ) {
				continue;
			}
			$code = (string) file_get_contents( $file->getPathname() );
			if ( preg_match_all( '/(?:apply_filters|do_action|\$pending\[\] = array)\(\s*\'(mhmtemzilo_[a-z_]+)\'/', $code, $m ) ) {
				$found = array_merge( $found, $m[1] );
			}
		}
		$found = array_values( array_unique( $found ) );
		sort( $found );
		return $found;
	}

	public function test_hooks_doc_lists_exactly_the_hooks_fired_by_the_source(): void {
		$doc = (string) file_get_contents( dirname( __DIR__, 2 ) . '/docs/hooks.md' );
		$this->assertNotSame( '', $doc, 'docs/hooks.md okunamadı' );
		$section = explode( '## Actions Temzilo listens to', $doc )[0];
		preg_match_all( '/^\| `(mhmtemzilo_[a-z_]+)` \|/m', $section, $m );
		$documented = array_values( array_unique( $m[1] ) );
		sort( $documented );
		$this->assertSame( $this->source_hooks(), $documented );
		foreach ( explode( "\n", $section ) as $row ) {
			if ( preg_match( '/^\| `mhmtemzilo_/', $row ) ) {
				$this->assertMatchesRegularExpression( '/\| 1\.\d\.\d \|$/', $row, 'her satırın "since" sütunu var' );
			}
		}
	}

	/**
	 * Kaynaktaki her kanca çağrısının geçirdiği bağımsız değişken sayısı ve türü (süzgeç/eylem). `$pending[]` yazımında
	 * sayı, içteki dizinin öğe sayısıdır.
	 *
	 * @return array<string,list<array{type:string,args:int}>>
	 */
	private function source_signatures(): array {
		$out = array();
		$it  = new \RecursiveIteratorIterator( new \RecursiveDirectoryIterator( dirname( __DIR__, 2 ) . '/src', \FilesystemIterator::SKIP_DOTS ) );
		foreach ( $it as $file ) {
			if ( 'php' !== $file->getExtension() ) {
				continue;
			}
			$t = array_values( array_filter( \PhpToken::tokenize( (string) file_get_contents( $file->getPathname() ) ), static fn( \PhpToken $x ): bool => ! $x->isIgnorable() ) );
			foreach ( $t as $i => $token ) {
				if ( ! $token->is( T_CONSTANT_ENCAPSED_STRING ) || ! str_starts_with( $token->text, "'mhmtemzilo_" ) || '(' !== $t[ $i - 1 ]->text ) {
					continue;
				}
				$before = strtolower( ltrim( $t[ $i - 2 ]->text, '\\' ) );
				if ( 'apply_filters' === $before || 'do_action' === $before ) {
					$out[ trim( $token->text, "'" ) ][] = array(
						'type' => 'do_action' === $before ? 'action' : 'filter',
						'args' => self::items( $t, $i - 1 ) - 1,
					);
				} elseif ( 'array' === $before && '=' === $t[ $i - 3 ]->text && ',' === $t[ $i + 1 ]->text ) {
					$out[ trim( $token->text, "'" ) ][] = array(
						'type' => 'action',
						'args' => self::items( $t, $i + 3 ),
					);
				}
			}
		}
		return $out;
	}

	/**
	 * Açılan parantezin içindeki üst düzey öğe sayısı (sondaki virgül sayılmaz).
	 *
	 * @param \PhpToken[] $t    Belirteçler.
	 * @param int         $open `(` ya da `[` konumu.
	 */
	private static function items( array $t, int $open ): int {
		$depth = 0;
		$count = 0;
		$item  = false;
		for ( $i = $open; isset( $t[ $i ] ); $i++ ) {
			$text = $t[ $i ]->text;
			if ( in_array( $text, array( '(', '[', '{' ), true ) ) {
				$item = $item || $depth > 0;
				++$depth;
			} elseif ( in_array( $text, array( ')', ']', '}' ), true ) ) {
				if ( 0 === --$depth ) {
					break;
				}
			} elseif ( ',' === $text && 1 === $depth ) {
				++$count;
				$item = false;
			} else {
				$item = true;
			}
		}
		return $count + ( $item ? 1 : 0 );
	}

	public function test_hooks_doc_signatures_match_the_source(): void {
		$doc     = (string) file_get_contents( dirname( __DIR__, 2 ) . '/docs/hooks.md' );
		$section = explode( '## Actions Temzilo listens to', $doc )[0];
		preg_match_all( '/^\| `(mhmtemzilo_[a-z_]+)` \| (filter|action) \| ([^|]+) \| ([^|]+) \|/m', $section, $rows, PREG_SET_ORDER );
		$source = $this->source_signatures();
		$this->assertSame( $this->source_hooks(), array_values( array_intersect( $this->source_hooks(), array_keys( $source ) ) ), 'her kancanın çağrı yeri okundu' );
		$this->assertCount( count( $source ), $rows );
		foreach ( $rows as list( , $hook, $type, $arguments, $returns ) ) {
			$count = preg_match_all( '/`[^`]*\$\w+`/', $arguments );
			foreach ( $source[ $hook ] as $call ) {
				$this->assertSame(
					array(
						'type' => $type,
						'args' => $count,
					),
					$call,
					$hook
				);
			}
			if ( 'filter' === $type ) {
				preg_match( '/^\s*`([^`]+) \$\w+`/', $arguments, $first );
				$this->assertSame( '`' . ( $first[1] ?? '' ) . '`', trim( $returns ), "$hook ilk değişkeninin türünü döndürür" );
			} else {
				$this->assertSame( 'none', trim( $returns ), $hook );
			}
		}
	}

	public function test_hooks_doc_describes_the_read_functions_as_they_are(): void {
		$doc = (string) file_get_contents( dirname( __DIR__, 2 ) . '/docs/hooks.md' );
		foreach ( array( 'mhmtemzilo_get_appointment', 'mhmtemzilo_get_appointments' ) as $name ) {
			$function = new \ReflectionFunction( $name );
			$params   = array_map(
				static fn( \ReflectionParameter $p ): string => $p->getType() . ' $' . $p->getName() . ( $p->isDefaultValueAvailable() && array() === $p->getDefaultValue() ? ' = array()' : '' ),
				$function->getParameters()
			);
			$this->assertStringContainsString( sprintf( '`%s( %s ): %s`', $name, implode( ', ', $params ), $function->getReturnType() ), $doc );
		}

		$id      = ReservationRepository::claim( $this->req() )[0];
		$section = explode( 'Arguments of `mhmtemzilo_get_appointments()`', explode( '## Reading appointments', $doc )[1] )[0];
		preg_match_all( '/^\| `([a-z_]+)` \|/m', $section, $m );
		$this->assertSame( array_keys( (array) mhmtemzilo_get_appointment( $id ) ), $m[1] );
	}

	public function test_hooks_doc_names_the_window_event_the_picker_listens_to(): void {
		$root = dirname( __DIR__, 2 );
		preg_match_all( "/addEventListener\( '(mhmtemzilo-[a-z-]+)'/", (string) file_get_contents( $root . '/src-react/checkout/Picker.js' ), $code );
		preg_match_all( '/^\| `(mhmtemzilo-[a-z-]+)` \|/m', (string) file_get_contents( $root . '/docs/hooks.md' ), $doc );
		$this->assertSame( array( 'mhmtemzilo-refresh-times' ), $code[1] );
		$this->assertSame( $code[1], $doc[1] );
	}

	public function test_hooks_doc_uses_neutral_wording(): void {
		$doc = strtolower( (string) file_get_contents( dirname( __DIR__, 2 ) . '/docs/hooks.md' ) );
		$this->assertDoesNotMatchRegularExpression( '/\b(pro|license|licence|premium|upgrade|unlock\w*)\b/', $doc );
	}

	public function test_availability_slot_filter_args_and_null_fallback(): void {
		$slots = array(
			array(
				'start'     => '2026-11-17T10:00:00+03:00',
				'label'     => '10:00',
				'seatsLeft' => 3,
			),
		);
		$plain = AvailabilityRest::slot_payload( $slots, 5, 11 );
		$this->assertSame(
			array(
				array(
					'start'     => '2026-11-17T10:00:00+03:00',
					'label'     => '10:00',
					'seatsLeft' => 3,
					'capacity'  => 5,
				),
			),
			$plain
		);

		$seen = array();
		add_filter(
			'mhmtemzilo_availability_slot',
			static function ( ...$a ) use ( &$seen ) {
				$seen = $a;
				return $a[0];
			},
			10,
			4
		);
		AvailabilityRest::slot_payload( $slots, 5, 11 );
		$this->assertSame( $plain[0], $seen[0] );
		$this->assertSame( 3, $seen[1] );
		$this->assertSame( 5, $seen[2] );
		$this->assertSame( 11, $seen[3] );
		remove_all_filters( 'mhmtemzilo_availability_slot' );

		add_filter( 'mhmtemzilo_availability_slot', '__return_null' );
		$this->assertSame( $plain, AvailabilityRest::slot_payload( $slots, 5, 11 ), 'null dönerse özgün dilim' );
		remove_all_filters( 'mhmtemzilo_availability_slot' );
		add_filter( 'mhmtemzilo_availability_slot', '__return_false' );
		$this->assertSame( $plain, AvailabilityRest::slot_payload( $slots, 5, 11 ), 'dizi olmayan dönerse özgün dilim' );
	}

	public function test_after_booking_saved_contexts_once_per_reservation(): void {
		$this->spy( 'mhmtemzilo_after_booking_saved' );

		$ids = ReservationRepository::claim( $this->req( array( 'slots' => array( self::utc( '2026-11-17 07:00:00' ), self::utc( '2026-11-17 09:00:00' ) ) ) ) );
		$this->assertSame( array( array( $ids[0], 'claim' ), array( $ids[1], 'claim' ) ), $this->calls['mhmtemzilo_after_booking_saved'] );

		$this->calls = array();
		$this->assertTrue( ReservationRepository::reschedule( $ids[0], self::utc( '2026-11-17 11:00:00' ), true, false ) );
		$this->assertSame( array( array( $ids[0], 'reschedule' ) ), $this->calls['mhmtemzilo_after_booking_saved'] );

		$this->calls = array();
		$this->assertTrue( ReservationRepository::setStatus( $ids[1], 'expired', null, array( 'reason' => 'test' ) ) );
		$this->assertSame( array( array( $ids[1], 'status' ) ), $this->calls['mhmtemzilo_after_booking_saved'] );

		$this->calls = array();
		$this->assertTrue( ReservationRepository::reclaim( $ids[1], array( 'reason' => 'late' ) ) );
		$this->assertSame( array( array( $ids[1], 'reclaim' ) ), $this->calls['mhmtemzilo_after_booking_saved'] );

		$this->calls = array();
		$new         = ReservationRepository::replaceForOrder( 801, $this->req( array( 'slots' => array( self::utc( '2026-11-18 07:00:00' ) ) ) ) );
		$got         = $this->calls['mhmtemzilo_after_booking_saved'];
		$this->assertCount( 3, $got, 'siparişin 2 satırı supersede + 1 yeni' );
		$this->assertSame( array( array( $new[0], 'claim' ) ), array_values( array_filter( $got, static fn( array $c ): bool => 'claim' === $c[1] ) ) );
		$this->assertCount( 2, array_filter( $got, static fn( array $c ): bool => 'replace' === $c[1] ) );
	}

	/**
	 * (Final review M10) Durum değişmese de `status` bağlamı tam bir kez tetiklenir; `mhmtemzilo_reservation_status` tetiklenmez.
	 */
	public function test_after_booking_saved_status_fires_once_on_a_no_op_status_write(): void {
		$ids = ReservationRepository::claim( $this->req() );
		$this->spy( 'mhmtemzilo_after_booking_saved' );
		$this->spy( 'mhmtemzilo_reservation_status' );
		$this->calls = array();
		$before      = ReservationRepository::find( $ids[0] );
		$this->assertTrue( ReservationRepository::setStatus( $ids[0], $before->status, null, array( 'reason' => 'noop' ) ) );
		$this->assertSame( array( array( $ids[0], 'status' ) ), $this->calls['mhmtemzilo_after_booking_saved'] );
		$this->assertArrayNotHasKey( 'mhmtemzilo_reservation_status', $this->calls, 'durum değişmedi: durum kancası yok' );
		$this->assertSame( $before->status, ReservationRepository::find( $ids[0] )->status );
	}

	public function test_after_booking_saved_never_fires_on_rollback_and_runs_after_commit(): void {
		global $wpdb;
		ReservationRepository::claim( $this->req() );
		$this->spy( 'mhmtemzilo_after_booking_saved' );
		$this->calls = array();
		try {
			ReservationRepository::claim( $this->req( array( 'order_id' => 802 ) ) );
			$this->fail( 'çakışma bekleniyordu' );
		} catch ( SlotTakenException $e ) {
			unset( $e );
		}
		$this->assertArrayNotHasKey( 'mhmtemzilo_after_booking_saved', $this->calls, 'geri alınan işlem olay üretmez' );

		// Kanca çalışırken satır görünür (COMMIT sonrası).
		$visible = null;
		add_action(
			'mhmtemzilo_after_booking_saved',
			static function ( int $id ) use ( &$visible, $wpdb ) {
				$table   = Schema::table( 'reservations' );
				$visible = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$table} WHERE id = %d", $id ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery -- test.
			}
		);
		ReservationRepository::claim(
			$this->req(
				array(
					'order_id' => 803,
					'slots'    => array( self::utc( '2026-11-17 15:00:00' ) ),
				)
			)
		);
		$this->assertSame( 1, $visible );
	}
}
