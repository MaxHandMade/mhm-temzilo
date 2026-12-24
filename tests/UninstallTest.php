<?php
/**
 * Kaldırma (uninstall.php) testleri: veri yalnız `deleteDataOnUninstall === true` iken silinir.
 *
 * @package MhmTemzilo\Tests
 */

namespace MhmTemzilo\Tests;

use MhmTemzilo\Db\Schema;
use MhmTemzilo\Tests\Support\TemziloTestCase;

class UninstallTest extends TemziloTestCase {

	private function run_uninstall(): void {
		if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
			define( 'WP_UNINSTALL_PLUGIN', 'mhm-temzilo/mhm-temzilo.php' ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedConstantFound -- çekirdeğin kaldırma sabiti; uninstall.php bunu bekler.
		}
		include dirname( __DIR__ ) . '/uninstall.php';
	}

	private function table_exists( string $short ): bool {
		global $wpdb;
		$table = Schema::table( $short );
		return $table === $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $table ) ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- şema denetimi.
	}

	public function test_uninstall_keeps_data_by_default(): void {
		update_option( 'mhmappt_schedule', array( 'mon' => array() ) );
		$this->run_uninstall();
		foreach ( array( 'reservations', 'occupancy', 'exceptions', 'events' ) as $short ) {
			$this->assertTrue( $this->table_exists( $short ), "{$short} silindi" );
		}
		$this->assertNotFalse( get_option( 'mhmappt_schedule' ) );
	}

	public function test_uninstall_keeps_data_when_rule_false(): void {
		update_option( 'mhmappt_rules', array( 'deleteDataOnUninstall' => false ) );
		$this->run_uninstall();
		$this->assertTrue( $this->table_exists( 'reservations' ) );
		$this->assertNotFalse( get_option( 'mhmappt_rules' ) );
	}

	public function test_uninstall_drops_when_rule_true(): void {
		update_option( 'mhmappt_rules', array( 'deleteDataOnUninstall' => true ) );
		update_option( 'mhmappt_db_version', '1' );
		update_option( 'mhmappt_feed_secret', str_repeat( 'a', 32 ), false );
		// WP test kütüphanesi DROP TABLE'ı DROP TEMPORARY TABLE'a çevirir; gerçek tablo için süzgeçleri kaldır.
		remove_filter( 'query', array( $this, '_create_temporary_tables' ) );
		remove_filter( 'query', array( $this, '_drop_temporary_tables' ) );
		try {
			$this->run_uninstall();
			foreach ( array( 'reservations', 'occupancy', 'exceptions', 'events' ) as $short ) {
				$this->assertFalse( $this->table_exists( $short ), "{$short} duruyor" );
			}
			$this->assertFalse( get_option( 'mhmappt_rules' ) );
			$this->assertFalse( get_option( 'mhmappt_db_version' ) );
			$this->assertFalse( get_option( 'mhmappt_feed_secret' ), 'takvim adresi de gider' );
		} finally {
			// Sonraki testler için şemayı geri kur.
			Schema::install();
			add_filter( 'query', array( $this, '_create_temporary_tables' ) );
			add_filter( 'query', array( $this, '_drop_temporary_tables' ) );
		}
	}

	/**
	 * Kaldırma (veri silme AÇIK) yalnız yansız `mhmappt` adlarını siler: kod öneki `mhmtemzilo_*`, eski adlı seçenek/tablo,
	 * başka eklentinin kayıtları ve `_` joker karakteriyle yanlış eşleşen adlar kalır (LIKE kaçışı).
	 */
	public function test_uninstall_touches_only_neutral_names(): void {
		global $wpdb;
		$old = strrev( 'avitols' );
		update_option( 'mhmappt_rules', array( 'deleteDataOnUninstall' => true ) );
		update_option( 'mhmappt_schedule', array( 'x' => 1 ) );
		update_option( 'woocommerce_mhmappt_admin_new_settings', array( 'enabled' => 'no' ) );
		set_transient( 'mhmappt_avail_x', 1, 600 );
		$pid = self::factory()->post->create( array( 'post_type' => 'product' ) );
		update_post_meta( $pid, '_mhmappt_enabled', 'yes' );
		update_post_meta( $pid, '_mhmappt_hours', '[[],[{"from":"14:00","to":"18:00"}],[],[],[],[],[]]' );
		update_post_meta( $pid, '_price', '100' );
		// Kalacaklar.
		update_option( 'mhmtemzilo_keep', 1 );
		update_option( $old . '_rules', 'eski' );
		update_option( 'mhmXapptXkeep', 1 ); // `_` joker olsaydı eşleşirdi.
		update_option( 'woocommerce_mhmXapptXadmin_new_settings', 1 );
		set_transient( 'mhmXapptXavail', 1, 600 );
		update_post_meta( $pid, '_mhmXapptXenabled', 'yes' );
		update_post_meta( $pid, '_' . $old . '_enabled', 'yes' );
		$old_table = $wpdb->prefix . $old . '_reservations';

		remove_filter( 'query', array( $this, '_create_temporary_tables' ) );
		remove_filter( 'query', array( $this, '_drop_temporary_tables' ) );
		try {
			$wpdb->query( "CREATE TABLE IF NOT EXISTS {$old_table} (id INT NOT NULL PRIMARY KEY) ENGINE=InnoDB" ); // phpcs:ignore WordPress.DB -- test DDL.
			$this->run_uninstall();

			$this->assertFalse( get_option( 'mhmappt_rules' ) );
			$this->assertFalse( get_option( 'mhmappt_schedule' ) );
			$this->assertFalse( get_option( 'woocommerce_mhmappt_admin_new_settings' ) );
			$this->assertFalse( get_transient( 'mhmappt_avail_x' ) );
			$this->assertSame( '', get_post_meta( $pid, '_mhmappt_enabled', true ) );
			$this->assertFalse( metadata_exists( 'post', $pid, '_mhmappt_hours' ), 'hizmetin kendi saatleri de gider' );
			$this->assertFalse( $this->table_exists( 'reservations' ) );

			$this->assertSame( '100', get_post_meta( $pid, '_price', true ) );
			$this->assertSame( 1, (int) get_option( 'mhmtemzilo_keep' ) );
			$this->assertSame( 'eski', get_option( $old . '_rules' ) );
			$this->assertSame( 1, (int) get_option( 'mhmXapptXkeep' ) );
			$this->assertSame( 1, (int) get_option( 'woocommerce_mhmXapptXadmin_new_settings' ) );
			$this->assertSame( 1, (int) get_transient( 'mhmXapptXavail' ) );
			$this->assertSame( 'yes', get_post_meta( $pid, '_mhmXapptXenabled', true ) );
			$this->assertSame( 'yes', get_post_meta( $pid, '_' . $old . '_enabled', true ) );
			$this->assertSame( $old_table, $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $old_table ) ) ), 'eski adlı tablo kalır' ); // phpcs:ignore WordPress.DB -- şema denetimi.
		} finally {
			$wpdb->query( "DROP TABLE IF EXISTS {$old_table}" ); // phpcs:ignore WordPress.DB -- test DDL.
			Schema::install();
			add_filter( 'query', array( $this, '_create_temporary_tables' ) );
			add_filter( 'query', array( $this, '_drop_temporary_tables' ) );
			delete_transient( 'mhmXapptXavail' );
		}
	}

	/**
	 * `mhmappt_` önekli seçenekler ada bakılmadan süpürülür: veri silme KAPALIYKEN kalır, AÇIKKEN gider. (Önek süpürmesi,
	 * bilinen seçenek listesine bağlı değildir; ileride eklenen bir `mhmappt_*` seçeneği de ayrıca kayda geçmeden temizlenir.)
	 */
	public function test_prefixed_options_are_swept_only_when_the_flag_is_on(): void {
		update_option( 'mhmappt_unlisted_option', array( 'k' => 'x' ) );
		$this->run_uninstall();
		$this->assertSame( array( 'k' => 'x' ), get_option( 'mhmappt_unlisted_option' ), 'bayrak kapalı: dokunulmaz' );

		update_option( 'mhmappt_rules', array( 'deleteDataOnUninstall' => true ) );
		remove_filter( 'query', array( $this, '_create_temporary_tables' ) );
		remove_filter( 'query', array( $this, '_drop_temporary_tables' ) );
		try {
			$this->run_uninstall();
			$this->assertFalse( get_option( 'mhmappt_unlisted_option' ), 'bayrak açık: önek süpürmesiyle gider' );
		} finally {
			Schema::install();
			add_filter( 'query', array( $this, '_create_temporary_tables' ) );
			add_filter( 'query', array( $this, '_drop_temporary_tables' ) );
		}
	}

	/**
	 * `mhmapptpro_*` seçenek, `_mhmapptpro_*` meta ve `mhmapptpro` AS grubu kaldırmada kalır (`\_` kaçışı).
	 *
	 * KISIT: kaldırma `mhmappt\_%` ile siler. Gelecekte ayrı bir eklentinin saklama öneki `mhmappt_` ile BAŞLAMAMALIDIR
	 * (`mhmapptpro_` gibi `mhmappt` + harf kullanan önekler güvenlidir, çünkü `_` joker değil kaçışlıdır); aksi halde bu
	 * eklentinin kaldırılması onun verisini de siler. Bu test o sınırı sabitler.
	 */
	public function test_pro_prefixed_data_survives(): void {
		update_option( 'mhmappt_rules', array( 'deleteDataOnUninstall' => true ) );
		$pid = self::factory()->post->create( array( 'post_type' => 'product' ) );
		update_option( 'mhmapptpro_x', 1 );
		update_post_meta( $pid, '_mhmapptpro_capacity', 3 );
		as_schedule_single_action( time() + 600, 'mhmapptpro_test_job', array(), 'mhmapptpro' );

		remove_filter( 'query', array( $this, '_create_temporary_tables' ) );
		remove_filter( 'query', array( $this, '_drop_temporary_tables' ) );
		try {
			$this->run_uninstall();
			$this->assertSame( 1, (int) get_option( 'mhmapptpro_x' ) );
			$this->assertSame( '3', get_post_meta( $pid, '_mhmapptpro_capacity', true ) );
			$this->assertSame( 1, self::pending_in( 'mhmapptpro' ) );
		} finally {
			Schema::install();
			add_filter( 'query', array( $this, '_create_temporary_tables' ) );
			add_filter( 'query', array( $this, '_drop_temporary_tables' ) );
			as_unschedule_all_actions( '', array(), 'mhmapptpro' );
		}
	}

	/**
	 * Gruptaki bekleyen işler.
	 *
	 * @param string $group AS grubu.
	 */
	private static function pending_in( string $group ): int {
		return count(
			as_get_scheduled_actions(
				array(
					'group'    => $group,
					'status'   => \ActionScheduler_Store::STATUS_PENDING,
					'per_page' => -1,
				),
				'ids'
			)
		);
	}

	/**
	 * (Final review F7 / m-3, T10 M4) Kaldırma, veri silme bayrağından bağımsız olarak `mhmappt` grubundaki TÜM işleri
	 * kaldırır (süpürücü, süre dolumu, hatırlatma, sipariş eşitleme, saklama); başka grubun işine dokunmaz.
	 */
	public function test_uninstall_unschedules_every_mhmtemzilo_job(): void {
		as_schedule_recurring_action( time() + 300, 300, 'mhmappt_sweep', array(), 'mhmappt' );
		as_schedule_single_action(
			time() + 600,
			'mhmappt_hold_expire',
			array(
				'reservation_id'  => 1,
				'sequence'        => 0,
				'hold_expires_at' => '2026-11-17 07:00:00',
			),
			'mhmappt'
		);
		as_schedule_single_action(
			time() + 600,
			'mhmappt_reminder',
			array(
				'reservation_id' => 1,
				'sequence'       => 0,
			),
			'mhmappt'
		);
		as_schedule_single_action(
			time() + 60,
			'mhmappt_order_sync',
			array(
				'order_id' => 5,
				'attempt'  => 1,
			),
			'mhmappt'
		);
		as_schedule_recurring_action( time() + DAY_IN_SECONDS, DAY_IN_SECONDS, 'mhmappt_retention', array(), 'mhmappt' );
		as_schedule_single_action( time() + 60, 'mhmappt_reminders_sync', array( 'hours' => 24 ), 'mhmappt' );
		as_unschedule_all_actions( '', array(), 'mhmtemzilo-test-other' );
		as_schedule_single_action( time() + 600, 'mhmtemzilo_test_other_plugin', array(), 'mhmtemzilo-test-other' );
		$this->assertSame( 6, self::pending_in( 'mhmappt' ) );

		try {
			$this->run_uninstall();

			$this->assertSame( 0, self::pending_in( 'mhmappt' ) );
			$this->assertSame( 1, self::pending_in( 'mhmtemzilo-test-other' ), 'başka grubun işi kalır' );
			$this->assertTrue( $this->table_exists( 'reservations' ), 'veri yine kalır (bayrak kapalı)' );
		} finally {
			as_unschedule_all_actions( '', array(), 'mhmtemzilo-test-other' );
		}
	}

	/**
	 * (Final review F7) Veri silme bayrağı açıkken ürün metası `_mhmappt_*`, WC e-posta ayarları `woocommerce_mhmappt_*`
	 * ve Temzilo geçici kayıtları da silinir; başka meta/seçenek kalır.
	 */
	public function test_uninstall_with_flag_removes_product_meta_email_settings_and_transients(): void {
		update_option( 'mhmappt_rules', array( 'deleteDataOnUninstall' => true ) );
		$pid = self::factory()->post->create( array( 'post_type' => 'product' ) );
		update_post_meta( $pid, '_mhmappt_enabled', 'yes' );
		update_post_meta( $pid, '_mhmappt_duration', '30' );
		update_post_meta( $pid, '_price', '100' );
		update_option( 'woocommerce_mhmappt_customer_confirmed_settings', array( 'enabled' => 'no' ) );
		update_option( 'woocommerce_new_order_settings', array( 'enabled' => 'yes' ) );
		set_transient( 'mhmappt_avail_test', array( 1 ), 600 );
		set_transient( 'other_plugin_cache', 1, 600 );

		remove_filter( 'query', array( $this, '_create_temporary_tables' ) );
		remove_filter( 'query', array( $this, '_drop_temporary_tables' ) );
		try {
			$this->run_uninstall();
			$this->assertSame( '', get_post_meta( $pid, '_mhmappt_enabled', true ) );
			$this->assertSame( '', get_post_meta( $pid, '_mhmappt_duration', true ) );
			$this->assertSame( '100', get_post_meta( $pid, '_price', true ), 'başka meta kalır' );
			$this->assertFalse( get_option( 'woocommerce_mhmappt_customer_confirmed_settings' ) );
			$this->assertNotFalse( get_option( 'woocommerce_new_order_settings' ), 'WC kendi ayarı kalır' );
			$this->assertFalse( get_transient( 'mhmappt_avail_test' ) );
			$this->assertSame( 1, get_transient( 'other_plugin_cache' ) );
		} finally {
			Schema::install();
			add_filter( 'query', array( $this, '_create_temporary_tables' ) );
			add_filter( 'query', array( $this, '_drop_temporary_tables' ) );
			delete_option( 'woocommerce_new_order_settings' );
			delete_transient( 'other_plugin_cache' );
		}
	}
}
