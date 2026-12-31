/**
 * Texts of the CSV import that depend on a value: columns, file errors, why a row is not added.
 */
import { __, _n, sprintf } from '@wordpress/i18n';

import { fullDate } from '../shared/api';
import { MAX_ROWS } from './csv';

export function fieldLabel( field ) {
	return {
		date: __( 'Date', 'mhm-temzilo' ),
		start: __( 'Start time', 'mhm-temzilo' ),
		end: __( 'End time', 'mhm-temzilo' ),
		datetime: __( 'Date and time together', 'mhm-temzilo' ),
		service: __( 'Service', 'mhm-temzilo' ),
		name: __( 'Customer name', 'mhm-temzilo' ),
		first_name: __( 'First name', 'mhm-temzilo' ),
		last_name: __( 'Last name', 'mhm-temzilo' ),
		phone: __( 'Phone', 'mhm-temzilo' ),
		email: __( 'Email', 'mhm-temzilo' ),
		status: __( 'Status', 'mhm-temzilo' ),
	}[ field ];
}

/**
 * @param {Object} error A FileError, or anything else thrown while reading.
 * @return {string} Message.
 */
export function fileError( error ) {
	switch ( error?.code ) {
		case 'excel':
			return __(
				'This is an Excel file. In Excel, use “Save as” and choose CSV, then pick that file here.',
				'mhm-temzilo'
			);
		case 'size':
			return __(
				'The file is larger than 2 MB. Split it into smaller files.',
				'mhm-temzilo'
			);
		case 'rows':
			return sprintf(
				/* translators: 1: rows in the file, 2: most rows in one import. */
				__(
					'The file has %1$d rows. One import takes up to %2$d; split the file.',
					'mhm-temzilo'
				),
				error.value,
				MAX_ROWS
			);
		case 'empty':
			return __( 'The file has no rows.', 'mhm-temzilo' );
		case 'columns':
			return __(
				'No columns were found. The columns must be separated by commas, semicolons or tabs.',
				'mhm-temzilo'
			);
		case 'quote':
			return sprintf(
				/* translators: %d: row number. */
				__(
					'A quotation mark is opened in row %d and never closed. Correct that row and choose the file again.',
					'mhm-temzilo'
				),
				error.value
			);
	}
	return __( 'The file could not be read. Is it a CSV file?', 'mhm-temzilo' );
}

export function missingText( field ) {
	return {
		date: __( 'Choose a column for the date.', 'mhm-temzilo' ),
		start: __( 'Choose a column for the start time.', 'mhm-temzilo' ),
		service: __( 'Choose a column for the service.', 'mhm-temzilo' ),
		name: __( 'Choose a column for the customer name.', 'mhm-temzilo' ),
	}[ field ];
}

/**
 * Why a row is not added.
 *
 * @param {Object} item Row with `reason`.
 * @return {string} Text.
 */
export function reasonText( item ) {
	if ( item.reason === 'longer' ) {
		return sprintf(
			/* translators: 1: minutes in the file, 2: minutes of the service. */
			__( '%1$d min in the file, the service takes %2$d', 'mhm-temzilo' ),
			item.file_minutes,
			item.minutes
		);
	}
	return (
		{
			cells: __( 'The row has too many or too few cells', 'mhm-temzilo' ),
			time: __( 'Date or time could not be read', 'mhm-temzilo' ),
			end: __( 'End time could not be read', 'mhm-temzilo' ),
			name: __( 'Customer name is missing', 'mhm-temzilo' ),
			text: __( 'Name or phone cannot be saved as it is', 'mhm-temzilo' ),
			email: __( 'Email address is not valid', 'mhm-temzilo' ),
			service: __( 'Service cannot be booked', 'mhm-temzilo' ),
			outside: __( 'Outside working hours', 'mhm-temzilo' ),
			closed: __( 'Closed on that day', 'mhm-temzilo' ),
			grid: __( 'Does not start on a quarter hour', 'mhm-temzilo' ),
			taken: __( 'That time is taken', 'mhm-temzilo' ),
			limit: __( 'Row limit of the import reached', 'mhm-temzilo' ),
			past: __( 'In the past', 'mhm-temzilo' ),
			exists: __( 'Already in the calendar', 'mhm-temzilo' ),
			status: __( 'Not imported because of its status', 'mhm-temzilo' ),
			service_off: __( 'Service is not imported', 'mhm-temzilo' ),
		}[ item.reason ] || __( 'Could not be added', 'mhm-temzilo' )
	);
}

/**
 * Day and time of a row in the site's time; as in the file when it could not be read.
 *
 * @param {Object} item       Row.
 * @param {string} item.local Site time from the server, `Y-m-dTH:i`.
 * @param {string} item.when  Text in the file.
 * @return {string} Text.
 */
export const whenText = ( { local, when } ) =>
	local
		? `${ fullDate( local.slice( 0, 10 ), 'short' ) }, ${ local.slice(
				11
			) }`
		: when;

export const rowCount = ( n ) =>
	sprintf(
		/* translators: %d: number of rows. */
		_n( '%d row', '%d rows', n, 'mhm-temzilo' ),
		n
	);
