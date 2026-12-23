/**
 * Schedule sub-tab: intro, time, and three update cron cards.
 */
import { __ } from '@wordpress/i18n';
import { Card } from '@wordpress/ui';
import CronScheduleCard from './CronScheduleCard';
import CronTimeDisplay from './CronTimeDisplay';
import WpCronStatus from './WpCronStatus';
import type { SnackbarType } from '../Tools/ToolsFooter';

type CronScheduleTabProps = {
	onNotify: ( message: string, type: SnackbarType ) => void;
};

/**
 * Update cron schedule configuration cards.
 *
 * @param props Snackbar callback.
 */
const CronScheduleTab = ( props: CronScheduleTabProps ) => {
	const { onNotify } = props;

	return (
		<div className="updatebee-cron-schedule-tab">
			<Card.Root className="updatebee-cron-card updatebee-cron-intro-card">
				<Card.Header>
					<Card.Title>
						{ __( 'Update cron schedules', 'updatebee' ) }
					</Card.Title>
					<p className="description">
						{ __(
							'Plugin and theme schedules control when WordPress checks for those updates. The core schedule also starts automatic plugin, theme, and core installs. Use that time for off-peak update runs.',
							'updatebee'
						) }
					</p>
				</Card.Header>
				<Card.Content>
					<h2 className="updatebee-cron-time-heading">
						{ __( 'WordPress time', 'updatebee' ) }
					</h2>
					<CronTimeDisplay />
					<WpCronStatus />
				</Card.Content>
			</Card.Root>
			<CronScheduleCard
				slug="plugin_updates"
				title={ __( 'Plugin updates', 'updatebee' ) }
				description={ __(
					'Schedule when WordPress checks for plugin updates.',
					'updatebee'
				) }
				onNotify={ onNotify }
			/>
			<CronScheduleCard
				slug="theme_updates"
				title={ __( 'Theme updates', 'updatebee' ) }
				description={ __(
					'Schedule when WordPress checks for theme updates.',
					'updatebee'
				) }
				onNotify={ onNotify }
			/>
			<CronScheduleCard
				slug="core_updates"
				title={ __(
					'Core updates and automatic installs',
					'updatebee'
				) }
				description={ __(
					'Schedule when WordPress checks for core updates and starts automatic plugin, theme, and core installs. Days selected here apply to core auto-updates. Plugin and theme installs follow their own weekday lists.',
					'updatebee'
				) }
				onNotify={ onNotify }
			/>
		</div>
	);
};

export default CronScheduleTab;
