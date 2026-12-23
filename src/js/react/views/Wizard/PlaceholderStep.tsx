/**
 * Placeholder for wizard steps that are not built yet.
 */
import { __ } from '@wordpress/i18n';
import type { WizardStep } from './wizard-types';

const STEP_COPY: Record<
	Exclude< WizardStep, 'policy' >,
	{ kicker: string; title: string; body: string }
> = {
	scheduling: {
		kicker: __( 'STEP 2 OF 4 · SCHEDULING', 'updatebee' ),
		title: __( 'Scheduling', 'updatebee' ),
		body: __(
			'Scheduling options will be available in a later update. Continue to keep your place in the wizard.',
			'updatebee'
		),
	},
	notifications: {
		kicker: __( 'STEP 3 OF 4 · NOTIFICATIONS', 'updatebee' ),
		title: __( 'Notifications', 'updatebee' ),
		body: __(
			'Notification options will be available in a later update. Continue to keep your place in the wizard.',
			'updatebee'
		),
	},
	security: {
		kicker: __( 'STEP 4 OF 4 · SECURITY', 'updatebee' ),
		title: __( 'Security', 'updatebee' ),
		body: __(
			'Security options will be available in a later update. Finish the wizard to return to UpdateBee.',
			'updatebee'
		),
	},
};

/**
 * Temporary step content.
 *
 * @param props      Step props.
 * @param props.step Current placeholder step.
 */
const PlaceholderStep = ( props: {
	step: Exclude< WizardStep, 'policy' >;
} ) => {
	const copy = STEP_COPY[ props.step ];

	return (
		<div className="updatebee-wizard-placeholder">
			<p className="updatebee-wizard-kicker">{ copy.kicker }</p>
			<h2>{ copy.title }</h2>
			<p className="updatebee-wizard-lead">{ copy.body }</p>
		</div>
	);
};

export default PlaceholderStep;
