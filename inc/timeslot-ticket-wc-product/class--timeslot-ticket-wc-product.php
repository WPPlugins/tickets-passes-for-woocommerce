<?php
defined('ABSPATH') or die('No script kiddies please!');

/**
 * The "Timeslot Ticket" WooCommerce product type.
 *
 * A timeslot ticket is a ticket bound to one bookable slot. Slots live in {prefix}timeslots,
 * each with its own start/end and available_slots capacity, and can be generated in series
 * from a row in {prefix}timeslots_recurring. The customer picks a slot on the product page
 * before adding to the cart; each paid line produces one row per quantity in
 * {prefix}timeslot_tickets with its own QR code, and check-ins land in
 * {prefix}timeslot_tickets_stats.
 *
 * Products may optionally use reservations: picking a slot writes a time-limited row in
 * {prefix}timeslot_reservations that counts against the slot's capacity, so two customers
 * cannot hold the last seat at once. Expired reservations are swept out of the cart on every
 * path that leads to checkout - see load_settings_dependencies().
 *
 * All of these tables are soft deleted (a non-null `deleted` timestamp) rather than purged,
 * so cancelling and reinstating an order keeps the customer's original QR codes working.
 */
require_once dirname(__FILE__) . '/../product-type/class--product-type.php';

class TPFW_Timeslot_Ticket_WC_Product extends TPFW_Product_Type
{
	protected $sType         = 'timeslot';
	protected $sTable        = 'tpfw_timeslot_tickets';
	protected $sStatsTable   = 'tpfw_timeslot_tickets_stats';
	protected $sMetaPrefix   = '_tpfw_timeslot_';
	protected $sProductClass = 'TPFW_Product_Timeslot_Ticket';
	protected $sLineIDMetaPrefix = 'tpfw_timeslot_ticket_id_';
	protected $sEnableKey    = 'bEnableTimeslotProduct';

	/** @var string Datepicker init JS built by the add-to-cart template, attached on 'wp_footer'. */
	protected $sTimeslotDatepickerJS = '';

	/**
	 * @var array<string,true> Reservations tpfw_timeslot_ticket_add_to_cart_action() wrote in this
	 *                         request whose cart line WooCommerce has not confirmed yet. Any still
	 *                         here at shutdown were refused after the write, and are released.
	 */
	protected $aUnconfirmedReservationIDs = array();

	/** Remaining places at or below which a timeslot is flagged as nearly full on the product page. */
	const LOW_SPOTS_THRESHOLD = 3;

	/** Most weeks ahead "Recurring Future" accepts; a series never runs past next year's last week. */
	const RECURRING_FUTURE_MAX_WEEKS = 106;

	/**
	 * Registers every WordPress/WooCommerce hook this class owns.
	 *
	 * Called once from the constructor; nothing else in the class registers hooks, so this
	 * is the single place to look for what the Timeslot Ticket product type reacts to.
	 *
	 * @return void
	 */
	protected function load_settings_dependencies()
	{
		add_action('admin_enqueue_scripts',                                         array($this, 'enqueue_script_admin'));
        add_action('wp_enqueue_scripts',                                            array($this, 'tpfw_enqueue_timeslot_datepicker'));

        // Product type registration and the product editor panels.
        add_filter('product_type_selector',                                         array($this, 'tpfw_add_timeslot_ticket_tpfw_product_type'));
        add_filter('woocommerce_product_class',                                     array($this, 'tpfw_woocommerce_timeslot_ticket_product_class'),      10, 3);
        // Priority 9999 so the show_if_/hide_if_ classes are appended after every other
        // extension has finished adding its own tabs.
        add_filter('woocommerce_product_data_tabs',                                 array($this, 'tpfw_woocommerce_timeslot_ticket_data_tabs'),          9999);
        add_filter('woocommerce_product_data_tabs',                                 array($this, 'tpfw_timeslot_ticket_product_tab'));
        add_action('woocommerce_product_data_panels',                               array($this, 'tpfw_wc_timeslot_ticket_settings_general_tab_content'));
        add_action('woocommerce_product_data_panels',                               array($this, 'tpfw_wc_timeslot_ticket_settings_qr_tab_content'));
        add_action('woocommerce_process_product_meta_tpfw-timeslot-ticket',              array($this, 'tpfw_wc_timeslot_settings_tab_save'));
        add_action('woocommerce_process_product_meta_tpfw-timeslot-ticket',              array($this, 'tpfw_wc_timeslot_qr_tab_save'));

        // Product page: the timeslot picker and the add-to-cart form for this type.
        add_action("woocommerce_tpfw-timeslot-ticket_add_to_cart",                       array($this, "tpfw_woocommerce_timeslot_ticket_add_to_cart"));
        add_filter('woocommerce_before_add_to_cart_button',                         array($this, 'tpfw_timeslot_ticket_product_html'));

        // Cart and order line: validate, carry the chosen timeslot along, display it.
        add_filter('woocommerce_add_to_cart_validation',                            array($this, 'tpfw_timeslot_ticket_add_to_cart_validation'),         10, 6);
        add_filter('woocommerce_add_cart_item_data',                                array($this, 'tpfw_timeslot_ticket_add_to_cart_action'),             10, 4);
        add_action('woocommerce_add_to_cart',                                     array($this, 'confirm_timeslot_cart_reservation'),                 10, 6);
        add_action('shutdown',                                                    array($this, 'release_unconfirmed_timeslot_reservations'),      20);
        add_filter('woocommerce_get_item_data',                                     array($this, 'tpfw_display_timeslot_ticket_meta_data'),              10, 2);
        add_action('woocommerce_checkout_create_order_line_item',                   array($this, 'tpfw_add_timeslot_ticket_meta_to_order_line'),         10, 4);
        // Stored reservation_time meta stays a raw timestamp; this only formats it for display.
        add_filter('woocommerce_order_item_display_meta_value',                     array($this, 'tpfw_format_reservation_time_order_item_meta'),        10, 2);

        // Reservations: sweep expired ones out of the cart on every path that can reach checkout.
        add_action('woocommerce_checkout_init',                                     array($this, 'tpfw_remove_expired_timeslot_ticket_reservations'));
        add_action('woocommerce_cart_updated',                                      array($this, 'tpfw_remove_expired_timeslot_ticket_reservations'));
        // WC_Cart::check_cart_items() is what both classic checkout (WC_Checkout::process_checkout())
        // and the Store API/Blocks checkout run right before creating the order - a wc_add_notice('error')
        // raised here (same function the cart/checkout page render already uses) stops the order the same
        // way an out-of-stock notice would, instead of only catching expiry on the render before it.
        add_action('woocommerce_check_cart_items',                                  array($this, 'tpfw_remove_expired_timeslot_ticket_reservations'));
        // Then re-check what is left (slot, sales window, capacity), so a line issuance would refuse never gets paid for.
        add_action('woocommerce_check_cart_items',                                  array($this, 'tpfw_revalidate_timeslot_cart_items'),                 20);

        // Release a reservation the moment its cart item goes, rather than waiting for expiry.
        add_action('woocommerce_cart_item_removed',                                 array($this, 'tpfw_delete_reservation_on_cart_item_removed'),        10, 2);
 add_action('woocommerce_remove_cart_item_from_session',                     array($this, 'tpfw_delete_reservation_on_session_drop'),           10, 2);
        // Extend the reservation once an order exists - one hook per checkout flavour.
        add_action('woocommerce_store_api_checkout_order_processed',                array($this, 'tpfw_reservation_time_added_woocommerce_new_order'),   10, 1); //Block style WC
        add_action('woocommerce_checkout_order_created',                            array($this, 'tpfw_reservation_time_added_woocommerce_new_order'),   10, 1); //Classic WC

        // Lock the quantity in the cart. The first two cover the classic Cart page (its markup and
        // its update-cart POST); the Mini Cart drawer and Cart/Checkout blocks go through the Store
        // API, whose per-line quantity limits the last three pin to the booked quantity. Not
        // is_sold_individually(): the Store API checkout rejects any such line with quantity > 1.
        add_filter('woocommerce_cart_item_quantity',                                array($this, 'tpfw_timeslot_disable_cart_item_quantity'),            10, 3);
        add_filter('woocommerce_update_cart_validation',                            array($this, 'tpfw_timeslot_refuse_cart_quantity_update'),           10, 4);
        add_filter('woocommerce_store_api_product_quantity_editable',               array($this, 'tpfw_timeslot_store_api_quantity_editable'),           10, 3);
        add_filter('woocommerce_store_api_product_quantity_minimum',                array($this, 'tpfw_timeslot_store_api_quantity_limit'),              10, 3);
        add_filter('woocommerce_store_api_product_quantity_maximum',                array($this, 'tpfw_timeslot_store_api_quantity_limit'),              10, 3);

        // AJAX. All admin-only except the check-in, which a customer may also run against
        // their own ticket from My Account.
        add_action('wp_ajax_tpfw_ajax_get_recurring_timeslot_children',                  array($this, 'ajax_get_recurring_timeslot_children_callback'));
        add_action('wp_ajax_tpfw_ajax_force_recurring_timeslot_children',                array($this, 'ajax_force_recurring_timeslot_children_callback'));
        add_action('wp_ajax_tpfw_ajax_delete_timeslot',                                  array($this, 'ajax_delete_timeslot_callback'));
        add_action('wp_ajax_tpfw_ajax_delete_recurring_timeslot_children',               array($this, 'ajax_delete_recurring_timeslot_children_callback'));
		add_action('wp_ajax_tpfw_ajax_settings_preview_timeslot_qr',                     array($this, 'ajax_settings_preview_timeslot_qr_callback'));
        add_action('wp_ajax_tpfw_ajax_checkin_timeslot',                                 array($this, 'ajax_checkin_timeslot_callback'));
    }

    /**
     * Loads the product-edit assets, but only on the WooCommerce product editor.
     *
     * The screen check keeps the timeslot table, QR uploader and colour pickers off every other
     * admin page. TPFW_VERSION is used as the version so a release busts the browser cache.
     *
     * @return void
     */
    public function enqueue_script_admin()
    {
        global $pagenow;        
		// Only the product editor: the old $pagenow + $_GET test also matched every post and page edit screen.
		$oScreen = function_exists('get_current_screen') ? get_current_screen() : null;
		if($oScreen && $oScreen->base === 'post' && $oScreen->post_type === 'product')
		{
            // air-datepicker's own default locale isn't English, so this is passed through
            // explicitly (reusing WordPress core's own already-translated month/weekday
            // names via $wp_locale, the same source WP's own admin date pickers use) rather
            // than hardcoding English or duplicating translation strings this plugin doesn't
            // otherwise need.
            global $wp_locale;
            $aDatepickerDays      = array();
            $aDatepickerDaysShort = array();
            $aDatepickerDaysMin   = array();
            foreach($wp_locale->weekday as $sDayName)
            {
                $aDatepickerDays[]      = $sDayName;
                $aDatepickerDaysShort[] = $wp_locale->weekday_abbrev[$sDayName];
                $aDatepickerDaysMin[]   = $wp_locale->weekday_initial[$sDayName];
            }

            $aParams = array
            (
                'aNonces'                          => $this->oFunctions->get_ajax_nonces(array('ajax_delete_recurring_timeslot_children', 'ajax_delete_timeslot', 'ajax_force_recurring_timeslot_children', 'ajax_get_recurring_timeslot_children', 'ajax_settings_preview_timeslot_qr')),
                'sSiteURL'                          => site_url(),
                'sSiteNow'                          => current_time('mysql'),
                'oCalendarText'                     => $this->oFunctions->get_calendar_text(),
                'aDatepickerLocale'             => array
                (
                                                        'days'        => $aDatepickerDays,
                                                        'daysShort'   => $aDatepickerDaysShort,
                                                        'daysMin'     => $aDatepickerDaysMin,
                                                        'months'      => array_values($wp_locale->month),
                                                        'monthsShort' => array_values($wp_locale->month_abbrev),
                                                        'today'       => __('Today', 'tickets-passes-for-woocommerce'),
                                                        'clear'       => __('Clear', 'tickets-passes-for-woocommerce'),
                ),
                'aTranslations'                => array
                (
                    'sInsertQRLogo'                   => __('Upload/Insert Logo', 'tickets-passes-for-woocommerce'),
                    'sUseSelected'                    => __('Use Selected', 'tickets-passes-for-woocommerce'),
                    'sConfirmCancelRecurringTimeslot' => __('Accepting, will also cancel the recurring timeslot, its timeslots that have not started and their tickets. Timeslots that have already started stay as they are', 'tickets-passes-for-woocommerce'),
                    'sConfirmCancelTimeslot'          => __('Accepting, will cancel the timeslot and also cancel all its connected tickets', 'tickets-passes-for-woocommerce'),
                    // Deleting a timeslot cancels its tickets, so a delete that quietly did
                    // nothing was the worst possible outcome: the row vanished from the screen on
                    // some paths and the shop owner had no reason to check.
                    'sActionFailed'                   => __('The action could not be completed. Please try again.', 'tickets-passes-for-woocommerce'),
                    'sPreviewFailed'                  => __('The preview could not be generated. Please try again.', 'tickets-passes-for-woocommerce'),
                    // The timeslot list rewrites its own labels as rows are added, dated and filtered,
                    // so the sentences it builds have to come from PHP to stay translatable.
                    'sOnSale'                         => __('On sale', 'tickets-passes-for-woocommerce'),
                    'sSoldOut'                        => __('Sold out', 'tickets-passes-for-woocommerce'),
                    'sPast'                           => __('Past', 'tickets-passes-for-woocommerce'),
                    /* translators: %d: number of places still available. */
                    'sPlacesLeft'                     => __('%d left', 'tickets-passes-for-woocommerce'),
                    /* translators: %d: number of timeslots. */
                    'sTimeslotCount'                  => __('%d timeslot', 'tickets-passes-for-woocommerce'),
                    /* translators: %d: number of timeslots. */
                    'sTimeslotCountPlural'            => __('%d timeslots', 'tickets-passes-for-woocommerce'),
                    /* translators: %d: number of recurring rules. */
                    'sSeriesCount'                    => __('%d recurring timeslot', 'tickets-passes-for-woocommerce'),
                    /* translators: %d: number of recurring rules. */
                    'sSeriesCountPlural'              => __('%d recurring timeslots', 'tickets-passes-for-woocommerce'),
                    'sNewTimeslot'                    => __('No date yet', 'tickets-passes-for-woocommerce'),
                    /* translators: %d: number of timeslots the current filter is hiding. */
                    'sHiddenByFilter'                 => __('%d hidden by filter', 'tickets-passes-for-woocommerce'),
                    /* translators: 1: "3 timeslots". 2: tickets sold that day. 3: total places that day. */
                    'sDayMeta'                        => __('%1$s · %2$d of %3$d sold', 'tickets-passes-for-woocommerce'),
                    /* translators: 1: tickets sold. 2: total places. */
                    'sSoldSummary'                    => __('%1$d of %2$d places sold', 'tickets-passes-for-woocommerce'),
                    /* translators: 1: weekday. 2: start time. 3: end time. */
                    'sSeriesRule'                     => __('Every %1$s, %2$s–%3$s', 'tickets-passes-for-woocommerce'),
                    /* translators: 1: first week number. 2: last week number. 3: places per timeslot. */
                    'sSeriesRuleMeta'                 => __('· weeks %1$s–%2$s · %3$s places each', 'tickets-passes-for-woocommerce'),
                ),
            );
            
            // Same air-datepicker bundle the frontend single-product picker uses (see
            // tpfw_enqueue_timeslot_datepicker() below) - reused here so the admin Start/End
            // fields get a themeable popup with a real timepicker instead of relying on each
            // browser's own unstylable native datetime-local control.
            wp_enqueue_style($this->sPrefix.'air-datepicker',  TPFW_PLUGIN_URL . 'lib/air-datepicker/css/air-datepicker.css', array(), TPFW_VERSION);
            wp_register_script($this->sPrefix.'air-datepicker', TPFW_PLUGIN_URL . 'lib/air-datepicker/js/air-datepicker.min.js', array(), TPFW_VERSION, true);
            wp_enqueue_script($this->sPrefix.'air-datepicker');

            $this->oFunctions->register_calendar_keys();
            wp_register_script($this->sPrefix.'timeslot-ticket-wc-product', plugins_url('', __FILE__).'/js/timeslot-ticket-wc-product.js', array('jquery', $this->sPrefix.'air-datepicker', $this->sPrefix.'calendar-keys', $this->sPrefix.'functions-admin'), TPFW_VERSION, true);
            wp_enqueue_script($this->sPrefix.'timeslot-ticket-wc-product');
            wp_localize_script($this->sPrefix.'timeslot-ticket-wc-product', 'tpfwParamsTimeslotTicketWcProduct', $aParams);

            wp_enqueue_style($this->sPrefix.'timeslot.module', plugins_url('', __FILE__).'/css/timeslot.module.css', array(), TPFW_VERSION);

            // Shared QR-tab stylesheet (also used by Ticket/Pass) - enqueued here too since
            // the Pass class (which otherwise owns this file) may not be loaded if that product type is disabled.
            wp_enqueue_style($this->sPrefix.'pass.module', plugins_url('../pass-wc-product/css/pass.module.css', __FILE__), array(), TPFW_VERSION);
        }
    }



    /**
     * Loads the bundled air-datepicker and the front end timeslot picker on timeslot product pages.
     *
     * Month and weekday names come from get_datepicker_locale_js(), translated through the plugin's
     * own text domain, and are attached to the script's inline data by
     * tpfw_add_timeslot_datepicker_inline_script().
     *
     * @return void
     */
    public function tpfw_enqueue_timeslot_datepicker()
    {
        global $post;
        if (is_product() && is_singular('product'))
        {
            $oProduct = wc_get_product($post->ID);
            if (is_a($oProduct, 'TPFW_Product_Timeslot_Ticket'))
            {
                wp_enqueue_style($this->sPrefix.'air-datepicker',  TPFW_PLUGIN_URL . 'lib/air-datepicker/css/air-datepicker.css', array(), TPFW_VERSION);

                wp_register_script($this->sPrefix.'air-datepicker', TPFW_PLUGIN_URL . 'lib/air-datepicker/js/air-datepicker.min.js', array(), TPFW_VERSION, true);
                wp_enqueue_script($this->sPrefix.'air-datepicker');

                $this->oFunctions->register_calendar_keys();
                wp_register_script($this->sPrefix.'timeslot-ticket-wc-product-frontend', plugins_url('', __FILE__).'/js/timeslot-ticket-wc-product-frontend.js', array('jquery', $this->sPrefix.'air-datepicker', $this->sPrefix.'calendar-keys'), TPFW_VERSION, true);
                wp_enqueue_script($this->sPrefix.'timeslot-ticket-wc-product-frontend');

                wp_enqueue_style($this->sPrefix.'timeslot.front', plugins_url('', __FILE__).'/css/timeslot.front.css', array(), TPFW_VERSION);
            }
        }
    }

    /**
     * Attaches the datepicker init built by the add-to-cart template to the front end script.
     *
     * Runs on 'wp_footer' at priority 5 - after the template render and after the enqueue, but
     * before wp_print_footer_scripts() at priority 20 prints the handle it is attached to.
     *
     * @return void
     */
    public function tpfw_add_timeslot_datepicker_inline_script()
    {
        if($this->sTimeslotDatepickerJS === '')
        {
            return;
        }

        wp_add_inline_script($this->sPrefix.'timeslot-ticket-wc-product-frontend', $this->sTimeslotDatepickerJS);
        $this->sTimeslotDatepickerJS = '';
    }

    /**
     * Tags the stock WooCommerce product tabs as shown or hidden for the Timeslot Ticket type.
     *
     * @param array $tabs Product data tabs.
     * @return array Tabs with show_if_tpfw-timeslot-ticket / hide_if_tpfw-timeslot-ticket classes appended.
     */
    public function tpfw_woocommerce_timeslot_ticket_data_tabs($tabs) 
    {
        $tabs['inventory']['class'][]               = 'hide_if_tpfw-timeslot-ticket';
        if(isset($tabs['marketplace-suggestions'])) { $tabs['marketplace-suggestions']['class'][] = 'hide_if_tpfw-timeslot-ticket'; }
        $tabs['shipping']['class'][]                = 'hide_if_tpfw-timeslot-ticket';
        $tabs['linked_product']['class'][]          = 'hide_if_tpfw-timeslot-ticket';
        $tabs['attribute']['class'][]               = 'hide_if_tpfw-timeslot-ticket';
        $tabs['variations']['class'][]              = 'hide_if_tpfw-timeslot-ticket';
        $tabs['advanced']['class'][]                = 'hide_if_tpfw-timeslot-ticket';
        return $tabs;
    }



    /**
     * Adds the plugin's "Timeslot Settings" and "Timeslot QR" panels to the product data box.
     *
     * @param array $tabs Product data tabs.
     * @return array Tabs with the two timeslot panels added.
     */
    public function tpfw_timeslot_ticket_product_tab($tabs) 
    { 
        $tabs['timeslot-ticket-settings-general'] = array
        (
            'label'  => __('Timeslot Settings', 'tickets-passes-for-woocommerce'),
            'target' => 'timeslot-ticket_product_settings_general',
            'class'  => 'show_if_tpfw-timeslot-ticket',
        );
        $tabs['timeslot-ticket-settings-qr'] = array
        (
            'label'  => __('Timeslot QR', 'tickets-passes-for-woocommerce'),
            'target' => 'timeslot-ticket_product_settings_qr',
            'class'  => 'show_if_tpfw-timeslot-ticket',
        );

        return $tabs;
    }






    /**
     * Renders the "Timeslot QR" panel: label text, the three colours, logo upload and a live preview.
     *
     * Each value falls back to a sensible default when the meta key has never been saved.
     *
     * @return void
     */
    public function tpfw_wc_timeslot_ticket_settings_qr_tab_content()
    {
        $this->oFunctions->render_qr_tab('timeslot', 'timeslot-ticket_product_settings_qr', 'timeslot', __('Timeslot Ticket', 'tickets-passes-for-woocommerce'));
        // Last field of both timeslot panels: when it does not arrive, PHP cut the post short (settings_form_was_cut()).
        echo '<input type="hidden" name="_tpfw_timeslot_form_complete" value="1"/>';
    }

    /**
     * Whether the posted product form lost its end to PHP's max_input_vars.
     *
     * A long slot list can pass the limit. PHP then drops the rest of the form without a word, and
     * the save would take every setting after the cut as emptied. The marker printed after the QR
     * panel is the last field of ours, so a form with our fields but without it was cut.
     *
     * Untrusted: the posted field names and the marker, compared strictly and never stored. A post
     * with neither the rows nor the note did not come from these panels (a programmatic save) and
     * goes on as before.
     *
     * @return bool True when nothing may be saved.
     */
    private function settings_form_was_cut()
    {
        // phpcs:ignore WordPress.Security.NonceVerification.Missing -- WooCommerce verifies woocommerce_meta_nonce in WC_Admin_Meta_Boxes::save_meta_boxes() before firing the woocommerce_process_product_meta_* hook this runs on.
        return (isset($_POST['timeslots']) || isset($_POST['_tpfw_timeslot_ticket_note'])) && ($_POST['_tpfw_timeslot_form_complete'] ?? '') !== '1';
    }
    

    /**
     * Persists the "Timeslot QR" panel and regenerates the preview image.
     *
     * Empty fields delete their meta rather than storing an empty string, so the defaults in
     * tpfw_wc_timeslot_ticket_settings_qr_tab_content() apply again. Also saves the sales window,
     * which is rendered on the settings panel - harmless, because both save handlers fire on the
     * same woocommerce_process_product_meta_tpfw-timeslot-ticket hook and see the whole $_POST.
     *
     * @param int $post_id Product id being saved.
     * @return void
     */
    public function tpfw_wc_timeslot_qr_tab_save($post_id)
    {
        if($this->settings_form_was_cut()) return;
        $this->oFunctions->save_qr_tab('timeslot', $post_id);

        $bSales = $this->oFunctions->save_sales_timespan($post_id, '_tpfw_timeslot_');

        $this->oFunctions->save_checkbox_meta($post_id, '_tpfw_timeslot_show_max_uses');
        // Without a sales window there are no dates to publish.
        $this->oFunctions->save_checkbox_meta($post_id, '_tpfw_timeslot_show_sales_window', $bSales);
    }



    /**
     * Markup the capacity sentence is allowed to carry.
     *
     * "3 of [8] sold" is one translatable sentence with an editable field inside it, so the
     * placeholders are markup rather than plain text and the result has to go through wp_kses()
     * instead of esc_html().
     *
     * @return array Tag and attribute allowlist for wp_kses().
     */
    private function get_timeslot_capacity_kses()
    {
        return array
        (
            'span'  => array('class' => array()),
            'input' => array('type' => array(), 'class' => array(), 'name' => array(), 'value' => array(), 'min' => array(), 'disabled' => array(), 'aria-label' => array()),
        );
    }

    /**
     * Renders one timeslot row of the Timeslots card.
     *
     * The hidden row template, the saved rows on the product screen and the rows the "expand a
     * series" AJAX returns were three near-identical copies of this markup, kept in step by hand.
     * They now differ only in what they pass in.
     *
     * The row leads with its own data - when it runs, how full it is, whether it has already been -
     * rather than with a labelled field per value: the date is carried by the day heading the admin
     * script groups these under, and the times are edited in place.
     *
     * @param array $aArgs {
     *     @type int    $index        1-based position, which is what the posted field names key on.
     *     @type string $id           Timeslot id. Empty for a row that has never been saved.
     *     @type string $start        Stored 'Y-m-d H:i:s' start, or an empty string.
     *     @type string $end          Stored 'Y-m-d H:i:s' end, or an empty string.
     *     @type int    $qty          Places on the timeslot.
     *     @type int    $used         Tickets already issued against it.
     *     @type string $recurring_id Series the row belongs to. Empty for a standalone timeslot.
     *     @type string $parent_id    Series id, as the data attribute the delete handler matches on.
     *     @type string $classes      Classes after "row". The hidden template deliberately drops
     *                                "tpfw-timeslot-row" so the live-row selectors never reach it.
     *     @type bool   $disabled     True for the hidden template, whose fields must not post.
     * }
     * @return void Echoes the row.
     */
    private function render_timeslot_row($aArgs)
    {
        $aArgs = array_merge(array('index' => 1, 'id' => '', 'start' => '', 'end' => '', 'qty' => 1, 'used' => 0, 'recurring_id' => '', 'parent_id' => '', 'classes' => 'tpfw-timeslot-row', 'disabled' => false), $aArgs);

        $sName     = 'timeslots[' . (int)$aArgs['index'] . ']';
        $sDisabled = $aArgs['disabled'] ? ' disabled' : '';
        // Escaped once here rather than at each of the four places it is interpolated below.
        $sUsedHTML = '<span class="tpfw-timeslot-current-used">' . esc_html((string)(int)$aArgs['used']) . '</span>';
        $sQtyHTML  = '<input type="number" class="tpfw-timeslot-qty" name="' . esc_attr($sName . '[qty]') . '" value="' . esc_attr((string)(int)$aArgs['qty']) . '" min="1" aria-label="' . esc_attr__('Places', 'tickets-passes-for-woocommerce') . '"' . $sDisabled . '/>';
        ?>
        <div class="row <?php echo esc_attr($aArgs['classes']); ?>"<?php if($aArgs['parent_id'] !== '') { echo ' data-attr-reccuring-parent-id="' . esc_attr($aArgs['parent_id']) . '"'; } ?>>
            <span class="tpfw-timeslot-flag" aria-hidden="true"></span>

            <div class="tpfw-timeslot-when">
                <input readonly type="text" class="tpfw-timeslot-start-picker" aria-label="<?php echo esc_attr__('Start', 'tickets-passes-for-woocommerce'); ?>" placeholder="<?php echo esc_attr__('Start', 'tickets-passes-for-woocommerce'); ?>"<?php echo esc_attr($sDisabled); ?>/>
                <span class="tpfw-timeslot-when-dash" aria-hidden="true">&ndash;</span>
                <input readonly type="text" class="tpfw-timeslot-end-picker" aria-label="<?php echo esc_attr__('End', 'tickets-passes-for-woocommerce'); ?>" placeholder="<?php echo esc_attr__('End', 'tickets-passes-for-woocommerce'); ?>"<?php echo esc_attr($sDisabled); ?>/>
                <span class="tpfw-timeslot-duration"></span>
                <input<?php echo esc_attr($sDisabled); ?> type="hidden" class="tpfw-timeslot-start" name="<?php echo esc_attr($sName . '[start]'); ?>" value="<?php echo esc_attr($aArgs['start']); ?>"/>
                <input<?php echo esc_attr($sDisabled); ?> type="hidden" class="tpfw-timeslot-end" name="<?php echo esc_attr($sName . '[end]'); ?>" value="<?php echo esc_attr($aArgs['end']); ?>"/>
            </div>

            <div class="tpfw-timeslot-cap">
                <span class="tpfw-timeslot-cap-line">
                    <?php
                        /* translators: 1: number of places already sold. 2: input field holding the total number of places. */
                        echo wp_kses(sprintf(__('%1$s of %2$s sold', 'tickets-passes-for-woocommerce'), $sUsedHTML, $sQtyHTML), $this->get_timeslot_capacity_kses());
                    ?>
                </span>
                <span class="tpfw-timeslot-meter" aria-hidden="true"><i></i></span>
            </div>

            <div class="tpfw-timeslot-state"><b></b><span></span></div>

            <input<?php echo esc_attr($sDisabled); ?> type="hidden" class="tpfw-timeslot-id" name="<?php echo esc_attr($sName . '[id]'); ?>" value="<?php echo esc_attr($aArgs['id']); ?>"/>
            <input disabled type="hidden" class="tpfw-timeslot-recurring-id" name="<?php echo esc_attr($sName . '[recurring-id]'); ?>" value="<?php echo esc_attr($aArgs['recurring_id']); ?>"/>
            <?php // What a saved row showed when the page opened, so the save can tell an edit from a row a colleague or the hourly job changed meanwhile. The admin script adds what the page sends later. ?>
            <?php if($aArgs['id'] !== '') : ?><input<?php echo esc_attr($sDisabled); ?> type="hidden" class="tpfw-timeslot-orig" name="<?php echo esc_attr($sName . '[orig]'); ?>" value="<?php echo esc_attr($aArgs['start'] . '|' . $aArgs['end'] . '|' . (int)$aArgs['qty']); ?>"/><?php endif; ?>

            <div class="tpfw-timeslot-row-actions">
                <button type="button" class="tpfw-timeslot-action-see-tickets<?php echo esc_attr($aArgs['id'] === '' ? ' tpfw-hide' : ''); ?>" title="<?php echo esc_attr__('See timeslot tickets', 'tickets-passes-for-woocommerce'); ?>" aria-label="<?php echo esc_attr__('See timeslot tickets', 'tickets-passes-for-woocommerce'); ?>"><svg viewBox="0 0 24 24" aria-hidden="true"><path d="M2 12s3.5-6 10-6 10 6 10 6-3.5 6-10 6-10-6-10-6z"/><circle cx="12" cy="12" r="2.5"/></svg></button>
                <button type="button" class="tpfw-timeslot-action-trash" title="<?php echo esc_attr__('Cancel timeslot', 'tickets-passes-for-woocommerce'); ?>" aria-label="<?php echo esc_attr__('Cancel timeslot', 'tickets-passes-for-woocommerce'); ?>"><svg viewBox="0 0 24 24" aria-hidden="true"><path d="M4 7h16M9 7V5h6v2M6 7l1 13h10l1-13"/></svg></button>
            </div>
        </div>
        <?php
    }

