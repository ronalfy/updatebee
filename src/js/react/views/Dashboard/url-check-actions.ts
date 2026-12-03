/**
 * DataViews row actions for URL checks.
 */
import type { Action } from '@wordpress/dataviews';
import { __ } from '@wordpress/i18n';
import { cog, trash } from '@wordpress/icons';
import type { UrlCheckRow } from './url-check-types';

type GetUrlCheckActionsArgs = {
	onEdit: ( item: UrlCheckRow ) => void;
	onDelete: ( item: UrlCheckRow ) => void;
};

/**
 * Build the gear and delete actions.
 *
 * @param args Action callbacks.
 */
export const getUrlCheckActions = (
	args: GetUrlCheckActionsArgs
): Action< UrlCheckRow >[] => {
	const { onEdit, onDelete } = args;

	return [
		{
			id: 'edit-url-check',
			label: __( 'Check settings', 'updatebee' ),
			icon: cog,
			supportsBulk: false,
			callback: ( items ) => {
				const item = items[ 0 ];
				if ( item ) {
					onEdit( item );
				}
			},
		},
		{
			id: 'delete-url-check',
			label: __( 'Delete', 'updatebee' ),
			icon: trash,
			supportsBulk: false,
			callback: ( items ) => {
				const item = items[ 0 ];
				if ( item ) {
					onDelete( item );
				}
			},
		},
	];
};
