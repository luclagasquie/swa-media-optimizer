<?php

namespace StudioWeAre\MediaOptimizer;

defined( 'ABSPATH' ) || exit;

final class DeliveryAudit {
	public const LAST = 'swa_delivery_last_audit';
	private const IMAGE_LIMIT = 256 * KB_IN_BYTES;
	private const DOCUMENT_LIMIT = 8 * MB_IN_BYTES;
	private const MAX_REFERENCES_PER_PAGE = 600;
	private const MODERN = array( 'image/webp', 'image/avif' );

	public function __construct( private DeliveryIndex $index ) {}

	public static function allowed( string $url ): bool {
		$parsed = wp_parse_url( $url );
		$home = wp_parse_url( home_url() );
		if ( strlen( $url ) > 2048 || ! isset( $parsed['host'], $parsed['scheme'] ) || isset( $parsed['user'] ) || isset( $parsed['pass'] )
			|| 0 !== strcasecmp( $parsed['host'], $home['host'] ) || ! in_array( $parsed['scheme'], array( 'http', 'https' ), true )
			|| ( $parsed['port'] ?? null ) !== ( $home['port'] ?? null ) ) {
			return false;
		}
		$path = rawurldecode( $parsed['path'] ?? '/' );
		return ! preg_match( '~[\\\\\x00-\x20]|(^|/)\.{1,2}(/|$)|/(?:wp-admin|wp-json)(?:/|$)|/(?:wp-login|xmlrpc|wp-cron)\.php(?:/|$)~i', $path )
			&& ! preg_match( '~(?:^|&)(?:rest_route|_wpnonce|action|preview|token)=~i', rawurldecode( $parsed['query'] ?? '' ) );
	}

	private function fetch( string $url, string $kind ): array {
		$image = 'image' === $kind;
		$limit = $image ? self::IMAGE_LIMIT : self::DOCUMENT_LIMIT;
		$headers = array(
			'Accept' => $image ? 'image/avif,image/webp,image/apng,image/svg+xml,image/*;q=0.8,*/*;q=0.5' : ( 'css' === $kind ? 'text/css,*/*;q=0.1' : 'text/html,application/xml,text/xml;q=0.9,*/*;q=0.5' ),
			'Accept-Encoding' => 'identity',
		);
		if ( $image ) {
			$headers['Range'] = 'bytes=0-' . ( $limit - 1 );
		}
		$redirects = array();
		for ( $i = 0; $i < 3; ++$i ) {
			if ( ! self::allowed( $url ) ) {
				return array( 'url' => $url, 'error' => __( 'Destination outside the audit scope.', 'swa-media-optimizer' ), 'redirects' => $redirects );
			}
			$response = wp_safe_remote_get( $url, array(
				'headers' => $headers, 'limit_response_size' => $limit, 'timeout' => 3,
				'redirection' => 0, 'cookies' => array(), 'decompress' => false,
			) );
			if ( is_wp_error( $response ) ) {
				return array( 'url' => $url, 'error' => $response->get_error_message(), 'redirects' => $redirects );
			}
			$code = (int) wp_remote_retrieve_response_code( $response );
			$location = wp_remote_retrieve_header( $response, 'location' );
			if ( in_array( $code, array( 301, 302, 303, 307, 308 ), true ) && is_string( $location ) && $location ) {
				$redirects[] = $url;
				$url = Delivery::absolute( $location, $url );
				continue;
			}
			return array( 'url' => $url, 'response' => $response, 'redirects' => $redirects );
		}
		return array( 'url' => $url, 'error' => __( 'Redirect limit reached.', 'swa-media-optimizer' ), 'redirects' => $redirects );
	}

	private function document( string $url, string $kind ): array|\WP_Error {
		$result = $this->fetch( $url, $kind );
		$response = $result['response'] ?? array();
		$body = wp_remote_retrieve_body( $response );
		if ( 200 !== (int) wp_remote_retrieve_response_code( $response ) || ! $body || strlen( $body ) >= self::DOCUMENT_LIMIT ) {
			return new \WP_Error( 'document', $result['error'] ?? __( 'The document was unavailable or exceeded the audit limit.', 'swa-media-optimizer' ) );
		}
		return array( 'body' => $body, 'url' => $result['url'] );
	}

