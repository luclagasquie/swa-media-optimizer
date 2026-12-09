<?php

namespace StudioWeAre\MediaOptimizer;

defined( 'ABSPATH' ) || exit;

final class Admin {
	private string $screen = '';

	public function __construct( private string $plugin_file, private MediaActions $media_actions, private DeliveryAdmin $delivery_admin ) {}

	public function register(): void {
		add_action( 'admin_menu', array( $this, 'menu' ) );
		add_action( 'admin_init', array( $this, 'settings' ) );
		add_action( 'admin_enqueue_scripts', array( $this, 'assets' ) );
		add_filter( 'plugin_action_links_' . plugin_basename( $this->plugin_file ), array( $this, 'links' ) );
		add_filter( 'attachment_fields_to_edit', array( $this, 'media_details' ), 10, 2 );
	}

	public function menu(): void {
		$this->screen = add_options_page( 'Media Optimizer', 'Media Optimizer', 'manage_options', 'swa-media-optimizer', array( $this, 'page' ) );
	}

	public function settings(): void {
		if ( false === get_option( Settings::OPTION ) ) {
			Settings::install();
		}
		register_setting( Settings::OPTION, Settings::OPTION, array(
			'type'              => 'array',
			'sanitize_callback' => array( Settings::class, 'sanitize' ),
		) );
	}

	public function assets( string $hook ): void {
		if ( $this->screen === $hook ) {
			$this->media_actions->assets();
			$this->delivery_admin->assets();
			wp_enqueue_style( 'swa-media-optimizer', plugins_url( 'assets/settings.css', $this->plugin_file ), array(), VERSION );
			wp_enqueue_script( 'swa-media-optimizer', plugins_url( 'assets/settings.js', $this->plugin_file ), array(), VERSION, true );
		}
	}

	public function links( array $links ): array {
		array_unshift( $links, '<a href="' . esc_url( admin_url( 'options-general.php?page=swa-media-optimizer' ) ) . '">' . esc_html__( 'Settings', 'swa-media-optimizer' ) . '</a>' );
		return $links;
	}

	public function page(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}
		$s = Settings::get();
		$conflicts = $this->conflicts();
		$missing_encoder = 'original' !== $s['format'] && ! ( new MediaPolicy() )->encoder( 'image/' . $s['format'] );
		?>
		<div class="wrap swa-settings" id="swa-settings">
			<header class="swa-header">
				<div>
					<p class="swa-brand">Studio We Are</p>
					<h1>Media Optimizer</h1>
					<p class="swa-credit"><?php esc_html_e( 'Développé par Luc Lagasquie — Studio We Are', 'swa-media-optimizer' ); ?></p>
				</div>
				<span class="swa-version"><?php echo esc_html( VERSION ); ?></span>
			</header>

			<?php if ( $conflicts ) : ?>
				<p class="swa-notice"><?php esc_html_e( 'Double optimization is possible with these active plugins.', 'swa-media-optimizer' ); ?> <strong><?php echo esc_html( implode( ', ', $conflicts ) ); ?></strong></p>
			<?php endif; ?>

			<?php if ( $missing_encoder ) : ?>
				<p class="swa-notice"><?php
				/* translators: %s: image format. */
				echo esc_html( sprintf( __( 'The server cannot encode %s. Server uploads use the fallback settings.', 'swa-media-optimizer' ), strtoupper( $s['format'] ) ) );
				?></p>
			<?php endif; ?>

			<form method="post" action="options.php" class="swa-form"
				data-reset="<?php esc_attr_e( 'Restore all default settings?', 'swa-media-optimizer' ); ?>">
				<?php settings_fields( Settings::OPTION ); ?>
				<input type="hidden" name="swa_media_optimizer[submitted]" value="1">

