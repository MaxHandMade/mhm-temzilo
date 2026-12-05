/**
 * Settings (spec §8; no canvas frame, §14: ui-core PageHeader + form in the frames' language): the general
 * cancellation/change policy text, personal-data retention in months, "delete data on uninstall" (off by default) and
 * a link to the WooCommerce email settings, where the appointment emails live (§7).
 *
 * All three values are fields of `mhmappt_rules` (GET|PUT /admin/rules); only these three are sent, so the booking
 * rules saved on the Working hours screen are kept. `uninstall.php` reads `deleteDataOnUninstall` from the same option.
 * The retention clean-up itself is Task 16; this screen only stores the setting.
 */
import { useEffect, useState } from '@wordpress/element';
import { __ } from '@wordpress/i18n';

import Button from '../../../vendor/mhm/ui-core/src-react/components/Button';
import Notice from '../../../vendor/mhm/ui-core/src-react/components/Notice';
import PageHeader from '../../../vendor/mhm/ui-core/src-react/components/PageHeader';
import Widget from '../../../vendor/mhm/ui-core/src-react/components/Widget';

import BookableProducts from './BookableProducts';
import { errorMessage, getRules, pageData, saveRules } from '../shared/api';

const POLICY_MAX = 5000;
const HOURS_MAX = 720;
const RESCHEDULES_MAX = 10;

// "Customer changes" kartı alanları (1.3.0); sunucu yanıtında yoksa anahtar hiç eklenmez, yükte de gönderilmez.
const CHANGE_KEYS = [
	'selfServiceOn',
	'selfCancelOn',
	'cancelCutoffHours',
	'rescheduleCutoffHours',
	'maxCustomerReschedules',
];
const changesFrom = ( r ) => {
	const out = {};
	CHANGE_KEYS.forEach( ( k ) => {
		if ( r[ k ] !== undefined ) {
			out[ k ] = r[ k ];
		}
	} );
	return out;
};
const wholeIn = ( value, max ) => {
	const v = String( value ).trim();
	return /^\d+$/.test( v ) && Number( v ) <= max;
};

