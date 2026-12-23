/**
 * Wizard security form helpers.
 */
import type { WizardSecurityValues } from './wizard-types';

export const DEFAULT_KEYWORDS = [
	'security',
	'CSRF',
	'XSS',
	'CVE',
	'SSRF',
].join( '\n' );

export const ALL_SCAN_DAYS: number[] = [ 1, 2, 3, 4, 5, 6, 7 ];

/**
 * Plugin defaults for delay, keywords, and scanning.
 */
export const defaultSecurityValues = (): WizardSecurityValues => ( {
	delayUpdates: 0,
	keywordsEnabled: false,
	keywords: DEFAULT_KEYWORDS,
	scanEnabled: false,
	scanStartTime: '00:00',
	scanDaysList: [ ...ALL_SCAN_DAYS ],
} );

/**
 * Normalize a delay-days value.
 *
 * @param value Incoming days value.
 * @return Non-negative integer days.
 */
export const normalizeDelayDays = ( value: unknown ): number => {
	const days = Number( value );
	if ( Number.isFinite( days ) && days >= 0 ) {
		return Math.floor( days );
	}

	return 0;
};

/**
 * Split keyword text into trimmed, non-empty lines.
 *
 * @param value Keyword text.
 * @return Keywords.
 */
export const keywordList = ( value: string ): string[] =>
	value
		.split( /\r\n|\r|\n/ )
		.map( ( line ) => line.trim() )
		.filter( ( line ) => '' !== line );

/**
 * Whether any keyword line is present.
 *
 * @param value Keyword text.
 * @return True when at least one non-empty line exists.
 */
export const hasKeywords = ( value: string ): boolean =>
	keywordList( value ).length > 0;

/**
 * Normalize a clock time to HH:MM.
 *
 * @param value Incoming time.
 * @return HH:MM time.
 */
export const normalizeScanTime = ( value: unknown ): string => {
	if ( 'string' !== typeof value || ! /^\d{2}:\d{2}/.test( value ) ) {
		return '00:00';
	}

	return value.slice( 0, 5 );
};

/**
 * Normalize weekday numbers from 1 through 7.
 *
 * @param value Incoming days.
 * @return Selected days.
 */
export const normalizeScanDays = ( value: unknown ): number[] => {
	if ( ! Array.isArray( value ) ) {
		return [ ...ALL_SCAN_DAYS ];
	}

	const days = value
		.map( ( day ) => Number( day ) )
		.filter( ( day ) => day >= 1 && day <= 7 );

	return [ ...new Set( days ) ].sort( ( left, right ) => left - right );
};

/**
 * Normalize a loaded security payload into form values.
 *
 * @param value Candidate security values.
 * @return Security form values.
 */
export const normalizeSecurityValues = (
	value: Partial< WizardSecurityValues > | undefined
): WizardSecurityValues => {
	const defaults = defaultSecurityValues();
	if ( ! value ) {
		return defaults;
	}

	return {
		delayUpdates: normalizeDelayDays(
			value.delayUpdates ?? defaults.delayUpdates
		),
		keywordsEnabled: Boolean( value.keywordsEnabled ),
		keywords:
			'string' === typeof value.keywords
				? value.keywords
				: defaults.keywords,
		scanEnabled: Boolean( value.scanEnabled ),
		scanStartTime: normalizeScanTime(
			value.scanStartTime ?? defaults.scanStartTime
		),
		scanDaysList: normalizeScanDays(
			value.scanDaysList ?? defaults.scanDaysList
		),
	};
};

/**
 * Whether Finish can save the current security choices.
 *
 * @param values Security form values.
 * @return True when keywords and scan days are valid for the enabled switches.
 */
export const securityValuesAreValid = (
	values: WizardSecurityValues
): boolean => {
	if ( values.keywordsEnabled && ! hasKeywords( values.keywords ) ) {
		return false;
	}

	if ( values.scanEnabled && 0 === values.scanDaysList.length ) {
		return false;
	}

	return true;
};
