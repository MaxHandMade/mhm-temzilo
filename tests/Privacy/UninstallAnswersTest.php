<?php
/**
 * Kaldırma: "tüm veriyi sil" açıkken sipariş cevap metası da gider (spec §3.3.9, Codex r3 #7, r3b #1-#2).
 *
 * @package MhmTemzilo\Tests
 */

namespace MhmTemzilo\Tests\Privacy;

use MhmTemzilo\Checkout\CheckoutFlow;
use MhmTemzilo\Db\Schema;
use MhmTemzilo\Support\Fresh;
use MhmTemzilo\Tests\Support\TemziloTestCase;

// phpcs:disable WordPress.DB -- test okuması/yazması; sabit tablo adları.

class UninstallAnswersTest extends TemziloTestCase {

	/**
	 * Depolama seçenekleri.
	 *
	 * @var array<string,mixed>|null
	 */
	private ?array $storage_before = null;

	/**
	 * Kurulan siparişler.
	 *
	 * @var list<int>
	 */
	private array $orders = array();

	/**
	 * Hata atılacak sipariş kimlikleri.
	 *
	 * @var list<int>
	 */
	private array $throwing = array();

	/**
	 * Silme sonrası metası sessizce geri yazılacak sipariş kimlikleri.
	 *
	 * @var list<int>
	 */
	private array $restoring = array();

	/**
	 * HPOS kipi.
	 *
	 * @var bool
	 */
	private bool $hpos_mode = false;

	public function tear_down(): void {
		try {
			unset( $GLOBALS['mhmappt_uninstall_sql_only'] );
			remove_action( 'deleted_order_meta', array( $this, 'fail_hook' ), 10 );
			foreach ( $this->orders as $id ) {
				Fresh::order( $id )?->delete( true );
			}
			if ( null !== $this->storage_before ) {
				update_option( 'woocommerce_custom_orders_table_enabled', $this->storage_before['enabled'] );
				update_option( 'woocommerce_custom_orders_table_data_sync_enabled', $this->storage_before['sync'] );
			}
			Schema::install();
			Schema::flushColumnsReady();
		} finally {
			parent::tear_down();
		}
	}

	/**
	 * Depolama kipleri.
	 *
	 * @return array<string,array{0:bool}>
	 */
	public function storage_modes(): array {
		return array(
			'legacy' => array( false ),
			'hpos'   => array( true ),
		);
	}

	/**
	 * Depoyu kurar (eşitleme açık: HPOS'ta postmeta kopyası da yazılır).
	 *
	 * @param bool $hpos HPOS.
	 */
	private function use_storage( bool $hpos ): void {
		$sync                 = \Automattic\WooCommerce\Internal\DataStores\Orders\DataSynchronizer::class;
		$this->hpos_mode      = $hpos;
		$this->storage_before = array(
			'enabled' => get_option( 'woocommerce_custom_orders_table_enabled' ),
			'sync'    => get_option( 'woocommerce_custom_orders_table_data_sync_enabled' ),
		);
		if ( $hpos ) {
			wc_get_container()->get( $sync )->create_database_tables();
		}
		update_option( 'woocommerce_custom_orders_table_enabled', $hpos ? 'yes' : 'no' );
		update_option( 'woocommerce_custom_orders_table_data_sync_enabled', $hpos ? 'yes' : 'no' );
	}

	/**
	 * Cevaplı sipariş.
	 *
	 * @param string $status Durum.
	 */
	private function make_order( string $status = 'processing' ): int {
		$order = wc_create_order( array( 'status' => $status ) );
		$order->update_meta_data( CheckoutFlow::META_ANSWERS, '[{"id":"n","label":"N","type":"text","value":"x"}]' );
		$order->update_meta_data( '_mhmappt_label', 'Etiket' );
		$order->save();
		$this->orders[] = $order->get_id();
		return $order->get_id();
	}

	private function run_uninstall( bool $delete ): void {
		update_option( 'mhmappt_rules', array( 'deleteDataOnUninstall' => $delete ) );
		if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
			define( 'WP_UNINSTALL_PLUGIN', 'mhm-temzilo/mhm-temzilo.php' ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedConstantFound -- çekirdeğin kaldırma sabiti.
		}
		remove_filter( 'query', array( $this, '_create_temporary_tables' ) );
		remove_filter( 'query', array( $this, '_drop_temporary_tables' ) );
		try {
			include dirname( __DIR__, 2 ) . '/uninstall.php';
		} finally {
			Schema::install();
			add_filter( 'query', array( $this, '_create_temporary_tables' ) );
			add_filter( 'query', array( $this, '_drop_temporary_tables' ) );
		}
	}

