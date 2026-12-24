<?php
/**
 * Tools → Headless Toolkit: the status header and the Connection tab (SPEC F1, F6; CORE C3).
 *
 * @package Performant\HeadlessToolkit
 */

namespace Performant\HeadlessToolkit\Admin;

use Performant\HeadlessToolkit\Changes\Outbox;
use Performant\HeadlessToolkit\Connection;
use Performant\HeadlessToolkit\ConnectionCheck;
use Performant\HeadlessToolkit\Core\Settings;
use Performant\HeadlessToolkit\Lifecycle;
use Performant\HeadlessToolkit\Secret;
use Performant\HeadlessToolkit\Status;

/**
 * One server-rendered screen. Every action is a form post with a nonce, handled on load of the screen and
 * rendered in the same request; it calls the code the matching REST route calls. Works without JavaScript.
 */
final class Screen {

	public const SLUG = 'performant-headless-toolkit';

	private const ACTIONS = array( 'perfheadless_save', 'perfheadless_test', 'perfheadless_disconnect', ...RedirectsTab::ACTIONS );

	private const SWITCHES = array( 'preview_on', 'refresh_on', 'redirects_on', 'public_redirect_on' );

	private const COLOURS = array(
		'red'   => 'error',
		'amber' => 'warning',
		'green' => 'success',
		'grey'  => 'info',
	);

	/**
	 * The screen's hook suffix, once the menu is added.
	 *
	 * @var string
	 */
	private string $hook = '';

	/**
	 * The secret store.
	 *
	 * @var Secret
	 */
	private Secret $secret;

	/**
	 * The connection.
	 *
	 * @var Connection
	 */
	private Connection $connection;

	/**
	 * What the last action produced: a notice, a field error, the test's lines, the typed values.
	 *
	 * @var array<string, mixed>
	 */
	private array $result = array();

	/**
	 * Build with the defaults; tests pass their own.
	 *
	 * @param Connection|null $connection The connection.
	 * @param Secret|null     $secret     The secret store.
	 */
	public function __construct( ?Connection $connection = null, ?Secret $secret = null ) {
		$this->secret     = $secret ?? new Secret();
		$this->connection = $connection ?? new Connection( $this->secret );
	}

	/**
	 * Hook the menu and the script.
	 */
	public function register(): void {
		add_action( 'admin_menu', array( $this, 'add_menu' ) );
		add_action( 'admin_enqueue_scripts', array( $this, 'enqueue' ) );
	}

	/**
	 * Add the one submenu under Tools.
	 */
	public function add_menu(): void {
		/**
		 * The capability needed to use the screen.
		 *
		 * @param string $capability Default manage_options.
		 */
		$capability = (string) apply_filters( 'perfheadless_capability', 'manage_options' );
		$hook       = add_management_page( 'Headless Toolkit', 'Headless Toolkit', $capability, self::SLUG, array( $this, 'render' ) );
		if ( is_string( $hook ) ) {
			$this->hook = $hook;
			add_action( 'load-' . $hook, array( $this, 'load' ) );
		}
	}

	/**
	 * Load the Generate script on our screen only.
	 *
	 * @param string $hook_suffix The admin page's hook suffix.
	 */
	public function enqueue( $hook_suffix ): void {
		if ( '' === $this->hook || $this->hook !== $hook_suffix ) {
			return;
		}
		wp_enqueue_script( 'perfheadless-connection', plugins_url( 'assets/js/connection.js', PERFHEADLESS_FILE ), array(), PERFHEADLESS_VERSION, true );
		wp_localize_script( 'perfheadless-connection', 'perfheadlessConnection', array( 'generate' => __( 'Generate', 'performant-headless-toolkit' ) ) );
	}

