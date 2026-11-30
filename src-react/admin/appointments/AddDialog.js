/**
 * "+ Add appointment" (spec §8): service, a free slot from the admin grid, customer name/phone/e-mail, optional
 * confirmation e-mail. No order is created (`payment_state=manual`). ui-core has no modal → @wordpress/components Modal.
 */
import { Modal } from '@wordpress/components';
import { useState } from '@wordpress/element';
import { __, sprintf } from '@wordpress/i18n';

import Notice from '../../../vendor/mhm/ui-core/src-react/components/Notice';
import { createAppointment, dayLabels, errorMessage } from '../shared/api';
import SlotPicker from '../shared/SlotPicker';

export default function AddDialog( { products, today, onClose, onAdded } ) {
	const [ product, setProduct ] = useState(
		products.length ? String( products[ 0 ].id ) : ''
	);
	const [ slot, setSlot ] = useState( null );
	const [ name, setName ] = useState( '' );
	const [ phone, setPhone ] = useState( '' );
	const [ email, setEmail ] = useState( '' );
	const [ notify, setNotify ] = useState( true );
	const [ error, setError ] = useState( '' );
	const [ busy, setBusy ] = useState( false );
	const [ refreshKey, setRefreshKey ] = useState( 0 );

	const submit = ( event ) => {
		event.preventDefault();
		if ( busy ) {
			return;
		}
		if ( ! product ) {
			setError( __( 'Choose a service.', 'mhm-temzilo' ) );
			return;
		}
		if ( ! slot ) {
			setError( __( 'Pick a time.', 'mhm-temzilo' ) );
			return;
		}
		if ( name.trim() === '' ) {
			setError( __( 'Enter the customer name.', 'mhm-temzilo' ) );
			return;
		}
		setError( '' );
		setBusy( true );
		createAppointment( {
			productId: product,
			slot: slot.start,
			name,
			phone,
			email,
			notify,
		} ).then(
			( appt ) => {
				setBusy( false );
				onAdded( appt );
			},
			( e ) => {
				setBusy( false );
				setError( errorMessage( e ) );
				if ( e && e.code === 'mhmtemzilo_slot_taken' ) {
					setSlot( null );
					setRefreshKey( ( k ) => k + 1 );
				}
			}
		);
	};

	return (
		<Modal
			title={ __( 'Add appointment', 'mhm-temzilo' ) }
			onRequestClose={ onClose }
			className="mhmtemzilo-add-dialog"
			size="medium"
		>
			<form onSubmit={ submit } noValidate>
				{ error && <Notice tone="danger">{ error }</Notice> }
				<p className="mhmtemzilo-field">
					<label htmlFor="mhmtemzilo-add-product">
						{ __( 'Service', 'mhm-temzilo' ) }
					</label>
					<select
						id="mhmtemzilo-add-product"
						value={ product }
						onChange={ ( e ) => {
							setProduct( e.target.value );
							setSlot( null );
						} }
					>
						{ products.length === 0 && (
							<option value="">
								{ __( 'No bookable service', 'mhm-temzilo' ) }
							</option>
						) }
						{ products.map( ( p ) => (
							<option key={ p.id } value={ String( p.id ) }>
								{ p.name }
							</option>
						) ) }
					</select>
				</p>
				<SlotPicker
					product={ Number( product ) || 0 }
					today={ today }
					value={ slot }
					onChange={ setSlot }
					refreshKey={ refreshKey }
				/>
				<div className="mhmtemzilo-add-dialog__fields">
					<p className="mhmtemzilo-field">
						<label htmlFor="mhmtemzilo-add-name">
							{ __( 'Customer name', 'mhm-temzilo' ) }{ ' ' }
							<span aria-hidden="true">*</span>
						</label>
						<input
							id="mhmtemzilo-add-name"
							type="text"
							required
							aria-required="true"
							maxLength={ 190 }
							value={ name }
							onChange={ ( e ) => setName( e.target.value ) }
						/>
					</p>
					<p className="mhmtemzilo-field">
						<label htmlFor="mhmtemzilo-add-phone">
							{ __( 'Phone', 'mhm-temzilo' ) }
						</label>
						<input
							id="mhmtemzilo-add-phone"
							type="tel"
							maxLength={ 60 }
							value={ phone }
							onChange={ ( e ) => setPhone( e.target.value ) }
						/>
					</p>
					<p className="mhmtemzilo-field">
						<label htmlFor="mhmtemzilo-add-email">
							{ __( 'Email', 'mhm-temzilo' ) }
						</label>
						<input
							id="mhmtemzilo-add-email"
							type="email"
							maxLength={ 190 }
							value={ email }
							onChange={ ( e ) => setEmail( e.target.value ) }
						/>
					</p>
				</div>
				<p className="mhmtemzilo-check">
					<input
						id="mhmtemzilo-add-notify"
						type="checkbox"
						checked={ notify }
						onChange={ ( e ) => setNotify( e.target.checked ) }
					/>
					<label htmlFor="mhmtemzilo-add-notify">
						{ __(
							'Email the confirmation to the customer (when an email is given)',
							'mhm-temzilo'
						) }
					</label>
				</p>
				<div className="mhmtemzilo-add-dialog__footer">
					<span>
						{ slot
							? sprintf(
									/* translators: 1: day, 2: time. */
									__( 'Chosen: %1$s, %2$s', 'mhm-temzilo' ),
									dayLabels( slot.day ).long,
									slot.label
							  )
							: __( 'No time chosen yet.', 'mhm-temzilo' ) }
					</span>
					<button
						type="submit"
						className="button button-primary"
						aria-disabled={ busy ? 'true' : undefined }
					>
						{ busy
							? __( 'Adding…', 'mhm-temzilo' )
							: __( 'Add appointment', 'mhm-temzilo' ) }
					</button>
				</div>
			</form>
		</Modal>
	);
}
