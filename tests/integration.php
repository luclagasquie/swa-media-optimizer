<?php
/**
 * Run with a disposable WordPress site: php tests/integration.php /path/to/wordpress
 * The fixture's wp-config.php must explicitly define SWA_TEST_FIXTURE as true.
 */

if ( 'cli' !== PHP_SAPI || empty( $argv[1] ) ) {
	exit( "Usage: php tests/integration.php /path/to/disposable-wordpress\n" );
}

$_SERVER['HTTP_HOST'] = 'localhost';
require rtrim( $argv[1], '/' ) . '/wp-load.php';
if ( ! defined( 'SWA_TEST_FIXTURE' ) || ! SWA_TEST_FIXTURE ) {
	exit( "This suite requires a disposable, explicitly marked WordPress fixture.\n" );
}

require_once ABSPATH . 'wp-admin/includes/file.php';
require_once ABSPATH . 'wp-admin/includes/image.php';
require_once ABSPATH . 'wp-admin/includes/media.php';
require_once ABSPATH . 'wp-admin/includes/plugin.php';

use StudioWeAre\MediaOptimizer\ExistingMedia;
use StudioWeAre\MediaOptimizer\MediaPolicy;
use StudioWeAre\MediaOptimizer\OriginalCleanup;
use StudioWeAre\MediaOptimizer\Processing;
use StudioWeAre\MediaOptimizer\Settings;

function verify( bool $condition, string $message ): void {
	if ( ! $condition ) {
		throw new RuntimeException( $message );
	}
}

function scenario( string $name, callable $test ): void {
	global $failed;
	$selected = getenv( 'SWA_TEST_SCENARIO' );
	if ( $selected && ! str_contains( $name, $selected ) ) {
		return;
	}
	try {
		update_option( Settings::OPTION, array_replace( Settings::defaults(), array( 'delivery_keep_urls' => false ) ) );
		$test();
		echo "PASS $name\n";
	} catch ( Throwable $error ) {
		++$failed;
		echo "FAIL $name — ", $error->getMessage(), "\n";
	} finally {
		update_option( Settings::OPTION, Settings::defaults() );
	}
}

function fixture( int $width, int $height, string $format, bool $alpha = false, int $quality = 91 ): string {
	$image = imagecreatetruecolor( $width, $height );
	if ( $alpha ) {
		imagealphablending( $image, false );
		imagesavealpha( $image, true );
		imagefill( $image, 0, 0, imagecolorallocatealpha( $image, 1, 200, 125, 127 ) );
		imageellipse( $image, (int) ( $width / 2 ), (int) ( $height / 2 ), (int) ( $width / 2 ), (int) ( $height / 2 ), imagecolorallocate( $image, 20, 200, 130 ) );
	} else {
		for ( $y = 0; $y < $height; $y += 8 ) {
			$color = imagecolorallocate( $image, $y % 255, ( $y * 3 ) % 255, ( $y * 7 ) % 255 );
			imagefilledrectangle( $image, 0, $y, $width - 1, min( $height - 1, $y + 7 ), $color );
		}
	}
	ob_start();
	match ( $format ) {
		'png' => imagepng( $image ),
		'webp' => imagewebp( $image, null, $quality ),
		default => imagejpeg( $image, null, $quality ),
	};
	return ob_get_clean();
}

function rest_upload( string $route, string $name, string $bytes, string $mime, array $params = array() ): WP_REST_Response {
	$request = new WP_REST_Request( 'POST', $route );
	$request->set_header( 'Content-Type', $mime );
	$request->set_header( 'Content-Disposition', 'attachment; filename="' . $name . '"' );
	$request->set_body( $bytes );
	$request->set_query_params( $params );
	return rest_do_request( $request );
}

function upload( string $name, string $bytes, string $mime, bool $client = false ): array {
	$response = rest_upload( '/wp/v2/media', $name, $bytes, $mime, $client ? array( 'generate_sub_sizes' => false, 'convert_format' => false ) : array() );
	verify( 201 === $response->get_status(), wp_json_encode( $response->get_data() ) );
	return $response->get_data();
}

