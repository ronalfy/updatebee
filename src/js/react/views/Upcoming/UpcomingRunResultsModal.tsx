/**
 * Results from the latest logged update batch.
 */
import { Button, Modal } from '@wordpress/components';
import { __ } from '@wordpress/i18n';
import { logsUrlForBatch } from '../../../utils/batch-param';

export type UpcomingRunResult =
	'success' | 'failure' | 'skipped' | 'delayed' | 'patches';

export type UpcomingRunResultItem = {
	name: string;
	from_version: string;
	to_version: string;
	update_type: string;
	result: UpcomingRunResult;
};

export type UpcomingUrlCheckOutcome =
	'healthy' | 'already_failing' | 'recovered' | 'regressed' | 'incomplete';

export type UpcomingUrlCheckPresence = 'present' | 'absent' | 'unconfirmed';

export type UpcomingUrlCheck = {
	label: string;
	url: string;
	outcome: UpcomingUrlCheckOutcome;
	before_status: number | null;
	after_status: number | null;
	final_url: string;
	phrase: UpcomingUrlCheckPresence | null;
	selector: UpcomingUrlCheckPresence | null;
	final_url_changed: boolean;
	error: string;
};

type UpcomingRunResultsModalProps = {
	isOpen: boolean;
	items: UpcomingRunResultItem[];
	urlChecks: UpcomingUrlCheck[];
	logsUrl: string;
	batchId: string;
	onClose: () => void;
};

/**
 * Installed version and the version the run moved to.
 *
 * @param item One logged update.
 */
const versionLabel = ( item: UpcomingRunResultItem ): string => {
	if ( item.from_version && item.to_version ) {
		return `${ item.from_version } → ${ item.to_version }`;
	}

	return item.to_version || item.from_version;
};

/**
 * Result label for one row in the last run.
 *
 * @param result Stored result.
 */
const resultLabel = ( result: UpcomingRunResult ): string => {
	switch ( result ) {
		case 'success':
			return __( 'Successful', 'updatebee' );
		case 'failure':
			return __( 'Failed', 'updatebee' );
		case 'skipped':
			return __( 'Skipped', 'updatebee' );
		case 'delayed':
			return __( 'Skipped - Delayed', 'updatebee' );
		case 'patches':
			return __( 'Skipped - Patches Only', 'updatebee' );
		default:
			return '';
	}
};

/**
 * Color class for a last-run result.
 *
 * @param result Stored result.
 */
const resultClassName = ( result: UpcomingRunResult ): string => {
	if ( 'success' === result ) {
		return 'updatebee-upcoming-result-success';
	}

	if ( 'failure' === result ) {
		return 'updatebee-upcoming-result-failure';
	}

	return 'updatebee-upcoming-result-skipped';
};

/**
 * Status pair for one page check.
 *
 * @param status Stored HTTP status.
 */
const statusText = ( status: number | null ): string => {
	return null === status ? '—' : String( status );
};

/**
 * Outcome label for one page check.
 *
 * @param outcome Stored outcome.
 */
const urlOutcomeLabel = ( outcome: UpcomingUrlCheckOutcome ): string => {
	switch ( outcome ) {
		case 'healthy':
			return __( 'Healthy', 'updatebee' );
		case 'already_failing':
			return __( 'Already failing', 'updatebee' );
		case 'recovered':
			return __( 'Recovered', 'updatebee' );
		case 'regressed':
			return __( 'Regressed', 'updatebee' );
		case 'incomplete':
			return __( 'Incomplete', 'updatebee' );
		default:
			return '';
	}
};

/**
 * Color class for a page-check outcome.
 *
 * @param outcome Stored outcome.
 */
const urlOutcomeClassName = ( outcome: UpcomingUrlCheckOutcome ): string => {
	if ( 'healthy' === outcome || 'recovered' === outcome ) {
		return 'updatebee-upcoming-result-success';
	}

	if ( 'incomplete' === outcome ) {
		return 'updatebee-upcoming-result-skipped';
	}

	return 'updatebee-upcoming-result-failure';
};

/**
 * Phrase or selector line when that check was configured.
 *
 * @param kind     Phrase or selector.
 * @param presence Follow-up presence.
 */
const presenceLabel = (
	kind: 'phrase' | 'selector',
	presence: UpcomingUrlCheckPresence
): string => {
	if ( 'phrase' === kind ) {
		if ( 'present' === presence ) {
			return __( 'Phrase present', 'updatebee' );
		}
		if ( 'absent' === presence ) {
			return __( 'Phrase missing', 'updatebee' );
		}
		return __( 'Phrase not confirmed', 'updatebee' );
	}

	if ( 'present' === presence ) {
		return __( 'Selector present', 'updatebee' );
	}
	if ( 'absent' === presence ) {
		return __( 'Selector missing', 'updatebee' );
	}
	return __( 'Selector not confirmed', 'updatebee' );
};

