<?php
/**
 * Plugin Name: UpkeepCheck Visits
 * Plugin URI: https://upkeepcheck.com/plugins/visits/
 * Description: A simple visit counter that counts real visits only (no bots, no logged-in users). No cookies, and the numbers stay on your site.
 * Version: 1.0.2
 * Requires at least: 6.0
 * Requires PHP: 7.4
 * Author: Upkeep Check
 * Author URI: https://upkeepcheck.com/
 * License: GPL-2.0-or-later
 * License URI: https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain: upkeepcheck-visits
 *
 * @package UpkeepVisits
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

define( 'UPKEEP_VIS_VERSION', '1.0.2' );
define( 'UPKEEP_VIS_OPT', 'upkeep_vis_opts' );
define( 'UPKEEP_VIS_DB', 'upkeep_vis_db' );
define( 'UPKEEP_VIS_CRON', 'upkeep_vis_purge' );
define( 'UPKEEP_VIS_RL', 'upkeep_vis_rl_' );
define( 'UPKEEP_VIS_RL_CRON', 'upkeep_vis_rl_clean' );

/**
 * Table that holds one number per 5 minutes.
 *
 * @return string
 */
function upkeep_vis_table() {
	global $wpdb;
	return $wpdb->prefix . 'upkeep_vis';
}

/**
 * Settings and defaults.
 *
 * @return array
 */
function upkeep_vis_opts() {
	$o = get_option( UPKEEP_VIS_OPT, array() );
	if ( ! is_array( $o ) ) {
		$o = array();
	}
	return array_merge(
		array(
			'days' => 40, // How many days of counts to keep.
			'key'  => '',  // Connect key from an Upkeep Check account. Empty means nothing is shared.
		),
		$o
	);
}

/**
 * Words in a user agent that mark a robot.
 *
 * @param string $ua User agent.
 * @return bool
 */
function upkeep_vis_bot( $ua ) {
	return '' === $ua || (bool) preg_match( '/bot|crawl|spider|slurp|preview|headless|lighthouse|pingdom|uptime/i', $ua );
}

/**
 * Create the table once.
 */
function upkeep_vis_install() {
	global $wpdb;
	require_once ABSPATH . 'wp-admin/includes/upgrade.php';
	$table   = upkeep_vis_table();
	$collate = $wpdb->get_charset_collate();
	// One field a line and two spaces after PRIMARY KEY, as dbDelta() needs.
	$sql = "CREATE TABLE {$table} (
		bucket int(10) unsigned NOT NULL,
		n int(10) unsigned NOT NULL DEFAULT 0,
		PRIMARY KEY  (bucket)
	) {$collate};";
	dbDelta( $sql );
	update_option( UPKEEP_VIS_DB, '1', false );
}
register_activation_hook( __FILE__, 'upkeep_vis_install' );
register_deactivation_hook( __FILE__, function () {
	wp_clear_scheduled_hook( UPKEEP_VIS_CRON );
	wp_clear_scheduled_hook( UPKEEP_VIS_RL_CRON );
	upkeep_vis_rl_clean( true );
} );
/**
 * Remove the rate limit notes (a one way hash of an address) from the options table: the ones that have run out, or all of them.
 * WordPress only removes a run out transient when it is next read, so this runs every hour.
 *
 * @param bool $all True removes every note, run out or not.
 */
