<?php
/** Run against a disposable WordPress fixture with SWA_TEST_FIXTURE set to true. */
if ( 'cli' !== PHP_SAPI || empty( $argv[1] ) ) {
	exit( 2 );
}

require rtrim( $argv[1], '/' ) . '/wp-load.php';
if ( ! defined( 'SWA_TEST_FIXTURE' ) || ! SWA_TEST_FIXTURE ) {
	exit( 2 );
}

require_once ABSPATH . 'wp-admin/includes/file.php';
require_once ABSPATH . 'wp-admin/includes/media.php';
require_once ABSPATH . 'wp-admin/includes/image.php';
require_once WP_PLUGIN_DIR . '/swa-media-optimizer/src/DeliveryAudit.php';

use StudioWeAre\MediaOptimizer\Delivery;
use StudioWeAre\MediaOptimizer\DeliveryAudit;
use StudioWeAre\MediaOptimizer\DeliveryIndex;
use StudioWeAre\MediaOptimizer\ExistingMedia;
use StudioWeAre\MediaOptimizer\LocalImages;
use StudioWeAre\MediaOptimizer\MediaPolicy;
use StudioWeAre\MediaOptimizer\Processing;
use StudioWeAre\MediaOptimizer\Settings;

function check_delivery( bool $condition, string $message ): void {
	if ( ! $condition ) {
		throw new RuntimeException( $message );
	}
	echo "PASS $message\n";
}

function delivery_fixture( string $name ): int {
	$file = wp_tempnam( $name );
	$image = imagecreatetruecolor( 800, 600 );
	for ( $y = 0; $y < 600; $y += 8 ) {
		$color = imagecolorallocate( $image, $y % 255, ( $y * 3 ) % 255, ( $y * 7 ) % 255 );
		imagefilledrectangle( $image, 0, $y, 799, min( 599, $y + 7 ), $color );
	}
	imagejpeg( $image, $file );
	$id = media_handle_sideload( array( 'name' => $name, 'tmp_name' => $file ), 0 );
	if ( is_wp_error( $id ) ) {
		throw new RuntimeException( $id->get_error_message() );
	}
	return $id;
}

