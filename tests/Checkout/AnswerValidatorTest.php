<?php
/**
 * `AnswerValidator`: cevapların doğrulanması ve anlık kopyası (spec §3.3.2, §3.3.3 adım 4).
 *
 * @package MhmTemzilo\Tests
 */

namespace MhmTemzilo\Tests\Checkout;

use Automattic\WooCommerce\StoreApi\Exceptions\RouteException;
use MhmTemzilo\Checkout\AnswerValidator;
use MhmTemzilo\Product\BookableProduct;
use MhmTemzilo\Product\Questions;
use MhmTemzilo\Tests\Support\TemziloTestCase;

// phpcs:disable WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- BookableProduct alanları sözleşmeyle camelCase.

class AnswerValidatorTest extends TemziloTestCase {

	/**
	 * Varsayılan soru kümesi.
	 *
	 * @return list<array<string,mixed>>
	 */
	private static function questions(): array {
		return array(
			array(
				'id'       => 'rooms',
				'type'     => 'select',
				'label'    => 'How many rooms?',
				'required' => true,
				'options'  => array( '1', '2', '3', '4+' ),
			),
			array(
				'id'    => 'pets',
				'type'  => 'checkbox',
				'label' => 'There are pets at home',
			),
			array(
				'id'    => 'notes',
				'type'  => 'text',
				'label' => 'Anything we should know?',
				'max'   => 20,
			),
			array(
				'id'       => 'agree',
				'type'     => 'checkbox',
				'label'    => 'I will be at home',
				'required' => true,
			),
		);
	}

	/**
	 * Sorulu randevulu ürün görünümü.
	 *
	 * @param list<array<string,mixed>>|null $questions Sorular (null = varsayılan).
	 */
	private function bp( ?array $questions = null ): BookableProduct {
		$p = new \WC_Product_Simple();
		$p->set_name( 'Temizlik' );
		$p->set_regular_price( '100' );
		$p->update_meta_data( '_mhmappt_enabled', 'yes' );
		$p->update_meta_data( '_mhmappt_duration', '30' );
		$p->update_meta_data( Questions::META, Questions::encode( $questions ?? self::questions() ) );
		$id = $p->save();
		$bp = BookableProduct::from( wc_get_product( $id ) );
		$this->assertNotNull( $bp );
		return $bp;
	}

	/**
	 * Hata kodunu (ve verisini) yakalar.
	 *
	 * @param callable():mixed $work İş.
	 * @return array{0:string,1:int,2:array<string,mixed>}
	 */
	private static function fails( callable $work ): array {
		try {
			$work();
		} catch ( RouteException $e ) {
			return array( $e->getErrorCode(), $e->getCode(), (array) $e->getAdditionalData() );
		}
		self::fail( 'RouteException bekleniyordu' );
	}

	public function test_valid_answers_build_snapshot_with_copied_labels(): void {
		$snap = AnswerValidator::validate(
			$this->bp(),
			array(
				'rooms'   => '3',
				'pets'    => true,
				'agree'   => true,
				'unknown' => 'dropped',
			)
		);
		$this->assertSame(
			array(
				array(
					'id'    => 'rooms',
					'label' => 'How many rooms?',
					'type'  => 'select',
					'value' => '3',
				),
				array(
					'id'    => 'pets',
					'label' => 'There are pets at home',
					'type'  => 'checkbox',
					'value' => true,
				),
				array(
					'id'    => 'agree',
					'label' => 'I will be at home',
					'type'  => 'checkbox',
					'value' => true,
				),
			),
			$snap,
			'bilinmeyen anahtar atılır, boş isteğe bağlı metin yazılmaz'
		);
	}

	public function test_missing_required_is_400_with_field(): void {
		[ $code, $status, $data ] = self::fails( fn() => AnswerValidator::validate( $this->bp(), array( 'agree' => true ) ) );
		$this->assertSame( 'mhmtemzilo_answer_required', $code );
		$this->assertSame( 400, $status );
		$this->assertSame( 'rooms', $data['field'] ?? null );

		[ $code ] = self::fails( fn() => AnswerValidator::validate( $this->bp(), null ) );
		$this->assertSame( 'mhmtemzilo_answer_required', $code, 'cevapsız istek zorunlu soruda reddedilir' );
	}

