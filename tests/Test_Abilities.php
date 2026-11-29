<?php

namespace RevisionsDigest\Tests;

use RevisionsDigest\Abilities;
use RevisionsDigest\Digest;
use RevisionsDigest\REST_Controller;
use WP_REST_Request;
use WP_REST_Server;

/**
 * Tests for the Abilities API integration.
 *
 * @group abilities
 */
class Test_Abilities extends TestCase {

	/**
	 * User IDs keyed by role.
	 *
	 * @var array<string, int>
	 */
	private static array $users = [];

	public static function wpSetUpBeforeClass( \WP_UnitTest_Factory $factory ): void {
		foreach ( [ 'administrator', 'editor', 'author', 'subscriber' ] as $role ) {
			self::$users[ $role ] = $factory->user->create(
				[
					'role'         => $role,
					'display_name' => ucfirst( $role ) . ' User',
				]
			);
		}
	}

	public function set_up(): void {
		parent::set_up();

		if ( ! function_exists( 'wp_register_ability' ) ) {
			$this->markTestSkipped( 'The Abilities API is not available.' );
		}

		delete_option( 'revisions_digest_post_types' );
		Digest::flush_cache();
	}

	public function tear_down(): void {
		global $wp_rest_server;
		$wp_rest_server = null;
		parent::tear_down();
	}

	/**
	 * Create a published post with two revisions in the last week.
	 *
	 * @param array<string, mixed> $args Extra post arguments.
	 * @return int The post ID.
	 */
	private function create_changed_post( array $args = [] ): int {
		$author = (int) ( $args['post_author'] ?? self::$users['administrator'] );
		wp_set_current_user( $author );

		$post = self::post_factory(
			array_merge(
				[
					'post_title'    => 'Changed page',
					'post_content'  => 'Original content',
					'post_author'   => $author,
					'post_modified' => gmdate( 'Y-m-d H:i:s', strtotime( '-4 days' ) ),
				],
				$args
			)
		);

		wp_update_post(
			[
				'ID'           => $post->ID,
				'post_content' => 'Updated content v1',
			]
		);
		wp_update_post(
			[
				'ID'           => $post->ID,
				'post_content' => 'Updated content v2',
			]
		);

		Digest::flush_cache();

		return $post->ID;
	}

	/**
	 * Dispatch a REST request.
	 *
	 * @param string               $method HTTP method.
	 * @param string               $route  Route.
	 * @param array<string, mixed> $params Query parameters.
	 */
	private function rest( string $method, string $route, array $params = [] ): \WP_REST_Response {
		global $wp_rest_server;
		$wp_rest_server = new WP_REST_Server();
		do_action( 'rest_api_init' );

		$request = new WP_REST_Request( $method, $route );
		$request->set_query_params( $params );

		return rest_ensure_response( $wp_rest_server->dispatch( $request ) );
	}

	/**
	 * Run the get-digest ability as the current user.
	 *
	 * @param mixed $input Ability input.
	 * @return mixed
	 */
	private function run_ability( $input = null ) {
		$ability = wp_get_ability( Abilities::GET_DIGEST );
		$this->assertInstanceOf( \WP_Ability::class, $ability );

		return $ability->execute( $input );
	}

	/*
	 * Registration.
	 */

	public function test_category_is_registered(): void {
		$category = wp_get_ability_category( Abilities::CATEGORY );

		$this->assertInstanceOf( \WP_Ability_Category::class, $category );
		$this->assertSame( 'Revisions Digest', $category->get_label() );
	}

