import { isWizardStep, WIZARD_STEPS } from './wizard-types';

describe( 'wizard steps', () => {
	it( 'keeps the four setup steps in order', () => {
		expect( WIZARD_STEPS ).toEqual( [
			'policy',
			'scheduling',
			'notifications',
			'security',
		] );
	} );

	it( 'accepts known hash steps', () => {
		expect( isWizardStep( 'policy' ) ).toBe( true );
		expect( isWizardStep( 'dashboard' ) ).toBe( false );
	} );
} );