	public function test_required_checkbox_unchecked_is_400(): void {
		$unchecked = array(
			array( 'rooms' => '1' ),
			array(
				'rooms' => '1',
				'agree' => false,
			),
		);
		foreach ( $unchecked as $raw ) {
			[ $code, $status, $data ] = self::fails( fn() => AnswerValidator::validate( $this->bp(), $raw ) );
			$this->assertSame( 'mhmtemzilo_answer_required', $code );
			$this->assertSame( 400, $status );
			$this->assertSame( 'agree', $data['field'] ?? null );
		}
	}

	public function test_select_outside_options_is_invalid(): void {
		[ $code, $status, $data ] = self::fails(
			fn() => AnswerValidator::validate(
				$this->bp(),
				array(
					'rooms' => '9',
					'agree' => true,
				)
			)
		);
		$this->assertSame( 'mhmtemzilo_answer_invalid', $code );
		$this->assertSame( 400, $status );
		$this->assertSame( 'rooms', $data['field'] ?? null );
	}

	public function test_wrong_value_types_are_invalid(): void {
		foreach (
			array(
				array(
					'rooms' => '1',
					'agree' => '1',
				),
				array(
					'rooms' => true,
					'agree' => true,
				),
				array(
					'rooms' => '1',
					'agree' => true,
					'notes' => true,
				),
			) as $raw
		) {
			[ $code ] = self::fails( fn() => AnswerValidator::validate( $this->bp(), $raw ) );
			$this->assertSame( 'mhmtemzilo_answer_invalid', $code );
		}
	}

	public function test_too_long_text_is_400_and_never_truncated(): void {
		[ $code, $status, $data ] = self::fails(
			fn() => AnswerValidator::validate(
				$this->bp(),
				array(
					'rooms' => '1',
					'agree' => true,
					'notes' => str_repeat( 'ş', 21 ),
				)
			)
		);
		$this->assertSame( 'mhmtemzilo_answer_too_long', $code );
		$this->assertSame( 400, $status );
		$this->assertSame( 'notes', $data['field'] ?? null );

		$snap = AnswerValidator::validate(
			$this->bp(),
			array(
				'rooms' => '1',
				'agree' => true,
				'notes' => str_repeat( 'ş', 20 ),
			)
		);
		$this->assertSame( str_repeat( 'ş', 20 ), array_column( $snap, 'value', 'id' )['notes'], 'sınırda karakterle (bayt değil) ölçülür' );
	}

	public function test_text_is_sanitized(): void {
		$snap = AnswerValidator::validate(
			$this->bp(),
			array(
				'rooms' => '2',
				'agree' => true,
				'notes' => "<b>Kapı</b>\x07 kodu\n12",
			)
		);
		$this->assertSame( "Kapı kodu\n12", array_column( $snap, 'value', 'id' )['notes'] );
	}

	public function test_empty_optional_answers_are_omitted(): void {
		$snap = AnswerValidator::validate(
			$this->bp(),
			array(
				'rooms' => '2',
				'agree' => true,
				'notes' => '   ',
			)
		);
		$this->assertSame( array( 'rooms', 'agree' ), array_column( $snap, 'id' ) );
	}

	public function test_product_without_questions_gives_empty_snapshot(): void {
		$this->assertSame( array(), AnswerValidator::validate( $this->bp( array() ), array( 'x' => 'y' ) ) );
		$this->assertSame( array(), AnswerValidator::validate( $this->bp( array() ), null ) );
	}

