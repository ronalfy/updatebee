import { Button, Modal } from '@wordpress/components';
import { __ } from '@wordpress/i18n';

type ConfirmDialogProps = {
	isOpen: boolean;
	title: string;
	message: string;
	confirmLabel: string;
	isDestructive?: boolean;
	isBusy?: boolean;
	onCancel: () => void;
	onConfirm: () => void;
};

const ConfirmDialog = ( props: ConfirmDialogProps ) => {
	const {
		isOpen,
		title,
		message,
		confirmLabel,
		isDestructive = false,
		isBusy = false,
		onCancel,
		onConfirm,
	} = props;

	if ( ! isOpen ) {
		return null;
	}

	const handleClose = () => {
		if ( isBusy ) {
			return;
		}

		onCancel();
	};

	return (
		<Modal
			title={ title }
			onRequestClose={ handleClose }
			shouldCloseOnClickOutside={ false }
		>
			<p>{ message }</p>
			<div className="updatebee-confirm-dialog__actions">
				<Button
					variant="secondary"
					disabled={ isBusy }
					onClick={ handleClose }
				>
					{ __( 'Cancel', 'updatebee' ) }
				</Button>
				<Button
					variant="primary"
					isDestructive={ isDestructive }
					disabled={ isBusy }
					onClick={ onConfirm }
				>
					{ confirmLabel }
				</Button>
			</div>
		</Modal>
	);
};

export default ConfirmDialog;
