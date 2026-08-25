<?php
defined('ABSPATH') or die('No script kiddies please!');

/**
 * Passes admin screen: every issued pass with its guest passes, and the row actions.
 *
 * The table itself is TPFW_Pass_Table_Dashboard at the bottom of this file; this class owns the
 * menu entry, the assets and the four AJAX row actions.
 *
 * @package Ticket_Timeslot_Pass_Products
 */
class TPFW_Pass_Dashboard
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
		$this->load_settings_dependencies();
	}

	/**
	 * Registers the Passes screen, its assets and the four row actions.
	 *
	 * @return void
	 */
	private function load_settings_dependencies() 
	{
		add_action('admin_menu', 											array($this, 'add_settings_page'));

		add_action('admin_enqueue_scripts', 								array($this, 'enqueue_script_admin'));
		
		add_action('wp_ajax_tpfw_ajax_admin_delete_pass_image', 			array($this, 'ajax_admin_delete_pass_image_callback'));

		add_action('wp_ajax_tpfw_ajax_admin_resend_pass', 					array($this, 'ajax_admin_resend_pass_callback'));

		add_action('wp_ajax_tpfw_ajax_admin_reset_pass', 					array($this, 'ajax_admin_reset_pass_callback'));

		add_action('wp_ajax_tpfw_ajax_admin_cancel_pass', 					array($this, 'ajax_admin_cancel_pass_callback'));
	}


	
	/**
	 * Loads the dashboard script and stylesheet, and only on this screen.
	 *
	 * @return void
	 */
	public function enqueue_script_admin()
	{
		global $pagenow;
        $aParams = array
        (
            'aNonces'     => $this->oFunctions->get_ajax_nonces(array('ajax_admin_cancel_pass', 'ajax_admin_delete_pass_image', 'ajax_admin_resend_pass', 'ajax_admin_reset_pass', 'ajax_checkin_pass')),
            // The row actions used to swallow every failure silently - a refused cancel
            // looked exactly like a successful one. The handlers already return sMessage;
            // this is the fallback for a request that never reached them.
            'translations' => array(
                'sActionFailed' => __('The action could not be completed. Please try again.', 'tickets-passes-for-woocommerce'),
            ),
        );

		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only check of the current admin screen to decide whether to enqueue assets; no state is changed.
		if(isset($pagenow) && $pagenow == 'admin.php' && isset($_GET['page']) && sanitize_text_field(wp_unslash($_GET['page'] ?? '')) == 'tpfw-pass')
    	{
	        wp_register_script($this->sPrefix.'pass-dashboard', plugins_url('', __FILE__).'/js/pass-dashboard.js', array('jquery'), filemtime(dirname(__FILE__).'/js/pass-dashboard.js'), true);
	        wp_enqueue_script($this->sPrefix.'pass-dashboard');
	        wp_localize_script($this->sPrefix.'pass-dashboard', 'tpfwParamsPassDashboard', $aParams);

	        wp_enqueue_style($this->sPrefix.'pass-dashboard', plugins_url('', __FILE__).'/css/pass-dashboard.css', array(), filemtime(dirname(__FILE__).'/css/pass-dashboard.css'));
    	}
	}

	/**
	 * Adds the Passes entry to the plugin menu.
	 *
	 * @return void
	 */
	public function add_settings_page()
	{
		add_submenu_page(
			'tpfw',
			__('Pass', 'tickets-passes-for-woocommerce'),
			__('Passes', 'tickets-passes-for-woocommerce'),
			'manage_woocommerce',
			'tpfw-pass',
			array($this, 'theme_settings_page'),
		);
	}

	/**
	 * Renders the Passes screen.
	 *
	 * @return void
	 */
	public function theme_settings_page() 
	{
		$this->page_content();
	}

	/**
	 * Builds the list table and includes the page wrapper.
	 *
	 * @return void
	 */
	public function page_content()
	{					     
		$oPassTableDashboard	= new TPFW_Pass_Table_Dashboard($this->oFunctions, $this->sTextDomain);						
		include('template/page-content.php');
	}

	/**
	 * Removes a pass holder's profile photo.
	 *
	 * The row is matched on id, nano id AND user id together, so a tampered request cannot
	 * clear the photo off a pass it did not name in full. The file is only unlinked once that
	 * UPDATE actually matched a row - the extension comes from the request and is whitelisted,
	 * but the path is still built from the stored nano id rather than anything posted.
	 *
	 * @return void
	 */
	public function ajax_admin_delete_pass_image_callback()
	{
		$response = array();
		check_ajax_referer('tpfw_ajax_admin_delete_pass_image', 'security');
		if(!$this->oFunctions->user_can_manage())
		{
			$response['sMessage'] = __('This action is only allowed for site admins', 'tickets-passes-for-woocommerce');
			wp_send_json_error($response);
		}

		if(empty($_POST['row_id']) || !isset($_POST['row_id']))
		{
			$response['sMessage'] = __('Row ID not found', 'tickets-passes-for-woocommerce');
			wp_send_json_error($response);
		}
		$iRowID 					= sanitize_text_field(wp_unslash($_POST['row_id'] ?? ''));

		if(empty($_POST['profile_image_type']) || !isset($_POST['profile_image_type']))
		{
			$response['sMessage'] = __('Missing Image extension', 'tickets-passes-for-woocommerce');
			wp_send_json_error($response);
		}
		$sProfileImageType 					= sanitize_text_field(wp_unslash($_POST['profile_image_type'] ?? ''));
		if(!in_array($sProfileImageType, array('jpeg', 'jpg', 'png', 'webp'), true))
		{
			$response['sMessage'] = __('Invalid image extension', 'tickets-passes-for-woocommerce');
			wp_send_json_error($response);
		}

		if(empty($_POST['user_id']) || !isset($_POST['user_id']))
		{
			$response['sMessage'] = __('User ID not found', 'tickets-passes-for-woocommerce');
			wp_send_json_error($response);
		}
		$sUserID 					= sanitize_text_field(wp_unslash($_POST['user_id'] ?? ''));

		if(empty($_POST['nano_id']) || !isset($_POST['nano_id']))
		{
			$response['sMessage'] = __('Nano ID not found', 'tickets-passes-for-woocommerce');
			wp_send_json_error($response);
		}
		$sNanoID 					= sanitize_text_field(wp_unslash($_POST['nano_id'] ?? ''));
		if(!preg_match('/^[a-zA-Z0-9]+$/', $sNanoID))
		{
			$response['sMessage'] = __('Invalid Nano ID', 'tickets-passes-for-woocommerce');
			wp_send_json_error($response);
		}

		$oUser = get_user_by('ID', $sUserID);
		if($oUser == null && $oUser == "")
		{
			$response['sMessage'] = __('User with the given ID, was not found', 'tickets-passes-for-woocommerce');
			wp_send_json_error($response);
		}						

		global $wpdb;
		$oUploadFileTypePrepared = $wpdb->prepare(
			'UPDATE %i
			SET profile_image_type = NULL
			WHERE id = %d AND nano_id = %s AND user_id = %d;',
			array(
				$wpdb->prefix . 'tpfw_pass',             				
				$iRowID,
				$sNanoID,
				$sUserID,
			)            
		);		
		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- $oUploadFileTypePrepared is the return value of $wpdb->prepare() above.
		$wpdb->query($oUploadFileTypePrepared);
		if($wpdb->rows_affected > 0)
		{
			$sImagePath = $this->oFunctions->get_profile_image_upload_dir().$sNanoID.'.'.$sProfileImageType;
			if(file_exists($sImagePath))
			{
				wp_delete_file($sImagePath);
			}
		}

		$response['sMessage'] 		= __('Pass Profile image have successfully been removed', 'tickets-passes-for-woocommerce');
		wp_send_json_success($response);
	}
	/**
	 * Re-sends an existing pass's email to the account that owns it.
	 *
	 * The address is taken from the user record, never from the request. Guest passes get the
	 * guest wording - resend_pass_email_replacement() is told which it is by the presence of
	 * a parent nano id on the row.
	 *
	 * @return void
	 */
	public function ajax_admin_resend_pass_callback()
	{
		$response = array();
		check_ajax_referer('tpfw_ajax_admin_resend_pass', 'security');
		if(!$this->oFunctions->user_can_manage())
		{
			$response['sMessage'] = __('This action is only allowed for site admins', 'tickets-passes-for-woocommerce');
			wp_send_json_error($response);
		}
	
		if (empty($_POST['order_id']) || !isset($_POST['order_id'])) 
		{
			$response['sMessage'] = __('Order ID not found', 'tickets-passes-for-woocommerce');
			wp_send_json_error($response);
		}
		$iOrderID = sanitize_text_field(wp_unslash($_POST['order_id'] ?? ''));
	
		if (empty($_POST['user_id']) || !isset($_POST['user_id'])) 
		{
			$response['sMessage'] = __('User ID not found', 'tickets-passes-for-woocommerce');
			wp_send_json_error($response);
		}
		$iUserID = sanitize_text_field(wp_unslash($_POST['user_id'] ?? ''));
	
		if (empty($_POST['nano_id']) || !isset($_POST['nano_id'])) 
		{
			$response['sMessage'] = __('Nano ID not found', 'tickets-passes-for-woocommerce');
			wp_send_json_error($response);
		}
		$sNanoID = sanitize_text_field(wp_unslash($_POST['nano_id'] ?? ''));
	
		$oUser = get_user_by('ID', $iUserID);
		if (!$oUser) 
		{
			$response['sMessage'] = __('User with the given ID, was not found', 'tickets-passes-for-woocommerce');
			wp_send_json_error($response);
		}
	
		$sSiteName  = get_option('blogname');
		$sUserEmail = $oUser->data->user_email;
	
		global $wpdb;
		$table_name = $wpdb->prefix . 'tpfw_pass';
		$order_line_row = $wpdb->get_row(
			$wpdb->prepare(
				'SELECT * FROM %i WHERE nano_id = %s',
				$table_name,
				$sNanoID
			)
		);
	
		if(!$order_line_row) 
		{
			$response['sMessage'] = __('No matching row found for the provided Nano ID', 'tickets-passes-for-woocommerce');
			wp_send_json_error($response);
		}
	
		$oOrder = wc_get_order($iOrderID);
		if(!$oOrder) 
		{
			$response['sMessage'] = __('Order not found', 'tickets-passes-for-woocommerce');
			wp_send_json_error($response);
		}
	
		$matched_item = null;
		foreach ($oOrder->get_items() as $oItem) 
		{
			if ((int)$oItem->get_id() === (int)$order_line_row->order_line_id) {
				$matched_item = $oItem;
				break;
			}
		}
	
		if (!$matched_item) {
			$response['sMessage'] = __('No matching order item found for the provided Order Line ID', 'tickets-passes-for-woocommerce');
			wp_send_json_error($response);
		}
				
		// wc_get_product() returns false for a product deleted since the sale, and the pass is
		// still perfectly valid - report it instead of fatalling on the null dereference.
		$oPassProduct = wc_get_product($matched_item->get_product_id());
		if(!$oPassProduct)
		{
			$response['sMessage'] = __('The product this pass was bought from no longer exists', 'tickets-passes-for-woocommerce');
			wp_send_json_error($response);
		}
		$sProductName 				= $oPassProduct->get_name();
		$aSettingsOptions     		= get_option('tpfw_email_settings_options', array());		
		$resend_pass_email_subject 	= esc_html($this->oFunctions->get_email_setting('resend_pass_email', 'subject'));				
		$resend_pass_email_message 	= $this->oFunctions->get_email_setting('resend_pass_email', 'message');		

		$sMessage = '';
		ob_start();
		if($resend_pass_email_message != "" && $resend_pass_email_subject)
		{
			foreach($this->oFunctions->resend_pass_email_replacement($oOrder, $sNanoID, $sProductName, $matched_item, !empty($order_line_row->parent_nano_id_fk)) as $sReplacementKey => $sReplacementText)
			{
				$resend_pass_email_message  = str_replace($sReplacementKey, $sReplacementText, $resend_pass_email_message);
				$resend_pass_email_subject = str_replace($sReplacementKey, $sReplacementText, $resend_pass_email_subject);
			}
			echo wp_kses_post($resend_pass_email_message);
		}			
		$sMessage = ob_get_clean();		
	
		if($sMessage == "" || $sMessage == null || $sMessage == false)
		{
			$response['sMessage'] = __('Email Message was empty, so no email was send', 'tickets-passes-for-woocommerce');
			wp_send_json_error($response);
		}

		$this->oFunctions->tpfw_custom_enmail($sUserEmail, $resend_pass_email_subject, $sMessage, [
			'Content-Type: text/html; charset=UTF-8',
		]);
	
		$response['sMessage'] = __('Ticket has successfully been resent to', 'tickets-passes-for-woocommerce') . ': ' . $sUserEmail;
		wp_send_json_success($response);
	}
	/**
	 * Clears a pass's check-in history and un-cancels it.
	 *
	 * Resetting a parent cascades to its guest passes - see reset_pass().
	 *
	 * @return void
	 */
	public function ajax_admin_reset_pass_callback()
	{
		$response = array();
		check_ajax_referer('tpfw_ajax_admin_reset_pass', 'security');
		if(!$this->oFunctions->user_can_manage())
		{
			$response['sMessage'] = __('This action is only allowed for site admins', 'tickets-passes-for-woocommerce');
			wp_send_json_error($response);
		}

		if(empty($_POST['nano_id']) || !isset($_POST['nano_id']))
		{
			$response['sMessage'] = __('Nano ID not found', 'tickets-passes-for-woocommerce');
			wp_send_json_error($response);
		}
		
		$sNanoID      = sanitize_text_field(wp_unslash($_POST['nano_id'] ?? ''));
		$oResetResult = $this->oFunctions->reset_pass($sNanoID);
		if(!$oResetResult['bSuccess'])
		{
			$response['sMessage'] = $oResetResult['sMessage'];
			wp_send_json_error($response);
		}
		

		$response['sNewStatus'] 	= $this->oFunctions->get_status_pill_html(__('Active', 'tickets-passes-for-woocommerce'));
		$response['sMessage'] 		= __('Pass have successfully been reset', 'tickets-passes-for-woocommerce');
		$response['sNewUses']		= '0 / ' . $oResetResult['iMaxUses'];
		$response['aGuestUses']		= array_map(function($oGuest)
		{
			return array(
				'sNanoId'  => $oGuest->nano_id,
				'sNewUses' => '0 / ' . $oGuest->max_uses,
			);
		}, $oResetResult['aGuestUses']);
		wp_send_json_success($response);
	}
	/**
	 * Cancels a pass so it can no longer be checked in.
	 *
	 * Soft delete - the row and its history stay, which is what the Cancelled pill and its
	 * timestamp are read from.
	 *
	 * @return void
	 */
	public function ajax_admin_cancel_pass_callback()
	{
		$response = array();
		check_ajax_referer('tpfw_ajax_admin_cancel_pass', 'security');
		if(!$this->oFunctions->user_can_manage())
		{
			$response['sMessage'] = __('This action is only allowed for site admins', 'tickets-passes-for-woocommerce');
			wp_send_json_error($response);
		}

		if(empty($_POST['nano_id']) || !isset($_POST['nano_id']))
		{
			$response['sMessage'] = __('Nano ID not found', 'tickets-passes-for-woocommerce');
			wp_send_json_error($response);
		}

		$sNanoID 					= sanitize_text_field(wp_unslash($_POST['nano_id'] ?? ''));
		
		$oCancelResult = $this->oFunctions->cancel_pass($sNanoID);
		if(!$oCancelResult['bSuccess'])
		{
			$response['sMessage'] = $oCancelResult['sMessage'];
			wp_send_json_error($response);
		}

		$sDateTimeFormat 			= $this->oFunctions->get_datetime_format('datetime');
		$response['sNewStatus'] 	= $this->oFunctions->get_status_pill_html(__('Cancelled', 'tickets-passes-for-woocommerce'), gmdate($sDateTimeFormat, current_time('timestamp')));
		$response['sMessage'] 		= __('Pass have successfully been cancelled', 'tickets-passes-for-woocommerce');
		wp_send_json_success($response);
	}
}


