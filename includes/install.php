<?php
/**
 * Activation / deactivation lifecycle: create the custom tables (settings + the
 * blueprint's events / ip_reputation / sessions / rules, §12) and seed defaults.
 * Deactivation is non-destructive; full removal happens in uninstall.php.
 */

defined('ABSPATH') || exit;

function devdbotp_activate($network_wide = false)
{
    // First activation only: the next admin page load opens this plugin's screen (never network-wide, never WP-CLI).
    if (empty($network_wide) && !(defined('WP_CLI') && WP_CLI)) {
        set_transient('devdbotp_activation_redirect', 1, 60);
    }
    global $wpdb;
    $charset_collate = $wpdb->get_charset_collate();
    $p = $wpdb->prefix . 'devdbotp_';


    // name/value settings store
    require_once ABSPATH . 'wp-admin/includes/upgrade.php'; // dbDelta
    // id is BIGINT UNSIGNED (audit 1 Dec 2026): the traffic counters are written with INSERT ... ON DUPLICATE KEY
    // UPDATE, and InnoDB uses up an id on every such write, so the old signed MEDIUMINT (8,388,607 values) could
    // run out on a busy site. dbDelta widens an existing column on the next version check.
    dbDelta("CREATE TABLE {$p}settings (
        id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
        setting_name varchar(191) NOT NULL,
        setting_value longtext NOT NULL,
        PRIMARY KEY  (id),
        UNIQUE KEY setting_name (setting_name)
    ) $charset_collate;");

    // events log (blueprint §12.1)
    dbDelta("CREATE TABLE {$p}events (
        id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
        created_at datetime NOT NULL,
        request_id varchar(64) NULL,
        ip varbinary(16) NOT NULL,
        ip_text varchar(45) NOT NULL,
        country char(2) NULL,
        asn int unsigned NULL,
        asn_org varchar(255) NULL,
        is_datacenter tinyint(1) DEFAULT 0,
        method varchar(10) NOT NULL,
        path text NOT NULL,
        query_hash char(64) NULL,
        status_code smallint unsigned NULL,
        user_agent text NULL,
        referer text NULL,
        cf_ray varchar(64) NULL,
        cf_bot_score tinyint unsigned NULL,
        cf_verified_bot tinyint(1) DEFAULT 0,
        ja3_hash varchar(64) NULL,
        ja4 varchar(255) NULL,
        detector_labels text NULL,
        bot_category varchar(64) NULL,
        risk_score smallint NOT NULL DEFAULT 0,
        action varchar(32) NOT NULL,
        reason text NULL,
        PRIMARY KEY  (id),
        KEY idx_created_at (created_at),
        KEY idx_ip_text (ip_text),
        KEY idx_bot_category (bot_category),
        KEY idx_action (action),
        KEY idx_risk_score (risk_score)
    ) $charset_collate;");

    // ip reputation cache (blueprint §12.2)
    dbDelta("CREATE TABLE {$p}ip_reputation (
        ip varbinary(16) NOT NULL,
        ip_text varchar(45) NOT NULL,
        first_seen datetime NOT NULL,
        last_seen datetime NOT NULL,
        country char(2) NULL,
        asn int unsigned NULL,
        asn_org varchar(255) NULL,
        is_datacenter tinyint(1) DEFAULT 0,
        is_proxy tinyint(1) DEFAULT 0,
        is_vpn tinyint(1) DEFAULT 0,
        is_tor tinyint(1) DEFAULT 0,
        spamhaus_drop tinyint(1) DEFAULT 0,
        spamhaus_asn_drop tinyint(1) DEFAULT 0,
        greynoise_classification varchar(64) NULL,
        abuse_score tinyint unsigned NULL,
        total_requests bigint unsigned DEFAULT 0,
        total_blocks bigint unsigned DEFAULT 0,
        total_challenges bigint unsigned DEFAULT 0,
        last_checked_at datetime NULL,
        last_block_at datetime NULL,
        expires_at datetime NULL,
        relay_reset_done tinyint(1) NOT NULL DEFAULT 0,
        PRIMARY KEY  (ip),
        KEY idx_ip_text (ip_text),
        KEY idx_asn (asn),
        KEY idx_expires_at (expires_at)
    ) $charset_collate;");
    // last_block_at (new): the time of the last block counted against the address. A block count is only as old as
    // that; rows counted before the column existed start from their last recorded visit, so they expire as well.
    // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- internal table name, no outside value.
    $wpdb->query("UPDATE {$p}ip_reputation SET last_block_at = last_seen WHERE total_blocks > 0 AND last_block_at IS NULL");

    // sessions (blueprint §12.3)
    dbDelta("CREATE TABLE {$p}sessions (
        session_id char(64) NOT NULL,
        first_seen datetime NOT NULL,
        last_seen datetime NOT NULL,
        ip_text varchar(45) NOT NULL,
        country char(2) NULL,
        asn int unsigned NULL,
        user_agent_hash char(64) NULL,
        pageviews int unsigned DEFAULT 0,
        unique_paths int unsigned DEFAULT 0,
        js_seen tinyint(1) DEFAULT 0,
        cookie_seen tinyint(1) DEFAULT 0,
        asset_seen tinyint(1) DEFAULT 0,
        scroll_seen tinyint(1) DEFAULT 0,
        mouse_seen tinyint(1) DEFAULT 0,
        touch_seen tinyint(1) DEFAULT 0,
        form_seen tinyint(1) DEFAULT 0,
        login_attempts int unsigned DEFAULT 0,
        signup_attempts int unsigned DEFAULT 0,
        api_requests int unsigned DEFAULT 0,
        tool_requests int unsigned DEFAULT 0,
        not_found_count int unsigned DEFAULT 0,
        risk_score smallint DEFAULT 0,
        classification varchar(64) NULL,
        PRIMARY KEY  (session_id),
        KEY idx_last_seen (last_seen),
        KEY idx_ip_text (ip_text),
        KEY idx_classification (classification)
    ) $charset_collate;");

    // rules (blueprint §12.4)
    dbDelta("CREATE TABLE {$p}rules (
        id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
        enabled tinyint(1) DEFAULT 1,
        priority int DEFAULT 100,
        rule_type varchar(64) NOT NULL,
        name varchar(255) NOT NULL,
        match_field varchar(64) NOT NULL,
        operator varchar(32) NOT NULL,
        pattern text NOT NULL,
        action varchar(32) NOT NULL,
        risk_points smallint DEFAULT 0,
        created_at datetime NOT NULL,
        updated_at datetime NOT NULL,
        PRIMARY KEY  (id),
        KEY idx_enabled_priority (enabled, priority),
        KEY idx_rule_type (rule_type)
    ) $charset_collate;");

    // Seed default settings only when missing (reactivation/upgrade never wipes).
    $defaults = array(
        'protection_level'      => 'recommended', // off | recommended (= on)
        'mode'                  => 'watching',    // watching (Log-Only, default) | live
        'safe_mode_until'       => 0,             // unix ts; >now = protection paused
        'anonymize_ips'         => 0,             // mask logged IPs (v4 -> /24, v6 -> /48) for privacy
        'outside_lookups'       => 0,             // opt-in (off): bot list downloads + country / network lookups outside this site
        'rate_limit_action'     => 'log',         // off | log | block — per-IP throttle on sensitive endpoints (log: shared IPs and REST integrations trip it)
        'velocity_action'       => 'log',         // off | log | block — flag-first per-IP request-velocity signal (public pages)
        'fleet_enabled'         => 0,             // opt-in: join the community reputation network (report + consume the shared blocklist)
        'fleet_action'          => 'log',         // off | log | block — action for IPs on the fleet community blocklist
        'behavior_beacon'       => 1,             // front-end JS beacon: confirm human sessions (JS + cookie + interaction)
        'repeat_offender_action' => 'block',      // off | log | block — auto-action for repeat-offender IPs
        'repeat_offender_threshold' => 10,        // blocked hits in the retention window before an IP is auto-actioned
        'behavior_action'       => 'log',         // off | log | block — automated-browser (navigator.webdriver) sessions (log: flags a whole IP for 7 days)
        'honeypot_enabled'      => 1,             // print the hidden trap link + catch crawlers that follow it
        'honeypot_action'       => 'log',         // off | log | block — action for ASNs caught crawling the honeypot (flag-first)
        'honeypot_asn_min_ips'  => 3,             // flag an ASN only after >= this many distinct IPs from it hit the trap (safety gate)
        // headline counters (rolled up; engine bumps these later)
        'stat_blocked_today'    => 0,
        'stat_bots_seen'        => 0,
        'stat_humans_seen'      => 0,
        'admin_ip_pinned'       => '',
        'trusted_proxies'       => '',            // owner-named reverse proxy / CDN ranges (CIDR, one per line); X-Forwarded-For is read only behind them
    );
    $table = $wpdb->prefix . 'devdbotp_settings';
    foreach ($defaults as $name => $value) {
        $wpdb->query($wpdb->prepare(
            "INSERT IGNORE INTO $table (setting_name, setting_value) VALUES (%s, %s)",
            $name,
            is_array($value) ? serialize($value) : $value
        ));
    }

    unset($GLOBALS['devdbotp_cache']);

    // Daily maintenance (prune, and the reference feeds once Outside Lookups is on). Nothing is downloaded on
    // activation: no request leaves the site until the owner turns Outside Lookups on (wp.org review 2026-09-29).
    if (!wp_next_scheduled('devdbotp_refresh_feeds')) {
        wp_schedule_event(time() + 3600, 'daily', 'devdbotp_refresh_feeds');
    }
    // Known Bots dashboard sync (hourly pull; no-op when analytics isn't connected).
    if (!wp_next_scheduled('devdbotp_kb_sync')) {
        wp_schedule_event(time() + 300, 'hourly', 'devdbotp_kb_sync');
    }

    devdbotp_remove_old_hot_files();
}

