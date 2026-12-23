/**
 * Wizard Step 2: shared update schedule.
 */
import { __ } from '@wordpress/i18n';
import { Controller, useFormContext, useWatch } from 'react-hook-form';
import { scheduleUsesWeekdays, WEEKDAY_OPTIONS } from '../Cron/cron-form-utils';
import type { CronFrequency } from '../Cron/cron-types';
import {
	ALL_WEEKDAYS,
	defaultSchedulingValues,
	defaultStoredDaysForSchedule,
	FREQUENCY_OPTIONS,
	runDaysFromStored,
	scheduleSummary,
	storedDaysFromRunDays,
	WEEKDAY_SHORT_LABELS,
} from './scheduling-form';
import { CalendarIcon, CheckIcon } from './WizardIcons';
import type {
	WizardFormValues,
	WizardSchedulingValues,
	WizardWpCronStatus,
} from './wizard-types';

type SchedulingStepProps = {
	wpCronStatus: WizardWpCronStatus;
	schedulesDiffer: boolean;
};

const WEEKDAY_NAMES = [
	'sunday',
	'monday',
	'tuesday',
	'wednesday',
	'thursday',
	'friday',
	'saturday',
];

/**
 * Compact WordPress cron status banner.
 *
 * @param props              Banner props.
 * @param props.wpCronStatus Localized constant snapshot.
 */
const CronStatusBanner = ( props: { wpCronStatus: WizardWpCronStatus } ) => {
	const disabled =
		props.wpCronStatus.constantDefined &&
		true === props.wpCronStatus.constantValue;

	return (
		<div
			className={
				disabled
					? 'updatebee-wizard-cron-status is-warning'
					: 'updatebee-wizard-cron-status is-success'
			}
			role="status"
		>
			<span
				className="updatebee-wizard-cron-status__icon"
				aria-hidden="true"
			>
				<CheckIcon />
			</span>
			<div>
				<strong>
					{ disabled
						? __( 'WordPress cron is disabled', 'updatebee' )
						: __( 'WordPress cron is enabled', 'updatebee' ) }
				</strong>
				<p>
					{ disabled
						? __(
								'Page visits will not run scheduled updates unless a server cron is configured.',
								'updatebee'
							)
						: __(
								'Page visits can trigger scheduled updates.',
								'updatebee'
							) }
				</p>
			</div>
		</div>
	);
};

/**
 * Shared scheduling step.
 *
 * @param props                 Step props.
 * @param props.wpCronStatus    WordPress cron status.
 * @param props.schedulesDiffer Whether core, plugin, and theme schedules currently differ.
 */
