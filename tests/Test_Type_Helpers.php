<?php

namespace RevisionsDigest\Tests;

use function RevisionsDigest\build_webhook_payload;
use function RevisionsDigest\get_email_subscriptions;
use function RevisionsDigest\to_int;
use function RevisionsDigest\to_int_list;
use function RevisionsDigest\to_string;
use function RevisionsDigest\to_string_list;

/**
 * Tests for the helpers that read typed values from untyped data, and the
 * places that check stored data with them.
 */
class Test_Type_Helpers extends TestCase {

	public function tear_down(): void {
		delete_option( 'revisions_digest_subscriptions' );
		remove_all_filters( 'revisions_digest_webhook_payload' );
		parent::tear_down();
	}

	public function test_to_int(): void {
		$this->assertSame( 5, to_int( 5 ) );
		$this->assertSame( 12, to_int( '12' ) );
		$this->assertSame( 3, to_int( 3.7 ) );
		$this->assertSame( 1, to_int( true ) );
		$this->assertSame( 0, to_int( 'abc' ) );
		$this->assertSame( 9, to_int( null, 9 ) );
		$this->assertSame( 9, to_int( [ 1 ], 9 ) );
		$this->assertSame( 3600, to_int( '3600 seconds' ) );
		$this->assertSame( -5, to_int( ' -5px' ) );
		$this->assertSame( 9, to_int( 'about 3600', 9 ) );
	}

	public function test_cache_ttl_filter_accepts_a_leading_numeric_string(): void {
		$filter = static function (): string {
			return '120 seconds';
		};
		add_filter( 'revisions_digest_cache_ttl', $filter );

		$digest = new \RevisionsDigest\Digest();
		$digest->get_changes();

		remove_filter( 'revisions_digest_cache_ttl', $filter );

		// Read as 120, as the old (int) cast did, so the digest is cached.
		$this->assertIsArray( get_transient( $digest->get_cache_key() ) );
	}

	public function test_to_string(): void {
		$this->assertSame( 'a', to_string( 'a' ) );
		$this->assertSame( '12', to_string( 12 ) );
		$this->assertSame( '1', to_string( true ) );
		$this->assertSame( '', to_string( null ) );
		$this->assertSame( 'x', to_string( [ 'a' ], 'x' ) );
	}

	public function test_to_int_list(): void {
		$this->assertSame( [ 1, 2, 3 ], to_int_list( [ 1, '2', 'three', null, 3.0 ] ) );
		$this->assertSame( [ 4 ], to_int_list( '4' ) );
		$this->assertSame( [], to_int_list( null ) );
		$this->assertSame( [ 5 ], to_int_list( [ 'a' => 5 ] ) );
	}

	public function test_to_string_list(): void {
		$this->assertSame( [ 'page', 'post', '1' ], to_string_list( [ 'page', 'post', 1, [ 'x' ], null ] ) );
		$this->assertSame( [ 'page' ], to_string_list( 'page' ) );
	}

	public function test_email_subscriptions_skip_malformed_entries(): void {
		update_option(
			'revisions_digest_subscriptions',
			[
				'good'     => [
					'email'     => 'a@example.com',
					'frequency' => 'weekly',
				],
				'no_email' => [ 'frequency' => 'weekly' ],
				'string'   => 'nope',
			]
		);

		$this->assertSame( [ 'good' ], array_keys( get_email_subscriptions() ) );
	}

	public function test_webhook_payload_filter_returning_an_array_is_used(): void {
		add_filter(
			'revisions_digest_webhook_payload',
			static function (): array {
				return [ 'text' => 'custom' ];
			}
		);

		$this->assertSame( [ 'text' => 'custom' ], build_webhook_payload( [] ) );
	}

	public function test_email_subscriptions_with_a_broken_option(): void {
		update_option( 'revisions_digest_subscriptions', 'broken' );

		$this->assertSame( [], get_email_subscriptions() );
	}

	public function test_webhook_payload_filter_returning_a_non_array_is_ignored(): void {
		$unfiltered = build_webhook_payload( [] );

		add_filter( 'revisions_digest_webhook_payload', '__return_false' );
		$this->setExpectedIncorrectUsage( 'revisions_digest_webhook_payload' );

		$this->assertSame( $unfiltered, build_webhook_payload( [] ) );
	}
}
