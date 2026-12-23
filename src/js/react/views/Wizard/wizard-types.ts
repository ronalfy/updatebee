/**
 * Setup wizard types.
 */

export type WizardStep = 'policy' | 'scheduling' | 'notifications' | 'security';

export type WizardPolicy = 'all' | 'selective' | 'none';

export type WizardCore = 'all' | 'minor' | 'none';

export type WizardAssetChoice = {
	id: string;
	name: string;
	selected: boolean;
	locked: boolean;
};

export type WizardFormValues = {
	policy: WizardPolicy;
	core: WizardCore;
	plugins: string[];
	themes: string[];
	translations: boolean;
};

export type WizardState = {
	status: string;
	step: WizardStep;
};

export type WizardScreenData = {
	form: WizardFormValues;
	plugins: WizardAssetChoice[];
	themes: WizardAssetChoice[];
	showTranslations: boolean;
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
