/**
 * Setup wizard shell with hash-routed steps.
 */
import {
	useCallback,
	useEffect,
	useMemo,
	useRef,
	useState,
} from '@wordpress/element';
import { __ } from '@wordpress/i18n';
import { FormProvider, useForm } from 'react-hook-form';
import {
	Outlet,
	RouterProvider,
	createHashHistory,
	createRootRoute,
	createRoute,
	createRouter,
	useNavigate,
	useRouterState,
} from '@tanstack/react-router';
import { ErrorFallback } from '../../components/ErrorBoundary';
import Loader from '../../components/Loader';
import NotificationsStep from './NotificationsStep';
import {
	defaultNotificationsValues,
	normalizeNotificationsValues,
	notificationsNeedRecipients,
	recipientsAreValid,
} from './notifications-form';
import PolicyStep from './PolicyStep';
import SchedulingStep from './SchedulingStep';
import {
	defaultSchedulingValues,
	hasRunnableDays,
	normalizeSchedulingValues,
} from './scheduling-form';
import SecurityStep from './SecurityStep';
import {
	defaultSecurityValues,
	hasKeywords,
	normalizeSecurityValues,
} from './security-form';
import WizardChrome from './WizardChrome';
import {
	completeWizard,
	loadWizard,
	saveWizardNotifications,
	saveWizardPolicy,
	saveWizardScheduling,
	saveWizardSecurity,
	setWizardStep,
	skipWizard,
} from './wizard-api';
import {
	WIZARD_STEPS,
	isWizardStep,
	type WizardAssetChoice,
	type WizardFormValues,
	type WizardScreenData,
	type WizardState,
	type WizardStep,
} from './wizard-types';

const defaultFormValues: WizardFormValues = {
	policy: 'all',
	core: 'minor',
	plugins: [],
	themes: [],
	translations: true,
	scheduling: defaultSchedulingValues(),
	notifications: defaultNotificationsValues(),
	security: defaultSecurityValues(),
};

/**
 * Fill missing scheduling, notification, and security values on a loaded wizard form.
 *
 * @param form Loaded form values.
 * @return Form values with scheduling, notification, and security defaults.
 */
const normalizeFormValues = (
	form: WizardFormValues | undefined
): WizardFormValues => ( {
	...defaultFormValues,
	...( form ?? {} ),
	scheduling: normalizeSchedulingValues( form?.scheduling ),
	notifications: normalizeNotificationsValues( form?.notifications ),
	security: normalizeSecurityValues( form?.security ),
} );

/**
 * Convert a hash path to a wizard step.
 *
 * @param pathname Router pathname.
 * @return Wizard step.
 */
