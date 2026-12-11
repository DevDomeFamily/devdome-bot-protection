<?php
/**
 * WordPress privacy tools: personal data exporter + eraser for the events table, and the suggested
 * privacy policy text.
 *
 * Events carry no user id. WordPress asks by e-mail address, and the only addresses WordPress itself
 * knows for a person are the comment author IPs stored with that e-mail (or that user's comments).
 * An address is not a person (it can be shared), so nothing is exported or erased by address: the eraser reports
 * the rows it found as kept.
 * No comment IPs = nothing to do.
 */

defined('ABSPATH') || exit;

add_filter('wp_privacy_personal_data_exporters', 'devdbotp_privacy_register_exporter');
function devdbotp_privacy_register_exporter($exporters)
{
    $exporters['devdome-bot-protection'] = array(
        'exporter_friendly_name' => __('DevDome Bot Protection', 'devdome-bot-protection'),
        'callback'               => 'devdbotp_privacy_exporter',
    );
    return $exporters;
}

// FIRST IN THE LIST, registered last: WordPress runs the erasers in list order, and its own comment eraser blanks the
// e-mail address and the IP address of the person's comments. Run after it, this eraser found no address any more,
// said "done" and left every record behind.
add_filter('wp_privacy_personal_data_erasers', 'devdbotp_privacy_register_eraser', PHP_INT_MAX);
function devdbotp_privacy_register_eraser($erasers)
{
    $erasers = is_array($erasers) ? $erasers : array();
    unset($erasers['devdome-bot-protection']);
    return array('devdome-bot-protection' => array(
        'eraser_friendly_name' => __('DevDome Bot Protection', 'devdome-bot-protection'),
        'callback'             => 'devdbotp_privacy_eraser',
    )) + $erasers;
}

/** The IP addresses WordPress knows for this e-mail address: comment author IPs. */
function devdbotp_privacy_ips_for_email($email)
{
    global $wpdb;
    $email = trim((string) $email);
    if ('' === $email) {
        return array();
    }
    devdbotp_db_reset_error(); // records a pending error first, then clears (never hides an earlier failure)
    $user    = get_user_by('email', $email);
    if (devdbotp_db_failed()) {
        return null; // the user lookup failed: "no such user" is not known, the caller reports it
    }
    $user_id = $user ? (int) $user->ID : 0;
    if ($user_id > 0) {
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- one-off privacy request.
        $ips = $wpdb->get_col($wpdb->prepare("SELECT DISTINCT comment_author_IP FROM {$wpdb->comments} WHERE (comment_author_email = %s OR user_id = %d) AND comment_author_IP <> ''", $email, $user_id));
    } else {
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- one-off privacy request.
        $ips = $wpdb->get_col($wpdb->prepare("SELECT DISTINCT comment_author_IP FROM {$wpdb->comments} WHERE comment_author_email = %s AND comment_author_IP <> ''", $email));
    }
    if (!is_array($ips) || (isset($wpdb->last_error) && '' !== (string) $wpdb->last_error)) {
        return null; // the lookup failed: the caller reports it instead of finishing with nothing
    }
    $out = array();
    foreach ((array) $ips as $ip) {
        $ip = trim((string) $ip);
        if ('' !== $ip && filter_var($ip, FILTER_VALIDATE_IP)) {
            // Exact addresses only: a row shortened by Anonymize IPs (a /24 or /48) covers several visitors and is never one
            // person's export. An address that IS its own prefix (x.y.z.0, a bare /48) cannot be told from such a row, so it
            // is left out too: the rare visitor on a .0 host gets no export rather than another visitor's (Codex 1.0.4 rounds 1-2).
            if (function_exists('devdbotp_anonymize_ip') && devdbotp_anonymize_ip($ip) === $ip) {
                continue;
            }
            $out[] = $ip;
        }
    }
    return array_values(array_unique($out));
}

/**
 * NOTHING IS EXPORTED. The records carry an IP address and no person: an address is shared (an office, a campus, a
 * mobile carrier), and an export by the address of somebody's comments handed that person the paths, times and browsers
 * of everybody behind it. Nothing in the tables can prove which rows are the requester's, so none are sent.
 */
