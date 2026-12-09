<?php

namespace StudioWeAre\MediaOptimizer;

defined( 'ABSPATH' ) || exit;

final class MediaActions {
	public function __construct( private string $plugin_file, private ExistingMedia $media, private DeliveryIndex $index ) {}

	public function register(): void {
		add_action( 'wp_ajax_swa_media_queue', array( $this, 'queue' ) );
		add_action( 'wp_ajax_swa_media_process', array( $this, 'process' ) );
		add_action( 'wp_enqueue_media', array( $this, 'assets' ) );
		add_action( 'admin_enqueue_scripts', array( $this, 'attachment_assets' ) );
	}

	public function attachment_assets(): void {
		$screen = get_current_screen();
		if ( $screen && ( 'upload' === $screen->base || 'attachment' === $screen->post_type ) ) {
			$this->assets();
		}
	}

	public function assets(): void {
		if ( ! current_user_can( 'upload_files' ) || wp_script_is( 'swa-media-actions' ) ) {
			return;
		}
		wp_enqueue_script( 'swa-media-actions', plugins_url( 'assets/media-actions.js', $this->plugin_file ), array(), VERSION, true );
		wp_localize_script( 'swa-media-actions', 'swaMediaActions', array(
			'url' => admin_url( 'admin-ajax.php' ),
			'nonce' => wp_create_nonce( 'swa-media-actions' ),
			'sessionKey' => 'swa-media-batch:' . get_current_blog_id() . ':' . get_current_user_id(),
			'optimize' => __( 'Optimize image', 'swa-media-optimizer' ),
			'restore' => __( 'Restore previous version', 'swa-media-optimizer' ),
			'confirmRestore' => __( 'Restore the previous files for this image?', 'swa-media-optimizer' ),
			'confirmBatchRestore' => __( 'Restore images processed by the media library tools?', 'swa-media-optimizer' ),
			'confirmBatchOptimize' => __( 'Optimize existing images using the saved settings?', 'swa-media-optimizer' ),
			'confirmBatchRepair' => __( 'Apply verified reference and metadata repairs?', 'swa-media-optimizer' ),
			'confirmBatchUndo' => __( 'Undo delivery mappings where the original files remain available?', 'swa-media-optimizer' ),
			'repairStats' => __( '{total} checked · {references} mapping changes · {metadata} metadata changes · {errors} errors', 'swa-media-optimizer' ),
			'working' => __( 'Processing…', 'swa-media-optimizer' ),
			'paused' => __( 'Paused. You can resume this batch.', 'swa-media-optimizer' ),
			'done' => __( 'Batch complete.', 'swa-media-optimizer' ),
			'optimized' => __( 'Image optimized.', 'swa-media-optimizer' ),
			'restored' => __( 'Previous version restored.', 'swa-media-optimizer' ),
			'skipped' => __( 'Image skipped. It is already processed, ineligible or would gain no benefit.', 'swa-media-optimizer' ),
			'error' => __( 'The request failed. Please try again.', 'swa-media-optimizer' ),
			'invalid' => __( 'Reload the page to renew your session and resume.', 'swa-media-optimizer' ),
			'stats' => __( '{total} checked · {optimized} optimized · {restored} restored · {skipped} skipped · {errors} errors', 'swa-media-optimizer' ),
		) );
	}

	private function authorize(): void {
		if ( ! check_ajax_referer( 'swa-media-actions', 'nonce', false ) || ! current_user_can( 'upload_files' ) ) {
			wp_send_json_error( array( 'code' => 'session' ), 403 );
		}
	}

	public function queue(): void {
		$this->authorize();
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( array( 'code' => 'session' ), 403 );
		}

