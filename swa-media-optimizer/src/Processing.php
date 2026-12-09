<?php

namespace StudioWeAre\MediaOptimizer;

defined( 'ABSPATH' ) || exit;

final class Processing {
	public const RECORD = '_swa_media_optimizer_upload';

	private array $uploaded = array();
	private array $fresh = array();
	private array $ready = array();
	private array $locks = array();
	private array $rejected = array();
	private array $finalized = array();
	private array $requests = array();
	private $directory_lock = null;
	private ?\WP_REST_Request $request = null;
	private string $incoming_mime = '';
	private bool $encoding = false;
	private OriginalCleanup $cleanup;

	public function __construct( private MediaPolicy $policy ) {
		$this->cleanup = new OriginalCleanup( $policy );
	}

	public function register(): void {
		add_filter( 'wp_handle_upload_prefilter', array( $this, 'prefilter' ) );
		add_filter( 'wp_handle_sideload_prefilter', array( $this, 'prefilter' ) );
		add_filter( 'wp_handle_upload', array( $this, 'uploaded' ) );
		add_action( 'add_attachment', array( $this, 'attachment' ) );
		add_filter( 'big_image_size_threshold', array( $this, 'threshold' ), 20, 4 );
		add_filter( 'image_editor_output_format', array( $this, 'formats' ), 20, 3 );
		add_filter( 'wp_editor_set_quality', array( $this, 'quality' ), 20, 2 );
		add_filter( 'image_strip_meta', array( $this, 'strip_metadata' ) );
		add_filter( 'wp_generate_animated_image_subsizes', array( $this, 'browser_animation' ) );
		add_filter( 'intermediate_image_sizes_advanced', array( $this, 'sizes' ), 20, 3 );
		add_filter( 'wp_get_missing_image_subsizes', array( $this, 'missing_sizes' ), 20, 3 );
		add_filter( 'wp_client_side_media_processing_enabled', array( $this, 'browser' ) );
		add_filter( 'rest_request_before_callbacks', array( $this, 'before_rest' ), 20, 3 );
		add_filter( 'rest_prepare_attachment', array( $this, 'prepare_rest' ), 20, 3 );
		add_filter( 'rest_request_after_callbacks', array( $this, 'after_rest' ), PHP_INT_MAX, 3 );
		add_filter( 'wp_generate_attachment_metadata', array( $this, 'generated' ), 99, 3 );
		add_filter( 'wp_get_attachment_metadata', array( $this->cleanup, 'reconcile' ), 1, 2 );
		add_action( 'shutdown', array( $this, 'shutdown' ), 20 );
	}

	public function prefilter( array $file ): array {
		$this->release_directory_lock();
		$this->incoming_mime = '';
		if ( Settings::get()['enabled'] && isset( $file['tmp_name'] ) && is_file( $file['tmp_name'] ) ) {
			$this->incoming_mime = wp_get_image_mime( $file['tmp_name'] ) ?: '';
			// The content directory already exists when the very first upload creates its destination.
			if ( isset( MediaPolicy::MIMES[ $this->incoming_mime ] ) && ! wp_is_stream( WP_CONTENT_DIR ) ) {
				$handle = @fopen( WP_CONTENT_DIR, 'r' );
				if ( $handle ) {
					if ( flock( $handle, LOCK_EX ) ) {
						$this->directory_lock = $handle;
					} else {
						fclose( $handle );
					}
				}
			}
		}
		return $file;
	}

	private function release_directory_lock(): void {
		if ( is_resource( $this->directory_lock ) ) {
			fclose( $this->directory_lock );
			$this->directory_lock = null;
		}
	}

	public function uploaded( array $upload ): array {
		$this->release_directory_lock();
		$this->incoming_mime = '';
		if ( ! Settings::get()['enabled'] || $this->route_id( $this->request, 'sideload' ) ) {
			return $upload;
		}
		$file = $upload['file'] ?? '';
		$relative = LocalImages::relative( $file );
		if ( null !== $relative && isset( MediaPolicy::MIMES[ $upload['type'] ?? '' ] ) ) {
			$this->uploaded[ get_current_blog_id() ][ $relative ] = true;
		}
		return $upload;
	}

