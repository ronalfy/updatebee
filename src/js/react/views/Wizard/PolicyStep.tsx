/**
 * Wizard Step 1: update policy.
 */
import { __, sprintf } from '@wordpress/i18n';
import { Controller, useFormContext, useWatch } from 'react-hook-form';
import { CheckIcon, PolicyIcon } from './WizardIcons';
import type {
	WizardAssetChoice,
	WizardCore,
	WizardFormValues,
	WizardPolicy,
} from './wizard-types';

type PolicyStepProps = {
	plugins: WizardAssetChoice[];
	themes: WizardAssetChoice[];
	showTranslations: boolean;
};

const POLICY_OPTIONS: Array< {
	value: WizardPolicy;
	title: string;
	description: string;
} > = [
	{
		value: 'all',
		title: __( 'Auto Update All', 'updatebee' ),
		description: __(
			'Automatically update WordPress, plugins, themes and translations.',
			'updatebee'
		),
	},
	{
		value: 'selective',
		title: __( 'Update Selectively', 'updatebee' ),
		description: __(
			'Choose exactly what should be updated automatically.',
			'updatebee'
		),
	},
	{
		value: 'none',
		title: __( 'Manual Updates', 'updatebee' ),
		description: __( 'Manage all updates manually.', 'updatebee' ),
	},
];

const CORE_OPTIONS: Array< { value: WizardCore; label: string } > = [
	{ value: 'all', label: __( 'All releases', 'updatebee' ) },
	{
		value: 'minor',
		label: __( 'Minor and security releases', 'updatebee' ),
	},
	{ value: 'none', label: __( 'None', 'updatebee' ) },
];

/**
 * Toggle an asset ID in a selected list.
 *
 * @param selected Current IDs.
 * @param id       Asset ID.
 * @param checked  Whether the asset should be selected.
 * @return Next selected IDs.
 */
const toggleId = (
	selected: string[],
	id: string,
	checked: boolean
): string[] => {
	if ( checked ) {
		return selected.includes( id ) ? selected : [ ...selected, id ];
	}

	return selected.filter( ( value ) => value !== id );
};

/**
 * Checklist with select-all controls.
 *
 * @param props          Checklist props.
 * @param props.legend   Group heading.
 * @param props.kind     Plugin or theme list.
 * @param props.items    Installed assets.
 * @param props.selected Selected IDs.
 * @param props.onChange Selection change handler.
 */
const AssetChecklist = ( props: {
	legend: string;
	kind: 'plugins' | 'themes';
	items: WizardAssetChoice[];
	selected: string[];
	onChange: ( next: string[] ) => void;
} ) => {
	const { legend, kind, items, selected, onChange } = props;
	const selectable = items.filter( ( item ) => ! item.locked );
	const selectedCount = selectable.filter( ( item ) =>
		selected.includes( item.id )
	).length;

	return (
		<section className={ `updatebee-wizard-selective__group is-${ kind }` }>
			<div className="updatebee-wizard-selective__toolbar">
				<div className="updatebee-wizard-selective__group-header">
					<h3>{ legend }</h3>
					<p>
						{ sprintf(
							/* translators: 1: selected count, 2: eligible count. */
							__( '%1$d of %2$d selected', 'updatebee' ),
							selectedCount,
							selectable.length
						) }
					</p>
				</div>
				<div className="updatebee-wizard-selective__bulk">
					<button
						type="button"
						onClick={ () =>
							onChange( selectable.map( ( item ) => item.id ) )
						}
					>
						{ __( 'Select all', 'updatebee' ) }
					</button>
					<button type="button" onClick={ () => onChange( [] ) }>
						{ __( 'Deselect all', 'updatebee' ) }
					</button>
				</div>
			</div>
			<ul className={ `updatebee-wizard-checklist is-${ kind }` }>
				{ items.map( ( item ) => {
					const checked = selected.includes( item.id );
					const inputId = `updatebee-wizard-asset-${ item.id.replace(
						/[^a-zA-Z0-9_-]/g,
						'-'
					) }`;
					return (
						<li
							key={ item.id }
							className={
								item.locked
									? 'updatebee-wizard-check is-locked'
									: 'updatebee-wizard-check'
							}
						>
							<input
								id={ inputId }
								type="checkbox"
								checked={ checked }
								disabled={ item.locked }
								onChange={ ( event ) =>
									onChange(
										toggleId(
											selected,
											item.id,
											event.target.checked
										)
									)
								}
							/>
							<label htmlFor={ inputId }>
								<span
									className="updatebee-wizard-check__box"
									aria-hidden="true"
								>
									<CheckIcon />
								</span>
								<span className="updatebee-wizard-check__text">
									<span>{ item.name }</span>
									{ item.locked && (
										<span className="updatebee-wizard-check__note">
											{ '- ' +
												__(
													'Version controlled',
													'updatebee'
												) }
										</span>
									) }
								</span>
							</label>
						</li>
					);
				} ) }
			</ul>
		</section>
	);
};

