<?php
defined('ABSPATH') or die('No script kiddies please!');
/**
 * REST API surface under the tpfw/v1 namespace.
 *
 * Serves the door scanner (check-in and history) and the calendar export for timeslot
 * tickets. See register_routes() for the trust model behind each route.
 *
 * @package Ticket_Timeslot_Pass_Products
 */
class TPFW_API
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
		$this->oFunctions 		= $oFunctions;
		$this->load_public_dependencies();
	}

	/**
	 * Defers route registration to rest_api_init.
	 *
	 * @return void
	 */
	private function load_public_dependencies()
	{
		add_action('rest_api_init', array($this, 'register_routes'));
	}

	

	/**
	 * Registers the tpfw/v1 namespace.
	 *
	 * The .ics route is deliberately open (permission_callback returns true) because the nano
	 * id in the URL is itself the secret: the QR code and the confirmation email already hand
	 * it to whoever is meant to have it. Everything that writes - both check-in routes - and
	 * /scanner/history, which exposes other people's scans, gate on a permission callback.
	 *
	 * @return void
	 */
	public function register_routes()
	{
		// The route regex alone accepts any length of \w, so a multi-kilobyte "nano id" reached
		// the database on every request. Declaring it as an arg lets the REST layer reject
		// anything that is not shaped like a real nano id (generateNanoId() emits 21 chars from
		// [A-Za-z0-9_-]) with a 400, before a single query runs.
		$aNanoIDArgs = array(
			'nano_id' => array(
				'required'          => true,
				'validate_callback' => static function($sValue) { return is_string($sValue) && preg_match('/^[A-Za-z0-9_\-]{1,32}$/', $sValue) === 1; },
				'sanitize_callback' => 'sanitize_text_field',
			),
		);

		register_rest_route( 'tpfw/v1', '/scanner/checkin/(?P<nano_id>\w+)', array(
			'methods'             => 'GET',
			'callback'            => array($this, 'scanner_checkin'),
			'permission_callback' => array($this, 'scanner_checkin_permission'),
			'args'                => $aNanoIDArgs,
		  ));

		  register_rest_route( 'tpfw/v1', '/scanner/checkin/(?P<nano_id>\w+)/guest', array(
			'methods'             => 'GET',
			'callback'            => array($this, 'scanner_checkin_guest'),
			'permission_callback' => array($this, 'scanner_checkin_permission'),
			'args'                => $aNanoIDArgs,
		  ));

		  register_rest_route( 'tpfw/v1', '/scanner/history', array(
			'methods'             => 'GET',
			'callback'            => array($this, 'scanner_history'),
			'permission_callback' => array($this, 'scanner_history_permission'),
		  ));

		  // Same trust model as the checkin routes above: the nano_id is the unguessable
		  // secret (it is what the QR code and the emailed link both already expose), so no
		  // login is required - a customer opening this link from their confirmation email on
		  // a different device, not logged in, must still get their calendar file.
		  register_rest_route( 'tpfw/v1', '/timeslot-ticket/ics/(?P<nano_id>\w+)', array(
			'methods'             => 'GET',
			'callback'            => array($this, 'timeslot_ticket_ics'),
			'permission_callback' => '__return_true',
			'args'                => $aNanoIDArgs,
		  ));
	}



	/**
	 * GET /tpfw/v1/timeslot-ticket/ics/<nano_id> - returns the ticket as a calendar file.
	 *
	 * Writes the body directly and exits rather than returning a response, since the REST
	 * server would otherwise JSON-encode it.
	 *
	 * @param WP_REST_Request $request Carries the validated nano_id.
	 * @return WP_REST_Response|void 404 response when the ticket does not exist, otherwise exits.
	 */
	public function timeslot_ticket_ics(WP_REST_Request $request)
	{
		$sNanoID = $request->get_param('nano_id');
		$sICS    = $this->oFunctions->generate_timeslot_ticket_ics($sNanoID);
		if($sICS === false)
		{
			return new WP_REST_Response(array('sMessage' => __('Timeslot ticket could not be found', 'tickets-passes-for-woocommerce')), 404);
		}

		// A calendar file is per-ticket and lives behind an unguessable id - it must never be
		// held by a proxy or a page cache and handed to the next visitor asking for a .ics.
		nocache_headers();
		header('Content-Type: text/calendar; charset=utf-8');
		header('Content-Disposition: attachment; filename="'.sanitize_file_name($sNanoID).'.ics"');
		header('Content-Length: '.strlen($sICS));

		// Raw output + exit rather than a WP_REST_Response: the response has to be a bare .ics
		// body, and anything returned from here would be JSON-encoded by the REST server.
		echo $sICS; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- text/calendar body assembled by generate_timeslot_ticket_ics(), not HTML; escaping would corrupt it.
		exit;
	}



	/**
	 * Permission callback for /scanner/history: a logged in user holding the scanner role
	 * or manage_woocommerce.
	 *
	 * @return bool
	 */
	public function scanner_history_permission()
	{
		return is_user_logged_in() && $this->oFunctions->user_can_scan(wp_get_current_user());
	}



	/**
	 * Permission callback for both check-in routes.
	 *
	 * A door scanner authenticates with Basic Auth, the built-in /check-in/ page with its
	 * login cookie plus the wp_rest nonce; get_basic_auth_user() resolves either into a user
	 * that holds the scanner role. The resolved user is promoted to the current user so the
	 * callbacks can record who performed the check-in via get_current_user_id() - a Basic Auth
	 * request has no current user of its own.
	 *
	 * This lives here rather than at the top of each callback so the REST server rejects an
	 * unauthenticated request before the callback (and its database work) is ever reached,
	 * and so the route registration states its own access rule.
	 *
	 * @param WP_REST_Request $request Carries the Authorization header, when there is one.
	 * @return true|WP_Error True when the caller may check people in.
	 */
	public function scanner_checkin_permission(WP_REST_Request $request)
	{
		$oScannerUser = $this->oFunctions->get_basic_auth_user($request->get_header('authorization'));

		if(!$oScannerUser)
		{
			$aSettingsOptions = $this->oFunctions->get_api_settings_options();

			// sHexColor rides along in the error data so the scanner UI paints a rejected
			// login in the same configured colour as every other refusal.
			return new WP_Error(
				'tpfw_scanner_forbidden',
				__('Access denied', 'tickets-passes-for-woocommerce'),
				array('status' => 401, 'sMessage' => __('Access denied', 'tickets-passes-for-woocommerce'), 'sHexColor' => $aSettingsOptions['status_406'])
			);
		}

		wp_set_current_user($oScannerUser->ID);

		return true;
	}



	/**
	 * GET /tpfw/v1/scanner/history - the 50 most recent check-ins performed by this scanner.
	 *
	 * @param WP_REST_Request $request Unused.
	 * @return WP_REST_Response
	 */
	public function scanner_history(WP_REST_Request $request)
	{
		$aData = array(
			'aHistory' => $this->oFunctions->get_scanner_checkin_history(get_current_user_id(), 50),
		);
		return new WP_REST_Response($aData, 200);
	}




	/**
	 * GET /tpfw/v1/scanner/checkin/<nano_id>/guest - checks in a guest pass.
	 *
	 * Resolves the guest pass and its parent, and rejects anything outside the pass's
	 * validity window. The scanner is already authenticated by
	 * scanner_checkin_permission(), which is also what makes get_current_user_id() the
	 * scanner rather than nobody. The actual
	 * read-check-insert runs under a per-nano_id lock so two simultaneous scans of the same
	 * QR cannot both be admitted.
	 *
	 * @param WP_REST_Request $request Carries the validated nano_id.
	 * @return WP_REST_Response
	 */
	public function scanner_checkin_guest(WP_REST_Request $request)
	{
		$aSettingsOptions = $this->oFunctions->get_api_settings_options();
		$iUserID          = get_current_user_id();

		$aParameters            = $request->get_params();
		if(!isset($aParameters) || empty($aParameters) || $aParameters == "")
		{			
			$aData = array(
				'sMessage' => __('Request Parameters not set', 'tickets-passes-for-woocommerce'),
				'sHexColor'    => $aSettingsOptions['status_406'],            
			);
			$response = new WP_REST_Response($aData, 406);        
			return $response;
		}

		$sNanoID     = $aParameters['nano_id'];
		if(empty($sNanoID) || $sNanoID == null || $sNanoID == false)
		{			
			$aData = array(
				'sMessage' => __('Guest Pass id seems to be missing from the request', 'tickets-passes-for-woocommerce'),            
				'sHexColor'    => $aSettingsOptions['status_406'],            
			);
			$response = new WP_REST_Response($aData, 401);        
			return $response;
		}

		
		global $wpdb;
		$oGuestPassPrepared = $wpdb->prepare(
			'SELECT * FROM %i WHERE nano_id = %s and deleted IS NULL AND parent_nano_id_fk IS NOT NULL LIMIT 1;',
			array(
				$wpdb->prefix . 'tpfw_pass',
				$sNanoID,
			)
			);
		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- $oGuestPassPrepared is the return value of $wpdb->prepare() above.
		$aGuestPassResult  = $wpdb->get_results($oGuestPassPrepared);   

		if(empty($aGuestPassResult))
		{
			$aData = array(
				'sMessage' => __('Guest Pass could not be found with the given id', 'tickets-passes-for-woocommerce'),            
				'sHexColor'    => $aSettingsOptions['status_406'],            
			);
			$response = new WP_REST_Response($aData, 401);        
			return $response;
		}
		$oGuestPassResult = $aGuestPassResult[0];

		
		$oParentPassPrepared = $wpdb->prepare(
			'SELECT * FROM %i WHERE nano_id = %s and deleted IS NULL AND parent_nano_id_fk IS NULL LIMIT 1;',
			array(
				$wpdb->prefix . 'tpfw_pass',
				$oGuestPassResult->parent_nano_id_fk,
			)
			);
		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- $oParentPassPrepared is the return value of $wpdb->prepare() above.
		$aParentPassResult  = $wpdb->get_results($oParentPassPrepared);   

		if(empty($aParentPassResult))
		{
			$aData = array(
				'sMessage' => __('Parent Pass could not be found with the given id', 'tickets-passes-for-woocommerce'),            
				'sHexColor'    => $aSettingsOptions['status_406'],            
			);
			$response = new WP_REST_Response($aData, 401);        
			return $response;
		}
		$oParentPassResult = $aParentPassResult[0];
		
		if(strtotime($oGuestPassResult->valid_from) > current_time('timestamp') || current_time('timestamp') > strtotime($oGuestPassResult->valid_to))
		{		
			$aData = array(
				'sMessage' => __('The Guest Pass is no longer valid. The pass is valid from', 'tickets-passes-for-woocommerce') . ': ' . $oGuestPassResult->valid_from . ' -> ' . $oGuestPassResult->valid_to,
				'sHexColor'    => $aSettingsOptions['status_202'],
			);
			$response = new WP_REST_Response($aData, 202);        
			return $response;
		}

		// Guest passes are the fourth copy of the same read-check-insert the three
		// TPFW_Functions::checkin_*() methods do, so they need the same per-nano_id lock -
		// otherwise one guest pass still admits two people scanned at once.
		$oSelf = $this;
		return $this->oFunctions->with_checkin_lock($wpdb, $sNanoID, function() use ($oSelf, $wpdb, $sNanoID, $iUserID, $oGuestPassResult, $aSettingsOptions) {
			return $oSelf->scanner_checkin_guest_locked($wpdb, $sNanoID, $iUserID, $oGuestPassResult, $aSettingsOptions);
		});
	}


	/**
	 * Guest pass check-in body, executed while holding the per-nano_id lock.
	 *
	 * Public only because it is invoked from a closure passed to with_checkin_lock(); it is
	 * not part of the class's intended surface. Enforces the cooldown and max-uses limits
	 * before recording the usage row.
	 *
	 * @param wpdb   $wpdb             WordPress database handle.
	 * @param string $sNanoID          Guest pass nano id.
	 * @param int    $iUserID          Scanner user recording the check-in.
	 * @param object $oGuestPassResult Guest pass row.
	 * @param array  $aSettingsOptions API colour settings, keyed by status code.
	 * @return WP_REST_Response
	 */
	public function scanner_checkin_guest_locked($wpdb, $sNanoID, $iUserID, $oGuestPassResult, $aSettingsOptions)
	{
		$aGuestPassStatsPrepared = $wpdb->prepare(
			'SELECT * FROM %i WHERE nano_id_fk = %s AND deleted IS NULL ORDER BY id DESC;',
			array(
				$wpdb->prefix . 'tpfw_pass_stats',
				$sNanoID,
			)
		);
		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- $aGuestPassStatsPrepared is the return value of $wpdb->prepare() above.
		$aGuestPassStatsResult = $wpdb->get_results($aGuestPassStatsPrepared);

		// iCooldownOver reported the time of the last check-in instead of when the cooldown
		// actually expires, so the scanner showed a moment that had already passed.
		$_guestpass_cooldown_sec = (int)get_post_meta($oGuestPassResult->product_id, '_tpfw_guestpass_cooldown_sec', true);
		if(!empty($aGuestPassStatsResult) && $_guestpass_cooldown_sec > 0)
		{
			$iCooldownOver = strtotime($aGuestPassStatsResult[0]->created) + $_guestpass_cooldown_sec;
			if($iCooldownOver > current_time('timestamp'))
			{
				$sDateTimeFormat = $this->oFunctions->get_datetime_format('datetime');
				$aData = array(
					'iCooldown'     => $_guestpass_cooldown_sec,
					'iCooldownOver' => gmdate($sDateTimeFormat, $iCooldownOver),
					'sMessage'      => __('Guest Pass currently on cooldown, after being used', 'tickets-passes-for-woocommerce'),
					'sHexColor'     => $aSettingsOptions['status_202'],
				);
				$response = new WP_REST_Response($aData, 401);
				return $response;
			}
		}

		if(!empty($aGuestPassStatsResult) && count($aGuestPassStatsResult) != 0 && count($aGuestPassStatsResult) >= (int)$oGuestPassResult->max_uses)
		{			
			$aData = array(								
				'sMessage' => __('Pass already reached the maximum uses', 'tickets-passes-for-woocommerce') . ' ' . '('.$oGuestPassResult->max_uses.')',            
				'sHexColor'    => $aSettingsOptions['status_202'],
			);
			$response = new WP_REST_Response($aData, 202);        
			return $response;
		}

		$aAddGuestPassUsagePrepared = $wpdb->prepare(
			'INSERT INTO %i (nano_id_fk, user_id, created, updated)
			VALUES (%s, %d, %s, %s);',
			array(
				$wpdb->prefix . 'tpfw_pass_stats',             
				$sNanoID,
				$iUserID,
				current_time('mysql'),
				current_time('mysql'),                
			)            
		);

		// insert_id still holds the id of an earlier successful insert in the same request,
		// so it is not a reliable failure signal - query() returning false is.
		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- $aAddGuestPassUsagePrepared is the return value of $wpdb->prepare() above.
		if($wpdb->query($aAddGuestPassUsagePrepared) === false)
		{
			$aData = array(
				'sMessage' => __('Unable to correctly adjust the guest pass usage', 'tickets-passes-for-woocommerce'),
				'sHexColor'    => $aSettingsOptions['status_406'],
			);
			$response = new WP_REST_Response($aData, 401);
			return $response;
		}

		// This used to "return $aData = array(...)" and leave the WP_REST_Response below
		// unreachable, so the success case never carried an explicit 200.
		$aData = array(
			'sMessage'      => __('Guest Pass Valid and checked in', 'tickets-passes-for-woocommerce'),
			'sPhotoURL'     => $this->oFunctions->get_profile_photo_url($oGuestPassResult->nano_id, $oGuestPassResult->profile_image_type),
			'sHexColor'     => $aSettingsOptions['status_200'],
		);
		return new WP_REST_Response($aData, 200);
	}




	/**
	 * GET /tpfw/v1/scanner/checkin/<nano_id> - checks in a pass, timeslot ticket or ticket.
	 *
	 * One nano id namespace covers all three types, so this probes each table in turn and
	 * hands off to the matching TPFW_Functions::checkin_*() method, which does its own
	 * locking, cooldown and max-uses enforcement.
	 *
	 * Each lookup insists on exactly one row: a duplicate nano id is treated as an error
	 * rather than guessed at (the UNIQUE index added in TPFW_DB_Installer makes that
	 * unreachable on a healthy install).
	 *
	 * @param WP_REST_Request $request Carries the validated nano_id.
	 * @return WP_REST_Response
	 */
	public function scanner_checkin(WP_REST_Request $request)
	{
		$aSettingsOptions = $this->oFunctions->get_api_settings_options();
		$iUserID          = get_current_user_id();

		$aParameters            = $request->get_params();
		if(!isset($aParameters) || empty($aParameters) || $aParameters == "")
		{			
			$aData = array(
				'sMessage' => __('Request Parameters not set', 'tickets-passes-for-woocommerce'),
				'sHexColor'    => $aSettingsOptions['status_406'],            
			);
			$response = new WP_REST_Response($aData, 406);        
			return $response;
		}

		$sNanoID     = $aParameters['nano_id'];
		if(empty($sNanoID) || $sNanoID == null || $sNanoID == false)
		{			
			$aData = array(
				'sMessage' => __('Ticket/Pass id seems to be missing from the request', 'tickets-passes-for-woocommerce'),
				'sHexColor'    => $aSettingsOptions['status_406'],            
			);
			$response = new WP_REST_Response($aData, 401);        
			return $response;
		}

		global $wpdb;
		$oPassPrepared = $wpdb->prepare(
			'SELECT * FROM %i WHERE nano_id = %s and deleted IS NULL;',
			array(
				$wpdb->prefix . 'tpfw_pass',
				$sNanoID,
			)
			);
		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- $oPassPrepared is the return value of $wpdb->prepare() above.
		$aPassResult  = $wpdb->get_results($oPassPrepared);    
		if(is_array($aPassResult) && count($aPassResult) == 1)
		{
			$oPassResult  = $aPassResult[0];
			$aData          	= $this->oFunctions->checkin_pass($wpdb, $oPassResult, $iUserID);
			// checkin_pass() already returns a WP_REST_Response with the real status
			// (401/202) on failure, and only a plain array on success - re-wrapping it here
			// unconditionally would bury that status inside a hardcoded-200 response.
			if($aData instanceof WP_REST_Response) return $aData;
			$response = new WP_REST_Response($aData, 200);
			return $response;
		}



		$oTimeslotTicketPrepared = $wpdb->prepare(
			'SELECT * FROM %i WHERE nano_id = %s and deleted IS NULL;',
			array(
				$wpdb->prefix . 'tpfw_timeslot_tickets',
				$sNanoID,
			)
			);
		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- $oTimeslotTicketPrepared is the return value of $wpdb->prepare() above.
		$aTimeslotTicketResult   = $wpdb->get_results($oTimeslotTicketPrepared);   
		
		if(is_array($aTimeslotTicketResult) && count($aTimeslotTicketResult) == 1)
		{
			$oTimeslotTicketResult  = $aTimeslotTicketResult[0];
			$aData          		= $this->oFunctions->checkin_timeslot_ticket($wpdb, $oTimeslotTicketResult, $iUserID);
			// See the pass branch above - checkin_timeslot_ticket() returns its own
			// WP_REST_Response with the real status on failure.
			if($aData instanceof WP_REST_Response) return $aData;
			$response 				= new WP_REST_Response($aData, 200);
			return $response;
		}

		

		$oTicketPrepared = $wpdb->prepare(
			'SELECT * FROM %i WHERE nano_id = %s and deleted IS NULL;',
			array(
				$wpdb->prefix . 'tpfw_tickets',
				$sNanoID,
			)
			);
		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- $oTicketPrepared is the return value of $wpdb->prepare() above.
		$aTicketResult   = $wpdb->get_results($oTicketPrepared);   
		
		if(is_array($aTicketResult) && count($aTicketResult) == 1)
		{
			$oTicketResult  = $aTicketResult[0];
			$aData          		= $this->oFunctions->checkin_ticket($wpdb, $oTicketResult, $iUserID);
			// See the pass branch above - checkin_ticket() returns its own
			// WP_REST_Response with the real status on failure.
			if($aData instanceof WP_REST_Response) return $aData;
			$response 				= new WP_REST_Response($aData, 200);
			return $response;
		}




	
		$aData = array(
			'sMessage' => __('Timeslot / Ticket / Pass could not be found with the given id', 'tickets-passes-for-woocommerce'),
			'sHexColor'    => $aSettingsOptions['status_406'],
		);
		$response = new WP_REST_Response($aData, 401);        
		return $response;		
	}



	
}