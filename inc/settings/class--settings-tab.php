<?php
defined('ABSPATH') or die('No script kiddies please!');

/**
 * Shared shell for the six settings tabs (General, Ticket, Timeslot Ticket, Pass, Scanner / API,
 * Email).
 *
 * Every tab is the same shape: a submenu entry reached through the tab strip, one template,
 * one script with a save nonce, one stylesheet, and an AJAX save handler. The six classes
 * used to repeat that shell; now a subclass sets a handful of properties and implements the
 * save. TPFW_Type_Settings_Tab below covers the three product-type tabs entirely, since their
 * saves differ only in option keys and colour defaults.
 *
 * @package Tickets_Passes_For_WooCommerce
 */
abstract class TPFW_Settings_Tab
{
	/** @var string Option/handle prefix ('tpfw'). */
	protected $sPrefix;
	/** @var TPFW_Functions Shared helper instance. */
	protected $oFunctions;

	/** @var string Admin page slug, e.g. 'tpfw-pass-settings'. */
	protected $sSlug;
	/** @var string Key print_settings_navigation() marks active. */
	protected $sTabKey;
	/** @var string Translated menu label. */
	protected $sMenuLabel;
	/** @var string Parent menu slug: 'hidden-tpfw' keeps the tab out of the sidebar. */
	protected $sParent = 'hidden-tpfw';
	/** @var string Template path relative to the subclass directory. */
	protected $sTemplate;
	/** @var string Script path relative to the subclass directory; '' uses the shared settings-tab.js. */
	protected $sScriptFile = '';
	/** @var string Stylesheet path relative to the subclass directory; '' when the shared settings.css is enough. */
	protected $sStyleFile = '';
	/** @var array Script dependencies beyond jQuery. */
	protected $aScriptDeps = array();
	/** @var string Name of the localized parameter object the script reads. */
	protected $sParamsName = 'tpfwParamsSettingsTab';
	/** @var string AJAX save action without the tpfw_ prefix. */
	protected $sSaveAction;
	/** @var string Option the template reads into $settingsOptions. */
	protected $sOptionName = 'tpfw_general_settings_options';
	/** @var string TPFW_Functions sanitizer to register for the option, or '' when another tab registers it. */
	protected $sSanitizeMethod = '';

	/**
	 * @param string         $sPrefix    Option/handle prefix for the plugin ('tpfw').
	 * @param TPFW_Functions $oFunctions Shared helper instance.
	 */
	public function __construct($sPrefix, $oFunctions)
	{
		$this->sPrefix    = $sPrefix;
		$this->oFunctions = $oFunctions;
		$this->run();
	}

	/**
	 * Directory of the subclass file, for its template and assets.
	 *
	 * @return string
	 */
	abstract protected function get_dir();

	/**
	 * Saves the tab. Must verify the nonce and manage_woocommerce through guard_ajax().
	 *
	 * @return void
	 */
	abstract public function ajax_save_callback();

	/**
	 * Registers the page, its assets, the option and the save handler.
	 *
	 * @return void
	 */
	protected function run()
	{
		add_action('admin_enqueue_scripts', array($this, 'enqueue_assets'));
		add_action('admin_menu',            array($this, 'add_settings_page'));
		add_action('wp_ajax_tpfw_' . $this->sSaveAction, array($this, 'ajax_save_callback'));
		if($this->sSanitizeMethod !== '')
		{
			add_action('admin_init', array($this, 'register_option'));
		}
		$this->register_extra();
	}

	/**
	 * Hook for a subclass to register further actions.
	 *
	 * @return void
	 */
	protected function register_extra() {}

	/**
	 * Registers the tab's option with its sanitizer, so a direct options.php write is sanitized too.
	 *
	 * @return void
	 */
	public function register_option()
	{
		register_setting($this->sOptionName, $this->sOptionName, array('type' => 'array', 'sanitize_callback' => array($this->oFunctions, $this->sSanitizeMethod), 'default' => array()));
	}

	/**
	 * Adds the tab to the admin menu.
	 *
	 * @return void
	 */
	public function add_settings_page()
	{
		add_submenu_page($this->sParent, $this->sMenuLabel, $this->sMenuLabel, 'manage_woocommerce', $this->sSlug, array($this, 'page_content'));
	}

