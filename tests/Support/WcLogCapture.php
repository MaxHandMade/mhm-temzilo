<?php
/**
 * WooCommerce günlüğünü yakalar: `woocommerce_logging_class` nesne de kabul eder; `wc_get_logger()` durağan önbelleği
 * test sonunda düz `WC_Logger`'a geri döndürülür (yakalayıcı sonraki testlere sızmasın).
 *
 * @package MhmTemzilo\Tests
 */

namespace MhmTemzilo\Tests\Support;

trait WcLogCapture {

	/**
	 * `wc_get_logger()` yerine kayıt tutan bir günlükçü koyar.
	 */
	private static function capture_wc_log(): \WC_Logger {
		$logger = new class() extends \WC_Logger {
			/**
			 * Kayıtlar.
			 *
			 * @var list<array{level:string,message:string,context:array<string,mixed>}>
			 */
			public array $lines = array();

			public function log( $level, $message, $context = array() ) {
				$this->lines[] = array(
					'level'   => (string) $level,
					'message' => (string) $message,
					'context' => (array) $context,
				);
			}
		};
		$swap   = static fn() => $logger;
		add_filter( 'woocommerce_logging_class', $swap );
		wc_get_logger();
		remove_filter( 'woocommerce_logging_class', $swap );
		return $logger;
	}

	/**
	 * `wc_get_logger()`'ın durağan önbelleğine yeniden düz WC_Logger koyar.
	 */
	private static function release_wc_log(): void {
		$plain = new \WC_Logger();
		$swap  = static fn() => $plain;
		add_filter( 'woocommerce_logging_class', $swap );
		wc_get_logger();
		remove_filter( 'woocommerce_logging_class', $swap );
	}
}
