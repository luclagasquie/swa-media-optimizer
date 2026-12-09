<?php
/**
 * Plugin Name: Studio We Are – Media Optimizer
 * Description: Optimize new uploads and existing media in WordPress. Développé par Luc Lagasquie — Studio We Are
 * Version: 1.3.0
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

const VERSION = '1.3.0';

require_once __DIR__ . '/src/GitHubUpdates.php';
require_once __DIR__ . '/src/Settings.php';
require_once __DIR__ . '/src/MediaPolicy.php';
require_once __DIR__ . '/src/LocalImages.php';
require_once __DIR__ . '/src/OriginalCleanup.php';
require_once __DIR__ . '/src/Processing.php';
require_once __DIR__ . '/src/ExistingMedia.php';

require_once __DIR__ . '/src/DeliveryIndex.php';
require_once __DIR__ . '/src/Delivery.php';
require_once __DIR__ . '/src/DeliveryCache.php';

register_activation_hook( __FILE__, array( Settings::class, 'install' ) );
register_activation_hook( __FILE__, array( DeliveryIndex::class, 'install' ) );
register_deactivation_hook( __FILE__, static function (): void {
	wp_clear_scheduled_hook( DeliveryIndex::MIGRATE );
	wp_clear_scheduled_hook( DeliveryCache::EVENT );
	DeliveryCache::flush();
} );
$github_updates = new GitHubUpdates( plugin_basename( __FILE__ ) );
add_filter( 'update_plugins_github.com', array( $github_updates, 'check' ), 10, 3 );
add_filter( 'plugins_api', array( $github_updates, 'details' ), 10, 3 );

add_action( 'init', static function (): void {
	load_plugin_textdomain( 'swa-media-optimizer', false, dirname( plugin_basename( __FILE__ ) ) . '/languages' );
} );

$policy = new MediaPolicy();
( new Processing( $policy ) )->register();
$existing_media = new ExistingMedia( $policy );
$index = new DeliveryIndex();
( new Delivery( $index ) )->register();
DeliveryCache::register();
add_action( 'init', array( DeliveryIndex::class, 'install' ), 5 );
add_action( 'init', array( DeliveryIndex::class, 'enqueue' ), 6 );
add_action( DeliveryIndex::MIGRATE, array( $index, 'migrate' ) );
add_action( 'delete_attachment', array( $index, 'remove' ) );
add_action( 'swa_media_optimizer_upload_finished', static function ( int $id ) use ( $index ): void {
	if ( Settings::get()['delivery_auto'] ) {
		$index->repair( $id, 'auto' );
	}
	DeliveryCache::queue( $id );
} );

add_action( 'swa_media_optimizer_revision_finished', static function ( int $id, string $status, bool $batch ) use ( $index ): void {
	if ( 'restored' === $status ) {
		$index->remove( $id );
	} elseif ( Settings::get()['delivery_auto'] ) {
		$result = $index->repair( $id, 'auto' );
		if ( is_wp_error( $result ) ) {
			DeliveryCache::log( 'index-error: ' . $id );
		}
	}
	DeliveryCache::queue( $id, $batch );
}, 10, 3 );
if ( is_admin() ) {
	require_once __DIR__ . '/src/MediaActions.php';
	require_once __DIR__ . '/src/Admin.php';
	require_once __DIR__ . '/src/DeliveryAudit.php';
	require_once __DIR__ . '/src/DeliveryAdmin.php';

	$media_actions = new MediaActions( __FILE__, $existing_media, $index );
	$media_actions->register();
	$delivery_admin = new DeliveryAdmin( __FILE__, new DeliveryAudit( $index ) );
	$delivery_admin->register();
	( new Admin( __FILE__, $media_actions, $delivery_admin ) )->register();
}
