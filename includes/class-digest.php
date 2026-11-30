<?php
/**
 * Revisions Digest helper class
 *
 * @package   revisions-digest
 */

declare( strict_types=1 );

namespace RevisionsDigest;

defined( 'ABSPATH' ) || exit;

use WP_Query;
use WP_Post;
use Text_Diff;
use Text_Diff_Op;
use Text_Diff_Op_copy;
use Text_Diff_Renderer;
use WP_Text_Diff_Renderer_Table;

/**
 * Helper class that encapsulates the Revisions Digest functionality
 */
class Digest {

	/**
	 * Time period constants
	 */
	const PERIOD_DAY   = 'day';
	const PERIOD_WEEK  = 'week';
	const PERIOD_MONTH = 'month';

	/**
	 * Grouping constants
	 */
	const GROUP_BY_DATE     = 'date';
	const GROUP_BY_USER     = 'user';
	const GROUP_BY_POST     = 'post';
	const GROUP_BY_TAXONOMY = 'taxonomy';

	/**
	 * Every supported period.
	 *
	 * @since 1.0.0
	 */
	const PERIODS = [ self::PERIOD_DAY, self::PERIOD_WEEK, self::PERIOD_MONTH ];

	/**
	 * Every supported grouping.
	 *
	 * @since 1.0.0
	 */
	const GROUPINGS = [ self::GROUP_BY_POST, self::GROUP_BY_DATE, self::GROUP_BY_USER, self::GROUP_BY_TAXONOMY ];

	/**
	 * Option name holding the cache version. Bumping it invalidates every
	 * cached digest at once, which is reliable even with an external object
	 * cache (where enumerating transient keys is not).
	 */
	const CACHE_VERSION_OPTION = 'revisions_digest_cache_version';

	/**
	 * Version of the cached payload's contents. Part of every cache key, so
	 * raising it retires digests computed under older inclusion rules.
	 *
	 * @since 1.0.0
	 */
	const CACHE_SCHEMA = 6;

	/**
	 * Post meta key holding the lowest revision ID that is safe to diff for a
	 * post: revisions below it were saved before the post last became public
	 * (published without a password, or had its password removed).
	 *
	 * @since 1.0.0
	 */
	const PUBLIC_REVISION_META = '_revisions_digest_public_revision';

	/**
	 * Value stored under {@see Digest::PUBLIC_REVISION_META} for a post that was
	 * seen leaving public view: unpublished or given a password. None of its
	 * revisions are diffed until it is seen becoming public again. This is
	 * different from a post with nothing stored, which was never tracked.
	 *
	 * @since 1.0.0
	 */
	const NOT_PUBLIC = -1;

	/**
	 * Post meta key holding the ID of the user who published a post, recorded
	 * by {@see Digest::record_publisher()}. Zero when no user was logged in,
	 * eg. a scheduled post published by cron.
	 *
	 * @since 1.1.0
	 */
	const PUBLISHED_BY_META = '_revisions_digest_published_by';

	/**
	 * Post meta key holding the ID of the user who trashed a post, recorded by
	 * {@see Digest::record_trasher()}. Missing for posts trashed before 1.1.0.
	 *
	 * @since 1.1.0
	 */
	const TRASHED_BY_META = '_revisions_digest_trashed_by';

	/**
	 * IDs of posts that entered the published state during this request.
	 *
	 * @since 1.0.0
	 *
	 * @var array<int, true>
	 */
	private static array $just_published = [];

	/**
	 * Default time period
	 *
	 * @var string
	 */
	private $period = self::PERIOD_WEEK;

	/**
	 * Grouping method
	 *
	 * @var string
	 */
	private $group_by = self::GROUP_BY_POST;

	/**
	 * Custom timeframe timestamp
	 *
	 * @var int|null
	 */
	private $custom_timeframe = null;

	/**
	 * Narrower scope for this digest, normalized by {@see Digest::normalize_scope()}.
	 *
	 * @since 1.1.0
	 *
	 * @var array{post_types: string[]|null, authors: int[], watch: array{post_ids: int[], term_ids: int[]}|null, mine: int}
	 */
	private array $scope;

	/**
	 * Number of changed posts left out because a query reached its limit.
	 *
	 * Null until the changes have been computed or read from the cache.
	 *
	 * @since 1.1.0
	 *
	 * @var int|null
	 */
	private $omitted_count = null;

	/**
	 * The IDs each digest query returned and how many posts it matched, by query.
	 *
	 * @since 1.1.0
	 *
	 * @var array<string, array{ids: int[], found: int}>
	 */
	private $query_results = [];

	/**
	 * Constructor
	 *
	 * @since 1.1.0 Added the `$scope` parameter.
	 *
	 * @param string       $period    Time period (day, week, month). Unknown values fall back to week.
	 * @param string       $group_by  How to group results. Unknown values fall back to post.
	 * @param int|null     $timeframe Custom timeframe timestamp.
	 * @param array<mixed> $scope     Optional. Narrows the digest. See {@see Digest::normalize_scope()}.
	 */
	public function __construct( string $period = self::PERIOD_WEEK, string $group_by = self::GROUP_BY_POST, ?int $timeframe = null, array $scope = [] ) {
		// Both values feed the cache key, so unknown ones fall back to the
		// defaults rather than creating a cached digest per arbitrary string.
		$this->period           = in_array( $period, self::PERIODS, true ) ? $period : self::PERIOD_WEEK;
		$this->group_by         = in_array( $group_by, self::GROUPINGS, true ) ? $group_by : self::GROUP_BY_POST;
		$this->custom_timeframe = $timeframe;
		$this->scope            = self::normalize_scope( $scope );
	}

	/**
	 * Normalize a digest scope.
	 *
	 * Each key narrows the digest on its own, and a missing key leaves that part
	 * of the digest at the site-wide setting:
	 *
	 * - `post_types`: post type slugs. Only types in {@see Digest::get_post_types()}
	 *   are kept, so a scope can narrow the site-wide types but never widen them.
	 *   An empty list leaves nothing to include.
	 * - `authors`: user IDs. Only changes by one of them are kept. Empty means any author.
	 * - `watch`: `post_ids` and `term_ids`. Only posts on this watch list are kept,
	 *   on top of the site-wide watch list, which still applies.
	 * - `mine`: a user ID. Only changes to that user's posts are kept, see
	 *   {@see Digest::apply_my_content_filter()}. Zero or missing means any post.
	 *
	 * @since 1.1.0
	 *
	 * @param array<mixed> $scope The scope to normalize.
	 * @return array{post_types: string[]|null, authors: int[], watch: array{post_ids: int[], term_ids: int[]}|null, mine: int} The normalized scope.
	 */
	public static function normalize_scope( array $scope ): array {
		$post_types = null;
		if ( isset( $scope['post_types'] ) && is_array( $scope['post_types'] ) ) {
			$post_types = array_values( array_intersect( self::get_post_types(), array_filter( $scope['post_types'], 'is_string' ) ) );
		}

		$watch = null;
		if ( isset( $scope['watch'] ) && is_array( $scope['watch'] ) ) {
			$watch = [
				'post_ids' => self::to_ids( $scope['watch']['post_ids'] ?? [] ),
				'term_ids' => self::to_ids( $scope['watch']['term_ids'] ?? [] ),
			];
		}

		return [
			'post_types' => $post_types,
			'authors'    => self::to_ids( $scope['authors'] ?? [] ),
			'watch'      => $watch,
			'mine'       => isset( $scope['mine'] ) && is_numeric( $scope['mine'] ) ? max( 0, (int) $scope['mine'] ) : 0,
		];
	}

	/**
	 * Turn a list of IDs into sorted, unique positive integers.
	 *
	 * @since 1.1.0
	 *
	 * @param mixed $ids The IDs.
	 * @return int[] The IDs.
	 */
	private static function to_ids( $ids ): array {
		$clean = [];

		foreach ( (array) $ids as $id ) {
			if ( is_numeric( $id ) && (int) $id > 0 ) {
				$clean[] = (int) $id;
			}
		}

		$clean = array_values( array_unique( $clean ) );
		sort( $clean );

		return $clean;
	}

	/**
	 * Get the post types this digest queries.
	 *
	 * @since 1.1.0
	 *
	 * @return string[] Post type slugs. Empty when the scope leaves none.
	 */
	private function get_query_post_types(): array {
		return $this->scope['post_types'] ?? self::get_post_types();
	}

	/**
	 * Get digest changes
	 *
	 * The result is shared by every viewer. Pass it through
	 * {@see Digest::filter_for_user()} before showing it to a user.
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
	 *         @type string    $rendered      The rendered diff, as rows of a `table.diff`.
	 *         @type string    $diff_format   How `rendered` was made: 'blocks' for the
	 *                                        block diff, 'lines' for the line diff.
	 *         @type int[]     $authors       The IDs of authors of the changes.
	 *         @type int       $lines_added   Lines added across the content, title and excerpt.
	 *         @type int       $lines_removed Lines removed across the content, title and excerpt.
	 *                                        With a block diff, the content's lines are
	 *                                        the text lines the block diff shows.
	 *         @type array[]   $meta_changes  Term, featured image and custom field changes. See
	 *                                        {@see Meta_Changes::get_changes()}. Since 1.1.0.
	 *     }
	 * }
	 * @phpstan-return RevisionsDigestChanges
	 */
	public function get_changes(): array {
		// Cached payloads contain Text_Diff (and Text_Diff_Op_*) objects. Their
		// classes must be loaded before get_transient() unserializes them,
		// otherwise a cache hit yields __PHP_Incomplete_Class instances and
		// get_grouped_changes() fatals when reading the diff.
		if ( ! class_exists( 'Text_Diff', false ) ) {
			require_once ABSPATH . WPINC . '/wp-diff.php';
		}

		$cache_key = $this->get_cache_key();

		/**
		 * Filters how long, in seconds, a computed digest is cached.
		 *
		 * Return zero or a negative value to disable caching entirely.
		 *
		 * @param int    $ttl      Cache lifetime in seconds. Default one hour.
		 * @param string $period   The digest period.
		 * @param string $group_by The grouping method.
		 */
		$ttl = to_int( apply_filters( 'revisions_digest_cache_ttl', HOUR_IN_SECONDS, $this->period, $this->group_by ) );

		if ( $ttl > 0 ) {
			$cached = get_transient( $cache_key );
			if ( is_array( $cached ) ) {
				// Digests cached before 1.1.0 have no count stored with them.
				$omitted             = get_transient( $cache_key . '_omitted' );
				$this->omitted_count = max( 0, to_int( $omitted ) );

				return $this->normalize_changes( $cached );
			}
		}

		$changes = $this->compute_changes();

		if ( $ttl > 0 ) {
			set_transient( $cache_key . '_omitted', (int) $this->omitted_count, $ttl );
			set_transient( $cache_key, $changes, $ttl );
		}

		return $changes;
	}

