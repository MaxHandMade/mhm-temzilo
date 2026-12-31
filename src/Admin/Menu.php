<?php
/**
 * Yönetim menüsü (spec §8): üst menü "Temzilo" → Randevular, sonraki görevlerin alt sayfaları (`addSubpage`); menüde
 * görünmeyen üç sayfa: randevu ayrıntısı (`page=mhmtemzilo-appointment&id=`), CSV içe aktarma ve kurulum sihirbazı. Her sayfa bir React paketi (`build/admin/<paket>.js`), ui-core kiti ve
 * yükleyicisiyle (`mhmuicore_enqueue_kit` + `mhmuicore_enqueue_react_page`).
 *
 * @package MhmTemzilo
 */

namespace MhmTemzilo\Admin;

use MhmTemzilo\Availability\RestController as AvailabilityRest;
use MhmTemzilo\Front\OrderDisplay;
use MhmTemzilo\Notify\Emails;
use MhmTemzilo\Product\BookableProduct;
use MhmTemzilo\Reservation\Capacity;
use MhmTemzilo\Schedule\Rules;
use MhmTemzilo\Setup\SetupRest;

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase, WordPress.NamingConventions.ValidFunctionName.MethodNameInvalid -- BookableProduct alanları ve yöntem adları sözleşmeyle camelCase (Menu::addSubpage, Task 15/17).

/**
 * Menü kaydı, sayfa iskeleti ve paket yükleme.
 */
final class Menu {

	/** Üst menü ve Randevular sayfasının slug'ı. */
	public const SLUG = 'mhm-temzilo';

	/** Tüm Temzilo yönetim sayfalarının yetkisi (REST ile aynı). */
	public const CAPABILITY = 'manage_woocommerce';

	/**
	 * Menü konumu: WooCommerce'in (55.5) hemen ardı, Ödemeler'in (56) önü; çekirdek konumları doğal sıralar
	 * ("55.51" < "56"). Genel menü sırası süzgeçle değiştirilmez (`menu_order` yok): WooCommerce Ürünler'i kendi
	 * altına taşıdığında Temzilo onun ardında kalır.
	 */
	public const POSITION = 55.51;

	/** React kök düğümünün kimliği. */
	public const ROOT_ID = 'mhmtemzilo-admin-root';

	/** Paket tanıtıcısı öneki (`mhmtemzilo-react-<paket>`). */
	public const HANDLE_PREFIX = 'mhmtemzilo-react-';

	/** Çalışma saatleri sayfası (kare 8): haftalık düzen, istisnalar, kurallar. */
	public const SCHEDULE_SLUG = 'mhmtemzilo-schedule';

	/** Ayarlar sayfası: politika metni, saklama süresi, kaldırınca silme, e-posta ayarları bağlantısı. */
	public const SETTINGS_SLUG = 'mhmtemzilo-settings';

	/** Kurulum sihirbazı (1.0.2): menüde görünmeyen tam ekran sayfa; etkinleştirmede bir kez buraya yönlenir. */
	public const SETUP_SLUG = 'mhmtemzilo-setup';

	/** Randevu ayrıntısı: menüde görünmeyen sayfa (`&id=` React tarafında okunur). */
	public const DETAIL_SLUG = 'mhmtemzilo-appointment';

	/** CSV'den randevu içe aktarma: menüde görünmeyen sayfa, Randevular'daki düğmeyle açılır. */
	public const IMPORT_SLUG = 'mhmtemzilo-import';

	/** Sihirbaz sayfasında gövdeye eklenen sınıf (yönetim menüsü ve altbilgi gizlenir, `setup.scss`). */
	public const SETUP_BODY_CLASS = 'mhmtemzilo-setup-screen';

	/** Belge sitesinin dil klasörleri (bölgeye bakılmaz); Brezilya Portekizcesi docsBase() içinde ayrıca ele alınır. */
	private const DOCS_LANGUAGES = array( 'de', 'es', 'fr', 'it', 'nl', 'pl', 'tr' );

