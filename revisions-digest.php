<?php
/**
 * Revisions Digest plugin for WordPress
 *
 * @package   revisions-digest
 * @link      https://github.com/adamsilverstein/revisions-digest
 * @author    John Blackbourn and Adam Silverstein
 * @copyright 2017 John Blackbourn, 2025-2026 Adam Silverstein
 * @license   GPL v2 or later
 *
 * Plugin Name:       Revisions Digest
 * Plugin URI:        https://wordpress.org/plugins/revisions-digest
 * Description:       Digests of content changes, built from revisions and delivered by dashboard widget, email, RSS, REST API, WP-CLI and webhooks.
 * Version:           1.1.0
 * Requires at least: 6.0
 * Requires PHP:      7.4
 * Author:            John Blackbourn, Adam Silverstein
 * Author URI:        https://github.com/adamsilverstein/revisions-digest
 * License:           GPL-2.0-or-later
 * License URI:       https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:       revisions-digest
 *
 * This program is free software; you can redistribute it and/or modify
 * it under the terms of the GNU General Public License as published by
 * the Free Software Foundation; either version 2 of the License, or
 * (at your option) any later version.
 *
 * This program is distributed in the hope that it will be useful,
 * but WITHOUT ANY WARRANTY; without even the implied warranty of
 * MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.  See the
 * GNU General Public License for more details.
 */

declare( strict_types=1 );

namespace RevisionsDigest;

defined( 'ABSPATH' ) || exit;

use WP_Query;
use WP_Post;
use WP_Error;
use WP_User;
use Text_Diff;
use Text_Diff_Renderer;
use WP_Text_Diff_Renderer_Table;

/**
 * Plugin version, used to bust asset caches.
 */
const VERSION = '1.1.0';

// Include the helpers that read typed values from untyped data.
require_once __DIR__ . '/includes/type-helpers.php';

// Include the Digest helper class.
require_once __DIR__ . '/includes/class-block-diff.php';
require_once __DIR__ . '/includes/class-digest.php';

// Include the formatter shared by the REST API and the Abilities API.
require_once __DIR__ . '/includes/class-change-formatter.php';

// Include the per-subscription scope helpers.
require_once __DIR__ . '/includes/subscription-scope.php';

// Include term, featured image and custom field change tracking.
require_once __DIR__ . '/includes/class-meta-changes.php';
Meta_Changes::init();

// Include the REST controller class.
require_once __DIR__ . '/includes/class-rest-controller.php';

// Include and hook the per-user reviewed state.
require_once __DIR__ . '/includes/class-reviewed.php';
Reviewed::init();

// Include and register the full-page digest screen.
require_once __DIR__ . '/includes/class-digest-screen.php';

Digest_Screen::register();

// Include the optional AI summaries, off unless an administrator turns them on.
require_once __DIR__ . '/includes/class-ai-summaries.php';

// Include and register the Abilities API integration.
require_once __DIR__ . '/includes/class-abilities.php';

Abilities::init();

// Include and register the WP-CLI command.
require_once __DIR__ . '/includes/class-cli-command.php';

if ( defined( 'WP_CLI' ) && WP_CLI ) {
	\WP_CLI::add_command( 'revisions-digest', __NAMESPACE__ . '\CLI_Command' );
}

// Include the network-wide digest for multisite.
require_once __DIR__ . '/includes/class-network-digest.php';
Network_Digest::init();

add_action( 'wp_dashboard_setup', __NAMESPACE__ . '\register_dashboard_widget' );

/**
 * Register the dashboard widget for users who can view the digest.
 *
 * @since 1.0.0
 *
 * @return void
 */
function register_dashboard_widget(): void {
	if ( ! current_user_can_view_digest() ) {
		return;
	}

	add_meta_box(
		'revisions_digest_dashboard',
		__( 'Recent Changes', 'revisions-digest' ),
		__NAMESPACE__ . '\widget',
		'index.php',
		'column3',
		'high'
	);
}

/**
 * Get the capabilities that allow viewing the digest.
 *
 * Having any one of them is enough. By default these are the `edit_posts`
 * capability of each post type in the digest, so a role that can edit the
 * digest's content can see it. Each entry is additionally limited to users
 * who can edit that post.
 *
 * Gates the dashboard widget, the RSS feed and the REST endpoint.
 *
 * @since 1.0.0
 *
 * @return string[] Capability names.
 */
function get_view_capabilities(): array {
	$capabilities = [];

	foreach ( Digest::get_post_types() as $post_type ) {
		$post_type_object = get_post_type_object( $post_type );
		$capability       = $post_type_object->cap->edit_posts ?? null;
		if ( is_string( $capability ) && '' !== $capability ) {
			$capabilities[] = $capability;
		}
	}

	$capabilities = empty( $capabilities ) ? [ 'edit_posts' ] : array_values( array_unique( $capabilities ) );

	/**
	 * Filters the capabilities that allow viewing the revisions digest.
	 *
	 * @since 1.0.0
	 *
	 * @param string[]|string $capabilities Capability names, any one of which grants
	 *                                      access. Return a single name to require it.
	 */
	$filtered = apply_filters( 'revisions_digest_view_capability', $capabilities );

	$allowed = [];
	foreach ( (array) $filtered as $capability ) {
		if ( is_string( $capability ) && '' !== $capability ) {
			$allowed[] = $capability;
		}
	}

	return empty( $allowed ) ? $capabilities : $allowed;
}

/**
 * Determine whether the current user can view the digest.
 *
 * @since 1.0.0
 *
 * @return bool Whether the current user has one of the view capabilities.
 */
function current_user_can_view_digest(): bool {
	return user_can_view_digest( wp_get_current_user() );
}

/**
 * Determine whether a user can view the digest.
 *
 * @since 1.0.0
 *
 * @param WP_User $user The user to check.
 * @return bool Whether the user has one of the view capabilities.
 */
function user_can_view_digest( WP_User $user ): bool {
	foreach ( get_view_capabilities() as $capability ) {
		if ( user_can( $user, $capability ) ) {
			return true;
		}
	}

	return false;
}

// Register REST API routes.
add_action(
	'rest_api_init',
	function () {
		$controller = new REST_Controller();
		$controller->register_routes();
	}
);

// Invalidate cached digests whenever content that could appear in a digest changes.
add_action( 'save_post', [ Digest::class, 'flush_cache' ] );
add_action( 'deleted_post', [ Digest::class, 'flush_cache' ] );

// Record when posts become public, so digests never diff what came before.
add_action( 'transition_post_status', [ Digest::class, 'track_status_change' ], 10, 3 );
add_action( 'transition_post_status', [ Digest::class, 'record_publisher' ], 10, 3 );
add_action( 'trashed_post', [ Digest::class, 'record_trasher' ] );
add_action( 'untrashed_post', [ Digest::class, 'forget_trasher' ] );
add_action( 'wp_after_insert_post', [ Digest::class, 'track_public_state' ], 10, 4 );

// Keep the pre-edit state of posts created without a revision, so their first edit can be diffed.
add_action( 'pre_post_update', [ Digest::class, 'save_baseline_revision' ], 10, 2 );

// Enqueue dashboard assets.
add_action( 'admin_enqueue_scripts', __NAMESPACE__ . '\enqueue_dashboard_assets' );

/**
 * Enqueue dashboard widget assets.
 *
 * @param string $hook_suffix The current admin page.
 * @return void
 */
function enqueue_dashboard_assets( string $hook_suffix ): void {
	if ( 'index.php' !== $hook_suffix || ! current_user_can_view_digest() ) {
		return;
	}

	$plugin_url = plugin_dir_url( __FILE__ );

	wp_enqueue_style(
		'revisions-digest-widget',
		$plugin_url . 'assets/css/widget.css',
		[],
		VERSION
	);

	wp_enqueue_script(
		'revisions-digest-widget',
		$plugin_url . 'assets/js/widget.js',
		[ 'wp-a11y', 'wp-api-fetch', 'wp-i18n', 'utils' ],
		VERSION,
		true
	);

	wp_set_script_translations( 'revisions-digest-widget', 'revisions-digest' );

	wp_localize_script(
		'revisions-digest-widget',
		'revisionsDigestData',
		[
			'restUrl'     => rest_url( 'revisions-digest/v1/digest' ),
			'nonce'       => wp_create_nonce( 'wp_rest' ),
			'widgetLimit' => get_widget_limit(),
			'periods'     => [
				Digest::PERIOD_DAY   => __( 'Today', 'revisions-digest' ),
				Digest::PERIOD_WEEK  => __( 'This Week', 'revisions-digest' ),
				Digest::PERIOD_MONTH => __( 'This Month', 'revisions-digest' ),
			],
		]
	);

	// Everyone who reaches this point can view the digest, and so can subscribe.
	wp_enqueue_style(
		'revisions-digest-subscriptions',
		$plugin_url . 'assets/css/subscriptions.css',
		[],
		VERSION
	);

	wp_enqueue_script(
		'revisions-digest-subscriptions',
		$plugin_url . 'assets/js/subscriptions.js',
		[],
		VERSION,
		true
	);

	wp_localize_script(
		'revisions-digest-subscriptions',
		'revisionsDigestSubscriptions',
		[
			'nonce'           => wp_create_nonce( 'revisions_digest_subscription' ),
			'ajaxurl'         => admin_url( 'admin-ajax.php' ),
			'lockedEmail'     => current_user_can( 'manage_options' ) ? '' : wp_get_current_user()->user_email,
			'frequencyLabels' => [
				'daily'   => __( 'Daily', 'revisions-digest' ),
				'weekly'  => __( 'Weekly', 'revisions-digest' ),
				'monthly' => __( 'Monthly', 'revisions-digest' ),
			],
			'i18n'            => [
				'currentSubscriptions' => __( 'Current Subscriptions', 'revisions-digest' ),
				'edit'                 => __( 'Edit', 'revisions-digest' ),
				'deleteLabel'          => __( 'Delete', 'revisions-digest' ),
				'errorOccurred'        => __( 'An error occurred.', 'revisions-digest' ),
				'confirmDelete'        => __( 'Are you sure you want to delete this subscription?', 'revisions-digest' ),
				'sendTest'             => __( 'Send Test', 'revisions-digest' ),
				'sending'              => __( 'Sending...', 'revisions-digest' ),
				'sent'                 => __( 'Sent!', 'revisions-digest' ),
			],
		]
	);
}

/**
 * Get the public URL of a changed post.
 *
 * Trashed posts get no link: their permalink only leads to a 404.
 *
 * @since 1.1.0
 *
 * @param int $post_id Post ID.
 * @return string Permalink, or an empty string when the post is missing or in the trash.
 */
function get_change_post_url( int $post_id ): string {
	if ( 'trash' === get_post_status( $post_id ) ) {
		return '';
	}

	return (string) get_permalink( $post_id );
}

/**
 * Get the edit screen URL for a changed post.
 *
 * Trashed posts get no link: core refuses to edit them, so the link would
 * only lead to an error screen.
 *
 * @since 1.1.0
 *
 * @param int    $post_id Post ID.
 * @param string $context Optional. 'display' to encode ampersands, 'raw' otherwise. Default 'raw'.
 * @return string Edit URL, or an empty string when the post is missing, in
 *                the trash, or not editable by the current user.
 */
function get_change_edit_url( int $post_id, string $context = 'raw' ): string {
	if ( 'trash' === get_post_status( $post_id ) ) {
		return '';
	}

	return (string) get_edit_post_link( $post_id, $context );
}

/**
 * Get the best link for a changed post: its edit screen, or its permalink
 * when the current user cannot edit it, eg. in cron.
 *
 * @since 1.1.0
 *
 * @param int $post_id Post ID.
 * @return string URL, or an empty string when the post is missing or in the trash.
 */
function get_change_link( int $post_id ): string {
	$link = get_change_edit_url( $post_id );

	return '' === $link ? get_change_post_url( $post_id ) : $link;
}

/**
 * Get the URL of the revisions screen for a change.
 *
 * Only edits have a revision to open: added and removed entries carry the
 * post itself rather than a revision. The URL compares the earliest and
 * latest revisions in the period, matching the diff shown for the entry.
 *
 * @since 1.1.0
 *
 * @param array<mixed> $change A change entry from the digest.
 * @return string Revision screen URL, or an empty string when there is none
 *                or the current user cannot edit the post.
 */
function get_change_revision_url( array $change ): string {
	$latest = $change['latest'] ?? null;
	if ( ! $latest instanceof \WP_Post || ! wp_is_post_revision( $latest ) ) {
		return '';
	}

	// A post trashed after its digest was cached has no revisions screen to open.
	if ( 'trash' === get_post_status( $latest->post_parent ) ) {
		return '';
	}

	// Empty when the current user cannot edit the parent post.
	$latest_url = (string) get_edit_post_link( $latest->ID, 'raw' );
	if ( '' === $latest_url ) {
		return '';
	}

	// Compare the same two revisions the entry's diff spans, when there are two.
	$earliest = $change['earliest'] ?? null;
	if ( $earliest instanceof \WP_Post && wp_is_post_revision( $earliest ) && $earliest->ID !== $latest->ID ) {
		return add_query_arg(
			[
				'from' => $earliest->ID,
				'to'   => $latest->ID,
			],
			admin_url( 'revision.php' )
		);
	}

	return $latest_url;
}

/**
 * Dashboard widget callback.
 *
 * @param mixed $no_idea  The object passed to the callback.
 * @param array $meta_box The meta box arguments.
 * @return void
 * @phpstan-param array<string, mixed> $meta_box
 */
function widget( $no_idea, array $meta_box ): void {
	$mine         = is_widget_my_content_on();
	$view_all_url = Digest_Screen::get_url(
		array_filter(
			[
				'period' => get_configured_period(),
				'mine'   => $mine ? '1' : '',
			]
		)
	);
	$digest       = new Digest( get_configured_period(), Digest::GROUP_BY_POST, null, $mine ? [ 'mine' => get_current_user_id() ] : [] );
	$changes      = Digest::to_list( Digest::filter_for_user( $digest->get_changes() ) );
	$shown        = array_slice( $changes, 0, get_widget_limit() );

	// Everything not shown: entries past the widget limit, plus what the digest left out.
	$not_shown = count( $changes ) - count( $shown ) + $digest->get_omitted_count();
	?>
	<div class="revisions-digest-widget">
		<div class="revisions-digest-period-selector">
			<button type="button" class="button revisions-digest-period-btn" data-period="<?php echo esc_attr( Digest::PERIOD_DAY ); ?>">
				<?php esc_html_e( 'Today', 'revisions-digest' ); ?>
			</button>
			<button type="button" class="button revisions-digest-period-btn active" data-period="<?php echo esc_attr( Digest::PERIOD_WEEK ); ?>">
				<?php esc_html_e( 'This Week', 'revisions-digest' ); ?>
			</button>
			<button type="button" class="button revisions-digest-period-btn" data-period="<?php echo esc_attr( Digest::PERIOD_MONTH ); ?>">
				<?php esc_html_e( 'This Month', 'revisions-digest' ); ?>
			</button>
		</div>

		<p class="revisions-digest-view-filter">
			<label>
				<input type="checkbox" class="revisions-digest-mine-toggle" <?php checked( $mine ); ?> />
				<?php esc_html_e( 'My content: only changes other people made to posts I wrote', 'revisions-digest' ); ?>
			</label>
		</p>

		<?php Reviewed::render_widget_controls( Reviewed::count_reviewed( $shown ), count( $shown ), $not_shown ); ?>

		<div class="revisions-digest-loading" style="display: none;">
			<span class="spinner is-active"></span>
			<span><?php esc_html_e( 'Loading...', 'revisions-digest' ); ?></span>
		</div>

		<div class="revisions-digest-error" style="display: none;"></div>

		<div class="revisions-digest-results">
			<?php render_widget_content( $shown, $not_shown, $mine ); ?>
		</div>

		<p class="revisions-digest-view-all">
			<a href="<?php echo esc_url( $view_all_url ); ?>">
				<?php esc_html_e( 'View all changes', 'revisions-digest' ); ?>
			</a>
		</p>

		<?php
		// Outside the results, which the period and My content buttons replace.
		if ( current_user_can_view_digest() ) {
			render_subscription_section();
		}
		?>
	</div>
	<?php
}

/**
 * Name of the user setting that remembers the widget's My content choice.
 *
 * @since 1.1.0
 */
const WIDGET_MINE_SETTING = 'rdmine';

/**
 * Determine whether the current user has My content on in the widget.
 *
 * The choice is kept with WordPress user settings (setUserSetting() in the
 * browser), so the widget is built for it on the first render.
 *
 * @since 1.1.0
 *
 * @return bool Whether My content is on.
 */
function is_widget_my_content_on(): bool {
	return '1' === get_user_setting( WIDGET_MINE_SETTING, '0' );
}

/**
 * Get the GMT date of the latest change in a digest entry.
 *
 * Modified entries use the latest revision in the period. Removed entries use
 * the post's modified date, which is when it was trashed. Added entries use the
 * publish date, because publishing a scheduled post leaves its modified date alone.
 *
 * @since 1.1.0
 *
 * @param array<mixed> $change A change entry from the digest.
 * @return string GMT date in MySQL format, or an empty string when unknown.
 */
function get_change_modified_gmt( array $change ): string {
	$latest = $change['latest'] ?? null;

	if ( ! $latest instanceof \WP_Post ) {
		return '';
	}

	$field = Digest::get_change_date_field( $change ) . '_gmt';
	$date  = to_string( $latest->$field );

	return '0000-00-00 00:00:00' === $date ? '' : $date;
}