				<div class="swa-master">
					<?php $this->toggle( 'enabled', __( 'Automatic optimization', 'swa-media-optimizer' ), $s ); ?>
					<span id="swa-enabled-state" aria-live="polite"
						data-on="<?php esc_attr_e( 'Enabled', 'swa-media-optimizer' ); ?>"
						data-off="<?php esc_attr_e( 'Disabled', 'swa-media-optimizer' ); ?>">
						<?php echo $s['enabled'] ? esc_html__( 'Enabled', 'swa-media-optimizer' ) : esc_html__( 'Disabled', 'swa-media-optimizer' ); ?>
					</span>
				</div>

				<nav class="swa-tabs" aria-label="<?php esc_attr_e( 'Settings sections', 'swa-media-optimizer' ); ?>">
					<a href="#swa-dashboard"><?php esc_html_e( 'Dashboard', 'swa-media-optimizer' ); ?></a>
					<a href="#swa-general"><?php esc_html_e( 'General', 'swa-media-optimizer' ); ?></a>
					<a href="#swa-advanced"><?php esc_html_e( 'Advanced', 'swa-media-optimizer' ); ?></a>
					<a href="#swa-batch"><?php esc_html_e( 'Media library', 'swa-media-optimizer' ); ?></a>
					<a href="#swa-delivery"><?php esc_html_e( 'Delivery', 'swa-media-optimizer' ); ?></a>
					<a href="#swa-audit"><?php esc_html_e( 'Delivery audit', 'swa-media-optimizer' ); ?></a>
					<a href="#swa-diagnostics"><?php esc_html_e( 'Diagnostics', 'swa-media-optimizer' ); ?></a>
				</nav>

				<section id="swa-general" class="swa-panel" aria-label="<?php esc_attr_e( 'General', 'swa-media-optimizer' ); ?>">
					<div class="swa-card">
						<h2><label for="swa-limit_mode"><?php esc_html_e( 'Maximum dimensions', 'swa-media-optimizer' ); ?></label></h2>
						<p><?php esc_html_e( 'The limit applies to the longest side. Smaller images keep their dimensions.', 'swa-media-optimizer' ); ?></p>
						<?php
						$preset_labels = array( '0' => __( 'No limit', 'swa-media-optimizer' ) );
						foreach ( Settings::PRESETS as $preset ) {
							/* translators: %d: dimension in pixels. */
							$preset_labels[ $preset ] = sprintf( __( '%d px', 'swa-media-optimizer' ), $preset );
						}
						$preset_labels['custom'] = __( 'Custom', 'swa-media-optimizer' );
						$mode = isset( $preset_labels[ $s['limit'] ] ) ? $s['limit'] : 'custom';
						$this->select( 'limit_mode', $preset_labels, $mode );
						?>
						<label id="swa-custom-label" for="swa-limit_custom"><?php esc_html_e( 'Custom size in pixels', 'swa-media-optimizer' ); ?></label>
						<input type="number" id="swa-limit_custom" name="swa_media_optimizer[limit_custom]" min="1" max="20000" step="1" value="<?php echo esc_attr( $s['limit'] ?: 1920 ); ?>">
						<div class="swa-preview">
							<div><span><?php esc_html_e( 'Example image', 'swa-media-optimizer' ); ?></span><strong>6000 × 4000 px</strong></div>
							<svg class="swa-arrow" width="17" height="17" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.6" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M5 12h14m-5-5 5 5-5 5"/></svg>
							<div><span><?php esc_html_e( 'After resizing', 'swa-media-optimizer' ); ?></span><output id="swa-preview-result" for="swa-limit_mode swa-limit_custom" aria-live="polite"></output></div>
						</div>
					</div>

					<div class="swa-card">
						<h2><label for="swa-format"><?php esc_html_e( 'Output format', 'swa-media-optimizer' ); ?></label></h2>
						<p><?php esc_html_e( 'Choose the format to use for converted images.', 'swa-media-optimizer' ); ?></p>
						<?php $this->select( 'format', array( 'webp' => 'WebP', 'avif' => 'AVIF', 'original' => __( 'Original format', 'swa-media-optimizer' ) ), $s['format'] ); ?>
					</div>

