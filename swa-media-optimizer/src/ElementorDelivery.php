<?php

namespace StudioWeAre\MediaOptimizer;

defined( 'ABSPATH' ) || exit;

final class ElementorDelivery {
	/** Work with Elementor's public slideshow attribute after dynamic values are rendered. */
	public static function slideshow( \WP_HTML_Tag_Processor $element, callable $url ): void {
		$value = $element->get_attribute( 'data-settings' );
		if ( ! is_string( $value ) || strlen( $value ) > 256 * KB_IN_BYTES || ! str_contains( $value, 'background_slideshow_gallery' ) ) {
			return;
		}
		$settings = json_decode( $value, false, 32, JSON_BIGINT_AS_STRING );
		if ( ! $settings instanceof \stdClass || ! is_array( $settings->background_slideshow_gallery ?? null ) ) {
			return;
		}
		$changed = false;
		foreach ( $settings->background_slideshow_gallery as $slide ) {
			if ( ! $slide instanceof \stdClass || ! is_string( $slide->url ?? null ) ) {
				continue;
			}
			$updated = $url( $slide->url );
			if ( $updated !== $slide->url ) {
				$slide->url = $updated;
				$changed = true;
			}
		}
		if ( $changed && is_string( $json = wp_json_encode( $settings ) ) ) {
			$element->set_attribute( 'data-settings', $json );
		}
	}
}
