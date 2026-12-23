<?php
/**
 * Translation auto-update filter and pending language packs.
 *
 * @package updatebee
 */

namespace UpdateBee\Updates;

// Exit if accessed directly.
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

use UpdateBee\Emails\Available_Updates;
use UpdateBee\Functions;

/**
 * Enforce per-locale translation auto-update settings.
 */
class Translations {

	/**
	 * Translations instance.
	 *
	 * @var Translations|null
	 */
	private static $instance = null;

	/**
	 * Return a class instance.
	 *
	 * @return Translations
	 */
	public static function get_instance(): Translations {
		if ( null === self::$instance ) {
			self::$instance = new self();
		}

		return self::$instance;
	}

	/**
	 * Class constructor.
	 */
	private function __construct() {
		add_filter( 'auto_update_translation', array( $this, 'maybe_auto_update_translation' ), Functions::get_highest_priority( 10 ), 2 );
	}

	/**
	 * Maybe allow auto-updates for a translation locale.
	 *
	 * WordPress 7.2 sets $update to false for a deferred pack before this filter runs.
	 * A false decision stays false so deferral is not undone.
	 *
	 * @param bool   $update Whether to update the translation.
	 * @param object $item   Translation update item.
	 * @return bool True to update, false to skip.
	 */
	public function maybe_auto_update_translation( $update, $item ): bool {
		if ( ! $update ) {
			return false;
		}

		if ( Halt::is_active() ) {
			return false;
		}

		if ( self::is_deferred( $item ) ) {
			return false;
		}

		$locale = '';
		if ( is_object( $item ) && isset( $item->language ) ) {
			$locale = (string) $item->language;
		}

		if ( '' === $locale ) {
			return false;
		}

		return (bool) Functions::auto_updates_enabled( $locale, 'translation' );
	}

	/**
	 * Pending language packs from the core, plugin, and theme transients.
	 *
	 * Blocked locales stay in this list so Upcoming can omit them after reading
	 * the stored offers. Halted offers are also kept.
	 *
	 * @return array<int, array<string, mixed>> Normalized packs.
	 */
	public static function pending_packs(): array {
		$packs = Hide_Blocked_Updates::unfiltered(
			static function () {
				return self::packs_from_transients();
			}
		);

		return is_array( $packs ) ? $packs : array();
	}

	/**
	 * One pending pack matching type, slug, language, and version.
	 *
	 * @param string $type     core, plugin, or theme.
	 * @param string $slug     Plugin or theme slug, or default for core.
	 * @param string $language Locale.
	 * @param string $version  Offered pack version.
	 * @return array<string, mixed>|null Pack, or null when it is not pending.
	 */
	public static function find_pending_pack( string $type, string $slug, string $language, string $version ): ?array {
		foreach ( self::pending_packs() as $pack ) {
			if ( ( $pack['type'] ?? '' ) === $type && ( $pack['slug'] ?? '' ) === $slug && ( $pack['language'] ?? '' ) === $language && ( $pack['version'] ?? '' ) === $version ) {
				return $pack;
			}
		}

		return null;
	}

	/**
	 * Stable Upcoming id for one pack.
	 *
	 * @param array<string, mixed> $pack Normalized pack.
	 * @return string type|slug|language.
	 */
	public static function pack_key( array $pack ): string {
		$type     = isset( $pack['type'] ) ? (string) $pack['type'] : '';
		$slug     = isset( $pack['slug'] ) ? (string) $pack['slug'] : '';
		$language = isset( $pack['language'] ) ? (string) $pack['language'] : '';

		return $type . '|' . $slug . '|' . $language;
	}

	/**
	 * Display name for one pack.
	 *
	 * @param array<string, mixed> $pack Normalized pack.
	 * @return string Name and locale.
	 */
	public static function display_name( array $pack ): string {
		return Available_Updates::translation_display_name( $pack );
	}

	/**
	 * Whether WordPress 7.2 deferral helpers are available.
	 *
	 * @return bool True when a pack can be deferred.
	 */
	public static function can_defer(): bool {
		return function_exists( 'wp_get_translation_update_id' )
			&& function_exists( 'wp_get_deferred_translation_updates' )
			&& function_exists( 'wp_set_deferred_translation_updates' )
			&& function_exists( 'wp_is_translation_update_deferred' );
	}

	/**
	 * Whether this pack is deferred on WordPress 7.2.
	 *
	 * @param array<string, mixed>|object $pack Pack offer.
	 * @return bool True when background updates should skip it.
	 */
	public static function is_deferred( $pack ): bool {
		if ( ! self::can_defer() ) {
			return false;
		}

		return (bool) wp_is_translation_update_deferred( $pack );
	}

