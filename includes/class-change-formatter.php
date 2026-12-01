<?php
/**
 * Formats digest changes for API responses.
 *
 * @package revisions-digest
 */

declare( strict_types=1 );

namespace RevisionsDigest;

defined( 'ABSPATH' ) || exit;

/**
 * Turns digest changes into the items returned by the REST API and the
 * get-digest ability, so both describe a change the same way.
 *
 * @since 1.1.0
 */
final class Change_Formatter {

	/**
	 * Flatten grouped digest results into a list of changes.
	 *
	 * Changes from a grouped digest are tagged with their group key.
	 *
	 * @since 1.1.0
	 *
	 * @param array<int|string, mixed> $changes Changes from Digest::get_changes(), flat or grouped.
	 * @return list<array<mixed>> Flat list of changes.
	 */
	public static function flatten( array $changes ): array {
		$flat_changes = [];

		foreach ( $changes as $key => $value ) {
			if ( ! is_array( $value ) ) {
				continue;
			}

			if ( isset( $value['post_id'] ) ) {
				$flat_changes[] = $value;
				continue;
			}

			foreach ( $value as $change ) {
				if ( ! is_array( $change ) ) {
					continue;
				}

				// PHP turns numeric array keys (a user ID, a numeric term name) into ints.
				$change['group'] = (string) $key;
				$flat_changes[]  = $change;
			}
		}

		return $flat_changes;
	}

	/**
	 * Format a list of changes.
	 *
	 * @since 1.1.0
	 *
	 * @param array<array<mixed>> $changes  Flat list of changes.
	 * @param string              $group_by Optional. How the changes are grouped. Default 'post'.
	 * @return list<array<string, mixed>> Formatted change items.
	 *
	 * @phpstan-return list<RevisionsDigestItem>
	 */
	public static function format_all( array $changes, string $group_by = Digest::GROUP_BY_POST ): array {
		$items = [];
		foreach ( $changes as $change ) {
			$items[] = self::format( $change, $group_by );
		}

		return $items;
	}

	/**
	 * Format a single change.
	 *
	 * @since 1.1.0
	 *
	 * @param array<mixed> $change   A change from the digest.
	 * @param string       $group_by Optional. How the changes are grouped, used to name the group. Default 'post'.
	 * @return array<string, mixed> The change item, as described by get_item_schema().
	 *
	 * @phpstan-return RevisionsDigestItem
	 */
	public static function format( array $change, string $group_by = Digest::GROUP_BY_POST ): array {
		$post_id = is_numeric( $change['post_id'] ?? null ) ? (int) $change['post_id'] : 0;

		$author_ids = is_array( $change['authors'] ?? null ) ? $change['authors'] : [];
		$authors    = [];
		foreach ( $author_ids as $user_id ) {
			if ( ! is_numeric( $user_id ) ) {
				continue;
			}

			$user = get_userdata( (int) $user_id );
			if ( ! $user ) {
				continue;
			}

			$authors[] = [
				'id'           => (int) $user_id,
				'display_name' => $user->display_name,
			];
		}

		// Empty for trashed posts, and for posts deleted while their cached entry is still served.
		$post_url = get_change_post_url( $post_id );

		// Empty for added and removed entries, and when the user cannot edit the post.
		$revision_url = get_change_revision_url( $change );

		$diffstat = get_change_diffstat( $change );

		$post_type = get_post_type( $post_id );

		// Empty for trashed posts and when the user cannot edit the post.
		$edit_url = get_change_edit_url( $post_id );

		$item = [
			'post_id'          => $post_id,
			'type'             => in_array( $change['type'] ?? null, [ 'added', 'removed' ], true ) ? $change['type'] : 'modified',
			'post_title'       => get_the_title( $post_id ),
			'post_type'        => false === $post_type ? null : $post_type,
			'post_url'         => '' === $post_url ? null : $post_url,
			'edit_url'         => '' === $edit_url ? null : $edit_url,
			'revision_url'     => '' === $revision_url ? null : $revision_url,
			'rendered'         => self::get_string( $change, 'rendered' ),
			'diff_format'      => 'blocks' === ( $change['diff_format'] ?? null ) ? 'blocks' : 'lines',
			'title_rendered'   => self::get_string( $change, 'title_rendered' ),
			'excerpt_rendered' => self::get_string( $change, 'excerpt_rendered' ),
			'lines_added'      => $diffstat['added'],
			'lines_removed'    => $diffstat['removed'],
			'authors'          => $authors,
			'time_ago'         => get_change_time_ago( $change ),
			'modified_gmt'     => self::get_modified_gmt( $change ),
			'meta_changes'     => self::format_meta_changes( (array) ( $change['meta_changes'] ?? [] ) ),
			'review_key'       => Reviewed::get_change_key( $change ),
			'reviewed'         => Reviewed::is_reviewed( $change ),
		];

		if ( isset( $change['group'] ) ) {
			$item['group']       = self::get_string( $change, 'group' );
			$item['group_label'] = self::get_group_label( $group_by, $item['group'] );
		}

		return AI_Summaries::add_to_rest_item( $item, $change );
	}

