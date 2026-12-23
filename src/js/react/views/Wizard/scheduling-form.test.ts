import {
	defaultSchedulingValues,
	runDaysFromStored,
	scheduleSummary,
	storedDaysFromRunDays,
} from './scheduling-form';

describe( 'wizard scheduling form', () => {
	it( 'treats an empty daily except-list as every day', () => {
		expect( runDaysFromStored( 'daily', [] ) ).toEqual( [
			1, 2, 3, 4, 5, 6, 7,
		] );
		expect(
			storedDaysFromRunDays( 'daily', [ 1, 2, 3, 4, 5, 6, 7 ] )
		).toEqual( [] );
	} );

	it( 'inverts daily except-list days into run days', () => {
		expect( runDaysFromStored( 'daily', [ 1 ] ) ).toEqual( [
			2, 3, 4, 5, 6, 7,
		] );
		expect(
			storedDaysFromRunDays( 'daily', [ 2, 3, 4, 5, 6, 7 ] )
		).toEqual( [ 1 ] );
	} );

	it( 'keeps sub-daily allow-list days unchanged', () => {
		expect(
			runDaysFromStored( 'twelve-hours', [ 2, 3, 4, 5, 6 ] )
		).toEqual( [ 2, 3, 4, 5, 6 ] );
		expect(
			storedDaysFromRunDays( 'twelve-hours', [ 2, 3, 4, 5, 6 ] )
		).toEqual( [ 2, 3, 4, 5, 6 ] );
	} );

	it( 'summarizes the mockup daily schedule', () => {
		expect( scheduleSummary( defaultSchedulingValues() ) ).toBe(
			'Once daily · 03:00 · Every day'
		);
	} );
} );
