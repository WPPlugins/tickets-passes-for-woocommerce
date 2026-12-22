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
	/** Seconds without progress before a run counts as stalled; also what Action Scheduler gives a batch. */
	const STALLED_AFTER = 300;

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
		$aJobs = self::read_jobs();

		$aJob = $aJobs[self::job_key($iProductID, $sType)] ?? null;
		return is_array($aJob) ? $aJob : null;
	}

	/**
	 * The jobs as stored now. A batch runner lives for many seconds; the copy get_option() cached
	 * at its start may miss a job another request started or cancelled since, and writing that
	 * copy back would undo it. So the cached copy is dropped before every read.
	 *
	 * @return array
	 */
	private static function read_jobs()
	{
		wp_cache_delete(self::OPTION_JOBS, 'options');
		$aNotOptions = wp_cache_get('notoptions', 'options');
		if(is_array($aNotOptions) && isset($aNotOptions[self::OPTION_JOBS]))
		{
			unset($aNotOptions[self::OPTION_JOBS]);
			wp_cache_set('notoptions', $aNotOptions, 'options');
		}
		$aJobs = get_option(self::OPTION_JOBS, array());
		return is_array($aJobs) ? $aJobs : array();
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
	 * @return int|null The count; null when the read failed, so it is not taken for "none left".
	 */
	public static function count_remaining($iProductID, $sType, $iAfterID = 0)
	{
		global $wpdb;

		$aSource = self::source($sType);
		if($aSource === null) { return 0; }

		// One literal query per filter in source(), so no SQL text is assembled at run time; the
		// table goes through %i and the ids through %d. An unknown filter queries nothing.
		$sTable = $wpdb->prefix.$aSource['table'];
		if($aSource['where'] === 'parent_nano_id_fk IS NULL')
			$sSQL = $wpdb->prepare('SELECT COUNT(*) FROM %i WHERE product_id = %d AND id > %d AND deleted IS NULL AND parent_nano_id_fk IS NULL', $sTable, (int) $iProductID, (int) $iAfterID);
		elseif($aSource['where'] === 'parent_nano_id_fk IS NOT NULL')
			$sSQL = $wpdb->prepare('SELECT COUNT(*) FROM %i WHERE product_id = %d AND id > %d AND deleted IS NULL AND parent_nano_id_fk IS NOT NULL', $sTable, (int) $iProductID, (int) $iAfterID);
		elseif($aSource['where'] === '')
			$sSQL = $wpdb->prepare('SELECT COUNT(*) FROM %i WHERE product_id = %d AND id > %d AND deleted IS NULL', $sTable, (int) $iProductID, (int) $iAfterID);
		else
			return null;

		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.DirectQuery -- $sSQL is a prepare() result above. Read once per product screen, so there is nothing to cache.
		$mRows = $wpdb->get_var($sSQL);

		// Untrusted: our own database. A failed COUNT comes back null and used to read as 0, so
		// Start said there was nothing to redraw; it is reported as a failure instead.
		if($mRows === null || $wpdb->last_error !== '') { return null; }

		return (int) $mRows;
	}

	/**
	 * The next rows to redraw, oldest first.
	 *
	 * @param int    $iProductID
	 * @param string $sType
	 * @param int    $iAfterID Bookmark.
	 * @param int    $iLimit   Batch size.
	 * @return array<int,object>|null Rows with id and nano_id; null when the read failed.
	 */
	public static function next_batch($iProductID, $sType, $iAfterID, $iLimit)
	{
		global $wpdb;

		$aSource = self::source($sType);
		if($aSource === null) { return array(); }

		// As count_remaining(): one literal query per filter. Ordered by id, which is what makes
		// the bookmark mean anything.
		$sTable = $wpdb->prefix.$aSource['table'];
		if($aSource['where'] === 'parent_nano_id_fk IS NULL')
			$sSQL = $wpdb->prepare('SELECT id, nano_id FROM %i WHERE product_id = %d AND id > %d AND deleted IS NULL AND parent_nano_id_fk IS NULL ORDER BY id ASC LIMIT %d', $sTable, (int) $iProductID, (int) $iAfterID, (int) $iLimit);
		elseif($aSource['where'] === 'parent_nano_id_fk IS NOT NULL')
			$sSQL = $wpdb->prepare('SELECT id, nano_id FROM %i WHERE product_id = %d AND id > %d AND deleted IS NULL AND parent_nano_id_fk IS NOT NULL ORDER BY id ASC LIMIT %d', $sTable, (int) $iProductID, (int) $iAfterID, (int) $iLimit);
		elseif($aSource['where'] === '')
			$sSQL = $wpdb->prepare('SELECT id, nano_id FROM %i WHERE product_id = %d AND id > %d AND deleted IS NULL ORDER BY id ASC LIMIT %d', $sTable, (int) $iProductID, (int) $iAfterID, (int) $iLimit);
		else
			return null;

		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.DirectQuery -- $sSQL is a prepare() result above.
		$aRows = $wpdb->get_results($sSQL);

		// A failed read is not the end of the rows; told apart, or run_batch() would finish the run.
		if(!is_array($aRows) || $wpdb->last_error !== '') { return null; }

		return $aRows;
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
			// Names this run, so a batch of a cancelled run still going cannot advance the next one.
			'run'      => bin2hex(random_bytes(8)),
		);

		global $wpdb;
		list($bRan, $bStarted) = self::$oFunctions->with_named_lock($wpdb, self::OPTION_JOBS, function() use ($iProductID, $sType, $aJob)
		{
			// Two Start clicks can both pass ajax_start()'s get_job() check; the second must not
			// reset the first run's bookmark or queue a second chain of batches beside it.
			if(self::get_job($iProductID, $sType) !== null) { return false; }

			self::put_job($iProductID, $sType, $aJob);

			// Queued under the lock, so a Cancel cannot run between the write and the queueing
			// and leave this batch behind it. A job no scheduler accepted would show as running
			// with nothing to advance it, and Start would only report that run, so it goes again.
			if(!self::schedule($iProductID, $sType))
			{
				self::forget_job($iProductID, $sType);
				return false;
			}

			return true;
		}, false);

		// A contended lock means the job was never written, and nothing was queued for it.
		if(!$bRan || !$bStarted) { return null; }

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
	 * @param string|null $sRun  The run the batch read; null skips the check.
	 * @return array|null The job as it now stands, or null once the run is finished.
	 */
	public static function advance($iProductID, $sType, $iLastID, $iWritten, $iFailed, $bComplete, $sRun = null)
	{
		// The read (get_job), the decision and the write (put_job/forget_job) run under one lock,
		// so a Cancel that lands between them cannot have its forget_job() overwritten by this
		// batch putting the job straight back - which is what used to bring a cancelled run back
		// or restart a finished one from an old bookmark.
		global $wpdb;
		list($bRan, $aJob) = self::$oFunctions->with_named_lock($wpdb, self::OPTION_JOBS, function() use ($iProductID, $sType, $iLastID, $iWritten, $iFailed, $bComplete, $sRun)
		{
			$aJob = self::get_job($iProductID, $sType);
			if($aJob === null) { return null; }   // cancelled while the batch was running
			// Cancelled and started again while it ran: the new run has its own batch queued, and
			// this one's bookmark and counts belong to the old run.
			if($sRun !== null && (string) ($aJob['run'] ?? '') !== $sRun) { return null; }

			$aJob['bookmark'] = max((int) $aJob['bookmark'], (int) $iLastID);
			$aJob['done']     = (int) $aJob['done'] + (int) $iWritten;
			$aJob['failed']   = (int) $aJob['failed'] + (int) $iFailed;
			$aJob['touched']  = (int) current_time('timestamp', 1);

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

			// Queued under the lock, as in start(): queued after it, a Cancel and a new Start in
			// between left this batch running beside the new run's own. Unqueued, the run stops
			// here, as start() does, so Start can begin it again.
			if(!self::schedule($iProductID, $sType))
			{
				self::forget_job($iProductID, $sType);
				return null;
			}

			return $aJob;
		}, false);

		// A contended lock recorded nothing: the bookmark did not move, so queue the same batch again.
		// Redrawing a code twice is harmless. Its result is not acted on: the job cannot be cleared
		// without the lock, and a busy lock and a refusing scheduler at once leave a run Cancel clears.
		if(!$bRan)
		{
			self::schedule($iProductID, $sType);
			return null;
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

			// Unqueued under the lock: done after it, a Start landing in between had its first
			// batch removed here and showed a run that nothing would ever advance.
			if(function_exists('as_unschedule_all_actions'))
			{
				as_unschedule_all_actions(self::HOOK_BATCH, array((int) $iProductID, (string) $sType), self::GROUP);
			}

			return true;
		}, false);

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
			'total'    => (int) self::count_remaining($iProductID, $sType, 0),
			'failed'   => (int) get_post_meta((int) $iProductID, '_tpfw_'.$sType.'_qr_redraw_failed', true),
			'finished' => (int) get_post_meta((int) $iProductID, '_tpfw_'.$sType.'_qr_redrawn', true),
		);
	}

	/**
	 * Queues the next batch. Action Scheduler ships with WooCommerce, which this plugin
	 * requires, so it is always there; wp_schedule_single_event is the belt and braces for a
	 * site where it has been unhooked or cannot store the action.
	 *
	 * @param int    $iProductID
	 * @param string $sType
	 * @return bool Whether either scheduler holds the batch.
	 */
	public static function schedule($iProductID, $sType)
	{
		$aArgs = array((int) $iProductID, (string) $sType);

		// Action Scheduler answers 0 when it could not store the action.
		if(function_exists('as_schedule_single_action') && (int) as_schedule_single_action(time(), self::HOOK_BATCH, $aArgs, self::GROUP) > 0)
		{
			return true;
		}

		// WP-Cron also refuses an identical event already queued; that one is the batch.
		return wp_schedule_single_event(time(), self::HOOK_BATCH, $aArgs) === true || wp_next_scheduled(self::HOOK_BATCH, $aArgs) !== false;
	}

	/**
	 * Queues the next batch of a run whose last one died (a fatal error, a killed process) before
	 * it could queue it. Without this the run stopped for good, and Start only reported it.
	 *
	 * Untrusted: nothing new; ajax_status() has checked the nonce, the capability and both arguments.
	 * Double work: a batch pending or running in Action Scheduler, or waiting in WP-Cron, is left
	 * alone. One running from WP-Cron is listed nowhere, so the run must also have made no progress
	 * for STALLED_AFTER seconds, which keeps the poll to one attempt per that time as well.
	 *
	 * @param int    $iProductID
	 * @param string $sType
	 * @return void
	 */
	public static function resume_stalled($iProductID, $sType)
	{
		$fnStalled = function() use ($iProductID, $sType)
		{
			$aJob = self::get_job($iProductID, $sType);
			return $aJob !== null && (int) current_time('timestamp', 1) - (int) ($aJob['touched'] ?? $aJob['started'] ?? 0) > self::STALLED_AFTER ? $aJob : null;
		};
		// The poll of a healthy run does not wait for the lock.
		if($fnStalled() === null) { return; }

		global $wpdb;
		self::$oFunctions->with_named_lock($wpdb, self::OPTION_JOBS, function() use ($iProductID, $sType, $fnStalled)
		{
			$aArgs = array((int) $iProductID, (string) $sType);
			$aJob  = $fnStalled();
			if($aJob === null
				|| (function_exists('as_has_scheduled_action') && as_has_scheduled_action(self::HOOK_BATCH, $aArgs, self::GROUP))
				|| wp_next_scheduled(self::HOOK_BATCH, $aArgs) !== false) { return; }

			// A new run id: if the old batch was alive after all, advance() turns it away.
			$aJob['run']     = bin2hex(random_bytes(8));
			$aJob['touched'] = (int) current_time('timestamp', 1);
			self::put_job($iProductID, $sType, $aJob);
			// A refusal is not acted on: the run keeps its bookmark and a later poll tries again.
			self::schedule($iProductID, $sType);
		}, false);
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

		$sRun  = (string) ($aJob['run'] ?? '');
		$aRows = self::next_batch($iProductID, $sType, (int) $aJob['bookmark'], self::BATCH_SIZE);

		// The read failed: an advance of nothing keeps the bookmark where it is and queues the same
		// batch again under the lock, so the run resumes where it was once the database answers.
		// ponytail: retried at once and without limit; Cancel stops it. Back off if a lasting outage makes that loop costly.
		if($aRows === null)
		{
			self::advance($iProductID, $sType, (int) $aJob['bookmark'], 0, 0, false, $sRun);
			return;
		}

		if(empty($aRows))
		{
			self::advance($iProductID, $sType, (int) $aJob['bookmark'], 0, 0, true, $sRun);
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

		self::advance($iProductID, $sType, $iLastID, $iWritten, $iFailed, count($aRows) < self::BATCH_SIZE, $sRun);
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

		$iProductID = absint($_POST['product_id'] ?? 0);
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

		// A second click that lost the race to a Start already running is shown that run, too.
		if(self::start($iProductID, $sType) === null && self::get_job($iProductID, $sType) === null)
		{
			// Codes there but no run: the lock was busy or no scheduler took the first batch. A count
			// that failed (null) is an error too, not "no codes".
			$iRemaining = self::count_remaining($iProductID, $sType, 0);
			if($iRemaining === null || $iRemaining > 0)
			{
				wp_send_json_error(array('sMessage' => __('The redraw could not be started. Please try again.', 'tickets-passes-for-woocommerce')));
			}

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
		// The script reads a finish date or a failure count as this run's; status() still holds the last finished one's.
		wp_send_json_success(array('finished' => 0, 'failed' => 0) + self::status($iProductID, $sType));
	}

	/**
	 * @return void Sends JSON.
	 */
	public static function ajax_status()
	{
		list($iProductID, $sType) = self::guarded_request('ajax_qr_redraw_status');

		self::resume_stalled($iProductID, $sType);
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
		$aJobs = self::read_jobs();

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
		$aJobs = self::read_jobs();

		unset($aJobs[self::job_key($iProductID, $sType)]);

		if(empty($aJobs))
		{
			delete_option(self::OPTION_JOBS);
			return;
		}

		update_option(self::OPTION_JOBS, $aJobs, false);
	}
}
