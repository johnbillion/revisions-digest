<?php
/**
 * Term, featured image and custom field changes.
 *
 * WordPress revisions hold the title, content and excerpt only. To show
 * other changes, each revision of a digest post type gets a snapshot of the
 * post's terms, featured image and tracked custom fields, stored as revision
 * meta when the revision is saved. The digest compares the snapshots on its
 * earliest and latest revisions.
 *
 * @package revisions-digest
 */

declare( strict_types=1 );

namespace RevisionsDigest;

defined( 'ABSPATH' ) || exit;

use WP_Post;

/**
 * Records and compares snapshots of a post's terms, featured image and custom fields.
 *
 * @since 1.1.0
 */
class Meta_Changes {

	/**
	 * Revision meta key holding the snapshot.
	 *
	 * @since 1.1.0
	 * @var string
	 */
	const SNAPSHOT_META = '_revisions_digest_snapshot';

	/**
	 * Snapshot format version.
	 *
	 * @since 1.1.0
	 * @var int
	 */
	const SNAPSHOT_VERSION = 1;

	/**
	 * Most characters of a value shown in a change description.
	 *
	 * @since 1.1.0
	 * @var int
	 */
	const MAX_VALUE_LENGTH = 200;

	/**
	 * Snapshots built while deciding to save a revision, keyed by post ID,
	 * for the revision saved right after.
	 *
	 * @since 1.1.0
	 * @var array<int, array{v: int, terms: array<string, array<int, string>>, thumbnail: array{id: int, title: string}, meta: array<string, string>}>
	 */
	private static array $pending = [];

	/**
	 * Hook into revision saving.
	 *
	 * @since 1.1.0
	 *
	 * @return void
	 */
	public static function init(): void {
		add_action( '_wp_put_post_revision', [ self::class, 'save_snapshot' ] );
		add_filter( 'wp_save_post_revision_post_has_changed', [ self::class, 'post_has_changed' ], 10, 3 );
	}

	/**
	 * Store a snapshot of the parent post on a newly saved revision.
	 *
	 * @since 1.1.0
	 *
	 * @param mixed $revision_id The revision ID.
	 * @return void
	 */
	public static function save_snapshot( $revision_id ): void {
		$revision = is_numeric( $revision_id ) ? get_post( (int) $revision_id ) : null;
		if ( ! $revision instanceof WP_Post || 'revision' !== $revision->post_type || wp_is_post_autosave( $revision ) ) {
			return;
		}

		$post = get_post( $revision->post_parent );
		if ( ! $post instanceof WP_Post || ! self::is_tracked_post_type( $post->post_type ) ) {
			return;
		}

		// Stored with the meta API rather than update_post_meta(), which would
		// write to the parent post when given a revision ID.
		$snapshot = self::$pending[ $post->ID ] ?? self::get_snapshot( $post );
		unset( self::$pending[ $post->ID ] );

		add_metadata( 'post', $revision->ID, self::SNAPSHOT_META, wp_slash( $snapshot ), true );
	}

	/**
	 * Save a revision when only terms, the featured image or a tracked field changed.
	 *
	 * Off by default: core compares only the title, content and excerpt, and
	 * every extra revision counts towards `WP_POST_REVISIONS`, so on a site
	 * that keeps few revisions, term-only saves would push out the content
	 * revisions the digest and the revisions screen rely on. With it off,
	 * snapshots still ride along on content revisions, so term changes saved
	 * with or before a content edit are reported.
	 *
	 * @since 1.1.0
	 *
	 * @param mixed $post_has_changed Whether core found a change.
	 * @param mixed $latest_revision  The latest revision.
	 * @param mixed $post             The post being saved.
	 * @return mixed Whether the post changed.
	 */
	public static function post_has_changed( $post_has_changed, $latest_revision, $post ) {
		if ( $post_has_changed || ! $latest_revision instanceof WP_Post || ! $post instanceof WP_Post ) {
			return $post_has_changed;
		}

		if ( ! self::is_tracked_post_type( $post->post_type ) ) {
			return $post_has_changed;
		}

		/**
		 * Filters whether a save that changes only terms, the featured image or
		 * a tracked custom field writes a revision.
		 *
		 * Each such revision counts towards `WP_POST_REVISIONS`, so on sites
		 * that keep few revisions it can push older content revisions out.
		 *
		 * @since 1.1.0
		 *
		 * @param bool    $enabled Whether to write the revision. Default false.
		 * @param WP_Post $post    The post being saved.
		 */
		if ( true !== apply_filters( 'revisions_digest_revision_on_meta_change', false, $post ) ) {
			return $post_has_changed;
		}

		// Without a snapshot to compare with, a change can't be told apart.
		$previous = self::get_stored_snapshot( $latest_revision );
		if ( null === $previous ) {
			return $post_has_changed;
		}

		$current = self::get_snapshot( $post );
		if ( self::get_fingerprint( $previous, $current ) === self::get_fingerprint( $current, $previous ) ) {
			return $post_has_changed;
		}

		// The revision is saved next; reuse the snapshot for it.
		self::$pending[ $post->ID ] = $current;

		return true;
	}

