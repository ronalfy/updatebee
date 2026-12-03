<?php
/**
 * Register the Dashboard tab.
 *
 * @package updatebee
 */

namespace UpdateBee\Admin\Templates;

// Exit if accessed directly.
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

use UpdateBee\Admin\Feature_Visibility;
use UpdateBee\Functions;
use UpdateBee\Options;
use UpdateBee\UrlChecks\Ajax as Url_Checks_Ajax;

/**
 * Output the dashboard tab and content.
 */
class Dashboard {

	/**
	 * Constructor.
	 */
	public function __construct() {
		add_filter( 'updatebee_admin_tabs', array( $this, 'add_dashboard_tab' ), 1 );
		add_action( 'updatebee_output_dashboard', array( $this, 'output_dashboard_content' ), 1, 2 );
	}

	/**
	 * Add the dashboard tab and callback actions.
	 *
	 * @param array<int, array<string, string>> $tabs Array of tabs.
	 * @return array<int, array<string, string>> Array of tabs.
	 */
	public function add_dashboard_tab( array $tabs ): array {
		$tabs[] = array(
			'get'    => 'dashboard',
			'action' => 'updatebee_output_dashboard',
			'url'    => Functions::get_settings_url( 'dashboard' ),
			'label'  => _x( 'Settings', 'Tab label as Settings', 'updatebee' ),
			'icon'   => 'icon-settings',
		);

		return $tabs;
	}

	/**
	 * Output dashboard settings content.
	 *
	 * @param string      $tab     Current tab.
	 * @param string|null $sub_tab Current sub-tab.
	 */
	public function output_dashboard_content( string $tab, $sub_tab = '' ): void {
		if ( 'dashboard' !== $tab ) {
			return;
		}
		$deps = require Functions::get_plugin_dir( 'build/dashboard.asset.php' );

		$style_deps = array( 'updatebee-admin' );
		if ( wp_style_is( 'wp-dataviews', 'registered' ) ) {
			$style_deps[] = 'wp-dataviews';
		}

		$initial_sub_tab = Functions::get_admin_sub_tab();
		$slack_webhook   = Options::get_options( 'slack_webhook_url' );
		$discord_webhook = Options::get_options( 'discord_webhook_url' );

		wp_enqueue_script(
			'updatebee-dashboard',
			Functions::get_plugin_url( 'build/dashboard.js' ),
			$deps['dependencies'],
			$deps['version'],
			true
		);
		Functions::set_script_translations( 'updatebee-dashboard' );
		wp_enqueue_style(
			'updatebee-dashboard',
			Functions::get_plugin_url( 'build/dashboard.css' ),
			$style_deps,
			is_string( $deps['version'] ) ? $deps['version'] : Functions::get_plugin_version()
		);
		wp_localize_script(
			'updatebee-dashboard',
			'updatebeeDashboard',
			array(
				'retrieveNonce'            => wp_create_nonce( 'updatebee-retrieve-dashboard-settings' ),
				'saveNonce'                => wp_create_nonce( 'updatebee-save-dashboard-settings' ),
				'resetNonce'               => wp_create_nonce( 'updatebee-reset-dashboard-settings' ),
				'showTranslations'         => ! Feature_Visibility::is_hidden( 'translations' ),
				'initialSubtab'            => 'checks' === $initial_sub_tab ? 'checks' : 'updates',
				'settingsUrl'              => esc_url_raw( Functions::get_settings_url( 'dashboard' ) ),
				'urlChecksListNonce'       => wp_create_nonce( Url_Checks_Ajax::NONCE_LIST ),
				'urlChecksCreateNonce'     => wp_create_nonce( Url_Checks_Ajax::NONCE_CREATE ),
				'urlChecksNoticesNonce'    => wp_create_nonce( Url_Checks_Ajax::NONCE_NOTICES ),
				'slackWebhookConfigured'   => is_string( $slack_webhook ) && '' !== $slack_webhook,
				'discordWebhookConfigured' => is_string( $discord_webhook ) && '' !== $discord_webhook,
			)
		);

		unset( $sub_tab );
		?>
		<div id="updatebee-dashboard-container"></div>
		<?php
	}
}
