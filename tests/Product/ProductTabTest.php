<?php
/**
 * Ürün sekmesi kayıt sınırları.
 *
 * @package MhmTemzilo\Tests
 */

namespace MhmTemzilo\Tests\Product;

use MhmTemzilo\Product\CapacityNotice;
use MhmTemzilo\Product\ProductTab;
use MhmTemzilo\Reservation\Capacity;
use MhmTemzilo\Tests\Support\TemziloTestCase;

class ProductTabTest extends TemziloTestCase {

	public function tear_down(): void {
		$_POST = array();
		parent::tear_down();
	}

	public function test_save_rejects_duration_above_max(): void {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$p = new \WC_Product_Simple();
		$p->set_name( 'Danışmanlık' );
		$p->set_regular_price( '100' );
		$p->update_meta_data( '_mhmappt_enabled', 'yes' );
		$p->update_meta_data( '_mhmappt_duration', '60' );
		$p->save();
		$id = $p->get_id();

		$_POST = array(
			'_mhmappt_enabled'       => 'yes',
			'_mhmappt_duration'      => '495',
			'_mhmappt_min_slots'     => '1',
			'_mhmappt_max_slots'     => '3',
			'_mhmappt_pricing'       => 'per_slot',
			'woocommerce_meta_nonce' => wp_create_nonce( 'woocommerce_save_data' ),
		);
		ProductTab::save( $id );
		$this->assertSame( '60', (string) wc_get_product( $id )->get_meta( '_mhmappt_duration' ) );
		$this->assertContains(
			'Temzilo: the slot length must be a multiple of 15 minutes (15 to 480).',
			\WC_Admin_Meta_Boxes::$meta_box_errors
		);

		$_POST['_mhmappt_duration'] = '480';
		ProductTab::save( $id );
		$this->assertSame( '480', (string) wc_get_product( $id )->get_meta( '_mhmappt_duration' ) );
	}

	/**
	 * R26: kayıt yalnız geçerli `woocommerce_meta_nonce` (`woocommerce_save_data`) ile yazar; eksik ya da bozuk nonce'ta
	 * hiçbir alan değişmez ve ölümcül hata yoktur.
	 */
	public function test_save_without_valid_nonce_writes_nothing(): void {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$p = new \WC_Product_Simple();
		$p->set_name( 'Danışmanlık' );
		$p->set_regular_price( '100' );
		$p->update_meta_data( '_mhmappt_enabled', 'yes' );
		$p->update_meta_data( '_mhmappt_duration', '60' );
		$p->save();
		$id = $p->get_id();

		foreach ( array( null, 'bozuk' ) as $nonce ) {
			$_POST = array(
				'_mhmappt_enabled'   => 'no',
				'_mhmappt_duration'  => '120',
				'_mhmappt_min_slots' => '1',
				'_mhmappt_max_slots' => '1',
				'_mhmappt_pricing'   => 'per_slot',
			);
			if ( null !== $nonce ) {
				$_POST['woocommerce_meta_nonce'] = $nonce;
			}
			ProductTab::save( $id );
			$product = wc_get_product( $id );
			$this->assertSame( 'yes', (string) $product->get_meta( '_mhmappt_enabled' ), 'nonce yok/bozuk: kapatma yazılmadı' );
			$this->assertSame( '60', (string) $product->get_meta( '_mhmappt_duration' ) );
		}
	}

