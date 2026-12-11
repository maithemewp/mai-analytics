<?php

declare( strict_types=1 );

use Mai\Analytics\PermalinkReader;

class Test_Permalink_Reader extends WP_UnitTestCase {

	private string $home = '';

	public function setUp(): void {
		parent::setUp();
		$this->home = (string) get_option( 'home' );
		$this->set_permalink_structure( '/%category%/%postname%/' );
		create_initial_taxonomies();
		$this->set_permalink_structure( '/%category%/%postname%/' );

		$category = self::factory()->category->create( [ 'slug' => 'news', 'name' => 'news' ] );
		self::factory()->post->create(
			[
				'post_name'     => 'hello',
				'post_category' => [ $category ],
			]
		);
	}

	public function tearDown(): void {
		$this->set_permalink_structure( '' );
		_unregister_post_type( 'mai_review' );
		_unregister_post_type( 'mai_note' );
		update_option( 'home', $this->home );
		parent::tearDown();
	}

	public function test_reads_a_current_post_address() {
		$vars = PermalinkReader::query_vars( '/news/hello/' );
		$this->assertSame( 'hello', $vars['name'] );
		$this->assertSame( 'news', $vars['category_name'] );
	}

	public function test_reads_an_old_category_address_as_the_post() {
		$this->assertSame( 'hello', PermalinkReader::query_vars( '/music/hello' )['name'] );
		$this->assertTrue( PermalinkReader::reads_as( '/music/hello', 'hello', 'post' ) );
	}

	public function test_a_page_path_reads_as_the_page() {
		$parent = self::factory()->post->create( [ 'post_type' => 'page', 'post_name' => 'services' ] );
		self::factory()->post->create(
			[
				'post_type'   => 'page',
				'post_name'   => 'about',
				'post_parent' => $parent,
			]
		);

		$vars = PermalinkReader::query_vars( '/services/about/' );
		$this->assertSame( 'services/about', $vars['pagename'] );
		$this->assertArrayNotHasKey( 'name', $vars );
		$this->assertFalse( PermalinkReader::reads_as( '/services/about/', 'about', 'post' ) );
	}

	public function test_a_tag_address_never_reads_as_a_post() {
		self::factory()->tag->create( [ 'slug' => 'hello', 'name' => 'hello' ] );
		$this->assertFalse( PermalinkReader::reads_as( '/tag/hello/', 'hello', 'post' ) );
	}

	public function test_a_custom_type_address_reads_as_its_type_only() {
		register_post_type(
			'mai_review',
			[
				'public'    => true,
				'rewrite'   => [ 'slug' => 'review' ],
				'query_var' => 'mai_review',
			]
		);
		$this->set_permalink_structure( '/%category%/%postname%/' );

		$this->assertTrue( PermalinkReader::reads_as( '/review/best-pick/', 'best-pick', 'mai_review' ) );
		$this->assertFalse( PermalinkReader::reads_as( '/review/best-pick/', 'best-pick', 'post' ) );
	}

	public function test_a_custom_type_without_a_query_var_reads_as_its_type() {
		register_post_type(
			'mai_note',
			[
				'public'    => true,
				'rewrite'   => [ 'slug' => 'note' ],
				'query_var' => false,
			]
		);
		$this->set_permalink_structure( '/%category%/%postname%/' );

		$this->assertTrue( PermalinkReader::reads_as( '/note/my-note', 'my-note', 'mai_note' ) );
		$this->assertFalse( PermalinkReader::reads_as( '/note/my-note', 'my-note', 'post' ) );
	}

	public function test_an_unknown_type_reads_as_nothing() {
		$this->assertFalse( PermalinkReader::reads_as( '/news/hello/', 'hello', 'mai_missing' ) );
	}

	public function test_case_and_encoding_are_ignored() {
		$this->assertTrue( PermalinkReader::reads_as( '/Music/HELLO/', 'hello', 'post' ) );
		$this->assertTrue( PermalinkReader::reads_as( '/news/caf%C3%A9/', 'café', 'post' ) );
	}

	public function test_normalize_decodes_then_lowercases() {
		$this->assertSame( 'café', PermalinkReader::normalize( 'CAF%C3%89' ) );
	}

	public function test_non_string_values_are_dropped() {
		add_filter(
			'rewrite_rules_array',
			static fn( array $rules ): array => [ 'odd/([^/]+)/?$' => 'index.php?name=$matches[1]&attachment[]=' ] + $rules
		);
		$this->set_permalink_structure( '/%category%/%postname%/' );

		$vars = PermalinkReader::query_vars( '/odd/thing/' );
		$this->assertSame( 'thing', $vars['name'] );
		$this->assertArrayNotHasKey( 'attachment', $vars );
	}

	public function test_plain_permalinks_read_nothing() {
		$this->set_permalink_structure( '' );
		$this->assertSame( [], PermalinkReader::query_vars( '/news/hello/' ) );
	}

	public function test_the_home_path_is_stripped() {
		update_option( 'home', 'https://example.org/blog' );
		$this->assertSame( 'hello', PermalinkReader::query_vars( '/blog/news/hello/' )['name'] );
	}

	public function test_an_address_outside_the_home_path_reads_nothing() {
		update_option( 'home', 'https://example.org/blog' );
		$this->assertSame( [], PermalinkReader::query_vars( '/other/news/hello/' ) );
	}

	/**
	 * A failed page lookup must not read as "not a page", or a child page's address could count toward a post with the same slug.
	 *
	 * @since 1.4.4
	 *
	 * @return void
	 */
	public function test_a_failed_page_lookup_throws() {
		global $wpdb;

		add_filter(
			'query',
			static fn( string $query ): string => str_contains( $query, 'SELECT ID, post_name, post_parent, post_type' ) ? 'SELECT FROM nowhere WHERE' : $query
		);

		$suppress = $wpdb->suppress_errors( true );

		try {
			PermalinkReader::query_vars( '/services/about/' );
			$this->fail( 'Expected the failed page lookup to throw.' );
		} catch ( \RuntimeException $e ) {
			$this->assertStringStartsWith( 'The page lookup for services/about failed: ', $e->getMessage() );
		} finally {
			$wpdb->suppress_errors( $suppress );
		}
	}
}
