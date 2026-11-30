<?php
class CacheAndIndexTest extends WP_UnitTestCase {
	private int $post_a;
	private int $post_b;
	private int $post_c;

	public function set_up(): void {
		parent::set_up();

		MB_Relationships_API::register( [
			'id'   => 'posts_to_pages',
			'from' => 'post',
			'to'   => 'page',
		] );
		MB_Relationships_API::register( [
			'id'         => 'related_posts',
			'from'       => 'post',
			'to'         => 'post',
			'reciprocal' => true,
		] );

		$this->post_a = $this->factory()->post->create( [ 'post_type' => 'post' ] );
		$this->post_b = $this->factory()->post->create( [ 'post_type' => 'page' ] );
		$this->post_c = $this->factory()->post->create( [ 'post_type' => 'post' ] );
	}

	public function test_storage_get_caches_and_invalidates_on_add_delete_and_hooks(): void {
		$storage = rwmb_get_storage( 'post', (object) [ 'storage_type' => 'relationships_table' ] );
		MB_Relationships_API::add( $this->post_a, $this->post_b, 'posts_to_pages' );

		$first = $storage->get( $this->post_a, 'posts_to_pages_to' );
		$this->assertEquals( [ $this->post_b ], $first );

		$queries = 0;
		$spy     = static function ( string $sql ) use ( &$queries ): string {
			if ( false !== strpos( $sql, 'mb_relationships' ) ) {
				++$queries;
			}
			return $sql;
		};
		add_filter( 'query', $spy );
		$second = $storage->get( $this->post_a, 'posts_to_pages_to' );
		remove_filter( 'query', $spy );

		$this->assertSame( 0, $queries );
		$this->assertSame( $first, $second );

		// Callback inside mb_relationships_delete must see updated state.
		$seen_inside_hook = null;
		$hook_cb          = function () use ( $storage, &$seen_inside_hook ): void {
			$seen_inside_hook = $storage->get( $this->post_a, 'posts_to_pages_to' );
		};
		add_action( 'mb_relationships_delete', $hook_cb );
		MB_Relationships_API::delete( $this->post_a, $this->post_b, 'posts_to_pages' );
		remove_action( 'mb_relationships_delete', $hook_cb );

		$this->assertSame( [], $seen_inside_hook );
	}

	public function test_reciprocal_cache_invalidates_both_sides(): void {
		$storage = rwmb_get_storage( 'post', (object) [ 'storage_type' => 'relationships_table' ] );
		MB_Relationships_API::add( $this->post_a, $this->post_c, 'related_posts' );

		$this->assertEquals( [ $this->post_c ], $storage->get( $this->post_a, 'related_posts_to' ) );
		$this->assertEquals( [ $this->post_a ], $storage->get( $this->post_c, 'related_posts_from' ) );

		MB_Relationships_API::delete( $this->post_a, $this->post_c, 'related_posts' );

		$this->assertSame( [], $storage->get( $this->post_a, 'related_posts_to' ) );
		$this->assertSame( [], $storage->get( $this->post_c, 'related_posts_from' ) );
	}

	public function test_each_connected_distributes_items_accurately(): void {
		MB_Relationships_API::add( $this->post_a, $this->post_b, 'posts_to_pages' );

		$items = [ get_post( $this->post_a ), get_post( $this->post_c ) ];
		MB_Relationships_API::each_connected( [
			'id'   => 'posts_to_pages',
			'from' => $items,
		] );

		$this->assertCount( 1, $items[0]->connected );
		$this->assertSame( $this->post_b, $items[0]->connected[0]->ID );
		$this->assertSame( [], $items[1]->connected );
	}
}
