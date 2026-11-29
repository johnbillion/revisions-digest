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
		$flat_changes = Change_Formatter::flatten( $all_changes );

		$total   = count( $flat_changes );
		$pages   = (int) ceil( $total / $per_page );
		$offset  = ( $page - 1 ) * $per_page;
		$changes = array_slice( $flat_changes, $offset, $per_page );

		$response_data = Change_Formatter::format_all( $changes );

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
					'items'       => Change_Formatter::get_item_schema(),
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
