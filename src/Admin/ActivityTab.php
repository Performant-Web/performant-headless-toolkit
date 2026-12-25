<?php
/**
 * The Activity tab: the list, the refresh buttons and Retry (SPEC F3, F6).
 *
 * @package Performant\HeadlessToolkit
 */

namespace Performant\HeadlessToolkit\Admin;

use Performant\HeadlessToolkit\Changes\Dispatcher;
use Performant\HeadlessToolkit\Changes\Outbox;
use Performant\HeadlessToolkit\Connection;
use Performant\HeadlessToolkit\Core\Settings;
use Performant\HeadlessToolkit\Jobs\SendJob;
use Performant\HeadlessToolkit\Lifecycle;
use Performant\HeadlessToolkit\Secret;
use Performant\HeadlessToolkit\SwitchConstants;

defined( 'ABSPATH' ) || exit;

/**
 * Handles the four form posts with the code the REST routes call, and prints the tab. The screen has already checked the capability and the nonce.
 */
final class ActivityTab {

	public const ACTIONS = array( 'perfheadless_refresh_all', 'perfheadless_refresh_path', 'perfheadless_retry_all', 'perfheadless_retry' );

	/**
	 * Build with what the screen has.
	 *
	 * @param Connection           $connection The connection.
	 * @param Secret               $secret     The secret store.
	 * @param array<string, mixed> $result     The last action's result.
	 */
	public function __construct( private Connection $connection, private Secret $secret, private array $result = array() ) {}