					<div class="swa-card">
						<h2><?php esc_html_e( 'Compression quality', 'swa-media-optimizer' ); ?></h2>
						<?php foreach ( array( 'jpeg' => 82, 'webp' => 80, 'avif' => 65 ) as $format => $recommendation ) :
							$format_label = 'webp' === $format ? 'WebP' : strtoupper( $format );
							?>
							<div class="swa-slider">
								<label for="swa-quality_<?php echo esc_attr( $format ); ?>"><?php echo esc_html( $format_label ); ?></label>
								<input type="range" min="1" max="100" step="1" aria-label="<?php echo esc_attr( $format_label ); ?>" data-quality="swa-quality_<?php echo esc_attr( $format ); ?>" value="<?php echo esc_attr( $s[ 'quality_' . $format ] ); ?>">
								<input type="number" name="swa_media_optimizer[quality_<?php echo esc_attr( $format ); ?>]" id="swa-quality_<?php echo esc_attr( $format ); ?>" min="1" max="100" step="1" required value="<?php echo esc_attr( $s[ 'quality_' . $format ] ); ?>">
								<small><?php
								/* translators: %d: recommended quality from 1 to 100. */
								echo esc_html( sprintf( __( 'Recommended %d', 'swa-media-optimizer' ), $recommendation ) );
								?></small>
							</div>
						<?php endforeach; ?>
					</div>

					<div class="swa-card">
						<h2><?php esc_html_e( 'Original files', 'swa-media-optimizer' ); ?></h2>
						<?php $this->toggle( 'keep_original', __( 'Keep original files', 'swa-media-optimizer' ), $s ); ?>
						<p class="swa-notice"><?php esc_html_e( 'When this option is disabled, replaced original files are permanently deleted after optimization. Their original resolution or format can no longer be restored from WordPress.', 'swa-media-optimizer' ); ?></p>
					</div>

					<div class="swa-card swa-wide">
						<h2><?php esc_html_e( 'Source formats to convert', 'swa-media-optimizer' ); ?></h2>
						<div class="swa-checks">
							<?php foreach ( array( 'jpeg' => 'JPEG/JPG', 'png' => 'PNG', 'webp' => 'WebP', 'avif' => 'AVIF', 'heic' => 'HEIC/HEIF' ) as $format => $label ) : ?>
								<?php $this->choice( 'sources', $format, $label, $s['sources'] ); ?>
							<?php endforeach; ?>
						</div>
					</div>
				</section>

