/**
 * Wizard scheduling form helpers.
 */
import { __ } from '@wordpress/i18n';
import { scheduleUsesWeekdays, WEEKDAY_OPTIONS } from '../Cron/cron-form-utils';
import type { CronFrequency } from '../Cron/cron-types';
import type { WizardSchedulingValues } from './wizard-types';

export const ALL_WEEKDAYS: number[] = [ 1, 2, 3, 4, 5, 6, 7 ];

export const FREQUENCY_OPTIONS: Array< {
	value: CronFrequency;
	label: string;
} > = [
	{ value: 'hourly', label: __( 'Hourly', 'updatebee' ) },
	{ value: 'two-hours', label: __( 'Every two hours', 'updatebee' ) },
	{ value: 'three-hours', label: __( 'Every three hours', 'updatebee' ) },
	{ value: 'six-hours', label: __( 'Every six hours', 'updatebee' ) },
	{ value: 'twelve-hours', label: __( 'Every twelve hours', 'updatebee' ) },
	{ value: 'daily', label: __( 'Once daily', 'updatebee' ) },
	{ value: 'weekly', label: __( 'Once weekly', 'updatebee' ) },
	{ value: 'two-weeks', label: __( 'Every two weeks', 'updatebee' ) },
	{ value: 'monthly', label: __( 'Once a month', 'updatebee' ) },
];

export const WEEKDAY_SHORT_LABELS: Record< number, string > = {
	1: __( 'Sun', 'updatebee' ),
	2: __( 'Mon', 'updatebee' ),
	3: __( 'Tue', 'updatebee' ),
	4: __( 'Wed', 'updatebee' ),
	5: __( 'Thu', 'updatebee' ),
	6: __( 'Fri', 'updatebee' ),
	7: __( 'Sat', 'updatebee' ),
};

/**
 * Wizard mockup defaults: once daily at 03:00, every day.
 */
export const defaultSchedulingValues = (): WizardSchedulingValues => ( {
	schedule: 'daily',
	day: 'sunday',
	week: '1',
	startTime: '03:00',
	dayNum: '1',
	daysList: [],
} );

const FREQUENCY_SLUGS: CronFrequency[] = FREQUENCY_OPTIONS.map(
	( option ) => option.value
);

/**
 * Normalize a loaded scheduling payload into form values.
 *
 * @param value Candidate scheduling values.
 * @return Scheduling form values.
 */
export const normalizeSchedulingValues = (
	value: Partial< WizardSchedulingValues > | undefined
): WizardSchedulingValues => {
	const defaults = defaultSchedulingValues();
	if ( ! value ) {
		return defaults;
	}

	const schedule = FREQUENCY_SLUGS.includes( value.schedule as CronFrequency )
		? ( value.schedule as CronFrequency )
		: defaults.schedule;
	const daysList = Array.isArray( value.daysList )
		? value.daysList
				.map( ( day ) => Number( day ) )
				.filter( ( day ) => day >= 1 && day <= 7 )
		: defaultStoredDaysForSchedule( schedule );

	return {
		schedule,
		day: value.day ?? defaults.day,
		week: value.week ?? defaults.week,
		startTime: value.startTime ?? defaults.startTime,
		dayNum: value.dayNum ?? defaults.dayNum,
		daysList,
	};
};

/**
 * Convert a stored days list into the days updates should run.
 *
 * Daily storage is an except-list. Other weekday schedules store an allow-list.
 *
 * @param schedule Cron frequency.
 * @param daysList Stored days list.
 * @return Day numbers from 1 (Sunday) to 7 (Saturday).
 */
export const runDaysFromStored = (
	schedule: CronFrequency,
	daysList: number[]
): number[] => {
	if ( 'daily' === schedule ) {
		return ALL_WEEKDAYS.filter( ( day ) => ! daysList.includes( day ) );
	}

	if ( scheduleUsesWeekdays( schedule ) ) {
		return ALL_WEEKDAYS.filter( ( day ) => daysList.includes( day ) );
	}

	return [ ...ALL_WEEKDAYS ];
};

/**
 * Convert selected run days into the stored days list.
 *
 * @param schedule Cron frequency.
 * @param runDays  Days updates should run.
 * @return Stored days list.
 */
export const storedDaysFromRunDays = (
	schedule: CronFrequency,
	runDays: number[]
): number[] => {
	const selected = ALL_WEEKDAYS.filter( ( day ) => runDays.includes( day ) );

	if ( 'daily' === schedule ) {
		return ALL_WEEKDAYS.filter( ( day ) => ! selected.includes( day ) );
	}

	if ( scheduleUsesWeekdays( schedule ) ) {
		return selected;
	}

	return [ ...ALL_WEEKDAYS ];
};

/**
 * Default stored days list after a frequency change.
 *
 * @param schedule Cron frequency.
 * @return Stored days list.
 */
export const defaultStoredDaysForSchedule = (
	schedule: CronFrequency
): number[] => storedDaysFromRunDays( schedule, ALL_WEEKDAYS );

/**
 * Whether the current weekday selection can run updates.
 *
 * @param values Scheduling form values.
 * @return True when at least one run day is selected, or weekdays do not apply.
 */
export const hasRunnableDays = ( values: WizardSchedulingValues ): boolean => {
	if ( ! scheduleUsesWeekdays( values.schedule ) ) {
		return true;
	}

	return runDaysFromStored( values.schedule, values.daysList ).length > 0;
};

/**
 * Frequency label for the live summary.
 *
 * @param schedule Cron frequency.
 * @return Translated frequency label.
 */
export const frequencyLabel = ( schedule: CronFrequency ): string => {
	const match = FREQUENCY_OPTIONS.find(
		( option ) => option.value === schedule
	);
	return match ? match.label : schedule;
};

/**
 * Weekday name for weekly summaries.
 *
 * @param day Weekday slug.
 * @return Translated weekday name.
 */
const weekdayName = ( day: string ): string => {
	const names = [
		'sunday',
		'monday',
		'tuesday',
		'wednesday',
		'thursday',
		'friday',
		'saturday',
	];
	const index = names.indexOf( day );
	const match = WEEKDAY_OPTIONS.find(
		( option ) => option.value === index + 1
	);

	return match ? match.label : day;
};

/**
 * Live summary of the shared update schedule.
 *
 * @param values Scheduling form values.
 * @return Summary text.
 */
export const scheduleSummary = ( values: WizardSchedulingValues ): string => {
	const parts = [ frequencyLabel( values.schedule ), values.startTime ];

	if ( scheduleUsesWeekdays( values.schedule ) ) {
		const runDays = runDaysFromStored( values.schedule, values.daysList );
		if ( 7 === runDays.length ) {
			parts.push( __( 'Every day', 'updatebee' ) );
		} else if ( 0 === runDays.length ) {
			parts.push( __( 'No days selected', 'updatebee' ) );
		} else {
			parts.push(
				runDays
					.map(
						( day ) => WEEKDAY_SHORT_LABELS[ day ] ?? String( day )
					)
					.join( ', ' )
			);
		}
	} else if ( 'weekly' === values.schedule ) {
		parts.push( weekdayName( values.day ) );
	} else if ( 'two-weeks' === values.schedule ) {
		parts.push(
			`${ weekdayName( values.day ) } · ${
				'2' === values.week
					? __( 'Week two', 'updatebee' )
					: __( 'Week one', 'updatebee' )
			}`
		);
	} else if ( 'monthly' === values.schedule ) {
		parts.push( `${ __( 'Day', 'updatebee' ) } ${ values.dayNum }` );
	}

	return parts.join( ' · ' );
};
