<?php
/**
 * Plugin Name:       Share Preview
 * Description:       Share a link to an unpublished post, page or custom post type. Each link has its own expiry, or none, and can be revoked at any time.
 * Version:           1.0.0
 * Requires at least: 6.5
 * Requires PHP:      8.0
 * Author:            Pixite
 * License:           GPL-2.0-or-later
 * Text Domain:       share-preview
 */

defined( 'ABSPATH' ) || exit;

final class Share_Preview {

	const VERSION      = '1.0.0';
	const OPTION       = 'share_preview_settings';
	const META_TOKEN   = '_share_preview_token';
	const META_EXPIRES = '_share_preview_expires'; // Unix timestamp. 0 means never.
	const QUERY_VAR    = 'sp';

	/** Statuses a preview can be shown for. Published posts redirect to their real URL. */
	const PREVIEW_STATUSES = array( 'draft', 'pending', 'future' );

	/** Post ID that passed the token check on this request. */
	private static int $previewing = 0;

	public static function init(): void {
		add_action( 'admin_init', array( __CLASS__, 'register_settings' ) );
		add_action( 'admin_menu', array( __CLASS__, 'admin_menus' ) );
		add_action( 'add_meta_boxes', array( __CLASS__, 'add_meta_box' ), 10, 2 );
		add_action( 'admin_enqueue_scripts', array( __CLASS__, 'enqueue_assets' ) );
		add_action( 'wp_ajax_share_preview', array( __CLASS__, 'ajax' ) );
		add_action( 'admin_post_share_preview_revoke', array( __CLASS__, 'handle_list_revoke' ) );
		add_action( 'transition_post_status', array( __CLASS__, 'revoke_on_publish' ), 10, 3 );
		add_filter( 'display_post_states', array( __CLASS__, 'post_state' ), 10, 2 );
		add_filter( 'plugin_action_links_' . plugin_basename( __FILE__ ), array( __CLASS__, 'plugin_links' ) );

		if ( ! is_admin() ) {
			add_filter( 'query_vars', array( __CLASS__, 'query_vars' ) );
			add_action( 'pre_get_posts', array( __CLASS__, 'maybe_preview' ) );
		}
	}

	/* -----------------------------------------------------------------
	 * Settings
	 * -------------------------------------------------------------- */

	public static function settings(): array {
		$saved = get_option( self::OPTION, array() );

		return wp_parse_args(
			is_array( $saved ) ? $saved : array(),
			array(
				'post_types'   => self::viewable_post_types(),
				'default_days' => 7,
			)
		);
	}

	/** Every post type with public pages, except media. */
	public static function viewable_post_types(): array {
		$types = array();
		foreach ( get_post_types( array(), 'objects' ) as $type ) {
			if ( 'attachment' !== $type->name && is_post_type_viewable( $type ) ) {
				$types[] = $type->name;
			}
		}
		return $types;
	}

	public static function enabled_post_types(): array {
		$types = (array) self::settings()['post_types'];
		/** Filter the post types that can be shared. */
		return (array) apply_filters( 'share_preview_post_types', $types );
	}

	public static function register_settings(): void {
		register_setting(
			'share_preview',
			self::OPTION,
			array(
				'type'              => 'array',
				'sanitize_callback' => array( __CLASS__, 'sanitize_settings' ),
				'default'           => array(),
			)
		);
	}

	public static function sanitize_settings( $input ): array {
		$input   = is_array( $input ) ? $input : array();
		$allowed = self::viewable_post_types();
		$types   = array_values( array_intersect( array_map( 'sanitize_key', (array) ( $input['post_types'] ?? array() ) ), $allowed ) );
		$days    = $input['default_days'] ?? '7';

		return array(
			'post_types'   => $types,
			'default_days' => 'never' === $days ? 0 : max( 1, min( 365, absint( $days ) ) ),
		);
	}

