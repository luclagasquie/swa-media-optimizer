<?php
/**
 * Plugin Name: Studio We Are – Media Optimizer
 * Description: Optimize newly uploaded images with WordPress. Développé par Luc Lagasquie — Studio We Are
 * Version: 1.0.0
 * Requires at least: 6.9
 * Requires PHP: 8.1
 * Author: Luc Lagasquie — Studio We Are
 * Author URI: https://we-are.fr/
 * Text Domain: swa-media-optimizer
 * Domain Path: /languages
 */

namespace StudioWeAre\MediaOptimizer;

defined( 'ABSPATH' ) || exit;

const VERSION = '1.0.0';

require_once __DIR__ . '/src/Settings.php';
require_once __DIR__ . '/src/MediaPolicy.php';
require_once __DIR__ . '/src/LocalImages.php';
require_once __DIR__ . '/src/OriginalCleanup.php';
require_once __DIR__ . '/src/Processing.php';

register_activation_hook( __FILE__, array( Settings::class, 'install' ) );

add_action( 'init', static function (): void {
	load_plugin_textdomain( 'swa-media-optimizer', false, dirname( plugin_basename( __FILE__ ) ) . '/languages' );
} );

( new Processing( new MediaPolicy() ) )->register();

if ( is_admin() ) {
	require_once __DIR__ . '/src/Admin.php';
	( new Admin( __FILE__ ) )->register();
}