				<section id="swa-advanced" class="swa-panel" aria-label="<?php esc_attr_e( 'Advanced', 'swa-media-optimizer' ); ?>">
					<div class="swa-card">
						<h2><?php esc_html_e( 'Processing', 'swa-media-optimizer' ); ?></h2>
						<?php
						$this->toggle( 'browser', __( 'Use browser processing when available', 'swa-media-optimizer' ), $s );
						$this->toggle( 'strip_metadata', __( 'Strip unnecessary metadata from generated files', 'swa-media-optimizer' ), $s );
						$this->toggle( 'preserve_animation', __( 'Preserve animations', 'swa-media-optimizer' ), $s );
						$this->toggle( 'protect_weight', __( 'Keep the source if conversion increases file size', 'swa-media-optimizer' ), $s );
						?>
						<p><?php esc_html_e( 'WebP and AVIF conversion can be enabled individually under General.', 'swa-media-optimizer' ); ?></p>
					</div>
					<div class="swa-card">
						<h2><label for="swa-fallback"><?php esc_html_e( 'When the server cannot encode the selected format', 'swa-media-optimizer' ); ?></label></h2>
						<?php $this->select( 'fallback', array(
							'webp' => __( 'Use WebP when AVIF is unavailable', 'swa-media-optimizer' ),
							'original' => __( 'Keep the source format', 'swa-media-optimizer' ),
							'report' => __( 'Skip conversion and report the incompatibility', 'swa-media-optimizer' ),
						), $s['fallback'] ); ?>
						<?php $this->toggle( 'log_errors', __( 'Write errors to the PHP log', 'swa-media-optimizer' ), $s ); ?>
					</div>
					<div class="swa-card">
						<h2><?php esc_html_e( 'Exclusions', 'swa-media-optimizer' ); ?></h2>
						<label for="swa-excluded"><?php esc_html_e( 'Excluded MIME types, separated by spaces or commas', 'swa-media-optimizer' ); ?></label>
						<input type="text" name="swa_media_optimizer[excluded_mimes]" id="swa-excluded" value="<?php echo esc_attr( implode( ', ', $s['excluded_mimes'] ) ); ?>" placeholder="image/png">
						<label for="swa-minimum"><?php esc_html_e( 'Ignore files smaller than this size (KB)', 'swa-media-optimizer' ); ?></label>
						<input type="number" name="swa_media_optimizer[minimum_kb]" id="swa-minimum" value="<?php echo esc_attr( $s['minimum_kb'] ); ?>" min="0" max="1048576" step="1" required>
					</div>
					<div class="swa-card">
						<h2><?php esc_html_e( 'Uninstall', 'swa-media-optimizer' ); ?></h2>
						<?php $this->toggle( 'delete_plugin_data', __( 'Remove plugin settings and diagnostic metadata on uninstall', 'swa-media-optimizer' ), $s ); ?>
						<p><?php esc_html_e( 'Uninstalling the plugin never deletes media files.', 'swa-media-optimizer' ); ?></p>
					</div>
					<div class="swa-card swa-wide">
						<h2><?php esc_html_e( 'Intermediate image sizes', 'swa-media-optimizer' ); ?></h2>
						<p><?php esc_html_e( 'Disabling a size affects future uploads. Your theme, WooCommerce or page builder may rely on it.', 'swa-media-optimizer' ); ?></p>
						<div class="swa-table">
							<table>
								<thead><tr>
									<th scope="col"><?php esc_html_e( 'Size', 'swa-media-optimizer' ); ?></th>
									<th scope="col"><?php esc_html_e( 'Width', 'swa-media-optimizer' ); ?></th>
									<th scope="col"><?php esc_html_e( 'Height', 'swa-media-optimizer' ); ?></th>
									<th scope="col"><?php esc_html_e( 'Crop', 'swa-media-optimizer' ); ?></th>
									<th scope="col"><?php esc_html_e( 'Generation', 'swa-media-optimizer' ); ?></th>
								</tr></thead>
								<tbody>
									<?php foreach ( wp_get_registered_image_subsizes() as $name => $size ) : ?>
										<tr>
											<th scope="row"><?php echo esc_html( $name ); ?></th>
											<td><?php echo esc_html( $size['width'] ); ?></td>
											<td><?php echo esc_html( $size['height'] ); ?></td>
											<td><?php echo esc_html( is_array( $size['crop'] ) ? implode( ', ', $size['crop'] ) : $this->availability( $size['crop'] ) ); ?></td>
											<td><?php $this->choice( 'disabled_sizes', $name, __( 'Disabled', 'swa-media-optimizer' ), $s['disabled_sizes'], $name ); ?></td>
										</tr>
									<?php endforeach; ?>
								</tbody>
							</table>
						</div>
					</div>
				</section>

