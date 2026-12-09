<?php

namespace StudioWeAre\MediaOptimizer;

defined( 'ABSPATH' ) || exit;

final class DeliveryAdmin {
	private const STATUSES = array( 'delivered', 'obsolete', 'unoptimized', 'external', 'excluded', 'missing', 'mismatch', 'unknown' );

	public function __construct( private string $plugin, private DeliveryAudit $audit ) {}

	public function register(): void {
		add_action( 'wp_ajax_swa_delivery_audit', array( $this, 'request' ) );
	}

	public function assets(): void {
		wp_enqueue_script( 'swa-delivery-audit', plugins_url( 'assets/delivery-audit.js', $this->plugin ), array(), VERSION, true );
		wp_localize_script( 'swa-delivery-audit', 'swaDeliveryAudit', array(
			'ajax' => admin_url( 'admin-ajax.php' ),
			'nonce' => wp_create_nonce( 'swa-delivery-audit' ),
			'diagnostic' => Settings::get()['delivery_diagnostic'],
			'status' => array(
				'delivered' => __( 'Optimized and served', 'swa-media-optimizer' ),
				'obsolete' => __( 'Optimized but not served', 'swa-media-optimizer' ),
				'unoptimized' => __( 'Unoptimized image', 'swa-media-optimizer' ),
				'external' => __( 'External image', 'swa-media-optimizer' ),
				'excluded' => __( 'Intentionally excluded', 'swa-media-optimizer' ),
				'missing' => __( 'File not found', 'swa-media-optimizer' ),
				'mismatch' => __( 'Inconsistent format', 'swa-media-optimizer' ),
				'unknown' => __( 'Undetermined', 'swa-media-optimizer' ),
			),
			'fix' => array(
				'obsolete' => __( 'Apply delivery repairs, then refresh page and CDN caches.', 'swa-media-optimizer' ),
				'unoptimized' => __( 'Check the media library and optimize the attachment if available.', 'swa-media-optimizer' ),
				'missing' => __( 'Restore the missing file or select an available image.', 'swa-media-optimizer' ),
				'mismatch' => __( 'Check the file signature, HTTP MIME type and cache.', 'swa-media-optimizer' ),
				'unknown' => __( 'Verify the request in a browser.', 'swa-media-optimizer' ),
			),
			'busy' => __( 'Auditing…', 'swa-media-optimizer' ),
			'done' => __( 'Audit complete. Reload to update the dashboard.', 'swa-media-optimizer' ),
			'paused' => __( 'Audit stopped. Results below are partial.', 'swa-media-optimizer' ),
			'error' => __( 'The audit request failed.', 'swa-media-optimizer' ),
			'limited' => __( 'A document exceeded the reference or stylesheet limit. Coverage is partial.', 'swa-media-optimizer' ),
			'progress' => __( '{pages} pages checked · {images} image references · {errors} documents unavailable or limited', 'swa-media-optimizer' ),
			'transport' => __( 'HTTP probe', 'swa-media-optimizer' ),
			'detected' => __( 'Detected only', 'swa-media-optimizer' ),
		) );
	}

	private function input( string $name, int $limit = 2048 ): string {
		$value = $_POST[ $name ] ?? '';
		return is_string( $value ) ? trim( substr( wp_unslash( $value ), 0, $limit ) ) : '';
	}

	public function request(): void {
		if ( ! current_user_can( 'manage_options' ) || ! check_ajax_referer( 'swa-delivery-audit', 'nonce', false ) ) {
			wp_send_json_error( null, 403 );
		}
		$command = $this->input( 'command' );
		if ( 'start' === $command ) {
			$this->start();
		}
		$token = $this->input( 'job', 40 );
		if ( ! preg_match( '/^[a-f0-9]{32}$/D', $token ) ) {
			wp_send_json_error( null, 400 );
		}
		$key = 'swa_audit_' . get_current_user_id() . '_' . $token;
		$job = get_transient( $key );
		if ( ! is_array( $job ) ) {
			wp_send_json_error( null, 404 );
		}
		if ( 'finish' === $command ) {
			$job['finished'] = time();
			update_option( DeliveryAudit::LAST, $job, false );
			delete_transient( $key );
			wp_send_json_success( $job );
		}
		$url = $this->input( 'url' );
		$page = $this->input( 'page' );
		$partial = false;
		switch ( $command ) {
			case 'page':
			case 'css':
				$result = $this->audit->page( $url, 'css' === $command );
				$partial = ! is_wp_error( $result ) && $result['limited'];
				if ( 'page' === $command && ! is_wp_error( $result ) ) {
					++$job['pages'];
				}
				break;
			case 'sitemap':
				$result = $this->audit->sitemap( $url );
				break;
			case 'image':
				$result = $this->audit->image( $url, $page, sanitize_text_field( $this->input( 'origin', 100 ) ) );
				++$job['status'][ $result['status'] ];
				$job['verified'] += (int) $result['verified'];
				$job['estimated'] += (int) $result['estimate'];
				break;
			case 'limited':
				$partial = true;
				$result = array();
				break;
			default:
				wp_send_json_error( null, 400 );
		}
		if ( is_wp_error( $result ) || $partial ) {
			++$job['errors'];
		}
		set_transient( $key, $job, HOUR_IN_SECONDS );
		wp_send_json_success( is_wp_error( $result ) ? array( 'error' => $result->get_error_message() ) : $result );
	}

