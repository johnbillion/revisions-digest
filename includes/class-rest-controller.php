<?php
/**
 * REST API Controller for Revisions Digest
 *
 * @package revisions-digest
 */

declare( strict_types=1 );

namespace RevisionsDigest;

defined( 'ABSPATH' ) || exit;

use WP_REST_Controller;
use WP_REST_Server;
use WP_REST_Request;
use WP_REST_Response;
use WP_Error;

/**
 * REST API controller for the Revisions Digest plugin.
 */
class REST_Controller extends WP_REST_Controller {

	/**
	 * Namespace for the REST API.
	 *
	 * @var string
	 */
	protected $namespace = 'revisions-digest/v1';

	/**
	 * Base route for the REST API.
	 *
	 * @var string
	 */
	protected $rest_base = 'digest';

	/**
	 * Register routes for the REST API.
	 *
	 * @return void
	 */
	public function register_routes(): void {
		register_rest_route(
			$this->namespace,
			'/' . $this->rest_base,
			[
				[
					'methods'             => WP_REST_Server::READABLE,
					'callback'            => [ $this, 'get_items' ],
					'permission_callback' => [ $this, 'get_items_permissions_check' ],
					'args'                => $this->get_collection_params(),
				],
				'schema' => [ $this, 'get_public_item_schema' ],
			]
		);
	}

	/**
	 * Check if a given request has access to get items.
	 *
	 * @param WP_REST_Request $request Full data about the request.
	 * @return bool|WP_Error True if the request has access, WP_Error otherwise.
	 */
	public function get_items_permissions_check( $request ) {
		if ( ! is_user_logged_in() ) {
			return new WP_Error(
				'rest_not_logged_in',
				__( 'You must be logged in to access this endpoint.', 'revisions-digest' ),
				[ 'status' => 401 ]
			);
		}

		if ( ! current_user_can_view_digest() ) {
			return new WP_Error(
				'rest_forbidden',
				__( 'You do not have permission to access this endpoint.', 'revisions-digest' ),
				[ 'status' => 403 ]
			);
		}

		return true;
	}

	/**
	 * Get a collection of digest items.
	 *
	 * @param WP_REST_Request $request Full data about the request.
	 * @return WP_REST_Response Response object.
	 */
	public function get_items( $request ): WP_REST_Response {
		$period   = $request->get_param( 'period' );
		$group_by = $request->get_param( 'group_by' );
		$page     = (int) $request->get_param( 'page' );
		$per_page = (int) $request->get_param( 'per_page' );

		$digest      = new Digest( $period, $group_by );
		$all_changes = Digest::filter_for_user( $digest->get_changes() );

		// Flatten grouped results into a flat list for pagination.
		// Non-default group_by modes return associative arrays of arrays.
		$flat_changes = [];
		foreach ( $all_changes as $key => $value ) {
			if ( isset( $value['post_id'] ) ) {
				// Already a flat change item.
				$flat_changes[] = $value;
			} else {
				// Grouped bucket — merge individual changes, tagging with group key.
				foreach ( $value as $change ) {
					// PHP turns numeric array keys (a user ID, a numeric term name) into ints.
					$change['group'] = (string) $key;
					$flat_changes[]  = $change;
				}
			}
		}

		$total   = count( $flat_changes );
		$pages   = (int) ceil( $total / $per_page );
		$offset  = ( $page - 1 ) * $per_page;
		$changes = array_slice( $flat_changes, $offset, $per_page );

		$response_data = [];

		foreach ( $changes as $change ) {
			$diffstat = get_change_diffstat( $change );
			$authors  = array_filter(
				array_map(
					function ( int $user_id ) {
						$user = get_userdata( $user_id );
						if ( ! $user ) {
								return false;
						}

						return [
							'id'           => $user_id,
							'display_name' => $user->display_name,
						];
					},
					$change['authors']
				)
			);

			// False when the post was deleted while its cached entry is still served.
			$post_url = get_permalink( $change['post_id'] );

			// Empty for added and removed entries, and when the user cannot edit the post.
			$revision_url = get_change_revision_url( $change );

			$item = [
				'post_id'          => $change['post_id'],
				'type'             => $change['type'] ?? 'modified',
				'post_title'       => get_the_title( $change['post_id'] ),
				'post_url'         => false === $post_url ? null : $post_url,
				'edit_url'         => get_edit_post_link( $change['post_id'], 'raw' ),
				'revision_url'     => '' === $revision_url ? null : $revision_url,
				'rendered'         => $change['rendered'],
				'diff_format'      => $change['diff_format'] ?? 'lines',
				'title_rendered'   => $change['title_rendered'] ?? '',
				'excerpt_rendered' => $change['excerpt_rendered'] ?? '',
				'lines_added'      => $diffstat['added'],
				'lines_removed'    => $diffstat['removed'],
				'authors'          => array_values( $authors ),
				'time_ago'         => get_change_time_ago( $change ),
				'modified_gmt'     => $this->get_modified_gmt_for_response( $change ),
			];

			if ( isset( $change['group'] ) ) {
				$item['group'] = $change['group'];
			}

			$response_data[] = $item;
		}

		$response = new WP_REST_Response(
			[
				'period'   => $period,
				'group_by' => $group_by,
				'changes'  => $response_data,
				'count'    => count( $response_data ),
				'total'    => $total,
				'omitted'  => $digest->get_omitted_count(),
			],
			200
		);

		$response->header( 'X-WP-Total', (string) $total );
		$response->header( 'X-WP-TotalPages', (string) $pages );

		return $response;
	}

