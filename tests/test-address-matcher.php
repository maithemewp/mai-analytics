<?php

declare( strict_types=1 );

use Mai\Analytics\AddressMatcher;

class Test_Address_Matcher extends WP_UnitTestCase {

	private string $home = '';

	public function setUp(): void {
		parent::setUp();
		$this->home = (string) get_option( 'home' );
		$this->set_permalink_structure( '/%category%/%postname%/' );
		create_initial_taxonomies();
		$this->set_permalink_structure( '/%category%/%postname%/' );

		$this->post_in( 'acdc-tour', 'pop-culture' );
	}

	public function tearDown(): void {
		$this->set_permalink_structure( '' );
		_unregister_post_type( 'mai_review' );
		update_option( 'home', $this->home );
		parent::tearDown();
	}

	/**
	 * Creates a post in a category, creating the category when it doesn't exist.
	 *
	 * @param string $slug     The post slug.
	 * @param string $category The category slug.
	 *
	 * @return int The post ID.
	 */
	private function post_in( string $slug, string $category ): int {
		$term = get_term_by( 'slug', $category, 'category' );
		$id   = $term ? (int) $term->term_id : self::factory()->category->create( [ 'slug' => $category, 'name' => $category ] );

		return self::factory()->post->create(
			[
				'post_name'     => $slug,
				'post_category' => [ $id ],
			]
		);
	}

	/**
	 * Registers the mai_review type and rebuilds the rewrite rules, then creates a review.
	 *
	 * @param string $slug The review slug.
	 *
	 * @return int The review ID.
	 */
	private function review( string $slug ): int {
		register_post_type(
			'mai_review',
			[
				'public'    => true,
				'rewrite'   => [ 'slug' => 'review' ],
				'query_var' => 'mai_review',
			]
		);
		$this->set_permalink_structure( '/%category%/%postname%/' );

		return self::factory()->post->create(
			[
				'post_type' => 'mai_review',
				'post_name' => $slug,
			]
		);
	}

	public function test_a_post_is_a_rule_post() {
		$m = new AddressMatcher( [ '/pop-culture/acdc-tour/' ] );
		$this->assertSame( [ '/acdc-tour', '/acdc-tour/' ], $m->suffixes() );
		$this->assertSame( [], $m->exact_forms() );
		$this->assertSame( '/pop-culture/acdc-tour/', $m->owner( '/music/acdc-tour' ) );
		$this->assertSame( '/pop-culture/acdc-tour/', $m->owner( '/pop-culture/acdc-tour' ) );
	}

	public function test_an_encoded_slug_sends_both_forms_and_keys_by_the_requested_path() {
		global $wpdb;

		$id = $this->post_in( 'difference-maker', 'news' );
		$wpdb->update( $wpdb->posts, [ 'post_name' => 'difference%e2%80%91maker' ], [ 'ID' => $id ] );
		clean_post_cache( $id );

		$path = '/news/difference%e2%80%91maker/';
		$m    = new AddressMatcher( [ $path ] );
		$this->assertSame(
			[ "/difference\u{2011}maker", "/difference\u{2011}maker/", '/difference%e2%80%91maker', '/difference%e2%80%91maker/' ],
			$m->suffixes()
		);
		$this->assertSame( $path, $m->owner( "/news/difference\u{2011}maker/" ) );
	}

	public function test_pages_with_the_same_slug_get_exact_matching() {
		self::factory()->post->create( [ 'post_type' => 'page', 'post_name' => 'about' ] );
		$parent = self::factory()->post->create( [ 'post_type' => 'page', 'post_name' => 'services' ] );
		self::factory()->post->create(
			[
				'post_type'   => 'page',
				'post_name'   => 'about',
				'post_parent' => $parent,
			]
		);

		$m = new AddressMatcher( [ '/about/', '/services/about/' ] );
		$this->assertSame( [], $m->suffixes() );
		$this->assertSame( [ '/about/', '/about', '/services/about/', '/services/about' ], $m->exact_forms() );
		$this->assertSame( '/about/', $m->owner( '/about' ) );
		$this->assertSame( '/services/about/', $m->owner( '/services/about/' ) );
	}

	public function test_a_post_never_gets_a_page_or_tag_address() {
		$this->post_in( 'about', 'news' );
		self::factory()->post->create( [ 'post_type' => 'page', 'post_name' => 'about' ] );
		self::factory()->tag->create( [ 'slug' => 'about', 'name' => 'about' ] );

		$m = new AddressMatcher( [ '/news/about/' ] );
		$this->assertNull( $m->owner( '/about/' ) );
		$this->assertNull( $m->owner( '/tag/about/' ) );
		$this->assertSame( '/news/about/', $m->owner( '/news/about/' ) );
	}

	public function test_terms_authors_archives_and_the_front_page_are_exact() {
		self::factory()->category->create( [ 'slug' => 'news', 'name' => 'news' ] );

		$m = new AddressMatcher( [ '/category/news/', '/author/admin/', '/', '/?post_type=mai_doc' ] );
		$this->assertSame( [], $m->suffixes() );
		$this->assertSame(
			[ '/category/news/', '/category/news', '/author/admin/', '/author/admin', '/', '/?post_type=mai_doc' ],
			$m->exact_forms()
		);
	}