	/**
	 * Get the number of changed posts left out of the digest.
	 *
	 * Each digest query returns at most {@see Digest::get_max_posts()} posts.
	 * This is how many more posts matched across those queries, counted for
	 * the whole site. It is an upper bound on the changes left out: a post
	 * can match more than one query, and not every matching post has a
	 * change to show.
	 *
	 * @since 1.1.0
	 *
	 * @return int Number of posts left out, or 0 when nothing was truncated.
	 */
	public function get_omitted_count(): int {
		if ( null === $this->omitted_count ) {
			$this->get_changes();
		}

		return (int) $this->omitted_count;
	}

	/**
	 * Get the maximum number of posts each digest query returns.
	 *
	 * @since 1.1.0
	 *
	 * @return int Maximum number of posts, between 1 and the ceiling.
	 */
	private function get_max_posts(): int {
		$ceiling = self::get_max_posts_ceiling();

		/**
		 * Filters the maximum number of posts each digest query returns.
		 *
		 * The limit applies separately to edited, added and removed posts.
		 * Posts past the limit are left out of the digest and counted by
		 * {@see Digest::get_omitted_count()}. Return -1 to use the ceiling
		 * set by the `revisions_digest_max_posts_ceiling` filter.
		 *
		 * @since 1.1.0
		 *
		 * @param int $max_posts Maximum number of posts per query. Default 100.
		 */
		$max_posts = apply_filters( 'revisions_digest_max_posts', 100 );
		$max_posts = is_numeric( $max_posts ) ? (int) $max_posts : 100;

		if ( -1 === $max_posts ) {
			return $ceiling;
		}

		return min( $ceiling, max( 1, $max_posts ) );
	}

	/**
	 * Get the most posts a digest query may return, whatever the limit is set to.
	 *
	 * Every post in the digest costs a revisions query and a diff, so this
	 * keeps a filter from making a digest unbounded.
	 *
	 * @since 1.1.0
	 *
	 * @return int Maximum number of posts per query, at least 1.
	 */
	public static function get_max_posts_ceiling(): int {
		/**
		 * Filters the most posts each digest query may return.
		 *
		 * The `revisions_digest_max_posts` limit is capped at this value, and
		 * a limit of -1 uses it.
		 *
		 * @since 1.1.0
		 *
		 * @param int $ceiling Maximum number of posts per query. Default 500.
		 */
		$ceiling = apply_filters( 'revisions_digest_max_posts_ceiling', 500 );

		return max( 1, is_numeric( $ceiling ) ? (int) $ceiling : 500 );
	}

	/**
	 * Run a digest query and record what it returned and how many posts it matched.
	 *
	 * @since 1.1.0
	 *
	 * @param string               $name Name the results are recorded under.
	 * @param array<string, mixed> $args WP_Query arguments.
	 * @return int[] The IDs of the posts found, filtered to the watch list.
	 */
	private function query_post_ids( string $name, array $args ): array {
		$args['fields']         = 'ids';
		$args['posts_per_page'] = $this->get_max_posts();

		$query = new WP_Query( array_merge( $args, $this->get_watch_query_args(), $this->get_my_content_query_args() ) );
		$ids   = array_values( array_filter( $query->posts, 'is_int' ) );

		$this->query_results[ $name ] = [
			'ids'   => $ids,
			'found' => (int) $query->found_posts,
		];

		return $this->apply_watch_filter( $ids );
	}

	/**
	 * Count the posts the digest queries matched but did not return.
	 *
	 * A post published in the period is usually also modified in it, so it
	 * matches both the edited and the added query. Those two are counted
	 * together, each post once, with one more query that only runs when
	 * either of them reached the limit.
	 *
	 * @since 1.1.0
	 *
	 * @param int $timeframe The Unix timestamp the digest starts at.
	 * @return int Number of posts left out.
	 */
	private function count_omitted( int $timeframe ): int {
		$empty   = [
			'ids'   => [],
			'found' => 0,
		];
		$updated = $this->query_results['updated'] ?? $empty;
		$added   = $this->query_results['added'] ?? $empty;
		$removed = $this->query_results['removed'] ?? $empty;

		// Trashed posts cannot match the other two queries.
		$omitted = max( 0, $removed['found'] - count( $removed['ids'] ) );

		if ( $updated['found'] <= count( $updated['ids'] ) && $added['found'] <= count( $added['ids'] ) ) {
			return $omitted;
		}

		$after = gmdate( 'Y-m-d H:i:s', $timeframe );
		$query = new WP_Query(
			array_merge(
				[
					'fields'         => 'ids',
					'posts_per_page' => 1,
					'post_type'      => $this->get_query_post_types(),
					'post_status'    => 'publish',
					'has_password'   => false,
					'date_query'     => [
						'relation' => 'OR',
						[
							'after'  => $after,
							'column' => 'post_modified_gmt',
						],
						[
							'after'  => $after,
							'column' => 'post_date_gmt',
						],
					],
				],
				$this->get_watch_query_args(),
				$this->get_my_content_query_args()
			)
		);

		$returned = count( array_unique( array_merge( $updated['ids'], $added['ids'] ) ) );

		return $omitted + max( 0, (int) $query->found_posts - $returned );
	}

	/**
	 * Build the transient cache key for this digest's parameters.
	 *
	 * The key incorporates the cache version so that {@see Digest::flush_cache()}
	 * invalidates every cached digest atomically.
	 *
	 * @return string Cache key.
	 */
	public function get_cache_key(): string {
		$parts = [
			'v'  => self::get_cache_version(),
			's'  => self::CACHE_SCHEMA,
			'p'  => $this->period,
			'g'  => $this->group_by,
			't'  => $this->custom_timeframe,
			'm'  => $this->get_max_posts(),
			'pt' => $this->get_query_post_types(),
			'w'  => $this->get_watch_config(),
		];

		// Unscoped digests keep the key they had before scopes existed.
		if ( [] !== $this->scope['authors'] ) {
			$parts['a'] = $this->scope['authors'];
		}
		if ( null !== $this->scope['watch'] ) {
			$parts['sw'] = $this->scope['watch'];
		}
		if ( $this->scope['mine'] > 0 ) {
			$parts['mn'] = $this->scope['mine'];
		}

		return 'revisions_digest_' . md5( (string) wp_json_encode( $parts ) );
	}

	/**
	 * Get the current cache version.
	 *
	 * @return int Cache version.
	 */
	private static function get_cache_version(): int {
		return to_int( get_option( self::CACHE_VERSION_OPTION, 1 ), 1 );
	}

	/**
	 * Invalidate all cached digests by bumping the cache version.
	 *
	 * Hooked to post mutation actions so digests refresh when content changes.
	 *
	 * @return void
	 */
	public static function flush_cache(): void {
		update_option( self::CACHE_VERSION_OPTION, self::get_cache_version() + 1 );
	}

	/**
	 * Limit digest changes to the posts a user is allowed to edit.
	 *
	 * Revisions are only readable by users who can edit the parent post, so a
	 * digest entry is held to the same `edit_post` check. Works on the flat
	 * list returned for post grouping and on the keyed groups returned for the
	 * other groupings; groups left empty are dropped.
	 *
	 * Only entries and the groups holding them are kept. The descriptions added
	 * by {@see Digest::get_grouped_changes()} are dropped, because they are
	 * written for a whole group and can name posts the user may not see.
	 *
	 * @since 1.0.0
	 *
	 * @param array<int|string, mixed> $changes Output of {@see Digest::get_changes()}.
	 * @param int|null                 $user_id User to check. Defaults to the current user.
	 * @return array<int|string, mixed> The changes the user may see, in the same shape.
	 */
	public static function filter_for_user( array $changes, ?int $user_id = null ): array {
		$user_id  = $user_id ?? get_current_user_id();
		$filtered = [];
		$is_list  = false;

		foreach ( $changes as $key => $change ) {
			if ( ! is_array( $change ) ) {
				continue;
			}

			if ( isset( $change['post_id'] ) ) {
				$is_list = true;
				$post_id = $change['post_id'];
				if ( is_numeric( $post_id ) && user_can( $user_id, 'edit_post', (int) $post_id ) ) {
					$filtered[ $key ] = $change;
				}
				continue;
			}

			$group = self::filter_for_user( $change, $user_id );
			if ( ! empty( $group ) ) {
				$filtered[ $key ] = $group;
			}
		}

		// Keep a flat list a list; grouped results stay keyed by group.
		return $is_list ? array_values( $filtered ) : $filtered;
	}

	/**
	 * Check and complete a digest change entry.
	 *
	 * Entries come back from transients and filters, so the fields every
	 * consumer reads are checked, and filled in when missing. Other fields
	 * are kept as they are.
	 *
	 * @since 1.1.0
	 *
	 * @param mixed $value The value to check.
	 * @return array|null The change entry, or null when the value has no post ID.
	 *
	 * @phpstan-return RevisionsDigestChange|null
	 */
	public static function normalize_change( $value ): ?array {
		if ( ! is_array( $value ) || ! is_numeric( $value['post_id'] ?? null ) ) {
			return null;
		}

		$authors = [];
		foreach ( (array) ( $value['authors'] ?? [] ) as $author ) {
			if ( is_numeric( $author ) ) {
				$authors[] = (int) $author;
			}
		}

		$change             = $value;
		$change['post_id']  = (int) $value['post_id'];
		$change['latest']   = ( $value['latest'] ?? null ) instanceof WP_Post ? $value['latest'] : null;
		$change['earliest'] = ( $value['earliest'] ?? null ) instanceof WP_Post ? $value['earliest'] : null;
		$change['diff']     = ( $value['diff'] ?? null ) instanceof Text_Diff ? $value['diff'] : null;
		$change['rendered'] = is_string( $value['rendered'] ?? null ) ? $value['rendered'] : '';
		$change['authors']  = $authors;

		/**
		 * Only the required fields are checked; optional ones are passed through.
		 *
		 * @var RevisionsDigestChange $change
		 */
		return $change;
	}