	public static function admin_menus(): void {
		add_options_page(
			__( 'Share Preview', 'share-preview' ),
			__( 'Share Preview', 'share-preview' ),
			'manage_options',
			'share-preview',
			array( __CLASS__, 'render_settings_page' )
		);

		add_management_page(
			__( 'Shared previews', 'share-preview' ),
			__( 'Shared previews', 'share-preview' ),
			'edit_posts',
			'share-preview-links',
			array( __CLASS__, 'render_links_page' )
		);
	}

	public static function plugin_links( array $links ): array {
		array_unshift(
			$links,
			sprintf( '<a href="%s">%s</a>', esc_url( admin_url( 'options-general.php?page=share-preview' ) ), esc_html__( 'Settings', 'share-preview' ) ),
			sprintf( '<a href="%s">%s</a>', esc_url( admin_url( 'tools.php?page=share-preview-links' ) ), esc_html__( 'Shared previews', 'share-preview' ) )
		);
		return $links;
	}

	public static function render_settings_page(): void {
		$settings = self::settings();
		$enabled  = (array) $settings['post_types'];
		$default  = (int) $settings['default_days'];
		?>
		<div class="wrap">
			<h1><?php esc_html_e( 'Share Preview', 'share-preview' ); ?></h1>
			<form method="post" action="options.php">
				<?php settings_fields( 'share_preview' ); ?>
				<table class="form-table" role="presentation">
					<tr>
						<th scope="row"><?php esc_html_e( 'Post types', 'share-preview' ); ?></th>
						<td>
							<fieldset>
								<?php foreach ( self::viewable_post_types() as $name ) : ?>
									<?php $object = get_post_type_object( $name ); ?>
									<label style="display:block;margin-bottom:4px">
										<input type="checkbox" name="<?php echo esc_attr( self::OPTION ); ?>[post_types][]" value="<?php echo esc_attr( $name ); ?>" <?php checked( in_array( $name, $enabled, true ) ); ?>>
										<?php echo esc_html( $object->labels->name ); ?> <code><?php echo esc_html( $name ); ?></code>
									</label>
								<?php endforeach; ?>
								<p class="description"><?php esc_html_e( 'Turn previews on for these types. Only types with public pages are listed.', 'share-preview' ); ?></p>
							</fieldset>
						</td>
					</tr>
					<tr>
						<th scope="row"><label for="sp-default-days"><?php esc_html_e( 'Default expiry', 'share-preview' ); ?></label></th>
						<td>
							<select id="sp-default-days" name="<?php echo esc_attr( self::OPTION ); ?>[default_days]">
								<?php foreach ( self::expiry_choices() as $value => $label ) : ?>
									<?php if ( 'custom' === $value ) { continue; } ?>
									<option value="<?php echo esc_attr( $value ); ?>" <?php selected( 0 === $default ? 'never' : (string) $default, (string) $value ); ?>><?php echo esc_html( $label ); ?></option>
								<?php endforeach; ?>
							</select>
							<p class="description"><?php esc_html_e( 'Picked by default when someone creates a link. They can change it for each post.', 'share-preview' ); ?></p>
						</td>
					</tr>
				</table>
				<?php submit_button(); ?>
			</form>
		</div>
		<?php
	}

	/* -----------------------------------------------------------------
	 * Links: create, read, revoke
	 * -------------------------------------------------------------- */

	public static function expiry_choices(): array {
		return array(
			'1'      => __( '1 day', 'share-preview' ),
			'3'      => __( '3 days', 'share-preview' ),
			'7'      => __( '7 days', 'share-preview' ),
			'14'     => __( '14 days', 'share-preview' ),
			'30'     => __( '30 days', 'share-preview' ),
			'90'     => __( '90 days', 'share-preview' ),
			'never'  => __( 'Never expires', 'share-preview' ),
			'custom' => __( 'Pick a date…', 'share-preview' ),
		);
	}

