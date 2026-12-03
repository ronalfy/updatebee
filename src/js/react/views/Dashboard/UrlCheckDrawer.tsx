/**
 * Gear drawer for one URL check.
 */
import { TextControl, ToggleControl } from '@wordpress/components';
import { useEffect, useState } from '@wordpress/element';
import { __ } from '@wordpress/i18n';
import { Button, Drawer } from '@wordpress/ui';
import type { UrlCheckDraft, UrlCheckRow } from './url-check-types';

type UrlCheckDrawerProps = {
	item: UrlCheckRow | null;
	isSaving: boolean;
	onClose: () => void;
	onSave: ( item: UrlCheckRow, draft: UrlCheckDraft ) => void;
};

const draftFromItem = ( item: UrlCheckRow ): UrlCheckDraft => ( {
	url: item.url,
	label: item.label,
	enabled: item.enabled,
	requiredPhrase: item.requiredPhrase,
	cssSelector: item.cssSelector,
	statusCode: null === item.statusCode ? '' : String( item.statusCode ),
	exactBody: item.exactBody,
	exactSelectedText: item.exactSelectedText,
} );

/**
 * Edit one URL check. The table opens this drawer from the URL or the gear.
 *
 * @param props Open row, busy state, and save callback.
 */
const UrlCheckDrawer = ( props: UrlCheckDrawerProps ) => {
	const { item, isSaving, onClose, onSave } = props;
	const [ draft, setDraft ] = useState< UrlCheckDraft | null >( null );

	useEffect( () => {
		setDraft( item ? draftFromItem( item ) : null );
	}, [ item ] );

	const handleOpenChange = ( nextOpen: boolean ) => {
		if ( isSaving ) {
			return;
		}

		if ( ! nextOpen ) {
			onClose();
		}
	};

	return (
		<Drawer.Root
			open={ null !== item }
			onOpenChange={ handleOpenChange }
			swipeDirection="right"
			disablePointerDismissal={ true }
		>
			<Drawer.Popup
				size="medium"
				portal={
					<Drawer.Portal className="updatebee-url-check-drawer-portal" />
				}
			>
				<Drawer.Header>
					<Drawer.Title>
						{ __( 'URL check', 'updatebee' ) }
					</Drawer.Title>
				</Drawer.Header>
				<Drawer.Content>
					<Drawer.Description>
						{ __(
							'Change the URL or the optional checks. Leave an optional field empty to skip it. An empty status accepts any final 2xx response.',
							'updatebee'
						) }
					</Drawer.Description>
					{ draft && (
						<div className="updatebee-url-check-drawer-fields">
							<TextControl
								label={ __( 'URL', 'updatebee' ) }
								type="url"
								value={ draft.url }
								disabled={ isSaving }
								onChange={ ( url ) =>
									setDraft( ( current ) =>
										current ? { ...current, url } : current
									)
								}
							/>
							<TextControl
								label={ __( 'Label (optional)', 'updatebee' ) }
								value={ draft.label }
								disabled={ isSaving }
								onChange={ ( label ) =>
									setDraft( ( current ) =>
										current
											? { ...current, label }
											: current
									)
								}
							/>
							<ToggleControl
								label={ __( 'Enabled', 'updatebee' ) }
								checked={ draft.enabled }
								disabled={ isSaving }
								onChange={ ( enabled ) =>
									setDraft( ( current ) =>
										current
											? { ...current, enabled }
											: current
									)
								}
							/>
							<TextControl
								label={ __(
									'Required phrase (optional)',
									'updatebee'
								) }
								value={ draft.requiredPhrase }
								disabled={ isSaving }
								help={ __(
									'The follow-up is healthy only when this phrase is in the response.',
									'updatebee'
								) }
								onChange={ ( requiredPhrase ) =>
									setDraft( ( current ) =>
										current
											? { ...current, requiredPhrase }
											: current
									)
								}
							/>
							<TextControl
								label={ __(
									'CSS selector (optional)',
									'updatebee'
								) }
								value={ draft.cssSelector }
								disabled={ isSaving }
								help={ __(
									'The follow-up is healthy only when this selector matches at least one element.',
									'updatebee'
								) }
								onChange={ ( cssSelector ) =>
									setDraft( ( current ) =>
										current
											? { ...current, cssSelector }
											: current
									)
								}
							/>
							<TextControl
								label={ __(
									'Status override (optional)',
									'updatebee'
								) }
								value={ draft.statusCode }
								disabled={ isSaving }
								inputMode="numeric"
								help={ __(
									'Leave empty to accept any final 2xx status. Enter a code such as 204 when that is the healthy response.',
									'updatebee'
								) }
								onChange={ ( statusCode ) =>
									setDraft( ( current ) =>
										current
											? { ...current, statusCode }
											: current
									)
								}
							/>
							<ToggleControl
								label={ __(
									'Exact body (optional)',
									'updatebee'
								) }
								help={ __(
									'Require the response body to match the baseline. Leave off for pages that include a nonce or other changing text.',
									'updatebee'
								) }
								checked={ draft.exactBody }
								disabled={ isSaving }
								onChange={ ( exactBody ) =>
									setDraft( ( current ) =>
										current
											? { ...current, exactBody }
											: current
									)
								}
							/>
							<ToggleControl
								label={ __(
									'Exact selected text (optional)',
									'updatebee'
								) }
								help={ __(
									'Require the text inside the CSS selector to match the baseline.',
									'updatebee'
								) }
								checked={ draft.exactSelectedText }
								disabled={ isSaving }
								onChange={ ( exactSelectedText ) =>
									setDraft( ( current ) =>
										current
											? { ...current, exactSelectedText }
											: current
									)
								}
							/>
						</div>
					) }
				</Drawer.Content>
				<Drawer.Footer className="updatebee-url-check-drawer-footer">
					<Drawer.Action variant="outline" disabled={ isSaving }>
						{ __( 'Cancel', 'updatebee' ) }
					</Drawer.Action>
					<Button
						variant="solid"
						disabled={
							isSaving ||
							! item ||
							! draft ||
							'' === draft.url.trim()
						}
						loading={ isSaving }
						loadingAnnouncement={ __(
							'Saving URL check…',
							'updatebee'
						) }
						onClick={ () => {
							if ( item && draft ) {
								onSave( item, draft );
							}
						} }
					>
						{ __( 'Save check', 'updatebee' ) }
					</Button>
				</Drawer.Footer>
			</Drawer.Popup>
		</Drawer.Root>
	);
};

export default UrlCheckDrawer;
