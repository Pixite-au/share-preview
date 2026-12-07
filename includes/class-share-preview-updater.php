<?php
/**
 * Updates from GitHub releases.
 *
 * WordPress asks this class whether a newer version exists, using the
 * plugin's "Update URI" header. When a newer release is on GitHub, the
 * normal "Update now" link appears on the Plugins screen, and automatic
 * updates work too.
 *
 * Each release needs a share-preview.zip file attached. The GitHub Action
 * in .github/workflows/release.yml builds and attaches it.
 */

defined( 'ABSPATH' ) || exit;

final class Share_Preview_Updater {

	const REPO      = 'Pixite-au/share-preview';
	const ASSET     = 'share-preview.zip';
	const SLUG      = 'share-preview';
	const CACHE_KEY = 'share_preview_latest_release';
	const CACHE_FOR = 6 * HOUR_IN_SECONDS;

	private static string $file    = '';
	private static string $version = '';

	public static function init( string $file, string $version ): void {
		self::$file    = $file;
		self::$version = $version;

		add_filter( 'update_plugins_github.com', array( __CLASS__, 'check' ), 10, 3 );
		add_filter( 'plugins_api', array( __CLASS__, 'details' ), 10, 3 );
		add_filter( 'upgrader_source_selection', array( __CLASS__, 'fix_folder_name' ), 10, 4 );
		add_filter( 'plugin_row_meta', array( __CLASS__, 'row_links' ), 10, 2 );
		add_action( 'admin_post_share_preview_check_updates', array( __CLASS__, 'force_check' ) );
		add_action( 'upgrader_process_complete', array( __CLASS__, 'clear_cache' ) );
	}

	/**
	 * The latest release, from cache or GitHub. Returns null if GitHub
	 * can't be reached or the release has no zip attached.
	 */
	public static function latest(): ?array {
		$cached = get_site_transient( self::CACHE_KEY );
		if ( is_array( $cached ) ) {
			return $cached ?: null;
		}

		$response = wp_remote_get(
			'https://api.github.com/repos/' . self::REPO . '/releases/latest',
			array(
				'timeout' => 10,
				'headers' => array(
					'Accept'     => 'application/vnd.github+json',
					'User-Agent' => 'share-preview-updater',
				),
			)
		);

		$release = null;
		if ( 200 === wp_remote_retrieve_response_code( $response ) ) {
			$body = json_decode( wp_remote_retrieve_body( $response ), true );
			if ( is_array( $body ) ) {
				$release = self::parse_release( $body );
			}
		}

		// Cache failures too (as an empty array), but for less time, so a
		// GitHub outage doesn't slow every admin page.
		set_site_transient( self::CACHE_KEY, $release ?? array(), $release ? self::CACHE_FOR : HOUR_IN_SECONDS );

		return $release;
	}

	public static function parse_release( array $body ): ?array {
		if ( ! empty( $body['draft'] ) || ! empty( $body['prerelease'] ) ) {
			return null;
		}

		$version = ltrim( (string) ( $body['tag_name'] ?? '' ), 'vV' );
		if ( ! preg_match( '/^\d+(\.\d+)*$/', $version ) ) {
			return null;
		}

		$package = '';
		foreach ( (array) ( $body['assets'] ?? array() ) as $asset ) {
			if ( self::ASSET === ( $asset['name'] ?? '' ) ) {
				$package = (string) $asset['browser_download_url'];
			}
		}
		if ( '' === $package ) {
			return null;
		}

		return array(
			'version'   => $version,
			'package'   => $package,
			'url'       => (string) ( $body['html_url'] ?? 'https://github.com/' . self::REPO ),
			'notes'     => (string) ( $body['body'] ?? '' ),
			'published' => (string) ( $body['published_at'] ?? '' ),
		);
	}

	/** Answers WordPress's "is there an update?" question for this plugin. */
	public static function check( $update, array $plugin_data, string $plugin_file ) {
		if ( plugin_basename( self::$file ) !== $plugin_file ) {
			return $update;
		}

		$release = self::latest();
		if ( ! $release ) {
			return $update;
		}

		// WordPress offers the update only when "version" is higher than the installed one.
		return array(
			'id'           => 'github.com/' . self::REPO,
			'slug'         => self::SLUG,
			'plugin'       => $plugin_file,
			'version'      => $release['version'],
			'new_version'  => $release['version'],
			'url'          => 'https://github.com/' . self::REPO,
			'package'      => $release['package'],
			'requires'     => $plugin_data['RequiresWP'] ?? '',
			'requires_php' => $plugin_data['RequiresPHP'] ?? '',
		);
	}

	/** The "View details" popup on the Plugins screen. */
	public static function details( $result, $action, $args ) {
		if ( 'plugin_information' !== $action || self::SLUG !== ( $args->slug ?? '' ) ) {
			return $result;
		}

		$release = self::latest();
		$notes   = $release ? $release['notes'] : '';

		return (object) array(
			'name'          => 'Share Preview',
			'slug'          => self::SLUG,
			'version'       => $release ? $release['version'] : self::$version,
			'author'        => 'Pixite',
			'homepage'      => 'https://github.com/' . self::REPO,
			'download_link' => $release ? $release['package'] : '',
			'last_updated'  => $release ? $release['published'] : '',
			'requires'      => '6.5',
			'requires_php'  => '8.0',
			'sections'      => array(
				'description' => '<p>' . esc_html__( 'Share a link to an unpublished post, page or custom post type. Each link has its own expiry, or none, and can be turned off at any time.', 'share-preview' ) . '</p>',
				'changelog'   => '' === $notes ? '<p>' . esc_html__( 'See the release notes on GitHub.', 'share-preview' ) . '</p>' : wpautop( esc_html( $notes ) ),
			),
		);
	}

	/** Make sure the plugin lands in wp-content/plugins/share-preview, whatever the zip's folder is called. */
	public static function fix_folder_name( $source, $remote_source, $upgrader, $hook_extra = array() ) {
		if ( is_wp_error( $source ) || ( $hook_extra['plugin'] ?? '' ) !== plugin_basename( self::$file ) ) {
			return $source;
		}

		$wanted = trailingslashit( $remote_source ) . self::SLUG . '/';
		if ( untrailingslashit( $source ) === untrailingslashit( $wanted ) ) {
			return $source;
		}

		global $wp_filesystem;
		if ( $wp_filesystem && $wp_filesystem->move( $source, $wanted, true ) ) {
			return $wanted;
		}
		return new WP_Error( 'share_preview_folder', __( 'Couldn\'t set up the Share Preview folder during the update.', 'share-preview' ) );
	}

	public static function row_links( array $links, string $file ): array {
		if ( plugin_basename( self::$file ) === $file && current_user_can( 'update_plugins' ) ) {
			$url     = wp_nonce_url( admin_url( 'admin-post.php?action=share_preview_check_updates' ), 'share_preview_check_updates' );
			$links[] = '<a href="' . esc_url( $url ) . '">' . esc_html__( 'Check for updates', 'share-preview' ) . '</a>';
		}
		return $links;
	}

	public static function force_check(): void {
		check_admin_referer( 'share_preview_check_updates' );
		if ( ! current_user_can( 'update_plugins' ) ) {
			wp_die( esc_html__( 'You can\'t update plugins on this site.', 'share-preview' ), 403 );
		}
		self::clear_cache();
		delete_site_transient( 'update_plugins' );
		wp_update_plugins();
		wp_safe_redirect( admin_url( 'plugins.php' ) );
		exit;
	}

	public static function clear_cache(): void {
		delete_site_transient( self::CACHE_KEY );
	}
}
