<?php
/**
 * The Paths and tags tab: extra paths and tags per post type, as a plain form (SPEC F7, §9b).
 *
 * @package Performant\HeadlessToolkit
 */

namespace Performant\HeadlessToolkit\Admin;

use Performant\HeadlessToolkit\Changes\Resolver;
use Performant\HeadlessToolkit\Changes\Rules;
use Performant\HeadlessToolkit\Connection;
use WP_Error;

defined( 'ABSPATH' ) || exit;

/**
 * Handles the save with Changes\Rules (the code PUT /rules calls) and prints the tab. The screen has already
 * checked the capability and the nonce.
 */
final class RulesTab {

	public const ACTIONS = array( 'perfheadless_rules_save' );

	/**
	 * Build with what the screen has.
	 *
	 * @param Connection           $connection The connection.
	 * @param array<string, mixed> $result     The last action's result.
	 */
	public function __construct( private Connection $connection, private array $result = array() ) {}

	/**
	 * Save the posted rules, or keep what was typed with the first refusal.
	 *
	 * @return array<string, mixed>
	 */
	public static function handle(): array {
		$posted = isset( $_POST['rules'] ) && is_array( $_POST['rules'] ) ? wp_unslash( $_POST['rules'] ) : array(); // phpcs:ignore WordPress.Security.NonceVerification.Missing, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- verified by the screen; Rules::check() validates every line.
		$typed  = array();
		$rules  = array();
		foreach ( $posted as $type => $lists ) {
			if ( ! is_string( $type ) || ! is_array( $lists ) ) {
				continue;
			}
			foreach ( array( 'paths', 'tags' ) as $which ) {
				$text                     = isset( $lists[ $which ] ) && is_string( $lists[ $which ] ) ? $lists[ $which ] : '';
				$typed[ $type ][ $which ] = $text;
				$rules[ $type ][ $which ] = self::lines( $text );
			}
		}
		// A type that is not tracked now has disabled boxes, which are not posted: keep its rule as stored.
		foreach ( Rules::get() as $type => $lists ) {
			if ( ! isset( $rules[ $type ] ) && ! in_array( $type, Resolver::post_types(), true ) ) {
				$rules[ $type ] = $lists;
			}
		}

		$saved = Rules::save( $rules );
		if ( ! is_wp_error( $saved ) ) {
			return array( 'notice' => __( 'Saved.', 'performant-headless-toolkit' ) );
		}
		return array(
			'error' => new WP_Error( $saved->get_error_code(), self::describe( $saved ), $saved->get_error_data() ),
			'typed' => $typed,
		);
	}

	/**
	 * Print the tab.
	 */
	public function render(): void {
		if ( ! $this->connection->is_connected() ) {
			echo '<p>' . esc_html__( "Not connected yet. Enter your frontend's address and a shared secret. Nothing is sent until you switch a feature on.", 'performant-headless-toolkit' ) . '</p>';
			return;
		}
		if ( isset( $this->result['notice'] ) ) {
			echo '<div class="notice notice-success inline"><p>' . esc_html( (string) $this->result['notice'] ) . '</p></div>';
		}
		if ( isset( $this->result['error'] ) ) {
			echo '<div class="notice notice-error inline"><p>' . esc_html( $this->result['error']->get_error_message() ) . '</p></div>';
		}
		if ( ! $this->connection->is_active( 'refresh' ) ) {
			echo '<div class="notice notice-info inline"><p>' . esc_html__( 'Refresh is off, so these rules are not used now.', 'performant-headless-toolkit' ) . '</p></div>';
		}
		$stored = Rules::get();
		echo '<p>' . esc_html__( 'Extra addresses and tags to send with a change, one pattern a line.', 'performant-headless-toolkit' ) . '</p>';
		$this->render_placeholders();
		if ( ! $stored ) {
			echo '<p>' . esc_html__( "No extra paths or tags. Every change sends the post's own path, the front page, its archives and its terms.", 'performant-headless-toolkit' ) . '</p>';
		}

		echo '<form method="post" action="' . esc_url( admin_url( 'tools.php?page=' . Screen::SLUG . '&tab=rules' ) ) . '">';
		wp_nonce_field( 'perfheadless_rules_save' );
		echo '<input type="hidden" name="perfheadless_action" value="perfheadless_rules_save" /><table class="form-table" role="presentation"><tbody>';
		$tracked = Resolver::post_types();
		foreach ( $tracked as $type ) {
			$this->render_row( $type, $stored[ $type ] ?? array(), true );
		}
		foreach ( $stored as $type => $lists ) {
			if ( ! in_array( $type, $tracked, true ) ) {
				$this->render_row( $type, $lists, false );
			}
		}
		echo '</tbody></table>';
		submit_button( __( 'Save', 'performant-headless-toolkit' ) );
		echo '</form>';
	}

	/**
	 * Lines of a box: trimmed, blanks dropped.
	 *
	 * @param string $text What was typed.
	 * @return string[]
	 */
	private static function lines( string $text ): array {
		$split = preg_split( '/\R/', $text );
		$lines = array_map( 'trim', false === $split ? array() : $split );
		return array_values( array_filter( $lines, static fn( string $line ): bool => '' !== $line ) );
	}