	/** Menüde görünmeyen sayfalar: slug → paket. Temzilo altına kaydedilir (başlık ve yetki çekirdekçe çözülür), menü çizilmeden kaldırılır. */
	private const HIDDEN = array(
		self::DETAIL_SLUG => 'detail',
		self::IMPORT_SLUG => 'import',
		self::SETUP_SLUG  => 'setup',
	);

	/**
	 * Sayfalar, kayıt sırasıyla: slug → {title, bundle}. İlki ana sayfadır (Randevular).
	 *
	 * @var array<string,array{title:string,bundle:string,capability:string}>
	 */
	private static array $pages = array();

	/**
	 * Kaydedilmiş sayfaların ekran kancası → slug.
	 *
	 * @var array<string,string>
	 */
	private static array $hooks = array();

	/**
	 * Menü bu istekte kuruldu mu (sonradan gelen `addSubpage` hemen kaydedilir).
	 *
	 * @var bool
	 */
	private static bool $built = false;

	/**
	 * Kancalar. Randevular sayfası burada eklenir; başlığı `admin_menu` anında çevrilir (init öncesi çeviri yüklenmez).
	 */
	public static function register(): void {
		if ( ! isset( self::$pages[ self::SLUG ] ) ) {
			$main        = array(
				'title'      => '',
				'bundle'     => 'appointments',
				'capability' => self::CAPABILITY,
			);
			self::$pages = array( self::SLUG => $main ) + self::$pages;
		}
		// init/5: başlıklar çevrilebilir; sonraki görevlerin varsayılan öncelikli `addSubpage`'i ardına düşer.
		add_action( 'init', array( self::class, 'registerCorePages' ), 5 );
		add_action( 'admin_menu', array( self::class, 'build' ) );
		add_action( 'admin_head', array( self::class, 'hideHiddenPages' ) );
		add_filter( 'submenu_file', array( self::class, 'submenuFile' ) );
		add_filter( 'admin_body_class', array( self::class, 'bodyClass' ) );
		add_action( 'admin_enqueue_scripts', array( self::class, 'enqueue' ) );
	}

	/**
	 * Alt sayfa ekler (Task 15: Çalışma saatleri, Ayarlar). Çağrı sırası menü sırasıdır. Başlık
	 * çevrilmiş metindir; `init` ya da sonrasında çağrılmalı. Menü kurulduktan sonra çağrılırsa hemen kaydedilir.
	 *
	 * @param string $slug       Sayfa slug'ı (`admin.php?page=<slug>`).
	 * @param string $title      Sayfa ve menü başlığı.
	 * @param string $bundle     `build/admin/<bundle>.js` paket adı.
	 * @param string $capability Sayfa yetkisi (vars. `manage_woocommerce`).
	 */
	public static function addSubpage( string $slug, string $title, string $bundle, string $capability = self::CAPABILITY ): void {
		$slug   = sanitize_key( $slug );
		$bundle = sanitize_key( $bundle );
		if ( '' === $slug || '' === $bundle || self::SLUG === $slug || isset( self::HIDDEN[ $slug ] ) ) {
			return;
		}
		self::$pages[ $slug ] = array(
			'title'      => $title,
			'bundle'     => $bundle,
			'capability' => '' === $capability ? self::CAPABILITY : $capability,
		);
		if ( self::$built ) {
			self::addPage( $slug );
		}
	}

	/** Task 15 sayfaları: Çalışma saatleri, Ayarlar (spec §8 menü sırası). */
	public static function registerCorePages(): void {
		self::addSubpage( self::SCHEDULE_SLUG, __( 'Working hours', 'mhm-temzilo' ), 'schedule' );
		self::addSubpage( self::SETTINGS_SLUG, __( 'Settings', 'mhm-temzilo' ), 'settings' );
	}

	/**
	 * Kayıtlı sayfalar (slug → {title, bundle}), menü sırasıyla.
	 *
	 * @return array<string,array{title:string,bundle:string,capability:string}>
	 */
	public static function pages(): array {
		return self::$pages;
	}

