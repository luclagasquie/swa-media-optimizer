<?php

namespace StudioWeAre\MediaOptimizer;

defined( 'ABSPATH' ) || exit;

final class Delivery {
	private array $stylesheets = array();
	private int $stylesheet_bytes = 0;
	private const ATTRIBUTES = array(
		'IMG' => array( 'src', 'srcset', 'data-src', 'data-srcset', 'data-lazy-src', 'data-lazy-srcset', 'data-original-set', 'data-original', 'data-orig-file', 'data-large-file', 'data-large_image' ),
		'SOURCE' => array( 'src', 'srcset', 'data-src', 'data-srcset', 'data-lazy-src', 'data-lazy-srcset' ),
		'A' => array( 'href', 'data-src', 'data-large_image', 'data-elementor-lightbox-url' ),
		'LINK' => array( 'imagesrcset' ),
	);
	private const BACKGROUNDS = array( 'data-bg', 'data-background', 'data-background-image', 'data-parallax-image', 'data-lazy-background' );

	public function __construct( private DeliveryIndex $index ) {}

	public function register(): void {
		add_filter( 'wp_content_img_tag', array( $this, 'content_image' ), 20, 3 );
		add_filter( 'wp_get_attachment_image_attributes', array( $this, 'image_attributes' ), 20 );
		add_filter( 'wp_calculate_image_srcset', array( $this, 'image_sources' ), 20 );
		add_filter( 'render_block', array( $this, 'block' ), 20 );
		add_filter( 'the_content', array( $this, 'block' ), 99 );
		add_filter( 'style_loader_tag', array( $this, 'block' ), 20 );
		add_action( 'template_redirect', array( $this, 'template' ), 9 );
	}

	public static function attributes( string $tag, \WP_HTML_Tag_Processor $node ): array {
		$attributes = array_merge( self::ATTRIBUTES[ $tag ] ?? array(), self::BACKGROUNDS );
		if ( 'LINK' === $tag ) {
			$rel = strtolower( (string) $node->get_attribute( 'rel' ) );
			if ( in_array( $rel, array( 'icon', 'shortcut icon', 'apple-touch-icon' ), true ) || ( 'preload' === $rel && 'image' === $node->get_attribute( 'as' ) ) ) {
				$attributes[] = 'href';
			}
		}
		return $attributes;
	}

	public static function base(): string {
		$request = $_SERVER['REQUEST_URI'] ?? '/';
		$home = wp_parse_url( home_url() );
		$path = wp_parse_url( $request, PHP_URL_PATH );
		return $home['scheme'] . '://' . $home['host'] . ( isset( $home['port'] ) ? ':' . $home['port'] : '' ) . ( is_string( $path ) && str_starts_with( $path, '/' ) ? $path : '/' );
	}

	public static function absolute( string $url, string $base ): string {
		if ( '' === $url || '#' === $url[0] || preg_match( '~[\\\\\x00-\x1f]|^(?!https?:)[a-z][a-z0-9+.-]*:~i', $url ) ) {
			return '';
		}
		if ( str_starts_with( $url, '//' ) ) {
			return ( wp_parse_url( $base, PHP_URL_SCHEME ) ?: 'https' ) . ':' . $url;
		}
		return \WP_Http::make_absolute_url( $url, $base );
	}

	public static function url_path( string $url, string $base ): ?string {
		return self::relative_url( $url, $base, wp_get_upload_dir()['baseurl'] );
	}

	private static function relative_url( string $url, string $base, string $root ): ?string {
		$uploads = wp_parse_url( $root );
		$resolved = wp_parse_url( self::absolute( $url, $base ?: home_url( '/' ) ) );
		if ( ! $resolved || ! isset( $resolved['host'], $resolved['path'], $uploads['host'] )
			|| 0 !== strcasecmp( $resolved['host'], $uploads['host'] ) || ( $resolved['port'] ?? null ) !== ( $uploads['port'] ?? null )
			|| ! in_array( $resolved['scheme'] ?? '', array( 'https', 'http' ), true ) || isset( $resolved['user'] ) || isset( $resolved['pass'] ) ) {
			return null;
		}
		$path = rawurldecode( $resolved['path'] );
		$prefix = trailingslashit( rawurldecode( $uploads['path'] ?? '/' ) );
		$relative = str_starts_with( $path, $prefix ) ? substr( $path, strlen( $prefix ) ) : '';
		return $relative && ! preg_match( '~(^|/)\.{1,2}(/|$)|[\\\\:\x00-\x1f]|^/|//~', $relative ) ? $relative : null;
	}

