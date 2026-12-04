<?php
/**
 * Import and export update policy without site-specific settings.
 *
 * @package updatebee
 */

namespace UpdateBee\Admin;

// Exit if accessed directly.
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

use UpdateBee\Cron\Updates_Cron;
use UpdateBee\Functions;
use UpdateBee\Options;
use UpdateBee\Tables\Table_Plugins;
use UpdateBee\Tables\Table_Themes;

/**
 * JSON policy transfer. Preview reads the destination site and does not save.
 */
class Policy_Transfer {

	/**
	 * Export nonce action.
	 */
	public const EXPORT_NONCE_ACTION = 'updatebee-export-policy';

	/**
	 * Preview nonce action.
	 */
	public const PREVIEW_NONCE_ACTION = 'updatebee-preview-policy';

	/**
	 * Apply nonce action.
	 */
	public const APPLY_NONCE_ACTION = 'updatebee-apply-policy';

	/**
	 * Document format identifier.
	 */
	private const FORMAT = 'updatebee-policy';

	/**
	 * Supported document version.
	 */
	private const VERSION = 1;

	/**
	 * Site-wide option keys that belong in a policy, with their value types.
	 *
	 * @var array<string, string>
	 */
	private const OPTION_TYPES = array(
		'major_auto_updates'               => 'on_off',
		'minor_auto_updates'               => 'on_off',
		'plugin_auto_updates'              => 'on_off',
		'plugin_auto_updates_custom'       => 'on_off',
		'plugin_manual_updates_only'       => 'on_off',
		'plugin_auto_updates_patches_only' => 'on_off',
		'plugin_updates_disabled'          => 'on_off',
		'theme_auto_updates'               => 'on_off',
		'theme_auto_updates_custom'        => 'on_off',
		'theme_manual_updates_only'        => 'on_off',
		'theme_auto_updates_patches_only'  => 'on_off',
		'theme_updates_disabled'           => 'on_off',
		'translation_auto_updates'         => 'on_off',
		'translation_auto_updates_custom'  => 'on_off',
		'translation_manual_updates_only'  => 'on_off',
		'translation_updates_disabled'     => 'on_off',
		'delay_updates'                    => 'days',
		'block_untested_updates'           => 'on_off',
	);

	/**
	 * Ajax actions for export, preview, and apply.
	 */
	public function run(): void {
		add_action( 'wp_ajax_updatebee_export_policy', array( $this, 'ajax_export' ) );
		add_action( 'wp_ajax_updatebee_preview_policy', array( $this, 'ajax_preview' ) );
		add_action( 'wp_ajax_updatebee_apply_policy', array( $this, 'ajax_apply' ) );
	}

	/**
	 * Download the policy document.
	 */
	public function ajax_export(): void {
		if ( ! Functions::can_access_options() ) {
			wp_die( esc_html__( 'You do not have permission to export policy.', 'updatebee' ) );
		}

		check_ajax_referer( self::EXPORT_NONCE_ACTION, 'nonce' );

		$encoded = wp_json_encode( self::build_document(), JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE );
		if ( ! is_string( $encoded ) ) {
			wp_die( esc_html__( 'Policy could not be exported.', 'updatebee' ) );
		}

		nocache_headers();
		header( 'Content-Type: application/json; charset=utf-8' );
		header( 'Content-Disposition: attachment; filename=updatebee-policy.json' );
		header( 'X-Content-Type-Options: nosniff' );
		echo $encoded; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- JSON download, not HTML.
		exit;
	}

	/**
	 * Diff a policy file against this site without saving.
	 */
	public function ajax_preview(): void {
		if ( ! Functions::can_access_options() ) {
			wp_send_json_error(
				array(
					'message' => __( 'You do not have permission to import policy.', 'updatebee' ),
				)
			);
		}

		check_ajax_referer( self::PREVIEW_NONCE_ACTION, 'nonce' );

		$raw = Settings_Transfer::read_uploaded_json();
		if ( is_wp_error( $raw ) ) {
			wp_send_json_error(
				array(
					'message' => __( 'Policy file was rejected.', 'updatebee' ),
				)
			);
		}

		$preview = self::preview_json( $raw );
		if ( is_wp_error( $preview ) ) {
			wp_send_json_error(
				array(
					'message' => __( 'Policy file was rejected.', 'updatebee' ),
				)
			);
		}

		wp_send_json_success( $preview );
	}

	/**
	 * Apply a policy file using the posted keep or accept choices.
	 */
	public function ajax_apply(): void {
		if ( ! Functions::can_access_options() ) {
			wp_send_json_error(
				array(
					'message' => __( 'You do not have permission to import policy.', 'updatebee' ),
				)
			);
		}

		check_ajax_referer( self::APPLY_NONCE_ACTION, 'nonce' );

		$raw = Settings_Transfer::read_uploaded_json();
		if ( is_wp_error( $raw ) ) {
			wp_send_json_error(
				array(
					'message' => __( 'Policy file was rejected.', 'updatebee' ),
				)
			);
		}

		$choices = self::read_posted_choices();
		if ( is_wp_error( $choices ) ) {
			wp_send_json_error(
				array(
					'message' => __( 'Policy file was rejected.', 'updatebee' ),
				)
			);
		}

		$result = self::apply_json( $raw, $choices );
		if ( is_wp_error( $result ) ) {
			$message = 'updatebee_policy_save_failed' === $result->get_error_code()
				? __( 'Policy could not be imported.', 'updatebee' )
				: __( 'Policy file was rejected.', 'updatebee' );
			wp_send_json_error(
				array(
					'message' => $message,
				)
			);
		}

		wp_send_json_success( $result );
	}

	/**
	 * Build the policy document from the current site.
	 *
	 * @return array<string, mixed> Policy document.
	 */
	public static function build_document(): array {
		return array(
			'format'       => self::FORMAT,
			'version'      => self::VERSION,
			'options'      => self::export_options(),
			'schedules'    => array(
				'plugins' => self::export_schedule( Updates_Cron::CONTEXT_PLUGINS ),
				'themes'  => self::export_schedule( Updates_Cron::CONTEXT_THEMES ),
				'core'    => self::export_schedule( Updates_Cron::CONTEXT_CORE ),
			),
			'plugins'      => self::export_plugins(),
			'themes'       => self::export_themes(),
			'translations' => self::export_translations(),
		);
	}

	/**
	 * Diff a policy document against this site.
	 *
	 * @param string $raw JSON document.
	 * @return array<string, mixed>|\WP_Error Preview payload, or an error.
	 */
	public static function preview_json( string $raw ) {
		$document = self::parse_document( $raw );
		if ( is_wp_error( $document ) ) {
			return $document;
		}

		return self::build_preview( $document );
	}

	/**
	 * Apply a validated policy. Conflicts default to keeping the local rule.
	 *
	 * @param string               $raw     JSON document.
	 * @param array<string, mixed> $choices Plugin, theme, and translation id => keep or accept.
	 * @return array<string, mixed>|\WP_Error Summary, or an error.
	 */
	public static function apply_json( string $raw, array $choices ) {
		$document = self::parse_document( $raw );
		if ( is_wp_error( $document ) ) {
			return $document;
		}

		$choices = self::parse_choices( $choices );
		if ( is_wp_error( $choices ) ) {
			return $choices;
		}

		$preview = self::build_preview( $document );

		return self::apply_document( $document, $preview, $choices );
	}

	/**
	 * Read the choices object posted with an apply request.
	 *
	 * @return array<string, mixed>|\WP_Error Decoded choices, or an error.
	 */
	private static function read_posted_choices() {
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- Caller verifies the apply nonce before this runs.
		if ( ! isset( $_POST['choices'] ) ) {
			return array();
		}

		// phpcs:ignore WordPress.Security.NonceVerification.Missing, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- JSON is validated by parse_choices().
		$raw = wp_unslash( $_POST['choices'] );
		if ( ! is_string( $raw ) || '' === $raw ) {
			return self::rejected();
		}

		try {
			$decoded = json_decode( $raw, true, Settings_Transfer::MAX_DEPTH, JSON_THROW_ON_ERROR );
		} catch ( \JsonException ) {
			return self::rejected();
		}

		if ( ! is_array( $decoded ) ) {
			return self::rejected();
		}

		return $decoded;
	}