function finalize( int $id, array $variants ): WP_REST_Response {
	$request = new WP_REST_Request( 'POST', "/wp/v2/media/$id/finalize" );
	$request->set_body_params( array( 'sub_sizes' => $variants ) );
	return rest_do_request( $request );
}

function sideload( int $id, string $name, string $bytes, string $size ): array {
	$response = rest_upload( "/wp/v2/media/$id/sideload", $name, $bytes, 'image/webp', array( 'image_size' => $size, 'convert_format' => false ) );
	verify( 200 === $response->get_status(), wp_json_encode( $response->get_data() ) );
	return $response->get_data();
}

function check_main( array $response, int $width, int $height, string $mime ): int {
	$id = $response['id'];
	$path = get_attached_file( $id, true );
	$metadata = wp_get_attachment_metadata( $id );
	verify( is_file( $path ), 'Missing main file' );
	verify( get_post_mime_type( $id ) === $mime && $response['mime_type'] === $mime, 'Unexpected stored or REST MIME: ' . get_post_mime_type( $id ) . ' / ' . $response['mime_type'] );
	$image = wp_getimagesize( $path );
	verify( $image[0] === $width && $image[1] === $height && $image['mime'] === $mime, 'Unexpected image ' . wp_json_encode( $image ) );
	verify( (int) $metadata['width'] === $width && (int) $metadata['height'] === $height, 'Incorrect dimensions in attachment metadata' );
	verify( false !== wp_get_attachment_image_src( $id, 'full' ), 'Could not render main source' );
	return $id;
}

function source_exists( int $id ): bool {
	$record = get_post_meta( $id, Processing::RECORD, true );
	return is_array( $record ) && file_exists( trailingslashit( wp_get_upload_dir()['basedir'] ) . $record['file'] );
}

function client_supported(): void {
	if ( ! function_exists( 'wp_is_client_side_media_processing_enabled' ) ) {
		throw new LogicException( 'Client routes require at least WordPress 7.1' );
	}
}

verify( is_plugin_active( 'swa-media-optimizer/swa-media-optimizer.php' ), 'Activate the plugin first' );
wp_set_current_user( (int) get_users( array( 'role' => 'administrator', 'number' => 1, 'fields' => 'ID' ) )[0] );
$prefix = 'swa-test-' . strtolower( wp_generate_password( 6, false, false ) );
$failed = 0;
echo 'WordPress ', get_bloginfo( 'version' ), ' | PHP ', PHP_VERSION, "\n";

scenario( 'Default options and plugin attribution', static function () {
	verify( 1920 === Settings::get()['limit'] && ! Settings::get()['keep_original'], 'Incorrect defaults' );
	$data = get_plugin_data( WP_PLUGIN_DIR . '/swa-media-optimizer/swa-media-optimizer.php', false, false );
	verify( 'Luc Lagasquie — Studio We Are' === $data['Author'], 'Invalid author field' );
	verify( str_contains( $data['Description'], 'Développé par Luc Lagasquie — Studio We Are' ), 'Missing credit' );
} );

scenario( 'REST CSS endpoint with a Closure callback', static function () {
	$css = '.example { color: red; }';
	rest_get_server();
	register_rest_route(
		'swa-test/v1',
		'/css',
		array(
			'methods'             => 'GET',
			'callback'            => static fn() => new WP_REST_Response( $css, 200, array( 'Content-Type' => 'text/css' ) ),
			'permission_callback' => '__return_true',
		)
	);

	$response = rest_do_request( new WP_REST_Request( 'GET', '/swa-test/v1/css' ) );
	verify( 200 === $response->get_status() && $css === $response->get_data(), 'Unrelated REST CSS response changed' );
} );

