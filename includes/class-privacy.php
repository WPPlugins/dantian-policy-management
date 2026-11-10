<?php
/**
 * Privacy Manager — WordPress Privacy API integration.
 *
 * Every personal-data store is declared once, in Privacy_Registry::STORES.
 * This class derives the rest from it: one core exporter and one core eraser
 * per store (so each store pages with WordPress's own `$page` counter), the
 * generic export/erase handlers by store kind, and the suggested
 * privacy-policy text.
 *
 * Erasure design: compliance records — acknowledgements, version history,
 * owner sign-offs — are ANONYMISED (the person's user ID and IP address removed,
 * the record kept), so the audit trail survives without naming anyone. What stays
 * on a record (a role, a timestamp) can still point to a person where only one
 * holds that role, which is why the disclosures say anonymised, not unidentifiable. Behavioural
 * records are deleted. A store whose removal would change who a policy applies
 * to (audience lists) is retained and the eraser says so. Every edit suggestion
 * is the person's own writing.
 *
 * Reach after account deletion (PV-F-S32-01, D-05b): a request names a person
 * by email, and a deleted account no longer has one. Deleting an account
 * records a keyed hash of its email with the former user ID (the
 * `deleted_accounts` store) and changes no other record; a later request for
 * that address resolves through the hash, each store erases by its own mode,
 * and the hash entry is removed last. When a new account now uses the address,
 * a request reaches both: the live account first, then the former one
 * (OOS-PHP-10).
 *
 * @package Dpma
 */

namespace Dpma;

defined( 'ABSPATH' ) || exit;

require_once __DIR__ . '/class-atomic.php';

/**
 * Class Privacy
 */
class Privacy {

	/**
	 * Singleton instance.
	 *
	 * @var Privacy|null
	 */
	private static ?Privacy $instance = null;

	/**
	 * F-S35-02 — the data subject of the export page being built: the person
	 * every document title is named for (D0067), set by
	 * export_store_for_user() for the length of one store's page. 0 outside an
	 * export, which names titles as a signed-out visitor would see them.
	 *
	 * @var int
	 */
	private int $label_subject = 0;

	/**
	 * S53-03 — labels already built on this export page, by subject then post.
	 * A row repeats its document's reads otherwise, and core keeps no record of a
	 * post it did not find. Keyed by subject (D0067): one person's label is never
	 * another's. Cleared with each page, so it cannot outlive what it read.
	 *
	 * @var array<int, array<int, string>>
	 */
	private array $label_memo = array();

	/**
	 * Rows (or posts) handled per exporter/eraser page.
	 *
	 * PRIVF-03: each page is a FETCH, never a ceiling — a short batch is what
	 * reports `done`, so a long-tenured subject's export is complete.
	 */
	private const BATCH_SIZE = 500;

	/**
	 * The role an event-log context key gives the person it names, in the export.
	 *
	 * Must name every Privacy_Registry::EVENT_IDENTITY_KEYS and
	 * EVENT_LEGACY_IDENTITY_KEYS entry (EventLogIdentityKeyGuardTest fails when
	 * the two lists drift), so no key falls back to a role it does not have.
	 *
	 * @var array<string, string>
	 */
	public const EVENT_ROLE_OF_KEY = array(
		'subject_user_id' => 'subject',
		'user_id'         => 'subject',
		'approved_by'     => 'approver',
		'rejected_by'     => 'rejecter',
		'author'          => 'author',
		'actor_user_id'   => 'actor',
		'acting_user_id'  => 'actor',
	);

	/**
	 * Get singleton instance.
	 */
	public static function instance(): Privacy {
		if ( null === self::$instance ) {
			self::$instance = new self();
		}
		return self::$instance;
	}

	/**
	 * Constructor.
	 */
	private function __construct() {
		add_filter( 'wp_privacy_personal_data_exporters', array( $this, 'register_exporter' ) );
		add_filter( 'wp_privacy_personal_data_erasers', array( $this, 'register_eraser' ) );
		add_action( 'admin_init', array( $this, 'register_privacy_policy_content' ) );
		// PRIV-12 — an assignment naming a deleted account names nobody, and
		// one naming a user removed from this site of a network names nobody
		// who can act here (F-S35-04).
		add_action( 'deleted_user', array( $this, 'forget_deleted_user' ) );
		add_action( 'remove_user_from_blog', array( $this, 'forget_removed_site_member' ) );
		// PV-F-S32-01 — keep a deleted account reachable by email. Both fire
		// while the account (and its email) still exists.
		add_action( 'delete_user', array( $this, 'remember_deleted_account' ), 10, 3 );
		add_action( 'wpmu_delete_user', array( $this, 'remember_deleted_network_account' ), 10, 2 );
	}

	/**
	 * `delete_user` callback: record the account in the deleted-account index.
	 *
	 * Only the index is written. The person's records keep their user ID: account
	 * deletion is not an erasure request (D-05b), and the index is what lets one
	 * still find them. On a network, `delete_user` removes the user from one site
	 * and the account stays, so the live lookup still finds it; a real network
	 * deletion is `wpmu_delete_user`.
	 *
	 * @param int           $user_id  User being deleted.
	 * @param int|null      $reassign User their posts go to (unused).
	 * @param \WP_User|null $user     The account (WordPress 5.5+).
	 * @return void
	 */
	public function remember_deleted_account( $user_id, $reassign = null, $user = null ): void {
		unset( $reassign );
		if ( is_multisite() ) {
			return;
		}
		$this->record_deleted_account( (int) $user_id, $user );
	}

	/**
	 * `wpmu_delete_user` callback: record the account on every site of the
	 * network that runs this plugin (each site keeps its own records and index),
	 * and remove it from the settings that name people as an authority there.
	 * A user already removed from a site before the network deletion is not in
	 * get_blogs_of_user(); that site's assignments were cleared when the user
	 * was removed from it ({@see forget_removed_site_member()}).
	 *
	 * @param int           $user_id User being deleted from the network.
	 * @param \WP_User|null $user    The account (WordPress 5.5+).
	 * @return void
	 */
	public function remember_deleted_network_account( $user_id, $user = null ): void {
		$user_id = (int) $user_id;
		if ( $user_id <= 0 || ! is_multisite() ) {
			return;
		}
		foreach ( (array) get_blogs_of_user( $user_id ) as $blog ) {
			switch_to_blog( (int) $blog->userblog_id );
			// A site where the plugin never ran holds no records about anyone.
			if ( false !== get_option( 'dpma_db_version', false ) ) {
				$this->record_deleted_account( $user_id, $user );
				// `deleted_user` fires once, on the site the request ran on; the
				// owner maps of the other sites would keep naming the account.
				// (Idempotent: that later call finds nothing left to remove.)
				$this->forget_deleted_user( $user_id );
			}
			restore_current_blog();
		}
	}

	/**
	 * `remove_user_from_blog` callback (F-S35-04): on a network, a user removed
	 * from a site leaves the settings that name people as an authority there,
	 * as a deleted account does (PRIV-12) — they can no longer review, approve
	 * or own anything on that site. Re-adding them later does not restore the
	 * assignments.
	 *
	 * Core switches to the site before firing the action, so the options read
	 * and written are that site's. The account itself is untouched: it is not
	 * recorded as deleted, and its records keep their user ID.
	 *
	 * @since 1.0.0
	 *
	 * @param int $user_id User being removed from the current site.
	 * @return void
	 */
	public function forget_removed_site_member( $user_id ): void {
		// A site where the plugin never ran holds no assignments.
		if ( false === get_option( 'dpma_db_version', false ) ) {
			return;
		}
		$this->forget_deleted_user( $user_id );
	}

	/**
	 * Add an account to this site's deleted-account index.
	 *
	 * One entry per address hash holds every former user ID that had the address
	 * (a second deleted account with the same address adds to the list rather
	 * than replacing the first). The entry is re-added at the end; past
	 * Privacy_Registry::DELETED_ACCOUNTS_MAX the oldest entries are dropped, and
	 * past Privacy_Registry::DELETED_ACCOUNT_IDS_MAX the oldest IDs of one entry
	 * are, so the option stays bounded. An entry written before the list shape
	 * (one `user_id`) is read as a list of one and upgraded by this write. It is
	 * never autoloaded: it is read only on account deletion and on a
	 * personal-data export or erasure request.
	 *
	 * @param int           $user_id User being deleted.
	 * @param \WP_User|null $user    The account, when the hook passed it.
	 * @return void
	 */
	private function record_deleted_account( int $user_id, $user ): void {
		if ( $user_id <= 0 ) {
			return;
		}
		if ( ! $user instanceof \WP_User ) {
			$user = get_userdata( $user_id );
		}
		$keys = $user instanceof \WP_User ? self::deleted_account_keys( (string) $user->user_email ) : array();
		if ( array() === $keys ) {
			return;
		}
		$key = $keys[0];

		self::update_deleted_accounts(
			static function ( array $index ) use ( $keys, $key, $user_id ): array {
				// Entries an earlier key left for this address join the primary entry first.
				$index = self::fold_into_primary_key( $index, $keys );
				$ids   = array_values( array_diff( self::entry_user_ids( $index[ $key ] ?? null ), array( $user_id ) ) );
				$ids   = array_slice( array_merge( $ids, array( $user_id ) ), -Privacy_Registry::DELETED_ACCOUNT_IDS_MAX );
				unset( $index[ $key ] );
				$index[ $key ] = array(
					'user_ids'   => $ids,
					'deleted_at' => time(),
				);
				return array_slice( $index, -Privacy_Registry::DELETED_ACCOUNTS_MAX, null, true );
			}
		);
	}

	/**
	 * Read-modify-write the deleted-account index under its mutex.
	 *
	 * Two requests deleting accounts at once would otherwise both read the
	 * index and the second write would drop the first one's entry. If the
	 * mutex stays held past the wait, the write goes ahead without it: a lost
	 * race is rarer, and less harmful, than a certain miss.
	 *
	 * @param callable $change Receives the index and returns the new one.
	 * @return void
	 */
	private static function update_deleted_accounts( callable $change ): void {
		$option = Privacy_Registry::OPTION_DELETED_ACCOUNTS;
		$write  = static function () use ( $option, $change ): void {
			// Read past the object cache, which can predate the write that just released the mutex.
			wp_cache_delete( $option, 'options' );
			$index = get_option( $option, array() );
			$index = is_array( $index ) ? $index : array();
			$next  = $change( $index );
			if ( $next !== $index ) {
				update_option( $option, $next, false );
			}
		};
		if ( ! Atomic::locked( 'privacy|' . $option, $write, Atomic::COUNTER_WAIT_MS ) ) {
			$write();
		}
	}

	/**
	 * The plugin's own deleted-account key, created on first use.
	 *
	 * PV-F-S41-01 — the index used to be keyed with the site's auth salt, a
	 * secret whose lifecycle is the site owner's security hygiene, not ours:
	 * rotating it for an unrelated reason orphaned every former subject, and
	 * addresses are never stored, so nothing could be rebuilt. The key is now a
	 * random per-site secret in a non-autoloaded option. It is written with one
	 * INSERT IGNORE (first writer wins), never `add_option()`: that is an
	 * `ON DUPLICATE KEY UPDATE`, so two first deletions racing each other would hash
	 * with different keys and one entry would be orphaned at birth.
	 *
	 * @return string The key, or '' when the row cannot be stored or read.
	 */
	public static function ensure_hash_key(): string {
		$option = Privacy_Registry::OPTION_PRIVACY_HASH_KEY;
		$stored = self::stored_hash_key();
		if ( '' === $stored ) {
			Option_Lock::insert_once( $option, bin2hex( random_bytes( 32 ) ) );
			$stored = self::stored_hash_key();
		}
		return $stored;
	}

	/**
	 * The stored plugin key, without creating it ('' when there is none yet).
	 *
	 * @return string
	 */
	private static function stored_hash_key(): string {
		$stored = get_option( Privacy_Registry::OPTION_PRIVACY_HASH_KEY, '' );
		return is_string( $stored ) ? $stored : '';
	}

	/**
	 * Every secret an index entry may be keyed with, the current one first.
	 *
	 * In order: the `DPMA_PRIVACY_HASH_KEY` constant (a non-empty string; 32+
	 * characters recommended), then the stored plugin key. A site that adds the
	 * constant later keeps finding entries keyed by the option (and they move to
	 * the constant's key when matched).
	 *
	 * @param bool $create Create the plugin key when it does not exist yet. A lookup passes
	 *                     false: it never writes unless an entry has to move.
	 * @return string[] Distinct, non-empty secrets; the first is the one new entries use.
	 */
	private static function hash_secrets( bool $create ): array {
		$secrets = array();
		if ( defined( 'DPMA_PRIVACY_HASH_KEY' ) ) {
			$constant = constant( 'DPMA_PRIVACY_HASH_KEY' );
			if ( is_string( $constant ) && '' !== $constant ) {
				$secrets[] = $constant;
			}
		}
		$secrets[] = $create ? self::ensure_hash_key() : self::stored_hash_key();
		return array_values( array_unique( array_filter( $secrets, static fn( string $secret ): bool => '' !== $secret ) ) );
	}

	/**
	 * The index keys for an email address, one per secret: an HMAC of the
	 * trimmed, lower-cased address, so the index holds no address and a copy of
	 * the database alone cannot test addresses against it.
	 *
	 * @param string $email_address Email.
	 * @param bool   $create        See hash_secrets().
	 * @return string[] The current key first, then older ones; empty for an empty address.
	 */
	private static function deleted_account_keys( string $email_address, bool $create = true ): array {
		$normalised = strtolower( trim( $email_address ) );
		if ( '' === $normalised ) {
			return array();
		}
		$keys = array();
		foreach ( self::hash_secrets( $create ) as $secret ) {
			$keys[] = hash_hmac( 'sha256', 'dpma-deleted-account|' . $normalised, $secret );
		}
		return $keys;
	}

	/**
	 * Move the entries an address has under older keys onto its current key.
	 *
	 * IDs are merged (de-duplicated, capped at DELETED_ACCOUNT_IDS_MAX, older
	 * keys' IDs first) and the newest deletion time is kept.
	 *
	 * @param array<string, mixed> $index Deleted-account index.
	 * @param string[]             $keys  deleted_account_keys() of the address.
	 * @return array<string, mixed> The index.
	 */
	private static function fold_into_primary_key( array $index, array $keys ): array {
		$primary = $keys[0];
		$ids     = array();
		$moved   = false;
		$latest  = (int) ( $index[ $primary ]['deleted_at'] ?? 0 );
		foreach ( array_reverse( array_slice( $keys, 1 ) ) as $older ) {
			if ( ! isset( $index[ $older ] ) ) {
				continue;
			}
			$moved  = true;
			$ids    = array_merge( $ids, self::entry_user_ids( $index[ $older ] ) );
			$latest = max( $latest, (int) ( is_array( $index[ $older ] ) ? ( $index[ $older ]['deleted_at'] ?? 0 ) : 0 ) );
			unset( $index[ $older ] );
		}
		if ( ! $moved ) {
			return $index;
		}

		$ids = array_values( array_unique( array_merge( $ids, self::entry_user_ids( $index[ $primary ] ?? null ) ) ) );
		unset( $index[ $primary ] );
		$index[ $primary ] = array(
			'user_ids'   => array_slice( $ids, -Privacy_Registry::DELETED_ACCOUNT_IDS_MAX ),
			'deleted_at' => $latest,
		);
		return $index;
	}

	/**
	 * The former user IDs a deleted account's email address maps to, oldest
	 * first (empty = none).
	 *
	 * An entry found under an older key (a stored key the constant replaced) is
	 * moved to the current key here, under the index's
	 * mutex: the match is what proves the address, and the address is not stored
	 * to rehash it later.
	 *
	 * @param string $email_address Email.
	 * @return int[]
	 */
	private function deleted_account_ids( string $email_address ): array {
		$keys = self::deleted_account_keys( $email_address, false );
		if ( array() === $keys ) {
			return array();
		}
		$index = get_option( Privacy_Registry::OPTION_DELETED_ACCOUNTS, array() );
		if ( ! is_array( $index ) ) {
			return array();
		}

		$ids   = array();
		$older = false;
		foreach ( array_reverse( $keys ) as $position => $key ) {
			if ( ! isset( $index[ $key ] ) ) {
				continue;
			}
			$ids = array_merge( $ids, self::entry_user_ids( $index[ $key ] ) );
			if ( count( $keys ) - 1 !== $position ) {
				$older = true;
			}
		}
		// Moving is the only write a lookup makes: an entry under an older key.
		if ( array() !== $ids && $older ) {
			$current_keys = self::deleted_account_keys( $email_address );
			self::update_deleted_accounts(
				static function ( array $current ) use ( $current_keys ): array {
					return self::fold_into_primary_key( $current, $current_keys );
				}
			);
		}
		return array_values( array_unique( $ids ) );
	}

	/**
	 * The former user IDs a deleted-account index entry names.
	 *
	 * The entry's `user_ids` list; any other shape names nobody.
	 *
	 * @param mixed $entry A value of the index.
	 * @return int[] Positive, de-duplicated IDs in stored order.
	 */
	private static function entry_user_ids( $entry ): array {
		if ( ! is_array( $entry ) ) {
			return array();
		}
		$ids = is_array( $entry['user_ids'] ?? null ) ? $entry['user_ids'] : array();
		return array_values( array_unique( array_filter( array_map( 'intval', $ids ), static fn( int $id ): bool => $id > 0 ) ) );
	}

