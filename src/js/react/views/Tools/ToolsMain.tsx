/**
 * Tools maintenance actions (force updates, trigger cron, refresh updates).
 */
import { useCallback, useEffect, useRef, useState } from '@wordpress/element';
import { __, sprintf } from '@wordpress/i18n';
import { Button, Card, useEnableWpCompatOverlaySlot } from '@wordpress/ui';
import axios from 'axios';
import type { ChangeEvent } from 'react';
import ForceUpdatesModal from '../../components/ForceUpdatesModal';
import { removeHaltBanner } from '../../../halt-banner';
import sendCommand, {
	getWpAjaxErrorMessage,
	type SendCommandData,
} from '../../../utils/SendCommand';
import ToolsFooter, {
	type SnackbarState,
	type SnackbarType,
} from './ToolsFooter';
import ToolsHideImporterModal from './ToolsHideImporterModal';
import ToolsMigrateModal from './ToolsMigrateModal';
import ToolsPolicyPreviewModal, {
	type PolicyChoices,
	type PolicyPreview,
	type PolicySummary,
} from './ToolsPolicyPreviewModal';

type ToolsAction =
	| 'forceUpdates'
	| 'triggerCron'
	| 'refreshUpdates'
	| 'migrateEum'
	| 'hideEum'
	| 'migrateCau'
	| 'hideCau'
	| 'hideWizard'
	| 'importSettings'
	| 'setHalt'
	| 'clearHalt'
	| 'previewPolicy'
	| 'applyPolicy';

type HaltState = {
	active: boolean;
	expires_at: number;
	expires_label: string;
};

type HaltPayload = {
	message: string;
	halt?: HaltState;
};

const getHaltPresets = (): Array< { value: string; label: string } > => [
	{ value: '1-hour', label: __( '1 hour', 'updatebee' ) },
	{ value: '6-hours', label: __( '6 hours', 'updatebee' ) },
	{ value: '12-hours', label: __( '12 hours', 'updatebee' ) },
	{ value: '1-day', label: __( '1 day', 'updatebee' ) },
	{ value: '3-days', label: __( '3 days', 'updatebee' ) },
	{ value: '7-days', label: __( '7 days', 'updatebee' ) },
	{ value: 'custom', label: __( 'Custom end time', 'updatebee' ) },
];

type ImporterKey = 'eum' | 'cau';

type ToolsMessagePayload = {
	message: string;
	status?: 'completed' | 'no_updates' | 'blocked' | 'running';
};

const getMigrateDescriptions = (): Record< ImporterKey, string > => ( {
	eum: sprintf(
		/* translators: %s: Plugin name. */
		__(
			'This will overwrite overlapping %s settings with values from Easy Updates Manager.',
			'updatebee'
		),
		updatebeeTools.pluginName
	),
	cau: sprintf(
		/* translators: %s: Plugin name. */
		__(
			'This will overwrite overlapping %s settings with values from Companion Auto Update.',
			'updatebee'
		),
		updatebeeTools.pluginName
	),
} );

const getHideDescriptions = (): Record< ImporterKey, string > => ( {
	eum: sprintf(
		/* translators: %s: Plugin name. */
		__(
			"After you hide this, Easy Updates Manager settings can only be imported again if you reset %s's import options.",
			'updatebee'
		),
		updatebeeTools.pluginName
	),
	cau: sprintf(
		/* translators: %s: Plugin name. */
		__(
			"After you hide this, Companion Auto Update settings can only be imported again if you reset %s's import options.",
			'updatebee'
		),
		updatebeeTools.pluginName
	),
} );

const MAX_SETTINGS_FILE_BYTES = 1048576;

/**
 * Longest delay setTimeout can schedule. A halt may last 30 days, so longer
 * waits are chained until the end time is reached.
 */
const MAX_HALT_TIMER_MS = 2147483647;

const inactiveHalt = (): HaltState => ( {
	active: false,
	expires_at: 0,
	expires_label: '',
} );

/**
 * Fresh preview returned when the site changed after the last preview.
 *
 * @param data Ajax error data.
 */
const policyPreviewFromError = ( data: unknown ): PolicyPreview | null => {
	if ( ! data || 'object' !== typeof data || ! ( 'preview' in data ) ) {
		return null;
	}

	const preview = data.preview;
	if (
		! preview ||
		'object' !== typeof preview ||
		! ( 'revision' in preview ) ||
		'string' !== typeof preview.revision
	) {
		return null;
	}

	return preview as PolicyPreview;
};

