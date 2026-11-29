<?php

namespace RevisionsDigest\Tests;

use RevisionsDigest\Change_Formatter;
use RevisionsDigest\REST_Controller;
use RevisionsDigest\Digest;
use WP_REST_Request;
use WP_REST_Server;

class Test_REST_Controller extends TestCase {

	/**
	 * REST Server instance.
	 *
	 * @var WP_REST_Server
	 */
	protected $server;

	/**
	 * Editor user ID.
	 *
	 * @var int
	 */
	protected static $editor_id;

	/**
	 * Subscriber user ID.
	 *
	 * @var int
	 */
	protected static $subscriber_id;

	/**
	 * Set up test fixtures.
	 *
	 * @param WP_UnitTest_Factory $factory Factory instance.
	 */
	public static function wpSetUpBeforeClass( $factory ) {
		self::$editor_id = $factory->user->create( [
			'role' => 'editor',
		] );
		self::$subscriber_id = $factory->user->create( [
			'role' => 'subscriber',
		] );
	}

	/**
	 * Set up each test.
	 */
	public function set_up() {
		parent::set_up();

		global $wp_rest_server;
		$wp_rest_server = new WP_REST_Server();
		$this->server   = $wp_rest_server;
		do_action( 'rest_api_init' );
	}

	/**
	 * Tear down each test.
	 */
	public function tear_down() {
		global $wp_rest_server;
		$wp_rest_server = null;
		parent::tear_down();
	}

	/**
	 * Test that the REST route is registered.
	 */
	public function test_route_registered() {
		$routes = $this->server->get_routes();
		$this->assertArrayHasKey( '/revisions-digest/v1/digest', $routes );
	}

	/**
	 * Test that unauthenticated requests return 401.
	 */
	public function test_unauthenticated_returns_401() {
		wp_set_current_user( 0 );

		$request  = new WP_REST_Request( 'GET', '/revisions-digest/v1/digest' );
		$response = $this->server->dispatch( $request );

		$this->assertEquals( 401, $response->get_status() );
	}

	/**
	 * Test that subscribers (without edit_posts capability) return 403.
	 */
	public function test_subscriber_returns_403() {
		wp_set_current_user( self::$subscriber_id );

		$request  = new WP_REST_Request( 'GET', '/revisions-digest/v1/digest' );
		$response = $this->server->dispatch( $request );

		$this->assertEquals( 403, $response->get_status() );
	}

	/**
	 * Test that editors can access the endpoint.
	 */
	public function test_editor_returns_200() {
		wp_set_current_user( self::$editor_id );

		$request  = new WP_REST_Request( 'GET', '/revisions-digest/v1/digest' );
		$response = $this->server->dispatch( $request );

		$this->assertEquals( 200, $response->get_status() );
	}

	/**
	 * Test default parameters.
	 */
	public function test_default_parameters() {
		wp_set_current_user( self::$editor_id );

		$request  = new WP_REST_Request( 'GET', '/revisions-digest/v1/digest' );
		$response = $this->server->dispatch( $request );
		$data     = $response->get_data();

		$this->assertEquals( Digest::PERIOD_WEEK, $data['period'] );
		$this->assertEquals( Digest::GROUP_BY_POST, $data['group_by'] );
	}

	/**
	 * Test custom period parameter.
	 */
	public function test_custom_period_parameter() {
		wp_set_current_user( self::$editor_id );

		$request = new WP_REST_Request( 'GET', '/revisions-digest/v1/digest' );
		$request->set_param( 'period', Digest::PERIOD_DAY );
		$response = $this->server->dispatch( $request );
		$data     = $response->get_data();

		$this->assertEquals( Digest::PERIOD_DAY, $data['period'] );
	}