const stepFromPath = ( pathname: string ): WizardStep => {
	const step = pathname.replace( /^\//, '' );
	return isWizardStep( step ) ? step : 'policy';
};

/**
 * Furthest unlocked step from saved wizard progress.
 *
 * @param wizard Saved wizard state.
 * @return Furthest step, or the current step when furthest is missing.
 */
const furthestFromWizard = ( wizard: WizardState ): WizardStep =>
	wizard.furthest && isWizardStep( wizard.furthest )
		? wizard.furthest
		: wizard.step;

/**
 * User-facing wizard error text.
 *
 * @param error    Thrown save or navigation error.
 * @param fallback Message used when the error has no text.
 * @return Server message, or the fallback.
 */
const wizardErrorMessage = ( error: unknown, fallback: string ): string => {
	if ( error instanceof Error && '' !== error.message.trim() ) {
		return error.message;
	}

	return fallback;
};

/**
 * Wizard layout: header, stepper, step body, and footer actions.
 *
 * @param props          Layout props.
 * @param props.data     Loaded wizard data.
 * @param props.onReload Reload handler.
 */
const WizardLayout = ( props: {
	data: WizardScreenData;
	onReload: () => void;
} ) => {
	const { data, onReload } = props;
	const methods = useForm< WizardFormValues >( {
		defaultValues: normalizeFormValues( data.form ),
	} );
	const navigate = useNavigate();
	const pathname = useRouterState( {
		select: ( state ) => state.location.pathname,
	} );
	const currentStep = stepFromPath( pathname );
	const [ busy, setBusy ] = useState( false );
	const [ continueBusy, setContinueBusy ] = useState( false );
	const [ error, setError ] = useState( '' );
	const [ errorAttempt, setErrorAttempt ] = useState( 0 );
	const [ furthestStep, setFurthestStep ] = useState< WizardStep >(
		furthestFromWizard( data.wizard )
	);
	const savedStepRef = useRef< WizardStep >(
		furthestFromWizard( data.wizard )
	);
	const savedNotificationsRef = useRef(
		normalizeNotificationsValues( data.form?.notifications )
	);

	useEffect( () => {
		methods.reset( normalizeFormValues( data.form ) );
		savedNotificationsRef.current = normalizeNotificationsValues(
			data.form?.notifications
		);
	}, [ data.form, methods ] );

	const currentIndex = WIZARD_STEPS.indexOf( currentStep );

	const rememberProgress = useCallback( ( wizard: WizardState ) => {
		const furthest = furthestFromWizard( wizard );
		savedStepRef.current = furthest;
		setFurthestStep( furthest );
	}, [] );

	const showError = useCallback( ( message: string ) => {
		setError( message );
		setErrorAttempt( ( attempt ) => attempt + 1 );
	}, [] );

	useEffect( () => {
		const furthest = WIZARD_STEPS.indexOf( savedStepRef.current );
		if ( currentIndex > furthest ) {
			void navigate( { to: `/${ savedStepRef.current }` } );
		}
	}, [ currentIndex, navigate ] );

	const goToStep = useCallback(
		async ( step: WizardStep ) => {
			setBusy( true );
			setError( '' );
			try {
				const saved = await setWizardStep( step );
				rememberProgress( saved );
				await navigate( { to: `/${ saved.step }` } );
			} catch ( caught ) {
				showError(
					wizardErrorMessage(
						caught,
						__(
							'The wizard step could not be saved. Try again.',
							'updatebee'
						)
					)
				);
			} finally {
				setBusy( false );
			}
		},
		[ navigate, rememberProgress, showError ]
	);

	const handleSkip = useCallback( async () => {
		setBusy( true );
		setError( '' );
		try {
			const url = await skipWizard();
			window.location.assign( url );
		} catch ( caught ) {
			showError(
				wizardErrorMessage(
					caught,
					__(
						'The wizard could not be exited. Try again.',
						'updatebee'
					)
				)
			);
			setBusy( false );
		}
	}, [ showError ] );

	const handleSkipStep = useCallback( async () => {
		setBusy( true );
		setError( '' );
		try {
			if ( 'security' === currentStep ) {
				const url = await completeWizard();
				window.location.assign( url );
				return;
			}

			methods.setValue( 'notifications', savedNotificationsRef.current );
			const saved = await setWizardStep( 'security' );
			rememberProgress( saved );
			await navigate( { to: `/${ saved.step }` } );
		} catch ( caught ) {
			showError(
				wizardErrorMessage(
					caught,
					'security' === currentStep
						? __(
								'The wizard could not be finished. Try again.',
								'updatebee'
							)
						: __(
								'The wizard step could not be saved. Try again.',
								'updatebee'
							)
				)
			);
			setBusy( false );
			return;
		}
		setBusy( false );
	}, [ currentStep, methods, navigate, rememberProgress, showError ] );

	const handleContinue = useCallback( async () => {
		setBusy( true );
		setContinueBusy( true );
		setError( '' );
		try {
			if ( 'policy' === currentStep ) {
				const saved = await saveWizardPolicy( methods.getValues() );
				rememberProgress( saved.wizard );
				await navigate( { to: `/${ saved.wizard.step }` } );
				return;
			}

			if ( 'scheduling' === currentStep ) {
				const scheduling = methods.getValues( 'scheduling' );
				if ( ! hasRunnableDays( scheduling ) ) {
					showError(
						__(
							'Choose at least one day for automatic updates.',
							'updatebee'
						)
					);
					return;
				}

				const saved = await saveWizardScheduling( scheduling );
				rememberProgress( saved.wizard );
				await navigate( { to: `/${ saved.wizard.step }` } );
				return;
			}

			if ( 'notifications' === currentStep ) {
				const notifications = normalizeNotificationsValues(
					methods.getValues( 'notifications' )
				);
				if ( ! recipientsAreValid( notifications.recipients ) ) {
					showError(
						__(
							'One or more email addresses are invalid.',
							'updatebee'
						)
					);
					return;
				}
				if (
					notificationsNeedRecipients( notifications ) &&
					0 === notifications.recipients.length
				) {
					showError(
						__(
							'Enter at least one email address for UpdateBee notifications.',
							'updatebee'
						)
					);
					return;
				}

				const saved = await saveWizardNotifications( notifications );
				if ( saved.form?.notifications ) {
					savedNotificationsRef.current =
						normalizeNotificationsValues(
							saved.form.notifications
						);
					methods.setValue(
						'notifications',
						savedNotificationsRef.current
					);
				}
				rememberProgress( saved.wizard );
				await navigate( { to: `/${ saved.wizard.step }` } );
				return;
			}

			if ( 'security' === currentStep ) {
				const security = normalizeSecurityValues(
					methods.getValues( 'security' )
				);
				if (
					security.keywordsEnabled &&
					! hasKeywords( security.keywords )
				) {
					showError(
						__(
							'Enter at least one security keyword.',
							'updatebee'
						)
					);
					return;
				}
				if (
					security.scanEnabled &&
					0 === security.scanDaysList.length
				) {
					showError(
						__(
							'Choose at least one day for security scanning.',
							'updatebee'
						)
					);
					return;
				}

				await saveWizardSecurity( security );
				const url = await completeWizard();
				window.location.assign( url );
				return;
			}

			const next = WIZARD_STEPS[ currentIndex + 1 ];
			if ( next ) {
				await goToStep( next );
			}
		} catch ( caught ) {
			if ( 'policy' === currentStep ) {
				showError(
					wizardErrorMessage(
						caught,
						__(
							'The update policy could not be saved. Try again.',
							'updatebee'
						)
					)
				);
			} else if ( 'scheduling' === currentStep ) {
				showError(
					wizardErrorMessage(
						caught,
						__(
							'The update schedule could not be saved. Try again.',
							'updatebee'
						)
					)
				);
			} else if ( 'notifications' === currentStep ) {
				showError(
					wizardErrorMessage(
						caught,
						__(
							'The notification settings could not be saved. Try again.',
							'updatebee'
						)
					)
				);
			} else if ( 'security' === currentStep ) {
				showError(
					wizardErrorMessage(
						caught,
						__(
							'The security settings could not be saved. Try again.',
							'updatebee'
						)
					)
				);
			} else {
				showError(
					wizardErrorMessage(
						caught,
						__(
							'The wizard could not continue. Try again.',
							'updatebee'
						)
					)
				);
			}
		} finally {
			setBusy( false );
			setContinueBusy( false );
		}
	}, [
		currentIndex,
		currentStep,
		goToStep,
		methods,
		navigate,
		rememberProgress,
		showError,
	] );

	return (
		<FormProvider { ...methods }>
			<WizardChrome
				currentStep={ currentStep }
				savedStep={ furthestStep }
				busy={ busy }
				continueBusy={ continueBusy }
				onSkip={ () => {
					void handleSkip();
				} }
				onStepSelect={ ( step ) => {
					void goToStep( step );
				} }
				onBack={ () => {
					const previous = WIZARD_STEPS[ currentIndex - 1 ];
					if ( previous ) {
						void goToStep( previous );
					}
				} }
				onContinue={ () => {
					void handleContinue();
				} }
				onSkipStep={ () => {
					void handleSkipStep();
				} }
				onReload={ onReload }
				error={ error }
				errorAttempt={ errorAttempt }
			>
				{ error && (
					<p className="updatebee-wizard__error" role="alert">
						{ error }
					</p>
				) }
				<Outlet />
			</WizardChrome>
		</FormProvider>
	);
};

/**
 * Load wizard data, then mount the hash router.
 */
const WizardApp = () => {
	const [ data, setData ] = useState< WizardScreenData | null >( null );
	const [ loadError, setLoadError ] = useState( false );
	const [ loadAttempt, setLoadAttempt ] = useState( 0 );

	const reload = useCallback( () => {
		setLoadAttempt( ( attempt ) => attempt + 1 );
	}, [] );

	useEffect( () => {
		let cancelled = false;
		setLoadError( false );

		loadWizard()
			.then( ( payload ) => {
				if ( ! cancelled ) {
					setData( payload );
				}
			} )
			.catch( () => {
				if ( ! cancelled ) {
					setLoadError( true );
				}
			} );

		return () => {
			cancelled = true;
		};
	}, [ loadAttempt ] );

	const router = useMemo( () => {
		if ( ! data ) {
			return null;
		}

		const rootRoute = createRootRoute( {
			component: () => <WizardLayout data={ data } onReload={ reload } />,
		} );

		const policyRoute = createRoute( {
			getParentRoute: () => rootRoute,
			path: '/policy',
			component: () => (
				<PolicyStep
					plugins={ data.plugins as WizardAssetChoice[] }
					themes={ data.themes as WizardAssetChoice[] }
					showTranslations={ data.showTranslations }
				/>
			),
		} );

		const schedulingRoute = createRoute( {
			getParentRoute: () => rootRoute,
			path: '/scheduling',
			component: () => (
				<SchedulingStep
					wpCronStatus={
						data.wpCronStatus ?? {
							constantDefined: false,
							constantValue: null,
						}
					}
					schedulesDiffer={ Boolean( data.schedulesDiffer ) }
				/>
			),
		} );

		const notificationsRoute = createRoute( {
			getParentRoute: () => rootRoute,
			path: '/notifications',
			component: () => (
				<NotificationsStep
					recipientsDiffer={ Boolean( data.recipientsDiffer ) }
				/>
			),
		} );

		const securityRoute = createRoute( {
			getParentRoute: () => rootRoute,
			path: '/security',
			component: () => <SecurityStep />,
		} );

		const indexRoute = createRoute( {
			getParentRoute: () => rootRoute,
			path: '/',
			component: () => (
				<PolicyStep
					plugins={ data.plugins }
					themes={ data.themes }
					showTranslations={ data.showTranslations }
				/>
			),
		} );

		const routeTree = rootRoute.addChildren( [
			indexRoute,
			policyRoute,
			schedulingRoute,
			notificationsRoute,
			securityRoute,
		] );

		return createRouter( {
			routeTree,
			history: createHashHistory(),
			defaultPreload: false,
		} );
	}, [ data, reload ] );

	useEffect( () => {
		if ( ! router || ! data ) {
			return;
		}

		const hash = window.location.hash.replace( /^#\/?/, '' );
		if ( '' === hash || '/' === hash ) {
			void router.navigate( { to: `/${ data.wizard.step }` } );
		}
	}, [ data, router ] );

	const loadingStep = isWizardStep( updatebeeWizard.initialStep )
		? updatebeeWizard.initialStep
		: 'policy';

	if ( loadError ) {
		return (
			<WizardChrome
				currentStep={ loadingStep }
				savedStep={ loadingStep }
				skipDisabled
				continueDisabled
			>
				<ErrorFallback
					heading={ __( 'Setup wizard', 'updatebee' ) }
					message={ __(
						'The setup wizard could not be loaded. Try again or reload the page.',
						'updatebee'
					) }
					onRetry={ reload }
				/>
			</WizardChrome>
		);
	}

	if ( ! data || ! router ) {
		return (
			<WizardChrome
				currentStep={ loadingStep }
				savedStep={ loadingStep }
				skipDisabled
				continueDisabled
			>
				<Loader />
			</WizardChrome>
		);
	}

	return <RouterProvider router={ router } />;
};

export default WizardApp;
