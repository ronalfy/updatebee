import {
	defaultNotificationsValues,
	notificationsNeedRecipients,
	normalizeNotificationsValues,
	parseRecipients,
	recipientsAreValid,
} from './notifications-form';

describe( 'wizard notifications form', () => {
	it( 'starts from plugin defaults with core emails off', () => {
		expect( defaultNotificationsValues() ).toEqual( {
			coreEmails: false,
			recipients: [],
			successes: false,
			successDelivery: 'immediately',
			failures: false,
			failureDelivery: 'immediately',
			fatals: true,
			available: false,
			availableDelivery: 'weekly',
		} );
	} );

	it( 'keeps tokenized recipients and still accepts a comma-separated string', () => {
		expect(
			parseRecipients( [ 'admin@example.com', 'ops@example.com' ] )
		).toEqual( [ 'admin@example.com', 'ops@example.com' ] );
		expect(
			parseRecipients( 'admin@example.com, ops@example.com' )
		).toEqual( [ 'admin@example.com', 'ops@example.com' ] );
	} );

	it( 'rejects an invalid recipient', () => {
		expect(
			recipientsAreValid( [ 'admin@example.com', 'not-an-email' ] )
		).toBe( false );
		expect( recipientsAreValid( [ 'admin@example.com' ] ) ).toBe( true );
	} );

	it( 'requires a recipient when fatals stay on', () => {
		expect(
			notificationsNeedRecipients( defaultNotificationsValues() )
		).toBe( true );
		expect(
			notificationsNeedRecipients( {
				...defaultNotificationsValues(),
				fatals: false,
			} )
		).toBe( false );
	} );

	it( 'falls back when a loaded delivery slug is unknown', () => {
		expect(
			normalizeNotificationsValues( {
				failureDelivery: 'hourly' as never,
				availableDelivery: 'monthly' as never,
			} )
		).toMatchObject( {
			failureDelivery: 'immediately',
			availableDelivery: 'weekly',
		} );
	} );
} );
