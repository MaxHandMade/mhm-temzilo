<?php
/**
 * `bin/check-legacy-name.php`: eski ürün adı (her yazım biçimi) bulunan ağaç/ZIP kırmızı, temiz ağaç yeşil.
 * Eski ad dosyaya düz yazılmaz; str_rot13 ile üretilir (ağaçta eski ad kalmaması kuralı bu testi de kapsar).
 *
 * @package MhmTemzilo\Tests
 */

namespace MhmTemzilo\Tests\Tools;

use PHPUnit\Framework\TestCase;

class LegacyNameGateTest extends TestCase {

	/**
	 * Geçici dizin.
	 *
	 * @var string
	 */
	private string $tmp = '';

	protected function setUp(): void {
		parent::setUp();
		$this->tmp = sys_get_temp_dir() . '/legacy-gate-' . getmypid() . '-' . uniqid();
		mkdir( $this->tmp . '/src', 0777, true );
	}

	protected function tearDown(): void {
		if ( '' !== $this->tmp && is_dir( $this->tmp ) ) {
			$it = new \RecursiveIteratorIterator( new \RecursiveDirectoryIterator( $this->tmp, \FilesystemIterator::SKIP_DOTS ), \RecursiveIteratorIterator::CHILD_FIRST );
			foreach ( $it as $f ) {
				$f->isDir() ? rmdir( $f->getPathname() ) : unlink( $f->getPathname() );
			}
			rmdir( $this->tmp );
		}
		parent::tearDown();
	}

	public function test_flags_any_case_variant(): void {
		$old = str_rot13( 'fybgvin' ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_str_rot13 -- eski ad ağaçta düz yazılmasın diye (ad kapısı); gizleme değil.
		$cap = ucfirst( $old );
		$up  = strtoupper( $old );
		file_put_contents( $this->tmp . '/src/a.php', "<?php\n// {$cap}\n\$x = '{$up}_X';\n\$y = '{$old}-x';\n// temiz satir\n" );
		$r = $this->run_gate( $this->tmp );
		$this->assertSame( 1, $r['code'], $r['out'] );
		$this->assertSame( 3, substr_count( $r['out'], 'src/a.php:' ), $r['out'] );
		$this->assertStringContainsString( 'src/a.php:2', $r['out'] );
		$this->assertStringContainsString( 'src/a.php:3', $r['out'] );
		$this->assertStringContainsString( 'src/a.php:4', $r['out'] );
	}

	public function test_clean_tree_passes(): void {
		file_put_contents( $this->tmp . '/src/a.php', "<?php\n\$x = 'mhmtemzilo_x';\n" );
		$r = $this->run_gate( $this->tmp );
		$this->assertSame( 0, $r['code'], $r['out'] );
	}

	public function test_binary_file_is_scanned(): void {
		$old = strtoupper( str_rot13( 'fybgvin' ) ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_str_rot13 -- eski ad ağaçta düz yazılmasın diye (ad kapısı); gizleme değil.
		file_put_contents( $this->tmp . '/src/a.mo', "\0\0\x01msgid " . $old . "\0tail" );
		$r = $this->run_gate( $this->tmp );
		$this->assertSame( 1, $r['code'], $r['out'] );
		$this->assertStringContainsString( 'src/a.mo:0 ikili', $r['out'] );
	}

	/**
	 * Kapıyı koşturur.
	 *
	 * @param string $target Taranacak dizin ya da zip.
	 * @return array{code:int,out:string}
	 */
	private function run_gate( string $target ): array {
		$cmd = escapeshellarg( PHP_BINARY ) . ' ' . escapeshellarg( dirname( __DIR__, 2 ) . '/bin/check-legacy-name.php' ) . ' ' . escapeshellarg( $target ) . ' 2>&1';
		exec( $cmd, $lines, $code ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.system_calls_exec -- kapı betiği alt süreçte koşar.
		return array(
			'code' => $code,
			'out'  => str_replace( chr( 92 ), '/', implode( "\n", $lines ) ),
		);
	}
}