    /**
     * Renders one recurring series of the Timeslots card.
     *
     * A series is a single decision - "every Monday at ten" - so the row leads with that decision
     * written out (the admin script keeps the sentence in step with the fields) and folds the six
     * fields encoding it into a native <details> disclosure, which is also what loads and shows the
     * slots the series has generated.
     *
     * @param array $aArgs {
     *     @type int    $index      1-based position, which is what the posted field names key on.
     *     @type string $id         Series id. Empty for a series that has never been saved.
     *     @type int    $weekday    1 (Monday) to 7 (Sunday).
     *     @type int    $week_start First week number of the run.
     *     @type int    $week_end   Last week number of the run.
     *     @type string $time_start 'HH:MM' each slot starts at.
     *     @type string $time_end   'HH:MM' each slot ends at.
     *     @type int    $qty        Places on each generated slot.
     *     @type int    $slots      Slots generated so far. -1 when not counted (the template).
     *     @type int    $places     Places across those slots.
     *     @type int    $used       Tickets issued across those slots.
     *     @type string $classes    Classes after "row". The hidden template deliberately drops
     *                              "tpfw-timeslot-row-recurring" so the live-row selectors miss it.
     *     @type bool   $disabled   True for the hidden template, whose fields must not post.
     * }
     * @return void Echoes the series.
     */
    private function render_timeslot_series_row($aArgs)
    {
        // Five weeks on, but never past the last ISO week of this week's year: in late November
        // and December "+5 weeks" wrapped round to week 1-5, below the start week, so the
        // untouched default row failed the ascending-weeks check on save.
        $iNow       = current_time('timestamp');
        $iWeekStart = (int)gmdate('W', $iNow);
        $iWeekEnd   = min($iWeekStart + 5, (int)gmdate('W', strtotime(gmdate('o', $iNow) . '-12-28')));
        $aArgs = array_merge(array('index' => 1, 'id' => '', 'weekday' => 1, 'week_start' => $iWeekStart, 'week_end' => $iWeekEnd, 'time_start' => '00:00', 'time_end' => '01:00', 'qty' => 1, 'slots' => -1, 'places' => 0, 'used' => 0, 'classes' => 'tpfw-timeslot-row-recurring parent', 'disabled' => false), $aArgs);

        $sName     = 'timeslots[' . (int)$aArgs['index'] . ']';
        $sDisabled = $aArgs['disabled'] ? ' disabled' : '';
        $aWeekdays = array
        (
            1 => __('Monday', 'tickets-passes-for-woocommerce'),
            2 => __('Tuesday', 'tickets-passes-for-woocommerce'),
            3 => __('Wednesday', 'tickets-passes-for-woocommerce'),
            4 => __('Thursday', 'tickets-passes-for-woocommerce'),
            5 => __('Friday', 'tickets-passes-for-woocommerce'),
            6 => __('Saturday', 'tickets-passes-for-woocommerce'),
            7 => __('Sunday', 'tickets-passes-for-woocommerce'),
        );
        ?>
        <details class="row <?php echo esc_attr($aArgs['classes']); ?>">
            <summary class="tpfw-timeslot-series-head">
                <span class="tpfw-timeslot-flag" aria-hidden="true"></span>
                <span class="tpfw-timeslot-series-toggle" aria-hidden="true"><svg viewBox="0 0 24 24"><path d="M9 6l6 6-6 6"/></svg></span>
                <span class="tpfw-timeslot-series-rule"></span>
                <span class="tpfw-timeslot-series-count">
                    <?php
                        if((int)$aArgs['slots'] >= 0)
                        {
                            /* translators: 1: how many timeslots the series has generated. 2: tickets sold across them. 3: total places across them. */
                            echo esc_html(sprintf(_n('%1$d timeslot · %2$d of %3$d sold', '%1$d timeslots · %2$d of %3$d sold', (int)$aArgs['slots'], 'tickets-passes-for-woocommerce'), (int)$aArgs['slots'], (int)$aArgs['used'], (int)$aArgs['places']));
                        }
                    ?>
                </span>
                <span class="tpfw-timeslot-row-actions tpfw-timeslot-series-actions">
                    <button type="button" class="tpfw-timeslot-action-force-create<?php echo esc_attr($aArgs['id'] === '' ? ' tpfw-hide' : ''); ?>" title="<?php echo esc_attr__('Force create timeslots', 'tickets-passes-for-woocommerce'); ?>" aria-label="<?php echo esc_attr__('Force create timeslots', 'tickets-passes-for-woocommerce'); ?>"><svg viewBox="0 0 24 24" aria-hidden="true"><path d="M20 12a8 8 0 1 1-2.3-5.7M20 4v4h-4"/></svg></button>
                    <button type="button" class="tpfw-timeslot-action-trash tpfw-timeslot-action-trash--text" title="<?php echo esc_attr__('Cancel recurring timeslot', 'tickets-passes-for-woocommerce'); ?>"><?php echo esc_html__('Cancel Series', 'tickets-passes-for-woocommerce'); ?></button>
                </span>
            </summary>

            <div class="tpfw-timeslot-row-fields">
                <div class="tpfw-timeslot-field">
                    <label><?php echo esc_html__('Weekday', 'tickets-passes-for-woocommerce'); ?></label>
                    <select<?php echo esc_attr($sDisabled); ?> class="tpfw-timeslot-recurring-weekday" name="<?php echo esc_attr($sName . '[weekday]'); ?>">
                        <?php foreach($aWeekdays as $iWeekday => $sWeekday) { ?>
                            <option <?php selected((int)$aArgs['weekday'], $iWeekday); ?> value="<?php echo esc_attr((string)$iWeekday); ?>"><?php echo esc_html($sWeekday); ?></option>
                        <?php } ?>
                    </select>
                </div>
                <div class="tpfw-timeslot-field">
                    <label><?php echo esc_html__('Week Start', 'tickets-passes-for-woocommerce'); ?></label>
                        <input<?php echo esc_attr($sDisabled); ?> type="number" class="tpfw-timeslot-recurring-week-number-start" name="<?php echo esc_attr($sName . '[week-number-start]'); ?>" value="<?php echo esc_attr((string)(int)$aArgs['week_start']); ?>" min="1" max="53"/>
                </div>
                <div class="tpfw-timeslot-field">
                    <label><?php echo esc_html__('Week End', 'tickets-passes-for-woocommerce'); ?></label>
                        <input<?php echo esc_attr($sDisabled); ?> type="number" class="tpfw-timeslot-recurring-week-number-end" name="<?php echo esc_attr($sName . '[week-number-end]'); ?>" value="<?php echo esc_attr((string)(int)$aArgs['week_end']); ?>" min="1" max="53"/>
                </div>
                <div class="tpfw-timeslot-field">
                    <label><?php echo esc_html__('Time Start', 'tickets-passes-for-woocommerce'); ?></label>
                    <input<?php echo esc_attr($sDisabled); ?> type="time" class="tpfw-timeslot-recurring-time-start" name="<?php echo esc_attr($sName . '[time-start]'); ?>" value="<?php echo esc_attr($aArgs['time_start']); ?>"/>
                </div>
                <div class="tpfw-timeslot-field">
                    <label><?php echo esc_html__('Time End', 'tickets-passes-for-woocommerce'); ?></label>
                    <input<?php echo esc_attr($sDisabled); ?> type="time" class="tpfw-timeslot-recurring-time-end" name="<?php echo esc_attr($sName . '[time-end]'); ?>" value="<?php echo esc_attr($aArgs['time_end']); ?>"/>
                </div>
                <div class="tpfw-timeslot-field">
                    <label><?php echo esc_html__('Quantity', 'tickets-passes-for-woocommerce'); ?></label>
                    <input<?php echo esc_attr($sDisabled); ?> type="number" class="tpfw-timeslot-recurring-qty" name="<?php echo esc_attr($sName . '[qty]'); ?>" value="<?php echo esc_attr((string)(int)$aArgs['qty']); ?>" min="1"/>
                </div>
            </div>

            <input<?php echo esc_attr($sDisabled); ?> type="hidden" class="tpfw-timeslot-recurring-id" name="<?php echo esc_attr($sName . '[id]'); ?>" value="<?php echo esc_attr($aArgs['id']); ?>"/>
            <?php if($aArgs['id'] !== '') : ?><input<?php echo esc_attr($sDisabled); ?> type="hidden" class="tpfw-timeslot-orig" name="<?php echo esc_attr($sName . '[orig]'); ?>" value="<?php echo esc_attr(implode('|', array((int)$aArgs['weekday'], (int)$aArgs['week_start'], (int)$aArgs['week_end'], $aArgs['time_start'], $aArgs['time_end'], (int)$aArgs['qty']))); ?>"/><?php endif; ?>
        </details>
        <?php
    }

    /**
     * Renders the "Timeslot Settings" panel.
     *
     * Covers the per-ticket rules (max uses, how long before the slot a ticket may be scanned,
     * check-in cooldown), the optional reservation system, and the timeslot editor itself - both
     * the one-off slots and the recurring series, each series listing the slots it has generated.
     *
     * @return void
     */
    public function tpfw_wc_timeslot_ticket_settings_general_tab_content()
    {
        global $post;
        ?>
            <div id='timeslot-ticket_product_settings_general' class='panel woocommerce_options_panel'>
                <div class="tpfw-cards tpfw-cards--grid">
                    <div class="tpfw-card tpfw-card--timeslot tpfw-card--wide">
                        <div class="tpfw-card-header">
                            <svg class="tpfw-card-icon" viewBox="0 0 24 24" aria-hidden="true"><path d="M5 4h11l3 3v13H5z"/><path d="M8 10h8M8 14h5"/></svg>
                            <h3 class="tpfw-card-title"><?php echo esc_html__('Product Note', 'tickets-passes-for-woocommerce'); ?></h3>
                            <span class="tpfw-card-tag"><?php echo esc_html__('Max 350 characters', 'tickets-passes-for-woocommerce'); ?></span>
                        </div>
                        <div class="tpfw-card-body">
                            <?php
                                woocommerce_wp_textarea_input(
                                    array(
                                        'id'                => '_tpfw_timeslot_ticket_note',
                                        'label'             => __('Note', 'tickets-passes-for-woocommerce'),
                                        'value'             => get_post_meta($post->ID, '_tpfw_timeslot_ticket_note', true),
                                        'description'       => __('A short note shown on the ticket PDF, in the customer emails, on the order view and in My Account. Max 350 characters.', 'tickets-passes-for-woocommerce'),
                                        'custom_attributes' => array(
                                                            'maxlength' => '350',
                                        )
                                    )
                                );
                            ?>
                        </div>
                    </div>

                    <?php
                        $_timeslot_ticket_max_usage = get_post_meta($post->ID, '_tpfw_timeslot_ticket_max_usage', true);
                        if(empty($_timeslot_ticket_max_usage))
                        {
                            $value = 1;
                        }
                        else
                        {
                            $value = $_timeslot_ticket_max_usage;
                        }
                    ?>
                    <div class="tpfw-card tpfw-card--timeslot">
                        <div class="tpfw-card-header">
                            <svg class="tpfw-card-icon" viewBox="0 0 24 24" aria-hidden="true"><path d="M12 3l8 4v6c0 4-3.4 7.2-8 8-4.6-.8-8-4-8-8V7z"/><path d="M9 12l2 2 4-4"/></svg>
                            <h3 class="tpfw-card-title"><?php echo esc_html__('Access & Usage', 'tickets-passes-for-woocommerce'); ?></h3>
                        </div>
                        <div class="tpfw-card-body">
                            <?php
                                woocommerce_wp_text_input(
                                    array(
                                        'id'                => '_tpfw_timeslot_ticket_max_usage',
                                        'label'             => __('Max Uses', 'tickets-passes-for-woocommerce'),
                                        'type'              => 'number',
                                        'value'             => $value,
                                        'description'       => __('The maximum number of times a timeslot ticket can be checked in before further check-ins are rejected.', 'tickets-passes-for-woocommerce'),
                                        'custom_attributes' => array(
                                                            'step' => '1',
                                                            'min'  => '1',
                                                            'max'  => '4294967295',
                                        )
                                    )
                                );

                                woocommerce_wp_checkbox( array(
                                    'id'          => '_tpfw_timeslot_show_max_uses',
                                    'label'       => __('Show On Product Page', 'tickets-passes-for-woocommerce'),
                                    'description' => __('Enable this to list the maximum number of uses in the details table on the product page.', 'tickets-passes-for-woocommerce'),
                                    'value'       => get_post_meta($post->ID, '_tpfw_timeslot_show_max_uses', true),
                                ));
                            ?>
                        </div>
                    </div>

                    <?php
                        $_timeslot_ticket_before_checkin_duration = get_post_meta($post->ID, '_tpfw_timeslot_ticket_before_checkin_duration', true);
                        if(empty($_timeslot_ticket_before_checkin_duration))
                        {
                            $iBeforeCheckin = 1;
                        }
                        else
                        {
                            $iBeforeCheckin = (int)$_timeslot_ticket_before_checkin_duration;
                        }

                        $_timeslot_ticket_cooldown_sec = get_post_meta($post->ID, '_tpfw_timeslot_ticket_cooldown_sec', true);
                        if(empty($_timeslot_ticket_cooldown_sec))
                        {
                            $iCooldown = 1;
                        }
                        else
                        {
                            $iCooldown = (int)$_timeslot_ticket_cooldown_sec;
                        }
                    ?>
                    <div class="tpfw-card tpfw-card--timeslot">
                        <div class="tpfw-card-header">
                            <svg class="tpfw-card-icon" viewBox="0 0 24 24" aria-hidden="true"><circle cx="12" cy="12" r="8"/><path d="M12 8v4l3 2"/></svg>
                            <h3 class="tpfw-card-title"><?php echo esc_html__('Check-in Rules', 'tickets-passes-for-woocommerce'); ?></h3>
                        </div>
                        <div class="tpfw-card-body">
                            <?php
                                $this->oFunctions->render_duration_field(
                                    '_tpfw_timeslot_ticket_before_checkin_duration',
                                    __('Before Checkin Duration', 'tickets-passes-for-woocommerce'),
                                    __('How long before the timeslot\'s start time a ticket can be checked in.', 'tickets-passes-for-woocommerce'),
                                    $iBeforeCheckin
                                );

                                $this->oFunctions->render_duration_field(
                                    '_tpfw_timeslot_ticket_cooldown_sec',
                                    __('Timeslot Ticket Cooldown', 'tickets-passes-for-woocommerce'),
                                    __('The minimum time required between check-ins on a timeslot ticket that allows multiple uses.', 'tickets-passes-for-woocommerce'),
                                    $iCooldown
                                );
                            ?>
                        </div>
                    </div>

                    <?php
                        $_timeslot_sales_timespan_enable = get_post_meta($post->ID, '_tpfw_timeslot_sales_timespan_enable', true);
                        $_timeslot_sales_timespan_start = get_post_meta($post->ID, '_tpfw_timeslot_sales_timespan_start', true);
                        if(empty($_timeslot_sales_timespan_start))
                        {
                            $sStartValue = gmdate('Y-m-d', current_time('timestamp'));
                        }
                        else
                        {
                            $sStartValue = $_timeslot_sales_timespan_start;
                        }

                        $_timeslot_sales_timespan_end = get_post_meta($post->ID, '_tpfw_timeslot_sales_timespan_end', true);
                        if(empty($_timeslot_sales_timespan_end))
                        {
                            $sEndValue = gmdate('Y-m-d', current_time('timestamp'));
                        }
                        else
                        {
                            $sEndValue = $_timeslot_sales_timespan_end;
                    }
                    if($sEndValue < $sStartValue)
                    {
                        $sEndValue = $sStartValue;
                        }
                    ?>
                    <div class="tpfw-card tpfw-card--timeslot">
                        <div class="tpfw-card-header">
                            <svg class="tpfw-card-icon" viewBox="0 0 24 24" aria-hidden="true"><path d="M4 8l2-4h12l2 4"/><path d="M4 8h16v12H4z"/><path d="M9 12h6"/></svg>
                            <h3 class="tpfw-card-title"><?php echo esc_html__('Sales Window', 'tickets-passes-for-woocommerce'); ?></h3>
                        </div>
                        <div class="tpfw-card-body">
                            <?php
                                woocommerce_wp_checkbox( array(
                                    'id'          => '_tpfw_timeslot_sales_timespan_enable',
                                    'label'       => __('Sales Timespan', 'tickets-passes-for-woocommerce'),
                                    'description' => __('Enable this to restrict purchasing to a specific date range - the product can only be bought while today\'s date falls within it.', 'tickets-passes-for-woocommerce'),
                                    'value'       => $_timeslot_sales_timespan_enable,
                                ));

                                woocommerce_wp_text_input(
                                    array(
                                            'id'            => '_tpfw_timeslot_sales_timespan_start',
                                            'label'         => __('Sales Timespan, Start Date', 'tickets-passes-for-woocommerce'),
                                            'description'   => __('The date from which this product can be purchased.', 'tickets-passes-for-woocommerce'),
                                            'value'         => $sStartValue,
                                            'wrapper_class' => ($_timeslot_sales_timespan_enable == 'yes' ) ? '' : 'tpfw-hide',
                                            'type'          => 'date',
                                    )
                                );

                                woocommerce_wp_text_input(
                                    array(
                                            'id'            => '_tpfw_timeslot_sales_timespan_end',
                                            'label'         => __('Sales Timespan, End Date', 'tickets-passes-for-woocommerce'),
                                            'description'   => __('The date after which this product can no longer be purchased.', 'tickets-passes-for-woocommerce'),
                                            'value'         => $sEndValue,
                                            'wrapper_class' => ($_timeslot_sales_timespan_enable == 'yes' ) ? '' : 'tpfw-hide',
                                            'type'          => 'date',
                                            'custom_attributes' => array('min' => $sStartValue),
                                    )
                                );

                                    woocommerce_wp_checkbox( array(
                                        'id'            => '_tpfw_timeslot_show_sales_window',
                                        'label'         => __('Show On Product Page', 'tickets-passes-for-woocommerce'),
                                        'description'   => __('Enable this to list the dates between which the ticket can be bought in the details table on the product page.', 'tickets-passes-for-woocommerce'),
                                        'value'         => get_post_meta($post->ID, '_tpfw_timeslot_show_sales_window', true),
                                        'wrapper_class' => ($_timeslot_sales_timespan_enable == 'yes' ) ? '' : 'tpfw-hide',
                                    ));
                            ?>
                        </div>
                    </div>

                    <?php
                        $_timeslot_ticket_reservation_enable = get_post_meta($post->ID, '_tpfw_timeslot_ticket_reservation_enable', true);
                        $sReservationHideClass = ($_timeslot_ticket_reservation_enable == 'yes' ) ? '' : 'tpfw-hide';

                        $_timeslot_ticket_reservation_duration = get_post_meta($post->ID, '_tpfw_timeslot_ticket_reservation_duration', true);
                        if(empty($_timeslot_ticket_reservation_duration))
                        {
                            $iReservationDuration = 600;
                        }
                        else
                        {
                            $iReservationDuration = (int)$_timeslot_ticket_reservation_duration;
                        }

                        $_timeslot_ticket_reservation_order_duration = get_post_meta($post->ID, '_tpfw_timeslot_ticket_reservation_order_duration', true);
                        if((int)$_timeslot_ticket_reservation_order_duration <= 1)
                        {
                            $iReservationOrderDuration = 600;
                        }
                        else
                        {
                            $iReservationOrderDuration = (int)$_timeslot_ticket_reservation_order_duration;
                        }

                        $_timeslot_ticket_reservation_status_delete = get_post_meta($post->ID, '_tpfw_timeslot_ticket_reservation_status_delete', true);
                        // Only missing meta means "never chosen"; a saved empty selection stays empty.
                        if(!is_array($_timeslot_ticket_reservation_status_delete))
                        {
                            $aReservationStatusValue = array('on-hold', 'cancelled', 'failed', 'checkout-draft', 'pending');
                        }
                        else
                        {
                            $aReservationStatusValue = array_values(array_diff($_timeslot_ticket_reservation_status_delete, array('processing', 'completed', 'refunded')));
                        }
                        $aReservationStatusDelete = array(
                            'pending'        => __('Pending', 'tickets-passes-for-woocommerce'),
                            'on-hold'        => __('On-Hold', 'tickets-passes-for-woocommerce'),
                            'cancelled'      => __('Cancelled', 'tickets-passes-for-woocommerce'),
                            'failed'         => __('Failed', 'tickets-passes-for-woocommerce'),
                            'checkout-draft' => __('Checkout-draft', 'tickets-passes-for-woocommerce'),
                        );

                        $_timeslot_ticket_orderline_status_delete = get_post_meta($post->ID, '_tpfw_timeslot_ticket_orderline_status_delete', true);
                        if(!is_array($_timeslot_ticket_orderline_status_delete))
                        {
                            $aOrderlineStatusValue = array('on-hold', 'cancelled', 'failed', 'checkout-draft', 'pending');
                        }
                        else
                        {
                            $aOrderlineStatusValue = array_values(array_diff($_timeslot_ticket_orderline_status_delete, array('processing', 'completed', 'refunded')));
                        }
                        $aOrderlineStatusDelete = array(
                            'pending'        => __('Pending', 'tickets-passes-for-woocommerce'),
                            'on-hold'        => __('On-Hold', 'tickets-passes-for-woocommerce'),
                            'cancelled'      => __('Cancelled', 'tickets-passes-for-woocommerce'),
                            'failed'         => __('Failed', 'tickets-passes-for-woocommerce'),
                            'checkout-draft' => __('Checkout-draft', 'tickets-passes-for-woocommerce'),
                        );
                    ?>
                    <div class="tpfw-card tpfw-card--timeslot">
                        <div class="tpfw-card-header">
                            <svg class="tpfw-card-icon" viewBox="0 0 24 24" aria-hidden="true"><path d="M6 4h12v16l-6-4-6 4z"/></svg>
                            <h3 class="tpfw-card-title"><?php echo esc_html__('Reservations', 'tickets-passes-for-woocommerce'); ?></h3>
                        </div>
                        <div class="tpfw-card-body">
                            <?php
                                woocommerce_wp_checkbox( array(
                                    'id'          => '_tpfw_timeslot_ticket_reservation_enable',
                                    'label'       => __('Enable Timeslot Ticket Reservations', 'tickets-passes-for-woocommerce'),
                                    'description' => __('Enabling this will temporarily reserve a timeslot\'s available spot for a customer once added to their cart, so it can\'t be sold to someone else while they checkout.', 'tickets-passes-for-woocommerce'),
                                    'value'       => $_timeslot_ticket_reservation_enable,
                                ));

                                $this->oFunctions->render_duration_field(
                                    '_tpfw_timeslot_ticket_reservation_duration',
                                    __('Reservation Duration', 'tickets-passes-for-woocommerce'),
                                    __('How long a timeslot stays reserved for a customer after being added to their cart.', 'tickets-passes-for-woocommerce'),
                                    $iReservationDuration,
                                    $sReservationHideClass
                                );

                                $this->oFunctions->render_duration_field(
                                    '_tpfw_timeslot_ticket_reservation_order_duration',
                                    __('Order Created, Reservation Duration Added', 'tickets-passes-for-woocommerce'),
                                    __('Extra time added to the reservation once an order is created at checkout, to allow time to complete payment. When it runs out the seat is released, even if the order is On hold or Processing. If someone else then buys the seat, the customer gets no ticket when the order is completed. Set a long time, such as several days, if you take bank transfer or cash on delivery.', 'tickets-passes-for-woocommerce'),
                                    $iReservationOrderDuration,
                                    $sReservationHideClass
                                );

                                woocommerce_wp_select(
                                    array(
                                        'id'                => '_tpfw_timeslot_ticket_reservation_status_delete',
                                        'name'              => '_tpfw_timeslot_ticket_reservation_status_delete[]',
                                        'label'             => __('Delete Reservation, WC Statuses', 'tickets-passes-for-woocommerce'),
                                        'description'       => __('Which order statuses cause the reservation to be deleted once its reservation time has passed.', 'tickets-passes-for-woocommerce'),
                                        'value'             => $aReservationStatusValue,
                                        'options'           => $aReservationStatusDelete,
                                        'wrapper_class'     => $sReservationHideClass,
                                        'custom_attributes' => array('multiple' => 'multiple'),
                                    )
                                );

                                woocommerce_wp_select(
                                    array(
                                        'id'                => '_tpfw_timeslot_ticket_orderline_status_delete',
                                        'name'              => '_tpfw_timeslot_ticket_orderline_status_delete[]',
                                        'label'             => __('Delete Orderline, WC Statuses', 'tickets-passes-for-woocommerce'),
                                        'description'       => __('Which order statuses cause the timeslot ticket to be removed from the order once its reservation time has passed.', 'tickets-passes-for-woocommerce'),
                                        'value'             => $aOrderlineStatusValue,
                                        'options'           => $aOrderlineStatusDelete,
                                        'wrapper_class'     => $sReservationHideClass,
                                        'custom_attributes' => array('multiple' => 'multiple'),
                                    )
                                );
                            ?>
                        </div>
                    </div>

                    <?php
                        $_timeslot_ticket_recurring_enable = get_post_meta($post->ID, '_tpfw_timeslot_ticket_recurring_enable', true);

                        $_timeslot_ticket_recurring_future = get_post_meta($post->ID, '_tpfw_timeslot_ticket_recurring_future', true);
                        if(empty($_timeslot_ticket_recurring_future))
                        {
                            $value = 2;
                        }
                        else
                        {
                            $value = $_timeslot_ticket_recurring_future;
                        }
                    ?>
                    <div class="tpfw-card tpfw-card--timeslot">
                        <div class="tpfw-card-header">
                            <svg class="tpfw-card-icon" viewBox="0 0 24 24" aria-hidden="true"><path d="M4 12a8 8 0 0 1 13.6-5.7L20 8"/><path d="M20 4v4h-4"/><path d="M20 12a8 8 0 0 1-13.6 5.7L4 16"/><path d="M4 20v-4h4"/></svg>
                            <h3 class="tpfw-card-title"><?php echo esc_html__('Recurring', 'tickets-passes-for-woocommerce'); ?></h3>
                        </div>
                        <div class="tpfw-card-body">
                            <?php
                                woocommerce_wp_checkbox( array(
                                    'id'            => '_tpfw_timeslot_ticket_recurring_enable',
                                    'label'         => __('Enable Recurring Timeslot Tickets', 'tickets-passes-for-woocommerce'),
                                    'description'   => __('Enabling this lets you define a weekly recurring pattern instead of adding individual timeslots one by one - future timeslots are then generated automatically from that pattern.', 'tickets-passes-for-woocommerce'),
                                    'value'         => $_timeslot_ticket_recurring_enable,
                                ));

                                woocommerce_wp_text_input(
                                    array(
                                        'id'                => '_tpfw_timeslot_ticket_recurring_future',
                                        'label'             => __('Recurring Future', 'tickets-passes-for-woocommerce'),
                                        'type'              => 'number',
                                        'description'       => __('How many weeks ahead of today timeslots should automatically be generated for.', 'tickets-passes-for-woocommerce'),
                                        'value'             => $value,
                                        'wrapper_class'     => ($_timeslot_ticket_recurring_enable == 'yes' ) ? '' : 'tpfw-hide',
                                        'custom_attributes' => array(
                                                                        'step' => '1',
                                                                        'min'  => '2',
                                                                        'max'  => (string)self::RECURRING_FUTURE_MAX_WEEKS,
                                                                    )
                                    )
                                );
                            ?>
                        </div>
                    </div>

                    <?php
                        // Depends only on the recurring toggle, not on the row query below - computed
                        // here (rather than inside the query branches further down) so the "Add" buttons
                        // can render in the card header, above the row list that used to set these.
                        $sTimeslotCSS       = ($_timeslot_ticket_recurring_enable == 'yes') ? 'display: none;' : 'display: flex;';
                        $sTimeslotRecurrCSS = ($_timeslot_ticket_recurring_enable == 'yes') ? 'display: flex;' : 'display: none;';
                    ?>
                    <div class="tpfw-card tpfw-card--timeslot tpfw-card--wide">
                        <div class="tpfw-card-header">
                            <svg class="tpfw-card-icon" viewBox="0 0 24 24" aria-hidden="true"><path d="M4 6h16M4 12h10M4 18h6"/><circle cx="18" cy="17" r="3.5"/><path d="M18 15.3V17l1.2.8"/></svg>
                            <h3 class="tpfw-card-title"><?php echo esc_html__('Timeslots', 'tickets-passes-for-woocommerce'); ?></h3>
                            <span class="tpfw-card-tag tpfw-timeslot-card-tag" hidden></span>
                            <input type="button" class="tpfw-timeslot-action-add button button-primary" style="<?php echo esc_attr($sTimeslotCSS); ?>" value="<?php echo esc_attr__('Add Timeslot', 'tickets-passes-for-woocommerce'); ?>">
                            <input type="button" class="tpfw-timeslot-recurring-action-add button button-primary" style="<?php echo esc_attr($sTimeslotRecurrCSS); ?>" value="<?php echo esc_attr__('Add Recurring Timeslot', 'tickets-passes-for-woocommerce'); ?>">
                        </div>

                        <?php
                            // Only the one-off list is a schedule long enough to need filtering: a
                            // recurring product holds a handful of rules, not a season of dates.
                            if($_timeslot_ticket_recurring_enable != 'yes')
                            {
                        ?>
                            <div class="tpfw-timeslot-toolbar">
                                <span class="tpfw-timeslot-filter">
                                    <button type="button" class="tpfw-timeslot-filter-btn" data-timeslot-filter="past" aria-pressed="false"><?php echo esc_html__('Past', 'tickets-passes-for-woocommerce'); ?></button>
                                    <button type="button" class="tpfw-timeslot-filter-btn" data-timeslot-filter="upcoming" aria-pressed="true"><?php echo esc_html__('Upcoming', 'tickets-passes-for-woocommerce'); ?></button>
                                    <button type="button" class="tpfw-timeslot-filter-btn" data-timeslot-filter="all" aria-pressed="false"><?php echo esc_html__('All', 'tickets-passes-for-woocommerce'); ?></button>
                                </span>
                                <span class="tpfw-timeslot-toolbar-count"></span>
                            </div>
                        <?php
                            }
                        ?>

                        <div class="tpfw-timeslot-template-row-wrapper tpfw-hide">
                            <?php
                                $this->render_timeslot_row(array('classes' => 'tpfw-timeslot-row-template tpfw-recurring-timeslot-row-child template', 'disabled' => true));
                                $this->render_timeslot_series_row(array('classes' => 'tpfw-timeslot-row-recurring-template template parent', 'disabled' => true));
                            ?>
                        </div>

                        <div class="tpfw-timeslot-row-wrapper">
                        <?php
                            global $wpdb;
                            if($_timeslot_ticket_recurring_enable == 'yes')
                            {
                                $sRecurringTimeslotsTableName = $wpdb->prefix.'tpfw_timeslots_recurring';
                                $sRecurringTimeslotsPrepared  = $wpdb->prepare(
                                    'SELECT * FROM %i WHERE product_id = %d AND deleted is NULL ORDER BY start ASC;', $sRecurringTimeslotsTableName,
                                    $post->ID
                                );
                                // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- $sRecurringTimeslotsPrepared is the return value of $wpdb->prepare() above.
                                $aRecurringTimeslots = $wpdb->get_results($sRecurringTimeslotsPrepared);

                                if(isset($aRecurringTimeslots) && !empty($aRecurringTimeslots) && is_array($aRecurringTimeslots))
                                {
                                    // Each series' header reads back what it has produced so far, which is the
                                    // one thing the six fields cannot tell the shop owner. Batched into two
                                    // grouped queries rather than two per series.
                                    $aRecurringIds     = wp_list_pluck($aRecurringTimeslots, 'id');
                                    $aSeriesSlotCounts = array();
                                    $aSeriesUsedCounts = array();
                                    if(!empty($aRecurringIds))
                                    {
                                        // The series are selected by the same product_id/deleted test as the
                                        // list above, as a subquery, so the SQL is one literal and the
                                        // product id is the only bound value.
                                        $sSeriesSlotsPrepared = $wpdb->prepare(
                                            'SELECT timeslot_recurring_id_fk, COUNT(*) as slot_count, SUM(available_slots) as place_count FROM %i WHERE deleted is NULL AND timeslot_recurring_id_fk IN (SELECT id FROM %i WHERE product_id = %d AND deleted is NULL) GROUP BY timeslot_recurring_id_fk;',
                                            $wpdb->prefix . 'tpfw_timeslots', $sRecurringTimeslotsTableName, $post->ID
                                        );
                                        // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- $sSeriesSlotsPrepared is the return value of $wpdb->prepare() above.
                                        $aSeriesSlotCounts = $wpdb->get_results($sSeriesSlotsPrepared, OBJECT_K);

                                        $sSeriesUsedPrepared = $wpdb->prepare(
                                            'SELECT s.timeslot_recurring_id_fk as rid, COUNT(*) as used_count FROM %i t INNER JOIN %i s ON s.id = t.timeslot_id WHERE t.deleted is NULL AND s.deleted is NULL AND s.timeslot_recurring_id_fk IN (SELECT id FROM %i WHERE product_id = %d AND deleted is NULL) GROUP BY s.timeslot_recurring_id_fk;',
                                            $wpdb->prefix . 'tpfw_timeslot_tickets', $wpdb->prefix . 'tpfw_timeslots', $sRecurringTimeslotsTableName, $post->ID
                                        );
                                        // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- $sSeriesUsedPrepared is the return value of $wpdb->prepare() above.
                                        $aSeriesUsedCounts = wp_list_pluck($wpdb->get_results($sSeriesUsedPrepared), 'used_count', 'rid');
                                    }

                                    foreach($aRecurringTimeslots as $iRecTimeslotKey => $oRecTimeslot)
                                    {
                                        if(!isset($oRecTimeslot->id) || empty($oRecTimeslot->id) || $oRecTimeslot->id == "") continue;

                                        $oSeriesSlots = isset($aSeriesSlotCounts[$oRecTimeslot->id]) ? $aSeriesSlotCounts[$oRecTimeslot->id] : null;

                                        $this->render_timeslot_series_row(array
                                        (
                                            'index'      => (int)$iRecTimeslotKey + 1,
                                            'id'         => $oRecTimeslot->id,
                                            'weekday'    => (int)$oRecTimeslot->weekday,
                                            'week_start' => (int)$oRecTimeslot->week_number_start,
                                            'week_end'   => (int)$oRecTimeslot->week_number_end,
                                            'time_start' => $oRecTimeslot->slot_start,
                                            'time_end'   => $oRecTimeslot->slot_end,
                                            'qty'        => (int)$oRecTimeslot->available_slots,
                                            'slots'      => ($oSeriesSlots !== null) ? (int)$oSeriesSlots->slot_count : 0,
                                            'places'     => ($oSeriesSlots !== null) ? (int)$oSeriesSlots->place_count : 0,
                                            'used'       => isset($aSeriesUsedCounts[$oRecTimeslot->id]) ? (int)$aSeriesUsedCounts[$oRecTimeslot->id] : 0,
                                        ));
                                    }
                                }
                            }
                            else
                            {
                                $sTimeslotsPrepared = $wpdb->prepare(
                                    'SELECT * FROM %i WHERE product_id = %d AND deleted is NULL AND timeslot_recurring_id_fk IS NULL ORDER BY start ASC;', $wpdb->prefix . 'tpfw_timeslots',
                                    $post->ID
                                );

                                // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- $sTimeslotsPrepared is the return value of $wpdb->prepare() above.
                                $aTimeslots         = $wpdb->get_results($sTimeslotsPrepared);
                                if(isset($aTimeslots) && !empty($aTimeslots) && is_array($aTimeslots))
                                {
                                    // Batch the per-timeslot "used" count into one grouped query instead of
                                    // one SELECT per row - avoids N+1 queries on product-edit pages with many timeslots.
                                    $aTimeslotIds       = wp_list_pluck($aTimeslots, 'id');
                                    $aTimeslotUsedCounts = array();
                                    if(!empty($aTimeslotIds))
                                    {
                                        // Same product_id/deleted/non-recurring test as the list above, as a
                                        // subquery, so the SQL is one literal.
                                        $sTimeslotUsedCountsPrepared = $wpdb->prepare(
                                            'SELECT timeslot_id, COUNT(*) as used_count FROM %i WHERE deleted is NULL AND timeslot_id IN (SELECT id FROM %i WHERE product_id = %d AND deleted is NULL AND timeslot_recurring_id_fk IS NULL) GROUP BY timeslot_id;',
                                            $wpdb->prefix . 'tpfw_timeslot_tickets', $wpdb->prefix . 'tpfw_timeslots', $post->ID
                                        );
                                        // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- $sTimeslotUsedCountsPrepared is the return value of $wpdb->prepare() above.
                                        $aTimeslotUsedCounts = wp_list_pluck($wpdb->get_results($sTimeslotUsedCountsPrepared), 'used_count', 'timeslot_id');
                                    }

                                    foreach($aTimeslots as $iTimeslotKey => $oTimeslot)
                                    {
                                        if(!isset($oTimeslot->id) || empty($oTimeslot->id) || $oTimeslot->id == "") continue;

                                        $this->render_timeslot_row(array
                                        (
                                            'index' => (int)$iTimeslotKey + 1,
                                            'id'    => $oTimeslot->id,
                                            'start' => $oTimeslot->start,
                                            'end'   => $oTimeslot->end,
                                            'qty'   => (int)$oTimeslot->available_slots,
                                            'used'  => isset($aTimeslotUsedCounts[$oTimeslot->id]) ? (int)$aTimeslotUsedCounts[$oTimeslot->id] : 0,
                                        ));
                                    }
                                }
                            }
                        ?>
                        </div>

                        <?php
                            // Shown and hidden by the admin script, which is the only side that knows
                            // whether a row has just been added or the filter has emptied the list.
                        ?>
                        <div class="tpfw-timeslot-empty" hidden>
                            <p class="tpfw-timeslot-empty-title"><?php echo esc_html__('No timeslots yet', 'tickets-passes-for-woocommerce'); ?></p>
                            <p class="tpfw-timeslot-empty-text">
                                <?php
                                    if($_timeslot_ticket_recurring_enable == 'yes')
                                    {
                                        echo esc_html__('Add a recurring timeslot to generate a weekly pattern of timeslots.', 'tickets-passes-for-woocommerce');
                                    }
                                    else
                                    {
                                        echo esc_html__('Add a timeslot, or turn on "Enable Recurring Timeslot Tickets" above to generate a weekly pattern instead.', 'tickets-passes-for-woocommerce');
                                    }
                                ?>
                            </p>
                        </div>

                        <div class="tpfw-timeslot-foot" hidden>
                            <span class="tpfw-timeslot-foot-summary"></span>
                            <span class="tpfw-timeslot-foot-note"></span>
                        </div>
                    </div>
                </div>
            </div>
        <?php
    }
 

