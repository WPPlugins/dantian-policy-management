<?php
/**
 * One-shot "what just happened" notices that survive a redirect.
 *
 * @package Dpma
 */

namespace Dpma;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/*
 * A handler that redirects after a write used to tell the landing screen what
 * happened through a query argument (`?something_done=1`). That argument is
 * attacker-supplied text on the landing screen: anyone can send a signed-in
 * user a link that makes the screen print a success message that never
 * happened, and a reload or a bookmark repeats it.
 *
 * This class keeps the outcome on the server instead. The handler calls
 * {@see Redirect_Notice::queue()} just before it redirects to a plain URL; the
 * landing screen calls {@see Redirect_Notice::take()} once, while it renders.
 *
 * Contract:
 *
 * - **Keys, never prose.** What is stored is a short code (a `sanitize_key()`
 *   string) and optionally a small array of counts. The landing screen owns the
 *   wording and its own allow-list of codes; a code it does not recognise is
 *   printed as nothing. Do not store translated text, HTML or personal data in
 *   `$args`. One named exception: code `settings_errors` carries the core
 *   Settings API messages an admin-post handler raised (`args['errors']`, the
 *   `get_settings_errors()` shape), because they are built from the submitted
 *   data and cannot be re-derived on the landing screen. They are server-authored,
 *   hold no personal data, and the consumer re-registers them with an allow-listed
 *   type, `sanitize_key()`'d setting/code and `wp_kses_post()`'d message.
 *   A third named exception: the setup wizard's no-JS slug refusal carries `args['rejected']`, the server-authored
 *   reason per slug field, because the landing screen cannot re-derive it. It holds no personal data, and the
 *   consumer re-reads it with `sanitize_key()` and `sanitize_text_field()`, then escapes it on print.
 *   A second named exception: the suggest-an-edit no-JS refusal (CA-F-S1-07) carries the reader's OWN refused
 *   draft in `args['draft']` so the re-rendered form is not empty. It goes back only to the same user on the
 *   same screen, read once, expires in 300 s, is size-capped by the producer, and is erased with the user
 *   through the existing `redirect_notices` privacy-registry row.
 * - **Per user, per screen.** The notice lives in one user-meta row of the
 *   person who triggered the action, keyed by a screen identifier the producer
 *   and the consumer agree on (an admin page slug, an admin screen id, or any
 *   stable string such as `ack_{document id}`). A screen cannot consume another
 *   screen's notice.
 * - **Read once, by its owner.** {@see Redirect_Notice::take()} returns the
 *   notice and removes it, so a reload shows nothing. A screen with more than
 *   one consumer (Admin and the setup wizard on `dpma-settings`; Admin and the
 *   moderation page on `dpma-moderation`) has each consumer pass the codes it
 *   owns; a code outside that list is returned as null and left in place for
 *   its owner. A screen with a single consumer calls take() without a list. An entry nobody takes expires after
 *   {@see Redirect_Notice::TTL} seconds; it is dropped on that user's next write
 *   and, for a user who never comes back, by {@see Redirect_Notice::purge_expired()}
 *   in the daily registry retention sweep.
 * - **Cheap to read.** The current user's meta is already loaded with the user
 *   object, so a render that finds nothing to show costs no database query.
 *   That makes it safe to call from a front-end template.
 *
 * Privacy: the row is registered in {@see Privacy_Registry} as `redirect_notices`.
 */

/**
 * Class Redirect_Notice
 *
 * Static queue/take pair over one user-meta row. Holds no state of its own.
 */
final class Redirect_Notice {

	/**
	 * User-meta key holding `array( <screen> => array( 'code', 'args', 'expires' ) )`.
	 */
	public const META_KEY = 'dpma_redirect_notice';

	/**
	 * Seconds a queued notice stays available before it is treated as never queued.
	 */
	public const TTL = 300;

	/**
	 * Queue a notice for the current user's next visit to a screen.
	 *
	 * Replaces any notice already waiting for the same screen. Does nothing when
	 * nobody is signed in (there is no one to show it to).
	 *
	 * @param string               $screen Screen identifier the consumer passes to take().
	 * @param string               $code   Outcome code; stored through sanitize_key().
	 * @param array<string, mixed> $args   Optional small values the screen needs (counts). Never prose or personal data, except the named exceptions in the class contract (a refused suggestion's own draft text).
	 * @return void
	 */
	public static function queue( string $screen, string $code, array $args = array() ): void {
		$user_id = get_current_user_id();
		if ( $user_id <= 0 || '' === $screen ) {
			return;
		}

		$now = time();
		$all = self::live( get_user_meta( $user_id, self::META_KEY, true ), $now );

		$all[ $screen ] = array(
			'code'    => sanitize_key( $code ),
			'args'    => $args,
			'expires' => $now + self::TTL,
		);

		update_user_meta( $user_id, self::META_KEY, $all );
	}