if (!class_exists('WP_List_Table')) 
{
    require_once(ABSPATH . 'wp-admin/includes/class-wp-list-table.php');
}
/**
 * WP_List_Table rendering of the pass table, with guest passes nested under their parent.
 */
class TPFW_Pass_Table_Dashboard extends WP_List_Table
{
	public    $perPage    = 20;
	protected $oFunctions;
	protected $sTextDomain;

    /**
     * @param TPFW_Functions $oFunctions  Shared helper instance.
     * @param string        $sTextDomain Text domain for the column labels.
     */
    function __construct($oFunctions, $sTextDomain)
    {
		$this->oFunctions		= $oFunctions;
		$this->sTextDomain		= $sTextDomain;
        parent::__construct(array(
            'singular' => 'pass',
            'plural'   => 'passes',
            'ajax'     => false
        ));

    }


    /**
     * Renders the search box above the table.
     *
     * @param string $which Either 'top' or 'bottom'; only the top gets the form.
     * @return void
     */
    function extra_tablenav($which)
    {		
		if ($which == "top") 
		{
            // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only input used to decide what to display; no state is changed.
            $search = (isset($_REQUEST['s'])) ? wp_unslash(trim(sanitize_text_field(wp_unslash($_REQUEST['s'] ?? '')))) : '';
			?>
				<form method="get">
					<?php // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only input used to decide what to display; no state is changed. ?>
					<input type="hidden" name="page" value="<?php echo esc_attr(sanitize_text_field(wp_unslash($_REQUEST['page'] ?? ''))); ?>" />
					<div class="alignleft actions">
						<label class="screen-reader-text" for="search-action-top"><?php esc_html_e('Search', 'tickets-passes-for-woocommerce'); ?></label>
						<input type="search" id="post-search-input" name="s" value="<?php echo esc_attr($search); ?>" placeholder="<?php esc_attr_e('Search', 'tickets-passes-for-woocommerce'); ?>">
						<?php submit_button(__('Search', 'tickets-passes-for-woocommerce'), 'button', '', false, array('id' => 'search-submit')); ?>
					</div>
				</form>
			<?php
        }
    }


