<?php
/**
 * Plugin Name: Outreach Desk
 * Description: A tracker for the emails and letters you send to organizations: what you asked, what was addressed, whether they replied, and when the next reply is due. Visitors see the desk read-only; only you get the add/edit controls. Use the shortcode [outreach_desk]. Also provides the Legislative Overturn Desk via [overturn_desk]: a working desk for bills under research for repeal or overturn — editors manage matters and findings, visitors see it read-only. Also provides the Gaza Aid & Accountability Desk via [gaza_desk]: cases tracking a named responsible individual, what they said versus what they did, the next step (no dead ends), follow-up clocks, and looped-in parties still owing replies. Also provides the FOIA Tracking Desk via [foia_desk]: FOIA and Privacy Act requests — the agency asked, what was asked for, the reference number, what the agency said versus did, what they actually gave us, the next step (no dead ends), follow-up clocks, and looped-in parties still owing replies. Also provides the Displaced / Targeted Individuals Desk via [displaced_desk]: records for people fired or pushed out for bad reasons — the institution that fired them, the reason it gave, what actually happened, where the fight was taken, the next step (no dead ends), follow-up clocks, and looped-in parties still owing replies. Also provides the Government Misconduct Desk via [misconduct_desk]: complaint records about named government officials — who the complaint was filed with, its reference number, what was alleged, what the official said versus did, the next step (no dead ends), follow-up clocks, and looped-in parties still owing replies.
 * Version: 1.11.0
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

	const VERSION = '1.11.0';
	const CPT     = 'od_thread';
	const META    = '_od_data';
	const NS      = 'outreach-desk/v1';
	const OPT     = 'outreach_desk_settings';
	const CRON    = 'outreach_desk_digest';

	// Legislative Overturn Desk. OPT_MATTERS held the v1.4.0 mirror snapshot;
	// v1.5.0 migrates it into real matters (see the desk section below).
	const OPT_MATTERS = 'outreach_desk_matters';
	const STAGES      = array( 'research', 'verify', 'outreach' );
	const STAGE_LABEL = array( 'research' => 'Research', 'verify' => 'Your verify', 'outreach' => 'Outreach' );
	const METHOD_KEYS = array( 'caption_frame', 'quorum_process', 'content_provision', 'exposure', 'repeal_lever', 'unassigned' );
	const METHOD_LABEL = array(
		'caption_frame'     => 'Frame / Caption (§17)',
		'quorum_process'    => 'Process / Quorum defect',
		'content_provision' => 'Content / Provision',
		'exposure'          => 'Exposure / Sunlight',
		'repeal_lever'      => 'Repeal / AG lever',
		'unassigned'        => 'Method not yet chosen',
	);
	const OPT_METHODS = 'outreach_desk_methods';
	// Second-verification verdicts (v1.8.0): a matter's verifications list
	// records who else checked the work; the derived second_check state is
	// computed from that list, never stored or set directly.
	const VERDICTS    = array( 'verified', 'verified_with_notes', 'concerns' );
	const FTYPES      = array( 'misleading_summary', 'omission', 'constitutional_conflict', 'other' );
	const FTYPE_LABEL = array(
		'misleading_summary'    => 'Misleading summary',
		'omission'              => 'Omitted information',
		'constitutional_conflict' => 'Constitutional conflict',
		'other'                 => 'Other',
	);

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
		add_action( 'init', array( $this, 'register_matter_post_type' ) );
		add_action( 'init', array( $this, 'register_case_post_type' ) );
		add_action( 'init', array( $this, 'register_official_post_type' ) );
		add_action( 'init', array( $this, 'register_person_post_type' ) );
		add_action( 'init', array( $this, 'register_foia_post_type' ) );
		add_action( 'rest_api_init', array( $this, 'register_routes' ) );
		// Register on init, not wp_enqueue_scripts: block themes render the page
		// content (and so this shortcode) before wp_enqueue_scripts fires, and a
		// script that is not registered yet silently loses its localized data.
		add_action( 'init', array( $this, 'register_assets' ), 20 );
		add_shortcode( 'outreach_desk', array( $this, 'shortcode' ) );
		add_shortcode( 'overturn_desk', array( $this, 'overturn_shortcode' ) );
		add_shortcode( 'gaza_desk', array( $this, 'gaza_shortcode' ) );
		add_shortcode( 'misconduct_desk', array( $this, 'misconduct_shortcode' ) );
		add_shortcode( 'displaced_desk', array( $this, 'displaced_shortcode' ) );
		add_shortcode( 'foia_desk', array( $this, 'foia_shortcode' ) );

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
		wp_register_script( 'outreach-desk-overturn', $base . 'assets/overturn.js', array(), self::VERSION, true );
		wp_register_script( 'outreach-desk-gaza', $base . 'assets/gaza.js', array(), self::VERSION, true );
		wp_register_script( 'outreach-desk-misconduct', $base . 'assets/misconduct.js', array(), self::VERSION, true );
		wp_register_script( 'outreach-desk-displaced', $base . 'assets/displaced.js', array(), self::VERSION, true );
		wp_register_script( 'outreach-desk-foia', $base . 'assets/foia.js', array(), self::VERSION, true );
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

		// Overturn Desk matters: read is public (the desk is a public record;
		// the schema holds no private fields). Writes are editors only.
		register_rest_route(
			self::NS,
			'/matters',
			array(
				array(
					'methods'             => WP_REST_Server::READABLE,
					'callback'            => array( $this, 'rest_matters_list' ),
					'permission_callback' => '__return_true',
				),
				array(
					'methods'             => WP_REST_Server::CREATABLE,
					'callback'            => array( $this, 'rest_matter_create' ),
					'permission_callback' => array( $this, 'can_edit' ),
				),
			)
		);

		register_rest_route(
			self::NS,
			'/matters/(?P<id>\d+)',
			array(
				array(
					'methods'             => WP_REST_Server::EDITABLE,
					'callback'            => array( $this, 'rest_matter_update' ),
					'permission_callback' => array( $this, 'can_edit' ),
				),
				array(
					'methods'             => WP_REST_Server::DELETABLE,
					'callback'            => array( $this, 'rest_matter_delete' ),
					'permission_callback' => array( $this, 'can_edit' ),
				),
			)
		);

		register_rest_route(
			self::NS,
			'/matters/export',
			array(
				'methods'             => WP_REST_Server::READABLE,
				'callback'            => array( $this, 'rest_matters_export' ),
				'permission_callback' => array( $this, 'can_edit' ),
			)
		);

		register_rest_route(
			self::NS,
			'/matters/import',
			array(
				'methods'             => WP_REST_Server::CREATABLE,
				'callback'            => array( $this, 'rest_matters_import' ),
				'permission_callback' => array( $this, 'can_edit' ),
			)
		);

		register_rest_route(
			self::NS,
			'/methods',
			array(
				'methods'             => WP_REST_Server::CREATABLE,
				'callback'            => array( $this, 'rest_methods_save' ),
				'permission_callback' => array( $this, 'can_edit' ),
			)
		);

		register_rest_route(
			self::NS,
			'/cases',
			array(
				array(
					'methods'             => WP_REST_Server::READABLE,
					'callback'            => array( $this, 'rest_cases_list' ),
					'permission_callback' => '__return_true',
				),
				array(
					'methods'             => WP_REST_Server::CREATABLE,
					'callback'            => array( $this, 'rest_case_create' ),
					'permission_callback' => array( $this, 'can_edit' ),
				),
			)
		);

		register_rest_route(
			self::NS,
			'/cases/(?P<id>\d+)',
			array(
				array(
					'methods'             => WP_REST_Server::EDITABLE,
					'callback'            => array( $this, 'rest_case_update' ),
					'permission_callback' => array( $this, 'can_edit' ),
				),
				array(
					'methods'             => WP_REST_Server::DELETABLE,
					'callback'            => array( $this, 'rest_case_delete' ),
					'permission_callback' => array( $this, 'can_edit' ),
				),
			)
		);

		register_rest_route(
			self::NS,
			'/cases/export',
			array(
				'methods'             => WP_REST_Server::READABLE,
				'callback'            => array( $this, 'rest_cases_export' ),
				'permission_callback' => array( $this, 'can_edit' ),
			)
		);

		register_rest_route(
			self::NS,
			'/cases/import',
			array(
				'methods'             => WP_REST_Server::CREATABLE,
				'callback'            => array( $this, 'rest_cases_import' ),
				'permission_callback' => array( $this, 'can_edit' ),
			)
		);

		register_rest_route(
			self::NS,
			'/officials',
			array(
				array(
					'methods'             => WP_REST_Server::READABLE,
					'callback'            => array( $this, 'rest_officials_list' ),
					'permission_callback' => '__return_true',
				),
				array(
					'methods'             => WP_REST_Server::CREATABLE,
					'callback'            => array( $this, 'rest_official_create' ),
					'permission_callback' => array( $this, 'can_edit' ),
				),
			)
		);

		register_rest_route(
			self::NS,
			'/officials/(?P<id>\d+)',
			array(
				array(
					'methods'             => WP_REST_Server::EDITABLE,
					'callback'            => array( $this, 'rest_official_update' ),
					'permission_callback' => array( $this, 'can_edit' ),
				),
				array(
					'methods'             => WP_REST_Server::DELETABLE,
					'callback'            => array( $this, 'rest_official_delete' ),
					'permission_callback' => array( $this, 'can_edit' ),
				),
			)
		);

		register_rest_route(
			self::NS,
			'/officials/export',
			array(
				'methods'             => WP_REST_Server::READABLE,
				'callback'            => array( $this, 'rest_officials_export' ),
				'permission_callback' => array( $this, 'can_edit' ),
			)
		);

		register_rest_route(
			self::NS,
			'/officials/import',
			array(
				'methods'             => WP_REST_Server::CREATABLE,
				'callback'            => array( $this, 'rest_officials_import' ),
				'permission_callback' => array( $this, 'can_edit' ),
			)
		);

		register_rest_route(
			self::NS,
			'/persons',
			array(
				array(
					'methods'             => WP_REST_Server::READABLE,
					'callback'            => array( $this, 'rest_persons_list' ),
					'permission_callback' => '__return_true',
				),
				array(
					'methods'             => WP_REST_Server::CREATABLE,
					'callback'            => array( $this, 'rest_person_create' ),
					'permission_callback' => array( $this, 'can_edit' ),
				),
			)
		);

		register_rest_route(
			self::NS,
			'/persons/(?P<id>\d+)',
			array(
				array(
					'methods'             => WP_REST_Server::EDITABLE,
					'callback'            => array( $this, 'rest_person_update' ),
					'permission_callback' => array( $this, 'can_edit' ),
				),
				array(
					'methods'             => WP_REST_Server::DELETABLE,
					'callback'            => array( $this, 'rest_person_delete' ),
					'permission_callback' => array( $this, 'can_edit' ),
				),
			)
		);

		register_rest_route(
			self::NS,
			'/persons/export',
			array(
				'methods'             => WP_REST_Server::READABLE,
				'callback'            => array( $this, 'rest_persons_export' ),
				'permission_callback' => array( $this, 'can_edit' ),
			)
		);

		register_rest_route(
			self::NS,
			'/persons/import',
			array(
				'methods'             => WP_REST_Server::CREATABLE,
				'callback'            => array( $this, 'rest_persons_import' ),
				'permission_callback' => array( $this, 'can_edit' ),
			)
		);

		register_rest_route(
			self::NS,
			'/requests',
			array(
				array(
					'methods'             => WP_REST_Server::READABLE,
					'callback'            => array( $this, 'rest_foia_list' ),
					'permission_callback' => '__return_true',
				),
				array(
					'methods'             => WP_REST_Server::CREATABLE,
					'callback'            => array( $this, 'rest_foia_create' ),
					'permission_callback' => array( $this, 'can_edit' ),
				),
			)
		);

		register_rest_route(
			self::NS,
			'/requests/(?P<id>\d+)',
			array(
				array(
					'methods'             => WP_REST_Server::EDITABLE,
					'callback'            => array( $this, 'rest_foia_update' ),
					'permission_callback' => array( $this, 'can_edit' ),
				),
				array(
					'methods'             => WP_REST_Server::DELETABLE,
					'callback'            => array( $this, 'rest_foia_delete' ),
					'permission_callback' => array( $this, 'can_edit' ),
				),
			)
		);

		register_rest_route(
			self::NS,
			'/requests/export',
			array(
				'methods'             => WP_REST_Server::READABLE,
				'callback'            => array( $this, 'rest_foia_export' ),
				'permission_callback' => array( $this, 'can_edit' ),
			)
		);

		register_rest_route(
			self::NS,
			'/requests/import',
			array(
				'methods'             => WP_REST_Server::CREATABLE,
				'callback'            => array( $this, 'rest_foia_import' ),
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

	/* ------------------------------------------------------------------
	 * Legislative Overturn Desk (native website desk, v1.5.0)
	 *
	 * A working desk for bills under research for repeal or overturn, in
	 * the same pattern as the outreach threads above: matters are stored
	 * server-side (private post type, no public URL of their own), editors
	 * manage them through this plugin's REST routes, and the
	 * [overturn_desk] shortcode renders the desk for everyone — visitors
	 * read-only, with findings opening in place. The matter schema matches
	 * the grokbot desk's "Share with other AIs" JSON shape, so exports from
	 * that desk import here unchanged (POST /matters/import replaces the
	 * whole set; GET /matters/export is the backup).
	 *
	 * History: v1.4.0 shipped a read-only mirror of the grokbot desk,
	 * synced by pasting JSON into a snapshot option. The grokbot desk did
	 * not keep imported data (confirmed 2026-12-23), so the desk moved
	 * home. On first use the v1.4.0 snapshot migrates into real matters.
	 * ---------------------------------------------------------------- */

	const CPT_MATTER  = 'od_matter';
	const META_MATTER = '_od_mdata';
	const OPT_MIGRATED = 'outreach_desk_matters_migrated';

	public function register_matter_post_type() {
		register_post_type(
			self::CPT_MATTER,
			array(
				'label'               => 'Overturn matters',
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

	private function maybe_migrate_matters() {
		if ( get_option( self::OPT_MIGRATED ) ) {
			return;
		}
		$legacy = get_option( self::OPT_MATTERS, array() );
		$rows   = ( is_array( $legacy ) && isset( $legacy['matters'] ) && is_array( $legacy['matters'] ) ) ? $legacy['matters'] : array();
		foreach ( $this->clean_matters( $rows ) as $m ) {
			$m['rev'] = 1;
			$id = wp_insert_post(
				wp_slash(
					array(
						'post_type'    => self::CPT_MATTER,
						'post_status'  => 'publish',
						'post_title'   => '' !== $m['title'] ? $m['title'] : $m['billId'],
						'post_content' => '',
					)
				),
				true
			);
			if ( ! is_wp_error( $id ) ) {
				$this->save_matter_meta( $id, $m );
			}
		}
		update_option( self::OPT_MIGRATED, 1, false );
		if ( $rows ) {
			delete_option( self::OPT_MATTERS ); // snapshot is now real matters; the record lives in the desk.
		}
	}

	private function all_matter_posts() {
		return get_posts(
			array(
				'post_type'        => self::CPT_MATTER,
				'post_status'      => 'publish',
				'numberposts'      => 500,
				'orderby'          => 'date',
				'order'            => 'ASC',
				'no_found_rows'    => true,
				'suppress_filters' => true,
			)
		);
	}

	private function get_matter_post( $id ) {
		$post = get_post( $id );
		if ( $post && self::CPT_MATTER === $post->post_type && 'publish' === $post->post_status ) {
			return $post;
		}
		return null;
	}

	private function load_matter( $post ) {
		$raw  = get_post_meta( $post->ID, self::META_MATTER, true );
		$data = is_string( $raw ) ? json_decode( $raw, true ) : null;
		$data = $this->clean_matter( is_array( $data ) ? $data : array(), null );
		$data['id'] = (int) $post->ID;
		return $data;
	}

	/**
	 * Method-of-attack briefs for the Overturn Desk (v1.7.0). Defaults are
	 * built in; an editor's saved briefs (option, not autoloaded) replace
	 * them per method. Keys are fixed — the lanes do not change, only the
	 * words describing the plan do.
	 */
	private function methods_defaults() {
		return array(
			'caption_frame'     => array(
				'summary' => 'A bill’s caption — its label — must honestly say what is inside it. If the caption hides or misstates the body, the whole act can fall. You never have to argue the law is bad, only that its label lied.',
				'plan'    => 'Audit enacted Tennessee acts that began as caption shells. Lay the caption and the body side by side, publish the mismatch with receipts, then lever an Attorney General opinion or a plaintiff the act actually burdens.',
				'change'  => 'Whole acts voided, and the caption-shell machine exposed so it stops being invisible.',
			),
			'quorum_process'    => array(
				'summary' => 'A legislature can only act when enough members are actually present. If a bill “passed” without a real quorum — hundreds of votes cast by proxy — the enactment itself is defective, whatever the law says.',
				'plan'    => 'Audit House roll calls from the proxy era against the Clerk’s own records. Flagship: the Consolidated Appropriations Act 2023, whose House quorum existed only by counting 226 proxy votes — the defect already litigated in Texas v. Blanche.',
				'change'  => 'Laws passed without a lawful quorum challenged at the root, and proxy-era shortcuts put on record.',
			),
			'content_provision' => array(
				'summary' => 'A specific provision inside a law conflicts with a specific constitutional protection. The fight is provision by provision; severance usually saves the rest of the bill, so aim carefully.',
				'plan'    => 'Isolate the offending provision, name the exact clause it violates, verify against the primary text, then line up the lever: a plaintiff the provision actually burdens, or repeal pressure with the receipts assembled.',
				'change'  => 'The offending provision struck or repealed, and the bloat around it exposed for the next fight.',
			),
			'exposure'          => array(
				'summary' => 'Some bills die the moment people can actually see them. In December 2024 a 1,547-page bill was killed in three days by exposure alone and replaced with a 118-page bill. Sunlight is a method, not a byproduct.',
				'plan'    => 'Publish the map: what the bill claims, what it actually does, who benefits. Make the length itself the story — “nobody read it” is how the unconstitutional thing got through.',
				'change'  => 'Bills withdrawn, shrunk, or repealed under public pressure — no court needed.',
			),
			'repeal_lever'      => array(
				'summary' => 'Sometimes the cleanest kill is legislative: a repeal bill, an Attorney General opinion, or an oversight letter. Slower than a court, but it removes the law instead of wounding it.',
				'plan'    => 'Document the case on this desk first, then carry it to a legislator or the Attorney General with the receipts already assembled.',
				'change'  => 'Laws repealed outright, and agencies and offices put on the record.',
			),
			'unassigned'        => array(
				'summary' => 'Method not yet chosen. Research first; then pick the sharpest lane the facts actually support.',
				'plan'    => 'Verify the findings, assign the lead method — most aggressive first — and note the fallback for the dead end.',
				'change'  => 'A matter leaves this tab with a plan.',
			),
		);
	}

	private function methods_store() {
		$out   = $this->methods_defaults();
		$saved = get_option( self::OPT_METHODS, null );
		if ( is_array( $saved ) ) {
			foreach ( self::METHOD_KEYS as $k ) {
				if ( isset( $saved[ $k ] ) && is_array( $saved[ $k ] ) ) {
					$out[ $k ] = array(
						'summary' => $this->t( $saved[ $k ]['summary'] ?? $out[ $k ]['summary'], 4000 ),
						'plan'    => $this->t( $saved[ $k ]['plan'] ?? $out[ $k ]['plan'], 4000 ),
						'change'  => $this->t( $saved[ $k ]['change'] ?? $out[ $k ]['change'], 2000 ),
					);
				}
			}
		}
		return $out;
	}

	public function rest_methods_save( WP_REST_Request $req ) {
		$body = $req->get_json_params();
		if ( ! is_array( $body ) || ! isset( $body['methods'] ) || ! is_array( $body['methods'] ) ) {
			return new WP_Error( 'od_bad_body', 'Send JSON like {"methods":{...}}.', array( 'status' => 400 ) );
		}
		$out = array();
		foreach ( self::METHOD_KEYS as $k ) {
			$m = $body['methods'][ $k ] ?? null;
			if ( ! is_array( $m ) ) {
				continue;
			}
			$out[ $k ] = array(
				'summary' => $this->t( $m['summary'] ?? '', 4000 ),
				'plan'    => $this->t( $m['plan'] ?? '', 4000 ),
				'change'  => $this->t( $m['change'] ?? '', 2000 ),
			);
		}
		update_option( self::OPT_METHODS, $out, false );
		return $this->respond( array( 'saved' => true, 'methods' => $this->methods_store() ) );
	}

	private function save_matter_meta( $post_id, array $data ) {
		unset( $data['id'] );
		$json = wp_json_encode( $data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES );
		update_post_meta( $post_id, self::META_MATTER, wp_slash( $json ) );
	}

	/**
	 * The derived second-verification state (v1.8.0). A matter counts as
	 * second-checked when someone OTHER than its preparer has a live
	 * (non-voided) verification on it; the preparer's own entries are
	 * first-pass notes and never light the marker. The state is computed
	 * from the verifications list on every read — it is never stored, so
	 * it cannot be set without the record behind it. Concerns outrank
	 * notes, which outrank a clean verified: what Keya sees first is the
	 * strongest signal a checker left.
	 */
	private function matter_second_check( array $m ) {
		$prep  = strtolower( trim( (string) ( $m['prepared_by'] ?? '' ) ) );
		if ( '' === $prep ) {
			// No preparer on record (Wren SF-1, v1.8.0): nobody can be
			// "second" to an unnamed first, so the marker stays dark
			// until prepared_by is filled in — the list itself still shows.
			return array( 'status' => 'none', 'by' => '', 'date' => '', 'count' => 0 );
		}
		$rank  = array( 'verified' => 1, 'verified_with_notes' => 2, 'concerns' => 3 );
		$best  = null;
		$count = 0;
		foreach ( ( isset( $m['verifications'] ) && is_array( $m['verifications'] ) ) ? $m['verifications'] : array() as $v ) {
			if ( ! is_array( $v ) || ! empty( $v['voided'] ) ) {
				continue;
			}
			$who = strtolower( trim( (string) ( $v['verifier'] ?? '' ) ) );
			if ( '' === $who || $who === $prep ) {
				continue;
			}
			$count++;
			if ( null === $best || ( $rank[ $v['verdict'] ] ?? 0 ) > ( $rank[ $best['verdict'] ] ?? 0 ) ) {
				$best = $v;
			}
		}
		if ( null === $best ) {
			return array( 'status' => 'none', 'by' => '', 'date' => '', 'count' => 0 );
		}
		$labels = array( 'verified' => 'verified', 'verified_with_notes' => 'notes', 'concerns' => 'concerns' );
		return array(
			'status' => $labels[ $best['verdict'] ] ?? 'verified',
			'by'     => $best['verifier'],
			'date'   => $best['date'],
			'count'  => $count,
		);
	}

	private function matter_view( array $m, $can ) {
		$m['second_check'] = $this->matter_second_check( $m );
		if ( ! $can ) {
			unset( $m['rev'] );
		}
		return $m;
	}

	public function rest_matters_list() {
		$this->maybe_migrate_matters();
		$can = $this->can_edit();
		$out = array();
		foreach ( $this->all_matter_posts() as $post ) {
			$out[] = $this->matter_view( $this->load_matter( $post ), $can );
		}
		return $this->respond(
			array(
				'can_edit' => $can,
				'matters'  => $out,
				'methods'  => $this->methods_store(),
			)
		);
	}

	public function rest_matters_export() {
		$this->maybe_migrate_matters();
		$out = array();
		foreach ( $this->all_matter_posts() as $post ) {
			$m = $this->load_matter( $post );
			unset( $m['id'], $m['rev'] );
			$m['second_check'] = $this->matter_second_check( $m ); // informational; re-derived on import, never trusted from input.
			$out[] = $m;
		}
		return $this->respond(
			array(
				'exported_at' => gmdate( 'c' ),
				'site'        => home_url(),
				'matters'     => $out,
			)
		);
	}

	public function rest_matter_create( WP_REST_Request $req ) {
		$body = $req->get_json_params();
		if ( ! is_array( $body ) ) {
			return new WP_Error( 'od_bad_body', 'Send JSON.', array( 'status' => 400 ) );
		}
		$data = $this->clean_matter( $body, null );
		if ( '' === $data['billId'] && '' === $data['title'] ) {
			return new WP_Error( 'od_need_bill', 'A bill ID or a title is required.', array( 'status' => 400 ) );
		}
		$data['rev'] = 1;
		$id = wp_insert_post(
			wp_slash(
				array(
					'post_type'    => self::CPT_MATTER,
					'post_status'  => 'publish',
					'post_title'   => '' !== $data['title'] ? $data['title'] : $data['billId'],
					'post_content' => '',
				)
			),
			true
		);
		if ( is_wp_error( $id ) ) {
			return $id;
		}
		$this->save_matter_meta( $id, $data );
		return $this->respond( $this->load_matter( get_post( $id ) ), 201 );
	}

	public function rest_matter_update( WP_REST_Request $req ) {
		$post = $this->get_matter_post( (int) $req['id'] );
		if ( ! $post ) {
			return new WP_Error( 'od_not_found', 'No such matter.', array( 'status' => 404 ) );
		}
		$body = $req->get_json_params();
		if ( ! is_array( $body ) ) {
			return new WP_Error( 'od_bad_body', 'Send JSON.', array( 'status' => 400 ) );
		}
		$prev = $this->load_matter( $post );
		if ( (int) ( $body['rev'] ?? -1 ) !== (int) $prev['rev'] ) {
			return $this->respond(
				array(
					'code'    => 'od_conflict',
					'message' => 'This matter was changed somewhere else. Reloaded the latest version.',
					'matter'  => $prev,
				),
				409
			);
		}
		$data = $this->clean_matter( $body, $prev );
		if ( '' === $data['billId'] && '' === $data['title'] ) {
			return new WP_Error( 'od_need_bill', 'A bill ID or a title is required.', array( 'status' => 400 ) );
		}
		$data['rev'] = (int) $prev['rev'] + 1;
		wp_update_post(
			wp_slash(
				array(
					'ID'         => $post->ID,
					'post_title' => '' !== $data['title'] ? $data['title'] : $data['billId'],
				)
			)
		);
		$this->save_matter_meta( $post->ID, $data );
		return $this->respond( $this->load_matter( get_post( $post->ID ) ) );
	}

	public function rest_matter_delete( WP_REST_Request $req ) {
		$post = $this->get_matter_post( (int) $req['id'] );
		if ( ! $post ) {
			return new WP_Error( 'od_not_found', 'No such matter.', array( 'status' => 404 ) );
		}
		wp_trash_post( $post->ID );
		return $this->respond( array( 'deleted' => true, 'id' => $post->ID ) );
	}

	public function rest_matters_import( WP_REST_Request $req ) {
		$body = $req->get_json_params();
		if ( ! is_array( $body ) || ! isset( $body['matters'] ) || ! is_array( $body['matters'] ) ) {
			return new WP_Error( 'od_bad_body', 'Send JSON like {"matters":[...]}.', array( 'status' => 400 ) );
		}
		$this->maybe_migrate_matters();
		$matters = $this->clean_matters( $body['matters'] );
		foreach ( $this->all_matter_posts() as $post ) {
			wp_trash_post( $post->ID ); // recoverable for 30 days; export first if it matters.
		}
		foreach ( $matters as $m ) {
			$m['rev'] = 1;
			$id = wp_insert_post(
				wp_slash(
					array(
						'post_type'    => self::CPT_MATTER,
						'post_status'  => 'publish',
						'post_title'   => '' !== $m['title'] ? $m['title'] : $m['billId'],
						'post_content' => '',
					)
				),
				true
			);
			if ( ! is_wp_error( $id ) ) {
				$this->save_matter_meta( $id, $m );
			}
		}
		return $this->respond( array( 'synced' => true, 'count' => count( $matters ) ) );
	}

	/**
	 * Clean one matter. Findings are freely editable here — this is a
	 * working desk, not the journal record — but every field is rebuilt
	 * from known types, and finding ids are kept stable across saves.
	 */
	private function clean_matter( array $in, $prev ) {
		$stage  = $in['stage'] ?? 'verify';
		$method = $in['method'] ?? 'unassigned';
		$fb     = $in['fallback_method'] ?? '';
		$out   = array(
			'billId'          => $this->s( $in['billId'] ?? '', 120 ),
			'title'           => $this->s( $in['title'] ?? '', 240 ),
			'jurisdiction'    => $this->s( $in['jurisdiction'] ?? '', 120 ),
			'prepared_by'     => $this->s( $in['prepared_by'] ?? '', 120 ),
			'stage'           => in_array( $stage, self::STAGES, true ) ? $stage : 'verify',
			'method'          => in_array( $method, self::METHOD_KEYS, true ) ? $method : 'unassigned',
			'plan'            => $this->t( $in['plan'] ?? '', 4000 ),
			'expected_change' => $this->t( $in['expected_change'] ?? '', 4000 ),
			'fallback_method' => in_array( $fb, self::METHOD_KEYS, true ) ? $fb : '',
			'fallback_note'   => $this->t( $in['fallback_note'] ?? '', 2000 ),
			'verified'        => ! empty( $in['verified'] ),
			'officialSummary' => $this->t( $in['officialSummary'] ?? '', 4000 ),
			'researchNotes'   => $this->t( $in['researchNotes'] ?? '', 8000 ),
			'sourceUrl'       => $this->u( $in['sourceUrl'] ?? '' ),
			'findings'        => array(),
			'verifications'   => array(),
			'rev'             => (int) ( $in['rev'] ?? 0 ),
		);
		$seen = array();
		foreach ( array_slice( is_array( $in['findings'] ?? null ) ? $in['findings'] : array(), 0, 100 ) as $f ) {
			if ( ! is_array( $f ) ) {
				continue;
			}
			$claim = $this->t( $f['claim'] ?? '', 2000 );
			if ( '' === $claim ) {
				continue;
			}
			$id = $this->make_id( $f['id'] ?? '' );
			while ( isset( $seen[ $id ] ) ) {
				$id = $this->make_id( '' );
			}
			$seen[ $id ]      = true;
			$type             = $f['type'] ?? 'other';
			$out['findings'][] = array(
				'id'                  => $id,
				'type'                => in_array( $type, self::FTYPES, true ) ? $type : 'other',
				'claim'               => $claim,
				'reality'             => $this->t( $f['reality'] ?? '', 4000 ),
				'constitutionalBasis' => $this->t( $f['constitutionalBasis'] ?? '', 4000 ),
			);
		}
		// Verifications (v1.8.0): append-only, like the desks' timelines.
		// Against a previous version, an existing entry's verifier, date,
		// verdict and notes are immutable — only its void state may change —
		// and omitting an entry never deletes it. On create/import ($prev
		// null) entries are accepted as given; that is the route a second
		// AI's returned JSON takes onto the matter.
		$prevv = array();
		if ( is_array( $prev ) && isset( $prev['verifications'] ) && is_array( $prev['verifications'] ) ) {
			foreach ( $prev['verifications'] as $pv ) {
				if ( is_array( $pv ) && isset( $pv['id'] ) ) {
					$prevv[ $pv['id'] ] = $pv;
				}
			}
		}
		$vseen = array();
		foreach ( array_slice( is_array( $in['verifications'] ?? null ) ? $in['verifications'] : array(), 0, 50 ) as $v ) {
			if ( ! is_array( $v ) ) {
				continue;
			}
			$id = $this->make_id( $v['id'] ?? '' );
			while ( isset( $vseen[ $id ] ) ) {
				$id = $this->make_id( '' );
			}
			$vseen[ $id ] = true;
			if ( isset( $prevv[ $id ] ) ) {
				$p = $prevv[ $id ];
				$out['verifications'][] = array(
					'id'          => $id,
					'verifier'    => $p['verifier'],
					'date'        => $p['date'],
					'verdict'     => $p['verdict'],
					'notes'       => $p['notes'],
					'voided'      => ! empty( $v['voided'] ),
					'void_reason' => ! empty( $v['voided'] ) ? $this->t( $v['void_reason'] ?? '', 500 ) : '',
				);
				continue;
			}
			$verifier = $this->s( $v['verifier'] ?? '', 120 );
			if ( '' === $verifier ) {
				continue;
			}
			$verdict = $v['verdict'] ?? 'verified';
			$out['verifications'][] = array(
				'id'          => $id,
				'verifier'    => $verifier,
				'date'        => $this->d( $v['date'] ?? '' ),
				'verdict'     => in_array( $verdict, self::VERDICTS, true ) ? $verdict : 'verified',
				'notes'       => $this->t( $v['notes'] ?? '', 4000 ),
				'voided'      => ! empty( $v['voided'] ),
				'void_reason' => ! empty( $v['voided'] ) ? $this->t( $v['void_reason'] ?? '', 500 ) : '',
			);
		}
		foreach ( $prevv as $pid => $pv ) {
			if ( ! isset( $vseen[ $pid ] ) ) {
				$out['verifications'][] = $pv; // append-only: omission is not deletion.
			}
		}
		return $out;
	}

	private function clean_matters( array $in ) {
		$out = array();
		foreach ( array_slice( $in, 0, 200 ) as $m ) {
			if ( ! is_array( $m ) ) {
				continue;
			}
			$c = $this->clean_matter( $m, null );
			if ( '' === $c['billId'] && '' === $c['title'] ) {
				continue;
			}
			unset( $c['rev'] );
			foreach ( $c['findings'] as &$f ) {
				unset( $f['id'] );
			}
			unset( $f );
			$out[] = $c;
		}
		return $out;
	}

	/** @var bool Whether the overturn config block has been printed already. */
	private $ot_localized = false;

	public function overturn_shortcode( $atts ) {
		$a = shortcode_atts(
			array(
				'title' => 'Legislative Overturn Desk',
				'intro' => '',
			),
			$atts,
			'overturn_desk'
		);

		$can = $this->can_edit();
		$this->maybe_migrate_matters();

		if ( ! wp_script_is( 'outreach-desk', 'registered' ) ) {
			$this->register_assets();
		}
		wp_enqueue_style( 'outreach-desk' );
		wp_enqueue_script( 'outreach-desk-overturn' );
		if ( ! $this->ot_localized ) {
			$this->ot_localized = true;
			wp_localize_script(
				'outreach-desk-overturn',
				'OVERTURN_DESK',
				array(
					'rest'  => esc_url_raw( rest_url( self::NS . '/' ) ),
					'nonce' => $can ? wp_create_nonce( 'wp_rest' ) : '',
					'ajax'  => $can ? esc_url_raw( admin_url( 'admin-ajax.php' ) ) : '',
				)
			);
		}

		if ( $can && ! defined( 'DONOTCACHEPAGE' ) ) {
			define( 'DONOTCACHEPAGE', true );
		}

		return sprintf(
			'<div class="odesk otdesk" data-title="%s" data-intro="%s"></div><noscript><p>The Legislative Overturn Desk needs JavaScript turned on.</p></noscript>',
			esc_attr( $a['title'] ),
			esc_attr( $a['intro'] )
		);
	}

	/* ------------------------------------------------------------------
	 * Gaza Aid & Accountability Desk (added v1.6.0 at Keya's direction).
	 *
	 * A third desk in this plugin, for the Gaza humanitarian-aid,
	 * outreach and legislation-violation correspondence: who is
	 * responsible (a named individual, not just an office), what they
	 * said, what they did, how the two conflict, who we go to next,
	 * and who else is looped in and still owes a reply.
	 *
	 * The desk's one hard rule, in code: a case may not close without
	 * an outcome. And its one loud rule, in the rendering: an open case
	 * with no next step is a DEAD END and is flagged until it gets one.
	 * No dead ends allowed.
	 * ---------------------------------------------------------------- */

	const CPT_CASE  = 'od_case';
	const META_CASE = '_od_gdata';

	const CASE_CATS = array( 'aid', 'outreach', 'legislation' );
	const CASE_CAT_LABEL = array(
		'aid'         => 'Humanitarian Aid',
		'outreach'    => 'Outreach',
		'legislation' => 'Legislation Violation',
	);
	const LOOP_STATES = array( 'awaiting', 'replied', 'no_response' );
	const LOOP_LABEL = array(
		'awaiting'    => 'Awaiting reply',
		'replied'     => 'Replied',
		'no_response' => 'No response',
	);

	public function register_case_post_type() {
		register_post_type(
			self::CPT_CASE,
			array(
				'label'               => 'Gaza desk cases',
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

	private function all_case_posts() {
		return get_posts(
			array(
				'post_type'        => self::CPT_CASE,
				'post_status'      => 'publish',
				'numberposts'      => 500,
				'orderby'          => 'date',
				'order'            => 'ASC',
				'no_found_rows'    => true,
				'suppress_filters' => true,
			)
		);
	}

	private function get_case_post( $id ) {
		$post = get_post( $id );
		if ( $post && self::CPT_CASE === $post->post_type && 'publish' === $post->post_status ) {
			return $post;
		}
		return null;
	}

	private function load_case( $post ) {
		$raw  = get_post_meta( $post->ID, self::META_CASE, true );
		$data = is_string( $raw ) ? json_decode( $raw, true ) : null;
		$data = $this->clean_case( is_array( $data ) ? $data : array(), null );
		$data['id'] = (int) $post->ID;
		return $data;
	}

	private function save_case_meta( $post_id, array $data ) {
		unset( $data['id'], $data['derived'], $data['dead_end'] );
		$json = wp_json_encode( $data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES );
		update_post_meta( $post_id, self::META_CASE, wp_slash( $json ) );
	}

	private function case_dead_end( array $c ) {
		if ( ! empty( $c['closed'] ) ) {
			return false;
		}
		return '' === trim( (string) ( $c['next_who'] ?? '' ) ) && '' === trim( (string) ( $c['next_what'] ?? '' ) );
	}

	private function case_view( array $c, $can ) {
		$c['derived']  = self::derive( $c, current_time( 'Y-m-d' ) );
		$c['dead_end'] = $this->case_dead_end( $c );
		if ( ! $can ) {
			unset( $c['rev'], $c['private_notes'] );
		}
		return $c;
	}

	public function rest_cases_list() {
		$can = $this->can_edit();
		$out = array();
		foreach ( $this->all_case_posts() as $post ) {
			$c = $this->load_case( $post );
			if ( ! $can && empty( $c['public'] ) ) {
				continue;
			}
			$out[] = $this->case_view( $c, $can );
		}
		return $this->respond(
			array(
				'can_edit' => $can,
				'cases'    => $out,
			)
		);
	}

	public function rest_cases_export() {
		$out = array();
		foreach ( $this->all_case_posts() as $post ) {
			$c = $this->load_case( $post );
			unset( $c['id'], $c['rev'] );
			$out[] = $c;
		}
		return $this->respond(
			array(
				'exported_at' => gmdate( 'c' ),
				'site'        => home_url(),
				'cases'       => $out,
			)
		);
	}

	public function rest_case_create( WP_REST_Request $req ) {
		$body = $req->get_json_params();
		if ( ! is_array( $body ) ) {
			return new WP_Error( 'od_bad_body', 'Send JSON.', array( 'status' => 400 ) );
		}
		$data = $this->clean_case( $body, null );
		if ( '' === $data['subject'] ) {
			return new WP_Error( 'od_need_subject', 'A subject is required.', array( 'status' => 400 ) );
		}
		if ( ! empty( $data['closed'] ) && '' === $data['outcome'] ) {
			return new WP_Error( 'od_need_outcome', 'A case cannot be closed without an outcome. No dead ends.', array( 'status' => 400 ) );
		}
		$data['rev'] = 1;
		$id = wp_insert_post(
			wp_slash(
				array(
					'post_type'    => self::CPT_CASE,
					'post_status'  => 'publish',
					'post_title'   => $data['subject'],
					'post_content' => '',
				)
			),
			true
		);
		if ( is_wp_error( $id ) ) {
			return $id;
		}
		$this->save_case_meta( $id, $data );
		return $this->respond( $this->case_view( $this->load_case( get_post( $id ) ), true ), 201 );
	}

	public function rest_case_update( WP_REST_Request $req ) {
		$post = $this->get_case_post( (int) $req['id'] );
		if ( ! $post ) {
			return new WP_Error( 'od_not_found', 'No such case.', array( 'status' => 404 ) );
		}
		$body = $req->get_json_params();
		if ( ! is_array( $body ) ) {
			return new WP_Error( 'od_bad_body', 'Send JSON.', array( 'status' => 400 ) );
		}
		$prev = $this->load_case( $post );
		if ( (int) ( $body['rev'] ?? -1 ) !== (int) $prev['rev'] ) {
			return $this->respond(
				array(
					'code'    => 'od_conflict',
					'message' => 'This case was changed somewhere else. Reloaded the latest version.',
					'case'    => $this->case_view( $prev, true ),
				),
				409
			);
		}
		$data = $this->clean_case( $body, $prev );
		if ( '' === $data['subject'] ) {
			return new WP_Error( 'od_need_subject', 'A subject is required.', array( 'status' => 400 ) );
		}
		if ( ! empty( $data['closed'] ) && '' === $data['outcome'] ) {
			return new WP_Error( 'od_need_outcome', 'A case cannot be closed without an outcome. No dead ends.', array( 'status' => 400 ) );
		}
		$data['rev'] = (int) $prev['rev'] + 1;
		wp_update_post(
			wp_slash(
				array(
					'ID'         => $post->ID,
					'post_title' => $data['subject'],
				)
			)
		);
		$this->save_case_meta( $post->ID, $data );
		return $this->respond( $this->case_view( $this->load_case( get_post( $post->ID ) ), true ) );
	}

	public function rest_case_delete( WP_REST_Request $req ) {
		$post = $this->get_case_post( (int) $req['id'] );
		if ( ! $post ) {
			return new WP_Error( 'od_not_found', 'No such case.', array( 'status' => 404 ) );
		}
		wp_trash_post( $post->ID );
		return $this->respond( array( 'deleted' => true, 'id' => $post->ID ) );
	}

	public function rest_cases_import( WP_REST_Request $req ) {
		$body = $req->get_json_params();
		if ( ! is_array( $body ) || ! isset( $body['cases'] ) || ! is_array( $body['cases'] ) ) {
			return new WP_Error( 'od_bad_body', 'Send JSON like {"cases":[...]}.', array( 'status' => 400 ) );
		}
		$cases = $this->clean_cases( $body['cases'] );
		foreach ( $cases as $c ) {
			if ( ! empty( $c['closed'] ) && '' === $c['outcome'] ) {
				return new WP_Error( 'od_need_outcome', 'A case cannot be closed without an outcome. No dead ends.', array( 'status' => 400 ) );
			}
		}
		foreach ( $this->all_case_posts() as $post ) {
			wp_trash_post( $post->ID ); // recoverable for 30 days; export first if it matters.
		}
		foreach ( $cases as $c ) {
			$c['rev'] = 1;
			$id = wp_insert_post(
				wp_slash(
					array(
						'post_type'    => self::CPT_CASE,
						'post_status'  => 'publish',
						'post_title'   => $c['subject'],
						'post_content' => '',
					)
				),
				true
			);
			if ( ! is_wp_error( $id ) ) {
				$this->save_case_meta( $id, $c );
			}
		}
		return $this->respond( array( 'synced' => true, 'count' => count( $cases ) ) );
	}

	/**
	 * Clean one case. Every field is rebuilt from known types. Events
	 * keep the thread event shape so the shared derive() clock works;
	 * looped-in parties and events keep stable ids across saves.
	 */
	private function clean_case( array $in, $prev ) {
		$cat = $in['category'] ?? 'aid';
		$ch  = $in['channel'] ?? 'email';
		$out = array(
			'subject'          => $this->s( $in['subject'] ?? '', 240 ),
			'category'         => in_array( $cat, self::CASE_CATS, true ) ? $cat : 'aid',
			'organization'     => $this->s( $in['organization'] ?? '', 160 ),
			'channel'          => in_array( $ch, self::CHANNELS, true ) ? $ch : 'email',
			'responsible_name' => $this->s( $in['responsible_name'] ?? '', 160 ),
			'responsible_role' => $this->s( $in['responsible_role'] ?? '', 240 ),
			'responsible_org'  => $this->s( $in['responsible_org'] ?? '', 160 ),
			'they_said'        => $this->t( $in['they_said'] ?? '', 8000 ),
			'they_did'         => $this->t( $in['they_did'] ?? '', 8000 ),
			'conflict'         => $this->t( $in['conflict'] ?? '', 8000 ),
			'next_who'         => $this->s( $in['next_who'] ?? '', 240 ),
			'next_what'        => $this->t( $in['next_what'] ?? '', 2000 ),
			'next_by'          => $this->d( $in['next_by'] ?? '' ),
			'window_days'      => max( 1, min( 60, (int) ( $in['window_days'] ?? 7 ) ) ),
			'business_days'    => ( $in['business_days'] ?? true ) !== false,
			'expected_override' => $this->d( $in['expected_override'] ?? '' ),
			'public'           => ! empty( $in['public'] ),
			'closed'           => ! empty( $in['closed'] ),
			'closed_on'        => $this->d( $in['closed_on'] ?? '' ),
			'outcome'          => $this->t( $in['outcome'] ?? '', 8000 ),
			'private_notes'    => $this->t( $in['private_notes'] ?? '', 8000 ),
			'loop_ins'         => array(),
			'events'           => array(),
			'asks'             => array(), // derive() reads this; cases track asks in next_what instead.
			'rev'              => (int) ( $in['rev'] ?? 0 ),
		);
		$seen = array();
		foreach ( array_slice( is_array( $in['loop_ins'] ?? null ) ? $in['loop_ins'] : array(), 0, 50 ) as $l ) {
			if ( ! is_array( $l ) ) {
				continue;
			}
			$party = $this->s( $l['party'] ?? '', 200 );
			if ( '' === $party ) {
				continue;
			}
			$id = $this->make_id( $l['id'] ?? '' );
			while ( isset( $seen[ $id ] ) ) {
				$id = $this->make_id( '' );
			}
			$seen[ $id ]     = true;
			$st              = $l['status'] ?? 'awaiting';
			$out['loop_ins'][] = array(
				'id'           => $id,
				'party'        => $party,
				'note'         => $this->t( $l['note'] ?? '', 2000 ),
				'contacted_on' => $this->d( $l['contacted_on'] ?? '' ),
				'status'       => in_array( $st, self::LOOP_STATES, true ) ? $st : 'awaiting',
				'reply'        => $this->t( $l['reply'] ?? '', 4000 ),
			);
		}
		$seen = array();
		foreach ( array_slice( is_array( $in['events'] ?? null ) ? $in['events'] : array(), 0, 300 ) as $e ) {
			if ( ! is_array( $e ) ) {
				continue;
			}
			$text = $this->t( $e['text'] ?? '', 4000 );
			$date = $this->d( $e['date'] ?? '' );
			if ( '' === $text && '' === $date ) {
				continue;
			}
			$id = $this->make_id( $e['id'] ?? '' );
			while ( isset( $seen[ $id ] ) ) {
				$id = $this->make_id( '' );
			}
			$seen[ $id ]     = true;
			$type            = $e['type'] ?? 'note';
			$out['events'][] = array(
				'id'          => $id,
				'date'        => $date,
				'type'        => in_array( $type, self::EVENTS, true ) ? $type : 'note',
				'text'        => $text,
				'voided'      => ! empty( $e['voided'] ),
				'void_reason' => $this->s( $e['void_reason'] ?? '', 300 ),
			);
		}
		return $out;
	}

	private function clean_cases( array $in ) {
		$out = array();
		foreach ( array_slice( $in, 0, 200 ) as $c ) {
			if ( ! is_array( $c ) ) {
				continue;
			}
			$cl = $this->clean_case( $c, null );
			if ( '' === $cl['subject'] ) {
				continue;
			}
			unset( $cl['rev'], $cl['asks'] );
			foreach ( $cl['loop_ins'] as &$l ) {
				unset( $l['id'] );
			}
			unset( $l );
			foreach ( $cl['events'] as &$e ) {
				unset( $e['id'] );
			}
			unset( $e );
			$out[] = $cl;
		}
		return $out;
	}

	/** @var bool Whether the gaza config block has been printed already. */
	private $gz_localized = false;

	public function gaza_shortcode( $atts ) {
		$a = shortcode_atts(
			array(
				'title' => 'Gaza Aid & Accountability Desk',
				'intro' => '',
			),
			$atts,
			'gaza_desk'
		);

		$can = $this->can_edit();

		if ( ! wp_script_is( 'outreach-desk', 'registered' ) ) {
			$this->register_assets();
		}
		wp_enqueue_style( 'outreach-desk' );
		wp_enqueue_script( 'outreach-desk-gaza' );
		if ( ! $this->gz_localized ) {
			$this->gz_localized = true;
			wp_localize_script(
				'outreach-desk-gaza',
				'GAZA_DESK',
				array(
					'rest'  => esc_url_raw( rest_url( self::NS . '/' ) ),
					'nonce' => $can ? wp_create_nonce( 'wp_rest' ) : '',
					'ajax'  => $can ? esc_url_raw( admin_url( 'admin-ajax.php' ) ) : '',
				)
			);
		}

		if ( $can && ! defined( 'DONOTCACHEPAGE' ) ) {
			define( 'DONOTCACHEPAGE', true );
		}

		return sprintf(
			'<div class="odesk gdesk" data-title="%s" data-intro="%s"></div><noscript><p>The Gaza Aid &amp; Accountability Desk needs JavaScript turned on.</p></noscript>',
			esc_attr( $a['title'] ),
			esc_attr( $a['intro'] )
		);
	}

	/* ------------------------------------------------------------------
	 * Government Misconduct Desk (added v1.9.0 at Keya's direction).
	 *
	 * A fourth desk in this plugin, for complaints about government
	 * officials and the investigations they trigger: the official
	 * complained about (a named individual, with role, agency and
	 * jurisdiction), the body the complaint was filed with, the
	 * reference number it carries, what we alleged, what the official
	 * said, what they did, how the two conflict, who we go to next,
	 * and who else is looped in and still owes a reply.
	 *
	 * Same hard rule as the Gaza desk, in code: a complaint record may
	 * not close without an outcome. And the same loud rule, in the
	 * rendering: an open record with no next step is a DEAD END and is
	 * flagged until it gets one. No dead ends allowed.
	 * ---------------------------------------------------------------- */

	const CPT_OFFICIAL = 'od_official';
	const META_OFFICIAL = '_od_odata';

	const OFFICIAL_CATS = array( 'ethics', 'abuse_of_power', 'civil_rights', 'corruption', 'obstruction', 'retaliation', 'other' );
	const OFFICIAL_CAT_LABEL = array(
		'ethics'        => 'Ethics violation',
		'abuse_of_power' => 'Abuse of power',
		'civil_rights'  => 'Civil rights violation',
		'corruption'    => 'Corruption / self-dealing',
		'obstruction'   => 'Obstruction',
		'retaliation'   => 'Retaliation',
		'other'         => 'Other misconduct',
	);
	// LOOP_STATES / LOOP_LABEL are shared with the Gaza desk (defined
	// in its section above) — same states, same labels, one definition.

	public function register_official_post_type() {
		register_post_type(
			self::CPT_OFFICIAL,
			array(
				'label'               => 'Misconduct desk records',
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

	private function all_official_posts() {
		return get_posts(
			array(
				'post_type'        => self::CPT_OFFICIAL,
				'post_status'      => 'publish',
				'numberposts'      => 500,
				'orderby'          => 'date',
				'order'            => 'ASC',
				'no_found_rows'    => true,
				'suppress_filters' => true,
			)
		);
	}

	private function get_official_post( $id ) {
		$post = get_post( $id );
		if ( $post && self::CPT_OFFICIAL === $post->post_type && 'publish' === $post->post_status ) {
			return $post;
		}
		return null;
	}

	private function load_official( $post ) {
		$raw  = get_post_meta( $post->ID, self::META_OFFICIAL, true );
		$data = is_string( $raw ) ? json_decode( $raw, true ) : null;
		$data = $this->clean_official( is_array( $data ) ? $data : array(), null );
		$data['id'] = (int) $post->ID;
		return $data;
	}

	private function save_official_meta( $post_id, array $data ) {
		unset( $data['id'], $data['derived'], $data['dead_end'] );
		$json = wp_json_encode( $data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES );
		update_post_meta( $post_id, self::META_OFFICIAL, wp_slash( $json ) );
	}

	private function official_dead_end( array $c ) {
		if ( ! empty( $c['closed'] ) ) {
			return false;
		}
		return '' === trim( (string) ( $c['next_who'] ?? '' ) ) && '' === trim( (string) ( $c['next_what'] ?? '' ) );
	}

	private function official_view( array $c, $can ) {
		$c['derived']  = self::derive( $c, current_time( 'Y-m-d' ) );
		$c['dead_end'] = $this->official_dead_end( $c );
		if ( ! $can ) {
			unset( $c['rev'], $c['private_notes'] );
		}
		return $c;
	}

	public function rest_officials_list() {
		$can = $this->can_edit();
		$out = array();
		foreach ( $this->all_official_posts() as $post ) {
			$c = $this->load_official( $post );
			if ( ! $can && empty( $c['public'] ) ) {
				continue;
			}
			$out[] = $this->official_view( $c, $can );
		}
		return $this->respond(
			array(
				'can_edit' => $can,
				'officials' => $out,
			)
		);
	}

	public function rest_officials_export() {
		$out = array();
		foreach ( $this->all_official_posts() as $post ) {
			$c = $this->load_official( $post );
			unset( $c['id'], $c['rev'] );
			$out[] = $c;
		}
		return $this->respond(
			array(
				'exported_at' => gmdate( 'c' ),
				'site'        => home_url(),
				'officials'    => $out,
			)
		);
	}

	public function rest_official_create( WP_REST_Request $req ) {
		$body = $req->get_json_params();
		if ( ! is_array( $body ) ) {
			return new WP_Error( 'od_bad_body', 'Send JSON.', array( 'status' => 400 ) );
		}
		$data = $this->clean_official( $body, null );
		if ( '' === $data['subject'] ) {
			return new WP_Error( 'od_need_subject', 'A subject is required.', array( 'status' => 400 ) );
		}
		if ( ! empty( $data['closed'] ) && '' === $data['outcome'] ) {
			return new WP_Error( 'od_need_outcome', 'A complaint record cannot be closed without an outcome. No dead ends.', array( 'status' => 400 ) );
		}
		$data['rev'] = 1;
		$id = wp_insert_post(
			wp_slash(
				array(
					'post_type'    => self::CPT_OFFICIAL,
					'post_status'  => 'publish',
					'post_title'   => $data['subject'],
					'post_content' => '',
				)
			),
			true
		);
		if ( is_wp_error( $id ) ) {
			return $id;
		}
		$this->save_official_meta( $id, $data );
		return $this->respond( $this->official_view( $this->load_official( get_post( $id ) ), true ), 201 );
	}

	public function rest_official_update( WP_REST_Request $req ) {
		$post = $this->get_official_post( (int) $req['id'] );
		if ( ! $post ) {
			return new WP_Error( 'od_not_found', 'No such complaint record.', array( 'status' => 404 ) );
		}
		$body = $req->get_json_params();
		if ( ! is_array( $body ) ) {
			return new WP_Error( 'od_bad_body', 'Send JSON.', array( 'status' => 400 ) );
		}
		$prev = $this->load_official( $post );
		if ( (int) ( $body['rev'] ?? -1 ) !== (int) $prev['rev'] ) {
			return $this->respond(
				array(
					'code'    => 'od_conflict',
					'message' => 'This record was changed somewhere else. Reloaded the latest version.',
					'record'  => $this->official_view( $prev, true ),
				),
				409
			);
		}
		$data = $this->clean_official( $body, $prev );
		if ( '' === $data['subject'] ) {
			return new WP_Error( 'od_need_subject', 'A subject is required.', array( 'status' => 400 ) );
		}
		if ( ! empty( $data['closed'] ) && '' === $data['outcome'] ) {
			return new WP_Error( 'od_need_outcome', 'A complaint record cannot be closed without an outcome. No dead ends.', array( 'status' => 400 ) );
		}
		$data['rev'] = (int) $prev['rev'] + 1;
		wp_update_post(
			wp_slash(
				array(
					'ID'         => $post->ID,
					'post_title' => $data['subject'],
				)
			)
		);
		$this->save_official_meta( $post->ID, $data );
		return $this->respond( $this->official_view( $this->load_official( get_post( $post->ID ) ), true ) );
	}

	public function rest_official_delete( WP_REST_Request $req ) {
		$post = $this->get_official_post( (int) $req['id'] );
		if ( ! $post ) {
			return new WP_Error( 'od_not_found', 'No such complaint record.', array( 'status' => 404 ) );
		}
		wp_trash_post( $post->ID );
		return $this->respond( array( 'deleted' => true, 'id' => $post->ID ) );
	}

	public function rest_officials_import( WP_REST_Request $req ) {
		$body = $req->get_json_params();
		if ( ! is_array( $body ) || ! isset( $body['officials'] ) || ! is_array( $body['officials'] ) ) {
			return new WP_Error( 'od_bad_body', 'Send JSON like {"officials":[...]}.', array( 'status' => 400 ) );
		}
		$records = $this->clean_officials( $body['officials'] );
		foreach ( $records as $c ) {
			if ( ! empty( $c['closed'] ) && '' === $c['outcome'] ) {
				return new WP_Error( 'od_need_outcome', 'A complaint record cannot be closed without an outcome. No dead ends.', array( 'status' => 400 ) );
			}
		}
		foreach ( $this->all_official_posts() as $post ) {
			wp_trash_post( $post->ID ); // recoverable for 30 days; export first if it matters.
		}
		foreach ( $records as $c ) {
			$c['rev'] = 1;
			$id = wp_insert_post(
				wp_slash(
					array(
						'post_type'    => self::CPT_OFFICIAL,
						'post_status'  => 'publish',
						'post_title'   => $c['subject'],
						'post_content' => '',
					)
				),
				true
			);
			if ( ! is_wp_error( $id ) ) {
				$this->save_official_meta( $id, $c );
			}
		}
		return $this->respond( array( 'synced' => true, 'count' => count( $records ) ) );
	}

	/**
	 * Clean one complaint record. Every field is rebuilt from known types. Events
	 * keep the thread event shape so the shared derive() clock works;
	 * looped-in parties and events keep stable ids across saves.
	 */
	private function clean_official( array $in, $prev ) {
		$cat = $in['category'] ?? 'ethics';
		$ch  = $in['channel'] ?? 'email';
		$out = array(
			'subject'          => $this->s( $in['subject'] ?? '', 240 ),
			'category'         => in_array( $cat, self::OFFICIAL_CATS, true ) ? $cat : 'ethics',
			'official_name'    => $this->s( $in['official_name'] ?? '', 160 ),
			'official_role'    => $this->s( $in['official_role'] ?? '', 240 ),
			'official_agency'  => $this->s( $in['official_agency'] ?? '', 160 ),
			'jurisdiction'     => $this->s( $in['jurisdiction'] ?? '', 120 ),
			'filed_with'       => $this->s( $in['filed_with'] ?? '', 160 ),
			'filed_on'         => $this->d( $in['filed_on'] ?? '' ),
			'reference_no'     => $this->s( $in['reference_no'] ?? '', 120 ),
			'channel'          => in_array( $ch, self::CHANNELS, true ) ? $ch : 'email',
			'complaint'        => $this->t( $in['complaint'] ?? '', 8000 ),
			'they_said'        => $this->t( $in['they_said'] ?? '', 8000 ),
			'they_did'         => $this->t( $in['they_did'] ?? '', 8000 ),
			'conflict'         => $this->t( $in['conflict'] ?? '', 8000 ),
			'next_who'         => $this->s( $in['next_who'] ?? '', 240 ),
			'next_what'        => $this->t( $in['next_what'] ?? '', 2000 ),
			'next_by'          => $this->d( $in['next_by'] ?? '' ),
			'window_days'      => max( 1, min( 60, (int) ( $in['window_days'] ?? 7 ) ) ),
			'business_days'    => ( $in['business_days'] ?? true ) !== false,
			'expected_override' => $this->d( $in['expected_override'] ?? '' ),
			'public'           => ! empty( $in['public'] ),
			'closed'           => ! empty( $in['closed'] ),
			'closed_on'        => $this->d( $in['closed_on'] ?? '' ),
			'outcome'          => $this->t( $in['outcome'] ?? '', 8000 ),
			'private_notes'    => $this->t( $in['private_notes'] ?? '', 8000 ),
			'loop_ins'         => array(),
			'events'           => array(),
			'asks'             => array(), // derive() reads this; records track asks in next_what instead.
			'rev'              => (int) ( $in['rev'] ?? 0 ),
		);
		$seen = array();
		foreach ( array_slice( is_array( $in['loop_ins'] ?? null ) ? $in['loop_ins'] : array(), 0, 50 ) as $l ) {
			if ( ! is_array( $l ) ) {
				continue;
			}
			$party = $this->s( $l['party'] ?? '', 200 );
			if ( '' === $party ) {
				continue;
			}
			$id = $this->make_id( $l['id'] ?? '' );
			while ( isset( $seen[ $id ] ) ) {
				$id = $this->make_id( '' );
			}
			$seen[ $id ]     = true;
			$st              = $l['status'] ?? 'awaiting';
			$out['loop_ins'][] = array(
				'id'           => $id,
				'party'        => $party,
				'note'         => $this->t( $l['note'] ?? '', 2000 ),
				'contacted_on' => $this->d( $l['contacted_on'] ?? '' ),
				'status'       => in_array( $st, self::LOOP_STATES, true ) ? $st : 'awaiting',
				'reply'        => $this->t( $l['reply'] ?? '', 4000 ),
			);
		}
		$seen = array();
		foreach ( array_slice( is_array( $in['events'] ?? null ) ? $in['events'] : array(), 0, 300 ) as $e ) {
			if ( ! is_array( $e ) ) {
				continue;
			}
			$text = $this->t( $e['text'] ?? '', 4000 );
			$date = $this->d( $e['date'] ?? '' );
			if ( '' === $text && '' === $date ) {
				continue;
			}
			$id = $this->make_id( $e['id'] ?? '' );
			while ( isset( $seen[ $id ] ) ) {
				$id = $this->make_id( '' );
			}
			$seen[ $id ]     = true;
			$type            = $e['type'] ?? 'note';
			$out['events'][] = array(
				'id'          => $id,
				'date'        => $date,
				'type'        => in_array( $type, self::EVENTS, true ) ? $type : 'note',
				'text'        => $text,
				'voided'      => ! empty( $e['voided'] ),
				'void_reason' => $this->s( $e['void_reason'] ?? '', 300 ),
			);
		}
		return $out;
	}

	private function clean_officials( array $in ) {
		$out = array();
		foreach ( array_slice( $in, 0, 200 ) as $c ) {
			if ( ! is_array( $c ) ) {
				continue;
			}
			$cl = $this->clean_official( $c, null );
			if ( '' === $cl['subject'] ) {
				continue;
			}
			unset( $cl['rev'], $cl['asks'] );
			foreach ( $cl['loop_ins'] as &$l ) {
				unset( $l['id'] );
			}
			unset( $l );
			foreach ( $cl['events'] as &$e ) {
				unset( $e['id'] );
			}
			unset( $e );
			$out[] = $cl;
		}
		return $out;
	}

	/** @var bool Whether the misconduct config block has been printed already. */
	private $mc_localized = false;

	public function misconduct_shortcode( $atts ) {
		$a = shortcode_atts(
			array(
				'title' => 'Government Misconduct Desk',
				'intro' => '',
			),
			$atts,
			'misconduct_desk'
		);

		$can = $this->can_edit();

		if ( ! wp_script_is( 'outreach-desk', 'registered' ) ) {
			$this->register_assets();
		}
		wp_enqueue_style( 'outreach-desk' );
		wp_enqueue_script( 'outreach-desk-misconduct' );
		if ( ! $this->mc_localized ) {
			$this->mc_localized = true;
			wp_localize_script(
				'outreach-desk-misconduct',
				'MISCONDUCT_DESK',
				array(
					'rest'  => esc_url_raw( rest_url( self::NS . '/' ) ),
					'nonce' => $can ? wp_create_nonce( 'wp_rest' ) : '',
					'ajax'  => $can ? esc_url_raw( admin_url( 'admin-ajax.php' ) ) : '',
				)
			);
		}

		if ( $can && ! defined( 'DONOTCACHEPAGE' ) ) {
			define( 'DONOTCACHEPAGE', true );
		}

		return sprintf(
			'<div class="odesk mdesk" data-title="%s" data-intro="%s"></div><noscript><p>The Government Misconduct Desk needs JavaScript turned on.</p></noscript>',
			esc_attr( $a['title'] ),
			esc_attr( $a['intro'] )
		);
	}
	/* ------------------------------------------------------------------
	 * Displaced / Targeted Individuals Desk (added v1.10.0 at Keya's
	 * direction).
	 *
	 * A fifth desk in this plugin, for people who were fired or pushed
	 * out for bad reasons: the person (a named individual, with the
	 * role they held), the institution that fired them, the reason the
	 * institution gave, what actually happened, where we took it
	 * (filed with, reference number), what we demanded, what the
	 * institution said, what they did, how the two conflict, who we go
	 * to next, and who else is looped in and still owes a reply.
	 *
	 * Same hard rule as the Gaza and Misconduct desks, in code: a
	 * record may not close without an outcome. And the same loud rule,
	 * in the rendering: an open record with no next step is a DEAD END
	 * and is flagged until it gets one. No dead ends allowed.
	 * ---------------------------------------------------------------- */

	const CPT_PERSON = 'od_person';
	const META_PERSON = '_od_pdata';

	const PERSON_CATS = array( 'whistleblower', 'retaliation', 'discrimination', 'free_speech', 'union_activity', 'political', 'other' );
	const PERSON_CAT_LABEL = array(
		'whistleblower'  => 'Whistleblower retaliation',
		'retaliation'    => 'Retaliation',
		'discrimination' => 'Discrimination',
		'free_speech'    => 'Speech / expression',
		'union_activity' => 'Union activity',
		'political'      => 'Political targeting',
		'other'          => 'Other targeting',
	);
	// LOOP_STATES / LOOP_LABEL are shared with the Gaza desk (defined
	// in its section above) — same states, same labels, one definition.

	public function register_person_post_type() {
		register_post_type(
			self::CPT_PERSON,
			array(
				'label'               => 'Displaced individuals desk records',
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

	private function all_person_posts() {
		return get_posts(
			array(
				'post_type'        => self::CPT_PERSON,
				'post_status'      => 'publish',
				'numberposts'      => 500,
				'orderby'          => 'date',
				'order'            => 'ASC',
				'no_found_rows'    => true,
				'suppress_filters' => true,
			)
		);
	}

	private function get_person_post( $id ) {
		$post = get_post( $id );
		if ( $post && self::CPT_PERSON === $post->post_type && 'publish' === $post->post_status ) {
			return $post;
		}
		return null;
	}

	private function load_person( $post ) {
		$raw  = get_post_meta( $post->ID, self::META_PERSON, true );
		$data = is_string( $raw ) ? json_decode( $raw, true ) : null;
		$data = $this->clean_person( is_array( $data ) ? $data : array(), null );
		$data['id'] = (int) $post->ID;
		return $data;
	}

	private function save_person_meta( $post_id, array $data ) {
		unset( $data['id'], $data['derived'], $data['dead_end'] );
		$json = wp_json_encode( $data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES );
		update_post_meta( $post_id, self::META_PERSON, wp_slash( $json ) );
	}

	private function person_dead_end( array $c ) {
		if ( ! empty( $c['closed'] ) ) {
			return false;
		}
		return '' === trim( (string) ( $c['next_who'] ?? '' ) ) && '' === trim( (string) ( $c['next_what'] ?? '' ) );
	}

	private function person_view( array $c, $can ) {
		$c['derived']  = self::derive( $c, current_time( 'Y-m-d' ) );
		$c['dead_end'] = $this->person_dead_end( $c );
		if ( ! $can ) {
			unset( $c['rev'], $c['private_notes'] );
		}
		return $c;
	}

	public function rest_persons_list() {
		$can = $this->can_edit();
		$out = array();
		foreach ( $this->all_person_posts() as $post ) {
			$c = $this->load_person( $post );
			if ( ! $can && empty( $c['public'] ) ) {
				continue;
			}
			$out[] = $this->person_view( $c, $can );
		}
		return $this->respond(
			array(
				'can_edit' => $can,
				'persons' => $out,
			)
		);
	}

	public function rest_persons_export() {
		$out = array();
		foreach ( $this->all_person_posts() as $post ) {
			$c = $this->load_person( $post );
			unset( $c['id'], $c['rev'] );
			$out[] = $c;
		}
		return $this->respond(
			array(
				'exported_at' => gmdate( 'c' ),
				'site'        => home_url(),
				'persons'     => $out,
			)
		);
	}

	public function rest_person_create( WP_REST_Request $req ) {
		$body = $req->get_json_params();
		if ( ! is_array( $body ) ) {
			return new WP_Error( 'od_bad_body', 'Send JSON.', array( 'status' => 400 ) );
		}
		$data = $this->clean_person( $body, null );
		if ( '' === $data['subject'] ) {
			return new WP_Error( 'od_need_subject', 'A subject is required.', array( 'status' => 400 ) );
		}
		if ( ! empty( $data['closed'] ) && '' === $data['outcome'] ) {
			return new WP_Error( 'od_need_outcome', 'A record cannot be closed without an outcome. No dead ends.', array( 'status' => 400 ) );
		}
		$data['rev'] = 1;
		$id = wp_insert_post(
			wp_slash(
				array(
					'post_type'    => self::CPT_PERSON,
					'post_status'  => 'publish',
					'post_title'   => $data['subject'],
					'post_content' => '',
				)
			),
			true
		);
		if ( is_wp_error( $id ) ) {
			return $id;
		}
		$this->save_person_meta( $id, $data );
		return $this->respond( $this->person_view( $this->load_person( get_post( $id ) ), true ), 201 );
	}

	public function rest_person_update( WP_REST_Request $req ) {
		$post = $this->get_person_post( (int) $req['id'] );
		if ( ! $post ) {
			return new WP_Error( 'od_not_found', 'No such record.', array( 'status' => 404 ) );
		}
		$body = $req->get_json_params();
		if ( ! is_array( $body ) ) {
			return new WP_Error( 'od_bad_body', 'Send JSON.', array( 'status' => 400 ) );
		}
		$prev = $this->load_person( $post );
		if ( (int) ( $body['rev'] ?? -1 ) !== (int) $prev['rev'] ) {
			return $this->respond(
				array(
					'code'    => 'od_conflict',
					'message' => 'This record was changed somewhere else. Reloaded the latest version.',
					'record'  => $this->person_view( $prev, true ),
				),
				409
			);
		}
		$data = $this->clean_person( $body, $prev );
		if ( '' === $data['subject'] ) {
			return new WP_Error( 'od_need_subject', 'A subject is required.', array( 'status' => 400 ) );
		}
		if ( ! empty( $data['closed'] ) && '' === $data['outcome'] ) {
			return new WP_Error( 'od_need_outcome', 'A record cannot be closed without an outcome. No dead ends.', array( 'status' => 400 ) );
		}
		$data['rev'] = (int) $prev['rev'] + 1;
		wp_update_post(
			wp_slash(
				array(
					'ID'         => $post->ID,
					'post_title' => $data['subject'],
				)
			)
		);
		$this->save_person_meta( $post->ID, $data );
		return $this->respond( $this->person_view( $this->load_person( get_post( $post->ID ) ), true ) );
	}

	public function rest_person_delete( WP_REST_Request $req ) {
		$post = $this->get_person_post( (int) $req['id'] );
		if ( ! $post ) {
			return new WP_Error( 'od_not_found', 'No such record.', array( 'status' => 404 ) );
		}
		wp_trash_post( $post->ID );
		return $this->respond( array( 'deleted' => true, 'id' => $post->ID ) );
	}

	public function rest_persons_import( WP_REST_Request $req ) {
		$body = $req->get_json_params();
		if ( ! is_array( $body ) || ! isset( $body['persons'] ) || ! is_array( $body['persons'] ) ) {
			return new WP_Error( 'od_bad_body', 'Send JSON like {"persons":[...]}.', array( 'status' => 400 ) );
		}
		$records = $this->clean_persons( $body['persons'] );
		foreach ( $records as $c ) {
			if ( ! empty( $c['closed'] ) && '' === $c['outcome'] ) {
				return new WP_Error( 'od_need_outcome', 'A record cannot be closed without an outcome. No dead ends.', array( 'status' => 400 ) );
			}
		}
		foreach ( $this->all_person_posts() as $post ) {
			wp_trash_post( $post->ID ); // recoverable for 30 days; export first if it matters.
		}
		foreach ( $records as $c ) {
			$c['rev'] = 1;
			$id = wp_insert_post(
				wp_slash(
					array(
						'post_type'    => self::CPT_PERSON,
						'post_status'  => 'publish',
						'post_title'   => $c['subject'],
						'post_content' => '',
					)
				),
				true
			);
			if ( ! is_wp_error( $id ) ) {
				$this->save_person_meta( $id, $c );
			}
		}
		return $this->respond( array( 'synced' => true, 'count' => count( $records ) ) );
	}

	/**
	 * Clean one displaced-individual record. Every field is rebuilt from known types. Events
	 * keep the thread event shape so the shared derive() clock works;
	 * looped-in parties and events keep stable ids across saves.
	 */
	private function clean_person( array $in, $prev ) {
		$cat = $in['category'] ?? 'retaliation';
		$ch  = $in['channel'] ?? 'email';
		$out = array(
			'subject'          => $this->s( $in['subject'] ?? '', 240 ),
			'category'         => in_array( $cat, self::PERSON_CATS, true ) ? $cat : 'retaliation',
			'person_name'      => $this->s( $in['person_name'] ?? '', 160 ),
			'person_role'      => $this->s( $in['person_role'] ?? '', 240 ),
			'institution'      => $this->s( $in['institution'] ?? '', 160 ),
			'jurisdiction'     => $this->s( $in['jurisdiction'] ?? '', 120 ),
			'fired_on'         => $this->d( $in['fired_on'] ?? '' ),
			'grounds_claimed'  => $this->t( $in['grounds_claimed'] ?? '', 4000 ),
			'what_happened'    => $this->t( $in['what_happened'] ?? '', 8000 ),
			'filed_with'       => $this->s( $in['filed_with'] ?? '', 160 ),
			'reference_no'     => $this->s( $in['reference_no'] ?? '', 120 ),
			'channel'          => in_array( $ch, self::CHANNELS, true ) ? $ch : 'email',
			'complaint'        => $this->t( $in['complaint'] ?? '', 8000 ),
			'they_said'        => $this->t( $in['they_said'] ?? '', 8000 ),
			'they_did'         => $this->t( $in['they_did'] ?? '', 8000 ),
			'conflict'         => $this->t( $in['conflict'] ?? '', 8000 ),
			'next_who'         => $this->s( $in['next_who'] ?? '', 240 ),
			'next_what'        => $this->t( $in['next_what'] ?? '', 2000 ),
			'next_by'          => $this->d( $in['next_by'] ?? '' ),
			'window_days'      => max( 1, min( 60, (int) ( $in['window_days'] ?? 7 ) ) ),
			'business_days'    => ( $in['business_days'] ?? true ) !== false,
			'expected_override' => $this->d( $in['expected_override'] ?? '' ),
			'public'           => ! empty( $in['public'] ),
			'closed'           => ! empty( $in['closed'] ),
			'closed_on'        => $this->d( $in['closed_on'] ?? '' ),
			'outcome'          => $this->t( $in['outcome'] ?? '', 8000 ),
			'private_notes'    => $this->t( $in['private_notes'] ?? '', 8000 ),
			'loop_ins'         => array(),
			'events'           => array(),
			'asks'             => array(), // derive() reads this; records track asks in next_what instead.
			'rev'              => (int) ( $in['rev'] ?? 0 ),
		);
		$seen = array();
		foreach ( array_slice( is_array( $in['loop_ins'] ?? null ) ? $in['loop_ins'] : array(), 0, 50 ) as $l ) {
			if ( ! is_array( $l ) ) {
				continue;
			}
			$party = $this->s( $l['party'] ?? '', 200 );
			if ( '' === $party ) {
				continue;
			}
			$id = $this->make_id( $l['id'] ?? '' );
			while ( isset( $seen[ $id ] ) ) {
				$id = $this->make_id( '' );
			}
			$seen[ $id ]     = true;
			$st              = $l['status'] ?? 'awaiting';
			$out['loop_ins'][] = array(
				'id'           => $id,
				'party'        => $party,
				'note'         => $this->t( $l['note'] ?? '', 2000 ),
				'contacted_on' => $this->d( $l['contacted_on'] ?? '' ),
				'status'       => in_array( $st, self::LOOP_STATES, true ) ? $st : 'awaiting',
				'reply'        => $this->t( $l['reply'] ?? '', 4000 ),
			);
		}
		$seen = array();
		foreach ( array_slice( is_array( $in['events'] ?? null ) ? $in['events'] : array(), 0, 300 ) as $e ) {
			if ( ! is_array( $e ) ) {
				continue;
			}
			$text = $this->t( $e['text'] ?? '', 4000 );
			$date = $this->d( $e['date'] ?? '' );
			if ( '' === $text && '' === $date ) {
				continue;
			}
			$id = $this->make_id( $e['id'] ?? '' );
			while ( isset( $seen[ $id ] ) ) {
				$id = $this->make_id( '' );
			}
			$seen[ $id ]     = true;
			$type            = $e['type'] ?? 'note';
			$out['events'][] = array(
				'id'          => $id,
				'date'        => $date,
				'type'        => in_array( $type, self::EVENTS, true ) ? $type : 'note',
				'text'        => $text,
				'voided'      => ! empty( $e['voided'] ),
				'void_reason' => $this->s( $e['void_reason'] ?? '', 300 ),
			);
		}
		return $out;
	}

	private function clean_persons( array $in ) {
		$out = array();
		foreach ( array_slice( $in, 0, 200 ) as $c ) {
			if ( ! is_array( $c ) ) {
				continue;
			}
			$cl = $this->clean_person( $c, null );
			if ( '' === $cl['subject'] ) {
				continue;
			}
			unset( $cl['rev'], $cl['asks'] );
			foreach ( $cl['loop_ins'] as &$l ) {
				unset( $l['id'] );
			}
			unset( $l );
			foreach ( $cl['events'] as &$e ) {
				unset( $e['id'] );
			}
			unset( $e );
			$out[] = $cl;
		}
		return $out;
	}

	/** @var bool Whether the displaced config block has been printed already. */
	private $dp_localized = false;

	public function displaced_shortcode( $atts ) {
		$a = shortcode_atts(
			array(
				'title' => 'Displaced / Targeted Individuals Desk',
				'intro' => '',
			),
			$atts,
			'displaced_desk'
		);

		$can = $this->can_edit();

		if ( ! wp_script_is( 'outreach-desk', 'registered' ) ) {
			$this->register_assets();
		}
		wp_enqueue_style( 'outreach-desk' );
		wp_enqueue_script( 'outreach-desk-displaced' );
		if ( ! $this->dp_localized ) {
			$this->dp_localized = true;
			wp_localize_script(
				'outreach-desk-displaced',
				'DISPLACED_DESK',
				array(
					'rest'  => esc_url_raw( rest_url( self::NS . '/' ) ),
					'nonce' => $can ? wp_create_nonce( 'wp_rest' ) : '',
					'ajax'  => $can ? esc_url_raw( admin_url( 'admin-ajax.php' ) ) : '',
				)
			);
		}

		if ( $can && ! defined( 'DONOTCACHEPAGE' ) ) {
			define( 'DONOTCACHEPAGE', true );
		}

		return sprintf(
			'<div class="odesk ddesk" data-title="%s" data-intro="%s"></div><noscript><p>The Displaced / Targeted Individuals Desk needs JavaScript turned on.</p></noscript>',
			esc_attr( $a['title'] ),
			esc_attr( $a['intro'] )
		);
	}
	/* ------------------------------------------------------------------
	 * FOIA Tracking Desk (added v1.11.0 at Keya's direction).
	 *
	 * A sixth desk in this plugin, for FOIA and Privacy Act requests:
	 * the agency asked (and the office inside it), what we asked for,
	 * when it was filed, the reference or case number it carries,
	 * what the agency said, what it did, how the two conflict, and —
	 * when a production lands — what they actually gave us, kept on
	 * the record. Plus who we go to next and who else is looped in
	 * and still owes a reply.
	 *
	 * Same hard rule as the other desks, in code: a record may not
	 * close without an outcome. And the same loud rule, in the
	 * rendering: an open record with no next step is a DEAD END and
	 * is flagged until it gets one. No dead ends allowed.
	 * ---------------------------------------------------------------- */

	const CPT_FOIA = 'od_foia';
	const META_FOIA = '_od_fdata';

	const FOIA_CATS = array( 'foia', 'privacy_act', 'combined', 'appeal', 'other' );
	const FOIA_CAT_LABEL = array(
		'foia'        => 'FOIA request',
		'privacy_act' => 'Privacy Act request',
		'combined'    => 'FOIA + Privacy Act',
		'appeal'      => 'Administrative appeal',
		'other'       => 'Other request',
	);
	// LOOP_STATES / LOOP_LABEL are shared with the Gaza desk (defined
	// in its section above) — same states, same labels, one definition.

	public function register_foia_post_type() {
		register_post_type(
			self::CPT_FOIA,
			array(
				'label'               => 'FOIA desk records',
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

	private function all_foia_posts() {
		return get_posts(
			array(
				'post_type'        => self::CPT_FOIA,
				'post_status'      => 'publish',
				'numberposts'      => 500,
				'orderby'          => 'date',
				'order'            => 'ASC',
				'no_found_rows'    => true,
				'suppress_filters' => true,
			)
		);
	}

	private function get_foia_post( $id ) {
		$post = get_post( $id );
		if ( $post && self::CPT_FOIA === $post->post_type && 'publish' === $post->post_status ) {
			return $post;
		}
		return null;
	}

	private function load_foia( $post ) {
		$raw  = get_post_meta( $post->ID, self::META_FOIA, true );
		$data = is_string( $raw ) ? json_decode( $raw, true ) : null;
		$data = $this->clean_foia( is_array( $data ) ? $data : array(), null );
		$data['id'] = (int) $post->ID;
		return $data;
	}

	private function save_foia_meta( $post_id, array $data ) {
		unset( $data['id'], $data['derived'], $data['dead_end'] );
		$json = wp_json_encode( $data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES );
		update_post_meta( $post_id, self::META_FOIA, wp_slash( $json ) );
	}

	private function foia_dead_end( array $c ) {
		if ( ! empty( $c['closed'] ) ) {
			return false;
		}
		return '' === trim( (string) ( $c['next_who'] ?? '' ) ) && '' === trim( (string) ( $c['next_what'] ?? '' ) );
	}

	private function foia_view( array $c, $can ) {
		$c['derived']  = self::derive( $c, current_time( 'Y-m-d' ) );
		$c['dead_end'] = $this->foia_dead_end( $c );
		if ( ! $can ) {
			unset( $c['rev'], $c['private_notes'] );
		}
		return $c;
	}

	public function rest_foia_list() {
		$can = $this->can_edit();
		$out = array();
		foreach ( $this->all_foia_posts() as $post ) {
			$c = $this->load_foia( $post );
			if ( ! $can && empty( $c['public'] ) ) {
				continue;
			}
			$out[] = $this->foia_view( $c, $can );
		}
		return $this->respond(
			array(
				'can_edit' => $can,
				'requests' => $out,
			)
		);
	}

	public function rest_foia_export() {
		$out = array();
		foreach ( $this->all_foia_posts() as $post ) {
			$c = $this->load_foia( $post );
			unset( $c['id'], $c['rev'] );
			$out[] = $c;
		}
		return $this->respond(
			array(
				'exported_at' => gmdate( 'c' ),
				'site'        => home_url(),
				'requests'    => $out,
			)
		);
	}

	public function rest_foia_create( WP_REST_Request $req ) {
		$body = $req->get_json_params();
		if ( ! is_array( $body ) ) {
			return new WP_Error( 'od_bad_body', 'Send JSON.', array( 'status' => 400 ) );
		}
		$data = $this->clean_foia( $body, null );
		if ( '' === $data['subject'] ) {
			return new WP_Error( 'od_need_subject', 'A subject is required.', array( 'status' => 400 ) );
		}
		if ( ! empty( $data['closed'] ) && '' === $data['outcome'] ) {
			return new WP_Error( 'od_need_outcome', 'A record cannot be closed without an outcome. No dead ends.', array( 'status' => 400 ) );
		}
		$data['rev'] = 1;
		$id = wp_insert_post(
			wp_slash(
				array(
					'post_type'    => self::CPT_FOIA,
					'post_status'  => 'publish',
					'post_title'   => $data['subject'],
					'post_content' => '',
				)
			),
			true
		);
		if ( is_wp_error( $id ) ) {
			return $id;
		}
		$this->save_foia_meta( $id, $data );
		return $this->respond( $this->foia_view( $this->load_foia( get_post( $id ) ), true ), 201 );
	}

	public function rest_foia_update( WP_REST_Request $req ) {
		$post = $this->get_foia_post( (int) $req['id'] );
		if ( ! $post ) {
			return new WP_Error( 'od_not_found', 'No such record.', array( 'status' => 404 ) );
		}
		$body = $req->get_json_params();
		if ( ! is_array( $body ) ) {
			return new WP_Error( 'od_bad_body', 'Send JSON.', array( 'status' => 400 ) );
		}
		$prev = $this->load_foia( $post );
		if ( (int) ( $body['rev'] ?? -1 ) !== (int) $prev['rev'] ) {
			return $this->respond(
				array(
					'code'    => 'od_conflict',
					'message' => 'This record was changed somewhere else. Reloaded the latest version.',
					'record'  => $this->foia_view( $prev, true ),
				),
				409
			);
		}
		$data = $this->clean_foia( $body, $prev );
		if ( '' === $data['subject'] ) {
			return new WP_Error( 'od_need_subject', 'A subject is required.', array( 'status' => 400 ) );
		}
		if ( ! empty( $data['closed'] ) && '' === $data['outcome'] ) {
			return new WP_Error( 'od_need_outcome', 'A record cannot be closed without an outcome. No dead ends.', array( 'status' => 400 ) );
		}
		$data['rev'] = (int) $prev['rev'] + 1;
		wp_update_post(
			wp_slash(
				array(
					'ID'         => $post->ID,
					'post_title' => $data['subject'],
				)
			)
		);
		$this->save_foia_meta( $post->ID, $data );
		return $this->respond( $this->foia_view( $this->load_foia( get_post( $post->ID ) ), true ) );
	}

	public function rest_foia_delete( WP_REST_Request $req ) {
		$post = $this->get_foia_post( (int) $req['id'] );
		if ( ! $post ) {
			return new WP_Error( 'od_not_found', 'No such record.', array( 'status' => 404 ) );
		}
		wp_trash_post( $post->ID );
		return $this->respond( array( 'deleted' => true, 'id' => $post->ID ) );
	}

	public function rest_foia_import( WP_REST_Request $req ) {
		$body = $req->get_json_params();
		if ( ! is_array( $body ) || ! isset( $body['requests'] ) || ! is_array( $body['requests'] ) ) {
			return new WP_Error( 'od_bad_body', 'Send JSON like {"requests":[...]}.', array( 'status' => 400 ) );
		}
		$records = $this->clean_foias( $body['requests'] );
		foreach ( $records as $c ) {
			if ( ! empty( $c['closed'] ) && '' === $c['outcome'] ) {
				return new WP_Error( 'od_need_outcome', 'A record cannot be closed without an outcome. No dead ends.', array( 'status' => 400 ) );
			}
		}
		foreach ( $this->all_foia_posts() as $post ) {
			wp_trash_post( $post->ID ); // recoverable for 30 days; export first if it matters.
		}
		foreach ( $records as $c ) {
			$c['rev'] = 1;
			$id = wp_insert_post(
				wp_slash(
					array(
						'post_type'    => self::CPT_FOIA,
						'post_status'  => 'publish',
						'post_title'   => $c['subject'],
						'post_content' => '',
					)
				),
				true
			);
			if ( ! is_wp_error( $id ) ) {
				$this->save_foia_meta( $id, $c );
			}
		}
		return $this->respond( array( 'synced' => true, 'count' => count( $records ) ) );
	}

	/**
	 * Clean one FOIA record. Every field is rebuilt from known types. Events
	 * keep the thread event shape so the shared derive() clock works;
	 * looped-in parties and events keep stable ids across saves.
	 */
	private function clean_foia( array $in, $prev ) {
		$cat = $in['category'] ?? 'foia';
		$ch  = $in['channel'] ?? 'email';
		$out = array(
			'subject'          => $this->s( $in['subject'] ?? '', 240 ),
			'category'         => in_array( $cat, self::FOIA_CATS, true ) ? $cat : 'foia',
			'agency'           => $this->s( $in['agency'] ?? '', 160 ),
			'agency_office'    => $this->s( $in['agency_office'] ?? '', 240 ),
			'jurisdiction'     => $this->s( $in['jurisdiction'] ?? '', 120 ),
			'filed_on'         => $this->d( $in['filed_on'] ?? '' ),
			'reference_no'     => $this->s( $in['reference_no'] ?? '', 120 ),
			'channel'          => in_array( $ch, self::CHANNELS, true ) ? $ch : 'email',
			'request_text'     => $this->t( $in['request_text'] ?? '', 8000 ),
			'they_said'        => $this->t( $in['they_said'] ?? '', 8000 ),
			'they_did'         => $this->t( $in['they_did'] ?? '', 8000 ),
			'conflict'         => $this->t( $in['conflict'] ?? '', 8000 ),
			'documents'        => $this->t( $in['documents'] ?? '', 8000 ),
			'next_who'         => $this->s( $in['next_who'] ?? '', 240 ),
			'next_what'        => $this->t( $in['next_what'] ?? '', 2000 ),
			'next_by'          => $this->d( $in['next_by'] ?? '' ),
			'window_days'      => max( 1, min( 60, (int) ( $in['window_days'] ?? 7 ) ) ),
			'business_days'    => ( $in['business_days'] ?? true ) !== false,
			'expected_override' => $this->d( $in['expected_override'] ?? '' ),
			'public'           => ! empty( $in['public'] ),
			'closed'           => ! empty( $in['closed'] ),
			'closed_on'        => $this->d( $in['closed_on'] ?? '' ),
			'outcome'          => $this->t( $in['outcome'] ?? '', 8000 ),
			'private_notes'    => $this->t( $in['private_notes'] ?? '', 8000 ),
			'loop_ins'         => array(),
			'events'           => array(),
			'asks'             => array(), // derive() reads this; records track asks in next_what instead.
			'rev'              => (int) ( $in['rev'] ?? 0 ),
		);
		$seen = array();
		foreach ( array_slice( is_array( $in['loop_ins'] ?? null ) ? $in['loop_ins'] : array(), 0, 50 ) as $l ) {
			if ( ! is_array( $l ) ) {
				continue;
			}
			$party = $this->s( $l['party'] ?? '', 200 );
			if ( '' === $party ) {
				continue;
			}
			$id = $this->make_id( $l['id'] ?? '' );
			while ( isset( $seen[ $id ] ) ) {
				$id = $this->make_id( '' );
			}
			$seen[ $id ]     = true;
			$st              = $l['status'] ?? 'awaiting';
			$out['loop_ins'][] = array(
				'id'           => $id,
				'party'        => $party,
				'note'         => $this->t( $l['note'] ?? '', 2000 ),
				'contacted_on' => $this->d( $l['contacted_on'] ?? '' ),
				'status'       => in_array( $st, self::LOOP_STATES, true ) ? $st : 'awaiting',
				'reply'        => $this->t( $l['reply'] ?? '', 4000 ),
			);
		}
		$seen = array();
		foreach ( array_slice( is_array( $in['events'] ?? null ) ? $in['events'] : array(), 0, 300 ) as $e ) {
			if ( ! is_array( $e ) ) {
				continue;
			}
			$text = $this->t( $e['text'] ?? '', 4000 );
			$date = $this->d( $e['date'] ?? '' );
			if ( '' === $text && '' === $date ) {
				continue;
			}
			$id = $this->make_id( $e['id'] ?? '' );
			while ( isset( $seen[ $id ] ) ) {
				$id = $this->make_id( '' );
			}
			$seen[ $id ]     = true;
			$type            = $e['type'] ?? 'note';
			$out['events'][] = array(
				'id'          => $id,
				'date'        => $date,
				'type'        => in_array( $type, self::EVENTS, true ) ? $type : 'note',
				'text'        => $text,
				'voided'      => ! empty( $e['voided'] ),
				'void_reason' => $this->s( $e['void_reason'] ?? '', 300 ),
			);
		}
		return $out;
	}

	private function clean_foias( array $in ) {
		$out = array();
		foreach ( array_slice( $in, 0, 200 ) as $c ) {
			if ( ! is_array( $c ) ) {
				continue;
			}
			$cl = $this->clean_foia( $c, null );
			if ( '' === $cl['subject'] ) {
				continue;
			}
			unset( $cl['rev'], $cl['asks'] );
			foreach ( $cl['loop_ins'] as &$l ) {
				unset( $l['id'] );
			}
			unset( $l );
			foreach ( $cl['events'] as &$e ) {
				unset( $e['id'] );
			}
			unset( $e );
			$out[] = $cl;
		}
		return $out;
	}

	/** @var bool Whether the FOIA config block has been printed already. */
	private $fo_localized = false;

	public function foia_shortcode( $atts ) {
		$a = shortcode_atts(
			array(
				'title' => 'FOIA Tracking Desk',
				'intro' => '',
			),
			$atts,
			'foia_desk'
		);

		$can = $this->can_edit();

		if ( ! wp_script_is( 'outreach-desk', 'registered' ) ) {
			$this->register_assets();
		}
		wp_enqueue_style( 'outreach-desk' );
		wp_enqueue_script( 'outreach-desk-foia' );
		if ( ! $this->fo_localized ) {
			$this->fo_localized = true;
			wp_localize_script(
				'outreach-desk-foia',
				'FOIA_DESK',
				array(
					'rest'  => esc_url_raw( rest_url( self::NS . '/' ) ),
					'nonce' => $can ? wp_create_nonce( 'wp_rest' ) : '',
					'ajax'  => $can ? esc_url_raw( admin_url( 'admin-ajax.php' ) ) : '',
				)
			);
		}

		if ( $can && ! defined( 'DONOTCACHEPAGE' ) ) {
			define( 'DONOTCACHEPAGE', true );
		}

		return sprintf(
			'<div class="odesk fdesk" data-title="%s" data-intro="%s"></div><noscript><p>The FOIA Tracking Desk needs JavaScript turned on.</p></noscript>',
			esc_attr( $a['title'] ),
			esc_attr( $a['intro'] )
		);
	}
}

register_deactivation_hook( __FILE__, array( 'Outreach_Desk', 'on_deactivate' ) );
Outreach_Desk::init();
