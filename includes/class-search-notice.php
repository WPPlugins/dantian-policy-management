<?php
/**
 * The notice beside every search box that states what Free records, and the
 * neutral form slot after it.
 *
 * This class gives all four search boxes (the `[dpma_search]` shortcode, the
 * hub, the portal and the single-document template) one markup.
 *
 * Whenever Free records a visitor's searches (search logging on),
 * the box says so, with or without their account (logging_notice_parts()). The
 * line is a one-line summary with an info toggle that opens the full statement.
 *
 * With search logging off, nothing is rendered and the surrounding markup is
 * exactly what it was.
 *
 * @package Dpma
 * @since   1.0.0
 */

namespace Dpma;

defined( 'ABSPATH' ) || exit;

/**
 * Pre-submit search notice.
 */
final class Search_Notice {

	/**
	 * Free's own line: the visitor's searches are recorded.
	 *
	 * Follows the predicate that makes the collection happen,
	 * REST_API::search_logging_mode(), so the line is shown whenever a search is
	 * written to the log, to a guest and a member alike:
	 *
	 * - `identity`: logging on, "Track Search User Identity" on, signed in: the
	 *   row is kept with the visitor's account.
	 * - `role`: logging on otherwise: the row is kept with the visitor's role
	 *   and no name. Where one person holds a role, the role alone can identify
	 *   them, which the line says.
	 * - `off`: no line.
	 *
	 * The summary is the one visible line; the text is the full statement of
	 * what is kept, which the toggle opens and the input's aria-describedby names.
	 *
	 * @since 1.0.0
	 *
	 * @return array{summary:string,text:string} Plain text (escaped on output); both '' when search logging is off.
	 */
	public static function logging_notice_parts(): array {
		switch ( REST_API::search_logging_mode() ) {
			case 'identity':
				return array(
					'summary' => __( 'Searches are recorded.', 'dantian-policy-management' ),
					'text'    => __( 'Your searches are recorded with your account: the words you search for, your role and the time.', 'dantian-policy-management' ),
				);
			case 'role':
				return array(
					'summary' => __( 'Searches are recorded without your name.', 'dantian-policy-management' ),
					'text'    => __( 'Your searches are recorded without your name: the words you search for, your role and the time. Where only one person holds a role, the role alone can identify them.', 'dantian-policy-management' ),
				);
			default:
				return array(
					'summary' => '',
					'text'    => '',
				);
		}
	}

	/**
	 * Resolve the notice a search box carries.
	 *
	 * @since 1.0.0
	 *
	 * @param string $input_id The id of the box's input; the notice's own id derives
	 *                         from it, so two boxes on a page never share one.
	 * @return array{id:string,summary:string,text:string}|array{}
	 *         Empty when Free records no search.
	 */
	public static function resolve( string $input_id ): array {
		$logging = self::logging_notice_parts();
		if ( '' === $logging['text'] ) {
			return array();
		}

		return array(
			'id'      => $input_id . '-notice-logging',
			'summary' => $logging['summary'],
			'text'    => $logging['text'],
		);
	}

	/**
	 * The value of the input's aria-describedby: its own hint, plus the notice when it renders.
	 *
	 * @since 1.0.0
	 *
	 * @param string $hint_id The id of the input's existing hint.
	 * @param array  $notice  What {@see Search_Notice::resolve()} returned.
	 * @return string Unescaped; the caller escapes it for the attribute.
	 */
	public static function describedby( string $hint_id, array $notice ): string {
		$ids = array( $hint_id );
		if ( ! empty( $notice['text'] ) ) {
			$ids[] = (string) $notice['id'];
		}

		return implode( ' ', $ids );
	}

	/**
	 * Echo the notice, then fire the form slot. The notice block is skipped when empty.
	 *
	 * The notice shows only its summary line; the full statement sits inside a
	 * `<details>` toggle under it, so the box takes one line until the visitor
	 * opens it. The input's aria-describedby still points at the full statement,
	 * which is read out whether or not the toggle is open.
	 *
	 * Meant to sit last inside the search `<form>`.
	 *
	 * @since 1.0.0
	 *
	 * @param array  $notice   What {@see Search_Notice::resolve()} returned.
	 * @param string $context  Which search box is rendering: 'search', 'hub', 'docsite' or 'document'.
	 * @param string $input_id The id of the box's input.
	 * @return void
	 */
	public static function render( array $notice, string $context, string $input_id ): void {
		if ( ! empty( $notice['id'] ) ) {
			?>
			<div class="dpma-search-notice">
				<details class="dpma-search-notice__details">
					<summary class="dpma-search-notice__summary">
						<?php echo esc_html( (string) $notice['summary'] ); ?>
						<svg class="dpma-search-notice__icon" aria-hidden="true" focusable="false" width="16" height="16" viewBox="0 0 20 20" fill="currentColor"><path fill-rule="evenodd" d="M18 10a8 8 0 11-16 0 8 8 0 0116 0zm-7-4a1 1 0 11-2 0 1 1 0 012 0zM9 9a1 1 0 000 2v3a1 1 0 001 1h1a1 1 0 100-2v-3a1 1 0 00-1-1H9z" clip-rule="evenodd"/></svg>
						<span class="screen-reader-text"><?php esc_html_e( 'More information', 'dantian-policy-management' ); ?></span>
					</summary>
					<div class="dpma-search-notice__panel">
						<p id="<?php echo esc_attr( (string) $notice['id'] ); ?>" class="dpma-search-notice__logging"><?php echo esc_html( (string) $notice['text'] ); ?></p>
					</div>
				</details>
			</div>
			<?php
		}

		self::fire_slot( $context, $input_id );
	}

	/**
	 * Fire the form slot.
	 *
	 * @param string $context  Which search box is rendering.
	 * @param string $input_id The id of the box's input.
	 * @return void
	 */
	private static function fire_slot( string $context, string $input_id ): void {
		/**
		 * Fires inside a search box's form, after its pre-submit notice (if any).
		 *
		 * Free prints nothing here.
		 *
		 * @since 1.0.0
		 *
		 * @param string $context  Which search box is rendering: 'search', 'hub', 'docsite' or 'document'.
		 * @param string $input_id The id of the box's input.
		 */
		do_action( 'dpma_search_form_after_notice', $context, $input_id );
	}
}
