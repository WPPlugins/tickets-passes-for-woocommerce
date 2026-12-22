<?php
defined('ABSPATH') or die('No script kiddies please!');

/**
 * The "Ticket" WooCommerce product type.
 *
 * Owns everything specific to single-use (or limited-use) tickets: the product type
 * registration, the two admin panels on the product editor, the QR code artwork, issuing and
 * revoking tickets as the order status changes, and the AJAX check-in endpoint shared by the
 * admin dashboard and My Account.
 *
 * Ticket rows live in {prefix}tickets and their check-ins in {prefix}tickets_stats; both are
 * soft deleted (a non-null `deleted` timestamp) rather than removed, so cancelling and
 * reinstating an order keeps the customer's original QR codes working.
 */
require_once dirname(__FILE__) . '/../product-type/class--product-type.php';

class TPFW_Ticket_WC_Product extends TPFW_Product_Type
{
	protected $sType         = 'ticket';
	protected $sTable        = 'tpfw_tickets';
	protected $sStatsTable   = 'tpfw_tickets_stats';
	protected $sMetaPrefix   = '_tpfw_ticket_';
	protected $sProductClass = 'TPFW_Product_Ticket';
	protected $sLineIDMetaPrefix = 'tpfw_ticket_id_';
	protected $sEnableKey    = 'bEnableTicketProduct';

	/**
	 * Registers every WordPress/WooCommerce hook this class owns.
	 *
	 * Called once from the constructor; nothing else in the class registers hooks, so this
	 * is the single place to look for what the Ticket product type reacts to.
	 *
	 * @return void
	 */
	protected function load_settings_dependencies()
	{
		add_action('admin_enqueue_scripts',                         array($this, 'enqueue_script_admin'));

		add_filter('woocommerce_get_item_data',                     array($this, 'tpfw_cart_display_ticket_meta_data'),                 10, 2);

		// Product type registration and the admin product-data UI.
		add_filter('product_type_selector',                         array($this, 'tpfw_add_ticket_tpfw_product_type'));
		add_filter('woocommerce_product_class',                     array($this, 'tpfw_woocommerce_ticket_product_class'),   10, 3);
		// Priority 9999 so the show_if_/hide_if_ classes are appended after every other
		// extension has finished adding its own tabs.
		add_filter('woocommerce_product_data_tabs',                 array($this, 'tpfw_woocommerce_ticket_data_tabs'), 9999);
		add_filter('woocommerce_product_data_tabs',                 array($this, 'tpfw_ticket_product_tab'));
		add_action('woocommerce_tpfw-ticket_add_to_cart',                array($this, 'tpfw_ticket_add_to_cart_html'));
		add_action('woocommerce_before_add_to_cart_button',              array($this, 'tpfw_ticket_product_html'));

		// Cart and order line: validate the customer-chosen start date, carry it along, store it.
		add_filter('woocommerce_add_to_cart_validation',                 array($this, 'tpfw_ticket_add_to_cart_validation'),      10, 3);
		add_filter('woocommerce_add_cart_item_data',                     array($this, 'tpfw_ticket_add_to_cart_action'),          10, 4);
		add_action('woocommerce_checkout_create_order_line_item',        array($this, 'tpfw_add_ticket_meta_to_order_line'),      10, 4);
		// Re-checked at checkout too, so a date or sales window that has passed since add-to-cart is not paid for.
		add_action('woocommerce_check_cart_items',                       array($this, 'tpfw_revalidate_ticket_cart_items'));
		add_action('woocommerce_product_data_panels',               array($this, 'tpfw_wc_ticket_settings_tab_content'));
		add_action('woocommerce_product_data_panels',               array($this, 'tpfw_wc_ticket_qr_tab_content'));
		add_action('woocommerce_process_product_meta_tpfw-ticket',       array($this, 'tpfw_wc_ticket_settings_tab_save'));
		add_action('woocommerce_process_product_meta_tpfw-ticket',       array($this, 'tpfw_wc_ticket_qr_tab_save'));

		add_action('wp_ajax_tpfw_ajax_settings_preview_ticket_qr',       array($this, 'ajax_settings_preview_ticket_qr_callback'));
		add_action('wp_ajax_tpfw_ajax_checkin_ticket',                   array($this, 'ajax_checkin_ticket_callback'));
	}


    /**
     * Loads the product-edit assets, but only on the WooCommerce product editor.
     *
     * The screen check keeps the QR uploader and colour pickers off every other admin page.
     * TPFW_VERSION is used as the version so a release busts the browser cache.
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
            $aParams = array
            (
                'aNonces'                  => $this->oFunctions->get_ajax_nonces(array('ajax_settings_preview_ticket_qr')),
                'aTranslations'             => array
                (
                    'sInsertQRLogo'   => __('Upload/Insert Logo', 'tickets-passes-for-woocommerce'),
                    'sUseSelected'    => __('Use Selected', 'tickets-passes-for-woocommerce'),
                    // A failed render used to leave the previous preview image on screen, so the
                    // shop owner would go on tweaking colours against a stale QR code.
                    'sPreviewFailed'  => __('The preview could not be generated. Please try again.', 'tickets-passes-for-woocommerce'),
                ),
            );

            wp_register_script($this->sPrefix.'ticket-wc-product', plugins_url('', __FILE__).'/js/ticket-wc-product.js', array('jquery', $this->sPrefix.'functions-admin'), TPFW_VERSION, true);
	        wp_enqueue_script($this->sPrefix.'ticket-wc-product');
	        wp_localize_script($this->sPrefix.'ticket-wc-product', 'tpfwParamsTicketWcProduct', $aParams);

            // Shared QR-tab stylesheet (also used by Timeslot Ticket/Pass) - enqueued here too since
            // the Pass class (which otherwise owns this file) may not be loaded if that product type is disabled.
            wp_enqueue_style($this->sPrefix.'pass.module', plugins_url('../pass-wc-product/css/pass.module.css', __FILE__), array(), TPFW_VERSION);
        }
    }

    /**
     * Adds "Ticket Product" to the product type dropdown in the product data box.
     *
     * Left out while tickets are switched off, unless the product being edited already is one.
     *
     * @param array $types Existing product types, keyed by slug.
     * @return array Types with 'tpfw-ticket' added.
     */
    public function tpfw_add_ticket_tpfw_product_type($types)
    {
        if(!$this->offers_product_type()) return $types;
        $types[ 'tpfw-ticket' ]     = __('Ticket Product', 'tickets-passes-for-woocommerce');
        return $types;
    }
    