	/**
	 * On load of the screen: make sure the tables exist, then handle a posted action.
	 */
	public function load(): void {
		if ( Lifecycle::is_cleaned() ) {
			return;
		}
		Lifecycle::ensure();

		$action = isset( $_POST['perfheadless_action'] ) ? sanitize_key( wp_unslash( $_POST['perfheadless_action'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Missing -- verified just below.
		if ( ! in_array( $action, self::ACTIONS, true ) ) {
			return;
		}
		if ( ! current_user_can( (string) apply_filters( 'perfheadless_capability', 'manage_options' ) ) ) {
			wp_die( esc_html__( 'Sorry, you are not allowed to do that.', 'performant-headless-toolkit' ), '', array( 'response' => 403 ) );
		}
		check_admin_referer( $action );

		if ( 'perfheadless_save' === $action ) {
			$this->save();
		} elseif ( 'perfheadless_test' === $action ) {
			$this->test();
		} elseif ( in_array( $action, RedirectsTab::ACTIONS, true ) ) {
			$this->result = RedirectsTab::handle( $action ) + array( 'tab' => 'redirects' );
		} else {
			$this->connection->disconnect();
			$this->result = array( 'notice' => __( 'Disconnected. The secret and the address were deleted.', 'performant-headless-toolkit' ) );
		}
	}

	/**
	 * Save the form, or keep what was typed (never the secret) with the first error.
	 */
	private function save(): void {
		$input = array();
		foreach ( array( 'frontend_url', 'secret', 'revalidate_route', 'preview_route' ) as $key ) {
			$input[ $key ] = isset( $_POST[ $key ] ) && is_string( $_POST[ $key ] ) ? trim( wp_unslash( $_POST[ $key ] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Missing, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- verified in load(); the Connection validates every value.
		}
		foreach ( self::SWITCHES as $key ) {
			$input[ $key ] = isset( $_POST[ $key ] ); // phpcs:ignore WordPress.Security.NonceVerification.Missing
		}

		// Debug tools (Query Monitor) print the request's data at the foot of the page; the secret must not be in it.
		unset( $_POST['secret'], $_REQUEST['secret'] );

		$saved = $this->connection->save( $input );
		if ( is_wp_error( $saved ) ) {
			unset( $input['secret'] );
			$data         = $saved->get_error_data();
			$this->result = array(
				'error' => $saved,
				'field' => is_array( $data ) && isset( $data['field'] ) ? (string) $data['field'] : '',
				'typed' => $input,
			);
			return;
		}
		$this->result = array( 'notice' => __( 'Settings saved.', 'performant-headless-toolkit' ) );
	}

	/**
	 * Run the two test calls and keep their lines.
	 */
	private function test(): void {
		$lines = ( new ConnectionCheck( $this->connection, $this->secret ) )->run();
		if ( is_wp_error( $lines ) ) {
			$this->result = array( 'error' => $lines );
			return;
		}
		$this->result = array( 'lines' => $lines );
	}

	/**
	 * Print the screen.
	 */
	public function render(): void {
		if ( Lifecycle::is_cleaned() ) {
			echo '<div class="wrap"><h1>' . esc_html__( 'Headless Toolkit', 'performant-headless-toolkit' ) . '</h1>';
			echo '<div class="notice notice-info inline"><p>' . esc_html__( "The plugin's data was removed from this network. Delete the plugin, or activate it again to start over.", 'performant-headless-toolkit' ) . '</p></div></div>';
			return;
		}
		$header = ( new Status( $this->connection ) )->header();

		echo '<div class="wrap"><h1>' . esc_html__( 'Headless Toolkit', 'performant-headless-toolkit' ) . '</h1>';
		$this->render_header( $header );
		$tab = $this->tab();
		echo '<nav class="nav-tab-wrapper">';
		foreach ( array(
			'connection' => __( 'Connection', 'performant-headless-toolkit' ),
			'activity'   => __( 'Activity', 'performant-headless-toolkit' ),
			'redirects'  => __( 'Redirects', 'performant-headless-toolkit' ),
		) as $slug => $label ) {
			echo '<a href="' . esc_url( admin_url( 'tools.php?page=' . self::SLUG . '&tab=' . $slug ) ) . '" class="nav-tab' . ( $slug === $tab ? ' nav-tab-active" aria-current="page' : '' ) . '">' . esc_html( $label ) . '</a>';
		}
		echo '</nav>';
		if ( 'activity' === $tab ) {
			$this->render_activity();
		} elseif ( 'redirects' === $tab ) {
			( new RedirectsTab( $this->connection, $this->result ) )->render();
		} else {
			$this->render_connection();
		}
		echo '</div>';
	}

	/**
	 * The open tab: the one asked for, else Activity once connected (SPEC F6).
	 */
	private function tab(): string {
		$tab = $this->result['tab'] ?? ( isset( $_GET['tab'] ) ? sanitize_key( wp_unslash( $_GET['tab'] ) ) : '' ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- a read-only choice of tab.
		if ( ! in_array( $tab, array( 'connection', 'activity', 'redirects' ), true ) ) {
			$tab = $this->connection->is_connected() && array() === $this->result ? 'activity' : 'connection';
		}

		return $tab;
	}

	/**
	 * The Activity tab: the filter, the page of changes, the page links (SPEC F6).
	 */
	private function render_activity(): void {
		if ( ! Lifecycle::ensure() ) {
			return; // The status header's red line says why.
		}
		$state  = isset( $_GET['state'] ) ? sanitize_key( wp_unslash( $_GET['state'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$paged  = isset( $_GET['paged'] ) ? absint( $_GET['paged'] ) : 1; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$outbox = new Outbox();
		$counts = $outbox->counts();
		$state  = isset( $counts[ $state ] ) ? $state : '';
		$data   = $outbox->page( '' === $state ? null : $state, $paged );

		if ( ! Settings::get()['refresh_on'] ) {
			echo '<div class="notice notice-info inline"><p>' . esc_html__( "Refresh is off. Switch on 'Tell the frontend when content changes' on the Connection tab.", 'performant-headless-toolkit' ) . '</p></div>';
		}
		$this->render_filter( $counts, $state );
		if ( ! $data['rows'] ) {
			$none = '' === $state ? __( 'No changes sent yet. Publish or update a page and it appears here.', 'performant-headless-toolkit' ) : __( 'No changes in this state.', 'performant-headless-toolkit' );
			echo '<p>' . esc_html( $none ) . '</p>';
			return;
		}
		$this->render_rows( $data['rows'] );
		$links = paginate_links(
			array(
				'base'      => add_query_arg( 'paged', '%#%', self::activity_url( $state ) ),
				'format'    => '',
				'current'   => $data['page'],
				'total'     => (int) ceil( $data['total'] / 50 ),
				'prev_text' => '&lsaquo;',
				'next_text' => '&rsaquo;',
			)
		);
		if ( $links ) {
			echo '<div class="tablenav"><div class="tablenav-pages">' . $links . '</div></div>'; // phpcs:ignore WordPress.Security.EscapeOutput -- built and escaped by paginate_links().
		}
	}

	/**
	 * The Activity tab's address for a state filter.
	 *
	 * @param string $state A state, or '' for all.
	 */
	public static function activity_url( string $state ): string {
		$args = array(
			'page' => self::SLUG,
			'tab'  => 'activity',
		);
		if ( '' !== $state ) {
			$args['state'] = $state;
		}

		return add_query_arg( $args, admin_url( 'tools.php' ) );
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
			$links[] = '<a href="' . esc_url( self::activity_url( (string) $key ) ) . '"' . $current . '>' . esc_html( $item[0] ) . ' <span class="count">(' . (int) $item[1] . ')</span></a>';
		}
		echo '<ul class="subsubsub"><li>' . implode( ' | </li><li>', $links ) . '</li></ul><br class="clear" />'; // phpcs:ignore WordPress.Security.EscapeOutput -- every part is escaped above.
	}

	/**
	 * The table of changes. Titles are read after priming the page's posts and terms, one call each.
	 *
	 * @param array<int, array<string, mixed>> $rows The page's rows.
	 */
	private function render_rows( array $rows ): void {
		$ids = array_fill_keys( array( 'post', 'term' ), array() );
		foreach ( $rows as $row ) {
			$ids[ $row['object_type'] ][] = (int) $row['object_id'];
		}
		if ( $ids['post'] ) {
			_prime_post_caches( $ids['post'], false, false );
		}
		if ( $ids['term'] ) {
			_prime_term_caches( $ids['term'], false );
		}
		echo '<table class="wp-list-table widefat fixed striped"><thead><tr>';
		foreach ( array( __( 'When', 'performant-headless-toolkit' ), __( 'What', 'performant-headless-toolkit' ), __( 'Paths', 'performant-headless-toolkit' ), __( 'Tags', 'performant-headless-toolkit' ), __( 'State', 'performant-headless-toolkit' ), __( 'Answer', 'performant-headless-toolkit' ) ) as $head ) {
			echo '<th scope="col">' . esc_html( $head ) . '</th>';
		}
		echo '</tr></thead><tbody>';
		foreach ( $rows as $row ) {
			echo '<tr><td>' . esc_html( $this->time( (string) $row['created'] ) ) . '</td><td>' . $this->what( $row ) . '</td><td>' . $this->list_cell( (array) $row['paths'] ) . '</td><td>' . $this->list_cell( (array) $row['tags'] ) . '</td><td>' . esc_html( $this->state_text( $row ) ) . '</td><td>' . esc_html( $this->answer( $row ) ) . '</td></tr>'; // phpcs:ignore WordPress.Security.EscapeOutput -- the cells are escaped where they are built.
		}
		echo '</tbody></table>';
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
	 * The What cell, escaped: the reason and what it was about.
	 *
	 * @param array<string, mixed> $row The row.
	 */
	private function what( array $row ): string {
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
			// Read from the primed caches: get_post() would query once for every id that is gone.
			$object = wp_cache_get( $id, 'post' === $row['object_type'] ? 'posts' : 'terms' );
			$title  = 'post' === $row['object_type'] && is_object( $object ) ? get_the_title( $id ) : ( is_object( $object ) && isset( $object->name ) ? (string) $object->name : '' );
			$found  = is_object( $object );
			/* translators: %d: the id of a post or term that no longer exists. */
			$out .= ': ' . esc_html( $found ? $title : sprintf( __( '(deleted) #%d', 'performant-headless-toolkit' ), $id ) );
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

	/**
	 * The status header: a coloured inline notice with the text, the fix and a guide link when there is one.
	 *
	 * @param array{colour: string, text: string, fix: string, guide: string} $header The header line.
	 */
	private function render_header( array $header ): void {
		$class = self::COLOURS[ $header['colour'] ] ?? 'info';
		echo '<div class="notice notice-' . esc_attr( $class ) . ' inline" data-perfheadless-notice><p>' . esc_html( $header['text'] );
		if ( '' !== $header['fix'] ) {
			echo ' ' . esc_html( $header['fix'] );
		}
		if ( '' !== $header['guide'] ) {
			echo ' <a href="' . esc_url( $header['guide'] ) . '">' . esc_html__( 'Learn more', 'performant-headless-toolkit' ) . '</a>';
		}
		echo '</p></div>';
	}

	/**
	 * The Connection tab: the result of the last action, the form, and the Test and Disconnect forms.
	 */
	private function render_connection(): void {
		if ( isset( $this->result['notice'] ) ) {
			echo '<div class="notice notice-success inline"><p>' . esc_html( (string) $this->result['notice'] ) . '</p></div>';
		}
		if ( isset( $this->result['error'] ) && '' === ( $this->result['field'] ?? '' ) ) {
			echo '<div class="notice notice-error inline"><p>' . esc_html( $this->result['error']->get_error_message() ) . '</p></div>';
		}

		$values = $this->result['typed'] ?? $this->connection->settings();
		( new ConnectionTab( $this->connection, $this->secret, $this->result ) )->render_form( $values );

		if ( $this->connection->is_connected() ) {
			echo '<div class="perfheadless-actions">';
			$this->render_button( 'perfheadless_test', __( 'Test connection', 'performant-headless-toolkit' ), 'secondary' );
			$this->render_button( 'perfheadless_disconnect', __( 'Disconnect', 'performant-headless-toolkit' ), 'secondary delete' );
			echo '</div>';
		}
		foreach ( (array) ( $this->result['lines'] ?? array() ) as $line ) {
			echo '<p class="perfheadless-test-line">' . esc_html( (string) $line['line'] ) . '</p>';
		}
	}

	/**
	 * A one-button form.
	 *
	 * @param string $action The action and nonce action.
	 * @param string $label  The button.
	 * @param string $type   The button's classes.
	 */
	private function render_button( string $action, string $label, string $type ): void {
		echo '<form method="post" action="' . esc_url( admin_url( 'tools.php?page=' . self::SLUG ) ) . '" style="display:inline-block;margin-right:8px">';
		wp_nonce_field( $action );
		echo '<input type="hidden" name="perfheadless_action" value="' . esc_attr( $action ) . '" />';
		submit_button( $label, $type, 'submit', false );
		echo '</form>';
	}
}