	public static function upload_url( string $path ): string {
		return set_url_scheme( trailingslashit( wp_get_upload_dir()['baseurl'] ) . implode( '/', array_map( 'rawurlencode', explode( '/', $path ) ) ) );
	}

	public static function excluded( string $item, string $type ): bool {
		foreach ( Settings::get()[ 'delivery_exclude_' . $type ] as $prefix ) {
			if ( rtrim( $prefix, '/' ) === $item || ( str_ends_with( $prefix, '/' ) && str_starts_with( $item, $prefix ) ) || '/' === $prefix ) {
				return true;
			}
		}
		return false;
	}

	private function enabled(): bool {
		return Settings::get()['delivery_enabled'] && ! is_admin() && ! wp_doing_cron() && ! is_feed() && ! is_preview()
			&& ! ( defined( 'REST_REQUEST' ) && REST_REQUEST )
			&& ! isset( $_GET['elementor-preview'] ) && ! isset( $_GET['bricks'] )
			&& ! self::excluded( rawurldecode( wp_parse_url( self::base(), PHP_URL_PATH ) ?: '/' ), 'pages' );
	}

	private function variant( string $url, string $base ): ?array {
		$path = self::url_path( $url, $base );
		if ( ! $path || self::excluded( $path, 'files' ) || in_array( wp_check_filetype( $path )['type'], Settings::get()['excluded_mimes'], true ) ) {
			return null;
		}
		$match = $this->index->lookup( $path );
		return $match && ! self::excluded( $match['target'], 'files' ) ? $match : null;
	}

	public function replace( string $url, string $base ): string {
		$match = $this->variant( $url, $base );
		if ( ! $match ) {
			return $url;
		}
		$suffix = strcspn( $url, '?#' );
		return self::upload_url( $match['target'] ) . substr( $url, $suffix );
	}

	/** Preserve whitespace and descriptors. URL tokens can contain commas. */
	public static function srcset( string $value, callable $url, ?callable $width = null ): string {
		return preg_replace_callback( '~(?:^|(?<=,))([,\x09-\x0d ]*)([^\x09-\x0d ]+?)(,+[\x09-\x0d ]*|[\x09-\x0d ]+([^,]*)|$)~', static function ( array $parts ) use ( $url, $width ): string {
			$destination = $url( $parts[2] );
			$descriptor = $parts[3];
			if ( $width && $destination !== $parts[2] && preg_match( '/^(\s*)\d+w(\s*)$/D', $descriptor, $match ) ) {
				$pixels = $width( $parts[2] );
				if ( $pixels ) {
					$descriptor = $match[1] . $pixels . 'w' . $match[2];
				}
			}
			return $parts[1] . $destination . $descriptor;
		}, $value ) ?? $value;
	}