	/**
	 * Get the change entries of a digest result as a flat list.
	 *
	 * A flat result is returned as it is. The changes of a grouped result are
	 * listed group by group, without their group keys.
	 *
	 * @since 1.1.0
	 *
	 * @param array<int|string, mixed> $changes Output of {@see Digest::get_changes()} or {@see Digest::filter_for_user()}.
	 * @return array[] The change entries.
	 *
	 * @phpstan-return list<RevisionsDigestChange>
	 */
	public static function to_list( array $changes ): array {
		$list = [];

		foreach ( $changes as $value ) {
			$change = self::normalize_change( $value );
			if ( null !== $change ) {
				$list[] = $change;
				continue;
			}

			if ( ! is_array( $value ) ) {
				continue;
			}

			foreach ( $value as $grouped ) {
				$change = self::normalize_change( $grouped );
				if ( null !== $change ) {
					$list[] = $change;
				}
			}
		}

		return $list;
	}

	/**
	 * Check a digest result read back from the cache.
	 *
	 * @since 1.1.0
	 *
	 * @param array<mixed> $changes The cached result.
	 * @return array[] The result, flat when grouped by post and keyed by group otherwise.
	 *
	 * @phpstan-return RevisionsDigestChanges
	 */
	private function normalize_changes( array $changes ): array {
		if ( self::GROUP_BY_POST === $this->group_by ) {
			return self::to_list( $changes );
		}

		$grouped = [];
		foreach ( $changes as $key => $group ) {
			$list = is_array( $group ) ? self::to_list( $group ) : [];
			if ( [] !== $list ) {
				$grouped[ $key ] = $list;
			}
		}

		return $grouped;
	}

	/**
	 * Compute the (uncached) digest changes.
	 *
	 * @return array[] See {@see Digest::get_changes()} for the shape.
	 * @phpstan-return RevisionsDigestChanges
	 */
	private function compute_changes(): array {
		$this->query_results = [];

		// WP_Query reads an empty post type list as "post", so stop here instead.
		if ( [] === $this->get_query_post_types() ) {
			$this->omitted_count = 0;

			return $this->group_changes( [] );
		}

		$timeframe = $this->get_timeframe();
		$modified  = $this->get_updated_posts( $timeframe );
		$changes   = [];

		foreach ( $modified as $modified_post_id ) {
			$revisions = $this->get_post_revisions( $modified_post_id, $timeframe );
			if ( empty( $revisions ) ) {
				continue;
			}

			if ( ! class_exists( 'WP_Text_Diff_Renderer_Table', false ) ) {
				require_once ABSPATH . WPINC . '/wp-diff.php';
			}

			// The earliest revision is the "before" side of the diff, so its
			// author's change is not shown. That holds even when it falls in the period.
			$authors = array_values( array_unique( to_int_list( wp_list_pluck( array_slice( $revisions, 0, -1 ), 'post_author' ) ) ) );
			$bounds  = $this->get_bound_revisions( $revisions );
			$diff    = $this->get_diff( $bounds['latest'], $bounds['earliest'] );

			$renderer      = new WP_Text_Diff_Renderer_Table(
				[
					'show_split_view'        => false,
					'leading_context_lines'  => 1,
					'trailing_context_lines' => 1,
				]
			);
			$rendered      = null;
			$diff_format   = 'lines';
			$content_diffs = [ $diff ];

			if ( Block_Diff::is_enabled( $modified_post_id ) ) {
				$block_diff = Block_Diff::build( $bounds['earliest']->post_content, $bounds['latest']->post_content );

				// No block changed but the raw content did, eg. whitespace inside
				// a block's markup: the line diff shows what that was.
				if ( null !== $block_diff && '' !== $block_diff['rendered'] ) {
					$rendered      = $block_diff['rendered'];
					$diff_format   = 'blocks';
					$content_diffs = $block_diff['text_diffs'];
				}
			}

			// The line diff also covers content without blocks and posts with
			// too many blocks to pair.
			if ( null === $rendered ) {
				$rendered = $this->render_diff( $diff, $renderer );
			}

			$title_diff       = $this->get_field_diff( $bounds['latest'], $bounds['earliest'], 'post_title' );
			$excerpt_diff     = $this->get_field_diff( $bounds['latest'], $bounds['earliest'], 'post_excerpt' );
			$title_rendered   = $title_diff ? $this->render_diff( $title_diff, $renderer ) : '';
			$excerpt_rendered = $excerpt_diff ? $this->render_diff( $excerpt_diff, $renderer ) : '';

			// Count the lines shown, so the counts agree with the diff: the
			// text lines of a block diff, or the raw lines of a line diff.
			$line_counts = $this->get_line_counts( $title_diff, $excerpt_diff, ...$content_diffs );

			$data = [
				'post_id'          => $modified_post_id,
				'type'             => 'modified',
				'latest'           => $bounds['latest'],
				'earliest'         => $bounds['earliest'],
				'diff'             => $diff,
				'rendered'         => $rendered,
				'diff_format'      => $diff_format,
				'title_rendered'   => $title_rendered,
				'excerpt_rendered' => $excerpt_rendered,
				'authors'          => $authors,
				'lines_added'      => $line_counts['added'],
				'lines_removed'    => $line_counts['removed'],
				'meta_changes'     => Meta_Changes::get_changes( $bounds['earliest'], $bounds['latest'] ),
			];

			$changes[] = $data;
		}

		$seen = wp_list_pluck( $changes, 'post_id' );

		// Posts published in this period that aren't already shown as edits.
		foreach ( $this->get_added_posts( $timeframe ) as $added_id ) {
			if ( in_array( $added_id, $seen, true ) ) {
				continue;
			}
			$changes[] = $this->build_simple_change( $added_id, 'added' );
			$seen[]    = $added_id;
		}

		// Posts trashed in this period.
		foreach ( $this->get_removed_posts( $timeframe ) as $removed_id ) {
			if ( in_array( $removed_id, $seen, true ) ) {
				continue;
			}
			$changes[] = $this->build_simple_change( $removed_id, 'removed' );
			$seen[]    = $removed_id;
		}

		$changes = $this->apply_author_filter( $changes );
		$changes = $this->apply_my_content_filter( $changes );

		// Most recently changed content first, whatever the type of change.
		// Changes made at the same moment fall back to the newest post ID, so
		// the order does not depend on the sort being stable.
		usort(
			$changes,
			static function ( array $a, array $b ): int {
				$by_date = strcmp( self::get_change_modified( $b ), self::get_change_modified( $a ) );

				return 0 !== $by_date ? $by_date : $b['post_id'] <=> $a['post_id'];
			}
		);

		$this->omitted_count = $this->count_omitted( $timeframe );

		return $this->group_changes( $changes );
	}

	/**
	 * Get the query arguments that limit a digest query to one user's posts.
	 *
	 * Uses WP_Query's `author` argument, which plugins that add co-authors
	 * commonly extend, so their posts count as the user's too.
	 *
	 * @since 1.1.0
	 *
	 * @return array<string, mixed> WP_Query arguments, empty when the scope has no `mine` user.
	 */
	private function get_my_content_query_args(): array {
		$user_id = $this->scope['mine'];

		if ( $user_id <= 0 ) {
			return [];
		}

		/**
		 * Filters the query arguments that find a user's posts for "my content".
		 *
		 * Use it to decide what counts as a user's content, for example posts
		 * a custom authorship plugin credits to them.
		 *
		 * @since 1.1.0
		 *
		 * @param array<string, mixed> $args    WP_Query arguments. Default `[ 'author' => $user_id ]`.
		 * @param int                  $user_id The user whose content the digest is limited to.
		 */
		$args = apply_filters( 'revisions_digest_my_content_query_args', [ 'author' => $user_id ], $user_id );

		if ( ! is_array( $args ) ) {
			return [ 'author' => $user_id ];
		}

		$clean = [];
		foreach ( $args as $key => $value ) {
			if ( is_string( $key ) ) {
				$clean[ $key ] = $value;
			}
		}

		return $clean;
	}

	/**
	 * Keep only the changes other people made to the scope's user's posts.
	 *
	 * - An edit is kept when at least one user credited with it is someone else.
	 *   A revision saved with no logged-in user (cron, WP-CLI without --user)
	 *   is credited to user 0, which counts as someone else.
	 * - A newly published post is kept when someone else published it, eg. an
	 *   editor publishing a post written for the user. When the user published
	 *   it, or no user did (a scheduled post), it is left out.
	 * - A trashed post is kept unless the user trashed it. When nobody is
	 *   recorded, as for posts trashed before 1.1.0, it is kept, because losing
	 *   a post is worth hearing about.
	 *
	 * @since 1.1.0
	 *
	 * @param array<int, array<mixed>> $changes Flat list of changes, already limited to the user's posts.
	 * @return array<int, array<mixed>> The matching changes.
	 *
	 * @phpstan-param list<RevisionsDigestChange> $changes
	 * @phpstan-return list<RevisionsDigestChange>
	 */
	private function apply_my_content_filter( array $changes ): array {
		$user_id = $this->scope['mine'];

		if ( $user_id <= 0 ) {
			return $changes;
		}

		return array_values(
			array_filter(
				$changes,
				static function ( array $change ) use ( $user_id ): bool {
					$type    = $change['type'] ?? 'modified';
					$authors = array_map( 'intval', $change['authors'] );
					$post_id = $change['post_id'];

					if ( 'removed' === $type ) {
						$include = ! metadata_exists( 'post', $post_id, self::TRASHED_BY_META )
							|| to_int( get_post_meta( $post_id, self::TRASHED_BY_META, true ) ) !== $user_id;
					} elseif ( 'added' === $type ) {
						$publisher = to_int( get_post_meta( $post_id, self::PUBLISHED_BY_META, true ) );
						$include   = $publisher > 0 && $publisher !== $user_id;
					} else {
						$include = [] !== array_diff( $authors, [ $user_id ] );
					}

					/**
					 * Filters whether a change belongs in a user's "my content" digest.
					 *
					 * @since 1.1.0
					 *
					 * @param bool         $include Whether the change is included.
					 * @param array<mixed> $change  The change entry.
					 * @param int          $user_id The user whose content the digest is limited to.
					 */
					return (bool) apply_filters( 'revisions_digest_my_content_change', $include, $change, $user_id );
				}
			)
		);
	}