	/**
	 * Export allowlisted update-mode options.
	 *
	 * @return array<string, mixed> Option values.
	 */
	private static function export_options(): array {
		$exported = array();
		$current  = self::current_options();

		foreach ( self::OPTION_TYPES as $key => $type ) {
			if ( ! array_key_exists( $key, $current ) ) {
				continue;
			}

			$parsed = 'days' === $type
				? Settings_Transfer::parse_int( $current[ $key ], 0, Settings_Transfer::MAX_DAYS )
				: Settings_Transfer::parse_on_off( $current[ $key ] );
			if ( is_wp_error( $parsed ) ) {
				continue;
			}

			$exported[ $key ] = $parsed;
		}

		return $exported;
	}

	/**
	 * Export one update-check schedule.
	 *
	 * @param string $context plugins, themes, or core.
	 * @return array<string, mixed> Schedule settings.
	 */
	private static function export_schedule( string $context ): array {
		$parsed = Settings_Transfer::parse_schedule_group( Updates_Cron::get_cron_options( $context ) );
		if ( is_wp_error( $parsed ) ) {
			return Updates_Cron::get_cron_defaults();
		}

		return self::schedule_signature( $parsed );
	}

	/**
	 * Export reusable plugin rules, without notes or version skips.
	 *
	 * @return array<string, array<string, mixed>> Plugin file => rule.
	 */
	private static function export_plugins(): array {
		$options = self::current_options();
		$delays  = Table_Plugins::get_all_delay_settings();
		$files   = array();

		foreach ( array( 'auto_update_plugins', 'auto_update_plugins_patches' ) as $key ) {
			foreach ( self::string_list( $options[ $key ] ?? array() ) as $file ) {
				$files[ $file ] = true;
			}
		}

		foreach ( $delays as $file => $row ) {
			unset( $row );
			if ( is_string( $file ) ) {
				$files[ $file ] = true;
			}
		}

		foreach ( self::installed_plugin_files() as $file ) {
			if ( self::list_has( $options['blocked_plugins'] ?? array(), self::plugin_block_id( $file ) ) ) {
				$files[ $file ] = true;
			}
		}

		$rows = array();
		foreach ( array_keys( $files ) as $file ) {
			$validated = Settings_Transfer::parse_plugin_file( $file );
			if ( is_wp_error( $validated ) ) {
				continue;
			}

			$rule = self::plugin_rule_from_state( $validated, $options, $delays );
			if ( self::asset_rule_is_empty( $rule ) ) {
				continue;
			}

			$rows[ $validated ] = $rule;
		}

		return $rows;
	}

	/**
	 * Export reusable theme rules, without notes or version skips.
	 *
	 * @return array<string, array<string, mixed>> Stylesheet => rule.
	 */
	private static function export_themes(): array {
		$options = self::current_options();
		$delays  = Table_Themes::get_all_delay_settings();
		$ids     = array();

		foreach ( array( 'auto_update_themes', 'auto_update_themes_patches' ) as $key ) {
			foreach ( self::string_list( $options[ $key ] ?? array() ) as $stylesheet ) {
				$ids[ $stylesheet ] = true;
			}
		}

		foreach ( $delays as $stylesheet => $row ) {
			unset( $row );
			if ( is_string( $stylesheet ) ) {
				$ids[ $stylesheet ] = true;
			}
		}

		foreach ( self::installed_theme_stylesheets() as $stylesheet ) {
			if ( self::list_has( $options['blocked_themes'] ?? array(), self::theme_block_id( $stylesheet ) ) ) {
				$ids[ $stylesheet ] = true;
			}
		}

		$rows = array();
		foreach ( array_keys( $ids ) as $stylesheet ) {
			$validated = Settings_Transfer::parse_theme_stylesheet( $stylesheet );
			if ( is_wp_error( $validated ) ) {
				continue;
			}

			$rule = self::theme_rule_from_state( $validated, $options, $delays );
			if ( self::asset_rule_is_empty( $rule ) ) {
				continue;
			}

			$rows[ $validated ] = $rule;
		}

		return $rows;
	}

	/**
	 * Export reusable translation locale rules.
	 *
	 * @return array<string, array<string, bool>> Locale => rule.
	 */
	private static function export_translations(): array {
		$options = self::current_options();
		$ids     = array();

		foreach ( array( 'auto_update_translations', 'blocked_translations' ) as $key ) {
			foreach ( self::string_list( $options[ $key ] ?? array() ) as $locale ) {
				$ids[ $locale ] = true;
			}
		}

		$rows = array();
		foreach ( array_keys( $ids ) as $locale ) {
			$validated = Settings_Transfer::parse_translation_slug( $locale );
			if ( is_wp_error( $validated ) ) {
				continue;
			}

			$rule = self::translation_rule_from_state( $validated, $options );
			if ( ! $rule['auto_update'] && ! $rule['blocked'] ) {
				continue;
			}

			$rows[ $validated ] = $rule;
		}

		return $rows;
	}

	/**
	 * Decode and validate a policy document.
	 *
	 * @param string $raw JSON document.
	 * @return array<string, mixed>|\WP_Error Sanitized document, or an error.
	 */
	private static function parse_document( string $raw ) {
		if ( '' === $raw || strlen( $raw ) > Settings_Transfer::MAX_BYTES ) {
			return self::rejected();
		}

		try {
			$decoded = json_decode( $raw, true, Settings_Transfer::MAX_DEPTH, JSON_THROW_ON_ERROR );
		} catch ( \JsonException ) {
			return self::rejected();
		}

		if ( ! is_array( $decoded ) || ! self::is_map( $decoded ) ) {
			return self::rejected();
		}

		if ( ! isset( $decoded['format'] ) || self::FORMAT !== $decoded['format'] ) {
			return self::rejected();
		}

		if ( ! isset( $decoded['version'] ) || self::VERSION !== $decoded['version'] ) {
			return self::rejected();
		}

		$document = array(
			'options'      => array(),
			'schedules'    => array(),
			'plugins'      => array(),
			'themes'       => array(),
			'translations' => array(),
		);

		if ( array_key_exists( 'options', $decoded ) ) {
			$options = self::parse_options_section( $decoded['options'] );
			if ( is_wp_error( $options ) ) {
				return $options;
			}
			$document['options'] = $options;
		}

		if ( array_key_exists( 'schedules', $decoded ) ) {
			$schedules = self::parse_schedules_section( $decoded['schedules'] );
			if ( is_wp_error( $schedules ) ) {
				return $schedules;
			}
			$document['schedules'] = $schedules;
		}

		if ( array_key_exists( 'plugins', $decoded ) ) {
			$plugins = self::parse_asset_section( $decoded['plugins'], 'plugin' );
			if ( is_wp_error( $plugins ) ) {
				return $plugins;
			}
			$document['plugins'] = $plugins;
		}

		if ( array_key_exists( 'themes', $decoded ) ) {
			$themes = self::parse_asset_section( $decoded['themes'], 'theme' );
			if ( is_wp_error( $themes ) ) {
				return $themes;
			}
			$document['themes'] = $themes;
		}

		if ( array_key_exists( 'translations', $decoded ) ) {
			$translations = self::parse_translation_section( $decoded['translations'] );
			if ( is_wp_error( $translations ) ) {
				return $translations;
			}
			$document['translations'] = $translations;
		}

		return $document;
	}

	/**
	 * Validate the site-wide options object.
	 *
	 * @param mixed $section Raw options section.
	 * @return array<string, mixed>|\WP_Error Sanitized options.
	 */
	private static function parse_options_section( $section ) {
		if ( ! is_array( $section ) || ! self::is_map( $section ) ) {
			return self::rejected();
		}

		$clean = array();
		foreach ( $section as $key => $value ) {
			if ( ! is_string( $key ) || ! isset( self::OPTION_TYPES[ $key ] ) ) {
				continue;
			}

			$parsed = 'days' === self::OPTION_TYPES[ $key ]
				? Settings_Transfer::parse_int( $value, 0, Settings_Transfer::MAX_DAYS )
				: Settings_Transfer::parse_on_off( $value );
			if ( is_wp_error( $parsed ) ) {
				return $parsed;
			}

			$clean[ $key ] = $parsed;
		}

		return $clean;
	}