	/**
	 * Read a string field from a change entry.
	 *
	 * Entries can come from a cache written by an older version, so the field
	 * may be missing.
	 *
	 * @since 1.1.0
	 *
	 * @param array<mixed> $change        A change from the digest.
	 * @param string       $key           The field.
	 * @param string       $default_value Value to use when the field is missing or not a string.
	 * @return string The field's value.
	 */
	private static function get_string( array $change, string $key, string $default_value = '' ): string {
		$value = $change[ $key ] ?? null;

		return is_string( $value ) ? $value : $default_value;
	}

	/**
	 * Get a change's date as an RFC 3339 GMT date.
	 *
	 * @since 1.1.0
	 *
	 * @param array<mixed> $change A change from the digest.
	 * @return string|null GMT date without a timezone offset, or null when unknown.
	 */
	private static function get_modified_gmt( array $change ): ?string {
		$modified_gmt = get_change_modified_gmt( $change );

		if ( '' === $modified_gmt ) {
			return null;
		}

		return mysql_to_rfc3339( $modified_gmt );
	}

	/**
	 * Shape term, featured image and custom field changes for a response.
	 *
	 * @since 1.1.0
	 *
	 * @param array<mixed> $meta_changes Changes from {@see Meta_Changes::get_changes()}.
	 * @return list<array<string, string>> Changes with a translated description each.
	 *
	 * @phpstan-return list<array{kind: string, key: string, label: string, description: string}>
	 */
	private static function format_meta_changes( array $meta_changes ): array {
		$formatted = [];

		foreach ( $meta_changes as $meta_change ) {
			if ( ! is_array( $meta_change ) ) {
				continue;
			}

			$description = Meta_Changes::describe( $meta_change );
			if ( '' === $description ) {
				continue;
			}

			$formatted[] = [
				'kind'        => is_scalar( $meta_change['kind'] ?? null ) ? (string) $meta_change['kind'] : '',
				'key'         => is_scalar( $meta_change['key'] ?? null ) ? (string) $meta_change['key'] : '',
				'label'       => is_scalar( $meta_change['label'] ?? null ) ? (string) $meta_change['label'] : '',
				'description' => $description,
			];
		}

		return $formatted;
	}