	/**
	 * Get the changes between the snapshots of two revisions.
	 *
	 * Nothing is reported when either revision has no snapshot, as for a
	 * revision saved before 1.1.0: what it held is unknown.
	 *
	 * @since 1.1.0
	 *
	 * @param WP_Post $earliest The earliest revision.
	 * @param WP_Post $latest   The latest revision.
	 * @return array<int, array<string, mixed>> {
	 *     Changed items, in a fixed order: terms by taxonomy, featured image, custom fields.
	 *
	 *     @type string   $kind    'terms', 'featured_image' or 'meta'.
	 *     @type string   $key     Taxonomy slug, '_thumbnail_id' or meta key.
	 *     @type string   $label   Display label.
	 *     @type string[] $added   Term names added. Terms only.
	 *     @type string[] $removed Term names removed. Terms only.
	 *     @type string   $before  Earlier value, empty when unset. Featured image and custom fields only.
	 *     @type string   $after   Later value, empty when unset. Featured image and custom fields only.
	 * }
	 *
	 * @phpstan-return list<RevisionsDigestMetaChange>
	 */
	public static function get_changes( WP_Post $earliest, WP_Post $latest ): array {
		update_meta_cache( 'post', [ $earliest->ID, $latest->ID ] );

		$before = self::get_stored_snapshot( $earliest );
		$after  = self::get_stored_snapshot( $latest );

		if ( null === $before || null === $after ) {
			return [];
		}

		$changes = [];

		$taxonomies = array_unique( array_merge( array_keys( $before['terms'] ), array_keys( $after['terms'] ) ) );
		sort( $taxonomies );

		foreach ( $taxonomies as $taxonomy ) {
			// A taxonomy only in one snapshot was registered or unregistered,
			// or added to or dropped from the tracked list, in between.
			if ( ! isset( $before['terms'][ $taxonomy ], $after['terms'][ $taxonomy ] ) ) {
				continue;
			}

			$old     = $before['terms'][ $taxonomy ];
			$new     = $after['terms'][ $taxonomy ];
			$added   = array_values( array_diff_key( $new, $old ) );
			$removed = array_values( array_diff_key( $old, $new ) );

			if ( ! $added && ! $removed ) {
				continue;
			}

			$taxonomy_object = get_taxonomy( $taxonomy );

			$changes[] = [
				'kind'    => 'terms',
				'key'     => $taxonomy,
				'label'   => $taxonomy_object ? to_string( $taxonomy_object->labels->name, $taxonomy ) : $taxonomy,
				'added'   => $added,
				'removed' => $removed,
			];
		}

		if ( $before['thumbnail']['id'] !== $after['thumbnail']['id'] ) {
			$changes[] = [
				'kind'   => 'featured_image',
				'key'    => '_thumbnail_id',
				'label'  => __( 'Featured image', 'revisions-digest' ),
				'before' => $before['thumbnail']['title'],
				'after'  => $after['thumbnail']['title'],
			];
		}

		$keys = array_unique( array_merge( array_keys( $before['meta'] ), array_keys( $after['meta'] ) ) );
		sort( $keys );

		foreach ( $keys as $key ) {
			$old = $before['meta'][ $key ] ?? '';
			$new = $after['meta'][ $key ] ?? '';

			// A key only in one snapshot was added to or dropped from the
			// tracked list in between, not necessarily changed.
			if ( $old === $new || ! isset( $before['meta'][ $key ], $after['meta'][ $key ] ) ) {
				continue;
			}

			$changes[] = [
				'kind'   => 'meta',
				'key'    => (string) $key,
				'label'  => (string) $key,
				'before' => $old,
				'after'  => $new,
			];
		}

		return $changes;
	}

