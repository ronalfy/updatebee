<?php
/**
 * Setup wizard update-policy mapping.
 *
 * @package updatebee
 */

namespace UpdateBee\Admin\Wizard;

// Exit if accessed directly.
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

use UpdateBee\Admin\Feature_Visibility;
use UpdateBee\Cron\Updates_Cron;
use UpdateBee\Functions;
use UpdateBee\Options;
use UpdateBee\Updates\Version_Controlled;

/**
 * Load installed assets and save Step 1 choices onto existing options.
 */
class Policy {

	/**
	 * Auto-update WordPress, plugins, themes, and translations.
	 *
	 * @var string
	 */
	public const POLICY_ALL = 'all';

	/**
	 * Choose core, plugins, themes, and translations separately.
	 *
	 * @var string
	 */
	public const POLICY_SELECTIVE = 'selective';

	/**
	 * Leave updates to manual installs.
	 *
	 * @var string
	 */
	public const POLICY_NONE = 'none';

	/**
	 * Payload for the Update Policy screen.
	 *
	 * @return array<string, mixed> Form values and installed assets.
	 */
	public static function get_screen_data(): array {
		Functions::ensure_directory_update_lists();

		$form = self::current_form();

		return array(
			'form'             => $form,
			'plugins'          => self::get_plugin_choices( $form ),
			'themes'           => self::get_theme_choices( $form ),
			'showTranslations' => ! Feature_Visibility::is_hidden( 'translations' ),
			'wizard'           => State::get(),
		);
	}

	/**
	 * Current Step 1 form values.
	 *
	 * A fresh install starts on Auto Update All, matching the wizard mockup.
	 *
	 * @return array<string, mixed> Form values.
	 */
	public static function current_form(): array {
		if ( State::is_fresh_install() && ! State::is_finished() && ! self::has_saved_policy() ) {
			return self::default_all_form();
		}

		return self::form_from_options( Options::get_options() );
	}

	/**
	 * Save Step 1 choices onto existing update options.
	 *
	 * @param array<string, mixed> $input Posted policy fields.
	 * @return array<string, mixed>|null Saved options, or null on failure.
	 */
	public static function save( array $input ) {
		$mapped = self::map_input( $input );
		if ( null === $mapped ) {
			return null;
		}

		$previous = get_site_option( Options::OPTIONS_KEY, false );

		$updated = Options::update_options( '', $mapped['flags'] );
		if ( null === $updated ) {
			return self::restore_previous_options( $previous );
		}

		if ( null !== $mapped['plugins'] ) {
			$updated = Options::update_options( 'auto_update_plugins', $mapped['plugins'] );
			if ( null === $updated ) {
				return self::restore_previous_options( $previous );
			}
		}

		if ( null !== $mapped['themes'] ) {
			$updated = Options::update_options( 'auto_update_themes', $mapped['themes'] );
			if ( null === $updated ) {
				return self::restore_previous_options( $previous );
			}
		}

		return $updated;
	}

	/**
	 * Put back the options captured before a failed policy save.
	 *
	 * @param mixed $previous Previous site option value, or false when nothing was stored.
	 * @return null Always null so callers still treat the save as failed.
	 */
	private static function restore_previous_options( $previous ) {
		Updates_Cron::restore_site_option( Options::OPTIONS_KEY, $previous );
		Options::flush_cache();

		return null;
	}

	/**
	 * Map a policy choice onto option flags and optional asset lists.
	 *
	 * Lists are null when the current stored lists should stay unchanged.
	 *
	 * @param array<string, mixed> $input Posted policy fields.
	 * @return array{flags: array<string, string>, plugins: array<int, string>|null, themes: array<int, string>|null}|null Mapped save payload.
	 */
	public static function map_input( array $input ): ?array {
		$policy = isset( $input['policy'] ) && is_string( $input['policy'] ) ? sanitize_key( $input['policy'] ) : '';
		if ( ! in_array( $policy, array( self::POLICY_ALL, self::POLICY_SELECTIVE, self::POLICY_NONE ), true ) ) {
			return null;
		}

		if ( self::POLICY_ALL === $policy ) {
			return array(
				'flags'   => self::all_flags(),
				'plugins' => null,
				'themes'  => null,
			);
		}

		if ( self::POLICY_NONE === $policy ) {
			return array(
				'flags'   => self::none_flags(),
				'plugins' => null,
				'themes'  => null,
			);
		}

		$core         = isset( $input['core'] ) && is_string( $input['core'] ) ? sanitize_key( $input['core'] ) : 'minor';
		$plugins      = self::sanitize_plugin_files( $input['plugins'] ?? array() );
		$themes       = self::sanitize_theme_stylesheets( $input['themes'] ?? array() );
		$translations = self::sanitize_bool( $input['translations'] ?? true );
		$flags        = self::selective_flags( $core, $plugins, $themes, $translations );

		return array(
			'flags'   => $flags,
			'plugins' => $plugins,
			'themes'  => $themes,
		);
	}