	/**
	 * Get the JSON schema of a change item.
	 *
	 * @since 1.1.0
	 *
	 * @return array<string, mixed> Schema of one item returned by format().
	 */
	public static function get_item_schema(): array {
		$schema = [
			'type'       => 'object',
			'properties' => [
				'post_id'          => [
					'description' => __( 'ID of the changed post.', 'revisions-digest' ),
					'type'        => 'integer',
				],
				'type'             => [
					'description' => __( 'Kind of change: an edit, newly published content, or content moved to the trash.', 'revisions-digest' ),
					'type'        => 'string',
					'enum'        => [ 'modified', 'added', 'removed' ],
				],
				'post_title'       => [
					'description' => __( 'Title of the changed post.', 'revisions-digest' ),
					'type'        => 'string',
				],
				'post_type'        => [
					'description' => __( 'Post type of the changed post, or null if it no longer exists.', 'revisions-digest' ),
					'type'        => [ 'string', 'null' ],
				],
				'post_url'         => [
					'description' => __( 'URL of the changed post, or null if it is in the trash or no longer exists.', 'revisions-digest' ),
					'type'        => [ 'string', 'null' ],
					'format'      => 'uri',
				],
				'edit_url'         => [
					'description' => __( 'URL to edit the post, if the current user can. Null for a post in the trash.', 'revisions-digest' ),
					'type'        => [ 'string', 'null' ],
					'format'      => 'uri',
				],
				'revision_url'     => [
					'description' => __( 'URL of the revisions screen comparing the changes in the period, if the current user can edit the post.', 'revisions-digest' ),
					'type'        => [ 'string', 'null' ],
					'format'      => 'uri',
				],
				'rendered'         => [
					'description' => __( 'Rendered diff of the post content.', 'revisions-digest' ),
					'type'        => 'string',
				],
				'diff_format'      => [
					'description' => __( 'How the content diff was made: "blocks" for the block diff, "lines" for the line diff of the raw content.', 'revisions-digest' ),
					'type'        => 'string',
					'enum'        => [ 'blocks', 'lines' ],
				],
				'title_rendered'   => [
					'description' => __( 'Rendered diff of the post title.', 'revisions-digest' ),
					'type'        => 'string',
				],
				'excerpt_rendered' => [
					'description' => __( 'Rendered diff of the post excerpt.', 'revisions-digest' ),
					'type'        => 'string',
				],
				'lines_added'      => [
					'description' => __( 'Lines added across the content, title and excerpt.', 'revisions-digest' ),
					'type'        => 'integer',
					'minimum'     => 0,
				],
				'lines_removed'    => [
					'description' => __( 'Lines removed across the content, title and excerpt.', 'revisions-digest' ),
					'type'        => 'integer',
					'minimum'     => 0,
				],
				'authors'          => [
					'description' => __( 'Authors of the changes.', 'revisions-digest' ),
					'type'        => 'array',
					'items'       => [
						'type'       => 'object',
						'properties' => [
							'id'           => [
								'type' => 'integer',
							],
							'display_name' => [
								'type' => 'string',
							],
						],
					],
				],
				'time_ago'         => [
					'description' => __( 'Translated relative time of the latest change, eg. "3 hours ago". Empty when unknown.', 'revisions-digest' ),
					'type'        => 'string',
				],
				'modified_gmt'     => [
					'description' => __( 'Date of the latest change, as GMT.', 'revisions-digest' ),
					'type'        => [ 'string', 'null' ],
					'format'      => 'date-time',
				],
				'review_key'       => [
					'description' => __( 'Key of the change in its current state, to send to the reviewed route. Empty when the change cannot be marked.', 'revisions-digest' ),
					'type'        => 'string',
				],
				'reviewed'         => [
					'description' => __( 'Whether the current user marked the change reviewed. A later edit clears it.', 'revisions-digest' ),
					'type'        => 'boolean',
				],
				'group'            => [
					'description' => __( 'Group the change belongs to, when the results are grouped.', 'revisions-digest' ),
					'type'        => 'string',
				],
				'meta_changes'     => [
					'description' => __( 'Changes to terms, the featured image and tracked custom fields.', 'revisions-digest' ),
					'type'        => 'array',
					'items'       => [
						'type'       => 'object',
						'properties' => [
							'kind'        => [
								'description' => __( 'What changed.', 'revisions-digest' ),
								'type'        => 'string',
								'enum'        => [ 'terms', 'featured_image', 'meta' ],
							],
							'key'         => [
								'description' => __( 'Taxonomy slug, "_thumbnail_id" or custom field key.', 'revisions-digest' ),
								'type'        => 'string',
							],
							'label'       => [
								'description' => __( 'Display label.', 'revisions-digest' ),
								'type'        => 'string',
							],
							'description' => [
								'description' => __( 'Translated description of the change, eg. "added News; removed Events".', 'revisions-digest' ),
								'type'        => 'string',
							],
						],
					],
				],
				'group_label'      => [
					'description' => __( 'Readable name of the group, when the results are grouped.', 'revisions-digest' ),
					'type'        => 'string',
				],
			],
		];

		// Only while summaries are on, so the schema is unchanged otherwise.
		$schema['properties'] = AI_Summaries::add_to_rest_schema( $schema['properties'] );

		return $schema;
	}

	/**
	 * Get the site's date format.
	 *
	 * @since 1.1.0
	 *
	 * @return string The date format, or a default when the option is not a string.
	 */
	private static function get_date_format(): string {
		$format = get_option( 'date_format' );

		return is_string( $format ) && '' !== $format ? $format : 'F j, Y';
	}

	/**
	 * Get a readable name for a group key.
	 *
	 * @since 1.1.0
	 *
	 * @param string $group_by The grouping method.
	 * @param string $group    The group key: a date, a user ID or a list of term names.
	 * @return string The group's name.
	 */
	public static function get_group_label( string $group_by, string $group ): string {
		switch ( $group_by ) {
			case Digest::GROUP_BY_DATE:
				$label = '' === $group ? '' : mysql2date( self::get_date_format(), $group . ' 00:00:00' );

				return is_string( $label ) && '' !== $label ? $label : __( 'Unknown date', 'revisions-digest' );

			case Digest::GROUP_BY_USER:
				$names = Digest::get_author_names( [ (int) $group ] );

				return $names[ (int) $group ] ?? __( 'Unknown author', 'revisions-digest' );

			case Digest::GROUP_BY_TAXONOMY:
				return 'uncategorized' === $group ? __( 'No terms', 'revisions-digest' ) : $group;

			default:
				return $group;
		}
	}
}