    /**
     * @return array Column id => translated heading.
     */
    function get_columns()
    {
        $columns = array(
            'buyer_user'             => __('Buyer', 'tickets-passes-for-woocommerce'),
            'profile_image'          => __('Profile Image', 'tickets-passes-for-woocommerce'),
            'pass_holder_name' => __('Holder Name', 'tickets-passes-for-woocommerce'),
            'nano_id'                => __('Pass ID', 'tickets-passes-for-woocommerce'),
            'status'                 => __('Status', 'tickets-passes-for-woocommerce'),
            'valid'                  => __('Valid from', 'tickets-passes-for-woocommerce'),
            'uses'                   => __("Check-in's", 'tickets-passes-for-woocommerce'),
            'product_id'             => __('Product', 'tickets-passes-for-woocommerce'),
            'order_id'               => __('Order', 'tickets-passes-for-woocommerce'),
            'created'                => __('Created', 'tickets-passes-for-woocommerce'),            
            'actions'                => __('Actions', 'tickets-passes-for-woocommerce')
        );
        return $columns;
    }


    /**
     * Derives a pass's status from the row.
     *
     * Ordered so the strongest state wins: cancelled beats expired beats not-yet-valid. Unlike
     * tickets a pass has no "used up" state - max_uses is a per-period allowance, not a total.
     *
     * @param object $oResult Row from the pass table.
     * @return string Translated label.
     */
    private function get_status_label($oResult)
    {
        if($oResult->deleted != null && $oResult->deleted != "")
        {
            return __('Cancelled', 'tickets-passes-for-woocommerce');
        }
        else if(strtotime($oResult->valid_to) < current_time('timestamp'))
        {
            return __('Expired', 'tickets-passes-for-woocommerce');
        }
        else if(strtotime($oResult->valid_from) > current_time('timestamp'))
        {
            return __('Not valid yet', 'tickets-passes-for-woocommerce');
        }
        else
        {
            return __('Active', 'tickets-passes-for-woocommerce');
        }
    }


