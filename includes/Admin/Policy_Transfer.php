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

		$encoded = self::export_json();
		if ( is_wp_error( $encoded ) ) {
			wp_die( esc_html( $encoded->get_error_message() ) );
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

		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- The apply nonce is verified above.
		$revision = isset( $_POST['revision'] ) ? sanitize_text_field( wp_unslash( $_POST['revision'] ) ) : '';
		$result   = self::apply_json( $raw, $choices, $revision );
		if ( is_wp_error( $result ) ) {
			$code = $result->get_error_code();
			if ( 'updatebee_policy_save_failed' === $code || 'updatebee_cron_schedule_failed' === $code ) {
				$message = __( 'Policy could not be imported.', 'updatebee' );
			} elseif ( 'updatebee_policy_preview_required' === $code ) {
				$message = $result->get_error_message();
			} else {
				$message = __( 'Policy file was rejected.', 'updatebee' );
			}
			$payload = array(
				'message' => $message,
			);
			$data    = $result->get_error_data();
			if ( is_array( $data ) && isset( $data['preview'] ) && is_array( $data['preview'] ) ) {
				$payload['preview'] = $data['preview'];
			}
			wp_send_json_error( $payload );
		}

		wp_send_json_success( $result );
	}

	/**
	 * Build the policy document from the current site.
	 *
	 * @return array<string, mixed>|\WP_Error Policy document, or an error when a delay cannot be exported.
	 */
	public static function build_document() {
		$plugins = self::export_plugins();
		if ( is_wp_error( $plugins ) ) {
			return $plugins;
		}

		$themes = self::export_themes();
		if ( is_wp_error( $themes ) ) {
			return $themes;
		}

		return array(
			'format'       => self::FORMAT,
			'version'      => self::VERSION,
			'options'      => self::export_options(),
			'schedules'    => array(
				'plugins' => self::export_schedule( Updates_Cron::CONTEXT_PLUGINS ),
				'themes'  => self::export_schedule( Updates_Cron::CONTEXT_THEMES ),
				'core'    => self::export_schedule( Updates_Cron::CONTEXT_CORE ),
			),
			'plugins'      => $plugins,
			'themes'       => $themes,
			'translations' => self::export_translations(),
		);
	}

	/**
	 * Encode a policy for download, or refuse a document the importer would reject.
	 *
	 * @return string|\WP_Error JSON document, or an error when the policy cannot be transferred.
	 */
	public static function export_json() {
		$document = self::build_document();
		if ( is_wp_error( $document ) ) {
			return $document;
		}

		return self::encode_document( $document );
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

		return self::preview_with_revision( $document );
	}

	/**
	 * Apply a validated policy. Each conflict needs an explicit keep or accept choice.
	 *
	 * @param string               $raw      JSON document.
	 * @param array<string, mixed> $choices  Plugin, theme, and translation id => keep or accept.
	 * @param string|null          $revision Preview revision the user approved, or null when the caller is not the modal.
	 * @return array<string, mixed>|\WP_Error Summary, or an error.
	 */
	public static function apply_json( string $raw, array $choices, ?string $revision = null ) {
		$document = self::parse_document( $raw );
		if ( is_wp_error( $document ) ) {
			return $document;
		}

		$choices = self::parse_choices( $choices );
		if ( is_wp_error( $choices ) ) {
			return $choices;
		}

		$preview = self::preview_with_revision( $document );
		if ( null !== $revision && ! hash_equals( (string) $preview['revision'], $revision ) ) {
			return new \WP_Error(
				'updatebee_policy_preview_required',
				__( 'Preview this policy again before importing it.', 'updatebee' ),
				array(
					'preview' => $preview,
				)
			);
		}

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
	 * @return array<string, array<string, mixed>>|\WP_Error Plugin file => rule, or an error.
	 */
	private static function export_plugins() {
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

			$rule = self::exportable_delay( $validated, self::plugin_rule_from_state( $validated, $options, $delays ) );
			if ( is_wp_error( $rule ) ) {
				return $rule;
			}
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
	 * @return array<string, array<string, mixed>>|\WP_Error Stylesheet => rule, or an error.
	 */
	private static function export_themes() {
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

			$rule = self::exportable_delay( $validated, self::theme_rule_from_state( $validated, $options, $delays ) );
			if ( is_wp_error( $rule ) ) {
				return $rule;
			}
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

			$clean[ $context ] = $parsed;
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
		$clean = array();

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
		$clean = array();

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
			$proposed_schedule = self::overlay_schedule( $current_schedule, $schedules[ $context ] );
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

		$plugins          = isset( $document['plugins'] ) && is_array( $document['plugins'] ) ? $document['plugins'] : array();
		$preserved_blocks = array();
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

			$local     = self::plugin_rule_from_state( $file, $current, $plugin_delays );
			$effective = self::effective_plugin_rule( $file, $local, $rule, $plugins, $current, $plugin_delays, null, null );
			if ( self::plugin_block_is_unsupported( $file, $rule ) ) {
				self::push_setting(
					$settings,
					'unsupported-block:' . $file,
					sprintf(
						/* translators: %s: plugin file. */
						__( 'Plugin block for %s', 'updatebee' ),
						$file
					),
					__( 'Not stored', 'updatebee' ),
					__( 'Unsupported', 'updatebee' )
				);
			}
			if ( self::shared_block_was_preserved( $local, $rule, $effective ) ) {
				$preserved_blocks[ self::plugin_block_id( $file ) ] = true;
			}
			self::classify_asset( 'plugin', $file, $local, $effective, $additions, $conflicts );
		}

		self::append_shared_block_conflicts( $plugins, $current, $plugin_delays, $conflicts );
		self::append_unapprovable_block_notes( $settings, $plugins, $current, $plugin_delays, false );

		foreach ( array_keys( $preserved_blocks ) as $block_key ) {
			$block_id = (string) $block_key;
			if ( '' === $block_id ) {
				continue;
			}

			$staying = array();
			foreach ( self::installed_plugin_files() as $installed_file ) {
				if ( self::plugin_block_id( $installed_file ) === $block_id ) {
					$staying[] = $installed_file;
				}
			}
			$note = __( 'Blocked. This directory block stays until the policy covers every plugin in it.', 'updatebee' );
			if ( array() !== $staying ) {
				$note .= ' ' . implode( ', ', $staying );
			}

			self::push_setting(
				$settings,
				'shared-block:' . $block_id,
				sprintf(
					/* translators: %s: plugin directory slug. */
					__( 'Plugin block for %s', 'updatebee' ),
					$block_id
				),
				__( 'Blocked', 'updatebee' ),
				$note
			);
		}

		$themes                 = isset( $document['themes'] ) && is_array( $document['themes'] ) ? $document['themes'] : array();
		$preserved_theme_blocks = array();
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

			$local     = self::theme_rule_from_state( $stylesheet, $current, $theme_delays );
			$effective = self::effective_theme_rule( $stylesheet, $local, $rule, $themes, $current, $theme_delays, null, null );
			if ( self::shared_block_was_preserved( $local, $rule, $effective ) ) {
				$preserved_theme_blocks[ self::theme_block_id( $stylesheet ) ] = true;
			}
			self::classify_asset( 'theme', $stylesheet, $local, $effective, $additions, $conflicts );
		}

		self::append_shared_theme_conflicts( $themes, $current, $theme_delays, $conflicts );
		self::append_unapprovable_block_notes( $settings, $themes, $current, $theme_delays, true );

		foreach ( array_keys( $preserved_theme_blocks ) as $block_key ) {
			$block_id = (string) $block_key;
			if ( '' === $block_id ) {
				continue;
			}

			$staying = array();
			foreach ( self::installed_theme_stylesheets() as $installed_stylesheet ) {
				if ( self::theme_block_id( $installed_stylesheet ) === $block_id ) {
					$staying[] = $installed_stylesheet;
				}
			}
			$note = __( 'Blocked. This theme block stays until the policy covers every theme that shares it.', 'updatebee' );
			if ( array() !== $staying ) {
				$note .= ' ' . implode( ', ', $staying );
			}

			self::push_setting(
				$settings,
				'shared-theme-block:' . $block_id,
				sprintf(
					/* translators: %s: theme block key. */
					__( 'Theme block for %s', 'updatebee' ),
					$block_id
				),
				__( 'Blocked', 'updatebee' ),
				$note
			);
		}

		$translations = isset( $document['translations'] ) && is_array( $document['translations'] ) ? $document['translations'] : array();
		foreach ( $translations as $locale => $rule ) {
			if ( ! is_string( $locale ) || ! is_array( $rule ) ) {
				continue;
			}

			$local  = self::translation_rule_from_state( $locale, $current );
			$merged = self::merge_rule( $local, $rule );
			if ( $local === $merged ) {
				continue;
			}

			$row = array(
				'kind'     => 'translation',
				'id'       => $locale,
				'current'  => self::translation_rule_label( $local ),
				'proposed' => self::translation_rule_label( $merged ),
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
		$ready = self::require_conflict_choices( $preview, $choices );
		if ( is_wp_error( $ready ) ) {
			return $ready;
		}

		$changed = array();
		$applied = array();
		$kept    = array();
		$skipped = array();

		$options            = isset( $document['options'] ) && is_array( $document['options'] ) ? $document['options'] : array();
		$schedules          = isset( $document['schedules'] ) && is_array( $document['schedules'] ) ? $document['schedules'] : array();
		$option_snapshot    = get_site_option( Options::OPTIONS_KEY, false );
		$schedule_snapshots = self::schedule_snapshots( $schedules );
		$current            = self::current_options();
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
			if ( ! is_array( $row ) || ! isset( $row['label'], $row['id'] ) || ! is_string( $row['label'] ) || ! is_string( $row['id'] ) ) {
				continue;
			}

			if ( str_starts_with( $row['id'], 'shared-block:' ) || str_starts_with( $row['id'], 'shared-theme-block:' ) || str_starts_with( $row['id'], 'unsupported-block:' ) || str_starts_with( $row['id'], 'unapprovable-block:' ) || str_starts_with( $row['id'], 'unapprovable-theme-block:' ) ) {
				continue;
			}

			$changed[] = $row['label'];
		}

		foreach ( $schedules as $context => $schedule ) {
			if ( ! is_string( $context ) || ! is_array( $schedule ) ) {
				continue;
			}

			$current_schedule  = self::schedule_signature( Updates_Cron::get_cron_options( $context ) );
			$proposed_schedule = self::overlay_schedule( $current_schedule, $schedule );
			if ( $proposed_schedule === $current_schedule && Updates_Cron::saved_event_is_queued( $context ) ) {
				continue;
			}

			$saved = Updates_Cron::save_cron_options( $context, $proposed_schedule );
			if ( is_wp_error( $saved ) ) {
				return self::restore_policy_snapshot( $option_snapshot, $schedule_snapshots, $saved );
			}
		}

		$conflict_index         = self::conflict_index( $preview );
		$plugin_rules           = isset( $document['plugins'] ) && is_array( $document['plugins'] ) ? $document['plugins'] : array();
		$plugin_delays          = Table_Plugins::get_all_delay_settings();
		$fresh                  = self::current_options();
		$lists                  = self::list_state( $fresh );
		$undo                   = array();
		$resolved_plugin_blocks = self::resolved_blocked_plugin_ids( $plugin_rules, $fresh, $plugin_delays, $choices, $conflict_index );

		foreach ( $plugin_rules as $file => $rule ) {
			if ( ! is_string( $file ) || ! is_array( $rule ) ) {
				continue;
			}

			if ( ! in_array( $file, self::installed_plugin_files(), true ) ) {
				$skipped[] = $file;
				continue;
			}

			$local     = self::plugin_rule_from_state( $file, $fresh, $plugin_delays );
			$effective = self::effective_plugin_rule( $file, $local, $rule, $plugin_rules, $fresh, $plugin_delays, $choices, $conflict_index, $resolved_plugin_blocks );
			if ( $local === $effective ) {
				if ( self::plugin_block_is_unsupported( $file, $rule ) ) {
					if ( ! in_array( $file, $skipped, true ) ) {
						$skipped[] = $file;
					}
				} elseif ( self::merge_rule( $local, $rule ) !== $local ) {
					$kept[] = $file;
				}
				continue;
			}

			$choice = $choices['plugins'][ $file ] ?? 'keep';
			if ( isset( $conflict_index[ 'plugin:' . $file ] ) && 'accept' !== $choice ) {
				$kept[] = $file;
				continue;
			}

			$written = self::write_plugin_rule( $file, $effective, $lists, $plugin_delays );
			if ( is_wp_error( $written ) ) {
				return self::finish_failed_write( $undo, $written );
			}

			self::remember_table_write( $undo, 'plugin', $file, $plugin_delays, $effective );
			$applied[] = $file;
		}

		$previous_blocks          = $lists['blocked_plugins'];
		$lists['blocked_plugins'] = $resolved_plugin_blocks;
		foreach ( self::plugins_by_block_id() as $block_key => $members ) {
			$block_id = (string) $block_key;
			$was      = in_array( $block_id, $previous_blocks, true );
			$now      = in_array( $block_id, $lists['blocked_plugins'], true );
			if ( $was === $now ) {
				$stayed_blocked = $was && self::policy_mentions_block( $block_id, $plugin_rules, false );
				$refused_block  = ! $now && self::policy_mentions_block( $block_id, $plugin_rules, true );
				if ( $stayed_blocked || $refused_block ) {
					foreach ( $members as $member ) {
						if ( $refused_block && isset( $plugin_rules[ $member ] ) ) {
							continue;
						}
						if ( ! in_array( $member, $kept, true ) ) {
							$kept[] = $member;
						}
					}
				}
				continue;
			}

			foreach ( $members as $member ) {
				if ( ! in_array( $member, $applied, true ) ) {
					$applied[] = $member;
				}
			}
		}

		$theme_rules           = isset( $document['themes'] ) && is_array( $document['themes'] ) ? $document['themes'] : array();
		$theme_delays          = Table_Themes::get_all_delay_settings();
		$resolved_theme_blocks = self::resolved_blocked_theme_ids( $theme_rules, $fresh, $theme_delays, $choices, $conflict_index );
		foreach ( $theme_rules as $stylesheet => $rule ) {
			if ( ! is_string( $stylesheet ) || ! is_array( $rule ) ) {
				continue;
			}

			if ( ! in_array( $stylesheet, self::installed_theme_stylesheets(), true ) ) {
				$skipped[] = $stylesheet;
				continue;
			}

			$local     = self::theme_rule_from_state( $stylesheet, $fresh, $theme_delays );
			$effective = self::effective_theme_rule( $stylesheet, $local, $rule, $theme_rules, $fresh, $theme_delays, $choices, $conflict_index, $resolved_theme_blocks );
			if ( $local === $effective ) {
				if ( self::merge_rule( $local, $rule ) !== $local && ! in_array( $stylesheet, $kept, true ) ) {
					$kept[] = $stylesheet;
				}
				continue;
			}

			$choice = $choices['themes'][ $stylesheet ] ?? 'keep';
			if ( isset( $conflict_index[ 'theme:' . $stylesheet ] ) && 'accept' !== $choice ) {
				$kept[] = $stylesheet;
				continue;
			}

			$written = self::write_theme_rule( $stylesheet, $effective, $lists, $theme_delays );
			if ( is_wp_error( $written ) ) {
				return self::finish_failed_write( $undo, $written );
			}

			self::remember_table_write( $undo, 'theme', $stylesheet, $theme_delays, $effective );
			$applied[] = $stylesheet;
		}

		$previous_theme_blocks   = $lists['blocked_themes'];
		$lists['blocked_themes'] = $resolved_theme_blocks;
		foreach ( self::themes_by_block_id() as $block_key => $members ) {
			$block_id = (string) $block_key;
			$was      = in_array( $block_id, $previous_theme_blocks, true );
			$now      = in_array( $block_id, $lists['blocked_themes'], true );
			if ( $was === $now ) {
				$stayed_blocked = $was && self::policy_mentions_theme_block( $block_id, $theme_rules, false );
				$refused_block  = ! $now && self::policy_mentions_theme_block( $block_id, $theme_rules, true );
				if ( $stayed_blocked || $refused_block ) {
					foreach ( $members as $member ) {
						if ( $refused_block && isset( $theme_rules[ $member ] ) ) {
							continue;
						}
						if ( ! in_array( $member, $kept, true ) ) {
							$kept[] = $member;
						}
					}
				}
				continue;
			}

			foreach ( $members as $member ) {
				if ( ! in_array( $member, $applied, true ) ) {
					$applied[] = $member;
				}
			}
		}

		$translation_rules = isset( $document['translations'] ) && is_array( $document['translations'] ) ? $document['translations'] : array();
		foreach ( $translation_rules as $locale => $rule ) {
			if ( ! is_string( $locale ) || ! is_array( $rule ) ) {
				continue;
			}

			$local  = self::translation_rule_from_state( $locale, $fresh );
			$merged = self::merge_rule( $local, $rule );
			if ( $local === $merged ) {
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
				! empty( $merged['auto_update'] )
			);
			$lists['blocked_translations']     = self::list_with_member(
				$lists['blocked_translations'],
				$locale,
				! empty( $merged['blocked'] )
			);
			$applied[]                         = $locale;
		}

		$stored = self::store_lists( $lists, $fresh );
		if ( is_wp_error( $stored ) ) {
			return self::finish_failed_write( $undo, $stored );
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
	 * @param string                              $file   Plugin file.
	 * @param array<string, mixed>                $rule   Merged policy rule.
	 * @param array<string, array<int, string>>   $lists  Working lists.
	 * @param array<string, array<string, mixed>> $delays Delay rows captured before this apply.
	 * @return true|\WP_Error True on success.
	 */
	private static function write_plugin_rule( string $file, array $rule, array &$lists, array $delays ) {
		$lists['auto_update_plugins']         = self::list_with_member( $lists['auto_update_plugins'], $file, ! empty( $rule['auto_update'] ) );
		$lists['auto_update_plugins_patches'] = self::list_with_member( $lists['auto_update_plugins_patches'], $file, ! empty( $rule['patches_only'] ) );

		$delay       = self::rule_delay( $rule );
		$local_delay = self::snapshot_delay( $delays, $file );
		$delay_saved = false;
		if ( $local_delay !== $delay ) {
			$saved = Table_Plugins::save_delay_settings( $file, $delay );
			if ( is_wp_error( $saved ) ) {
				return self::save_failed();
			}
			$delay_saved = true;
		}

		$allow       = self::rule_allow( $rule );
		$local_allow = self::snapshot_allow( $delays, $file );
		if ( $local_allow !== $allow ) {
			$saved = Table_Plugins::save_untested_setting( $file, $allow );
			if ( is_wp_error( $saved ) ) {
				if ( $delay_saved ) {
					$restored = Table_Plugins::restore_delay_settings( $file, $local_delay );
					if ( is_wp_error( $restored ) ) {
						return self::save_failed();
					}
				}
				return self::save_failed();
			}
		}

		return true;
	}

	/**
	 * Write one theme rule into the working lists and the delay table.
	 *
	 * @param string                              $stylesheet Theme stylesheet.
	 * @param array<string, mixed>                $rule       Merged policy rule.
	 * @param array<string, array<int, string>>   $lists      Working lists.
	 * @param array<string, array<string, mixed>> $delays     Delay rows captured before this apply.
	 * @return true|\WP_Error True on success.
	 */
	private static function write_theme_rule( string $stylesheet, array $rule, array &$lists, array $delays ) {
		$lists['auto_update_themes']         = self::list_with_member( $lists['auto_update_themes'], $stylesheet, ! empty( $rule['auto_update'] ) );
		$lists['auto_update_themes_patches'] = self::list_with_member( $lists['auto_update_themes_patches'], $stylesheet, ! empty( $rule['patches_only'] ) );

		$delay       = self::rule_delay( $rule );
		$local_delay = self::snapshot_delay( $delays, $stylesheet );
		$delay_saved = false;
		if ( $local_delay !== $delay ) {
			$saved = Table_Themes::save_delay_settings( $stylesheet, $delay );
			if ( is_wp_error( $saved ) ) {
				return self::save_failed();
			}
			$delay_saved = true;
		}

		$allow       = self::rule_allow( $rule );
		$local_allow = self::snapshot_allow( $delays, $stylesheet );
		if ( $local_allow !== $allow ) {
			$saved = Table_Themes::save_untested_setting( $stylesheet, $allow );
			if ( is_wp_error( $saved ) ) {
				if ( $delay_saved ) {
					$restored = Table_Themes::restore_delay_settings( $stylesheet, $local_delay );
					if ( is_wp_error( $restored ) ) {
						return self::save_failed();
					}
				}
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
		$written = array();
		foreach ( $lists as $key => $list ) {
			$existing = isset( $current[ $key ] ) && is_array( $current[ $key ] ) ? array_values( self::string_list( $current[ $key ] ) ) : array();
			if ( $existing === $list ) {
				continue;
			}

			$saved = Options::update_options( $key, $list );
			if ( null === $saved ) {
				foreach ( $written as $previous_key => $previous_list ) {
					Options::update_options( $previous_key, $previous_list );
				}
				return self::save_failed();
			}

			$written[ $key ] = $existing;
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
		}

		$current_keys  = self::mode_disclosed_keys( $current, $prefix );
		$proposed_keys = self::mode_disclosed_keys( $proposed, $prefix );
		foreach ( $flags as $key => $flag_label ) {
			if ( isset( $current_keys[ $key ], $proposed_keys[ $key ] ) ) {
				continue;
			}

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
		}

		if ( ! empty( $rule['patches_only'] ) ) {
			$parts[] = __( 'Patches only', 'updatebee' );
		}

		if ( ! empty( $rule['auto_update'] ) ) {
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
	 * @param array<string, mixed> $rule Rule.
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

		if ( 'on' === self::on_off_value( $options, $singular . '_auto_updates' ) && 'on' === self::on_off_value( $options, $singular . '_auto_updates_custom' ) ) {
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
	 * Option keys already described by the current mode label.
	 *
	 * Patches-only is never a mode. Off discloses no flag.
	 *
	 * @param array<string, mixed> $options Options.
	 * @param string               $prefix  plugins, themes, or translations.
	 * @return array<string, true> Disclosed option keys.
	 */
	private static function mode_disclosed_keys( array $options, string $prefix ): array {
		$singular = 'plugins' === $prefix ? 'plugin' : ( 'themes' === $prefix ? 'theme' : 'translation' );
		if ( 'on' === self::on_off_value( $options, $singular . '_updates_disabled' ) ) {
			return array( $singular . '_updates_disabled' => true );
		}

		if ( 'on' === self::on_off_value( $options, $singular . '_manual_updates_only' ) ) {
			return array( $singular . '_manual_updates_only' => true );
		}

		if ( 'on' === self::on_off_value( $options, $singular . '_auto_updates' ) && 'on' === self::on_off_value( $options, $singular . '_auto_updates_custom' ) ) {
			return array(
				$singular . '_auto_updates'        => true,
				$singular . '_auto_updates_custom' => true,
			);
		}

		if ( 'on' === self::on_off_value( $options, $singular . '_auto_updates' ) ) {
			return array( $singular . '_auto_updates' => true );
		}

		return array();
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
				return self::daily_schedule_label( $schedule, $time );
			case 'hourly':
				/* translators: %s: time. */
				$hourly = __( 'Hourly at %s', 'updatebee' );
				return self::subdaily_schedule_label( $hourly, $schedule, $time );
			case 'two-hours':
				/* translators: %s: time. */
				$two_hours = __( 'Every two hours at %s', 'updatebee' );
				return self::subdaily_schedule_label( $two_hours, $schedule, $time );
			case 'three-hours':
				/* translators: %s: time. */
				$three_hours = __( 'Every three hours at %s', 'updatebee' );
				return self::subdaily_schedule_label( $three_hours, $schedule, $time );
			case 'six-hours':
				/* translators: %s: time. */
				$six_hours = __( 'Every six hours at %s', 'updatebee' );
				return self::subdaily_schedule_label( $six_hours, $schedule, $time );
			case 'twelve-hours':
				/* translators: %s: time. */
				$twelve_hours = __( 'Every twelve hours at %s', 'updatebee' );
				return self::subdaily_schedule_label( $twelve_hours, $schedule, $time );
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
	 * Whether a plugin block cannot be stored because its key is empty.
	 *
	 * @param string               $file Plugin file.
	 * @param array<string, mixed> $rule Policy rule.
	 * @return bool True when the rule asks to block a file with no block key.
	 */
	private static function plugin_block_is_unsupported( string $file, array $rule ): bool {
		return '' === self::plugin_block_id( $file ) && array_key_exists( 'blocked', $rule ) && true === $rule['blocked'];
	}

	/**
	 * Reject an exported delay import would not accept.
	 *
	 * @param string               $id   Asset id.
	 * @param array<string, mixed> $rule Asset rule.
	 * @return array<string, mixed>|\WP_Error Rule, or an error naming the asset and the limit.
	 */
	private static function exportable_delay( string $id, array $rule ) {
		if ( isset( $rule['delay_days'] ) && is_int( $rule['delay_days'] ) && ( $rule['delay_days'] < 0 || $rule['delay_days'] > Settings_Transfer::MAX_DAYS ) ) {
			return new \WP_Error(
				'updatebee_policy_export_failed',
				sprintf(
					/* translators: 1: asset id, 2: maximum delay in days. */
					__( 'The delay for %1$s is outside the supported limit of %2$d days.', 'updatebee' ),
					$id,
					Settings_Transfer::MAX_DAYS
				)
			);
		}

		return $rule;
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
	 * JSON for a policy download, rejected when import would refuse it.
	 *
	 * @param array<string, mixed> $document Policy document.
	 * @return string|\WP_Error Encoded document, or an error.
	 */
	private static function encode_document( array $document ) {
		$encoded = wp_json_encode( $document, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE );
		if ( ! is_string( $encoded ) ) {
			return new \WP_Error( 'updatebee_policy_export_failed', __( 'Policy could not be exported.', 'updatebee' ) );
		}

		foreach ( array( 'plugins', 'themes', 'translations' ) as $section ) {
			$count = isset( $document[ $section ] ) && is_array( $document[ $section ] ) ? count( $document[ $section ] ) : 0;
			if ( $count > Settings_Transfer::MAX_LIST || strlen( $encoded ) > Settings_Transfer::MAX_BYTES ) {
				return new \WP_Error(
					'updatebee_policy_too_large',
					__( 'This policy cannot be transferred because it exceeds the import limit.', 'updatebee' )
				);
			}
		}

		return $encoded;
	}

	/**
	 * Copy supplied schedule fields onto the destination schedule.
	 *
	 * @param array<string, mixed> $current  Destination schedule.
	 * @param array<string, mixed> $supplied Fields present in the policy.
	 * @return array<string, mixed> Complete schedule.
	 */
	private static function overlay_schedule( array $current, array $supplied ): array {
		$previous         = isset( $current['schedule'] ) ? (string) $current['schedule'] : '';
		$next             = array_key_exists( 'schedule', $supplied ) ? (string) $supplied['schedule'] : $previous;
		$supplied_days    = array_key_exists( 'days_list', $supplied );
		$previous_days    = isset( $current['days_list'] ) && is_array( $current['days_list'] ) ? $current['days_list'] : array();
		$previous_day_num = array_key_exists( 'day_num', $current ) ? $current['day_num'] : '1';

		foreach ( $supplied as $field => $value ) {
			if ( is_string( $field ) ) {
				$current[ $field ] = $value;
			}
		}

		if ( 'monthly' !== $next ) {
			$current['day_num'] = $previous_day_num;
		}

		if ( ! $supplied_days && 'daily' === $next && ! self::schedule_uses_weekdays( $previous ) ) {
			$current['days_list'] = array();
		} elseif ( ! $supplied_days && self::weekday_polarity_changes( $previous, $next ) ) {
			$current['days_list'] = self::translate_days_list( $previous, $next, $previous_days );
		}

		return self::schedule_signature( $current );
	}

	/**
	 * Copy supplied rule fields onto a destination rule.
	 *
	 * Omitted fields stay as they are. An explicit null or false replaces the destination value.
	 *
	 * @param array<string, mixed> $local    Destination rule.
	 * @param array<string, mixed> $supplied Fields present in the policy.
	 * @return array<string, mixed> Merged rule.
	 */
	private static function merge_rule( array $local, array $supplied ): array {
		foreach ( $supplied as $field => $value ) {
			if ( is_string( $field ) ) {
				$local[ $field ] = $value;
			}
		}

		return $local;
	}

	/**
	 * Plugin rule after a shared directory block is taken into account.
	 *
	 * @param string                                    $file      Plugin file.
	 * @param array<string, mixed>                      $local     Destination rule.
	 * @param array<string, mixed>                      $supplied  Fields present in the policy.
	 * @param array<string, mixed>                      $rules     Policy plugin rules.
	 * @param array<string, mixed>                      $options   Current options.
	 * @param array<string, array<string, mixed>>       $delays    Delay rows.
	 * @param array<string, array<string, string>>|null $choices       Keep or accept choices, or null during preview.
	 * @param array<string, true>|null                  $conflicts      Preview conflicts, or null during preview.
	 * @param array<int, string>|null                   $resolved_blocks Block ids resolved once for this apply.
	 * @return array<string, mixed> Rule to compare or save.
	 */
	private static function effective_plugin_rule( string $file, array $local, array $supplied, array $rules, array $options, array $delays, ?array $choices, ?array $conflicts, ?array $resolved_blocks = null ): array {
		$merged   = self::merge_rule( $local, $supplied );
		$block_id = self::plugin_block_id( $file );
		if ( '' === $block_id ) {
			$merged['blocked'] = false;
			return $merged;
		}

		if ( self::plugin_block_is_unapprovable( $block_id, $rules, $options, $delays ) ) {
			$merged['blocked'] = ! empty( $local['blocked'] );
			return $merged;
		}

		if ( empty( $merged['blocked'] ) && ! empty( $local['blocked'] ) && ! self::shared_block_can_clear( $block_id, $rules, $options, $delays, $choices, $conflicts ) ) {
			$merged['blocked'] = true;
		}

		if ( is_array( $choices ) ) {
			$resolved          = is_array( $resolved_blocks ) ? $resolved_blocks : self::resolved_blocked_plugin_ids( $rules, $options, $delays, $choices, $conflicts );
			$merged['blocked'] = in_array( $block_id, $resolved, true );
		}

		return $merged;
	}

	/**
	 * Whether an unblock request left the shared directory block in place.
	 *
	 * @param array<string, mixed> $local     Destination rule.
	 * @param array<string, mixed> $supplied  Fields present in the policy.
	 * @param array<string, mixed> $effective Rule after the shared-block check.
	 * @return bool True when the policy asked to unblock and the block stayed.
	 */
	private static function shared_block_was_preserved( array $local, array $supplied, array $effective ): bool {
		return ! empty( $local['blocked'] )
			&& array_key_exists( 'blocked', $supplied )
			&& false === $supplied['blocked']
			&& ! empty( $effective['blocked'] );
	}

	/**
	 * Whether every installed plugin that shares a block key is unblocked by this policy.
	 *
	 * @param string                                    $block_id  Directory block key.
	 * @param array<string, mixed>                      $rules     Policy plugin rules.
	 * @param array<string, mixed>                      $options   Current options.
	 * @param array<string, array<string, mixed>>       $delays    Delay rows.
	 * @param array<string, array<string, string>>|null $choices   Keep or accept choices.
	 * @param array<string, true>|null                  $conflicts Preview conflicts.
	 * @return bool True when the shared key can be removed.
	 */
	private static function shared_block_can_clear( string $block_id, array $rules, array $options, array $delays, ?array $choices, ?array $conflicts ): bool {
		$members = array();
		if ( function_exists( 'get_plugins' ) ) {
			$plugins = get_plugins();
			if ( is_array( $plugins ) ) {
				foreach ( $plugins as $file => $data ) {
					unset( $data );
					if ( is_string( $file ) && self::plugin_block_id( $file ) === $block_id ) {
						$members[] = $file;
					}
				}
			}
		}

		if ( count( $members ) <= 1 ) {
			return true;
		}

		foreach ( $members as $file ) {
			if ( ! isset( $rules[ $file ] ) || ! is_array( $rules[ $file ] ) ) {
				return false;
			}

			$local  = self::plugin_rule_from_state( $file, $options, $delays );
			$merged = self::merge_rule( $local, $rules[ $file ] );
			if ( ! empty( $merged['blocked'] ) ) {
				return false;
			}

			if ( is_array( $conflicts ) && isset( $conflicts[ 'plugin:' . $file ] ) ) {
				$choice = is_array( $choices ) ? ( $choices['plugins'][ $file ] ?? '' ) : '';
				if ( 'accept' !== $choice ) {
					return false;
				}
			}
		}

		return true;
	}

	/**
	 * Require an explicit keep or accept choice for every preview conflict.
	 *
	 * @param array<string, mixed>                 $preview Preview payload.
	 * @param array<string, array<string, string>> $choices Posted choices.
	 * @return true|\WP_Error True when every conflict has a choice.
	 */
	private static function require_conflict_choices( array $preview, array $choices ) {
		$rows = isset( $preview['conflicts'] ) && is_array( $preview['conflicts'] ) ? $preview['conflicts'] : array();
		foreach ( $rows as $row ) {
			if ( ! is_array( $row ) || ! isset( $row['kind'], $row['id'] ) || ! is_string( $row['kind'] ) || ! is_string( $row['id'] ) ) {
				continue;
			}

			$group  = $row['kind'] . 's';
			$choice = isset( $choices[ $group ][ $row['id'] ] ) ? $choices[ $group ][ $row['id'] ] : '';
			if ( 'keep' !== $choice && 'accept' !== $choice ) {
				return self::preview_required();
			}
		}

		return true;
	}

	/**
	 * Remember a table row so a later failure can restore it.
	 *
	 * @param array<int, array<string, mixed>>    $undo     Restore stack.
	 * @param string                              $kind     plugin or theme.
	 * @param string                              $id       Asset id.
	 * @param array<string, array<string, mixed>> $delays   Delay rows from before this apply.
	 * @param array<string, mixed>                $rule     Rule that was written.
	 */
	private static function remember_table_write( array &$undo, string $kind, string $id, array $delays, array $rule ): void {
		$delay = self::rule_delay( $rule );
		$allow = self::rule_allow( $rule );
		if ( self::snapshot_delay( $delays, $id ) === $delay && self::snapshot_allow( $delays, $id ) === $allow ) {
			return;
		}

		$undo[] = array(
			'kind'  => $kind,
			'id'    => $id,
			'delay' => self::snapshot_delay( $delays, $id ),
			'allow' => self::snapshot_allow( $delays, $id ),
		);
	}

	/**
	 * Restore table rows written earlier in this apply, then return the original error.
	 *
	 * @param array<int, array<string, mixed>> $undo  Restore stack.
	 * @param \WP_Error                        $error Error that stopped the apply.
	 * @return \WP_Error The original error, or a save error when rollback fails.
	 */
	private static function finish_failed_write( array $undo, \WP_Error $error ) {
		$rolled = self::rollback_table_writes( $undo );
		if ( is_wp_error( $rolled ) ) {
			return $rolled;
		}

		return $error;
	}

	/**
	 * Restore delay and untested values written during this apply.
	 *
	 * @param array<int, array<string, mixed>> $undo Restore stack.
	 * @return true|\WP_Error True when every row is restored.
	 */
	private static function rollback_table_writes( array $undo ) {
		$failed = false;
		foreach ( array_reverse( $undo ) as $row ) {
			if ( ! is_array( $row ) || ! isset( $row['kind'], $row['id'] ) || ! is_string( $row['kind'] ) || ! is_string( $row['id'] ) ) {
				return self::save_failed();
			}

			$delay = array_key_exists( 'delay', $row ) && is_int( $row['delay'] ) ? $row['delay'] : null;
			$allow = true === ( $row['allow'] ?? null ) ? true : null;
			if ( 'theme' === $row['kind'] ) {
				$saved_delay = Table_Themes::restore_delay_settings( $row['id'], $delay );
				$saved_allow = Table_Themes::save_untested_setting( $row['id'], $allow );
			} else {
				$saved_delay = Table_Plugins::restore_delay_settings( $row['id'], $delay );
				$saved_allow = Table_Plugins::save_untested_setting( $row['id'], $allow );
			}

			if ( is_wp_error( $saved_delay ) || is_wp_error( $saved_allow ) ) {
				$failed = true;
			}
		}

		if ( $failed ) {
			return self::save_failed();
		}

		return true;
	}

	/**
	 * Delay value stored on a rule.
	 *
	 * @param array<string, mixed> $rule Rule.
	 * @return int|null Delay days, or null to inherit.
	 */
	private static function rule_delay( array $rule ): ?int {
		return array_key_exists( 'delay_days', $rule ) && is_int( $rule['delay_days'] ) ? $rule['delay_days'] : null;
	}

	/**
	 * Untested-update value stored on a rule.
	 *
	 * @param array<string, mixed> $rule Rule.
	 * @return true|null True to allow, or null to inherit.
	 */
	private static function rule_allow( array $rule ): ?bool {
		return true === ( $rule['allow_untested'] ?? null ) ? true : null;
	}

	/**
	 * Delay from a snapshot row.
	 *
	 * @param array<string, array<string, mixed>> $delays Delay rows.
	 * @param string                              $id     Asset id.
	 * @return int|null Delay days.
	 */
	private static function snapshot_delay( array $delays, string $id ): ?int {
		return isset( $delays[ $id ]['delay_days'] ) && is_int( $delays[ $id ]['delay_days'] ) ? $delays[ $id ]['delay_days'] : null;
	}

	/**
	 * Untested-update flag from a snapshot row.
	 *
	 * @param array<string, array<string, mixed>> $delays Delay rows.
	 * @param string                              $id     Asset id.
	 * @return true|null True when the row allows untested updates.
	 */
	private static function snapshot_allow( array $delays, string $id ): ?bool {
		return ! empty( $delays[ $id ]['allow_untested'] ) ? true : null;
	}

	/**
	 * Daily label, including the weekdays the schedule skips.
	 *
	 * @param array<string, mixed> $schedule Schedule fields.
	 * @param string               $time     Clock label.
	 * @return string Description.
	 */
	private static function daily_schedule_label( array $schedule, string $time ): string {
		$excluded = self::weekday_list_label( self::schedule_day_numbers( $schedule ) );
		if ( '' === $excluded ) {
			return sprintf(
				/* translators: %s: time. */
				__( 'Daily at %s', 'updatebee' ),
				$time
			);
		}

		return sprintf(
			/* translators: 1: time, 2: weekdays that are skipped. */
			__( 'Daily at %1$s, except %2$s', 'updatebee' ),
			$time,
			$excluded
		);
	}

	/**
	 * Sub-daily label, including the weekdays the schedule runs.
	 *
	 * @param string               $pattern  Translated pattern with one time placeholder.
	 * @param array<string, mixed> $schedule Schedule fields.
	 * @param string               $time     Clock label.
	 * @return string Description.
	 */
	private static function subdaily_schedule_label( string $pattern, array $schedule, string $time ): string {
		$base     = sprintf( $pattern, $time );
		$included = self::weekday_list_label( self::schedule_day_numbers( $schedule ) );
		if ( '' === $included ) {
			return sprintf(
				/* translators: %s: schedule description. */
				__( '%s on no weekdays', 'updatebee' ),
				$base
			);
		}

		return sprintf(
			/* translators: 1: schedule description, 2: weekdays the schedule runs. */
			__( '%1$s on %2$s', 'updatebee' ),
			$base,
			$included
		);
	}

	/**
	 * Weekday numbers stored on a schedule.
	 *
	 * @param array<string, mixed> $schedule Schedule fields.
	 * @return array<int, int> Days numbered 1 (Sunday) through 7 (Saturday).
	 */
	private static function schedule_day_numbers( array $schedule ): array {
		$days = array();
		if ( isset( $schedule['days_list'] ) && is_array( $schedule['days_list'] ) ) {
			foreach ( $schedule['days_list'] as $day ) {
				if ( is_int( $day ) && $day >= 1 && $day <= 7 ) {
					$days[] = $day;
				}
			}
		}

		$days = array_values( array_unique( $days ) );
		sort( $days );

		return $days;
	}

	/**
	 * Comma-separated weekday names for a day-number list.
	 *
	 * @param array<int, int> $days Day numbers.
	 * @return string Weekday list, or an empty string.
	 */
	private static function weekday_list_label( array $days ): string {
		$slugs  = array(
			1 => 'sunday',
			2 => 'monday',
			3 => 'tuesday',
			4 => 'wednesday',
			5 => 'thursday',
			6 => 'friday',
			7 => 'saturday',
		);
		$labels = array();
		foreach ( $days as $day ) {
			if ( isset( $slugs[ $day ] ) ) {
				$labels[] = self::weekday_label( $slugs[ $day ] );
			}
		}

		return implode( ', ', $labels );
	}

	/**
	 * Preview payload plus the revision of the rows the user can approve.
	 *
	 * @param array<string, mixed> $document Sanitized document.
	 * @return array<string, mixed> Preview payload.
	 */
	private static function preview_with_revision( array $document ): array {
		$preview             = self::build_preview( $document );
		$preview['revision'] = self::preview_revision( $preview );

		return $preview;
	}

	/**
	 * Hash the preview rows that an apply is allowed to act on.
	 *
	 * @param array<string, mixed> $preview Preview payload.
	 * @return string Revision.
	 */
	private static function preview_revision( array $preview ): string {
		$basis = array(
			'settings'  => isset( $preview['settings'] ) && is_array( $preview['settings'] ) ? $preview['settings'] : array(),
			'additions' => isset( $preview['additions'] ) && is_array( $preview['additions'] ) ? $preview['additions'] : array(),
			'conflicts' => isset( $preview['conflicts'] ) && is_array( $preview['conflicts'] ) ? $preview['conflicts'] : array(),
			'unmatched' => isset( $preview['unmatched'] ) && is_array( $preview['unmatched'] ) ? $preview['unmatched'] : array(),
		);
		// phpcs:ignore WordPress.WP.AlternativeFunctions.json_encode_json_encode -- The hash only needs a stable encoding, including in tests that load before WordPress.
		$encoded = json_encode( $basis );

		return hash( 'sha256', is_string( $encoded ) ? $encoded : '' );
	}

	/**
	 * Installed plugins grouped by directory block key.
	 *
	 * @return array<string, array<int, string>> Block id => plugin files.
	 */
	private static function plugins_by_block_id(): array {
		$groups = array();
		foreach ( self::installed_plugin_files() as $file ) {
			$block_id = self::plugin_block_id( $file );
			if ( '' === $block_id ) {
				continue;
			}

			$groups[ $block_id ][] = $file;
		}

		return $groups;
	}

	/**
	 * Whether a policy sets or clears the blocked flag for a directory.
	 *
	 * @param string               $block_id Directory block key.
	 * @param array<string, mixed> $rules    Policy plugin rules.
	 * @param bool                 $blocked  True for a block request, false for an unblock request.
	 * @return bool True when a rule in that directory asks for that flag.
	 */
	private static function policy_mentions_block( string $block_id, array $rules, bool $blocked ): bool {
		$installed = array_fill_keys( self::installed_plugin_files(), true );
		foreach ( $rules as $file => $rule ) {
			if ( ! is_string( $file ) || ! isset( $installed[ $file ] ) || ! is_array( $rule ) || self::plugin_block_id( $file ) !== $block_id ) {
				continue;
			}

			if ( ! array_key_exists( 'blocked', $rule ) ) {
				continue;
			}

			if ( true !== $rule['blocked'] && false !== $rule['blocked'] ) {
				continue;
			}

			if ( $rule['blocked'] === $blocked ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Directory block keys after every sibling choice is applied once.
	 *
	 * @param array<string, mixed>                      $rules     Policy plugin rules.
	 * @param array<string, mixed>                      $options   Current options.
	 * @param array<string, array<string, mixed>>       $delays    Delay rows.
	 * @param array<string, array<string, string>>|null $choices   Keep or accept choices.
	 * @param array<string, true>|null                  $conflicts Preview conflicts.
	 * @return array<int, string> Block keys that should stay stored.
	 */
	private static function resolved_blocked_plugin_ids( array $rules, array $options, array $delays, ?array $choices, ?array $conflicts ): array {
		$current = array();
		foreach ( self::string_list( $options['blocked_plugins'] ?? array() ) as $block_id ) {
			$current[ $block_id ] = true;
		}

		foreach ( self::plugins_by_block_id() as $block_key => $members ) {
			unset( $members );
			$block_id = (string) $block_key;
			if ( self::policy_mentions_block( $block_id, $rules, true ) ) {
				if ( self::directory_block_accepted( $block_id, $rules, $options, $delays, $choices, $conflicts ) ) {
					$current[ $block_id ] = true;
				}
				continue;
			}

			if ( self::policy_mentions_block( $block_id, $rules, false ) && self::directory_clear_accepted( $block_id, $rules, $options, $delays, $choices, $conflicts ) ) {
				unset( $current[ $block_id ] );
			}
		}

		return self::string_block_ids( array_keys( $current ) );
	}

	/**
	 * Whether every plugin in a directory accepts turning the shared block on.
	 *
	 * @param string                                    $block_id  Directory block key.
	 * @param array<string, mixed>                      $rules     Policy plugin rules.
	 * @param array<string, mixed>                      $options   Current options.
	 * @param array<string, array<string, mixed>>       $delays    Delay rows.
	 * @param array<string, array<string, string>>|null $choices   Keep or accept choices.
	 * @param array<string, true>|null                  $conflicts Preview conflicts.
	 * @return bool True when the directory key may be stored.
	 */
	private static function directory_block_accepted( string $block_id, array $rules, array $options, array $delays, ?array $choices, ?array $conflicts ): bool {
		if ( self::plugin_block_is_unapprovable( $block_id, $rules, $options, $delays ) ) {
			return false;
		}

		$members = self::plugins_by_block_id()[ $block_id ] ?? array();
		if ( array() === $members ) {
			return false;
		}

		$requested = false;
		foreach ( $members as $file ) {
			$local       = self::plugin_rule_from_state( $file, $options, $delays );
			$in_policy   = isset( $rules[ $file ] ) && is_array( $rules[ $file ] );
			$choice      = is_array( $choices ) ? (string) ( $choices['plugins'][ $file ] ?? '' ) : '';
			$is_conflict = is_array( $conflicts ) && isset( $conflicts[ 'plugin:' . $file ] );
			$accepted    = ! $is_conflict || 'accept' === $choice;

			if ( $in_policy && ! empty( $rules[ $file ]['blocked'] ) ) {
				$requested = true;
				if ( ! $accepted ) {
					return false;
				}
				continue;
			}

			if ( ! $in_policy ) {
				if ( 'accept' !== $choice ) {
					return false;
				}
				continue;
			}

			if ( array_key_exists( 'blocked', $rules[ $file ] ) && false === $rules[ $file ]['blocked'] && $accepted ) {
				return false;
			}

			if ( ! self::rule_has_blocked_value( $rules[ $file ] ) || empty( $local['blocked'] ) ) {
				return false;
			}
		}

		return $requested;
	}

	/**
	 * Whether an accepted policy unblocks every plugin that shares a directory key.
	 *
	 * @param string                                    $block_id  Directory block key.
	 * @param array<string, mixed>                      $rules     Policy plugin rules.
	 * @param array<string, mixed>                      $options   Current options.
	 * @param array<string, array<string, mixed>>       $delays    Delay rows.
	 * @param array<string, array<string, string>>|null $choices   Keep or accept choices.
	 * @param array<string, true>|null                  $conflicts Preview conflicts.
	 * @return bool True when the directory key may be removed.
	 */
	private static function directory_clear_accepted( string $block_id, array $rules, array $options, array $delays, ?array $choices, ?array $conflicts ): bool {
		if ( self::plugin_block_is_unapprovable( $block_id, $rules, $options, $delays ) || ! self::shared_block_can_clear( $block_id, $rules, $options, $delays, $choices, $conflicts ) ) {
			return false;
		}

		$members = self::plugins_by_block_id()[ $block_id ] ?? array();
		foreach ( $members as $file ) {
			if ( ! isset( $rules[ $file ] ) || ! is_array( $rules[ $file ] ) ) {
				return false;
			}

			$is_conflict = is_array( $conflicts ) && isset( $conflicts[ 'plugin:' . $file ] );
			$choice      = is_array( $choices ) ? (string) ( $choices['plugins'][ $file ] ?? '' ) : '';
			if ( $is_conflict && 'accept' !== $choice ) {
				return false;
			}

			$local  = self::plugin_rule_from_state( $file, $options, $delays );
			$merged = self::merge_rule( $local, $rules[ $file ] );
			if ( ! empty( $merged['blocked'] ) ) {
				return false;
			}
		}

		return array() !== $members;
	}

	/**
	 * Show a conflict for each installed plugin a new directory block would also block.
	 *
	 * @param array<string, mixed>                $rules     Policy plugin rules.
	 * @param array<string, mixed>                $options   Current options.
	 * @param array<string, array<string, mixed>> $delays    Delay rows.
	 * @param array<int, array<string, string>>   $conflicts Conflict rows.
	 */
	private static function append_shared_block_conflicts( array $rules, array $options, array $delays, array &$conflicts ): void {
		$seen = array();
		foreach ( $conflicts as $row ) {
			if ( is_array( $row ) && isset( $row['id'] ) && is_string( $row['id'] ) ) {
				$seen[ $row['id'] ] = true;
			}
		}

		foreach ( self::plugins_by_block_id() as $block_key => $members ) {
			$block_id = (string) $block_key;
			if ( ! self::policy_mentions_block( $block_id, $rules, true ) ) {
				continue;
			}

			foreach ( $members as $file ) {
				if ( isset( $rules[ $file ] ) || isset( $seen[ $file ] ) ) {
					continue;
				}

				$local = self::plugin_rule_from_state( $file, $options, $delays );
				if ( ! empty( $local['blocked'] ) ) {
					continue;
				}

				$proposed            = $local;
				$proposed['blocked'] = true;
				$conflicts[]         = array(
					'kind'     => 'plugin',
					'id'       => $file,
					'current'  => self::asset_rule_label( $local ),
					'proposed' => self::asset_rule_label( $proposed ),
				);
				$seen[ $file ]       = true;
			}
		}
	}

	/**
	 * Installed themes grouped by stored block key.
	 *
	 * @return array<string, array<int, string>> Block id => stylesheets.
	 */
	private static function themes_by_block_id(): array {
		$groups = array();
		foreach ( self::installed_theme_stylesheets() as $stylesheet ) {
			$block_id = self::theme_block_id( $stylesheet );
			if ( '' === $block_id ) {
				continue;
			}

			$groups[ $block_id ][] = $stylesheet;
		}

		return $groups;
	}

	/**
	 * Whether a policy sets or clears the blocked flag for a theme key.
	 *
	 * @param string               $block_id Theme block key.
	 * @param array<string, mixed> $rules    Policy theme rules.
	 * @param bool                 $blocked  True for a block request, false for an unblock request.
	 * @return bool True when a rule for that key asks for that flag.
	 */
	private static function policy_mentions_theme_block( string $block_id, array $rules, bool $blocked ): bool {
		$installed = array_fill_keys( self::installed_theme_stylesheets(), true );
		foreach ( $rules as $stylesheet => $rule ) {
			if ( ! is_string( $stylesheet ) || ! isset( $installed[ $stylesheet ] ) || ! is_array( $rule ) || self::theme_block_id( $stylesheet ) !== $block_id ) {
				continue;
			}

			if ( ! array_key_exists( 'blocked', $rule ) ) {
				continue;
			}

			if ( true !== $rule['blocked'] && false !== $rule['blocked'] ) {
				continue;
			}

			if ( $rule['blocked'] === $blocked ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Theme rule after a shared block key is taken into account.
	 *
	 * @param string                                    $stylesheet Theme stylesheet.
	 * @param array<string, mixed>                      $local      Destination rule.
	 * @param array<string, mixed>                      $supplied   Fields present in the policy.
	 * @param array<string, mixed>                      $rules      Policy theme rules.
	 * @param array<string, mixed>                      $options    Current options.
	 * @param array<string, array<string, mixed>>       $delays     Delay rows.
	 * @param array<string, array<string, string>>|null $choices        Keep or accept choices, or null during preview.
	 * @param array<string, true>|null                  $conflicts       Preview conflicts, or null during preview.
	 * @param array<int, string>|null                   $resolved_blocks Block ids resolved once for this apply.
	 * @return array<string, mixed> Rule to compare or save.
	 */
	private static function effective_theme_rule( string $stylesheet, array $local, array $supplied, array $rules, array $options, array $delays, ?array $choices, ?array $conflicts, ?array $resolved_blocks = null ): array {
		$merged   = self::merge_rule( $local, $supplied );
		$block_id = self::theme_block_id( $stylesheet );
		if ( '' === $block_id ) {
			$merged['blocked'] = false;
			return $merged;
		}

		if ( self::theme_block_is_unapprovable( $block_id, $rules, $options, $delays ) ) {
			$merged['blocked'] = ! empty( $local['blocked'] );
			return $merged;
		}

		if ( empty( $merged['blocked'] ) && ! empty( $local['blocked'] ) && ! self::theme_block_can_clear( $block_id, $rules, $options, $delays, $choices, $conflicts ) ) {
			$merged['blocked'] = true;
		}

		if ( is_array( $choices ) ) {
			$resolved          = is_array( $resolved_blocks ) ? $resolved_blocks : self::resolved_blocked_theme_ids( $rules, $options, $delays, $choices, $conflicts );
			$merged['blocked'] = in_array( $block_id, $resolved, true );
		}

		return $merged;
	}

	/**
	 * Whether every theme that shares a block key is unblocked by this policy.
	 *
	 * @param string                                    $block_id  Theme block key.
	 * @param array<string, mixed>                      $rules     Policy theme rules.
	 * @param array<string, mixed>                      $options   Current options.
	 * @param array<string, array<string, mixed>>       $delays    Delay rows.
	 * @param array<string, array<string, string>>|null $choices   Keep or accept choices.
	 * @param array<string, true>|null                  $conflicts Preview conflicts.
	 * @return bool True when the shared key can be removed.
	 */
	private static function theme_block_can_clear( string $block_id, array $rules, array $options, array $delays, ?array $choices, ?array $conflicts ): bool {
		$members = self::theme_block_members( $block_id, true );
		if ( count( $members ) <= 1 ) {
			return true;
		}

		foreach ( $members as $stylesheet ) {
			if ( ! isset( $rules[ $stylesheet ] ) || ! is_array( $rules[ $stylesheet ] ) ) {
				return false;
			}

			$local  = self::theme_rule_from_state( $stylesheet, $options, $delays );
			$merged = self::merge_rule( $local, $rules[ $stylesheet ] );
			if ( ! empty( $merged['blocked'] ) ) {
				return false;
			}

			if ( is_array( $conflicts ) && isset( $conflicts[ 'theme:' . $stylesheet ] ) ) {
				$choice = is_array( $choices ) ? (string) ( $choices['themes'][ $stylesheet ] ?? '' ) : '';
				if ( 'accept' !== $choice ) {
					return false;
				}
			}
		}

		return true;
	}

	/**
	 * Theme block keys after every sibling choice is applied once.
	 *
	 * @param array<string, mixed>                      $rules     Policy theme rules.
	 * @param array<string, mixed>                      $options   Current options.
	 * @param array<string, array<string, mixed>>       $delays    Delay rows.
	 * @param array<string, array<string, string>>|null $choices   Keep or accept choices.
	 * @param array<string, true>|null                  $conflicts Preview conflicts.
	 * @return array<int, string> Block keys that should stay stored.
	 */
	private static function resolved_blocked_theme_ids( array $rules, array $options, array $delays, ?array $choices, ?array $conflicts ): array {
		$current = array();
		foreach ( self::string_list( $options['blocked_themes'] ?? array() ) as $block_id ) {
			$current[ $block_id ] = true;
		}

		foreach ( self::themes_by_block_id() as $block_key => $members ) {
			unset( $members );
			$block_id = (string) $block_key;
			if ( self::policy_mentions_theme_block( $block_id, $rules, true ) ) {
				if ( self::theme_block_accepted( $block_id, $rules, $options, $delays, $choices, $conflicts ) ) {
					$current[ $block_id ] = true;
				}
				continue;
			}

			if ( self::policy_mentions_theme_block( $block_id, $rules, false ) && self::theme_clear_accepted( $block_id, $rules, $options, $delays, $choices, $conflicts ) ) {
				unset( $current[ $block_id ] );
			}
		}

		return self::string_block_ids( array_keys( $current ) );
	}

	/**
	 * Whether every theme that shares a key accepts turning that block on.
	 *
	 * @param string                                    $block_id  Theme block key.
	 * @param array<string, mixed>                      $rules     Policy theme rules.
	 * @param array<string, mixed>                      $options   Current options.
	 * @param array<string, array<string, mixed>>       $delays    Delay rows.
	 * @param array<string, array<string, string>>|null $choices   Keep or accept choices.
	 * @param array<string, true>|null                  $conflicts Preview conflicts.
	 * @return bool True when the key may be stored.
	 */
	private static function theme_block_accepted( string $block_id, array $rules, array $options, array $delays, ?array $choices, ?array $conflicts ): bool {
		if ( self::theme_block_is_unapprovable( $block_id, $rules, $options, $delays ) ) {
			return false;
		}

		$members = self::themes_by_block_id()[ $block_id ] ?? array();
		if ( array() === $members ) {
			return false;
		}

		$requested = false;
		foreach ( $members as $stylesheet ) {
			$local       = self::theme_rule_from_state( $stylesheet, $options, $delays );
			$in_policy   = isset( $rules[ $stylesheet ] ) && is_array( $rules[ $stylesheet ] );
			$choice      = is_array( $choices ) ? (string) ( $choices['themes'][ $stylesheet ] ?? '' ) : '';
			$is_conflict = is_array( $conflicts ) && isset( $conflicts[ 'theme:' . $stylesheet ] );
			$accepted    = ! $is_conflict || 'accept' === $choice;

			if ( $in_policy && ! empty( $rules[ $stylesheet ]['blocked'] ) ) {
				$requested = true;
				if ( ! $accepted ) {
					return false;
				}
				continue;
			}

			if ( ! $in_policy ) {
				if ( 'accept' !== $choice ) {
					return false;
				}
				continue;
			}

			if ( array_key_exists( 'blocked', $rules[ $stylesheet ] ) && false === $rules[ $stylesheet ]['blocked'] && $accepted ) {
				return false;
			}

			if ( ! self::rule_has_blocked_value( $rules[ $stylesheet ] ) || empty( $local['blocked'] ) ) {
				return false;
			}
		}

		return $requested;
	}

	/**
	 * Whether an accepted policy unblocks every theme that shares a key.
	 *
	 * @param string                                    $block_id  Theme block key.
	 * @param array<string, mixed>                      $rules     Policy theme rules.
	 * @param array<string, mixed>                      $options   Current options.
	 * @param array<string, array<string, mixed>>       $delays    Delay rows.
	 * @param array<string, array<string, string>>|null $choices   Keep or accept choices.
	 * @param array<string, true>|null                  $conflicts Preview conflicts.
	 * @return bool True when the key may be removed.
	 */
	private static function theme_clear_accepted( string $block_id, array $rules, array $options, array $delays, ?array $choices, ?array $conflicts ): bool {
		if ( self::theme_block_is_unapprovable( $block_id, $rules, $options, $delays ) || ! self::theme_block_can_clear( $block_id, $rules, $options, $delays, $choices, $conflicts ) ) {
			return false;
		}

		$members = self::themes_by_block_id()[ $block_id ] ?? array();
		foreach ( $members as $stylesheet ) {
			if ( ! isset( $rules[ $stylesheet ] ) || ! is_array( $rules[ $stylesheet ] ) ) {
				return false;
			}

			$is_conflict = is_array( $conflicts ) && isset( $conflicts[ 'theme:' . $stylesheet ] );
			$choice      = is_array( $choices ) ? (string) ( $choices['themes'][ $stylesheet ] ?? '' ) : '';
			if ( $is_conflict && 'accept' !== $choice ) {
				return false;
			}

			$local  = self::theme_rule_from_state( $stylesheet, $options, $delays );
			$merged = self::merge_rule( $local, $rules[ $stylesheet ] );
			if ( ! empty( $merged['blocked'] ) ) {
				return false;
			}
		}

		return array() !== $members;
	}

	/**
	 * Show a conflict for each installed theme a new shared block would also block.
	 *
	 * @param array<string, mixed>                $rules     Policy theme rules.
	 * @param array<string, mixed>                $options   Current options.
	 * @param array<string, array<string, mixed>> $delays    Delay rows.
	 * @param array<int, array<string, string>>   $conflicts Conflict rows.
	 */
	private static function append_shared_theme_conflicts( array $rules, array $options, array $delays, array &$conflicts ): void {
		$seen = array();
		foreach ( $conflicts as $row ) {
			if ( is_array( $row ) && isset( $row['kind'], $row['id'] ) && 'theme' === $row['kind'] && is_string( $row['id'] ) ) {
				$seen[ $row['id'] ] = true;
			}
		}

		foreach ( self::themes_by_block_id() as $block_key => $members ) {
			$block_id = (string) $block_key;
			if ( count( $members ) < 2 || ! self::policy_mentions_theme_block( $block_id, $rules, true ) ) {
				continue;
			}

			foreach ( $members as $stylesheet ) {
				if ( isset( $rules[ $stylesheet ] ) || isset( $seen[ $stylesheet ] ) ) {
					continue;
				}

				$local = self::theme_rule_from_state( $stylesheet, $options, $delays );
				if ( ! empty( $local['blocked'] ) ) {
					continue;
				}

				$proposed            = $local;
				$proposed['blocked'] = true;
				$conflicts[]         = array(
					'kind'     => 'theme',
					'id'       => $stylesheet,
					'current'  => self::asset_rule_label( $local ),
					'proposed' => self::asset_rule_label( $proposed ),
				);
				$seen[ $stylesheet ] = true;
			}
		}
	}

	/**
	 * Whether a schedule stores weekdays in days_list.
	 *
	 * @param string $schedule Schedule slug.
	 * @return bool True for daily and sub-daily schedules.
	 */
	private static function schedule_uses_weekdays( string $schedule ): bool {
		return 'daily' === $schedule || self::is_subdaily_schedule( $schedule );
	}

	/**
	 * Keep block ids as strings after PHP casts numeric keys.
	 *
	 * @param array<int, mixed> $ids Block ids.
	 * @return array<int, string> String block ids.
	 */
	private static function string_block_ids( array $ids ): array {
		$clean = array();
		foreach ( $ids as $id ) {
			if ( is_int( $id ) || ( is_string( $id ) && '' !== $id ) ) {
				$clean[] = (string) $id;
			}
		}

		$clean = array_values( array_unique( $clean ) );
		sort( $clean );

		return $clean;
	}

	/**
	 * Whether a rule explicitly sets the blocked flag.
	 *
	 * @param array<string, mixed> $rule Policy rule.
	 * @return bool True when blocked is true or false.
	 */
	private static function rule_has_blocked_value( array $rule ): bool {
		return array_key_exists( 'blocked', $rule ) && is_bool( $rule['blocked'] );
	}

	/**
	 * Installed plugin files before the all_plugins filter.
	 *
	 * @return array<int, string> Plugin files.
	 */
	private static function raw_plugin_files(): array {
		if ( ! function_exists( 'get_plugins' ) ) {
			return array();
		}

		$plugins = get_plugins();
		if ( ! is_array( $plugins ) ) {
			return array();
		}

		$files = array();
		foreach ( $plugins as $file => $data ) {
			unset( $data );
			if ( is_string( $file ) ) {
				$files[] = $file;
			}
		}

		return $files;
	}

	/**
	 * Installed theme stylesheets before the all_themes filter.
	 *
	 * @return array<int, string> Stylesheets.
	 */
	private static function raw_theme_stylesheets(): array {
		if ( ! function_exists( 'wp_get_themes' ) ) {
			return array();
		}

		$themes = wp_get_themes();
		if ( ! is_array( $themes ) ) {
			return array();
		}

		$ids = array();
		foreach ( $themes as $stylesheet => $theme ) {
			unset( $theme );
			if ( is_string( $stylesheet ) ) {
				$ids[] = $stylesheet;
			}
		}

		return $ids;
	}

	/**
	 * Plugin files that share a block key.
	 *
	 * @param string $block_id Directory block key.
	 * @param bool   $raw      True to include plugins hidden by all_plugins.
	 * @return array<int, string> Plugin files.
	 */
	private static function plugin_block_members( string $block_id, bool $raw ): array {
		$members = array();
		foreach ( $raw ? self::raw_plugin_files() : self::installed_plugin_files() as $file ) {
			if ( self::plugin_block_id( $file ) === $block_id ) {
				$members[] = $file;
			}
		}

		return $members;
	}

	/**
	 * Theme stylesheets that share a block key.
	 *
	 * @param string $block_id Theme block key.
	 * @param bool   $raw      True to include themes hidden by all_themes.
	 * @return array<int, string> Stylesheets.
	 */
	private static function theme_block_members( string $block_id, bool $raw ): array {
		$members = array();
		foreach ( $raw ? self::raw_theme_stylesheets() : self::installed_theme_stylesheets() as $stylesheet ) {
			if ( self::theme_block_id( $stylesheet ) === $block_id ) {
				$members[] = $stylesheet;
			}
		}

		return $members;
	}

	/**
	 * Whether a plugin directory block cannot be approved.
	 *
	 * @param string                              $block_id Directory block key.
	 * @param array<string, mixed>                $rules    Policy plugin rules.
	 * @param array<string, mixed>                $options  Current options.
	 * @param array<string, array<string, mixed>> $delays   Delay rows.
	 * @return bool True when the stored key must stay unchanged.
	 */
	private static function plugin_block_is_unapprovable( string $block_id, array $rules, array $options, array $delays ): bool {
		return self::block_is_unapprovable( self::plugin_block_members( $block_id, true ), self::installed_plugin_files(), $rules, $options, $delays, false );
	}

	/**
	 * Whether a theme block cannot be approved.
	 *
	 * @param string                              $block_id Theme block key.
	 * @param array<string, mixed>                $rules    Policy theme rules.
	 * @param array<string, mixed>                $options  Current options.
	 * @param array<string, array<string, mixed>> $delays   Delay rows.
	 * @return bool True when the stored key must stay unchanged.
	 */
	private static function theme_block_is_unapprovable( string $block_id, array $rules, array $options, array $delays ): bool {
		return self::block_is_unapprovable( self::theme_block_members( $block_id, true ), self::installed_theme_stylesheets(), $rules, $options, $delays, true );
	}

	/**
	 * Whether any member of a block cannot approve the requested change.
	 *
	 * A hidden install, or an unblocked sibling whose rule does not set blocked, leaves the key unchanged.
	 *
	 * @param array<int, string>                  $raw_members Members from the raw inventory.
	 * @param array<int, string>                  $visible     Members the preview can show.
	 * @param array<string, mixed>                $rules       Policy rules.
	 * @param array<string, mixed>                $options     Current options.
	 * @param array<string, array<string, mixed>> $delays      Delay rows.
	 * @param bool                                $themes      True for theme rules.
	 * @return bool True when the block cannot change.
	 */
	private static function block_is_unapprovable( array $raw_members, array $visible, array $rules, array $options, array $delays, bool $themes ): bool {
		if ( array() === $raw_members ) {
			return false;
		}

		foreach ( $raw_members as $id ) {
			if ( ! in_array( $id, $visible, true ) ) {
				return true;
			}

			if ( ! isset( $rules[ $id ] ) || ! is_array( $rules[ $id ] ) || self::rule_has_blocked_value( $rules[ $id ] ) ) {
				continue;
			}

			$local = $themes ? self::theme_rule_from_state( $id, $options, $delays ) : self::plugin_rule_from_state( $id, $options, $delays );
			if ( empty( $local['blocked'] ) ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Show one setting when a requested block cannot be stored.
	 *
	 * @param array<int, array<string, string>>   $settings Setting rows.
	 * @param array<string, mixed>                $rules    Policy rules.
	 * @param array<string, mixed>                $options  Current options.
	 * @param array<string, array<string, mixed>> $delays   Delay rows.
	 * @param bool                                $themes   True for theme blocks.
	 */
	private static function append_unapprovable_block_notes( array &$settings, array $rules, array $options, array $delays, bool $themes ): void {
		$groups = $themes ? self::themes_by_block_id() : self::plugins_by_block_id();
		foreach ( $groups as $block_key => $members ) {
			unset( $members );
			$block_id = (string) $block_key;
			$mentions = $themes ? self::policy_mentions_theme_block( $block_id, $rules, true ) : self::policy_mentions_block( $block_id, $rules, true );
			if ( ! $mentions ) {
				continue;
			}

			$unapprovable = $themes
				? self::theme_block_is_unapprovable( $block_id, $rules, $options, $delays )
				: self::plugin_block_is_unapprovable( $block_id, $rules, $options, $delays );
			if ( ! $unapprovable ) {
				continue;
			}

			self::push_setting(
				$settings,
				( $themes ? 'unapprovable-theme-block:' : 'unapprovable-block:' ) . $block_id,
				sprintf(
					/* translators: %s: block key. */
					$themes ? __( 'Theme block for %s', 'updatebee' ) : __( 'Plugin block for %s', 'updatebee' ),
					$block_id
				),
				__( 'Unchanged', 'updatebee' ),
				__( 'Cannot be applied', 'updatebee' )
			);
		}
	}

	/**
	 * Whether a frequency change flips the meaning of days_list.
	 *
	 * @param string $previous Schedule slug before the overlay.
	 * @param string $next     Schedule slug after the overlay.
	 * @return bool True when one side is daily and the other is sub-daily.
	 */
	private static function weekday_polarity_changes( string $previous, string $next ): bool {
		$previous_daily = 'daily' === $previous;
		$next_daily     = 'daily' === $next;
		$previous_sub   = self::is_subdaily_schedule( $previous );
		$next_sub       = self::is_subdaily_schedule( $next );

		return ( $previous_daily && $next_sub ) || ( $previous_sub && $next_daily );
	}

	/**
	 * Whether a schedule uses days_list as the days it runs.
	 *
	 * @param string $schedule Schedule slug.
	 * @return bool True for hourly through twelve-hour schedules.
	 */
	private static function is_subdaily_schedule( string $schedule ): bool {
		return in_array( $schedule, array( 'hourly', 'two-hours', 'three-hours', 'six-hours', 'twelve-hours' ), true );
	}

	/**
	 * Eligible weekdays stored in the other schedule's days_list shape.
	 *
	 * @param string            $previous Schedule slug the current list belongs to.
	 * @param string            $next     Schedule slug the list must fit.
	 * @param array<int, mixed> $days   Current days_list.
	 * @return array<int, int> Days numbered 1 (Sunday) through 7 (Saturday).
	 */
	private static function translate_days_list( string $previous, string $next, array $days ): array {
		$eligible = self::eligible_weekdays( $previous, $days );

		return self::days_list_for_schedule( $next, $eligible );
	}

	/**
	 * Weekdays a schedule is allowed to run.
	 *
	 * @param string            $schedule Schedule slug.
	 * @param array<int, mixed> $days     Stored days_list.
	 * @return array<int, int> Eligible days.
	 */
	private static function eligible_weekdays( string $schedule, array $days ): array {
		$all   = array( 1, 2, 3, 4, 5, 6, 7 );
		$clean = array();
		foreach ( $days as $day ) {
			if ( is_int( $day ) && $day >= 1 && $day <= 7 ) {
				$clean[] = $day;
			}
		}

		$clean = array_values( array_unique( $clean ) );
		if ( 'daily' === $schedule ) {
			if ( array() === $clean ) {
				return $all;
			}

			return array_values( array_diff( $all, $clean ) );
		}

		return $clean;
	}

	/**
	 * Store eligible weekdays in a schedule's native days_list.
	 *
	 * @param string          $schedule Schedule slug.
	 * @param array<int, int> $eligible Eligible weekdays.
	 * @return array<int, int> Days to skip for daily, or days to run otherwise.
	 */
	private static function days_list_for_schedule( string $schedule, array $eligible ): array {
		$all      = array( 1, 2, 3, 4, 5, 6, 7 );
		$eligible = array_values(
			array_unique(
				array_filter(
					$eligible,
					static function ( $day ) {
						return is_int( $day ) && $day >= 1 && $day <= 7;
					}
				)
			)
		);
		sort( $eligible );
		if ( 'daily' !== $schedule ) {
			return $eligible;
		}

		$excluded = array_values( array_diff( $all, $eligible ) );
		sort( $excluded );

		return $excluded;
	}

	/**
	 * Ask the user to preview again before a stale apply can finish.
	 *
	 * @return \WP_Error Preview error.
	 */
	private static function preview_required(): \WP_Error {
		return new \WP_Error( 'updatebee_policy_preview_required', __( 'Preview this policy again before importing it.', 'updatebee' ) );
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
	 * Schedule options and queues before this apply changes them.
	 *
	 * @param array<string, mixed> $schedules Policy schedule groups.
	 * @return array<string, array{key: string, hook: string, option: mixed, events: array<int, mixed>}> Snapshots by context.
	 */
	private static function schedule_snapshots( array $schedules ): array {
		$snapshots = array();
		foreach ( $schedules as $context => $schedule ) {
			unset( $schedule );
			if ( ! is_string( $context ) || ! in_array( $context, Updates_Cron::get_contexts(), true ) ) {
				continue;
			}

			$key  = Updates_Cron::get_option_key( $context );
			$hook = Updates_Cron::get_cron_hook( $context );
			if ( '' === $key || '' === $hook ) {
				continue;
			}

			$snapshots[ $context ] = array(
				'key'    => $key,
				'hook'   => $hook,
				'option' => get_site_option( $key, false ),
				'events' => Updates_Cron::capture_hook_events( $hook ),
			);
		}

		return $snapshots;
	}

	/**
	 * Put back options and schedules captured before a failed schedule save.
	 *
	 * @param mixed                                                                                     $option_snapshot    Main options before this apply.
	 * @param array<string, array{key: string, hook: string, option: mixed, events: array<int, mixed>}> $schedule_snapshots Schedule snapshots.
	 * @param \WP_Error                                                                                 $error              Error from the failed save.
	 * @return \WP_Error The original error, or a repair error when a restore does not read back.
	 */
	private static function restore_policy_snapshot( $option_snapshot, array $schedule_snapshots, \WP_Error $error ): \WP_Error {
		$restored = true;
		foreach ( $schedule_snapshots as $snapshot ) {
			$saved = Updates_Cron::restore_saved_hook( $snapshot['key'], $snapshot['option'], $snapshot['hook'], $snapshot['events'] );
			if ( is_wp_error( $saved ) ) {
				$restored = false;
			}
		}

		if ( ! Updates_Cron::restore_site_option( Options::OPTIONS_KEY, $option_snapshot ) ) {
			$restored = false;
		}
		Options::flush_cache();

		if ( ! $restored ) {
			return new \WP_Error( 'updatebee_cron_schedule_needs_repair', __( 'The previous schedule could not be restored. Repair the schedule.', 'updatebee' ) );
		}

		return $error;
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
