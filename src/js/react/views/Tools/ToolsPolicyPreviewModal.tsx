/**
 * Preview and apply an update policy without writing until the user confirms.
 */
import { Button, Modal } from '@wordpress/components';
import { useState } from '@wordpress/element';
import { __, sprintf } from '@wordpress/i18n';

export type PolicySettingRow = {
	id: string;
	label: string;
	current: string;
	proposed: string;
};

export type PolicyItemRow = {
	kind: 'plugin' | 'theme' | 'translation';
	id: string;
	current: string;
	proposed: string;
};

export type PolicyUnmatchedRow = {
	kind: 'plugin' | 'theme';
	id: string;
};

export type PolicyPreview = {
	timezone: string;
	revision: string;
	settings: PolicySettingRow[];
	additions: PolicyItemRow[];
	conflicts: PolicyItemRow[];
	unmatched: PolicyUnmatchedRow[];
};

export type PolicyChoice = 'keep' | 'accept';

export type PolicyChoices = {
	plugins: Record< string, PolicyChoice >;
	themes: Record< string, PolicyChoice >;
	translations: Record< string, PolicyChoice >;
};

export type PolicySummary = {
	message: string;
	changed: string[];
	applied: string[];
	kept: string[];
	skipped: string[];
};

type ToolsPolicyPreviewModalProps = {
	isOpen: boolean;
	isApplying: boolean;
	preview: PolicyPreview | null;
	summary: PolicySummary | null;
	onClose: () => void;
	onApply: ( choices: PolicyChoices ) => Promise< boolean >;
};

const choiceKey = ( row: PolicyItemRow ): string => `${ row.kind }:${ row.id }`;

const choiceDomId = (
	row: PolicyItemRow,
	suffix: PolicyChoice,
	index: number
): string =>
	`${ row.kind }-${ index }-${ row.id }-${ suffix }`.replace(
		/[^A-Za-z0-9_-]/g,
		'-'
	);

const kindLabel = (
	kind: PolicyItemRow[ 'kind' ] | PolicyUnmatchedRow[ 'kind' ]
): string => {
	switch ( kind ) {
		case 'theme':
			return __( 'Theme', 'updatebee' );
		case 'translation':
			return __( 'Translation', 'updatebee' );
		default:
			return __( 'Plugin', 'updatebee' );
	}
};

const emptyChoices = (): PolicyChoices => ( {
	plugins: {},
	themes: {},
	translations: {},
} );

const choicesFromPreview = ( preview: PolicyPreview ): PolicyChoices => {
	const choices = emptyChoices();
	preview.conflicts.forEach( ( row ) => {
		choices[ `${ row.kind }s` as 'plugins' | 'themes' | 'translations' ][
			row.id
		] = 'keep';
	} );
	return choices;
};

/**
 * Show what a policy would change, then apply the confirmed choices.
 *
 * @param props Preview payload and apply handler.
 */
