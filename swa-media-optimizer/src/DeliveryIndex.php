<?php

namespace StudioWeAre\MediaOptimizer;

defined( 'ABSPATH' ) || exit;

final class DeliveryIndex {
	public const SCHEMA = 'swa_delivery_schema';
	public const CURSOR = 'swa_delivery_migration';
	public const DISABLED = '_swa_delivery_disabled';
	public const MIGRATE = 'swa_delivery_migrate';

	private array $lookups = array();

	public static function table(): string {
		global $wpdb;
		return $wpdb->prefix . 'swa_delivery';
	}

	public static function install(): void {
		if ( '1' === get_option( self::SCHEMA ) ) {
			return;
		}
		global $wpdb;
		require_once ABSPATH . 'wp-admin/includes/upgrade.php';
		$table = self::table();
		$charset = $wpdb->get_charset_collate();
		dbDelta( "CREATE TABLE $table (
			digest char(64) NOT NULL,
			attachment_id bigint(20) unsigned NOT NULL,
			source text NOT NULL,
			target text NOT NULL,
			PRIMARY KEY  (digest,attachment_id),
			KEY attachment_id (attachment_id)
		) $charset;" );
		if ( $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $table ) ) ) === $table ) {
			add_option( self::CURSOR, 0, '', false );
			add_option( 'swa_delivery_repaired', 0, '', false );
			update_option( self::SCHEMA, '1' );
		}
	}

	public static function enqueue(): void {
		if ( false !== get_option( self::CURSOR ) && ! wp_next_scheduled( self::MIGRATE ) ) {
			wp_schedule_single_event( time() + 10, self::MIGRATE );
		}
	}

	public function migrate(): void {
		global $wpdb;
		$cursor = get_option( self::CURSOR );
		if ( false === $cursor ) {
			return;
		}
		$ids = $wpdb->get_col( $wpdb->prepare(
			"SELECT p.ID FROM {$wpdb->posts} p WHERE p.ID > %d AND p.post_type = 'attachment'
			AND EXISTS (SELECT 1 FROM {$wpdb->postmeta} m WHERE m.post_id = p.ID AND m.meta_key IN (%s,%s))
			ORDER BY p.ID LIMIT 25", $cursor, ExistingMedia::RECORD, Processing::RECORD
		) );
		if ( $wpdb->last_error ) {
			self::enqueue();
			return;
		}
		foreach ( $ids as $id ) {
			$result = $this->repair( (int) $id, 'migrate' );
			if ( is_wp_error( $result ) ) {
				self::enqueue();
				return;
			}
			update_option( self::CURSOR, (int) $id, false );
		}
		if ( count( $ids ) < 25 ) {
			delete_option( self::CURSOR );
			update_option( 'swa_delivery_generation', wp_generate_uuid4(), false );
			DeliveryCache::queue();
		} else {
			self::enqueue();
		}
	}

	public function remove( int $id ): void {
		global $wpdb;
		if ( '1' === get_option( self::SCHEMA ) ) {
			$wpdb->delete( self::table(), array( 'attachment_id' => $id ), array( '%d' ) );
		}
		$this->lookups = array();
	}

	public function plan( int $id ): array {
		$info = wp_get_attachment_metadata( $id, true );
		$current = get_post_meta( $id, '_wp_attached_file', true );
		$revision = get_post_meta( $id, ExistingMedia::RECORD, true );
		$upload = get_post_meta( $id, Processing::RECORD, true );
		$plan = array( 'map' => array(), 'issues' => array(), 'metadata' => null, 'original' => $info, 'file' => $current );
		if ( 'pending' === ( $upload['status'] ?? '' ) ) {
			$plan['issues'][] = __( 'Upload finalization is incomplete.', 'swa-media-optimizer' );
			return $plan;
		}
		if ( ! is_array( $info ) || ! is_string( $current ) || $current !== ( $info['file'] ?? '' ) || ! $current ) {
			$plan['issues'][] = __( 'Attachment file and metadata disagree or are unavailable.', 'swa-media-optimizer' );
			return $plan;
		}
		if ( ! LocalImages::path( $current ) || Delivery::url_path( (string) wp_get_attachment_url( $id ), '' ) !== $current ) {
			$plan['issues'][] = __( 'Main file missing or managed outside local uploads.', 'swa-media-optimizer' );
			return $plan;
		}

		$pairs = array();
		if ( ! empty( $revision['complete'] ) && empty( $revision['restoring'] ) && $current === ( $revision['after']['file'] ?? null ) ) {
			$before = $revision['before']['metadata'];
			$pairs[] = array( $before['file'], $current, $info );
			$original = LocalImages::sibling( $before['file'], $before['original_image'] ?? null );
			if ( $original && ! empty( $before['width'] ) && ! empty( $before['height'] ) ) {
				$pairs[] = array( $original, $current, $info );
			}
			foreach ( $before['sizes'] ?? array() as $name => $old ) {
				$new = $info['sizes'][ $name ] ?? array();
				$expected = $revision['after']['metadata']['sizes'][ $name ] ?? array();
				// The journal identifies the crop. A missing metadata entry can be restored from that journal.
				if ( empty( $new['file'] ) && ! empty( $expected['file'] ) ) {
					$new = $expected;
				}
				if ( ( $new['file'] ?? null ) !== ( $expected['file'] ?? null ) ) {
					continue;
				}
				$pairs[] = array(
					LocalImages::sibling( $before['file'], $old['file'] ?? null ),
					LocalImages::sibling( $current, $new['file'] ?? null ),
					$new,
				);
				if ( ! isset( $info['sizes'][ $name ] ) && $this->matching_image( LocalImages::sibling( $current, $new['file'] ?? null ), $new ) ) {
					$info['sizes'][ $name ] = $new;
				}
			}
		} elseif ( 'optimized' === ( $upload['status'] ?? '' ) ) {
			$pairs[] = array( $upload['file'] ?? null, $current, $info );
		} elseif ( $revision ) {
			$plan['issues'][] = __( 'Optimization history does not match the current attachment.', 'swa-media-optimizer' );
		}

		foreach ( $info['sizes'] ?? array() as $name => $size ) {
			$file = LocalImages::sibling( $current, $size['file'] ?? null );
			$image = $file ? LocalImages::inspect( LocalImages::path( $file ) ) : null;
			if ( ! $image || wp_check_filetype( $file )['type'] !== $image['mime'] ) {
				$plan['issues'][] = sprintf( __( 'Missing or invalid intermediate size: %s', 'swa-media-optimizer' ), $name );
				continue;
			}
			$info['sizes'][ $name ] = array_replace( $size, array(
				'width' => $image['width'], 'height' => $image['height'],
				'mime-type' => $image['mime'], 'filesize' => $image['bytes'],
			) );
		}
		if ( ! empty( $revision['after']['metadata']['sizes'] ) && isset( $info['sizes'] ) ) {
			$order = array_intersect_key( $revision['after']['metadata']['sizes'], $info['sizes'] );
			$info['sizes'] = array_replace( $order, $info['sizes'] );
		}
		$ambiguous = array();
		foreach ( $pairs as [ $source, $target, $size ] ) {
			if ( ! $source || $source === $target || isset( $ambiguous[ $source ] ) ) {
				continue;
			}
			if ( ! $this->matching_image( $target, $size ) ) {
				$plan['issues'][] = sprintf( __( 'No verified optimized variant for %s.', 'swa-media-optimizer' ), $source );
				continue;
			}
			if ( isset( $plan['map'][ $source ] ) && $plan['map'][ $source ] !== $target ) {
				unset( $plan['map'][ $source ] );
				$ambiguous[ $source ] = true;
				$plan['issues'][] = sprintf( __( 'Competing optimized variants for %s.', 'swa-media-optimizer' ), $source );
				continue;
			}
			$plan['map'][ $source ] = $target;
		}
		if ( $info !== $plan['original'] ) {
			$plan['metadata'] = $info;
		}
		return $plan;
	}

	private function matching_image( ?string $target, array $size ): bool {
		$image = $target ? LocalImages::inspect( LocalImages::path( $target ) ) : null;
		return $image && isset( MediaPolicy::MIMES[ $image['mime'] ] )
			&& wp_check_filetype( $target )['type'] === $image['mime']
			&& $image['width'] === (int) ( $size['width'] ?? 0 ) && $image['height'] === (int) ( $size['height'] ?? 0 );
	}

	public function repair( int $id, string $mode ): array|\WP_Error {
		global $wpdb;
		$table = self::table();
		if ( '1' !== get_option( self::SCHEMA ) ) {
			return new \WP_Error( 'save', __( 'The delivery index is unavailable.', 'swa-media-optimizer' ) );
		}
		$base = wp_get_upload_dir()['basedir'];
		$lock = ! wp_is_stream( $base ) && is_dir( $base ) ? @fopen( $base, 'r' ) : false;
		if ( $lock && ! flock( $lock, LOCK_EX | LOCK_NB ) ) {
			fclose( $lock );
			return new \WP_Error( 'busy', __( 'Media processing is already in progress. Try again shortly.', 'swa-media-optimizer' ) );
		}
		try {
			if ( 'attachment' !== get_post_type( $id ) ) {
				return array( 'status' => 'skipped', 'changes' => 0, 'issues' => array() );
			}
			clean_post_cache( $id );
			$rows = $wpdb->get_results( $wpdb->prepare( "SELECT source, target FROM $table WHERE attachment_id = %d", $id ), ARRAY_A );
			if ( $wpdb->last_error ) {
				return new \WP_Error( 'save', __( 'The delivery index could not be read.', 'swa-media-optimizer' ) );
			}
			$old = array_column( $rows, 'target', 'source' );
			$disabled = (bool) get_post_meta( $id, self::DISABLED, true );
			$undo = 'undo' === $mode;
			if ( $disabled && in_array( $mode, array( 'auto', 'migrate' ), true ) ) {
				return array( 'status' => 'skipped', 'changes' => 0, 'issues' => array() );
			}
			$plan = $undo ? array( 'map' => array(), 'issues' => array(), 'metadata' => null ) : $this->plan( $id );
			if ( $undo ) {
				foreach ( $old as $source => $target ) {
					if ( ! LocalImages::path( $source ) ) {
						$plan['map'][ $source ] = $target;
						$plan['issues'][] = sprintf( __( 'Cannot undo delivery for a missing original: %s', 'swa-media-optimizer' ), $source );
					}
				}
				// Keep the attachment active if any alias still needs to serve its missing original.
				if ( $plan['map'] ) {
					return array( 'status' => 'skipped', 'changes' => 0, 'issues' => $plan['issues'] );
				}
			}
			$changes = count( array_diff_assoc( $plan['map'], $old ) ) + count( array_diff_key( $old, $plan['map'] ) );
			$report = array( 'status' => 'skipped', 'changes' => $changes, 'issues' => $plan['issues'], 'map' => $plan['map'], 'metadata' => in_array( $mode, array( 'simulate', 'repair' ), true ) && null !== $plan['metadata'] );
			if ( 'simulate' === $mode ) {
				$report['sizes'] = array();
				foreach ( $plan['metadata']['sizes'] ?? array() as $name => $meta ) {
					if ( ( $plan['original']['sizes'][ $name ] ?? null ) !== $meta ) {
						$report['sizes'][ $name ] = $meta['file'] . ' · ' . $meta['width'] . ' × ' . $meta['height'] . ' · ' . $meta['mime-type'];
					}
				}
				return $report;
			}
			if ( 'repair' === $mode && $plan['metadata'] ) {
				$metadata = apply_filters( 'wp_update_attachment_metadata', $plan['metadata'], $id );
				if ( $metadata !== $plan['metadata'] || get_post_meta( $id, '_wp_attached_file', true ) !== $plan['file']
					|| ! update_post_meta( $id, '_wp_attachment_metadata', wp_slash( $metadata ), $plan['original'] )
					|| $metadata !== wp_get_attachment_metadata( $id, true ) ) {
					return new \WP_Error( 'save', __( 'WordPress could not save the media changes. You can retry the operation.', 'swa-media-optimizer' ) );
				}
			}
			foreach ( array_diff_assoc( $plan['map'], $old ) as $source => $target ) {
				if ( false === $wpdb->replace( $table, array( 'digest' => hash( 'sha256', $source ), 'attachment_id' => $id, 'source' => $source, 'target' => $target ), array( '%s', '%d', '%s', '%s' ) ) ) {
					return new \WP_Error( 'save', __( 'The delivery index could not be saved.', 'swa-media-optimizer' ) );
				}
			}
			foreach ( array_diff_key( $old, $plan['map'] ) as $source => $target ) {
				$wpdb->delete( $table, array( 'digest' => hash( 'sha256', $source ), 'attachment_id' => $id ), array( '%s', '%d' ) );
				if ( $wpdb->last_error ) {
					return new \WP_Error( 'save', __( 'The delivery index could not be saved.', 'swa-media-optimizer' ) );
				}
			}
			if ( $undo && $old ) {
				update_post_meta( $id, self::DISABLED, 1 );
			} elseif ( 'repair' === $mode && $disabled ) {
				delete_post_meta( $id, self::DISABLED );
			}
			$this->lookups = array();
			$this->record_disk_change( $id );
			if ( $changes && 'migrate' !== $mode ) {
				update_option( 'swa_delivery_generation', wp_generate_uuid4(), false );
			}
			$report['status'] = $changes || ( 'repair' === $mode && $plan['metadata'] ) ? 'repaired' : 'skipped';
			if ( 'repaired' === $report['status'] ) {
				DeliveryCache::log( 'delivery-update: ' . $id . ' (' . $changes . ')', false );
			}
			$repair_count = count( array_diff_assoc( $plan['map'], $old ) );
			if ( $repair_count ) {
				if ( 'repair' === $mode ) {
					$wpdb->query( $wpdb->prepare( "UPDATE {$wpdb->options} SET option_value = CAST(option_value AS SIGNED) + %d WHERE option_name = %s", $repair_count, 'swa_delivery_repaired' ) );
					wp_cache_delete( 'swa_delivery_repaired', 'options' );
				}
			}
			return $report;
		} finally {
			if ( $lock ) {
				fclose( $lock );
			}
		}
	}

	private function record_disk_change( int $id ): void {
		$upload = get_post_meta( $id, Processing::RECORD, true );
		$revision = get_post_meta( $id, ExistingMedia::RECORD, true );
		$files = array();
		$saved = 0;
		if ( ! empty( $revision['complete'] ) ) {
			$files = $revision['created_files'] ?? array();
		}
		if ( 'optimized' === ( $upload['status'] ?? '' ) ) {
			$main = $revision['before']['file'] ?? get_post_meta( $id, '_wp_attached_file', true );
			$files[] = $main;
			$saved = empty( $upload['original_removed'] ) ? 0 : (int) ( $upload['bytes'] ?? 0 );
		}
		// Record only main-file replacements and additional files named in a revision.
		foreach ( array_unique( $files ) as $file ) {
			$path = $file ? LocalImages::path( $file ) : null;
			$saved -= $path ? (int) @filesize( $path ) : 0;
		}
		if ( $files ) {
			update_post_meta( $id, '_swa_delivery_disk_delta', $saved );
		}
	}

	public function lookup( string $source ): ?array {
		global $wpdb;
		$key = get_current_blog_id() . ':' . $source;
		if ( array_key_exists( $key, $this->lookups ) ) {
			return $this->lookups[ $key ];
		}
		$this->lookups[ $key ] = null;
		if ( '1' !== get_option( self::SCHEMA ) ) {
			return null;
		}
		$table = self::table();
		$rows = $wpdb->get_results( $wpdb->prepare( "SELECT attachment_id, source, target FROM $table WHERE digest = %s LIMIT 2", hash( 'sha256', $source ) ), ARRAY_A );
		if ( 1 !== count( $rows ?? array() ) || $source !== $rows[0]['source'] ) {
			return null;
		}
		$row = $rows[0];
		$id = (int) $row['attachment_id'];
		if ( get_post_meta( $id, self::DISABLED, true ) || 'trash' === get_post_status( $id ) ) {
			return null;
		}
		$metadata = wp_get_attachment_metadata( $id, true );
		$main = $metadata['file'] ?? '';
		if ( ! $main || $main !== get_post_meta( $id, '_wp_attached_file', true ) ) {
			return null;
		}
		$target = $row['target'];
		$size = $target === $main ? $metadata : null;
		foreach ( $metadata['sizes'] ?? array() as $candidate ) {
			if ( $target === LocalImages::sibling( $main, $candidate['file'] ?? null ) ) {
				$size = $candidate;
				break;
			}
		}
		if ( $size && $this->matching_image( $target, $size ) ) {
			$old = get_post_meta( $id, ExistingMedia::RECORD, true )['before']['metadata'] ?? array();
			$previous = get_post_meta( $id, Processing::RECORD, true );
			if ( $source === ( $old['file'] ?? null ) ) {
				$previous = $old;
			} elseif ( ! empty( $old['file'] ) ) {
				foreach ( $old['sizes'] ?? array() as $old_size ) {
					if ( $source === LocalImages::sibling( $old['file'], $old_size['file'] ?? null ) ) {
						$previous = $old_size;
						break;
					}
				}
			}
			$this->lookups[ $key ] = $row + array( 'width' => (int) $size['width'], 'height' => (int) $size['height'], 'mime' => wp_check_filetype( $target )['type'], 'old_width' => (int) ( $previous['width'] ?? 0 ), 'old_height' => (int) ( $previous['height'] ?? 0 ) );
		}
		return $this->lookups[ $key ];
	}
}