	public function test_ability_is_registered_with_expected_schema_and_meta(): void {
		$ability = wp_get_ability( Abilities::GET_DIGEST );

		$this->assertInstanceOf( \WP_Ability::class, $ability );
		$this->assertSame( Abilities::CATEGORY, $ability->get_category() );

		$input = $ability->get_input_schema();
		$this->assertSame( 'object', $input['type'] );
		$this->assertSame( [ 'period', 'group_by', 'mine' ], array_keys( $input['properties'] ) );
		$this->assertSame( Digest::PERIODS, $input['properties']['period']['enum'] );
		$this->assertSame( Digest::GROUPINGS, $input['properties']['group_by']['enum'] );

		// Input matches the REST route's parameters.
		$rest_params = ( new REST_Controller() )->get_collection_params();
		foreach ( [ 'period', 'group_by' ] as $param ) {
			$this->assertSame( $rest_params[ $param ]['enum'], $input['properties'][ $param ]['enum'] );
			$this->assertSame( $rest_params[ $param ]['default'], $input['properties'][ $param ]['default'] );
		}

		// Output items match the REST route's item schema.
		$output      = $ability->get_output_schema();
		$rest_schema = ( new REST_Controller() )->get_item_schema();
		$this->assertSame( [ 'period', 'group_by', 'mine', 'changes', 'count', 'total', 'omitted' ], array_keys( $output['properties'] ) );
		$this->assertSame( $rest_schema['properties']['changes']['items'], $output['properties']['changes']['items'] );

		$this->assertTrue( $ability->get_meta_item( 'show_in_rest' ) );
		$this->assertSame( [ 'public' => true ], $ability->get_meta_item( 'mcp' ) );
		$annotations = $ability->get_meta_item( 'annotations' );
		$this->assertTrue( $annotations['readonly'] );
		$this->assertFalse( $annotations['destructive'] );
		$this->assertTrue( $annotations['idempotent'] );
	}

	public function test_ability_is_listed_in_the_abilities_rest_api(): void {
		wp_set_current_user( self::$users['editor'] );

		$response = $this->rest( 'GET', '/wp-abilities/v1/abilities/' . Abilities::GET_DIGEST );

		$this->assertSame( 200, $response->get_status() );
		$this->assertSame( Abilities::GET_DIGEST, $response->get_data()['name'] );
	}

	/*
	 * Permissions.
	 */

	public function test_subscriber_is_denied(): void {
		wp_set_current_user( self::$users['subscriber'] );

		$ability = wp_get_ability( Abilities::GET_DIGEST );
		$this->assertWPError( $ability->check_permissions() );

		$this->setExpectedIncorrectUsage( 'WP_Ability::execute' );
		$result = $this->run_ability();
		$this->assertWPError( $result );
	}

	public function test_logged_out_user_is_denied(): void {
		wp_set_current_user( 0 );

		$this->assertWPError( wp_get_ability( Abilities::GET_DIGEST )->check_permissions() );
	}

	public function test_editor_is_allowed(): void {
		wp_set_current_user( self::$users['editor'] );

		$this->assertTrue( wp_get_ability( Abilities::GET_DIGEST )->check_permissions() );
	}

	public function test_permission_follows_the_view_capability_filter(): void {
		$filter = static function (): string {
			return 'manage_options';
		};
		add_filter( 'revisions_digest_view_capability', $filter );

		wp_set_current_user( self::$users['editor'] );
		$this->assertWPError( wp_get_ability( Abilities::GET_DIGEST )->check_permissions() );

		wp_set_current_user( self::$users['administrator'] );
		$this->assertTrue( wp_get_ability( Abilities::GET_DIGEST )->check_permissions() );

		remove_filter( 'revisions_digest_view_capability', $filter );
	}

	/*
	 * Output.
	 */

	public function test_output_defaults_to_the_last_week_by_post(): void {
		$post_id = $this->create_changed_post();
		wp_set_current_user( self::$users['editor'] );

		$result = $this->run_ability();

		$this->assertIsArray( $result );
		$this->assertSame( Digest::PERIOD_WEEK, $result['period'] );
		$this->assertSame( Digest::GROUP_BY_POST, $result['group_by'] );
		$this->assertSame( [ $post_id ], array_column( $result['changes'], 'post_id' ) );
		$this->assertSame( 1, $result['count'] );
	}

	public function test_invalid_input_is_rejected(): void {
		wp_set_current_user( self::$users['editor'] );

		$this->assertWPError( $this->run_ability( [ 'period' => 'year' ] ) );
		$this->assertWPError( $this->run_ability( [ 'group_by' => 'colour' ] ) );
		$this->assertWPError( $this->run_ability( [ 'unknown' => 'value' ] ) );
	}