const ToolsPolicyPreviewModal = ( props: ToolsPolicyPreviewModalProps ) => {
	const { isOpen, isApplying, preview, summary, onClose, onApply } = props;
	const [ choices, setChoices ] = useState< PolicyChoices >( () =>
		preview ? choicesFromPreview( preview ) : emptyChoices()
	);
	const [ choiceRevision, setChoiceRevision ] = useState(
		preview?.revision ?? ''
	);
	if ( ( preview?.revision ?? '' ) !== choiceRevision ) {
		setChoiceRevision( preview?.revision ?? '' );
		setChoices( preview ? choicesFromPreview( preview ) : emptyChoices() );
	}

	if ( ! isOpen ) {
		return null;
	}

	const setChoice = ( row: PolicyItemRow, choice: PolicyChoice ) => {
		setChoices( ( current ) => {
			const group = `${ row.kind }s` as keyof PolicyChoices;
			return {
				...current,
				[ group ]: {
					...current[ group ],
					[ row.id ]: choice,
				},
			};
		} );
	};

	const handleApply = () => {
		if ( isApplying || ! preview || preview.revision !== choiceRevision ) {
			return;
		}

		onApply( choices );
	};

	return (
		<Modal
			className="updatebee-tools-policy-modal"
			title={
				summary
					? __( 'Policy applied', 'updatebee' )
					: __( 'Import policy', 'updatebee' )
			}
			onRequestClose={ onClose }
			shouldCloseOnClickOutside={ ! isApplying }
			shouldCloseOnEsc={ ! isApplying }
			isDismissible={ ! isApplying }
		>
			{ summary ? (
				<div className="updatebee-tools-policy-summary">
					<p>{ summary.message }</p>
					<PolicyNameList
						title={ __( 'Settings changed', 'updatebee' ) }
						items={ summary.changed }
					/>
					<PolicyNameList
						title={ __( 'Rules applied', 'updatebee' ) }
						items={ summary.applied }
					/>
					<PolicyNameList
						title={ __( 'Exceptions kept', 'updatebee' ) }
						items={ summary.kept }
					/>
					<PolicyNameList
						title={ __( 'Items skipped', 'updatebee' ) }
						items={ summary.skipped }
					/>
				</div>
			) : (
				preview && (
					<div className="updatebee-tools-policy-preview">
						<p>
							{ sprintf(
								/* translators: %s: site timezone. */
								__(
									"Schedule times use this site's timezone (%s). Notification settings, branding, notes, and one-off version skips stay as they are.",
									'updatebee'
								),
								preview.timezone
							) }
						</p>
						<PolicySettingsTable rows={ preview.settings } />
						<PolicyRuleList
							title={ __( 'New rules', 'updatebee' ) }
							rows={ preview.additions }
						/>
						{ preview.conflicts.length > 0 && (
							<section className="updatebee-tools-policy-section">
								<h3>
									{ __(
										'Conflicts with local rules',
										'updatebee'
									) }
								</h3>
								{ preview.conflicts.map( ( row, index ) => {
									const selected =
										choices[
											`${ row.kind }s` as keyof PolicyChoices
										][ row.id ] ?? 'keep';
									return (
										<fieldset
											key={ choiceKey( row ) }
											className="updatebee-tools-policy-conflict"
										>
											<legend>
												{ sprintf(
													/* translators: 1: plugin, theme, or translation. 2: item id. */
													__(
														'%1$s: %2$s',
														'updatebee'
													),
													kindLabel( row.kind ),
													row.id
												) }
											</legend>
											<p>
												{ sprintf(
													/* translators: 1: current rule, 2: imported rule. */
													__(
														'Local: %1$s. Imported: %2$s.',
														'updatebee'
													),
													row.current,
													row.proposed
												) }
											</p>
											<label
												htmlFor={ choiceDomId(
													row,
													'keep',
													index
												) }
											>
												<input
													id={ choiceDomId(
														row,
														'keep',
														index
													) }
													type="radio"
													name={ choiceKey( row ) }
													checked={
														'keep' === selected
													}
													onChange={ () =>
														setChoice( row, 'keep' )
													}
												/>
												{ __(
													'Keep local',
													'updatebee'
												) }
											</label>
											<label
												htmlFor={ choiceDomId(
													row,
													'accept',
													index
												) }
											>
												<input
													id={ choiceDomId(
														row,
														'accept',
														index
													) }
													type="radio"
													name={ choiceKey( row ) }
													checked={
														'accept' === selected
													}
													onChange={ () =>
														setChoice(
															row,
															'accept'
														)
													}
												/>
												{ __(
													'Accept imported',
													'updatebee'
												) }
											</label>
										</fieldset>
									);
								} ) }
							</section>
						) }
						{ preview.unmatched.length > 0 && (
							<section className="updatebee-tools-policy-section">
								<h3>
									{ __( 'Not installed here', 'updatebee' ) }
								</h3>
								<ul>
									{ preview.unmatched.map( ( row ) => (
										<li key={ `${ row.kind }:${ row.id }` }>
											{ sprintf(
												/* translators: 1: plugin or theme. 2: item id. */
												__( '%1$s: %2$s', 'updatebee' ),
												kindLabel( row.kind ),
												row.id
											) }
										</li>
									) ) }
								</ul>
							</section>
						) }
						{ 0 === preview.settings.length &&
							0 === preview.additions.length &&
							0 === preview.conflicts.length &&
							0 === preview.unmatched.length && (
								<p>
									{ __(
										'This policy matches this site. Nothing will change.',
										'updatebee'
									) }
								</p>
							) }
					</div>
				)
			) }
			<div className="updatebee-tools-policy-modal-footer">
				<Button
					variant="secondary"
					disabled={ isApplying }
					onClick={ onClose }
				>
					{ summary
						? __( 'Close', 'updatebee' )
						: __( 'Cancel', 'updatebee' ) }
				</Button>
				{ ! summary && (
					<Button
						variant="primary"
						isBusy={ isApplying }
						disabled={ isApplying || ! preview }
						onClick={ handleApply }
					>
						{ __( 'Apply policy', 'updatebee' ) }
					</Button>
				) }
			</div>
		</Modal>
	);
};