/**
 * Tables and defaults are created by the activation hook, which never runs when the plugin files are copied into
 * place or updated outside the plugin screen (audit 2026-10-16: a site re-provisioned that way had the plugin active
 * with no tables, a failing query on every request and no protection). On every admin load, when the stored version
 * is not this version, run the same setup again: dbDelta and INSERT IGNORE change nothing on a healthy site, and the
 * marker makes this one option read per admin page afterwards.
 */
add_action('admin_init', function () {
    if (get_option('devdbotp_db_version', '') === DEVDBOTP_VERSION) {
        return;
    }
    // Codex audit 1 Dec 2026 (PL-BOT-PROTECTION-P3-7): the marker used to be written whatever the setup did,
    // so a site whose tables could not be created was recorded as set up and never repaired. It is written
    // only when the tables and the defaults are really there. A failed setup is tried again, at most once
    // every five minutes, so a site that cannot create tables does not rerun the whole setup on every page.
    if (get_transient('devdbotp_setup_retry')) {
        return;
    }
    devdbotp_activate();
    if (devdbotp_schema_ready()) {
        // The one-time relay reset (below) must have succeeded before this version counts as set up.
        if (devdbotp_forget_relay_blocks()) {
            update_option('devdbotp_db_version', DEVDBOTP_VERSION, false);
            return;
        }
    }
    set_transient('devdbotp_setup_retry', 1, 5 * MINUTE_IN_SECONDS);
}, 0);