	/**
	 * Prints the tab strip and includes the template with $settingsOptions loaded.
	 *
	 * @return void
	 */
	public function page_content()
	{
		$this->oFunctions->print_settings_navigation($this->sTabKey);
		$settingsOptions = $this->get_template_options();
		include($this->get_dir() . '/' . $this->sTemplate);
	}

	/**
	 * Options handed to the template.
	 *
	 * @return array
	 */
	protected function get_template_options()
	{
		return (array) get_option($this->sOptionName, array());
	}

	/**
	 * Whether the current admin request is this tab.
	 *
	 * @return bool
	 */
	protected function is_own_screen()
	{
		global $pagenow;
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only check of the current admin screen to decide whether to enqueue assets; no state is changed.
		return isset($pagenow) && $pagenow == 'admin.php' && isset($_GET['page']) && sanitize_text_field(wp_unslash($_GET['page'] ?? '')) == $this->sSlug;
	}

	/**
	 * Values localized for the tab's script.
	 *
	 * @return array
	 */
	protected function get_script_params()
	{
		return array(
			'aNonces'      => $this->oFunctions->get_ajax_nonces(array($this->sSaveAction)),
			'sAction'      => $this->sSaveAction,
			'translations' => array(
				'sSaveFailed' => __('The settings could not be saved. Please try again.', 'tickets-passes-for-woocommerce'),
				'sSaved'      => __('Settings saved.', 'tickets-passes-for-woocommerce'),
			),
		);
	}

	/**
	 * Loads the shared stylesheet plus the tab's own script and stylesheet, and only on this tab.
	 *
	 * @return void
	 */
	public function enqueue_assets()
	{
		if(!$this->is_own_screen()) return;

		$sSharedDir = dirname(__FILE__);
		$sSharedURL = plugins_url('', __FILE__);
		wp_enqueue_style($this->sPrefix.'settings', $sSharedURL.'/css/settings.css', array(), filemtime($sSharedDir.'/css/settings.css'));

		$sHandle = $this->sPrefix . $this->sSlug;
		if($this->sScriptFile === '')
		{
			wp_register_script($sHandle, $sSharedURL.'/js/settings-tab.js', array_merge(array('jquery'), $this->aScriptDeps), filemtime($sSharedDir.'/js/settings-tab.js'), true);
		}
		else
		{
			wp_register_script($sHandle, plugins_url($this->sScriptFile, $this->get_dir() . '/x'), array_merge(array('jquery'), $this->aScriptDeps), filemtime($this->get_dir() . '/' . $this->sScriptFile), true);
		}
		wp_enqueue_script($sHandle);
		wp_localize_script($sHandle, $this->sParamsName, $this->get_script_params());

		if($this->sStyleFile !== '')
		{
			wp_enqueue_style($sHandle, plugins_url($this->sStyleFile, $this->get_dir() . '/x'), array($this->sPrefix.'settings'), filemtime($this->get_dir() . '/' . $this->sStyleFile));
		}

		$this->oFunctions->enqueue_help_tip_assets();
	}

	/**
	 * Nonce + capability gate for the save handler. Sends the JSON error itself.
	 *
	 * @return array Empty response array to fill.
	 */
	protected function guard_ajax()
	{
		check_ajax_referer('tpfw_' . $this->sSaveAction, 'security');
		if(!$this->oFunctions->user_can_manage())
		{
			wp_send_json_error(array('sMessage' => __('Current user does not have admin privileges', 'tickets-passes-for-woocommerce')));
		}
		return array();
	}

	/**
	 * Merges the given keys into the shared general option, leaving other tabs' keys untouched.
	 *
	 * @param array $aValues Keys to write.
	 * @return void
	 */
	protected function merge_general_options($aValues)
	{
		$aExisting = (array) get_option('tpfw_general_settings_options', array());
		update_option('tpfw_general_settings_options', array_merge($aExisting, $aValues));
	}
}


/**
 * The Ticket, Timeslot Ticket and Pass settings tabs: an enable toggle, a hint text and a set
 * of colour rows, all stored in tpfw_general_settings_options under type-prefixed keys.
 */