    /**
     * Assembles one table row, for both parent passes and guest passes.
     *
     * Action buttons are always rendered and merely hidden when they do not apply: the AJAX
     * handlers .show() them again after a reset, which would otherwise mean rebuilding button
     * markup in JavaScript.
     *
     * @param object $oResult           Row from the pass table.
     * @param string $sStatus           Pre-rendered status pill.
     * @param bool   $bIsCancelled      Whether the row is soft-deleted.
     * @param int    $iStatisticCount   Check-ins recorded against this pass.
     * @param string $sProductHtml      Pre-rendered product link.
     * @param int    $oOrderBuyerID     User id of whoever paid.
     * @param string $sBuyerDisplayName Display name of whoever paid.
     * @param string $sDateOnlyFormat   Configured date format.
     * @param string $sTimeOnlyFormat   Configured time format.
     * @param string $sDateTimeFormat   Configured date+time format.
     * @param bool   $bIsGuestRow       Whether this is a guest pass rather than a parent.
     * @param int    $iGuestPassCount   Guest passes hanging off this parent.
     * @return array Row data keyed by column.
     */
    private function build_row_data($oResult, $sStatus, $bIsCancelled, $iStatisticCount, $sProductHtml, $oOrderBuyerID, $sBuyerDisplayName, $sDateOnlyFormat, $sTimeOnlyFormat, $sDateTimeFormat, $bIsGuestRow, $iGuestPassCount)
    {
        // A guest pass can only be reactivated by resetting its parent (which
        // cascades to every guest) - an independent Reset on a cancelled guest
        // row would be misleading, so a cancelled guest row shows no actions
        // at all rather than a lone Reset button. The buttons still render
        // (just hidden), same as Checkin/Resend/Cancel below - keeping them in
        // the DOM is what lets the reset AJAX handler .show() them back in
        // without needing to reconstruct button markup client-side.
        $bHideAllForGuestRow = $bIsGuestRow && $bIsCancelled;

        $sActionsHtml = '
            <div class="tpfw-actions">
                    <button '.(($bHideAllForGuestRow || empty($oResult->profile_image_type)) ? 'style="display:none;"' : '').' class="button button-secondary tpfw-btn tpfw-btn--reset btn-admin-delete-pass-image"
                        data-attr-rowid="' . esc_attr($oResult->id) . '"
                        data-attr-userid="' . esc_attr($oResult->user_id) . '"
                        data-attr-nanoid="' . esc_attr($oResult->nano_id) . '"
                        data-attr-imagetype="' . esc_attr($oResult->profile_image_type) . '">
                    '.__('Delete Image', 'tickets-passes-for-woocommerce') . '</button>' . '
                    <button '.(($bHideAllForGuestRow || $bIsCancelled) ? 'style="display:none;"' : '').' class="button button-secondary tpfw-btn tpfw-btn--checkin btn-admin-checkin-pass"
                        data-attr-userid="' . esc_attr($oResult->user_id) . '"
                        data-attr-nanoid="' . esc_attr($oResult->nano_id) . '"
                        data-attr-maxuses="' . esc_attr($oResult->max_uses) . '">
                    '. __('Checkin', 'tickets-passes-for-woocommerce') . '</button>';

        if(!$bIsGuestRow && $iGuestPassCount > 0)
        {
            $sActionsHtml .= '
                    <button type="button" class="button button-secondary tpfw-btn tpfw-btn--guestpass btn-admin-toggle-guestpass"
                        data-attr-nanoid="' . esc_attr($oResult->nano_id) . '">
                    '. __('Guest Pass', 'tickets-passes-for-woocommerce') . '</button>';
        }

        $sActionsHtml .= '
                    <button '.($bHideAllForGuestRow ? 'style="display:none;"' : '').' class="button button-secondary tpfw-btn tpfw-btn--reset btn-admin-reset-pass"
                        data-attr-nanoid="' . esc_attr($oResult->nano_id) . '"
                        data-attr-orderid="' . esc_attr($oResult->order_id) . '"
                        data-attr-orderlineid="' . esc_attr($oResult->order_line_id) . '">
                    '.__('Reset', 'tickets-passes-for-woocommerce') . '</button>' . '
                    <button '.(($bHideAllForGuestRow || $bIsCancelled) ? 'style="display:none;"' : '').' class="button button-secondary tpfw-btn tpfw-btn--resend btn-admin-resend-pass"
                        data-attr-userid="' . esc_attr($oResult->user_id) . '"
                        data-attr-nanoid="' . esc_attr($oResult->nano_id) . '"
                        data-attr-orderid="' . esc_attr($oResult->order_id) . '">
                    '.__('Resend', 'tickets-passes-for-woocommerce') . '</button>' . '
                    <button '.(($bHideAllForGuestRow || $bIsCancelled) ? 'style="display:none;"' : '').' class="button button-secondary tpfw-btn tpfw-btn--cancel btn-admin-cancel-pass"
                        data-attr-nanoid="' . esc_attr($oResult->nano_id) . '"
                        data-attr-orderid="' . esc_attr($oResult->order_id) . '"
                        data-attr-orderlineid="' . esc_attr($oResult->order_line_id) . '">
                    '.__('Cancel', 'tickets-passes-for-woocommerce') . '</button>' . '
            </div>
            ';

        return array(
            'nano_id_raw'               => $oResult->nano_id,
            'buyer_user'                => '<a target="_blank" href="' . esc_url(get_edit_user_link($oOrderBuyerID)) . '">#' . (int) $oOrderBuyerID . ' ' . esc_html($sBuyerDisplayName) . '</a>',
            'profile_image'             => (!$bIsGuestRow && !empty($oResult->profile_image_type)) ? '<img src="'.esc_url($this->oFunctions->get_profile_image_upload_url() . $oResult->nano_id . '.' . $oResult->profile_image_type).'" class="tpfw-profile-thumb">' : "",
            'pass_holder_name'    => esc_html($oResult->firstname . (!empty($oResult->lastname) ? ' ' . mb_substr($oResult->lastname, 0, 1) . '.' : '')),
            'nano_id'                   => $this->oFunctions->get_truncated_id_html($oResult->nano_id, 'tpfw-nano-id'),
            'status'                    => $sStatus,
            'valid'                     => $this->oFunctions->get_stacked_datetime_html($sDateOnlyFormat, $sTimeOnlyFormat, $oResult->valid_from, __('Valid to', 'tickets-passes-for-woocommerce') . ': ' . gmdate($sDateTimeFormat, strtotime($oResult->valid_to))),
            'uses'                      => esc_html($iStatisticCount . ' / ' . $oResult->max_uses),
            'product_id'                => $sProductHtml,
            'order_id'                  => '<a target="_blank" href="' . esc_url(admin_url('post.php?post=' . (int) $oResult->order_id . '&action=edit')) . '">#' . esc_html($oResult->order_id) . '</a>',
            'created'                   => $this->oFunctions->get_stacked_datetime_html($sDateOnlyFormat, $sTimeOnlyFormat, $oResult->created),
            'actions'                   => $sActionsHtml,
            'guest_passes'              => array(),
        );
    }