	/**
	 * Remove a deleted account from the settings that name people as an
	 * authority (S7-3). They are kept on an erasure request — removing them
	 * would change who reviews or approves — but a deleted account can do
	 * neither.
	 *
	 * Runs on `deleted_user`, for each site of a network deletion
	 * ({@see remember_deleted_network_account()}) and, through
	 * {@see forget_removed_site_member()}, when a user is removed from one site.
	 *
	 * @param int $user_id Deleted user ID.
	 * @return void
	 */
	public function forget_deleted_user( $user_id ): void {
		$user_id = (int) $user_id;
		if ( $user_id <= 0 ) {
			return;
		}
		foreach ( Privacy_Registry::STORES as $store ) {
			if ( 'option' !== $store['kind'] || empty( $store['subject']['value_ids'] ) ) {
				continue;
			}
			$stored = get_option( (string) $store['key'], array() );
			if ( ! is_array( $stored ) ) {
				continue;
			}
			$kept = array_filter(
				$stored,
				static function ( $value ) use ( $user_id ): bool {
					return (int) $value !== $user_id;
				}
			);
			if ( count( $kept ) !== count( $stored ) ) {
				// OOS-PHP-16: the deleter may hold delete_users without
				// manage_options; dropping a deleted account is not their
				// settings decision, so the admin-only write gate lets it through.
				$option = (string) $store['key'];
				Settings_Policy::write_as_system(
					$option,
					static function () use ( $option, $kept ): bool {
						return update_option( $option, $kept );
					}
				);
			}
		}
	}

	// -------------------------------------------------------------------
	// Registration
	// -------------------------------------------------------------------

	/**
	 * Register one exporter per store with the WP Privacy API.
	 *
	 * @param array $exporters Existing exporters.
	 * @return array
	 */
	public function register_exporter( array $exporters ): array {
		foreach ( Privacy_Registry::stores() as $id => $store ) {
			if ( 'none' === $store['export'] ) {
				continue;
			}
			$exporters[ Privacy_Registry::core_key( $id, $store ) ] = array(
				'exporter_friendly_name' => $this->friendly_name( $id, $store ),
				'callback'               => function ( $email_address, $page = 1 ) use ( $id ): array {
					return $this->export_store( $id, (string) $email_address, (int) $page );
				},
			);
		}
		return $exporters;
	}

	/**
	 * Register one eraser per store with the WP Privacy API.
	 *
	 * @param array $erasers Existing erasers.
	 * @return array
	 */
	public function register_eraser( array $erasers ): array {
		$stores = Privacy_Registry::stores();

		// WordPress runs erasers in registration order. The deleted-account
		// index is how every other eraser finds a deleted account's person, so
		// it is erased last.
		$last = 'deleted_accounts';
		if ( isset( $stores[ $last ] ) ) {
			$entry = $stores[ $last ];
			unset( $stores[ $last ] );
			$stores[ $last ] = $entry;
		}

		foreach ( $stores as $id => $store ) {
			if ( 'none' === $store['erase'] ) {
				continue;
			}
			$erasers[ Privacy_Registry::core_key( $id, $store ) ] = array(
				'eraser_friendly_name' => $this->friendly_name( $id, $store ),
				'callback'             => function ( $email_address, $page = 1 ) use ( $id ): array {
					return $this->erase_store( $id, (string) $email_address, (int) $page );
				},
			);
		}
		return $erasers;
	}

	/**
	 * Name shown for a store's step on the Export/Erase Personal Data screens.
	 *
	 * @param string               $id    Store id.
	 * @param array<string, mixed> $store Store.
	 * @return string
	 */
	private function friendly_name( string $id, array $store ): string {
		$label = Privacy_Registry::store_label( $id, $store );
		/* translators: %s: name of one kind of personal data, e.g. "Document Acknowledgements". */
		return sprintf( __( 'Dantian Policy Management — %s', 'dantian-policy-management' ), $label );
	}

	// -------------------------------------------------------------------
	// Dispatch
	// -------------------------------------------------------------------

	/**
	 * Export one store's data for the person with this email address.
	 *
	 * Every account behind the address is covered (OOS-PHP-10): the live
	 * account first, then a deleted account recorded under the address's hash.
	 * Each page runs every account's page of the same number; an account
	 * whose records ended on an earlier page contributes nothing, and the
	 * store is done once every account is.
	 *
	 * @param string $id            Store id.
	 * @param string $email_address User email.
	 * @param int    $page          Page number (1-indexed).
	 * @return array{data: array, done: bool}
	 */
	public function export_store( string $id, string $email_address, int $page = 1 ): array {
		$data = array();
		$done = true;
		foreach ( $this->subjects_for( $email_address ) as $user_id ) {
			$result = $this->export_store_for_user( $id, $user_id, $page );
			$data   = array_merge( $data, $result['data'] );
			$done   = $done && $result['done'];
		}
		return self::export_result( $data, $done );
	}

	/**
	 * Export one store's data for a person by user ID, whether or not the
	 * account still exists.
	 *
	 * @since 1.0.0
	 *
	 * @param string $id      Store id.
	 * @param int    $user_id Subject (0 = nobody, or no account).
	 * @param int    $page    Page number (1-indexed).
	 * @return array{data: array, done: bool}
	 */
	public function export_store_for_user( string $id, int $user_id, int $page = 1 ): array {
		$stores = Privacy_Registry::stores();
		$page   = max( 1, $page );
		if ( ! isset( $stores[ $id ] ) ) {
			return self::export_result( array(), true );
		}
		$store = $stores[ $id ];
		if ( $user_id <= 0 ) {
			return self::export_result( array(), true );
		}

		// F-S35-02 — the ZIP goes to the subject: name documents as they may see them.
		$previous            = $this->label_subject;
		$this->label_subject = $user_id;
		try {
			return $this->export_free_store( $id, $store, $user_id, $page );
		} finally {
			$this->label_subject = $previous;
			$this->label_memo    = array();
		}
	}

	/**
	 * Export one Free-owned store's page for an existing subject, with
	 * {@see $label_subject} set to them.
	 *
	 * @param string               $id      Store id.
	 * @param array<string, mixed> $store   Store.
	 * @param int                  $user_id Subject.
	 * @param int                  $page    Page number (1-indexed).
	 * @return array{data: array, done: bool}
	 */
	private function export_free_store( string $id, array $store, int $user_id, int $page ): array {
		if ( 'handler' === $store['export'] ) {
			switch ( $id ) {
				case 'event_log':
					return $this->export_event_log( $user_id, $page, array_keys( (array) ( $store['free_text'] ?? array() ) ) );
				case 'async_jobs':
					return self::export_result( 1 === $page ? $this->export_async_jobs( $id, $user_id ) : array(), true );
				case 'deleted_accounts':
					return self::export_result( 1 === $page ? $this->export_deleted_accounts( $id, $user_id ) : array(), true );
				case 'kept_review_revisions':
					return $this->export_kept_review_revisions( $id, $store, $user_id, $page );
				default:
					return self::export_result( array(), true );
			}
		}

		switch ( $store['kind'] ) {
			case 'table':
				return $this->export_table( $id, $store, $user_id, $page );
			case 'user_meta':
				// A privacy request runs on one site, and a per-site store's value belongs
				// to that site: the current site's row is the one to export.
				return self::export_result( 1 === $page ? $this->format_user_meta( $id, $this->user_meta_value( $store, $user_id ) ) : array(), true );
			case 'user_meta_prefix':
				$items = array();
				if ( 1 === $page ) {
					$entries = array();
					foreach ( $this->user_meta_keys_with_prefix( $user_id, (string) $store['key'] ) as $meta_key ) {
						$entries[] = array(
							'tail'  => substr( $meta_key, strlen( (string) $store['key'] ) ),
							'value' => get_user_meta( $user_id, $meta_key, true ),
						);
					}

					// The formatter names each entry's document for the subject:
					// load the distinct documents and their gate in one go, not one per key.
					$document_ids = array();
					foreach ( $entries as $entry ) {
						$document_id = self::prefixed_meta_document_id( $id, $entry['tail'], $entry['value'] );
						if ( null !== $document_id && $document_id > 0 ) {
							$document_ids[ $document_id ] = true;
						}
					}
					$this->prime_titles( array_keys( $document_ids ) );

					foreach ( $entries as $entry ) {
						$items = array_merge( $items, $this->format_user_meta_prefixed( $id, $entry['tail'], $entry['value'] ) );
					}
				}
				return self::export_result( $items, true );
			case 'post_meta':
				return $this->export_post_meta( $id, $store, $user_id, $page );
			case 'option':
				if ( ! empty( $store['subject']['value_ids'] ) ) {
					return self::export_result( 1 === $page ? $this->export_option_values( $id, $store, $user_id ) : array(), true );
				}
				return self::export_result( 1 === $page ? $this->export_option_entries( $id, $store, $user_id ) : array(), true );
			default:
				return self::export_result( array(), true );
		}
	}

	/**
	 * Erase (or anonymise) one store's data for the person with this email address.
	 *
	 * Every account behind the address is covered, as in export_store(): the
	 * live account first, then a deleted account recorded under the address's
	 * hash. The deleted-account eraser still runs last (register_eraser()), so
	 * the hash entry outlives every store that finds the former account by it.
	 *
	 * @param string $id            Store id.
	 * @param string $email_address User email.
	 * @param int    $page          Page number (1-indexed).
	 * @return array{items_removed: bool, items_retained: bool, messages: array, done: bool}
	 */
	public function erase_store( string $id, string $email_address, int $page = 1 ): array {
		$removed  = false;
		$retained = false;
		$messages = array();
		$done     = true;
		foreach ( $this->subjects_for( $email_address ) as $user_id ) {
			$result   = $this->erase_store_for_user( $id, $user_id, $page );
			$removed  = $removed || $result['items_removed'];
			$retained = $retained || $result['items_retained'];
			$messages = array_merge( $messages, $result['messages'] );
			$done     = $done && $result['done'];
		}
		return self::erase_result( $removed, $retained, $messages, $done );
	}

	/**
	 * Erase (or anonymise) one store's data for a person by user ID, whether or
	 * not the account still exists.
	 *
	 * @since 1.0.0
	 *
	 * @param string $id      Store id.
	 * @param int    $user_id Subject (0 = nobody, or no account).
	 * @param int    $page    Page number (1-indexed).
	 * @return array{items_removed: bool, items_retained: bool, messages: array, done: bool}
	 */
	public function erase_store_for_user( string $id, int $user_id, int $page = 1 ): array {
		$stores = Privacy_Registry::stores();
		$page   = max( 1, $page );
		if ( ! isset( $stores[ $id ] ) ) {
			return self::erase_result( false, false, array(), true );
		}
		$store = $stores[ $id ];
		if ( $user_id <= 0 ) {
			return self::erase_result( false, false, array(), true );
		}
		$result = $this->erase_dispatch( $id, $store, $user_id, $page );

		// A store kept on purpose changed nothing, whatever it reports.
		if ( 'retain' !== $store['erase'] && ( $result['items_removed'] || $result['items_retained'] ) ) {
			/**
			 * Fires after an erasure request changed a store's records about a person.
			 *
			 * Anything cached from those records (the Compliance Overview KPIs and
			 * the Acknowledgements summary rows name people; the "Did you mean"
			 * pool and the analytics aggregates hold logged query text) must be
			 * dropped here, or it outlives the erasure. Fires once per store page
			 * that removed or anonymised something, never for a store that had
			 * nothing for the person or keeps their entries on purpose.
			 *
			 * It also fires, with user ID 0, when rows of many people go at once:
			 * the admin log purge (Settings::handle_purge()) and the retention
			 * sweep (Cron::purge_option_window_tables()).
			 *
			 * @since 1.0.0
			 *
			 * @param string $store_id Store id (a Privacy_Registry::stores() key).
			 * @param int    $user_id  The person whose data was erased (0 for a
			 *                         purge or a retention sweep, which name nobody).
			 */
			do_action( 'dpma_personal_data_erased', $id, $user_id );
		}

		return $result;
	}

	/**
	 * Run one store's eraser for a resolved person.
	 *
	 * @param string               $id      Store id.
	 * @param array<string, mixed> $store   Store.
	 * @param int                  $user_id Subject.
	 * @param int                  $page    Page number (1-indexed).
	 * @return array{items_removed: bool, items_retained: bool, messages: array, done: bool}
	 */
	private function erase_dispatch( string $id, array $store, int $user_id, int $page ): array {
		if ( 'retain' === $store['erase'] ) {
			$export = $this->export_store_for_user( $id, $user_id, 1 );
			return $this->retained( $store, ! empty( $export['data'] ) );
		}

		if ( 'handler' === $store['erase'] ) {
			switch ( $id ) {
				case 'ack_rows':
					return $this->erase_ack_rows( $user_id, $page );
				case 'event_log':
					return $this->erase_event_log( $user_id, $page, self::free_text_to_blank( $store ) );
				case 'event_log_subjects':
					return $this->erase_event_log_subjects( $user_id );
				case 'compq_attempts':
					return $this->erase_compq_attempts( $id, $store, $user_id );
				case 'pending_suggestion':
					return $this->erase_pending_suggestion( $id, $store, $user_id );
				case 'pending_apply':
					return $this->erase_pending_apply( $id, $store, $user_id );
				case 'async_job_files':
					$count = Async_Jobs::erase_user_files( $user_id );
					return self::erase_result( $count > 0, false, $count > 0 ? array( $this->deleted_message( $id, $count ) ) : array(), true );
				case 'async_jobs':
					$count = Async_Jobs::erase_user( $user_id );
					return self::erase_result( $count > 0, false, $count > 0 ? array( $this->deleted_message( $id, $count ) ) : array(), true );
				case 'bulk_reminder_queue':
					// OOS-PHP-03 — a queued reminder must not email a person who asked to be erased.
					$count = Bulk_Reminder_Queue::erase_user_from_queue( $user_id );
					return $this->queue_erase_result( $id, $count, Bulk_Reminder_Queue::erasure_hold( $user_id ) );
				case 'scheduled_bulk_reminders':
					$count = Bulk_Reminder_Queue::erase_user_from_scheduled( $user_id );
					return $this->queue_erase_result( $id, $count, Bulk_Reminder_Queue::erasure_hold( $user_id ) );
				case 'file_import_session':
					// OOS-PHP-41 — the transients are keyed by the importing user's ID.
					$count = File_Import::erase_user_session( $user_id );
					return self::erase_result( $count > 0, false, $count > 0 ? array( $this->deleted_message( $id, $count ) ) : array(), true );
				case 'deleted_accounts':
					$count = $this->erase_deleted_accounts( $user_id );
					return self::erase_result( $count > 0, false, $count > 0 ? array( $this->deleted_message( $id, $count ) ) : array(), true );
				case 'kept_review_revisions':
					return $this->erase_kept_review_revisions( $id, $store, $user_id, $page );
				default:
					return self::erase_result( false, false, array(), true );
			}
		}

		switch ( $store['kind'] ) {
			case 'table':
				return $this->erase_table( $id, $store, $user_id );
			case 'user_meta':
				$count = delete_user_meta( $user_id, Privacy_Registry::user_meta_key( $store ) ) ? 1 : 0;
				return self::erase_result( $count > 0, false, $count > 0 ? array( $this->deleted_message( $id, $count ) ) : array(), true );
			case 'user_meta_prefix':
				return $this->erase_user_meta_prefix( $id, $store, $user_id );
			case 'post_meta':
				return $this->erase_post_meta( $id, $store, $user_id, $page );
			case 'option':
				return $this->erase_option_entries( $id, $store, $user_id );
			default:
				return self::erase_result( false, false, array(), true );
		}
	}

	/**
	 * The accounts behind an email address, live account first, then
	 * every deleted account the address was recorded for, oldest first
	 * (an address reused by a new account reaches both, and every earlier
	 * deleted account with that address).
	 *
	 * @param string $email_address Email.
	 * @return int[] User IDs; empty when the address names no account.
	 */
	public function subjects_for( string $email_address ): array {
		$subjects = array();
		$user     = get_user_by( 'email', $email_address );
		if ( $user instanceof \WP_User ) {
			$subjects[] = (int) $user->ID;
		}
		foreach ( $this->deleted_account_ids( $email_address ) as $former ) {
			if ( ! in_array( $former, $subjects, true ) ) {
				$subjects[] = $former;
			}
		}
		return $subjects;
	}

	/**
	 * Exporter result.
	 *
	 * @param array $data Items.
	 * @param bool  $done Whether this was the last page.
	 * @return array{data: array, done: bool}
	 */
	private static function export_result( array $data, bool $done ): array {
		return array(
			'data' => $data,
			'done' => $done,
		);
	}

	/**
	 * Eraser result.
	 *
	 * @param bool     $removed  Items removed.
	 * @param bool     $retained Items retained.
	 * @param string[] $messages Messages.
	 * @param bool     $done     Whether this was the last page.
	 * @return array{items_removed: bool, items_retained: bool, messages: array, done: bool}
	 */
	private static function erase_result( bool $removed, bool $retained, array $messages, bool $done ): array {
		return array(
			'items_removed'  => $removed,
			'items_retained' => $retained,
			'messages'       => $messages,
			'done'           => $done,
		);
	}

	/**
	 * Eraser result for a store behind the reminder queue's lock.
	 *
	 * An erasure the lock held back has removed nothing and the person's IDs are still
	 * stored, so it reports them as retained, with why. It stays done: core's eraser
	 * loop moves on by page, so it would not wait for the drain and could spin on a
	 * lock that stays held.
	 *
	 * @param string $id    Store id.
	 * @param int    $count Records removed.
	 * @param string $hold  Bulk_Reminder_Queue::erasure_hold(): what held the erasure back, or ''.
	 * @return array{items_removed: bool, items_retained: bool, messages: array, done: bool}
	 */
	private function queue_erase_result( string $id, int $count, string $hold ): array {
		if ( Bulk_Reminder_Queue::ERASURE_PARKED === $hold ) {
			$message = sprintf(
				/* translators: %s: name of the kind of data, e.g. "Queued Reminders". */
				__( '%s: this person\'s reminders could not be removed just now. They are removed when the reminder queue next runs.', 'dantian-policy-management' ),
				Privacy_Registry::label( $id )
			);
			return self::erase_result( false, true, array( $message ), true );
		}

		if ( Bulk_Reminder_Queue::ERASURE_PARK_FAILED === $hold ) {
			$message = sprintf(
				/* translators: %s: name of the kind of data, e.g. "Queued Reminders". */
				__( '%s: this person\'s reminders could not be removed. Run the erasure again.', 'dantian-policy-management' ),
				Privacy_Registry::label( $id )
			);
			return self::erase_result( false, true, array( $message ), true );
		}

		return self::erase_result( $count > 0, false, $count > 0 ? array( $this->deleted_message( $id, $count ) ) : array(), true );
	}