function upkeep_vis_rl_clean( $all = false ) {
	global $wpdb;
	$val = $wpdb->esc_like( '_transient_' . UPKEEP_VIS_RL ) . '%';
	$tmo = $wpdb->esc_like( '_transient_timeout_' . UPKEEP_VIS_RL ) . '%';
	if ( $all ) {
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->options} WHERE option_name LIKE %s OR option_name LIKE %s", $val, $tmo ) );
		return;
	}
	// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
	$wpdb->query( $wpdb->prepare( "DELETE a, b FROM {$wpdb->options} a INNER JOIN {$wpdb->options} b ON b.option_name = CONCAT( '_transient_timeout_', SUBSTRING( a.option_name, 12 ) ) WHERE a.option_name LIKE %s AND b.option_name LIKE %s AND b.option_value < %d", $val, $tmo, time() ) );
}
add_action( UPKEEP_VIS_RL_CRON, 'upkeep_vis_rl_clean' );
add_action( 'init', function () {
	if ( '1' !== get_option( UPKEEP_VIS_DB ) ) {
		upkeep_vis_install();
	}
	if ( ! wp_next_scheduled( UPKEEP_VIS_CRON ) ) {
		wp_schedule_event( time() + HOUR_IN_SECONDS, 'daily', UPKEEP_VIS_CRON );
	}
	if ( ! wp_next_scheduled( UPKEEP_VIS_RL_CRON ) ) {
		wp_schedule_event( time() + 10 * MINUTE_IN_SECONDS, 'hourly', UPKEEP_VIS_RL_CRON );
	}
} );
add_action( UPKEEP_VIS_CRON, function () {
	global $wpdb;
	$o = upkeep_vis_opts();
	$t = upkeep_vis_table();
	// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
	$wpdb->query( $wpdb->prepare( "DELETE FROM $t WHERE bucket < %d", time() - max( 2, (int) $o['days'] ) * DAY_IN_SECONDS ) );
} );

/**
 * Add one visit to the current 5 minute bucket, up to a cap per bucket so a flood of fake hits cannot inflate the count.
 */
function upkeep_vis_add() {
	global $wpdb;
	$t   = upkeep_vis_table();
	$b   = (int) ( floor( time() / 300 ) * 300 );
	$cap = max( 1, (int) apply_filters( 'upkeepcheck_visits_bucket_cap', 5000 ) );
	// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
	$done = $wpdb->query( $wpdb->prepare( "UPDATE $t SET n = n + 1 WHERE bucket = %d AND n < %d", $b, $cap ) );
	if ( ! $done ) {
		$prev = $wpdb->suppress_errors( true );
		$ins  = $wpdb->query( $wpdb->prepare( "INSERT INTO $t (bucket, n) VALUES (%d, 1)", $b ) );
		$wpdb->suppress_errors( $prev );
		if ( ! $ins ) {
			$wpdb->query( $wpdb->prepare( "UPDATE $t SET n = n + 1 WHERE bucket = %d AND n < %d", $b, $cap ) );
		}
	}
	// phpcs:enable
}

/**
 * Visits between two times.
 *
 * @param int $from Start (included).
 * @param int $to   End (not included).
 * @return int
 */
function upkeep_vis_sum( $from, $to ) {
	global $wpdb;
	$t = upkeep_vis_table();
	// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
	return (int) $wpdb->get_var( $wpdb->prepare( "SELECT COALESCE(SUM(n),0) FROM $t WHERE bucket >= %d AND bucket < %d", $from, $to ) );
}

/**
 * Today, the last 30 minutes and yesterday, in the site's time zone.
 *
 * @return array
 */
function upkeep_vis_totals() {
	$tz  = wp_timezone();
	$now = time();
	$m0  = ( new DateTime( 'today', $tz ) )->getTimestamp();
	$y0  = ( new DateTime( 'yesterday', $tz ) )->getTimestamp();
	return array(
		'today'     => upkeep_vis_sum( $m0, $now + 600 ),
		'last30'    => upkeep_vis_sum( (int) ( floor( ( $now - 1800 ) / 300 ) * 300 ), $now + 600 ),
		'yesterday' => upkeep_vis_sum( $y0, $m0 ),
		'tz'        => $tz->getName(),
	);
}