	/** Match CSS URL tokens while leaving ordinary quoted text and comments alone. */
	public static function css( string $css, callable $url ): string {
		// The separate quoted and unquoted branches also handle a parenthesis inside a quoted URL.
		$pattern = <<<'REGEX'
~(@import\s+)(["'])([^"'\\\r\n]+)\2|/\*.*?\*/(*SKIP)(*F)|"(?:\\.|[^"\\])*"(*SKIP)(*F)|'(?:\\.|[^'\\])*'(*SKIP)(*F)|(?<![\w-])url\(\s*(?:"([^"\\\r\n]*)"|'([^'\\\r\n]*)'|([^\s"'()\\]+))\s*\)~is
REGEX;
		return preg_replace_callback( $pattern, static function ( array $parts ) use ( $url ): string {
			$import = '' !== ( $parts[1] ?? '' );
			$source = $import ? $parts[3] : ( ( $parts[4] ?? '' ) ?: ( ( $parts[5] ?? '' ) ?: ( $parts[6] ?? '' ) ) );
			$target = $url( $source, $import );
			if ( $source === $target || preg_match( '/[\x00-\x1f]/', $target ) ) {
				return $parts[0];
			}
			$quoted = '"' . addcslashes( $target, "\\\"" ) . '"';
			return $import ? $parts[1] . $quoted : 'url(' . $quoted . ')';
		}, $css ) ?? $css;
	}

	public function block( string $html ): string {
		return $this->enabled() ? $this->html( $html, self::base() ) : $html;
	}

	public function content_image( string $html, string $context, int $id ): string {
		if ( ! $id || ! $this->enabled() ) {
			return $html;
		}
		$base = self::base();
		$tag = new \WP_HTML_Tag_Processor( $html );
		if ( ! $tag->next_tag( 'IMG' ) || $tag->get_attribute( 'srcset' ) ) {
			return $this->html( $html, $base );
		}
		$src = $tag->get_attribute( 'src' );
		$match = is_string( $src ) ? $this->variant( $src, $base ) : null;
		if ( $match && (int) $match['attachment_id'] === $id ) {
			$metadata = wp_get_attachment_metadata( $id, true );
			$dimensions = array( $match['width'], $match['height'] );
			$url = self::upload_url( $match['target'] );
			$srcset = wp_calculate_image_srcset( $dimensions, $url, $metadata, $id );
			if ( $srcset ) {
				$tag->set_attribute( 'srcset', $srcset );
				if ( ! $tag->get_attribute( 'sizes' ) ) {
					$tag->set_attribute( 'sizes', wp_calculate_image_sizes( $dimensions, $url, $metadata, $id ) );
				}
			}
		}
		return $this->html( $tag->get_updated_html(), $base );
	}

	public function image_attributes( array $attributes ): array {
		if ( $this->enabled() ) {
			$base = self::base();
			foreach ( self::ATTRIBUTES['IMG'] as $name ) {
				if ( is_string( $attributes[ $name ] ?? null ) ) {
					$attributes[ $name ] = $this->attribute( $name, $attributes[ $name ], $base );
				}
			}
		}
		return $attributes;
	}

	public function image_sources( $sources ) {
		if ( is_array( $sources ) && $this->enabled() ) {
			$base = self::base();
			$updated = array();
			foreach ( $sources as $key => $source ) {
				$url = $source['url'];
				$source['url'] = $this->replace( $url, $base );
				if ( $url !== $source['url'] && 'w' === $source['descriptor'] ) {
					$key = $source['value'] = $this->variant( $url, $base )['width'];
				}
				$updated[ $key ] = $source;
			}
			return $updated;
		}
		return $sources;
	}

	public static function is_srcset( string $attribute ): bool {
		return str_ends_with( $attribute, 'srcset' ) || 'data-original-set' === $attribute;
	}

	private function attribute( string $name, string $value, string $base ): string {
		if ( self::is_srcset( $name ) ) {
			return self::srcset( $value, fn( $url ) => $this->replace( $url, $base ), fn( $url ) => $this->variant( $url, $base )['width'] ?? null );
		}
		$updated = $this->replace( trim( $value ), $base );
		return trim( $value ) === $updated ? $value : $updated;
	}

	private function html( string $html, string $base ): string {
		if ( ! str_contains( $html, '<' ) ) {
			return $html;
		}
		if ( stripos( $html, '<base' ) !== false ) {
			$document = new \WP_HTML_Tag_Processor( $html );
			if ( $document->next_tag( 'BASE' ) && is_string( $document->get_attribute( 'href' ) ) ) {
				$base = self::absolute( $document->get_attribute( 'href' ), $base ) ?: $base;
			}
		}
		$builders = Settings::get()['delivery_builders'];
		$elementor = $builders && did_action( 'elementor/loaded' );
		if ( $elementor ) {
			require_once __DIR__ . '/ElementorDelivery.php';
		}
		$tags = new \WP_HTML_Tag_Processor( $html );
		while ( $tags->next_tag() ) {
			$tag = $tags->get_tag();
			$attributes = self::attributes( $tag, $tags );
			$type = $tags->get_attribute( 'type' );
			$replacement_mimes = array();
			foreach ( $attributes as $name ) {
				$value = $tags->get_attribute( $name );
				if ( ! is_string( $value ) ) {
					continue;
				}
				// A picture source can select only one MIME. Leave mixed candidate lists intact.
				if ( 'SOURCE' === $tag && is_string( $type ) && str_starts_with( $type, 'image/' ) ) {
					$mime = array();
					$check = function ( string $url ) use ( $base, $type, &$mime ): string {
						$match = $this->variant( $url, $base );
						$mime[ $match['mime'] ?? $type ] = true;
						return $url;
					};
					self::is_srcset( $name ) ? self::srcset( $value, $check ) : $check( $value );
					if ( count( $mime ) !== 1 || ( $replacement_mimes && $mime !== $replacement_mimes ) ) {
						$replacement_mimes = array();
						continue 2;
					}
					$replacement_mimes = $mime;
				}
			}
			if ( 'IMG' === $tag ) {
				$source = $tags->get_attribute( 'src' );
				$match = is_string( $source ) ? $this->variant( $source, $base ) : null;
				if ( $match && (int) $tags->get_attribute( 'width' ) === $match['old_width'] && (int) $tags->get_attribute( 'height' ) === $match['old_height'] && $match['old_width'] && $match['old_height'] ) {
					$tags->set_attribute( 'width', $match['width'] );
					$tags->set_attribute( 'height', $match['height'] );
				}
			}
			foreach ( $attributes as $name ) {
				$value = $tags->get_attribute( $name );
				if ( is_string( $value ) && ( $new = $this->attribute( $name, $value, $base ) ) !== $value ) {
					$tags->set_attribute( $name, $new );
				}
			}
			if ( $replacement_mimes && ! isset( $replacement_mimes[ $type ] ) ) {
				$tags->set_attribute( 'type', array_key_first( $replacement_mimes ) );
			}
			$style = $tags->get_attribute( 'style' );
			$rewrite = fn( $url ) => $this->replace( $url, $base );
			if ( is_string( $style ) && ( $new = self::css( $style, $rewrite ) ) !== $style ) {
				$tags->set_attribute( 'style', $new );
			}
			if ( 'STYLE' === $tag ) {
				$style = $tags->get_modifiable_text();
				$new = self::css( $style, $rewrite );
				if ( $new !== $style ) {
					$tags->set_modifiable_text( $new );
				}
			}
			if ( $elementor ) {
				ElementorDelivery::slideshow( $tags, $rewrite );
			}
			if ( 'LINK' === $tag && $builders ) {
				$this->stylesheet_link( $tags, $base );
			}
		}
		return $tags->get_updated_html();
	}

	private static function stylesheet_key( string $url, string $base ): ?string {
		$uploads = self::url_path( $url, $base );
		if ( $uploads && preg_match( '~^(?:elementor/css|bricks/css)/[a-z0-9_-]+\.css$~iD', $uploads ) ) {
			return $uploads;
		}
		$content = self::relative_url( $url, $base, content_url() );
		return $content && preg_match( '~^litespeed/css/[a-f0-9]{32}\.css$~D', $content ) ? $content : null;
	}

	private function stylesheet_link( \WP_HTML_Tag_Processor $tag, string $base ): void {
		$href = $tag->get_attribute( 'href' );
		if ( 'stylesheet' !== $tag->get_attribute( 'rel' ) || null !== $tag->get_attribute( 'integrity' ) || ! is_string( $href ) ) {
			return;
		}
		$key = self::stylesheet_key( $href, $base );
		if ( ! $key || ! $this->stylesheet( $key ) ) {
			return;
		}
		$tag->set_attribute( 'href', add_query_arg( 'swa_delivery_css', rawurlencode( $key ), home_url( '/' ) ) );
	}

	private static function stylesheet_location( string $key ): ?array {
		if ( preg_match( '~^elementor/css/[a-z0-9_-]+\.css$~iD', $key ) && did_action( 'elementor/loaded' ) ) {
			return array( LocalImages::path( $key ), self::upload_url( $key ) );
		}
		if ( preg_match( '~^bricks/css/[a-z0-9_-]+\.css$~iD', $key ) && defined( 'BRICKS_VERSION' ) ) {
			return array( LocalImages::path( $key ), self::upload_url( $key ) );
		}
		if ( preg_match( '~^litespeed/css/[a-f0-9]{32}\.css$~D', $key ) && ( defined( 'LSCWP_V' ) || has_action( 'litespeed_purge_all' ) ) ) {
			$file = LocalImages::path_in( $key, WP_CONTENT_DIR );
			return array( $file, content_url( $key ) );
		}
		return null;
	}

	private function stylesheet( string $key ): ?array {
		if ( array_key_exists( $key, $this->stylesheets ) ) {
			return $this->stylesheets[ $key ];
		}
		$this->stylesheets[ $key ] = null;
		$location = self::stylesheet_location( $key );
		if ( ! $location || ! $location[0] ) {
			return null;
		}
		[ $file, $original ] = $location;
		$stamp = @stat( $file );
		if ( ! $stamp || $stamp['size'] > 2 * MB_IN_BYTES || $this->stylesheet_bytes + $stamp['size'] > 8 * MB_IN_BYTES ) {
			return null;
		}
		$generation = get_option( 'swa_delivery_generation', '' );
		$cache_key = hash( 'sha256', $key . ':' . $stamp['mtime'] . ':' . $stamp['size'] . ':' . $generation );
		$known_empty = wp_cache_get( $cache_key, 'swa_delivery' );
		if ( $known_empty ) {
			return null;
		}
		$css = @file_get_contents( $file, false, null, 0, 2 * MB_IN_BYTES + 1 );
		if ( false === $css || strlen( $css ) > 2 * MB_IN_BYTES ) {
			return null;
		}
		$this->stylesheet_bytes += strlen( $css );
		$changed = false;
		$updated = self::css( $css, function ( string $url, bool $import ) use ( $original, &$changed ): string {
			$absolute = self::absolute( $url, $original );
			if ( ! $absolute ) {
				return $url;
			}
			$target = $import ? $absolute : $this->replace( $absolute, $original );
			$changed = $changed || $target !== $absolute;
			return $target;
		} );
		if ( $changed ) {
			$this->stylesheets[ $key ] = array( $updated, $original );
		} else {
			wp_cache_set( $cache_key, 1, 'swa_delivery', MINUTE_IN_SECONDS );
		}
		return $this->stylesheets[ $key ];
	}

	public function template(): void {
		$settings = Settings::get();
		if ( ! in_array( $_SERVER['REQUEST_METHOD'] ?? 'GET', array( 'GET', 'HEAD' ), true ) ) {
			return;
		}
		if ( isset( $_GET['swa_delivery_css'] ) ) {
			$this->serve_css();
		}
		if ( ! $settings['delivery_enabled'] ) {
			return;
		}
		if ( is_404() && $settings['delivery_keep_urls'] ) {
			$path = self::url_path( self::base(), '' );
			$match = $path && ! LocalImages::path( $path ) ? $this->variant( self::base(), '' ) : null;
			$destination = $match ? wp_validate_redirect( self::upload_url( $match['target'] ), '' ) : '';
			if ( $destination ) {
				nocache_headers();
				wp_safe_redirect( $destination, 302, 'Media Optimizer' );
				exit;
			}
		}
		if ( ! $this->enabled() || is_robots() || is_trackback() || is_embed() || ! $settings['delivery_builders'] ) {
			return;
		}
		ob_start( function ( string $html, int $phase ): string {
			if ( ! ( $phase & PHP_OUTPUT_HANDLER_FINAL ) || strlen( $html ) > 8 * MB_IN_BYTES || ! preg_match( '/^\s*(?:<!doctype\s+html\b|<html\b)/i', $html ) ) {
				return $html;
			}
			foreach ( headers_list() as $header ) {
				if ( preg_match( '/^content-type\s*:/i', $header ) && ! preg_match( '~^content-type:\s*text/html\b~i', $header ) ) {
					return $html;
				}
			}
			return $this->html( $html, self::base() );
		} );
	}

	private function serve_css(): never {
		$key = $_GET['swa_delivery_css'];
		$key = is_string( $key ) && strlen( $key ) < 250 ? wp_unslash( $key ) : '';
		$location = self::stylesheet_location( $key );
		$stylesheet = $location && Settings::get()['delivery_builders'] && Settings::get()['delivery_enabled'] ? $this->stylesheet( $key ) : null;
		nocache_headers();
		if ( ! $stylesheet ) {
			if ( $location && wp_validate_redirect( $location[1], '' ) && wp_safe_redirect( $location[1], 302, 'Media Optimizer' ) ) {
				exit;
			}
			status_header( 404 );
			exit;
		}
		status_header( 200 );
		header( 'Content-Type: text/css; charset=UTF-8' );
		header( 'X-Content-Type-Options: nosniff' );
		if ( 'HEAD' !== ( $_SERVER['REQUEST_METHOD'] ?? 'GET' ) ) {
			echo $stylesheet[0];
		}
		exit;
	}
}
