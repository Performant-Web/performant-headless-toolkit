<?php
/**
 * Watches what changes during a request and hands it to Outbox (SPEC §8 F3 "What is watched", "Storing").
 *
 * @package Performant\HeadlessToolkit
 */

namespace Performant\HeadlessToolkit\Changes;

use Performant\HeadlessToolkit\Connection;
use Performant\HeadlessToolkit\Redirects\Store;
use Performant\HeadlessToolkit\Secret;
use Performant\HeadlessToolkit\SwitchConstants;
use WP_Post;
use WP_Term;

/**
 * During the save it keeps things in memory only; on shutdown at priority 5 it resolves and writes.
 */
final class Watcher {

	/**
	 * The saved connection; built on first use.
	 *
	 * @var Connection|null
	 */
	private $connection;

	/**
	 * Newest event per object: key "post:<id>" or "term:<id>" => reason.
	 *
	 * @var array<string, string>
	 */
	private array $events = array();

	/**
	 * Path before, per post id (the first read wins).
	 *
	 * @var array<int, string>
	 */
	private array $before = array();

	/**
	 * Archive path before, per public term id (the first read wins).
	 *
	 * @var array<int, string>
	 */
	private array $term_before = array();

	/**
	 * Copy of a post about to be deleted, with its public term ids.
	 *
	 * @var array<int, array{post: WP_Post, terms: int[]}>
	 */
	private array $deleted_posts = array();

	/**
	 * Term ids a post lost in this request.
	 *
	 * @var array<int, int[]>
	 */
	private array $lost = array();

	/**
	 * Copy and archive path of a term about to be deleted.
	 *
	 * @var array<int, array{term: WP_Term, path: string}>
	 */
	private array $deleted_terms = array();

	/**
	 * Paths that changed on an update, for F4: [ post_id, before, after ].
	 *
	 * @var array<int, array{0: int, 1: string, 2: string}>
	 */
	private array $path_changes = array();

	/**
	 * Paths of the public descendants before a save that may move their page (F12), per post id.
	 *
	 * @var array<int, array{count: int, paths: array<int, string>}>
	 */
	private array $children_before = array();

	/**
	 * Descendants that moved, for F4 and F3: [ id, before, after ], parent first then by id.
	 *
	 * @var array<int, array{0: int, 1: string, 2: string}>
	 */
	private array $child_moves = array();

	/**
	 * How many descendants a moved page had, per parent id (for the "all" change).
	 *
	 * @var array<int, int>
	 */
	private array $child_counts = array();

	/**
	 * How many of path_changes Store has already been given (path_changes() stays readable after a flush).
	 *
	 * @var int
	 */
	private int $recorded = 0;

	/**
	 * How many changes Outbox wrote (inserted or merged) in this request.
	 *
	 * @var int
	 */
	private int $written = 0;

	/**
	 * Constructor.
	 *
	 * @param Connection|null $connection The connection; tests pass one.
	 */
	public function __construct( ?Connection $connection = null ) {
		$this->connection = $connection;
	}

	/**
	 * Add the hooks, unless permalinks are Plain (then no path can be known).
	 */
	public function register(): void {
		if ( '' === (string) get_option( 'permalink_structure' ) ) {
			return;
		}
		add_action( 'pre_post_update', array( $this, 'on_before_update' ), 10, 2 );
		add_action( 'wp_trash_post', array( $this, 'on_before_change' ) );
		add_action( 'before_delete_post', array( $this, 'on_before_delete' ), 10, 2 );
		add_action( 'transition_post_status', array( $this, 'on_transition' ), 10, 3 );
		add_action( 'post_updated', array( $this, 'on_updated' ), 10, 3 );
		add_action( 'set_object_terms', array( $this, 'on_object_terms' ), 10, 6 );
		add_action( 'edit_terms', array( $this, 'on_before_term_edit' ), 10, 2 );
		add_action( 'edited_term', array( $this, 'on_term_edited' ), 10, 3 );
		add_action( 'pre_delete_term', array( $this, 'on_before_term_delete' ), 10, 2 );
		add_action( 'delete_term', array( $this, 'on_term_deleted' ), 10, 3 );
		add_action( 'shutdown', array( $this, 'flush' ), 5 );
	}

