<?php
/**
 * One signed batch to the frontend, and what its answer means (SPEC F3 "A batch", §9).
 *
 * @package Performant\HeadlessToolkit
 */

namespace Performant\HeadlessToolkit\Changes;

use Performant\HeadlessToolkit\Connection;
use Performant\HeadlessToolkit\Core\Http;
use Performant\HeadlessToolkit\Core\Settings;
use Performant\HeadlessToolkit\Secret;

defined( 'ABSPATH' ) || exit;

/**
 * Claims changes, posts them signed, and records the answer on the rows and in the run state. When it runs is the
 * dispatcher's job. The secret is only ever read inside Secret::sign(); nothing here holds it or the signature.
 */
class Sender {

	public const FIX_REFUSED    = "The frontend refused the signature. Check that PERFORMANT_HEADLESS_SECRET on the frontend matches the secret saved here, and that both servers' clocks are right.";
	public const FIX_NO_ROUTE   = 'Add the route handler from the Connection tab, or correct the route.';
	public const FIX_REDIRECTED = 'Save that address on the Connection tab.';

	private const MAX_PATHS = 100;
	private const MAX_TAGS  = 100;

	/**
	 * The saved connection.
	 *
	 * @var Connection
	 */
	private $connection;

	/**
	 * The secret store, used to sign.
	 *
	 * @var Secret
	 */
	private $secret;

	/**
	 * The changes table.
	 *
	 * @var Outbox
	 */
	private $outbox;

	/**
	 * The clock.
	 *
	 * @var callable
	 */
	private $clock;

	/**
	 * Constructor.
	 *
	 * @param Connection    $connection The saved connection.
	 * @param Secret        $secret     The secret store.
	 * @param Outbox        $outbox     The outbox.
	 * @param callable|null $clock      Returns a Unix time; tests pass the lab's.
	 */
	public function __construct( Connection $connection, Secret $secret, Outbox $outbox, ?callable $clock = null ) {
		$this->connection = $connection;
		$this->secret     = $secret;
		$this->outbox     = $outbox;
		$this->clock      = $clock ?? 'time';
	}

	/**
	 * Send the next batch.
	 *
	 * @param int $timeout Seconds the call may take.
	 * @return array{ids: int[], kind: ?string, code: int}
	 */
	public function send_batch( int $timeout ): array {
		return $this->send( $timeout, null );
	}

	/**
	 * Send one change alone (a hand-made refresh).
	 *
	 * @param int $id      Change id.
	 * @param int $timeout Seconds the call may take.
	 * @return array{ids: int[], kind: ?string, code: int, row: ?array<string, mixed>}
	 */
	public function send_change( int $id, int $timeout ): array {
		$result        = $this->send( $timeout, $id );
		$result['row'] = $this->outbox->find( $id );

		return $result;
	}

	/**
	 * What an answer means (SPEC F3 table, first match).
	 *
	 * @param int    $code  HTTP status, 0 when there was no answer.
	 * @param string $error Connection error text, if any.
	 */
	public static function kind_of( int $code, string $error ): string {
		if ( 0 === $code && '' !== $error ) {
			return 'retryable';
		}
		if ( $code >= 200 && $code < 300 ) {
			return 'ok';
		}
		if ( in_array( $code, array( 401, 403 ), true ) ) {
			return 'refused';
		}
		if ( in_array( $code, array( 404, 405 ), true ) ) {
			return 'no_route';
		}
		if ( in_array( $code, array( 301, 302, 303, 307, 308 ), true ) ) {
			return 'redirected';
		}
		if ( 0 === $code || in_array( $code, array( 408, 425, 429 ), true ) || $code >= 500 ) {
			return 'retryable';
		}

		return 'other';
	}

