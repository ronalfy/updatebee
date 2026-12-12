<?php
/**
 * Security-update row on the WordPress Plugins and Themes screens.
 *
 * @package updatebee
 */

namespace UpdateBee\Admin;

// Exit if accessed directly.
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

use UpdateBee\Functions;
use UpdateBee\Updates\Hide_Blocked_Updates;
use UpdateBee\Updates\Vulnerability;

/**
 * Print a red banner under a plugin or theme whose pending update fixes a known vulnerability.
 */
class Security_Update_Notice {

	/**
	 * Plugins list screens that show the banner.
	 *
	 * @var array<int, string>
	 */
	private const PLUGIN_SCREENS = array( 'plugins', 'plugins-network' );

	/**
	 * Themes list screens that show the banner.
	 *
	 * The single-site theme browser has no table row. Its notice is added in prepare_themes_for_js().
	 *
	 * @var array<int, string>
	 */
	private const THEME_SCREENS = array( 'themes-network' );

	/**
	 * Runs after WordPress prints its own update row.
	 *
	 * @var int
	 */
	private const ROW_PRIORITY = 11;

	/**
	 * Plugin files already hooked on this request.
	 *
	 * @var array<string, bool>
	 */
	private array $hooked = array();

	/**
	 * Class runner.
	 */
	public function run(): void {
		add_action( 'current_screen', array( $this, 'register_rows' ) );
		add_filter( 'wp_prepare_themes_for_js', array( $this, 'prepare_themes_for_js' ) );
	}

	/**
	 * Hook the banner for each fixing offer on the Plugins or Themes list.
	 */
	public function register_rows(): void {
		if ( ! is_admin() || wp_doing_ajax() || wp_doing_cron() ) {
			return;
		}

		$screen = get_current_screen();
		if ( ! is_object( $screen ) ) {
			return;
		}

		if ( in_array( $screen->id, self::PLUGIN_SCREENS, true ) ) {
			foreach ( $this->security_plugin_files() as $file ) {
				$this->hook_once(
					'plugin:' . $file,
					'after_plugin_row_' . $file,
					array( $this, 'render_row' )
				);
			}
		}

		if ( in_array( $screen->id, self::THEME_SCREENS, true ) ) {
			foreach ( $this->security_theme_stylesheets() as $stylesheet ) {
				$this->hook_once(
					'theme:' . $stylesheet,
					'after_theme_row_' . $stylesheet,
					array( $this, 'render_theme_row' )
				);
			}
		}
	}

	/**
	 * Append the red banner to a single-site theme's update notice.
	 *
	 * The theme browser prints that notice inside the theme details. Network themes use the list row instead.
	 *
	 * @param mixed $prepared Themes prepared for JavaScript.
	 * @return mixed
	 */
	public function prepare_themes_for_js( $prepared ) {
		if ( ! is_array( $prepared ) ) {
			return $prepared;
		}

		$stylesheets = array_flip( $this->security_theme_stylesheets() );
		foreach ( $prepared as $key => $theme ) {
			if ( ! is_array( $theme ) ) {
				continue;
			}

			$slug = isset( $theme['id'] ) && is_string( $theme['id'] ) ? $theme['id'] : '';
			if ( '' === $slug || empty( $theme['hasUpdate'] ) || ! isset( $stylesheets[ $slug ] ) ) {
				continue;
			}

			$notice                     = '<div class="notice notice-error notice-alt inline"><p>' . esc_html( $this->theme_message( $slug ) ) . '</p></div>';
			$update                     = isset( $theme['update'] ) && is_string( $theme['update'] ) ? $theme['update'] : '';
			$prepared[ $key ]['update'] = $update . $notice;
		}

		return $prepared;
	}

	/**
	 * Plugin files whose pending update fixes a known vulnerability.
	 *
	 * The read ignores the blocked-update filter, so a hidden yellow row still gets this banner.
	 *
	 * @return array<int, string> Plugin basenames.
	 */
	public function security_plugin_files(): array {
		$updates = Hide_Blocked_Updates::unfiltered(
			static function () {
				return get_site_transient( 'update_plugins' );
			}
		);

		if ( ! is_object( $updates ) || empty( $updates->response ) || ! is_array( $updates->response ) ) {
			return array();
		}

		$files = array();
		foreach ( $updates->response as $file => $item ) {
			if ( ! is_string( $file ) || '' === $file ) {
				continue;
			}

			$to_version = $this->offered_version( $item );
			if ( '' === $to_version ) {
				continue;
			}

			if ( ! Vulnerability::offer_fixes( 'plugin', $file, Functions::get_plugin_current_version( $file ), $to_version ) ) {
				continue;
			}

			$files[] = $file;
		}

		return $files;
	}