/**
 * Page name shown in the checks table.
 *
 * @param check One URL result.
 */
const pageLabel = ( check: UpcomingUrlCheck ): string => {
	return '' !== check.label ? check.label : check.url;
};

/**
 * Short table of what the last batch updated, plus the page checks from that run.
 *
 * @param props Modal state and batch rows.
 */
const UpcomingRunResultsModal = ( props: UpcomingRunResultsModalProps ) => {
	const { isOpen, items, urlChecks, logsUrl, batchId, onClose } = props;

	if ( ! isOpen ) {
		return null;
	}

	const logsHref = logsUrlForBatch( logsUrl, batchId );

	return (
		<Modal
			className="updatebee-upcoming-results-modal"
			title={ __( 'Last update run', 'updatebee' ) }
			size="large"
			onRequestClose={ onClose }
		>
			<h3 className="updatebee-upcoming-results-heading">
				{ __( 'Updates', 'updatebee' ) }
			</h3>
			<table className="updatebee-upcoming-results-table">
				<thead>
					<tr>
						<th scope="col">{ __( 'Update', 'updatebee' ) }</th>
						<th scope="col">{ __( 'Version', 'updatebee' ) }</th>
						<th scope="col">{ __( 'Result', 'updatebee' ) }</th>
					</tr>
				</thead>
				<tbody>
					{ items.map( ( item, index ) => {
						return (
							<tr
								key={ `${ item.update_type }:${ item.name }:${ item.to_version }:${ index }` }
							>
								<td>{ item.name }</td>
								<td>{ versionLabel( item ) }</td>
								<td>
									<span
										className={ resultClassName(
											item.result
										) }
									>
										{ resultLabel( item.result ) }
									</span>
								</td>
							</tr>
						);
					} ) }
				</tbody>
			</table>
			{ 0 < urlChecks.length && (
				<section className="updatebee-upcoming-results-section">
					<h3 className="updatebee-upcoming-results-heading">
						{ __( 'Page checks', 'updatebee' ) }
					</h3>
					<table className="updatebee-upcoming-results-table">
						<thead>
							<tr>
								<th scope="col">
									{ __( 'Page', 'updatebee' ) }
								</th>
								<th scope="col">
									{ __( 'Status', 'updatebee' ) }
								</th>
								<th scope="col">
									{ __( 'Result', 'updatebee' ) }
								</th>
							</tr>
						</thead>
						<tbody>
							{ urlChecks.map( ( check, index ) => {
								return (
									<tr key={ `${ check.url }:${ index }` }>
										<td className="updatebee-upcoming-url-detail">
											{ pageLabel( check ) }
											{ '' !== check.label && (
												<span className="updatebee-upcoming-url-meta">
													{ check.url }
												</span>
											) }
										</td>
										<td className="updatebee-upcoming-url-detail">
											{ `${ statusText(
												check.before_status
											) } → ${ statusText(
												check.after_status
											) }` }
											{ '' !== check.final_url &&
												check.final_url !==
													check.url && (
													<span className="updatebee-upcoming-url-meta">
														{ check.final_url }
													</span>
												) }
											{ check.final_url_changed && (
												<span className="updatebee-upcoming-url-meta">
													{ __(
														'Final URL changed',
														'updatebee'
													) }
												</span>
											) }
										</td>
										<td>
											<span
												className={ urlOutcomeClassName(
													check.outcome
												) }
											>
												{ urlOutcomeLabel(
													check.outcome
												) }
											</span>
											{ null !== check.phrase && (
												<span className="updatebee-upcoming-url-meta">
													{ presenceLabel(
														'phrase',
														check.phrase
													) }
												</span>
											) }
											{ null !== check.selector && (
												<span className="updatebee-upcoming-url-meta">
													{ presenceLabel(
														'selector',
														check.selector
													) }
												</span>
											) }
											{ '' !== check.error && (
												<span className="updatebee-upcoming-url-meta">
													{ check.error }
												</span>
											) }
										</td>
									</tr>
								);
							} ) }
						</tbody>
					</table>
				</section>
			) }
			{ '' !== logsHref && (
				<div className="updatebee-upcoming-results-footer">
					<Button variant="secondary" href={ logsHref }>
						{ __( 'View logs', 'updatebee' ) }
					</Button>
				</div>
			) }
		</Modal>
	);
};

export default UpcomingRunResultsModal;
