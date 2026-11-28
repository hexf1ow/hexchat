<?php
/**
 * Delegation workflow: claim a conversation, answer it, or hand it back to the
 * assistant — plus the one-line summary and the alert that starts it all.
 *
 * Kept in its own class so the storage class stays about storage. Every method
 * here checks the capability of the acting user; nothing trusts the request.
 *
 * @package HexChat
 */

defined( 'ABSPATH' ) || exit;

/**
 * Class HexChat_Delegation
 */
class HexChat_Delegation {

	/**
	 * Capability required to claim or answer a conversation.
	 */
	const CAP = 'edit_posts';

	/**
	 * Scheduled hook that writes the summary and sends the alert.
	 */
	const HOOK = 'hexchat_escalation';

	/**
	 * Register hooks.
	 *
	 * @return void
	 */
	public static function init() {
		add_action( 'admin_post_hexchat_conversation', array( __CLASS__, 'handle_action' ) );
		add_action( self::HOOK, array( __CLASS__, 'run_escalation' ) );
	}

	/**
	 * Who may work the queue.
	 *
	 * Deliberately looser than manage_options so an editor can answer chats
	 * while settings stay with an administrator.
	 *
	 * @return string
	 */
	public static function cap() {
		return (string) apply_filters( 'hexchat_delegation_capability', self::CAP );
	}

	/**
	 * Queue a conversation for summarising and alerting, without slowing the chat.
	 *
	 * The visitor is waiting for a reply; a 2-second summary call in that request
	 * would be paid by them. So the work is scheduled and runs on the next tick.
	 *
	 * @param int $conversation_id Conversation row.
	 * @return void
	 */
	public static function schedule( $conversation_id ) {
		$conversation_id = absint( $conversation_id );

		if ( ! $conversation_id ) {
			return;
		}

		$conv = HexChat_Conversations::get_by_id( $conversation_id );

		if ( ! $conv || ! empty( $conv['notified'] ) ) {
			return;
		}

		if ( false === wp_next_scheduled( self::HOOK, array( $conversation_id ) ) ) {
			wp_schedule_single_event( time() + 5, self::HOOK, array( $conversation_id ) );
		}
	}

	/**
	 * Summarise the chat, then email whoever should pick it up.
	 *
	 * @param int $conversation_id Conversation row.
	 * @return void
	 */
	public static function run_escalation( $conversation_id ) {
		$conv = HexChat_Conversations::get_by_id( $conversation_id );

		if ( ! $conv || ! empty( $conv['notified'] ) ) {
			return;
		}

		$summary = self::summarise( $conv );

		if ( '' !== $summary ) {
			HexChat_Conversations::set_summary( $conversation_id, $summary );
		}

		self::send_alert( $conv, $summary );
	}

	/**
	 * One line describing what the visitor wants.
	 *
	 * Uses whatever provider the site already configured. Any failure returns an
	 * empty string and the conversation keeps the visitor's own opening words —
	 * a summary is a convenience, never a requirement.
	 *
	 * @param array $conv Conversation row.
	 * @return string
	 */
	public static function summarise( $conv ) {
		if ( ! function_exists( 'hexchat_provider' ) ) {
			return '';
		}

		$provider = hexchat_provider();

		if ( is_wp_error( $provider ) || ! is_object( $provider ) ) {
			return '';
		}

		$rows = HexChat_Conversations::transcript( (int) $conv['id'] );

		if ( empty( $rows ) ) {
			return '';
		}

		$history = array();

		foreach ( array_slice( $rows, -8 ) as $row ) {
			$text = trim( wp_strip_all_tags( (string) $row['message'] ) );

			if ( '' === $text ) {
				continue;
			}

			$history[] = array(
				'role'    => ( 'assistant' === $row['role'] ) ? 'assistant' : 'user',
				'content' => $text,
			);
		}

		if ( empty( $history ) ) {
			return '';
		}

		$system = 'You write one-line labels for website chats so a busy owner can '
			. 'triage the queue. Describe what the VISITOR wants, in their words where '
			. 'possible, under 110 characters. No quotes, no full stop, no prefix. '
			. 'Never invent prices, names or details that are not in the chat.';

		// The whole transcript goes in, and the instruction is the final turn. An
		// earlier version dropped the last turn and the model sometimes answered
		// with the word "Visitor" instead of a summary.
		$answer = $provider->complete(
			$system,
			$history,
			'Summarise what the visitor wants in one line. Output only that line.'
		);

		if ( is_wp_error( $answer ) || ! is_string( $answer ) ) {
			return '';
		}

		$line = trim( preg_replace( '/\s+/', ' ', wp_strip_all_tags( $answer ) ) );
		$line = trim( $line, " 	\n\r\0\x0B\"'“”" );

		if ( ! self::looks_like_summary( $line ) ) {
			return '';
		}

		if ( function_exists( 'mb_substr' ) ) {
			return mb_substr( $line, 0, 160 );
		}

		return substr( $line, 0, 160 );
	}