	/**
	 * Theme stylesheets whose pending update fixes a known vulnerability.
	 *
	 * The read ignores the blocked-update filter, so a hidden yellow row still gets this banner.
	 *
	 * @return array<int, string> Stylesheets.
	 */
	public function security_theme_stylesheets(): array {
		$updates = Hide_Blocked_Updates::unfiltered(
			static function () {
				return get_site_transient( 'update_themes' );
			}
		);

		if ( ! is_object( $updates ) || empty( $updates->response ) || ! is_array( $updates->response ) ) {
			return array();
		}

		$stylesheets = array();
		foreach ( $updates->response as $stylesheet => $item ) {
			if ( ! is_string( $stylesheet ) || '' === $stylesheet ) {
				continue;
			}

			$to_version = $this->offered_version( $item );
			if ( '' === $to_version ) {
				continue;
			}

			if ( ! Vulnerability::offer_fixes( 'theme', $stylesheet, Functions::get_theme_current_version( $stylesheet ), $to_version ) ) {
				continue;
			}

			$stylesheets[] = $stylesheet;
		}

		return $stylesheets;
	}

	/**
	 * Print the red banner row for a plugin.
	 *
	 * @param mixed $file        Plugin basename.
	 * @param mixed $plugin_data Plugin row data. Unused.
	 */
	public function render_row( $file, $plugin_data ): void {
		unset( $plugin_data );

		if ( ! is_string( $file ) || '' === $file ) {
			return;
		}

		$this->echo_row( $this->row_slug( $file ), $this->active_class( $file ), $this->column_count(), $this->row_message( $file ), $file );
	}

	/**
	 * Print the red banner row for a theme.
	 *
	 * @param mixed $stylesheet Theme stylesheet.
	 * @param mixed $theme      Theme object. The network-allowed state is read when present.
	 */
	public function render_theme_row( $stylesheet, $theme ): void {
		if ( ! is_string( $stylesheet ) || '' === $stylesheet ) {
			return;
		}

		$active = '';
		if ( is_object( $theme ) && method_exists( $theme, 'is_allowed' ) && $theme->is_allowed( 'network' ) ) {
			$active = ' active';
		}

		$this->echo_row( $stylesheet, $active, $this->theme_column_count(), $this->theme_message( $stylesheet ) );
	}

	/**
	 * Sentence for this plugin's red banner.
	 *
	 * @param string $file Plugin basename.
	 * @return string
	 */
	private function row_message( string $file ): string {
		$to_version = '';
		$updates    = Hide_Blocked_Updates::unfiltered(
			static function () {
				return get_site_transient( 'update_plugins' );
			}
		);
		if ( is_object( $updates ) && isset( $updates->response ) && is_array( $updates->response ) && isset( $updates->response[ $file ] ) ) {
			$to_version = $this->offered_version( $updates->response[ $file ] );
		}

		$from_version = Functions::get_plugin_current_version( $file );

		return Vulnerability::security_update_message(
			$to_version,
			Vulnerability::fixed_issue_labels( 'plugin', $file, $from_version, $to_version )
		);
	}

	/**
	 * Sentence for this theme's red banner.
	 *
	 * @param string $stylesheet Theme stylesheet.
	 * @return string
	 */
	private function theme_message( string $stylesheet ): string {
		$to_version = '';
		$updates    = Hide_Blocked_Updates::unfiltered(
			static function () {
				return get_site_transient( 'update_themes' );
			}
		);
		if ( is_object( $updates ) && isset( $updates->response ) && is_array( $updates->response ) && isset( $updates->response[ $stylesheet ] ) ) {
			$to_version = $this->offered_version( $updates->response[ $stylesheet ] );
		}

		$from_version = Functions::get_theme_current_version( $stylesheet );

		return Vulnerability::security_update_message(
			$to_version,
			Vulnerability::fixed_issue_labels( 'theme', $stylesheet, $from_version, $to_version )
		);
	}

