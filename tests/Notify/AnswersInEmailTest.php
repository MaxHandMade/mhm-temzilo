<?php
/**
 * Cevapların e-postalarda gösterimi (spec §3.3.5): Temzilo yönetici + müşteri e-postaları (HTML + düz); WooCommerce'in kendi
 * sipariş e-postalarında yok; cevapsız e-posta 1.2.1 ile bayt eşit; `Format::row()` saf.
 *
 * @package MhmTemzilo\Tests
 */

namespace MhmTemzilo\Tests\Notify;

use MhmTemzilo\Notify\Format;
use MhmTemzilo\Reservation\ReservationRepository;
use MhmTemzilo\Tests\Support\CheckoutFixtures;
use MhmTemzilo\Tests\Support\LifecycleFixtures;
use MhmTemzilo\Tests\Support\MailFixtures;
use MhmTemzilo\Tests\Support\TemziloTestCase;

class AnswersInEmailTest extends TemziloTestCase {

	use CheckoutFixtures;
	use LifecycleFixtures;
	use MailFixtures;

	public function set_up(): void {
		parent::set_up();
		$this->set_up_checkout();
		$this->set_up_lifecycle();
		$this->set_up_mail();
		update_option( 'admin_email', 'admin@example.org' );
	}

	public function tear_down(): void {
		$this->tear_down_mail();
		$this->tear_down_lifecycle();
		$this->tear_down_checkout();
		parent::tear_down();
	}

	/**
	 * Kayıtlı (anlık) cevaplar; ürünün şu anki soru listesiyle ilgisi yok (ürünün hiç sorusu yok).
	 *
	 * @return list<array<string,mixed>>
	 */
	private static function answers(): array {
		return array(
			array(
				'id'    => 'rooms',
				'label' => 'How many rooms?',
				'type'  => 'select',
				'value' => '3',
			),
			array(
				'id'    => 'pets',
				'label' => 'There are <b>pets</b> at home',
				'type'  => 'checkbox',
				'value' => true,
			),
			array(
				'id'    => 'notes',
				'label' => 'Anything we should know?',
				'type'  => 'textarea',
				'value' => "Spare key <i>x</i>\nwith the neighbour",
			),
		);
	}

