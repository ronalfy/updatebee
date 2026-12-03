/**
 * Success and failure notice cards for URL checks.
 *
 * Each card keeps its own draft. Saving one card stores that draft and the
 * other card's last saved values.
 */
import { FormTokenField, ToggleControl } from '@wordpress/components';
import { useCallback, useEffect, useRef, useState } from '@wordpress/element';
import { __ } from '@wordpress/i18n';
import { isEmail } from '@wordpress/url';
import { Button, Card } from '@wordpress/ui';
import sendCommand from '../../../utils/SendCommand';
import type { UrlCheckNotices as NoticePolicy } from './url-check-types';

type UrlCheckNoticeCardsProps = {
	notices: NoticePolicy;
	onChange: ( notices: NoticePolicy ) => void;
	onNotify: ( message: string, type: 'success' | 'error' ) => void;
};

type NoticeCardProps = {
	title: string;
	description: string;
	recipients: string[];
	slack: boolean;
	discord: boolean;
	isSaving: boolean;
	onRecipientsChange: ( recipients: string[] ) => void;
	onSlackChange: ( enabled: boolean ) => void;
	onDiscordChange: ( enabled: boolean ) => void;
	onSave: () => void;
};

const tokensToStrings = (
	tokens: readonly ( string | { value: string } )[]
): string[] => {
	return tokens.map( ( token ) =>
		'string' === typeof token ? token : token.value
	);
};

const sameList = ( left: string[], right: string[] ): boolean => {
	return (
		left.length === right.length &&
		left.every( ( value, index ) => value === right[ index ] )
	);
};

const samePolicy = ( left: NoticePolicy, right: NoticePolicy ): boolean => {
	return (
		sameList( left.successRecipients, right.successRecipients ) &&
		sameList( left.failureRecipients, right.failureRecipients ) &&
		left.successSlack === right.successSlack &&
		left.successDiscord === right.successDiscord &&
		left.failureSlack === right.failureSlack &&
		left.failureDiscord === right.failureDiscord
	);
};

/**
 * Payload for one card: its draft, plus the other card as last saved.
 *
 * @param saved Last policy the server stored.
 * @param draft In-progress edits for both cards.
 * @param card  Card whose button was clicked.
 */
const policyForCard = (
	saved: NoticePolicy,
	draft: NoticePolicy,
	card: 'success' | 'failure'
): NoticePolicy => {
	if ( 'success' === card ) {
		return {
			...saved,
			successRecipients: draft.successRecipients,
			successSlack: draft.successSlack,
			successDiscord: draft.successDiscord,
		};
	}

	return {
		...saved,
		failureRecipients: draft.failureRecipients,
		failureSlack: draft.failureSlack,
		failureDiscord: draft.failureDiscord,
	};
};

/**
 * Keep unsaved edits on the card that was not just saved.
 *
 * @param server Policy the server returned.
 * @param draft  Draft from before the response.
 * @param card   Card that was saved.
 */
const draftAfterSave = (
	server: NoticePolicy,
	draft: NoticePolicy,
	card: 'success' | 'failure'
): NoticePolicy => {
	if ( 'success' === card ) {
		return {
			...server,
			failureRecipients: draft.failureRecipients,
			failureSlack: draft.failureSlack,
			failureDiscord: draft.failureDiscord,
		};
	}

	return {
		...server,
		successRecipients: draft.successRecipients,
		successSlack: draft.successSlack,
		successDiscord: draft.successDiscord,
	};
};

/**
 * One opt-in card. Saving stores the policy and does not send a message.
 *
 * @param props Card copy and the fields for one outcome.
 */
const NoticeCard = ( props: NoticeCardProps ) => {
	const {
		title,
		description,
		recipients,
		slack,
		discord,
		isSaving,
		onRecipientsChange,
		onSlackChange,
		onDiscordChange,
		onSave,
	} = props;
	const [ recipientError, setRecipientError ] = useState( '' );
	const recipientErrorTimer = useRef< number | undefined >( undefined );

	const showRecipientError = useCallback( ( message: string ) => {
		setRecipientError( message );
		if ( undefined !== recipientErrorTimer.current ) {
			window.clearTimeout( recipientErrorTimer.current );
		}
		recipientErrorTimer.current = window.setTimeout( () => {
			setRecipientError( '' );
			recipientErrorTimer.current = undefined;
		}, 4000 );
	}, [] );

	useEffect( () => {
		return () => {
			if ( undefined !== recipientErrorTimer.current ) {
				window.clearTimeout( recipientErrorTimer.current );
			}
		};
	}, [] );

	return (
		<Card.Root className="updatebee-url-check-notice-card">
			<Card.Header>
				<Card.Title>{ title }</Card.Title>
			</Card.Header>
			<Card.Content className="updatebee-url-check-notice-content">
				<p className="description">{ description }</p>
				<FormTokenField
					label={ __( 'Email recipients', 'updatebee' ) }
					value={ recipients }
					disabled={ isSaving }
					tokenizeOnSpace={ true }
					tokenizeOnBlur={ true }
					__experimentalValidateInput={ ( token ) => {
						if ( ! isEmail( token ) ) {
							showRecipientError(
								__(
									'Enter a valid email address.',
									'updatebee'
								)
							);
							return false;
						}
						setRecipientError( '' );
						return true;
					} }
					onChange={ ( tokens ) => {
						onRecipientsChange( tokensToStrings( tokens ) );
					} }
					help={ __(
						'Leave this empty to skip the email. Separate addresses with commas, spaces, or Enter.',
						'updatebee'
					) }
				/>
				{ '' !== recipientError && (
					<p
						className="updatebee-url-check-inline-error"
						role="alert"
					>
						{ recipientError }
					</p>
				) }
				<ToggleControl
					label={ __( 'Slack', 'updatebee' ) }
					checked={ slack }
					disabled={ isSaving }
					help={
						updatebeeDashboard.slackWebhookConfigured
							? __(
									'Posts with the Slack webhook saved in Advanced settings. This does not follow the update Slack report.',
									'updatebee'
								)
							: __(
									'Add a Slack webhook URL in Advanced settings before this can post.',
									'updatebee'
								)
					}
					onChange={ onSlackChange }
				/>
				<ToggleControl
					label={ __( 'Discord', 'updatebee' ) }
					checked={ discord }
					disabled={ isSaving }
					help={
						updatebeeDashboard.discordWebhookConfigured
							? __(
									'Posts with the Discord webhook saved in Advanced settings. This does not follow the update Discord report.',
									'updatebee'
								)
							: __(
									'Add a Discord webhook URL in Advanced settings before this can post.',
									'updatebee'
								)
					}
					onChange={ onDiscordChange }
				/>
				<Button
					variant="solid"
					disabled={ isSaving }
					loading={ isSaving }
					loadingAnnouncement={ __( 'Saving notices…', 'updatebee' ) }
					onClick={ onSave }
				>
					{ __( 'Save notices', 'updatebee' ) }
				</Button>
			</Card.Content>
		</Card.Root>
	);
};

