<?php
/**
 * Per-subscription scope for email digests.
 *
 * A subscription can narrow its digest to some post types, some authors, and
 * its own watch list of posts and terms. Each part left empty falls back to
 * the site-wide setting, so a subscription with no scope gets the same digest
 * as before scopes existed.
 *
 * @package revisions-digest
 * @since   1.1.0
 */

declare( strict_types=1 );

namespace RevisionsDigest;

defined( 'ABSPATH' ) || exit;

use WP_Error;
use WP_Post_Type;
use WP_Taxonomy;
use WP_Term;
use WP_User;

/**
 * Most items each list in a subscription scope may hold.
 *
 * @since 1.1.0
 */
const SCOPE_MAX_ITEMS = 50;

/**
 * Get an empty subscription scope.
 *
 * @since 1.1.0
 *
 * @return array{post_types: string[], authors: int[], post_ids: int[], term_ids: int[], mine: bool} The empty scope.
 */
function get_empty_subscription_scope(): array {
	return [
		'post_types' => [],
		'authors'    => [],
		'post_ids'   => [],
		'term_ids'   => [],
		'mine'       => false,
	];
}

/**
 * Get the scope stored on a subscription.
 *
 * Reads what was stored without checking it against the site or the owner's
 * permissions; {@see get_subscription_digest_scope()} does that when a digest
 * is built.
 *
 * @since 1.1.0
 *
 * @param mixed $subscription The subscription data.
 * @return array{post_types: string[], authors: int[], post_ids: int[], term_ids: int[], mine: bool} The scope.
 */
function get_subscription_scope( $subscription ): array {
	$scope  = get_empty_subscription_scope();
	$stored = is_array( $subscription ) && isset( $subscription['scope'] ) && is_array( $subscription['scope'] ) ? $subscription['scope'] : [];

	foreach ( (array) ( $stored['post_types'] ?? [] ) as $post_type ) {
		if ( is_string( $post_type ) && '' !== $post_type ) {
			$scope['post_types'][] = $post_type;
		}
	}

	foreach ( [ 'authors', 'post_ids', 'term_ids' ] as $key ) {
		foreach ( (array) ( $stored[ $key ] ?? [] ) as $id ) {
			if ( is_numeric( $id ) && (int) $id > 0 ) {
				$scope[ $key ][] = (int) $id;
			}
		}
	}

	$scope['mine'] = true === ( $stored['mine'] ?? false );

	return $scope;
}

/**
 * Determine whether a subscription scope narrows the digest at all.
 *
 * @since 1.1.0
 *
 * @param array<string, mixed> $scope A scope from {@see get_subscription_scope()}.
 * @return bool Whether every part of the scope is empty.
 */
function is_subscription_scope_empty( array $scope ): bool {
	foreach ( get_empty_subscription_scope() as $key => $empty ) {
		if ( ! empty( $scope[ $key ] ) ) {
			return false;
		}
	}

	return true;
}

/**
 * Get the post types a user may limit a subscription to.
 *
 * A subscription can only narrow the digest, so the choices are the site-wide
 * digest post types the user can edit.
 *
 * @since 1.1.0
 *
 * @param int $user_id The user ID.
 * @return array<string, string> Post type labels keyed by slug.
 */
function get_scope_post_type_choices( int $user_id ): array {
	$choices = [];

	foreach ( Digest::get_post_types() as $post_type ) {
		$object     = get_post_type_object( $post_type );
		$capability = $object instanceof WP_Post_Type ? ( $object->cap->edit_posts ?? null ) : null;

		if ( $object instanceof WP_Post_Type && is_string( $capability ) && user_can( $user_id, $capability ) ) {
			$choices[ $post_type ] = is_string( $object->labels->name ?? null ) ? $object->labels->name : $post_type;
		}
	}

	return $choices;
}

/**
 * Get the users a subscription can be limited to.
 *
 * @since 1.1.0
 *
 * @return array<int, string> Display names keyed by user ID.
 */
function get_scope_author_choices(): array {
	$users = get_users(
		[
			'capability__in' => get_view_capabilities(),
			'orderby'        => 'display_name',
			'number'         => 200,
			'fields'         => [ 'ID', 'display_name' ],
		]
	);

	$choices = [];
	foreach ( $users as $user ) {
		$user_id = is_object( $user ) && isset( $user->ID ) && is_numeric( $user->ID ) ? (int) $user->ID : 0;
		$name    = is_object( $user ) && isset( $user->display_name ) && is_string( $user->display_name ) ? $user->display_name : '';
		if ( $user_id > 0 ) {
			$choices[ $user_id ] = $name;
		}
	}

	return $choices;
}