// The small script that sends one hit when a real person acts on the page.
add_action( 'wp_enqueue_scripts', function () {
	if ( is_user_logged_in() || is_feed() || is_404() ) {
		return;
	}
	$js = '(function(){addEventListener("load",function(){try{var u=' . wp_json_encode( esc_url_raw( rest_url( 'upkeepcheck-visits/v1/hit' ) ) ) . ';'
		. 'if(navigator.webdriver||!innerWidth||!innerHeight||/bot|crawl|spider|slurp|preview|headless|lighthouse|pingdom|uptime/i.test(navigator.userAgent))return;'
		. 'var K="upk_v",n=Date.now(),s;try{s=JSON.parse(localStorage.getItem(K))}catch(e){}if(!s||n-s.t>18e5)s={t:n,c:0,p:0};s.p++;s.t=n;'
		. 'var sv=function(){try{localStorage.setItem(K,JSON.stringify(s))}catch(e){}},d=0,l=document.visibilityState=="visible"?n:0,T,'
		. 'f=function(){if(s.c)return;s.c=1;sv();clearInterval(T);navigator.sendBeacon(u)};sv();if(s.c)return;'
		. 'var h=0,hu=function(){if(h)return;h=1;s.h=1;sv();if(s.p>1)f()};if(s.p>1&&s.h)return f();'
		. 'document.addEventListener("click",f,{once:true,capture:true});'
		. '["scroll","pointerdown","keydown","touchstart","wheel"].forEach(function(e){addEventListener(e,hu,{passive:true,capture:true})});'
		. 'var mv=0;addEventListener("pointermove",function(e){mv+=Math.abs(e.movementX||0)+Math.abs(e.movementY||0);if(mv>40)hu()},{passive:true,capture:true});'
		. 'document.addEventListener("visibilitychange",function(){var t=Date.now();if(document.visibilityState=="visible")l=t;else if(l){d+=t-l;l=0}});'
		. 'T=setInterval(function(){var t=Date.now();if(h&&(d+(l?t-l:0))>=1e4)f()},1e3)}catch(e){}})})();';
	wp_register_script( 'upkeepcheck-visits', false, array(), UPKEEP_VIS_VERSION, true );
	wp_enqueue_script( 'upkeepcheck-visits' );
	wp_add_inline_script( 'upkeepcheck-visits', $js );
} );

add_action( 'rest_api_init', function () {
	register_rest_route(
		'upkeepcheck-visits/v1',
		'/hit',
		array(
			'methods'             => 'POST',
			'permission_callback' => '__return_true',
			'callback'            => function () {
				$out = new WP_REST_Response( null, 204 );
				$out->header( 'Cache-Control', 'no-store' );
				$ua = isset( $_SERVER['HTTP_USER_AGENT'] ) ? sanitize_text_field( wp_unslash( $_SERVER['HTTP_USER_AGENT'] ) ) : '';
				if ( upkeep_vis_bot( $ua ) || is_user_logged_in() ) {
					return $out;
				}
				$ref = isset( $_SERVER['HTTP_REFERER'] ) ? (string) wp_parse_url( esc_url_raw( wp_unslash( $_SERVER['HTTP_REFERER'] ) ), PHP_URL_HOST ) : '';
				$sfs = isset( $_SERVER['HTTP_SEC_FETCH_SITE'] ) ? sanitize_text_field( wp_unslash( $_SERVER['HTTP_SEC_FETCH_SITE'] ) ) : '';
				$me  = (string) wp_parse_url( home_url(), PHP_URL_HOST );
				if ( '' === $ref || 0 !== strcasecmp( preg_replace( '/^www\./i', '', $ref ), preg_replace( '/^www\./i', '', $me ) ) || 'cross-site' === $sfs ) {
					return $out;
				}
				// At most 20 hits a minute from one address. Only a one way hash of the address is kept. The note runs out 60 seconds
				// after the first hit (later hits never push that back) and the hourly cleanup removes it from the database.
				// REMOTE_ADDR only: a forwarded header such as CF-Connecting-IP can be set by anyone.
				$ip = isset( $_SERVER['REMOTE_ADDR'] ) ? sanitize_text_field( wp_unslash( $_SERVER['REMOTE_ADDR'] ) ) : '';
				$k   = UPKEEP_VIS_RL . md5( $ip . wp_salt() );
				$now = time();
				$rl  = get_transient( $k );
				$rl  = is_array( $rl ) && isset( $rl['c'], $rl['t'] ) && $now - (int) $rl['t'] < 60 ? $rl : array( 'c' => 0, 't' => $now );
				if ( (int) $rl['c'] >= 20 ) {
					return $out;
				}
				$rl['c'] = (int) $rl['c'] + 1;
				set_transient( $k, $rl, max( 1, 60 - ( $now - (int) $rl['t'] ) ) );
				upkeep_vis_add();
				return $out;
			},
		)
	);
	// Only when the owner pasted a connect key from an Upkeep Check account, and not when the older generated counter already answers.
	$o = upkeep_vis_opts();
	if ( 32 === strlen( (string) $o['key'] ) && ! function_exists( 'upkeep_visits_table' ) ) {
		register_rest_route(
			'upkeep/v1',
			'/visits',
			array(
				'methods'             => 'GET',
				'permission_callback' => '__return_true',
				'callback'            => function ( $req ) {
					$o = upkeep_vis_opts();
					if ( ! hash_equals( (string) $o['key'], (string) $req->get_param( 'key' ) ) ) {
						return new WP_REST_Response( array( 'error' => 'forbidden' ), 403 );
					}
					$tot               = upkeep_vis_totals();
					$tot['updated']    = gmdate( 'c' );
					$tot['v']          = UPKEEP_VIS_VERSION;
					$r                 = new WP_REST_Response( $tot, 200 );
					$r->header( 'Cache-Control', 'no-store' );
					$r->header( 'X-LiteSpeed-Cache-Control', 'no-cache' );
					if ( ! defined( 'DONOTCACHEPAGE' ) ) {
						define( 'DONOTCACHEPAGE', true );
					}
					return $r;
				},
			)
		);
	}
} );

