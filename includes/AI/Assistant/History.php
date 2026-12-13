<?php
/**
 * Past Assistant conversations of one user.
 *
 * The live conversation stays in its short-lived transient (Assistant). Every
 * time it is saved, a copy is kept here too, so "New chat" no longer loses it
 * and it outlives the transient. Stored in one option per user with autoload
 * off: user meta would be loaded on every admin request, and the chats are
 * only read by the Assistant's REST routes.
 *
 * @since      2.1.0
 * @package    RevivePress
 * @subpackage RevivePress\AI\Assistant
 * @author     Sayan Datta <iamsayan@protonmail.com>
 */

namespace RevivePress\AI\Assistant;

defined( 'ABSPATH' ) || exit;

/**
 * Per-user chat archive.
 */
final class History {

	/**
	 * Option prefix (suffix: user ID). Swept by uninstall with `rvp_ai_`.
	 */
	const OPTION_PREFIX = 'rvp_ai_chats_';

	/**
	 * Most chats kept per user; the least recently used go first.
	 */
	const MAX_CHATS = 20;

	/**
	 * Chats untouched for this long are dropped.
	 */
	const MAX_AGE = 30 * DAY_IN_SECONDS;

	/**
	 * Tool results larger than this (bytes of JSON) are stubbed in the copy:
	 * a reopened chat only needs to know a result existed.
	 */
	const MAX_RESULT = 2000;

	/**
	 * Longest title, in characters.
	 */
	const TITLE_LENGTH = 80;

	/**
	 * Keep a copy of a conversation. A conversation without a user message
	 * is not worth listing.
	 *
	 * @param int   $user_id User ID.
	 * @param array $state   Assistant state (id, messages, items).
	 *
	 * @return void
	 */
	public static function save( $user_id, array $state ) {
		$title = self::title( isset( $state['items'] ) ? (array) $state['items'] : array() );

		if ( ! $user_id || '' === $title || empty( $state['id'] ) ) {
			return;
		}

		$chats = self::all( $user_id );
		$id    = (string) $state['id'];
		$now   = \time();

		$entry = array(
			'id'       => $id,
			'title'    => $title,
			'created'  => isset( $chats[ $id ]['created'] ) ? (int) $chats[ $id ]['created'] : $now,
			'updated'  => $now,
			'messages' => self::compact( isset( $state['messages'] ) ? (array) $state['messages'] : array() ),
			'items'    => \array_values( (array) $state['items'] ),
		);

		// The list is kept newest first by moving the saved chat to the
		// front (timestamps tie within a second, so they cannot order it).
		unset( $chats[ $id ] );
		self::store( $user_id, array( $id => $entry ) + $chats );
	}

	/**
	 * The user's chats for the list, newest first (no message bodies).
	 *
	 * @param int $user_id User ID.
	 *
	 * @return array[] id, title, updated (UTC epoch).
	 */
	public static function index( $user_id ) {
		$list = array();

		foreach ( self::all( $user_id ) as $chat ) {
			$list[] = array(
				'id'      => (string) $chat['id'],
				'title'   => (string) $chat['title'],
				'updated' => (int) $chat['updated'],
			);
		}

		return $list;
	}

	/**
	 * One stored chat, ready to become the live conversation again.
	 *
	 * @param int    $user_id User ID.
	 * @param string $id      Chat ID.
	 *
	 * @return array|null Assistant state, or null when there is no such chat.
	 */
	public static function get( $user_id, $id ) {
		$chats = self::all( $user_id );
		$id    = (string) $id;

		if ( ! isset( $chats[ $id ] ) ) {
			return null;
		}

		return array(
			'id'       => $id,
			'messages' => self::settle( (array) $chats[ $id ]['messages'] ),
			'items'    => (array) $chats[ $id ]['items'],
			'pending'  => '',
		);
	}

	/**
	 * Delete one chat.
	 *
	 * @param int    $user_id User ID.
	 * @param string $id      Chat ID.
	 *
	 * @return bool Whether it existed.
	 */
	public static function delete( $user_id, $id ) {
		$chats = self::all( $user_id );
		$id    = (string) $id;

		if ( ! isset( $chats[ $id ] ) ) {
			return false;
		}

		unset( $chats[ $id ] );
		self::store( $user_id, $chats );

		return true;
	}

