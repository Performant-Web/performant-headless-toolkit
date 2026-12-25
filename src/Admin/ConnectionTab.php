<?php
/**
 * The Connection tab's form: the fields, the secret row, the switches and their one line each (SPEC F1).
 *
 * @package Performant\HeadlessToolkit
 */

namespace Performant\HeadlessToolkit\Admin;

use Performant\HeadlessToolkit\Connection;
use Performant\HeadlessToolkit\Core\Settings;
use Performant\HeadlessToolkit\Secret;
use Performant\HeadlessToolkit\SwitchConstants;
use WP_Error;

/**
 * Prints the form. Never prints the secret: its field has no value (Must never 3).
 */
final class ConnectionTab {

	private const SWITCHES = array( 'preview_on', 'refresh_on', 'redirects_on', 'public_redirect_on' );

	/**
	 * The example files, in SPEC F1's order, relative to the examples folder. A missing one is left out.
	 */
	private const EXAMPLES = array(
		'app/api/revalidate/route.ts',
		'app/api/draft/route.ts',
		'lib/performant-headless.ts',
		'proxy.ts',
	);

	/**
	 * Build with what the screen has.
	 *
	 * @param Connection           $connection The connection.
	 * @param Secret               $secret     The secret store.
	 * @param array<string, mixed> $result     The last action's result.
	 */
	public function __construct( private Connection $connection, private Secret $secret, private array $result ) {}

	/**
	 * The settings form (SPEC F1's table).
	 *
	 * @param array<string, mixed> $values The saved or typed values.
	 */
	public function render_form( array $values ): void {
		echo '<form method="post" action="' . esc_url( admin_url( 'tools.php?page=' . Screen::SLUG ) ) . '"><table class="form-table" role="presentation"><tbody>';
		wp_nonce_field( 'perfheadless_save' );
		foreach ( SwitchConstants::wrong() as $name ) {
			/* translators: %s: a constant's name. */
			echo '<div class="notice notice-warning inline"><p>' . esc_html( sprintf( __( '%s must be true or false; the saved switch is used', 'performant-headless-toolkit' ), $name ) ) . '</p></div>';
		}
		echo '<input type="hidden" name="perfheadless_action" value="perfheadless_save" />';

		$this->row( 'frontend_url', __( 'Frontend address', 'performant-headless-toolkit' ), 'url', (string) ( $values['frontend_url'] ?? '' ), __( 'Where your frontend is hosted, like https://www.example.com', 'performant-headless-toolkit' ) );
		$this->secret_row();
		$this->row( 'revalidate_route', __( 'Revalidate route', 'performant-headless-toolkit' ), 'text', (string) ( $values['revalidate_route'] ?? '' ), '' );
		$this->row( 'preview_route', __( 'Preview route', 'performant-headless-toolkit' ), 'text', (string) ( $values['preview_route'] ?? '' ), '' );
		echo '<tr><th scope="row">' . esc_html__( 'Features', 'performant-headless-toolkit' ) . '</th><td>';
		foreach ( self::SWITCHES as $key ) {
			$this->switch_field( $key, ! empty( $values[ $key ] ) );
		}
		echo '</td></tr></tbody></table>';
		submit_button( __( 'Save', 'performant-headless-toolkit' ) );
		echo '</form>';
	}

	/**
	 * The closed "Frontend code" section: each example file that exists, read-only, for the owner to copy (SPEC F1).
	 * Prints nothing when no file exists, so the section appears as the milestones add files.
	 */
	public function render_examples(): void {
		$files = $this->example_files();
		if ( array() === $files ) {
			return;
		}

		echo '<details><summary>' . esc_html__( 'Frontend code', 'performant-headless-toolkit' ) . '</summary>';
		echo '<p class="description">' . esc_html__( "Copy these files into your Next.js app. They read PERFORMANT_HEADLESS_SECRET and WORDPRESS_URL from the frontend's environment; set them there.", 'performant-headless-toolkit' ) . '</p>';
		foreach ( $files as $number => $file ) {
			$id = 'perfheadless-example-' . ( $number + 1 );
			echo '<p><label for="' . esc_attr( $id ) . '">' . esc_html( $file['path'] ) . '</label><br />';
			echo '<textarea readonly class="large-text code" rows="12" id="' . esc_attr( $id ) . '">' . esc_textarea( $file['contents'] ) . '</textarea></p>';
		}
		echo '</details>';
	}

	/**
	 * The example files that exist, in order, with their contents. Read only while this tab renders.
	 *
	 * @return array<int, array{path: string, contents: string}>
	 */
	private function example_files(): array {
		$dir   = (string) apply_filters( 'perfheadless_examples_dir', PERFHEADLESS_DIR . '/examples/next-app-router' );
		$files = array();
		foreach ( self::EXAMPLES as $path ) {
			$file = $dir . '/' . $path;
			if ( is_file( $file ) && is_readable( $file ) ) {
				$files[] = array(
					'path'     => $path,
					'contents' => (string) file_get_contents( $file ), // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- a plugin file, read on this screen only.
				);
			}
		}

		return $files;
	}

