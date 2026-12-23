/**
 * Wizard Step 4: delay, security keywords, and vulnerability scanning.
 */
import { __ } from '@wordpress/i18n';
import { Controller, useFormContext, useWatch } from 'react-hook-form';
import { ALL_WEEKDAYS, WEEKDAY_SHORT_LABELS } from './scheduling-form';
import {
	defaultSecurityValues,
	normalizeDelayDays,
	normalizeSecurityValues,
	normalizeScanTime,
} from './security-form';
import { ShieldIcon } from './WizardIcons';
import type { WizardFormValues, WizardSecurityValues } from './wizard-types';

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
 * Clock icon for delayed updates.
 */
const ClockIcon = () => (
	<svg viewBox="0 0 24 24" fill="none" aria-hidden="true" focusable="false">
		<circle
			cx="12"
			cy="12"
			r="8.25"
			stroke="currentColor"
			strokeWidth="1.7"
		/>
		<path
			d="M12 8v4.2l2.6 1.6"
			stroke="currentColor"
			strokeWidth="1.7"
			strokeLinecap="round"
			strokeLinejoin="round"
		/>
	</svg>
);

/**
 * Magnifying glass icon for vulnerability scanning.
 */
const ScanIcon = () => (
	<svg viewBox="0 0 24 24" fill="none" aria-hidden="true" focusable="false">
		<circle
			cx="11"
			cy="11"
			r="6.25"
			stroke="currentColor"
			strokeWidth="1.7"
		/>
		<path
			d="m16 16 3.5 3.5"
			stroke="currentColor"
			strokeWidth="1.7"
			strokeLinecap="round"
		/>
	</svg>
);

/**
 * Security step.
 */
