<?php
/**
 * Ürün düzenleme ekranındaki "Temzilo" sekmesi.
 *
 * @package MhmTemzilo
 */

namespace MhmTemzilo\Product;

use MhmTemzilo\Admin\Menu;
use MhmTemzilo\Admin\RestController;
use MhmTemzilo\Db\Schema;
use MhmTemzilo\Notify\Format;
use MhmTemzilo\Reservation\Capacity;
use MhmTemzilo\Reservation\ReservationRepository;
use MhmTemzilo\Schedule\OwnHours;
use MhmTemzilo\Schedule\Rules;
use MhmTemzilo\Schedule\WeeklySchedule;

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- Rules/BookableProduct alanları sözleşmeyle camelCase.

/**
 * Sekme + panel çizer; kaydı `woocommerce_process_product_meta` ile (WC kendi nonce/yetkisini denetledikten sonra) yapar.
 */
final class ProductTab {

	/**
	 * Kancaları bağlar.
	 */
	public static function register(): void {
		add_filter( 'woocommerce_product_data_tabs', array( self::class, 'add_tab' ) );
		add_action( 'woocommerce_product_data_panels', array( self::class, 'render_panel' ) );
		// WC kendi betiklerini `admin_enqueue_scripts` 10'da kaydeder; satır içi betik onların ardından (20) eklenir.
		add_action( 'admin_enqueue_scripts', array( self::class, 'enqueue_open_script' ), 20 );
		add_action( 'admin_enqueue_scripts', array( self::class, 'enqueue_questions_script' ), 20 );
		add_action( 'admin_enqueue_scripts', array( self::class, 'enqueue_hours_editor' ), 20 );
		// WC'nin kendi kaydı (10) "tek tek satılır" kutusunu formdan yazar; bizimki ondan SONRA koşar, görsellerden (20) önce.
		add_action( 'woocommerce_process_product_meta', array( self::class, 'save' ), 15 );
	}

	/**
	 * Sekmeyi listeye ekler.
	 *
	 * @param array<string,array<string,mixed>> $tabs Mevcut sekmeler.
	 * @return array<string,array<string,mixed>>
	 */
	public static function add_tab( array $tabs ): array {
		$tabs['mhmtemzilo'] = array(
			// WC `html-product-data-panel.php`te `esc_html( $tab['label'] )` ile basar; burada ikinci kez kaçışlanmaz.
			'label'    => __( 'Temzilo', 'mhm-temzilo' ),
			'target'   => 'mhmtemzilo_product_data',
			'class'    => array(),
			'priority' => 65,
		);
		return $tabs;
	}

