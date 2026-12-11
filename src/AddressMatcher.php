<?php

declare( strict_types=1 );

namespace Mai\Analytics;

// Prevent direct file access.
defined( 'ABSPATH' ) || die;

/**
 * Sorts requested paths into slug matches and exact matches, and finds the path an address counts toward.
 *
 * A rule post counts every address whose last segment is its slug and that the site's
 * permalink rules read as that post. Every other path counts only its own exact forms.
 *
 * @since 1.4.4
 */
final class AddressMatcher {

	/**
	 * The rule posts, in request order.
	 *
	 * Each entry holds the requested path, the stored slug, the decoded and lowercased slug, and the post type.
	 *
	 * @since 1.4.4
	 *
	 * @var array<int, array{path: string, slug: string, key: string, type: string}>
	 */
	private array $rules = [];

	/**
	 * The exact paths, in request order.
	 *
	 * @since 1.4.4
	 *
	 * @var string[]
	 */
	private array $exact = [];

	/**
	 * The exact forms, lowercased, each mapped to the first requested path that gives it.
	 *
	 * @since 1.4.4
	 *
	 * @var array<string, string>
	 */
	private array $forms = [];

	/**
	 * The query vars read for each address, so one address is read once.
	 *
	 * @since 1.4.4
	 *
	 * @var array<string, array<string, string>>
	 */
	private array $vars = [];

	/**
	 * Sorts the requested paths.
	 *
	 * @since 1.4.4
	 *
	 * @param string[] $paths The requested paths.
	 *
	 * @return void
	 */
	public function __construct( array $paths ) {
		$paths = array_values( array_unique( array_map( 'strval', $paths ) ) );
		$rules = [];

		foreach ( $paths as $index => $path ) {
			$rule = $this->rule_for( $path );

			if ( $rule ) {
				$rules[ $index ] = $rule;
			}
		}

		$exact = $this->ambiguous( $rules );

		foreach ( $paths as $index => $path ) {
			if ( isset( $rules[ $index ] ) && ! isset( $exact[ $index ] ) ) {
				$this->rules[] = $rules[ $index ];
				continue;
			}

			$this->exact[] = $path;

			foreach ( $this->forms_for( $path ) as $form ) {
				$key = PermalinkReader::lowercase( $form );

				if ( ! isset( $this->forms[ $key ] ) ) {
					$this->forms[ $key ] = $path;
				}
			}
		}
	}

	/**
	 * Gets the ENDS_WITH values for the rule posts.
	 *
	 * Per post: the decoded slug with and without a trailing slash, then the stored slug the same way when it differs.
	 *
	 * @since 1.4.4
	 *
	 * @return string[] The values, unique, in request order.
	 */
	public function suffixes(): array {
		$suffixes = [];

		foreach ( $this->rules as $rule ) {
			$decoded    = rawurldecode( $rule['slug'] );
			$suffixes[] = '/' . $decoded;
			$suffixes[] = '/' . $decoded . '/';

			if ( $decoded !== $rule['slug'] ) {
				$suffixes[] = '/' . $rule['slug'];
				$suffixes[] = '/' . $rule['slug'] . '/';
			}
		}

		return array_values( array_unique( $suffixes ) );
	}

	/**
	 * Gets the in-list values for the exact objects.
	 *
	 * @since 1.4.4
	 *
	 * @return string[] The values, unique, in request order.
	 */
	public function exact_forms(): array {
		$forms = [];

		foreach ( $this->exact as $path ) {
			foreach ( $this->forms_for( $path ) as $form ) {
				$forms[] = $form;
			}
		}

		return array_values( array_unique( $forms ) );
	}

	/**
	 * Finds the requested path an address counts toward.
	 *
	 * An address equal to one of a path's exact forms belongs to that path first. Otherwise it
	 * belongs to the one rule post whose slug is its last segment and that it reads as. When more
	 * than one rule post qualifies, it counts toward none.
	 *
	 * @since 1.4.4
	 *
	 * @param string $address An address from the report, such as /music/hello.
	 *
	 * @return string|null The requested path, or null when the address counts toward none.
	 */
	public function owner( string $address ): ?string {
		$key = PermalinkReader::lowercase( $address );

		if ( isset( $this->forms[ $key ] ) ) {
			return $this->forms[ $key ];
		}

		$slug = self::last_segment( $address );

		if ( '' === $slug ) {
			return null;
		}

		$owners = [];

		foreach ( $this->rules as $rule ) {
			if ( $rule['key'] === $slug && PermalinkReader::reads_vars_as( $this->vars_for( $address ), $rule['slug'], $rule['type'] ) ) {
				$owners[] = $rule['path'];
			}
		}

		return 1 === count( $owners ) ? $owners[0] : null;
	}