	/**
	 * Drop every chat of a deleted user.
	 *
	 * @param int $user_id User ID.
	 *
	 * @return void
	 */
	public static function forget_user( $user_id ) {
		\delete_option( self::OPTION_PREFIX . (int) $user_id );
	}

	/**
	 * Stored chats keyed by ID, newest first (stored order), without
	 * expired ones.
	 *
	 * @param int $user_id User ID.
	 *
	 * @return array
	 */
	private static function all( $user_id ) {
		$chats = $user_id ? \get_option( self::OPTION_PREFIX . (int) $user_id, array() ) : array();
		$out   = array();

		if ( ! \is_array( $chats ) ) {
			return $out;
		}

		foreach ( $chats as $chat ) {
			if ( \is_array( $chat ) && isset( $chat['id'], $chat['title'], $chat['updated'], $chat['messages'], $chat['items'] ) && (int) $chat['updated'] > \time() - self::MAX_AGE ) {
				$out[ (string) $chat['id'] ] = $chat;
			}
		}

		return $out;
	}

	/**
	 * Persist the first (newest) MAX_CHATS, autoload off.
	 *
	 * @param int   $user_id User ID.
	 * @param array $chats   Chats keyed by ID.
	 *
	 * @return void
	 */
	private static function store( $user_id, array $chats ) {
		$chats = \array_slice( $chats, 0, self::MAX_CHATS, true );
		$key   = self::OPTION_PREFIX . (int) $user_id;

		if ( empty( $chats ) ) {
			\delete_option( $key );
			return;
		}

		// update_option() keeps an existing row's autoload; add it as "no" first.
		if ( false === \get_option( $key, false ) ) {
			\add_option( $key, $chats, '', false );
			return;
		}

		\update_option( $key, $chats, false );
	}

	/**
	 * Title: the first thing the user asked.
	 *
	 * @param array $items Display items.
	 *
	 * @return string
	 */
	private static function title( array $items ) {
		foreach ( $items as $item ) {
			if ( \is_array( $item ) && isset( $item['role'], $item['text'] ) && 'user' === $item['role'] ) {
				$text = \trim( \preg_replace( '/\s+/u', ' ', (string) $item['text'] ) );

				return \function_exists( 'mb_substr' ) && \mb_strlen( $text ) > self::TITLE_LENGTH
					? \rtrim( \mb_substr( $text, 0, self::TITLE_LENGTH - 1 ) ) . '…'
					: $text;
			}
		}

		return '';
	}

	/**
	 * Stub large tool results.
	 *
	 * @param array $messages Model-facing messages (SDK array shapes).
	 *
	 * @return array
	 */
	private static function compact( array $messages ) {
		foreach ( $messages as $i => $message ) {
			if ( ! \is_array( $message ) || empty( $message['parts'] ) || ! \is_array( $message['parts'] ) ) {
				continue;
			}

			foreach ( $message['parts'] as $p => $part ) {
				if ( isset( $part['functionResponse']['response'] ) && \strlen( (string) \wp_json_encode( $part['functionResponse']['response'] ) ) > self::MAX_RESULT ) {
					$messages[ $i ]['parts'][ $p ]['functionResponse']['response'] = array( 'note' => 'Large result removed from history. Call the tool again if you need it.' );
				}
			}
		}

		return \array_values( $messages );
	}

	/**
	 * Drop a trailing model turn that calls functions: its parked approval
	 * is gone, and a provider rejects calls that never got an answer.
	 *
	 * @param array $messages Model-facing messages.
	 *
	 * @return array
	 */
	private static function settle( array $messages ) {
		$messages = \array_values( $messages );

		while ( ! empty( $messages ) ) {
			$last  = $messages[ \count( $messages ) - 1 ];
			$calls = false;

			if ( \is_array( $last ) && isset( $last['role'], $last['parts'] ) && 'user' !== $last['role'] && \is_array( $last['parts'] ) ) {
				foreach ( $last['parts'] as $part ) {
					if ( isset( $part['functionCall'] ) ) {
						$calls = true;
						break;
					}
				}
			}

			if ( ! $calls ) {
				break;
			}

			\array_pop( $messages );
		}

		return $messages;
	}
}