wp_set_current_user( (int) get_users( array( 'role' => 'administrator', 'number' => 1, 'fields' => 'ID' ) )[0] );
$settings = Settings::get();
$test_settings = array_replace( Settings::defaults(), array( 'enabled' => false, 'protect_weight' => false, 'delivery_purge' => false ) );
update_option( Settings::OPTION, $test_settings );
$_SERVER['REQUEST_URI'] = '/';
$index = new DeliveryIndex();
$delivery = new Delivery( $index );
$media = new ExistingMedia( new MediaPolicy() );
$tag = wp_generate_password( 8, false, false );
try {
	$id = delivery_fixture( "swa-delivery-$tag.jpg" );
	$before = wp_get_attachment_metadata( $id, true );
	$old = wp_get_attachment_url( $id );
	$old_path = wp_parse_url( $old, PHP_URL_PATH );
	$thumb = LocalImages::sibling( $before['file'], $before['sizes']['thumbnail']['file'] );
	$old_thumb = Delivery::upload_url( $thumb );
	check_delivery( 'optimized' === ( $media->run( $id, false )['status'] ?? '' ), 'Existing library optimized and indexed' );
	$new = wp_get_attachment_url( $id );
	$after = wp_get_attachment_metadata( $id, true );
	$target = LocalImages::sibling( $after['file'], $after['sizes']['thumbnail']['file'] );
	$new_thumb = Delivery::upload_url( $target );
	check_delivery( $new === $delivery->replace( $old, home_url() ) && $new_thumb === $delivery->replace( $old_thumb, home_url() ), 'Full and cropped sizes map to verified files' );
	$html = '<picture><source type="image/jpeg" srcset="' . $old_thumb . ' 150w, ' . $old . ' 800w"><img src="' . $old_path . '?v=2" data-lazy-src="' . $old . '"></picture>'
		. '<a href="' . $old . '"><div data-bg="' . $old . '" style="background:url(' . $old . ')"></div></a>'
		. '<style>.hero{background:url("' . $old . '")}</style>';
	$rendered = $delivery->block( $html );
	check_delivery( substr_count( $rendered, $new ) === 7 && str_contains( $rendered, $new_thumb ) && str_contains( $rendered, 'type="image/webp"' ) && str_contains( $rendered, '?v=2' ), 'Picture, srcset, lazy loading, lightbox, relative URL and CSS rewritten' );
	check_delivery( 'data:image/png;base64,AAA 1x, ' . $new . ' 2x' === Delivery::srcset( 'data:image/png;base64,AAA 1x, ' . $old . ' 2x', fn( $url ) => $delivery->replace( $url, home_url() ) ), 'Data URL commas and srcset descriptors preserved' );
	check_delivery( 'https://outside.example' . $old_path === $delivery->replace( 'https://outside.example' . $old_path, home_url() ), 'External references remain unchanged' );
	update_option( Settings::OPTION, array_replace( $test_settings, array( 'delivery_exclude_pages' => array( '/' ) ) ) );
	check_delivery( $html === $delivery->block( $html ), 'Page exclusion leaves markup intact' );
	update_option( Settings::OPTION, $test_settings );
	$index->remove( $id );
	$preview = $index->repair( $id, 'simulate' );
	check_delivery( $preview['changes'] > 0 && ! $index->lookup( $before['file'] ), 'Simulation proposes changes without updating the index' );
	$broken = $after;
	unset( $broken['sizes']['thumbnail'] );
	wp_update_attachment_metadata( $id, $broken );
	$result = $index->repair( $id, 'repair' );
	check_delivery( true === $result['metadata'] && $after === wp_get_attachment_metadata( $id, true ), 'Repair restores a missing cropped-size metadata entry' );
	check_delivery( 0 === $index->repair( $id, 'repair' )['changes'], 'Repair replay is idempotent' );
	$cursor = get_option( DeliveryIndex::CURSOR );
	$index->remove( $id );
	update_option( DeliveryIndex::CURSOR, $id - 1, false );
	$index->migrate();
	check_delivery( $index->lookup( $before['file'] )['target'] === $after['file'], 'Progressive migration rebuilds legacy journals without recompression' );
	if ( false !== $cursor ) {
		update_option( DeliveryIndex::CURSOR, $cursor, false );
	}

	$target_path = LocalImages::path( $target );
	rename( $target_path, $target_path . '.test-backup' );
	try {
		$fresh = new Delivery( new DeliveryIndex() );
		check_delivery( $old_thumb === $fresh->replace( $old_thumb, home_url() ), 'Missing optimized variant falls back to original URL' );
	} finally {
		rename( $target_path . '.test-backup', $target_path );
	}
	check_delivery( 'repaired' === $index->repair( $id, 'undo' )['status'] && ! $index->lookup( $before['file'] ), 'Reference undo preserves both files and disables mapping' );
	$index->repair( $id, 'repair' );
	check_delivery( 'restored' === ( $media->run( $id, true )['status'] ?? '' ) && $old === wp_get_attachment_url( $id ), 'Independent file restoration still works' );

	update_option( Settings::OPTION, array_replace( $test_settings, array( 'format' => 'avif', 'enabled' => true ) ) );
	$avif = delivery_fixture( "swa-avif-$tag.jpg" );
	do_action( 'shutdown' );
	$upload = get_post_meta( $avif, Processing::RECORD, true );
	check_delivery( 'image/avif' === get_post_mime_type( $avif ) && is_file( LocalImages::path( $upload['file'] ) ?: '' ), 'New upload is AVIF with its historical URL available by default' );
	check_delivery( 'image/avif' === $index->lookup( $upload['file'] )['mime'], 'New AVIF upload indexed automatically' );

	update_option( Settings::OPTION, $test_settings );
	$audit = new DeliveryAudit( $index );
	$png = imagecreatetruecolor( 5, 5 );
	ob_start();
	imagepng( $png );
	$png_bytes = ob_get_clean();
	$probe = home_url( '/wp-content/uploads/swa-probe.webp' );
	$webp = file_get_contents( LocalImages::path( $target ) );
	$calls = array();
	add_filter( 'pre_http_request', static function ( $preempt, $args, $url ) use ( &$calls, $probe, $png_bytes, $webp ) {
		$calls[] = array( $url, $args['headers']['Accept'], $args['redirection'] );
		if ( str_contains( $url, '/redirect' ) ) {
			return array( 'response' => array( 'code' => 302 ), 'headers' => array( 'location' => 'https://outside.example/img.webp' ), 'body' => '' );
		}
		$body = str_contains( $url, 'wrong' ) ? $png_bytes : $webp;
		return array( 'response' => array( 'code' => 206 ), 'headers' => array(
			'content-type' => 'image/webp', 'content-range' => 'bytes 0-' . ( strlen( $body ) - 1 ) . '/' . strlen( $body ), 'vary' => 'Accept',
		), 'body' => $body );
	}, 10, 3 );
	$result = $audit->image( $probe, home_url(), 'img[src]' );
	check_delivery( 'delivered' === $result['status'] && 'image/webp' === $result['signature'] && $result['sample_bytes'] === strlen( $webp ) && str_contains( $calls[0][1], 'image/avif' ), 'HTTP probe checks Accept, MIME, actual signature and received bytes' );
	check_delivery( 'mismatch' === $audit->image( $probe . '?wrong', home_url(), 'img[src]' )['status'], 'WebP extension and header cannot hide PNG bytes' );
	check_delivery( 'unknown' === $audit->image( home_url( '/redirect.webp' ), home_url(), 'img[src]' )['status'] && 3 === count( $calls ), 'Redirect to another origin is rejected before fetching it' );

	// Emit URLs for optional local HTTP checks of the CSS route and real media MIME.
	$css_file = trailingslashit( wp_get_upload_dir()['basedir'] ) . 'elementor/css/post-100.css';
	wp_mkdir_p( dirname( $css_file ) );
	file_put_contents( $css_file, '.fixture{background-image:url("' . Delivery::upload_url( $upload['file'] ) . '")}' );
	do_action( 'elementor/loaded' );
	$slides_json = '{"background_slideshow_gallery":[{"id":123,"url":"' . Delivery::upload_url( $upload['file'] ) . '"}],"custom":{"x":true}}';
	$markup = '<div data-settings="' . esc_attr( $slides_json ) . '"></div>';
	$processed = new WP_HTML_Tag_Processor( $delivery->block( $markup ) );
	$processed->next_tag();
	$slides = json_decode( $processed->get_attribute( 'data-settings' ) );
	check_delivery( wp_get_attachment_url( $avif ) === $slides->background_slideshow_gallery[0]->url && true === $slides->custom->x, 'Elementor slideshow URLs are updated in rendered JSON and other values remain intact' );

	$href = Delivery::upload_url( 'elementor/css/post-100.css' );
	check_delivery( str_contains( $delivery->block( '<link rel="stylesheet" href="' . $href . '">' ), 'swa_delivery_css=' ), 'Generated Elementor stylesheet with a verified match is routed through delivery' );
	$purges = 0;
	add_action( 'swa_media_optimizer_purge_delivery_caches', static function () use ( &$purges ): void {
		++$purges;
	} );
	update_option( Settings::OPTION, array_replace( $test_settings, array( 'delivery_purge' => true ) ) );
	StudioWeAre\MediaOptimizer\DeliveryCache::queue( $id, true );
	StudioWeAre\MediaOptimizer\DeliveryCache::queue( $avif, true );
	check_delivery( 0 === $purges && (bool) wp_next_scheduled( StudioWeAre\MediaOptimizer\DeliveryCache::EVENT ), 'Batch invalidation is deferred across media operations' );
	StudioWeAre\MediaOptimizer\DeliveryCache::flush();
	check_delivery( 1 === $purges && ! wp_next_scheduled( StudioWeAre\MediaOptimizer\DeliveryCache::EVENT ), 'Grouped invalidation clears the scheduled fallback' );
	echo 'AVIF_URL=', wp_get_attachment_url( $avif ), "\n";
} finally {
	update_option( Settings::OPTION, $settings );
}