foreach ( array( array( 6000, 4000, 1920, 1280 ), array( 4000, 6000, 1280, 1920 ), array( 1200, 800, 1200, 800 ) ) as $dimensions ) {
	list( $width, $height, $expected_width, $expected_height ) = $dimensions;
	scenario( "JPEG {$width}x{$height}, WebP and original removal", static function () use ( $prefix, $width, $height, $expected_width, $expected_height ) {
		$settings = Settings::get();
		$settings['protect_weight'] = false;
		update_option( Settings::OPTION, $settings );
		$id = check_main( upload( "$prefix-$width.jpg", fixture( $width, $height, 'jpeg' ), 'image/jpeg' ), $expected_width, $expected_height, 'image/webp' );
		verify( ! source_exists( $id ), 'Replaced original still present' );
		$meta = wp_get_attachment_metadata( $id );
		verify( ! isset( $meta['original_image'] ) && ! empty( $meta['sizes'] ), 'Metadata was not cleaned or sizes are missing' );
		verify( false !== wp_get_attachment_image_srcset( $id, 'medium' ), 'Expected native srcset' );
		wp_update_image_subsizes( $id );
		verify( is_file( wp_get_original_image_path( $id ) ), 'Optimized main should work as the regeneration source' );
	} );
}

foreach ( array( true, false ) as $alpha ) {
	scenario( $alpha ? 'Transparent PNG → WebP alpha' : 'Opaque PNG → WebP', static function () use ( $prefix, $alpha ) {
		update_option( Settings::OPTION, array_replace( Settings::get(), array( 'protect_weight' => false ) ) );
		$id = check_main( upload( "$prefix-alpha-" . (int) $alpha . '.png', fixture( 300, 240, 'png', $alpha ), 'image/png' ), 300, 240, 'image/webp' );
		$image = imagecreatefromwebp( get_attached_file( $id ) );
		verify( (bool) ( imagecolorat( $image, 0, 0 ) >> 24 ) === $alpha, 'Unexpected transparency' );
	} );
}

scenario( 'Existing WebP retains format and original bytes at small sizes', static function () use ( $prefix ) {
	$bytes = fixture( 340, 210, 'webp' );
	$id = check_main( upload( "$prefix-existing.webp", $bytes, 'image/webp' ), 340, 210, 'image/webp' );
	verify( $bytes === file_get_contents( get_attached_file( $id ) ), 'WebP was re-encoded' );
} );

scenario( 'Keep originals, duplicate names and separate attachments', static function () use ( $prefix ) {
	update_option( Settings::OPTION, array_replace( Settings::get(), array( 'keep_original' => true, 'protect_weight' => false ) ) );
	$data = fixture( 1300, 901, 'jpeg' );
	$first = upload( "$prefix-repeat.jpg", $data, 'image/jpeg' );
	$second = upload( "$prefix-repeat.jpg", $data, 'image/jpeg' );
	verify( $first['id'] !== $second['id'] && $first['source_url'] !== $second['source_url'], 'Upload names collided' );
	verify( source_exists( $first['id'] ) && source_exists( $second['id'] ), 'Originals must remain' );
} );

scenario( 'Size exclusions and original format', static function () use ( $prefix ) {
	$bytes = fixture( 1000, 800, 'jpeg' );
	update_option( Settings::OPTION, array_replace( Settings::get(), array( 'limit' => 500, 'minimum_kb' => 10000 ) ) );
	$id = check_main( upload( "$prefix-minimum.jpg", $bytes, 'image/jpeg' ), 1000, 800, 'image/jpeg' );
	verify( get_attached_file( $id ) && $bytes === file_get_contents( get_attached_file( $id ) ), 'Minimum size exclusion was ignored' );

	update_option( Settings::OPTION, array_replace( Settings::get(), array( 'format' => 'original', 'minimum_kb' => 0 ) ) );
	check_main( upload( "$prefix-format.jpg", $bytes, 'image/jpeg' ), 500, 400, 'image/jpeg' );
} );

scenario( 'Invalid file and mismatched extension are handled by WordPress', static function () use ( $prefix ) {
	$response = rest_upload( '/wp/v2/media', "$prefix-invalid.jpg", 'invalid image', 'image/jpeg' );
	verify( $response->is_error(), 'Invalid file was accepted' );
	$corrected = upload( "$prefix-mismatch.png", fixture( 130, 110, 'jpeg' ), 'image/jpeg' );
	verify( in_array( $corrected['mime_type'], array( 'image/jpeg', 'image/webp' ), true ), 'Incorrect MIME accepted' );
} );

