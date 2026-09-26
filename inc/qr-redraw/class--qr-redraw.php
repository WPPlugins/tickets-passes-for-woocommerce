<?php
defined('ABSPATH') or die('No script kiddies please!');

/**
 * Redraws the QR images of codes that were already issued, in background batches.
 *
 * A QR image is painted once, when the code is issued, and then never touched again - so a
 * product whose colours, caption or logo change keeps handing the old picture to everyone who
 * bought before the change. This walks that product's rows and repaints them with the settings
 * saved on the product now.
 *
 * It is opt-in and manual: nothing here runs unless a shop manager presses the button on the
 * product's QR tab. There is no fingerprinting of appearance settings, no sweep after an update
 * and no automatic run on save; the owner decides, which is also what keeps this small.
 *
 * Progress is one bookmark - the id of the last row redrawn. Rows are walked oldest first, so
 * "already done" is everything at or below the bookmark and "still waiting" is a COUNT of what
 * is above it. Nothing is written to the ticket rows themselves, so a refunded code that
 * disappears mid-run cannot leave a dangling entry behind, and a crash costs at most one batch
 * of repeated work - redrawing a code twice writes the same bytes.
 */
class TPFW_QR_Redraw
{
	const OPTION_JOBS = 'tpfw_qr_redraw_jobs';
	const HOOK_BATCH  = 'tpfw_qr_redraw_batch';
	const GROUP       = 'tpfw-qr-redraw';
	const BATCH_SIZE  = 25;

	/** @var object|null TPFW_Functions, set by register(); the writer and the capability check. */
	private static $oFunctions = null;

	/**
	 * Which rows carry a QR of this type.
	 *
	 * Passes and guest passes share one table and are told apart by parent_nano_id_fk, the same
	 * way the Pass dashboard separates them - a guest pass has a parent, a pass does not.
	 *
	 * @param string $sType One of the QR_META_PREFIXES keys.
	 * @return array{table:string,where:string}|null Null for a type that has no issued rows.
	 */
	public static function source($sType)
	{
		$aSources = array(
			'ticket'    => array('table' => 'tpfw_tickets',           'where' => ''),
			'timeslot'  => array('table' => 'tpfw_timeslot_tickets',  'where' => ''),
			'pass'      => array('table' => 'tpfw_pass',              'where' => 'parent_nano_id_fk IS NULL'),
			'guestpass' => array('table' => 'tpfw_pass',              'where' => 'parent_nano_id_fk IS NOT NULL'),
		);

		return $aSources[$sType] ?? null;
	}

	/**
	 * @param int    $iProductID
	 * @param string $sType
	 * @return string Key this product+type's job is stored under.
	 */
	public static function job_key($iProductID, $sType)
	{
		return (int) $iProductID . ':' . $sType;
	}

	/**
	 * @param int    $iProductID
	 * @param string $sType
	 * @return array|null The running job, or null when nothing is running.
	 */
	public static function get_job($iProductID, $sType)
	{
		$aJobs = get_option(self::OPTION_JOBS, array());
		if(!is_array($aJobs)) { return null; }

		$aJob = $aJobs[self::job_key($iProductID, $sType)] ?? null;
		return is_array($aJob) ? $aJob : null;
	}

	/**
	 * How many codes of this type are still waiting to be redrawn.
	 *
	 * Soft-deleted rows are skipped: a revoked or refunded code is not something anyone will
	 * scan, so repainting it would be work with no reader.
	 *
	 * @param int    $iProductID
	 * @param string $sType
	 * @param int    $iAfterID Bookmark; 0 counts everything issued.
	 * @return int
	 */
	public static function count_remaining($iProductID, $sType, $iAfterID = 0)
	{
		global $wpdb;

		$aSource = self::source($sType);
		if($aSource === null) { return 0; }

		// The table goes through %i; $sWhere is one of the two fixed strings in source() and has
		// no way to carry anything from a request.
		$sWhere = $aSource['where'] !== '' ? ' AND '.$aSource['where'] : '';

		// phpcs:disable WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.DirectQuery -- $sWhere is one of two literals in source() and reaches this from nowhere else; every value is prepared and the table goes through %i. Read once per product screen, so there is nothing to cache.
		$iRows = (int) $wpdb->get_var($wpdb->prepare(
			'SELECT COUNT(*) FROM %i WHERE product_id = %d AND id > %d AND deleted IS NULL'.$sWhere,
			$wpdb->prefix.$aSource['table'],
			(int) $iProductID,
			(int) $iAfterID
		));
		// phpcs:enable WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.DirectQuery

		return $iRows;
	}

