<?php

namespace StudioWeAre\MediaOptimizer;

defined( 'ABSPATH' ) || exit;

final class GitHubUpdates {
	private const SLUG = 'swa-media-optimizer';
	private const REPOSITORY = 'luclagasquie/swa-media-optimizer';
	private const URL = 'https://github.com/' . self::REPOSITORY;

	public function __construct( private string $plugin_file ) {}

	public function check( $update, array $plugin_data, string $plugin_file ) {
		if ( $this->plugin_file !== $plugin_file || self::URL !== ( $plugin_data['UpdateURI'] ?? '' ) ) {
			return $update;
		}

		$current = array(
			'slug'    => self::SLUG,
			'version' => $plugin_data['Version'],
			'url'     => self::URL . '/releases',
		);

		$response = wp_safe_remote_get(
			'https://api.github.com/repos/' . self::REPOSITORY . '/releases/latest',
			array(
				'timeout'             => 5,
				'redirection'         => 0,
				'limit_response_size' => 256 * KB_IN_BYTES,
				'headers'             => array( 'Accept' => 'application/vnd.github+json' ),
			)
		);
		if ( is_wp_error( $response ) || 200 !== wp_remote_retrieve_response_code( $response ) ) {
			return $current;
		}

		$release = json_decode( wp_remote_retrieve_body( $response ), true );
		$tag     = $release['tag_name'] ?? '';
		if ( false !== ( $release['draft'] ?? null ) || false !== ( $release['prerelease'] ?? null )
			|| ! is_string( $tag ) || ! preg_match( '/\Av(\d+\.\d+\.\d+)\z/', $tag, $matches )
			|| ! version_compare( $matches[1], $current['version'], '>' )
			|| ! is_array( $release['assets'] ?? null ) ) {
			return $current;
		}

		$version = $matches[1];
		$archive = self::SLUG . '-' . $version . '.zip';
		$package = self::URL . '/releases/download/' . $tag . '/' . $archive;
		foreach ( $release['assets'] as $asset ) {
			$label = $asset['label'] ?? '';
			if ( $archive !== ( $asset['name'] ?? null ) || $package !== ( $asset['browser_download_url'] ?? null )
				|| 'uploaded' !== ( $asset['state'] ?? null ) || ( $asset['size'] ?? 0 ) <= 0
				|| ! is_string( $label ) || ! preg_match( '/\AWordPress (\d+\.\d+(?:\.\d+)?) \| PHP (\d+\.\d+(?:\.\d+)?)\z/', $label, $requirements ) ) {
				continue;
			}

			if ( ! is_wp_version_compatible( $requirements[1] ) || ! is_php_version_compatible( $requirements[2] ) ) {
				return $current;
			}

			return array(
				'slug'         => self::SLUG,
				'version'      => $version,
				'url'          => self::URL . '/releases/tag/' . $tag,
				'package'      => $package,
				'requires'     => $requirements[1],
				'requires_php' => $requirements[2],
			);
		}

		return $current;
	}

	public function details( $result, string $action, object $args ) {
		if ( 'plugin_information' !== $action || self::SLUG !== ( $args->slug ?? '' ) ) {
			return $result;
		}

		$updates = get_site_transient( 'update_plugins' );
		$release = $updates->response[ $this->plugin_file ] ?? null;
		$url     = $release->url ?? self::URL . '/releases';

		return (object) array(
			'name'         => 'Studio We Are – Media Optimizer',
			'slug'         => self::SLUG,
			'version'      => $release->new_version ?? VERSION,
			'homepage'     => self::URL,
			'requires'     => $release->requires ?? '',
			'requires_php' => $release->requires_php ?? '',
			'sections'     => array(
				'changelog' => '<p><a href="' . esc_url( $url ) . '" target="_blank" rel="noopener noreferrer">GitHub Releases</a></p>',
			),
		);
	}
}
