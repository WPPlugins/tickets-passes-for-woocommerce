<?php
defined('ABSPATH') or die('No script kiddies please!');
/**
 * REST API surface under the tpfw/v1 namespace.
 *
 * Serves the door scanner (check-in and history) and the calendar export for timeslot
 * tickets. See register_routes() for the trust model behind each route.
 *
 * @package Tickets_Passes_For_WooCommerce
 */
class TPFW_API
{
	protected $oFunctions;

	/**
	 * The tables one nano id namespace spans, in the order the check-in route probes them.
	 *
	 * @var array<string,string> Check-in type => table name without the site's table prefix.
	 */
	const CHECKIN_TABLES = array(
		'pass'     => 'tpfw_pass',
		'timeslot' => 'tpfw_timeslot_tickets',
		'ticket'   => 'tpfw_tickets',
	);

	/**
	 * @param TPFW_Functions $oFunctions     Shared helper instance.
	 */
	public function __construct($oFunctions) 
	{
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
		// [A-Za-z0-9]; the route's \w+ already excludes "-") with a 400, before a single query runs.
		$aNanoIDArgs = array(
			'nano_id' => array(
				'required'          => true,
				'validate_callback' => static function($sValue) { return is_string($sValue) && preg_match('/^[A-Za-z0-9_\-]{1,32}$/', $sValue) === 1; },
				'sanitize_callback' => 'sanitize_text_field',
			),
		);

		// Open, unlike the checkin and /scanner/history routes below it: the nano_id is the
		// unguessable secret (it is what the QR code and the emailed link both already expose), so
		// no login is required - a customer opening this link from their confirmation email on a
		// different device, not logged in, must still get their calendar file. Registered whatever
		// the API and scanner toggles say, since those links are already in customers' inboxes.
		register_rest_route( 'tpfw/v1', '/timeslot-ticket/ics/(?P<nano_id>\w+)', array(
			'methods'             => 'GET',
			'callback'            => array($this, 'timeslot_ticket_ics'),
			'permission_callback' => '__return_true',
			'args'                => $aNanoIDArgs,
		));

		// Either toggle needs the scanner routes: the built-in scanner page is itself a client of
		// the check-in endpoint. The API toggle is not about whether the routes exist but about
		// who may authenticate against them - get_scanner_user() turns outside callers away when
		// it is off.
		if(!$this->oFunctions->is_api_enabled() && !$this->oFunctions->is_scanner_enabled())
		{
			return;
		}

		// Check-in writes, so it is POST only. Link previewers, prefetchers and an <img> tag on
		// any page all fetch GET URLs on their own; none of them may admit a visitor. GET is still
		// registered - behind the same permission gate - so a stale client gets a 405 that names
		// POST instead of WordPress's "no route" 404.
		register_rest_route( 'tpfw/v1', '/scanner/checkin/(?P<nano_id>\w+)', array(
			array(
				'methods'             => 'POST',
				'callback'            => array($this, 'scanner_checkin'),
				'permission_callback' => array($this, 'scanner_permission'),
				'args'                => $aNanoIDArgs,
			),
			array(
				'methods'             => 'GET',
				'callback'            => array($this, 'scanner_checkin_not_allowed'),
				'permission_callback' => array($this, 'scanner_permission'),
				'args'                => $aNanoIDArgs,
			),
		  ));

		  register_rest_route( 'tpfw/v1', '/scanner/checkin/(?P<nano_id>\w+)/guest', array(
			array(
				'methods'             => 'POST',
				'callback'            => array($this, 'scanner_checkin_guest'),
				'permission_callback' => array($this, 'scanner_permission'),
				'args'                => $aNanoIDArgs,
			),
			array(
				'methods'             => 'GET',
				'callback'            => array($this, 'scanner_checkin_not_allowed'),
				'permission_callback' => array($this, 'scanner_permission'),
				'args'                => $aNanoIDArgs,
			),
		  ));

		  register_rest_route( 'tpfw/v1', '/scanner/history', array(
			'methods'             => 'GET',
			'callback'            => array($this, 'scanner_history'),
			'permission_callback' => array($this, 'scanner_permission'),
		  ));
	}