/**
 * Get a human readable description of how long ago a change was made.
 *
 * Computed on every call rather than stored on the entry, because entries
 * are cached and a stored relative time would go stale.
 *
 * @since 1.1.0
 *
 * @param array<mixed> $change A change entry from the digest.
 * @return string Text such as "3 hours ago", or an empty string when unknown.
 */
function get_change_time_ago( array $change ): string {
	$modified_gmt = get_change_modified_gmt( $change );
	if ( '' === $modified_gmt ) {
		return '';
	}

	$modified = strtotime( $modified_gmt . ' +0000' );
	if ( false === $modified ) {
		return '';
	}

	// A date slightly in the future (clock skew) reads as just now, not as "N ago".
	$now = time();

	/* translators: %s: human readable time difference, eg. "3 hours" */
	return sprintf( __( '%s ago', 'revisions-digest' ), human_time_diff( min( $modified, $now ), $now ) );
}

/**
 * Get the markup for the relative time shown next to an entry's authors.
 *
 * @since 1.1.0
 *
 * @param array<mixed> $change A change entry from the digest.
 * @return string Escaped HTML with a leading space, or an empty string when the time is unknown.
 */
function get_change_time_html( array $change ): string {
	$time_ago = get_change_time_ago( $change );
	if ( '' === $time_ago ) {
		return '';
	}

	return sprintf(
		' <time class="revisions-digest-time" datetime="%1$s">%2$s</time>',
		esc_attr( mysql_to_rfc3339( get_change_modified_gmt( $change ) ) . '+00:00' ),
		esc_html( $time_ago )
	);
}

/**
 * Get the line that says who is behind a change.
 *
 * Only edits are "changed by" someone. Added and removed entries name the
 * post author, who wrote the content but did not necessarily publish or
 * trash it. With no author to name, the line says what kind of change it is.
 * Matches getSummaryText() in assets/js/widget.js.
 *
 * @since 1.1.0
 *
 * @param array<mixed>  $change  A change entry from the digest.
 * @param array<string> $authors Display names of the change's authors.
 * @return string The unescaped line.
 */
function get_change_byline( array $change, array $authors ): string {
	$type = $change['type'] ?? 'modified';

	if ( empty( $authors ) ) {
		if ( 'added' === $type ) {
			return __( 'New content', 'revisions-digest' );
		}
		if ( 'removed' === $type ) {
			return __( 'Removed content', 'revisions-digest' );
		}
		return __( 'View changes', 'revisions-digest' );
	}

	switch ( $type ) {
		case 'added':
			/* translators: %l: comma-separated list of author names */
			return wp_sprintf( __( 'New content by %l', 'revisions-digest' ), $authors );
		case 'removed':
			/* translators: %l: comma-separated list of author names */
			return wp_sprintf( __( 'Removed content by %l', 'revisions-digest' ), $authors );
		default:
			/* translators: %l: comma-separated list of author names */
			return wp_sprintf( __( 'Changed by %l', 'revisions-digest' ), $authors );
	}
}

/**
 * Get the maximum number of changes the dashboard widget shows.
 *
 * Never more than 100, the most one REST request returns, so the widget
 * shows the same entries before and after it reloads them.
 *
 * @since 1.1.0
 *
 * @return int Maximum number of changes, from 1 to 100.
 */
function get_widget_limit(): int {
	/**
	 * Filters the maximum number of changes the dashboard widget shows.
	 *
	 * The newest changes are shown. The email and WP-CLI output are not
	 * affected, they list everything in the digest. Values above 100 are
	 * lowered to 100, and -1 means 100.
	 *
	 * @since 1.1.0
	 *
	 * @param int $limit Maximum number of changes. Default 20.
	 */
	$limit = apply_filters( 'revisions_digest_widget_limit', 20 );
	$limit = is_numeric( $limit ) ? (int) $limit : 20;

	if ( -1 === $limit ) {
		return 100;
	}

	return min( 100, max( 1, $limit ) );
}

/**
 * Get the notice shown when a digest leaves changes out.
 *
 * The count is site-wide and an upper bound, so the wording stays true when
 * the viewer sees only some of the digest.
 *
 * @since 1.1.0
 *
 * @param int $omitted Number of changes not shown.
 * @return string The notice, or an empty string when nothing was left out.
 */
function get_omitted_changes_notice( int $omitted ): string {
	if ( $omitted < 1 ) {
		return '';
	}

	return sprintf(
		/* translators: %s: number of changes */
		_n(
			'Up to %s more change is not shown.',
			'Up to %s more changes are not shown.',
			$omitted,
			'revisions-digest'
		),
		number_format_i18n( $omitted )
	);
}

/**
 * Render the widget content from changes array.
 *
 * @since 1.1.0 Added the `$omitted` parameter.
 * @since 1.1.0 Added the `$mine` parameter.
 *
 * @param array $changes Array of changes to render.
 * @param int   $omitted Optional. Number of changes not shown. Default 0.
 * @param bool  $mine    Optional. Whether the changes are limited to the user's content. Default false.
 * @return void
 * @phpstan-param list<RevisionsDigestChange> $changes
 */
