<?php
/**
 * Hizmetin kendi saatlerinin ürün ekranından kaydı, başka yollardan kayıtta korunması ve kayıttan sonraki uyarı.
 *
 * Mağaza (`DefaultsSeed`): Berlin (yazın UTC+2), hafta içi 09:00–12:00 ve 13:00–17:00, süre 30 dk; Pazartesi 2031-07-14.
 *
 * @package MhmTemzilo\Tests
 */

namespace MhmTemzilo\Tests\Product;

use MhmTemzilo\Admin\Menu;
use MhmTemzilo\Product\HoursNotice;
use MhmTemzilo\Product\ProductTab;
use MhmTemzilo\Schedule\OwnHours;
use MhmTemzilo\Schedule\WeeklySchedule;
use MhmTemzilo\Tests\Support\DefaultsSeed;
use MhmTemzilo\Tests\Support\TemziloTestCase;
use MhmTemzilo\Tests\Support\WcLogCapture;

class ProductHoursTest extends TemziloTestCase {

	use WcLogCapture;

	private const FIELD = '_mhmappt_hours_json';

	/**
	 * Çekirdek seçenekleri yedeği.
	 *
	 * @var array<string,mixed>
	 */
	private array $core_options = array();

	private int $admin;

	private int $product;

	/**
	 * `mhmtemzilo_schedule_changed` sayısı.
	 *
	 * @var int
	 */
	private int $announced = 0;

