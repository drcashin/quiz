<?php
/**
 * The library API the quiz pages use (quiz_files/library.js), at /wp-json/dkq/v1/.
 * Signed-in users only, with the usual WordPress cookie + nonce check. Each person only reaches their own quizzes
 * (administrators can reach everyone's).
 *
 *   GET    /quizzes                 your quizzes, newest first
 *   POST   /quizzes                 save a new quiz (body: the quiz, as in a Save quiz file)
 *   GET    /quizzes/{id}            one quiz, in full     (?only=revision for just its revision number)
 *   PUT    /quizzes/{id}            save over it          (body: { data, revision }: refused with 409 if it has
 *                                                          changed since that revision, unless revision is left out)
 *   POST   /quizzes/{id}/rename     body: { title }
 *   POST   /quizzes/{id}/duplicate
 *   DELETE /quizzes/{id}            to the trash (with its rounds)
 */

defined( 'ABSPATH' ) || exit;

add_action( 'rest_api_init', 'dkq_rest_routes' );

function dkq_rest_routes() {
	$ns    = 'dkq/v1';
	$any   = function () {
		return is_user_logged_in() && current_user_can( 'edit_dkq_quizzes' );
	};
	$owner = function ( WP_REST_Request $req ) {
		$id = (int) $req['id'];
		$p  = get_post( $id );
		if ( ! $p || 'dkq_quiz' !== $p->post_type || 'trash' === $p->post_status ) {
			return new WP_Error( 'dkq_not_found', 'That quiz isn’t in your library (it may have been deleted).', array( 'status' => 404 ) );
		}
		return current_user_can( 'edit_post', $id )
			? true
			: new WP_Error( 'dkq_forbidden', 'That quiz belongs to someone else.', array( 'status' => 403 ) );
	};
	$idarg = array( 'id' => array( 'validate_callback' => fn( $v ) => is_numeric( $v ) ) );

	register_rest_route( $ns, '/quizzes', array(
		array( 'methods' => 'GET', 'callback' => 'dkq_rest_list', 'permission_callback' => $any ),
		array( 'methods' => 'POST', 'callback' => 'dkq_rest_create', 'permission_callback' => $any ),
	) );
	register_rest_route( $ns, '/quizzes/(?P<id>\d+)', array(
		array( 'methods' => 'GET', 'callback' => 'dkq_rest_get', 'permission_callback' => $owner, 'args' => $idarg ),
		array( 'methods' => 'PUT', 'callback' => 'dkq_rest_put', 'permission_callback' => $owner, 'args' => $idarg ),
		array( 'methods' => 'DELETE', 'callback' => 'dkq_rest_delete', 'permission_callback' => $owner, 'args' => $idarg ),
	) );
	register_rest_route( $ns, '/quizzes/(?P<id>\d+)/rename', array(
		'methods' => 'POST', 'callback' => 'dkq_rest_rename', 'permission_callback' => $owner, 'args' => $idarg,
	) );
	register_rest_route( $ns, '/quizzes/(?P<id>\d+)/duplicate', array(
		'methods' => 'POST', 'callback' => 'dkq_rest_duplicate', 'permission_callback' => $owner, 'args' => $idarg,
	) );
}

/* The request body, decoded to objects so {} and [] stay as they were */
function dkq_body( WP_REST_Request $req ) {
	$d = json_decode( $req->get_body() );
	return ( JSON_ERROR_NONE === json_last_error() ) ? $d : null;
}
function dkq_row( WP_Post $p ) {
	$row = array(
		'id'         => (string) $p->ID,
		'title'      => dkq_text( $p->post_title ),
		'revision'   => dkq_revision( $p->ID ),
		'updated_at' => dkq_saved_at( $p->ID ),
		'created_at' => get_post_time( 'c', true, $p ),
	);
	if ( (int) $p->post_author !== get_current_user_id() ) {
		$row['owner'] = get_the_author_meta( 'display_name', $p->post_author );
	}
	return $row;
}

function dkq_rest_list() {
	$args = array(
		'post_type'      => 'dkq_quiz',
		'post_status'    => array( 'private', 'publish' ),
		'posts_per_page' => -1,
		'orderby'        => 'modified',
		'order'          => 'DESC',
	);
	if ( ! current_user_can( 'edit_others_dkq_quizzes' ) ) {
		$args['author'] = get_current_user_id();
	}
	return array_map( 'dkq_row', get_posts( $args ) );
}

function dkq_rest_create( WP_REST_Request $req ) {
	$d   = dkq_body( $req );
	$d   = ( is_object( $d ) && isset( $d->data ) ) ? $d->data : $d;   // accepts { data } or the quiz itself
	$id  = dkq_save_snapshot( 0, $d, get_current_user_id() );
	if ( is_wp_error( $id ) ) {
		return $id;
	}
	return dkq_row( get_post( $id ) );
}

function dkq_rest_get( WP_REST_Request $req ) {
	$id = (int) $req['id'];
	if ( 'revision' === $req->get_param( 'only' ) ) {
		return array( 'id' => (string) $id, 'revision' => dkq_revision( $id ) );
	}
	return dkq_row( get_post( $id ) ) + array( 'data' => dkq_get_snapshot( $id ) );
}

function dkq_rest_put( WP_REST_Request $req ) {
	$id   = (int) $req['id'];
	$body = dkq_body( $req );
	if ( ! is_object( $body ) || ! isset( $body->data ) ) {
		return new WP_Error( 'dkq_bad_request', 'Nothing to save.', array( 'status' => 400 ) );
	}
	if ( isset( $body->revision ) && (int) $body->revision !== dkq_revision( $id ) ) {
		return new WP_Error( 'dkq_conflict', 'This quiz was changed somewhere else since it was opened here.', array( 'status' => 409, 'revision' => dkq_revision( $id ) ) );
	}
	$r = dkq_save_snapshot( $id, $body->data, 0 );
	if ( is_wp_error( $r ) ) {
		return $r;
	}
	return array( 'id' => (string) $id, 'revision' => dkq_revision( $id ), 'updated_at' => dkq_saved_at( $id ) );
}

function dkq_rest_rename( WP_REST_Request $req ) {
	$id    = (int) $req['id'];
	$body  = dkq_body( $req );
	$title = trim( (string) ( $body->title ?? '' ) );
	if ( '' === $title ) {
		return new WP_Error( 'dkq_bad_request', 'Give the quiz a name.', array( 'status' => 400 ) );
	}
	$d                 = dkq_get_snapshot( $id );
	$d->scoring->title = $title;
	$r                 = dkq_save_snapshot( $id, $d, 0 );
	return is_wp_error( $r ) ? $r : array( 'id' => (string) $id, 'revision' => dkq_revision( $id ), 'title' => $title );
}

function dkq_rest_duplicate( WP_REST_Request $req ) {
	$d                 = dkq_get_snapshot( (int) $req['id'] );
	$d->scoring->title = trim( (string) ( $d->scoring->title ?? '' ) ) . ' (copy)';
	$id                = dkq_save_snapshot( 0, $d, get_current_user_id() );
	return is_wp_error( $id ) ? $id : dkq_row( get_post( $id ) );
}

function dkq_rest_delete( WP_REST_Request $req ) {
	dkq_trash_quiz( (int) $req['id'] );
	return array( 'deleted' => true );
}
