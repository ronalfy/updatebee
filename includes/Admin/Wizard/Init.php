<?php
/**
 * Setup wizard bootstrap.
 *
 * @package updatebee
 */

namespace UpdateBee\Admin\Wizard;

// Exit if accessed directly.
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

use UpdateBee\Admin\Feature_Visibility;
use UpdateBee\Branding;
use UpdateBee\Functions;

/**
 * Launch, resume, and render the setup wizard.
 */
class Init {

	/**
	 * Site option that hides the Setup Wizard card on Tools.
	 *
	 * @var string
	 */
	public const HIDE_OPTION = 'updatebee_hide_setup_wizard';

	/**
	 * Register wizard hooks.
	 */
	public function run(): void {
		add_action( 'admin_init', array( $this, 'maybe_redirect' ) );

		$ajax = new Ajax();
		$ajax->run();
	}

	/**
	 * Send incomplete or in-progress visits to the wizard screen.
	 */
	public function maybe_redirect(): void {
		if ( ! Functions::can_access_options() ) {
			return;
		}

		$page = filter_input( INPUT_GET, 'page', FILTER_DEFAULT );
		if ( ! is_string( $page ) || 'updatebee' !== sanitize_key( $page ) ) {
			return;
		}

		$tab = Functions::get_admin_tab();
		if ( self::is_hidden() ) {
			if ( 'wizard' === $tab ) {
				wp_safe_redirect( Functions::get_settings_url( Feature_Visibility::get_default_tab() ) );
				exit;
			}
			return;
		}

		if ( 'wizard' === $tab ) {
			if ( ! State::is_in_progress() ) {
				State::start( 'policy' );
			}
			return;
		}

		if ( ! State::should_force_wizard() ) {
			return;
		}

		if ( ! State::is_in_progress() ) {
			State::start( 'policy' );
		}

		wp_safe_redirect( Functions::get_settings_url( 'wizard' ) );
		exit;
	}

	/**
	 * Whether the current request is the wizard screen.
	 *
	 * @return bool True on the wizard tab.
	 */
	public static function is_wizard_request(): bool {
		return 'wizard' === Functions::get_admin_tab();
	}

	/**
	 * Output the wizard page chrome and mount node.
	 */
	public static function render_page(): void {
		self::enqueue_assets();
		?>
		<div class="updatebee-wizard-page">
			<div id="updatebee-wizard-container"></div>
		</div>
		<?php
	}

	/**
	 * Wizard URL used by the Tools relaunch card.
	 *
	 * @return string Wizard admin URL.
	 */
	public static function get_url(): string {
		return Functions::get_settings_url( 'wizard' );
	}

	/**
	 * Whether the Setup Wizard card has been hidden by the user.
	 *
	 * @return bool
	 */
	public static function is_hidden(): bool {
		return (bool) get_site_option( self::HIDE_OPTION, false );
	}

	/**
	 * Persist the Setup Wizard card hide flag and close an in-progress run.
	 *
	 * The update_site_option() function returns false both when the value is unchanged and when the write fails.
	 * An already-hidden card is treated as success.
	 *
	 * @return bool True when the card is hidden.
	 */
	public static function hide(): bool {
		$saved = update_site_option( self::HIDE_OPTION, 1 );
		if ( ! $saved && ! self::is_hidden() ) {
			return false;
		}

		if ( State::is_in_progress() ) {
			State::skip();
		}

		return true;
	}

	/**
	 * Clear the Setup Wizard hide flag so the card can appear again.
	 */
	public static function clear_hide(): void {
		delete_site_option( self::HIDE_OPTION );
	}

	/**
	 * Whether the Tools Setup Wizard card should be shown.
	 *
	 * @return bool
	 */
	public static function should_show_card(): bool {
		return ! self::is_hidden();
	}

	/**
	 * Enqueue the wizard script and style.
	 */
	private static function enqueue_assets(): void {
		$asset_file = Functions::get_plugin_dir( 'build/wizard.asset.php' );
		$deps       = array(
			'dependencies' => array(),
			'version'      => Functions::get_plugin_version(),
		);
		if ( file_exists( $asset_file ) ) {
			$loaded = require $asset_file;
			if ( is_array( $loaded ) ) {
				$deps = wp_parse_args( $loaded, $deps );
			}
		}

		wp_enqueue_script(
			'updatebee-wizard',
			Functions::get_plugin_url( 'build/wizard.js' ),
			$deps['dependencies'],
			$deps['version'],
			true
		);
		Functions::set_script_translations( 'updatebee-wizard' );
		wp_enqueue_style( 'wp-components' );
		wp_enqueue_style(
			'updatebee-wizard',
			Functions::get_plugin_url( 'build/wizard.css' ),
			array( 'updatebee-admin', 'wp-components' ),
			is_string( $deps['version'] ) ? $deps['version'] : Functions::get_plugin_version()
		);

		$state = State::get();
		wp_localize_script(
			'updatebee-wizard',
			'updatebeeWizard',
			array(
				'loadNonce'              => wp_create_nonce( 'updatebee-wizard-load' ),
				'saveNonce'              => wp_create_nonce( 'updatebee-wizard-save-policy' ),
				'saveSchedulingNonce'    => wp_create_nonce( 'updatebee-wizard-save-scheduling' ),
				'saveNotificationsNonce' => wp_create_nonce( 'updatebee-wizard-save-notifications' ),
				'saveSecurityNonce'      => wp_create_nonce( 'updatebee-wizard-save-security' ),
				'stepNonce'              => wp_create_nonce( 'updatebee-wizard-set-step' ),
				'skipNonce'              => wp_create_nonce( 'updatebee-wizard-skip' ),
				'completeNonce'          => wp_create_nonce( 'updatebee-wizard-complete' ),
				'initialStep'            => $state['step'],
				'pluginName'             => Functions::get_plugin_name(),
				'logoUrl'                => Branding::get_default_logo_url(),
				'hasCustomName'          => '' !== Branding::get_saved_name(),
			)
		);
	}
}
