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
 * Version:           1.0.0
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
use Text_Diff;
use Text_Diff_Renderer;
use WP_Text_Diff_Renderer_Table;

/**
 * Plugin version, used to bust asset caches.
 */
const VERSION = '1.0.0';

// Include the Digest helper class.
require_once __DIR__ . '/includes/class-digest.php';

// Include the REST controller class.
require_once __DIR__ . '/includes/class-rest-controller.php';

// Include and register the WP-CLI command.
require_once __DIR__ . '/includes/class-cli-command.php';

if ( defined( 'WP_CLI' ) && WP_CLI ) {
	\WP_CLI::add_command( 'revisions-digest', __NAMESPACE__ . '\CLI_Command' );
}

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
	foreach ( get_view_capabilities() as $capability ) {
		if ( current_user_can( $capability ) ) {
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
add_action( 'wp_after_insert_post', [ Digest::class, 'track_public_state' ], 10, 4 );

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
		[ 'wp-api-fetch', 'wp-i18n' ],
		VERSION,
		true
	);

	wp_localize_script(
		'revisions-digest-widget',
		'revisionsDigestData',
		[
			'restUrl' => rest_url( 'revisions-digest/v1/digest' ),
			'nonce'   => wp_create_nonce( 'wp_rest' ),
			'periods' => [
				Digest::PERIOD_DAY   => __( 'Today', 'revisions-digest' ),
				Digest::PERIOD_WEEK  => __( 'This Week', 'revisions-digest' ),
				Digest::PERIOD_MONTH => __( 'This Month', 'revisions-digest' ),
			],
		]
	);

	if ( current_user_can( 'edit_posts' ) ) {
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
}

/**
 * Dashboard widget callback.
 *
 * @param mixed $no_idea  The object passed to the callback.
 * @param array $meta_box The meta box arguments.
 * @return void
 */
function widget( $no_idea, array $meta_box ): void {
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

		<div class="revisions-digest-loading" style="display: none;">
			<span class="spinner is-active"></span>
			<span><?php esc_html_e( 'Loading...', 'revisions-digest' ); ?></span>
		</div>

		<div class="revisions-digest-error" style="display: none;"></div>

		<div class="revisions-digest-results">
			<?php render_widget_content( Digest::filter_for_user( get_digest_changes() ) ); ?>
		</div>
	</div>
	<?php
}

/**
 * Render the widget content from changes array.
 *
 * @param array $changes Array of changes to render.
 * @return void
 */
function render_widget_content( array $changes ): void {
	if ( empty( $changes ) ) {
		echo '<p class="revisions-digest-empty">';
		esc_html_e( 'There have been no content changes in this period.', 'revisions-digest' );
		echo '</p>';
	} else {
		foreach ( $changes as $change ) {
			echo '<div class="activity-block">';

			printf(
				'<h3><a href="%1$s">%2$s</a> <a href="%3$s" class="revisions-digest-edit-link">%4$s</a></h3>',
				esc_url( get_permalink( $change['post_id'] ) ),
				esc_html( get_the_title( $change['post_id'] ) ),
				esc_url( get_edit_post_link( $change['post_id'] ) ),
				esc_html__( 'Edit', 'revisions-digest' )
			);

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

			if ( empty( $authors ) ) {
				// No author could be resolved, so there is nobody to name.
				$changes_by = __( 'View changes', 'revisions-digest' );
			} else {
				/* translators: %l: comma-separated list of author names */
				$changes_by = wp_sprintf(
					__( 'Changed by %l', 'revisions-digest' ),
					$authors
				);
			}
			echo '<details class="revisions-digest-details">';
			printf(
				'<summary>%1$s</summary>',
				esc_html( $changes_by )
			);

			$change_type = $change['type'] ?? 'modified';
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

			echo '</details>';
			echo '</div>';
		}
	}

	// Email subscription section.
	if ( current_user_can( 'edit_posts' ) ) {
		render_subscription_section();
	}
}

/**
 * Render the email subscription section in the widget.
 */
function render_subscription_section(): void {
	$current_user  = wp_get_current_user();
	$subscriptions = array_filter(
		get_email_subscriptions(),
		static function ( array $subscription ) use ( $current_user ): bool {
			return (int) ( $subscription['user_id'] ?? 0 ) === $current_user->ID;
		}
	);
	$nonce         = wp_create_nonce( 'revisions_digest_subscription' );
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
	?>
	<form id="revisions-digest-add-subscription" class="revisions-digest-form">
		<p>
			<label for="revisions-digest-email"><?php esc_html_e( 'Email Address:', 'revisions-digest' ); ?></label>
			<input type="email" id="revisions-digest-email" name="email" value="<?php echo esc_attr( $default_email ); ?>" required />
		</p>
		<p>
			<label for="revisions-digest-frequency"><?php esc_html_e( 'Frequency:', 'revisions-digest' ); ?></label>
			<select id="revisions-digest-frequency" name="frequency">
				<option value="daily"><?php esc_html_e( 'Daily', 'revisions-digest' ); ?></option>
				<option value="weekly" selected><?php esc_html_e( 'Weekly', 'revisions-digest' ); ?></option>
				<option value="monthly"><?php esc_html_e( 'Monthly', 'revisions-digest' ); ?></option>
			</select>
		</p>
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
 */
function render_subscription_list( array $subscriptions, string $nonce ): void {
	$has_subscriptions = ! empty( $subscriptions );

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
					<span class="subscription-email"><?php echo esc_html( $subscription['email'] ); ?></span>
					<span class="subscription-frequency">(<?php echo esc_html( $frequency_labels[ $subscription['frequency'] ] ?? $subscription['frequency'] ); ?>)</span>
					<span class="subscription-actions">
						<a href="#" class="edit-subscription" data-id="<?php echo esc_attr( $id ); ?>" data-email="<?php echo esc_attr( $subscription['email'] ); ?>" data-frequency="<?php echo esc_attr( $subscription['frequency'] ); ?>"><?php esc_html_e( 'Edit', 'revisions-digest' ); ?></a>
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
				<input type="email" id="edit-subscription-email" name="email" required />
			</p>
			<p>
				<label for="edit-subscription-frequency"><?php esc_html_e( 'Frequency:', 'revisions-digest' ); ?></label>
				<select id="edit-subscription-frequency" name="frequency">
					<option value="daily"><?php esc_html_e( 'Daily', 'revisions-digest' ); ?></option>
					<option value="weekly"><?php esc_html_e( 'Weekly', 'revisions-digest' ); ?></option>
					<option value="monthly"><?php esc_html_e( 'Monthly', 'revisions-digest' ); ?></option>
				</select>
			</p>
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
 *         @type int       $post_id  The post ID
 *         @type WP_Post   $earliest The earliest revision.
 *         @type WP_Post   $latest   The latest revision.
 *         @type Text_Diff $diff     The diff object.
 *         @type string    $rendered The rendered diff.
 *         @type int[]     $authors  The IDs of authors of the changes.
 *     }
 * }
 */
function get_digest_changes(): array {
	$digest = new Digest( get_configured_period() );
	return $digest->get_changes();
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

	return $modified->posts;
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
 * Get all email subscriptions.
 *
 * @return array Array of subscriptions keyed by subscription ID.
 */
function get_email_subscriptions(): array {
	return get_option( 'revisions_digest_subscriptions', [] );
}

/**
 * Get a single subscription by ID.
 *
 * @param string $id The subscription ID.
 * @return array|null The subscription data or null if not found.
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
 *     @type string $email     The email address.
 *     @type string $frequency The frequency (daily, weekly, monthly).
 *     @type array  $post_types The post types to include.
 * }
 * @return string|WP_Error The subscription ID on success, WP_Error on failure.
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

	$post_types = $data['post_types'] ?? [ 'page' ];
	$user_id    = get_current_user_id();

	$subscriptions = get_email_subscriptions();
	$id            = 'sub_' . wp_generate_password( 12, false );

	$subscriptions[ $id ] = [
		'email'      => $email,
		'frequency'  => $frequency,
		'post_types' => $post_types,
		'created'    => time(),
		'last_sent'  => 0,
		'user_id'    => $user_id,
	];

	update_option( 'revisions_digest_subscriptions', $subscriptions, false );

	return $id;
}

/**
 * Update an existing email subscription.
 *
 * @param string $id   The subscription ID.
 * @param array  $data The data to update.
 * @return bool|WP_Error True on success, WP_Error on failure.
 */
function update_email_subscription( string $id, array $data ) {
	$subscriptions = get_email_subscriptions();

	if ( ! isset( $subscriptions[ $id ] ) ) {
		return new WP_Error( 'not_found', __( 'Subscription not found.', 'revisions-digest' ) );
	}

	if ( isset( $data['email'] ) ) {
		$email = sanitize_email( $data['email'] );
		if ( ! is_email( $email ) ) {
			return new WP_Error( 'invalid_email', __( 'Invalid email address.', 'revisions-digest' ) );
		}
		$subscriptions[ $id ]['email'] = $email;
	}

	if ( isset( $data['frequency'] ) ) {
		$frequency = sanitize_text_field( $data['frequency'] );
		if ( in_array( $frequency, [ 'daily', 'weekly', 'monthly' ], true ) ) {
			$subscriptions[ $id ]['frequency'] = $frequency;
		}
	}

	if ( isset( $data['post_types'] ) ) {
		$subscriptions[ $id ]['post_types'] = array_map( 'sanitize_text_field', $data['post_types'] );
	}

	if ( isset( $data['last_sent'] ) ) {
		$subscriptions[ $id ]['last_sent'] = intval( $data['last_sent'] );
	}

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
	$subscriptions = get_email_subscriptions();

	if ( ! isset( $subscriptions[ $id ] ) ) {
		return new WP_Error( 'not_found', __( 'Subscription not found.', 'revisions-digest' ) );
	}

	unset( $subscriptions[ $id ] );
	update_option( 'revisions_digest_subscriptions', $subscriptions, false );

	return true;
}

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
 * Handle unsubscribe requests via query parameter.
 */
add_action(
	'template_redirect',
	function (): void {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Unsubscribe links use HMAC token verification, not nonces.
		if ( empty( $_GET['revisions_digest_unsubscribe'] ) || empty( $_GET['token'] ) ) {
			return;
		}

		// phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$subscription_id = sanitize_text_field( wp_unslash( $_GET['revisions_digest_unsubscribe'] ) );
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$token          = sanitize_text_field( wp_unslash( $_GET['token'] ) );
		$expected_token = get_unsubscribe_token( $subscription_id );

		if ( ! hash_equals( $expected_token, $token ) ) {
			wp_die(
				esc_html__( 'Invalid unsubscribe link.', 'revisions-digest' ),
				esc_html__( 'Error', 'revisions-digest' ),
				[ 'response' => 403 ]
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
);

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
	if ( ! is_array( $parts ) || empty( $parts['host'] ) || ! in_array( strtolower( $parts['scheme'] ?? '' ), [ 'http', 'https' ], true ) ) {
		return 'unsafe';
	}

	// Credentials in the URL, and IPv6 literals, are refused by the HTTP API.
	if ( isset( $parts['user'] ) || isset( $parts['pass'] ) || false !== strpbrk( $parts['host'], ':#?[]' ) ) {
		return 'unsafe';
	}

	$host      = trim( $parts['host'], '.' );
	$home      = wp_parse_url( home_url() );
	$same_host = is_array( $home ) && isset( $home['host'] ) && strtolower( $home['host'] ) === strtolower( $parts['host'] );

	if ( isset( $parts['port'] ) ) {
		/** This filter is documented in wp-includes/http.php */
		$allowed_ports = apply_filters( 'http_allowed_safe_ports', [ 80, 443, 8080 ], $host, $url );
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
	if ( webhook_ip_is_link_local( $ip ) && ! apply_filters( 'http_request_host_is_external', false, $host, $url ) ) {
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
	return ! apply_filters( 'http_request_host_is_external', false, $host, $url );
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
		$candidate = trim( (string) $candidate );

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
			'link'    => get_edit_post_link( (int) $change['post_id'], 'raw' ) ?? '',
			'authors' => count( (array) ( $change['authors'] ?? [] ) ),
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
	return apply_filters( 'revisions_digest_webhook_payload', $payload, $changes );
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
	if ( ! webhook_due( (int) get_option( 'revisions_digest_webhook_last_sent', 0 ), $period ) ) {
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
 * Get digest changes for a specific timeframe.
 *
 * @param string $timeframe The timeframe string for strtotime.
 * @return array Array of changes.
 */
function get_digest_changes_for_timeframe( string $timeframe ): array {
	$timestamp = strtotime( $timeframe );
	if ( false === $timestamp ) {
		return [];
	}

	$digest = new Digest( Digest::PERIOD_WEEK, Digest::GROUP_BY_POST, $timestamp );
	return $digest->get_changes();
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
 * @param array  $changes         The array of changes.
 * @param string $unsubscribe_url Optional unsubscribe URL.
 * @return string The HTML email content.
 */
function get_email_content( array $changes, string $unsubscribe_url = '' ): string {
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
			text-decoration: none;
		}
		table.diff ins {
			background-color: #afa;
			text-decoration: none;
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
					<a href="<?php echo esc_url( get_permalink( $change['post_id'] ) ); ?>">
						<?php echo esc_html( get_the_title( $change['post_id'] ) ); ?>
					</a>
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
					echo esc_html(
						wp_sprintf(
						/* translators: %l: comma-separated list of author names */
							__( 'Changed by %l', 'revisions-digest' ),
							$authors
						)
					);
					?>
				</p>
				<?php endif; ?>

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
			</div>
		<?php endforeach; ?>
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
	return ob_get_clean();
}

/**
 * Send a digest email for a subscription.
 *
 * @param string $subscription_id The subscription ID.
 * @return bool Whether the email was sent successfully.
 */
function send_digest_email( string $subscription_id ): bool {
	$subscription = get_subscription( $subscription_id );
	if ( ! $subscription ) {
		return false;
	}

	$timeframe   = get_timeframe_for_frequency( $subscription['frequency'] );
	$changes     = get_digest_changes_for_timeframe( $timeframe );
	$subject     = get_email_subject( count( $changes ) );
	$unsubscribe = get_unsubscribe_url( $subscription_id );
	$content     = get_email_content( $changes, $unsubscribe );

	$headers = [
		'Content-Type: text/html; charset=UTF-8',
		'List-Unsubscribe: <' . $unsubscribe . '>',
		'List-Unsubscribe-Post: List-Unsubscribe=One-Click',
	];

	$sent = wp_mail( $subscription['email'], $subject, $content, $headers );

	if ( $sent ) {
		update_email_subscription( $subscription_id, [ 'last_sent' => time() ] );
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

		if ( ! current_user_can( 'edit_posts' ) ) {
			wp_send_json_error( [ 'message' => __( 'Permission denied.', 'revisions-digest' ) ] );
		}

		$email     = isset( $_POST['email'] ) ? sanitize_email( wp_unslash( $_POST['email'] ) ) : '';
		$frequency = isset( $_POST['frequency'] ) ? sanitize_text_field( wp_unslash( $_POST['frequency'] ) ) : 'weekly';

		$result = add_email_subscription(
			[
				'email'     => $email,
				'frequency' => $frequency,
			]
		);

		if ( is_wp_error( $result ) ) {
			wp_send_json_error( [ 'message' => $result->get_error_message() ] );
		}

		wp_send_json_success(
			[
				'message'   => __( 'Subscription added successfully.', 'revisions-digest' ),
				'id'        => $result,
				'email'     => $email,
				'frequency' => $frequency,
			]
		);
	}
);

/**
 * Verify subscription ownership for AJAX requests.
 *
 * @param string $subscription_id The subscription ID to verify.
 * @return array|null The subscription data if verified, null otherwise (with error sent via AJAX).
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

		if ( ! current_user_can( 'edit_posts' ) ) {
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

		$result = update_email_subscription( $id, $data );

		if ( is_wp_error( $result ) ) {
			wp_send_json_error( [ 'message' => $result->get_error_message() ] );
		}

		wp_send_json_success(
			[
				'message'   => __( 'Subscription updated successfully.', 'revisions-digest' ),
				'id'        => $id,
				'email'     => $email,
				'frequency' => $frequency,
			]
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

		if ( ! current_user_can( 'edit_posts' ) ) {
			wp_send_json_error( [ 'message' => __( 'Permission denied.', 'revisions-digest' ) ] );
		}

		$id = isset( $_POST['id'] ) ? sanitize_text_field( wp_unslash( $_POST['id'] ) ) : '';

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
 * AJAX handler for sending a test email.
 */
add_action(
	'wp_ajax_revisions_digest_send_test_email',
	function (): void {
		check_ajax_referer( 'revisions_digest_subscription', 'nonce' );

		if ( ! current_user_can( 'edit_posts' ) ) {
			wp_send_json_error( [ 'message' => __( 'Permission denied.', 'revisions-digest' ) ] );
		}

		$id = isset( $_POST['id'] ) ? sanitize_text_field( wp_unslash( $_POST['id'] ) ) : '';

		// Verify subscription ownership.
		verify_subscription_ownership( $id );

		$subscription = get_subscription( $id );
		if ( ! $subscription ) {
			wp_send_json_error( [ 'message' => __( 'Subscription not found.', 'revisions-digest' ) ] );
		}

		// Send the email without updating last_sent so scheduled digests are not affected.
		$timeframe = get_timeframe_for_frequency( $subscription['frequency'] );
		$changes   = get_digest_changes_for_timeframe( $timeframe );
		$subject   = get_email_subject( count( $changes ) );
		$unsub_url = get_unsubscribe_url( $id );
		$content   = get_email_content( $changes, $unsub_url );
		$headers   = [ 'Content-Type: text/html; charset=UTF-8' ];

		$sent = wp_mail( $subscription['email'], $subject, $content, $headers );

		if ( $sent ) {
			wp_send_json_success( [ 'message' => __( 'Test email sent successfully.', 'revisions-digest' ) ] );
		}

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

		$ids = array_filter( array_map( 'absint', array_map( 'trim', array_map( 'strval', $raw ) ) ) );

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
	$post_ids = implode( ', ', (array) ( $watch['post_ids'] ?? [] ) );
	$term_ids = implode( ', ', (array) ( $watch['term_ids'] ?? [] ) );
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
	$selected   = get_option( 'revisions_digest_post_types', [ 'page' ] );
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
			esc_html( $post_type->labels->name )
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
	<?php if ( $enabled ) : ?>
		<p class="description">
			<?php
			printf(
				/* translators: %s: Feed URL */
				esc_html__( 'Feed URL: %s', 'revisions-digest' ),
				'<code>' . esc_url( get_feed_link( 'revisions-digest' ) ) . '</code>'
			);
			?>
		</p>
	<?php endif; ?>
	<?php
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

	$changes = Digest::filter_for_user( get_digest_changes() );

	echo '<?xml version="1.0" encoding="' . esc_attr( get_option( 'blog_charset' ) ) . '"?>' . "\n";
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
	<atom:link href="<?php echo esc_url( get_feed_link( 'revisions-digest' ) ); ?>" rel="self" type="application/rss+xml" />
	<?php if ( empty( $changes ) ) : ?>
	<!-- <?php esc_html_e( 'No content changes in the last week', 'revisions-digest' ); ?> -->
	<?php else : ?>
		<?php foreach ( $changes as $change ) : ?>
	<item>
		<title><?php echo esc_html( get_the_title( $change['post_id'] ) ); ?></title>
			<?php
			$edit_link = get_edit_post_link( $change['post_id'], 'raw' );
			$link      = $edit_link ? $edit_link : get_permalink( $change['post_id'] );
			?>
		<link><?php echo esc_url( $link ); ?></link>
		<guid isPermaLink="false"><?php echo esc_html( $change['post_id'] . '-' . $change['latest']->ID ); ?></guid>
		<pubDate><?php echo esc_html( mysql2date( 'r', $change['latest']->post_modified_gmt, false ) ); ?></pubDate>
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