	/**
	 * Infer Step 1 form values from stored options.
	 *
	 * @param array<string, mixed> $options Plugin options.
	 * @return array<string, mixed> Form values.
	 */
	public static function form_from_options( array $options ): array {
		$policy = self::infer_policy( $options );
		$core   = self::infer_core( $options );

		return array(
			'policy'       => $policy,
			'core'         => $core,
			'plugins'      => self::selected_plugin_files( $options ),
			'themes'       => self::selected_theme_stylesheets( $options ),
			'translations' => self::option_is_on( $options, 'translation_auto_updates' ),
		);
	}

	/**
	 * Default Auto Update All form.
	 *
	 * @return array<string, mixed> Form values.
	 */
	public static function default_all_form(): array {
		$plugins = array();
		foreach ( self::selectable_plugin_files() as $file ) {
			$plugins[] = $file;
		}

		$themes = array();
		foreach ( self::selectable_theme_stylesheets() as $stylesheet ) {
			$themes[] = $stylesheet;
		}

		return array(
			'policy'       => self::POLICY_ALL,
			'core'         => 'all',
			'plugins'      => $plugins,
			'themes'       => $themes,
			'translations' => true,
		);
	}

	/**
	 * Flags for Auto Update All.
	 *
	 * @return array<string, string> Option flags.
	 */
	public static function all_flags(): array {
		return array(
			'major_auto_updates'               => 'on',
			'minor_auto_updates'               => 'on',
			'plugin_auto_updates'              => 'on',
			'plugin_auto_updates_custom'       => 'off',
			'plugin_updates_disabled'          => 'off',
			'plugin_manual_updates_only'       => 'off',
			'plugin_auto_updates_patches_only' => 'off',
			'theme_auto_updates'               => 'on',
			'theme_auto_updates_custom'        => 'off',
			'theme_updates_disabled'           => 'off',
			'theme_manual_updates_only'        => 'off',
			'theme_auto_updates_patches_only'  => 'off',
			'translation_auto_updates'         => 'on',
			'translation_auto_updates_custom'  => 'off',
			'translation_updates_disabled'     => 'off',
			'translation_manual_updates_only'  => 'off',
		);
	}

	/**
	 * Flags for manual updates.
	 *
	 * @return array<string, string> Option flags.
	 */
	public static function none_flags(): array {
		return array(
			'major_auto_updates'               => 'off',
			'minor_auto_updates'               => 'off',
			'plugin_auto_updates'              => 'off',
			'plugin_auto_updates_custom'       => 'off',
			'plugin_updates_disabled'          => 'off',
			'plugin_manual_updates_only'       => 'on',
			'plugin_auto_updates_patches_only' => 'off',
			'theme_auto_updates'               => 'off',
			'theme_auto_updates_custom'        => 'off',
			'theme_updates_disabled'           => 'off',
			'theme_manual_updates_only'        => 'on',
			'theme_auto_updates_patches_only'  => 'off',
			'translation_auto_updates'         => 'off',
			'translation_auto_updates_custom'  => 'off',
			'translation_updates_disabled'     => 'off',
			'translation_manual_updates_only'  => 'on',
		);
	}

	/**
	 * Installed plugin rows for the checklist.
	 *
	 * @param array<string, mixed> $form Current form values.
	 * @return array<int, array<string, mixed>> Plugin choices.
	 */
	private static function get_plugin_choices( array $form ): array {
		$selected = isset( $form['plugins'] ) && is_array( $form['plugins'] ) ? $form['plugins'] : array();
		$choices  = array();

		foreach ( Functions::get_installed_plugin_files() as $file => $plugin ) {
			if ( ! is_string( $file ) ) {
				continue;
			}

			$locked    = Version_Controlled::is_plugin( $file );
			$choices[] = array(
				'id'       => $file,
				'name'     => is_array( $plugin ) && isset( $plugin['Name'] ) ? (string) $plugin['Name'] : $file,
				'selected' => ! $locked && in_array( $file, $selected, true ),
				'locked'   => $locked,
			);
		}

		return $choices;
	}

