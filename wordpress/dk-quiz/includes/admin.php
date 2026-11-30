<?php
/**
 * Admin screens for Quizzes and Rounds.
 *   Quizzes list: rounds, last saved, and "Open in quiz app".
 *   Quiz screen:  title, start page notes (the editor), and its rounds with links.
 *   Round screen: name, intro (the editor), and a table of questions, answers, notes and extended notes.
 * Changes made here show up in the quiz app (it picks up the newer version when nothing's been changed there).
 */

defined( 'ABSPATH' ) || exit;

function dkq_app_link( $quiz_id ) {
	return home_url( '/' . DKQ_APP_SLUG . '/?open=' . (int) $quiz_id );
}

/* ---------- Quizzes list ---------- */
add_filter(
	'manage_dkq_quiz_posts_columns',
	function ( $cols ) {
		unset( $cols['date'] );
		$cols['dkq_rounds'] = 'Rounds';
		$cols['dkq_saved']  = 'Last saved';
		return $cols;
	}
);
add_action(
	'manage_dkq_quiz_posts_custom_column',
	function ( $col, $id ) {
		if ( 'dkq_rounds' === $col ) {
			echo (int) count( dkq_rounds_of( $id ) );
		} elseif ( 'dkq_saved' === $col ) {
			$t = strtotime( dkq_saved_at( $id ) );
			echo esc_html( $t ? wp_date( 'j M Y, H:i', $t ) : '' );
		}
	},
	10,
	2
);
add_filter(
	'post_row_actions',
	function ( $actions, $post ) {
		if ( 'dkq_quiz' === $post->post_type && 'trash' !== $post->post_status ) {
			$actions = array( 'dkq_open' => '<a href="' . esc_url( dkq_app_link( $post->ID ) ) . '">Open in quiz app</a>' ) + $actions;
			unset( $actions['inline hide-if-no-js'] );   // Quick Edit: status and date don't apply here
		}
		if ( 'dkq_round' === $post->post_type ) {
			unset( $actions['inline hide-if-no-js'] );
		}
		return $actions;
	},
	10,
	2
);

/* ---------- Rounds list: which quiz, and which round ---------- */
add_filter(
	'manage_dkq_round_posts_columns',
	function ( $cols ) {
		unset( $cols['date'] );
		$cols['dkq_quiz'] = 'Quiz';
		$cols['dkq_num']  = 'Round';
		$cols['dkq_qs']   = 'Questions';
		return $cols;
	}
);
add_action(
	'manage_dkq_round_posts_custom_column',
	function ( $col, $id ) {
		$p = get_post( $id );
		if ( 'dkq_quiz' === $col && $p->post_parent ) {
			echo '<a href="' . esc_url( get_edit_post_link( $p->post_parent ) ) . '">' . esc_html( dkq_text( get_the_title( $p->post_parent ) ) ) . '</a>';
		} elseif ( 'dkq_num' === $col ) {
			echo 'R' . ( (int) $p->menu_order + 1 );
		} elseif ( 'dkq_qs' === $col ) {
			$q = json_decode( (string) get_post_meta( $id, '_dkq_questions', true ) );
			echo is_array( $q ) ? count( $q ) : 0;
		}
	},
	10,
	2
);
add_action(
	'pre_get_posts',
	function ( $q ) {
		if ( is_admin() && $q->is_main_query() && 'dkq_round' === $q->get( 'post_type' ) && ! $q->get( 'orderby' ) ) {
			$q->set( 'orderby', array( 'post_parent' => 'DESC', 'menu_order' => 'ASC' ) );
		}
	}
);

/* ---------- Edit screens ---------- */
add_action(
	'add_meta_boxes',
	function () {
		add_meta_box( 'dkq_quiz_rounds', 'Rounds', 'dkq_box_quiz_rounds', 'dkq_quiz', 'normal', 'high' );
		add_meta_box( 'dkq_quiz_app', 'Quiz app', 'dkq_box_quiz_app', 'dkq_quiz', 'side', 'high' );
		add_meta_box( 'dkq_round_questions', 'Questions', 'dkq_box_round_questions', 'dkq_round', 'normal', 'high' );
		add_meta_box( 'dkq_round_quiz', 'Quiz', 'dkq_box_round_quiz', 'dkq_round', 'side', 'high' );
	}
);

