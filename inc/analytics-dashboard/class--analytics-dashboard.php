<?php
defined('ABSPATH') or die('No script kiddies please!');

/**
 * Analytics screen: check-in charts and the CSV export behind them.
 *
 * Reads the three *_stats tables rather than the ticket/pass tables - the question the
 * screen answers is how many people came through the door and when, not how many were sold.
 *
 * @package Tickets_Passes_For_WooCommerce
 */
class TPFW_Analytics_Dashboard
{
	/**
	 * Where a check-in of each product type is recorded.
	 *
	 * @var array<string,array{sStatsTable:string,sRowTable:string}> Product class name => table
	 *      names without the site's prefix.
	 */
	const CHECKIN_SOURCES = array(
		'TPFW_Product_Ticket'          => array('sStatsTable' => 'tpfw_tickets_stats',          'sRowTable' => 'tpfw_tickets'),
		'TPFW_Product_Timeslot_Ticket' => array('sStatsTable' => 'tpfw_timeslot_tickets_stats', 'sRowTable' => 'tpfw_timeslot_tickets'),
		'TPFW_Product_Pass'            => array('sStatsTable' => 'tpfw_pass_stats',             'sRowTable' => 'tpfw_pass'),
	);

	/**
	 * Most products one chart or export request may cover: each product is its own query, so the page also pre-selects no more than this.
	 */
	const MAX_PRODUCTS = 100;

	protected $sPrefix;
	protected $oFunctions;
	/** @var string Hook suffix add_submenu_page() returned for this screen; admin_enqueue_scripts passes it back. */
	protected $sPageHook = '';

	/**
	 * @param string        $sPrefix       Option/handle prefix for the plugin ('tpfw').
	 * @param TPFW_Functions $oFunctions     Shared helper instance.
	 */
	public function __construct($sPrefix, $oFunctions) 
	{
		$this->sPrefix 			= $sPrefix;
		$this->oFunctions		= $oFunctions;
		$this->run();
	}


	/**
	 * Registers the Analytics screen, its assets and the three chart endpoints.
	 *
	 * @return void
	 */
	public function run()
	{

		add_action('admin_enqueue_scripts', array($this, 'enqueue_script_admin'));
		
		add_action('admin_menu', array($this, 'add_settings_page'));
		
		add_action('wp_ajax_tpfw_ajax_fetch_yearly_checkin_stats', array($this, 'ajax_fetch_yearly_checkin_stats_callback'));

		add_action('wp_ajax_tpfw_ajax_fetch_daily_checkin_stats', array($this, 'ajax_fetch_daily_checkin_stats_callback'));

		add_action('wp_ajax_tpfw_ajax_fetch_yearly_checkin_stats_csv', array($this, 'ajax_fetch_yearly_checkin_stats_csv_callback'));
	}

	/**
	 * A real calendar date between 1970 and 2100 in exact Y-m-d form. strtotime() would roll
	 * 2025-02-29 into March and read junk as 1970, and both used to chart as plausible data.
	 *
	 * @param mixed $mDate Posted value.
	 * @return string|false The date, or false.
	 */
	private function analytics_date($mDate)
	{
		if(!is_string($mDate) || !preg_match('/^(19[7-9][0-9]|20[0-9]{2}|2100)-(0[1-9]|1[0-2])-([0-2][0-9]|3[01])$/', $mDate, $aMatch)) return false;
		return checkdate((int)$aMatch[2], (int)$aMatch[3], (int)$aMatch[1]) ? $mDate : false;
	}

	/**
	 * Both ends valid per analytics_date(), and the start not after the end.
	 *
	 * @param mixed $sStartDate Posted start, Y-m-d.
	 * @param mixed $sEndDate   Posted end, Y-m-d, inclusive.
	 * @return bool
	 */
	private function analytics_date_range($sStartDate, $sEndDate)
	{
		return $this->analytics_date($sStartDate) !== false
			&& $this->analytics_date($sEndDate) !== false
			&& $sStartDate <= $sEndDate;
	}