function render_widget_content( array $changes, int $omitted = 0, bool $mine = false ): void {
	if ( empty( $changes ) ) {
		echo '<p class="revisions-digest-empty">';
		if ( $mine ) {
			esc_html_e( 'Nobody else has changed your content in this period.', 'revisions-digest' );
		} else {
			esc_html_e( 'There have been no content changes in this period.', 'revisions-digest' );
		}
		echo '</p>';
	} else {
		foreach ( $changes as $change ) {
			echo Reviewed::get_block_open_tag( $change ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped

			// Either URL can be missing, eg. for a post deleted while its cached entry is still served.
			$post_url     = get_change_post_url( $change['post_id'] );
			$edit_url     = get_change_edit_url( $change['post_id'], 'display' );
			$revision_url = get_change_revision_url( $change );

			echo '<h3>';
			if ( $post_url ) {
				printf(
					'<a href="%1$s">%2$s</a>',
					esc_url( $post_url ),
					esc_html( get_the_title( $change['post_id'] ) )
				);
			} else {
				echo esc_html( get_the_title( $change['post_id'] ) );
			}
			if ( $edit_url ) {
				printf(
					' <a href="%1$s" class="revisions-digest-edit-link">%2$s</a>',
					esc_url( $edit_url ),
					esc_html__( 'Edit', 'revisions-digest' )
				);
			}
			if ( $revision_url ) {
				printf(
					' <a href="%1$s" class="revisions-digest-edit-link revisions-digest-revision-link">%2$s</a>',
					esc_url( $revision_url ),
					esc_html__( 'Revisions', 'revisions-digest' )
				);
			}
			echo Reviewed::get_button_html( $change ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
			echo '</h3>';

			$diffstat       = get_change_diffstat( $change );
			$diffstat_parts = [];

			if ( $diffstat['added'] > 0 ) {
				$diffstat_parts[] = sprintf(
					'<span class="revisions-digest-added">%s</span>',
					esc_html(
						sprintf(
							/* translators: %s: number of lines added */
							_n( '%s line added', '%s lines added', $diffstat['added'], 'revisions-digest' ),
							number_format_i18n( $diffstat['added'] )
						)
					)
				);
			}

			if ( $diffstat['removed'] > 0 ) {
				$diffstat_parts[] = sprintf(
					'<span class="revisions-digest-removed">%s</span>',
					esc_html(
						sprintf(
							/* translators: %s: number of lines removed */
							_n( '%s line removed', '%s lines removed', $diffstat['removed'], 'revisions-digest' ),
							number_format_i18n( $diffstat['removed'] )
						)
					)
				);
			}

			if ( ! empty( $diffstat_parts ) ) {
				echo '<p class="revisions-digest-diffstat">' . implode( ' ', $diffstat_parts ) . '</p>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
			}

			AI_Summaries::render_summary( $change );

			$authors = array_filter(
				array_map(
					function ( int $user_id ) {
						$user = get_userdata( $user_id );
						if ( ! $user ) {
								return false;
						}

						return $user->display_name;
					},
					$change['authors']
				)
			);

			$change_type = $change['type'] ?? 'modified';

			$changes_by = get_change_byline( $change, $authors );
			echo '<details class="revisions-digest-details">';
			printf(
				'<summary>%1$s%2$s</summary>',
				esc_html( $changes_by ),
				get_change_time_html( $change ) // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
			);

			if ( 'added' === $change_type ) {
				echo '<p class="revisions-digest-status">' . esc_html__( 'New content published in this period.', 'revisions-digest' ) . '</p>';
			} elseif ( 'removed' === $change_type ) {
				echo '<p class="revisions-digest-status">' . esc_html__( 'Content removed in this period.', 'revisions-digest' ) . '</p>';
			}

			if ( ! empty( $change['title_rendered'] ) ) {
				echo '<h4>' . esc_html__( 'Title', 'revisions-digest' ) . '</h4>';
				echo '<table class="diff">';
				echo $change['title_rendered']; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
				echo '</table>';
			}

			if ( ! empty( $change['excerpt_rendered'] ) ) {
				echo '<h4>' . esc_html__( 'Excerpt', 'revisions-digest' ) . '</h4>';
				echo '<table class="diff">';
				echo $change['excerpt_rendered']; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
				echo '</table>';
			}

			if ( ! empty( $change['rendered'] ) ) {
				echo '<h4>' . esc_html__( 'Content', 'revisions-digest' ) . '</h4>';
				echo '<table class="diff">';
				echo $change['rendered']; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
				echo '</table>';
			}

			echo Meta_Changes::render_html( (array) ( $change['meta_changes'] ?? [] ) ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped in render_html().

			echo '</details>';
			echo '</div>';
		}
	}

	if ( $omitted > 0 ) {
		echo '<p class="revisions-digest-omitted">' . esc_html( get_omitted_changes_notice( $omitted ) ) . '</p>';
	}
}

/**
 * Get the lines added and removed for a change.
 *
 * The counts are stored on the entry when the digest is computed. Entries
 * cached before the counts existed report zero for both.
 *
 * @since 1.1.0
 *
 * @param array<mixed> $change A change entry from the digest.
 * @return array{added: int, removed: int} Line counts.
 */
function get_change_diffstat( array $change ): array {
	return [
		'added'   => is_numeric( $change['lines_added'] ?? null ) ? (int) $change['lines_added'] : 0,
		'removed' => is_numeric( $change['lines_removed'] ?? null ) ? (int) $change['lines_removed'] : 0,
	];
}

/**
 * Render the email subscription section in the widget.
 */
function render_subscription_section(): void {
	$current_user  = wp_get_current_user();
	$subscriptions = get_email_subscriptions();

	// Only users who manage the site see subscriptions owned by other users.
	if ( ! current_user_can( 'manage_options' ) ) {
		$subscriptions = array_filter(
			$subscriptions,
			static function ( $subscription ) use ( $current_user ): bool {
				return get_subscription_owner_id( $subscription ) === $current_user->ID;
			}
		);
	}
	$nonce = wp_create_nonce( 'revisions_digest_subscription' );
	?>
	<div class="activity-block revisions-digest-subscriptions">
		<h3><?php esc_html_e( 'Email Subscriptions', 'revisions-digest' ); ?></h3>

		<?php render_subscription_form( $current_user->user_email, $nonce ); ?>

		<?php render_subscription_list( $subscriptions, $nonce ); ?>
	</div>
	<?php
}

/**
 * Render the subscription form.
 *
 * @param string $default_email The default email address.
 * @param string $nonce         The security nonce.
 */
function render_subscription_form( string $default_email, string $nonce ): void {
	// Users who do not manage the site can only subscribe their own address.
	$email_locked = ! current_user_can( 'manage_options' );
	?>
	<form id="revisions-digest-add-subscription" class="revisions-digest-form">
		<p>
			<label for="revisions-digest-email"><?php esc_html_e( 'Email Address:', 'revisions-digest' ); ?></label>
			<input type="email" id="revisions-digest-email" name="email" value="<?php echo esc_attr( $default_email ); ?>" required <?php echo $email_locked ? 'readonly' : ''; ?> />
		</p>
		<p>
			<label for="revisions-digest-frequency"><?php esc_html_e( 'Frequency:', 'revisions-digest' ); ?></label>
			<select id="revisions-digest-frequency" name="frequency">
				<option value="daily"><?php esc_html_e( 'Daily', 'revisions-digest' ); ?></option>
				<option value="weekly" selected><?php esc_html_e( 'Weekly', 'revisions-digest' ); ?></option>
				<option value="monthly"><?php esc_html_e( 'Monthly', 'revisions-digest' ); ?></option>
			</select>
		</p>
		<?php render_subscription_scope_fields( 'revisions-digest' ); ?>
		<p>
			<button type="submit" class="button button-primary"><?php esc_html_e( 'Subscribe', 'revisions-digest' ); ?></button>
		</p>
		<div class="revisions-digest-message" style="display:none;"></div>
	</form>
	<?php
}

/**
 * Render the list of existing subscriptions.
 *
 * @param array  $subscriptions The subscriptions array.
 * @param string $nonce         The security nonce.
 * @phpstan-param array<string, RevisionsDigestSubscription> $subscriptions
 */
function render_subscription_list( array $subscriptions, string $nonce ): void {
	$has_subscriptions = ! empty( $subscriptions );
	$current_user_id   = get_current_user_id();
	$email_locked      = ! current_user_can( 'manage_options' );

	$frequency_labels = [
		'daily'   => __( 'Daily', 'revisions-digest' ),
		'weekly'  => __( 'Weekly', 'revisions-digest' ),
		'monthly' => __( 'Monthly', 'revisions-digest' ),
	];
	?>
	<?php if ( $has_subscriptions ) : ?>
		<h4><?php esc_html_e( 'Current Subscriptions', 'revisions-digest' ); ?></h4>
		<ul id="revisions-digest-subscription-list">
			<?php foreach ( $subscriptions as $id => $subscription ) : ?>
				<li data-id="<?php echo esc_attr( $id ); ?>">
					<span class="subscription-email"><?php echo esc_html( get_subscription_recipient( $subscription ) ); ?></span>
					<span class="subscription-frequency">(<?php echo esc_html( $frequency_labels[ $subscription['frequency'] ] ?? $subscription['frequency'] ); ?>)</span>
					<span class="subscription-scope"><?php echo esc_html( get_subscription_scope_summary( $subscription ) ); ?></span>
					<?php if ( get_subscription_owner_id( $subscription ) !== $current_user_id ) : ?>
						<span class="subscription-owner"><?php echo esc_html( get_subscription_owner_label( $subscription ) ); ?></span>
					<?php endif; ?>
					<span class="subscription-actions">
						<a href="#" class="edit-subscription" data-id="<?php echo esc_attr( $id ); ?>" data-email="<?php echo esc_attr( get_subscription_recipient( $subscription ) ); ?>" data-frequency="<?php echo esc_attr( $subscription['frequency'] ); ?>" data-scope="<?php echo esc_attr( (string) wp_json_encode( get_subscription_scope( $subscription ) ) ); ?>"><?php esc_html_e( 'Edit', 'revisions-digest' ); ?></a>
						|
						<a href="#" class="delete-subscription" data-id="<?php echo esc_attr( $id ); ?>"><?php esc_html_e( 'Delete', 'revisions-digest' ); ?></a>
						|
						<a href="#" class="test-subscription" data-id="<?php echo esc_attr( $id ); ?>"><?php esc_html_e( 'Send Test', 'revisions-digest' ); ?></a>
					</span>
				</li>
			<?php endforeach; ?>
		</ul>
	<?php else : ?>
		<ul id="revisions-digest-subscription-list" class="hidden"></ul>
	<?php endif; ?>

	<!-- Edit modal -->
	<div id="revisions-digest-edit-modal" style="display:none;">
		<form id="revisions-digest-edit-form">
			<input type="hidden" id="edit-subscription-id" name="id" value="" />
			<p>
				<label for="edit-subscription-email"><?php esc_html_e( 'Email Address:', 'revisions-digest' ); ?></label>
				<input type="email" id="edit-subscription-email" name="email" required <?php echo $email_locked ? 'readonly' : ''; ?> />
			</p>
			<p>
				<label for="edit-subscription-frequency"><?php esc_html_e( 'Frequency:', 'revisions-digest' ); ?></label>
				<select id="edit-subscription-frequency" name="frequency">
					<option value="daily"><?php esc_html_e( 'Daily', 'revisions-digest' ); ?></option>
					<option value="weekly"><?php esc_html_e( 'Weekly', 'revisions-digest' ); ?></option>
					<option value="monthly"><?php esc_html_e( 'Monthly', 'revisions-digest' ); ?></option>
				</select>
			</p>
			<?php render_subscription_scope_fields( 'edit-subscription' ); ?>
			<p>
				<button type="submit" class="button button-primary"><?php esc_html_e( 'Update', 'revisions-digest' ); ?></button>
				<button type="button" class="button cancel-edit"><?php esc_html_e( 'Cancel', 'revisions-digest' ); ?></button>
			</p>
		</form>
	</div>
	<?php
}

/**
 * Get digest changes (backward compatibility function)
 *
 * @return array[] {
 *     Array of data about the changes.
 *
 *     @type array ...$0 {
 *         Data about the changes
 *
 *         @type int       $post_id       The post ID
 *         @type WP_Post   $earliest      The earliest revision.
 *         @type WP_Post   $latest        The latest revision.
 *         @type Text_Diff $diff          The diff object.
 *         @type string    $rendered      The rendered diff.
 *         @type int[]     $authors       The IDs of authors of the changes.
 *         @type int       $lines_added   Lines added across the content, title and excerpt.
 *         @type int       $lines_removed Lines removed across the content, title and excerpt.
 *     }
 * }
 * @phpstan-return list<RevisionsDigestChange>
 */
function get_digest_changes(): array {
	$digest = new Digest( get_configured_period() );
	return Digest::to_list( $digest->get_changes() );
}

/**
 * Get the configured digest period.
 *
 * Reads the `revisions_digest_period` option, falling back to a weekly
 * period when unset or invalid.
 *
 * @return string One of the Digest::PERIOD_* constants.
 */
function get_configured_period(): string {
	$period = get_option( 'revisions_digest_period', Digest::PERIOD_WEEK );

	return sanitize_period_setting( $period );
}

/**
 * Get digest changes for a specific period
 *
 * @param string $period Time period (day, week, month).
 * @param string $group_by How to group results.
 * @return array Digest changes.
 * @phpstan-return RevisionsDigestChanges
 */
function get_digest_changes_for_period( string $period = Digest::PERIOD_WEEK, string $group_by = Digest::GROUP_BY_POST ): array {
	$digest = new Digest( $period, $group_by );
	return $digest->get_changes();
}

/**
 * Get digest changes with intelligent descriptions
 *
 * @param string $period Time period (day, week, month).
 * @param string $group_by How to group results.
 * @return array Digest changes with descriptions.
 * @phpstan-return RevisionsDigestDescribedChanges
 */
function get_digest_with_descriptions( string $period = Digest::PERIOD_WEEK, string $group_by = Digest::GROUP_BY_POST ): array {
	$digest = new Digest( $period, $group_by );
	return $digest->get_grouped_changes();
}

/**
 * Undocumented function
 *
 * @param int $timeframe Fetch posts which have been modified since this timestamp.
 * @return int[] Array of post IDs.
 */
function get_updated_posts( int $timeframe ): array {
	$earliest = gmdate( 'Y-m-d H:i:s', $timeframe );

	/**
	 * Filters the post types included in the revisions digest.
	 *
	 * @param string[] $post_types Array of post type slugs. Default: array( 'page' ).
	 */
	$default_types = get_option( 'revisions_digest_post_types', [ 'page' ] );
	$post_types    = apply_filters( 'revisions_digest_post_types', $default_types );

	// A filter may return a single slug. WP_Query treats an empty list as
	// "post", so fall back to the default when nothing usable is left.
	$post_types = array_values( array_filter( (array) $post_types ) );
	if ( ! $post_types ) {
		$post_types = [ 'page' ];
	}

	// Fetch IDs of all posts that have been modified within the time period.
	$modified = new WP_Query(
		[
			'fields'       => 'ids',
			'post_type'    => $post_types,
			'post_status'  => 'publish',
			'has_password' => false,
			'date_query'   => [
				'after'  => $earliest,
				'column' => 'post_modified_gmt',
			],
		]
	);

	return array_map(
		static function ( $post ): int {
			return $post instanceof WP_Post ? $post->ID : (int) $post;
		},
		$modified->posts
	);
}

/**
 * Stop autoloading the options that hold subscriber emails and webhook URLs.
 *
 * Covers options created before they were written with autoload off, and the
 * webhook URLs option, which the Settings API creates autoloaded.
 *
 * @since 1.0.0
 */
function disable_sensitive_option_autoload(): void {
	// Added in WordPress 6.4.
	if ( ! function_exists( 'wp_set_options_autoload' ) ) {
		return;
	}

	$autoloaded = wp_load_alloptions();
	$options    = [];
	foreach ( [ 'revisions_digest_subscriptions', 'revisions_digest_webhook_urls' ] as $option ) {
		if ( isset( $autoloaded[ $option ] ) ) {
			$options[] = $option;
		}
	}

	if ( $options ) {
		wp_set_options_autoload( $options, false );
	}
}
add_action( 'admin_init', __NAMESPACE__ . '\disable_sensitive_option_autoload' );

/**
 * Get the stored email subscriptions as they are, including malformed entries.
 *
 * Code that saves the list back reads it through this, so an entry the
 * plugin cannot read is kept rather than deleted as a side effect. Code that
 * sends or shows subscriptions uses {@see get_email_subscriptions()}.
 *
 * @since 1.1.0
 *
 * @return array<mixed> The stored subscriptions keyed by ID, or an empty array when the option is not an array.
 */
function get_stored_subscriptions(): array {
	$stored = get_option( 'revisions_digest_subscriptions', [] );

	return is_array( $stored ) ? $stored : [];
}

/**
 * Get all email subscriptions.
 *
 * @return array Array of subscriptions keyed by subscription ID.
 * @phpstan-return array<string, RevisionsDigestSubscription>
 */
function get_email_subscriptions(): array {
	$stored = get_stored_subscriptions();

	$subscriptions = [];
	foreach ( $stored as $id => $subscription ) {
		if ( ! is_array( $subscription ) || ! is_string( $subscription['email'] ?? null ) || ! is_string( $subscription['frequency'] ?? null ) ) {
			continue;
		}

		/**
		 * The core fields are checked; the optional ones are passed through.
		 *
		 * @var RevisionsDigestSubscription $subscription
		 */
		$subscriptions[ (string) $id ] = $subscription;
	}

	return $subscriptions;
}

/**
 * Get a single subscription by ID.
 *
 * @param string $id The subscription ID.
 * @return array|null The subscription data or null if not found.
 * @phpstan-return RevisionsDigestSubscription|null
 */
function get_subscription( string $id ): ?array {
	$subscriptions = get_email_subscriptions();
	return $subscriptions[ $id ] ?? null;
}

/**
 * Add a new email subscription.
 *
 * @param array $data {
 *     Subscription data.
 *
 *     @type string $email      The email address.
 *     @type string $frequency  The frequency (daily, weekly, monthly).
 *     @type array  $scope      Optional. Narrows the digest, see sanitize_subscription_scope().
 *                              Empty parts fall back to the site-wide settings. Since 1.1.0.
 *     @type array  $post_types Optional. Shorthand for the scope's post types.
 *     @type int    $user_id    The ID of the user who owns the subscription. Defaults to the
 *                              current user. Code that runs without a logged-in user, such as
 *                              WP-CLI, must pass it.
 * }
 * @return string|WP_Error The subscription ID on success, WP_Error on failure.
 * @phpstan-param array{email?: string, frequency?: string, scope?: array<string, mixed>, user_id?: int, post_types?: array<string>} $data
 */
function add_email_subscription( array $data ) {
	$email = sanitize_email( $data['email'] ?? '' );
	if ( ! is_email( $email ) ) {
		return new WP_Error( 'invalid_email', __( 'Invalid email address.', 'revisions-digest' ) );
	}

	$frequency = sanitize_text_field( $data['frequency'] ?? 'weekly' );
	if ( ! in_array( $frequency, [ 'daily', 'weekly', 'monthly' ], true ) ) {
		$frequency = 'weekly';
	}

	$user_id = $data['user_id'] ?? get_current_user_id();
	$user_id = is_numeric( $user_id ) ? (int) $user_id : 0;
	$allowed = check_subscription_recipient( $email, $user_id );
	if ( is_wp_error( $allowed ) ) {
		return $allowed;
	}

	$scope = $data['scope'] ?? [];
	if ( isset( $data['post_types'] ) && is_array( $scope ) ) {
		$scope['post_types'] = $data['post_types'];
	}
	$scope = sanitize_subscription_scope( $scope, $user_id );
	if ( is_wp_error( $scope ) ) {
		return $scope;
	}

	if ( count( get_user_subscription_ids( $user_id ) ) >= get_max_subscriptions_per_user( $user_id ) ) {
		return new WP_Error( 'subscription_limit', __( 'You have reached the maximum number of subscriptions.', 'revisions-digest' ) );
	}

	$subscriptions = get_stored_subscriptions();
	$id            = 'sub_' . wp_generate_password( 12, false );

	$subscriptions[ $id ] = [
		'email'     => $email,
		'frequency' => $frequency,
		'scope'     => $scope,
		'created'   => time(),
		'last_sent' => 0,
		'user_id'   => $user_id,
	];

	if ( ! update_option( 'revisions_digest_subscriptions', $subscriptions, false ) ) {
		return new WP_Error( 'save_failed', __( 'The subscription could not be saved.', 'revisions-digest' ) );
	}

	return $id;
}

/**
 * Update an existing email subscription.
 *
 * @param string $id   The subscription ID.
 * @param array  $data The data to update.
 * @return bool|WP_Error True on success, WP_Error on failure.
 * @phpstan-param array{email?: string, frequency?: string, scope?: array<string, mixed>, post_types?: array<string>, last_sent?: int} $data
 */
function update_email_subscription( string $id, array $data ) {
	$subscription = get_email_subscriptions()[ $id ] ?? null;

	if ( null === $subscription ) {
		return new WP_Error( 'not_found', __( 'Subscription not found.', 'revisions-digest' ) );
	}

	if ( isset( $data['email'] ) ) {
		$email = sanitize_email( $data['email'] );
		if ( ! is_email( $email ) ) {
			return new WP_Error( 'invalid_email', __( 'Invalid email address.', 'revisions-digest' ) );
		}

		// Only a change of address needs checking, so other fields can still be edited.
		if ( ( $subscription['email'] ?? '' ) !== $email ) {
			$allowed = check_subscription_recipient( $email, get_subscription_owner_id( $subscription ) );
			if ( is_wp_error( $allowed ) ) {
				return $allowed;
			}

			$subscription['email'] = $email;
		}
	}

	if ( isset( $data['frequency'] ) ) {
		$frequency = sanitize_text_field( $data['frequency'] );
		if ( in_array( $frequency, [ 'daily', 'weekly', 'monthly' ], true ) ) {
			$subscription['frequency'] = $frequency;
		}
	}

	if ( isset( $data['scope'] ) || isset( $data['post_types'] ) ) {
		$scope = $data['scope'] ?? get_subscription_scope( $subscription );
		if ( isset( $data['post_types'] ) && is_array( $scope ) ) {
			$scope['post_types'] = $data['post_types'];
		}

		$scope = sanitize_subscription_scope( $scope, get_subscription_owner_id( $subscription ), get_subscription_scope( $subscription ) );
		if ( is_wp_error( $scope ) ) {
			return $scope;
		}

		$subscription['scope'] = $scope;

		// Before 1.1.0 every subscription stored the default post types here, unused.
		unset( $subscription['post_types'] );
	}

	if ( isset( $data['last_sent'] ) ) {
		$subscription['last_sent'] = intval( $data['last_sent'] );
	}

	// Write into the stored list as it is, so other entries are left untouched.
	$subscriptions        = get_stored_subscriptions();
	$subscriptions[ $id ] = $subscription;
	update_option( 'revisions_digest_subscriptions', $subscriptions, false );

	return true;
}

/**
 * Delete an email subscription.
 *
 * @param string $id The subscription ID.
 * @return bool|WP_Error True on success, WP_Error on failure.
 */
function delete_email_subscription( string $id ) {
	$subscriptions = get_stored_subscriptions();

	if ( ! isset( $subscriptions[ $id ] ) ) {
		return new WP_Error( 'not_found', __( 'Subscription not found.', 'revisions-digest' ) );
	}

	unset( $subscriptions[ $id ] );
	update_option( 'revisions_digest_subscriptions', $subscriptions, false );

	// Leave no test email lock behind for a subscription that is gone.
	release_expiring_lock( 'revisions_digest_test_sub_' . md5( $id ) );

	return true;
}

/**
 * Check whether a subscription owned by a user may send to an email address.
 *
 * Every subscription must be owned by an existing user. Only users who manage
 * the site may own a subscription for an address other than their own, so
 * that the digest cannot be pointed at arbitrary recipients.
 *
 * @since 1.0.0
 *
 * @param string $email    The recipient email address.
 * @param int    $owner_id The ID of the user who owns the subscription.
 * @return true|WP_Error True if allowed, WP_Error otherwise.
 */
function check_subscription_recipient( string $email, int $owner_id ) {
	$owner = $owner_id > 0 ? get_userdata( $owner_id ) : false;

	if ( ! $owner instanceof WP_User ) {
		return new WP_Error( 'invalid_owner', __( 'A subscription must be owned by an existing user.', 'revisions-digest' ) );
	}

	if ( user_can( $owner, 'manage_options' ) ) {
		return true;
	}

	if ( 0 === strcasecmp( $email, $owner->user_email ) ) {
		return true;
	}

	if ( get_current_user_id() === $owner_id ) {
		return new WP_Error( 'email_not_allowed', __( 'You can only subscribe your own email address.', 'revisions-digest' ) );
	}

	return new WP_Error( 'email_not_allowed', __( 'This subscription can only be sent to the email address of the user who owns it.', 'revisions-digest' ) );
}

/**
 * Get the address a subscription's digests are sent to.
 *
 * A subscription whose owner does not manage the site always goes to the
 * owner's current account address, so it follows them when they change it
 * and cannot be left pointing somewhere else.
 *
 * @since 1.0.0
 *
 * @param mixed $subscription The subscription data.
 * @return string The recipient email address.
 */
function get_subscription_recipient( $subscription ): string {
	$stored = is_array( $subscription ) ? ( $subscription['email'] ?? '' ) : '';
	$stored = is_string( $stored ) ? $stored : '';
	$owner  = get_userdata( get_subscription_owner_id( $subscription ) );

	if ( $owner instanceof WP_User && ! user_can( $owner, 'manage_options' ) ) {
		return $owner->user_email;
	}

	return $stored;
}

/**
 * Get the maximum number of subscriptions a user may own.
 *
 * @since 1.0.0
 *
 * @param int $user_id The user ID.
 * @return int The maximum number of subscriptions.
 */
function get_max_subscriptions_per_user( int $user_id ): int {
	/**
	 * Filters the maximum number of email subscriptions a user may own.
	 *
	 * @since 1.0.0
	 *
	 * @param int $max     Maximum number of subscriptions. Default 5.
	 * @param int $user_id The user ID.
	 */
	$max = apply_filters( 'revisions_digest_max_subscriptions_per_user', 5, $user_id );

	return is_numeric( $max ) ? max( 0, (int) $max ) : 5;
}

/**
 * Get the IDs of the subscriptions owned by a user.
 *
 * @since 1.0.0
 *
 * @param int $user_id The user ID.
 * @return string[] Subscription IDs.
 */
function get_user_subscription_ids( int $user_id ): array {
	$ids = [];

	foreach ( get_email_subscriptions() as $id => $subscription ) {
		if ( get_subscription_owner_id( $subscription ) === $user_id ) {
			$ids[] = (string) $id;
		}
	}

	return $ids;
}

/**
 * Get the ID of the user who owns a subscription.
 *
 * @since 1.0.0
 *
 * @param mixed $subscription The subscription data.
 * @return int The owner's user ID, or 0 if the subscription has no owner.
 */
function get_subscription_owner_id( $subscription ): int {
	$user_id = is_array( $subscription ) ? ( $subscription['user_id'] ?? 0 ) : 0;

	return is_numeric( $user_id ) ? (int) $user_id : 0;
}

/**
 * Check whether the owner of a subscription may currently receive digests.
 *
 * The owner must exist and be able to view the digest on this site. A
 * subscription with no owner, or with an owner ID that is not a user, is
 * never sent.
 *
 * @since 1.0.0
 *
 * @param mixed $subscription The subscription data.
 * @return bool Whether digests may be sent for the subscription.
 */
function is_subscription_owner_valid( $subscription ): bool {
	$owner_id = get_subscription_owner_id( $subscription );
	$user     = $owner_id > 0 ? get_userdata( $owner_id ) : false;

	return $user instanceof WP_User && user_can_view_digest( $user );
}

/**
 * Get the label naming the owner of a subscription.
 *
 * @since 1.0.0
 *
 * @param mixed $subscription The subscription data.
 * @return string The owner label.
 */
function get_subscription_owner_label( $subscription ): string {
	$owner_id = get_subscription_owner_id( $subscription );
	if ( $owner_id <= 0 ) {
		return __( 'No owner', 'revisions-digest' );
	}

	$user = get_userdata( $owner_id );

	if ( ! $user instanceof WP_User ) {
		return __( 'Owner: unknown user', 'revisions-digest' );
	}

	/* translators: %s: user display name */
	return sprintf( __( 'Owner: %s', 'revisions-digest' ), $user->display_name );
}

/**
 * Delete every subscription owned by a user.
 *
 * Runs when a user is deleted or removed from the site, so that digests stop
 * when the account that requested them goes away.
 *
 * @since 1.0.0
 *
 * @param int $user_id The user ID.
 * @return void
 */
function delete_user_subscriptions( int $user_id ): void {
	$ids = get_user_subscription_ids( $user_id );

	foreach ( $ids as $id ) {
		delete_email_subscription( $id );
	}

	release_expiring_lock( 'revisions_digest_test_user_' . $user_id );
}
add_action( 'deleted_user', __NAMESPACE__ . '\delete_user_subscriptions' );

/**
 * Store a user's current address on the subscriptions that follow it.
 *
 * Runs when a profile is saved, so the stored address of a subscription whose
 * owner does not manage the site never falls behind the address its digests
 * go to. Without this, the old address would come back if the owner later
 * became an administrator.
 *
 * @since 1.0.0
 *
 * @param int $user_id The user ID.
 * @return void
 */
function sync_user_subscription_addresses( int $user_id ): void {
	$user = get_userdata( $user_id );
	if ( ! $user instanceof WP_User || user_can( $user, 'manage_options' ) ) {
		return;
	}

	$subscriptions = get_stored_subscriptions();
	$changed       = false;

	foreach ( get_user_subscription_ids( $user_id ) as $id ) {
		if ( is_array( $subscriptions[ $id ] ) && ( $subscriptions[ $id ]['email'] ?? '' ) !== $user->user_email ) {
			$subscriptions[ $id ]['email'] = $user->user_email;
			$changed                       = true;
		}
	}

	if ( $changed ) {
		update_option( 'revisions_digest_subscriptions', $subscriptions, false );
	}
}
add_action( 'profile_update', __NAMESPACE__ . '\sync_user_subscription_addresses' );
add_action( 'remove_user_from_blog', __NAMESPACE__ . '\delete_user_subscriptions' );

/**
 * Generate a signed unsubscribe token for a subscription.
 *
 * @param string $subscription_id The subscription ID.
 * @return string The HMAC token.
 */
function get_unsubscribe_token( string $subscription_id ): string {
	return hash_hmac( 'sha256', $subscription_id, wp_salt( 'nonce' ) );
}

/**
 * Generate an unsubscribe URL for a subscription.
 *
 * @param string $subscription_id The subscription ID.
 * @return string The unsubscribe URL.
 */
function get_unsubscribe_url( string $subscription_id ): string {
	return add_query_arg(
		[
			'revisions_digest_unsubscribe' => $subscription_id,
			'token'                        => get_unsubscribe_token( $subscription_id ),
		],
		home_url( '/' )
	);
}

/**
 * Build the confirmation form shown when an unsubscribe link is opened.
 *
 * @since 1.0.0
 *
 * @param string $subscription_id The subscription ID.
 * @return string The escaped form HTML.
 */
function get_unsubscribe_confirmation_form( string $subscription_id ): string {
	return sprintf(
		'<p>%1$s</p><form method="post" action="%2$s"><p><button type="submit" class="button button-large">%3$s</button></p></form>',
		esc_html__( 'Do you want to stop receiving the Revisions Digest at this address?', 'revisions-digest' ),
		esc_url( get_unsubscribe_url( $subscription_id ) ),
		esc_html__( 'Unsubscribe', 'revisions-digest' )
	);
}

/**
 * Handle unsubscribe requests via query parameter.
 *
 * Opening the link only shows a confirmation form. The subscription is removed
 * when that form is submitted, so mail scanners that prefetch links do not
 * unsubscribe people. One-click unsubscribe from mail clients (RFC 8058) also
 * arrives as a POST request to the same URL.
 *
 * @since 1.0.0
 *
 * @return void
 */
function handle_unsubscribe_request(): void {
	// phpcs:disable WordPress.Security.NonceVerification.Recommended -- Unsubscribe links use HMAC token verification, not nonces.
	$subscription_id = isset( $_GET['revisions_digest_unsubscribe'] ) && is_string( $_GET['revisions_digest_unsubscribe'] )
		? sanitize_text_field( wp_unslash( $_GET['revisions_digest_unsubscribe'] ) )
		: '';
	$token           = isset( $_GET['token'] ) && is_string( $_GET['token'] )
		? sanitize_text_field( wp_unslash( $_GET['token'] ) )
		: '';
	// phpcs:enable WordPress.Security.NonceVerification.Recommended

	if ( '' === $subscription_id || '' === $token ) {
		return;
	}

	if ( ! hash_equals( get_unsubscribe_token( $subscription_id ), $token ) ) {
		wp_die(
			esc_html__( 'Invalid unsubscribe link.', 'revisions-digest' ),
			esc_html__( 'Error', 'revisions-digest' ),
			[ 'response' => 403 ]
		);
	}

	$method = isset( $_SERVER['REQUEST_METHOD'] ) && is_string( $_SERVER['REQUEST_METHOD'] )
		? strtoupper( sanitize_text_field( wp_unslash( $_SERVER['REQUEST_METHOD'] ) ) )
		: 'GET';

	if ( 'POST' !== $method && null !== get_subscription( $subscription_id ) ) {
		nocache_headers();
		wp_die(
			// phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped in get_unsubscribe_confirmation_form().
			get_unsubscribe_confirmation_form( $subscription_id ),
			esc_html__( 'Unsubscribe', 'revisions-digest' ),
			[ 'response' => 200 ]
		);
	}

	$result = delete_email_subscription( $subscription_id );

	if ( is_wp_error( $result ) ) {
		wp_die(
			esc_html( $result->get_error_message() ),
			esc_html__( 'Error', 'revisions-digest' ),
			[ 'response' => 404 ]
		);
	}

	wp_die(
		esc_html__( 'You have been unsubscribed from the Revisions Digest.', 'revisions-digest' ),
		esc_html__( 'Unsubscribed', 'revisions-digest' ),
		[ 'response' => 200 ]
	);
}
add_action( 'template_redirect', __NAMESPACE__ . '\handle_unsubscribe_request' );

/**
 * Register custom cron schedules.
 *
 * @param array $schedules Existing cron schedules.
 * @return array Modified cron schedules.
 */
add_filter(
	'cron_schedules',
	function ( array $schedules ): array {
		$schedules['weekly'] = [
			'interval' => WEEK_IN_SECONDS,
			'display'  => __( 'Once Weekly', 'revisions-digest' ),
		];

		$schedules['monthly'] = [
			'interval' => MONTH_IN_SECONDS,
			'display'  => __( 'Once Monthly', 'revisions-digest' ),
		];

		return $schedules;
	}
);

/**
 * Schedule cron events on plugin activation.
 */
function activate_cron_events(): void {
	if ( ! wp_next_scheduled( 'revisions_digest_send_emails' ) ) {
		wp_schedule_event( time(), 'hourly', 'revisions_digest_send_emails' );
	}
}
register_activation_hook( __FILE__, __NAMESPACE__ . '\activate_cron_events' );

/**
 * Clear cron events on plugin deactivation.
 */
function deactivate_cron_events(): void {
	wp_clear_scheduled_hook( 'revisions_digest_send_emails' );
}
register_deactivation_hook( __FILE__, __NAMESPACE__ . '\deactivate_cron_events' );

/**
 * Process email subscriptions and send digests when due.
 */
add_action(
	'revisions_digest_send_emails',
	function (): void {
		$subscriptions = get_email_subscriptions();

		foreach ( $subscriptions as $id => $subscription ) {
			/*
			 * Skip, but keep, subscriptions with no valid owner or whose owner cannot
			 * view the digest right now, so a temporary role change does not lose them.
			 * They are deleted when the owner is deleted or removed from the site.
			 */
			if ( ! is_subscription_owner_valid( $subscription ) ) {
				continue;
			}

			if ( should_send_digest( $subscription ) ) {
				send_digest_email( $id );
			}
		}
	}
);

/**
 * Determine if a digest should be sent for a subscription.
 *
 * @param array $subscription The subscription data.
 * @return bool Whether the digest should be sent.
 * @phpstan-param RevisionsDigestSubscription $subscription
 */
function should_send_digest( array $subscription ): bool {
	$last_sent = $subscription['last_sent'] ?? 0;
	$frequency = $subscription['frequency'] ?? 'weekly';
	$now       = time();

	$intervals = [
		'daily'   => DAY_IN_SECONDS,
		'weekly'  => WEEK_IN_SECONDS,
		'monthly' => MONTH_IN_SECONDS,
	];

	$interval = $intervals[ $frequency ] ?? WEEK_IN_SECONDS;

	return ( $now - $last_sent ) >= $interval;
}

/**
 * Get the timeframe string for a frequency.
 *
 * @param string $frequency The frequency (daily, weekly, monthly).
 * @return string The timeframe string for strtotime.
 */
function get_timeframe_for_frequency( string $frequency ): string {
	$timeframes = [
		'daily'   => '-1 day',
		'weekly'  => '-1 week',
		'monthly' => '-1 month',
	];

	return $timeframes[ $frequency ] ?? '-1 week';
}

/**
 * Get the seconds in one configured-period interval.
 *
 * @param string $period A Digest::PERIOD_* constant.
 * @return int Interval length in seconds.
 */
function get_period_interval( string $period ): int {
	switch ( $period ) {
		case Digest::PERIOD_DAY:
			return DAY_IN_SECONDS;
		case Digest::PERIOD_MONTH:
			return MONTH_IN_SECONDS;
		case Digest::PERIOD_WEEK:
		default:
			return WEEK_IN_SECONDS;
	}
}

/**
 * Determine whether a webhook digest is due for the given period.
 *
 * @param int    $last_sent Timestamp of the last delivery (0 if never).
 * @param string $period    A Digest::PERIOD_* constant.
 * @return bool Whether a delivery is due.
 */
function webhook_due( int $last_sent, string $period ): bool {
	return ( time() - $last_sent ) >= get_period_interval( $period );
}

/**
 * Results of webhook URL checks made during the current request.
 *
 * The settings sanitize callback runs twice for a new option, and each check
 * can block on DNS. Held in memory only, so nothing outlives the request.
 *
 * @since 1.0.0
 *
 * @return \ArrayObject<string, string> Statuses keyed by URL.
 */
function webhook_status_memo(): \ArrayObject {
	static $memo = null;

	if ( ! $memo instanceof \ArrayObject ) {
		$memo = new \ArrayObject();
	}

	return $memo;
}

/**
 * Sanitize the webhook URLs setting.
 *
 * Accepts a newline/comma separated string (or array) and keeps only
 * http(s) URLs. URLs whose host is a loopback, private or link-local address
 * are dropped. A URL whose host cannot be resolved right now is kept, since
 * a DNS outage while saving must not delete a working webhook; delivery
 * checks the host again. For a URL that is already stored the host is not
 * looked up again.
 *
 * @param mixed $value The submitted value.
 * @return string[] Sanitized list of webhook URLs.
 */
function sanitize_webhook_urls_setting( $value ): array {
	$kept       = [];
	$rejected   = false;
	$unresolved = false;

	// Every save of Settings > Reading re-submits the whole list, and a host
	// lookup can block, so only new or changed URLs get one. A stored URL
	// still gets the checks that need no lookup, and delivery refuses an
	// unsafe URL either way.
	$stored = parse_webhook_urls( get_option( 'revisions_digest_webhook_urls', [] ) );
	$memo   = webhook_status_memo();

	foreach ( parse_webhook_urls( $value ) as $url ) {
		if ( in_array( $url, $stored, true ) ) {
			$status = get_webhook_url_status( $url, false );
		} else {
			if ( ! isset( $memo[ $url ] ) ) {
				$memo[ $url ] = get_webhook_url_status( $url );
			}

			$status = $memo[ $url ];
		}

		if ( 'unsafe' === $status ) {
			$rejected = true;
			continue;
		}

		if ( 'unresolved' === $status ) {
			$unresolved = true;
		}

		$kept[] = $url;
	}

	// The callback can run twice for a new option, so only report once.
	if ( function_exists( 'add_settings_error' ) && ! get_settings_errors( 'revisions_digest_webhook_urls' ) ) {
		if ( $rejected ) {
			add_settings_error(
				'revisions_digest_webhook_urls',
				'revisions_digest_webhook_urls_rejected',
				__( 'One or more webhook URLs were not saved because they point to a local or private address, or use a port that is not allowed.', 'revisions-digest' )
			);
		}

		if ( $unresolved ) {
			add_settings_error(
				'revisions_digest_webhook_urls',
				'revisions_digest_webhook_urls_unresolved',
				__( 'The host of one or more webhook URLs could not be resolved. They were saved, but check them for typos.', 'revisions-digest' ),
				'warning'
			);
		}
	}

	return $kept;
}

/**
 * Resolve a webhook host to an IPv4 address.
 *
 * @since 1.0.0
 *
 * @param string $host Host name or IPv4 literal.
 * @return string|false The address, or false when the lookup fails.
 */
function resolve_webhook_host( string $host ) {
	if ( false !== filter_var( $host, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4 ) ) {
		return $host;
	}

	/**
	 * Short-circuits the DNS lookup for a webhook host.
	 *
	 * @since 1.0.0
	 *
	 * @param string|false|null $ip   An IPv4 address, false for a failed lookup, or null to use DNS.
	 * @param string            $host The host being resolved.
	 */
	$pre = apply_filters( 'revisions_digest_pre_resolve_webhook_host', null, $host );
	if ( null !== $pre ) {
		return is_string( $pre ) ? $pre : false;
	}

	$ip = gethostbyname( $host );

	// gethostbyname() returns the host unchanged when the lookup fails.
	return $ip === $host ? false : $ip;
}

/**
 * Classify a webhook URL by where its host points.
 *
 * The checks that need no DNS run first (scheme, credentials, IPv6 literals,
 * port), so a host that fails to resolve is only reported as 'unresolved'
 * when the URL is otherwise acceptable. A host that resolves is then held
 * to the plugin's link-local check and to core's own URL validation. When
 * only core's lookup fails, the URL also counts as unresolved.
 *
 * @since 1.0.0
 *
 * @param string $url     An http(s) URL.
 * @param bool   $resolve Whether to look the host up. When false, a URL that passes
 *                        the checks that need no lookup is reported as 'safe'.
 * @return string 'safe', 'unsafe', or 'unresolved' when the host lookup failed.
 */
function get_webhook_url_status( string $url, bool $resolve = true ): string {
	$parts = wp_parse_url( $url );
	if ( ! is_array( $parts ) || empty( $parts['host'] ) || ! in_array( strtolower( to_string( $parts['scheme'] ?? '' ) ), [ 'http', 'https' ], true ) ) {
		return 'unsafe';
	}

	$raw_host = to_string( $parts['host'] );

	// Credentials in the URL, and IPv6 literals, are refused by the HTTP API.
	if ( isset( $parts['user'] ) || isset( $parts['pass'] ) || false !== strpbrk( $raw_host, ':#?[]' ) ) {
		return 'unsafe';
	}

	$host      = trim( $raw_host, '.' );
	$home      = wp_parse_url( home_url() );
	$same_host = is_array( $home ) && isset( $home['host'] ) && strtolower( to_string( $home['host'] ) ) === strtolower( $raw_host );

	if ( isset( $parts['port'] ) ) {
		/** This filter is documented in wp-includes/http.php */
		$allowed_ports = apply_filters( 'http_allowed_safe_ports', [ 80, 443, 8080 ], $host, $url ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Core filter, applied the way wp_http_validate_url() does.
		$port_allowed  = is_array( $allowed_ports ) && in_array( $parts['port'], $allowed_ports, true );

		if ( ! $port_allowed && ! ( $same_host && isset( $home['port'] ) && $home['port'] === $parts['port'] ) ) {
			return 'unsafe';
		}
	}

	// The HTTP API does not restrict requests to the site's own host.
	if ( $same_host ) {
		return 'safe';
	}

	// An IP literal costs no lookup, so it is always checked in full.
	if ( ! $resolve && false === filter_var( $host, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4 ) ) {
		return 'safe';
	}

	$ip = resolve_webhook_host( $host );
	if ( false === $ip ) {
		return 'unresolved';
	}

	/** This filter is documented in wp-includes/http.php */
	if ( webhook_ip_is_link_local( $ip ) && ! apply_filters( 'http_request_host_is_external', false, $host, $url ) ) { // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Core filter, applied the way wp_http_validate_url() does.
		return 'unsafe';
	}

	// Delivery puts the URL through the same core check, so a URL that
	// fails it here would be refused on every run.
	if ( false !== wp_http_validate_url( $url ) ) {
		return 'safe';
	}

	// Core does its own lookup. If the address resolved above is public, the
	// refusal comes from that lookup failing or disagreeing, so keep the URL.
	$is_public = false !== filter_var( $ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4 | FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE );

	return $is_public ? 'unresolved' : 'unsafe';
}

/**
 * Whether an IPv4 address is link-local (169.254.0.0/16).
 *
 * @since 1.0.0
 *
 * @param string $ip An IPv4 address.
 * @return bool Whether the address is link-local.
 */
function webhook_ip_is_link_local( string $ip ): bool {
	return 0 === strpos( $ip, '169.254.' );
}

/**
 * Whether a webhook URL points at a link-local address.
 *
 * Checked before each delivery because core's URL validation only refuses
 * the range in recent releases. On those older versions this is best
 * effort: the HTTP transport resolves the host again for the request, so a
 * host whose DNS answer changes between the two lookups is not caught.
 *
 * @since 1.0.0
 *
 * @param string $url An http(s) URL.
 * @return bool Whether the URL's host is, or resolves to, a link-local address.
 */
function webhook_url_is_link_local( string $url ): bool {
	$host = wp_parse_url( $url, PHP_URL_HOST );
	if ( ! is_string( $host ) || '' === $host ) {
		return false;
	}

	$host = trim( $host, '.' );
	$ip   = resolve_webhook_host( $host );
	if ( false === $ip || ! webhook_ip_is_link_local( $ip ) ) {
		return false;
	}

	/** This filter is documented in wp-includes/http.php */
	return ! apply_filters( 'http_request_host_is_external', false, $host, $url ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Core filter, applied the way wp_http_validate_url() does.
}

/**
 * Parse a webhook URL list without resolving the hosts.
 *
 * Used when reading the stored setting, where a DNS lookup per URL is not
 * wanted. Delivery goes through wp_safe_remote_post(), which refuses unsafe
 * hosts at request time.
 *
 * @since 1.0.0
 *
 * @param mixed $value A newline/comma separated string, or an array.
 * @return string[] List of http(s) URLs.
 */
function parse_webhook_urls( $value ): array {
	if ( is_string( $value ) ) {
		$value = preg_split( '/[\r\n,]+/', $value );
		if ( false === $value ) {
			return [];
		}
	}

	if ( ! is_array( $value ) ) {
		return [];
	}

	$urls = [];
	foreach ( $value as $candidate ) {
		$candidate = trim( to_string( $candidate ) );

		// Require an explicit http(s) scheme; esc_url_raw() would otherwise
		// coerce bare text into a bogus "http://..." URL.
		if ( ! preg_match( '#^https?://#i', $candidate ) ) {
			continue;
		}

		$url = esc_url_raw( $candidate, [ 'http', 'https' ] );
		if ( '' !== $url ) {
			$urls[] = $url;
		}
	}

	return array_values( array_unique( $urls ) );
}

/**
 * Build the webhook payload for a set of digest changes.
 *
 * The default shape is Slack-friendly (a top-level `text` summary) while
 * also exposing a structured `changes` array for generic consumers.
 *
 * @param array $changes Output of get_digest_changes().
 * @return array The payload, filterable via `revisions_digest_webhook_payload`.
 * @phpstan-param list<RevisionsDigestChange> $changes
 * @phpstan-return array<mixed>
 */
function build_webhook_payload( array $changes ): array {
	$entries = [];
	foreach ( $changes as $change ) {
		if ( ! is_array( $change ) || ! isset( $change['post_id'] ) ) {
			continue;
		}

		$latest = $change['latest'] ?? null;

		$entries[] = [
			'post_id' => (int) $change['post_id'],
			'title'   => $latest instanceof \WP_Post ? $latest->post_title : '',
			'link'    => get_change_link( (int) $change['post_id'] ),
			'authors' => count( Digest::get_author_names( (array) ( $change['authors'] ?? [] ) ) ),
		];
	}

	$count = count( $entries );

	$payload = [
		'text'    => sprintf(
			/* translators: 1: site name, 2: number of changes. */
			_n(
				'%1$s — %2$d content change in the latest digest.',
				'%1$s — %2$d content changes in the latest digest.',
				$count,
				'revisions-digest'
			),
			get_bloginfo( 'name' ),
			$count
		),
		'changes' => $entries,
	];

	/**
	 * Filters the revisions digest webhook payload.
	 *
	 * @param array $payload The payload to send.
	 * @param array $changes The raw digest changes.
	 */
	$filtered = apply_filters( 'revisions_digest_webhook_payload', $payload, $changes );

	if ( is_array( $filtered ) ) {
		return $filtered;
	}

	// A filter that breaks the payload gets the unfiltered one sent instead.
	// The payload is built once per webhook run, so this reports once per run.
	_doing_it_wrong(
		'revisions_digest_webhook_payload',
		esc_html__( 'The filter must return an array. The unfiltered payload was sent instead.', 'revisions-digest' ),
		'1.1.0'
	);

	return $payload;
}

/**
 * Deliver the digest to any configured webhook URLs when due.
 *
 * @return void
 */
function send_digest_webhooks(): void {
	$urls = parse_webhook_urls( get_option( 'revisions_digest_webhook_urls', [] ) );
	if ( empty( $urls ) ) {
		return;
	}

	$period = get_configured_period();
	if ( ! webhook_due( to_int( get_option( 'revisions_digest_webhook_last_sent', 0 ) ), $period ) ) {
		return;
	}

	// A digest that failed everywhere is retried, but not on every run.
	$retry = get_webhook_retry();
	if ( time() < $retry['next_attempt'] ) {
		return;
	}

	$payload = build_webhook_payload( get_digest_changes() );
	$body    = (string) wp_json_encode( $payload );

	$delivered = false;
	$failures  = [];

	foreach ( $urls as $url ) {
		$result = deliver_webhook( $url, $body );

		if ( true === $result ) {
			$delivered = true;
			continue;
		}

		$failures[ $url ] = [
			'time'    => time(),
			'message' => $result->get_error_message(),
		];

		if ( defined( 'WP_DEBUG' ) && WP_DEBUG ) {
			// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log
			error_log( 'Revisions Digest webhook failed: ' . $result->get_error_message() );
		}
	}

	save_webhook_failures( $failures );

	if ( $delivered ) {
		delete_option( 'revisions_digest_webhook_retry' );
		update_option( 'revisions_digest_webhook_last_sent', time() );
		return;
	}

	// Nothing got through, so the digest stays due. When the period rolls
	// over the record moves to the new digest, keeping the count so an
	// endpoint that stays down is still only tried once a day.
	$now = time();
	if ( $retry['since'] <= 0 || ( $now - $retry['since'] ) >= get_period_interval( $period ) ) {
		$retry['since'] = $now;
	}

	++$retry['failed_runs'];

	// The first runs are retried on the next hourly run, later ones once a
	// day (less a margin, so a cron run a few seconds early still counts).
	$retry['next_attempt'] = $retry['failed_runs'] < WEBHOOK_HOURLY_RETRIES
		? $now
		: $now + DAY_IN_SECONDS - 10 * MINUTE_IN_SECONDS;

	update_option( 'revisions_digest_webhook_retry', $retry, false );
}

/**
 * Failed runs that are retried hourly before retries drop to once a day.
 *
 * @since 1.0.0
 */
const WEBHOOK_HOURLY_RETRIES = 3;

/**
 * Get the retry state of the digest that is waiting to be delivered.
 *
 * Only set while every webhook URL has failed for the pending digest.
 *
 * @since 1.0.0
 *
 * @return array{failed_runs: int, next_attempt: int, since: int} Consecutive failed runs, the earliest
 *                                                                time of the next attempt, and when
 *                                                                the first of those runs failed.
 */
function get_webhook_retry(): array {
	$stored = get_option( 'revisions_digest_webhook_retry', [] );
	$retry  = [
		'failed_runs'  => 0,
		'next_attempt' => 0,
		'since'        => 0,
	];

	if ( is_array( $stored ) ) {
		foreach ( array_keys( $retry ) as $key ) {
			if ( isset( $stored[ $key ] ) && is_numeric( $stored[ $key ] ) ) {
				$retry[ $key ] = (int) $stored[ $key ];
			}
		}
	}

	return $retry;
}

/**
 * Store the last failed delivery per webhook URL.
 *
 * @since 1.0.0
 *
 * @param array<string, array{time: int, message: string}> $failures Failures keyed by webhook URL.
 */
function save_webhook_failures( array $failures ): void {
	if ( $failures ) {
		// Not autoloaded: the keys are webhook URLs, which can be bearer secrets.
		update_option( 'revisions_digest_webhook_failures', $failures, false );
	} else {
		delete_option( 'revisions_digest_webhook_failures' );
	}
}

/**
 * Drop stored failures for webhook URLs that are no longer configured, and
 * the retry wait, when the webhook URLs change.
 *
 * @since 1.0.0
 *
 * @param mixed $old_value The previous webhook URLs.
 * @param mixed $value     The new webhook URLs.
 */
function prune_webhook_failures( $old_value, $value ): void {
	// A corrected URL should be tried on the next run, not after the wait.
	delete_option( 'revisions_digest_webhook_retry' );

	$failures = get_webhook_failures();
	if ( ! $failures ) {
		return;
	}

	save_webhook_failures( array_intersect_key( $failures, array_flip( parse_webhook_urls( $value ) ) ) );
}
add_action( 'update_option_revisions_digest_webhook_urls', __NAMESPACE__ . '\prune_webhook_failures', 10, 2 );

/**
 * POST a digest payload to one webhook URL.
 *
 * A single request is made and redirects are not followed, so the payload
 * only ever goes to the URL that was configured. Anything but a 2xx response
 * is a failure.
 *
 * @since 1.0.0
 *
 * @param string $url  The webhook URL.
 * @param string $body The JSON payload.
 * @return true|WP_Error True when the endpoint accepted the payload.
 */
function deliver_webhook( string $url, string $body ) {
	if ( webhook_url_is_link_local( $url ) ) {
		return new WP_Error(
			'revisions_digest_webhook_refused',
			__( 'The URL points to a link-local address.', 'revisions-digest' )
		);
	}

	// The safe variant refuses loopback and private hosts and unusual ports.
	$response = wp_safe_remote_post(
		$url,
		[
			'timeout'     => 10,
			'redirection' => 0,
			'headers'     => [ 'Content-Type' => 'application/json' ],
			'body'        => $body,
		]
	);

	if ( is_wp_error( $response ) ) {
		return $response;
	}

	$code = (int) wp_remote_retrieve_response_code( $response );
	if ( $code >= 200 && $code < 300 ) {
		return true;
	}

	$location = wp_remote_retrieve_header( $response, 'location' );
	$location = is_string( $location ) && '' !== $location
		? esc_url_raw( \WP_Http::make_absolute_url( $location, $url ), [ 'http', 'https' ] )
		: '';

	if ( $code >= 300 && $code < 400 && '' !== $location ) {
		return new WP_Error(
			'revisions_digest_webhook_redirected',
			sprintf(
				/* translators: 1: HTTP status code, 2: URL the endpoint redirected to. */
				__( 'The endpoint responded with HTTP status %1$d and redirects to %2$s. Redirects are not followed, so update the webhook URL if that address is correct.', 'revisions-digest' ),
				$code,
				$location
			)
		);
	}

	return new WP_Error(
		'revisions_digest_webhook_http_error',
		/* translators: %d: HTTP status code. */
		sprintf( __( 'The endpoint responded with HTTP status %d.', 'revisions-digest' ), $code )
	);
}

/**
 * Get the last failed delivery for each webhook URL.
 *
 * @since 1.0.0
 *
 * @return array<string, array{time: int, message: string}> Failures keyed by webhook URL.
 */
function get_webhook_failures(): array {
	$stored = get_option( 'revisions_digest_webhook_failures', [] );
	if ( ! is_array( $stored ) ) {
		return [];
	}

	$failures = [];
	foreach ( $stored as $url => $failure ) {
		if ( ! is_string( $url ) || ! is_array( $failure ) ) {
			continue;
		}

		$time    = $failure['time'] ?? 0;
		$message = $failure['message'] ?? '';

		$failures[ $url ] = [
			'time'    => is_numeric( $time ) ? (int) $time : 0,
			'message' => is_string( $message ) ? $message : '',
		];
	}

	return $failures;
}

/**
 * Send digest webhooks on the existing hourly cron run.
 */
add_action( 'revisions_digest_send_emails', __NAMESPACE__ . '\send_digest_webhooks' );

/**
 * Round a timeframe timestamp down to the start of its hour.
 *
 * The timestamp is part of the digest cache key. Without rounding, a relative
 * timeframe such as "-1 week" resolves to a new value every second, so every
 * call would write a transient that is never read again. Rounding widens the
 * digest by up to an hour, so it is only used for test emails.
 *
 * @since 1.0.0
 *
 * @param int $timestamp The Unix timestamp.
 * @return int The timestamp rounded down to the hour.
 */
function normalize_timeframe_timestamp( int $timestamp ): int {
	return $timestamp - ( $timestamp % HOUR_IN_SECONDS );
}

/**
 * Get digest changes for a specific timeframe.
 *
 * @param string $timeframe The timeframe string for strtotime.
 * @return array Array of changes.
 * @phpstan-return list<RevisionsDigestChange>
 */
function get_digest_changes_for_timeframe( string $timeframe ): array {
	$timestamp = strtotime( $timeframe );
	if ( false === $timestamp ) {
		return [];
	}

	return get_digest_changes_since( $timestamp );
}

/**
 * Get digest changes made since a timestamp.
 *
 * @since 1.0.0
 * @since 1.1.0 Added the `$omitted` parameter.
 * @since 1.1.0 Added the `$scope` parameter.
 *
 * @param int          $timestamp The Unix timestamp the digest starts at.
 * @param bool         $use_cache Optional. Whether to read and write the digest cache. Default true.
 * @param int          $omitted   Optional. Set to the number of changes left out of the digest,
 *                                from Digest::get_omitted_count(). Passed by reference.
 * @param array<mixed> $scope     Optional. Narrows the digest, see Digest::normalize_scope().
 * @return array[] Array of changes.
 * @phpstan-return list<RevisionsDigestChange>
 */
function get_digest_changes_since( int $timestamp, bool $use_cache = true, int &$omitted = 0, array $scope = [] ): array {
	$digest = new Digest( Digest::PERIOD_WEEK, Digest::GROUP_BY_POST, $timestamp, $scope );

	if ( ! $use_cache ) {
		add_filter( 'revisions_digest_cache_ttl', '__return_zero', PHP_INT_MAX );
	}

	$changes = $digest->get_changes();
	$omitted = $digest->get_omitted_count();

	if ( ! $use_cache ) {
		remove_filter( 'revisions_digest_cache_ttl', '__return_zero', PHP_INT_MAX );
	}

	return Digest::to_list( $changes );
}

/**
 * Get the changes to email for a subscription.
 *
 * The digest is narrowed to the subscription's scope and to the posts the
 * subscription's owner can edit, so an email never shows more than its owner
 * sees in the dashboard widget.
 *
 * @since 1.0.0
 * @since 1.1.0 Added the `$omitted` parameter.
 * @since 1.1.0 Applies the subscription's scope.
 *
 * @param array<mixed> $subscription The subscription data.
 * @param int          $timestamp    The Unix timestamp the digest starts at.
 * @param bool         $use_cache    Optional. Whether to read and write the digest cache. Default true.
 * @param int          $omitted      Optional. Set to the number of changes left out of the digest.
 *                                   The count is site-wide, not narrowed to the owner. Passed by reference.
 * @return array[] Array of changes.
 * @phpstan-return list<RevisionsDigestChange>
 */
function get_subscription_changes( array $subscription, int $timestamp, bool $use_cache = true, int &$omitted = 0 ): array {
	$changes = get_digest_changes_since( $timestamp, $use_cache, $omitted, get_subscription_digest_scope( $subscription ) );

	return Digest::to_list( Digest::filter_for_user( $changes, get_subscription_owner_id( $subscription ) ) );
}

/**
 * Get the timestamp a scheduled digest for a subscription starts at.
 *
 * A digest picks up where the previous one was computed, so no edit is missed,
 * however late the cron event runs. An edit made in the moment a digest is
 * being computed can appear in that digest and the next. The first digest
 * covers one full interval, and no digest reaches further back than three
 * intervals, so a subscription resuming after a long pause stays a sensible
 * size.
 *
 * @since 1.0.0
 *
 * @param array<mixed> $subscription The subscription data.
 * @return int The Unix timestamp.
 */
function get_subscription_window_start( array $subscription ): int {
	$frequency = $subscription['frequency'] ?? 'weekly';
	$frequency = is_string( $frequency ) ? $frequency : 'weekly';
	$last_sent = $subscription['last_sent'] ?? 0;

	if ( is_numeric( $last_sent ) && (int) $last_sent > 0 ) {
		$intervals = [
			'daily'   => DAY_IN_SECONDS,
			'weekly'  => WEEK_IN_SECONDS,
			'monthly' => MONTH_IN_SECONDS,
		];

		return max( (int) $last_sent, time() - 3 * ( $intervals[ $frequency ] ?? WEEK_IN_SECONDS ) );
	}

	$start = strtotime( get_timeframe_for_frequency( $frequency ) );

	return false === $start ? time() - WEEK_IN_SECONDS : $start;
}

/**
 * Get the timestamp a test email for a frequency starts at.
 *
 * A test email is a preview, so its start is rounded down to the hour and
 * repeated tests share one cached digest.
 *
 * @since 1.0.0
 *
 * @param string $frequency The frequency (daily, weekly, monthly).
 * @return int The Unix timestamp.
 */
function get_test_email_window_start( string $frequency ): int {
	$start = strtotime( get_timeframe_for_frequency( $frequency ) );

	return normalize_timeframe_timestamp( false === $start ? time() - WEEK_IN_SECONDS : $start );
}

/**
 * Generate email subject line.
 *
 * @param int $changes_count The number of changes.
 * @return string The email subject.
 */
function get_email_subject( int $changes_count ): string {
	$site_name = get_bloginfo( 'name' );

	if ( 0 === $changes_count ) {
		return sprintf(
			/* translators: %s: site name */
			__( '[%s] Revisions Digest - No Recent Changes', 'revisions-digest' ),
			$site_name
		);
	}

	return sprintf(
		/* translators: 1: site name, 2: number of changes */
		_n(
			'[%1$s] Revisions Digest - %2$d Page Changed',
			'[%1$s] Revisions Digest - %2$d Pages Changed',
			$changes_count,
			'revisions-digest'
		),
		$site_name,
		$changes_count
	);
}

/**
 * Generate HTML email content.
 *
 * @since 1.1.0 Added the `$omitted` parameter.
 *
 * @param array  $changes         The array of changes.
 * @param string $unsubscribe_url Optional unsubscribe URL.
 * @param int    $omitted         Optional. Number of changes left out of the digest. Default 0.
 * @return string The HTML email content.
 * @phpstan-param list<RevisionsDigestChange> $changes
 */
function get_email_content( array $changes, string $unsubscribe_url = '', int $omitted = 0 ): string {
	$site_name = get_bloginfo( 'name' );
	$site_url  = home_url();

	ob_start();
	?>
<!DOCTYPE html>
<html>
<head>
	<meta charset="UTF-8">
	<meta name="viewport" content="width=device-width, initial-scale=1.0">
	<style>
		body {
			font-family: -apple-system, BlinkMacSystemFont, 'Segoe UI', Roboto, Oxygen-Sans, Ubuntu, Cantarell, 'Helvetica Neue', sans-serif;
			line-height: 1.6;
			color: #333;
			max-width: 800px;
			margin: 0 auto;
			padding: 20px;
		}
		h1 {
			color: #0073aa;
			border-bottom: 2px solid #0073aa;
			padding-bottom: 10px;
		}
		h2 {
			color: #23282d;
			margin-top: 30px;
		}
		h2 a {
			color: #0073aa;
			text-decoration: none;
		}
		h2 a:hover {
			text-decoration: underline;
		}
		.change-block {
			background: #f9f9f9;
			border: 1px solid #e5e5e5;
			border-radius: 4px;
			padding: 15px;
			margin-bottom: 20px;
		}
		.authors {
			color: #666;
			font-size: 14px;
			margin-bottom: 15px;
		}
		table.diff {
			width: 100%;
			border-collapse: collapse;
			font-size: 13px;
			margin-top: 10px;
		}
		table.diff td {
			padding: 5px 10px;
			border: 1px solid #ddd;
			vertical-align: top;
		}
		table.diff .diff-deletedline {
			background-color: #ffecec;
		}
		table.diff .diff-addedline {
			background-color: #eaffea;
		}
		table.diff del {
			background-color: #faa;
			text-decoration: line-through;
		}
		table.diff ins {
			background-color: #afa;
			text-decoration: underline;
		}
		table.diff .revisions-digest-block-heading {
			background-color: #f0f0f1;
			font-weight: 600;
			text-align: left;
			padding: 5px 10px;
			border: 1px solid #ddd;
		}
		table.diff .revisions-digest-block-note {
			color: #50575e;
			font-style: italic;
		}
		.footer {
			margin-top: 40px;
			padding-top: 20px;
			border-top: 1px solid #ddd;
			font-size: 12px;
			color: #666;
		}
		.preamble {
			background: #fff8e5;
			border-left: 4px solid #ffb900;
			padding: 15px;
			margin-bottom: 20px;
		}
	</style>
</head>
<body>
	<?php /* translators: %s: Site name */ ?>
	<h1><?php echo esc_html( sprintf( __( 'Revisions Digest for %s', 'revisions-digest' ), $site_name ) ); ?></h1>

	<div class="preamble">
		<p><?php esc_html_e( 'This is your periodic digest of content changes.', 'revisions-digest' ); ?></p>
	</div>

	<?php if ( empty( $changes ) ) : ?>
		<p><?php esc_html_e( 'There have been no content changes during this period.', 'revisions-digest' ); ?></p>
	<?php else : ?>
		<?php foreach ( $changes as $change ) : ?>
			<div class="change-block">
				<h2>
					<?php $post_url = get_change_post_url( $change['post_id'] ); ?>
					<?php if ( '' !== $post_url ) : ?>
					<a href="<?php echo esc_url( $post_url ); ?>">
						<?php echo esc_html( get_the_title( $change['post_id'] ) ); ?>
					</a>
					<?php else : ?>
						<?php echo esc_html( get_the_title( $change['post_id'] ) ); ?>
					<?php endif; ?>
				</h2>

				<?php
				$authors = array_filter(
					array_map(
						function ( int $user_id ) {
							$user = get_userdata( $user_id );
							return $user ? $user->display_name : false;
						},
						$change['authors']
					)
				);
				?>

				<?php if ( ! empty( $authors ) ) : ?>
				<p class="authors">
					<?php
					echo esc_html( get_change_byline( $change, $authors ) );
					?>
				</p>
				<?php endif; ?>

				<?php AI_Summaries::render_summary( $change, 'background: #f0f6fc; border-left: 4px solid #72aee6; padding: 8px 12px;' ); ?>

				<?php $change_type = $change['type'] ?? 'modified'; ?>
				<?php if ( 'added' === $change_type ) : ?>
					<p class="status"><?php esc_html_e( 'New content published in this period.', 'revisions-digest' ); ?></p>
				<?php elseif ( 'removed' === $change_type ) : ?>
					<p class="status"><?php esc_html_e( 'Content removed in this period.', 'revisions-digest' ); ?></p>
				<?php endif; ?>

				<?php if ( ! empty( $change['title_rendered'] ) ) : ?>
					<h3><?php esc_html_e( 'Title', 'revisions-digest' ); ?></h3>
					<table class="diff">
						<?php echo $change['title_rendered']; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?>
					</table>
				<?php endif; ?>

				<?php if ( ! empty( $change['excerpt_rendered'] ) ) : ?>
					<h3><?php esc_html_e( 'Excerpt', 'revisions-digest' ); ?></h3>
					<table class="diff">
						<?php echo $change['excerpt_rendered']; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?>
					</table>
				<?php endif; ?>

				<?php if ( ! empty( $change['rendered'] ) ) : ?>
					<h3><?php esc_html_e( 'Content', 'revisions-digest' ); ?></h3>
					<table class="diff">
						<?php echo $change['rendered']; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?>
					</table>
				<?php endif; ?>

				<?php echo Meta_Changes::render_html( (array) ( $change['meta_changes'] ?? [] ), 'h3' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped in render_html(). ?>
			</div>
		<?php endforeach; ?>
	<?php endif; ?>

	<?php if ( $omitted > 0 ) : ?>
		<p><?php echo esc_html( get_omitted_changes_notice( $omitted ) ); ?></p>
	<?php endif; ?>

	<div class="footer">
		<p>
			<?php
			printf(
				/* translators: %s: site URL */
				esc_html__( 'This email was sent from %s', 'revisions-digest' ),
				esc_html( $site_url )
			);
			?>
		</p>
		<p><?php esc_html_e( 'To manage your subscription, visit the WordPress dashboard.', 'revisions-digest' ); ?></p>
		<?php if ( $unsubscribe_url ) : ?>
			<p><a href="<?php echo esc_url( $unsubscribe_url ); ?>"><?php esc_html_e( 'Unsubscribe', 'revisions-digest' ); ?></a></p>
		<?php endif; ?>
	</div>
</body>
</html>
	<?php
	return (string) ob_get_clean();
}

/**
 * Send a digest email for a subscription.
 *
 * @param string $subscription_id The subscription ID.
 * @return bool Whether the email was sent successfully.
 */
function send_digest_email( string $subscription_id ): bool {
	$subscription = get_subscription( $subscription_id );
	if ( ! $subscription || ! is_subscription_owner_valid( $subscription ) ) {
		return false;
	}

	/*
	 * Taken just before the digest is computed and recorded as the send time, so
	 * an edit made while it is built or sent is picked up by the next digest. The
	 * window never recurs, so the digest is not cached.
	 */
	$now         = time();
	$omitted     = 0;
	$changes     = get_subscription_changes( $subscription, get_subscription_window_start( $subscription ), false, $omitted );
	$subject     = get_email_subject( count( $changes ) );
	$unsubscribe = get_unsubscribe_url( $subscription_id );
	$content     = get_email_content( $changes, $unsubscribe, $omitted );

	$headers = [
		'Content-Type: text/html; charset=UTF-8',
		'List-Unsubscribe: <' . $unsubscribe . '>',
		'List-Unsubscribe-Post: List-Unsubscribe=One-Click',
	];

	$sent = wp_mail( get_subscription_recipient( $subscription ), $subject, $content, $headers );

	if ( $sent ) {
		update_email_subscription( $subscription_id, [ 'last_sent' => $now ] );
	}

	return $sent;
}

/**
 * AJAX handler for adding a subscription.
 */
add_action(
	'wp_ajax_revisions_digest_add_subscription',
	function (): void {
		check_ajax_referer( 'revisions_digest_subscription', 'nonce' );

		if ( ! current_user_can_view_digest() ) {
			wp_send_json_error( [ 'message' => __( 'Permission denied.', 'revisions-digest' ) ] );
		}

		$email     = isset( $_POST['email'] ) && is_string( $_POST['email'] ) ? sanitize_email( wp_unslash( $_POST['email'] ) ) : '';
		$frequency = isset( $_POST['frequency'] ) && is_string( $_POST['frequency'] ) ? sanitize_text_field( wp_unslash( $_POST['frequency'] ) ) : 'weekly';

		// phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Validated by sanitize_subscription_scope().
		$scope = get_submitted_subscription_scope( wp_unslash( $_POST ) );

		$result = add_email_subscription(
			[
				'email'     => $email,
				'frequency' => $frequency,
				'scope'     => $scope ?? [],
			]
		);

		if ( is_wp_error( $result ) ) {
			wp_send_json_error( [ 'message' => $result->get_error_message() ] );
		}

		// Return what was stored, not what was submitted.
		$stored = get_subscription( $result );
		if ( null === $stored ) {
			wp_send_json_error( [ 'message' => __( 'The subscription could not be saved.', 'revisions-digest' ) ] );
		}

		wp_send_json_success(
			array_merge(
				[
					'message' => __( 'Subscription added successfully.', 'revisions-digest' ),
					'id'      => $result,
				],
				get_subscription_response_fields( $stored )
			)
		);
	}
);

/**
 * Verify subscription ownership for AJAX requests.
 *
 * @param string $subscription_id The subscription ID to verify.
 * @return array|null The subscription data if verified, null otherwise (with error sent via AJAX).
 * @phpstan-return RevisionsDigestSubscription|null
 */
function verify_subscription_ownership( string $subscription_id ): ?array {
	$subscription = get_subscription( $subscription_id );
	if ( ! $subscription ) {
		wp_send_json_error( [ 'message' => __( 'Subscription not found.', 'revisions-digest' ) ] );
	}
	if ( (int) ( $subscription['user_id'] ?? 0 ) !== get_current_user_id() && ! current_user_can( 'manage_options' ) ) {
		wp_send_json_error( [ 'message' => __( 'Permission denied.', 'revisions-digest' ) ] );
	}
	return $subscription;
}

/**
 * AJAX handler for updating a subscription.
 */
add_action(
	'wp_ajax_revisions_digest_update_subscription',
	function (): void {
		check_ajax_referer( 'revisions_digest_subscription', 'nonce' );

		if ( ! current_user_can_view_digest() ) {
			wp_send_json_error( [ 'message' => __( 'Permission denied.', 'revisions-digest' ) ] );
		}

		$id        = isset( $_POST['id'] ) ? sanitize_text_field( wp_unslash( $_POST['id'] ) ) : '';
		$email     = isset( $_POST['email'] ) ? sanitize_email( wp_unslash( $_POST['email'] ) ) : '';
		$frequency = isset( $_POST['frequency'] ) ? sanitize_text_field( wp_unslash( $_POST['frequency'] ) ) : '';

		// Verify subscription ownership.
		verify_subscription_ownership( $id );

		$data = [];
		if ( $email ) {
			$data['email'] = $email;
		}
		if ( $frequency ) {
			$data['frequency'] = $frequency;
		}

		// phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Validated by sanitize_subscription_scope().
		$scope = get_submitted_subscription_scope( wp_unslash( $_POST ) );
		if ( null !== $scope ) {
			$data['scope'] = keep_hidden_scope_values( $scope, get_subscription_scope( get_subscription( $id ) ), get_current_user_id() );
		}

		$result = update_email_subscription( $id, $data );

		if ( is_wp_error( $result ) ) {
			wp_send_json_error( [ 'message' => $result->get_error_message() ] );
		}

		// Return what was stored, not what was submitted.
		$stored = get_subscription( $id ) ?? [];

		wp_send_json_success(
			array_merge(
				[
					'message' => __( 'Subscription updated successfully.', 'revisions-digest' ),
					'id'      => $id,
				],
				get_subscription_response_fields( $stored )
			)
		);
	}
);

/**
 * AJAX handler for deleting a subscription.
 */
add_action(
	'wp_ajax_revisions_digest_delete_subscription',
	function (): void {
		check_ajax_referer( 'revisions_digest_subscription', 'nonce' );

		$id = isset( $_POST['id'] ) ? sanitize_text_field( wp_unslash( $_POST['id'] ) ) : '';

		// Owners can always remove their own subscription, even once they can no longer view the digest.
		$is_owner = get_subscription_owner_id( get_subscription( $id ) ) === get_current_user_id();

		if ( ! $is_owner && ! current_user_can_view_digest() ) {
			wp_send_json_error( [ 'message' => __( 'Permission denied.', 'revisions-digest' ) ] );
		}

		// Verify subscription ownership.
		verify_subscription_ownership( $id );

		$result = delete_email_subscription( $id );

		if ( is_wp_error( $result ) ) {
			wp_send_json_error( [ 'message' => $result->get_error_message() ] );
		}

		wp_send_json_success(
			[
				'message' => __( 'Subscription deleted successfully.', 'revisions-digest' ),
				'id'      => $id,
			]
		);
	}
);

/**
 * Get how long to wait, in seconds, between test emails.
 *
 * @since 1.0.0
 *
 * @param string $subscription_id The subscription ID.
 * @param int    $user_id         The ID of the user sending the test.
 * @return int Seconds between test emails. Zero or less means no limit.
 */
function get_test_email_throttle( string $subscription_id, int $user_id ): int {
	/**
	 * Filters how long to wait, in seconds, between test emails.
	 *
	 * The wait applies to each user and to each subscription. Return zero or
	 * a negative value to disable the limit.
	 *
	 * @since 1.0.0
	 *
	 * @param int    $seconds         Seconds between test emails. Default 60.
	 * @param string $subscription_id The subscription ID.
	 * @param int    $user_id         The ID of the user sending the test.
	 */
	$seconds = apply_filters( 'revisions_digest_test_email_throttle', MINUTE_IN_SECONDS, $subscription_id, $user_id );

	return is_numeric( $seconds ) ? (int) $seconds : MINUTE_IN_SECONDS;
}

/**
 * Get the lock names that limit test emails for a user and a subscription.
 *
 * @since 1.0.0
 *
 * @param string $subscription_id The subscription ID.
 * @param int    $user_id         The ID of the user sending the test.
 * @return string[] The lock names.
 */
function get_test_email_lock_keys( string $subscription_id, int $user_id ): array {
	return [
		'revisions_digest_test_user_' . $user_id,
		'revisions_digest_test_sub_' . md5( $subscription_id ),
	];
}

/**
 * Take a lock that expires, failing if another request already holds it.
 *
 * Taking the lock is a single atomic write, so parallel requests cannot all
 * pass a check that runs before any of them has written. Uses the object cache
 * when it is persistent and a row in the options table otherwise.
 *
 * @since 1.0.0
 *
 * @param string $key     The lock name.
 * @param int    $seconds How long the lock is held.
 * @return int Zero if the lock was taken, otherwise the seconds until it frees up.
 */
function acquire_expiring_lock( string $key, int $seconds ): int {
	/**
	 * WordPress database abstraction object.
	 *
	 * @var \wpdb $wpdb
	 */
	global $wpdb;

	$now     = time();
	$expires = $now + $seconds;

	if ( wp_using_ext_object_cache() ) {
		if ( wp_cache_add( $key, $expires, 'revisions_digest', $seconds ) ) {
			return 0;
		}

		$held = wp_cache_get( $key, 'revisions_digest' );

		return is_numeric( $held ) ? max( 1, (int) $held - $now ) : $seconds;
	}

	// phpcs:disable WordPress.DB.DirectDatabaseQuery -- add_option() and transients cannot take a lock atomically.
	$inserted = $wpdb->query(
		(string) $wpdb->prepare(
			"INSERT IGNORE INTO {$wpdb->options} ( option_name, option_value, autoload ) VALUES ( %s, %s, 'no' )",
			$key,
			(string) $expires
		)
	);

	if ( $inserted ) {
		return 0;
	}

	$held = $wpdb->get_var( $wpdb->prepare( "SELECT option_value FROM {$wpdb->options} WHERE option_name = %s", $key ) );

	if ( ! is_string( $held ) ) {
		// The lock was released in the meantime. Report it as held so the caller retries later.
		return $seconds;
	}

	if ( is_numeric( $held ) && (int) $held > $now ) {
		return (int) $held - $now;
	}

	// The lock has expired. Take it over only if no other request got there first.
	$taken = $wpdb->query(
		(string) $wpdb->prepare(
			"UPDATE {$wpdb->options} SET option_value = %s WHERE option_name = %s AND option_value = %s",
			(string) $expires,
			$key,
			$held
		)
	);
	// phpcs:enable WordPress.DB.DirectDatabaseQuery

	return $taken ? 0 : $seconds;
}

/**
 * Release a lock taken with acquire_expiring_lock().
 *
 * @since 1.0.0
 *
 * @param string $key The lock name.
 * @return void
 */
function release_expiring_lock( string $key ): void {
	if ( wp_using_ext_object_cache() ) {
		wp_cache_delete( $key, 'revisions_digest' );
		return;
	}

	delete_option( $key );
}

/**
 * Delete the test email locks that have expired.
 *
 * A lock row is only replaced when the same user or subscription is tested
 * again, so without this the rows of one-off tests would stay in the options
 * table. Runs with the hourly digest event.
 *
 * @since 1.0.0
 *
 * @return void
 */
function delete_expired_test_email_locks(): void {
	/**
	 * WordPress database abstraction object.
	 *
	 * @var \wpdb $wpdb
	 */
	global $wpdb;

	// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- The option API cannot delete by prefix and stored expiry.
	$wpdb->query(
		(string) $wpdb->prepare(
			"DELETE FROM {$wpdb->options} WHERE ( option_name LIKE %s OR option_name LIKE %s ) AND CAST( option_value AS UNSIGNED ) < %d",
			$wpdb->esc_like( 'revisions_digest_test_user_' ) . '%',
			$wpdb->esc_like( 'revisions_digest_test_sub_' ) . '%',
			time()
		)
	);
}
add_action( 'revisions_digest_send_emails', __NAMESPACE__ . '\delete_expired_test_email_locks' );

/**
 * Claim the right to send a test email, unless one was sent too recently.
 *
 * Test emails are limited per user and per subscription so the "Send Test"
 * action cannot be used to flood a mailbox or the mail server.
 *
 * @since 1.0.0
 *
 * @param string $subscription_id The subscription ID.
 * @param int    $user_id         The ID of the user sending the test.
 * @return int Zero if the test may be sent, otherwise the seconds left to wait.
 */
function claim_test_email_slot( string $subscription_id, int $user_id ): int {
	$seconds = get_test_email_throttle( $subscription_id, $user_id );

	if ( $seconds <= 0 ) {
		return 0;
	}

	list( $user_key, $subscription_key ) = get_test_email_lock_keys( $subscription_id, $user_id );

	$wait = acquire_expiring_lock( $user_key, $seconds );
	if ( $wait > 0 ) {
		return $wait;
	}

	$wait = acquire_expiring_lock( $subscription_key, $seconds );
	if ( $wait > 0 ) {
		// Nothing was sent, so the user may still test another subscription.
		release_expiring_lock( $user_key );
		return $wait;
	}

	return 0;
}

/**
 * Give back a test email slot taken with claim_test_email_slot().
 *
 * @since 1.0.0
 *
 * @param string $subscription_id The subscription ID.
 * @param int    $user_id         The ID of the user sending the test.
 * @param int    $claimed_at      The Unix timestamp the slot was claimed at.
 * @return void
 */
function release_test_email_slot( string $subscription_id, int $user_id, int $claimed_at ): void {
	/*
	 * Once the wait is over the locks have expired and another request may hold
	 * them, so they are no longer this request's to release.
	 */
	if ( time() >= $claimed_at + get_test_email_throttle( $subscription_id, $user_id ) ) {
		return;
	}

	foreach ( get_test_email_lock_keys( $subscription_id, $user_id ) as $key ) {
		release_expiring_lock( $key );
	}
}

/**
 * AJAX handler for sending a test email.
 */
add_action(
	'wp_ajax_revisions_digest_send_test_email',
	function (): void {
		check_ajax_referer( 'revisions_digest_subscription', 'nonce' );

		if ( ! current_user_can_view_digest() ) {
			wp_send_json_error( [ 'message' => __( 'Permission denied.', 'revisions-digest' ) ] );
		}

		$id = isset( $_POST['id'] ) ? sanitize_text_field( wp_unslash( $_POST['id'] ) ) : '';

		// Verify subscription ownership.
		verify_subscription_ownership( $id );

		$subscription = get_subscription( $id );
		if ( ! $subscription ) {
			wp_send_json_error( [ 'message' => __( 'Subscription not found.', 'revisions-digest' ) ] );
		}

		// A paused subscription sends nothing, test emails included.
		if ( ! is_subscription_owner_valid( $subscription ) ) {
			wp_send_json_error( [ 'message' => __( 'This subscription is paused because its owner cannot receive the digest.', 'revisions-digest' ) ] );
		}

		$claimed_at = time();
		$wait       = claim_test_email_slot( $id, get_current_user_id() );
		if ( $wait > 0 ) {
			wp_send_json_error(
				[
					'message' => sprintf(
						/* translators: %d: number of seconds */
						_n(
							'A test email was sent recently. Please wait %d second before sending another.',
							'A test email was sent recently. Please wait %d seconds before sending another.',
							$wait,
							'revisions-digest'
						),
						$wait
					),
				],
				429
			);
		}

		// Send the email without updating last_sent so scheduled digests are not affected.
		$omitted   = 0;
		$changes   = get_subscription_changes( $subscription, get_test_email_window_start( $subscription['frequency'] ), true, $omitted );
		$subject   = get_email_subject( count( $changes ) );
		$unsub_url = get_unsubscribe_url( $id );
		$content   = get_email_content( $changes, $unsub_url, $omitted );
		$headers   = [ 'Content-Type: text/html; charset=UTF-8' ];

		$sent = wp_mail( get_subscription_recipient( $subscription ), $subject, $content, $headers );

		if ( $sent ) {
			wp_send_json_success( [ 'message' => __( 'Test email sent successfully.', 'revisions-digest' ) ] );
		}

		// Nothing was sent, so do not make the user wait before trying again.
		release_test_email_slot( $id, get_current_user_id(), $claimed_at );

		wp_send_json_error( [ 'message' => __( 'Failed to send test email.', 'revisions-digest' ) ] );
	}
);

/**
 * Register RSS feed settings in Settings → Reading.
 */
add_action( 'admin_init', __NAMESPACE__ . '\register_settings' );

/**
 * Register the RSS feed setting.
 */
function register_settings(): void {
	register_setting(
		'reading',
		'revisions_digest_rss_enabled',
		[
			'type'              => 'boolean',
			'sanitize_callback' => 'rest_sanitize_boolean',
			'default'           => false,
		]
	);
	register_setting(
		'reading',
		'revisions_digest_post_types',
		[
			'type'              => 'array',
			'sanitize_callback' => __NAMESPACE__ . '\sanitize_post_types_setting',
			'default'           => [ 'page' ],
		]
	);
	register_setting(
		'reading',
		'revisions_digest_period',
		[
			'type'              => 'string',
			'sanitize_callback' => __NAMESPACE__ . '\sanitize_period_setting',
			'default'           => Digest::PERIOD_WEEK,
		]
	);

	register_setting(
		'reading',
		'revisions_digest_watch',
		[
			'type'              => 'object',
			'sanitize_callback' => __NAMESPACE__ . '\sanitize_watch_setting',
			'default'           => [
				'post_ids' => [],
				'term_ids' => [],
			],
		]
	);

	register_setting(
		'reading',
		'revisions_digest_webhook_urls',
		[
			'type'              => 'array',
			'sanitize_callback' => __NAMESPACE__ . '\sanitize_webhook_urls_setting',
			'default'           => [],
		]
	);

	add_settings_field(
		'revisions_digest_period',
		__( 'Revisions Digest Period', 'revisions-digest' ),
		__NAMESPACE__ . '\render_period_setting',
		'reading',
		'default'
	);

	add_settings_field(
		'revisions_digest_webhook_urls',
		__( 'Revisions Digest Webhooks', 'revisions-digest' ),
		__NAMESPACE__ . '\render_webhook_urls_setting',
		'reading',
		'default'
	);

	add_settings_field(
		'revisions_digest_watch',
		__( 'Revisions Digest Watch List', 'revisions-digest' ),
		__NAMESPACE__ . '\render_watch_setting',
		'reading',
		'default'
	);

	add_settings_field(
		'revisions_digest_post_types',
		__( 'Revisions Digest Post Types', 'revisions-digest' ),
		__NAMESPACE__ . '\render_post_types_setting',
		'reading',
		'default'
	);

	add_settings_field(
		'revisions_digest_rss_enabled',
		__( 'Revisions Digest RSS Feed', 'revisions-digest' ),
		__NAMESPACE__ . '\render_rss_setting',
		'reading',
		'default'
	);
}

/**
 * Sanitize the post types setting.
 *
 * Keeps only registered public post types that support revisions, which is
 * the set offered on the settings screen.
 *
 * @param mixed $value The submitted value.
 * @return string[] Sanitized array of post type slugs.
 */
function sanitize_post_types_setting( $value ): array {
	if ( ! is_array( $value ) ) {
		return [ 'page' ];
	}

	$public     = get_post_types( [ 'public' => true ] );
	$post_types = [];
	foreach ( $value as $post_type ) {
		if (
			is_string( $post_type )
			&& isset( $public[ $post_type ] )
			&& post_type_supports( $post_type, 'revisions' )
			&& ! in_array( $post_type, $post_types, true )
		) {
			$post_types[] = $post_type;
		}
	}

	// WP_Query falls back to "post" for an empty list, so use the default instead.
	return $post_types ? $post_types : [ 'page' ];
}

/**
 * Sanitize the digest period setting.
 *
 * @param mixed $value The submitted value.
 * @return string A valid Digest::PERIOD_* constant; defaults to weekly.
 */
function sanitize_period_setting( $value ): string {
	$allowed = [ Digest::PERIOD_DAY, Digest::PERIOD_WEEK, Digest::PERIOD_MONTH ];

	if ( is_string( $value ) && in_array( $value, $allowed, true ) ) {
		return $value;
	}

	return Digest::PERIOD_WEEK;
}

/**
 * Sanitize the watch list setting.
 *
 * Accepts comma-separated ID strings (or arrays) for `post_ids` and
 * `term_ids` and normalizes them to arrays of positive integers.
 *
 * @param mixed $value The submitted value.
 * @return array{post_ids: int[], term_ids: int[]} Sanitized watch list.
 */
function sanitize_watch_setting( $value ): array {
	$clean = [
		'post_ids' => [],
		'term_ids' => [],
	];

	if ( ! is_array( $value ) ) {
		return $clean;
	}

	foreach ( [ 'post_ids', 'term_ids' ] as $key ) {
		$raw = $value[ $key ] ?? [];

		if ( is_string( $raw ) ) {
			$raw = explode( ',', $raw );
		}

		if ( ! is_array( $raw ) ) {
			continue;
		}

		$ids = array_filter( array_map( 'absint', array_map( 'trim', to_string_list( $raw ) ) ) );

		$clean[ $key ] = array_values( array_unique( $ids ) );
	}

	return $clean;
}

/**
 * Render the webhook URLs setting field.
 */
function render_webhook_urls_setting(): void {
	$urls = parse_webhook_urls( get_option( 'revisions_digest_webhook_urls', [] ) );
	?>
	<label style="display:block; margin-bottom:6px;">
		<?php esc_html_e( 'Webhook URLs', 'revisions-digest' ); ?><br />
		<textarea class="large-text code" rows="3" name="revisions_digest_webhook_urls" placeholder="https://hooks.slack.com/services/..."><?php echo esc_textarea( implode( "\n", $urls ) ); ?></textarea>
	</label>
	<p class="description"><?php esc_html_e( 'One http(s) URL per line. Each digest period a JSON summary (Slack-compatible) is POSTed to these URLs. Leave empty to disable.', 'revisions-digest' ); ?></p>
	<?php
	$failures  = get_webhook_failures();
	$last_sent = get_option( 'revisions_digest_webhook_last_sent', 0 );

	// Once the digest has gone to another URL, a failed one waits for the
	// next digest. While it is still due, the retry record sets the pace.
	if ( ! webhook_due( is_numeric( $last_sent ) ? (int) $last_sent : 0, get_configured_period() ) ) {
		$next = __( 'It will be tried again with the next digest.', 'revisions-digest' );
	} elseif ( get_webhook_retry()['failed_runs'] < WEBHOOK_HOURLY_RETRIES ) {
		$next = __( 'It will be tried again within the hour.', 'revisions-digest' );
	} else {
		$next = __( 'It will be tried again within a day.', 'revisions-digest' );
	}

	$date_format = get_option( 'date_format' );
	$time_format = get_option( 'time_format' );
	$format      = ( is_string( $date_format ) ? $date_format : 'Y-m-d' ) . ' ' . ( is_string( $time_format ) ? $time_format : 'H:i' );
	foreach ( $urls as $url ) {
		if ( ! isset( $failures[ $url ] ) ) {
			continue;
		}

		printf(
			'<div class="notice notice-error inline"><p>%1$s %2$s</p></div>',
			esc_html(
				sprintf(
					/* translators: 1: Webhook URL, 2: Date and time, 3: Error message. */
					__( 'The last delivery to %1$s failed on %2$s: %3$s', 'revisions-digest' ),
					$url,
					wp_date( $format, $failures[ $url ]['time'] ),
					$failures[ $url ]['message']
				)
			),
			esc_html( $next )
		);
	}
}

/**
 * Render the watch list setting fields.
 */
function render_watch_setting(): void {
	$watch    = get_option(
		'revisions_digest_watch',
		[
			'post_ids' => [],
			'term_ids' => [],
		]
	);
	$watch    = is_array( $watch ) ? $watch : [];
	$post_ids = implode( ', ', to_int_list( $watch['post_ids'] ?? [] ) );
	$term_ids = implode( ', ', to_int_list( $watch['term_ids'] ?? [] ) );
	?>
	<label style="display:block; margin-bottom:6px;">
		<?php esc_html_e( 'Watched post IDs', 'revisions-digest' ); ?><br />
		<input type="text" class="regular-text" name="revisions_digest_watch[post_ids]" value="<?php echo esc_attr( $post_ids ); ?>" placeholder="e.g. 12, 34" />
	</label>
	<label style="display:block; margin-bottom:6px;">
		<?php esc_html_e( 'Watched term IDs', 'revisions-digest' ); ?><br />
		<input type="text" class="regular-text" name="revisions_digest_watch[term_ids]" value="<?php echo esc_attr( $term_ids ); ?>" placeholder="e.g. 7, 8" />
	</label>
	<p class="description"><?php esc_html_e( 'Comma-separated IDs. When set, the digest only includes these posts and any post in these terms. Leave both empty to include all changes.', 'revisions-digest' ); ?></p>
	<?php
}

/**
 * Render the digest period setting dropdown.
 */
function render_period_setting(): void {
	$selected = get_configured_period();
	$options  = [
		Digest::PERIOD_DAY   => __( 'Daily', 'revisions-digest' ),
		Digest::PERIOD_WEEK  => __( 'Weekly', 'revisions-digest' ),
		Digest::PERIOD_MONTH => __( 'Monthly', 'revisions-digest' ),
	];

	echo '<select name="revisions_digest_period" id="revisions_digest_period">';
	foreach ( $options as $value => $label ) {
		printf(
			'<option value="%s" %s>%s</option>',
			esc_attr( $value ),
			selected( $selected, $value, false ),
			esc_html( $label )
		);
	}
	echo '</select>';
	echo '<p class="description">' . esc_html__( 'How far back the dashboard widget and RSS feed look for content changes.', 'revisions-digest' ) . '</p>';
}

/**
 * Render the post types setting checkboxes.
 */
function render_post_types_setting(): void {
	$selected   = to_string_list( get_option( 'revisions_digest_post_types', [ 'page' ] ) );
	$post_types = get_post_types( [ 'public' => true ], 'objects' );

	foreach ( $post_types as $post_type ) {
		if ( ! post_type_supports( $post_type->name, 'revisions' ) ) {
			continue;
		}
		$checked = in_array( $post_type->name, $selected, true );
		printf(
			'<label style="display: block; margin-bottom: 4px;"><input type="checkbox" name="revisions_digest_post_types[]" value="%s" %s /> %s</label>',
			esc_attr( $post_type->name ),
			checked( $checked, true, false ),
			esc_html( to_string( $post_type->labels->name ) )
		);
	}
	echo '<p class="description">' . esc_html__( 'Select which post types to include in the revisions digest.', 'revisions-digest' ) . '</p>';
}

/**
 * Render the RSS feed setting checkbox.
 */
function render_rss_setting(): void {
	$enabled = get_option( 'revisions_digest_rss_enabled', false );
	?>
	<label for="revisions_digest_rss_enabled">
		<input type="hidden" name="revisions_digest_rss_enabled" value="0" />
		<input
			type="checkbox"
			id="revisions_digest_rss_enabled"
			name="revisions_digest_rss_enabled"
			value="1"
			<?php checked( $enabled ); ?>
		/>
		<?php esc_html_e( 'Enable RSS feed for recent content changes', 'revisions-digest' ); ?>
	</label>
	<div id="revisions-digest-rss-details" <?php echo $enabled ? '' : 'hidden'; ?>>
		<p class="description">
			<?php
			printf(
				/* translators: %s: Feed URL */
				esc_html__( 'Feed URL: %s', 'revisions-digest' ),
				'<code>' . esc_url( get_feed_link( 'revisions-digest' ) ) . '</code>'
			);
			?>
		</p>
		<p class="description">
			<?php esc_html_e( 'The feed needs a logged in user by default. Each user can optionally create a private feed URL via their profile screen that allow access without logging in.', 'revisions-digest' ); ?>
		</p>
	</div>
	<?php
}

add_action( 'admin_enqueue_scripts', __NAMESPACE__ . '\enqueue_rss_setting_assets' );

/**
 * Enqueue the script that shows the feed URL as soon as the RSS feed setting is ticked.
 *
 * @since 1.2.0
 *
 * @param string $hook_suffix The current admin page.
 */
function enqueue_rss_setting_assets( string $hook_suffix ): void {
	if ( 'options-reading.php' !== $hook_suffix ) {
		return;
	}

	wp_enqueue_script(
		'revisions-digest-rss-setting',
		plugin_dir_url( __FILE__ ) . 'assets/js/rss-setting.js',
		[],
		VERSION,
		true
	);
}

/**
 * Register the RSS feed endpoint.
 */
add_action( 'init', __NAMESPACE__ . '\register_feed' );

/**
 * Register the revisions-digest feed.
 */
function register_feed(): void {
	if ( get_option( 'revisions_digest_rss_enabled', false ) ) {
		add_feed( 'revisions-digest', __NAMESPACE__ . '\render_feed' );
	}
}

/**
 * Render the RSS feed.
 */
function render_feed(): void {
	$feed_key = '';

	if ( ! is_user_logged_in() ) {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- The feed key is the credential.
		$feed_key = isset( $_GET[ FEED_KEY_PARAM ] ) && is_string( $_GET[ FEED_KEY_PARAM ] ) ? sanitize_text_field( wp_unslash( $_GET[ FEED_KEY_PARAM ] ) ) : '';
		$user_id  = get_user_id_by_feed_key( $feed_key );

		if ( $user_id ) {
			wp_set_current_user( $user_id );
		} else {
			$feed_key = '';
		}
	}

	if ( ! is_user_logged_in() ) {
		status_header( 403 );
		wp_die(
			esc_html__( 'You must be logged in to view the Revisions Digest feed.', 'revisions-digest' ),
			esc_html__( 'Access Denied', 'revisions-digest' ),
			array( 'response' => 403 )
		);
	}

	if ( ! current_user_can_view_digest() ) {
		status_header( 403 );
		wp_die(
			esc_html__( 'You do not have permission to view the Revisions Digest feed.', 'revisions-digest' ),
			esc_html__( 'Access Denied', 'revisions-digest' ),
			array( 'response' => 403 )
		);
	}

	if ( ! headers_sent() ) {
		// The feed differs per user, so it must not be stored by a page cache.
		nocache_headers();
		header( 'Content-Type: application/rss+xml; charset=' . get_bloginfo( 'charset' ) );
	}

	$changes = Digest::to_list( Digest::filter_for_user( get_digest_changes() ) );

	echo '<?xml version="1.0" encoding="' . esc_attr( to_string( get_option( 'blog_charset' ) ) ) . '"?>' . "\n";
	?>
<rss version="2.0"
	xmlns:dc="http://purl.org/dc/elements/1.1/"
	xmlns:atom="http://www.w3.org/2005/Atom"
>
<channel>
	<title><?php echo esc_html( get_bloginfo( 'name' ) ); ?> - <?php esc_html_e( 'Revisions Digest', 'revisions-digest' ); ?></title>
	<link><?php echo esc_url( home_url( '/' ) ); ?></link>
	<description><?php esc_html_e( 'Recent content changes', 'revisions-digest' ); ?></description>
	<lastBuildDate><?php echo esc_html( gmdate( 'r' ) ); ?></lastBuildDate>
	<language><?php echo esc_html( get_bloginfo( 'language' ) ); ?></language>
	<?php // Readers can move a subscription to the self link, so it keeps the key. ?>
	<atom:link href="<?php echo esc_url( '' === $feed_key ? get_feed_link( 'revisions-digest' ) : get_feed_key_url( $feed_key ) ); ?>" rel="self" type="application/rss+xml" />
	<?php if ( empty( $changes ) ) : ?>
	<!-- <?php esc_html_e( 'No content changes in the last week', 'revisions-digest' ); ?> -->
	<?php else : ?>
		<?php foreach ( $changes as $change ) : ?>
	<item>
		<title><?php echo esc_html( get_the_title( $change['post_id'] ) ); ?></title>
			<?php
			// A trashed post has neither an edit screen nor a public permalink.
			$link = get_change_link( $change['post_id'] );
			if ( '' === $link ) {
				$link = home_url( '/' );
			}
			$latest = $change['latest'];
			?>
		<link><?php echo esc_url( $link ); ?></link>
		<guid isPermaLink="false"><?php echo esc_html( $change['post_id'] . '-' . ( $latest ? $latest->ID : 0 ) ); ?></guid>
		<pubDate><?php echo esc_html( $latest ? (string) mysql2date( 'r', $latest->post_modified_gmt, false ) : '' ); ?></pubDate>
			<?php
			$authors = array_filter(
				array_map(
					function ( int $user_id ) {
						$user = get_userdata( $user_id );
						if ( ! $user ) {
							return false;
						}
						return $user->display_name;
					},
					$change['authors']
				)
			);
			foreach ( $authors as $author ) :
				?>
		<dc:creator><?php echo esc_html( $author ); ?></dc:creator>
			<?php endforeach; ?>
			<?php $change_type = $change['type'] ?? 'modified'; ?>
		<description><![CDATA[
			<?php AI_Summaries::render_summary( $change ); ?>
			<?php if ( 'added' === $change_type ) : ?>
				<p><?php esc_html_e( 'New content published in this period.', 'revisions-digest' ); ?></p>
			<?php elseif ( 'removed' === $change_type ) : ?>
				<p><?php esc_html_e( 'Content removed in this period.', 'revisions-digest' ); ?></p>
			<?php else : ?>
				<?php $rendered = str_replace( ']]>', ']]]]><![CDATA[>', (string) $change['rendered'] ); ?>
			<table class="diff">
				<?php
				// phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- $rendered contains safe HTML from WP_Text_Diff_Renderer_Table.
				echo $rendered;
				?>
			</table>
			<?php endif; ?>
		]]></description>
	</item>
	<?php endforeach; ?>
	<?php endif; ?>
</channel>
</rss>
	<?php
}

/**
 * Flush rewrite rules when the RSS feed setting changes.
 */
add_action( 'update_option_revisions_digest_rss_enabled', __NAMESPACE__ . '\flush_rewrite_rules_on_setting_change' );
add_action( 'add_option_revisions_digest_rss_enabled', __NAMESPACE__ . '\flush_rewrite_rules_on_setting_change' );

/**
 * Flush rewrite rules.
 */
function flush_rewrite_rules_on_setting_change(): void {
	flush_rewrite_rules();
}

/**
 * The query parameter that carries a user's private feed key.
 *
 * @since 1.2.0
 */
const FEED_KEY_PARAM = 'revisions_digest_user_key';

/**
 * The user option holding the hash of a user's private feed key.
 *
 * Stored per site, so a key only opens the feed of the site it was made on.
 *
 * @since 1.2.0
 */
const FEED_KEY_OPTION_NAME = 'revisions_digest_feed_key';

/**
 * The length of a private feed key.
 *
 * @since 1.2.0
 */
const FEED_KEY_LENGTH = 32;

/**
 * Hash a private feed key for storage.
 *
 * The key is random and long, so an unsalted hash is enough.
 *
 * @since 1.2.0
 *
 * @param string $key The plain key.
 * @return string The hash.
 */
function hash_feed_key( string $key ): string {
	return hash( 'sha256', $key );
}

/**
 * Create a new private feed key for a user, replacing any existing key.
 *
 * Only the hash is stored, so the returned token cannot be shown again.
 *
 * @since 1.2.0
 *
 * @param int $user_id The user ID.
 * @return string The token for the feed URL, which holds the user ID and the plain key.
 */
function generate_feed_key( int $user_id ): string {
	$key = wp_generate_password( FEED_KEY_LENGTH, false );
	set_feed_key( $user_id, $key );
	return get_feed_token( $user_id, $key );
}

/**
 * Get the value of the feed URL parameter for a user's key.
 *
 * The user ID lets the feed find the stored hash directly, so a request
 * never searches user meta by value.
 *
 * @since 1.2.0
 *
 * @param int    $user_id The user ID.
 * @param string $key     The plain key.
 * @return string The token, eg. `5-<key>`.
 */
function get_feed_token( int $user_id, string $key ): string {
	return $user_id . '-' . $key;
}

/**
 * Get the stored hash of a user's private feed key on the current site.
 *
 * Reads the site's meta key directly. Unlike get_user_option(), this never
 * falls back to an unprefixed meta key.
 *
 * @since 1.2.0
 *
 * @param int $user_id The user ID.
 * @return string The hash, or an empty string when there is no key.
 */
function get_feed_key_hash( int $user_id ): string {
	/**
	 * WordPress database abstraction object.
	 *
	 * @var \wpdb $wpdb
	 */
	global $wpdb;

	return to_string( get_user_meta( $user_id, $wpdb->get_blog_prefix() . FEED_KEY_OPTION_NAME, true ) );
}

/**
 * Store the hash of a private feed key for a user, replacing any existing key.
 *
 * @since 1.2.0
 *
 * @param int    $user_id The user ID.
 * @param string $key     The plain key.
 */
function set_feed_key( int $user_id, string $key ): void {
	update_user_option( $user_id, FEED_KEY_OPTION_NAME, hash_feed_key( $key ) );
}

/**
 * Determine whether a string has the shape of a private feed key.
 *
 * @since 1.2.0
 *
 * @param string $key The string to check.
 * @return bool Whether it is the right length and only letters and digits.
 */
function is_feed_key_format( string $key ): bool {
	return FEED_KEY_LENGTH === strlen( $key ) && ctype_alnum( $key );
}

/**
 * Sign a key offered on a user's profile screen.
 *
 * The profile form carries the offered key so its URL can be shown before
 * saving. The signature proves on save that the plugin made that key for
 * that user, so a user cannot pick their own.
 *
 * @since 1.2.0
 *
 * @param int    $user_id The user ID.
 * @param string $key     The plain key.
 * @return string The signature.
 */
function sign_feed_key( int $user_id, string $key ): string {
	return wp_hash( 'revisions_digest_feed_key|' . $user_id . '|' . $key );
}

/**
 * Delete a user's private feed key on the current site.
 *
 * @since 1.2.0
 *
 * @param int $user_id The user ID.
 */
function delete_feed_key( int $user_id ): void {
	delete_user_option( $user_id, FEED_KEY_OPTION_NAME );
}

/**
 * Determine whether a user has a private feed key on the current site.
 *
 * @since 1.2.0
 *
 * @param int $user_id The user ID.
 * @return bool Whether a key is set.
 */
function user_has_feed_key( int $user_id ): bool {
	return '' !== get_feed_key_hash( $user_id );
}

/**
 * Get the private feed URL for a token.
 *
 * @since 1.2.0
 *
 * @param string $token The token from get_feed_token().
 * @return string The feed URL.
 */
function get_feed_key_url( string $token ): string {
	return add_query_arg( FEED_KEY_PARAM, rawurlencode( $token ), get_feed_link( 'revisions-digest' ) );
}

/**
 * Find the user a private feed token belongs to on the current site.
 *
 * @since 1.2.0
 *
 * @param string $token The token from the feed URL.
 * @return int The user ID, or 0 when the token matches nobody.
 */
function get_user_id_by_feed_key( string $token ): int {
	if ( ! preg_match( '/^([1-9][0-9]*)-([A-Za-z0-9]+)$/', $token, $matches ) || ! is_feed_key_format( $matches[2] ) ) {
		return 0;
	}

	$user_id = (int) $matches[1];
	$stored  = get_feed_key_hash( $user_id );

	if ( '' === $stored || ! hash_equals( $stored, hash_feed_key( $matches[2] ) ) ) {
		return 0;
	}

	// The key is deleted when a user leaves a site, but check membership in case that was missed.
	if ( ! is_user_member_of_blog( $user_id ) ) {
		return 0;
	}

	return $user_id;
}

/**
 * Determine whether the private feed URL section applies to a user.
 *
 * @since 1.2.0
 *
 * @param WP_User $user The user.
 * @return bool Whether the feed is on and the user can see the digest.
 */
function feed_key_section_applies( WP_User $user ): bool {
	return (bool) get_option( 'revisions_digest_rss_enabled', false ) && user_can_view_digest( $user );
}

add_action( 'admin_enqueue_scripts', __NAMESPACE__ . '\enqueue_feed_key_assets' );

/**
 * Enqueue the script that reveals a new private feed URL on the profile screen.
 *
 * @since 1.2.0
 *
 * @param string $hook_suffix The current admin page.
 */
function enqueue_feed_key_assets( string $hook_suffix ): void {
	if ( 'profile.php' !== $hook_suffix || ! feed_key_section_applies( wp_get_current_user() ) ) {
		return;
	}

	wp_enqueue_script(
		'revisions-digest-feed-key',
		plugin_dir_url( __FILE__ ) . 'assets/js/feed-key.js',
		[ 'clipboard', 'wp-a11y', 'wp-i18n' ],
		VERSION,
		true
	);

	wp_set_script_translations( 'revisions-digest-feed-key', 'revisions-digest' );
}

add_action( 'show_user_profile', __NAMESPACE__ . '\render_feed_key_profile_section' );

/**
 * Render the private feed URL section on the user's own profile screen.
 *
 * Only shown while the feed is on and the user can see the digest. Each
 * screen offers a fresh key, and its URL is shown when the user chooses to
 * make one. Saving the profile turns it on. Only its hash is stored, so the
 * URL is not shown again.
 *
 * @since 1.2.0
 *
 * @param WP_User $user The user whose profile is shown.
 */
function render_feed_key_profile_section( WP_User $user ): void {
	if ( ! feed_key_section_applies( $user ) ) {
		return;
	}

	$has_key     = user_has_feed_key( $user->ID );
	$offered     = wp_generate_password( FEED_KEY_LENGTH, false );
	$offered_url = get_feed_key_url( get_feed_token( $user->ID, $offered ) );
	?>
	<h2><?php esc_html_e( 'Revisions Digest', 'revisions-digest' ); ?></h2>
	<table class="form-table" role="presentation">
		<tr>
			<th scope="row"><?php esc_html_e( 'Private feed URL', 'revisions-digest' ); ?></th>
			<td>
				<input type="hidden" name="revisions_digest_new_feed_key" value="<?php echo esc_attr( $offered ); ?>" />
				<input type="hidden" name="revisions_digest_new_feed_key_signature" value="<?php echo esc_attr( sign_feed_key( $user->ID, $offered ) ); ?>" />

				<?php if ( $has_key ) : ?>
					<p><?php esc_html_e( 'Your private feed URL is active.', 'revisions-digest' ); ?></p>
					<fieldset>
						<legend class="screen-reader-text"><?php esc_html_e( 'Private feed URL', 'revisions-digest' ); ?></legend>
						<label>
							<input type="radio" name="revisions_digest_feed_key" value="" checked="checked" />
							<?php esc_html_e( 'Keep the current URL', 'revisions-digest' ); ?>
						</label><br />
						<label>
							<input type="radio" name="revisions_digest_feed_key" value="regenerate" />
							<?php esc_html_e( 'Make a new URL (the current one stops working)', 'revisions-digest' ); ?>
						</label><br />
						<label>
							<input type="radio" name="revisions_digest_feed_key" value="revoke" />
							<?php esc_html_e( 'Turn off the private feed URL', 'revisions-digest' ); ?>
						</label>
					</fieldset>
				<?php else : ?>
					<label>
						<input type="checkbox" name="revisions_digest_feed_key" value="regenerate" />
						<?php esc_html_e( 'Make a private feed URL', 'revisions-digest' ); ?>
					</label>
				<?php endif; ?>

				<div id="revisions-digest-new-feed-key" hidden>
					<p>
						<input
							type="text"
							class="large-text code"
							readonly
							aria-label="<?php esc_attr_e( 'New private feed URL', 'revisions-digest' ); ?>"
							value="<?php echo esc_url( $offered_url ); ?>"
							onfocus="this.select();"
						/>
					</p>
					<div class="copy-to-clipboard-container">
						<button type="button" class="button copy-button" data-clipboard-text="<?php echo esc_url( $offered_url ); ?>">
							<?php esc_html_e( 'Copy URL', 'revisions-digest' ); ?>
						</button>
						<span class="success hidden" aria-hidden="true"><?php esc_html_e( 'Copied!', 'revisions-digest' ); ?></span>
					</div>
					<p class="description">
						<?php esc_html_e( 'Copy this URL into your feed reader, then update your profile to turn it on. It will not be shown again.', 'revisions-digest' ); ?>
					</p>
				</div>
				<p class="description">
					<?php esc_html_e( 'A private feed URL lets a feed reader read the Revisions Digest feed as you without logging in. Anyone with the URL can read it, so keep it secret.', 'revisions-digest' ); ?>
				</p>
			</td>
		</tr>
	</table>
	<?php
}

add_action( 'personal_options_update', __NAMESPACE__ . '\save_feed_key_profile_section' );

/**
 * Make or turn off a user's private feed key from their own profile screen.
 *
 * Core verifies the profile form's nonce before this runs.
 *
 * @since 1.2.0
 *
 * @param int $user_id The user ID.
 */
function save_feed_key_profile_section( int $user_id ): void {
	// phpcs:ignore WordPress.Security.NonceVerification.Missing -- Verified by core before personal_options_update.
	$action = isset( $_POST['revisions_digest_feed_key'] ) && is_string( $_POST['revisions_digest_feed_key'] ) ? sanitize_key( wp_unslash( $_POST['revisions_digest_feed_key'] ) ) : '';

	if ( get_current_user_id() !== $user_id || ! current_user_can( 'edit_user', $user_id ) ) {
		return;
	}

	if ( 'revoke' === $action ) {
		delete_feed_key( $user_id );
		return;
	}

	if ( 'regenerate' !== $action ) {
		return;
	}

	if ( ! feed_key_section_applies( new WP_User( $user_id ) ) ) {
		return;
	}

	// phpcs:disable WordPress.Security.NonceVerification.Missing -- Verified by core before personal_options_update.
	$key       = isset( $_POST['revisions_digest_new_feed_key'] ) && is_string( $_POST['revisions_digest_new_feed_key'] ) ? sanitize_text_field( wp_unslash( $_POST['revisions_digest_new_feed_key'] ) ) : '';
	$signature = isset( $_POST['revisions_digest_new_feed_key_signature'] ) && is_string( $_POST['revisions_digest_new_feed_key_signature'] ) ? sanitize_text_field( wp_unslash( $_POST['revisions_digest_new_feed_key_signature'] ) ) : '';
	// phpcs:enable WordPress.Security.NonceVerification.Missing

	if ( ! is_feed_key_format( $key ) || ! hash_equals( sign_feed_key( $user_id, $key ), $signature ) ) {
		return;
	}

	set_feed_key( $user_id, $key );
}

add_action( 'remove_user_from_blog', __NAMESPACE__ . '\delete_feed_key_on_removal', 10, 2 );

/**
 * Delete a user's private feed key for a site they are removed from.
 *
 * @since 1.2.0
 *
 * @param int $user_id The user ID.
 * @param int $blog_id The site ID.
 */
function delete_feed_key_on_removal( int $user_id, int $blog_id ): void {
	/**
	 * WordPress database abstraction object.
	 *
	 * @var \wpdb $wpdb
	 */
	global $wpdb;

	delete_user_meta( $user_id, $wpdb->get_blog_prefix( $blog_id ) . FEED_KEY_OPTION_NAME );
}