	/**
	 * Claim, check, call, record.
	 *
	 * @param int      $timeout Seconds.
	 * @param int|null $only_id Claim only this change.
	 * @return array{ids: int[], kind: ?string, code: int}
	 */
	private function send( int $timeout, ?int $only_id ): array {
		$none = array(
			'ids'  => array(),
			'kind' => null,
			'code' => 0,
		);
		if ( ! $this->connection->is_active( 'refresh' ) ) {
			return $none;
		}
		$changes = $this->outbox->claim( self::MAX_PATHS, self::MAX_TAGS, $only_id );
		if ( ! $changes ) {
			return $none;
		}
		$ids = array_map( 'intval', array_column( $changes, 'id' ) );

		$safe = $this->connection->check_before_call();
		if ( is_wp_error( $safe ) ) {
			$not_found = 'perfheadless_host_not_found' === $safe->get_error_code();
			$detail    = $safe->get_error_message();
			$answer    = array(
				'code'     => 0,
				'ms'       => 0,
				'detail'   => $detail,
				'location' => '',
			);

			return $this->finish( $ids, $not_found ? 'retryable' : 'unsafe', $answer );
		}

		$time = (int) call_user_func( $this->clock );
		$body = $this->body( $changes, $time );
		$url  = $this->connection->url_for( 'revalidate' );

		$answer = Http::request(
			'POST',
			$url,
			array(
				'timeout' => $timeout,
				'purpose' => 'change',
				'headers' => array(
					'Content-Type'           => 'application/json',
					'X-Performant-Signature' => $this->secret->sign( $body, $time ),
				),
				'body'    => $body,
			)
		);

		$kind             = self::kind_of( $answer['code'], $answer['error'] );
		$answer['detail'] = $this->detail( $kind, $answer, $url );

		return $this->finish( $ids, $kind, $answer );
	}

	/**
	 * Record the answer on the rows and in the run state, then tell listeners.
	 *
	 * @param int[]                $ids    Claimed ids.
	 * @param string               $kind   The answer's kind.
	 * @param array<string, mixed> $answer code, ms, detail.
	 * @return array{ids: int[], kind: string, code: int}
	 */
	private function finish( array $ids, string $kind, array $answer ): array {
		$code   = (int) $answer['code'];
		$detail = mb_substr( (string) $answer['detail'], 0, 255 );
		$now    = (int) call_user_func( $this->clock );

		$this->outbox->record( $ids, $kind, $code, $detail, (int) $answer['ms'] );
		$state = array(
			'last_call' => array(
				'kind'  => $kind,
				'code'  => $code,
				'error' => $detail,
				'time'  => $now,
			),
		);
		if ( 'ok' === $kind ) {
			$this->outbox->waiting_now();
			$state['last_sent'] = $now;
		}
		Settings::update_state( $state );

		do_action( 'perfheadless_change_sent', $ids, $code, $kind );

		return array(
			'ids'  => $ids,
			'kind' => $kind,
			'code' => $code,
		);
	}

	/**
	 * The request body: every claimed change merged, de-duplicated, in claim order.
	 *
	 * @param array<int, array<string, mixed>> $changes Claimed rows.
	 * @param int                              $time    Signing time.
	 */
	private function body( array $changes, int $time ): string {
		$paths = array();
		$tags  = array();
		$all   = false;
		foreach ( $changes as $change ) {
			$all   = $all || 'all' === $change['reason'];
			$paths = array_merge( $paths, (array) $change['paths'] );
			$tags  = array_merge( $tags, (array) $change['tags'] );
		}

		return (string) wp_json_encode(
			array(
				'event' => $all ? 'all' : 'change',
				'paths' => $all ? array( '/' ) : array_values( array_unique( $paths ) ),
				'tags'  => $all ? array() : array_values( array_unique( $tags ) ),
				'sent'  => $time,
			)
		);
	}

	/**
	 * The text stored with a row (the screen shows the fix beside it).
	 *
	 * @param string               $kind   The answer's kind.
	 * @param array<string, mixed> $answer Result of Http::request().
	 * @param string               $url    Address and route.
	 */
	private function detail( string $kind, array $answer, string $url ): string {
		switch ( $kind ) {
			case 'refused':
				return 'The frontend refused the signature.';
			case 'no_route':
				return 'No revalidate route at ' . $url . '.';
			case 'redirected':
				return 'The frontend answered with a redirect to ' . $this->redirect_target( (string) $answer['location'] ) . '.';
			case 'retryable':
				return '' !== $answer['error'] ? (string) $answer['error'] : 'HTTP ' . $answer['code'];
			case 'other':
				return 'HTTP ' . $answer['code'] . ': ' . mb_substr( (string) $answer['body'], 0, 200 );
		}

		return '';
	}

	/**
	 * Scheme and host of a Location header; a relative or unparsable one stays on the frontend's own host.
	 *
	 * @param string $location The Location header.
	 */
	private function redirect_target( string $location ): string {
		$parts = wp_parse_url( $location );
		if ( ! is_array( $parts ) || empty( $parts['host'] ) ) {
			$parts = wp_parse_url( (string) Settings::get()['frontend_url'] );
			$parts = is_array( $parts ) ? $parts : array();
		}

		return ( $parts['scheme'] ?? 'https' ) . '://' . ( $parts['host'] ?? '' );
	}
}