/* Explain what the big editor box is for */
add_action(
	'edit_form_after_title',
	function ( $post ) {
		if ( 'dkq_quiz' === $post->post_type ) {
			echo '<p class="description" style="margin:14px 0 6px">Start page notes:</p>';
		} elseif ( 'dkq_round' === $post->post_type ) {
			echo '<p class="description" style="margin:14px 0 6px">Round intro, shown above the questions (optional):</p>';
		}
	}
);

function dkq_box_quiz_app( $post ) {
	echo '<p><a class="button button-primary" href="' . esc_url( dkq_app_link( $post->ID ) ) . '">Open in quiz app</a></p>';
	echo '<p class="description">Teams, scores, the entry fee and the cartwall are changed in the quiz app.</p>';
}

function dkq_box_quiz_rounds( $post ) {
	$rounds = dkq_rounds_of( $post->ID );
	if ( ! $rounds ) {
		echo '<p>No rounds yet. Add them in the quiz app.</p>';
		return;
	}
	echo '<table class="widefat striped" style="max-width:640px"><thead><tr><th style="width:50px">Round</th><th>Name</th><th style="width:90px">Questions</th></tr></thead><tbody>';
	foreach ( $rounds as $i => $r ) {
		$q = json_decode( (string) get_post_meta( $r->ID, '_dkq_questions', true ) );
		echo '<tr><td>R' . ( (int) $i + 1 ) . '</td><td><a href="' . esc_url( get_edit_post_link( $r->ID ) ) . '">' . esc_html( dkq_text( $r->post_title ) ) . '</a></td><td>' . ( is_array( $q ) ? count( $q ) : 0 ) . '</td></tr>';
	}
	echo '</tbody></table><p class="description">Add, remove and reorder rounds in the quiz app, so scores stay with the right round.</p>';
}

function dkq_box_round_quiz( $post ) {
	if ( ! $post->post_parent ) {
		echo '<p>Not part of a quiz.</p>';
		return;
	}
	echo '<p><a href="' . esc_url( get_edit_post_link( $post->post_parent ) ) . '"><strong>' . esc_html( dkq_text( get_the_title( $post->post_parent ) ) ) . '</strong></a>, round ' . ( (int) $post->menu_order + 1 ) . '</p>';
	echo '<p><a class="button" href="' . esc_url( dkq_app_link( $post->post_parent ) ) . '">Open in quiz app</a></p>';
}

