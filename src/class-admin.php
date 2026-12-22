<?php
/**
 * Admin page, scripts and the media library button.
 *
 * @package Bili_Media_Offload
 */

namespace BiliPlugins\MediaOffload;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * The plugin's admin screen.
 */
class Admin {

	/**
	 * Slug of the settings page.
	 */
	const PAGE = 'bili-media-offload';

	/**
	 * Add the admin hooks.
	 *
	 * @return void
	 */
	public static function init(): void {
		add_action( 'admin_menu', array( self::class, 'register_menu' ) );
		add_action( 'admin_enqueue_scripts', array( self::class, 'enqueue_scripts' ) );
		add_filter( 'plugin_action_links_' . plugin_basename( BILIMO_PATH . 'bili-media-offload.php' ), array( self::class, 'add_settings_link' ) );
	}

	/**
	 * Add the page under Media, after Library and Add Media File.
	 *
	 * @return void
	 */
	public static function register_menu(): void {
		add_media_page(
			__( 'Bili Plugins Media Offload', 'bili-media-offload' ),
			__( 'Media Offload', 'bili-media-offload' ),
			Utils::CAPABILITY,
			self::PAGE,
			array( self::class, 'render_page' ),
			2
		);
	}

	/**
	 * Main page: the React app's container.
	 *
	 * @return void
	 */
	public static function render_page(): void {
		echo '<div class="wrap"><div id="bilimo-root" class="bilimo-ui"></div></div>';
	}

	/**
	 * Add a settings link to the plugin's row on the Plugins page.
	 *
	 * @param string[] $links Links.
	 * @return string[]
	 */
	public static function add_settings_link( array $links ): array {
		if ( current_user_can( Utils::CAPABILITY ) ) {
			array_unshift( $links, sprintf( '<a href="%s">%s</a>', esc_url( admin_url( 'upload.php?page=' . self::PAGE ) ), esc_html__( 'Settings', 'bili-media-offload' ) ) );
		}

		return $links;
	}

	/**
	 * Load the media library button on Media → Library, and the React app on the plugin's page.
	 *
	 * @param string $hook_suffix Current page.
	 * @return void
	 */
	public static function enqueue_scripts( string $hook_suffix ): void {
		if ( ! current_user_can( Utils::CAPABILITY ) ) {
			return;
		}
		if ( 'upload.php' === $hook_suffix ) {
			wp_enqueue_script( 'bilimo-admin', BILIMO_URL . 'assets/admin.js', array( 'wp-i18n' ), BILIMO_VERSION, true );
			wp_set_script_translations( 'bilimo-admin', 'bili-media-offload' );
			return;
		}
		if ( 'media_page_' . self::PAGE !== $hook_suffix ) {
			return;
		}

		$asset = require BILIMO_PATH . 'assets/plugin-ui.asset.php';
		wp_enqueue_style( 'bilimo-admin-ui', BILIMO_URL . 'assets/plugin-ui.css', array( 'wp-admin' ), $asset['version'] );
		wp_enqueue_script( 'bilimo-admin-ui', BILIMO_URL . 'assets/plugin-ui.js', $asset['dependencies'], $asset['version'], true );
		wp_set_script_translations( 'bilimo-admin-ui', 'bili-media-offload' );
		wp_localize_script(
			'bilimo-admin-ui',
			'bilimo',
			array(
				'settings'           => Offload::get_client_settings(),
				'offloadProviders'   => Offload::get_client_providers(),
				'offloadCredentials' => Offload::get_client_credentials(),
				'offloadUrlPreview'  => array(
					'keyPrefix'    => Offload::get_key_prefix(),
					'useYearMonth' => (bool) get_option( 'uploads_use_yearmonth_folders' ),
				),
			)
		);
	}

	/**
	 * Ask to deactivate Media Library Manager, which has the same features.
	 *
	 * @return void
	 */
	public static function render_conflict_notice(): void {
		if ( ! current_user_can( 'activate_plugins' ) ) {
			return;
		}

		printf(
			'<div class="notice notice-warning is-dismissible"><p>%s</p></div>',
			esc_html__( 'Bili Plugins Media Offload is not running because Media Library Manager is active. Deactivate Media Library Manager to use it.', 'bili-media-offload' )
		);
	}
}