	/**
	 * Keep only the changes made by one of the scope's authors.
	 *
	 * A modified post matches when any of the authors credited with the change
	 * is in the scope; an added or removed post when its author is.
	 *
	 * @since 1.1.0
	 *
	 * @param array<int, array<mixed>> $changes Flat list of changes.
	 * @return array<int, array<mixed>> The matching changes.
	 *
	 * @phpstan-param list<RevisionsDigestChange> $changes
	 * @phpstan-return list<RevisionsDigestChange>
	 */
	private function apply_author_filter( array $changes ): array {
		$authors = $this->scope['authors'];

		if ( [] === $authors ) {
			return $changes;
		}

		return array_values(
			array_filter(
				$changes,
				static function ( array $change ) use ( $authors ): bool {
					return [] !== array_intersect( array_map( 'intval', $change['authors'] ), $authors );
				}
			)
		);
	}

	/**
	 * Get the GMT date of a change, used for ordering.
	 *
	 * The modified date, or the publication date for an added post, so the
	 * order matches the time each entry shows.
	 *
	 * @since 1.1.0
	 *
	 * @param array<mixed> $change A change entry.
	 * @return string MySQL datetime, or an empty string when unknown.
	 */
	private static function get_change_modified( array $change ): string {
		$latest = $change['latest'] ?? null;
		$field  = self::get_change_date_field( $change ) . '_gmt';

		return $latest instanceof WP_Post ? to_string( $latest->$field ) : '';
	}

	/**
	 * Build a change entry for an added or removed post.
	 *
	 * These carry no diff; consumers key off the `type` field.
	 *
	 * @param int    $post_id The post ID.
	 * @param string $type    Either 'added' or 'removed'.
	 * @return array A change entry shaped like the modified entries.
	 * @phpstan-param 'added'|'removed' $type
	 * @phpstan-return RevisionsDigestChange
	 */
	private function build_simple_change( int $post_id, string $type ): array {
		$post = get_post( $post_id );
		$post = $post instanceof WP_Post ? $post : null;

		return [
			'post_id'          => $post_id,
			'type'             => $type,
			'latest'           => $post,
			'earliest'         => null,
			'diff'             => null,
			'rendered'         => '',
			'diff_format'      => 'lines',
			'title_rendered'   => '',
			'excerpt_rendered' => '',
			'authors'          => $post ? [ (int) $post->post_author ] : [],
			'lines_added'      => 0,
			'lines_removed'    => 0,
		];
	}

	/**
	 * Resolve author IDs to display names.
	 *
	 * IDs that do not belong to a user are left out: 0 for a revision saved by
	 * cron or WP-CLI, or the ID of a since deleted user.
	 *
	 * @since 1.1.0
	 *
	 * @param array<int|string, mixed> $author_ids User IDs, as stored in a change's `authors`.
	 * @return array<int, string> Display names keyed by user ID, in the order given.
	 */
	public static function get_author_names( array $author_ids ): array {
		$names = [];

		foreach ( $author_ids as $author_id ) {
			$author_id = is_numeric( $author_id ) ? (int) $author_id : 0;
			$user      = $author_id > 0 ? get_userdata( $author_id ) : false;

			if ( $user ) {
				$names[ $author_id ] = $user->display_name;
			}
		}

		return $names;
	}

	/**
	 * Get grouped changes with intelligent descriptions
	 *
	 * @return array Grouped changes with descriptions.
	 * @phpstan-return RevisionsDigestDescribedChanges
	 */
	public function get_grouped_changes(): array {
		$changes = $this->get_changes();
		return $this->add_intelligent_descriptions( $changes );
	}

	/**
	 * Get timeframe timestamp based on period
	 *
	 * @return int Timestamp.
	 */
	private function get_timeframe(): int {
		if ( null !== $this->custom_timeframe ) {
			return $this->custom_timeframe;
		}

		switch ( $this->period ) {
			case self::PERIOD_DAY:
				return strtotime( '-1 day' );
			case self::PERIOD_MONTH:
				return strtotime( '-1 month' );
			case self::PERIOD_WEEK:
			default:
				return strtotime( '-1 week' );
		}
	}

	/**
	 * Get updated posts
	 *
	 * @param int $timeframe Fetch posts which have been modified since this timestamp.
	 * @return int[] Array of post IDs.
	 */
	private function get_updated_posts( int $timeframe ): array {
		// Fetch IDs of the posts most recently modified within the time period.
		return $this->query_post_ids(
			'updated',
			[
				'post_type'    => $this->get_query_post_types(),
				'post_status'  => 'publish',
				'has_password' => false,
				'orderby'      => [
					'modified' => 'DESC',
					'ID'       => 'DESC',
				],
				'date_query'   => [
					'after'  => gmdate( 'Y-m-d H:i:s', $timeframe ),
					'column' => 'post_modified_gmt',
				],
			]
		);
	}

	/**
	 * Get posts first published within the timeframe.
	 *
	 * @param int $timeframe Only posts published after this timestamp.
	 * @return int[] Array of post IDs.
	 */
	private function get_added_posts( int $timeframe ): array {
		return $this->query_post_ids(
			'added',
			[
				'post_type'    => $this->get_query_post_types(),
				'post_status'  => 'publish',
				'has_password' => false,
				'orderby'      => [
					'date' => 'DESC',
					'ID'   => 'DESC',
				],
				'date_query'   => [
					'after'  => gmdate( 'Y-m-d H:i:s', $timeframe ),
					'column' => 'post_date_gmt',
				],
			]
		);
	}

	/**
	 * Get posts trashed within the timeframe.
	 *
	 * Only posts that were published when they were trashed count: a trashed
	 * draft or private post was never public, so its title is not reported.
	 *
	 * @param int $timeframe Only posts trashed after this timestamp.
	 * @return int[] Array of post IDs.
	 */
	private function get_removed_posts( int $timeframe ): array {
		return $this->query_post_ids(
			'removed',
			[
				'post_type'    => $this->get_query_post_types(),
				'post_status'  => 'trash',
				'has_password' => false,
				'meta_key'     => '_wp_trash_meta_status', // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key
				'meta_value'   => 'publish', // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_value
				'orderby'      => [
					'modified' => 'DESC',
					'ID'       => 'DESC',
				],
				'date_query'   => [
					'after'  => gmdate( 'Y-m-d H:i:s', $timeframe ),
					'column' => 'post_modified_gmt',
				],
			]
		);
	}

	/**
	 * Get the post types included in the digest.
	 *
	 * @return string[] Array of post type slugs.
	 */
	public static function get_post_types(): array {
		/**
		 * Filters the post types included in the revisions digest.
		 *
		 * @param string[] $post_types Array of post type slugs. Default: array( 'page' ).
		 */
		$post_types = apply_filters(
			'revisions_digest_post_types',
			get_option( 'revisions_digest_post_types', [ 'page' ] )
		);

		// A filter may return a single slug. WP_Query treats an empty list as
		// "post", so fall back to the default when nothing usable is left.
		$post_types = array_values( array_filter( to_string_list( $post_types ) ) );

		return $post_types ? $post_types : [ 'page' ];
	}

	/**
	 * Apply the configured watch lists to a list of post IDs.
	 *
	 * The site-wide watch list applies first, then the scope's own, so a scope
	 * can only narrow the site-wide list.
	 *
	 * @since 1.1.0 Also applies the scope's watch list.
	 *
	 * @param int[] $ids Candidate post IDs.
	 * @return int[] The IDs, filtered to the watch lists that are set.
	 */
	private function apply_watch_filter( array $ids ): array {
		$ids = self::filter_by_watch_list( $ids, $this->get_watch_config() );

		if ( null !== $this->scope['watch'] ) {
			$ids = self::filter_by_watch_list( $ids, $this->scope['watch'] );
		}

		return $ids;
	}

	/**
	 * Keep the post IDs on a watch list.
	 *
	 * @since 1.1.0
	 *
	 * @param int[]                                   $ids   Candidate post IDs.
	 * @param array{post_ids: int[], term_ids: int[]} $watch Watched post and term IDs.
	 * @return int[] The IDs, filtered to the watch list when it is not empty.
	 */
	private static function filter_by_watch_list( array $ids, array $watch ): array {
		if ( empty( $watch['post_ids'] ) && empty( $watch['term_ids'] ) ) {
			return $ids;
		}

		// A watch list is configured: keep only posts that are explicitly
		// watched or that belong to a watched term.
		return array_values(
			array_filter(
				$ids,
				static function ( $post_id ) use ( $watch ) {
					if ( in_array( $post_id, $watch['post_ids'], true ) ) {
						return true;
					}

					foreach ( $watch['term_ids'] as $term_id ) {
						$term = get_term( $term_id );
						if ( ! $term instanceof \WP_Term ) {
							continue;
						}

						if ( true === is_object_in_term( $post_id, $term->taxonomy, $term_id ) ) {
							return true;
						}
					}

					return false;
				}
			)
		);
	}

	/**
	 * Get the query arguments that limit a digest query to the watch list.
	 *
	 * Applying the watch list in the query, not only afterwards, means the
	 * query limit and the omitted count are about watched content.
	 *
	 * A scope's watch list applies on top of the site-wide one: when both are
	 * set, the query is limited to the posts on both.
	 *
	 * @since 1.1.0
	 * @since 1.1.0 Also applies the scope's watch list.
	 *
	 * @return array<string, mixed> WP_Query arguments, empty when nothing is watched.
	 */
	private function get_watch_query_args(): array {
		$site  = $this->get_watch_config();
		$scope = $this->scope['watch'] ?? [
			'post_ids' => [],
			'term_ids' => [],
		];

		$site_set  = ! empty( $site['post_ids'] ) || ! empty( $site['term_ids'] );
		$scope_set = ! empty( $scope['post_ids'] ) || ! empty( $scope['term_ids'] );

		if ( $site_set && $scope_set ) {
			$both = array_values( array_intersect( self::get_watched_post_ids( $site ), self::get_watched_post_ids( $scope ) ) );

			return [ 'post__in' => $both ? $both : [ 0 ] ];
		}

		return self::watch_list_query_args( $scope_set ? $scope : $site );
	}

