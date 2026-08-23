<?php
defined('ABSPATH') or die('No script kiddies please!');

/**
 * Pass settings tab: defaults for the Pass product type.
 *
 * Stores its keys in the shared tpfw_general_settings_options option, alongside the other
 * tabs - see ajax_save_tpfw_pass_settings_callback().
 *
 * @package Ticket_Timeslot_Pass_Products
 */
class TPFW_Pass_Settings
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

		add_action('wp_ajax_tpfw_ajax_save_tpfw_pass_settings', array($this, 'ajax_save_tpfw_pass_settings_callback'));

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
			__('Pass Settings', 'tickets-passes-for-woocommerce'),
			__('Pass Settings', 'tickets-passes-for-woocommerce'),
			'manage_woocommerce',
			'tpfw-pass-settings',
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
		$this->oFunctions->print_settings_navigation('pass');
		wp_enqueue_media();
		wp_nonce_field('update-options');
		settings_fields('tpfw_general_settings_options');
		$settingsOptions = get_option('tpfw_general_settings_options');
		include('setting-pages/pass-page-content.php');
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
            'aNonces' => $this->oFunctions->get_ajax_nonces(array('ajax_save_tpfw_pass_settings')),
            'translations' => array
            (
                'sSaveFailed' => __('Failed to save settings.', 'tickets-passes-for-woocommerce'),
            ),
        );

		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only check of the current admin screen to decide whether to enqueue assets; no state is changed.
		if(isset($pagenow) && $pagenow == 'admin.php' && isset($_GET['page']) && sanitize_text_field(wp_unslash($_GET['page'] ?? '')) == 'tpfw-pass-settings')
    	{
	        wp_register_script($this->sPrefix.'pass-settings', plugins_url('', __FILE__).'/js/pass-settings.js', array('jquery'), filemtime(dirname(__FILE__).'/js/pass-settings.js'), true);
	        wp_enqueue_script($this->sPrefix.'pass-settings');
	        wp_localize_script($this->sPrefix.'pass-settings', 'tpfwParamsPassSettings', $aParams);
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
		if(isset($pagenow) && $pagenow == 'admin.php' && isset($_GET['page']) && sanitize_text_field(wp_unslash($_GET['page'] ?? '')) == 'tpfw-pass-settings')
		{
			wp_enqueue_style($this->sPrefix.'pass-settings', plugins_url('', __FILE__).'/css/pass-settings.css', array(), filemtime(dirname(__FILE__).'/css/pass-settings.css'));
		}
	}

	/**
	 * Saves the Pass settings tab.
	 *
	 * Requires the admin nonce and manage_woocommerce. Every value is sanitized before it is
	 * stored, and the write merges into the existing option rather than replacing it - the
	 * other tabs keep their own keys in the same option array.
	 *
	 * @return void
	 */
	public function ajax_save_tpfw_pass_settings_callback()
	{
		$response = array();
		check_ajax_referer('tpfw_ajax_save_tpfw_pass_settings', 'security');
		if(!$this->oFunctions->user_can_manage())
		{
			$response['sMessage'] = __('Current user does not have admin privileges', 'tickets-passes-for-woocommerce');
			wp_send_json_error($response);
		}

		$bEnablePassProduct = 0;
		if(isset($_POST['bEnablePassProduct']) && !empty($_POST['bEnablePassProduct']))
		{
			$bEnablePassProduct = 1;
		}

		$sPassHintText = __('Add a name for each person this pass covers. You can optionally email someone their own copy of the pass.', 'tickets-passes-for-woocommerce');
		if(isset($_POST['sPassHintText']) && trim(sanitize_text_field(wp_unslash($_POST['sPassHintText'] ?? ''))) != '')
		{
			$sPassHintText = sanitize_textarea_field(wp_unslash($_POST['sPassHintText'] ?? ''));
		}

		$sProfileUploadPath = 'tpfw/profile-images/';
		if(isset($_POST['sProfileUploadPath']) && !empty($_POST['sProfileUploadPath']))
		{
			$sProfileUploadPath = sanitize_text_field(wp_unslash($_POST['sProfileUploadPath'] ?? ''));
			$sProfileUploadPath = str_replace('..', '', $sProfileUploadPath);
			$sProfileUploadPath = preg_replace('#[^a-zA-Z0-9_\-/]#', '', $sProfileUploadPath);
			$sProfileUploadPath = trim($sProfileUploadPath, '/') . '/';
		}

		$sProfileBaseDir = trailingslashit(wp_upload_dir()['basedir']);

		if(!file_exists($sProfileBaseDir.$sProfileUploadPath))
		{
			wp_mkdir_p($sProfileBaseDir.$sProfileUploadPath);
		}

		if(!file_exists($sProfileBaseDir.$sProfileUploadPath))
		{
			$response['sMessage']              = __('Profile Upload folder/path does not seem to exist on your sever and could not be created automatically', 'tickets-passes-for-woocommerce');
			wp_send_json_error($response);
		}

		$aColorDefaults = array(
			'sPassColorAccent'     => '#000000',
			'sPassColorText'       => '#000000',
			'sPassColorBorder'     => '#000000',
			'sPassColorBackground' => '#ffffff',
			'sPassColorHint'       => '#646970',
		);
		$aColors = array();
		foreach($aColorDefaults as $sColorKey => $sDefaultHex)
		{
			$sColorHex = $sDefaultHex;
			if(isset($_POST[$sColorKey]) && sanitize_text_field(wp_unslash($_POST[$sColorKey] ?? '')) != '')
			{
				$sColorHex = '#'.preg_replace('/[^a-z0-9]/i', '', sanitize_text_field(wp_unslash($_POST[$sColorKey] ?? '')));
				if(!preg_match('/^#[a-f0-9]{6}$/i', $sColorHex))
				{
					$response['sMessage'] = __('One of the pass colors is not a valid HEX format color', 'tickets-passes-for-woocommerce');
					wp_send_json_error($response);
				}
			}
			$aColors[$sColorKey] = $sColorHex;
		}

		// Merge with the existing option instead of overwriting it outright - the General
		// tab (TPFW_Settings) stores its own keys in this same option array, and this page
		// only manages the Pass ones, so a plain overwrite here would wipe them out.
		$aExistingOptions = get_option('tpfw_general_settings_options', array());
		$aTPFWSettings = array_merge($aExistingOptions, array(
			'bEnablePassProduct'  => $bEnablePassProduct,
			'sPassHintText' 		=> $sPassHintText,
			'sProfileUploadPath' 		=> $sProfileUploadPath,
		), $aColors);
		update_option('tpfw_general_settings_options', $aTPFWSettings);

		$response['sMessage']              = __('Pass settings have successfully been updated', 'tickets-passes-for-woocommerce');
		wp_send_json_success($response);
	}
}