function dkq_box_round_questions( $post ) {
	wp_nonce_field( 'dkq_round_' . $post->ID, 'dkq_round_nonce' );
	$q = json_decode( (string) get_post_meta( $post->ID, '_dkq_questions', true ) );
	$q = is_array( $q ) ? $q : array();
	echo '<p class="description">Bold, italic, underline and lists can be written as &lt;b&gt;, &lt;i&gt;, &lt;u&gt; and &lt;ul&gt;&lt;li&gt;; press Enter for a new line.</p>';
	echo '<table class="widefat dkq-qs"><thead><tr><th style="width:34px">#</th><th>Question</th><th>Answer</th><th>Notes</th><th>Extended notes</th><th style="width:84px"></th></tr></thead><tbody>';
	$row = function ( $x ) {
		$f = function ( $k, $v ) {
			// stored as HTML; shown here with line breaks as real new lines
			$v = preg_replace( '#<br\s*/?>#i', "\n", (string) $v );
			return '<td><textarea name="dkq_q[' . $k . '][]" rows="3" style="width:100%">' . esc_textarea( $v ) . '</textarea></td>';
		};
		return '<tr><td class="dkq-n"></td>' . $f( 'q', $x->q ?? '' ) . $f( 'a', $x->a ?? '' ) . $f( 'n', $x->n ?? '' ) . $f( 'x', $x->x ?? '' )
			. '<td><button type="button" class="button-link dkq-up" title="Move up">▲</button> <button type="button" class="button-link dkq-down" title="Move down">▼</button> <button type="button" class="button-link dkq-del" title="Remove" style="color:#b32d2e">✕</button></td></tr>';
	};
	foreach ( $q as $x ) {
		echo $row( $x ); // phpcs:ignore WordPress.Security.EscapeOutput -- escaped above
	}
	echo '</tbody></table>';
	echo '<p><button type="button" class="button dkq-add">+ Add question</button></p>';
	echo '<template id="dkq-row">' . $row( (object) array() ) . '</template>'; // phpcs:ignore WordPress.Security.EscapeOutput
	?>
	<script>
	(function () {
		const tb = document.querySelector('.dkq-qs tbody');
		const num = () => tb.querySelectorAll('tr').forEach((tr, i) => tr.querySelector('.dkq-n').textContent = i + 1);
		document.querySelector('.dkq-add').onclick = () => { tb.appendChild(document.getElementById('dkq-row').content.firstElementChild.cloneNode(true)); num(); tb.lastElementChild.querySelector('textarea').focus(); };
		tb.addEventListener('click', e => {
			const tr = e.target.closest('tr'); if (!tr) return;
			if (e.target.classList.contains('dkq-del')) { tr.remove(); num(); }
			if (e.target.classList.contains('dkq-up') && tr.previousElementSibling) { tb.insertBefore(tr, tr.previousElementSibling); num(); }
			if (e.target.classList.contains('dkq-down') && tr.nextElementSibling) { tb.insertBefore(tr.nextElementSibling, tr); num(); }
		});
		num();
	})();
	</script>
	<?php
}

/* Save the questions table */
add_action(
	'pre_post_update',   // before the update, so the old version WordPress keeps of the round includes the new questions
	function ( $post_id ) {
		if ( $GLOBALS['dkq_saving'] || 'dkq_round' !== get_post_type( $post_id ) || ! isset( $_POST['dkq_round_nonce'] ) || wp_is_post_revision( $post_id ) || wp_is_post_autosave( $post_id ) ) {
			return;
		}
		if ( ! wp_verify_nonce( sanitize_text_field( wp_unslash( $_POST['dkq_round_nonce'] ) ), 'dkq_round_' . $post_id ) || ! current_user_can( 'edit_post', $post_id ) ) {
			return;
		}
		$in   = isset( $_POST['dkq_q'] ) && is_array( $_POST['dkq_q'] ) ? wp_unslash( $_POST['dkq_q'] ) : array(); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput -- each field goes through dkq_kses below
		$n    = isset( $in['q'] ) ? count( (array) $in['q'] ) : 0;
		$list = array();
		$html = function ( $v ) {
			$v = str_replace( array( "\r\n", "\r" ), "\n", trim( (string) $v ) );
			return dkq_kses( str_replace( "\n", '<br>', $v ) );
		};
		for ( $i = 0; $i < $n; $i++ ) {
			$x = (object) array(
				'q' => $html( $in['q'][ $i ] ?? '' ),
				'a' => $html( $in['a'][ $i ] ?? '' ),
				'n' => $html( $in['n'][ $i ] ?? '' ),
				'x' => $html( $in['x'][ $i ] ?? '' ),
			);
			if ( '' !== $x->q . $x->a . $x->n . $x->x ) {
				$list[] = $x;
			}
		}
		update_post_meta( $post_id, '_dkq_questions', wp_slash( dkq_json( $list ) ) );
	}
);

/* Quiz and round posts are always private */
add_filter(
	'wp_insert_post_data',
	function ( $data ) {
		if ( in_array( $data['post_type'], array( 'dkq_quiz', 'dkq_round' ), true ) && ! in_array( $data['post_status'], array( 'trash', 'auto-draft', 'inherit' ), true ) ) {
			$data['post_status'] = 'private';
		}
		return $data;
	}
);