add_action( 'admin_menu', function () {
	add_management_page( __( 'Visits', 'upkeepcheck-visits' ), __( 'Visits', 'upkeepcheck-visits' ), 'manage_options', 'upkeepcheck-visits', 'upkeep_vis_page' );
} );
add_filter( 'plugin_action_links_' . plugin_basename( __FILE__ ), function ( $links ) {
	array_unshift( $links, '<a href="' . esc_url( admin_url( 'tools.php?page=upkeepcheck-visits' ) ) . '">' . esc_html__( 'Visits', 'upkeepcheck-visits' ) . '</a>' );
	return $links;
} );

add_action( 'admin_post_upkeep_vis_save', function () {
	if ( ! current_user_can( 'manage_options' ) ) {
		wp_die( esc_html__( 'You do not have permission to do that.', 'upkeepcheck-visits' ), '', array( 'response' => 403 ) );
	}
	check_admin_referer( 'upkeep_vis_save' );
	// phpcs:disable WordPress.Security.NonceVerification.Missing -- checked above.
	$key = isset( $_POST['key'] ) ? preg_replace( '/[^A-Za-z0-9]/', '', sanitize_text_field( wp_unslash( $_POST['key'] ) ) ) : '';
	$o   = array(
		'days' => isset( $_POST['days'] ) ? min( 365, max( 2, absint( wp_unslash( $_POST['days'] ) ) ) ) : 40,
		'key'  => 32 === strlen( $key ) ? $key : '',
	);
	// phpcs:enable
	update_option( UPKEEP_VIS_OPT, $o, false );
	wp_safe_redirect( add_query_arg( array( 'page' => 'upkeepcheck-visits', 'saved' => 1 ), admin_url( 'tools.php' ) ) );
	exit;
} );
add_action( 'admin_post_upkeep_vis_erase', function () {
	if ( ! current_user_can( 'manage_options' ) ) {
		wp_die( esc_html__( 'You do not have permission to do that.', 'upkeepcheck-visits' ), '', array( 'response' => 403 ) );
	}
	check_admin_referer( 'upkeep_vis_erase' );
	global $wpdb;
	$t = upkeep_vis_table();
	// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
	$wpdb->query( $wpdb->prepare( "DELETE FROM $t WHERE bucket >= %d", 0 ) );
	wp_safe_redirect( add_query_arg( array( 'page' => 'upkeepcheck-visits', 'erased' => 1 ), admin_url( 'tools.php' ) ) );
	exit;
} );

/**
 * Visits for each of the last days, newest first, in the site's time zone.
 *
 * @param int $n Number of days.
 * @return array
 */