const ToolsMain = () => {
	useEnableWpCompatOverlaySlot();
	const [ activeAction, setActiveAction ] = useState< ToolsAction | null >(
		null
	);
	const [ snackbar, setSnackbar ] = useState< SnackbarState >( {
		isVisible: false,
		message: '',
		type: 'success',
	} );
	const [ migrateTarget, setMigrateTarget ] = useState< ImporterKey | null >(
		null
	);
	const [ hideTarget, setHideTarget ] = useState< ImporterKey | null >(
		null
	);
	const [ hideWizardOpen, setHideWizardOpen ] = useState( false );
	const [ showEumImporter, setShowEumImporter ] = useState(
		updatebeeTools.eumDetected
	);
	const [ showCauImporter, setShowCauImporter ] = useState(
		updatebeeTools.cauDetected
	);
	const [ showSetupWizard, setShowSetupWizard ] = useState(
		updatebeeTools.showSetupWizard
	);
	const [ importFile, setImportFile ] = useState< File | null >( null );
	const [ forceUpdatesOpen, setForceUpdatesOpen ] = useState( false );
	const [ halt, setHalt ] = useState< HaltState >(
		updatebeeTools.updatesHalt
	);
	const [ haltPreset, setHaltPreset ] = useState( '1-hour' );
	const [ haltEndsAt, setHaltEndsAt ] = useState( '' );
	const [ policyPreview, setPolicyPreview ] =
		useState< PolicyPreview | null >( null );
	const [ policySummary, setPolicySummary ] =
		useState< PolicySummary | null >( null );
	const [ policyFile, setPolicyFile ] = useState< File | null >( null );
	const fileInputRef = useRef< HTMLInputElement >( null );
	const policyFileInputRef = useRef< HTMLInputElement >( null );

	const isBusy = null !== activeAction;
	const isMigrating =
		'migrateEum' === activeAction || 'migrateCau' === activeAction;
	const isHiding =
		'hideEum' === activeAction ||
		'hideCau' === activeAction ||
		'hideWizard' === activeAction;

	const handleSnackbarClose = useCallback( () => {
		setSnackbar( ( current ) => ( {
			...current,
			isVisible: false,
		} ) );
	}, [] );

	/**
	 * Show a snackbar notice.
	 *
	 * @param message Notice text.
	 * @param type    Notice type.
	 */
	const showSnackbar = useCallback(
		( message: string, type: SnackbarType ) => {
			setSnackbar( {
				isVisible: true,
				message,
				type,
			} );
		},
		[]
	);

	/**
	 * Run a tools Ajax action.
	 *
	 * @param action       Admin-ajax action name.
	 * @param nonce        Request nonce.
	 * @param actionKey    Local loading state key.
	 * @param errorMessage Fallback error notice.
	 * @return True when the request succeeds.
	 */
	const runToolAction = useCallback(
		(
			action: string,
			nonce: string,
			actionKey: ToolsAction,
			errorMessage: string,
			data: SendCommandData = {}
		): Promise< boolean > => {
			if ( isBusy ) {
				return Promise.resolve( false );
			}

			setActiveAction( actionKey );

			return sendCommand< ToolsMessagePayload >( action, {
				nonce,
				...data,
			} )
				.then( ( response ) => {
					const message =
						response.data.data?.message ||
						__( 'Action completed.', 'updatebee' );
					const status = response.data.data?.status;
					let type: SnackbarType = 'success';
					if ( 'blocked' === status || 'running' === status ) {
						type = 'warning';
					} else if ( 'no_updates' === status ) {
						type = 'info';
					}
					showSnackbar( message, type );
					return true;
				} )
				.catch( () => {
					showSnackbar( errorMessage, 'error' );
					return false;
				} )
				.finally( () => {
					setActiveAction( null );
				} );
		},
		[ isBusy, showSnackbar ]
	);

	/**
	 * Close the migration confirmation modal.
	 */
	const handleCloseMigrateModal = useCallback( () => {
		if ( isMigrating ) {
			return;
		}

		setMigrateTarget( null );
	}, [ isMigrating ] );

	/**
	 * Close the hide-importer confirmation modal.
	 */
	const handleCloseHideImporterModal = useCallback( () => {
		if ( isHiding ) {
			return;
		}

		setHideTarget( null );
	}, [ isHiding ] );

	/**
	 * Close the hide-wizard confirmation modal.
	 */
	const handleCloseHideWizardModal = useCallback( () => {
		if ( isHiding ) {
			return;
		}

		setHideWizardOpen( false );
	}, [ isHiding ] );

	/**
	 * Open the force-updates confirmation modal.
	 */
	const handleOpenForceUpdates = () => {
		if ( isBusy ) {
			return;
		}

		setForceUpdatesOpen( true );
	};

	/**
	 * Close the force-updates confirmation modal.
	 */
	const handleCloseForceUpdates = useCallback( () => {
		setForceUpdatesOpen( false );
	}, [] );

	/**
	 * Run force updates after confirmation.
	 *
	 * @param skipDelay                      Whether this run should ignore the update delay.
	 * @param ignoreAutomaticUpdaterDisabled Whether to ignore the updater constant for this run.
	 */
	const handleConfirmForceUpdates = (
		skipDelay: boolean,
		ignoreAutomaticUpdaterDisabled: boolean
	) => {
		setForceUpdatesOpen( false );
		runToolAction(
			'updatebee_force_updates',
			updatebeeTools.forceUpdatesNonce,
			'forceUpdates',
			__( 'Force updates could not be completed.', 'updatebee' ),
			{
				...( skipDelay ? { skip_delay: true } : {} ),
				...( ignoreAutomaticUpdaterDisabled
					? { ignore_automatic_updater_disabled: true }
					: {} ),
			}
		);
	};

	const handleTriggerCron = () => {
		runToolAction(
			'updatebee_trigger_update_cron',
			updatebeeTools.triggerCronNonce,
			'triggerCron',
			__( 'Update cron could not be triggered.', 'updatebee' )
		);
	};

	const handleRefreshUpdates = () => {
		runToolAction(
			'updatebee_refresh_updates',
			updatebeeTools.refreshUpdatesNonce,
			'refreshUpdates',
			__( 'Updates could not be refreshed.', 'updatebee' )
		);
	};

	const applyHalt = useCallback( ( next: HaltState | undefined ) => {
		if ( ! next || 'boolean' !== typeof next.active ) {
			return;
		}

		setHalt( {
			active: next.active,
			expires_at: Number( next.expires_at ) || 0,
			expires_label:
				'string' === typeof next.expires_label
					? next.expires_label
					: '',
		} );
		if ( ! next.active ) {
			removeHaltBanner();
		}
	}, [] );

	/**
	 * Drop a halt once its end time has passed.
	 *
	 * A newer set or clear response is left in place when its end time is
	 * still ahead, or when the halt is already inactive.
	 */
	const expireHaltIfReached = useCallback( () => {
		setHalt( ( current ) => {
			if (
				! current.active ||
				current.expires_at <= 0 ||
				current.expires_at * 1000 > Date.now()
			) {
				return current;
			}

			return inactiveHalt();
		} );
	}, [] );

	useEffect( () => {
		if ( ! halt.active || halt.expires_at <= 0 ) {
			return;
		}

		let timer = 0;
		const schedule = () => {
			const remaining = halt.expires_at * 1000 - Date.now();
			if ( remaining <= 0 ) {
				expireHaltIfReached();
				return;
			}

			timer = window.setTimeout(
				schedule,
				Math.min( remaining, MAX_HALT_TIMER_MS )
			);
		};
		const onFocus = () => {
			expireHaltIfReached();
		};
		const onVisible = () => {
			if ( 'visible' === document.visibilityState ) {
				expireHaltIfReached();
			}
		};

		schedule();
		window.addEventListener( 'focus', onFocus );
		document.addEventListener( 'visibilitychange', onVisible );

		return () => {
			window.clearTimeout( timer );
			window.removeEventListener( 'focus', onFocus );
			document.removeEventListener( 'visibilitychange', onVisible );
		};
	}, [ expireHaltIfReached, halt.active, halt.expires_at ] );

	const handleSetHalt = () => {
		if ( isBusy ) {
			return;
		}

		if ( 'custom' === haltPreset && '' === haltEndsAt ) {
			showSnackbar(
				__(
					'Choose an end time within the next 30 days.',
					'updatebee'
				),
				'error'
			);
			return;
		}

		setActiveAction( 'setHalt' );
		sendCommand< HaltPayload >( 'updatebee_set_updates_halt', {
			nonce: updatebeeTools.setUpdatesHaltNonce,
			preset: haltPreset,
			...( 'custom' === haltPreset ? { ends_at: haltEndsAt } : {} ),
		} )
			.then( ( response ) => {
				applyHalt( response.data.data?.halt );
				showSnackbar(
					response.data.data?.message ||
						__( 'Updates are halted.', 'updatebee' ),
					'success'
				);
			} )
			.catch( ( error: Error ) => {
				showSnackbar(
					error.message ||
						__( 'Updates could not be halted.', 'updatebee' ),
					'error'
				);
			} )
			.finally( () => {
				setActiveAction( null );
			} );
	};

	const handleClearHalt = () => {
		if ( isBusy ) {
			return;
		}

		setActiveAction( 'clearHalt' );
		sendCommand< HaltPayload >( 'updatebee_clear_updates_halt', {
			nonce: updatebeeTools.clearUpdatesHaltNonce,
		} )
			.then( ( response ) => {
				applyHalt( response.data.data?.halt );
				showSnackbar(
					response.data.data?.message ||
						__( 'Updates are back on.', 'updatebee' ),
					'success'
				);
			} )
			.catch( ( error: Error ) => {
				showSnackbar(
					error.message ||
						__(
							'Updates could not be turned back on.',
							'updatebee'
						),
					'error'
				);
			} )
			.finally( () => {
				setActiveAction( null );
			} );
	};

	/**
	 * Open the migration confirmation modal for one importer.
	 *
	 * @param importer Importer card that was clicked.
	 */
	const handleMigrate = ( importer: ImporterKey ) => {
		if ( isBusy ) {
			return;
		}

		setMigrateTarget( importer );
	};

	/**
	 * Import settings after confirmation.
	 *
	 * @return True when the request succeeds.
	 */
	const handleConfirmMigrate = useCallback( (): Promise< boolean > => {
		if ( 'cau' === migrateTarget ) {
			return runToolAction(
				'updatebee_migrate_cau',
				updatebeeTools.migrateCauNonce,
				'migrateCau',
				__( 'Migration could not be completed.', 'updatebee' )
			);
		}

		return runToolAction(
			'updatebee_migrate_eum',
			updatebeeTools.migrateEumNonce,
			'migrateEum',
			__( 'Migration could not be completed.', 'updatebee' )
		);
	}, [ migrateTarget, runToolAction ] );

	/**
	 * Open the hide-importer confirmation modal.
	 *
	 * @param importer Importer card that was clicked.
	 */
	const handleHideImporter = ( importer: ImporterKey ) => {
		if ( isBusy ) {
			return;
		}

		setHideTarget( importer );
	};

	/**
	 * Persist the hide-importer flag after confirmation.
	 *
	 * @return True when the request succeeds.
	 */
	const handleConfirmHideImporter = useCallback( (): Promise< boolean > => {
		if ( 'cau' === hideTarget ) {
			return runToolAction(
				'updatebee_hide_cau_importer',
				updatebeeTools.hideCauNonce,
				'hideCau',
				__( 'The importer could not be hidden.', 'updatebee' )
			).then( ( didSucceed ) => {
				if ( didSucceed ) {
					setShowCauImporter( false );
				}

				return didSucceed;
			} );
		}

		return runToolAction(
			'updatebee_hide_eum_importer',
			updatebeeTools.hideEumNonce,
			'hideEum',
			__( 'The importer could not be hidden.', 'updatebee' )
		).then( ( didSucceed ) => {
			if ( didSucceed ) {
				setShowEumImporter( false );
			}

			return didSucceed;
		} );
	}, [ hideTarget, runToolAction ] );

	/**
	 * Open the hide-wizard confirmation modal.
	 */
	const handleHideWizard = () => {
		if ( isBusy ) {
			return;
		}

		setHideWizardOpen( true );
	};

	/**
	 * Persist the hide-wizard flag after confirmation.
	 *
	 * @return True when the request succeeds.
	 */
	const handleConfirmHideWizard = useCallback( (): Promise< boolean > => {
		return runToolAction(
			'updatebee_hide_setup_wizard',
			updatebeeTools.hideSetupWizardNonce,
			'hideWizard',
			__( 'The setup wizard could not be hidden.', 'updatebee' )
		).then( ( didSucceed ) => {
			if ( didSucceed ) {
				setShowSetupWizard( false );
			}

			return didSucceed;
		} );
	}, [ runToolAction ] );

	const migrateCopy =
		null === migrateTarget ? '' : getMigrateDescriptions()[ migrateTarget ];
	const hideCopy =
		null === hideTarget ? '' : getHideDescriptions()[ hideTarget ];
	const hideWizardCopy = __(
		'After you hide this, the Setup Wizard card can only be shown again from Reset Options on the Advanced screen.',
		'updatebee'
	);

	/**
	 * Download the settings JSON file.
	 */
	const handleExportSettings = () => {
		if ( isBusy ) {
			return;
		}

		const params = new URLSearchParams( {
			action: 'updatebee_export_settings',
			nonce: updatebeeTools.exportSettingsNonce,
		} );
		window.location.assign( `${ ajaxurl }?${ params.toString() }` );
	};

	/**
	 * Open the settings file picker.
	 */
	const handleChooseImportFile = () => {
		if ( isBusy ) {
			return;
		}

		fileInputRef.current?.click();
	};

	/**
	 * Hold a selected file until the user confirms the import.
	 *
	 * @param event File input change event.
	 */
	const handleImportFileSelected = (
		event: ChangeEvent< HTMLInputElement >
	) => {
		const file = event.target.files?.[ 0 ] ?? null;
		event.target.value = '';
		if ( ! file || isBusy ) {
			return;
		}

		if ( file.size < 1 || file.size > MAX_SETTINGS_FILE_BYTES ) {
			showSnackbar(
				__( 'Settings file was rejected.', 'updatebee' ),
				'error'
			);
			return;
		}

		setImportFile( file );
	};

	/**
	 * Close the import confirmation without uploading.
	 */
	const handleCloseImport = useCallback( () => {
		if ( 'importSettings' === activeAction ) {
			return;
		}

		setImportFile( null );
	}, [ activeAction ] );

	/**
	 * Upload the selected settings file.
	 *
	 * @return True when the import succeeds.
	 */
	const handleConfirmImport = useCallback( (): Promise< boolean > => {
		if ( ! importFile || isBusy ) {
			return Promise.resolve( false );
		}

		setActiveAction( 'importSettings' );
		const body = new FormData();
		body.append( 'action', 'updatebee_import_settings' );
		body.append( 'nonce', updatebeeTools.importSettingsNonce );
		body.append( 'settings_file', importFile );

		return axios
			.post( ajaxurl, body )
			.then( ( response ) => {
				const payload: unknown = response.data;
				if (
					! payload ||
					'object' !== typeof payload ||
					! ( 'success' in payload ) ||
					true !== payload.success
				) {
					const data =
						payload &&
						'object' === typeof payload &&
						'data' in payload
							? payload.data
							: undefined;
					showSnackbar(
						getWpAjaxErrorMessage( data ) ||
							__( 'Settings file was rejected.', 'updatebee' ),
						'error'
					);
					return false;
				}

				const message =
					'data' in payload
						? getWpAjaxErrorMessage( payload.data )
						: undefined;
				showSnackbar(
					message ||
						__(
							'Settings have been imported. The Slack webhook was left unchanged.',
							'updatebee'
						),
					'success'
				);
				return true;
			} )
			.catch( () => {
				showSnackbar(
					__( 'Settings file was rejected.', 'updatebee' ),
					'error'
				);
				return false;
			} )
			.finally( () => {
				setActiveAction( null );
			} );
	}, [ importFile, isBusy, showSnackbar ] );

	/**
	 * Download the policy JSON file.
	 */
	const handleExportPolicy = () => {
		if ( isBusy ) {
			return;
		}

		const params = new URLSearchParams( {
			action: 'updatebee_export_policy',
			nonce: updatebeeTools.exportPolicyNonce,
		} );
		window.location.assign( `${ ajaxurl }?${ params.toString() }` );
	};

	/**
	 * Open the policy file picker.
	 */
	const handleChoosePolicyFile = () => {
		if ( isBusy ) {
			return;
		}

		policyFileInputRef.current?.click();
	};

	/**
	 * Upload a policy file for a preview that does not change the site.
	 *
	 * @param event File input change event.
	 */
	const handlePolicyFileSelected = (
		event: ChangeEvent< HTMLInputElement >
	) => {
		const file = event.target.files?.[ 0 ] ?? null;
		event.target.value = '';
		if ( ! file || isBusy ) {
			return;
		}

		if ( file.size < 1 || file.size > MAX_SETTINGS_FILE_BYTES ) {
			showSnackbar(
				__( 'Policy file was rejected.', 'updatebee' ),
				'error'
			);
			return;
		}

		setActiveAction( 'previewPolicy' );
		setPolicyFile( file );
		setPolicySummary( null );
		const body = new FormData();
		body.append( 'action', 'updatebee_preview_policy' );
		body.append( 'nonce', updatebeeTools.previewPolicyNonce );
		body.append( 'settings_file', file );

		axios
			.post( ajaxurl, body )
			.then( ( response ) => {
				const payload: unknown = response.data;
				if (
					! payload ||
					'object' !== typeof payload ||
					! ( 'success' in payload ) ||
					true !== payload.success ||
					! ( 'data' in payload ) ||
					! payload.data ||
					'object' !== typeof payload.data
				) {
					const data =
						payload &&
						'object' === typeof payload &&
						'data' in payload
							? payload.data
							: undefined;
					showSnackbar(
						getWpAjaxErrorMessage( data ) ||
							__( 'Policy file was rejected.', 'updatebee' ),
						'error'
					);
					setPolicyFile( null );
					return;
				}

				setPolicyPreview( payload.data as PolicyPreview );
			} )
			.catch( () => {
				showSnackbar(
					__( 'Policy file was rejected.', 'updatebee' ),
					'error'
				);
				setPolicyFile( null );
			} )
			.finally( () => {
				setActiveAction( null );
			} );
	};

	/**
	 * Close the policy preview without saving.
	 */
	const handleClosePolicy = useCallback( () => {
		if ( 'applyPolicy' === activeAction ) {
			return;
		}

		setPolicyPreview( null );
		setPolicySummary( null );
		setPolicyFile( null );
	}, [ activeAction ] );

	/**
	 * Apply the previewed policy with the selected conflict choices.
	 *
	 * @param choices Keep or accept for each conflict.
	 * @return True when the apply request succeeds.
	 */
	const handleApplyPolicy = useCallback(
		( choices: PolicyChoices ): Promise< boolean > => {
			if ( ! policyFile || isBusy ) {
				return Promise.resolve( false );
			}

			setActiveAction( 'applyPolicy' );
			const body = new FormData();
			body.append( 'action', 'updatebee_apply_policy' );
			body.append( 'nonce', updatebeeTools.applyPolicyNonce );
			body.append( 'revision', policyPreview?.revision ?? '' );
			body.append( 'settings_file', policyFile );
			body.append( 'choices', JSON.stringify( choices ) );

			return axios
				.post( ajaxurl, body )
				.then( ( response ) => {
					const payload: unknown = response.data;
					if (
						! payload ||
						'object' !== typeof payload ||
						! ( 'success' in payload ) ||
						true !== payload.success ||
						! ( 'data' in payload ) ||
						! payload.data ||
						'object' !== typeof payload.data
					) {
						const data =
							payload &&
							'object' === typeof payload &&
							'data' in payload
								? payload.data
								: undefined;
						const refreshed = policyPreviewFromError( data );
						if ( refreshed ) {
							setPolicyPreview( refreshed );
						}
						showSnackbar(
							getWpAjaxErrorMessage( data ) ||
								__(
									'Policy could not be imported.',
									'updatebee'
								),
							'error'
						);
						return false;
					}

					setPolicySummary( payload.data as PolicySummary );
					return true;
				} )
				.catch( () => {
					showSnackbar(
						__( 'Policy could not be imported.', 'updatebee' ),
						'error'
					);
					return false;
				} )
				.finally( () => {
					setActiveAction( null );
				} );
		},
		[ isBusy, policyFile, policyPreview, showSnackbar ]
	);

	const importCopy = importFile
		? sprintf(
				/* translators: 1: Plugin name. 2: File name. */
				__(
					"This replaces %1$s settings with the settings in %2$s. This site's Slack webhook URL is left unchanged.",
					'updatebee'
				),
				updatebeeTools.pluginName,
				importFile.name
			)
		: '';

	return (
		<div className="updatebee-tools-main">
			<div className="updatebee-tools-bento">
				<Card.Root className="updatebee-tools-card">
					<Card.Header>
						<Card.Title>
							{ __( 'Force Updates', 'updatebee' ) }
						</Card.Title>
					</Card.Header>
					<Card.Content className="updatebee-tools-card-content">
						<p className="updatebee-tools-card-description">
							{ __(
								'Force automatic updates for all assets with automatic update enabled. For sites with a lot of updatable plugins, this may take a while.',
								'updatebee'
							) }
						</p>
						<p className="updatebee-tools-card-actions">
							<Button
								variant="solid"
								loading={ 'forceUpdates' === activeAction }
								loadingAnnouncement={ __(
									'Forcing updates. This could take a while.',
									'updatebee'
								) }
								disabled={ isBusy }
								onClick={ handleOpenForceUpdates }
							>
								{ __( 'Force Updates', 'updatebee' ) }
							</Button>
						</p>
					</Card.Content>
				</Card.Root>

				<Card.Root className="updatebee-tools-card">
					<Card.Header>
						<Card.Title>
							{ __( 'Trigger the Update Cron', 'updatebee' ) }
						</Card.Title>
					</Card.Header>
					<Card.Content className="updatebee-tools-card-content">
						<p className="updatebee-tools-card-description">
							{ __(
								'Schedules the plugin, theme, and core version checks for the next cron pass. This does not install updates.',
								'updatebee'
							) }
						</p>
						<p className="updatebee-tools-card-actions">
							<Button
								variant="solid"
								loading={ 'triggerCron' === activeAction }
								loadingAnnouncement={ __(
									'Scheduling update checks…',
									'updatebee'
								) }
								disabled={ isBusy }
								onClick={ handleTriggerCron }
							>
								{ __( 'Trigger Update Cron', 'updatebee' ) }
							</Button>
						</p>
					</Card.Content>
				</Card.Root>

				<Card.Root className="updatebee-tools-card">
					<Card.Header>
						<Card.Title>
							{ __( 'Force Refresh Updates', 'updatebee' ) }
						</Card.Title>
					</Card.Header>
					<Card.Content className="updatebee-tools-card-content">
						<p className="updatebee-tools-card-description">
							{ __(
								'Deletes the stored plugin, theme, and core update lists, then checks WordPress.org with other updaters unhooked for that request. Nothing is installed. If the check does not finish, the lists stay empty until a later successful check.',
								'updatebee'
							) }
						</p>
						<p className="updatebee-tools-card-actions">
							<Button
								variant="solid"
								loading={ 'refreshUpdates' === activeAction }
								loadingAnnouncement={ __(
									'Refreshing updates…',
									'updatebee'
								) }
								disabled={ isBusy }
								onClick={ handleRefreshUpdates }
							>
								{ __( 'Refresh Updates', 'updatebee' ) }
							</Button>
						</p>
					</Card.Content>
				</Card.Root>

				<Card.Root className="updatebee-tools-card">
					<Card.Header>
						<Card.Title>
							{ __(
								'Import and Export All Site Settings',
								'updatebee'
							) }
						</Card.Title>
					</Card.Header>
					<Card.Content className="updatebee-tools-card-content">
						<p className="updatebee-tools-card-description">
							{ __(
								'Download these UpdateBee settings as a JSON file, or import a file from another site, including its UpdateBee update policies. The Slack/Discord webhook URLs are not included and are not changed on import. Any saved Webhooks are also not included and are not changed on import.',
								'updatebee'
							) }
						</p>
						<input
							ref={ fileInputRef }
							className="updatebee-tools-file-input"
							type="file"
							accept=".json,application/json"
							onChange={ handleImportFileSelected }
						/>
						<p className="updatebee-tools-card-actions">
							<Button
								variant="solid"
								disabled={ isBusy }
								onClick={ handleExportSettings }
							>
								{ __( 'Export settings', 'updatebee' ) }
							</Button>
							<Button
								variant="outline"
								disabled={ isBusy }
								onClick={ handleChooseImportFile }
							>
								{ __( 'Import settings', 'updatebee' ) }
							</Button>
						</p>
					</Card.Content>
				</Card.Root>

				<Card.Root className="updatebee-tools-card">
					<Card.Header>
						<Card.Title>
							{ __(
								'Import and Export Update Policy',
								'updatebee'
							) }
						</Card.Title>
					</Card.Header>
					<Card.Content className="updatebee-tools-card-content">
						<p className="updatebee-tools-card-description">
							{ __(
								'This includes the Update policy only, and not specific UpdateBee settings. Copy update rules to another site. Preview the policy before applying it on a new site.',
								'updatebee'
							) }
						</p>
						<input
							ref={ policyFileInputRef }
							className="updatebee-tools-file-input"
							type="file"
							accept=".json,application/json"
							onChange={ handlePolicyFileSelected }
						/>
						<p className="updatebee-tools-card-actions">
							<Button
								variant="solid"
								disabled={ isBusy }
								onClick={ handleExportPolicy }
							>
								{ __( 'Export policy', 'updatebee' ) }
							</Button>
							<Button
								variant="outline"
								loading={ 'previewPolicy' === activeAction }
								loadingAnnouncement={ __(
									'Previewing policy…',
									'updatebee'
								) }
								disabled={ isBusy }
								onClick={ handleChoosePolicyFile }
							>
								{ __( 'Import policy', 'updatebee' ) }
							</Button>
						</p>
					</Card.Content>
				</Card.Root>

				{ showEumImporter && (
					<Card.Root className="updatebee-tools-card">
						<Card.Header>
							<Card.Title>
								{ __(
									'Migrate from Easy Updates Manager',
									'updatebee'
								) }
							</Card.Title>
						</Card.Header>
						<Card.Content className="updatebee-tools-card-content">
							<p className="updatebee-tools-card-description">
								{ sprintf(
									/* translators: %s: Plugin name. */
									__(
										'Import core, plugin, theme, and translation settings from Easy Updates Manager. Overlapping %s settings will be replaced.',
										'updatebee'
									),
									updatebeeTools.pluginName
								) }
							</p>
							<p className="updatebee-tools-card-actions">
								<Button
									variant="solid"
									loading={ 'migrateEum' === activeAction }
									loadingAnnouncement={ __(
										'Migrating settings…',
										'updatebee'
									) }
									disabled={ isBusy }
									onClick={ () => handleMigrate( 'eum' ) }
								>
									{ __( 'Run Migration', 'updatebee' ) }
								</Button>
								<Button
									variant="outline"
									loading={ 'hideEum' === activeAction }
									loadingAnnouncement={ __(
										'Hiding importer…',
										'updatebee'
									) }
									disabled={ isBusy }
									onClick={ () =>
										handleHideImporter( 'eum' )
									}
								>
									{ __( 'Hide importer', 'updatebee' ) }
								</Button>
							</p>
						</Card.Content>
					</Card.Root>
				) }

				{ showCauImporter && (
					<Card.Root className="updatebee-tools-card">
						<Card.Header>
							<Card.Title>
								{ __(
									'Migrate from Companion Auto Update',
									'updatebee'
								) }
							</Card.Title>
						</Card.Header>
						<Card.Content className="updatebee-tools-card-content">
							<p className="updatebee-tools-card-description">
								{ sprintf(
									/* translators: %1$s: Plugin name. */
									__(
										'Import core, plugin, theme, and translation settings from Companion Auto Update. Overlapping %1$s settings will be replaced. Deactivate Companion Auto Update afterward so its update filters do not override %1$s.',
										'updatebee'
									),
									updatebeeTools.pluginName
								) }
							</p>
							<p className="updatebee-tools-card-actions">
								<Button
									variant="solid"
									loading={ 'migrateCau' === activeAction }
									loadingAnnouncement={ __(
										'Migrating settings…',
										'updatebee'
									) }
									disabled={ isBusy }
									onClick={ () => handleMigrate( 'cau' ) }
								>
									{ __( 'Run Migration', 'updatebee' ) }
								</Button>
								<Button
									variant="outline"
									loading={ 'hideCau' === activeAction }
									loadingAnnouncement={ __(
										'Hiding importer…',
										'updatebee'
									) }
									disabled={ isBusy }
									onClick={ () =>
										handleHideImporter( 'cau' )
									}
								>
									{ __( 'Hide importer', 'updatebee' ) }
								</Button>
							</p>
						</Card.Content>
					</Card.Root>
				) }

				<Card.Root className="updatebee-tools-card">
					<Card.Header>
						<Card.Title>
							{ __( 'Temporarily Halt Updates', 'updatebee' ) }
						</Card.Title>
					</Card.Header>
					<Card.Content className="updatebee-tools-card-content">
						<p className="updatebee-tools-card-description">
							{ __(
								'Pause plugin, theme, translation, and core installs for a set time. Your saved update settings stay in place and apply again when the time passes.',
								'updatebee'
							) }
						</p>
						{ halt.active ? (
							<p className="updatebee-tools-halt-status">
								{ sprintf(
									/* translators: %s: date and time updates resume. */
									__( 'Updates resume %s.', 'updatebee' ),
									halt.expires_label
								) }
							</p>
						) : (
							<div className="updatebee-tools-halt-fields">
								<label
									className="updatebee-tools-halt-label"
									htmlFor="updatebee-halt-duration"
								>
									{ __( 'Halt updates for', 'updatebee' ) }
								</label>
								<select
									id="updatebee-halt-duration"
									className="updatebee-tools-halt-control"
									value={ haltPreset }
									disabled={ isBusy }
									onChange={ (
										event: ChangeEvent< HTMLSelectElement >
									) => {
										setHaltPreset( event.target.value );
									} }
								>
									{ getHaltPresets().map( ( option ) => (
										<option
											key={ option.value }
											value={ option.value }
										>
											{ option.label }
										</option>
									) ) }
								</select>
								{ 'custom' === haltPreset && (
									<>
										<label
											className="updatebee-tools-halt-label"
											htmlFor="updatebee-halt-ends"
										>
											{ sprintf(
												/* translators: %s: site timezone. */
												__(
													'End time (%s)',
													'updatebee'
												),
												updatebeeTools.timezoneLabel
											) }
										</label>
										<input
											id="updatebee-halt-ends"
											className="updatebee-tools-halt-control"
											type="datetime-local"
											value={ haltEndsAt }
											disabled={ isBusy }
											onChange={ (
												event: ChangeEvent< HTMLInputElement >
											) => {
												setHaltEndsAt(
													event.target.value
												);
											} }
										/>
									</>
								) }
							</div>
						) }
						<p className="updatebee-tools-card-actions">
							{ halt.active ? (
								<Button
									variant="solid"
									loading={ 'clearHalt' === activeAction }
									loadingAnnouncement={ __(
										'Turning updates back on…',
										'updatebee'
									) }
									disabled={ isBusy }
									onClick={ handleClearHalt }
								>
									{ __(
										'Turn updates back on',
										'updatebee'
									) }
								</Button>
							) : (
								<Button
									variant="solid"
									loading={ 'setHalt' === activeAction }
									loadingAnnouncement={ __(
										'Halting updates…',
										'updatebee'
									) }
									disabled={ isBusy }
									onClick={ handleSetHalt }
								>
									{ __( 'Halt updates', 'updatebee' ) }
								</Button>
							) }
						</p>
						{ ! halt.active && (
							<p className="updatebee-tools-card-actions">
								{ __(
									'This setting is currently off.',
									'updatebee'
								) }
							</p>
						) }
					</Card.Content>
				</Card.Root>
				{ showSetupWizard && (
					<Card.Root className="updatebee-tools-card">
						<Card.Header>
							<Card.Title>
								{ __( 'Setup Wizard', 'updatebee' ) }
							</Card.Title>
						</Card.Header>
						<Card.Content className="updatebee-tools-card-content">
							<p className="updatebee-tools-card-description">
								{ sprintf(
									/* translators: %s: Plugin name. */
									__(
										'Run the %s setup wizard again to review automatic update policy and the remaining setup steps.',
										'updatebee'
									),
									updatebeeTools.pluginName
								) }
							</p>
							<p className="updatebee-tools-card-actions">
								<Button
									variant="solid"
									disabled={ isBusy }
									onClick={ () => {
										window.location.assign(
											updatebeeTools.wizardUrl
										);
									} }
								>
									{ __( 'Run setup wizard', 'updatebee' ) }
								</Button>
								<Button
									variant="outline"
									loading={ 'hideWizard' === activeAction }
									loadingAnnouncement={ __(
										'Hiding setup wizard…',
										'updatebee'
									) }
									disabled={ isBusy }
									onClick={ handleHideWizard }
								>
									{ __( 'Hide Setup Wizard', 'updatebee' ) }
								</Button>
							</p>
						</Card.Content>
					</Card.Root>
				) }
			</div>

			<ToolsFooter
				snackbar={ snackbar }
				onSnackbarClose={ handleSnackbarClose }
			/>
			<ForceUpdatesModal
				isOpen={ forceUpdatesOpen }
				delayEnabled={ updatebeeTools.delayEnabled }
				ignoreAutomaticUpdaterDisabled={
					updatebeeTools.ignoreAutomaticUpdaterDisabled
				}
				onClose={ handleCloseForceUpdates }
				onConfirm={ handleConfirmForceUpdates }
			/>
			<ToolsMigrateModal
				isOpen={ null !== migrateTarget }
				isMigrating={ isMigrating }
				title={ __( 'Run migration', 'updatebee' ) }
				description={ migrateCopy }
				onClose={ handleCloseMigrateModal }
				onMigrate={ handleConfirmMigrate }
			/>
			<ToolsHideImporterModal
				isOpen={ null !== hideTarget }
				isHiding={ isHiding }
				description={ hideCopy }
				onClose={ handleCloseHideImporterModal }
				onHide={ handleConfirmHideImporter }
			/>
			<ToolsHideImporterModal
				isOpen={ hideWizardOpen }
				isHiding={ 'hideWizard' === activeAction }
				title={ __( 'Hide Setup Wizard?', 'updatebee' ) }
				confirmLabel={ __( 'Hide Setup Wizard', 'updatebee' ) }
				description={ hideWizardCopy }
				onClose={ handleCloseHideWizardModal }
				onHide={ handleConfirmHideWizard }
			/>
			<ToolsMigrateModal
				isOpen={ null !== importFile }
				isMigrating={ 'importSettings' === activeAction }
				title={ __( 'Import settings', 'updatebee' ) }
				description={ importCopy }
				confirmLabel={ __( 'Import settings', 'updatebee' ) }
				onClose={ handleCloseImport }
				onMigrate={ handleConfirmImport }
			/>
			<ToolsPolicyPreviewModal
				isOpen={ null !== policyPreview || null !== policySummary }
				isApplying={ 'applyPolicy' === activeAction }
				preview={ policyPreview }
				summary={ policySummary }
				onClose={ handleClosePolicy }
				onApply={ handleApplyPolicy }
			/>
		</div>
	);
};

export default ToolsMain;
