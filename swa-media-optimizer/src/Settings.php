<?php

namespace StudioWeAre\MediaOptimizer;

defined( 'ABSPATH' ) || exit;

final class Settings {
	public const OPTION = 'swa_media_optimizer';
	public const PRESETS = array( 1280, 1600, 1920, 2048, 2560, 3840 );
	public const FORMATS = array( 'jpeg', 'png', 'webp', 'avif', 'heic' );

	public static function defaults(): array {
		return array(
			'enabled'             => true,
			'limit'               => 1920,
			'format'              => 'webp',
			'quality_jpeg'        => 82,
			'quality_webp'        => 80,
			'quality_avif'        => 65,
			'keep_original'       => false,
			'sources'             => array( 'jpeg', 'png' ),
			'browser'             => true,
			'fallback'            => 'webp',
			'strip_metadata'      => true,
			'preserve_animation'  => true,
			'protect_weight'      => true,
			'excluded_mimes'      => array(),
			'minimum_kb'          => 0,
			'log_errors'          => false,
			'disabled_sizes'      => array(),
			'delete_plugin_data'  => false,
			'delivery_enabled'    => true,
			'delivery_builders'   => true,
			'delivery_auto'       => true,
			'delivery_purge'      => true,
			'delivery_keep_urls'  => true,
			'delivery_diagnostic' => false,
			'delivery_log'        => 'off',
			'delivery_exclude_files' => array(),
			'delivery_exclude_pages' => array(),
		);
	}

	public static function install(): void {
		add_option( self::OPTION, self::defaults() );
	}

	public static function get(): array {
		return wp_parse_args( (array) get_option( self::OPTION, array() ), self::defaults() );
	}

	public static function sanitize( $input ): array {
		if ( ! is_array( $input ) || empty( $input['submitted'] ) ) {
			return self::get();
		}
		if ( ! empty( $input['reset'] ) ) {
			return self::defaults();
		}

		$current = self::get();
		foreach ( self::defaults() as $key => $default ) {
			if ( is_bool( $default ) ) {
				$current[ $key ] = ! empty( $input[ $key ] );
			}
		}

		foreach ( array( 'format' => array( 'webp', 'avif', 'original' ), 'fallback' => array( 'webp', 'original', 'report' ), 'delivery_log' => array( 'off', 'errors', 'changes' ) ) as $key => $choices ) {
			if ( isset( $input[ $key ] ) && in_array( $input[ $key ], $choices, true ) ) {
				$current[ $key ] = $input[ $key ];
			}
		}

		$limit = $input['limit_mode'] ?? null;
		if ( 'custom' === $limit ) {
			$current['limit'] = self::number( $input['limit_custom'] ?? null, 1, 20000, 'limit', $current['limit'] );
		} elseif ( '0' === $limit || in_array( $limit, array_map( 'strval', self::PRESETS ), true ) ) {
			$current['limit'] = (int) $limit;
		}

		foreach ( array( 'quality_jpeg', 'quality_webp', 'quality_avif' ) as $key ) {
			$current[ $key ] = self::number( $input[ $key ] ?? null, 1, 100, 'quality', $current[ $key ] );
		}
		$current['minimum_kb'] = self::number( $input['minimum_kb'] ?? null, 0, 1048576, 'minimum', $current['minimum_kb'] );
		$current['sources'] = array_values( array_intersect( self::FORMATS, self::keys( $input['sources'] ?? array() ) ) );
		$registered_sizes = array_keys( wp_get_registered_image_subsizes() );
		$unregistered = array_diff( $current['disabled_sizes'], $registered_sizes );
		$current['disabled_sizes'] = array_values( array_unique( array_merge( $unregistered, array_intersect( $registered_sizes, self::keys( $input['disabled_sizes'] ?? array() ) ) ) ) );

		$mimes = is_string( $input['excluded_mimes'] ?? null ) ? preg_split( '/[\s,]+/', strtolower( $input['excluded_mimes'] ) ) : array();
		$current['excluded_mimes'] = array_values( array_unique( array_filter( $mimes, static fn( $mime ) => preg_match( '~^image/[a-z0-9][a-z0-9.+-]{0,62}$~D', $mime ) ) ) );

		foreach ( array( 'files', 'pages' ) as $type ) {
			$key = 'delivery_exclude_' . $type;
			if ( is_string( $input[ $key ] ?? null ) ) {
				$paths = preg_split( '/\R/', substr( $input[ $key ], 0, 10000 ) );
				$current[ $key ] = array_values( array_unique( array_filter( array_map( static function ( string $path ) use ( $type ): string {
					$path = rawurldecode( trim( $path ) );
					if ( '' === $path || preg_match( '~[\\\\:\x00-\x1f?#]|(^|/)\.{1,2}(/|$)|//~', $path ) ) {
						return '';
					}
					return 'pages' === $type ? '/' . ltrim( $path, '/' ) : ltrim( $path, '/' );
				}, $paths ) ) ) );
			}
		}

		return $current;
	}

	private static function keys( $values ): array {
		return array_map( 'sanitize_key', array_filter( (array) $values, 'is_string' ) );
	}

	private static function number( $value, int $min, int $max, string $key, int $old ): int {
		$valid = is_scalar( $value ) ? filter_var( $value, FILTER_VALIDATE_INT, array( 'options' => array( 'min_range' => $min, 'max_range' => $max ) ) ) : false;
		if ( false !== $valid ) {
			return $valid;
		}
		add_settings_error( self::OPTION, $key, sprintf(
			/* translators: 1: minimum value, 2: maximum value. */
			__( 'Enter a whole number between %1$d and %2$d. The previous value was kept.', 'swa-media-optimizer' ),
			$min,
			$max
		) );
		return $old;
	}
}