/**
 * Update Policy step.
 *
 * @param props                  Step props.
 * @param props.plugins          Installed plugins.
 * @param props.themes           Installed themes.
 * @param props.showTranslations Whether translations can be configured.
 */
const PolicyStep = ( props: PolicyStepProps ) => {
	const { plugins, themes, showTranslations } = props;
	const { control } = useFormContext< WizardFormValues >();
	const policy = useWatch( { control, name: 'policy' } );

	return (
		<div className="updatebee-wizard-policy">
			<p className="updatebee-wizard-kicker">
				{ __( 'STEP 1 OF 4 · UPDATE POLICY', 'updatebee' ) }
			</p>
			<h2>
				{ __( 'How do you handle automatic updates?', 'updatebee' ) }
			</h2>
			<p className="updatebee-wizard-lead">
				{ sprintf(
					/* translators: %s: Plugin name. */
					__(
						'Choose how %s should manage your WordPress updates.',
						'updatebee'
					),
					updatebeeWizard.pluginName
				) }
			</p>
			<Controller
				name="policy"
				control={ control }
				render={ ( { field } ) => (
					<div
						className="updatebee-wizard-policy-options"
						role="radiogroup"
						aria-label={ __(
							'Automatic update policy',
							'updatebee'
						) }
					>
						{ POLICY_OPTIONS.map( ( option ) => {
							const selected = field.value === option.value;
							const inputId = `updatebee-wizard-policy-${ option.value }`;
							return (
								<label
									key={ option.value }
									htmlFor={ inputId }
									className={
										selected
											? 'updatebee-wizard-policy-card is-selected'
											: 'updatebee-wizard-policy-card'
									}
								>
									<input
										id={ inputId }
										type="radio"
										name={ field.name }
										value={ option.value }
										checked={ selected }
										onChange={ () =>
											field.onChange( option.value )
										}
									/>
									<span
										className="updatebee-wizard-policy-card__icon"
										aria-hidden="true"
									>
										<PolicyIcon policy={ option.value } />
									</span>
									<span className="updatebee-wizard-policy-card__copy">
										<strong>{ option.title }</strong>
										<span>{ option.description }</span>
									</span>
									<span
										className="updatebee-wizard-policy-card__mark"
										aria-hidden="true"
									>
										<CheckIcon />
									</span>
								</label>
							);
						} ) }
					</div>
				) }
			/>
			{ 'selective' === policy && (
				<div className="updatebee-wizard-selective">
					<h3>
						{ __( 'Configure selective updates', 'updatebee' ) }
					</h3>
					<Controller
						name="core"
						control={ control }
						render={ ( { field } ) => (
							<fieldset className="updatebee-wizard-selective__group is-core">
								<legend>
									{ __( 'WordPress core', 'updatebee' ) }
								</legend>
								{ CORE_OPTIONS.map( ( option ) => {
									const inputId = `updatebee-wizard-core-${ option.value }`;
									return (
										<div
											key={ option.value }
											className="updatebee-wizard-radio"
										>
											<input
												id={ inputId }
												type="radio"
												name={ field.name }
												value={ option.value }
												checked={
													field.value === option.value
												}
												onChange={ () =>
													field.onChange(
														option.value
													)
												}
											/>
											<label htmlFor={ inputId }>
												<span
													className="updatebee-wizard-radio__mark"
													aria-hidden="true"
												/>
												<span>{ option.label }</span>
											</label>
										</div>
									);
								} ) }
							</fieldset>
						) }
					/>
					<Controller
						name="plugins"
						control={ control }
						render={ ( { field } ) => (
							<AssetChecklist
								legend={ __( 'Plugins', 'updatebee' ) }
								kind="plugins"
								items={ plugins }
								selected={ field.value }
								onChange={ field.onChange }
							/>
						) }
					/>
					<Controller
						name="themes"
						control={ control }
						render={ ( { field } ) => (
							<AssetChecklist
								legend={ __( 'Themes', 'updatebee' ) }
								kind="themes"
								items={ themes }
								selected={ field.value }
								onChange={ field.onChange }
							/>
						) }
					/>
					{ showTranslations && (
						<Controller
							name="translations"
							control={ control }
							render={ ( { field } ) => (
								<div className="updatebee-wizard-translations updatebee-wizard-check">
									<input
										id="updatebee-wizard-translations"
										type="checkbox"
										checked={ field.value }
										onChange={ ( event ) =>
											field.onChange(
												event.target.checked
											)
										}
									/>
									<label htmlFor="updatebee-wizard-translations">
										<span
											className="updatebee-wizard-check__box"
											aria-hidden="true"
										>
											<CheckIcon />
										</span>
										<span>
											{ __(
												'Automatically update translations',
												'updatebee'
											) }
										</span>
									</label>
								</div>
							) }
						/>
					) }
				</div>
			) }
		</div>
	);
};

export default PolicyStep;