/**
 * 1.1.1: block counts that addresses on the consumer relay networks (devdbotp_relay_asns) earned ONLY for being
 * "datacenter traffic" are forgotten once. Until 15 Dec 2026 the DevDome list named those networks as datacenters, so
 * with "Datacenter traffic" set to Block an iPhone user on iCloud Private Relay was blocked, and after ten blocks the
 * shared relay address became a repeat offender that stays blocked whatever the list says.
 * An address is reset only when the event log accounts for its whole count: it holds at least as many blocks that
 * carry the datacenter label and nothing else as the address has blocks, and no block of that address with any other
 * reason (a scanner path, a bad user agent, Spamhaus, a rule of yours). Blocks that only say "repeat offender" prove
 * nothing either way. An address the log cannot account for (anonymized log, pruned events) keeps its count: it
 * expires by itself 90 days after its last block.
 * Returns true when the work is done and its marker is stored, false when a read or a write failed: it is tried
 * again on the next admin page or the next daily run.
 */
function devdbotp_forget_relay_blocks_run()
{
    global $wpdb;
    if (!function_exists('devdbotp_relay_asns') || !function_exists('devdbotp_reputation_table') || !function_exists('devdbotp_rebuild_bad_ips')) {
        return false;
    }
    if (get_option('devdbotp_relay_blocks_forgotten')) {
        return true;
    }
    $t     = devdbotp_reputation_table();
    $e     = $wpdb->prefix . 'devdbotp_events';
    $relay = array_map('intval', array_keys(devdbotp_relay_asns()));
    $marks = implode(',', array_fill(0, count($relay), '%d'));
    $dc    = array('datacenter_asn' => 1, 'datacenter_asn_sensitive' => 1);
    $threshold = max(2, (int) devdbotp_get_setting('repeat_offender_threshold', 10));
    $after = '';
    // relay_reset_done (1.1.1): set in the same write that clears an address's count, so an address is reset once and
    // what it earns afterwards is never touched by a later attempt.
    $conflict = false;
    do { // page by page over the address text, so no address is skipped on a large table
        devdbotp_db_reset_error();
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- one-time maintenance read of the plugin's own table; the placeholders are generated above, one per network.
        $page = $wpdb->get_results($wpdb->prepare("SELECT ip_text, total_blocks, total_requests, asn FROM %i WHERE total_blocks > 0 AND relay_reset_done = 0 AND ip_text > %s AND asn IN ($marks) ORDER BY ip_text ASC LIMIT 200", array_merge(array($t, $after), $relay)));
        if (!is_array($page) || devdbotp_db_failed()) {
            return false;
        }
        if (!$page) {
            break;
        }
        $blocks = array();
        $net    = array(); // address => the network it was on when its count was read
        $reqs   = array(); // address => its recorded requests
        foreach ($page as $row) {
            $blocks[$row->ip_text] = (int) $row->total_blocks;
            $net[$row->ip_text]    = (int) $row->asn;
            $reqs[$row->ip_text]   = (int) $row->total_requests;
            $after = $row->ip_text;
        }
        $in = implode(',', array_fill(0, count($blocks), '%s'));
        devdbotp_db_reset_error();
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- one-time maintenance read of the plugin's own table; the placeholders are generated above, one per address.
        $events = $wpdb->get_results($wpdb->prepare("SELECT ip_text, asn, detector_labels FROM %i WHERE action IN ('block','would_block') AND ip_text IN ($in)", array_merge(array($e), array_keys($blocks))));
        if (!is_array($events) || devdbotp_db_failed()) {
            return false;
        }
        $dc_only = array(); // address => number of its logged blocks that are the datacenter label alone, on a relay network
        $dc_rep  = array(); // address => number of its logged blocks that are the datacenter label plus "repeat offender"
        $other   = array(); // address => it has a logged block that says anything else, or that cannot be read
        foreach ($events as $ev) {
            $labels = json_decode((string) $ev->detector_labels, true);
            if (!is_array($labels) || !$labels) {
                $other[$ev->ip_text] = 1;
                continue;
            }
            $set = array_flip(array_map('strval', $labels));
            if (array_diff_key($set, $dc + array('repeat_offender' => 1)) || !in_array((int) $ev->asn, $relay, true)) {
                $other[$ev->ip_text] = 1;
            } elseif (isset($set['repeat_offender'])) {
                // Blocked as a repeat offender. Alone it is not in the address's count. With the datacenter label beside
                // it, it is in the count only when "Datacenter traffic" was on Block at that moment, which the log does
                // not say: see below.
                if (array_intersect_key($set, $dc)) {
                    $dc_rep[$ev->ip_text] = (int) ($dc_rep[$ev->ip_text] ?? 0) + 1;
                }
                continue;
            } else {
                $dc_only[$ev->ip_text] = (int) ($dc_only[$ev->ip_text] ?? 0) + 1;
            }
        }
        foreach ($blocks as $ip => $count) {
            // An address that is its own /24 (x.y.z.0) or /48: with "Anonymize IPs" the log files every neighbour's
            // events under it, so its log is not its own. Left alone (the same rule as the privacy export).
            if (isset($other[$ip]) || (function_exists('devdbotp_anonymize_ip') && devdbotp_anonymize_ip($ip) === $ip)) {
                continue;
            }
            $own = (int) ($dc_only[$ip] ?? 0);
            // The datacenter-plus-repeat blocks count as evidence only when the datacenter blocks alone already made
            // the address a repeat offender: then nothing but the datacenter rule is behind the whole count.
            // And only when the log is the complete record: every recorded request was a block, and the logged blocks
            // are exactly that many (a stretch with an anonymized or pruned log leaves a gap, and the address stays).
            if ($own < $count) {
                $rep = (int) ($dc_rep[$ip] ?? 0);
                if ($own < $threshold || $reqs[$ip] !== $count || $own + $rep !== $count) {
                    continue;
                }
            }
            // Only while the count and the network are still the ones that were accounted for.
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- one-time maintenance write to the plugin's own table.
            $done = $wpdb->query($wpdb->prepare("UPDATE %i SET total_blocks = 0, relay_reset_done = 1 WHERE ip_text = %s AND total_blocks = %d AND total_requests = %d AND asn = %d AND relay_reset_done = 0", $t, $ip, $count, $reqs[$ip], $net[$ip]));
            if ($done === false) {
                return false;
            }
            if (!$done) {
                $conflict = true; // the address was visited in between: it is judged again on the next run
            }
        }
    } while (count($page) === 200);
    // The repeat-offender list is rebuilt from the corrected counts, also when nothing changed on this run (an
    // earlier run may have written the counts and failed here).
    if (devdbotp_rebuild_bad_ips() === false || $conflict) {
        return false;
    }
    update_option('devdbotp_relay_blocks_forgotten', 1, false);
    return (bool) get_option('devdbotp_relay_blocks_forgotten');
}