	/**
	 * "Posts, Paths line 1: reason".
	 *
	 * @param WP_Error $error The refusal from Rules::check().
	 */
	private static function describe( WP_Error $error ): string {
		$data = (array) $error->get_error_data();
		$type = (string) ( $data['post_type'] ?? '' );
		if ( '' === $type ) {
			return $error->get_error_message();
		}
		$list = 'tags' === ( $data['list'] ?? '' ) ? __( 'Tags', 'performant-headless-toolkit' ) : __( 'Paths', 'performant-headless-toolkit' );
		if ( empty( $data['line'] ) ) {
			/* translators: 1: post type, 2: the reason. */
			return sprintf( __( '%1$s: %2$s', 'performant-headless-toolkit' ), self::label( $type ), $error->get_error_message() );
		}
		/* translators: 1: post type, 2: Paths or Tags, 3: line number, 4: the reason. */
		return sprintf( __( '%1$s, %2$s line %3$d: %4$s', 'performant-headless-toolkit' ), self::label( $type ), $list, (int) $data['line'], $error->get_error_message() );
	}

	/**
	 * A post type's plural label.
	 *
	 * @param string $type The post type.
	 */
	private static function label( string $type ): string {
		$object = get_post_type_object( $type );
		return $object ? (string) $object->labels->name : $type;
	}

	/**
	 * The placeholders and what they become.
	 */
	private function render_placeholders(): void {
		$rows = array(
			'{id}'          => __( "The post's ID", 'performant-headless-toolkit' ),
			'{type}'        => __( "The post's type", 'performant-headless-toolkit' ),
			'{slug}'        => __( "The post's slug", 'performant-headless-toolkit' ),
			'{path}'        => __( "The post's own path, with no trailing slash (paths only)", 'performant-headless-toolkit' ),
			'{parent_path}' => __( "The parent's path, with no trailing slash (paths only)", 'performant-headless-toolkit' ),
			'{year}'        => __( 'The year it was published', 'performant-headless-toolkit' ),
			'{month}'       => __( 'The month it was published, two digits', 'performant-headless-toolkit' ),
		);
		echo '<table class="widefat striped" style="max-width:720px"><thead><tr><th>' . esc_html__( 'Placeholder', 'performant-headless-toolkit' ) . '</th><th>' . esc_html__( 'What it becomes', 'performant-headless-toolkit' ) . '</th></tr></thead><tbody>';
		foreach ( $rows as $placeholder => $meaning ) {
			echo '<tr><td><code>' . esc_html( $placeholder ) . '</code></td><td>' . esc_html( $meaning ) . '</td></tr>';
		}
		echo '</tbody></table>';
	}

	/**
	 * One post type's row: two boxes and, with a rule, the preview line.
	 *
	 * @param string                                           $type    The post type.
	 * @param array{paths?: string[], tags?: string[]}|array{} $lists   The stored rule.
	 * @param bool                                             $tracked Whether the type is tracked now.
	 */
	private function render_row( string $type, array $lists, bool $tracked ): void {
		$label = self::label( $type );
		echo '<tr><th scope="row">' . esc_html( $label ) . '</th><td>';
		foreach ( array(
			'paths' => __( 'Paths', 'performant-headless-toolkit' ),
			'tags'  => __( 'Tags', 'performant-headless-toolkit' ),
		) as $which => $name ) {
			$value = $this->result['typed'][ $type ][ $which ] ?? implode( "\n", $lists[ $which ] ?? array() );
			$id    = 'perfheadless-rules-' . $type . '-' . $which;
			echo '<p><label for="' . esc_attr( $id ) . '">' . esc_html( $name ) . '<span class="screen-reader-text"> ' . esc_html( $label ) . '</span></label><br />';
			echo '<textarea id="' . esc_attr( $id ) . '" name="' . esc_attr( 'rules[' . $type . '][' . $which . ']' ) . '" rows="3" class="large-text code"' . ( $tracked ? '' : ' disabled' ) . '>' . esc_textarea( $value ) . '</textarea></p>';
		}
		if ( ! $tracked ) {
			echo '<p class="description">' . esc_html__( 'This post type is not tracked now', 'performant-headless-toolkit' ) . '</p>';
		} elseif ( $lists ) {
			$this->render_preview( $type, $label );
		}
		echo '</td></tr>';
	}

	/**
	 * The example line for the type's newest published post.
	 *
	 * @param string $type  The post type.
	 * @param string $label The type's label.
	 */
	private function render_preview( string $type, string $label ): void {
		$posts = get_posts(
			array(
				'post_type'        => $type,
				'post_status'      => 'publish',
				'numberposts'      => 1,
				'orderby'          => array(
					'post_date' => 'DESC',
					'ID'        => 'DESC',
				),
				'no_found_rows'    => true,
			)
		);
		if ( ! $posts ) {
			/* translators: %s: post type label. */
			echo '<p class="description">' . esc_html( sprintf( __( 'No published %s yet.', 'performant-headless-toolkit' ), $label ) ) . '</p>';
			return;
		}
		$extras = Rules::extras( $posts[0] );
		/* translators: 1: post title, 2: expanded paths, 3: expanded tags. */
		$line = sprintf( __( 'Example for %1$s: %2$s, %3$s', 'performant-headless-toolkit' ), get_the_title( $posts[0] ), implode( ' ', $extras['paths'] ), implode( ' ', $extras['tags'] ) );
		echo '<p class="description perfheadless-rules-preview">' . esc_html( $line ) . '</p>';
	}
}
