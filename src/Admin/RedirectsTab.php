<?php
/**
 * The Redirects tab: the paged list, search, Delete, the add form and the list's address (SPEC F4, F6).
 *
 * @package Performant\HeadlessToolkit
 */

namespace Performant\HeadlessToolkit\Admin;

use Performant\HeadlessToolkit\Connection;
use Performant\HeadlessToolkit\Lifecycle;
use Performant\HeadlessToolkit\Redirects\Store;
use WP_Error;

defined( 'ABSPATH' ) || exit;

/**
 * Handles the two form posts with the Store, and prints the tab. The screen has already checked the capability and the nonce.
 */
final class RedirectsTab {

	public const ACTIONS = array( 'perfheadless_redirect_add', 'perfheadless_redirect_delete' );

	private const PER_PAGE = 50;

	/**
	 * Build with what the screen has.
	 *
	 * @param Connection           $connection The connection.
	 * @param array<string, mixed> $result     The last action's result.
	 */
	public function __construct( private Connection $connection, private array $result = array() ) {}

	/**
	 * Run a posted action and return its result: a notice, or an error with the field and the typed values.
	 *
	 * @param string $action One of ACTIONS.
	 * @return array<string, mixed>
	 */
	public static function handle( string $action ): array {
		$store = new Store();
		if ( 'perfheadless_redirect_delete' === $action ) {
			$id = isset( $_POST['id'] ) ? absint( $_POST['id'] ) : 0; // phpcs:ignore WordPress.Security.NonceVerification.Missing -- verified by the screen.
			return $store->delete( $id )
				? array( 'notice' => __( 'Redirect deleted.', 'performant-headless-toolkit' ) )
				: array( 'error' => new WP_Error( 'perfheadless_gone', __( 'That redirect no longer exists.', 'performant-headless-toolkit' ) ) );
		}
		$typed = array();
		foreach ( array( 'source', 'destination' ) as $key ) {
			$typed[ $key ] = isset( $_POST[ $key ] ) && is_string( $_POST[ $key ] ) ? trim( sanitize_text_field( wp_unslash( $_POST[ $key ] ) ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Missing -- verified by the screen.
		}
		$typed['temporary'] = isset( $_POST['temporary'] ); // phpcs:ignore WordPress.Security.NonceVerification.Missing
		$added              = $store->add( $typed['source'], $typed['destination'], $typed['temporary'] );
		if ( ! is_wp_error( $added ) ) {
			return array( 'notice' => __( 'Redirect added.', 'performant-headless-toolkit' ) );
		}
		$fields = array(
			'perfheadless_bad_source'      => 'source',
			'perfheadless_redirect_exists' => 'source',
			'perfheadless_bad_destination' => 'destination',
		);

		return array(
			'error' => $added,
			'field' => $fields[ $added->get_error_code() ] ?? '',
			'typed' => $typed,
		);
	}

	/**
	 * Print the tab.
	 */
	public function render(): void {
		if ( ! Lifecycle::ensure() ) {
			return; // The status header's red line says why.
		}
		if ( isset( $this->result['notice'] ) ) {
			echo '<div class="notice notice-success inline"><p>' . esc_html( (string) $this->result['notice'] ) . '</p></div>';
		}
		if ( isset( $this->result['error'] ) ) {
			echo '<div class="notice notice-error inline"><p>' . esc_html( $this->result['error']->get_error_message() ) . '</p></div>';
		}
		$this->render_address();
		$this->render_form();

		$search = isset( $_GET['s'] ) && is_string( $_GET['s'] ) ? trim( sanitize_text_field( wp_unslash( $_GET['s'] ) ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- a read-only search.
		$paged  = isset( $_GET['paged'] ) ? absint( $_GET['paged'] ) : 1; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$data   = ( new Store() )->page( $search, $paged, self::PER_PAGE );

		$this->render_search( $search );
		if ( ! $data['rows'] ) {
			$none = '' === $search ? __( "No redirects yet. One is added when you change a published page's address, or add your own.", 'performant-headless-toolkit' ) : __( 'No redirects match your search.', 'performant-headless-toolkit' );
			echo '<p>' . esc_html( $none ) . '</p>';
			return;
		}
		$url = $this->url( $search, $data['page'] );
		$this->render_rows( $data['rows'], $url );
		$links = paginate_links(
			array(
				'base'      => add_query_arg( 'paged', '%#%', $this->url( $search, 1 ) ),
				'format'    => '',
				'current'   => $data['page'],
				'total'     => (int) ceil( $data['total'] / self::PER_PAGE ),
				'prev_text' => '&lsaquo;',
				'next_text' => '&rsaquo;',
			)
		);
		if ( $links ) {
			echo '<div class="tablenav"><div class="tablenav-pages">' . $links . '</div></div>'; // phpcs:ignore WordPress.Security.EscapeOutput -- built and escaped by paginate_links().
		}
	}

	/**
	 * The tab's address, keeping the search and the page.
	 *
	 * @param string $search The search.
	 * @param int    $page   The page.
	 */
	private function url( string $search, int $page ): string {
		$args = array(
			'page' => Screen::SLUG,
			'tab'  => 'redirects',
		);
		if ( '' !== $search ) {
			$args['s'] = $search;
		}
		if ( $page > 1 ) {
			$args['paged'] = $page;
		}

		return add_query_arg( rawurlencode_deep( $args ), admin_url( 'tools.php' ) );
	}

	/**
	 * Where the list is published, or how to publish it.
	 */
	private function render_address(): void {
		if ( $this->connection->is_active( 'redirects' ) ) {
			/* translators: %s: the REST address of the redirects list. */
			$text = sprintf( esc_html__( 'The list is published at %s.', 'performant-headless-toolkit' ), '<code>' . esc_html( rest_url( 'performant-headless/v1/redirects' ) ) . '</code>' );
		} else {
			$text = esc_html__( "The list isn't published. Switch on 'Publish the list of old and new addresses' on the Connection tab.", 'performant-headless-toolkit' );
		}
		echo '<p>' . $text . '</p>'; // phpcs:ignore WordPress.Security.EscapeOutput -- escaped above.
	}

	/**
	 * The add form (SPEC F4).
	 */
	private function render_form(): void {
		$typed = $this->result['typed'] ?? array();
		echo '<h2>' . esc_html__( 'Add a redirect', 'performant-headless-toolkit' ) . '</h2>';
		echo '<form method="post" action="' . esc_url( admin_url( 'tools.php?page=' . Screen::SLUG . '&tab=redirects' ) ) . '"><table class="form-table" role="presentation"><tbody>';
		wp_nonce_field( 'perfheadless_redirect_add' );
		echo '<input type="hidden" name="perfheadless_action" value="perfheadless_redirect_add" />';
		$this->row( 'source', __( 'From', 'performant-headless-toolkit' ), '/old-page', (string) ( $typed['source'] ?? '' ) );
		$this->row( 'destination', __( 'To', 'performant-headless-toolkit' ), '/new-page/', (string) ( $typed['destination'] ?? '' ) );
		echo '<tr><th scope="row">' . esc_html__( 'Kind', 'performant-headless-toolkit' ) . '</th><td><label><input type="checkbox" name="temporary" value="1"' . checked( ! empty( $typed['temporary'] ), true, false ) . ' /> ' . esc_html__( 'Temporary redirect', 'performant-headless-toolkit' ) . '</label></td></tr>';
		echo '</tbody></table>';
		submit_button( __( 'Add redirect', 'performant-headless-toolkit' ) );
		echo '</form>';
	}

	/**
	 * One text row of the add form, marked when the last add refused it.
	 *
	 * @param string $name        Field name.
	 * @param string $label       Label.
	 * @param string $placeholder Placeholder.
	 * @param string $value       Typed value.
	 */
	private function row( string $name, string $label, string $placeholder, string $value ): void {
		$id      = 'perfheadless-' . $name;
		$invalid = ( $this->result['field'] ?? '' ) === $name;
		echo '<tr><th scope="row"><label for="' . esc_attr( $id ) . '">' . esc_html( $label ) . '</label></th><td>';
		printf( '<input type="text" name="%1$s" id="%2$s" value="%3$s" placeholder="%4$s" class="regular-text"%5$s />', esc_attr( $name ), esc_attr( $id ), esc_attr( $value ), esc_attr( $placeholder ), $invalid ? ' aria-invalid="true" aria-describedby="' . esc_attr( $id ) . '-error"' : '' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped above.
		if ( $invalid ) {
			echo '<p class="description" id="' . esc_attr( $id ) . '-error" style="color:#d63638">' . esc_html( $this->result['error']->get_error_message() ) . '</p>';
		}
		echo '</td></tr>';
	}

	/**
	 * The search box: a GET form.
	 *
	 * @param string $search The current search.
	 */
	private function render_search( string $search ): void {
		echo '<form method="get" action="' . esc_url( admin_url( 'tools.php' ) ) . '"><p class="search-box">';
		echo '<input type="hidden" name="page" value="' . esc_attr( Screen::SLUG ) . '" /><input type="hidden" name="tab" value="redirects" />';
		echo '<label class="screen-reader-text" for="perfheadless-redirect-search">' . esc_html__( 'Search redirects', 'performant-headless-toolkit' ) . '</label>';
		echo '<input type="search" id="perfheadless-redirect-search" name="s" value="' . esc_attr( $search ) . '" /> ';
		submit_button( __( 'Search redirects', 'performant-headless-toolkit' ), '', '', false );
		echo '</p></form>';
	}

	/**
	 * The table.
	 *
	 * @param array<int, array<string, mixed>> $rows The page's rows.
	 * @param string                           $url  The tab's address with the search and page, where Delete posts.
	 */
	private function render_rows( array $rows, string $url ): void {
		$heads = array(
			'source'      => __( 'Source', 'performant-headless-toolkit' ),
			'destination' => __( 'Destination', 'performant-headless-toolkit' ),
			'kind'        => __( 'Kind', 'performant-headless-toolkit' ),
			'origin'      => __( 'Origin', 'performant-headless-toolkit' ),
			'added'       => __( 'Added', 'performant-headless-toolkit' ),
			'actions'     => __( 'Actions', 'performant-headless-toolkit' ),
		);
		echo '<table class="wp-list-table widefat fixed striped"><thead><tr>';
		$first = true;
		foreach ( $heads as $key => $head ) {
			// The primary heading keeps its label on a phone, as its body cell does.
			$class = 'column-' . $key . ( $first ? ' column-primary' : '' );
			echo '<th scope="col" class="' . esc_attr( $class ) . '">' . esc_html( $head ) . '</th>';
			$first = false;
		}
		echo '</tr></thead><tbody>';
		foreach ( $rows as $row ) {
			$kind   = (int) $row['permanent'] ? __( 'Permanent', 'performant-headless-toolkit' ) : __( 'Temporary', 'performant-headless-toolkit' );
			$origin = 'auto' === $row['origin'] ? __( 'Automatic', 'performant-headless-toolkit' ) : __( 'By hand', 'performant-headless-toolkit' );
			$added  = wp_date( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), (int) strtotime( $row['created'] . ' UTC' ) );
			$cells  = array(
				'source'      => esc_html( (string) $row['source'] ),
				'destination' => esc_html( (string) $row['destination'] ),
				'kind'        => esc_html( $kind ),
				'origin'      => esc_html( $origin ),
				'added'       => esc_html( (string) $added ),
				'actions'     => $this->delete_form( (int) $row['id'], $url ),
			);
			echo '<tr>' . $this->cells( $heads, $cells ) . '</tr>'; // phpcs:ignore WordPress.Security.EscapeOutput -- escaped where built.
		}
		echo '</tbody></table>';
	}

	/**
	 * One row's cells, as WordPress's responsive list table wants them: the first is the primary cell with the toggle, and every other cell names its column for narrow screens.
	 *
	 * @param array<string, string> $heads The headings, keyed like the cells.
	 * @param array<string, string> $cells The cells' escaped HTML, keyed the same.
	 */
	private function cells( array $heads, array $cells ): string {
		$html  = '';
		$first = true;
		foreach ( $heads as $key => $head ) {
			$html .= $first
				? '<td class="column-' . $key . ' column-primary">' . $cells[ $key ] . '<button type="button" class="toggle-row"><span class="screen-reader-text">' . esc_html__( 'Show more details', 'performant-headless-toolkit' ) . '</span></button></td>'
				: '<td class="column-' . $key . '" data-colname="' . esc_attr( $head ) . '">' . $cells[ $key ] . '</td>';
			$first = false;
		}

		return $html;
	}

	/**
	 * One row's Delete form.
	 *
	 * @param int    $id  Row id.
	 * @param string $url Where to post.
	 */
	private function delete_form( int $id, string $url ): string {
		ob_start();
		echo '<form method="post" action="' . esc_url( $url ) . '">';
		echo '<input type="hidden" name="_wpnonce" value="' . esc_attr( wp_create_nonce( 'perfheadless_redirect_delete' ) ) . '" />'; // No id: fifty rows would repeat it.
		echo '<input type="hidden" name="perfheadless_action" value="perfheadless_redirect_delete" /><input type="hidden" name="id" value="' . (int) $id . '" />';
		submit_button( __( 'Delete', 'performant-headless-toolkit' ), 'link-delete small', '', false );
		echo '</form>';

		return (string) ob_get_clean();
	}
}