	/**
	 * (Final review M5) "Sekmeyi aç" betiği WC'nin ürün meta kutusu betiğine bağlı satır içi betiktir; yalnız ürün ekranında eklenir.
	 */
	public function test_open_tab_script_is_inline_on_wc_handle_only_on_product_screen(): void {
		$handle = 'wc-admin-product-meta-boxes';
		// Küresel betik kaydı önceki testlerden kalıntı taşıyabilir (WC bu tutamağa satır içi veri eklemiş olabilir): kendi durumumuz.
		$saved                 = $GLOBALS['wp_scripts'] ?? null;
		$GLOBALS['wp_scripts'] = new \WP_Scripts(); // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- test kendi küresel kaydını kurar ve geri koyar.
		try {
			wp_register_script( $handle, '', array(), '1', true ); // WC'nin kaydını taklit eder (10'da kaydolur).
			wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );

			set_current_screen( 'edit-page' );
			ProductTab::enqueue_open_script( 'edit.php' );
			$this->assertEmpty( wp_scripts()->get_data( $handle, 'after' ), 'ürün olmayan ekranda eklenmez' );

			set_current_screen( 'product' );
			ProductTab::enqueue_open_script( 'post.php' );
			$after = (string) implode( '', (array) wp_scripts()->get_data( $handle, 'after' ) );
			$this->assertStringContainsString( '#mhmtemzilo_product_data', $after );
			$this->assertStringContainsString( "addEventListener('load'", $after );
		} finally {
			set_current_screen( 'front' );
			$GLOBALS['wp_scripts'] = $saved; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- test kendi küresel kaydını kurar ve geri koyar.
		}
	}

	/**
	 * (Final review M6) Sekme etiketi ham metindir: WC `esc_html` ile kendisi kaçışlar.
	 */
	public function test_tab_label_is_not_pre_escaped(): void {
		$tabs = ProductTab::add_tab( array() );
		$this->assertSame( __( 'Temzilo', 'mhm-temzilo' ), $tabs['mhmtemzilo']['label'] );
	}

	/**
	 * Kapasite alanıyla bir kayıt gönderir.
	 *
	 * @param int                  $id    Ürün.
	 * @param array<string,string> $extra Ek/ezilen alanlar.
	 */
	private function save_with( int $id, array $extra ): void {
		$_POST = $extra + array(
			'_mhmappt_enabled'       => 'yes',
			'_mhmappt_duration'      => '60',
			'_mhmappt_min_slots'     => '1',
			'_mhmappt_max_slots'     => '3',
			'_mhmappt_pricing'       => 'per_slot',
			'woocommerce_meta_nonce' => wp_create_nonce( 'woocommerce_save_data' ),
		);
		ProductTab::save( $id );
		$_POST = array();
	}

	/**
	 * Ürün ekranının kaydı gerçek sırayla: Temzilo kancası önce bağlanır, WooCommerce'inki (10) sonra; formda
	 * `_sold_individually` kutusu işaretsizdir.
	 */
	public function test_sold_individually_survives_the_woocommerce_save(): void {
		require_once WC_ABSPATH . 'includes/admin/class-wc-admin-meta-boxes.php';
		require_once WC_ABSPATH . 'includes/admin/meta-boxes/class-wc-meta-box-product-data.php';
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		remove_all_actions( 'woocommerce_process_product_meta' );
		ProductTab::register();
		add_action( 'woocommerce_process_product_meta', 'WC_Meta_Box_Product_Data::save', 10, 2 );

		foreach ( array(
			'fixed'    => true,
			'per_slot' => false,
		) as $pricing => $expected ) {
			$id    = $this->bookable_product();
			$_POST = array(
				'product-type'           => 'simple',
				'_regular_price'         => '100',
				'_mhmappt_enabled'       => 'yes',
				'_mhmappt_duration'      => '60',
				'_mhmappt_min_slots'     => '1',
				'_mhmappt_max_slots'     => '3',
				'_mhmappt_pricing'       => $pricing,
				'woocommerce_meta_nonce' => wp_create_nonce( 'woocommerce_save_data' ),
			);
			do_action( 'woocommerce_process_product_meta', $id, get_post( $id ) ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- WooCommerce kancası.
			$_POST = array();
			$this->assertSame( $expected, wc_get_product( $id )->get_sold_individually(), $pricing );
		}
	}

	/**
	 * Sabit fiyatla kaydedilen hizmette kutu işaretli gelir ve form onu geri gönderir. Saat başı fiyata ve birden çok saate
	 * geçilince kalkmalı (yoksa WooCommerce iki saatlik siparişi reddeder); en çok bir saatte mağazanın seçimi kalır.
	 */
	public function test_a_service_that_sells_several_times_is_not_sold_individually(): void {
		require_once WC_ABSPATH . 'includes/admin/class-wc-admin-meta-boxes.php';
		require_once WC_ABSPATH . 'includes/admin/meta-boxes/class-wc-meta-box-product-data.php';
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		remove_all_actions( 'woocommerce_process_product_meta' );
		ProductTab::register();
		add_action( 'woocommerce_process_product_meta', 'WC_Meta_Box_Product_Data::save', 10, 2 );
		$save = static function ( int $id, string $pricing, string $max, bool $box ): bool {
			$_POST = ( $box ? array( '_sold_individually' => 'yes' ) : array() ) + array(
				'product-type'           => 'simple',
				'_regular_price'         => '100',
				'_mhmappt_enabled'       => 'yes',
				'_mhmappt_duration'      => '60',
				'_mhmappt_min_slots'     => '1',
				'_mhmappt_max_slots'     => $max,
				'_mhmappt_pricing'       => $pricing,
				'woocommerce_meta_nonce' => wp_create_nonce( 'woocommerce_save_data' ),
			);
			do_action( 'woocommerce_process_product_meta', $id, get_post( $id ) ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- WooCommerce kancası.
			$_POST = array();
			return wc_get_product( $id )->get_sold_individually();
		};

		$id = $this->bookable_product();
		$this->assertTrue( $save( $id, 'fixed', '1', false ) );
		$this->assertFalse( $save( $id, 'per_slot', '3', true ) );
		$this->assertTrue( $save( $id, 'per_slot', '1', true ), 'en çok bir saat: mağazanın kutusu kalır' );
		$this->assertFalse( $save( $id, 'per_slot', '1', false ) );
	}

	private function bookable_product(): int {
		$p = new \WC_Product_Simple();
		$p->set_name( 'Danışmanlık' );
		$p->set_regular_price( '100' );
		$p->update_meta_data( '_mhmappt_enabled', 'yes' );
		$p->update_meta_data( '_mhmappt_duration', '60' );
		return $p->save();
	}

	public function test_panel_renders_capacity_field_1_to_50(): void {
		global $post;
		require_once WC_ABSPATH . 'includes/admin/wc-meta-box-functions.php';
		$id   = $this->bookable_product();
		$post = get_post( $id ); // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- WC alan yardımcısı $post okur.
		ob_start();
		ProductTab::render_panel();
		$html = (string) ob_get_clean();
		$this->assertMatchesRegularExpression( '/id="_mhmappt_capacity"[^>]*/', $html );
		$this->assertMatchesRegularExpression( '/<input[^>]*id="_mhmappt_capacity"[^>]*min="1"[^>]*max="50"|<input[^>]*id="_mhmappt_capacity"[^>]*max="50"[^>]*min="1"/', $html );
	}

	public function test_save_writes_capacity_and_rejects_out_of_range(): void {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$id = $this->bookable_product();

		$this->save_with( $id, array( '_mhmappt_capacity' => '8' ) );
		$this->assertSame( 8, Capacity::forProduct( $id ) );

		foreach ( array( '0', '51', '-2', 'x', '3.5' ) as $bad ) {
			$this->save_with( $id, array( '_mhmappt_capacity' => $bad ) );
			$this->assertSame( 8, Capacity::forProduct( $id ), "kapasite '$bad' reddedilir, eski değer kalır" );
		}
		$this->assertContains( 'Temzilo: the capacity must be a whole number from 1 to 50.', \WC_Admin_Meta_Boxes::$meta_box_errors );

		$this->save_with( $id, array( '_mhmappt_capacity' => '50' ) );
		$this->assertSame( 50, Capacity::forProduct( $id ) );
		$this->save_with( $id, array( '_mhmappt_capacity' => '' ) );
		$this->assertSame( 1, Capacity::forProduct( $id ), 'boş alan = 1' );
	}

	public function test_lowering_below_future_bookings_sets_a_notice_once(): void {
		$admin = self::factory()->user->create( array( 'role' => 'administrator' ) );
		wp_set_current_user( $admin );
		$id = $this->bookable_product();
		$this->save_with( $id, array( '_mhmappt_capacity' => '5' ) );
		$this->assertFalse( get_transient( CapacityNotice::KEY_PREFIX . $admin ), 'rezervasyon yok: uyarı yok' );

		$this->save_with( $id, array( '_mhmappt_capacity' => '2' ) );
		$this->assertFalse( get_transient( CapacityNotice::KEY_PREFIX . $admin ), 'düşürülen değer hâlâ yeterli: uyarı yok' );
	}

	public function test_notice_renders_for_the_user_and_is_consumed(): void {
		$admin = self::factory()->user->create( array( 'role' => 'administrator' ) );
		wp_set_current_user( $admin );
		CapacityNotice::flag( 7, 2 );

		ob_start();
		CapacityNotice::render();
		$html = (string) ob_get_clean();
		$this->assertStringContainsString( 'notice-warning', $html );
		$this->assertStringContainsString( '2 upcoming times', $html );
		$this->assertFalse( get_transient( CapacityNotice::KEY_PREFIX . $admin ) );

		ob_start();
		CapacityNotice::render();
		$this->assertSame( '', (string) ob_get_clean(), 'ikinci yüklemede yok' );

		CapacityNotice::flag( 7, 1 );
		ob_start();
		CapacityNotice::render();
		$this->assertStringContainsString( '1 upcoming time', (string) ob_get_clean() );
	}

	/** Kapasite, uyarı gösterilmeden yeniden yükseltilirse eski uyarı kalmaz; başka hizmetin uyarısı kalır. */
	public function test_a_pending_capacity_notice_goes_when_the_seats_are_enough_again(): void {
		$admin = self::factory()->user->create( array( 'role' => 'administrator' ) );
		wp_set_current_user( $admin );
		$id = $this->bookable_product();
		$this->save_with( $id, array( '_mhmappt_capacity' => '1' ) );

		CapacityNotice::flag( $id, 2 );
		$this->save_with( $id, array( '_mhmappt_capacity' => '5' ) );
		$this->assertFalse( get_transient( CapacityNotice::KEY_PREFIX . $admin ) );

		CapacityNotice::flag( $id + 1, 2 );
		$this->save_with( $id, array( '_mhmappt_capacity' => '4' ) );
		$this->assertNotFalse( get_transient( CapacityNotice::KEY_PREFIX . $admin ), 'başka hizmetin uyarısı' );
	}
}