	/**
	 * Installed theme rows for the checklist.
	 *
	 * @param array<string, mixed> $form Current form values.
	 * @return array<int, array<string, mixed>> Theme choices.
	 */
	private static function get_theme_choices( array $form ): array {
		$selected = isset( $form['themes'] ) && is_array( $form['themes'] ) ? $form['themes'] : array();
		$choices  = array();

		foreach ( Functions::get_installed_themes() as $stylesheet => $theme ) {
			if ( ! is_string( $stylesheet ) ) {
				continue;
			}

			$name = $stylesheet;
			if ( $theme instanceof \WP_Theme ) {
				$name = (string) $theme->get( 'Name' );
			}

			$locked    = Version_Controlled::is_theme( $stylesheet );
			$choices[] = array(
				'id'       => $stylesheet,
				'name'     => '' !== $name ? $name : $stylesheet,
				'selected' => ! $locked && in_array( $stylesheet, $selected, true ),
				'locked'   => $locked,
			);
		}

		return $choices;
	}

	/**
	 * Whether Step 1 has already written update settings.
	 *
	 * @return bool True when options exist.
	 */
	private static function has_saved_policy(): bool {
		return ! State::is_fresh_install();
	}

	/**
	 * Infer the top-level policy from stored flags.
	 *
	 * @param array<string, mixed> $options Plugin options.
	 * @return string all, selective, or none.
	 */
	private static function infer_policy( array $options ): string {
		$all  = self::all_flags();
		$none = self::none_flags();

		if ( self::flags_match( $options, $all ) ) {
			return self::POLICY_ALL;
		}

		if ( self::flags_match( $options, $none ) ) {
			return self::POLICY_NONE;
		}

		return self::POLICY_SELECTIVE;
	}

	/**
	 * Infer the core radio value.
	 *
	 * @param array<string, mixed> $options Plugin options.
	 * @return string all, minor, or none.
	 */
	private static function infer_core( array $options ): string {
		$major = self::option_is_on( $options, 'major_auto_updates' );
		$minor = self::option_is_on( $options, 'minor_auto_updates' );

		if ( $major && $minor ) {
			return 'all';
		}

		if ( $minor ) {
			return 'minor';
		}

		return 'none';
	}

	/**
	 * Compare stored flags to an expected set.
	 *
	 * @param array<string, mixed>  $options  Plugin options.
	 * @param array<string, string> $expected Expected flags.
	 * @return bool True when every expected flag matches.
	 */
	private static function flags_match( array $options, array $expected ): bool {
		foreach ( $expected as $key => $value ) {
			$current = isset( $options[ $key ] ) && is_string( $options[ $key ] ) ? $options[ $key ] : '';
			if ( $current !== $value ) {
				return false;
			}
		}

		return true;
	}

	/**
	 * Flags for Update Selectively.
	 *
	 * @param string             $core         Core radio value.
	 * @param array<int, string> $plugins      Selected plugin files.
	 * @param array<int, string> $themes       Selected theme stylesheets.
	 * @param bool               $translations Whether translations auto-update.
	 * @return array<string, string> Option flags.
	 */
	private static function selective_flags( string $core, array $plugins, array $themes, bool $translations ): array {
		$flags = self::none_flags();

		if ( 'all' === $core ) {
			$flags['major_auto_updates'] = 'on';
			$flags['minor_auto_updates'] = 'on';
		} elseif ( 'minor' === $core ) {
			$flags['major_auto_updates'] = 'off';
			$flags['minor_auto_updates'] = 'on';
		}

		if ( ! empty( $plugins ) ) {
			$flags['plugin_auto_updates']        = 'on';
			$flags['plugin_auto_updates_custom'] = 'on';
			$flags['plugin_manual_updates_only'] = 'off';
		}

		if ( ! empty( $themes ) ) {
			$flags['theme_auto_updates']        = 'on';
			$flags['theme_auto_updates_custom'] = 'on';
			$flags['theme_manual_updates_only'] = 'off';
		}

		if ( $translations && ! Feature_Visibility::is_hidden( 'translations' ) ) {
			$flags['translation_auto_updates']        = 'on';
			$flags['translation_manual_updates_only'] = 'off';
		} elseif ( Feature_Visibility::is_hidden( 'translations' ) ) {
			$flags['translation_auto_updates']        = self::stored_flag( 'translation_auto_updates', 'on' );
			$flags['translation_auto_updates_custom'] = self::stored_flag( 'translation_auto_updates_custom', 'off' );
			$flags['translation_updates_disabled']    = self::stored_flag( 'translation_updates_disabled', 'off' );
			$flags['translation_manual_updates_only'] = self::stored_flag( 'translation_manual_updates_only', 'off' );
		}

		return $flags;
	}

	/**
	 * Plugin files that currently auto-update.
	 *
	 * @param array<string, mixed> $options Plugin options.
	 * @return array<int, string> Selected plugin files.
	 */
	private static function selected_plugin_files( array $options ): array {
		if ( ! self::option_is_on( $options, 'plugin_auto_updates' ) ) {
			return array();
		}

		$selectable = self::selectable_plugin_files();
		if ( ! self::option_is_on( $options, 'plugin_auto_updates_custom' ) ) {
			return $selectable;
		}

		$stored = isset( $options['auto_update_plugins'] ) && is_array( $options['auto_update_plugins'] ) ? $options['auto_update_plugins'] : array();

		return array_values( array_intersect( $selectable, $stored ) );
	}