	private function start(): never {
		$mode = $this->input( 'mode' );
		$urls = array();
		switch ( $mode ) {
			case 'home':
				$urls = array( home_url( '/' ) );
				break;
			case 'custom':
				foreach ( preg_split( '/\R/', $this->input( 'urls', 20000 ) ) as $line ) {
					$url = Delivery::absolute( trim( $line ), home_url( '/' ) );
					if ( '' !== trim( $line ) && ! DeliveryAudit::allowed( $url ) ) {
						wp_send_json_error( array( 'message' => __( 'Enter public URLs on this site.', 'swa-media-optimizer' ) ), 400 );
					}
					if ( $url ) {
						$urls[ $url ] = $url;
					}
				}
				break;
			case 'sample':
				$urls[] = home_url( '/' );
				foreach ( get_post_types( array( 'public' => true ), 'names' ) as $type ) {
					if ( 'attachment' === $type ) {
						continue;
					}
					$ids = get_posts( array( 'post_type' => $type, 'posts_per_page' => 3, 'post_status' => 'publish', 'has_password' => false, 'fields' => 'ids' ) );
					foreach ( $ids as $id ) {
						$urls[] = get_permalink( $id );
					}
				}
				break;
			case 'sitemap':
				$urls = array( get_sitemap_url( 'index' ) ?: home_url( '/wp-sitemap.xml' ) );
				$custom = $this->input( 'urls' );
				if ( $custom ) {
					$urls = array( Delivery::absolute( $custom, home_url( '/' ) ) );
				}
				break;
		}
		$urls = array_values( array_unique( array_filter( $urls, array( DeliveryAudit::class, 'allowed' ) ) ) );
		if ( ! $urls ) {
			wp_send_json_error( array( 'message' => __( 'Enter public URLs on this site.', 'swa-media-optimizer' ) ), 400 );
		}
		$token = bin2hex( random_bytes( 16 ) );
		set_transient( 'swa_audit_' . get_current_user_id() . '_' . $token, array(
			'mode' => $mode, 'started' => time(), 'pages' => 0, 'errors' => 0,
			'verified' => 0, 'estimated' => 0, 'status' => array_fill_keys( self::STATUSES, 0 ),
		), HOUR_IN_SECONDS );
		wp_send_json_success( array( 'job' => $token, 'urls' => $urls, 'sitemap' => 'sitemap' === $mode ) );
	}

	public function dashboard(): void {
		global $wpdb;
		$library = wp_count_attachments();
		$total = 0;
		foreach ( (array) $library as $mime => $count ) {
			if ( isset( MediaPolicy::MIMES[ $mime ] ) ) {
				$total += (int) $count;
			}
		}
		$optimized = (int) ( $library->{'image/webp'} ?? 0 ) + (int) ( $library->{'image/avif'} ?? 0 );
		$last = get_option( DeliveryAudit::LAST, array() );
		$references = $last['status'] ?? array();
		$rate = ! empty( $last['verified'] ) ? round( 100 * $references['delivered'] / $last['verified'], 1 ) . '%' : '—';
		$disk = $wpdb->get_var( $wpdb->prepare(
			"SELECT SUM(CAST(m.meta_value AS SIGNED)) FROM {$wpdb->postmeta} m
			INNER JOIN {$wpdb->posts} p ON p.ID = m.post_id
			WHERE m.meta_key = %s AND p.post_type = 'attachment' AND p.post_status <> 'trash'", '_swa_delivery_disk_delta'
		) );
		$stats = array(
			__( 'Media library in WebP or AVIF', 'swa-media-optimizer' ) => $total ? round( 100 * $optimized / $total, 1 ) . '%' : '—',
			__( 'Optimized delivery in the last audit', 'swa-media-optimizer' ) => $rate,
			__( 'Images in WebP or AVIF', 'swa-media-optimizer' ) => number_format_i18n( $optimized ),
			__( 'Images in other eligible formats', 'swa-media-optimizer' ) => number_format_i18n( max( 0, $total - $optimized ) ),
			__( 'Obsolete references detected', 'swa-media-optimizer' ) => isset( $references['obsolete'] ) ? number_format_i18n( $references['obsolete'] + $references['mismatch'] ) : '—',
			__( 'References repaired manually', 'swa-media-optimizer' ) => number_format_i18n( (int) get_option( 'swa_delivery_repaired', 0 ) ),
			__( 'Optimized images not served', 'swa-media-optimizer' ) => isset( $references['obsolete'] ) ? number_format_i18n( $references['obsolete'] ) : '—',
			__( 'Missing files in the audit', 'swa-media-optimizer' ) => isset( $references['missing'] ) ? number_format_i18n( $references['missing'] ) : '—',
			__( 'Documented disk savings (net)', 'swa-media-optimizer' ) => null === $disk ? '—' : ( $disk < 0 ? '−' : '' ) . size_format( abs( (int) $disk ) ),
			__( 'Potential transfer savings across audited pages', 'swa-media-optimizer' ) => isset( $last['estimated'] ) ? size_format( $last['estimated'] ) : '—',
			__( 'Last completed audit', 'swa-media-optimizer' ) => isset( $last['finished'] ) ? wp_date( 'd/m/Y H:i', $last['finished'] ) : '—',
		);
		?>
		<section id="swa-dashboard" class="swa-panel">
			<div class="swa-card swa-wide">
				<h2><?php esc_html_e( 'Image delivery dashboard', 'swa-media-optimizer' ); ?></h2>
				<p><?php esc_html_e( 'The library counts attachments by their recorded format. The delivery rate uses confirmed image responses from the last HTTP audit.', 'swa-media-optimizer' ); ?></p>
				<?php if ( $last ) : ?>
					<p><?php echo esc_html( sprintf( __( 'Scope: %1$s · %2$d pages · %3$d verified references · %4$d incomplete documents.', 'swa-media-optimizer' ), $this->modes()[ $last['mode'] ] ?? '', $last['pages'], $last['verified'], $last['errors'] ) ); ?></p>
				<?php endif; ?>
				<dl class="swa-report">
					<?php foreach ( $stats as $label => $value ) : ?>
						<div><dt><?php echo esc_html( $label ); ?></dt><dd><?php echo esc_html( $value ); ?></dd></div>
					<?php endforeach; ?>
				</dl>
			</div>
		</section>
		<?php
	}

