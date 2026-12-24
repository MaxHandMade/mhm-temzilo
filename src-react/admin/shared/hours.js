/**
 * Week helpers shared by the admin screens and the product tab (kept small: every bundle that shows hours imports it).
 */
import { __, sprintf } from '@wordpress/i18n';

// A known Monday: day names come from Intl in the page language (index 0 = Monday, as the API).
const MONDAY = '2026-11-16';

/**
 * Seven day names, Monday first, in the page language.
 *
 * @param {string} style Intl weekday style ('short' | 'long').
 * @return {string[]} Day names.
 */
export function dayNames( style ) {
	const lang = document.documentElement.lang || undefined;
	return Array.from( { length: 7 }, ( _, i ) =>
		new Intl.DateTimeFormat( lang, { weekday: style } ).format(
			new Date( `${ MONDAY }T12:00:00` ).getTime() + i * 86400000
		)
	);
}

/**
 * "09:00–12:00, 13:00–18:00".
 *
 * @param {Array<{from:string,to:string}>} ranges Ranges of one day.
 * @return {string} Text, '' for a closed day.
 */
export const rangesText = ( ranges ) =>
	ranges.map( ( r ) => `${ r.from }–${ r.to }` ).join( ', ' );

/**
 * "Mon–Sat 16:00–22:00 · Sun closed": consecutive days with the same ranges are grouped.
 *
 * @param {Array<Array<{from:string,to:string}>>} days  Seven days from the API.
 * @param {string[]}                              names Short day names, Monday first.
 * @return {string} Summary.
 */
export function hoursSummary( days, names ) {
	const groups = [];
	days.forEach( ( ranges, i ) => {
		const sig = rangesText( ranges );
		const last = groups[ groups.length - 1 ];
		if ( last && last.sig === sig ) {
			last.to = i;
		} else {
			groups.push( { sig, from: i, to: i } );
		}
	} );
	return groups
		.map( ( g ) => {
			const span =
				g.from === g.to
					? names[ g.from ]
					: `${ names[ g.from ] }–${ names[ g.to ] }`;
			return g.sig
				? `${ span } ${ g.sig }`
				: sprintf(
						/* translators: %s: day or day range, e.g. "Sun". */
						__( '%s closed', 'mhm-temzilo' ),
						span
					);
		} )
		.join( ' · ' );
}

/**
 * "Monday–Friday" or "Saturday, Sunday": the days with hours; three or more neighbouring days are written as a range.
 *
 * @param {Array<Array>} days  Seven days from the API.
 * @param {string[]}     names Day names, Monday first.
 * @return {string} Summary, '' when no day is open.
 */
export function daysSummary( days, names ) {
	const runs = [];
	days.forEach( ( ranges, i ) => {
		const last = runs[ runs.length - 1 ];
		if ( ! ranges.length ) {
			return;
		}
		if ( last && last[ last.length - 1 ] === i - 1 ) {
			last.push( i );
		} else {
			runs.push( [ i ] );
		}
	} );
	return runs
		.flatMap( ( run ) =>
			run.length > 2
				? `${ names[ run[ 0 ] ] }–${ names[ run[ run.length - 1 ] ] }`
				: run.map( ( i ) => names[ i ] )
		)
		.join( ', ' );
}

/**
 * Week from the API → editor state. `ranges` stays when a day is switched off, so switching it on brings them back.
 *
 * @param {Array<Array<{from:string,to:string}>>} days Seven days.
 * @return {Array<{open:boolean,ranges:Array}>} Editor days.
 */
export const weekFromApi = ( days ) =>
	days.map( ( ranges ) => ( {
		open: ranges.length > 0,
		ranges: ranges.map( ( x ) => ( { ...x } ) ),
	} ) );

/**
 * Editor state → week for the API; a closed day is sent empty.
 *
 * @param {Array<{open:boolean,ranges:Array}>} days Editor days.
 * @return {Array<Array<{from:string,to:string}>>} Seven days.
 */
export const weekToApi = ( days ) =>
	days.map( ( d ) =>
		d.open ? d.ranges.map( ( x ) => ( { from: x.from, to: x.to } ) ) : []
	);