	/**
	 * Reject non-answers before they reach the owner's queue.
	 *
	 * A model that replies "Visitor", "Assistant" or "Summary" has not summarised
	 * anything, and a two-word reply is not worth showing. Better to keep the
	 * visitor's own opening words than to print a label that says nothing.
	 *
	 * @param string $line Candidate summary.
	 * @return bool
	 */
	private static function looks_like_summary( $line ) {
		$line = trim( (string) $line );

		if ( '' === $line ) {
			return false;
		}

		if ( function_exists( 'mb_strlen' ) ? mb_strlen( $line ) < 12 : strlen( $line ) < 12 ) {
			return false;
		}

		if ( false === strpos( $line, ' ' ) ) {
			return false;
		}

		$blocked = array( 'visitor', 'assistant', 'user', 'summary', 'chat', 'conversation', 'visitor said', 'no summary' );

		if ( in_array( strtolower( rtrim( $line, '.' ) ), $blocked, true ) ) {
			return false;
		}

		return true;
	}

	/**
	 * Email the handover address with a direct link to the conversation.
	 *
	 * @param array  $conv    Conversation row.
	 * @param string $summary One-line summary, may be empty.
	 * @return bool
	 */
	public static function send_alert( $conv, $summary = '' ) {
		$to = (string) hexchat_opt( 'handover_email' );

		if ( ! is_email( $to ) ) {
			$to = (string) get_option( 'admin_email' );
		}

		if ( ! is_email( $to ) ) {
			return false;
		}

		$link = admin_url( 'admin.php?page=hexchat-conversations&conversation=' . (int) $conv['id'] );
		$site = wp_specialchars_decode( get_bloginfo( 'name' ), ENT_QUOTES );

		$opening = (string) $conv['summary'];

		if ( '' !== $summary ) {
			$opening = $summary;
		}

		$lines = array(
			sprintf(
				/* translators: %s: site name. */
				__( 'A visitor on %s asked something the assistant could not answer.', 'hexchat' ),
				$site
			),
			'',
			__( 'What they want:', 'hexchat' ) . ' ' . ( '' !== $opening ? $opening : __( '(no text)', 'hexchat' ) ),
			'',
			__( 'Open the conversation:', 'hexchat' ),
			$link,
			'',
			__( 'Claim it in the dashboard so two people do not answer the same chat.', 'hexchat' ),
		);

		$sent = wp_mail(
			$to,
			sprintf(
				/* translators: %s: site name. */
				__( '[%s] A visitor needs a person', 'hexchat' ),
				$site
			),
			implode( "\n", $lines )
		);

		HexChat_Conversations::mark_notified( (int) $conv['id'] );

		return (bool) $sent;
	}

