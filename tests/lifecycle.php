<?php
/**
 * Verify classic sideload and plugin deactivation, reactivation and uninstall.
 * Run only with an explicitly marked disposable WordPress site.
 */
if ( 'cli' !== PHP_SAPI || empty( $argv[1] ) || ! in_array( ( $argv[2] ?? '' ), array( 'keep', 'purge' ), true ) ) {
	exit( "Usage: php tests/lifecycle.php /path/to/disposable-wordpress keep|purge\n" );
}

$_SERVER['HTTP_HOST'] = 'localhost';
require rtrim( $argv[1], '/' ) . '/wp-load.php';
if ( ! defined( 'SWA_TEST_FIXTURE' ) || ! SWA_TEST_FIXTURE ) {
	exit( "This suite requires a disposable, explicitly marked WordPress fixture.\n" );
}
require_once ABSPATH . 'wp-admin/includes/plugin.php';
require_once ABSPATH . 'wp-admin/includes/file.php';
require_once ABSPATH . 'wp-admin/includes/media.php';
require_once ABSPATH . 'wp-admin/includes/image.php';

use StudioWeAre\MediaOptimizer\OriginalCleanup;
use StudioWeAre\MediaOptimizer\Processing;
use StudioWeAre\MediaOptimizer\Settings;

$plugin = 'swa-media-optimizer/swa-media-optimizer.php';
if ( ! is_plugin_active( $plugin ) ) {
	fwrite( STDERR, "Activate Media Optimizer before running the lifecycle test.\n" );
	exit( 1 );
}

update_option( Settings::OPTION, array_replace( Settings::defaults(), array( 'protect_weight' => false, 'delivery_keep_urls' => false ) ) );
$file = wp_tempnam( 'swa-lifecycle.jpg' );
imagejpeg( imagecreatetruecolor( 2500, 1300 ), $file, 92 );
$id = media_handle_sideload( array( 'name' => 'swa-lifecycle.jpg', 'tmp_name' => $file ), 0 );
if ( is_wp_error( $id ) ) {
	fwrite( STDERR, $id->get_error_message() );
	exit( 1 );
}

$purge = 'purge' === $argv[2];
add_action( 'shutdown', static function () use ( $id, $plugin, $purge ) {
	try {
		$source = trailingslashit( wp_get_upload_dir()['basedir'] ) . get_post_meta( $id, Processing::RECORD, true )['file'];
		$file = get_attached_file( $id );
		if ( ! is_file( $file ) || is_file( $source ) || 'image/webp' !== get_post_mime_type( $id ) ) {
			throw new RuntimeException( 'Classic import did not produce and validate the expected WebP.' );
		}
		echo "PASS Classic media_handle_sideload integration and shutdown cleanup\n";

		$options = array_replace( Settings::get(), array( 'limit' => 1600 ) );
		update_option( Settings::OPTION, $options );
		deactivate_plugins( $plugin );
		if ( is_plugin_active( $plugin ) || ! is_file( $file ) || ! wp_get_attachment_image_srcset( $id, 'medium' ) ) {
			throw new RuntimeException( 'Deactivation removed or changed the native media source.' );
		}
		activate_plugin( $plugin );
		if ( ! is_plugin_active( $plugin ) || $options !== Settings::get() ) {
			throw new RuntimeException( 'Reactivation failed or replaced the settings.' );
		}
		echo "PASS Plugin deactivation and reactivation preserve media and options\n";

		deactivate_plugins( $plugin );
		if ( $purge ) {
			update_option( Settings::OPTION, array_replace( $options, array( 'delete_plugin_data' => true ) ) );
			add_post_meta( $id, OriginalCleanup::JOURNAL, array( 'test' => true ) );
		}
		uninstall_plugin( $plugin );
		if ( ! is_file( $file ) || ! wp_get_attachment_metadata( $id ) ) {
			throw new RuntimeException( 'Uninstall affected the optimized media or its native metadata.' );
		}
		if ( $purge && ( get_option( Settings::OPTION ) || get_post_meta( $id, Processing::RECORD, true ) || get_post_meta( $id, OriginalCleanup::JOURNAL, true ) ) ) {
			throw new RuntimeException( 'Opt-in uninstall did not remove plugin-only data.' );
		}
		if ( ! $purge && ( $options !== Settings::get() || ! get_post_meta( $id, Processing::RECORD, true ) ) ) {
			throw new RuntimeException( 'Default uninstall did not retain plugin data.' );
		}
		echo $purge ? "PASS Opt-in uninstall removes only plugin data\n" : "PASS Default uninstall preserves plugin data and native media\n";
	} catch ( Throwable $error ) {
		fwrite( STDERR, 'FAIL ' . $error->getMessage() . "\n" );
		exit( 1 );
	} finally {
		activate_plugin( $plugin );
		update_option( Settings::OPTION, Settings::defaults() );
	}
}, 30 );
