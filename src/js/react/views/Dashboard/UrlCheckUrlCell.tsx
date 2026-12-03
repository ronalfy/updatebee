/**
 * Inline URL editor for one URL check row.
 */
import { TextControl } from '@wordpress/components';
import { useEffect, useState } from '@wordpress/element';
import { __ } from '@wordpress/i18n';
import type { UrlCheckRow } from './url-check-types';

type UrlCheckUrlCellProps = {
	item: UrlCheckRow;
	disabled: boolean;
	onSave: ( item: UrlCheckRow, url: string ) => void;
};

/**
 * Save the URL when the field blurs or the user presses Enter.
 *
 * @param props Row, busy state, and save callback.
 */
const UrlCheckUrlCell = ( props: UrlCheckUrlCellProps ) => {
	const { item, disabled, onSave } = props;
	const [ value, setValue ] = useState( item.url );

	useEffect( () => {
		setValue( item.url );
	}, [ item.url ] );

	const commit = () => {
		const next = value.trim();
		if ( next === item.url ) {
			setValue( item.url );
			return;
		}

		onSave( item, next );
	};

	return (
		<TextControl
			className="updatebee-url-check-url-cell"
			label={ __( 'URL', 'updatebee' ) }
			hideLabelFromVision
			value={ value }
			disabled={ disabled }
			onChange={ setValue }
			onBlur={ commit }
			onMouseDown={ ( event ) => event.stopPropagation() }
			onClick={ ( event ) => event.stopPropagation() }
			onKeyDown={ ( event ) => {
				if ( 'Enter' === event.key ) {
					event.preventDefault();
					commit();
				}
			} }
		/>
	);
};

export default UrlCheckUrlCell;
