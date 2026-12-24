/**
 * Shared setup wizard chrome: header, stepper, body, and footer.
 */
import { useEffect, useRef } from '@wordpress/element';
import { __, sprintf } from '@wordpress/i18n';
import type { ReactNode } from 'react';
import { StepIcon } from './WizardIcons';
import { WIZARD_STEPS, type WizardStep } from './wizard-types';

export const STEP_LABELS: Record< WizardStep, string > = {
	policy: __( 'Update Policy', 'updatebee' ),
	scheduling: __( 'Scheduling', 'updatebee' ),
	notifications: __( 'Notifications', 'updatebee' ),
	security: __( 'Security', 'updatebee' ),
};

type WizardChromeProps = {
	currentStep: WizardStep;
	savedStep: WizardStep;
	busy?: boolean;
	continueBusy?: boolean;
	skipDisabled?: boolean;
	continueDisabled?: boolean;
	onSkip?: () => void;
	onStepSelect?: ( step: WizardStep ) => void;
	onBack?: () => void;
	onContinue?: () => void;
	onSkipStep?: () => void;
	onReload?: () => void;
	error?: string;
	errorAttempt?: number;
	children: ReactNode;
};

/**
 * Reset the wizard body to the top when it is already scrolled.
 *
 * @param body Wizard body scroll container.
 */
const scrollWizardBodyToTop = ( body: HTMLDivElement | null ): void => {
	if ( body && body.scrollTop > 0 ) {
		body.scrollTop = 0;
	}
};

/**
 * Wizard frame used for both the loading shell and the loaded steps.
 *
 * @param props                  Chrome props.
 * @param props.currentStep      Visible step.
 * @param props.savedStep        Furthest saved step.
 * @param props.busy             Whether an action is in progress.
 * @param props.continueBusy     Whether Continue is saving.
 * @param props.skipDisabled     Whether Skip is unavailable.
 * @param props.continueDisabled Whether Continue is unavailable.
 * @param props.onSkip           Skip handler.
 * @param props.onStepSelect     Stepper click handler.
 * @param props.onBack           Back handler.
 * @param props.onContinue       Continue handler.
 * @param props.onSkipStep       Skip the current optional step.
 * @param props.onReload         Hidden reload handler.
 * @param props.error            Step error shown at the top of the body.
 * @param props.errorAttempt     Failed-attempt count so a repeated error still scrolls.
 * @param props.children         Step body.
 */
const WizardChrome = ( props: WizardChromeProps ) => {
	const {
		currentStep,
		savedStep,
		busy = false,
		continueBusy = false,
		skipDisabled = false,
		continueDisabled = false,
		onSkip,
		onStepSelect,
		onBack,
		onContinue,
		onSkipStep,
		onReload,
		error = '',
		errorAttempt = 0,
		children,
	} = props;
	const currentIndex = WIZARD_STEPS.indexOf( currentStep );
	const savedIndex = WIZARD_STEPS.indexOf( savedStep );
	const bodyRef = useRef< HTMLDivElement >( null );

	useEffect( () => {
		scrollWizardBodyToTop( bodyRef.current );
	}, [ currentStep ] );

	useEffect( () => {
		if ( '' !== error ) {
			scrollWizardBodyToTop( bodyRef.current );
		}
	}, [ error, errorAttempt ] );

	return (
		<div className="updatebee-wizard">
			<header className="updatebee-wizard__header">
				<div className="updatebee-wizard__brand">
					{ updatebeeWizard.hasCustomName ? (
						<span>{ updatebeeWizard.pluginName }</span>
					) : (
						<img
							src={ updatebeeWizard.logoUrl }
							alt={ updatebeeWizard.pluginName }
						/>
					) }
				</div>
				<button
					type="button"
					className="updatebee-wizard__skip"
					onClick={ onSkip }
					disabled={ busy || skipDisabled || ! onSkip }
				>
					{ __( 'Exit Wizard', 'updatebee' ) }
					<span aria-hidden="true">×</span>
				</button>
			</header>
			<nav
				className="updatebee-wizard__steps"
				aria-label={ __( 'Setup steps', 'updatebee' ) }
			>
				{ WIZARD_STEPS.map( ( step, index ) => {
					const reachable = index <= savedIndex;
					const active = step === currentStep;
					return (
						<button
							key={ step }
							type="button"
							className={
								active
									? 'updatebee-wizard__step is-active'
									: 'updatebee-wizard__step'
							}
							disabled={ ! reachable || busy || ! onStepSelect }
							onClick={ () => {
								if (
									reachable &&
									step !== currentStep &&
									onStepSelect
								) {
									onStepSelect( step );
								}
							} }
						>
							<span className="updatebee-wizard__step-icon">
								<StepIcon step={ step } />
							</span>
							<span>{ STEP_LABELS[ step ] }</span>
						</button>
					);
				} ) }
			</nav>
			<div className="updatebee-wizard__body" ref={ bodyRef }>
				{ children }
			</div>
			<footer className="updatebee-wizard__footer">
				<p>{ __( 'Takes about 2 minutes', 'updatebee' ) }</p>
				<div className="updatebee-wizard__footer-actions">
					{ currentIndex > 0 && (
						<button
							type="button"
							className="updatebee-wizard__back"
							disabled={ busy || ! onBack }
							onClick={ onBack }
						>
							{ __( 'Back', 'updatebee' ) }
						</button>
					) }
					{ ( 'notifications' === currentStep ||
						'security' === currentStep ) && (
						<button
							type="button"
							className="updatebee-wizard__back"
							disabled={ busy || ! onSkipStep }
							onClick={ onSkipStep }
						>
							{ __( 'Skip', 'updatebee' ) }
						</button>
					) }
					<button
						type="button"
						className="updatebee-wizard__continue"
						disabled={
							busy ||
							continueBusy ||
							continueDisabled ||
							! onContinue
						}
						aria-busy={ continueBusy }
						onClick={ onContinue }
					>
						{ continueBusy && (
							<span
								className="updatebee-wizard__continue-spinner"
								aria-hidden="true"
							/>
						) }
						{ 'security' === currentStep
							? __( 'Finish', 'updatebee' )
							: __( 'Continue', 'updatebee' ) }
					</button>
				</div>
			</footer>
			<span className="screen-reader-text">
				{ sprintf(
					/* translators: %d: current step number. */
					__( 'Step %d of 4', 'updatebee' ),
					currentIndex + 1
				) }
			</span>
			{ onReload && (
				<button
					type="button"
					className="screen-reader-text"
					onClick={ onReload }
				>
					{ __( 'Reload wizard', 'updatebee' ) }
				</button>
			) }
		</div>
	);
};

export default WizardChrome;