	/**
	 * Turn an expiry choice into a timestamp. 0 means never.
	 * A picked date runs to the end of that day in the site's time zone.
	 */
	public static function expiry_timestamp( string $choice, string $date = '' ): int|WP_Error {
		if ( 'never' === $choice ) {
			return 0;
		}

		if ( 'custom' === $choice ) {
			$parsed = DateTimeImmutable::createFromFormat( '!Y-m-d H:i:s', $date . ' 23:59:59', wp_timezone() );
			if ( ! $parsed || $parsed->format( 'Y-m-d' ) !== $date ) {
				return new WP_Error( 'sp_bad_date', __( 'Pick a valid date.', 'share-preview' ) );
			}
			if ( $parsed->getTimestamp() <= time() ) {
				return new WP_Error( 'sp_past_date', __( 'Pick a date in the future.', 'share-preview' ) );
			}
			return $parsed->getTimestamp();
		}

		$days = absint( $choice );
		if ( $days < 1 || $days > 3650 ) {
			return new WP_Error( 'sp_bad_expiry', __( 'Pick an expiry.', 'share-preview' ) );
		}
		return time() + $days * DAY_IN_SECONDS;
	}

	public static function get_token( int $post_id ): string {
		return (string) get_post_meta( $post_id, self::META_TOKEN, true );
	}

	public static function get_expires( int $post_id ): int {
		return (int) get_post_meta( $post_id, self::META_EXPIRES, true );
	}

	public static function is_expired( int $post_id ): bool {
		$expires = self::get_expires( $post_id );
		return $expires > 0 && $expires <= time();
	}

	public static function has_active_link( int $post_id ): bool {
		return '' !== self::get_token( $post_id ) && ! self::is_expired( $post_id );
	}

	public static function create_link( int $post_id, int $expires ): string {
		$token = bin2hex( random_bytes( 16 ) );
		update_post_meta( $post_id, self::META_TOKEN, $token );
		update_post_meta( $post_id, self::META_EXPIRES, $expires );
		return $token;
	}

	public static function revoke_link( int $post_id ): void {
		delete_post_meta( $post_id, self::META_TOKEN );
		delete_post_meta( $post_id, self::META_EXPIRES );
	}

	/**
	 * The shareable URL. Uses the plain ?p= form so it works for drafts,
	 * which don't have a pretty permalink yet.
	 */
	public static function get_link( WP_Post $post ): string {
		$token = self::get_token( $post->ID );
		if ( '' === $token ) {
			return '';
		}

		if ( 'page' === $post->post_type ) {
			$args = array( 'page_id' => $post->ID );
		} elseif ( 'post' === $post->post_type ) {
			$args = array( 'p' => $post->ID );
		} else {
			$args = array( 'p' => $post->ID, 'post_type' => $post->post_type );
		}
		$args[ self::QUERY_VAR ] = $token;

		$url = add_query_arg( $args, home_url( '/' ) );

		/** Filter the shareable preview URL. */
		return (string) apply_filters( 'share_preview_link', $url, $post );
	}

	/** A post can be shared if its type is on, it's been saved, and it isn't live yet. */
	public static function can_share( WP_Post $post ): bool {
		return in_array( $post->post_type, self::enabled_post_types(), true )
			&& in_array( $post->post_status, self::PREVIEW_STATUSES, true );
	}

	public static function revoke_on_publish( string $new_status, string $old_status, WP_Post $post ): void {
		if ( 'publish' === $new_status && 'publish' !== $old_status ) {
			self::revoke_link( $post->ID );
		}
	}

	/* -----------------------------------------------------------------
	 * Editor box
	 * -------------------------------------------------------------- */

	public static function add_meta_box( string $post_type, $post ): void {
		if ( ! $post instanceof WP_Post || ! in_array( $post_type, self::enabled_post_types(), true ) ) {
			return;
		}
		if ( 'publish' === $post->post_status ) {
			return;
		}

		add_meta_box(
			'share-preview',
			__( 'Share preview', 'share-preview' ),
			array( __CLASS__, 'render_meta_box' ),
			$post_type,
			'side',
			'high'
		);
	}

