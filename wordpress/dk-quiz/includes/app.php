<?php
/**
 * Serves the quiz pages at /quiz/:
 *   /quiz/                           start page (start.html)
 *   /quiz/quiz.html                  rounds and round pages
 *   /quiz/quiz_files/scoreboard.html, leaderboard.html, cartwall.html, and their sounds and pictures
 *
 * The pages are the same files as the stand-alone version, kept in the plugin's app/ folder. Pages need you to be
 * signed in (you're sent to the WordPress sign-in page otherwise); each page is given its connection details
 * (window.DKQ) so quiz_files/library.js can save to this site.
 */

defined( 'ABSPATH' ) || exit;

add_action( 'init', 'dkq_app_rewrite' );
function dkq_app_rewrite() {
	add_rewrite_tag( '%dkq_app%', '(.+)' );
	add_rewrite_rule( '^' . DKQ_APP_SLUG . '/?$', 'index.php?dkq_app=start.html', 'top' );
	add_rewrite_rule( '^' . DKQ_APP_SLUG . '/(.+)$', 'index.php?dkq_app=$matches[1]', 'top' );
}

/* Leave /quiz/quiz.html etc. as they are (no added trailing slash) */
add_filter(
	'redirect_canonical',
	function ( $redirect ) {
		return get_query_var( 'dkq_app' ) ? false : $redirect;
	}
);

