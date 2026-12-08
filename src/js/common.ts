/**
 * Common admin stylesheet and halt banner for all UpdateBee screens.
 */
import '../scss/admin.scss';
import { watchHaltBanner } from './halt-banner';

if ( 'loading' === document.readyState ) {
	document.addEventListener( 'DOMContentLoaded', watchHaltBanner );
} else {
	watchHaltBanner();
}
