<?php

namespace StudioWeAre\MediaOptimizer;

defined( 'ABSPATH' ) || exit;

final class ExistingMedia {
	public const RECORD = '_swa_media_optimizer_revision';

	public function __construct( private MediaPolicy $policy ) {}

	public function run( int $id, bool $restore ): array|\WP_Error {
		$base = wp_get_upload_dir()['basedir'];
		// The lock stays on the same inode when the attachment switches files.
		$lock = ! wp_is_stream( $base ) && is_dir( $base ) ? @fopen( $base, 'r' ) : false;
		if ( ! $lock ) {
			return $this->error( 'local' );
		}
		try {
			if ( ! flock( $lock, LOCK_EX | LOCK_NB ) ) {
				return $this->error( 'busy' );
			}
			clean_post_cache( $id );
			if ( 'attachment' !== get_post_type( $id ) || ! current_user_can( 'edit_post', $id ) ) {
				return $this->error( 'changed' );
			}

			$current = $this->state( $id );
			$record = get_post_meta( $id, self::RECORD, true );
			if ( $record ) {
				return $this->reconcile( $id, $current, $record, $restore );
			}
			if ( $restore ) {
				return array( 'status' => 'skipped' );
			}
			return $this->optimize( $id, $current );
		} finally {
			fclose( $lock );
		}
	}

	/** Serve optimized files in WordPress content while preserving the saved markup and URLs. */
	public function content_image( string $html, string $context, int $id ): string {
		if ( ! $id ) {
			return $html;
		}
		$record = get_post_meta( $id, self::RECORD, true );
		if ( empty( $record['complete'] ) || ! empty( $record['restoring'] ) || $this->state( $id ) !== $record['after'] ) {
			return $html;
		}

		$tag = new \WP_HTML_Tag_Processor( $html );
		if ( ! $tag->next_tag( 'IMG' ) || $tag->get_attribute( 'srcset' ) ) {
			return $html;
		}
		$src = $tag->get_attribute( 'src' );
		if ( ! is_string( $src ) ) {
			return $html;
		}
		$before = $record['before']['metadata'];
		$after = $record['after']['metadata'];
		$base = trailingslashit( wp_get_upload_dir()['baseurl'] );
		$src = $this->url_key( $src );

		// Compare the complete local URL and preserve the selected crop.
		$old_sizes = $before['sizes'] ?? array();
		$new_sizes = $after['sizes'] ?? array();
		foreach ( array_keys( $old_sizes ) as $size ) {
			$old_sizes[ $size ]['file'] = LocalImages::sibling( $before['file'], $old_sizes[ $size ]['file'] ?? null );
			$new_sizes[ $size ]['file'] = LocalImages::sibling( $after['file'], $new_sizes[ $size ]['file'] ?? null );
		}
		$old_sizes['full'] = $before;
		$new_sizes['full'] = $after;
		foreach ( $old_sizes as $size => $old ) {
			$new = $new_sizes[ $size ];
			if ( ! $old['file'] || ! $new['file'] || $old['file'] === $new['file'] || $src !== $this->url_key( $base . $old['file'] ) || ! LocalImages::path( $new['file'] ) ) {
				continue;
			}
			$url = set_url_scheme( $base . implode( '/', array_map( 'rawurlencode', explode( '/', $new['file'] ) ) ) );
			$tag->set_attribute( 'src', $url );
			$dimensions = array( (int) $new['width'], (int) $new['height'] );
			if ( (int) $tag->get_attribute( 'width' ) === (int) $old['width'] && (int) $tag->get_attribute( 'height' ) === (int) $old['height'] ) {
				$tag->set_attribute( 'width', $dimensions[0] );
				$tag->set_attribute( 'height', $dimensions[1] );
			}
			$srcset = wp_calculate_image_srcset( $dimensions, $url, $after, $id );
			if ( $srcset ) {
				$tag->set_attribute( 'srcset', $srcset );
				if ( ! $tag->get_attribute( 'sizes' ) ) {
					$tag->set_attribute( 'sizes', wp_calculate_image_sizes( $dimensions, $url, $after, $id ) );
				}
			}
			return $tag->get_updated_html();
		}
		return $html;
	}

