/**
 * Setup wizard types.
 */
import type { CronFrequency } from '../Cron/cron-types';

export type WizardStep = 'policy' | 'scheduling' | 'notifications' | 'security';

export type WizardPolicy = 'all' | 'selective' | 'none';

export type WizardCore = 'all' | 'minor' | 'none';

export type WizardAssetChoice = {
	id: string;
	name: string;
	selected: boolean;
	locked: boolean;
};

export type WizardSchedulingValues = {
	schedule: CronFrequency;
	day: string;
	week: string;
	startTime: string;
	dayNum: string;
	daysList: number[];
};

export type WizardReportDelivery = 'immediately' | 'daily' | 'weekly';

export type WizardAvailableDelivery = 'daily' | 'weekly';

export type WizardNotificationsValues = {
	coreEmails: boolean;
	recipients: string[];
	successes: boolean;
	successDelivery: WizardReportDelivery;
	failures: boolean;
	failureDelivery: WizardReportDelivery;
	fatals: boolean;
	available: boolean;
	availableDelivery: WizardAvailableDelivery;
};

export type WizardSecurityValues = {
	delayUpdates: number;
	keywordsEnabled: boolean;
	keywords: string;
	scanEnabled: boolean;
	scanStartTime: string;
	scanDaysList: number[];
};

export type WizardWpCronStatus = {
	constantDefined: boolean;
	constantValue: boolean | null;
};

export type WizardFormValues = {
	policy: WizardPolicy;
	core: WizardCore;
	plugins: string[];
	themes: string[];
	translations: boolean;
	scheduling: WizardSchedulingValues;
	notifications: WizardNotificationsValues;
	security: WizardSecurityValues;
};

export type WizardState = {
	status: string;
	step: WizardStep;
	furthest?: WizardStep;
};

export type WizardScreenData = {
	form: WizardFormValues;
	plugins: WizardAssetChoice[];
	themes: WizardAssetChoice[];
	showTranslations: boolean;
	schedulesDiffer: boolean;
	wpCronStatus: WizardWpCronStatus;
	recipientsDiffer: boolean;
	wizard: WizardState;
};

export const WIZARD_STEPS: WizardStep[] = [
	'policy',
	'scheduling',
	'notifications',
	'security',
];

/**
 * Whether a value is a known wizard step.
 *
 * @param value Candidate step.
 * @return True when the value is a wizard step.
 */
export const isWizardStep = ( value: string ): value is WizardStep =>
	WIZARD_STEPS.includes( value as WizardStep );