/**
 * Determine whether a user may be picked as a scope author.
 *
 * Matches the users offered by {@see get_scope_author_choices()}: those who can
 * view the digest. Anyone else is refused, so a scope cannot be used to look
 * up the display name of an arbitrary user ID.
 *
 * @since 1.1.0
 *
 * @param int $user_id The user ID.
 * @return bool Whether the user may be picked.
 */
function is_scope_author_allowed( int $user_id ): bool {
	$user = $user_id > 0 ? get_userdata( $user_id ) : false;

	return $user instanceof WP_User && user_can_view_digest( $user );
}

/**
 * Determine whether a term may be watched by a subscription.
 *
 * The term must be in a public taxonomy whose terms the owner can assign, so
 * internal taxonomies such as navigation menus are left out.
 *
 * @since 1.1.0
 *
 * @param int $term_id  The term ID.
 * @param int $owner_id The ID of the user who owns the subscription.
 * @return bool Whether the term may be watched.
 */
function is_scope_term_allowed( int $term_id, int $owner_id ): bool {
	$term = get_term( $term_id );
	if ( ! $term instanceof WP_Term ) {
		return false;
	}

	$taxonomy   = get_taxonomy( $term->taxonomy );
	$capability = $taxonomy instanceof WP_Taxonomy ? ( $taxonomy->cap->assign_terms ?? null ) : null;

	return $taxonomy instanceof WP_Taxonomy && $taxonomy->public && is_string( $capability ) && user_can( $owner_id, $capability );
}

/**
 * Keep the stored scope values a form could not show.
 *
 * The widget form only offers post types and authors the viewer can pick, so
 * a stored post type that has since left the site-wide list, or an author who
 * was demoted or is past the end of the author list, would be missing from a
 * submitted form and silently dropped. Dropping them could widen the
 * subscription back to the site-wide setting, so they are carried over.
 *
 * @since 1.1.0
 *
 * @param array<string, mixed> $submitted The submitted scope, from {@see get_submitted_subscription_scope()}.
 * @param array<string, mixed> $stored    The stored scope, from {@see get_subscription_scope()}.
 * @param int                  $viewer_id The ID of the user the form was shown to.
 * @return array<string, mixed> The submitted scope with the hidden stored values added.
 */
function keep_hidden_scope_values( array $submitted, array $stored, int $viewer_id ): array {
	$stored = get_subscription_scope( [ 'scope' => $stored ] );
	$shown  = [
		'post_types' => array_map( 'strval', array_keys( get_scope_post_type_choices( $viewer_id ) ) ),
		'authors'    => array_map( 'intval', array_keys( get_scope_author_choices() ) ),
	];

	foreach ( $shown as $key => $choices ) {
		$hidden = array_values( array_diff( $stored[ $key ], $choices ) );
		if ( [] === $hidden ) {
			continue;
		}

		$items             = split_scope_list( $submitted[ $key ] ?? [] );
		$submitted[ $key ] = array_values( array_unique( array_merge( $items, array_map( 'strval', $hidden ) ) ) );
	}

	return $submitted;
}

/**
 * Split a submitted list into its items.
 *
 * @since 1.1.0
 *
 * @param mixed $value An array, or a comma-separated string.
 * @return string[] The trimmed, non-empty items.
 */
function split_scope_list( $value ): array {
	if ( is_string( $value ) ) {
		$value = explode( ',', $value );
	}

	if ( ! is_array( $value ) ) {
		return [];
	}

	$items = [];
	foreach ( $value as $item ) {
		if ( is_scalar( $item ) ) {
			$item = trim( (string) $item );
			if ( '' !== $item ) {
				$items[] = $item;
			}
		}
	}

	return array_values( array_unique( $items ) );
}

/**
 * Parse a submitted list of IDs.
 *
 * @since 1.1.0
 *
 * @param mixed $value An array, or a comma-separated string.
 * @return int[]|null The IDs, or null if an item is not a positive whole number.
 */
function parse_scope_ids( $value ): ?array {
	$ids = [];

	foreach ( split_scope_list( $value ) as $item ) {
		if ( ! ctype_digit( $item ) || (int) $item < 1 ) {
			return null;
		}
		$ids[] = (int) $item;
	}

	return array_values( array_unique( $ids ) );
}