function upkeep_vis_days( $n ) {
	$tz  = wp_timezone();
	$out = array();
	for ( $i = 0; $i < $n; $i++ ) {
		$a = new DateTime( 'today', $tz );
		if ( $i > 0 ) {
			$a->modify( '-' . $i . ' days' );
		}
		$b     = clone $a;
		$b     = $b->modify( '+1 day' );
		$out[] = array( 'day' => $a->format( 'Y-m-d' ), 'ts' => $a->getTimestamp(), 'n' => upkeep_vis_sum( $a->getTimestamp(), $b->getTimestamp() ) );
	}
	return $out;
}

/**
 * Tools, Visits.
 */
function upkeep_vis_page() {
	if ( ! current_user_can( 'manage_options' ) ) {
		return;
	}
	$o   = upkeep_vis_opts();
	$tot = upkeep_vis_totals();
	$d   = upkeep_vis_days( 14 );
	$max = 1;
	foreach ( $d as $r ) {
		$max = max( $max, $r['n'] );
	}
	// phpcs:disable WordPress.Security.NonceVerification.Recommended -- read only notices.
	$saved  = isset( $_GET['saved'] );
	$erased = isset( $_GET['erased'] );
	// phpcs:enable
	?>
	<div class="wrap upkeep-vis">
		<h1><?php esc_html_e( 'Visits', 'upkeepcheck-visits' ); ?></h1>
		<p><?php esc_html_e( 'A visit counts once a real person has clicked, scrolled, moved the mouse or typed. Robots and logged-in users never count. No cookies are used. To limit repeat hits, a one way hash of the visitor\'s IP address is kept for 60 seconds. A cleanup that runs every hour then removes it.', 'upkeepcheck-visits' ); ?></p>
		<?php if ( $saved ) : ?>
			<div class="notice notice-success is-dismissible"><p><?php esc_html_e( 'Settings saved.', 'upkeepcheck-visits' ); ?></p></div>
		<?php endif; ?>
		<?php if ( $erased ) : ?>
			<div class="notice notice-success is-dismissible"><p><?php esc_html_e( 'All counted visits were erased.', 'upkeepcheck-visits' ); ?></p></div>
		<?php endif; ?>

		<h2>
			<?php
			printf(
				/* translators: %s: time zone name. */
				esc_html__( 'Visits now (days end at midnight, %s)', 'upkeepcheck-visits' ),
				esc_html( $tot['tz'] )
			);
			?>
		</h2>
		<table class="widefat striped" style="max-width:520px">
			<tbody>
				<tr><td><?php esc_html_e( 'In the last 30 minutes', 'upkeepcheck-visits' ); ?></td><td><strong><?php echo esc_html( number_format_i18n( $tot['last30'] ) ); ?></strong></td></tr>
				<tr><td><?php esc_html_e( 'Today so far', 'upkeepcheck-visits' ); ?></td><td><strong><?php echo esc_html( number_format_i18n( $tot['today'] ) ); ?></strong></td></tr>
				<tr><td><?php esc_html_e( 'Yesterday', 'upkeepcheck-visits' ); ?></td><td><strong><?php echo esc_html( number_format_i18n( $tot['yesterday'] ) ); ?></strong></td></tr>
			</tbody>
		</table>

		<h2><?php esc_html_e( 'Visits each day, last 14 days', 'upkeepcheck-visits' ); ?></h2>
		<table class="widefat striped" style="max-width:520px">
			<thead><tr><th><?php esc_html_e( 'Day', 'upkeepcheck-visits' ); ?></th><th><?php esc_html_e( 'Visits', 'upkeepcheck-visits' ); ?></th><th><span class="screen-reader-text"><?php esc_html_e( 'Bar', 'upkeepcheck-visits' ); ?></span></th></tr></thead>
			<tbody>
			<?php foreach ( $d as $r ) : ?>
				<tr>
					<td><?php echo esc_html( wp_date( get_option( 'date_format' ), $r['ts'] ) ); ?></td>
					<td><?php echo esc_html( number_format_i18n( $r['n'] ) ); ?></td>
					<td style="width:40%"><span style="display:block;height:10px;background:#2271b1;width:<?php echo esc_attr( (int) round( 100 * $r['n'] / $max ) ); ?>%"></span></td>
				</tr>
			<?php endforeach; ?>
			</tbody>
		</table>

		<div class="upkeep-pitch" style="max-width:900px;margin:20px 0 24px;padding:14px 20px 16px;background:#f0f6fc;border:1px solid #72aee6;border-left:4px solid #2271b1">
			<h2 style="margin-top:0"><?php esc_html_e( 'See all your sites in one place', 'upkeepcheck-visits' ); ?></h2>
			<p><?php esc_html_e( 'The counting happens on your site. Upkeep Check puts these visits beside your Search Console, Analytics and AdSense numbers for every site you run, on one page, with down alerts. It is a separate free account, and it gives you the key below.', 'upkeepcheck-visits' ); ?></p>
			<p style="margin:12px 0 0">
				<a class="button button-primary" href="<?php echo esc_url( 'https://upkeepcheck.com/app/start?src=plugin-upkeep-visits' ); ?>" target="_blank" rel="noopener"><?php esc_html_e( 'Start free on Upkeep Check', 'upkeepcheck-visits' ); ?></a>
				<a class="button" href="<?php echo esc_url( 'https://upkeepcheck.com/help/connect-wordpress/' ); ?>" target="_blank" rel="noopener"><?php esc_html_e( 'How connecting works', 'upkeepcheck-visits' ); ?></a>
			</p>
		</div>

		<h2><?php esc_html_e( 'Settings', 'upkeepcheck-visits' ); ?></h2>
		<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
			<input type="hidden" name="action" value="upkeep_vis_save">
			<?php wp_nonce_field( 'upkeep_vis_save' ); ?>
			<table class="form-table" role="presentation">
				<tr>
					<th scope="row"><label for="uv-days"><?php esc_html_e( 'Days of counts to keep', 'upkeepcheck-visits' ); ?></label></th>
					<td><input id="uv-days" name="days" type="number" min="2" max="365" class="small-text" value="<?php echo esc_attr( (int) $o['days'] ); ?>">
						<p class="description"><?php esc_html_e( 'Older counts are removed once a day.', 'upkeepcheck-visits' ); ?></p></td>
				</tr>
				<tr>
					<th scope="row"><label for="uv-key"><?php esc_html_e( 'Upkeep Check connect key', 'upkeepcheck-visits' ); ?></label></th>
					<td><input id="uv-key" name="key" type="text" class="regular-text code" autocomplete="off" value="<?php echo esc_attr( $o['key'] ); ?>">
						<p class="description"><?php esc_html_e( 'Optional. Leave empty and nothing leaves your site. With a key from your Upkeep Check account, Upkeep can read these three numbers to show Live and Today next to your Google numbers.', 'upkeepcheck-visits' ); ?>
						<a href="<?php echo esc_url( 'https://upkeepcheck.com/help/visit-counter/' ); ?>" target="_blank" rel="noopener"><?php esc_html_e( 'Where do I get a key?', 'upkeepcheck-visits' ); ?></a></p></td>
				</tr>
			</table>
			<?php submit_button( __( 'Save settings', 'upkeepcheck-visits' ) ); ?>
		</form>

		<h2><?php esc_html_e( 'Erase counted visits', 'upkeepcheck-visits' ); ?></h2>
		<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
			<input type="hidden" name="action" value="upkeep_vis_erase">
			<?php wp_nonce_field( 'upkeep_vis_erase' ); ?>
			<?php submit_button( __( 'Erase all counts', 'upkeepcheck-visits' ), 'delete', 'submit', false ); ?>
		</form>
	</div>
	<?php
}

add_action( 'admin_init', function () {
	if ( function_exists( 'wp_add_privacy_policy_content' ) ) {
		wp_add_privacy_policy_content(
			'UpkeepCheck Visits',
			wp_kses_post( '<p>' . __( 'This site counts visits with UpkeepCheck Visits. It keeps only a number for every 5 minutes. It sets no cookies and stores no names or other details of visitors. To limit repeat hits, a one way hash of the visitor\'s IP address is kept for 60 seconds. A cleanup that runs every hour then removes it. To tell a returning visit within 30 minutes from a new one, the visitor\'s browser keeps a small note in its own local storage; it is never sent to this site as a cookie.', 'upkeepcheck-visits' ) . '</p>' )
		);
	}
} );
