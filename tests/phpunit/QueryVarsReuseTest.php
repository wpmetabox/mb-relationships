<?php
class QueryVarsReuseTest extends WP_UnitTestCase {
	private int $post_id;
	private int $page_a;
	private int $page_b;

	public function set_up(): void {
		parent::set_up();

		MB_Relationships_API::register( [
			'id'   => 'posts_to_pages',
			'from' => 'post',
			'to'   => 'page',
		] );

		$this->post_id = $this->factory()->post->create( [ 'post_type' => 'post' ] );
		$this->page_a  = $this->factory()->post->create( [ 'post_type' => 'page' ] );
		$this->page_b  = $this->factory()->post->create( [ 'post_type' => 'page' ] );

		MB_Relationships_API::add( $this->post_id, $this->page_a, 'posts_to_pages' );
		MB_Relationships_API::add( $this->post_id, $this->page_b, 'posts_to_pages' );
	}

	public function test_reusing_query_vars_keeps_connected_pages(): void {
		global $wpdb;

		$first = new WP_Query( [
			'post_type'    => 'page',
			'relationship' => [
				'id'   => 'posts_to_pages',
				'from' => $this->post_id,
			],
		] );

		$wpdb->last_error = '';
		$second           = new WP_Query( $first->query_vars );

		$this->assertSame( $this->ids( $first->posts ), $this->ids( $second->posts ) );
		$this->assertCount( 2, $second->posts );
		$this->assertSame( '', $wpdb->last_error );
		$this->assertStringNotContainsString( 'IN ()', $second->request );
		$this->assertSame( $this->post_id, $first->query_vars['relationship']['from'] );
	}

	public function test_reusing_query_vars_keeps_connected_posts(): void {
		$first  = new WP_Query( [
			'post_type'    => 'post',
			'relationship' => [
				'id' => 'posts_to_pages',
				'to' => $this->page_a,
			],
		] );
		$second = new WP_Query( $first->query_vars );

		$this->assertSame( [ $this->post_id ], $this->ids( $first->posts ) );
		$this->assertSame( $this->ids( $first->posts ), $this->ids( $second->posts ) );
		$this->assertSame( $this->page_a, $first->query_vars['relationship']['to'] );
	}

	public function test_query_without_relationship_still_returns_pages(): void {
		$query = new WP_Query( [
			'post_type' => 'page',
			'nopaging'  => true,
		] );

		$ids = $this->ids( $query->posts );
		$this->assertContains( $this->page_a, $ids );
		$this->assertContains( $this->page_b, $ids );
	}

	private function ids( array $posts ): array {
		$ids = array_map( 'intval', wp_list_pluck( $posts, 'ID' ) );
		sort( $ids );
		return $ids;
	}
}