	/** `admin_menu`: üst menü + alt sayfalar. */
	public static function build(): void {
		// Üst menü; ilk alt satırı (aynı slug) "Randevular" olur.
		$hook = add_menu_page(
			__( 'Temzilo', 'mhm-temzilo' ),
			__( 'Temzilo', 'mhm-temzilo' ),
			self::CAPABILITY,
			self::SLUG,
			static function (): void {
				self::render( self::SLUG );
			},
			'dashicons-calendar-alt',
			self::POSITION
		);

		self::$hooks[ $hook ] = self::SLUG;
		self::$built          = true;

		foreach ( array_keys( self::$pages ) as $slug ) {
			self::addPage( $slug );
		}
		self::addHiddenPages();
	}

	/**
	 * Menüde görünmeyen sayfalar (ayrıntı, sihirbaz): Temzilo altına kaydedilir, böylece çekirdek başlığı ve yetkiyi
	 * kendisi çözer; `admin_head`'de (başlık çözüldükten, menü çizilmeden önce) alt menüden kaldırılır.
	 */
	private static function addHiddenPages(): void {
		if ( ! function_exists( 'add_submenu_page' ) ) {
			return;
		}
		$titles = array(
			self::DETAIL_SLUG => __( 'Appointment', 'mhm-temzilo' ),
			self::IMPORT_SLUG => __( 'Import appointments', 'mhm-temzilo' ),
			self::SETUP_SLUG  => __( 'Setup', 'mhm-temzilo' ),
		);
		foreach ( $titles as $slug => $title ) {
			$hook = add_submenu_page(
				self::SLUG,
				$title,
				$title,
				self::CAPABILITY,
				$slug,
				static function () use ( $slug ): void {
					self::render( $slug );
				}
			);
			if ( is_string( $hook ) && '' !== $hook ) {
				self::$hooks[ $hook ] = $slug;
			}
		}
	}

	/** `admin_head`: gizli sayfaları alt menüden kaldırır (yalnız Temzilo'nun kendi alt menüsü). */
	public static function hideHiddenPages(): void {
		foreach ( array_keys( self::HIDDEN ) as $slug ) {
			remove_submenu_page( self::SLUG, $slug );
		}
	}

	/**
	 * `submenu_file`: gizli bir Temzilo sayfasındayken alt menüde "Randevular" vurgulanır. Başka ekranlara dokunmaz.
	 *
	 * @param mixed $submenu_file Vurgulanacak alt menü.
	 * @return mixed
	 */
	public static function submenuFile( $submenu_file ) {
		return isset( self::HIDDEN[ (string) self::currentSlug() ] ) ? self::SLUG : $submenu_file;
	}

	/**
	 * Bu yönetim isteğinin Temzilo sayfası (çekirdeğin ekran kancasından); Temzilo sayfası değilse null.
	 */
	private static function currentSlug(): ?string {
		$hook = isset( $GLOBALS['hook_suffix'] ) && is_string( $GLOBALS['hook_suffix'] ) ? $GLOBALS['hook_suffix'] : '';
		return self::$hooks[ $hook ] ?? null;
	}

	/**
	 * `admin_body_class`: yalnız sihirbaz sayfasında tam ekran sınıfı.
	 *
	 * @param mixed $classes Boşlukla ayrılmış sınıflar.
	 * @return mixed
	 */
	public static function bodyClass( $classes ) {
		if ( self::SETUP_SLUG === self::currentSlug() && is_string( $classes ) ) {
			return $classes . ' ' . self::SETUP_BODY_CLASS . ' ';
		}
		return $classes;
	}

	/**
	 * Tek alt sayfa kaydı. Ana sayfa (aynı slug) menüdeki ilk satırı "Temzilo" yerine "Randevular" yapar.
	 *
	 * @param string $slug Sayfa.
	 */
	private static function addPage( string $slug ): void {
		// `addSubpage` herkese açık API'dir; yönetim API'si yüklenmemiş bir istekte (REST, cron) çağrılırsa ölümcül hata olmasın.
		if ( ! function_exists( 'add_submenu_page' ) ) {
			return;
		}
		$title = self::SLUG === $slug ? __( 'Appointments', 'mhm-temzilo' ) : self::$pages[ $slug ]['title'];
		$hook  = add_submenu_page(
			self::SLUG,
			$title,
			$title,
			self::$pages[ $slug ]['capability'],
			$slug,
			// Ana sayfanın geri çağrısı add_menu_page'de; aynı slug'a ikincisi sayfayı iki kez basar (aynı kanca).
			self::SLUG === $slug ? '' : static function () use ( $slug ): void {
				self::render( $slug );
			}
		);
		if ( is_string( $hook ) && '' !== $hook ) {
			self::$hooks[ $hook ] = $slug;
		}
	}

