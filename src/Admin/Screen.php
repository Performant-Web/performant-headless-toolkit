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
use Performant\HeadlessToolkit\Lifecycle;
use Performant\HeadlessToolkit\Secret;
use Performant\HeadlessToolkit\Status;
use Performant\HeadlessToolkit\SwitchConstants;

/**
 * One server-rendered screen. Every action is a form post with a nonce, handled on load of the screen and
 * rendered in the same request; it calls the code the matching REST route calls. Works without JavaScript.
 */
final class Screen {

	public const SLUG = 'performant-headless-toolkit';

	private const ACTIONS = array( 'perfheadless_save', 'perfheadless_test', 'perfheadless_disconnect', Foot::ACTION, ...RedirectsTab::ACTIONS, ...ActivityTab::ACTIONS, ...RulesTab::ACTIONS );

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
		wp_localize_script(
			'perfheadless-connection',
			'perfheadlessConnection',
			array(
				'generate' => __( 'Generate', 'performant-headless-toolkit' ),
				'copy'     => __( 'Copy', 'performant-headless-toolkit' ),
				'copied'   => __( 'Copied', 'performant-headless-toolkit' ),
			)
		);
	}

	/**
	 * On load of the screen: make sure the tables exist, then handle a posted action.
	 */
	public function load(): void {
		if ( Lifecycle::is_cleaned() ) {
			return;
		}
		Lifecycle::ensure();
		if ( false === SwitchConstants::owner( 'refresh_on' ) ) {
			( new Outbox() )->cancel_unsent(); // A constant turned refresh off: what waits is cancelled (F11).
		}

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
		} elseif ( Foot::ACTION === $action ) {
			$this->result = Foot::handle();
		} elseif ( in_array( $action, RedirectsTab::ACTIONS, true ) ) {
			$this->result = RedirectsTab::handle( $action ) + array( 'tab' => 'redirects' );
		} elseif ( in_array( $action, RulesTab::ACTIONS, true ) ) {
			$this->result = RulesTab::handle() + array( 'tab' => 'rules' );
		} elseif ( in_array( $action, ActivityTab::ACTIONS, true ) ) {
			$this->result = ( new ActivityTab( $this->connection, $this->secret ) )->handle( $action ) + array( 'tab' => 'activity' );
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
		foreach ( array_diff( self::SWITCHES, array_keys( SwitchConstants::owned() ) ) as $key ) {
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
		$status = new Status( $this->connection );
		$header = $status->header();

		echo '<div class="wrap"><h1>' . esc_html__( 'Headless Toolkit', 'performant-headless-toolkit' ) . '</h1>';
		$this->render_header( $header );
		$tab = $this->tab();
		echo '<nav class="nav-tab-wrapper">';
		foreach ( array(
			'connection' => __( 'Connection', 'performant-headless-toolkit' ),
			'activity'   => __( 'Activity', 'performant-headless-toolkit' ),
			'redirects'  => __( 'Redirects', 'performant-headless-toolkit' ),
			'rules'      => __( 'Paths and tags', 'performant-headless-toolkit' ),
		) as $slug => $label ) {
			echo '<a href="' . esc_url( admin_url( 'tools.php?page=' . self::SLUG . '&tab=' . $slug ) ) . '" class="nav-tab' . ( $slug === $tab ? ' nav-tab-active" aria-current="page' : '' ) . '">' . esc_html( $label ) . '</a>';
		}
		echo '</nav>';
		if ( 'activity' === $tab ) {
			( new ActivityTab( $this->connection, $this->secret, $this->result ) )->render();
		} elseif ( 'redirects' === $tab ) {
			( new RedirectsTab( $this->connection, $this->result ) )->render();
		} elseif ( 'rules' === $tab ) {
			( new RulesTab( $this->connection, $this->result ) )->render();
		} else {
			$this->render_connection();
		}
		( new Foot( $this->connection ) )->render( $tab, $header, $status->known_counts() );
		echo '</div>';
	}

	/**
	 * The open tab: the one asked for, else Activity once connected (SPEC F6).
	 */
	private function tab(): string {
		$tab = $this->result['tab'] ?? ( isset( $_GET['tab'] ) ? sanitize_key( wp_unslash( $_GET['tab'] ) ) : '' ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- a read-only choice of tab.
		if ( ! in_array( $tab, array( 'connection', 'activity', 'redirects', 'rules' ), true ) ) {
			$tab = $this->connection->is_connected() && array() === $this->result ? 'activity' : 'connection';
		}

		return $tab;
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
	 * The status header: a coloured inline notice with the text, the fix and a guide link when there is one.
	 *
	 * @param array{colour: string, text: string, fix: string, guide: string, link?: string, retry_all?: bool} $header The header line.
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
		if ( ! empty( $header['link'] ) ) {
			echo ' <a href="' . esc_url( $header['link'] ) . '">' . esc_html__( 'Show failed changes', 'performant-headless-toolkit' ) . '</a>';
		}
		echo '</p>';
		if ( ! empty( $header['retry_all'] ) ) {
			$this->render_button( 'perfheadless_retry_all', __( 'Retry all', 'performant-headless-toolkit' ), 'secondary' );
		}
		echo '</div>';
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
		$tab    = new ConnectionTab( $this->connection, $this->secret, $this->result );
		$tab->render_form( $values );

		if ( $this->connection->is_connected() ) {
			echo '<div class="perfheadless-actions">';
			$this->render_button( 'perfheadless_test', __( 'Test connection', 'performant-headless-toolkit' ), 'secondary' );
			$this->render_button( 'perfheadless_disconnect', __( 'Disconnect', 'performant-headless-toolkit' ), 'secondary delete' );
			echo '</div>';
		}
		foreach ( (array) ( $this->result['lines'] ?? array() ) as $line ) {
			echo '<p class="perfheadless-test-line">' . esc_html( (string) $line['line'] ) . '</p>';
		}
		$tab->render_examples();
	}

	/**
	 * A one-button form.
	 *
	 * @param string $action The action and nonce action.
	 * @param string $label  The button.
	 * @param string $type   The button's classes.
	 */
	public function render_button( string $action, string $label, string $type ): void {
		echo '<form method="post" action="' . esc_url( admin_url( 'tools.php?page=' . self::SLUG ) ) . '" style="display:inline-block;margin-right:8px">';
		wp_nonce_field( $action );
		echo '<input type="hidden" name="perfheadless_action" value="' . esc_attr( $action ) . '" />';
		submit_button( $label, $type, 'submit', false );
		echo '</form>';
	}
}