	/**
	 * A valid range per analytics_date_range() that stays inside one calendar year: the yearly
	 * grid has one slot per month and day, so a longer range merged several years into it.
	 *
	 * @param mixed $sStartDate Posted start, Y-m-d.
	 * @param mixed $sEndDate   Posted end, Y-m-d, inclusive.
	 * @return bool
	 */
	private function analytics_year_range($sStartDate, $sEndDate)
	{
		return $this->analytics_date_range($sStartDate, $sEndDate)
			&& substr($sStartDate, 0, 4) === substr($sEndDate, 0, 4);
	}

	/**
	 * The posted product filter as distinct positive ids of ticket, timeslot or pass products,
	 * at most 100 - validated once so every chart and export queries the same set.
	 *
	 * @param mixed $mIDs Posted aProductID.
	 * @return int[]|false False when any entry is malformed or not a check-in product.
	 */
	private function analytics_product_ids($mIDs)
	{
		if(!is_array($mIDs) || !$mIDs || count($mIDs) > self::MAX_PRODUCTS) return false;
		$aIDs = array();
		foreach($mIDs as $mID)
		{
			if(!is_scalar($mID) || !preg_match('/^[1-9][0-9]*$/', (string)$mID)) return false;
			$iID = (int)$mID;
			if($iID < 1 || (string)$iID !== (string)$mID) return false;
			$aIDs[$iID] = $iID;
		}
		foreach($aIDs as $iID)
		{
			$oProduct = wc_get_product($iID);
			if(!$oProduct || !isset(self::CHECKIN_SOURCES[get_class($oProduct)])) return false;
		}
		return array_values($aIDs);
	}

	/**
	 * Email and name for one check-in row of the CSV export: the account's, or for a guest
	 * checkout (user_id 0) or a deleted account the billing details of the order it came from.
	 *
	 * @param object $oRow Row from get_checkin_rows().
	 * @return string[] array(email, name), blank when neither is known.
	 */
	private function csv_customer($oRow)
	{
		$oUser = get_user_by('ID', $oRow->user_id);
		if($oUser) return array($oUser->user_email, $oUser->first_name . ' ' . $oUser->last_name);
		$oOrder = wc_get_order($oRow->order_id);
		return $oOrder ? array($oOrder->get_billing_email(), $oOrder->get_billing_first_name() . ' ' . $oOrder->get_billing_last_name()) : array('', '');
	}

	/**
	 * The products the filter lists for one product type: every live one, scheduled ones included,
	 * and the trashed ones somebody has checked in with, whose history the charts still hold.
	 *
	 * @param string $sProductType WooCommerce product type.
	 * @return WC_Product[]
	 */
	private function filter_products($sProductType)
	{
		global $wpdb;
		// limit -1: the default is posts_per_page (10), which silently hid
		// every product past the tenth from the filter.
		$aProducts = wc_get_products(array('type' => $sProductType, 'limit' => -1, 'status' => array('publish', 'private', 'draft', 'pending', 'future')));
		$aTrashed  = wc_get_products(array('type' => $sProductType, 'limit' => -1, 'status' => 'trash'));
		if(!$aTrashed) return $aProducts;

		$aSource = self::CHECKIN_SOURCES[get_class($aTrashed[0])];
		$sIDs    = implode(',', array_map(function($oProduct) { return (int)$oProduct->get_id(); }, $aTrashed));
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- $sIDs holds integers only.
		$aUsed   = $wpdb->get_col($wpdb->prepare("SELECT DISTINCT r.product_id FROM %i r INNER JOIN %i s ON s.nano_id_fk = r.nano_id WHERE s.deleted IS NULL AND r.product_id IN ($sIDs)", $wpdb->prefix . $aSource['sRowTable'], $wpdb->prefix . $aSource['sStatsTable']));
		// Unknown which were used: better one too many in the filter than history that cannot be picked.
		if($wpdb->last_error !== '') return array_merge($aProducts, $aTrashed);
		return array_merge($aProducts, array_filter($aTrashed, function($oProduct) use ($aUsed) { return in_array((string)$oProduct->get_id(), $aUsed, true); }));
	}