	/**
	 * Ekran kancasının paketi; Temzilo sayfası değilse null. Her sayfanın tek paketi vardır (istek parametresi okunmaz).
	 *
	 * @param string $hook Ekran kancası (`admin_enqueue_scripts` argümanı).
	 */
	public static function bundleFor( string $hook ): ?string {
		$slug = self::$hooks[ $hook ] ?? null;
		if ( null !== $slug && isset( self::HIDDEN[ $slug ] ) ) {
			return self::HIDDEN[ $slug ];
		}
		if ( null === $slug || ! isset( self::$pages[ $slug ] ) ) {
			return null;
		}
		return self::$pages[ $slug ]['bundle'];
	}

	/**
	 * `admin_enqueue_scripts`: kit stili, React paketi (nonce ara katmanı + çeviriler yükleyicide) ve sayfa verisi.
	 *
	 * @param mixed $hook Ekran kancası.
	 */
	public static function enqueue( $hook ): void {
		$bundle = self::bundleFor( (string) $hook );
		if ( null === $bundle || ! function_exists( 'mhmuicore_enqueue_react_page' ) ) {
			return;
		}
		if ( function_exists( 'mhmuicore_enqueue_kit' ) ) {
			mhmuicore_enqueue_kit( 'admin', MHMTEMZILO_DIR . '/vendor/mhm/ui-core' );
		}
		mhmuicore_enqueue_react_page(
			array(
				'page'          => $bundle,
				'base_dir'      => trailingslashit( MHMTEMZILO_DIR ),
				'base_url'      => trailingslashit( MHMTEMZILO_URL ),
				'handle_prefix' => self::HANDLE_PREFIX,
				'version'       => MHMTEMZILO_VERSION,
				'text_domain'   => 'mhm-temzilo',
			)
		);
		// Sayfanın kendi stili (yükleyici yalnız betiği alır); sürüm üretilen asset.php'den.
		$css = 'build/admin/' . $bundle . '.css';
		if ( file_exists( trailingslashit( MHMTEMZILO_DIR ) . $css ) ) {
			$asset = trailingslashit( MHMTEMZILO_DIR ) . 'build/admin/' . $bundle . '.asset.php';
			$meta  = file_exists( $asset ) ? include $asset : array();
			wp_enqueue_style(
				self::HANDLE_PREFIX . $bundle,
				trailingslashit( MHMTEMZILO_URL ) . $css,
				array( 'wp-components' ),
				is_array( $meta ) && isset( $meta['version'] ) ? (string) $meta['version'] : MHMTEMZILO_VERSION
			);
		}
		wp_add_inline_script(
			self::HANDLE_PREFIX . $bundle,
			'window.mhmTemziloAdmin = ' . wp_json_encode( self::pageData( $bundle ) ) . ';',
			'before'
		);
	}

	/**
	 * Yardım bağlantılarının belge sitesi kökü: yöneticinin dilinde sayfa varsa o dilin, yoksa İngilizce kök.
	 *
	 * @return string Ends with `docs/`.
	 */
	public static function docsBase(): string {
		$locale   = (string) get_user_locale();
		$language = (string) strtok( $locale, '_' );
		$path     = '';
		if ( in_array( $language, self::DOCS_LANGUAGES, true ) ) {
			$path = $language . '/';
		} elseif ( 'pt_BR' === $locale ) {
			// Portekizce sayfalar yalnız Brezilya dilindedir.
			$path = 'pt-BR/';
		}
		return 'https://maxhandmade.github.io/mhm-temzilo-docs/' . $path . 'docs/';
	}

