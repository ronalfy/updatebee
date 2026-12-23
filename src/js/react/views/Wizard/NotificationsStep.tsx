/**
 * Wizard Step 3: notification choices.
 */
import { FormTokenField } from '@wordpress/components';
import { useCallback, useEffect, useRef, useState } from '@wordpress/element';
import { __ } from '@wordpress/i18n';
import { isEmail } from '@wordpress/url';
import { Controller, useFormContext, useWatch } from 'react-hook-form';
import { formTokensToStringArray } from '../Emails/email-form-utils';
import {
	defaultNotificationsValues,
	normalizeNotificationsValues,
} from './notifications-form';
import { CheckIcon, ShieldIcon } from './WizardIcons';
import type {
	WizardAvailableDelivery,
	WizardFormValues,
	WizardNotificationsValues,
	WizardReportDelivery,
} from './wizard-types';

const REPORT_DELIVERY_OPTIONS: Array< [ WizardReportDelivery, string ] > = [
	[ 'immediately', __( 'After each automatic update run', 'updatebee' ) ],
	[ 'daily', __( 'Daily digest', 'updatebee' ) ],
	[ 'weekly', __( 'Weekly digest', 'updatebee' ) ],
];

/**
 * Delivery radios shared by success and failure reports.
 *
 * @param props          Fieldset props.
 * @param props.name     Radio group name.
 * @param props.value    Selected delivery.
 * @param props.onChange Delivery change handler.
 */
const ReportDeliveryFields = ( props: {
	name: string;
	value: WizardReportDelivery;
	onChange: ( next: WizardReportDelivery ) => void;
} ) => {
	const { name, value, onChange } = props;

	return (
		<fieldset className="updatebee-wizard-delivery">
			<legend>{ __( 'Delivery', 'updatebee' ) }</legend>
			{ REPORT_DELIVERY_OPTIONS.map( ( [ option, label ] ) => (
				<label key={ option } htmlFor={ `${ name }-${ option }` }>
					<input
						id={ `${ name }-${ option }` }
						type="radio"
						name={ name }
						checked={ value === option }
						onChange={ () => onChange( option ) }
					/>
					<span>{ label }</span>
				</label>
			) ) }
		</fieldset>
	);
};

type NotificationsStepProps = {
	recipientsDiffer: boolean;
};

/**
 * Small warning icon for failed updates.
 */
const AlertIcon = () => (
	<svg viewBox="0 0 24 24" fill="none" aria-hidden="true" focusable="false">
		<circle
			cx="12"
			cy="12"
			r="8.25"
			stroke="currentColor"
			strokeWidth="1.7"
		/>
		<path
			d="M12 8v5"
			stroke="currentColor"
			strokeWidth="1.7"
			strokeLinecap="round"
		/>
		<circle cx="12" cy="16.2" r="0.9" fill="currentColor" />
	</svg>
);

/**
 * Cube icon for available updates.
 */
const PackageIcon = () => (
	<svg viewBox="0 0 24 24" fill="none" aria-hidden="true" focusable="false">
		<path
			d="M4.5 8.2 12 4.5l7.5 3.7v7.6L12 19.5 4.5 15.8V8.2Z"
			stroke="currentColor"
			strokeWidth="1.7"
			strokeLinejoin="round"
		/>
		<path
			d="M12 12.2V19.5M4.5 8.2 12 12.2l7.5-4"
			stroke="currentColor"
			strokeWidth="1.7"
			strokeLinejoin="round"
		/>
	</svg>
);

/**
 * Envelope icon for the UpdateBee notifications heading.
 */
const MailIcon = () => (
	<svg viewBox="0 0 24 24" fill="none" aria-hidden="true" focusable="false">
		<rect
			x="3.5"
			y="6"
			width="17"
			height="12"
			rx="2"
			stroke="currentColor"
			strokeWidth="1.7"
		/>
		<path
			d="m4.5 8 7.5 5.2L19.5 8"
			stroke="currentColor"
			strokeWidth="1.7"
			strokeLinejoin="round"
		/>
	</svg>
);

