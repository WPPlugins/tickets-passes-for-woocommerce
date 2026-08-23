<?php
defined('ABSPATH') or die('No script kiddies please!');

/**
 * API settings tab: check-in behaviour, scanner access and the status colours.
 *
 * Stores its own tpfw_api_settings_options option, which TPFW_API and the scanner page both
 * read. Toggling the scanner here changes the rewrite rules, so saving schedules a flush -
 * see ajax_save_tpfw_api_settings_callback().
 *
 * @package Ticket_Timeslot_Pass_Products
 */
class TPFW_API_Settings
{
	protected $sPluginName;
	protected $sPluginNameTag;
	protected $sTextDomain;
	protected $sPrefix;
	protected $oFunctions;

	/**
	 * @param string        $sTextDomain    Translation text domain.
	 * @param string        $sPrefix        Option/handle prefix for the plugin ('tpfw').
	 * @param string        $sPluginName    Human readable plugin name.
	 * @param string        $sPluginNameTag Slugified plugin name.
	 * @param TPFW_Functions $oFunctions     Shared helper instance.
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
	 * Registers the admin page, its assets and its save handler.
	 *
	 * @return void
	 */
	public function run()
	{
		add_action('admin_enqueue_scripts', array($this, 'enqueue_script_admin'));
		
		add_action('admin_enqueue_scripts', array($this, 'enqueue_css_settings'));

		add_action('admin_init', array($this, 'theme_settings_init'));
		add_action('admin_menu', array($this, 'add_settings_page'));
		
		add_action('wp_ajax_tpfw_ajax_save_tpfw_api_settings', array($this, 'ajax_save_tpfw_api_settings_callback'));
			
		add_filter('submenu_file', array($this, 'tpfw_menu_filter'));
	}
	

	/**
	 * Registers the option group so settings_fields() can emit a valid nonce for it.
	 *
	 * This screen writes tpfw_api_settings_options and nothing else - it used to register
	 * two unrelated groups ('tpfw_settings_options', which no code ever reads, and the
	 * Emails tab's own group) while settings_fields() below asked for the API group, so the
	 * nonce it printed belonged to a group that had never been registered.
	 *
	 * @return void
	 */
	public function theme_settings_init()
	{
		register_setting('tpfw_api_settings_options', 'tpfw_api_settings_options', array('type' => 'array', 'sanitize_callback' => array($this->oFunctions, 'sanitize_api_settings'), 'default' => array()));
	}


	/**
	 * Hides the auto-generated duplicate of the parent menu from the submenu.
	 *
	 * add_menu_page() always mirrors the top-level item as its own first submenu entry. The
	 * parent has no callback here - the first real submenu is the landing screen - so that
	 * mirror would be a dead link.
	 *
	 * @param string $submenu_file Submenu file WordPress is about to mark current.
	 * @return string Passed through unchanged; this filter is used only for its side effect.
	 */
	public function tpfw_menu_filter($submenu_file) 
	{
		global $plugin_page;	
		$hidden_submenus = array(
			'tpfw' => true,
		);
	
		foreach($hidden_submenus as $submenu => $unused) 
		{
			if($unused) remove_submenu_page('tpfw', $submenu);
		}
	
		return $submenu_file;
	}


	
	/**
	 * Adds this tab to the plugin's admin menu.
	 *
	 * The sub-tabs hang off a 'hidden-tpfw' parent that is never rendered: they are reached
	 * through the tab strip print_settings_navigation() prints on every settings screen, not
	 * from the sidebar.
	 *
	 * @return void
	 */
	public function add_settings_page() 
	{	
		add_submenu_page(
			'hidden-tpfw',
			__('Scanner / API Settings', 'tickets-passes-for-woocommerce'),
			__('Scanner / API Settings', 'tickets-passes-for-woocommerce'),
			'manage_woocommerce',
			'tpfw-api-settings',
			array($this, 'theme_settings_page'), 
		);
	}



	/**
	 * Renders the settings screen.
	 *
	 * @return void
	 */
	public function theme_settings_page() 
	{
		$this->page_content();
	}



	/**
	 * Outputs the shared tab navigation and includes the field markup for this tab.
	 *
	 * @return void
	 */
	public function page_content()
	{		
		$this->oFunctions->print_settings_navigation('api');		
		wp_nonce_field('update-options');
		settings_fields('tpfw_api_settings_options');
		$settingsOptions = $this->oFunctions->get_api_settings_options();
		include('setting-pages/api-page-content.php');		
	}



