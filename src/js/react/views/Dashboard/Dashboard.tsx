/**
 * Dashboard settings view.
 */
import { useCallback, useState } from '@wordpress/element';
import { FormProvider, useForm } from 'react-hook-form';
import { __ } from '@wordpress/i18n';
import { Tabs, useEnableWpCompatOverlaySlot } from '@wordpress/ui';
import ErrorBoundary from '../../components/ErrorBoundary';
import DashboardUpdateOptions, {
	dashboardSettingsDefaults,
	type DashboardSettingsForm,
} from './DashboardUpdateOptions';
import DashboardFooter from './DashboardFooter';
import UrlChecksMain from './UrlChecksMain';

type DashboardSubtab = 'updates' | 'checks';

const resolveInitialSubtab = (): DashboardSubtab =>
	'checks' === updatebeeDashboard.initialSubtab ? 'checks' : 'updates';

/**
 * Automatic-update form. Its save bar stays off the URL checks tab.
 *
 * @param props            Whether the updates tab is the one on screen.
 * @param props.showFooter
 */
const UpdatesTab = ( props: { showFooter: boolean } ) => {
	const { showFooter } = props;
	const methods = useForm< DashboardSettingsForm >( {
		defaultValues: dashboardSettingsDefaults,
	} );

	return (
		<FormProvider { ...methods }>
			<div className="updatebee-dashboard-updates-tab">
				<ErrorBoundary
					heading={ __( 'Automatic Updates', 'updatebee' ) }
					message={ __(
						'These settings could not be displayed. Try again or reload the page.',
						'updatebee'
					) }
				>
					<DashboardUpdateOptions />
				</ErrorBoundary>
				<DashboardFooter showSaveBar={ showFooter } />
			</div>
		</FormProvider>
	);
};

/**
 * Settings screen with automatic updates and URL checks.
 */
const Dashboard = () => {
	useEnableWpCompatOverlaySlot();
	const [ activeTab, setActiveTab ] =
		useState< DashboardSubtab >( resolveInitialSubtab );

	const handleTabChange = useCallback( ( value: string ) => {
		const next: DashboardSubtab = 'checks' === value ? 'checks' : 'updates';
		setActiveTab( next );

		try {
			const url = new URL(
				updatebeeDashboard.settingsUrl,
				window.location.href
			);
			url.searchParams.set( 'subtab', next );
			window.history.replaceState( null, '', url.toString() );
		} catch {
			// Ignore an invalid settings URL.
		}
	}, [] );

	return (
		<div className="updatebee-dashboard-main">
			<Tabs.Root value={ activeTab } onValueChange={ handleTabChange }>
				<Tabs.List className="updatebee-dashboard-tabs-list">
					<Tabs.Tab value="updates">
						{ __( 'Automatic updates', 'updatebee' ) }
					</Tabs.Tab>
					<Tabs.Tab value="checks">
						{ __( 'URL checks', 'updatebee' ) }
					</Tabs.Tab>
				</Tabs.List>
				<Tabs.Panel value="updates" keepMounted>
					<UpdatesTab showFooter={ 'updates' === activeTab } />
				</Tabs.Panel>
				<Tabs.Panel value="checks" keepMounted>
					<UrlChecksMain visible={ 'checks' === activeTab } />
				</Tabs.Panel>
			</Tabs.Root>
		</div>
	);
};

export default Dashboard;