	/**
	 * Take a snapshot of a post's terms, featured image and tracked custom fields.
	 *
	 * @since 1.1.0
	 *
	 * @param WP_Post $post The post.
	 * @return array{v: int, terms: array<string, array<int, string>>, thumbnail: array{id: int, title: string}, meta: array<string, string>} The snapshot.
	 */
	public static function get_snapshot( WP_Post $post ): array {
		$terms = [];

		foreach ( self::get_tracked_taxonomies( $post->post_type ) as $taxonomy ) {
			$post_terms = get_the_terms( $post->ID, $taxonomy );
			$names      = [];

			if ( is_array( $post_terms ) ) {
				foreach ( $post_terms as $term ) {
					// Names are stored with HTML entities; keep plain text, escaped on output.
					$names[ $term->term_id ] = wp_specialchars_decode( $term->name, ENT_QUOTES );
				}
			}

			ksort( $names );
			$terms[ $taxonomy ] = $names;
		}

		$thumbnail_id = post_type_supports( $post->post_type, 'thumbnail' ) ? (int) get_post_thumbnail_id( $post ) : 0;

		$meta = [];
		foreach ( self::get_tracked_meta_keys( $post->post_type ) as $key ) {
			$meta[ $key ] = self::meta_to_string( (array) get_post_meta( $post->ID, $key, false ) );
		}

		return [
			'v'         => self::SNAPSHOT_VERSION,
			'terms'     => $terms,
			'thumbnail' => [
				'id'    => $thumbnail_id,
				'title' => $thumbnail_id ? self::get_attachment_label( $thumbnail_id ) : '',
			],
			'meta'      => $meta,
		];
	}

	/**
	 * Get the taxonomies whose terms are tracked for a post type.
	 *
	 * Defaults to the public taxonomies with an admin UI.
	 *
	 * @since 1.1.0
	 *
	 * @param string $post_type Post type slug.
	 * @return string[] Taxonomy slugs.
	 */
	public static function get_tracked_taxonomies( string $post_type ): array {
		$taxonomies = [];

		foreach ( get_object_taxonomies( $post_type, 'objects' ) as $taxonomy ) {
			if ( $taxonomy->public && $taxonomy->show_ui ) {
				$taxonomies[] = $taxonomy->name;
			}
		}

		/**
		 * Filters the taxonomies whose term changes are shown in the digest.
		 *
		 * @since 1.1.0
		 *
		 * @param string[] $taxonomies Taxonomy slugs. Default: public taxonomies with an admin UI.
		 * @param string   $post_type  Post type slug.
		 */
		$taxonomies = apply_filters( 'revisions_digest_tracked_taxonomies', $taxonomies, $post_type );

		return array_values( array_filter( self::to_strings( (array) $taxonomies ), 'taxonomy_exists' ) );
	}

	/**
	 * Get the custom field keys tracked for a post type.
	 *
	 * Defaults to meta registered with `revisions_enabled` (WordPress 6.4+),
	 * leaving out protected keys (starting with an underscore) and core's
	 * footnotes, which are shown as part of the content. Keys added with the
	 * filter are used as given, protected or not.
	 *
	 * @since 1.1.0
	 *
	 * @param string $post_type Post type slug.
	 * @return string[] Meta keys.
	 */
	public static function get_tracked_meta_keys( string $post_type ): array {
		$keys       = [];
		$registered = array_merge( get_registered_meta_keys( 'post', '' ), get_registered_meta_keys( 'post', $post_type ) );

		foreach ( $registered as $key => $args ) {
			$key = (string) $key;
			if ( ! empty( $args['revisions_enabled'] ) && 'footnotes' !== $key && ! is_protected_meta( $key, 'post' ) ) {
				$keys[] = $key;
			}
		}

		/**
		 * Filters the custom field keys whose changes are shown in the digest.
		 *
		 * Values are shown to every user who can edit the post, so do not add
		 * keys that hold secrets.
		 *
		 * @since 1.1.0
		 *
		 * @param string[] $keys      Meta keys. Default: unprotected keys registered with `revisions_enabled`.
		 * @param string   $post_type Post type slug.
		 */
		$keys = apply_filters( 'revisions_digest_tracked_meta_keys', $keys, $post_type );

		return array_values( array_unique( array_filter( self::to_strings( (array) $keys ) ) ) );
	}