scenario( 'Weight protection restores the byte-identical JPEG source', static function () use ( $prefix ) {
	$image = imagecreatetruecolor( 160, 112 );
	for ( $y = 0; $y < 112; ++$y ) {
		for ( $x = 0; $x < 160; ++$x ) {
			imagesetpixel( $image, $x, $y, crc32( "$x:$y" ) & 0xFFFFFF );
		}
	}
	ob_start();
	imagejpeg( $image, null, 2 );
	$bytes = ob_get_clean();
	$settings = array_replace( Settings::get(), array( 'quality_webp' => 100 ) );
	update_option( Settings::OPTION, $settings );
	$id = check_main( upload( "$prefix-weight.jpg", $bytes, 'image/jpeg' ), 160, 112, 'image/jpeg' );
	verify( $bytes === file_get_contents( get_attached_file( $id ) ), 'The lighter original was not retained' );
} );

scenario( 'External attachment URL or shared media vetoes deletion', static function () use ( $prefix ) {
	$offload = static fn( $url ) => preg_replace( '~^https?://[^/]+~', 'https://offloaded.example.test', $url );
	add_filter( 'wp_get_attachment_url', $offload );
	try {
		$id = upload( "$prefix-offloaded.jpg", fixture( 2400, 1300, 'jpeg' ), 'image/jpeg' )['id'];
		verify( source_exists( $id ), 'A media with external URL lost its source' );
	} finally {
		remove_filter( 'wp_get_attachment_url', $offload );
	}

	$add_reference = static function ( $meta, $id, $context ) {
		$source = $meta['original_image'] ?? null;
		if ( $source ) {
			$relative = dirname( $meta['file'] ) . '/' . $source;
			$other = wp_insert_attachment( array( 'post_title' => 'Shared file', 'post_mime_type' => 'image/jpeg' ) );
			update_post_meta( $other, '_wp_attached_file', $relative );
		}
		return $meta;
	};
	add_filter( 'wp_generate_attachment_metadata', $add_reference, 90, 3 );
	try {
		$id = upload( "$prefix-shared.jpg", fixture( 2200, 1400, 'jpeg' ), 'image/jpeg' )['id'];
		verify( source_exists( $id ), 'A shared original was removed' );
	} finally {
		remove_filter( 'wp_generate_attachment_metadata', $add_reference, 90 );
	}
} );

scenario( 'Animated GIF and WebP remain byte-identical', static function () use ( $prefix ) {
	verify( class_exists( Imagick::class ), 'Imagick required to build animated fixtures' );
	foreach ( array( 'gif', 'webp' ) as $format ) {
		$animation = new Imagick();
		foreach ( array( 'red', 'blue' ) as $color ) {
			$frame = new Imagick();
			$frame->newImage( 180, 130, $color, $format );
			$frame->setImageDelay( 15 );
			$animation->addImage( $frame );
		}
		$animation->setImageFormat( $format );
		$bytes = $animation->getImagesBlob();
		$test = new Imagick();
		$test->readImageBlob( $bytes );
		verify( 2 === $test->getNumberImages(), "Invalid animated $format fixture" );
		update_option( Settings::OPTION, array_replace( Settings::get(), array( 'limit' => 100, 'format' => 'avif', 'sources' => array( 'webp' ) ) ) );
		$id = check_main( upload( "$prefix-animation.$format", $bytes, "image/$format" ), 180, 130, "image/$format" );
		verify( $bytes === file_get_contents( get_attached_file( $id ) ), 'Animation was altered' );
	}
} );

