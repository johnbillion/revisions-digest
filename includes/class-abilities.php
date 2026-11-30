<?php
/**
 * Abilities API integration for Revisions Digest.
 *
 * @package revisions-digest
 */

declare( strict_types=1 );

namespace RevisionsDigest;

defined( 'ABSPATH' ) || exit;

use WP_Error;

/**
 * Registers the digest with the Abilities API, so AI agents and MCP clients
 * can discover and read it.
 *
 * @since 1.1.0
 */
final class Abilities {

	/**
	 * Ability category slug.
	 *
	 * @var string
	 */
	const CATEGORY = 'revisions-digest';

	/**
	 * Name of the get-digest ability.
	 *
	 * @var string
	 */
	const GET_DIGEST = 'revisions-digest/get-digest';

	/**
	 * Hook the registrations, when the Abilities API is available.
	 *
	 * @since 1.1.0
	 *
	 * @return void
	 */
	public static function init(): void {
		if ( ! function_exists( 'wp_register_ability' ) ) {
			return;
		}

		add_action( 'wp_abilities_api_categories_init', [ self::class, 'register_category' ] );
		add_action( 'wp_abilities_api_init', [ self::class, 'register_abilities' ] );
	}

	/**
	 * Register the ability category.
	 *
	 * @since 1.1.0
	 *
	 * @return void
	 */
	public static function register_category(): void {
		// init() checks for the Abilities API, but the category function is
		// checked on its own too, so this stays safe if called directly.
		if ( ! function_exists( 'wp_register_ability_category' ) ) {
			return;
		}

		wp_register_ability_category(
			self::CATEGORY,
			[
				'label'       => __( 'Revisions Digest', 'revisions-digest' ),
				'description' => __( 'Read summaries of recent content changes.', 'revisions-digest' ),
			]
		);
	}

	/**
	 * Register the abilities.
	 *
	 * @since 1.1.0
	 *
	 * @return void
	 */
	public static function register_abilities(): void {
		if ( ! function_exists( 'wp_register_ability' ) ) {
			return;
		}

		wp_register_ability(
			self::GET_DIGEST,
			[
				'label'               => __( 'Get content changes digest', 'revisions-digest' ),
				'description'         => __( 'Lists the content changes made in the last day, week or month, with a diff of each change, its authors and links to the post. Only includes posts the current user can edit.', 'revisions-digest' ),
				'category'            => self::CATEGORY,
				'input_schema'        => self::get_input_schema(),
				'output_schema'       => self::get_output_schema(),
				'execute_callback'    => [ self::class, 'get_digest' ],
				'permission_callback' => [ self::class, 'can_get_digest' ],
				'meta'                => [
					// Read by the MCP adapter, which exposes public abilities on its default server.
					'mcp'          => [
						'public' => true,
					],
					// Core's own flag since 7.1, set alongside show_in_rest for 6.9 and 7.0.
					'public'       => true,
					'show_in_rest' => true,
					'annotations'  => [
						'readonly'    => true,
						'destructive' => false,
						'idempotent'  => true,
					],
				],
			]
		);
	}

	/**
	 * Get the input schema of the get-digest ability.
	 *
	 * Matches the `period`, `group_by` and `mine` parameters of the REST route.
	 *
	 * @since 1.1.0
	 *
	 * @return array<string, mixed> Input schema.
	 */
	public static function get_input_schema(): array {
		return [
			'type'                 => 'object',
			'default'              => [],
			'additionalProperties' => false,
			'properties'           => [
				'period'   => [
					'description' => __( 'Time period for the digest.', 'revisions-digest' ),
					'type'        => 'string',
					'default'     => Digest::PERIOD_WEEK,
					'enum'        => Digest::PERIODS,
				],
				'group_by' => [
					'description' => __( 'How to group the results.', 'revisions-digest' ),
					'type'        => 'string',
					'default'     => Digest::GROUP_BY_POST,
					'enum'        => Digest::GROUPINGS,
				],
				'mine'     => [
					'description' => __( 'Only include changes other people made to the current user\'s content.', 'revisions-digest' ),
					'type'        => 'boolean',
					'default'     => false,
				],
			],
		];
	}