/**
 * Validate and sanitize a submitted subscription scope.
 *
 * Every new item is checked against the subscription's owner, not the user
 * submitting it, because the digest is built for the owner. A scope that
 * names anything the owner cannot use is rejected as a whole rather than
 * trimmed, because dropping the only item of a list would quietly widen the
 * subscription back to the site-wide setting.
 *
 * Items already in the stored scope are kept without checking them again, so
 * a watched post the owner can no longer edit, or an author who was since
 * demoted, does not block an unrelated change. Such items never widen the
 * digest: they match nothing the owner cannot see.
 *
 * @since 1.1.0
 *
 * @param mixed                $value    The submitted scope: `post_types`, `authors`, `post_ids` and
 *                                       `term_ids`, each an array or a comma-separated string.
 * @param int                  $owner_id The ID of the user who owns the subscription.
 * @param array<string, mixed> $stored   Optional. The scope stored on the subscription, from
 *                                       {@see get_subscription_scope()}.
 * @return array{post_types: string[], authors: int[], post_ids: int[], term_ids: int[], mine: bool}|WP_Error The scope, or an error.
 */
function sanitize_subscription_scope( $value, int $owner_id, array $stored = [] ) {
	$stored = get_subscription_scope( [ 'scope' => $stored ] );
	$scope  = get_empty_subscription_scope();

	if ( null === $value || '' === $value ) {
		return $scope;
	}

	if ( ! is_array( $value ) ) {
		return new WP_Error( 'invalid_scope', __( 'The subscription scope is not valid.', 'revisions-digest' ) );
	}

	$post_types = array_map( 'sanitize_key', split_scope_list( $value['post_types'] ?? [] ) );
	$authors    = parse_scope_ids( $value['authors'] ?? [] );
	$post_ids   = parse_scope_ids( $value['post_ids'] ?? [] );
	$term_ids   = parse_scope_ids( $value['term_ids'] ?? [] );

	foreach ( [ $post_types, $authors, $post_ids, $term_ids ] as $list ) {
		if ( is_array( $list ) && count( $list ) > SCOPE_MAX_ITEMS ) {
			return new WP_Error(
				'scope_too_large',
				sprintf(
					/* translators: %d: maximum number of items. */
					__( 'Each part of a subscription scope can list up to %d items.', 'revisions-digest' ),
					SCOPE_MAX_ITEMS
				)
			);
		}
	}

	$allowed_types = get_scope_post_type_choices( $owner_id );
	foreach ( $post_types as $post_type ) {
		if ( ! isset( $allowed_types[ $post_type ] ) && ! in_array( $post_type, $stored['post_types'], true ) ) {
			return new WP_Error( 'invalid_scope_post_type', __( 'One or more of the selected content types cannot be included in this subscription.', 'revisions-digest' ) );
		}
	}

	// One message for a missing user and one that cannot be picked, so IDs cannot be probed.
	$author_error = new WP_Error( 'invalid_scope_author', __( 'One or more of the selected authors cannot be chosen.', 'revisions-digest' ) );
	if ( null === $authors ) {
		return $author_error;
	}
	foreach ( $authors as $author_id ) {
		if ( ! is_scope_author_allowed( $author_id ) && ! in_array( $author_id, $stored['authors'], true ) ) {
			return $author_error;
		}
	}

	if ( null === $post_ids ) {
		return new WP_Error( 'invalid_scope_post', __( 'Watched post IDs must be a comma-separated list of numbers.', 'revisions-digest' ) );
	}
	foreach ( $post_ids as $post_id ) {
		// The same message for a missing post and one the owner cannot edit, so it reveals nothing.
		if ( in_array( $post_id, $stored['post_ids'], true ) ) {
			continue;
		}
		if ( ! get_post( $post_id ) || ! user_can( $owner_id, 'edit_post', $post_id ) ) {
			return new WP_Error( 'invalid_scope_post', __( 'One or more of the watched posts do not exist or cannot be edited by the subscription owner.', 'revisions-digest' ) );
		}
	}

	if ( null === $term_ids ) {
		return new WP_Error( 'invalid_scope_term', __( 'Watched term IDs must be a comma-separated list of numbers.', 'revisions-digest' ) );
	}
	foreach ( $term_ids as $term_id ) {
		// The same message for a missing term and one that cannot be watched, so it reveals nothing.
		if ( ! in_array( $term_id, $stored['term_ids'], true ) && ! is_scope_term_allowed( $term_id, $owner_id ) ) {
			return new WP_Error( 'invalid_scope_term', __( 'One or more of the watched terms cannot be chosen.', 'revisions-digest' ) );
		}
	}

	$scope['post_types'] = array_values( $post_types );
	$scope['authors']    = $authors;
	$scope['post_ids']   = $post_ids;
	$scope['term_ids']   = $term_ids;
	$scope['mine']       = in_array( $value['mine'] ?? false, [ true, 1, '1', 'true', 'on' ], true );

	return $scope;
}

