<?php
/**
 * Extra paths and tags per post type (SPEC §8b F7, §9b).
 *
 * @package Performant\HeadlessToolkit
 */

namespace Performant\HeadlessToolkit\Changes;

use Performant\HeadlessToolkit\Core\Events;
use WP_Error;
use WP_Post;

/**
 * Stores the owner's patterns, checks them and expands them for one post.
 */
final class Rules {

	public const OPTION = 'perfheadless_path_rules';

	private const MAX_TYPES    = 20;
	private const MAX_PATTERNS = 10;
	private const PLACEHOLDERS = array( 'id', 'type', 'slug', 'path', 'parent_path', 'year', 'month' );

	/**
	 * Patterns already reported as skipped in this request.
	 *
	 * @var array<string, true>
	 */
	private static $seen = array();

	/**
	 * Forget which skips were reported (tests).
	 */
	public static function flush(): void {
		self::$seen = array();
	}

	/**
	 * The stored rules.
	 *
	 * @return array<string, array{paths: string[], tags: string[]}>
	 */
	public static function get(): array {
		$stored = get_option( self::OPTION, array() );
		$rules  = array();
		foreach ( is_array( $stored ) ? $stored : array() as $type => $whichs ) {
			if ( is_string( $type ) && is_array( $whichs ) ) {
				$rules[ $type ] = self::lists( $whichs );
			}
		}
		return $rules;
	}

	/**
	 * Check and store. Every list empty removes the option.
	 *
	 * @param array<mixed> $rules Rules keyed by post type.
	 * @return array<string, array{paths: string[], tags: string[]}>|WP_Error What is stored now.
	 */
	public static function save( array $rules ) {
		$checked = self::check( $rules );
		if ( is_wp_error( $checked ) ) {
			return $checked;
		}
		$clean = array();
		foreach ( $rules as $type => $whichs ) {
			$whichs = self::lists( (array) $whichs );
			if ( $whichs['paths'] || $whichs['tags'] ) {
				$clean[ (string) $type ] = $whichs;
			}
		}
		if ( $clean ) {
			update_option( self::OPTION, $clean, false );
		} else {
			delete_option( self::OPTION );
		}
		return $clean;
	}

	/**
	 * Check rules as typed; first failure wins.
	 *
	 * @param array<mixed> $rules Rules keyed by post type.
	 * @return true|WP_Error
	 */
	public static function check( array $rules ) {
		if ( count( $rules ) > self::MAX_TYPES ) {
			return self::refusal( __( 'At most 20 post types can have a rule', 'performant-headless-toolkit' ), '', '', 0 );
		}
		$stored = self::get();
		foreach ( $rules as $type => $whichs ) {
			$type = (string) $type;
			if ( ! is_array( $whichs ) || ( ! in_array( $type, Resolver::post_types(), true ) && ! isset( $stored[ $type ] ) ) ) {
				return self::refusal( __( 'This post type is not tracked now', 'performant-headless-toolkit' ), $type, '', 0 );
			}
			foreach ( array( 'paths', 'tags' ) as $which ) {
				$error = self::check_list( $type, $which, is_array( $whichs[ $which ] ?? null ) ? $whichs[ $which ] : array() );
				if ( $error ) {
					return $error;
				}
			}
		}
		return true;
	}

	/**
	 * The extra paths and tags of a post, from its type's rule.
	 *
	 * @param WP_Post $post The post.
	 * @return array{paths: string[], tags: string[]}
	 */
	public static function extras( WP_Post $post ): array {
		$out   = array(
			'paths' => array(),
			'tags'  => array(),
		);
		$rules = self::get();
		if ( ! isset( $rules[ $post->post_type ] ) || ! in_array( $post->post_type, Resolver::post_types(), true ) ) {
			return $out;
		}
		$values = self::values( $post );
		foreach ( array( 'paths', 'tags' ) as $which ) {
			foreach ( $rules[ $post->post_type ][ $which ] as $pattern ) {
				$value = strtr( $pattern, $values );
				if ( true === ( 'paths' === $which ? self::path_ok( $value ) : self::tag_ok( $value ) ) ) {
					$out[ $which ][] = $value;
				} else {
					self::skipped( $post->post_type, $pattern );
				}
			}
		}
		return $out;
	}

	/**
	 * Trimmed, non-empty strings of both lists.
	 *
	 * @param array<mixed> $whichs Lists as typed.
	 * @return array{paths: string[], tags: string[]}
	 */
	private static function lists( array $whichs ): array {
		$out = array();
		foreach ( array( 'paths', 'tags' ) as $which ) {
			$out[ $which ] = array();
			foreach ( is_array( $whichs[ $which ] ?? null ) ? $whichs[ $which ] : array() as $pattern ) {
				if ( is_string( $pattern ) && '' !== trim( $pattern ) ) {
					$out[ $which ][] = trim( $pattern );
				}
			}
		}
		return $out;
	}