	/**
	 * Theme stylesheets that currently auto-update.
	 *
	 * @param array<string, mixed> $options Plugin options.
	 * @return array<int, string> Selected theme stylesheets.
	 */
	private static function selected_theme_stylesheets( array $options ): array {
		if ( ! self::option_is_on( $options, 'theme_auto_updates' ) ) {
			return array();
		}

		$selectable = self::selectable_theme_stylesheets();
		if ( ! self::option_is_on( $options, 'theme_auto_updates_custom' ) ) {
			return $selectable;
		}

		$stored = isset( $options['auto_update_themes'] ) && is_array( $options['auto_update_themes'] ) ? $options['auto_update_themes'] : array();

		return array_values( array_intersect( $selectable, $stored ) );
	}

	/**
	 * Installed plugin files that may auto-update.
	 *
	 * @return array<int, string> Plugin files.
	 */
	private static function selectable_plugin_files(): array {
		$files = array();
		foreach ( array_keys( Functions::get_installed_plugin_files() ) as $file ) {
			if ( is_string( $file ) && ! Version_Controlled::is_plugin( $file ) ) {
				$files[] = $file;
			}
		}

		return $files;
	}

	/**
	 * Installed theme stylesheets that may auto-update.
	 *
	 * @return array<int, string> Theme stylesheets.
	 */
	private static function selectable_theme_stylesheets(): array {
		$stylesheets = array();
		foreach ( array_keys( Functions::get_installed_themes() ) as $stylesheet ) {
			if ( is_string( $stylesheet ) && ! Version_Controlled::is_theme( $stylesheet ) ) {
				$stylesheets[] = $stylesheet;
			}
		}

		return $stylesheets;
	}

	/**
	 * Keep posted plugin files that are installed and selectable.
	 *
	 * @param mixed $files Posted plugin files.
	 * @return array<int, string> Sanitized plugin files.
	 */
	private static function sanitize_plugin_files( $files ): array {
		if ( ! is_array( $files ) ) {
			return array();
		}

		$allowed = self::selectable_plugin_files();
		$clean   = array();
		foreach ( $files as $file ) {
			if ( ! is_string( $file ) ) {
				continue;
			}

			$file = sanitize_text_field( $file );
			if ( in_array( $file, $allowed, true ) ) {
				$clean[] = $file;
			}
		}

		return array_values( array_unique( $clean ) );
	}

	/**
	 * Keep posted theme stylesheets that are installed and selectable.
	 *
	 * @param mixed $stylesheets Posted theme stylesheets.
	 * @return array<int, string> Sanitized theme stylesheets.
	 */
	private static function sanitize_theme_stylesheets( $stylesheets ): array {
		if ( ! is_array( $stylesheets ) ) {
			return array();
		}

		$allowed = self::selectable_theme_stylesheets();
		$clean   = array();
		foreach ( $stylesheets as $stylesheet ) {
			if ( ! is_string( $stylesheet ) ) {
				continue;
			}

			$stylesheet = sanitize_text_field( $stylesheet );
			if ( in_array( $stylesheet, $allowed, true ) ) {
				$clean[] = $stylesheet;
			}
		}

		return array_values( array_unique( $clean ) );
	}

	/**
	 * Whether an option flag is on.
	 *
	 * @param array<string, mixed> $options Plugin options.
	 * @param string               $key     Option key.
	 * @return bool True when the flag is on.
	 */
	private static function option_is_on( array $options, string $key ): bool {
		return isset( $options[ $key ] ) && 'on' === $options[ $key ];
	}

	/**
	 * Read a stored on/off flag.
	 *
	 * @param string $key      Option key.
	 * @param string $fallback Value when the stored flag is missing.
	 * @return string on or off.
	 */
	private static function stored_flag( string $key, string $fallback ): string {
		$value = Options::get_options( $key );

		return is_string( $value ) && in_array( $value, array( 'on', 'off' ), true ) ? $value : $fallback;
	}

	/**
	 * Sanitize a posted boolean-like value.
	 *
	 * @param mixed $value Posted value.
	 * @return bool True when the value is enabled.
	 */
	private static function sanitize_bool( $value ): bool {
		if ( is_bool( $value ) ) {
			return $value;
		}

		if ( is_int( $value ) ) {
			return 1 === $value;
		}

		if ( ! is_string( $value ) ) {
			return false;
		}

		return in_array( strtolower( $value ), array( '1', 'true', 'on', 'yes' ), true );
	}
}