/**
 * Get the scope a subscription's digest is built with.
 *
 * Turns the stored scope into the `$scope` argument of {@see Digest}. Parts
 * left empty fall back to the site-wide settings. Post types are checked again
 * here, because the site-wide types or the owner's role may have changed since
 * the scope was saved; a scope whose post types are all gone includes nothing
 * rather than widening to the site-wide types.
 *
 * @since 1.1.0
 *
 * @param array<mixed> $subscription The subscription data.
 * @return array<string, mixed> The digest scope.
 */
function get_subscription_digest_scope( array $subscription ): array {
	$scope        = get_subscription_scope( $subscription );
	$digest_scope = [];

	if ( [] !== $scope['post_types'] ) {
		$allowed                    = get_scope_post_type_choices( get_subscription_owner_id( $subscription ) );
		$digest_scope['post_types'] = array_values( array_intersect( $scope['post_types'], array_keys( $allowed ) ) );
	}

	if ( [] !== $scope['authors'] ) {
		$digest_scope['authors'] = $scope['authors'];
	}

	if ( [] !== $scope['post_ids'] || [] !== $scope['term_ids'] ) {
		$digest_scope['watch'] = [
			'post_ids' => $scope['post_ids'],
			'term_ids' => $scope['term_ids'],
		];
	}

	// "My content" always means the owner's, whoever set it up.
	if ( $scope['mine'] ) {
		$digest_scope['mine'] = get_subscription_owner_id( $subscription );
	}

	/**
	 * Filters the scope a subscription's digest is built with.
	 *
	 * The result is passed to {@see Digest} as its `$scope` argument and can
	 * only narrow the digest: post types outside the site-wide list are dropped,
	 * the site-wide watch list still applies, and the digest is still limited
	 * to posts the owner can edit.
	 *
	 * @since 1.1.0
	 *
	 * @param array<string, mixed> $digest_scope The digest scope: `post_types`, `authors` and `watch`.
	 * @param array<mixed>         $subscription The subscription data.
	 */
	$filtered = apply_filters( 'revisions_digest_subscription_scope', $digest_scope, $subscription );

	if ( ! is_array( $filtered ) ) {
		return $digest_scope;
	}

	$clean = [];
	foreach ( $filtered as $key => $value ) {
		if ( is_string( $key ) ) {
			$clean[ $key ] = $value;
		}
	}

	return $clean;
}

/**
 * Describe a subscription's scope in a few words.
 *
 * @since 1.1.0
 *
 * @param mixed $subscription The subscription data.
 * @return string The description.
 */
function get_subscription_scope_summary( $subscription ): string {
	$scope = get_subscription_scope( $subscription );

	if ( is_subscription_scope_empty( $scope ) ) {
		return __( 'All tracked content', 'revisions-digest' );
	}

	$parts = [];

	if ( $scope['mine'] ) {
		$parts[] = get_subscription_owner_id( $subscription ) === get_current_user_id()
			? __( 'Others\' changes to my content', 'revisions-digest' )
			: __( 'Others\' changes to the owner\'s content', 'revisions-digest' );
	}

	if ( [] !== $scope['post_types'] ) {
		$labels = [];
		foreach ( $scope['post_types'] as $post_type ) {
			$object   = get_post_type_object( $post_type );
			$labels[] = $object instanceof WP_Post_Type && is_string( $object->labels->name ?? null ) ? $object->labels->name : $post_type;
		}
		$parts[] = implode( ', ', $labels );
	}

	if ( [] !== $scope['authors'] ) {
		// Only name users who can still be picked, whatever was stored.
		$names = Digest::get_author_names( array_values( array_filter( $scope['authors'], __NAMESPACE__ . '\is_scope_author_allowed' ) ) );
		/* translators: %s: comma-separated list of author names. */
		$parts[] = sprintf( __( 'by %s', 'revisions-digest' ), implode( ', ', $names ? $names : [ __( 'unknown authors', 'revisions-digest' ) ] ) );
	}

	$watched = count( $scope['post_ids'] ) + count( $scope['term_ids'] );
	if ( $watched > 0 ) {
		/* translators: %d: number of watched posts and terms. */
		$parts[] = sprintf( _n( '%d watched item', '%d watched items', $watched, 'revisions-digest' ), $watched );
	}

	return implode( '; ', $parts );
}

/**
 * Read a subscription scope from submitted form fields.
 *
 * @since 1.1.0
 *
 * @param array<mixed> $fields The submitted fields, unslashed.
 * @return array<string, mixed>|null The raw scope for sanitize_subscription_scope(),
 *                                   or null if the form did not include the scope fields.
 */
