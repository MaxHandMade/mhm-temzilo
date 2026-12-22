<?php
/**
 * Randevu soruları: ürün metası, doğrulama, sekme kaydı (1.3.0, Task 15).
 *
 * @package MhmTemzilo\Tests
 */

namespace MhmTemzilo\Tests\Product;

use MhmTemzilo\Db\Schema;
use MhmTemzilo\Product\BookableProduct;
use MhmTemzilo\Product\ProductTab;
use MhmTemzilo\Product\Questions;
use MhmTemzilo\Tests\Support\TemziloTestCase;

class QuestionsMetaTest extends TemziloTestCase {

	public function tear_down(): void {
		$_POST = array();
		remove_all_filters( 'mhmtemzilo_product_questions' );
		Schema::flushColumnsReady();
		parent::tear_down();
	}

	/**
	 * Geçerli bir soru.
	 *
	 * @param string $id    Kimlik.
	 * @param array  $extra Ezilen alanlar.
	 * @return array<string,mixed>
	 */
	private function q( string $id, array $extra = array() ): array {
		return $extra + array(
			'id'       => $id,
			'type'     => 'text',
			'label'    => 'Question ' . $id,
			'required' => false,
			'help'     => '',
		);
	}

	private function product( array $meta = array() ): int {
		$p = new \WC_Product_Simple();
		$p->set_name( 'Danışmanlık' );
		$p->set_regular_price( '100' );
		$p->update_meta_data( '_mhmappt_enabled', 'yes' );
		$p->update_meta_data( '_mhmappt_duration', '60' );
		foreach ( $meta as $k => $v ) {
			$p->update_meta_data( $k, $v );
		}
		return $p->save();
	}

	/**
	 * Sekmeyi yönetici olarak gönderir.
	 *
	 * @param int                  $id    Ürün.
	 * @param array<string,string> $extra Ek alanlar.
	 */
	private function save_with( int $id, array $extra ): void {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		update_option( 'mhmappt_db_version', '5' );
		Schema::flushColumnsReady();
		$_POST = $extra + array(
			'_mhmappt_enabled'       => 'yes',
			'_mhmappt_duration'      => '60',
			'_mhmappt_min_slots'     => '1',
			'_mhmappt_max_slots'     => '3',
			'_mhmappt_pricing'       => 'per_slot',
			'woocommerce_meta_nonce' => wp_create_nonce( 'woocommerce_save_data' ),
		);
		ProductTab::save( $id );
		$_POST = array();
	}

	public function test_bad_json_is_empty_list(): void {
		$this->assertSame( array(), Questions::sanitize( '{bozuk' ) );
		$this->assertSame( array(), Questions::sanitize( '"metin"' ) );
		$this->assertSame( array(), Questions::sanitize( null ) );
		$this->assertSame( array(), Questions::sanitize( array( 'a' => 1 ) ) );
	}

	public function test_valid_list_round_trips_with_defaults(): void {
		$out = Questions::sanitize(
			wp_json_encode(
				array(
					$this->q(
						'rooms',
						array(
							'type'     => 'select',
							'options'  => array( '1', '2' ),
							'required' => true,
						)
					),
					$this->q( 'notes' ),
					$this->q( 'long', array( 'type' => 'textarea' ) ),
					$this->q( 'pets', array( 'type' => 'checkbox' ) ),
				)
			)
		);
		$this->assertCount( 4, $out );
		$this->assertSame( array( '1', '2' ), $out[0]['options'] );
		$this->assertTrue( $out[0]['required'] );
		$this->assertSame( 500, $out[1]['max'] );
		$this->assertSame( 1000, $out[2]['max'] );
		$this->assertArrayNotHasKey( 'max', $out[3] );
	}

	public function test_eleventh_question_dropped(): void {
		$list = array();
		for ( $i = 1; $i <= 11; $i++ ) {
			$list[] = $this->q( 'q' . $i );
		}
		$out = Questions::sanitize( $list );
		$this->assertCount( 10, $out );
		$this->assertSame( 'q10', $out[9]['id'] );
	}

	public function test_broken_entries_are_dropped_without_exception(): void {
		$out = Questions::sanitize(
			array(
				'metin',
				$this->q( '' ),
				$this->q( 'x', array( 'type' => 'bilinmeyen' ) ),
				$this->q( 'y', array( 'label' => '' ) ),
				$this->q(
					'z',
					array(
						'type'    => 'select',
						'options' => array( 'tek' ),
					)
				),
				$this->q( 'w', array( 'max' => 5000 ) ),
				$this->q( 'ok' ),
				$this->q( 'ok' ),
			)
		);
		$this->assertSame( array( 'ok' ), array_column( $out, 'id' ) );
	}