    /**
     * Why a posted recurring rule cannot be saved, or '' when it can.
     *
     * Week numbers are ISO weeks (1-53), start <= end - equal weeks are a one-week series - and
     * the daily slot has to end after it starts.
     *
     * @param mixed $iWeekStart First ISO week.
     * @param mixed $iWeekEnd   Last ISO week, inclusive.
     * @param mixed $iWeekday   1 (Monday) to 7 (Sunday).
     * @param mixed $sTimeStart Slot start, HH:MM or HH:MM:SS.
     * @param mixed $sTimeEnd   Slot end, same format.
     * @return string Translated error, or ''.
     */
    public static function recurring_rule_error($iWeekStart, $iWeekEnd, $iWeekday, $sTimeStart, $sTimeEnd)
    {
        if(!filter_var($iWeekStart, FILTER_VALIDATE_INT) || !filter_var($iWeekEnd, FILTER_VALIDATE_INT)
            || (int)$iWeekStart < 1 || (int)$iWeekStart > 53
            || (int)$iWeekEnd < 1 || (int)$iWeekEnd > 53
            || (int)$iWeekStart > (int)$iWeekEnd)
            return __('Choose a valid start and end week in ascending order.', 'tickets-passes-for-woocommerce');
        if((int)$iWeekday < 1 || (int)$iWeekday > 7)
            return __('Choose a weekday from Monday to Sunday.', 'tickets-passes-for-woocommerce');
        if(!preg_match('/^(?:[01][0-9]|2[0-3]):[0-5][0-9](?::[0-5][0-9])?$/', (string)$sTimeStart)
            || !preg_match('/^(?:[01][0-9]|2[0-3]):[0-5][0-9](?::[0-5][0-9])?$/', (string)$sTimeEnd)
            || strtotime('1970-01-01 ' . $sTimeStart) >= strtotime('1970-01-01 ' . $sTimeEnd))
            return __('The slot end time must be later than its start time.', 'tickets-passes-for-woocommerce');
        return '';
    }

    /**
     * Why a posted timeslot row cannot be saved, or '' when it can - checked before any id or
     * row is written.
     *
     * @param mixed $aRow       One posted row.
     * @param bool  $bRecurring Whether it is a recurring rule rather than a single slot.
     * @return string Translated error, or ''.
     */
    public function timeslot_row_error($aRow, $bRecurring)
    {
        if(!is_array($aRow) || !isset($aRow['qty']) || !preg_match('/^[1-9][0-9]*$/', (string)$aRow['qty']))
            return __('Enter a positive slot quantity.', 'tickets-passes-for-woocommerce');
        if($bRecurring)
            return self::recurring_rule_error($aRow['week-number-start'] ?? '', $aRow['week-number-end'] ?? '', $aRow['weekday'] ?? '', $aRow['time-start'] ?? '', $aRow['time-end'] ?? '');
        $oStart = $this->oFunctions->parse_admin_datetime($aRow['start'] ?? '');
        $oEnd = $this->oFunctions->parse_admin_datetime($aRow['end'] ?? '');
        if(!$oStart || !$oEnd || $oStart >= $oEnd)
            return __('The slot needs valid dates and an end later than its start.', 'tickets-passes-for-woocommerce');
        return '';
    }

    /**
     * Whether a posted value is an id the product screen gave a row it added: the exact format of
     * generateNanoId(). Untrusted: $mID, from the request; anything but such a string is refused.
     *
     * @param mixed $mID Posted value.
     * @return bool
     */
    private static function is_new_row_id($mID)
    {
        return is_string($mID) && preg_match('/^[0-9A-Za-z]{21}$/D', $mID) === 1;
    }

    /**
     * Whether a saved row no longer holds anything this page knew it to hold, or was cancelled.
     *
     * Untrusted: $aOrig and $sPosted, from the request; only compared here, as strings. Without
     * $aOrig (a page that posts none) only a cancelled row counts.
     *
     * @param object $oSaved  The stored row, with its deleted column.
     * @param string $sSaved  Its values, joined as render_timeslot_row() joins them.
     * @param string $sPosted The posted values, joined the same way.
     * @param array  $aOrig   What the row held when the page opened, then all the page sent since.
     * @return bool
     */
    private static function saved_row_is_stale($oSaved, $sSaved, $sPosted, $aOrig)
    {
        return !empty($oSaved->deleted) || ($aOrig && $sSaved !== $sPosted && !in_array($sSaved, $aOrig, true));
    }