	/**
	 * Handle a Claim / Answer / Hand back click.
	 *
	 * @return void
	 */
	public static function handle_action() {
		if ( ! is_user_logged_in() || ! current_user_can( self::cap() ) ) {
			wp_die( esc_html__( 'You are not allowed to work the chat queue.', 'hexchat' ), 403 );
		}

		$id     = isset( $_POST['conversation'] ) ? absint( $_POST['conversation'] ) : 0;
		$action = isset( $_POST['do'] ) ? sanitize_key( wp_unslash( $_POST['do'] ) ) : '';

		check_admin_referer( 'hexchat_conversation_' . $id );

		$map = array(
			'claim'   => 'claimed',
			'answer'  => 'answered',
			'release' => 'needs_human',
			'to_ai'   => 'ai',
		);

		if ( ! $id || ! isset( $map[ $action ] ) ) {
			wp_safe_redirect( admin_url( 'admin.php?page=hexchat-conversations' ) );
			exit;
		}

		$status = $map[ $action ];
		$conv   = HexChat_Conversations::get_by_id( $id );

		if ( ! $conv ) {
			wp_safe_redirect( admin_url( 'admin.php?page=hexchat-conversations' ) );
			exit;
		}

		// Somebody else already has it: do not steal the conversation silently.
		if ( 'claim' === $action && 'claimed' === (string) $conv['status'] && (int) $conv['claimed_by'] !== get_current_user_id() ) {
			wp_safe_redirect(
				add_query_arg(
					array(
						'page'         => 'hexchat-conversations',
						'conversation' => $id,
						'hexchat_note' => 'taken',
					),
					admin_url( 'admin.php' )
				)
			);
			exit;
		}

		HexChat_Conversations::set_status( $id, $status, get_current_user_id() );

		wp_safe_redirect(
			add_query_arg(
				array(
					'page'         => 'hexchat-conversations',
					'conversation' => $id,
					'hexchat_note' => $status,
				),
				admin_url( 'admin.php' )
			)
		);
		exit;
	}

	/**
	 * Buttons for one conversation, with the current state spelled out.
	 *
	 * @param array $conv Conversation row.
	 * @return string
	 */
	public static function buttons( $conv ) {
		if ( ! current_user_can( self::cap() ) ) {
			return '';
		}

		$id     = (int) $conv['id'];
		$status = (string) $conv['status'];
		$mine   = ( (int) $conv['claimed_by'] === get_current_user_id() );

		$actions = array();

		if ( 'claimed' !== $status ) {
			$actions['claim'] = __( 'Claim this chat', 'hexchat' );
		}

		if ( 'answered' !== $status ) {
			$actions['answer'] = __( 'Mark answered', 'hexchat' );
		}

		if ( 'needs_human' !== $status ) {
			$actions['release'] = __( 'Send back to queue', 'hexchat' );
		}

		if ( 'ai' !== $status ) {
			$actions['to_ai'] = __( 'Let the assistant handle it', 'hexchat' );
		}

		$out = '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" style="display:inline;">';
		$out .= '<input type="hidden" name="action" value="hexchat_conversation" />';
		$out .= '<input type="hidden" name="conversation" value="' . $id . '" />';
		$out .= wp_nonce_field( 'hexchat_conversation_' . $id, '_wpnonce', true, false );

		foreach ( $actions as $key => $label ) {
			$out .= '<button type="submit" name="do" value="' . esc_attr( $key ) . '" class="button'
				. ( 'claim' === $key ? ' button-primary' : '' ) . '" style="margin-right:6px;">'
				. esc_html( $label ) . '</button>';
		}

		$out .= '</form>';

		if ( 'claimed' === $status && ! $mine ) {
			$who  = get_userdata( (int) $conv['claimed_by'] );
			$name = $who ? $who->display_name : __( 'someone else', 'hexchat' );
			$out .= '<p style="margin-top:8px;"><em>'
				. esc_html(
					sprintf(
						/* translators: %s: display name of the person who claimed it. */
						__( 'Claimed by %s', 'hexchat' ),
						$name
					)
				)
				. '</em></p>';
		}

		return $out;
	}
}