function get_submitted_subscription_scope( array $fields ): ?array {
	if ( empty( $fields['scope_fields'] ) ) {
		return null;
	}

	$scope = [];
	foreach ( array_keys( get_empty_subscription_scope() ) as $key ) {
		$scope[ $key ] = $fields[ $key ] ?? [];
	}

	return $scope;
}

/**
 * Render the scope fields of a subscription form.
 *
 * @since 1.1.0
 *
 * @param string $prefix The prefix for the field IDs.
 * @return void
 */
function render_subscription_scope_fields( string $prefix ): void {
	$post_types = get_scope_post_type_choices( get_current_user_id() );
	$authors    = get_scope_author_choices();
	?>
	<details class="revisions-digest-scope">
		<summary><?php esc_html_e( 'Limit what this subscription includes (optional)', 'revisions-digest' ); ?></summary>
		<input type="hidden" name="scope_fields" value="1" />
		<p class="description"><?php esc_html_e( 'Leave a part empty to use the site-wide setting.', 'revisions-digest' ); ?></p>
		<?php if ( $post_types ) : ?>
			<fieldset class="revisions-digest-scope-post-types">
				<legend><?php esc_html_e( 'Content types', 'revisions-digest' ); ?></legend>
				<?php foreach ( $post_types as $slug => $label ) : ?>
					<label><input type="checkbox" name="post_types[]" value="<?php echo esc_attr( $slug ); ?>" /> <?php echo esc_html( $label ); ?></label>
				<?php endforeach; ?>
			</fieldset>
		<?php endif; ?>
		<?php if ( $authors ) : ?>
			<p>
				<label for="<?php echo esc_attr( $prefix ); ?>-authors"><?php esc_html_e( 'Authors:', 'revisions-digest' ); ?></label>
				<select id="<?php echo esc_attr( $prefix ); ?>-authors" name="authors[]" multiple size="<?php echo esc_attr( (string) min( 4, count( $authors ) ) ); ?>" aria-describedby="<?php echo esc_attr( $prefix ); ?>-authors-help">
					<?php foreach ( $authors as $user_id => $name ) : ?>
						<option value="<?php echo esc_attr( (string) $user_id ); ?>"><?php echo esc_html( $name ); ?></option>
					<?php endforeach; ?>
				</select>
				<span id="<?php echo esc_attr( $prefix ); ?>-authors-help" class="description"><?php esc_html_e( 'Only changes by these authors.', 'revisions-digest' ); ?></span>
			</p>
		<?php endif; ?>
		<p>
			<label class="revisions-digest-scope-mine"><input type="checkbox" name="mine" value="1" /> <?php esc_html_e( 'Only changes other people made to my content', 'revisions-digest' ); ?></label>
		</p>
		<p>
			<label for="<?php echo esc_attr( $prefix ); ?>-post-ids"><?php esc_html_e( 'Watch post IDs:', 'revisions-digest' ); ?></label>
			<input type="text" id="<?php echo esc_attr( $prefix ); ?>-post-ids" name="post_ids" inputmode="numeric" placeholder="<?php esc_attr_e( 'e.g. 12, 34', 'revisions-digest' ); ?>" />
		</p>
		<p>
			<label for="<?php echo esc_attr( $prefix ); ?>-term-ids"><?php esc_html_e( 'Watch term IDs:', 'revisions-digest' ); ?></label>
			<input type="text" id="<?php echo esc_attr( $prefix ); ?>-term-ids" name="term_ids" inputmode="numeric" placeholder="<?php esc_attr_e( 'e.g. 7, 8', 'revisions-digest' ); ?>" aria-describedby="<?php echo esc_attr( $prefix ); ?>-watch-help" />
			<span id="<?php echo esc_attr( $prefix ); ?>-watch-help" class="description"><?php esc_html_e( 'Only these posts and the posts in these terms, within the site-wide watch list.', 'revisions-digest' ); ?></span>
		</p>
	</details>
	<?php
}

/**
 * Get the subscription fields returned to the widget after a save.
 *
 * @since 1.1.0
 *
 * @param array<mixed> $subscription The stored subscription.
 * @return array<string, mixed> The email, frequency, scope and scope summary.
 */
function get_subscription_response_fields( array $subscription ): array {
	return [
		'email'         => get_subscription_recipient( $subscription ),
		'frequency'     => $subscription['frequency'] ?? '',
		'scope'         => get_subscription_scope( $subscription ),
		'scope_summary' => get_subscription_scope_summary( $subscription ),
	];
}