	/**
	 * Paneli çizer.
	 */
	public static function render_panel(): void {
		$rules = Rules::load();
		echo '<div id="mhmtemzilo_product_data" class="panel woocommerce_options_panel hidden">';
		woocommerce_wp_checkbox(
			array(
				'id'    => '_mhmappt_enabled',
				'label' => __( 'Bookable product', 'mhm-temzilo' ),
			)
		);
		woocommerce_wp_text_input(
			array(
				'id'                => '_mhmappt_duration',
				'label'             => __( 'Slot length (minutes)', 'mhm-temzilo' ),
				'type'              => 'number',
				'custom_attributes' => array(
					'step' => Rules::STEP,
					'min'  => Rules::STEP,
				),
				'placeholder'       => (string) $rules->durationDefault,
				'desc_tip'          => true,
				'description'       => __( 'Must be a multiple of 15 minutes.', 'mhm-temzilo' ),
			)
		);
		woocommerce_wp_text_input(
			array(
				'id'                => '_mhmappt_min_slots',
				'label'             => __( 'Minimum slots', 'mhm-temzilo' ),
				'type'              => 'number',
				'custom_attributes' => array(
					'min' => 1,
					'max' => 10,
				),
			)
		);
		woocommerce_wp_text_input(
			array(
				'id'                => '_mhmappt_max_slots',
				'label'             => __( 'Maximum slots', 'mhm-temzilo' ),
				'description'       => __( 'How many times a customer can book in one order. For 2–3 hour sessions set 3 and use Per slot pricing.', 'mhm-temzilo' ),
				'desc_tip'          => false,
				'type'              => 'number',
				'custom_attributes' => array(
					'min' => 1,
					'max' => 10,
				),
			)
		);
		woocommerce_wp_text_input(
			array(
				'id'                => Capacity::META,
				'label'             => __( 'Capacity (seats per time)', 'mhm-temzilo' ),
				'type'              => 'number',
				'custom_attributes' => array(
					'step' => 1,
					'min'  => 1,
					'max'  => Capacity::MAX,
				),
				'placeholder'       => '1',
				'desc_tip'          => true,
				'description'       => __( 'How many customers can book the same time, from 1 to 50. Lowering it never cancels existing bookings. Raising the capacity applies to times that have no bookings yet.', 'mhm-temzilo' ),
			)
		);
		woocommerce_wp_select(
			array(
				'id'      => '_mhmappt_pricing',
				'label'   => __( 'Pricing', 'mhm-temzilo' ),
				'options' => array(
					'per_slot' => __( 'Per slot', 'mhm-temzilo' ),
					'fixed'    => __( 'Fixed (single slot)', 'mhm-temzilo' ),
				),
			)
		);
		woocommerce_wp_text_input(
			array(
				'id'    => '_mhmappt_location',
				'label' => __( 'Location', 'mhm-temzilo' ),
			)
		);
		woocommerce_wp_text_input(
			array(
				'id'          => '_mhmappt_lead_hours',
				'label'       => __( 'Earliest booking (hours ahead)', 'mhm-temzilo' ),
				'type'        => 'number',
				'placeholder' => (string) $rules->leadHours,
			)
		);
		woocommerce_wp_text_input(
			array(
				'id'                => '_mhmappt_horizon_days',
				'label'             => __( 'Latest booking (days ahead)', 'mhm-temzilo' ),
				'type'              => 'number',
				'custom_attributes' => array(
					'min' => 1,
					'max' => 62,
				),
				'placeholder'       => (string) $rules->horizonDays,
			)
		);
		woocommerce_wp_textarea_input(
			array(
				'id'          => '_mhmappt_policy',
				'label'       => __( 'Cancellation and change policy', 'mhm-temzilo' ),
				'placeholder' => __( 'Leave empty to use the general policy.', 'mhm-temzilo' ),
			)
		);
		self::render_hours();
		self::render_customer_changes( $rules );
		self::render_questions();
		echo '</div>';
	}

	/**
	 * "Working hours" (1.6.0): düzenleyicinin bağlama düğümü. Veri: `data-hours` hizmetin kendi haftası ('' = genel saatler,
	 * `unreadable` = kayıtlı değer okunamadı: düzenleyici, seçim yapılana kadar alanı göndermez ve değer silinmez),
	 * `data-general` genel hafta, `data-schedule-url` Çalışma saatleri ekranı. Gizli `_mhmappt_hours_json` alanını düzenleyici
	 * yazar: betik çalışmazsa alan gönderilmez ve kayıtlı saatler yerinde kalır. Başlık düğümün içindedir; düzenleyici yerine
	 * grubun kendi başlığını koyar.
	 */
	private static function render_hours(): void {
		global $post;
		$id    = $post instanceof \WP_Post ? $post->ID : 0;
		$own   = OwnHours::of( $id );
		$hours = null === $own ? '' : OwnHours::encode( $own );
		if ( OwnHours::isUnreadable( $id ) ) {
			$hours = 'unreadable';
		}
		echo '<div class="options_group">';
		echo '<div id="mhmtemzilo-hours-root" data-hours="' . esc_attr( $hours ) . '" data-general="' . esc_attr( OwnHours::encode( WeeklySchedule::load() ) ) . '" data-schedule-url="' . esc_url( Menu::scheduleUrl() ) . '">';
		echo '<p class="mhmtemzilo-group-title"><strong>' . esc_html__( 'Working hours', 'mhm-temzilo' ) . '</strong></p></div>';
		echo '</div>';
	}