	/**
	 * The next rows to redraw, oldest first.
	 *
	 * @param int    $iProductID
	 * @param string $sType
	 * @param int    $iAfterID Bookmark.
	 * @param int    $iLimit   Batch size.
	 * @return array<int,object> Rows with id and nano_id.
	 */
	public static function next_batch($iProductID, $sType, $iAfterID, $iLimit)
	{
		global $wpdb;

		$aSource = self::source($sType);
		if($aSource === null) { return array(); }

		$sWhere = $aSource['where'] !== '' ? ' AND '.$aSource['where'] : '';

		// phpcs:disable WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.DirectQuery -- as count_remaining() above. Ordered by id, which is what makes the bookmark mean anything.
		$aRows = $wpdb->get_results($wpdb->prepare(
			'SELECT id, nano_id FROM %i WHERE product_id = %d AND id > %d AND deleted IS NULL'.$sWhere.' ORDER BY id ASC LIMIT %d',
			$wpdb->prefix.$aSource['table'],
			(int) $iProductID,
			(int) $iAfterID,
			(int) $iLimit
		));
		// phpcs:enable WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.DirectQuery

		return is_array($aRows) ? $aRows : array();
	}

	/**
	 * Starts a run and schedules its first batch.
	 *
	 * @param int    $iProductID
	 * @param string $sType
	 * @return array|null The new job, or null when there is nothing to redraw.
	 */
	public static function start($iProductID, $sType)
	{
		if(self::source($sType) === null) { return null; }

		$iTotal = self::count_remaining($iProductID, $sType, 0);
		if($iTotal < 1) { return null; }

		$aJob = array(
			'bookmark' => 0,
			'total'    => $iTotal,
			'done'     => 0,
			'failed'   => 0,
			'started'  => (int) current_time('timestamp', 1),
		);

		global $wpdb;
		list($bRan, ) = self::$oFunctions->with_named_lock($wpdb, self::OPTION_JOBS, function() use ($iProductID, $sType, $aJob)
		{
			self::put_job($iProductID, $sType, $aJob);
		}, false);

		// A contended lock means the job was never written; scheduling a batch for it would
		// have nothing to advance.
		if(!$bRan) { return null; }

		self::schedule($iProductID, $sType);

		return $aJob;
	}

	/**
	 * Records a finished batch and decides what happens next.
	 *
	 * The bookmark moves whether or not every write succeeded. A code that cannot be written -
	 * a logo whose file is gone, a full disk - is counted and left behind; holding the bookmark
	 * back for it would mean the run retries the same failing row until someone notices.
	 *
	 * @param int    $iProductID
	 * @param string $sType
	 * @param int    $iLastID    Id of the last row in the batch.
	 * @param int    $iWritten   How many were redrawn.
	 * @param int    $iFailed    How many could not be written.
	 * @param bool   $bComplete  True when the batch came back short, i.e. the end was reached.
	 * @return array|null The job as it now stands, or null once the run is finished.
	 */
	public static function advance($iProductID, $sType, $iLastID, $iWritten, $iFailed, $bComplete)
	{
		// The read (get_job), the decision and the write (put_job/forget_job) run under one lock,
		// so a Cancel that lands between them cannot have its forget_job() overwritten by this
		// batch putting the job straight back - which is what used to bring a cancelled run back
		// or restart a finished one from an old bookmark.
		global $wpdb;
		list(, $aJob) = self::$oFunctions->with_named_lock($wpdb, self::OPTION_JOBS, function() use ($iProductID, $sType, $iLastID, $iWritten, $iFailed, $bComplete)
		{
			$aJob = self::get_job($iProductID, $sType);
			if($aJob === null) { return null; }   // cancelled while the batch was running

			$aJob['bookmark'] = max((int) $aJob['bookmark'], (int) $iLastID);
			$aJob['done']     = (int) $aJob['done'] + (int) $iWritten;
			$aJob['failed']   = (int) $aJob['failed'] + (int) $iFailed;

			if($bComplete)
			{
				self::forget_job($iProductID, $sType);
				update_post_meta((int) $iProductID, '_tpfw_'.$sType.'_qr_redrawn', (int) current_time('timestamp', 1));

				// The count of what could not be written lives on the job, and the job is about to be
				// deleted - so it has to outlive it, or a run in which every single code failed (an
				// image library missing on this host, say) is reported as a clean finish and the one
				// person who could fix it never hears.
				if((int) $aJob['failed'] > 0)
				{
					update_post_meta((int) $iProductID, '_tpfw_'.$sType.'_qr_redraw_failed', (int) $aJob['failed']);
				}
				else
				{
					delete_post_meta((int) $iProductID, '_tpfw_'.$sType.'_qr_redraw_failed');
				}

				return null;
			}

			self::put_job($iProductID, $sType, $aJob);

			return $aJob;
		}, false);

		// Only the branch above that puts the job back (still running) needs a next batch; a
		// cancelled or completed run returns null here either way.
		if($aJob !== null)
		{
			self::schedule($iProductID, $sType);
		}

		return $aJob;
	}