	public function attachment( int $id ): void {
		$blog = get_current_blog_id();
		$relative = get_post_meta( $id, '_wp_attached_file', true );
		if ( ! is_string( $relative ) || empty( $this->uploaded[ $blog ][ $relative ] ) ) {
			return;
		}
		unset( $this->uploaded[ $blog ][ $relative ] );
		$path = LocalImages::path( $relative );
		$image = LocalImages::inspect( $path );
		if ( ! $image || ! isset( MediaPolicy::MIMES[ $image['mime'] ] ) ) {
			return;
		}

		$settings = Settings::get();
		$client = $this->is_creation( $this->request )
			&& false === $this->request['generate_sub_sizes']
			&& function_exists( 'wp_is_client_side_media_processing_enabled' )
			&& wp_is_client_side_media_processing_enabled();
		$eligible = $this->policy->eligible( $image['mime'], $image['bytes'], $settings );
		$animated = $settings['preserve_animation'] && $this->policy->animated( $path, $image['mime'] );
		$allows_conversion = $client || ! $this->is_creation( $this->request ) || false !== $this->request['convert_format'];
		$target = $eligible && ! $animated && $allows_conversion ? $this->policy->target( $image['mime'], $settings, $client ) : null;
		$upload = $image + array(
			'file'            => $relative,
			'client'          => $client,
			'eligible'        => $eligible,
			'animated'        => $animated,
			'target'          => $target,
			'missing_encoder' => $allows_conversion && ! $client && ! $target && null !== $this->policy->target( $image['mime'], $settings, true ),
			'keep'            => (bool) $settings['keep_original'],
			'limit'           => (int) $settings['limit'],
			'status'          => 'pending',
			'created'         => time(),
		);
		$this->fresh[ $blog ][ $id ] = $upload;
		if ( $eligible ) {
			add_post_meta( $id, self::RECORD, $upload, true );
		}
	}

	public function threshold( $threshold, array $image = array(), string $file = '', int $id = 0 ) {
		$settings = Settings::get();
		if ( ! $settings['enabled'] ) {
			return $threshold;
		}
		if ( ! $file && ! $id ) {
			return $settings['limit'];
		}
		$upload = $this->fresh[ get_current_blog_id() ][ $id ] ?? null;
		if ( ! $upload ) {
			return $threshold;
		}
		return $upload['eligible'] && ! $upload['animated'] ? $settings['limit'] : false;
	}

	public function formats( array $formats, ?string $file = '', ?string $mime = '' ): array {
		$settings = Settings::get();
		if ( ! $settings['enabled'] || $this->encoding ) {
			return $formats;
		}
		if ( $this->incoming_mime && str_starts_with( (string) $file, trailingslashit( wp_get_upload_dir()['basedir'] ) ) && ! $this->route_id( $this->request, 'sideload' ) ) {
			// WordPress uses the entire map during wp_unique_filename() to reserve alternate extensions.
			foreach ( MediaPolicy::MIMES as $source => $format ) {
				$target = $this->policy->target( $source, $settings );
				if ( $target ) {
					$formats[ $source ] = $target;
				}
			}
			return $formats;
		}

		$upload = $this->active_upload( $file );
		if ( ! $upload || $upload['mime'] !== $mime ) {
			return $formats;
		}
		if ( ! $upload['eligible'] || $upload['animated'] || ( $upload['client'] && empty( $upload['initial_generated'] ) ) ) {
			unset( $formats[ $mime ] );
		} elseif ( $upload['target'] ) {
			$formats[ $mime ] = $upload['target'];
		} elseif ( in_array( (string) $mime, array( 'image/jpeg', 'image/png', 'image/webp', 'image/avif' ), true ) ) {
			unset( $formats[ $mime ] );
		}
		return $formats;
	}