	/**
	 * Eraser result for a store kept on purpose.
	 *
	 * @param array<string, mixed> $store   Store.
	 * @param bool                 $present Whether the person appears in it.
	 * @return array{items_removed: bool, items_retained: bool, messages: array, done: bool}
	 */
	private function retained( array $store, bool $present ): array {
		if ( ! $present ) {
			return self::erase_result( false, false, array(), true );
		}
		return self::erase_result( false, true, array( Privacy_Registry::retain_message( (string) $store['retain_why'] ) ), true );
	}

	/**
	 * "Deleted N <store> records" message.
	 *
	 * @param string $id    Store id.
	 * @param int    $count Records deleted.
	 * @return string
	 */
	private function deleted_message( string $id, int $count ): string {
		return sprintf(
			/* translators: 1: number of records, 2: name of the kind of data, e.g. "Search History". */
			_n( 'Deleted %1$d record: %2$s.', 'Deleted %1$d records: %2$s.', $count, 'dantian-policy-management' ),
			$count,
			Privacy_Registry::label( $id )
		);
	}

	/**
	 * "Anonymised N <store> records" message.
	 *
	 * @param string $id    Store id.
	 * @param int    $count Records anonymised.
	 * @return string
	 */
	private function anonymised_message( string $id, int $count ): string {
		switch ( $id ) {
			case 'owner_attestations':
				/* translators: %d: number of owner attestation entries anonymised */
				return sprintf( _n( 'Anonymised %d owner attestation entry (user identity removed; the attestation timestamp and note remain in the document audit trail).', 'Anonymised %d owner attestation entries (user identity removed; the attestation timestamps and notes remain in the document audit trail).', $count, 'dantian-policy-management' ), $count );
			case 'kept_review_revisions':
				/* translators: %d: number of kept document revisions anonymised */
				return sprintf( _n( 'Anonymised %d kept change (user identity removed; the text remains a revision of the document).', 'Anonymised %d kept changes (user identity removed; the text remains as revisions of the documents).', $count, 'dantian-policy-management' ), $count );
			case 'changelog':
			case 'pending_version_workflow':
				/* translators: %d: number of version-history entries anonymised */
				return sprintf( _n( 'Anonymised %d document version-history entry (user identity removed; the version, date and description remain in the document audit trail).', 'Anonymised %d document version-history entries (user identity removed; the versions, dates and descriptions remain in the document audit trail).', $count, 'dantian-policy-management' ), $count );
			default:
				return sprintf(
					/* translators: 1: number of records, 2: name of the kind of data, e.g. "Version Snapshots". */
					_n( 'Anonymised %1$d record (the person\'s identity was removed and the record kept): %2$s.', 'Anonymised %1$d records (the person\'s identity was removed and the records kept): %2$s.', $count, 'dantian-policy-management' ),
					$count,
					Privacy_Registry::label( $id )
				);
		}
	}

	// -------------------------------------------------------------------
	// Tables
	// -------------------------------------------------------------------