	/**
	 * Run a posted action and return its result: a notice, or an error (and the typed path), and a sent row.
	 *
	 * @param string $action One of ACTIONS.
	 * @return array<string, mixed>
	 */
	public function handle( string $action ): array {
		$refused = Dispatcher::refusal( $this->connection );
		if ( $refused ) {
			return array( 'error' => $refused );
		}
		if ( 'perfheadless_retry_all' === $action || 'perfheadless_retry' === $action ) {
			return $this->retry( $action );
		}
		$typed = '';
		$paths = array();
		if ( 'perfheadless_refresh_path' === $action ) {
			$typed = isset( $_POST['path'] ) && is_string( $_POST['path'] ) ? trim( wp_unslash( $_POST['path'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Missing, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- verified by the screen; Resolver validates it.
			$paths = array( $typed );
		}
		$row = Dispatcher::send_manual( $paths, array(), 'perfheadless_refresh_all' === $action, $this->connection, $this->secret );
		if ( is_wp_error( $row ) ) {
			return array(
				'error' => $row,
				'typed' => $typed,
			);
		}
		return array( 'row' => $row );
	}

	/**
	 * Retry one failed change, or all of them.
	 *
	 * @param string $action perfheadless_retry or perfheadless_retry_all.
	 * @return array<string, mixed>
	 */
	private function retry( string $action ): array {
		$outbox = new Outbox();
		if ( 'perfheadless_retry_all' === $action ) {
			$count = $outbox->retry_failed();
		} else {
			$count = $outbox->retry( array( isset( $_POST['id'] ) ? absint( $_POST['id'] ) : 0 ) ); // phpcs:ignore WordPress.Security.NonceVerification.Missing -- verified by the screen.
		}
		if ( $count > 0 ) {
			SendJob::for_site()->ensure();
		}

		return array(
			'notice' => $count > 0
				/* translators: %d: the number of changes. */
				? sprintf( _n( '%d change will be sent again.', '%d changes will be sent again.', $count, 'performant-headless-toolkit' ), $count )
				: __( 'No failed changes to retry.', 'performant-headless-toolkit' ),
		);
	}

	/**
	 * The result of the last action, above the table.
	 */
	private function render_result(): void {
		if ( isset( $this->result['notice'] ) ) {
			echo '<div class="notice notice-success inline"><p>' . esc_html( (string) $this->result['notice'] ) . '</p></div>';
		}
		if ( isset( $this->result['error'] ) ) {
			echo '<div class="notice notice-error inline"><p>' . esc_html( $this->result['error']->get_error_message() ) . '</p></div>';
		}
		if ( isset( $this->result['row'] ) ) {
			$row  = $this->result['row'];
			$sent = 'sent' === $row['state'];
			$text = $sent ? __( 'Refresh sent.', 'performant-headless-toolkit' ) : __( 'Refresh not sent.', 'performant-headless-toolkit' );
			echo '<div class="notice notice-' . ( $sent ? 'success' : 'warning' ) . ' inline"><p>' . esc_html( $text . ' ' . $this->state_text( $row ) . ( '' !== $this->answer( $row ) ? ' ' . $this->answer( $row ) : '' ) ) . '</p></div>';
		}
	}

	/**
	 * The three buttons, shown while refresh is active.
	 */
	private function render_buttons(): void {
		$screen = new Screen( $this->connection, $this->secret );
		$typed  = isset( $this->result['typed'] ) ? (string) $this->result['typed'] : '';
		echo '<div class="perfheadless-actions">';
		$screen->render_button( 'perfheadless_refresh_all', __( 'Refresh everything', 'performant-headless-toolkit' ), 'secondary' );
		$screen->render_button( 'perfheadless_retry_all', __( 'Retry all', 'performant-headless-toolkit' ), 'secondary' );
		echo '<form method="post" action="' . esc_url( Screen::activity_url( '' ) ) . '" style="display:inline-block;max-inline-size:100%">';
		wp_nonce_field( 'perfheadless_refresh_path' );
		echo '<input type="hidden" name="perfheadless_action" value="perfheadless_refresh_path" />';
		echo '<label for="perfheadless-path" class="screen-reader-text">' . esc_html__( 'Path', 'performant-headless-toolkit' ) . '</label>';
		echo '<input type="text" id="perfheadless-path" name="path" class="regular-text" style="max-inline-size:100%" placeholder="/hello/" value="' . esc_attr( $typed ) . '" /> ';
		submit_button( __( 'Refresh a path', 'performant-headless-toolkit' ), 'secondary', 'submit', false );
		echo '</form></div>';
	}

	/**
	 * The Retry form for a failed row, else nothing.
	 *
	 * @param array<string, mixed> $row The row.
	 */
	private function retry_form( array $row ): string {
		if ( 'failed' !== $row['state'] ) {
			return '';
		}
		$html  = '<form method="post" action="' . esc_url( Screen::activity_url( '' ) ) . '">' . wp_nonce_field( 'perfheadless_retry', '_wpnonce', true, false );
		$html .= '<input type="hidden" name="perfheadless_action" value="perfheadless_retry" /><input type="hidden" name="id" value="' . (int) $row['id'] . '" />';

		return $html . '<button type="submit" class="button-link">' . esc_html__( 'Retry', 'performant-headless-toolkit' ) . '</button></form>';
	}

	/**
	 * The Activity tab: the filter, the page of changes, the page links (SPEC F6).
	 */
	public function render(): void {
		if ( ! Lifecycle::ensure() ) {
			return; // The status header's red line says why.
		}
		$state  = isset( $_GET['state'] ) ? sanitize_key( wp_unslash( $_GET['state'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$paged  = isset( $_GET['paged'] ) ? absint( $_GET['paged'] ) : 1; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$outbox = new Outbox();
		$counts = $outbox->counts();
		$state  = isset( $counts[ $state ] ) ? $state : '';
		$data   = $outbox->page( '' === $state ? null : $state, $paged );

		$active = $this->connection->is_active( 'refresh' );
		$this->render_result();
		if ( $active ) {
			$this->render_buttons();
		} elseif ( ! SwitchConstants::effective_setting( 'refresh_on' ) ) {
			echo '<div class="notice notice-info inline"><p>' . esc_html__( "Refresh is off. Switch on 'Tell the frontend when content changes' on the Connection tab.", 'performant-headless-toolkit' ) . '</p></div>';
		}
		$this->render_filter( $counts, $state );
		if ( ! $data['rows'] ) {
			$none = '' === $state ? __( 'No changes sent yet. Publish or update a page and it appears here.', 'performant-headless-toolkit' ) : __( 'No changes in this state.', 'performant-headless-toolkit' );
			echo '<p>' . esc_html( $none ) . '</p>';
			return;
		}
		$this->render_rows( $data['rows'], $active );
		$links = paginate_links(
			array(
				'base'      => add_query_arg( 'paged', '%#%', Screen::activity_url( $state ) ),
				'format'    => '',
				'current'   => $data['page'],
				'total'     => (int) ceil( $data['total'] / Outbox::PAGE_SIZE ),
				'prev_text' => '&lsaquo;',
				'next_text' => '&rsaquo;',
			)
		);
		if ( $links ) {
			echo '<div class="tablenav"><div class="tablenav-pages">' . $links . '</div></div>'; // phpcs:ignore WordPress.Security.EscapeOutput -- built and escaped by paginate_links().
		}
	}

	/**
	 * The "All (n) | Queued (n) | …" links.
	 *
	 * @param array<string, int> $counts Rows per state.
	 * @param string             $state  The open filter.
	 */
	private function render_filter( array $counts, string $state ): void {
		$links = array();
		$items = array( '' => array( __( 'All', 'performant-headless-toolkit' ), array_sum( $counts ) ) );
		$names = array(
			'queued'    => __( 'Queued', 'performant-headless-toolkit' ),
			'sending'   => __( 'Sending', 'performant-headless-toolkit' ),
			'waiting'   => __( 'Waiting', 'performant-headless-toolkit' ),
			'sent'      => __( 'Sent', 'performant-headless-toolkit' ),
			'failed'    => __( 'Failed', 'performant-headless-toolkit' ),
			'cancelled' => __( 'Cancelled', 'performant-headless-toolkit' ),
		);
		foreach ( $names as $key => $label ) {
			$items[ $key ] = array( $label, $counts[ $key ] ?? 0 );
		}
		foreach ( $items as $key => $item ) {
			$current = (string) $key === $state ? ' class="current" aria-current="page"' : '';
			$links[] = '<a href="' . esc_url( Screen::activity_url( (string) $key ) ) . '"' . $current . '>' . esc_html( $item[0] ) . ' <span class="count">(' . (int) $item[1] . ')</span></a>';
		}
		echo '<ul class="subsubsub"><li>' . implode( ' | </li><li>', $links ) . '</li></ul><br class="clear" />'; // phpcs:ignore WordPress.Security.EscapeOutput -- every part is escaped above.
	}

	/**
	 * The table of changes.
	 *
	 * @param array<int, array<string, mixed>> $rows   The page's rows.
	 * @param bool                             $active Whether refresh is active, so Retry shows.
	 */
	private function render_rows( array $rows, bool $active ): void {
		$titles = $this->titles( $rows );
		$heads  = array(
			'when'   => __( 'When', 'performant-headless-toolkit' ),
			'what'   => __( 'What', 'performant-headless-toolkit' ),
			'paths'  => __( 'Paths', 'performant-headless-toolkit' ),
			'tags'   => __( 'Tags', 'performant-headless-toolkit' ),
			'state'  => __( 'State', 'performant-headless-toolkit' ),
			'answer' => __( 'Answer', 'performant-headless-toolkit' ),
		);
		if ( $active ) {
			$heads['actions'] = __( 'Actions', 'performant-headless-toolkit' );
		}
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
			$cells = array(
				'when'    => esc_html( $this->time( (string) $row['created'] ) ),
				'what'    => $this->what( $row, $titles ),
				'paths'   => $this->list_cell( (array) $row['paths'] ),
				'tags'    => $this->list_cell( (array) $row['tags'] ),
				'state'   => esc_html( $this->state_text( $row ) ),
				'answer'  => esc_html( $this->answer( $row ) ),
				'actions' => $active ? $this->retry_form( $row ) : '',
			);
			echo '<tr>' . $this->cells( $heads, $cells ) . '</tr>'; // phpcs:ignore WordPress.Security.EscapeOutput -- the cells are escaped where they are built.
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
	 * A UTC datetime in the site's time zone and formats.
	 *
	 * @param string $utc Y-m-d H:i:s, UTC.
	 */
	private function time( string $utc ): string {
		return (string) wp_date( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), (int) strtotime( $utc . ' UTC' ) );
	}

	/**
	 * The titles of the page's posts and terms, keyed by id: one query each. An id missing here no longer exists.
	 *
	 * @param array<int, array<string, mixed>> $rows The page's rows.
	 * @return array{post: array<int, string>, term: array<int, string>}
	 */
	private function titles( array $rows ): array {
		$ids    = array(
			'post' => array(),
			'term' => array(),
		);
		$titles = array(
			'post' => array(),
			'term' => array(),
		);
		foreach ( $rows as $row ) {
			if ( isset( $ids[ $row['object_type'] ] ) ) {
				$ids[ $row['object_type'] ][] = (int) $row['object_id'];
			}
		}
		if ( $ids['post'] ) {
			// One read by id, with every type and status named: 'any' leaves out trash and types excluded from search. get_post() per id would query once for each deleted id, since WordPress does not cache misses.
			$posts = get_posts(
				array(
					'post__in'               => $ids['post'],
					'post_type'              => get_post_types(),
					'post_status'            => get_post_stati(),
					'posts_per_page'         => count( $ids['post'] ),
					'no_found_rows'          => true,
					'update_post_meta_cache' => false,
					'update_post_term_cache' => false,
				)
			);
			foreach ( $posts as $post ) {
				$titles['post'][ $post->ID ] = get_the_title( $post );
			}
		}
		if ( $ids['term'] ) {
			$terms = get_terms(
				array(
					'include'    => $ids['term'],
					'taxonomy'   => array_keys( get_taxonomies() ),
					'hide_empty' => false,
				)
			);
			foreach ( is_array( $terms ) ? $terms : array() as $term ) {
				$titles['term'][ $term->term_id ] = (string) $term->name;
			}
		}

		return $titles;
	}

	/**
	 * The What cell, escaped: the reason and what it was about.
	 *
	 * @param array<string, mixed>                                      $row    The row.
	 * @param array{post: array<int, string>, term: array<int, string>} $titles The page's titles, from titles().
	 */
	private function what( array $row, array $titles ): string {
		$labels = array(
			'publish'   => __( 'Published', 'performant-headless-toolkit' ),
			'update'    => __( 'Updated', 'performant-headless-toolkit' ),
			'unpublish' => __( 'Unpublished', 'performant-headless-toolkit' ),
			'delete'    => __( 'Deleted', 'performant-headless-toolkit' ),
			'term'      => __( 'Term changed', 'performant-headless-toolkit' ),
			'redirects' => __( 'Redirect list changed', 'performant-headless-toolkit' ),
			'manual'    => __( 'Refreshed by hand', 'performant-headless-toolkit' ),
			'all'       => __( 'Refresh everything', 'performant-headless-toolkit' ),
		);
		$reason = (string) $row['reason'];
		$out    = esc_html( $labels[ $reason ] ?? $reason );
		$id     = (int) $row['object_id'];

		if ( 'post' === $row['object_type'] || 'term' === $row['object_type'] ) {
			$kind  = 'post' === $row['object_type'] ? 'post' : 'term';
			$found = isset( $titles[ $kind ][ $id ] );
			/* translators: %d: the id of a post or term that no longer exists. */
			$out .= ': ' . esc_html( $found ? $titles[ $kind ][ $id ] : sprintf( __( '(deleted) #%d', 'performant-headless-toolkit' ), $id ) );
		} elseif ( 'all' === $reason ) {
			$out = esc_html__( 'Everything', 'performant-headless-toolkit' ) . ( ! empty( $row['detail'] ) ? ': ' . esc_html( (string) $row['detail'] ) : '' );
		} else {
			$out .= ': ' . esc_html( implode( ' ', array_map( 'strval', (array) $row['paths'] ) ) );
		}

		return $out;
	}

	/**
	 * A count with the list in a native details element, escaped.
	 *
	 * @param array<int, mixed> $items The list.
	 */
	private function list_cell( array $items ): string {
		if ( ! $items ) {
			return '0';
		}
		$list = '<ul>' . implode( '', array_map( static fn( $item ) => '<li>' . esc_html( (string) $item ) . '</li>', $items ) ) . '</ul>';

		return '<details><summary>' . (int) count( $items ) . '</summary>' . $list . '</details>';
	}

	/**
	 * The State cell, as SPEC F3's table shows it.
	 *
	 * @param array<string, mixed> $row The row.
	 */
	private function state_text( array $row ): string {
		$state = (string) $row['state'];
		if ( 'sent' === $state ) {
			/* translators: 1: time, 2: milliseconds. */
			return sprintf( __( 'Sent %1$s (%2$d ms)', 'performant-headless-toolkit' ), $this->time( (string) $row['sent'] ), (int) $row['ms'] );
		}
		if ( 'waiting' === $state ) {
			/* translators: %s: time. */
			return sprintf( __( 'Will retry at %s', 'performant-headless-toolkit' ), $this->time( (string) $row['next_try'] ) );
		}
		$labels = array(
			'queued'    => __( 'Waiting to send', 'performant-headless-toolkit' ),
			'sending'   => __( 'Sending', 'performant-headless-toolkit' ),
			'failed'    => __( 'Not sent', 'performant-headless-toolkit' ),
			'cancelled' => __( 'Cancelled', 'performant-headless-toolkit' ),
		);

		return $labels[ $state ] ?? $state;
	}

	/**
	 * The Answer cell: the code and milliseconds, or the error.
	 *
	 * @param array<string, mixed> $row The row.
	 */
	private function answer( array $row ): string {
		$parts = array();
		if ( ! empty( $row['code'] ) ) {
			$parts[] = (string) (int) $row['code'];
		}
		if ( null !== $row['ms'] && '' !== (string) $row['ms'] ) {
			$parts[] = (int) $row['ms'] . ' ms';
		}
		if ( ! empty( $row['detail'] ) && 'all' !== $row['reason'] ) {
			$parts[] = (string) $row['detail'];
		}

		return implode( ', ', $parts );
	}
}