	public function sitemap( string $url ): array|\WP_Error {
		$document = $this->document( $url, 'sitemap' );
		if ( is_wp_error( $document ) ) {
			return $document;
		}
		if ( ! class_exists( '\DOMDocument' ) || preg_match( '/<!DOCTYPE|<!ENTITY/i', $document['body'] ) ) {
			return new \WP_Error( 'sitemap', __( 'The sitemap XML could not be read safely.', 'swa-media-optimizer' ) );
		}
		$xml = new \DOMDocument();
		if ( ! $xml->loadXML( $document['body'], LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING )
			|| ! in_array( $xml->documentElement->localName ?? '', array( 'sitemapindex', 'urlset' ), true ) ) {
			return new \WP_Error( 'sitemap', __( 'The sitemap XML could not be read safely.', 'swa-media-optimizer' ) );
		}
		$index = 'sitemapindex' === $xml->documentElement->localName;
		$urls = array();
		foreach ( $xml->documentElement->childNodes as $node ) {
			if ( $node->localName !== ( $index ? 'sitemap' : 'url' ) ) {
				continue;
			}
			foreach ( $node->childNodes as $item ) {
				$url = trim( $item->textContent );
				if ( 'loc' === $item->localName && self::allowed( $url ) ) {
					$urls[ $url ] = true;
				}
			}
		}
		return array( 'index' => $index, 'urls' => array_keys( $urls ) );
	}

	public function page( string $url, bool $is_css ): array|\WP_Error {
		$result = $this->document( $url, $is_css ? 'css' : 'page' );
		if ( is_wp_error( $result ) ) {
			return $result;
		}
		$references = array();
		$stylesheets = array();
		$base = $result['url'];
		$total = 0;
		$add = static function ( string $value, string $origin ) use ( &$base, &$references, &$total ): string {
			$url = strtok( Delivery::absolute( trim( $value ), $base ), '#' );
			if ( $url && strlen( $url ) <= 2048 && ! isset( $references[ $url ] ) ) {
				++$total;
				if ( count( $references ) < self::MAX_REFERENCES_PER_PAGE ) {
					$references[ $url ] = $origin;
				}
			}
			return $value;
		};
		$css = static function ( string $value, bool $import ) use ( &$base, &$stylesheets, $add ): string {
			$absolute = Delivery::absolute( $value, $base );
			$path = wp_parse_url( $absolute, PHP_URL_PATH ) ?: '';
			$extension = strtolower( pathinfo( $path, PATHINFO_EXTENSION ) );
			if ( $import || 'css' === $extension ) {
				if ( self::allowed( $absolute ) ) {
					$stylesheets[ $absolute ] = true;
				}
				return $value;
			}
			$type = wp_check_filetype( $path )['type'];
			if ( ( $type && ! str_starts_with( $type, 'image/' ) ) || in_array( $extension, array( 'woff', 'woff2', 'ttf', 'otf', 'eot', 'js' ), true ) ) {
				return $value;
			}
			return $add( $value, 'CSS' );
		};
		if ( $is_css ) {
			Delivery::css( $result['body'], $css );
		} else {
			$tags = new \WP_HTML_Tag_Processor( $result['body'] );
			$base_tag = new \WP_HTML_Tag_Processor( $result['body'] );
			if ( $base_tag->next_tag( 'BASE' ) && is_string( $base_tag->get_attribute( 'href' ) ) ) {
				$base = Delivery::absolute( $base_tag->get_attribute( 'href' ), $base ) ?: $base;
			}
			$elementor = did_action( 'elementor/loaded' );
			if ( $elementor ) {
				require_once __DIR__ . '/ElementorDelivery.php';
			}
			while ( $tags->next_tag() ) {
				if ( $elementor ) {
					ElementorDelivery::slideshow( $tags, static fn( $url ) => $add( $url, 'Elementor slideshow' ) );
				}
				$tag = $tags->get_tag();
				$href = $tags->get_attribute( 'href' );
				if ( 'LINK' === $tag && 'stylesheet' === $tags->get_attribute( 'rel' ) && is_string( $href ) ) {
					$css( $href, true );
				}
				if ( 'STYLE' === $tag ) {
					Delivery::css( $tags->get_modifiable_text(), $css );
				}
				$inline = $tags->get_attribute( 'style' );
				if ( is_string( $inline ) ) {
					Delivery::css( $inline, $css );
				}
				foreach ( Delivery::attributes( $tag, $tags ) as $name ) {
					$value = $tags->get_attribute( $name );
					if ( ! is_string( $value ) ) {
						continue;
					}
					$origin = strtolower( $tag ) . '[' . $name . ']';
					if ( Delivery::is_srcset( $name ) ) {
						Delivery::srcset( $value, static fn( $source ) => $add( $source, $origin ) );
					} elseif ( ( 'href' !== $name && 'SOURCE' !== $tag ) || self::looks_like_image( $value ) ) {
						$add( $value, $origin );
					}
				}
			}
		}
		return array( 'refs' => $references, 'styles' => array_keys( $stylesheets ), 'limited' => $total > self::MAX_REFERENCES_PER_PAGE );
	}

	private static function looks_like_image( string $url ): bool {
		$file = wp_parse_url( $url, PHP_URL_PATH ) ?: '';
		return str_starts_with( wp_check_filetype( $file )['type'] ?: '', 'image/' ) || preg_match( '/\.(?:svg|heic|heif|avif)$/i', $file );
	}

