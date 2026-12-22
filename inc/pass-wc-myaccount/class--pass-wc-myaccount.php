<?php
defined('ABSPATH') or die('No script kiddies please!');

/**
 * Pass tab in WooCommerce My Account.
 *
 * Where a customer finds their pass, its QR, a printable PDF, their guest passes and the
 * profile photo on the pass. Every query here is scoped to the logged-in user in SQL.
 *
 * @package Tickets_Passes_For_WooCommerce
 */
class TPFW_Pass_WC_MyAccount
{
	protected $sPrefix;
	protected $oFunctions;

	/** Largest profile photo accepted, by header-declared pixels: it is what the decoder allocates for. */
	const MAX_IMAGE_SIDE   = 8000;
	const MAX_IMAGE_PIXELS = 20000000;

	/** EXIF Orientation => counter-clockwise turn (imagerotate's direction), then the mirror to apply after it. */
	const EXIF_TURN   = array(3 => 180, 5 => 270, 6 => 270, 7 => 270, 8 => 90);
	const EXIF_MIRROR = array(2 => 'h', 4 => 'v', 5 => 'h', 7 => 'v');

	/**
	 * @param string        $sPrefix        Option/handle prefix for the plugin ('tpfw').
	 * @param TPFW_Functions $oFunctions     Shared helper instance.
	 */
	public function __construct($sPrefix, $oFunctions) 
	{
		$this->sPrefix 			= $sPrefix;
		$this->oFunctions		= $oFunctions;
		$this->run();
	}