	/**
	 * @dataProvider data_groupings
	 */
	public function test_output_equals_rest_items( string $group_by ): void {
		update_option( 'revisions_digest_post_types', [ 'page', 'post' ] );
		$this->create_changed_post();
		$this->create_changed_post(
			[
				'post_type'   => 'post',
				'post_title'  => 'Editor post',
				'post_author' => self::$users['editor'],
			]
		);
		wp_set_current_user( self::$users['editor'] );

		$input  = [
			'period'   => Digest::PERIOD_MONTH,
			'group_by' => $group_by,
		];
		$result = $this->run_ability( $input );
		$rest   = $this->rest( 'GET', '/revisions-digest/v1/digest', $input + [ 'per_page' => 100 ] )->get_data();

		// The REST response adds fields for the Content Changes screen that the ability does not take.
		unset( $rest['split_view'], $rest['authors'] );

		$this->assertCount( 2, $result['changes'] );
		$this->assertSame( $rest, $result );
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

	public function test_output_validates_against_the_output_schema(): void {
		$this->create_changed_post();
		wp_set_current_user( self::$users['editor'] );

		$ability = wp_get_ability( Abilities::GET_DIGEST );
		$result  = $ability->execute( [ 'group_by' => Digest::GROUP_BY_USER ] );

		$this->assertIsArray( $result );
		$this->assertTrue( rest_validate_value_from_schema( $result, $ability->get_output_schema(), 'output' ) );
	}

	public function test_output_is_filtered_to_posts_the_viewer_can_edit(): void {
		update_option( 'revisions_digest_post_types', [ 'page', 'post' ] );
		$this->create_changed_post();
		$this->create_changed_post(
			[
				'post_type'   => 'post',
				'post_author' => self::$users['editor'],
			]
		);
		$own_post = $this->create_changed_post(
			[
				'post_type'   => 'post',
				'post_author' => self::$users['author'],
			]
		);

		wp_set_current_user( self::$users['editor'] );
		$this->assertSame( 3, $this->run_ability()['count'] );

		wp_set_current_user( self::$users['author'] );
		$result = $this->run_ability();
		$this->assertSame( [ $own_post ], array_column( $result['changes'], 'post_id' ) );

		$result = $this->run_ability( [ 'group_by' => Digest::GROUP_BY_USER ] );
		$this->assertSame( [ $own_post ], array_column( $result['changes'], 'post_id' ) );
	}

	public function test_output_reports_changes_past_the_query_limit(): void {
		$this->create_changed_post( [ 'post_title' => 'First' ] );
		$this->create_changed_post( [ 'post_title' => 'Second' ] );
		$this->create_changed_post( [ 'post_title' => 'Third' ] );
		$limit = static function (): int {
			return 2;
		};
		add_filter( 'revisions_digest_max_posts', $limit );
		Digest::flush_cache();
		wp_set_current_user( self::$users['editor'] );

		$result = $this->run_ability();
		$rest   = $this->rest( 'GET', '/revisions-digest/v1/digest', [ 'per_page' => 100 ] )->get_data();
		unset( $rest['split_view'], $rest['authors'] );

		remove_filter( 'revisions_digest_max_posts', $limit );

		$this->assertCount( 2, $result['changes'] );
		$this->assertSame( 2, $result['count'] );
		$this->assertSame( 2, $result['total'] );
		$this->assertSame( 1, $result['omitted'] );
		$this->assertSame( $rest, $result );
	}

	public function test_output_reports_nothing_omitted_under_the_limit(): void {
		$this->create_changed_post();
		wp_set_current_user( self::$users['editor'] );

		$result = $this->run_ability();

		$this->assertSame( 1, $result['total'] );
		$this->assertSame( 0, $result['omitted'] );
	}

	public function test_ability_runs_through_the_abilities_rest_api(): void {
		$post_id = $this->create_changed_post();
		wp_set_current_user( self::$users['editor'] );

		$response = $this->rest(
			'GET',
			'/wp-abilities/v1/abilities/' . Abilities::GET_DIGEST . '/run',
			[ 'input' => [ 'period' => Digest::PERIOD_WEEK ] ]
		);

		$this->assertSame( 200, $response->get_status() );
		$this->assertSame( [ $post_id ], array_column( $response->get_data()['changes'], 'post_id' ) );

		wp_set_current_user( self::$users['subscriber'] );
		$response = $this->rest( 'GET', '/wp-abilities/v1/abilities/' . Abilities::GET_DIGEST . '/run' );
		$this->assertGreaterThanOrEqual( 400, $response->get_status() );
	}
}
