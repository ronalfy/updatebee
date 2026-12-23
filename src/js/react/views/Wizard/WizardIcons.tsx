/**
 * Line icons used by the setup wizard chrome and policy cards.
 */
import type { ReactNode } from 'react';
import type { WizardPolicy, WizardStep } from './wizard-types';

type IconProps = {
	className?: string;
};

/**
 * Shared SVG wrapper for wizard line icons.
 *
 * @param props           Icon props.
 * @param props.className Optional class name.
 * @param props.children  SVG paths.
 */
const LineIcon = ( props: IconProps & { children: ReactNode } ) => {
	const { className, children } = props;

	return (
		<svg
			className={ className }
			viewBox="0 0 24 24"
			fill="none"
			aria-hidden="true"
			focusable="false"
		>
			{ children }
		</svg>
	);
};

/**
 * Circular arrows used for updates.
 *
 * @param props           Icon props.
 * @param props.className Optional class name.
 */
export const RefreshIcon = ( props: IconProps ) => (
	<LineIcon className={ props.className }>
		<path
			d="M20 12a8 8 0 0 1-13.66 5.66"
			stroke="currentColor"
			strokeWidth="1.7"
			strokeLinecap="round"
		/>
		<path
			d="M4 12a8 8 0 0 1 13.66-5.66"
			stroke="currentColor"
			strokeWidth="1.7"
			strokeLinecap="round"
		/>
		<path
			d="M16.5 4.5H20V8"
			stroke="currentColor"
			strokeWidth="1.7"
			strokeLinecap="round"
			strokeLinejoin="round"
		/>
		<path
			d="M7.5 19.5H4V16"
			stroke="currentColor"
			strokeWidth="1.7"
			strokeLinecap="round"
			strokeLinejoin="round"
		/>
	</LineIcon>
);

/**
 * Calendar with a small clock, used for Scheduling.
 *
 * @param props           Icon props.
 * @param props.className Optional class name.
 */
export const CalendarIcon = ( props: IconProps ) => (
	<LineIcon className={ props.className }>
		<rect
			x="3.5"
			y="5"
			width="13"
			height="13"
			rx="2"
			stroke="currentColor"
			strokeWidth="1.7"
		/>
		<path
			d="M3.5 9h13"
			stroke="currentColor"
			strokeWidth="1.7"
			strokeLinecap="round"
		/>
		<path
			d="M7.5 3.5v3"
			stroke="currentColor"
			strokeWidth="1.7"
			strokeLinecap="round"
		/>
		<path
			d="M12.5 3.5v3"
			stroke="currentColor"
			strokeWidth="1.7"
			strokeLinecap="round"
		/>
		<circle
			cx="16.5"
			cy="16.5"
			r="4"
			stroke="currentColor"
			strokeWidth="1.7"
		/>
		<path
			d="M16.5 14.8v1.9l1.3.8"
			stroke="currentColor"
			strokeWidth="1.7"
			strokeLinecap="round"
			strokeLinejoin="round"
		/>
	</LineIcon>
);

/**
 * Bell used for Notifications.
 *
 * @param props           Icon props.
 * @param props.className Optional class name.
 */
export const BellIcon = ( props: IconProps ) => (
	<LineIcon className={ props.className }>
		<path
			d="M6.2 16.5h11.6c-.7-1-1.3-2.1-1.3-4.2 0-2.7-1.7-4.8-4.5-4.8s-4.5 2.1-4.5 4.8c0 2.1-.6 3.2-1.3 4.2Z"
			stroke="currentColor"
			strokeWidth="1.7"
			strokeLinejoin="round"
		/>
		<path
			d="M10 16.5a2 2 0 0 0 4 0"
			stroke="currentColor"
			strokeWidth="1.7"
			strokeLinecap="round"
		/>
		<path
			d="M12 5.2V4"
			stroke="currentColor"
			strokeWidth="1.7"
			strokeLinecap="round"
		/>
	</LineIcon>
);

/**
 * Shield with a check, used for Security.
 *
 * @param props           Icon props.
 * @param props.className Optional class name.
 */
