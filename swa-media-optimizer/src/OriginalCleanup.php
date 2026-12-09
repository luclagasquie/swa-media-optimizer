<?php

namespace StudioWeAre\MediaOptimizer;

defined( 'ABSPATH' ) || exit;

final class OriginalCleanup {
	public const JOURNAL = '_swa_media_optimizer_cleanup';

	private array $reconciling = array();

	public function __construct( private MediaPolicy $policy ) {}

	public function run( int $id, array $metadata, array $main, array $upload, array $settings ): bool {
		$source = $upload['file'];
		$source_path = LocalImages::path( $source );
		if ( ! $source_path || $source === $main['relative'] || $settings['keep_original'] || ! empty( $upload['keep'] ) ) {
			return false;
		}

		$original = LocalImages::sibling( $main['relative'], $metadata['original_image'] ?? null );
		$secondary = LocalImages::sibling( $main['relative'], $metadata['source_image'] ?? null );
		if ( $source !== $original && $source !== $secondary ) {
			return false;
		}

		// A separate source_image (e.g. a HEIC companion) and generated backups may still be in use.
		if ( ( $secondary && $secondary !== $source ) || get_post_meta( $id, '_wp_attachment_backup_sizes', true ) || ! empty( $metadata['animated_video'] ) || ! empty( $metadata['animated_video_poster'] ) ) {
			return false;
		}
		if ( ( $upload['target'] && $upload['target'] !== $main['mime'] ) || $upload['missing_encoder'] ) {
			return false;
		}
		if ( ! $this->matches_source( $source_path, $upload ) || ! $this->local_storage( $id, $main ) ) {
			return false;
		}

		$limit = min( (int) $upload['limit'] ?: PHP_INT_MAX, (int) $settings['limit'] ?: PHP_INT_MAX );
		if ( max( $main['width'], $main['height'] ) > $limit || ! $this->variants_exist( $id, $metadata, $main, $source, $upload, $settings ) ) {
			return false;
		}

		if ( $this->offload_active() || ! apply_filters( 'swa_media_optimizer_allow_original_cleanup', true, $id, $source_path ) || $this->has_reference( $id, $source ) ) {
			return false;
		}
		if ( $metadata !== wp_get_attachment_metadata( $id, true ) || get_post_meta( $id, '_wp_attached_file', true ) !== $main['relative'] || ! $this->matches_source( $source_path, $upload ) ) {
			return false;
		}

		// Header checks alone cannot prove that a browser-generated main file can be decoded.
		if ( is_wp_error( wp_get_image_editor( $main['path'] ) ) ) {
			return false;
		}
		$references = array();
		foreach ( array( 'original_image' => $original, 'source_image' => $secondary ) as $key => $relative ) {
			if ( $source === $relative ) {
				$references[ $key ] = $metadata[ $key ];
			}
		}
		$journal = array( 'source' => $source, 'main' => $main['relative'], 'references' => $references );
		if ( ! add_post_meta( $id, self::JOURNAL, $journal, true ) ) {
			return false;
		}
		if ( ! $this->delete( $source_path ) ) {
			delete_post_meta( $id, self::JOURNAL, $journal );
			$this->policy->log( 'original-delete-failed: ' . $id );
			return false;
		}
		$this->reconcile( $metadata, $id, true );
		return true;
	}

	public function reconcile( array $metadata, int $id, bool $force = false ): array {
		if ( ! $force && ! is_admin() && ! ( defined( 'REST_REQUEST' ) && REST_REQUEST ) && 'cli' !== PHP_SAPI ) {
			return $metadata;
		}
		if ( isset( $this->reconciling[ $id ] ) || ( empty( $metadata['original_image'] ) && empty( $metadata['source_image'] ) ) ) {
			return $metadata;
		}
		$journal = get_post_meta( $id, self::JOURNAL, true );
		if ( ! is_array( $journal ) || ( $metadata['file'] ?? '' ) !== $journal['main'] || get_post_meta( $id, '_wp_attached_file', true ) !== $journal['main'] ) {
			return $metadata;
		}

		$main = LocalImages::path( $journal['main'] );
		if ( ! $main ) {
			return $metadata;
		}
		$source = dirname( $main ) . '/' . wp_basename( $journal['source'] );
		if ( $journal['source'] !== LocalImages::relative( $source ) ) {
			return $metadata;
		}
		clearstatcache( true, $source );
		if ( file_exists( $source ) || is_link( $source ) ) {
			return $metadata;
		}

		$stored = wp_get_attachment_metadata( $id, true );
		if ( ! is_array( $stored ) || ( $stored['file'] ?? '' ) !== $journal['main'] ) {
			return $metadata;
		}
		$cleaned = $stored;
		foreach ( $journal['references'] as $key => $value ) {
			if ( in_array( $key, array( 'original_image', 'source_image' ), true ) && ( $stored[ $key ] ?? '' ) === $value && LocalImages::sibling( $journal['main'], $value ) === $journal['source'] ) {
				unset( $cleaned[ $key ] );
				if ( ( $metadata[ $key ] ?? '' ) === $value ) {
					unset( $metadata[ $key ] );
				}
			}
		}

		$this->reconciling[ $id ] = true;
		try {
			if ( $cleaned !== $stored ) {
				// Compare against the metadata read above so a concurrent editor keeps its changes.
				update_post_meta( $id, '_wp_attachment_metadata', wp_slash( $cleaned ), $stored );
			}
			if ( $cleaned === wp_get_attachment_metadata( $id, true ) ) {
				delete_post_meta( $id, self::JOURNAL, $journal );
			}
		} finally {
			unset( $this->reconciling[ $id ] );
		}
		return $metadata;
	}


