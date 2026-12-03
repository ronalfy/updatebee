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
};

/**
 * Sticky footer for the URL checks table.
 *
 * @param props Snackbar state.
 */
const UrlChecksFooter = ( props: UrlChecksFooterProps ) => {
	const { snackbar, onSnackbarClose } = props;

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
