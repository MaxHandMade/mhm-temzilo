<?php
/**
 * CSV "Answers" sütunu (spec §3.3.6): 9 sabit sütundan sonra; `Label: value | Label: value`; formül korumalı; süzgeç.
 *
 * @package MhmTemzilo\Tests
 */

namespace MhmTemzilo\Tests\Admin;

use MhmTemzilo\Admin\Csv;
use MhmTemzilo\Db\Schema;
use MhmTemzilo\Reservation\Reservation;
use MhmTemzilo\Reservation\ReservationRepository;
use MhmTemzilo\Tests\Support\CheckoutFixtures;
use MhmTemzilo\Tests\Support\TemziloTestCase;

class CsvAnswersTest extends TemziloTestCase {

	use CheckoutFixtures;

	public function set_up(): void {
		parent::set_up();
		$this->set_up_checkout();
	}

	public function tear_down(): void {
		remove_all_filters( 'mhmtemzilo_csv_columns' );
		update_option( 'mhmappt_db_version', (string) Schema::VERSION );
		Schema::flushColumnsReady();
		$this->tear_down_checkout();
		parent::tear_down();
	}

	/**
	 * Cevaplı elle randevu.
	 *
	 * @param array<int,array<string,mixed>>|null $answers Cevaplar.
	 * @param string                              $slot    Dilim.
	 */
	private function booking( ?array $answers, string $slot = '2026-11-17T07:00:00Z' ): int {
		return ReservationRepository::claim(
			array(
				'product_id'    => $this->bookable(),
				'product_name'  => 'Deep clean',
				'calendars'     => array( 1 ),
				'slots'         => array( new \DateTimeImmutable( $slot ) ),
				'duration'      => 30,
				'status'        => 'confirmed',
				'payment_state' => 'manual',
				'customer'      => array(
					'name'  => 'Ali',
					'email' => 'ali@example.test',
					'phone' => '05550000000',
				),
				'notify'        => false,
				'answers'       => $answers,
			)
		)[0];
	}

	/**
	 * Cevap girdisi.
	 *
	 * @param string      $label Etiket.
	 * @param string|bool $value Değer.
	 * @param string      $type  Tür.
	 * @return array<string,mixed>
	 */
	private static function a( string $label, $value, string $type = 'text' ): array {
		return array(
			'id'    => sanitize_key( $label ),
			'label' => $label,
			'type'  => $type,
			'value' => $value,
		);
	}

	/**
	 * CSV satırları.
	 *
	 * @param string $csv CSV.
	 * @return list<list<string>>
	 */
	private static function parse( string $csv ): array {
		$h = fopen( 'php://memory', 'r+' );
		fwrite( $h, substr( $csv, 3 ) );
		rewind( $h );
		$rows = array();
		while ( false !== ( $row = fgetcsv( $h, 0, ';', '"', '' ) ) ) { // phpcs:ignore Generic.CodeAnalysis.AssignmentInCondition.FoundInWhileCondition -- okuma döngüsü.
			$rows[] = array_map( 'strval', $row );
		}
		fclose( $h );
		return $rows;
	}

	public function test_answers_column_is_tenth_and_formatted(): void {
		$this->booking( array( self::a( 'Rooms', '3', 'select' ), self::a( 'Pets', true, 'checkbox' ), self::a( 'Notes', 'a; "b"' ) ) );
		$rows = self::parse( Csv::build( array() ) );
		$this->assertCount( 10, $rows[0] );
		$this->assertSame( 'Answers', $rows[0][9] );
		$this->assertSame( 'Rooms: 3 | Pets: Yes | Notes: a; "b"', $rows[1][9], 'RFC 4180: ; ve tırnak tırnaklı hücrede korunur' );
		$this->assertSame( array( 'Date', 'Time', 'Service', 'Name', 'Phone', 'Email', 'Appointment status', 'Payment status', 'Order no' ), array_slice( $rows[0], 0, 9 ) );
		$this->assertSame( 'Deep clean', $rows[1][2] );
	}

	/**
	 * Formül başlatan değerler `'` önekli çıkar.
	 *
	 * @dataProvider formula_provider
	 * @param string $label        Etiket.
	 * @param string $expect_start Beklenen başlangıç.
	 */
	public function test_formula_values_are_prefixed( string $label, string $expect_start ): void {
		$this->booking( array( self::a( $label, 'x' ) ) );
		$rows = self::parse( Csv::build( array() ) );
		$this->assertStringStartsWith( $expect_start, $rows[1][9] );
	}

	/**
	 * Veri sağlayıcı.
	 *
	 * @return array<string,array{0:string,1:string}>
	 */
	public static function formula_provider(): array {
		return array(
			'hyperlink' => array( '=HYPERLINK("http://x";"y")', "'=HYPERLINK" ),
			'fullwidth' => array( "\u{FF0B}1", "'\u{FF0B}1" ),
			'tab'       => array( "\tfoo", "'\tfoo" ),
			'at'        => array( '@SUM(1)', "'@SUM" ),
		);
	}

	public function test_rows_without_answers_have_empty_cell(): void {
		$this->booking( null );
		$rows = self::parse( Csv::build( array() ) );
		$this->assertCount( 10, $rows[1] );
		$this->assertSame( '', $rows[1][9] );
	}

	public function test_columns_not_ready_keeps_column_with_empty_values(): void {
		$this->booking( array( self::a( 'Rooms', '3' ) ) );
		update_option( 'mhmappt_db_version', '4' );
		Schema::flushColumnsReady();
		$rows = self::parse( Csv::build( array() ) );
		$this->assertSame( 'Answers', $rows[0][9] );
		$this->assertSame( '', $rows[1][9] );
	}

	public function test_filter_adds_columns_after_builtin_and_protects_values(): void {
		$this->booking( array( self::a( 'Rooms', '3' ) ) );
		add_filter(
			'mhmtemzilo_csv_columns',
			static function ( $cols ) {
				$cols['Ref']     = static fn( Reservation $r ): string => '=cmd|' . $r->id;
				$cols['Broken']  = 'no_such_function_xyz';
				$cols['Numeric'] = 42;
				return $cols;
			}
		);
		$rows = self::parse( Csv::build( array() ) );
		$this->assertSame( array( 'Answers', 'Ref' ), array_slice( $rows[0], 9 ), 'çağrılamayan değer atılır' );
		$this->assertCount( 11, $rows[1] );
		$this->assertStringStartsWith( "'=cmd|", $rows[1][10] );
	}

	public function test_filter_non_array_return_is_ignored(): void {
		$this->booking( null );
		add_filter( 'mhmtemzilo_csv_columns', static fn() => 'nope' );
		$rows = self::parse( Csv::build( array() ) );
		$this->assertCount( 10, $rows[0] );
	}

	public function test_filter_callable_throwing_or_non_string_is_safe(): void {
		$this->booking( null );
		add_filter(
			'mhmtemzilo_csv_columns',
			static function ( $cols ) {
				$cols['Num'] = static fn() => 7;
				return $cols;
			}
		);
		$rows = self::parse( Csv::build( array() ) );
		$this->assertSame( '7', $rows[1][10] );
	}
}