/** One run at a time per site (a database lock). A run that finds the lock taken reports "not done". */
function devdbotp_forget_relay_blocks()
{
    global $wpdb;
    if (get_option('devdbotp_relay_blocks_forgotten')) {
        return true;
    }
    $lock = 'devdbotp_relay_reset_' . md5(DB_NAME . $wpdb->prefix);
    // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- a named lock, no table read.
    if ((string) $wpdb->get_var($wpdb->prepare('SELECT GET_LOCK(%s, 0)', $lock)) !== '1') {
        return false;
    }
    // The daily run can come before any admin page of the new version: the column is added here if it is not there yet.
    $col = function () use ($wpdb) {
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- schema check of the plugin's own table.
        return (bool) $wpdb->get_var($wpdb->prepare('SHOW COLUMNS FROM %i LIKE %s', devdbotp_reputation_table(), 'relay_reset_done'));
    };
    if (!$col()) {
        devdbotp_activate();
    }
    $done = $col() ? devdbotp_forget_relay_blocks_run() : false;
    // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- releases the named lock.
    $wpdb->query($wpdb->prepare('SELECT RELEASE_LOCK(%s)', $lock));
    return $done;
}
// A site that updates by itself has no admin page load: the daily job does the same once (the marker ends it).
add_action('devdbotp_refresh_feeds', 'devdbotp_forget_relay_blocks', 5);

