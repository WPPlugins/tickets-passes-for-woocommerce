<?php
defined('ABSPATH') or die('No script kiddies please!');
/**
 * The core plugin class.
 *
 * Owns the plugin's identity strings (name, prefix, text domain, version) and decides
 * which subsystems to load based on the site's settings - see load_dependencies().
 * Instantiated once on 'init' by tpfw_init_plugin() and kept in the $tpfw_oMain global.
 *
 * @package Ticket_Timeslot_Pass_Products
 * @since   1.0.0
 * @author  Magnus V. <magvej@hotmail.com>
 */
class TPFW_Main
{
	protected $iVersion;
	protected $sPluginName;
	protected $sTextDomain;
	protected $sPrefix;
	protected $sPluginNameTag;

	protected $oAdmin;
	protected $oEmails;
	protected $oPassWCProduct;
	protected $oTicketWCProduct;
	protected $oTimeslotTicketWCProduct;
	protected $oAPI;
	protected $oScanner;
	protected $oFunctions;
	protected $oSettings;
	protected $oQRSettings;
	protected $oAPISettings;
	protected $oPassSettings;
	protected $oTicketSettings;
	protected $oTimeslotTicketSettings;

	protected $oCronjobs;

	protected $oTimeslotTicketDashboard;

	protected $oAnalyticsDashboard;

	protected $oTicketDashboard;
	protected $oTicketMyACcount;

	protected $oPassDashboard;
	protected $oPassMyACcount;

	protected $oDBInstaller;