	/**
	 * Adds the Analytics entry to the plugin menu.
	 *
	 * @return void
	 */
	public function add_settings_page()
	{
		$this->sPageHook = (string) add_submenu_page(
			'tpfw',
			__('Analytics', 'tickets-passes-for-woocommerce'),
			__('Analytics', 'tickets-passes-for-woocommerce'),
			'manage_woocommerce',
			'tpfw-analytics',
			array($this, 'theme_settings_page'),
		);
	}

	/**
	 * Renders the Analytics screen.
	 *
	 * @return void
	 */
	public function theme_settings_page() 
	{
		$this->page_content();
	}

	/**
	 * Includes the screen markup.
	 *
	 * @return void
	 */
	public function page_content()
	{				
		include('pages/page-content.php');		
	}


	/**
	 * Loads ApexCharts, the dashboard script and its stylesheet, and only on this screen.
	 *
	 * Month names are localised here rather than in JavaScript so they follow the site language
	 * like every other string in the plugin. The screen's own copy is printed by page-content.php
	 * and read back out of the DOM, so only the handful of strings the script has to build at
	 * runtime - month names, the export filename, the failure message - are passed through here.
	 *
	 * @param string $sHook Hook suffix of the admin page being loaded.
	 *
	 * @return void
	 */
	public function enqueue_script_admin($sHook = '')
    {
		if($sHook === '' || $sHook !== $this->sPageHook) return;

        $aParams = array
        (
			'aNonces'       => $this->oFunctions->get_ajax_nonces(array('ajax_fetch_daily_checkin_stats', 'ajax_fetch_yearly_checkin_stats', 'ajax_fetch_yearly_checkin_stats_csv')),
			// A failed fetch or export used to leave the charts blank with no explanation, which
			// reads as "no check-ins this year" rather than "the request did not come back".
			'sLoadFailed'    => __('The statistics could not be loaded. Please try again.', 'tickets-passes-for-woocommerce'),
			'Checkin'        => __('Checkin', 'tickets-passes-for-woocommerce'),
			// The All button stops at the most products the endpoints accept and says so.
			'iMaxProducts'   => self::MAX_PRODUCTS,
			/* translators: %s: the most products the charts and export can cover at once. */
			'sAllCapped'     => sprintf(__('Only the first %s products are selected: the charts and export cover at most that many at a time.', 'tickets-passes-for-woocommerce'), number_format_i18n(self::MAX_PRODUCTS)),

			'January'   => __('January', 'tickets-passes-for-woocommerce'),
			'February'  => __('February', 'tickets-passes-for-woocommerce'),
			'March'     => __('March', 'tickets-passes-for-woocommerce'),
			'April'     => __('April', 'tickets-passes-for-woocommerce'),
			'May'       => __('May', 'tickets-passes-for-woocommerce'),
			'June'      => __('June', 'tickets-passes-for-woocommerce'),
			'July'      => __('July', 'tickets-passes-for-woocommerce'),
			'August'    => __('August', 'tickets-passes-for-woocommerce'),
			'September' => __('September', 'tickets-passes-for-woocommerce'),
			'October'   => __('October', 'tickets-passes-for-woocommerce'),
			'November'  => __('November', 'tickets-passes-for-woocommerce'),
			'December'  => __('December', 'tickets-passes-for-woocommerce'),
        );

		wp_register_script($this->sPrefix.'apexcharts', plugins_url('', __FILE__).'/lib/apexcharts.min.js', array(), '6.9.0', true);
		wp_enqueue_script($this->sPrefix.'apexcharts');

		wp_register_script($this->sPrefix.'analytics-single', plugins_url('', __FILE__).'/js/analytics-single.js', array('jquery', $this->sPrefix.'apexcharts'), TPFW_VERSION, true);
		wp_enqueue_script($this->sPrefix.'analytics-single');
		wp_localize_script($this->sPrefix.'analytics-single', 'tpfwParamsAnalyticsSingle', $aParams);

		wp_enqueue_style($this->sPrefix.'analytics.module', plugins_url('', __FILE__).'/css/analytics.module.css', array(), TPFW_VERSION);
    }

