<?php
defined('ABSPATH') or die('No script kiddies please!');

/**
 * The "Pass" WooCommerce product type.
 *
 * A pass is a named, multi-use entitlement: the buyer enters one person per pass on the
 * product page, each becomes its own cart line, and each paid line produces one row in
 * {prefix}pass with its own QR code. A pass may optionally grant a number of guest passes,
 * stored in the same table with parent_nano_id_fk pointing back at the parent, and may be
 * gifted by supplying the recipient's email - in which case user_id holds the recipient and
 * user_payer_id the buyer.
 *
 * Check-ins live in {prefix}pass_stats. Both tables are soft deleted (a non-null `deleted`
 * timestamp) rather than purged, so cancelling and reinstating an order keeps the customer's
 * original QR codes working.
 */
require_once dirname(__FILE__) . '/../product-type/class--product-type.php';

class TPFW_Pass_WC_Product extends TPFW_Product_Type
{
	protected $sType         = 'pass';
	protected $sTable        = 'tpfw_pass';
	protected $sStatsTable   = 'tpfw_pass_stats';
	protected $sMetaPrefix   = '_tpfw_pass_';
	protected $sProductClass = 'TPFW_Product_Pass';
	protected $sLineIDMetaPrefix = 'tpfw_pass_id_';
	protected $sEnableKey    = 'bEnablePassProduct';

	/**
	 * True while tpfw_annual_pass_add_to_cart_action() is adding the per-person lines, so the
	 * add-to-cart hooks those inner calls fire can tell themselves apart from the customer's.
	 *
	 * @var bool
	 */
	protected $bSplittingCart = false;

	/**
	 * Registers every WordPress/WooCommerce hook this class owns.
	 *
	 * Called once from the constructor; nothing else in the class registers hooks, so this
	 * is the single place to look for what the Pass product type reacts to.
	 *
	 * @return void
	 */
	protected function load_settings_dependencies()
	{
		add_action('admin_enqueue_scripts',                         array($this, 'enqueue_script_admin'));
		add_action('wp_enqueue_scripts',                            array($this, 'enqueue_script_front'));

		// Front end purchase flow: the per-person fields on the product page are turned into one
		// cart line per person, then carried onto the order line as item meta.
		add_filter('woocommerce_before_add_to_cart_button',         array($this, 'tpfw_pass_product_html'));
		add_filter('woocommerce_add_to_cart_validation',            array($this, 'tpfw_pass_add_to_cart_validation'),                    10, 3);
		add_action('woocommerce_add_to_cart',                       array($this, 'tpfw_annual_pass_add_to_cart_action'),         10, 6);
		add_filter('woocommerce_get_item_data',                     array($this, 'tpfw_cart_display_meta_data'),                 10, 2);
		add_action('woocommerce_checkout_create_order_line_item',   array($this, 'tpfw_add_pass_meta_to_order_line'),            10, 4);
		// Re-checked at checkout too, so a date or sales window that has passed since add-to-cart is not paid for.
		add_action('woocommerce_check_cart_items',                  array($this, 'tpfw_revalidate_pass_cart_items'));
		// One pass per line - the quantity is expressed by the number of person rows instead.
		add_filter('woocommerce_is_sold_individually',              array($this, 'wc_force_pass_sold_individually'),         10, 2);

		add_action('tpfw_retry_gift_pass_email',                    array($this, 'retry_gift_pass_email'), 10, 2);

		// Product type registration and the admin product-data UI.
		add_filter('product_type_selector',                         array($this, 'tpfw_add_custom_tpfw_pass_product_type'));
		add_filter('woocommerce_product_class',                     array($this, 'tpfw_woocommerce_pass_product_class'),         10, 3);
		// Priority 9999 so the show_if_/hide_if_ classes are appended after every other
		// extension has finished adding its own tabs.
		add_filter('woocommerce_product_data_tabs',                 array($this, 'tpfw_woocommerce_pass_data_tabs'), 9999);
		add_filter('woocommerce_product_data_tabs',                 array($this, 'tpfw_pass_product_tab'));
		add_action('woocommerce_tpfw-pass_add_to_cart',                  array($this, 'tpfw_pass_add_to_cart_html'));

		// Four panels: settings and QR artwork, once for the pass itself and once for its guest passes.
		add_action('woocommerce_product_data_panels',               array($this, 'tpfw_wc_pass_settings_tab_content'));
		add_action('woocommerce_product_data_panels',               array($this, 'tpfw_wc_pass_qr_tab_content'));
		add_action('woocommerce_product_data_panels',               array($this, 'tpfw_wc_guest_settings_tab_content'));
		add_action('woocommerce_product_data_panels',               array($this, 'tpfw_wc_guest_qr_tab_content'));
		add_action('woocommerce_process_product_meta_tpfw-pass',         array($this, 'tpfw_wc_pass_settings_tab_save'));
		add_action('woocommerce_process_product_meta_tpfw-pass',         array($this, 'tpfw_wc_pass_qr_tab_save'));
		add_action('woocommerce_process_product_meta_tpfw-pass',         array($this, 'tpfw_wc_guestpass_settings_tab_save'));
		add_action('woocommerce_process_product_meta_tpfw-pass',         array($this, 'tpfw_wc_guestpass_qr_tab_save'));

		add_action('wp_ajax_tpfw_ajax_settings_preview_pass_qr',         array($this, 'ajax_settings_preview_pass_qr_callback'));
		add_action('wp_ajax_tpfw_ajax_settings_preview_guestpass_qr',    array($this, 'ajax_settings_preview_guestpass_qr_callback'));
		add_action('wp_ajax_tpfw_ajax_checkin_pass',                     array($this, 'ajax_checkin_pass_callback'));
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
                'aNonces'                     => $this->oFunctions->get_ajax_nonces(array('ajax_settings_preview_guestpass_qr', 'ajax_settings_preview_pass_qr')),
                'aTranslations'                => array
                (
                    'sInsertQRLogo'   => __('Upload/Insert Logo', 'tickets-passes-for-woocommerce'),
                    'sUseSelected'    => __('Use Selected', 'tickets-passes-for-woocommerce'),
                    // A failed render used to leave the previous preview image on screen, so the
                    // shop owner would go on tweaking colours against a stale QR code.
                    'sPreviewFailed'  => __('The preview could not be generated. Please try again.', 'tickets-passes-for-woocommerce'),
                ),
            );
            
            wp_register_script($this->sPrefix.'pass-wc-product', plugins_url('', __FILE__).'/js/pass-wc-product.js', array('jquery', $this->sPrefix.'functions-admin'), TPFW_VERSION, true);
	        wp_enqueue_script($this->sPrefix.'pass-wc-product');
	        wp_localize_script($this->sPrefix.'pass-wc-product', 'tpfwParamsPassWcProduct', $aParams);