	private function active_upload( ?string $file ): ?array {
		$id = $this->route_id( $this->request, 'sideload' );
		if ( $id ) {
			$record = $this->record( $id );
			return 'pending' === ( $record['status'] ?? '' ) ? $record : null;
		}
		foreach ( $this->fresh[ get_current_blog_id() ] ?? array() as $upload ) {
			if ( null === $file || '' === $file ) {
				return count( $this->fresh[ get_current_blog_id() ] ) === 1 ? $upload : null;
			}
			$original = $upload['file'];
			$relative = LocalImages::relative( $file );
			if ( null !== $relative && dirname( $original ) === dirname( $relative ) ) {
				$stem = pathinfo( $original, PATHINFO_FILENAME );
				$working = pathinfo( $relative, PATHINFO_FILENAME );
				if ( $stem === $working || preg_match( '~^' . preg_quote( $stem, '~' ) . '-(?:scaled|rotated|\d+x\d+)$~D', $working ) ) {
					return $upload;
				}
			}
		}
		return null;
	}

	public function quality( $quality, string $mime ) {
		$settings = Settings::get();
		if ( ! $settings['enabled'] || ( ! $this->encoding && ! array_filter( $this->fresh[ get_current_blog_id() ] ?? array(), static fn( $upload ) => $upload['eligible'] && ! $upload['animated'] ) ) ) {
			return $quality;
		}
		$key = 'quality_' . ( MediaPolicy::MIMES[ $mime ] ?? '' );
		return $settings[ $key ] ?? $quality;
	}

	public function strip_metadata( $strip ): bool {
		$settings = Settings::get();
		if ( $settings['enabled'] && ( $this->encoding || ! empty( $this->fresh[ get_current_blog_id() ] ) || '/' === $this->request?->get_route() || doing_filter( 'admin_enqueue_scripts' ) ) ) {
			return (bool) $settings['strip_metadata'];
		}
		return (bool) $strip;
	}

	public function browser_animation( $preserve ): bool {
		$settings = Settings::get();
		return $settings['enabled'] ? (bool) $settings['preserve_animation'] : (bool) $preserve;
	}

	public function sizes( array $sizes, array $metadata = array(), int $id = 0 ): array {
		$upload = $this->fresh[ get_current_blog_id() ][ $id ] ?? null;
		if ( ! $upload ) {
			return $sizes;
		}
		if ( ! $upload['eligible'] ) {
			return $sizes;
		}
		return $upload['animated'] ? array() : $this->policy->sizes( $sizes, Settings::get() );
	}

	public function missing_sizes( array $sizes, array $metadata, int $id ): array {
		$upload = $this->fresh[ get_current_blog_id() ][ $id ] ?? null;
		return $upload && $upload['eligible'] ? $this->policy->sizes( $sizes, Settings::get() ) : $sizes;
	}

	public function browser( $enabled ): bool {
		$settings = Settings::get();
		return (bool) $enabled && ( ! $settings['enabled'] || $settings['browser'] );
	}

	public function generated( array $metadata, int $id, string $context ): array {
		if ( 'update' === $context && $id === $this->route_id( $this->request, 'finalize' ) ) {
			$this->finalized[ spl_object_id( $this->request ) ] = $metadata;
		}
		$blog = get_current_blog_id();
		$upload = $this->fresh[ $blog ][ $id ] ?? null;
		if ( 'create' !== $context || ! $upload || ! $upload['eligible'] ) {
			return $metadata;
		}
		$upload['orientation'] = (int) ( $metadata['image_meta']['orientation'] ?? 1 );
		$upload['initial_generated'] = true;
		$this->fresh[ $blog ][ $id ] = $upload;
		update_post_meta( $id, self::RECORD, $upload );
		if ( $upload['client'] ) {
			return $metadata;
		}

		$main = LocalImages::main( $id, $metadata );
		if ( $main && ! $upload['animated'] ) {
			if ( $main['relative'] === $upload['file'] ) {
				$metadata = $this->complete_main( $id, $metadata, $main, $upload );
			} else {
				$metadata = $this->guard_weight( $id, $metadata, $main, $upload );
			}
		}
		$this->sync_mime( $id, LocalImages::main( $id, $metadata ) );
		$this->ready[ $blog ][ $id ] = $metadata['file'] ?? '';
		return $metadata;
	}

