/**
 * Wizard notification form helpers.
 */
import validateEmail from '../../../utils/validateEmail';
import type {
	WizardAvailableDelivery,
	WizardNotificationsValues,
	WizardReportDelivery,
} from './wizard-types';

const REPORT_DELIVERIES: WizardReportDelivery[] = [
	'immediately',
	'daily',
	'weekly',
];

const AVAILABLE_DELIVERIES: WizardAvailableDelivery[] = [ 'daily', 'weekly' ];

/**
 * Plugin defaults for a wizard that has never saved report options.
 *
 * Core emails start Off. Fatals start On. The recipient field is filled by PHP.
 */
export const defaultNotificationsValues = (): WizardNotificationsValues => ( {
	coreEmails: false,
	recipients: [],
	successes: false,
	successDelivery: 'immediately',
	failures: false,
	failureDelivery: 'immediately',
	fatals: true,
	available: false,
	availableDelivery: 'weekly',
} );

/**
 * Normalize recipient tokens or a comma-separated string into addresses.
 *
 * @param value Recipient list or field text.
 * @return Address list.
 */
export const parseRecipients = ( value: string | string[] ): string[] => {
	const parts = Array.isArray( value ) ? value : value.split( ',' );

	return parts
		.map( ( email ) => email.trim() )
		.filter( ( email ) => '' !== email );
};

/**
 * Whether every recipient is a valid email address.
 *
 * @param value Recipient list or field text.
 * @return True when the list is empty or every address is valid.
 */
export const recipientsAreValid = ( value: string | string[] ): boolean =>
	parseRecipients( value ).every( ( email ) => validateEmail( email ) );

/**
 * Whether any UpdateBee notification is on and therefore needs a recipient.
 *
 * @param values Notification form values.
 * @return True when a recipient is required.
 */
export const notificationsNeedRecipients = (
	values: WizardNotificationsValues
): boolean =>
	values.successes || values.failures || values.fatals || values.available;

/**
 * Normalize a loaded notifications payload into form values.
 *
 * @param value Candidate notification values.
 * @return Notification form values.
 */
export const normalizeNotificationsValues = (
	value: Partial< WizardNotificationsValues > | undefined
): WizardNotificationsValues => {
	const defaults = defaultNotificationsValues();
	if ( ! value ) {
		return defaults;
	}

	const successDelivery = REPORT_DELIVERIES.includes(
		value.successDelivery as WizardReportDelivery
	)
		? ( value.successDelivery as WizardReportDelivery )
		: defaults.successDelivery;
	const failureDelivery = REPORT_DELIVERIES.includes(
		value.failureDelivery as WizardReportDelivery
	)
		? ( value.failureDelivery as WizardReportDelivery )
		: defaults.failureDelivery;
	const availableDelivery = AVAILABLE_DELIVERIES.includes(
		value.availableDelivery as WizardAvailableDelivery
	)
		? ( value.availableDelivery as WizardAvailableDelivery )
		: defaults.availableDelivery;

	return {
		coreEmails: Boolean( value.coreEmails ),
		recipients: parseRecipients( value.recipients ?? defaults.recipients ),
		successes: Boolean( value.successes ),
		successDelivery,
		failures: Boolean( value.failures ),
		failureDelivery,
		fatals:
			undefined === value.fatals
				? defaults.fatals
				: Boolean( value.fatals ),
		available: Boolean( value.available ),
		availableDelivery,
	};
};