	/**
	 * Ham kopya sayıları: postmeta ve HPOS meta tablosu.
	 *
	 * @param int $id Sipariş.
	 * @return array{post:int,hpos:int}
	 */
	private function copies( int $id ): array {
		global $wpdb;
		$hpos_table = $wpdb->prefix . 'wc_orders_meta';
		$hpos_ok    = $hpos_table === $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $hpos_table ) ) );
		return array(
			'post' => (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->postmeta} WHERE post_id = %d AND meta_key = %s", $id, CheckoutFlow::META_ANSWERS ) ),
			'hpos' => $hpos_ok ? (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$hpos_table} WHERE order_id = %d AND meta_key = %s", $id, CheckoutFlow::META_ANSWERS ) ) : 0,
		);
	}

	/**
	 * Her iki depolamada çalışır.
	 *
	 * @dataProvider storage_modes
	 * @param bool $hpos HPOS.
	 */
	public function test_delete_option_removes_answers_via_crud_in_every_status( bool $hpos ): void {
		$this->use_storage( $hpos );
		$ids = array(
			$this->make_order( 'processing' ),
			$this->make_order( 'trash' ),
			$this->make_order( 'checkout-draft' ),
		);
		wp_cache_set( 'probe', 'x' ); // Önbellek durumu: aşağıda sipariş nesnesi önbellekten okunur.
		foreach ( $ids as $id ) {
			wc_get_order( $id );
		}

		$this->run_uninstall( true );

		foreach ( $ids as $id ) {
			$cached = wc_get_order( $id );
			$this->assertSame( '', (string) $cached->get_meta( CheckoutFlow::META_ANSWERS ), 'önbellekli nesne de boş' );
			$this->assertSame( '', (string) Fresh::order( $id )->get_meta( CheckoutFlow::META_ANSWERS ) );
			$this->assertSame( array( 'post' => 0, 'hpos' => 0 ), $this->copies( $id ), 'iki depoda da kopya yok' ); // phpcs:ignore Universal.Arrays.MixedKeyedUnkeyedArray,WordPress.Arrays.ArrayDeclarationSpacing
			$this->assertSame( 'Etiket', Fresh::order( $id )->get_meta( '_mhmappt_label' ), 'sipariş geçmişi kalır' );
		}
	}

	/**
	 * `deleted_order_meta` kancası: hata at ya da metayı sessizce geri yaz.
	 *
	 * @param int    $meta_id   Meta.
	 * @param int    $object_id Sipariş.
	 * @param string $meta_key  Anahtar.
	 * @throws \RuntimeException Hata atılacak siparişte.
	 */
	public function fail_hook( $meta_id, $object_id, $meta_key ): void {
		unset( $meta_id );
		if ( CheckoutFlow::META_ANSWERS !== $meta_key ) {
			return;
		}
		if ( in_array( (int) $object_id, $this->throwing, true ) ) {
			throw new \RuntimeException( 'kalıcı hata' );
		}
		if ( in_array( (int) $object_id, $this->restoring, true ) ) {
			global $wpdb;
			$table = $this->hpos_mode ? $wpdb->prefix . 'wc_orders_meta' : $wpdb->postmeta;
			$key   = $this->hpos_mode ? 'order_id' : 'post_id';
			$wpdb->insert( $table, array( $key => (int) $object_id, 'meta_key' => CheckoutFlow::META_ANSWERS, 'meta_value' => 'x' ) ); // phpcs:ignore Universal.Arrays.MixedKeyedUnkeyedArray,WordPress.Arrays.ArrayDeclarationSpacing
		}
	}

	/**
	 * 100'den fazla sipariş: bir kısmı hata atar, bir kısmı sessizce metasını korur. Kaldırma biter, kalanlar temizlenir.
	 *
	 * @dataProvider storage_modes
	 * @param bool $hpos HPOS.
	 */
	public function test_failing_orders_do_not_stall_the_uninstall_loop( bool $hpos ): void {
		$this->use_storage( $hpos );
		$ids = array();
		for ( $i = 0; $i < 109; $i++ ) {
			$ids[] = $this->make_order();
		}
		// En düşük 103 kimlik sessizce metasını korur (ilk parti tamamen başarısız); sonra 3 hata atan; sonra 3 sağlam sipariş.
		$this->restoring = array_slice( $ids, 0, 103 );
		$this->throwing  = array_slice( $ids, 103, 3 );
		add_action( 'deleted_order_meta', array( $this, 'fail_hook' ), 10, 4 );

		$this->run_uninstall( true );

		foreach ( $this->restoring as $id ) {
			$this->assertNotSame( '', (string) Fresh::order( $id )->get_meta( CheckoutFlow::META_ANSWERS ), 'sessizce başarısız sipariş metasını korur' );
		}
		foreach ( array_slice( $ids, 106 ) as $id ) {
			$this->assertSame( '', (string) Fresh::order( $id )->get_meta( CheckoutFlow::META_ANSWERS ), 'tam bir parti başarısızdan sonraki siparişler de temizlenir' );
		}
	}

	/**
	 * Parti sayısının sınırı yoktur: çok siparişli mağazada son sipariş de temizlenir. Siparişlerin çoğu yalnız kimliktir
	 * (parti başına bir), gerçek sipariş 510. partide gelir.
	 */
	public function test_every_batch_is_worked_off(): void {
		$real = $this->make_order();
		$call = 0;
		$feed = static function ( $found, $args ) use ( &$call, $real ) {
			if ( CheckoutFlow::META_ANSWERS !== ( $args['meta_key'] ?? '' ) ) {
				return $found;
			}
			++$call;
			if ( $call < 510 ) {
				return array( 90000000 + $call );
			}
			return 510 === $call ? array( $real ) : array();
		};
		add_filter( 'woocommerce_order_query', $feed, 10, 2 );
		try {
			$this->run_uninstall( true );
		} finally {
			remove_filter( 'woocommerce_order_query', $feed, 10 );
		}
		$this->assertSame( '', (string) Fresh::order( $real )->get_meta( CheckoutFlow::META_ANSWERS ) );
		$this->assertSame( 511, $call );
	}

	/** Açılamayan (hata atan) sipariş kaldırmayı yarıda kesmez: ötekilerin cevabı ve tablolar yine silinir. */
	public function test_an_order_that_cannot_be_loaded_does_not_stop_the_uninstall(): void {
		$broken = $this->make_order();
		$sound  = $this->make_order();
		$throw  = static function ( $name, $type, $id ) use ( $broken ) {
			if ( (int) $id === $broken ) {
				throw new \RuntimeException( 'sipariş açılamadı' );
			}
			return $name;
		};
		add_filter( 'woocommerce_order_class', $throw, 10, 3 );
		try {
			$this->run_uninstall( true );
		} finally {
			remove_filter( 'woocommerce_order_class', $throw, 10 );
		}
		$this->assertSame( '', (string) Fresh::order( $sound )->get_meta( CheckoutFlow::META_ANSWERS ) );
	}

	public function test_sql_fallback_deletes_both_tables_and_flushes_cache(): void {
		$this->use_storage( true );
		$id = $this->make_order();
		$this->assertSame( 1, $this->copies( $id )['hpos'] );
		$this->assertSame( 1, $this->copies( $id )['post'] );
		wp_cache_set( 'probe', 'x', 'mhm-probe' );
		$GLOBALS['mhmappt_uninstall_sql_only'] = true; // Test dikişi: WooCommerce etkin değil gibi.

		$this->run_uninstall( true );

		$this->assertSame( array( 'post' => 0, 'hpos' => 0 ), $this->copies( $id ) ); // phpcs:ignore Universal.Arrays.MixedKeyedUnkeyedArray,WordPress.Arrays.ArrayDeclarationSpacing
		$this->assertFalse( wp_cache_get( 'probe', 'mhm-probe' ), 'wp_cache_flush çağrıldı' );
	}

	public function test_option_off_deletes_nothing(): void {
		$this->use_storage( true );
		$id = $this->make_order();

		$this->run_uninstall( false );

		$this->assertNotSame( '', (string) Fresh::order( $id )->get_meta( CheckoutFlow::META_ANSWERS ) );
		$this->assertSame( 1, $this->copies( $id )['hpos'] );
	}
}