	/**
	 * Take the current user's waiting notice for a screen, once.
	 *
	 * Returns null when there is none, when it expired, or when nobody is signed
	 * in. Removes the entry it returns (and the whole meta row when it was the
	 * last one) so the next render shows nothing.
	 *
	 * A consumer that shares its screen with another passes `$owned_codes`, the
	 * codes it renders. A live entry whose code is not in that list is not this
	 * consumer's to spend: null is returned and the row is left untouched, so the
	 * owning consumer can still take it. An empty list means "any code" (a screen
	 * with one consumer).
	 *
	 * @param string        $screen      Screen identifier the producer passed to queue().
	 * @param array<string> $owned_codes Codes the caller renders; empty to take whatever is waiting.
	 * @return array{code: string, args: array<string, mixed>}|null
	 */
	public static function take( string $screen, array $owned_codes = array() ): ?array {
		$user_id = get_current_user_id();
		if ( $user_id <= 0 ) {
			return null;
		}

		$stored = get_user_meta( $user_id, self::META_KEY, true );
		if ( ! is_array( $stored ) || ! isset( $stored[ $screen ] ) ) {
			return null;
		}

		$now   = time();
		$entry = $stored[ $screen ];

		// A live entry belonging to another consumer of this screen stays put.
		// (An expired or malformed one is nobody's, so it falls through and is
		// tidied away below.)
		if (
			array() !== $owned_codes
			&& is_array( $entry )
			&& isset( $entry['code'], $entry['expires'] )
			&& (int) $entry['expires'] >= $now
			&& ! in_array( (string) $entry['code'], $owned_codes, true )
		) {
			return null;
		}

		// Whatever happens next, this screen's entry is spent: write back the
		// still-live remainder before deciding what to return.
		$all = self::live( $stored, $now );
		unset( $all[ $screen ] );
		if ( array() === $all ) {
			delete_user_meta( $user_id, self::META_KEY );
		} else {
			update_user_meta( $user_id, self::META_KEY, $all );
		}

		if ( ! is_array( $entry ) || ! isset( $entry['code'], $entry['expires'] ) || (int) $entry['expires'] < $now ) {
			return null;
		}

		return array(
			'code' => (string) $entry['code'],
			'args' => is_array( $entry['args'] ?? null ) ? $entry['args'] : array(),
		);
	}

	/**
	 * Remove every expired entry from every user's row, and rows left empty.
	 *
	 * The queue() and take() methods only tidy the row of the user who is acting, so a person
	 * who queued a notice and never returned would keep it past {@see self::TTL}.
	 * The daily registry retention sweep calls this so the declared retention
	 * holds for everyone. Batched by meta id.
	 *
	 * @return int Number of rows changed (trimmed or deleted).
	 */
	public static function purge_expired(): int {
		global $wpdb;

		$cursor  = 0;
		$now     = time();
		$changed = 0;

		do {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Keyset batch over this plugin's own user-meta key while rows are deleted or trimmed; WP_User_Query offers only offset paging, which skips rows as they are removed.
			$rows = (array) $wpdb->get_results(
				$wpdb->prepare(
					'SELECT umeta_id, user_id, meta_value FROM %i WHERE umeta_id > %d AND meta_key = %s ORDER BY umeta_id ASC LIMIT %d',
					$wpdb->usermeta,
					$cursor,
					self::META_KEY,
					200
				)
			);

			foreach ( $rows as $row ) {
				$cursor  = (int) $row->umeta_id;
				$stored  = maybe_unserialize( $row->meta_value );
				$live    = self::live( $stored, $now );
				$user_id = (int) $row->user_id;

				if ( array() === $live ) {
					delete_user_meta( $user_id, self::META_KEY );
					++$changed;
				} elseif ( is_array( $stored ) && count( $live ) !== count( $stored ) ) {
					update_user_meta( $user_id, self::META_KEY, $live );
					++$changed;
				}
			}
			$fetched = count( $rows );
		} while ( 200 === $fetched );

		return $changed;
	}

	/**
	 * A stored meta value, minus the expired and malformed entries.
	 *
	 * @param mixed $stored Raw meta value.
	 * @param int   $now    Unix time to judge expiry against.
	 * @return array<string, array<string, mixed>>
	 */
	private static function live( $stored, int $now ): array {
		if ( ! is_array( $stored ) ) {
			return array();
		}

		$live = array();
		foreach ( $stored as $screen => $entry ) {
			if ( is_array( $entry ) && isset( $entry['code'], $entry['expires'] ) && (int) $entry['expires'] >= $now ) {
				$live[ $screen ] = $entry;
			}
		}
		return $live;
	}
}
