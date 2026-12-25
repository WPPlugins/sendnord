<?php
/**
 * WordPress users → Sendnord contacts, for the roles the owner picks.
 *
 * Each user becomes a contact with a "Created Account" event (at the time they
 * registered), so segments and account-based automations work. This never
 * subscribes anyone: contacts that only come from events get no marketing
 * email until they sign up through a form or opt-in checkbox. Existing users
 * are added as history (events older than a day never start automations).
 *
 * @package Sendnord
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Sendnord_Users {
	const BACKFILL_HOOK = 'sendnord_users_backfill';
	const BATCH         = 200;

	public static function init() {
		add_action( self::BACKFILL_HOOK, array( __CLASS__, 'backfill_batch' ) );
		if ( ! Sendnord_Settings::connected() || ! Sendnord_Settings::get( 'users_sync' ) ) {
			return;
		}
		add_action( 'user_register', array( __CLASS__, 'on_user' ), 30 );
		add_action( 'set_user_role', array( __CLASS__, 'on_user' ), 30 );
		add_action( 'add_user_role', array( __CLASS__, 'on_user' ), 30 );
	}

	public static function roles() {
		$roles = Sendnord_Settings::get( 'users_roles' );
		return is_array( $roles ) ? array_values( array_filter( array_map( 'sanitize_key', $roles ) ) ) : array();
	}

	public static function selected( $user ) {
		return $user && is_email( $user->user_email ) && array_intersect( (array) $user->roles, self::roles() );
	}

	/** The account event: one per user (its unique_id makes repeats harmless). */
	public static function event( $user ) {
		$registered = strtotime( (string) $user->user_registered . ' UTC' );
		return array(
			'email'       => (string) $user->user_email,
			'name'        => 'Created Account',
			'unique_id'   => 'wp:' . Sendnord_Woo::store_key() . ':user:' . (int) $user->ID,
			'occurred_at' => $registered ? $registered : time(),
			'properties'  => array(
				'roles'    => array_values( (array) $user->roles ),
				'site_url' => home_url( '/' ),
				'source'   => 'wordpress',
			),
		);
	}

	public static function profile( $user ) {
		$name = trim( get_user_meta( $user->ID, 'first_name', true ) . ' ' . get_user_meta( $user->ID, 'last_name', true ) );
		return $name ? array( 'name' => $name ) : array();
	}

	/** @var bool[] users already queued in this request, by ID */
	private static $queued = array();

	/**
	 * A new user, or one whose role changed into a selected role. A new user
	 * fires set_user_role and then user_register: queued once.
	 */
	public static function on_user( $user_id ) {
		$user = get_userdata( (int) $user_id );
		if ( ! self::selected( $user ) || isset( self::$queued[ (int) $user->ID ] ) ) {
			return;
		}
		self::$queued[ (int) $user->ID ] = true;
		$job     = array(
			'method'  => 'POST',
			'path'    => '/events/bulk',
			'body'    => array(
				'events' => array( self::event( $user ) ),
				'source' => 'wordpress',
			),
			'context' => 'user ' . (int) $user->ID,
		);
		$profile = self::profile( $user );
		if ( $profile ) {
			$job['then'] = array(
				'method'  => 'PUT',
				'path'    => '/subscribers/' . rawurlencode( $user->user_email ),
				'query'   => array( 'identified_by' => 'email' ),
				'body'    => $profile,
				'context' => 'user ' . (int) $user->ID,
			);
		}
		Sendnord_Queue::push( $job );
	}

	public static function start_backfill() {
		Sendnord_Settings::update(
			array(
				'users_state' => array(
					'page'    => 1,
					'users'   => 0,
					'started' => time(),
					'done'    => false,
				),
			)
		);
		wp_schedule_single_event( time() + 5, self::BACKFILL_HOOK );
	}

	/** 200 users a run, as history. */
	public static function backfill_batch() {
		$state = Sendnord_Settings::get( 'users_state' );
		if ( ! is_array( $state ) || ! empty( $state['done'] ) || empty( $state['page'] ) || ! self::roles() ) {
			return;
		}
		$users  = get_users(
			array(
				'role__in' => self::roles(),
				'number'   => self::BATCH,
				'paged'    => (int) $state['page'],
				'orderby'  => 'ID',
				'order'    => 'ASC',
			)
		);
		$events = array();
		foreach ( $users as $user ) {
			if ( is_email( $user->user_email ) ) {
				$events[] = self::event( $user );
			}
		}
		try {
			if ( $events ) {
				Sendnord_Api::request(
					'POST',
					'/events/bulk',
					array(
						'events' => $events,
						'source' => 'wordpress',
					)
				);
			}
		} catch ( Sendnord_Api_Error $e ) {
			if ( $e->retryable ) {
				wp_schedule_single_event( time() + max( 60, $e->retry_after ), self::BACKFILL_HOOK );
				return;
			}
			Sendnord_Settings::record_error( 'users', $e->getMessage() );
			$state['done'] = true;
			Sendnord_Settings::update( array( 'users_state' => $state ) );
			return;
		}
		$state['users'] += count( $events );
		$state['page']  += 1;
		$state['done']   = count( $users ) < self::BATCH;
		Sendnord_Settings::update( array( 'users_state' => $state ) );
		if ( ! $state['done'] ) {
			wp_schedule_single_event( time() + 2, self::BACKFILL_HOOK );
		}
	}
}