	public function test_duplicate_id_rejected_on_save(): void {
		$r = Questions::validateForSave( array( $this->q( 'a' ), $this->q( 'a' ) ) );
		$this->assertInstanceOf( \WP_Error::class, $r );

		$id = $this->product();
		$this->save_with( $id, array( '_mhmappt_questions_json' => wp_json_encode( array( $this->q( 'a' ), $this->q( 'a' ) ) ) ) );
		$this->assertSame( '', (string) get_post_meta( $id, Questions::META, true ) );
	}

	public function test_case_variant_duplicate_ids_rejected_on_save(): void {
		$r = Questions::validateForSave( array( $this->q( 'Rooms' ), $this->q( 'rooms' ) ) );
		$this->assertInstanceOf( \WP_Error::class, $r );
		$id = $this->product();
		$this->save_with( $id, array( '_mhmappt_questions_json' => wp_json_encode( array( $this->q( 'Rooms' ), $this->q( 'rooms' ) ) ) ) );
		$this->assertSame( '', (string) get_post_meta( $id, Questions::META, true ) );
	}

	public function test_required_is_strict_boolean_through_the_filter_path(): void {
		$id = $this->product();
		add_filter(
			'mhmtemzilo_product_questions',
			fn() => array(
				$this->q( 'a', array( 'required' => 'false' ) ),
				$this->q( 'b', array( 'required' => 'no' ) ),
				$this->q( 'c', array( 'required' => '' ) ),
				$this->q( 'd', array( 'required' => true ) ),
				$this->q( 'e', array( 'required' => 1 ) ),
				$this->q( 'f', array( 'required' => '1' ) ),
			)
		);
		$this->assertSame( array( false, false, false, true, true, true ), array_column( Questions::forProduct( $id ), 'required' ) );
	}

	public function test_validate_rejects_bad_fields_and_accepts_good(): void {
		$this->assertTrue( Questions::validateForSave( array( $this->q( 'a' ) ) ) );
		$this->assertInstanceOf( \WP_Error::class, Questions::validateForSave( array( $this->q( 'a', array( 'label' => str_repeat( 'x', 191 ) ) ) ) ) );
		$this->assertInstanceOf( \WP_Error::class, Questions::validateForSave( array( $this->q( 'a', array( 'help' => str_repeat( 'x', 301 ) ) ) ) ) );
		$this->assertInstanceOf(
			\WP_Error::class,
			Questions::validateForSave(
				array(
					$this->q(
						'a',
						array(
							'type'    => 'select',
							'options' => array( 'bir' ),
						)
					),
				)
			)
		);
		$this->assertInstanceOf(
			\WP_Error::class,
			Questions::validateForSave(
				array(
					$this->q(
						'a',
						array(
							'type'    => 'select',
							'options' => array( 'bir', str_repeat( 'x', 101 ) ),
						)
					),
				)
			)
		);
		$this->assertInstanceOf( \WP_Error::class, Questions::validateForSave( array( $this->q( 'a', array( 'max' => 1001 ) ) ) ) );
		$this->assertInstanceOf(
			\WP_Error::class,
			Questions::validateForSave(
				array(
					$this->q(
						'a',
						array(
							'type' => 'textarea',
							'max'  => 2001,
						)
					),
				)
			)
		);
		$this->assertInstanceOf( \WP_Error::class, Questions::validateForSave( array( $this->q( str_repeat( 'a', 41 ) ) ) ) );
		$eleven = array();
		for ( $i = 1; $i <= 11; $i++ ) {
			$eleven[] = $this->q( 'q' . $i );
		}
		$this->assertInstanceOf( \WP_Error::class, Questions::validateForSave( $eleven ) );
	}