	/**
	 * "Questions for the customer" (1.3.0): düzenleyici React bağlama düğümü; başlangıç verisi `data-` özniteliğinde (satır içi betik yok).
	 * Şema göçü bitmeden (`columnsReady()` false) cevaplar yazılamaz: düzenleyici yerine uyarı çıkar.
	 */
	private static function render_questions(): void {
		global $post;
		echo '<div class="options_group">';
		echo '<p class="mhmtemzilo-group-title"><strong>' . esc_html__( 'Questions for the customer', 'mhm-temzilo' ) . '</strong></p>';
		if ( ! Schema::columnsReady() ) {
			echo '<p class="form-field"><span class="description">' . esc_html__( 'Questions are available after the database update finishes. Open any WordPress admin screen to let it run.', 'mhm-temzilo' ) . '</span></p></div>';
			return;
		}
		$list = $post instanceof \WP_Post ? Questions::sanitize( get_post_meta( $post->ID, Questions::META, true ) ) : array();
		// JSON_HEX_AMP: `esc_attr` var olan `&quot;`u yeniden kodlamaz; tarayıcı onu çıplak tırnağa çevirir, JSON bozulur, düzenleyici boş açılırdı.
		echo '<div id="mhmtemzilo-questions-root" data-questions="' . esc_attr( (string) wp_json_encode( $list, JSON_UNESCAPED_UNICODE | JSON_HEX_AMP ) ) . '"></div>';
		echo '</div>';
	}

	/**
	 * Soru düzenleyicisinin betiği.
	 *
	 * @param string $hook Ekran kancası.
	 */
	public static function enqueue_questions_script( $hook ): void {
		if ( self::on_product_screen( (string) $hook ) && Schema::columnsReady() ) {
			self::enqueue_editor( 'product-questions' );
		}
	}

	/**
	 * Saat düzenleyicisinin betiği ve stili.
	 *
	 * @param string $hook Ekran kancası.
	 */
	public static function enqueue_hours_editor( $hook ): void {
		if ( self::on_product_screen( (string) $hook ) ) {
			$ver = self::enqueue_editor( 'product-hours' );
			wp_enqueue_style( 'mhmtemzilo-product-hours', MHMTEMZILO_URL . 'build/admin/product-hours.css', array(), $ver );
			wp_style_add_data( 'mhmtemzilo-product-hours', 'rtl', 'replace' );
		}
	}

	/**
	 * Ürün düzenleme ekranı mı.
	 *
	 * @param string $hook Ekran kancası.
	 */
	private static function on_product_screen( string $hook ): bool {
		$screen = in_array( $hook, array( 'post.php', 'post-new.php' ), true ) && function_exists( 'get_current_screen' ) ? get_current_screen() : null;
		return null !== $screen && 'product' === $screen->post_type;
	}

	/**
	 * Sekmedeki bir düzenleyici, kayıtlı dosya olarak (satır içi veri yok).
	 *
	 * @param string $bundle `build/admin/<bundle>.js` paket adı.
	 * @return string Paketin sürümü.
	 */
	private static function enqueue_editor( string $bundle ): string {
		$handle = 'mhmtemzilo-' . $bundle;
		$file   = 'build/admin/' . $bundle;
		$asset  = MHMTEMZILO_DIR . '/' . $file . '.asset.php';
		$meta   = is_readable( $asset ) ? require $asset : array();
		$deps   = is_array( $meta ) && isset( $meta['dependencies'] ) && is_array( $meta['dependencies'] ) ? $meta['dependencies'] : array();
		$deps   = array_values( array_unique( array_merge( $deps, array( 'wp-element', 'wp-i18n' ) ) ) );
		$ver    = is_array( $meta ) && isset( $meta['version'] ) ? (string) $meta['version'] : MHMTEMZILO_VERSION;
		wp_register_script( $handle, MHMTEMZILO_URL . $file . '.js', $deps, $ver, true );
		wp_set_script_translations( $handle, 'mhm-temzilo', MHMTEMZILO_DIR . '/languages' );
		wp_enqueue_script( $handle );
		return $ver;
	}