	/**
	 * GET /tpfw/v1/timeslot-ticket/ics/<nano_id> - returns the ticket as a calendar file.
	 *
	 * Writes the body directly and exits rather than returning a response, since the REST
	 * server would otherwise JSON-encode it.
	 *
	 * @param WP_REST_Request $request Carries the validated nano_id.
	 * @return WP_REST_Response|void 404 response when the ticket does not exist, 500 when it could
	 *                               not be read, otherwise exits.
	 */
	public function timeslot_ticket_ics(WP_REST_Request $request)
	{
		$sNanoID = $request->get_param('nano_id');
		$sICS    = $this->oFunctions->generate_timeslot_ticket_ics($sNanoID);
		if($sICS === null)
		{
			return new WP_REST_Response(array('sMessage' => __('Something went wrong', 'tickets-passes-for-woocommerce')), 500);
		}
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
		// body, and anything returned from here would be JSON-encoded by the REST server. Written
		// to the output stream like the dashboard CSV export: a text/calendar body is not HTML, and
		// HTML-escaping it would corrupt it.
		file_put_contents('php://output', $sICS);
		exit;
	}



	/**
	 * Permission callback for all three scanner routes.
	 *
	 * WordPress core has already authenticated the caller before this runs - a door scanner app
	 * with an Application Password over HTTP Basic, the built-in /check-in/ page with its login
	 * cookie plus the wp_rest nonce. get_scanner_user() only decides whether that user may scan,
	 * and applies the "Enable API" switch to every path but the cookie one. Core already made that
	 * user current, so the callbacks record who performed the check-in via get_current_user_id().
	 *
	 * Untrusted here: whoever core signed in, or nobody. A refusal is 401 only when nobody is
	 * signed in (rest_authorization_required_code()); a signed-in user who may not scan, or an
	 * outside caller while the API is off, is 403 - credentials will not help them.
	 *
	 * This lives here rather than at the top of each callback so the REST server rejects an
	 * unauthenticated request before the callback (and its database work) is ever reached,
	 * and so the route registration states its own access rule.
	 *
	 * History used to gate on the login cookie alone, so an external app authenticating exactly
	 * as the settings screen documents could check people in but never read back what it had
	 * scanned. One callback for all three routes is what stops that drifting again.
	 *
	 * @param WP_REST_Request $request Carries the Authorization header, when there is one.
	 * @return true|WP_Error True when the caller may check people in.
	 */
	public function scanner_permission(WP_REST_Request $request)
	{
		$oScannerUser = $this->oFunctions->get_scanner_user();

		if(!$oScannerUser)
		{
			$aSettingsOptions = $this->oFunctions->get_api_settings_options();

			// sHexColor rides along in the error data so the scanner UI paints a rejected
			// login in the same configured colour as every other refusal.
			return new WP_Error(
				'tpfw_scanner_forbidden',
				__('Access denied', 'tickets-passes-for-woocommerce'),
				array('status' => rest_authorization_required_code(), 'sMessage' => __('Access denied', 'tickets-passes-for-woocommerce'), 'sHexColor' => $aSettingsOptions['status_406'])
			);
		}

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
		$aHistory = $this->oFunctions->get_scanner_checkin_history(get_current_user_id(), 50);
		if($aHistory === null)
		{
			return new WP_REST_Response(array('sMessage' => __('Something went wrong', 'tickets-passes-for-woocommerce')), 500);
		}
		return new WP_REST_Response(array('aHistory' => $aHistory), 200);
	}




	/**
	 * Looks one nano id up in a table.
	 *
	 * @param wpdb   $wpdb    Database handle.
	 * @param string $sTable  Table name without the site's table prefix.
	 * @param string $sNanoID Validated nano id from the route.
	 * @return object|null|false The row, null when this table does not have it, false when the
	 *                           table could not be read.
	 */
	private function get_row_by_nano_id($wpdb, $sTable, $sNanoID)
	{
		$oPrepared = $wpdb->prepare(
			'SELECT * FROM %i WHERE nano_id = %s AND deleted IS NULL LIMIT 1;',
			array(
				$wpdb->prefix . $sTable,
				$sNanoID,
			)
		);

		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- $oPrepared is the return value of $wpdb->prepare() above.
		$oRow = $wpdb->get_row($oPrepared);
		return ($oRow === null && !empty($wpdb->last_error)) ? false : $oRow;
	}



	/**
	 * The answer when a scanned code could not be looked up: 500, so nobody turns a valid ticket
	 * away as unknown.
	 *
	 * Untrusted: the database's own error text, which is never part of the answer.
	 *
	 * @return WP_REST_Response
	 */
	private function read_failed_response()
	{
		$aSettingsOptions = $this->oFunctions->get_api_settings_options();
		return new WP_REST_Response(array(
			'sMessage'  => __('The check-in could not be recorded - nobody was let through, try again', 'tickets-passes-for-woocommerce'),
			'sHexColor' => $aSettingsOptions['status_406'],
		), 500);
	}