	/**
	 * Validate schedule groups that are present.
	 *
	 * @param mixed $section Raw schedules section.
	 * @return array<string, array<string, mixed>>|\WP_Error Sanitized schedules.
	 */
	private static function parse_schedules_section( $section ) {
		if ( ! is_array( $section ) || ! self::is_map( $section ) ) {
			return self::rejected();
		}

		$clean = array();
		foreach ( $section as $context => $value ) {
			if ( ! is_string( $context ) || ! in_array( $context, Updates_Cron::get_contexts(), true ) ) {
				continue;
			}

			if ( ! is_array( $value ) || ! self::is_map( $value ) ) {
				return self::rejected();
			}

			$parsed = Settings_Transfer::parse_schedule_group( $value );
			if ( is_wp_error( $parsed ) ) {
				return $parsed;
			}

			$clean[ $context ] = self::schedule_signature( $parsed );
		}

		return $clean;
	}

	/**
	 * Validate plugin or theme rules.
	 *
	 * @param mixed  $section Raw section.
	 * @param string $kind    plugin or theme.
	 * @return array<string, array<string, mixed>>|\WP_Error Sanitized rules.
	 */
	private static function parse_asset_section( $section, string $kind ) {
		if ( ! is_array( $section ) || ! self::is_map( $section ) || count( $section ) > Settings_Transfer::MAX_LIST ) {
			return self::rejected();
		}

		$clean = array();
		foreach ( $section as $id => $row ) {
			if ( ! is_string( $id ) ) {
				return self::rejected();
			}

			$validated = 'plugin' === $kind
				? Settings_Transfer::parse_plugin_file( $id )
				: Settings_Transfer::parse_theme_stylesheet( $id );
			if ( is_wp_error( $validated ) ) {
				return $validated;
			}

			if ( ! is_array( $row ) || ! self::is_map( $row ) ) {
				return self::rejected();
			}

			$parsed = self::parse_asset_rule( $row );
			if ( is_wp_error( $parsed ) ) {
				return $parsed;
			}

			$clean[ $validated ] = $parsed;
		}

		return $clean;
	}

	/**
	 * Validate translation locale rules.
	 *
	 * @param mixed $section Raw section.
	 * @return array<string, array<string, bool>>|\WP_Error Sanitized rules.
	 */
	private static function parse_translation_section( $section ) {
		if ( ! is_array( $section ) || ! self::is_map( $section ) || count( $section ) > Settings_Transfer::MAX_LIST ) {
			return self::rejected();
		}

		$clean = array();
		foreach ( $section as $locale => $row ) {
			if ( ! is_string( $locale ) ) {
				return self::rejected();
			}

			$validated = Settings_Transfer::parse_translation_slug( $locale );
			if ( is_wp_error( $validated ) ) {
				return $validated;
			}

			if ( ! is_array( $row ) || ! self::is_map( $row ) ) {
				return self::rejected();
			}

			$parsed = self::parse_translation_rule( $row );
			if ( is_wp_error( $parsed ) ) {
				return $parsed;
			}

			$clean[ $validated ] = $parsed;
		}

		return $clean;
	}

	/**
	 * Validate one plugin or theme rule. Notes and unknown fields are ignored.
	 *
	 * @param array<string, mixed> $row Raw rule.
	 * @return array<string, mixed>|\WP_Error Sanitized rule.
	 */
	private static function parse_asset_rule( array $row ) {
		$clean = self::empty_asset_rule();

		foreach ( array( 'auto_update', 'patches_only', 'blocked' ) as $field ) {
			if ( ! array_key_exists( $field, $row ) ) {
				continue;
			}

			if ( ! is_bool( $row[ $field ] ) ) {
				return self::rejected();
			}

			$clean[ $field ] = $row[ $field ];
		}

		if ( array_key_exists( 'delay_days', $row ) ) {
			if ( null === $row['delay_days'] ) {
				$clean['delay_days'] = null;
			} else {
				$days = Settings_Transfer::parse_int( $row['delay_days'], 0, Settings_Transfer::MAX_DAYS );
				if ( is_wp_error( $days ) ) {
					return $days;
				}
				$clean['delay_days'] = $days;
			}
		}

		if ( array_key_exists( 'allow_untested', $row ) ) {
			if ( null === $row['allow_untested'] ) {
				$clean['allow_untested'] = null;
			} elseif ( true !== $row['allow_untested'] ) {
				return self::rejected();
			} else {
				$clean['allow_untested'] = true;
			}
		}

		return $clean;
	}

	/**
	 * Validate one translation rule.
	 *
	 * @param array<string, mixed> $row Raw rule.
	 * @return array<string, bool>|\WP_Error Sanitized rule.
	 */
	private static function parse_translation_rule( array $row ) {
		$clean = array(
			'auto_update' => false,
			'blocked'     => false,
		);

		foreach ( array( 'auto_update', 'blocked' ) as $field ) {
			if ( ! array_key_exists( $field, $row ) ) {
				continue;
			}

			if ( ! is_bool( $row[ $field ] ) ) {
				return self::rejected();
			}

			$clean[ $field ] = $row[ $field ];
		}

		return $clean;
	}

	/**
	 * Validate the keep or accept map.
	 *
	 * @param array<string, mixed> $choices Raw choices.
	 * @return array<string, array<string, string>>|\WP_Error Sanitized choices.
	 */
	private static function parse_choices( array $choices ) {
		$clean = array(
			'plugins'      => array(),
			'themes'       => array(),
			'translations' => array(),
		);

		foreach ( $clean as $group => $ignored ) {
			unset( $ignored );
			if ( ! array_key_exists( $group, $choices ) ) {
				continue;
			}

			$section = $choices[ $group ];
			if ( ! is_array( $section ) || ! self::is_map( $section ) ) {
				return self::rejected();
			}

			foreach ( $section as $id => $choice ) {
				if ( ! is_string( $id ) || ! is_string( $choice ) || ! in_array( $choice, array( 'keep', 'accept' ), true ) ) {
					return self::rejected();
				}

				$clean[ $group ][ $id ] = $choice;
			}
		}

		return $clean;
	}