            wp_enqueue_style($this->sPrefix.'pass.module', plugins_url('', __FILE__).'/css/pass.module.css', array(), TPFW_VERSION);
        }
    }

    /**
     * Loads the front end stylesheet for the per-person pass fields on the product page.
     *
     * @return void
     */
    public function enqueue_script_front()
    {
        // Both assets are only for a pass product page; the stylesheet used to load on every
        // front-end request.
        if(is_product())
        {
            $oProduct = wc_get_product(get_the_ID());
            if(is_a($oProduct, 'TPFW_Product_Pass'))
            {
                wp_enqueue_style($this->sPrefix.'pass.front', plugins_url('', __FILE__).'/css/pass.front.css', array(), TPFW_VERSION);
                wp_register_script($this->sPrefix.'pass.front', plugins_url('', __FILE__).'/js/pass.front.js', array('jquery'), TPFW_VERSION, true);
                wp_enqueue_script($this->sPrefix.'pass.front');
            }
        }
    }

    /**
     * Adds "Pass Product" to the product type dropdown in the product data box.
     *
     * Left out while passes are switched off, unless the product being edited already is one.
     *
     * @param array $types Existing product types, keyed by slug.
     * @return array Types with 'tpfw-pass' added.
     */
    public function tpfw_add_custom_tpfw_pass_product_type($types)
    {
        if(!$this->offers_product_type()) return $types;
        $types['tpfw-pass']     = __('Pass Product', 'tickets-passes-for-woocommerce');
        return $types;
    }



    /**
     * Maps the 'tpfw-pass' product type onto the TPFW_Product_Pass class.
     *
     * @param string $classname         Class WooCommerce resolved for this product.
     * @param string $product_type      Product type slug.
     * @param string $product_variation Post type ('product' or 'product_variation').
     * @return string Class name to instantiate.
     */
    public function tpfw_woocommerce_pass_product_class($classname, $product_type, $product_variation)
    {
        // See the note in TPFW_Ticket_WC_Product: WooCommerce cannot derive a prefixed class name
        // from the type slug, so without this the product loads as WC_Product_Simple.
        if($product_type == 'tpfw-pass' && $product_variation == 'product')
        {
            return 'TPFW_Product_Pass';
        }
        return $classname;
    }
    



    /**
     * Tags the stock WooCommerce product tabs as shown or hidden for the Pass type.
     *
     * @param array $tabs Product data tabs.
     * @return array Tabs with show_if_tpfw-pass / hide_if_tpfw-pass classes appended.
     */
    public function tpfw_woocommerce_pass_data_tabs($tabs) 
    {
        $tabs['inventory']['class'][]               = 'show_if_tpfw-pass';
        if(isset($tabs['marketplace-suggestions'])) { $tabs['marketplace-suggestions']['class'][] = 'hide_if_tpfw-pass'; }
        $tabs['shipping']['class'][]                = 'hide_if_tpfw-pass';
        $tabs['linked_product']['class'][]          = 'hide_if_tpfw-pass';
        $tabs['attribute']['class'][]               = 'hide_if_tpfw-pass';
        $tabs['variations']['class'][]              = 'hide_if_tpfw-pass';
        $tabs['advanced']['class'][]                = 'hide_if_tpfw-pass';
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
    public function tpfw_pass_add_to_cart_html() 
    {
        global $post;        
        if(get_post_meta($post->ID, '_tpfw_pass_sales_timespan_enable', true) == 'yes')
        {
            if(!$this->oFunctions->is_within_sales_window(get_post_meta($post->ID, '_tpfw_pass_sales_timespan_start', true), get_post_meta($post->ID, '_tpfw_pass_sales_timespan_end', true))) return;
        }
        
        $this->oFunctions->render_product_info_table($post->ID, array(
            'show_max_uses'   => '_tpfw_pass_show_max_uses',
            'max_uses'        => '_tpfw_pass_max_uses',
            'show_date'       => '_tpfw_pass_show_predefined_date',
            'show_valid_from' => '_tpfw_pass_show_valid_from',
            'show_valid_to'   => '_tpfw_pass_show_valid_to',
            'start_enable'    => '_tpfw_pass_predefined_start_date_enable',
            'start_date'      => '_tpfw_pass_predefined_start_date',
            'duration'        => '_tpfw_pass_valid_duration',
            'show_sales'      => '_tpfw_pass_show_sales_window',
            'sales_enable'    => '_tpfw_pass_sales_timespan_enable',
            'sales_start'     => '_tpfw_pass_sales_timespan_start',
            'sales_end'       => '_tpfw_pass_sales_timespan_end',
        ), $this->oFunctions->get_front_color_style('sPassColor'));

// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- WooCommerce core hook, fired here so the stock add-to-cart template renders for this product type.
        do_action( 'woocommerce_simple_add_to_cart' );
    }



    /**
     * Adds the plugin's four Pass panels to the product data box.
     *
     * Two for the pass itself (settings and QR artwork) and two for the guest passes it grants.
     *
     * @param array $tabs Product data tabs.
     * @return array Tabs with the four pass panels added.
     */
    public function tpfw_pass_product_tab($tabs) 
    {         
        global $post;        
        $tabs['pass-settings-general'] = array
        (
            'label'  => __( 'Pass Settings', 'tickets-passes-for-woocommerce'),
            'target' => 'pass_product_settings_general',
            'class'  => 'show_if_tpfw-pass',
        );

        $tabs['pass-settings-qr'] = array
        (
            'label'  => __( 'Pass QR', 'tickets-passes-for-woocommerce'),
            'target' => 'pass_product_settings_qr',
            'class'  => 'show_if_tpfw-pass',
        );

        $tabs['guestpass-settings-general'] = array
        (
            'label'  => __('Guest Pass Settings', 'tickets-passes-for-woocommerce'),
            'target' => 'guest_product_settings_general',
            'class'  => 'show_if_tpfw-pass',
        );
                                                
        $tabs['guestpass-settings-qr'] = array
        (
            'label'  => __('Guest Pass QR', 'tickets-passes-for-woocommerce'),
            'target' => 'guest_product_settings_qr',
            'class'  => 'show_if_tpfw-pass',
        );
        
        return $tabs;
    }







    /**
     * Renders the "Guest Pass QR" panel: label text, the three colours, logo upload and a live preview.
     *
     * Guest passes get their own artwork so a scanner operator can tell them apart from the
     * parent pass at a glance.
     *
     * @return void
     */
    public function tpfw_wc_guest_qr_tab_content()
    {
        $this->oFunctions->render_qr_tab('guestpass', 'guest_product_settings_qr', 'guest', __('Guest Pass', 'tickets-passes-for-woocommerce'));
    }



    /**
     * Renders the "Pass QR" panel: label text, the three colours, logo upload and a live preview.
     *
     * Each value falls back to a sensible default when the meta key has never been saved.
     *
     * @return void
     */
    public function tpfw_wc_pass_qr_tab_content() 
    {
        $this->oFunctions->render_qr_tab('pass', 'pass_product_settings_qr', 'annual', __('Pass', 'tickets-passes-for-woocommerce'));
    }

    /**
     * Renders the "Guest Pass Settings" panel: whether guest passes are granted, how many,
     * how long each is valid and the cooldown between guest check-ins.
     *
     * @return void
     */
    public function tpfw_wc_guest_settings_tab_content()
    {
        global $post;
        ?>
        <div id='guest_product_settings_general' class='panel woocommerce_options_panel'>
            <div class="tpfw-cards">
                <?php
                    $_pass_guest_pass_enable = get_post_meta($post->ID, '_tpfw_pass_guest_pass_enable', true);
                    $sHideClass = ($_pass_guest_pass_enable == 'yes' ) ? '' : 'tpfw-hide';

                    // Shown as stored: a made-up 1 here hid that My Account mints none (P-5).
                    $iQuantityValue = (int)get_post_meta($post->ID, '_tpfw_pass_guest_pass_quantity', true) ?: '';

                    // Blank or 0 is no cooldown, which is what check-in does with it; showing 1 implied one.
                    $iCooldownValue = (int)get_post_meta($post->ID, '_tpfw_guestpass_cooldown_sec', true);

                    // Shown as stored: a made-up 1 here hid a 0 that expires guests on activation (P-1).
                    $iValidAfterValue = (int)get_post_meta($post->ID, '_tpfw_pass_guest_pass_valid_duration', true);
                ?>
                <div class="tpfw-card tpfw-card--guest">
                    <div class="tpfw-card-header">
                        <svg class="tpfw-card-icon" viewBox="0 0 24 24" aria-hidden="true"><circle cx="9" cy="8" r="3"/><path d="M3 20c0-3.3 2.7-5 6-5s6 1.7 6 5"/><path d="M17 8h4M19 6v4"/></svg>
                        <h3 class="tpfw-card-title"><?php echo esc_html__('Guest Passes', 'tickets-passes-for-woocommerce'); ?></h3>
                    </div>
                    <div class="tpfw-card-body">
                        <?php
                            woocommerce_wp_checkbox( array(
                                'id'          => '_tpfw_pass_guest_pass_enable',
                                'label'       => __('Guest Pass', 'tickets-passes-for-woocommerce'),
                                'value'       => $_pass_guest_pass_enable,
                                'description' => __('Enable guest pass options for customers who purchase this product.', 'tickets-passes-for-woocommerce'),
                            ));

                            woocommerce_wp_text_input(
                                array(
                                    'id'                => '_tpfw_pass_guest_pass_quantity',
                                    'label'             => __('Number of Guest Passes', 'tickets-passes-for-woocommerce'),
                                    'type'              => 'number',
                                    'value'             => $iQuantityValue,
                                    'wrapper_class'     => $sHideClass,
                                    'description'       => __('How many guest passes a customer receives when purchasing this product.', 'tickets-passes-for-woocommerce'),
                                    'custom_attributes' => array(
                                                                    'step' => 'any',
                                                                    'min'  => '1',
                                                                    'max'  => '20',
                                                                )
                                )
                            );

                            $this->oFunctions->render_duration_field(
                                '_tpfw_guestpass_cooldown_sec',
                                __('Guest Pass Checkin Cooldown', 'tickets-passes-for-woocommerce'),
                                __('The minimum time required between check-ins on a guest pass that allows multiple uses. Leave empty for no cooldown.', 'tickets-passes-for-woocommerce'),
                                $iCooldownValue,
                                $sHideClass
                            );

                            $this->oFunctions->render_duration_field(
                                '_tpfw_pass_guest_pass_valid_duration',
                                __('Valid After Parent Check-in', 'tickets-passes-for-woocommerce'),
                                __('How long guest passes stay valid. The period starts at the primary pass\'s first check-in, or when a guest pass is created if that happens later. It never runs past the primary pass\'s own end.', 'tickets-passes-for-woocommerce'),
                                $iValidAfterValue,
                                $sHideClass
                            );
                        ?>
                    </div>
                </div>
            </div>
        </div>
        <?php
    }
    

    /**
     * Renders the "Pass Settings" panel: the cards shared with tickets plus the profile photo card.
     *
     * @return void
     */
    public function tpfw_wc_pass_settings_tab_content()
    {
        global $post;
        $bUpload   = $this->meta($post->ID, 'profile_image_upload_enable') == 'yes';
        $aAlgos    = array();
        if(function_exists('imagewebp')) $aAlgos['gd']      = 'GD';
        if(class_exists('Imagick'))      $aAlgos['imagick'] = 'Imagick';
        if(empty($aAlgos))               $aAlgos['non']     = __('Not available', 'tickets-passes-for-woocommerce');
        ?>
        <div id='pass_product_settings_general' class='panel woocommerce_options_panel'>
            <div class="tpfw-cards tpfw-cards--grid">
                <?php $this->render_settings_cards('annual', __('pass', 'tickets-passes-for-woocommerce')); ?>

                <div class="tpfw-card tpfw-card--annual">
                    <div class="tpfw-card-header">
                        <svg class="tpfw-card-icon" viewBox="0 0 24 24" aria-hidden="true"><path d="M4 5h16v14H4z"/><circle cx="12" cy="10" r="2.5"/><path d="M7.5 17c1-2.2 2.6-3.2 4.5-3.2s3.5 1 4.5 3.2"/></svg>
                        <h3 class="tpfw-card-title"><?php echo esc_html__('Profile Photos', 'tickets-passes-for-woocommerce'); ?></h3>
                    </div>
                    <div class="tpfw-card-body">
                        <?php
                            woocommerce_wp_checkbox(array(
                                'id'          => '_tpfw_pass_profile_image_upload_enable',
                                'label'       => __('Profile Image Upload', 'tickets-passes-for-woocommerce'),
                                'value'       => $bUpload ? 'yes' : 'no',
                                'description' => __('Enable profile photo upload for customers who purchase this product.', 'tickets-passes-for-woocommerce'),
                            ));
                            woocommerce_wp_select(array(
                                'id'            => '_tpfw_pass_profile_image_upload_compression_algo',
                                'label'         => __('Image Compression Algorithm', 'tickets-passes-for-woocommerce'),
                                'options'       => $aAlgos,
                                'value'         => $this->meta($post->ID, 'profile_image_upload_compression_algo', 'non'),
                                'wrapper_class' => $bUpload ? '' : 'tpfw-hide',
                                'description'   => __('Controls which library compresses uploaded profile photos. If no options are available, your host has neither the GD nor ImageMagick extension installed, so users won\'t be able to upload a photo.', 'tickets-passes-for-woocommerce'),
                            ));
                            woocommerce_wp_text_input(array(
                                'id'                => '_tpfw_pass_profile_image_upload_max_size',
                                'label'             => __('Max Image Size (MB)', 'tickets-passes-for-woocommerce'),
                                'type'              => 'number',
                                'value'             => $this->meta($post->ID, 'profile_image_upload_max_size', 8),
                                'wrapper_class'     => $bUpload ? '' : 'tpfw-hide',
                                'description'       => __('The maximum file size, in MB, allowed for an uploaded profile photo.', 'tickets-passes-for-woocommerce'),
                                'custom_attributes' => array('step' => '1', 'min' => '1', 'max' => '1000'),
                            ));
                        ?>
                    </div>
                </div>
            </div>
        </div>
        <?php
    }
 

    /**
     * Persists the "Guest Pass QR" panel and regenerates its preview image.
     *
     * @param int $post_id Product id being saved.
     * @return void
     */
    public function tpfw_wc_guestpass_qr_tab_save($post_id)
    {
        $this->oFunctions->save_qr_tab('guestpass', $post_id);
    }



    /**
     * Persists the "Pass QR" panel and regenerates its preview image.
     *
     * @param int $post_id Product id being saved.
     * @return void
     */
    public function tpfw_wc_pass_qr_tab_save($post_id)
    {
        $this->oFunctions->save_qr_tab('pass', $post_id);
    }
    

    /**
     * Persists the "Guest Pass Settings" panel.
     *
     * Turning guest passes off clears quantity, duration and cooldown, so a later re-enable
     * cannot silently reuse stale values.
     *
     * @param int $post_id Product id being saved.
     * @return void
     */
    public function tpfw_wc_guestpass_settings_tab_save($post_id)
    {
        // phpcs:ignore WordPress.Security.NonceVerification.Missing -- WooCommerce verifies woocommerce_meta_nonce in WC_Admin_Meta_Boxes::save_meta_boxes() before firing the woocommerce_process_product_meta_* hook this runs on.
        $_pass_guest_pass_enable = sanitize_text_field(wp_unslash($_POST['_tpfw_pass_guest_pass_enable'] ?? ''));
        update_post_meta($post_id, '_tpfw_pass_guest_pass_enable', $_pass_guest_pass_enable);
        if($_pass_guest_pass_enable == 'yes')
        {            
            // Whole numbers only: the count is a loop bound, capped at the field's max of 20, and
            // the two durations are seconds.
            // phpcs:ignore WordPress.Security.NonceVerification.Missing -- WooCommerce verifies woocommerce_meta_nonce in WC_Admin_Meta_Boxes::save_meta_boxes() before firing the woocommerce_process_product_meta_* hook this runs on.
            $_pass_guest_pass_quantity       = min(20, absint($_POST['_tpfw_pass_guest_pass_quantity'] ?? 0));
            // phpcs:ignore WordPress.Security.NonceVerification.Missing -- WooCommerce verifies woocommerce_meta_nonce in WC_Admin_Meta_Boxes::save_meta_boxes() before firing the woocommerce_process_product_meta_* hook this runs on.
            $_guestpass_cooldown_sec               = absint($_POST['_tpfw_guestpass_cooldown_sec'] ?? 0);
            // phpcs:ignore WordPress.Security.NonceVerification.Missing -- WooCommerce verifies woocommerce_meta_nonce in WC_Admin_Meta_Boxes::save_meta_boxes() before firing the woocommerce_process_product_meta_* hook this runs on.
            $_pass_guest_pass_valid_duration = absint($_POST['_tpfw_pass_guest_pass_valid_duration'] ?? 0);
            // Guest passes need at least one guest and a window: 0 or blank mints none, or expires
            // each guest the moment it is activated. Refuse it loudly rather than keep an old value silently.
            if(empty($_pass_guest_pass_quantity))
            {
                WC_Admin_Meta_Boxes::add_error(__('Guest passes need a number of guest passes between 1 and 20; the number was not saved.', 'tickets-passes-for-woocommerce'));
            }
            else
            {
                update_post_meta($post_id, '_tpfw_pass_guest_pass_quantity', $_pass_guest_pass_quantity);
            }
            // 0 is a real choice (no cooldown), so it is saved rather than leaving the old value.
            update_post_meta($post_id, '_tpfw_guestpass_cooldown_sec', $_guestpass_cooldown_sec);
            if(empty($_pass_guest_pass_valid_duration))
            {
                WC_Admin_Meta_Boxes::add_error(__('Guest passes need a validity period longer than 0; the period was not saved.', 'tickets-passes-for-woocommerce'));
            }
            else
            {
                update_post_meta($post_id, '_tpfw_pass_guest_pass_valid_duration', $_pass_guest_pass_valid_duration);
            }
        }
        else
        {
            delete_post_meta($post_id, '_tpfw_pass_guest_pass_quantity');               
            delete_post_meta($post_id, '_tpfw_guestpass_cooldown_sec');        
            delete_post_meta($post_id, '_tpfw_pass_guest_pass_valid_duration');        
        }
    }


    /**
     * Persists the "Pass Settings" panel: the shared cards plus the profile photo settings.
     *
     * The compression method is validated against the libraries the server actually has, so a
     * product can never be saved pointing at an extension that is not installed.
     *
     * @param int $post_id Product id being saved.
     * @return void
     */
    public function tpfw_wc_pass_settings_tab_save($post_id)
    {
        $this->save_settings_cards($post_id);

        // phpcs:disable WordPress.Security.NonceVerification.Missing -- WooCommerce verifies woocommerce_meta_nonce in WC_Admin_Meta_Boxes::save_meta_boxes() before firing the woocommerce_process_product_meta_* hook this runs on.
        $bUpload = sanitize_text_field(wp_unslash($_POST['_tpfw_pass_profile_image_upload_enable'] ?? '')) == 'yes';
        update_post_meta($post_id, '_tpfw_pass_profile_image_upload_enable', $bUpload ? 'yes' : 'no');
        if($bUpload)
        {
            $aAvailable = array();
            if(function_exists('imagewebp')) $aAvailable[] = 'gd';
            if(class_exists('Imagick'))      $aAvailable[] = 'imagick';
            $sAlgo = sanitize_key(wp_unslash($_POST['_tpfw_pass_profile_image_upload_compression_algo'] ?? ''));
            if(in_array($sAlgo, $aAvailable, true))
            {
                update_post_meta($post_id, '_tpfw_pass_profile_image_upload_compression_algo', $sAlgo);
                update_post_meta($post_id, '_tpfw_pass_profile_image_upload_max_size', min(1000, max(1, absint($_POST['_tpfw_pass_profile_image_upload_max_size'] ?? 8))));
                return;
            }
        }
        delete_post_meta($post_id, '_tpfw_pass_profile_image_upload_compression_algo');
        delete_post_meta($post_id, '_tpfw_pass_profile_image_upload_max_size');
        // phpcs:enable WordPress.Security.NonceVerification.Missing
    }

	/**
	 * Issues (or reinstates) the pass for one paid order line.
	 *
	 * One pass per order line - the quantity is expressed as separate lines, one per person, by
	 * tpfw_annual_pass_add_to_cart_action(). If a row already exists for this product/order/line
	 * it is un-deleted rather than a second pass being minted, so a completed -> refunded ->
	 * completed cycle keeps the customer's original QR code valid. Check-in history is cleared
	 * only when the row was cancelled before this call; a live pass (admin "Create") keeps it.
	 *
	 * Untrusted: the line's gift email, names and start date (customer input at checkout) -
	 * the email passes FILTER_VALIDATE_EMAIL, and every value reaches SQL only via prepare().
	 *
	 * When the line carries an 'email' meta the pass is a gift: the recipient is looked up (or
	 * created) from that address and stored in user_id, while the buyer stays in user_payer_id,
	 * and the recipient is emailed either the new-user or the existing-user template.
	 *
	 * @param int           $iOrderID    Order id.
	 * @param int           $iCustomerID Purchasing customer's user id (0 for a guest order).
	 * @param WC_Order_Item $oOrderItem  The line item being fulfilled.
	 * @return array{sMessage:string,bStatus:bool} Result suitable for an order note.
	 */
	public function create_pass($iOrderID, $iCustomerID, $oOrderItem)
    {                
		// A fully refunded line is owed no pass, so Create neither reinstates the refunded row nor
		// mints a new one. Untrusted: the admin-editable quantity and the refund records - both cast
		// to int and floored at 0 by unrefunded_quantity().
		if($this->unrefunded_quantity($iOrderID, $oOrderItem) < 1)
		{
			return array(
				'sMessage' => __('This line is fully refunded, so no pass is issued for it.', 'tickets-passes-for-woocommerce'),
				'bStatus'  => false,
			);
		}

        $oParentProduct     = wc_get_product($oOrderItem->get_product_id());
        $iPassMaxUses = get_post_meta($oParentProduct->get_id(), '_tpfw_pass_max_uses', true);
        if($iPassMaxUses === null || $iPassMaxUses <= 0 || $iPassMaxUses === false || $iPassMaxUses === "")
        {            
            return array(
                'sMessage' => __('Pass max usage does not seem to be set', 'tickets-passes-for-woocommerce'),
                'bStatus' => false,
            );
        }

        $iProductValidDuration  = get_post_meta($oParentProduct->get_id(), '_tpfw_pass_valid_duration', true);                //get_field('valid_duration_days', $oParentProduct->get_id());        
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
            'SELECT * FROM %i WHERE parent_nano_id_fk IS NULL AND product_id = %d AND order_id = %d AND order_line_id = %d ORDER BY -deleted;',
            array(
				$wpdb->prefix . 'tpfw_pass',                 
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

        if(!empty($aExistsResult))
        {
            $oExistsResult                 = $aExistsResult[0];
            if(!empty($oExistsResult->manual_cancelled_at))
            {
                return array(
                    'sMessage' => __('This pass was cancelled on the Passes screen. Press Reset there to issue it again.', 'tickets-passes-for-woocommerce'),
                    'bStatus'  => false,
                );
            }
            $iProductID                    = $oExistsResult->product_id;
            $sPassTableName          = $wpdb->prefix . "tpfw_pass";
            $sPassStatisticTableName = $wpdb->prefix . "tpfw_pass_stats";
            $sCurrentDatetime              = current_time('mysql');

            // Reinstates the guest passes along with the parent (cancel soft-deletes both), so the
            // guest QR codes the customer already handed out keep working instead of My Account
            // minting a fresh set. The check-ins the revoke soft-deleted with each row (same
            // timestamp) come back too, as for tickets, so a used pass is not handed its visits
            // again; the guests therefore keep their windows. They come back before the rows do: a
            // failure here leaves the pass cancelled, so the next Create still sees what to match.
            // A live pass (forced Create) has nothing to restore.
            // Untrusted: nothing from the request - ids and times come from the prepared read above
            // and reach SQL only through prepare(). A guest cancelled on its own stays cancelled.
            if(!empty($oExistsResult->deleted) && $wpdb->query($wpdb->prepare(
                'UPDATE %i s INNER JOIN %i p ON p.nano_id = s.nano_id_fk AND p.deleted = s.deleted
                SET s.deleted = NULL, s.updated = %s
                WHERE ((p.nano_id = %s AND p.deleted = %s) OR p.parent_nano_id_fk = %s) AND p.manual_cancelled_at IS NULL',
                $sPassStatisticTableName, $sPassTableName, $sCurrentDatetime, $oExistsResult->nano_id, $oExistsResult->deleted, $oExistsResult->nano_id
            )) === false)
            {
                return array('sMessage' => __('Check-ins could not be restored; press Create to retry this line.', 'tickets-passes-for-woocommerce'), 'bStatus' => false);
            }
            $sUpdatePassSQL 		        = $wpdb->prepare('	UPDATE %i
                                                                    SET deleted = null, updated = %s
                                                                    WHERE (nano_id = %s OR parent_nano_id_fk = %s) AND manual_cancelled_at IS NULL', $sPassTableName, $sCurrentDatetime, $oExistsResult->nano_id, $oExistsResult->nano_id);

            // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- $sUpdatePassSQL is the return value of $wpdb->prepare() above.
            if($wpdb->query($sUpdatePassSQL) === false)
            {
                return array('sMessage' => __('Pass restoration failed; press Create to retry this line.', 'tickets-passes-for-woocommerce'), 'bStatus' => false);
            }

            $aLiveIDs = $wpdb->get_col($wpdb->prepare(
                'SELECT nano_id FROM %i WHERE parent_nano_id_fk IS NULL AND product_id = %d AND order_id = %d AND order_line_id = %d AND deleted IS NULL;',
                $sPassTableName, $oOrderItem->get_product_id(), $iOrderID, $oOrderItem->get_id()
            ));
            if(!is_array($aLiveIDs) || $aLiveIDs !== array($oExistsResult->nano_id)
                || !$this->oFunctions->write_scanner_qr($iProductID, 'pass', $oExistsResult->nano_id))
            {
                return array('sMessage' => __('Pass restoration is incomplete; press Create to retry this line.', 'tickets-passes-for-woocommerce'), 'bStatus' => false);
            }
            $aGuestIDs = $wpdb->get_col($wpdb->prepare(
                'SELECT nano_id FROM %i WHERE parent_nano_id_fk = %s AND deleted IS NULL;',
                $sPassTableName, $oExistsResult->nano_id
            ));
            if(!is_array($aGuestIDs)) return array('sMessage' => __('Guest pass verification failed; press Create to retry this line.', 'tickets-passes-for-woocommerce'), 'bStatus' => false);
            foreach($aGuestIDs as $sGuestID)
            {
                if(!$this->oFunctions->write_scanner_qr($iProductID, 'guestpass', $sGuestID))
                {
                    return array('sMessage' => __('Guest pass QR generation failed; press Create to retry this line.', 'tickets-passes-for-woocommerce'), 'bStatus' => false);
                }
            }

            $oOrderItem->update_meta_data('tpfw_pass_id_1', $oExistsResult->nano_id);
            $this->oFunctions->add_issued_window_to_order_item_meta($oOrderItem, (string)$oExistsResult->valid_from, (string)$oExistsResult->valid_to);
            if($oOrderItem->save() === false) return array('sMessage' => __('Pass metadata could not be saved; press Create to retry this line.', 'tickets-passes-for-woocommerce'), 'bStatus' => false);
        }
        else
        {            
            $sGeneratedNanoID = $this->oFunctions->generateNanoId();
            $iUserID = $iCustomerID;
            $sGiftEmail = $oOrderItem->get_meta('tpfw_email');
            if(is_string($sGiftEmail) && filter_var($sGiftEmail, FILTER_VALIDATE_EMAIL) && $this->gift_recipient_allowed(wc_get_order($iOrderID)))
            {
                $oUser = $this->oFunctions->get_pass_user($sGiftEmail);
                if($oUser === false)
                {
                    return array('sMessage' => __('Could not create a customer account for the gifted pass recipient', 'tickets-passes-for-woocommerce'), 'bStatus' => false);
                }
                $iUserID = (int)$oUser['iUserID'];
                if(!$oUser['bUserExisted'])
                {
                    // A failed issuance can be retried after the account was created. Keep
                    // the welcome-template choice so the recipient still gets a setup link.
                    $oOrderItem->update_meta_data('_tpfw_gift_new_account_id', $iUserID);
                    if($oOrderItem->save() === false)
                    {
                        return array('sMessage' => __('Gift recipient account state could not be saved; press Create to retry.', 'tickets-passes-for-woocommerce'), 'bStatus' => false);
                    }
                }
            }

            $sStartDate = $this->oFunctions->get_activation_time($iOrderID);
            // The shop-set date checkout froze on the line wins over the product's current one, as in
            // create_ticket(). Untrusted line meta: an unparseable value falls through to the product.
            $iLinePredefinedDate = strtotime((string)$oOrderItem->get_meta('tpfw_predefined_date'));
            if($iLinePredefinedDate !== false)
            {
                $sStartDate = gmdate('Y-m-d H:i:s', $iLinePredefinedDate);
            }
            elseif(get_post_meta($oOrderItem->get_product_id(), '_tpfw_pass_predefined_start_date_enable', true) == 'yes')
            {                
                $sStartDate = gmdate('Y-m-d H:i:s', strtotime(get_post_meta($oOrderItem->get_product_id(), '_tpfw_pass_predefined_start_date', true)));
            }
            // A date the customer picked wins over both defaults - it is the one they were shown,
            // and it was written onto the order line at checkout.
            $sPickedStartDate = $oOrderItem->get_meta('tpfw_start_date');
            if(!empty($sPickedStartDate))
            {
                $sStartDate = gmdate('Y-m-d H:i:s', strtotime($sPickedStartDate));
            }
            $sEndDate = gmdate('Y-m-d H:i:s', (strtotime($sStartDate)+(int)$iProductValidDuration));
            
            $oCreatePassPrepared = $wpdb->prepare(
                'INSERT INTO %i (nano_id, product_id, user_id, user_payer_id, order_id, order_line_id, firstname, lastname, valid_duration, valid_from, valid_to, max_uses, created, updated)
                VALUES (%s, %d,  %d, %d, %d, %d, %s, %s, %d, %s, %s, %d, %s, %s);',
                array(
				$wpdb->prefix . 'tpfw_pass', 
                    $sGeneratedNanoID, 
                    $oOrderItem->get_product_id(), 
                    $iUserID, 
                    $iCustomerID, 
                    $iOrderID, 
                    $oOrderItem->get_id(), 
                    $oOrderItem->get_meta('tpfw_firstname'), 
                    $oOrderItem->get_meta('tpfw_lastname'), 
                    $iProductValidDuration, 
                    $sStartDate,
                    $sEndDate,
                    $iPassMaxUses,
                    current_time('mysql'),
                    current_time('mysql'),                
                )            
            );        
            // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- $oCreatePassPrepared is the return value of $wpdb->prepare() above.
            if($wpdb->query($oCreatePassPrepared) === false)
            {
                // A row that was never written must not get a nano id on the line or a QR code.
                return array(
                    'sMessage' => __('The pass could not be written to the database - nothing was issued for this line', 'tickets-passes-for-woocommerce'),
                    'bStatus'  => false,
                );
            }

            $aLiveIDs = $wpdb->get_col($wpdb->prepare(
                'SELECT nano_id FROM %i WHERE parent_nano_id_fk IS NULL AND product_id = %d AND order_id = %d AND order_line_id = %d AND deleted IS NULL;',
                $wpdb->prefix . 'tpfw_pass', $oOrderItem->get_product_id(), $iOrderID, $oOrderItem->get_id()
            ));
            if(!is_array($aLiveIDs) || $aLiveIDs !== array($sGeneratedNanoID)
                || !$this->oFunctions->write_scanner_qr($oOrderItem->get_product_id(), 'pass', $sGeneratedNanoID))
            {
                return array('sMessage' => __('Pass QR or row verification failed; press Create to retry this line.', 'tickets-passes-for-woocommerce'), 'bStatus' => false);
            }
            $oOrderItem->update_meta_data('tpfw_pass_id_1', $sGeneratedNanoID);
            $this->oFunctions->add_issued_window_to_order_item_meta($oOrderItem, $sStartDate, $sEndDate);
            if($oOrderItem->save() === false) return array('sMessage' => __('Pass metadata could not be saved; press Create to retry this line.', 'tickets-passes-for-woocommerce'), 'bStatus' => false);
        }

    
        
        $bNotified = $this->maybe_send_gift_notification($iOrderID, $oOrderItem, $oOrderItem->get_meta('tpfw_pass_id_1'));
        if(!$bNotified) $this->queue_gift_notification($iOrderID, $oOrderItem->get_id());

        return array(
            'sMessage' => $bNotified
                ? __('Pass(\'s) for order line created', 'tickets-passes-for-woocommerce')
                : __('Pass issued; gift notification is queued for retry', 'tickets-passes-for-woocommerce'),
            'bStatus' => true,
        );    
    }

    /**
     * Whether a gift email on this order may pick the pass holder: create their account, attach
     * the pass to it and email them. An anonymous free order (guest checkout, nothing paid) could
     * otherwise open accounts and send shop emails for any address; its pass stays with the buyer.
     *
     * @param WC_Order|false $oOrder
     * @return bool
     */
    private function gift_recipient_allowed($oOrder)
    {
        return $oOrder && ((int)$oOrder->get_user_id() > 0 || (float)$oOrder->get_total() > 0);
    }

    /**
     * Send only after the pass row, QR and order-line ID have all been saved.
     *
     * @param int          $iOrderID   Order id the pass line belongs to.
     * @param WC_Order_Item $oOrderItem Order line carrying the gift email and pass meta.
     * @param string       $sNanoID    Pass nano id to embed in the email.
     * @return bool True once sent (or when no notification is due), false to retry later.
     */
    private function maybe_send_gift_notification($iOrderID, $oOrderItem, $sNanoID)
    {
        $sEmail = $oOrderItem->get_meta('tpfw_email');
        if(!is_string($sEmail) || !filter_var($sEmail, FILTER_VALIDATE_EMAIL)) return true;
        if($oOrderItem->get_meta('_tpfw_gift_notification_sent') === $sNanoID) return true;

        $oOrder = wc_get_order($iOrderID);
        if($oOrder && !$this->gift_recipient_allowed($oOrder)) return true;
        $oRecipient = get_user_by('email', $sEmail);
        if(!$oOrder || !$oRecipient) return false;
        $oBuyer = get_user_by('ID', $oOrder->get_user_id());
        if($oBuyer && strcasecmp($sEmail, $oBuyer->user_email) === 0) return true;

        $bNewAccount = (int)$oOrderItem->get_meta('_tpfw_gift_new_account_id') === (int)$oRecipient->ID;
        // In the site's language, whoever completed the order. Only a switch that happened is undone:
        // restoring after a no-op would end a switch some other code made.
        $bSwitched = switch_to_locale(get_locale());
        try
        {
            $sTemplate = $bNewAccount ? 'gifted_pass_email_new_user' : 'gifted_pass_email_existing_user';
            $sSubject = $this->oFunctions->get_email_setting($sTemplate, 'subject');
            $sMessage = $this->oFunctions->get_email_setting($sTemplate, 'message');
            if(!$sSubject || !$sMessage) return true;

            if($bNewAccount)
            {
                $mResetKey = get_password_reset_key($oRecipient);
                $sPasswordURL = is_string($mResetKey)
                    ? network_site_url('wp-login.php?action=rp&key=' . rawurlencode($mResetKey) . '&login=' . rawurlencode($oRecipient->user_login), 'login')
                    : wp_lostpassword_url();
                $aReplacement = $this->oFunctions->gifted_pass_email_new_user_replacement($oOrder, $sNanoID, $oOrderItem->get_name(), $oOrderItem, $sEmail, $sPasswordURL);
            }
            else
            {
                $aReplacement = $this->oFunctions->gifted_pass_email_existing_user_replacement($oOrder, $sNanoID, $oOrderItem->get_name(), $oOrderItem);
            }
            // The message is HTML and keeps its escaped values; the subject is plain text, so its
            // values are decoded back from entities such as &#039; that WooCommerce's own
            // subject filter leaves untouched (it decodes without ENT_QUOTES).
            foreach($aReplacement as $sKey => $sValue)
            {
                $sSubject = str_replace($sKey, wp_specialchars_decode($sValue, ENT_QUOTES), $sSubject);
                $sMessage = str_replace($sKey, $sValue, $sMessage);
            }
            if(!$this->oFunctions->tpfw_custom_email($sEmail, $sSubject, wp_kses_post($sMessage), array('Content-Type: text/html; charset=UTF-8')))
            {
                return false;
            }
        }
        finally
        {
            if($bSwitched) { restore_previous_locale(); }
        }
        $oOrderItem->update_meta_data('_tpfw_gift_notification_sent', $sNanoID);
        $oOrderItem->save();
        return true;
    }

    /**
     * Schedules a single retry of the gift notification email, if one is not already pending.
     *
     * @param int $iOrderID Order id.
     * @param int $iLineID  Order line id.
     * @return void
     */
    private function queue_gift_notification($iOrderID, $iLineID)
    {
        $aArgs = array((int)$iOrderID, (int)$iLineID);
        if(!wp_next_scheduled('tpfw_retry_gift_pass_email', $aArgs))
        {
            wp_schedule_single_event(time() + 300, 'tpfw_retry_gift_pass_email', $aArgs);
        }
    }

    /**
     * Retry a mailer failure; check the durable entitlement again before sending.
     *
     * Untrusted: nothing user-supplied - cron args are cast to int, the item must belong to the
     * order, and the pass row is re-checked via prepare(). After the fifth failed attempt the
     * order gets a note and the WooCommerce log an entry, so staff can resend by hand. Neither holds
     * the recipient's address: no privacy erasure reaches them.
     *
     * @param int $iOrderID Order id from the scheduled event.
     * @param int $iLineID  Order line id from the scheduled event.
     * @return void
     */
    public function retry_gift_pass_email($iOrderID, $iLineID)
    {
        $iOrderID = (int)$iOrderID;
        $iLineID  = (int)$iLineID;
        $oOrder = wc_get_order($iOrderID);
        $oItem = $oOrder ? $oOrder->get_item($iLineID) : false;
        if(!$oItem) return;
        $sNanoID = $oItem->get_meta('tpfw_pass_id_1');
        if(!$sNanoID) return;
        $iAttempts = (int)$oItem->get_meta('_tpfw_gift_email_attempts');
        if($iAttempts >= 5) return;
        $oItem->update_meta_data('_tpfw_gift_email_attempts', $iAttempts + 1);
        $oItem->save();
        global $wpdb;
        $fnSend = function() use ($wpdb, $iOrderID, $iLineID, $oItem, $sNanoID)
        {
            // The pass must still be held by the gift recipient: once it has moved to another
            // account (or the holder was erased) the queued email would hand the QR to someone
            // who no longer owns it. Without a recipient account maybe_send_gift_notification()
            // sends nothing and only answers whether to retry, so it keeps that decision.
            $oRecipient = get_user_by('email', (string)$oItem->get_meta('tpfw_email'));
            if(!$oRecipient) return $this->maybe_send_gift_notification($iOrderID, $oItem, $sNanoID);
            $iLive = (int)$wpdb->get_var($wpdb->prepare(
                'SELECT COUNT(*) FROM %i WHERE nano_id = %s AND product_id = %d AND order_id = %d AND order_line_id = %d AND user_id = %d AND deleted IS NULL;',
                $wpdb->prefix . 'tpfw_pass', $sNanoID, $oItem->get_product_id(), $iOrderID, $iLineID, (int)$oRecipient->ID
            ));
            if($iLive !== 1) return true;
            if(!file_exists($this->oFunctions->get_qr_upload_dir() . $sNanoID . '.webp')
                && !$this->oFunctions->write_scanner_qr($oItem->get_product_id(), 'pass', $sNanoID)) return false;
            if(!file_exists($this->oFunctions->get_qr_upload_dir() . $sNanoID . '.webp')) return false;
            return $this->maybe_send_gift_notification($iOrderID, $oItem, $sNanoID);
        };
        list($bRan, $bSent) = $this->oFunctions->with_named_lock($wpdb, 'tpfw_issue_' . (int)$iLineID, $fnSend, true);
        if($bRan && $bSent) return;
        if($iAttempts + 1 < 5)
        {
            $this->queue_gift_notification($iOrderID, $iLineID);
            return;
        }
        $oOrder->add_order_note(sprintf(
            /* translators: %s: pass id. */
            __('The gift email for pass %s could not be sent after 5 retries. The recipient\'s address is on the order line. Resend it from the Passes screen.', 'tickets-passes-for-woocommerce'),
            $sNanoID
        ));
        $oOrder->save();
        if(function_exists('wc_get_logger'))
        {
            wc_get_logger()->error(
                wp_json_encode(array('event' => 'gift_pass_email_failed', 'order_id' => $iOrderID, 'line_id' => $iLineID, 'nano_id' => $sNanoID)),
                array('source' => 'tickets-passes-for-woocommerce')
            );
        }
    }

    /**
     * Soft deletes a pass, its guest passes and all their check-in records, and removes the QR files.
     *
     * Safe to call repeatedly - an already-cancelled line matches nothing and returns early.
     *
     * Untrusted: nothing user-supplied - ids come from the order; they reach SQL only via prepare().
     *
     * @param int           $iOrderID    Order id.
     * @param int           $iCustomerID Unused - kept for the cancel_entry()/shrink_entry() signature.
     * @param WC_Order_Item $oOrderItem  The line item being cancelled.
     * @return array{sMessage:string,bStatus:bool} Result suitable for an order note.
     */
    public function cancel_annual_pass($iOrderID, $iCustomerID, $oOrderItem)
    {
        global $wpdb;
        // No user predicate. A pass belongs to an order line; user_id is the (gift) holder and
        // user_payer_id the customer at issue time, and the order's customer can change after
        // that (WooCommerce links guest orders to accounts, admins reassign orders). Matching on
        // either left the pass and its guest passes live and reported "already cancelled".
        // Guest passes follow via parent_nano_id_fk below.
        $oExistsPrepared = $wpdb->prepare(
            'SELECT * FROM %i WHERE parent_nano_id_fk IS NULL AND product_id = %d AND order_id = %d AND order_line_id = %d;',
            array(
				$wpdb->prefix . 'tpfw_pass',
                $oOrderItem->get_product_id(),
                $iOrderID,
                $oOrderItem->get_id()
            )
        );
		
        // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- $oExistsPrepared is the return value of $wpdb->prepare() above.
        $oExistsResult = $wpdb->get_results($oExistsPrepared);
		// A failed read comes back as an empty array, not false - see cancel_ticket().
		if(!is_array($oExistsResult) || !empty($wpdb->last_error))
			return array('sMessage' => __('Passes could not be loaded for cancellation.', 'tickets-passes-for-woocommerce'), 'bStatus' => false);
		
        if(empty($oExistsResult))
        {
            return array(
                'sMessage' => __('Pass for this order line already seems to be cancelled', 'tickets-passes-for-woocommerce'),
                'bStatus' => true,
                'bNoop' => true,
            );
        }

        
		
        $iQuantity                     = 0;
        $oOrder                        = wc_get_order($iOrderID);
        $sCurrentDatetime              = current_time('mysql');
        $sPassTableName          = $wpdb->prefix . "tpfw_pass";
        $sPassStatisticTableName = $wpdb->prefix . "tpfw_pass_stats";
        $sGuestPassStatisticTableName  = $sPassStatisticTableName;
        $bAnyChanged = false;
        foreach($oExistsResult as $iExistResultKey => $oExistResult)
        {
            $aGuestIDs = $wpdb->get_col($wpdb->prepare('SELECT nano_id FROM %i WHERE parent_nano_id_fk = %s', $sPassTableName, $oExistResult->nano_id));
            if(!is_array($aGuestIDs) || !empty($wpdb->last_error))
                return array('sMessage' => __('Guest passes could not be loaded for cancellation.', 'tickets-passes-for-woocommerce'), 'bStatus' => false);
            $sUpdatePassSQL 	= $wpdb->prepare('	UPDATE %i
                                SET deleted = %s, updated = %s
                                WHERE (nano_id = %s OR parent_nano_id_fk = %s) AND deleted IS NULL', $sPassTableName, $sCurrentDatetime, $sCurrentDatetime, $oExistResult->nano_id, $oExistResult->nano_id);
            // Under the check-in lock of the pass and each guest pass - see
            // TPFW_Functions::with_checkin_locks(). A busy code fails the line for a retry.
            list($bRan, $iChanged) = $this->oFunctions->with_checkin_locks($wpdb, array_merge(array($oExistResult->nano_id), $aGuestIDs), function() use ($wpdb, $sUpdatePassSQL)
            {
                // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- $sUpdatePassSQL is the return value of $wpdb->prepare() above.
                return $wpdb->query($sUpdatePassSQL);
            });
            if(!$bRan || $iChanged === false)
                return array('sMessage' => __('Pass cancellation could not be saved. Retry this line.', 'tickets-passes-for-woocommerce'), 'bStatus' => false, 'bRetry' => !$bRan);
            if($iChanged > 0) $bAnyChanged = true;

            // The check-ins get the time stored on their own pass row, not this attempt's: on a retry
            // that row was cancelled earlier, and create_pass() gives back only matching times.
            $sPassStatisticUpdateSQL 		= $wpdb->prepare('	UPDATE %i
                                                SET deleted = (SELECT p.deleted FROM %i p WHERE p.nano_id = nano_id_fk), updated = %s
                                                WHERE nano_id_fk = %s AND deleted IS NULL', $sPassStatisticTableName, $sPassTableName, $sCurrentDatetime, $oExistResult->nano_id);
            // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- $sPassStatisticUpdateSQL is the return value of $wpdb->prepare() above.
            if($wpdb->query($sPassStatisticUpdateSQL) === false)
                return array('sMessage' => __('Pass check-ins could not be cancelled. Retry this line.', 'tickets-passes-for-woocommerce'), 'bStatus' => false);

            $sGuestPassStatisticUpdateSQL 		= $wpdb->prepare('	UPDATE %i
                                                SET deleted = (SELECT p.deleted FROM %i p WHERE p.nano_id = nano_id_fk), updated = %s
                                                WHERE nano_id_fk IN (SELECT nano_id FROM %i WHERE parent_nano_id_fk = %s) AND deleted IS NULL', $sGuestPassStatisticTableName, $sPassTableName, $sCurrentDatetime, $sPassTableName, $oExistResult->nano_id);
            // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- $sGuestPassStatisticUpdateSQL is the return value of $wpdb->prepare() above.
            if($wpdb->query($sGuestPassStatisticUpdateSQL) === false)
                return array('sMessage' => __('Guest pass check-ins could not be cancelled. Retry this line.', 'tickets-passes-for-woocommerce'), 'bStatus' => false);

            $this->oFunctions->delete_qr_code($oExistResult->nano_id);
			foreach($aGuestIDs as $sGuestID) $this->oFunctions->delete_guest_qr_code($sGuestID);
			$iQuantity++;			
			$oOrderItem->delete_meta_data('tpfw_pass_id_'.$iQuantity);
			if($oOrderItem->save() === false)
				return array('sMessage' => __('Pass cancelled but order-line metadata could not be saved. Retry.', 'tickets-passes-for-woocommerce'), 'bStatus' => false);
			if($oOrder && $iChanged > 0)
			{
				$oOrder->add_order_note(sprintf(
					/* translators: %s: nano id */
					__('Pass with ID: %s cancelled from order', 'tickets-passes-for-woocommerce'),
					$oExistResult->nano_id
				));
				$oOrder->save();
			}
        }

        return array(
            'sMessage' => $bAnyChanged
                ? __('All related passes have been cancelled', 'tickets-passes-for-woocommerce')
                : __('Pass was already cancelled', 'tickets-passes-for-woocommerce'),
            'bStatus' => true,
            'bNoop' => !$bAnyChanged,
        );
    }

    /**
     * Forces passes to be sold individually so the cart shows no quantity stepper.
     *
     * Each person is already their own cart line, so a quantity above one there would silently
     * create passes with no name attached to them.
     *
     * @param bool       $return  Whether WooCommerce already considers the product sold individually.
     * @param WC_Product $product Product being tested.
     * @return bool True for passes in a cart context, otherwise the incoming value.
     */
    public function wc_force_pass_sold_individually($return, $product)
    {
        // is_cart() alone only covers the classic Cart page - the Mini Cart drawer and
        // Cart/Checkout blocks fetch cart data via the Store API instead, so quantity
        // there was never actually blocked. is_wc_cart_request() covers both.
        if($this->oFunctions->is_wc_cart_request() && is_a($product, 'TPFW_Product_Pass')) { return true; }
        return $return;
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
        return $this->create_pass($iOrderID, $iCustomerID, $oOrderItem);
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
        return $this->cancel_annual_pass($iOrderID, $iCustomerID, $oOrderItem);
    }

    /**
     * A line issues one pass, so it is kept while any of the line is unrefunded (a quantity
     * above 1 comes from an admin edit) and fully cancelled, guest passes and QR files with it,
     * once none is.
     *
     * @param int           $iOrderID    Order id.
     * @param int           $iCustomerID Purchasing customer's user id.
     * @param WC_Order_Item $oOrderItem  Line item being processed.
     * @param int           $iTarget     Unrefunded quantity left on the line.
     * @return array{sMessage:string,bStatus:bool}
     */
    protected function shrink_entry($iOrderID, $iCustomerID, $oOrderItem, $iTarget)
    {
        if((int)$iTarget > 0)
            return array('sMessage' => __('Refund noted; the pass stays valid while part of its line is unrefunded', 'tickets-passes-for-woocommerce'), 'bStatus' => true, 'bNoop' => true);
        return $this->cancel_annual_pass($iOrderID, $iCustomerID, $oOrderItem);
    }

	/**
	 * Copies the person's name and optional email from the cart item onto the order line item.
	 *
	 * This is what survives into the order, and what create_pass() later reads to decide who the
	 * pass belongs to.
	 *
	 * @param WC_Order_Item_Product $item          Order line being built.
	 * @param string                $cart_item_key Cart item key.
	 * @param array                 $values        Cart item data.
	 * @param WC_Order              $order         Order being created.
	 * @return void
	 */
	public function tpfw_add_pass_meta_to_order_line($item, $cart_item_key, $values, $order) 
	{
        $oProduct     = wc_get_product($item->get_product_id());
        if(is_a($oProduct, 'TPFW_Product_Pass'))
        {
			if(!empty($values['email']) && isset($values['email']) && $values['email'] != "") 
			{
				$item->update_meta_data('tpfw_email', sanitize_email($values['email']));                
			}

            if(!empty($values['firstname']) && isset($values['firstname']) && $values['firstname'] != "") 
			{
				$item->update_meta_data('tpfw_firstname', sanitize_text_field($values['firstname']));                
			}

            if(!empty($values['lastname']) && isset($values['lastname']) && $values['lastname'] != "") 
			{
				$item->update_meta_data('tpfw_lastname', sanitize_text_field($values['lastname']));                
			}

			if(!empty($values['tpfw_predefined_date']))
			{
				$item->update_meta_data('tpfw_predefined_date', sanitize_text_field($values['tpfw_predefined_date']));
				$this->oFunctions->add_valid_to_order_item_meta($item, $values['tpfw_predefined_date'], '_tpfw_pass_valid_duration');
			}
			if(!empty($values['tpfw_start_date']))
			{
				$item->update_meta_data('tpfw_start_date', sanitize_text_field($values['tpfw_start_date']));
				$this->oFunctions->add_valid_to_order_item_meta($item, $values['tpfw_start_date'], '_tpfw_pass_valid_duration');
			}
        }
    } 

    
    /**
     * Server-side add-to-cart checks for a pass.
     *
     * Runs before WooCommerce writes anything to the cart, so a refusal here leaves the cart
     * untouched - unlike tpfw_annual_pass_add_to_cart_action(), which fires after the line
     * already exists. Checks, in order: the sales window (the buy button is hidden outside it,
     * but a direct POST is not), that every one of the requested persons has a first and last
     * name (and an email where the email toggle is on), and - when the customer picks the start
     * date - that a valid date inside the offered range was posted.
     *
     * @param bool $passed           Whether validation has passed so far.
     * @param int  $product_id       Product being added.
     * @param int  $request_quantity Quantity WooCommerce intends to add.
     * @return bool False to block the add-to-cart, otherwise the incoming value.
     */
    public function tpfw_pass_add_to_cart_validation($passed, $product_id, $request_quantity)
    {
        $oProduct = wc_get_product($product_id);
        if(!is_a($oProduct, 'TPFW_Product_Pass')) return $passed;

        // The per-person lines added by tpfw_annual_pass_add_to_cart_action() come back through
        // this filter too; they carry no persons[] and have already been checked.
        if($this->bSplittingCart) return $passed;

        if(get_post_meta($product_id, '_tpfw_pass_sales_timespan_enable', true) == 'yes'
            && !$this->oFunctions->is_within_sales_window(get_post_meta($product_id, '_tpfw_pass_sales_timespan_start', true), get_post_meta($product_id, '_tpfw_pass_sales_timespan_end', true)))
        {
            wc_add_notice(__('This product is not available for purchase right now.', 'tickets-passes-for-woocommerce'), 'error');
            return false;
        }

        // phpcs:ignore WordPress.Security.NonceVerification.Missing -- add-to-cart is a public storefront POST that WooCommerce does not nonce-protect; this only reads the posted roster.
        $aPersons = map_deep(wp_unslash($_POST['persons'] ?? array()), 'sanitize_text_field');
        if(!is_array($aPersons) || count($aPersons) != max(1, absint($request_quantity)))
        {
            wc_add_notice(__('Please enter a name for every person on this pass.', 'tickets-passes-for-woocommerce'), 'error');
            return false;
        }
        // Untrusted: map_deep() keeps the posted shape, so persons[1][firstname][]=x arrives as an
        // array, and trim()/is_email() on an array throw a TypeError (a 500). is_string() first.
        foreach($aPersons as $aPerson)
        {
            if(!is_array($aPerson) || !is_string($aPerson['firstname'] ?? null) || !is_string($aPerson['lastname'] ?? null)
                || trim($aPerson['firstname']) === '' || trim($aPerson['lastname']) === '')
            {
                wc_add_notice(__('Please enter a first and last name for every person on this pass.', 'tickets-passes-for-woocommerce'), 'error');
                return false;
            }
            // Checked the way issuance checks it (FILTER_VALIDATE_EMAIL on the sanitized value):
            // is_email() alone accepts addresses like a..b@x.com that issuance then drops silently.
            if(isset($aPerson['emailchecked']) && (!is_string($aPerson['email'] ?? null) || !is_email($aPerson['email'])
                || !filter_var(sanitize_email($aPerson['email']), FILTER_VALIDATE_EMAIL)))
            {
                wc_add_notice(__('Please enter a valid email address for every person you chose to email.', 'tickets-passes-for-woocommerce'), 'error');
                return false;
            }
        }

        if(get_post_meta($product_id, '_tpfw_pass_user_start_date_enable', true) != 'yes') return $passed;

        // phpcs:ignore WordPress.Security.NonceVerification.Missing -- add-to-cart is a public storefront POST that WooCommerce does not nonce-protect; this only reads the posted date.
        $sStartDate = sanitize_text_field(wp_unslash($_POST['tpfw-start-date'] ?? ''));
        if(!$this->oFunctions->is_valid_ymd($sStartDate))
        {
            wc_add_notice(__('Please pick a start date before adding this to the cart.', 'tickets-passes-for-woocommerce'), 'error');
            return false;
        }

        if(!$this->is_offered_start_date($product_id, $sStartDate))
        {
            wc_add_notice(__('Please pick a date within the dates offered for this pass.', 'tickets-passes-for-woocommerce'), 'error');
            return false;
        }

        return $passed;
    }


    /**
     * Whether a customer-picked start date is a real Y-m-d inside the range the pass offers today.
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
        $sMinDate = get_post_meta($iProductID, '_tpfw_pass_user_start_date_min', true);
        $sMaxDate = get_post_meta($iProductID, '_tpfw_pass_user_start_date_max', true);
        $sToday   = gmdate('Y-m-d', current_time('timestamp'));
        if($sMinDate == '' || $sMinDate < $sToday) $sMinDate = $sToday;

        return $sStartDate >= $sMinDate && ($sMaxDate == '' || $sStartDate <= $sMaxDate);
    }


    /**
     * Blocks checkout for a pass line whose sales window has closed, or whose customer-picked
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
    public function tpfw_revalidate_pass_cart_items()
    {
        if(is_null(WC()->cart)) return;
        foreach(WC()->cart->get_cart() as $aCartItem)
        {
            $oProduct = $aCartItem['data'] ?? null;
            if(!is_a($oProduct, 'TPFW_Product_Pass')) continue;
            $iProductID = (int)($aCartItem['product_id'] ?? 0);
            // Shown the way WooCommerce's own cart notices show product names; both checkouts
            // pass notices through their own HTML filter on output.
            $sName      = $oProduct->get_name();

            // The second test: the shop-set date this line froze has run out, though the product may have been re-dated since.
            if((get_post_meta($iProductID, '_tpfw_pass_sales_timespan_enable', true) == 'yes'
                && !$this->oFunctions->is_within_sales_window(get_post_meta($iProductID, '_tpfw_pass_sales_timespan_start', true), get_post_meta($iProductID, '_tpfw_pass_sales_timespan_end', true)))
                || (empty($aCartItem['tpfw_start_date']) && $this->window_has_passed($iProductID, $aCartItem['tpfw_predefined_date'] ?? '')))
            {
                /* translators: %s: product name */
                wc_add_notice(sprintf(__('%s is no longer on sale. Remove it from the cart to continue.', 'tickets-passes-for-woocommerce'), $sName), 'error');
                continue;
            }

            // One pass per line, issued to a named holder: create_pass() mints a single pass and
            // prints these names, so a tampered quantity or a nameless line would be paid for wrongly.
            if((int)($aCartItem['quantity'] ?? 1) !== 1
                || !is_string($aCartItem['firstname'] ?? null) || trim($aCartItem['firstname']) === ''
                || !is_string($aCartItem['lastname'] ?? null) || trim($aCartItem['lastname']) === '')
            {
                /* translators: %s: product name */
                wc_add_notice(sprintf(__('%s needs exactly one pass with the holder\'s first and last name. Remove it from the cart and add it again.', 'tickets-passes-for-woocommerce'), $sName), 'error');
                continue;
            }

            // Switched to "customer picks the date" after this line was added: it has no date to issue for.
            if(empty($aCartItem['tpfw_start_date']) && get_post_meta($iProductID, '_tpfw_pass_user_start_date_enable', true) == 'yes')
            {
                /* translators: %s: product name */
                wc_add_notice(sprintf(__('%s now needs a start date. Remove it from the cart and add it again with a date.', 'tickets-passes-for-woocommerce'), $sName), 'error');
                continue;
            }

            // Same empty() test the order line uses, so every date that would reach the pass is checked.
            if(!empty($aCartItem['tpfw_start_date']) && !$this->is_offered_start_date($iProductID, $aCartItem['tpfw_start_date']))
            {
                /* translators: %s: product name */
                wc_add_notice(sprintf(__('The start date picked for %s is no longer available. Remove it from the cart and pick another date.', 'tickets-passes-for-woocommerce'), $sName), 'error');
            }
        }
    }

/**
     * Splits one "add to cart" of N passes into N single-quantity cart lines, one per named person.
     *
     * The product page collects a name (and optionally an email) per person; this replaces the
     * original cart item with one line per person so each pass carries its own holder details.
     * A unique_key is added to every line to stop WooCommerce merging them back together.
     *
     * @param string $cart_id          Cart item key of the line just added.
     * @param int    $product_id       Product added.
     * @param int    $request_quantity Quantity requested, which must match the number of person rows.
     * @param int    $variation_id     Variation id (unused for passes).
     * @param array  $variation        Variation attributes (unused for passes).
     * @param array  $cart_item_data   Custom cart item data.
     * @return void
     */
    public function tpfw_annual_pass_add_to_cart_action($cart_id, $product_id, $request_quantity, $variation_id, $variation, $cart_item_data )
    {
        $oCart        = WC()->cart;
        $oProduct     = wc_get_product($product_id);
        if(!is_a($oProduct, 'TPFW_Product_Pass')) return;
        if(is_admin() && !defined('DOING_AJAX')) return;
        // The per-person add_to_cart() calls below re-fire this same hook. The flag is what
        // stops the recursion; did_action() counting (the old guard) also tripped whenever any
        // other plugin had added to the cart earlier in the same request, which left the
        // original unnamed quantity-N line in place.
        if($this->bSplittingCart) return;

        // The roster was validated in tpfw_pass_add_to_cart_validation() before the cart was
        // touched; what is left here is the split itself.
        // phpcs:ignore WordPress.Security.NonceVerification.Missing -- add-to-cart is a public storefront POST that WooCommerce does not nonce-protect; this only reads the posted roster.
        $aPersons = map_deep(wp_unslash($_POST['persons'] ?? array()), 'sanitize_text_field');
        if(!is_array($aPersons) || empty($aPersons)) return;

        // The same picked date applies to every person on this add-to-cart, so read it once.
        // phpcs:ignore WordPress.Security.NonceVerification.Missing -- add-to-cart is a public storefront POST that WooCommerce does not nonce-protect; this only reads the posted date.
        // Only when the customer picks the date: validation skips the field otherwise, so a
        // posted date would override the shop's fixed or purchase-time start unchecked.
        $sCustomerStartDate = get_post_meta($product_id, '_tpfw_pass_user_start_date_enable', true) == 'yes'
            ? sanitize_text_field(wp_unslash($_POST['tpfw-start-date'] ?? '')) : '';
        // A shop-set date is fixed now, as Y-m-d, like the ticket's (see tpfw_ticket_add_to_cart_action()),
        // so a product re-dated before payment does not move a pass already bought.
        $sPredefinedDate = '';
        if(get_post_meta($product_id, '_tpfw_pass_predefined_start_date_enable', true) == 'yes')
        {
            $iPredefined = strtotime(get_post_meta($product_id, '_tpfw_pass_predefined_start_date', true));
            if($iPredefined !== false) $sPredefinedDate = gmdate('Y-m-d', $iPredefined);
        }

        // All or nothing. The unnamed quantity-N line goes first, so WooCommerce's stock check on
        // the per-person adds does not count it on top of them (that refused every add once stock
        // was under 2N). If any add is refused, the lines added so far go too and the throw makes
        // the outer add_to_cart() fail with a notice, leaving the cart as it was before this add
        // rather than empty or short with a success message.
        $this->bSplittingCart = true;
        try
        {
            $oCart->remove_cart_item($cart_id);
            $aAddedKeys = array();
            foreach($aPersons as $oPerson)
            {
                $aCartData = array(
                    'unique_key' => wp_generate_uuid4(),
                    'firstname'  => sanitize_text_field($oPerson['firstname'] ?? ''),
                    'lastname'   => sanitize_text_field($oPerson['lastname'] ?? ''),
                );
                if(isset($oPerson['emailchecked']))
                {
                    $aCartData['email'] = sanitize_email($oPerson['email'] ?? '');
                }
                if($sCustomerStartDate !== '') $aCartData['tpfw_start_date'] = $sCustomerStartDate;
                if($sPredefinedDate !== '')    $aCartData['tpfw_predefined_date'] = $sPredefinedDate;
                $mAddedKey = $oCart->add_to_cart($product_id, 1, $variation_id, array(), $aCartData);
                if($mAddedKey === false)
                {
                    foreach($aAddedKeys as $sAddedKey) $oCart->remove_cart_item($sAddedKey);
                    // WC_Cart::add_to_cart() turns a thrown message into a notice and refuses the add.
                    throw new Exception(esc_html__('The passes could not be added to the cart. Please try again.', 'tickets-passes-for-woocommerce'));
                }
                $aAddedKeys[] = $mAddedKey;
            }
        }
        finally
        {
            $this->bSplittingCart = false;
        }
    }

    /**
     * Shows the pass holder's name, email and validity window as line item meta in the cart.
     *
     * @param array $item_data      Meta rows already queued for display.
     * @param array $cart_item_data The cart item.
     * @return array Item data with the pass details appended for pass products.
     */
    public function tpfw_cart_display_meta_data($item_data, $cart_item_data) 
    {                
        if(isset($cart_item_data['product_id']))
        {
            $oProduct     = wc_get_product($cart_item_data['product_id']);    
        }
        if(!empty($oProduct) && $oProduct != null && is_a($oProduct, 'TPFW_Product_Pass'))
        {
            if(isset($cart_item_data['firstname']) && isset($cart_item_data['lastname']) && (string)$cart_item_data['firstname'] !== '' && (string)$cart_item_data['lastname'] !== '')
            {
                $item_data[] = array(
                    'key'   => __('Name', 'tickets-passes-for-woocommerce'),
                    'value' => wc_clean($cart_item_data['firstname']) . ' ' . wc_clean($cart_item_data['lastname']),
                );
            }                        
            if(isset($cart_item_data['email']))
            {
                $item_data[] = array(
                    'key'   => __('Email', 'tickets-passes-for-woocommerce'),
                    'value' => wc_clean($cart_item_data['email']),
                );
            }

            $sDateTimeFormat    = $this->oFunctions->get_datetime_format('date');
            // Site-local, like the current_time('mysql') the issued row is stamped with.
            $iStart = current_time('timestamp');
            // The date fixed at add-to-cart is the one the order will carry; the product's is for older cart lines.
            if(!empty($cart_item_data['tpfw_predefined_date']) && strtotime($cart_item_data['tpfw_predefined_date']) !== false)
            {
                $iStart = strtotime($cart_item_data['tpfw_predefined_date']);
            }
            elseif(get_post_meta($cart_item_data['product_id'], '_tpfw_pass_predefined_start_date_enable', true) == 'yes')
            {
                $iParsed = strtotime(get_post_meta($cart_item_data['product_id'], '_tpfw_pass_predefined_start_date', true));
                if($iParsed !== false) $iStart = $iParsed;
            }
            // A date the customer picked wins over both defaults - it is the one they were shown.
            if(!empty($cart_item_data['tpfw_start_date']))
            {
                $iParsed = strtotime($cart_item_data['tpfw_start_date']);
                if($iParsed !== false) $iStart = $iParsed;
            }
            $sStartDate = gmdate($sDateTimeFormat, $iStart);
            $sEndDate = $this->oFunctions->format_last_valid_date($iStart, (int)get_post_meta($cart_item_data['product_id'], '_tpfw_pass_valid_duration', true));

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
     * The people to print on the product page: one empty row, or everyone just posted when that
     * post was refused, so a party of six is not typed again for one bad address.
     *
     * Untrusted: $_POST['persons'], any shape. Rows are renumbered, so a posted key is never
     * printed; only strings are taken, through sanitize_text_field(); the page escapes them.
     *
     * @return array List of firstname, lastname, email (strings) and bEmail (bool).
     */
    private function roster_rows()
    {
        $aRows = array();
        // Without a redirect the page also comes back in the POST that did add the pass; start afresh then.
        // phpcs:ignore WordPress.Security.NonceVerification.Missing -- add-to-cart is a public storefront POST that WooCommerce does not nonce-protect; this only prints the posted roster back.
        $aPersons = did_action('woocommerce_add_to_cart') ? array() : map_deep(wp_unslash($_POST['persons'] ?? array()), 'sanitize_text_field');
        foreach(is_array($aPersons) ? $aPersons : array() as $aPerson)
        {
            if(!is_array($aPerson)) continue;
            $aRow = array('bEmail' => is_string($aPerson['emailchecked'] ?? null));
            foreach(array('firstname', 'lastname', 'email') as $sKey) $aRow[$sKey] = is_string($aPerson[$sKey] ?? null) ? $aPerson[$sKey] : '';
            $aRows[] = $aRow;
        }
        return $aRows ? $aRows : array(array('firstname' => '', 'lastname' => '', 'email' => '', 'bEmail' => false));
    }

    /**
     * Renders the per-person fields above the add-to-cart button on a pass product page.
     *
     * The inline script keeps the number of person rows in sync with the quantity input and
     * blocks submission until every visible row has a name (and a valid email where the "email
     * this person" box is ticked). Server side validation still runs in
     * tpfw_annual_pass_add_to_cart_action() - this is only there to save a round trip.
     *
     * Colours come from the plugin's general settings so the block matches the shop's theme.
     *
     * @return void
     */
    public function tpfw_pass_product_html()
	{
		global $post;
		if(is_product() && is_singular('product'))
		{
            $oProduct = wc_get_product($post->ID);        			
			if(is_a($oProduct, 'TPFW_Product_Pass'))
			{
				$sPassHintText = __('Add a name for each person this pass covers. To give someone their pass, add their email: it moves to their account.', 'tickets-passes-for-woocommerce');
				$aGeneralSettings    = get_option('tpfw_general_settings_options');
				if(isset($aGeneralSettings['sPassHintText']) && $aGeneralSettings['sPassHintText'] != '')
				{
					$sPassHintText = $aGeneralSettings['sPassHintText'];
				}

				$sColorAccent     = !empty($aGeneralSettings['sPassColorAccent'])     ? $aGeneralSettings['sPassColorAccent']     : '#000000';
				$sColorText       = !empty($aGeneralSettings['sPassColorText'])       ? $aGeneralSettings['sPassColorText']       : '#000000';
				$sColorBorder     = !empty($aGeneralSettings['sPassColorBorder'])     ? $aGeneralSettings['sPassColorBorder']     : '#000000';
				$sColorBackground = !empty($aGeneralSettings['sPassColorBackground']) ? $aGeneralSettings['sPassColorBackground'] : '#ffffff';
				$sColorHint       = !empty($aGeneralSettings['sPassColorHint'])       ? $aGeneralSettings['sPassColorHint']       : '#646970';
				$sColorAccentFg   = $this->oFunctions->get_contrast_text_color($sColorAccent);
				$sColorStyle      = sprintf(
					'--tpfw-accent:%s;--tpfw-accent-fg:%s;--tpfw-ink:%s;--tpfw-border:%s;--tpfw-bg:%s;--tpfw-hint:%s;',
					esc_attr($sColorAccent), esc_attr($sColorAccentFg), esc_attr($sColorText), esc_attr($sColorBorder), esc_attr($sColorBackground), esc_attr($sColorHint)
				);

				if(get_post_meta($post->ID, '_tpfw_pass_user_start_date_enable', true) == 'yes')
				{
					$this->oFunctions->render_customer_start_date_picker(
						$sColorStyle,
						__('Select a Start Date', 'tickets-passes-for-woocommerce'),
						__('Pick the date this pass should be valid from.', 'tickets-passes-for-woocommerce'),
						get_post_meta($post->ID, '_tpfw_pass_user_start_date_min', true),
						get_post_meta($post->ID, '_tpfw_pass_user_start_date_max', true)
					);
				}
				?>
				<div class="tpfw-season-passes tpfw-roster" data-count-one="<?php /* translators: %d: number of people on the pass. */ echo esc_attr__('%d person', 'tickets-passes-for-woocommerce'); ?>" data-count-many="<?php /* translators: %d: number of people on the pass. */ echo esc_attr__('%d people', 'tickets-passes-for-woocommerce'); ?>" style="<?php echo esc_attr($sColorStyle); ?>">
                    <div class="tpfw-roster-head">
                        <div>
                            <label><?php echo esc_html__('Passes', 'tickets-passes-for-woocommerce'); ?></label>
                            <p class="tpfw-roster-hint"><?php echo esc_html($sPassHintText); ?></p>
                        </div>
                        <?php /* Writes the WooCommerce quantity input below and lets its change handler do the rest, so the party size is set on the block it fills rather than under it. */ ?>
                        <div class="tpfw-stepper">
                            <button type="button" data-step="-1" aria-label="<?php echo esc_attr__('One fewer person', 'tickets-passes-for-woocommerce'); ?>">&minus;</button>
                            <span class="tpfw-stepper-value" data-tpfw-count>1</span>
                            <button type="button" data-step="1" aria-label="<?php echo esc_attr__('One more person', 'tickets-passes-for-woocommerce'); ?>">+</button>
                        </div>
                    </div>
                    <ul class="value tpfw-roster-list">
                        <?php foreach($this->roster_rows() as $iRow => $aRow) : ?>
                        <li class="season-pass-person tpfw-roster-row<?php echo $aRow['bEmail'] ? ' is-open' : ''; ?>">
                            <?php /* Number while the row is empty, initials once it is named - the row's whole status readout. */ ?>
                            <span class="tpfw-avatar" data-tpfw-avatar><?php echo (int)$iRow + 1; ?></span>
                            <div class="tpfw-namefield">
                                <input class="season-pass-person-firstname" name="persons[<?php echo (int)$iRow + 1; ?>][firstname]" type="text" value="<?php echo esc_attr($aRow['firstname']); ?>" placeholder="<?php echo esc_attr__('Firstname', 'tickets-passes-for-woocommerce'); ?>" aria-label="<?php echo esc_attr__('Firstname', 'tickets-passes-for-woocommerce'); ?>">
                                <input class="season-pass-person-lastname" name="persons[<?php echo (int)$iRow + 1; ?>][lastname]" type="text" value="<?php echo esc_attr($aRow['lastname']); ?>" placeholder="<?php echo esc_attr__('Lastname', 'tickets-passes-for-woocommerce'); ?>" aria-label="<?php echo esc_attr__('Lastname', 'tickets-passes-for-woocommerce'); ?>">
                            </div>
                            <div class="tpfw-rowtools">
                                <?php /* The checkbox stays in the form so the posted shape is unchanged - the button is only its label. */ ?>
                                <button type="button" class="tpfw-iconbtn season-pass-email-toggle<?php echo $aRow['bEmail'] ? ' is-on' : ''; ?>" aria-pressed="<?php echo $aRow['bEmail'] ? 'true' : 'false'; ?>" title="<?php echo esc_attr__('Email this person their own pass', 'tickets-passes-for-woocommerce'); ?>"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><rect x="2" y="4" width="20" height="16" rx="2"/><path d="m2 7 10 6 10-6"/></svg></button>
                                <input class="season-pass-email-checkbox" type="checkbox" name="persons[<?php echo (int)$iRow + 1; ?>][emailchecked]" <?php checked($aRow['bEmail']); ?> hidden />
                            </div>
                            <p class="field-error tpfw-error-name"><?php echo esc_html__('Enter a first and last name.', 'tickets-passes-for-woocommerce'); ?></p>
                            <div class="email-box tpfw-roster-email">
                                <input class="season-pass-person-email" name="persons[<?php echo (int)$iRow + 1; ?>][email]" type="text" value="<?php echo esc_attr($aRow['email']); ?>" placeholder="<?php echo esc_attr__('Email address', 'tickets-passes-for-woocommerce'); ?>" aria-label="<?php echo esc_attr__('Email address', 'tickets-passes-for-woocommerce'); ?>">
                                <p class="field-error tpfw-error-email"><?php echo esc_html__('Enter a valid email address.', 'tickets-passes-for-woocommerce'); ?></p>
                                <p class="tpfw-roster-email-hint"><?php echo esc_html__('The pass is sent to this address and moves to their account, out of yours.', 'tickets-passes-for-woocommerce'); ?></p>
                            </div>
                        </li>
                        <?php endforeach; ?>
                    </ul>
                    <button type="button" class="tpfw-roster-add" data-step="1"><?php echo esc_html__('+ Add another person', 'tickets-passes-for-woocommerce'); ?></button>
                    <div class="tpfw-roster-foot">
                        <span><?php
                            printf(
                                /* translators: 1: number of people named so far, 2: total number of people on the pass. */
                                esc_html__('%1$s of %2$s named', 'tickets-passes-for-woocommerce'),
                                '<strong data-tpfw-named>0</strong>',
                                '<strong data-tpfw-total>1</strong>'
                            );
                        ?></span>
                        <span class="tpfw-progress"><i data-tpfw-bar></i></span>
                    </div>
                </div>
				<?php
			}
		}
	}

    /**
     * AJAX: checks a pass in from the admin dashboard or the customer's My Account page.
     *
     * Either the current user manages the plugin, or the pass belongs to them - anything else is
     * rejected. Returns the refreshed usage counter so the calling table row can be updated
     * without a reload.
     *
     * @return void Sends a JSON envelope through wp_send_json_success()/wp_send_json_error() and exits.
     */
    public function ajax_checkin_pass_callback()
    {
        // Shared with the other product types - see TPFW_Product_Type::ajax_checkin_callback().
        $this->ajax_checkin_callback();
    }

	/**
	 * AJAX: renders a throwaway guest pass QR image so an admin can preview colour/logo changes
	 * before saving.
	 *
	 * Admin only. The image is written to the preview upload directory keyed by product id, so
	 * repeated previews overwrite rather than accumulate.
	 *
	 * @return void Sends a JSON envelope through wp_send_json_success()/wp_send_json_error() and exits.
	 */
	public function ajax_settings_preview_guestpass_qr_callback()
	{
		$this->oFunctions->render_qr_preview('guestpass');
	}

	/**
	 * AJAX: renders a throwaway pass QR image so an admin can preview colour/logo changes before saving.
	 *
	 * Admin only. The image is written to the preview upload directory keyed by product id, so
	 * repeated previews overwrite rather than accumulate.
	 *
	 * @return void Sends a JSON envelope through wp_send_json_success()/wp_send_json_error() and exits.
	 */
	public function ajax_settings_preview_pass_qr_callback()
	{
		$this->oFunctions->render_qr_preview('pass');
	}


}

    // Declared at file scope, outside TPFW_Pass_WC_Product: WooCommerce instantiates this by
    // name from the woocommerce_product_class filter, so it has to exist even when the admin
    // class above is never constructed. The class_exists() guard keeps a double include harmless.
    if(!class_exists('TPFW_Product_Pass'))
    {
        /**
         * WooCommerce product class backing the 'tpfw-pass' product type.
         *
         * Behaviourally a simple product - all the pass logic lives in TPFW_Pass_WC_Product and
         * in the {prefix}pass table, so only the type slug and shipping need overriding here.
         */
        class TPFW_Product_Pass extends WC_Product
        {
            /**
             * @return string The WooCommerce product type slug.
             */
            public function get_type()
            {
                return 'tpfw-pass';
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
