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
	 * Constructor
	 *
	 * @param string   $period    Time period (day, week, month). Unknown values fall back to week.
	 * @param string   $group_by  How to group results. Unknown values fall back to post.
	 * @param int|null $timeframe Custom timeframe timestamp.
	 */
	public function __construct( string $period = self::PERIOD_WEEK, string $group_by = self::GROUP_BY_POST, ?int $timeframe = null ) {
		// Both values feed the cache key, so unknown ones fall back to the
		// defaults rather than creating a cached digest per arbitrary string.
		$this->period           = in_array( $period, self::PERIODS, true ) ? $period : self::PERIOD_WEEK;
		$this->group_by         = in_array( $group_by, self::GROUPINGS, true ) ? $group_by : self::GROUP_BY_POST;
		$this->custom_timeframe = $timeframe;
	}

	/**
	 * Get digest changes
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
		$ttl = (int) apply_filters( 'revisions_digest_cache_ttl', HOUR_IN_SECONDS, $this->period, $this->group_by );

		if ( $ttl > 0 ) {
			$cached = get_transient( $cache_key );
			if ( is_array( $cached ) ) {
				return $cached;
			}
		}

		$changes = $this->compute_changes();

		if ( $ttl > 0 ) {
			set_transient( $cache_key, $changes, $ttl );
		}

		return $changes;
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
			'p'  => $this->period,
			'g'  => $this->group_by,
			't'  => $this->custom_timeframe,
			'pt' => get_option( 'revisions_digest_post_types', [ 'page' ] ),
			'w'  => $this->get_watch_config(),
		];

		return 'revisions_digest_' . md5( (string) wp_json_encode( $parts ) );
	}

	/**
	 * Get the current cache version.
	 *
	 * @return int Cache version.
	 */
	private static function get_cache_version(): int {
		return (int) get_option( self::CACHE_VERSION_OPTION, 1 );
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
	 * Compute the (uncached) digest changes.
	 *
	 * @return array[] See {@see Digest::get_changes()} for the shape.
	 */
	private function compute_changes(): array {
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
			$authors = array_values( array_unique( array_map( 'intval', wp_list_pluck( array_slice( $revisions, 0, -1 ), 'post_author' ) ) ) );
			$bounds  = $this->get_bound_revisions( $revisions );
			$diff    = $this->get_diff( $bounds['latest'], $bounds['earliest'] );

			$renderer = new WP_Text_Diff_Renderer_Table(
				[
					'show_split_view'        => false,
					'leading_context_lines'  => 1,
					'trailing_context_lines' => 1,
				]
			);
			$rendered = $this->render_diff( $diff, $renderer );

			$title_diff       = $this->get_field_diff( $bounds['latest'], $bounds['earliest'], 'post_title' );
			$excerpt_diff     = $this->get_field_diff( $bounds['latest'], $bounds['earliest'], 'post_excerpt' );
			$title_rendered   = $title_diff ? $this->render_diff( $title_diff, $renderer ) : '';
			$excerpt_rendered = $excerpt_diff ? $this->render_diff( $excerpt_diff, $renderer ) : '';

			$data = [
				'post_id'          => $modified_post_id,
				'type'             => 'modified',
				'latest'           => $bounds['latest'],
				'earliest'         => $bounds['earliest'],
				'diff'             => $diff,
				'rendered'         => $rendered,
				'title_rendered'   => $title_rendered,
				'excerpt_rendered' => $excerpt_rendered,
				'authors'          => $authors,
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

		return $this->group_changes( $changes );
	}

	/**
	 * Build a change entry for an added or removed post.
	 *
	 * These carry no diff; consumers key off the `type` field.
	 *
	 * @param int    $post_id The post ID.
	 * @param string $type    Either 'added' or 'removed'.
	 * @return array A change entry shaped like the modified entries.
	 */
	private function build_simple_change( int $post_id, string $type ): array {
		$post = get_post( $post_id );

		return [
			'post_id'          => $post_id,
			'type'             => $type,
			'latest'           => $post,
			'earliest'         => null,
			'diff'             => null,
			'rendered'         => '',
			'title_rendered'   => '',
			'excerpt_rendered' => '',
			'authors'          => $post instanceof WP_Post ? [ (int) $post->post_author ] : [],
		];
	}

	/**
	 * Get grouped changes with intelligent descriptions
	 *
	 * @return array Grouped changes with descriptions.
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
		// Fetch IDs of all posts that have been modified within the time period.
		$modified = new WP_Query(
			[
				'fields'      => 'ids',
				'post_type'   => $this->get_post_types(),
				'post_status' => 'publish',
				'date_query'  => [
					'after'  => gmdate( 'Y-m-d H:i:s', $timeframe ),
					'column' => 'post_modified',
				],
			]
		);

		return $this->apply_watch_filter( $modified->posts );
	}

	/**
	 * Get posts first published within the timeframe.
	 *
	 * @param int $timeframe Only posts published after this timestamp.
	 * @return int[] Array of post IDs.
	 */
	private function get_added_posts( int $timeframe ): array {
		$added = new WP_Query(
			[
				'fields'      => 'ids',
				'post_type'   => $this->get_post_types(),
				'post_status' => 'publish',
				'date_query'  => [
					'after'  => gmdate( 'Y-m-d H:i:s', $timeframe ),
					'column' => 'post_date',
				],
			]
		);

		return $this->apply_watch_filter( $added->posts );
	}

	/**
	 * Get posts trashed within the timeframe.
	 *
	 * @param int $timeframe Only posts trashed after this timestamp.
	 * @return int[] Array of post IDs.
	 */
	private function get_removed_posts( int $timeframe ): array {
		$removed = new WP_Query(
			[
				'fields'      => 'ids',
				'post_type'   => $this->get_post_types(),
				'post_status' => 'trash',
				'date_query'  => [
					'after'  => gmdate( 'Y-m-d H:i:s', $timeframe ),
					'column' => 'post_modified',
				],
			]
		);

		return $this->apply_watch_filter( $removed->posts );
	}

	/**
	 * Get the post types included in the digest.
	 *
	 * @return string[] Array of post type slugs.
	 */
	private function get_post_types(): array {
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
		$post_types = array_values( array_filter( (array) $post_types ) );

		return $post_types ? $post_types : [ 'page' ];
	}

	/**
	 * Apply the configured watch list to a list of post IDs.
	 *
	 * @param int[] $ids Candidate post IDs.
	 * @return int[] The IDs, filtered to the watch list when one is set.
	 */
	private function apply_watch_filter( array $ids ): array {
		$watch = $this->get_watch_config();

		if ( empty( $watch['post_ids'] ) && empty( $watch['term_ids'] ) ) {
			return $ids;
		}

		// A watch list is configured: keep only posts that are explicitly
		// watched or that belong to a watched term.
		return array_values(
			array_filter(
				$ids,
				function ( $post_id ) use ( $watch ) {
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
			'post_ids' => array_values( array_map( 'intval', (array) ( $watch['post_ids'] ?? [] ) ) ),
			'term_ids' => array_values( array_map( 'intval', (array) ( $watch['term_ids'] ?? [] ) ) ),
		];
	}

	/**
	 * Get post revisions
	 *
	 * @param int $post_id   A post ID.
	 * @param int $timeframe Fetch revisions since this timestamp.
	 * @return WP_Post[] Array of post revisions.
	 */
	private function get_post_revisions( int $post_id, int $timeframe ): array {
		$earliest      = gmdate( 'Y-m-d H:i:s', $timeframe );
		$revisions     = wp_get_post_revisions( $post_id );
		$use_revisions = [];

		foreach ( $revisions as $revision ) {
			// @TODO this needs to exclude revisions that occured before the post published date
			$use_revisions[] = $revision;

			// this allows the first revision before the date range to also be included.
			if ( $revision->post_modified < $earliest ) {
				break;
			}
		}

		if ( count( $use_revisions ) < 2 ) {
			return [];
		}

		return $use_revisions;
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
	 */
	private function get_bound_revisions( array $revisions ): array {
		$latest   = reset( $revisions );
		$earliest = end( $revisions );

		return compact( 'latest', 'earliest' );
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
		$left  = normalize_whitespace( $earliest->$field );
		$right = normalize_whitespace( $latest->$field );

		if ( $left === $right ) {
			return null;
		}

		return new Text_Diff( explode( "\n", $left ), explode( "\n", $right ) );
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
	 * Group changes based on the grouping method
	 *
	 * @param array $changes Array of changes.
	 * @return array Grouped changes.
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
	 * Get grouping key for a change
	 *
	 * @param array $change Change data.
	 * @return string Grouping key.
	 */
	private function get_grouping_key( array $change ): string {
		switch ( $this->group_by ) {
			case self::GROUP_BY_DATE:
				return gmdate( 'Y-m-d', strtotime( $change['latest']->post_modified ) );

			case self::GROUP_BY_USER:
				// Group by the first author (primary contributor).
				return (string) ( $change['authors'][0] ?? 0 );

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
	 */
	private function add_intelligent_descriptions( array $changes ): array {
		$described = [];

		foreach ( $changes as $key => $change_group ) {
			if ( is_array( $change_group ) && isset( $change_group[0] ) ) {
				// This is a grouped set of changes.
				$described[ $key ] = [
					'changes'     => $change_group,
					'description' => $this->generate_group_description( $change_group ),
				];
			} else {
				// This is a single change.
				$described[ $key ] = [
					'changes'     => [ $change_group ],
					'description' => $this->generate_single_description( $change_group ),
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
	 */
	private function generate_group_description( array $changes ): string {
		$count   = count( $changes );
		$authors = [];

		foreach ( $changes as $change ) {
			foreach ( $change['authors'] as $author_id ) {
				$user = get_userdata( $author_id );
				if ( $user ) {
					$authors[ $author_id ] = $user->display_name;
				}
			}
		}

		$unique_authors = array_unique( $authors );
		$author_count   = count( $unique_authors );

		if ( 1 === $count ) {
			return $this->generate_single_description( $changes[0] );
		}

		$period_desc = $this->get_period_description();

		if ( $author_count <= 1 ) {
			return sprintf(
				'%s made %d changes %s',
				$author_count ? reset( $unique_authors ) : __( 'Someone', 'revisions-digest' ),
				$count,
				$period_desc
			);
		}

		return sprintf(
			'%d authors made %d changes %s',
			$author_count,
			$count,
			$period_desc
		);
	}

	/**
	 * Generate description for a single change
	 *
	 * @param array $change Change data.
	 * @return string Description.
	 */
	private function generate_single_description( array $change ): string {
		$authors = [];
		foreach ( $change['authors'] as $author_id ) {
			$user = get_userdata( $author_id );
			if ( $user ) {
				$authors[] = $user->display_name;
			}
		}

		// Revisions saved by cron or WP-CLI, or by a since deleted user, have no author to name.
		$author_list = empty( $authors ) ? __( 'Someone', 'revisions-digest' ) : implode( ' and ', $authors );
		$latest      = $change['latest'] ?? null;
		$time_desc   = $latest instanceof WP_Post ? $this->get_time_description( $latest->post_modified ) : '';
		$type        = $change['type'] ?? 'modified';
		$title       = $latest instanceof WP_Post ? $latest->post_title : '';

		if ( 'added' === $type ) {
			return trim( sprintf( '%s added "%s" %s', $author_list, $title, $time_desc ) );
		}

		if ( 'removed' === $type ) {
			return trim( sprintf( '%s removed "%s" %s', $author_list, $title, $time_desc ) );
		}

		$size_desc = $this->get_change_size_description( $change['diff'] );

		return sprintf(
			'%s made %s %s',
			$author_list,
			$size_desc,
			$time_desc
		);
	}

	/**
	 * Get period description
	 *
	 * @return string Period description.
	 */
	private function get_period_description(): string {
		switch ( $this->period ) {
			case self::PERIOD_DAY:
				return 'in the last day';
			case self::PERIOD_MONTH:
				return 'in the last month';
			case self::PERIOD_WEEK:
			default:
				return 'in the last week';
		}
	}

	/**
	 * Get time description for a change
	 *
	 * @param string $modified_time Modified time.
	 * @return string Time description.
	 */
	private function get_time_description( string $modified_time ): string {
		$time_diff = time() - strtotime( $modified_time );

		if ( $time_diff < DAY_IN_SECONDS ) {
			return 'today';
		} elseif ( $time_diff < 2 * DAY_IN_SECONDS ) {
			return 'yesterday';
		} elseif ( $time_diff < WEEK_IN_SECONDS ) {
			$days = floor( $time_diff / DAY_IN_SECONDS );
			return sprintf( '%d days ago', $days );
		} else {
			$weeks = floor( $time_diff / WEEK_IN_SECONDS );
			return sprintf( '%d week%s ago', $weeks, $weeks > 1 ? 's' : '' );
		}
	}

	/**
	 * Get change size description
	 *
	 * @param Text_Diff $diff Diff object.
	 * @return string Size description.
	 */
	private function get_change_size_description( Text_Diff $diff ): string {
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

		if ( $total_changes < 5 ) {
			return 'small changes';
		} elseif ( $total_changes < 20 ) {
			return 'several changes';
		} elseif ( $total_changes < 50 ) {
			return 'substantial changes';
		} else {
			return 'major changes';
		}
	}
}