	private function modes(): array {
		return array(
			'home' => __( 'Home page', 'swa-media-optimizer' ),
			'custom' => __( 'One or more URLs', 'swa-media-optimizer' ),
			'sample' => __( 'Site sample', 'swa-media-optimizer' ),
			'sitemap' => __( 'Sitemap', 'swa-media-optimizer' ),
		);
	}

	public function panel(): void {
		?>
		<section id="swa-audit" class="swa-panel">
			<div class="swa-card swa-wide">
				<h2><?php esc_html_e( 'Delivery audit', 'swa-media-optimizer' ); ?></h2>
				<p><?php esc_html_e( 'The audit reads public HTML and local stylesheets, then probes detected image URLs with an Accept header for WebP and AVIF. JavaScript and browser image selection are outside this measurement.', 'swa-media-optimizer' ); ?></p>
				<p class="swa-notice"><?php esc_html_e( 'Purge any server or CDN cache outside WordPress from its own dashboard after a delivery change.', 'swa-media-optimizer' ); ?></p>
				<label for="swa-audit-mode"><?php esc_html_e( 'Audit scope', 'swa-media-optimizer' ); ?></label>
				<select id="swa-audit-mode">
					<?php foreach ( $this->modes() as $mode => $label ) : ?>
						<option value="<?php echo esc_attr( $mode ); ?>"><?php echo esc_html( $label ); ?></option>
					<?php endforeach; ?>
				</select>
				<div id="swa-audit-custom" hidden>
					<label for="swa-audit-urls"><?php esc_html_e( 'Public URLs, one per line. Leave empty to use the default sitemap.', 'swa-media-optimizer' ); ?></label>
					<textarea id="swa-audit-urls" rows="3" maxlength="20000"></textarea>
				</div>
				<p class="swa-actions">
					<button type="button" class="button button-primary" id="swa-audit-run"><?php esc_html_e( 'Run audit', 'swa-media-optimizer' ); ?></button>
					<button type="button" class="button" id="swa-audit-stop" hidden><?php esc_html_e( 'Stop audit', 'swa-media-optimizer' ); ?></button>
					<button type="button" class="button" id="swa-audit-export" hidden><?php esc_html_e( 'Download CSV', 'swa-media-optimizer' ); ?></button>
				</p>
				<p id="swa-audit-message" role="status"></p>
				<p id="swa-audit-progress"></p>
				<div class="swa-table swa-audit-table" tabindex="0">
					<table>
						<thead><tr>
							<?php foreach ( array( __( 'Page and image URL', 'swa-media-optimizer' ), __( 'Source', 'swa-media-optimizer' ), __( 'Referenced / served', 'swa-media-optimizer' ), __( 'Bytes received / resource size', 'swa-media-optimizer' ), __( 'Dimensions', 'swa-media-optimizer' ), __( 'Status and correction', 'swa-media-optimizer' ) ) as $label ) : ?>
								<th scope="col"><?php echo esc_html( $label ); ?></th>
							<?php endforeach; ?>
						</tr></thead>
						<tbody id="swa-audit-rows"></tbody>
					</table>
				</div>
			</div>
		</section>
		<?php
	}
}