	private function complete_main( int $id, array $metadata, array $main, array $upload ): array {
		$settings = Settings::get();
		$limit = (int) $settings['limit'];
		$resize = $limit && max( $main['width'], $main['height'] ) > $limit;
		$target = $upload['target'];
		if ( $target && ! $this->policy->encoder( $target ) ) {
			$target = $this->policy->target( $upload['mime'], $settings );
		}
		$same_format_jpeg = 'original' === $settings['format'] && 'image/jpeg' === $main['mime'];
		if ( ! $resize && ! $target && ! $same_format_jpeg ) {
			return $metadata;
		}

		$mime = $target ?: $main['mime'];
		$extension = wp_get_default_extension_for_mime_type( $mime );
		if ( ! $extension || ! $this->policy->encoder( $mime ) ) {
			return $metadata;
		}

		$dir = dirname( $main['path'] );
		$name = pathinfo( $main['path'], PATHINFO_FILENAME ) . '-' . wp_generate_password( 12, false, false ) . '.' . $extension;
		$destination = trailingslashit( $dir ) . wp_unique_filename( $dir, $name );
		$this->encoding = true;
		try {
			$editor = wp_get_image_editor( $main['path'] );
			if ( is_wp_error( $editor ) || ( $resize && is_wp_error( $editor->resize( $limit, $limit ) ) ) ) {
				$this->policy->log( 'image-editor-failed: ' . $id );
				return $metadata;
			}
			if ( is_wp_error( $editor->maybe_exif_rotate() ) ) {
				$this->policy->log( 'rotation-failed: ' . $id );
				return $metadata;
			}
			$saved = $editor->save( $destination, $mime );
		} finally {
			$this->encoding = false;
		}
		$image = LocalImages::inspect( is_file( $destination ) ? $destination : null );
		if ( is_wp_error( $saved ) || ! $image || $mime !== $image['mime'] || ( $limit && max( $image['width'], $image['height'] ) > $limit ) || ( $settings['protect_weight'] && ! $resize && $image['bytes'] > $main['bytes'] && (int) ( $metadata['image_meta']['orientation'] ?? 1 ) <= 1 ) ) {
			if ( is_file( $destination ) ) {
				$this->rejected[ get_current_blog_id() ][ $id ] = $destination;
			}
			return $metadata;
		}
		if ( ! update_attached_file( $id, $destination ) ) {
			$this->rejected[ get_current_blog_id() ][ $id ] = $destination;
			return $metadata;
		}
		$metadata['file'] = LocalImages::relative( $destination );
		$metadata['width'] = $image['width'];
		$metadata['height'] = $image['height'];
		$metadata['filesize'] = $image['bytes'];
		$metadata['original_image'] = wp_basename( $main['relative'] );
		if ( isset( $metadata['image_meta']['orientation'] ) ) {
			$metadata['image_meta']['orientation'] = 1;
		}
		return $metadata;
	}

	private function guard_weight( int $id, array $metadata, array $main, array $upload ): array {
		if ( ! Settings::get()['protect_weight'] || $main['mime'] === $upload['mime'] || $main['bytes'] <= $upload['bytes'] || $main['width'] !== $upload['width'] || $main['height'] !== $upload['height'] ) {
			return $metadata;
		}
		$source = LocalImages::path( $upload['file'] );
		$image = LocalImages::inspect( $source );
		if ( ! $image || $image['fingerprint'] !== $upload['fingerprint'] ) {
			return $metadata;
		}
		$original_meta = wp_read_image_metadata( $source );
		if ( (int) ( $original_meta['orientation'] ?? 1 ) > 1 || ! update_attached_file( $id, $source ) ) {
			return $metadata;
		}
		$metadata['file'] = $upload['file'];
		$metadata['width'] = $upload['width'];
		$metadata['height'] = $upload['height'];
		$metadata['filesize'] = $upload['bytes'];
		if ( ( $metadata['original_image'] ?? '' ) === wp_basename( $upload['file'] ) ) {
			unset( $metadata['original_image'] );
		}
		$this->rejected[ get_current_blog_id() ][ $id ] = $main['path'];
		return $metadata;
	}

	private function sync_mime( int $id, ?array $main ): void {
		if ( $main && get_post_mime_type( $id ) !== $main['mime'] ) {
			wp_update_post( array( 'ID' => $id, 'post_mime_type' => $main['mime'] ), true );
		}
	}