	public static function render_meta_box( WP_Post $post ): void {
		echo '<div class="sp-box" data-post-id="' . esc_attr( (string) $post->ID ) . '">';
		echo self::render_box_inner( $post ); // phpcs:ignore WordPress.Security.EscapeOutput -- escaped inside.
		echo '</div>';
	}

	public static function render_box_inner( WP_Post $post ): string {
		ob_start();

		if ( 'auto-draft' === $post->post_status ) {
			echo '<p>' . esc_html__( 'Save a draft first, then you can share a preview link.', 'share-preview' ) . '</p>';
			return (string) ob_get_clean();
		}

		if ( ! self::can_share( $post ) ) {
			echo '<p>' . esc_html__( 'Preview links are only for posts that aren\'t published yet.', 'share-preview' ) . '</p>';
			return (string) ob_get_clean();
		}

		$token   = self::get_token( $post->ID );
		$default = (int) self::settings()['default_days'];
		$default = 0 === $default ? 'never' : (string) $default;

		if ( '' === $token ) {
			echo '<p>' . esc_html__( 'Anyone with the link can see this draft, without logging in.', 'share-preview' ) . '</p>';
			self::render_expiry_picker( $default );
			echo '<p><button type="button" class="button button-primary" data-sp-op="create">' . esc_html__( 'Create link', 'share-preview' ) . '</button></p>';
			return (string) ob_get_clean();
		}

		$expires = self::get_expires( $post->ID );
		$expired = self::is_expired( $post->ID );
		$link    = self::get_link( $post );

		if ( $expired ) {
			echo '<p class="sp-status sp-expired"><strong>' . esc_html__( 'This link has expired.', 'share-preview' ) . '</strong> ';
			echo esc_html__( 'Set a new expiry to turn it back on. The link stays the same.', 'share-preview' ) . '</p>';
		} else {
			echo '<p><input type="text" class="widefat sp-url" readonly value="' . esc_attr( $link ) . '" aria-label="' . esc_attr__( 'Preview link', 'share-preview' ) . '"></p>';
			echo '<p class="sp-row"><button type="button" class="button" data-sp-op="copy">' . esc_html__( 'Copy link', 'share-preview' ) . '</button> ';
			echo '<a class="button" href="' . esc_url( $link ) . '" target="_blank" rel="noopener">' . esc_html__( 'Open', 'share-preview' ) . '</a></p>';
			echo '<p class="sp-status">' . esc_html( self::describe_expiry( $expires ) ) . '</p>';
		}

		echo '<details class="sp-change"' . ( $expired ? ' open' : '' ) . '><summary>' . esc_html__( 'Change expiry', 'share-preview' ) . '</summary>';
		self::render_expiry_picker( $default );
		echo '<p><button type="button" class="button" data-sp-op="update">' . esc_html__( 'Save expiry', 'share-preview' ) . '</button></p>';
		echo '</details>';

		echo '<p class="sp-row sp-danger">';
		echo '<button type="button" class="button-link" data-sp-op="regenerate" data-sp-confirm="' . esc_attr__( 'Make a new link? The current link will stop working.', 'share-preview' ) . '">' . esc_html__( 'New link', 'share-preview' ) . '</button>';
		echo ' &middot; ';
		echo '<button type="button" class="button-link button-link-delete" data-sp-op="revoke" data-sp-confirm="' . esc_attr__( 'Turn off this link? Anyone who has it will lose access.', 'share-preview' ) . '">' . esc_html__( 'Turn off link', 'share-preview' ) . '</button>';
		echo '</p>';

		return (string) ob_get_clean();
	}