export default function App() {
	const data = pageData();
	const [ values, setValues ] = useState( null );
	const [ loadError, setLoadError ] = useState( '' );
	const [ notice, setNotice ] = useState( null );
	const [ saving, setSaving ] = useState( false );

	useEffect( () => {
		let alive = true;
		getRules().then(
			( r ) =>
				alive &&
				setValues( {
					policyText: r.policyText || '',
					retentionMonths: r.retentionMonths,
					deleteDataOnUninstall: !! r.deleteDataOnUninstall,
					...changesFrom( r ),
				} ),
			( e ) => alive && setLoadError( errorMessage( e ) )
		);
		return () => {
			alive = false;
		};
	}, [] );

	const set = ( key, value ) =>
		setValues( ( prev ) => ( { ...prev, [ key ]: value } ) );

	const save = () => {
		const months = String( values.retentionMonths ).trim();
		if (
			! /^\d+$/.test( months ) ||
			Number( months ) < 1 ||
			Number( months ) > 120
		) {
			setNotice( {
				tone: 'danger',
				text: __(
					'Keep personal details for 1 to 120 whole months.',
					'mhm-temzilo'
				),
			} );
			return;
		}
		const changes = {};
		if ( values.cancelCutoffHours !== undefined ) {
			if (
				! wholeIn( values.cancelCutoffHours, HOURS_MAX ) ||
				! wholeIn( values.rescheduleCutoffHours, HOURS_MAX ) ||
				! wholeIn( values.maxCustomerReschedules, RESCHEDULES_MAX )
			) {
				setNotice( {
					tone: 'danger',
					text: __(
						'Hours must be a whole number from 0 to 720, and changes per booking from 0 to 10.',
						'mhm-temzilo'
					),
				} );
				return;
			}
			changes.selfServiceOn = !! values.selfServiceOn;
			changes.selfCancelOn = !! values.selfCancelOn;
			changes.cancelCutoffHours = Number( values.cancelCutoffHours );
			changes.rescheduleCutoffHours = Number(
				values.rescheduleCutoffHours
			);
			changes.maxCustomerReschedules = Number(
				values.maxCustomerReschedules
			);
		}
		setSaving( true );
		saveRules( {
			policyText: values.policyText,
			retentionMonths: Number( months ),
			deleteDataOnUninstall: !! values.deleteDataOnUninstall,
			...changes,
		} )
			.then(
				( r ) => {
					setValues( {
						policyText: r.policyText || '',
						retentionMonths: r.retentionMonths,
						deleteDataOnUninstall: !! r.deleteDataOnUninstall,
						...changesFrom( r ),
					} );
					setNotice( {
						tone: 'success',
						text: __( 'Settings saved.', 'mhm-temzilo' ),
					} );
				},
				( e ) =>
					setNotice( { tone: 'danger', text: errorMessage( e ) } )
			)
			.finally( () => setSaving( false ) );
	};

	const header = (
		<PageHeader level={ 1 } title={ __( 'Settings', 'mhm-temzilo' ) } />
	);

	if ( loadError ) {
		return (
			<div className="mhmtemzilo-settings">
				{ header }
				<Notice tone="danger">{ loadError }</Notice>
			</div>
		);
	}
	if ( ! values ) {
		return (
			<div className="mhmtemzilo-settings">
				{ header }
				<p className="mhmtemzilo-muted">
					{ __( 'Loading…', 'mhm-temzilo' ) }
				</p>
			</div>
		);
	}

	return (
		<div className="mhmtemzilo-settings">
			{ header }
			<BookableProducts />
			{ notice && (
				<Notice
					tone={ notice.tone }
					onDismiss={ () => setNotice( null ) }
					dismissLabel={ __( 'Dismiss this notice.', 'mhm-temzilo' ) }
				>
					{ notice.text }
				</Notice>
			) }

			<Widget level={ 2 } title={ __( 'Policy', 'mhm-temzilo' ) }>
				<p className="mhmtemzilo-field">
					<label htmlFor="mhmtemzilo-policy">
						{ __(
							'Cancellation and change policy',
							'mhm-temzilo'
						) }
					</label>
					<textarea
						id="mhmtemzilo-policy"
						rows="5"
						maxLength={ POLICY_MAX }
						aria-describedby="mhmtemzilo-policy-help"
						value={ values.policyText }
						onChange={ ( e ) =>
							set( 'policyText', e.target.value )
						}
					/>
					<span
						id="mhmtemzilo-policy-help"
						className="mhmtemzilo-rule__help"
					>
						{ __(
							'Shown to the customer under the time picker and with the appointment on the order page. Leave it empty to show nothing. A product can replace it with its own text.',
							'mhm-temzilo'
						) }
					</span>
				</p>
			</Widget>

			<Widget
				level={ 2 }
				title={ __( 'Customer changes', 'mhm-temzilo' ) }
			>
				<p className="mhmtemzilo-check">
					<input
						id="mhmtemzilo-selfservice"
						type="checkbox"
						checked={ !! values.selfServiceOn }
						aria-describedby="mhmtemzilo-selfservice-help"
						onChange={ ( e ) =>
							set( 'selfServiceOn', e.target.checked )
						}
					/>
					<label htmlFor="mhmtemzilo-selfservice">
						{ __(
							'Let customers change or cancel their booking online',
							'mhm-temzilo'
						) }
					</label>
				</p>
				<p
					id="mhmtemzilo-selfservice-help"
					className="mhmtemzilo-rule__help"
				>
					{ __(
						'Customers get a private link in their emails and on the order page. A service can override this on its Temzilo tab.',
						'mhm-temzilo'
					) }
				</p>
				{ values.selfServiceOn && (
					<>
						{ ! data.manageLinkEmailEnabled && (
							<Notice tone="warning">
								{ __(
									'The email “Link to change or cancel a booking” is switched off, so customers cannot get their link.',
									'mhm-temzilo'
								) }{ ' ' }
								<a href={ data.emailSettingsUrl || '' }>
									{ __( 'Email settings', 'mhm-temzilo' ) }
								</a>
							</Notice>
						) }
						<p className="mhmtemzilo-check">
							<input
								id="mhmtemzilo-selfcancel"
								type="checkbox"
								checked={ !! values.selfCancelOn }
								onChange={ ( e ) =>
									set( 'selfCancelOn', e.target.checked )
								}
							/>
							<label htmlFor="mhmtemzilo-selfcancel">
								{ __(
									'Allow cancelling online',
									'mhm-temzilo'
								) }
							</label>
						</p>
						<div className="mhmtemzilo-rule">
							<label
								className="mhmtemzilo-rule__label"
								htmlFor="mhmtemzilo-cancel-cutoff"
							>
								{ __(
									'Cancel up to hours before the appointment',
									'mhm-temzilo'
								) }
							</label>
							<div className="mhmtemzilo-rule__control">
								<input
									id="mhmtemzilo-cancel-cutoff"
									type="number"
									inputMode="numeric"
									min="0"
									max={ HOURS_MAX }
									aria-describedby="mhmtemzilo-cutoff-help"
									value={ values.cancelCutoffHours }
									onChange={ ( e ) =>
										set(
											'cancelCutoffHours',
											e.target.value
										)
									}
								/>
								<span className="mhmtemzilo-muted">
									{ __( 'hours', 'mhm-temzilo' ) }
								</span>
							</div>
						</div>
						<div className="mhmtemzilo-rule">
							<label
								className="mhmtemzilo-rule__label"
								htmlFor="mhmtemzilo-reschedule-cutoff"
							>
								{ __(
									'Change time up to hours before the appointment',
									'mhm-temzilo'
								) }
							</label>
							<div className="mhmtemzilo-rule__control">
								<input
									id="mhmtemzilo-reschedule-cutoff"
									type="number"
									inputMode="numeric"
									min="0"
									max={ HOURS_MAX }
									aria-describedby="mhmtemzilo-cutoff-help"
									value={ values.rescheduleCutoffHours }
									onChange={ ( e ) =>
										set(
											'rescheduleCutoffHours',
											e.target.value
										)
									}
								/>
								<span className="mhmtemzilo-muted">
									{ __( 'hours', 'mhm-temzilo' ) }
								</span>
							</div>
							<p
								id="mhmtemzilo-cutoff-help"
								className="mhmtemzilo-rule__help"
							>
								{ __(
									'For example, with 24 hours a customer can still change a 10:00 appointment until 10:00 the day before. 0 means any time before it starts.',
									'mhm-temzilo'
								) }
							</p>
						</div>
						<div className="mhmtemzilo-rule">
							<label
								className="mhmtemzilo-rule__label"
								htmlFor="mhmtemzilo-max-resched"
							>
								{ __( 'Changes per booking', 'mhm-temzilo' ) }
							</label>
							<div className="mhmtemzilo-rule__control">
								<input
									id="mhmtemzilo-max-resched"
									type="number"
									inputMode="numeric"
									min="0"
									max={ RESCHEDULES_MAX }
									aria-describedby="mhmtemzilo-max-resched-help"
									value={ values.maxCustomerReschedules }
									onChange={ ( e ) =>
										set(
											'maxCustomerReschedules',
											e.target.value
										)
									}
								/>
							</div>
							<p
								id="mhmtemzilo-max-resched-help"
								className="mhmtemzilo-rule__help"
							>
								{ __(
									'0 = customers can only cancel',
									'mhm-temzilo'
								) }
							</p>
						</div>
						<p className="mhmtemzilo-muted">
							{ __(
								'Cancelling here does not refund the order. Refund in WooCommerce if needed.',
								'mhm-temzilo'
							) }
						</p>
					</>
				) }
			</Widget>

			<Widget level={ 2 } title={ __( 'Personal data', 'mhm-temzilo' ) }>
				<div className="mhmtemzilo-rule">
					<label
						className="mhmtemzilo-rule__label"
						htmlFor="mhmtemzilo-retention"
					>
						{ __( 'Keep personal details for', 'mhm-temzilo' ) }
					</label>
					<div className="mhmtemzilo-rule__control">
						<input
							id="mhmtemzilo-retention"
							type="number"
							inputMode="numeric"
							min="1"
							max="120"
							aria-describedby="mhmtemzilo-retention-help"
							value={ values.retentionMonths }
							onChange={ ( e ) =>
								set( 'retentionMonths', e.target.value )
							}
						/>
						<span className="mhmtemzilo-muted">
							{ __( 'months', 'mhm-temzilo' ) }
						</span>
					</div>
					<p
						id="mhmtemzilo-retention-help"
						className="mhmtemzilo-rule__help"
					>
						{ __(
							'After this, the name, email and phone of past appointments are anonymised. The appointment record (date, service, status) stays for statistics.',
							'mhm-temzilo'
						) }
					</p>
				</div>
				<p className="mhmtemzilo-check">
					<input
						id="mhmtemzilo-wipe"
						type="checkbox"
						checked={ values.deleteDataOnUninstall }
						aria-describedby="mhmtemzilo-wipe-help"
						onChange={ ( e ) =>
							set( 'deleteDataOnUninstall', e.target.checked )
						}
					/>
					<label htmlFor="mhmtemzilo-wipe">
						{ __(
							'Delete all Temzilo data when the plugin is deleted',
							'mhm-temzilo'
						) }
					</label>
				</p>
				<p id="mhmtemzilo-wipe-help" className="mhmtemzilo-rule__help">
					{ __(
						'Off by default: deleting the plugin keeps appointments, working hours and settings. When on, deleting the plugin removes them for good. WooCommerce orders are never touched.',
						'mhm-temzilo'
					) }
				</p>
			</Widget>

			<Widget level={ 2 } title={ __( 'Emails', 'mhm-temzilo' ) }>
				<p>
					{ __(
						'Appointment emails are WooCommerce emails: turn each one on or off and edit its subject and text in the WooCommerce email settings.',
						'mhm-temzilo'
					) }
				</p>
				<Button
					variant="secondary"
					href={ data.emailSettingsUrl || '' }
				>
					{ __( 'Open WooCommerce email settings', 'mhm-temzilo' ) }
				</Button>
			</Widget>

			<div className="mhmtemzilo-schedule__footer">
				<Button
					variant="primary"
					onClick={ save }
					disabled={ saving }
					aria-busy={ saving ? 'true' : undefined }
				>
					{ __( 'Save settings', 'mhm-temzilo' ) }
				</Button>
			</div>
		</div>
	);
}