/**
 * Success and failure notice policy for URL checks.
 *
 * @param props Stored policy and snackbar callback.
 */
const UrlCheckNoticeCards = ( props: UrlCheckNoticeCardsProps ) => {
	const { notices, onChange, onNotify } = props;
	const [ savingCard, setSavingCard ] = useState<
		'success' | 'failure' | null
	>( null );
	const [ saved, setSaved ] = useState< NoticePolicy >( notices );
	const [ draft, setDraft ] = useState< NoticePolicy >( notices );
	const reported = useRef< NoticePolicy | null >( null );

	useEffect( () => {
		if (
			null !== reported.current &&
			samePolicy( reported.current, notices )
		) {
			reported.current = null;
			return;
		}

		setSaved( notices );
		setDraft( notices );
	}, [ notices ] );

	const save = useCallback(
		( card: 'success' | 'failure' ) => {
			const posted = policyForCard( saved, draft, card );
			setSavingCard( card );
			sendCommand< { message?: string; notices?: NoticePolicy } >(
				'updatebee_save_url_check_notices',
				{
					nonce: updatebeeDashboard.urlChecksNoticesNonce,
					success_recipients: posted.successRecipients,
					failure_recipients: posted.failureRecipients,
					success_slack: posted.successSlack,
					success_discord: posted.successDiscord,
					failure_slack: posted.failureSlack,
					failure_discord: posted.failureDiscord,
				},
				{ allowEmptyArrays: true }
			)
				.then( ( response ) => {
					const nextSaved = response.data.data.notices ?? posted;
					reported.current = nextSaved;
					setSaved( nextSaved );
					setDraft( ( current ) =>
						draftAfterSave( nextSaved, current, card )
					);
					onChange( nextSaved );
					onNotify(
						response.data.data.message ??
							__( 'URL check notices saved.', 'updatebee' ),
						'success'
					);
				} )
				.catch( ( error: Error ) => {
					onNotify(
						error.message ||
							__(
								'URL check notices could not be saved.',
								'updatebee'
							),
						'error'
					);
				} )
				.finally( () => {
					setSavingCard( null );
				} );
		},
		[ draft, onChange, onNotify, saved ]
	);

	return (
		<div className="updatebee-url-check-notices">
			<NoticeCard
				title={ __( 'Success notices', 'updatebee' ) }
				description={ __(
					'Send when a checked URL is healthy or recovered after an update. Nothing is sent until you add a recipient or turn on Slack or Discord.',
					'updatebee'
				) }
				recipients={ draft.successRecipients }
				slack={ draft.successSlack }
				discord={ draft.successDiscord }
				isSaving={ null !== savingCard }
				onRecipientsChange={ ( successRecipients ) =>
					setDraft( ( current ) => ( {
						...current,
						successRecipients,
					} ) )
				}
				onSlackChange={ ( successSlack ) =>
					setDraft( ( current ) => ( { ...current, successSlack } ) )
				}
				onDiscordChange={ ( successDiscord ) =>
					setDraft( ( current ) => ( {
						...current,
						successDiscord,
					} ) )
				}
				onSave={ () => save( 'success' ) }
			/>
			<NoticeCard
				title={ __( 'Failure notices', 'updatebee' ) }
				description={ __(
					'Send when a checked URL regresses, was already failing, or the check did not finish. Nothing is sent until you add a recipient or turn on Slack or Discord.',
					'updatebee'
				) }
				recipients={ draft.failureRecipients }
				slack={ draft.failureSlack }
				discord={ draft.failureDiscord }
				isSaving={ null !== savingCard }
				onRecipientsChange={ ( failureRecipients ) =>
					setDraft( ( current ) => ( {
						...current,
						failureRecipients,
					} ) )
				}
				onSlackChange={ ( failureSlack ) =>
					setDraft( ( current ) => ( { ...current, failureSlack } ) )
				}
				onDiscordChange={ ( failureDiscord ) =>
					setDraft( ( current ) => ( {
						...current,
						failureDiscord,
					} ) )
				}
				onSave={ () => save( 'failure' ) }
			/>
		</div>
	);
};

export default UrlCheckNoticeCards;
