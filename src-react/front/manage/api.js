/**
 * Customer self-service requests (REST namespace `mhmtemzilo/v1`, spec §3.2.6).
 * On writes `auth` travels in the JSON body only (never the query string); `slots` is a GET and carries it in the query.
 */
import apiFetch from '@wordpress/api-fetch';

const base = ( id ) => `/mhmtemzilo/v1/manage/${ Number( id ) }`;

/**
 * Asks the shop to email a secure link (guest orders).
 *
 * @param {number} id  Booking id.
 * @param {string} key Order key.
 * @return {Promise<{message:string}>} Response.
 */
export function requestLink( id, key ) {
	return apiFetch( {
		path: `${ base( id ) }/link`,
		method: 'POST',
		data: { key },
	} );
}

/**
 * Free times of a day the booking can move to.
 *
 * @param {number} id   Booking id.
 * @param {string} day  Local Y-m-d.
 * @param {string} auth Guest token ('' for members).
 * @return {Promise<{slots:Array}>} Response.
 */
export function fetchSlots( id, day, auth ) {
	const query = new URLSearchParams( { day } );
	if ( auth ) {
		query.set( 'auth', auth );
	}
	return apiFetch( { path: `${ base( id ) }/slots?${ query.toString() }` } );
}

/**
 * @param {number} id            Booking id.
 * @param {Object} args          Options.
 * @param {number} args.sequence Row sequence the page was drawn with.
 * @param {string} args.auth     Guest token ('' for members).
 * @return {Promise<{booking:Object,message:string}>} Response.
 */
export function cancelBooking( id, { sequence, auth } ) {
	return apiFetch( {
		path: `${ base( id ) }/cancel`,
		method: 'POST',
		data: { expect_sequence: sequence, ...( auth ? { auth } : {} ) },
	} );
}

/**
 * @param {number} id            Booking id.
 * @param {Object} args          Options.
 * @param {string} args.start    New start (RFC 3339, from the slots list).
 * @param {number} args.sequence Row sequence.
 * @param {string} args.auth     Guest token ('' for members).
 * @return {Promise<{booking:Object,message:string}>} Response.
 */
export function rescheduleBooking( id, { start, sequence, auth } ) {
	return apiFetch( {
		path: `${ base( id ) }/reschedule`,
		method: 'POST',
		data: {
			start,
			expect_sequence: sequence,
			...( auth ? { auth } : {} ),
		},
	} );
}