	/**
	 * Cevaplı (ya da cevapsız) elle randevu.
	 *
	 * @param array<string,mixed>|null $answers Cevaplar.
	 * @param string                   $slot    Dilim.
	 */
	private function manual( ?array $answers, string $slot = '2026-11-17T07:00:00Z' ): int {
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
				'notify'        => true,
				'answers'       => $answers,
			)
		)[0];
	}

	public function test_format_row_maps_answers_and_checkbox_to_yes_no(): void {
		$id  = $this->manual( self::answers() );
		$row = Format::row( ReservationRepository::find( $id ) );
		$this->assertSame(
			array(
				array(
					'label' => 'How many rooms?',
					'value' => '3',
				),
				array(
					'label' => 'There are <b>pets</b> at home',
					'value' => 'Yes',
				),
				array(
					'label' => 'Anything we should know?',
					'value' => "Spare key <i>x</i>\nwith the neighbour",
				),
			),
			$row['answers']
		);
		$no = array(
			'id'    => 'p',
			'label' => 'Pets',
			'type'  => 'checkbox',
			'value' => false,
		);
		$this->assertSame(
			array(
				array(
					'label' => 'Pets',
					'value' => 'No',
				),
			),
			Format::answers( array( $no ) )
		);
		$this->assertSame( array(), Format::answers( null ) );
		$this->assertSame(
			array(),
			Format::answers(
				array(
					'junk',
					array( 'label' => 5 ),
					array(
						'label' => 'x',
						'type'  => 'text',
						'value' => '',
					),
				)
			)
		);
		$none = ReservationRepository::find( $this->manual( null, '2026-11-18T07:00:00Z' ) );
		$this->assertSame( array(), Format::row( $none )['answers'] );
	}

	public function test_answers_render_in_customer_and_admin_html_escaped(): void {
		$this->manual( self::answers() );
		foreach ( array( 'mhmappt_customer_confirmed', 'mhmappt_admin_new' ) as $id ) {
			$sent = $this->sent_of( $id );
			$this->assertCount( 1, $sent, $id );
			$body = $sent[0]['body'];
			$this->assertStringContainsString( 'How many rooms?', $body, $id );
			$this->assertStringContainsString( 'There are &lt;b&gt;pets&lt;/b&gt; at home', $body, $id );
			$this->assertStringNotContainsString( '<b>pets</b>', $body, $id );
			$this->assertStringContainsString( 'Yes', $body, $id );
			$this->assertStringContainsString( 'Spare key &lt;i&gt;x&lt;/i&gt;<br', $body, $id );
		}
	}

	public function test_answers_render_in_plain_text_emails(): void {
		WC()->mailer()->get_emails()['Temzilo_Customer_Confirmed']->email_type = 'plain';
		WC()->mailer()->get_emails()['Temzilo_Admin_New']->email_type          = 'plain';
		try {
			$this->manual( self::answers() );
		} finally {
			WC()->mailer()->get_emails()['Temzilo_Customer_Confirmed']->email_type = 'html';
			WC()->mailer()->get_emails()['Temzilo_Admin_New']->email_type          = 'html';
		}
		foreach ( array( 'mhmappt_customer_confirmed', 'mhmappt_admin_new' ) as $id ) {
			$sent = $this->sent_of( $id );
			$this->assertCount( 1, $sent, $id );
			$body = $sent[0]['body'];
			$this->assertStringContainsString( "How many rooms?: 3\n", $body, $id );
			$this->assertStringContainsString( ': Yes', $body, $id );
			$this->assertStringContainsString( 'Spare key', $body, $id );
			$this->assertStringNotContainsString( '<b>', $body, $id );
		}
	}

	public function test_email_without_answers_has_no_answer_rows(): void {
		$this->manual( null );
		$with = $this->sent_of( 'mhmappt_customer_confirmed' )[0]['body'];
		$this->assertStringNotContainsString( 'How many rooms?', $with );
		$this->assertStringNotContainsString( 'answers', strtolower( $with ) );
	}

	/**
	 * 1.2.1 şablon kopyasını (tests/fixtures; ZIP'e girmez) verilen değişkenlerle çalıştırır.
	 *
	 * @param string              $file Kopya dosyası.
	 * @param array<string,mixed> $args Şablon değişkenleri.
	 */
	private static function render_fixture( string $file, array $args ): string {
		ob_start();
		( static function ( string $__file, array $__args ): void {
			extract( $__args, EXTR_SKIP ); // phpcs:ignore WordPress.PHP.DontExtract.extract_extract -- test: şablon değişkenleri.
			include $__file;
		} )( MHMTEMZILO_DIR . '/tests/fixtures/templates-1.2.1/' . $file, $args );
		return (string) ob_get_clean();
	}

	/** 1.2.1'e bayt eşitlik: cevapsız satırda HTML ve düz şablon çıktısı değişmez (boşluk sızıntısı dahil). */
	public function test_templates_without_answers_are_byte_identical_to_1_2_1(): void {
		$id   = $this->manual( null );
		$row  = Format::row( ReservationRepository::find( $id ) );
		$rows = array( $row, $row );
		foreach ( array( true, false ) as $admin ) {
			foreach ( array( '', 'https://example.test/order/1' ) as $url ) {
				foreach ( array( true, false ) as $ics ) {
					$args = array(
						'bookings'      => $rows,
						'sent_to_admin' => $admin,
						'order_number'  => '1',
						'order_url'     => $url,
						'has_ics'       => $ics,
					);
					$tpl  = MHMTEMZILO_DIR . '/templates/';
					$this->assertSame(
						self::render_fixture( 'booking-details.html.php.txt', $args ),
						wc_get_template_html( 'emails/mhmtemzilo-booking-details.php', $args, '', $tpl ),
						'HTML'
					);
					$this->assertSame(
						self::render_fixture( 'booking-details.plain.php.txt', $args ),
						wc_get_template_html( 'emails/plain/mhmtemzilo-booking-details.php', $args, '', $tpl ),
						'plain'
					);
				}
			}
		}
	}

	public function test_answers_render_after_product_questions_deleted(): void {
		// Ürünün hiç sorusu yok (silinmiş); kayıtlı cevaplar kendi etiketleriyle görünür: hata yok, boş satır yok.
		$id = $this->manual( self::answers() );
		$this->assertSame( array(), (array) get_post_meta( ReservationRepository::find( $id )->productId, '_mhmappt_questions', false ) );
		$sent = $this->sent_of( 'mhmappt_customer_confirmed' );
		$this->assertCount( 1, $sent );
		$this->assertStringContainsString( 'Anything we should know?', $sent[0]['body'] );
		$this->assertStringContainsString( 'with the neighbour', $sent[0]['body'] );
	}

	public function test_woocommerce_own_emails_do_not_carry_answers(): void {
		[ $oid ] = $this->booked_order( 'bacs' );
		$order   = $this->order( $oid );
		$order->update_meta_data( '_mhmappt_answers', (string) wp_json_encode( self::answers() ) );
		$order->save();
		foreach ( array( 'new_order', 'customer_processing_order', 'customer_on_hold_order', 'customer_completed_order' ) as $key ) {
			$email = WC()->mailer()->get_emails()[ 'WC_Email_' . implode( '_', array_map( 'ucfirst', explode( '_', $key ) ) ) ] ?? null;
			if ( ! $email instanceof \WC_Email ) {
				continue;
			}
			$email->object = $order;
			$html          = $email->get_content_html();
			$this->assertStringNotContainsString( 'How many rooms?', $html, $key );
			$this->assertStringNotContainsString( 'neighbour', $html, $key );
		}
	}
}
