<?php

namespace StudioWeAre\MediaOptimizer;

defined( 'ABSPATH' ) || exit;

final class MediaPolicy {
	public const MIMES = array(
		'image/jpeg'          => 'jpeg',
		'image/png'           => 'png',
		'image/webp'          => 'webp',
		'image/avif'          => 'avif',
		'image/heic'          => 'heic',
		'image/heif'          => 'heic',
		'image/heic-sequence' => 'heic',
		'image/heif-sequence' => 'heic',
		'image/gif'           => 'gif',
	);

	private array $encoders = array();

	public function eligible( string $mime, int $bytes, array $settings ): bool {
		return isset( self::MIMES[ $mime ] )
			&& ! in_array( $mime, $settings['excluded_mimes'], true )
			&& $bytes >= (int) $settings['minimum_kb'] * 1024;
	}

	public function target( string $mime, array $settings, bool $browser = false ): ?string {
		if ( 'original' === $settings['format'] || ! in_array( self::MIMES[ $mime ] ?? '', $settings['sources'], true ) ) {
			return null;
		}

		$target = 'image/' . $settings['format'];
		if ( $target === $mime ) {
			return null;
		}
		if ( $browser || $this->encoder( $target ) ) {
			return $target;
		}
		if ( 'image/avif' === $target && 'webp' === $settings['fallback'] && 'image/webp' !== $mime && $this->encoder( 'image/webp' ) ) {
			return 'image/webp';
		}
		if ( 'report' === $settings['fallback'] ) {
			$this->log( 'encoder-unavailable: ' . $target );
		}
		return null;
	}

	public function encoder( string $mime ): bool {
		return $this->encoders[ $mime ] ??= wp_image_editor_supports( array( 'mime_type' => $mime ) );
	}

	public function animated( string $path, string $mime ): bool {
		if ( 'image/gif' === $mime || str_ends_with( $mime, '-sequence' ) ) {
			// Conservatively keep GIFs on server editors, including GIFs with an unknown frame count.
			return true;
		}
		if ( 'image/webp' === $mime ) {
			$header = is_readable( $path ) ? @file_get_contents( $path, false, null, 0, 21 ) : false;
			return ! is_string( $header ) || strlen( $header ) < 21 || ( 'VP8X' === substr( $header, 12, 4 ) && ( ord( $header[20] ) & 2 ) !== 0 );
		}
		if ( 'image/png' === $mime || 'image/avif' === $mime ) {
			return $this->may_contain_frames( $path, $mime );
		}
		return false;
	}

	private function may_contain_frames( string $path, string $mime ): bool {
		// APNG declares acTL before the first IDAT. AVIF sequences declare avis in ftyp.
		$header = is_readable( $path ) ? @file_get_contents( $path, false, null, 0, 65536 ) : false;
		if ( ! is_string( $header ) || strlen( $header ) < 16 ) {
			return true;
		}
		if ( 'image/avif' === $mime ) {
			$length = unpack( 'N', substr( $header, 0, 4 ) )[1];
			if ( 'ftyp' !== substr( $header, 4, 4 ) || $length < 16 || $length > strlen( $header ) ) {
				return true;
			}
			return in_array( 'avis', str_split( substr( $header, 8, $length - 8 ), 4 ), true );
		}

		$length = strlen( $header );
		for ( $offset = 8; $offset + 8 <= $length; $offset += 12 + $size ) {
			$size = unpack( 'N', substr( $header, $offset, 4 ) )[1];
			$type = substr( $header, $offset + 4, 4 );
			if ( 'acTL' === $type ) {
				return true;
			}
			if ( 'IDAT' === $type ) {
				return false;
			}
		}
		return true;
	}

	public function sizes( array $sizes, array $settings ): array {
		$sizes = array_diff_key( $sizes, array_fill_keys( $settings['disabled_sizes'], true ) );
		$limit = (int) $settings['limit'];
		if ( $limit ) {
			$sizes = array_filter( $sizes, static fn( $size ) => max( $size['width'], $size['height'] ) <= $limit );
		}
		return $sizes;
	}

	public function log( string $message ): void {
		if ( Settings::get()['log_errors'] ) {
			error_log( '[swa-media-optimizer] ' . $message );
		}
	}
}