/**
 * Lightning icon for immediate fatal delivery.
 */
const BoltIcon = () => (
	<svg viewBox="0 0 24 24" fill="none" aria-hidden="true" focusable="false">
		<path
			d="M13 3.5 6.5 13h5l-.8 7.5L17.5 11h-5L13 3.5Z"
			stroke="currentColor"
			strokeWidth="1.7"
			strokeLinejoin="round"
		/>
	</svg>
);

/**
 * Accessible on/off switch.
 *
 * @param props          Switch props.
 * @param props.checked  Whether the switch is on.
 * @param props.label    Accessible name.
 * @param props.onChange Change handler.
 */
const ToggleSwitch = ( props: {
	checked: boolean;
	label: string;
	onChange: ( next: boolean ) => void;
} ) => {
	const { checked, label, onChange } = props;

	return (
		<button
			type="button"
			className={
				checked
					? 'updatebee-wizard-toggle is-on'
					: 'updatebee-wizard-toggle'
			}
			role="switch"
			aria-checked={ checked }
			aria-label={ label }
			onClick={ () => onChange( ! checked ) }
		>
			<span className="updatebee-wizard-toggle__thumb" />
		</button>
	);
};

/**
 * Notification step.
 *
 * @param props                  Step props.
 * @param props.recipientsDiffer Whether stored recipient lists currently differ.
 */
