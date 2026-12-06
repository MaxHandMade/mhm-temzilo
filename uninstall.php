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

	// Sipariş cevap metası (`_mhmappt_answers`): kişisel veri. WooCommerce yüklüyse CRUD partileriyle (doğrudan DELETE sipariş
	// önbelleğini ve HPOS↔postmeta eşitlemesini tutarsız bırakır); etkin değilse SQL yedeği + tam önbellek temizliği.
	// `_mhmappt_label` gibi diğer sipariş metaları sipariş geçmişidir, kalır. (Test dikişi: `$GLOBALS['mhmappt_uninstall_sql_only']`.).
	$answers_key = '_mhmappt_answers';
	if ( function_exists( 'wc_get_orders' ) && empty( $GLOBALS['mhmappt_uninstall_sql_only'] ) ) {
		$statuses = array_merge( array_keys( wc_get_order_statuses() ), array( 'trash', 'checkout-draft' ) );
		$skip     = array(); // Silinemeyen siparişler (yalnız başarısızlar; temizlenenler eşleşmeden düşer).
		$prev     = array(); // Önceki partinin kimlikleri.
		for ( $batch = 0; $batch < 500; $batch++ ) { // Güvenlik sınırı.
			$orders = wc_get_orders(
				array(
					'meta_key'     => $answers_key, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key -- kaldırma: yalnız bu anahtarı taşıyan siparişler.
					'meta_compare' => 'EXISTS',
					'status'       => $statuses,
					'limit'        => 100 + count( $skip ), // Atlananlar PHP'de süzülür: her partide en çok 100 yeni sipariş kalır.
					'orderby'      => 'ID',
					'order'        => 'ASC',
					'return'       => 'objects',
				)
			);
			$fresh  = array();
			foreach ( (array) $orders as $order ) {
				if ( in_array( $order->get_id(), $prev, true ) ) {
					$skip[] = $order->get_id(); // Önceki partide denenip yine eşleşiyor: silinemedi (hata atmadan da olabilir).
				} elseif ( ! in_array( $order->get_id(), $skip, true ) ) {
					$fresh[] = $order;
				}
			}
			$orders = array_slice( $fresh, 0, 100 );
			if ( ! $orders ) {
				break;
			}
			foreach ( $orders as $order ) {
				try {
					$order->delete_meta_data( $answers_key );
					$order->save_meta_data();
				} catch ( \Throwable $e ) { // phpcs:ignore Generic.CodeAnalysis.EmptyStatement.DetectedCatch -- başarısız sipariş atlanır, kaldırma sürer.
					unset( $e );
					$skip[] = $order->get_id(); // Aynı partiyi döndürmesin.
				}
			}
			$prev = array_map( static fn( $o ) => $o->get_id(), $orders );
		}
	} else {
		$wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->postmeta} WHERE meta_key = %s", $answers_key ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- kaldırma, WooCommerce etkin değil: sipariş API'si yok.
		$hpos_meta = $wpdb->prefix . 'wc_orders_meta';
		if ( $hpos_meta === $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $hpos_meta ) ) ) ) { // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- şema denetimi.
			$wpdb->query( $wpdb->prepare( 'DELETE FROM %i WHERE meta_key = %s', $hpos_meta, $answers_key ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- kaldırma, WooCommerce etkin değil.
		}
		wp_cache_flush(); // `orders`, `post_meta` ve HPOS meta grupları: grup temizleme her önbellekte yok, kaldırma nadir.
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