    /**
     * Maps the 'tpfw-ticket' product type onto the TPFW_Product_Ticket class.
     *
     * @param string $classname         Class WooCommerce resolved for this product.
     * @param string $product_type      Product type slug.
     * @param string $product_variation Post type ('product' or 'product_variation').
     * @return string Class name to instantiate.
     */
    public function tpfw_woocommerce_ticket_product_class( $classname, $product_type, $product_variation ) 
    {      
        // WooCommerce guesses the class from the type slug ('tpfw-ticket' -> WC_Product_Tpfw_Ticket),
        // finds nothing and falls back to WC_Product_Simple, which reports its type as 'simple' -
        // and with that every show_if_tpfw-ticket panel and the add-to-cart hook stop matching.
        // Naming it back is out: an unprefixed WC_Product_Ticket in the global namespace is the
        // very collision the prefix rule exists to prevent. So the mapping is stated here instead.
        if($product_type == 'tpfw-ticket' && $product_variation == 'product')
        {
            return 'TPFW_Product_Ticket';
        }
        return $classname;
    }


    

    /**
     * Tags the stock WooCommerce product tabs as shown or hidden for the Ticket type.
     *
     * @param array $tabs Product data tabs.
     * @return array Tabs with show_if_tpfw-ticket / hide_if_tpfw-ticket classes appended.
     */
    public function tpfw_woocommerce_ticket_data_tabs($tabs) 
    {
        $tabs['inventory']['class'][]               = 'show_if_tpfw-ticket';
        if(isset($tabs['marketplace-suggestions'])) { $tabs['marketplace-suggestions']['class'][] = 'hide_if_tpfw-ticket'; }
        $tabs['shipping']['class'][]                = 'hide_if_tpfw-ticket';
        $tabs['linked_product']['class'][]          = 'hide_if_tpfw-ticket';
        $tabs['attribute']['class'][]               = 'hide_if_tpfw-ticket';
        $tabs['variations']['class'][]              = 'hide_if_tpfw-ticket';
        $tabs['advanced']['class'][]                = 'hide_if_tpfw-ticket';
        return $tabs;
    }
    

    /**
     * Renders the add-to-cart form, honouring the product's optional sales window.
     *
     * Returning early outside the window is what actually removes the buy button - the window
     * is also enforced server side in the add-to-cart validation.
     *
     * @return void
     */
    public function tpfw_ticket_add_to_cart_html()
    {
        global $post;

        // Shown regardless of whether the product can currently be bought - a shop owner who
        // enabled these rows wants them visible even while a sales window has not opened yet
        // or has already closed, not just while the buy button happens to be showing.
        $this->oFunctions->render_product_info_table($post->ID, array(
            'show_max_uses'   => '_tpfw_ticket_show_max_uses',
            'max_uses'        => '_tpfw_ticket_max_uses',
            'show_date'       => '_tpfw_ticket_show_predefined_date',
            'show_valid_from' => '_tpfw_ticket_show_valid_from',
            'show_valid_to'   => '_tpfw_ticket_show_valid_to',
            'start_enable'    => '_tpfw_ticket_predefined_start_date_enable',
            'start_date'      => '_tpfw_ticket_predefined_start_date',
            'duration'        => '_tpfw_ticket_valid_duration',
            'show_sales'      => '_tpfw_ticket_show_sales_window',
            'sales_enable'    => '_tpfw_ticket_sales_timespan_enable',
            'sales_start'     => '_tpfw_ticket_sales_timespan_start',
            'sales_end'       => '_tpfw_ticket_sales_timespan_end',
        ), $this->oFunctions->get_front_color_style('sTicketColor'));

        if(get_post_meta($post->ID, '_tpfw_ticket_sales_timespan_enable', true) == 'yes')
        {
            if(!$this->oFunctions->is_within_sales_window(get_post_meta($post->ID, '_tpfw_ticket_sales_timespan_start', true), get_post_meta($post->ID, '_tpfw_ticket_sales_timespan_end', true))) return;
        }

        // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- WooCommerce core hook, fired here so the stock add-to-cart template renders for this product type.
        do_action( 'woocommerce_simple_add_to_cart' );
    }


    /**
     * Renders the start date picker inside the add-to-cart form, when the customer picks the date.
     *
     * Hooked inside the form rather than beside the table above, so the hidden field the calendar
     * writes into is actually posted with the add-to-cart request.
     *
     * @return void
     */
    public function tpfw_ticket_product_html()
    {
        global $post;
        // $post is null on a shortcode-rendered add-to-cart form outside a singular product view.
        if(!is_product() || !is_singular('product') || empty($post)) return;

        $oProduct = wc_get_product($post->ID);
        if(!is_a($oProduct, 'TPFW_Product_Ticket')) return;
        if(get_post_meta($post->ID, '_tpfw_ticket_user_start_date_enable', true) != 'yes') return;

        $aGeneralSettings = get_option('tpfw_general_settings_options');
        $sHintText = __('Pick the date this ticket should be valid from.', 'tickets-passes-for-woocommerce');
        if(!empty($aGeneralSettings['sTicketHintText']))
        {
            $sHintText = $aGeneralSettings['sTicketHintText'];
        }

        $this->oFunctions->render_customer_start_date_picker(
            $this->oFunctions->get_front_color_style('sTicketColor'),
            __('Select a Date', 'tickets-passes-for-woocommerce'),
            $sHintText,
            get_post_meta($post->ID, '_tpfw_ticket_user_start_date_min', true),
            get_post_meta($post->ID, '_tpfw_ticket_user_start_date_max', true)
        );
    }


