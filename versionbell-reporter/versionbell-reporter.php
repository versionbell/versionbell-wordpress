<?php
/**
 * Plugin Name:       VersionBell Reporter
 * Plugin URI:        https://versionbell.com/wordpress
 * Description:       Sends this site's software inventory (WordPress core, plugins, themes, PHP and database versions) to VersionBell, which tells you when any of it has a known vulnerability. No content, users or settings leave the site.
 * Version:           0.4.0
 * Requires at least: 5.8
 * Requires PHP:      7.4
 * Author:            VersionBell
 * Author URI:        https://versionbell.com
 * License:           GPL-2.0-or-later
 * License URI:       https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:       versionbell-reporter
 * Domain Path:       /languages
 * Network:           true
 * Update URI:        false
 *
 * Copyright 2026 Dynamic Solutions S.r.l.
 *
 * This program is free software; you can redistribute it and/or modify it under the terms of the GNU General Public
 * License as published by the Free Software Foundation; either version 2 of the License, or (at your option) any
 * later version. This program is distributed in the hope that it will be useful, but WITHOUT ANY WARRANTY; without
 * even the implied warranty of MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE. See the GNU General Public
 * License for more details: https://www.gnu.org/licenses/gpl-2.0.html
 *
 * The whole plugin is this one file, so that it also works as a must-use plugin: copy it into wp-content/mu-plugins.
 *
 * @package VersionBell_Reporter
 */

defined( 'ABSPATH' ) || exit;

// Two copies (this file in mu-plugins and the regular plugin too) must not both load. Everything below is declared
// inside this condition, at run time, so that PHP does not bind the classes when it compiles the second copy.
if ( ! defined( 'VERSIONBELL_REPORTER_VERSION' ) ) :

define( 'VERSIONBELL_REPORTER_VERSION', '0.4.0' );

/*
 * The product's display name, for all the texts of the plugin. The plugin header, readme.txt and the names of the
 * wp-config.php constants (VersionBell_Reporter::URL_CONSTANT and ::KEY_CONSTANT) carry it as plain text.
 */
define( 'VERSIONBELL_REPORTER_NAME', 'VersionBell' );

/**
 * The service used until another URL is saved in the settings or defined in wp-config.php: the hosted VersionBell, so
 * that a site connecting to it needs only its API key. Nothing is sent before a key is entered.
 */
define( 'VERSIONBELL_REPORTER_DEFAULT_URL', 'https://versionbell.com' );

/**
 * Bootstrap, configuration, state and scheduling.
 *
 * Settings and state are network options: plain options on a single site, one set for the whole network on a
 * multisite, which reports as one inventory. Schedules live in the WP-Cron of the main site.
 */
final class VersionBell_Reporter {

	const OPTION_SETTINGS = 'versionbell_reporter_settings';
	const OPTION_STATE    = 'versionbell_reporter_state';
	/** A row of the main site's options table, held while a report is being sent. */
	const OPTION_LOCK = 'versionbell_reporter_lock';

	const HOOK_DAILY = 'versionbell_reporter_daily';
	const HOOK_SEND  = 'versionbell_reporter_send';

	/** Constants in wp-config.php that take precedence over the settings and lock their fields. */
	const URL_CONSTANT = 'VERSIONBELL_URL';
	const KEY_CONSTANT = 'VERSIONBELL_API_KEY';

	/** Seconds between a change (a plugin activated, a theme switched, an update) and the report it causes. */
	const DEBOUNCE = 300;

	/** Failed automatic reports in a row after which administrators see a notice. */
	const NOTICE_AFTER_FAILURES = 3;

	/** Seconds after which a lock left by a report that died is taken over. */
	const LOCK_TIMEOUT = 120;

	/** @var string This file. */
	private static $file = '';

	/** @var array|null The configuration, computed once per request. */
	private static $config = null;

	/** @var bool This plugin is being deactivated: its own deactivated_plugin hook must not schedule a report. */
	private static $deactivating = false;

	/**
	 * Registers the hooks.
	 *
	 * @param string $file The plugin's main file.
	 */
	public static function boot( $file ) {
		self::$file = $file;
		if ( ! self::is_mu() ) {
			register_activation_hook( $file, array( __CLASS__, 'activate' ) );
			register_deactivation_hook( $file, array( __CLASS__, 'deactivate' ) );
		}
		add_action( 'init', array( __CLASS__, 'init' ) );
		add_action( self::HOOK_DAILY, array( __CLASS__, 'run_daily' ) );
		add_action( self::HOOK_SEND, array( __CLASS__, 'run_pending' ) );

		// What changes the inventory. Each one schedules a single report a few minutes later (schedule_soon()).
		add_action( 'upgrader_process_complete', array( __CLASS__, 'on_upgrade' ), 10, 2 );
		add_action( '_core_updated_successfully', array( __CLASS__, 'on_change' ), 10, 0 );
		add_action( 'activated_plugin', array( __CLASS__, 'on_plugin_change' ), 10, 1 );
		add_action( 'deactivated_plugin', array( __CLASS__, 'on_plugin_change' ), 10, 1 );
		add_action( 'deleted_plugin', array( __CLASS__, 'on_plugin_change' ), 10, 1 );
		add_action( 'switch_theme', array( __CLASS__, 'on_change' ), 10, 0 );
		add_action( 'deleted_theme', array( __CLASS__, 'on_change' ), 10, 0 );

		if ( is_admin() ) {
			VersionBell_Reporter_Admin::boot();
		}
	}

	/**
	 * Loads the translations and keeps the daily report scheduled. A must-use plugin has no activation hook, and some
	 * tools empty the cron list: the check runs on admin, cron and WP-CLI requests, never on visitors' page views.
	 */
	public static function init() {
		if ( ! self::is_mu() ) {
			// For a copy that does not come from wordpress.org, whose translations WordPress does not find by itself.
			load_plugin_textdomain( 'versionbell-reporter', false, dirname( plugin_basename( self::$file ) ) . '/languages' ); // phpcs:ignore PluginCheck.CodeAnalysis.DiscouragedFunctions
		}
		if ( ! ( is_admin() || wp_doing_cron() || ( defined( 'WP_CLI' ) && WP_CLI ) ) ) {
			return;
		}
		if ( is_multisite() && ! is_main_site() ) {
			return;
		}
		self::ensure_daily();
		$state = self::state();
		if ( empty( $state['last_attempt'] ) && ! wp_next_scheduled( self::HOOK_SEND ) ) {
			$config = self::config();
			if ( $config['ready'] ) {
				self::schedule_soon(); // the first report of a must-use install, or of keys defined in wp-config.php
			}
		}
	}

	/** Activation: the daily report, and a first report in a few minutes when the plugin is already configured. */
	public static function activate() {
		self::on_cron_site(
			function () {
				self::ensure_daily();
				$config = self::config( true );
				if ( $config['ready'] ) {
					self::schedule_soon();
				}
			}
		);
	}

	/** Deactivation: no report runs any more, and no request to connect waits for its answer. */
	public static function deactivate() {
		self::$deactivating = true;
		self::on_cron_site( array( __CLASS__, 'clear_schedules' ) );
		self::clear_transients();
	}

	/**
	 * Removes the messages and the requests to connect of all users: WordPress has no call for that. Where a persistent
	 * object cache holds the transients they are not in the database, and end by themselves within 30 minutes.
	 */
	private static function clear_transients() {
		global $wpdb;
		$like = $wpdb->esc_like( '_site_transient_versionbell_reporter_' ) . '%';
		// phpcs:disable WordPress.DB.DirectDatabaseQuery
		if ( is_multisite() ) {
			$rows = $wpdb->get_col( $wpdb->prepare( "SELECT meta_key FROM {$wpdb->sitemeta} WHERE meta_key LIKE %s", $like ) );
		} else {
			$rows = $wpdb->get_col( $wpdb->prepare( "SELECT option_name FROM {$wpdb->options} WHERE option_name LIKE %s", $like ) );
		}
		// phpcs:enable
		foreach ( $rows as $row ) {
			delete_site_transient( substr( $row, strlen( '_site_transient_' ) ) );
		}
	}

	/** Removes both scheduled events. */
	public static function clear_schedules() {
		wp_clear_scheduled_hook( self::HOOK_DAILY );
		wp_clear_scheduled_hook( self::HOOK_SEND );
	}

	/** The daily WP-Cron event. While a 429 asks to wait, the pending retry reports instead. */
	public static function run_daily() {
		$state = self::state();
		if ( (int) $state['not_before'] > time() ) {
			self::schedule_soon();
			return;
		}
		self::send( 'daily' );
	}

	/** The single WP-Cron event: a report after a change, or a retry. */
	public static function run_pending() {
		self::send( 'scheduled' );
	}

	/**
	 * A plugin was activated, deactivated or deleted.
	 *
	 * @param string $plugin The plugin's basename.
	 */
	public static function on_plugin_change( $plugin = '' ) {
		// This plugin's own activation and deactivation are handled by activate() and deactivate().
		if ( self::$deactivating || self::basename() === $plugin ) {
			return;
		}
		self::on_change();
	}

	/**
	 * Something was installed or updated.
	 *
	 * @param mixed $upgrader The upgrader (unused).
	 * @param mixed $extra    What was done: array( 'action' => ..., 'type' => ... ).
	 */
	public static function on_upgrade( $upgrader = null, $extra = array() ) {
		if ( is_array( $extra ) && isset( $extra['type'] ) && 'translation' === $extra['type'] ) {
			return; // a language pack changes nothing in the inventory
		}
		self::on_change();
	}

	/** The inventory changed: report it soon. */
	public static function on_change() {
		$config = self::config();
		if ( $config['ready'] ) {
			self::schedule_soon();
		}
	}

	/**
	 * Schedules one report a few minutes from now, unless one is already pending by then: a burst of changes (a bulk
	 * update, several activations) gives a single report, built when it runs, so it sees all of them. A pending retry
	 * hours away is brought forward; the time a 429 asked to wait for is respected.
	 *
	 * @return int When the report will run.
	 */
	public static function schedule_soon() {
		return (int) self::on_cron_site(
			function () {
				/**
				 * Filters the delay between a change and the report it causes.
				 *
				 * @param int $seconds Default 300.
				 */
				$at    = time() + max( 0, (int) apply_filters( 'versionbell_reporter_debounce_delay', self::DEBOUNCE ) );
				$state = self::state();
				$at    = max( $at, (int) $state['not_before'] );
				$next  = wp_next_scheduled( self::HOOK_SEND );
				if ( $next && $next <= $at ) {
					return $next;
				}
				if ( $next ) {
					wp_clear_scheduled_hook( self::HOOK_SEND );
				}
				wp_schedule_single_event( $at, self::HOOK_SEND );
				return $at;
			}
		);
	}

	/** Schedules the daily report, at a random time of day so that many sites do not report at the same minute. */
	public static function ensure_daily() {
		if ( ! wp_next_scheduled( self::HOOK_DAILY ) ) {
			wp_schedule_event( time() + wp_rand( 5 * MINUTE_IN_SECONDS, DAY_IN_SECONDS ), 'daily', self::HOOK_DAILY );
		}
	}

	/**
	 * Replaces any pending single report with one at a given delay (a retry).
	 *
	 * @param int $seconds Delay.
	 * @return int When the retry will run.
	 */
	private static function schedule_retry( $seconds ) {
		$at = time() + $seconds;
		wp_clear_scheduled_hook( self::HOOK_SEND );
		wp_schedule_single_event( $at, self::HOOK_SEND );
		return $at;
	}

	/**
	 * Runs $callback on the site whose WP-Cron holds the schedules: the main site of a network, the site itself
	 * otherwise.
	 *
	 * @param callable $callback What to run.
	 * @return mixed What $callback returns.
	 */
	public static function on_cron_site( $callback ) {
		$switched = is_multisite() && ! is_main_site();
		if ( $switched ) {
			switch_to_blog( get_main_site_id() );
		}
		try {
			return call_user_func( $callback );
		} finally {
			if ( $switched ) {
				restore_current_blog();
			}
		}
	}