	/**
	 * Test custom group_by parameter.
	 */
	public function test_custom_group_by_parameter() {
		wp_set_current_user( self::$editor_id );

		$request = new WP_REST_Request( 'GET', '/revisions-digest/v1/digest' );
		$request->set_param( 'group_by', Digest::GROUP_BY_DATE );
		$response = $this->server->dispatch( $request );
		$data     = $response->get_data();

		$this->assertEquals( Digest::GROUP_BY_DATE, $data['group_by'] );
	}

	/**
	 * Test invalid period returns 400.
	 */
	public function test_invalid_period_returns_400() {
		wp_set_current_user( self::$editor_id );

		$request = new WP_REST_Request( 'GET', '/revisions-digest/v1/digest' );
		$request->set_param( 'period', 'invalid' );
		$response = $this->server->dispatch( $request );

		$this->assertEquals( 400, $response->get_status() );
	}

	/**
	 * Test response structure.
	 */
	public function test_response_structure() {
		wp_set_current_user( self::$editor_id );

		$request  = new WP_REST_Request( 'GET', '/revisions-digest/v1/digest' );
		$response = $this->server->dispatch( $request );
		$data     = $response->get_data();

		$this->assertArrayHasKey( 'period', $data );
		$this->assertArrayHasKey( 'group_by', $data );
		$this->assertArrayHasKey( 'changes', $data );
		$this->assertArrayHasKey( 'count', $data );
		$this->assertIsArray( $data['changes'] );
		$this->assertIsInt( $data['count'] );
	}

	/**
	 * Test response with actual changes.
	 */
	public function test_response_with_changes() {
		wp_set_current_user( self::$editor_id );

		// Create a post that was modified recently.
		$four_days_ago = strtotime( '-4 days' );
		$post          = self::post_factory( [
			'post_type'     => 'page',
			'post_status'   => 'publish',
			'post_modified' => gmdate( 'Y-m-d H:i:s', $four_days_ago ),
			'post_content'  => 'Original content',
		] );

		// Create revisions.
		wp_update_post( [
			'ID'           => $post->ID,
			'post_content' => 'Updated content v1',
		] );
		wp_save_post_revision( $post->ID );

		wp_update_post( [
			'ID'           => $post->ID,
			'post_content' => 'Updated content v2',
		] );
		wp_save_post_revision( $post->ID );

		$request  = new WP_REST_Request( 'GET', '/revisions-digest/v1/digest' );
		$response = $this->server->dispatch( $request );
		$data     = $response->get_data();

		$this->assertGreaterThan( 0, $data['count'] );
		$this->assertNotEmpty( $data['changes'] );

		// Check structure of a change item.
		$change = $data['changes'][0];
		$this->assertArrayHasKey( 'post_id', $change );
		$this->assertArrayHasKey( 'post_title', $change );
		$this->assertArrayHasKey( 'post_url', $change );
		$this->assertArrayHasKey( 'edit_url', $change );
		$this->assertArrayHasKey( 'rendered', $change );
		$this->assertArrayHasKey( 'authors', $change );
	}

	/**
	 * Test all valid periods.
	 */
	public function test_all_valid_periods() {
		wp_set_current_user( self::$editor_id );

		$valid_periods = [
			Digest::PERIOD_DAY,
			Digest::PERIOD_WEEK,
			Digest::PERIOD_MONTH,
		];

		foreach ( $valid_periods as $period ) {
			$request = new WP_REST_Request( 'GET', '/revisions-digest/v1/digest' );
			$request->set_param( 'period', $period );
			$response = $this->server->dispatch( $request );

			$this->assertEquals( 200, $response->get_status(), "Period '$period' should return 200" );
		}
	}

	/**
	 * Test all valid group_by values.
	 */
	public function test_all_valid_group_by_values() {
		wp_set_current_user( self::$editor_id );

		$valid_group_by = [
			Digest::GROUP_BY_POST,
			Digest::GROUP_BY_DATE,
			Digest::GROUP_BY_USER,
			Digest::GROUP_BY_TAXONOMY,
		];

		foreach ( $valid_group_by as $group_by ) {
			$request = new WP_REST_Request( 'GET', '/revisions-digest/v1/digest' );
			$request->set_param( 'group_by', $group_by );
			$response = $this->server->dispatch( $request );

			$this->assertEquals( 200, $response->get_status(), "Group by '$group_by' should return 200" );
		}
	}