	/**
	 * "Customer changes" alanları (1.3.0): çevrimiçi değişiklik üç durumlu seçim + iki süre; boş = genel kural.
	 * Alan adları `save()` ile aynıdır; yer tutucu genel kuralın değerini gösterir.
	 *
	 * @param Rules $rules Genel kurallar.
	 */
	private static function render_customer_changes( Rules $rules ): void {
		echo '<div class="options_group">';
		echo '<p class="mhmtemzilo-group-title"><strong>' . esc_html__( 'Customer changes', 'mhm-temzilo' ) . '</strong></p>';
		woocommerce_wp_select(
			array(
				'id'      => '_mhmappt_self_service',
				'label'   => __( 'Online changes', 'mhm-temzilo' ),
				'options' => array(
					''    => $rules->selfServiceOn
						? __( 'Use the general setting (on)', 'mhm-temzilo' )
						: __( 'Use the general setting (off)', 'mhm-temzilo' ),
					'yes' => __( 'Allowed for this service', 'mhm-temzilo' ),
					'no'  => __( 'Not allowed for this service', 'mhm-temzilo' ),
				),
			)
		);
		woocommerce_wp_text_input(
			array(
				'id'                => '_mhmappt_cancel_cutoff_hours',
				'label'             => __( 'Cancel up to (hours)', 'mhm-temzilo' ),
				'type'              => 'number',
				'custom_attributes' => array(
					'min' => 0,
					'max' => 720,
				),
				'placeholder'       => sprintf(
					/* translators: %d: the general setting in hours. */
					__( '%d (general setting)', 'mhm-temzilo' ),
					$rules->cancelCutoffHours
				),
			)
		);
		woocommerce_wp_text_input(
			array(
				'id'                => '_mhmappt_reschedule_cutoff_hours',
				'label'             => __( 'Change time up to (hours)', 'mhm-temzilo' ),
				'type'              => 'number',
				'custom_attributes' => array(
					'min' => 0,
					'max' => 720,
				),
				'placeholder'       => sprintf(
					/* translators: %d: the general setting in hours. */
					__( '%d (general setting)', 'mhm-temzilo' ),
					$rules->rescheduleCutoffHours
				),
			)
		);
		echo '<p class="form-field"><span class="description">' . esc_html__( 'Leave empty to use the general setting.', 'mhm-temzilo' ) . '</span></p>';
		echo '</div>';
	}

	/**
	 * Ayarlar → "Temzilo sekmesini aç" bu panele #mhmtemzilo_product_data ile gelir; WC sekmeyi adresten açmaz.
	 * WC sekme tıklamalarını jQuery ready'de bağlar, bu yüzden `load` sonrası sekmeye tıklanıp kutuya kaydırılır.
	 * Yalnız ürün düzenleme ekranında, WC'nin ürün meta kutusu betiğine bağlı satır içi betik olarak eklenir.
	 *
	 * @param string $hook Ekran kancası (`admin_enqueue_scripts` argümanı).
	 */
	public static function enqueue_open_script( $hook ): void {
		if ( ! self::on_product_screen( (string) $hook ) ) {
			return;
		}
		wp_add_inline_script(
			'wc-admin-product-meta-boxes',
			"window.addEventListener('load',function(){if(window.location.hash!=='#mhmtemzilo_product_data'){return;}"
			. "var a=document.querySelector('.product_data_tabs a[href=\"#mhmtemzilo_product_data\"]');if(!a){return;}a.click();"
			. "var box=document.getElementById('woocommerce-product-data');if(box){box.scrollIntoView({block:'start'});}});"
		);
	}