	/**
	 * Builds the inventory and sends it now.
	 *
	 * @param string $trigger manual (the Send now button), daily, or scheduled (after a change, or a retry).
	 * @return array The outcome: see VersionBell_Reporter_Client::post().
	 */
	public static function send( $trigger ) {
		return self::on_cron_site(
			function () use ( $trigger ) {
				$config = self::config( true );
				if ( ! $config['ready'] ) {
					$result = VersionBell_Reporter_Client::failure( 0, 'not_ready', $config['problem'] );
					// A key that can no longer be decrypted stops the reports without anyone noticing: a failure.
					if ( 'key_unreadable' === $config['problem'] ) {
						self::record( $result, $trigger, 0 );
					}
					return $result;
				}
				if ( ! self::lock() ) {
					return VersionBell_Reporter_Client::failure( 0, 'busy', '' );
				}
				$count = 0;
				try {
					$payload = VersionBell_Reporter_Inventory::build();
					$count   = count( $payload['components'] );
					$result  = VersionBell_Reporter_Client::post( $config['url'], $config['key'], $payload );
				} catch ( Throwable $e ) {
					$result = VersionBell_Reporter_Client::failure( 0, 'internal', $e->getMessage() );
				} finally {
					self::unlock();
				}
				self::record( $result, $trigger, $count );
				return $result;
			}
		);
	}

	/**
	 * Stores the outcome of a report, counts failures and schedules a retry when one makes sense.
	 *
	 * @param array  $result  The outcome; gets retry_at when a retry is scheduled.
	 * @param string $trigger What started the report.
	 * @param int    $count   Components sent.
	 */
	private static function record( array &$result, $trigger, $count ) {
		$state                 = self::state();
		$now                   = time();
		$state['last_attempt'] = $now;
		if ( $result['ok'] ) {
			$state['last_success']   = $now;
			$state['last_result']    = self::numbers( $result['data'] ) + array(
				'components' => (int) $count,
				'trigger'    => $trigger,
				'time'       => $now,
			);
			$state['failures']       = 0;
			$state['streak_started'] = 0;
			$state['not_before']     = 0;
			// The retry of the last failure, still pending, has nothing left to do (a change since then would have
			// moved the event, and then it stays).
			$retry = isset( $state['last_error']['retry_at'] ) ? (int) $state['last_error']['retry_at'] : 0;
			if ( $retry && wp_next_scheduled( self::HOOK_SEND ) === $retry ) {
				wp_unschedule_event( $retry, self::HOOK_SEND );
			}
		} else {
			// The notice is for reports nobody watched: a failed Send now is shown at once and does not count.
			if ( 'manual' !== $trigger ) {
				if ( 0 === (int) $state['failures'] ) {
					$state['streak_started'] = $now;
				}
				$state['failures'] = (int) $state['failures'] + 1;
			}
			$delay = self::retry_delay( $result, max( 1, (int) $state['failures'] ) );
			if ( $delay ) {
				$result['retry_at'] = self::schedule_retry( $delay );
			}
			if ( 429 === (int) $result['status'] ) {
				$state['not_before'] = (int) $result['retry_at'];
			}
			$state['last_error'] = array(
				'time'     => $now,
				'trigger'  => $trigger,
				'status'   => (int) $result['status'],
				'code'     => (string) $result['code'],
				'detail'   => (string) $result['detail'],
				'details'  => (array) $result['details'],
				'retry_at' => (int) $result['retry_at'],
			);
		}
		update_site_option( self::OPTION_STATE, $state );
	}

	/**
	 * When to try again after a failure: as the service says after a 429, with a growing delay after a network
	 * error or a server error, never after an error a person must fix (key, plan, URL).
	 *
	 * @param array $result   The outcome.
	 * @param int   $failures Failures in a row, this one included.
	 * @return int Seconds, 0 for no retry.
	 */
	private static function retry_delay( array $result, $failures ) {
		$status = (int) $result['status'];
		if ( 429 === $status ) {
			return min( max( (int) $result['retry_after'], MINUTE_IN_SECONDS ), DAY_IN_SECONDS );
		}
		if ( 'network' === $result['code'] || 408 === $status || $status >= 500 ) {
			$steps = array( 1 => 15 * MINUTE_IN_SECONDS, 2 => HOUR_IN_SECONDS );
			return isset( $steps[ $failures ] ) ? $steps[ $failures ] : 6 * HOUR_IN_SECONDS;
		}
		return 0;
	}

	/**
	 * The numbers of a successful answer, typed.
	 *
	 * @param array $data The decoded answer.
	 * @return array
	 */
	private static function numbers( array $data ) {
		$out = array();
		foreach ( array( 'created', 'updated', 'unchanged', 'removed', 'findingsOpened', 'findingsResolved', 'pending' ) as $k ) {
			$out[ $k ] = isset( $data[ $k ] ) ? (int) $data[ $k ] : 0;
		}
		foreach ( array( 'status', 'projectId', 'importId' ) as $k ) {
			$out[ $k ] = isset( $data[ $k ] ) && is_string( $data[ $k ] ) ? preg_replace( '/[^A-Za-z0-9_-]/', '', $data[ $k ] ) : '';
		}
		return $out;
	}

	/**
	 * Takes the send lock: an INSERT IGNORE on the options table, atomic unlike add_option(). A lock older than
	 * LOCK_TIMEOUT belongs to a report that died and is taken over.
	 *
	 * @return bool False when another report is being sent.
	 */
	private static function lock() {
		global $wpdb;
		$now = time();
		// phpcs:disable WordPress.DB.DirectDatabaseQuery
		$inserted = $wpdb->query( $wpdb->prepare( "INSERT IGNORE INTO {$wpdb->options} (option_name, option_value, autoload) VALUES (%s, %s, 'no')", self::OPTION_LOCK, (string) $now ) );
		if ( false === $inserted ) {
			return true; // this database cannot lock: send anyway, a duplicate report does no harm
		}
		if ( $inserted ) {
			return true;
		}
		$held = (string) $wpdb->get_var( $wpdb->prepare( "SELECT option_value FROM {$wpdb->options} WHERE option_name = %s", self::OPTION_LOCK ) );
		if ( (int) $held > $now - self::LOCK_TIMEOUT ) {
			return false;
		}
		$taken = $wpdb->query( $wpdb->prepare( "UPDATE {$wpdb->options} SET option_value = %s WHERE option_name = %s AND option_value = %s", (string) $now, self::OPTION_LOCK, $held ) );
		// phpcs:enable
		return (bool) $taken;
	}