    /**
     * Loads this tab's script with its save nonce and translated strings.
     *
     * @return void
     */
    public function enqueue_script_admin()
    {
		global $pagenow;
        $aParams = array
        (
            'aNonces'     => $this->oFunctions->get_ajax_nonces(array('ajax_save_tpfw_api_settings')),
            // The save reloads the page on success; without this a rejected save left the
            // pre-save values on screen with no indication anything had gone wrong.
            'translations' => array(
                'sSaveFailed' => __('The settings could not be saved. Please try again.', 'tickets-passes-for-woocommerce'),
            ),
        );

		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only check of the current admin screen to decide whether to enqueue assets; no state is changed.
		if(isset($pagenow) && $pagenow == 'admin.php' && isset($_GET['page']) && sanitize_text_field(wp_unslash($_GET['page'] ?? '')) == 'tpfw-api-settings')
    	{
	        wp_register_script($this->sPrefix.'api-settings', plugins_url('', __FILE__).'/js/api-settings.js', array('jquery'), filemtime(dirname(__FILE__).'/js/api-settings.js'), true);
	        wp_enqueue_script($this->sPrefix.'api-settings');
	        wp_localize_script($this->sPrefix.'api-settings', 'tpfwParamsApiSettings', $aParams);
	        $this->oFunctions->enqueue_help_tip_assets();
    	}
    }



	/**
	 * Loads this tab's stylesheet, and only on this tab.
	 *
	 * @return void
	 */
	public function enqueue_css_settings()
    {
		global $pagenow;

		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only check of the current admin screen to decide whether to enqueue assets; no state is changed.
		if(isset($pagenow) && $pagenow == 'admin.php' && isset($_GET['page']) && sanitize_text_field(wp_unslash($_GET['page'] ?? '')) == 'tpfw-api-settings')
		{
			wp_enqueue_style($this->sPrefix.'api-settings', plugins_url('', __FILE__).'/css/api-settings.css', array(), filemtime(dirname(__FILE__).'/css/api-settings.css'));
		}
	}

	/**
	 * Saves the API settings tab.
	 *
	 * Requires the admin nonce and manage_woocommerce. Every value is sanitized before it is
	 * stored, and the write merges into the existing option rather than replacing it - the
	 * other tabs keep their own keys in the same option array.
	 *
	 * @return void
	 */
	public function ajax_save_tpfw_api_settings_callback()
	{
		$response = array();
		check_ajax_referer('tpfw_ajax_save_tpfw_api_settings', 'security');
		if(!$this->oFunctions->user_can_manage())
		{
			$response['sMessage'] = __('Current user does not have admin privileges', 'tickets-passes-for-woocommerce');
			wp_send_json_error($response);
		}
			
		$bEnableAPI = 0;
		if(isset($_POST['bEnableAPI']) && !empty($_POST['bEnableAPI']))
		{
			$bEnableAPI = 1;
		}

		$bEnableScanner = 0;
		if(isset($_POST['bEnableScanner']) && !empty($_POST['bEnableScanner']))
		{
			$bEnableScanner = 1;
		}

		$status_406     = "";
		if(sanitize_text_field(wp_unslash($_POST['status_406'] ?? '')) != "")
		{
			$status_406     = '#'.preg_replace( '/[^a-z0-9 ]/i', '', sanitize_text_field(wp_unslash($_POST['status_406'] ?? '')));
			if(!preg_match('/^#[a-f0-9]{6}$/i', $status_406))
			{
				$response['sMessage'] = __('Status 406 color is not a valid HEX format color', 'tickets-passes-for-woocommerce');
				wp_send_json_error($response);
			}
		}

		$status_202     = "";
		if(sanitize_text_field(wp_unslash($_POST['status_202'] ?? '')) != "")
		{
			$status_202     = '#'.preg_replace( '/[^a-z0-9 ]/i', '', sanitize_text_field(wp_unslash($_POST['status_202'] ?? '')));
			if(!preg_match('/^#[a-f0-9]{6}$/i', $status_202))
			{
				$response['sMessage'] = __('Status 406 color is not a valid HEX format color', 'tickets-passes-for-woocommerce');
				wp_send_json_error($response);
			}
		}

		$status_200     = "";
		if(sanitize_text_field(wp_unslash($_POST['status_200'] ?? '')) != "")
		{
			$status_200     = '#'.preg_replace( '/[^a-z0-9 ]/i', '', sanitize_text_field(wp_unslash($_POST['status_200'] ?? '')));
			if(!preg_match('/^#[a-f0-9]{6}$/i', $status_200))
			{
				$response['sMessage'] = __('Status 406 color is not a valid HEX format color', 'tickets-passes-for-woocommerce');
				wp_send_json_error($response);
			}
		}

		$aTPFWSettings = array(
			'bEnableAPI'     => $bEnableAPI,
			'bEnableScanner' => $bEnableScanner,
			'status_406'     => $status_406,
			'status_202'     => $status_202,
			'status_200'     => $status_200,
		);
		update_option('tpfw_api_settings_options', $aTPFWSettings);

		// Turning the scanner on or off adds or removes the /check-in/ rewrite rule, and
		// that rule set is cached until something flushes it. Clearing the version option makes
		// tpfw_maybe_flush_rewrites() do the flush on the very next request, once 'init' has run
		// and the rules have actually been registered.
		delete_option('tpfw_rewrite_version');

		$response['sMessage']              = __('Scanner / API Settings have successfully been updated', 'tickets-passes-for-woocommerce');
		wp_send_json_success($response);
	}
}