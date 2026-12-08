<?php
/**
 * Removes everything the plugin stored when it is deleted.
 *
 * @package revisions-digest
 * @since   1.0.0
 */

declare( strict_types=1 );

namespace RevisionsDigest;

defined( 'WP_UNINSTALL_PLUGIN' ) || exit;

/**
 * Removes the plugin's options, post and user meta, cached digests and cron events from the current site.
 *
 * @since 1.0.0
 */
function uninstall_site(): void {
	/**
	 * WordPress database abstraction object.
	 *
	 * @var \wpdb $wpdb
	 */
	global $wpdb;

	$options = [
		'revisions_digest_subscriptions',
		'revisions_digest_webhook_urls',
		'revisions_digest_webhook_last_sent',
		'revisions_digest_webhook_failures',
		'revisions_digest_webhook_retry',
		'revisions_digest_watch',
		'revisions_digest_post_types',
		'revisions_digest_period',
		'revisions_digest_rss_enabled',
		'revisions_digest_cache_version',
		'revisions_digest_network_cache',
		'revisions_digest_ai_summaries',
		'revisions_digest_ai_summary_queue',
		'revisions_digest_ai_client_supported',
	];

	foreach ( $options as $option ) {
		delete_option( $option );
	}

	// The revision each post's digest diffs start from. The key is spelled out
	// because the plugin's classes are not loaded during uninstall.
	delete_post_meta_by_key( '_revisions_digest_public_revision' );

	// Each user's reviewed entries, stored as a user option with this site's prefix.
	delete_metadata( 'user', 0, $wpdb->get_blog_prefix() . 'revisions_digest_reviewed', '', true );

	// Each user's private feed key hash, stored the same way.
	delete_metadata( 'user', 0, $wpdb->get_blog_prefix() . 'revisions_digest_feed_key', '', true );

	// Stored AI summaries.
	delete_post_meta_by_key( '_revisions_digest_ai_summary' );

	// Snapshots of terms, the featured image and tracked fields on revisions.
	delete_post_meta_by_key( '_revisions_digest_snapshot' );

	// Who published and who trashed each post, for "my content".
	delete_post_meta_by_key( '_revisions_digest_published_by' );
	delete_post_meta_by_key( '_revisions_digest_trashed_by' );

	wp_clear_scheduled_hook( 'revisions_digest_send_emails' );
	wp_clear_scheduled_hook( 'revisions_digest_build_network_summary' );
	wp_clear_scheduled_hook( 'revisions_digest_generate_ai_summaries' );

	// Cached digests are keyed by a hash, so they can only be found by prefix.
	// Their rows are deleted directly: with an external object cache the
	// transient API no longer reaches rows written before the cache was
	// enabled. Digests held in that cache expire within the cache lifetime.
	// Test email locks are named after a user or a subscription, so they are
	// found by prefix as well. Locks held in an external object cache expire
	// within a minute.
	$prefixes = [
		'_transient_revisions_digest_',
		'_transient_timeout_revisions_digest_',
		'revisions_digest_test_user_',
		'revisions_digest_test_sub_',
	];

	foreach ( $prefixes as $prefix ) {
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$rows = $wpdb->get_col(
			$wpdb->prepare(
				"SELECT option_name FROM {$wpdb->options} WHERE option_name LIKE %s",
				$wpdb->esc_like( $prefix ) . '%'
			)
		);

		foreach ( $rows as $row ) {
			if ( is_string( $row ) ) {
				delete_option( $row );
			}
		}
	}
}

/**
 * Runs the cleanup on the current site, or on every site of a network.
 *
 * @since 1.0.0
 */
function uninstall(): void {
	if ( ! is_multisite() ) {
		uninstall_site();
		return;
	}

	$site_ids = get_sites(
		[
			'fields' => 'ids',
			'number' => 0,
		]
	);

	foreach ( $site_ids as $site_id ) {
		switch_to_blog( (int) $site_id );
		uninstall_site();
		restore_current_blog();
	}

	uninstall_network();
}

/**
 * Removes the network digest's data, stored once for the whole network.
 *
 * The network widget remembers the sites it showed each super admin in a
 * site transient named after the user, so they can only be found by prefix.
 * The prefix is spelled out because the plugin's classes are not loaded
 * during uninstall. Lists held in an external object cache expire within
 * 15 minutes.
 *
 * @since 1.1.0
 */
function uninstall_network(): void {
	/**
	 * WordPress database abstraction object.
	 *
	 * @var \wpdb $wpdb
	 */
	global $wpdb;

	$prefixes = [
		'_site_transient_revisions_digest_network_shown_',
		'_site_transient_timeout_revisions_digest_network_shown_',
	];

	foreach ( $prefixes as $prefix ) {
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$keys = $wpdb->get_col(
			$wpdb->prepare(
				"SELECT meta_key FROM {$wpdb->sitemeta} WHERE site_id = %d AND meta_key LIKE %s",
				get_current_network_id(),
				$wpdb->esc_like( $prefix ) . '%'
			)
		);

		foreach ( $keys as $key ) {
			if ( is_string( $key ) ) {
				delete_site_option( $key );
			}
		}
	}
}

uninstall();
