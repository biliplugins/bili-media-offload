<?php
/**
 * Plugin Name:       Bili Media Offload
 * Plugin URI:        https://www.medialibrarymanager.com/
 * Description:       Offload media to Amazon S3 or Cloudflare R2 and serve it from there. Bring your files back any time.
 * Version:           1.0.0
 * Requires at least: 6.6
 * Requires PHP:      7.4
 * Author:            Bili Plugins
 * Author URI:        https://biliplugins.com/
 * License:           GPLv2 or later
 * License URI:       https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:       bili-media-offload
 *
 * @package Bili_Media_Offload
 */

namespace BiliPlugins\MediaOffload;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

define( 'BILIMO_VERSION', '1.0.0' );
define( 'BILIMO_PATH', plugin_dir_path( __FILE__ ) );
define( 'BILIMO_URL', plugin_dir_url( __FILE__ ) );

require_once BILIMO_PATH . 'vendor/autoload.php';
require_once BILIMO_PATH . 'vendor/woocommerce/action-scheduler/action-scheduler.php';

register_deactivation_hook( __FILE__, array( Offload::class, 'deactivate' ) );

add_action(
	'plugins_loaded',
	static function () {
		// Media Library Manager has the same features, so only a notice is shown while it is active.
		if ( defined( 'BLP_MLM_VERSION' ) ) {
			add_action( 'admin_notices', array( Admin::class, 'render_conflict_notice' ) );
			return;
		}

		Offload::init();
		Admin::init();
	}
);