	/**
	 * One page of a subject's rows from a plugin-owned table.
	 *
	 * PRIVF-03 — paged by WordPress's `$page`, never capped. The three
	 * identifier arguments are store literals; they are still constrained to a
	 * bare-identifier shape, and the table and both columns are bound through
	 * %i, so nothing is interpolated. The select list is the store's columns, one
	 * %i each (F-S43-01); the row is still projected to that list, in list order,
	 * here: a column the store does not list never leaves this method.
	 *
	 * @param string $table     Full table name.
	 * @param string $columns   Column list (store literal).
	 * @param string $where_col Column holding the subject's user id.
	 * @param string $order_col Time column to order by.
	 * @param int    $user_id   Subject user ID.
	 * @param int    $page      Page (1-indexed).
	 * @return array<int, array<string, mixed>>
	 */
	private function fetch_rows_page( string $table, string $columns, string $where_col, string $order_col, int $user_id, int $page ): array {
		global $wpdb;

		$identifier_pattern = '/^[a-z_][a-z0-9_]*(?:\s*,\s*[a-z_][a-z0-9_]*)*$/';
		if ( ! preg_match( $identifier_pattern, $columns )
			|| ! preg_match( $identifier_pattern, $where_col )
			|| ! preg_match( $identifier_pattern, $order_col ) ) {
			return array();
		}

		$column_list = array_map( 'trim', explode( ',', $columns ) );

		// The select list is one %i per store column, so a column the store does
		// not list (a version snapshot's document text) is never read. If that
		// read fails (a listed column the table lacks, on an install whose schema
		// step has not run) the page is read once more whole and the projection
		// below skips the missing column, as before.
		//
		// F7-03 — `id DESC` is a TIEBREAKER: the time columns are
		// second-granularity and not unique, and MySQL does not order tied rows
		// consistently ACROSS statements, so a tie on a page boundary could repeat
		// a row or drop one from an export.
		$offset = ( $page - 1 ) * self::BATCH_SIZE;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- GDPR export read from a plugin-owned custom table; not object-cacheable. Identifiers via %i, values via %d.
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				'SELECT ' . implode( ', ', array_fill( 0, count( $column_list ), '%i' ) ) . ' FROM %i WHERE %i = %d ORDER BY %i DESC, id DESC LIMIT %d OFFSET %d',
				array( ...$column_list, $table, $where_col, $user_id, $order_col, self::BATCH_SIZE, $offset )
			),
			ARRAY_A
		);
		if ( ! is_array( $rows ) || '' !== (string) $wpdb->last_error ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- GDPR export read from a plugin-owned custom table; not object-cacheable. Identifiers via %i, values via %d.
			$rows = $wpdb->get_results(
				$wpdb->prepare(
					'SELECT * FROM %i WHERE %i = %d ORDER BY %i DESC, id DESC LIMIT %d OFFSET %d',
					$table,
					$where_col,
					$user_id,
					$order_col,
					self::BATCH_SIZE,
					$offset
				),
				ARRAY_A
			);
		}
		if ( ! is_array( $rows ) ) {
			return array();
		}

		$out = array();
		foreach ( $rows as $row ) {
			$projected = array();
			foreach ( $column_list as $column ) {
				if ( array_key_exists( $column, $row ) ) {
					$projected[ $column ] = $row[ $column ];
				}
			}
			$out[] = $projected;
		}
		return $out;
	}

	/**
	 * Export a table store.
	 *
	 * @param string               $id      Store id.
	 * @param array<string, mixed> $store   Store.
	 * @param int                  $user_id Subject.
	 * @param int                  $page    Page.
	 * @return array{data: array, done: bool}
	 */
	private function export_table( string $id, array $store, int $user_id, int $page ): array {
		global $wpdb;

		$rows = $this->fetch_rows_page(
			$wpdb->prefix . $store['key'],
			(string) $store['columns'],
			(string) $store['subject']['column'],
			(string) $store['order'],
			$user_id,
			$page
		);

		if ( 'ack_rows' === $id ) {
			$rows = $this->with_ack_document_labels( $rows );
		}

		// format_row() names each row's document for the subject: load the
		// page's distinct documents and their gate in one go, not one per row.
		// Stores key the document as document_id, post_id or faq_id.
		$document_ids = array();
		foreach ( $rows as $row ) {
			foreach ( array( 'document_id', 'post_id', 'faq_id' ) as $column ) {
				if ( isset( $row[ $column ] ) && (int) $row[ $column ] > 0 ) {
					$document_ids[ (int) $row[ $column ] ] = true;
				}
			}
		}
		$this->prime_titles( array_keys( $document_ids ) );

		$items = array();
		foreach ( $rows as $row ) {
			$items[] = $this->format_row( $id, $row );
		}
		return self::export_result( $items, count( $rows ) < self::BATCH_SIZE );
	}

	/**
	 * Erase a table store: delete the subject's rows or anonymise them, then
	 * clear the subject's id from the actor columns of other people's rows.
	 *
	 * @param string               $id      Store id.
	 * @param array<string, mixed> $store   Store.
	 * @param int                  $user_id Subject.
	 * @return array{items_removed: bool, items_retained: bool, messages: array, done: bool}
	 */
	private function erase_table( string $id, array $store, int $user_id ): array {
		global $wpdb;

		$table    = $wpdb->prefix . $store['key'];
		$column   = (string) $store['subject']['column'];
		$messages = array();
		$removed  = false;
		$retained = false;

		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- GDPR erasure writes on plugin-owned custom tables; not object-cacheable. Identifiers via %i, values via %d.
		if ( 'delete' === $store['erase'] ) {
			$count = (int) $wpdb->delete( $table, array( $column => $user_id ), array( '%d' ) );
			if ( $count > 0 ) {
				$removed    = true;
				$messages[] = $this->deleted_message( $id, $count );
			}
		} elseif ( 'anonymise' === $store['erase'] ) {
			$count = $this->anonymise_rows( $table, (array) $store['anonymise'], $column, $user_id );
			if ( $count > 0 ) {
				$retained   = true;
				$messages[] = $this->anonymised_message( $id, $count );
			}
		}

		// Actor columns hold this person's id on OTHER people's rows (who
		// reviewed a suggestion). The rows are not theirs: the id goes, with the
		// free text the store declares the actor wrote there (the review note).
		// A null is written as SQL NULL by $wpdb->update().
		$actor_blank = array_fill_keys( self::free_text_to_blank( $store ), null );
		foreach ( (array) ( $store['subject']['actor_columns'] ?? array() ) as $actor_column ) {
			$wpdb->update( $table, array_merge( array( $actor_column => 0 ), $actor_blank ), array( $actor_column => $user_id ), null, array( '%d' ) );
		}
		// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching

		return self::erase_result( $removed, $retained, $messages, true );
	}

	/**
	 * The free-text fields a store clears with the person (FREETEXT).
	 *
	 * @param array<string, mixed> $store Store.
	 * @return string[]
	 */
	private static function free_text_to_blank( array $store ): array {
		return array_keys(
			array_filter(
				(array) ( $store['free_text'] ?? array() ),
				static function ( $policy ): bool {
					return 'blank' === $policy;
				}
			)
		);
	}

	/**
	 * Apply an anonymise map to every row a subject owns.
	 *
	 * A null replacement is written as SQL NULL: $wpdb->update() writes
	 * `column = NULL` for a PHP null whatever its format.
	 *
	 * @param string                  $table   Full table name.
	 * @param array<string, int|null> $map     Column => replacement (0 or null).
	 * @param string                  $column  Subject column.
	 * @param int                     $user_id Subject.
	 * @return int Rows changed.
	 */
	private function anonymise_rows( string $table, array $map, string $column, int $user_id ): int {
		global $wpdb;

		if ( array() === $map ) {
			return 0;
		}

		$set = array();
		foreach ( $map as $map_column => $replacement ) {
			$set[ (string) $map_column ] = null === $replacement ? null : (int) $replacement;
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- GDPR erasure on a plugin-owned custom table; not object-cacheable.
		return (int) $wpdb->update( $table, $set, array( $column => $user_id ), array_fill( 0, count( $set ), '%d' ), array( '%d' ) );
	}

	/**
	 * Format one table row as an export item.
	 *
	 * @param string               $id  Store id.
	 * @param array<string, mixed> $row Row.
	 * @return array{group_id: string, group_label: string, item_id: string, data: array}
	 */
	private function format_row( string $id, array $row ): array {
		switch ( $id ) {
			case 'ack_rows':
				return $this->format_ack_row( $row );
			case 'edit_suggestions':
				return self::item(
					'dpma-edit-suggestions',
					__( 'Document Edit Suggestions', 'dantian-policy-management' ),
					'dpma-edit-' . (int) $row['id'],
					array(
						__( 'Document', 'dantian-policy-management' )        => $this->post_label( (int) $row['document_id'] ),
						__( 'Suggested Content', 'dantian-policy-management' ) => (string) ( $row['suggested_content'] ?? '' ),
						__( 'Suggestion Note', 'dantian-policy-management' ) => (string) ( $row['suggestion_note'] ?? '' ),
						__( 'Status', 'dantian-policy-management' )          => (string) $row['status'],
						__( 'Submitted At (UTC)', 'dantian-policy-management' ) => (string) $row['created_at'],
						// PV-F-S26-01 — the review written onto their own suggestion is
						// addressed to them; the reviewer is not named.
						__( 'Reviewed At (UTC)', 'dantian-policy-management' ) => (string) ( $row['reviewed_at'] ?? '' ),
						__( 'Review Note', 'dantian-policy-management' )     => (string) ( $row['review_note'] ?? '' ),
					)
				);
			case 'faq_feedback':
				return self::item(
					'dpma-faq-feedback',
					__( 'FAQ and Document Feedback', 'dantian-policy-management' ),
					'dpma-faqfb-' . (int) $row['id'],
					array(
						'document' === ( $row['content_type'] ?? 'faq' ) ? __( 'Document', 'dantian-policy-management' ) : __( 'FAQ', 'dantian-policy-management' ) => $this->post_label( (int) $row['faq_id'] ),
						__( 'Helpful?', 'dantian-policy-management' )   => (int) $row['is_helpful'] ? __( 'Yes', 'dantian-policy-management' ) : __( 'No', 'dantian-policy-management' ),
						__( 'Feedback', 'dantian-policy-management' )   => (string) ( $row['feedback_text'] ?? '' ),
						__( 'IP Address', 'dantian-policy-management' ) => (string) ( $row['ip_address'] ?? '' ),
						__( 'Submitted At (UTC)', 'dantian-policy-management' ) => (string) $row['created_at'],
					)
				);
			case 'pdf_downloads':
				return self::item(
					'dpma-pdf-downloads',
					__( 'PDF Download History', 'dantian-policy-management' ),
					'dpma-pdf-' . (int) $row['id'],
					array(
						__( 'Document', 'dantian-policy-management' )      => $this->post_label( (int) $row['post_id'] ),
						__( 'User Role', 'dantian-policy-management' )     => (string) ( $row['user_role'] ?? '' ),
						__( 'Downloaded At (UTC)', 'dantian-policy-management' ) => (string) $row['downloaded_at'],
					)
				);
			case 'view_logs':
				return self::item(
					'dpma-view-logs',
					__( 'Document View History', 'dantian-policy-management' ),
					'dpma-view-' . (int) $row['id'],
					array(
						__( 'Document', 'dantian-policy-management' )  => $this->post_label( (int) $row['post_id'] ),
						__( 'User Role', 'dantian-policy-management' ) => (string) ( $row['user_role'] ?? '' ),
						__( 'Viewed At (UTC)', 'dantian-policy-management' ) => (string) $row['viewed_at'],
					)
				);
			case 'search_logs':
				return self::item(
					'dpma-search-logs',
					__( 'Search History', 'dantian-policy-management' ),
					'dpma-search-' . (int) $row['id'],
					array(
						__( 'Query', 'dantian-policy-management' )        => (string) $row['query'],
						__( 'User Role', 'dantian-policy-management' )    => (string) ( $row['user_role'] ?? '' ),
						__( 'Result Count', 'dantian-policy-management' ) => (string) $row['result_count'],
						__( 'Searched At (UTC)', 'dantian-policy-management' ) => (string) $row['searched_at'],
					)
				);
			case 'version_snapshots':
				return self::item(
					'dpma-version-snapshots',
					__( 'Dantian Policy Management Version Snapshots', 'dantian-policy-management' ),
					'dpma-snapshot-' . (int) $row['id'],
					array(
						__( 'Document ID', 'dantian-policy-management' )      => (string) (int) $row['post_id'],
						__( 'Document Title', 'dantian-policy-management' )   => $this->stored_title( (int) $row['post_id'], (string) $row['title'] ),
						__( 'Version', 'dantian-policy-management' )          => (string) $row['version'],
						__( 'Snapshot created', 'dantian-policy-management' ) => self::utc( (string) $row['created_at'] ),
					)
				);
			default:
				return self::item( 'dpma-' . $id, Privacy_Registry::label( $id ), 'dpma-' . $id . '-' . (int) ( $row['id'] ?? 0 ), array() );
		}
	}

	/**
	 * Name each acknowledgement row's document for the export's data subject.
	 *
	 * D0093 — through the one rule for a stored title, a page at a time. A document
	 * that is gone reads as the neutral label, with no exception for the subject's
	 * own row: a proxy row proves nothing about what they read.
	 *
	 * @param array<int, array<string, mixed>> $rows Page of rows.
	 * @return array<int, array<string, mixed>> The rows, each with `document_label`.
	 */
	private function with_ack_document_labels( array $rows ): array {
		$stored  = Acknowledgements::stored_titles_by_ack( array_column( $rows, 'id' ) );
		$records = array();
		foreach ( $rows as $key => $row ) {
			$records[ $key ] = array(
				'document_id' => (int) $row['document_id'],
				'title'       => $stored[ (int) $row['id'] ] ?? null,
			);
		}

		foreach ( Visibility::instance()->record_titles( $records, $this->label_subject ) as $key => $entry ) {
			$rows[ $key ]['document_label'] = $entry['masked']
				? $entry['title']
				: sprintf(
					/* translators: 1: document title, 2: post ID */
					__( '%1$s (ID %2$d)', 'dantian-policy-management' ),
					$entry['title'],
					(int) $rows[ $key ]['document_id']
				);
		}
		return $rows;
	}

	/**
	 * Format an acknowledgement row.
	 *
	 * @param array<string, mixed> $row Row, named by {@see with_ack_document_labels()}.
	 * @return array{group_id: string, group_label: string, item_id: string, data: array}
	 */
	private function format_ack_row( array $row ): array {
		$fields = array(
			__( 'Document', 'dantian-policy-management' )                        => (string) $row['document_label'],
			__( 'Version', 'dantian-policy-management' )                         => (string) $row['version'],
			// acknowledged_at is stored on the UTC clock (A-M2) — label it so the
			// subject does not misread it as site-local.
			__( 'Acknowledged At (UTC)', 'dantian-policy-management' )           => (string) $row['acknowledged_at'],
			__( 'Expires At', 'dantian-policy-management' )                      => (string) ( $row['expires_at'] ?? '' ),
			__( 'IP Address', 'dantian-policy-management' )                      => (string) ( $row['ip_address'] ?? '' ),
			__( 'Role At Acknowledgement', 'dantian-policy-management' )         => (string) ( $row['role_at_ack'] ?? '' ),
			__( 'Acknowledgement Source', 'dantian-policy-management' )          => (string) ( $row['ack_source'] ?? '' ),
			__( 'Content Hash At Acknowledgement', 'dantian-policy-management' ) => (string) ( $row['content_hash_at_ack'] ?? '' ),
		);
		if ( ! empty( $row['custom_text'] ) ) {
			// The statement the person confirmed when they acknowledged.
			$fields[ __( 'Acknowledgement Statement', 'dantian-policy-management' ) ] = (string) $row['custom_text'];
		}
		if ( null !== ( $row['dwell_seconds'] ?? null ) ) {
			$fields[ __( 'Reading Time (seconds)', 'dantian-policy-management' ) ] = (string) (int) $row['dwell_seconds'];
		}
		if ( null !== ( $row['scroll_pct'] ?? null ) ) {
			$fields[ __( 'Reading Reach (%) — as reported by your browser', 'dantian-policy-management' ) ] = (string) (int) $row['scroll_pct'];
		}
		if ( null !== ( $row['comprehension_score'] ?? null ) ) {
			$fields[ __( 'Comprehension Score (%)', 'dantian-policy-management' ) ] = (string) (int) $row['comprehension_score'];
		}
		if ( ! empty( $row['comprehension_questions'] ) ) {
			$fields[ __( 'Comprehension Questions Presented', 'dantian-policy-management' ) ] = (string) $row['comprehension_questions'];
		}
		if ( ! empty( $row['comprehension_answers'] ) ) {
			$fields[ __( 'Comprehension Answers Submitted', 'dantian-policy-management' ) ] = (string) $row['comprehension_answers'];
		}
		// PV-F-S41-05 — that an administrator acted is the person's own record; which
		// administrator is a third party's identifier, so the user ID is not exported.
		if ( 0 < (int) ( $row['delegated_by'] ?? 0 ) ) {
			$fields[ __( 'Acknowledged on Your Behalf', 'dantian-policy-management' ) ] = __( 'Yes — by an administrator', 'dantian-policy-management' );
		}
		if ( ! empty( $row['delegation_reason'] ) ) {
			$fields[ __( 'Proxy-Acknowledgement Reason', 'dantian-policy-management' ) ] = (string) $row['delegation_reason'];
		}

		return self::item( 'dpma-acknowledgements', __( 'Document Acknowledgements', 'dantian-policy-management' ), 'dpma-ack-' . (int) $row['id'], $fields );
	}

	/**
	 * Build an export item.
	 *
	 * @param string                $group_id    Group id.
	 * @param string                $group_label Group label.
	 * @param string                $item_id     Item id.
	 * @param array<string, string> $fields      Name => value.
	 * @return array{group_id: string, group_label: string, item_id: string, data: array}
	 */
	private static function item( string $group_id, string $group_label, string $item_id, array $fields ): array {
		$data = array();
		foreach ( $fields as $name => $value ) {
			$data[] = array(
				'name'  => (string) $name,
				'value' => (string) $value,
			);
		}
		return array(
			'group_id'    => $group_id,
			'group_label' => $group_label,
			'item_id'     => $item_id,
			'data'        => $data,
		);
	}

	/**
	 * Export items for a person's background jobs: what ran and when — not the
	 * job's arguments or files (D-4; the files hold other people's data and
	 * live at most 24 hours).
	 *
	 * @param string $id      Store id.
	 * @param int    $user_id User.
	 * @return array<int, array<string, mixed>>
	 */
	private function export_async_jobs( string $id, int $user_id ): array {
		$items = array();
		foreach ( Jobs\Job_Store::jobs_for_user( $user_id ) as $job ) {
			$type   = Async_Jobs::type( $job->type );
			$fields = array(
				__( 'Task', 'dantian-policy-management' )    => null !== $type ? $type->label() : $job->type,
				__( 'Status', 'dantian-policy-management' )  => $job->status,
				__( 'Started', 'dantian-policy-management' ) => self::utc( gmdate( 'Y-m-d H:i:s', $job->created ) ),
			);
			if ( $job->finished > 0 ) {
				$fields[ __( 'Finished', 'dantian-policy-management' ) ] = self::utc( gmdate( 'Y-m-d H:i:s', $job->finished ) );
			}
			$items[] = self::item( 'dpma-' . str_replace( '_', '-', $id ), Privacy_Registry::label( $id ), 'dpma-job-' . $job->id, $fields );
		}
		return $items;
	}

	/**
	 * Export items for the deleted-account index entries naming this person.
	 *
	 * @param string $id      Store id.
	 * @param int    $user_id Former user ID.
	 * @return array<int, array<string, mixed>>
	 */
	private function export_deleted_accounts( string $id, int $user_id ): array {
		$index = get_option( Privacy_Registry::OPTION_DELETED_ACCOUNTS, array() );
		$items = array();
		foreach ( is_array( $index ) ? $index : array() as $key => $entry ) {
			if ( ! in_array( $user_id, self::entry_user_ids( $entry ), true ) ) {
				continue;
			}
			$items[] = self::item(
				'dpma-' . str_replace( '_', '-', $id ),
				Privacy_Registry::label( $id ),
				'dpma-deleted-account-' . substr( (string) $key, 0, 16 ) . '-' . $user_id,
				array(
					__( 'Former user ID', 'dantian-policy-management' )        => (string) $user_id,
					__( 'Account deleted (UTC)', 'dantian-policy-management' ) => gmdate( 'Y-m-d H:i:s', (int) ( $entry['deleted_at'] ?? 0 ) ),
					__( 'What is kept', 'dantian-policy-management' )          => __( 'A one-way hash of your email address, so that requests about your data can still find the records naming you after your account was deleted. The address itself is not stored.', 'dantian-policy-management' ),
				)
			);
		}
		return $items;
	}

	/**
	 * Remove this former user ID from the deleted-account index.
	 *
	 * An entry that still names another former account of the same address keeps
	 * it (the request reaches each subject in turn); an entry left with no ID is
	 * removed. Runs as the last eraser of a request, so every other store has
	 * already found the person through the entry.
	 *
	 * @param int $user_id Former user ID.
	 * @return int Entries changed.
	 */
	private function erase_deleted_accounts( int $user_id ): int {
		$index = get_option( Privacy_Registry::OPTION_DELETED_ACCOUNTS, array() );
		$named = false;
		foreach ( is_array( $index ) ? $index : array() as $entry ) {
			if ( in_array( $user_id, self::entry_user_ids( $entry ), true ) ) {
				$named = true;
				break;
			}
		}
		if ( ! $named ) {
			return 0;
		}

		$changed = 0;
		self::update_deleted_accounts(
			static function ( array $current ) use ( $user_id, &$changed ): array {
				$changed = 0;
				foreach ( $current as $key => $entry ) {
					$ids = self::entry_user_ids( $entry );
					if ( ! in_array( $user_id, $ids, true ) ) {
						continue;
					}
					++$changed;
					$ids = array_values( array_diff( $ids, array( $user_id ) ) );
					if ( array() === $ids ) {
						unset( $current[ $key ] );
						continue;
					}
					$current[ $key ] = array(
						'user_ids'   => $ids,
						'deleted_at' => (int) ( $entry['deleted_at'] ?? 0 ),
					);
				}
				return $current;
			}
		);
		return $changed;
	}

	/**
	 * "Title (ID n)" for a post, named for the export's data subject.
	 *
	 * F-S35-02 (D0067) — the export goes to the subject, so the title follows
	 * what THEY may view ({@see Visibility::title_for_user()}), never what the
	 * exporting administrator may. A document they may not view is its neutral
	 * label, which already names the ID, so it gets no "(ID n)" of its own.
	 *
	 * @param int $post_id Post ID.
	 * @return string Plain text.
	 */
	private function post_label( int $post_id ): string {
		$subject = $this->label_subject;
		if ( isset( $this->label_memo[ $subject ][ $post_id ] ) ) {
			return $this->label_memo[ $subject ][ $post_id ];
		}

		$visibility = Visibility::instance();
		$label      = $visibility->user_can_see_title_as( $post_id, $subject )
			? sprintf(
				/* translators: 1: document title, 2: post ID */
				__( '%1$s (ID %2$d)', 'dantian-policy-management' ),
				$visibility->title_for_user( $post_id, $subject ),
				$post_id
			)
			: $visibility->masked_title( $post_id );

		$this->label_memo[ $subject ][ $post_id ] = $label;
		return $label;
	}

	/**
	 * A post's title for the export's data subject, without the ID.
	 *
	 * @param int $post_id Post ID.
	 * @return string Plain text.
	 */
	private function subject_title( int $post_id ): string {
		return Visibility::instance()->title_for_user( $post_id, $this->label_subject );
	}

	/**
	 * A title stored with a record (a version snapshot's, a kept revision's):
	 * the document's title at that time. D0067 masks it as it masks the live
	 * title — by whether the subject may view the document now.
	 *
	 * @param int    $post_id Document the record belongs to.
	 * @param string $title   The stored title.
	 * @return string Plain text.
	 */
	private function stored_title( int $post_id, string $title ): string {
		$visibility = Visibility::instance();
		return $visibility->user_can_see_title_as( $post_id, $this->label_subject ) ? $title : $visibility->masked_title( $post_id );
	}

	/**
	 * Load the posts an export page names, and what their title gate reads,
	 * in one go rather than per post.
	 *
	 * @param int[] $post_ids Post IDs.
	 * @return void
	 */
	private function prime_titles( array $post_ids ): void {
		$post_ids = array_values( array_unique( array_filter( array_map( 'intval', $post_ids ), static fn( int $id ): bool => $id > 0 ) ) );
		if ( array() === $post_ids ) {
			return;
		}
		_prime_post_caches( $post_ids, false, false );
		Visibility::instance()->prime_gate_meta( $post_ids );
	}

	/**
	 * Mark a stored UTC date and time as UTC, in a form a translation can reorder.
	 *
	 * @param string $datetime Date and time, already in UTC.
	 * @return string
	 */
	private static function utc( string $datetime ): string {
		/* translators: %s: date and time in UTC */
		return sprintf( __( '%s UTC', 'dantian-policy-management' ), $datetime );
	}

	// -------------------------------------------------------------------
	// Acknowledgements
	// -------------------------------------------------------------------

	/**
	 * Erase a subject's acknowledgement rows: anonymise them.
	 *
	 * The user_id becomes 0 and the IP and delegation reason are cleared; the
	 * rest of the row (document, version, date, role, how it was given, quiz answers
	 * and score, reading time and reach, expiry date) survives. This is the one behaviour,
	 * and the one the privacy-policy text states: no setting or filter lets a site
	 * choose `delete` or `retain`, because that would let what the plugin does
	 * diverge from what it tells people it does (PV-F-S41-02).
	 * Event_Log::RETAINED_EVENTS still lists `ack_records_erased`, so a row an
	 * earlier build deleted keeps its explanation.
	 *
	 * The admin side is cleared too: `delegated_by` holds the acting admin's id on
	 * OTHER people's proxy rows (P-2), and `delegation_reason` the text they wrote
	 * there (PV-ORCH-01).
	 *
	 * PRIV-06 — each rewritten row's integrity hash is recomputed over the
	 * anonymised values. The hash is an unkeyed SHA-256 that covers user_id (and
	 * delegated_by), so leaving it named the person: hashing the row's other
	 * fields with each candidate id recovers them in at most max(user ID) tries.
	 * Every batch writes one `ack_records_redacted` event naming the rows, never
	 * the person, and the event outlives the log's retention window
	 * (Event_Log::RETAINED_EVENTS).
	 *
	 * Rows leave the WHERE as they are rewritten, so each call takes the first
	 * batch again; WordPress calls again while `done` is false. A row whose
	 * write fails stays in the WHERE, is not counted or logged as anonymised,
	 * and is reported as retained (F-S35-01); a batch that rewrote nothing
	 * ends the loop, since the next call would read the same rows again.
	 *
	 * @param int $user_id Subject.
	 * @param int $page    Page (each call takes the next remaining batch).
	 * @return array{items_removed: bool, items_retained: bool, messages: array, done: bool}
	 */
	private function erase_ack_rows( int $user_id, int $page ): array {
		global $wpdb;

		unset( $page );
		$table    = $wpdb->prefix . 'dpma_acknowledgements';
		$retained = false;
		$messages = array();

		$rows    = $this->ack_rows_where( $table, 'user_id', $user_id );
		$subject = $this->redact_ack_rows( $table, $rows, 'subject', $user_id );
		$count   = $subject['written'];
		if ( $count > 0 ) {
			$retained   = true;
			$messages[] = sprintf(
				/* translators: %d: number of acknowledgement rows anonymised */
				_n(
					'Anonymised %d document acknowledgement record (user_id removed, IP address cleared; its integrity checksum was recomputed over the anonymised record and the change logged). The document, version, date, the role the person held, how it was given, any quiz answers and score, reading time and reach, and the expiry date are retained for compliance.',
					'Anonymised %d document acknowledgement records (user_id removed, IP address cleared; their integrity checksums were recomputed over the anonymised records and the change logged). The document, version, date, the role the person held, how it was given, any quiz answers and score, reading time and reach, and the expiry date are retained for compliance.',
					$count,
					'dantian-policy-management'
				),
				$count
			);
		}
		$done = count( $rows ) < self::BATCH_SIZE || 0 === $count;

		// Admin side: rows this person acknowledged on someone else's behalf.
		$actor_rows = $this->ack_rows_where( $table, 'delegated_by', $user_id );
		$actor      = $this->redact_ack_rows( $table, $actor_rows, 'actor', $user_id );
		$done       = $done && ( count( $actor_rows ) < self::BATCH_SIZE || 0 === $actor['written'] );
		if ( $actor['written'] > 0 ) {
			// OOS-04 — the rows are other people's and are kept; say what changed.
			$retained   = true;
			$messages[] = sprintf(
				/* translators: %d: number of acknowledgement rows this person gave on someone else's behalf */
				_n(
					'Anonymised %d acknowledgement record this person gave on someone else\'s behalf (their user ID and the reason they wrote removed, and on a proxy record the IP address cleared; its integrity checksum was recomputed over the anonymised record and the change logged). The acknowledgement itself belongs to the other person and is retained for compliance.',
					'Anonymised %d acknowledgement records this person gave on someone else\'s behalf (their user ID and the reason they wrote removed, and on a proxy record the IP address cleared; their integrity checksums were recomputed over the anonymised records and the change logged). The acknowledgements themselves belong to the other people and are retained for compliance.',
					$actor['written'],
					'dantian-policy-management'
				),
				$actor['written']
			);
		}

		$failed = $subject['failed'] + $actor['failed'];
		if ( $failed > 0 ) {
			$retained   = true;
			$messages[] = sprintf(
				/* translators: %d: number of acknowledgement rows that could not be anonymised */
				_n(
					'%d document acknowledgement record could not be anonymised because the database refused the change; it still names this person. Run the erasure again.',
					'%d document acknowledgement records could not be anonymised because the database refused the change; they still name this person. Run the erasure again.',
					$failed,
					'dantian-policy-management'
				),
				$failed
			);
		}

		return self::erase_result( false, $retained, $messages, $done );
	}

	/**
	 * The first batch of acknowledgement rows naming a person in one column.
	 *
	 * @param string $table   Full table name.
	 * @param string $column  'user_id' or 'delegated_by'.
	 * @param int    $user_id Person.
	 * @return array<int, array<string, mixed>>
	 */
	private function ack_rows_where( string $table, string $column, int $user_id ): array {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- GDPR erasure read on a plugin-owned custom table; identifiers via %i, values via %d.
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				'SELECT id, user_id, document_id, version, acknowledged_at, expires_at, ip_address, custom_text, role_at_ack, ack_source, content_hash_at_ack, dwell_seconds, scroll_pct, comprehension_questions, comprehension_answers, comprehension_score, delegated_by, delegation_reason, record_integrity_hash FROM %i WHERE %i = %d ORDER BY id ASC LIMIT %d',
				$table,
				$column,
				$user_id,
				self::BATCH_SIZE
			),
			ARRAY_A
		);
		$rows = is_array( $rows ) ? $rows : array();

		// D0093 — a `v4:` seal covers the title, which the SELECT above may not name
		// (below the stamp the column may not exist), so verify_integrity() and
		// reseal() would otherwise see a row without it.
		$titles = Acknowledgements::stored_titles_by_ack( array_column( $rows, 'id' ) );
		foreach ( $rows as $key => $row ) {
			$id = (int) $row['id'];
			if ( array_key_exists( $id, $titles ) ) {
				$rows[ $key ]['document_title'] = $titles[ $id ];
			}
		}
		return $rows;
	}

	/**
	 * Remove one person from acknowledgement rows and rehash each row.
	 *
	 * 'subject' rows are the person's own: user_id → 0, IP and delegation
	 * reason cleared. 'actor' rows are other people's proxy acknowledgements
	 * this person gave as an admin: delegated_by → 0, the delegation reason (the
	 * admin's own free text, PV-ORCH-01) cleared and, on proxy rows, the IP
	 * (PRIV-07: rows written before the writer stopped recording it hold the
	 * admin's address).
	 *
	 * Only a hash that verifies against the stored row is recomputed, over the
	 * redacted row (Acknowledgements::reseal()). The title stays: it is a document's name, not the person's. A row with no
	 * hash is not given one; a row whose hash already failed was
	 * altered out of band, and recomputing it would launder that, while keeping
	 * it would keep the pseudonym — so its hash is dropped and the row named in
	 * the redaction entry as unverified.
	 *
	 * F-S35-01 — a row whose write fails is not counted: the redaction entry
	 * names it under `failed_row_ids`, apart from the rows rewritten, and an
	 * entry is written only when a row was.
	 *
	 * @param string                           $table   Full table name.
	 * @param array<int, array<string, mixed>> $rows    Rows (from ack_rows_where()).
	 * @param string                           $side    'subject' | 'actor'.
	 * @param int                              $user_id The person being erased.
	 * @return array{written: int, failed: int} Rows rewritten, and rows whose write failed.
	 */
	private function redact_ack_rows( string $table, array $rows, string $side, int $user_id ): array {
		$ids        = array();
		$unverified = array();
		$failed     = array();

		foreach ( $rows as $row ) {
			$id       = (int) $row['id'];
			$old_hash = (string) $row['record_integrity_hash'];

			$set = 'subject' === $side
				? array(
					'user_id'           => 0,
					'ip_address'        => null,
					'delegation_reason' => null,
				)
				: array(
					'delegated_by'      => 0,
					'delegation_reason' => null,
				);
			if ( 'actor' === $side && 'proxy' === (string) $row['ack_source'] ) {
				$set['ip_address'] = null;
			}

			$new_hash = null;
			if ( '' !== $old_hash ) {
				// F10-05 — a seal that still matches the row as stored is
				// recomputed over the redacted row.
				if ( Acknowledgements::integrity_holds( Acknowledgements::verify_integrity( $row ) ) ) {
					$new_hash = Acknowledgements::reseal( array_merge( $row, $set ) );
				} else {
					$unverified[] = $id;
				}
			}
			$set['record_integrity_hash'] = $new_hash;

			if ( ! $this->update_row( $table, $set, $id ) ) {
				$failed[] = $id;
				continue;
			}
			$ids[] = $id;
		}

		if ( array() !== $ids ) {
			$context = array(
				'table'      => 'dpma_acknowledgements',
				'row_ids'    => $ids,
				'fields'     => 'subject' === $side ? array( 'user_id', 'ip_address', 'delegation_reason' ) : array( 'delegated_by', 'ip_address', 'delegation_reason' ),
				'reason'     => 'privacy_erasure',
				'hash_basis' => 'anonymised_row',
			);
			$unverified = array_values( array_intersect( $unverified, $ids ) );
			if ( array() !== $unverified ) {
				$context['unverified_row_ids'] = $unverified;
			}
			if ( array() !== $failed ) {
				$context['failed_row_ids'] = $failed;
			}
			Event_Log::security_event( 'ack_records_redacted', $context );
		}

		return array(
			'written' => count( $ids ),
			'failed'  => count( $failed ),
		);
	}

	/**
	 * Write a set of columns on one row. An int is written as %d, a string as
	 * %s, and a null as SQL NULL ($wpdb->update() writes `column = NULL` for a
	 * PHP null whatever its format).
	 *
	 * @param string                         $table Full table name.
	 * @param array<string, int|string|null> $set   Column => value.
	 * @param int                            $id    Row id.
	 * @return bool False when the database refused the write.
	 */
	private function update_row( string $table, array $set, int $id ): bool {
		global $wpdb;

		$formats = array();
		foreach ( $set as $value ) {
			$formats[] = is_int( $value ) ? '%d' : '%s';
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- GDPR erasure write on a plugin-owned custom table; not object-cacheable.
		return false !== $wpdb->update( $table, $set, array( 'id' => $id ), $formats, array( '%d' ) );
	}

	// -------------------------------------------------------------------
	// Event log
	// -------------------------------------------------------------------

	/**
	 * Every context key that can name a person: the ones writers use now, and
	 * the ones older rows carry (PRIV-02).
	 *
	 * @return string[]
	 */
	private static function event_identity_keys(): array {
		return array_merge( Privacy_Registry::EVENT_IDENTITY_KEYS, Privacy_Registry::EVENT_LEGACY_IDENTITY_KEYS );
	}

	/**
	 * The REGEXP that matches a context naming this person under an identity
	 * key: `"key":7,` / `"key":7}` / `"key":"7"`. Exact enough that user 7 never
	 * matches 77, and it cannot match inside a string value (its quotes are
	 * escaped in the JSON). Bound as one %s value, so the scan is one literal
	 * statement; only bare `[a-z0-9_]` keys enter it, so none carries a regex
	 * metacharacter.
	 *
	 * @param int $user_id Person.
	 * @return string
	 */
	private static function event_context_regexp( int $user_id ): string {
		$keys = array_values(
			array_filter(
				self::event_identity_keys(),
				static function ( string $key ): bool {
					return 1 === preg_match( '/^[a-z0-9_]+$/', $key );
				}
			)
		);
		return '"(' . implode( '|', $keys ) . ')":(' . $user_id . '[,}]|"' . $user_id . '")';
	}

	/**
	 * The roles this person holds in one decoded context, by the keys naming
	 * them (any depth).
	 *
	 * @param mixed $node    Decoded context node.
	 * @param int   $user_id Person.
	 * @return string[] Identity keys that name them.
	 */
	private static function context_keys_naming( $node, int $user_id ): array {
		$found = array();
		if ( ! is_array( $node ) ) {
			return $found;
		}
		foreach ( $node as $key => $value ) {
			if ( is_array( $value ) ) {
				$found = array_merge( $found, self::context_keys_naming( $value, $user_id ) );
			} elseif ( in_array( (string) $key, self::event_identity_keys(), true ) && is_numeric( $value ) && (int) $value === $user_id ) {
				$found[] = (string) $key;
			}
		}
		return $found;
	}

	/**
	 * Remove this person from a decoded context: every identity key naming them
	 * becomes 0 at any depth, and the cached name beside a changelog field
	 * (`author_name`, `approved_by_name`) is blanked. So is each free-text field
	 * the store clears with the person (a rejection's `reason`) that sits in the
	 * same entry as a key naming them (FREETEXT).
	 *
	 * @param mixed    $node    Decoded context node.
	 * @param int      $user_id Person.
	 * @param bool     $changed Set when anything changed.
	 * @param string[] $blank   Free-text keys to clear in an entry naming them.
	 * @return mixed
	 */
	private static function context_without( $node, int $user_id, bool &$changed, array $blank = array() ) {
		if ( ! is_array( $node ) ) {
			return $node;
		}
		$names_them = false;
		foreach ( $node as $key => $value ) {
			if ( is_array( $value ) ) {
				$node[ $key ] = self::context_without( $value, $user_id, $changed, $blank );
			} elseif ( in_array( (string) $key, self::event_identity_keys(), true ) && is_numeric( $value ) && (int) $value === $user_id ) {
				$node[ $key ] = 0;
				$changed      = true;
				$names_them   = true;
				if ( isset( $node[ $key . '_name' ] ) ) {
					$node[ $key . '_name' ] = '';
				}
			}
		}
		if ( $names_them ) {
			foreach ( $blank as $field ) {
				if ( isset( $node[ $field ] ) && '' !== $node[ $field ] ) {
					$node[ $field ] = '';
				}
			}
		}
		return $node;
	}

	/**
	 * Export the event-log rows that name this person: as the actor (the
	 * `user_id` column) or anywhere in the context (PRIV-02).
	 *
	 * The context itself is not exported: it holds operational detail, and other
	 * people's ids. The subject sees each event, its level, its time and the
	 * role they had in it. The free text the store declares (a rejection's
	 * reason) is exported to the person who wrote it: the row's actor, or the
	 * person who rejected the change.
	 *
	 * @param int      $user_id   Subject.
	 * @param int      $page      Page.
	 * @param string[] $free_text Context keys holding free text (the store's `free_text`).
	 * @return array{data: array, done: bool}
	 */
	private function export_event_log( int $user_id, int $page, array $free_text = array() ): array {
		global $wpdb;

		$table = $wpdb->prefix . 'dpma_event_log';
		if ( ! dpma_table_exists( $table ) ) {
			return self::export_result( array(), true );
		}

		if ( Event_Log::subject_index_ready() ) {
			// F-S38-04: the person's event ids are an index range of the subject
			// table, in event-id order (the order the scan below returns).
			$ids  = $this->event_subject_ids( $user_id, self::BATCH_SIZE, ( $page - 1 ) * self::BATCH_SIZE );
			$rows = $this->event_rows( $ids );
			$done = count( $ids ) < self::BATCH_SIZE;
		} else {
			// Until every entry is indexed (a rebuild in progress), scan the log.
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- GDPR export read on a plugin-owned custom table; not object-cacheable. Table via %i, values via %d / %s.
			$rows = (array) $wpdb->get_results( $wpdb->prepare( 'SELECT id, level, event, context, user_id, created_at FROM %i WHERE user_id = %d OR context REGEXP %s ORDER BY id ASC LIMIT %d OFFSET %d', $table, $user_id, self::event_context_regexp( $user_id ), self::BATCH_SIZE, ( $page - 1 ) * self::BATCH_SIZE ), ARRAY_A );
			$done = count( $rows ) < self::BATCH_SIZE;
		}

		$labels = array(
			'actor'    => __( 'Performed the action', 'dantian-policy-management' ),
			'subject'  => __( 'Subject of the record', 'dantian-policy-management' ),
			'approver' => __( 'Approver', 'dantian-policy-management' ),
			'rejecter' => __( 'Rejected the change', 'dantian-policy-management' ),
			'author'   => __( 'Author', 'dantian-policy-management' ),
		);
		$free_text_labels = array(
			'reason' => __( 'Reason given', 'dantian-policy-management' ),
		);

		$items = array();
		foreach ( $rows as $row ) {
			$context = json_decode( (string) $row['context'], true );
			$roles   = (int) $row['user_id'] === $user_id ? array( 'actor' ) : array();
			foreach ( self::context_keys_naming( $context, $user_id ) as $key ) {
				$roles[] = self::EVENT_ROLE_OF_KEY[ $key ];
			}
			if ( array() === $roles ) {
				continue;
			}
			$names = array();
			foreach ( array_unique( $roles ) as $role ) {
				$names[] = $labels[ $role ];
			}
			$fields = array(
				__( 'Event', 'dantian-policy-management' )       => (string) $row['event'],
				__( 'Severity', 'dantian-policy-management' )    => (string) $row['level'],
				__( 'Recorded at', 'dantian-policy-management' ) => self::utc( (string) $row['created_at'] ),
				__( 'Your role', 'dantian-policy-management' )   => implode( ', ', $names ),
			);
			// The free text is the writing of whoever made the decision.
			if ( is_array( $context ) && array() !== array_intersect( $roles, array( 'actor', 'rejecter' ) ) ) {
				foreach ( $free_text as $field ) {
					if ( isset( $context[ $field ] ) && is_scalar( $context[ $field ] ) && '' !== (string) $context[ $field ] ) {
						$fields[ $free_text_labels[ $field ] ?? $field ] = (string) $context[ $field ];
					}
				}
			}
			$items[] = self::item(
				'dpma-event-log',
				__( 'Dantian Policy Management Event Log', 'dantian-policy-management' ),
				'dpma-event-' . (int) $row['id'],
				$fields
			);
		}
		return self::export_result( $items, $done );
	}

	/**
	 * One page of the event ids naming this person, from the subject index
	 * (F-S38-04), in event-id order.
	 *
	 * Paged by WordPress's `$page` (the exporter carries nothing else), so the
	 * offset is within this person's index range only.
	 *
	 * @param int $user_id Person.
	 * @param int $limit   Page size.
	 * @param int $offset  Rows to skip.
	 * @return int[]
	 */
	private function event_subject_ids( int $user_id, int $limit, int $offset ): array {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- GDPR export/erasure read of the plugin-owned subject index; table via %i, values via %s / %d.
		$ids = (array) $wpdb->get_col( $wpdb->prepare( 'SELECT event_id FROM %i WHERE subject_type = %s AND subject_key = %s ORDER BY event_id ASC LIMIT %d OFFSET %d', $wpdb->prefix . Event_Log::SUBJECTS_TABLE_SUFFIX, Event_Log::SUBJECT_TYPE_USER, (string) $user_id, $limit, $offset ) );

		return array_map( 'intval', $ids );
	}

	/**
	 * The event-log rows with these ids, in id order. An id whose entry has
	 * gone has no row. Every caller reads a subset of these columns.
	 *
	 * @param int[] $ids Event ids.
	 * @return array<int, array<string, mixed>>
	 */
	private function event_rows( array $ids ): array {
		global $wpdb;

		if ( array() === $ids ) {
			return array();
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- GDPR export/erasure read on a plugin-owned custom table by primary key; table via %i, ids via %d.
		return (array) $wpdb->get_results( $wpdb->prepare( 'SELECT id, level, event, context, user_id, created_at FROM %i WHERE id IN (' . implode( ', ', array_fill( 0, count( $ids ), '%d' ) ) . ') ORDER BY id ASC', array_merge( array( $wpdb->prefix . 'dpma_event_log' ), $ids ) ), ARRAY_A );
	}

	/**
	 * Delete this person's subject-index rows: those for the given event ids,
	 * or all of them (null). No-op when the index table does not exist.
	 *
	 * @param int        $user_id Person.
	 * @param int[]|null $ids     Event ids, or null for every row.
	 * @return int Rows deleted.
	 */
	private function delete_event_subjects( int $user_id, ?array $ids = null ): int {
		global $wpdb;

		$table = $wpdb->prefix . Event_Log::SUBJECTS_TABLE_SUFFIX;
		if ( array() === $ids || ! dpma_table_exists( $table ) ) {
			return 0;
		}

		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- GDPR erasure on the plugin-owned subject index; table via %i, values via %s / %d.
		if ( null === $ids ) {
			$deleted = $wpdb->query( $wpdb->prepare( 'DELETE FROM %i WHERE subject_type = %s AND subject_key = %s', $table, Event_Log::SUBJECT_TYPE_USER, (string) $user_id ) );
		} else {
			$deleted = $wpdb->query( $wpdb->prepare( 'DELETE FROM %i WHERE subject_type = %s AND subject_key = %s AND event_id IN (' . implode( ', ', array_fill( 0, count( $ids ), '%d' ) ) . ')', array_merge( array( $table, Event_Log::SUBJECT_TYPE_USER, (string) $user_id ), $ids ) ) );
		}
		// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching

		return (int) $deleted;
	}

	/**
	 * Anonymise this person in the event log: the actor column, and every
	 * identity key in the context JSON, nested ones included (PRIV-02), with
	 * the free text the store clears beside a key naming them (a rejection's
	 * reason, PV-F-S27-01).
	 *
	 * The rows are kept — they are the audit trail of governance events.
	 * Once the subject index is complete (F-S38-04) each call takes the first
	 * batch of the person's indexed event ids and deletes those index rows as
	 * it rewrites the entries, so the next call takes the next batch. Before
	 * that, rewritten rows stop matching the context scan, so each call takes
	 * the first batch again; a batch that changes nothing ends the run, and
	 * every index row naming the person is deleted. An entry that cannot be
	 * rewritten keeps naming them, so the index is not trusted again until the
	 * backfill has rerun (Event_Log::invalidate_subject_index()).
	 *
	 * @param int      $user_id Subject.
	 * @param int      $page    Page (each call takes the next remaining batch).
	 * @param string[] $blank   Context keys holding free text to clear (the store's `free_text` => 'blank').
	 * @return array{items_removed: bool, items_retained: bool, messages: array, done: bool}
	 */
	private function erase_event_log( int $user_id, int $page, array $blank = array() ): array {
		global $wpdb;

		unset( $page );
		$table = $wpdb->prefix . 'dpma_event_log';
		if ( ! dpma_table_exists( $table ) ) {
			return self::erase_result( false, false, array(), true );
		}

		$indexed = Event_Log::subject_index_ready();

		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- GDPR erasure on a plugin-owned custom table; not object-cacheable. Table via %i, values via %d / %s.
		$actor_rows = (int) $wpdb->query( $wpdb->prepare( 'UPDATE %i SET user_id = 0 WHERE user_id = %d', $table, $user_id ) );

		if ( $indexed ) {
			$ids  = $this->event_subject_ids( $user_id, self::BATCH_SIZE, 0 );
			$rows = $this->event_rows( $ids );
		} else {
			$rows = (array) $wpdb->get_results( $wpdb->prepare( 'SELECT id, context FROM %i WHERE context REGEXP %s ORDER BY id ASC LIMIT %d', $table, self::event_context_regexp( $user_id ), self::BATCH_SIZE ), ARRAY_A );
		}

		$rewritten = 0;
		$failed    = array();
		foreach ( $rows as $row ) {
			$changed = false;
			$context = self::context_without( json_decode( (string) $row['context'], true ), $user_id, $changed, $blank );
			if ( $changed ) {
				if ( false === $wpdb->update( $table, array( 'context' => wp_json_encode( $context ) ), array( 'id' => (int) $row['id'] ), array( '%s' ), array( '%d' ) ) ) {
					$failed[] = (int) $row['id'];
					continue;
				}
				++$rewritten;
			}
		}
		// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching

		if ( array() !== $failed ) {
			// The entry still names them: the index must find it again.
			Event_Log::invalidate_subject_index( (int) min( $failed ) );
		}

		if ( $indexed ) {
			// Every id taken this call, entry gone or rewritten, leaves the
			// index; an entry that could not be rewritten keeps its row.
			$consumed = array_values( array_diff( $ids, $failed ) );
			$this->delete_event_subjects( $user_id, $consumed );
			$done = count( $ids ) < self::BATCH_SIZE || array() === $consumed;
		} else {
			$done = count( $rows ) < self::BATCH_SIZE || 0 === $rewritten;
			if ( $done ) {
				// Index rows written meanwhile (new entries, or a backfill under
				// way) name a person the log no longer does.
				$this->delete_event_subjects( $user_id );
			}
		}

		// Anonymised rows are kept (the audit trail), so they are reported as
		// retained, in the same words as the other anonymising stores.
		$anonymised = $actor_rows + $rewritten;

		return self::erase_result(
			false,
			$anonymised > 0,
			$anonymised > 0 ? array( $this->anonymised_message( 'event_log', $anonymised ) ) : array(),
			$done
		);
	}

	/**
	 * Delete the subject-index rows naming this person (F-S38-04): the user IDs
	 * the index keeps as keys. The event-log eraser, which runs first
	 * (Privacy_Registry::STORES order), has already taken every row it
	 * rewrote; this removes what is left, such as a row whose entry the
	 * retention prune deleted first. A row kept for an entry that could not
	 * be rewritten goes too: that failure stopped the index being trusted,
	 * and the backfill indexes the entry again from what it still holds.
	 *
	 * @param int $user_id Subject.
	 * @return array{items_removed: bool, items_retained: bool, messages: array, done: bool}
	 */
	private function erase_event_log_subjects( int $user_id ): array {
		$count = $this->delete_event_subjects( $user_id );
		return self::erase_result( $count > 0, false, $count > 0 ? array( $this->deleted_message( 'event_log_subjects', $count ) ) : array(), true );
	}

	// -------------------------------------------------------------------
	// User meta
	// -------------------------------------------------------------------

	/**
	 * A user-meta store's stored value for a person, for the export.
	 *
	 * @param array<string, mixed> $store   Store.
	 * @param int                  $user_id Subject.
	 * @return mixed The stored value.
	 */
	private function user_meta_value( array $store, int $user_id ) {
		return get_user_meta( $user_id, Privacy_Registry::user_meta_key( $store ), true );
	}

	/**
	 * Format a user-meta store value as export items.
	 *
	 * @param string $id    Store id.
	 * @param mixed  $value Stored value.
	 * @return array<int, array>
	 */
	private function format_user_meta( string $id, $value ): array {
		$group = __( 'Dantian Policy Management Preferences', 'dantian-policy-management' );

		switch ( $id ) {
			case 'bookmarks':
				if ( ! is_array( $value ) || array() === $value ) {
					return array();
				}
				// post_label() names each document for the subject: load the
				// distinct bookmarked documents and their gate in one go.
				$this->prime_titles( $value );
				$titles = array();
				foreach ( $value as $doc_id ) {
					$titles[] = null === get_post( (int) $doc_id )
						/* translators: %d: ID of a bookmarked document that has since been deleted. */
						? sprintf( __( 'Deleted document (ID %d)', 'dantian-policy-management' ), (int) $doc_id )
						: $this->post_label( (int) $doc_id );
				}
				return array( self::item( 'dpma-user-preferences', $group, 'dpma-bookmarks', array( __( 'Bookmarked Documents', 'dantian-policy-management' ) => implode( ', ', $titles ) ) ) );
			case 'saved_searches':
				if ( ! is_array( $value ) || array() === $value ) {
					return array();
				}
				$labels = array();
				foreach ( $value as $entry ) {
					if ( ! is_array( $entry ) || ! isset( $entry['query'] ) ) {
						continue;
					}
					// PV-F-S43-01 — the time each search was saved is stored with it, so it is
					// part of what the person is shown. An entry from before it was stored
					// has none, and gets none invented.
					$saved_at = is_string( $entry['saved_at'] ?? null ) ? $entry['saved_at'] : '';
					$labels[] = '' === $saved_at
						? (string) $entry['query']
						/* translators: 1: a saved search query, 2: the date and time it was saved, in UTC. */
						: sprintf( __( '%1$s (saved %2$s)', 'dantian-policy-management' ), (string) $entry['query'], self::utc( $saved_at ) );
				}
				return array( self::item( 'dpma-user-preferences', $group, 'dpma-saved-searches', array( __( 'Saved Searches', 'dantian-policy-management' ) => implode( ', ', $labels ) ) ) );
			case 'reminder_optout':
				// PRIVF-07 — a decision the subject made about their own email.
				if ( '' === (string) $value ) {
					return array();
				}
				return array(
					self::item(
						'dpma-user-preferences',
						$group,
						'dpma-reminder-optout',
						array( __( 'Acknowledgement reminder emails', 'dantian-policy-management' ) => __( 'You have opted out of repeat acknowledgement reminder emails. The initial request is still sent, and acknowledgement is still required.', 'dantian-policy-management' ) )
					),
				);
			default:
				return array();
		}
	}

	/**
	 * The document a prefix-keyed user-meta entry names, or null if it exports nothing.
	 *
	 * The single source for both the export loop (to prime the documents) and the
	 * formatter (to name them), so the two cannot disagree about which ids are read.
	 *
	 * @param string $id    Store id.
	 * @param string $tail  The key after the prefix.
	 * @param mixed  $value Stored value.
	 * @return int|null Document id, or null when the entry is not exported.
	 */
	private static function prefixed_meta_document_id( string $id, string $tail, $value ): ?int {
		if ( 'compq_attempts' !== $id || ! is_array( $value ) ) {
			return null;
		}
		return (int) $tail;
	}

	/**
	 * Format one prefix-keyed user-meta entry as export items.
	 *
	 * @param string $id    Store id.
	 * @param string $tail  The key after the prefix.
	 * @param mixed  $value Stored value.
	 * @return array<int, array>
	 */
	private function format_user_meta_prefixed( string $id, string $tail, $value ): array {
		$document_id = self::prefixed_meta_document_id( $id, $tail, $value );
		if ( null === $document_id ) {
			return array();
		}
		return array(
			self::item(
				'dpma-comprehension-attempts',
				__( 'Comprehension Quiz Attempts', 'dantian-policy-management' ),
				'dpma-compq-' . $document_id,
				array(
					__( 'Document', 'dantian-policy-management' )                     => $this->post_label( $document_id ),
					__( 'Failed attempts', 'dantian-policy-management' )              => (string) (int) ( $value['count'] ?? 0 ),
					__( 'Attempt record expires (UTC)', 'dantian-policy-management' ) => gmdate( 'Y-m-d H:i:s', (int) ( $value['expires'] ?? 0 ) ),
				)
			),
		);
	}

	/**
	 * Erase a subject's comprehension-quiz attempt records (PRIV-03).
	 *
	 * Through Comprehension::clear_attempts(), which owns both halves of the
	 * record: the user meta and the fast-path transient. Deleting only the meta
	 * would leave the transient still counting the attempts against the person.
	 *
	 * @param string               $id      Store id.
	 * @param array<string, mixed> $store   Store.
	 * @param int                  $user_id Subject.
	 * @return array{items_removed: bool, items_retained: bool, messages: array, done: bool}
	 */
	private function erase_compq_attempts( string $id, array $store, int $user_id ): array {
		$count  = 0;
		$failed = 0;
		foreach ( $this->user_meta_keys_with_prefix( $user_id, (string) $store['key'] ) as $meta_key ) {
			// Only a record that is gone counts as deleted (as erase_user_meta_prefix() does).
			if ( Comprehension::clear_attempts( $user_id, (int) substr( $meta_key, strlen( (string) $store['key'] ) ) ) ) {
				++$count;
			} else {
				++$failed;
			}
		}

		$messages = $count > 0 ? array( $this->deleted_message( $id, $count ) ) : array();
		if ( $failed > 0 ) {
			$messages[] = sprintf(
				/* translators: %d: number of comprehension quiz attempt records */
				_n( '%d comprehension attempt record could not be deleted.', '%d comprehension attempt records could not be deleted.', $failed, 'dantian-policy-management' ),
				$failed
			);
		}
		return self::erase_result( $count > 0, $failed > 0, $messages, true );
	}

	/**
	 * Delete the copy of this person's suggestion held on a document while an
	 * editor applies it (PRIV-15).
	 *
	 * The copy carries no user ID: it is matched to the person through their
	 * own suggestion rows, which is why this store erases before the suggestion
	 * rows are deleted. PV-F-S13-01 — matched by the suggestion ID stored with
	 * the copy, so another person's suggestion with the same text keeps its
	 * copy (Edit_Suggestions::staged_copy_is()).
	 *
	 * S53-02 — the walk starts from the rare copies, not the person's history. A
	 * post holding only the stored ID is a copy too: staged_copy_is() answers from
	 * the ID alone. Paged by post ID, so a deletion never moves the next page.
	 *
	 * @param string               $id      Store id.
	 * @param array<string, mixed> $store   Store.
	 * @param int                  $user_id Subject.
	 * @return array{items_removed: bool, items_retained: bool, messages: array, done: bool}
	 */
	private function erase_pending_suggestion( string $id, array $store, int $user_id ): array {
		global $wpdb;

		$count  = 0;
		$cursor = 0;
		do {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- GDPR erasure walk over every post carrying a staged copy, any status; identifiers via %i, values via %s / %d.
			$documents = array_map( 'intval', (array) $wpdb->get_col( $wpdb->prepare( 'SELECT DISTINCT post_id FROM %i WHERE meta_key IN (%s, %s) AND post_id > %d ORDER BY post_id ASC LIMIT %d', $wpdb->postmeta, (string) $store['key'], Privacy_Registry::META_PENDING_SUGGESTION_ID, $cursor, self::BATCH_SIZE ) ) );
			$fetched   = count( $documents );
			$cursor    = array() === $documents ? $cursor : (int) end( $documents );

			foreach ( $this->documents_staging_subjects_copy( $documents, $user_id ) as $document_id ) {
				delete_post_meta( $document_id, (string) $store['key'] );
				foreach ( (array) ( $store['related_keys'] ?? array() ) as $related ) {
					delete_post_meta( $document_id, (string) $related );
				}
				++$count;
			}
		} while ( self::BATCH_SIZE === $fetched );

		return self::erase_result( $count > 0, false, $count > 0 ? array( $this->deleted_message( $id, $count ) ) : array(), true );
	}

	/**
	 * Delete the apply record an editor left on a document (F-S46-09).
	 *
	 * The record names the reviewer (`user_id`) and carries their changelog entry
	 * and review note, so it is matched on that ID. A lapsed record the daily sweep
	 * has not reached is personal data too, and goes with the rest. The walk reads
	 * every page before it deletes, so a deletion never moves the next page.
	 *
	 * @param string               $id      Store id.
	 * @param array<string, mixed> $store   Store.
	 * @param int                  $user_id Subject.
	 * @return array{items_removed: bool, items_retained: bool, messages: array, done: bool}
	 */
	private function erase_pending_apply( string $id, array $store, int $user_id ): array {
		$named = array();
		$page  = 1;
		do {
			$documents = $this->post_ids_with_meta( (string) $store['key'], $page );
			$fetched   = count( $documents );
			foreach ( $this->post_meta_values( (string) $store['key'], $documents ) as $document_id => $record ) {
				if ( is_array( $record ) && (int) ( $record['user_id'] ?? 0 ) === $user_id ) {
					$named[] = (int) $document_id;
				}
			}
			++$page;
		} while ( self::BATCH_SIZE === $fetched );

		foreach ( $named as $document_id ) {
			Edit_Suggestions::clear_staged_apply_record( $document_id );
		}

		return self::erase_result( array() !== $named, false, array() !== $named ? array( $this->deleted_message( $id, count( $named ) ) ) : array(), true );
	}

	/**
	 * Which of these documents hold a staged copy of the subject's suggestion.
	 *
	 * @param int[] $documents Documents carrying a staged copy.
	 * @param int   $user_id   Subject.
	 * @return int[]
	 */
	private function documents_staging_subjects_copy( array $documents, int $user_id ): array {
		$by_id = array();
		foreach ( $this->post_meta_values( Privacy_Registry::META_PENDING_SUGGESTION_ID, $documents ) as $document_id => $staged_id ) {
			if ( (int) $staged_id > 0 ) {
				$by_id[ $document_id ] = (int) $staged_id;
			}
		}

		return $this->staged_by_suggestion_id( $by_id, $user_id );
	}

	/**
	 * The documents whose stored suggestion ID is the subject's row for that
	 * document: a row matches on its own document only.
	 *
	 * @param array<int, int> $staged  Document => stored suggestion ID.
	 * @param int             $user_id Subject.
	 * @return int[]
	 */
	private function staged_by_suggestion_id( array $staged, int $user_id ): array {
		global $wpdb;

		if ( array() === $staged ) {
			return array();
		}

		$ids  = array_values( array_unique( $staged ) );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- GDPR walk over a plugin-owned custom table; not object-cacheable. Identifiers via %i, values via %d.
		$rows = (array) $wpdb->get_results( $wpdb->prepare( 'SELECT id, document_id FROM %i WHERE user_id = %d AND id IN (' . implode( ', ', array_fill( 0, count( $ids ), '%d' ) ) . ')', array_merge( array( $wpdb->prefix . 'dpma_edit_suggestions', $user_id ), $ids ) ) );

		$document_of = array();
		foreach ( $rows as $row ) {
			$document_of[ (int) $row->id ] = (int) $row->document_id;
		}

		return array_keys(
			array_filter(
				$staged,
				static fn( int $suggestion_id, int $document_id ): bool => ( $document_of[ $suggestion_id ] ?? 0 ) === $document_id,
				ARRAY_FILTER_USE_BOTH
			)
		);
	}

	/**
	 * Delete a subject's prefix-keyed user meta (the keys have a dynamic tail,
	 * so they are resolved for this subject first).
	 *
	 * @param string               $id      Store id.
	 * @param array<string, mixed> $store   Store.
	 * @param int                  $user_id Subject.
	 * @return array{items_removed: bool, items_retained: bool, messages: array, done: bool}
	 */
	private function erase_user_meta_prefix( string $id, array $store, int $user_id ): array {
		$count = 0;
		foreach ( $this->user_meta_keys_with_prefix( $user_id, (string) $store['key'] ) as $meta_key ) {
			if ( delete_user_meta( $user_id, $meta_key ) ) {
				++$count;
			}
		}
		return self::erase_result( $count > 0, false, $count > 0 ? array( $this->deleted_message( $id, $count ) ) : array(), true );
	}

	/**
	 * A subject's user-meta keys beginning with a prefix.
	 *
	 * F-S35-05 — read from the user-meta cache: get_user_meta() with no key
	 * returns every key the user has, loaded by update_meta_cache() in one
	 * query (or served by a persistent object cache), and the callers then read
	 * or delete each key from that same cache. The match is case-sensitive,
	 * where the former `LIKE` under the default collation was not; every key
	 * the plugin writes under these prefixes is lowercase, so the key set is
	 * the same.
	 *
	 * @param int    $user_id Subject.
	 * @param string $prefix  Key prefix.
	 * @return string[]
	 */
	private function user_meta_keys_with_prefix( int $user_id, string $prefix ): array {
		$all = get_user_meta( $user_id );
		if ( ! is_array( $all ) ) {
			return array();
		}
		return array_values(
			array_filter(
				array_map( 'strval', array_keys( $all ) ),
				static fn( string $key ): bool => str_starts_with( $key, $prefix )
			)
		);
	}

	// -------------------------------------------------------------------
	// Post meta
	// -------------------------------------------------------------------

	/**
	 * One page of the posts carrying a meta key, whatever their status (trash
	 * included) or type. IDs only: no post row and no other meta is loaded,
	 * because the candidates are every post with the key, not the subject's.
	 *
	 * @param string $meta_key Meta key.
	 * @param int    $page     Page.
	 * @return int[]
	 */
	private function post_ids_with_meta( string $meta_key, int $page ): array {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- GDPR walk over every post carrying a plugin meta key, in every post type (revisions included) and every status: WP_Query would need every type named and a meta_key clause of its own. Ids only, paged by BATCH_SIZE, read once per page.
		$ids = $wpdb->get_col(
			$wpdb->prepare(
				'SELECT DISTINCT post_id FROM %i WHERE meta_key = %s ORDER BY post_id ASC LIMIT %d OFFSET %d',
				$wpdb->postmeta,
				$meta_key,
				self::BATCH_SIZE,
				( $page - 1 ) * self::BATCH_SIZE
			)
		);

		return array_map( 'intval', (array) $ids );
	}

	/**
	 * What get_post_meta( $id, $key, true ) answers for each post, from one read
	 * of that key alone.
	 *
	 * Core loads every meta row of a post to serve one key, changelog blobs
	 * included. The lowest meta_id is the row a single read returns; a post whose
	 * row has gone since the IDs were read answers '', as a single read does, and
	 * stays in the list, so a caller's count of the page is the page's.
	 *
	 * @param string $meta_key Meta key.
	 * @param int[]  $post_ids Post IDs.
	 * @return array<int, mixed> Post ID => value, in the order given.
	 */
	private function post_meta_values( string $meta_key, array $post_ids ): array {
		global $wpdb;

		if ( array() === $post_ids ) {
			return array();
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- GDPR walk reads one narrow column set for a page of ids; core has no such read, and the full-row prime is what this replaces. Identifiers via %i, values via placeholders.
		$rows = (array) $wpdb->get_results(
			$wpdb->prepare(
				'SELECT post_id, meta_value FROM %i WHERE meta_key = %s AND post_id IN (' . implode( ', ', array_fill( 0, count( $post_ids ), '%d' ) ) . ') ORDER BY meta_id ASC',
				array_merge( array( $wpdb->postmeta, $meta_key ), $post_ids )
			)
		);

		$first = array();
		foreach ( $rows as $row ) {
			$post_id = (int) $row->post_id;
			if ( ! array_key_exists( $post_id, $first ) ) {
				$first[ $post_id ] = maybe_unserialize( $row->meta_value );
			}
		}

		$values = array();
		foreach ( $post_ids as $post_id ) {
			$values[ $post_id ] = $first[ $post_id ] ?? '';
		}
		return $values;
	}

	/**
	 * One page of a key's values, keyed by post (S53-01).
	 *
	 * @param string $meta_key Meta key.
	 * @param int    $page     Page.
	 * @return array<int, mixed> Post ID => what a single read answers.
	 */
	private function post_meta_page( string $meta_key, int $page ): array {
		return $this->post_meta_values( $meta_key, $this->post_ids_with_meta( $meta_key, $page ) );
	}

	/**
	 * Normalise a stored post-meta value to a list of entries.
	 *
	 * @param mixed  $stored Stored value.
	 * @param string $shape  'list' | 'single'.
	 * @return array<int|string, mixed>
	 */
	private static function entries( $stored, string $shape ): array {
		if ( ! is_array( $stored ) ) {
			return array();
		}
		return 'single' === $shape ? array( $stored ) : $stored;
	}

	/**
	 * Which identity fields of an entry name this subject.
	 *
	 * A field may be a dotted path into a nested array ('entry.author'); the
	 * paths that matched are returned. Only numeric ids count.
	 *
	 * @param array<string, mixed> $entry   Entry.
	 * @param string[]             $fields  Identity fields.
	 * @param int                  $user_id Subject.
	 * @return string[]
	 */
	private static function matched_fields( array $entry, array $fields, int $user_id ): array {
		$out = array();
		foreach ( $fields as $field ) {
			$value = self::path_get( $entry, (string) $field );
			if ( is_numeric( $value ) && (int) $value === $user_id ) {
				$out[] = (string) $field;
			}
		}
		return $out;
	}

	/**
	 * Read a dotted path from an array (null when absent).
	 *
	 * @param array<string, mixed> $data Array.
	 * @param string               $path Dotted path.
	 * @return mixed
	 */
	private static function path_get( array $data, string $path ) {
		foreach ( explode( '.', $path ) as $segment ) {
			if ( ! is_array( $data ) || ! array_key_exists( $segment, $data ) ) {
				return null;
			}
			$data = $data[ $segment ];
		}
		return $data;
	}

	/**
	 * Write a dotted path into an array.
	 *
	 * @param array<string, mixed> $data  Array.
	 * @param string               $path  Dotted path (must exist).
	 * @param mixed                $value Value.
	 * @return array<string, mixed>
	 */
	private static function path_set( array $data, string $path, $value ): array {
		$segments = explode( '.', $path );
		$head     = array_shift( $segments );
		if ( array() === $segments ) {
			$data[ $head ] = $value;
		} elseif ( is_array( $data[ $head ] ?? null ) ) {
			$data[ $head ] = self::path_set( $data[ $head ], implode( '.', $segments ), $value );
		}
		return $data;
	}

	/**
	 * Export a post-meta store.
	 *
	 * @param string               $id      Store id.
	 * @param array<string, mixed> $store   Store.
	 * @param int                  $user_id Subject.
	 * @param int                  $page    Page.
	 * @return array{data: array, done: bool}
	 */
	private function export_post_meta( string $id, array $store, int $user_id, int $page ): array {
		$values  = $this->post_meta_page( (string) $store['key'], $page );
		$shape   = (string) ( $store['subject']['shape'] ?? 'list' );
		$matches = array();

		foreach ( $values as $post_id => $stored ) {
			if ( 'id_list' === $shape ) {
				if ( is_array( $stored ) && in_array( $user_id, array_map( 'absint', $stored ), true ) ) {
					$matches[] = array( $post_id, 0, array(), array() );
				}
				continue;
			}

			foreach ( self::entries( $stored, $shape ) as $idx => $entry ) {
				if ( ! is_array( $entry ) ) {
					continue;
				}
				$matched = self::matched_fields( $entry, (array) $store['subject']['fields'], $user_id );
				if ( array() !== $matched ) {
					$matches[] = array( $post_id, $idx, $entry, $matched );
				}
			}
		}

		// Only a post the export names needs its row and its title gate.
		$this->prime_titles( array_column( $matches, 0 ) );

		$items = array();
		foreach ( $matches as list( $post_id, $idx, $entry, $matched ) ) {
			$items[] = $this->format_post_meta_entry( $id, $post_id, $idx, $entry, $matched );
		}

		return self::export_result( $items, count( $values ) < self::BATCH_SIZE );
	}

	/**
	 * Erase a post-meta store: the subject's ids in each entry go to 0 and the
	 * entry's cached display names are blanked; the entry itself is kept.
	 *
	 * @param string               $id      Store id.
	 * @param array<string, mixed> $store   Store.
	 * @param int                  $user_id Subject.
	 * @param int                  $page    Page.
	 * @return array{items_removed: bool, items_retained: bool, messages: array, done: bool}
	 */
	private function erase_post_meta( string $id, array $store, int $user_id, int $page ): array {
		$key    = (string) $store['key'];
		$shape  = (string) ( $store['subject']['shape'] ?? 'list' );
		$fields = (array) ( $store['subject']['fields'] ?? array() );
		$names  = (array) ( $store['subject']['names'] ?? array() );
		$blank  = self::free_text_to_blank( $store );
		$values = $this->post_meta_page( $key, $page );
		$count  = 0;

		foreach ( $values as $post_id => $stored ) {
			$entries = self::entries( $stored, $shape );
			$changed = false;

			foreach ( $entries as $idx => $entry ) {
				if ( ! is_array( $entry ) ) {
					continue;
				}
				// PRIV-13 — scoped to the ENTRY and the matched FIELD. A per-post
				// flag blanked the cached names of every later entry on the
				// document, and of the other person named on the same entry (the
				// approver of the subject's change).
				$matched = self::matched_fields( $entry, $fields, $user_id );
				foreach ( $matched as $field ) {
					$entries[ $idx ] = self::path_set( $entries[ $idx ], $field, 0 );
					// Its cached display name would otherwise outlive the id.
					foreach ( (array) ( $names[ $field ] ?? array() ) as $name_field ) {
						if ( isset( $entries[ $idx ][ $name_field ] ) ) {
							$entries[ $idx ][ $name_field ] = '';
						}
					}
					++$count;
				}
				if ( array() === $matched ) {
					continue;
				}
				$changed = true;
				// Free text the store declares personal goes with the entry.
				foreach ( $blank as $blank_field ) {
					if ( isset( $entries[ $idx ][ $blank_field ] ) ) {
						$entries[ $idx ][ $blank_field ] = '';
					}
				}
			}

			if ( $changed ) {
				$erased = 'single' === $shape ? $entries[0] : $entries;
				// RA-PRIV-S1-01 — the scheduled-version payload is sealed (D-01)
				// over the people it names: re-seal it, or its go-live reads the
				// anonymised payload as tampered and strips the author's HTML.
				if ( Privacy_Registry::META_PENDING_VERSION_SCHEDULED === $key && is_array( $stored ) && is_array( $erased ) ) {
					$erased = Versioning::reseal_after_erasure( (int) $post_id, $stored, $erased );
				}
				// update_post_meta() unslashes its value: slash it, or every
				// backslash in a description is lost.
				update_post_meta( $post_id, $key, wp_slash( $erased ) );
			}
		}

		return self::erase_result(
			false,
			$count > 0,
			$count > 0 ? array( $this->anonymised_message( $id, $count ) ) : array(),
			count( $values ) < self::BATCH_SIZE
		);
	}

	/**
	 * Format one matched post-meta entry as an export item.
	 *
	 * @param string               $id      Store id.
	 * @param int                  $post_id Post.
	 * @param int|string           $idx     Entry index.
	 * @param array<string, mixed> $entry   Entry.
	 * @param string[]             $matched Fields naming the subject.
	 * @return array{group_id: string, group_label: string, item_id: string, data: array}
	 */
	private function format_post_meta_entry( string $id, int $post_id, $idx, array $entry, array $matched ): array {
		$roles = array();
		foreach ( $matched as $field ) {
			$roles[] = 'approved_by' === substr( $field, -11 ) ? __( 'Approver', 'dantian-policy-management' ) : __( 'Editor', 'dantian-policy-management' );
		}

		switch ( $id ) {
			case 'changelog':
				return self::item(
					'dpma-version-history',
					__( 'Document Version History', 'dantian-policy-management' ),
					'dpma-changelog-' . $post_id . '-' . (int) $idx,
					array(
						__( 'Document', 'dantian-policy-management' )                  => $this->post_label( $post_id ),
						__( 'Version', 'dantian-policy-management' )                   => (string) ( $entry['version'] ?? '' ),
						__( 'Date', 'dantian-policy-management' )                      => (string) ( $entry['date'] ?? '' ),
						__( 'Your role on this version', 'dantian-policy-management' ) => implode( ', ', array_unique( $roles ) ),
						__( 'Change description', 'dantian-policy-management' )        => (string) ( $entry['description'] ?? '' ),
					)
				);
			case 'pending_version_workflow':
				return self::item(
					'dpma-version-history',
					__( 'Document Version History', 'dantian-policy-management' ),
					'dpma-pending-' . $post_id,
					array(
						__( 'Document', 'dantian-policy-management' )                  => $this->post_label( $post_id ),
						__( 'Version', 'dantian-policy-management' )                   => (string) ( $entry['version'] ?? '' ),
						__( 'Status', 'dantian-policy-management' )                    => __( 'Awaiting approval', 'dantian-policy-management' ),
						__( 'Your role on this version', 'dantian-policy-management' ) => implode( ', ', array_unique( $roles ) ),
						__( 'Change description', 'dantian-policy-management' )        => (string) ( $entry['description'] ?? '' ),
					)
				);
			case 'pending_version_scheduled':
				return self::item(
					'dpma-version-history',
					__( 'Document Version History', 'dantian-policy-management' ),
					'dpma-scheduled-' . $post_id,
					array(
						__( 'Document', 'dantian-policy-management' )                  => $this->post_label( $post_id ),
						__( 'Takes effect', 'dantian-policy-management' )              => (string) ( $entry['effective_from'] ?? '' ),
						__( 'Your role on this version', 'dantian-policy-management' ) => implode( ', ', array_unique( $roles ) ),
						__( 'Change description', 'dantian-policy-management' )        => (string) ( $entry['entry']['description'] ?? '' ),
					)
				);
			case 'review_outcome':
				return self::item(
					'dpma-version-history',
					__( 'Document Version History', 'dantian-policy-management' ),
					'dpma-review-outcome-' . $post_id,
					array(
						__( 'Document', 'dantian-policy-management' )   => $this->post_label( $post_id ),
						__( 'Version', 'dantian-policy-management' )    => (string) ( $entry['version'] ?? '' ),
						__( 'Decision', 'dantian-policy-management' )   => (string) ( $entry['outcome'] ?? '' ),
						__( 'Your role', 'dantian-policy-management' )  => in_array( 'by', $matched, true ) ? __( 'Decided by you', 'dantian-policy-management' ) : __( 'Your change', 'dantian-policy-management' ),
						__( 'Reason', 'dantian-policy-management' )     => (string) ( $entry['reason'] ?? '' ),
						__( 'Date (UTC)', 'dantian-policy-management' ) => (string) ( $entry['date'] ?? '' ),
					)
				);
			case 'owner_attestations':
				return self::item(
					'dpma-user-preferences',
					__( 'Dantian Policy Management Preferences', 'dantian-policy-management' ),
					'dpma-owner-review-' . $post_id . '-' . md5( (string) ( $entry['attested_at'] ?? '' ) ),
					array(
						__( 'Document Reviewed', 'dantian-policy-management' ) => $this->post_label( $post_id ),
						__( 'Reviewed At', 'dantian-policy-management' )       => (string) ( $entry['attested_at'] ?? '' ),
						__( 'Note', 'dantian-policy-management' )              => (string) ( $entry['note'] ?? '' ),
					)
				);
			case 'user_list_members':
				// PRIVF-14 — exported (the subject may know which audiences name
				// them); retained on erasure (see Privacy_Registry::retain_message()).
				return self::item(
					'dpma-user-preferences',
					__( 'Dantian Policy Management Preferences', 'dantian-policy-management' ),
					'dpma-audience-list-' . $post_id,
					array( __( 'Audience list you are named on', 'dantian-policy-management' ) => $this->subject_title( $post_id ) )
				);
			default:
				return self::item( 'dpma-' . $id, Privacy_Registry::label( $id ), 'dpma-' . $id . '-' . $post_id . '-' . $idx, array( __( 'Document', 'dantian-policy-management' ) => $this->post_label( $post_id ) ) );
		}
	}

	// -------------------------------------------------------------------
	// Kept review revisions (PV-F-S40-01)
	// -------------------------------------------------------------------

	/**
	 * One page of the subject's kept review revisions.
	 *
	 * Two walks run side by side, one page each: the revisions carrying the
	 * kept-text marker, and — for revisions kept before the marker existed —
	 * the revision each document's review outcome points to. A revision counts
	 * only while its author is the subject, so an anonymised one drops out and
	 * core's ordinary revisions are never matched. Both walks page over every
	 * candidate (not only the subject's), so anonymising a match does not move
	 * the later pages. The walks hold IDs and values only: the subject's test is
	 * made on the page's IDs in SQL, so a revision they did not write is never
	 * read, and one they did comes back as the columns the store uses, without
	 * its text.
	 *
	 * @param array<string, mixed> $store   Store.
	 * @param int                  $user_id Subject.
	 * @param int                  $page    Page (1-indexed).
	 * @return array{revisions: array<int, object>, done: bool}
	 */
	private function kept_review_revisions_page( array $store, int $user_id, int $page ): array {
		$marker    = (string) $store['key'];
		$marked    = $this->post_ids_with_meta( $marker, $page );
		$outcomes  = $this->post_meta_page( Privacy_Registry::META_REVIEW_OUTCOME, $page );
		$pointed   = array();
		$revisions = array();

		foreach ( $outcomes as $post_id => $outcome ) {
			$revision_id = is_array( $outcome ) ? absint( $outcome['revision'] ?? 0 ) : 0;
			if ( $revision_id > 0 ) {
				$pointed[ $post_id ] = $revision_id;
			}
		}

		$written = $this->revisions_by( $user_id, array_merge( $marked, array_values( $pointed ) ) );

		foreach ( $marked as $revision_id ) {
			if ( isset( $written[ $revision_id ] ) ) {
				$revisions[ $revision_id ] = $written[ $revision_id ];
			}
		}

		$pointed = array_filter(
			$pointed,
			static fn( int $revision_id, int $post_id ): bool => ! isset( $revisions[ $revision_id ] )
				&& isset( $written[ $revision_id ] )
				&& (int) $written[ $revision_id ]->post_parent === $post_id,
			ARRAY_FILTER_USE_BOTH
		);

		// A marked revision is the marker walk's, on whichever page it falls.
		$markers = $this->post_meta_values( $marker, array_values( array_unique( $pointed ) ) );
		foreach ( $pointed as $revision_id ) {
			if ( '' === (string) $markers[ $revision_id ] ) {
				$revisions[ $revision_id ] = $written[ $revision_id ];
			}
		}

		return array(
			'revisions' => $revisions,
			'done'      => count( $marked ) < self::BATCH_SIZE && count( $outcomes ) < self::BATCH_SIZE,
		);
	}

	/**
	 * The revisions among these IDs written by the subject, as the columns a kept
	 * revision is judged and exported by.
	 *
	 * An exact test of the IDs given, not a filter on a walk, so an eraser may use
	 * it: the walks' pages, and so `done`, do not depend on it.
	 *
	 * @param int   $user_id Subject.
	 * @param int[] $ids     Post IDs.
	 * @return array<int, object> Revision ID => row.
	 */
	private function revisions_by( int $user_id, array $ids ): array {
		global $wpdb;

		$ids = array_values( array_unique( $ids ) );
		if ( array() === $ids ) {
			return array();
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- GDPR walk reads one narrow column set for a page of ids; core has no such read, and the full-row prime is what this replaces. Identifiers via %i, values via placeholders.
		$rows = (array) $wpdb->get_results(
			$wpdb->prepare(
				'SELECT ID, post_author, post_parent, post_type, post_title, post_date_gmt FROM %i WHERE ID IN (' . implode( ', ', array_fill( 0, count( $ids ), '%d' ) ) . ') AND post_type = %s AND post_author = %d',
				array_merge( array( $wpdb->posts ), $ids, array( 'revision', $user_id ) )
			)
		);

		$revisions = array();
		foreach ( $rows as $row ) {
			$revisions[ (int) $row->ID ] = $row;
		}
		return $revisions;
	}

	/**
	 * Export the subject's kept review revisions: which document, when, and the
	 * kept title. The text itself stays in the document's revisions.
	 *
	 * @param string               $id      Store id.
	 * @param array<string, mixed> $store   Store.
	 * @param int                  $user_id Subject.
	 * @param int                  $page    Page.
	 * @return array{data: array, done: bool}
	 */
	private function export_kept_review_revisions( string $id, array $store, int $user_id, int $page ): array {
		$found = $this->kept_review_revisions_page( $store, $user_id, $page );
		$items = array();
		$this->prime_titles( array_map( static fn( object $revision ): int => (int) $revision->post_parent, array_values( $found['revisions'] ) ) );
		foreach ( $found['revisions'] as $revision_id => $revision ) {
			$items[] = self::item(
				'dpma-version-history',
				__( 'Document Version History', 'dantian-policy-management' ),
				'dpma-kept-revision-' . $revision_id,
				array(
					__( 'Document', 'dantian-policy-management' )   => $this->post_label( (int) $revision->post_parent ),
					__( 'Record', 'dantian-policy-management' )     => Privacy_Registry::label( $id ),
					__( 'Title', 'dantian-policy-management' )      => $this->stored_title( (int) $revision->post_parent, (string) $revision->post_title ),
					__( 'Kept (UTC)', 'dantian-policy-management' ) => (string) $revision->post_date_gmt,
				)
			);
		}
		return self::export_result( $items, $found['done'] );
	}

	/**
	 * Erase the subject from their kept review revisions: the author becomes 0;
	 * the text, the marker and the review outcome's pointer stay.
	 *
	 * @param string               $id      Store id.
	 * @param array<string, mixed> $store   Store.
	 * @param int                  $user_id Subject.
	 * @param int                  $page    Page.
	 * @return array{items_removed: bool, items_retained: bool, messages: array, done: bool}
	 */
	private function erase_kept_review_revisions( string $id, array $store, int $user_id, int $page ): array {
		$found = $this->kept_review_revisions_page( $store, $user_id, $page );
		$count = 0;
		foreach ( array_keys( $found['revisions'] ) as $revision_id ) {
			if ( $this->anonymise_revision_author( (int) $revision_id ) ) {
				++$count;
			}
		}

		return self::erase_result(
			false,
			$count > 0,
			$count > 0 ? array( $this->anonymised_message( $id, $count ) ) : array(),
			$found['done']
		);
	}

	/**
	 * Set a revision's author to 0, and nothing else.
	 *
	 * Not wp_update_post(): it would restamp the revision's modified date (the
	 * date the revisions screen shows for it), run the text back through the
	 * content filters — KSES included, for an eraser without unfiltered_html,
	 * which would alter text kept exactly as written — and fire the save hooks.
	 * Core anonymises comments the same way (wp_comments_personal_data_eraser():
	 * $wpdb->update() then clean_comment_cache()).
	 *
	 * @param int $revision_id Revision.
	 * @return bool Whether the row changed.
	 */
	private function anonymise_revision_author( int $revision_id ): bool {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- GDPR erasure of one column on one revision row; wp_update_post() would rewrite the kept text and its date (see above). The post cache is cleaned below.
		$updated = $wpdb->update(
			$wpdb->posts,
			array( 'post_author' => 0 ),
			array(
				'ID'        => $revision_id,
				'post_type' => 'revision',
			),
			array( '%d' ),
			array( '%d', '%s' )
		);
		clean_post_cache( $revision_id );

		return is_int( $updated ) && $updated > 0;
	}

	// -------------------------------------------------------------------
	// Options keyed by person
	// -------------------------------------------------------------------

	/**
	 * Export the entries of a setting whose VALUES are user IDs (owner role
	 * slug => user).
	 *
	 * @param string               $id      Store id.
	 * @param array<string, mixed> $store   Store.
	 * @param int                  $user_id Subject.
	 * @return array<int, array>
	 */
	private function export_option_values( string $id, array $store, int $user_id ): array {
		$stored = get_option( (string) $store['key'], array() );
		$roles  = array();
		foreach ( is_array( $stored ) ? $stored : array() as $slug => $assigned ) {
			if ( (int) $assigned === $user_id ) {
				$roles[] = (string) $slug;
			}
		}
		if ( array() === $roles ) {
			return array();
		}
		return array(
			self::item(
				'dpma-user-preferences',
				__( 'Dantian Policy Management Preferences', 'dantian-policy-management' ),
				'dpma-' . str_replace( '_', '-', $id ),
				array( Privacy_Registry::label( $id ) => implode( ', ', $roles ) )
			),
		);
	}

	/**
	 * Export the entries of a key-parsed option that belong to this subject.
	 *
	 * @param string               $id      Store id.
	 * @param array<string, mixed> $store   Store.
	 * @param int                  $user_id Subject.
	 * @return array<int, array>
	 */
	private function export_option_entries( string $id, array $store, int $user_id ): array {
		$parser = (string) ( $store['subject']['key_parser'] ?? '' );
		$stored = get_option( (string) $store['key'], array() );
		$mine   = array();
		foreach ( is_array( $stored ) ? $stored : array() as $entry_key => $sent_at ) {
			if ( Privacy_Registry::parse_subject( $parser, (string) $entry_key ) === $user_id ) {
				$mine[ (string) $entry_key ] = $sent_at;
			}
		}

		// Each entry names its document by title, for the subject: load them and
		// their gate in one go rather than one per entry.
		$doc_ids = array();
		foreach ( array_keys( $mine ) as $entry_key ) {
			$doc_id = self::reminder_key_document_id( $id, (string) $entry_key );
			if ( $doc_id > 0 ) {
				$doc_ids[ $doc_id ] = $doc_id;
			}
		}
		$this->prime_titles( array_values( $doc_ids ) );

		$items = array();
		foreach ( $mine as $entry_key => $sent_at ) {
			$entry_key = (string) $entry_key;
			$items[]   = self::item(
				'dpma-reminder-history',
				__( 'Reminder Email History', 'dantian-policy-management' ),
				'dpma-' . str_replace( '_', '-', $id ) . '-' . md5( $entry_key ),
				array(
					__( 'Reminder', 'dantian-policy-management' )     => $this->describe_reminder_key( $id, $entry_key ),
					__( 'Sent at (UTC)', 'dantian-policy-management' ) => is_numeric( $sent_at ) ? gmdate( 'Y-m-d H:i:s', (int) $sent_at ) : '',
				)
			);
		}
		return $items;
	}

	/**
	 * The document a reminder ledger key names (0 for the compliance queue, whose
	 * keys name no document).
	 *
	 * @param string $id  Store id.
	 * @param string $key Entry key.
	 * @return int
	 */
	private static function reminder_key_document_id( string $id, string $key ): int {
		if ( 'compliance_reminder_queue' === $id ) {
			return 0;
		}
		$overdue = 0 === strpos( $key, Cron::LEDGER_KEY_OVERDUE ) || 0 === strpos( $key, Cron::LEDGER_KEY_OVERDUE_INVALIDATED );
		$parts   = explode( '_', $overdue ? substr( $key, (int) strpos( $key, '_' ) + 1 ) : $key );
		return (int) ( $parts[1] ?? 0 );
	}

	/**
	 * Words for a reminder ledger / compliance queue key.
	 *
	 * @param string $id  Store id.
	 * @param string $key Entry key.
	 * @return string
	 */
	private function describe_reminder_key( string $id, string $key ): string {
		if ( 'compliance_reminder_queue' === $id ) {
			$parts = explode( '_', $key );
			/* translators: %d: days before the annual compliance date. */
			return sprintf( __( 'Annual compliance reminder, %d days before the due date', 'dantian-policy-management' ), (int) ( $parts[2] ?? 0 ) );
		}
		$overdue = 0 === strpos( $key, Cron::LEDGER_KEY_OVERDUE ) || 0 === strpos( $key, Cron::LEDGER_KEY_OVERDUE_INVALIDATED );
		$parts   = explode( '_', $overdue ? substr( $key, (int) strpos( $key, '_' ) + 1 ) : $key );
		$label   = $this->post_label( self::reminder_key_document_id( $id, $key ) );
		return $overdue
			/* translators: 1: document, 2: days overdue. */
			? sprintf( __( 'Overdue acknowledgement reminder for %1$s (%2$d days overdue)', 'dantian-policy-management' ), $label, (int) ( $parts[2] ?? 0 ) )
			/* translators: 1: document, 2: days before expiry. */
			: sprintf( __( 'Acknowledgement reminder for %1$s (%2$d days before expiry)', 'dantian-policy-management' ), $label, (int) ( $parts[2] ?? 0 ) );
	}

	/**
	 * Remove the entries of a key-parsed option that belong to this subject.
	 *
	 * PRIVF-08 — the reminder ledger and the compliance queue are scheduling
	 * state, but their KEYS carry the person's user id.
	 *
	 * @param string               $id      Store id.
	 * @param array<string, mixed> $store   Store.
	 * @param int                  $user_id Subject.
	 * @return array{items_removed: bool, items_retained: bool, messages: array, done: bool}
	 */
	private function erase_option_entries( string $id, array $store, int $user_id ): array {
		$option = (string) $store['key'];
		$parser = (string) ( $store['subject']['key_parser'] ?? '' );

		// F-S32-01 — the cron drain and the prunes rewrite these options as whole
		// arrays, so the eraser changes them under the same mutex (Cron owns the
		// primitive). If a cron writer holds it past the wait, nothing is written and
		// the page is reported as not done: core calls the eraser again, instead of
		// this write being undone by the other writer's.
		$count = 0;
		$ran   = Cron::mutate_option_map(
			$option,
			static function ( array $stored ) use ( $parser, $user_id, &$count ): ?array {
				$kept = array();
				foreach ( $stored as $entry_key => $entry ) {
					if ( Privacy_Registry::parse_subject( $parser, (string) $entry_key ) === $user_id ) {
						continue;
					}
					$kept[ $entry_key ] = $entry;
				}

				$count = count( $stored ) - count( $kept );
				return $count > 0 ? $kept : null;
			}
		);
		if ( ! $ran ) {
			return self::erase_result( false, false, array(), false );
		}

		return self::erase_result( $count > 0, false, $count > 0 ? array( $this->deleted_message( $id, $count ) ) : array(), true );
	}

	// -------------------------------------------------------------------
	// Suggested privacy-policy text
	// -------------------------------------------------------------------

	/**
	 * Register suggested privacy policy content for this plugin.
	 *
	 * Appears on the WordPress Privacy → Policy Guide screen so site
	 * administrators can copy the relevant sections into their site privacy
	 * policy. PRIV-19 — every line is generated from Privacy_Registry: one
	 * disclosure per store, each store's real retention (the same resolver
	 * the cleanup uses, so the text cannot drift from what is deleted), and
	 * what erasure does to each, read from the store's erase mode. This
	 * section covers this plugin's stores only (Privacy_Registry::stores()).
	 * A service a distribution adds discloses itself in a section of its own.
	 */
	public function register_privacy_policy_content(): void {
		if ( ! function_exists( 'wp_add_privacy_policy_content' ) || ! self::policy_text_is_consumed() ) {
			return;
		}

		wp_add_privacy_policy_content(
			__( 'Dantian Policy Management', 'dantian-policy-management' ),
			$this->build_privacy_policy_content()
		);
	}

	/**
	 * Whether WordPress will read the suggested privacy-policy text on this request.
	 *
	 * Core consumes the registered text in two places: the Policy Guide screens,
	 * and WP_Privacy_Policy_Content::text_change_check() (admin_init priority 100,
	 * AJAX and Heartbeat included), which returns early unless a policy page is
	 * set, the current user can edit it, and the page already carries a reviewed
	 * suggestion. This mirrors those early returns exactly, so the text is never
	 * missing where core compares it (a missing text would flip core's cached
	 * "policy text changed" option on every heartbeat) and is not built on the
	 * many requests that cannot use it.
	 *
	 * @return bool
	 */
	public static function policy_text_is_consumed(): bool {
		$pagenow = isset( $GLOBALS['pagenow'] ) ? (string) $GLOBALS['pagenow'] : '';
		if ( 'options-privacy.php' === $pagenow || 'privacy-policy-guide.php' === $pagenow ) {
			return true;
		}

		$policy_page_id = (int) get_option( 'wp_page_for_privacy_policy' );
		if ( $policy_page_id <= 0 || ! current_user_can( 'edit_post', $policy_page_id ) ) {
			return false;
		}

		return array() !== (array) get_post_meta( $policy_page_id, '_wp_suggested_privacy_policy_content', false );
	}

	/**
	 * Build the suggested privacy-policy text (sanitised HTML).
	 *
	 * @return string
	 */
	public function build_privacy_policy_content(): string {
		$stores = Privacy_Registry::stores();

		$content  = '<p>' . esc_html__( 'This plugin stores data relating to knowledge base and policy governance activities. Administrators should include the following information in the site privacy policy where applicable.', 'dantian-policy-management' ) . '</p>';
		$content .= '<h3>' . esc_html__( 'What data we collect', 'dantian-policy-management' ) . '</h3>';
		$content .= '<ul>';
		foreach ( $stores as $id => $store ) {
			if ( 'egress' !== $store['kind'] ) {
				$content .= '<li>' . esc_html( Privacy_Registry::disclosure( $id ) ) . '</li>';
			}
		}
		$content .= '</ul>';

		// PRIV-24 — imported PDFs are document files, not data about a person, but
		// where they live and who can reach them belongs in the policy.
		$content .= '<h3>' . esc_html__( 'Imported files', 'dantian-policy-management' ) . '</h3>';
		$content .= '<p>' . esc_html__( 'When Tools → Import documents from ZIP cannot read the text of a PDF, the original file is stored privately with the draft document it created, in a private folder outside the site\'s web folder wherever the server allows it, otherwise in the dantian-policy-management/imports/ folder inside the site\'s uploads folder. It is not added to the media library and has no public web address: only people who can edit that document can download it. It is deleted when that document is permanently deleted, or when the plugin is uninstalled with its content removed.', 'dantian-policy-management' ) . '</p>';

		$content .= '<h3>' . esc_html__( 'Content from other websites', 'dantian-policy-management' ) . '</h3>';
		$content .= '<ul>';
		foreach ( $stores as $id => $store ) {
			if ( 'egress' === $store['kind'] ) {
				$content .= '<li>' . self::egress_item( $id, $store ) . '</li>';
			}
		}
		$content .= '</ul>';

		$content .= '<h3>' . esc_html__( 'Third parties we share data with', 'dantian-policy-management' ) . '</h3>';
		$content .= '<ul>';
		// PV-F-S32-02 — the egress stores listed above are third parties too. The
		// registry always holds them, so the sentence needs no empty case. A service
		// this plugin's distribution adds discloses itself in its own section of this
		// guide, hence the second clause.
		$content .= '<li>' . esc_html__( 'Apart from the content from other websites listed above and any service this guide names, this plugin does not send personal data to third parties.', 'dantian-policy-management' ) . '</li>';
		$content .= '</ul>';

		$content .= '<h3>' . esc_html__( 'How long we keep data', 'dantian-policy-management' ) . '</h3>';
		$content .= '<p>' . esc_html__( 'Retention periods are set under Settings → Access & Privacy → Analytics & Data Retention.', 'dantian-policy-management' ) . '</p>';
		$content .= '<ul>';
		foreach ( $stores as $id => $store ) {
			if ( 'egress' !== $store['kind'] ) {
				$content .= '<li>' . esc_html( Privacy_Registry::retention_line( $id, $store ) ) . '</li>';
			}
		}
		$content .= '</ul>';

		$content .= '<h3>' . esc_html__( 'Exporting and erasing data', 'dantian-policy-management' ) . '</h3>';
		$content .= '<p>' . esc_html__( 'This plugin integrates with the WordPress Personal Data Export and Erase tools: each kind of data listed above is exported and erased as its own step. Acknowledgement records are anonymised rather than deleted: the user identifier is replaced with 0 and the IP address is removed, so the compliance audit trail (document, version, date, the role the person held, how it was given, any quiz answers and score, reading time and reach, and the expiry date) is preserved. A role held by only one person can still point to them, so an anonymised record is not guaranteed to be unidentifiable.', 'dantian-policy-management' ) . '</p>';
		$content .= '<ul>';
		$effects = Privacy_Registry::erasure_effects( $stores );
		$labels  = static function ( array $ids ): string {
			return implode( ', ', array_map( array( Privacy_Registry::class, 'label' ), $ids ) );
		};
		if ( array() !== $effects['anonymise'] ) {
			/* translators: %s: comma-separated kinds of data. */
			$content .= '<li>' . esc_html( sprintf( __( 'Anonymised on erasure (the person\'s identifiers are removed and the record is kept for the audit trail): %s.', 'dantian-policy-management' ), $labels( $effects['anonymise'] ) ) ) . '</li>';
		}
		if ( array() !== $effects['delete'] ) {
			/* translators: %s: comma-separated kinds of data. */
			$content .= '<li>' . esc_html( sprintf( __( 'Deleted on erasure: %s.', 'dantian-policy-management' ), $labels( $effects['delete'] ) ) ) . '</li>';
		}
		foreach ( $effects['retain'] as $id ) {
			/* translators: 1: kind of data, 2: why that data is kept after an erasure request. */
			$content .= '<li>' . esc_html( sprintf( __( '%1$s — %2$s', 'dantian-policy-management' ), Privacy_Registry::label( $id ), Privacy_Registry::retain_message( (string) $stores[ $id ]['retain_why'] ) ) ) . '</li>';
		}
		// D-18 — free text a store keeps on purpose when it removes the person.
		foreach ( $effects['keep_free_text'] as $id ) {
			/* translators: %s: kind of data. */
			$content .= '<li>' . esc_html( sprintf( __( '%s — the person\'s identity is removed, but the free-text note written with each record is kept as part of the audit trail.', 'dantian-policy-management' ), Privacy_Registry::label( $id ) ) ) . '</li>';
		}
		$content .= '</ul>';

		return wp_kses_post( $content );
	}

	/**
	 * One egress store's policy line (escaped HTML): its disclosure, then, when
	 * the store reaches several services, each service's privacy policy and
	 * terms links.
	 *
	 * @param string               $id    Store id.
	 * @param array<string, mixed> $store Store.
	 * @return string
	 */
	private static function egress_item( string $id, array $store ): string {
		$html  = esc_html( Privacy_Registry::store_disclosure( $id, $store ) );
		$links = (array) ( $store['links'] ?? array() );
		// '' for an empty URL or one esc_url() rejects, so no empty anchor is printed.
		$link = static function ( string $url ): string {
			$safe = esc_url( $url );
			return '' === $safe ? '' : '<a href="' . $safe . '">' . esc_html( $url ) . '</a>';
		};
		// A store that reaches several services lists each one's policies, naming only the ones it declares.
		$services = (array) ( $links['services'] ?? array() );
		if ( array() !== $services ) {
			$html .= '<ul>';
			foreach ( $services as $service => $row ) {
				$name    = esc_html( (string) $service );
				$privacy = $link( (string) ( $row['privacy'] ?? '' ) );
				$terms   = $link( (string) ( $row['terms'] ?? '' ) );
				if ( '' !== $privacy && '' !== $terms ) {
					/* translators: 1: name of an online service, 2: link to its privacy policy, 3: link to its terms of service. */
					$line = sprintf( esc_html__( '%1$s: privacy policy %2$s · terms of service %3$s', 'dantian-policy-management' ), $name, $privacy, $terms );
				} elseif ( '' !== $privacy ) {
					/* translators: 1: name of an online service, 2: link to its privacy policy. */
					$line = sprintf( esc_html__( '%1$s: privacy policy %2$s', 'dantian-policy-management' ), $name, $privacy );
				} elseif ( '' !== $terms ) {
					/* translators: 1: name of an online service, 2: link to its terms of service. */
					$line = sprintf( esc_html__( '%1$s: terms of service %2$s', 'dantian-policy-management' ), $name, $terms );
				} else {
					$line = $name;
				}
				$html .= '<li>' . $line . '</li>';
			}
			$html .= '</ul>';
		}
		return $html;
	}
}
