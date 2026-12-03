/**
 * Success and failure notice cards for URL checks.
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

	const save = useCallback(
		( next: NoticePolicy, card: 'success' | 'failure' ) => {
			setSavingCard( card );
			sendCommand< { message?: string; notices?: NoticePolicy } >(
				'updatebee_save_url_check_notices',
				{
					nonce: updatebeeDashboard.urlChecksNoticesNonce,
					success_recipients: next.successRecipients,
					failure_recipients: next.failureRecipients,
					success_slack: next.successSlack,
					success_discord: next.successDiscord,
					failure_slack: next.failureSlack,
					failure_discord: next.failureDiscord,
				},
				{ allowEmptyArrays: true }
			)
				.then( ( response ) => {
					if ( response.data.data.notices ) {
						onChange( response.data.data.notices );
					} else {
						onChange( next );
					}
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
		[ onChange, onNotify ]
	);

	return (
		<div className="updatebee-url-check-notices">
			<NoticeCard
				title={ __( 'Success notices', 'updatebee' ) }
				description={ __(
					'Send when a checked URL is healthy or recovered after an update. Nothing is sent until you add a recipient or turn on Slack or Discord.',
					'updatebee'
				) }
				recipients={ notices.successRecipients }
				slack={ notices.successSlack }
				discord={ notices.successDiscord }
				isSaving={ null !== savingCard }
				onRecipientsChange={ ( successRecipients ) =>
					onChange( { ...notices, successRecipients } )
				}
				onSlackChange={ ( successSlack ) =>
					onChange( { ...notices, successSlack } )
				}
				onDiscordChange={ ( successDiscord ) =>
					onChange( { ...notices, successDiscord } )
				}
				onSave={ () => save( notices, 'success' ) }
			/>
			<NoticeCard
				title={ __( 'Failure notices', 'updatebee' ) }
				description={ __(
					'Send when a checked URL regresses, was already failing, or the check did not finish. Nothing is sent until you add a recipient or turn on Slack or Discord.',
					'updatebee'
				) }
				recipients={ notices.failureRecipients }
				slack={ notices.failureSlack }
				discord={ notices.failureDiscord }
				isSaving={ null !== savingCard }
				onRecipientsChange={ ( failureRecipients ) =>
					onChange( { ...notices, failureRecipients } )
				}
				onSlackChange={ ( failureSlack ) =>
					onChange( { ...notices, failureSlack } )
				}
				onDiscordChange={ ( failureDiscord ) =>
					onChange( { ...notices, failureDiscord } )
				}
				onSave={ () => save( notices, 'failure' ) }
			/>
		</div>
	);
};

export default UrlCheckNoticeCards;
