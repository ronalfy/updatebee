/**
 * Settings sub-tab: DataViews table of URLs to check around an update.
 */
import {
	DataViews,
	filterSortAndPaginate,
	type Field,
	type View,
} from '@wordpress/dataviews';
import { TextControl } from '@wordpress/components';
import { useCallback, useEffect, useMemo, useState } from '@wordpress/element';
import { __ } from '@wordpress/i18n';
import { Button, Card, Stack } from '@wordpress/ui';
import sendCommand from '../../../utils/SendCommand';
import { DATAVIEWS_STORAGE_KEYS } from '../../../utils/dataviews-view-storage';
import ConfirmDialog from '../../components/ConfirmDialog';
import { ErrorFallback } from '../../components/ErrorBoundary';
import Loader from '../../components/Loader';
import usePersistedDataView from '../../hooks/usePersistedDataView';
import type { SnackbarState, SnackbarType } from '../Tools/ToolsFooter';
import UrlCheckDrawer from './UrlCheckDrawer';
import UrlCheckNoticeCards from './UrlCheckNotices';
import UrlCheckUrlCell from './UrlCheckUrlCell';
import UrlChecksFooter from './UrlChecksFooter';
import { getUrlCheckActions } from './url-check-actions';
import {
	emptyUrlCheckNotices,
	type UrlCheck,
	type UrlCheckDraft,
	type UrlCheckNotices as UrlCheckNoticesState,
	type UrlCheckRow,
} from './url-check-types';

const tableColumnStyles = {
	label: {
		width: '140px',
		maxWidth: '180px',
	},
	enabledLabel: {
		width: '110px',
		maxWidth: '130px',
	},
	requiredPhrase: {
		width: '160px',
		maxWidth: '220px',
	},
	cssSelector: {
		width: '160px',
		maxWidth: '220px',
	},
	statusLabel: {
		width: '120px',
		maxWidth: '140px',
	},
	exactBodyLabel: {
		width: '120px',
		maxWidth: '140px',
	},
	exactSelectedTextLabel: {
		width: '160px',
		maxWidth: '180px',
	},
};

const defaultView: View = {
	type: 'table',
	search: '',
	page: 1,
	perPage: 25,
	titleField: 'url',
	fields: [
		'label',
		'enabledLabel',
		'requiredPhrase',
		'cssSelector',
		'statusLabel',
		'exactBodyLabel',
		'exactSelectedTextLabel',
	],
	sort: {
		field: 'url',
		direction: 'asc',
	},
	layout: {
		density: 'balanced',
		styles: tableColumnStyles,
	},
};

const urlCheckFieldIds = [ 'url', ...( defaultView.fields ?? [] ) ];

type UrlChecksListPayload = {
	checks?: UrlCheck[];
	notices?: UrlCheckNoticesState;
	maxRows?: number;
	message?: string;
	check?: UrlCheck;
	id?: number;
};

type UrlChecksDataViewsProps = {
	searchLabel: string;
	snackbar: SnackbarState;
	onSnackbarClose: () => void;
};

const displayText = ( value: string ): string => {
	return '' === value ? '—' : value;
};

const toRow = ( item: UrlCheck ): UrlCheckRow => ( {
	...item,
	enabledLabel: item.enabled
		? __( 'Enabled', 'updatebee' )
		: __( 'Disabled', 'updatebee' ),
	statusLabel: null === item.statusCode ? '—' : String( item.statusCode ),
	exactBodyLabel: item.exactBody
		? __( 'On', 'updatebee' )
		: __( 'Off', 'updatebee' ),
	exactSelectedTextLabel: item.exactSelectedText
		? __( 'On', 'updatebee' )
		: __( 'Off', 'updatebee' ),
} );

const UrlChecksDataViews = ( props: UrlChecksDataViewsProps ) => {
	const { searchLabel, snackbar, onSnackbarClose } = props;

	return (
		<>
			<Stack
				direction="row"
				align="top"
				justify="space-between"
				className="dataviews__view-actions"
				gap="xs"
			>
				<Stack
					direction="row"
					justify="start"
					gap="sm"
					className="dataviews__search"
				>
					<DataViews.Search label={ searchLabel } />
				</Stack>
				<Stack direction="row" gap="xs" style={ { flexShrink: 0 } }>
					<DataViews.ViewConfig />
				</Stack>
			</Stack>
			<DataViews.Layout />
			<UrlChecksFooter
				snackbar={ snackbar }
				onSnackbarClose={ onSnackbarClose }
			/>
		</>
	);
};