    /**
     * Server-side add-to-cart checks for a ticket: the sales window, and - when the customer
     * picks the start date - that a valid date inside the offered range was posted.
     *
     * The buy button is hidden outside the sales window, but a direct POST is not, so the window
     * is enforced here as well.
     *
     * @param bool $passed           Whether validation has passed so far.
     * @param int  $product_id       Product being added.
     * @param int  $request_quantity Quantity WooCommerce intends to add.
     * @return bool False to block the add-to-cart, otherwise the incoming value.
     */
    public function tpfw_ticket_add_to_cart_validation($passed, $product_id, $request_quantity)
    {
        $oProduct = wc_get_product($product_id);
        if(!is_a($oProduct, 'TPFW_Product_Ticket')) return $passed;

        if(get_post_meta($product_id, '_tpfw_ticket_sales_timespan_enable', true) == 'yes'
            && !$this->oFunctions->is_within_sales_window(get_post_meta($product_id, '_tpfw_ticket_sales_timespan_start', true), get_post_meta($product_id, '_tpfw_ticket_sales_timespan_end', true)))
        {
            wc_add_notice(__('This product is not available for purchase right now.', 'tickets-passes-for-woocommerce'), 'error');
            return false;
        }

        if(get_post_meta($product_id, '_tpfw_ticket_user_start_date_enable', true) != 'yes') return $passed;

        // phpcs:ignore WordPress.Security.NonceVerification.Missing -- add-to-cart is a public storefront POST that WooCommerce does not nonce-protect; this only reads the posted date.
        $sStartDate = sanitize_text_field(wp_unslash($_POST['tpfw-start-date'] ?? ''));
        if(!$this->oFunctions->is_valid_ymd($sStartDate))
        {
            wc_add_notice(__('Please pick a start date before adding this to the cart.', 'tickets-passes-for-woocommerce'), 'error');
            return false;
        }

        if(!$this->is_offered_start_date($product_id, $sStartDate))
        {
            wc_add_notice(__('Please pick a date within the dates offered for this ticket.', 'tickets-passes-for-woocommerce'), 'error');
            return false;
        }

        return $passed;
    }


    /**
     * Whether a customer-picked start date is a real Y-m-d inside the range the product offers today.
     *
     * Untrusted: $sStartDate comes from the add-to-cart POST or the cart session built from it.
     * is_valid_ymd() pins it to the exact Y-m-d form (and a string) before the lexical comparisons.
     *
     * @param int   $iProductID Product the date is for.
     * @param mixed $sStartDate Candidate date.
     * @return bool
     */
    private function is_offered_start_date($iProductID, $sStartDate)
    {
        if(!$this->oFunctions->is_valid_ymd($sStartDate)) return false;

        // Both ends compared as date strings rather than timestamps, so the near end does not
        // expire at midday and the far end stays inclusive of its own date.
        $sMinDate = get_post_meta($iProductID, '_tpfw_ticket_user_start_date_min', true);
        $sMaxDate = get_post_meta($iProductID, '_tpfw_ticket_user_start_date_max', true);
        $sToday   = gmdate('Y-m-d', current_time('timestamp'));
        if($sMinDate == '' || $sMinDate < $sToday) $sMinDate = $sToday;

        return $sStartDate >= $sMinDate && ($sMaxDate == '' || $sStartDate <= $sMaxDate);
    }


    /**
     * Blocks checkout for a ticket line whose sales window has closed, or whose customer-picked
     * start date is no longer offered (typically: now in the past), since add-to-cart.
     *
     * Runs on woocommerce_check_cart_items, which both the classic and the Store API checkout fire
     * before creating the order; an error notice stops the order.
     *
     * Untrusted: the cart session (product_id, tpfw_start_date) was built from customer input at
     * add-to-cart. The product id only keys get_post_meta(); the date goes through
     * is_offered_start_date(), which refuses anything but a real Y-m-d in range.
     *
     * @return void
     */
    public function tpfw_revalidate_ticket_cart_items()
    {
        if(is_null(WC()->cart)) return;
        foreach(WC()->cart->get_cart() as $aCartItem)
        {
            $oProduct = $aCartItem['data'] ?? null;
            if(!is_a($oProduct, 'TPFW_Product_Ticket')) continue;
            $iProductID = (int)($aCartItem['product_id'] ?? 0);
            // Shown the way WooCommerce's own cart notices show product names; both checkouts
            // pass notices through their own HTML filter on output.
            $sName      = $oProduct->get_name();

            // The second test: the shop-set date this line froze has run out, though the product may have been re-dated since.
            if((get_post_meta($iProductID, '_tpfw_ticket_sales_timespan_enable', true) == 'yes'
                && !$this->oFunctions->is_within_sales_window(get_post_meta($iProductID, '_tpfw_ticket_sales_timespan_start', true), get_post_meta($iProductID, '_tpfw_ticket_sales_timespan_end', true)))
                || (empty($aCartItem['tpfw_start_date']) && $this->window_has_passed($iProductID, $aCartItem['tpfw_predefined_date'] ?? '')))
            {
                /* translators: %s: product name */
                wc_add_notice(sprintf(__('%s is no longer on sale. Remove it from the cart to continue.', 'tickets-passes-for-woocommerce'), $sName), 'error');
                continue;
            }

            // Switched to "customer picks the date" after this line was added: it has no date to issue for.
            if(empty($aCartItem['tpfw_start_date']) && get_post_meta($iProductID, '_tpfw_ticket_user_start_date_enable', true) == 'yes')
            {
                /* translators: %s: product name */
                wc_add_notice(sprintf(__('%s now needs a start date. Remove it from the cart and add it again with a date.', 'tickets-passes-for-woocommerce'), $sName), 'error');
                continue;
            }

            // Same empty() test the order line uses, so every date that would reach create_ticket() is checked.
            if(!empty($aCartItem['tpfw_start_date']) && !$this->is_offered_start_date($iProductID, $aCartItem['tpfw_start_date']))
            {
                /* translators: %s: product name */
                wc_add_notice(sprintf(__('The start date picked for %s is no longer available. Remove it from the cart and pick another date.', 'tickets-passes-for-woocommerce'), $sName), 'error');
            }
        }
    }