	public function prepare_rest( \WP_REST_Response $response, \WP_Post $post, \WP_REST_Request $request ): \WP_REST_Response {
		$upload = $this->fresh[ get_current_blog_id() ][ $post->ID ] ?? null;
		if ( ! $upload || ! $this->is_creation( $request ) ) {
			return $response;
		}
		$data = $response->get_data();
		if ( $upload['client'] && ( ! $upload['eligible'] || ( $upload['animated'] && ! in_array( $upload['mime'], array( 'image/gif', 'image/webp' ), true ) ) ) ) {
			foreach ( array( 'missing_image_sizes' => array(), 'image_output_format' => null, 'exif_orientation' => 1 ) as $key => $value ) {
				if ( array_key_exists( $key, $data ) ) {
					$data[ $key ] = $value;
				}
			}
		}
		$response->set_data( $data );
		return $response;
	}

	public function before_rest( $response, array $handler, \WP_REST_Request $request ) {
		$this->requests[ spl_object_id( $request ) ] = $this->request;
		$this->request = $request;
		$final = $this->route_id( $request, 'finalize' );
		$id = $final ?: $this->route_id( $request, 'sideload' );
		if ( ! $id || null !== $response || ! current_user_can( 'upload_files' ) || ! current_user_can( 'edit_post', $id ) ) {
			return $response;
		}

		$record = $this->record( $id );
		if ( ! $record || empty( $record['client'] ) || ! Settings::get()['enabled'] ) {
			return $response;
		}
		$source = LocalImages::path( $record['file'] );
		$handle = $source ? @fopen( $source, 'rb' ) : false;
		if ( $handle ) {
			if ( flock( $handle, $final ? LOCK_EX : LOCK_SH ) ) {
				$this->locks[ spl_object_id( $request ) ] = $handle;
				// Another request may have finalized while this request waited for the lock.
				wp_cache_delete( $id, 'post_meta' );
				$record = $this->record( $id );
			} else {
				fclose( $handle );
			}
		}

		// Let core handle an exact retry using its stored metadata. Its provenance list
		// may no longer contain the original filename that we successfully removed.
		if ( $final && isset( $record['finalize_hash'] ) && hash_equals( $record['finalize_hash'], $this->payload_hash( $request ) ) ) {
			$request->set_param( 'sub_sizes', array() );
		}
		return $response;
	}

	public function after_rest( $response, array $handler, \WP_REST_Request $request ) {
		try {
			return $this->finish_rest( $response, $handler, $request );
		} finally {
			$key = spl_object_id( $request );
			$this->release_directory_lock();
			$this->incoming_mime = '';
			if ( isset( $this->locks[ $key ] ) ) {
				fclose( $this->locks[ $key ] );
				unset( $this->locks[ $key ] );
			}
			$this->request = $this->requests[ $key ] ?? null;
			unset( $this->finalized[ $key ], $this->requests[ $key ] );
		}
	}

	private function finish_rest( $response, array $handler, \WP_REST_Request $request ) {
		if ( ! $response instanceof \WP_REST_Response || $response->is_error() || ! Settings::get()['enabled'] ) {
			return $response;
		}
		$blog = get_current_blog_id();
		$id = $this->route_id( $request, 'finalize' );
		$refresh = false;
		if ( $id ) {
			$record = $this->record( $id );
			$key = spl_object_id( $request );
			if ( empty( $record['client'] ) || 'pending' !== ( $record['status'] ?? '' ) || time() - (int) ( $record['created'] ?? 0 ) > DAY_IN_SECONDS || ! isset( $this->locks[ $key ], $this->finalized[ $key ] ) ) {
				return $response;
			}
			$original_metadata = wp_get_attachment_metadata( $id, true );
			$metadata = $original_metadata;
			$main = is_array( $metadata ) ? LocalImages::main( $id, $metadata ) : null;
			if ( ! $main || $metadata !== $this->finalized[ $key ] ) {
				$this->policy->log( 'incomplete-finalize: ' . $id );
				return $response;
			}
			if ( ! $record['animated'] ) {
				$metadata = $main['relative'] === $record['file']
					? $this->complete_main( $id, $metadata, $main, $record )
					: $this->guard_weight( $id, $metadata, $main, $record );
			}
			if ( $metadata !== $original_metadata ) {
				wp_update_attachment_metadata( $id, $metadata );
			}
			$refresh = true;
			$record['finalize_hash'] = $this->payload_hash( $request );
			$this->finish( $id, $record, $metadata['file'] );
		} elseif ( $this->is_creation( $request ) ) {
			$data = $response->get_data();
			$id = (int) ( $data['id'] ?? 0 );
			if ( $id && isset( $this->ready[ $blog ][ $id ] ) ) {
				$refresh = true;
				$this->finish( $id, $this->record( $id ), $this->ready[ $blog ][ $id ] );
				unset( $this->ready[ $blog ][ $id ], $this->fresh[ $blog ][ $id ] );
			}
		}

		if ( ! $refresh ) {
			return $response;
		}

		$callback = $handler['callback'] ?? null;
		$controller = is_array( $callback ) ? ( $callback[0] ?? null ) : null;
		if ( ! $controller instanceof \WP_REST_Attachments_Controller ) {
			return $response;
		}

		$post = get_post( $id );
		if ( $post ) {
			$read = new \WP_REST_Request( 'GET', '/wp/v2/media/' . $id );
			$read['context'] = 'edit';
			$read['_fields'] = $request['_fields'];
			$updated = $controller->prepare_item_for_response( $post, $read );
			$response->set_data( $updated->get_data() );
		}
		return $response;
	}

