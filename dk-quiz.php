<?php
/**
 * Plugin Name:       Dave Knottleys Quiz
 * Description:       Runs quiz nights from the browser: questions, scoreboard, projector leaderboard and cartwall, with each quizmaster's quizzes kept privately on this site. The quiz app is at /quiz/.
 * Version:           1.0.3
 * Requires at least: 6.5
 * Requires PHP:      8.0
 * Author:            Dave Knottley
 * License:           GPL-2.0-or-later
 * Text Domain:       dk-quiz
 */

defined( 'ABSPATH' ) || exit;

define( 'DKQ_VERSION', '1.0.3' );
define( 'DKQ_FILE', __FILE__ );
define( 'DKQ_DIR', plugin_dir_path( __FILE__ ) );
define( 'DKQ_URL', plugin_dir_url( __FILE__ ) );
define( 'DKQ_APP_DIR', DKQ_DIR . 'app/' );   // the quiz pages (start.html, quiz.html, quiz_files/…), copied in by the build
define( 'DKQ_APP_SLUG', 'quiz' );            // the app lives at /quiz/

require_once DKQ_DIR . 'includes/content.php';   // Quiz and Round content types, the Quizmaster role
require_once DKQ_DIR . 'includes/store.php';     // reading and writing a whole quiz
require_once DKQ_DIR . 'includes/rest.php';      // the library API the pages use
require_once DKQ_DIR . 'includes/app.php';       // serving the pages at /quiz/
require_once DKQ_DIR . 'includes/admin.php';     // admin screens

register_activation_hook( __FILE__, 'dkq_activate' );
register_deactivation_hook( __FILE__, 'dkq_deactivate' );

function dkq_activate() {
	dkq_register_content();
	dkq_add_roles();
	dkq_app_rewrite();
	flush_rewrite_rules();
	dkq_create_front_page();
}

function dkq_deactivate() {
	flush_rewrite_rules();
	// Quizzes, rounds and the Quizmaster role are left in place, so nothing is lost if the plugin is switched back on.
}

/**
 * A simple public home page with a "Quizmaster sign in" button. Only made once, and only made the site's
 * front page while the site still shows its latest posts there (so an existing home page is never replaced).
 */
function dkq_create_front_page() {
	$existing = (int) get_option( 'dkq_front_page_id' );
	if ( $existing && get_post( $existing ) ) {
		return;
	}
	$quiz_url = home_url( '/' . DKQ_APP_SLUG . '/' );
	$content  = '<!-- wp:heading {"textAlign":"center","level":1} -->' . "\n"
		. '<h1 class="wp-block-heading has-text-align-center">Dave Knottleys’ Quiz</h1>' . "\n"
		. '<!-- /wp:heading -->' . "\n\n"
		. '<!-- wp:paragraph {"align":"center"} -->' . "\n"
		. '<p class="has-text-align-center">Quiz nights. More here soon.</p>' . "\n"
		. '<!-- /wp:paragraph -->' . "\n\n"
		. '<!-- wp:buttons {"layout":{"type":"flex","justifyContent":"center"}} -->' . "\n"
		. '<div class="wp-block-buttons"><!-- wp:button -->' . "\n"
		. '<div class="wp-block-button"><a class="wp-block-button__link wp-element-button" href="' . esc_url( $quiz_url ) . '">Quizmaster sign in</a></div>' . "\n"
		. '<!-- /wp:button --></div>' . "\n"
		. '<!-- /wp:buttons -->';
	$id = wp_insert_post(
		array(
			'post_type'    => 'page',
			'post_status'  => 'publish',
			'post_title'   => 'Home',
			'post_name'    => 'home',
			'post_content' => $content,
		)
	);
	if ( ! $id || is_wp_error( $id ) ) {
		return;
	}
	update_option( 'dkq_front_page_id', $id );
	if ( 'posts' === get_option( 'show_on_front' ) ) {
		update_option( 'show_on_front', 'page' );
		update_option( 'page_on_front', $id );
	}
}