	/**
	 * Compare a document with the destination site.
	 *
	 * @param array<string, mixed> $document Sanitized document.
	 * @return array<string, mixed> Preview payload.
	 */
	private static function build_preview( array $document ): array {
		$current  = self::current_options();
		$proposed = $current;
		$options  = isset( $document['options'] ) && is_array( $document['options'] ) ? $document['options'] : array();
		foreach ( $options as $key => $value ) {
			if ( is_string( $key ) ) {
				$proposed[ $key ] = $value;
			}
		}

		$settings = array();
		self::append_mode_group(
			$settings,
			'plugins',
			__( 'Plugin updates', 'updatebee' ),
			$current,
			$proposed,
			array(
				'plugin_updates_disabled'          => __( 'Plugin updates disabled', 'updatebee' ),
				'plugin_manual_updates_only'       => __( 'Plugin updates manual only', 'updatebee' ),
				'plugin_auto_updates_patches_only' => __( 'Plugin patches only', 'updatebee' ),
				'plugin_auto_updates_custom'       => __( 'Plugin updates per plugin', 'updatebee' ),
				'plugin_auto_updates'              => __( 'Plugin automatic updates', 'updatebee' ),
			)
		);
		self::append_mode_group(
			$settings,
			'themes',
			__( 'Theme updates', 'updatebee' ),
			$current,
			$proposed,
			array(
				'theme_updates_disabled'          => __( 'Theme updates disabled', 'updatebee' ),
				'theme_manual_updates_only'       => __( 'Theme updates manual only', 'updatebee' ),
				'theme_auto_updates_patches_only' => __( 'Theme patches only', 'updatebee' ),
				'theme_auto_updates_custom'       => __( 'Theme updates per theme', 'updatebee' ),
				'theme_auto_updates'              => __( 'Theme automatic updates', 'updatebee' ),
			)
		);
		self::append_mode_group(
			$settings,
			'translations',
			__( 'Translation updates', 'updatebee' ),
			$current,
			$proposed,
			array(
				'translation_updates_disabled'    => __( 'Translation updates disabled', 'updatebee' ),
				'translation_manual_updates_only' => __( 'Translation updates manual only', 'updatebee' ),
				'translation_auto_updates_custom' => __( 'Translation updates per locale', 'updatebee' ),
				'translation_auto_updates'        => __( 'Translation automatic updates', 'updatebee' ),
			)
		);

		if ( array_key_exists( 'major_auto_updates', $options ) ) {
			self::push_setting(
				$settings,
				'major_auto_updates',
				__( 'Major core updates', 'updatebee' ),
				self::on_off_label( self::on_off_value( $current, 'major_auto_updates' ) ),
				self::on_off_label( self::on_off_value( $proposed, 'major_auto_updates' ) )
			);
		}

		if ( array_key_exists( 'minor_auto_updates', $options ) ) {
			self::push_setting(
				$settings,
				'minor_auto_updates',
				__( 'Minor core updates', 'updatebee' ),
				self::on_off_label( self::on_off_value( $current, 'minor_auto_updates' ) ),
				self::on_off_label( self::on_off_value( $proposed, 'minor_auto_updates' ) )
			);
		}

		if ( array_key_exists( 'delay_updates', $options ) ) {
			$current_delay  = isset( $current['delay_updates'] ) && is_int( $current['delay_updates'] ) ? $current['delay_updates'] : 0;
			$proposed_delay = isset( $proposed['delay_updates'] ) && is_int( $proposed['delay_updates'] ) ? $proposed['delay_updates'] : 0;
			self::push_setting(
				$settings,
				'delay_updates',
				__( 'Update delay', 'updatebee' ),
				self::delay_label( $current_delay ),
				self::delay_label( $proposed_delay )
			);
		}

		if ( array_key_exists( 'block_untested_updates', $options ) ) {
			self::push_setting(
				$settings,
				'block_untested_updates',
				__( 'Block untested updates', 'updatebee' ),
				self::on_off_label( self::on_off_value( $current, 'block_untested_updates' ) ),
				self::on_off_label( self::on_off_value( $proposed, 'block_untested_updates' ) )
			);
		}

		$timezone  = self::timezone_label();
		$schedules = isset( $document['schedules'] ) && is_array( $document['schedules'] ) ? $document['schedules'] : array();
		foreach ( Updates_Cron::get_contexts() as $context ) {
			if ( ! isset( $schedules[ $context ] ) || ! is_array( $schedules[ $context ] ) ) {
				continue;
			}

			$current_schedule  = self::schedule_signature( Updates_Cron::get_cron_options( $context ) );
			$proposed_schedule = self::schedule_signature( $schedules[ $context ] );
			if ( $current_schedule === $proposed_schedule ) {
				continue;
			}

			$settings[] = array(
				'id'       => 'schedule:' . $context,
				'label'    => self::schedule_context_label( $context ),
				'current'  => self::schedule_label( $current_schedule, $timezone ),
				'proposed' => self::schedule_label( $proposed_schedule, $timezone ),
			);
		}

		$plugin_delays     = Table_Plugins::get_all_delay_settings();
		$theme_delays      = Table_Themes::get_all_delay_settings();
		$installed_plugins = self::installed_plugin_files();
		$installed_themes  = self::installed_theme_stylesheets();
		$additions         = array();
		$conflicts         = array();
		$unmatched         = array();

		$plugins = isset( $document['plugins'] ) && is_array( $document['plugins'] ) ? $document['plugins'] : array();
		foreach ( $plugins as $file => $rule ) {
			if ( ! is_string( $file ) || ! is_array( $rule ) ) {
				continue;
			}

			if ( ! in_array( $file, $installed_plugins, true ) ) {
				$unmatched[] = array(
					'kind' => 'plugin',
					'id'   => $file,
				);
				continue;
			}

			$local = self::plugin_rule_from_state( $file, $current, $plugin_delays );
			self::classify_asset( 'plugin', $file, $local, $rule, $additions, $conflicts );
		}

		$themes = isset( $document['themes'] ) && is_array( $document['themes'] ) ? $document['themes'] : array();
		foreach ( $themes as $stylesheet => $rule ) {
			if ( ! is_string( $stylesheet ) || ! is_array( $rule ) ) {
				continue;
			}

			if ( ! in_array( $stylesheet, $installed_themes, true ) ) {
				$unmatched[] = array(
					'kind' => 'theme',
					'id'   => $stylesheet,
				);
				continue;
			}

			$local = self::theme_rule_from_state( $stylesheet, $current, $theme_delays );
			self::classify_asset( 'theme', $stylesheet, $local, $rule, $additions, $conflicts );
		}

		$translations = isset( $document['translations'] ) && is_array( $document['translations'] ) ? $document['translations'] : array();
		foreach ( $translations as $locale => $rule ) {
			if ( ! is_string( $locale ) || ! is_array( $rule ) ) {
				continue;
			}

			$local = self::translation_rule_from_state( $locale, $current );
			if ( $local === $rule ) {
				continue;
			}

			$row = array(
				'kind'     => 'translation',
				'id'       => $locale,
				'current'  => self::translation_rule_label( $local ),
				'proposed' => self::translation_rule_label( $rule ),
			);

			if ( ! $local['auto_update'] && ! $local['blocked'] ) {
				$additions[] = $row;
				continue;
			}

			$conflicts[] = $row;
		}

		return array(
			'timezone'  => $timezone,
			'settings'  => $settings,
			'additions' => $additions,
			'conflicts' => $conflicts,
			'unmatched' => $unmatched,
		);
	}