	/**
	 * Get the IDs of the posts on a watch list, including the posts in its terms.
	 *
	 * @since 1.1.0
	 *
	 * @param array{post_ids: int[], term_ids: int[]} $watch Watched post and term IDs.
	 * @return int[] The post IDs.
	 */
	private static function get_watched_post_ids( array $watch ): array {
		$post_ids = $watch['post_ids'];

		foreach ( $watch['term_ids'] as $term_id ) {
			$term = get_term( $term_id );
			if ( ! $term instanceof \WP_Term ) {
				continue;
			}

			$in_term = get_objects_in_term( $term->term_id, $term->taxonomy );
			if ( is_array( $in_term ) ) {
				$post_ids = array_merge( $post_ids, array_map( 'intval', $in_term ) );
			}
		}

		return array_values( array_unique( $post_ids ) );
	}

	/**
	 * Get the query arguments that limit a digest query to one watch list.
	 *
	 * @since 1.1.0
	 *
	 * @param array{post_ids: int[], term_ids: int[]} $watch Watched post and term IDs.
	 * @return array<string, mixed> WP_Query arguments, empty when nothing is watched.
	 */
	private static function watch_list_query_args( array $watch ): array {
		if ( empty( $watch['post_ids'] ) && empty( $watch['term_ids'] ) ) {
			return [];
		}

		// Group the watched terms by taxonomy, skipping any that no longer exist.
		$terms = [];
		foreach ( $watch['term_ids'] as $term_id ) {
			$term = get_term( $term_id );
			if ( $term instanceof \WP_Term ) {
				$terms[ $term->taxonomy ][] = $term->term_id;
			}
		}

		if ( empty( $watch['post_ids'] ) ) {
			if ( empty( $terms ) ) {
				// Only missing terms are watched, so nothing can match.
				return [ 'post__in' => [ 0 ] ];
			}

			$tax_query = [ 'relation' => 'OR' ];
			foreach ( $terms as $taxonomy => $term_ids ) {
				$tax_query[] = [
					'taxonomy'         => $taxonomy,
					'field'            => 'term_id',
					'terms'            => $term_ids,
					'include_children' => false,
				];
			}

			return [ 'tax_query' => $tax_query ]; // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_tax_query
		}

		// WP_Query cannot match "one of these posts OR in one of these terms",
		// so resolve the watched terms to post IDs and match on IDs alone.
		$post_ids = $watch['post_ids'];
		foreach ( $terms as $taxonomy => $term_ids ) {
			$in_terms = get_objects_in_term( $term_ids, $taxonomy );
			if ( is_array( $in_terms ) ) {
				$post_ids = array_merge( $post_ids, array_map( 'intval', $in_terms ) );
			}
		}

		return [ 'post__in' => array_values( array_unique( $post_ids ) ) ];
	}

	/**
	 * Get the configured watch list.
	 *
	 * Returns watched post and term IDs from the `revisions_digest_watch`
	 * option, run through the `revisions_digest_watch` filter. An empty list
	 * (the default) means every modified post is included.
	 *
	 * @return array{post_ids: int[], term_ids: int[]} Watch configuration.
	 */
	private function get_watch_config(): array {
		$default = [
			'post_ids' => [],
			'term_ids' => [],
		];

		$watch = get_option( 'revisions_digest_watch', $default );

		/**
		 * Filters the revisions digest watch list.
		 *
		 * @param array{post_ids: int[], term_ids: int[]} $watch Watched post and term IDs.
		 */
		$watch = apply_filters( 'revisions_digest_watch', is_array( $watch ) ? $watch : $default );

		return [
			'post_ids' => to_int_list( is_array( $watch ) ? ( $watch['post_ids'] ?? [] ) : [] ),
			'term_ids' => to_int_list( is_array( $watch ) ? ( $watch['term_ids'] ?? [] ) : [] ),
		];
	}

	/**
	 * Get post revisions
	 *
	 * Returns the revisions saved within the timeframe plus the one before
	 * them to diff against, newest first. Autosaves are skipped because they
	 * hold edits that were never saved to the post, and revisions from before
	 * the post became public are never used.
	 *
	 * @param int $post_id   A post ID.
	 * @param int $timeframe Fetch revisions since this timestamp.
	 * @return WP_Post[] Array of post revisions.
	 */
	private function get_post_revisions( int $post_id, int $timeframe ): array {
		$earliest = gmdate( 'Y-m-d H:i:s', $timeframe );
		$floor    = self::get_public_revision_floor( $post_id );

		// Left public view and not seen coming back: nothing is known to be public.
		if ( null !== $floor && $floor < 0 ) {
			return [];
		}

		$published = null === $floor ? self::get_publish_date( $post_id ) : null;
		// Revision meta (eg. term snapshots) is loaded only for the revisions compared.
		$revisions     = wp_get_post_revisions( $post_id, [ 'update_post_meta_cache' => false ] );
		$use_revisions = [];

		foreach ( $revisions as $revision ) {
			if ( ! $revision instanceof WP_Post || wp_is_post_autosave( $revision ) ) {
				continue;
			}

			// Saved before the post became public.
			if ( null !== $floor && $revision->ID < $floor ) {
				continue;
			}

			$use_revisions[] = $revision;

			// this allows the first revision before the date range to also be included.
			if ( $revision->post_modified_gmt < $earliest ) {
				break;
			}

			// Nothing was recorded for this post, so go by its publish date: the
			// newest revision from then or before is what went public.
			if ( null !== $published && $revision->post_modified_gmt <= $published ) {
				break;
			}
		}

		if ( count( $use_revisions ) < 2 ) {
			return [];
		}

		return $use_revisions;
	}

	/**
	 * Get the lowest revision ID that may be diffed for a post.
	 *
	 * @since 1.0.0
	 *
	 * @param int $post_id A post ID.
	 * @return int|null The revision ID floor, or null when nothing is recorded,
	 *                  as for a post published before the plugin was active.
	 */
	private static function get_public_revision_floor( int $post_id ): ?int {
		$floor = get_post_meta( $post_id, self::PUBLIC_REVISION_META, true );

		return is_numeric( $floor ) ? (int) $floor : null;
	}

	/**
	 * Get a post's publish date in GMT.
	 *
	 * @since 1.0.0
	 *
	 * @param int $post_id A post ID.
	 * @return string|null MySQL datetime, or null when the post does not exist.
	 */
	private static function get_publish_date( int $post_id ): ?string {
		$post = get_post( $post_id );

		return $post instanceof WP_Post ? $post->post_date_gmt : null;
	}

	/**
	 * Get the ID of the newest saved revision of a post.
	 *
	 * Goes by ID rather than date, which is site-local and can be off around a
	 * timezone or clock change. Every revision counts whatever it is named,
	 * since names changed in WordPress 3.6; only autosaves are left out.
	 *
	 * @since 1.0.0
	 *
	 * @param int $post_id A post ID.
	 * @return int The revision ID, or 0 when the post has no revisions.
	 */
	private static function get_newest_revision_id( int $post_id ): int {
		/**
		 * WordPress database abstraction object.
		 *
		 * @var \wpdb $wpdb
		 */
		global $wpdb;

		// Queried directly so no query filter can hide revisions and lower the
		// floor. Uncached because it only runs when a floor is being set.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$newest = $wpdb->get_var(
			// The table name is interpolated because the %i placeholder needs
			// WordPress 6.2 and the plugin supports 6.0.
			$wpdb->prepare(
				"SELECT MAX(ID) FROM {$wpdb->posts} WHERE post_parent = %d AND post_type = 'revision' AND post_status = 'inherit' AND post_name NOT LIKE %s",
				$post_id,
				'%' . $wpdb->esc_like( $post_id . '-autosave' ) . '%'
			)
		);

