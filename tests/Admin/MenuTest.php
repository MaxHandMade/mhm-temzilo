<?php
/**
 * Yönetim menüsü (spec §8): üst menü "Temzilo", yetki `manage_woocommerce`, WooCommerce'in hemen altı; alt sayfalar
 * `Menu::addSubpage()` ile (Task 15/17 bu sınıfı düzenlemeden ekler); React paketi sayfaya göre yüklenir.
 *
 * @package MhmTemzilo\Tests
 */

namespace MhmTemzilo\Tests\Admin;

use MhmTemzilo\Admin\Csv;
use MhmTemzilo\Admin\Menu;
use MhmTemzilo\Tests\Support\TemziloTestCase;

// phpcs:disable WordPress.WP.GlobalVariablesOverride.Prohibited, WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- menü genelleri test başına sıfırlanır ve geri yüklenir.
// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- çekirdek kancaları (admin_menu, menu_order) çekirdeğin yaptığı gibi tetiklenir.
// phpcs:disable WordPress.WP.Capabilities.Unknown -- WooCommerce yetkileri (manage_woocommerce …) WC kurulumunda tanımlıdır.

class MenuTest extends TemziloTestCase {

	/**
	 * Genel menü yedekleri.
	 *
	 * @var array<string,mixed>
	 */
	private array $globals_backup = array();

	public function set_up(): void {
		parent::set_up();
		require_once ABSPATH . 'wp-admin/includes/plugin.php';
		foreach ( array( 'menu', 'submenu', '_registered_pages', '_parent_pages', 'admin_page_hooks' ) as $g ) {
			$this->globals_backup[ $g ] = $GLOBALS[ $g ] ?? null;
			$GLOBALS[ $g ]              = array();
		}
		Menu::reset();
	}

	public function tear_down(): void {
		foreach ( $this->globals_backup as $g => $v ) {
			$GLOBALS[ $g ] = $v;
		}
		Menu::reset();
		unset( $_GET['page'], $_GET['view'] );
		$this->restore_error_handler();
		wp_set_current_user( 0 );
		parent::tear_down();
	}

	/**
	 * Menüdeki satırı bulur.
	 *
	 * @param string $slug Menü slug'ı.
	 */
	private function menu_entry( string $slug ): ?array {
		global $menu;
		foreach ( $menu as $position => $item ) {
			if ( $slug === $item[2] ) {
				return array( (string) $position, $item );
			}
		}
		return null;
	}

