/**
 * Setup wizard admin-ajax helpers.
 */
import sendCommand from '../../../utils/SendCommand';
import type {
	WizardFormValues,
	WizardNotificationsValues,
	WizardSchedulingValues,
	WizardSecurityValues,
	WizardScreenData,
	WizardState,
	WizardStep,
} from './wizard-types';

type WizardSaveResponse = {
	wizard: WizardState;
	form?: WizardFormValues;
};

type WizardRedirectResponse = {
	wizard: WizardState;
	redirectUrl: string;
};

/**
 * Load Step 1 data and wizard progress.
 *
 * @return Wizard screen payload.
 */
export const loadWizard = async (): Promise< WizardScreenData > => {
	const response = await sendCommand< WizardScreenData >(
		'updatebee_wizard_load',
		{
			nonce: updatebeeWizard.loadNonce,
		}
	);
	const data = response.data?.data;
	if ( ! data ) {
		throw new Error( 'Invalid response.' );
	}

	return data;
};

/**
 * Save Update Policy choices and advance the wizard.
 *
 * @param values Current form values.
 * @return Saved wizard state.
 */
export const saveWizardPolicy = async (
	values: WizardFormValues
): Promise< WizardSaveResponse > => {
	const response = await sendCommand< WizardSaveResponse >(
		'updatebee_wizard_save_policy',
		{
			nonce: updatebeeWizard.saveNonce,
			policy: values.policy,
			core: values.core,
			plugins: values.plugins,
			themes: values.themes,
			translations: values.translations ? '1' : '0',
		},
		{ allowEmptyArrays: true }
	);
	const data = response.data?.data;
	if ( ! data?.wizard ) {
		throw new Error( 'Invalid response.' );
	}

	return data;
};

/**
 * Save the shared update schedule and advance the wizard.
 *
 * @param values Current scheduling form values.
 * @return Saved wizard state.
 */
export const saveWizardScheduling = async (
	values: WizardSchedulingValues
): Promise< WizardSaveResponse > => {
	const response = await sendCommand< WizardSaveResponse >(
		'updatebee_wizard_save_scheduling',
		{
			nonce: updatebeeWizard.saveSchedulingNonce,
			schedule: values.schedule,
			day: values.day,
			week: values.week,
			start_time: values.startTime,
			day_num: values.dayNum,
			days_list: values.daysList,
		},
		{ allowEmptyArrays: true }
	);
	const data = response.data?.data;
	if ( ! data?.wizard ) {
		throw new Error( 'Invalid response.' );
	}

	return data;
};

/**
 * Save notification choices and advance the wizard.
 *
 * @param values Current notification form values.
 * @return Saved wizard state.
 */
export const saveWizardNotifications = async (
	values: WizardNotificationsValues
): Promise< WizardSaveResponse > => {
	const response = await sendCommand< WizardSaveResponse >(
		'updatebee_wizard_save_notifications',
		{
			nonce: updatebeeWizard.saveNotificationsNonce,
			core_emails: values.coreEmails ? '1' : '0',
			recipients: values.recipients,
			successes: values.successes ? '1' : '0',
			success_delivery: values.successDelivery,
			failures: values.failures ? '1' : '0',
			failure_delivery: values.failureDelivery,
			fatals: values.fatals ? '1' : '0',
			available: values.available ? '1' : '0',
			available_delivery: values.availableDelivery,
		},
		{ allowEmptyArrays: true }
	);
	const data = response.data?.data;
	if ( ! data?.wizard ) {
		throw new Error( 'Invalid response.' );
	}

	return data;
};

/**
 * Save security choices. The wizard stays on Security until Finish completes it.
 *
 * @param values Current security form values.
 * @return Saved wizard state.
 */
export const saveWizardSecurity = async (
	values: WizardSecurityValues
): Promise< WizardSaveResponse > => {
	const response = await sendCommand< WizardSaveResponse >(
		'updatebee_wizard_save_security',
		{
			nonce: updatebeeWizard.saveSecurityNonce,
			delay_updates: values.delayUpdates,
			keywords_enabled: values.keywordsEnabled ? '1' : '0',
			keywords: values.keywords,
			scan_enabled: values.scanEnabled ? '1' : '0',
			scan_start_time: values.scanStartTime,
			scan_days_list: values.scanDaysList,
		},
		{ allowEmptyArrays: true }
	);
	const data = response.data?.data;
	if ( ! data?.wizard ) {
		throw new Error( 'Invalid response.' );
	}

	return data;
};

/**
 * Persist the current wizard step.
 *
 * @param step Next step.
 * @return Saved wizard state.
 */
export const setWizardStep = async (
	step: WizardStep
): Promise< WizardState > => {
	const response = await sendCommand< { wizard: WizardState } >(
		'updatebee_wizard_set_step',
		{
			nonce: updatebeeWizard.stepNonce,
			step,
		}
	);
	const data = response.data?.data?.wizard;
	if ( ! data ) {
		throw new Error( 'Invalid response.' );
	}

	return data;
};

/**
 * Skip the wizard.
 *
 * @return Redirect URL after skipping.
 */
export const skipWizard = async (): Promise< string > => {
	const response = await sendCommand< WizardRedirectResponse >(
		'updatebee_wizard_skip',
		{
			nonce: updatebeeWizard.skipNonce,
		}
	);
	const url = response.data?.data?.redirectUrl;
	if ( ! url ) {
		throw new Error( 'Invalid response.' );
	}

	return url;
};

/**
 * Finish the wizard.
 *
 * @return Redirect URL after completion.
 */
export const completeWizard = async (): Promise< string > => {
	const response = await sendCommand< WizardRedirectResponse >(
		'updatebee_wizard_complete',
		{
			nonce: updatebeeWizard.completeNonce,
		}
	);
	const url = response.data?.data?.redirectUrl;
	if ( ! url ) {
		throw new Error( 'Invalid response.' );
	}

	return url;
};