	/**
	 * Paketin başlangıç verisi. Sonraki görevler `mhmtemzilo_admin_page_data` süzgeciyle ekler.
	 *
	 * @param string $bundle Paket.
	 * @return array<string,mixed>
	 */
	public static function pageData( string $bundle ): array {
		$data = array(
			'restRoot'    => esc_url_raw( rest_url() ),
			'exportNonce' => wp_create_nonce( 'wp_rest' ),
			'listUrl'     => self::listUrl(),
			'detailUrl'   => admin_url( 'admin.php?page=' . self::DETAIL_SLUG . '&id=' ),
			'today'       => wp_date( 'Y-m-d' ),
			'tzLabel'     => AvailabilityRest::tz_label(),
			'timezone'    => wp_timezone_string(),
			'docsBase'    => self::docsBase(),
		);
		if ( 'appointments' === $bundle ) {
			$data['products']  = self::bookableProducts();
			$data['importUrl'] = admin_url( 'admin.php?page=' . self::IMPORT_SLUG );
			// Kurulum listesi (1.0.2): ilk boyamada hazır olsun diye istek atmadan sayfa verisine konur.
			$data['setup']      = SetupRest::setupSummary();
			$data['setupLinks'] = array(
				'wizard'   => self::setupUrl( 0 ),
				'product'  => self::setupUrl( 3 ),
				'schedule' => self::scheduleUrl(),
				'products' => admin_url( 'edit.php?post_type=product' ),
			);
		}
		if ( 'settings' === $bundle ) {
			// Randevu e-postaları WC_Email alt sınıfları (spec §7): açma/kapama ve metin WooCommerce e-posta ayarlarında.
			$data['emailSettingsUrl'] = admin_url( 'admin.php?page=wc-settings&tab=email' );
			// Müşteri bağlantı e-postası kapalıysa ayar kartı uyarı gösterir (1.3.0).
			$data['manageLinkEmailEnabled'] = Emails::isEnabled( 'Temzilo_Customer_Manage_Link' );
			// Randevulu ürünler kartı (1.0.2): özet SetupRest::summary ile aynı (ikinci bir özet yazılmaz).
			$data['bookable'] = array();
			foreach ( self::bookableProducts() as $row ) {
				$product = wc_get_product( $row['id'] );
				if ( $product ) {
					$data['bookable'][] = SetupRest::summary( $product );
				}
			}
			// `new=1`: sihirbaz mevcut randevulu ürünü ön seçmez, yeni ürün kipinde açılır.
			$data['setupLinks'] = array(
				'wizard'  => self::setupUrl( 0 ),
				'product' => self::setupUrl( 3 ) . '&new=1',
			);
		}
		if ( 'import' === $bundle ) {
			$data['services']   = self::importServices();
			$data['bufferMin']  = Rules::load()->bufferMin;
			$data['lastImport'] = ImportState::offer();

			$data['replacesImport'] = ImportState::replaces();
			// Dışa aktarım site dilinde yazar, bu sayfa kullanıcının dilinde açılır: kendi dosyamız site dilinden tanınır.
			$data['siteLocale'] = get_locale();
			$labels             = array();
			$switched           = switch_to_locale( $data['siteLocale'] );
			try {
				$data['exportHeaders'] = Csv::headers();
				foreach ( array( 'confirmed', 'cancelled', 'expired', 'no_show', 'completed' ) as $status ) {
					$labels[ $status ] = OrderDisplay::statusLabel( $status );
				}
			} finally {
				if ( $switched ) {
					restore_previous_locale();
				}
			}
			$data['statusLabels'] = $labels;
		}
		if ( 'setup' === $bundle ) {
			$data['scheduleUrl'] = self::scheduleUrl();
			$data['settingsUrl'] = admin_url( 'admin.php?page=' . self::SETTINGS_SLUG );
		}
		/**
		 * Yönetim sayfası başlangıç verisi (`window.mhmTemziloAdmin`).
		 *
		 * @param array  $data   Veri.
		 * @param string $bundle Paket adı.
		 */
		return (array) apply_filters( 'mhmtemzilo_admin_page_data', $data, $bundle );
	}