    /**
     * Prints a pass row followed by its guest pass rows.
     *
     * Guest rows are real sibling <tr>s in the same table rather than a nested table, so their
     * columns share this table's single sizing pass and line up with the parent above them.
     *
     * @param array $item Row data from build_row_data().
     * @return void
     */
    function single_row($item)
    {
        // Row-separator border (see the general tbody rule) sits right where the
        // guest group's trunk line should start, cutting it off from the parent -
        // drop it on this one column when the row has guest passes, so the trunk
        // reads as starting at the parent row instead of floating below it.
        $sHasGuestsClass = !empty($item['guest_passes']) ? ' class="tpfw-has-guestpass"' : '';
        echo '<tr' . esc_attr($sHasGuestsClass) . '>';
        $this->single_row_columns($item);
        echo '</tr>';

        // Guest pass rows are real sibling <tr>s in the same table (not a nested table
        // in a wrapper row) so their columns share this table's single column-sizing
        // pass and always line up with the pass rows above them. The <tr> itself is
        // never display:none - animating a <tr>/<td>'s height directly is unreliable
        // across browsers. Instead each cell's content sits in a .tpfw-row-inner div,
        // collapsed to height:0 by default, which jQuery slideToggle()s like any
        // normal block element - the surrounding table row's height just follows.
        $iGuestCount = count($item['guest_passes']);

        foreach($item['guest_passes'] as $iIndex => $aGuestItem)
        {
            // A tree connector (trunk line + branch elbow into the name) reads as
            // "belongs to the row above" purely by shape, the way a file-explorer
            // tree does - no label to read. --last stops the trunk halfway so the
            // group visually closes instead of trailing off past its final guest.
            $sPositionClass = ($iIndex === 0) ? ' tpfw-guestpass-row--first' : '';
            $sPositionClass .= ($iIndex === $iGuestCount - 1) ? ' tpfw-guestpass-row--last' : '';
            echo '<tr class="tpfw-guestpass-row' . esc_attr($sPositionClass) . '" data-parent-nanoid="' . esc_attr($item['nano_id_raw']) . '" data-nanoid="' . esc_attr($aGuestItem['nano_id_raw']) . '">';
            foreach(array_keys($this->get_columns()) as $sColumnName)
            {
                // column_default() runs the cell through wp_kses() before returning it, the
                // same as it does for the parent rows core renders through single_row_columns().
                echo '<td class="column-' . esc_attr($sColumnName) . '"><div class="tpfw-row-inner">' . $this->column_default($aGuestItem, $sColumnName) . '</div></td>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- column_default() returns wp_kses()'d markup.
            }
            echo '</tr>';
        }
    }