	/**
	 * Registers the endpoint, the tab, its assets and the three AJAX handlers.
	 *
	 * add_myaccount_pass_endpoint() is called directly rather than re-hooked to 'init': this
	 * class is itself constructed from an 'init' callback (see tpfw_init_plugin()), so a nested
	 * add_action('init', ...) would silently never fire and the endpoint would never exist.
	 *
	 * @return void
	 */
	public function run()
	{
		add_action('wp_enqueue_scripts', array($this, 'enqueue_css_pass'));

		add_action('wp_footer', array($this, 'enqueue_script_pass'));
		
		// Called directly rather than re-hooked to 'init': this class is itself constructed
		// from an 'init' callback (see tpfw_init_plugin() in tickets-passes-for-woocommerce.php), so by this point
		// WordPress has already moved past the default priority - a nested add_action('init', ...)
		// here would silently never fire, and add_rewrite_endpoint() would never run.
		$this->add_myaccount_pass_endpoint();

		add_action('query_vars', array($this, 'myaccount_pass_query_vars'), 0);
		
		add_action('woocommerce_account_menu_items', array($this, 'add_new_myaccount_pass_tab'));
		
		add_action('woocommerce_account_tpfw-pass_endpoint', array($this, 'myaccount_pass_tab_content'));

		add_action('wp_ajax_tpfw_ajax_tpfw_profile_image_upload', array($this, 'ajax_tpfw_profile_image_upload_callback'));

		add_action('wp_ajax_tpfw_ajax_tpfw_get_myaccount_guestpass', array($this, 'ajax_tpfw_get_myaccount_guestpass_callback'));

		add_action('wp_ajax_tpfw_ajax_fetch_pass_pdf', array($this, 'ajax_fetch_pass_pdf_callback'));
	}
	/**
	 * Whether the current request is the Passes tab itself, rather than any other My Account page.
	 *
	 * Not is_wc_endpoint_url(): that only knows WooCommerce's own endpoints, and this one is
	 * registered straight through add_rewrite_endpoint().
	 *
	 * @return bool
	 */
	private function is_pass_tab()
	{
		global $wp;
		return is_account_page() && isset($wp->query_vars['tpfw-pass']);
	}
	/**
	 * Loads the tab's stylesheet on the Passes tab, and just its menu icon on the other
	 * My Account pages.
	 *
	 * @return void
	 */
	public function enqueue_css_pass()
    {
		if(!is_account_page()) return;

		$this->oFunctions->add_front_inline_style('.woocommerce-MyAccount-navigation-link--tpfw-pass>a::before{content:"";display:inline-block;width:1.05em;height:1.05em;margin-right:.5em;vertical-align:-.18em;background-color:currentColor;-webkit-mask:url("data:image/svg+xml,%3Csvg xmlns=\'http://www.w3.org/2000/svg\' viewBox=\'0 0 24 24\' fill=\'none\' stroke=\'black\' stroke-width=\'1.8\'%3E%3Crect x=\'3\' y=\'4\' width=\'18\' height=\'16\' rx=\'2\'/%3E%3Cpath d=\'M9 4V2.8\'/%3E%3Ccircle cx=\'9\' cy=\'11\' r=\'2.2\'/%3E%3Cpath d=\'M5.6 16.6a3.6 3.6 0 0 1 6.8 0M14.5 10h4M14.5 13.5h4\'/%3E%3C/svg%3E") no-repeat center/contain;mask:url("data:image/svg+xml,%3Csvg xmlns=\'http://www.w3.org/2000/svg\' viewBox=\'0 0 24 24\' fill=\'none\' stroke=\'black\' stroke-width=\'1.8\'%3E%3Crect x=\'3\' y=\'4\' width=\'18\' height=\'16\' rx=\'2\'/%3E%3Cpath d=\'M9 4V2.8\'/%3E%3Ccircle cx=\'9\' cy=\'11\' r=\'2.2\'/%3E%3Cpath d=\'M5.6 16.6a3.6 3.6 0 0 1 6.8 0M14.5 10h4M14.5 13.5h4\'/%3E%3C/svg%3E") no-repeat center/contain}');

		if($this->is_pass_tab())
    	{
        wp_enqueue_style($this->sPrefix.'pass-myaccount', plugins_url('', __FILE__).'/css/pass-myaccount.css', array(), TPFW_VERSION);
		}
	}
	/**
	 * Loads the tab's script on the Passes tab.
	 *
	 * Hooked to 'wp_footer' rather than 'wp_enqueue_scripts' so it lands after the markup the
	 * script binds to.
	 *
	 * @return void
	 */
	public function enqueue_script_pass()
    {
		if(!$this->is_pass_tab()) return;

        $aParams = array
        (
			'aNonces'           => $this->oFunctions->get_ajax_nonces(array('ajax_fetch_pass_pdf', 'ajax_tpfw_get_myaccount_guestpass', 'ajax_tpfw_profile_image_upload')),
			'ajaxurl'            => admin_url('admin-ajax.php'),
			'sAvatarPlaceholder' => TPFW_PLUGIN_URL . 'images/avatar-placeholder.webp',
			'translations' =>  array
			(
				'sFailedGuestFetch'  => __('Failed to fetch guest passes.', 'tickets-passes-for-woocommerce'),
				'sImageGuidelines'   => __('Are you sure the image complies with our guidelines? You can NOT change the image afterwards', 'tickets-passes-for-woocommerce'),
				'sMissedNanoID'      => __('Nano ID not found', 'tickets-passes-for-woocommerce'),
				'sMissedRowID'       => __('Row ID not found', 'tickets-passes-for-woocommerce'),
				'sMissingFileInput'  => __('File input not found', 'tickets-passes-for-woocommerce'),
				'sOneFileMax'        => __('Please select only one file', 'tickets-passes-for-woocommerce'),
				'sMissingFile'       => __('Please select a file', 'tickets-passes-for-woocommerce'),
				/* translators: %d: the pass product's profile photo size limit in MB. */
				'sFilesizeError'     => __('File size is greater than %dMB', 'tickets-passes-for-woocommerce'),
				'sFileTypeError'     => __('File type not allowed', 'tickets-passes-for-woocommerce'),
				'sGuestPass'         => __('Guest Pass', 'tickets-passes-for-woocommerce'),
				'sGuestPassID'       => __('Guest Pass ID', 'tickets-passes-for-woocommerce'),
				/* translators: %d: pass number within the guest pass modal's tabs. */
				'sPassLabel'         => __('Pass %d', 'tickets-passes-for-woocommerce'),
				/* translators: %d: pass number, used as an image alt text. */
				'sGuestPassQRAlt'    => __('Guest Pass QR %d', 'tickets-passes-for-woocommerce'),
				// A photo upload or a PDF download that never came back used to say nothing at
				// all, so the customer had no way to tell it apart from one that worked.
				'sUploadFailed'      => __('The upload could not be completed. Please try again.', 'tickets-passes-for-woocommerce'),
				'sDownloadFailed'    => __('The pass could not be downloaded. Please try again.', 'tickets-passes-for-woocommerce'),
			)
        );
        wp_register_script($this->sPrefix.'pass-wc-myaccount', plugins_url('', __FILE__).'/js/pass-wc-myaccount.js', array('jquery'), TPFW_VERSION, true);
        wp_enqueue_script($this->sPrefix.'pass-wc-myaccount');
        wp_localize_script($this->sPrefix.'pass-wc-myaccount', 'tpfwParamsPassWcMyaccount', $aParams);
    }
	/**
	 * Registers the /tpfw-pass My Account endpoint.
	 *
	 * The rewrite flush this needs is deferred to tpfw_maybe_flush_rewrites() on 'wp_loaded'.
	 *
	 * @return void
	 */
	public function add_myaccount_pass_endpoint() 
	{
		add_rewrite_endpoint('tpfw-pass', EP_ROOT | EP_PAGES);
	}
	/**
	 * Whitelists the endpoint's query var.
	 *
	 * @param array $vars Public query vars.
	 * @return array
	 */
	public function myaccount_pass_query_vars($vars) 
	{
		$vars[] = 'tpfw-pass';
		return $vars;
	}
	/**
	 * Inserts the Pass tab into the My Account menu.
	 *
	 * Log out is pulled out and re-appended so it stays last - WooCommerce core has already
	 * added it by the time this filter runs, so a plain append would push it above the new tab.
	 *
	 * @param array $items Menu items, slug => label.
	 * @return array
	 */
	public function add_new_myaccount_pass_tab($items)
	{
		// Keep "Log out" last - it's already in $items by this point (WooCommerce core
		// adds it before this filter runs), so appending here would otherwise push it
		// above the tab being added.
		$logout = $items['customer-logout'] ?? null;
		unset($items['customer-logout']);
		$items['tpfw-pass']       = __("Passes", 'tickets-passes-for-woocommerce');
		if($logout !== null) $items['customer-logout'] = $logout;
		return $items;
	}
	/**
	 * Renders the Pass tab.
	 *
	 * @return void
	 */
	public function myaccount_pass_tab_content()
	{
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only page selector.
		$iPassPage = max(1, min(100000, absint(wp_unslash($_GET['tpfw_pass_page'] ?? 1))));
		$aUserPass = $this->get_user_passes(get_current_user_id(), 21, ($iPassPage - 1) * 20);
		$bMorePasses = count($aUserPass) > 20;
		$aUserPass = array_slice($aUserPass, 0, 20);

		$aGeneralSettings = get_option('tpfw_general_settings_options');
		$sColorAccent     = !empty($aGeneralSettings['sPassColorAccent']) ? $aGeneralSettings['sPassColorAccent'] : '#000000';
		$sColorAccentSoft = $this->oFunctions->mix_hex_colors($sColorAccent, '#ffffff', 0.85);
		$sColorAccentHover = $this->oFunctions->mix_hex_colors($sColorAccent, '#000000', 0.15);
		$sMyAccountColorStyle = sprintf('--tpfw-pass-accent:%s;--tpfw-pass-accent-soft:%s;--tpfw-pass-accent-hover:%s;', esc_attr($sColorAccent), esc_attr($sColorAccentSoft), esc_attr($sColorAccentHover));

		include('template/page-content.php');
	}
	/**
	 * Profile photo size cap in MB for a pass product: the upload handler enforces it and the
	 * card hands it to the browser check, so both read it here.
	 *
	 * @param int $iProductID Pass product id.
	 * @return int
	 */
	public function get_profile_image_max_mb($iProductID)
	{
		$iMaxMB = (int)get_post_meta($iProductID, '_tpfw_pass_profile_image_upload_max_size', true);
		return empty($iMaxMB) ? 8 : $iMaxMB;
	}
	/**
	 * Reads a user's passes.
	 *
	 * Parent passes only (parent_nano_id_fk IS NULL) - guest passes are fetched on demand by
	 * ajax_tpfw_get_myaccount_guestpass_callback() and shown under the pass they belong to.
	 * Scoped to the user id in SQL rather than filtered afterwards.
	 *
	 * @param int $iUserID Owner to read for.
	 * @param int $iLimit  Rows per page.
	 * @param int $iOffset Rows to skip.
	 * @return array
	 */
	public function get_user_passes($iUserID, $iLimit = 200, $iOffset = 0)
	{
		global $wpdb;
        $sPassTableName 		= $wpdb->prefix . "tpfw_pass";
        $sUserPassSQL   		= $wpdb->prepare('SELECT * FROM %i WHERE user_id = %d and parent_nano_id_fk IS NULL AND deleted IS NULL ORDER BY created DESC, id DESC LIMIT %d OFFSET %d', $sPassTableName, $iUserID, $iLimit, $iOffset);
  		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- $sUserPassSQL is the return value of $wpdb->prepare() above.
  		return $wpdb->get_results($sUserPassSQL);
	}

