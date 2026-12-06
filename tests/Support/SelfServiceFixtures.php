<?php
/**
 * Müşteri self-servis REST testleri için ortak kurulum (1.3.0, spec §3.2.6–§3.2.7).
 *
 * `CheckoutFixtures` + `LifecycleFixtures` + `MailFixtures` ile birlikte kullanılır: takvim Pzt 2026-11-16 06:00Z donuk,
 * varsayılan randevu Sal 2026-11-17 07:00Z (yerel 10:00, 30 dk); iptal/taşıma kesimi 24 sa → son an Pzt 07:00Z.
 *
 * @package MhmTemzilo\Tests
 */

namespace MhmTemzilo\Tests\Support;

use MhmTemzilo\Reservation\ReservationRepository;
use MhmTemzilo\Schedule\Rules;
use MhmTemzilo\SelfService\Token;

// phpcs:disable WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- Reservation alanları sözleşmeyle camelCase.

trait SelfServiceFixtures {

	use CheckoutFixtures;
	use LifecycleFixtures;
	use MailFixtures;

	/**
	 * `mhmtemzilo_customer_changed` çağrıları: [id, action, data].
	 *
	 * @var list<array{0:int,1:string,2:array<string,mixed>}>
	 */
	private array $changed = array();

	private function set_up_self_service(): void {
		$this->set_up_checkout();
		$this->set_up_lifecycle();
		$this->set_up_mail();
		Rules::save( array( 'selfServiceOn' => true ) );
		$this->changed = array();
		add_action( 'mhmtemzilo_customer_changed', array( $this, 'record_changed' ), 10, 3 );
	}

	private function tear_down_self_service(): void {
		remove_action( 'mhmtemzilo_customer_changed', array( $this, 'record_changed' ), 10 );
		remove_all_filters( 'mhmtemzilo_self_service_allowed' );
		wp_set_current_user( 0 );
		$this->tear_down_mail();
		$this->tear_down_lifecycle();
		$this->tear_down_checkout();
	}

	/**
	 * Olay kaydedici.
	 *
	 * @param int                 $id     Rezervasyon.
	 * @param string              $action Eylem.
	 * @param array<string,mixed> $data   Veri.
	 */
	public function record_changed( $id, $action, $data ): void {
		$this->changed[] = array( (int) $id, (string) $action, (array) $data );
	}

	/**
	 * Onaylı, ödenmiş misafir siparişi.
	 *
	 * @param string[] $slots   Dilimler (UTC ISO).
	 * @param string   $method  Ödeme yöntemi.
	 * @param string   $payment Ödeme durumu.
	 * @return array{0:int,1:list<int>,2:int}
	 */
	private function guest_booking( array $slots = array( '2026-11-17T07:00:00Z' ), string $method = 'bacs', string $payment = 'paid' ): array {
		return $this->booked_order( $method, 'confirmed', $payment, null, $slots );
	}

	/**
	 * Onaylı üye siparişi.
	 *
	 * @param int      $user  Üye.
	 * @param string[] $slots Dilimler.
	 * @return array{0:int,1:list<int>,2:int}
	 */
	private function member_booking( int $user, array $slots = array( '2026-11-17T07:00:00Z' ) ): array {
		$out   = $this->guest_booking( $slots );
		$order = $this->order( $out[0] );
		$order->set_customer_id( $user );
		$order->save();
		return $out;
	}

	/**
	 * Sipariş belirteci.
	 *
	 * @param int $order_id Sipariş.
	 */
	private function token( int $order_id ): string {
		return Token::issue( $this->order( $order_id ) );
	}

	/**
	 * Satırın şimdiki `sequence`'i.
	 *
	 * @param int $id Rezervasyon.
	 */
	private function seq( int $id ): int {
		return $this->row( $id )->sequence;
	}

	/**
	 * Self-servis isteği.
	 *
	 * @param string              $method Yöntem.
	 * @param int                 $id     Rezervasyon.
	 * @param string              $action link|slots|cancel|reschedule.
	 * @param array<string,mixed> $params Parametreler.
	 */
	private function manage( string $method, int $id, string $action, array $params = array() ): \WP_REST_Response {
		$req = new \WP_REST_Request( $method, '/mhmtemzilo/v1/manage/' . $id . '/' . $action );
		foreach ( $params as $k => $v ) {
			if ( 'GET' === $method ) {
				$req->set_query_params( array_merge( $req->get_query_params(), array( $k => $v ) ) );
			} else {
				$req->set_body_params( array_merge( $req->get_body_params(), array( $k => $v ) ) );
			}
		}
		return rest_do_request( $req );
	}

	/**
	 * İptal isteği.
	 *
	 * @param int                 $id    Rezervasyon.
	 * @param array<string,mixed> $extra Ek parametreler (auth vb.).
	 */
	private function cancel( int $id, array $extra = array() ): \WP_REST_Response {
		$seq = ReservationRepository::find( $id )?->sequence ?? 0;
		return $this->manage( 'POST', $id, 'cancel', $extra + array( 'expect_sequence' => $seq ) );
	}

	/**
	 * Hata kodu (yoksa '').
	 *
	 * @param \WP_REST_Response $res Yanıt.
	 */
	private static function err( \WP_REST_Response $res ): string {
		$data = $res->get_data();
		return is_array( $data ) ? (string) ( $data['code'] ?? '' ) : '';
	}

	/**
	 * Kova sayacının şimdiki değeri (transient yolu).
	 *
	 * @param string $bucket  Kova.
	 * @param string $subject Özne.
	 * @param int    $window  Pencere (sn).
	 */
	private static function bucket( string $bucket, string $subject, int $window ): int {
		return (int) get_transient( 'mhmappt_' . $bucket . '_' . md5( $subject ) . '_' . (int) floor( \MhmTemzilo\Support\Clock::now()->getTimestamp() / $window ) );
	}
}