	public function image( string $url, string $page, string $origin ): array {
		$referenced = wp_check_filetype( wp_parse_url( $url, PHP_URL_PATH ) ?: '' )['type'] ?: null;
		$path = Delivery::url_path( $url, '' );
		$match = $path ? $this->index->lookup( $path ) : null;
		$row = array(
			'page' => $page, 'url' => $url, 'origin' => $origin, 'referenced' => $referenced,
			'optimized' => $match ? Delivery::upload_url( $match['target'] ) : null,
			'status' => 'unknown', 'verified' => false, 'mime' => null, 'header' => null, 'signature' => null,
			'bytes' => null, 'sample_bytes' => null, 'width' => null, 'height' => null, 'estimate' => null, 'note' => null,
		);
		if ( ! self::allowed( $url ) ) {
			$row['status'] = strcasecmp( wp_parse_url( $url, PHP_URL_HOST ) ?: '', wp_parse_url( home_url(), PHP_URL_HOST ) ?: '' ) ? 'external' : 'unknown';
			return $row;
		}
		$result = $this->fetch( $url, 'image' );
		$response = $result['response'] ?? array();
		$code = (int) wp_remote_retrieve_response_code( $response );
		$row['final_url'] = $result['url'];
		$row['redirects'] = count( $result['redirects'] );
		$row['note'] = $result['error'] ?? null;
		if ( in_array( $code, array( 404, 410 ), true ) ) {
			$row['status'] = 'missing';
		}
		if ( ! in_array( $code, array( 200, 206 ), true ) ) {
			return $row;
		}
		$header = static function ( string $key ) use ( $response ): string {
			$value = wp_remote_retrieve_header( $response, $key );
			return is_string( $value ) ? $value : '';
		};
		$mime = strtolower( trim( strtok( $header( 'content-type' ), ';' ) ?: '' ) );
		$body = wp_remote_retrieve_body( $response );
		$image = $body ? @getimagesizefromstring( $body ) : false;
		$signature = $image['mime'] ?? null;
		$row['header'] = $mime ?: null;
		$row['signature'] = $signature;
		$row['mime'] = $signature ?: ( $mime ?: null );
		$row['width'] = $image[0] ?? null;
		$row['height'] = $image[1] ?? null;
		$row['sample_bytes'] = strlen( $body );
		$row['verified'] = (bool) $signature || ( 'image/svg+xml' === $mime && preg_match( '~<svg[\\s>]~i', substr( $body, 0, 2048 ) ) );
		$row['vary'] = $header( 'vary' );
		$row['cache'] = implode( ' · ', array_filter( array( $header( 'age' ), $header( 'x-cache' ), $header( 'cf-cache-status' ), $header( 'x-litespeed-cache' ) ), 'strlen' ) );
		$length = $header( 'content-length' );
		$range = $header( 'content-range' );
		if ( preg_match( '~^bytes 0-(\d+)/(\d+)$~iD', $range, $parts ) ) {
			$row['bytes'] = (int) $parts[2];
		} elseif ( 200 === $code && ctype_digit( $length ) ) {
			$row['bytes'] = (int) $length;
		} elseif ( 200 === $code && strlen( $body ) < self::IMAGE_LIMIT ) {
			$row['bytes'] = strlen( $body );
		}
		$settings = Settings::get();
		$page_path = wp_parse_url( $page, PHP_URL_PATH ) ?: '/';
		if ( ( $signature && $signature !== $mime ) || ( in_array( $referenced, self::MODERN, true ) && $referenced !== $row['mime'] )
			|| ( 'image/svg+xml' !== $mime && $referenced && ! str_starts_with( $mime, 'image/' ) ) ) {
			$row['status'] = 'mismatch';
		} elseif ( ( $path && Delivery::excluded( $path, 'files' ) ) || Delivery::excluded( $page_path, 'pages' )
			|| in_array( $row['mime'], $settings['excluded_mimes'], true )
			|| ( 'image/gif' === $row['mime'] && $settings['preserve_animation'] )
			|| ( $row['verified'] && ! isset( MediaPolicy::MIMES[ $row['mime'] ] ) ) || ( $row['bytes'] && $row['bytes'] < $settings['minimum_kb'] * KB_IN_BYTES ) ) {
			$row['status'] = 'excluded';
		} elseif ( $signature && in_array( $signature, self::MODERN, true ) ) {
			$row['status'] = 'delivered';
		} elseif ( $row['verified'] ) {
			$row['status'] = $match && in_array( $match['mime'], self::MODERN, true ) ? 'obsolete' : 'unoptimized';
			if ( 'obsolete' === $row['status'] && $row['bytes'] ) {
				$target = LocalImages::path( $match['target'] );
				$size = $target ? @filesize( $target ) : false;
				$row['estimate'] = $size ? max( 0, $row['bytes'] - $size ) : null;
			}
		}
		return $row;
	}
}
