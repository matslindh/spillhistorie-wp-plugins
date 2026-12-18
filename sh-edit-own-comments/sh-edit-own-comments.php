<?php
/**
 * Plugin Name: SH Edit Own Comments
 * Description: Lets logged-in users edit their own approved comments for a short time after posting.
 * Version:     1.0.0
 * Plugin URI:  https://www.spillhistorie.no/
 * Author:      Claude Opus 5.5, Mats Lindh <mats@lindh.no>
 * License:     Public domain
 * Text Domain: sh-notices
 */

defined( 'ABSPATH' ) || exit;

/**
 * How long after posting a comment can be edited, in seconds.
 * Change with: add_filter( 'eoc_edit_window', fn() => 30 * MINUTE_IN_SECONDS );
 */
function eoc_edit_window() {
	return (int) apply_filters( 'eoc_edit_window', 48 * 60 * MINUTE_IN_SECONDS );
}

/**
 * Single source of truth for "may this user edit this comment right now?".
 * Used both to decide whether to show the Edit button and by the save handler.
 *
 * @param int|WP_Comment $comment Comment ID or object.
 * @param int|null       $user_id Defaults to the current user.
 * @return true|WP_Error
 */
function eoc_can_edit( $comment, $user_id = null ) {
	$user_id = null === $user_id ? get_current_user_id() : (int) $user_id;
	$comment = get_comment( $comment );

	if ( ! $user_id || ! $comment || (int) $comment->user_id !== $user_id ) {
		return new WP_Error( 'eoc_not_owner', __( 'You are not allowed to edit this comment.', 'eoc' ) );
	}

	// Only standard comments (not WooCommerce order notes, reviews, pingbacks, etc.).
	if ( ! in_array( $comment->comment_type, array( 'comment', '' ), true ) ) {
		return new WP_Error( 'eoc_bad_type', __( 'This comment type cannot be edited.', 'eoc' ) );
	}

	$post_id = (int) $comment->comment_post_ID;
	if ( 'publish' !== get_post_status( $post_id ) || ! comments_open( $post_id ) ) {
		return new WP_Error( 'eoc_closed', __( 'Comments on this post can no longer be edited.', 'eoc' ) );
	}

	if ( '1' !== $comment->comment_approved || eoc_seconds_left( $comment ) <= 0 ) {
		return new WP_Error( 'eoc_expired', __( 'This comment can no longer be edited.', 'eoc' ) );
	}

	return true;
}

function eoc_seconds_left( WP_Comment $comment ) {
	$posted = strtotime( $comment->comment_date_gmt . ' UTC' );
	return $posted ? ( $posted + eoc_edit_window() ) - time() : 0;
}

/* -------------------------------------------------------------------------
 * Save handler
 * ---------------------------------------------------------------------- */

add_action( 'admin_post_edit_own_comment', 'eoc_handle_edit' );