add_action( 'template_redirect', 'dkq_app_serve', 0 );
function dkq_app_serve() {
	$rel = get_query_var( 'dkq_app' );
	if ( ! $rel ) {
		return;
	}
	$rel = rawurldecode( (string) $rel );
	// /quiz needs its trailing slash, or the page's links (quiz.html, quiz_files/…) point outside the app
	$path = (string) wp_parse_url( $_SERVER['REQUEST_URI'] ?? '', PHP_URL_PATH );
	if ( 'start.html' === $rel && ! str_ends_with( $path, '/' ) && ! str_ends_with( $path, '.html' ) ) {
		$query = (string) wp_parse_url( $_SERVER['REQUEST_URI'] ?? '', PHP_URL_QUERY );
		wp_safe_redirect( home_url( '/' . DKQ_APP_SLUG . '/' ) . ( '' !== $query ? '?' . $query : '' ), 301 );
		exit;
	}
	if ( str_contains( $rel, '..' ) || str_contains( $rel, '\\' ) || str_starts_with( $rel, '/' ) || str_contains( $rel, "\0" ) ) {
		dkq_app_404();
	}
	$base = realpath( DKQ_APP_DIR );
	$file = realpath( DKQ_APP_DIR . $rel );
	if ( ! $base || ! $file || ! str_starts_with( $file, $base . DIRECTORY_SEPARATOR ) || ! is_file( $file ) ) {
		dkq_app_404();
	}
	$ext = strtolower( pathinfo( $file, PATHINFO_EXTENSION ) );

	if ( 'html' === $ext ) {
		if ( ! is_user_logged_in() ) {
			auth_redirect();   // to the sign-in page, and back here afterwards
		}
		if ( ! current_user_can( 'edit_dkq_quizzes' ) ) {
			wp_die( 'Your account can’t run quizzes. Ask the site owner to give it the Quizmaster role.', 'Quiz', array( 'response' => 403 ) );
		}
		$user = wp_get_current_user();
		$cfg  = array(
			'rest'    => esc_url_raw( rest_url( 'dkq/v1/' ) ),
			'nonce'   => wp_create_nonce( 'wp_rest' ),
			'ajax'    => admin_url( 'admin-ajax.php' ),
			'user'    => array( 'id' => (string) $user->ID, 'email' => $user->user_email, 'name' => $user->display_name ),
			'logout'  => wp_logout_url( home_url( '/' ) ),
			'profile' => admin_url( 'profile.php' ),
			'admin'   => admin_url( 'edit.php?post_type=dkq_quiz' ),
			'home'    => home_url( '/' ),
		);
		$html = file_get_contents( $file );
		$tag  = '<script>window.DKQ=' . wp_json_encode( $cfg, JSON_UNESCAPED_SLASHES | JSON_HEX_TAG | JSON_HEX_AMP ) . ';</script>';
		$html = preg_replace( '/<head>/i', '<head>' . "\n" . $tag, $html, 1 );
		status_header( 200 );
		nocache_headers();
		header( 'Content-Type: text/html; charset=utf-8' );
		header( 'X-Robots-Tag: noindex, nofollow' );
		echo $html; // phpcs:ignore WordPress.Security.EscapeOutput -- the app's own page
		exit;
	}

	$types = array(
		'js'   => 'text/javascript; charset=utf-8',
		'css'  => 'text/css; charset=utf-8',
		'json' => 'application/json',
		'wav'  => 'audio/wav',
		'mp3'  => 'audio/mpeg',
		'jpg'  => 'image/jpeg',
		'jpeg' => 'image/jpeg',
		'png'  => 'image/png',
		'svg'  => 'image/svg+xml',
		'ico'  => 'image/x-icon',
		'otf'  => 'font/otf',
		'ttf'  => 'font/ttf',
		'woff' => 'font/woff',
		'woff2' => 'font/woff2',
	);
	if ( ! isset( $types[ $ext ] ) ) {
		dkq_app_404();
	}
	$mtime = filemtime( $file );
	$etag  = '"' . md5( $file . $mtime . filesize( $file ) ) . '"';
	header( 'Cache-Control: private, max-age=300' );
	header( 'Last-Modified: ' . gmdate( 'D, d M Y H:i:s', $mtime ) . ' GMT' );
	header( 'ETag: ' . $etag );
	if ( ( $_SERVER['HTTP_IF_NONE_MATCH'] ?? '' ) === $etag ) {
		status_header( 304 );
		exit;
	}
	$size = filesize( $file );
	header( 'Content-Type: ' . $types[ $ext ] );
	header( 'Accept-Ranges: bytes' );
	// Byte ranges, so sounds can be started part-way through (the countdown sound jumps to the right second)
	if ( preg_match( '/^bytes=(\d*)-(\d*)$/', (string) ( $_SERVER['HTTP_RANGE'] ?? '' ), $m ) && ( '' !== $m[1] || '' !== $m[2] ) ) {
		if ( '' === $m[1] ) {
			$start = max( 0, $size - (int) $m[2] );
			$end   = $size - 1;
		} else {
			$start = (int) $m[1];
			$end   = '' === $m[2] ? $size - 1 : min( (int) $m[2], $size - 1 );
		}
		if ( $start > $end || $start >= $size ) {
			status_header( 416 );
			header( "Content-Range: bytes */$size" );
			exit;
		}
		status_header( 206 );
		header( "Content-Range: bytes $start-$end/$size" );
		header( 'Content-Length: ' . ( $end - $start + 1 ) );
		$fh = fopen( $file, 'rb' );
		fseek( $fh, $start );
		$left = $end - $start + 1;
		while ( $left > 0 && ! feof( $fh ) ) {
			$chunk = fread( $fh, min( 65536, $left ) );
			echo $chunk; // phpcs:ignore WordPress.Security.EscapeOutput -- file bytes
			$left -= strlen( $chunk );
		}
		fclose( $fh );
		exit;
	}
	status_header( 200 );
	header( 'Content-Length: ' . $size );
	readfile( $file );
	exit;
}

function dkq_app_404() {
	status_header( 404 );
	nocache_headers();
	echo 'Not found';
	exit;
}

/* Quizmasters go straight to the quiz app after signing in (administrators keep the usual dashboard) */
add_filter(
	'login_redirect',
	function ( $to, $requested, $user ) {
		if ( $user instanceof WP_User && ! $user->has_cap( 'manage_options' ) && $user->has_cap( 'edit_dkq_quizzes' )
			&& ( '' === $requested || admin_url() === $requested ) ) {
			return home_url( '/' . DKQ_APP_SLUG . '/' );
		}
		return $to;
	},
	10,
	3
);

/* A "Quiz app" link in the admin bar, for getting back to the app from the admin screens */
add_action(
	'admin_bar_menu',
	function ( $bar ) {
		if ( current_user_can( 'edit_dkq_quizzes' ) ) {
			$bar->add_node( array( 'id' => 'dkq-app', 'title' => 'Quiz app', 'href' => home_url( '/' . DKQ_APP_SLUG . '/' ) ) );
		}
	},
	80
);