    /**
     * Carries the customer-chosen start date from the product page into the cart item.
     *
     * @param array $cart_item_data Cart item data collected so far.
     * @param int   $product_id     Product being added.
     * @param int   $variation_id   Unused; tickets have no variations.
     * @param int   $quantity       Quantity being added.
     * @return array The cart item data with the start date added.
     */
    public function tpfw_ticket_add_to_cart_action($cart_item_data, $product_id, $variation_id, $quantity)
    {
        $oProduct = wc_get_product($product_id);
        if(!is_a($oProduct, 'TPFW_Product_Ticket')) return $cart_item_data;

        // A shop-set date is fixed at add-to-cart time so the order line keeps the date the
        // customer was actually shown, even if the product is re-dated afterwards. Kept as Y-m-d:
        // the order line parses it back for "Valid to", and strtotime() misreads d/m/Y and m/d/Y
        // alike; it is formatted for display only (TPFW_Main::tpfw_order_item_display_meta_value()).
        if(get_post_meta($product_id, '_tpfw_ticket_predefined_start_date_enable', true) == 'yes')
        {
            $cart_item_data['tpfw_predefined_date'] = gmdate(
                'Y-m-d',
                strtotime(get_post_meta($product_id, '_tpfw_ticket_predefined_start_date', true))
            );
        }

        if(get_post_meta($product_id, '_tpfw_ticket_user_start_date_enable', true) != 'yes') return $cart_item_data;

        // phpcs:ignore WordPress.Security.NonceVerification.Missing -- add-to-cart is a public storefront POST that WooCommerce does not nonce-protect; this only reads the posted date.
        $sStartDate = sanitize_text_field(wp_unslash($_POST['tpfw-start-date'] ?? ''));
        if($sStartDate === '') return $cart_item_data;

        $cart_item_data['tpfw_start_date'] = $sStartDate;
        // Two of the same ticket for different dates are separate lines, not a quantity of two.
        $cart_item_data['unique_key']      = wp_generate_uuid4();

        return $cart_item_data;
    }


    /**
     * Copies the chosen start date onto the order line, which is what create_ticket() reads.
     *
     * @param WC_Order_Item_Product $item          Order line being built.
     * @param string                $cart_item_key Cart item key.
     * @param array                 $values        Cart item data.
     * @param WC_Order              $order         Order being created.
     * @return void
     */
    public function tpfw_add_ticket_meta_to_order_line($item, $cart_item_key, $values, $order)
    {
        if(!is_a(wc_get_product($item->get_product_id()), 'TPFW_Product_Ticket')) return;
        if(!empty($values['tpfw_predefined_date']))
        {
            $item->update_meta_data('tpfw_predefined_date', sanitize_text_field($values['tpfw_predefined_date']));
            $this->oFunctions->add_valid_to_order_item_meta($item, $values['tpfw_predefined_date'], '_tpfw_ticket_valid_duration');
        }
        if(empty($values['tpfw_start_date'])) return;
        $item->update_meta_data('tpfw_start_date', sanitize_text_field($values['tpfw_start_date']));
        $this->oFunctions->add_valid_to_order_item_meta($item, $values['tpfw_start_date'], '_tpfw_ticket_valid_duration');
    }


    /**
     * Adds the plugin's own "Ticket Settings" and "Ticket QR" tabs to the product data box.
     *
     * @param array $tabs Product data tabs.
     * @return array Tabs with the two ticket panels added.
     */
    public function tpfw_ticket_product_tab($tabs) 
    { 
        $tabs['ticket-settings-general'] = array(
            'label'  => __('Ticket Settings', 'tickets-passes-for-woocommerce'),
            'target' => 'ticket_product_settings_general',
            'class'  => 'show_if_tpfw-ticket',
        );
        $tabs['ticket-settings-qr'] = array(
            'label'  => __('Ticket QR', 'tickets-passes-for-woocommerce'),
            'target' => 'ticket_product_settings_qr',
            'class'  => 'show_if_tpfw-ticket',
        );
        return $tabs;
    }






    /**
     * Renders the "Ticket QR" panel: label text, the three colours, logo upload and a live preview.
     *
     * Each value falls back to a sensible default when the meta key has never been saved.
     *
     * @return void
     */
    public function tpfw_wc_ticket_qr_tab_content()
    {
        $this->oFunctions->render_qr_tab('ticket', 'ticket_product_settings_qr', 'ticket', __('Ticket', 'tickets-passes-for-woocommerce'));
    }
    

    /**
     * Persists the "Ticket QR" panel and regenerates the preview image.
     *
     * Empty fields delete their meta rather than storing an empty string, so the defaults in
     * tpfw_wc_ticket_qr_tab_content() apply again.
     *
     * @param int $post_id Product id being saved.
     * @return void
     */
    public function tpfw_wc_ticket_qr_tab_save($post_id)
    {
        $this->oFunctions->save_qr_tab('ticket', $post_id);
    }