abstract class TPFW_Type_Settings_Tab extends TPFW_Settings_Tab
{
	/** @var string Class-name key the template uses: 'pass', 'ticket' or 'timeslot'. */
	protected $sTypeKey;
	/** @var string Option key of the enable toggle, e.g. 'bEnablePassProduct'. */
	protected $sEnableKey;
	/** @var string Option key of the hint text, e.g. 'sPassHintText'. */
	protected $sHintKey;
	/** @var string Translated default hint text. */
	protected $sHintDefault;
	/** @var array Colour option key => default hex. */
	protected $aColorDefaults = array();
	/** @var string Selector of the rows that only apply while the type is enabled. */
	protected $sExtraRowSelector;
	/** @var string Translated success message. */
	protected $sSavedMessage;
	/** @var string Translated message for an invalid colour. */
	protected $sColorError;

	/**
	 * The shared settings-tab.js is driven entirely by these: which selectors to read, which
	 * toggle hides which rows, and which colour pickers mirror which hex fields.
	 *
	 * @return array
	 */
	protected function get_script_params()
	{
		$aFields = array(
			array('sKey' => $this->sEnableKey, 'sSelector' => '.tpfw-' . $this->sTypeKey . '-enable', 'sType' => 'checkbox'),
			array('sKey' => $this->sHintKey,   'sSelector' => '.tpfw-' . $this->sTypeKey . '-hint-text', 'sType' => 'text'),
		);
		$aColorRows = array();
		foreach(array_keys($this->aColorDefaults) as $sColorKey)
		{
			// 'sPassColorDayName' -> 'dayname': the template names its rows after the suffix.
			$sRow      = strtolower(substr($sColorKey, strpos($sColorKey, 'Color') + 5));
			$aFields[] = array('sKey' => $sColorKey, 'sSelector' => '.tpfw-' . $this->sTypeKey . '-color-' . $sRow . '-hexcolor', 'sType' => 'text');
			$aColorRows[] = array('sPicker' => '.tpfw-' . $this->sTypeKey . '-color-' . $sRow . '-colorpicker', 'sHex' => '.tpfw-' . $this->sTypeKey . '-color-' . $sRow . '-hexcolor');
		}

		return array_merge(parent::get_script_params(), array(
			'sSaveButton'       => '.tpfw-admin-' . str_replace('tpfw-', '', str_replace('-settings', '', $this->sSlug)) . '-settings-save',
			'aFields'           => $aFields,
			'sEnableSelector'   => '.tpfw-' . $this->sTypeKey . '-enable',
			'sExtraRowSelector' => $this->sExtraRowSelector,
			'aColorRows'        => $aColorRows,
		));
	}

	/**
	 * Saves the toggle, the hint text and the colours, each validated by shape.
	 *
	 * @return void
	 */
	public function ajax_save_callback()
	{
		$response = $this->guard_ajax();

		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- guard_ajax() verified the nonce.
		$bEnabled = !empty($_POST[$this->sEnableKey]) ? 1 : 0;

		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- see above.
		$sHint = sanitize_textarea_field(wp_unslash($_POST[$this->sHintKey] ?? ''));
		if(trim($sHint) === '') $sHint = $this->sHintDefault;

		$aColors = array();
		foreach($this->aColorDefaults as $sColorKey => $sDefaultHex)
		{
			// phpcs:ignore WordPress.Security.NonceVerification.Missing -- see above.
			$sRaw = sanitize_text_field(wp_unslash($_POST[$sColorKey] ?? ''));
			if($sRaw === '')
			{
				$aColors[$sColorKey] = $sDefaultHex;
				continue;
			}
			$sHex = sanitize_hex_color(strpos($sRaw, '#') === 0 ? $sRaw : '#' . $sRaw);
			if(!$sHex)
			{
				wp_send_json_error(array('sMessage' => $this->sColorError));
			}
			$aColors[$sColorKey] = $sHex;
		}

		$this->merge_general_options(array_merge(array($this->sEnableKey => $bEnabled, $this->sHintKey => $sHint), $aColors));

		$response['sMessage'] = $this->sSavedMessage;
		wp_send_json_success($response);
	}
}
