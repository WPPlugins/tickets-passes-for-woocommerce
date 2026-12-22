<?php 
defined('ABSPATH') or die('No script kiddies please!'); 
    /*
     *  Plugin Name: Tickets & Passes for WooCommerce – QR Code Tickets & Check-in
     *  Description: Sell tickets, timeslot bookings and passes with WooCommerce, and check visitors in at the door with a built-in QR scanner.
     *  Version: 2.1.5
     *  Requires at least: 6.5
     *  Requires PHP: 8.0
     *  Requires Plugins: woocommerce
     *  WC requires at least: 7.1
     *  WC tested up to: 11.2
     *  Author: Magnus V.
     *  Text Domain: tickets-passes-for-woocommerce
     *  Domain Path: /languages
     *  License: GPLv2 or later
     *  License URI: https://www.gnu.org/licenses/gpl-2.0.html
    */

    // Derived from __FILE__, never from a hardcoded folder name: a site owner (or
    // wordpress.org) can install this under any directory. DIR and URL carry a trailing slash.
    define('TPFW_PLUGIN_FILE', __FILE__);
    define('TPFW_PLUGIN_DIR',  plugin_dir_path(__FILE__));
    define('TPFW_PLUGIN_URL',  plugin_dir_url(__FILE__));

    // Keep in step with the Version: header above - asset cache-busting keys off it.
    define('TPFW_VERSION', '2.1.5');

    // Bump to force a one-time rewrite flush on existing sites. See tpfw_maybe_flush_rewrites().
    // 4: the My Account endpoints gained the plugin prefix (/pass -> /tpfw-pass).
    // 5: /checkin registered as an alias of /check-in/.
    define('TPFW_REWRITE_VERSION', '5');

    // Language packs from wordpress.org load on their own and are looked at first, so this call
    // only matters for the translations shipped in /languages - a locale the plugin carries but
    // translate.wordpress.org has no pack for yet gets nothing without it.
    add_action('init', 'tpfw_load_textdomain');

    /**
     * Loads the /languages translations shipped in the plugin, as a named callback so other
     * code can unhook it if it ever needs to.
     *
     * @return void
     */
    function tpfw_load_textdomain()
    {
        load_plugin_textdomain('tickets-passes-for-woocommerce', false, dirname(plugin_basename(__FILE__)).'/languages');
    }

    /**
     * Whether WooCommerce is loaded.
     *
     * WooCommerce loads on 'plugins_loaded', so by 'init' - where this is checked - its
     * class exists if and only if WooCommerce is active. Unlike is_plugin_active() this
     * works identically on the front end and in wp-admin, and needs no extra include.
     *
     * @return bool
     */
    function tpfw_is_woocommerce_active()
    {
        return class_exists('WooCommerce');
    }

    add_action('before_woocommerce_init', 'tpfw_declare_woocommerce_compatibility');
    /**
     * Declares HPOS and Cart/Checkout Blocks compatibility.
     *
     * The plugin already is HPOS-safe - orders are only ever touched through wc_get_order()
     * and $oOrder->get_meta(), never get_post_meta() or a wp_posts query - but without this
     * declaration WooCommerce lists it as incompatible and refuses to let the site owner
     * turn HPOS on. 'before_woocommerce_init' is the only point the declaration is read.
     *
     * @return void
     */
    function tpfw_declare_woocommerce_compatibility()
    {
        if(!class_exists(\Automattic\WooCommerce\Utilities\FeaturesUtil::class))
        {
            return;
        }

        \Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility('custom_order_tables', TPFW_PLUGIN_FILE, true);
        \Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility('cart_checkout_blocks', TPFW_PLUGIN_FILE, true);
    }

    add_action('admin_init', 'tpfw_check_woocommerce_still_active');
    /**
     * Safety net for WooCommerce being deactivated after this plugin was already running.
     *
     * Deactivates this plugin and explains why, rather than leaving it active to fatal on
     * the next WC_Product or WC_Order reference.
     *
     * Not when it is network-active: deactivate_plugins() would take it off the network-wide
     * list, so one subsite without WooCommerce would stop issuance and scanning on every site.
     * tpfw_init_plugin() already boots nothing on a site without WooCommerce, so that site only
     * gets a notice.
     *
     * Untrusted: nothing from the request decides the deactivation; it rests on WordPress's own
     * active-plugin lists and whether WooCommerce's class is loaded.
     *
     * @return void
     */
    function tpfw_check_woocommerce_still_active()
    {
        if(!is_plugin_active(plugin_basename(__FILE__)) || tpfw_is_woocommerce_active())
        {
            return;
        }

        if(is_multisite() && is_plugin_active_for_network(plugin_basename(__FILE__)))
        {
            add_action('admin_notices', 'tpfw_woocommerce_missing_site_notice');
            return;
        }

        deactivate_plugins(plugin_basename(__FILE__));
        add_action('admin_notices', 'tpfw_woocommerce_missing_notice');

        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only input used to decide what to display; no state is changed.
        if(isset($_GET['activate']))
        {
            unset($_GET['activate']);
        }
    }

    /**
     * Admin notice explaining the automatic deactivation above.
     *
     * @return void
     */
    function tpfw_woocommerce_missing_notice()
    {
        ?>
        <div class="notice notice-error">
            <p><?php esc_html_e('Tickets & Passes for WooCommerce requires WooCommerce to be installed and active. It has been deactivated.', 'tickets-passes-for-woocommerce'); ?></p>
        </div>
        <?php
    }

    /**
     * Per-site notice for a network-active plugin on a site where WooCommerce is not active.
     *
     * @return void
     */
    function tpfw_woocommerce_missing_site_notice()
    {
        ?>
        <div class="notice notice-error">
            <p><?php esc_html_e('Tickets & Passes for WooCommerce is network-active but does nothing on this site, because WooCommerce is not active here. Activate WooCommerce on this site to use it.', 'tickets-passes-for-woocommerce'); ?></p>
        </div>
        <?php
    }

    require_once dirname(__FILE__).'/class--main.php';
    require_once dirname(__FILE__).'/inc/db-installer/class--db-installer.php';

    register_activation_hook(__FILE__, 'tpfw_activate_plugin');
    /**
     * Activation hook: verifies WooCommerce and installs the database tables.
     *
     * Deliberately does NOT flush rewrite rules. Activation runs from the plugins.php
     * request, where WordPress only includes this file long after 'init' has fired - so none
     * of the plugin's rules or endpoints exist yet and flushing here persisted a rule set
     * with /check-in/ missing, leaving the scanner 404ing until permalinks were resaved by
     * hand. Clearing the version option instead defers the flush to the next request, where
     * 'init' has run. See tpfw_maybe_flush_rewrites().
     *
     * Tables, options and the upload folder are per site, so a network activation sets up every
     * site, as the deactivation hook cleans up every site. Untrusted: nothing - $network_wide
     * comes from core, and the site ids from get_sites().
     *
     * @param bool $network_wide Whether the plugin is being activated for the whole network.
     * @return void
     */
    function tpfw_activate_plugin($network_wide = false)
    {
        if(!tpfw_is_woocommerce_active())
        {
            deactivate_plugins(plugin_basename(__FILE__));
            wp_die(
                esc_html__('Tickets & Passes for WooCommerce requires WooCommerce to be installed and active.', 'tickets-passes-for-woocommerce'),
                esc_html__('Plugin activation error', 'tickets-passes-for-woocommerce'),
                ['back_link' => true]
            );
        }

        if(!is_multisite() || !$network_wide)
        {
            $bInstalled = tpfw_activate_site();
        }
        else
        {
            // The plugin cannot run without WooCommerce, so every site must have it before any is set up.
            $aMissingWooCommerce = array();
            foreach(get_sites(array('fields' => 'ids', 'number' => 0)) as $iSiteID)
            {
                switch_to_blog($iSiteID);
                if(!is_plugin_active('woocommerce/woocommerce.php'))
                {
                    $aMissingWooCommerce[] = get_bloginfo('name') . ' (#' . $iSiteID . ')';
                }
                restore_current_blog();
            }
            if(!empty($aMissingWooCommerce))
            {
                deactivate_plugins(plugin_basename(__FILE__), false, true);
                wp_die(
                    esc_html(sprintf(
                        /* translators: %s: comma-separated list of sites */
                        __('Tickets & Passes for WooCommerce could not be network activated because WooCommerce is not active on: %s. Activate it on those sites, or activate this plugin on single sites.', 'tickets-passes-for-woocommerce'),
                        implode(', ', $aMissingWooCommerce)
                    )),
                    esc_html__('Plugin activation error', 'tickets-passes-for-woocommerce'),
                    ['back_link' => true]
                );
            }

            // Every site is set up even after one fails, and the activation still fails closed.
            $bInstalled = true;
            foreach(get_sites(array('fields' => 'ids', 'number' => 0)) as $iSiteID)
            {
                switch_to_blog($iSiteID);
                $bInstalled = tpfw_activate_site() && $bInstalled;
                restore_current_blog();
            }
        }

        if(!$bInstalled)
        {
            deactivate_plugins(plugin_basename(__FILE__));
            wp_die(
                esc_html__('Tickets & Passes for WooCommerce could not create its database tables or upload folder, so it has not been activated. Check the server error log and the uploads folder permissions, then try again.', 'tickets-passes-for-woocommerce'),
                esc_html__('Plugin activation error', 'tickets-passes-for-woocommerce'),
                ['back_link' => true]
            );
        }
    }

    /**
     * Activation setup for the current site.
     *
     * @return bool False when the database tables could not be created.
     */
    function tpfw_activate_site()
    {
        // The constructor runs the pass; schema_is_current() then reports whether it landed. A
        // second maybe_install() here would return the cached "yes" of a first pass that failed.
        // Activation is the owner's explicit retry, so it skips the failed-install backoff.
        delete_transient(TPFW_DB_Installer::RETRY_BACKOFF);
        new TPFW_DB_Installer();
        if(!TPFW_DB_Installer::schema_is_current())
        {
            return false;
        }

        // Defers the rewrite flush to the next request - see the note above.
        delete_option('tpfw_rewrite_version');

        // WP-Cron dropped any delayed erasure that fell due while the plugin was off. The search for
        // those runs in cron, not here: see TPFW_Privacy::requeue_ended_order_passes(). An hour from
        // now, because the plugin only counts as active once every site has been through here.
        wp_schedule_single_event(time() + 3600, 'tpfw_requeue_ended_order_passes');

        // Creates the randomised upload base and its guard files up front, so the first customer
        // order is not the thing that discovers the folder cannot be written.
        require_once dirname(__FILE__).'/inc/functions/class--functions.php';
        $oFunctions = new TPFW_Functions('tpfw');
        foreach(array_keys(TPFW_Functions::FILE_TYPE_FOLDERS) as $sFileType)
        {
        	$sDir = $oFunctions->get_upload_dir_for_type($sFileType);
        	// Tickets cannot be issued without a writable QR folder; the others are made again on demand.
        	if($sFileType === 'qr' && !wp_is_writable($sDir)) return false;
        }
        return true;
    }

    register_deactivation_hook(__FILE__, 'tpfw_deactivate_plugin');
    /**
     * Deactivation hook: clears scheduled work and drops the rewrite rules.
     *
     * Both events recur, so without this they stay in the cron array firing at a hook
     * nothing listens to, and start up again on reactivation regardless of settings.
     *
     * Cron, Action Scheduler and the options are per site, so a network deactivation runs the
     * cleanup on every site, as uninstall.php does.
     *
     * @param bool $network_wide Whether the plugin is being deactivated for the whole network.
     * @return void
     */
    function tpfw_deactivate_plugin($network_wide = false)
    {
        if(!is_multisite() || !$network_wide)
        {
            tpfw_deactivate_site();
            return;
        }

        foreach(get_sites(array('fields' => 'ids', 'number' => 0)) as $iSiteID)
        {
            switch_to_blog($iSiteID);
            tpfw_deactivate_site(true);
            restore_current_blog();
        }
    }

    /**
     * Deactivation cleanup for the current site.
     *
     * @param bool $bSwitched Whether this runs inside switch_to_blog().
     * @return void
     */
    function tpfw_deactivate_site($bSwitched = false)
    {
        wp_clear_scheduled_hook('tpfw_hourly_create_recurring_timeslots_cronjob');
        wp_clear_scheduled_hook('tpfw_minute_delete_expired_reservations_cronjob');
		// A redraw is abandoned on deactivation. Already written QR files remain, and a
		// manager can explicitly start a new run after reactivation. Batches carry args, so
		// these are the any-args forms - see uninstall.php.
		wp_unschedule_hook('tpfw_qr_redraw_batch');
		if(function_exists('as_unschedule_all_actions'))
			as_unschedule_all_actions('tpfw_qr_redraw_batch');
		delete_option('tpfw_qr_redraw_jobs');

        // The My Account endpoints and /check-in/ are gone now; drop the rules that point
        // at them so those URLs 404 cleanly instead of resolving to nothing. Inside
        // switch_to_blog() $wp_rewrite still holds the original site's rules, so a flush there
        // would write them into this site; and on this request our own rules are still
        // registered, so a flush would store them again. Deleting the option makes the next
        // request rebuild the site's rules without ours.
        delete_option('rewrite_rules');
    }

    add_action('wp_loaded', 'tpfw_maybe_flush_rewrites', 99);
    /**
     * Flushes rewrite rules once per TPFW_REWRITE_VERSION bump.
     *
     * Hooked late on 'wp_loaded' - after every 'init' callback - so both the scanner's
     * add_rewrite_rule() and the My Account add_rewrite_endpoint() calls have already run.
     * Doing this inside any one class would flush before the classes constructed after it
     * had registered anything.
     *
     * Not while WooCommerce is inactive: tpfw_init_plugin() registered no rules then, and storing
     * the version would keep the scanner and My Account URLs 404ing once WooCommerce is enabled.
     *
     * @return void
     */
    function tpfw_maybe_flush_rewrites()
    {
        if(!tpfw_is_woocommerce_active() || get_option('tpfw_rewrite_version') === TPFW_REWRITE_VERSION)
        {
            return;
        }

        flush_rewrite_rules();
        update_option('tpfw_rewrite_version', TPFW_REWRITE_VERSION);
    }

    global $tpfw_oMain;
    add_action('init', 'tpfw_init_plugin', 20);
    /**
     * Boots the plugin on 'init', once WooCommerce is known to be present.
     *
     * @return void
     */
    function tpfw_init_plugin()
    {
        if(!tpfw_is_woocommerce_active())
        {
            return;
        }

        global $tpfw_oMain;
        $tpfw_oMain = new TPFW_Main();
    }
