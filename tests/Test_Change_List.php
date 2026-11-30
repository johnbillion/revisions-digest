<?php

namespace RevisionsDigest\Tests;

use RevisionsDigest\Digest;

/**
 * Tests for Digest::normalize_change() and Digest::to_list().
 */
class Test_Change_List extends TestCase {

	public function test_normalize_change_rejects_values_without_a_post_id(): void {
		$this->assertNull( Digest::normalize_change( null ) );
		$this->assertNull( Digest::normalize_change( 'post' ) );
		$this->assertNull( Digest::normalize_change( [ 'rendered' => '' ] ) );
		$this->assertNull( Digest::normalize_change( [ 'post_id' => 'abc' ] ) );
		$this->assertNull( Digest::normalize_change( [ [ 'post_id' => 1 ] ] ) );
	}

	public function test_normalize_change_fills_in_missing_and_invalid_fields(): void {
		$change = Digest::normalize_change(
			[
				'post_id'  => '12',
				'latest'   => 'not a post',
				'authors'  => [ 3, '4', 'five', null ],
				'type'     => 'added',
				'extra'    => 'kept',
			]
		);

		$this->assertIsArray( $change );
		$this->assertSame( 12, $change['post_id'] );
		$this->assertNull( $change['latest'] );
		$this->assertNull( $change['earliest'] );
		$this->assertNull( $change['diff'] );
		$this->assertSame( '', $change['rendered'] );
		$this->assertSame( [ 3, 4 ], $change['authors'] );
		$this->assertSame( 'added', $change['type'] );
		$this->assertSame( 'kept', $change['extra'] );
	}

	public function test_normalize_change_keeps_valid_fields(): void {
		$post   = self::post_factory();
		$change = Digest::normalize_change(
			[
				'post_id'  => $post->ID,
				'latest'   => $post,
				'earliest' => $post,
				'rendered' => '<tr></tr>',
				'authors'  => [ 1 ],
			]
		);

		$this->assertSame( $post, $change['latest'] );
		$this->assertSame( $post, $change['earliest'] );
		$this->assertSame( '<tr></tr>', $change['rendered'] );
	}

	public function test_to_list_keeps_a_flat_list_in_order(): void {
		$list = Digest::to_list(
			[
				[ 'post_id' => 2 ],
				'junk',
				[ 'post_id' => 1 ],
			]
		);

		$this->assertSame( [ 2, 1 ], array_column( $list, 'post_id' ) );
	}

	public function test_to_list_flattens_groups_without_their_keys(): void {
		$list = Digest::to_list(
			[
				'2026-05-01' => [ [ 'post_id' => 1 ], [ 'post_id' => 2 ] ],
				7            => [ [ 'post_id' => 3 ], 'junk' ],
			]
		);

		$this->assertSame( [ 1, 2, 3 ], array_column( $list, 'post_id' ) );
		$this->assertSame( [ 0, 1, 2 ], array_keys( $list ) );
		$this->assertArrayNotHasKey( 'group', $list[0] );
	}

	public function test_to_list_matches_the_digest_for_every_grouping(): void {
		$post = self::post_factory( [ 'post_modified' => gmdate( 'Y-m-d H:i:s', strtotime( '-2 days' ) ) ] );
		wp_update_post(
			[
				'ID'           => $post->ID,
				'post_content' => 'Edited',
			]
		);
		Digest::flush_cache();

		foreach ( Digest::GROUPINGS as $group_by ) {
			$list = Digest::to_list( ( new Digest( Digest::PERIOD_WEEK, $group_by ) )->get_changes() );

			$this->assertContains( $post->ID, array_column( $list, 'post_id' ), $group_by );
		}
	}
}