    /**
     * Builds the printable PDF for one of the current user's passes.
     *
     * The lookup carries the current user id in the WHERE clause, so a guessed row or nano id
     * belonging to someone else simply matches nothing.
     *
     * @return void
     */
    public function ajax_fetch_pass_pdf_callback()
    {
        $response = array();
        $response['sMessage'] = __('Something went wrong', 'tickets-passes-for-woocommerce');
        check_ajax_referer('tpfw_ajax_fetch_pass_pdf', 'security');

        $wp_current_user = wp_get_current_user();
        if(!$wp_current_user->exists())
        {
            $response['sMessage'] = __('You must be logged in to download this PDF', 'tickets-passes-for-woocommerce');
            wp_send_json_error($response);
        }
        
		if(!isset($_POST['nano_id']) || empty($_POST['nano_id']))
        {
			$response['sMessage'] = __('Nano ID seems to be missing', 'tickets-passes-for-woocommerce');
            wp_send_json_error($response);
        }

		if(!isset($_POST['row_id']) || empty($_POST['row_id']))
        {
			$response['sMessage'] = __('Row ID seems to be missing', 'tickets-passes-for-woocommerce');
            wp_send_json_error($response);
        }		

		$_ROW_ID  = absint(wp_unslash($_POST['row_id'] ?? ''));
		$_NANO_ID = sanitize_text_field(wp_unslash($_POST['nano_id'] ?? ''));

		global $wpdb;
		$sPassPrepared = $wpdb->prepare(
			'SELECT * FROM %i WHERE id = %d AND user_id = %d AND nano_id = %s and deleted IS NULL;',
			array(
				$wpdb->prefix . 'tpfw_pass',                 
				$_ROW_ID, 
				get_current_user_id(),
				$_NANO_ID, 
				)            
			);

		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- $sPassPrepared is the return value of $wpdb->prepare() above.
		$aPassResult   = $wpdb->get_results($sPassPrepared);		   
		if(empty($aPassResult))
		{			
			$response['sMessage'] = __('Failed to find pass with the given ID', 'tickets-passes-for-woocommerce');
            wp_send_json_error($response);
		}

		$aPDFDownload = $this->oFunctions->create_fetch_pass_pdf_qr($_NANO_ID);
		// The helper reports its own outcome, so the envelope has to follow it rather than
		// assume success - a missing or unreadable QR image comes back through this same path.
		// Its bSuccess key is dropped because the envelope now carries that.
		$bSuccess = !empty($aPDFDownload['bSuccess']);
		unset($aPDFDownload['bSuccess']);

		if(!$bSuccess)
		{
			wp_send_json_error($aPDFDownload);
		}

		wp_send_json_success($aPDFDownload);
    }
    /**
     * Returns the guest passes hanging off one of the current user's passes, minting any missing.
     *
     * Guest passes are created lazily on first view rather than at purchase: their validity
     * window starts when they are issued, so minting them up front would burn the window while
     * the pass holder had not even looked at them yet. Only the shortfall against the product's
     * configured quantity is created, so re-opening the panel does not keep issuing more.
     *
     * The parent pass is matched on row id, nano id AND the current user id together, so this
     * cannot mint guest passes against somebody else's pass.
     *
     * @return void
     */
    public function ajax_tpfw_get_myaccount_guestpass_callback()
    {
        $response = array();
        $response['sMessage'] = __('Something went wrong', 'tickets-passes-for-woocommerce');
        check_ajax_referer('tpfw_ajax_tpfw_get_myaccount_guestpass', 'security');

        $wp_current_user = wp_get_current_user();
        if(!$wp_current_user->exists())
        {
            $response['sMessage'] = __('You must be logged in to get a guest pass', 'tickets-passes-for-woocommerce');
            wp_send_json_error($response);
        }
        
		if(!isset($_POST['parent_nano_id']))
        {
			$response['sMessage'] = __('Nano ID seems to be missing', 'tickets-passes-for-woocommerce');
            wp_send_json_error($response);
        }

		if(!isset($_POST['row_id']))
        {
			$response['sMessage'] = __('Row ID seems to be missing', 'tickets-passes-for-woocommerce');
            wp_send_json_error($response);
        }		

		$_ROW_ID         = absint(wp_unslash($_POST['row_id'] ?? ''));
		$_PARENT_NANO_ID = sanitize_text_field(wp_unslash($_POST['parent_nano_id'] ?? ''));

		global $wpdb;
		// Untrusted: row id and nano id are posted by the customer. Only a top-level pass the
		// current user holds matches (parent_nano_id_fk IS NULL): a guest pass carries the
		// holder's user_id too, and without that filter it could mint guests of its own.
		$oPassPrepared = $wpdb->prepare(
			'SELECT * FROM %i WHERE id = %d AND user_id = %d AND nano_id = %s AND parent_nano_id_fk IS NULL and deleted IS NULL;',
			array(
				$wpdb->prefix . 'tpfw_pass',
				$_ROW_ID,
				get_current_user_id(),
				$_PARENT_NANO_ID,
				)
			);

		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- $oPassPrepared is the return value of $wpdb->prepare() above.
		$aPassResult   = $wpdb->get_results($oPassPrepared);
		if(empty($aPassResult))
		{
			$response['sMessage'] = __('Failed to find pass with the given ID', 'tickets-passes-for-woocommerce');
            wp_send_json_error($response);
		}
		$oPassResult = $aPassResult[0];

		// The button is only rendered when the product grants guests and the pass is live, but a
		// hand-built POST skips the template. Re-check both here; an empty valid_to counts as
		// expired, as it does at the scanner.
		if(get_post_meta($oPassResult->product_id, '_tpfw_pass_guest_pass_enable', true) !== 'yes')
		{
			$response['sMessage'] = __('Guest passes are not available for this pass', 'tickets-passes-for-woocommerce');
			wp_send_json_error($response);
		}
		if(empty($oPassResult->valid_to) || strtotime($oPassResult->valid_to) < current_time('timestamp'))
		{
			$response['sMessage'] = __('This pass has expired, so no guest passes can be issued', 'tickets-passes-for-woocommerce');
			wp_send_json_error($response);
		}

		$_pass_guest_pass_quantity       = (int)get_post_meta($oPassResult->product_id, '_tpfw_pass_guest_pass_quantity', true);
		$_pass_guest_pass_valid_duration = (int)get_post_meta($oPassResult->product_id, '_tpfw_pass_guest_pass_valid_duration', true);
		// There is no separate "guest pass max uses" product field - the commented-out line this
		// replaces read the *duration* meta key, which is why it was abandoned for a hardcoded 3
		// nobody ever configured. Guest passes inherit the same allowance as the pass they hang
		// off, which is what the admin actually set under Access & Usage, and the same value the
		// check-in endpoint compares against (TPFW_API::scanner_checkin_guest()).
		$_pass_guest_pass_max_uses       = max(1, (int)$oPassResult->max_uses);

		// The count of existing guests and the INSERTs that top them up run under one named lock
		// keyed on the parent pass. Two requests at once (a double click, two tabs) used to both
		// count the old number and both mint the shortfall, so a quota of N produced 2N. Fail
		// closed: a "try again" is cheaper than guest passes that should not exist.
		list($bRan, $aTempNanoID) = $this->oFunctions->with_named_lock($wpdb, 'tpfw_guestpass_' . $_PARENT_NANO_ID, function() use ($wpdb, $oPassResult, $_PARENT_NANO_ID, $_pass_guest_pass_quantity, $_pass_guest_pass_valid_duration, $_pass_guest_pass_max_uses)
		{
			// The quota belongs to the parent, not to whoever holds it now: counting only the
			// current user's rows let a pass that changed hands mint a second full set.
			$oAnnualGuestPassPrepared = $wpdb->prepare(
				'SELECT * FROM %i WHERE parent_nano_id_fk = %s AND deleted IS NULL;',
				array(
					$wpdb->prefix . 'tpfw_pass',
					$_PARENT_NANO_ID,
					)
				);
			// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- $oAnnualGuestPassPrepared is the return value of $wpdb->prepare() above.
			$aAnnualGuestPassResult = $wpdb->get_results($oAnnualGuestPassPrepared);
			// A failed read is an empty list, which would mint a whole new quota; mint nothing.
			if(!is_array($aAnnualGuestPassResult) || !empty($wpdb->last_error)) return array();
			$aTempNanoID            = wp_list_pluck($aAnnualGuestPassResult, 'nano_id');

			// Every slot number any row of this parent has ever claimed, cancelled rows included:
			// a cancelled guest is replaced rather than revived, but it keeps its number, so the
			// replacement has to skip it. UNIQUE(parent_nano_id_fk, guest_slot) then refuses a
			// second INSERT for a number already taken - which is what still holds if GET_LOCK
			// above did not (a connection pool can run the INSERT on another backend). Two racing
			// requests compute the same shortfall from the same rows, so they pick the same
			// numbers and one of them loses the insert rather than doubling the quota.
			$oUsedSlotsPrepared = $wpdb->prepare(
				'SELECT guest_slot FROM %i WHERE parent_nano_id_fk = %s AND guest_slot IS NOT NULL;',
				array(
					$wpdb->prefix . 'tpfw_pass',
					$_PARENT_NANO_ID,
					)
				);
			// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- $oUsedSlotsPrepared is the return value of $wpdb->prepare() above.
			$aUsedSlotRows = $wpdb->get_results($oUsedSlotsPrepared);
			if(!is_array($aUsedSlotRows) || !empty($wpdb->last_error)) return array();
			$aUsedSlots = array_flip(array_map('intval', wp_list_pluck($aUsedSlotRows, 'guest_slot')));
			// Guests minted after the holder's first check-in start their own window now.
			// Earlier guests stay dormant until activate_guest_passes() opens it.
			$bParentCheckedIn = (bool)$wpdb->get_var($wpdb->prepare(
				'SELECT COUNT(*) FROM %i WHERE nano_id_fk = %s AND deleted IS NULL;',
				$wpdb->prefix . 'tpfw_pass_stats', $_PARENT_NANO_ID
			));
			if($bParentCheckedIn)
			{
				// Also recover dormant siblings if the parent's activation could not get
				// this lock while another request was preparing the guests.
				$oActivatePrepared = $wpdb->prepare(
					'UPDATE %i AS guest SET guest.valid_from = %s,
					guest.valid_to = LEAST(DATE_ADD(%s, INTERVAL guest.valid_duration SECOND), CAST(%s AS DATETIME)), guest.updated = %s
					WHERE guest.parent_nano_id_fk = %s AND guest.deleted IS NULL
					AND guest.valid_from IS NULL AND guest.valid_to IS NULL
					AND NOT EXISTS (SELECT 1 FROM %i AS s WHERE s.nano_id_fk = guest.nano_id AND s.deleted IS NULL);',
					$wpdb->prefix . 'tpfw_pass', current_time('mysql'), current_time('mysql'), $this->oFunctions->guest_valid_to_cap($oPassResult),
					current_time('mysql'), $_PARENT_NANO_ID, $wpdb->prefix . 'tpfw_pass_stats'
				);
				// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- prepared UPDATE.
				$wpdb->query($oActivatePrepared);
			}
			$sGuestValidFrom = current_time('mysql');
			$sGuestValidTo = min(gmdate('Y-m-d H:i:s', current_time('timestamp') + $_pass_guest_pass_valid_duration), $this->oFunctions->guest_valid_to_cap($oPassResult));
			$iNextSlot  = 1;

			for($x = count($aAnnualGuestPassResult); $x < $_pass_guest_pass_quantity; $x++)
			{
				while(isset($aUsedSlots[$iNextSlot]))
				{
					$iNextSlot++;
				}
				$aUsedSlots[$iNextSlot] = true;

				$sGeneratedNanoID         = $this->oFunctions->generateNanoId();
				$oCreateGuestPassPrepared = $wpdb->prepare(
					'INSERT INTO %i (nano_id, parent_nano_id_fk, guest_slot, product_id, user_id, user_payer_id, order_id, order_line_id, firstname, lastname, valid_duration, valid_from, valid_to, max_uses, created, updated)
					VALUES (%s, %s, %d, %d,  %d, %d, %d, %d, %s, %s, %d, IF(%d = 1, %s, NULL), IF(%d = 1, %s, NULL), %d, %s, %s);',
					array(
				$wpdb->prefix . 'tpfw_pass',
						$sGeneratedNanoID,
						$_PARENT_NANO_ID,
						$iNextSlot,
						$oPassResult->product_id,
						$oPassResult->user_id,
						$oPassResult->user_payer_id,
						$oPassResult->order_id,
						$oPassResult->order_line_id,
						__('Guest', 'tickets-passes-for-woocommerce'),
						__('Pass', 'tickets-passes-for-woocommerce'),
						$_pass_guest_pass_valid_duration,
						(int)$bParentCheckedIn,
						$sGuestValidFrom,
						(int)$bParentCheckedIn,
						$sGuestValidTo,
						$_pass_guest_pass_max_uses,
						current_time('mysql'),
						current_time('mysql'),
					)
				);
				// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- $oCreateGuestPassPrepared is the return value of $wpdb->prepare() above.
				if($wpdb->query($oCreateGuestPassPrepared) === false)
				{
					// A row that was never written must not get a QR code handed out for it.
					continue;
				}
				$aTempNanoID[] = $sGeneratedNanoID;
			}
			return $aTempNanoID;
		}, true);

		if(!$bRan)
		{
			$response['sMessage'] = __('Your guest passes are being prepared in another window. Please try again in a moment.', 'tickets-passes-for-woocommerce');
			wp_send_json_error($response);
		}

		if(empty($aTempNanoID))
		{
			$response['sMessage'] = __('Error occurred when trying to get guest passes', 'tickets-passes-for-woocommerce');
            wp_send_json_error($response);
		}

		$iProductID            = $oPassResult->product_id;
		$aGuestPassURL = array();
		foreach($aTempNanoID as $sGuestPassNanoID)
		{
			// A signed URL for an image that was never written serves a 404, so a failed write
			// is an error here rather than a "success" with a broken QR code in it.
			$sGuestPassFile = $this->oFunctions->get_guest_upload_dir().''.$sGuestPassNanoID.'.webp';
			if(!file_exists($sGuestPassFile) && (!$this->oFunctions->write_scanner_qr($iProductID, 'guestpass', $sGuestPassNanoID) || !file_exists($sGuestPassFile)))
			{
				$response['sMessage'] = __('The QR code for a guest pass could not be created. Please try again.', 'tickets-passes-for-woocommerce');
				wp_send_json_error($response);
			}
			$aGuestPassURL[] =$this->oFunctions->get_file_url('guest', $sGuestPassNanoID, 'webp', true);
		}

		// Per-guest state, so a used-up or expired guest is not shown like a working one.
		global $wpdb;
		$aGuestRows = $wpdb->get_results($wpdb->prepare(
			'SELECT p.nano_id, p.valid_from, p.valid_to, p.max_uses,
			(SELECT COUNT(*) FROM %i AS s WHERE s.nano_id_fk = p.nano_id AND s.deleted IS NULL) AS uses
			FROM %i AS p WHERE p.nano_id IN (' . implode(',', array_fill(0, count($aTempNanoID), '%s')) . ')',
			array_merge(array($wpdb->prefix . 'tpfw_pass_stats', $wpdb->prefix . 'tpfw_pass'), $aTempNanoID)
		), OBJECT_K);
		$aGuestPassStatus = array();
		// Guests are on their parent's order.
		$bAwaitsPayment = $this->oFunctions->order_awaits_payment($oPassResult->order_id);
		foreach($aTempNanoID as $sGuestPassNanoID)
		{
			$oGuest = is_array($aGuestRows) && isset($aGuestRows[$sGuestPassNanoID]) ? $aGuestRows[$sGuestPassNanoID] : null;
			$aGuestPassStatus[] = $this->guest_status_text($oGuest, $bAwaitsPayment);
		}

		$response['aGuestPassURL']    = $aGuestPassURL;
		$response['aGuestPassID']     = $aTempNanoID;
		$response['aGuestPassStatus'] = $aGuestPassStatus;
		$response['sMessage']      = __('Successfully fetched all guest passes.', 'tickets-passes-for-woocommerce');
        wp_send_json_success($response);
    }
    /**
     * The status line a guest pass card shows: unknown (row unreadable) is an empty string.
     *
     * @param object|null $oGuest         Row with valid_from, valid_to, max_uses and uses.
     * @param bool        $bAwaitsPayment TPFW_Functions::order_awaits_payment() for the guest's order.
     * @return string
     */
    public function guest_status_text($oGuest, $bAwaitsPayment = false)
    {
        if(!$oGuest) return '';
        $iNow = current_time('timestamp');
        if((int)$oGuest->uses >= (int)$oGuest->max_uses) return __('Used', 'tickets-passes-for-woocommerce');
        if($bAwaitsPayment && (empty($oGuest->valid_to) || strtotime($oGuest->valid_to) >= $iNow)) return __('Awaiting payment', 'tickets-passes-for-woocommerce');
        if(empty($oGuest->valid_from)) return __("Starts at the holder's first check-in", 'tickets-passes-for-woocommerce');
        if(!empty($oGuest->valid_to) && strtotime($oGuest->valid_to) < $iNow) return __('Expired', 'tickets-passes-for-woocommerce');
        if(strtotime($oGuest->valid_from) > $iNow) return __('Not valid yet', 'tickets-passes-for-woocommerce');
        return __('Active', 'tickets-passes-for-woocommerce');
    }
    /**
     * Stores a pass holder's profile photo.
     *
     * The file is re-encoded rather than moved: it is accepted from a logged-in customer and
     * ends up in the uploads directory, so anything that is not actually a decodable image is
     * rejected by the decode itself, and any payload smuggled into the original bytes does not
     * survive being re-written. It is also scaled down to 300px, since it is only ever shown as
     * a thumbnail on the pass.
     *
     * The row is matched on row id, nano id AND the current user id, so a tampered request
     * cannot attach a photo to somebody else's pass.
     *
     * @return void
     */
    public function ajax_tpfw_profile_image_upload_callback()
    {
        $response = array();
        $response['sMessage'] = __('Something went wrong', 'tickets-passes-for-woocommerce');
        check_ajax_referer('tpfw_ajax_tpfw_profile_image_upload', 'security');

        $wp_current_user = wp_get_current_user();
        if(!$wp_current_user->exists())
        {
            $response['sMessage'] = __('You must be logged in to upload an image', 'tickets-passes-for-woocommerce');
            wp_send_json_error($response);
        }

		if(sanitize_text_field(wp_unslash($_SERVER['REQUEST_METHOD'] ?? '')) != 'POST') 
		{
			$response['sMessage'] = __('Failed to upload image', 'tickets-passes-for-woocommerce');
            wp_send_json_error($response);
		}
        
		// order_id and user_id used to be required here. Neither gated anything: order_id was
		// only fed to wc_get_order() to check it resolved and never compared against the pass
		// row, and the posted user_id was never read - ownership is the "id + user_id +
		// nano_id" lookup below, which uses get_current_user_id() rather than anything posted.
		if(!isset($_POST['row_id']))
        {
			$response['sMessage'] = __('Row ID seems to be missing', 'tickets-passes-for-woocommerce');
            wp_send_json_error($response);
        }
		
		if(!isset($_POST['nano_id']))
        {
			$response['sMessage'] = __('Nano ID seems to be missing', 'tickets-passes-for-woocommerce');
            wp_send_json_error($response);
        }

		if(!class_exists('Imagick') && !function_exists('imagewebp'))
		{
			$response['sMessage'] = __('Compressions functions seems not to be available', 'tickets-passes-for-woocommerce');
            wp_send_json_error($response);
		}

		$_ROW_ID                  	= absint(wp_unslash($_POST['row_id'] ?? ''));
        $_NANO_ID             		= preg_replace('/[^A-Za-z0-9\-]/', '', ((string) sanitize_text_field(wp_unslash($_POST['nano_id'] ?? ''))));

		
		global $wpdb;
		// %d for the row id (it is cast to int above), and "deleted IS NULL" to match the
		// sibling lookups in this class - without it a cancelled pass still accepted uploads.
		$sPassPrepared = $wpdb->prepare(
			'SELECT * FROM %i WHERE id = %d AND user_id = %d AND nano_id = %s AND parent_nano_id_fk IS NULL AND deleted IS NULL;',
			array(
				$wpdb->prefix . 'tpfw_pass',
				$_ROW_ID,
				get_current_user_id(),
				$_NANO_ID,
				)
			);
		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- $sPassPrepared is the return value of $wpdb->prepare() above.
		$aPassResult   = $wpdb->get_results($sPassPrepared);
		   
		if(empty($aPassResult))
		{
			$response['sMessage'] = __('Failed to find pass with the given ID', 'tickets-passes-for-woocommerce');
            wp_send_json_error($response);
		}
		$oPassResult                       = $aPassResult[0];
		
		$_pass_profile_image_upload_enable = get_post_meta($oPassResult->product_id, '_tpfw_pass_profile_image_upload_enable', true);
		if($_pass_profile_image_upload_enable != "yes")
		{
			$response['sMessage'] = __('Profile image upload is not enabled for this product', 'tickets-passes-for-woocommerce');
            wp_send_json_error($response);
		}

		// The photo is what door staff compare the holder against, and the customer is told it
		// cannot be changed afterwards. Hiding the button was the only thing enforcing that; a
		// hand-built POST could swap the photo at will.
		if(!empty($oPassResult->profile_image_type))
		{
			$response['sMessage'] = __('A profile image has already been uploaded for this pass and cannot be changed.', 'tickets-passes-for-woocommerce');
            wp_send_json_error($response);
		}

        if(!isset($_FILES['profile_image']) || !is_array($_FILES['profile_image']))
        {
			$response['sMessage'] = __('No image or invalid image uploaded', 'tickets-passes-for-woocommerce');
            wp_send_json_error($response);
        }

		// PHP reports oversize/partial uploads through 'error' with an empty tmp_name; say so
		// rather than falling through to a misleading "not an image".
		// phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- PHP's own upload status code, cast to int; there is nothing textual to sanitize.
		$iUploadError = (int) ($_FILES['profile_image']['error'] ?? UPLOAD_ERR_NO_FILE);
		if($iUploadError !== UPLOAD_ERR_OK)
		{
			$response['sMessage'] = in_array($iUploadError, array(UPLOAD_ERR_INI_SIZE, UPLOAD_ERR_FORM_SIZE), true)
				? __('The uploaded file is too big', 'tickets-passes-for-woocommerce')
				: __('The upload did not complete. Please try again.', 'tickets-passes-for-woocommerce');
            wp_send_json_error($response);
		}
		// phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- tmp_name is the path PHP generated for the upload, not user-supplied data.
		if(empty($_FILES['profile_image']['tmp_name']) || !is_uploaded_file($_FILES['profile_image']['tmp_name']))
		{
			$response['sMessage'] = __('No image or invalid image uploaded', 'tickets-passes-for-woocommerce');
            wp_send_json_error($response);
		}
		
		
		if(empty(wp_check_filetype(basename(sanitize_file_name(wp_unslash($_FILES['profile_image']['name']))))['ext'])) 
		{
			$response['sMessage'] = __('Not image or invalid image uploaded', 'tickets-passes-for-woocommerce');
            wp_send_json_error($response);
		} 

		$aAllowedMimeTypes = array('image/jpeg', 'image/png', 'image/webp');

		// The sniffed type is compared against the allowlist, not merely checked for being
		// non-empty: finfo answers "text/html" just as happily as "image/png", and the only
		// thing that used to reject it was getimagesize() further down. Both now have to agree.
		$oFinfo = finfo_open(FILEINFO_MIME_TYPE);
		// phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- tmp_name is the path PHP generated for the upload, not user-supplied data; the file itself is validated by wp_check_filetype/finfo/getimagesize before use.
		$sSniffedMime = $oFinfo ? finfo_file($oFinfo, $_FILES['profile_image']['tmp_name']) : false;
		// The handle holds an open magic database for the rest of the request otherwise.
		unset($oFinfo);
		if(!$sSniffedMime || !in_array($sSniffedMime, $aAllowedMimeTypes, true))
		{
			$response['sMessage'] = __('Not image or invalid image uploaded', 'tickets-passes-for-woocommerce');
            wp_send_json_error($response);
		}

		// phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized,WordPress.PHP.NoSilencedErrors.Discouraged -- tmp_name is the path PHP generated for the upload, not user-supplied data; the file itself is validated by wp_check_filetype/finfo/getimagesize before use, and the @ only mutes getimagesize()'s warning on a non-image, which the false check below handles.
		$aImageSize = @getimagesize($_FILES['profile_image']['tmp_name']);
		if(!$aImageSize)
		{
			$response['sMessage'] = __('Not image or invalid image uploaded', 'tickets-passes-for-woocommerce');
            wp_send_json_error($response);
		}
						
        // Second opinion on the same file: finfo above sniffs the magic bytes, this decodes the
        // image header. A file has to look like an allowed image to both.
        if(!in_array($aImageSize['mime'], $aAllowedMimeTypes, true))
        {
            $response['sMessage'] = __('File is not an image', 'tickets-passes-for-woocommerce');
            wp_send_json_error($response);
        }

        // The header's claimed pixel size is what the decoder allocates for, not the file size -
        // a few-hundred-byte file can declare 30000x30000 and take the PHP process down on
        // imagecreatefrom*(). Refuse before decoding. 8000 a side / 20 megapixels is far above
        // any phone photo and the result is scaled to 300px anyway.
        $iWidth  = (int)($aImageSize[0] ?? 0);
        $iHeight = (int)($aImageSize[1] ?? 0);
        if($iWidth < 1 || $iHeight < 1 || $iWidth > self::MAX_IMAGE_SIDE || $iHeight > self::MAX_IMAGE_SIDE || ($iWidth * $iHeight) > self::MAX_IMAGE_PIXELS)
        {
            $response['sMessage'] = __('The image is too large in pixels. Please upload a smaller photo.', 'tickets-passes-for-woocommerce');
            wp_send_json_error($response);
        }

		$_pass_profile_image_upload_max_size = $this->get_profile_image_max_mb($oPassResult->product_id);

		// "5000 < $iFileSize &&" made the max size check unreachable for small files and never
		// enforced the intended 5kb minimum on its own - the two limits are separate rules.
		// phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- tmp_name is the path PHP generated for the upload, not user-supplied data; the file itself is validated by wp_check_filetype/finfo/getimagesize before use.
		$iFileSize = filesize($_FILES['profile_image']['tmp_name']);
		if($iFileSize > ($_pass_profile_image_upload_max_size * 1024 * 1024))
        {
            $response['sMessage'] = __('The uploaded file is too big', 'tickets-passes-for-woocommerce');
            wp_send_json_error($response);
        }

		$_pass_profile_image_upload_compression_algo = get_post_meta($oPassResult->product_id, '_tpfw_pass_profile_image_upload_compression_algo', true);
		// The check further up only refuses the upload when BOTH extensions are missing, so a
		// host with just one of them still reaches the branch for the other and used to fatal
		// on the first call into it.
		// GD is checked per format too: a GD built without WebP has no imagecreatefromwebp().
		$sGDReader = array('image/jpeg' => 'imagecreatefromjpeg', 'image/webp' => 'imagecreatefromwebp', 'image/png' => 'imagecreatefrompng');
		if(($_pass_profile_image_upload_compression_algo == 'gd'      && (!function_exists('imagecreatefromjpeg') || !function_exists($sGDReader[$aImageSize['mime']]))) ||
		   ($_pass_profile_image_upload_compression_algo == 'imagick' && !class_exists('Imagick')))
		{
			$response['sMessage'] = __('The image compression method selected for this product is not available on this server', 'tickets-passes-for-woocommerce');
			wp_send_json_error($response);
		}

		$sUploadDir = $this->oFunctions->get_profile_image_upload_dir();
		if(!is_dir($sUploadDir) && !wp_mkdir_p($sUploadDir))
		{
			$response['sMessage'] = __('The image could not be saved. Please try again.', 'tickets-passes-for-woocommerce');
			wp_send_json_error($response);
		}
		$sClaim = 'p' . bin2hex(random_bytes(4)); // Fits profile_image_type VARCHAR(10).
		$sTempPath = $sUploadDir . $_NANO_ID . '.' . $sClaim . '.tmp';

		if($_pass_profile_image_upload_compression_algo == 'gd')
		{
			// phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- tmp_name is the path PHP generated for the upload, not user-supplied data; the file itself is validated by wp_check_filetype/finfo/getimagesize before use.
			$sTmpName = $_FILES['profile_image']['tmp_name'];

			if($aImageSize['mime'] == 'image/jpeg')     { $oGDimage = imagecreatefromjpeg($sTmpName); $sUploadedFileType = 'jpeg'; }
			elseif($aImageSize['mime'] == 'image/webp') { $oGDimage = imagecreatefromwebp($sTmpName); $sUploadedFileType = 'webp'; }
			elseif($aImageSize['mime'] == 'image/png')  { $oGDimage = imagecreatefrompng($sTmpName);  $sUploadedFileType = 'png';  }
			else
			{
				$response['sMessage'] = __('No valid Image compression for the given mime type', 'tickets-passes-for-woocommerce');
				wp_send_json_error($response);
			}

			if(!$oGDimage)
			{
				$response['sMessage'] = __('The image could not be read', 'tickets-passes-for-woocommerce');
				wp_send_json_error($response);
			}

			// Phones store photos sideways and record the turn in EXIF, which the re-encode below
			// drops, so the turn goes into the pixels instead. Only JPEG carries it here.
			$iOrientation = 1;
			if($sUploadedFileType == 'jpeg' && function_exists('exif_read_data'))
			{
				// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- the @ only mutes exif_read_data()'s warning on a malformed EXIF block; the photo is then kept as stored.
				$aExif        = @exif_read_data($sTmpName);
				$iOrientation = (int)($aExif['Orientation'] ?? 1);
			}

			// The GD branch re-encoded at full resolution while the Imagick branch downscaled to
			// 300x300, so the same upload produced either a 20kb thumbnail or an 8mb original
			// purely on which extension the product happened to be set to. Both paths now cap at
			// the same box; -1 keeps the aspect ratio. Scaled before the turn so the turn works on
			// the small copy.
			// The box is square, so the larger side sets the scale whichever way the photo is turned.
			$fScale      = min(1, 300 / max(imagesx($oGDimage), imagesy($oGDimage)));
			$oGDscaled   = imagescale($oGDimage, max(1, (int)round(imagesx($oGDimage) * $fScale)), max(1, (int)round(imagesy($oGDimage) * $fScale)));
			if($oGDscaled)
			{
				$oGDimage = $oGDscaled;
			}

			if(isset(self::EXIF_TURN[$iOrientation]) && ($oGDturned = imagerotate($oGDimage, self::EXIF_TURN[$iOrientation], 0)))
			{
				$oGDimage = $oGDturned;
			}
			if(isset(self::EXIF_MIRROR[$iOrientation]))
			{
				imageflip($oGDimage, self::EXIF_MIRROR[$iOrientation] == 'h' ? IMG_FLIP_HORIZONTAL : IMG_FLIP_VERTICAL);
			}

			// Keep PNG transparency through the re-encode; without these two calls transparent
			// regions come out black.
			if($sUploadedFileType == 'png')
			{
				imagealphablending($oGDimage, false);
				imagesavealpha($oGDimage, true);
			}

			if($sUploadedFileType == 'jpeg')     { $bWritten = imagejpeg($oGDimage, $sTempPath, 85); }
			elseif($sUploadedFileType == 'webp') { $bWritten = imagewebp($oGDimage, $sTempPath, 85); }
			else                                 { $bWritten = imagepng($oGDimage, $sTempPath, 8);   }

			// Without this the images stay allocated for the rest of the request; every variable
			// still holding one has to let go.
			unset($oGDimage, $oGDscaled, $oGDturned);
		}
		else if($_pass_profile_image_upload_compression_algo == 'imagick')
		{
			// Imagick throws rather than returning false; an uncaught ImagickException here was a
			// bare 500 to the customer instead of the JSON error the page knows how to show.
			try
			{
				$im = new Imagick();
				// Belt and braces under the header check above: even if a container lies about
				// its size, ImageMagick refuses to allocate past these instead of eating RAM.
				$im->setResourceLimit(Imagick::RESOURCETYPE_WIDTH,  self::MAX_IMAGE_SIDE);
				$im->setResourceLimit(Imagick::RESOURCETYPE_HEIGHT, self::MAX_IMAGE_SIDE);
				$im->setResourceLimit(Imagick::RESOURCETYPE_AREA,   self::MAX_IMAGE_PIXELS);
				// phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- tmp_name is the path PHP generated for the upload, not user-supplied data; the file itself is validated by wp_check_filetype/finfo/getimagesize before use.
				$im->readImage($_FILES['profile_image']['tmp_name']);
				// The same EXIF turn as the GD branch, with the tag reset so it is not applied twice.
				$iOrientation = $im->getImageOrientation();
				if(isset(self::EXIF_TURN[$iOrientation]))   { $im->rotateImage('#000', 360 - self::EXIF_TURN[$iOrientation]); }
				if(isset(self::EXIF_MIRROR[$iOrientation])) { self::EXIF_MIRROR[$iOrientation] == 'h' ? $im->flopImage() : $im->flipImage(); }
				$im->setImageOrientation(Imagick::ORIENTATION_TOPLEFT);
				$im->resizeImage(300,300,Imagick::FILTER_CATROM , 1, TRUE);
				$im->setImageFormat("webp");
				$im->setOption('webp:method', '6');
				// GD re-encodes pixels only; without this EXIF (GPS included), XMP and IPTC from a
				// phone photo were copied into the webp that door staff see. After the turn, which
				// still needs the Orientation tag.
				$im->stripImage();
				$bWritten = $im->writeImage($sTempPath);
				$sUploadedFileType = 'webp';
				$im->clear();
			}
			catch(Exception $e)
			{
				$bWritten = false;
			}
		}
		else
		{
			$response['sMessage'] = __('No valid Image compression algo selected for this product', 'tickets-passes-for-woocommerce');
            wp_send_json_error($response);
		}

		// The DB row used to be updated whether or not the file was written, which hid the
		// upload button for good and left a broken image the customer could never replace.
		if(empty($bWritten))
		{
			if(file_exists($sTempPath)) wp_delete_file($sTempPath);
			$response['sMessage'] = __('The image could not be saved. Please try again or contact the shop.', 'tickets-passes-for-woocommerce');
            wp_send_json_error($response);
		}

		// Only one request can change an empty field to its private claim. The temporary image
		// is not published until that claim is confirmed by the database.
		$iClaimed = $wpdb->query($wpdb->prepare(
			'UPDATE %i SET profile_image_type = %s WHERE id = %d AND nano_id = %s AND user_id = %d AND deleted IS NULL AND (profile_image_type IS NULL OR profile_image_type = %s)',
			$wpdb->prefix . 'tpfw_pass', $sClaim, $_ROW_ID, $_NANO_ID, get_current_user_id(), ''
		));
		if($iClaimed !== 1)
		{
			wp_delete_file($sTempPath);
			$response['sMessage'] = $iClaimed === false
				? __('The image could not be saved. Please try again.', 'tickets-passes-for-woocommerce')
				: __('A profile image has already been uploaded for this pass and cannot be changed.', 'tickets-passes-for-woocommerce');
			wp_send_json_error($response);
		}

		$sTargetPath = $sUploadDir . $_NANO_ID . '.' . $sUploadedFileType;
		// The claim above is exclusive, so a file already at the target is an orphan - the old
		// code wrote the file before a database update that could fail. rename() replaces it;
		// refusing to, as this once did, meant that pass could never get a photo.
		// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged,WordPress.WP.AlternativeFunctions.rename_rename -- atomic replace of the orphan (see above); a failed rename is reported through the controlled JSON error below.
		$bPublished = @rename($sTempPath, $sTargetPath);
		$iFinalized = $bPublished ? $wpdb->query($wpdb->prepare(
			'UPDATE %i SET profile_image_type = %s WHERE id = %d AND nano_id = %s AND user_id = %d AND profile_image_type = %s',
			$wpdb->prefix . 'tpfw_pass', $sUploadedFileType, $_ROW_ID, $_NANO_ID, get_current_user_id(), $sClaim
		)) : false;
		if($iFinalized !== 1)
		{
			if($bPublished) wp_delete_file($sTargetPath);
			if(file_exists($sTempPath)) wp_delete_file($sTempPath);
			// No user_id predicate: an admin transfer mid-upload changes user_id and fails the
			// finalize above, and matching on it here left the claim stuck for the new holder.
			// The random claim token alone proves this request set the value.
			$wpdb->query($wpdb->prepare(
				'UPDATE %i SET profile_image_type = NULL WHERE id = %d AND nano_id = %s AND profile_image_type = %s',
				$wpdb->prefix . 'tpfw_pass', $_ROW_ID, $_NANO_ID, $sClaim
			));
			$response['sMessage'] = __('The image could not be saved. Please try again.', 'tickets-passes-for-woocommerce');
			wp_send_json_error($response);
		}

		// Files are named <nano_id>.<ext>, so swapping a PNG for a JPEG left the PNG behind
		// forever - orphaned, still web-reachable, and never counted against anything.
		foreach(array('jpeg', 'png', 'webp') as $sStaleType)
		{
			$sStalePath = $this->oFunctions->get_profile_image_upload_dir() . $_NANO_ID . '.' . $sStaleType;
			if($sStaleType !== $sUploadedFileType && file_exists($sStalePath))
			{
				wp_delete_file($sStalePath);
			}
		}

                
        $response['sMessage']   = __('You have successfully uploaded an image to your membership card.', 'tickets-passes-for-woocommerce');
        wp_send_json_success($response);
    }


}