	private function url_key( string $url ): string {
		return (string) preg_replace( '~^https?:~i', '', rawurldecode( $url ) );
	}

	private function state( int $id ): array {
		return array(
			'file' => get_post_meta( $id, '_wp_attached_file', true ),
			'metadata' => wp_get_attachment_metadata( $id, true ),
			'mime' => get_post_mime_type( $id ),
		);
	}

	private function reconcile( int $id, array $current, array $record, bool $restore ): array|\WP_Error {
		$before = $record['before'];
		$after = $record['after'];
		$restoring = ! empty( $record['restoring'] );
		if ( $current !== $before && $current !== $after ) {
			// A partial write can be repaired, while an independent media edit must be preserved.
			if ( ! empty( $record['complete'] ) && ! $restoring ) {
				return $this->error( 'changed' );
			}
			foreach ( $current as $key => $value ) {
				if ( $value !== $before[ $key ] && $value !== $after[ $key ] ) {
					return $this->error( 'changed' );
				}
			}
		}

		if ( $restore || $restoring ) {
			foreach ( $record['previous_files'] as $file ) {
				if ( ! LocalImages::path( $file ) ) {
					return $this->error( 'backup' );
				}
			}
			if ( ! $restoring && ! update_post_meta( $id, self::RECORD, wp_slash( array_merge( $record, array( 'restoring' => true ) ) ) ) ) {
				return $this->error( 'save' );
			}
			if ( ! $this->publish( $id, $before ) || ! delete_post_meta( $id, self::RECORD ) ) {
				return $this->error( 'save' );
			}
			return array( 'status' => 'restored' );
		}

		if ( ! empty( $record['complete'] ) ) {
			return $current === $after ? array( 'status' => 'skipped' ) : $this->error( 'changed' );
		}
		return $this->complete( $id, $record );
	}