	/**
	 * Elle randevu için seçilebilir ürünler: `_mhmappt_enabled=yes`, çöpte değil (REST ile aynı kural).
	 *
	 * @return array<int,array{id:int,name:string}>
	 */
	public static function bookableProducts(): array {
		$ids = get_posts(
			array(
				'post_type'      => 'product',
				'post_status'    => array( 'publish', 'draft', 'pending', 'private', 'future' ),
				'posts_per_page' => 200, // phpcs:ignore WordPress.WP.PostsPerPage.posts_per_page_posts_per_page -- seçim listesi, sayfalanmaz.
				'fields'         => 'ids',
				'orderby'        => 'title',
				'order'          => 'ASC',
				'no_found_rows'  => true,
				'meta_query'     => array( // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query -- yönetici ekranı, en çok 200 ürün.
					array(
						'key'   => '_mhmappt_enabled',
						'value' => 'yes',
					),
				),
			)
		);
		$out = array();
		foreach ( $ids as $id ) {
			$out[] = array(
				'id'   => (int) $id,
				'name' => html_entity_decode( get_the_title( (int) $id ), ENT_QUOTES, 'UTF-8' ),
			);
		}
		return $out;
	}

	/**
	 * İçe aktarmada seçilebilir hizmetler: randevulu ürünler ve varyasyonları. `value` = "ürün|varyasyon" (varyasyonsuz 0);
	 * ad, dışa aktarımın yazdığı addır.
	 *
	 * @return list<array{value:string,name:string,minutes:int,capacity:int}>
	 */
	public static function importServices(): array {
		$out = array();
		foreach ( self::bookableProducts() as $row ) {
			$parent = wc_get_product( $row['id'] );
			if ( ! $parent instanceof \WC_Product ) {
				continue;
			}
			$capacity = Capacity::forProduct( $row['id'] );
			$children = $parent->is_type( 'variable' ) ? array_map( 'wc_get_product', $parent->get_children() ) : array();
			foreach ( array_merge( array( $parent ), $children ) as $product ) {
				$b = $product instanceof \WC_Product ? BookableProduct::from( $product ) : null;
				if ( null === $b ) {
					continue;
				}
				$out[] = array(
					'value'    => $b->productId . '|' . $b->variationId,
					'name'     => html_entity_decode( wp_strip_all_tags( $product->get_name() ), ENT_QUOTES, 'UTF-8' ),
					'minutes'  => $b->durationMin,
					'capacity' => $capacity,
				);
			}
		}
		return $out;
	}

	/** Çalışma saatleri sayfasının adresi. */
	public static function scheduleUrl(): string {
		return admin_url( 'admin.php?page=' . self::SCHEDULE_SLUG );
	}

	/** Randevular listesi adresi. */
	public static function listUrl(): string {
		return admin_url( 'admin.php?page=' . self::SLUG );
	}

	/**
	 * Kurulum sihirbazı adresi.
	 *
	 * @param int $step Adım (0 = karşılama, 1–5 adımlar).
	 */
	public static function setupUrl( int $step = 0 ): string {
		return admin_url( 'admin.php?page=' . self::SETUP_SLUG . '&step=' . max( 0, $step ) );
	}

	/**
	 * Randevu ayrıntısı adresi.
	 *
	 * @param int $id Rezervasyon.
	 */
	public static function detailUrl( int $id ): string {
		return admin_url( 'admin.php?page=' . self::DETAIL_SLUG . '&id=' . $id );
	}

	/**
	 * Sayfa iskeleti: kit kapsamı (`.mhmui-admin`), bildirim çapası, React kök düğümü. Başlığı React çizer (h1).
	 *
	 * @param string $slug Sayfa.
	 */
	public static function render( string $slug ): void {
		?>
		<div class="wrap mhmui-admin mhmui-admin-page mhmtemzilo-admin">
			<hr class="wp-header-end">
			<div id="<?php echo esc_attr( self::ROOT_ID ); ?>" data-page="<?php echo esc_attr( $slug ); ?>">
				<p><?php esc_html_e( 'Loading…', 'mhm-temzilo' ); ?></p>
			</div>
			<noscript><p><?php esc_html_e( 'This screen needs JavaScript.', 'mhm-temzilo' ); ?></p></noscript>
		</div>
		<?php
	}

	/** Test yardımcısı: kayıtları sıfırlar. */
	public static function reset(): void {
		self::$pages = array();
		self::$hooks = array();
		self::$built = false;
	}
}