	/**
	 * Keep the scalar values of a filtered list, as strings.
	 *
	 * @since 1.1.0
	 *
	 * @param array<mixed> $values Values from a filter.
	 * @return string[] The scalar values as strings.
	 */
	private static function to_strings( array $values ): array {
		$strings = [];

		foreach ( $values as $value ) {
			if ( is_scalar( $value ) ) {
				$strings[] = (string) $value;
			}
		}

		return $strings;
	}

	/**
	 * Render the changes as an HTML section.
	 *
	 * @since 1.1.0
	 *
	 * @param array<mixed> $changes     Changes from {@see Meta_Changes::get_changes()}.
	 * @param string       $heading_tag Heading element for the section title.
	 * @return string Escaped HTML, or an empty string when there are no changes.
	 */
	public static function render_html( array $changes, string $heading_tag = 'h4' ): string {
		$items = '';

		foreach ( $changes as $change ) {
			if ( ! is_array( $change ) ) {
				continue;
			}

			$text = self::describe( $change );
			if ( '' === $text ) {
				continue;
			}

			$items .= sprintf(
				'<li><strong>%1$s:</strong> %2$s</li>',
				esc_html( is_scalar( $change['label'] ?? null ) ? (string) $change['label'] : '' ),
				esc_html( $text )
			);
		}

		if ( '' === $items ) {
			return '';
		}

		$heading_tag = in_array( $heading_tag, [ 'h3', 'h4' ], true ) ? $heading_tag : 'h4';

		return sprintf(
			'<%1$s>%2$s</%1$s><ul class="revisions-digest-meta-changes">%3$s</ul>',
			$heading_tag,
			esc_html__( 'Terms, featured image and fields', 'revisions-digest' ),
			$items
		);
	}

	/**
	 * Describe one change in a sentence.
	 *
	 * @since 1.1.0
	 *
	 * @param array<mixed> $change A change from {@see Meta_Changes::get_changes()}.
	 * @return string Unescaped text.
	 */
	public static function describe( array $change ): string {
		if ( 'terms' === ( $change['kind'] ?? '' ) ) {
			$parts   = [];
			$added   = self::to_strings( (array) ( $change['added'] ?? [] ) );
			$removed = self::to_strings( (array) ( $change['removed'] ?? [] ) );

			if ( $added ) {
				/* translators: %l: comma-separated list of term names */
				$parts[] = wp_sprintf( __( 'added %l', 'revisions-digest' ), $added );
			}
			if ( $removed ) {
				/* translators: %l: comma-separated list of term names */
				$parts[] = wp_sprintf( __( 'removed %l', 'revisions-digest' ), $removed );
			}

			/* translators: Separates the added and removed parts of a term change, eg. "added News; removed Events". */
			return implode( __( '; ', 'revisions-digest' ), $parts );
		}

		$before = self::shorten( is_scalar( $change['before'] ?? null ) ? (string) $change['before'] : '' );
		$after  = self::shorten( is_scalar( $change['after'] ?? null ) ? (string) $change['after'] : '' );

		if ( '' === $before && '' === $after ) {
			return '';
		}

		if ( '' === $before ) {
			/* translators: %s: The new value. */
			return sprintf( __( 'set to "%s"', 'revisions-digest' ), $after );
		}

		if ( '' === $after ) {
			/* translators: %s: The old value. */
			return sprintf( __( 'removed "%s"', 'revisions-digest' ), $before );
		}

		/* translators: 1: The old value, 2: The new value. */
		return sprintf( __( 'changed from "%1$s" to "%2$s"', 'revisions-digest' ), $before, $after );
	}

	/**
	 * Shorten a long value for display.
	 *
	 * @since 1.1.0
	 *
	 * @param string $value The value.
	 * @return string The value, cut to {@see Meta_Changes::MAX_VALUE_LENGTH} characters with an ellipsis.
	 */
	private static function shorten( string $value ): string {
		if ( mb_strlen( $value ) <= self::MAX_VALUE_LENGTH ) {
			return $value;
		}

		return rtrim( mb_substr( $value, 0, self::MAX_VALUE_LENGTH ) ) . "\u{2026}";
	}