/**
 * URL list, gear drawer, and notice cards.
 */
const UrlChecksMain = () => {
	const [ isLoading, setIsLoading ] = useState( true );
	const [ isError, setIsError ] = useState( false );
	const [ isBusy, setIsBusy ] = useState( false );
	const [ checks, setChecks ] = useState< UrlCheckRow[] >( [] );
	const [ notices, setNotices ] = useState< UrlCheckNoticesState >(
		emptyUrlCheckNotices()
	);
	const [ maxRows, setMaxRows ] = useState( 25 );
	const [ newUrl, setNewUrl ] = useState( '' );
	const [ editing, setEditing ] = useState< UrlCheckRow | null >( null );
	const [ pendingDelete, setPendingDelete ] = useState< UrlCheckRow | null >(
		null
	);
	const [ snackbar, setSnackbar ] = useState< SnackbarState >( {
		isVisible: false,
		message: '',
		type: 'success',
	} );

	const notify = useCallback( ( message: string, type: SnackbarType ) => {
		setSnackbar( {
			isVisible: true,
			message,
			type,
		} );
	}, [] );

	const replaceCheck = useCallback( ( next: UrlCheck ) => {
		const row = toRow( next );
		setChecks( ( current ) => {
			const exists = current.some( ( item ) => item.id === row.id );
			if ( ! exists ) {
				return [ ...current, row ];
			}

			return current.map( ( item ) =>
				item.id === row.id ? row : item
			);
		} );
		setEditing( ( current ) =>
			current && current.id === row.id ? row : current
		);
		return row;
	}, [] );

	useEffect( () => {
		let cancelled = false;
		sendCommand< UrlChecksListPayload >( 'updatebee_get_url_checks', {
			nonce: updatebeeDashboard.urlChecksListNonce,
		} )
			.then( ( response ) => {
				if ( cancelled ) {
					return;
				}
				const payload = response.data.data;
				setChecks( ( payload.checks ?? [] ).map( toRow ) );
				setNotices( payload.notices ?? emptyUrlCheckNotices() );
				if (
					'number' === typeof payload.maxRows &&
					payload.maxRows > 0
				) {
					setMaxRows( payload.maxRows );
				}
			} )
			.catch( () => {
				if ( ! cancelled ) {
					setIsError( true );
				}
			} )
			.finally( () => {
				if ( ! cancelled ) {
					setIsLoading( false );
				}
			} );

		return () => {
			cancelled = true;
		};
	}, [] );

	const { view, onChangeView, onReset } = usePersistedDataView(
		DATAVIEWS_STORAGE_KEYS.urlChecks,
		defaultView,
		urlCheckFieldIds
	);

	const saveUrl = useCallback(
		( item: UrlCheckRow, url: string ) => {
			setIsBusy( true );
			sendCommand< UrlChecksListPayload >(
				'updatebee_update_url_check_url',
				{
					nonce: item.updateUrlNonce,
					id: item.id,
					url,
				}
			)
				.then( ( response ) => {
					if ( response.data.data.check ) {
						replaceCheck( response.data.data.check );
					}
					notify(
						response.data.data.message ??
							__( 'URL saved.', 'updatebee' ),
						'success'
					);
				} )
				.catch( ( error: Error ) => {
					notify(
						error.message ||
							__( 'URL could not be saved.', 'updatebee' ),
						'error'
					);
				} )
				.finally( () => {
					setIsBusy( false );
				} );
		},
		[ notify, replaceCheck ]
	);

	const saveDraft = useCallback(
		( item: UrlCheckRow, draft: UrlCheckDraft ) => {
			setIsBusy( true );
			sendCommand< UrlChecksListPayload >( 'updatebee_update_url_check', {
				nonce: item.gearNonce,
				id: item.id,
				label: draft.label,
				enabled: draft.enabled,
				required_phrase: draft.requiredPhrase,
				css_selector: draft.cssSelector,
				status_code: draft.statusCode,
				exact_body: draft.exactBody,
				exact_selected_text: draft.exactSelectedText,
			} )
				.then( ( response ) => {
					if ( response.data.data.check ) {
						replaceCheck( response.data.data.check );
					}
					setEditing( null );
					notify(
						response.data.data.message ??
							__( 'URL check saved.', 'updatebee' ),
						'success'
					);
				} )
				.catch( ( error: Error ) => {
					notify(
						error.message ||
							__( 'URL check could not be saved.', 'updatebee' ),
						'error'
					);
				} )
				.finally( () => {
					setIsBusy( false );
				} );
		},
		[ notify, replaceCheck ]
	);

	const addUrl = useCallback( () => {
		const url = newUrl.trim();
		if ( '' === url || isBusy || checks.length >= maxRows ) {
			return;
		}

		setIsBusy( true );
		sendCommand< UrlChecksListPayload >( 'updatebee_create_url_check', {
			nonce: updatebeeDashboard.urlChecksCreateNonce,
			url,
		} )
			.then( ( response ) => {
				if ( response.data.data.check ) {
					replaceCheck( response.data.data.check );
				}
				setNewUrl( '' );
				notify(
					response.data.data.message ??
						__( 'URL check added.', 'updatebee' ),
					'success'
				);
			} )
			.catch( ( error: Error ) => {
				notify(
					error.message ||
						__( 'URL check could not be added.', 'updatebee' ),
					'error'
				);
			} )
			.finally( () => {
				setIsBusy( false );
			} );
	}, [ checks.length, isBusy, maxRows, newUrl, notify, replaceCheck ] );

	const confirmDelete = useCallback( () => {
		if ( ! pendingDelete ) {
			return;
		}

		const item = pendingDelete;
		setIsBusy( true );
		sendCommand< UrlChecksListPayload >( 'updatebee_delete_url_check', {
			nonce: item.deleteNonce,
			id: item.id,
		} )
			.then( ( response ) => {
				const deletedId = response.data.data.id ?? item.id;
				setChecks( ( current ) =>
					current.filter( ( check ) => check.id !== deletedId )
				);
				setPendingDelete( null );
				notify(
					response.data.data.message ??
						__( 'URL check deleted.', 'updatebee' ),
					'success'
				);
			} )
			.catch( ( error: Error ) => {
				notify(
					error.message ||
						__( 'URL check could not be deleted.', 'updatebee' ),
					'error'
				);
			} )
			.finally( () => {
				setIsBusy( false );
			} );
	}, [ notify, pendingDelete ] );

	const fields = useMemo< Field< UrlCheckRow >[] >(
		() => [
			{
				id: 'url',
				type: 'text',
				label: __( 'URL', 'updatebee' ),
				enableGlobalSearch: true,
				enableSorting: true,
				render: ( { item } ) => (
					<UrlCheckUrlCell
						item={ item }
						disabled={ isBusy }
						onSave={ saveUrl }
					/>
				),
			},
			{
				id: 'label',
				type: 'text',
				label: __( 'Label', 'updatebee' ),
				enableGlobalSearch: true,
				enableSorting: true,
				render: ( { item } ) => (
					<span
						className="updatebee-url-check-cell"
						title={ item.label }
					>
						{ displayText( item.label ) }
					</span>
				),
			},
			{
				id: 'enabledLabel',
				type: 'text',
				label: __( 'Enabled', 'updatebee' ),
				enableSorting: true,
			},
			{
				id: 'requiredPhrase',
				type: 'text',
				label: __( 'Required phrase', 'updatebee' ),
				enableGlobalSearch: true,
				enableSorting: true,
				render: ( { item } ) => (
					<span
						className="updatebee-url-check-cell"
						title={ item.requiredPhrase }
					>
						{ displayText( item.requiredPhrase ) }
					</span>
				),
			},
			{
				id: 'cssSelector',
				type: 'text',
				label: __( 'CSS selector', 'updatebee' ),
				enableGlobalSearch: true,
				enableSorting: true,
				render: ( { item } ) => (
					<span
						className="updatebee-url-check-cell"
						title={ item.cssSelector }
					>
						{ displayText( item.cssSelector ) }
					</span>
				),
			},
			{
				id: 'statusLabel',
				type: 'text',
				label: __( 'Status', 'updatebee' ),
				enableSorting: true,
			},
			{
				id: 'exactBodyLabel',
				type: 'text',
				label: __( 'Exact body', 'updatebee' ),
				enableSorting: true,
			},
			{
				id: 'exactSelectedTextLabel',
				type: 'text',
				label: __( 'Exact selected text', 'updatebee' ),
				enableSorting: true,
			},
		],
		[ isBusy, saveUrl ]
	);

	const actions = useMemo(
		() =>
			getUrlCheckActions( {
				onEdit: setEditing,
				onDelete: setPendingDelete,
			} ),
		[]
	);

	const searchLabel = __( 'Search URL checks', 'updatebee' );
	const { data: visibleChecks, paginationInfo } = useMemo(
		() => filterSortAndPaginate( checks, view, fields ),
		[ checks, view, fields ]
	);
	const atLimit = checks.length >= maxRows;

	if ( isLoading ) {
		return <Loader />;
	}

	if ( isError ) {
		return (
			<ErrorFallback
				heading={ __( 'URL checks could not be loaded.', 'updatebee' ) }
				message={ __(
					'An unexpected error occurred while loading URL checks. Try again or reload the page.',
					'updatebee'
				) }
			/>
		);
	}

	return (
		<div className="updatebee-url-checks-tab">
			<ConfirmDialog
				isOpen={ null !== pendingDelete }
				title={ __( 'Delete this URL check?', 'updatebee' ) }
				message={ __(
					'The URL is removed from the list. This cannot be undone.',
					'updatebee'
				) }
				confirmLabel={ __( 'Delete URL check', 'updatebee' ) }
				isDestructive={ true }
				onCancel={ () => setPendingDelete( null ) }
				onConfirm={ () => void confirmDelete() }
			/>
			<UrlCheckDrawer
				item={ editing }
				isSaving={ isBusy }
				onClose={ () => setEditing( null ) }
				onSave={ saveDraft }
			/>
			<Card.Root className="updatebee-url-checks-card">
				<Card.Header>
					<Card.Title>{ __( 'URL checks', 'updatebee' ) }</Card.Title>
					<p className="description">
						{ __(
							'Each URL is fetched before maintenance mode starts and again after it clears. A new row starts enabled.',
							'updatebee'
						) }
					</p>
					<div className="updatebee-url-checks-add">
						<TextControl
							label={ __( 'URL', 'updatebee' ) }
							type="url"
							value={ newUrl }
							disabled={ isBusy || atLimit }
							placeholder="https://"
							help={
								atLimit
									? __(
											'URL checks are limited to 25.',
											'updatebee'
										)
									: __(
											'Add the page to check. The same URL is used before and after the update.',
											'updatebee'
										)
							}
							onChange={ setNewUrl }
							onKeyDown={ ( event ) => {
								if ( 'Enter' === event.key ) {
									event.preventDefault();
									addUrl();
								}
							} }
						/>
						<Button
							variant="solid"
							disabled={
								isBusy || atLimit || '' === newUrl.trim()
							}
							onClick={ addUrl }
						>
							{ __( 'Add URL', 'updatebee' ) }
						</Button>
					</div>
				</Card.Header>
				<Card.Content>
					<DataViews
						data={ visibleChecks }
						fields={ fields }
						view={ view }
						onChangeView={ onChangeView }
						onReset={ onReset }
						actions={ actions }
						isLoading={ isBusy }
						paginationInfo={ paginationInfo }
						getItemId={ ( item ) => String( item.id ) }
						defaultLayouts={ {
							table: {
								layout: {
									density: 'balanced',
									styles: tableColumnStyles,
								},
							},
						} }
						empty={
							<p>
								{ 0 === checks.length
									? __(
											'No URLs have been added yet.',
											'updatebee'
										)
									: __(
											'No URL checks match the current search.',
											'updatebee'
										) }
							</p>
						}
					>
						<UrlChecksDataViews
							searchLabel={ searchLabel }
							snackbar={ snackbar }
							onSnackbarClose={ () =>
								setSnackbar( ( current ) => ( {
									...current,
									isVisible: false,
								} ) )
							}
						/>
					</DataViews>
				</Card.Content>
			</Card.Root>
			<UrlCheckNoticeCards
				notices={ notices }
				onChange={ setNotices }
				onNotify={ notify }
			/>
		</div>
	);
};

export default UrlChecksMain;