	/**
	 * Save the accepted parts of a document.
	 *
	 * @param array<string, mixed>                 $document Sanitized document.
	 * @param array<string, mixed>                 $preview  Preview payload.
	 * @param array<string, array<string, string>> $choices  Keep or accept by id.
	 * @return array<string, mixed>|\WP_Error Summary, or an error.
	 */
	private static function apply_document( array $document, array $preview, array $choices ) {
		$changed = array();
		$applied = array();
		$kept    = array();
		$skipped = array();

		$options = isset( $document['options'] ) && is_array( $document['options'] ) ? $document['options'] : array();
		$current = self::current_options();
		foreach ( $options as $key => $value ) {
			if ( ! is_string( $key ) || ! array_key_exists( $key, $current ) || $current[ $key ] === $value ) {
				continue;
			}

			$saved = Options::update_options( $key, array( $key => $value ) );
			if ( null === $saved ) {
				return self::save_failed();
			}
		}

		$settings = isset( $preview['settings'] ) && is_array( $preview['settings'] ) ? $preview['settings'] : array();
		foreach ( $settings as $row ) {
			if ( is_array( $row ) && isset( $row['label'] ) && is_string( $row['label'] ) ) {
				$changed[] = $row['label'];
			}
		}

		$schedules = isset( $document['schedules'] ) && is_array( $document['schedules'] ) ? $document['schedules'] : array();
		foreach ( $schedules as $context => $schedule ) {
			if ( ! is_string( $context ) || ! is_array( $schedule ) ) {
				continue;
			}

			$current_schedule = self::schedule_signature( Updates_Cron::get_cron_options( $context ) );
			if ( self::schedule_signature( $schedule ) === $current_schedule ) {
				continue;
			}

			Updates_Cron::save_cron_options( $context, $schedule );
		}

		$conflict_index = self::conflict_index( $preview );
		$plugin_rules   = isset( $document['plugins'] ) && is_array( $document['plugins'] ) ? $document['plugins'] : array();
		$plugin_delays  = Table_Plugins::get_all_delay_settings();
		$fresh          = self::current_options();
		$lists          = self::list_state( $fresh );

		foreach ( $plugin_rules as $file => $rule ) {
			if ( ! is_string( $file ) || ! is_array( $rule ) ) {
				continue;
			}

			if ( ! in_array( $file, self::installed_plugin_files(), true ) ) {
				$skipped[] = $file;
				continue;
			}

			$local = self::plugin_rule_from_state( $file, $fresh, $plugin_delays );
			if ( $local === $rule ) {
				continue;
			}

			$choice = $choices['plugins'][ $file ] ?? 'keep';
			if ( isset( $conflict_index[ 'plugin:' . $file ] ) && 'accept' !== $choice ) {
				$kept[] = $file;
				continue;
			}

			$written = self::write_plugin_rule( $file, $rule, $lists );
			if ( is_wp_error( $written ) ) {
				return $written;
			}

			$applied[] = $file;
		}

		$theme_rules  = isset( $document['themes'] ) && is_array( $document['themes'] ) ? $document['themes'] : array();
		$theme_delays = Table_Themes::get_all_delay_settings();
		foreach ( $theme_rules as $stylesheet => $rule ) {
			if ( ! is_string( $stylesheet ) || ! is_array( $rule ) ) {
				continue;
			}

			if ( ! in_array( $stylesheet, self::installed_theme_stylesheets(), true ) ) {
				$skipped[] = $stylesheet;
				continue;
			}

			$local = self::theme_rule_from_state( $stylesheet, $fresh, $theme_delays );
			if ( $local === $rule ) {
				continue;
			}

			$choice = $choices['themes'][ $stylesheet ] ?? 'keep';
			if ( isset( $conflict_index[ 'theme:' . $stylesheet ] ) && 'accept' !== $choice ) {
				$kept[] = $stylesheet;
				continue;
			}

			$written = self::write_theme_rule( $stylesheet, $rule, $lists );
			if ( is_wp_error( $written ) ) {
				return $written;
			}

			$applied[] = $stylesheet;
		}

		$translation_rules = isset( $document['translations'] ) && is_array( $document['translations'] ) ? $document['translations'] : array();
		foreach ( $translation_rules as $locale => $rule ) {
			if ( ! is_string( $locale ) || ! is_array( $rule ) ) {
				continue;
			}

			$local = self::translation_rule_from_state( $locale, $fresh );
			if ( $local === $rule ) {
				continue;
			}

			$choice = $choices['translations'][ $locale ] ?? 'keep';
			if ( isset( $conflict_index[ 'translation:' . $locale ] ) && 'accept' !== $choice ) {
				$kept[] = $locale;
				continue;
			}

			$lists['auto_update_translations'] = self::list_with_member(
				$lists['auto_update_translations'],
				$locale,
				! empty( $rule['auto_update'] )
			);
			$lists['blocked_translations']     = self::list_with_member(
				$lists['blocked_translations'],
				$locale,
				! empty( $rule['blocked'] )
			);
			$applied[]                         = $locale;
		}

		$stored = self::store_lists( $lists, $fresh );
		if ( is_wp_error( $stored ) ) {
			return $stored;
		}

		$unmatched = isset( $preview['unmatched'] ) && is_array( $preview['unmatched'] ) ? $preview['unmatched'] : array();
		foreach ( $unmatched as $row ) {
			if ( is_array( $row ) && isset( $row['id'] ) && is_string( $row['id'] ) && ! in_array( $row['id'], $skipped, true ) ) {
				$skipped[] = $row['id'];
			}
		}

		return array(
			'message' => sprintf(
				/* translators: 1: number of settings changed, 2: number of rules applied, 3: number of exceptions kept, 4: number of items skipped. */
				__( 'Policy applied. %1$d settings changed, %2$d rules applied, %3$d exceptions kept, %4$d items skipped.', 'updatebee' ),
				count( $changed ),
				count( $applied ),
				count( $kept ),
				count( $skipped )
			),
			'changed' => $changed,
			'applied' => $applied,
			'kept'    => $kept,
			'skipped' => $skipped,
		);
	}

	/**
	 * Write one plugin rule into the working lists and the delay table.
	 *
	 * @param string                            $file  Plugin file.
	 * @param array<string, mixed>              $rule  Policy rule.
	 * @param array<string, array<int, string>> $lists Working lists.
	 * @return true|\WP_Error True on success.
	 */
	private static function write_plugin_rule( string $file, array $rule, array &$lists ) {
		$lists['auto_update_plugins']         = self::list_with_member( $lists['auto_update_plugins'], $file, ! empty( $rule['auto_update'] ) );
		$lists['auto_update_plugins_patches'] = self::list_with_member( $lists['auto_update_plugins_patches'], $file, ! empty( $rule['patches_only'] ) );
		$block_id                             = self::plugin_block_id( $file );
		if ( '' !== $block_id ) {
			$lists['blocked_plugins'] = self::list_with_member( $lists['blocked_plugins'], $block_id, ! empty( $rule['blocked'] ) );
		}

		$delay       = array_key_exists( 'delay_days', $rule ) && is_int( $rule['delay_days'] ) ? $rule['delay_days'] : null;
		$local       = Table_Plugins::get_all_delay_settings();
		$local_delay = isset( $local[ $file ]['delay_days'] ) && is_int( $local[ $file ]['delay_days'] ) ? $local[ $file ]['delay_days'] : null;
		if ( $local_delay !== $delay ) {
			$saved = Table_Plugins::save_delay_settings( $file, $delay );
			if ( is_wp_error( $saved ) ) {
				return self::save_failed();
			}
		}

		$allow       = true === ( $rule['allow_untested'] ?? null ) ? true : null;
		$local_allow = ! empty( $local[ $file ]['allow_untested'] ) ? true : null;
		if ( $local_allow !== $allow ) {
			$saved = Table_Plugins::save_untested_setting( $file, $allow );
			if ( is_wp_error( $saved ) ) {
				return self::save_failed();
			}
		}

		return true;
	}

	/**
	 * Write one theme rule into the working lists and the delay table.
	 *
	 * @param string                            $stylesheet Theme stylesheet.
	 * @param array<string, mixed>              $rule       Policy rule.
	 * @param array<string, array<int, string>> $lists Working lists.
	 * @return true|\WP_Error True on success.
	 */
	private static function write_theme_rule( string $stylesheet, array $rule, array &$lists ) {
		$lists['auto_update_themes']         = self::list_with_member( $lists['auto_update_themes'], $stylesheet, ! empty( $rule['auto_update'] ) );
		$lists['auto_update_themes_patches'] = self::list_with_member( $lists['auto_update_themes_patches'], $stylesheet, ! empty( $rule['patches_only'] ) );
		$block_id                            = self::theme_block_id( $stylesheet );
		if ( '' !== $block_id ) {
			$lists['blocked_themes'] = self::list_with_member( $lists['blocked_themes'], $block_id, ! empty( $rule['blocked'] ) );
		}

		$delay       = array_key_exists( 'delay_days', $rule ) && is_int( $rule['delay_days'] ) ? $rule['delay_days'] : null;
		$local       = Table_Themes::get_all_delay_settings();
		$local_delay = isset( $local[ $stylesheet ]['delay_days'] ) && is_int( $local[ $stylesheet ]['delay_days'] ) ? $local[ $stylesheet ]['delay_days'] : null;
		if ( $local_delay !== $delay ) {
			$saved = Table_Themes::save_delay_settings( $stylesheet, $delay );
			if ( is_wp_error( $saved ) ) {
				return self::save_failed();
			}
		}

		$allow       = true === ( $rule['allow_untested'] ?? null ) ? true : null;
		$local_allow = ! empty( $local[ $stylesheet ]['allow_untested'] ) ? true : null;
		if ( $local_allow !== $allow ) {
			$saved = Table_Themes::save_untested_setting( $stylesheet, $allow );
			if ( is_wp_error( $saved ) ) {
				return self::save_failed();
			}
		}

		return true;
	}

	/**
	 * Persist list options that differ from the site.
	 *
	 * @param array<string, array<int, string>> $lists   Working lists.
	 * @param array<string, mixed>              $current Options before list edits.
	 * @return true|\WP_Error True on success.
	 */
	private static function store_lists( array $lists, array $current ) {
		foreach ( $lists as $key => $list ) {
			$existing = isset( $current[ $key ] ) && is_array( $current[ $key ] ) ? array_values( self::string_list( $current[ $key ] ) ) : array();
			if ( $existing === $list ) {
				continue;
			}

			$saved = Options::update_options( $key, $list );
			if ( null === $saved ) {
				return self::save_failed();
			}
		}

		return true;
	}