    /**
     * Persists the "Timeslot Settings" panel, including the whole timeslot table.
     *
     * Every posted row is upserted (ON DUPLICATE KEY UPDATE) so editing an existing slot keeps its
     * id - and therefore the tickets already issued against it. New rows get the nano id the product
     * screen gave them (new-id), or a fresh one without it.
     * A row that fails timeslot_row_error() - no quantity, bad dates, an end not after the start -
     * or, for new rows only, starts in the past (the min-date the admin JS enforces, for anyone
     * posting directly) is not written, and an admin notice says why. So does a failed write, a
     * posted id or recurring-id that is not one of this product's own rows, and a saved slot with
     * live tickets whose start or end was changed. A generated slot the admin changed becomes
     * manual, so create_recurring_timeslots() leaves it alone. A row the admin did not touch is not
     * written, and one they did touch is refused if it was changed or cancelled after the page opened.
     *
     * @param int $post_id Product id being saved.
     * @return void
     */
    public function tpfw_wc_timeslot_settings_tab_save($post_id)
    {
        if($this->settings_form_was_cut())
        {
            /* translators: %d: the server's max_input_vars limit. */
            WC_Admin_Meta_Boxes::add_error(sprintf(__('The timeslot settings were not saved: the server accepts at most %d form fields at once, and this product sends more. Ask your host to raise the PHP setting max_input_vars, then save again.', 'tickets-passes-for-woocommerce'), (int)ini_get('max_input_vars')));
            return;
        }
        $fnSaveMeta = function($sKey, $mValue) use ($post_id)
        {
            if(!$this->oFunctions->save_admin_meta($post_id, $sKey, $mValue))
                WC_Admin_Meta_Boxes::add_error(__('Timeslot setting could not be saved. Retry.', 'tickets-passes-for-woocommerce'));
        };
        // phpcs:ignore WordPress.Security.NonceVerification.Missing -- WooCommerce verifies woocommerce_meta_nonce in WC_Admin_Meta_Boxes::save_meta_boxes() before firing the woocommerce_process_product_meta_* hook this runs on.
        $_timeslots                          = map_deep(wp_unslash($_POST['timeslots'] ?? array()), 'sanitize_text_field');
        // phpcs:ignore WordPress.Security.NonceVerification.Missing -- WooCommerce verifies woocommerce_meta_nonce in WC_Admin_Meta_Boxes::save_meta_boxes() before firing the woocommerce_process_product_meta_* hook this runs on.
        $_timeslot_ticket_note               = mb_substr(sanitize_textarea_field(wp_unslash($_POST['_tpfw_timeslot_ticket_note'] ?? '')), 0, 350);
        if($_timeslot_ticket_note != '')
        {
            $fnSaveMeta('_tpfw_timeslot_ticket_note', $_timeslot_ticket_note);
        }
        else
        {
            delete_post_meta($post_id, '_tpfw_timeslot_ticket_note');
        }

        // phpcs:ignore WordPress.Security.NonceVerification.Missing -- WooCommerce verifies woocommerce_meta_nonce in WC_Admin_Meta_Boxes::save_meta_boxes() before firing the woocommerce_process_product_meta_* hook this runs on.
        $_timeslot_ticket_recurring_enable   = sanitize_text_field(wp_unslash($_POST['_tpfw_timeslot_ticket_recurring_enable'] ?? ''));        
        
        global $wpdb;
        $sCurrentDatetime             = current_time('mysql');        
        $sTimeslotTableName           = $wpdb->prefix.'tpfw_timeslots';
        $sRecurringTimeslotsTableName = $wpdb->prefix.'tpfw_timeslots_recurring';

        if(!empty($_timeslots) && !is_array($_timeslots)) WC_Admin_Meta_Boxes::add_error(__('Timeslots must be submitted as rows.', 'tickets-passes-for-woocommerce'));
        if(!empty($_timeslots) && is_array($_timeslots))
        {
            // Untrusted: every posted id and recurring-id. The upserts below match on id alone, and
            // timeslot ids are public on the product page, so a posted id is only accepted when it
            // already belongs to THIS product (exact match against its own rows) - otherwise
            // anyone allowed to edit one product could move or resize another product's slots.
            $aOwnTimeslots    = array_column((array)$wpdb->get_results($wpdb->prepare('SELECT id, start, end, available_slots, deleted FROM %i WHERE product_id = %d', $sTimeslotTableName, $post_id)), null, 'id');
            $aOwnRecurringIDs = array_flip((array)$wpdb->get_col($wpdb->prepare('SELECT id FROM %i WHERE product_id = %d', $sRecurringTimeslotsTableName, $post_id)));
            foreach($_timeslots as $iTimeslotKey => $oTimeslot)
            {
                $bRecurringRow = is_array($oTimeslot) && (isset($oTimeslot['week-number-start']) || isset($oTimeslot['week-number-end']));
                // Series rows stay in the form, and post, after "Enable Recurring" is unticked.
                // They are left as saved (the generator skips a product with recurring off)
                // instead of failing validation as the one-off slots they never were.
                if($bRecurringRow && $_timeslot_ticket_recurring_enable != 'yes') continue;
                $sRowError = $this->timeslot_row_error($oTimeslot, $bRecurringRow);
                if($sRowError !== '') { WC_Admin_Meta_Boxes::add_error($sRowError); continue; }
                $bIsNewTimeslot = (!isset($oTimeslot['id']) || empty($oTimeslot['id']) || $oTimeslot['id'] == "");
                $mParentID      = $oTimeslot['recurring-id'] ?? '';
                // Preview on a draft saves the rows, but the open editor still holds them without an
                // id and Publish posts them again; new-id is how that second post finds the first.
                // Untrusted: new-id. Used only in the plugin's own format and without an id, bound
                // through prepare(), and looked up in the whole table because the upserts match on id
                // alone: another product's row or a cancelled one is refused, one of this product's
                // goes on as the saved row it is, sold check and lock included. No answer saves nothing.
                $sNewID = $bIsNewTimeslot && self::is_new_row_id($oTimeslot['new-id'] ?? '') ? $oTimeslot['new-id'] : '';
                if($sNewID !== '')
                {
                    $oKnown = $wpdb->get_row($wpdb->prepare('SELECT id, product_id, deleted FROM %i WHERE id = %s', $bRecurringRow ? $sRecurringTimeslotsTableName : $sTimeslotTableName, $sNewID));
                    $sNewIDError = '';
                    if($wpdb->last_error !== '')
                        $sNewIDError = $bRecurringRow ? __('Recurring timeslot could not be saved. Retry.', 'tickets-passes-for-woocommerce') : __('Timeslot could not be saved. Retry.', 'tickets-passes-for-woocommerce');
                    else if($oKnown && (int)$oKnown->product_id !== (int)$post_id)
                        $sNewIDError = __('A timeslot that does not belong to this product was not saved.', 'tickets-passes-for-woocommerce');
                    else if($oKnown && $oKnown->deleted !== null)
                        $sNewIDError = $bRecurringRow ? __('Recurring rule is missing or already cancelled.', 'tickets-passes-for-woocommerce') : __('Timeslot is missing or already cancelled.', 'tickets-passes-for-woocommerce');
                    if($sNewIDError !== '') { WC_Admin_Meta_Boxes::add_error($sNewIDError); continue; }
                    if($oKnown)
                    {
                        $oTimeslot['id'] = $oKnown->id;
                        $bIsNewTimeslot  = false;
                    }
                }
                // orig is what the row held when the page opened, then every value the page has sent
                // since: Preview saves in another tab, so the stored row may hold one of those. A row
                // posted as orig's only value was not edited: writing it would undo what a colleague or
                // the hourly job changed since, and the row may be gone. Time fields post with or
                // without seconds. Untrusted: orig, only ever compared; a forged one can only make
                // this save skip or refuse the row, or write what a form without it would.
                $fnSeconds = function($mState) { return preg_replace('/\|(\d\d:\d\d)(?=\|)/', '|$1:00', $mState); };
                $sPosted   = $fnSeconds($bRecurringRow
                    ? implode('|', array((int)$oTimeslot['weekday'], (int)$oTimeslot['week-number-start'], (int)$oTimeslot['week-number-end'], $oTimeslot['time-start'], $oTimeslot['time-end'], $oTimeslot['qty']))
                    : $oTimeslot['start'] . '|' . $oTimeslot['end'] . '|' . $oTimeslot['qty']);
                $aOrig     = is_string($oTimeslot['orig'] ?? null) && $oTimeslot['orig'] !== '' ? $fnSeconds(explode(';', $oTimeslot['orig'])) : array();
                if(!$bIsNewTimeslot && $aOrig && !array_diff($aOrig, array($sPosted))) continue;
                if((!$bIsNewTimeslot && (!is_string($oTimeslot['id']) || !isset(($bRecurringRow ? $aOwnRecurringIDs : $aOwnTimeslots)[$oTimeslot['id']])))
                    || (!$bRecurringRow && !empty($mParentID) && (!is_string($mParentID) || !isset($aOwnRecurringIDs[$mParentID]))))
                {
                    WC_Admin_Meta_Boxes::add_error(__('A timeslot that does not belong to this product was not saved.', 'tickets-passes-for-woocommerce'));
                    continue;
                }
                if($bIsNewTimeslot)
                {
                    $sTempTimeslotID                 = $sNewID !== '' ? $sNewID : $this->oFunctions->generateNanoId();
                    $_timeslots[$iTimeslotKey]['id'] = $sTempTimeslotID;
                    $oTimeslot['id']                 = $sTempTimeslotID;
                }
                
                if($bRecurringRow)
                {   
                    $iRecTimeslotWeekStart = $oTimeslot['week-number-start'];
                    $iRecTimeslotWeekEnd   = $oTimeslot['week-number-end'];
                    // Already validated by timeslot_row_error() above.
                    $iWeekDay              = (int)$oTimeslot['weekday'];
                    $sTimeStart            = $oTimeslot['time-start'];
                    $sTimeEnd              = $oTimeslot['time-end'];
                    // A saved rule whose weeks, weekday and times come back unchanged keeps its stored
                    // dates, whatever the year is now: only its places can have changed, and working the
                    // year out again would restart a finished series. Untrusted: the posted id, checked
                    // against this product's own above and bound through prepare(). No answer saves nothing.
                    $bSameRule = false;
                    if(!$bIsNewTimeslot)
                    {
                        $oSavedRule = $wpdb->get_row($wpdb->prepare(
                            'SELECT start, end, slot_start, slot_end, weekday, week_number_start, week_number_end, available_slots, deleted FROM %i WHERE id = %s',
                            $sRecurringTimeslotsTableName, $oTimeslot['id']
                        ));
                        if(!$oSavedRule) { WC_Admin_Meta_Boxes::add_error(__('Recurring timeslot could not be saved. Retry.', 'tickets-passes-for-woocommerce')); continue; }
                        // shortcut: read just before the write, not under a lock; take tpfw_recurring_<id> if two saves in the same instant ever matter.
                        if(self::saved_row_is_stale($oSavedRule, $aOrig ? $fnSeconds(implode('|', array((int)$oSavedRule->weekday, (int)$oSavedRule->week_number_start, (int)$oSavedRule->week_number_end, $oSavedRule->slot_start, $oSavedRule->slot_end, (int)$oSavedRule->available_slots))) : '', $sPosted, $aOrig))
                        {
                            /* translators: %s: the saved start of the recurring timeslot's first week. */
                            WC_Admin_Meta_Boxes::add_error(sprintf(__('The recurring timeslot starting %s was changed or cancelled after you opened this page, so your change was not saved. Check the timeslots and make your change again if it is still needed.', 'tickets-passes-for-woocommerce'), (string)$oSavedRule->start));
                            continue;
                        }
                        $bSameRule = (int)$oSavedRule->week_number_start === (int)$iRecTimeslotWeekStart && (int)$oSavedRule->week_number_end === (int)$iRecTimeslotWeekEnd && (int)$oSavedRule->weekday === $iWeekDay
                            && strtotime('1970-01-01 ' . $oSavedRule->slot_start) === strtotime('1970-01-01 ' . $sTimeStart)
                            && strtotime('1970-01-01 ' . $oSavedRule->slot_end) === strtotime('1970-01-01 ' . $sTimeEnd);
                    }
                    // Week numbers are ISO-8601 weeks of the current year (what every calendar
                    // shows), resolved with setISODate() so "week 34, Monday" lands on the
                    // Monday of ISO week 34. The old "Jan 1 + N*7 + weekday - 3 days" arithmetic
                    // was off by up to three days depending on which weekday the year started.
                    $fnWeekdayOfWeek       = function($iWeekNumber, $sYear) use ($iWeekDay)
                    {
                        $oDate = new DateTime('now', wp_timezone());
                        $oDate->setISODate((int) $sYear, (int) $iWeekNumber, max(1, min(7, $iWeekDay)));
                        return $oDate->format('Y-m-d');
                    };

                    // The ISO year ('o'), not the calendar year: on 1-3 January 2027 the calendar
                    // shows week 53 of 2026, and 2027 has no week 53. Untrusted: nothing - the clock.
                    $sCurrentYear          = gmdate('o', current_time('timestamp'));
                    $sRecStart             = $fnWeekdayOfWeek($iRecTimeslotWeekStart, $sCurrentYear) . ' ' . $oTimeslot['time-start'];
                    $sRecEnd               = $fnWeekdayOfWeek($iRecTimeslotWeekEnd, $sCurrentYear) . ' ' . $oTimeslot['time-start'];
                    // A run is only stale once its LAST week has gone. Rolling as soon as the
                    // first week had passed threw a series that began earlier this month a full
                    // year forward, so every week of it still to come vanished off the calendar.
                    // "Gone" is the end of that week (its Sunday), not the run's weekday in it: the
                    // untouched default row ends in the current week, so on 29 December 2026 its
                    // Monday of week 53 had passed and the run rolled to 2027, which has no week 53.
                    // Untrusted: the posted week, already validated by timeslot_row_error() above.
                    $oRunEnd = new DateTime('now', wp_timezone());
                    $oRunEnd->setISODate((int)$sCurrentYear, (int)$iRecTimeslotWeekEnd, 7);
                    if(!$bSameRule && $oRunEnd->format('Y-m-d') . ' 23:59:59' < current_time('mysql'))
                    {
                        $sCurrentYear = (string)((int)$sCurrentYear + 1);
                        $sRecStart    = $fnWeekdayOfWeek($iRecTimeslotWeekStart, $sCurrentYear) . ' ' . $oTimeslot['time-start'];
                        $sRecEnd      = $fnWeekdayOfWeek($iRecTimeslotWeekEnd, $sCurrentYear) . ' ' . $oTimeslot['time-start'];
                    }
                    // setISODate() rolls a week the year does not have into the next one, so week
                    // 53 of a 52-week year quietly became week 1 of the year after.
                    $iWeeksInYear = (int)gmdate('W', strtotime($sCurrentYear . '-12-28'));
                    if(!$bSameRule && (int)$iRecTimeslotWeekEnd > $iWeeksInYear)
                    {
                        /* translators: 1: week number, 2: year, 3: last ISO week of that year. */
                        WC_Admin_Meta_Boxes::add_error(sprintf(__('Week %1$d does not exist in %2$s; its last week is %3$d.', 'tickets-passes-for-woocommerce'), (int)$iRecTimeslotWeekEnd, $sCurrentYear, $iWeeksInYear));
                        continue;
                    }
                    if($bSameRule)
                    {
                        $sRecStart = $oSavedRule->start;
                        $sRecEnd   = $oSavedRule->end;
                    }

                    // %i for the table name and unquoted placeholders, like every other query in
                    // this file - prepare() adds its own quoting, and the interpolated table name
                    // plus "%s" pairs made WordPress emit a _doing_it_wrong on every save.
                    $sCreateRecTimeslotPrepared = $wpdb->prepare(
                        '     INSERT INTO %i (id, start, end, slot_start, slot_end, weekday, week_number_start, week_number_end, available_slots, product_id, user_id, created, updated)
                                    VALUES (%s, %s, %s, %s, %s, %d, %d, %d, %d, %d, %d, %s, %s)
                                    ON DUPLICATE KEY UPDATE
                                    start=%s, end=%s, slot_start=%s, slot_end=%s, weekday=%d, week_number_start=%d, week_number_end=%d, available_slots=%d, updated=%s;',
                        array(
                            $sRecurringTimeslotsTableName,
                            //insert
                            $oTimeslot['id'],
                            $sRecStart,
                            $sRecEnd,
                            $sTimeStart,
                            $sTimeEnd,
                            $iWeekDay,
                            $iRecTimeslotWeekStart,  
                            $iRecTimeslotWeekEnd,
                            $oTimeslot['qty'],
                            $post_id,
                            get_current_user_id(),                            
                            $sCurrentDatetime, 
                            $sCurrentDatetime,
    
                            //update
                            $sRecStart,
                            $sRecEnd,
                            $sTimeStart,
                            $sTimeEnd,
                            $iWeekDay,
                            $iRecTimeslotWeekStart,  
                            $iRecTimeslotWeekEnd,
                            $oTimeslot['qty'],                            
                            $sCurrentDatetime,                
                        )            
                    );        
                    // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- $sCreateRecTimeslotPrepared is the return value of $wpdb->prepare() above.
                    if($wpdb->query($sCreateRecTimeslotPrepared) === false)
                        WC_Admin_Meta_Boxes::add_error(__('Recurring timeslot could not be saved. Retry.', 'tickets-passes-for-woocommerce'));
                } 
                else if(isset($oTimeslot['start']) && !empty($oTimeslot['start']))
                {
                    // Mirrors the admin JS's min-date restriction server-side, for anyone bypassing
                    // it via devtools/direct POST - only applies to genuinely new rows, so existing
                    // timeslots that are now in the past (already happened) still save unchanged.
                    if($bIsNewTimeslot && strtotime($oTimeslot['start']) < strtotime($sCurrentDatetime)) { WC_Admin_Meta_Boxes::add_error(__('A new timeslot must start in the future.', 'tickets-passes-for-woocommerce')); continue; }
                    // A row that already holds the posted values needs no lock and no write; the form posts every slot.
                    $oStored = $bIsNewTimeslot ? null : $aOwnTimeslots[$oTimeslot['id']];
                    if($oStored && empty($oStored->deleted) && $oStored->start === $oTimeslot['start'] && $oStored->end === $oTimeslot['end'] && (int)$oStored->available_slots === (int)$oTimeslot['qty']) continue;
                    // Untrusted: the posted start/end/qty (format checked by timeslot_row_error()).
                    // Issued tickets carry the slot's times in their own valid_from/valid_to, which
                    // this save does not touch, so a slot with live tickets keeps its times: moved,
                    // every sold code would fail check-in at the new time, and a buyer holding the slot would pay for the old one. Places cannot drop below
                    // what is sold plus unexpired holds, or a paid line would be refused at issuance.
                    // For a saved slot the checks and the write run under the slot lock issuance
                    // takes, so a ticket issued meanwhile is seen. A failed read saves nothing.
                    $fnSaveSlot = function($sSQL) use ($wpdb, $oTimeslot, $bIsNewTimeslot, $sTimeslotTableName, $sCurrentDatetime, $post_id, $sPosted, $aOrig)
                    {
                        if(!$bIsNewTimeslot)
                        {
                            $oSaved = $wpdb->get_row($wpdb->prepare(
                                'SELECT s.start, s.end, s.available_slots, s.deleted, s.timeslot_recurring_id_fk, (SELECT COUNT(*) FROM %i t WHERE t.timeslot_id = s.id AND t.deleted IS NULL) AS sold, (SELECT COALESCE(SUM(r.quantity), 0) FROM %i r WHERE r.timeslot_id = s.id AND r.deleted IS NULL AND r.valid_to > %s) AS reserved FROM %i s WHERE s.id = %s',
                                $wpdb->prefix . 'tpfw_timeslot_tickets', $wpdb->prefix . 'tpfw_timeslot_reservations', $sCurrentDatetime, $sTimeslotTableName, $oTimeslot['id']
                            ));
                            if(!$oSaved) { WC_Admin_Meta_Boxes::add_error(__('A timeslot could not be checked for sold tickets, so it was not saved. Retry.', 'tickets-passes-for-woocommerce')); return; }
                            if(self::saved_row_is_stale($oSaved, $aOrig ? $oSaved->start . '|' . $oSaved->end . '|' . (int)$oSaved->available_slots : '', $sPosted, $aOrig))
                            {
                                /* translators: %s: the saved start of the timeslot. */
                                WC_Admin_Meta_Boxes::add_error(sprintf(__('The timeslot starting %s was changed or cancelled after you opened this page, so your change was not saved. Check the timeslots and make your change again if it is still needed.', 'tickets-passes-for-woocommerce'), (string)$oSaved->start));
                                return;
                            }
                            if(((int)$oSaved->sold > 0 || (int)$oSaved->reserved > 0) && ((string)$oSaved->start !== $oTimeslot['start'] || (string)$oSaved->end !== $oTimeslot['end']))
                            {
                                /* translators: %s: the saved start of the timeslot. */
                                WC_Admin_Meta_Boxes::add_error(sprintf(__('The timeslot starting %s has sold tickets or held places, so its start and end cannot be changed. It was not saved.', 'tickets-passes-for-woocommerce'), (string)$oSaved->start));
                                return;
                            }
                            if((int)$oTimeslot['qty'] < (int)$oSaved->sold + (int)$oSaved->reserved)
                            {
                                /* translators: 1: the saved start of the timeslot, 2: places sold or held. */
                                WC_Admin_Meta_Boxes::add_error(sprintf(__('The timeslot starting %1$s has %2$d places sold or held, so it cannot have fewer places. It was not saved.', 'tickets-passes-for-woocommerce'), (string)$oSaved->start, (int)$oSaved->sold + (int)$oSaved->reserved));
                                return;
                            }
                            // The generator fills every rule start its series has no row for, deleted rows
                            // included, so moving a generated slot leaves a deleted row at the old start.
                            // Written first: if it fails the slot stays put. Untrusted: nothing posted, the
                            // values are the stored row's, bound through prepare().
                            if(!empty($oSaved->timeslot_recurring_id_fk) && (string)$oSaved->start !== $oTimeslot['start']
                                && $wpdb->query($wpdb->prepare(
                                    'INSERT INTO %i (id, product_id, user_id, start, end, available_slots, `manual`, timeslot_recurring_id_fk, created, updated, deleted)
                                                         VALUES (%s, %d, %d, %s, %s, %d, 1, %s, %s, %s, %s)',
                                    $sTimeslotTableName, $this->oFunctions->generateNanoId(), $post_id, get_current_user_id(), $oSaved->start, $oSaved->end, $oSaved->available_slots,
                                    $oSaved->timeslot_recurring_id_fk, $sCurrentDatetime, $sCurrentDatetime, $sCurrentDatetime
                                )) === false)
                            {
                                WC_Admin_Meta_Boxes::add_error(__('Timeslot could not be saved. Retry.', 'tickets-passes-for-woocommerce'));
                                return;
                            }
                        }
                        // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- $sSQL is the return value of $wpdb->prepare() at the call site.
                        if($wpdb->query($sSQL) === false)
                            WC_Admin_Meta_Boxes::add_error(__('Timeslot could not be saved. Retry.', 'tickets-passes-for-woocommerce'));
                    };
                    $fnRunSave = function($sSQL) use ($wpdb, $fnSaveSlot, $bIsNewTimeslot, $oTimeslot)
                    {
                        if($bIsNewTimeslot) { $fnSaveSlot($sSQL); return; }
                        list($bRan) = $this->oFunctions->with_named_lock($wpdb, 'tpfw_timeslot_' . $oTimeslot['id'], function() use ($fnSaveSlot, $sSQL) { $fnSaveSlot($sSQL); return true; }, true);
                        if(!$bRan) WC_Admin_Meta_Boxes::add_error(__('The timeslot is being booked right now, so it was not saved. Retry in a moment.', 'tickets-passes-for-woocommerce'));
                    };
                    // Both upserts mark an edited slot manual, which keeps the generator off it. That
                    // assignment stays first: MySQL runs them in order, so after start=... the
                    // comparison would see the new values and never differ.
                    if(isset($oTimeslot['recurring-id']) && !empty($oTimeslot['recurring-id']) && $oTimeslot['recurring-id'] != "")
                    {
                        $sCreateTimeslotPrepared = $wpdb->prepare(
                            '     INSERT INTO %i (id, product_id, user_id, start, end, available_slots, `manual`, timeslot_recurring_id_fk, created, updated)                     
                                                         VALUES (%s, %d, %d, %s, %s, %d, 1, %s, %s, %s)
                                                         ON DUPLICATE KEY UPDATE
                                                         `manual` = IF(start <> %s OR end <> %s OR available_slots <> %d, 1, `manual`),
                                                         start=%s, end=%s, available_slots=%d, updated=%s;',
                            array(
				$sTimeslotTableName, 
                                //insert
                                $oTimeslot['id'],
                                $post_id,
                                get_current_user_id(),  
                                $oTimeslot['start'], 
                                $oTimeslot['end'],
                                $oTimeslot['qty'],
                                $oTimeslot['recurring-id'],
                                $sCurrentDatetime, 
                                $sCurrentDatetime,
        
                                //update
                                $oTimeslot['start'], 
                                $oTimeslot['end'],
                                $oTimeslot['qty'],
                                $oTimeslot['start'], 
                                $oTimeslot['end'],
                                $oTimeslot['qty'],                        
                                $sCurrentDatetime,                
                            )            
                        );        
                        $fnRunSave($sCreateTimeslotPrepared);
                    }                              
                    else
                    {
                        $sCreateTimeslotPrepared = $wpdb->prepare(
                            '     INSERT INTO %i (id, product_id, user_id, start, end, available_slots, `manual`, created, updated)                     
                                                         VALUES (%s, %d, %d, %s, %s, %d, 1, %s, %s)
                                                         ON DUPLICATE KEY UPDATE
                                                         `manual` = IF(start <> %s OR end <> %s OR available_slots <> %d, 1, `manual`),
                                                         start=%s, end=%s, available_slots=%d, updated=%s;',
                            array(
				$sTimeslotTableName, 
                                //insert
                                $oTimeslot['id'],
                                $post_id,
                                get_current_user_id(),  
                                $oTimeslot['start'], 
                                $oTimeslot['end'],
                                $oTimeslot['qty'],
                                $sCurrentDatetime, 
                                $sCurrentDatetime,
        
                                //update
                                $oTimeslot['start'], 
                                $oTimeslot['end'],
                                $oTimeslot['qty'],
                                $oTimeslot['start'], 
                                $oTimeslot['end'],
                                $oTimeslot['qty'],                        
                                $sCurrentDatetime,                
                            )            
                        );        
                        $fnRunSave($sCreateTimeslotPrepared);
                    }        
                }                
            }               
        }        

        // Untrusted: three posted numbers. Issuance refuses a product whose value is missing or
        // not positive (create_timeslot_ticket_unlocked()), so blank never means "default" and
        // the field cannot be cleared: only a whole number from 1 to its column's range is
        // stored, anything else keeps the saved value and says why - the same rule as
        // save_settings_cards(). A field that was not posted at all is left alone.
        $aPositiveFields = array(
            '_tpfw_timeslot_ticket_before_checkin_duration' => array(2147483647, __('Enter a positive before check-in duration.', 'tickets-passes-for-woocommerce')),
            '_tpfw_timeslot_ticket_cooldown_sec'            => array(2147483647, __('Enter a positive cooldown duration.', 'tickets-passes-for-woocommerce')),
            '_tpfw_timeslot_ticket_max_usage'               => array(4294967295, __('Enter a positive whole number of max uses.', 'tickets-passes-for-woocommerce')),
        );
        foreach($aPositiveFields as $sKey => list($iMax, $sError))
        {
            // phpcs:ignore WordPress.Security.NonceVerification.Missing -- WooCommerce verifies woocommerce_meta_nonce in WC_Admin_Meta_Boxes::save_meta_boxes() before firing the woocommerce_process_product_meta_* hook this runs on.
            if(!isset($_POST[$sKey])) continue;
            // phpcs:ignore WordPress.Security.NonceVerification.Missing -- nonce verified by WooCommerce (see above). An array becomes '' and fails the regex.
            $sValue = sanitize_text_field(wp_unslash($_POST[$sKey]));
            if(preg_match('/^[1-9][0-9]{0,9}$/', $sValue) && (int)$sValue <= $iMax) $fnSaveMeta($sKey, (int)$sValue);
            else WC_Admin_Meta_Boxes::add_error($sError);
        }

        // phpcs:ignore WordPress.Security.NonceVerification.Missing -- WooCommerce verifies woocommerce_meta_nonce in WC_Admin_Meta_Boxes::save_meta_boxes() before firing the woocommerce_process_product_meta_* hook this runs on.
        $_timeslot_ticket_reservation_enable = sanitize_text_field(wp_unslash($_POST['_tpfw_timeslot_ticket_reservation_enable'] ?? ''));
        if($_timeslot_ticket_reservation_enable == 'yes')
        {            
            
            // phpcs:ignore WordPress.Security.NonceVerification.Missing -- WooCommerce verifies woocommerce_meta_nonce in WC_Admin_Meta_Boxes::save_meta_boxes() before firing the woocommerce_process_product_meta_* hook this runs on.
            $_timeslot_ticket_reservation_order_duration = max(60, (int)sanitize_text_field(wp_unslash($_POST['_tpfw_timeslot_ticket_reservation_order_duration'] ?? '600')));
            // Both selects post an array (name="...[]"). Each entry is validated against the
            // statuses the select offers; sanitize_text_field() on the array used to return ''
            // so the admin's choice was never stored and the cron always fell back to defaults.
            $aAllowedStatuses = array('pending', 'on-hold', 'cancelled', 'failed', 'checkout-draft');
            $fnStatusList     = function($mRaw) use ($aAllowedStatuses)
            {
                $aRaw = array_map('sanitize_key', (array) wp_unslash($mRaw));
                return array_values(array_intersect($aRaw, $aAllowedStatuses));
            };
            // phpcs:ignore WordPress.Security.NonceVerification.Missing,WordPress.Security.ValidatedSanitizedInput.MissingUnslash,WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- WooCommerce verifies woocommerce_meta_nonce before firing this hook; $fnStatusList() unslashes, sanitizes and safelists every entry.
            $_timeslot_ticket_orderline_status_delete    = $fnStatusList($_POST['_tpfw_timeslot_ticket_orderline_status_delete'] ?? array());
            // phpcs:ignore WordPress.Security.NonceVerification.Missing,WordPress.Security.ValidatedSanitizedInput.MissingUnslash,WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- see above; $fnStatusList() unslashes, sanitizes and safelists every entry.
            $_timeslot_ticket_reservation_status_delete  = $fnStatusList($_POST['_tpfw_timeslot_ticket_reservation_status_delete'] ?? array());
            // phpcs:ignore WordPress.Security.NonceVerification.Missing -- WooCommerce verifies woocommerce_meta_nonce in WC_Admin_Meta_Boxes::save_meta_boxes() before firing the woocommerce_process_product_meta_* hook this runs on.
            $_timeslot_ticket_reservation_duration       = sanitize_text_field(wp_unslash($_POST['_tpfw_timeslot_ticket_reservation_duration'] ?? ''));
            // Seconds, same rule as the durations above: a whole number from 1 to INT range. Without
            // one nothing here is saved, the on/off switch included: reservations on with no
            // duration never hold a place, yet issuance demands a hold, so every paid order failed.
            if(!preg_match('/^[1-9][0-9]{0,9}$/', $_timeslot_ticket_reservation_duration) || (int)$_timeslot_ticket_reservation_duration > 2147483647)
            {
                WC_Admin_Meta_Boxes::add_error(__('Enter a positive reservation duration.', 'tickets-passes-for-woocommerce'));
            }
            else
            {
                $fnSaveMeta('_tpfw_timeslot_ticket_reservation_enable', $_timeslot_ticket_reservation_enable);
                $fnSaveMeta('_tpfw_timeslot_ticket_reservation_duration', (int)$_timeslot_ticket_reservation_duration);
                $fnSaveMeta('_tpfw_timeslot_ticket_reservation_order_duration', $_timeslot_ticket_reservation_order_duration);
                $fnSaveMeta('_tpfw_timeslot_ticket_orderline_status_delete', $_timeslot_ticket_orderline_status_delete);
                $fnSaveMeta('_tpfw_timeslot_ticket_reservation_status_delete', $_timeslot_ticket_reservation_status_delete);
            }            
        }
        else
        {
            $fnSaveMeta('_tpfw_timeslot_ticket_reservation_enable', $_timeslot_ticket_reservation_enable);
            // Deleted, not saved empty: an empty list now means "clean up nothing", while a
            // missing one gives the defaults back when reservations are turned on again.
            delete_post_meta($post_id, '_tpfw_timeslot_ticket_orderline_status_delete');
            delete_post_meta($post_id, '_tpfw_timeslot_ticket_reservation_status_delete');
            delete_post_meta($post_id, '_tpfw_timeslot_ticket_reservation_duration');
            delete_post_meta($post_id, '_tpfw_timeslot_ticket_reservation_order_duration');
        }

        $fnSaveMeta('_tpfw_timeslot_ticket_recurring_enable', $_timeslot_ticket_recurring_enable);
        if($_timeslot_ticket_recurring_enable == 'yes')
        {                
            // phpcs:ignore WordPress.Security.NonceVerification.Missing -- WooCommerce verifies woocommerce_meta_nonce in WC_Admin_Meta_Boxes::save_meta_boxes() before firing the woocommerce_process_product_meta_* hook this runs on.
            $_timeslot_ticket_recurring_future  = sanitize_text_field(wp_unslash($_POST['_tpfw_timeslot_ticket_recurring_future'] ?? ''));
            // Weeks ahead, from the field's min of 2 up to 106: a series is weeks of this year or
            // the next, so it never runs further out than that and a larger horizon adds nothing.
            // Not posted at all: left alone, as the fields above.
            // phpcs:ignore WordPress.Security.NonceVerification.Missing -- WooCommerce verifies woocommerce_meta_nonce in WC_Admin_Meta_Boxes::save_meta_boxes() before firing the woocommerce_process_product_meta_* hook this runs on.
            if(isset($_POST['_tpfw_timeslot_ticket_recurring_future']))
            {
                if(preg_match('/^[1-9][0-9]{0,2}$/', $_timeslot_ticket_recurring_future) && (int)$_timeslot_ticket_recurring_future >= 2 && (int)$_timeslot_ticket_recurring_future <= self::RECURRING_FUTURE_MAX_WEEKS)
                    $fnSaveMeta('_tpfw_timeslot_ticket_recurring_future', (int)$_timeslot_ticket_recurring_future);
                else
                    /* translators: %d: largest number of weeks allowed. */
                    WC_Admin_Meta_Boxes::add_error(sprintf(__('Enter a whole number of recurring weeks from 2 to %d.', 'tickets-passes-for-woocommerce'), self::RECURRING_FUTURE_MAX_WEEKS));
            }
        }
    }



    /**
     * Maps the 'tpfw-timeslot-ticket' product type onto the TPFW_Product_Timeslot_Ticket class.
     *
     * @param string $classname         Class WooCommerce resolved for this product.
     * @param string $product_type      Product type slug.
     * @param string $product_variation Post type ('product' or 'product_variation').
     * @return string Class name to instantiate.
     */
    public function tpfw_woocommerce_timeslot_ticket_product_class( $classname, $product_type, $product_variation ) 
    {      
        // See the note in TPFW_Ticket_WC_Product: WooCommerce cannot derive a prefixed class name
        // from the type slug, so without this the product loads as WC_Product_Simple.
        if($product_type == 'tpfw-timeslot-ticket' && $product_variation == 'product')
        {
            return 'TPFW_Product_Timeslot_Ticket';
        }
        return $classname;
    }
    

    
    /**
     * Adds "Timeslot Ticket Product" to the product type dropdown in the product data box.
     *
     * Left out while timeslot tickets are switched off, unless the product being edited already is one.
     *
     * @param array $types Existing product types, keyed by slug.
     * @return array Types with 'tpfw-timeslot-ticket' added.
     */
    public function tpfw_add_timeslot_ticket_tpfw_product_type($types)
    {
        if(!$this->offers_product_type()) return $types;
        $types['tpfw-timeslot-ticket']     = __('Timeslot Ticket Product', 'tickets-passes-for-woocommerce');
        return $types;
    }