	/**
	 * Get the output schema of the get-digest ability.
	 *
	 * @since 1.1.0
	 *
	 * @return array<string, mixed> Output schema.
	 */
	public static function get_output_schema(): array {
		return [
			'type'       => 'object',
			'properties' => [
				'period'   => [
					'description' => __( 'Time period covered by the digest.', 'revisions-digest' ),
					'type'        => 'string',
					'enum'        => Digest::PERIODS,
				],
				'group_by' => [
					'description' => __( 'How the changes are grouped.', 'revisions-digest' ),
					'type'        => 'string',
					'enum'        => Digest::GROUPINGS,
				],
				'mine'     => [
					'description' => __( 'Whether the digest is limited to changes other people made to the current user\'s content.', 'revisions-digest' ),
					'type'        => 'boolean',
				],
				'changes'  => [
					'description' => __( 'Content changes in the period.', 'revisions-digest' ),
					'type'        => 'array',
					'items'       => Change_Formatter::get_item_schema(),
				],
				'count'    => [
					'description' => __( 'Number of changes.', 'revisions-digest' ),
					'type'        => 'integer',
				],
				'total'    => [
					'description' => __( 'Number of changes. The same as count, since the output is not paged.', 'revisions-digest' ),
					'type'        => 'integer',
				],
				'omitted'  => [
					'description' => __( 'Upper bound on the changes left out of the digest because a query reached its limit. Counted for the whole site.', 'revisions-digest' ),
					'type'        => 'integer',
					'minimum'     => 0,
				],
			],
		];
	}

	/**
	 * Check whether the current user can get the digest.
	 *
	 * Same check as REST_Controller::get_items_permissions_check().
	 *
	 * @since 1.1.0
	 *
	 * @return bool|WP_Error True when allowed, WP_Error otherwise.
	 */
	public static function can_get_digest() {
		if ( ! is_user_logged_in() ) {
			return new WP_Error(
				'revisions_digest_not_logged_in',
				__( 'You must be logged in to read the digest.', 'revisions-digest' )
			);
		}

		if ( ! current_user_can_view_digest() ) {
			return new WP_Error(
				'revisions_digest_forbidden',
				__( 'You do not have permission to read the digest.', 'revisions-digest' )
			);
		}

		return true;
	}

	/**
	 * Execute the get-digest ability.
	 *
	 * Returns the changes in the period the current user can edit, formatted
	 * as the REST route formats them, up to the revisions_digest_max_posts
	 * limit of each digest query.
	 *
	 * @since 1.1.0
	 *
	 * @param mixed $input Ability input, as described by get_input_schema().
	 * @return array<string, mixed> The digest, as described by get_output_schema().
	 *
	 * @phpstan-return RevisionsDigestResponse
	 */
	public static function get_digest( $input = null ): array {
		$input    = is_array( $input ) ? $input : [];
		$period   = isset( $input['period'] ) && is_string( $input['period'] ) ? $input['period'] : Digest::PERIOD_WEEK;
		$group_by = isset( $input['group_by'] ) && is_string( $input['group_by'] ) ? $input['group_by'] : Digest::GROUP_BY_POST;
		$mine     = true === ( $input['mine'] ?? false );

		// "My content" is always the current user's, never another user's.
		$digest  = new Digest( $period, $group_by, null, $mine ? [ 'mine' => get_current_user_id() ] : [] );
		$changes = Change_Formatter::format_all(
			Change_Formatter::flatten( Digest::filter_for_user( $digest->get_changes() ) ),
			$group_by
		);

		return [
			'period'   => $period,
			'group_by' => $group_by,
			'mine'     => $mine,
			'changes'  => $changes,
			'count'    => count( $changes ),
			'total'    => count( $changes ),
			'omitted'  => $digest->get_omitted_count(),
		];
	}
}