	/**
	 * Keep the path a public post has now (pre_post_update, wp_trash_post).
	 *
	 * @param int $post_id Post id.
	 */
	public function on_before_change( $post_id ): void {
		$post = get_post( (int) $post_id );
		if ( $post instanceof WP_Post ) {
			$this->keep_before( $post );
		}
	}

	/**
	 * Keep the path a public post has now, and its descendants' when this save may move it (pre_post_update).
	 *
	 * @param int                 $post_id Post id.
	 * @param array<string,mixed> $data    The data about to be saved.
	 */
	public function on_before_update( $post_id, $data = array() ): void {
		$this->on_before_change( $post_id );
		$post = get_post( (int) $post_id );
		if ( $post instanceof WP_Post && ! isset( $this->children_before[ $post->ID ] ) && Children::may_move( $post, (array) $data ) ) {
			$this->children_before[ $post->ID ] = Children::before( $post );
		}
	}

	/**
	 * A public post is about to be deleted for good: keep what shutdown can no longer read.
	 *
	 * @param int          $post_id Post id.
	 * @param WP_Post|null $post    The post.
	 */
	public function on_before_delete( $post_id, $post = null ): void {
		$post = $post ?? get_post( (int) $post_id );
		if ( ! $post instanceof WP_Post || ! Resolver::is_public_post( $post ) ) {
			return;
		}
		$this->keep_before( $post );
		$taxonomies = Resolver::taxonomies();
		$terms      = $taxonomies ? wp_get_object_terms( $post->ID, $taxonomies, array( 'fields' => 'ids' ) ) : array();

		$this->events[ 'post:' . $post->ID ] = 'delete';
		$this->deleted_posts[ $post->ID ]    = array(
			'post'  => $post,
			'terms' => is_array( $terms ) ? array_map( 'intval', $terms ) : array(),
		);
	}

	/**
	 * Publishing or leaving the published state.
	 *
	 * @param string  $to   New status.
	 * @param string  $from Old status.
	 * @param WP_Post $post The post.
	 */
	public function on_transition( $to, $from, $post ): void {
		if ( $to === $from || ! in_array( $post->post_type, Resolver::post_types(), true ) ) {
			return;
		}
		if ( 'publish' === $to ) {
			$this->events[ 'post:' . $post->ID ] = 'publish';
		} elseif ( 'publish' === $from ) {
			$this->events[ 'post:' . $post->ID ] = 'unpublish';
		}
	}

	/**
	 * A post that was and is published.
	 *
	 * @param int     $post_id Post id.
	 * @param WP_Post $after   After.
	 * @param WP_Post $before  Before.
	 */
	public function on_updated( $post_id, $after, $before ): void {
		if ( Resolver::is_public_post( $after ) && Resolver::is_public_post( $before ) ) {
			$this->events[ 'post:' . (int) $post_id ] = 'update';
		}
	}

	/**
	 * Note the terms a post lost.
	 *
	 * @param int      $object_id  Object id.
	 * @param string[] $terms      Terms as given.
	 * @param int[]    $tt_ids     New term-taxonomy ids.
	 * @param string   $taxonomy   Taxonomy.
	 * @param bool     $append     Whether appended.
	 * @param int[]    $old_tt_ids Old term-taxonomy ids.
	 */
	public function on_object_terms( $object_id, $terms, $tt_ids, $taxonomy, $append, $old_tt_ids ): void {
		unset( $terms, $append );
		$gone = array_diff( array_map( 'intval', (array) $old_tt_ids ), array_map( 'intval', (array) $tt_ids ) );
		if ( ! $gone || ! in_array( $taxonomy, Resolver::taxonomies(), true ) || ! in_array( get_post_type( (int) $object_id ), Resolver::post_types(), true ) ) {
			return;
		}
		$found = get_terms(
			array(
				'taxonomy'         => $taxonomy,
				'term_taxonomy_id' => array_values( $gone ),
				'hide_empty'       => false,
				'fields'           => 'ids',
			)
		);
		foreach ( is_array( $found ) ? $found : array() as $id ) {
			$this->lost[ (int) $object_id ][] = (int) $id;
		}
	}

	/**
	 * Keep the archive path a public term has now (edit_terms, before its row is updated).
	 *
	 * @param int    $term_id  Term id.
	 * @param string $taxonomy Taxonomy.
	 */
	public function on_before_term_edit( $term_id, $taxonomy ): void {
		if ( isset( $this->term_before[ (int) $term_id ] ) || ! in_array( $taxonomy, Resolver::taxonomies(), true ) ) {
			return;
		}
		$term = get_term( (int) $term_id, $taxonomy );
		if ( $term instanceof WP_Term && Resolver::is_public_term( $term ) ) {
			$this->term_before[ $term->term_id ] = Resolver::term_path( $term );
		}
	}