	/**
	 * Copy the list options a policy can merge.
	 *
	 * @param array<string, mixed> $options Current options.
	 * @return array<string, array<int, string>> List copies.
	 */
	private static function list_state( array $options ): array {
		$keys  = array(
			'auto_update_plugins',
			'auto_update_plugins_patches',
			'blocked_plugins',
			'auto_update_themes',
			'auto_update_themes_patches',
			'blocked_themes',
			'auto_update_translations',
			'blocked_translations',
		);
		$lists = array();

		foreach ( $keys as $key ) {
			$lists[ $key ] = array_values( self::string_list( $options[ $key ] ?? array() ) );
		}

		return $lists;
	}

	/**
	 * Index preview conflicts by kind and id.
	 *
	 * @param array<string, mixed> $preview Preview payload.
	 * @return array<string, true> Conflict keys.
	 */
	private static function conflict_index( array $preview ): array {
		$index = array();
		$rows  = isset( $preview['conflicts'] ) && is_array( $preview['conflicts'] ) ? $preview['conflicts'] : array();
		foreach ( $rows as $row ) {
			if ( ! is_array( $row ) || ! isset( $row['kind'], $row['id'] ) || ! is_string( $row['kind'] ) || ! is_string( $row['id'] ) ) {
				continue;
			}

			$index[ $row['kind'] . ':' . $row['id'] ] = true;
		}

		return $index;
	}

	/**
	 * Add a plugin or theme to the addition or conflict list.
	 *
	 * @param string                            $kind      plugin or theme.
	 * @param string                            $id        Asset id.
	 * @param array<string, mixed>              $local     Destination rule.
	 * @param array<string, mixed>              $proposed  Policy rule.
	 * @param array<int, array<string, string>> $additions Addition rows.
	 * @param array<int, array<string, string>> $conflicts Conflict rows.
	 */
	private static function classify_asset( string $kind, string $id, array $local, array $proposed, array &$additions, array &$conflicts ): void {
		if ( $local === $proposed ) {
			return;
		}

		$row = array(
			'kind'     => $kind,
			'id'       => $id,
			'current'  => self::asset_rule_label( $local ),
			'proposed' => self::asset_rule_label( $proposed ),
		);

		if ( self::asset_rule_is_empty( $local ) ) {
			$additions[] = $row;
			return;
		}

		$conflicts[] = $row;
	}

	/**
	 * Add one mode row, or individual flags when the mode label stays the same.
	 *
	 * @param array<int, array<string, string>> $rows     Setting rows.
	 * @param string                            $prefix   plugins, themes, or translations.
	 * @param string                            $label    Group label.
	 * @param array<string, mixed>              $current  Current options.
	 * @param array<string, mixed>              $proposed Proposed options.
	 * @param array<string, string>             $flags    Flag key => label.
	 */
	private static function append_mode_group( array &$rows, string $prefix, string $label, array $current, array $proposed, array $flags ): void {
		$current_mode  = self::extension_mode_label( $current, $prefix );
		$proposed_mode = self::extension_mode_label( $proposed, $prefix );
		if ( $current_mode !== $proposed_mode ) {
			self::push_setting( $rows, $prefix, $label, $current_mode, $proposed_mode );
			return;
		}

		foreach ( $flags as $key => $flag_label ) {
			$left  = self::on_off_value( $current, $key );
			$right = self::on_off_value( $proposed, $key );
			if ( $left === $right ) {
				continue;
			}

			self::push_setting( $rows, $key, $flag_label, self::on_off_label( $left ), self::on_off_label( $right ) );
		}
	}

	/**
	 * Add a setting row when the displayed values differ.
	 *
	 * @param array<int, array<string, string>> $rows     Setting rows.
	 * @param string                            $id       Stable id.
	 * @param string                            $label    Display label.
	 * @param string                            $current  Current display value.
	 * @param string                            $proposed Proposed display value.
	 */
	private static function push_setting( array &$rows, string $id, string $label, string $current, string $proposed ): void {
		if ( $current === $proposed ) {
			return;
		}

		$rows[] = array(
			'id'       => $id,
			'label'    => $label,
			'current'  => $current,
			'proposed' => $proposed,
		);
	}

	/**
	 * Current main options.
	 *
	 * @return array<string, mixed> Options.
	 */
	private static function current_options(): array {
		$options = Options::get_options();

		return is_array( $options ) ? $options : array();
	}

	/**
	 * Plugin rule stored on this site.
	 *
	 * @param string                              $file    Plugin file.
	 * @param array<string, mixed>                $options Current options.
	 * @param array<string, array<string, mixed>> $delays Delay rows.
	 * @return array<string, mixed> Rule.
	 */
	private static function plugin_rule_from_state( string $file, array $options, array $delays ): array {
		$delay = isset( $delays[ $file ]['delay_days'] ) && is_int( $delays[ $file ]['delay_days'] ) ? $delays[ $file ]['delay_days'] : null;
		$allow = ! empty( $delays[ $file ]['allow_untested'] ) ? true : null;

		return array(
			'auto_update'    => self::list_has( $options['auto_update_plugins'] ?? array(), $file ),
			'patches_only'   => self::list_has( $options['auto_update_plugins_patches'] ?? array(), $file ),
			'blocked'        => self::list_has( $options['blocked_plugins'] ?? array(), self::plugin_block_id( $file ) ),
			'delay_days'     => $delay,
			'allow_untested' => $allow,
		);
	}

	/**
	 * Theme rule stored on this site.
	 *
	 * @param string                              $stylesheet Theme stylesheet.
	 * @param array<string, mixed>                $options    Current options.
	 * @param array<string, array<string, mixed>> $delays    Delay rows.
	 * @return array<string, mixed> Rule.
	 */
	private static function theme_rule_from_state( string $stylesheet, array $options, array $delays ): array {
		$delay = isset( $delays[ $stylesheet ]['delay_days'] ) && is_int( $delays[ $stylesheet ]['delay_days'] ) ? $delays[ $stylesheet ]['delay_days'] : null;
		$allow = ! empty( $delays[ $stylesheet ]['allow_untested'] ) ? true : null;

		return array(
			'auto_update'    => self::list_has( $options['auto_update_themes'] ?? array(), $stylesheet ),
			'patches_only'   => self::list_has( $options['auto_update_themes_patches'] ?? array(), $stylesheet ),
			'blocked'        => self::list_has( $options['blocked_themes'] ?? array(), self::theme_block_id( $stylesheet ) ),
			'delay_days'     => $delay,
			'allow_untested' => $allow,
		);
	}

	/**
	 * Translation rule stored on this site.
	 *
	 * @param string               $locale  Locale slug.
	 * @param array<string, mixed> $options Current options.
	 * @return array<string, bool> Rule.
	 */
	private static function translation_rule_from_state( string $locale, array $options ): array {
		return array(
			'auto_update' => self::list_has( $options['auto_update_translations'] ?? array(), $locale ),
			'blocked'     => self::list_has( $options['blocked_translations'] ?? array(), $locale ),
		);
	}

	/**
	 * Blank plugin or theme rule.
	 *
	 * @return array<string, mixed> Rule.
	 */
	private static function empty_asset_rule(): array {
		return array(
			'auto_update'    => false,
			'patches_only'   => false,
			'blocked'        => false,
			'delay_days'     => null,
			'allow_untested' => null,
		);
	}

	/**
	 * Whether a plugin or theme rule changes nothing on its own.
	 *
	 * @param array<string, mixed> $rule Rule.
	 * @return bool True when every field is the default.
	 */
	private static function asset_rule_is_empty( array $rule ): bool {
		return empty( $rule['auto_update'] )
			&& empty( $rule['patches_only'] )
			&& empty( $rule['blocked'] )
			&& null === ( $rule['delay_days'] ?? null )
			&& true !== ( $rule['allow_untested'] ?? null );
	}