function eoc_handle_edit() {
	$comment_id = isset( $_POST['comment_id'] ) ? absint( $_POST['comment_id'] ) : 0;
	check_admin_referer( 'edit_own_comment_' . $comment_id );

	$allowed = eoc_can_edit( $comment_id );
	if ( is_wp_error( $allowed ) ) {
		wp_die( esc_html( $allowed->get_error_message() ), 403 );
	}

	$comment = get_comment( $comment_id );
	$post_id = (int) $comment->comment_post_ID;

	if ( ! isset( $_POST['comment_content'] ) || ! is_string( $_POST['comment_content'] ) ) {
		wp_die( esc_html__( 'Invalid comment content.', 'eoc' ), 400 );
	}

	$content = trim( wp_unslash( $_POST['comment_content'] ) );
	if ( '' === $content ) {
		wp_die( esc_html__( 'Comment cannot be empty.', 'eoc' ), 400 );
	}

	$max_lengths = wp_get_comment_fields_max_lengths();
	if ( mb_strlen( $content, '8bit' ) > $max_lengths['comment_content'] ) {
		wp_die( esc_html__( 'Comment is too long.', 'eoc' ), 400 );
	}

	$commentdata = array(
		'comment_ID'           => $comment_id, // lets hooks tell an edit from a new comment
		'comment_post_ID'      => $post_id,
		'comment_parent'       => (int) $comment->comment_parent,
		'user_id'              => (int) $comment->user_id,
		'comment_author'       => $comment->comment_author,
		'comment_author_email' => $comment->comment_author_email,
		'comment_author_url'   => $comment->comment_author_url,
		'comment_author_IP'    => $comment->comment_author_IP,
		'comment_agent'        => $comment->comment_agent,
		'comment_type'         => $comment->comment_type,
		'comment_content'      => $content,
	);

	// Re-run moderation on the new text. Custom pre_comment_approved hooks run here.
	// Note: Akismet checks comments on submission, not on this filter, so it
	// probably does not re-check edits.
	if ( function_exists( 'wp_check_comment_data' ) ) { // WordPress 6.7+
		$status = wp_check_comment_data( $commentdata );
	} else {
		$c = $comment;
		if ( wp_check_comment_disallowed_list( $c->comment_author, $c->comment_author_email, $c->comment_author_url, $content, $c->comment_author_IP, $c->comment_agent ) ) {
			$status = EMPTY_TRASH_DAYS ? 'trash' : 'spam';
		} elseif ( check_comment( $c->comment_author, $c->comment_author_email, $c->comment_author_url, $content, $c->comment_author_IP, $c->comment_agent, $c->comment_type ) ) {
			$status = 1;
		} else {
			$status = 0;
		}
		$status = apply_filters( 'pre_comment_approved', $status, $commentdata );
	}

	if ( is_wp_error( $status ) ) {
		wp_die( esc_html( $status->get_error_message() ), 403 );
	}

	// Update ONLY the content and status.
	$updated = wp_update_comment(
		array(
			'comment_ID'       => $comment_id,
			'comment_content'  => wp_slash( $content ), // wp_update_comment expects slashed data
			'comment_approved' => $status,
		),
		true
	);

	if ( is_wp_error( $updated ) ) {
		wp_die( esc_html__( 'Could not update comment.', 'eoc' ), 500 );
	}

	// Logged-in authors can see their own pending comments, so approved and
	// pending edits both go back to the comment. Spam/trash go to a notice.
	if ( in_array( (string) $status, array( '1', '0' ), true ) ) {
		$redirect = get_comment_link( $comment_id );
	} else {
		$redirect = add_query_arg( 'comment_edit', 'held', get_permalink( $post_id ) ) . '#respond';
	}

	wp_safe_redirect( $redirect );
	exit;
}

/* -------------------------------------------------------------------------
 * Front end: Edit button + inline form under each editable comment
 * ---------------------------------------------------------------------- */

// Late priority so wpautop/wptexturize (priority 10-30) don't touch the form.
add_filter( 'comment_text', 'eoc_add_edit_ui', 1000, 2 );