	/**
	 * Establishes the plugin's identity strings and boots every enabled subsystem.
	 *
	 * @return void
	 */
	public function __construct() 
	{
		if(defined('TPFW_VERSION')) 
		{
			$this->iVersion = TPFW_VERSION;
		} 
		else 
		{
			$this->iVersion = '1.0.0';
		}

		$this->sPluginName  	= 'Tickets & Passes for WooCommerce';
		$this->sTextDomain  	= 'tickets-passes-for-woocommerce';
		$this->sPluginNameTag  	= 'ticket-pass-for-woocommerce';
		$this->sPrefix 			= 'tpfw';
		$this->load_dependencies();
	}


	
	/**
	 * Requires and instantiates the subsystems the site's settings have switched on.
	 *
	 * Everything is conditional, and the properties left unset stay null - callers that
	 * reach across to another subsystem (TPFW_Admin most of all) must null-check rather than
	 * assume all three product types exist.
	 *
	 * Order matters: the DB installer runs first so later classes can rely on their tables,
	 * and TPFW_Functions is shared by reference into every other class.
	 *
	 * @return void
	 */
	private function load_dependencies()
	{
		add_filter('woocommerce_order_item_get_formatted_meta_data', array($this,  'tpfw_thank_you_page_formatted_meta'), 10, 1);
		add_filter('woocommerce_order_item_display_meta_key',        array($this,  'tpfw_order_item_display_meta_key'), 10, 2);
		add_filter('woocommerce_order_item_display_meta_value',      array($this,  'tpfw_order_item_display_meta_value'), 10, 2);
		add_action('wp_enqueue_scripts', array($this, 'tpfw_cart_checkout_item_meta_styles'), 20);

		require_once dirname( __FILE__ ) . '/inc/db-installer/class--db-installer.php';
		$this->oDBInstaller				= new TPFW_DB_Installer($this->sPrefix);

		require_once dirname( __FILE__ ) . '/inc/functions/class--functions.php';
		$this->oFunctions				= new TPFW_Functions($this->sTextDomain, $this->sPrefix, $this->sPluginName, $this->sPluginNameTag);

		// Either toggle needs the routes: the built-in scanner page is itself a client of the
		// check-in endpoint. The API toggle is not about whether the routes exist but about who
		// may authenticate against them - get_basic_auth_user() turns outside callers away when
		// it is off.
		$bScannerEnabled = $this->oFunctions->is_scanner_enabled();
		if($this->oFunctions->is_api_enabled() || $bScannerEnabled)
		{
			require_once dirname( __FILE__ ) . '/inc/api/class--api.php';
			$this->oAPI 				= new TPFW_API($this->sTextDomain, $this->sPrefix, $this->sPluginName, $this->sPluginNameTag, $this->oFunctions);

			// Not loading the scanner class at all is what removes both the /check-in/ route and
			// its menu link.
			if($bScannerEnabled)
			{
				require_once dirname( __FILE__ ) . '/inc/scanner/class--scanner.php';
				$this->oScanner 		= new TPFW_Scanner($this->sTextDomain, $this->sPrefix, $this->sPluginName, $this->sPluginNameTag, $this->oFunctions);
			}
		}

		require_once dirname( __FILE__ ) . '/inc/emails/class--emails.php';
		$this->oEmails 					= new TPFW_Emails($this->sTextDomain, $this->sPrefix, $this->sPluginName, $this->sPluginNameTag, $this->oFunctions);
		
		
		$aGeneralSettings = get_option('tpfw_general_settings_options');				
		if(isset($aGeneralSettings['bEnablePassProduct']) && $aGeneralSettings['bEnablePassProduct'] == 1)
		{
			require_once dirname( __FILE__ ) . '/inc/pass-wc-product/class--pass-wc-product.php';
			$this->oPassWCProduct		= new TPFW_Pass_WC_Product($this->sTextDomain, $this->sPrefix, $this->sPluginName, $this->sPluginNameTag, $this->oFunctions);
								
			require_once dirname( __FILE__ ) . '/inc/pass-wc-myaccount/class--pass-wc-myaccount.php';
			$this->oPassMyACcount 	= new TPFW_Pass_WC_MyAccount($this->sTextDomain, $this->sPrefix, __('TPFW - Pass My Account', 'tickets-passes-for-woocommerce'), $this->sPluginNameTag, $this->oFunctions);			
		}
		
		
		if(isset($aGeneralSettings['bEnableTicketProduct']) && $aGeneralSettings['bEnableTicketProduct'] == 1)
		{		
			require_once dirname( __FILE__ ) . '/inc/ticket-wc-product/class--ticket-wc-product.php';
			$this->oTicketWCProduct			= new TPFW_Ticket_WC_Product($this->sTextDomain, $this->sPrefix, $this->sPluginName, $this->sPluginNameTag, $this->oFunctions);		
		}
		

		if(isset($aGeneralSettings['bEnableTimeslotProduct']) && $aGeneralSettings['bEnableTimeslotProduct'] == 1)
		{
			require_once dirname( __FILE__ ) . '/inc/timeslot-ticket-wc-product/class--timeslot-ticket-wc-product.php';
			$this->oTimeslotTicketWCProduct	= new TPFW_Timeslot_Ticket_WC_Product($this->sTextDomain, $this->sPrefix, $this->sPluginName, $this->sPluginNameTag, $this->oFunctions);
						
			require_once dirname( __FILE__ ) . '/inc/cronjobs/class--cronjobs.php';
			$this->oCronjobs	= new TPFW_Cronjobs($this->sTextDomain, $this->sPrefix, $this->sPluginName, $this->sPluginNameTag, $this->oFunctions);
		}
		

		if((isset($aGeneralSettings['bEnableTimeslotProduct']) && $aGeneralSettings['bEnableTimeslotProduct'] == 1) || (isset($aGeneralSettings['bEnableTicketProduct']) && $aGeneralSettings['bEnableTicketProduct'] == 1))
		{						
			require_once dirname( __FILE__ ) . '/inc/ticket-wc-myaccount/class--ticket-wc-myaccount.php';
			$this->oTicketMyACcount 		= new TPFW_Ticket_WC_MyAccount($this->sTextDomain, $this->sPrefix, __('TPFW - Ticket MyAccount', 'tickets-passes-for-woocommerce'), $this->sPluginNameTag, $this->oFunctions);					
			
			require_once dirname( __FILE__ ) . '/inc/cronjobs/class--cronjobs.php';
			$this->oCronjobs	= new TPFW_Cronjobs($this->sTextDomain, $this->sPrefix, $this->sPluginName, $this->sPluginNameTag, $this->oFunctions);
		}		

		if(is_admin())
		{
		

			require_once dirname( __FILE__ ) . '/inc/settings/class--settings.php';
			$this->oSettings 				= new TPFW_Settings($this->sTextDomain, $this->sPrefix, __('TPFW - Settings', 'tickets-passes-for-woocommerce'), $this->sPluginNameTag, $this->oFunctions);
			

			if(isset($aGeneralSettings['bEnableAnalytics']) && $aGeneralSettings['bEnableAnalytics'] == 1)
			{		
				require_once dirname( __FILE__ ) . '/inc/analytics-dashboard/class--analytics-dashboard.php';
				$this->oAnalyticsDashboard			= new TPFW_Analytics_Dashboard($this->sTextDomain, $this->sPrefix, $this->sPluginName, $this->sPluginNameTag, $this->oFunctions);		
			}

			require_once dirname( __FILE__ ) . '/inc/api/class--api-settings.php';
			$this->oAPISettings 					= new TPFW_API_Settings($this->sTextDomain, $this->sPrefix, $this->sPluginName, $this->sPluginNameTag, $this->oFunctions);

			require_once dirname( __FILE__ ) . '/inc/pass-settings/class--pass-settings.php';
			$this->oPassSettings 				= new TPFW_Pass_Settings($this->sTextDomain, $this->sPrefix, $this->sPluginName, $this->sPluginNameTag, $this->oFunctions);

			require_once dirname( __FILE__ ) . '/inc/ticket-settings/class--ticket-settings.php';
			$this->oTicketSettings 				= new TPFW_Ticket_Settings($this->sTextDomain, $this->sPrefix, $this->sPluginName, $this->sPluginNameTag, $this->oFunctions);

			require_once dirname( __FILE__ ) . '/inc/timeslot-ticket-settings/class--timeslot-ticket-settings.php';
			$this->oTimeslotTicketSettings 			= new TPFW_Timeslot_Ticket_Settings($this->sTextDomain, $this->sPrefix, $this->sPluginName, $this->sPluginNameTag, $this->oFunctions);


			if(isset($aGeneralSettings['bEnableTicketProduct']) && $aGeneralSettings['bEnableTicketProduct'] == 1)
			{
				require_once dirname( __FILE__ ) . '/inc/ticket-dashboard/class--ticket-dashboard.php';
				$this->oTicketDashboard 		= new TPFW_Ticket_Dashboard($this->sTextDomain, $this->sPrefix, __('TPFW - Ticket Dashboard', 'tickets-passes-for-woocommerce'), $this->sPluginNameTag, $this->oFunctions);
			}
			if(isset($aGeneralSettings['bEnableTimeslotProduct']) && $aGeneralSettings['bEnableTimeslotProduct'] == 1)
			{
				require_once dirname( __FILE__ ) . '/inc/timeslot-ticket-dashboard/class--timeslot-ticket-dashboard.php';
				$this->oTimeslotTicketDashboard 		= new TPFW_Timeslot_Ticket_Dashboard($this->sTextDomain, $this->sPrefix, __('TPFW - Ticket Dashboard', 'tickets-passes-for-woocommerce'), $this->sPluginNameTag, $this->oFunctions);
			}

			if(isset($aGeneralSettings['bEnablePassProduct']) && $aGeneralSettings['bEnablePassProduct'] == 1)
			{
				require_once dirname( __FILE__ ) . '/inc/pass-dashboard/class--pass-dashboard.php';
				$this->oPassDashboard 	= new TPFW_Pass_Dashboard($this->sTextDomain, $this->sPrefix, __('TPFW - Pass Dashboard', 'tickets-passes-for-woocommerce'), $this->sPluginNameTag, $this->oFunctions);
			}
						
			require_once dirname( __FILE__ ) . '/inc/admin/class--admin.php';
			$this->oAdmin 		= new TPFW_Admin($this->sTextDomain, $this->sPrefix, $this->sPluginName, $this->sPluginNameTag, $this->oFunctions, $this->oPassWCProduct, $this->oTicketWCProduct, $this->oTimeslotTicketWCProduct);	
		}
	}
		