		global $wpdb;
		$after = absint( $_POST['after'] ?? 0 );
		$until = absint( $_POST['until'] ?? 0 ) ?: (int) $wpdb->get_var( "SELECT MAX(ID) FROM {$wpdb->posts}" );
		$mode = $_POST['mode'] ?? '';
		if ( in_array( $mode, array( 'simulate', 'repair', 'undo' ), true ) ) {
			$condition = $wpdb->prepare( "EXISTS (SELECT 1 FROM {$wpdb->postmeta} WHERE post_id = p.ID AND meta_key IN (%s,%s))", ExistingMedia::RECORD, Processing::RECORD );
		} elseif ( 'restore' === $mode ) {
			$condition = $wpdb->prepare( "EXISTS (SELECT 1 FROM {$wpdb->postmeta} WHERE post_id = p.ID AND meta_key = %s)", ExistingMedia::RECORD );
		} else {
			$mimes = array_keys( MediaPolicy::MIMES );
			$placeholders = implode( ', ', array_fill( 0, count( $mimes ), '%s' ) );
			$condition = $wpdb->prepare( "p.post_mime_type IN ($placeholders)", $mimes );
		}
		$ids = $wpdb->get_col( $wpdb->prepare(
			"SELECT p.ID FROM {$wpdb->posts} p
			WHERE p.post_type = 'attachment' AND p.post_status <> 'trash' AND p.ID > %d AND p.ID <= %d
			AND $condition ORDER BY p.ID ASC LIMIT 25",
			$after,
			$until
		) );
		if ( $wpdb->last_error ) {
			wp_send_json_error( null, 500 );
		}
		if ( ! $ids && in_array( $mode, array( 'optimize', 'restore', 'repair', 'undo' ), true ) && wp_next_scheduled( DeliveryCache::EVENT ) ) {
			DeliveryCache::queue();
		}
		wp_send_json_success( array( 'ids' => array_map( 'intval', $ids ), 'until' => $until ) );
	}

	public function process(): void {
		$this->authorize();
		$id = absint( $_POST['id'] ?? 0 );
		$mode = $_POST['mode'] ?? '';
		$batch = '1' === ( $_POST['batch'] ?? '' );
		if ( $batch && ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( array( 'code' => 'session' ), 403 );
		}
		if ( in_array( $mode, array( 'simulate', 'repair', 'undo' ), true ) ) {
			if ( ! current_user_can( 'manage_options' ) || ! current_user_can( 'edit_post', $id ) ) {
				wp_send_json_error( array( 'code' => 'session' ), 403 );
			}
			$result = $this->index->repair( $id, $mode );
			if ( is_wp_error( $result ) ) {
				wp_send_json_error( array( 'code' => $result->get_error_code(), 'message' => $result->get_error_message() ), 'busy' === $result->get_error_code() ? 409 : 422 );
			}
			if ( 'repaired' === $result['status'] ) {
				DeliveryCache::queue( $id, $batch );
			}
			wp_send_json_success( $result );
		}
		if ( ! in_array( $mode, array( 'optimize', 'restore' ), true ) || 'attachment' !== get_post_type( $id ) || ! current_user_can( 'edit_post', $id ) ) {
			wp_send_json_error( array( 'code' => 'unavailable', 'message' => __( 'This media item is no longer available for editing.', 'swa-media-optimizer' ) ), 400 );
		}
		$result = $this->media->run( $id, 'restore' === $mode, $batch );
		if ( is_wp_error( $result ) ) {
			wp_send_json_error( array( 'code' => $result->get_error_code(), 'message' => $result->get_error_message() ), 'busy' === $result->get_error_code() ? 409 : 422 );
		}
		if ( ! $batch && 'skipped' !== $result['status'] ) {
			$result['attachment'] = wp_prepare_attachment_for_js( $id );
		}
		wp_send_json_success( $result );
	}

	public function controls( \WP_Post $post ): string {
		if ( 'trash' === $post->post_status || ! current_user_can( 'upload_files' ) || ! current_user_can( 'edit_post', $post->ID ) ) {
			return '';
		}
		$restore = (bool) get_post_meta( $post->ID, ExistingMedia::RECORD, true );
		if ( ! $restore && ! isset( MediaPolicy::MIMES[ $post->post_mime_type ] ) ) {
			return '';
		}
		$label = $restore ? __( 'Restore previous version', 'swa-media-optimizer' ) : __( 'Optimize image', 'swa-media-optimizer' );
		return sprintf(
			'<div class="swa-media-controls"><button type="button" class="button" data-swa-media="%d" data-mode="%s">%s</button> <span role="status"></span></div>',
			$post->ID,
			$restore ? 'restore' : 'optimize',
			esc_html( $label )
		);
	}

	public function panel(): void {
		?>
		<section id="swa-batch" class="swa-panel" aria-label="<?php esc_attr_e( 'Media library', 'swa-media-optimizer' ); ?>">
			<div class="swa-card swa-wide">
				<h2><?php esc_html_e( 'Batch processing', 'swa-media-optimizer' ); ?></h2>
				<p><?php esc_html_e( 'Apply your saved settings to existing images. Processing runs while this page is open.', 'swa-media-optimizer' ); ?></p>
				<p><?php esc_html_e( 'Previous files stay on disk so published URLs keep working and you can restore the media library version.', 'swa-media-optimizer' ); ?></p>
				<p>
					<button type="button" class="button button-primary" data-swa-start="optimize"><?php esc_html_e( 'Optimize the media library', 'swa-media-optimizer' ); ?></button>
					<button type="button" class="button" data-swa-start="restore"><?php esc_html_e( 'Restore processed images', 'swa-media-optimizer' ); ?></button>
					<button type="button" class="button" data-swa-resume hidden><?php esc_html_e( 'Resume batch', 'swa-media-optimizer' ); ?></button>
					<button type="button" class="button" data-swa-pause hidden><?php esc_html_e( 'Pause batch', 'swa-media-optimizer' ); ?></button>
				</p>
				<h2><?php esc_html_e( 'Repair references and delivery', 'swa-media-optimizer' ); ?></h2>
				<p><?php esc_html_e( 'Preview or rebuild mappings and verify intermediate sizes without re-encoding files. The audit shows where previous URLs are still referenced.', 'swa-media-optimizer' ); ?></p>
				<p>
					<button type="button" class="button" data-swa-start="simulate"><?php esc_html_e( 'Simulate repairs', 'swa-media-optimizer' ); ?></button>
					<button type="button" class="button" data-swa-start="repair"><?php esc_html_e( 'Apply repairs', 'swa-media-optimizer' ); ?></button>
					<button type="button" class="button" data-swa-start="undo"><?php esc_html_e( 'Undo delivery corrections', 'swa-media-optimizer' ); ?></button>
				</p>
				<p role="status" data-swa-status></p>
				<p data-swa-stats></p>
				<ul data-swa-errors></ul>
			</div>
		</section>
		<?php
	}
}