scenario( 'JPEG EXIF orientation is applied and GPS is absent from the derivative', static function () use ( $prefix ) {
	update_option( Settings::OPTION, array_replace( Settings::get(), array( 'protect_weight' => false ) ) );
	$tiff = "II" . pack( 'vV', 42, 8 );
	$tiff .= pack( 'v', 2 ) . pack( 'vvVV', 0x112, 3, 1, 6 ) . pack( 'vvVV', 0x8825, 4, 1, 38 ) . pack( 'V', 0 );
	$tiff .= pack( 'v', 2 ) . pack( 'vvVCCCC', 0, 1, 4, 2, 3, 0, 0 ) . pack( 'vvVCCCC', 1, 2, 2, 78, 0, 0, 0 ) . pack( 'V', 0 );
	$exif = "Exif\0\0" . $tiff;
	$bytes = fixture( 520, 360, 'jpeg' );
	$bytes = substr( $bytes, 0, 2 ) . "\xff\xe1" . pack( 'n', strlen( $exif ) + 2 ) . $exif . substr( $bytes, 2 );
	$id = check_main( upload( "$prefix-exif.jpg", $bytes, 'image/jpeg' ), 360, 520, 'image/webp' );
	verify( ! str_contains( file_get_contents( get_attached_file( $id ) ), 'Exif' ), 'EXIF was copied' );
} );

scenario( 'Existing AVIF is preserved and AVIF output can be selected', static function () use ( $prefix ) {
	verify( class_exists( Imagick::class ) && wp_image_editor_supports( array( 'mime_type' => 'image/avif' ) ), 'AVIF encoder required' );
	$image = new Imagick();
	$image->readImageBlob( fixture( 360, 200, 'jpeg' ) );
	$image->setImageFormat( 'AVIF' );
	$bytes = $image->getImageBlob();
	$id = check_main( upload( "$prefix-existing.avif", $bytes, 'image/avif' ), 360, 200, 'image/avif' );
	verify( $bytes === file_get_contents( get_attached_file( $id ) ), 'Existing AVIF was re-encoded' );

	update_option( Settings::OPTION, array_replace( Settings::get(), array( 'format' => 'avif', 'protect_weight' => false ) ) );
	check_main( upload( "$prefix-avif.jpg", fixture( 800, 500, 'jpeg' ), 'image/jpeg' ), 800, 500, 'image/avif' );
} );

if ( 'Server AVIF fallback' === getenv( 'SWA_TEST_SCENARIO' ) ) {
	scenario( 'Server AVIF fallback without an AVIF encoder', static function () use ( $prefix ) {
		$editors = static fn() => array( 'WP_Image_Editor_GD' );
		add_filter( 'wp_image_editors', $editors );
		try {
			verify( ! wp_image_editor_supports( array( 'mime_type' => 'image/avif' ) ), 'This scenario requires GD compiled without AVIF' );
			$settings = array_replace( Settings::get(), array( 'format' => 'avif', 'protect_weight' => false ) );
			update_option( Settings::OPTION, $settings );
			$bytes = fixture( 410, 280, 'jpeg' );
			check_main( upload( "$prefix-fallback.jpg", $bytes, 'image/jpeg' ), 410, 280, 'image/webp' );
			foreach ( array( 'original', 'report' ) as $fallback ) {
				$settings['fallback'] = $fallback;
				update_option( Settings::OPTION, $settings );
				$id = check_main( upload( "$prefix-$fallback.jpg", $bytes, 'image/jpeg' ), 410, 280, 'image/jpeg' );
				verify( source_exists( $id ), 'The source disappeared without an encoder' );
			}
		} finally {
			remove_filter( 'wp_image_editors', $editors );
		}
	} );
}

scenario( 'HEIC upload uses the native compatible output', static function () use ( $prefix ) {
	verify( class_exists( Imagick::class ) && wp_image_editor_supports( array( 'mime_type' => 'image/heic' ) ), 'HEIC editor required' );
	$bytes = file_get_contents( __DIR__ . '/fixtures/source.heic' );
	$data = upload( "$prefix-source.heic", $bytes, 'image/heic' );
	$id = $data['id'];
	$main = wp_getimagesize( get_attached_file( $id ) );
	verify( $main[0] === 320 && $main[1] === 210 && in_array( get_post_mime_type( $id ), array( 'image/jpeg', 'image/heic', 'image/heif' ), true ), 'Unexpected HEIC derivative' );
} );

