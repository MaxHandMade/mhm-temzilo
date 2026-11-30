<?php
/**
 * Yarış testi çocuk süreci (bkz. Race.php). stdin'den JSON yapılandırma okur, WordPress'i SHORTINIT ile test
 * veritabanına bağlar, bir ReservationRepository yöntemini çağırır; deponun COMMIT'inden hemen önce "READY" yazıp
 * `pause_ms` bekler. Son satır: "RESULT {json}".
 *
 * Yalnız test aracı; pakete girmez.
 *
 * @package MhmTemzilo\Tests
 */

// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals, WordPress.WP.GlobalVariablesOverride.Prohibited -- WordPress'in beklediği sabitler ve $table_prefix (ayrı çocuk süreç).
// phpcs:disable WordPress.WP.AlternativeFunctions, WordPress.Security.EscapeOutput.OutputNotEscaped -- CLI çocuk süreci; çıktı ana teste gider.

$mhmtemzilo_cfg = json_decode( (string) stream_get_contents( STDIN ), true );
if ( ! is_array( $mhmtemzilo_cfg ) ) {
	fwrite( STDERR, "bad config\n" );
	exit( 2 );
}

define( 'ABSPATH', $mhmtemzilo_cfg['abspath'] );
define( 'DB_NAME', $mhmtemzilo_cfg['db_name'] );
define( 'DB_USER', $mhmtemzilo_cfg['db_user'] );
define( 'DB_PASSWORD', $mhmtemzilo_cfg['db_pass'] );
define( 'DB_HOST', $mhmtemzilo_cfg['db_host'] );
define( 'DB_CHARSET', $mhmtemzilo_cfg['charset'] );
define( 'DB_COLLATE', '' );
define( 'SHORTINIT', true );
define( 'WP_DEBUG', false );
$table_prefix = $mhmtemzilo_cfg['prefix'];

require ABSPATH . 'wp-settings.php';

if ( ! function_exists( 'get_current_user_id' ) ) {
	/** SHORTINIT kullanıcı API'sini yüklemez; olay geçmişi aktörü `system`. */
	function get_current_user_id(): int {
		return 0;
	}
}

spl_autoload_register(
	static function ( string $cls ) use ( $mhmtemzilo_cfg ): void {
		$prefix = 'MhmTemzilo\\';
		if ( str_starts_with( $cls, $prefix ) ) {
			$file = $mhmtemzilo_cfg['src'] . '/' . str_replace( '\\', '/', substr( $cls, strlen( $prefix ) ) ) . '.php';
			if ( is_file( $file ) ) {
				require $file;
			}
		}
	}
);

/**
 * Tarih alanlarını DateTimeImmutable'a çevirir.
 *
 * @param mixed $v Değer.
 * @return mixed
 */
function mhmtemzilo_race_dates( $v ) {
	if ( ! is_array( $v ) ) {
		return $v;
	}
	$utc = new DateTimeZone( 'UTC' );
	// Üst düzey tarih argümanı (ör. reschedule'un yeni başlangıcı): array( '__dt' => 'Y-m-d H:i:s' ).
	if ( array( '__dt' ) === array_keys( $v ) ) {
		return new DateTimeImmutable( (string) $v['__dt'], $utc );
	}
	foreach ( $v as $k => $item ) {
		if ( 'slots' === $k && is_array( $item ) ) {
			$v[ $k ] = array_map( static fn( $s ) => new DateTimeImmutable( (string) $s, $utc ), $item );
		} elseif ( in_array( $k, array( 'hold_expires_at', 'expect_hold_expires_at' ), true ) && is_string( $item ) ) {
			$v[ $k ] = new DateTimeImmutable( $item, $utc );
		} elseif ( is_array( $item ) ) {
			$v[ $k ] = mhmtemzilo_race_dates( $item );
		}
	}
	return $v;
}

MhmTemzilo\Support\Clock::freeze( new DateTimeImmutable( (string) $mhmtemzilo_cfg['now'], new DateTimeZone( 'UTC' ) ) );

// Test kapasitesi: ana süreç meta yazar ama işlemi henüz işlenmemiş olabilir; çocuk ayrı süreçtir, bu yüzden değer
// meta önbelleğine konur (Capacity `get_post_meta` okur). Yalnız test aracı.
foreach ( array_map( 'intval', (array) ( $mhmtemzilo_cfg['capacity'] ?? array() ) ) as $mhmtemzilo_pid => $mhmtemzilo_cap ) {
	wp_cache_set( (int) $mhmtemzilo_pid, array( '_mhmappt_capacity' => array( (string) $mhmtemzilo_cap ) ), 'post_meta' );
}

$mhmtemzilo_paused = false;
$mhmtemzilo_res    = $mhmtemzilo_cfg['prefix'] . 'mhmappt_reservations';
add_filter(
	'query',
	static function ( string $q ) use ( &$mhmtemzilo_paused, $mhmtemzilo_cfg, $mhmtemzilo_res ): string {
		$at = array(
			'commit' => 'COMMIT' === $q,
			'start'  => 'START TRANSACTION' === $q,
			'insert' => str_starts_with( $q, "INSERT INTO `{$mhmtemzilo_res}`" ),
		);
		if ( ! $mhmtemzilo_paused && ! empty( $at[ (string) $mhmtemzilo_cfg['pause_at'] ] ) ) {
			$mhmtemzilo_paused = true;
			fwrite( STDOUT, "READY\n" );
			fflush( STDOUT );
			usleep( 1000 * (int) $mhmtemzilo_cfg['pause_ms'] );
		}
		return $q;
	}
);

$mhmtemzilo_args = array_map( 'mhmtemzilo_race_dates', (array) $mhmtemzilo_cfg['args'] );
$mhmtemzilo_t0   = microtime( true );
try {
	$mhmtemzilo_result = call_user_func_array( array( 'MhmTemzilo\\Reservation\\ReservationRepository', (string) $mhmtemzilo_cfg['op'] ), $mhmtemzilo_args );
	$mhmtemzilo_out    = array(
		'ok'     => true,
		'result' => $mhmtemzilo_result,
	);
} catch ( Throwable $mhmtemzilo_e ) {
	$mhmtemzilo_out = array(
		'ok'      => false,
		'error'   => get_class( $mhmtemzilo_e ),
		'message' => $mhmtemzilo_e->getMessage(),
	);
}
$mhmtemzilo_out['elapsed_ms'] = (int) round( 1000 * ( microtime( true ) - $mhmtemzilo_t0 ) );
fwrite( STDOUT, 'RESULT ' . wp_json_encode( $mhmtemzilo_out ) . "\n" );