const NotificationsStep = ( props: NotificationsStepProps ) => {
	const { recipientsDiffer } = props;
	const { control, setValue } = useFormContext< WizardFormValues >();
	const watched = useWatch( { control, name: 'notifications' } );
	const values = normalizeNotificationsValues(
		watched ?? defaultNotificationsValues()
	);

	const updateNotifications = ( next: WizardNotificationsValues ) => {
		setValue( 'notifications', next, { shouldDirty: true } );
	};
	const [ recipientError, setRecipientError ] = useState( '' );
	const recipientErrorTimer = useRef< number | undefined >( undefined );

	const clearRecipientError = useCallback( () => {
		if ( undefined !== recipientErrorTimer.current ) {
			window.clearTimeout( recipientErrorTimer.current );
			recipientErrorTimer.current = undefined;
		}
		setRecipientError( '' );
	}, [] );

	const showRecipientError = useCallback( ( message: string ) => {
		setRecipientError( message );
		if ( undefined !== recipientErrorTimer.current ) {
			window.clearTimeout( recipientErrorTimer.current );
		}
		recipientErrorTimer.current = window.setTimeout( () => {
			setRecipientError( '' );
			recipientErrorTimer.current = undefined;
		}, 4000 );
	}, [] );

	useEffect( () => {
		return () => {
			if ( undefined !== recipientErrorTimer.current ) {
				window.clearTimeout( recipientErrorTimer.current );
			}
		};
	}, [] );

	return (
		<div className="updatebee-wizard-notifications">
			<p className="updatebee-wizard-kicker">
				{ __( 'STEP 3 OF 4 · NOTIFICATIONS', 'updatebee' ) }
			</p>
			<h2>
				{ __(
					'What would you like to be notified about?',
					'updatebee'
				) }
			</h2>
			<p className="updatebee-wizard-lead">
				{ __(
					"Choose which notifications you receive and how often you'd like to receive them.",
					'updatebee'
				) }
			</p>
			{ recipientsDiffer && (
				<p className="updatebee-wizard-notifications__notice">
					{ __(
						'Notification recipients currently differ. Continue will apply this list to successes, failures, available updates, and fatals.',
						'updatebee'
					) }
				</p>
			) }
			<section className="updatebee-wizard-notify-card">
				<h3>
					{ __(
						'Enable WordPress automatic update emails',
						'updatebee'
					) }
				</h3>
				<p>
					{ __(
						"Control WordPress's built-in update emails. Disable these to avoid duplicate reports from UpdateBee.",
						'updatebee'
					) }
				</p>
				<Controller
					name="notifications.coreEmails"
					control={ control }
					render={ ( { field } ) => (
						<div
							className="updatebee-wizard-core-emails"
							role="radiogroup"
							aria-label={ __(
								'Enable WordPress automatic update emails',
								'updatebee'
							) }
						>
							<label htmlFor="updatebee-wizard-core-emails-on">
								<input
									id="updatebee-wizard-core-emails-on"
									type="radio"
									name="updatebee-wizard-core-emails"
									checked={ Boolean( field.value ) }
									onChange={ () => field.onChange( true ) }
								/>
								<span>{ __( 'On', 'updatebee' ) }</span>
							</label>
							<label htmlFor="updatebee-wizard-core-emails-off">
								<input
									id="updatebee-wizard-core-emails-off"
									type="radio"
									name="updatebee-wizard-core-emails"
									checked={ ! field.value }
									onChange={ () => field.onChange( false ) }
								/>
								<span>{ __( 'Off', 'updatebee' ) }</span>
							</label>
						</div>
					) }
				/>
			</section>
			<section className="updatebee-wizard-notify-card">
				<h3>
					<MailIcon />
					{ __( 'UpdateBee email notifications', 'updatebee' ) }
				</h3>
				<Controller
					name="notifications.recipients"
					control={ control }
					render={ ( { field } ) => (
						<div className="updatebee-wizard-notify-field">
							<FormTokenField
								label={ __( 'Email recipients', 'updatebee' ) }
								value={ field.value }
								onChange={ ( tokens ) => {
									field.onChange(
										formTokensToStringArray( tokens )
									);
								} }
								onInputChange={ ( value ) => {
									const nextValue = value.trim();
									if (
										'' === nextValue ||
										isEmail( nextValue )
									) {
										clearRecipientError();
									}
								} }
								tokenizeOnSpace={ true }
								tokenizeOnBlur={ true }
								__experimentalValidateInput={ ( token ) => {
									if ( ! isEmail( token ) ) {
										showRecipientError(
											__(
												'Enter a valid email address.',
												'updatebee'
											)
										);
										return false;
									}
									clearRecipientError();
									return true;
								} }
								help={ __(
									'Separate multiple addresses with commas, spaces, or the Enter key.',
									'updatebee'
								) }
							/>
							{ '' !== recipientError && (
								<p
									className="updatebee-wizard-notify-error"
									role="alert"
								>
									{ recipientError }
								</p>
							) }
						</div>
					) }
				/>
				<div className="updatebee-wizard-notify-row">
					<span
						className="updatebee-wizard-notify-row__icon"
						aria-hidden="true"
					>
						<CheckIcon />
					</span>
					<div className="updatebee-wizard-notify-row__copy">
						<strong>
							{ __( 'Successful updates', 'updatebee' ) }
						</strong>
						<p>
							{ __(
								'Receive a report when automatic updates complete successfully.',
								'updatebee'
							) }
						</p>
						{ values.successes && (
							<ReportDeliveryFields
								name="updatebee-wizard-success-delivery"
								value={ values.successDelivery }
								onChange={ ( successDelivery ) =>
									updateNotifications( {
										...values,
										successDelivery,
									} )
								}
							/>
						) }
					</div>
					<ToggleSwitch
						checked={ values.successes }
						label={ __( 'Successful updates', 'updatebee' ) }
						onChange={ ( successes ) =>
							updateNotifications( {
								...values,
								successes,
								successDelivery: successes
									? values.successDelivery
									: 'immediately',
							} )
						}
					/>
				</div>
				<div className="updatebee-wizard-notify-row">
					<span
						className="updatebee-wizard-notify-row__icon"
						aria-hidden="true"
					>
						<AlertIcon />
					</span>
					<div className="updatebee-wizard-notify-row__copy">
						<strong>{ __( 'Failed updates', 'updatebee' ) }</strong>
						<p>
							{ __(
								'Receive a report when automatic updates fail.',
								'updatebee'
							) }
						</p>
						{ values.failures && (
							<ReportDeliveryFields
								name="updatebee-wizard-failure-delivery"
								value={ values.failureDelivery }
								onChange={ ( failureDelivery ) =>
									updateNotifications( {
										...values,
										failureDelivery,
									} )
								}
							/>
						) }
					</div>
					<ToggleSwitch
						checked={ values.failures }
						label={ __( 'Failed updates', 'updatebee' ) }
						onChange={ ( failures ) =>
							updateNotifications( {
								...values,
								failures,
								failureDelivery: failures
									? values.failureDelivery
									: 'immediately',
							} )
						}
					/>
				</div>
				<div className="updatebee-wizard-notify-row">
					<span
						className="updatebee-wizard-notify-row__icon"
						aria-hidden="true"
					>
						<ShieldIcon />
					</span>
					<div className="updatebee-wizard-notify-row__copy">
						<strong>
							{ __( 'Fatal error alerts', 'updatebee' ) }
						</strong>
						<p>
							{ __(
								'Be notified when a PHP fatal error is detected after automatic updates.',
								'updatebee'
							) }
						</p>
						<p className="updatebee-wizard-notify-immediate">
							<BoltIcon />
							{ __(
								'Delivered immediately when detected.',
								'updatebee'
							) }
						</p>
					</div>
					<ToggleSwitch
						checked={ values.fatals }
						label={ __( 'Fatal error alerts', 'updatebee' ) }
						onChange={ ( fatals ) =>
							updateNotifications( {
								...values,
								fatals,
							} )
						}
					/>
				</div>
				<div className="updatebee-wizard-notify-row">
					<span
						className="updatebee-wizard-notify-row__icon"
						aria-hidden="true"
					>
						<PackageIcon />
					</span>
					<div className="updatebee-wizard-notify-row__copy">
						<strong>
							{ __( 'Available updates', 'updatebee' ) }
						</strong>
						<p>
							{ __(
								'Receive a digest of updates waiting to be installed.',
								'updatebee'
							) }
						</p>
						{ values.available && (
							<fieldset className="updatebee-wizard-delivery">
								<legend>
									{ __( 'Delivery', 'updatebee' ) }
								</legend>
								{ (
									[
										[
											'daily',
											__( 'Daily digest', 'updatebee' ),
										],
										[
											'weekly',
											__( 'Weekly digest', 'updatebee' ),
										],
									] as Array<
										[ WizardAvailableDelivery, string ]
									>
								 ).map( ( [ value, label ] ) => (
									<label
										key={ value }
										htmlFor={ `updatebee-wizard-available-delivery-${ value }` }
									>
										<input
											id={ `updatebee-wizard-available-delivery-${ value }` }
											type="radio"
											name="updatebee-wizard-available-delivery"
											checked={
												values.availableDelivery ===
												value
											}
											onChange={ () =>
												updateNotifications( {
													...values,
													availableDelivery: value,
												} )
											}
										/>
										<span>{ label }</span>
									</label>
								) ) }
							</fieldset>
						) }
					</div>
					<ToggleSwitch
						checked={ values.available }
						label={ __( 'Available updates', 'updatebee' ) }
						onChange={ ( available ) =>
							updateNotifications( {
								...values,
								available,
								availableDelivery: available
									? values.availableDelivery
									: 'weekly',
							} )
						}
					/>
				</div>
			</section>
			<p className="updatebee-wizard-schedule-footnote">
				{ __(
					'You can change recipients, delivery times, and other email options later on the Emails tab.',
					'updatebee'
				) }
			</p>
		</div>
	);
};

export default NotificationsStep;