	public function test_max_total_over_8000_writes_nothing(): void {
		$id = $this->product( array( '_mhmappt_location' => 'Eski yer' ) );
		$this->save_with(
			$id,
			array(
				'_mhmappt_location'       => 'Yeni yer',
				'_mhmappt_questions_json' => wp_json_encode(
					array(
						$this->q(
							'a',
							array(
								'type' => 'textarea',
								'max'  => 2000,
							)
						),
						$this->q(
							'b',
							array(
								'type' => 'textarea',
								'max'  => 2000,
							)
						),
						$this->q(
							'c',
							array(
								'type' => 'textarea',
								'max'  => 2000,
							)
						),
						$this->q(
							'd',
							array(
								'type' => 'textarea',
								'max'  => 2000,
							)
						),
						$this->q( 'e', array( 'max' => 200 ) ),
					)
				),
			)
		);
		$this->assertSame( 'Eski yer', (string) wc_get_product( $id )->get_meta( '_mhmappt_location' ), 'diğer sekme alanları da yazılmaz' );
		$this->assertSame( '', (string) get_post_meta( $id, Questions::META, true ) );
		$this->assertTrue(
			Questions::validateForSave(
				array(
					$this->q(
						'a',
						array(
							'type' => 'textarea',
							'max'  => 2000,
						)
					),
				)
			)
		);
		$this->assertContains(
			'Temzilo: text limits add up to 8,200 characters; keep the total at 8,000 or less. Nothing was saved.',
			\WC_Admin_Meta_Boxes::$meta_box_errors
		);
	}

	public function test_valid_json_is_saved_and_read_back(): void {
		$id = $this->product();
		$this->save_with( $id, array( '_mhmappt_questions_json' => wp_slash( wp_json_encode( array( $this->q( 'a', array( 'label' => 'Çay "sever" misin?' ) ) ), JSON_UNESCAPED_UNICODE ) ) ) );
		$list = Questions::forProduct( $id );
		$this->assertCount( 1, $list );
		$this->assertSame( 'Çay "sever" misin?', $list[0]['label'] );
	}

	public function test_field_absent_keeps_meta(): void {
		$id = $this->product( array( Questions::META => wp_json_encode( array( $this->q( 'keep' ) ) ) ) );
		$this->save_with( $id, array() );
		$this->assertSame( array( 'keep' ), array_column( Questions::forProduct( $id ), 'id' ) );
		$this->save_with( $id, array( '_mhmappt_questions_json' => '[]' ) );
		$this->assertSame( array(), Questions::forProduct( $id ), 'var ama boşsa liste temizlenir' );
	}

	public function test_unreadable_json_on_post_writes_nothing(): void {
		$id = $this->product( array( Questions::META => wp_json_encode( array( $this->q( 'keep' ) ) ) ) );
		$this->save_with( $id, array( '_mhmappt_questions_json' => '{bozuk' ) );
		$this->assertSame( array( 'keep' ), array_column( Questions::forProduct( $id ), 'id' ) );
	}

	public function test_variation_uses_parent_list(): void {
		$variable = new \WC_Product_Variable();
		$variable->set_name( 'Varyantlı' );
		$variable->update_meta_data( '_mhmappt_enabled', 'yes' );
		$variable->update_meta_data( Questions::META, wp_json_encode( array( $this->q( 'parent' ) ) ) );
		$pid       = $variable->save();
		$variation = new \WC_Product_Variation();
		$variation->set_parent_id( $pid );
		$variation->set_regular_price( '10' );
		$vid = $variation->save();

		$b = BookableProduct::from( wc_get_product( $vid ) );
		$this->assertNotNull( $b );
		$this->assertSame( array( 'parent' ), array_column( $b->questions, 'id' ) );
	}

	public function test_filter_output_resanitized(): void {
		$id = $this->product( array( Questions::META => wp_json_encode( array( $this->q( 'a' ) ) ) ) );
		add_filter(
			'mhmtemzilo_product_questions',
			function ( $items, $product_id ) use ( $id ) {
				$this->assertSame( $id, $product_id );
				return array( 'çöp', $this->q( 'ok', array( 'label' => '<b>Kalın</b>' ) ), $this->q( '', array() ) );
			},
			10,
			2
		);
		$out = Questions::forProduct( $id );
		$this->assertSame( array( 'ok' ), array_column( $out, 'id' ) );
		$this->assertSame( 'Kalın', $out[0]['label'] );

		add_filter( 'mhmtemzilo_product_questions', static fn() => 'dizi değil', 20 );
		$this->assertSame( array(), Questions::forProduct( $id ) );
	}