	/**
	 * @return string Human readable plugin name.
	 */
	public function get_plugin_name()
	{
		return $this->sPluginName;
	}



	/**
	 * @return string Plugin version, from TPFW_VERSION.
	 */
	public function get_plugin_version() 
	{
		return $this->iVersion;
	}



	/**
	 * @return string Translation text domain.
	 */
	public function get_plugin_text_domain() 
	{
		return $this->sTextDomain;
	}



	/**
	 * @return string Option/handle prefix ('tpfw').
	 */
	public function get_plugin_prefix() 
	{
		return $this->sPrefix;
	}



	/**
	 * @return TPFW_Admin|null Null outside wp-admin.
	 */
	public function get_plugin_admin() 
	{
		return $this->oAdmin;
	}



	/**
	 * @return TPFW_Functions The shared helper instance.
	 */
	public function get_plugin_function()
	{
		return $this->oFunctions;
	}

	

	/**
	 * @return TPFW_Settings|null Null outside wp-admin.
	 */
	public function get_plugin_settings() 
	{
		return $this->oSettings;
	}

	// The Cart/Checkout blocks render every woocommerce_get_item_data() entry (pass,
	// ticket and timeslot products all add several - names, ids, start/end, cooldowns)
	// as inline <span> elements joined with " / ", which reads fine for a single
	// variation attribute but runs together once a product contributes 4-5 rows.
	/**
	 * Forces one line per item meta row in the Cart/Checkout blocks.
	 *
	 * The blocks render every woocommerce_get_item_data() entry as an inline <span> joined
	 * with " / ". That reads fine for a single variation attribute, but pass, ticket and
	 * timeslot products each contribute four or five rows (names, ids, start/end, cooldowns)
	 * and they run together into one unreadable line.
	 *
	 * @return void
	 */
	public function tpfw_cart_checkout_item_meta_styles()
	{
		if(!is_cart() && !is_checkout()) return;
		wp_add_inline_style('woocommerce-general', '.wc-block-components-product-details>span{display:block}.wc-block-components-product-details>span [aria-hidden="true"]{display:none}');
	}
	/**
	 * Cleans up the item meta shown on the order/thank-you page.
	 *
	 * Drops the internal bookkeeping keys the customer has no use for (reservation and
	 * timeslot ids) and gives the rest translated, human labels.
	 *
	 * @param array $formatted_meta Meta objects WooCommerce is about to display.
	 * @return array The filtered set.
	 */
	/**
	 * Gives this plugin's order line meta readable labels wherever WooCommerce prints it.
	 *
	 * The keys carry the plugin prefix so they cannot collide with another plugin's, which is
	 * right for storage but not something a shop manager should have to read on the order screen.
	 *
	 * @param string $sDisplayKey Label WooCommerce is about to print.
	 * @param object $oMeta       The meta being displayed.
	 * @return string
	 */
	public function tpfw_order_item_display_meta_key($sDisplayKey, $oMeta)
	{
		if(!isset($oMeta->key))
		{
			return $sDisplayKey;
		}

		$aLabels = array(
			'tpfw_firstname'      => __('First Name', 'tickets-passes-for-woocommerce'),
			'tpfw_lastname'       => __('Last Name', 'tickets-passes-for-woocommerce'),
			'tpfw_email'          => __('Email', 'tickets-passes-for-woocommerce'),
			// Both start keys are the near end of the same window and tpfw_valid_to is its far
			// end, so the order line reads like the cart and checkout it came from.
			'tpfw_start_date'     => __('Valid from', 'tickets-passes-for-woocommerce'),
			'tpfw_predefined_date' => __('Valid from', 'tickets-passes-for-woocommerce'),
			'tpfw_valid_to'       => __('Valid to', 'tickets-passes-for-woocommerce'),
			'tpfw_timeslot_start' => __('Start', 'tickets-passes-for-woocommerce'),
			'tpfw_timeslot_end'   => __('End', 'tickets-passes-for-woocommerce'),
		);
		if(isset($aLabels[$oMeta->key]))
		{
			return $aLabels[$oMeta->key];
		}

		if(preg_match('/^tpfw_pass_id_\d+$/', $oMeta->key))
		{
			return __('Pass ID', 'tickets-passes-for-woocommerce');
		}
		if(preg_match('/^tpfw_(?:timeslot_)?ticket_id_(\d+)$/', $oMeta->key, $aMatch))
		{
			/* translators: %d: running number of the ticket within the order, e.g. "Ticket ID #2". */
			return sprintf(__('Ticket ID #%d', 'tickets-passes-for-woocommerce'), $aMatch[1]);
		}

		return $sDisplayKey;
	}

