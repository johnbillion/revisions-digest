<?php
/**
 * Per-user "reviewed" state for digest entries.
 *
 * @package revisions-digest
 */

declare( strict_types=1 );

namespace RevisionsDigest;

defined( 'ABSPATH' ) || exit;

use WP_Error;
use WP_Post;
use WP_REST_Request;
use WP_REST_Response;
use WP_REST_Server;

/**
 * Lets each user mark digest entries as reviewed.
 *
 * The state is a per-user, per-site option holding one record per post: the
 * key of the change that was reviewed and when. The key names the post's
 * latest revision, so a new edit makes the entry unreviewed again.
 *
 * @since 1.1.0
 */
class Reviewed {

	/**
	 * User option name. Stored with the site's table prefix, so each site of
	 * a network keeps its own state.
	 *
	 * @since 1.1.0
	 */
	const OPTION = 'revisions_digest_reviewed';

	/**
	 * How long a record is kept. A change stays in the longest (monthly)
	 * digest for at most a month after it is made, and is reviewed after it
	 * is made, so a record older than this can no longer match an entry.
	 *
	 * @since 1.1.0
	 */
	const LIFETIME = 2 * MONTH_IN_SECONDS;

	/**
	 * Pattern a change key must match: type, latest post or revision ID, and
	 * a Unix time. Digit counts are capped so a key stays small in storage.
	 *
	 * @since 1.1.0
	 */
	const KEY_PATTERN = '^(modified|added|removed):[0-9]{1,20}:[0-9]{1,20}$';

	/**
	 * Validated records per user, with the stored value they came from.
	 *
	 * @since 1.1.0
	 *
	 * @var array<int, array{stored: mixed, records: array<int, array{key: string, time: int}>}>
	 */
	private static $records_cache = [];

	/**
	 * Hook the REST route.
	 *
	 * @since 1.1.0
	 */
	public static function init(): void {
		add_action( 'rest_api_init', [ self::class, 'register_routes' ] );
	}

	/**
	 * Get the key identifying a change's current state.
	 *
	 * Edits are keyed on the latest revision and its date, so a later edit
	 * gets a new key. Added and removed entries have no revision of their own,
	 * so they are keyed on the post and the time it was published or trashed.
	 * The post's modified time would not do: saves that change no content,
	 * such as closing comments, update it too.
	 *
	 * @since 1.1.0
	 *
	 * @param array<mixed> $change A change entry from the digest.
	 * @return string The key, or an empty string when the entry has none.
	 */
	public static function get_change_key( array $change ): string {
		$latest = $change['latest'] ?? null;
		if ( ! $latest instanceof WP_Post ) {
			return '';
		}

		$type = is_string( $change['type'] ?? null ) ? $change['type'] : 'modified';
		if ( ! in_array( $type, [ 'modified', 'added', 'removed' ], true ) ) {
			return '';
		}

		if ( 'added' === $type ) {
			$time = strtotime( $latest->post_date_gmt . ' +0000' );
		} elseif ( 'removed' === $type && is_numeric( get_post_meta( $latest->ID, '_wp_trash_meta_time', true ) ) ) {
			// Set by wp_trash_post(), and reset when the post is trashed again.
			$time = (int) get_post_meta( $latest->ID, '_wp_trash_meta_time', true );
		} else {
			// A revision's dates never change after it is saved.
			$time = strtotime( $latest->post_modified_gmt . ' +0000' );
		}

		return sprintf( '%s:%d:%d', $type, $latest->ID, false === $time ? 0 : $time );
	}

	/**
	 * Determine whether a user has reviewed a change in its current state.
	 *
	 * @since 1.1.0
	 *
	 * @param array<mixed> $change  A change entry from the digest.
	 * @param int|null     $user_id User to check. Defaults to the current user.
	 * @return bool Whether the change is marked reviewed.
	 */
	public static function is_reviewed( array $change, ?int $user_id = null ): bool {
		$key     = self::get_change_key( $change );
		$post_id = is_numeric( $change['post_id'] ?? null ) ? (int) $change['post_id'] : 0;

		if ( '' === $key || 0 === $post_id ) {
			return false;
		}

		$records = self::get_records( $user_id ?? get_current_user_id() );

		return isset( $records[ $post_id ] ) && $records[ $post_id ]['key'] === $key;
	}