	/**
	 * A term was edited; its path is read on shutdown.
	 *
	 * @param int    $term_id  Term id.
	 * @param int    $tt_id    Term-taxonomy id.
	 * @param string $taxonomy Taxonomy.
	 */
	public function on_term_edited( $term_id, $tt_id, $taxonomy ): void {
		unset( $tt_id );
		if ( in_array( $taxonomy, Resolver::taxonomies(), true ) ) {
			$this->events[ 'term:' . (int) $term_id ] = 'term';
		}
	}

	/**
	 * Keep a tracked term's archive path before it is deleted.
	 *
	 * @param int    $term_id  Term id.
	 * @param string $taxonomy Taxonomy.
	 */
	public function on_before_term_delete( $term_id, $taxonomy ): void {
		if ( ! in_array( $taxonomy, Resolver::taxonomies(), true ) ) {
			return;
		}
		$term = get_term( (int) $term_id, $taxonomy );
		if ( $term instanceof WP_Term ) {
			$this->deleted_terms[ $term->term_id ] = array(
				'term' => $term,
				'path' => Resolver::term_path( $term ),
			);
		}
	}

	/**
	 * A term was deleted.
	 *
	 * @param int    $term_id  Term id.
	 * @param int    $tt_id    Term-taxonomy id.
	 * @param string $taxonomy Taxonomy.
	 */
	public function on_term_deleted( $term_id, $tt_id, $taxonomy ): void {
		unset( $tt_id, $taxonomy );
		if ( isset( $this->deleted_terms[ (int) $term_id ] ) ) {
			$this->events[ 'term:' . (int) $term_id ] = 'term';
		}
	}

	/**
	 * Paths that changed on updates this request (for F4).
	 *
	 * @return array<int, array{0: int, 1: string, 2: string}>
	 */
	public function path_changes(): array {
		return $this->path_changes;
	}

	/**
	 * Resolve the request's changes and hand them to Outbox (shutdown, priority 5).
	 */
	public function flush(): void {
		$events       = $this->events;
		$this->events = array();
		$changes      = array();
		foreach ( $events as $key => $reason ) {
			list( $kind, $id ) = explode( ':', $key );
			$change            = 'post' === $kind ? $this->post_change( (int) $id, $reason ) : $this->term_change( (int) $id, $reason );
			if ( $change ) {
				$changes[] = $change;
			}
		}
		$this->before          = array();
		$this->children_before = array();
		$this->deleted_posts   = array();
		$this->deleted_terms   = array();
		$this->term_before     = array();
		$this->lost            = array();

		// F4 records first, connected or not, so the request's own redirect list change is written with the rest.
		$moves    = array_slice( $this->path_changes, $this->recorded );
		$children = $this->child_moves;
		if ( $moves || $children ) {
			$this->recorded    = count( $this->path_changes );
			$this->child_moves = array();
			( new Store() )->record_moves( $moves, $children );
		}
		if ( $events && false === SwitchConstants::owner( 'refresh_on' ) ) {
			( new Outbox() )->cancel_unsent(); // A constant turned refresh off: what waits is cancelled (F11).
		}
		if ( $changes && $this->connection()->is_active( 'refresh' ) ) {
			$this->written += (int) ( new Outbox() )->write( $changes );
		}
		if ( $this->child_counts && $this->connection()->is_active( 'refresh' ) ) {
			$this->written += $this->add_all_for_children();
		}
		$this->child_counts = array();
	}

	/**
	 * More than 20 moved child pages: one change refreshes everything (F12).
	 *
	 * @return int 1 when a change was stored.
	 */
	private function add_all_for_children(): int {
		$outbox = new Outbox();
		foreach ( $this->child_counts as $count ) {
			if ( $count > 0 ) {
				return $outbox->add_all( sprintf( 'Replaced for %d child pages', $count ) ) > 0 ? 1 : 0;
			}
		}
		return 0;
	}

	/**
	 * How many changes this request wrote; 0 when none or when flush() did not run (read by Dispatcher).
	 */
	public function written(): int {
		return $this->written;
	}