	public function test_full_8000_char_set_of_turkish_and_cjk_is_accepted(): void {
		$qs = array();
		foreach ( range( 1, 4 ) as $i ) {
			$qs[] = array(
				'id'    => 'ta' . $i,
				'type'  => 'textarea',
				'label' => str_repeat( 'Ğ', 190 ),
				'max'   => 2000,
			);
		}
		$bp   = $this->bp( $qs );
		$raw  = array(
			'ta1' => str_repeat( 'ğüşıöç', 333 ) . 'ğü',
			'ta2' => str_repeat( '漢字', 1000 ),
			'ta3' => str_repeat( '日本', 1000 ),
			'ta4' => str_repeat( 'İ', 2000 ),
		);
		$snap = AnswerValidator::validate( $bp, $raw );
		$this->assertCount( 4, $snap );
		foreach ( $snap as $i => $row ) {
			$this->assertSame( $raw[ 'ta' . ( $i + 1 ) ], $row['value'], 'kırpılmadı' );
		}
		$this->assertLessThanOrEqual( AnswerValidator::MAX_BYTES, strlen( AnswerValidator::encode( $snap ) ) );
		$this->assertStringContainsString( '漢字', AnswerValidator::encode( $snap ), 'JSON_UNESCAPED_UNICODE' );
	}

	public function test_total_over_65535_bytes_is_rejected_not_truncated(): void {
		// Kayıt ekranı `max` toplamını 8000'de tutar; meta ya da `mhmtemzilo_product_questions` süzgeci bunu aşabilir
		// (10 × 2000 karakter). Toplam sınır bu genişlemeye karşı emniyettir: 4 baytlık karakterle 80 KB → 400.
		$qs = array();
		foreach ( range( 1, 10 ) as $i ) {
			$qs[] = array(
				'id'    => 'ta' . $i,
				'type'  => 'textarea',
				'label' => 'Q' . $i,
				'max'   => 2000,
			);
		}
		$bp  = $this->bp( $qs );
		$raw = array();
		foreach ( range( 1, 10 ) as $i ) {
			$raw[ 'ta' . $i ] = str_repeat( '😀', 2000 );
		}
		[ $code, $status ] = self::fails( static fn() => AnswerValidator::validate( $bp, $raw ) );
		$this->assertSame( 'mhmtemzilo_answers_too_long', $code );
		$this->assertSame( 400, $status );

		// Sınırın hemen altı kabul edilir ve hiçbir değer kırpılmaz.
		$raw['ta9']  = '';
		$raw['ta10'] = '';
		$snap        = AnswerValidator::validate( $bp, $raw );
		$this->assertCount( 8, $snap );
		$this->assertLessThanOrEqual( AnswerValidator::MAX_BYTES, strlen( AnswerValidator::encode( $snap ) ) );
		$this->assertSame( str_repeat( '😀', 2000 ), $snap[0]['value'] );
	}

	public function test_filter_error_becomes_400_and_sees_snapshot(): void {
		$seen   = null;
		$filter = static function ( $error, array $snapshot, BookableProduct $bp ) use ( &$seen ) {
			$seen = array( $snapshot, $bp->productId );
			return new \WP_Error( 'shop_postcode', 'We do not serve that area.' );
		};
		add_filter( 'mhmtemzilo_validate_answers', $filter, 10, 3 );
		try {
			$bp                = $this->bp();
			[ $code, $status ] = self::fails(
				fn() => AnswerValidator::validate(
					$bp,
					array(
						'rooms' => '1',
						'agree' => true,
					)
				)
			);
		} finally {
			remove_filter( 'mhmtemzilo_validate_answers', $filter, 10 );
		}
		$this->assertSame( 'shop_postcode', $code );
		$this->assertSame( 400, $status );
		$this->assertSame( array( 'rooms', 'agree' ), array_column( $seen[0], 'id' ) );
		$this->assertSame( $bp->productId, $seen[1] );
	}

	public function test_encode_failure_is_invalid_not_empty_string(): void {
		[ $code, $status ] = self::fails(
			static fn() => AnswerValidator::encode(
				array(
					array(
						'id'    => 'x',
						'value' => INF,
					),
				)
			)
		);
		$this->assertSame( 'mhmtemzilo_answer_invalid', $code );
		$this->assertSame( 400, $status );
	}
}