const SchedulingStep = ( props: SchedulingStepProps ) => {
	const { wpCronStatus, schedulesDiffer } = props;
	const { control, setValue } = useFormContext< WizardFormValues >();
	const scheduling = useWatch( { control, name: 'scheduling' } );
	const values = scheduling ?? defaultSchedulingValues();
	const showWeekdays = scheduleUsesWeekdays( values.schedule );
	const showDaySelect =
		'weekly' === values.schedule || 'two-weeks' === values.schedule;
	const showWeekSelect = 'two-weeks' === values.schedule;
	const showDayNum = 'monthly' === values.schedule;
	const runDays = runDaysFromStored( values.schedule, values.daysList );
	const everyDay = 7 === runDays.length;
	const dayNumbers = Array.from( { length: 28 }, ( _, index ) => index + 1 );

	const updateScheduling = ( next: WizardSchedulingValues ) => {
		setValue( 'scheduling', next, { shouldDirty: true } );
	};

	return (
		<div className="updatebee-wizard-scheduling">
			<p className="updatebee-wizard-kicker">
				{ __( 'STEP 2 OF 4 · SCHEDULING', 'updatebee' ) }
			</p>
			<h2>{ __( 'When should automatic updates run?', 'updatebee' ) }</h2>
			<p className="updatebee-wizard-lead">
				{ __(
					'Choose a schedule that works best for your website. We recommend running updates during periods of low traffic.',
					'updatebee'
				) }
			</p>
			<CronStatusBanner wpCronStatus={ wpCronStatus } />
			{ schedulesDiffer && (
				<p className="updatebee-wizard-scheduling__notice">
					{ __(
						'Core, plugin, and theme schedules currently differ. Continue will apply this one schedule to all three.',
						'updatebee'
					) }
				</p>
			) }
			<section className="updatebee-wizard-schedule-card">
				<h3>{ __( 'Update schedule', 'updatebee' ) }</h3>
				<p>
					{ __(
						'Applies to WordPress core, plugins and themes.',
						'updatebee'
					) }
				</p>
				<Controller
					name="scheduling.schedule"
					control={ control }
					render={ ( { field } ) => (
						<div className="updatebee-wizard-schedule-field">
							<label htmlFor="updatebee-wizard-frequency">
								{ __( 'Frequency', 'updatebee' ) }
							</label>
							<select
								id="updatebee-wizard-frequency"
								value={ field.value }
								onChange={ ( event ) => {
									const schedule = event.target
										.value as CronFrequency;
									updateScheduling( {
										...values,
										schedule,
										daysList:
											defaultStoredDaysForSchedule(
												schedule
											),
									} );
								} }
							>
								{ FREQUENCY_OPTIONS.map( ( option ) => (
									<option
										key={ option.value }
										value={ option.value }
									>
										{ option.label }
									</option>
								) ) }
							</select>
						</div>
					) }
				/>
				<Controller
					name="scheduling.startTime"
					control={ control }
					render={ ( { field } ) => (
						<div className="updatebee-wizard-schedule-field">
							<label htmlFor="updatebee-wizard-time">
								{ __( 'Preferred update time', 'updatebee' ) }
							</label>
							<input
								id="updatebee-wizard-time"
								type="time"
								value={ field.value }
								onChange={ ( event ) =>
									field.onChange( event.target.value )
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
				{ showWeekdays && (
					<Controller
						name="scheduling.daysList"
						control={ control }
						render={ () => (
							<div className="updatebee-wizard-schedule-field">
								<div className="updatebee-wizard-schedule-days-header">
									<span>
										{ __( 'Run updates on', 'updatebee' ) }
									</span>
									{ everyDay && (
										<span>
											{ __( 'Every day', 'updatebee' ) }
										</span>
									) }
								</div>
								<div
									className="updatebee-wizard-day-chips"
									role="group"
									aria-label={ __(
										'Run updates on',
										'updatebee'
									) }
								>
									{ ALL_WEEKDAYS.map( ( day ) => {
										const selected =
											runDays.includes( day );
										return (
											<button
												key={ day }
												type="button"
												className={
													selected
														? 'updatebee-wizard-day-chip is-selected'
														: 'updatebee-wizard-day-chip'
												}
												aria-pressed={ selected }
												onClick={ () => {
													const nextRunDays = selected
														? runDays.filter(
																( item ) =>
																	item !== day
															)
														: [
																...runDays,
																day,
															].sort(
																(
																	left,
																	right
																) =>
																	left - right
															);
													updateScheduling( {
														...values,
														daysList:
															storedDaysFromRunDays(
																values.schedule,
																nextRunDays
															),
													} );
												} }
											>
												{ WEEKDAY_SHORT_LABELS[ day ] }
											</button>
										);
									} ) }
								</div>
							</div>
						) }
					/>
				) }
				{ showDaySelect && (
					<Controller
						name="scheduling.day"
						control={ control }
						render={ ( { field } ) => (
							<div className="updatebee-wizard-schedule-field">
								<label htmlFor="updatebee-wizard-day">
									{ __( 'Day of week', 'updatebee' ) }
								</label>
								<select
									id="updatebee-wizard-day"
									value={ field.value }
									onChange={ ( event ) =>
										field.onChange( event.target.value )
									}
								>
									{ WEEKDAY_NAMES.map( ( day, index ) => (
										<option key={ day } value={ day }>
											{ WEEKDAY_OPTIONS[ index ]?.label ??
												day }
										</option>
									) ) }
								</select>
							</div>
						) }
					/>
				) }
				{ showWeekSelect && (
					<Controller
						name="scheduling.week"
						control={ control }
						render={ ( { field } ) => (
							<div className="updatebee-wizard-schedule-field">
								<label htmlFor="updatebee-wizard-week">
									{ __( 'Week', 'updatebee' ) }
								</label>
								<select
									id="updatebee-wizard-week"
									value={ field.value }
									onChange={ ( event ) =>
										field.onChange( event.target.value )
									}
								>
									<option value="1">
										{ __( 'Week one', 'updatebee' ) }
									</option>
									<option value="2">
										{ __( 'Week two', 'updatebee' ) }
									</option>
								</select>
							</div>
						) }
					/>
				) }
				{ showDayNum && (
					<Controller
						name="scheduling.dayNum"
						control={ control }
						render={ ( { field } ) => (
							<div className="updatebee-wizard-schedule-field">
								<label htmlFor="updatebee-wizard-day-num">
									{ __( 'Day of month', 'updatebee' ) }
								</label>
								<select
									id="updatebee-wizard-day-num"
									value={ field.value }
									onChange={ ( event ) =>
										field.onChange( event.target.value )
									}
								>
									{ dayNumbers.map( ( day ) => (
										<option
											key={ day }
											value={ String( day ) }
										>
											{ day }
										</option>
									) ) }
								</select>
							</div>
						) }
					/>
				) }
			</section>
			<section className="updatebee-wizard-schedule-summary">
				<h3>
					<CalendarIcon />
					{ __( 'Your update schedule', 'updatebee' ) }
				</h3>
				<p>{ scheduleSummary( values ) }</p>
			</section>
			<p className="updatebee-wizard-schedule-footnote">
				{ __(
					"You can configure separate schedules for WordPress core, plugins and themes later in UpdateBee's scheduling settings.",
					'updatebee'
				) }
			</p>
		</div>
	);
};

export default SchedulingStep;