	/**
	 * Get a change's date in the format used by REST API responses.
	 *
	 * @since 1.1.0
	 *
	 * @param array<mixed> $change A change entry from the digest.
	 * @return string|null GMT date without a timezone offset, or null when unknown.
	 */
	private function get_modified_gmt_for_response( array $change ): ?string {
		$modified_gmt = get_change_modified_gmt( $change );

		if ( '' === $modified_gmt ) {
			return null;
		}

		return mysql_to_rfc3339( $modified_gmt );
	}

	/**
	 * Get the schema for the digest response.
	 *
	 * @since 1.1.0
	 *
	 * @return array<string, mixed> Item schema data.
	 */
	public function get_item_schema(): array {
		if ( ! $this->schema ) {
			$this->schema = $this->get_base_schema();
		}

		/**
		 * Schema with any registered additional fields.
		 *
		 * @var array<string, mixed> $schema
		 */
		$schema = $this->add_additional_fields_schema( $this->schema );

		return $schema;
	}

	/**
	 * Get the digest response schema, before additional fields are added.
	 *
	 * @since 1.1.0
	 *
	 * @return array<string, mixed> Schema data.
	 */
	private function get_base_schema(): array {
		return [
			'$schema'    => 'http://json-schema.org/draft-04/schema#',
			'title'      => 'revisions-digest',
			'type'       => 'object',
			'properties' => [
				'period'   => [
					'description' => __( 'Time period covered by the digest.', 'revisions-digest' ),
					'type'        => 'string',
					'enum'        => Digest::PERIODS,
					'context'     => [ 'view' ],
					'readonly'    => true,
				],
				'group_by' => [
					'description' => __( 'How the changes are grouped.', 'revisions-digest' ),
					'type'        => 'string',
					'enum'        => Digest::GROUPINGS,
					'context'     => [ 'view' ],
					'readonly'    => true,
				],
				'changes'  => [
					'description' => __( 'Content changes in the period.', 'revisions-digest' ),
					'type'        => 'array',
					'context'     => [ 'view' ],
					'readonly'    => true,
					'items'       => [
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
							'post_url'         => [
								'description' => __( 'URL of the changed post, or null if it no longer exists.', 'revisions-digest' ),
								'type'        => [ 'string', 'null' ],
								'format'      => 'uri',
							],
							'edit_url'         => [
								'description' => __( 'URL to edit the post, if the current user can.', 'revisions-digest' ),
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
							'group'            => [
								'description' => __( 'Group the change belongs to, when the results are grouped.', 'revisions-digest' ),
								'type'        => 'string',
							],
						],
					],
				],
				'count'    => [
					'description' => __( 'Number of changes in this page of results.', 'revisions-digest' ),
					'type'        => 'integer',
					'context'     => [ 'view' ],
					'readonly'    => true,
				],
				'total'    => [
					'description' => __( 'Number of changes across all pages of results.', 'revisions-digest' ),
					'type'        => 'integer',
					'context'     => [ 'view' ],
					'readonly'    => true,
				],
				'omitted'  => [
					'description' => __( 'Upper bound on the changes left out of the digest because a query reached its limit. Counted for the whole site.', 'revisions-digest' ),
					'type'        => 'integer',
					'minimum'     => 0,
					'context'     => [ 'view' ],
					'readonly'    => true,
				],
			],
		];
	}

	/**
	 * Get the query params for collections.
	 *
	 * Every arg is validated against its schema, so the declared `enum`,
	 * `minimum` and `maximum` are enforced before the callback runs.
	 *
	 * @return array Collection parameters.
	 */
	public function get_collection_params(): array {
		return [
			'period'   => [
				'description'       => __( 'Time period for the digest.', 'revisions-digest' ),
				'type'              => 'string',
				'default'           => Digest::PERIOD_WEEK,
				'enum'              => Digest::PERIODS,
				'sanitize_callback' => 'rest_sanitize_request_arg',
				'validate_callback' => 'rest_validate_request_arg',
			],
			'group_by' => [
				'description'       => __( 'How to group the results.', 'revisions-digest' ),
				'type'              => 'string',
				'default'           => Digest::GROUP_BY_POST,
				'enum'              => Digest::GROUPINGS,
				'sanitize_callback' => 'rest_sanitize_request_arg',
				'validate_callback' => 'rest_validate_request_arg',
			],
			'page'     => [
				'description'       => __( 'Current page of the collection.', 'revisions-digest' ),
				'type'              => 'integer',
				'default'           => 1,
				'minimum'           => 1,
				'sanitize_callback' => 'rest_sanitize_request_arg',
				'validate_callback' => 'rest_validate_request_arg',
			],
			'per_page' => [
				'description'       => __( 'Maximum number of items to return per page.', 'revisions-digest' ),
				'type'              => 'integer',
				'default'           => 10,
				'minimum'           => 1,
				'maximum'           => 100,
				'sanitize_callback' => 'rest_sanitize_request_arg',
				'validate_callback' => 'rest_validate_request_arg',
			],
		];
	}
}