	/**
	 * Remember one row hook so a second screen pass does not print it twice.
	 *
	 * @param string   $key      Unique hook key.
	 * @param string   $hook     WordPress hook name.
	 * @param callable $callback Row renderer.
	 */
	private function hook_once( string $key, string $hook, callable $callback ): void {
		if ( isset( $this->hooked[ $key ] ) ) {
			return;
		}

		$this->hooked[ $key ] = true;
		add_action( $hook, $callback, self::ROW_PRIORITY, 2 );
	}

	/**
	 * Print one red banner row.
	 *
	 * @param string $slug         Row id slug.
	 * @param string $active_class Leading-space active class, or an empty string.
	 * @param int    $colspan      Table column count.
	 * @param string $message      Banner sentence.
	 * @param string $plugin_file  Plugin basename for data-plugin, or an empty string for a theme.
	 */
	private function echo_row( string $slug, string $active_class, int $colspan, string $message, string $plugin_file = '' ): void {
		echo '<tr class="plugin-update-tr' . esc_attr( $active_class ) . '" id="' . esc_attr( $slug . '-security-update' ) . '" data-slug="' . esc_attr( $slug ) . '"';
		if ( '' !== $plugin_file ) {
			echo ' data-plugin="' . esc_attr( $plugin_file ) . '"';
		}
		echo '>';
		echo '<td colspan="' . esc_attr( (string) $colspan ) . '" class="plugin-update colspanchange">';
		echo '<div class="update-message notice inline notice-error notice-alt"><p>';
		echo esc_html( $message );
		echo '</p></div></td></tr>';
	}

	/**
	 * Offered version from a plugin update item.
	 *
	 * @param mixed $item Update metadata.
	 * @return string
	 */
	private function offered_version( $item ): string {
		$version = '';
		if ( is_object( $item ) && isset( $item->new_version ) ) {
			$version = (string) $item->new_version;
		} elseif ( is_array( $item ) && isset( $item['new_version'] ) ) {
			$version = (string) $item['new_version'];
		}

		return function_exists( 'sanitize_text_field' ) ? sanitize_text_field( $version ) : $version;
	}

	/**
	 * Directory slug used for the row id.
	 *
	 * @param string $file Plugin basename.
	 * @return string
	 */
	private function row_slug( string $file ): string {
		$updates = Hide_Blocked_Updates::unfiltered(
			static function () {
				return get_site_transient( 'update_plugins' );
			}
		);

		$item = null;
		if ( is_object( $updates ) && isset( $updates->response ) && is_array( $updates->response ) && isset( $updates->response[ $file ] ) ) {
			$item = $updates->response[ $file ];
		}

		if ( is_object( $item ) && isset( $item->slug ) && is_string( $item->slug ) && '' !== $item->slug ) {
			return $item->slug;
		}

		$directory = dirname( $file );
		if ( '.' === $directory || '' === $directory ) {
			return basename( $file, '.php' );
		}

		return $directory;
	}

	/**
	 * Active-row class, including the leading space core uses.
	 *
	 * @param string $file Plugin basename.
	 * @return string ` active` or an empty string.
	 */
	private function active_class( string $file ): string {
		if ( function_exists( 'is_network_admin' ) && is_network_admin() ) {
			if ( function_exists( 'is_plugin_active_for_network' ) && is_plugin_active_for_network( $file ) ) {
				return ' active';
			}

			return '';
		}

		if ( function_exists( 'is_plugin_active' ) && is_plugin_active( $file ) ) {
			return ' active';
		}

		return '';
	}

	/**
	 * Column span for the plugins table.
	 *
	 * @return int
	 */
	private function column_count(): int {
		if ( ! function_exists( '_get_list_table' ) ) {
			return 1;
		}

		$table = _get_list_table( 'WP_Plugins_List_Table' );
		if ( ! is_object( $table ) || ! method_exists( $table, 'get_column_count' ) ) {
			return 1;
		}

		$count = $table->get_column_count();

		return is_int( $count ) && $count > 0 ? $count : 1;
	}

	/**
	 * Column span for the network themes table.
	 *
	 * @return int
	 */
	private function theme_column_count(): int {
		if ( ! function_exists( '_get_list_table' ) ) {
			return 1;
		}

		$table = _get_list_table( 'WP_MS_Themes_List_Table' );
		if ( ! is_object( $table ) || ! method_exists( $table, 'get_column_count' ) ) {
			return 1;
		}

		$count = $table->get_column_count();

		return is_int( $count ) && $count > 0 ? $count : 1;
	}
}
