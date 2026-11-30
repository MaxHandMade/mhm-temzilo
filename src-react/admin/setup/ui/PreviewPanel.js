/*
 * "Müşteri … görür" yan paneli (artboard Step2/Step3). Başlığı çağıran verir.
 */
import { useState } from '@wordpress/element';

import { EyeIcon } from './icons';

let seq = 0;

export default function PreviewPanel( { title, children } ) {
	const [ id ] = useState( () => `mhmtemzilo-preview-${ ++seq }` );
	return (
		<aside className="mhmtemzilo-preview" aria-labelledby={ id }>
			<h2 className="mhmtemzilo-preview__title" id={ id }>
				<EyeIcon />
				{ title }
			</h2>
			{ children }
		</aside>
	);
}