    /**
     * Renders the "Ticket Settings" panel: the cards shared with passes.
     *
     * @return void
     */
    public function tpfw_wc_ticket_settings_tab_content()
    {
        ?>
        <div id='ticket_product_settings_general' class='panel woocommerce_options_panel'>
            <div class="tpfw-cards tpfw-cards--grid">
                <?php $this->render_settings_cards('ticket', __('ticket', 'tickets-passes-for-woocommerce')); ?>
            </div>
        </div>
        <?php
    }
    
    /**
     * Persists the "Ticket Settings" panel - see TPFW_Product_Type::save_settings_cards().
     *
     * @param int $post_id Product id being saved.
     * @return void
     */
    public function tpfw_wc_ticket_settings_tab_save($post_id)
    {
        $this->save_settings_cards($post_id);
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
        return $this->cancel_ticket($iOrderID, $iCustomerID, $oOrderItem);
    }

    /**
     * Shows the ticket's validity window as line item meta in the cart.
     *
     * @param array $item_data      Meta rows already queued for display.
     * @param array $cart_item_data The cart item.
     * @return array Item data with "Valid From"/"Valid To" appended for ticket products.
     */
    public function tpfw_cart_display_ticket_meta_data($item_data, $cart_item_data) 
    {               
        if(isset($cart_item_data['product_id']))
        {
            $oProduct     = wc_get_product($cart_item_data['product_id']);    
        }
        if(!empty($oProduct) && $oProduct != null && is_a($oProduct, 'TPFW_Product_Ticket'))
        {               
            $sDateTimeFormat    = $this->oFunctions->get_datetime_format('date');
            // Site-local, like the current_time('mysql') the issued row is stamped with.
            $iStart = current_time('timestamp');
            // The date fixed at add-to-cart is the one the order will carry; the product's is for older cart lines.
            if(!empty($cart_item_data['tpfw_predefined_date']) && strtotime($cart_item_data['tpfw_predefined_date']) !== false)
            {
                $iStart = strtotime($cart_item_data['tpfw_predefined_date']);
            }
            elseif(get_post_meta($cart_item_data['product_id'], '_tpfw_ticket_predefined_start_date_enable', true) == 'yes')
            {                
                $iParsed = strtotime(get_post_meta($cart_item_data['product_id'], '_tpfw_ticket_predefined_start_date', true));
                if($iParsed !== false) $iStart = $iParsed;
            }
            // A date the customer picked wins over both defaults - it is the one they were shown.
            if(!empty($cart_item_data['tpfw_start_date']))
            {
                $iParsed = strtotime($cart_item_data['tpfw_start_date']);
                if($iParsed !== false) $iStart = $iParsed;
            }
            $sStartDate = gmdate($sDateTimeFormat, $iStart);
            $sEndDate = $this->oFunctions->format_last_valid_date($iStart, (int)get_post_meta($cart_item_data['product_id'], '_tpfw_ticket_valid_duration', true));

            // Every case - shop-set date, customer-picked date or valid-from-purchase - is shown
            // as the same window, so the cart, checkout and order line all read alike.
            $item_data[] = array(
                'key'   => __('Valid from', 'tickets-passes-for-woocommerce'),
                'value' => wc_clean(trim($sStartDate)),
            );

            $item_data[] = array(
                'key'   => __('Valid to', 'tickets-passes-for-woocommerce'),
                'value' => wc_clean(trim($sEndDate)),
            );
        }
        return $item_data;        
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
        return $this->create_ticket($iOrderID, $iCustomerID, $oOrderItem);
    }

    /**
     * AJAX: checks a ticket in from the admin dashboard or the customer's My Account page.
     *
     * Either the current user manages the plugin, or the ticket belongs to them - anything else
     * is rejected. Returns the refreshed status pill and usage counter so the calling table row
     * can be updated without a reload.
     *
     * @return void Sends a JSON envelope through wp_send_json_success()/wp_send_json_error() and exits.
     */
    public function ajax_checkin_ticket_callback()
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
	public function ajax_settings_preview_ticket_qr_callback()
	{
		$this->oFunctions->render_qr_preview('ticket');
	}