	/**
	 * One text row, with its error next to it when the save refused it.
	 *
	 * @param string $name  Field name.
	 * @param string $label Label.
	 * @param string $type  Input type.
	 * @param string $value Value.
	 * @param string $help  Help text.
	 */
	private function row( string $name, string $label, string $type, string $value, string $help ): void {
		$id = 'perfheadless-' . $name;
		echo '<tr><th scope="row"><label for="' . esc_attr( $id ) . '">' . esc_html( $label ) . '</label></th><td>';
		printf( '<input type="%1$s" name="%2$s" id="%3$s" value="%4$s" class="regular-text"%5$s />', esc_attr( $type ), esc_attr( $name ), esc_attr( $id ), esc_attr( $value ), $this->describedby( $name ) ? ' aria-describedby="' . esc_attr( $id ) . '-error"' : '' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- the attribute is escaped above.
		$this->field_error( $name );
		if ( '' !== $help ) {
			echo '<p class="description">' . esc_html( $help ) . '</p>';
		}
		echo '</td></tr>';
	}

	/**
	 * The secret row: never given a value.
	 */
	private function secret_row(): void {
		$set   = $this->secret->exists();
		$label = $set ? __( 'Replace the secret', 'performant-headless-toolkit' ) : __( 'Secret', 'performant-headless-toolkit' );
		echo '<tr><th scope="row"><label for="perfheadless-secret">' . esc_html( $label ) . '</label></th><td>';
		printf( '<input type="password" name="secret" id="perfheadless-secret" value="" autocomplete="new-password" class="regular-text"%s />', $this->describedby( 'secret' ) ? ' aria-describedby="perfheadless-secret-error"' : '' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- constant strings.
		$this->field_error( 'secret' );
		if ( $set ) {
			$when   = Settings::state()['secret_set'];
			$format = get_option( 'date_format' );
			/* translators: %s: the date the secret was saved. */
			$text = null !== $when ? sprintf( __( 'A secret is saved (set %s). Leave this empty to keep it.', 'performant-headless-toolkit' ), wp_date( (string) $format, (int) $when ) ) : __( 'A secret is saved. Leave this empty to keep it.', 'performant-headless-toolkit' );
			echo '<p class="description">' . esc_html( $text ) . '</p>';
		}
		echo '<p class="description">' . esc_html__( 'Generate one, or run openssl rand -hex 32, and put the same value in the frontend\'s environment as PERFORMANT_HEADLESS_SECRET.', 'performant-headless-toolkit' ) . '</p>';
		echo '</td></tr>';
	}

	/**
	 * A switch with its one line.
	 *
	 * @param string $key     The setting.
	 * @param bool   $checked Whether it is on.
	 */
	private function switch_field( string $key, bool $checked ): void {
		$labels  = array(
			'preview_on'         => __( 'Preview', 'performant-headless-toolkit' ),
			'refresh_on'         => __( 'Refresh the frontend when content changes', 'performant-headless-toolkit' ),
			'redirects_on'       => __( 'Publish the list of old and new addresses', 'performant-headless-toolkit' ),
			'public_redirect_on' => __( 'Send visitors to the frontend', 'performant-headless-toolkit' ),
		);
		$owner   = SwitchConstants::owner( $key );
		$checked = $owner ?? $checked;
		echo '<p><label><input type="checkbox" name="' . esc_attr( $key ) . '" value="1"' . checked( $checked, true, false ) . ( null !== $owner ? ' disabled' : '' ) . ' /> ' . esc_html( $labels[ $key ] ) . '</label><br />';
		echo '<span class="description">' . esc_html( $this->switch_line( $key ) ) . '</span>';
		if ( null !== $owner ) {
			echo '<br /><span class="description">' . esc_html__( 'Set in wp-config.php', 'performant-headless-toolkit' ) . '</span>';
		}
		echo '</p>';
	}

	/**
	 * What one switch sends or shows, and to whom (SPEC §13).
	 *
	 * @param string $key The setting.
	 */
	private function switch_line( string $key ): string {
		$settings = $this->connection->settings();
		$address  = '' !== $settings['frontend_url'] ? (string) $settings['frontend_url'] : __( 'the frontend', 'performant-headless-toolkit' );
		$has      = '' !== $settings['frontend_url'];

		switch ( $key ) {
			case 'preview_on':
				/* translators: %s: the preview address. */
				return sprintf( __( "Preview sends the editor's browser to %s with a link that opens that one draft for 15 minutes.", 'performant-headless-toolkit' ), $has ? $this->connection->url_for( 'preview' ) : $address );
			case 'refresh_on':
				/* translators: %s: the revalidate address. */
				return sprintf( __( 'When a public post or term changes, this site sends %s its paths and tags, signed with the secret.', 'performant-headless-toolkit' ), $has ? $this->connection->url_for( 'revalidate' ) : $address );
			case 'redirects_on':
				/* translators: %s: the REST address of the redirects list. */
				return sprintf( __( 'Anyone can read the list of old and new addresses of public pages at %s.', 'performant-headless-toolkit' ), rest_url( 'performant-headless/v1/redirects' ) );
		}

		/* translators: %s: the frontend address. */
		return sprintf( __( "Visitors who can't edit posts are sent from this WordPress address to the same path on %s.", 'performant-headless-toolkit' ), $address );
	}

	/**
	 * Whether the last save refused this field.
	 *
	 * @param string $name Field name.
	 */
	private function describedby( string $name ): bool {
		return ( $this->result['field'] ?? '' ) === $name;
	}

	/**
	 * The refused field's message, next to it.
	 *
	 * @param string $name Field name.
	 */
	private function field_error( string $name ): void {
		if ( $this->describedby( $name ) && $this->result['error'] instanceof WP_Error ) {
			echo '<p class="description" id="perfheadless-' . esc_attr( $name ) . '-error" style="color:#d63638">' . esc_html( $this->result['error']->get_error_message() ) . '</p>';
		}
	}
}