	public function test_menu_requires_manage_woocommerce(): void {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'shop_manager' ) ) );
		Menu::register();
		do_action( 'admin_menu', '' );

		$entry = $this->menu_entry( Menu::SLUG );
		$this->assertNotNull( $entry, 'üst menü kaydedildi' );
		$this->assertSame( 'manage_woocommerce', $entry[1][1], 'üst menü yetkisi' );
		$this->assertSame( 'Temzilo', $entry[1][0] );

		global $submenu;
		$this->assertSame( 'mhm-temzilo', $submenu['mhm-temzilo'][0][2], 'ilk alt sayfa = Randevular (aynı slug)' );
		$this->assertSame( 'Appointments', $submenu['mhm-temzilo'][0][0] );
		$this->assertSame( 'manage_woocommerce', $submenu['mhm-temzilo'][0][1] );
		$this->assertTrue( current_user_can( 'manage_woocommerce' ) );
		$this->assertNotFalse( has_action( 'toplevel_page_mhm-temzilo' ), 'yetkili kullanıcı için sayfa geri çağrısı' );
		ob_start();
		do_action( 'toplevel_page_mhm-temzilo' ); // phpcs:ignore WordPress.NamingConventions.ValidHookName.UseUnderscores -- çekirdeğin slug'dan ürettiği sayfa kancası.
		$this->assertSame( 1, substr_count( (string) ob_get_clean(), 'id="mhmtemzilo-admin-root"' ), 'sayfa bir kez basılır' );

		// Aboneye sayfa açılmaz: yetkisiz kullanıcı için çekirdek geri çağrıyı bağlamaz.
		$GLOBALS['menu']    = array();
		$GLOBALS['submenu'] = array();
		remove_all_actions( 'toplevel_page_mhm-temzilo' );
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'subscriber' ) ) );
		Menu::reset();
		Menu::register();
		do_action( 'admin_menu', '' );
		$this->assertFalse( current_user_can( 'manage_woocommerce' ) );
		$this->assertFalse( has_action( 'toplevel_page_mhm-temzilo' ), 'aboneye sayfa geri çağrısı yok' );
	}

	public function test_menu_sits_directly_after_woocommerce_without_reordering_the_global_menu(): void {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		// WooCommerce 11.2'nin kendi kayıtları (yerel yığında ölçüldü): Ürünler 26, WooCommerce 55.5, Ödemeler 56, Analiz 57, Pazarlama 58.
		add_menu_page( 'Posts', 'Posts', 'edit_posts', 'edit.php', '', '', 5 );
		add_menu_page( 'Products', 'Products', 'edit_products', 'edit.php?post_type=product', '', '', 26 );
		add_menu_page( 'WooCommerce', 'WooCommerce', 'edit_others_shop_orders', 'woocommerce', '', '', '55.5' );
		add_menu_page( 'Payments', 'Payments', 'manage_woocommerce', 'admin.php?page=wc-settings&tab=checkout', '', '', 56 );
		add_menu_page( 'Analytics', 'Analytics', 'view_woocommerce_reports', 'wc-admin&path=/analytics/overview', '', '', 57 );
		add_menu_page( 'Marketing', 'Marketing', 'manage_woocommerce', 'woocommerce-marketing', '', '', 58 );
		add_menu_page( 'Appearance', 'Appearance', 'switch_themes', 'themes.php', '', '', 60 );

		Menu::register();
		// Genel menü sırası değiştirilmez (WP.org: menüyü yeniden sıralamak eklentinin işi değil).
		$this->assertFalse( has_filter( 'custom_menu_order', '__return_true' ) );
		$this->assertFalse( has_filter( 'menu_order' ) );
		do_action( 'admin_menu', '' );

		global $menu;
		$entry = $this->menu_entry( Menu::SLUG );
		$this->assertSame( '55.51', $entry[0], 'konum çakışmasız (çekirdek çarpışma önleyicisi devreye girmedi)' );

		// WC_Admin_Menus::menu_order'ın davranışı: Ürünler WooCommerce'in hemen altına taşınır; Temzilo onun ardında kalır.
		$wc_order = static function ( array $order ): array {
			$out = array();
			foreach ( $order as $item ) {
				if ( 'woocommerce' === $item ) {
					$out[] = $item;
					$out[] = 'edit.php?post_type=product';
				} elseif ( 'edit.php?post_type=product' !== $item ) {
					$out[] = $item;
				}
			}
			return $out;
		};
		$sorted   = $menu;
		uksort( $sorted, 'strnatcasecmp' );
		$slugs = array_values( array_map( static fn( $i ) => $i[2], $sorted ) );
		foreach ( array( false, true ) as $wc_reorders ) {
			$list = $wc_reorders ? $wc_order( $slugs ) : $slugs;
			$at   = array_search( 'woocommerce', $list, true );
			$this->assertNotFalse( $at );
			$after = $wc_reorders ? array( 'edit.php?post_type=product', 'mhm-temzilo', 'admin.php?page=wc-settings&tab=checkout' ) : array( 'mhm-temzilo', 'admin.php?page=wc-settings&tab=checkout' );
			$this->assertSame( $after, array_slice( $list, $at + 1, count( $after ) ), 'WooCommerce bloğunun hemen altı: ' . implode( ', ', $list ) );
		}
	}

	public function test_add_subpage_registers_under_mhmtemzilo_and_enqueues_its_bundle(): void {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		Menu::register();
		Menu::addSubpage( 'mhmtemzilo-hours', 'Working hours', 'hours' );
		Menu::addSubpage( 'mhmtemzilo-settings', 'Settings', 'settings' );
		do_action( 'admin_menu', '' );
		Menu::hideHiddenPages(); // admin_head: gizli sayfalar menü çizilmeden kaldırılır.

		global $submenu;
		$slugs = array_values( array_map( static fn( $i ) => $i[2], $submenu['mhm-temzilo'] ) );
		$this->assertSame( array( 'mhm-temzilo', 'mhmtemzilo-hours', 'mhmtemzilo-settings' ), $slugs, 'çağrı sırasıyla' );
		$this->assertSame( 'Working hours', $submenu['mhm-temzilo'][1][0] );
		$this->assertSame( 'manage_woocommerce', $submenu['mhm-temzilo'][1][1] );

		// admin_menu'den sonra eklenen alt sayfa da hemen kaydedilir.
		Menu::addSubpage( 'mhmtemzilo-license', 'License', 'license' );
		$this->assertSame( 'mhmtemzilo-license', end( $submenu['mhm-temzilo'] )[2] );
		$this->assertSame( array( 'mhm-temzilo', 'mhmtemzilo-hours', 'mhmtemzilo-settings', 'mhmtemzilo-license' ), array_keys( Menu::pages() ) );

		// Sayfa → paket eşlemesi: her sayfanın tek paketi; istek parametresi paketi seçmez.
		$this->assertSame( 'hours', Menu::bundleFor( 'temzilo_page_mhmtemzilo-hours' ) );
		$this->assertSame( 'appointments', Menu::bundleFor( 'toplevel_page_mhm-temzilo' ) );
		$this->assertSame( 'detail', Menu::bundleFor( 'temzilo_page_' . Menu::DETAIL_SLUG ), 'ayrıntı kendi (gizli) sayfası' );
		$_GET['view'] = 'detail';
		$this->assertSame( 'appointments', Menu::bundleFor( 'toplevel_page_mhm-temzilo' ), '$_GET okunmaz' );
		$this->assertNull( Menu::bundleFor( 'edit.php' ), 'başka ekranda paket yok' );
	}

	public function test_core_pages_schedule_and_settings_follow_appointments(): void {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'shop_manager' ) ) );
		Menu::register();
		$this->assertSame( 5, has_action( 'init', array( Menu::class, 'registerCorePages' ) ), 'init/5: sonraki görevlerin (Lisans) varsayılan önceliği ardına düşer' );
		Menu::registerCorePages();
		Menu::addSubpage( 'mhmtemzilo-license', 'License', 'license' );
		do_action( 'admin_menu', '' );
		Menu::hideHiddenPages();

		global $submenu;
		$slugs = array_values( array_map( static fn( $i ) => $i[2], $submenu['mhm-temzilo'] ) );
		$this->assertSame( array( 'mhm-temzilo', Menu::SCHEDULE_SLUG, Menu::SETTINGS_SLUG, 'mhmtemzilo-license' ), $slugs, 'spec §8: Randevular · Çalışma saatleri · Ayarlar · Lisans' );
		$this->assertSame( 'Working hours', $submenu['mhm-temzilo'][1][0] );
		$this->assertSame( 'Settings', $submenu['mhm-temzilo'][2][0] );
		$this->assertSame( 'manage_woocommerce', $submenu['mhm-temzilo'][1][1] );
		$this->assertSame( 'manage_woocommerce', $submenu['mhm-temzilo'][2][1] );
		$this->assertSame( 'schedule', Menu::bundleFor( 'temzilo_page_' . Menu::SCHEDULE_SLUG ) );
		$this->assertSame( 'settings', Menu::bundleFor( 'temzilo_page_' . Menu::SETTINGS_SLUG ) );

		$data = Menu::pageData( 'settings' );
		$this->assertStringEndsWith( 'admin.php?page=wc-settings&tab=email', $data['emailSettingsUrl'] );
		$this->assertArrayNotHasKey( 'emailSettingsUrl', Menu::pageData( 'schedule' ) );
		$this->assertArrayNotHasKey( 'products', Menu::pageData( 'schedule' ) );
	}

	/**
	 * Belge sitesinin her dili kendi sayfasına, sayfası olmayan dil İngilizceye gider.
	 *
	 * @dataProvider docsLocales
	 * @param string $locale Yöneticinin dili.
	 * @param string $path   Beklenen dil klasörü.
	 */
	public function test_docs_base_follows_user_locale( string $locale, string $path ): void {
		wp_set_current_user(
			self::factory()->user->create(
				array(
					'role'   => 'administrator',
					'locale' => $locale,
				)
			)
		);
		$this->assertSame( 'https://maxhandmade.github.io/mhm-temzilo-docs/' . $path . 'docs/', Menu::pageData( 'settings' )['docsBase'] );
		$this->assertSame( Menu::docsBase(), Menu::pageData( 'schedule' )['docsBase'], 'every bundle carries it' );
	}

	/**
	 * Yönetici dili ve belge yolu.
	 *
	 * @return array<string,array{string,string}>
	 */
	public static function docsLocales(): array {
		return array(
			'en_US'        => array( 'en_US', '' ),
			'tr_TR'        => array( 'tr_TR', 'tr/' ),
			'de_DE_formal' => array( 'de_DE_formal', 'de/' ),
			'es_MX'        => array( 'es_MX', 'es/' ),
			'fr_CA'        => array( 'fr_CA', 'fr/' ),
			'it_IT'        => array( 'it_IT', 'it/' ),
			'nl_BE'        => array( 'nl_BE', 'nl/' ),
			'pl_PL'        => array( 'pl_PL', 'pl/' ),
			'pt_BR'        => array( 'pt_BR', 'pt-BR/' ),
			'pt_PT'        => array( 'pt_PT', '' ),
			'ja'           => array( 'ja', '' ),
		);
	}

	/** İçe aktarma sayfası: paketi, hizmetleri (varyasyonlar ayrı satır) ve kendi dışa aktarımımızı tanıtan metinler. */
	public function test_import_page_data(): void {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		Menu::register();
		do_action( 'admin_menu', '' );
		$this->assertSame( 'import', Menu::bundleFor( 'temzilo_page_' . Menu::IMPORT_SLUG ) );
		$this->assertStringEndsWith( 'admin.php?page=mhmtemzilo-import', Menu::pageData( 'appointments' )['importUrl'] );

		$simple = new \WC_Product_Simple();
		$simple->set_name( 'Boya & bakım' );
		$simple->update_meta_data( '_mhmappt_enabled', 'yes' );
		$simple->update_meta_data( '_mhmappt_duration', '45' );
		$simple->update_meta_data( '_mhmappt_capacity', '3' );
		$simple->save();
		$cut = new \WC_Product_Variable();
		$cut->set_name( 'Kesim' );
		$cut->update_meta_data( '_mhmappt_enabled', 'yes' );
		$cut->update_meta_data( '_mhmappt_duration', '30' );
		$cut->save();
		$long = new \WC_Product_Variation();
		$long->set_parent_id( $cut->get_id() );
		$long->save();
		$other = new \WC_Product_Simple();
		$other->set_name( 'Şampuan' );
		$other->save();
		$long = wc_get_product( $long->get_id() );

		$data = Menu::pageData( 'import' );
		$this->assertSame(
			array(
				array(
					'value'    => $simple->get_id() . '|0',
					'name'     => 'Boya & bakım',
					'minutes'  => 45,
					'capacity' => 3,
				),
				array(
					'value'    => $cut->get_id() . '|0',
					'name'     => 'Kesim',
					'minutes'  => 30,
					'capacity' => 1,
				),
				array(
					'value'    => $cut->get_id() . '|' . $long->get_id(),
					'name'     => $long->get_name(),
					'minutes'  => 30,
					'capacity' => 1,
				),
			),
			$data['services']
		);
		$this->assertSame( Csv::headers(), $data['exportHeaders'] );
		$this->assertSame( array( 'confirmed', 'cancelled', 'expired', 'no_show', 'completed' ), array_keys( $data['statusLabels'] ) );
		$this->assertSame( get_locale(), $data['siteLocale'] );
		$this->assertNull( $data['lastImport'] );
		$this->assertFalse( $data['replacesImport'] );
		$this->assertIsInt( $data['bufferMin'] );
		$this->assertArrayNotHasKey( 'services', Menu::pageData( 'appointments' ) );
	}

	/** Dışa aktarım site dilinde yazar; yöneticinin dili başka olsa da dosyamız tanınmalı. */
	public function test_import_page_knows_the_export_in_the_site_language(): void {
		wp_set_current_user(
			self::factory()->user->create(
				array(
					'role'   => 'administrator',
					'locale' => 'tr_TR',
				)
			)
		);
		set_current_screen( 'dashboard' );
		$name  = static fn(): string => determine_locale();
		add_filter( 'gettext_mhm-temzilo', $name );
		$data  = Menu::pageData( 'import' );
		$after = __( 'Date', 'mhm-temzilo' );
		remove_filter( 'gettext_mhm-temzilo', $name );
		unset( $GLOBALS['current_screen'] );
		$this->assertSame( array( 'en_US' ), array_values( array_unique( $data['exportHeaders'] ) ) );
		$this->assertSame( array( 'en_US' ), array_values( array_unique( $data['statusLabels'] ) ) );
		$this->assertSame( 'tr_TR', $after, 'sayfanın kalanı kullanıcının dilinde' );
	}

	public function test_enqueue_loads_kit_bundle_and_page_data(): void {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		Menu::register();
		do_action( 'admin_menu', '' );
		Menu::enqueue( 'toplevel_page_mhm-temzilo' ); // Çekirdeğin diğer admin_enqueue_scripts geri çağrıları ekran ister; doğrudan.

		$this->assertTrue( wp_script_is( 'mhmtemzilo-react-appointments', 'enqueued' ), 'React paketi' );
		$this->assertTrue( wp_style_is( 'mhmuicore-admin', 'enqueued' ), 'ui-core kit stili' );
		$script = wp_scripts()->registered['mhmtemzilo-react-appointments'];
		$this->assertStringEndsWith( 'build/admin/appointments.js', $script->src );
		$this->assertSame( 'mhm-temzilo', $script->textdomain, 'wp_set_script_translations metin alanı' );

		$inline = implode( "\n", (array) wp_scripts()->get_data( 'mhmtemzilo-react-appointments', 'before' ) );
		$this->assertStringContainsString( 'window.mhmTemziloAdmin', $inline );
		$this->assertStringContainsString( '"restRoot"', $inline );
		$this->assertStringContainsString( '"exportNonce"', $inline );
		$this->assertStringContainsString( 'page=mhm-temzilo', $inline );

		// Başka ekranda hiçbir şey yüklenmez.
		wp_dequeue_script( 'mhmtemzilo-react-appointments' );
		Menu::enqueue( 'edit.php' );
		$this->assertFalse( wp_script_is( 'mhmtemzilo-react-appointments', 'enqueued' ) );
	}

	public function test_detail_url_shape(): void {
		$this->assertStringEndsWith( 'admin.php?page=mhmtemzilo-appointment&id=42', Menu::detailUrl( 42 ) );
		$this->assertStringEndsWith( 'admin.php?page=mhmtemzilo-appointment&id=', Menu::pageData( 'appointments' )['detailUrl'] );
		$this->assertStringEndsWith( 'admin.php?page=mhm-temzilo', Menu::listUrl() );
	}

	public function test_render_prints_mount_node(): void {
		ob_start();
		Menu::render( 'mhm-temzilo' );
		$html = (string) ob_get_clean();
		$this->assertStringContainsString( 'id="mhmtemzilo-admin-root"', $html );
		$this->assertStringContainsString( 'mhmui-admin', $html );
		$this->assertStringContainsString( 'wp-header-end', $html );
	}

	/**
	 * Test içinde kurulan hata yakalayıcı.
	 *
	 * @var bool
	 */
	private bool $handler_set = false;

	private function restore_error_handler(): void {
		if ( $this->handler_set ) {
			restore_error_handler();
			$this->handler_set = false;
		}
	}

	/**
	 * 1.0.4 D1: gizli sihirbaz sayfası (boş üst slug) yüklenirken çekirdek `$title`'ı boş bırakıp
	 * `admin-header.php` içinde `strip_tags( null )` kullanımdan kalkma uyarısı üretiyordu. Gizli sayfalar artık Temzilo
	 * altına kaydedilir: başlığı çekirdek kendisi çözer (`$GLOBALS['title']` yazılmaz).
	 */
	public function test_setup_page_load_has_a_title_and_emits_no_deprecation(): void {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		Menu::register();
		do_action( 'admin_menu', '' );

		$expected = array(
			Menu::SETUP_SLUG  => __( 'Setup', 'mhm-temzilo' ),
			Menu::DETAIL_SLUG => __( 'Appointment', 'mhm-temzilo' ),
			Menu::IMPORT_SLUG => __( 'Import appointments', 'mhm-temzilo' ),
		);
		foreach ( $expected as $slug => $title ) {
			$saved = array();
			foreach ( array( 'pagenow', 'plugin_page', 'title', 'typenow', 'parent_file', 'hook_suffix' ) as $g ) {
				$saved[ $g ] = $GLOBALS[ $g ] ?? null;
			}
			$hook                   = get_plugin_page_hookname( $slug, Menu::SLUG );
			$GLOBALS['pagenow']     = 'admin.php';
			$GLOBALS['plugin_page'] = $slug;
			$GLOBALS['hook_suffix'] = $hook;
			$GLOBALS['title']       = null;
			$GLOBALS['typenow']     = '';
			$GLOBALS['parent_file'] = '';

			$errors = array();
			// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_set_error_handler -- uyarı yakalamak testin amacı.
			set_error_handler(
				static function ( int $no, string $str ) use ( &$errors ): bool {
					$errors[] = $no . ': ' . $str;
					return true;
				}
			);
			$this->handler_set = true;
			try {
				// admin.php sırası: load-{hook} → admin-header.php (`get_admin_page_title(); strip_tags( $title )`) → admin_head.
				do_action( 'load-' . $hook ); // phpcs:ignore WordPress.NamingConventions.ValidHookName.UseUnderscores -- çekirdeğin `load-{hook}` kancası.
				get_admin_page_title();
				$stripped = strip_tags( (string) $GLOBALS['title'] ); // phpcs:ignore WordPress.WP.AlternativeFunctions.strip_tags_strip_tags -- admin-header.php'nin yaptığı çağrının aynısı.
				$parent   = get_admin_page_parent();
			} finally {
				$this->restore_error_handler();
				foreach ( $saved as $g => $v ) {
					$GLOBALS[ $g ] = $v;
				}
			}
			$this->assertSame( array(), $errors, "$slug yüklenirken uyarı/kullanımdan kalkma yok" );
			$this->assertSame( $title, $stripped, "$slug başlığı çekirdekçe çözüldü" );
			$this->assertSame( Menu::SLUG, $parent, "$slug Temzilo menüsünde açılır" );
		}
	}

	public function test_setup_page_is_hidden_and_fullscreen(): void {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );

		// Menü kurulurken hiçbir bildirim/uyarı/kullanımdan kalkma çıkmamalı (PHP 8.3).
		$errors = array();
		// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_set_error_handler -- bildirim yakalamak testin amacı.
		set_error_handler(
			static function ( int $no, string $str ) use ( &$errors ): bool {
				$errors[] = $no . ': ' . $str;
				return true;
			}
		);
		$this->handler_set = true;
		Menu::register();
		Menu::registerCorePages();
		do_action( 'admin_menu', '' );
		// admin-header.php: başlık çözüldükten sonra, menü çizilmeden önce `admin_head`.
		$this->assertNotFalse( has_action( 'admin_head', array( Menu::class, 'hideHiddenPages' ) ) );
		Menu::hideHiddenPages();
		$this->restore_error_handler();
		$this->assertSame( array(), $errors, 'gizli sayfa kaydı bildirimsiz' );

		// Temzilo alt menüsünde ve üst menülerde görünmez.
		global $submenu, $menu;
		$slugs = array_map( static fn( $i ) => $i[2], $submenu[ Menu::SLUG ] );
		foreach ( array( Menu::SETUP_SLUG, Menu::DETAIL_SLUG, Menu::IMPORT_SLUG ) as $hidden ) {
			$this->assertNotContains( $hidden, $slugs );
			$this->assertNotContains( $hidden, array_map( static fn( $i ) => $i[2], $menu ) );
			foreach ( $submenu as $parent => $items ) {
				$this->assertNotContains( $hidden, array_map( static fn( $i ) => $i[2], $items ), "altmenü: $parent" );
			}
		}
		$this->assertSame( array( 'mhm-temzilo', Menu::SCHEDULE_SLUG, Menu::SETTINGS_SLUG ), array_values( array_intersect( $slugs, array( 'mhm-temzilo', Menu::SCHEDULE_SLUG, Menu::SETTINGS_SLUG ) ) ), 'görünür alt sayfalar kalır' );

		// Adresiyle açılır: ekran kancası paketi döner, sayfa yetkilidir.
		$hook = get_plugin_page_hookname( Menu::SETUP_SLUG, Menu::SLUG );
		$this->assertSame( 'setup', Menu::bundleFor( $hook ) );
		$this->assertTrue( user_can( get_current_user_id(), 'manage_woocommerce' ) );
		$this->assertNotFalse( has_action( $hook ), 'sayfa geri çağrısı bağlandı' );
		$this->assertNotFalse( has_action( get_plugin_page_hookname( Menu::DETAIL_SLUG, Menu::SLUG ) ), 'ayrıntı sayfası geri çağrısı bağlandı' );

		$data = Menu::pageData( 'setup' );
		foreach ( array( 'restRoot', 'listUrl', 'scheduleUrl', 'settingsUrl' ) as $key ) {
			$this->assertArrayHasKey( $key, $data );
		}
		$this->assertStringEndsWith( 'page=mhmtemzilo-schedule', $data['scheduleUrl'] );
		$this->assertArrayNotHasKey( 'scheduleUrl', Menu::pageData( 'settings' ) );
		$this->assertStringEndsWith( 'admin.php?page=mhmtemzilo-setup&step=3', Menu::setupUrl( 3 ) );
		$this->assertStringEndsWith( 'admin.php?page=mhmtemzilo-setup&step=0', Menu::setupUrl() );

		// Gövde sınıfı ve alt menü vurgusu çekirdeğin ekran kancasından ($_GET değil); başka ekrana dokunulmaz.
		$saved                  = $GLOBALS['hook_suffix'] ?? null;
		$GLOBALS['hook_suffix'] = 'toplevel_page_mhm-temzilo';
		$_GET['page']           = Menu::SETUP_SLUG;
		$this->assertStringNotContainsString( 'mhmtemzilo-setup-screen', (string) Menu::bodyClass( 'wp-admin ' ), '$_GET okunmaz' );
		$this->assertSame( 'x', Menu::submenuFile( 'x' ) );
		$GLOBALS['hook_suffix'] = $hook;
		$this->assertStringContainsString( 'mhmtemzilo-setup-screen', (string) Menu::bodyClass( 'wp-admin ' ) );
		$this->assertSame( Menu::SLUG, Menu::submenuFile( null ), 'gizli sayfada Randevular vurgulanır' );
		$GLOBALS['hook_suffix'] = 'edit.php';
		$this->assertSame( 'x', Menu::submenuFile( 'x' ) );
		$GLOBALS['hook_suffix'] = $saved;
	}

	public function test_appointments_page_data_has_setup_summary(): void {
		$data = Menu::pageData( 'appointments' );
		$this->assertArrayHasKey( 'setup', $data );
		foreach ( array( 'complete', 'dismissed', 'checks' ) as $key ) {
			$this->assertArrayHasKey( $key, $data['setup'] );
		}
		$this->assertArrayHasKey( 'hours', $data['setup']['checks'] );
		$this->assertArrayNotHasKey( 'license', $data['setup']['checks'] );
		$this->assertStringEndsWith( 'page=mhmtemzilo-setup&step=3', $data['setupLinks']['product'] );
		$this->assertArrayNotHasKey( 'setup', Menu::pageData( 'settings' ) );
	}

	/** Ayarlar "+ Yeni randevulu ürün" sihirbazı yeni ürün kipinde açar (mevcut ürün ön seçilmez). */
	public function test_settings_new_product_link_carries_new_flag(): void {
		$links = Menu::pageData( 'settings' )['setupLinks'];
		$this->assertStringEndsWith( 'page=mhmtemzilo-setup&step=3&new=1', $links['product'] );
		$this->assertStringEndsWith( 'page=mhmtemzilo-setup&step=0', $links['wizard'] );
	}
}
