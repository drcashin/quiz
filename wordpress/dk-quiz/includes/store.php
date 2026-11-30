<?php
/**
 * Reading and writing a whole quiz, in the same shape as a "Save quiz" .json file:
 *   { app: 'dk-quiz', version: 1, scoring: {...}, questions: { "0": [ {q,a,n,x}, ... ], ... }, notes: '<html>', cartwall: {...} }
 *
 * Where it's kept:
 *   Quiz post   title = quiz title, content = start page notes,
 *               meta _dkq_scoring (teams, scores, rounds' flags…; JSON), _dkq_cartwall (JSON), _dkq_revision
 *   Round posts (one per round; parent = the quiz, menu_order = round number - 1)
 *               title = round name, content = round intro, meta _dkq_questions (JSON)
 *
 * JSON is decoded to objects (not arrays) throughout, so {} and [] come back exactly as they went in.
 */

defined( 'ABSPATH' ) || exit;

$GLOBALS['dkq_saving'] = false;   // true while the app is saving, so the admin-edit hooks don't count it twice

/* The HTML the quiz pages allow in questions, answers, notes and intros */
function dkq_kses( $html ) {
	static $allowed = array(
		'b' => array(), 'strong' => array(), 'i' => array(), 'em' => array(), 'u' => array(), 'br' => array(),
		'div' => array(), 'p' => array(), 'ul' => array(), 'ol' => array(), 'li' => array(),
	);
	return wp_kses( (string) $html, $allowed );
}
function dkq_text( $s ) {
	return html_entity_decode( (string) $s, ENT_QUOTES | ENT_HTML5, 'UTF-8' );
}
function dkq_json( $v ) {
	return wp_json_encode( $v, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES );
}
function dkq_meta_json( $post_id, $key ) {
	$raw = get_post_meta( $post_id, $key, true );
	if ( '' === $raw || null === $raw ) {
		return null;
	}
	return json_decode( $raw );
}
function dkq_set_meta_json( $post_id, $key, $value ) {
	if ( null === $value ) {
		delete_post_meta( $post_id, $key );
	} else {
		update_post_meta( $post_id, $key, wp_slash( dkq_json( $value ) ) );
	}
}

function dkq_revision( $quiz_id ) {
	return (int) get_post_meta( $quiz_id, '_dkq_revision', true );
}
function dkq_bump( $quiz_id ) {
	$r = dkq_revision( $quiz_id ) + 1;
	update_post_meta( $quiz_id, '_dkq_revision', $r );
	update_post_meta( $quiz_id, '_dkq_saved_gmt', gmdate( 'c' ) );
	return $r;
}
function dkq_saved_at( $quiz_id ) {
	$t = get_post_meta( $quiz_id, '_dkq_saved_gmt', true );
	return $t ? $t : get_post_modified_time( 'c', true, $quiz_id );
}

/* A quiz's round posts, keyed by round index */
function dkq_rounds_of( $quiz_id ) {
	$posts = get_posts(
		array(
			'post_type'        => 'dkq_round',
			'post_parent'      => $quiz_id,
			'post_status'      => array( 'private', 'publish', 'draft' ),
			'numberposts'      => -1,
			'orderby'          => 'menu_order',
			'order'            => 'ASC',
			'suppress_filters' => true,
		)
	);
	$by = array();
	foreach ( $posts as $p ) {
		$by[ (int) $p->menu_order ] = $p;
	}
	return $by;
}

function dkq_is_quiz_data( $d ) {
	return is_object( $d ) && isset( $d->app ) && 'dk-quiz' === $d->app && isset( $d->scoring ) && is_object( $d->scoring )
		&& isset( $d->scoring->rounds ) && is_array( $d->scoring->rounds ) && isset( $d->scoring->teams ) && is_array( $d->scoring->teams );
}