	/**
	 * Sekmedeki alanları doğrulayıp kaydeder. Hata varsa HİÇBİRİ yazılmaz (eski değerler korunur).
	 *
	 * Nonce, fail-closed: WC `WC_Admin_Meta_Boxes::save_meta_boxes` bu kancadan önce `woocommerce_meta_nonce`'u
	 * (`woocommerce_save_data`) denetler; kanca başka bir yoldan tetiklenebileceği için aynı nonce burada da doğrulanır.
	 * Geçersiz ya da eksikse hiçbir alan yazılmaz.
	 *
	 * @param int $post_id Ürün kimliği.
	 */
	public static function save( $post_id ): void {
		$post_id = (int) $post_id;
		if ( ! current_user_can( 'edit_product', $post_id ) ) {
			return;
		}
		$nonce = isset( $_POST['woocommerce_meta_nonce'] ) ? sanitize_text_field( wp_unslash( $_POST['woocommerce_meta_nonce'] ) ) : '';
		if ( ! wp_verify_nonce( $nonce, 'woocommerce_save_data' ) ) {
			return;
		}
		$product = wc_get_product( $post_id );
		if ( ! $product ) {
			return;
		}

		$before = self::snapshot( $product );

		$enabled = isset( $_POST['_mhmappt_enabled'] ) && 'yes' === sanitize_text_field( wp_unslash( $_POST['_mhmappt_enabled'] ) ) ? 'yes' : 'no';
		$raw     = static fn( string $k ): string => isset( $_POST[ $k ] ) ? trim( sanitize_text_field( wp_unslash( $_POST[ $k ] ) ) ) : '';
		$policy  = isset( $_POST['_mhmappt_policy'] ) ? sanitize_textarea_field( wp_unslash( $_POST['_mhmappt_policy'] ) ) : '';

		if ( 'no' === $enabled ) {
			$product->update_meta_data( '_mhmappt_enabled', 'no' );
			$product->save();
			self::maybe_announce( $before, $product );
			return;
		}

		$duration = $raw( '_mhmappt_duration' );
		$min      = $raw( '_mhmappt_min_slots' );
		$max      = $raw( '_mhmappt_max_slots' );
		$lead     = $raw( '_mhmappt_lead_hours' );
		$horizon  = $raw( '_mhmappt_horizon_days' );
		$cap      = $raw( Capacity::META );
		// Kendi kendine hizmet alanları panelde yoksa (veya form göndermediyse) meta dokunulmaz; var ama boşsa genel kurala döner.
		$self_raw = $raw( '_mhmappt_self_service' );
		$self_svc = in_array( $self_raw, array( 'yes', 'no' ), true ) ? $self_raw : '';
		$cancel_h = $raw( '_mhmappt_cancel_cutoff_hours' );
		$resch_h  = $raw( '_mhmappt_reschedule_cutoff_hours' );
		$extra    = array();
		if ( isset( $_POST['_mhmappt_self_service'] ) ) {
			$extra['self_service'] = $self_svc;
		}
		if ( isset( $_POST['_mhmappt_cancel_cutoff_hours'] ) ) {
			$extra['cancel_cutoff'] = $cancel_h;
		}
		if ( isset( $_POST['_mhmappt_reschedule_cutoff_hours'] ) ) {
			$extra['reschedule_cutoff'] = $resch_h;
		}
		$pricing = 'fixed' === $raw( '_mhmappt_pricing' ) ? 'fixed' : 'per_slot';

		$errors = array();
		if ( ! ctype_digit( $duration ) || (int) $duration < Rules::STEP || 0 !== (int) $duration % Rules::STEP || (int) $duration > Rules::DURATION_MAX ) {
			$errors[] = __( 'Temzilo: the slot length must be a multiple of 15 minutes (15 to 480).', 'mhm-temzilo' );
		}
		$min_i = ctype_digit( $min ) ? (int) $min : 0;
		$max_i = ctype_digit( $max ) ? (int) $max : 0;
		if ( $min_i < 1 || $max_i > 10 || $min_i > $max_i ) {
			$errors[] = __( 'Temzilo: the slot counts must be 1 ≤ minimum ≤ maximum ≤ 10.', 'mhm-temzilo' );
		}
		if ( '' !== $lead && ! ctype_digit( $lead ) ) {
			$errors[] = __( 'Temzilo: the earliest booking time cannot be negative.', 'mhm-temzilo' );
		}
		if ( '' !== $horizon && ( ! ctype_digit( $horizon ) || (int) $horizon < 1 || (int) $horizon > 62 ) ) {
			$errors[] = __( 'Temzilo: the latest booking day must be between 1 and 62 days ahead.', 'mhm-temzilo' );
		}

		if ( '' !== $cap && ( ! ctype_digit( $cap ) || (int) $cap < 1 || (int) $cap > Capacity::MAX ) ) {
			$errors[] = __( 'Temzilo: the capacity must be a whole number from 1 to 50.', 'mhm-temzilo' );
		}

		foreach ( array( $cancel_h, $resch_h ) as $hours ) {
			if ( '' !== $hours && ( ! ctype_digit( $hours ) || (int) $hours > 720 ) ) {
				$errors[] = __( 'Temzilo: the cancel and reschedule deadlines must be between 0 and 720 hours.', 'mhm-temzilo' );
				break;
			}
		}

		// Sorular: alan yoksa (JS kapalı) ya da şema göçü bitmediyse meta dokunulmaz. Ham JSON metni `sanitize_text_field`'dan GEÇMEZ; alan alan temizlenir.
		if ( isset( $_POST['_mhmappt_questions_json'] ) && Schema::columnsReady() ) {
			$decoded = Questions::toList( wp_unslash( $_POST['_mhmappt_questions_json'] ) ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- JSON; Questions::normalize() her alanı temizler.
			if ( null === $decoded ) {
				$errors[] = __( 'Temzilo: the questions could not be read. Nothing was saved.', 'mhm-temzilo' );
			} else {
				$valid = Questions::validateForSave( $decoded );
				if ( is_wp_error( $valid ) ) {
					$errors[] = $valid->get_error_message();
				} else {
					$extra['questions'] = Questions::sanitize( $decoded );
				}
			}
		}

		// Çalışma saatleri: alan yoksa meta dokunulmaz; boş = genel saatler. Ham JSON `sanitize_text_field`'dan GEÇMEZ; yalnız doğrulanmış saatler yazılır.
		if ( isset( $_POST['_mhmappt_hours_json'] ) ) {
			$hours = OwnHours::fromField( wp_unslash( $_POST['_mhmappt_hours_json'] ) ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- JSON; WeeklySchedule::validate() her saati yeniden kurar.
			if ( is_wp_error( $hours ) ) {
				$errors[] = self::hours_error( $hours );
			} else {
				$extra['hours'] = $hours;
			}
		}

		if ( $errors ) {
			if ( class_exists( 'WC_Admin_Meta_Boxes' ) ) {
				foreach ( $errors as $e ) {
					\WC_Admin_Meta_Boxes::add_error( $e );
				}
			}
			return;
		}

		// Sabit fiyat kutuyu işaretler ve form onu geri gönderir: birden çok saat satan hizmette işaret kalkmalı, yoksa
		// WooCommerce adedi 1'den büyük siparişi reddeder. En çok bir saatte mağazanın seçimine dokunulmaz.
		if ( 'per_slot' === $pricing && $max_i > 1 ) {
			$extra['sold_individually'] = false;
		}

		$capacity  = '' === $cap ? 1 : (int) $cap;
		$old_cap   = Capacity::forProduct( $post_id );
		$old_hours = OwnHours::of( $post_id );

		self::commit(
			$product,
			$extra + array(
				'duration' => (int) $duration,
				'min'      => $min_i,
				'max'      => $max_i,
				'pricing'  => $pricing,
				'location' => $raw( '_mhmappt_location' ),
				'lead'     => $lead,
				'horizon'  => $horizon,
				'policy'   => $policy,
				'capacity' => $capacity,
			)
		);
		if ( $capacity !== $old_cap ) {
			// Mevcut rezervasyonlara dokunulmaz; yalnız yöneticiyi uyarırız (ekran yenilenince bir kez gösterilir). Yükseltmede de
			// sorulur: gösterilmemiş uyarı, koltuklar yetince geçersizdir.
			CapacityNotice::flag( $post_id, ReservationRepository::slotsOverCapacity( $post_id, $capacity ) );
		}
		if ( OwnHours::of( $post_id ) !== $old_hours ) {
			self::flag_outside_hours( $post_id );
		}
	}

	/**
	 * Saatleri değişen hizmetin yeni saatler dışında kalan randevularını uyarıya yazar; randevulara dokunulmaz. Ürün bu
	 * noktada kaydedilmiştir: saat süzgecine bağlı bir kod hata atarsa uyarı "karşılaştırılamadı" der, hata günlüğe yazılır.
	 *
	 * @param int $post_id Ürün.
	 */
	private static function flag_outside_hours( int $post_id ): void {
		$count = 0;
		$times = array();
		try {
			foreach ( RestController::outside_hours( $post_id ) as $r ) {
				++$count;
				if ( $count <= HoursNotice::MAX_TIMES ) {
					$times[] = Format::when( $r );
				}
			}
		} catch ( \Throwable $e ) {
			if ( function_exists( 'wc_get_logger' ) ) {
				wc_get_logger()->error( sprintf( 'temzilo outside working hours, product #%d: %s: %s', $post_id, get_class( $e ), $e->getMessage() ), array( 'source' => 'mhm-temzilo' ) );
			}
			$count = null;
			$times = array();
		}
		HoursNotice::flag( $post_id, html_entity_decode( get_the_title( $post_id ), ENT_QUOTES, 'UTF-8' ), $count, $times );
	}

	/**
	 * Saat alanının hatası, varsa gününün adıyla.
	 *
	 * @param \WP_Error $error Hata; günün hatası `day` verisini (0 = Pazartesi) taşır.
	 */
	private static function hours_error( \WP_Error $error ): string {
		global $wp_locale;
		$data = $error->get_error_data();
		$name = is_array( $data ) && isset( $data['day'] )
			? $wp_locale->get_weekday( ( (int) $data['day'] + 1 ) % 7 ) // WordPress haftası Pazarla (0) başlar.
			: __( 'Working hours', 'mhm-temzilo' );
		/* translators: 1: day of the week, or "Working hours"; 2: what is wrong, a full sentence. */
		return sprintf( __( '%1$s: %2$s The Temzilo settings were not saved.', 'mhm-temzilo' ), $name, $error->get_error_message() );
	}

	/**
	 * Doğrulanmış değerleri yazar, kaydeder ve gerekirse önbellek olayını tetikler (sekme ve kurulum sihirbazı ortak yolu).
	 *
	 * @param \WC_Product         $product Ürün.
	 * @param array<string,mixed> $v       Bkz. writeMeta().
	 */
	public static function commit( \WC_Product $product, array $v ): void {
		$before = self::snapshot( $product );
		self::writeMeta( $product, $v );
		$product->save();
		self::maybe_announce( $before, $product );
	}

	/**
	 * Temzilo metalarını yazar (kaydetmez; değerler önceden doğrulanmış olmalı).
	 *
	 * `$v`: duration?:int (yoksa meta dokunulmaz), capacity?:int (yoksa meta dokunulmaz; 1–50'ye sıkıştırılır), min:int, max:int, pricing:'fixed'|'per_slot', location:string, lead:string, horizon:string,
	 * policy:string, questions?:list (yoksa meta dokunulmaz), hours?:array|null (yoksa meta dokunulmaz; null = genel saatler, meta silinir), self_service?:''|'yes'|'no', cancel_cutoff?:string, reschedule_cutoff?:string (üçü yoksa meta dokunulmaz), sold_individually?:bool (verilmezse yalnız `fixed` iken true yapılır).
	 *
	 * @param \WC_Product         $product Ürün.
	 * @param array<string,mixed> $v       Değerler.
	 */
	public static function writeMeta( \WC_Product $product, array $v ): void { // phpcs:ignore WordPress.NamingConventions.ValidFunctionName.MethodNameInvalid -- yöntem adları sözleşmeyle camelCase.
		$min_i   = (int) $v['min'];
		$max_i   = (int) $v['max'];
		$pricing = 'fixed' === $v['pricing'] ? 'fixed' : 'per_slot';
		if ( 'fixed' === $pricing ) {
			$min_i = 1;
			$max_i = 1;
		}
		if ( array_key_exists( 'sold_individually', $v ) ) {
			$product->set_sold_individually( (bool) $v['sold_individually'] );
		} elseif ( 'fixed' === $pricing ) {
			$product->set_sold_individually( true );
		}
		$lead    = (string) $v['lead'];
		$horizon = (string) $v['horizon'];

		$product->update_meta_data( '_mhmappt_enabled', 'yes' );
		// Süre anahtarı verilmezse mevcut meta olduğu gibi kalır (sihirbaz geçersiz süreyi varsayılanla ezmez).
		if ( isset( $v['duration'] ) ) {
			$product->update_meta_data( '_mhmappt_duration', (string) (int) $v['duration'] );
		}
		if ( isset( $v['capacity'] ) ) {
			$product->update_meta_data( Capacity::META, (string) max( 1, min( Capacity::MAX, (int) $v['capacity'] ) ) );
		}
		$product->update_meta_data( '_mhmappt_min_slots', (string) $min_i );
		$product->update_meta_data( '_mhmappt_max_slots', (string) $max_i );
		$product->update_meta_data( '_mhmappt_pricing', $pricing );
		$product->update_meta_data( '_mhmappt_location', sanitize_text_field( (string) $v['location'] ) );
		$product->update_meta_data( '_mhmappt_lead_hours', '' === $lead ? '' : (string) (int) $lead );
		$product->update_meta_data( '_mhmappt_horizon_days', '' === $horizon ? '' : (string) (int) $horizon );
		$product->update_meta_data( '_mhmappt_policy', (string) $v['policy'] );
		if ( array_key_exists( 'questions', $v ) ) {
			$product->update_meta_data( Questions::META, Questions::encode( (array) $v['questions'] ) );
		}
		if ( isset( $v['hours'] ) ) {
			$product->update_meta_data( OwnHours::META, OwnHours::encode( $v['hours'] ) );
		} elseif ( array_key_exists( 'hours', $v ) ) {
			$product->delete_meta_data( OwnHours::META );
		}
		// Kendi kendine hizmet geçersiz kılmaları: anahtar verilmezse (sihirbaz) mevcut meta korunur; boş = genel kural.
		if ( array_key_exists( 'self_service', $v ) ) {
			$ss = (string) $v['self_service'];
			$product->update_meta_data( '_mhmappt_self_service', in_array( $ss, array( 'yes', 'no' ), true ) ? $ss : '' );
		}
		foreach ( array(
			'cancel_cutoff'     => '_mhmappt_cancel_cutoff_hours',
			'reschedule_cutoff' => '_mhmappt_reschedule_cutoff_hours',
		) as $k => $meta ) {
			if ( array_key_exists( $k, $v ) ) {
				$h = (string) $v[ $k ];
				$product->update_meta_data( $meta, '' === $h ? '' : (string) max( 0, min( 720, (int) $h ) ) );
			}
		}
	}

	/**
	 * Temzilo'ya ait meta + tek satış durumunun anlık görüntüsü.
	 *
	 * @param \WC_Product $product Ürün.
	 * @return array<string,string>
	 */
	private static function snapshot( \WC_Product $product ): array {
		$out = array( 'sold_individually' => $product->get_sold_individually() ? '1' : '0' );
		foreach ( array( 'enabled', 'duration', 'capacity', 'min_slots', 'max_slots', 'pricing', 'location', 'lead_hours', 'horizon_days', 'policy', 'self_service', 'cancel_cutoff_hours', 'reschedule_cutoff_hours', 'questions', 'hours' ) as $k ) {
			$value     = $product->get_meta( '_mhmappt_' . $k );
			$out[ $k ] = is_array( $value ) ? (string) wp_json_encode( $value ) : (string) $value; // İçe aktarma meta'yı dizi yazabilir.
		}
		return $out;
	}

	/**
	 * Kayıt Temzilo verisini değiştirdiyse kullanılabilirlik önbelleği için olayı tetikler.
	 *
	 * @param array<string,string> $before Kayıt öncesi görüntü.
	 * @param \WC_Product          $product Kayıt sonrası ürün.
	 */
	private static function maybe_announce( array $before, \WC_Product $product ): void {
		if ( self::snapshot( $product ) !== $before ) {
			do_action( 'mhmtemzilo_schedule_changed' );
		}
	}
}