	/*
	 * The REST output is unchanged by the move to Change_Formatter.
	 */

	/**
	 * Create a published post with two revisions in the last week.
	 *
	 * @param array<string, mixed> $args Extra post arguments.
	 * @return int The post ID.
	 */
	private function create_changed_post( array $args = [] ): int {
		$post = self::post_factory(
			array_merge(
				[
					'post_title'    => 'Changed page',
					'post_content'  => 'Original content',
					'post_author'   => self::$editor_id,
					'post_modified' => gmdate( 'Y-m-d H:i:s', strtotime( '-4 days' ) ),
				],
				$args
			)
		);

		foreach ( [ "Updated content v1\nsecond line", 'Updated content v2' ] as $content ) {
			wp_update_post(
				[
					'ID'           => $post->ID,
					'post_content' => $content,
				]
			);
		}

		Digest::flush_cache();

		return $post->ID;
	}

	/**
	 * The item format before it moved into Change_Formatter, kept here to
	 * prove the REST output did not change. Includes the `post_type` and
	 * `group_label` fields the Content Changes screen added.
	 *
	 * @param array<string, mixed> $change   A flattened change.
	 * @param string               $group_by How the changes are grouped.
	 * @return array<string, mixed>
	 */
	private function legacy_format( array $change, string $group_by = Digest::GROUP_BY_POST ): array {
		$diffstat = \RevisionsDigest\get_change_diffstat( $change );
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

		$post_url     = get_permalink( $change['post_id'] );
		$revision_url = \RevisionsDigest\get_change_revision_url( $change );
		$modified_gmt = \RevisionsDigest\get_change_modified_gmt( $change );

		$item = [
			'post_id'          => $change['post_id'],
			'type'             => $change['type'] ?? 'modified',
			'post_title'       => get_the_title( $change['post_id'] ),
			'post_type'        => get_post_type( $change['post_id'] ),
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
			'time_ago'         => \RevisionsDigest\get_change_time_ago( $change ),
			'modified_gmt'     => '' === $modified_gmt ? null : mysql_to_rfc3339( $modified_gmt ),
			// Added in 1.2.0. These posts have no term, image or field changes.
			'meta_changes'     => [],
			'review_key'       => \RevisionsDigest\Reviewed::get_change_key( $change ),
			'reviewed'         => \RevisionsDigest\Reviewed::is_reviewed( $change ),
		];

		if ( isset( $change['group'] ) ) {
			$item['group']       = $change['group'];
			$item['group_label'] = Change_Formatter::get_group_label( $group_by, $change['group'] );
		}

		return $item;
	}

	/**
	 * @return array<string, array{string}>
	 */
	public function data_groupings(): array {
		$data = [];
		foreach ( Digest::GROUPINGS as $grouping ) {
			$data[ $grouping ] = [ $grouping ];
		}
		return $data;
	}

	/**
	 * @dataProvider data_groupings
	 */
	public function test_rest_items_match_the_previous_format( string $group_by ): void {
		update_option( 'revisions_digest_post_types', [ 'page', 'post' ] );
		wp_set_current_user( self::$editor_id );
		$this->create_changed_post();
		$this->create_changed_post( [ 'post_type' => 'post' ] );

		$digest   = new Digest( Digest::PERIOD_WEEK, $group_by );
		$expected = array_map(
			function ( array $change ) use ( $group_by ): array {
				return $this->legacy_format( $change, $group_by );
			},
			Change_Formatter::flatten( Digest::filter_for_user( $digest->get_changes() ) )
		);

		$request = new WP_REST_Request( 'GET', '/revisions-digest/v1/digest' );
		$request->set_query_params(
			[
				'group_by' => $group_by,
				'per_page' => 100,
			]
		);
		$changes = $this->server->dispatch( $request )->get_data()['changes'];

		delete_option( 'revisions_digest_post_types' );

		$this->assertCount( 2, $expected );
		$this->assertSame( wp_json_encode( $expected ), wp_json_encode( $changes ) );
		$this->assertGreaterThan( 0, $changes[0]['lines_added'] );
		if ( Digest::GROUP_BY_POST !== $group_by ) {
			$this->assertArrayHasKey( 'group', $changes[0] );
		}
	}

