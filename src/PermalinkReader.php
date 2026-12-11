<?php

declare( strict_types=1 );

namespace Mai\Analytics;

// Prevent direct file access.
defined( 'ABSPATH' ) || die;

/**
 * Reads an address with the site's rewrite rules, the way core's url_to_postid() does.
 *
 * It stops at the public query vars the address reads as, so no post is queried.
 *
 * @since 1.4.4
 */
final class PermalinkReader {

	/**
	 * Gets the public query vars an address reads as.
	 *
	 * Mirrors the rule loop and verbose page check of url_to_postid() in wp-includes/rewrite.php,
	 * without running the query, applying its url_to_postid filter or special-casing the front page.
	 * Unlike core, a path outside the home path reads as nothing. Only string values of public
	 * query vars are kept.
	 *
	 * @since 1.4.4
	 *
	 * @param string $path The address path, such as /news/hello/. Any query string or fragment is ignored.
	 *
	 * @throws \RuntimeException When the verbose page check's database lookup fails.
	 *
	 * @return array<string, string> The query vars, or an empty array when no rule matches, permalinks are plain, or the path is outside the home path.
	 */
	public static function query_vars( string $path ): array {
		global $wp, $wp_rewrite, $wpdb;

		$rules = $wp_rewrite->wp_rewrite_rules();

		if ( empty( $rules ) ) {
			return [];
		}

		$path = (string) strtok( (string) strtok( $path, '#' ), '?' );

		if ( ! $wp_rewrite->using_index_permalinks() ) {
			$path = str_replace( $wp_rewrite->index . '/', '', $path );
		}

		$home_path = (string) wp_parse_url( home_url( '/' ), PHP_URL_PATH );
		$path      = trailingslashit( $path );

		if ( ! str_starts_with( $path, $home_path ) ) {
			return [];
		}

		$request = trim( substr( $path, strlen( $home_path ) ), '/' );

		foreach ( $rules as $match => $query ) {
			if ( ! preg_match( "#^$match#", $request, $matches ) ) {
				continue;
			}

			if ( $wp_rewrite->use_verbose_page_rules && preg_match( '/pagename=\$matches\[([0-9]+)\]/', $query, $page_match ) ) {
				$page_path = $matches[ (int) $page_match[1] ] ?? '';
				$queries   = $wpdb->num_queries;
				$page      = get_page_by_path( $page_path );

				if ( ! $page ) {
					// get_page_by_path() returns null on a database error too. Only a query
					// this lookup ran counts, so a cache hit never reads a stale error.
					if ( $wpdb->num_queries > $queries && '' !== (string) $wpdb->last_error ) {
						throw new \RuntimeException( sprintf( 'The page lookup for %1$s failed: %2$s', $page_path, $wpdb->last_error ) );
					}

					continue;
				}

				$status = get_post_status_object( $page->post_status );

				if ( $status && ! $status->public && ! $status->protected && ! $status->private && $status->exclude_from_search ) {
					continue;
				}
			}

			$query = preg_replace( '!^.+\?!', '', $query );
			$query = \WP_MatchesMapRegex::apply( $query, $matches );

			parse_str( $query, $parsed );

			$vars = [];

			foreach ( $parsed as $key => $value ) {
				if ( is_string( $value ) && in_array( (string) $key, $wp->public_query_vars, true ) ) {
					$vars[ (string) $key ] = $value;
				}
			}

			return $vars;
		}

		return [];
	}

	/**
	 * Checks whether an address reads as a post of a given slug and type.
	 *
	 * @since 1.4.4
	 *
	 * @param string $path      The address path.
	 * @param string $slug      The post slug.
	 * @param string $post_type The post type.
	 *
	 * @return bool True when the site's rewrite rules read the address as that post.
	 */
	public static function reads_as( string $path, string $slug, string $post_type ): bool {
		return self::reads_vars_as( self::query_vars( $path ), $slug, $post_type );
	}

	/**
	 * Checks whether query vars read as a post of a given slug and type.
	 *
	 * @since 1.4.4
	 *
	 * @param array<string, string> $vars      The query vars from query_vars().
	 * @param string                $slug      The post slug.
	 * @param string                $post_type The post type.
	 *
	 * @return bool True when the vars name that post.
	 */
	public static function reads_vars_as( array $vars, string $slug, string $post_type ): bool {
		$slug = self::normalize( $slug );
		$name = isset( $vars['name'] ) ? self::normalize( $vars['name'] ) : null;

		if ( 'post' === $post_type ) {
			return $slug === $name && ( ! isset( $vars['post_type'] ) || 'post' === $vars['post_type'] );
		}

		$object = get_post_type_object( $post_type );

		if ( ! $object ) {
			return false;
		}

		$query_var = $object->query_var;

		if ( is_string( $query_var ) && '' !== $query_var && isset( $vars[ $query_var ] ) && $slug === self::normalize( $vars[ $query_var ] ) ) {
			return true;
		}

		return ( $vars['post_type'] ?? null ) === $post_type && $slug === $name;
	}

	/**
	 * Decodes percent-encoding and lowercases a slug so two spellings compare equal.
	 *
	 * @since 1.4.4
	 *
	 * @param string $value A slug or path segment.
	 *
	 * @return string The decoded, lowercased value.
	 */
	public static function normalize( string $value ): string {
		return self::lowercase( rawurldecode( $value ) );
	}

	/**
	 * Lowercases a string, multibyte safe when mbstring is loaded.
	 *
	 * @since 1.4.4
	 *
	 * @param string $value The string.
	 *
	 * @return string The lowercased string.
	 */
	public static function lowercase( string $value ): string {
		return function_exists( 'mb_strtolower' ) ? mb_strtolower( $value, 'UTF-8' ) : strtolower( $value );
	}
}
