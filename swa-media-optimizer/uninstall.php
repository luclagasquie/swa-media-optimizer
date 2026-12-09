<?php

defined( 'WP_UNINSTALL_PLUGIN' ) || exit;

$swa_remove_site_data = static function (): void {
	$options = get_option( 'swa_media_optimizer' );
	if ( is_array( $options ) && ! empty( $options['delete_plugin_data'] ) ) {
		delete_post_meta_by_key( '_swa_media_optimizer_upload' );
		delete_post_meta_by_key( '_swa_media_optimizer_cleanup' );
		delete_post_meta_by_key( '_swa_media_optimizer_revision' );
		global $wpdb;
		$wpdb->query( "DROP TABLE IF EXISTS {$wpdb->prefix}swa_delivery" );
		delete_post_meta_by_key( '_swa_delivery_disabled' );
		delete_post_meta_by_key( '_swa_delivery_disk_delta' );
		foreach ( array( 'swa_delivery_schema', 'swa_delivery_migration', 'swa_delivery_repaired', 'swa_delivery_last_audit', 'swa_delivery_generation' ) as $option ) {
			delete_option( $option );
		}
		delete_option( 'swa_media_optimizer' );
	}
};

if ( ! is_multisite() ) {
	$swa_remove_site_data();
	return;
}

for ( $swa_offset = 0; ; $swa_offset += 100 ) {
	$swa_sites = get_sites( array( 'fields' => 'ids', 'number' => 100, 'offset' => $swa_offset, 'orderby' => 'id' ) );
	foreach ( $swa_sites as $swa_site ) {
		switch_to_blog( $swa_site );
		try {
			$swa_remove_site_data();
		} finally {
			restore_current_blog();
		}
	}
	if ( count( $swa_sites ) < 100 ) {
		break;
	}
}