	/**
	 * One post's change, null when Resolver has nothing to say.
	 *
	 * @param int    $id     Post id.
	 * @param string $reason Newest event.
	 * @return array<string, mixed>|null
	 */
	private function post_change( int $id, string $reason ): ?array {
		$copy  = $this->deleted_posts[ $id ] ?? null;
		$post  = $copy ? $copy['post'] : get_post( $id );
		$extra = $copy ? $copy['terms'] : array_unique( $this->lost[ $id ] ?? array() );
		if ( ! $post instanceof WP_Post ) {
			return null;
		}
		$before = $this->before[ $id ] ?? '';
		$kids   = array();
		if ( 'publish' === $reason || 'update' === $reason ) {
			$after = Resolver::is_public_post( $post ) ? Resolver::post_path( $post ) : '';
			$own   = array( $after );
			if ( 'update' === $reason && '' !== $before && untrailingslashit( $before ) !== untrailingslashit( $after ) ) {
				$own[]                = $before;
				$this->path_changes[] = array( $id, $before, $after );
				$kids                 = isset( $this->children_before[ $id ] ) ? Children::moves( $post, $this->children_before[ $id ] ) : array();
				if ( $kids ) {
					$this->child_moves = array_merge( $this->child_moves, $kids );
					if ( count( $kids ) > Resolver::MAX_CHILDREN ) {
						$this->child_counts[ $id ] = $this->children_before[ $id ]['count'];
					}
				}
			}
		} else {
			if ( '' === $before ) {
				$was              = clone $post;
				$was->post_status = 'publish';
				$before           = Resolver::post_path( $was );
			}
			$own = array( $before );
		}
		$lists = Resolver::for_post( $post, $reason, $own, $extra, $kids );
		return $lists ? $this->row( $reason, 'post', $id, $lists ) : null;
	}

	/**
	 * One term's change.
	 *
	 * @param int    $id     Term id.
	 * @param string $reason Reason.
	 * @return array<string, mixed>|null
	 */
	private function term_change( int $id, string $reason ): ?array {
		if ( isset( $this->deleted_terms[ $id ] ) ) {
			$term = $this->deleted_terms[ $id ]['term'];
			$path = $this->deleted_terms[ $id ]['path'];
		} else {
			$term = $this->edited_term( $id );
			$path = $term ? Resolver::term_path( $term ) : '';
		}
		if ( ! $term instanceof WP_Term || ! Resolver::is_public_term( $term ) ) {
			return null;
		}
		$old = '';
		if ( ! isset( $this->deleted_terms[ $id ] ) ) {
			$before = $this->term_before[ $id ] ?? '';
			if ( '' !== $before && '' !== $path && untrailingslashit( $before ) !== untrailingslashit( $path ) ) {
				$old                  = $before;
				$this->path_changes[] = array( 0, $before, $path );
			}
		}
		$lists = Resolver::for_term( $term, $reason, $path, $old );
		return $lists ? $this->row( $reason, 'term', $id, $lists ) : null;
	}

	/**
	 * A term by id, whatever its taxonomy.
	 *
	 * @param int $id Term id.
	 */
	private function edited_term( int $id ): ?WP_Term {
		$term = get_term( $id );
		return $term instanceof WP_Term ? $term : null;
	}

	/**
	 * The shape Outbox::write() takes.
	 *
	 * @param string                                 $reason Reason.
	 * @param string                                 $type   post or term.
	 * @param int                                    $id     Object id.
	 * @param array{paths: string[], tags: string[]} $lists  Lists.
	 * @return array<string, mixed>
	 */
	private function row( string $reason, string $type, int $id, array $lists ): array {
		return array(
			'reason'      => $reason,
			'object_type' => $type,
			'object_id'   => $id,
			'paths'       => $lists['paths'],
			'tags'        => $lists['tags'],
		);
	}

	/**
	 * Keep the path of a public post once per request.
	 *
	 * @param WP_Post $post The post.
	 */
	private function keep_before( WP_Post $post ): void {
		if ( ! isset( $this->before[ $post->ID ] ) && Resolver::is_public_post( $post ) ) {
			$this->before[ $post->ID ] = Resolver::post_path( $post );
		}
	}

	/**
	 * The connection, built when first needed.
	 */
	private function connection(): Connection {
		if ( null === $this->connection ) {
			$this->connection = new Connection( new Secret() );
		}
		return $this->connection;
	}
}