	/**
	 * Prints the customer-picked start date in the shop's own date format.
	 *
	 * It is stored as Y-m-d because create_ticket() and create_pass() parse it back, but it now
	 * sits next to a "Valid to" that was formatted when it was written - so the pair would
	 * otherwise be shown in two different formats on the same order line.
	 *
	 * @param string $sDisplayValue Value WooCommerce is about to print.
	 * @param object $oMeta         The meta being displayed.
	 * @return string
	 */
	public function tpfw_order_item_display_meta_value($sDisplayValue, $oMeta)
	{
		if(!isset($oMeta->key) || $oMeta->key != 'tpfw_start_date') return $sDisplayValue;

		return gmdate($this->oFunctions->get_datetime_format('date'), strtotime($oMeta->value));
	}

	/**
	 * Filters the order line item meta shown on the thank-you page and in My Account.
	 *
	 * Hides the internal reservation keys, and swaps the raw tpfw_* meta keys for their
	 * translated labels. Admin screens are left untouched so the raw keys stay searchable
	 * there. Callback for woocommerce_order_item_get_formatted_meta_data.
	 *
	 * @param array $formatted_meta Meta objects keyed by meta id.
	 * @return array The filtered set with display keys translated.
	 */
	public function tpfw_thank_you_page_formatted_meta($formatted_meta)
	{
		if(is_admin()) return $formatted_meta;
		$temp_metas = [];
        foreach($formatted_meta as $key => $meta) 
        {
            if(isset($meta->key) && !in_array($meta->key, ['tpfw_reservation_id', 'tpfw_reservation_time', 'tpfw_timeslot_id']))
            {
				if($meta->key == 'tpfw_firstname') 		{ $meta->display_key = __('First Name', 'tickets-passes-for-woocommerce'); }
				if($meta->key == 'tpfw_lastname') 		{ $meta->display_key = __('Last Name', 'tickets-passes-for-woocommerce'); }
				if($meta->key == 'tpfw_timeslot_start') { $meta->display_key = __('Start', 'tickets-passes-for-woocommerce'); }
				if($meta->key == 'tpfw_timeslot_end') 	{ $meta->display_key = __('End', 'tickets-passes-for-woocommerce'); }
				if($meta->key == 'tpfw_email') 			{ $meta->display_key = __('Email', 'tickets-passes-for-woocommerce'); }
				if(preg_match('/^tpfw_pass_id_\d+$/', $meta->key)) 	{ $meta->display_key = __('Pass ID', 'tickets-passes-for-woocommerce'); }
				/* translators: %d: running number of the ticket within the order, e.g. "Ticket ID #2". */
				if(preg_match('/^tpfw_ticket_id_(\d+)$/', $meta->key, $aTicketIdMatch)) 	{ $meta->display_key = sprintf(__('Ticket ID #%d', 'tickets-passes-for-woocommerce'), $aTicketIdMatch[1]); }
                $temp_metas[$key] = $meta;
            }
        }
        return $temp_metas;
    }
}