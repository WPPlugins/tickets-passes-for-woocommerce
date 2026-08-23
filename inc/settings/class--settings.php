<?php
defined('ABSPATH') or die('No script kiddies please!');

/**
 * General settings tab: the plugin's top-level admin menu and its site-wide options.
 *
 * Owns the 'tpfw' menu every other settings tab and dashboard hangs off, and stores the
 * keys shared across product types (analytics toggle, date format) in
 * tpfw_general_settings_options.
 *
 * @package Ticket_Timeslot_Pass_Products
 */
class TPFW_Settings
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
		
		add_action('wp_ajax_tpfw_ajax_save_tpfw_general_settings', array($this, 'ajax_save_tpfw_general_settings_callback'));
		
		add_filter('submenu_file', array($this, 'tpfw_menu_filter'));		
	}


	/**
	 * Registers the option group so settings_fields() can emit a valid nonce for it.
	 *
	 * @return void
	 */
	public function theme_settings_init()
	{		
		register_setting('tpfw_general_settings_options', 'tpfw_general_settings_options', array('type' => 'array', 'sanitize_callback' => array($this->oFunctions, 'sanitize_general_settings'), 'default' => array()));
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
	 * Adds the plugin's top-level menu and its Settings entry.
	 *
	 * @return void
	 */
	public function add_settings_page() 
	{
		add_menu_page(
			// page_title, which becomes the browser <title> for every screen under this menu.
			// It was __('') - an empty msgid, which gettext reserves for file headers, so it
			// could never be translated and left the admin page title blank.
			__('Ticket & Passes', 'tickets-passes-for-woocommerce'),
			__('Ticket & Passes', 'tickets-passes-for-woocommerce'),
			'manage_woocommerce',
			'tpfw', //slug
			"",
			'dashicons-menu-alt3',
			58
		);

		add_submenu_page(
			'tpfw',
			__('Settings', 'tickets-passes-for-woocommerce'),
			__('Settings', 'tickets-passes-for-woocommerce'),
			'manage_woocommerce',
			'tpfw-settings',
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
		$this->oFunctions->print_settings_navigation('general');
		wp_enqueue_media();
		wp_nonce_field('update-options');
		settings_fields('tpfw_general_settings_options');
		$settingsOptions = get_option('tpfw_general_settings_options');		
		include('setting-pages/page-content.php');		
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
		if(isset($pagenow) && $pagenow == 'admin.php' && isset($_GET['page']) && sanitize_text_field(wp_unslash($_GET['page'] ?? '')) == 'tpfw-settings')
		{
			wp_enqueue_style($this->sPrefix.'settings', plugins_url('', __FILE__).'/css/settings.css', array(), filemtime(dirname(__FILE__).'/css/settings.css'));
		}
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
            'aNonces' => $this->oFunctions->get_ajax_nonces(array('ajax_save_tpfw_general_settings')),
            'translations' => array
            (
                'sSaveFailed' => __('Failed to save settings.', 'tickets-passes-for-woocommerce'),
            ),
        );

		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only check of the current admin screen to decide whether to enqueue assets; no state is changed.
		if(isset($pagenow) && $pagenow == 'admin.php' && isset($_GET['page']) && sanitize_text_field(wp_unslash($_GET['page'] ?? '')) == 'tpfw-settings')
    	{
	        wp_register_script($this->sPrefix.'settings-admin', plugins_url('', __FILE__).'/js/settings-admin.js', array('jquery'), filemtime(dirname(__FILE__).'/js/settings-admin.js'), true);
	        wp_enqueue_script($this->sPrefix.'settings-admin');
	        wp_localize_script($this->sPrefix.'settings-admin', 'tpfwParamsSettingsAdmin', $aParams);
	        $this->oFunctions->enqueue_help_tip_assets();
    	}
    }

	/**
	 * Saves the General settings tab.
	 *
	 * Requires the admin nonce and manage_woocommerce. Every value is sanitized before it is
	 * stored, and the write merges into the existing option rather than replacing it - the
	 * other tabs keep their own keys in the same option array.
	 *
	 * @return void
	 */
	public function ajax_save_tpfw_general_settings_callback()
	{
		$response = array();
		check_ajax_referer('tpfw_ajax_save_tpfw_general_settings', 'security');
		if(!$this->oFunctions->user_can_manage())
		{
			$response['sMessage'] = __('Current user does not have admin privileges', 'tickets-passes-for-woocommerce');
			wp_send_json_error($response);
		}

		$bEnableAnalytics = 0;
		if(isset($_POST['bEnableAnalytics']) && !empty($_POST['bEnableAnalytics']))
		{
			$bEnableAnalytics = 1;
		}

		$sDateTimeFormat = 'Y-m-d H:i:s';
		if(isset($_POST['sDateTimeformat']) && !empty($_POST['sDateTimeformat']))
		{
			$sDateTimeFormat = sanitize_text_field(wp_unslash($_POST['sDateTimeformat'] ?? ''));
		}

		// Merge with the existing option instead of overwriting it outright - the Ticket,
		// Timeslot Ticket and Pass tabs store their own keys in this same option array,
		// and this page no longer has fields for those, so a plain overwrite here would wipe
		// them out.
		$aExistingOptions = get_option('tpfw_general_settings_options', array());
		$aTPFWSettings = array_merge($aExistingOptions, array(
			'bEnableAnalytics'  		=> $bEnableAnalytics,
			'sDateTimeformat' 			=> $sDateTimeFormat,
		));
		update_option('tpfw_general_settings_options', $aTPFWSettings);

		$response['sMessage']              = __('General settings have successfully been updated', 'tickets-passes-for-woocommerce');
		wp_send_json_success($response);
	}
}