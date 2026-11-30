<?php
/**
 * Eklenti silinirken çalışır. Zamanlanmış işler her zaman silinir. Veri YALNIZ `mhmappt_rules.deleteDataOnUninstall === true` ise silinir (varsayılan: kalır).
 *
 * Eklenti bu noktada yüklenmemiştir (autoload yok): ham seçenek dizisi okunur, tablo adları burada türetilir.
 *
 * @package MhmTemzilo
 */

defined( 'WP_UNINSTALL_PLUGIN' ) || exit;

( static function () {
	global $wpdb;

	// Temzilo'nun TÜM zamanlanmış işleri (`mhmappt` grubu: süpürücü, süre dolumu, hatırlatma, sipariş eşitleme, saklama)
	// her kaldırmada silinir: geri çağrısı kalmayan iş "no callbacks are registered" ile başarısız olur, yinelenenler
	// beş başarısızlıktan sonra durup Araçlar → Zamanlanmış eylemler'de iz bırakırdı (final review F7). Başka grup kalır.
	if ( function_exists( 'as_unschedule_all_actions' ) ) {
		as_unschedule_all_actions( '', array(), 'mhmappt' );
	}
	delete_option( 'mhmappt_sweep_checked' );
	delete_option( 'mhmappt_retention_checked' );

	$rules = get_option( 'mhmappt_rules' );
	if ( ! is_array( $rules ) || true !== ( $rules['deleteDataOnUninstall'] ?? false ) ) {
		return;
	}

	// Ürün metası `_mhmappt_*` (yalnız ürün ve varyasyonlarda; siparişlerdeki okunur kopya sipariş geçmişidir, kalır).
	$product_meta = $wpdb->get_results( "SELECT pm.post_id, pm.meta_key FROM {$wpdb->postmeta} pm INNER JOIN {$wpdb->posts} p ON p.ID = pm.post_id WHERE pm.meta_key LIKE '\\_mhmappt\\_%' AND p.post_type IN ('product', 'product_variation')" ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- kaldırma (yalnız "verileri sil" seçiliyse): değişkensiz sabit LIKE sorgusu, tek seferlik; önbellek anlamsız.
	foreach ( (array) $product_meta as $row ) {
		delete_post_meta( (int) $row->post_id, (string) $row->meta_key );
	}

	// WC e-posta ayarları (`woocommerce_mhmappt_*_settings`) ve Temzilo geçici kayıtları.
	$wc_names = $wpdb->get_col( "SELECT option_name FROM {$wpdb->options} WHERE option_name LIKE 'woocommerce\\_mhmappt\\_%'" ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- kaldırma (yalnız "verileri sil" seçiliyse): değişkensiz sabit LIKE sorgusu, tek seferlik; önbellek anlamsız.
	foreach ( (array) $wc_names as $name ) {
		delete_option( $name );
	}
	$transients = $wpdb->get_col( "SELECT option_name FROM {$wpdb->options} WHERE option_name LIKE '\\_transient\\_mhmappt\\_%'" ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- kaldırma (yalnız "verileri sil" seçiliyse): değişkensiz sabit LIKE sorgusu, tek seferlik; önbellek anlamsız.
	foreach ( (array) $transients as $name ) {
		delete_transient( substr( (string) $name, strlen( '_transient_' ) ) );
	}

	foreach ( array( 'reservations', 'occupancy', 'exceptions', 'events' ) as $short ) {
		$table = $wpdb->prefix . 'mhmappt_' . $short;
		$wpdb->query( $wpdb->prepare( 'DROP TABLE IF EXISTS %i', $table ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange -- kaldırma (yalnız kullanıcı "verileri sil" seçtiyse): kendi tablolarımızı siler; WordPress'te DDL API'si yok.
	}

	$names = $wpdb->get_col( "SELECT option_name FROM {$wpdb->options} WHERE option_name LIKE 'mhmappt\_%'" ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- kaldırma (yalnız "verileri sil" seçiliyse): değişkensiz sabit LIKE sorgusu, tek seferlik; önbellek anlamsız.
	foreach ( (array) $names as $name ) {
		delete_option( $name );
	}
} )();
