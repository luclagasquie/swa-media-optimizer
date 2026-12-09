<?php
/**
 * Plugin Name: Studio We Are – Media Optimizer
 * Description: Optimize new uploads and existing media in WordPress. Développé par Luc Lagasquie — Studio We Are
 * Version: 1.2.0
 * Requires at least: 6.9
 * Requires PHP: 8.1
 * Author: Luc Lagasquie — Studio We Are
 * Author URI: https://we-are.fr/
 * Update URI: https://github.com/luclagasquie/swa-media-optimizer
 * Text Domain: swa-media-optimizer
 * Domain Path: /languages
 */

namespace StudioWeAre\MediaOptimizer;

defined( 'ABSPATH' ) || exit;

const VERSION = '1.2.0';

require_once __DIR__ . '/src/GitHubUpdates.php';
require_once __DIR__ . '/src/Settings.php';
require_once __DIR__ . '/src/MediaPolicy.php';
require_once __DIR__ . '/src/LocalImages.php';
require_once __DIR__ . '/src/OriginalCleanup.php';
require_once __DIR__ . '/src/Processing.php';
require_once __DIR__ . '/src/ExistingMedia.php';

register_activation_hook( __FILE__, array( Settings::class, 'install' ) );
$github_updates = new GitHubUpdates( plugin_basename( __FILE__ ) );
add_filter( 'update_plugins_github.com', array( $github_updates, 'check' ), 10, 3 );
add_filter( 'plugins_api', array( $github_updates, 'details' ), 10, 3 );

add_action( 'init', static function (): void {
	load_plugin_textdomain( 'swa-media-optimizer', false, dirname( plugin_basename( __FILE__ ) ) . '/languages' );
} );

$policy = new MediaPolicy();
( new Processing( $policy ) )->register();
$existing_media = new ExistingMedia( $policy );
add_filter( 'wp_content_img_tag', array( $existing_media, 'content_image' ), 10, 3 );

if ( is_admin() ) {
	require_once __DIR__ . '/src/MediaActions.php';
	require_once __DIR__ . '/src/Admin.php';

	$media_actions = new MediaActions( __FILE__, $existing_media );
	$media_actions->register();
	( new Admin( __FILE__, $media_actions ) )->register();
}
