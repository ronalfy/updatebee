/**
 * URL check rows and the notice policy edited on Settings.
 */

export type UrlCheck = {
	id: number;
	url: string;
	enabled: boolean;
	label: string;
	requiredPhrase: string;
	cssSelector: string;
	statusCode: number | null;
	exactBody: boolean;
	exactSelectedText: boolean;
	updateUrlNonce: string;
	gearNonce: string;
	deleteNonce: string;
};

export type UrlCheckRow = UrlCheck & {
	enabledLabel: string;
	statusLabel: string;
	exactBodyLabel: string;
	exactSelectedTextLabel: string;
};

export type UrlCheckDraft = {
	url: string;
	label: string;
	enabled: boolean;
	requiredPhrase: string;
	cssSelector: string;
	statusCode: string;
	exactBody: boolean;
	exactSelectedText: boolean;
};

export type UrlCheckNotices = {
	successRecipients: string[];
	failureRecipients: string[];
	successSlack: boolean;
	successDiscord: boolean;
	failureSlack: boolean;
	failureDiscord: boolean;
};

export const emptyUrlCheckNotices = (): UrlCheckNotices => ( {
	successRecipients: [],
	failureRecipients: [],
	successSlack: false,
	successDiscord: false,
	failureSlack: false,
	failureDiscord: false,
} );
