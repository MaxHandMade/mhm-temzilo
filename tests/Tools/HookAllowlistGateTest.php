<?php
/**
 * `bin/check-hook-allowlist.php`: koddaki her önekli kanca `bin/hook-allowlist.txt` biçimindeki listede olmalı.
 * Her test geçici bir ağaç + geçici liste kurar; öneki kapının kendisinden okur (tek kaynak: betikteki sabit).
 *
 * @package MhmTemzilo\Tests
 */

namespace MhmTemzilo\Tests\Tools;

use PHPUnit\Framework\TestCase;

class HookAllowlistGateTest extends TestCase {

	/**
	 * Geçici dizin.
	 *
	 * @var string
	 */
	private string $tmp = '';

	/**
	 * Kod öneki (kapıdan).
	 *
	 * @var string
	 */
	private string $prefix = '';

	protected function setUp(): void {
		parent::setUp();
		$this->tmp = sys_get_temp_dir() . '/hook-gate-' . getmypid() . '-' . uniqid();
		mkdir( $this->tmp . '/src', 0777, true );
		$p = $this->run_gate( array( '--print-prefix' ) );
		$this->assertSame( 0, $p['code'], $p['out'] );
		$this->prefix = trim( $p['out'] );
		$this->assertNotSame( '', $this->prefix );
		file_put_contents( $this->tmp . '/list.txt', "listed_one\tfilter\tnötr:test\nlisted_act\taction\tayar:test ekrani\n" );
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

	public function test_listed_hook_passes(): void {
		$p = $this->prefix;
		file_put_contents(
			$this->tmp . '/src/a.php',
			"<?php\n\$a = apply_filters( '{$p}listed_one', 1 );\ndo_action( '{$p}listed_act' );\n\$b = apply_filters( 'woocommerce_core_thing', 1 );\n"
		);
		$r = $this->run_gate();
		$this->assertSame( 0, $r['code'], $r['out'] );
	}

	public function test_unlisted_filter_fails(): void {
		$p = $this->prefix;
		file_put_contents( $this->tmp . '/src/a.php', "<?php\n\$a = apply_filters( '{$p}x_unlisted', 1 );\n" );
		$r = $this->run_gate();
		$this->assertSame( 1, $r['code'], $r['out'] );
		$this->assertStringContainsString( 'x_unlisted', $r['out'] );
	}

	public function test_unlisted_action_fails(): void {
		$p = $this->prefix;
		file_put_contents( $this->tmp . '/src/a.php', "<?php\ndo_action( '{$p}x_unlisted' );\n" );
		$r = $this->run_gate();
		$this->assertSame( 1, $r['code'], $r['out'] );
		$this->assertStringContainsString( 'x_unlisted', $r['out'] );
	}

	public function test_unlisted_pending_hook_fails(): void {
		$p = $this->prefix;
		file_put_contents(
			$this->tmp . '/src/a.php',
			"<?php\nself::\$pending[] = array( '{$p}x_unlisted', array( 1 ) );\nforeach ( \$q as [ \$hook, \$args ] ) {\n\tdo_action( \$hook, ...\$args );\n}\n"
		);
		$r = $this->run_gate();
		$this->assertSame( 1, $r['code'], $r['out'] );
		$this->assertStringContainsString( 'x_unlisted', $r['out'] );
	}

	public function test_unknown_dynamic_source_fails(): void {
		file_put_contents( $this->tmp . '/src/a.php', "<?php\ndo_action( \$hook, 1 );\n" );
		$r = $this->run_gate();
		$this->assertSame( 1, $r['code'], $r['out'] );
		$this->assertStringContainsString( 'dinamik', $r['out'] );
	}

	public function test_multiline_call_is_seen(): void {
		$p = $this->prefix;
		file_put_contents( $this->tmp . '/src/a.php', "<?php\ndo_action(\n\t'{$p}x_unlisted',\n\t1\n);\n" );
		$r = $this->run_gate();
		$this->assertSame( 1, $r['code'], $r['out'] );
		$this->assertStringContainsString( 'x_unlisted', $r['out'] );
	}

	public function test_non_literal_pending_push_fails(): void {
		$p = $this->prefix;
		file_put_contents(
			$this->tmp . '/src/a.php',
			"<?php\nself::\$pending[] = array( '{$p}listed_act', array( 1 ) );\nstatic::\$pending[] = array(\n\t\$name,\n\tarray( 1 )\n);\nforeach ( \$q as [ \$hook, \$args ] ) {\n\tdo_action( \$hook, ...\$args );\n}\n"
		);
		$r = $this->run_gate();
		$this->assertSame( 1, $r['code'], $r['out'] );
		$this->assertStringContainsString( 'pending', $r['out'] );
	}

	public function test_multiline_pending_literal_is_collected(): void {
		$p = $this->prefix;
		file_put_contents(
			$this->tmp . '/src/a.php',
			"<?php\nself::\$pending[] = array(\n\t'{$p}x_unlisted',\n\tarray( 1 )\n);\ndo_action( \$hook, ...\$args );\n"
		);
		$r = $this->run_gate();
		$this->assertSame( 1, $r['code'], $r['out'] );
		$this->assertStringContainsString( 'x_unlisted', $r['out'] );
	}

	public function test_zero_prefixed_hooks_fails(): void {
		file_put_contents( $this->tmp . '/src/a.php', "<?php\n\$a = apply_filters( 'woocommerce_core_thing', 1 );\n" );
		$r = $this->run_gate();
		$this->assertSame( 1, $r['code'], $r['out'] );
		$this->assertStringContainsString( 'HOOK_PREFIX', $r['out'] );
	}

	/**
	 * Kapıyı koşturur.
	 *
	 * @param array<int,string> $extra Ek bağımsız değişkenler.
	 * @return array{code:int,out:string}
	 */
	private function run_gate( array $extra = array() ): array {
		$args = $extra;
		if ( array() === $extra ) {
			$args = array( $this->tmp . '/src', '--allowlist=' . $this->tmp . '/list.txt' );
		}
		$cmd = escapeshellarg( PHP_BINARY ) . ' ' . escapeshellarg( dirname( __DIR__, 2 ) . '/bin/check-hook-allowlist.php' ) . ' ' . implode( ' ', array_map( 'escapeshellarg', $args ) ) . ' 2>&1';
		exec( $cmd, $lines, $code ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.system_calls_exec -- kapı betiği alt süreçte koşar.
		return array(
			'code' => $code,
			'out'  => implode( "\n", $lines ),
		);
	}
}
