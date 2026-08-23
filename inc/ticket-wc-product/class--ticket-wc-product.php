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
class TPFW_Ticket_WC_Product
{
	protected $sPluginName;
	protected $sPluginNameTag;
	protected $sTextDomain;
	protected $sPrefix;
	protected $oFunctions;

	/**
	 * Wires up the Ticket product type.
	 *
	 * @param string       $sTextDomain    Translation text domain.
	 * @param string       $sPrefix        Handle prefix used for registered scripts and styles.
	 * @param string       $sPluginName    Human readable plugin name.
	 * @param string       $sPluginNameTag Slug-style plugin name.
	 * @param TPFW_Functions $oFunctions    Shared helper instance (QR generation, check-ins, formats).
	 */
	public function __construct($sTextDomain, $sPrefix, $sPluginName, $sPluginNameTag, $oFunctions) 
	{
		$this->sPluginName 		= $sPluginName;
		$this->sPluginNameTag 	= $sPluginNameTag;
		$this->sTextDomain 		= $sTextDomain;
		$this->sPrefix 			= $sPrefix;
		$this->oFunctions		= $oFunctions;
		$this->load_settings_dependencies();
	}


	/**
	 * Registers every WordPress/WooCommerce hook this class owns.
	 *
	 * Called once from the constructor; nothing else in the class registers hooks, so this
	 * is the single place to look for what the Ticket product type reacts to.
	 *
	 * @return void
	 */
	private function load_settings_dependencies()
	{
		add_action('admin_enqueue_scripts',                         array($this, 'enqueue_script_admin'));

		add_filter('woocommerce_get_item_data',                     array($this, 'tpfw_cart_display_ticket_meta_data'),                 10, 2);

		add_action('woocommerce_order_status_completed',            array($this, 'tpfw_woocommerce_order_completed_ticket_callback'),   10, 1);

		// Cancelled / refunded / failed must all revoke the ticket, otherwise a refunded
		// customer keeps a scannable QR code. cancel_ticket() is idempotent.
		add_action('woocommerce_order_status_cancelled',            array($this, 'tpfw_woocommerce_order_cancelled_ticket_callback'),   10, 1);
		add_action('woocommerce_order_status_refunded',             array($this, 'tpfw_woocommerce_order_cancelled_ticket_callback'),   10, 1);
		add_action('woocommerce_order_status_failed',               array($this, 'tpfw_woocommerce_order_cancelled_ticket_callback'),   10, 1);

		// Product type registration and the admin product-data UI.
		add_filter('product_type_selector',                         array($this, 'tpfw_add_ticket_tpfw_product_type'));
		add_filter('woocommerce_product_class',                     array($this, 'tpfw_woocommerce_ticket_product_class'),   10, 3);
		// Priority 9999 so the show_if_/hide_if_ classes are appended after every other
		// extension has finished adding its own tabs.
		add_filter('woocommerce_product_data_tabs',                 array($this, 'tpfw_woocommerce_ticket_data_tabs'), 9999);
		add_filter('woocommerce_product_data_tabs',                 array($this, 'tpfw_ticket_product_tab'));
		add_action('woocommerce_tpfw-ticket_add_to_cart',                array($this, 'tpfw_ticket_add_to_cart_html'));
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
     * filemtime() is used as the version so a changed file busts the browser cache.
     *
     * @return void
     */
    public function enqueue_script_admin()
    {
        global $pagenow;        
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only check of the current admin screen to decide whether to enqueue assets; no state is changed.
		if((isset($pagenow) && ($pagenow == 'post.php' || $pagenow == 'post-new.php'))  && (isset($_GET['action']) && sanitize_text_field(wp_unslash($_GET['action'] ?? '')) == 'edit' || isset($_GET['post_type']) && sanitize_text_field(wp_unslash($_GET['post_type'] ?? '')) == 'product'))
    	{		
            $aParams = array
            (
                'aNonces'                  => $this->oFunctions->get_ajax_nonces(array('ajax_settings_preview_ticket_qr')),
                'sTicketQRPlaceholderLogo'  => TPFW_PLUGIN_URL . 'images/qr-logo-placeholder.webp',
                'aTranslations'             => array
                (
                    'sInsertQRLogo'   => __('Upload/Insert Logo', 'tickets-passes-for-woocommerce'),
                    'sUseSelected'    => __('Use Selected', 'tickets-passes-for-woocommerce'),
                    // A failed render used to leave the previous preview image on screen, so the
                    // shop owner would go on tweaking colours against a stale QR code.
                    'sPreviewFailed'  => __('The preview could not be generated. Please try again.', 'tickets-passes-for-woocommerce'),
                ),
            );

            wp_register_script($this->sPrefix.'ticket-wc-product', plugins_url('', __FILE__).'/js/ticket-wc-product.js', array('jquery'), filemtime(dirname(__FILE__).'/js/ticket-wc-product.js'), true);
	        wp_enqueue_script($this->sPrefix.'ticket-wc-product');
	        wp_localize_script($this->sPrefix.'ticket-wc-product', 'tpfwParamsTicketWcProduct', $aParams);

            // Shared QR-tab stylesheet (also used by Timeslot Ticket/Pass) - enqueued here too since
            // the Pass class (which otherwise owns this file) may not be loaded if that product type is disabled.
            wp_enqueue_style($this->sPrefix.'pass.module', plugins_url('../pass-wc-product/css/pass.module.css', __FILE__), array(), filemtime(dirname(__FILE__).'/../pass-wc-product/css/pass.module.css'));
        }
    }

    /**
     * Adds "Ticket Product" to the product type dropdown in the product data box.
     *
     * @param array $types Existing product types, keyed by slug.
     * @return array Types with 'tpfw-ticket' added.
     */
    public function tpfw_add_ticket_tpfw_product_type($types)
    {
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
        if(get_post_meta($post->ID, '_tpfw_ticket_sales_timespan_enable', true) == 'yes')
        {
            if(strtotime(get_post_meta($post->ID, '_tpfw_ticket_sales_timespan_start', true)) > current_time('timestamp')) return;
            if(strtotime(get_post_meta($post->ID, '_tpfw_ticket_sales_timespan_end', true)) < current_time('timestamp')) return;            
        }
        // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- WooCommerce core hook, fired here so the stock add-to-cart template renders for this product type.
        do_action( 'woocommerce_simple_add_to_cart' );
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
     * Picks black or white - whichever reads better as text on top of $sHex - using a simple
     * perceived-luminance check, so the pass-card mockup's header text stays legible regardless
     * of which foreground/label colors an admin picks (including same-color defaults).
     */
    private function get_contrast_text_color($sHex)
    {
        $aRgb = sscanf($sHex, '#%02x%02x%02x');
        if($aRgb === null || count($aRgb) < 3 || in_array(null, $aRgb, true))
        {
            return '#ffffff';
        }
        list($iRed, $iGreen, $iBlue) = $aRgb;
        $fLuminance = (0.299 * $iRed + 0.587 * $iGreen + 0.114 * $iBlue) / 255;
        return $fLuminance > 0.6 ? '#1d2327' : '#ffffff';
    }



    /**
     * Renders a "form-field"-compatible row with a friendly number+unit control that computes into
     * a hidden input carrying the raw seconds value under $sId - so existing save handlers and
     * show/hide toggle JS (which target elements by the field's id/name) keep working unchanged.
     */
    private function render_duration_field($sId, $sLabel, $sDescription, $iSeconds, $sExtraClass = '')
    {
        ?>
        <p class="form-field <?php echo esc_attr($sId); ?>_field tpfw-duration-field <?php echo esc_attr($sExtraClass); ?>">
            <label for="<?php echo esc_attr($sId); ?>_number"><?php echo esc_html($sLabel); ?></label>
            <span class="tpfw-duration-control">
                <input type="number" min="1" step="1" class="tpfw-duration-number" id="<?php echo esc_attr($sId); ?>_number" />
                <select class="tpfw-duration-unit">
                    <option value="1"><?php echo esc_html__('Seconds', 'tickets-passes-for-woocommerce'); ?></option>
                    <option value="60"><?php echo esc_html__('Minutes', 'tickets-passes-for-woocommerce'); ?></option>
                    <option value="3600"><?php echo esc_html__('Hours', 'tickets-passes-for-woocommerce'); ?></option>
                    <option value="86400"><?php echo esc_html__('Days', 'tickets-passes-for-woocommerce'); ?></option>
                    <option value="604800"><?php echo esc_html__('Weeks', 'tickets-passes-for-woocommerce'); ?></option>
                </select>
            </span>
            <input type="hidden" class="tpfw-duration-seconds" id="<?php echo esc_attr($sId); ?>" name="<?php echo esc_attr($sId); ?>" value="<?php echo esc_attr($iSeconds); ?>" />
            <?php if(!empty($sDescription)) : ?>
            <span class="woocommerce-help-tip" data-tip="<?php echo esc_attr($sDescription); ?>" tabindex="0"></span>
            <?php endif; ?>
        </p>
        <?php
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
        global $post;        
        $sTicketQRBackgroundHexColor = '#FFFFFF';
        $sTicketQRForegroundHexColor = '#000000';
        $sTicketQRLabelHexColor      = '#000000';
        $sTicketQRText               = '';
        $sTicketQRPlaceholderLogo    = TPFW_PLUGIN_URL . 'images/qr-logo-placeholder.webp';
        $sTicketQRLogo               = TPFW_PLUGIN_URL . 'images/qr-logo-placeholder.webp';
        $iTicketQRLogoID             = '';
        $sTicketQRPreviewImage       = '';


        if(file_exists($this->oFunctions->get_preview_qr_upload_dir().$post->ID.'-ticket-preview.webp'))
        {
            $sTicketQRPreviewImage       = $this->oFunctions->get_preview_qr_upload_url().$post->ID.'-ticket-preview.webp';
        }

        if(get_post_meta($post->ID, '_tpfw_ticket_qr_background_color', true) != NULL && get_post_meta($post->ID, '_tpfw_ticket_qr_background_color', true) != "")
        {
            $sTicketQRBackgroundHexColor = get_post_meta($post->ID, '_tpfw_ticket_qr_background_color', true);    
        }

        if(get_post_meta($post->ID, '_tpfw_ticket_qr_foreground_color', true) != NULL && get_post_meta($post->ID, '_tpfw_ticket_qr_foreground_color', true) != "")
        {
            $sTicketQRForegroundHexColor = get_post_meta($post->ID, '_tpfw_ticket_qr_foreground_color', true);    
        }

        if(get_post_meta($post->ID, '_tpfw_ticket_qr_label_color', true) != NULL && get_post_meta($post->ID, '_tpfw_ticket_qr_label_color', true) != "")
        {
            $sTicketQRLabelHexColor = get_post_meta($post->ID, '_tpfw_ticket_qr_label_color', true);    
        }

        if(get_post_meta($post->ID, '_tpfw_ticket_qr_label_text', true) != NULL && get_post_meta($post->ID, '_tpfw_ticket_qr_label_text', true) != "")
        {
            $sTicketQRText = get_post_meta($post->ID, '_tpfw_ticket_qr_label_text', true);    
        }

        if(get_post_meta($post->ID, '_tpfw_ticket_qr_logo_id', true) != NULL && get_post_meta($post->ID, '_tpfw_ticket_qr_logo_id', true) != "")
        {
            $iTicketQRLogoID = get_post_meta($post->ID, '_tpfw_ticket_qr_logo_id', true); 
            $sTicketQRLogo   = wp_get_attachment_image_url($iTicketQRLogoID, 'medium');    
        }
        ?>
        <div id='ticket_product_settings_qr' class='panel woocommerce_options_panel'>
            <div class="tpfw-qr-layout">
                <div class="tpfw-card tpfw-card--ticket tpfw-qr-fields-card">
                    <div class="tpfw-card-header">
                        <h3 class="tpfw-card-title"><?php echo esc_html__('QR Appearance', 'tickets-passes-for-woocommerce'); ?></h3>
                    </div>
                    <div class="tpfw-card-body">
                        <p class="form-field tpfw-qr-text-field">
                            <label for="tpfw-qr-text"><?php echo esc_html__('Label Text', 'tickets-passes-for-woocommerce'); ?></label>
                            <input type="text" id="tpfw-qr-text" name="_tpfw_ticket_qr_label_text" class="tpfw-ticket-qr-text" value="<?php echo esc_attr($sTicketQRText); ?>">
                        </p>

                        <p class="form-field">
                            <label for="tpfw-label-color"><?php echo esc_html__('Label Color', 'tickets-passes-for-woocommerce'); ?></label>
                            <span class="tpfw-color-control">
                                <input type="text" id="tpfw-label-color" name="_tpfw_ticket_qr_label_color" class="tpfw-ticket-qr-label-hexcolor" value="<?php echo esc_attr($sTicketQRLabelHexColor); ?>">
                                <input type="color" class="tpfw-ticket-qr-label-colorpicker colorpick-eyedropper-input-trigger" value="<?php echo esc_attr($sTicketQRLabelHexColor); ?>">
                            </span>
                        </p>

                        <p class="form-field">
                            <label for="tpfw-background-color"><?php echo esc_html__('Background Color', 'tickets-passes-for-woocommerce'); ?></label>
                            <span class="tpfw-color-control">
                                <input type="text" id="tpfw-background-color" name="_tpfw_ticket_qr_background_color" class="tpfw-ticket-qr-background-hexcolor" value="<?php echo esc_attr($sTicketQRBackgroundHexColor); ?>">
                                <input type="color" class="tpfw-ticket-qr-background-colorpicker colorpick-eyedropper-input-trigger" value="<?php echo esc_attr($sTicketQRBackgroundHexColor); ?>">
                            </span>
                        </p>

                        <p class="form-field">
                            <label for="tpfw-foreground-color"><?php echo esc_html__('Foreground Color', 'tickets-passes-for-woocommerce'); ?></label>
                            <span class="tpfw-color-control">
                                <input type="text" id="tpfw-foreground-color" name="_tpfw_ticket_qr_foreground_color" class="tpfw-ticket-qr-foreground-hexcolor" value="<?php echo esc_attr($sTicketQRForegroundHexColor); ?>">
                                <input type="color" class="tpfw-ticket-qr-foreground-colorpicker colorpick-eyedropper-input-trigger" value="<?php echo esc_attr($sTicketQRForegroundHexColor); ?>">
                            </span>
                        </p>
                    </div>
                </div>

                <div class="tpfw-card tpfw-card--ticket tpfw-qr-preview-card">
                    <div class="tpfw-card-header">
                        <h3 class="tpfw-card-title"><?php echo esc_html__('Preview', 'tickets-passes-for-woocommerce'); ?></h3>
                    </div>
                    <div class="tpfw-card-body tpfw-card-body--preview">
                        <div class="tpfw-qr-preview-col">
                            <div class="tpfw-pass-card tpfw-ticket-pass-card" style="--tpfw-pass-fg: <?php echo esc_attr($sTicketQRForegroundHexColor); ?>; --tpfw-pass-bg: <?php echo esc_attr($sTicketQRBackgroundHexColor); ?>; --tpfw-pass-header-text: <?php echo esc_attr($this->get_contrast_text_color($sTicketQRForegroundHexColor)); ?>;">
                                <div class="tpfw-pass-card-header">
                                    <span class="tpfw-pass-card-kicker"><?php echo esc_html__('Ticket', 'tickets-passes-for-woocommerce'); ?></span>
                                    <span class="tpfw-pass-card-name"><?php echo esc_html(get_the_title($post->ID)); ?></span>
                                </div>
                                <div class="tpfw-pass-card-qr">
                                    <img class="tpfw-ticket-qr-preview-image" src="<?php echo esc_url($sTicketQRPreviewImage); ?>" alt="">
                                    <input type="text" style="display: none" class="tpfw-ticket-qr-logo-id" name="_tpfw_ticket_qr_logo_id" value="<?php echo esc_attr($iTicketQRLogoID); ?>">
                                </div>
                            </div>

                            <div class="tpfw-button-group">
                                <input type="button" class="button button-primary tpfw-ticket-qr-upload" value="<?php echo esc_attr__('Upload Logo', 'tickets-passes-for-woocommerce'); ?>">
                                <input type="button" class="button button-secondary tpfw-ticket-qr-remove" value="<?php echo esc_attr__('Remove Logo', 'tickets-passes-for-woocommerce'); ?>" style="<?php echo esc_attr(empty($iTicketQRLogoID) ? 'display:none;' : ''); ?>">
                                <input type="button" data-attr-postid="<?php echo esc_attr($post->ID); ?>" class="button button-primary tpfw-ticket-qr-preview" value="<?php echo esc_attr__('Preview QR', 'tickets-passes-for-woocommerce'); ?>">
                            </div>
                        </div>
                    </div>
                </div>
            </div>
        </div>
        <?php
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
        // phpcs:ignore WordPress.Security.NonceVerification.Missing -- WooCommerce verifies woocommerce_meta_nonce in WC_Admin_Meta_Boxes::save_meta_boxes() before firing the woocommerce_process_product_meta_* hook this runs on.
        $_ticket_qr_label_text = sanitize_text_field(wp_unslash($_POST['_tpfw_ticket_qr_label_text'] ?? ''));
        if(!empty($_ticket_qr_label_text)) 
        {
            update_post_meta($post_id, '_tpfw_ticket_qr_label_text', sanitize_text_field(esc_attr($_ticket_qr_label_text)));
        }
        else
        {
            delete_post_meta($post_id, '_tpfw_ticket_qr_label_text');
        }

        // phpcs:ignore WordPress.Security.NonceVerification.Missing -- WooCommerce verifies woocommerce_meta_nonce in WC_Admin_Meta_Boxes::save_meta_boxes() before firing the woocommerce_process_product_meta_* hook this runs on.
        $_ticket_qr_label_color = sanitize_text_field(wp_unslash($_POST['_tpfw_ticket_qr_label_color'] ?? ''));
        if(!empty($_ticket_qr_label_text)) 
        {
            update_post_meta($post_id, '_tpfw_ticket_qr_label_color', sanitize_text_field(esc_attr($_ticket_qr_label_color)));
        }
        else
        {
            delete_post_meta($post_id, '_tpfw_ticket_qr_label_color');
        }
        
        // phpcs:ignore WordPress.Security.NonceVerification.Missing -- WooCommerce verifies woocommerce_meta_nonce in WC_Admin_Meta_Boxes::save_meta_boxes() before firing the woocommerce_process_product_meta_* hook this runs on.
        $_ticket_qr_background_color = sanitize_text_field(wp_unslash($_POST['_tpfw_ticket_qr_background_color'] ?? ''));
        if(!empty($_ticket_qr_background_color)) 
        {
            update_post_meta($post_id, '_tpfw_ticket_qr_background_color', sanitize_text_field(esc_attr($_ticket_qr_background_color)));
        }
        else
        {
            delete_post_meta($post_id, '_tpfw_ticket_qr_background_color');
        }
        
        // phpcs:ignore WordPress.Security.NonceVerification.Missing -- WooCommerce verifies woocommerce_meta_nonce in WC_Admin_Meta_Boxes::save_meta_boxes() before firing the woocommerce_process_product_meta_* hook this runs on.
        $_ticket_qr_foreground_color = sanitize_text_field(wp_unslash($_POST['_tpfw_ticket_qr_foreground_color'] ?? ''));
        if(!empty($_ticket_qr_foreground_color)) 
        {
            update_post_meta($post_id, '_tpfw_ticket_qr_foreground_color', sanitize_text_field(esc_attr($_ticket_qr_foreground_color)));
        }
        else
        {
            delete_post_meta($post_id, '_tpfw_ticket_qr_foreground_color');
        }

        // phpcs:ignore WordPress.Security.NonceVerification.Missing -- WooCommerce verifies woocommerce_meta_nonce in WC_Admin_Meta_Boxes::save_meta_boxes() before firing the woocommerce_process_product_meta_* hook this runs on.
        $_ticket_qr_logo_id = sanitize_text_field(wp_unslash($_POST['_tpfw_ticket_qr_logo_id'] ?? ''));
        if(!empty($_ticket_qr_logo_id)) 
        {
            update_post_meta($post_id, '_tpfw_ticket_qr_logo_id', sanitize_text_field(esc_attr($_ticket_qr_logo_id)));
        }
        else
        {
            delete_post_meta($post_id, '_tpfw_ticket_qr_logo_id');
        }

        $sTickietLogoImageDir = null;
		if($_ticket_qr_logo_id != null && $_ticket_qr_logo_id != "" && $_ticket_qr_logo_id > 0)
		{
			$sTickietLogoImageDir = get_attached_file($_ticket_qr_logo_id, 'medium');	                
			if(!file_exists($sTickietLogoImageDir))
			{
				$sTickietLogoImageDir = null;
			}
		}      
		
		$sPreviewTicketName = $post_id.'-ticket-preview';
		$this->oFunctions->create_qr_code(
			"Random Ticket Preview Data", 
			300, 
			10, 
			$_ticket_qr_label_text, 
			$sTickietLogoImageDir, 
			$this->oFunctions->hex_to_color($_ticket_qr_background_color), 
			$this->oFunctions->hex_to_color($_ticket_qr_foreground_color), 
			$this->oFunctions->hex_to_color($_ticket_qr_label_color), 
			'preview',
			$sPreviewTicketName,
		);
    }



    /**
     * Renders the "Ticket Settings" panel: max uses, validity window, sales window and cooldown.
     *
     * @return void
     */
    public function tpfw_wc_ticket_settings_tab_content()
    {
        global $post;
        ?>
        <div id='ticket_product_settings_general' class='panel woocommerce_options_panel'>
            <div class="tpfw-cards">
                <div class="tpfw-card tpfw-card--ticket">
                    <div class="tpfw-card-header">
                        <h3 class="tpfw-card-title"><?php echo esc_html__('Product Note', 'tickets-passes-for-woocommerce'); ?></h3>
                    </div>
                    <div class="tpfw-card-body">
                        <?php
                            woocommerce_wp_textarea_input(
                                array(
                                    'id'                => '_tpfw_ticket_note',
                                    'label'             => __('Note', 'tickets-passes-for-woocommerce'),
                                    'value'             => get_post_meta($post->ID, '_tpfw_ticket_note', true),
                                    'desc_tip'          => 'true',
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
                    $_ticket_max_uses = get_post_meta($post->ID, '_tpfw_ticket_max_uses', true);
                    if(empty($_ticket_max_uses))
                    {
                        $value = 1;
                    }
                    else
                    {
                        $value = $_ticket_max_uses;
                    }
                ?>
                <div class="tpfw-card tpfw-card--ticket">
                    <div class="tpfw-card-header">
                        <h3 class="tpfw-card-title"><?php echo esc_html__('Access & Usage', 'tickets-passes-for-woocommerce'); ?></h3>
                    </div>
                    <div class="tpfw-card-body">
                        <?php
                            woocommerce_wp_text_input(
                                array(
                                    'id'                => '_tpfw_ticket_max_uses',
                                    'label'             => __('Max Users', 'tickets-passes-for-woocommerce'),
                                    'type'              => 'number',
                                    'value'             => $value,
                                    'desc_tip'          => 'true',
                                    'description'       => __('The maximum number of times a ticket can be checked in before further check-ins are rejected.', 'tickets-passes-for-woocommerce'),
                                    'custom_attributes' => array(
                                                        'step' => 'any',
                                                        'min'  => '1',
                                                        'max'  => '9999999999',
                                    )
                                )
                            );
                        ?>
                    </div>
                </div>

                <?php
                    $_ticket_predefined_start_date_enable = get_post_meta($post->ID, '_tpfw_ticket_predefined_start_date_enable', true);
                    $_ticket_predefined_start_date = get_post_meta($post->ID, '_tpfw_ticket_predefined_start_date', true);
                    if(empty($_ticket_predefined_start_date))
                    {
                        $value = gmdate('Y-m-d', current_time('timestamp'));
                    }
                    else
                    {
                        $value = $_ticket_predefined_start_date;
                    }

                    $_ticket_valid_duration = get_post_meta($post->ID, '_tpfw_ticket_valid_duration', true);
                    if(empty($_ticket_valid_duration))
                    {
                        $iValidDuration = 1;
                    }
                    else
                    {
                        $iValidDuration = (int)$_ticket_valid_duration;
                    }
                ?>
                <div class="tpfw-card tpfw-card--ticket">
                    <div class="tpfw-card-header">
                        <h3 class="tpfw-card-title"><?php echo esc_html__('Validity Window', 'tickets-passes-for-woocommerce'); ?></h3>
                    </div>
                    <div class="tpfw-card-body">
                        <?php
                            woocommerce_wp_checkbox( array(
                                'id'          => '_tpfw_ticket_predefined_start_date_enable',
                                'label'       => __('Predefined Start Date', 'tickets-passes-for-woocommerce'),
                                'desc_tip'    => 'true',
                                'description' => __('Enable this to make the ticket valid from a fixed date, instead of the validity period starting the moment it is purchased.', 'tickets-passes-for-woocommerce'),
                                'value'       => $_ticket_predefined_start_date_enable,
                            ));

                            woocommerce_wp_text_input(
                                array(
                                        'id'            => '_tpfw_ticket_predefined_start_date',
                                        'label'         => __('Predefined Start Date', 'tickets-passes-for-woocommerce'),
                                        'desc_tip'    => 'true',
                                        'description' => __('The fixed date the ticket becomes valid from, regardless of when it was purchased.', 'tickets-passes-for-woocommerce'),
                                        'value'         => $value,
                                        'wrapper_class' => ($_ticket_predefined_start_date_enable == 'yes' ) ? '' : 'hide',
                                        'type'          => 'date',
                                )
                            );

                            $this->render_duration_field(
                                '_tpfw_ticket_valid_duration',
                                __('Valid Duration', 'tickets-passes-for-woocommerce'),
                                __('How long a ticket is valid, from the point of purchase', 'tickets-passes-for-woocommerce'),
                                $iValidDuration
                            );
                        ?>
                    </div>
                </div>

                <?php
                    $_ticket_sales_timespan_enable = get_post_meta($post->ID, '_tpfw_ticket_sales_timespan_enable', true);
                    $_ticket_sales_timespan_start = get_post_meta($post->ID, '_tpfw_ticket_sales_timespan_start', true);
                    if(empty($_ticket_sales_timespan_start))
                    {
                        $sStartValue = gmdate('Y-m-d', current_time('timestamp'));
                    }
                    else
                    {
                        $sStartValue = $_ticket_sales_timespan_start;
                    }

                    $_ticket_sales_timespan_end = get_post_meta($post->ID, '_tpfw_ticket_sales_timespan_end', true);
                    if(empty($_ticket_sales_timespan_end))
                    {
                        $sEndValue = gmdate('Y-m-d', current_time('timestamp'));
                    }
                    else
                    {
                        $sEndValue = $_ticket_sales_timespan_end;
                    }
                ?>
                <div class="tpfw-card tpfw-card--ticket">
                    <div class="tpfw-card-header">
                        <h3 class="tpfw-card-title"><?php echo esc_html__('Sales Window', 'tickets-passes-for-woocommerce'); ?></h3>
                    </div>
                    <div class="tpfw-card-body">
                        <?php
                            woocommerce_wp_checkbox( array(
                                'id'          => '_tpfw_ticket_sales_timespan_enable',
                                'label'       => __('Sales Timespan', 'tickets-passes-for-woocommerce'),
                                'desc_tip'    => 'true',
                                'description' => __('Enable this to restrict purchasing to a specific date range - the product can only be bought while today\'s date falls within it.', 'tickets-passes-for-woocommerce'),
                                'value'       => $_ticket_sales_timespan_enable,
                            ));

                            woocommerce_wp_text_input(
                                array(
                                        'id'            => '_tpfw_ticket_sales_timespan_start',
                                        'label'         => __('Sales Timespan, Start Date', 'tickets-passes-for-woocommerce'),
                                        'desc_tip'      => 'true',
                                        'description'   => __('The date from which this product can be purchased.', 'tickets-passes-for-woocommerce'),
                                        'value'         => $sStartValue,
                                        'wrapper_class' => ($_ticket_sales_timespan_enable == 'yes' ) ? '' : 'hide',
                                        'type'          => 'date',
                                )
                            );

                            woocommerce_wp_text_input(
                                array(
                                        'id'            => '_tpfw_ticket_sales_timespan_end',
                                        'label'         => __('Sales Timespan, End Date', 'tickets-passes-for-woocommerce'),
                                        'desc_tip'      => 'true',
                                        'description'   => __('The date after which this product can no longer be purchased.', 'tickets-passes-for-woocommerce'),
                                        'value'         => $sEndValue,
                                        'wrapper_class' => ($_ticket_sales_timespan_enable == 'yes' ) ? '' : 'hide',
                                        'type'          => 'date',
                                )
                            );
                        ?>
                    </div>
                </div>

                <?php
                    $_ticket_cooldown_sec = get_post_meta($post->ID, '_tpfw_ticket_cooldown_sec', true);
                    if(empty($_ticket_cooldown_sec))
                    {
                        $iCooldown = 1;
                    }
                    else
                    {
                        $iCooldown = (int)$_ticket_cooldown_sec;
                    }
                ?>
                <div class="tpfw-card tpfw-card--ticket">
                    <div class="tpfw-card-header">
                        <h3 class="tpfw-card-title"><?php echo esc_html__('Check-in Rules', 'tickets-passes-for-woocommerce'); ?></h3>
                    </div>
                    <div class="tpfw-card-body">
                        <?php
                            $this->render_duration_field(
                                '_tpfw_ticket_cooldown_sec',
                                __('Checkin Cooldown', 'tickets-passes-for-woocommerce'),
                                __('The minimum time required between check-ins on a ticket that allows multiple uses.', 'tickets-passes-for-woocommerce'),
                                $iCooldown
                            );
                        ?>
                    </div>
                </div>
            </div>
        </div>
        <?php
    }
    
    /**
     * Persists the "Ticket Settings" panel.
     *
     * The two toggles clear their dependent dates when switched off, so a disabled window can
     * never leave stale dates behind that a later re-enable would silently reuse.
     *
     * @param int $post_id Product id being saved.
     * @return void
     */
    public function tpfw_wc_ticket_settings_tab_save($post_id)
    {
        // phpcs:ignore WordPress.Security.NonceVerification.Missing -- WooCommerce verifies woocommerce_meta_nonce in WC_Admin_Meta_Boxes::save_meta_boxes() before firing the woocommerce_process_product_meta_* hook this runs on.
        $_ticket_note = mb_substr(sanitize_textarea_field(wp_unslash($_POST['_tpfw_ticket_note'] ?? '')), 0, 350);
        if($_ticket_note != '')
        {
            update_post_meta($post_id, '_tpfw_ticket_note', $_ticket_note);
        }
        else
        {
            delete_post_meta($post_id, '_tpfw_ticket_note');
        }

        // phpcs:ignore WordPress.Security.NonceVerification.Missing -- WooCommerce verifies woocommerce_meta_nonce in WC_Admin_Meta_Boxes::save_meta_boxes() before firing the woocommerce_process_product_meta_* hook this runs on.
        $_ticket_max_uses = sanitize_text_field(wp_unslash($_POST['_tpfw_ticket_max_uses'] ?? ''));
        if(!empty($_ticket_max_uses)) 
        {
            update_post_meta($post_id, '_tpfw_ticket_max_uses', sanitize_text_field(esc_attr($_ticket_max_uses)));
        }
        else
        {
            delete_post_meta($post_id, '_tpfw_ticket_max_uses');
        }

        // phpcs:ignore WordPress.Security.NonceVerification.Missing -- WooCommerce verifies woocommerce_meta_nonce in WC_Admin_Meta_Boxes::save_meta_boxes() before firing the woocommerce_process_product_meta_* hook this runs on.
        $_ticket_valid_duration = sanitize_text_field(wp_unslash($_POST['_tpfw_ticket_valid_duration'] ?? ''));
        if(!empty($_ticket_valid_duration)) 
        {
            update_post_meta($post_id, '_tpfw_ticket_valid_duration', sanitize_text_field(esc_attr($_ticket_valid_duration)));
        }
        else
        {
            delete_post_meta($post_id, '_tpfw_ticket_valid_duration');
        }
        
        // phpcs:ignore WordPress.Security.NonceVerification.Missing -- WooCommerce verifies woocommerce_meta_nonce in WC_Admin_Meta_Boxes::save_meta_boxes() before firing the woocommerce_process_product_meta_* hook this runs on.
        $_ticket_cooldown_sec = sanitize_text_field(wp_unslash($_POST['_tpfw_ticket_cooldown_sec'] ?? ''));
        if(!empty($_ticket_cooldown_sec)) 
        {
            update_post_meta($post_id, '_tpfw_ticket_cooldown_sec', sanitize_text_field(esc_attr($_ticket_cooldown_sec)));
        }
        else
        {
            delete_post_meta($post_id, '_tpfw_ticket_cooldown_sec');
        }

        // phpcs:ignore WordPress.Security.NonceVerification.Missing -- WooCommerce verifies woocommerce_meta_nonce in WC_Admin_Meta_Boxes::save_meta_boxes() before firing the woocommerce_process_product_meta_* hook this runs on.
        $_ticket_predefined_start_date_enable   = sanitize_text_field(wp_unslash($_POST['_tpfw_ticket_predefined_start_date_enable'] ?? ''));
        if($_ticket_predefined_start_date_enable == 'yes')
        {
            // phpcs:ignore WordPress.Security.NonceVerification.Missing -- WooCommerce verifies woocommerce_meta_nonce in WC_Admin_Meta_Boxes::save_meta_boxes() before firing the woocommerce_process_product_meta_* hook this runs on.
            $_ticket_predefined_start_date   = sanitize_text_field(wp_unslash($_POST['_tpfw_ticket_predefined_start_date'] ?? ''));
            update_post_meta($post_id, '_tpfw_ticket_predefined_start_date', sanitize_text_field(esc_attr($_ticket_predefined_start_date)));
            update_post_meta($post_id, '_tpfw_ticket_predefined_start_date_enable', sanitize_text_field(esc_attr($_ticket_predefined_start_date_enable)));
        }
        else
        {
            delete_post_meta($post_id, '_tpfw_ticket_predefined_start_date');
            delete_post_meta($post_id, '_tpfw_ticket_predefined_start_date_enable');
        }    
        


        // phpcs:ignore WordPress.Security.NonceVerification.Missing -- WooCommerce verifies woocommerce_meta_nonce in WC_Admin_Meta_Boxes::save_meta_boxes() before firing the woocommerce_process_product_meta_* hook this runs on.
        $_ticket_sales_timespan_enable   = sanitize_text_field(wp_unslash($_POST['_tpfw_ticket_sales_timespan_enable'] ?? ''));
        if($_ticket_sales_timespan_enable == 'yes')
        {
            // phpcs:ignore WordPress.Security.NonceVerification.Missing -- WooCommerce verifies woocommerce_meta_nonce in WC_Admin_Meta_Boxes::save_meta_boxes() before firing the woocommerce_process_product_meta_* hook this runs on.
            $_ticket_sales_timespan_start       = sanitize_text_field(wp_unslash($_POST['_tpfw_ticket_sales_timespan_start'] ?? ''));
            // phpcs:ignore WordPress.Security.NonceVerification.Missing -- WooCommerce verifies woocommerce_meta_nonce in WC_Admin_Meta_Boxes::save_meta_boxes() before firing the woocommerce_process_product_meta_* hook this runs on.
            $_ticket_sales_timespan_end         = sanitize_text_field(wp_unslash($_POST['_tpfw_ticket_sales_timespan_end'] ?? ''));            
            update_post_meta($post_id, '_tpfw_ticket_sales_timespan_start', sanitize_text_field(esc_attr($_ticket_sales_timespan_start)));
            update_post_meta($post_id, '_tpfw_ticket_sales_timespan_end', sanitize_text_field(esc_attr($_ticket_sales_timespan_end)));            
            update_post_meta($post_id, '_tpfw_ticket_sales_timespan_enable', sanitize_text_field(esc_attr($_ticket_sales_timespan_enable)));
        }
        else
        {
            delete_post_meta($post_id, '_tpfw_ticket_sales_timespan_start');
            delete_post_meta($post_id, '_tpfw_ticket_sales_timespan_end');            
            delete_post_meta($post_id, '_tpfw_ticket_sales_timespan_enable');
        }    
    }

    /**
     * Revokes every ticket on an order that has just been cancelled, refunded or failed.
     *
     * Hooked on all three statuses - see load_settings_dependencies(). Only line items whose
     * product is a TPFW_Product_Ticket are touched, so mixed carts are safe.
     *
     * @param int $order_id WooCommerce order id supplied by the status hook.
     * @return void
     */
    public function tpfw_woocommerce_order_cancelled_ticket_callback($order_id)
	{
		$iOrderID     = $order_id;
		$oOrder       = wc_get_order($iOrderID);
		// The empty() guard has to come before get_user_id(): wc_get_order() returns false for
		// an order that no longer exists, and calling a method on that is a fatal.
		if(empty($oOrder))
        {
            return;
        }
		$iOrderUserID = $oOrder->get_user_id();

        foreach($oOrder->get_items() as $iOrderItemKey => $oOrderItem)
        {
            $oOrderItemProduct = wc_get_product($oOrderItem->get_product_id());     
            if(empty($oOrderItemProduct) || $oOrderItemProduct == false || !isset($oOrderItemProduct)) continue;                   
            if(is_a($oOrderItemProduct, 'TPFW_Product_Ticket'))
            {                
                $oCancelTicketRequest = $this->cancel_ticket($iOrderID, $iOrderUserID, $oOrderItem);   
                $oOrder->add_order_note($oCancelTicketRequest['sMessage']);
                $oOrder->save();
            }                         
        }        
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
            $sStartDate         = gmdate($sDateTimeFormat);            
            if(get_post_meta($cart_item_data['product_id'], '_tpfw_ticket_predefined_start_date_enable', true) == 'yes')
            {                
                $sStartDate = gmdate($sDateTimeFormat, strtotime(get_post_meta($cart_item_data['product_id'], '_tpfw_ticket_predefined_start_date', true)));
            }
            $sEndDate = gmdate($sDateTimeFormat, (strtotime($sStartDate)+(int)get_post_meta($cart_item_data['product_id'], '_tpfw_ticket_valid_duration', true)));

            $item_data[] = array(
                'key'   => __('Valid From', 'tickets-passes-for-woocommerce'),
                'value' => wc_clean(trim($sStartDate)),
            );
            
            $item_data[] = array(
                'key'   => __('Valid To', 'tickets-passes-for-woocommerce'),
                'value' => wc_clean(trim($sEndDate)),
            );                                                        
        }
        return $item_data;        
    }



    /**
     * Issues the tickets for an order once it reaches the "completed" status.
     *
     * create_ticket() is idempotent per order line, so a status that flips back and forth
     * (completed -> refunded -> completed) reuses the existing rows instead of duplicating them.
     *
     * @param int $order_id WooCommerce order id supplied by the status hook.
     * @return void
     */
    public function tpfw_woocommerce_order_completed_ticket_callback($order_id)
	{
		$iOrderID     = $order_id;
		$oOrder       = wc_get_order($iOrderID);
		// Same as the cancel callback: guard before dereferencing, wc_get_order() can return false.
		if(empty($oOrder))
        {
            return;
        }
		$iOrderUserID = $oOrder->get_user_id();

        foreach($oOrder->get_items() as $iOrderItemKey => $oOrderItem)
        {            
            $oOrderItemProduct = wc_get_product($oOrderItem->get_product_id());                 
            if(empty($oOrderItemProduct) || $oOrderItemProduct == false || !isset($oOrderItemProduct)) continue;                   
            if(is_a($oOrderItemProduct, 'TPFW_Product_Ticket'))
            {                              
                $oCreateTicketRequest = $this->create_ticket($iOrderID, $iOrderUserID, $oOrderItem);                
                $oOrder->add_order_note($oCreateTicketRequest['sMessage']);
                $oOrder->save();
            }                                       
        }             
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
        // Every early return below only fills in sMessage; the outcome itself rides on
        // wp_send_json_error(), so a rejected check-in can no longer be mistaken for a
        // successful one by a payload that forgot to say which it was.
        $response = array();
        check_ajax_referer('tpfw_ajax_checkin_ticket', 'security');

        // A nano id is a random string, so the old "<= 0" numeric test was never true and
        // this guard never fired - an absent nano_id also raised an undefined-index warning.
        if(!isset($_POST['nano_id']) || sanitize_text_field(wp_unslash($_POST['nano_id'] ?? '')) === '')
		{
            $response['sMessage'] = __('Could not find the nano id', 'tickets-passes-for-woocommerce');
			wp_send_json_error($response);
		} 
        
        if(sanitize_text_field(wp_unslash($_POST['user_id'] ?? '')) != null && sanitize_text_field(wp_unslash($_POST['user_id'] ?? '')) != "" && sanitize_text_field(wp_unslash($_POST['user_id'] ?? '')) <= 0)
		{
            $response['sMessage'] = __('Could not find the user id', 'tickets-passes-for-woocommerce');
			wp_send_json_error($response);
		} 

        if(sanitize_text_field(wp_unslash($_POST['max_uses'] ?? '')) != null && sanitize_text_field(wp_unslash($_POST['max_uses'] ?? '')) != "" && sanitize_text_field(wp_unslash($_POST['max_uses'] ?? '')) <= 0)
		{
            $response['sMessage'] = __('Could not find the max uses', 'tickets-passes-for-woocommerce');
			wp_send_json_error($response);
		} 

        $max_uses = sanitize_text_field(wp_unslash($_POST['max_uses'] ?? ''));
        $user_id  = sanitize_text_field(wp_unslash($_POST['user_id'] ?? ''));
        $nano_id  = sanitize_text_field(wp_unslash($_POST['nano_id'] ?? ''));

        global $wpdb;        
		$sTicketPrepared = $wpdb->prepare(
			'SELECT * FROM %i WHERE nano_id = %s and deleted IS NULL;',
			array(
				$wpdb->prefix . 'tpfw_tickets',
				$nano_id,
			)
			);
		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- $sTicketPrepared is the return value of $wpdb->prepare() above.
		$aTicketResult   = $wpdb->get_results($sTicketPrepared);   
		
		if(!is_array($aTicketResult) || empty($aTicketResult))
		{
            $response['sMessage'] = __('Could not find the ticket with the given nano id', 'tickets-passes-for-woocommerce');
			wp_send_json_error($response);
        }
        
        $oTicketResult = $aTicketResult[0];        
        if(!$this->oFunctions->user_can_manage() && $oTicketResult->user_id != get_current_user_id())
		{
            $response['sMessage'] = __('You are not permitted to do this action', 'tickets-passes-for-woocommerce');
			wp_send_json_error($response);
        }
        
        $aData                     = $this->oFunctions->checkin_ticket($wpdb, $oTicketResult, get_current_user_id(), true);
		// checkin_ticket() returns a WP_REST_Response on failure (lock contention, cooldown,
		// max uses) - that was being silently discarded and success reported unconditionally.
		if(is_a($aData, 'WP_REST_Response'))
		{
			$aErrorData            = $aData->get_data();
			$response['sMessage']  = $aErrorData['sMessage'] ?? __('Could not check in the ticket', 'tickets-passes-for-woocommerce');
			wp_send_json_error($response);
		}
		$sTicketStatisticTableName = $wpdb->prefix . "tpfw_tickets_stats";
		$sStatisticSQL             = $wpdb->prepare('SELECT * FROM %i WHERE nano_id_fk = %s AND deleted is NULL', $sTicketStatisticTableName, $nano_id);
		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- $sStatisticSQL is the return value of $wpdb->prepare() above.
		$aStatisticResults         = $wpdb->get_results($sStatisticSQL);
        if(count($aStatisticResults) >= $max_uses)
        {
            $sStatusLabel 		= __('Used', 'tickets-passes-for-woocommerce');
            $bMaxUsesReached    = true;
        }
        else if(count($aStatisticResults) < $max_uses && count($aStatisticResults) >= 1)
        {
            $sStatusLabel 		= __('Partial', 'tickets-passes-for-woocommerce');
            $bMaxUsesReached    = false;
        }
        else
        {
            $bMaxUsesReached    = false;
            $sStatusLabel 		= __('Unused', 'tickets-passes-for-woocommerce');
        }

		$response['sMessage']        = __('Ticket successfully checked in', 'tickets-passes-for-woocommerce');
		$response['sNewStatus']      = $this->oFunctions->get_status_pill_html($sStatusLabel);
		$response['sNewUses']        = count($aStatisticResults) . ' / ' . $max_uses;
		$response['bMaxUsesReached'] = $bMaxUsesReached;
		wp_send_json_success($response);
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
		$response = array();
		check_ajax_referer('tpfw_ajax_settings_preview_ticket_qr', 'security');
		if(!$this->oFunctions->user_can_manage())
		{
			$response['sMessage'] = __('Current user does not have admin privileges', 'tickets-passes-for-woocommerce');
			wp_send_json_error($response);
		}

		$sTickietLogoImageDir = null;
		if(sanitize_text_field(wp_unslash($_POST['ticket_qr_image_id'] ?? '')) != null && sanitize_text_field(wp_unslash($_POST['ticket_qr_image_id'] ?? '')) != "" && sanitize_text_field(wp_unslash($_POST['ticket_qr_image_id'] ?? '')) > 0)
		{
			$sTickietLogoImageDir = get_attached_file(sanitize_text_field(wp_unslash($_POST['ticket_qr_image_id'] ?? '')), 'medium');	                
			if(!file_exists($sTickietLogoImageDir))
			{
				$sTickietLogoImageDir = null;
			}
		}      

		if(sanitize_text_field(wp_unslash($_POST['post_id'] ?? '')) != null && sanitize_text_field(wp_unslash($_POST['post_id'] ?? '')) != "" && sanitize_text_field(wp_unslash($_POST['post_id'] ?? '')) <= 0)
		{
            $response['sMessage'] = __('Could not find the post id', 'tickets-passes-for-woocommerce');
			wp_send_json_error($response);
		}      

		$post_id            = sanitize_text_field(wp_unslash($_POST['post_id'] ?? ''));
		$sPreviewTicketName = $post_id.'-ticket-preview';
		$this->oFunctions->create_qr_code(
			$sPreviewTicketName, 
			300, 
			10, 
			sanitize_text_field(wp_unslash($_POST['ticket_qr_text'] ?? '')), 
			$sTickietLogoImageDir, 
			$this->oFunctions->hex_to_color(sanitize_text_field(wp_unslash($_POST['ticket_qr_hex_background_color'] ?? ''))), 
			$this->oFunctions->hex_to_color(sanitize_text_field(wp_unslash($_POST['ticket_qr_hex_foreground_color'] ?? ''))), 
			$this->oFunctions->hex_to_color(sanitize_text_field(wp_unslash($_POST['ticket_qr_hex_label_color'] ?? ''))), 
			'preview',
			$sPreviewTicketName,
		);


		$response['sTicketPreviewURL'] = $this->oFunctions->get_preview_qr_upload_url().$sPreviewTicketName.'.webp';
		$response['sMessage']          = __('Ticket QR code preview image created ', 'tickets-passes-for-woocommerce');
		wp_send_json_success($response);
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
                'sMessage' => $oParentProduct->get_name().' (#'.$oParentProduct->get_id() . ') - ' . __('is missing a max usage value', 'tickets-passes-for-woocommerce'),
                'bStatus' => false,
            );
        }

        
        $iProductValidDuration  = get_post_meta($oParentProduct->get_id(), '_tpfw_ticket_valid_duration', true);;
        if($iProductValidDuration === null || $iProductValidDuration <= 0 || $iProductValidDuration === false || $iProductValidDuration === "")
        {
            return array(
                'sMessage' => $oParentProduct->get_name().' (#'.$oParentProduct->get_id() . ') - ' . __('is missing a valid duration value', 'tickets-passes-for-woocommerce'),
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
        
        
        $aTempTicketReset  = array();
        $aTempTicketDelete = array();
        $aTempGeneratedIDs = array();

        if(!empty($aExistsResult))
        {
            $iTempQTY = 0;
            foreach($aExistsResult as $iExistingTicketKey => $oExistingTicketResult)
            {
                // >= reinstated one row too many ($iTempQTY starts at 0), so a line that once had
                // more tickets than it does now handed the customer quantity+1 working QR codes.
                if($oOrderItem->get_quantity() > $iTempQTY)
                {                    
                    $aTempTicketReset[] = $oExistingTicketResult->nano_id;
                    $iTempQTY++;
                }
                else
                {
                    $aTempTicketDelete[] = $oExistingTicketResult->nano_id;
                }
            }

            if(!empty($aTempTicketReset))
            {
                $sTicketTableName                       = $wpdb->prefix . "tpfw_tickets";
                // One %s per nano_id: this query used to interpolate the id list and the timestamp
                // straight into the SQL string with no prepare() at all.
                $sNanoIDPlaceholders = implode(', ', array_fill(0, count($aTempTicketReset), '%s'));
                // phpcs:ignore WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- placeholder list is generated to match the array length.
                $wpdb->query($wpdb->prepare(
                	// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- query text is assembled from literal fragments only; every value goes through prepare().
                	'UPDATE %i SET deleted = NULL, updated = %s WHERE nano_id IN ('.$sNanoIDPlaceholders.')',
                	array_merge(array($sTicketTableName, $sCurrentDatetime), $aTempTicketReset)
                ));
            }

            if(!empty($aTempTicketDelete))
            {
                $sTicketTableName                       = $wpdb->prefix . "tpfw_tickets";
                // One %s per nano_id: this query used to interpolate the id list and the timestamp
                // straight into the SQL string with no prepare() at all.
                $sNanoIDPlaceholders = implode(', ', array_fill(0, count($aTempTicketDelete), '%s'));
                // phpcs:ignore WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- placeholder list is generated to match the array length.
                $wpdb->query($wpdb->prepare(
                	// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- query text is assembled from literal fragments only; every value goes through prepare().
                	'UPDATE %i SET deleted = %s, updated = %s WHERE nano_id IN ('.$sNanoIDPlaceholders.')',
                	array_merge(array($sTicketTableName, $sCurrentDatetime, $sCurrentDatetime), $aTempTicketDelete)
                ));
            }
        }
        if(((int)$oOrderItem->get_quantity()-(int)count($aTempTicketReset)) > 0)
        {
            for ($i = 1; $i <= ((int)$oOrderItem->get_quantity()-(int)count($aTempTicketReset)); $i++) 
            {
                $sStartDate = current_time('mysql');            
                if(get_post_meta($oParentProduct->get_id(), '_tpfw_ticket_predefined_start_date_enable', true) == 'yes')
                {                
                    $sStartDate = gmdate('Y-m-d H:i:s', strtotime(get_post_meta($oParentProduct->get_id(), '_tpfw_ticket_predefined_start_date', true)));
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
                $wpdb->query($oCreateTicketPrepared);
                $aTempGeneratedIDs[] = $sGeneratedNanoID;                          
            }
        }
        
        if(!empty($oOrderItem->get_meta_data()))
        {
            foreach($oOrderItem->get_meta_data() as $iMetaKey => $aMetaData)
            {
                if(str_contains($aMetaData->key, 'tpfw_ticket_id_')) 
                {								
                    $oOrderItem->delete_meta_data($aMetaData->key);
                }
            }
            $oOrderItem->save();
        }
        
        if(!empty($aTempGeneratedIDs))
        {
            $aTempTicketReset = array_merge($aTempGeneratedIDs, $aTempTicketReset);
        }

        if(!empty($aTempTicketReset))
        {            
            foreach(array_unique($aTempTicketReset) as $iTempTicketKey => $sTicketNanoID)
            {
                $oOrderItem->add_meta_data('tpfw_ticket_id_'.((int)$iTempTicketKey+1), $sTicketNanoID);
                $iProductID          = $oOrderItem->get_product_id();
                $sTicketLogoImageDir = null;
                $_ticket_qr_logo_id  = get_post_meta($iProductID, '_tpfw_ticket_qr_logo_id', true);
                if($_ticket_qr_logo_id != null && $_ticket_qr_logo_id != "" && $_ticket_qr_logo_id > 0)
                {
                    $sTicketLogoImageDir = get_attached_file($_ticket_qr_logo_id, 'medium');	                
                    if(!file_exists($sTicketLogoImageDir))
                    {
                        $sTicketLogoImageDir = null;
                    }
                }          
        
                $sTicketQRBackgroundHexColor = '#000000';
                if(get_post_meta($iProductID, '_tpfw_ticket_qr_background_color', true) != NULL && get_post_meta($iProductID, '_tpfw_ticket_qr_background_color', true) != "")
                {
                    $sTicketQRBackgroundHexColor = get_post_meta($iProductID, '_tpfw_ticket_qr_background_color', true);    
                }
                
                $sTicketQRForegroundHexColor = '#FFFFFF';
                if(get_post_meta($iProductID, '_tpfw_ticket_qr_foreground_color', true) != NULL && get_post_meta($iProductID, '_tpfw_ticket_qr_foreground_color', true) != "")
                {
                    $sTicketQRForegroundHexColor = get_post_meta($iProductID, '_tpfw_ticket_qr_foreground_color', true);    
                }
                
                $sTicketQRLabelHexColor      = '#000000';
                if(get_post_meta($iProductID, '_tpfw_ticket_qr_label_color', true) != NULL && get_post_meta($iProductID, '_tpfw_ticket_qr_label_color', true) != "")
                {
                    $sTicketQRLabelHexColor = get_post_meta($iProductID, '_tpfw_ticket_qr_label_color', true);    
                }
                
                $sTicketQRText               = "";
                if(get_post_meta($iProductID, '_tpfw_ticket_qr_label_text', true) != NULL && get_post_meta($iProductID, '_tpfw_ticket_qr_label_text', true) != "")
                {
                    $sTicketQRText = get_post_meta($iProductID, '_tpfw_ticket_qr_label_text', true);    
                }
        
                $this->oFunctions->create_qr_code(
                    get_rest_url().'tpfw/v1/scanner/checkin/'.$sTicketNanoID,                
                    300, 
                    10, 
                    $sTicketQRText, 
                    $sTicketLogoImageDir, 
                    $this->oFunctions->hex_to_color($sTicketQRBackgroundHexColor), 
                    $this->oFunctions->hex_to_color($sTicketQRForegroundHexColor), 
                    $this->oFunctions->hex_to_color($sTicketQRLabelHexColor),
                    'qr',
                    $sTicketNanoID
                );  
            }
            $oOrderItem->save();
        }
        
        return array(
            'sMessage' => __('Ticket for order line created', 'tickets-passes-for-woocommerce'),
            'bStatus' => true,
        );
    }

	/**
	 * Soft deletes every ticket and check-in record belonging to one order line and removes its QR files.
	 *
	 * Safe to call repeatedly - already-cancelled lines match nothing and return early.
	 *
	 * @param int           $iOrderID    Order id.
	 * @param int           $iCustomerID Customer user id the tickets belong to.
	 * @param WC_Order_Item $oOrderItem  The line item being cancelled.
	 * @return array{sMessage:string,bStatus:bool} Result suitable for an order note.
	 */
	public function cancel_ticket($iOrderID, $iCustomerID, $oOrderItem)
    {
        global $wpdb;
        $oExistsPrepared = $wpdb->prepare(
            'SELECT * FROM %i WHERE product_id = %d AND order_id = %d AND order_line_id = %d AND user_id = %d AND deleted IS NULL;',
            array(
				$wpdb->prefix . 'tpfw_tickets',                 
                $oOrderItem->get_product_id(), 
                $iOrderID, 
                $oOrderItem->get_id(),
                $iCustomerID                
            )            
        );

        // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- $oExistsPrepared is the return value of $wpdb->prepare() above.
        $oExistsResult = $wpdb->get_results($oExistsPrepared);
        if(empty($oExistsResult))
        {
            return array(
                'sMessage' => __('Ticket for this order line already seems to be cancelled', 'tickets-passes-for-woocommerce'),
                'bStatus' => false,
            );
        }

        $iQuantity                 = 1;
        $oOrder                    = wc_get_order($iOrderID);
        $sTicketTableName          = $wpdb->prefix . "tpfw_tickets";
        $sTicketStatisticTableName = $wpdb->prefix . "tpfw_tickets_stats";
        $sCurrentDatetime          = current_time('mysql');
        foreach($oExistsResult as $iExistResultKey => $oExistResult)
        {            
            
            $sUpdateTicketSQL 			= $wpdb->prepare('	UPDATE %i
                                                        SET deleted = %s, updated = %s
                                                        WHERE nano_id = %s', $sTicketTableName, $sCurrentDatetime, $sCurrentDatetime, $oExistResult->nano_id);
            // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- $sUpdateTicketSQL is the return value of $wpdb->prepare() above.
            $wpdb->get_results($sUpdateTicketSQL);

            $sTicketStatisticUpdateSQL 		= $wpdb->prepare('	UPDATE %i
                                                                SET deleted = %s, updated = %s
                                                                WHERE nano_id_fk = %s', $sTicketStatisticTableName, $sCurrentDatetime, $sCurrentDatetime, $oExistResult->nano_id);
            // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- $sTicketStatisticUpdateSQL is the return value of $wpdb->prepare() above.
            $wpdb->get_results($sTicketStatisticUpdateSQL);

            
            $this->oFunctions->delete_qr_code($oExistResult->nano_id);
            $oOrderItem->delete_meta_data('tpfw_ticket_id_'.$iQuantity);
			$oOrderItem->save();
			$oOrder->add_order_note(__('Ticket with ID', 'tickets-passes-for-woocommerce') . ': ' .$oExistResult->nano_id . ' ' . __('cancelled', 'tickets-passes-for-woocommerce'));
			$oOrder->save();	
            $iQuantity++;		            			
        }

        return array(
            'sMessage' => __('All related tickets have been cancelled', 'tickets-passes-for-woocommerce'),
            'bStatus' => false,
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
         * and in the {prefix}tickets table, so only the type slug needs overriding here.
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
        }
    }