scenario( 'Interrupted cleanup repairs a stale pointer without deleting another file', static function () use ( $prefix ) {
	$settings = array_replace( Settings::get(), array( 'protect_weight' => false ) );
	update_option( Settings::OPTION, $settings );
	$id = upload( "$prefix-journal.jpg", fixture( 410, 280, 'jpeg' ), 'image/jpeg' )['id'];
	$record = get_post_meta( $id, Processing::RECORD, true );
	verify( ! source_exists( $id ), 'Fixture original should be removed' );
	$metadata = wp_get_attachment_metadata( $id, true );
	$original = wp_basename( $record['file'] );
	$metadata['original_image'] = $original;
	add_post_meta( $id, OriginalCleanup::JOURNAL, array(
		'source' => $record['file'],
		'main' => $metadata['file'],
		'references' => array( 'original_image' => $original ),
	), true );
	wp_update_attachment_metadata( $id, $metadata );
	verify( ! isset( wp_get_attachment_metadata( $id )['original_image'] ), 'Dangling original reference was returned' );
	verify( ! isset( wp_get_attachment_metadata( $id, true )['original_image'] ), 'Dangling original reference was not fixed in storage' );
	verify( ! get_post_meta( $id, OriginalCleanup::JOURNAL, true ) && is_file( get_attached_file( $id ) ), 'Journal was not consumed or main was disturbed' );
} );

scenario( 'Read-only uploads directory rejects the transfer without taking over', static function () use ( $prefix ) {
	$directory = trailingslashit( wp_get_upload_dir()['basedir'] ) . $prefix . '-readonly';
	verify( mkdir( $directory ) && chmod( $directory, 0555 ) && ! is_writable( $directory ), 'Could not create a read-only test directory' );
	$redirect = static function ( $uploads ) use ( $directory ) {
		$uploads['basedir'] = $directory;
		$uploads['path'] = $directory;
		return $uploads;
	};
	add_filter( 'upload_dir', $redirect );
	try {
		$result = rest_upload( '/wp/v2/media', "$prefix-denied.jpg", fixture( 410, 260, 'jpeg' ), 'image/jpeg' );
		verify( $result->is_error() && array( '.', '..' ) === scandir( $directory ), 'A file appeared in the read-only directory' );
	} finally {
		remove_filter( 'upload_dir', $redirect );
		chmod( $directory, 0755 );
		rmdir( $directory );
	}
} );

scenario( 'A failing encoder never removes the original', static function () use ( $prefix ) {
	require_once ABSPATH . WPINC . '/class-wp-image-editor.php';
	require_once ABSPATH . WPINC . '/class-wp-image-editor-gd.php';
	if ( ! class_exists( 'SwaFailingEditor', false ) ) {
		class SwaFailingEditor extends WP_Image_Editor_GD {
			public function save( $destfilename = null, $mime_type = null ) {
				return new WP_Error( 'test_encoder_failure' );
			}
		}
	}
	$editors = static fn() => array( 'SwaFailingEditor' );
	add_filter( 'wp_image_editors', $editors );
	try {
		$source = fixture( 410, 280, 'jpeg' );
		$id = check_main( upload( "$prefix-failed-encoder.jpg", $source, 'image/jpeg' ), 410, 280, 'image/jpeg' );
		verify( $source === file_get_contents( get_attached_file( $id ) ) && source_exists( $id ), 'The source disappeared after an encoder failure' );
	} finally {
		remove_filter( 'wp_image_editors', $editors );
	}
} );