	public function test_columns_not_ready_writes_nothing_and_panel_shows_notice(): void {
		global $post;
		require_once WC_ABSPATH . 'includes/admin/wc-meta-box-functions.php';
		$id = $this->product();
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		update_option( 'mhmappt_db_version', '4' );
		Schema::flushColumnsReady();
		$_POST = array(
			'_mhmappt_enabled'        => 'yes',
			'_mhmappt_duration'       => '60',
			'_mhmappt_min_slots'      => '1',
			'_mhmappt_max_slots'      => '1',
			'_mhmappt_pricing'        => 'per_slot',
			'_mhmappt_questions_json' => wp_json_encode( array( $this->q( 'a' ) ) ),
			'woocommerce_meta_nonce'  => wp_create_nonce( 'woocommerce_save_data' ),
		);
		ProductTab::save( $id );
		$this->assertSame( '', (string) get_post_meta( $id, Questions::META, true ) );

		$post = get_post( $id ); // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- WC alan yardımcısı $post okur.
		ob_start();
		ProductTab::render_panel();
		$html = (string) ob_get_clean();
		$this->assertStringNotContainsString( 'mhmtemzilo-questions-root', $html );
		$this->assertStringContainsString( 'Questions for the customer', $html );
		$this->assertStringContainsString( 'database update', strtolower( $html ) );
	}

	public function test_panel_mounts_editor_with_data_attribute(): void {
		global $post;
		require_once WC_ABSPATH . 'includes/admin/wc-meta-box-functions.php';
		$id = $this->product( array( Questions::META => wp_json_encode( array( $this->q( 'a' ) ) ) ) );
		update_option( 'mhmappt_db_version', '5' );
		Schema::flushColumnsReady();
		$post = get_post( $id ); // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- WC alan yardımcısı $post okur.
		ob_start();
		ProductTab::render_panel();
		$html = (string) ob_get_clean();
		$this->assertMatchesRegularExpression( '/id="mhmtemzilo-questions-root"[^>]*data-questions="[^"]*&quot;id&quot;:&quot;a&quot;/', $html );
		$this->assertStringNotContainsString( '<script', $html );
	}

	/**
	 * Soru metnindeki HTML varlığı düzenleyicinin verisini bozmaz ve olduğu gibi geri gelir (1.4.0): bozuk JSON'da düzenleyici
	 * boş açılır, ürün kaydedilince sorular silinirdi.
	 */
	public function test_entities_in_a_question_round_trip_through_the_editor_data(): void {
		global $post;
		require_once WC_ABSPATH . 'includes/admin/wc-meta-box-functions.php';
		$q          = $this->q( 'a' );
		$q['label'] = 'Size &quot;L&quot; &amp; colour?';
		$id         = $this->product( array( Questions::META => wp_json_encode( array( $q ) ) ) );
		update_option( 'mhmappt_db_version', '5' );
		Schema::flushColumnsReady();
		$stored = Questions::sanitize( get_post_meta( $id, Questions::META, true ) );
		$this->assertStringContainsString( '&quot;', $stored[0]['label'], 'kurulum: varlık saklanıyor' );
		$post = get_post( $id ); // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- WC alan yardımcısı $post okur.
		ob_start();
		ProductTab::render_panel();
		$doc = new \DOMDocument();
		$old = libxml_use_internal_errors( true );
		$doc->loadHTML( '<?xml encoding="UTF-8">' . ob_get_clean() );
		libxml_clear_errors();
		libxml_use_internal_errors( $old );
		$node = $doc->getElementById( 'mhmtemzilo-questions-root' );
		$this->assertInstanceOf( \DOMElement::class, $node );
		$this->assertSame( $stored, json_decode( $node->getAttribute( 'data-questions' ), true ) );
	}

	public function test_script_enqueued_only_on_product_screen_without_inline_data(): void {
		$saved                 = $GLOBALS['wp_scripts'] ?? null;
		$GLOBALS['wp_scripts'] = new \WP_Scripts(); // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- test kendi küresel kaydını kurar ve geri koyar.
		try {
			update_option( 'mhmappt_db_version', '5' );
			Schema::flushColumnsReady();
			set_current_screen( 'edit-page' );
			ProductTab::enqueue_questions_script( 'edit.php' );
			$this->assertFalse( wp_script_is( 'mhmtemzilo-product-questions', 'enqueued' ) );

			set_current_screen( 'product' );
			ProductTab::enqueue_questions_script( 'post.php' );
			$this->assertTrue( wp_script_is( 'mhmtemzilo-product-questions', 'enqueued' ) );
			$this->assertEmpty( wp_scripts()->get_data( 'mhmtemzilo-product-questions', 'before' ) );
			$this->assertEmpty( wp_scripts()->get_data( 'mhmtemzilo-product-questions', 'after' ) );
		} finally {
			set_current_screen( 'front' );
			$GLOBALS['wp_scripts'] = $saved; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- test kendi küresel kaydını kurar ve geri koyar.
		}
	}
}