	/**
	 * Check one list of patterns.
	 *
	 * @param string       $type    Post type.
	 * @param string       $which    paths or tags.
	 * @param array<mixed> $entries Patterns as typed.
	 */
	private static function check_list( string $type, string $which, array $entries ): ?WP_Error {
		$count = 0;
		foreach ( array_values( $entries ) as $index => $pattern ) {
			$pattern = is_string( $pattern ) ? trim( $pattern ) : '';
			if ( '' === $pattern ) {
				continue;
			}
			if ( ++$count > self::MAX_PATTERNS ) {
				return self::refusal( __( 'At most 10 patterns per list', 'performant-headless-toolkit' ), $type, $which, $index + 1 );
			}
			$reason = self::pattern_error( $pattern, 'paths' === $which );
			if ( $reason ) {
				return self::refusal( $reason, $type, $which, $index + 1 );
			}
		}
		return null;
	}

	/**
	 * Why a pattern is refused, '' when it is fine.
	 *
	 * @param string $pattern The pattern.
	 * @param bool   $is_path Path pattern (else tag).
	 */
	private static function pattern_error( string $pattern, bool $is_path ): string {
		preg_match_all( '/\{([^{}]*)\}/', $pattern, $found );
		$allowed = $is_path ? self::PLACEHOLDERS : array_diff( self::PLACEHOLDERS, array( 'path', 'parent_path' ) );
		if ( array_diff( $found[1], $allowed ) ) {
			return __( 'Use only {id}, {type}, {slug}, {path}, {parent_path}, {year} and {month}', 'performant-headless-toolkit' );
		}
		if ( $is_path ) {
			$starts = '/' === $pattern[0] || 0 === strpos( $pattern, '{path}' ) || 0 === strpos( $pattern, '{parent_path}' );
			if ( ! $starts ) {
				return __( 'A path starts with /', 'performant-headless-toolkit' );
			}
			return preg_match( '/[?#\s]/', $pattern ) ? __( 'A path has no ?, # or spaces', 'performant-headless-toolkit' ) : '';
		}
		return preg_match( '/\s/', $pattern ) || strlen( $pattern ) > 256 ? __( 'A tag is 1 to 256 characters with no spaces', 'performant-headless-toolkit' ) : '';
	}

	/**
	 * A 400 with where the fault is.
	 *
	 * @param string $reason    Plain words.
	 * @param string $post_type Post type, '' for none.
	 * @param string $which      paths, tags or ''.
	 * @param int    $line      1-based line, 0 for none.
	 */
	private static function refusal( string $reason, string $post_type, string $which, int $line ): WP_Error {
		return new WP_Error(
			'perfheadless_bad_rule',
			$reason,
			array(
				'status'    => 400,
				'post_type' => $post_type,
				'list'      => $which,
				'line'      => $line,
			)
		);
	}

	/**
	 * Placeholder values for one post.
	 *
	 * @param WP_Post $post The post.
	 * @return array<string, string>
	 */
	private static function values( WP_Post $post ): array {
		$values           = array(
			'{id}'          => (string) $post->ID,
			'{type}'        => $post->post_type,
			'{slug}'        => $post->post_name,
			'{path}'        => '',
			'{parent_path}' => '',
			'{year}'        => (string) mysql2date( 'Y', $post->post_date, false ),
			'{month}'       => (string) mysql2date( 'm', $post->post_date, false ),
		);
		$values['{path}'] = self::bare( $post );
		$parent           = $post->post_parent ? get_post( $post->post_parent ) : null;
		if ( $parent instanceof WP_Post ) {
			$values['{parent_path}'] = self::bare( $parent );
		}
		return $values;
	}

	/**
	 * A post's path with no trailing slash; '' for the home page.
	 *
	 * @param WP_Post $post The post.
	 */
	private static function bare( WP_Post $post ): string {
		if ( 'publish' !== $post->post_status ) {
			$post              = clone $post;
			$post->post_status = 'publish';
		}
		return untrailingslashit( Resolver::post_path( $post ) );
	}

	/**
	 * An expanded path is allowed (F7).
	 *
	 * @param string $path The path.
	 */
	private static function path_ok( string $path ): bool {
		return '/' === substr( $path, 0, 1 ) && false === strpos( $path, '//' ) && strlen( $path ) <= 1024 && ! preg_match( '/[?#\s]/', $path );
	}

	/**
	 * An expanded tag is allowed (F7).
	 *
	 * @param string $tag The tag.
	 */
	private static function tag_ok( string $tag ): bool {
		return '' !== $tag && strlen( $tag ) <= 256 && ! preg_match( '/\s/', $tag );
	}

	/**
	 * Write one warning per pattern per request.
	 *
	 * @param string $type    Post type.
	 * @param string $pattern The pattern.
	 */
	private static function skipped( string $type, string $pattern ): void {
		$key = $type . "\n" . $pattern;
		if ( isset( self::$seen[ $key ] ) ) {
			return;
		}
		self::$seen[ $key ] = true;
		Events::record(
			'rule',
			array(
				'post_type' => $type,
				'pattern'   => $pattern,
			),
			'warning',
			__( 'Pattern skipped: it expanded to an address that is not allowed.', 'performant-headless-toolkit' )
		);
	}
}
