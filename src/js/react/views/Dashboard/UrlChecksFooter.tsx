/**
 * URL checks footer snackbar and DataViews pagination bar.
 */
import { Fill } from '@wordpress/components';
import { DataViews } from '@wordpress/dataviews';
import FloatingNotice from '../../components/FloatingNotice';
import type { SnackbarState } from '../Tools/ToolsFooter';

type UrlChecksFooterProps = {
	snackbar: SnackbarState;
	onSnackbarClose: () => void;
	visible: boolean;
};

/**
 * Sticky footer for the URL checks table.
 *
 * The fill stays off the Automatic updates tab, the same way the save bar
 * stays off this tab.
 *
 * @param props Snackbar state and whether the checks tab is active.
 */
const UrlChecksFooter = ( props: UrlChecksFooterProps ) => {
	const { snackbar, onSnackbarClose, visible } = props;

	if ( ! visible ) {
		return null;
	}

	return (
		<Fill name="updatebeeFooter">
			<div className="updatebee-url-checks-footer">
				<FloatingNotice
					isVisible={ snackbar.isVisible }
					message={ snackbar.message }
					type={ snackbar.type }
					onClose={ onSnackbarClose }
				/>
				<DataViews.Footer />
			</div>
		</Fill>
	);
};

export default UrlChecksFooter;