	/**
	 * Wraps whatever TPFW_Functions::checkin() returned into a response.
	 *
	 * Refusals already carry their own status (202 for something staff must read, 401 for a code
	 * that does not add up, 500 for a read or write that failed), so only the success array needs wrapping - doing it unconditionally
	 * is what used to bury a refusal inside a hardcoded 200.
	 *
	 * @param WP_REST_Response|array $mResult Return value of TPFW_Functions::checkin().
	 * @return WP_REST_Response
	 */
	private function checkin_response($mResult)
	{
		return ($mResult instanceof WP_REST_Response) ? $mResult : new WP_REST_Response($mResult, 200);
	}



	/**
	 * GET on either check-in route - refuses without touching a row.
	 *
	 * Same sMessage + sHexColor shape as every other refusal, so a scanner UI that has not been
	 * updated paints it like a rejected ticket rather than a blank.
	 *
	 * @param WP_REST_Request $request Unused.
	 * @return WP_REST_Response 405 with an Allow header.
	 */
	public function scanner_checkin_not_allowed(WP_REST_Request $request)
	{
		$aSettingsOptions = $this->oFunctions->get_api_settings_options();
		$oResponse = new WP_REST_Response(array(
			'sMessage'  => __('Check-in must be sent as POST', 'tickets-passes-for-woocommerce'),
			'sHexColor' => $aSettingsOptions['status_406'],
		), 405);
		$oResponse->header('Allow', 'POST');
		return $oResponse;
	}



	/**
	 * POST /tpfw/v1/scanner/checkin/<nano_id>/guest - checks in a guest pass.
	 *
	 * Resolves the guest pass; everything after that - the live-parent rule, validity window,
	 * max uses, cooldown and the locking that stops one QR admitting two people scanned at
	 * once - is TPFW_Functions::checkin(), the same implementation the other three types use.
	 *
	 * @param WP_REST_Request $request Carries the validated nano_id.
	 * @return WP_REST_Response
	 */
	public function scanner_checkin_guest(WP_REST_Request $request)
	{
		global $wpdb;

		$sNanoID          = $request->get_param('nano_id');
		$aSettingsOptions = $this->oFunctions->get_api_settings_options();

		$oGuestPass = $this->get_row_by_nano_id($wpdb, 'tpfw_pass', $sNanoID);
		if($oGuestPass === false) return $this->read_failed_response();
		if(!$oGuestPass || empty($oGuestPass->parent_nano_id_fk))
		{
			return new WP_REST_Response(array(
				'sMessage'  => __('Guest Pass could not be found with the given id', 'tickets-passes-for-woocommerce'),
				'sHexColor' => $aSettingsOptions['status_406'],
			), 401);
		}

		return $this->checkin_response($this->oFunctions->checkin($wpdb, 'guestpass', $oGuestPass, get_current_user_id()));
	}



	/**
	 * POST /tpfw/v1/scanner/checkin/<nano_id> - checks in a pass, timeslot ticket or ticket.
	 *
	 * One nano id namespace covers all three types, so this probes each table in turn and hands
	 * the row it finds to TPFW_Functions::checkin(), which does the locking, the validity window,
	 * max uses and the cooldown. The nano id is unique per table and validated by the route, so
	 * there is nothing to check here beyond "which table is it in".
	 *
	 * @param WP_REST_Request $request Carries the validated nano_id.
	 * @return WP_REST_Response
	 */
	public function scanner_checkin(WP_REST_Request $request)
	{
		global $wpdb;

		$sNanoID = $request->get_param('nano_id');

		foreach(self::CHECKIN_TABLES as $sType => $sTable)
		{
			$oRow = $this->get_row_by_nano_id($wpdb, $sTable, $sNanoID);
			if($oRow === false) return $this->read_failed_response();
			if(!$oRow) continue;

			// The pass table holds guest passes too, and they have their own cooldown setting -
			// scanning one at the plain route used to apply the parent product's pass cooldown.
			// checkin() makes the same switch and refuses a guest whose parent is gone.
			if($sType === 'pass' && !empty($oRow->parent_nano_id_fk)) $sType = 'guestpass';

			return $this->checkin_response($this->oFunctions->checkin($wpdb, $sType, $oRow, get_current_user_id()));
		}

		$aSettingsOptions = $this->oFunctions->get_api_settings_options();

		return new WP_REST_Response(array(
			'sMessage'  => __('Timeslot / Ticket / Pass could not be found with the given id', 'tickets-passes-for-woocommerce'),
			'sHexColor' => $aSettingsOptions['status_406'],
		), 401);
	}


}