	/**
	 * Exports the selected products' check-ins over a date range as CSV.
	 *
	 * One row per check-in, not per ticket: the point of the export is attendance, so a pass
	 * used twelve times is twelve lines. Requires the admin nonce and manage_woocommerce.
	 *
	 * The browser submits a form straight to this and receives the file, so a refusal is a plain
	 * wp_die() message in that tab rather than JSON nobody's script is there to read.
	 *
	 * @return void
	 */
	public function ajax_fetch_yearly_checkin_stats_csv_callback()
	{
		check_ajax_referer('tpfw_ajax_fetch_yearly_checkin_stats_csv', 'security');
		if(!$this->oFunctions->user_can_manage())
		{
			wp_die(esc_html__('Current user does not have admin privileges', 'tickets-passes-for-woocommerce'), '', array('response' => 403));
		}

		if(!isset($_POST['sStartDate']) || empty($_POST['sStartDate']) || sanitize_text_field(wp_unslash($_POST['sStartDate'] ?? '')) == "")
		{
			wp_die(esc_html__('The start date seems not to be set', 'tickets-passes-for-woocommerce'), '', array('response' => 400));
		}

		if(!isset($_POST['sEndDate']) || empty($_POST['sEndDate']) || sanitize_text_field(wp_unslash($_POST['sEndDate'] ?? '')) == "")
		{
			wp_die(esc_html__('The end date seems not to be set', 'tickets-passes-for-woocommerce'), '', array('response' => 400));
		}

		if(!isset($_POST['aProductID']) ||empty($_POST['aProductID']) || map_deep(wp_unslash($_POST['aProductID'] ?? array()), 'sanitize_text_field') == "" || !is_array(map_deep(wp_unslash($_POST['aProductID'] ?? array()), 'sanitize_text_field')))
		{
			wp_die(esc_html__('The product id seems not to be set, or not an array', 'tickets-passes-for-woocommerce'), '', array('response' => 400));
		}
		
		$sStartDate = sanitize_text_field(wp_unslash($_POST['sStartDate'] ?? ''));
		$sEndDate   = sanitize_text_field(wp_unslash($_POST['sEndDate'] ?? ''));
		$aProductID = $this->analytics_product_ids(wp_unslash($_POST['aProductID'] ?? array()));
		if(!$this->analytics_date_range($sStartDate, $sEndDate) || $aProductID === false)
			wp_die(esc_html__('Choose a valid date range and ticket or pass products.', 'tickets-passes-for-woocommerce'), '', array('response' => 400));
		$aSources = array();
		foreach($aProductID as $iProductID)
		{
			$oProduct   = wc_get_product($iProductID);
			if(empty($oProduct) || $oProduct == null || $oProduct == false) { continue; }
			$aSources[] = array(get_class($oProduct), (int)$iProductID, $oProduct->get_name());
		}
		$bHasRows = false;
		foreach($aSources as $aSource)
		{
			$aFirstRow = $this->get_checkin_rows($aSource[0], $sStartDate, $sEndDate, $aSource[1], null, 1, 0);
			if($aFirstRow === null) wp_die(esc_html__('The statistics could not be loaded. Please try again.', 'tickets-passes-for-woocommerce'), '', array('response' => 500));
			if($aFirstRow) { $bHasRows = true; break; }
		}
		if(!$bHasRows) wp_die(esc_html__('There are no check-ins in the selected range to export', 'tickets-passes-for-woocommerce'), '', array('response' => 400));
		nocache_headers();
		header('Content-Type: text/csv; charset=utf-8');
		$sFilename = sanitize_file_name(wp_unslash($_POST['sFilename'] ?? 'checkins.csv'));
		if(!preg_match('/\.csv$/i', $sFilename)) $sFilename = 'checkins.csv';
		header('Content-Disposition: attachment; filename="' . $sFilename . '"');
		while(ob_get_level() > 0) ob_end_clean();
		$fh = fopen('php://output', 'w');
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite -- UTF-8 BOM so Excel does not read the CSV as ANSI.
		fwrite($fh, "\xEF\xBB\xBF");
		fputcsv($fh, array(__('Customer ID', 'tickets-passes-for-woocommerce'), __('Customer Email', 'tickets-passes-for-woocommerce'), __('Customer Name', 'tickets-passes-for-woocommerce'), __('Product ID', 'tickets-passes-for-woocommerce'), __('Product Name', 'tickets-passes-for-woocommerce'), __('Checkin Date', 'tickets-passes-for-woocommerce')), ',', '"', '');
		foreach($aSources as $aSource)
		{
			for($iOffset = 0; ; $iOffset += 100)
			{
				$aRows = $this->get_checkin_rows($aSource[0], $sStartDate, $sEndDate, $aSource[1], null, 100, $iOffset);
				if($aRows === null)
				{
					$this->oFunctions->write_csv_error_row($fh);
					break 2;
				}
				if(!$aRows) break;
				cache_users(array_unique(array_column($aRows, 'user_id')));
				$this->oFunctions->prime_guest_orders($aRows);
				foreach($aRows as $oRow)
				{
					list($sEmail, $sName) = $this->csv_customer($oRow);
					$this->oFunctions->write_csv_row($fh, array($oRow->user_id, $sEmail, $sName, $oRow->product_id, $aSource[2], gmdate($this->oFunctions->get_datetime_format('datetime'), strtotime($oRow->created))));
				}
				if(count($aRows) < 100) break;
				$this->oFunctions->free_export_batch();
			}
		}
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- closes the php://output download stream opened above; WP_Filesystem has no stream API.
		fclose($fh);
		exit;
	}
	/**
	 * Returns one day's check-ins per product, bucketed into 24 hourly counts.
	 *
	 * Each series is coloured with the QR "Foreground Color" already chosen on that product's
	 * own edit screen, so a line matches the colour the shop manager picked for that exact
	 * product rather than a page-wide default.
	 *
	 * @return void
	 */
	public function ajax_fetch_daily_checkin_stats_callback()
	{
		$response = array();
		check_ajax_referer('tpfw_ajax_fetch_daily_checkin_stats', 'security');
		if(!$this->oFunctions->user_can_manage())
		{
			$response['sMessage'] = __('Current user does not have admin privileges', 'tickets-passes-for-woocommerce');
			wp_send_json_error($response);
		}

		if(!isset($_POST['sDateYear']) || empty($_POST['sDateYear']) || sanitize_text_field(wp_unslash($_POST['sDateYear'] ?? '')) == "")
		{
			$response['sMessage'] = __('The year date seems not to be set', 'tickets-passes-for-woocommerce');
			wp_send_json_error($response);
		}

		if(!isset($_POST['sDateMonth']) || empty($_POST['sDateMonth']) || sanitize_text_field(wp_unslash($_POST['sDateMonth'] ?? '')) == "")
		{
			$response['sMessage'] = __('The month date seems not to be set', 'tickets-passes-for-woocommerce');
			wp_send_json_error($response);
		}

		if(!isset($_POST['sDateDay']) || empty($_POST['sDateDay']) || sanitize_text_field(wp_unslash($_POST['sDateDay'] ?? '')) == "")
		{
			$response['sMessage'] = __('The day date seems not to be set', 'tickets-passes-for-woocommerce');
			wp_send_json_error($response);
		}		

		if(!isset($_POST['aProductID']) || empty($_POST['aProductID']) || map_deep(wp_unslash($_POST['aProductID'] ?? array()), 'sanitize_text_field') == "" || !is_array(map_deep(wp_unslash($_POST['aProductID'] ?? array()), 'sanitize_text_field')))
		{
			$response['sMessage'] = __('The product id seems not to be set or not an array', 'tickets-passes-for-woocommerce');
			wp_send_json_error($response);
		}
		
		$sDateYear  = sanitize_text_field(wp_unslash($_POST['sDateYear'] ?? ''));
		$sRawMonth = sanitize_text_field(wp_unslash($_POST['sDateMonth'] ?? ''));
		$sRawDay = sanitize_text_field(wp_unslash($_POST['sDateDay'] ?? ''));
		$sStartDate = preg_match('/^[0-9]{4}$/', $sDateYear) && preg_match('/^[0-9]{1,2}$/', $sRawMonth) && preg_match('/^[0-9]{1,2}$/', $sRawDay)
			? $sDateYear . '-' . str_pad($sRawMonth, 2, '0', STR_PAD_LEFT) . '-' . str_pad($sRawDay, 2, '0', STR_PAD_LEFT) : '';
		$aProductID = $this->analytics_product_ids(wp_unslash($_POST['aProductID'] ?? array()));
		if(!$this->analytics_date($sStartDate) || $aProductID === false)
			wp_send_json_error(array('sMessage' => __('Choose a valid day and ticket or pass products.', 'tickets-passes-for-woocommerce')));
		// Same per-product QR "Foreground Color" already picked on the product's own edit
		// screen (each product type keeps its own meta key), so a series matches the color
		// the shop manager chose for that exact product rather than a page-wide default.
		$aForegroundMetaKeys = array(
			'TPFW_Product_Ticket'          => '_tpfw_ticket_qr_foreground_color',
			'TPFW_Product_Timeslot_Ticket' => '_tpfw_timeslot_qr_foreground_color',
			'TPFW_Product_Pass'            => '_tpfw_pass_qr_foreground_color',
		);

		$aSeries = [];
		foreach($aProductID as $iProductkey => $iProductID)
		{
			$oProduct   = wc_get_product($iProductID);
			if(empty($oProduct) || $oProduct == null || $oProduct == false) { continue; }
			$sProductType     = get_class($oProduct);
			$aCheckingResults = $this->get_checkin_rows($sProductType, $sStartDate, $sStartDate, (int)$iProductID, null);
			// A failed read is not a day without check-ins.
			if($aCheckingResults === null)
				wp_send_json_error(array('sMessage' => __('The statistics could not be loaded. Please try again.', 'tickets-passes-for-woocommerce')));
			$aData            = array(0, 0, 0, 0, 0, 0, 0, 0, 0, 0, 0, 0, 0, 0, 0, 0, 0, 0, 0, 0, 0, 0, 0, 0,);
			if(!empty($aCheckingResults))
			{
				foreach($aCheckingResults as $iCheckingKey => $oCheckingResult)
				{
					$iHour = (int)gmdate('H', strtotime($oCheckingResult->created));
					$aData[($iHour)] = $aData[($iHour)]+1;
				}
				$sMetaKey      = $aForegroundMetaKeys[$sProductType] ?? '';
				// Untrusted: post meta reaches the chart's SVG fill. sanitize_hex_color() keeps a
				// #rgb / #rrggbb value and turns anything else into the fallback below.
				$sProductColor = $sMetaKey ? sanitize_hex_color((string)get_post_meta($oProduct->get_id(), $sMetaKey, true)) : '';
				$aSeries[] = array(
						'name'  => '(#'.$oProduct->get_id().')'.' '.$oProduct->get_name(),
						'data'  => $aData,
						'color' => !empty($sProductColor) ? $sProductColor : '#2e7d32',
				);
			}
		}

		$response['sMessage']              = __('Successfully fetched all available data', 'tickets-passes-for-woocommerce');
		$response['sFulleDate']            = gmdate($this->oFunctions->get_datetime_format('date'), strtotime($sStartDate));
		$response['aData']                 = $aSeries;
		wp_send_json_success($response);
	}
	/**
	 * Returns a year's check-ins as twelve month arrays of per-day totals.
	 *
	 * The full year is pre-filled with zeros before counting, so the chart draws a continuous
	 * line through days that had no admissions instead of skipping them.
	 *
	 * @return void
	 */
	public function ajax_fetch_yearly_checkin_stats_callback()
	{
		$response = array();
		check_ajax_referer('tpfw_ajax_fetch_yearly_checkin_stats', 'security');
		if(!$this->oFunctions->user_can_manage())
		{
			$response['sMessage'] = __('Current user does not have admin privileges', 'tickets-passes-for-woocommerce');
			wp_send_json_error($response);
		}

		if(!isset($_POST['sStartDate']) || empty($_POST['sStartDate']) || sanitize_text_field(wp_unslash($_POST['sStartDate'] ?? '')) == "")
		{
			$response['sMessage'] = __('The start date seems not to be set', 'tickets-passes-for-woocommerce');
			wp_send_json_error($response);
		}

		if(!isset($_POST['sEndDate']) || empty($_POST['sEndDate']) || sanitize_text_field(wp_unslash($_POST['sEndDate'] ?? '')) == "")
		{
			$response['sMessage'] = __('The end date seems not to be set', 'tickets-passes-for-woocommerce');
			wp_send_json_error($response);
		}

		if(!isset($_POST['aProductID']) ||empty($_POST['aProductID']) || map_deep(wp_unslash($_POST['aProductID'] ?? array()), 'sanitize_text_field') == "" || !is_array(map_deep(wp_unslash($_POST['aProductID'] ?? array()), 'sanitize_text_field')))
		{
			$response['sMessage'] = __('The product id seems not to be set, or not an array', 'tickets-passes-for-woocommerce');
			wp_send_json_error($response);
		}
		
		$sStartDate = sanitize_text_field(wp_unslash($_POST['sStartDate'] ?? ''));
		$sEndDate   = sanitize_text_field(wp_unslash($_POST['sEndDate'] ?? ''));
		$aProductID = $this->analytics_product_ids(wp_unslash($_POST['aProductID'] ?? array()));
		if(!$this->analytics_year_range($sStartDate, $sEndDate) || $aProductID === false)
			wp_send_json_error(array('sMessage' => __('Choose a valid date range and ticket or pass products.', 'tickets-passes-for-woocommerce')));
		$aData      = array([], [], [], [], [], [], [], [], [], [], [], []);

		foreach($aData as $iDataKey => $oData)
		{
			$iStartDateYear = gmdate('Y', strtotime($sStartDate));
			$iMonth         = ($iDataKey+1);
			// gmdate('t') rather than cal_days_in_month(): the latter needs ext/calendar, which
			// is not compiled in by default and is missing on plenty of shared hosts - the
			// Analytics screen fatalled outright there.
			$iMonthDays 	= (int)gmdate('t', gmmktime(0, 0, 0, $iMonth, 1, (int)$iStartDateYear));
			for ($iDayDate = 1; $iDayDate <= $iMonthDays; $iDayDate++) 
			{
				$aData[$iMonth-1][$iDayDate-1] = array(
					'x' => $iDayDate,
					'y' => 0,
				);				
			}
		}
		
		foreach($aProductID as $iProductKey => $iProductID)
		{
			$oProduct   = wc_get_product($iProductID);
			if(empty($oProduct) || $oProduct == null || $oProduct == false) { continue; }
			$sProductType     = get_class($oProduct);
			$aDayCounts = $this->get_checkin_rows($sProductType, $sStartDate, $sEndDate, (int)$iProductID, null, 0, 0, true);
			// A failed read is not a day without check-ins.
			if($aDayCounts === null)
				wp_send_json_error(array('sMessage' => __('The statistics could not be loaded. Please try again.', 'tickets-passes-for-woocommerce')));
			if(!empty($aDayCounts))
			{
				foreach($aDayCounts as $oDayCount)
				{
					$iDayTimestamp = strtotime($oDayCount->day);
					$iMonth        = (int)gmdate('m', $iDayTimestamp);
					$iDay          = (int)gmdate('d', $iDayTimestamp);
					if(isset($aData[$iMonth-1][$iDay-1]['y']))
					{
						$aData[$iMonth-1][$iDay-1]['y'] += (int)$oDayCount->checkins;
					}
				}
			}
		}

		$response['sMessage']              = __('Successfully fetched all available data', 'tickets-passes-for-woocommerce');
		$response['aData']                 = $aData;
		wp_send_json_success($response);
	}