	private function optimize( int $id, array $before ): array|\WP_Error {
		$attachment_status = get_post_status( $id );
		if ( 'trash' === $attachment_status ) {
			return array( 'status' => 'skipped' );
		}
		$upload = get_post_meta( $id, Processing::RECORD, true );
		if ( 'pending' === ( $upload['status'] ?? '' ) && time() - (int) ( $upload['created'] ?? 0 ) < DAY_IN_SECONDS ) {
			return $this->error( 'busy' );
		}
		$metadata = $before['metadata'];
		$main = is_array( $metadata ) ? LocalImages::main( $id, $metadata ) : null;
		$settings = Settings::get();
		if ( ! $main || $main['mime'] !== $before['mime'] || ! $this->local_url( $id, $main['relative'] ) ) {
			return array( 'status' => 'skipped' );
		}
		if ( ! $this->eligible( $main, $settings ) ) {
			return array( 'status' => 'skipped' );
		}

		wp_raise_memory_limit( 'image' );
		$stem = 'swa-' . $id . '-' . wp_generate_password( 12, false, false );
		$created = array();
		$previous = array( $main['relative'] );
		$original = LocalImages::sibling( $main['relative'], $metadata['original_image'] ?? null );
		if ( $original && LocalImages::path( $original ) ) {
			$previous[] = $original;
		}
		$preferred = $this->policy->target( $main['mime'], $settings );
		$encoded = $this->encode( $main, $preferred, $settings, $stem );
		if ( is_wp_error( $encoded ) ) {
			return $encoded;
		}
		if ( $encoded ) {
			$created[] = $encoded['relative'];
			$metadata['file'] = $encoded['relative'];
			$metadata['width'] = $encoded['width'];
			$metadata['height'] = $encoded['height'];
			$metadata['filesize'] = $encoded['bytes'];
			unset( $metadata['original_image'] );
			if ( isset( $metadata['image_meta']['orientation'] ) ) {
				$metadata['image_meta']['orientation'] = 1;
			}
		}

		$processed = array();
		foreach ( $metadata['sizes'] ?? array() as $name => $size ) {
			$file = LocalImages::sibling( $main['relative'], $size['file'] ?? null );
			$path = $file ? LocalImages::path( $file ) : null;
			if ( ! $path ) {
				continue;
			}
			$previous[] = $file;
			if ( ! array_key_exists( $file, $processed ) ) {
				$image = LocalImages::inspect( $path );
				$converted = $image && $this->eligible( $image + array( 'path' => $path ), $settings )
					? $this->encode( $image + array( 'path' => $path ), $this->policy->target( $image['mime'], $settings ), $settings, $stem . '-' . count( $processed ) )
					: null;
				if ( is_wp_error( $converted ) ) {
					$this->discard( $created );
					return $converted;
				}
				$processed[ $file ] = $converted;
				if ( $converted ) {
					$created[] = $converted['relative'];
				}
			}
			$converted = $processed[ $file ];
			if ( $converted ) {
				$metadata['sizes'][ $name ] = array_replace( $size, array(
					'file' => wp_basename( $converted['relative'] ),
					'width' => $converted['width'],
					'height' => $converted['height'],
					'mime-type' => $converted['mime'],
					'filesize' => $converted['bytes'],
				) );
			}
		}
		if ( ! $created ) {
			return array( 'status' => 'skipped' );
		}
		$record = array(
			'before' => $before,
			'after' => array(
				'file' => $metadata['file'],
				'metadata' => $metadata,
				'mime' => $encoded['mime'] ?? $main['mime'],
			),
			'previous_files' => array_values( array_unique( $previous ) ),
			'created_files' => $created,
		);

		clean_post_cache( $id );
		if ( $before !== $this->state( $id ) || $main['fingerprint'] !== ( LocalImages::inspect( $main['path'] )['fingerprint'] ?? null ) ) {
			$this->discard( $created );
			return $this->error( 'changed' );
		}
		// Persist both states before modifying WordPress's file pointer, MIME or metadata.
		if ( ! add_post_meta( $id, self::RECORD, wp_slash( $record ), true ) ) {
			$this->discard( $created );
			return $this->error( 'save' );
		}
		return $this->complete( $id, $record );
	}

	private function complete( int $id, array $record ): array|\WP_Error {
		foreach ( $record['created_files'] as $file ) {
			if ( ! LocalImages::path( $file ) ) {
				return $this->error( 'local' );
			}
		}
		if ( ! $this->publish( $id, $record['after'] ) ) {
			$this->publish( $id, $record['before'] );
			return $this->error( 'save' );
		}
		$record['complete'] = true;
		if ( ! update_post_meta( $id, self::RECORD, wp_slash( $record ) ) ) {
			return $this->error( 'save' );
		}
		return array( 'status' => 'optimized' );
	}

	private function publish( int $id, array $state ): bool {
		$current = $this->state( $id );
		if ( $current['file'] !== $state['file'] ) {
			$path = LocalImages::path( $state['file'] );
			if ( ! $path || ! update_attached_file( $id, $path ) ) {
				return false;
			}
		}
		if ( $current['metadata'] !== $state['metadata'] && ! wp_update_attachment_metadata( $id, wp_slash( $state['metadata'] ) ) ) {
			return false;
		}
		if ( $current['mime'] !== $state['mime'] && is_wp_error( wp_update_post( array( 'ID' => $id, 'post_mime_type' => $state['mime'] ), true ) ) ) {
			return false;
		}
		return $this->state( $id ) === $state;
	}

	private function local_url( int $id, string $file ): bool {
		$base = untrailingslashit( wp_get_upload_dir()['baseurl'] );
		$url = wp_get_attachment_url( $id );
		// Ignore an HTTP/HTTPS difference and compare the decoded URLs without query strings.
		return is_string( $url ) && untrailingslashit( $this->url_key( strtok( $url, '?#' ) ?: '' ) ) === $this->url_key( $base . '/' . $file );
	}