/* ---------- Reading ---------- */
function dkq_get_snapshot( $quiz_id ) {
	$quiz    = get_post( $quiz_id );
	$scoring = dkq_meta_json( $quiz_id, '_dkq_scoring' );
	if ( ! is_object( $scoring ) ) {
		$scoring = (object) array( 'title' => '', 'live' => false, 'rounds' => array(), 'teams' => array(), 'lastRanks' => null, 'useJoker' => true );
	}
	if ( ! isset( $scoring->rounds ) || ! is_array( $scoring->rounds ) ) {
		$scoring->rounds = array();
	}
	// A title changed in the admin screens wins over the one saved by the app
	$title = dkq_text( $quiz->post_title );
	if ( get_post_meta( $quiz_id, '_dkq_saved_title', true ) !== $quiz->post_title ) {
		$scoring->title = $title;
	}

	$questions = new stdClass();
	foreach ( dkq_rounds_of( $quiz_id ) as $i => $r ) {
		if ( ! isset( $scoring->rounds[ $i ] ) || ! is_object( $scoring->rounds[ $i ] ) ) {
			$scoring->rounds[ $i ] = (object) array( 'name' => '', 'bonus' => false );
		}
		$round = $scoring->rounds[ $i ];
		if ( get_post_meta( $r->ID, '_dkq_saved_title', true ) !== $r->post_title ) {
			$round->name = dkq_text( $r->post_title );   // renamed in the admin screens
		}
		$intro = trim( (string) $r->post_content );
		if ( '' !== $intro ) {
			$round->intro = $intro;
		} else {
			unset( $round->intro );
		}
		$q = dkq_meta_json( $r->ID, '_dkq_questions' );
		if ( is_array( $q ) && $q ) {
			$questions->{(string) $i} = $q;
		}
	}
	ksort( $scoring->rounds );
	$scoring->rounds = array_values( $scoring->rounds );

	return (object) array(
		'app'       => 'dk-quiz',
		'version'   => 1,
		'savedAt'   => dkq_saved_at( $quiz_id ),
		'scoring'   => $scoring,
		'questions' => $questions,
		'notes'     => (string) $quiz->post_content,
		'cartwall'  => dkq_meta_json( $quiz_id, '_dkq_cartwall' ),
	);
}

/* ---------- Writing ---------- */

/**
 * Save a whole quiz. $quiz_id 0 makes a new one owned by $owner. Returns the quiz id, or WP_Error.
 * Each round's post is only touched when that round changed, and old versions of a round are kept at most
 * every 15 minutes while the app autosaves (rather than every few seconds while typing).
 */
function dkq_save_snapshot( $quiz_id, $d, $owner ) {
	if ( ! dkq_is_quiz_data( $d ) ) {
		return new WP_Error( 'dkq_not_quiz', 'That isn’t a quiz this app can save.', array( 'status' => 400 ) );
	}
	$GLOBALS['dkq_saving'] = true;
	try {
		$scoring = $d->scoring;
		$title   = trim( (string) ( $scoring->title ?? '' ) );
		$title   = '' !== $title ? $title : 'Untitled quiz';

		// Round intros and questions live in the round posts, not in the quiz's scoring data
		$intros = array();
		foreach ( $scoring->rounds as $i => $r ) {
			if ( is_string( $r ) ) {
				$r                    = (object) array( 'name' => $r );
				$scoring->rounds[ $i ] = $r;
			}
			$intros[ $i ] = isset( $r->intro ) ? dkq_kses( $r->intro ) : '';
			unset( $r->intro );
		}

		$postarr = array(
			'post_type'    => 'dkq_quiz',
			'post_status'  => 'private',
			'post_title'   => $title,
			'post_content' => dkq_kses( $d->notes ?? '' ),
		);
		if ( $quiz_id ) {
			$postarr['ID'] = $quiz_id;
			$res           = wp_update_post( wp_slash( $postarr ), true );
		} else {
			$postarr['post_author'] = $owner;
			$res                    = wp_insert_post( wp_slash( $postarr ), true );
		}
		if ( is_wp_error( $res ) ) {
			return $res;
		}
		$quiz_id = (int) $res;
		$owner   = (int) get_post_field( 'post_author', $quiz_id );
		update_post_meta( $quiz_id, '_dkq_saved_title', get_post_field( 'post_title', $quiz_id ) );
		dkq_set_meta_json( $quiz_id, '_dkq_scoring', $scoring );
		dkq_set_meta_json( $quiz_id, '_dkq_cartwall', ( isset( $d->cartwall ) && is_object( $d->cartwall ) ) ? $d->cartwall : null );

		// Rounds
		$existing  = dkq_rounds_of( $quiz_id );
		$questions = ( isset( $d->questions ) && is_object( $d->questions ) ) ? $d->questions : new stdClass();
		foreach ( $scoring->rounds as $i => $r ) {
			$name = trim( (string) ( $r->name ?? '' ) );
			$name = '' !== $name ? $name : 'Round ' . ( $i + 1 );
			$list = array();
			$src  = $questions->{(string) $i} ?? array();
			if ( is_array( $src ) ) {
				foreach ( $src as $x ) {
					if ( ! is_object( $x ) ) {
						continue;
					}
					$list[] = (object) array(
						'q' => dkq_kses( $x->q ?? '' ),
						'a' => dkq_kses( $x->a ?? '' ),
						'n' => dkq_kses( $x->n ?? '' ),
						'x' => dkq_kses( $x->x ?? '' ),
					);
				}
			}
			$qjson = dkq_json( $list );
			$post  = $existing[ $i ] ?? null;
			unset( $existing[ $i ] );
			// compare with what WordPress would store (it may tidy the HTML), so an unchanged round isn't rewritten
			$st_title = wp_unslash( apply_filters( 'title_save_pre', wp_slash( $name ) ) );
			$st_intro = trim( wp_unslash( apply_filters( 'content_save_pre', wp_slash( $intros[ $i ] ) ) ) );
			if ( $post && $post->post_title === $st_title && trim( (string) $post->post_content ) === $st_intro
				&& get_post_meta( $post->ID, '_dkq_questions', true ) === $qjson && (int) $post->post_author === $owner ) {
				continue;   // unchanged
			}
			$rarr = array(
				'post_type'    => 'dkq_round',
				'post_status'  => 'private',
				'post_parent'  => $quiz_id,
				'menu_order'   => $i,
				'post_title'   => $name,
				'post_content' => $intros[ $i ],
				'post_author'  => $owner,
			);
			if ( $post ) {
				$rarr['ID'] = $post->ID;
				// keep an old version at most every 15 minutes while autosaving
				$last     = wp_get_post_revisions( $post->ID, array( 'numberposts' => 1 ) );
				$last     = $last ? reset( $last ) : null;
				$throttle = $last && ( time() - strtotime( $last->post_date_gmt . ' UTC' ) ) < 15 * MINUTE_IN_SECONDS;
				if ( $throttle ) {
					remove_action( 'post_updated', 'wp_save_post_revision', 10 );
				}
				update_post_meta( $post->ID, '_dkq_questions', wp_slash( $qjson ) );   // before the update, so a revision includes it
				$rid = wp_update_post( wp_slash( $rarr ), true );
				if ( $throttle ) {
					add_action( 'post_updated', 'wp_save_post_revision', 10, 1 );
				}
			} else {
				$rid = wp_insert_post( wp_slash( $rarr ), true );
				if ( ! is_wp_error( $rid ) ) {
					update_post_meta( $rid, '_dkq_questions', wp_slash( $qjson ) );
				}
			}
			if ( ! is_wp_error( $rid ) ) {
				update_post_meta( (int) $rid, '_dkq_saved_title', get_post_field( 'post_title', (int) $rid ) );
			}
		}
		// Rounds that were removed in the app
		foreach ( $existing as $post ) {
			wp_delete_post( $post->ID, true );
		}

		dkq_bump( $quiz_id );
		return $quiz_id;
	} finally {
		$GLOBALS['dkq_saving'] = false;
	}
}