	/**
	 * Count the reviewed entries in a list of changes.
	 *
	 * @since 1.1.0
	 *
	 * @param array<mixed> $changes Flat list of change entries.
	 * @param int|null     $user_id User to check. Defaults to the current user.
	 * @return int Number of reviewed entries.
	 */
	public static function count_reviewed( array $changes, ?int $user_id = null ): int {
		$count = 0;

		foreach ( $changes as $change ) {
			if ( is_array( $change ) && self::is_reviewed( $change, $user_id ) ) {
				++$count;
			}
		}

		return $count;
	}

	/**
	 * Mark a change reviewed, or clear the mark.
	 *
	 * Records older than {@see Reviewed::LIFETIME} are pruned on every write,
	 * so the option holds at most one record per post changed recently.
	 *
	 * @since 1.1.0
	 *
	 * @param int    $user_id  User the state belongs to.
	 * @param int    $post_id  Post the change belongs to.
	 * @param string $key      Key from {@see Reviewed::get_change_key()}.
	 * @param bool   $reviewed True to mark reviewed, false to clear.
	 */
	public static function set_reviewed( int $user_id, int $post_id, string $key, bool $reviewed ): void {
		$records = self::get_records( $user_id );
		$cutoff  = time() - self::LIFETIME;

		$records = array_filter(
			$records,
			static function ( array $record ) use ( $cutoff ): bool {
				return $record['time'] >= $cutoff;
			}
		);

		if ( $reviewed ) {
			$records[ $post_id ] = [
				'key'  => $key,
				'time' => time(),
			];
		} elseif ( isset( $records[ $post_id ] ) && $records[ $post_id ]['key'] === $key ) {
			unset( $records[ $post_id ] );
		}

		unset( self::$records_cache[ $user_id ] );

		if ( empty( $records ) ) {
			delete_user_option( $user_id, self::OPTION );
			return;
		}

		update_user_option( $user_id, self::OPTION, $records );
	}

	/**
	 * Get a user's stored records, dropping any that are malformed.
	 *
	 * @since 1.1.0
	 *
	 * @param int $user_id User ID.
	 * @return array<int, array{key: string, time: int}> Records keyed by post ID.
	 */
	private static function get_records( int $user_id ): array {
		if ( $user_id <= 0 ) {
			return [];
		}

		// The option itself comes from the meta cache. Validating it for every
		// entry is what this saves, and only while the stored value is unchanged.
		$stored = get_user_option( self::OPTION, $user_id );
		if ( isset( self::$records_cache[ $user_id ] ) && self::$records_cache[ $user_id ]['stored'] === $stored ) {
			return self::$records_cache[ $user_id ]['records'];
		}

		if ( ! is_array( $stored ) ) {
			return [];
		}

		$records = [];
		foreach ( $stored as $post_id => $record ) {
			if ( is_int( $post_id ) && is_array( $record ) && is_string( $record['key'] ?? null ) && is_int( $record['time'] ?? null ) ) {
				$records[ $post_id ] = [
					'key'  => $record['key'],
					'time' => $record['time'],
				];
			}
		}

		self::$records_cache[ $user_id ] = [
			'stored'  => $stored,
			'records' => $records,
		];

		return $records;
	}

	/**
	 * Get the opening tag of a widget entry, carrying its review state.
	 *
	 * @since 1.1.0
	 *
	 * @param array<mixed> $change A change entry from the digest.
	 * @return string Escaped opening `div` tag.
	 */
	public static function get_block_open_tag( array $change ): string {
		if ( ! self::current_user_can_mark( $change ) ) {
			return '<div class="activity-block" data-digest-entry>';
		}

		return sprintf(
			'<div class="%1$s" data-digest-entry data-post-id="%2$d" data-review-key="%3$s">',
			esc_attr( self::is_reviewed( $change ) ? 'activity-block is-reviewed' : 'activity-block' ),
			is_numeric( $change['post_id'] ?? null ) ? (int) $change['post_id'] : 0,
			esc_attr( self::get_change_key( $change ) )
		);
	}