    /**
     * Renders the add-to-cart form for a timeslot ticket, honouring the optional sales window.
     *
     * The customer picks a date and then a slot; only slots with capacity left after subtracting
     * issued tickets and live reservations are offered. Returning early outside the sales window
     * is what removes the buy button - the window is also enforced in the add-to-cart validation.
     *
     * @return void
     */
    public function tpfw_woocommerce_timeslot_ticket_add_to_cart() 
    {
        global $post;
        if (is_product() && is_singular('product')) 
        {            
            $oProduct = wc_get_product($post->ID);
            // Not purchasable (timeslot tickets switched off, among others): no picker for a cart
            // that would refuse it. WooCommerce's own templates hide the form the same way.
            if (is_a($oProduct, 'TPFW_Product_Timeslot_Ticket') && $oProduct->is_purchasable())
            {
                global $wpdb;
                
                $sTimeslotsNow      = current_time('mysql');
                $sTimeslotsPrepared = $wpdb->prepare(
                    'SELECT * FROM %i WHERE product_id = %d AND deleted is NULL AND start >= %s ORDER BY start ASC;',
                    array(
				$wpdb->prefix . 'tpfw_timeslots',
                        $post->ID,
                        $sTimeslotsNow,
                    )
                );
                // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- $sTimeslotsPrepared is the return value of $wpdb->prepare() above.
                $aValidTimeslots = $wpdb->get_results($sTimeslotsPrepared);
                if(empty($aValidTimeslots))
                {
                    // Say so: with no picker and no buy button the page otherwise just looks broken.
                    echo '<p class="tpfw-timeslot-empty">' . esc_html__('There are no upcoming timeslots for this product right now. Please check back later.', 'tickets-passes-for-woocommerce') . '</p>';
                    return;
                }

                $bShowAddToCart = false;
                // Populated below, per timeslot, only once its remaining quantity is known -
                // otherwise a date whose slots are all sold out would still be pickable.
                $availableDates    = [];
                $sDateTimeFormat   = $this->oFunctions->get_datetime_format('date');
                $sDateTimeFormatJS = $this->oFunctions->get_datepicker_format();

                $aGeneralSettings = get_option('tpfw_general_settings_options');
                $sColorAccent     = !empty($aGeneralSettings['sTimeslotColorAccent'])     ? $aGeneralSettings['sTimeslotColorAccent']     : '#000000';
                $sColorText       = !empty($aGeneralSettings['sTimeslotColorText'])       ? $aGeneralSettings['sTimeslotColorText']       : '#000000';
                $sColorBorder     = !empty($aGeneralSettings['sTimeslotColorBorder'])     ? $aGeneralSettings['sTimeslotColorBorder']     : '#000000';
                $sColorBackground = !empty($aGeneralSettings['sTimeslotColorBackground']) ? $aGeneralSettings['sTimeslotColorBackground'] : '#ffffff';
                $sColorHint       = !empty($aGeneralSettings['sTimeslotColorHint'])       ? $aGeneralSettings['sTimeslotColorHint']       : '#646970';
                $sColorDayName    = !empty($aGeneralSettings['sTimeslotColorDayName'])    ? $aGeneralSettings['sTimeslotColorDayName']    : '#b45309';
                $sColorNavTitle   = !empty($aGeneralSettings['sTimeslotColorNavTitle'])   ? $aGeneralSettings['sTimeslotColorNavTitle']   : '#000000';

                $sTimeslotHintText = __('Pick an available date below, then choose a time.', 'tickets-passes-for-woocommerce');
                if(!empty($aGeneralSettings['sTimeslotHintText']))
                {
                    $sTimeslotHintText = $aGeneralSettings['sTimeslotHintText'];
                }

                // Toward the card's own background, not white: on a dark card a white-mixed
                // tint read as a pale slab behind the selected time.
                $sColorAccentSoft    = $this->oFunctions->mix_hex_colors($sColorAccent, $sColorBackground, 0.85);
                $sColorAccentHover   = $this->oFunctions->mix_hex_colors($sColorAccent, '#000000', 0.15);
                $sColorDayNameHover  = $this->oFunctions->mix_hex_colors($sColorDayName, '#000000', 0.15);
                $sColorAccentFg      = $this->oFunctions->get_contrast_text_color($sColorAccent);
                $sColorStyle = sprintf(
                    '--tpfw-accent:%1$s;--tpfw-ink:%2$s;--tpfw-border:%3$s;--tpfw-bg:%4$s;--tpfw-hint:%5$s;--tpfw-accent-soft:%6$s;--tpfw-timeslot-accent:%1$s;--tpfw-timeslot-accent-hover:%7$s;--tpfw-timeslot-dayname:%8$s;--tpfw-timeslot-dayname-hover:%9$s;--tpfw-timeslot-navtitle:%10$s;--tpfw-timeslot-accent-fg:%11$s;',
                    esc_attr($sColorAccent),
                    esc_attr($sColorText),
                    esc_attr($sColorBorder),
                    esc_attr($sColorBackground),
                    esc_attr($sColorHint),
                    esc_attr($sColorAccentSoft),
                    esc_attr($sColorAccentHover),
                    esc_attr($sColorDayName),
                    esc_attr($sColorDayNameHover),
                    esc_attr($sColorNavTitle),
                    esc_attr($sColorAccentFg)
                );
                ?>

                <div class="tpfw-timeslot-picker" style="<?php echo esc_attr($sColorStyle); ?>">
                    <div class="tpfw-timeslot-picker-head">
                        <div class="tpfw-timeslot-picker-label">
                            <label for="timeslot-date-picker"><?php echo esc_html__('Select a Date', 'tickets-passes-for-woocommerce'); ?></label>
                            <p class="tpfw-timeslot-picker-hint"><?php echo esc_html($sTimeslotHintText); ?></p>
                        </div>
                        <?php
                        // Mirrors WooCommerce's own quantity input rather than replacing it - that field
                        // is still what add-to-cart posts, this just puts a control where the customer is
                        // already looking. Starts hidden and the frontend script only reveals it once it
                        // has found a quantity field to drive, so a "sold individually" product or a theme
                        // without that field never shows a stepper that does nothing.
                        ?>
                        <div class="tpfw-timeslot-stepper" hidden>
                            <button type="button" data-tpfw-step="-1" aria-label="<?php echo esc_attr__('One fewer ticket', 'tickets-passes-for-woocommerce'); ?>">&minus;</button>
                            <span class="tpfw-timeslot-stepper-value" aria-live="polite" data-tpfw-one="<?php /* translators: %d: number of tickets. */ echo esc_attr__('%d ticket', 'tickets-passes-for-woocommerce'); ?>" data-tpfw-many="<?php /* translators: %d: number of tickets. */ echo esc_attr__('%d tickets', 'tickets-passes-for-woocommerce'); ?>"></span>
                            <button type="button" data-tpfw-step="1" aria-label="<?php echo esc_attr__('One more ticket', 'tickets-passes-for-woocommerce'); ?>">+</button>
                        </div>
                    </div>

                    <div class="tpfw-timeslot-calendar">
                        <input type="text" id="timeslot-date-picker" readonly placeholder="<?php echo esc_attr__('Select a date', 'tickets-passes-for-woocommerce'); ?>">
                    </div>

                    <div class="tpfw-timeslot-times timeslot-wrapper">
                        <div class="tpfw-timeslot-times-seam">
                            <span class="tpfw-timeslot-times-label" id="tpfw-timeslot-times-label"><?php echo esc_html__('Available Times', 'tickets-passes-for-woocommerce') ?></span>
                            <span class="tpfw-timeslot-times-day is-empty"><?php echo esc_html__('No date selected', 'tickets-passes-for-woocommerce'); ?></span>
                        </div>
                        <div role="radiogroup" aria-labelledby="tpfw-timeslot-times-label">
                        <?php
                        // These used to be two queries per timeslot, run while rendering the
                        // grid - a product with a season's worth of slots opened hundreds of
                        // them on every page view, and read every ticket row back just to count
                        // it. One grouped count and one grouped sum answer the whole grid.
                        $aTimeslotIds     = array_filter(wp_list_pluck($aValidTimeslots, 'id'));
                        $aSoldPerTimeslot = array();
                        $aHeldPerTimeslot = array();

                        $_timeslot_ticket_reservation_enable   = get_post_meta($oProduct->get_id(), '_tpfw_timeslot_ticket_reservation_enable', true);
                        $_timeslot_ticket_reservation_duration = (int)get_post_meta($oProduct->get_id(), '_tpfw_timeslot_ticket_reservation_duration', true);
                        $bReservationsOn                       = ($_timeslot_ticket_reservation_enable == "yes" && $_timeslot_ticket_reservation_duration > 0);

                        if(!empty($aTimeslotIds))
                        {
                            // The grid's slots are selected by the same product/deleted/start test,
                            // at the same instant, as a subquery, so the SQL is one literal.
                            $sSoldSQL = $wpdb->prepare(
                                'SELECT timeslot_id, COUNT(*) AS used_count FROM %i WHERE deleted IS NULL AND timeslot_id IN (SELECT id FROM %i WHERE product_id = %d AND deleted is NULL AND start >= %s) GROUP BY timeslot_id;',
                                $wpdb->prefix . 'tpfw_timeslot_tickets', $wpdb->prefix . 'tpfw_timeslots', $post->ID, $sTimeslotsNow
                            );
                            // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- $sSoldSQL is the return value of $wpdb->prepare() above.
                            $aSoldPerTimeslot = wp_list_pluck($wpdb->get_results($sSoldSQL), 'used_count', 'timeslot_id');

                            if($bReservationsOn)
                            {
                                $sHeldSQL = $wpdb->prepare(
                                    'SELECT timeslot_id, SUM(quantity) AS held FROM %i WHERE deleted IS NULL AND valid_to > %s AND timeslot_id IN (SELECT id FROM %i WHERE product_id = %d AND deleted is NULL AND start >= %s) GROUP BY timeslot_id;',
                                    $wpdb->prefix . 'tpfw_timeslot_reservations', current_time('mysql'), $wpdb->prefix . 'tpfw_timeslots', $post->ID, $sTimeslotsNow
                                );
                                // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- $sHeldSQL is the return value of $wpdb->prepare() above.
                                $aHeldPerTimeslot = wp_list_pluck($wpdb->get_results($sHeldSQL), 'held', 'timeslot_id');
                            }
                        }

                        foreach ($aValidTimeslots as $oTimeslot)
                        {
                            if (!isset($oTimeslot->start) || empty($oTimeslot->start))  continue;
                            if (!isset($oTimeslot->end)   || empty($oTimeslot->end))    continue;
                            if (!isset($oTimeslot->id)    || empty($oTimeslot->id))     continue;
                            if (!isset($oTimeslot->available_slots)   || empty($oTimeslot->available_slots))
                            {
                                $iQuantity = 0;
                            }
                            else
                            {
                                $iQuantity = $oTimeslot->available_slots;
                            }

                            $bShowAddToCart = true;

                            $sStartDate  = gmdate('Y-m-d',        strtotime($oTimeslot->start));
                            $sStartTime  = gmdate('H:i',          strtotime($oTimeslot->start));
                            $sEndDate    = gmdate('Y-m-d',        strtotime($oTimeslot->end));
                            $sEndTime    = gmdate('H:i',          strtotime($oTimeslot->end));                            

                            $iSold = isset($aSoldPerTimeslot[$oTimeslot->id]) ? (int)$aSoldPerTimeslot[$oTimeslot->id] : 0;
                            if($iSold > 0)
                            {
                                $iQuantity = max(0, $iQuantity-$iSold);
                            }

                            if($bReservationsOn)
                            {
                                $iHeld = isset($aHeldPerTimeslot[$oTimeslot->id]) ? (int)$aHeldPerTimeslot[$oTimeslot->id] : 0;
                                $iQuantity = max(0, $iQuantity-$iHeld);
                            }
                            $bSoldOut = ($iQuantity <= 0);
                            if (!$bSoldOut)
                            {
                                $availableDates[] = gmdate('Y-m-d', strtotime($oTimeslot->start));
                            }

                            // "3 spots left" reads exactly like "30 spots left" in a list of otherwise
                            // identical rows - the low marker is what makes a nearly-full slot stand out
                            // while there is still time to pick a different one.
                            $bLowOnSpots   = (!$bSoldOut && $iQuantity <= self::LOW_SPOTS_THRESHOLD);
                            $iDurationMins = (int)round((strtotime($oTimeslot->end) - strtotime($oTimeslot->start)) / 60);

                            if ($sEndDate === $sStartDate)
                            {
                                /* translators: 1: time the timeslot ends, e.g. 14:45. 2: how long it lasts, in minutes. */
                                $sTimeslotSubline = sprintf(__('until %1$s · %2$d min', 'tickets-passes-for-woocommerce'), $sEndTime, $iDurationMins);
                            }
                            else
                            {
                                /* translators: 1: date the timeslot ends. 2: time it ends, e.g. 14:45. */
                                $sTimeslotSubline = sprintf(__('until %1$s at %2$s', 'tickets-passes-for-woocommerce'), gmdate($sDateTimeFormat, strtotime($sEndDate)), $sEndTime);
                            }
                            ?>
                            <div class="tpfw-timeslot-option single-product-timeslot<?php echo esc_attr($bSoldOut ? ' tpfw-timeslot-option--soldout' : ''); ?>"
                                data-date-match="<?php echo esc_attr(gmdate($sDateTimeFormat, strtotime($sStartDate))); ?>"
                                data-date="<?php echo esc_attr($sStartDate); ?>"
                                data-start-time="<?php echo esc_attr($sStartTime); ?>"
                                data-end-date="<?php echo esc_attr($sEndDate); ?>"
                                data-end-time="<?php echo esc_attr($sEndTime); ?>"
                                data-timeslot-id="<?php echo esc_attr($oTimeslot->id); ?>"
                                data-timeslot-qty="<?php echo esc_attr($iQuantity); ?>"
                                role="radio" tabindex="0" aria-checked="false"<?php echo $bSoldOut ? ' aria-disabled="true"' : ''; ?>>
                                <span class="tpfw-timeslot-option-icon" aria-hidden="true">
                                    <svg viewBox="0 0 24 24"><circle cx="12" cy="12" r="8.5"/><path d="M12 7.5V12l3 1.8"/></svg>
                                </span>
                                <span class="tpfw-timeslot-option-lines">
                                    <span class="tpfw-timeslot-option-time"><?php echo esc_html($sStartTime); ?></span>
                                    <span class="tpfw-timeslot-option-sub"><?php echo esc_html($sTimeslotSubline); ?></span>
                                </span>
                                <span class="tpfw-timeslot-option-spots<?php echo esc_attr($bLowOnSpots ? ' tpfw-timeslot-option-spots--low' : ''); ?>">
                                    <?php
                                        if($bSoldOut)
                                        {
                                            echo esc_html__('Sold out', 'tickets-passes-for-woocommerce');
                                        }
                                        else
                                        {
                                            /* translators: %d: number of places still available in this timeslot. */
                                            echo esc_html(sprintf(_n('%d spot left', '%d spots left', $iQuantity, 'tickets-passes-for-woocommerce'), $iQuantity));
                                        }
                                    ?>
                                </span>
                            </div>
                            <?php
                        }
                        ?>
                        </div>
                    </div>

                    <div class="tpfw-timeslot-picker-foot">
                        <span class="tpfw-timeslot-picker-summary" data-tpfw-pick-time="<?php echo esc_attr__('Pick a time', 'tickets-passes-for-woocommerce'); ?>"><?php echo esc_html__('Pick a date to see available times', 'tickets-passes-for-woocommerce'); ?></span>
                        <span class="tpfw-timeslot-picker-meter"><i></i></span>
                    </div>
                </div>

                <?php
                ob_start();
                ?>
                jQuery(document).ready(function($)
                {
                    const availableDates = oCfg.availableDates;
                    const oPicker = new AirDatepicker('#timeslot-date-picker', {
                        dateFormat: "<?php echo esc_js($sDateTimeFormatJS); ?>",
                        inline    : true,
                        classes   : 'tpfw-datepicker',
                        locale: oCfg.locale,
                        timepicker: false,
                        // Clicking the chosen day again would unmark it and keep its times listed.
                        toggleSelected: false,
                        // Without this the calendar always opens on the current month - fine
                        // when slots start soon, but a recurring rule's first occurrence can be
                        // months out, and every day in the current month shows disabled with no
                        // hint that clicking "next" repeatedly would eventually find one.
                        // A bare YYYY-MM-DD parses as UTC midnight, the previous day west of UTC.
                        startDate : availableDates.length ? new Date(availableDates[0] + 'T00:00:00') : new Date(),
                        onRenderCell({date, cellType }) 
                        {                               
                            let offset 			= date.getTimezoneOffset()*60000; 							
							let dateWithOffset 	= new Date(date.getTime() - offset); 
                            let dateString 		= dateWithOffset.toISOString().split('T')[0];                                         
                            if(cellType === 'day' && !availableDates.includes(dateString))
                            {                                
                                return {
                                    disabled: true,
                                    classes: 'disabled-class'
                                }                          
                            }
                        }, 
                        onSelect({ date, formattedDate, datepicker })
                        {
                            // Same local-to-ISO shift as onRenderCell above: toISOString() is UTC,
                            // so a local midnight west of Greenwich would otherwise read as the
                            // previous day (and the old "+1 day" only worked east of it).
                            let _date      = new Date(date.getTime() - date.getTimezoneOffset()*60000);
                            let dateString = _date.toISOString().split('T')[0];
                            // .show()/.hide() would restore the browser's default "block" display for
                            // a <div>, not the "grid" the row layout needs to line icon, time and
                            // spots-left up into columns - set the display explicitly instead.
                            jQuery('.single-product-timeslot').css('display', 'none');
                            jQuery('.single-product-timeslot[data-date="'+dateString+'"]').css('display', 'grid');
                            jQuery('.tpfw-timeslot-times-day').removeClass('is-empty').text(formattedDate);
                            if(jQuery('.single-product-timeslot[data-date="'+dateString+'"]').length >= 1)
                            {
                                jQuery(".timeslot-wrapper").show();   
                            }
                            else
                            {
                                jQuery(".timeslot-wrapper").hide();   
                            }
                            // A slot picked on the previous day is hidden now; drop it so Add to
                            // cart cannot book it (timeslot-ticket-wc-product-frontend.js).
                            jQuery(document).trigger('tpfw-timeslot-day-change');
                        },
                    });
                    tpfwCalendarKeys(oPicker, oCfg.oCalendarText);

                });
                <?php
                // Stashed rather than attached here: with a block theme WordPress renders the
                // product template before 'wp_enqueue_scripts' fires, so the frontend handle is
                // not registered yet and wp_add_inline_script() would silently drop the script.
                // See tpfw_add_timeslot_datepicker_inline_script(), on 'wp_footer'.
                // The values go in as one wp_json_encode()d argument rather than echoed into the script.
                $aCfg = array(
                    'availableDates' => array_values(array_unique($availableDates)),
                    'locale'         => json_decode($this->oFunctions->get_datepicker_locale_js()),
                    'oCalendarText'  => $this->oFunctions->get_calendar_text(),
                );
                $this->sTimeslotDatepickerJS = '(function(oCfg){'.ob_get_clean().'})('.wp_json_encode($aCfg).');';
                add_action('wp_footer', array($this, 'tpfw_add_timeslot_datepicker_inline_script'), 5);
                ?>

                <?php
                if(get_post_meta($post->ID, '_tpfw_timeslot_sales_timespan_enable', true) == 'yes')
                {
                    if(!$this->oFunctions->is_within_sales_window(get_post_meta($post->ID, '_tpfw_timeslot_sales_timespan_start', true), get_post_meta($post->ID, '_tpfw_timeslot_sales_timespan_end', true))) $bShowAddToCart = false;
                }
                                if ($bShowAddToCart)
                {
                    $this->oFunctions->render_product_info_table($post->ID, array(
                        'show_max_uses' => '_tpfw_timeslot_show_max_uses',
                        'max_uses'      => '_tpfw_timeslot_ticket_max_usage',
                        'show_sales'    => '_tpfw_timeslot_show_sales_window',
                        'sales_enable'  => '_tpfw_timeslot_sales_timespan_enable',
                        'sales_start'   => '_tpfw_timeslot_sales_timespan_start',
                        'sales_end'     => '_tpfw_timeslot_sales_timespan_end',
                    ), $this->oFunctions->get_front_color_style('sTimeslotColor'));

                    // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- WooCommerce core hook, fired here so the stock add-to-cart template renders for this product type.
                    do_action('woocommerce_simple_add_to_cart');
                }
            }
        }
    }

    /**
     * Issues (or reinstates) the timeslot tickets for one paid order line.
     *
     * Idempotent by design: existing rows for the same timeslot/product/order/line are un-deleted up
     * to the current quantity, surplus rows are soft deleted, and only the shortfall is inserted, so
     * a completed -> refunded -> completed cycle keeps the customer's original nano ids and QR codes.
     * A slot that has started is still issued until it ends.
     * Refuses the line rather than issuing anything when the slot has ended or is full, the product is missing a
     * max-usage / check-in-duration / cooldown setting, or reservations are on and the line carries no
     * reservation id. On success the line's reservation is closed out, since the ticket now holds the seat.
     *
     * @param int           $iOrderID    Order id.
     * @param int           $iCustomerID Customer user id the tickets belong to.
     * @param WC_Order_Item $oOrderItem  The line item being fulfilled.
     * @return array{sMessage:string,bStatus:bool} Result suitable for an order note.
     */
    public function create_timeslot_ticket($iOrderID, $iCustomerID, $oOrderItem)
    {
        global $wpdb;

        // The seat count and the ticket INSERTs below run under the same named lock the
        // add-to-cart validation takes, keyed on the timeslot, so a checkout and a cart cannot
        // both fit the last seat. Fail closed: a line left un-issued is an order note and a
        // "Create" click; a seat issued twice is a refund.
        $sTimeslotID = (string)$oOrderItem->get_meta('tpfw_timeslot_id', true);
        list($bRan, $aResult) = $this->oFunctions->with_named_lock($wpdb, 'tpfw_timeslot_' . $sTimeslotID, function() use ($iOrderID, $iCustomerID, $oOrderItem)
        {
            return $this->create_timeslot_ticket_unlocked($iOrderID, $iCustomerID, $oOrderItem);
        }, true);

        if(!$bRan)
        {
            return array(
                'sMessage' => __('The timeslot is being booked by another checkout right now, so no tickets were created for this line. Press Create on the order to try again.', 'tickets-passes-for-woocommerce'),
                'bStatus'  => false,
            );
        }
        return $aResult;
    }

    /**
     * The body of create_timeslot_ticket(); only ever called under the timeslot lock.
     *
     * @param int           $iOrderID    Order id.
     * @param int           $iCustomerID Customer user id the tickets belong to.
     * @param WC_Order_Item $oOrderItem  The line item being fulfilled.
     * @return array{sMessage:string,bStatus:bool} Result suitable for an order note.
     */
    private function create_timeslot_ticket_unlocked($iOrderID, $iCustomerID, $oOrderItem)
    {
        $iProductID = $oOrderItem->get_product_id();
        global $wpdb;
        // The line's own slot, by its saved id and this product, started or not: an order paid
        // (or Create pressed) after the start still gets its tickets while the slot runs. The
        // ended check below refuses one that is over. Untrusted: the line's tpfw_timeslot_id
        // meta, bound through prepare().
        $sTimeslotsPrepared = $wpdb->prepare(
            'SELECT * FROM %i WHERE id = %s AND product_id = %d AND deleted is NULL;',
            array(
				$wpdb->prefix . 'tpfw_timeslots',
                (string)$oOrderItem->get_meta('tpfw_timeslot_id', true),
                $iProductID,
            )
        );
        // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- $sTimeslotsPrepared is the return value of $wpdb->prepare() above.
        $aValidTimeslots = $wpdb->get_results($sTimeslotsPrepared);                                                               
                
        if(empty($aValidTimeslots) || !isset($aValidTimeslots))
        {
            return array(
                'sMessage' => __('Timeslot product, seems to have no timeslots set', 'tickets-passes-for-woocommerce'),
                'bStatus' => false,
            );   
        }
        
        
        $_timeslot_ticket_reservation_enable   = get_post_meta($oOrderItem->get_product_id(), '_tpfw_timeslot_ticket_reservation_enable', true);        
        // Policy recorded when the line was added; the product's current switch only decides for lines from before it was recorded.
        $sReservationRequired = (string)$oOrderItem->get_meta('tpfw_reservation_required', true);
        $bReservationRequired = $sReservationRequired !== '' ? $sReservationRequired === 'yes' : $_timeslot_ticket_reservation_enable == "yes";
        if($bReservationRequired && ($oOrderItem->get_meta('tpfw_reservation_id', true) === null || empty($oOrderItem->get_meta('tpfw_reservation_id', true)) || $oOrderItem->get_meta('tpfw_reservation_id', true) == ""))
        { 
            return array(
                'sMessage' => __('This Timeslot product Requires a reservation ID to be created, but seems to have no reservation ID', 'tickets-passes-for-woocommerce'),
                'bStatus' => false,
            );   
        }


        if($oOrderItem->get_meta('tpfw_timeslot_id', true) == null || $oOrderItem->get_meta('tpfw_timeslot_id', true) == false || $oOrderItem->get_meta('tpfw_timeslot_id', true) == "")
        {
            return array(
                'sMessage' => __('Timeslot ID does not seem to be set', 'tickets-passes-for-woocommerce'),
                'bStatus' => false,
            );    
        }
        $sTimeslotID = $oOrderItem->get_meta('tpfw_timeslot_id', true);        

        $oCurrentTimeslot = null;
        foreach($aValidTimeslots as $iTimeslotKey => $oTimeslot)
        {
            if((string)$sTimeslotID === (string)$oTimeslot->id)
            {
                $oCurrentTimeslot = $oTimeslot;
                break;
            }            
        }
        if($oCurrentTimeslot == null)
        {
            return array(
                'sMessage' => __('Unable to find a matching timeslot', 'tickets-passes-for-woocommerce'),
                'bStatus' => false,
            );
        }
        // The line keeps the times the customer bought. A slot moved since then, which the slot-edit
        // lock cannot see while the order is unpaid, would issue a ticket for a time they never chose.
        // An admin who agrees the move can set the line's times to the slot's and press Create.
        $sLineStart = (string)$oOrderItem->get_meta('tpfw_timeslot_start', true);
        $sLineEnd   = (string)$oOrderItem->get_meta('tpfw_timeslot_end', true);
        if(($sLineStart !== '' && strtotime($sLineStart) !== strtotime((string)$oCurrentTimeslot->start))
            || ($sLineEnd !== '' && strtotime($sLineEnd) !== strtotime((string)$oCurrentTimeslot->end)))
        {
            return array(
                /* translators: 1: start and end the customer bought, 2: the slot's start and end now. */
                'sMessage' => sprintf(__('The booked timeslot was moved from %1$s to %2$s after this line was bought, so no tickets were created. Set the line\'s timeslot start and end to the new times and press Create to issue anyway, or refund the line.', 'tickets-passes-for-woocommerce'), $sLineStart . ' - ' . $sLineEnd, (string)$oCurrentTimeslot->start . ' - ' . (string)$oCurrentTimeslot->end),
                'bStatus'  => false,
            );
        }
        if(strtotime((string)$oCurrentTimeslot->end) <= strtotime(current_time('mysql')))
        {
            return array(
                /* translators: %s: when the booked timeslot ended. */
                'sMessage' => sprintf(__('The booked timeslot ended at %s, so no tickets were created for this line.', 'tickets-passes-for-woocommerce'), (string)$oCurrentTimeslot->end),
                'bStatus'  => false,
            );
        }

        global $wpdb;
        // Counted in the database rather than by reading every ticket sold for the slot back
        // into PHP just to call count() on it - this runs on every add to cart.
        // Tickets held by OTHER order lines: this line's own rows are re-used (reinstated) below,
        // so they must not count against the seats this line is about to take.
        $aTimeslotTicketsPrepared = $wpdb->prepare(
            'SELECT COUNT(*) FROM %i WHERE timeslot_id = %s AND deleted is NULL AND NOT (order_id = %d AND order_line_id = %d);', $wpdb->prefix . 'tpfw_timeslot_tickets',
            $sTimeslotID, $iOrderID, $oOrderItem->get_id()
        );
        // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- $aTimeslotTicketsPrepared is the return value of $wpdb->prepare() above.
        $mTimeslotTicketsSold = $wpdb->get_var($aTimeslotTicketsPrepared);
        // COUNT(*) always answers a row, so null is a failed read; cast to 0 it read as an empty slot.
        if($mTimeslotTicketsSold === null)
        {
            return array(
                'sMessage' => __('The tickets already sold for this timeslot could not be counted, so no tickets were created for this line. Press Create on the order to try again.', 'tickets-passes-for-woocommerce'),
                'bStatus'  => false,
            );
        }
        $iTimeslotTicketsSold = (int)$mTimeslotTicketsSold;
        // Other customers' live holds keep their places: an issue delayed past this line's own
        // hold must not take them. The line's own hold is never counted - live, it holds these
        // very places; lapsed or released, it holds nothing - so the line re-takes its places
        // only from what is really free. Same count the checkout re-check makes, under the same
        // lock. A hold a later order made from the same cart took over is another order's.
        // Untrusted: the line's tpfw_reservation_id meta, bound through prepare().
        // Counted even with reservations switched off: a hold made before the switch still owns its places.
        $mOtherHolds = $wpdb->get_var($wpdb->prepare(
            'SELECT COALESCE(SUM(quantity), 0) FROM %i WHERE deleted IS NULL AND valid_to > %s AND timeslot_id = %s AND (reservation_id <> %s OR order_id <> %d)',
            $wpdb->prefix . 'tpfw_timeslot_reservations', current_time('mysql'), $sTimeslotID, (string)$oOrderItem->get_meta('tpfw_reservation_id', true), $iOrderID
        ));
        if($mOtherHolds === null)
        {
            return array(
                'sMessage' => __('The places other customers hold in this timeslot could not be counted, so no tickets were created for this line. Press Create on the order to try again.', 'tickets-passes-for-woocommerce'),
                'bStatus'  => false,
            );
        }
        $iTimeslotTicketsSold += (int)$mOtherHolds;
        // Refunded seats are not re-issued: the target is the quantity less what was refunded.
        $iQuantity            = $this->unrefunded_quantity($iOrderID, $oOrderItem);

        $oTimeslotExistsPrepared = $wpdb->prepare(
            'SELECT * FROM %i WHERE timeslot_id = %s AND product_id = %d AND order_id = %d AND order_line_id = %d ORDER BY -deleted;',
            array(
				$wpdb->prefix . 'tpfw_timeslot_tickets',                 
                $sTimeslotID,
                $oOrderItem->get_product_id(), 
                $iOrderID, 
                $oOrderItem->get_id()                 
            )            
        );
        // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- $oTimeslotExistsPrepared is the return value of $wpdb->prepare() above.
        $aTimeslotExistsResult = $wpdb->get_results($oTimeslotExistsPrepared);
        // A failed read is an empty array, which would pass for "no row yet" and insert a second one.
        if(!is_array($aTimeslotExistsResult) || !empty($wpdb->last_error))
        {
            return array('sMessage' => __('Issued rows could not be read for this line; press Create to retry.', 'tickets-passes-for-woocommerce'), 'bStatus' => false);
        }
        // sold + held + the seats this line will really hold must fit; ">= capacity" alone let a
        // line of three through when one seat was left. Seats an admin cancelled are not re-taken.
        if($iTimeslotTicketsSold + $this->reissue_target($oOrderItem, $aTimeslotExistsResult, $iQuantity) > (int) $oCurrentTimeslot->available_slots)
        {
            return array(
                'sMessage' => __('Seems like the maximum number of tickets already created for the following timeslot', 'tickets-passes-for-woocommerce') .': ' . $sTimeslotID,
                'bStatus' => false,
            );
        }


        $oParentProduct           = wc_get_product($oOrderItem->get_product_id());
        $iTimeslotTicketMaxUses   = get_post_meta($oParentProduct->get_id(), '_tpfw_timeslot_ticket_max_usage', true);              
        if($iTimeslotTicketMaxUses === null || $iTimeslotTicketMaxUses <= 0 || $iTimeslotTicketMaxUses === false || $iTimeslotTicketMaxUses === "")
        {
            return array(
                'sMessage' => __('Timeslot Ticket max usage does not seem to be set', 'tickets-passes-for-woocommerce'),
                'bStatus' => false,
            );
        }
 

        $iProductBeforeCheckinDuration  = get_post_meta($oParentProduct->get_id(), '_tpfw_timeslot_ticket_before_checkin_duration', true);            
        if($iProductBeforeCheckinDuration === null || $iProductBeforeCheckinDuration <= 0 || $iProductBeforeCheckinDuration === false || $iProductBeforeCheckinDuration === "")
        {
                return array(
                'sMessage' => sprintf(
	/* translators: 1: product name, 2: product id */
	__('%1$s (#%2$d) - is missing a valid before check-in duration value', 'tickets-passes-for-woocommerce'),
	$oParentProduct->get_name(),
	$oParentProduct->get_id()
                ),
                'bStatus'  => false,
            );                    
        }
        

        $iTimeslotTicketCooldown  = get_post_meta($oParentProduct->get_id(), '_tpfw_timeslot_ticket_cooldown_sec', true);            
        // Last clause tested $iProductBeforeCheckinDuration, not the cooldown - an empty cooldown
        // slipped through and was stored as "" on the ticket row.
        if($iTimeslotTicketCooldown === null || $iTimeslotTicketCooldown <= 0 || $iTimeslotTicketCooldown === false || $iTimeslotTicketCooldown === "")
        {
                return array(
                'sMessage' => sprintf(
	/* translators: 1: product name, 2: product id */
	__('%1$s (#%2$d) - is missing a valid cooldown duration value', 'tickets-passes-for-woocommerce'),
	$oParentProduct->get_name(),
	$oParentProduct->get_id()
                ),
                'bStatus'  => false,
            );                    
        }


        $sCurrentDatetime      = current_time('mysql');
        // Same rule as create_ticket(): a seat an admin cancelled on the dashboard stays taken by
        // its dead row and is not minted afresh. Untrusted: nothing - rows from the prepared read.
        $iManualCancelled  = count(array_filter((array)$aTimeslotExistsResult, function($oRow) { return !empty($oRow->manual_cancelled_at); }));
        // Cancelled seats that are not themselves refunded units come off the target - see reissue_target().
        $iQuantity         = $this->reissue_target($oOrderItem, $aTimeslotExistsResult, $iQuantity);
        
        $aTempTicketReset  = array();
        $aResetDeletedAt   = array();
        $aTempTicketDelete = array();
        $aTempGeneratedIDs = array();

        if(!empty($aTimeslotExistsResult))
        {
            $iTempQTY = 0;
            foreach($aTimeslotExistsResult as $iExistingTimeslotTicketKey => $oExistingTimeslotTicketResult)
            {
                // Same rule as the regular ticket - see create_ticket(): a seat an admin
                // cancelled from the dashboard is never reinstated by a later issue pass.
                if(!empty($oExistingTimeslotTicketResult->manual_cancelled_at)) continue;

                // >= reinstated one row too many ($iTempQTY starts at 0), so a line that once had
                // more tickets than it does now handed the customer quantity+1 working QR codes.
                if($iQuantity > $iTempQTY)
                {                    
                    $aTempTicketReset[] = $oExistingTimeslotTicketResult->nano_id;
                    $aResetDeletedAt[] = (string)$oExistingTimeslotTicketResult->deleted;
                    $iTempQTY++;
                }
                else
                {
                    $aTempTicketDelete[] = $oExistingTimeslotTicketResult;
                }
            }

            if(!empty($aTempTicketReset))
            {
                $sTimeslotTicketTableName               = $wpdb->prefix . "tpfw_timeslot_tickets";
                // One literal UPDATE per nano_id - a line holds a handful - so no SQL text is assembled
                // at run time. Untrusted: nothing from the request - the ids come from the prepared read
                // above and reach SQL only as %s values; the table name goes through %i.
                // A reinstated row gets its validity from the slot as it is now, computed exactly as
                // for a fresh row below: an unsold slot can be moved (S-66), so the times a row was
                // first issued with may be stale, and a revived ticket then failed check-in at the
                // new time or passed at the old one.
                $sSlotValidFrom = gmdate('Y-m-d H:i:s', (strtotime($oCurrentTimeslot->start)-$iProductBeforeCheckinDuration));
                $sSlotValidTo   = gmdate('Y-m-d H:i:s', strtotime($oCurrentTimeslot->end));
                foreach($aTempTicketReset as $sResetNanoID)
                {
                    // The check-ins the revoke soft-deleted with this row (same timestamp) come back with it,
                    // so a used code is not handed its uses again; ones deleted another way stay deleted.
                    $sRowDeletedAt = $aResetDeletedAt[array_search($sResetNanoID, $aTempTicketReset, true)];
                    if($sRowDeletedAt !== '' && $wpdb->query($wpdb->prepare('UPDATE %i SET deleted = NULL, updated = %s WHERE nano_id_fk = %s AND deleted = %s',
                        $wpdb->prefix . $this->sStatsTable, $sCurrentDatetime, $sResetNanoID, $sRowDeletedAt
                    )) === false) return array('sMessage' => __('Check-ins could not be restored; press Create to retry this line.', 'tickets-passes-for-woocommerce'), 'bStatus' => false);
                    if($wpdb->query($wpdb->prepare(
                        'UPDATE %i SET deleted = NULL, updated = %s, valid_from = %s, valid_to = %s, before_checkin_duration = %d WHERE nano_id = %s',
                        $sTimeslotTicketTableName, $sCurrentDatetime, $sSlotValidFrom, $sSlotValidTo, $iProductBeforeCheckinDuration, $sResetNanoID
                    )) === false) return array('sMessage' => __('Timeslot ticket restoration failed; press Create to retry this line.', 'tickets-passes-for-woocommerce'), 'bStatus' => false);
                }
            }

            // Surplus codes go through revoke_row(), as shrink_entry() does: the row under its
            // check-in lock, then its check-ins, then its QR file. Soft deleting the rows alone left
            // live check-ins and a QR image behind for a code the line no longer lists. A row already
            // deleted gets only the later steps, so a rerun moves no timestamps. Untrusted: nothing
            // from the request - the rows come from the prepared read above.
            foreach($aTempTicketDelete as $oSurplusRow)
            {
                if($this->revoke_row($oSurplusRow, $sCurrentDatetime) !== '') return array('sMessage' => __('Timeslot ticket quantity update failed; press Create to retry this line.', 'tickets-passes-for-woocommerce'), 'bStatus' => false);
            }
        }
        
        if(($iQuantity-(int)count($aTempTicketReset)) > 0)
        {
            for ($i = 1; $i <= ($iQuantity-(int)count($aTempTicketReset)); $i++)
            {                
                $sGeneratedNanoID      = $this->oFunctions->generateNanoId();
                $oCreateTimeslotTicketPrepared = $wpdb->prepare(
                    'INSERT INTO %i (timeslot_id, nano_id, product_id, user_id, order_id, order_line_id, before_checkin_duration, valid_from, valid_to, max_uses, created, updated)
                    VALUES (%s, %s, %d, %d, %d, %d, %d, %s, %s, %d, %s, %s);',
                    array(
				$wpdb->prefix . 'tpfw_timeslot_tickets', 
                        $sTimeslotID,
                        $sGeneratedNanoID, 
                        $oOrderItem->get_product_id(),  
                        $iCustomerID, 
                        $iOrderID, 
                        $oOrderItem->get_id(), 
                        $iProductBeforeCheckinDuration,                         
                        gmdate('Y-m-d H:i:s', (strtotime($oCurrentTimeslot->start)-$iProductBeforeCheckinDuration)),
                        gmdate('Y-m-d H:i:s', strtotime($oCurrentTimeslot->end)),
                        $iTimeslotTicketMaxUses,                
                        $sCurrentDatetime,
                        $sCurrentDatetime,                
                    )            
                );        
                // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- $oCreateTimeslotTicketPrepared is the return value of $wpdb->prepare() above.
                if($wpdb->query($oCreateTimeslotTicketPrepared) === false)
                {
                    // A row that was never written must not get a nano id on the line or a QR code.
                    return array('sMessage' => __('Timeslot ticket creation was incomplete; press Create to retry this line.', 'tickets-passes-for-woocommerce'), 'bStatus' => false);
                }
                $aTempGeneratedIDs[] = $sGeneratedNanoID;
            }
        }
        
        $aExpectedIDs = array_values(array_unique(array_merge($aTempTicketReset, $aTempGeneratedIDs)));
        $aLiveIDs = $wpdb->get_col($wpdb->prepare(
            'SELECT nano_id FROM %i WHERE timeslot_id = %s AND product_id = %d AND order_id = %d AND order_line_id = %d AND deleted IS NULL;',
            $wpdb->prefix . 'tpfw_timeslot_tickets', $sTimeslotID, $oOrderItem->get_product_id(), $iOrderID, $oOrderItem->get_id()
        ));
        if(!is_array($aLiveIDs) || count($aLiveIDs) !== $iQuantity
            || count($aExpectedIDs) !== count($aLiveIDs) || array_diff($aExpectedIDs, $aLiveIDs))
        {
            return array('sMessage' => __('Timeslot ticket count is incomplete; press Create to retry this line.', 'tickets-passes-for-woocommerce'), 'bStatus' => false);
        }
        foreach($aExpectedIDs as $sTicketNanoID)
        {
            if(!$this->oFunctions->write_scanner_qr($oOrderItem->get_product_id(), 'timeslot', $sTicketNanoID))
            {
                return array('sMessage' => __('Timeslot ticket QR generation failed; press Create to retry this line.', 'tickets-passes-for-woocommerce'), 'bStatus' => false);
            }
        }
        foreach($oOrderItem->get_meta_data() as $oMeta)
        {
            if(str_starts_with($oMeta->key, 'tpfw_timeslot_ticket_id_')) $oOrderItem->delete_meta_data($oMeta->key);
        }
        foreach($aExpectedIDs as $iKey => $sTicketNanoID)
        {
            $oOrderItem->add_meta_data('tpfw_timeslot_ticket_id_'.($iKey+1), $sTicketNanoID);
        }
        $this->forget_refund_revoked($oOrderItem, $aExpectedIDs);
        if($oOrderItem->save() === false)
        {
            return array('sMessage' => __('Timeslot ticket metadata could not be saved; press Create to retry this line.', 'tickets-passes-for-woocommerce'), 'bStatus' => false);
        }
        
        // Closed whatever the product's switch says now: the line's hold was made under the policy it was bought with.
        // Only while it is this order's: a later order made from the same cart line takes it over.
        if(!empty($oOrderItem->get_meta('tpfw_reservation_id', true)))
        {                
            $sCurrentDatetime                       = current_time('mysql');
            $sReservationTableName                  = $wpdb->prefix . "tpfw_timeslot_reservations";
            $sUpdateTimeslotReservationSQL          = $wpdb->prepare('	UPDATE %i
                                                                        SET updated = %s, deleted = %s
                                                                        WHERE reservation_id = %s AND (order_id IS NULL OR order_id = %d)', array(
				$sReservationTableName,$sCurrentDatetime, $sCurrentDatetime, $oOrderItem->get_meta('tpfw_reservation_id', true), $iOrderID));
            // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- $sUpdateTimeslotReservationSQL is the return value of $wpdb->prepare() above.
            if($wpdb->query($sUpdateTimeslotReservationSQL) === false)
            {
                return array('sMessage' => __('Timeslot reservation could not be closed; press Create to retry this line.', 'tickets-passes-for-woocommerce'), 'bStatus' => false);
            }
        }
        if($iManualCancelled > 0)
        {
            return array(
                'sMessage' => __('A timeslot ticket on this line was cancelled on the Timeslot Tickets screen and is not issued again. Press Reset there to issue it again.', 'tickets-passes-for-woocommerce'),
                'bStatus'  => false,
            );
        }