	/**
	 * Whether a post type's revisions get snapshots.
	 *
	 * @since 1.1.0
	 *
	 * @param string $post_type Post type slug.
	 * @return bool
	 */
	private static function is_tracked_post_type( string $post_type ): bool {
		return in_array( $post_type, Digest::get_post_types(), true );
	}

	/**
	 * Read a revision's snapshot.
	 *
	 * @since 1.1.0
	 *
	 * @param WP_Post $revision The revision.
	 * @return array{v: int, terms: array<string, array<int, string>>, thumbnail: array{id: int, title: string}, meta: array<string, string>}|null The snapshot, or null when there is none.
	 */
	private static function get_stored_snapshot( WP_Post $revision ): ?array {
		$snapshot = get_metadata( 'post', $revision->ID, self::SNAPSHOT_META, true );

		if ( ! is_array( $snapshot ) || self::SNAPSHOT_VERSION !== ( $snapshot['v'] ?? null ) ) {
			return null;
		}

		$terms = [];
		foreach ( (array) ( $snapshot['terms'] ?? [] ) as $taxonomy => $names ) {
			$terms[ (string) $taxonomy ] = [];
			foreach ( (array) $names as $term_id => $name ) {
				$terms[ (string) $taxonomy ][ (int) $term_id ] = is_scalar( $name ) ? (string) $name : '';
			}
		}

		$thumbnail = (array) ( $snapshot['thumbnail'] ?? [] );
		$meta      = [];
		foreach ( (array) ( $snapshot['meta'] ?? [] ) as $key => $value ) {
			$meta[ (string) $key ] = is_scalar( $value ) ? (string) $value : '';
		}

		return [
			'v'         => self::SNAPSHOT_VERSION,
			'terms'     => $terms,
			'thumbnail' => [
				'id'    => is_numeric( $thumbnail['id'] ?? null ) ? (int) $thumbnail['id'] : 0,
				'title' => is_scalar( $thumbnail['title'] ?? null ) ? (string) $thumbnail['title'] : '',
			],
			'meta'      => $meta,
		];
	}

	/**
	 * Reduce a snapshot to what counts as a change: IDs and values, not names.
	 *
	 * A renamed term or attachment is not a change to the post. Only the
	 * taxonomies and keys also in the other snapshot count, so a change to
	 * what is tracked does not look like a change to the post.
	 *
	 * @since 1.1.0
	 *
	 * @param array{v: int, terms: array<string, array<int, string>>, thumbnail: array{id: int, title: string}, meta: array<string, string>} $snapshot A snapshot.
	 * @param array{v: int, terms: array<string, array<int, string>>, thumbnail: array{id: int, title: string}, meta: array<string, string>} $other    The snapshot it is compared with.
	 * @return string A comparable fingerprint.
	 */
	private static function get_fingerprint( array $snapshot, array $other ): string {
		$terms = array_map( 'array_keys', array_intersect_key( $snapshot['terms'], $other['terms'] ) );
		ksort( $terms );
		$meta = array_intersect_key( $snapshot['meta'], $other['meta'] );
		ksort( $meta );

		return (string) wp_json_encode( [ $terms, $snapshot['thumbnail']['id'], $meta ] );
	}

	/**
	 * Get a readable name for an attachment.
	 *
	 * @since 1.1.0
	 *
	 * @param int $attachment_id Attachment ID.
	 * @return string The title, else the file name, else "#ID".
	 */
	private static function get_attachment_label( int $attachment_id ): string {
		$title = get_post_field( 'post_title', $attachment_id, 'raw' );
		$title = is_string( $title ) ? wp_specialchars_decode( $title, ENT_QUOTES ) : '';
		if ( '' !== $title ) {
			return $title;
		}

		$file = get_attached_file( $attachment_id );

		return $file ? wp_basename( $file ) : '#' . $attachment_id;
	}

	/**
	 * Turn the values of a meta key into one string.
	 *
	 * @since 1.1.0
	 *
	 * @param array<mixed> $values Values from get_post_meta() with `$single` false.
	 * @return string The values joined with commas; arrays and objects as JSON.
	 */
	private static function meta_to_string( array $values ): string {
		$strings = [];

		foreach ( $values as $value ) {
			$strings[] = is_scalar( $value ) ? (string) $value : (string) wp_json_encode( $value );
		}

		return implode( ', ', $strings );
	}
}
