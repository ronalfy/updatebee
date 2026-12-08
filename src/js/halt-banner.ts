/**
 * Drop the PHP halt banner once its end time has passed.
 *
 * Upcoming reloads its table on that same timestamp. The banner is outside
 * that view, so it has to leave on its own or the table can show ready
 * updates while the banner still says they are halted.
 */

const BANNER_ROW = '.updatebee-updates-halt-banner-row';

/**
 * Longest delay setTimeout can schedule. A halt may last 30 days, so longer
 * waits are chained until the end time is reached.
 */
const MAX_HALT_TIMER_MS = 2147483647;

/**
 * Remove the settings banner when it is still on the page.
 */
export const removeHaltBanner = (): void => {
	document.querySelector( BANNER_ROW )?.remove();
};

/**
 * Whether a stored end time is already in the past.
 *
 * @param expiresAt Unix time from the banner, in seconds.
 * @param now       Current time in milliseconds.
 */
export const haltBannerHasExpired = (
	expiresAt: number,
	now: number
): boolean => {
	return (
		Number.isFinite( expiresAt ) && expiresAt > 0 && expiresAt * 1000 <= now
	);
};

/**
 * Remove the banner when its end time is reached.
 *
 * A hidden tab can delay the timer, so a later visit checks the end time again.
 */
export const watchHaltBanner = (): void => {
	const row = document.querySelector( BANNER_ROW );
	if ( ! ( row instanceof HTMLElement ) ) {
		return;
	}

	const expiresAt = Number( row.dataset.expiresAt );
	if ( ! Number.isFinite( expiresAt ) || expiresAt <= 0 ) {
		return;
	}

	let timer = 0;
	const removeIfExpired = () => {
		if ( ! haltBannerHasExpired( expiresAt, Date.now() ) ) {
			return;
		}

		window.clearTimeout( timer );
		removeHaltBanner();
	};
	const schedule = () => {
		const remaining = expiresAt * 1000 - Date.now();
		if ( remaining <= 0 ) {
			removeIfExpired();
			return;
		}

		timer = window.setTimeout(
			schedule,
			Math.min( remaining, MAX_HALT_TIMER_MS )
		);
	};
	const onVisible = () => {
		if ( 'visible' === document.visibilityState ) {
			removeIfExpired();
		}
	};

	schedule();
	window.addEventListener( 'focus', removeIfExpired );
	document.addEventListener( 'visibilitychange', onVisible );
};