	/**
	 * Stops a run. Everything redrawn so far stays redrawn; the rest keep the look they had.
	 *
	 * @param int    $iProductID
	 * @param string $sType
	 * @return bool True when there was a run to stop.
	 */
	public static function cancel($iProductID, $sType)
	{
		global $wpdb;
		list(, $bCancelled) = self::$oFunctions->with_named_lock($wpdb, self::OPTION_JOBS, function() use ($iProductID, $sType)
		{
			if(self::get_job($iProductID, $sType) === null) { return false; }

			self::forget_job($iProductID, $sType);

			return true;
		}, false);

		if($bCancelled && function_exists('as_unschedule_all_actions'))
		{
			as_unschedule_all_actions(self::HOOK_BATCH, array((int) $iProductID, (string) $sType), self::GROUP);
		}

		return (bool) $bCancelled;
	}

	/**
	 * Everything the QR tab needs to draw itself, running or not.
	 *
	 * @param int    $iProductID
	 * @param string $sType
	 * @return array{running:bool,done:int,total:int,failed:int,finished:int}
	 */
	public static function status($iProductID, $sType)
	{
		$aJob = self::get_job($iProductID, $sType);

		if($aJob !== null)
		{
			return array(
				'running'  => true,
				'done'     => (int) $aJob['done'],
				'total'    => (int) $aJob['total'],
				'failed'   => (int) $aJob['failed'],
				'finished' => 0,
			);
		}

		return array(
			'running'  => false,
			'done'     => 0,
			'total'    => self::count_remaining($iProductID, $sType, 0),
			'failed'   => (int) get_post_meta((int) $iProductID, '_tpfw_'.$sType.'_qr_redraw_failed', true),
			'finished' => (int) get_post_meta((int) $iProductID, '_tpfw_'.$sType.'_qr_redrawn', true),
		);
	}

	/**
	 * Queues the next batch. Action Scheduler ships with WooCommerce, which this plugin
	 * requires, so it is always there; wp_schedule_single_event is the belt and braces for a
	 * site where it has been unhooked.
	 *
	 * @param int    $iProductID
	 * @param string $sType
	 * @return void
	 */
	public static function schedule($iProductID, $sType)
	{
		$aArgs = array((int) $iProductID, (string) $sType);

		if(function_exists('as_schedule_single_action'))
		{
			as_schedule_single_action(time(), self::HOOK_BATCH, $aArgs, self::GROUP);
			return;
		}

		wp_schedule_single_event(time(), self::HOOK_BATCH, $aArgs);
	}

	/**
	 * Redraws one batch. This is what the scheduler calls, and the only part that touches files.
	 *
	 * @param int    $iProductID
	 * @param string $sType
	 * @param object $oFunctions Anything with write_scanner_qr(); TPFW_Functions in production.
	 * @return void
	 */
	public static function run_batch($iProductID, $sType, $oFunctions)
	{
		$aJob = self::get_job($iProductID, $sType);
		if($aJob === null) { return; }   // cancelled before this batch ran

		$aRows = self::next_batch($iProductID, $sType, (int) $aJob['bookmark'], self::BATCH_SIZE);
		if(empty($aRows))
		{
			self::advance($iProductID, $sType, (int) $aJob['bookmark'], 0, 0, true);
			return;
		}

		$iWritten = 0;
		$iFailed  = 0;
		$iLastID  = (int) $aJob['bookmark'];

		foreach($aRows as $oRow)
		{
			$iLastID = (int) $oRow->id;
			if($oFunctions->write_scanner_qr((int) $iProductID, $sType, $oRow->nano_id) === false)
			{
				$iFailed++;
				continue;
			}
			$iWritten++;
		}

		self::advance($iProductID, $sType, $iLastID, $iWritten, $iFailed, count($aRows) < self::BATCH_SIZE);
	}