	/**
	 * Display label for a plugin or theme rule.
	 *
	 * @param array<string, mixed> $rule Rule.
	 * @return string Label.
	 */
	private static function asset_rule_label( array $rule ): string {
		if ( self::asset_rule_is_empty( $rule ) ) {
			return __( 'No rule', 'updatebee' );
		}

		$parts = array();
		if ( ! empty( $rule['blocked'] ) ) {
			$parts[] = __( 'Blocked', 'updatebee' );
		} elseif ( ! empty( $rule['patches_only'] ) ) {
			$parts[] = __( 'Patches only', 'updatebee' );
		} elseif ( ! empty( $rule['auto_update'] ) ) {
			$parts[] = __( 'Auto-update', 'updatebee' );
		}

		if ( isset( $rule['delay_days'] ) && is_int( $rule['delay_days'] ) ) {
			$parts[] = self::delay_label( $rule['delay_days'] );
		}

		if ( true === ( $rule['allow_untested'] ?? null ) ) {
			$parts[] = __( 'Allow untested updates', 'updatebee' );
		}

		return implode( ', ', $parts );
	}

	/**
	 * Display label for a translation rule.
	 *
	 * @param array<string, bool> $rule Rule.
	 * @return string Label.
	 */
	private static function translation_rule_label( array $rule ): string {
		if ( ! empty( $rule['blocked'] ) && ! empty( $rule['auto_update'] ) ) {
			return __( 'Blocked, auto-update', 'updatebee' );
		}

		if ( ! empty( $rule['blocked'] ) ) {
			return __( 'Blocked', 'updatebee' );
		}

		if ( ! empty( $rule['auto_update'] ) ) {
			return __( 'Auto-update', 'updatebee' );
		}

		return __( 'No rule', 'updatebee' );
	}

	/**
	 * Effective update mode for plugins, themes, or translations.
	 *
	 * @param array<string, mixed> $options Options.
	 * @param string               $prefix  plugins, themes, or translations.
	 * @return string Mode label.
	 */
	private static function extension_mode_label( array $options, string $prefix ): string {
		$singular = 'plugins' === $prefix ? 'plugin' : ( 'themes' === $prefix ? 'theme' : 'translation' );

		if ( 'on' === self::on_off_value( $options, $singular . '_updates_disabled' ) ) {
			return __( 'Disabled', 'updatebee' );
		}

		if ( 'on' === self::on_off_value( $options, $singular . '_manual_updates_only' ) ) {
			return __( 'Manual only', 'updatebee' );
		}

		if ( 'translation' !== $singular && 'on' === self::on_off_value( $options, $singular . '_auto_updates_patches_only' ) ) {
			return __( 'Patches only', 'updatebee' );
		}

		if ( 'on' === self::on_off_value( $options, $singular . '_auto_updates_custom' ) ) {
			if ( 'plugin' === $singular ) {
				return __( 'Choose per plugin', 'updatebee' );
			}

			if ( 'theme' === $singular ) {
				return __( 'Choose per theme', 'updatebee' );
			}

			return __( 'Choose per locale', 'updatebee' );
		}

		if ( 'on' === self::on_off_value( $options, $singular . '_auto_updates' ) ) {
			return __( 'Automatic', 'updatebee' );
		}

		return __( 'Off', 'updatebee' );
	}

	/**
	 * Read an on/off option.
	 *
	 * @param array<string, mixed> $options Options.
	 * @param string               $key     Option key.
	 * @return string on or off.
	 */
	private static function on_off_value( array $options, string $key ): string {
		return isset( $options[ $key ] ) && 'on' === $options[ $key ] ? 'on' : 'off';
	}

	/**
	 * Display label for an on/off value.
	 *
	 * @param string $value on or off.
	 * @return string Label.
	 */
	private static function on_off_label( string $value ): string {
		return 'on' === $value ? __( 'On', 'updatebee' ) : __( 'Off', 'updatebee' );
	}

	/**
	 * Display label for a delay in days.
	 *
	 * @param int $days Delay days.
	 * @return string Label.
	 */
	private static function delay_label( int $days ): string {
		if ( 0 === $days ) {
			return __( 'No delay', 'updatebee' );
		}

		if ( 1 === $days ) {
			return __( '1 day', 'updatebee' );
		}

		return sprintf(
			/* translators: %d: number of days. */
			__( '%d days', 'updatebee' ),
			$days
		);
	}

	/**
	 * Display label for a schedule context.
	 *
	 * @param string $context plugins, themes, or core.
	 * @return string Label.
	 */
	private static function schedule_context_label( string $context ): string {
		switch ( $context ) {
			case Updates_Cron::CONTEXT_THEMES:
				return __( 'Theme update schedule', 'updatebee' );
			case Updates_Cron::CONTEXT_CORE:
				return __( 'Core update schedule', 'updatebee' );
			default:
				return __( 'Plugin update schedule', 'updatebee' );
		}
	}

	/**
	 * Display a schedule in the destination timezone.
	 *
	 * @param array<string, mixed> $schedule  Schedule fields.
	 * @param string               $timezone  Timezone label.
	 * @return string Label.
	 */
	private static function schedule_label( array $schedule, string $timezone ): string {
		$slug = isset( $schedule['schedule'] ) ? (string) $schedule['schedule'] : 'twelve-hours';
		$time = self::clock_label( isset( $schedule['start_time'] ) ? (string) $schedule['start_time'] : '00:00' );
		$day  = self::weekday_label( isset( $schedule['day'] ) ? (string) $schedule['day'] : 'sunday' );
		$when = self::schedule_when( $slug, $schedule, $day, $time );

		if ( '' === $timezone ) {
			return $when;
		}

		return sprintf(
			/* translators: 1: schedule description, 2: timezone name. */
			__( '%1$s (%2$s)', 'updatebee' ),
			$when,
			$timezone
		);
	}

	/**
	 * Describe when a schedule runs, without the timezone name.
	 *
	 * @param string               $slug     Schedule slug.
	 * @param array<string, mixed> $schedule Schedule fields.
	 * @param string               $day      Translated weekday.
	 * @param string               $time     Translated clock time.
	 * @return string Description.
	 */
	private static function schedule_when( string $slug, array $schedule, string $day, string $time ): string {
		switch ( $slug ) {
			case 'weekly':
				return sprintf(
					/* translators: 1: weekday, 2: time. */
					__( '%1$s at %2$s', 'updatebee' ),
					$day,
					$time
				);
			case 'two-weeks':
				$week = isset( $schedule['week'] ) && '2' === (string) $schedule['week']
					? __( 'week two', 'updatebee' )
					: __( 'week one', 'updatebee' );
				return sprintf(
					/* translators: 1: week one or week two, 2: weekday, 3: time. */
					__( 'Every two weeks, %1$s, %2$s at %3$s', 'updatebee' ),
					$week,
					$day,
					$time
				);
			case 'monthly':
				$day_num = isset( $schedule['day_num'] ) ? (string) $schedule['day_num'] : '1';
				return sprintf(
					/* translators: 1: day of the month, 2: time. */
					__( 'Monthly on day %1$s at %2$s', 'updatebee' ),
					$day_num,
					$time
				);
			case 'daily':
				return sprintf(
					/* translators: %s: time. */
					__( 'Daily at %s', 'updatebee' ),
					$time
				);
			case 'hourly':
				return sprintf(
					/* translators: %s: time. */
					__( 'Hourly at %s', 'updatebee' ),
					$time
				);
			case 'two-hours':
				return sprintf(
					/* translators: %s: time. */
					__( 'Every two hours at %s', 'updatebee' ),
					$time
				);
			case 'three-hours':
				return sprintf(
					/* translators: %s: time. */
					__( 'Every three hours at %s', 'updatebee' ),
					$time
				);
			case 'six-hours':
				return sprintf(
					/* translators: %s: time. */
					__( 'Every six hours at %s', 'updatebee' ),
					$time
				);
			case 'twelve-hours':
				return sprintf(
					/* translators: %s: time. */
					__( 'Every twelve hours at %s', 'updatebee' ),
					$time
				);
			default:
				return sprintf(
					/* translators: 1: schedule slug, 2: time. */
					__( '%1$s at %2$s', 'updatebee' ),
					$slug,
					$time
				);
		}
	}