	/**
	 * Determine whether the current user can mark a change, matching the
	 * check on the REST route.
	 *
	 * @since 1.1.0
	 *
	 * @param array<mixed> $change A change entry from the digest.
	 * @return bool Whether the change has a key and the user can edit its post.
	 */
	private static function current_user_can_mark( array $change ): bool {
		$post_id = $change['post_id'] ?? null;

		return is_numeric( $post_id ) && '' !== self::get_change_key( $change ) && current_user_can( 'edit_post', (int) $post_id );
	}

	/**
	 * Get the button that marks a widget entry reviewed or not reviewed.
	 *
	 * @since 1.1.0
	 *
	 * @param array<mixed> $change A change entry from the digest.
	 * @return string Escaped button markup with a leading space, or an empty
	 *                string when the entry cannot be marked.
	 */
	public static function get_button_html( array $change ): string {
		if ( ! self::current_user_can_mark( $change ) ) {
			return '';
		}

		$label = self::is_reviewed( $change )
			? __( 'Mark not reviewed', 'revisions-digest' )
			: __( 'Mark reviewed', 'revisions-digest' );

		return sprintf(
			' <button type="button" class="button-link revisions-digest-review-button">%1$s<span class="screen-reader-text">: %2$s</span></button>',
			esc_html( $label ),
			esc_html( get_the_title( is_numeric( $change['post_id'] ) ? (int) $change['post_id'] : 0 ) )
		);
	}

	/**
	 * Render the "show reviewed" toggle and the notice shown when every entry is hidden.
	 *
	 * Both sit outside the results, so they stay in place while the widget
	 * script loads another period. The script keeps them up to date.
	 *
	 * @since 1.1.0
	 *
	 * @param int $reviewed  Number of reviewed entries.
	 * @param int $total     Number of entries shown.
	 * @param int $not_shown Number of changes left out of the list. The notice
	 *                       only claims every change is reviewed when this is 0.
	 */
	public static function render_widget_controls( int $reviewed, int $total, int $not_shown = 0 ): void {
		printf(
			'<p class="revisions-digest-reviewed-toggle"%1$s><label><input type="checkbox" class="revisions-digest-show-reviewed" /> <span class="revisions-digest-reviewed-label">%2$s</span></label></p>',
			0 === $reviewed ? ' hidden' : '',
			esc_html( self::get_toggle_label( $reviewed ) )
		);

		printf(
			'<p class="revisions-digest-all-reviewed"%1$s>%2$s</p>',
			$reviewed > 0 && $reviewed === $total && 0 === $not_shown ? '' : ' hidden',
			esc_html__( 'Every change in this period is marked reviewed.', 'revisions-digest' )
		);
	}

	/**
	 * Get the label of the "show reviewed" toggle.
	 *
	 * @since 1.1.0
	 *
	 * @param int $reviewed Number of reviewed entries.
	 * @return string Label text.
	 */
	public static function get_toggle_label( int $reviewed ): string {
		return sprintf(
			/* translators: %s: number of changes marked reviewed */
			_n( 'Show %s reviewed change', 'Show %s reviewed changes', $reviewed, 'revisions-digest' ),
			number_format_i18n( $reviewed )
		);
	}