scenario( 'Configured sizes and optimization switch', static function () use ( $prefix ) {
	update_option( Settings::OPTION, array_replace( Settings::get(), array( 'disabled_sizes' => array( 'thumbnail' ) ) ) );
	$id = upload( "$prefix-sizes.jpg", fixture( 800, 650, 'jpeg' ), 'image/jpeg' )['id'];
	verify( ! isset( wp_get_attachment_metadata( $id )['sizes']['thumbnail'] ), 'Disabled thumbnail was generated' );
	update_option( Settings::OPTION, array_replace( Settings::get(), array( 'enabled' => false ) ) );
	$id = check_main( upload( "$prefix-disabled.jpg", fixture( 1200, 900, 'jpeg' ), 'image/jpeg' ), 1200, 900, 'image/jpeg' );
	verify( ! get_post_meta( $id, Processing::RECORD, true ), 'Disabled plugin recorded the upload' );
} );

scenario( 'Existing library optimization, retries and rollback', static function () use ( $prefix ) {
	$media = new ExistingMedia( new MediaPolicy() );
	update_option( Settings::OPTION, array_replace( Settings::defaults(), array(
		'enabled' => false,
		'limit' => 1000,
		'protect_weight' => false,
	) ) );
	$id = upload( "$prefix-library.jpg", fixture( 1600, 1200, 'jpeg' ), 'image/jpeg' )['id'];
	$old_path = get_attached_file( $id, true );
	$old_url = wp_get_attachment_url( $id );
	$old_meta = wp_get_attachment_metadata( $id, true );
	$old_checksum = hash_file( 'sha256', $old_path );

	$offloaded = static fn() => 'https://cdn.example.test/library.jpg';
	add_filter( 'wp_get_attachment_url', $offloaded );
	try {
		verify( array( 'status' => 'skipped' ) === $media->run( $id, false ), 'Offloaded image was processed' );
	} finally {
		remove_filter( 'wp_get_attachment_url', $offloaded );
	}

	$block = static fn() => $old_meta;
	add_filter( 'wp_update_attachment_metadata', $block );
	try {
		$error = $media->run( $id, false );
		verify( is_wp_error( $error ) && 'save' === $error->get_error_code(), 'Blocked metadata write was not reported' );
		verify( $old_path === get_attached_file( $id, true ), 'Failed write did not roll back the file pointer' );
	} finally {
		remove_filter( 'wp_update_attachment_metadata', $block );
	}
	$result = $media->run( $id, false );
	verify( array( 'status' => 'optimized' ) === $result, is_wp_error( $result ) ? $result->get_error_message() : 'Optimization did not resume' );
	$new_url = wp_get_attachment_url( $id );
	$new_path = get_attached_file( $id, true );
	$new_meta = wp_get_attachment_metadata( $id, true );
	$html = sprintf( '<img src="%s" class="wp-image-%d" width="1600" height="1200" alt="Example">', esc_url( $old_url ), $id );
	$rendered = wp_filter_content_tags( $html, 'the_content' );
	verify( str_contains( $rendered, $new_url ) && str_contains( $rendered, 'srcset=' ), 'Published WordPress image did not use the optimized variants' );
	verify( str_contains( $rendered, 'width="1000"' ) && str_contains( $rendered, 'height="750"' ), 'Published image dimensions were not updated' );
	verify( $new_url !== $old_url && 'image/webp' === get_post_mime_type( $id ) && 1000 === $new_meta['width'] && 750 === $new_meta['height'], 'Incorrect active image after conversion' );
	verify( $old_checksum === hash_file( 'sha256', $old_path ), 'Published source file changed' );
	verify( $old_meta['sizes']['thumbnail']['width'] === $new_meta['sizes']['thumbnail']['width'] && 'image/webp' === $new_meta['sizes']['thumbnail']['mime-type'], 'Thumbnail crop or format changed incorrectly' );
	verify( is_file( dirname( $old_path ) . '/' . $old_meta['sizes']['thumbnail']['file'] ), 'Published thumbnail disappeared' );
	verify( str_contains( (string) wp_get_attachment_image_srcset( $id, 'medium' ), '.webp' ), 'WordPress did not generate WebP srcset' );
	verify( array( 'status' => 'skipped' ) === $media->run( $id, false ), 'Retry encoded the image again' );

	$edited = $new_meta;
	$edited['image_meta']['caption'] = 'Independent edit';
	wp_update_attachment_metadata( $id, $edited );
	$error = $media->run( $id, true );
	verify( is_wp_error( $error ) && 'changed' === $error->get_error_code(), 'Restoration overwrote an independent edit' );
	wp_update_attachment_metadata( $id, $new_meta );

	verify( array( 'status' => 'restored' ) === $media->run( $id, true ), 'Unable to restore the previous image' );
	verify( str_contains( wp_filter_content_tags( $html, 'the_content' ), $old_url ), 'Published content did not return to the previous URL' );
	verify( $old_url === wp_get_attachment_url( $id ) && $old_meta === wp_get_attachment_metadata( $id, true ), 'Previous URL or metadata did not return' );
	verify( 'image/jpeg' === get_post_mime_type( $id ) && is_file( $new_path ), 'Restoration changed MIME incorrectly or broke optimized URLs' );
	verify( array( 'status' => 'skipped' ) === $media->run( $id, true ), 'Restore retry was not idempotent' );
} );