    /**
     * Issues (or reinstates) the tickets for one paid order line.
     *
     * Idempotent by design: existing rows for the same product/order/line are un-deleted up to the
     * current quantity, surplus rows are soft deleted, and only the shortfall is inserted. That
     * way a completed -> refunded -> completed cycle keeps the customer's original nano ids and
     * QR codes valid instead of minting new ones.
     *
     * @param int           $iOrderID    Order id.
     * @param int           $iCustomerID Customer user id the tickets belong to.
     * @param WC_Order_Item $oOrderItem  The line item being fulfilled.
     * @return array{sMessage:string,bStatus:bool} Result suitable for an order note.
     */
    public function create_ticket($iOrderID, $iCustomerID, $oOrderItem)
    {        		
        $oParentProduct   = wc_get_product($oOrderItem->get_product_id());
        $iTicketMaxUses   = get_post_meta($oParentProduct->get_id(), '_tpfw_ticket_max_uses', true);
        $sCurrentDatetime = current_time('mysql');
        if($iTicketMaxUses === null || $iTicketMaxUses <= 0 || $iTicketMaxUses === false || $iTicketMaxUses === "")
        {            
            return array(
                'sMessage' => sprintf(
	/* translators: 1: product name, 2: product id */
	__('%1$s (#%2$d) - is missing a max usage value', 'tickets-passes-for-woocommerce'),
	$oParentProduct->get_name(),
	$oParentProduct->get_id()
                ),
                'bStatus' => false,
            );
        }

        
        $iProductValidDuration  = get_post_meta($oParentProduct->get_id(), '_tpfw_ticket_valid_duration', true);;
        if($iProductValidDuration === null || $iProductValidDuration <= 0 || $iProductValidDuration === false || $iProductValidDuration === "")
        {
            return array(
                'sMessage' => sprintf(
	/* translators: 1: product name, 2: product id */
	__('%1$s (#%2$d) - is missing a valid duration value', 'tickets-passes-for-woocommerce'),
	$oParentProduct->get_name(),
	$oParentProduct->get_id()
                ),
                'bStatus'  => false,
            );                    
        }

        global $wpdb;
        $oExistsPrepared = $wpdb->prepare(
            'SELECT * FROM %i WHERE product_id = %d AND order_id = %d AND order_line_id = %d ORDER BY -deleted;',
            array(
				$wpdb->prefix . 'tpfw_tickets',                 
                $oOrderItem->get_product_id(), 
                $iOrderID, 
                $oOrderItem->get_id()                 
            )            
        );
        // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- $oExistsPrepared is the return value of $wpdb->prepare() above.
        $aExistsResult = $wpdb->get_results($oExistsPrepared);
        // A failed read is an empty array, which would pass for "no row yet" and insert a second one.
        if(!is_array($aExistsResult) || !empty($wpdb->last_error))
        {
            return array('sMessage' => __('Issued rows could not be read for this line; press Create to retry.', 'tickets-passes-for-woocommerce'), 'bStatus' => false);
        }
        
        
        $aTempTicketReset  = array();
        $aResetDeletedAt   = array();
        $aTempTicketDelete = array();
        $aTempGeneratedIDs = array();
        // Refunded units are not re-issued: the target is the quantity less what was refunded.
        $iQuantity         = $this->unrefunded_quantity($iOrderID, $oOrderItem);
        // A seat an admin cancelled on the Tickets screen stays taken by its dead row, the way
        // create_pass() refuses a cancelled pass: it is neither reinstated nor minted afresh, or
        // Create would hand the seat a new working code. Reset on that screen brings it back.
        // Untrusted: nothing from the request - the rows come from the prepared read above.
        $iManualCancelled  = count(array_filter((array)$aExistsResult, function($oRow) { return !empty($oRow->manual_cancelled_at); }));
        // Cancelled seats that are not themselves refunded units come off the target - see reissue_target().
        $iQuantity         = $this->reissue_target($oOrderItem, $aExistsResult, $iQuantity);

        if(!empty($aExistsResult))
        {
            $iTempQTY = 0;
            foreach($aExistsResult as $iExistingTicketKey => $oExistingTicketResult)
            {
                // A row an admin cancelled from the dashboard is out of the pool entirely: not
                // reinstated, and not re-deleted either (it is already deleted, and touching it
                // would move its timestamps). Without this the most recently cancelled row is
                // exactly the one -deleted sorts first, so pressing Create brought it back.
                if(!empty($oExistingTicketResult->manual_cancelled_at)) continue;

                // >= reinstated one row too many ($iTempQTY starts at 0), so a line that once had
                // more tickets than it does now handed the customer quantity+1 working QR codes.
                if($iQuantity > $iTempQTY)
                {                    
                    $aTempTicketReset[] = $oExistingTicketResult->nano_id;
                    $aResetDeletedAt[] = (string)$oExistingTicketResult->deleted;
                    $iTempQTY++;
                }
                else
                {
                    $aTempTicketDelete[] = $oExistingTicketResult;
                }
            }

            if(!empty($aTempTicketReset))
            {
                $sTicketTableName                       = $wpdb->prefix . "tpfw_tickets";
                // One literal UPDATE per nano_id - a line holds a handful - so no SQL text is assembled
                // at run time. Untrusted: nothing from the request - the ids come from the prepared read
                // above and reach SQL only as %s values; the table name goes through %i.
                foreach($aTempTicketReset as $sResetNanoID)
                {
                    // The check-ins the revoke soft-deleted with this row (same timestamp) come back with it,
                    // so a used code is not handed its uses again; ones deleted another way stay deleted.
                    $sRowDeletedAt = $aResetDeletedAt[array_search($sResetNanoID, $aTempTicketReset, true)];
                    if($sRowDeletedAt !== '' && $wpdb->query($wpdb->prepare('UPDATE %i SET deleted = NULL, updated = %s WHERE nano_id_fk = %s AND deleted = %s',
                        $wpdb->prefix . $this->sStatsTable, $sCurrentDatetime, $sResetNanoID, $sRowDeletedAt
                    )) === false) return array('sMessage' => __('Check-ins could not be restored; press Create to retry this line.', 'tickets-passes-for-woocommerce'), 'bStatus' => false);
                    if($wpdb->query($wpdb->prepare(
                        'UPDATE %i SET deleted = NULL, updated = %s WHERE nano_id = %s',
                        $sTicketTableName, $sCurrentDatetime, $sResetNanoID
                    )) === false) return array('sMessage' => __('Ticket restoration failed; press Create to retry this line.', 'tickets-passes-for-woocommerce'), 'bStatus' => false);
                }
            }

            // Surplus codes go through revoke_row(), as shrink_entry() does: the row under its
            // check-in lock, then its check-ins, then its QR file. Soft deleting the rows alone left
            // live check-ins and a QR image behind for a code the line no longer lists. A row already
            // deleted gets only the later steps, so a rerun moves no timestamps. Untrusted: nothing
            // from the request - the rows come from the prepared read above.
            foreach($aTempTicketDelete as $oSurplusRow)
            {
                if($this->revoke_row($oSurplusRow, $sCurrentDatetime) !== '') return array('sMessage' => __('Ticket quantity update failed; press Create to retry this line.', 'tickets-passes-for-woocommerce'), 'bStatus' => false);
            }
        }
        // Untrusted: line meta an admin can edit. A customer date that cannot be read must not be
        // swapped for another day the customer never chose, nor issued for 1970.
        $sLineCustomerDate = (string)$oOrderItem->get_meta('tpfw_start_date');
        if(($iQuantity-(int)count($aTempTicketReset)) > 0 && $sLineCustomerDate !== '' && strtotime($sLineCustomerDate) === false)
        {
            return array('sMessage' => __('The start date on this order line cannot be read. Correct it on the order line, then press Create.', 'tickets-passes-for-woocommerce'), 'bStatus' => false);
        }
        if(($iQuantity-(int)count($aTempTicketReset)) > 0)
        {
            for ($i = 1; $i <= ($iQuantity-(int)count($aTempTicketReset)); $i++)
            {
                $sStartDate = $this->oFunctions->get_activation_time($iOrderID);
                // The shop-set date checkout froze on the line (tpfw_add_ticket_meta_to_order_line())
                // wins over the product's current one, which may have been re-dated since; "Valid
                // to" on the line was computed from it too. Untrusted: line meta an admin can edit -
                // a value strtotime() cannot parse falls through to the product, never to 1970.
                $iLinePredefinedDate = strtotime((string)$oOrderItem->get_meta('tpfw_predefined_date'));
                if($iLinePredefinedDate !== false)
                {
                    $sStartDate = gmdate('Y-m-d H:i:s', $iLinePredefinedDate);
                }
                elseif(get_post_meta($oParentProduct->get_id(), '_tpfw_ticket_predefined_start_date_enable', true) == 'yes')
                {                
                    $sStartDate = gmdate('Y-m-d H:i:s', strtotime(get_post_meta($oParentProduct->get_id(), '_tpfw_ticket_predefined_start_date', true)));
                }
                // A date the customer picked wins over both defaults - it is the one they were
                // shown, and it was written onto the order line at checkout.
                $sCustomerStartDate = $oOrderItem->get_meta('tpfw_start_date');
                if(!empty($sCustomerStartDate))
                {
                    $sStartDate = gmdate('Y-m-d H:i:s', strtotime($sCustomerStartDate));
                }
                $sEndDate = gmdate('Y-m-d H:i:s', (strtotime($sStartDate)+(int)$iProductValidDuration));

                $sGeneratedNanoID      = $this->oFunctions->generateNanoId();
                $oCreateTicketPrepared = $wpdb->prepare(
                    'INSERT INTO %i (nano_id, product_id, user_id, order_id, order_line_id, valid_duration, valid_from, valid_to, max_uses, created, updated)
                    VALUES (%s, %d, %d, %d, %d, %d, %s, %s, %d, %s, %s);',
                    array(
				$wpdb->prefix . 'tpfw_tickets', 
                        $sGeneratedNanoID, 
                        $oOrderItem->get_product_id(),  
                        $iCustomerID, 
                        $iOrderID, 
                        $oOrderItem->get_id(), 
                        $iProductValidDuration, 
                        $sStartDate,
                        $sEndDate,
                        $iTicketMaxUses,                
                        $sCurrentDatetime,
                        $sCurrentDatetime,                
                    )            
                );        
                // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- $oCreateTicketPrepared is the return value of $wpdb->prepare() above.
                if($wpdb->query($oCreateTicketPrepared) === false)
                {
                    // A row that was never written must not get a nano id on the line or a QR code.
                    return array('sMessage' => __('Ticket creation was incomplete; press Create to retry this line.', 'tickets-passes-for-woocommerce'), 'bStatus' => false);
                }
                $aTempGeneratedIDs[] = $sGeneratedNanoID;
            }
        }
        
        $aExpectedIDs = array_values(array_unique(array_merge($aTempTicketReset, $aTempGeneratedIDs)));
        $aLiveIDs = $wpdb->get_col($wpdb->prepare(
            'SELECT nano_id FROM %i WHERE product_id = %d AND order_id = %d AND order_line_id = %d AND deleted IS NULL;',
            $wpdb->prefix . 'tpfw_tickets', $oOrderItem->get_product_id(), $iOrderID, $oOrderItem->get_id()
        ));
        if(!is_array($aLiveIDs) || count($aLiveIDs) !== $iQuantity
            || count($aExpectedIDs) !== count($aLiveIDs) || array_diff($aExpectedIDs, $aLiveIDs))
        {
            return array('sMessage' => __('Ticket count is incomplete; press Create to retry this line.', 'tickets-passes-for-woocommerce'), 'bStatus' => false);
        }
        foreach($aExpectedIDs as $sTicketNanoID)
        {
            if(!$this->oFunctions->write_scanner_qr($oOrderItem->get_product_id(), 'ticket', $sTicketNanoID))
            {
                return array('sMessage' => __('Ticket QR generation failed; press Create to retry this line.', 'tickets-passes-for-woocommerce'), 'bStatus' => false);
            }
        }
        foreach($oOrderItem->get_meta_data() as $oMeta)
        {
            if(str_starts_with($oMeta->key, 'tpfw_ticket_id_')) $oOrderItem->delete_meta_data($oMeta->key);
        }
        foreach($aExpectedIDs as $iKey => $sTicketNanoID)
        {
            $oOrderItem->add_meta_data('tpfw_ticket_id_'.($iKey+1), $sTicketNanoID);
        }
        $this->forget_refund_revoked($oOrderItem, $aExpectedIDs);
        // A line whose codes were all reinstated takes the window from one of them.
        if(!isset($sStartDate, $sEndDate))
        {
            foreach((array)$aExistsResult as $oRow)
            {
                if(in_array($oRow->nano_id, $aTempTicketReset, true)) { $sStartDate = (string)$oRow->valid_from; $sEndDate = (string)$oRow->valid_to; break; }
            }
        }
        if(isset($sStartDate, $sEndDate)) $this->oFunctions->add_issued_window_to_order_item_meta($oOrderItem, $sStartDate, $sEndDate);
        if($oOrderItem->save() === false)
        {
            return array('sMessage' => __('Ticket metadata could not be saved; press Create to retry this line.', 'tickets-passes-for-woocommerce'), 'bStatus' => false);
        }
        if($iManualCancelled > 0)
        {
            return array(
                'sMessage' => __('A ticket on this line was cancelled on the Tickets screen and is not issued again. Press Reset there to issue it again.', 'tickets-passes-for-woocommerce'),
                'bStatus'  => false,
            );
        }

        return array(
            'sMessage' => __('Ticket for order line created', 'tickets-passes-for-woocommerce'),
            'bStatus' => true,
        );
    }