	private static function render_expiry_picker( string $default ): void {
		$id = wp_unique_id( 'sp-expiry-' );
		echo '<p><label for="' . esc_attr( $id ) . '">' . esc_html__( 'Expires after', 'share-preview' ) . '</label><br>';
		echo '<select id="' . esc_attr( $id ) . '" class="sp-expiry">';
		foreach ( self::expiry_choices() as $value => $label ) {
			echo '<option value="' . esc_attr( (string) $value ) . '"' . selected( $default, (string) $value, false ) . '>' . esc_html( $label ) . '</option>';
		}
		echo '</select></p>';
		echo '<p class="sp-date-wrap" hidden><input type="date" class="sp-date" min="' . esc_attr( wp_date( 'Y-m-d' ) ) . '" aria-label="' . esc_attr__( 'Expiry date', 'share-preview' ) . '"></p>';
	}

	public static function describe_expiry( int $expires ): string {
		if ( 0 === $expires ) {
			return __( 'Never expires.', 'share-preview' );
		}
		return sprintf(
			/* translators: 1: date and time, 2: relative time such as "3 days" */
			__( 'Expires %1$s (in %2$s).', 'share-preview' ),
			wp_date( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), $expires ),
			human_time_diff( time(), $expires )
		);
	}

	public static function enqueue_assets( string $hook ): void {
		if ( ! in_array( $hook, array( 'post.php', 'post-new.php' ), true ) ) {
			return;
		}
		$url = plugin_dir_url( __FILE__ );
		wp_enqueue_style( 'share-preview', $url . 'assets/share-preview.css', array(), self::VERSION );
		wp_enqueue_script( 'share-preview', $url . 'assets/share-preview.js', array(), self::VERSION, true );
		wp_localize_script(
			'share-preview',
			'sharePreview',
			array(
				'ajaxUrl' => admin_url( 'admin-ajax.php' ),
				'nonce'   => wp_create_nonce( 'share_preview' ),
				'copied'  => __( 'Copied', 'share-preview' ),
				'error'   => __( 'Something went wrong. Try again.', 'share-preview' ),
			)
		);
	}

	public static function ajax(): void {
		check_ajax_referer( 'share_preview', 'nonce' );

		$post_id = absint( $_POST['post_id'] ?? 0 );
		$post    = get_post( $post_id );
		if ( ! $post || ! current_user_can( 'edit_post', $post_id ) ) {
			wp_send_json_error( array( 'message' => __( 'You can\'t change this post.', 'share-preview' ) ), 403 );
		}
		if ( ! self::can_share( $post ) ) {
			wp_send_json_error( array( 'message' => __( 'This post can\'t be shared.', 'share-preview' ) ), 400 );
		}

		$op     = sanitize_key( $_POST['op'] ?? '' );
		$choice = sanitize_text_field( wp_unslash( $_POST['expiry'] ?? '' ) );
		$date   = sanitize_text_field( wp_unslash( $_POST['date'] ?? '' ) );

		switch ( $op ) {
			case 'create':
			case 'update':
				$expires = self::expiry_timestamp( $choice, $date );
				if ( is_wp_error( $expires ) ) {
					wp_send_json_error( array( 'message' => $expires->get_error_message() ), 400 );
				}
				if ( 'create' === $op || '' === self::get_token( $post_id ) ) {
					self::create_link( $post_id, $expires );
				} else {
					update_post_meta( $post_id, self::META_EXPIRES, $expires );
				}
				break;

			case 'regenerate':
				$expires = self::get_expires( $post_id );
				if ( self::is_expired( $post_id ) ) {
					$expires = (int) self::expiry_timestamp( (string) ( self::settings()['default_days'] ?: 'never' ) );
				}
				self::create_link( $post_id, $expires );
				break;

			case 'revoke':
				self::revoke_link( $post_id );
				break;

			default:
				wp_send_json_error( array( 'message' => __( 'Unknown action.', 'share-preview' ) ), 400 );
		}

		wp_send_json_success( array( 'html' => self::render_box_inner( get_post( $post_id ) ) ) );
	}

	public static function post_state( array $states, WP_Post $post ): array {
		if ( self::has_active_link( $post->ID ) && self::can_share( $post ) ) {
			$states['share_preview'] = __( 'Shared preview', 'share-preview' );
		}
		return $states;
	}

	/* -----------------------------------------------------------------
	 * Tools → Shared previews
	 * -------------------------------------------------------------- */

	public static function render_links_page(): void {
		$posts = get_posts(
			array(
				'post_type'      => self::enabled_post_types() ?: array( 'post' ),
				'post_status'    => self::PREVIEW_STATUSES,
				'posts_per_page' => 500,
				'meta_key'       => self::META_TOKEN, // phpcs:ignore WordPress.DB.SlowDBQuery
				'orderby'        => 'modified',
				'order'          => 'DESC',
			)
		);
		$posts = array_filter( $posts, static fn( $p ) => current_user_can( 'edit_post', $p->ID ) );
		?>
		<div class="wrap">
			<h1><?php esc_html_e( 'Shared previews', 'share-preview' ); ?></h1>
			<?php if ( isset( $_GET['revoked'] ) ) : // phpcs:ignore WordPress.Security.NonceVerification ?>
				<div class="notice notice-success is-dismissible"><p><?php esc_html_e( 'Link turned off.', 'share-preview' ); ?></p></div>
			<?php endif; ?>
			<p><?php esc_html_e( 'Every unpublished post with a preview link. Links turn off by themselves when the post is published.', 'share-preview' ); ?></p>
			<table class="widefat striped">
				<thead>
					<tr>
						<th><?php esc_html_e( 'Title', 'share-preview' ); ?></th>
						<th><?php esc_html_e( 'Type', 'share-preview' ); ?></th>
						<th><?php esc_html_e( 'Status', 'share-preview' ); ?></th>
						<th><?php esc_html_e( 'Expiry', 'share-preview' ); ?></th>
						<th><?php esc_html_e( 'Link', 'share-preview' ); ?></th>
					</tr>
				</thead>
				<tbody>
				<?php if ( ! $posts ) : ?>
					<tr><td colspan="5"><?php esc_html_e( 'No preview links yet.', 'share-preview' ); ?></td></tr>
				<?php endif; ?>
				<?php foreach ( $posts as $p ) : ?>
					<?php
					$expired = self::is_expired( $p->ID );
					$type    = get_post_type_object( $p->post_type );
					$status  = get_post_status_object( $p->post_status );
					?>
					<tr>
						<td><a href="<?php echo esc_url( (string) get_edit_post_link( $p->ID ) ); ?>"><strong><?php echo esc_html( get_the_title( $p ) ?: __( '(no title)', 'share-preview' ) ); ?></strong></a></td>
						<td><?php echo esc_html( $type ? $type->labels->singular_name : $p->post_type ); ?></td>
						<td><?php echo esc_html( $status ? $status->label : $p->post_status ); ?></td>
						<td><?php echo $expired ? '<em>' . esc_html__( 'Expired', 'share-preview' ) . '</em>' : esc_html( self::describe_expiry( self::get_expires( $p->ID ) ) ); ?></td>
						<td>
							<?php if ( ! $expired ) : ?>
								<a href="<?php echo esc_url( self::get_link( $p ) ); ?>" target="_blank" rel="noopener"><?php esc_html_e( 'Open', 'share-preview' ); ?></a> &middot;
							<?php endif; ?>
							<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" style="display:inline">
								<input type="hidden" name="action" value="share_preview_revoke">
								<input type="hidden" name="post_id" value="<?php echo esc_attr( (string) $p->ID ); ?>">
								<?php wp_nonce_field( 'share_preview_revoke_' . $p->ID ); ?>
								<button type="submit" class="button-link button-link-delete"><?php esc_html_e( 'Turn off', 'share-preview' ); ?></button>
							</form>
						</td>
					</tr>
				<?php endforeach; ?>
				</tbody>
			</table>
		</div>
		<?php
	}

	public static function handle_list_revoke(): void {
		$post_id = absint( $_POST['post_id'] ?? 0 );
		check_admin_referer( 'share_preview_revoke_' . $post_id );
		if ( ! current_user_can( 'edit_post', $post_id ) ) {
			wp_die( esc_html__( 'You can\'t change this post.', 'share-preview' ), 403 );
		}
		self::revoke_link( $post_id );
		wp_safe_redirect( admin_url( 'tools.php?page=share-preview-links&revoked=1' ) );
		exit;
	}

	/* -----------------------------------------------------------------
	 * Front end: show the preview
	 * -------------------------------------------------------------- */

	public static function query_vars( array $vars ): array {
		$vars[] = self::QUERY_VAR;
		return $vars;
	}

	public static function maybe_preview( WP_Query $query ): void {
		if ( ! $query->is_main_query() || '' === (string) $query->get( self::QUERY_VAR ) ) {
			return;
		}

		$token   = (string) $query->get( self::QUERY_VAR );
		$post_id = absint( $query->get( 'p' ) ?: $query->get( 'page_id' ) );
		$post    = $post_id ? get_post( $post_id ) : null;

		// Once it's live, old preview links send people to the real page.
		if ( $post && 'publish' === $post->post_status && is_post_publicly_viewable( $post ) ) {
			wp_safe_redirect( get_permalink( $post ), 302 );
			exit;
		}

		$stored = $post ? self::get_token( $post->ID ) : '';
		if ( ! $post || '' === $stored || ! hash_equals( $stored, $token ) ) {
			self::stop( __( 'This preview link isn\'t valid. It may have been turned off or replaced.', 'share-preview' ), 404 );
		}

		if ( ! self::can_share( $post ) ) {
			self::stop( __( 'This preview link isn\'t valid.', 'share-preview' ), 404 );
		}

		if ( self::is_expired( $post->ID ) ) {
			self::stop( __( 'This preview link has expired. Ask the person who sent it for a new one.', 'share-preview' ), 410 );
		}

		self::$previewing = $post->ID;

		// Make sure the right post type is queried, even if the URL left it out.
		$query->set( 'post_type', $post->post_type );
		$query->set( 'post_status', self::PREVIEW_STATUSES );

		add_filter( 'posts_results', array( __CLASS__, 'show_as_published' ), 10, 2 );
		add_filter( 'wp_robots', 'wp_robots_no_robots' );
		nocache_headers(); // send_headers has already run by this point.
		add_filter( 'redirect_canonical', '__return_false' );
		add_filter( 'wp_link_pages_link', array( __CLASS__, 'keep_token_on_page_links' ) );

		/** Fires when a shared preview is about to be shown. */
		do_action( 'share_preview_show', $post );
	}

	/**
	 * WordPress hides drafts from logged-out visitors. Present the one
	 * post that passed the token check as published, for this request only.
	 */
	public static function show_as_published( array $posts, WP_Query $query ): array {
		if ( ! $query->is_main_query() ) {
			return $posts;
		}
		foreach ( $posts as $post ) {
			if ( (int) $post->ID === self::$previewing ) {
				$post->post_status = 'publish';
			}
		}
		return $posts;
	}

	public static function keep_token_on_page_links( string $link ): string {
		$post = get_post( self::$previewing );
		if ( ! $post ) {
			return $link;
		}
		return (string) preg_replace_callback(
			'/href=(["\'])(.*?)\1/',
			static fn( $m ) => 'href=' . $m[1] . esc_url( add_query_arg( self::QUERY_VAR, self::get_token( $post->ID ), html_entity_decode( $m[2] ) ) ) . $m[1],
			$link
		);
	}

	private static function stop( string $message, int $status ): void {
		nocache_headers();
		wp_die(
			esc_html( $message ),
			esc_html__( 'Preview unavailable', 'share-preview' ),
			array( 'response' => $status )
		);
	}
}

Share_Preview::init();