	private function eligible( array $image, array $settings ): bool {
		return $this->policy->eligible( $image['mime'], $image['bytes'], $settings )
			&& ( ! $settings['preserve_animation'] || ! $this->policy->animated( $image['path'], $image['mime'] ) );
	}

	private function encode( array $source, ?string $target, array $settings, string $stem ): array|\WP_Error|null {
		$limit = (int) $settings['limit'];
		$resize = $limit && max( $source['width'], $source['height'] ) > $limit;
		$jpeg = 'original' === $settings['format'] && 'image/jpeg' === $source['mime'];
		if ( ! $resize && ! $target && ! $jpeg ) {
			return null;
		}
		$mime = $target ?: $source['mime'];
		$extension = wp_get_default_extension_for_mime_type( $mime );
		if ( ! $extension || ! $this->policy->encoder( $mime ) ) {
			return $this->error( 'encode' );
		}
		$directory = dirname( $source['path'] );
		$destination = trailingslashit( $directory ) . wp_unique_filename( $directory, $stem . '.' . $extension );
		$quality = static fn( $value, string $type ) => $settings[ 'quality_' . ( MediaPolicy::MIMES[ $type ] ?? '' ) ] ?? $value;
		$strip = static fn() => (bool) $settings['strip_metadata'];
		$formats = static function ( array $formats, ?string $file ) use ( $destination, $mime ): array {
			if ( $file === $destination ) {
				unset( $formats[ $mime ] );
			}
			return $formats;
		};
		add_filter( 'wp_editor_set_quality', $quality, PHP_INT_MAX, 2 );
		add_filter( 'image_strip_meta', $strip, PHP_INT_MAX );
		add_filter( 'image_editor_output_format', $formats, PHP_INT_MAX, 2 );
		try {
			$editor = wp_get_image_editor( $source['path'] );
			if ( is_wp_error( $editor ) || is_wp_error( $editor->maybe_exif_rotate() )
				|| ( $resize && is_wp_error( $editor->resize( $limit, $limit ) ) ) ) {
				return $this->error( 'encode' );
			}
			$saved = $editor->save( $destination, $mime );
		} finally {
			remove_filter( 'wp_editor_set_quality', $quality, PHP_INT_MAX );
			remove_filter( 'image_strip_meta', $strip, PHP_INT_MAX );
			remove_filter( 'image_editor_output_format', $formats, PHP_INT_MAX );
		}
		$relative = LocalImages::relative( $destination );
		$image = ! is_wp_error( $saved ) && $relative && $destination === $saved['path'] ? LocalImages::inspect( LocalImages::path( $relative ) ) : null;
		if ( ! $image || $mime !== $image['mime'] || ( $limit && max( $image['width'], $image['height'] ) > $limit ) ) {
			$this->discard( array_filter( array( $relative ) ) );
			return $this->error( 'encode' );
		}
		if ( ! $resize && $settings['protect_weight'] && $image['bytes'] >= $source['bytes'] ) {
			$this->discard( array( $relative ) );
			return null;
		}
		return $image + array( 'relative' => $relative );
	}

	private function discard( array $files ): void {
		foreach ( $files as $file ) {
			$path = LocalImages::path( $file );
			if ( $path ) {
				wp_delete_file_from_directory( $path, wp_get_upload_dir()['basedir'] );
			}
		}
	}

	private function error( string $code ): \WP_Error {
		$messages = array(
			'local' => __( 'A local media file is unavailable.', 'swa-media-optimizer' ),
			'busy' => __( 'Media processing is already in progress. Try again shortly.', 'swa-media-optimizer' ),
			'changed' => __( 'The media changed after processing began. Its current state was preserved.', 'swa-media-optimizer' ),
			'backup' => __( 'A file needed for restoration is missing.', 'swa-media-optimizer' ),
			'save' => __( 'WordPress could not save the media changes. You can retry the operation.', 'swa-media-optimizer' ),
			'encode' => __( 'The server could not encode an image file.', 'swa-media-optimizer' ),
		);
		return new \WP_Error( $code, $messages[ $code ] );
	}
}