				<?php $this->delivery_admin->dashboard(); ?>
				<section id="swa-delivery" class="swa-panel">
					<div class="swa-card">
						<h2><?php esc_html_e( 'Automatic delivery', 'swa-media-optimizer' ); ?></h2>
						<?php
						$this->toggle( 'delivery_enabled', __( 'Serve verified optimized variants', 'swa-media-optimizer' ), $s );
						$this->toggle( 'delivery_builders', __( 'Page builder compatibility', 'swa-media-optimizer' ), $s );
						$this->toggle( 'delivery_auto', __( 'Index references after optimization', 'swa-media-optimizer' ), $s );
						$this->toggle( 'delivery_purge', __( 'Automatically invalidate supported caches', 'swa-media-optimizer' ), $s );
						$this->toggle( 'delivery_keep_urls', __( 'Keep historical URLs working', 'swa-media-optimizer' ), $s );
						?>
						<p><?php esc_html_e( 'Historical files are preserved by default. Some servers handle requests for missing images before WordPress can redirect them.', 'swa-media-optimizer' ); ?></p>
					</div>
					<div class="swa-card">
						<h2><?php esc_html_e( 'Exclusions and diagnostics', 'swa-media-optimizer' ); ?></h2>
						<p><?php esc_html_e( 'One path per line. End a directory path with a slash to exclude its contents.', 'swa-media-optimizer' ); ?></p>
						<label for="swa-delivery-exclude-files"><?php esc_html_e( 'Files or directories relative to uploads', 'swa-media-optimizer' ); ?></label>
						<textarea id="swa-delivery-exclude-files" name="swa_media_optimizer[delivery_exclude_files]" rows="3"><?php echo esc_textarea( implode( "
", $s['delivery_exclude_files'] ) ); ?></textarea>
						<label for="swa-delivery-exclude-pages"><?php esc_html_e( 'Page paths relative to the domain', 'swa-media-optimizer' ); ?></label>
						<textarea id="swa-delivery-exclude-pages" name="swa_media_optimizer[delivery_exclude_pages]" rows="3"><?php echo esc_textarea( implode( "
", $s['delivery_exclude_pages'] ) ); ?></textarea>
						<label for="swa-delivery_log"><?php esc_html_e( 'Delivery logging', 'swa-media-optimizer' ); ?></label>
						<?php
						$this->select( 'delivery_log', array( 'off' => __( 'Disabled', 'swa-media-optimizer' ), 'errors' => __( 'Errors', 'swa-media-optimizer' ), 'changes' => __( 'Changes and errors', 'swa-media-optimizer' ) ), $s['delivery_log'] );
						$this->toggle( 'delivery_diagnostic', __( 'Show HTTP diagnostics in the audit', 'swa-media-optimizer' ), $s );
						?>
					</div>
				</section>
				<?php $this->delivery_admin->panel(); ?>

				<section id="swa-diagnostics" class="swa-panel" aria-label="<?php esc_attr_e( 'Diagnostics', 'swa-media-optimizer' ); ?>">
					<div class="swa-card swa-wide">
						<h2><?php esc_html_e( 'Environment', 'swa-media-optimizer' ); ?></h2>
						<dl id="swa-report" class="swa-report">
							<?php foreach ( $this->diagnostics( $conflicts ) as $label => $value ) : ?>
								<div><dt><?php echo esc_html( $label ); ?></dt><dd><?php echo esc_html( $value ); ?></dd></div>
							<?php endforeach; ?>
							<div><dt><?php esc_html_e( 'Browser runtime', 'swa-media-optimizer' ); ?></dt>
								<dd id="swa-browser-runtime"
									data-missing="<?php esc_attr_e( 'Unavailable on this device', 'swa-media-optimizer' ); ?>"
									data-ready="<?php esc_attr_e( 'Basic browser requirements met. Upload screen isolation has not been verified.', 'swa-media-optimizer' ); ?>">
									<?php esc_html_e( 'Not verified', 'swa-media-optimizer' ); ?>
								</dd>
							</div>
						</dl>
						<button class="button" type="button" id="swa-copy" data-copied="<?php esc_attr_e( 'Diagnostics copied.', 'swa-media-optimizer' ); ?>" data-error="<?php esc_attr_e( 'Clipboard unavailable. Select and copy the report.', 'swa-media-optimizer' ); ?>"><?php esc_html_e( 'Copy diagnostics', 'swa-media-optimizer' ); ?></button>
						<span id="swa-copy-status" role="status"></span>
					</div>
				</section>

				<?php $this->media_actions->panel(); ?>

				<footer class="swa-actions">
					<button class="button button-primary" type="submit"><?php esc_html_e( 'Save changes', 'swa-media-optimizer' ); ?></button>
					<button class="button swa-reset" type="submit" name="swa_media_optimizer[reset]" value="1" formnovalidate hidden><?php esc_html_e( 'Restore defaults', 'swa-media-optimizer' ); ?></button>
					<span id="swa-dirty" role="status" hidden><?php esc_html_e( 'Unsaved changes', 'swa-media-optimizer' ); ?></span>
				</footer>
			</form>
		</div>
		<?php
	}

	private function toggle( string $key, string $label, array $settings ): void {
		?>
		<label class="swa-toggle">
			<input id="swa-<?php echo esc_attr( $key ); ?>" type="checkbox" name="swa_media_optimizer[<?php echo esc_attr( $key ); ?>]" value="1" <?php checked( $settings[ $key ] ); ?>>
			<span class="swa-switch" aria-hidden="true"></span>
			<span><?php echo esc_html( $label ); ?></span>
		</label>
		<?php
	}

	private function choice( string $key, string $value, string $label, array $selected, string $description = '' ): void {
		?>
		<label class="swa-choice">
			<input type="checkbox" name="swa_media_optimizer[<?php echo esc_attr( $key ); ?>][]" value="<?php echo esc_attr( $value ); ?>" <?php checked( in_array( $value, $selected, true ) ); ?>>
			<?php echo esc_html( $label ); ?>
			<?php if ( $description ) : ?><span class="screen-reader-text"><?php echo esc_html( $description ); ?></span><?php endif; ?>
		</label>
		<?php
	}

	private function select( string $key, array $options, $current ): void {
		?>
		<select id="swa-<?php echo esc_attr( $key ); ?>" name="swa_media_optimizer[<?php echo esc_attr( $key ); ?>]">
			<?php foreach ( $options as $value => $label ) : ?>
				<option value="<?php echo esc_attr( $value ); ?>" <?php selected( $current, $value ); ?>><?php echo esc_html( $label ); ?></option>
			<?php endforeach; ?>
		</select>
		<?php
	}

	private function diagnostics( array $conflicts ): array {
		$policy = new MediaPolicy();
		$uploads = wp_get_upload_dir();
		$upload_directory = is_dir( $uploads['path'] ) ? $uploads['path'] : $uploads['basedir'];
		$wp_editor = wp_image_editor_supports( array( 'mime_type' => 'image/jpeg' ) );
		$browser_enabled = function_exists( 'wp_is_client_side_media_processing_enabled' ) && wp_is_client_side_media_processing_enabled();
		return array(
			'WordPress' => get_bloginfo( 'version' ),
			'PHP' => PHP_VERSION,
			__( 'WordPress JPEG editor', 'swa-media-optimizer' ) => $this->availability( $wp_editor ),
			'GD' => $this->availability( extension_loaded( 'gd' ) ),
			'Imagick' => $this->availability( extension_loaded( 'imagick' ) ),
			__( 'Server WebP encoding', 'swa-media-optimizer' ) => $this->availability( $policy->encoder( 'image/webp' ) ),
			__( 'Server AVIF encoding', 'swa-media-optimizer' ) => $this->availability( $policy->encoder( 'image/avif' ) ),
			__( 'Server HEIC decoding', 'swa-media-optimizer' ) => $this->availability( $policy->encoder( 'image/heic' ) ),
			__( 'Writable uploads directory', 'swa-media-optimizer' ) => $this->availability( is_dir( $upload_directory ) && wp_is_writable( $upload_directory ) ),
			__( 'WordPress client-side processing', 'swa-media-optimizer' ) => $this->availability( $browser_enabled ),
			__( 'Browser document isolation support', 'swa-media-optimizer' ) => function_exists( 'wp_is_document_isolation_policy_supported' )
				? $this->availability( wp_is_document_isolation_policy_supported() )
				: __( 'Not verified', 'swa-media-optimizer' ),
			__( 'Upload limit', 'swa-media-optimizer' ) => size_format( wp_max_upload_size(), 1 ),
			__( 'PHP memory limit', 'swa-media-optimizer' ) => ini_get( 'memory_limit' ),
			__( 'Potential conflicts', 'swa-media-optimizer' ) => $conflicts ? implode( ', ', $conflicts ) : __( 'None detected', 'swa-media-optimizer' ),
		);
	}

	private function availability( $available ): string {
		return $available ? __( 'Available', 'swa-media-optimizer' ) : __( 'Unavailable', 'swa-media-optimizer' );
	}

	private function conflicts(): array {
		$plugins = array_merge( (array) get_option( 'active_plugins' ), array_keys( (array) get_site_option( 'active_sitewide_plugins', array() ) ) );
		$targets = array(
			'imagify' => 'Imagify',
			'shortpixel-image-optimiser' => 'ShortPixel',
			'ewww-image-optimizer' => 'EWWW Image Optimizer',
			'wp-smushit' => 'Smush',
			'wp-smush-pro' => 'Smush Pro',
			'optimole-wp' => 'Optimole',
			'webp-express' => 'WebP Express',
			'webp-converter-for-media' => 'Converter for Media',
			'litespeed-cache' => 'LiteSpeed Cache',
		);
		$detected = array_intersect_key( $targets, array_flip( array_map( 'dirname', $plugins ) ) );
		if ( class_exists( '\Jetpack' ) && is_callable( array( '\Jetpack', 'is_module_active' ) ) && \Jetpack::is_module_active( 'photon' ) ) {
			$detected[] = 'Jetpack Site Accelerator';
		}
		return $detected;
	}

	public function media_details( array $fields, \WP_Post $post ): array {
		$controls = $this->media_actions->controls( $post );
		$record = get_post_meta( $post->ID, Processing::RECORD, true );
		if ( ! is_array( $record ) || ! isset( $record['mime'], $record['width'], $record['height'], $record['bytes'] ) ) {
			if ( $controls ) {
				$fields['swa-media-optimizer'] = array( 'label' => 'Media Optimizer', 'input' => 'html', 'html' => $controls );
			}
			return $fields;
		}
		$metadata = wp_get_attachment_metadata( $post->ID );
		$image = is_array( $metadata ) ? LocalImages::main( $post->ID, $metadata ) : null;
		$rows = array(
			__( 'Source', 'swa-media-optimizer' ) => $this->image_description( $record ),
			__( 'Status', 'swa-media-optimizer' ) => match ( $record['status'] ?? '' ) {
				'optimized' => __( 'Main file optimized', 'swa-media-optimizer' ),
				'retained' => __( 'Main file retained', 'swa-media-optimizer' ),
				default => __( 'Processing has not been confirmed', 'swa-media-optimizer' ),
			},
		);
		if ( ! empty( $record['missing_encoder'] ) ) {
			$rows[ __( 'Conversion', 'swa-media-optimizer' ) ] = __( 'The selected encoder was unavailable on the server.', 'swa-media-optimizer' );
		}
		if ( $image ) {
			$rows[ __( 'Current file', 'swa-media-optimizer' ) ] = $this->image_description( $image );
			if ( ! empty( $record['original_removed'] ) ) {
				$rows[ __( 'Original', 'swa-media-optimizer' ) ] = __( 'Replaced original deleted', 'swa-media-optimizer' );
				if ( $image['bytes'] < $record['bytes'] ) {
					$rows[ __( 'Main file savings', 'swa-media-optimizer' ) ] = size_format( $record['bytes'] - $image['bytes'], 1 );
				}
			} elseif ( LocalImages::path( $record['file'] ) ) {
				$rows[ __( 'Original', 'swa-media-optimizer' ) ] = __( 'Original file available', 'swa-media-optimizer' );
			}
		}
		$html = '<dl>';
		foreach ( $rows as $label => $value ) {
			$html .= '<dt>' . esc_html( $label ) . '</dt><dd>' . esc_html( $value ) . '</dd>';
		}
		$fields['swa-media-optimizer'] = array( 'label' => 'Media Optimizer', 'input' => 'html', 'html' => $html . '</dl>' . $controls );
		return $fields;
	}

	private function image_description( array $image ): string {
		return sprintf( '%s · %d × %d px · %s', $image['mime'], $image['width'], $image['height'], size_format( $image['bytes'], 1 ) );
	}
}