		return (int) $newest;
	}

	/**
	 * Work out the revision floor for a post that is public right now.
	 *
	 * The newest revision is the floor when it holds what is public. When it
	 * differs from the post it predates what is public, and the floor sits
	 * above it.
	 *
	 * @since 1.0.0
	 *
	 * @param WP_Post $post The post.
	 * @return int The revision ID floor.
	 */
	private static function get_fresh_revision_floor( WP_Post $post ): int {
		$newest_id = self::get_newest_revision_id( $post->ID );
		if ( 0 === $newest_id ) {
			return 0;
		}

		$newest = get_post( $newest_id );

		return $newest instanceof WP_Post && self::revision_matches_post( $newest, $post ) ? $newest_id : $newest_id + 1;
	}

	/**
	 * Store a post's public revision floor.
	 *
	 * Cached digests were built against the old value, so a change drops them.
	 *
	 * @since 1.0.0
	 *
	 * @param int $post_id A post ID.
	 * @param int $floor   The revision ID floor, or {@see Digest::NOT_PUBLIC}.
	 * @return void
	 */
	private static function set_public_revision_floor( int $post_id, int $floor ): void {
		if ( self::get_public_revision_floor( $post_id ) === $floor ) {
			return;
		}

		update_post_meta( $post_id, self::PUBLIC_REVISION_META, $floor );
		self::flush_cache();
	}

	/**
	 * Record who published a post, for "my content".
	 *
	 * Revisions credit whoever saved them, but an editor publishing a post
	 * written by someone else saves no revision of their own when the content
	 * does not change, so the publisher is kept here.
	 *
	 * The arguments are checked rather than typed because other code fires
	 * transition_post_status too, not always with what core passes.
	 *
	 * @since 1.1.0
	 *
	 * @param mixed $new_status The new post status.
	 * @param mixed $old_status The old post status.
	 * @param mixed $post       The post.
	 * @return void
	 */
	public static function record_publisher( $new_status, $old_status, $post ): void {
		if ( 'publish' !== $new_status || 'publish' === $old_status || ! $post instanceof WP_Post ) {
			return;
		}

		if ( ! in_array( $post->post_type, self::get_post_types(), true ) ) {
			return;
		}

		update_post_meta( $post->ID, self::PUBLISHED_BY_META, get_current_user_id() );
	}

	/**
	 * Record who trashed a post, for "my content".
	 *
	 * @since 1.1.0
	 *
	 * @param mixed $post_id The post ID.
	 * @return void
	 */
	public static function record_trasher( $post_id ): void {
		$post = is_numeric( $post_id ) ? get_post( (int) $post_id ) : null;
		if ( ! $post instanceof WP_Post || ! in_array( $post->post_type, self::get_post_types(), true ) ) {
			return;
		}

		update_post_meta( $post->ID, self::TRASHED_BY_META, get_current_user_id() );
		self::flush_cache();
	}

	/**
	 * Forget who trashed a post once it is restored.
	 *
	 * @since 1.1.0
	 *
	 * @param mixed $post_id The post ID.
	 * @return void
	 */
	public static function forget_trasher( $post_id ): void {
		if ( is_numeric( $post_id ) ) {
			delete_post_meta( (int) $post_id, self::TRASHED_BY_META );
		}
	}

	/**
	 * Save the published state of a post as a revision before its first edit.
	 *
	 * WordPress writes no revision when a post is created already published,
	 * as WP-CLI, the REST API and importers do, so the first edit would leave
	 * a single revision with nothing to diff against and be missing from the
	 * digest. Runs on pre_post_update, while the post, its terms and its meta
	 * still hold the published state, so revisioned meta copied onto the
	 * baseline matches its content.
	 *
	 * The arguments are checked rather than typed because other code fires
	 * pre_post_update too, not always with what core passes.
	 *
	 * @since 1.1.0
	 *
	 * @param mixed $post_id The post ID.
	 * @param mixed $data    The slashed post data about to be saved.
	 * @return void
	 */
	public static function save_baseline_revision( $post_id, $data ): void {
		$post_before = is_numeric( $post_id ) ? get_post( (int) $post_id ) : null;
		if ( ! $post_before instanceof WP_Post || ! is_array( $data ) ) {
			return;
		}

		if ( 'publish' !== $post_before->post_status || '' !== $post_before->post_password ) {
			return;
		}

		if ( ! in_array( $post_before->post_type, self::get_post_types(), true ) || ! wp_revisions_enabled( $post_before ) ) {
			return;
		}

		if ( self::NOT_PUBLIC === self::get_public_revision_floor( $post_before->ID ) ) {
			return;
		}

		// Core saves no revision for this update either, so neither is needed.
		$fields = [];
		foreach ( [ 'post_title', 'post_content', 'post_excerpt' ] as $field ) {
			$fields[ $field ] = isset( $data[ $field ] ) && is_string( $data[ $field ] ) ? wp_unslash( $data[ $field ] ) : $post_before->$field;
		}
		if ( self::revision_matches_post( $post_before, new WP_Post( (object) array_merge( $post_before->to_array(), $fields ) ) ) ) {
			return;
		}

		if ( self::get_newest_revision_id( $post_before->ID ) > 0 ) {
			return;
		}

		// Credit the baseline to whoever wrote the post, not the current editor.
		$author     = (int) $post_before->post_author;
		$parent     = $post_before->ID;
		$set_author = static function ( $data ) use ( $author, $parent ) {
			if ( is_array( $data ) && 'revision' === ( $data['post_type'] ?? '' ) && isset( $data['post_parent'] ) && is_numeric( $data['post_parent'] ) && $parent === (int) $data['post_parent'] ) {
				$data['post_author'] = $author;
			}

			return $data;
		};

		add_filter( 'wp_insert_post_data', $set_author );
		_wp_put_post_revision( $post_before );
		remove_filter( 'wp_insert_post_data', $set_author );
	}

	/**
	 * Follow a post into and out of the published state.
	 *
	 * Leaving it marks the post as not public, so nothing stale is trusted
	 * however the post comes back. Entering it sets the floor above every
	 * revision saved so far, all of which predate publication; this runs
	 * before the revision for the save itself is written.
	 * {@see Digest::track_public_state()} then lowers it by one when the newest
	 * of those revisions is what went public.
	 *
	 * The arguments are checked rather than typed because plugins call
	 * wp_transition_post_status() with all sorts of values.
	 *
	 * @since 1.0.0
	 *
	 * @param mixed $new_status The new post status.
	 * @param mixed $old_status The previous post status.
	 * @param mixed $post       The post.
	 * @return void
	 */
	public static function track_status_change( $new_status, $old_status, $post ): void {
		if ( ! $post instanceof WP_Post || ! is_string( $new_status ) || ! is_string( $old_status ) ) {
			return;
		}

		if ( $new_status === $old_status || ! post_type_supports( $post->post_type, 'revisions' ) ) {
			return;
		}

		if ( 'publish' === $old_status ) {
			self::set_public_revision_floor( $post->ID, self::NOT_PUBLIC );
			return;
		}

		if ( 'publish' !== $new_status ) {
			return;
		}

		if ( '' !== $post->post_password ) {
			self::set_public_revision_floor( $post->ID, self::NOT_PUBLIC );
			return;
		}

		$newest_id = self::get_newest_revision_id( $post->ID );
		self::set_public_revision_floor( $post->ID, $newest_id > 0 ? $newest_id + 1 : 0 );

		self::$just_published[ $post->ID ] = true;
	}

	/**
	 * Settle the revision floor once a save has finished.
	 *
	 * Runs after the revision for the save has been written, and covers what
	 * {@see Digest::track_status_change()} cannot see:
	 *
	 * - A password being added, which marks the post as not public.
	 * - A post that is public while marked as not public, or whose password
	 *   was just removed. It gets a fresh floor at its current content.
	 * - A post published without its content changing. No revision is written
	 *   for that save, so the newest earlier revision is what went public and
	 *   the floor drops to include it.
	 *
	 * An ordinary save of a public post changes nothing and looks up no
	 * revisions.
	 *
	 * The arguments are checked rather than typed because other code fires
	 * wp_after_insert_post too, not always with what core passes.
	 *
	 * @since 1.0.0
	 *
	 * @param mixed $post_id     The post ID. The ID of `$post` is used.
	 * @param mixed $post        The post after the save.
	 * @param mixed $update      Whether an existing post was updated.
	 * @param mixed $post_before The post before the save, when known.
	 * @return void
	 */
	public static function track_public_state( $post_id, $post, $update = false, $post_before = null ): void {
		if ( ! $post instanceof WP_Post ) {
			return;
		}

		$post_id        = $post->ID;
		$just_published = isset( self::$just_published[ $post_id ] );
		unset( self::$just_published[ $post_id ] );

		if ( 'publish' !== $post->post_status || ! post_type_supports( $post->post_type, 'revisions' ) ) {
			return;
		}

		if ( '' !== $post->post_password ) {
			self::set_public_revision_floor( $post_id, self::NOT_PUBLIC );
			return;
		}

		$floor            = self::get_public_revision_floor( $post_id );
		$password_removed = $post_before instanceof WP_Post && 'publish' === $post_before->post_status && '' !== $post_before->post_password;

		if ( self::NOT_PUBLIC === $floor || $password_removed ) {
			self::set_public_revision_floor( $post_id, self::get_fresh_revision_floor( $post ) );
			return;
		}

		// The floor set on publication sits above every earlier revision. If the
		// save added none, the newest earlier one may hold the published content.
		if ( ! $just_published || null === $floor || $floor < 1 ) {
			return;
		}

		$newest_id = self::get_newest_revision_id( $post_id );
		if ( $newest_id > 0 && $newest_id < $floor ) {
			$newest = get_post( $newest_id );
			if ( $newest instanceof WP_Post && self::revision_matches_post( $newest, $post ) ) {
				self::set_public_revision_floor( $post_id, $newest_id );
			}
		}
	}

	/**
	 * Determine whether a revision holds the same title, content and excerpt
	 * as its post.
	 *
	 * @since 1.0.0
	 *
	 * @param WP_Post $revision The revision.
	 * @param WP_Post $post     The post.
	 * @return bool Whether the three fields match.
	 */
	private static function revision_matches_post( WP_Post $revision, WP_Post $post ): bool {
		foreach ( [ 'post_title', 'post_content', 'post_excerpt' ] as $field ) {
			if ( normalize_whitespace( $revision->$field ) !== normalize_whitespace( $post->$field ) ) {
				return false;
			}
		}

		return true;
	}

	/**
	 * Get bound revisions
	 *
	 * @param WP_Post[] $revisions Array of post revisions.
	 * @return WP_Post[] {
	 *     Associative array of the latest and earliest revisions.
	 *
	 *     @type WP_Post $latest   The latest revision.
	 *     @type WP_Post $earliest The earliest revision.
	 * }
	 *
	 * @phpstan-param non-empty-array<WP_Post> $revisions
	 * @phpstan-return array{latest: WP_Post, earliest: WP_Post}
	 */
	private function get_bound_revisions( array $revisions ): array {
		$latest   = reset( $revisions );
		$earliest = end( $revisions );

		return [
			'latest'   => $latest,
			'earliest' => $earliest,
		];
	}

	/**
	 * Get diff between revisions
	 *
	 * @param WP_Post $latest   The latest revision.
	 * @param WP_Post $earliest The earliest revision.
	 * @return Text_Diff The diff object.
	 */
	private function get_diff( WP_Post $latest, WP_Post $earliest ): Text_Diff {
		if ( ! class_exists( 'Text_Diff', false ) ) {
			require_once ABSPATH . WPINC . '/wp-diff.php';
		}

		$left_string  = normalize_whitespace( $earliest->post_content );
		$right_string = normalize_whitespace( $latest->post_content );
		$left_lines   = explode( "\n", $left_string );
		$right_lines  = explode( "\n", $right_string );

		return new Text_Diff( $left_lines, $right_lines );
	}

	/**
	 * Get diff for a specific post field, returning null if unchanged.
	 *
	 * @param WP_Post $latest   The latest revision.
	 * @param WP_Post $earliest The earliest revision.
	 * @param string  $field    The post field to diff (e.g. 'post_title', 'post_excerpt').
	 * @return Text_Diff|null The diff object, or null if the field is unchanged.
	 */
	private function get_field_diff( WP_Post $latest, WP_Post $earliest, string $field ): ?Text_Diff {
		$left  = normalize_whitespace( to_string( $earliest->$field ) );
		$right = normalize_whitespace( to_string( $latest->$field ) );

		if ( $left === $right ) {
			return null;
		}

		return new Text_Diff( explode( "\n", $left ), explode( "\n", $right ) );
	}

	/**
	 * Count the lines added and removed across a set of diffs.
	 *
	 * Counts every line the rendered diff shows as added or removed, so a
	 * changed line counts as one of each. The one line an empty field diffs as
	 * is skipped, so filling in an empty excerpt is not also a removal.
	 *
	 * This differs from count_changed_lines(), which sizes the content change
	 * for the change description and counts a changed line once.
	 *
	 * @since 1.1.0
	 *
	 * @param Text_Diff|null ...$diffs Diffs to count, with null for unchanged fields.
	 * @return array{added: int, removed: int} Line counts.
	 */
	private function get_line_counts( ?Text_Diff ...$diffs ): array {
		$added   = 0;
		$removed = 0;

		foreach ( $diffs as $diff ) {
			if ( null === $diff ) {
				continue;
			}

			foreach ( (array) $diff->getDiff() as $edit ) {
				if ( ! $edit instanceof Text_Diff_Op || $edit instanceof Text_Diff_Op_copy ) {
					continue;
				}

				$removed += $this->count_lines( $edit->orig );
				$added   += $this->count_lines( $edit->final );
			}
		}

		return compact( 'added', 'removed' );
	}

	/**
	 * Count the lines on one side of a diff edit, skipping empty ones.
	 *
	 * Fields are diffed after normalize_whitespace(), which collapses blank
	 * lines, so an empty line only stands for an empty field. A line holding
	 * only whitespace is kept: it renders as a row in the diff.
	 *
	 * @since 1.1.0
	 *
	 * @param mixed $lines The lines, or false when the edit has none on this side.
	 * @return int Number of non-empty lines.
	 */
	private function count_lines( $lines ): int {
		if ( ! is_array( $lines ) ) {
			return 0;
		}

		return count(
			array_filter(
				$lines,
				static function ( $line ): bool {
					return is_string( $line ) && '' !== $line;
				}
			)
		);
	}

	/**
	 * Render diff
	 *
	 * @param Text_Diff          $text_diff The diff object.
	 * @param Text_Diff_Renderer $renderer  The diff renderer.
	 * @return string The rendered diff.
	 */
	private function render_diff( Text_Diff $text_diff, Text_Diff_Renderer $renderer ): string {
		return $renderer->render( $text_diff );
	}

	/**
	 * Render a modified entry's diffs again, optionally side by side.
	 *
	 * Cached entries hold unified diffs only. The full-page screen asks for a
	 * split view, so the diffs are rebuilt from the entry's two revisions. A
	 * block diff has no split layout, so content shown as one is kept as is.
	 *
	 * @since 1.1.0
	 *
	 * @param array<mixed> $change     A change entry from {@see Digest::get_changes()}.
	 * @param bool         $split_view Whether to render the before and after side by side.
	 * @return array{rendered: string, title_rendered: string, excerpt_rendered: string}|null
	 *         The rendered diffs, or null when the entry has no revisions to compare.
	 */
	public function render_change_diffs( array $change, bool $split_view ): ?array {
		$latest   = $change['latest'] ?? null;
		$earliest = $change['earliest'] ?? null;

		if ( ! $latest instanceof WP_Post || ! $earliest instanceof WP_Post ) {
			return null;
		}

		if ( ! class_exists( 'WP_Text_Diff_Renderer_Table', false ) ) {
			require_once ABSPATH . WPINC . '/wp-diff.php';
		}

		$renderer = new WP_Text_Diff_Renderer_Table(
			[
				'show_split_view'        => $split_view,
				'leading_context_lines'  => 1,
				'trailing_context_lines' => 1,
			]
		);

		$title_diff   = $this->get_field_diff( $latest, $earliest, 'post_title' );
		$excerpt_diff = $this->get_field_diff( $latest, $earliest, 'post_excerpt' );

		$rendered = 'blocks' === ( $change['diff_format'] ?? 'lines' ) && is_string( $change['rendered'] ?? null )
			? $change['rendered']
			: $this->render_diff( $this->get_diff( $latest, $earliest ), $renderer );

		return [
			'rendered'         => $rendered,
			'title_rendered'   => $title_diff ? $this->render_diff( $title_diff, $renderer ) : '',
			'excerpt_rendered' => $excerpt_diff ? $this->render_diff( $excerpt_diff, $renderer ) : '',
		];
	}

	/**
	 * Group changes based on the grouping method
	 *
	 * @param array $changes Array of changes.
	 * @return array Grouped changes.
	 * @phpstan-param list<RevisionsDigestChange> $changes
	 * @phpstan-return RevisionsDigestChanges
	 */
	private function group_changes( array $changes ): array {
		if ( self::GROUP_BY_POST === $this->group_by ) {
			// Default grouping - no change needed.
			return $changes;
		}

		$grouped = [];

		foreach ( $changes as $change ) {
			$key = $this->get_grouping_key( $change );
			if ( ! isset( $grouped[ $key ] ) ) {
				$grouped[ $key ] = [];
			}
			$grouped[ $key ][] = $change;
		}

		return $grouped;
	}

	/**
	 * Get the post date field that says when a change happened.
	 *
	 * Added entries use the publish date, because publishing a scheduled post
	 * leaves its modified date alone. Everything else uses the modified date.
	 * The GMT value is in the same field with a `_gmt` suffix.
	 *
	 * @since 1.1.0
	 *
	 * @param array<mixed> $change A change entry from the digest.
	 * @return string Either 'post_date' or 'post_modified'.
	 */
	public static function get_change_date_field( array $change ): string {
		return 'added' === ( $change['type'] ?? '' ) ? 'post_date' : 'post_modified';
	}

	/**
	 * Get grouping key for a change
	 *
	 * @param array $change Change data.
	 * @return string Grouping key.
	 * @phpstan-param RevisionsDigestChange $change
	 */
	private function get_grouping_key( array $change ): string {
		switch ( $this->group_by ) {
			case self::GROUP_BY_DATE:
				// The site's calendar date: post_modified is stored in site time.
				$latest = $change['latest'] ?? null;
				$field  = self::get_change_date_field( $change );

				return $latest instanceof WP_Post ? substr( to_string( $latest->$field ), 0, 10 ) : '';

			case self::GROUP_BY_USER:
				// Group by the first author that is still a user, or 0 when none is.
				return (string) ( array_key_first( self::get_author_names( (array) ( $change['authors'] ?? [] ) ) ) ?? 0 );

			case self::GROUP_BY_TAXONOMY:
				// Get all taxonomies for the post.
				$terms     = [];
				$post_type = get_post_type( $change['post_id'] );

				if ( $post_type ) {
					$taxonomies = get_object_taxonomies( $post_type );

					foreach ( $taxonomies as $taxonomy ) {
						$post_terms = get_the_terms( $change['post_id'], $taxonomy );
						if ( ! empty( $post_terms ) && ! is_wp_error( $post_terms ) ) {
							foreach ( $post_terms as $term ) {
								$terms[] = $term->name;
							}
						}
					}
				}

				return ! empty( $terms ) ? implode( ', ', $terms ) : 'uncategorized';

			case self::GROUP_BY_POST:
			default:
				return (string) $change['post_id'];
		}
	}

	/**
	 * Add intelligent descriptions to changes
	 *
	 * @param array $changes Array of changes.
	 * @return array Changes with descriptions.
	 * @phpstan-param RevisionsDigestChanges $changes
	 * @phpstan-return RevisionsDigestDescribedChanges
	 */
	private function add_intelligent_descriptions( array $changes ): array {
		$described = [];

		foreach ( $changes as $key => $change_group ) {
			$single = self::normalize_change( $change_group );
			if ( null !== $single ) {
				// This is a single change.
				$described[ $key ] = [
					'changes'     => [ $single ],
					'description' => $this->generate_single_description( $single ),
				];
				continue;
			}

			// This is a grouped set of changes.
			$group = self::to_list( $change_group );
			if ( [] !== $group ) {
				$described[ $key ] = [
					'changes'     => $group,
					'description' => $this->generate_group_description( $group ),
				];
			}
		}

		return $described;
	}

	/**
	 * Generate description for a group of changes
	 *
	 * @param array $changes Array of changes.
	 * @return string Description.
	 * @phpstan-param list<RevisionsDigestChange> $changes
	 */
	private function generate_group_description( array $changes ): string {
		$count = count( $changes );

		if ( 1 === $count ) {
			return $this->generate_single_description( $changes[0] );
		}

		$authors    = [];
		$unresolved = false;

		foreach ( $changes as $change ) {
			$author_ids = (array) $change['authors'];
			$names      = self::get_author_names( $author_ids );
			$authors   += $names;

			if ( $this->has_unresolved_author( $author_ids ) ) {
				$unresolved = true;
			}
		}

		// Keyed by user ID, so two users with the same display name count as two.
		$author_count = count( $authors );

		// Naming or counting the known authors would credit them with changes
		// whose author is unknown. A group keyed on a user is that user's own,
		// whoever else had a hand in one of its changes.
		if ( 0 === $author_count || ( $unresolved && self::GROUP_BY_USER !== $this->group_by ) ) {
			return sprintf( $this->get_unknown_authors_group_text( $count ), $count );
		}

		if ( 1 === $author_count ) {
			$subject = reset( $authors );
		} else {
			/* translators: %d: Number of authors, always two or more. Used as the subject of a sentence, eg. "2 authors made 5 changes in the last week". */
			$subject = sprintf( _n( '%d author', '%d authors', $author_count, 'revisions-digest' ), $author_count );
		}

		return sprintf( $this->get_group_text( $count ), $subject, $count );
	}

	/**
	 * Get the sentence for several changes by known authors, for the digest period.
	 *
	 * The subject is passed in whole, so each string has one number to agree with.
	 *
	 * @since 1.1.0
	 *
	 * @param int $count Number of changes, used to pick the plural form.
	 * @return string Translated sentence with subject and change count placeholders.
	 */
	private function get_group_text( int $count ): string {
		switch ( $this->period ) {
			case self::PERIOD_DAY:
				/* translators: 1: Author name, or a count of authors such as "2 authors", 2: Number of changes. */
				return _n( '%1$s made %2$d change in the last day', '%1$s made %2$d changes in the last day', $count, 'revisions-digest' );
			case self::PERIOD_MONTH:
				/* translators: 1: Author name, or a count of authors such as "2 authors", 2: Number of changes. */
				return _n( '%1$s made %2$d change in the last month', '%1$s made %2$d changes in the last month', $count, 'revisions-digest' );
			case self::PERIOD_WEEK:
			default:
				/* translators: 1: Author name, or a count of authors such as "2 authors", 2: Number of changes. */
				return _n( '%1$s made %2$d change in the last week', '%1$s made %2$d changes in the last week', $count, 'revisions-digest' );
		}
	}

	/**
	 * Get the sentence for several changes whose authors are not all known, for the digest period.
	 *
	 * @since 1.1.0
	 *
	 * @param int $count Number of changes, used to pick the plural form.
	 * @return string Translated sentence with a change count placeholder.
	 */
	private function get_unknown_authors_group_text( int $count ): string {
		switch ( $this->period ) {
			case self::PERIOD_DAY:
				/* translators: %d: Number of changes. */
				return _n( '%d change was made in the last day', '%d changes were made in the last day', $count, 'revisions-digest' );
			case self::PERIOD_MONTH:
				/* translators: %d: Number of changes. */
				return _n( '%d change was made in the last month', '%d changes were made in the last month', $count, 'revisions-digest' );
			case self::PERIOD_WEEK:
			default:
				/* translators: %d: Number of changes. */
				return _n( '%d change was made in the last week', '%d changes were made in the last week', $count, 'revisions-digest' );
		}
	}

	/**
	 * Generate description for a single change
	 *
	 * @param array $change Change data.
	 * @return string Description.
	 * @phpstan-param RevisionsDigestChange $change
	 */
	private function generate_single_description( array $change ): string {
		$author_ids  = (array) $change['authors'];
		$author_list = $this->get_author_list( array_values( self::get_author_names( $author_ids ) ), $this->has_unresolved_author( $author_ids ) );
		$latest      = $change['latest'] ?? null;
		$date_field  = 'post_date' === self::get_change_date_field( $change ) ? 'date' : 'modified';
		$time_desc   = $this->get_time_description( $latest instanceof WP_Post ? $this->get_post_timestamp( $latest, $date_field ) : null );
		$type        = $change['type'] ?? 'modified';
		$title       = $latest instanceof WP_Post ? $latest->post_title : '';

		if ( 'added' === $type ) {
			/* translators: 1: Author name or list of names, 2: Post title, 3: Relative time, eg. "today" or "3 days ago". */
			return sprintf( __( '%1$s added "%2$s" %3$s', 'revisions-digest' ), $author_list, $title, $time_desc );
		}

		if ( 'removed' === $type ) {
			/* translators: 1: Author name or list of names, 2: Post title, 3: Relative time, eg. "today" or "3 days ago". */
			return sprintf( __( '%1$s removed "%2$s" %3$s', 'revisions-digest' ), $author_list, $title, $time_desc );
		}

		$total_changes = null === $change['diff'] ? 0 : $this->count_changed_lines( $change['diff'] );

		// With the content untouched, say which other field changed.
		$field_text = 0 === $total_changes ? $this->get_field_change_text( $change ) : '';

		if ( '' !== $field_text ) {
			$text = $field_text;
		} elseif ( 0 === $total_changes && ! empty( $change['meta_changes'] ) ) {
			/* translators: 1: Author name or list of names, 2: Relative time, eg. "today" or "3 days ago". */
			$text = __( '%1$s changed terms, the featured image or custom fields %2$s', 'revisions-digest' );
		} elseif ( $total_changes < 5 ) {
			/* translators: 1: Author name or list of names, 2: Relative time, eg. "today" or "3 days ago". */
			$text = __( '%1$s made small changes %2$s', 'revisions-digest' );
		} elseif ( $total_changes < 20 ) {
			/* translators: 1: Author name or list of names, 2: Relative time, eg. "today" or "3 days ago". */
			$text = __( '%1$s made several changes %2$s', 'revisions-digest' );
		} elseif ( $total_changes < 50 ) {
			/* translators: 1: Author name or list of names, 2: Relative time, eg. "today" or "3 days ago". */
			$text = __( '%1$s made substantial changes %2$s', 'revisions-digest' );
		} else {
			/* translators: 1: Author name or list of names, 2: Relative time, eg. "today" or "3 days ago". */
			$text = __( '%1$s made major changes %2$s', 'revisions-digest' );
		}

		return sprintf( $text, $author_list, $time_desc );
	}

	/**
	 * Get the sentence for a change to the title or excerpt only.
	 *
	 * @since 1.1.0
	 *
	 * @param array $change Change data.
	 * @return string Translated sentence with author and time placeholders, or an empty
	 *                string when neither field changed.
	 *
	 * @phpstan-param RevisionsDigestChange $change
	 */
	private function get_field_change_text( array $change ): string {
		$title_changed   = '' !== ( $change['title_rendered'] ?? '' );
		$excerpt_changed = '' !== ( $change['excerpt_rendered'] ?? '' );

		if ( $title_changed && $excerpt_changed ) {
			/* translators: 1: Author name or list of names, 2: Relative time, eg. "today" or "3 days ago". */
			return __( '%1$s changed the title and excerpt %2$s', 'revisions-digest' );
		}

		if ( $title_changed ) {
			/* translators: 1: Author name or list of names, 2: Relative time, eg. "today" or "3 days ago". */
			return __( '%1$s changed the title %2$s', 'revisions-digest' );
		}

		if ( $excerpt_changed ) {
			/* translators: 1: Author name or list of names, 2: Relative time, eg. "today" or "3 days ago". */
			return __( '%1$s changed the excerpt %2$s', 'revisions-digest' );
		}

		return '';
	}

	/**
	 * Whether any of a change's author IDs does not belong to a user.
	 *
	 * @since 1.1.0
	 *
	 * @param array<int|string, mixed> $author_ids User IDs, as stored in a change's `authors`.
	 * @return bool True when an ID does not resolve, or when there are none.
	 */
	private function has_unresolved_author( array $author_ids ): bool {
		return empty( $author_ids ) || count( self::get_author_names( $author_ids ) ) < count( array_unique( $author_ids ) );
	}

	/**
	 * Join author names into a list for the current locale.
	 *
	 * @since 1.1.0
	 *
	 * @param string[] $authors    Author display names.
	 * @param bool     $and_others Whether the change also has an author that could not be resolved.
	 * @return string The list, eg. "Ada and Grace" or "Ada and others", or a stand-in when no
	 *                author is known.
	 */
	private function get_author_list( array $authors, bool $and_others = false ): string {
		if ( empty( $authors ) ) {
			return _x( 'Someone', 'unknown author of a change', 'revisions-digest' );
		}

		if ( $and_others ) {
			// Added as the last list item, so three names read "Ada, Grace, Lin, and others".
			/* translators: Last item in a list of author names when other authors of the change are unknown, eg. "Ada and others made small changes today". */
			$authors[] = _x( 'others', 'unknown authors', 'revisions-digest' );
		}

		return wp_sprintf( '%l', $authors );
	}

	/**
	 * Get the Unix timestamp a post or revision was last modified at.
	 *
	 * Reads the GMT date, so the result does not shift with the site timezone.
	 *
	 * @since 1.1.0
	 *
	 * @param WP_Post $post  The post or revision.
	 * @param string  $field Either 'date' or 'modified'.
	 * @return int|null The timestamp, or null when the post has no usable date.
	 *
	 * @phpstan-param 'date'|'modified' $field
	 */
	private function get_post_timestamp( WP_Post $post, string $field = 'modified' ): ?int {
		$datetime = get_post_datetime( $post, $field, 'gmt' );

		// The GMT date can be empty, the site-time one is still set then.
		if ( ! $datetime ) {
			$datetime = get_post_datetime( $post, $field );
		}

		return $datetime ? $datetime->getTimestamp() : null;
	}

	/**
	 * Get time description for a change
	 *
	 * @param int|null $modified Unix timestamp of the change, or null when unknown.
	 * @return string Time description.
	 */
	private function get_time_description( ?int $modified ): string {
		if ( null === $modified ) {
			return _x( 'recently', 'when a change was made', 'revisions-digest' );
		}

		$now       = time();
		$time_diff = $now - $modified;

		if ( $time_diff < DAY_IN_SECONDS ) {
			return _x( 'today', 'when a change was made', 'revisions-digest' );
		}

		if ( $time_diff < 2 * DAY_IN_SECONDS ) {
			return _x( 'yesterday', 'when a change was made', 'revisions-digest' );
		}

		// Round down, so an age is never overstated.
		if ( $time_diff < WEEK_IN_SECONDS ) {
			$days = (int) floor( $time_diff / DAY_IN_SECONDS );

			/* translators: %d: Number of days, always two or more. */
			return sprintf( _n( '%d day ago', '%d days ago', $days, 'revisions-digest' ), $days );
		}

		if ( $time_diff < MONTH_IN_SECONDS ) {
			$weeks = (int) floor( $time_diff / WEEK_IN_SECONDS );

			/* translators: %d: Number of weeks. */
			return sprintf( _n( '%d week ago', '%d weeks ago', $weeks, 'revisions-digest' ), $weeks );
		}

		$months = (int) floor( $time_diff / MONTH_IN_SECONDS );

		/* translators: %d: Number of months. */
		return sprintf( _n( '%d month ago', '%d months ago', $months, 'revisions-digest' ), $months );
	}

	/**
	 * Count the lines a diff changes.
	 *
	 * Used to size the change description. Unlike get_line_counts(), a
	 * changed line counts once, as the larger side of each run of edits.
	 *
	 * @since 1.1.0
	 *
	 * @param Text_Diff $diff Diff object.
	 * @return int Number of changed lines.
	 */
	private function count_changed_lines( Text_Diff $diff ): int {
		/**
		 * The diff operations.
		 *
		 * @var Text_Diff_Op[] $edits
		 */
		$edits         = $diff->getDiff();
		$total_changes = 0;
		$deleted       = 0;
		$added         = 0;

		foreach ( $edits as $edit ) {
			// A copy op carries unchanged lines and ends a run of changes.
			if ( $edit instanceof Text_Diff_Op_copy ) {
				$total_changes += max( $deleted, $added );
				$deleted        = 0;
				$added          = 0;
				continue;
			}

			// Some engines report a rewritten run as separate delete and add
			// ops, so add up each side of the run before comparing them. One
			// side is false for add and delete ops.
			$deleted += is_array( $edit->orig ) ? count( $edit->orig ) : 0;
			$added   += is_array( $edit->final ) ? count( $edit->final ) : 0;
		}

		$total_changes += max( $deleted, $added );

		return $total_changes;
	}
}
