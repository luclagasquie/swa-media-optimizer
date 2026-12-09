<?php

namespace StudioWeAre\MediaOptimizer;

defined( 'ABSPATH' ) || exit;

final class DeliveryCache {
	public const EVENT = 'swa_delivery_purge';
	private static bool $requested = false;

	public static function register(): void {
		add_action( self::EVENT, array( self::class, 'flush' ) );
		add_action( 'shutdown', static function (): void {
			if ( self::$requested ) {
				self::flush();
			}
		}, 99 );
		add_action( 'update_option_' . Settings::OPTION, static function ( $old, array $new ): void {
			foreach ( $new as $key => $value ) {
				if ( str_starts_with( $key, 'delivery_' ) && $value !== ( $old[ $key ] ?? Settings::defaults()[ $key ] ?? null ) ) {
					self::queue();
					break;
				}
			}
		}, 10, 2 );
	}

	public static function queue( int $id = 0, bool $batch = false ): void {
		if ( $id ) {
			clean_post_cache( $id );
		}
		if ( ! Settings::get()['delivery_purge'] ) {
			return;
		}
		if ( $batch ) {
			if ( ! wp_next_scheduled( self::EVENT ) ) {
				wp_schedule_single_event( time() + 15 * MINUTE_IN_SECONDS, self::EVENT );
			}
		} else {
			self::$requested = true;
		}
	}

	public static function flush(): void {
		self::$requested = false;
		if ( ! Settings::get()['delivery_purge'] ) {
			return;
		}
		wp_clear_scheduled_hook( self::EVENT );
		$callbacks = array(
			'WP Rocket (HTML)' => 'rocket_clean_domain',
			'WP Rocket (CSS)' => 'rocket_clean_minify',
			'WP Super Cache' => 'wp_cache_clear_cache',
			'W3 Total Cache' => 'w3tc_flush_all',
			'FlyingPress' => array( '\FlyingPress\Purge', 'purge_everything' ),
			'SiteGround Speed Optimizer' => 'sg_cachepress_purge_everything',
			'Autoptimize' => array( '\autoptimizeCache', 'clearall' ),
		);
		if ( has_action( 'litespeed_purge_all' ) ) {
			$callbacks['LiteSpeed Cache'] = static fn() => do_action( 'litespeed_purge_all', 'Media Optimizer' );
		}
		if ( Settings::get()['delivery_builders'] && did_action( 'elementor/loaded' ) && class_exists( '\Elementor\Plugin' ) && isset( \Elementor\Plugin::$instance->files_manager ) ) {
			$callbacks = array( 'Elementor' => array( \Elementor\Plugin::$instance->files_manager, 'clear_cache' ) ) + $callbacks;
		}
		foreach ( $callbacks as $name => $callback ) {
			if ( is_callable( $callback ) ) {
				try {
					$callback();
				} catch ( \Throwable $error ) {
					self::log( 'cache-error: ' . $name );
				}
			}
		}
		do_action( 'swa_media_optimizer_purge_delivery_caches' );
	}

	public static function log( string $message, bool $is_error = true ): void {
		$level = Settings::get()['delivery_log'];
		if ( 'changes' === $level || ( 'errors' === $level && $is_error ) ) {
			error_log( '[SWA Media Optimizer] ' . $message );
		}
	}
}