	/**
	 * Soft deletes every ticket and check-in record belonging to one order line and removes its QR files.
	 *
	 * Safe to call repeatedly - an already-cancelled line revokes nothing new, and a retry after
	 * a half-done attempt finishes it (finish_half_revoked()).
	 *
	 * Untrusted: nothing from the request - ids come from the order and reach SQL only through
	 * prepare(); the revoke itself is revoke_row().
	 *
	 * @param int           $iOrderID    Order id.
	 * @param int           $iCustomerID Customer user id the tickets belong to.
	 * @param WC_Order_Item $oOrderItem  The line item being cancelled.
	 * @return array{sMessage:string,bStatus:bool} Result suitable for an order note.
	 */
	public function cancel_ticket($iOrderID, $iCustomerID, $oOrderItem)
    {
        global $wpdb;
        // No user_id in the predicate. A row belongs to an order line; the holder is an
        // attribute of it, and the dashboard transfer rewrites that column. Matching on the
        // purchaser meant a transferred ticket matched nothing here, so cancelling or
        // refunding the order left it live and reported "already cancelled".
        $oExistsPrepared = $wpdb->prepare(
            'SELECT * FROM %i WHERE product_id = %d AND order_id = %d AND order_line_id = %d AND deleted IS NULL;',
            array(
				$wpdb->prefix . 'tpfw_tickets',
                $oOrderItem->get_product_id(),
                $iOrderID,
                $oOrderItem->get_id()
            )
        );

        // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- $oExistsPrepared is the return value of $wpdb->prepare() above.
        $oExistsResult = $wpdb->get_results($oExistsPrepared);
        // A failed read comes back as an empty array, not false; only last_error tells it from
        // "nothing live", which would otherwise report a cancel that revoked nothing as done.
        if(!is_array($oExistsResult) || !empty($wpdb->last_error))
            return array('sMessage' => __('Tickets could not be loaded for cancellation.', 'tickets-passes-for-woocommerce'), 'bStatus' => false);
        // An earlier attempt that soft deleted a row and then failed left that row out of the
        // read above; finish it first, or the retry reports "already cancelled" over live
        // check-ins, a QR file and a line id.
        if(!$this->finish_half_revoked($iOrderID, $oOrderItem))
            return array('sMessage' => __('Codes revoked by an earlier attempt on this line could not be finished. Retry this line.', 'tickets-passes-for-woocommerce'), 'bStatus' => false);

        $oOrder           = wc_get_order($iOrderID);
        $sCurrentDatetime = current_time('mysql');
        foreach($oExistsResult as $oExistResult)
        {
            $sFailed = $this->revoke_row($oExistResult, $sCurrentDatetime);
            if($sFailed === 'stats')
                return array('sMessage' => sprintf(/* translators: %s: ticket or pass id. */ __('Ticket %s check-ins could not be cancelled. Retry this line.', 'tickets-passes-for-woocommerce'), $oExistResult->nano_id), 'bStatus' => false);
            if($sFailed !== '')
                return array('sMessage' => sprintf(/* translators: %s: ticket or pass id. */ __('Ticket %s could not be cancelled. Retry this line.', 'tickets-passes-for-woocommerce'), $oExistResult->nano_id), 'bStatus' => false, 'bRetry' => $sFailed === 'busy');
			if($oOrder)
			{
				$oOrder->add_order_note(sprintf(
					/* translators: %s: nano id */
					__('Ticket with ID: %s cancelled', 'tickets-passes-for-woocommerce'),
					$oExistResult->nano_id
				));
				$oOrder->save();
			}
        }

        // The whole line is revoked, so no id stays on it - including one a failed save left.
        $bLineIDsCleared = $this->clear_line_ids($oOrderItem);
        if($bLineIDsCleared && $oOrderItem->save() === false)
            return array('sMessage' => __('Ticket cancelled but order-line metadata could not be saved. Retry.', 'tickets-passes-for-woocommerce'), 'bStatus' => false);

        if(empty($oExistsResult) && !$bLineIDsCleared)
        {
            return array(
                'sMessage' => __('Ticket for this order line already seems to be cancelled', 'tickets-passes-for-woocommerce'),
                'bStatus' => true,
                'bNoop' => true,
            );
        }

        return array(
            'sMessage' => __('All related tickets have been cancelled', 'tickets-passes-for-woocommerce'),
            'bStatus' => true,
        );
    }

}

    // Declared at file scope, outside TPFW_Ticket_WC_Product: WooCommerce instantiates this by
    // name from the woocommerce_product_class filter, so it has to exist even when the admin
    // class above is never constructed. The class_exists() guard keeps a double include harmless.
    if(!class_exists('TPFW_Product_Ticket'))
    {
        /**
         * WooCommerce product class backing the 'tpfw-ticket' product type.
         *
         * Behaviourally a simple product - all the ticket logic lives in TPFW_Ticket_WC_Product
         * and in the {prefix}tickets table, so only the type slug and shipping need overriding here.
         */
        class TPFW_Product_Ticket extends WC_Product
        {
            /**
             * @return string The WooCommerce product type slug.
             */
            public function get_type()
            {
                return 'tpfw-ticket';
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