export const ShieldIcon = ( props: IconProps ) => (
	<LineIcon className={ props.className }>
		<path
			d="M12 3.5 19 6.2v5.3c0 4.2-2.8 7.2-7 8.5-4.2-1.3-7-4.3-7-8.5V6.2L12 3.5Z"
			stroke="currentColor"
			strokeWidth="1.7"
			strokeLinejoin="round"
		/>
		<path
			d="m9.2 12.1 1.9 1.9 3.8-4"
			stroke="currentColor"
			strokeWidth="1.7"
			strokeLinecap="round"
			strokeLinejoin="round"
		/>
	</LineIcon>
);

/**
 * Horizontal sliders used for Update Selectively.
 *
 * @param props           Icon props.
 * @param props.className Optional class name.
 */
export const SlidersIcon = ( props: IconProps ) => (
	<LineIcon className={ props.className }>
		<path
			d="M4 7h16"
			stroke="currentColor"
			strokeWidth="1.7"
			strokeLinecap="round"
		/>
		<path
			d="M4 12h16"
			stroke="currentColor"
			strokeWidth="1.7"
			strokeLinecap="round"
		/>
		<path
			d="M4 17h16"
			stroke="currentColor"
			strokeWidth="1.7"
			strokeLinecap="round"
		/>
		<circle cx="9" cy="7" r="1.7" fill="currentColor" />
		<circle cx="15" cy="12" r="1.7" fill="currentColor" />
		<circle cx="8" cy="17" r="1.7" fill="currentColor" />
	</LineIcon>
);

/**
 * Raised hand used for manual updates.
 *
 * @param props           Icon props.
 * @param props.className Optional class name.
 */
export const HandIcon = ( props: IconProps ) => (
	<LineIcon className={ props.className }>
		<path
			d="M8.5 12.2V8.1a1.4 1.4 0 0 1 2.8 0V12"
			stroke="currentColor"
			strokeWidth="1.7"
			strokeLinecap="round"
		/>
		<path
			d="M11.3 11.8V6.6a1.4 1.4 0 1 1 2.8 0V12"
			stroke="currentColor"
			strokeWidth="1.7"
			strokeLinecap="round"
		/>
		<path
			d="M14.1 12V7.8a1.4 1.4 0 1 1 2.8 0V13"
			stroke="currentColor"
			strokeWidth="1.7"
			strokeLinecap="round"
		/>
		<path
			d="M16.9 13.2v-1.6a1.4 1.4 0 1 1 2.8 0v4.6c0 3.1-2.2 5.6-5.4 5.6h-.8c-2.5 0-4.3-1.3-5.4-3.3L6.4 15.2a1.45 1.45 0 0 1 2.4-1.7l1.5 1.8"
			stroke="currentColor"
			strokeWidth="1.7"
			strokeLinecap="round"
			strokeLinejoin="round"
		/>
	</LineIcon>
);

/**
 * Check mark used in selected radios and checkboxes.
 *
 * @param props           Icon props.
 * @param props.className Optional class name.
 */
export const CheckIcon = ( props: IconProps ) => (
	<LineIcon className={ props.className }>
		<path
			d="m6.5 12.2 3.4 3.4 7.6-8"
			stroke="currentColor"
			strokeWidth="2"
			strokeLinecap="round"
			strokeLinejoin="round"
		/>
	</LineIcon>
);

const STEP_ICONS: Record< WizardStep, ( props: IconProps ) => ReactNode > = {
	policy: RefreshIcon,
	scheduling: CalendarIcon,
	notifications: BellIcon,
	security: ShieldIcon,
};

const POLICY_ICONS: Record< WizardPolicy, ( props: IconProps ) => ReactNode > =
	{
		all: RefreshIcon,
		selective: SlidersIcon,
		none: HandIcon,
	};

/**
 * Icon for a wizard stepper item.
 *
 * @param props      Icon props.
 * @param props.step Wizard step.
 */
export const StepIcon = ( props: { step: WizardStep } ) => {
	const Icon = STEP_ICONS[ props.step ];
	return <Icon />;
};

/**
 * Icon for a policy card.
 *
 * @param props        Icon props.
 * @param props.policy Policy value.
 */
export const PolicyIcon = ( props: { policy: WizardPolicy } ) => {
	const Icon = POLICY_ICONS[ props.policy ];
	return <Icon />;
};