	public function test_a_path_that_fails_the_rule_is_exact() {
		$this->set_permalink_structure( '/%postname%/%post_id%/' );
		$id = self::factory()->post->create( [ 'post_name' => 'hello' ] );

		$m = new AddressMatcher( [ "/hello/{$id}/" ] );
		$this->assertSame( [], $m->suffixes() );
		$this->assertSame( "/hello/{$id}/", $m->owner( "/hello/{$id}" ) );
	}

	public function test_plain_permalinks_make_every_post_exact() {
		$this->set_permalink_structure( '' );
		$id = self::factory()->post->create();

		$m = new AddressMatcher( [ "/?p={$id}" ] );
		$this->assertSame( [], $m->suffixes() );
		$this->assertSame( [ "/?p={$id}" ], $m->exact_forms() );
	}

	public function test_junk_addresses_count_toward_nothing() {
		$m = new AddressMatcher( [ '/pop-culture/acdc-tour/' ] );
		$this->assertNull( $m->owner( '/pop-culture/acdc-tour&logo=1' ) );
		$this->assertNull( $m->owner( '/pop-culture/acdc-tourl' ) );
		$this->assertNull( $m->owner( '' ) );
	}

	public function test_odd_addresses_count_toward_nothing_without_an_error() {
		$m = new AddressMatcher( [ '/pop-culture/acdc-tour/', '/' ] );

		foreach ( [ '?', '?utm_source=x', '%', '/%zz/', "/\xff/", '//', '/0', '123' ] as $address ) {
			$this->assertNull( $m->owner( $address ), $address );
		}

		$this->assertSame( '/', $m->owner( '/' ) );
	}

	public function test_a_path_with_no_post_ignores_the_global_post() {
		$draft = self::factory()->post->create(
			[
				'post_name'     => 'draft-one',
				'post_status'   => 'draft',
				'post_category' => [ self::factory()->category->create( [ 'slug' => 'news', 'name' => 'news' ] ) ],
			]
		);
		$GLOBALS['post'] = get_post( $draft );

		$m = new AddressMatcher( [ '/news/draft-one/' ] );
		$this->assertSame( [], $m->suffixes() );
		$this->assertSame( [ '/news/draft-one/', '/news/draft-one' ], $m->exact_forms() );
	}

	public function test_a_subdirectory_home_keeps_rule_posts_inside_it() {
		update_option( 'home', 'https://example.org/blog' );

		$m = new AddressMatcher( [ '/blog/pop-culture/acdc-tour/' ] );
		$this->assertSame( [ '/acdc-tour', '/acdc-tour/' ], $m->suffixes() );
		$this->assertSame( '/blog/pop-culture/acdc-tour/', $m->owner( '/blog/music/acdc-tour' ) );
		$this->assertNull( $m->owner( '/other/music/acdc-tour' ) );
	}

	public function test_an_encoded_exact_path_lists_its_decoded_forms() {
		global $wpdb;

		$id = self::factory()->post->create( [ 'post_type' => 'page', 'post_name' => 'cafe' ] );
		$wpdb->update( $wpdb->posts, [ 'post_name' => 'caf%c3%a9' ], [ 'ID' => $id ] );
		clean_post_cache( $id );

		$m = new AddressMatcher( [ '/caf%c3%a9/' ] );
		$this->assertSame( [], $m->suffixes() );
		$this->assertSame( [ '/caf%c3%a9/', '/caf%c3%a9', '/café/', '/café' ], $m->exact_forms() );
		$this->assertSame( '/caf%c3%a9/', $m->owner( '/café' ) );
		$this->assertSame( '/caf%c3%a9/', $m->owner( '/CAFÉ/' ) );
	}

	public function test_the_same_slug_on_two_types_counts_toward_one_each() {
		$this->review( 'best-pick' );
		$this->post_in( 'best-pick', 'news' );

		$m = new AddressMatcher( [ '/news/best-pick/', '/review/best-pick/' ] );
		$this->assertSame( '/news/best-pick/', $m->owner( '/sports/best-pick' ) );
		$this->assertSame( '/review/best-pick/', $m->owner( '/review/best-pick' ) );
	}

	public function test_an_address_in_another_case_counts() {
		$m = new AddressMatcher( [ '/pop-culture/acdc-tour/' ] );
		$this->assertSame( '/pop-culture/acdc-tour/', $m->owner( '/Music/ACDC-Tour/' ) );
	}

	public function test_an_all_digit_slug_is_exact() {
		$this->post_in( '1917', 'news' );

		$m = new AddressMatcher( [ '/news/1917/' ] );
		$this->assertSame( [], $m->suffixes() );
		$this->assertSame( [ '/news/1917/', '/news/1917' ], $m->exact_forms() );
		$this->assertSame( '/news/1917/', $m->owner( '/news/1917' ) );
	}

	public function test_an_address_that_reads_as_both_types_makes_both_exact() {
		$this->review( 'best-pick' );
		$this->post_in( 'best-pick', 'news' );

		add_filter( 'rewrite_rules_array', fn( $rules ) => [ 'news/([^/]+)/?$' => 'index.php?name=$matches[1]&mai_review=$matches[1]' ] + $rules );
		flush_rewrite_rules( false );

		$m = new AddressMatcher( [ '/news/best-pick/', '/review/best-pick/' ] );
		$this->assertSame( [], $m->suffixes() );
		$this->assertSame( '/news/best-pick/', $m->owner( '/news/best-pick/' ) );
		$this->assertSame( '/review/best-pick/', $m->owner( '/review/best-pick' ) );
	}
}