const SecurityStep = () => {
	const { control, setValue } = useFormContext< WizardFormValues >();
	const watched = useWatch( { control, name: 'security' } );
	const values = normalizeSecurityValues(
		watched ?? defaultSecurityValues()
	);

	const updateSecurity = ( next: WizardSecurityValues ) => {
		setValue( 'security', next, { shouldDirty: true } );
	};

	return (
		<div className="updatebee-wizard-security">
			<p className="updatebee-wizard-kicker">
				{ __( 'STEP 4 OF 4 · SECURITY', 'updatebee' ) }
			</p>
			<h2>
				{ __(
					'How should UpdateBee handle security-sensitive updates?',
					'updatebee'
				) }
			</h2>
			<p className="updatebee-wizard-lead">
				{ __(
					'Delay plugin and theme updates, let security notices skip that delay, and scan for known vulnerabilities.',
					'updatebee'
				) }
			</p>
			<section className="updatebee-wizard-notify-card">
				<h3>
					<ClockIcon />
					{ __( 'Delay automatic updates', 'updatebee' ) }
				</h3>
				<p>
					{ __(
						'Wait before installing plugin and theme updates. Use 0 for no delay.',
						'updatebee'
					) }
				</p>
				<Controller
					name="security.delayUpdates"
					control={ control }
					render={ ( { field } ) => (
						<div className="updatebee-wizard-security-field">
							<label htmlFor="updatebee-wizard-delay-days">
								{ __( 'Delay in days', 'updatebee' ) }
							</label>
							<input
								id="updatebee-wizard-delay-days"
								type="number"
								min={ 0 }
								step={ 1 }
								value={ String( field.value ?? 0 ) }
								onChange={ ( event ) =>
									field.onChange(
										normalizeDelayDays( event.target.value )
									)
								}
							/>
							<p className="updatebee-wizard-schedule-help">
								{ __(
									'0 means no delay. Individual plugins and themes can override this later.',
									'updatebee'
								) }
							</p>
						</div>
					) }
				/>
				<p className="updatebee-wizard-security-warning">
					{ __(
						'Warning: If an update is fixing a security issue, then your site will be unfixed for the time of the delay.',
						'updatebee'
					) }
				</p>
			</section>
			<section className="updatebee-wizard-notify-card">
				<div className="updatebee-wizard-security-row">
					<span
						className="updatebee-wizard-notify-row__icon"
						aria-hidden="true"
					>
						<ShieldIcon />
					</span>
					<div className="updatebee-wizard-notify-row__copy">
						<strong>
							{ __( 'Security keywords', 'updatebee' ) }
						</strong>
						<p>
							{ __(
								'Matching upgrade notices can install without waiting for the delay. Matching is case-insensitive.',
								'updatebee'
							) }
						</p>
					</div>
					<ToggleSwitch
						checked={ values.keywordsEnabled }
						label={ __( 'Security keywords', 'updatebee' ) }
						onChange={ ( keywordsEnabled ) =>
							updateSecurity( {
								...values,
								keywordsEnabled,
							} )
						}
					/>
				</div>
				{ values.keywordsEnabled && (
					<Controller
						name="security.keywords"
						control={ control }
						render={ ( { field } ) => (
							<div className="updatebee-wizard-security-field">
								<label htmlFor="updatebee-wizard-keywords">
									{ __(
										'Keywords, one per line',
										'updatebee'
									) }
								</label>
								<textarea
									id="updatebee-wizard-keywords"
									rows={ 6 }
									value={ field.value ?? '' }
									onChange={ ( event ) =>
										field.onChange( event.target.value )
									}
								/>
								<p className="updatebee-wizard-schedule-help">
									{ __(
										'Enter one keyword per line. Finish requires at least one keyword while this is on.',
										'updatebee'
									) }
								</p>
							</div>
						) }
					/>
				) }
			</section>
			<section className="updatebee-wizard-notify-card">
				<div className="updatebee-wizard-security-row">
					<span
						className="updatebee-wizard-notify-row__icon"
						aria-hidden="true"
					>
						<ScanIcon />
					</span>
					<div className="updatebee-wizard-notify-row__copy">
						<strong>
							{ __( 'Security scanning', 'updatebee' ) }
						</strong>
						<p>
							{ __(
								'Scan plugins and themes for known vulnerabilities. The scan runs every 12 hours from the chosen time.',
								'updatebee'
							) }
						</p>
					</div>
					<ToggleSwitch
						checked={ values.scanEnabled }
						label={ __( 'Security scanning', 'updatebee' ) }
						onChange={ ( scanEnabled ) =>
							updateSecurity( {
								...values,
								scanEnabled,
							} )
						}
					/>
				</div>
				{ values.scanEnabled && (
					<>
						<Controller
							name="security.scanStartTime"
							control={ control }
							render={ ( { field } ) => (
								<div className="updatebee-wizard-security-field">
									<label htmlFor="updatebee-wizard-scan-time">
										{ __( 'Start time', 'updatebee' ) }
									</label>
									<input
										id="updatebee-wizard-scan-time"
										type="time"
										value={ field.value ?? '00:00' }
										onChange={ ( event ) =>
											field.onChange(
												normalizeScanTime(
													event.target.value
												)
											)
										}
									/>
									<p className="updatebee-wizard-schedule-help">
										{ __(
											"All times use your WordPress site's local timezone.",
											'updatebee'
										) }
									</p>
								</div>
							) }
						/>
						<Controller
							name="security.scanDaysList"
							control={ control }
							render={ ( { field } ) => {
								const days = Array.isArray( field.value )
									? field.value
									: [];
								const everyDay = 7 === days.length;

								return (
									<div className="updatebee-wizard-schedule-field">
										<div className="updatebee-wizard-schedule-days-header">
											<span>
												{ __( 'Scan on', 'updatebee' ) }
											</span>
											{ everyDay && (
												<span>
													{ __(
														'Every day',
														'updatebee'
													) }
												</span>
											) }
										</div>
										<div
											className="updatebee-wizard-day-chips"
											role="group"
											aria-label={ __(
												'Scan on',
												'updatebee'
											) }
										>
											{ ALL_WEEKDAYS.map( ( day ) => {
												const selected =
													days.includes( day );
												return (
													<button
														key={ day }
														type="button"
														className={
															selected
																? 'updatebee-wizard-day-chip is-selected'
																: 'updatebee-wizard-day-chip'
														}
														aria-pressed={
															selected
														}
														onClick={ () => {
															const nextDays =
																selected
																	? days.filter(
																			(
																				item
																			) =>
																				item !==
																				day
																		)
																	: [
																			...days,
																			day,
																		].sort(
																			(
																				left,
																				right
																			) =>
																				left -
																				right
																		);
															field.onChange(
																nextDays
															);
														} }
													>
														{
															WEEKDAY_SHORT_LABELS[
																day
															]
														}
													</button>
												);
											} ) }
										</div>
									</div>
								);
							} }
						/>
					</>
				) }
			</section>
			<p className="updatebee-wizard-schedule-footnote">
				{ __(
					'You can change delay, keywords, scanning, alert emails, and Slack or Discord later on the Advanced tab.',
					'updatebee'
				) }
			</p>
		</div>
	);
};

export default SecurityStep;