	public function set_up(): void {
		parent::set_up();
		global $wp_rest_server; // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- çekirdek küresel.
		$wp_rest_server = new \WP_REST_Server(); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound
		do_action( 'rest_api_init', $wp_rest_server ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- çekirdek kancası.
		$this->core_options = DefaultsSeed::core_options();
		DefaultsSeed::shop( 0 );
		$this->product = DefaultsSeed::product( 1 );
		$this->admin   = self::factory()->user->create( array( 'role' => 'administrator' ) );
		wp_set_current_user( $this->admin );
		\WC_Admin_Meta_Boxes::$meta_box_errors = array();
		$this->announced                       = 0;
		add_action( 'mhmtemzilo_schedule_changed', array( $this, 'count_announcement' ) );
	}

	public function tear_down(): void {
		global $wp_rest_server; // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- çekirdek küresel.
		$wp_rest_server = null; // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound
		remove_action( 'mhmtemzilo_schedule_changed', array( $this, 'count_announcement' ) );
		\WC_Admin_Meta_Boxes::$meta_box_errors = array();
		$_POST                                 = array();
		$_REQUEST                              = array();
		wp_set_current_user( 0 );
		DefaultsSeed::restore_core_options( $this->core_options );
		parent::tear_down();
	}

	public function count_announcement(): void {
		++$this->announced;
	}

	// ------------------------------------------------------------------------------------------------ yardımcılar

	/**
	 * Haftanın alandaki yazımı.
	 *
	 * @param array<int,string[]> $days Bkz. `DefaultsSeed::week()`.
	 */
	private static function json( array $days ): string {
		return (string) wp_json_encode( DefaultsSeed::week( $days ) );
	}

	/**
	 * Ürün ekranından kayıt. Alanlar tarayıcıdaki gibi ters bölü ile kaçışlı gelir.
	 *
	 * @param array<string,mixed> $extra Ek/ezilen alanlar.
	 */
	private function save( array $extra ): void {
		$_POST                                 = wp_slash(
			$extra + array(
				'_mhmappt_enabled'       => 'yes',
				'_mhmappt_duration'      => '30',
				'_mhmappt_min_slots'     => '1',
				'_mhmappt_max_slots'     => '3',
				'_mhmappt_pricing'       => 'per_slot',
				'_mhmappt_horizon_days'  => '62',
				'woocommerce_meta_nonce' => wp_create_nonce( 'woocommerce_save_data' ),
			)
		);
		\WC_Admin_Meta_Boxes::$meta_box_errors = array();
		ProductTab::save( $this->product );
		$_POST = array();
	}

	/** Depodaki ham değer (önbelleksiz). */
	private function stored(): string {
		wp_cache_flush();
		return (string) get_post_meta( $this->product, OwnHours::META, true );
	}

	private static function notice(): string {
		ob_start();
		HoursNotice::render();
		return (string) ob_get_clean();
	}

	public function test_save_own_then_general(): void {
		$this->save( array() ); // Ekranın yazdığı diğer alanlar bir kez yerleşsin.
		$this->announced = 0;

		$own = self::json(
			array(
				1 => array( '14:00-18:00', '9:00-12:00' ),
				3 => array( '20:00-24:00' ),
			)
		);
		$this->save( array( self::FIELD => $own ) );
		$this->assertSame( array(), \WC_Admin_Meta_Boxes::$meta_box_errors );
		$clean = array(
			1 => array( '09:00-12:00', '14:00-18:00' ),
			3 => array( '20:00-24:00' ),
		);
		$this->assertSame( self::json( $clean ), $this->stored(), 'yedi gün, sıralı' );
		$this->assertSame( DefaultsSeed::week( $clean ), OwnHours::of( $this->product ) );
		$this->assertSame( 1, $this->announced );

		$this->save( array( self::FIELD => $own ) );
		$this->assertSame( 1, $this->announced, 'aynı değer: olay yok' );

		$this->save( array( self::FIELD => '' ) );
		$this->assertFalse( metadata_exists( 'post', $this->product, OwnHours::META ), 'genel saatler: meta silinir' );
		$this->assertNull( OwnHours::of( $this->product ) );
		$this->assertSame( 2, $this->announced );

		$this->save( array( self::FIELD => '' ) );
		$this->assertSame( 2, $this->announced );
	}

	/** Alan yoksa (JavaScript kapalı) ya da ürün satıştan kaldırılıyorsa saatler yerinde kalır. */
	public function test_missing_field_or_switching_off_keeps_the_hours(): void {
		$own = self::json( array( 1 => array( '14:00-18:00' ) ) );
		$this->save( array( self::FIELD => $own ) );
		$this->save( array( '_mhmappt_duration' => '60' ) );
		$this->assertSame( '60', (string) wc_get_product( $this->product )->get_meta( '_mhmappt_duration' ), 'kayıt yapıldı' );
		$this->assertSame( $own, $this->stored() );

		foreach ( array( array(), array( self::FIELD => '' ) ) as $extra ) {
			$this->save( array( '_mhmappt_enabled' => 'no' ) + $extra );
			$this->assertSame( 'no', (string) wc_get_product( $this->product )->get_meta( '_mhmappt_enabled' ) );
			$this->assertSame( $own, $this->stored() );
		}
	}

	/** İçe aktarma metayı dizi olarak yazabilir: kayıt uyarı vermez ve değeri olduğu gibi bırakır. */
	public function test_hours_stored_as_an_array_survive_a_save(): void {
		$array = array(
			1 => array(
				array(
					'from' => '14:00',
					'to'   => '18:00',
				),
			),
		);
		update_post_meta( $this->product, OwnHours::META, $array );
		$this->save( array( '_mhmappt_duration' => '60' ) );
		$this->assertSame( '60', (string) wc_get_product( $this->product )->get_meta( '_mhmappt_duration' ), 'kayıt yapıldı' );
		$this->assertSame( array(), \WC_Admin_Meta_Boxes::$meta_box_errors );
		wp_cache_flush();
		$this->assertSame( $array, get_post_meta( $this->product, OwnHours::META, true ) );

		$before = $this->announced;
		$this->save( array( '_mhmappt_duration' => '60' ) );
		$this->assertSame( $before, $this->announced, 'değişiklik yok' );
		$this->save( array( self::FIELD => '' ) );
		$this->assertFalse( metadata_exists( 'post', $this->product, OwnHours::META ) );
		$this->assertSame( $before + 1, $this->announced, 'dizi değerin silinmesi bir değişikliktir' );
	}

	/**
	 * Geçersiz alan: hata gösterilir, Temzilo alanlarının hiçbiri yazılmaz.
	 *
	 * @dataProvider invalid
	 * @param mixed  $field Gönderilen değer.
	 * @param string $error Beklenen hata.
	 */
	public function test_invalid_field_writes_nothing( mixed $field, string $error ): void {
		$own = self::json( array( 1 => array( '14:00-18:00' ) ) );
		$this->save( array( self::FIELD => $own ) );
		$before          = get_post_meta( $this->product );
		$this->announced = 0;

		$this->save(
			array(
				self::FIELD          => $field,
				'_mhmappt_duration'  => '60',
				'_mhmappt_location'  => 'Yeni yer',
				'_mhmappt_policy'    => 'Yeni politika',
				'_mhmappt_capacity'  => '4',
				'_mhmappt_max_slots' => '2',
			)
		);
		$this->assertSame( array( $error ), \WC_Admin_Meta_Boxes::$meta_box_errors );
		wp_cache_flush();
		$this->assertSame( $before, get_post_meta( $this->product ) );
		$this->assertSame( 0, $this->announced );
		$this->assertSame( '', self::notice() );
	}

	/**
	 * Geçersiz alanlar.
	 *
	 * @return array<string,array{0:mixed,1:string}>
	 */
	public static function invalid(): array {
		$unreadable = 'Working hours: The hours could not be read. The Temzilo settings were not saved.';
		return array(
			'hepsi kapalı'   => array( '[[],[],[],[],[],[],[]]', 'Working hours: At least one day must be open. The Temzilo settings were not saved.' ),
			'dizi'           => array( array( '[]' ), $unreadable ),
			'bozuk json'     => array( '{oops', $unreadable ),
			'json metin'     => array( '"09:00"', $unreadable ),
			'null'           => array( 'null', $unreadable ),
			'boş liste'      => array( '[]', $unreadable ),
			'altı gün'       => array( '[[{"from":"09:00","to":"10:00"}],[],[],[],[],[]]', $unreadable ),
			'adlı günler'    => array( '{"mon":[{"from":"09:00","to":"10:00"}]}', $unreadable ),
			'ters aralık'    => array( self::json( array( 1 => array( '14:00-12:00' ) ) ), 'Tuesday: A range must start before it ends. The Temzilo settings were not saved.' ),
			'çakışan aralık' => array( self::json( array( 6 => array( '10:00-12:00', '11:00-13:00' ) ) ), 'Sunday: Ranges on the same day must not overlap. The Temzilo settings were not saved.' ),
			'çeyrek değil'   => array( self::json( array( 0 => array( '10:05-12:00' ) ) ), 'Monday: Times must be HH:MM on a 15-minute step. The Temzilo settings were not saved.' ),
		);
	}

	/** Başka alandaki hata da saatleri yazdırmaz. */
	public function test_error_in_another_field_keeps_the_old_hours(): void {
		$own = self::json( array( 1 => array( '14:00-18:00' ) ) );
		$this->save( array( self::FIELD => $own ) );
		$this->save(
			array(
				self::FIELD         => self::json( array( 2 => array( '10:00-11:00' ) ) ),
				'_mhmappt_duration' => '7',
			)
		);
		$this->assertCount( 1, \WC_Admin_Meta_Boxes::$meta_box_errors );
		$this->assertSame( $own, $this->stored() );
	}

	/** Yetki ya da nonce yoksa saatler de yazılmaz. */
	public function test_nonce_and_capability(): void {
		$field = array( self::FIELD => self::json( array( 1 => array( '14:00-18:00' ) ) ) );
		$this->save( $field + array( 'woocommerce_meta_nonce' => 'bozuk' ) );
		$this->assertSame( '', $this->stored() );
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'subscriber' ) ) );
		$this->save( $field );
		$this->assertSame( '', $this->stored() );
	}

	// ------------------------------------------------------------------------------------------------ başka kayıt yolları

	/**
	 * Temzilo alanları olmayan kayıtlar.
	 *
	 * @return array<string,array{0:string}>
	 */
	public static function other_ways(): array {
		$ways = array( 'quick_edit', 'bulk_edit', 'rest', 'crud' );
		return array_combine( $ways, array_map( static fn( string $w ): array => array( $w ), $ways ) );
	}

	/**
	 * Hızlı düzenleme, toplu düzenleme, WooCommerce REST API ve `$product->save()` saatlere dokunmaz.
	 *
	 * @dataProvider other_ways
	 * @param string $way Yol.
	 */
	public function test_other_ways_of_saving_keep_the_hours( string $way ): void {
		$own = self::json( array( 1 => array( '14:00-18:00' ) ) );
		$this->save( array( self::FIELD => $own ) );

		if ( 'rest' === $way ) {
			$req = new \WP_REST_Request( 'PUT', '/wc/v3/products/' . $this->product );
			$req->set_header( 'Content-Type', 'application/json' );
			$req->set_body( (string) wp_json_encode( array( 'regular_price' => '55' ) ) );
			$res = rest_do_request( $req );
			$this->assertSame( 200, $res->get_status(), (string) wp_json_encode( $res->get_data() ) );
		} elseif ( 'crud' === $way ) {
			$p = wc_get_product( $this->product );
			$p->set_regular_price( '55' );
			$p->save();
		} else {
			require_once WC_ABSPATH . 'includes/admin/class-wc-admin-post-types.php';
			$_REQUEST = array( 'woocommerce_quick_edit_nonce' => wp_create_nonce( 'woocommerce_quick_edit_nonce' ) ) + (
				'quick_edit' === $way
					? array(
						'woocommerce_quick_edit' => '1',
						'_regular_price'         => '55',
					)
					: array(
						'woocommerce_bulk_edit' => '1',
						'change_regular_price'  => '1',
						'_regular_price'        => '55',
						'change_stock'          => '',
					)
			);
			// Kancalar gerçek ekrandaki gibi: WordPress yazıyı kaydeder, WooCommerce kendi alanlarını `save_post`'ta işler.
			if ( ! has_action( 'woocommerce_product_bulk_and_quick_edit' ) ) {
				new \WC_Admin_Post_Types(); // Dosya önceki testte yüklendi; kancaları test sonunda kalktı.
			}
			wp_update_post(
				array(
					'ID'         => $this->product,
					'post_title' => 'Yeni ad',
				)
			);
			$this->assertSame( 'Yeni ad', get_the_title( $this->product ) );
		}
		wp_cache_flush();
		$this->assertSame( '55', wc_get_product( $this->product )->get_regular_price(), 'kayıt gerçekten yapıldı' );
		$this->assertSame( $own, $this->stored() );
		$this->assertSame( DefaultsSeed::week( array( 1 => array( '14:00-18:00' ) ) ), OwnHours::of( $this->product ) );
	}

	public function test_duplicate_copies_the_hours(): void {
		$own = self::json( array( 1 => array( '14:00-18:00' ) ) );
		$this->save( array( self::FIELD => $own ) );
		require_once WC_ABSPATH . 'includes/admin/class-wc-admin-duplicate-product.php';
		$copy = ( new \WC_Admin_Duplicate_Product() )->product_duplicate( wc_get_product( $this->product ) );
		$this->assertNotSame( $this->product, $copy->get_id() );
		$this->assertSame( $own, get_post_meta( $copy->get_id(), OwnHours::META, true ) );
		$this->assertSame( DefaultsSeed::week( array( 1 => array( '14:00-18:00' ) ) ), OwnHours::of( $copy->get_id() ) );
	}

	// ------------------------------------------------------------------------------------------------ uyarı

	/** Yeni saatlerin dışında kalan randevular sayılır; yalnız bu hizmetinkiler. */
	public function test_notice_after_narrowing(): void {
		$other = DefaultsSeed::product( 1 );
		DefaultsSeed::manual( $other, '2031-07-14T07:00:00Z' ); // Başka hizmet, 09:00.
		DefaultsSeed::manual( $other, '2031-07-14T09:00:00Z' );
		foreach ( array( '2031-07-14T08:00:00Z', '2031-07-14T12:00:00Z', '2031-07-15T12:00:00Z', '2031-07-17T07:00:00Z' ) as $slot ) {
			DefaultsSeed::manual( $this->product, $slot ); // Yalnız ikincisi (Pazartesi öğleden sonra) yeni saatlere sığar.
		}
		$past = DefaultsSeed::manual( $this->product, '2031-07-14T13:00:00Z' );
		$GLOBALS['wpdb']->update( $GLOBALS['wpdb']->prefix . 'mhmappt_reservations', array( 'starts_at' => '2031-07-01 08:00:00' ), array( 'id' => $past ) ); // phpcs:ignore WordPress.DB -- geçmiş randevu.

		$this->save( array( self::FIELD => self::json( array( array( '14:00-18:00' ) ) ) ) );
		$transient = get_transient( HoursNotice::KEY_PREFIX . $this->admin );
		$this->assertSame(
			array(
				'product' => $this->product,
				'service' => 'Fixture Danışmanlık',
				'count'   => 3,
				'times'   => array( 'Monday, July 14, 2031 10:00', 'Tuesday, July 15, 2031 14:00', 'Thursday, July 17, 2031 09:00' ),
			),
			$transient
		);
		$this->assertStringNotContainsString( 'Müşteri', (string) wp_json_encode( $transient, JSON_UNESCAPED_UNICODE ), 'müşteri adı saklanmaz' );

		$html = self::notice();
		$this->assertStringContainsString( 'notice-warning', $html );
		$this->assertStringContainsString( '3 bookings for Fixture Danışmanlık are outside the new hours. Bookings were not cancelled.', $html );
		foreach ( $transient['times'] as $time ) {
			$this->assertStringContainsString( $time, $html );
		}
		$this->assertStringContainsString( 'href="' . esc_url( Menu::listUrl() ) . '"', $html );
		$this->assertSame( '', self::notice(), 'bir kez' );
	}

	/** The product is saved before the warning is worked out: a callback that throws there must not break the save. */
	public function test_a_throwing_hours_callback_does_not_break_the_save(): void {
		DefaultsSeed::manual( $this->product, '2031-07-14T07:00:00Z' );
		$logger = self::capture_wc_log();
		$boom   = static function (): never {
			throw new \Error( 'callback broke' );
		};
		add_filter( 'mhmtemzilo_weekly_hours', $boom );
		try {
			$this->save( array( self::FIELD => self::json( array( array( '14:00-18:00' ) ) ) ) );
		} finally {
			remove_filter( 'mhmtemzilo_weekly_hours', $boom );
			self::release_wc_log();
		}
		$this->assertStringContainsString( '14:00', $this->stored() );
		$html = self::notice();
		$this->assertStringContainsString( 'The bookings of Fixture Danışmanlık could not be compared with the new hours.', $html, '"dışarıda yok" ile "bakılamadı" ayrılır' );
		$this->assertStringContainsString( 'href="' . esc_url( Menu::listUrl() ) . '"', $html );
		$this->assertStringNotContainsString( 'callback broke', $html );
		$this->assertSame( '', self::notice(), 'bir kez' );
		$this->assertCount( 1, $logger->lines );
		$this->assertSame( 'error', $logger->lines[0]['level'] );
		$this->assertSame( 'mhm-temzilo', $logger->lines[0]['context']['source'] );
		$this->assertStringContainsString( 'callback broke', $logger->lines[0]['message'] );
	}

	/** İlk üç saat, gerisi sayıyla; HTML içeren hizmet adı kaçışlı basılır. */
	public function test_notice_lists_three_times_and_escapes_the_service(): void {
		foreach ( array( '07:00', '08:00', '09:00', '11:00' ) as $time ) {
			DefaultsSeed::manual( $this->product, "2031-07-14T{$time}:00Z" );
		}
		$this->save( array( self::FIELD => self::json( array( 1 => array( '14:00-18:00' ) ) ) ) );
		$html = self::notice();
		$this->assertStringContainsString( '4 bookings', $html );
		$this->assertStringContainsString( 'July 14, 2031 11:00 …', $html );
		$this->assertStringNotContainsString( '13:00', $html );

		HoursNotice::flag( $this->product, '<b>Kesim</b>', 1, array( '<i>10:00</i>' ) );
		$html = self::notice();
		$this->assertStringContainsString( '1 booking for &lt;b&gt;Kesim&lt;/b&gt; is outside the new hours.', $html );
		$this->assertStringNotContainsString( '<i>', $html );
	}

	public function test_no_notice_when_all_fit_or_hours_did_not_change(): void {
		DefaultsSeed::manual( $this->product, '2031-07-14T12:00:00Z' );
		$fits = array( self::FIELD => self::json( array( array( '14:00-18:00' ) ) ) );
		$this->save( $fits );
		$this->assertSame( '', self::notice(), 'hepsi sığar' );

		// Kapalı gün randevuyu dışarıda bırakır; saatler aynı kaldığı için ürün kaydı bunu söylemez.
		DefaultsSeed::admin(
			'POST',
			'/exceptions',
			array(
				'date' => DefaultsSeed::MONDAY,
				'type' => 'closed',
			)
		);
		$this->save( $fits );
		$this->save( array() );
		$this->assertSame( '', self::notice(), 'saatler değişmedi' );

		$this->save( array( self::FIELD => '' ) );
		$this->assertStringContainsString( '1 booking', self::notice(), 'genele dönüş de değişikliktir' );
	}

	/** Gösterilmeden ikinci bir kayıt saatleri genişletirse eski uyarı kalmaz. */
	public function test_widening_drops_a_pending_notice(): void {
		DefaultsSeed::manual( $this->product, '2031-07-14T08:00:00Z' );
		$this->save( array( self::FIELD => self::json( array( array( '14:00-18:00' ) ) ) ) );
		$this->assertIsArray( get_transient( HoursNotice::KEY_PREFIX . $this->admin ) );
		$this->save( array( self::FIELD => self::json( array( array( '09:00-18:00' ) ) ) ) );
		$this->assertSame( '', self::notice() );
	}

	/** Uyarı kullanıcı başınadır: dışarıda randevusu kalmayan başka bir hizmetin kaydı bekleyen uyarıyı silmez. */
	public function test_saving_another_service_keeps_a_pending_notice(): void {
		DefaultsSeed::manual( $this->product, '2031-07-14T08:00:00Z' );
		$this->save( array( self::FIELD => self::json( array( array( '14:00-18:00' ) ) ) ) );
		$first         = $this->product;
		$this->product = DefaultsSeed::product( 1 );
		$this->save( array( self::FIELD => self::json( array( 1 => array( '14:00-18:00' ) ) ) ) );
		$this->assertNotNull( OwnHours::of( $this->product ), 'ikinci hizmetin saatleri gerçekten değişti' );
		$this->product = $first;
		$this->assertStringContainsString( '1 booking for Fixture Danışmanlık', self::notice() );
	}

	/** Uyarı yalnız ürün ekranında tüketilir. */
	public function test_notice_waits_for_the_product_screen(): void {
		HoursNotice::flag( $this->product, 'Kesim', 1, array( '10:00' ) );
		set_current_screen( 'edit-page' );
		$elsewhere = self::notice();
		set_current_screen( 'product' );
		$here = self::notice();
		set_current_screen( 'front' );
		$this->assertSame( '', $elsewhere );
		$this->assertStringContainsString( '1 booking for Kesim', $here );
	}

	// ------------------------------------------------------------------------------------------------ panel

	/** Düzenleyicinin düğümü ve verisi; "Customer changes"tan önce. */
	public function test_panel_carries_the_editor_data(): void {
		global $post;
		require_once WC_ABSPATH . 'includes/admin/wc-meta-box-functions.php';
		$post = get_post( $this->product ); // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- WC alan yardımcısı $post okur.
		$read = static function (): array {
			ob_start();
			ProductTab::render_panel();
			$html = (string) ob_get_clean();
			$doc  = new \DOMDocument();
			@$doc->loadHTML( '<?xml encoding="utf-8"?>' . $html ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- WC'nin HTML5 alanları.
			$root = $doc->getElementById( 'mhmtemzilo-hours-root' );
			return array( $html, $root->getAttribute( 'data-hours' ), $root->getAttribute( 'data-general' ), $root->getAttribute( 'data-schedule-url' ) );
		};

		[ $html, $hours, $general, $url ] = $read();
		$this->assertSame( '', $hours );
		$this->assertSame( WeeklySchedule::load(), json_decode( $general, true ) );
		$this->assertSame( admin_url( 'admin.php?page=' . Menu::SCHEDULE_SLUG ), $url );
		$this->assertLessThan( strpos( $html, 'Customer changes' ), strpos( $html, 'mhmtemzilo-hours-root' ) );
		$this->assertStringNotContainsString( self::FIELD, $html, 'gizli alanı düzenleyici yazar: JavaScript yoksa alan da yok' );

		$week = array( 1 => array( '14:00-18:00' ) );
		update_post_meta( $this->product, OwnHours::META, self::json( $week ) );
		$this->assertSame( DefaultsSeed::week( $week ), json_decode( $read()[1], true ) );
		foreach ( array( '{"bozuk', self::json( array( array( '10:10-12:00' ) ) ), array( 'dizi' ) ) as $raw ) {
			update_post_meta( $this->product, OwnHours::META, $raw );
			$this->assertSame( 'unreadable', $read()[1], 'okunamayan değer genel saatlerden ayırt edilir' );
		}
		update_post_meta( $this->product, OwnHours::META, '' );
		$this->assertSame( '', $read()[1], 'boş değer = genel' );
	}

	/** Okunamayan kayıtlı saatlerde düzenleyici, seçim yapılana kadar alanı göndermez: dokunulmamış kayıt metayı silmez. */
	public function test_untouched_save_keeps_unreadable_hours(): void {
		$this->save( array() ); // Ekranın yazdığı diğer alanlar bir kez yerleşsin.
		$raw = self::json( array( array( '10:10-12:00' ) ) );
		update_post_meta( $this->product, OwnHours::META, $raw );
		$this->assertNull( OwnHours::of( $this->product ), 'ön koşul: 15 dakikalık adımda değil' );
		$this->announced = 0;

		$this->save( array() );
		$this->assertSame( array(), \WC_Admin_Meta_Boxes::$meta_box_errors );
		$this->assertSame( $raw, $this->stored() );
		$this->assertSame( 0, $this->announced );

		$this->save( array( self::FIELD => '' ) );
		$this->assertSame( '', $this->stored(), 'genel saatleri seçmek siler' );
	}

	/** Başlık düğümün içindedir: düzenleyici kendi başlığını (grubun `legend`i) yerine koyar, JavaScript yoksa bu kalır. */
	public function test_heading_is_replaced_by_the_editor(): void {
		global $post;
		require_once WC_ABSPATH . 'includes/admin/wc-meta-box-functions.php';
		$post = get_post( $this->product ); // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- WC alan yardımcısı $post okur.
		ob_start();
		ProductTab::render_panel();
		$html = (string) ob_get_clean();
		$this->assertSame( 1, substr_count( $html, 'Working hours' ) );
		$this->assertMatchesRegularExpression( '#id="mhmtemzilo-hours-root"[^>]*><p class="mhmtemzilo-group-title"><strong>Working hours</strong></p></div>#', $html );
	}

	/** Betik ve stil yalnız ürün düzenleme ekranında; satır içi veri yok. */
	public function test_editor_enqueued_only_on_the_product_screen(): void {
		$scripts               = $GLOBALS['wp_scripts'] ?? null;
		$styles                = $GLOBALS['wp_styles'] ?? null;
		$GLOBALS['wp_scripts'] = new \WP_Scripts(); // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- test kendi küresel kaydını kurar ve geri koyar.
		$GLOBALS['wp_styles']  = new \WP_Styles(); // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- test kendi küresel kaydını kurar ve geri koyar.
		$handle                = 'mhmtemzilo-product-hours';
		try {
			set_current_screen( 'edit-page' );
			ProductTab::enqueue_hours_editor( 'edit.php' );
			ProductTab::enqueue_hours_editor( 'post.php' );
			$this->assertFalse( wp_script_is( $handle, 'enqueued' ), 'başka ekran' );
			$this->assertFalse( wp_style_is( $handle, 'enqueued' ), 'başka ekran' );

			set_current_screen( 'product' );
			ProductTab::enqueue_hours_editor( 'post-new.php' );
			$this->assertTrue( wp_script_is( $handle, 'enqueued' ) );
			$this->assertTrue( wp_style_is( $handle, 'enqueued' ) );
			$script = wp_scripts()->registered[ $handle ];
			$this->assertStringEndsWith( 'build/admin/product-hours.js', $script->src );
			$this->assertSame( 'mhm-temzilo', $script->textdomain );
			$this->assertContains( 'wp-element', $script->deps );
			$this->assertEmpty( wp_scripts()->get_data( $handle, 'before' ) );
			$this->assertStringEndsWith( 'build/admin/product-hours.css', wp_styles()->registered[ $handle ]->src );
			$this->assertSame( 'replace', wp_styles()->get_data( $handle, 'rtl' ) );
		} finally {
			set_current_screen( 'front' );
			$GLOBALS['wp_scripts'] = $scripts; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- test kendi küresel kaydını kurar ve geri koyar.
			$GLOBALS['wp_styles']  = $styles; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- test kendi küresel kaydını kurar ve geri koyar.
		}
	}
}
