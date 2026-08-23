<?php
defined('ABSPATH') or die('No script kiddies please!');

/**
 * Registers the plugin's Gutenberg blocks and serves the calendar block's product lookup.
 *
 * @package Ticket_Timeslot_Pass_Products
 */
class TPFW_Blocks
{
	protected $sPluginName;
	protected $sPluginNameTag;
	protected $sTextDomain;
	protected $sPrefix;
	protected $oFunctions;

	/**
	 * Wires up the block subsystem.
	 *
	 * @param string       $sTextDomain    Translation text domain.
	 * @param string       $sPrefix        Option/handle prefix for the plugin ('tpfw').
	 * @param string       $sPluginName    Human readable plugin name.
	 * @param string       $sPluginNameTag Slugified plugin name.
	 * @param TPFW_Functions $oFunctions    Shared helper instance.
	 */
	public function __construct($sTextDomain, $sPrefix, $sPluginName, $sPluginNameTag, $oFunctions) 
	{
		$this->sPluginName 		= $sPluginName;
		$this->sPluginNameTag 	= $sPluginNameTag;
		$this->sTextDomain 		= $sTextDomain;
		$this->sPrefix 			= $sPrefix;
		$this->oFunctions		= $oFunctions;
		$this->run();
	}

	/**
	 * Registers the block hooks.
	 *
	 * The calendar product lookup is bound to wp_ajax_nopriv as well as wp_ajax: the
	 * calendar block renders for logged out visitors too, and it only ever reads data
	 * that is already public.
	 *
	 * @return void
	 */
	public function run()
	{		
		add_action('init', array($this, 'add_blocks'));
		
		//AJAX - GET CALENDAR BLOCK PRODUCTS, FOR UPCOMING "EVENTS"/"ITEMS)"
		add_action('wp_ajax_tpfw_get_calendar_block_products', array($this, 'ajax_get_calendar_block_products_callback'));
		add_action('wp_ajax_nopriv_tpfw_get_calendar_block_products', array($this, 'ajax_get_calendar_block_products_callback'));
	}	


	
	/**
	 * Registers every block in blocks-manifest.php, using the cheapest API the running
	 * WordPress version offers.
	 *
	 * wp_register_block_types_from_metadata_collection() (6.8+) reads the whole manifest
	 * in one go; 6.7 can at least warm the metadata cache; older versions fall back to a
	 * register_block_type() call per block.
	 *
	 * @return void
	 */
	function add_blocks() 
	{	
		if(function_exists('wp_register_block_types_from_metadata_collection')) // Function introduced in WordPress 6.8. 
		{ 
			wp_register_block_types_from_metadata_collection( __DIR__ . '', __DIR__ . '/blocks-manifest.php' );
		} 
		else 
		{
			if(function_exists('wp_register_block_metadata_collection')) // Function introduced in WordPress 6.7.
			{ 
				wp_register_block_metadata_collection( __DIR__ . '', __DIR__ . '/blocks-manifest.php' );
			}
			$manifest_data = require __DIR__ . '/blocks-manifest.php';
			foreach(array_keys($manifest_data) as $block_type ) 
			{
				register_block_type( __DIR__ . "/{$block_type}" );
			}
		}				
	}

	/**
	 * AJAX: renders the product cards shown when a calendar day is clicked.
	 *
	 * Public on purpose - the calendar block is front end and must work for logged out,
	 * page-cached visitors, so there is no nonce. That makes the product id list attacker
	 * controlled, hence the visibility filter (published and not password protected only)
	 * and the hard cap on how many ids one request may ask for.
	 *
	 * Sends { success, data: { sMessage, sHTMLContent } } and exits.
	 *
	 * @return void
	 */
	function ajax_get_calendar_block_products_callback()
	{
		$response = array();
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- public wp_ajax_nopriv endpoint that only reads published product data and renders it; no state is changed and a nonce would break anonymous cached visitors.
		if(!isset($_POST['aProducts']) || empty($_POST['aProducts']) || !is_array(map_deep(wp_unslash($_POST['aProducts'] ?? array()), 'sanitize_text_field')))
		{
			$response['sMessage'] = __('No products to fetch given', 'tickets-passes-for-woocommerce');
			wp_send_json_error($response);
		}

		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- public wp_ajax_nopriv endpoint that only reads published product data and renders it; no state is changed and a nonce would break anonymous cached visitors.
		if(!isset($_POST['sDate']) || empty($_POST['sDate']))
		{
			$response['sMessage'] = __('No date to fetch given', 'tickets-passes-for-woocommerce');
			wp_send_json_error($response);
		}

		$sDateTimeFormat = $this->oFunctions->get_datetime_format('date');
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- public wp_ajax_nopriv endpoint that only reads published product data and renders it; no state is changed and a nonce would break anonymous cached visitors.
		$aProducts       = array_map('absint', map_deep(wp_unslash($_POST['aProducts'] ?? array()), 'sanitize_text_field'));

		// Unauthenticated callers control this list. Left unbounded, a single request asking for
		// ten thousand ids meant ten thousand wc_get_product() loads plus image markup - a cheap
		// way to pin the whole site. A calendar day never legitimately holds more than a handful.
		$aProducts       = array_slice(array_unique(array_filter($aProducts)), 0, 50);

		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- public wp_ajax_nopriv endpoint that only reads published product data and renders it; no state is changed and a nonce would break anonymous cached visitors.
		$iDateTimestamp  = strtotime(sanitize_text_field(wp_unslash($_POST['sDate'] ?? '')));
		if($iDateTimestamp === false)
		{
			$response['sMessage'] = __('Date given could not be understood', 'tickets-passes-for-woocommerce');
			wp_send_json_error($response);
		}

		$sDate           = gmdate($sDateTimeFormat, $iDateTimestamp);

		ob_start();
		foreach($aProducts as $iProductKey => $iProductID)
		{
			$oProduct = wc_get_product($iProductID);
			if(!$oProduct) continue;

			// This route is also registered for wp_ajax_nopriv, so anyone could POST arbitrary
			// ids and read back the image and short description of drafts, private and
			// password protected products. Only publicly visible ones may be rendered.
			if($oProduct->get_status() !== 'publish' || post_password_required($oProduct->get_id())) continue;

			?>
				<div class="modal-product-item">
					<div class="product-image"><?php echo wp_kses_post($oProduct->get_image()); ?></div>
					<div class="product-description">
						<p><?php echo wp_kses_post($oProduct->get_short_description()); ?></p>
					</div>
					<div class="product-date"><?php echo esc_html($sDate); ?></div>
					<div class="product-button-wrapper">
						<button class="product-view-btn">
							<a href="<?php echo esc_url($oProduct->get_permalink()); ?>">
								<?php echo esc_html__('View product', 'tickets-passes-for-woocommerce');?>
							</a>
						</button>
					</div>
				</div>
			<?php

		}
		$sHTMLContent             = ob_get_clean();
		
		$response['sHTMLContent'] = $sHTMLContent;
		wp_send_json_success($response);
	}
}