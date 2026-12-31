/**
 * Which column of the file is which field. A guess is only a preselection; the owner sees every column.
 */
import { splitDateTime, toTime } from './dates';

/** Fields in the order they are offered. '' = do not import the column. */
export const FIELDS = [
	'date',
	'start',
	'end',
	'datetime',
	'service',
	'name',
	'first_name',
	'last_name',
	'phone',
	'email',
	'status',
];

/** Header of our own export in English (Admin\Csv::headers); the site language comes with the page. */
export const EXPORT_HEADERS = [
	'Date',
	'Time',
	'Service',
	'Name',
	'Phone',
	'Email',
	'Appointment status',
	'Payment status',
	'Order no',
];

/** Fields of our export, by position; the rest has no place in an import. */
const EXPORT_FIELDS = [
	'date',
	'start',
	'service',
	'name',
	'phone',
	'email',
	'status',
];

/** Common header names, already in the form `plain()` gives them. */
const NAMES = {
	date: [ 'date', 'appointment date', 'booking date', 'start date', 'day' ],
	start: [
		'time',
		'start time',
		'start',
		'from',
		'appointment time',
		'booking time',
	],
	end: [ 'end time', 'end', 'to', 'end date time', 'end date and time' ],
	datetime: [
		'start date time',
		'start date and time',
		'date time',
		'date and time',
		'datetime',
		'appointment date time',
	],
	service: [
		'service',
		'service name',
		'services',
		'event type name',
		'event type',
		'appointment type',
		'treatment',
	],
	name: [
		'name',
		'full name',
		'customer',
		'customer name',
		'client',
		'client name',
		'invitee name',
	],
	first_name: [
		'first name',
		'customer first name',
		'client first name',
		'invitee first name',
	],
	last_name: [
		'last name',
		'surname',
		'customer last name',
		'client last name',
		'invitee last name',
	],
	phone: [
		'phone',
		'phone number',
		'telephone',
		'mobile',
		'mobile phone',
		'customer phone',
		'client phone',
		'text reminder number',
	],
	email: [
		'email',
		'e mail',
		'email address',
		'customer email',
		'client email',
		'invitee email',
	],
	status: [ 'status', 'appointment status', 'booking status' ],
};

/**
 * Header name for comparing: lower case, no punctuation, "&" and signs as one space.
 *
 * @param {string} name Header cell.
 * @return {string} Plain name.
 */
const plain = ( name ) =>
	String( name )
		.toLowerCase()
		.replace( /[^\p{L}\p{N}]+/gu, ' ' )
		.trim();

/**
 * Whether the header is the one our own export writes (further columns may follow).
 *
 * @param {Array<string>} header File header.
 * @param {Array<string>} local  Export header in the site language.
 * @return {boolean} Own export.
 */
export const isOwnExport = ( header, local ) =>
	[ local, EXPORT_HEADERS ].some(
		( names ) =>
			names.length >= EXPORT_HEADERS.length &&
			names
				.slice( 0, EXPORT_HEADERS.length )
				.every( ( n, i ) => n === header[ i ] )
	);

/**
 * @param {Array<string>} header File header.
 * @param {Array<string>} sample Cells of the first row.
 * @param {Array<string>} local  Export header in the site language.
 * @param {Object}        labels Field names as the screen shows them, by field.
 * @return {Array<string>} Field per column; each field at most once.
 */
export function guess( header, sample, local, labels = {} ) {
	const own = isOwnExport( header, local );
	const used = new Set();
	return header.map( ( name, i ) => {
		let field;
		if ( own ) {
			field = EXPORT_FIELDS[ i ];
		} else {
			const p = plain( name );
			const at = local.findIndex( ( n ) => plain( n ) === p );
			field =
				EXPORT_FIELDS[ at ] ||
				FIELDS.find(
					( f ) =>
						NAMES[ f ].includes( p ) ||
						( p && plain( labels[ f ] || '' ) === p )
				);
		}
		// "Start time" of some tools holds the date as well.
		if ( field === 'date' || field === 'start' ) {
			const { date, time } = splitDateTime( sample[ i ] || '' );
			if ( date && /[1-9]/.test( time ) && toTime( time ) ) {
				field = 'datetime';
			}
		}
		if ( ! field || used.has( field ) ) {
			return '';
		}
		used.add( field );
		return field;
	} );
}

/**
 * The needed fields that no column gives, as groups: 'date', 'start', 'service', 'name'.
 *
 * @param {Array<string>} fields Field per column.
 * @return {Array<string>} Missing.
 */
export function missing( fields ) {
	const has = ( f ) => fields.includes( f );
	return [
		! has( 'date' ) && ! has( 'datetime' ) && 'date',
		! has( 'start' ) && ! has( 'datetime' ) && 'start',
		! has( 'service' ) && 'service',
		! has( 'name' ) &&
			! has( 'first_name' ) &&
			! has( 'last_name' ) &&
			'name',
	].filter( Boolean );
}