function eoc_add_edit_ui( $text, $comment = null ) {
	// comment_text also runs in feeds, admin, REST and inside check_comment()
	// (with a null comment), so only act on a real comment on a single page.
	if ( ! $comment instanceof WP_Comment || is_admin() || is_feed() || ! is_singular()
		|| ( defined( 'REST_REQUEST' ) && REST_REQUEST ) ) {
		return $text;
	}

	// Moderators and post authors already have WordPress's own Edit link.
	if ( current_user_can( 'edit_comment', $comment->comment_ID ) ) {
		return $text;
	}

	if ( true !== eoc_can_edit( $comment ) ) {
		return $text;
	}

	$id      = (int) $comment->comment_ID;
	$expires = time() + eoc_seconds_left( $comment );

	ob_start();
	?>
	<div class="eoc-edit" data-expires="<?php echo esc_attr( $expires ); ?>">
		<button type="button" class="eoc-edit-toggle" aria-expanded="false" aria-controls="eoc-form-<?php echo $id; ?>">
			<?php esc_html_e( 'Edit', 'eoc' ); ?>
		</button>
		<form id="eoc-form-<?php echo $id; ?>" class="eoc-edit-form" method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" hidden>
			<label for="eoc-content-<?php echo $id; ?>" class="screen-reader-text"><?php esc_html_e( 'Edit your comment', 'eoc' ); ?></label>
			<textarea id="eoc-content-<?php echo $id; ?>" name="comment_content" rows="6" required><?php echo esc_textarea( $comment->comment_content ); ?></textarea>
			<input type="hidden" name="action" value="edit_own_comment">
			<input type="hidden" name="comment_id" value="<?php echo $id; ?>">
			<input type="hidden" name="_wpnonce" value="<?php echo esc_attr( wp_create_nonce( 'edit_own_comment_' . $id ) ); ?>">
			<p class="eoc-actions">
				<button type="submit"><?php esc_html_e( 'Save', 'eoc' ); ?></button>
				<button type="button" class="eoc-cancel"><?php esc_html_e( 'Cancel', 'eoc' ); ?></button>
			</p>
		</form>
	</div>
	<?php
	return $text . ob_get_clean();
}

// Notice shown above the comment form when an edit was sent to spam/trash.
add_action( 'comment_form_before', function () {
	if ( isset( $_GET['comment_edit'] ) && 'held' === $_GET['comment_edit'] ) {
		echo '<p class="eoc-notice" role="status">' . esc_html__( 'Your edit could not be published.', 'eoc' ) . '</p>';
	}
} );

/* -------------------------------------------------------------------------
 * Small inline CSS + JS, only on single pages for logged-in users
 * ---------------------------------------------------------------------- */

add_action( 'wp_enqueue_scripts', function () {
	if ( ! is_singular() || ! is_user_logged_in() || ! comments_open() ) {
		return;
	}

	wp_register_style( 'eoc', false, array(), '1.0.0' );
	wp_enqueue_style( 'eoc' );
	wp_add_inline_style( 'eoc', '
		.eoc-edit { margin-top: .5em; }
		.eoc-edit-toggle, .eoc-cancel { background: none; border: 0; padding: 0; color: inherit; text-decoration: underline; cursor: pointer; font-size: .9em; }
		.eoc-edit-form textarea { width: 100%; margin: .5em 0; }
		.eoc-actions { display: flex; gap: 1em; align-items: center; margin: 0; }
		.eoc-notice { padding: .75em 1em; border-left: 4px solid currentColor; }
	' );

	wp_register_script( 'eoc', false, array(), '1.0.0', true );
	wp_enqueue_script( 'eoc' );
	wp_add_inline_script( 'eoc', '
		document.addEventListener("click", function (e) {
			var btn = e.target.closest(".eoc-edit-toggle, .eoc-cancel");
			if (!btn) return;
			var wrap = btn.closest(".eoc-edit");
			var form = wrap.querySelector(".eoc-edit-form");
			var toggle = wrap.querySelector(".eoc-edit-toggle");
			var opening = form.hidden;
			form.hidden = !opening;
			toggle.hidden = opening;
			toggle.setAttribute("aria-expanded", opening ? "true" : "false");
			(opening ? form.querySelector("textarea") : toggle).focus();
		});
		// Remove the Edit button once the window has passed (unless mid-edit;
		// the server rejects late saves anyway).
		setInterval(function () {
			var now = Date.now() / 1000;
			document.querySelectorAll(".eoc-edit[data-expires]").forEach(function (w) {
				if (now > +w.dataset.expires && w.querySelector(".eoc-edit-form").hidden) w.remove();
			});
		}, 30000);
	' );
} );
