/*
 * Denetim satırı (artboard Step4 / Checklist). Durum asla yalnız renkle verilmez: görünür metin rozeti var.
 * Durum → kit ton adı: ok→success, warn→warning, todo→info, optional→neutral.
 */
import { __, _x } from '@wordpress/i18n';

import { AlertIcon, CheckIcon, DashIcon } from './icons';

const tones = {
	ok: 'success',
	warn: 'warning',
	todo: 'info',
	optional: 'neutral',
};

export default function CheckRow( { state, title, detail, children } ) {
	const labels = {
		ok: _x( 'Done', 'check state', 'mhm-temzilo' ),
		todo: __( 'To do', 'mhm-temzilo' ),
		warn: __( 'Check', 'mhm-temzilo' ),
		optional: __( 'Optional', 'mhm-temzilo' ),
	};
	const icons = {
		ok: <CheckIcon size={ 16 } />,
		warn: <AlertIcon />,
		todo: null,
		optional: <DashIcon />,
	};
	return (
		<li
			className={ `mhmtemzilo-check-row mhmtemzilo-check-row--${ tones[ state ] }` }
		>
			<span className="mhmtemzilo-check-row__icon" aria-hidden="true">
				{ icons[ state ] }
			</span>
			<div className="mhmtemzilo-check-row__body">
				<div className="mhmtemzilo-check-row__title">{ title }</div>
				{ detail && (
					<div className="mhmtemzilo-check-row__detail">
						{ detail }
					</div>
				) }
				{ children && (
					<div className="mhmtemzilo-check-row__actions">
						{ children }
					</div>
				) }
			</div>
			<span className="mhmtemzilo-check-row__state">
				{ labels[ state ] }
			</span>
		</li>
	);
}