	/**
	 * Defer or restore one pending pack.
	 *
	 * Other deferred packs stay deferred. A missing pack is not stored.
	 *
	 * @param array<string, mixed> $pack     Normalized pack.
	 * @param bool                 $deferred True to defer, false to include again.
	 * @return bool True when the stored deferral list was written.
	 */
	public static function set_deferred( array $pack, bool $deferred ): bool {
		if ( ! self::can_defer() ) {
			return false;
		}

		$current = wp_get_deferred_translation_updates();
		if ( ! is_array( $current ) ) {
			$current = array();
		}

		$id = wp_get_translation_update_id( $pack );
		if ( $deferred ) {
			$current[ $id ] = array(
				'type'     => isset( $pack['type'] ) ? (string) $pack['type'] : '',
				'slug'     => isset( $pack['slug'] ) ? (string) $pack['slug'] : '',
				'language' => isset( $pack['language'] ) ? (string) $pack['language'] : '',
				'version'  => isset( $pack['version'] ) ? (string) $pack['version'] : '',
			);
		} else {
			unset( $current[ $id ] );
		}

		wp_set_deferred_translation_updates( $current );

		return true;
	}

	/**
	 * Packs the post-run translation fallback may install.
	 *
	 * Deferred packs and locales the site policy would not auto-update stay pending.
	 *
	 * @param array<int, mixed> $updates Translation update objects.
	 * @return array<int, object> Packs that may install.
	 */
	public static function packs_for_automatic_fallback( array $updates ): array {
		if ( Halt::is_active() ) {
			return array();
		}

		$kept = array();
		foreach ( $updates as $update ) {
			if ( is_array( $update ) ) {
				$update = (object) $update;
			}

			if ( ! is_object( $update ) ) {
				continue;
			}

			if ( self::is_deferred( $update ) ) {
				continue;
			}

			$locale = isset( $update->language ) ? (string) $update->language : '';
			if ( '' === $locale || ! Functions::auto_updates_enabled( $locale, 'translation' ) ) {
				continue;
			}

			$kept[] = $update;
		}

		return $kept;
	}

	/**
	 * Nonce action for installing one pack.
	 *
	 * @param array<string, mixed> $pack Normalized pack.
	 * @return string Nonce action.
	 */
	public static function update_nonce_action( array $pack ): string {
		return 'updatebee-translation-update-' . self::nonce_suffix( $pack );
	}

	/**
	 * Nonce action for deferring one pack.
	 *
	 * @param array<string, mixed> $pack Normalized pack.
	 * @return string Nonce action.
	 */
	public static function defer_nonce_action( array $pack ): string {
		return 'updatebee-translation-defer-' . self::nonce_suffix( $pack );
	}

	/**
	 * Read pending packs from the stored update transients.
	 *
	 * @return array<int, array<string, mixed>> Normalized packs.
	 */
	private static function packs_from_transients(): array {
		$merged = array();

		foreach ( array( 'update_core', 'update_plugins', 'update_themes' ) as $transient ) {
			$updates = get_site_transient( $transient );
			if ( ! is_object( $updates ) || empty( $updates->translations ) || ! is_array( $updates->translations ) ) {
				continue;
			}

			foreach ( $updates->translations as $translation ) {
				$pack = self::normalize_pack( $translation );
				if ( null === $pack ) {
					continue;
				}

				$merged[ self::pack_key( $pack ) ] = $pack;
			}
		}

		return array_values( $merged );
	}

	/**
	 * Normalize one translation offer.
	 *
	 * @param mixed $translation Raw translation offer.
	 * @return array<string, mixed>|null Pack, or null when it cannot be listed.
	 */
	private static function normalize_pack( $translation ): ?array {
		if ( is_object( $translation ) ) {
			$translation = get_object_vars( $translation );
		}

		if ( ! is_array( $translation ) ) {
			return null;
		}

		$type     = isset( $translation['type'] ) ? sanitize_text_field( (string) $translation['type'] ) : '';
		$slug     = isset( $translation['slug'] ) ? sanitize_text_field( (string) $translation['slug'] ) : '';
		$language = isset( $translation['language'] ) ? sanitize_text_field( (string) $translation['language'] ) : '';
		$version  = isset( $translation['version'] ) ? sanitize_text_field( (string) $translation['version'] ) : '';
		$package  = isset( $translation['package'] ) && is_string( $translation['package'] ) ? $translation['package'] : '';

		if ( '' === $language || '' === $version ) {
			return null;
		}

		if ( '' === $type ) {
			$type = 'core';
		}

		if ( '' === $slug ) {
			$slug = 'core' === $type ? 'default' : '';
		}

		if ( '' === $slug ) {
			return null;
		}

		return array(
			'type'        => $type,
			'slug'        => $slug,
			'language'    => $language,
			'version'     => $version,
			'new_version' => $version,
			'package'     => $package,
			'has_package' => '' !== $package,
			'autoupdate'  => ! empty( $translation['autoupdate'] ),
		);
	}

	/**
	 * Nonce suffix for one pack version.
	 *
	 * @param array<string, mixed> $pack Normalized pack.
	 * @return string Suffix.
	 */
	private static function nonce_suffix( array $pack ): string {
		return self::pack_key( $pack ) . '|' . ( isset( $pack['version'] ) ? (string) $pack['version'] : '' );
	}
}