/* Delete a quiz and its rounds (to the trash, so it can be restored for 30 days) */
function dkq_trash_quiz( $quiz_id ) {
	foreach ( dkq_rounds_of( $quiz_id ) as $r ) {
		wp_trash_post( $r->ID );
	}
	return wp_trash_post( $quiz_id );
}

/* ---------- Edits made in the admin screens count as a change, so the app notices them ---------- */
add_action(
	'save_post_dkq_round',
	function ( $post_id, $post ) {
		if ( $GLOBALS['dkq_saving'] || wp_is_post_revision( $post_id ) || wp_is_post_autosave( $post_id ) || ! $post->post_parent ) {
			return;
		}
		dkq_bump( $post->post_parent );
	},
	20,
	2
);
add_action(
	'save_post_dkq_quiz',
	function ( $post_id ) {
		if ( $GLOBALS['dkq_saving'] || wp_is_post_revision( $post_id ) || wp_is_post_autosave( $post_id ) ) {
			return;
		}
		dkq_bump( $post_id );
	},
	20
);

/* Trashing, restoring or deleting a quiz in the admin screens does the same to its rounds */
add_action(
	'wp_trash_post',
	function ( $post_id ) {
		if ( 'dkq_quiz' === get_post_type( $post_id ) ) {
			foreach ( dkq_rounds_of( $post_id ) as $r ) {
				wp_trash_post( $r->ID );
			}
		}
	}
);
add_action(
	'untrashed_post',
	function ( $post_id ) {
		if ( 'dkq_quiz' !== get_post_type( $post_id ) ) {
			return;
		}
		$rounds = get_posts( array( 'post_type' => 'dkq_round', 'post_parent' => $post_id, 'post_status' => 'trash', 'numberposts' => -1 ) );
		foreach ( $rounds as $r ) {
			wp_untrash_post( $r->ID );
		}
	}
);
add_filter(
	'wp_untrash_post_status',
	function ( $status, $post_id, $previous ) {
		return in_array( get_post_type( $post_id ), array( 'dkq_quiz', 'dkq_round' ), true ) ? 'private' : $status;
	},
	10,
	3
);
add_action(
	'before_delete_post',
	function ( $post_id ) {
		if ( 'dkq_quiz' !== get_post_type( $post_id ) ) {
			return;
		}
		$rounds = get_posts( array( 'post_type' => 'dkq_round', 'post_parent' => $post_id, 'post_status' => 'any', 'numberposts' => -1 ) );
		foreach ( $rounds as $r ) {
			wp_delete_post( $r->ID, true );
		}
	}
);