/** True when every table this plugin needs exists and the settings defaults are in. */
function devdbotp_schema_ready()
{
    global $wpdb;
    foreach (array('settings', 'events', 'ip_reputation', 'sessions', 'rules') as $table) {
        $name  = $wpdb->prefix . 'devdbotp_' . $table;
        $found = $wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s', $wpdb->esc_like($name)));
        if (!is_string($found) || 0 !== strcasecmp($found, $name)) {
            return false;
        }
    }
    return (int) $wpdb->get_var("SELECT COUNT(*) FROM {$wpdb->prefix}devdbotp_settings") > 0;
}

/** Builds before 1.0.1 wrote an early-block mu-plugin and a Safe Mode flag file; remove them once (never through a link).
 *  Also on admin_init: an update through the plugin screen re-runs no activation hook, and the old file must not keep enforcing. */
add_action('admin_init', function () {
    $mu   = (defined('WPMU_PLUGIN_DIR') ? WPMU_PLUGIN_DIR : WP_CONTENT_DIR . '/mu-plugins') . '/devdbotp-hotpath.php';
    $flag = WP_CONTENT_DIR . '/devdome-bp-safe' . (is_multisite() ? '-' . (int) get_current_blog_id() : '') . '.flag';
    if (current_user_can('activate_plugins') && (file_exists($mu) || file_exists($flag))) {
        devdbotp_remove_old_hot_files();
    }
});
function devdbotp_remove_old_hot_files()
{
    $dir   = defined('WPMU_PLUGIN_DIR') ? WPMU_PLUGIN_DIR : WP_CONTENT_DIR . '/mu-plugins';
    $files = array_merge(array($dir . '/devdbotp-hotpath.php'), (array) glob(WP_CONTENT_DIR . '/devdome-bp-safe*.flag'));
    foreach ($files as $f) {
        if (is_string($f) && file_exists($f) && !is_link($f) && !is_link(dirname($f))) {
            wp_delete_file($f);
        }
    }
}

function devdbotp_deactivate()
{
    if (is_multisite() && function_exists('devdbotp_for_each_site') && !empty($GLOBALS['devdbotp_network_deactivating'])) {
        devdbotp_for_each_site(function () {
            wp_unschedule_hook('devdbotp_refresh_feeds');
            wp_unschedule_hook('devdbotp_kb_sync');
            wp_unschedule_hook('devdbotp_kb_push_event');
        });
    }
    // Non-destructive: settings + stats survive a toggle. Only clear schedules.
    wp_unschedule_hook('devdbotp_refresh_feeds');
    wp_unschedule_hook('devdbotp_kb_sync');
    wp_unschedule_hook('devdbotp_kb_push_event');
    devdbotp_remove_old_hot_files(); // a 1.0.0 early-block file must never enforce while the plugin is off
    wp_cache_flush_group('devdbotp'); // this plugin's own entries only (WP 6.1+; the plugin requires 6.2)
}