/**
 * Current and proposed values for site-wide policy settings.
 *
 * @param props      Setting rows.
 * @param props.rows
 */
const PolicySettingsTable = ( { rows }: { rows: PolicySettingRow[] } ) => {
	if ( 0 === rows.length ) {
		return null;
	}

	return (
		<section className="updatebee-tools-policy-section">
			<h3>{ __( 'Settings that would change', 'updatebee' ) }</h3>
			<table className="updatebee-tools-policy-table">
				<thead>
					<tr>
						<th>{ __( 'Setting', 'updatebee' ) }</th>
						<th>{ __( 'Current', 'updatebee' ) }</th>
						<th>{ __( 'Proposed', 'updatebee' ) }</th>
					</tr>
				</thead>
				<tbody>
					{ rows.map( ( row ) => (
						<tr key={ row.id }>
							<th scope="row">{ row.label }</th>
							<td>{ row.current }</td>
							<td>{ row.proposed }</td>
						</tr>
					) ) }
				</tbody>
			</table>
		</section>
	);
};

/**
 * Rules that would be added because this site has no local exception.
 *
 * @param props       Section title and rows.
 * @param props.title
 * @param props.rows
 */
const PolicyRuleList = ( {
	title,
	rows,
}: {
	title: string;
	rows: PolicyItemRow[];
} ) => {
	if ( 0 === rows.length ) {
		return null;
	}

	return (
		<section className="updatebee-tools-policy-section">
			<h3>{ title }</h3>
			<ul>
				{ rows.map( ( row ) => (
					<li key={ `${ row.kind }:${ row.id }` }>
						{ sprintf(
							/* translators: 1: plugin, theme, or translation. 2: item id. 3: proposed rule. */
							__( '%1$s %2$s: %3$s', 'updatebee' ),
							kindLabel( row.kind ),
							row.id,
							row.proposed
						) }
					</li>
				) ) }
			</ul>
		</section>
	);
};

/**
 * A summary list. Hidden when the list is empty.
 *
 * @param props       Title and item names.
 * @param props.title
 * @param props.items
 */
const PolicyNameList = ( {
	title,
	items,
}: {
	title: string;
	items: string[];
} ) => {
	if ( 0 === items.length ) {
		return null;
	}

	return (
		<section className="updatebee-tools-policy-section">
			<h3>{ title }</h3>
			<ul>
				{ items.map( ( item ) => (
					<li key={ item }>{ item }</li>
				) ) }
			</ul>
		</section>
	);
};

export default ToolsPolicyPreviewModal;
