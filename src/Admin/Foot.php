<?php
/**
 * The foot of the screen, on every tab: Keep data and Copy diagnostics (SPEC F6, CORE C8).
 *
 * @package Performant\HeadlessToolkit
 */

namespace Performant\HeadlessToolkit\Admin;

use Performant\HeadlessToolkit\Connection;
use Performant\HeadlessToolkit\Lifecycle;
use Performant\HeadlessToolkit\Diagnostics;

/**
 * The Keep data form post and the two blocks. The diagnostics text is built here, while the screen renders.
 */
final class Foot {

	public const ACTION = 'perfheadless_keep_data';

	/**
	 * Build with the connection.
	 *
	 * @param Connection $connection The connection.
	 */
	public function __construct( private Connection $connection ) {}

	/**
	 * Handle the posted form; the screen has checked the nonce and the capability.
	 *
	 * @return array<string, mixed> The result: a notice, and the tab to show again.
	 */
	public static function handle(): array {
		Lifecycle::set_keep_data( isset( $_POST['keep_data'] ) ); // phpcs:ignore WordPress.Security.NonceVerification.Missing -- verified by the screen.
		$tab = isset( $_POST['tab'] ) ? sanitize_key( wp_unslash( $_POST['tab'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Missing

		return array(
			'notice' => __( 'Saved.', 'performant-headless-toolkit' ),
			'tab'    => $tab,
		);
	}

	/**
	 * Print the foot.
	 *
	 * @param string                                                                        $tab    The open tab.
	 * @param array{colour: string, text: string, fix: string, guide: string, link: string} $header The status header's line, already worked out.
	 * @param array<string, int>|null                                                       $counts The changes per state, when the screen has them.
	 */
	public function render( string $tab, array $header, ?array $counts = null ): void {
		Diagnostics::prime();
		echo '<hr />';
		echo '<form method="post" action="' . esc_url( admin_url( 'tools.php?page=' . Screen::SLUG ) ) . '">';
		wp_nonce_field( self::ACTION );
		echo '<input type="hidden" name="perfheadless_action" value="' . esc_attr( self::ACTION ) . '" />';
		echo '<input type="hidden" name="tab" value="' . esc_attr( $tab ) . '" />';
		echo '<p><label><input type="checkbox" name="keep_data" value="1"' . checked( (bool) get_option( Lifecycle::KEEP_DATA_OPTION ), true, false ) . ' /> ';
		echo esc_html__( 'Keep data when the plugin is deleted', 'performant-headless-toolkit' ) . '</label><br />';
		echo '<span class="description">' . esc_html__( 'When this is on, deleting the plugin keeps the changes, the redirects and the log. The secret is always deleted.', 'performant-headless-toolkit' ) . '</span></p>';
		submit_button( __( 'Save', 'performant-headless-toolkit' ), 'secondary', 'perfheadless_keep_data_save', false );
		echo '</form>';

		echo '<h2><label for="perfheadless-diagnostics">' . esc_html__( 'Copy diagnostics', 'performant-headless-toolkit' ) . '</label></h2>';
		echo '<p>' . esc_html__( 'Paste this when you ask for help. It holds no address of your frontend and no secret.', 'performant-headless-toolkit' ) . '</p>';
		echo '<textarea readonly class="large-text code" rows="12" id="perfheadless-diagnostics">' . esc_textarea( ( new Diagnostics( $this->connection, $header, $counts ) )->text() ) . '</textarea>';
	}
}