function devdbotp_privacy_exporter($email_address, $page = 1)
{
    return array('data' => array(), 'done' => true);
}

/**
 * NOTHING IS ERASED BY ADDRESS, for the same reason: the rows of the addresses this person commented from may be
 * another visitor's, and they are the site's record of attacks from that address. When such rows exist the request is
 * told so (kept, why, and when they go by themselves); it still finishes, so WordPress can complete the erasure.
 */
function devdbotp_privacy_eraser($email_address, $page = 1)
{
    global $wpdb;
    $result = array('items_removed' => false, 'items_retained' => false, 'messages' => array(), 'done' => true);
    $ips    = devdbotp_privacy_ips_for_email($email_address);
    if ($ips === null) {
        $result['items_retained'] = true;
        $result['messages'][]     = __('DevDome Bot Protection could not look up the addresses for this request: the database query failed.', 'devdome-bot-protection');
        return $result;
    }
    if (!$ips) {
        return $result;
    }
    $marks = implode(',', array_fill(0, count($ips), '%s'));
    $found = 0;
    foreach (array('devdbotp_events', 'devdbotp_ip_reputation', 'devdbotp_sessions') as $table) {
        $t = $wpdb->prefix . $table;
        // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- internal table name; the placeholders are built from the address count.
        $c = $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM $t WHERE ip_text IN ($marks)", $ips));
        if (null === $c) { // the table could not be read: "no rows" is not known
            $result['items_retained'] = true;
            $result['messages'][]     = __('DevDome Bot Protection could not check all of its tables for this request: a database query failed.', 'devdome-bot-protection');
            return $result;
        }
        $found += (int) $c;
    }
    // The behavioural flag list holds full addresses too.
    $beh = devdbotp_get_setting('bp_behavior_ips', array());
    if (is_array($beh) && array_intersect_key($beh, array_flip($ips))) {
        $found++;
    }
    if ($found > 0) {
        $result['items_retained'] = true;
        $result['messages'][]     = sprintf(
            /* translators: 1 and 2: the number of days security records are kept (the same number). */
            __('DevDome Bot Protection keeps its security records by IP address only. An address can be shared by several people, so the records of the addresses this person commented from cannot be shown to belong to them and were kept. They are removed automatically: a logged request %1$d days after it was made, the other records of an address after %2$d days without new activity from it.', 'devdome-bot-protection'),
            (int) devdbotp_retention_days(),
            (int) devdbotp_retention_days()
        );
    }
    return $result;
}

add_action('admin_init', 'devdbotp_privacy_policy_content');
function devdbotp_privacy_policy_content()
{
    if (!function_exists('wp_add_privacy_policy_content')) {
        return;
    }
    $days = devdbotp_retention_days();
    $text = '<p>' . esc_html__('This site uses DevDome Bot Protection to detect and block harmful automated traffic. When a request is identified as a bot or is blocked, the plugin stores the IP address, the requested path and the user agent of that request in this site\'s own database. Requests from normal visitors are not logged.', 'devdome-bot-protection') . '</p>'
        /* translators: %d is the number of days events are kept. */
        . '<p>' . esc_html(sprintf(__('These log entries are kept for %d days and are then deleted automatically. The plugin also keeps, for the same period, a per-address record of repeated bad requests (the address, when it was first and last seen, its country and network) and short visit sessions of visitors (a random session id, the address, country, network, page count) used to tell people from automated browsers. Daily and hourly totals contain no addresses.', 'devdome-bot-protection'), $days)) . '</p>'
        . '<p>' . esc_html__('The plugin has an Anonymize IPs option. When it is on, IP addresses are shortened before they are stored (the last part of an IPv4 address is removed, an IPv6 address is cut to its first 48 bits), so a stored address no longer points to one person. The per-address record of repeated bad requests and the enforcement lists can still hold full addresses.', 'devdome-bot-protection') . '</p>';
    wp_add_privacy_policy_content(__('DevDome Bot Protection', 'devdome-bot-protection'), wp_kses_post($text));
}