if ( function_exists( 'wp_is_client_side_media_processing_enabled' ) ) {
	scenario( 'REST client creation, rejected finalization, scaled sideload, finalization and replay', static function () use ( $prefix ) {
		client_supported();
		update_option( Settings::OPTION, array_replace( Settings::get(), array( 'limit' => 800, 'disabled_sizes' => array_keys( wp_get_registered_image_subsizes() ) ) ) );
		$created = upload( "$prefix-client.jpg", fixture( 1200, 800, 'jpeg' ), 'image/jpeg', true );
		$id = check_main( $created, 1200, 800, 'image/jpeg' );
		verify( source_exists( $id ), 'Original removed during initial creation' );

		$invalid = finalize( $id, array( array( 'image_size' => 'scaled', 'file' => 'foreign.webp' ) ) );
		verify( $invalid->is_error() && source_exists( $id ), 'Core provenance or original retention failed' );

		$variant = sideload( $id, "$prefix-client-scaled.webp", fixture( 800, 533, 'webp' ), 'scaled' );
		verify( source_exists( $id ), 'Original removed during sideload' );
		$response = finalize( $id, array( $variant ) );
		verify( 200 === $response->get_status(), wp_json_encode( $response->get_data() ) );
		check_main( $response->get_data(), 800, 533, 'image/webp' );
		verify( ! source_exists( $id ), 'Original not removed after finalization' );
		$replay = finalize( $id, array( $variant ) );
		verify( 200 === $replay->get_status(), wp_json_encode( $replay->get_data() ) );
		verify( ! isset( wp_get_attachment_metadata( $id )['original_image'] ), 'Repeated finalization restored a stale pointer' );
	} );

	scenario( 'REST client small image conversion after finalize', static function () use ( $prefix ) {
		update_option( Settings::OPTION, array_replace( Settings::get(), array( 'protect_weight' => false ) ) );
		$id = upload( "$prefix-small-client.jpg", fixture( 99, 80, 'jpeg' ), 'image/jpeg', true )['id'];
		$result = finalize( $id, array() );
		verify( ! $result->is_error(), wp_json_encode( $result->get_data() ) );
		check_main( $result->get_data(), 99, 80, 'image/webp' );
		verify( ! source_exists( $id ), 'Original was retained despite successful conversion' );
	} );

	scenario( 'REST partial finalization preserves original when required sizes are missing', static function () use ( $prefix ) {
		update_option( Settings::OPTION, array_replace( Settings::get(), array( 'limit' => 800 ) ) );
		$id = upload( "$prefix-partial.jpg", fixture( 1500, 1000, 'jpeg' ), 'image/jpeg', true )['id'];
		$variant = sideload( $id, "$prefix-partial-scaled.webp", fixture( 800, 533, 'webp' ), 'scaled' );
		verify( ! finalize( $id, array( $variant ) )->is_error(), 'Core rejected a partial finalize' );
		verify( source_exists( $id ), 'Missing thumbnails must veto deletion' );
	} );
}

echo $failed ? "$failed failed\n" : "All executed scenarios passed\n";
exit( $failed ? 1 : 0 );