	/**
	 * Register the REST route that sets the state.
	 *
	 * @since 1.1.0
	 */
	public static function register_routes(): void {
		register_rest_route(
			'revisions-digest/v1',
			'/reviewed',
			[
				'methods'             => WP_REST_Server::CREATABLE,
				'callback'            => [ self::class, 'rest_set_reviewed' ],
				'permission_callback' => [ self::class, 'rest_permissions_check' ],
				'args'                => [
					'post_id'  => [
						'description' => __( 'ID of the post the change belongs to.', 'revisions-digest' ),
						'type'        => 'integer',
						'minimum'     => 1,
						'required'    => true,
					],
					'key'      => [
						'description' => __( 'The review_key of the change, from the digest response.', 'revisions-digest' ),
						'type'        => 'string',
						'pattern'     => self::KEY_PATTERN,
						'required'    => true,
					],
					'reviewed' => [
						'description' => __( 'True to mark the change reviewed, false to clear the mark.', 'revisions-digest' ),
						'type'        => 'boolean',
						'default'     => true,
					],
				],
			]
		);
	}

	/**
	 * Check that the user may mark this post's changes.
	 *
	 * The same model as the digest itself: the user must be able to view the
	 * digest and to edit the post. Cookie requests also need the REST nonce,
	 * which core checks before this runs.
	 *
	 * @since 1.1.0
	 *
	 * @param WP_REST_Request $request Request.
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 * @return true|WP_Error True when allowed.
	 */
	public static function rest_permissions_check( WP_REST_Request $request ) {
		if ( ! is_user_logged_in() ) {
			return new WP_Error(
				'rest_not_logged_in',
				__( 'You must be logged in to access this endpoint.', 'revisions-digest' ),
				[ 'status' => 401 ]
			);
		}

		$post_id = self::get_int_param( $request, 'post_id' );

		if ( ! current_user_can_view_digest() || ! get_post( $post_id ) || ! current_user_can( 'edit_post', $post_id ) ) {
			return new WP_Error(
				'rest_forbidden',
				__( 'Sorry, you are not allowed to review changes to this post.', 'revisions-digest' ),
				[ 'status' => rest_authorization_required_code() ]
			);
		}

		return true;
	}

	/**
	 * Set or clear the reviewed mark for the current user.
	 *
	 * @since 1.1.0
	 *
	 * @param WP_REST_Request $request Request.
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 * @return WP_REST_Response|WP_Error Response with the stored state, or an
	 *                                    error when the key is for another post.
	 */
	public static function rest_set_reviewed( WP_REST_Request $request ) {
		$post_id  = self::get_int_param( $request, 'post_id' );
		$key      = $request->get_param( 'key' );
		$key      = is_string( $key ) ? $key : '';
		$reviewed = (bool) $request->get_param( 'reviewed' );

		if ( ! self::key_belongs_to_post( $key, $post_id ) ) {
			return new WP_Error(
				'rest_invalid_param',
				__( 'The key does not belong to this post.', 'revisions-digest' ),
				[ 'status' => 400 ]
			);
		}

		self::set_reviewed( get_current_user_id(), $post_id, $key, $reviewed );

		return new WP_REST_Response(
			[
				'post_id'  => $post_id,
				'key'      => $key,
				'reviewed' => $reviewed,
			],
			200
		);
	}

	/**
	 * Get an integer request parameter. The route's schema has already
	 * validated and cast it.
	 *
	 * @since 1.1.0
	 *
	 * @param WP_REST_Request $request Request.
	 * @param string          $name    Parameter name.
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 * @return int The value, or 0 when it is not numeric.
	 */
	private static function get_int_param( WP_REST_Request $request, string $name ): int {
		$value = $request->get_param( $name );

		return is_numeric( $value ) ? (int) $value : 0;
	}

	/**
	 * Check that a change key names the post itself or one of its revisions.
	 *
	 * @since 1.1.0
	 *
	 * @param string $key     Change key.
	 * @param int    $post_id Post ID.
	 * @return bool Whether the key is for this post.
	 */
	private static function key_belongs_to_post( string $key, int $post_id ): bool {
		$parts = explode( ':', $key );
		if ( 3 !== count( $parts ) || ! is_numeric( $parts[1] ) ) {
			return false;
		}

		$id = (int) $parts[1];
		if ( $id === $post_id ) {
			return true;
		}

		$revision = wp_get_post_revision( $id );

		return $revision instanceof WP_Post && (int) $revision->post_parent === $post_id;
	}
}