    /**
     * Loads one page of passes, attaches their guest passes, and renders each row.
     *
     * Check-in counts, orders and guest passes are each fetched in one query for the whole page
     * instead of per row - the per-row version was an N+1 that grew with the page size.
     *
     * @return void
     */
    function prepare_items()
    {
        $columns  = $this->get_columns();
        $hidden   = array();
        $sortable = array();
        $this->_column_headers = array($columns, $hidden, $sortable);

        /* FETCH DATA
        ------------------------------------------------------------------ */
        global $wpdb;
        $sPassTableName          	= $wpdb->prefix . "tpfw_pass";
        $sPassStatisticTableName 	= $wpdb->prefix . "tpfw_pass_stats";
        $sUserTableName            		= $wpdb->prefix . "users";

        // Query
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only list-table search/paging input used only to filter what is displayed; no state is changed.
        $search = (isset($_REQUEST['s'])) ? wp_unslash(trim(sanitize_text_field(wp_unslash($_REQUEST['s'] ?? '')))) : '';

        // Pagination
        $perPage 		= $this->perPage;
        $currentPage 	= $this->get_pagenum();
        $start 			= ($currentPage - 1) * $perPage;


        // Prepare the base query
        $query  = $wpdb->prepare('SELECT * FROM %i', $sPassTableName);
        $query .= $wpdb->prepare(' LEFT JOIN %i ON %i.`user_id` = %i.`ID`', $sUserTableName, $sPassTableName, $sUserTableName);

        // If a search term is set, add a WHERE clause to the query
        if ($search) 
		{
            $search_term = '%' . $wpdb->esc_like($search) . '%';
            $query .= $wpdb->prepare(' WHERE parent_nano_id_fk IS NULL AND (%i.`nano_id` LIKE %s OR %i.`user_id` LIKE %s OR %i.`order_id` LIKE %s OR %i.`id` LIKE %s)', $sPassTableName, $search_term, $sPassTableName, $search_term, $sPassTableName, $search_term, $sUserTableName, $search_term);
        }
		else
		{
			$query .= ' WHERE parent_nano_id_fk IS NULL ';
		}
        // Add the LIMIT clause to the query
        $query .= $wpdb->prepare('ORDER BY `created` DESC  LIMIT %d, %d', $start, $perPage);

        // Run the query
        // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- $query is assembled from $wpdb->prepare() fragments above.
        $aResults = $wpdb->get_results($query);

        // Get the total number of items
        $totalItems = $wpdb->get_var($wpdb->prepare('SELECT COUNT(*) FROM %i', $sPassTableName));

        $this->set_pagination_args([
            'total_items' => $totalItems,
            'per_page'    => $perPage
        ]);

        $data = array();
        if(isset($aResults)) 
		{
			// The "Valid From" column shows date and time on two lines instead of one wide
			// "date time" string, so it needs both halves of the configured format. The
			// "Valid to" tooltip on that same cell uses the whole format.
			$sDateTimeFormat = $this->oFunctions->get_datetime_format('datetime');
			$sDateOnlyFormat = $this->oFunctions->get_datetime_format('date');
			$sTimeOnlyFormat = $this->oFunctions->get_datetime_format('time');

			// Batch the per-row statistic count, guest-pass rows, order and product lookups
			// into one query/call each instead of one per row - avoids N+1 queries on every
			// dashboard table render.
			$aParentNanoIds = wp_list_pluck($aResults, 'nano_id');
			$sParentPlaceholders = !empty($aParentNanoIds) ? implode(', ', array_fill(0, count($aParentNanoIds), '%s')) : '';

			// Guest passes belonging to this page's passes, grouped by parent nano_id -
			// this is what drives the "Guest Pass" toggle button and its slide-down rows.
			$aGuestPassesByParent = array();
			if(!empty($aParentNanoIds))
			{
				$sGuestPassRowsSQL = $wpdb->prepare(
					// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- $sParentPlaceholders is a "%s, %s, ..." scaffold, not user data; every value is bound via the array_merge() below.
					"SELECT * FROM %i WHERE parent_nano_id_fk IN ($sParentPlaceholders)",
					array_merge(array($sPassTableName), $aParentNanoIds)
				);
				// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- $sGuestPassRowsSQL is the return value of $wpdb->prepare() above.
				foreach($wpdb->get_results($sGuestPassRowsSQL) as $oGuestPassRow)
				{
					$aGuestPassesByParent[$oGuestPassRow->parent_nano_id_fk][] = $oGuestPassRow;
				}
			}

			// Nano IDs whose checkin usage needs counting - passes plus their guest
			// passes, since a guest pass tracks its own checkins against its own nano_id.
			$aNanoIds = $aParentNanoIds;
			foreach($aGuestPassesByParent as $aGuestPassGroup)
			{
				foreach($aGuestPassGroup as $oGuestPassRow)
				{
					$aNanoIds[] = $oGuestPassRow->nano_id;
				}
			}

			$aStatisticCounts = array();
			if(!empty($aNanoIds))
			{
				$sNanoIdsPlaceholders = implode(', ', array_fill(0, count($aNanoIds), '%s'));

				$sStatisticCountsSQL = $wpdb->prepare(
					// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- $sNanoIdsPlaceholders is a "%s, %s, ..." scaffold, not user data; every value is bound via the array_merge() below.
					"SELECT nano_id_fk, COUNT(*) as used_count FROM %i WHERE deleted IS NULL AND nano_id_fk IN ($sNanoIdsPlaceholders) GROUP BY nano_id_fk",
					array_merge(array($sPassStatisticTableName), $aNanoIds)
				);
				// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- $sStatisticCountsSQL is the return value of $wpdb->prepare() above.
				$aStatisticCounts = wp_list_pluck($wpdb->get_results($sStatisticCountsSQL), 'used_count', 'nano_id_fk');
			}

			$aOrderIds = wp_list_pluck($aResults, 'order_id');
			$aOrders   = array();
			if(!empty($aOrderIds))
			{
				foreach(wc_get_orders(array('id__in' => $aOrderIds, 'limit' => -1)) as $oOrderResult)
				{
					$aOrders[$oOrderResult->get_id()] = $oOrderResult;
				}
			}

			// wc_get_product() below loads a post and its meta one row at a time; priming both
			// caches up front turns a page of rows into one post query and one meta query.
			$aRowProductIds = array_filter(array_map('intval', wp_list_pluck($aResults, 'product_id')));
			if(!empty($aRowProductIds)) { _prime_post_caches(array_unique($aRowProductIds), false, true); }

			// One query for every buyer on the page rather than one per row.
			$aBuyerIds = array_filter(array_map('intval', wp_list_pluck($aResults, 'user_payer_id')));
			if(!empty($aBuyerIds)) { cache_users(array_unique($aBuyerIds)); }

            foreach (array_reverse($aResults) as $key => $oResult)
            {
				$iStatisticCount 	= isset($aStatisticCounts[$oResult->nano_id]) ? (int)$aStatisticCounts[$oResult->nano_id] : 0;
                $oOrder 			= isset($aOrders[$oResult->order_id]) ? $aOrders[$oResult->order_id] : false;
				if($oOrder == false || $oOrder == null || $oOrder == "") continue;
				$oOrderBuyerID      = $oResult->user_payer_id;
				$oOrderBuyerUser    = get_user_by('ID', $oOrderBuyerID);

				if($oResult->deleted != null)
                {
                    $oResultDeleted = gmdate($sDateTimeFormat, strtotime($oResult->deleted));
                }
                else
                {
                    $oResultDeleted = "";
                }

				$sStatus      = $this->oFunctions->get_status_pill_html($this->get_status_label($oResult), $oResultDeleted);
				$bIsCancelled = !empty($oResult->deleted);

				// A product deleted after the sale returns false here, and dereferencing that
				// took the whole dashboard down with a fatal - the one row that can no longer
				// be linked must not hide every other pass.
				$oRowProduct   = wc_get_product($oResult->product_id);
				$sProductName  = $oRowProduct ? $oRowProduct->get_name() : __('(deleted product)', 'tickets-passes-for-woocommerce');
				$sProductShort = esc_html(mb_substr($sProductName, 0, 10)) . (mb_strlen($sProductName) > 10 ? '&hellip;' : '');
				$sProductHtml  = '<a target="_blank" class="tpfw-product-link" title="' . esc_attr($sProductName) . '" href="' . esc_url(admin_url('post.php?post=' . (int) $oResult->product_id . '&action=edit')) . '">#' . (int)$oResult->product_id . ' ' . $sProductShort . '</a>';

				$aGuestPassRows = isset($aGuestPassesByParent[$oResult->nano_id]) ? $aGuestPassesByParent[$oResult->nano_id] : array();

				$aRow = $this->build_row_data($oResult, $sStatus, $bIsCancelled, $iStatisticCount, $sProductHtml, $oOrderBuyerID, $oOrderBuyerUser->data->display_name, $sDateOnlyFormat, $sTimeOnlyFormat, $sDateTimeFormat, false, count($aGuestPassRows));

				foreach($aGuestPassRows as $oGuestPassResult)
				{
					$iGuestOwnStatisticCount = isset($aStatisticCounts[$oGuestPassResult->nano_id]) ? (int)$aStatisticCounts[$oGuestPassResult->nano_id] : 0;
					$sGuestStatus            = $this->oFunctions->get_status_pill_html($this->get_status_label($oGuestPassResult), !empty($oGuestPassResult->deleted) ? gmdate($sDateTimeFormat, strtotime($oGuestPassResult->deleted)) : "");
					$bGuestIsCancelled       = !empty($oGuestPassResult->deleted);

					$aRow['guest_passes'][] = $this->build_row_data($oGuestPassResult, $sGuestStatus, $bGuestIsCancelled, $iGuestOwnStatisticCount, $sProductHtml, $oOrderBuyerID, $oOrderBuyerUser->data->display_name, $sDateOnlyFormat, $sTimeOnlyFormat, $sDateTimeFormat, true, 0);
				}

				$data[] = $aRow;
            }
        }

        $this->items = $data;
    }


	
	/**
	 * Returns a cell's value.
	 *
	 * The listed columns are pre-built HTML (links, pills, action buttons) and are escaped as
	 * they are assembled in build_row_data(); anything else is escaped here.
	 *
	 * @param array  $item        Row data.
	 * @param string $column_name Column being rendered.
	 * @return string
	 */
	function column_default($item, $column_name)
    {
        switch ($column_name) 
		{
            case 'buyer_user':
            case 'profile_image':
            case 'pass_holder_name':            
            case 'nano_id':
            case 'status':
            case 'valid':
            case 'uses':
            case 'product_id':
            case 'order_id':
            case 'created':            
            case 'actions':
                // Escaped late, at the one point every cell is echoed from: whatever the
                // column was assembled out of, only get_dashboard_allowed_html() markup
                // can reach the page.
                return wp_kses($item[$column_name], $this->oFunctions->get_dashboard_allowed_html());
            default:
                return isset($item[$column_name]) ? esc_html($item[$column_name]) : '';
        }
    }
}