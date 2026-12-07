<?php
/**
 * Remove the plugin's settings and every preview link.
 */

defined( 'WP_UNINSTALL_PLUGIN' ) || exit;

delete_option( 'share_preview_settings' );
delete_post_meta_by_key( '_share_preview_token' );
delete_post_meta_by_key( '_share_preview_expires' );
delete_post_meta_by_key( '_share_preview_published_code' );
delete_post_meta_by_key( '_share_preview_post_id' );
