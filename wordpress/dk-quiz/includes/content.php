<?php
/**
 * Content types: a Quiz, and the Rounds that belong to it (a Round's parent is its Quiz).
 *
 * Both are private: they never appear on the public site, in search, or in feeds. Each person sees and edits only
 * the quizzes they made; administrators can see everyone's. New quizzes and rounds are made from the quiz app
 * (so they always have the shape the app expects); the admin screens are for looking through and editing them.
 */

defined( 'ABSPATH' ) || exit;

add_action( 'init', 'dkq_register_content' );

/* The capabilities that go with the two content types (they share one set, keyed on "dkq_quiz") */
function dkq_caps() {
	return array(
		'edit_dkq_quizzes',
		'edit_others_dkq_quizzes',
		'edit_private_dkq_quizzes',
		'edit_published_dkq_quizzes',
		'publish_dkq_quizzes',
		'read_private_dkq_quizzes',
		'delete_dkq_quizzes',
		'delete_private_dkq_quizzes',
		'delete_published_dkq_quizzes',
		'delete_others_dkq_quizzes',
	);
}

function dkq_register_content() {
	$caps = array(
		'edit_post'              => 'edit_dkq_quiz',
		'read_post'              => 'read_dkq_quiz',
		'delete_post'            => 'delete_dkq_quiz',
		'edit_posts'             => 'edit_dkq_quizzes',
		'edit_others_posts'      => 'edit_others_dkq_quizzes',
		'publish_posts'          => 'publish_dkq_quizzes',
		'read_private_posts'     => 'read_private_dkq_quizzes',
		'delete_posts'           => 'delete_dkq_quizzes',
		'delete_private_posts'   => 'delete_private_dkq_quizzes',
		'delete_published_posts' => 'delete_published_dkq_quizzes',
		'delete_others_posts'    => 'delete_others_dkq_quizzes',
		'edit_private_posts'     => 'edit_private_dkq_quizzes',
		'edit_published_posts'   => 'edit_published_dkq_quizzes',
		'create_posts'           => 'do_not_allow',   // made from the quiz app, not with "Add New"
		'read'                   => 'read',
	);
	$private = array(
		'public'              => false,
		'publicly_queryable'  => false,
		'exclude_from_search' => true,
		'show_ui'             => true,
		'show_in_nav_menus'   => false,
		'show_in_admin_bar'   => false,
		'show_in_rest'        => false,   // the classic editor, and no public /wp/v2/ endpoints
		'has_archive'         => false,
		'rewrite'             => false,
		'query_var'           => false,
		'capabilities'        => $caps,
		'map_meta_cap'        => true,
	);

	register_post_type(
		'dkq_quiz',
		$private + array(
			'labels'        => array(
				'name'          => 'Quizzes',
				'singular_name' => 'Quiz',
				'menu_name'     => 'Quizzes',
				'all_items'     => 'All quizzes',
				'edit_item'     => 'Edit quiz',
				'search_items'  => 'Search quizzes',
				'not_found'     => 'No quizzes yet. Make one in the quiz app (Quiz library → Save to library).',
			),
			'description'   => 'A quiz night: its title, teams, scores, start page notes and cartwall. Its rounds are separate.',
			'menu_icon'     => 'dashicons-lightbulb',
			'menu_position' => 5,
			'supports'      => array( 'title', 'editor', 'author' ),   // the editor holds the start page notes
			'hierarchical'  => false,
		)
	);

	register_post_type(
		'dkq_round',
		$private + array(
			'labels'       => array(
				'name'          => 'Rounds',
				'singular_name' => 'Round',
				'menu_name'     => 'Rounds',
				'all_items'     => 'All rounds',
				'edit_item'     => 'Edit round',
				'search_items'  => 'Search rounds',
				'not_found'     => 'No rounds yet.',
			),
			'description'  => 'One round of a quiz: its name, intro and questions.',
			'show_in_menu' => 'edit.php?post_type=dkq_quiz',
			'supports'     => array( 'title', 'editor', 'revisions', 'author' ),   // the editor holds the round intro
			'hierarchical' => false,
		)
	);

	// A round's questions: a JSON list of {q, a, n, x} (question, answer, notes, extended notes). Kept with revisions.
	register_post_meta(
		'dkq_round',
		'_dkq_questions',
		array(
			'type'              => 'string',
			'single'            => true,
			'revisions_enabled' => true,
			'auth_callback'     => function ( $allowed, $key, $post_id ) {
				return current_user_can( 'edit_post', $post_id );
			},
		)
	);
}

/* Reading a private quiz someone else made needs read_private_dkq_quizzes, which only administrators have */

/* Keep a sensible number of old versions of each round */
add_filter(
	'wp_revisions_to_keep',
	function ( $num, $post ) {
		return 'dkq_round' === $post->post_type ? 50 : $num;
	},
	10,
	2
);

/**
 * Roles: administrators get everything. "Quizmaster" can make, run and delete their own quizzes, and nothing else
 * on the site. (Sign-ups are off on this site: add people under Users → Add New and give them this role.)
 */
function dkq_add_roles() {
	$own = array( 'read', 'edit_dkq_quizzes', 'edit_private_dkq_quizzes', 'edit_published_dkq_quizzes', 'publish_dkq_quizzes', 'delete_dkq_quizzes', 'delete_private_dkq_quizzes', 'delete_published_dkq_quizzes' );
	remove_role( 'dkq_quizmaster' );
	add_role( 'dkq_quizmaster', 'Quizmaster', array_fill_keys( $own, true ) );
	$admin = get_role( 'administrator' );
	if ( $admin ) {
		foreach ( dkq_caps() as $c ) {
			$admin->add_cap( $c );
		}
	}
}
/* Re-apply after an update, in case the role definition changed */
add_action(
	'admin_init',
	function () {
		if ( get_option( 'dkq_roles_version' ) !== DKQ_VERSION ) {
			dkq_add_roles();
			update_option( 'dkq_roles_version', DKQ_VERSION );
		}
	}
);