	/**
	 * Builds the rule entry for a requested path, or null when the path gets exact matching.
	 *
	 * The path gets the rule when it isn't the front page, empty, or carrying a query string,
	 * url_to_postid() resolves it to a post of a non-hierarchical type whose slug isn't all digits,
	 * and the path's last segment is that slug and reads as that post under the permalink rules.
	 * Anything else keeps exact matching, so no post counts less than before.
	 *
	 * @since 1.4.4
	 *
	 * @param string $path The requested path.
	 *
	 * @return array{path: string, slug: string, key: string, type: string}|null The rule post, or null when the path gets exact matching.
	 */
	private function rule_for( string $path ): ?array {
		if ( self::only_itself( $path ) ) {
			return null;
		}

		// get_post() reads an empty ID as the global post, so a zero ID stops here.
		$id = url_to_postid( self::site_root() . $path );

		if ( ! $id ) {
			return null;
		}

		$post = get_post( $id );

		if ( ! $post instanceof \WP_Post || is_post_type_hierarchical( $post->post_type ) ) {
			return null;
		}

		$slug = (string) $post->post_name;
		$key  = PermalinkReader::normalize( $slug );

		if ( '' === $slug || ctype_digit( rawurldecode( $slug ) ) || $key !== self::last_segment( $path ) ) {
			return null;
		}

		if ( ! PermalinkReader::reads_vars_as( $this->vars_for( $path ), $slug, $post->post_type ) ) {
			return null;
		}

		return [
			'path' => $path,
			'slug' => $slug,
			'key'  => $key,
			'type' => $post->post_type,
		];
	}

	/**
	 * Finds rule posts that share a slug where either one's path also reads as the other's type.
	 *
	 * Without this, a post's own address could have two owners and count toward neither.
	 *
	 * @since 1.4.4
	 *
	 * @param array<int, array{path: string, slug: string, key: string, type: string}> $rules The rule posts, keyed by request index.
	 *
	 * @return array<int, true> The request indexes that move to exact matching.
	 */
	private function ambiguous( array $rules ): array {
		$exact   = [];
		$indexes = array_keys( $rules );
		$count   = count( $indexes );

		for ( $i = 0; $i < $count; $i++ ) {
			for ( $j = $i + 1; $j < $count; $j++ ) {
				$a = $rules[ $indexes[ $i ] ];
				$b = $rules[ $indexes[ $j ] ];

				if ( $a['key'] !== $b['key'] ) {
					continue;
				}

				$a_reads_as_b = PermalinkReader::reads_vars_as( $this->vars_for( $a['path'] ), $b['slug'], $b['type'] );
				$b_reads_as_a = PermalinkReader::reads_vars_as( $this->vars_for( $b['path'] ), $a['slug'], $a['type'] );

				if ( $a_reads_as_b || $b_reads_as_a ) {
					$exact[ $indexes[ $i ] ] = true;
					$exact[ $indexes[ $j ] ] = true;
				}
			}
		}

		return $exact;
	}

	/**
	 * Gets the exact forms of a path: the path, the path with its trailing slash toggled, and the decoded path both ways.
	 *
	 * The front page, an empty path and a path with a query string give only themselves.
	 *
	 * @since 1.4.4
	 *
	 * @param string $path The requested path.
	 *
	 * @return string[] The forms, unique, never an empty string.
	 */
	private function forms_for( string $path ): array {
		if ( self::only_itself( $path ) ) {
			$forms = [ $path ];
		} else {
			$decoded = rawurldecode( $path );
			$forms   = [ $path, self::toggle_slash( $path ), $decoded, self::toggle_slash( $decoded ) ];
		}

		return array_values( array_unique( array_filter( $forms, static fn( string $form ): bool => '' !== $form ) ) );
	}

	/**
	 * Gets the query vars an address reads as, reading each address once.
	 *
	 * @since 1.4.4
	 *
	 * @param string $address The address.
	 *
	 * @return array<string, string> The query vars.
	 */
	private function vars_for( string $address ): array {
		if ( ! array_key_exists( $address, $this->vars ) ) {
			$this->vars[ $address ] = PermalinkReader::query_vars( $address );
		}

		return $this->vars[ $address ];
	}

	/**
	 * Gets the scheme, host and port of the home URL, without its path.
	 *
	 * @since 1.4.4
	 *
	 * @return string The site root, such as https://example.org.
	 */
	private static function site_root(): string {
		$parts = wp_parse_url( home_url() );

		if ( ! is_array( $parts ) || empty( $parts['host'] ) ) {
			return '';
		}

		$root = ( $parts['scheme'] ?? 'http' ) . '://' . $parts['host'];

		if ( ! empty( $parts['port'] ) ) {
			$root .= ':' . $parts['port'];
		}

		return $root;
	}

	/**
	 * Gets the last segment of a path, decoded and lowercased.
	 *
	 * Doesn't use basename(), which depends on the locale for multibyte text.
	 *
	 * @since 1.4.4
	 *
	 * @param string $path The path.
	 *
	 * @return string The last segment, or an empty string when there is none.
	 */
	private static function last_segment( string $path ): string {
		$path     = trim( $path, '/' );
		$position = strrpos( $path, '/' );
		$segment  = false === $position ? $path : substr( $path, $position + 1 );

		return PermalinkReader::normalize( $segment );
	}

	/**
	 * Checks whether a path is matched only as given: the front page, an empty path, or a path with a query string.
	 *
	 * @since 1.4.4
	 *
	 * @param string $path The requested path.
	 *
	 * @return bool True when the path gets no slug rule and no other forms.
	 */
	private static function only_itself( string $path ): bool {
		return '' === $path || '/' === $path || str_contains( $path, '?' );
	}

	/**
	 * Adds a trailing slash to a path that has none, or removes the one it has.
	 *
	 * @since 1.4.4
	 *
	 * @param string $path The path.
	 *
	 * @return string The path with its trailing slash toggled.
	 */
	private static function toggle_slash( string $path ): string {
		return str_ends_with( $path, '/' ) ? substr( $path, 0, -1 ) : $path . '/';
	}

}