        return array(
            'sMessage' => __('Timeslot Ticket for order line created', 'tickets-passes-for-woocommerce'),
            'bStatus' => true,
        );
    }

	/**
	 * Soft deletes every timeslot ticket and check-in record on one order line and removes its QR files.
	 *
	 * Safe to call repeatedly - an already-cancelled line revokes nothing new, and a retry after
	 * a half-done attempt finishes it (finish_half_revoked()). The line's reservation, if any,
	 * is released too.
	 *
	 * Untrusted: nothing from the request - ids come from the order and reach SQL only through
	 * prepare(); the revoke itself is revoke_row().
	 *
	 * @param int           $iOrderID    Order id.
	 * @param int           $iCustomerID Customer user id the tickets belong to.
	 * @param WC_Order_Item $oOrderItem  The line item being cancelled.
	 * @return array{sMessage:string,bStatus:bool} Result suitable for an order note.
	 */
	public function cancel_timeslot_ticket($iOrderID, $iCustomerID, $oOrderItem)
    {        
        global $wpdb;
        $sTimeslotID     = $oOrderItem->get_meta('tpfw_timeslot_id', true);
        // No user_id in the predicate - see cancel_ticket() in class--ticket-wc-product.php:
        // the dashboard transfer rewrites the holder, so filtering on the purchaser left a
        // transferred seat live through a cancel or a refund.
        $oTimeslotTicketExistsPrepared = $wpdb->prepare(
            'SELECT * FROM %i WHERE timeslot_id = %s AND product_id = %d AND order_id = %d AND order_line_id = %d AND deleted IS NULL;',
            array(
				$wpdb->prefix . 'tpfw_timeslot_tickets',
                $sTimeslotID,
                $oOrderItem->get_product_id(),
                $iOrderID,
                $oOrderItem->get_id()
            )
        );

        // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- $oTimeslotTicketExistsPrepared is the return value of $wpdb->prepare() above.
        $oTimeslotTicketExistsResult = $wpdb->get_results($oTimeslotTicketExistsPrepared);
        // A failed read comes back as an empty array, not false - see cancel_ticket().
        if(!is_array($oTimeslotTicketExistsResult) || !empty($wpdb->last_error))
            return array('sMessage' => __('Timeslot tickets could not be loaded for cancellation.', 'tickets-passes-for-woocommerce'), 'bStatus' => false);

        // A half-done earlier attempt is finished first - see cancel_ticket().
        if(!$this->finish_half_revoked($iOrderID, $oOrderItem))
            return array('sMessage' => __('Codes revoked by an earlier attempt on this line could not be finished. Retry this line.', 'tickets-passes-for-woocommerce'), 'bStatus' => false);

        $oOrder                    = wc_get_order($iOrderID);
        $sCurrentDatetime          = current_time('mysql');
        foreach($oTimeslotTicketExistsResult as $oExistResult)
        {
            $sFailed = $this->revoke_row($oExistResult, $sCurrentDatetime);
            if($sFailed === 'stats')
                return array('sMessage' => sprintf(/* translators: %s: ticket or pass id. */ __('Timeslot ticket %s check-ins could not be cancelled. Retry.', 'tickets-passes-for-woocommerce'), $oExistResult->nano_id), 'bStatus' => false);
            if($sFailed !== '')
                return array('sMessage' => sprintf(/* translators: %s: ticket or pass id. */ __('Timeslot ticket %s could not be cancelled. Retry this line.', 'tickets-passes-for-woocommerce'), $oExistResult->nano_id), 'bStatus' => false, 'bRetry' => $sFailed === 'busy');
			if($oOrder)
			{
				$oOrder->add_order_note(sprintf(
					/* translators: %s: nano id */
					__('Timeslot Ticket with ID: %s cancelled', 'tickets-passes-for-woocommerce'),
					$oExistResult->nano_id
				));
				$oOrder->save();
			}
        }

        // The whole line is revoked, so no id stays on it - including one a failed save left.
        $bLineIDsCleared = $this->clear_line_ids($oOrderItem);
        if($bLineIDsCleared && $oOrderItem->save() === false)
            return array('sMessage' => __('Timeslot ticket cancelled but order-line metadata could not be saved. Retry.', 'tickets-passes-for-woocommerce'), 'bStatus' => false);

        // Released whenever the line carries a hold, even if the product's switch was turned off since: add-to-cart and checkout still count it.
        // Only while the hold is still this order's: a later order made from the same cart line takes it over.
        // A failed payment keeps it: the customer usually retries the same order, and the hold
        // still ends on its own valid_to if they do not.
        $oHoldOrder = wc_get_order($iOrderID);
        if(!empty($oOrderItem->get_meta('tpfw_reservation_id', true)) && !($oHoldOrder && $oHoldOrder->has_status('failed')))
        {                
            $sCurrentDatetime                       = current_time('mysql');
            $sReservationTableName                  = $wpdb->prefix . "tpfw_timeslot_reservations";
            $sUpdateTimeslotReservationSQL          = $wpdb->prepare('	UPDATE %i
                                                                        SET updated = %s, deleted = %s
                                                                        WHERE reservation_id = %s AND (order_id IS NULL OR order_id = %d)', array(
				$sReservationTableName,$sCurrentDatetime, $sCurrentDatetime, $oOrderItem->get_meta('tpfw_reservation_id', true), $iOrderID));
            // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- $sUpdateTimeslotReservationSQL is the return value of $wpdb->prepare() above.
            if($wpdb->query($sUpdateTimeslotReservationSQL) === false)
                return array('sMessage' => __('Timeslot reservation could not be released. Retry this line.', 'tickets-passes-for-woocommerce'), 'bStatus' => false);
        }

        return array(
            'sMessage' => __('All related tickets have been cancelled', 'tickets-passes-for-woocommerce'),
            'bStatus' => true,
            'bNoop' => empty($oTimeslotTicketExistsResult) && !$bLineIDsCleared,
        );
    }

    /**
     * Replaces the quantity stepper on the classic Cart page with a fixed value.
     *
     * The reservation and the slot's capacity were both taken for the quantity that was added, so
     * editing it in the cart would silently oversell the slot.
     *
     * @param string $product_quantity Quantity HTML WooCommerce would render.
     * @param string $cart_item_key    Cart item key.
     * @param array  $cart_item        The cart item.
     * @return string Fixed quantity markup for timeslot tickets, otherwise the incoming HTML.
     */
    public function tpfw_timeslot_disable_cart_item_quantity($product_quantity, $cart_item_key, $cart_item)
    {        
        $oProduct = wc_get_product($cart_item['product_id']);
        if(is_cart() && is_a($oProduct, 'TPFW_Product_Timeslot_Ticket')) 
        {
            $product_quantity = sprintf( '<strong>%s</strong><input type="hidden" name="cart[%s][qty]" value="%s" />', esc_html($cart_item['quantity']), esc_attr($cart_item_key), esc_attr($cart_item['quantity']) );
        }
        return $product_quantity;
    }

    /**
     * Refuses a quantity change for a timeslot line posted from the classic Cart page.
     *
     * Untrusted: $quantity comes from the posted cart[<key>][qty] field, which the fixed markup above
     * does not stop a client from editing. Any change other than 0 (which removes the line and
     * releases its reservation) is refused, so the line keeps the quantity its reservation holds.
     *
     * @param bool      $bPassed       Whether validation has passed so far.
     * @param string    $cart_item_key Cart item key.
     * @param array     $values        The cart item, from the server-side cart session.
     * @param int|float $quantity      Requested quantity, already passed through wc_stock_amount().
     * @return bool False for a timeslot line being set to anything but 0, otherwise the incoming value.
     */
    public function tpfw_timeslot_refuse_cart_quantity_update($bPassed, $cart_item_key, $values, $quantity)
    {
        if($quantity > 0 && is_a($values['data'] ?? null, 'TPFW_Product_Timeslot_Ticket'))
        {
            wc_add_notice(__('The quantity of a timeslot booking cannot be changed in the cart. Remove it and book again instead.', 'tickets-passes-for-woocommerce'), 'error');
            return false;
        }
        return $bPassed;
    }

    /**
     * Makes a timeslot line's quantity read-only in the Mini Cart drawer and the Cart/Checkout blocks.
     *
     * Untrusted: nothing is read from the request; $cart_item is the server-side cart line. The Store
     * API passes null for $cart_item outside the cart, so the product page keeps its quantity picker.
     *
     * @param bool       $bEditable Whether WooCommerce would let the quantity be edited.
     * @param WC_Product $product   Product on the line.
     * @param array|null $cart_item The cart item, or null outside the cart.
     * @return bool False for a timeslot cart line, otherwise the incoming value.
     */
    public function tpfw_timeslot_store_api_quantity_editable($bEditable, $product, $cart_item)
    {
        if(is_array($cart_item) && is_a($product, 'TPFW_Product_Timeslot_Ticket')) return false;
        return $bEditable;
    }

    /**
     * Pins a timeslot line's Store API minimum and maximum quantity to the quantity that was booked.
     *
     * Untrusted: a Store API update-item request carries a client-chosen quantity. 'editable' => false
     * only refuses one above the maximum, so the minimum is pinned too; the checked quantity is then
     * compared against $cart_item['quantity'], the server-side value the reservation was taken for.
     * Removing the line goes through remove-item, which these limits do not touch.
     *
     * @param int|float  $mValue    Limit WooCommerce computed.
     * @param WC_Product $product   Product on the line.
     * @param array|null $cart_item The cart item, or null outside the cart.
     * @return int|float The booked quantity for a timeslot cart line, otherwise the incoming value.
     */
    public function tpfw_timeslot_store_api_quantity_limit($mValue, $product, $cart_item)
    {
        if(isset($cart_item['quantity']) && is_a($product, 'TPFW_Product_Timeslot_Ticket')) return wc_stock_amount($cart_item['quantity']);
        return $mValue;
    }

    /**
     * Extends each line's reservation once the order exists, by the product's order-duration setting.
     *
     * Without this the reservation would expire while the customer is still paying - the order is
     * created before payment completes on both the classic and the Store API checkout.
     *
     * This is also where a second order made from the same cart takes the hold over from the first
     * one, if may_use_hold() allows it. Under the slot lock, so the first order cannot be issued
     * on the same places meanwhile.
     *
     * Untrusted: the slot and reservation ids in the line meta came from the cart session. They
     * reach SQL and the lock name only through prepare().
     *
     * @param WC_Order $order The order just created.
     * @return void
     */
    public function tpfw_reservation_time_added_woocommerce_new_order($oOrder)
    {
        if(empty($oOrder)) return;
        if(empty($oOrder->get_items())) return;
        global $wpdb;
        $sCurrentDatetime = current_time('mysql');
        foreach($oOrder->get_items() as $oOrderItem)
        {
            $oProduct = wc_get_product($oOrderItem->get_product_id());
            if(!is_a($oProduct, 'TPFW_Product_Timeslot_Ticket')) continue;
            if($oOrderItem->get_meta('tpfw_reservation_id', true) == null || $oOrderItem->get_meta('tpfw_reservation_id', true) == "") continue;

            // The policy and length the hold was made with; the product's current settings only for lines from before they were recorded.
            $sLineDuration = $oOrderItem->get_meta('tpfw_reservation_duration', true);
            $_timeslot_ticket_reservation_enable         = 'yes';
            $_timeslot_ticket_reservation_duration       = $sLineDuration !== '' ? (int)$sLineDuration : (int)get_post_meta($oProduct->get_id(), '_tpfw_timeslot_ticket_reservation_duration', true);
            $_timeslot_ticket_reservation_order_duration = get_post_meta($oProduct->get_id(), '_tpfw_timeslot_ticket_reservation_order_duration', true);
            if($_timeslot_ticket_reservation_enable == "yes" && $_timeslot_ticket_reservation_duration > 0)
            {
                $_timeslot_ticket_reservation_order_duration = (int)$_timeslot_ticket_reservation_order_duration <= 1 ? 600 : (int)$_timeslot_ticket_reservation_order_duration;
                // The real end instant, written as site wall clock like every valid_to.
                $sNewReservationValidTo = wp_date('Y-m-d H:i:s', $this->reservation_started($oOrderItem->get_meta('tpfw_reservation_started', true), $oOrderItem->get_meta('tpfw_reservation_time', true)) + $_timeslot_ticket_reservation_duration + $_timeslot_ticket_reservation_order_duration);

                $sReservationTableName                  = $wpdb->prefix . "tpfw_timeslot_reservations";
                $sUpdateTimeslotReservationSQL          = $wpdb->prepare('	UPDATE %i
                                                                SET updated = %s, valid_to = %s, order_id=%d, order_line_id=%d
                                                                WHERE deleted IS null AND reservation_id = %s', array(
				$sReservationTableName,$sCurrentDatetime, $sNewReservationValidTo, $oOrder->get_id(), $oOrderItem->get_id(), $oOrderItem->get_meta('tpfw_reservation_id', true)));
                list($bRan, $mExtended) = $this->oFunctions->with_named_lock($wpdb, 'tpfw_timeslot_' . (string)$oOrderItem->get_meta('tpfw_timeslot_id', true),
                    function() use ($wpdb, $oOrder, $oOrderItem, $sUpdateTimeslotReservationSQL)
                    {
                        if(!$this->may_use_hold($wpdb, (string)$oOrderItem->get_meta('tpfw_reservation_id', true), (int)$oOrder->get_id())) return 0;
                        // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- $sUpdateTimeslotReservationSQL is the return value of $wpdb->prepare() above.
                        return $wpdb->query($sUpdateTimeslotReservationSQL);
                    }, true);
                if((!$bRan || $mExtended === false) && function_exists('wc_get_logger'))
                {
                    wc_get_logger()->error(wp_json_encode(array('event' => 'reservation_extend_failed', 'order_id' => $oOrder->get_id(), 'line_id' => $oOrderItem->get_id())), array('source' => 'tickets-passes-for-woocommerce'));
                }
            }
        }                    
    }   

    /**
     * Removes cart items whose reservation has run out, and tells the customer why.
     *
     * Runs on cart render, on checkout init and on woocommerce_check_cart_items - the last of which
     * is what both the classic and the Store API checkout call right before creating the order, so an
     * error notice raised here blocks the order the same way an out-of-stock notice would.
     *
     * @return void
     */
    public function tpfw_remove_expired_timeslot_ticket_reservations() 
    {
        if(is_admin()) return;
        // WC()->cart is null before woocommerce_load_cart_from_session has run, and on Store API
        // requests that never build a cart at all - both would fatal on ->get_cart().
        if(is_null(WC()->cart)) return;
        $aCartContent = WC()->cart->get_cart();
        if(empty($aCartContent))
        {
            return;
        }

        global $wpdb;
        foreach($aCartContent as $sCartContentKey => $oCartItem)
        {                
            if(!isset($oCartItem['reservation_id']) || empty($oCartItem['reservation_id']) || $oCartItem['reservation_id'] == "")
            {
                continue;
            }

            // The length the hold was made with; the product meta only for carts from before it was stored.
            $_timeslot_ticket_reservation_duration = isset($oCartItem['reservation_duration']) ? (int)$oCartItem['reservation_duration'] : (int)get_post_meta($oCartItem['product_id'], '_tpfw_timeslot_ticket_reservation_duration', true);
            // Elapsed time in real seconds, so a DST change cannot end the hold early or late.
            if($this->reservation_started($oCartItem['reservation_started'] ?? null, $oCartItem['reservation_time'] ?? 0) + $_timeslot_ticket_reservation_duration - time() <= 0)
            {
                $oProduct              = wc_get_product($oCartItem['product_id']);
                $sReservationTableName = $wpdb->prefix . "tpfw_timeslot_reservations";
                $sCurrentDatetime      = current_time('mysql');
                // A hold an order has taken over (checkout extended it) runs on that order's valid_to,
                // not the cart clock: releasing it would strand an order that is being paid.
                $oHold = $wpdb->get_row($wpdb->prepare('SELECT order_id, valid_to FROM %i WHERE reservation_id = %s AND deleted IS NULL LIMIT 1', $sReservationTableName, $oCartItem['reservation_id']));
                if(!empty($oHold->order_id) && !empty($oHold->valid_to) && strtotime($oHold->valid_to) > strtotime($sCurrentDatetime))
                {
                    continue;
                }
                $sUpdateReservationSQL = $wpdb->prepare('	UPDATE %i
                                                                SET   deleted        = %s, updated = %s
                                                                WHERE reservation_id = %s AND (order_id IS NULL OR valid_to IS NULL OR valid_to <= %s)', $sReservationTableName, $sCurrentDatetime, $sCurrentDatetime, $oCartItem['reservation_id'], $sCurrentDatetime);
                
                // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- $sUpdateReservationSQL is the return value of $wpdb->prepare() above.
                $wpdb->get_results($sUpdateReservationSQL);
                WC()->cart->remove_cart_item($sCartContentKey);
                // The product can have been deleted while the item sat in the cart, in which case
                // wc_get_product() is false - the reservation still has to be released and the
                // customer still has to be told, so fall back to a generic name instead of fatalling.
                $sRemovedName = $oProduct ? $oProduct->get_name() : __('the reserved timeslot', 'tickets-passes-for-woocommerce');
                wc_add_notice(__('The following product was removed because the reservation was no longer valid:', 'tickets-passes-for-woocommerce') . ' ' . $sRemovedName, 'error');
            }
        }
    }

    /**
     * Blocks checkout for any timeslot line that issuance would refuse once paid.
     *
     * Runs on woocommerce_check_cart_items after the expiry sweep, which both the classic checkout
     * and the Store API checkout fire before creating the order; an error notice stops the order.
     * Each line is re-checked the way add-to-cart checked it: the sales window is open, the slot
     * is still this product's, live and not started, and it has free places for this line.
     *
     * Untrusted: the cart session (timeslot_id, reservation_id, quantity) was built from customer
     * input at add-to-cart. It is only used to look rows up through prepare(), with the slot matched
     * on id AND product. Capacity is re-counted under the same tpfw_timeslot_<id> lock issuance and
     * add-to-cart take, and fails closed when the lock cannot be had. Counted against the slot:
     * issued tickets, other live reservations (never this line's own, which holds these very
     * places) and earlier lines of this cart on the same slot that hold no reservation row.
     *
     * ponytail: with reservations off this narrows the window rather than closing it - two
     * checkouts at the same moment can both pass and one still fails at issuance. Reservations on
     * close it.
     *
     * @return void
     */
    public function tpfw_revalidate_timeslot_cart_items()
    {
        if(is_null(WC()->cart)) return;
        global $wpdb;
        $sNow   = current_time('mysql');
        $aTaken = array();
        foreach(WC()->cart->get_cart() as $aCartItem)
        {
            $oProduct = $aCartItem['data'] ?? null;
            if(!is_a($oProduct, 'TPFW_Product_Timeslot_Ticket')) continue;
            $iProductID = (int)($aCartItem['product_id'] ?? 0);
            $iQuantity  = max(1, absint($aCartItem['quantity'] ?? 1));
            $sOwnID     = is_string($aCartItem['reservation_id'] ?? null) ? $aCartItem['reservation_id'] : '';
            $sSlotID    = is_scalar($aCartItem['timeslot_id'] ?? null) ? (string)$aCartItem['timeslot_id'] : '';
            // Product names are shown the way WooCommerce's own cart notices show them; both
            // checkouts pass notices through their own HTML filter on output.
            $sName      = $oProduct->get_name();

            if(get_post_meta($iProductID, '_tpfw_timeslot_sales_timespan_enable', true) === 'yes'
                && !$this->oFunctions->is_within_sales_window(
                    get_post_meta($iProductID, '_tpfw_timeslot_sales_timespan_start', true),
                    get_post_meta($iProductID, '_tpfw_timeslot_sales_timespan_end', true)))
            {
                /* translators: %s: product name */
                wc_add_notice(sprintf(__('%s is no longer on sale. Remove it from the cart to continue.', 'tickets-passes-for-woocommerce'), $sName), 'error');
                continue;
            }

            $oSlot = $sSlotID === '' ? null : $wpdb->get_row($wpdb->prepare(
                'SELECT id, start, end, available_slots FROM %i WHERE id = %s AND product_id = %d AND deleted IS NULL AND start >= %s',
                $wpdb->prefix . 'tpfw_timeslots', $sSlotID, $iProductID, $sNow
            ));
            if(!$oSlot)
            {
                /* translators: %s: product name */
                wc_add_notice(sprintf(__('The timeslot booked for %s is no longer available. Remove it from the cart and pick another one.', 'tickets-passes-for-woocommerce'), $sName), 'error');
                continue;
            }
            // The cart keeps the time shown at add-to-cart; a slot moved since would be paid for at
            // the old time and then refused at issuance (D-4), as pay-for-order checks too.
            $sCartStart = is_string($aCartItem['timeslot_start'] ?? null) ? $aCartItem['timeslot_start'] : '';
            $sCartEnd   = is_string($aCartItem['timeslot_end'] ?? null) ? $aCartItem['timeslot_end'] : '';
            if(($sCartStart !== '' && strtotime($sCartStart) !== strtotime((string)$oSlot->start))
                || ($sCartEnd !== '' && strtotime($sCartEnd) !== strtotime((string)$oSlot->end)))
            {
                /* translators: %s: product name */
                wc_add_notice(sprintf(__('The timeslot booked for %s has been moved. Remove it from the cart and book it again.', 'tickets-passes-for-woocommerce'), $sName), 'error');
                continue;
            }

            $bReserve = get_post_meta($iProductID, '_tpfw_timeslot_ticket_reservation_enable', true) === 'yes';
            // A line whose places sit in a live reservation row is counted by the SUM below for
            // every other line; any other line has to be carried over by hand.
            // Set under the lock: whether this line's own hold is a live row, which the SUM for the
            // other lines then counts. A released hold (Cart Undo with reservations off) is not.
            $bCountedInDb = false;
            $iTaken       = $aTaken[$oSlot->id] ?? 0;
            list($bRan, $bFits) = $this->oFunctions->with_named_lock($wpdb, 'tpfw_timeslot_' . $oSlot->id,
                function() use ($wpdb, $oSlot, $sNow, $iQuantity, $bReserve, $sOwnID, $iTaken, &$bCountedInDb)
                {
                    // The hold went to an order that is paid or awaiting a transfer: this line would reach payment unheld.
                    if(!$this->may_use_hold($wpdb, $sOwnID)) return false;
                    // Read under the lock: the slot object above predates the wait, and an admin may have cancelled it since.
                    $iFree = $this->locked_free_places($wpdb, $oSlot->id, $sNow, $sOwnID);
                    if($iFree === null || $iFree - $iTaken < $iQuantity) return false;
                    // Cart Undo restores a line whose hold was released when it was removed, and
                    // cancelling an unpaid order releases the hold its cart line still names. It
                    // fits, so it takes its places back now rather than reaching payment unheld.
                    // Only a released, unexpired hold of this slot is revived, and it comes off the
                    // old order; a live one is untouched. Untrusted: the cart session's
                    // reservation_id, bound through prepare().
                    if($bReserve && $sOwnID !== '' && $wpdb->query($wpdb->prepare(
                        'UPDATE %i SET deleted = NULL, updated = %s, order_id = NULL, order_line_id = NULL WHERE reservation_id = %s AND timeslot_id = %s AND deleted IS NOT NULL AND valid_to > %s',
                        $wpdb->prefix . 'tpfw_timeslot_reservations', $sNow, $sOwnID, $oSlot->id, $sNow
                    )) === false) return false;
                    $bCountedInDb = $sOwnID !== '' && (bool)$wpdb->get_var($wpdb->prepare(
                        'SELECT 1 FROM %i WHERE reservation_id = %s AND timeslot_id = %s AND deleted IS NULL AND valid_to > %s LIMIT 1',
                        $wpdb->prefix . 'tpfw_timeslot_reservations', $sOwnID, $oSlot->id, $sNow
                    ));
                    return true;
                }, true);
            if(!$bRan)
            {
                /* translators: %s: product name */
                wc_add_notice(sprintf(__('The timeslot booked for %s is being booked by someone else right now. Please try again in a moment.', 'tickets-passes-for-woocommerce'), $sName), 'error');
                continue;
            }
            if(!$bFits)
            {
                /* translators: %s: product name */
                wc_add_notice(sprintf(__('The timeslot booked for %s no longer has enough free places. Remove it from the cart and pick another one.', 'tickets-passes-for-woocommerce'), $sName), 'error');
                continue;
            }
            if(!$bCountedInDb) $aTaken[$oSlot->id] = $iTaken + $iQuantity;
        }
    }

    /**
     * The pay-for-order page skips the cart, so an order's timeslot lines get the cart's slot and
     * capacity recheck here, through the hooks the base class registers. A line is asked only for
     * the places issuance would still take: its target less the tickets it has live, which are
     * already counted as sold.
     *
     * Untrusted: nothing customer-supplied - slot and reservation ids come from the order's lines
     * and reach SQL through prepare(); capacity is counted under the slot lock, failing closed.
     *
     * @param WC_Order $oOrder The order about to be paid.
     * @return string[] Why its timeslot lines cannot be paid; empty when they can.
     */
    protected function order_pay_errors($oOrder)
    {
        $aErrors = array();
        if(!is_a($oOrder, 'WC_Order')) return $aErrors;
        global $wpdb;
        $sNow   = current_time('mysql');
        $aTaken = array();
        foreach($oOrder->get_items() as $oOrderItem)
        {
            $oProduct = $oOrderItem->get_product();
            if(!is_a($oProduct, 'TPFW_Product_Timeslot_Ticket')) continue;
            $sName     = $oOrderItem->get_name();
            $sOwnID    = (string)$oOrderItem->get_meta('tpfw_reservation_id', true);
            $oSlot     = $wpdb->get_row($wpdb->prepare(
                'SELECT id, start, end FROM %i WHERE id = %s AND product_id = %d AND deleted IS NULL AND start >= %s',
                $wpdb->prefix . 'tpfw_timeslots', (string)$oOrderItem->get_meta('tpfw_timeslot_id', true), $oOrderItem->get_product_id(), $sNow
            ));
            if(!$oSlot)
            {
                /* translators: %s: product name */
                $aErrors[] = sprintf(__('The timeslot booked for %s is no longer available, so this order cannot be paid. Please place a new order.', 'tickets-passes-for-woocommerce'), $sName);
                continue;
            }
            // A slot moved since the line was bought would be refused at issuance (D-4), so refuse the payment now.
            $sLineStart = (string)$oOrderItem->get_meta('tpfw_timeslot_start', true);
            $sLineEnd   = (string)$oOrderItem->get_meta('tpfw_timeslot_end', true);
            if(($sLineStart !== '' && strtotime($sLineStart) !== strtotime((string)$oSlot->start))
                || ($sLineEnd !== '' && strtotime($sLineEnd) !== strtotime((string)$oSlot->end)))
            {
                /* translators: %s: product name */
                $aErrors[] = sprintf(__('The timeslot booked for %s has been moved, so this order cannot be paid. Please place a new order.', 'tickets-passes-for-woocommerce'), $sName);
                continue;
            }
            $iTaken = $aTaken[$oSlot->id] ?? 0;
            $iNeed  = 0;
            $bOwnHold = false;
            list($bRan, $bFits) = $this->oFunctions->with_named_lock($wpdb, 'tpfw_timeslot_' . $oSlot->id,
                function() use ($wpdb, $oOrder, $oOrderItem, $oSlot, $sNow, $sOwnID, $iTaken, &$iNeed, &$bOwnHold)
                {
                    $iOrderID = (int)$oOrder->get_id();
                    $aRows    = $wpdb->get_results($wpdb->prepare(
                        'SELECT nano_id, deleted, manual_cancelled_at FROM %i WHERE timeslot_id = %s AND product_id = %d AND order_id = %d AND order_line_id = %d',
                        $wpdb->prefix . 'tpfw_timeslot_tickets', $oSlot->id, $oOrderItem->get_product_id(), $iOrderID, $oOrderItem->get_id()
                    ));
                    // A failed read is an empty array, which would pass for "nothing issued yet".
                    if(!is_array($aRows) || !empty($wpdb->last_error)) return false;
                    $iLive = count(array_filter($aRows, function($oRow) { return empty($oRow->deleted); }));
                    $iNeed = max(0, $this->reissue_target($oOrderItem, $aRows, $this->unrefunded_quantity($iOrderID, $oOrderItem)) - $iLive);
                    if($iNeed === 0) return true;
                    // A hold a later order took over counts against this one.
                    if(!$this->may_use_hold($wpdb, $sOwnID, $iOrderID)) $sOwnID = '';
                    $iFree = $this->locked_free_places($wpdb, $oSlot->id, $sNow, $sOwnID);
                    if($iFree === null || $iFree - $iTaken < $iNeed) return false;
                    $bOwnHold = $sOwnID !== '' && (bool)$wpdb->get_var($wpdb->prepare(
                        'SELECT 1 FROM %i WHERE reservation_id = %s AND timeslot_id = %s AND deleted IS NULL AND valid_to > %s LIMIT 1',
                        $wpdb->prefix . 'tpfw_timeslot_reservations', $sOwnID, $oSlot->id, $sNow
                    ));
                    return true;
                }, true);
            if(!$bRan || !$bFits)
            {
                /* translators: %s: product name */
                $aErrors[] = sprintf(__('The timeslot booked for %s no longer has enough free places, so this order cannot be paid. Please place a new order.', 'tickets-passes-for-woocommerce'), $sName);
                continue;
            }
            if(!$bOwnHold) $aTaken[$oSlot->id] = $iTaken + $iNeed;
        }
        return $aErrors;
    }

    /**
     * Whether a cart or an order may use the hold its line names. Call it inside the slot's lock.
     *
     * Every order made from one cart line carries the same reservation id, so the id alone does not
     * say whose hold it is; the row's order_id does. A hold nobody has yet, or the caller's own, may
     * be used. So may one left on an older order the customer never paid: in these statuses
     * WooCommerce keeps the cart and lets a new order replace the old one. Never one on a paid or
     * on-hold order, nor one a newer order has: the older order would otherwise take it back when
     * its pay page is opened.
     *
     * Untrusted: the reservation id comes from the cart session or line meta and reaches SQL only
     * through prepare(). A failed read, or an owner that cannot be loaded, answers false.
     *
     * @param wpdb   $wpdb           Database.
     * @param string $sReservationID Reservation id on the line; '' when it has none.
     * @param int    $iOrderID       Order asking; 0 for the cart.
     * @return bool
     */
    private function may_use_hold($wpdb, $sReservationID, $iOrderID = 0)
    {
        if($sReservationID === '') return true;
        $iOwnerID = (int)$wpdb->get_var($wpdb->prepare(
            'SELECT order_id FROM %i WHERE reservation_id = %s LIMIT 1', $wpdb->prefix . 'tpfw_timeslot_reservations', $sReservationID
        ));
        if(!empty($wpdb->last_error)) return false;
        if($iOwnerID === 0 || $iOwnerID === $iOrderID) return true;
        if($iOrderID > 0 && $iOwnerID > $iOrderID) return false;
        $oOwner = wc_get_order($iOwnerID);
        return $oOwner && $oOwner->has_status(array('pending', 'failed', 'cancelled', 'checkout-draft'));
    }

    /**
     * Free places on a slot, read fresh. Call it inside the slot's lock.
     *
     * Re-reads the slot, so a slot cancelled or resized while the caller waited for the lock is
     * seen; counts sold tickets and every live hold except $sOwnID.
     *
     * Untrusted: nothing from the request - the ids reach SQL only through prepare().
     *
     * @param wpdb   $wpdb    Database.
     * @param string $sSlotID Slot id.
     * @param string $sNow    Site wall clock, mysql format.
     * @param string $sOwnID  Reservation to leave out of the count; '' counts all.
     * @return int|null Free places; null when the slot is gone/cancelled or a read failed.
     */
    private function locked_free_places($wpdb, $sSlotID, $sNow, $sOwnID = '')
    {
        $oLive = $wpdb->get_row($wpdb->prepare('SELECT available_slots FROM %i WHERE id = %s AND deleted IS NULL', $wpdb->prefix . 'tpfw_timeslots', $sSlotID));
        $mSold = $wpdb->get_var($wpdb->prepare(
            'SELECT COUNT(*) FROM %i WHERE timeslot_id = %s AND deleted IS NULL',
            $wpdb->prefix . 'tpfw_timeslot_tickets', $sSlotID
        ));
        $mReserved = $wpdb->get_var($wpdb->prepare(
            'SELECT COALESCE(SUM(quantity), 0) FROM %i WHERE deleted IS NULL AND valid_to > %s AND timeslot_id = %s AND reservation_id <> %s',
            $wpdb->prefix . 'tpfw_timeslot_reservations', $sNow, $sSlotID, $sOwnID
        ));
        // The counts always answer a row, so null is a failed read (or no live slot): no places, not all of them.
        if(!$oLive || $mSold === null || $mReserved === null) return null;
        return (int)$oLive->available_slots - (int)$mSold - (int)$mReserved;
    }

    /**
     * Releases a reservation as soon as its cart item is removed, instead of waiting for expiry.
     *
     * @param string  $cart_item_key Key of the removed item.
     * @param WC_Cart $cart          The cart it was removed from.
     * @return void
     */
    public function tpfw_delete_reservation_on_cart_item_removed($sCartItemKey, $oCart)
    {
        // WC_Cart::remove_cart_item() moves the item into removed_cart_contents (keyed the
        // same way) right before firing this hook - that's the only place the reservation_id
        // is still available, the item is already gone from get_cart() by this point.
        $aCartItem = $oCart->removed_cart_contents[$sCartItemKey] ?? null;
        if(empty($aCartItem)) return;
        $this->tpfw_delete_reservation_on_session_drop($sCartItemKey, $aCartItem);
    }

    /**
     * woocommerce_remove_cart_item_from_session: WooCommerce drops a line it cannot load (product
     * deleted, unpurchasable, changed) without remove_cart_item(), so its hold is released here.
     * A hold an order has taken over is left to that order.
     *
     * @param string $sCartItemKey Key of the dropped item.
     * @param array  $aCartItem    The dropped item's session values.
     * @return void
     */
    public function tpfw_delete_reservation_on_session_drop($sCartItemKey, $aCartItem)
    {
        if(!is_array($aCartItem) || empty($aCartItem['reservation_id']) || !is_string($aCartItem['reservation_id'])) return;

        global $wpdb;
        $sReservationTableName = $wpdb->prefix . "tpfw_timeslot_reservations";
        $sCurrentDatetime      = current_time('mysql');
        $sDeleteReservationSQL = $wpdb->prepare('	UPDATE %i
                                                    SET deleted = %s, updated = %s
                                                    WHERE deleted IS NULL AND order_id IS NULL AND reservation_id = %s', $sReservationTableName, $sCurrentDatetime, $sCurrentDatetime, $aCartItem['reservation_id']);
        // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- $sDeleteReservationSQL is the return value of $wpdb->prepare() above.
        $wpdb->query($sDeleteReservationSQL);
    }

    /**
     * Blocks the add-to-cart when no slot was picked or the chosen slot has no capacity left.
     *
     * Remaining capacity is the slot's available_slots minus every live reservation on it. The
     * quantity is taken from WooCommerce's own $request_quantity rather than $_POST, because the
     * Store API, wc_add_to_cart() and the REST API never populate that field.
     *
     * Nothing is written here: a later validator can still veto, so the reservation is taken in
     * tpfw_timeslot_ticket_add_to_cart_action(), which re-checks capacity under the same lock.
     *
     * @param bool  $passed           Whether validation has passed so far.
     * @param int   $product_id       Product being added.
     * @param int   $request_quantity Quantity WooCommerce intends to add.
     * @param int   $variation_id     Variation id (unused for timeslot tickets).
     * @param array $variation        Variation attributes (unused).
     * @param array $cart_item_data   Cart item data, when the caller passes it (Store API).
     * @return bool False to block the add-to-cart, otherwise the incoming value.
     */
    public function tpfw_timeslot_ticket_add_to_cart_validation($passed, $product_id, $request_quantity, $variation_id = 0, $variation = array(), $cart_item_data = array())
    {
        if(!$passed) return false;
        $oProduct = wc_get_product($product_id);
        if(!is_a($oProduct, 'TPFW_Product_Timeslot_Ticket')) return $passed;

        // Data the caller passed for this line wins over the request, which may belong to another product.
        // phpcs:ignore WordPress.Security.NonceVerification.Missing -- add-to-cart is a public storefront POST that WooCommerce does not nonce-protect; this only reads the posted slot id.
        $sSlotID = sanitize_text_field(wp_unslash($cart_item_data['timeslot_id'] ?? ($_POST['timeslot-id'] ?? '')));
        if($sSlotID === '')
        {
            wc_add_notice(__('Please pick a timeslot before adding this to the cart.', 'tickets-passes-for-woocommerce'), 'error');
            return false;
        }
        if(get_post_meta($product_id, '_tpfw_timeslot_sales_timespan_enable', true) === 'yes'
            && !$this->oFunctions->is_within_sales_window(
                get_post_meta($product_id, '_tpfw_timeslot_sales_timespan_start', true),
                get_post_meta($product_id, '_tpfw_timeslot_sales_timespan_end', true)))
        {
            wc_add_notice(__('This product is not available for purchase right now.', 'tickets-passes-for-woocommerce'), 'error');
            return false;
        }

        global $wpdb;
        $sNow = current_time('mysql');
        $oSlot = $wpdb->get_row($wpdb->prepare(
            'SELECT id, start, end, available_slots FROM %i WHERE id = %s AND product_id = %d AND deleted IS NULL AND start >= %s',
            $wpdb->prefix . 'tpfw_timeslots', $sSlotID, $product_id, $sNow
        ));
        if(!$oSlot)
        {
            wc_add_notice(__('That timeslot is no longer available. Please pick another one.', 'tickets-passes-for-woocommerce'), 'error');
            return false;
        }
        $iQuantity = max(1, absint($request_quantity));
        // The Store API builds the cart item data, and so takes the hold, before it validates. Only a
        // hold made in this request is left out of the count; any other id passed in still counts.
        $sOwnID = $cart_item_data['reservation_id'] ?? '';
        if(!is_string($sOwnID) || !isset($this->aUnconfirmedReservationIDs[$sOwnID])) $sOwnID = '';
        list($bRan, $bFits) = $this->oFunctions->with_named_lock($wpdb, 'tpfw_timeslot_' . $oSlot->id,
            function() use ($wpdb, $oSlot, $sNow, $iQuantity, $sOwnID)
            {
                // Live holds count even with reservations switched off: a hold made before the switch still owns its places.
                $iFree = $this->locked_free_places($wpdb, $oSlot->id, $sNow, $sOwnID);
                return $iFree !== null && $iFree >= $iQuantity;
            }, true);
        if(!$bRan || !$bFits)
        {
            wc_add_notice(__('Unable to add because this timeslot has insufficient availability.', 'tickets-passes-for-woocommerce'), 'error');
            return false;
        }
        return true;
    }

    /**
     * Copies the chosen timeslot onto the cart item and, when enabled, opens a reservation for it.
     *
     * The reservation id doubles as the cart line's unique_key, so two bookings of the same slot stay
     * separate lines rather than being merged into one by WooCommerce.
     *
     * @param array $cart_item_data Custom cart item data.
     * @param int   $product_id     Product being added.
     * @param int   $variation_id   Variation id (unused for timeslot tickets).
     * @param int   $quantity       Quantity being added; also the size of the reservation.
     * @return array The cart item data with the timeslot and reservation details added.
     */
    public function tpfw_timeslot_ticket_add_to_cart_action($cart_item_data, $product_id, $variation_id, $quantity)
    {
        $oProduct = wc_get_product($product_id);
        if(!is_a($oProduct, 'TPFW_Product_Timeslot_Ticket')) return $cart_item_data;
        // Data the caller passed for this line wins over the request, which may belong to another product.
        // phpcs:ignore WordPress.Security.NonceVerification.Missing -- add-to-cart is a public storefront POST that WooCommerce does not nonce-protect; this only reads the posted slot id.
        $sSlotID = sanitize_text_field(wp_unslash($cart_item_data['timeslot_id'] ?? ($_POST['timeslot-id'] ?? '')));
        $iQuantity = max(1, absint($quantity));
        // WC_Cart::add_to_cart() turns a thrown message into a notice and refuses the add. The Store
        // API answers 500 to a plain Exception and with the given 4xx to a RouteException.
        if($sSlotID === '') throw new \Automattic\WooCommerce\StoreApi\Exceptions\RouteException('tpfw_timeslot_missing', esc_html__('Please pick a timeslot before adding this to the cart.', 'tickets-passes-for-woocommerce'), 400);

        global $wpdb;
        $sNow = current_time('mysql');
        $oSlot = $wpdb->get_row($wpdb->prepare(
            'SELECT id, start, end, available_slots FROM %i WHERE id = %s AND product_id = %d AND deleted IS NULL AND start >= %s',
            $wpdb->prefix . 'tpfw_timeslots', $sSlotID, $product_id, $sNow
        ));
        if(!$oSlot) throw new \Automattic\WooCommerce\StoreApi\Exceptions\RouteException('tpfw_timeslot_unavailable', esc_html__('That timeslot is no longer available.', 'tickets-passes-for-woocommerce'), 409);
        $bReserve = get_post_meta($product_id, '_tpfw_timeslot_ticket_reservation_enable', true) === 'yes';
        $iDuration = (int)get_post_meta($product_id, '_tpfw_timeslot_ticket_reservation_duration', true);
        list($bRan, $mReservationID) = $this->oFunctions->with_named_lock($wpdb, 'tpfw_timeslot_' . $oSlot->id,
            function() use ($wpdb, $oSlot, $product_id, $iQuantity, $bReserve, $iDuration, $sNow)
            {
                $iFree = $this->locked_free_places($wpdb, $oSlot->id, $sNow);
                if($iFree === null || $iFree < $iQuantity) return false;
                if(!$bReserve || $iDuration <= 0) return '';
                $sReservationID = str_replace('-', '', wp_generate_uuid4());
                $oPrepared = $wpdb->prepare(
                    'INSERT INTO %i (timeslot_id, reservation_id, product_id, quantity, user_id, valid_from, valid_to, created, updated)
                    VALUES (%s, %s, %d, %d, %d, %s, %s, %s, %s);',
                    $wpdb->prefix . 'tpfw_timeslot_reservations', $oSlot->id, $sReservationID,
                    $product_id, $iQuantity, get_current_user_id(), $sNow,
                    // The real instant $iDuration seconds from now, as site wall clock like $sNow:
                    // adding to current_time('timestamp') was an hour off across a DST change.
                    wp_date('Y-m-d H:i:s', time() + $iDuration), $sNow, $sNow
                );
                // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- prepared INSERT.
                return $wpdb->query($oPrepared) === false ? false : $sReservationID;
            }, true);
        if(!$bRan || $mReservationID === false)
        {
            throw new \Automattic\WooCommerce\StoreApi\Exceptions\RouteException('tpfw_timeslot_not_reserved', esc_html__('Unable to reserve this timeslot. Please try again.', 'tickets-passes-for-woocommerce'), 409);
        }
        // Canonical database values are the only timeslot dates carried to cart and order.
        $cart_item_data['timeslot_id'] = (string)$oSlot->id;
        $cart_item_data['timeslot_start'] = (string)$oSlot->start;
        $cart_item_data['timeslot_end'] = (string)$oSlot->end;
        $cart_item_data['unique_key'] = $mReservationID !== '' ? $mReservationID : str_replace('-', '', wp_generate_uuid4());
        // Recorded so issuance judges the line by the policy it was bought under, not the current switch.
        $cart_item_data['reservation_required'] = $mReservationID !== '' ? 'yes' : 'no';
        if($mReservationID !== '')
        {
            $cart_item_data['reservation_id'] = $mReservationID;
            // Real Unix time, for elapsed-time checks - see reservation_started().
            $cart_item_data['reservation_started'] = time();
            // Hold length fixed now, so editing the product later cannot shorten a live hold.
            $cart_item_data['reservation_duration'] = $iDuration;
            $this->aUnconfirmedReservationIDs[$mReservationID] = true;
        }
        return $cart_item_data;
    }

    /**
     * WC_Cart only fires this after the line was actually added.
     *
     * @param string $sCartKey      Cart item key of the line just added.
     * @param int    $iProductID    Product id.
     * @param int    $iQuantity     Quantity added.
     * @param int    $iVariationID  Variation id, 0 for a simple product.
     * @param array  $aVariation    Variation attributes.
     * @param array  $aCartItemData Cart item data built by tpfw_timeslot_ticket_add_to_cart_action().
     * @return void
     */
    public function confirm_timeslot_cart_reservation($sCartKey, $iProductID, $iQuantity, $iVariationID, $aVariation, $aCartItemData)
    {
        if(!empty($aCartItemData['reservation_id'])) unset($this->aUnconfirmedReservationIDs[$aCartItemData['reservation_id']]);
    }

    /**
     * Later cart stock checks can still reject after cart-item data was built.
     *
     * Releases every reservation in $aUnconfirmedReservationIDs that never reached
     * confirm_timeslot_cart_reservation() during this request, so an abandoned add-to-cart does
     * not hold the slot.
     *
     * @return void
     */
    public function release_unconfirmed_timeslot_reservations()
    {
        if(!$this->aUnconfirmedReservationIDs) return;
        global $wpdb;
        foreach(array_keys($this->aUnconfirmedReservationIDs) as $sReservationID)
        {
            $wpdb->query($wpdb->prepare(
                'UPDATE %i SET deleted = %s, updated = %s WHERE reservation_id = %s AND deleted IS NULL;',
                $wpdb->prefix . 'tpfw_timeslot_reservations', current_time('mysql'), current_time('mysql'), $sReservationID
            ));
        }
        $this->aUnconfirmedReservationIDs = array();
    }

    /**
     * Shows the chosen timeslot, and the time left on its reservation, as line item meta in the cart.
     *
     * @param array $item_data      Meta rows already queued for display.
     * @param array $cart_item_data The cart item.
     * @return array Item data with the timeslot details appended for timeslot products.
     */
    public function tpfw_display_timeslot_ticket_meta_data($item_data, $cart_item_data) 
    {            
        if(isset($cart_item_data['product_id']))
        {
            $oProduct     = wc_get_product($cart_item_data['product_id']);    
        }
        if(!empty($oProduct) && $oProduct != null && is_a($oProduct, 'TPFW_Product_Timeslot_Ticket'))
        {
            if(isset($cart_item_data['timeslot_id']) && $this->oFunctions->user_can_manage())
            {
                $item_data[] = array(
                    'key'   => __('Admin only - Timeslot ID', 'tickets-passes-for-woocommerce'),
                    'value' => wc_clean($cart_item_data['timeslot_id']),
                );
            }     
            
            if($this->oFunctions->user_can_manage() && isset($cart_item_data['reservation_id']))
            {
                $item_data[] = array(
                    'key'   => __('Admin only - Reservation ID', 'tickets-passes-for-woocommerce'),
                    'value' => wc_clean($cart_item_data['reservation_id']),
                );                            
            }   
            
            if(!empty($cart_item_data['timeslot_start']) && !empty($cart_item_data['timeslot_end']))
            {
                $sDateTimeFormat = $this->oFunctions->get_datetime_format('datetime');
                $item_data[] = array(
                    'key'   => __('Start', 'tickets-passes-for-woocommerce'),
                    'value' => wc_clean(gmdate($sDateTimeFormat, strtotime($cart_item_data['timeslot_start']))),
                );

                $item_data[] = array(
                    'key'   => __('End', 'tickets-passes-for-woocommerce'),
                    'value' => wc_clean(gmdate($sDateTimeFormat, strtotime($cart_item_data['timeslot_end']))),
                );
            }          
            
            if(isset($cart_item_data['reservation_id']) && (isset($cart_item_data['reservation_started']) || isset($cart_item_data['reservation_time'])))
            {
                $_timeslot_ticket_reservation_duration = isset($cart_item_data['reservation_duration']) ? (int)$cart_item_data['reservation_duration'] : (int)get_post_meta($cart_item_data['product_id'], '_tpfw_timeslot_ticket_reservation_duration', true);
                // Floored at zero and shown as "5 mins" rather than a raw (possibly negative) second count.
                $iSecondsLeft = max(0, $this->reservation_started($cart_item_data['reservation_started'] ?? null, $cart_item_data['reservation_time'] ?? 0) + $_timeslot_ticket_reservation_duration - time());
                $item_data[] = array(
                    'key'   => __('Reservation Time Left', 'tickets-passes-for-woocommerce'),
                    'value' => $iSecondsLeft > 0 ? human_time_diff(time(), time() + $iSecondsLeft) : __('Expired', 'tickets-passes-for-woocommerce'),
                );
            }
        }
        return $item_data;        
    }

	/**
	 * Renders the reservation start line meta as a readable date on order screens.
	 *
	 * The stored value stays a raw timestamp, because the expiry sweep does arithmetic on it.
	 * tpfw_reservation_started is real Unix time, shown in the site's timezone; the legacy
	 * tpfw_reservation_time already carried the site offset, so it is shown as stored.
	 *
	 * @param string $display_value Value WooCommerce is about to display.
	 * @param object $meta          The meta object being displayed.
	 * @return string A formatted date for either key, otherwise the incoming value.
	 */
	public function tpfw_format_reservation_time_order_item_meta($sDisplayValue, $oMeta)
	{
		if(!isset($oMeta->key) || empty($oMeta->value)) return $sDisplayValue;
		if($oMeta->key == 'tpfw_reservation_started') return wp_date($this->oFunctions->get_datetime_format('datetime'), (int)$oMeta->value);
		if($oMeta->key != 'tpfw_reservation_time') return $sDisplayValue;
		return gmdate($this->oFunctions->get_datetime_format('datetime'), (int)$oMeta->value);
	}

	/**
	 * When a line's hold began, as real Unix time.
	 *
	 * Untrusted: cart-session or order-line values, cast to int. reservation_started is time().
	 * A cart or line saved before it has only reservation_time, which was
	 * current_time('timestamp') - time() plus the site's UTC offset - so today's offset is taken
	 * back off: such a hold neither expires at once nor lasts for ever, and is off by an hour
	 * only if a DST change fell inside it, as every hold used to be.
	 *
	 * @param mixed $mStarted reservation_started / tpfw_reservation_started, when present.
	 * @param mixed $mLegacy  reservation_time / tpfw_reservation_time, the fallback.
	 * @return int
	 */
	private function reservation_started($mStarted, $mLegacy)
	{
		if(is_numeric($mStarted)) return (int)$mStarted;
		return (int)(is_numeric($mLegacy) ? $mLegacy : 0) - (current_time('timestamp') - time());
	}



	/**
	 * Copies the chosen timeslot and reservation from the cart item onto the order line item.
	 *
	 * This is what survives into the order, and what create_timeslot_ticket() later reads to decide
	 * which slot the ticket belongs to.
	 *
	 * @param WC_Order_Item_Product $item          Order line being built.
	 * @param string                $cart_item_key Cart item key.
	 * @param array                 $values        Cart item data.
	 * @param WC_Order              $order         Order being created.
	 * @return void
	 */
	public function tpfw_add_timeslot_ticket_meta_to_order_line($item, $cart_item_key, $values, $order) 
	{
        $oProduct     = wc_get_product($item->get_product_id());        
        if(is_a($oProduct, 'TPFW_Product_Timeslot_Ticket'))
        {
            if(!empty($values['timeslot_id']) && isset($values['timeslot_id']) && $values['timeslot_id'] != "") 
			{
                $item->update_meta_data('tpfw_timeslot_id', sanitize_text_field($values['timeslot_id']));                
			}
            
            if(!empty($values['timeslot_start']) && isset($values['timeslot_start']) && $values['timeslot_start'] != "") 
			{
				$item->update_meta_data('tpfw_timeslot_start', sanitize_text_field($values['timeslot_start']));                
			}
            
            if(!empty($values['timeslot_end']) && isset($values['timeslot_end']) && $values['timeslot_end'] != "") 
			{
				$item->update_meta_data('tpfw_timeslot_end', sanitize_text_field($values['timeslot_end']));                
			}
            
            if(!empty($values['reservation_id']) && isset($values['reservation_id']) && $values['reservation_id'] != "") 
			{
				$item->update_meta_data('tpfw_reservation_id', sanitize_text_field($values['reservation_id']));                
			}

            if(isset($values['reservation_duration']))
			{
				$item->update_meta_data('tpfw_reservation_duration', (int)$values['reservation_duration']);
			}

            if(isset($values['reservation_required']))
			{
				$item->update_meta_data('tpfw_reservation_required', $values['reservation_required'] === 'yes' ? 'yes' : 'no');
			}

            // Always written as real Unix time; a cart from before carries the legacy key.
            if(!empty($values['reservation_started']) || !empty($values['reservation_time']))
			{
				$item->update_meta_data('tpfw_reservation_started', $this->reservation_started($values['reservation_started'] ?? null, $values['reservation_time'] ?? 0));
			}
        }                
    }

        /**
     * Creates this type's rows for one order line - see TPFW_Product_Type::order_completed().
     *
     * @param int           $iOrderID    Order id.
     * @param int           $iCustomerID Purchasing customer's user id.
     * @param WC_Order_Item $oOrderItem  Line item being processed.
     * @return array{sMessage:string,bStatus:bool}
     */
    protected function create_entry($iOrderID, $iCustomerID, $oOrderItem)
    {
        return $this->create_timeslot_ticket($iOrderID, $iCustomerID, $oOrderItem);
    }

        /**
     * Soft deletes this type's rows for one order line - see TPFW_Product_Type::order_cancelled().
     *
     * @param int           $iOrderID    Order id.
     * @param int           $iCustomerID Purchasing customer's user id.
     * @param WC_Order_Item $oOrderItem  Line item being processed.
     * @return array{sMessage:string,bStatus:bool}
     */
    protected function cancel_entry($iOrderID, $iCustomerID, $oOrderItem)
    {
        return $this->cancel_timeslot_ticket($iOrderID, $iCustomerID, $oOrderItem);
    }

    /**
     * Renders the timeslot picker above the add-to-cart button on a timeslot product page.
     *
     * @return void
     */
    public function tpfw_timeslot_ticket_product_html()
    {
        global $post;
        // $post is null on a shortcode-rendered add-to-cart form outside a singular product
        // view, which made ->ID a fatal - the same is_product() guard the other product types use.
        if(!is_product() || !is_singular('product') || empty($post)) return;
        $oProduct = wc_get_product($post->ID);
        if(!empty($oProduct) && is_a($oProduct, 'TPFW_Product_Timeslot_Ticket'))
        {
            ?>
                <input type="text" style="display:none;" value="" name="timeslot-id" class="input-single-product-timeslot-id">
                <input type="text" style="display:none;" value="" name="timeslot-start" class="input-single-product-timeslot-start">
                <input type="text" style="display:none;" value="" name="timeslot-end" class="input-single-product-timeslot-end">                
            <?php
        }
    }

    /**
     * AJAX: checks a timeslot ticket in from the admin dashboard or the customer's My Account page.
     *
     * Either the current user manages the plugin, or the ticket belongs to them - anything else is
     * rejected. A refusal from the shared check-in helper (cooldown, max uses, lock contention) is
     * reported back as a failure rather than being swallowed. Returns the refreshed status pill and
     * usage counter so the calling table row can be updated without a reload.
     *
     * @return void Sends a JSON envelope through wp_send_json_success()/wp_send_json_error() and exits.
     */
    public function ajax_checkin_timeslot_callback()
    {
        // Shared with the other product types - see TPFW_Product_Type::ajax_checkin_callback().
        $this->ajax_checkin_callback();
    }

	/**
	 * AJAX: renders a throwaway QR image so an admin can preview colour/logo changes before saving.
	 *
	 * Admin only. The image is written to the preview upload directory keyed by product id, so
	 * repeated previews overwrite rather than accumulate.
	 *
	 * @return void Sends a JSON envelope through wp_send_json_success()/wp_send_json_error() and exits.
	 */
	public function ajax_settings_preview_timeslot_qr_callback()
	{
		$this->oFunctions->render_qr_preview('timeslot');
	}

    /**
     * AJAX: cancels one timeslot and every ticket issued against it.
     *
     * Admin only. Both the slot and its tickets are soft deleted, so the history stays reportable.
     * With new_row the id is one the product screen gave a row it has not seen saved: Preview may
     * have saved it, so it is cancelled the same way, and having nothing to cancel is a success.
     *
     * @return void Sends a JSON envelope through wp_send_json_success()/wp_send_json_error() and exits.
     */
    public function ajax_delete_timeslot_callback()
    {
        $response = array();
        // The JS already posts sParam.security - without this the endpoint was CSRF-able.
        check_ajax_referer('tpfw_ajax_delete_timeslot', 'security');
        if(!$this->oFunctions->user_can_manage())
        {
            $response['sMessage'] = __('Current user does not have admin privileges', 'tickets-passes-for-woocommerce');
            wp_send_json_error($response);
        }

        // Untrusted: new_row. It only turns "nothing to cancel" into a success, never skips a check.
        $bNewRow = !empty($_POST['new_row']);
        // phpcs:ignore WordPress.Security.ValidatedSanitizedInput -- only matched against the exact id format.
        if(!isset($_POST['timeslot_id']) || empty($_POST['timeslot_id']) || ($bNewRow && !self::is_new_row_id(wp_unslash($_POST['timeslot_id']))))
        {
            $response['sMessage'] = __('Missing timeslot parameter', 'tickets-passes-for-woocommerce');            
            wp_send_json_error($response);
        }
        $sTimeslotID        = sanitize_text_field(wp_unslash($_POST['timeslot_id'] ?? ''));

        global $wpdb;
        $sCurrentDatetime           = current_time('mysql');
        $sTimeslotTableName         = $wpdb->prefix . "tpfw_timeslots";
        $sTimeslotTicketTableName   = $wpdb->prefix . "tpfw_timeslot_tickets";

        // Under the slot's tpfw_timeslot_<id> lock, the one checkout, issuance and reservations
        // take, so a sale in flight either lands before the ticket read below (and is cancelled
        // with the rest) or runs after the slot is gone. A held lock refuses (busy); a host with no
        // named locks proceeds unserialised, like the check-in paths, so the admin can still cancel.
        // The body returns an error message or '' and the JSON is sent after the lock is off:
        // wp_send_json_*() exits, and an exit inside the body would skip the lock's release.
        // Untrusted: timeslot_id from POST, sanitized above; it reaches SQL and the lock name
        // only through prepare(). Each ticket's order line is updated after the lock is off -
        // see finish_ticket_cancels().
        $aCancelled = array();
        list($bRan, $sError) = $this->oFunctions->with_named_lock($wpdb, 'tpfw_timeslot_' . $sTimeslotID, function() use ($wpdb, $sTimeslotID, $bNewRow, $sTimeslotTableName, $sTimeslotTicketTableName, $sCurrentDatetime, &$aCancelled)
        {
            $oActiveSlot = $wpdb->get_row($wpdb->prepare(
                'SELECT id FROM %i WHERE id = %s AND deleted IS NULL', $sTimeslotTableName, $sTimeslotID
            ));
            if(!$oActiveSlot)
            {
                $bAnswered = $wpdb->last_error === '';
                // A cancel that died in finish_ticket_cancels() (fatal, timeout) left the slot soft
                // deleted and some ids on their lines: hand its cancelled tickets to that pass again,
                // whose line step is idempotent. A failed read only skips this.
                $aDeletedIDs = $wpdb->get_col($wpdb->prepare(
                    'SELECT nano_id FROM %i WHERE timeslot_id = %s AND deleted IS NOT NULL', $sTimeslotTicketTableName, $sTimeslotID
                ));
                if($wpdb->last_error === '') $aCancelled = (array) $aDeletedIDs;
                if($bNewRow && $bAnswered && $wpdb->last_error === '') return '';
                return __('Timeslot is missing or already cancelled.', 'tickets-passes-for-woocommerce');
            }

            $sFetchTimeslotsTicketSQL   = $wpdb->prepare('	SELECT * FROM %i
                                                            WHERE timeslot_id=%s', $sTimeslotTicketTableName, $sTimeslotID);
            // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- $sFetchTimeslotsTicketSQL is the return value of $wpdb->prepare() above.
            $aTimeslotTicketResult      = $wpdb->get_results($sFetchTimeslotsTicketSQL);
            // get_results() answers an error with [], never false, and wpdb clears last_error at
            // the start of each query, so a non-empty one is this read's.
            if(!is_array($aTimeslotTicketResult) || $wpdb->last_error !== '') return __('Timeslot tickets could not be loaded.', 'tickets-passes-for-woocommerce');
            $aFailedTicketIDs = array();
            if(!empty($aTimeslotTicketResult))
            {
                foreach($aTimeslotTicketResult as $iTimeslotTicketKey => $oTimeslotTicket)
                {
                    $aResult = $this->oFunctions->cancel_timeslot_ticket($oTimeslotTicket->nano_id, false);
                    if(empty($aResult['bSuccess'])) $aFailedTicketIDs[] = $oTimeslotTicket->nano_id;
                    else $aCancelled[] = $oTimeslotTicket->nano_id;
                }
            }
            /* translators: %s: comma-separated ticket ids. */
            if($aFailedTicketIDs) return sprintf(__('These connected tickets could not be cancelled: %s. The other tickets on this timeslot are cancelled; the timeslot stays active; retry.', 'tickets-passes-for-woocommerce'), implode(', ', $aFailedTicketIDs));
            $sDeleteTimeslotsSQL        = $wpdb->prepare('	UPDATE %i
                                                            SET   deleted        = %s, updated = %s
                                                            WHERE deleted IS NULL AND id=%s', $sTimeslotTableName, $sCurrentDatetime, $sCurrentDatetime, $sTimeslotID);
            // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- $sDeleteTimeslotsSQL is the return value of $wpdb->prepare() above.
            if($wpdb->query($sDeleteTimeslotsSQL) !== 1) return __('Timeslot could not be cancelled. Refresh and retry.', 'tickets-passes-for-woocommerce');
            return '';
        }, false);
        if(!$bRan) wp_send_json_error(array('sMessage' => __('This timeslot is busy with a sale; retry in a moment.', 'tickets-passes-for-woocommerce')));
        $sError = $this->finish_ticket_cancels($aCancelled, $sError);
        if($sError !== '') wp_send_json_error(array('sMessage' => $sError));

        $response['sMessage']   = __('Timeslot and connected tickets cancelled', 'tickets-passes-for-woocommerce');
        wp_send_json_success($response);
    }

    /**
     * AJAX: cancels a recurring series, every slot it generated that has not started and every
     * ticket on those slots. Slots already started or past are left as history.
     *
     * Admin only. new_row works as in ajax_delete_timeslot_callback().
     *
     * @return void Sends a JSON envelope through wp_send_json_success()/wp_send_json_error() and exits.
     */
    public function ajax_delete_recurring_timeslot_children_callback()
    {
        $response = array();
        // The JS already posts sParam.security - without this the endpoint was CSRF-able.
        check_ajax_referer('tpfw_ajax_delete_recurring_timeslot_children', 'security');
        if(!$this->oFunctions->user_can_manage())
        {
            $response['sMessage'] = __('Current user does not have admin privileges', 'tickets-passes-for-woocommerce');
            wp_send_json_error($response);
        }

        // Untrusted: new_row, as in ajax_delete_timeslot_callback().
        $bNewRow = !empty($_POST['new_row']);
        // phpcs:ignore WordPress.Security.ValidatedSanitizedInput -- only matched against the exact id format.
        if(!isset($_POST['recurring_timeslot_id']) || empty($_POST['recurring_timeslot_id']) || ($bNewRow && !self::is_new_row_id(wp_unslash($_POST['recurring_timeslot_id']))))
        {
            $response['sMessage'] = __('Missing timeslot parameter', 'tickets-passes-for-woocommerce');
            wp_send_json_error($response);
        }
        $sRecurringTimeslotID        = sanitize_text_field(wp_unslash($_POST['recurring_timeslot_id'] ?? ''));

        global $wpdb;
        $sCurrentDatetime               = current_time('mysql');
        $sTimeslotTableName             = $wpdb->prefix . 'tpfw_timeslots';
        $sTimeslotTicketTableName       = $wpdb->prefix . "tpfw_timeslot_tickets";
        $sRecurringTimeslotsTableName   = $wpdb->prefix . 'tpfw_timeslots_recurring';

        // Under the series' tpfw_recurring_<id> lock, the one create_recurring_timeslots() fills
        // the series under and re-checks the rule inside, so no cron or Force-create run can add
        // a live slot while the series is being cancelled or after it is. Each slot is cancelled
        // under its own tpfw_timeslot_<id> lock, as ajax_delete_timeslot_callback() does, so a sale
        // in flight lands before that slot's ticket read (and is cancelled) or finds the slot gone.
        // Order recurring -> slot -> check-in, the generator's order. A held lock refuses (busy); a
        // host with no named locks proceeds unserialised, so the admin can still cancel. A slot
        // whose tickets could not all be cancelled stays on sale, and so does the series, so a
        // retry finds both. The body returns an error message or '' and the JSON is sent after the
        // locks are off: wp_send_json_*() exits, which would skip their release.
        // Untrusted: recurring_timeslot_id from POST, sanitized above; it and the slot ids read
        // back reach SQL and the lock names only through prepare(). Each ticket's order line is
        // updated after the locks are off - see finish_ticket_cancels().
        $aCancelled = array();
        list($bRan, $sError) = $this->oFunctions->with_named_lock($wpdb, 'tpfw_recurring_' . $sRecurringTimeslotID, function() use ($wpdb, $sRecurringTimeslotID, $bNewRow, $sTimeslotTableName, $sTimeslotTicketTableName, $sRecurringTimeslotsTableName, $sCurrentDatetime, &$aCancelled)
        {
            $oActiveRule = $wpdb->get_row($wpdb->prepare(
                'SELECT id FROM %i WHERE id = %s AND deleted IS NULL', $sRecurringTimeslotsTableName, $sRecurringTimeslotID
            ));
            if(!$oActiveRule)
            {
                $bAnswered = $wpdb->last_error === '';
                // As in ajax_delete_timeslot_callback(): a cancel that died in finish_ticket_cancels()
                // left the rule soft deleted, so re-run that pass over the cancelled tickets of the
                // series' cancelled slots. A failed read only skips this.
                $aDeletedIDs = $wpdb->get_col($wpdb->prepare(
                    'SELECT t.nano_id FROM %i t INNER JOIN %i s ON s.id = t.timeslot_id
                     WHERE s.timeslot_recurring_id_fk = %s AND s.deleted IS NOT NULL AND t.deleted IS NOT NULL',
                    $sTimeslotTicketTableName, $sTimeslotTableName, $sRecurringTimeslotID
                ));
                if($wpdb->last_error === '') $aCancelled = (array) $aDeletedIDs;
                if($bNewRow && $bAnswered && $wpdb->last_error === '') return '';
                return __('Recurring rule is missing or already cancelled.', 'tickets-passes-for-woocommerce');
            }

            // Only live slots that have not started: past slots and their tickets stay as history
            // (used tickets, check-in stats, analytics).
            $sFetchRecTimeslotsSQL = $wpdb->prepare('	SELECT * FROM %i
                                                        WHERE timeslot_recurring_id_fk=%s AND deleted IS NULL AND start >= %s', $sTimeslotTableName, $sRecurringTimeslotID, $sCurrentDatetime);
            // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- $sFetchRecTimeslotsSQL is the return value of $wpdb->prepare() above.
            $aFetchRecTimeslotsResult = $wpdb->get_results($sFetchRecTimeslotsSQL);
            // [] on a DB error, never false - see ajax_delete_timeslot_callback().
            if(!is_array($aFetchRecTimeslotsResult) || $wpdb->last_error !== '') return __('Recurring slots could not be loaded.', 'tickets-passes-for-woocommerce');
            $aFailedTicketIDs = array();

            foreach((array)$aFetchRecTimeslotsResult as $oFetchRecTimeslots)
            {
                // Returns the ids of tickets that could not be cancelled, or an error message.
                list($bSlotRan, $mSlot) = $this->oFunctions->with_named_lock($wpdb, 'tpfw_timeslot_' . $oFetchRecTimeslots->id, function() use ($wpdb, $oFetchRecTimeslots, $sTimeslotTableName, $sTimeslotTicketTableName, $sCurrentDatetime, &$aCancelled)
                {
                    $sFetchTimeslotsTicketSQL   = $wpdb->prepare('	SELECT * FROM %i
                                                                    WHERE timeslot_id=%s', $sTimeslotTicketTableName, $oFetchRecTimeslots->id);
                    // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- $sFetchTimeslotsTicketSQL is the return value of $wpdb->prepare() above.
                    $aTimeslotTicketResult      = $wpdb->get_results($sFetchTimeslotsTicketSQL);
                    if(!is_array($aTimeslotTicketResult) || $wpdb->last_error !== '') return __('Connected tickets could not be loaded.', 'tickets-passes-for-woocommerce');
                    $aFailed = array();
                    foreach((array)$aTimeslotTicketResult as $oTimeslotTicket)
                    {
                        $aResult = $this->oFunctions->cancel_timeslot_ticket($oTimeslotTicket->nano_id, false);
                        if(empty($aResult['bSuccess'])) $aFailed[] = $oTimeslotTicket->nano_id;
                        else $aCancelled[] = $oTimeslotTicket->nano_id;
                    }
                    if($aFailed) return $aFailed;
                    $sDeleteTimeslotSQL = $wpdb->prepare('	UPDATE %i
                                                            SET   deleted        = %s, updated = %s
                                                            WHERE deleted IS NULL AND id=%s', $sTimeslotTableName, $sCurrentDatetime, $sCurrentDatetime, $oFetchRecTimeslots->id);
                    // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- $sDeleteTimeslotSQL is the return value of $wpdb->prepare() above.
                    if($wpdb->query($sDeleteTimeslotSQL) === false) return __('Recurring slots could not be cancelled. Retry.', 'tickets-passes-for-woocommerce');
                    return array();
                }, false);
                if(!$bSlotRan) return __('A timeslot in this series is busy with a sale; retry in a moment.', 'tickets-passes-for-woocommerce');
                if(is_string($mSlot)) return $mSlot;
                $aFailedTicketIDs = array_merge($aFailedTicketIDs, $mSlot);
            }
            /* translators: %s: comma-separated ticket ids. */
            if($aFailedTicketIDs) return sprintf(__('These connected tickets could not be cancelled: %s. Their timeslots and the series stay active; retry.', 'tickets-passes-for-woocommerce'), implode(', ', $aFailedTicketIDs));

            $sDeleteRecTimeslotsSQL = $wpdb->prepare('	UPDATE %i
                                                        SET   deleted        = %s, updated = %s
                                                        WHERE deleted IS NULL AND id=%s', $sRecurringTimeslotsTableName, $sCurrentDatetime, $sCurrentDatetime, $sRecurringTimeslotID);
            // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- $sDeleteRecTimeslotsSQL is the return value of $wpdb->prepare() above.
            if($wpdb->query($sDeleteRecTimeslotsSQL) !== 1) return __('Recurring rule could not be cancelled. Refresh and retry.', 'tickets-passes-for-woocommerce');
            return '';
        }, false);
        if(!$bRan) wp_send_json_error(array('sMessage' => __('This series is busy; retry in a moment.', 'tickets-passes-for-woocommerce')));
        $sError = $this->finish_ticket_cancels($aCancelled, $sError);
        if($sError !== '') wp_send_json_error(array('sMessage' => $sError));

        $response['sMessage']   = __('Recurring Timeslot cancelled, with its timeslots that have not started and their tickets', 'tickets-passes-for-woocommerce');
        wp_send_json_success($response);
    }

    /**
     * Second pass of a slot or series cancel: takes each cancelled ticket's id off its order line.
     *
     * The line rewrite takes tpfw_issue_<line>, and issuance takes that lock before the slot's
     * tpfw_timeslot_<slot> one, so doing it under the slot lock would invert the order and let a
     * cancel and an issuance wait on each other. It runs here, after every slot lock is released;
     * cancel_timeslot_ticket() on a row the first pass already deleted does only the line step.
     * Runs even when the first pass reported an error, so the tickets it did cancel still leave
     * their lines. Untrusted: nothing from the request - the ids were read from the ticket table.
     *
     * @param array  $aNanoIDs Ids the first pass cancelled.
     * @param string $sError   The first pass's error message, or ''.
     * @return string That message, with any tickets whose line could not be updated appended, or ''.
     */
    private function finish_ticket_cancels($aNanoIDs, $sError)
    {
        $aFailed = array();
        foreach($aNanoIDs as $sNanoID)
        {
            $aResult = $this->oFunctions->cancel_timeslot_ticket($sNanoID);
            if(empty($aResult['bSuccess'])) $aFailed[] = $sNanoID;
        }
        if(!$aFailed) return $sError;
        /* translators: %s: comma-separated ticket ids. */
        return trim($sError . ' ' . sprintf(__('These tickets are cancelled but still listed on their order lines: %s. Cancel them again on the Timeslot Tickets screen.', 'tickets-passes-for-woocommerce'), implode(', ', $aFailed)));
    }

    /**
     * AJAX: generates a recurring series' slots immediately instead of waiting for the cron run.
     *
     * Admin only. Slot creation is idempotent, so running it early cannot duplicate anything.
     *
     * @return void Sends a JSON envelope through wp_send_json_success()/wp_send_json_error() and exits.
     */
    public function ajax_force_recurring_timeslot_children_callback()
    {
        $response = array();
        // The JS already posts sParam.security - without this the endpoint was CSRF-able.
        check_ajax_referer('tpfw_ajax_force_recurring_timeslot_children', 'security');
        if(!$this->oFunctions->user_can_manage())
        {
            $response['sMessage'] = __('Current user does not have admin privileges', 'tickets-passes-for-woocommerce');
            wp_send_json_error($response);
        }

        if(!isset($_POST['recurring_timeslot_id']) || empty($_POST['recurring_timeslot_id']))
        {
            $response['sMessage'] = __('Missing timeslot parameter', 'tickets-passes-for-woocommerce');            
            wp_send_json_error($response);
        }
        $sReccuringTimeslotID = sanitize_text_field(wp_unslash($_POST['recurring_timeslot_id'] ?? ''));

        // Untrusted: the posted id. It is only ever bound through prepare(), and a rule that is
        // missing or cancelled is reported as such instead of "created" over nothing.
        global $wpdb;
        $oActiveRule = $wpdb->get_row($wpdb->prepare(
            'SELECT id FROM %i WHERE id = %s AND deleted IS NULL', $wpdb->prefix . 'tpfw_timeslots_recurring', $sReccuringTimeslotID
        ));
        if(!$oActiveRule) wp_send_json_error(array('sMessage' => __('Recurring rule is missing or already cancelled.', 'tickets-passes-for-woocommerce')));

        $mCreated = $this->oFunctions->create_recurring_timeslots($sReccuringTimeslotID);
        if($mCreated === false) wp_send_json_error(array('sMessage' => __('Some recurring timeslots could not be created or updated to match the rule. Retry; if it keeps failing, check the PHP error log.', 'tickets-passes-for-woocommerce')));

        /* translators: %d: number of timeslots created. */
        $response['sMessage']     = sprintf(_n('%d timeslot created', '%d timeslots created', $mCreated, 'tickets-passes-for-woocommerce'), $mCreated);
        wp_send_json_success($response);
    }

    /**
     * AJAX: returns the rendered rows for the slots a recurring series has generated.
     *
     * Admin only. Used by the "Show Timeslots" button on the settings panel, so the series' children
     * are only fetched when an admin actually asks to see them.
     *
     * @return void Sends a JSON envelope through wp_send_json_success()/wp_send_json_error() and exits.
     */
    public function ajax_get_recurring_timeslot_children_callback()
    {
        $response = array();
        // The JS already posts sParam.security - without this the endpoint was CSRF-able.
        check_ajax_referer('tpfw_ajax_get_recurring_timeslot_children', 'security');
        if(!$this->oFunctions->user_can_manage())
        {
            $response['sMessage'] = __('Current user does not have admin privileges', 'tickets-passes-for-woocommerce');
            wp_send_json_error($response);
        }

        if(!isset($_POST['recurring_timeslot_id']) || empty($_POST['recurring_timeslot_id']))
        {
            $response['sMessage'] = __('Missing timeslot parameter', 'tickets-passes-for-woocommerce');            
            wp_send_json_error($response);
        }
        $sReccuringTimeslotID = sanitize_text_field(wp_unslash($_POST['recurring_timeslot_id'] ?? ''));
        
        global $wpdb;
        $sTimeslotTableName           = $wpdb->prefix . "tpfw_timeslots";
        $sRecurringChildTimeslotsSQL  = $wpdb->prepare('	SELECT * FROM %i				
                                                            WHERE deleted IS NULL AND timeslot_recurring_id_fk = %s
                                                            ORDER BY start ASC', $sTimeslotTableName, 
                                                        $sReccuringTimeslotID
        );       
        // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- $sRecurringChildTimeslotsSQL is the return value of $wpdb->prepare() above.
        $sRecurringChildTimeslotsResult = $wpdb->get_results($sRecurringChildTimeslotsSQL);
        
        ob_start();
            echo '<div class="tpfw-recurring-timeslot-children-wrapper">';        
            if(!empty($sRecurringChildTimeslotsResult))
            {
                // One grouped count for the whole series rather than one query per child row.
                $aChildIds   = wp_list_pluck($sRecurringChildTimeslotsResult, 'id');
                $aUsedCounts = array();
                if(!empty($aChildIds))
                {
                    // The children are selected by the same series/deleted test as above, as a
                    // subquery, so the SQL is one literal.
                    $sChildUsedPrepared    = $wpdb->prepare(
                        'SELECT timeslot_id, COUNT(*) as used_count FROM %i WHERE deleted is NULL AND timeslot_id IN (SELECT id FROM %i WHERE deleted IS NULL AND timeslot_recurring_id_fk = %s) GROUP BY timeslot_id;',
                        $wpdb->prefix . 'tpfw_timeslot_tickets', $sTimeslotTableName, $sReccuringTimeslotID
                    );
                    // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- $sChildUsedPrepared is the return value of $wpdb->prepare() above.
                    $aUsedCounts = wp_list_pluck($wpdb->get_results($sChildUsedPrepared), 'used_count', 'timeslot_id');

                    // Caption over the occurrences, so an open rule reads as rule-then-output.
                    echo '<div class="tpfw-recurring-timeslot-children-head">' . esc_html__('Generated timeslots', 'tickets-passes-for-woocommerce') . '</div>';
                }

                foreach($sRecurringChildTimeslotsResult as $iRecurringChildKey => $oRecurringChild)
                {
                    $this->render_timeslot_row(array
                    (
                        'index'        => (int)$iRecurringChildKey + 1,
                        'id'           => $oRecurringChild->id,
                        'start'        => $oRecurringChild->start,
                        'end'          => $oRecurringChild->end,
                        'qty'          => (int)$oRecurringChild->available_slots,
                        'used'         => isset($aUsedCounts[$oRecurringChild->id]) ? (int)$aUsedCounts[$oRecurringChild->id] : 0,
                        'recurring_id' => $sReccuringTimeslotID,
                        'parent_id'    => $sReccuringTimeslotID,
                        'classes'      => 'tpfw-timeslot-row tpfw-recurring-timeslot-row-child',
                    ));
                }
            }
            else
            {
                 ?>
                 <div class="tpfw-recurring-timeslot-children-text">
                    <?php echo '<h2><strong>'.esc_html__('No Timeslots Found', 'tickets-passes-for-woocommerce') . '</strong></h2>'; ?>
                    <?php echo '<p style="margin-left: 4px;">'.esc_html__('This recurring timeslot have no connected timeslots yet.', 'tickets-passes-for-woocommerce') . '</p>'; ?>
                    <?php echo '<p style="margin-left: 4px;">'.esc_html__('Timeslots are automaticly created/updated every hour, if the recurring timeslot have valid settings. You can wait for the next time timeslots are created/updated, or you can force timeslot creation by pressing the "Force Create" button next to the timeslot.', 'tickets-passes-for-woocommerce') . '</p>'; ?>
                </div>
                 <?php
            }
                ?>
                <input data-attr-reccuring-parent-id="<?php echo esc_attr($sReccuringTimeslotID); ?>" type="button" class="tpfw-timeslot-action-manual-add-timeslot-tickets" value="<?php echo esc_attr__('+ Add Manual Timeslot', 'tickets-passes-for-woocommerce'); ?>">
                
                <?php    
            echo '</div>';
        $sHTMLContent = ob_get_clean();

        $response['sMessage']     = __('timeslot children fetched', 'tickets-passes-for-woocommerce');
        $response['sHTMLContent'] = $sHTMLContent;
        wp_send_json_success($response);
    }
}

    // Declared at file scope, outside TPFW_Timeslot_Ticket_WC_Product: WooCommerce instantiates
    // this by name from the woocommerce_product_class filter, so it has to exist even when the
    // admin class above is never constructed. The class_exists() guard keeps a double include
    // harmless.
    if(!class_exists('TPFW_Product_Timeslot_Ticket'))
    {
        /**
         * WooCommerce product class backing the 'tpfw-timeslot-ticket' product type.
         *
         * Behaviourally a simple product - all the timeslot logic lives in
         * TPFW_Timeslot_Ticket_WC_Product and in the {prefix}timeslot* tables, so only the type
         * slug and shipping need overriding here.
         */
        class TPFW_Product_Timeslot_Ticket extends WC_Product
        {
            /**
             * @return string The WooCommerce product type slug.
             */
            public function get_type()
            {
                return 'tpfw-timeslot-ticket';
            }

            /**
             * Nothing is shipped: the code is sent by email. WC_Product::needs_shipping() follows from
             * this. Untrusted: nothing - the stored value is ignored.
             *
             * @return bool
             */
            public function is_virtual()
            {
                return true;
            }
        }
    }