	/**
	 * Wires the hooks. Called from TPFW_Main, which only loads this file in wp-admin or when a
	 * run is in progress - see the note at that call site.
	 *
	 * @param object $oFunctions TPFW_Functions, for the capability check and the writer.
	 * @return void
	 */
	public static function register($oFunctions)
	{
		self::$oFunctions = $oFunctions;

		// Only bound when something is actually running: with no job there is nothing for the
		// scheduler to call, and the hook would sit on every cron request doing nothing.
		if(!empty(get_option(self::OPTION_JOBS, array())))
		{
			add_action(self::HOOK_BATCH, array(__CLASS__, 'handle_batch'), 10, 2);
		}

		if(!is_admin()) { return; }

		add_action('wp_ajax_tpfw_ajax_qr_redraw_start',  array(__CLASS__, 'ajax_start'));
		add_action('wp_ajax_tpfw_ajax_qr_redraw_cancel', array(__CLASS__, 'ajax_cancel'));
		add_action('wp_ajax_tpfw_ajax_qr_redraw_status', array(__CLASS__, 'ajax_status'));
	}

	/**
	 * The scheduler's entry point. Kept apart from run_batch() so the work can be tested
	 * without a live TPFW_Functions.
	 *
	 * @param int    $iProductID
	 * @param string $sType
	 * @return void
	 */
	public static function handle_batch($iProductID, $sType)
	{
		if(self::$oFunctions === null) { return; }

		self::run_batch((int) $iProductID, (string) $sType, self::$oFunctions);
	}

	/**
	 * Verifies one of this feature's admin-ajax calls and returns the product and type it names.
	 *
	 * @param string $sAction admin-ajax action name, without the "tpfw_" prefix.
	 * @return array{0:int,1:string}
	 */
	private static function guarded_request($sAction)
	{
		check_ajax_referer('tpfw_'.$sAction, 'security');

		if(self::$oFunctions === null || !self::$oFunctions->user_can_manage())
		{
			wp_send_json_error(array('sMessage' => __('This action is only allowed for site admins', 'tickets-passes-for-woocommerce')));
		}

		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- check_ajax_referer() above.
		$iProductID = absint($_POST['product_id'] ?? 0);
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- as above.
		$sType = sanitize_key($_POST['qr_type'] ?? '');

		if($iProductID < 1 || self::source($sType) === null)
		{
			wp_send_json_error(array('sMessage' => __('Unknown product or QR type', 'tickets-passes-for-woocommerce')));
		}

		return array($iProductID, $sType);
	}

	/**
	 * @return void Sends JSON.
	 */
	public static function ajax_start()
	{
		list($iProductID, $sType) = self::guarded_request('ajax_qr_redraw_start');

		if(self::get_job($iProductID, $sType) !== null)
		{
			wp_send_json_success(self::status($iProductID, $sType));   // already running; say so rather than starting a second
		}

		if(self::start($iProductID, $sType) === null)
		{
			wp_send_json_error(array('sMessage' => __('There are no issued codes to redraw for this product.', 'tickets-passes-for-woocommerce')));
		}

		wp_send_json_success(self::status($iProductID, $sType));
	}

	/**
	 * @return void Sends JSON.
	 */
	public static function ajax_cancel()
	{
		list($iProductID, $sType) = self::guarded_request('ajax_qr_redraw_cancel');

		self::cancel($iProductID, $sType);
		wp_send_json_success(self::status($iProductID, $sType));
	}

	/**
	 * @return void Sends JSON.
	 */
	public static function ajax_status()
	{
		list($iProductID, $sType) = self::guarded_request('ajax_qr_redraw_status');

		wp_send_json_success(self::status($iProductID, $sType));
	}

	/**
	 * @param int    $iProductID
	 * @param string $sType
	 * @param array  $aJob
	 * @return void
	 */
	private static function put_job($iProductID, $sType, $aJob)
	{
		$aJobs = get_option(self::OPTION_JOBS, array());
		if(!is_array($aJobs)) { $aJobs = array(); }

		$aJobs[self::job_key($iProductID, $sType)] = $aJob;
		update_option(self::OPTION_JOBS, $aJobs, false);
	}

	/**
	 * Drops one job, and the option itself once the last one is gone - an empty array left in
	 * wp_options is what the "is anything running?" check on every admin load would read.
	 *
	 * @param int    $iProductID
	 * @param string $sType
	 * @return void
	 */
	private static function forget_job($iProductID, $sType)
	{
		$aJobs = get_option(self::OPTION_JOBS, array());
		if(!is_array($aJobs)) { return; }

		unset($aJobs[self::job_key($iProductID, $sType)]);

		if(empty($aJobs))
		{
			delete_option(self::OPTION_JOBS);
			return;
		}

		update_option(self::OPTION_JOBS, $aJobs, false);
	}
}