	/**
	 * Reads check-ins of one product type in a date range.
	 *
	 * Joins the stats table back to the row table so each check-in carries the product and user
	 * it belongs to. Cancelled check-ins (deleted set) are excluded. The end date is widened by a
	 * day because the caller passes a date, not an instant, and the whole of that day counts.
	 * Guest-pass admissions are included: a guest row carries its parent pass's product_id and
	 * user_id, so it counts against the product that was sold, and this counts check-ins, not sales.
	 *
	 * This was three near-identical methods, one per product type - the only thing that ever
	 * differed is the two table names.
	 *
	 * @param string $sProductType Product class name; anything not in CHECKIN_SOURCES reads nothing.
	 * @param string $sStartDate   Range start, anything strtotime() accepts.
	 * @param string $sEndDate     Range end, inclusive.
	 * @param int    $iProductID   Restrict to this product id; 0 means all.
	 * @param int    $iUserID      Restrict to one user, or null for all.
	 * @param int    $iLimit       Maximum rows to return; 0 means no limit (and $iOffset is ignored).
	 * @param int    $iOffset      Rows to skip before $iLimit applies; negative values count as 0.
	 * @param bool   $bPerDay      Return one row per day (day, checkins) instead of each check-in;
	 *                             $iLimit and $iOffset are then ignored.
	 * @return array|null Rows of product_id, user_id, nano_id, created, nano_id_fk - or day, checkins.
	 *                    Null when the read failed, so it is not taken for "no check-ins".
	 */
	public function get_checkin_rows($sProductType, $sStartDate, $sEndDate, $iProductID = 0, $iUserID = NULL, $iLimit = 0, $iOffset = 0, $bPerDay = false)
	{
		if(!isset(self::CHECKIN_SOURCES[$sProductType])) { return array(); }

		global $wpdb;

		$aSource     = self::CHECKIN_SOURCES[$sProductType];
		$sStatsTable = $wpdb->prefix . $aSource['sStatsTable'];
		$sRowTable   = $wpdb->prefix . $aSource['sRowTable'];

		// [start 00:00:00, end + 1 day 00:00:00): the end is a date whose whole day counts, and
		// the exclusive upper bound keeps the first second of the following day out.
		$aSQLData = array(
			$sStatsTable,
			$sRowTable,
			gmdate('Y-m-d H:i:s', strtotime($sStartDate)),
			gmdate('Y-m-d H:i:s', strtotime($sEndDate) + 86400),
		);

		// Optional filters are SQL no-ops when unset, so every call runs one literal query: a
		// leading 0 switches the clause off. The product filter sits on the joined row table -
		// the old subquery re-read that same table just to collect the nano ids the join had
		// already matched. One product id, bound as %d: every caller reads one product at a
		// time, and a paged read cannot be split across several.
		$aSQLData[] = (int)$iProductID;
		$aSQLData[] = (int)$iProductID;

		// This used to be appended to a $sSQL/$aSQLData that existed nowhere in the method, so
		// passing a user id built no filter at all and quietly returned every user's check-ins.
		$aSQLData[] = ($iUserID != null && is_int($iUserID)) ? $iUserID : 0;
		$aSQLData[] = end($aSQLData);

		// The yearly chart only counts per day: grouped in SQL, a busy year is ~365 rows, not every check-in.
		if($bPerDay)
		{
			$aRows = $wpdb->get_results($wpdb->prepare('SELECT DATE(s.created) AS day, COUNT(*) AS checkins FROM %i s INNER JOIN %i r ON r.nano_id = s.nano_id_fk WHERE s.deleted IS NULL AND s.created >= %s AND s.created < %s AND ( %d = 0 OR r.product_id = %d ) AND ( %d = 0 OR r.user_id = %d ) GROUP BY DATE(s.created);', $aSQLData));
		}
		elseif($iLimit > 0)
		{
			$aSQLData[] = $iLimit;
			$aSQLData[] = max(0, $iOffset);
			$aRows = $wpdb->get_results($wpdb->prepare('SELECT r.product_id, r.user_id, r.order_id, r.nano_id, s.created, s.nano_id_fk FROM %i s INNER JOIN %i r ON r.nano_id = s.nano_id_fk WHERE s.deleted IS NULL AND s.created >= %s AND s.created < %s AND ( %d = 0 OR r.product_id = %d ) AND ( %d = 0 OR r.user_id = %d ) ORDER BY s.created ASC, s.id ASC LIMIT %d OFFSET %d;', $aSQLData));
		}
		else
		{
			$aRows = $wpdb->get_results($wpdb->prepare('SELECT r.product_id, r.user_id, r.order_id, r.nano_id, s.created, s.nano_id_fk FROM %i s INNER JOIN %i r ON r.nano_id = s.nano_id_fk WHERE s.deleted IS NULL AND s.created >= %s AND s.created < %s AND ( %d = 0 OR r.product_id = %d ) AND ( %d = 0 OR r.user_id = %d );', $aSQLData));
		}
		return is_array($aRows) && $wpdb->last_error === '' ? $aRows : null;
	}
}
