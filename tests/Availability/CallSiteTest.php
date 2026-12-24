<?php
/**
 * Çalışma saatlerini kim okuyabilir: açık saatler tek yerde birleşir, ikinci bir okuyucu ondan sapardı.
 *
 * @package MhmTemzilo\Tests
 */

namespace MhmTemzilo\Tests\Availability;

use MhmTemzilo\Availability\SlotCalculator;
use MhmTemzilo\Availability\Units;
use MhmTemzilo\Reservation\Breaks;
use MhmTemzilo\Reservation\ReservationRepository;
use MhmTemzilo\Reservation\SeatPolicy;
use WP_UnitTestCase;

class CallSiteTest extends WP_UnitTestCase {

	/**
	 * Haftalık düzeni ve tarih istisnalarını okuyabilen dosyalar (`src/` altında): tek kaynak, çalışma saatleri uçları,
	 * kurulum ve ürün sekmesinin özet satırı. `/` ile biten = klasör.
	 */
	private const READERS = array(
		'Availability/HoursSource.php',
		'Admin/RestController.php',
		'Setup/',
		'Product/ProductTab.php',
	);

	public function test_only_hours_source_reads_the_hours(): void {
		$found = array();
		foreach ( self::sources() as $file => $code ) {
			foreach ( self::uses( $code, array( 'WeeklySchedule::load', 'ExceptionRepository::between' ) ) as $call ) {
				$found[ $call ][] = $file;
			}
		}
		foreach ( array( 'WeeklySchedule::load', 'ExceptionRepository::between' ) as $call ) {
			$this->assertContains( 'Availability/HoursSource.php', $found[ $call ] ?? array(), $call );
			$others = array_filter(
				$found[ $call ],
				static function ( string $file ): bool {
					foreach ( self::READERS as $reader ) {
						if ( $file === $reader || ( str_ends_with( $reader, '/' ) && str_starts_with( $file, $reader ) ) ) {
							return false;
						}
					}
					return true;
				}
			);
			$this->assertSame( array(), array_values( $others ), $call );
		}
	}

	/** Hizmetin kendi saatlerini saat hesaplayanlardan yalnız kaynak okur; kalan okuyucular ekran verisidir. */
	public function test_only_hours_source_reads_the_own_hours(): void {
		$found = array();
		foreach ( self::sources() as $file => $code ) {
			if ( self::uses( $code, array( 'OwnHours::of', 'OwnHours::parse', 'OwnHours::hasOpenDay' ) ) ) {
				$found[] = $file;
			}
		}
		$this->assertSame( array( 'Availability/HoursSource.php', 'Product/ProductTab.php', 'Setup/SetupRest.php' ), $found );
	}

	/** Takvim her çağrıda verilir: unutulan bir çağrı sessizce 1. takvime bakmasın. */
	public function test_no_fixed_calendar(): void {
		foreach ( self::sources() as $file => $code ) {
			$this->assertStringNotContainsString( 'RESOURCE_ID', $code, $file );
		}
		$seen = array();
		foreach ( array( Units::class, SeatPolicy::class, Breaks::class, SlotCalculator::class, ReservationRepository::class ) as $class ) {
			foreach ( ( new \ReflectionClass( $class ) )->getMethods() as $method ) {
				foreach ( $method->getParameters() as $parameter ) {
					if ( in_array( $parameter->getName(), array( 'resourceId', 'calendar', 'calendars' ), true ) ) {
						$name          = $class . '::' . $method->getName();
						$seen[ $name ] = true;
						$this->assertFalse( $parameter->isDefaultValueAvailable(), $name );
					}
				}
			}
		}
		$this->assertArrayHasKey( Units::class . '::occupancy', $seen );
		$this->assertArrayHasKey( Units::class . '::occupants', $seen );
	}

	/** Tarayıcının kendisi: her yazım biçimi görülür, yorum ve metin sayılmaz. */
	public function test_scan_sees_every_spelling(): void {
		$names = array( 'WeeklySchedule::load' );
		foreach ( array(
			'WeeklySchedule::load();',
			'\MhmTemzilo\Schedule\WeeklySchedule :: load();',
			'Schedule\WeeklySchedule::/* yorum */load();',
			'$f = WeeklySchedule::load( ... );',
			"use MhmTemzilo\\Schedule\\WeeklySchedule as Hours;\nHours::load();",
			"use MhmTemzilo\\Schedule\\{Rules, WeeklySchedule as Hours};\nHours::load();",
			"array_map( array( WeeklySchedule::class, 'load' ), array() );",
		) as $code ) {
			$this->assertSame( $names, self::uses( '<?php ' . $code, $names ), $code );
		}
		foreach ( array(
			'// WeeklySchedule::load()',
			"\$x = 'WeeklySchedule::load()';",
			'WeeklySchedule::save( $in );',
			'Rules::load();',
			'$o = WeeklySchedule::OPTION;',
		) as $code ) {
			$this->assertSame( array(), self::uses( '<?php ' . $code, $names ), $code );
		}
	}

	/**
	 * `src/` altındaki PHP dosyaları.
	 *
	 * @return array<string,string> Yol (`src/`'ye göre) → içerik.
	 */
	private static function sources(): array {
		$root = dirname( __DIR__, 2 ) . '/src/';
		$out  = array();
		foreach ( new \RecursiveIteratorIterator( new \RecursiveDirectoryIterator( $root, \FilesystemIterator::SKIP_DOTS ) ) as $file ) {
			if ( 'php' === $file->getExtension() ) {
				$out[ str_replace( '\\', '/', substr( $file->getPathname(), strlen( $root ) ) ) ] = (string) file_get_contents( $file->getPathname() ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- yerel kaynak dosyası.
			}
		}
		ksort( $out );
		return $out;
	}

	/**
	 * Kodda geçen statik çağrılar; takma ad (`use … as`) ve `array( Sınıf::class, 'yöntem' )` dahil.
	 *
	 * @param string   $code  PHP kodu.
	 * @param string[] $names Aranan `Sınıf::yöntem` adları.
	 * @return string[] Bulunanlar, yinelenmeden.
	 */
	private static function uses( string $code, array $names ): array {
		$tokens = array_values( array_filter( \PhpToken::tokenize( $code ), static fn( \PhpToken $t ): bool => ! $t->isIgnorable() ) );
		$short  = static fn( string $name ): string => substr( (string) strrchr( '\\' . $name, '\\' ), 1 );
		$text   = static fn( int $i ): string => isset( $tokens[ $i ] ) ? $tokens[ $i ]->text : '';
		$alias  = array();
		$found  = array();
		foreach ( $tokens as $i => $token ) {
			if ( ! $token->is( array( T_STRING, T_NAME_QUALIFIED, T_NAME_FULLY_QUALIFIED ) ) ) {
				continue;
			}
			if ( 'as' === strtolower( $text( $i + 1 ) ) ) {
				$alias[ $text( $i + 2 ) ] = $short( $token->text );
			}
			if ( '::' !== $text( $i + 1 ) ) {
				continue;
			}
			$class   = $alias[ $token->text ] ?? $short( $token->text );
			$method  = 'class' === $text( $i + 2 ) && ',' === $text( $i + 3 ) ? trim( $text( $i + 4 ), '\'"' ) : $text( $i + 2 );
			$found[] = $class . '::' . $method;
		}
		return array_values( array_intersect( $names, $found ) );
	}
}
