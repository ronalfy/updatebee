import {
	defaultSecurityValues,
	hasKeywords,
	normalizeSecurityValues,
	securityValuesAreValid,
} from './security-form';

describe( 'wizard security form', () => {
	it( 'starts from plugin defaults with keywords and scanning off', () => {
		expect( defaultSecurityValues() ).toEqual( {
			delayUpdates: 0,
			keywordsEnabled: false,
			keywords: 'security\nCSRF\nXSS\nCVE\nSSRF',
			scanEnabled: false,
			scanStartTime: '00:00',
			scanDaysList: [ 1, 2, 3, 4, 5, 6, 7 ],
		} );
	} );

	it( 'requires a keyword when matching is on', () => {
		expect( hasKeywords( 'security\nCVE' ) ).toBe( true );
		expect( hasKeywords( '  \n' ) ).toBe( false );
		expect(
			securityValuesAreValid( {
				...defaultSecurityValues(),
				keywordsEnabled: true,
				keywords: '',
			} )
		).toBe( false );
		expect(
			securityValuesAreValid( {
				...defaultSecurityValues(),
				keywordsEnabled: true,
			} )
		).toBe( true );
	} );

	it( 'requires a weekday when scanning is on', () => {
		expect(
			securityValuesAreValid( {
				...defaultSecurityValues(),
				scanEnabled: true,
				scanDaysList: [],
			} )
		).toBe( false );
		expect(
			securityValuesAreValid( {
				...defaultSecurityValues(),
				scanEnabled: true,
			} )
		).toBe( true );
	} );

	it( 'falls back when loaded delay, time, or days are invalid', () => {
		expect(
			normalizeSecurityValues( {
				delayUpdates: -4,
				scanStartTime: 'nope',
				scanDaysList: [ 0, 2, 9, 2 ],
			} )
		).toMatchObject( {
			delayUpdates: 0,
			scanStartTime: '00:00',
			scanDaysList: [ 2 ],
		} );
	} );
} );
