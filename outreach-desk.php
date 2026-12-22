<?php
/**
 * Plugin Name: Outreach Desk
 * Description: A tracker for the emails and letters you send to organizations: what you asked, what was addressed, whether they replied, and when the next reply is due. Visitors see the desk read-only; only you get the add/edit controls. Use the shortcode [outreach_desk].
 * Version: 1.3.1
 * Author: Claude Sonnet 5.5
 * Author URI: https://projectsolien.com
 * Desk edits and maintenance: Muse
 * Requires at least: 5.8
 * Requires PHP: 7.4
 * License: GPL-2.0-or-later
 * Text Domain: outreach-desk
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class Outreach_Desk {

	const VERSION = '1.3.1';
	const CPT     = 'od_thread';
	const META    = '_od_data';
	const NS      = 'outreach-desk/v1';
	const OPT     = 'outreach_desk_settings';
	const CRON    = 'outreach_desk_digest';

	const CHANNELS  = array( 'email', 'letter', 'phone', 'in-person', 'web-form', 'other' );
	const EVENTS    = array( 'sent', 'followup', 'reply', 'call', 'meeting', 'note' );
	const ASK_STATE = array( 'open', 'partial', 'addressed', 'declined' );

	/** @var Outreach_Desk|null */
	private static $instance = null;

	/** @var bool Whether the page config block has been printed already. */
	private $localized = false;

	public static function init() {
		if ( null === self::$instance ) {
			self::$instance = new self();
		}
		return self::$instance;
	}

	private function __construct() {
		add_action( 'init', array( $this, 'register_post_type' ) );
		add_action( 'rest_api_init', array( $this, 'register_routes' ) );
		// Register on init, not wp_enqueue_scripts: block themes render the page
		// content (and so this shortcode) before wp_enqueue_scripts fires, and a
		// script that is not registered yet silently loses its localized data.
		add_action( 'init', array( $this, 'register_assets' ), 20 );
		add_shortcode( 'outreach_desk', array( $this, 'shortcode' ) );

		// Daily reminder email (off until the owner switches it on in the desk).
		add_action( self::CRON, array( $this, 'cron_digest' ) );
		add_action( 'init', array( $this, 'ensure_schedule' ), 30 );
	}

	public static function on_deactivate() {
		wp_clear_scheduled_hook( self::CRON );
	}

	/* ------------------------------------------------------------------
	 * Storage: a private custom post type. It has no public URL, no admin
	 * screen, no REST route of its own, and is excluded from search, feeds
	 * and sitemaps. The only way in or out is this plugin's REST routes.
	 * ---------------------------------------------------------------- */

	public function register_post_type() {
		register_post_type(
			self::CPT,
			array(
				'label'               => 'Outreach threads',
				'public'              => false,
				'publicly_queryable'  => false,
				'exclude_from_search' => true,
				'show_ui'             => false,
				'show_in_menu'        => false,
				'show_in_nav_menus'   => false,
				'show_in_rest'        => false,
				'has_archive'         => false,
				'rewrite'             => false,
				'query_var'           => false,
				'can_export'          => true,
				'supports'            => array( 'title' ),
			)
		);
	}

	/* ------------------------------------------------------------------
	 * Who may edit. Default: administrators. Change with a filter:
	 *   add_filter( 'outreach_desk_capability', fn() => 'edit_pages' );
	 * ---------------------------------------------------------------- */

	private function capability() {
		return apply_filters( 'outreach_desk_capability', 'manage_options' );
	}

	public function can_edit() {
		return current_user_can( $this->capability() );
	}

	/* ------------------------------------------------------------------
	 * Front end: shortcode + assets
	 * ---------------------------------------------------------------- */

	public function register_assets() {
		$base = plugin_dir_url( __FILE__ );
		wp_register_style( 'outreach-desk', $base . 'assets/desk.css', array(), self::VERSION );
		wp_register_script( 'outreach-desk', $base . 'assets/desk.js', array(), self::VERSION, true );
	}

	public function shortcode( $atts ) {
		$a = shortcode_atts(
			array(
				'title' => 'Outreach Desk',
				'intro' => '',
			),
			$atts,
			'outreach_desk'
		);

		$can = $this->can_edit();

		if ( ! wp_script_is( 'outreach-desk', 'registered' ) ) {
			$this->register_assets();
		}

		// The write nonce only exists for people who may edit. Anyone else
		// (including a cached copy of this page) gets none and stays read-only.
		wp_enqueue_style( 'outreach-desk' );
		wp_enqueue_script( 'outreach-desk' );
		if ( ! $this->localized ) {
			$this->localized = true; // two desks on one page share one config block.
			wp_localize_script(
				'outreach-desk',
				'OUTREACH_DESK',
				array(
					'rest'  => esc_url_raw( rest_url( self::NS . '/' ) ),
					'nonce' => $can ? wp_create_nonce( 'wp_rest' ) : '',
					// Lets the page fetch a fresh nonce if the owner leaves it open for a day.
					'ajax'  => $can ? esc_url_raw( admin_url( 'admin-ajax.php' ) ) : '',
				)
			);
		}

		// Remember where the desk lives so the reminder email can link to it.
		if ( $can && is_singular() ) {
			$here = get_permalink();
			$set  = $this->settings();
			if ( $here && $here !== $set['desk_url'] ) {
				$set['desk_url'] = esc_url_raw( $here );
				update_option( self::OPT, $set, false );
			}
		}

		if ( $can && ! defined( 'DONOTCACHEPAGE' ) ) {
			define( 'DONOTCACHEPAGE', true ); // tell page-cache plugins not to store the editor's copy.
		}

		return sprintf(
			'<div class="odesk" data-title="%s" data-intro="%s"></div><noscript><p>The Outreach Desk needs JavaScript turned on.</p></noscript>',
			esc_attr( $a['title'] ),
			esc_attr( $a['intro'] )
		);
	}

	/* ------------------------------------------------------------------
	 * REST routes
	 *
	 *  GET    /threads        everyone. Visitors get only public threads, with
	 *                         private fields removed. Editors get everything.
	 *  POST   /threads        editors only: create
	 *  POST   /threads/{id}   editors only: update (PUT/PATCH also accepted)
	 *  DELETE /threads/{id}   editors only: move to trash
	 *  GET    /export         editors only: everything, for backup
	 *
	 * Hiding buttons in the page is cosmetic. THESE permission callbacks are
	 * what actually keep visitors out.
	 * ---------------------------------------------------------------- */

	public function register_routes() {
		register_rest_route(
			self::NS,
			'/threads',
			array(
				array(
					'methods'             => WP_REST_Server::READABLE,
					'callback'            => array( $this, 'rest_list' ),
					'permission_callback' => '__return_true', // intentionally public; output is filtered per viewer.
				),
				array(
					'methods'             => WP_REST_Server::CREATABLE,
					'callback'            => array( $this, 'rest_create' ),
					'permission_callback' => array( $this, 'can_edit' ),
				),
			)
		);

		register_rest_route(
			self::NS,
			'/threads/(?P<id>\d+)',
			array(
				array(
					'methods'             => WP_REST_Server::EDITABLE,
					'callback'            => array( $this, 'rest_update' ),
					'permission_callback' => array( $this, 'can_edit' ),
				),
				array(
					'methods'             => WP_REST_Server::DELETABLE,
					'callback'            => array( $this, 'rest_delete' ),
					'permission_callback' => array( $this, 'can_edit' ),
				),
			)
		);

		register_rest_route(
			self::NS,
			'/export',
			array(
				'methods'             => WP_REST_Server::READABLE,
				'callback'            => array( $this, 'rest_export' ),
				'permission_callback' => array( $this, 'can_edit' ),
			)
		);

		register_rest_route(
			self::NS,
			'/settings',
			array(
				array(
					'methods'             => WP_REST_Server::READABLE,
					'callback'            => array( $this, 'rest_settings_get' ),
					'permission_callback' => array( $this, 'can_edit' ),
				),
				array(
					'methods'             => WP_REST_Server::CREATABLE,
					'callback'            => array( $this, 'rest_settings_save' ),
					'permission_callback' => array( $this, 'can_edit' ),
				),
			)
		);

		register_rest_route(
			self::NS,
			'/settings/test',
			array(
				'methods'             => WP_REST_Server::CREATABLE,
				'callback'            => array( $this, 'rest_settings_test' ),
				'permission_callback' => array( $this, 'can_edit' ),
			)
		);
	}

	private function respond( $data, $status = 200 ) {
		$res = new WP_REST_Response( $data, $status );
		$res->header( 'Cache-Control', 'no-store, max-age=0' );
		return $res;
	}

	public function rest_list() {
		$can     = $this->can_edit();
		$threads = array();

		foreach ( $this->all_posts() as $post ) {
			$t = $this->load( $post );
			if ( $can ) {
				$threads[] = $t;
			} else {
				$pub = $this->public_projection( $t );
				if ( $pub ) {
					$threads[] = $pub;
				}
			}
		}

		return $this->respond(
			array(
				'can_edit' => $can,
				'today'    => wp_date( 'Y-m-d' ), // site timezone, so "overdue" agrees for everyone.
				'threads'  => $threads,
			)
		);
	}

	public function rest_export() {
		$out = array();
		foreach ( $this->all_posts() as $post ) {
			$out[] = $this->load( $post );
		}
		return $this->respond(
			array(
				'exported_at' => gmdate( 'c' ),
				'site'        => home_url(),
				'threads'     => $out,
			)
		);
	}

	public function rest_create( WP_REST_Request $req ) {
		$body = $req->get_json_params();
		if ( ! is_array( $body ) ) {
			return new WP_Error( 'od_bad_body', 'Send JSON.', array( 'status' => 400 ) );
		}
		$data = $this->clean( $body, null );
		if ( '' === $data['organization'] ) {
			return new WP_Error( 'od_need_org', 'An organization name is required.', array( 'status' => 400 ) );
		}
		$data['rev'] = 1;

		$id = wp_insert_post(
			wp_slash(
				array(
					'post_type'    => self::CPT,
					'post_status'  => 'publish',
					'post_title'   => $data['organization'],
					'post_content' => '',
				)
			),
			true
		);
		if ( is_wp_error( $id ) ) {
			return $id;
		}
		$this->save_meta( $id, $data );

		return $this->respond( $this->load( get_post( $id ) ), 201 );
	}

	public function rest_update( WP_REST_Request $req ) {
		$post = $this->get_thread_post( (int) $req['id'] );
		if ( ! $post ) {
			return new WP_Error( 'od_not_found', 'No such thread.', array( 'status' => 404 ) );
		}
		$body = $req->get_json_params();
		if ( ! is_array( $body ) ) {
			return new WP_Error( 'od_bad_body', 'Send JSON.', array( 'status' => 400 ) );
		}

		$prev = $this->load( $post );

		// Two tabs open? Don't silently overwrite the newer save.
		if ( (int) ( $body['rev'] ?? -1 ) !== (int) $prev['rev'] ) {
			return $this->respond(
				array(
					'code'    => 'od_conflict',
					'message' => 'This thread was changed somewhere else. Reloaded the latest version.',
					'thread'  => $prev,
				),
				409
			);
		}

		$data = $this->clean( $body, $prev );
		if ( '' === $data['organization'] ) {
			return new WP_Error( 'od_need_org', 'An organization name is required.', array( 'status' => 400 ) );
		}
		$data['rev'] = (int) $prev['rev'] + 1;

		wp_update_post(
			wp_slash(
				array(
					'ID'         => $post->ID,
					'post_title' => $data['organization'],
				)
			)
		);
		$this->save_meta( $post->ID, $data );

		return $this->respond( $this->load( get_post( $post->ID ) ) );
	}

	public function rest_delete( WP_REST_Request $req ) {
		$post = $this->get_thread_post( (int) $req['id'] );
		if ( ! $post ) {
			return new WP_Error( 'od_not_found', 'No such thread.', array( 'status' => 404 ) );
		}
		wp_trash_post( $post->ID ); // recoverable from the database for 30 days; Export first if it matters.
		return $this->respond( array( 'deleted' => true, 'id' => $post->ID ) );
	}

	/* ------------------------------------------------------------------
	 * Loading and saving
	 * ---------------------------------------------------------------- */

	private function all_posts() {
		return get_posts(
			array(
				'post_type'        => self::CPT,
				'post_status'      => 'publish',
				'numberposts'      => 500,
				'orderby'          => 'date',
				'order'            => 'DESC',
				'no_found_rows'    => true,
				'suppress_filters' => true,
			)
		);
	}

	private function get_thread_post( $id ) {
		$post = get_post( $id );
		if ( $post && self::CPT === $post->post_type && 'publish' === $post->post_status ) {
			return $post;
		}
		return null;
	}

	private function load( $post ) {
		$raw  = get_post_meta( $post->ID, self::META, true );
		$data = is_string( $raw ) ? json_decode( $raw, true ) : null;
		$data = $this->clean( is_array( $data ) ? $data : array(), null );

		$data['id']       = (int) $post->ID;
		$data['created']  = get_post_time( 'c', true, $post );
		$data['modified'] = get_post_modified_time( 'c', true, $post );
		return $data;
	}

	private function save_meta( $post_id, array $data ) {
		unset( $data['id'], $data['created'], $data['modified'] );
		$json = wp_json_encode( $data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES );
		update_post_meta( $post_id, self::META, wp_slash( $json ) ); // update_post_meta strips slashes; keep the JSON's own.
	}

	/* ------------------------------------------------------------------
	 * What a visitor may see
	 *
	 * A thread appears publicly only if you switched "Show on public desk"
	 * on AND it has at least one real (non-voided) event. Contact name,
	 * contact email, private notes and per-event private notes never leave
	 * the server for visitors.
	 * ---------------------------------------------------------------- */

	private function public_projection( array $t ) {
		if ( empty( $t['public'] ) ) {
			return null;
		}
		$events = array();
		foreach ( $t['events'] as $e ) {
			if ( ! empty( $e['voided'] ) ) {
				continue;
			}
			unset( $e['private_note'], $e['voided'], $e['void_reason'] );
			$events[] = $e;
		}
		if ( ! $events ) {
			return null; // nothing sent yet: still a draft.
		}
		$t['events'] = $events;
		unset( $t['contact_name'], $t['contact_email'], $t['private_notes'], $t['rev'], $t['public'] );
		$t['public'] = true;
		return $t;
	}

	/* ------------------------------------------------------------------
	 * What state is a thread in? This is the same rule the page uses
	 * (assets/desk.js, derive()), written as pure functions so both can be
	 * tested against each other. Dates are plain Y-m-d strings.
	 * ---------------------------------------------------------------- */

	public static function ymd_ts( $s ) {
		return ( is_string( $s ) && preg_match( '/^\d{4}-\d{2}-\d{2}$/', $s ) ) ? (int) strtotime( $s . ' 00:00:00 UTC' ) : 0;
	}

	public static function diff_days( $a, $b ) {
		return (int) round( ( self::ymd_ts( $a ) - self::ymd_ts( $b ) ) / 86400 );
	}

	public static function add_days( $ymd, $n, $business ) {
		$ts = self::ymd_ts( $ymd );
		if ( ! $ts ) {
			return '';
		}
		if ( ! $business ) {
			return gmdate( 'Y-m-d', $ts + $n * 86400 );
		}
		$c = 0;
		while ( $c < $n ) {
			$ts += 86400;
			$w   = (int) gmdate( 'w', $ts );
			if ( 0 !== $w && 6 !== $w ) {
				$c++;
			}
		}
		return gmdate( 'Y-m-d', $ts );
	}

	/**
	 * @return array{state:string,last:?array,expected:string,days_left:?int,open_asks:string[]}
	 */
	public static function derive( array $t, $today ) {
		$rows = array();
		$i    = 0;
		foreach ( ( $t['events'] ?? array() ) as $e ) {
			if ( empty( $e['voided'] ) ) {
				$rows[] = array( (string) ( $e['date'] ?? '' ), $i++, $e );
			}
		}
		usort(
			$rows,
			function ( $a, $b ) {
				$c = strcmp( $a[0], $b[0] );
				return 0 !== $c ? $c : ( $a[1] <=> $b[1] ); // same-day events keep the order they were logged in.
			}
		);
		$last = null;
		foreach ( $rows as $r ) {
			if ( in_array( $r[2]['type'] ?? '', array( 'sent', 'followup', 'reply' ), true ) ) {
				$last = $r[2];
			}
		}
		$open = array();
		foreach ( ( $t['asks'] ?? array() ) as $a ) {
			if ( in_array( $a['status'] ?? 'open', array( 'open', 'partial' ), true ) ) {
				$open[] = (string) $a['text'];
			}
		}
		$d = array( 'state' => 'draft', 'last' => $last, 'expected' => '', 'days_left' => null, 'open_asks' => $open );
		if ( ! empty( $t['closed'] ) ) {
			$d['state'] = 'closed';
			return $d;
		}
		if ( ! $last ) {
			return $d;
		}
		if ( 'reply' === $last['type'] ) {
			$d['state'] = 'replied';
			return $d;
		}
		$ov = $t['expected_override'] ?? '';
		if ( '' !== $ov && self::diff_days( $ov, $last['date'] ) >= 0 ) {
			$d['expected'] = $ov;
		} else {
			$win           = (int) ( $t['window_days'] ?? 7 );
			$d['expected'] = self::add_days( $last['date'], $win > 0 ? $win : 7, ( $t['business_days'] ?? true ) !== false );
		}
		$d['days_left'] = self::diff_days( $d['expected'], $today );
		$d['state']     = $d['days_left'] < 0 ? 'overdue' : 'waiting';
		return $d;
	}

	/* ------------------------------------------------------------------
	 * Daily reminder email. Off by default. When on, a single WordPress
	 * cron event is scheduled for the chosen hour in the SITE's time zone and
	 * re-scheduled after each run (so daylight-saving changes don't drift it).
	 * It only sends when something is overdue or about to be, and never
	 * includes contact details.
	 * ---------------------------------------------------------------- */

	private function settings() {
		$def = array( 'digest' => false, 'email' => '', 'hour' => 7, 'soon_days' => 2, 'desk_url' => '', 'last_sent' => '' );
		$cur = get_option( self::OPT, array() );
		return array_merge( $def, is_array( $cur ) ? array_intersect_key( $cur, $def ) : array() );
	}

	private function settings_view() {
		$s    = $this->settings();
		$next = wp_next_scheduled( self::CRON );
		return array(
			'digest'    => (bool) $s['digest'],
			'email'     => '' !== $s['email'] ? $s['email'] : (string) get_option( 'admin_email' ),
			'hour'      => (int) $s['hour'],
			'soon_days' => (int) $s['soon_days'],
			'next_run'  => ( $s['digest'] && $next ) ? wp_date( 'D, M j \a\t g:i a', $next ) : '',
			'timezone'  => wp_timezone_string(),
			'has_link'  => '' !== $s['desk_url'],
		);
	}

	public function rest_settings_get() {
		return $this->respond( $this->settings_view() );
	}

	public function rest_settings_save( WP_REST_Request $req ) {
		$b = $req->get_json_params();
		if ( ! is_array( $b ) ) {
			return new WP_Error( 'od_bad_body', 'Send JSON.', array( 'status' => 400 ) );
		}
		$typed = isset( $b['email'] ) && is_scalar( $b['email'] ) ? trim( (string) $b['email'] ) : '';
		$email = sanitize_email( $typed );
		// Blank is allowed (it means "use the site admin address"), but anything typed must be a real address:
		// never quietly swap a mistyped address for a different one.
		if ( '' !== $typed && ( '' === $email || ! is_email( $email ) ) ) {
			return new WP_Error( 'od_bad_email', 'That email address does not look right.', array( 'status' => 400 ) );
		}
		$s              = $this->settings();
		$s['digest']    = ! empty( $b['digest'] );
		$s['email']     = $email;
		$s['hour']      = max( 0, min( 23, (int) ( $b['hour'] ?? 7 ) ) );
		$s['soon_days'] = max( 0, min( 7, (int) ( $b['soon_days'] ?? 2 ) ) );
		update_option( self::OPT, $s, false );
		$this->schedule_next();
		return $this->respond( $this->settings_view() );
	}

	public function rest_settings_test() {
		$res = $this->send_digest( true );
		return $this->respond( $res, $res['sent'] ? 200 : 500 );
	}

	public function ensure_schedule() {
		$s = $this->settings();
		if ( $s['digest'] && ! wp_next_scheduled( self::CRON ) ) {
			$this->schedule_next();
		}
	}

	private function schedule_next() {
		wp_clear_scheduled_hook( self::CRON );
		$s = $this->settings();
		if ( ! $s['digest'] ) {
			return;
		}
		$now  = new DateTimeImmutable( 'now', wp_timezone() );
		$next = $now->setTime( (int) $s['hour'], 0, 0 );
		if ( $next <= $now ) {
			$next = $next->modify( '+1 day' )->setTime( (int) $s['hour'], 0, 0 );
		}
		wp_schedule_single_event( $next->getTimestamp(), self::CRON );
	}

	public function cron_digest() {
		if ( $this->settings()['digest'] ) {
			$this->send_digest( false );
		}
		$this->schedule_next();
	}

	/** @return array{overdue:array,soon:array} */
	private function build_digest( $today, $soon_days ) {
		$out = array( 'overdue' => array(), 'soon' => array() );
		foreach ( $this->all_posts() as $post ) {
			$t = $this->load( $post );
			$d = self::derive( $t, $today );
			$row = array(
				'org'       => $t['organization'],
				'subject'   => $t['subject'],
				'expected'  => $d['expected'],
				'days_left' => $d['days_left'],
				'open'      => $d['open_asks'],
			);
			if ( 'overdue' === $d['state'] ) {
				$out['overdue'][] = $row;
			} elseif ( 'waiting' === $d['state'] && $d['days_left'] <= $soon_days ) {
				$out['soon'][] = $row;
			}
		}
		$by = function ( $a, $b ) {
			return strcmp( $a['expected'], $b['expected'] );
		};
		usort( $out['overdue'], $by );
		usort( $out['soon'], $by );
		return $out;
	}

	private function digest_line( array $r, $kind ) {
		$when = gmdate( 'M j, Y', self::ymd_ts( $r['expected'] ) );
		$n    = abs( (int) $r['days_left'] );
		$days = 1 === $n ? '1 day' : $n . ' days';
		if ( 'overdue' === $kind ) {
			$line = 'Reply was expected ' . $when . ' (' . $days . ' ago)';
		} elseif ( 0 === (int) $r['days_left'] ) {
			$line = 'Reply expected today (' . $when . ')';
		} else {
			$line = 'Reply expected ' . $when . ' (in ' . $days . ')';
		}
		$txt = '- ' . $r['org'] . ( '' !== $r['subject'] ? ': ' . $r['subject'] : '' ) . "\n  " . $line;
		if ( $r['open'] ) {
			$txt .= "\n  Still open: " . implode( '; ', array_map( function ( $x ) { return trim( preg_replace( '/\s+/', ' ', $x ) ); }, $r['open'] ) );
		}
		return $txt;
	}

	/**
	 * @param bool $test True when the owner pressed "Send a test email": always sends, ignores the once-a-day guard.
	 * @return array{sent:bool,to:string,overdue:int,soon:int}
	 */
	private function send_digest( $test ) {
		$s     = $this->settings();
		$to    = '' !== $s['email'] ? $s['email'] : (string) get_option( 'admin_email' );
		$today = wp_date( 'Y-m-d' );
		$res   = array( 'sent' => false, 'to' => $to, 'overdue' => 0, 'soon' => 0 );

		if ( ! is_email( $to ) || ( ! $test && $s['last_sent'] === $today ) ) {
			return $res;
		}
		$dg = $this->build_digest( $today, (int) $s['soon_days'] );
		$res['overdue'] = count( $dg['overdue'] );
		$res['soon']    = count( $dg['soon'] );
		if ( ! $test && ! $res['overdue'] && ! $res['soon'] ) {
			return $res; // nothing to say, so say nothing.
		}

		$parts = array();
		if ( $res['overdue'] ) {
			$parts[] = $res['overdue'] . ( 1 === $res['overdue'] ? ' follow-up due' : ' follow-ups due' );
		}
		if ( $res['soon'] ) {
			$parts[] = $res['soon'] . ( 1 === $res['soon'] ? ' reply expected soon' : ' replies expected soon' );
		}
		$subject = 'Outreach Desk: ' . ( $parts ? implode( ', ', $parts ) : ( $test ? 'test email' : '' ) );
		if ( $test ) {
			$subject = '[Test] ' . $subject;
		}

		$body = '';
		if ( $test ) {
			$body .= "This is a test of your Outreach Desk reminder email." . ( $parts ? '' : ' Nothing is overdue or due soon right now, so a normal day would send nothing.' ) . "\n\n";
		}
		if ( $dg['overdue'] ) {
			$body .= "FOLLOW-UP DUE\n" . implode( "\n", array_map( function ( $r ) { return $this->digest_line( $r, 'overdue' ); }, $dg['overdue'] ) ) . "\n\n";
		}
		if ( $dg['soon'] ) {
			$body .= 'COMING UP (next ' . (int) $s['soon_days'] . ' day' . ( 1 === (int) $s['soon_days'] ? '' : 's' ) . ")\n" . implode( "\n", array_map( function ( $r ) { return $this->digest_line( $r, 'soon' ); }, $dg['soon'] ) ) . "\n\n";
		}
		if ( '' !== $s['desk_url'] ) {
			$body .= 'Open the desk: ' . $s['desk_url'] . "\n\n";
		}
		$body .= "You get this because the daily reminder is switched on in Outreach Desk. Switch it off from the desk's Reminder email panel.\n";

		$res['sent'] = (bool) wp_mail( $to, $subject, $body );
		if ( $res['sent'] && ! $test ) {
			$s['last_sent'] = $today;
			update_option( self::OPT, $s, false );
		}
		return $res;
	}

	/* ------------------------------------------------------------------
	 * Sanitising. Everything that arrives is rebuilt from known fields with
	 * known types; nothing the browser sends is trusted as-is.
	 * ---------------------------------------------------------------- */

	private function s( $v, $max ) {
		$v = is_scalar( $v ) ? (string) $v : '';
		return mb_substr( sanitize_text_field( $v ), 0, $max );
	}

	private function t( $v, $max ) {
		$v = is_scalar( $v ) ? (string) $v : '';
		return mb_substr( sanitize_textarea_field( $v ), 0, $max );
	}

	private function d( $v ) {
		if ( is_string( $v ) && preg_match( '/^(\d{4})-(\d{2})-(\d{2})$/', $v, $m ) && checkdate( (int) $m[2], (int) $m[3], (int) $m[1] ) ) {
			return $v;
		}
		return '';
	}

	private function u( $v ) {
		$v = is_string( $v ) ? trim( $v ) : '';
		if ( '' === $v ) {
			return '';
		}
		$u = esc_url_raw( $v, array( 'http', 'https' ) );
		return $u ? mb_substr( $u, 0, 500 ) : '';
	}

	private function make_id( $v ) {
		$v = is_string( $v ) ? sanitize_key( $v ) : '';
		if ( '' !== $v ) {
			return substr( $v, 0, 40 );
		}
		return strtolower( wp_generate_password( 10, false, false ) );
	}

	/**
	 * @param array      $in   Untrusted input.
	 * @param array|null $prev Stored thread when updating. Past timeline events are
	 *                         then append-only: their date, type, text and link can't
	 *                         change, and none can be removed. You can void one
	 *                         (strike it through with a reason) but never erase it.
	 */
	private function clean( array $in, $prev ) {
		$channel = $in['channel'] ?? 'email';
		$out     = array(
			'organization'      => $this->s( $in['organization'] ?? '', 160 ),
			'subject'           => $this->s( $in['subject'] ?? '', 240 ),
			'channel'           => in_array( $channel, self::CHANNELS, true ) ? $channel : 'email',
			'topic'             => $this->s( $in['topic'] ?? '', 80 ),
			'public'            => ! empty( $in['public'] ),
			'window_days'       => max( 1, min( 120, (int) ( $in['window_days'] ?? 7 ) ) ),
			'business_days'     => array_key_exists( 'business_days', $in ) ? ! empty( $in['business_days'] ) : true,
			'expected_override' => $this->d( $in['expected_override'] ?? '' ),
			'asks'              => array(),
			'events'            => array(),
			'closed'            => ! empty( $in['closed'] ),
			'closed_on'         => $this->d( $in['closed_on'] ?? '' ),
			'outcome'           => $this->t( $in['outcome'] ?? '', 1500 ),
			'contact_name'      => $this->s( $in['contact_name'] ?? '', 120 ),
			'contact_email'     => sanitize_email( is_scalar( $in['contact_email'] ?? '' ) ? (string) ( $in['contact_email'] ?? '' ) : '' ),
			'private_notes'     => $this->t( $in['private_notes'] ?? '', 8000 ),
			'rev'               => (int) ( $in['rev'] ?? 0 ),
		);

		// Asks: freely editable (their status changing is the whole point).
		$seen = array();
		foreach ( array_slice( is_array( $in['asks'] ?? null ) ? $in['asks'] : array(), 0, 200 ) as $a ) {
			if ( ! is_array( $a ) ) {
				continue;
			}
			$text = $this->t( $a['text'] ?? '', 1000 );
			if ( '' === $text ) {
				continue;
			}
			$id = $this->make_id( $a['id'] ?? '' );
			while ( isset( $seen[ $id ] ) ) {
				$id = $this->make_id( '' );
			}
			$seen[ $id ]   = true;
			$status        = $a['status'] ?? 'open';
			$out['asks'][] = array(
				'id'          => $id,
				'text'        => $text,
				'status'      => in_array( $status, self::ASK_STATE, true ) ? $status : 'open',
				'note'        => $this->t( $a['note'] ?? '', 1000 ),
				'answered_on' => $this->d( $a['answered_on'] ?? '' ),
			);
		}

		// Timeline.
		$in_events = array_slice( is_array( $in['events'] ?? null ) ? $in['events'] : array(), 0, 1000 );

		if ( is_array( $prev ) ) {
			$incoming = array();
			foreach ( $in_events as $e ) {
				if ( is_array( $e ) && isset( $e['id'] ) && is_string( $e['id'] ) ) {
					$incoming[ sanitize_key( $e['id'] ) ] = $e;
				}
			}
			$kept = array();
			foreach ( $prev['events'] as $old ) {          // every past event stays, in order.
				$kept[ $old['id'] ] = true;
				$new = $incoming[ $old['id'] ] ?? array();
				$old['voided']       = array_key_exists( 'voided', $new ) ? ! empty( $new['voided'] ) : ! empty( $old['voided'] );
				$old['void_reason']  = $old['voided'] ? $this->s( $new['void_reason'] ?? ( $old['void_reason'] ?? '' ), 200 ) : '';
				$old['private_note'] = array_key_exists( 'private_note', $new ) ? $this->t( $new['private_note'], 2000 ) : ( $old['private_note'] ?? '' );
				$out['events'][]     = $old;
			}
			foreach ( $in_events as $e ) {                   // plus anything genuinely new.
				if ( ! is_array( $e ) ) {
					continue;
				}
				$eid = isset( $e['id'] ) && is_string( $e['id'] ) ? sanitize_key( $e['id'] ) : '';
				if ( '' !== $eid && isset( $kept[ $eid ] ) ) {
					continue;
				}
				$ev = $this->new_event( $e, $kept );
				if ( $ev ) {
					$kept[ $ev['id'] ] = true;
					$out['events'][]   = $ev;
				}
			}
		} else {
			$kept = array();
			foreach ( $in_events as $e ) {
				if ( ! is_array( $e ) ) {
					continue;
				}
				$ev = $this->new_event( $e, $kept );
				if ( $ev ) {
					$kept[ $ev['id'] ] = true;
					if ( ! empty( $e['voided'] ) ) {
						$ev['voided']      = true;
						$ev['void_reason'] = $this->s( $e['void_reason'] ?? '', 200 );
					}
					$out['events'][] = $ev;
				}
			}
		}

		return $out;
	}

	private function new_event( array $e, array $taken ) {
		$type = $e['type'] ?? 'note';
		$sum  = $this->t( $e['summary'] ?? '', 1000 );
		$url  = $this->u( $e['url'] ?? '' );
		if ( '' === $sum && '' === $url ) {
			return null;
		}
		$id = $this->make_id( $e['id'] ?? '' );
		while ( isset( $taken[ $id ] ) ) {
			$id = $this->make_id( '' );
		}
		$date = $this->d( $e['date'] ?? '' );
		return array(
			'id'           => $id,
			'date'         => '' !== $date ? $date : wp_date( 'Y-m-d' ),
			'type'         => in_array( $type, self::EVENTS, true ) ? $type : 'note',
			'summary'      => $sum,
			'url'          => $url,
			'private_note' => $this->t( $e['private_note'] ?? '', 2000 ),
			'voided'       => false,
			'void_reason'  => '',
		);
	}
}

register_deactivation_hook( __FILE__, array( 'Outreach_Desk', 'on_deactivate' ) );
Outreach_Desk::init();
