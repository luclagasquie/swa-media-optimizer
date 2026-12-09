<?php

namespace StudioWeAre\MediaOptimizer;

defined( 'ABSPATH' ) || exit;

final class LocalImages {
	public static function relative( string $file ): ?string {
		$base = trailingslashit( wp_normalize_path( wp_get_upload_dir()['basedir'] ) );
		$file = wp_normalize_path( $file );
		if ( ! str_starts_with( $file, $base ) ) {
			return null;
		}
		return substr( $file, strlen( $base ) );
	}

	public static function path( string $relative ): ?string {
		return self::path_in( $relative, wp_get_upload_dir()['basedir'] );
	}

	public static function path_in( string $relative, string $base ): ?string {
		if ( '' === $relative || preg_match( '~(^|/)\.{1,2}(/|$)|[\\\\:\x00-\x1f]|^/|//~', $relative ) ) {
			return null;
		}
		if ( wp_is_stream( $base ) || ! is_dir( $base ) ) {
			return null;
		}
		$real_base = realpath( $base );
		$path = trailingslashit( $base ) . $relative;
		$real_path = realpath( $path );
		if ( false === $real_base || false === $real_path || wp_normalize_path( $real_path ) !== trailingslashit( wp_normalize_path( $real_base ) ) . $relative ) {
			return null;
		}
		// Reject even symlinks which point back to the same uploads volume.
		$part = $base;
		foreach ( explode( '/', $relative ) as $segment ) {
			$part .= '/' . $segment;
			if ( is_link( $part ) ) {
				return null;
			}
		}
		return is_file( $path ) && is_readable( $path ) ? $path : null;
	}

	public static function inspect( ?string $path ): ?array {
		if ( null === $path ) {
			return null;
		}
		clearstatcache( true, $path );
		$info = wp_getimagesize( $path );
		$stat = @stat( $path );
		if ( ! $info || ! $stat || empty( $info['mime'] ) || $info[0] < 1 || $info[1] < 1 || $stat['size'] < 1 ) {
			return null;
		}
		return array(
			'mime' => $info['mime'],
			'width' => $info[0],
			'height' => $info[1],
			'bytes' => $stat['size'],
			'fingerprint' => array( $stat['dev'], $stat['ino'], $stat['size'], $stat['mtime'], $stat['ctime'], $stat['nlink'] ),
		);
	}

	public static function sibling( string $file, $basename ): ?string {
		if ( ! is_string( $basename ) || '' === $basename || wp_basename( $basename ) !== $basename || str_contains( $basename, '\\' ) ) {
			return null;
		}
		$folder = dirname( $file );
		return '.' === $folder ? $basename : trailingslashit( $folder ) . $basename;
	}

	public static function main( int $id, array $metadata ): ?array {
		$relative = get_post_meta( $id, '_wp_attached_file', true );
		if ( ! is_string( $relative ) || $relative !== ( $metadata['file'] ?? '' ) ) {
			return null;
		}
		$path = self::path( $relative );
		$image = self::inspect( $path );
		if ( ! $image || (int) ( $metadata['width'] ?? 0 ) !== $image['width'] || (int) ( $metadata['height'] ?? 0 ) !== $image['height'] ) {
			return null;
		}
		$type = wp_check_filetype( $path )['type'];
		return $type === $image['mime'] ? $image + array( 'path' => $path, 'relative' => $relative ) : null;
	}
}