	/**
	 * Format HH:MM as a 12-hour clock time.
	 *
	 * @param string $time Start time.
	 * @return string Clock label.
	 */
	private static function clock_label( string $time ): string {
		if ( 1 !== preg_match( '/^(\d{2}):(\d{2})$/', $time, $matches ) ) {
			return $time;
		}

		$hour    = (int) $matches[1];
		$minute  = $matches[2];
		$suffix  = $hour >= 12 ? __( 'p.m.', 'updatebee' ) : __( 'a.m.', 'updatebee' );
		$hour_12 = $hour % 12;
		if ( 0 === $hour_12 ) {
			$hour_12 = 12;
		}

		return sprintf(
			/* translators: 1: hour, 2: minutes, 3: a.m. or p.m. */
			__( '%1$d:%2$s %3$s', 'updatebee' ),
			$hour_12,
			$minute,
			$suffix
		);
	}

	/**
	 * Translate a weekday slug.
	 *
	 * @param string $day Weekday slug.
	 * @return string Weekday.
	 */
	private static function weekday_label( string $day ): string {
		switch ( $day ) {
			case 'monday':
				return __( 'Monday', 'updatebee' );
			case 'tuesday':
				return __( 'Tuesday', 'updatebee' );
			case 'wednesday':
				return __( 'Wednesday', 'updatebee' );
			case 'thursday':
				return __( 'Thursday', 'updatebee' );
			case 'friday':
				return __( 'Friday', 'updatebee' );
			case 'saturday':
				return __( 'Saturday', 'updatebee' );
			default:
				return __( 'Sunday', 'updatebee' );
		}
	}

	/**
	 * Timezone name used to label schedule times on this site.
	 *
	 * @return string Timezone, GMT offset, or an empty string.
	 */
	private static function timezone_label(): string {
		if ( function_exists( 'wp_timezone_string' ) ) {
			$zone = wp_timezone_string();
			if ( is_string( $zone ) && '' !== $zone ) {
				return $zone;
			}
		}

		$timezone = get_option( 'timezone_string' );
		if ( is_string( $timezone ) && '' !== $timezone ) {
			return $timezone;
		}

		$offset = get_option( 'gmt_offset' );
		if ( is_numeric( $offset ) && 0.0 !== (float) $offset ) {
			$hours   = (float) $offset;
			$sign    = $hours >= 0 ? '+' : '-';
			$abs     = abs( $hours );
			$whole   = (int) $abs;
			$minutes = (int) round( ( $abs - $whole ) * 60 );

			return sprintf( 'UTC%s%02d:%02d', $sign, $whole, $minutes );
		}

		return 'UTC';
	}

	/**
	 * Fill a schedule with defaults and sort the day list.
	 *
	 * @param array<string, mixed> $schedule Partial schedule.
	 * @return array<string, mixed> Complete schedule.
	 */
	private static function schedule_signature( array $schedule ): array {
		$signature = Updates_Cron::get_cron_defaults();
		foreach ( $signature as $field => $fallback ) {
			if ( array_key_exists( $field, $schedule ) ) {
				$signature[ $field ] = $schedule[ $field ];
			} else {
				$signature[ $field ] = $fallback;
			}
		}

		$days = array();
		if ( isset( $signature['days_list'] ) && is_array( $signature['days_list'] ) ) {
			foreach ( $signature['days_list'] as $day ) {
				if ( is_int( $day ) ) {
					$days[] = $day;
				}
			}
		}

		$days = array_values( array_unique( $days ) );
		sort( $days );
		$signature['days_list'] = $days;

		return $signature;
	}

	/**
	 * Installed plugin basenames.
	 *
	 * @return array<int, string> Plugin files.
	 */
	private static function installed_plugin_files(): array {
		if ( ! function_exists( 'get_plugins' ) ) {
			return array();
		}

		$plugins = get_plugins();
		if ( ! is_array( $plugins ) ) {
			return array();
		}

		$filtered = apply_filters( 'all_plugins', $plugins );
		if ( ! is_array( $filtered ) ) {
			return array();
		}

		$files = array();
		foreach ( $filtered as $file => $data ) {
			unset( $data );
			if ( is_string( $file ) ) {
				$files[] = $file;
			}
		}

		return $files;
	}

	/**
	 * Installed theme stylesheets.
	 *
	 * @return array<int, string> Stylesheets.
	 */
	private static function installed_theme_stylesheets(): array {
		if ( ! function_exists( 'wp_get_themes' ) ) {
			return array();
		}

		$themes = wp_get_themes();
		if ( ! is_array( $themes ) ) {
			return array();
		}

		$filtered = apply_filters( 'all_themes', $themes );
		if ( ! is_array( $filtered ) ) {
			return array();
		}

		$ids = array();
		foreach ( $filtered as $stylesheet => $theme ) {
			unset( $theme );
			if ( is_string( $stylesheet ) ) {
				$ids[] = $stylesheet;
			}
		}

		return $ids;
	}

	/**
	 * Block-list id for a plugin file.
	 *
	 * @param string $file Plugin file.
	 * @return string Sanitized directory slug.
	 */
	private static function plugin_block_id( string $file ): string {
		$id = sanitize_title( dirname( $file ) );

		return is_string( $id ) ? $id : '';
	}

	/**
	 * Block-list id for a theme stylesheet.
	 *
	 * @param string $stylesheet Theme stylesheet.
	 * @return string Sanitized stylesheet.
	 */
	private static function theme_block_id( string $stylesheet ): string {
		$id = sanitize_title( $stylesheet );

		return is_string( $id ) ? $id : '';
	}

	/**
	 * Whether a string list contains an item.
	 *
	 * @param mixed  $values List value.
	 * @param string $item   Item.
	 * @return bool True when the item is present.
	 */
	private static function list_has( $values, string $item ): bool {
		if ( '' === $item || ! is_array( $values ) ) {
			return false;
		}

		return in_array( $item, $values, true );
	}

	/**
	 * String values from a list.
	 *
	 * @param mixed $values List value.
	 * @return array<int, string> Strings.
	 */
	private static function string_list( $values ): array {
		if ( ! is_array( $values ) ) {
			return array();
		}

		$clean = array();
		foreach ( $values as $item ) {
			if ( is_string( $item ) && '' !== $item ) {
				$clean[] = $item;
			}
		}

		return $clean;
	}

	/**
	 * Add or remove one string in a list.
	 *
	 * @param array<int, string> $values  Current list.
	 * @param string             $item    Item.
	 * @param bool               $enabled True to add the item.
	 * @return array<int, string> Updated list.
	 */
	private static function list_with_member( array $values, string $item, bool $enabled ): array {
		if ( '' === $item ) {
			return array_values( $values );
		}

		$clean = array();
		$found = false;
		foreach ( $values as $value ) {
			if ( $value === $item ) {
				$found = true;
				if ( $enabled ) {
					$clean[] = $value;
				}
				continue;
			}

			$clean[] = $value;
		}

		if ( $enabled && ! $found ) {
			$clean[] = $item;
		}

		return array_values( array_unique( $clean ) );
	}

	/**
	 * Whether an array came from a JSON object.
	 *
	 * @param array<mixed> $value Decoded value.
	 * @return bool True when the value is empty or keyed by strings.
	 */
	private static function is_map( array $value ): bool {
		return array() === $value || ! array_is_list( $value );
	}

	/**
	 * Generic rejection for a document that failed validation.
	 *
	 * @return \WP_Error Rejection error.
	 */
	private static function rejected(): \WP_Error {
		return new \WP_Error( 'updatebee_policy_rejected', __( 'Policy file was rejected.', 'updatebee' ) );
	}

	/**
	 * Failure while saving an already validated document.
	 *
	 * @return \WP_Error Save error.
	 */
	private static function save_failed(): \WP_Error {
		return new \WP_Error( 'updatebee_policy_save_failed', __( 'Policy could not be imported.', 'updatebee' ) );
	}
}