	public function discard( int $id, string $rejected, array $main ): void {
		$relative = LocalImages::relative( $rejected );
		$metadata = wp_get_attachment_metadata( $id, true );
		if ( ! $relative || ! is_array( $metadata ) || $rejected !== LocalImages::path( $relative ) || $rejected === $main['path'] || ! $this->local_storage( $id, $main ) ) {
			return;
		}
		$image = LocalImages::inspect( $rejected );
		$used = array_merge( array( $metadata['original_image'] ?? '', $metadata['source_image'] ?? '' ), array_column( $metadata['sizes'] ?? array(), 'file' ) );
		if ( $image && 1 === $image['fingerprint'][5] && ! in_array( wp_basename( $rejected ), $used, true ) && ! $this->has_reference( $id, $relative ) ) {
			$this->delete( $rejected );
		}
	}

	private function delete( string $file ): bool {
		// Do not permit a wp_delete_file filter to redirect this operation to another file.
		$guard = static fn( $path ) => $path === $file ? $path : '';
		add_filter( 'wp_delete_file', $guard, PHP_INT_MAX );
		try {
			$removed = wp_delete_file( $file );
		} finally {
			remove_filter( 'wp_delete_file', $guard, PHP_INT_MAX );
		}
		clearstatcache( true, $file );
		return $removed && ! file_exists( $file );
	}


	private function matches_source( string $path, array $upload ): bool {
		$image = LocalImages::inspect( $path );
		return $image && 1 === $image['fingerprint'][5] && $upload['fingerprint'] === $image['fingerprint'];
	}

	private function offload_active(): bool {
		$active = array_merge( (array) get_option( 'active_plugins' ), array_keys( (array) get_site_option( 'active_sitewide_plugins', array() ) ) );
		$offload = array( 'amazon-s3-and-cloudfront', 'amazon-s3-and-cloudfront-pro', 'ilab-media-tools', 'stateless' );
		return (bool) array_intersect( array_map( 'dirname', $active ), $offload );
	}

	private function local_storage( int $id, array $main ): bool {
		$base_url = trailingslashit( wp_get_upload_dir()['baseurl'] );
		$expected = $base_url . $main['relative'];
		return get_attached_file( $id ) === $main['path']
			&& rawurldecode( (string) wp_get_attachment_url( $id ) ) === rawurldecode( $expected );
	}

	private function variants_exist( int $id, array $metadata, array $main, string $source, array $upload, array $settings ): bool {
		require_once ABSPATH . 'wp-admin/includes/image.php';
		$variants = $metadata['sizes'] ?? array();
		if ( ! is_array( $variants ) ) {
			return false;
		}
		foreach ( $variants as $variant ) {
			$relative = LocalImages::sibling( $main['relative'], $variant['file'] ?? null );
			$image = $relative ? LocalImages::inspect( LocalImages::path( $relative ) ) : null;
			if ( $source === $relative || ! $image || $image['width'] !== (int) ( $variant['width'] ?? 0 ) || $image['height'] !== (int) ( $variant['height'] ?? 0 ) || $image['mime'] !== ( $variant['mime-type'] ?? '' ) ) {
				return false;
			}
		}

		$registered = apply_filters( 'intermediate_image_sizes_advanced', wp_get_registered_image_subsizes(), $metadata, $id );
		foreach ( $this->policy->sizes( $registered, $settings ) as $name => $size ) {
			$required = image_resize_dimensions( $upload['width'], $upload['height'], $size['width'], $size['height'], $size['crop'] );
			$rotated = image_resize_dimensions( $upload['height'], $upload['width'], $size['width'], $size['height'], $size['crop'] );
			if ( ! isset( $variants[ $name ] ) && $required && ( empty( $upload['orientation'] ) || $upload['orientation'] < 5 || $rotated ) ) {
				return false;
			}
		}

		return true;
	}

	private function has_reference( int $id, string $source ): bool {
		global $wpdb;
		$basename = wp_basename( $source );
		$path = '%' . $wpdb->esc_like( $source ) . '%';
		$name = '%' . $wpdb->esc_like( $basename ) . '%';
		$encoded = '%' . $wpdb->esc_like( rawurlencode( $basename ) ) . '%';

		// Native attachment pointers and common direct references in content and post metadata.
		$shared = $wpdb->get_var( $wpdb->prepare(
			"SELECT meta_id FROM {$wpdb->postmeta} WHERE post_id <> %d
			 AND (meta_value = %s OR meta_value LIKE %s OR meta_value LIKE %s
			  OR (meta_key IN ('_wp_attachment_metadata', '_wp_attachment_backup_sizes', '_wp_sideloaded_file') AND meta_value LIKE %s))
			 LIMIT 1",
			$id, $basename, $path, $encoded, $name
		) );
		if ( null !== $shared || $wpdb->last_error ) {
			return true;
		}
		$shared = $wpdb->get_var( $wpdb->prepare(
			"SELECT ID FROM {$wpdb->posts} WHERE post_content LIKE %s OR post_excerpt LIKE %s
			  OR post_content LIKE %s OR post_excerpt LIKE %s LIMIT 1",
			$path, $path, $encoded, $encoded
		) );
		return null !== $shared || '' !== $wpdb->last_error;
	}
}