	public function shutdown(): void {
		$this->release_directory_lock();
		$blog = get_current_blog_id();
		$error = error_get_last();
		if ( $error && in_array( $error['type'], array( E_ERROR, E_PARSE, E_CORE_ERROR, E_COMPILE_ERROR, E_USER_ERROR ), true ) ) {
			return;
		}
		foreach ( $this->ready[ $blog ] ?? array() as $id => $file ) {
			$this->finish( $id, $this->record( $id ), $file );
		}
	}

	private function finish( int $id, array $record, string $file ): void {
		if ( 'pending' !== ( $record['status'] ?? '' ) ) {
			return;
		}
		$metadata = wp_get_attachment_metadata( $id, true );
		$main = is_array( $metadata ) && $file === ( $metadata['file'] ?? '' ) ? LocalImages::main( $id, $metadata ) : null;
		if ( ! $main ) {
			$this->policy->log( 'metadata-not-persisted: ' . $id );
			return;
		}

		$this->sync_mime( $id, $main );
		if ( get_post_mime_type( $id ) !== $main['mime'] ) {
			return;
		}

		$record['status'] = $record['file'] !== $main['relative'] ? 'optimized' : 'retained';
		$record['original_removed'] = false;
		$summary = array_intersect_key( $record, array_flip( array( 'file', 'client', 'status', 'mime', 'width', 'height', 'bytes', 'original_removed', 'finalize_hash', 'missing_encoder' ) ) );
		if ( ! update_post_meta( $id, self::RECORD, $summary ) ) {
			return;
		}
		$settings = Settings::get();
		if ( ! $settings['delivery_keep_urls'] && ! $record['animated'] && $this->cleanup->run( $id, $metadata, $main, $record, $settings ) ) {
			$summary['original_removed'] = true;
			update_post_meta( $id, self::RECORD, $summary );
		}

		do_action( 'swa_media_optimizer_upload_finished', $id );

		$rejected = $this->rejected[ get_current_blog_id() ][ $id ] ?? null;
		if ( $rejected ) {
			$this->cleanup->discard( $id, $rejected, $main );
		}
	}

	private function route_id( ?\WP_REST_Request $request, string $action ): int {
		if ( ! $request || 'POST' !== $request->get_method() ) {
			return 0;
		}
		return preg_match( '~^/wp/v2/media/([1-9][0-9]*)/' . $action . '$~D', $request->get_route(), $match ) ? (int) $match[1] : 0;
	}

	private function is_creation( ?\WP_REST_Request $request ): bool {
		return $request && 'POST' === $request->get_method() && '/wp/v2/media' === $request->get_route();
	}

	private function record( int $id ): array {
		$record = get_post_meta( $id, self::RECORD, true );
		return is_array( $record ) ? $record : array();
	}

	private function payload_hash( \WP_REST_Request $request ): string {
		return hash( 'sha256', serialize( $request['sub_sizes'] ?? array() ) );
	}
}