	public function test_rest_item_keys_are_unchanged(): void {
		wp_set_current_user( self::$editor_id );
		$this->create_changed_post();

		$request = new WP_REST_Request( 'GET', '/revisions-digest/v1/digest' );
		$change  = $this->server->dispatch( $request )->get_data()['changes'][0];

		$this->assertSame(
			[
				'post_id',
				'type',
				'post_title',
				'post_type',
				'post_url',
				'edit_url',
				'revision_url',
				'rendered',
				'diff_format',
				'title_rendered',
				'excerpt_rendered',
				'lines_added',
				'lines_removed',
				'authors',
				'time_ago',
				'modified_gmt',
				'meta_changes',
				'review_key',
				'reviewed',
			],
			array_keys( $change )
		);
		$this->assertSame( [ 'id', 'display_name' ], array_keys( $change['authors'][0] ) );
	}

	public function test_flatten_tags_grouped_changes_with_a_string_group(): void {
		$flat = Change_Formatter::flatten(
			[
				42      => [ [ 'post_id' => 1 ], [ 'post_id' => 2 ] ],
				'Pages' => [ [ 'post_id' => 3 ] ],
			]
		);

		$this->assertSame( [ '42', '42', 'Pages' ], array_column( $flat, 'group' ) );
		$this->assertSame( [ 1, 2, 3 ], array_column( $flat, 'post_id' ) );

		$this->assertSame( [ [ 'post_id' => 5 ] ], Change_Formatter::flatten( [ [ 'post_id' => 5 ] ] ) );
	}

	public function test_format_skips_authors_that_are_not_user_ids(): void {
		$post_id = $this->create_changed_post();

		$item = Change_Formatter::format(
			[
				'post_id'  => $post_id,
				'rendered' => '',
				'authors'  => [ self::$editor_id, 'not-a-user', 999999 ],
			]
		);

		$this->assertSame( [ self::$editor_id ], array_column( $item['authors'], 'id' ) );
	}

	/**
	 * Each change says what kind of change it is, so the widget can describe it.
	 */
	public function test_changes_include_their_type(): void {
		$added   = self::post_factory( [ 'post_title' => 'Brand New' ] );
		$removed = self::post_factory(
			[
				'post_title' => 'Going Away',
				'post_date'  => gmdate( 'Y-m-d H:i:s', strtotime( '-2 months' ) ),
			]
		);
		wp_trash_post( $removed->ID );
		$edited = self::post_factory(
			[
				'post_content' => 'Before.',
				'post_date'    => gmdate( 'Y-m-d H:i:s', strtotime( '-2 months' ) ),
			]
		);
		wp_update_post( [ 'ID' => $edited->ID, 'post_content' => 'After.' ] );
		Digest::flush_cache();

		wp_set_current_user( self::$editor_id );
		$data  = $this->server->dispatch( new WP_REST_Request( 'GET', '/revisions-digest/v1/digest' ) )->get_data();
		$types = wp_list_pluck( $data['changes'], 'type', 'post_id' );

		$this->assertSame( 'added', $types[ $added->ID ] ?? null );
		$this->assertSame( 'removed', $types[ $removed->ID ] ?? null );
		$this->assertSame( 'modified', $types[ $edited->ID ] ?? null );
	}
}
