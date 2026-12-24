<?php
/**
 * Reading appointments: the functions other plugins call. Both are documented in docs/hooks.md.
 *
 * @package MhmTemzilo
 */

defined( 'ABSPATH' ) || exit;

/**
 * One appointment. The answer holds personal data: check the permissions of the person you show it to.
 *
 * @param int $id Reservation id.
 * @return array<string,mixed>|null Null when there is no reservation with this id.
 */
function mhmtemzilo_get_appointment( int $id ): ?array {
	return \MhmTemzilo\Reservation\Appointments::get( $id );
}

/**
 * Appointments ordered by start, then id. The answer holds personal data: check the permissions of the person you show
 * it to.
 *
 * @param array<string,mixed> $args `status`, `product_id`, `calendar`, `order_id`, `from`, `to`, `limit`, `page`.
 * @return list<array<string,mixed>>
 */
function mhmtemzilo_get_appointments( array $args = array() ): array {
	return \MhmTemzilo\Reservation\Appointments::find( $args );
}