	/** Releases the send lock. */
	private static function unlock() {
		global $wpdb;
		$wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->options} WHERE option_name = %s", self::OPTION_LOCK ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
	}

	/**
	 * The saved settings.
	 *
	 * @return array{url:string,api_key:string,api_key_hint:string,connected_as:string} connected_as: the system's name,
	 *         empty for a key typed by hand.
	 */
	public static function settings() {
		$saved = get_site_option( self::OPTION_SETTINGS, array() );
		return array_merge(
			array(
				'url'          => '',
				'api_key'      => '',
				'api_key_hint' => '',
				'connected_as' => '',
			),
			is_array( $saved ) ? $saved : array()
		);
	}

	/**
	 * Saves the settings.
	 *
	 * @param array $settings See settings().
	 */
	public static function save_settings( array $settings ) {
		update_site_option( self::OPTION_SETTINGS, $settings );
		self::$config = null;
	}

	/**
	 * What reports go out with: the service URL and the API key, where they come from, and why reports cannot be
	 * sent yet (problem: no_url, bad_url, placeholder_url, no_key, key_unreadable; empty when ready).
	 *
	 * @param bool $fresh Read the options again.
	 * @return array
	 */
	public static function config( $fresh = false ) {
		if ( null !== self::$config && ! $fresh ) {
			return self::$config;
		}
		$settings     = self::settings();
		$url_constant = self::constant_name( 'url' );
		$key_constant = self::constant_name( 'key' );
		$c            = array(
			'url'          => '',
			'url_locked'   => null !== $url_constant,
			'url_constant' => (string) $url_constant,
			'key'          => '',
			'key_locked'   => null !== $key_constant,
			'key_constant' => (string) $key_constant,
			'key_hint'     => '',
			'problem'      => '',
		);
		if ( $c['url_locked'] ) {
			$c['url'] = self::normalize_url( (string) constant( $url_constant ) );
		} else {
			$c['url'] = self::normalize_url( '' !== $settings['url'] ? $settings['url'] : VERSIONBELL_REPORTER_DEFAULT_URL );
		}
		$unreadable = false;
		if ( $c['key_locked'] ) {
			$c['key'] = trim( (string) constant( $key_constant ) );
		} elseif ( '' !== $settings['api_key'] ) {
			$key        = self::unseal( $settings['api_key'] );
			$unreadable = null === $key;
			$c['key']   = (string) $key;
		}
		$c['key_hint'] = self::hint( $c['key'] );

		if ( '' === $c['url'] ) {
			$c['problem'] = 'no_url';
		} elseif ( '' !== self::url_error( $c['url'] ) ) {
			$c['problem'] = 'bad_url';
		} elseif ( self::is_placeholder_url( $c['url'] ) ) {
			$c['problem'] = 'placeholder_url';
		} elseif ( $unreadable ) {
			$c['problem'] = 'key_unreadable';
		} elseif ( '' === $c['key'] ) {
			$c['problem'] = 'no_key';
		}
		$c['ready']   = '' === $c['problem'];
		self::$config = $c;
		return $c;
	}

	/**
	 * The wp-config.php constant that sets the service URL ('url') or the API key ('key'): VERSIONBELL_URL or
	 * VERSIONBELL_API_KEY.
	 *
	 * @param string $what 'url' or 'key'.
	 * @return string|null The constant's name, null when it is not defined.
	 */
	public static function constant_name( $what ) {
		$name = 'url' === $what ? self::URL_CONSTANT : self::KEY_CONSTANT;
		return defined( $name ) ? $name : null;
	}

	/**
	 * The service's base URL as typed, without trailing slashes or the API path pasted by mistake.
	 *
	 * @param string $url URL.
	 * @return string
	 */
	public static function normalize_url( $url ) {
		$url = trim( (string) $url );
		$url = preg_replace( '#/+$#', '', $url );
		return (string) preg_replace( '#/api/v1(?:/inventory)?/*$#i', '', $url );
	}

	/**
	 * Why a service URL cannot be used.
	 *
	 * @param string $url URL.
	 * @return string invalid, scheme, credentials or query; empty when it can be used.
	 */
	public static function url_error( $url ) {
		$p = wp_parse_url( $url );
		if ( ! is_array( $p ) || empty( $p['scheme'] ) || empty( $p['host'] ) ) {
			return 'invalid';
		}
		if ( ! in_array( strtolower( $p['scheme'] ), array( 'http', 'https' ), true ) ) {
			return 'scheme';
		}
		if ( isset( $p['user'] ) || isset( $p['pass'] ) ) {
			return 'credentials';
		}
		if ( isset( $p['query'] ) || isset( $p['fragment'] ) ) {
			return 'query';
		}
		return '';
	}

	/**
	 * An example.com address, as documentation uses, is a placeholder, not a service.
	 *
	 * @param string $url URL.
	 * @return bool
	 */
	public static function is_placeholder_url( $url ) {
		$host = strtolower( (string) wp_parse_url( $url, PHP_URL_HOST ) );
		return 'example.com' === $host || '.example.com' === substr( $host, -12 );
	}

	/**
	 * The last 4 characters of a key, the only part ever shown (nothing for a key too short to hide the rest).
	 *
	 * @param string $key API key.
	 * @return string
	 */
	public static function hint( $key ) {
		return strlen( (string) $key ) >= 12 ? substr( $key, -4 ) : '';
	}

	/**
	 * Encrypts the API key for the database with a key derived from the WordPress salts, so that a copy of the
	 * database alone does not give it away.
	 *
	 * @param string $plain API key.
	 * @return string
	 */
	public static function seal( $plain ) {
		try {
			$nonce = random_bytes( 24 );
			return 'enc1:' . base64_encode( $nonce . sodium_crypto_secretbox( $plain, $nonce, self::crypto_key() ) ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode
		} catch ( Throwable $e ) {
			return 'plain:' . $plain; // no libsodium and no sodium_compat: stored as typed
		}
	}

	/**
	 * Decrypts what seal() stored.
	 *
	 * @param string $stored Stored value.
	 * @return string|null Null when it cannot be read (the salts changed).
	 */
	public static function unseal( $stored ) {
		$stored = (string) $stored;
		if ( 0 === strpos( $stored, 'plain:' ) ) {
			return substr( $stored, 6 );
		}
		if ( 0 !== strpos( $stored, 'enc1:' ) ) {
			return null;
		}
		$raw = base64_decode( substr( $stored, 5 ), true ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode
		if ( false === $raw || strlen( $raw ) <= 24 ) {
			return null;
		}
		try {
			$plain = sodium_crypto_secretbox_open( substr( $raw, 24 ), substr( $raw, 0, 24 ), self::crypto_key() );
		} catch ( Throwable $e ) {
			$plain = false;
		}
		return false === $plain ? null : $plain;
	}

	/**
	 * The encryption key: a hash of this site's auth salts.
	 *
	 * @return string 32 bytes.
	 */
	private static function crypto_key() {
		return sodium_crypto_generichash( 'versionbell-reporter|api-key|' . wp_salt( 'auth' ), '', 32 );
	}

	/**
	 * The report state: last attempt, last success and its numbers, last error, failures in a row.
	 *
	 * @return array
	 */
	public static function state() {
		$saved = get_site_option( self::OPTION_STATE, array() );
		return array_merge(
			array(
				'last_attempt'   => 0,
				'last_success'   => 0,
				'last_result'    => array(),
				'last_error'     => array(),
				'failures'       => 0,
				'streak_started' => 0,
				'not_before'     => 0,
			),
			is_array( $saved ) ? $saved : array()
		);
	}

	/**
	 * Whether this file was loaded from the must-use plugins directory.
	 *
	 * @return bool
	 */
	public static function is_mu() {
		if ( ! defined( 'WPMU_PLUGIN_DIR' ) ) {
			return false;
		}
		$file = wp_normalize_path( self::$file );
		foreach ( array( WPMU_PLUGIN_DIR, realpath( WPMU_PLUGIN_DIR ) ) as $dir ) {
			if ( $dir && 0 === strpos( $file, trailingslashit( wp_normalize_path( $dir ) ) ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * The plugin's basename (versionbell-reporter/versionbell-reporter.php).
	 *
	 * @return string
	 */
	public static function basename() {
		return plugin_basename( self::$file );
	}

	/**
	 * The display name as a token for the User-Agent: "versionbell".
	 *
	 * @return string
	 */
	public static function name_token() {
		$token = trim( strtolower( (string) preg_replace( '/[^A-Za-z0-9]+/', '-', VERSIONBELL_REPORTER_NAME ) ), '-' );
		return '' !== $token ? $token : 'inventory';
	}
}

/**
 * The inventory: what is installed, in the format of the inventory API (POST /api/v1/inventory, described at
 * https://versionbell.com/api/docs) and with the naming of the collector for servers.
 */
final class VersionBell_Reporter_Inventory {

	/** The inventory source: pruning only removes components this source reported. */
	const SOURCE = 'wp-plugin';

	/** The API's limit. */
	const MAX_COMPONENTS = 5000;

	/**
	 * The request body: project, source, prune and components.
	 *
	 * @return array
	 */
	public static function build() {
		$home    = self::home_url();
		$project = self::project( $home );
		$base    = $project . '/wp/site';
		$items   = array();

		$core = self::core_version();
		self::add( $items, $base . '/core', 'WordPress', 'wordpress', $core, array( self::wp_key( 'wordpress-core', 'wordpress' ) ), $home, array( 'wordpress' ), self::eol( 'wordpress', $core ) );

		// Inactive plugins and themes are reported too: their code is on disk and can be reached.
		$used = self::in_use();
		foreach ( self::plugins() as $p ) {
			$tags = array( 'wordpress', 'wp-plugin' );
			if ( $used['complete'] && ! array_intersect_key( $used['plugins'], array_flip( $p['files'] ) ) ) {
				$tags[] = 'inactive';
			}
			self::add( $items, $base . '/plugin/' . $p['slug'], self::label( $p['name'], $p['slug'] ), 'wordpress', self::clean_version( $p['version'] ), array( self::wp_key( 'wordpress-plugin', $p['slug'] ) ), $home, $tags );
		}
		// Must-use plugins get their own path: a regular plugin with the same slug must not collide with them.
		foreach ( self::mu_plugins() as $p ) {
			self::add( $items, $base . '/mu-plugin/' . $p['slug'], self::label( $p['name'], $p['slug'] ), 'wordpress', self::clean_version( $p['version'] ), array( self::wp_key( 'wordpress-plugin', $p['slug'] ) ), $home, array( 'wordpress', 'wp-plugin', 'mu-plugin' ) );
		}
		foreach ( self::themes() as $t ) {
			$tags = array_merge( array( 'wordpress', 'wp-theme' ), $t['tags'] );
			if ( $used['complete'] && ! isset( $used['themes'][ $t['slug'] ] ) ) {
				$tags[] = 'inactive';
			}
			self::add( $items, $base . '/theme/' . $t['slug'], self::label( $t['name'], $t['slug'] ), 'wordpress', self::clean_version( $t['version'] ), array( self::wp_key( 'wordpress-theme', basename( $t['slug'] ) ) ), $home, $tags );
		}

		$php = self::php_version();
		self::add( $items, $project . '/runtime/php', 'PHP', 'product', $php, array( self::product_key( 'php', 'php' ) ), $home, array( 'runtime' ), self::eol( 'php', $php ) );
		$db = self::database();
		if ( $db ) {
			self::add( $items, $project . '/runtime/db', $db['name'], 'product', $db['version'], array( self::product_key( $db['vendor'], $db['product'] ) ), $home, array( 'runtime' ), self::eol( $db['product'], $db['version'] ) );
		}

		return array(
			'project'    => $project,
			'source'     => self::SOURCE,
			'prune'      => true,
			'components' => array_values( $items ),
		);
	}

	/**
	 * Adds a component unless one with the same id is there already (the first one wins, as in the collector).
	 *
	 * @param array       $items    Components by externalId.
	 * @param string      $id       externalId.
	 * @param string      $name     Name.
	 * @param string      $kind     wordpress or product.
	 * @param string|null $version  Version.
	 * @param array       $keys     Match keys.
	 * @param string      $location Where it is: the home URL.
	 * @param array       $tags     Tags.
	 * @param array|null  $eol      endoflife.date product and cycle.
	 */
	private static function add( array &$items, $id, $name, $kind, $version, array $keys, $location, array $tags, $eol = null ) {
		$id = self::fit( $id, 500 );
		if ( isset( $items[ $id ] ) ) {
			return;
		}
		$item = array(
			'externalId' => $id,
			'name'       => self::fit( $name, 200 ),
			'kind'       => $kind,
			'version'    => null === $version || '' === $version ? null : self::fit( $version, 100 ),
			'keys'       => $keys,
			'location'   => self::fit( $location, 500 ),
			'tags'       => $tags,
		);
		if ( $eol ) {
			$item['eol'] = $eol;
		}
		$items[ $id ] = $item;
	}

	/**
	 * The home URL as stored (home_url() would follow the scheme of the current request).
	 *
	 * @return string
	 */
	public static function home_url() {
		$home = is_multisite() ? get_blog_option( get_main_site_id(), 'home' ) : get_option( 'home' );
		return untrailingslashit( trim( (string) $home ) );
	}

	/**
	 * The project: the host, a non-standard port, and the path of an install in a sub-directory
	 * ("example.com/blog"). A network reports under its main site.
	 *
	 * @param string $home Home URL.
	 * @return string
	 */
	public static function project( $home ) {
		$p      = wp_parse_url( $home );
		$p      = is_array( $p ) ? $p : array();
		$host   = ! empty( $p['host'] ) ? strtolower( $p['host'] ) : 'localhost';
		$scheme = ! empty( $p['scheme'] ) ? strtolower( $p['scheme'] ) : '';
		if ( ! empty( $p['port'] ) ) {
			$port = (int) $p['port'];
			if ( ! ( ( 'http' === $scheme && 80 === $port ) || ( 'https' === $scheme && 443 === $port ) ) ) {
				$host .= ':' . $port;
			}
		}
		$path = isset( $p['path'] ) ? trim( $p['path'], '/' ) : '';
		return self::fit( '' === $path ? $host : $host . '/' . $path, 120 );
	}

	/**
	 * The WordPress version from wp-includes/version.php, as the update check reads it: some plugins change the
	 * global $wp_version to hide it.
	 *
	 * @return string
	 */
	public static function core_version() {
		$wp_version = '';
		$file       = ABSPATH . WPINC . '/version.php';
		if ( is_readable( $file ) ) {
			include $file;
		}
		if ( ! is_string( $wp_version ) || '' === $wp_version ) {
			$wp_version = (string) get_bloginfo( 'version' );
		}
		return $wp_version;
	}

	/**
	 * Installed plugins, one per slug: the directory, or the file name without ".php" for a plugin that is a single
	 * file. A directory with several plugin files is one plugin, described by <slug>/<slug>.php or else by its first
	 * plugin file by name.
	 *
	 * @return array[] slug, name, version, files.
	 */
	private static function plugins() {
		if ( ! function_exists( 'get_plugins' ) ) {
			require_once ABSPATH . 'wp-admin/includes/plugin.php';
		}
		$groups = array();
		foreach ( get_plugins() as $file => $data ) {
			$file  = (string) $file;
			$slash = strpos( $file, '/' );
			$slug  = false === $slash ? (string) preg_replace( '/\.php$/i', '', $file ) : substr( $file, 0, $slash );
			if ( '' === $slug ) {
				continue;
			}
			$groups[ $slug ][] = array(
				'rank' => false === $slash || substr( $file, $slash + 1 ) === $slug . '.php' ? 0 : 1,
				'file' => $file,
				'data' => $data,
			);
		}
		$out = array();
		foreach ( $groups as $slug => $entries ) {
			usort( $entries, array( __CLASS__, 'by_rank_and_file' ) );
			$out[] = array(
				'slug'    => (string) $slug,
				'name'    => isset( $entries[0]['data']['Name'] ) ? (string) $entries[0]['data']['Name'] : '',
				'version' => isset( $entries[0]['data']['Version'] ) ? (string) $entries[0]['data']['Version'] : '',
				'files'   => wp_list_pluck( $entries, 'file' ),
			);
		}
		usort( $out, array( __CLASS__, 'by_slug' ) );
		return $out;
	}

	/**
	 * Must-use plugins, read from wp-content/mu-plugins as the collector reads them: each PHP file there with a
	 * "Plugin Name" header, which WordPress loads by itself, and each sub-directory with such a file among its first
	 * 40 PHP files by name, which only a loader file loads (Bedrock's autoloader, a host's own) but whose code is on
	 * disk either way. get_mu_plugins() lists no sub-directory, and lists files without the header under their file
	 * name: such a file (a loader, index.php) is not a plugin, and there is nothing to match it against. Of a
	 * directory and a file with the same slug, the directory is reported, as in the collector.
	 *
	 * @return array[] slug, name, version.
	 */
	private static function mu_plugins() {
		$dir = defined( 'WPMU_PLUGIN_DIR' ) ? untrailingslashit( (string) WPMU_PLUGIN_DIR ) : '';
		$out = array();
		foreach ( self::entries( $dir ) as $entry ) {
			$path = $dir . '/' . $entry;
			if ( is_dir( $path ) ) {
				$slug  = $entry;
				$files = array();
				foreach ( self::entries( $path ) as $name ) {
					if ( count( $files ) >= 40 ) {
						break;
					}
					if ( '.' !== $name[0] && '.php' === substr( $name, -4 ) ) {
						$files[] = $path . '/' . $name;
					}
				}
			} elseif ( '.php' === substr( $entry, -4 ) ) {
				$slug  = substr( $entry, 0, -4 );
				$files = array( $path );
			} else {
				continue;
			}
			if ( '' === $slug || isset( $out[ $slug ] ) ) {
				continue;
			}
			foreach ( $files as $file ) {
				if ( ! is_file( $file ) || ! is_readable( $file ) ) {
					continue;
				}
				$data = get_file_data(
					$file,
					array(
						'name'    => 'Plugin Name',
						'version' => 'Version',
					),
					'plugin'
				);
				if ( '' !== trim( (string) $data['name'] ) ) {
					$out[ $slug ] = array(
						'slug'    => (string) $slug,
						'name'    => (string) $data['name'],
						'version' => (string) $data['version'],
					);
					break;
				}
			}
		}
		$out = array_values( $out );
		usort( $out, array( __CLASS__, 'by_slug' ) );
		return $out;
	}

	/**
	 * A directory's entries without "." and "..", sorted bytewise as the collector sorts them; none when it cannot
	 * be read.
	 *
	 * @param string $dir Directory.
	 * @return string[]
	 */
	private static function entries( $dir ) {
		$names = '' !== $dir && is_dir( $dir ) && is_readable( $dir ) ? scandir( $dir ) : false;
		if ( ! is_array( $names ) ) {
			return array();
		}
		$names = array_values( array_diff( array_map( 'strval', $names ), array( '.', '..' ) ) );
		sort( $names, SORT_STRING );
		return $names;
	}

	/**
	 * Installed themes, active or not, broken ones included (a child theme whose parent is missing is still code on
	 * disk). Only directories whose style.css has a "Theme Name" header count, as in the collector.
	 *
	 * @return array[] slug (the stylesheet), name, version, tags (page_folder).
	 */
	private static function themes() {
		$out = array();
		foreach ( wp_get_themes( array( 'errors' => null ) ) as $stylesheet => $theme ) {
			$dir = $theme->get_stylesheet_directory();
			$css = $dir . '/style.css';
			if ( ! is_readable( $css ) ) {
				continue;
			}
			$headers = get_file_data(
				$css,
				array(
					'name'    => 'Theme Name',
					'version' => 'Version',
				),
				'theme'
			);
			if ( '' === trim( $headers['name'] ) ) {
				continue;
			}
			$out[] = array(
				'slug'    => (string) $stylesheet,
				'name'    => $headers['name'],
				'version' => $headers['version'],
				'tags'    => self::page_folder( $dir ),
			);
		}
		usort( $out, array( __CLASS__, 'by_slug' ) );
		return $out;
	}

	/**
	 * Whether one of a theme's own directories has a name that begins with "page-". WordPress looks for the template of a
	 * page as "page-NAME.php" in the theme, with a NAME that comes with the request: only where there is such a directory
	 * does "page-X/../.." lead out of the theme (CVE-2026-87902). The same tags as the collector's; the name is not sent.
	 *
	 * @param string $dir A theme's directory: it holds its style.css, so an empty list is one that cannot be read.
	 * @return string[] page-folder, page-folder-unknown or none.
	 */
	private static function page_folder( $dir ) {
		$names = self::entries( $dir );
		foreach ( $names as $name ) {
			// Windows takes "Page-X" for "page-X".
			$starts = '\\' === DIRECTORY_SEPARATOR ? strncasecmp( $name, 'page-', 5 ) : strncmp( $name, 'page-', 5 );
			if ( 0 === $starts && is_dir( $dir . '/' . $name ) ) {
				return array( 'page-folder' );
			}
		}
		return $names ? array() : array( 'page-folder-unknown' );
	}

	/**
	 * What is in use: the active plugins (network-activated ones too) and the active theme and its parent, on every
	 * site of a network. complete is false when a network has more sites than can be checked: then nothing is tagged
	 * inactive.
	 *
	 * @return array{plugins:array,themes:array,complete:bool}
	 */
	private static function in_use() {
		$plugins = array();
		$themes  = array();
		if ( ! is_multisite() ) {
			foreach ( (array) get_option( 'active_plugins', array() ) as $file ) {
				$plugins[ (string) $file ] = true;
			}
			$themes[ (string) get_option( 'stylesheet' ) ] = true;
			$themes[ (string) get_option( 'template' ) ]   = true;
			return array(
				'plugins'  => $plugins,
				'themes'   => $themes,
				'complete' => true,
			);
		}
		foreach ( array_keys( (array) get_site_option( 'active_sitewide_plugins', array() ) ) as $file ) {
			$plugins[ (string) $file ] = true;
		}
		/**
		 * Filters how many sites of a network are checked for active plugins and themes.
		 *
		 * @param int $max Default 1000.
		 */
		$max = max( 1, (int) apply_filters( 'versionbell_reporter_max_sites', 1000 ) );
		$ids = get_sites(
			array(
				'fields'                 => 'ids',
				'number'                 => $max + 1,
				'network_id'             => get_current_network_id(),
				'update_site_meta_cache' => false,
			)
		);
		if ( count( $ids ) > $max ) {
			return array(
				'plugins'  => $plugins,
				'themes'   => $themes,
				'complete' => false,
			);
		}
		global $wpdb;
		foreach ( $ids as $id ) {
			// One query per site instead of switch_to_blog(): three rows of its options table, whose name WordPress gives.
			$table = $wpdb->get_blog_prefix( $id ) . 'options';
			$rows  = $wpdb->get_results( "SELECT option_name, option_value FROM {$table} WHERE option_name IN ('active_plugins', 'stylesheet', 'template')", ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter
			foreach ( (array) $rows as $row ) {
				if ( 'active_plugins' === $row['option_name'] ) {
					foreach ( (array) maybe_unserialize( $row['option_value'] ) as $file ) {
						$plugins[ (string) $file ] = true;
					}
				} else {
					$themes[ (string) $row['option_value'] ] = true;
				}
			}
		}
		return array(
			'plugins'  => $plugins,
			'themes'   => $themes,
			'complete' => true,
		);
	}

	/**
	 * The PHP version without the suffix a distribution adds ("8.1.2-1ubuntu2.14" -> "8.1.2").
	 *
	 * @return string
	 */
	public static function php_version() {
		if ( preg_match( '/^\d+\.\d+\.\d+(?:(?:alpha|beta|RC)\d+)?/i', PHP_VERSION, $m ) ) {
			return $m[0];
		}
		return PHP_MAJOR_VERSION . '.' . PHP_MINOR_VERSION . '.' . PHP_RELEASE_VERSION;
	}

	/**
	 * The database server, from $wpdb->db_server_info() (SELECT VERSION() when that says nothing usable).
	 *
	 * @return array|null name, vendor, product, version; null for SQLite or an unknown server.
	 */
	private static function database() {
		global $wpdb;
		if ( ! is_object( $wpdb ) ) {
			return null;
		}
		if ( ( defined( 'DB_ENGINE' ) && 'sqlite' === strtolower( (string) DB_ENGINE ) ) || false !== stripos( get_class( $wpdb ), 'sqlite' ) ) {
			return null; // SQLite (WordPress Playground, the SQLite integration): no database server
		}
		$info = '';
		if ( method_exists( $wpdb, 'db_server_info' ) ) {
			try {
				$info = (string) @$wpdb->db_server_info(); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
			} catch ( Throwable $e ) {
				$info = '';
			}
		}
		$db = self::parse_db( $info );
		if ( null === $db ) {
			$db = self::parse_db( (string) $wpdb->get_var( 'SELECT VERSION()' ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		}
		return $db;
	}

	/**
	 * A server version string -> the product and its version. MariaDB before 11 announces itself with a "5.5.5-"
	 * prefix for old MySQL clients: "5.5.5-10.11.6-MariaDB-0+deb12u1" is MariaDB 10.11.6.
	 *
	 * @param string $info Server version string.
	 * @return array|null
	 */
	public static function parse_db( $info ) {
		$info = trim( (string) $info );
		if ( false !== stripos( $info, 'tidb' ) ) {
			return null; // MySQL-compatible, but not MySQL
		}
		if ( false !== stripos( $info, 'mariadb' ) ) {
			$info = (string) preg_replace( '/^5\.5\.5-/', '', $info );
			return preg_match( '/^(\d+\.\d+\.\d+)/', $info, $m ) ? array(
				'name'    => 'MariaDB',
				'vendor'  => 'mariadb',
				'product' => 'mariadb',
				'version' => $m[1],
			) : null;
		}
		return preg_match( '/^(\d+\.\d+\.\d+)/', $info, $m ) ? array(
			'name'    => 'MySQL',
			'vendor'  => 'oracle',
			'product' => 'mysql',
			'version' => $m[1],
		) : null;
	}

	/**
	 * A WordPress match key.
	 *
	 * @param string $ecosystem wordpress-core, wordpress-plugin or wordpress-theme.
	 * @param string $slug      Slug.
	 * @return array
	 */
	private static function wp_key( $ecosystem, $slug ) {
		$slug = (string) $slug;
		return array(
			'kind'      => 'wordpress',
			'ecosystem' => $ecosystem,
			'package'   => self::fit( function_exists( 'mb_strtolower' ) ? mb_strtolower( $slug, 'UTF-8' ) : strtolower( $slug ), 200 ),
		);
	}

	/**
	 * A product match key (CPE vendor and product).
	 *
	 * @param string $vendor  Vendor.
	 * @param string $product Product.
	 * @return array
	 */
	private static function product_key( $vendor, $product ) {
		return array(
			'kind'    => 'product',
			'vendor'  => $vendor,
			'product' => $product,
		);
	}

	/**
	 * The endoflife.date reference: the product and its major.minor cycle.
	 *
	 * @param string      $product endoflife.date product.
	 * @param string|null $version Version.
	 * @return array|null
	 */
	private static function eol( $product, $version ) {
		return preg_match( '/^(\d+(?:\.\d+)?)/', (string) $version, $m ) ? array(
			'product' => $product,
			'cycle'   => $m[1],
		) : null;
	}

	/**
	 * A version header -> its first word, as the collector reads it ("2.0 (beta)" -> "2.0").
	 *
	 * @param string $version Header value.
	 * @return string|null
	 */
	private static function clean_version( $version ) {
		return preg_match( '/[^\s*]+/', (string) $version, $m ) ? $m[0] : null;
	}

	/**
	 * A header name, or the slug when it is empty.
	 *
	 * @param string $name Name.
	 * @param string $slug Slug.
	 * @return string
	 */
	private static function label( $name, $slug ) {
		$name = trim( (string) preg_replace( '/\s+/', ' ', (string) $name ) );
		return '' !== $name ? $name : (string) $slug;
	}

	/**
	 * Cuts a string to what the API accepts: at most $max UTF-16 code units (JavaScript's string length).
	 *
	 * @param string $s   String.
	 * @param int    $max Limit.
	 * @return string
	 */
	public static function fit( $s, $max ) {
		$s = (string) $s;
		if ( strlen( $s ) <= $max ) {
			return $s; // UTF-8 never takes fewer bytes than UTF-16 code units
		}
		if ( ! preg_match_all( '/./us', $s, $m ) ) {
			return substr( $s, 0, $max ); // not UTF-8: wp_json_encode() repairs it
		}
		$out   = '';
		$units = 0;
		foreach ( $m[0] as $char ) {
			$units += 4 === strlen( $char ) ? 2 : 1;
			if ( $units > $max ) {
				break;
			}
			$out .= $char;
		}
		return $out;
	}

	/**
	 * Sort: the plugin's main file first, then by file name.
	 *
	 * @param array $a Entry.
	 * @param array $b Entry.
	 * @return int
	 */
	public static function by_rank_and_file( $a, $b ) {
		return $a['rank'] !== $b['rank'] ? $a['rank'] - $b['rank'] : strcmp( $a['file'], $b['file'] );
	}

	/**
	 * Sort by slug, bytewise.
	 *
	 * @param array $a Entry.
	 * @param array $b Entry.
	 * @return int
	 */
	public static function by_slug( $a, $b ) {
		return strcmp( $a['slug'], $b['slug'] );
	}
}

/**
 * The HTTP calls to the service: the inventory, and the key of a site that was allowed to connect.
 */
final class VersionBell_Reporter_Client {

	const TIMEOUT          = 20;
	const EXCHANGE_TIMEOUT = 15;

	/**
	 * Exchanges the code of a permission for the key of this site.
	 *
	 * @param string $base_url The service's base URL.
	 * @param string $code     The code the browser came back with.
	 * @param string $verifier The verifier whose challenge the permission was asked with.
	 * @param string $site     The site's address, as it was asked with.
	 * @return array status (HTTP status, 0 when there was no answer), key and name (the system's; both empty unless the
	 *               answer carries a key).
	 */
	public static function exchange( $base_url, $code, $verifier, $site ) {
		$result   = array(
			'status' => 0,
			'key'    => '',
			'name'   => '',
		);
		$response = wp_remote_post(
			$base_url . '/api/v1/site-connect/exchange',
			array(
				'timeout'     => self::EXCHANGE_TIMEOUT,
				'sslverify'   => true,
				// A redirect would carry the code and the verifier to wherever it points.
				'redirection' => 0,
				'user-agent'  => self::user_agent(),
				'headers'     => array(
					'Content-Type' => 'application/json',
					'Accept'       => 'application/json',
				),
				'body'        => (string) wp_json_encode(
					array(
						'code'     => $code,
						'verifier' => $verifier,
						'site'     => $site,
					),
					JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE
				),
				'data_format' => 'body',
			)
		);
		if ( is_wp_error( $response ) ) {
			return $result;
		}
		$result['status'] = (int) wp_remote_retrieve_response_code( $response );
		$json             = json_decode( (string) wp_remote_retrieve_body( $response ), true );
		if ( $result['status'] >= 200 && $result['status'] < 300 && is_array( $json ) && isset( $json['key'] )
			&& is_string( $json['key'] ) && preg_match( '/^[\x21-\x7E]{1,500}$/D', $json['key'] ) ) {
			$result['key']  = $json['key'];
			$result['name'] = isset( $json['name'] ) && is_string( $json['name'] ) ? VersionBell_Reporter_Inventory::fit( trim( $json['name'] ), 200 ) : '';
		}
		return $result;
	}

	/**
	 * POSTs the inventory.
	 *
	 * @param string $base_url The service's base URL.
	 * @param string $api_key  An API key with the write scope.
	 * @param array  $payload  The inventory.
	 * @return array ok, status (HTTP status, 0 when there was no answer), code (the API's error code, or network,
	 *               redirect, unexpected, encode, too_many_components, not_ready, busy, internal), detail (the
	 *               API's message, the connection error...), details (validation errors), retry_after (seconds,
	 *               after a 429), retry_at (set when a retry is scheduled), data (the API's answer on success).
	 */
	public static function post( $base_url, $api_key, array $payload ) {
		if ( count( $payload['components'] ) > VersionBell_Reporter_Inventory::MAX_COMPONENTS ) {
			return self::failure( 0, 'too_many_components', (string) count( $payload['components'] ) );
		}
		$body = wp_json_encode( $payload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE );
		if ( false === $body ) {
			return self::failure( 0, 'encode', json_last_error_msg() );
		}
		$response = wp_remote_post(
			$base_url . '/api/v1/inventory',
			array(
				'timeout'     => self::TIMEOUT,
				'sslverify'   => true,
				// A redirect would carry the API key to wherever it points: it is reported instead of followed.
				'redirection' => 0,
				'user-agent'  => self::user_agent(),
				'headers'     => array(
					'Authorization' => 'Bearer ' . $api_key,
					'Content-Type'  => 'application/json',
					'Accept'        => 'application/json',
				),
				'body'        => $body,
				'data_format' => 'body',
			)
		);
		if ( is_wp_error( $response ) ) {
			return self::failure( 0, 'network', $response->get_error_message() );
		}
		$status = (int) wp_remote_retrieve_response_code( $response );
		$json   = json_decode( (string) wp_remote_retrieve_body( $response ), true );
		if ( $status >= 200 && $status < 300 ) {
			if ( is_array( $json ) && isset( $json['importId'] ) ) {
				$result         = self::failure( $status, '', '' );
				$result['ok']   = true;
				$result['data'] = $json;
				return $result;
			}
			return self::failure( $status, 'unexpected', '' );
		}
		if ( $status >= 300 && $status < 400 ) {
			return self::failure( $status, 'redirect', self::header( $response, 'location' ) );
		}
		list( $code, $message, $details ) = self::error_of( $json );
		$result = self::failure( $status, '' !== $code ? $code : 'http_' . $status, $message, $details );
		if ( 429 === $status ) {
			$result['retry_after'] = self::retry_after( self::header( $response, 'retry-after' ) );
		}
		return $result;
	}

	/**
	 * An outcome that is not a success (and the base of the success one).
	 *
	 * @param int    $status  HTTP status, 0 without an answer.
	 * @param string $code    Error code.
	 * @param string $detail  Message.
	 * @param array  $details Validation errors.
	 * @return array
	 */
	public static function failure( $status, $code, $detail, array $details = array() ) {
		return array(
			'ok'          => false,
			'status'      => (int) $status,
			'code'        => (string) $code,
			'detail'      => VersionBell_Reporter_Inventory::fit( trim( wp_strip_all_tags( (string) $detail ) ), 500 ),
			'details'     => $details,
			'retry_after' => 0,
			'retry_at'    => 0,
			'data'        => array(),
		);
	}

	/**
	 * The error of an API answer: {"error": {"code", "message", "details"}}, or the flat {"error", "message"}.
	 *
	 * @param mixed $json Decoded body.
	 * @return array code, message, details (up to 5 "path: message" strings).
	 */
	private static function error_of( $json ) {
		$code    = '';
		$message = '';
		$details = null;
		if ( is_array( $json ) && isset( $json['error'] ) && is_array( $json['error'] ) ) {
			$code    = isset( $json['error']['code'] ) ? $json['error']['code'] : '';
			$message = isset( $json['error']['message'] ) ? $json['error']['message'] : '';
			$details = isset( $json['error']['details'] ) ? $json['error']['details'] : null;
		} elseif ( is_array( $json ) ) {
			$code    = isset( $json['error'] ) ? $json['error'] : '';
			$message = isset( $json['message'] ) ? $json['message'] : '';
			$details = isset( $json['details'] ) ? $json['details'] : null;
		}
		$lines = array();
		if ( is_array( $details ) ) {
			foreach ( array_slice( $details, 0, 5 ) as $d ) {
				if ( is_array( $d ) && isset( $d['message'] ) && is_scalar( $d['message'] ) ) {
					$path    = isset( $d['path'] ) && is_scalar( $d['path'] ) ? (string) $d['path'] : '';
					$lines[] = VersionBell_Reporter_Inventory::fit( wp_strip_all_tags( ( '' !== $path ? $path . ': ' : '' ) . $d['message'] ), 200 );
				}
			}
		}
		return array(
			is_scalar( $code ) ? (string) preg_replace( '/[^A-Za-z0-9_.-]/', '', (string) $code ) : '',
			is_scalar( $message ) ? (string) $message : '',
			$lines,
		);
	}

	/**
	 * A response header as one string.
	 *
	 * @param array  $response Response.
	 * @param string $name     Header.
	 * @return string
	 */
	private static function header( $response, $name ) {
		$value = wp_remote_retrieve_header( $response, $name );
		if ( is_array( $value ) ) {
			$value = reset( $value );
		}
		return trim( (string) $value );
	}

	/**
	 * Retry-After: seconds, or an HTTP date. 15 minutes when it is missing.
	 *
	 * @param string $value Header value.
	 * @return int Seconds.
	 */
	public static function retry_after( $value ) {
		$value = trim( (string) $value );
		if ( '' !== $value && ctype_digit( $value ) ) {
			$seconds = (int) $value;
		} else {
			$at      = '' !== $value ? strtotime( $value ) : false;
			$seconds = false !== $at ? $at - time() : 0;
		}
		return $seconds > 0 ? $seconds : 15 * MINUTE_IN_SECONDS;
	}

	/**
	 * "versionbell-reporter/0.4.0; WordPress/6.9": no site URL, unlike the WordPress default.
	 *
	 * @return string
	 */
	public static function user_agent() {
		return sprintf( '%s-reporter/%s; WordPress/%s', VersionBell_Reporter::name_token(), VERSIONBELL_REPORTER_VERSION, VersionBell_Reporter_Inventory::core_version() );
	}
}

/**
 * The settings page, the Send now button and the failure notice.
 */
final class VersionBell_Reporter_Admin {

	const PAGE         = 'versionbell-reporter';
	const DISMISS_META = 'versionbell_reporter_dismissed';
	const FLASH        = 'versionbell_reporter_flash_';
	/** The request to connect of one user, until the browser comes back. */
	const REQUEST = 'versionbell_reporter_connect_';

	/** Registers the admin hooks. */
	public static function boot() {
		$network  = is_multisite();
		$basename = VersionBell_Reporter::basename();
		add_action( $network ? 'network_admin_menu' : 'admin_menu', array( __CLASS__, 'menu' ) );
		add_filter( ( $network ? 'network_admin_plugin_action_links_' : 'plugin_action_links_' ) . $basename, array( __CLASS__, 'action_links' ) );
		add_action( 'admin_post_versionbell_reporter_save', array( __CLASS__, 'handle_save' ) );
		add_action( 'admin_post_versionbell_reporter_send', array( __CLASS__, 'handle_send' ) );
		add_action( 'admin_post_versionbell_reporter_connect', array( __CLASS__, 'handle_connect' ) );
		add_action( 'wp_ajax_versionbell_reporter_dismiss', array( __CLASS__, 'handle_dismiss' ) );
		add_action( 'admin_notices', array( __CLASS__, 'failure_notice' ) );
		add_action( 'network_admin_notices', array( __CLASS__, 'failure_notice' ) );
		add_action( 'admin_enqueue_scripts', array( __CLASS__, 'enqueue' ) );
	}

	/**
	 * Who may see and change the settings: the site's administrators, a network's super administrators.
	 *
	 * @return string
	 */
	public static function capability() {
		return is_multisite() ? 'manage_network_options' : 'manage_options';
	}

	/**
	 * The settings page: Settings on a site, Network Admin > Settings on a network.
	 *
	 * @return string
	 */
	public static function page_url() {
		return is_multisite() ? network_admin_url( 'settings.php?page=' . self::PAGE ) : admin_url( 'options-general.php?page=' . self::PAGE );
	}

	/** Adds the settings page to the menu. */
	public static function menu() {
		/* translators: %s: the service's name. */
		$title = sprintf( __( '%s Reporter', 'versionbell-reporter' ), VERSIONBELL_REPORTER_NAME );
		if ( is_multisite() ) {
			$page = add_submenu_page( 'settings.php', $title, esc_html( VERSIONBELL_REPORTER_NAME ), self::capability(), self::PAGE, array( __CLASS__, 'render' ) );
		} else {
			$page = add_options_page( $title, esc_html( VERSIONBELL_REPORTER_NAME ), self::capability(), self::PAGE, array( __CLASS__, 'render' ) );
		}
		if ( $page ) {
			add_action( 'load-' . $page, array( __CLASS__, 'handle_answer' ) ); // before anything is printed
		}
	}

	/**
	 * A Settings link in the plugin list.
	 *
	 * @param array $links Links.
	 * @return array
	 */
	public static function action_links( $links ) {
		if ( current_user_can( self::capability() ) ) {
			array_unshift( $links, sprintf( '<a href="%s">%s</a>', esc_url( self::page_url() ), esc_html__( 'Settings', 'versionbell-reporter' ) ) );
		}
		return $links;
	}

	/** Saves the service URL and the API key. */
	public static function handle_save() {
		self::guard( 'versionbell_reporter_save' );
		$settings = VersionBell_Reporter::settings();
		$errors   = array();

		// phpcs:disable WordPress.Security.NonceVerification, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- guard() has checked the nonce; validated and sanitized below.
		if ( null === VersionBell_Reporter::constant_name( 'url' ) && isset( $_POST['versionbell_reporter_url'] ) ) {
			$url = VersionBell_Reporter::normalize_url( wp_unslash( (string) $_POST['versionbell_reporter_url'] ) );
			if ( '' === $url || VersionBell_Reporter::normalize_url( VERSIONBELL_REPORTER_DEFAULT_URL ) === $url ) {
				$settings['url'] = '';
			} else {
				$problem = VersionBell_Reporter::url_error( $url );
				$clean   = '' === $problem ? esc_url_raw( $url, array( 'http', 'https' ) ) : '';
				if ( '' === $clean ) {
					$errors[] = self::url_error_text( '' !== $problem ? $problem : 'invalid' );
				} else {
					$settings['url'] = $clean;
				}
			}
		}
		if ( null === VersionBell_Reporter::constant_name( 'key' ) ) {
			if ( ! empty( $_POST['versionbell_reporter_forget_key'] ) ) {
				$settings['api_key']      = '';
				$settings['api_key_hint'] = '';
				$settings['connected_as'] = '';
			} elseif ( isset( $_POST['versionbell_reporter_api_key'] ) ) {
				// "Bearer vb_..." pasted from an example, spaces and line breaks around it: only the key is kept.
				$key = (string) preg_replace( '/^\s*bearer\s+/i', '', wp_unslash( (string) $_POST['versionbell_reporter_api_key'] ) );
				$key = (string) preg_replace( '/[^\x21-\x7E]/', '', $key );
				if ( strlen( $key ) > 500 ) {
					$errors[] = __( 'The API key is too long: check what was pasted.', 'versionbell-reporter' );
				} elseif ( '' !== $key ) {
					$settings['api_key']      = VersionBell_Reporter::seal( $key );
					$settings['api_key_hint'] = VersionBell_Reporter::hint( $key );
					$settings['connected_as'] = '';
				}
			}
		}
		// phpcs:enable

		if ( $errors ) {
			// All or nothing: a half-applied form is harder to understand than a refused one.
			$errors[] = __( 'Nothing was saved.', 'versionbell-reporter' );
			self::flash(
				array(
					'messages' => array(),
					'errors'   => $errors,
				)
			);
			wp_safe_redirect( self::page_url() );
			exit;
		}
		VersionBell_Reporter::save_settings( $settings );
		$messages = array( __( 'Settings saved.', 'versionbell-reporter' ) );
		$config   = VersionBell_Reporter::config( true );
		if ( $config['ready'] ) {
			VersionBell_Reporter::schedule_soon();
			$messages[] = __( 'A report will be sent in a few minutes, or now with Send now.', 'versionbell-reporter' );
		}
		self::flash(
			array(
				'messages' => $messages,
				'errors'   => $errors,
			)
		);
		wp_safe_redirect( self::page_url() );
		exit;
	}

	/** Sends the inventory now and shows the outcome. */
	public static function handle_send() {
		self::guard( 'versionbell_reporter_send' );
		self::flash( array( 'result' => VersionBell_Reporter::send( 'manual' ) ) );
		wp_safe_redirect( self::page_url() );
		exit;
	}

	/** Sends the browser to the service, where a person allows this site to report. */
	public static function handle_connect() {
		self::guard( 'versionbell_reporter_connect' );
		$config = VersionBell_Reporter::config( true );
		if ( ! self::can_connect( $config ) ) {
			self::flash( array( 'errors' => array( self::connect_problem( $config ) ) ) );
			wp_safe_redirect( self::page_url() );
			exit;
		}
		$request = array(
			'state'    => self::base64url( random_bytes( 32 ) ),
			'verifier' => self::base64url( random_bytes( 32 ) ),
			'origin'   => $config['url'],
			'site'     => home_url( '/' ),
		);
		set_site_transient( self::REQUEST . get_current_user_id(), $request, 30 * MINUTE_IN_SECONDS );
		// The service is another host, which wp_safe_redirect() would refuse.
		wp_redirect( self::connect_url( $request, self::page_url() ) ); // phpcs:ignore WordPress.Security.SafeRedirect
		exit;
	}

	/** The browser comes back from the service: the answer is used once, and leaves the address. */
	public static function handle_answer() {
		// phpcs:disable WordPress.Security.NonceVerification, WordPress.Security.ValidatedSanitizedInput -- the state is the nonce.
		if ( ! isset( $_GET['versionbell_code'] ) && ! isset( $_GET['versionbell_state'] ) ) {
			return;
		}
		if ( ! current_user_can( self::capability() ) ) {
			wp_die( esc_html__( 'Sorry, you are not allowed to do that.', 'versionbell-reporter' ), '', array( 'response' => 403 ) );
		}
		$transient = self::REQUEST . get_current_user_id();
		$request   = get_site_transient( $transient );
		delete_site_transient( $transient );
		$code  = isset( $_GET['versionbell_code'] ) && is_string( $_GET['versionbell_code'] ) ? wp_unslash( $_GET['versionbell_code'] ) : '';
		$state = isset( $_GET['versionbell_state'] ) && is_string( $_GET['versionbell_state'] ) ? wp_unslash( $_GET['versionbell_state'] ) : '';
		// phpcs:enable
		self::flash( self::finish_connect( $request, $code, $state ) );
		wp_safe_redirect( self::page_url() );
		exit;
	}

	/**
	 * Exchanges the answer for a key, saves it and sends the first list. A key that is there already is replaced only by
	 * a new one.
	 *
	 * @param mixed  $request What handle_connect() kept, false when there is nothing.
	 * @param string $code    The code in the address.
	 * @param string $state   The state in the address.
	 * @return array See flash().
	 */
	private static function finish_connect( $request, $code, $state ) {
		$config = VersionBell_Reporter::config( true );
		// A key of the service that was asked must not go to another one that was saved in the meantime.
		if ( ! is_array( $request ) || ! hash_equals( $request['state'], $state ) || $request['origin'] !== $config['url'] || '' === $code ) {
			return array( 'errors' => array( __( 'This answer does not belong to your request. Press Connect again.', 'versionbell-reporter' ) ) );
		}
		$answer = VersionBell_Reporter_Client::exchange( $request['origin'], $code, $request['verifier'], $request['site'] );
		if ( '' === $answer['key'] ) {
			if ( in_array( $answer['status'], array( 400, 403 ), true ) ) {
				return array( 'errors' => array( __( 'The permission has ended or was used already. Press Connect again.', 'versionbell-reporter' ) ) );
			}
			/* translators: %s: the service's name. */
			return array( 'errors' => array( sprintf( __( '%s could not be reached from this site. Try again in a few minutes.', 'versionbell-reporter' ), VERSIONBELL_REPORTER_NAME ) ) );
		}
		$settings                 = VersionBell_Reporter::settings();
		$settings['api_key']      = VersionBell_Reporter::seal( $answer['key'] );
		$settings['api_key_hint'] = VersionBell_Reporter::hint( $answer['key'] );
		$settings['connected_as'] = $answer['name'];
		VersionBell_Reporter::save_settings( $settings );
		$result = VersionBell_Reporter::send( 'manual' );
		return array(
			'messages' => array(
				$result['ok']
					? __( 'Connected. The first list has been sent.', 'versionbell-reporter' )
					: __( 'Connected. The first list could not be sent yet; the site tries again by itself.', 'versionbell-reporter' ),
			),
		);
	}

	/**
	 * The page of the service where a person allows this site.
	 *
	 * @param array  $request See handle_connect().
	 * @param string $back    Where the browser comes back to.
	 * @return string
	 */
	public static function connect_url( array $request, $back ) {
		$query = array(
			'site'      => $request['site'],
			'back'      => $back,
			'state'     => $request['state'],
			'challenge' => self::challenge( $request['verifier'] ),
		);
		return $request['origin'] . '/connect/site?' . http_build_query( $query, '', '&', PHP_QUERY_RFC3986 );
	}

	/**
	 * The challenge of a verifier (RFC 7636, S256).
	 *
	 * @param string $verifier Verifier.
	 * @return string
	 */
	public static function challenge( $verifier ) {
		return self::base64url( hash( 'sha256', $verifier, true ) );
	}

	/**
	 * Base64 for addresses, without "=".
	 *
	 * @param string $bytes Bytes.
	 * @return string
	 */
	private static function base64url( $bytes ) {
		return rtrim( strtr( base64_encode( $bytes ), '+/', '-_' ), '=' ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions
	}

	/**
	 * Whether Connect can work: the service URL is usable, and no constant would win over the new key.
	 *
	 * @param array $config See VersionBell_Reporter::config().
	 * @return bool
	 */
	private static function can_connect( array $config ) {
		return ! $config['key_locked'] && in_array( $config['problem'], array( '', 'no_key', 'key_unreadable' ), true );
	}

	/**
	 * Why Connect cannot work.
	 *
	 * @param array $config See VersionBell_Reporter::config().
	 * @return string
	 */
	private static function connect_problem( array $config ) {
		if ( $config['key_locked'] ) {
			/* translators: %s: constant name. */
			return sprintf( __( 'Set in wp-config.php by %s.', 'versionbell-reporter' ), $config['key_constant'] );
		}
		return self::problem_text( $config['problem'] );
	}

	/** Hides the failure notice for the current user until the next run of failures (AJAX). */
	public static function handle_dismiss() {
		if ( ! current_user_can( self::capability() ) ) {
			wp_send_json_error( null, 403 );
		}
		check_ajax_referer( 'versionbell_reporter_dismiss' );
		$state = VersionBell_Reporter::state();
		update_user_meta( get_current_user_id(), self::DISMISS_META, (int) $state['streak_started'] );
		wp_send_json_success();
	}

	/**
	 * Capability and nonce of a form.
	 *
	 * @param string $action Nonce action.
	 */
	private static function guard( $action ) {
		if ( ! current_user_can( self::capability() ) ) {
			wp_die( esc_html__( 'Sorry, you are not allowed to do that.', 'versionbell-reporter' ), '', array( 'response' => 403 ) );
		}
		check_admin_referer( $action );
	}

	/**
	 * Keeps a message for the next view of the settings page (per user).
	 *
	 * @param array $data Messages, errors or a send result.
	 */
	private static function flash( array $data ) {
		set_site_transient( self::FLASH . get_current_user_id(), $data, 5 * MINUTE_IN_SECONDS );
	}

	/**
	 * Takes the kept message.
	 *
	 * @return array
	 */
	private static function take_flash() {
		$key  = self::FLASH . get_current_user_id();
		$data = get_site_transient( $key );
		if ( false !== $data ) {
			delete_site_transient( $key );
		}
		return is_array( $data ) ? $data : array();
	}

	/**
	 * Whether the failure notice is shown to the current user on this screen.
	 *
	 * @return bool
	 */
	private static function notice_due() {
		if ( ! current_user_can( self::capability() ) ) {
			return false;
		}
		if ( is_multisite() && ! is_network_admin() && ! is_main_site() ) {
			return false;
		}
		$screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
		if ( $screen && false !== strpos( (string) $screen->id, self::PAGE ) ) {
			return false; // the settings page shows the error in full
		}
		$state = VersionBell_Reporter::state();
		if ( (int) $state['failures'] < VersionBell_Reporter::NOTICE_AFTER_FAILURES ) {
			return false;
		}
		return (int) get_user_meta( get_current_user_id(), self::DISMISS_META, true ) !== (int) $state['streak_started'];
	}

	/** The notice administrators see after NOTICE_AFTER_FAILURES failed reports in a row. */
	public static function failure_notice() {
		if ( ! self::notice_due() ) {
			return;
		}
		$state    = VersionBell_Reporter::state();
		$failures = (int) $state['failures'];
		printf(
			'<div class="notice notice-error is-dismissible versionbell-reporter-notice"><p><strong>%1$s</strong> %2$s</p><p>%3$s <a href="%4$s">%5$s</a></p></div>',
			/* translators: %s: the service's name. */
			esc_html( sprintf( __( '%s is not receiving this site\'s inventory.', 'versionbell-reporter' ), VERSIONBELL_REPORTER_NAME ) ),
			/* translators: %d: number of failed reports. */
			esc_html( sprintf( _n( 'The last %d report failed.', 'The last %d reports failed.', $failures, 'versionbell-reporter' ), $failures ) ),
			esc_html( self::describe( (array) $state['last_error'] ) ),
			esc_url( self::page_url() ),
			esc_html__( 'Open the settings', 'versionbell-reporter' )
		);
	}

	/** The script that remembers a dismissed notice. */
	public static function enqueue() {
		if ( ! self::notice_due() ) {
			return;
		}
		wp_enqueue_script( 'common' );
		wp_add_inline_script(
			'common',
			sprintf(
				'document.addEventListener("click",function(e){var b=e.target&&e.target.closest?e.target.closest(".versionbell-reporter-notice .notice-dismiss"):null;if(!b||!window.ajaxurl||!window.fetch){return;}var d=new FormData();d.append("action","versionbell_reporter_dismiss");d.append("_ajax_nonce",%s);window.fetch(window.ajaxurl,{method:"POST",body:d,credentials:"same-origin"});});',
				wp_json_encode( wp_create_nonce( 'versionbell_reporter_dismiss' ) )
			)
		);
	}

	/**
	 * A sentence for the outcome of a report (or a stored last error).
	 *
	 * @param array $r Outcome: status, code, detail, details, retry_at.
	 * @return string
	 */
	public static function describe( array $r ) {
		$status = isset( $r['status'] ) ? (int) $r['status'] : 0;
		$code   = isset( $r['code'] ) ? (string) $r['code'] : '';
		$detail = isset( $r['detail'] ) ? (string) $r['detail'] : '';
		$said   = '' !== $detail ? $detail : __( 'no details given', 'versionbell-reporter' );
		switch ( $code ) {
			case 'not_ready':
				return self::problem_text( $detail );
			case 'busy':
				return __( 'Another report is being sent right now. Try again in a minute.', 'versionbell-reporter' );
			case 'network':
				/* translators: %s: the connection error. */
				$text = sprintf( __( 'Could not connect to the service: %s', 'versionbell-reporter' ), $said );
				break;
			case 'redirect':
				/* translators: %s: the address the service redirected to. */
				$text = sprintf( __( 'The service redirected the request to %s. Use that address as the service URL.', 'versionbell-reporter' ), '' !== $detail ? $detail : '?' );
				break;
			case 'unexpected':
				$text = __( 'The service answered, but not with an inventory result. Check the service URL.', 'versionbell-reporter' );
				break;
			case 'encode':
				/* translators: %s: the JSON error. */
				$text = sprintf( __( 'The inventory could not be encoded as JSON: %s', 'versionbell-reporter' ), $said );
				break;
			case 'too_many_components':
				/* translators: %s: number of components. */
				$text = sprintf( __( 'The inventory has %s components, more than the service accepts at once.', 'versionbell-reporter' ), $said );
				break;
			case 'internal':
				/* translators: %s: the PHP error. */
				$text = sprintf( __( 'The inventory could not be built: %s', 'versionbell-reporter' ), $said );
				break;
			default:
				$text = self::http_text( $status, $said, isset( $r['details'] ) ? (array) $r['details'] : array() );
		}
		$text = self::sentence( $text ); // the service's message may lack the final period
		if ( ! empty( $r['retry_at'] ) && (int) $r['retry_at'] > time() ) {
			/* translators: %s: date and time. */
			$text .= ' ' . sprintf( __( 'Next try: %s.', 'versionbell-reporter' ), self::when( (int) $r['retry_at'] ) );
		}
		return $text;
	}

	/**
	 * Ends a text with a period unless it ends with punctuation already.
	 *
	 * @param string $text Text.
	 * @return string
	 */
	private static function sentence( $text ) {
		$text = rtrim( (string) $text );
		return '' === $text || preg_match( '/[.!?]$/', $text ) ? $text : $text . '.';
	}

	/**
	 * A sentence for an HTTP error.
	 *
	 * @param int    $status  HTTP status.
	 * @param string $said    The service's message.
	 * @param array  $details Validation errors.
	 * @return string
	 */
	private static function http_text( $status, $said, array $details ) {
		switch ( $status ) {
			case 400:
				/* translators: %s: the service's message. */
				$text = sprintf( __( 'The service rejected the inventory: %s', 'versionbell-reporter' ), $said );
				return $details ? $text . ' (' . implode( '; ', $details ) . ')' : $text;
			case 401:
				/* translators: %s: the service's message. */
				return sprintf( __( 'The API key was refused (%s). Check it, or create a new one.', 'versionbell-reporter' ), $said );
			case 402:
				/* translators: %s: the service's message. */
				return sprintf( __( 'Plan limit reached: %s', 'versionbell-reporter' ), $said );
			case 403:
				/* translators: %s: the service's message. */
				return sprintf( __( 'The service does not take this site\'s inventory with this API key: %s', 'versionbell-reporter' ), $said );
			case 404:
				return __( 'There is no inventory API at this address. Check the service URL.', 'versionbell-reporter' );
			case 413:
				return __( 'The inventory is too large for the service.', 'versionbell-reporter' );
			case 429:
				/* translators: %s: the service's message. */
				return sprintf( __( 'Too many requests: %s', 'versionbell-reporter' ), $said );
		}
		if ( $status >= 500 ) {
			/* translators: %s: the service's message. */
			return sprintf( __( 'The service had a problem: %s', 'versionbell-reporter' ), $said );
		}
		return $said;
	}

	/**
	 * Why reports cannot be sent yet.
	 *
	 * @param string $problem See VersionBell_Reporter::config().
	 * @return string
	 */
	private static function problem_text( $problem ) {
		switch ( $problem ) {
			case 'no_url':
				return __( 'Enter the service URL.', 'versionbell-reporter' );
			case 'bad_url':
				return __( 'The service URL is not valid.', 'versionbell-reporter' );
			case 'placeholder_url':
				return __( 'Enter the service URL: example.com addresses are only examples.', 'versionbell-reporter' );
			case 'no_key':
				return __( 'Enter an API key.', 'versionbell-reporter' );
			case 'key_unreadable':
				return __( 'The saved API key can no longer be read, because the security keys in wp-config.php have changed. Enter it again.', 'versionbell-reporter' );
		}
		return __( 'Reports cannot be sent.', 'versionbell-reporter' );
	}

	/**
	 * Why a typed URL was refused.
	 *
	 * @param string $problem See VersionBell_Reporter::url_error().
	 * @return string
	 */
	private static function url_error_text( $problem ) {
		switch ( $problem ) {
			case 'scheme':
				return __( 'The service URL must start with https:// (or http:// for a test).', 'versionbell-reporter' );
			case 'credentials':
				return __( 'The service URL must not contain a user name or password: the API key is the credential.', 'versionbell-reporter' );
			case 'query':
				/* translators: %s: the hosted service's address. */
				return sprintf( __( 'The service URL must not contain "?" or "#": enter only its address, such as %s.', 'versionbell-reporter' ), VERSIONBELL_REPORTER_DEFAULT_URL );
		}
		return __( 'The service URL is not valid. It was not saved.', 'versionbell-reporter' );
	}

	/**
	 * A date and time in the site's format and time zone, with how long ago or how soon.
	 *
	 * @param int $ts Unix time.
	 * @return string
	 */
	private static function when( $ts ) {
		$date = wp_date( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), $ts );
		if ( $ts <= time() ) {
			/* translators: 1: date and time, 2: a duration such as "5 mins". */
			$format = __( '%1$s (%2$s ago)', 'versionbell-reporter' );
		} else {
			/* translators: 1: date and time, 2: a duration such as "5 mins". */
			$format = __( '%1$s (in %2$s)', 'versionbell-reporter' );
		}
		return sprintf( $format, $date, human_time_diff( $ts, time() ) );
	}

	/**
	 * When the next reports run (read on the main site, where the schedules live).
	 *
	 * @return array daily, pending: Unix times or 0.
	 */
	public static function next_runs() {
		return array(
			'daily'   => (int) wp_next_scheduled( VersionBell_Reporter::HOOK_DAILY ),
			'pending' => (int) wp_next_scheduled( VersionBell_Reporter::HOOK_SEND ),
		);
	}

	/**
	 * The numbers of a successful report.
	 *
	 * @param array $n Numbers (see VersionBell_Reporter::numbers()).
	 * @return string
	 */
	private static function numbers_text( array $n ) {
		$get  = function ( $k ) use ( $n ) {
			return isset( $n[ $k ] ) ? (int) $n[ $k ] : 0;
		};
		$text = sprintf(
			/* translators: 1-4: numbers of components, 5-6: numbers of findings. */
			__( 'Components created %1$d, updated %2$d, unchanged %3$d, removed %4$d; findings opened %5$d, resolved %6$d.', 'versionbell-reporter' ),
			$get( 'created' ),
			$get( 'updated' ),
			$get( 'unchanged' ),
			$get( 'removed' ),
			$get( 'findingsOpened' ),
			$get( 'findingsResolved' )
		);
		if ( isset( $n['status'] ) && 'matching' === $n['status'] ) {
			/* translators: %d: number of components. */
			$text .= ' ' . sprintf( __( 'The service is still checking %d components: the findings will follow.', 'versionbell-reporter' ), $get( 'pending' ) );
		}
		return $text;
	}

	/**
	 * The link to the project in the service, when it answered with its id.
	 *
	 * @param array $n Numbers of the last success.
	 * @return string URL or empty.
	 */
	private static function project_link( array $n ) {
		$config = VersionBell_Reporter::config();
		if ( empty( $n['projectId'] ) || '' !== VersionBell_Reporter::url_error( $config['url'] ) ) {
			return '';
		}
		return $config['url'] . '/inventory?project=' . rawurlencode( $n['projectId'] );
	}

	/**
	 * The messages kept by the last form.
	 *
	 * @param array $flash See flash().
	 */
	private static function render_flash( array $flash ) {
		if ( isset( $flash['result'] ) && is_array( $flash['result'] ) ) {
			$r = $flash['result'];
			if ( ! empty( $r['ok'] ) ) {
				$n     = VersionBell_Reporter::state();
				$n     = (array) $n['last_result'];
				$count = isset( $n['components'] ) ? (int) $n['components'] : 0;
				printf(
					'<div class="notice notice-success"><p><strong>%1$s</strong> %2$s</p></div>',
					/* translators: %d: number of components. */
					esc_html( sprintf( _n( 'Inventory sent: %d component.', 'Inventory sent: %d components.', $count, 'versionbell-reporter' ), $count ) ),
					esc_html( self::numbers_text( $n ) )
				);
			} else {
				$status = isset( $r['status'] ) ? (int) $r['status'] : 0;
				printf(
					'<div class="notice notice-error"><p><strong>%1$s</strong> %2$s</p></div>',
					/* translators: %d: HTTP status code. */
					esc_html( $status ? sprintf( __( 'Sending failed (HTTP %d).', 'versionbell-reporter' ), $status ) : __( 'Sending failed.', 'versionbell-reporter' ) ),
					esc_html( self::describe( $r ) )
				);
			}
		}
		foreach ( isset( $flash['errors'] ) ? (array) $flash['errors'] : array() as $error ) {
			printf( '<div class="notice notice-error"><p>%s</p></div>', esc_html( $error ) );
		}
		if ( ! empty( $flash['messages'] ) ) {
			printf( '<div class="notice notice-success"><p>%s</p></div>', esc_html( implode( ' ', (array) $flash['messages'] ) ) );
		}
	}

	/** The settings page. */
	public static function render() {
		if ( ! current_user_can( self::capability() ) ) {
			wp_die( esc_html__( 'Sorry, you are not allowed to access this page.', 'versionbell-reporter' ), '', array( 'response' => 403 ) );
		}
		$name   = VERSIONBELL_REPORTER_NAME;
		$config = VersionBell_Reporter::config( true );
		$flash  = self::take_flash();
		?>
		<div class="wrap">
			<h1><?php /* translators: %s: the service's name. */ echo esc_html( sprintf( __( '%s Reporter', 'versionbell-reporter' ), $name ) ); ?></h1>
			<?php self::render_flash( $flash ); ?>
			<p>
				<?php
				echo esc_html(
					sprintf(
						/* translators: %s: the service's name. */
						__( 'This plugin sends the list of software installed on this site (WordPress, its plugins and themes, the PHP and database versions) to %s once a day and a few minutes after every change, so that you are told when any of it has a known vulnerability. Nothing else leaves the site: no content, no users, no settings.', 'versionbell-reporter' ),
						$name
					)
				);
				?>
			</p>

			<?php
			if ( '' === $config['key'] ) {
				self::render_first( $config );
			} else {
				self::render_connected( $config );
				self::render_status( $config );
				printf( '<h2>%s</h2>', esc_html__( 'Connection', 'versionbell-reporter' ) );
				self::render_settings( $config );
			}
			self::render_sent();
			?>
		</div>
		<?php
	}

	/**
	 * Without a key: Connect, and under it the settings for whoever has a key already.
	 *
	 * @param array $config See VersionBell_Reporter::config().
	 */
	private static function render_first( array $config ) {
		$can = self::can_connect( $config );
		?>
			<h2><?php esc_html_e( 'Connect this site', 'versionbell-reporter' ); ?></h2>
			<?php
			if ( ! $can ) {
				printf( '<p><strong>%s</strong></p>', esc_html( self::connect_problem( $config ) ) );
			} elseif ( 'key_unreadable' === $config['problem'] ) {
				printf( '<p><strong>%s</strong></p>', esc_html( self::problem_text( 'key_unreadable' ) ) );
			}
			?>
			<p>
				<?php
				echo esc_html(
					sprintf(
						/* translators: %s: the service's name. */
						__( 'Press Connect and sign in to %s. This site then sends the names and versions of its plugins and themes, and the versions of WordPress, PHP and the database. Nothing on your site is changed.', 'versionbell-reporter' ),
						VERSIONBELL_REPORTER_NAME
					)
				);
				?>
			</p>
			<?php self::render_connect_button( __( 'Connect', 'versionbell-reporter' ), 'primary', $can ); ?>
			<details<?php echo $can ? '' : ' open'; ?>>
				<summary><?php esc_html_e( 'I have a key', 'versionbell-reporter' ); ?></summary>
				<?php self::render_settings( $config ); ?>
			</details>
		<?php
	}

	/**
	 * With a key: which system this site reports to.
	 *
	 * @param array $config See VersionBell_Reporter::config().
	 */
	private static function render_connected( array $config ) {
		if ( $config['ready'] ) {
			$settings = VersionBell_Reporter::settings();
			if ( ! $config['key_locked'] && '' !== $settings['connected_as'] ) {
				/* translators: %s: the name of the system in the service. */
				$text = sprintf( __( 'Connected as %s.', 'versionbell-reporter' ), $settings['connected_as'] );
			} else {
				$text = __( 'Connected.', 'versionbell-reporter' );
			}
			printf( '<p><strong>%s</strong></p>', esc_html( $text ) );
		}
		if ( self::can_connect( $config ) ) {
			self::render_connect_button( __( 'Connect again', 'versionbell-reporter' ), 'secondary', true );
		}
	}

	/**
	 * The form that starts a connection.
	 *
	 * @param string $text    The button's text.
	 * @param string $type    primary or secondary.
	 * @param bool   $enabled Whether it can be pressed.
	 */
	private static function render_connect_button( $text, $type, $enabled ) {
		?>
			<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
				<input type="hidden" name="action" value="versionbell_reporter_connect">
				<?php wp_nonce_field( 'versionbell_reporter_connect' ); ?>
				<p><?php submit_button( $text, $type, 'versionbell_reporter_connect_now', false, $enabled ? null : array( 'disabled' => 'disabled' ) ); ?></p>
			</form>
		<?php
	}

	/**
	 * The last and the next reports, and Send now.
	 *
	 * @param array $config See VersionBell_Reporter::config().
	 */
	private static function render_status( array $config ) {
		$name  = VERSIONBELL_REPORTER_NAME;
		$state = VersionBell_Reporter::state();
		$runs  = VersionBell_Reporter::on_cron_site( array( __CLASS__, 'next_runs' ) );
		$last  = (array) $state['last_result'];
		$error = (array) $state['last_error'];
		?>
			<h2><?php esc_html_e( 'Status', 'versionbell-reporter' ); ?></h2>
			<table class="form-table" role="presentation">
				<tr>
					<th scope="row"><?php esc_html_e( 'Reporting', 'versionbell-reporter' ); ?></th>
					<td>
						<?php
						if ( $config['ready'] ) {
							esc_html_e( 'Active.', 'versionbell-reporter' );
						} else {
							printf( '<strong>%s</strong> %s', esc_html__( 'Not active.', 'versionbell-reporter' ), esc_html( self::problem_text( $config['problem'] ) ) );
						}
						if ( $config['ready'] && 0 === strpos( strtolower( $config['url'] ), 'http://' ) ) {
							printf( '<p class="description">%s</p>', esc_html__( 'The service URL uses http://: the API key travels unencrypted. Use https:// unless this is a test.', 'versionbell-reporter' ) );
						}
						?>
					</td>
				</tr>
				<tr>
					<th scope="row"><?php esc_html_e( 'Last report', 'versionbell-reporter' ); ?></th>
					<td>
						<?php
						if ( empty( $state['last_success'] ) ) {
							esc_html_e( 'None yet.', 'versionbell-reporter' );
						} else {
							$count = isset( $last['components'] ) ? (int) $last['components'] : 0;
							echo esc_html(
								self::when( (int) $state['last_success'] ) . ': ' .
								/* translators: %d: number of components. */
								sprintf( _n( '%d component.', '%d components.', $count, 'versionbell-reporter' ), $count ) . ' ' . self::numbers_text( $last )
							);
							$link = self::project_link( $last );
							if ( '' !== $link ) {
								/* translators: %s: the service's name. */
								printf( ' <a href="%1$s" target="_blank" rel="noopener noreferrer">%2$s</a>', esc_url( $link ), esc_html( sprintf( __( 'Open in %s', 'versionbell-reporter' ), $name ) ) );
							}
						}
						?>
					</td>
				</tr>
				<tr>
					<th scope="row"><?php esc_html_e( 'Last error', 'versionbell-reporter' ); ?></th>
					<td>
						<?php
						if ( empty( $error['time'] ) ) {
							esc_html_e( 'None.', 'versionbell-reporter' );
						} else {
							$status = isset( $error['status'] ) ? (int) $error['status'] : 0;
							$later = (int) $state['last_success'] > (int) $error['time'];
							if ( $later ) {
								$error['retry_at'] = 0; // no "Next try" for an error a later report made obsolete
							}
							echo esc_html( self::when( (int) $error['time'] ) . ': ' . ( $status ? 'HTTP ' . $status . '. ' : '' ) . self::describe( $error ) );
							if ( $later ) {
								printf( ' <em>%s</em>', esc_html__( '(a later report succeeded)', 'versionbell-reporter' ) );
							} elseif ( (int) $state['failures'] > 0 ) {
								/* translators: %d: number of failed reports. */
								printf( '<p class="description">%s</p>', esc_html( sprintf( _n( '%d automatic report in a row has failed.', '%d automatic reports in a row have failed.', (int) $state['failures'], 'versionbell-reporter' ), (int) $state['failures'] ) ) );
							}
						}
						?>
					</td>
				</tr>
				<tr>
					<th scope="row"><?php esc_html_e( 'Next report', 'versionbell-reporter' ); ?></th>
					<td>
						<?php
						if ( $runs['pending'] ) {
							/* translators: %s: date and time. */
							echo esc_html( sprintf( __( 'Pending: %s.', 'versionbell-reporter' ), self::when( $runs['pending'] ) ) ) . '<br>';
						}
						if ( $runs['daily'] ) {
							/* translators: %s: date and time. */
							echo esc_html( sprintf( __( 'Daily: %s.', 'versionbell-reporter' ), self::when( $runs['daily'] ) ) );
							if ( $runs['daily'] < time() - HOUR_IN_SECONDS ) {
								printf( '<p class="description">%s</p>', esc_html__( 'The daily report is overdue: WP-Cron does not seem to run on this site. It runs when somebody visits the site: with very few visits, let the server call wp-cron.php every 15 minutes.', 'versionbell-reporter' ) );
							}
						} else {
							esc_html_e( 'The daily report is not scheduled yet: it will be on the next admin page view.', 'versionbell-reporter' );
						}
						if ( defined( 'DISABLE_WP_CRON' ) && DISABLE_WP_CRON ) {
							printf( '<p class="description">%s</p>', esc_html__( 'DISABLE_WP_CRON is set: reports run only if a system cron job calls wp-cron.php.', 'versionbell-reporter' ) );
						}
						?>
					</td>
				</tr>
				<tr>
					<th scope="row"><?php esc_html_e( 'Installed as', 'versionbell-reporter' ); ?></th>
					<td>
						<?php
						if ( VersionBell_Reporter::is_mu() ) {
							/* translators: %s: plugin version. */
							$text = sprintf( __( 'Must-use plugin, version %s.', 'versionbell-reporter' ), VERSIONBELL_REPORTER_VERSION );
						} else {
							/* translators: %s: plugin version. */
							$text = sprintf( __( 'Plugin, version %s.', 'versionbell-reporter' ), VERSIONBELL_REPORTER_VERSION );
						}
						echo esc_html( $text );
						?>
					</td>
				</tr>
			</table>

			<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
				<input type="hidden" name="action" value="versionbell_reporter_send">
				<?php wp_nonce_field( 'versionbell_reporter_send' ); ?>
				<?php submit_button( __( 'Send now', 'versionbell-reporter' ), 'secondary', 'versionbell_reporter_send_now', false, $config['ready'] ? null : array( 'disabled' => 'disabled' ) ); ?>
			</form>

		<?php
	}

	/**
	 * The service URL and the API key.
	 *
	 * @param array $config See VersionBell_Reporter::config().
	 */
	private static function render_settings( array $config ) {
		$name = VERSIONBELL_REPORTER_NAME;
		?>
			<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
				<input type="hidden" name="action" value="versionbell_reporter_save">
				<?php wp_nonce_field( 'versionbell_reporter_save' ); ?>
				<table class="form-table" role="presentation">
					<tr>
						<th scope="row"><label for="versionbell-reporter-url"><?php esc_html_e( 'Service URL', 'versionbell-reporter' ); ?></label></th>
						<td>
							<input type="url" class="regular-text code" id="versionbell-reporter-url" name="versionbell_reporter_url" value="<?php echo esc_attr( $config['url'] ); ?>" placeholder="<?php echo esc_attr( VERSIONBELL_REPORTER_DEFAULT_URL ); ?>" <?php disabled( $config['url_locked'] ); ?>>
							<p class="description">
								<?php
								if ( $config['url_locked'] ) {
									/* translators: %s: constant name. */
									echo esc_html( sprintf( __( 'Set in wp-config.php by %s.', 'versionbell-reporter' ), $config['url_constant'] ) );
								} else {
									/* translators: %s: the service's name. */
									echo esc_html( sprintf( __( 'The address you open %s at, without any path.', 'versionbell-reporter' ), $name ) );
								}
								?>
							</p>
						</td>
					</tr>
					<tr>
						<th scope="row"><label for="versionbell-reporter-api-key"><?php esc_html_e( 'API key', 'versionbell-reporter' ); ?></label></th>
						<td>
							<input type="password" class="regular-text code" id="versionbell-reporter-api-key" name="versionbell_reporter_api_key" value="" autocomplete="new-password" spellcheck="false" <?php disabled( $config['key_locked'] ); ?> placeholder="<?php echo esc_attr( '' !== $config['key_hint'] ? '••••' . $config['key_hint'] : '' ); ?>">
							<p class="description">
								<?php
								$settings = VersionBell_Reporter::settings();
								if ( $config['key_locked'] ) {
									if ( '' !== $config['key_hint'] ) {
										/* translators: 1: constant name, 2: the last 4 characters of the key. */
										$text = sprintf( __( 'Set in wp-config.php by %1$s (ending in %2$s).', 'versionbell-reporter' ), $config['key_constant'], $config['key_hint'] );
									} else {
										/* translators: %s: constant name. */
										$text = sprintf( __( 'Set in wp-config.php by %s.', 'versionbell-reporter' ), $config['key_constant'] );
									}
									echo esc_html( $text );
								} elseif ( 'key_unreadable' === $config['problem'] ) {
									echo esc_html( self::problem_text( 'key_unreadable' ) );
								} elseif ( '' !== $settings['api_key'] ) {
									if ( '' !== $config['key_hint'] ) {
										/* translators: %s: the last 4 characters of the key. */
										$text = sprintf( __( 'A key ending in %s is saved. Leave the field empty to keep it.', 'versionbell-reporter' ), $config['key_hint'] );
									} else {
										$text = __( 'A key is saved. Leave the field empty to keep it.', 'versionbell-reporter' );
									}
									echo esc_html( $text );
								} else {
									/* translators: %s: the service's name. */
									echo esc_html( sprintf( __( 'Create it in %s under API & MCP: choose "Sending inventories".', 'versionbell-reporter' ), $name ) );
								}
								?>
							</p>
							<?php if ( ! $config['key_locked'] && '' !== $settings['api_key'] ) : ?>
								<p><label><input type="checkbox" name="versionbell_reporter_forget_key" value="1"> <?php esc_html_e( 'Remove the saved key', 'versionbell-reporter' ); ?></label></p>
							<?php endif; ?>
						</td>
					</tr>
				</table>
				<?php
				if ( ! ( $config['url_locked'] && $config['key_locked'] ) ) {
					submit_button( __( 'Save', 'versionbell-reporter' ) );
				}
				?>
			</form>
		<?php
	}

	/** What a report holds, in words and as it will go out. */
	private static function render_sent() {
		?>
			<h2><?php esc_html_e( 'What is sent', 'versionbell-reporter' ); ?></h2>
			<p><?php esc_html_e( 'For WordPress, each plugin (active or not, must-use ones included) and each theme: its name, folder name and version. For a theme, also whether it has a folder whose name begins with "page-", which one flaw of WordPress needs. Then the PHP version and the database server and its version. The project is this site\'s address. Nothing else: no content, no users, no settings, no other URLs.', 'versionbell-reporter' ); ?></p>
			<details>
				<summary><?php esc_html_e( 'Show the data of the next report', 'versionbell-reporter' ); ?></summary>
				<pre style="max-height:32em;overflow:auto;padding:1em;background:#fff;border:1px solid #c3c4c7;"><?php echo esc_html( (string) wp_json_encode( VersionBell_Reporter_Inventory::build(), JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE ) ); ?></pre>
			</details>
		<?php
	}
}

VersionBell_Reporter::boot( __FILE__ );

endif;
