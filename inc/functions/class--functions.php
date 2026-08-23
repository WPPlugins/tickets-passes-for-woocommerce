<?php
use Endroid\QrCode\Color\Color;
use Endroid\QrCode\Encoding\Encoding;
use Endroid\QrCode\ErrorCorrectionLevel;
use Endroid\QrCode\QrCode;
use Endroid\QrCode\Label\Label;
use Endroid\QrCode\Label\Font\OpenSans;
use Endroid\QrCode\Logo\Logo;
use Endroid\QrCode\RoundBlockSizeMode;
use Endroid\QrCode\Writer\WebPWriter;
use Endroid\QrCode\Writer\ValidationException;
defined('ABSPATH') or die('No script kiddies please!');

/**
 * Shared helpers used by every other part of the plugin.
 *
 * One instance is built in the bootstrap and handed to each feature class, so anything more
 * than one of them needs lives here rather than being duplicated per product type: QR and PDF
 * generation, the check-in routines and the lock that serialises them, the upload paths, the
 * email placeholder tables, the permission checks, nano id generation, and the reset/cancel
 * routines the admin dashboards call.
 *
 * The check-in methods are the security-critical ones - see with_checkin_lock() for why they
 * all run under a MySQL named lock.
 */
class TPFW_Functions
{
	protected $sPluginName;
	protected $sPluginNameTag;
	protected $sTextDomain;
	protected $sPrefix;

	// Bumped only if the scanner role's capabilities change, to re-run add_role() once.
	// 2: the role slug gained the plugin prefix ('scanner' -> 'tpfw_scanner'). Bumping this is
	// what gets the renamed role created on sites that already had version 1 registered.
	const SCANNER_ROLE_VERSION = '2';

	/**
	 * Stores the plugin identity strings and registers the shared hooks.
	 *
	 * @param string $sTextDomain    Translation text domain.
	 * @param string $sPrefix        Option and handle prefix used across the plugin.
	 * @param string $sPluginName    Human readable plugin name.
	 * @param string $sPluginNameTag Slug-style plugin name.
	 */
	public function __construct($sTextDomain, $sPrefix, $sPluginName, $sPluginNameTag)
	{
		$this->sPluginName 		= $sPluginName;
		$this->sPluginNameTag 	= $sPluginNameTag;
		$this->sTextDomain 		= $sTextDomain;
		$this->sPrefix 			= $sPrefix;
		$this->load_general_dependencies();
	}

	/**
	 * Maps every date in a range to the ticket products that have tickets valid on it.
	 *
	 * Backs the event calendar block: the picker needs to know which days are worth highlighting
	 * and which products sit behind each one. Only published ticket/timeslot/pass products are
	 * considered, and soft-deleted rows are excluded.
	 *
	 * @param string $sStartDate Range start, MySQL datetime.
	 * @param string $sEndDate   Range end, MySQL datetime.
	 * @return array Map of 'Y-m-d' => array of product ids, empty when no products are published.
	 */
	public function get_calendar_event_dates($sStartDate, $sEndDate)
	{
		global $wpdb;
		$aArgs = array(
			'type'   => array('tpfw-timeslot-ticket', 'tpfw-ticket', 'tpfw-pass'),
			'status' => 'publish',
			'return' => 'ids',
		);
		$aProductIDs = wc_get_products($aArgs);

		// No published ticket products means nothing can match, and "IN ()" is a MySQL syntax
		// error - so bail before building the query rather than after it fails.
		if(empty($aProductIDs))
		{
			return array();
		}

		// One %d per id. This used to pass the whole list as a single %s and then strip the
		// escaping prepare() had just added with three str_replace() calls, which defeated the
		// point of preparing the query at all.
		$sProductIDPlaceholders = implode(', ', array_fill(0, count($aProductIDs), '%d'));

		$sTableNameTickets      = $wpdb->prefix.'tpfw_tickets';
		// phpcs:ignore WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- placeholder list is generated to match the array length.
		$sTicketsPrepared 		= $wpdb->prepare(
			// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- query text is assembled from literal fragments only; every value goes through prepare().
			'SELECT * FROM %i WHERE valid_from >= %s AND valid_from <= %s AND product_id IN ('.$sProductIDPlaceholders.') AND deleted IS NULL ORDER BY id DESC;',
			array_merge(
				array($sTableNameTickets, $sStartDate, $sEndDate),
				$aProductIDs
			)
		);
		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- $sTicketsPrepared is the return value of $wpdb->prepare() above.
		$aTicketsResult   = $wpdb->get_results($sTicketsPrepared);


		$sTableNameTimeslotTickets 	= $wpdb->prefix.'tpfw_timeslot_tickets';
		// phpcs:ignore WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- placeholder list is generated to match the array length.
		$sTimeslotPrepared 			= $wpdb->prepare(
			// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- query text is assembled from literal fragments only; every value goes through prepare().
			'SELECT * FROM %i WHERE valid_from >= %s AND valid_from <= %s AND product_id IN ('.$sProductIDPlaceholders.') AND deleted IS NULL ORDER BY id DESC;',
			array_merge(
				array($sTableNameTimeslotTickets, $sStartDate, $sEndDate),
				$aProductIDs
			)
		);
		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- $sTimeslotPrepared is the return value of $wpdb->prepare() above.
		$aTimeslotResult   = $wpdb->get_results($sTimeslotPrepared);
		
	
		$aAvailableProducts = array();
		if(!empty($aTicketsResult))
		{
			foreach($aTicketsResult as $iKey => $oResult)
			{
				$sYMD = gmdate('Y-m-d', strtotime($oResult->valid_from)); //dont ask why, problem is with airpicker picks next day instead of current
				if(!array_key_exists($sYMD, $aAvailableProducts)  || !in_array($oResult->product_id, $aAvailableProducts[$sYMD]))
				{
					$aAvailableProducts[$sYMD][] = $oResult->product_id;
				}
			}
		}

		if(!empty($aTimeslotResult))
		{
			foreach($aTimeslotResult as $iKey => $oResult)
			{
				$sYMD = gmdate('Y-m-d', strtotime($oResult->valid_from ));  //dont ask why, problem is with airpicker picks next day instead of current		
				if(!array_key_exists($sYMD, $aAvailableProducts)  || !in_array($oResult->product_id, $aAvailableProducts[$sYMD]))
				{
					$aAvailableProducts[$sYMD][] = $oResult->product_id;
				}
			}
		}
		return $aAvailableProducts;
	}


	/**
	 * Registers the hooks this shared class owns and ensures the scanner role exists.
	 *
	 * @return void
	 */
	private function load_general_dependencies()
	{
		//CLASS ENQUEUE JS
		add_action('admin_enqueue_scripts', array($this, 'enqueue_script_admin'));

		add_action('woocommerce_order_item_meta_end', array($this, 'render_order_item_product_note'), 10, 3);

		add_action('wp_enqueue_scripts', array($this, 'enqueue_front_inline_styles'));

		$this->maybe_register_scanner_role();
	}


	/**
	 * Stacks the Mini Cart block's line item data one row per line.
	 *
	 * The block prints every row of a line's item data as one inline run separated by a
	 * class-less " / " span, so a ticket's "Valid From" and "Valid To" ran together on a single
	 * line inside a drawer only a few hundred pixels wide. Laying the rows out as a column gives
	 * each its own line, and the separator has nothing left to separate once they stack.
	 *
	 * Scoped to the Mini Cart on purpose: the Cart and Checkout blocks already render the same
	 * data as a real list, one row per line.
	 *
	 * Inline rather than a stylesheet of its own - two rules do not warrant a file and a request.
	 *
	 * @return void
	 */
	public function enqueue_front_inline_styles()
	{
		wp_register_style($this->sPrefix.'front', false, array(), TPFW_VERSION);
		wp_enqueue_style($this->sPrefix.'front');
		wp_add_inline_style(
			$this->sPrefix.'front',
			'.wc-block-mini-cart-items .wc-block-components-product-details{display:flex;flex-direction:column;}'
			.'.wc-block-mini-cart-items .wc-block-components-product-details > span > span:not([class]){display:none;}'
		);
	}


	/**
	 * Prints the product's customer note under its line on a viewable order.
	 *
	 * woocommerce_order_item_meta_end also fires while building the order emails, which already
	 * carry the note through the {{product_note}} placeholder, so this is limited to the two
	 * front-end order screens to avoid printing it twice.
	 *
	 * @param int           $iItemID    Order item id.
	 * @param WC_Order_Item $oOrderLine The order line being rendered.
	 * @param WC_Order      $oOrder     Order the line belongs to.
	 * @return void
	 */
	public function render_order_item_product_note($iItemID, $oOrderLine, $oOrder)
	{
		if(!is_wc_endpoint_url('view-order') && !is_wc_endpoint_url('order-received'))
		{
			return;
		}

		if(!$oOrderLine instanceof WC_Order_Item_Product)
		{
			return;
		}

		$sNote = $this->get_product_note($oOrderLine->get_product_id());
		if($sNote == '')
		{
			return;
		}

		echo '<div class="tpfw-order-item-note">' . nl2br(esc_html($sNote)) . '</div>';
	}
	/**
	 * Creates the 'scanner' role the check-in permission test has always been written against.
	 *
	 * user_can_scan() has always let the 'scanner' role through, but nothing ever created it, so
	 * in practice only administrators could check anyone in - which meant handing door staff an
	 * admin login for a phone that lives in a pocket all night.
	 *
	 * Done here rather than in the activation hook because the plugin is already active on
	 * existing sites, where activation will never run again. The option guard makes it a one-time
	 * write instead of a DB touch on every request, and means an administrator who deliberately
	 * deletes the role does not get it silently recreated under them.
	 *
	 * @return void
	 */
	private function maybe_register_scanner_role()
	{
		if(get_option('tpfw_scanner_role_version') === self::SCANNER_ROLE_VERSION)
		{
			return;
		}

		// 'read' only: enough to be a real user who can log in, nothing else. They never see
		// wp-admin anyway - the scanner page at /check-in/ is standalone and its only link
		// is Log out - but if they did land there it would be an empty shell.
		add_role('tpfw_scanner', __('Scanner', 'tickets-passes-for-woocommerce'), array('read' => true));

		update_option('tpfw_scanner_role_version', self::SCANNER_ROLE_VERSION);
	}


	/**
	 * Allowed HTML for the admin dashboard list-table cells.
	 *
	 * The dashboards assemble their cells as markup (status pills, action buttons carrying
	 * data-attr-* hooks for the AJAX scripts, profile thumbnails), which wp_kses_post() would
	 * gut - it allows neither <button> nor the data attributes. This is the "escape late"
	 * counterpart: every cell is run through wp_kses() with this list at the point it is
	 * echoed, so however a cell was built, only this markup can ever reach the page.
	 *
	 * @return array<string,array<string,bool>> wp_kses() allowed-HTML array.
	 */
	public function get_dashboard_allowed_html()
	{
		$aCommon = array(
			'class'  => true,
			'style'  => true,
			'title'  => true,
			'id'     => true,
			'data-*' => true,
		);

		return array(
			'div'    => $aCommon,
			'span'   => $aCommon,
			'p'      => $aCommon,
			'br'     => array(),
			'strong' => $aCommon,
			'em'     => $aCommon,
			'small'  => $aCommon,
			'code'   => $aCommon,
			'a'      => $aCommon + array('href' => true, 'target' => true, 'rel' => true),
			'img'    => $aCommon + array('src' => true, 'alt' => true, 'width' => true, 'height' => true, 'loading' => true),
			'button' => $aCommon + array('type' => true, 'disabled' => true),
			'input'  => $aCommon + array('type' => true, 'value' => true, 'name' => true, 'checked' => true, 'disabled' => true, 'readonly' => true),
			'label'  => $aCommon + array('for' => true),
			'ul'     => $aCommon,
			'ol'     => $aCommon,
			'li'     => $aCommon,
			'table'  => $aCommon,
			'thead'  => $aCommon,
			'tbody'  => $aCommon,
			'tr'     => $aCommon,
			'th'     => $aCommon + array('colspan' => true, 'scope' => true),
			'td'     => $aCommon + array('colspan' => true),
		);
	}


	/**
	 * Builds a dompdf renderer with one of the PDF stylesheets in inc/functions/css/ loaded.
	 *
	 * The stylesheet is handed to dompdf through its own Stylesheet API instead of a <style>
	 * block in the markup, so no CSS is ever inlined into output. Two ordering details matter:
	 * dompdf only reads local files below its own root, so the css folder has to be added to
	 * chroot, and it snapshots its protocol rules when the instance is built, so the Options
	 * object must be complete beforehand - a later set_option() call would leave chroot unseen
	 * and the stylesheet would silently be refused.
	 *
	 * @param string $sFilename File name inside inc/functions/css/, e.g. 'ticket-pdf.css'.
	 * @return \Dompdf\Dompdf Renderer ready for load_html().
	 */
	public function create_pdf_renderer($sFilename)
	{
		require_once __DIR__.'/lib/dompdf/autoload.php';

		$oOptions = new \Dompdf\Options();
		$oOptions->setIsRemoteEnabled(true);
		$oOptions->setChroot(array(__DIR__.'/css'));

		$oDomPDF = new \Dompdf\Dompdf($oOptions);
		$oDomPDF->setPaper('A5', 'landscape');

		// basename() so a caller can never walk out of the css folder, and the readable check so
		// a missing file yields an unstyled PDF instead of a dompdf warning in the download.
		$sPath = __DIR__.'/css/'.basename($sFilename);
		if(is_readable($sPath))
		{
			$oDomPDF->getCss()->load_css_file($sPath);
		}

		return $oDomPDF;
	}


	/**
	 * Returns the admin-written customer note for a product, whatever tpfw product type it is.
	 *
	 * A product is only ever one of the three types, so the first non-empty meta wins.
	 *
	 * @param int $iProductID Product id.
	 * @return string The note, or an empty string when none is set.
	 */
	public function get_product_note($iProductID)
	{
		if(empty($iProductID))
		{
			return '';
		}

		foreach(array('_tpfw_ticket_note', '_tpfw_timeslot_ticket_note', '_tpfw_pass_note') as $sMetaKey)
		{
			$sNote = get_post_meta($iProductID, $sMetaKey, true);
			if(!empty($sNote))
			{
				return $sNote;
			}
		}

		return '';
	}


	/**
	 * Renders (and caches) the printable PDF for a ticket or timeslot ticket.
	 *
	 * Looks the nano id up in both the tickets and the timeslot_tickets tables, builds the ticket
	 * layout from the product's own colour/logo settings and writes it through dompdf into the
	 * PDF uploads folder, returning the public download URL.
	 *
	 * @param string $sNanoID Ticket nano id.
	 * @return array bSuccess, sMessage and - on success - sDownloadURL and sFilename.
	 */
	public function create_fetch_ticket_pdf_qr($sNanoID)
	{
		$sQRUploadURL = $this->get_qr_upload_url();
		$sQRUploadDir = $this->get_qr_upload_dir();		
		
		if(empty($sNanoID) || $sNanoID == '')
		{
			return array(
				'bSuccess'  => false,
				'sMessage' => __('Missing Nano ID', 'tickets-passes-for-woocommerce'),
			);
		}

		$sPDFUploadURL = $this->get_pdf_upload_url();
		$sPDFUploadDir = $this->get_pdf_upload_dir();
		
		if(!file_exists($sQRUploadDir.'/'.$sNanoID.'.webp')) 
		{
			return array(
				'bSuccess'      => false,
				'sMessage'     => __('QR code image does not seem to exist', 'tickets-passes-for-woocommerce'),				
			);
		}


		global $wpdb;
		$sTicketsTableName   = $wpdb->prefix . "tpfw_tickets";
		$sTicketsExistSQL    = $wpdb->prepare('	SELECT * FROM %i WHERE nano_id = %s LIMIT 1', $sTicketsTableName, $sNanoID);
		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- $sTicketsExistSQL is the return value of $wpdb->prepare() above.
		$aTicketsExistResult = $wpdb->get_results($sTicketsExistSQL);

		$sTimeslotTableName   = $wpdb->prefix . "tpfw_timeslot_tickets";
		$sTimeslotExistSQL    = $wpdb->prepare('	SELECT * FROM %i WHERE nano_id = %s LIMIT 1', $sTimeslotTableName, $sNanoID);
		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- $sTimeslotExistSQL is the return value of $wpdb->prepare() above.
		$aTimeslotExistResult = $wpdb->get_results($sTimeslotExistSQL);
		
		if(!empty($aTicketsExistResult))
		{
			$oTicketOrTimeslotResult = $aTicketsExistResult[0];
		} 
		else if(!empty($aTimeslotExistResult))
		{			
			$oTicketOrTimeslotResult = $aTimeslotExistResult[0];
		}
		else
		{
			return array(
				'bSuccess'  => false,
				'sMessage' => __('Ticket / Timeslot with given Nano ID does not seem to exist', 'tickets-passes-for-woocommerce'),
			);
		}
		

		$sTPFWProfileImagePath = $this->get_profile_image_upload_dir();
		$oProduct             = wc_get_product($oTicketOrTimeslotResult->product_id);
		$sDateTimeFormat      = $this->get_datetime_format('date');

		// wc_get_product() returns false for a product that has since been deleted or trashed,
		// and the template below calls ->get_name() on it unconditionally - a deleted product
		// turned every PDF download for its old tickets into a fatal instead of a message.
		if(!$oProduct)
		{
			return array(
				'bSuccess'  => false,
				'sMessage' => __('The product this ticket belongs to no longer exists', 'tickets-passes-for-woocommerce'),
			);
		}

		// file_get_contents() emits a warning and returns false on an unreadable file, which
		// base64_encode() then happily turned into an empty src - a PDF with a blank QR box and
		// no indication anything went wrong. Read it once, up front, and fail loudly instead.
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- reading a local plugin-generated image for base64 embedding, not a remote request.
		$sQRImageData = file_get_contents($sQRUploadDir . '/' . $sNanoID . '.webp');
		if($sQRImageData === false)
		{
			return array(
				'bSuccess'  => false,
				'sMessage' => __('QR code image could not be read', 'tickets-passes-for-woocommerce'),
			);
		}
		$sQRImageBase64 = base64_encode($sQRImageData);

		$sSiteName = get_bloginfo('name');

		$oDomPDF = $this->create_pdf_renderer('ticket-pdf.css');
		ob_start();
		?>
			<html>
				<body>
				<div class="ticket-wrapper">
				<table class="ticket-table" data-attr-nanoid="<?php echo esc_attr($sNanoID); ?>">
					<tr>
						<td class="ticket-band" colspan="2">
							<table class="band-table">
								<tr>
									<td class="site-name"><?php echo esc_html($sSiteName); ?></td>
									<td class="band-label"><?php echo esc_html__('Ticket', 'tickets-passes-for-woocommerce'); ?></td>
								</tr>
							</table>
						</td>
					</tr>
					<tr>
						<td class="ticket-body">
							<div class="product-name"><?php echo esc_html($oProduct->get_name()); ?></div>

							<table class="valid-dates">
								<tr>
									<td class="valid-from">
										<div class="date-label"><?php echo esc_html__('Valid from', 'tickets-passes-for-woocommerce'); ?></div>
										<div class="date-value"><?php echo esc_html($oTicketOrTimeslotResult->valid_from); ?></div>
									</td>
									<td class="valid-to">
										<div class="date-label"><?php echo esc_html__('Valid to', 'tickets-passes-for-woocommerce'); ?></div>
										<div class="date-value"><?php echo esc_html($oTicketOrTimeslotResult->valid_to); ?></div>
									</td>
								</tr>
							</table>

							<?php $sProductNote = $this->get_product_note($oTicketOrTimeslotResult->product_id); ?>
							<?php if($sProductNote != '') { ?>
								<div class="product-note"><?php echo esc_html($sProductNote); ?></div>
							<?php } ?>
						</td>

						<td class="ticket-stub">
							<img class="qr-image" src="data:image/webp;base64, <?php echo esc_attr($sQRImageBase64); ?>"
								alt="<?php echo esc_attr($sNanoID); ?>"
								width="140" height="140">
							<div class="nano-id"><?php echo esc_html($sNanoID); ?></div>
						</td>
					</tr>
				</table>
				</div>

				</body>
			</html>
		<?php
		// dompdf throws on a malformed template, a missing font and an unreadable remote image,
		// and file_put_contents fatals on an unwritable uploads dir. Every caller already
		// handles bSuccess => false, so failing that way beats a white screen mid-download.
		try
		{
			$oDomPDF->load_html(ob_get_clean());
			$oDomPDF->render();

			if(!file_exists($sPDFUploadDir))
			{
				wp_mkdir_p($sPDFUploadDir);
			}
			file_put_contents($sPDFUploadDir.'/'.$sNanoID.'.pdf', $oDomPDF->output());
		}
		catch(\Throwable $oThrowable)
		{
			$this->log_error('create_fetch_ticket_pdf_qr failed for ' . $sNanoID, $oThrowable);
			return array(
				'bSuccess'  => false,
				'sMessage' => __('The ticket PDF could not be generated', 'tickets-passes-for-woocommerce'),
			);
		}

		return array(
			'bSuccess'      => true,
			'sMessage'     => __('PDF file successfully created and fetched', 'tickets-passes-for-woocommerce'),
			'sDownloadURL' => $sPDFUploadURL.'/'.$sNanoID.'.pdf',
			'sFilename'    => $sNanoID.'.pdf',
		);
	}
	/**
	 * Builds an RFC 5545 VCALENDAR string for a timeslot ticket, for the "Add to calendar" link.
	 *
	 * valid_from/valid_to are written with gmdate() at ticket creation, so strtotime() on them
	 * here already yields UTC - no timezone conversion needed, just format and append the ICS
	 * "Z" (UTC) suffix.
	 *
	 * @param string $sNanoID Timeslot ticket nano id.
	 * @return string|false The .ics body, or false when the ticket does not exist.
	 */
	public function generate_timeslot_ticket_ics($sNanoID)
	{
		global $wpdb;
		$sTableName = $wpdb->prefix . 'tpfw_timeslot_tickets';
		$sSQL       = $wpdb->prepare('SELECT * FROM %i WHERE nano_id = %s AND deleted IS NULL LIMIT 1', $sTableName, $sNanoID);
		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- $sSQL is the return value of $wpdb->prepare() above.
		$aResult = $wpdb->get_results($sSQL);
		if(empty($aResult))
		{
			return false;
		}

		$oTicket  = $aResult[0];
		$oProduct = wc_get_product($oTicket->product_id);
		$sSummary = $oProduct ? $oProduct->get_name() : __('Timeslot Ticket', 'tickets-passes-for-woocommerce');

		$aLines = array(
			'BEGIN:VCALENDAR',
			'VERSION:2.0',
			'PRODID:-//'.$this->ics_escape_text(get_bloginfo('name')).'//Tickets & Passes for WooCommerce//EN',
			'CALSCALE:GREGORIAN',
			'METHOD:PUBLISH',
			'BEGIN:VEVENT',
			'UID:'.$sNanoID.'@'.wp_parse_url(home_url(), PHP_URL_HOST),
			'DTSTAMP:'.gmdate('Ymd\THis\Z'),
			'DTSTART:'.gmdate('Ymd\THis\Z', strtotime($oTicket->valid_from)),
			'DTEND:'.gmdate('Ymd\THis\Z', strtotime($oTicket->valid_to)),
			'SUMMARY:'.$this->ics_escape_text($sSummary),
			'LOCATION:'.$this->ics_escape_text(get_bloginfo('name')),
			'END:VEVENT',
			'END:VCALENDAR',
		);

		return implode("\r\n", $aLines)."\r\n";
	}



	/**
	 * Escapes a value for an ICS text field (backslash, comma, semicolon, newline).
	 *
	 * @param string $sText Raw value.
	 * @return string Escaped value.
	 */
	private function ics_escape_text($sText)
	{
		return str_replace(array("\\", ',', ';', "\n"), array('\\\\', '\,', '\;', '\n'), $sText);
	}



	/**
	 * Renders (and caches) the QR image or the printable PDF for a pass.
	 *
	 * Handles both owner passes and guest passes - guest QR codes live in their own uploads
	 * folder - and includes the holder's profile photo when one has been uploaded.
	 *
	 * @param string $sNanoID Pass nano id.
	 * @param string $sType   'qr' for the QR image, anything else for the PDF.
	 * @return array bSuccess, sMessage and - on success - the download URL and filename.
	 */
	public function create_fetch_pass_pdf_qr($sNanoID, $sType = 'qr')
	{
		if($sType == 'qr')
		{
			$sQRUploadURL = $this->get_qr_upload_url();
			$sQRUploadDir = $this->get_qr_upload_dir();
		}
		else //Must be guestpass then
		{
			$sQRUploadURL = $this->get_guest_upload_url();
			$sQRUploadDir = $this->get_guest_upload_dir();
		}
		
		if(empty($sNanoID) || $sNanoID == '')
		{
			return array(
				'bSuccess'  => false,
				'sMessage' => __('Missing Nano ID', 'tickets-passes-for-woocommerce'),
			);
		}
		
		$sPDFUploadURL = $this->get_pdf_upload_url();
		$sPDFUploadDir = $this->get_pdf_upload_dir();

		
		if(!file_exists($sQRUploadDir.'/'.$sNanoID.'.webp')) 
		{
			return array(
				'bSuccess'      => false,
				'sMessage'     => __('QR code image does not seem to exist', 'tickets-passes-for-woocommerce'),				
			);
		}

		global $wpdb;
		$sPassTableName  = $wpdb->prefix . "tpfw_pass";
		$sPassExistSQL    = $wpdb->prepare('	SELECT * FROM %i												
														WHERE nano_id = %s LIMIT 1', $sPassTableName, $sNanoID);
		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- $sPassExistSQL is the return value of $wpdb->prepare() above.
		$aPassExistResult = $wpdb->get_results($sPassExistSQL);
		if(empty($aPassExistResult))
		{
			return array(
				'bSuccess'  => false,
				'sMessage' => __('Pass with given Nano ID does not seem to exist', 'tickets-passes-for-woocommerce'),
			);
		}
		$oPassExistResult = $aPassExistResult[0];

		// Deliberately NOT serving a cached PDF when one already exists (as this used to), so a
		// redesign - or a profile photo uploaded after the first download - is reflected on the
		// next download instead of being masked by a stale file. Matches the ticket PDF.

		$sTPFWProfileImagePath = $this->get_profile_image_upload_dir();
		$oProduct             = wc_get_product($oPassExistResult->product_id);
		$sDateTimeFormat      = $this->get_datetime_format('date');

		// See create_fetch_ticket_pdf_qr() - the template calls ->get_name() unconditionally, so
		// a deleted product fataled the download rather than reporting it.
		if(!$oProduct)
		{
			return array(
				'bSuccess'  => false,
				'sMessage' => __('The product this pass belongs to no longer exists', 'tickets-passes-for-woocommerce'),
			);
		}

		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- reading a local plugin-generated image for base64 embedding, not a remote request.
		$sQRImageData = file_get_contents($sQRUploadDir . '/' . $sNanoID . '.webp');
		if($sQRImageData === false)
		{
			return array(
				'bSuccess'  => false,
				'sMessage' => __('QR code image could not be read', 'tickets-passes-for-woocommerce'),
			);
		}
		$sQRImageBase64 = base64_encode($sQRImageData);

		$sSiteName   = get_bloginfo('name');
		$sBandLabel  = ($sType == 'qr') ? __('Pass', 'tickets-passes-for-woocommerce') : __('Guest Pass', 'tickets-passes-for-woocommerce');
		$sHolderName = trim($oPassExistResult->firstname . ' ' . $oPassExistResult->lastname);

		// Guest passes (and any pass predating the profile photo feature) have no
		// uploaded photo - fall back to the same placeholder avatar the My Account page
		// uses, instead of the old code's unconditional file_get_contents() on a path
		// built from a null profile_image_type.
		$sProfilePhotoPath = (!empty($oPassExistResult->profile_image_type)) ? $sTPFWProfileImagePath . $sNanoID . '.' . $oPassExistResult->profile_image_type : '';
		$sProfilePhotoMime = (!empty($oPassExistResult->profile_image_type)) ? $oPassExistResult->profile_image_type : 'webp';

		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- reading a local uploaded/bundled image for base64 embedding, not a remote request.
		$sProfilePhotoData = ($sProfilePhotoPath !== '' && file_exists($sProfilePhotoPath)) ? file_get_contents($sProfilePhotoPath) : false;
		if($sProfilePhotoData === false)
		{
			$sProfilePhotoMime = 'webp';
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- reading a bundled plugin image for base64 embedding, not a remote request.
			$sProfilePhotoData = file_get_contents(TPFW_PLUGIN_DIR . 'images/avatar-placeholder.webp');
		}

		$sProfilePhotoDataURI = 'data:image/' . $sProfilePhotoMime . ';base64,' . base64_encode((string)$sProfilePhotoData);

		$oDomPDF = $this->create_pdf_renderer('pass-pdf.css');
		ob_start();
		?>
			<html>
				<body>
				<div class="ticket-wrapper">
				<table class="ticket-table" data-attr-nanoid="<?php echo esc_attr($sNanoID); ?>">
					<tr>
						<td class="ticket-band" colspan="2">
							<table class="band-table">
								<tr>
									<td class="site-name"><?php echo esc_html($sSiteName); ?></td>
									<td class="band-label"><?php echo esc_html($sBandLabel); ?></td>
								</tr>
							</table>
						</td>
					</tr>
					<tr>
						<td class="ticket-body">
							<table class="identity-row">
								<tr>
									<td class="profile-photo-cell">
										<img class="profile-photo" src="<?php echo esc_url($sProfilePhotoDataURI, array('data')); ?>" alt="">
									</td>
									<td class="identity-text-cell">
										<div class="product-name"><?php echo esc_html($oProduct->get_name()); ?></div>
										<div class="holder-name"><?php echo esc_html($sHolderName); ?></div>
									</td>
								</tr>
							</table>

							<table class="valid-dates">
								<tr>
									<td class="valid-from">
										<div class="date-label"><?php echo esc_html__('Valid from', 'tickets-passes-for-woocommerce'); ?></div>
										<div class="date-value"><?php echo esc_html(gmdate($sDateTimeFormat, strtotime($oPassExistResult->valid_from))); ?></div>
									</td>
									<td class="valid-to">
										<div class="date-label"><?php echo esc_html__('Valid to', 'tickets-passes-for-woocommerce'); ?></div>
										<div class="date-value"><?php echo esc_html(gmdate($sDateTimeFormat, strtotime($oPassExistResult->valid_to))); ?></div>
									</td>
								</tr>
							</table>

							<?php $sProductNote = $this->get_product_note($oPassExistResult->product_id); ?>
							<?php if($sProductNote != '') { ?>
								<div class="product-note"><?php echo esc_html($sProductNote); ?></div>
							<?php } ?>
						</td>

						<td class="ticket-stub">
							<img class="qr-image" src="data:image/webp;base64, <?php echo esc_attr($sQRImageBase64); ?>"
								alt="<?php echo esc_attr($sNanoID); ?>"
								width="140" height="140">
							<div class="nano-id"><?php echo esc_html($sNanoID); ?></div>
						</td>
					</tr>
				</table>
				</div>

				</body>
			</html>
		<?php
		// See create_fetch_ticket_pdf_qr() - same failure modes, same degrade-not-fatal handling.
		try
		{
			$oDomPDF->load_html(ob_get_clean());
			$oDomPDF->render();

			if(!file_exists($sPDFUploadDir))
			{
				wp_mkdir_p($sPDFUploadDir);
			}
			file_put_contents($sPDFUploadDir.'/'.$sNanoID.'.pdf', $oDomPDF->output());
		}
		catch(\Throwable $oThrowable)
		{
			$this->log_error('create_fetch_pass_pdf_qr failed for ' . $sNanoID, $oThrowable);
			return array(
				'bSuccess'  => false,
				'sMessage' => __('The pass PDF could not be generated', 'tickets-passes-for-woocommerce'),
			);
		}

		return array(
			'bSuccess'      => true,
			'sMessage'     => __('PDF file successfully created and fetched', 'tickets-passes-for-woocommerce'),
			'sDownloadURL' => $sPDFUploadURL.'/'.$sNanoID.'.pdf',
			'sFilename'    => $sNanoID.'.pdf',
		);
	}



	/**
	 * Loads the shared settings-screen script, but only on this plugin's own settings pages.
	 *
	 * @return void
	 */
	public function enqueue_script_admin()
    {
		global $pagenow;
        $aParams = array
        (

        );
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only check of the current admin screen to decide whether to enqueue assets; no state is changed.
		if(isset($pagenow) && $pagenow == 'admin.php' && isset($_GET['page']) && in_array(sanitize_text_field(wp_unslash($_GET['page'] ?? '')), array('tpfw-settings', 'tpfw-ticket-settings', 'tpfw-timeslot-ticket-settings', 'tpfw-pass-settings', 'tpfw-api-settings', 'tpfw-email-settings')))
    	{			
	        wp_register_script($this->sPrefix.'functions-admin', plugins_url('', __FILE__).'/js/functions-admin.js', array('jquery'), filemtime(dirname(__FILE__).'/js/functions-admin.js'), true);
	        wp_enqueue_script($this->sPrefix.'functions-admin');
	        wp_localize_script($this->sPrefix.'functions-admin', 'tpfwParamsFunctionsAdmin', $aParams);
    	}
    }
	/**
	 * Returns the tab bar shared by every settings screen.
	 *
	 * NOTE: this opens the `.wrap` div. Each *-page-content.php template included after this call
	 * must close it.
	 *
	 * @param string $sTab Active tab key: general, ticket, timeslot, pass, api or emails.
	 * @return void Prints the heading and tab row.
	 */
	public function print_settings_navigation($sTab)
	{
		// Tab key => admin page slug and label. Six near-identical button blocks used to be
		// written out by hand, which is how the active-state ternary drifted between them.
		$aTabs = array(
			'general'  => array('tpfw-settings',                  __('General', 'tickets-passes-for-woocommerce')),
			'ticket'   => array('tpfw-ticket-settings',           __('Ticket', 'tickets-passes-for-woocommerce')),
			'timeslot' => array('tpfw-timeslot-ticket-settings',  __('Timeslot Ticket', 'tickets-passes-for-woocommerce')),
			'pass'     => array('tpfw-pass-settings',             __('Pass', 'tickets-passes-for-woocommerce')),
			'api'      => array('tpfw-api-settings',              __('Scanner / API', 'tickets-passes-for-woocommerce')),
			'emails'   => array('tpfw-email-settings',            __('Email', 'tickets-passes-for-woocommerce')),
		);
		?>
		<div class="wrap tpfw-settings-wrap">
			<h1 class="wp-heading-inline"><?php esc_html_e('Ticket & Passes', 'tickets-passes-for-woocommerce'); ?></h1>
			<hr class="wp-header-end">
			<h2 class="nav-tab-wrapper tpfw-nav-tab-wrapper">
				<?php foreach($aTabs as $sTabKey => $aTab): ?>
					<button type="button" data-attr-href="<?php echo esc_url(get_admin_url().'admin.php?page='.$aTab[0]); ?>" class="nav-tab <?php echo esc_attr(($sTab == $sTabKey) ? 'nav-tab-active settings_tab_active' : 'settings_tab_not_active'); ?>">
						<?php echo esc_html($aTab[1]); ?>
					</button>
				<?php endforeach; ?>
			</h2>
		</div>
		<?php
	}

	/**
	 * Wraps a customer note in the markup used wherever a note is shown in an email.
	 *
	 * @param string $sNote Raw note text.
	 * @return string Escaped markup, or an empty string for an empty note.
	 */
	public function render_product_note_html($sNote)
	{
		if($sNote == '')
		{
			return '';
		}

		return '<p class="tpfw-product-note" style="margin: 20px 0; padding: 12px; background: #f7f7f7; border-left: 3px solid #cccccc; font-size: 14px;">' . nl2br(esc_html($sNote)) . '</p>';
	}


	/**
	 * The customer notes of every tpfw product on an order, one block per product.
	 *
	 * Used by the order-wide emails, where a single order can carry several products - each note
	 * is rendered once, under the product name it belongs to.
	 *
	 * @param WC_Order $oOrder Order to collect notes from.
	 * @return string Escaped markup, or an empty string when no product on the order has a note.
	 */
	public function get_order_product_notes($oOrder)
	{
		if(!$oOrder instanceof WC_Order)
		{
			return '';
		}

		$aNotes = array();
		foreach($oOrder->get_items() as $oOrderLine)
		{
			$iProductID = $oOrderLine->get_product_id();
			if(isset($aNotes[$iProductID]))
			{
				continue;
			}

			$sNote = $this->get_product_note($iProductID);
			if($sNote == '')
			{
				continue;
			}

			$aNotes[$iProductID] = '<strong>' . esc_html($oOrderLine->get_name()) . '</strong>' . $this->render_product_note_html($sNote);
		}

		return implode('', $aNotes);
	}


	/**
	 * Placeholder map for the order confirmation email.
	 *
	 * @param WC_Order $oOrder Order the email belongs to.
	 * @return array Placeholder => replacement value.
	 */
	public function wc_confirmation_email_replacement($oOrder)
	{
		return array(
			'{{product_note}}'  => $this->get_order_product_notes($oOrder),
			'{{site_name}}'     => get_bloginfo('name'),
			'{{site_url}}'      => get_site_url(),
			'{{site_login}}'    => wp_login_url(),
			'{{myaccount_url}}' => get_permalink(get_option('woocommerce_myaccount_page_id')),
			'{{customer_name}}' => $oOrder->get_billing_first_name() . ' ' . $oOrder->get_billing_last_name(),
		);
	}



	/**
	 * Placeholder map for the "resend ticket" email, including the rendered QR block.
	 *
	 * @param WC_Order $oOrder       Order the ticket belongs to.
	 * @param string   $sNanoID      Ticket nano id.
	 * @param string   $sProductName Product name shown above the QR code.
	 * @param int      $iProductID   Product the ticket belongs to, for its customer note.
	 * @return array Placeholder => replacement value.
	 */
	public function resend_ticket_email_replacement($oOrder, $sNanoID, $sProductName, $iProductID = 0)
	{
		ob_start();
			echo '<div style="text-align: center; margin: 20px auto;">';
			echo '<h2 style="margin-bottom: 20px; text-align: center;">' . esc_html($sProductName) . '</h2>';
			echo '<img src="' . esc_url($this->get_qr_upload_url() . $sNanoID . '.webp') . '" alt="QR Code" style="width: 200px; height: auto; margin: 0 auto;" />';
			echo '<p style="margin-top: 20px; font-size: 14px; text-align: center;">' . esc_html__('Ticket ID: ', 'tickets-passes-for-woocommerce') . esc_html($sNanoID) . '</p>';
			echo '</div>';
		$sImageHtml = ob_get_clean();

		return array(
			'{{site_name}}'     => get_bloginfo('name'),
			'{{site_url}}'      => get_site_url(),
			'{{site_login}}'    => wp_login_url(),
			'{{myaccount_url}}' => get_permalink(get_option('woocommerce_myaccount_page_id')),
			'{{customer_name}}' => $oOrder->get_billing_first_name() . ' ' . $oOrder->get_billing_last_name(),
			'{{nano_id}}' 		=> $sNanoID,
			'{{qr_code_image}}' => $sImageHtml,
			'{{qr_code_link}}' 	=> $this->get_qr_upload_url() . $sNanoID . '.webp',
			'{{order_id}}' 		=> $oOrder->get_id(),
			'{{product_note}}'  => $this->render_product_note_html($this->get_product_note($iProductID)),
		);
	}



	/**
	 * Placeholder map for the "resend pass" email, including the holder details and QR block.
	 *
	 * @param WC_Order           $oOrder       Order the pass belongs to.
	 * @param string             $sNanoID      Pass nano id.
	 * @param string             $sProductName Product name shown in the details table.
	 * @param WC_Order_Item      $oOrderLine   Order line carrying the holder's first/last name.
	 * @param bool               $bIsGuestPass True to read the QR image from the guest folder.
	 * @return array Placeholder => replacement value.
	 */
	public function resend_pass_email_replacement($oOrder, $sNanoID, $sProductName, $oOrderLine, $bIsGuestPass = false)
	{
		$sQrBaseUrl = $bIsGuestPass ? $this->get_guest_upload_url() : $this->get_qr_upload_url();

		ob_start();
			echo '<table style="width:100%; border-collapse: collapse;">';
			echo '<tr>';
			echo '<td style="vertical-align: top; width: 70%; padding: 10px;">';
			echo '<h3>' . esc_html__('Products', 'tickets-passes-for-woocommerce') . '</h3>';
			echo '<table class="woocommerce-table" style="width: 100%; border-collapse: collapse;">';
			echo '<thead>';
			echo '</thead>';
			echo '<tbody>';
		
			echo '<tr>';
			echo '<td style="padding: 8px;">';
			echo '<strong>' . esc_html($sProductName) . '</strong><br/>';
			echo esc_html__('Firstname', 'tickets-passes-for-woocommerce') . ': ' . esc_html($oOrderLine->get_meta('tpfw_firstname', true)) . '<br/>';
			echo esc_html__('Lastname', 'tickets-passes-for-woocommerce') . ': ' . esc_html($oOrderLine->get_meta('tpfw_lastname', true)) . '<br/>';
			echo '</td>';
			echo '</tr>';
		
			echo '</tbody>';
			echo '</table>';
			echo '</td>';
		
			echo '<td style="vertical-align: top; width: 30%; padding: 10px; text-align: center;">';
			echo '<h3>' . esc_html__('Your QR Code', 'tickets-passes-for-woocommerce') . '</h3>';
			echo '<img src="' . esc_url($sQrBaseUrl . $sNanoID . '.webp') . '" alt="QR Code" style="width: 100%; max-width: 150px; height: auto;" />';
			echo '</td>';
			echo '</tr>';
			echo '</table>';
		$sImageHtml = ob_get_clean();

		return array(
			'{{site_name}}'     => get_bloginfo('name'),
			'{{site_url}}'      => get_site_url(),
			'{{site_login}}'    => wp_login_url(),
			'{{myaccount_url}}' => get_permalink(get_option('woocommerce_myaccount_page_id')),
			'{{customer_name}}' => $oOrder->get_billing_first_name() . ' ' . $oOrder->get_billing_last_name(),
			'{{nano_id}}' 		=> $sNanoID,
			'{{qr_code_image}}' => $sImageHtml,
			'{{qr_code_link}}' 	=> $sQrBaseUrl . $sNanoID . '.webp',
			'{{order_id}}' 		=> $oOrder->get_id(),
			'{{product_note}}'  => $this->render_product_note_html($this->get_product_note($oOrderLine->get_product_id())),
		);
	}



	/**
	 * The email text every template falls back to until an admin saves their own.
	 *
	 * Written entirely out of the placeholders each template supports, so a site that never opens
	 * the Email settings screen still sends a complete, on-brand email - and so the resend and
	 * guest-pass emails, which used to send nothing at all while their template was empty, always
	 * have something to send.
	 *
	 * @return array Email key => (subject, message). The confirmation email has no subject of its own.
	 */
	public function get_default_email_texts()
	{
		return array(
			// No mention of the QR codes here: this text rides along on the order emails sent
			// before the order is completed, and the codes are only issued once it is, so the
			// email that carries this has nothing to show yet. The completed-order text below
			// is the one that goes out beside the codes themselves.
			'wc_confirmation_email' => array(
				'subject' => '',
				'message' => "<p>" . __('Hi {{customer_name}},', 'tickets-passes-for-woocommerce') . "</p>\n"
						   . "<p>" . __('Thanks for your order at {{site_name}}. We will email your QR codes as soon as the order is completed - until then there is nothing you need to do.', 'tickets-passes-for-woocommerce') . "</p>\n"
						   . "{{product_note}}\n"
						   . "<p>" . __('Your tickets and passes will also appear under <a href="{{myaccount_url}}">My Account</a>.', 'tickets-passes-for-woocommerce') . "</p>",
			),
			'wc_completed_email' => array(
				'subject' => '',
				'message' => "<p>" . __('Hi {{customer_name}},', 'tickets-passes-for-woocommerce') . "</p>\n"
						   . "<p>" . __('Your order at {{site_name}} is complete. Your QR codes are below - have them ready at the door.', 'tickets-passes-for-woocommerce') . "</p>\n"
						   . "{{product_note}}\n"
						   . "<p>" . __('You can find them again at any time under <a href="{{myaccount_url}}">My Account</a>.', 'tickets-passes-for-woocommerce') . "</p>",
			),
			'resend_ticket_email' => array(
				'subject' => __('Your ticket for {{site_name}} (order #{{order_id}})', 'tickets-passes-for-woocommerce'),
				'message' => "<p>" . __('Hi {{customer_name}},', 'tickets-passes-for-woocommerce') . "</p>\n"
						   . "<p>" . __('Here is your ticket again - show the QR code below at the door.', 'tickets-passes-for-woocommerce') . "</p>\n"
						   . "{{qr_code_image}}\n"
						   . "{{product_note}}\n"
						   . "<p>" . __('Ticket ID: {{nano_id}}', 'tickets-passes-for-woocommerce') . "</p>\n"
						   . "<p>" . __('You can also find it under <a href="{{myaccount_url}}">My Account</a>.', 'tickets-passes-for-woocommerce') . "</p>",
			),
			'resend_pass_email' => array(
				'subject' => __('Your pass for {{site_name}} (order #{{order_id}})', 'tickets-passes-for-woocommerce'),
				'message' => "<p>" . __('Hi {{customer_name}},', 'tickets-passes-for-woocommerce') . "</p>\n"
						   . "<p>" . __('Here is your pass again - show the QR code below at the door.', 'tickets-passes-for-woocommerce') . "</p>\n"
						   . "{{qr_code_image}}\n"
						   . "{{product_note}}\n"
						   . "<p>" . __('Pass ID: {{nano_id}}', 'tickets-passes-for-woocommerce') . "</p>\n"
						   . "<p>" . __('You can also find it under <a href="{{myaccount_url}}">My Account</a>.', 'tickets-passes-for-woocommerce') . "</p>",
			),
			'gifted_pass_email_new_user' => array(
				'subject' => __('{{buyer_name}} has sent you a pass for {{site_name}}', 'tickets-passes-for-woocommerce'),
				'message' => "<p>" . __('Hi {{customer_name}},', 'tickets-passes-for-woocommerce') . "</p>\n"
						   . "<p>" . __('{{buyer_name}} has bought you a pass for {{site_name}}. Show the QR code below at the door.', 'tickets-passes-for-woocommerce') . "</p>\n"
						   . "{{qr_code_image}}\n"
						   . "{{product_note}}\n"
						   . "<p>" . __('We have created an account for you so you can find your pass again at any time:', 'tickets-passes-for-woocommerce') . "</p>\n"
						   . "{{new_user_login_details}}\n"
						   . "<p>" . __('Sign in at <a href="{{site_login}}">{{site_login}}</a> and open <a href="{{myaccount_url}}">My Account</a>.', 'tickets-passes-for-woocommerce') . "</p>",
			),
			'gifted_pass_email_existing_user' => array(
				'subject' => __('{{buyer_name}} has sent you a pass for {{site_name}}', 'tickets-passes-for-woocommerce'),
				'message' => "<p>" . __('Hi {{customer_name}},', 'tickets-passes-for-woocommerce') . "</p>\n"
						   . "<p>" . __('{{buyer_name}} has bought you a pass for {{site_name}}. Show the QR code below at the door.', 'tickets-passes-for-woocommerce') . "</p>\n"
						   . "{{qr_code_image}}\n"
						   . "{{product_note}}\n"
						   . "<p>" . __('It is also waiting for you under <a href="{{myaccount_url}}">My Account</a>.', 'tickets-passes-for-woocommerce') . "</p>",
			),
		);
	}


	/**
	 * One email template field, falling back to the shipped default while the admin has saved none.
	 *
	 * Every place that sends one of these emails reads its text through here, so the settings
	 * screen and the senders can never disagree about what an untouched template contains.
	 *
	 * @param string $sKey   Email key, e.g. 'resend_ticket_email'.
	 * @param string $sField 'subject' or 'message'.
	 * @return string The saved text, or the default when nothing is saved.
	 */
	public function get_email_setting($sKey, $sField)
	{
		$aSettingsOptions = get_option('tpfw_email_settings_options', array());
		if(isset($aSettingsOptions[$sKey.'_'.$sField]) && $aSettingsOptions[$sKey.'_'.$sField] != '')
		{
			return $aSettingsOptions[$sKey.'_'.$sField];
		}

		$aDefaults = $this->get_default_email_texts();

		return $aDefaults[$sKey][$sField] ?? '';
	}


    /**
     * Human readable descriptions of every placeholder, per email type.
     *
     * Drives the "available placeholders" tables on the Email settings screen, so the list an
     * admin sees can never drift from the ones the replacement maps above actually provide.
     *
     * @return array Email key => (placeholder => description).
     */
    public function get_email_text_replacements_descriptions()
    {
        $aReplacements = array(
            'wc_confirmation_email'  => 
                                        array(
                                            '{{site_name}}'     => __('Name of your site', 'tickets-passes-for-woocommerce'),
                                            '{{site_login}}'    => __('Login URL, to your site', 'tickets-passes-for-woocommerce'),
											'{{site_url}}'      => __('Site URL', 'tickets-passes-for-woocommerce'),
                                            '{{myaccount_url}}' => __('Direct URL to \'My Account\'', 'tickets-passes-for-woocommerce'),
                                            '{{customer_name}}' => __('Name of the customer', 'tickets-passes-for-woocommerce'),
                                            '{{product_note}}'  => __('The product note written on the product, if any', 'tickets-passes-for-woocommerce'),
                                        ),
            'wc_completed_email'  =>
                                        array(
                                            '{{site_name}}'     => __('Name of your site', 'tickets-passes-for-woocommerce'),
                                            '{{site_login}}'    => __('Login URL, to your site', 'tickets-passes-for-woocommerce'),
											'{{site_url}}'      => __('Site URL', 'tickets-passes-for-woocommerce'),
                                            '{{myaccount_url}}' => __('Direct URL to \'My Account\'', 'tickets-passes-for-woocommerce'),
                                            '{{customer_name}}' => __('Name of the customer', 'tickets-passes-for-woocommerce'),
                                            '{{product_note}}'  => __('The product note written on the product, if any', 'tickets-passes-for-woocommerce'),
                                        ),
			'resend_ticket_email'  =>
                                        array(
                                            '{{site_name}}'     => __('Name of your site', 'tickets-passes-for-woocommerce'),
                                            '{{site_login}}'    => __('Login URL, to your site', 'tickets-passes-for-woocommerce'),
											'{{site_url}}'      => __('Site URL', 'tickets-passes-for-woocommerce'),
                                            '{{myaccount_url}}' => __('Direct URL to \'My Account\'', 'tickets-passes-for-woocommerce'),
                                            '{{customer_name}}' => __('Name of the customer', 'tickets-passes-for-woocommerce'),
                                            '{{nano_id}}' 		=> __('The Nano ID of the Ticket', 'tickets-passes-for-woocommerce'),
                                            '{{qr_code_image}}' => __('Ticket QR Image', 'tickets-passes-for-woocommerce'),
                                            '{{qr_code_link}}' 	=> __('Direct URL link to the QR code', 'tickets-passes-for-woocommerce'),
                                            '{{order_id}}' 		=> __('The ID of the connected Order', 'tickets-passes-for-woocommerce'),
                                            '{{product_note}}'  => __('The product note written on the product, if any', 'tickets-passes-for-woocommerce'),
                                        ),
			'resend_pass_email'  	=> 
                                        array(
                                            '{{site_name}}'     => __('Name of your site', 'tickets-passes-for-woocommerce'),
                                            '{{site_login}}'    => __('Login URL, to your site', 'tickets-passes-for-woocommerce'),
											'{{site_url}}'      => __('Site URL', 'tickets-passes-for-woocommerce'),
                                            '{{myaccount_url}}' => __('Direct URL to \'My Account\'', 'tickets-passes-for-woocommerce'),
                                            '{{customer_name}}' => __('Name of the customer', 'tickets-passes-for-woocommerce'),
                                            '{{nano_id}}' 		=> __('The Nano ID of the Pass', 'tickets-passes-for-woocommerce'),
                                            '{{qr_code_image}}' => __('Pass QR Image', 'tickets-passes-for-woocommerce'),
                                            '{{qr_code_link}}' 	=> __('Direct URL link to the QR code', 'tickets-passes-for-woocommerce'),
                                            '{{order_id}}' 		=> __('The ID of the connected Order', 'tickets-passes-for-woocommerce'),
                                            '{{product_note}}'  => __('The product note written on the product, if any', 'tickets-passes-for-woocommerce'),
                                        ),
			'gifted_pass_email_new_user'  	=> 
										array(
											'{{site_name}}'              => __('Name of your site', 'tickets-passes-for-woocommerce'),
											'{{site_login}}'             => __('Login URL, to your site', 'tickets-passes-for-woocommerce'),
											'{{site_url}}'      		 => __('Site URL', 'tickets-passes-for-woocommerce'),
											'{{myaccount_url}}'          => __('Direct URL to \'My Account\'', 'tickets-passes-for-woocommerce'),
											'{{customer_name}}'          => __('Name of the customer', 'tickets-passes-for-woocommerce'),
											'{{buyer_name}}'             => __('Name of the customer', 'tickets-passes-for-woocommerce'),
											'{{new_user_login_details}}' => __('Name of the customer', 'tickets-passes-for-woocommerce'),
											'{{nano_id}}'                => __('The Nano ID of the Pass', 'tickets-passes-for-woocommerce'),
											'{{qr_code_image}}'          => __('Pass QR Image', 'tickets-passes-for-woocommerce'),
											'{{qr_code_link}}'           => __('Direct URL link to the QR code', 'tickets-passes-for-woocommerce'),
											'{{order_id}}'               => __('The ID of the connected Order', 'tickets-passes-for-woocommerce'),
											'{{product_note}}'           => __('The product note written on the product, if any', 'tickets-passes-for-woocommerce'),
										),
			'gifted_pass_email_existing_user'  	=> 
										array(
											'{{site_name}}'              => __('Name of your site', 'tickets-passes-for-woocommerce'),
											'{{site_login}}'             => __('Login URL, to your site', 'tickets-passes-for-woocommerce'),
											'{{site_url}}'      		 => __('Site URL', 'tickets-passes-for-woocommerce'),
											'{{myaccount_url}}'          => __('Direct URL to \'My Account\'', 'tickets-passes-for-woocommerce'),
											'{{customer_name}}'          => __('Name of the customer', 'tickets-passes-for-woocommerce'),
											'{{buyer_name}}'             => __('Name of the customer', 'tickets-passes-for-woocommerce'),											
											'{{nano_id}}'                => __('The Nano ID of the Pass', 'tickets-passes-for-woocommerce'),
											'{{qr_code_image}}'          => __('Pass QR Image', 'tickets-passes-for-woocommerce'),
											'{{qr_code_link}}'           => __('Direct URL link to the QR code', 'tickets-passes-for-woocommerce'),
											'{{order_id}}'               => __('The ID of the connected Order', 'tickets-passes-for-woocommerce'),
											'{{product_note}}'           => __('The product note written on the product, if any', 'tickets-passes-for-woocommerce'),
										),										
        );        
        return $aReplacements;    
    }
	

	/**
	 * Placeholder map for a gifted pass sent to someone who already has an account.
	 *
	 * @param WC_Order      $oOrder       Order the pass was bought on.
	 * @param string        $sNanoID      Pass nano id.
	 * @param string        $sProductName Product name shown in the details table.
	 * @param WC_Order_Item $oOrderLine   Order line carrying the recipient's name.
	 * @return array Placeholder => replacement value.
	 */
	public function gifted_pass_email_existing_user_replacement($oOrder, $sNanoID, $sProductName, $oOrderLine)
	{	
		ob_start();
			echo '<table style="width:100%; border-collapse: collapse;">';
			echo '<tr>';
			echo '<td style="vertical-align: top; width: 70%; padding: 10px;">';
			echo '<h3>' . esc_html__('Products', 'tickets-passes-for-woocommerce') . '</h3>';
			echo '<table class="woocommerce-table" style="width: 100%; border-collapse: collapse;">';
			echo '<thead>';
			echo '</thead>';
			echo '<tbody>';
		
			echo '<tr>';
			echo '<td style="padding: 8px;">';
			echo '<strong>' . esc_html($sProductName) . '</strong><br/>';
			echo esc_html__('Firstname', 'tickets-passes-for-woocommerce') . ': ' . esc_html($oOrderLine->get_meta('tpfw_firstname', true)) . '<br/>';
			echo esc_html__('Lastname', 'tickets-passes-for-woocommerce') . ': ' . esc_html($oOrderLine->get_meta('tpfw_lastname', true)) . '<br/>';
			echo '</td>';
			echo '</tr>';
		
			echo '</tbody>';
			echo '</table>';
			echo '</td>';
		
			echo '<td style="vertical-align: top; width: 30%; padding: 10px; text-align: center;">';
			echo '<h3>' . esc_html__('Your QR Code', 'tickets-passes-for-woocommerce') . '</h3>';
			echo '<img src="' . esc_url($this->get_qr_upload_url() . $sNanoID . '.webp') . '" alt="QR Code" style="width: 100%; max-width: 150px; height: auto;" />';
			echo '</td>';
			echo '</tr>';
			echo '</table>';
		$sImageHtml = ob_get_clean();

		return array(
			'{{site_name}}'              => get_bloginfo('name'),
			'{{site_url}}'               => get_site_url(),
			'{{site_login}}'             => wp_login_url(),
			'{{myaccount_url}}'          => get_permalink(get_option('woocommerce_myaccount_page_id')),
			'{{customer_name}}'          => esc_html($oOrderLine->get_meta('tpfw_firstname', true)) . ' ' . esc_html($oOrderLine->get_meta('tpfw_lastname', true)),
			'{{buyer_name}}'             => esc_html($oOrder->get_billing_first_name()) . ' ' . esc_html($oOrder->get_billing_last_name()),			
			'{{nano_id}}'                => $sNanoID,
			'{{qr_code_image}}'          => $sImageHtml,
			'{{qr_code_link}}'           => $this->get_qr_upload_url() . $sNanoID . '.webp',
			'{{order_id}}'               => $oOrder->get_id(),
			'{{product_note}}'  => $this->render_product_note_html($this->get_product_note($oOrderLine->get_product_id())),
		);
	}



	/**
	 * Placeholder map for a gifted pass that also created an account for the recipient.
	 *
	 * Adds {{new_user_login_details}} - the username and generated password table - on top of
	 * what the existing-user variant provides.
	 *
	 * @param WC_Order      $oOrder          Order the pass was bought on.
	 * @param string        $sNanoID         Pass nano id.
	 * @param string        $sProductName    Product name shown in the details table.
	 * @param WC_Order_Item $oOrderLine      Order line carrying the recipient's name.
	 * @param string        $sUsername       Login for the account just created.
	 * @param string        $sRandomPassword Generated password for that account.
	 * @return array Placeholder => replacement value.
	 */
	public function gifted_pass_email_new_user_replacement($oOrder, $sNanoID, $sProductName, $oOrderLine, $sUsername, $sRandomPassword)
	{	
		ob_start();
			echo '<table style="width:100%; border-collapse: collapse;">';
			echo '<tr>';
			echo '<td style="vertical-align: top; width: 70%; padding: 10px;">';
			echo '<h3>' . esc_html__('Products', 'tickets-passes-for-woocommerce') . '</h3>';
			echo '<table class="woocommerce-table" style="width: 100%; border-collapse: collapse;">';
			echo '<thead>';
			echo '</thead>';
			echo '<tbody>';
		
			echo '<tr>';
			echo '<td style="padding: 8px;">';
			echo '<strong>' . esc_html($sProductName) . '</strong><br/>';
			echo esc_html__('Firstname', 'tickets-passes-for-woocommerce') . ': ' . esc_html($oOrderLine->get_meta('tpfw_firstname', true)) . '<br/>';
			echo esc_html__('Lastname', 'tickets-passes-for-woocommerce') . ': ' . esc_html($oOrderLine->get_meta('tpfw_lastname', true)) . '<br/>';
			echo '</td>';
			echo '</tr>';
		
			echo '</tbody>';
			echo '</table>';
			echo '</td>';
		
			echo '<td style="vertical-align: top; width: 30%; padding: 10px; text-align: center;">';
			echo '<h3>' . esc_html__('Your QR Code', 'tickets-passes-for-woocommerce') . '</h3>';
			echo '<img src="' . esc_url($this->get_qr_upload_url() . $sNanoID . '.webp') . '" alt="QR Code" style="width: 100%; max-width: 150px; height: auto;" />';
			echo '</td>';
			echo '</tr>';
			echo '</table>';
		$sImageHtml = ob_get_clean();


		ob_start();
			echo '<h3>' . esc_html__('Login Details', 'tickets-passes-for-woocommerce') . '</h3>';
			echo '<table class="woocommerce-table" style="width: 100%; border-collapse: collapse;">';
			echo '<thead>';
			echo '</thead>';
			echo '<tbody>';
		
			echo '<tr>';
			echo '<td style="padding: 8px;">';		
			echo esc_html__('Username', 'tickets-passes-for-woocommerce');
			echo '</td>';
			echo '<td style="padding: 8px;">';		
			echo esc_html($sUsername);
			echo '</td>';
			echo '</tr>';
			echo '<tr>';
			echo '<td style="padding: 8px;">';		
			echo esc_html__('Password', 'tickets-passes-for-woocommerce');	
			echo '</td>';
			echo '<td style="padding: 8px;">';		
			// Escaped even though get_pass_user() generates alphanumeric-only passwords: the
			// caller supplies this string, and a password whose characters get eaten by the
			// mail client's HTML parser is one the customer cannot log in with.
			echo esc_html($sRandomPassword);
			echo '</td>';
			echo '</tr>';
		
			echo '</tbody>';
			echo '</table>';
		$sNewUserLogin = ob_get_clean();

		return array(
			'{{site_name}}'              => get_bloginfo('name'),
			'{{site_url}}'               => get_site_url(),
			'{{site_login}}'             => wp_login_url(),
			'{{myaccount_url}}'          => get_permalink(get_option('woocommerce_myaccount_page_id')),
			'{{customer_name}}'          => esc_html($oOrderLine->get_meta('tpfw_firstname', true)) . ' ' . esc_html($oOrderLine->get_meta('tpfw_lastname', true)),
			'{{buyer_name}}'             => esc_html($oOrder->get_billing_first_name()) . ' ' . esc_html($oOrder->get_billing_last_name()),
			'{{new_user_login_details}}' => $sNewUserLogin,
			'{{nano_id}}'                => $sNanoID,
			'{{qr_code_image}}'          => $sImageHtml,
			'{{qr_code_link}}'           => $this->get_qr_upload_url() . $sNanoID . '.webp',
			'{{order_id}}'               => $oOrder->get_id(),
			'{{product_note}}'  => $this->render_product_note_html($this->get_product_note($oOrderLine->get_product_id())),
		);
	}

	/**
	 * Resolves the WordPress account a pass belongs to, creating one when the address is new.
	 *
	 * @param string $sEmail Holder's email address.
	 * @return array|false iUserID plus bUserExisted (and sNewUserPassword for a new account), or
	 *                     false when the account could not be created.
	 */
	public function get_pass_user($sEmail)
	{
		$oUser = get_user_by('email', $sEmail);
		if($oUser)
		{
			return array(
				'iUserID'      => $oUser->ID,
				'bUserExisted' => true,
			);
		}

		$sRandomPassword = wp_generate_password(18, false);
		$mUserID         = wp_create_user($sEmail, $sRandomPassword, $sEmail);

		// wp_create_user() returns a WP_Error - which is an OBJECT, and therefore truthy -
		// when the login is already taken (a different account registered under this address
		// as its username) or the address is rejected. The old `if($iUserID)` accepted that
		// error object and it was written straight into the pass row's user_id column as a
		// garbage id, silently binding the pass to nobody.
		if(is_wp_error($mUserID))
		{
			return false;
		}

		return array(
			'iUserID'          => (int)$mUserID,
			'bUserExisted'     => false,
			'sNewUserPassword' => $sRandomPassword,
		);
	}
	/**
	 * Normalises the headers tpfw_custom_enmail() accepts into the single CRLF separated string
	 * wp_mail() expects, or false when there is nothing usable.
	 *
	 * Callers pass a plain list ('Content-Type: text/html; charset=UTF-8'), so the array key is
	 * the numeric index - the old version always prefixed it and produced a bogus
	 * "0: Content-Type: ..." header. It also joined with a single quoted '\r\n', putting a
	 * literal backslash-r-backslash-n inside the header value instead of terminating it.
	 *
	 * Pure function on purpose: tests/test-email-headers.php exercises it without WordPress.
	 *
	 * @param array|string $mHeaders Header list, header map or ready-made header string.
	 * @return string|false CRLF joined headers, or false when empty.
	 */
	public static function build_mail_headers($mHeaders)
	{
		if(is_array($mHeaders))
		{
			$aTempHeaders = array();
			foreach($mHeaders as $mHeaderKey => $sHeaderValue)
			{
				if($sHeaderValue === '' || $sHeaderValue === null) continue;
				$aTempHeaders[] = is_int($mHeaderKey) ? $sHeaderValue : $mHeaderKey . ': ' . $sHeaderValue;
			}

			$mHeaders = implode("\r\n", $aTempHeaders);
		}

		if(!is_string($mHeaders) || $mHeaders === '') return false;

		return $mHeaders;
	}
	/**
	 * Sends one plugin email through WooCommerce's mailer, wrapped in the store's own template.
	 *
	 * NOTE: this is a plain mail helper - it deliberately does NOT check capabilities. It used to
	 * bail unless current_user_can('administrator'), which silently dropped every guest pass
	 * invite: those are sent from woocommerce_order_status_completed, which also fires from
	 * payment gateway callbacks, WooCommerce's auto-complete for virtual products and WP-Cron,
	 * where there is no logged-in admin at all. The permission check belongs on the
	 * admin-triggered resend endpoints instead, and lives there now.
	 *
	 * @param string       $sEmail       Recipient address; rejected unless it validates.
	 * @param string       $sSubject     Subject line; rejected over 150 characters.
	 * @param string       $sMessage     HTML body, inserted between the WC header and footer.
	 * @param array|string $sHeaders     Headers, see build_mail_headers().
	 * @param array|string $aAttachments Attachment paths passed straight to the mailer.
	 * @return bool True when the mailer accepted the message.
	 */
	public function tpfw_custom_enmail($sEmail, $sSubject, $sMessage, $sHeaders, $aAttachments = "")
	{
		if(!filter_var($sEmail, FILTER_VALIDATE_EMAIL))
		{
			return false;
		}

		if(strlen($sSubject) > 150)
		{
			return false;
		}

		if(!class_exists('WC_Emails'))
		{
			include_once WC_ABSPATH . 'includes/class-wc-emails.php';
		}

		$sHeaders = self::build_mail_headers($sHeaders);
		if($sHeaders === false)
		{
			return false;
		}

		// wrap_message() is WC_Emails' old plain-table wrapper - it skips the header logo,
		// heading and footer styling every other WooCommerce email uses, so this looked
		// like a bare fragment instead of a normal store email. Building the same
		// header/body/footer templates a real WC_Email renders gives these the identical
		// look, then style_inline() does the same CSS inlining pass WC_Email::send() does.
		// style_inline() lives on WC_Email (the per-template class), not WC_Emails (the
		// mailer/manager WC()->mailer() returns) - any registered email instance works,
		// since the method itself doesn't depend on which specific template it came from.
		$oMailer         = WC()->mailer();
		$aRegisteredEmails = $oMailer->get_emails();
		$oEmailTemplate  = reset($aRegisteredEmails);
		$sEmailHeader    = wc_get_template_html('emails/email-header.php', array('email_heading' => $sSubject));
		$sEmailFooter    = wc_get_template_html('emails/email-footer.php');
		$sMessage        = $oEmailTemplate ? $oEmailTemplate->style_inline($sEmailHeader . $sMessage . $sEmailFooter) : ($sEmailHeader . $sMessage . $sEmailFooter);

		return $oMailer->send($sEmail, $sSubject, $sMessage, $sHeaders, $aAttachments);
	}



	/**
	 * Deletes a generated QR image from the uploads folder.
	 *
	 * @param string $sQRCode Nano id the .webp is named after.
	 * @return bool False when there was no such file.
	 */
	public function delete_qr_code($sQRCode)
	{
		$sFilePath = $this->get_qr_upload_dir().$sQRCode.'.webp';
		if(!file_exists($sFilePath)) 
		{
			return false;			
		}
		wp_delete_file($sFilePath);
		return true;
	}
	/**
	 * Writes a caught throwable to the WooCommerce log under the 'tpfw' source.
	 *
	 * Nothing in this plugin used to record why a ticket failed to generate: no error_log, no
	 * logger, no catch blocks. An unwritable uploads dir, a missing GD extension or a corrupt
	 * logo image surfaced to the customer as a fatal or a silently missing ticket, with no trace
	 * anywhere. WooCommerce's own logger writes to WooCommerce > Status > Logs, a screen the site
	 * owner already has, so there is nothing new to build or to teach them.
	 *
	 * @param string     $sContext    Short description of what was being attempted.
	 * @param \Throwable $oThrowable  The caught error or exception.
	 * @return void
	 */
	public function log_error($sContext, $oThrowable)
	{
		if(!function_exists('wc_get_logger'))
		{
			return;
		}

		wc_get_logger()->error(
			$sContext . ': ' . $oThrowable->getMessage() . ' (' . $oThrowable->getFile() . ':' . $oThrowable->getLine() . ')',
			array('source' => 'tpfw')
		);
	}
	/**
	 * Generates a QR image into the uploads folder for the given purpose.
	 *
	 * The guard lives here rather than at the 16 call sites: every one of them routes through
	 * this method, and a QR failure should degrade to "no image" (which callers already treat as
	 * a failed return), never to a fatal in the middle of an order or a scan.
	 *
	 * @param string $sQRData          Payload encoded in the QR code (the check-in URL).
	 * @param int    $iSize            Image size in pixels.
	 * @param int    $iMargin          Quiet-zone margin in pixels.
	 * @param string $sLabelText       Caption printed under the code; empty for none.
	 * @param string $sFullLogoPath    Absolute path to the centre logo; null for none.
	 * @param Color  $oBackgroundColor Background colour.
	 * @param Color  $oForegroundColor Module colour.
	 * @param Color  $oLabelColor      Caption colour.
	 * @param string $sType            'preview', 'guest' or anything else for the normal folder.
	 * @param string $sFileName        Filename without extension (the nano id).
	 * @return bool True on success, false when generation threw.
	 */
	public function create_qr_code($sQRData, $iSize, $iMargin, $sLabelText, $sFullLogoPath, $oBackgroundColor, $oForegroundColor, $oLabelColor, $sType, $sFileName)
	{
		try
		{
			if($sType == 'preview')
			{
				return tpfw_create_qr_code_function($sQRData, $iSize, $iMargin, $sLabelText, $sFullLogoPath, $oBackgroundColor, $oForegroundColor, $oLabelColor, $this->get_preview_qr_upload_dir(), $sFileName);
			}
			else if($sType == 'guest')
			{
				return tpfw_create_qr_code_function($sQRData, $iSize, $iMargin, $sLabelText, $sFullLogoPath, $oBackgroundColor, $oForegroundColor, $oLabelColor, $this->get_guest_upload_dir(), $sFileName);
			}
			else
			{
				return tpfw_create_qr_code_function($sQRData, $iSize, $iMargin, $sLabelText, $sFullLogoPath, $oBackgroundColor, $oForegroundColor, $oLabelColor, $this->get_qr_upload_dir(), $sFileName);
			}
		}
		catch(\Throwable $oThrowable)
		{
			$this->log_error('create_qr_code failed for ' . $sFileName, $oThrowable);
			return false;
		}
	}



	/**
	 * Turns a #rrggbb string into the QR library's Color object, or a random colour when empty.
	 *
	 * @param string $sHexString Hex colour, with leading #.
	 * @return Color
	 */
	public function hex_to_color($sHexString)
	{		
		include_once dirname(__FILE__).'/lib/qrcodegen/autoload.php';    		
		if($sHexString == "" || $sHexString == null)
		{
			return new Color(wp_rand(0, 255), wp_rand(0, 255), wp_rand(0, 255));		
		}
		list($iRed, $iGreen, $iBlue) = sscanf($sHexString, "#%02x%02x%02x");
		return new Color($iRed, $iGreen, $iBlue);		
	}


	
	/**
	 * Renders a list of associative rows as a CSV string, header row included.
	 *
	 * Used by the analytics CSV exports. Writes through php://temp rather than a real file so
	 * nothing has to be cleaned up afterwards.
	 *
	 * @param array $data Rows; the keys of the first row become the header.
	 * @return string CSV text.
	 */
	public function str_putcsv($data) 
	{
        # Generate CSV data from array
        // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen -- php://temp is an in-memory stream, not a file path; WP_Filesystem has no equivalent.
		$fh = fopen('php://temp', 'rw'); # don't create a file, attempt
                                         # to use memory instead
										
        # write out the headers
        fputcsv($fh, array_keys(current($data)));
        # write out the data
        foreach($data as $row) 
		{
            fputcsv($fh, $row);
        }
        rewind($fh);	
        $csv = stream_get_contents($fh);		
        fclose($fh); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- in-memory stream, see fopen above.
        return $csv;
	}
	/**
	 * Linear-interpolates between two hex colors so a single admin-picked accent color can still
	 * produce a lighter "soft" background or a darker "hover" shade instead of those staying
	 * hardcoded to whatever tint happened to match the plugin's old default accent.
	 *
	 * @param string $sHexA   Start colour, with or without leading #.
	 * @param string $sHexB   End colour, with or without leading #.
	 * @param float  $fWeight 0 = all A, 1 = all B; clamped into that range.
	 * @return string '#rrggbb'.
	 */
	public function mix_hex_colors($sHexA, $sHexB, $fWeight)
	{
		$sHexA   = ltrim($sHexA, '#');
		$sHexB   = ltrim($sHexB, '#');
		$fWeight = max(0, min(1, $fWeight));

		$iR = round(hexdec(substr($sHexA, 0, 2)) + (hexdec(substr($sHexB, 0, 2)) - hexdec(substr($sHexA, 0, 2))) * $fWeight);
		$iG = round(hexdec(substr($sHexA, 2, 2)) + (hexdec(substr($sHexB, 2, 2)) - hexdec(substr($sHexA, 2, 2))) * $fWeight);
		$iB = round(hexdec(substr($sHexA, 4, 2)) + (hexdec(substr($sHexB, 4, 2)) - hexdec(substr($sHexA, 4, 2))) * $fWeight);

		return sprintf('#%02x%02x%02x', $iR, $iG, $iB);
	}
	/**
	 * Reads the Scanner / API settings.
	 *
	 * Falls back to sane traffic-light defaults (WordPress core's own notice-success/
	 * notice-warning/notice-error palette) instead of get_option()'s default `false`, since
	 * nothing seeds this option until an admin opens and saves the API Settings page at least
	 * once - without this, every scanner API response hits "Trying to access array offset on
	 * value of type bool" and returns sHexColor as null instead of a usable color.
	 *
	 * @return array bEnableAPI, bEnableScanner and the status_200/202/406 colours.
	 */
	public function get_api_settings_options()
	{
		return get_option('tpfw_api_settings_options', array(
			'bEnableAPI'     => 0,
			'bEnableScanner' => 1,
			'status_200'     => '#00a32a',
			'status_202'     => '#dba617',
			'status_406'     => '#d63638',
		));
	}
	/**
	 * Whether the built-in scanner page should be served.
	 *
	 * The built-in scanner page used to come and go with the API toggle alone. Sites that saved
	 * their API settings before the scanner had its own switch have no bEnableScanner key at all,
	 * and for them the scanner was on - so a missing key has to keep meaning on, or their door
	 * would go dark on update. It still needs the API, which serves the check-in endpoint the
	 * scanner page calls.
	 *
	 * @return bool
	 */
	public function is_scanner_enabled()
	{
		$aSettings = $this->get_api_settings_options();

		if(isset($aSettings['bEnableAPI']) && !$aSettings['bEnableAPI'])
		{
			return false;
		}

		return !isset($aSettings['bEnableScanner']) || (bool)$aSettings['bEnableScanner'];
	}
	/**
	 * Loads WooCommerce's tooltip script and styles on this plugin's settings screens.
	 *
	 * wc_help_tip() renders WooCommerce's own ".woocommerce-help-tip" markup, but the hover
	 * bubble only works on screens WooCommerce recognises as its own (wc_get_screen_ids()) - our
	 * plugin's settings pages aren't in that list, so the icon would render inert without this.
	 * Reuses WooCommerce's bundled tipTip library/styles instead of shipping our own.
	 *
	 * @return void
	 */
	public function enqueue_help_tip_assets()
	{
		wp_enqueue_style('woocommerce_admin_styles');
		wp_enqueue_script($this->sPrefix.'help-tip-init', plugins_url('js/help-tip-init.js', __FILE__), array('jquery', 'wc-jquery-tiptip'), filemtime(dirname(__FILE__).'/js/help-tip-init.js'), true);
	}
	/**
	 * Returns the authenticated scanner/admin WP_User for a Basic auth header, or false.
	 *
	 * The REST callbacks used to re-decode the header themselves and then read $oUser->data->ID
	 * without checking the lookup succeeded - resolving the user once here keeps the decode in a
	 * single place and makes that impossible. With no header at all it falls back to the
	 * logged-in cookie user, which is how the built-in scanner page authenticates; see the inline
	 * notes for why that is not a CSRF hole.
	 *
	 * @param string $sBasicAuth Raw Authorization header value, or empty for the cookie path.
	 * @return WP_User|false The user, when they are allowed to scan.
	 */
	public function get_basic_auth_user($sBasicAuth)
	{
		if(!isset($sBasicAuth) || $sBasicAuth == null || $sBasicAuth == "")
		{
			// No Basic header: fall back to the logged-in cookie user, which is how the
			// built-in scanner page at /check-in/ authenticates - it is same-origin and
			// already logged in, so making door staff type a password into localStorage
			// would be strictly worse than the session they already have.
			//
			// This is not a CSRF hole even though check-in is a GET. WP core's
			// rest_cookie_check_errors() runs before any REST callback: a request carrying a
			// login cookie but no X-WP-Nonce gets wp_set_current_user(0) (so the check below
			// fails), and one carrying a bad nonce is rejected outright with a 403. Reaching
			// this line with is_user_logged_in() true therefore means a valid wp_rest nonce
			// was presented, which a third-party site cannot obtain.
			if(!is_user_logged_in()) return false;

			$oUser = wp_get_current_user();
			return $this->user_can_scan($oUser) ? $oUser : false;
		}

		$sBase64AuthDecoded = base64_decode(str_replace('Basic ', '', $sBasicAuth));
		if($sBase64AuthDecoded === false || strpos($sBase64AuthDecoded, ':') === false) return false;

		list($sLogin, $sPassword) = explode(':', $sBase64AuthDecoded, 2);

		// wp_authenticate() rather than get_user_by() + wp_check_password(): the manual pair
		// skips the whole authenticate/wp_login_failed filter chain, so this endpoint accepted
		// unlimited password guesses even on sites running a login-throttling plugin - a
		// brute-force oracle against every account, reachable without a nonce. Going through
		// core also honours locked/blocked accounts those plugins mark.
		$oUser = wp_authenticate($sLogin, $sPassword);
		if(is_wp_error($oUser)) return false;

		return $this->user_can_scan($oUser) ? $oUser : false;
	}
	/**
	 * Single definition of who is allowed to check people in, so the REST endpoints and the
	 * standalone scanner page cannot drift apart on who gets let through.
	 *
	 * @param WP_User|mixed $oUser Candidate user.
	 * @return bool True for the 'scanner' role or anyone holding manage_woocommerce.
	 */
	public function user_can_scan($oUser)
	{
		if(!$oUser || !is_a($oUser, 'WP_User') || !$oUser->ID) return false;

		// The dedicated door-staff role, or anyone who may already administer this plugin.
		// The second test is a capability rather than the literal 'administrator' role it
		// replaced: once the admin screens moved to manage_woocommerce, a Shop Manager could
		// cancel and resend tickets in wp-admin but was refused by the scanner at the door.
		// Testing the capability also keeps custom and membership-plugin roles working.
		return in_array('tpfw_scanner', $oUser->roles, true) || user_can($oUser, 'manage_woocommerce');
	}
	/**
	 * Last $iLimit successful check-ins performed BY $iUserID (the scanner/admin), most recent
	 * first.
	 *
	 * Pulls $iLimit candidates from each of the three stats tables rather than a SQL UNION across
	 * differently-shaped rows, then merges and trims in PHP - simple, and at $iLimit=50 the extra
	 * rows are not worth the query complexity.
	 *
	 * @param int $iUserID Scanner/admin whose scans to list.
	 * @param int $iLimit  Maximum rows returned.
	 * @return array Rows of sTypeKey, sHolderName and sCreatedUTC.
	 */
	public function get_scanner_checkin_history($iUserID, $iLimit = 50)
	{
		global $wpdb;

		$aTicketRows = $wpdb->get_results($wpdb->prepare(
			'SELECT `t`.user_id AS holder_user_id, `s`.created
			 FROM %i s
			 INNER JOIN %i t ON t.nano_id = s.nano_id_fk
			 WHERE s.user_id = %d AND s.deleted IS NULL
			 ORDER BY s.created DESC LIMIT %d',
			array(
				$wpdb->prefix . 'tpfw_tickets_stats',
				$wpdb->prefix . 'tpfw_tickets',$iUserID, $iLimit)
		));

		$aTimeslotRows = $wpdb->get_results($wpdb->prepare(
			'SELECT `t`.user_id AS holder_user_id, `s`.created
			 FROM %i s
			 INNER JOIN %i t ON t.nano_id = s.nano_id_fk
			 WHERE s.user_id = %d AND s.deleted IS NULL
			 ORDER BY s.created DESC LIMIT %d',
			array(
				$wpdb->prefix . 'tpfw_timeslot_tickets_stats',
				$wpdb->prefix . 'tpfw_timeslot_tickets',$iUserID, $iLimit)
		));

		$aPassRows = $wpdb->get_results($wpdb->prepare(
			'SELECT `p`.firstname, `p`.lastname, `p`.parent_nano_id_fk, `s`.created
			 FROM %i s
			 INNER JOIN %i p ON p.nano_id = s.nano_id_fk
			 WHERE s.user_id = %d AND s.deleted IS NULL
			 ORDER BY s.created DESC LIMIT %d',
			array(
				$wpdb->prefix . 'tpfw_pass_stats',
				$wpdb->prefix . 'tpfw_pass',$iUserID, $iLimit)
		));

		$aHistory = array();
		foreach($aTicketRows as $oRow)     { $aHistory[] = $this->format_checkin_history_row('ticket', $oRow); }
		foreach($aTimeslotRows as $oRow)   { $aHistory[] = $this->format_checkin_history_row('timeslot', $oRow); }
		foreach($aPassRows as $oRow)
		{
			$aHistory[] = $this->format_checkin_history_row(empty($oRow->parent_nano_id_fk) ? 'pass' : 'guestpass', $oRow);
		}

		usort($aHistory, function($a, $b) { return strtotime($b['sCreatedUTC']) <=> strtotime($a['sCreatedUTC']); });

		return array_slice($aHistory, 0, $iLimit);
	}
	/**
	 * Shapes one stats row into the structure the scanner's history list renders.
	 *
	 * sTypeKey is a stable, untranslated identifier - the scanner colour-codes and labels by it,
	 * so no translated type string needs to cross the wire.
	 *
	 * @param string $sTypeKey One of ticket, timeslot, pass, guestpass.
	 * @param object $oRow     Joined stats row; carries either a holder user id or a name.
	 * @return array sTypeKey, sHolderName, sCreatedUTC.
	 */
	private function format_checkin_history_row($sTypeKey, $oRow)
	{
		if(isset($oRow->firstname))
		{
			$sHolderName = trim($oRow->firstname . ' ' . $oRow->lastname);
		}
		else
		{
			$oHolder     = get_user_by('ID', $oRow->holder_user_id);
			$sHolderName = $oHolder ? trim($oHolder->first_name . ' ' . $oHolder->last_name) : '';
			if(empty($sHolderName) && $oHolder) { $sHolderName = $oHolder->display_name; }
		}
		if(empty($sHolderName)) { $sHolderName = __('Unknown', 'tickets-passes-for-woocommerce'); }

		return array(
			'sTypeKey'    => $sTypeKey,
			'sHolderName' => $sHolderName,
			// ISO-8601 carrying the site's real UTC offset. A bare "Y-m-d H:i:s" is read as
			// *device local* time by the scanner's Date parser, which showed a just-now
			// check-in as hours off on any device not in the venue's timezone.
			// The stats tables store venue wall-clock (current_time('mysql')), so the string
			// has to be parsed in wp_timezone() - reading it as UTC re-introduced the same
			// offset error this field exists to remove.
			'sCreatedUTC' => (new DateTime($oRow->created, wp_timezone()))->format('c'),
		);
	}
	/**
	 * Single definition of "may administer this plugin", used by every admin screen and every
	 * admin AJAX handler so the two cannot drift apart.
	 *
	 * manage_woocommerce, not manage_options: this is a WooCommerce extension, and a Shop Manager
	 * - the role WooCommerce creates precisely for running the shop - does not hold
	 * manage_options. Gating on that forced venues to hand out full Administrator accounts just so
	 * staff could resend a ticket, which is worse for security than widening this. Administrators
	 * hold manage_woocommerce too, so they are unaffected.
	 *
	 * Renamed from the former "user_is_admin": it returns true for users who are not
	 * administrators, and a security gate whose name misleads is how the next bug gets written.
	 *
	 * @return bool
	 */
	public function user_can_manage()
	{
		return current_user_can('manage_woocommerce');
	}
	/**
	 * Mints one nonce per admin-ajax action, keyed by action name.
	 *
	 * Every script used to be handed a single nonce for the shared action string
	 * "tpfw_admin_nonce" (or "tpfw_myaccount_nonce"), which meant one valid nonce
	 * unlocked all 40-odd endpoints. WordPress asks for the action to be "as specific
	 * as possible", so each endpoint now verifies "tpfw_" . its own action name and the
	 * enqueueing class asks for only the actions its own script actually posts.
	 *
	 * @param string[] $aActions admin-ajax action names, without the "tpfw_" prefix.
	 * @return array<string,string> action name => nonce, ready for wp_localize_script().
	 */
	public function get_ajax_nonces($aActions)
	{
		$aNonces = array();

		foreach($aActions as $sAction)
		{
			$aNonces[$sAction] = wp_create_nonce('tpfw_' . $sAction);
		}

		return $aNonces;
	}

	/**
	 * Per-key sanitizer shared by the three register_setting() callbacks below.
	 *
	 * Each option array mixes value shapes - checkbox flags, HEX colours, plain text,
	 * multi-line text and post-style markup - so a blanket sanitize_text_field() over the
	 * whole array is wrong in both directions: it would mangle a textarea's newlines and
	 * strip every tag out of an email body that is meant to contain markup. The map names
	 * the type of every key the plugin writes, and anything not in the map is dropped
	 * rather than stored, so a crafted options.php POST cannot smuggle extra keys in.
	 *
	 * @param mixed                 $mValue  Raw value WordPress is about to save.
	 * @param array<string,string>  $aSchema key => one of bool|hex|text|textarea|path|html.
	 * @return array Sanitized value; anything that is not already an array is discarded.
	 */
	private function sanitize_settings_by_schema($mValue, $aSchema)
	{
		if(!is_array($mValue)) return array();

		$aClean = array();
		foreach($aSchema as $sKey => $sType)
		{
			if(!array_key_exists($sKey, $mValue)) continue;

			$mRaw = $mValue[$sKey];
			if(is_array($mRaw)) continue;

			switch($sType)
			{
				case 'bool':
					$aClean[$sKey] = empty($mRaw) ? 0 : 1;
					break;

				case 'hex':
					// sanitize_hex_color() returns null for anything that is not #rgb/#rrggbb,
					// and the settings pages treat an empty colour as "use the default".
					$sHex = sanitize_hex_color((string) $mRaw);
					$aClean[$sKey] = ($sHex === null) ? '' : $sHex;
					break;

				case 'textarea':
					$aClean[$sKey] = sanitize_textarea_field((string) $mRaw);
					break;

				case 'path':
					// Same shape the Pass settings save handler enforces: a relative folder
					// under wp-content/uploads, with no traversal and a single trailing slash.
					$sPath = sanitize_text_field((string) $mRaw);
					$sPath = str_replace('..', '', $sPath);
					$sPath = preg_replace('#[^a-zA-Z0-9_\-/]#', '', $sPath);
					$aClean[$sKey] = ($sPath === '') ? '' : trim($sPath, '/').'/';
					break;

				case 'html':
					$aClean[$sKey] = wp_kses_post((string) $mRaw);
					break;

				default:
					$aClean[$sKey] = sanitize_text_field((string) $mRaw);
					break;
			}
		}

		return $aClean;
	}

	/**
	 * sanitize_callback for register_setting() on tpfw_general_settings_options.
	 *
	 * The General, Ticket, Timeslot Ticket and Pass tabs all keep their keys in this one
	 * option, so the schema covers all four.
	 *
	 * @param mixed $mValue Raw value WordPress is about to save.
	 * @return array
	 */
	public function sanitize_general_settings($mValue)
	{
		return $this->sanitize_settings_by_schema($mValue, array(
			// General tab.
			'bEnableAnalytics'         => 'bool',
			'sDateTimeformat'          => 'text',
			// Ticket tab.
			'bEnableTicketProduct'     => 'bool',
			'sTicketColorAccent'       => 'hex',
			// Timeslot Ticket tab.
			'bEnableTimeslotProduct'   => 'bool',
			'sTimeslotHintText'        => 'textarea',
			'sTimeslotColorAccent'     => 'hex',
			'sTimeslotColorText'       => 'hex',
			'sTimeslotColorBorder'     => 'hex',
			'sTimeslotColorBackground' => 'hex',
			'sTimeslotColorHint'       => 'hex',
			'sTimeslotColorDayName'    => 'hex',
			'sTimeslotColorNavTitle'   => 'hex',
			// Pass tab.
			'bEnablePassProduct'       => 'bool',
			'sPassHintText'            => 'textarea',
			'sProfileUploadPath'       => 'path',
			'sPassColorAccent'         => 'hex',
			'sPassColorText'           => 'hex',
			'sPassColorBorder'         => 'hex',
			'sPassColorBackground'     => 'hex',
			'sPassColorHint'           => 'hex',
		));
	}

	/**
	 * sanitize_callback for register_setting() on tpfw_email_settings_options.
	 *
	 * Subjects are plain text; the message bodies come from wp_editor and are meant to carry
	 * markup, so they go through wp_kses_post() rather than being flattened.
	 *
	 * @param mixed $mValue Raw value WordPress is about to save.
	 * @return array
	 */
	public function sanitize_email_settings($mValue)
	{
		return $this->sanitize_settings_by_schema($mValue, array(
			'resend_ticket_email_subject'             => 'text',
			'resend_pass_email_subject'               => 'text',
			'gifted_pass_email_new_user_subject'      => 'text',
			'gifted_pass_email_existing_user_subject' => 'text',
			'wc_confirmation_email_message'           => 'html',
			'wc_completed_email_message'              => 'html',
			'resend_ticket_email_message'             => 'html',
			'resend_pass_email_message'               => 'html',
			'gifted_pass_email_new_user_message'      => 'html',
			'gifted_pass_email_existing_user_message' => 'html',
		));
	}

	/**
	 * sanitize_callback for register_setting() on tpfw_api_settings_options.
	 *
	 * @param mixed $mValue Raw value WordPress is about to save.
	 * @return array
	 */
	public function sanitize_api_settings($mValue)
	{
		return $this->sanitize_settings_by_schema($mValue, array(
			'bEnableAPI'     => 'bool',
			'bEnableScanner' => 'bool',
			'status_406'     => 'hex',
			'status_202'     => 'hex',
			'status_200'     => 'hex',
		));
	}
	/**
	 * True on the classic Cart page AND on a WooCommerce Blocks Store API request (the Mini Cart
	 * drawer, Cart block, Checkout block - all fetch/mutate cart data via /wc/store/ REST routes
	 * rather than a normal page load, so is_cart() alone misses them).
	 *
	 * Used to keep quantity edits blocked everywhere the cart itself is shown, while leaving the
	 * single product page (where choosing a quantity > 1 is intended) unaffected.
	 *
	 * @return bool
	 */
	public function is_wc_cart_request()
	{
		if(is_cart()) return true;

		if(defined('REST_REQUEST') && REST_REQUEST && isset($_SERVER['REQUEST_URI']) && strpos(sanitize_text_field(wp_unslash($_SERVER['REQUEST_URI'] ?? '')), '/wc/store/') !== false)
		{
			return true;
		}

		return false;
	}
	/**
	 * Generates a URL-safe random id, used as the unguessable secret in every QR code.
	 *
	 * Adapted from https://gist.github.com/ranaroussi/ec91bc1eec21703f7e7cf78ff748425f. Always
	 * backed by random_int()/random_bytes(), so the ids are cryptographically random rather than
	 * merely unique.
	 *
	 * @param int    $len      Length of the id.
	 * @param mixed  $entropy  'balanced' (default), true for full masked generation, or false.
	 * @param string $alphabet Characters to draw from.
	 * @return string
	 */
	public function generateNanoId(int $len = 21, mixed $entropy = 'balanced', string $alphabet = '0123456789abcdefghijklmnopqrstuvwxyzABCDEFGHIJKLMNOPQRSTUVWXYZ'): string
	{
		$id           = '';
		$alphabet_len = strlen($alphabet);
		if ($entropy === false || $entropy == 'balanced') 
		{
			$tolen = $entropy == 'balanced' ? $len / 2 : $len;
			for($i = 0; $i < $tolen; $i++) 
			{
				$id .= $alphabet[random_int(0, $alphabet_len - 1)];
			}
			if($entropy != 'balanced') 
			{
				return $id;
			}
		}
	
		$mask = (2 << (int) (log($alphabet_len - 1) / M_LN2)) - 1;
		$step = (int) ceil(1.6 * $mask * $len / $alphabet_len);
		while (true) 
		{
			$bytes = unpack('C*', random_bytes($len));
			for ($i = 1; $i <= $step; $i++) 
			{
				$byte = $bytes[$i]&$mask;    
				if(isset($alphabet[$byte])) 
				{
					$id .= $alphabet[$byte];    
					if (strlen($id) === $len) 
					{
						return $id;
					}
				}
			}
		}
	}



	/**
	 * Public URL of the folder holding the settings-screen QR previews.
	 *
	 * @return string Trailing-slashed URL.
	 */
	public function get_preview_qr_upload_url()
	{
		$sTPFWProfileIamgeFolder = 'tpfw/qr-preview';
		return trailingslashit(wp_upload_dir()['baseurl']).$sTPFWProfileIamgeFolder.'/';
	}



	/**
	 * Filesystem path of the folder holding the settings-screen QR previews.
	 *
	 * @return string Trailing-slashed path.
	 */
	public function get_preview_qr_upload_dir()
	{
		$sTPFWProfileIamgeFolder = 'tpfw/qr-preview';
		return trailingslashit(wp_upload_dir()['basedir']).$sTPFWProfileIamgeFolder.'/';
	}



	/**
	 * Public URL of the pass holder profile image folder.
	 *
	 * @return string Trailing-slashed URL.
	 */
	public function get_profile_image_upload_url()
	{
		$sTPFWProfileIamgeFolder = 'tpfw/profile-images';
		return trailingslashit(wp_upload_dir()['baseurl']).$sTPFWProfileIamgeFolder.'/';
	}
	/**
	 * URL of a pass holder's profile photo, or the shared placeholder.
	 *
	 * Same placeholder fallback as the My Account page and the printed pass PDF, but as a URL
	 * instead of a base64 data URI - this is going straight into a JSON API response.
	 *
	 * @param string $sNanoID           Pass nano id the image is named after.
	 * @param string $sProfileImageType File extension of the uploaded image; empty for none.
	 * @return string
	 */
	public function get_profile_photo_url($sNanoID, $sProfileImageType)
	{
		if(!empty($sProfileImageType))
		{
			return $this->get_profile_image_upload_url() . $sNanoID . '.' . $sProfileImageType;
		}
		return TPFW_PLUGIN_URL . 'images/avatar-placeholder.webp';
	}



	/**
	 * Filesystem path of the profile image folder, honouring the custom path in General Settings.
	 *
	 * @return string Trailing-slashed path.
	 */
	public function get_profile_image_upload_dir()
	{
		$settingsOptions = get_option('tpfw_general_settings_options');
		$sUploadBaseDir  = trailingslashit(wp_upload_dir()['basedir']);
		if(isset($settingsOptions['sProfileUploadPath']) && !empty($settingsOptions['sProfileUploadPath']) && $settingsOptions['sProfileUploadPath'] != "")
		{
			// Re-sanitised on the way out as well as on the way in. The settings screen already
			// strips this down to an allowlist, but a stored option is not a trusted source - it
			// can predate that validation or be written by anything else with DB access, and this
			// value is concatenated into a filesystem path.
			$sProfileUploadPath = preg_replace('#[^a-zA-Z0-9_\-/]#', '', (string)$settingsOptions['sProfileUploadPath']);
			$sProfileUploadPath = trim(str_replace('..', '', $sProfileUploadPath), '/');

			if($sProfileUploadPath !== '')
			{
				return $sUploadBaseDir.$sProfileUploadPath.'/';
			}
		}

		// Also the fallback when the configured path sanitises down to nothing.
		return $sUploadBaseDir.'tpfw/profile-images/';
	}

	

	/**
	 * Public URL of the ticket/pass QR code folder.
	 *
	 * @return string Trailing-slashed URL.
	 */
	public function get_qr_upload_url()
	{
		$sTPFWQRCodeFolder 		= 'tpfw/qr-codes';
		return trailingslashit(wp_upload_dir()['baseurl']).$sTPFWQRCodeFolder.'/';
	}



	/**
	 * Filesystem path of the ticket/pass QR code folder.
	 *
	 * @return string Trailing-slashed path.
	 */
	public function get_qr_upload_dir()
	{
		$sTPFWQRCodeFolder 		= 'tpfw/qr-codes';
		return trailingslashit(wp_upload_dir()['basedir']).$sTPFWQRCodeFolder.'/';
	}


	
	/**
	 * Public URL of the guest pass QR code folder.
	 *
	 * @return string Trailing-slashed URL.
	 */
	public function get_guest_upload_url()
	{
		$sTPFWQRCodeFolder 		= 'tpfw/qr-guest';
		return trailingslashit(wp_upload_dir()['baseurl']).$sTPFWQRCodeFolder.'/';
	}



	/**
	 * Filesystem path of the guest pass QR code folder.
	 *
	 * @return string Trailing-slashed path.
	 */
	public function get_guest_upload_dir()
	{
		$sWpContentDir          = trailingslashit(wp_upload_dir()['basedir']);
		$sTPFWQRCodeFolder 		= 'tpfw/qr-guest';
		return $sWpContentDir . $sTPFWQRCodeFolder . '/';
	}



	/**
	 * Public URL of the generated PDF folder.
	 *
	 * @return string Trailing-slashed URL.
	 */
	public function get_pdf_upload_url()
	{
		$sTPFWQRCodeFolder 		= 'tpfw/qr-pdf';
		return trailingslashit(wp_upload_dir()['baseurl']).$sTPFWQRCodeFolder.'/';
	}



	/**
	 * Filesystem path of the generated PDF folder.
	 *
	 * @return string Trailing-slashed path.
	 */
	public function get_pdf_upload_dir()
	{
		$sTPFWQRCodeFolder 		= 'tpfw/qr-pdf';
		return trailingslashit(wp_upload_dir()['basedir']).$sTPFWQRCodeFolder.'/';
	}
	/**
	 * Runs a check-in under a MySQL named lock keyed on the nano id.
	 *
	 * Every check-in below does: read the usage rows -> compare the count to max_uses (and the
	 * newest row to the cooldown) -> insert a usage row. Two scanners hitting the same nano_id at
	 * the same moment both read the old count, both pass the check, and both insert - so a
	 * single-use ticket admits two people, and the cooldown is bypassed the same way. That is
	 * exploitable on purpose: hand someone a screenshot of the QR and scan at two doors at once.
	 *
	 * A MySQL named lock keyed on the nano_id serialises the whole read-check-insert. It is
	 * per-code, so unrelated scans never wait on each other, and it needs no schema change and no
	 * transaction handling wrapped around wpdb (which would also have to cover the caller's
	 * queries to be correct).
	 *
	 * GET_LOCK returns '1' when held, '0' on timeout, and NULL if the server has no such function.
	 * Only '0' is a real conflict and rejects the scan; NULL means we could not lock at all, and a
	 * door that stops working is worse than the race, so that case proceeds exactly as before.
	 *
	 * @param wpdb     $wpdb      Database handle the check-in will use.
	 * @param string   $sNanoID   Code being checked in; the lock is keyed on it.
	 * @param callable $fnCheckin The *_locked() method to run while holding the lock.
	 * @return WP_REST_Response|array The check-in result, or a 202 when another scanner has it.
	 */
	public function with_checkin_lock($wpdb, $sNanoID, $fnCheckin)
	{
		$sLockName = 'tpfw_checkin_' . $sNanoID;
		$mLocked   = $wpdb->get_var($wpdb->prepare('SELECT GET_LOCK(%s, %d);', $sLockName, 5));

		if($mLocked === '0')
		{
			$aSettingsOptions = $this->get_api_settings_options();
			$aData = array(
				'sMessage'  => __('This code is already being checked in on another scanner. Try again in a moment.', 'tickets-passes-for-woocommerce'),
				'sHexColor' => $aSettingsOptions['status_202'],
			);
			return new WP_REST_Response($aData, 202);
		}

		// finally, not a plain call: if the check-in throws, the lock must still come off.
		// MySQL frees named locks when the connection drops, but wpdb can be running on a
		// persistent connection, where a leaked lock would wedge that one ticket for good.
		try
		{
			$mResult = call_user_func($fnCheckin);
		}
		finally
		{
			if($mLocked === '1')
			{
				$wpdb->get_var($wpdb->prepare('SELECT RELEASE_LOCK(%s);', $sLockName));
			}
		}

		return $mResult;
	}


	/**
	 * Checks a timeslot ticket in, serialised against concurrent scans.
	 *
	 * @param wpdb   $wpdb                  Database handle.
	 * @param object $oTimeslotTicketResult Row from the timeslot_tickets table.
	 * @param int    $iUserID               Scanner/admin performing the check-in.
	 * @param bool   $bManual               True to skip the validity-window check (admin screens).
	 * @return WP_REST_Response|array
	 */
	public function checkin_timeslot_ticket($wpdb, $oTimeslotTicketResult, $iUserID, $bManual = false)
	{
		$oSelf = $this;
		return $this->with_checkin_lock($wpdb, $oTimeslotTicketResult->nano_id, function() use ($oSelf, $wpdb, $oTimeslotTicketResult, $iUserID, $bManual) {
			return $oSelf->checkin_timeslot_ticket_locked($wpdb, $oTimeslotTicketResult, $iUserID, $bManual);
		});
	}


	/**
	 * The actual timeslot ticket check-in; call checkin_timeslot_ticket() instead.
	 *
	 * Validates the time window, the product type, the usage count against max_uses and the
	 * cooldown since the previous scan, then records a row in timeslot_tickets_stats. Public only
	 * so with_checkin_lock()'s closure can reach it.
	 *
	 * @param wpdb   $wpdb                  Database handle.
	 * @param object $oTimeslotTicketResult Row from the timeslot_tickets table.
	 * @param int    $iUserID               Scanner/admin performing the check-in.
	 * @param bool   $bManual               True to skip the validity-window check.
	 * @return WP_REST_Response|array Rejections are WP_REST_Response, success is a data array.
	 */
	public function checkin_timeslot_ticket_locked($wpdb, $oTimeslotTicketResult, $iUserID, $bManual = false)
	{
		$aSettingsOptions = $this->get_api_settings_options();
		if(!$bManual && (strtotime($oTimeslotTicketResult->valid_from) > current_time('timestamp') || current_time('timestamp') > strtotime($oTimeslotTicketResult->valid_to)))
		{
			$aData = array(
				'sMessage' => __('Timeslot Ticket is no longer valid. Ticket valid from', 'tickets-passes-for-woocommerce') . ': ' . $oTimeslotTicketResult->valid_from . ' -> ' . $oTimeslotTicketResult->valid_to,                        
				'sHexColor' => $aSettingsOptions['status_202'],
			);
			$response = new WP_REST_Response($aData, 401);        
			return $response;
		}
		
		
		$oProduct = wc_get_product($oTimeslotTicketResult->product_id);		
		if(!is_a($oProduct, 'TPFW_Product_Timeslot_Ticket'))
		{			
			$aData = array(
				'sMessage' => __('The scanned QR code, does not seem to be a ticket product', 'tickets-passes-for-woocommerce'),            
				'sHexColor' => $aSettingsOptions['status_406'],
			);
			$response = new WP_REST_Response($aData, 401);        
			return $response;
		}

		$oTimeslotTickeStatsPrepared = $wpdb->prepare(
			'SELECT * FROM %i WHERE nano_id_fk = %s AND deleted IS NULL ORDER BY id DESC;',
			array(
				$wpdb->prefix . 'tpfw_timeslot_tickets_stats',
				$oTimeslotTicketResult->nano_id,
			)
		);

		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- $oTimeslotTickeStatsPrepared is the return value of $wpdb->prepare() above.
		$aTimeslotTicketStatsResult = $wpdb->get_results($oTimeslotTickeStatsPrepared);
		if(!empty($aTimeslotTicketStatsResult) && count($aTimeslotTicketStatsResult) != 0 &&  count($aTimeslotTicketStatsResult) >= (int)$oTimeslotTicketResult->max_uses)
		{			
			$aData = array(
				'sMessage' => __('Ticket already reached the maximum uses', 'tickets-passes-for-woocommerce') . '('.$oTimeslotTicketResult->max_uses.')',            
				'sHexColor' => $aSettingsOptions['status_202'],
			);
			$response = new WP_REST_Response($aData, 401);        
			return $response;
		}

		// post meta always comes back as a string, so the old is_int() guard here was never
		// true and the cooldown simply never applied. The stats are ordered id DESC, so the
		// most recent check-in is [0] - array_slice(-1) took the OLDEST row instead.
		$_timeslot_ticket_cooldown_sec = (int)get_post_meta($oTimeslotTicketResult->product_id, '_tpfw_timeslot_ticket_cooldown_sec', true);
		if(!empty($aTimeslotTicketStatsResult) && $_timeslot_ticket_cooldown_sec > 0)
		{
			$iCooldownOver = strtotime($aTimeslotTicketStatsResult[0]->created) + $_timeslot_ticket_cooldown_sec;
			if($iCooldownOver > current_time('timestamp'))
			{
				$sDateTimeFormat = $this->get_datetime_format('datetime');
				$aData = array(
					'iCooldown' => $_timeslot_ticket_cooldown_sec,
					'iCooldownOver' => gmdate($sDateTimeFormat, $iCooldownOver),
					'sMessage' => __('Ticket currently on cooldown, after being used', 'tickets-passes-for-woocommerce'),
					'sHexColor' => $aSettingsOptions['status_202'],
				);
				$response = new WP_REST_Response($aData, 401);
				return $response;
			}
		}

		$oAddUsagePrepared = $wpdb->prepare(
			'INSERT INTO %i (nano_id_fk, user_id, created, updated)
			VALUES (%s, %d, %s, %s);',
			array(
				$wpdb->prefix . 'tpfw_timeslot_tickets_stats',             
				$oTimeslotTicketResult->nano_id,
				$iUserID,
				current_time('mysql'),
				current_time('mysql'),                
			)            
		);
		
		// $wpdb->insert_id keeps the id of the previous successful insert in this request, so
		// on failure it can still look valid - query() returning false is the real signal.
		// The message also indexed $oTimeslotTicketResult as an array, which is an object.
		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- $oAddUsagePrepared is the return value of $wpdb->prepare() above.
		if($wpdb->query($oAddUsagePrepared) === false)
		{
			$aData = array(
				'sMessage' => __('Unable to correctly checkin/adjust the usage', 'tickets-passes-for-woocommerce') . ' ('.$oTimeslotTicketResult->max_uses.')',
				'sHexColor' => $aSettingsOptions['status_406'],
			);
			$response = new WP_REST_Response($aData, 401);
			return $response;
		}
			
		return $aData = array(									
			'sMessage'      => __('Ticket Valid and checked in', 'tickets-passes-for-woocommerce'),
			'ticket'        => $oTimeslotTicketResult,
			'max_uses'      => $oTimeslotTicketResult->max_uses,
			'valid_from'    => $oTimeslotTicketResult->valid_from,
			'valid_to'      => $oTimeslotTicketResult->valid_to,
			'sHexColor'     => $aSettingsOptions['status_200'],
		);
	}

	/**
	 * Checks a pass (or guest pass) in, serialised against concurrent scans.
	 *
	 * @param wpdb   $wpdb       Database handle.
	 * @param object $oPassResult Row from the pass table.
	 * @param int    $iUserID     Scanner/admin performing the check-in.
	 * @param bool   $bManual     True to skip the validity-window check (admin screens).
	 * @return WP_REST_Response|array
	 */
	public function checkin_pass($wpdb, $oPassResult, $iUserID, $bManual = false)
	{
		$oSelf = $this;
		return $this->with_checkin_lock($wpdb, $oPassResult->nano_id, function() use ($oSelf, $wpdb, $oPassResult, $iUserID, $bManual) {
			return $oSelf->checkin_pass_locked($wpdb, $oPassResult, $iUserID, $bManual);
		});
	}


	/**
	 * The actual pass check-in; call checkin_pass() instead.
	 *
	 * Validates the time window, the product type, the usage count against max_uses and the
	 * cooldown since the previous scan, then records a row in pass_stats. Public only so
	 * with_checkin_lock()'s closure can reach it.
	 *
	 * @param wpdb   $wpdb        Database handle.
	 * @param object $oPassResult Row from the pass table.
	 * @param int    $iUserID     Scanner/admin performing the check-in.
	 * @param bool   $bManual     True to skip the validity-window check.
	 * @return WP_REST_Response|array Rejections are WP_REST_Response, success is a data array.
	 */
	public function checkin_pass_locked($wpdb, $oPassResult, $iUserID, $bManual = false)
	{
		$aSettingsOptions = $this->get_api_settings_options();
		if(!$bManual && (strtotime($oPassResult->valid_from) > current_time('timestamp') || current_time('timestamp') > strtotime($oPassResult->valid_to)))
		{
			$aData = array(
				'sMessage' => __('The pass is no longer valid. The pass is valid from', 'tickets-passes-for-woocommerce') . ': ' . $oPassResult->valid_from . ' -> ' . $oPassResult->valid_to,
				'sHexColor'    => $aSettingsOptions['status_202'],
			);
			$response = new WP_REST_Response($aData, 202);        
			return $response;
		}

		$oPassStatsPrepared = $wpdb->prepare(
			'SELECT * FROM %i WHERE nano_id_fk = %s AND deleted IS NULL ORDER BY id DESC;',
			array(
				$wpdb->prefix . 'tpfw_pass_stats',
				$oPassResult->nano_id,
			)
		);

		$oProduct = wc_get_product($oPassResult->product_id);		
		if(!is_a($oProduct, 'TPFW_Product_Pass'))
		{			
			$aData = array(
				'sMessage' => __('The scanned QR code, does not seem to be a pass product', 'tickets-passes-for-woocommerce'),            
				'sHexColor'    => $aSettingsOptions['status_406'],
			);
			$response = new WP_REST_Response($aData, 401);        
			return $response;
		}

		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- $oPassStatsPrepared is the return value of $wpdb->prepare() above.
		$aPassStatsResult = $wpdb->get_results($oPassStatsPrepared);
		if(!empty($aPassStatsResult) && count($aPassStatsResult) != 0 &&  count($aPassStatsResult) >= (int)$oPassResult->max_uses)
		{			
			$aData = array(
				'sMessage' => __('Pass already reached the maximum uses', 'tickets-passes-for-woocommerce') . '('.$oPassResult->max_uses.')',            
				'sHexColor'    => $aSettingsOptions['status_202'],
			);
			$response = new WP_REST_Response($aData, 202);        
			return $response;
		}

		// See checkin_timeslot_ticket() - same string-vs-int and oldest-vs-newest fixes.
		$_pass_cooldown_sec = (int)get_post_meta($oPassResult->product_id, '_tpfw_pass_cooldown_sec', true);
		if(!empty($aPassStatsResult) && $_pass_cooldown_sec > 0)
		{
			$iCooldownOver = strtotime($aPassStatsResult[0]->created) + $_pass_cooldown_sec;
			if($iCooldownOver > current_time('timestamp'))
			{
				$sDateTimeFormat = $this->get_datetime_format('datetime');
				$aData = array(
					'iCooldown'     => $_pass_cooldown_sec,
					'iCooldownOver' => gmdate($sDateTimeFormat, $iCooldownOver),
					'sMessage'      => __('Pass currently on cooldown, after being used', 'tickets-passes-for-woocommerce'),
					'sHexColor'    => $aSettingsOptions['status_202'],
				);
				$response = new WP_REST_Response($aData, 202);
				return $response;
			}
		}


		$oAddUsagePrepared = $wpdb->prepare(
			'INSERT INTO %i (nano_id_fk, user_id, created, updated)
			VALUES (%s, %d, %s, %s);',
			array(
				$wpdb->prefix . 'tpfw_pass_stats',             
				$oPassResult->nano_id,
				$iUserID,
				current_time('mysql'),
				current_time('mysql'),                
			)            
		);
		
		// See checkin_timeslot_ticket() - $aTicketResult does not even exist in this scope.
		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- $oAddUsagePrepared is the return value of $wpdb->prepare() above.
		if($wpdb->query($oAddUsagePrepared) === false)
		{
			$aData = array(
				'sMessage' => __('Unable to correctly checkin/adjust the usage', 'tickets-passes-for-woocommerce') . ' ('.$oPassResult->max_uses.')',
				'sHexColor'    => $aSettingsOptions['status_406'],
			);
			$response = new WP_REST_Response($aData, 401);
			return $response;
		}

		$_pass_guest_pass_enable         = get_post_meta($oPassResult->product_id, '_tpfw_pass_guest_pass_enable', true);
		$_pass_guest_pass_valid_duration = (int)get_post_meta($oPassResult->product_id, '_tpfw_pass_guest_pass_valid_duration', true);
		
		if($_pass_guest_pass_enable == 'yes' && !empty($_pass_guest_pass_valid_duration) && $_pass_guest_pass_valid_duration != "")
		{
			$sGuestPassStatisticUpdateSQL 		= $wpdb->prepare('	UPDATE %i
																SET valid_from = %s, valid_to = %s, updated = %s
																WHERE deleted IS NULL AND parent_nano_id_fk = %s', $wpdb->prefix . 'tpfw_pass', current_time('mysql'), gmdate('Y-m-d H:i:s', (current_time('timestamp')+$_pass_guest_pass_valid_duration)), current_time('mysql'), $oPassResult->nano_id);
			// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- $sGuestPassStatisticUpdateSQL is the return value of $wpdb->prepare() above.
			$wpdb->get_results($sGuestPassStatisticUpdateSQL);			
		}		
			
		return $aData = array(
			'sMessage'      => __('Pass Valid and checked in', 'tickets-passes-for-woocommerce'),
			'ticket'        => $oPassResult,
			'valid_from'    => $oPassResult->valid_from,
			'valid_to'      => $oPassResult->valid_to,
			'sPhotoURL'     => $this->get_profile_photo_url($oPassResult->nano_id, $oPassResult->profile_image_type),
			'sHexColor'     => $aSettingsOptions['status_200'],
		);
	}



	/**
	 * Checks a ticket in, serialised against concurrent scans.
	 *
	 * @param wpdb   $wpdb          Database handle.
	 * @param object $oTicketResult Row from the tickets table.
	 * @param int    $iUserID       Scanner/admin performing the check-in.
	 * @param bool   $bManual       True to skip the validity-window check (admin screens).
	 * @return WP_REST_Response|array
	 */
	public function checkin_ticket($wpdb, $oTicketResult, $iUserID, $bManual = false)
	{
		$oSelf = $this;
		return $this->with_checkin_lock($wpdb, $oTicketResult->nano_id, function() use ($oSelf, $wpdb, $oTicketResult, $iUserID, $bManual) {
			return $oSelf->checkin_ticket_locked($wpdb, $oTicketResult, $iUserID, $bManual);
		});
	}


	/**
	 * The actual ticket check-in; call checkin_ticket() instead.
	 *
	 * Validates the time window, the product type, the usage count against max_uses and the
	 * cooldown since the previous scan, then records a row in tickets_stats. Public only so
	 * with_checkin_lock()'s closure can reach it.
	 *
	 * @param wpdb   $wpdb          Database handle.
	 * @param object $oTicketResult Row from the tickets table.
	 * @param int    $iUserID       Scanner/admin performing the check-in.
	 * @param bool   $bManual       True to skip the validity-window check.
	 * @return WP_REST_Response|array Rejections are WP_REST_Response, success is a data array.
	 */
	public function checkin_ticket_locked($wpdb, $oTicketResult, $iUserID, $bManual = false)
	{
		$aSettingsOptions = $this->get_api_settings_options();
		if(!$bManual && (strtotime($oTicketResult->valid_from) > current_time('timestamp') || current_time('timestamp') > strtotime($oTicketResult->valid_to)))
		{
			$aData = array(
				'sMessage' => __('Ticket is no longer valid. Ticket valid from', 'tickets-passes-for-woocommerce') . ': ' . $oTicketResult->valid_from . ' -> ' . $oTicketResult->valid_to,                        
				'sHexColor' => $aSettingsOptions['status_202'],
			);
			$response = new WP_REST_Response($aData, 401);        
			return $response;
		}
		
		$oTickeStatsPrepared = $wpdb->prepare(
			'SELECT * FROM %i WHERE nano_id_fk = %s AND deleted IS NULL ORDER BY id DESC;',
			array(
				$wpdb->prefix . 'tpfw_tickets_stats',
				$oTicketResult->nano_id,
			)
		);

		$oProduct = wc_get_product($oTicketResult->product_id);		
		if(!is_a($oProduct, 'TPFW_Product_Ticket'))
		{			
			$aData = array(
				'sMessage' => __('The scanned QR code, does not seem to be a ticket product', 'tickets-passes-for-woocommerce'),            
				'sHexColor' => $aSettingsOptions['status_406'],
			);
			$response = new WP_REST_Response($aData, 401);        
			return $response;
		}

		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- $oTickeStatsPrepared is the return value of $wpdb->prepare() above.
		$aTicketStatsResult = $wpdb->get_results($oTickeStatsPrepared);
		if(!empty($aTicketStatsResult) && count($aTicketStatsResult) != 0 &&  count($aTicketStatsResult) >= (int)$oTicketResult->max_uses)
		{			
			$aData = array(
				'sMessage' => __('Ticket already reached the maximum uses', 'tickets-passes-for-woocommerce') . '('.$oTicketResult->max_uses.')',            
				'sHexColor' => $aSettingsOptions['status_202'],
			);
			$response = new WP_REST_Response($aData, 401);        
			return $response;
		}

		// See checkin_timeslot_ticket() - same string-vs-int and oldest-vs-newest fixes.
		$_ticket_cooldown_sec = (int)get_post_meta($oTicketResult->product_id, '_tpfw_ticket_cooldown_sec', true);
		if(!empty($aTicketStatsResult) && $_ticket_cooldown_sec > 0)
		{
			$iCooldownOver = strtotime($aTicketStatsResult[0]->created) + $_ticket_cooldown_sec;
			if($iCooldownOver > current_time('timestamp'))
			{
				$sDateTimeFormat = $this->get_datetime_format('datetime');
				$aData = array(
					'iCooldown' => $_ticket_cooldown_sec,
					'iCooldownOver' => gmdate($sDateTimeFormat, $iCooldownOver),
					'sMessage' => __('Ticket currently on cooldown, after being used', 'tickets-passes-for-woocommerce'),
					'sHexColor' => $aSettingsOptions['status_202'],
				);
				$response = new WP_REST_Response($aData, 401);
				return $response;
			}
		}

		$oAddUsagePrepared = $wpdb->prepare(
			'INSERT INTO %i (nano_id_fk, user_id, created, updated)
			VALUES (%s, %d, %s, %s);',
			array(
				$wpdb->prefix . 'tpfw_tickets_stats',             
				$oTicketResult->nano_id,
				$iUserID,
				current_time('mysql'),
				current_time('mysql'),                
			)            
		);
		
		// See checkin_timeslot_ticket() - $aTicketResult is the stats array, not the ticket.
		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- $oAddUsagePrepared is the return value of $wpdb->prepare() above.
		if($wpdb->query($oAddUsagePrepared) === false)
		{
			$aData = array(
				'sMessage' => __('Unable to correctly checkin/adjust the usage', 'tickets-passes-for-woocommerce') . ' ('.$oTicketResult->max_uses.')',
				'sHexColor' => $aSettingsOptions['status_406'],
			);
			$response = new WP_REST_Response($aData, 401);
			return $response;
		}
			
		return $aData = array(									
			'sMessage'      => __('Ticket Valid and checked in', 'tickets-passes-for-woocommerce'),
			'ticket'        => $oTicketResult,
			'max_uses'      => $oTicketResult->max_uses,
			'valid_from'    => $oTicketResult->valid_from,
			'valid_to'      => $oTicketResult->valid_to,
			'sHexColor'     => $aSettingsOptions['status_200'],
		);
	}

	/**
	 * Tops up the concrete timeslots generated from each recurring series.
	 *
	 * Runs both from cron (no argument - every series whose end date is still ahead and that has
	 * not been touched in the last 30 minutes) and from the admin "force create" button for one
	 * series. Each series is filled forward to the product's configured number of future weeks,
	 * never past the series end date, and manually created slots are left out of the count.
	 *
	 * @param string|int|null $sRecurringTimeslotID Series to fill, or null for the cron sweep.
	 * @return void
	 */
	public function create_recurring_timeslots($sRecurringTimeslotID = NULL)
	{
		global $wpdb;
		$sTimeslotTableName           = $wpdb->prefix . "tpfw_timeslots";
		$sRecurringTimeslotsTableName = $wpdb->prefix.'tpfw_timeslots_recurring';
		$sCurrentDatetime             = current_time('mysql');
		if($sRecurringTimeslotID == NULL)
		{
			$sRecurringTimeslotsSQL       = $wpdb->prepare('	SELECT * FROM %i				
																WHERE deleted IS NULL AND end >= %s AND updated <= %s;', $sRecurringTimeslotsTableName, 
															current_time('Y-m-d'),
															gmdate('Y-m-d H:i:s', strtotime('-30 minutes', current_time('timestamp')))				
			);  
		}
		else
		{
			// This is the "force create children for THIS recurring timeslot" path - "id <= %s"
			// silently rebuilt every recurring timeslot with a lower id as well.
			$sRecurringTimeslotsSQL       = $wpdb->prepare('	SELECT * FROM %i
																WHERE deleted IS NULL AND end >= %s AND id = %d;', $sRecurringTimeslotsTableName,
															current_time('Y-m-d'),
															(int)$sRecurringTimeslotID
			);
		}
		                                            
		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- $sRecurringTimeslotsSQL is the return value of $wpdb->prepare() above.
		$aRecurringTimeslotsResult = $wpdb->get_results($sRecurringTimeslotsSQL);

		if(!empty($aRecurringTimeslotsResult))
		{
			foreach($aRecurringTimeslotsResult as $iRecurringTimeslotKey => $oRecurringTimeslot)
			{
				$_timeslot_ticket_recurring_enable = get_post_meta($oRecurringTimeslot->product_id, '_tpfw_timeslot_ticket_recurring_enable', true); 
				if($_timeslot_ticket_recurring_enable != 'yes') continue;
				
				$_timeslot_ticket_recurring_future = (int)get_post_meta($oRecurringTimeslot->product_id, '_tpfw_timeslot_ticket_recurring_future', true);
				if($_timeslot_ticket_recurring_future === NULL || $_timeslot_ticket_recurring_future == "") continue;

				// start/end already carry a datetime (e.g. "2027-08-11 00:00:00") - appending
				// slot_start/slot_end onto them (as this used to do) built an unparsable string
				// like "2027-08-11 00:00:00 00:00:00", so strtotime() silently returned false
				// for every candidate slot and the continue guards below always fired. Strip
				// start/end down to just the date before pairing them with a slot time.
				$sRecurringStartDate = gmdate('Y-m-d', strtotime($oRecurringTimeslot->start));
				$sRecurringEndDate   = gmdate('Y-m-d', strtotime($oRecurringTimeslot->end));
				$iSlotDurationSec    = strtotime($sRecurringStartDate . ' ' . $oRecurringTimeslot->slot_end) - strtotime($sRecurringStartDate . ' ' . $oRecurringTimeslot->slot_start);

				$sRecurringChildTimeslotsSQL = $wpdb->prepare('	SELECT * FROM %i
															WHERE deleted IS NULL AND manual = 0 AND timeslot_recurring_id_fk = %s
															ORDER BY start DESC', $sTimeslotTableName, 
						$oRecurringTimeslot->id
				);       
				// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- $sRecurringChildTimeslotsSQL is the return value of $wpdb->prepare() above.
				$aRecurringChildTimeslotsResult = $wpdb->get_results($sRecurringChildTimeslotsSQL);				
				if(empty($aRecurringChildTimeslotsResult) || !isset($aRecurringChildTimeslotsResult))
				{				
					for ($x = 0; $x < $_timeslot_ticket_recurring_future; $x++)
					{
						$iFutureTimeslot = strtotime($sRecurringStartDate . ' ' . $oRecurringTimeslot->slot_start . ' +'. $x .' weeks');
						if($iFutureTimeslot >= strtotime($sRecurringEndDate)) continue;
						if($iFutureTimeslot > strtotime(gmdate('Y-m-d', strtotime($oRecurringTimeslot->start . ' +'. $_timeslot_ticket_recurring_future .' weeks')))) continue;

						$sCreateFutureTimeslotPrepared = $wpdb->prepare(
						'INSERT INTO %i (id, product_id, user_id, start, end, available_slots, timeslot_recurring_id_fk, created, updated)
															VALUES (%s, %d, %d, %s, %s, %d, %s, %s, %s);',
						array(
				$sTimeslotTableName,
								$this->generateNanoId(),
								$oRecurringTimeslot->product_id,
								$oRecurringTimeslot->user_id,
								gmdate('Y-m-d H:i:s', $iFutureTimeslot),
								gmdate('Y-m-d H:i:s', $iFutureTimeslot + $iSlotDurationSec),
								$oRecurringTimeslot->available_slots,
								$oRecurringTimeslot->id,								
								$sCurrentDatetime, 
								$sCurrentDatetime
							)            
						);       
						// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- $sCreateFutureTimeslotPrepared is the return value of $wpdb->prepare() above.
						$wpdb->query($sCreateFutureTimeslotPrepared);  											
					}					  
				}
				else
				{		
					if(count($aRecurringChildTimeslotsResult) < $_timeslot_ticket_recurring_future)
					{
						for ($x = 1; $x <= ($_timeslot_ticket_recurring_future-count($aRecurringChildTimeslotsResult)); $x++) 
						{							
							$iFutureTimeslot = strtotime($aRecurringChildTimeslotsResult[0]->start . ' +'. $x .' weeks');
							if($iFutureTimeslot >= strtotime($sRecurringEndDate)) continue;
							if($iFutureTimeslot > strtotime(gmdate('Y-m-d', strtotime($oRecurringTimeslot->start . ' +'. $_timeslot_ticket_recurring_future .' weeks')))) continue;
							$sCreateFutureTimeslotPrepared = $wpdb->prepare(
								'INSERT INTO %i (id, product_id, user_id, start, end, available_slots, timeslot_recurring_id_fk, created, updated)
																		VALUES (%s, %d, %d, %s, %s, %d, %s, %s, %s);',
								array(
				$sTimeslotTableName,
										$this->generateNanoId(),
										$oRecurringTimeslot->product_id,
										$oRecurringTimeslot->user_id,
										gmdate('Y-m-d H:i:s', $iFutureTimeslot),
										gmdate('Y-m-d H:i:s', $iFutureTimeslot + $iSlotDurationSec),
										$oRecurringTimeslot->available_slots,
										$oRecurringTimeslot->id,																		
										$sCurrentDatetime, 
										$sCurrentDatetime
									)            
								);       							
							// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- $sCreateFutureTimeslotPrepared is the return value of $wpdb->prepare() above.
							$wpdb->query($sCreateFutureTimeslotPrepared);  
						}
					}
				}			
			}
		}
	}

	

	/**
	 * Clears every recorded check-in for a timeslot ticket so it becomes unused again.
	 *
	 * Soft-deletes the rows in timeslot_tickets_stats rather than removing them, notes the reset
	 * on the order when the order still exists, and leaves the nano id and QR image untouched so
	 * the customer's existing ticket keeps working.
	 *
	 * @param string $sNanoID Timeslot ticket nano id.
	 * @return array bSuccess and sMessage.
	 */
	public function reset_timeslot_ticket($sNanoID)
	{
		if(!isset($sNanoID) || empty($sNanoID) || $sNanoID == "")
		{
			return array(
				'bSuccess'  => false,
				'sMessage' => __('Timeslot Nano ID seems to be empty', 'tickets-passes-for-woocommerce'),
			);
		}

		global $wpdb;
		$sTicketTableName           = $wpdb->prefix . "tpfw_timeslot_tickets";
		$sTicketStatisticTableName  = $wpdb->prefix . "tpfw_timeslot_tickets_stats";
		$sTimeslotTicketExistSQL    = $wpdb->prepare('	SELECT * FROM %i												
														WHERE nano_id = %s LIMIT 1', $sTicketTableName, $sNanoID);
		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- $sTimeslotTicketExistSQL is the return value of $wpdb->prepare() above.
		$aTimeslotTicketExistResult = $wpdb->get_results($sTimeslotTicketExistSQL);
		if(empty($aTimeslotTicketExistResult))
		{
			return array(
				'bSuccess'  => false,
				'sMessage' => __('Timeslot Ticket with given Nano ID does not seem to exist', 'tickets-passes-for-woocommerce'),
			);
		}
		$oTimeslotTicketExistResult = $aTimeslotTicketExistResult[0];
		
		$iProductID   = (int)$oTimeslotTicketExistResult->product_id;		
		$iOrderID     = (int)$oTimeslotTicketExistResult->order_id;		
		$oOrder       = wc_get_order($iOrderID);		
		// wc_get_order() returns false when the order has since been deleted. The ticket/pass
		// rows still have to be reset or cancelled in that case, so skip the order bookkeeping
		// rather than fatalling on it.
		if($oOrder && !empty($oOrder->get_items()))
		{			
			foreach($oOrder->get_items() as $iOrderLineKey => $oOrderLine)
			{								
				if($oOrderLine->get_id() == (int)$oTimeslotTicketExistResult->order_line_id)
				{
					$aTempTicketMetaData = array();
					if(!empty($oOrderLine->get_meta_data()))
					{
						foreach($oOrderLine->get_meta_data() as $iMetaKey => $aMetaData)
						{
							if($aMetaData->value == $sNanoID)
							{
								break 2;
							}
							if(str_contains($aMetaData->key, 'tpfw_ticket_id_') || str_contains($aMetaData->key, 'tpfw_timeslot_ticket_id_')) 
							{		
								$aTempTicketMetaData[] = $aMetaData->value;														
							}
						}												
					}
					$oOrderLine->add_meta_data(('tpfw_ticket_id_'.(count($aTempTicketMetaData)+1)), $sNanoID);						
					$oOrderLine->save();
					
					$oOrder->add_order_note(__('Timeslot Ticket with ID', 'tickets-passes-for-woocommerce') . ', ' .$sNanoID . ' - ' . __('has been reset', 'tickets-passes-for-woocommerce'));
					$oOrder->save();
				}
			}
		}
		
		$sCurrentDatetime 			= current_time('mysql');
		$sUpdateTicketSQL 		= $wpdb->prepare('	UPDATE %i
													SET deleted = null, updated = %s
													WHERE nano_id = %s', $sTicketTableName, $sCurrentDatetime, $sNanoID);
		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- $sUpdateTicketSQL is the return value of $wpdb->prepare() above.
		$wpdb->get_results($sUpdateTicketSQL);
		
		$sTicketStatisticDeleteSQL 		= $wpdb->prepare('	DELETE FROM %i															
															WHERE nano_id_fk = %s', $sTicketStatisticTableName, $sNanoID);
		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- $sTicketStatisticDeleteSQL is the return value of $wpdb->prepare() above.
		$wpdb->get_results($sTicketStatisticDeleteSQL);

        $sTimeslotLogoImageDir = null;
		$_timeslot_qr_logo_id  = get_post_meta($iProductID, '_tpfw_timeslot_qr_logo_id', true);
		if($_timeslot_qr_logo_id != null && $_timeslot_qr_logo_id != "" && $_timeslot_qr_logo_id > 0)
		{
			$sTimeslotLogoImageDir = get_attached_file($_timeslot_qr_logo_id, 'medium');	                
			if(!file_exists($sTimeslotLogoImageDir))
			{
				$sTimeslotLogoImageDir = null;
			}
		}          

		$sTimeslotQRBackgroundHexColor = '#000000';
        if(get_post_meta($iProductID, '_tpfw_timeslot_qr_background_color', true) != NULL && get_post_meta($iProductID, '_tpfw_timeslot_qr_background_color', true) != "")
        {
			$sTimeslotQRBackgroundHexColor = get_post_meta($iProductID, '_tpfw_timeslot_qr_background_color', true);    
        }
		
		$sTimeslotQRForegroundHexColor = '#FFFFFF';
        if(get_post_meta($iProductID, '_tpfw_timeslot_qr_foreground_color', true) != NULL && get_post_meta($iProductID, '_tpfw_timeslot_qr_foreground_color', true) != "")
        {
			$sTimeslotQRForegroundHexColor = get_post_meta($iProductID, '_tpfw_timeslot_qr_foreground_color', true);    
        }
		
		$sTimeslotQRLabelHexColor      = '#000000';
        if(get_post_meta($iProductID, '_tpfw_timeslot_qr_label_color', true) != NULL && get_post_meta($iProductID, '_tpfw_timeslot_qr_label_color', true) != "")
        {
			$sTimeslotQRLabelHexColor = get_post_meta($iProductID, '_tpfw_timeslot_qr_label_color', true);    
        }
		
		$sTimeslotQRText               = "";
        if(get_post_meta($iProductID, '_tpfw_timeslot_qr_label_text', true) != NULL && get_post_meta($iProductID, '_tpfw_timeslot_qr_label_text', true) != "")
        {
            $sTimeslotQRText = get_post_meta($iProductID, '_tpfw_timeslot_qr_label_text', true);    
        }
						
		$this->create_qr_code(
			get_rest_url().'tpfw/v1/scanner/checkin/'.$sNanoID, 
			300, 
			10, 
			$sTimeslotQRText, 
			$sTimeslotLogoImageDir, 
			$this->hex_to_color($sTimeslotQRBackgroundHexColor), 
			$this->hex_to_color($sTimeslotQRForegroundHexColor), 
			$this->hex_to_color($sTimeslotQRLabelHexColor), 
			'qr',
			$sNanoID,
		);

		return array(
			'bSuccess'  => true,
			'sMessage' => __('Timeslot Ticket with ID', 'tickets-passes-for-woocommerce') . ', ' .$sNanoID . ', ' . __('has been reset', 'tickets-passes-for-woocommerce'),
		);
	}



	/**
	 * Cancels a timeslot ticket: soft-deletes the row, removes the QR image and notes the order.
	 *
	 * @param string $sNanoID Timeslot ticket nano id.
	 * @return array bStatus/bSuccess and sMessage.
	 */
	public function cancel_timeslot_ticket($sNanoID)
	{
		if(!isset($sNanoID) || empty($sNanoID) || $sNanoID == "")
		{
			return array(
				'bSuccess'  => false,
				'sMessage' => __('Timeslot Nano ID seems to be empty', 'tickets-passes-for-woocommerce'),
			);
		}
	
		global $wpdb;
		$sTicketTableName           = $wpdb->prefix . "tpfw_timeslot_tickets";
		$sTicketStatisticTableName  = $wpdb->prefix . "tpfw_timeslot_tickets_stats";
		$sTimeslotTicketExistSQL    = $wpdb->prepare('	SELECT * FROM %i												
														WHERE nano_id = %s LIMIT 1', $sTicketTableName, $sNanoID);
		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- $sTimeslotTicketExistSQL is the return value of $wpdb->prepare() above.
		$aTimeslotTicketExistResult = $wpdb->get_results($sTimeslotTicketExistSQL);
		if(empty($aTimeslotTicketExistResult))
		{
			return array(
				'bSuccess'  => false,
				'sMessage' => __('Timeslot Ticket with given Nano ID does not seem to exist', 'tickets-passes-for-woocommerce'),
			);
		}
		$oTimeslotTicketExistResult = $aTimeslotTicketExistResult[0];
		
		$iOrderID     = (int)$oTimeslotTicketExistResult->order_id;
		$iOrderlineID = (int)$oTimeslotTicketExistResult->order_line_id;	
		$oOrder       = wc_get_order($iOrderID);
		// wc_get_order() returns false when the order has since been deleted. The ticket/pass
		// rows still have to be reset or cancelled in that case, so skip the order bookkeeping
		// rather than fatalling on it.
		if($oOrder && !empty($oOrder->get_items()))
		{
			foreach($oOrder->get_items() as $iOrderLineKey => $oOrderLine)
			{				
				if($oOrderLine->get_id() == $iOrderlineID)
				{
					if(!empty($oOrderLine->get_meta_data()))
					{
						$aTempTicketMetaData = array();
						foreach($oOrderLine->get_meta_data() as $iMetaKey => $aMetaData)
						{
							if(str_contains($aMetaData->key, 'tpfw_ticket_id_') || str_contains($aMetaData->key, 'tpfw_timeslot_ticket_id_')) 
							{								
								if($sNanoID != $aMetaData->value)
								{
									$aTempTicketMetaData[] = $aMetaData->value;
								}
								$oOrderLine->delete_meta_data($aMetaData->key);
							}
						}
						$oOrderLine->save();
						if(empty($aTempTicketMetaData)) continue;
						foreach($aTempTicketMetaData as $iMetaDataKey => $sTicketNanoID)
						{
							$oOrderLine->add_meta_data(('tpfw_ticket_id_'.($iMetaDataKey+1)), $sTicketNanoID);
						}					
						$oOrderLine->save();	
					}
					
					$oOrder->add_order_note(__('Cancelled Timeslot Ticket with Nano ID', 'tickets-passes-for-woocommerce') . ': ' . $sNanoID);
					$oOrder->save();
				}
			}
		}
		
		$sCurrentDatetime 				= current_time('mysql');
		$sUpdateTicketSQL 				= $wpdb->prepare('	UPDATE %i
															SET deleted = %s, updated = %s
															WHERE nano_id = %s', $sTicketTableName, $sCurrentDatetime, $sCurrentDatetime, $sNanoID);
		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- $sUpdateTicketSQL is the return value of $wpdb->prepare() above.
		$wpdb->get_results($sUpdateTicketSQL);
	
		$sTicketStatisticUpdateSQL 		= $wpdb->prepare('	UPDATE %i
															SET deleted = %s, updated = %s
															WHERE nano_id_fk = %s', $sTicketStatisticTableName, $sCurrentDatetime, $sCurrentDatetime, $sNanoID);
		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- $sTicketStatisticUpdateSQL is the return value of $wpdb->prepare() above.
		$wpdb->get_results($sTicketStatisticUpdateSQL);
	
		$this->delete_qr_code($sNanoID);
	
		return array(
			'bSuccess'  => true,
			'sMessage' => __('Cancelled Timeslot Ticket with Nano ID', 'tickets-passes-for-woocommerce') . ': ' . $sNanoID,
		);
	}

	/**
	 * Clears every recorded check-in for a ticket so it becomes unused again.
	 *
	 * @param string $sNanoID Ticket nano id.
	 * @return array bSuccess and sMessage.
	 */
	public function reset_ticket($sNanoID)
	{
		if(!isset($sNanoID) || empty($sNanoID) || $sNanoID == "")
		{
			return array(
				'bSuccess'  => false,
				'sMessage' => __('Ticket Nano ID seems to be empty', 'tickets-passes-for-woocommerce'),
			);
		}

		global $wpdb;
		$sTicketTableName           = $wpdb->prefix . "tpfw_tickets";
		$sTicketStatisticTableName  = $wpdb->prefix . "tpfw_tickets_stats";
		$sTicketExistSQL    = $wpdb->prepare('	SELECT * FROM %i												
														WHERE nano_id = %s LIMIT 1', $sTicketTableName, $sNanoID);
		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- $sTicketExistSQL is the return value of $wpdb->prepare() above.
		$aTicketExistResult = $wpdb->get_results($sTicketExistSQL);
		if(empty($aTicketExistResult))
		{
			return array(
				'bSuccess'  => false,
				'sMessage' => __('Ticket with given Nano ID does not seem to exist', 'tickets-passes-for-woocommerce'),
			);
		}
		$oTicketExistResult = $aTicketExistResult[0];
		
		$iProductID   = (int)$oTicketExistResult->product_id;		
		$iOrderID     = (int)$oTicketExistResult->order_id;		
		$oOrder       = wc_get_order($iOrderID);
		// wc_get_order() returns false when the order has since been deleted. The ticket/pass
		// rows still have to be reset or cancelled in that case, so skip the order bookkeeping
		// rather than fatalling on it.
		if($oOrder && !empty($oOrder->get_items()))
		{			
			foreach($oOrder->get_items() as $iOrderLineKey => $oOrderLine)
			{								
				if($oOrderLine->get_id() == (int)$oTicketExistResult->order_line_id)
				{
					$aTempTicketMetaData = array();
					if(!empty($oOrderLine->get_meta_data()))
					{
						foreach($oOrderLine->get_meta_data() as $iMetaKey => $aMetaData)
						{
							if($aMetaData->value == $sNanoID)
							{
								break 2;
							}
							if(str_contains($aMetaData->key, 'tpfw_ticket_id_') || str_contains($aMetaData->key, 'tpfw_timeslot_ticket_id_')) 
							{		
								$aTempTicketMetaData[] = $aMetaData->value;														
							}
						}												
					}
					$oOrderLine->add_meta_data(('tpfw_ticket_id_'.(count($aTempTicketMetaData)+1)), $sNanoID);						
					$oOrderLine->save();
					
					$oOrder->add_order_note(__('Ticket with ID', 'tickets-passes-for-woocommerce') . ', ' . $sNanoID . ', ' . __('has been reset', 'tickets-passes-for-woocommerce'));
					$oOrder->save();
				}
			}
		}
		
		$sCurrentDatetime 					= current_time('mysql');
		$sUpdateTicketSQL 					= $wpdb->prepare('	UPDATE %i
																SET deleted = null, updated = %s
																WHERE nano_id = %s', $sTicketTableName, $sCurrentDatetime, $sNanoID);
		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- $sUpdateTicketSQL is the return value of $wpdb->prepare() above.
		$wpdb->get_results($sUpdateTicketSQL);
		
		$sTicketStatisticDeleteSQL 			= $wpdb->prepare('	DELETE FROM %i															
																WHERE nano_id_fk = %s', $sTicketStatisticTableName, $sNanoID);
		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- $sTicketStatisticDeleteSQL is the return value of $wpdb->prepare() above.
		$wpdb->get_results($sTicketStatisticDeleteSQL);

        $sTicketLogoImageDir 	 = null;
		$_ticket_qr_logo_id  = get_post_meta($iProductID, '_tpfw_ticket_qr_logo_id', true);
		if($_ticket_qr_logo_id != null && $_ticket_qr_logo_id != "" && $_ticket_qr_logo_id > 0)
		{
			$sTicketLogoImageDir = get_attached_file($_ticket_qr_logo_id, 'medium');	                
			if(!file_exists($sTicketLogoImageDir))
			{
				$sTicketLogoImageDir = null;
			}
		}          

		$sTicketQRBackgroundHexColor = '#000000';
        if(get_post_meta($iProductID, '_tpfw_ticket_qr_background_color', true) != NULL && get_post_meta($iProductID, '_tpfw_ticket_qr_background_color', true) != "")
        {
			$sTicketQRBackgroundHexColor = get_post_meta($iProductID, '_tpfw_ticket_qr_background_color', true);    
        }
		
		$sTicketQRForegroundHexColor = '#FFFFFF';
        if(get_post_meta($iProductID, '_tpfw_ticket_qr_foreground_color', true) != NULL && get_post_meta($iProductID, '_tpfw_ticket_qr_foreground_color', true) != "")
        {
			$sTicketQRForegroundHexColor = get_post_meta($iProductID, '_tpfw_ticket_qr_foreground_color', true);    
        }
		
		$sTicketQRLabelHexColor      = '#000000';
        if(get_post_meta($iProductID, '_tpfw_ticket_qr_label_color', true) != NULL && get_post_meta($iProductID, '_tpfw_ticket_qr_label_color', true) != "")
        {
			$sTicketQRLabelHexColor = get_post_meta($iProductID, '_tpfw_ticket_qr_label_color', true);    
        }
		
		$sTicketQRText               = "";
        if(get_post_meta($iProductID, '_tpfw_ticket_qr_label_text', true) != NULL && get_post_meta($iProductID, '_tpfw_ticket_qr_label_text', true) != "")
        {
            $sTicketQRText = get_post_meta($iProductID, '_tpfw_ticket_qr_label_text', true);    
        }

		$this->create_qr_code(
			get_rest_url().'tpfw/v1/scanner/checkin/'.$sNanoID,                
			300, 
			10, 
			$sTicketQRText, 
			$sTicketLogoImageDir, 
			$this->hex_to_color($sTicketQRBackgroundHexColor), 
			$this->hex_to_color($sTicketQRForegroundHexColor), 
			$this->hex_to_color($sTicketQRLabelHexColor),
			'qr',
			$sNanoID
		);

		return array(
			'bSuccess'  => true,
			'sMessage' => __('Ticket with ID', 'tickets-passes-for-woocommerce') . ', ' .$sNanoID . ', ' . __('has been reset', 'tickets-passes-for-woocommerce'),
		);
	}



	/**
	 * Cancels a ticket: soft-deletes the row, removes the QR image and notes the order.
	 *
	 * @param string $sNanoID Ticket nano id.
	 * @return array bStatus/bSuccess and sMessage.
	 */
	public function cancel_ticket($sNanoID)
	{
		if(!isset($sNanoID) || empty($sNanoID) || $sNanoID == "")
		{
			return array(
				'bSuccess'  => false,
				'sMessage' => __('Ticket Nano ID seems to be empty', 'tickets-passes-for-woocommerce'),
			);
		}
	
		global $wpdb;
		$sTicketTableName           = $wpdb->prefix . "tpfw_tickets";
		$sTicketStatisticTableName  = $wpdb->prefix . "tpfw_tickets_stats";
		$sTicketExistSQL    = $wpdb->prepare('	SELECT * FROM %i												
														WHERE nano_id = %s LIMIT 1', $sTicketTableName, $sNanoID);
		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- $sTicketExistSQL is the return value of $wpdb->prepare() above.
		$aTicketExistResult = $wpdb->get_results($sTicketExistSQL);
		if(empty($aTicketExistResult))
		{
			return array(
				'bSuccess'  => false,
				'sMessage' => __('Ticket with given Nano ID does not seem to exist', 'tickets-passes-for-woocommerce'),
			);
		}
		$oTicketExistResult = $aTicketExistResult[0];
		
		$iOrderID     = (int)$oTicketExistResult->order_id;
		$iOrderlineID = (int)$oTicketExistResult->order_line_id;	
		$oOrder       = wc_get_order($iOrderID);
		// wc_get_order() returns false when the order has since been deleted. The ticket/pass
		// rows still have to be reset or cancelled in that case, so skip the order bookkeeping
		// rather than fatalling on it.
		if($oOrder && !empty($oOrder->get_items()))
		{
			foreach($oOrder->get_items() as $iOrderLineKey => $oOrderLine)
			{				
				if($oOrderLine->get_id() == $iOrderlineID)
				{
					if(!empty($oOrderLine->get_meta_data()))
					{
						$aTempTicketMetaData = array();
						foreach($oOrderLine->get_meta_data() as $iMetaKey => $aMetaData)
						{
							if(str_contains($aMetaData->key, 'tpfw_ticket_id_') || str_contains($aMetaData->key, 'tpfw_timeslot_ticket_id_')) 
							{								
								if($sNanoID != $aMetaData->value)
								{
									$aTempTicketMetaData[] = $aMetaData->value;
								}
								$oOrderLine->delete_meta_data($aMetaData->key);
							}
						}
						$oOrderLine->save();
						if(empty($aTempTicketMetaData)) continue;
						foreach($aTempTicketMetaData as $iMetaDataKey => $sTicketNanoID)
						{
							$oOrderLine->add_meta_data(('tpfw_ticket_id_'.($iMetaDataKey+1)), $sTicketNanoID);
						}						
						$oOrderLine->save();
					}
					
					$oOrder->add_order_note(__('Cancelled Ticket with Nano ID', 'tickets-passes-for-woocommerce') . ': ' . $sNanoID);
					$oOrder->save();
				}
			}
		}
		
		$sCurrentDatetime 				= current_time('mysql');
		$sUpdateTicketSQL 				= $wpdb->prepare('	UPDATE %i
															SET deleted = %s, updated = %s
															WHERE nano_id = %s', $sTicketTableName, $sCurrentDatetime, $sCurrentDatetime, $sNanoID);
		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- $sUpdateTicketSQL is the return value of $wpdb->prepare() above.
		$wpdb->get_results($sUpdateTicketSQL);
	
		$sTicketStatisticUpdateSQL 		= $wpdb->prepare('	UPDATE %i
															SET deleted = %s, updated = %s
															WHERE nano_id_fk = %s', $sTicketStatisticTableName, $sCurrentDatetime, $sCurrentDatetime, $sNanoID);
		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- $sTicketStatisticUpdateSQL is the return value of $wpdb->prepare() above.
		$wpdb->get_results($sTicketStatisticUpdateSQL);
	
		$this->delete_qr_code($sNanoID);
	
		return array(
			'bSuccess'  => true,
			'sMessage' => __('Cancelled Ticket with Nano ID', 'tickets-passes-for-woocommerce') . ': ' . $sNanoID,
		);
	}

	/**
	 * Clears every recorded check-in for a pass so it becomes unused again.
	 *
	 * @param string $sNanoID Pass nano id.
	 * @return array bSuccess and sMessage.
	 */
	public function reset_pass($sNanoID)
	{
		if(!isset($sNanoID) || empty($sNanoID) || $sNanoID == "")
		{
			return array(
				'bSuccess'  => false,
				'sMessage' => __('Pass Nano ID seems to be empty', 'tickets-passes-for-woocommerce'),
			);
		}

		global $wpdb;
        $sPassTableName          	= $wpdb->prefix . "tpfw_pass";
        $sPassStatisticTableName 	= $wpdb->prefix . "tpfw_pass_stats";
		$sPassExistSQL    = $wpdb->prepare('	SELECT * FROM %i												
														WHERE nano_id = %s LIMIT 1', $sPassTableName, $sNanoID);
		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- $sPassExistSQL is the return value of $wpdb->prepare() above.
		$aPassExistResult = $wpdb->get_results($sPassExistSQL);
		if(empty($aPassExistResult))
		{
			return array(
				'bSuccess'  => false,
				'sMessage' => __('Pass with given Nano ID does not seem to exist', 'tickets-passes-for-woocommerce'),
			);
		}
		$oPassExistResult     = $aPassExistResult[0];

		$iProductID       = $oPassExistResult->product_id;
		$iOrderID         = $oPassExistResult->order_id;
		$iOrderlineID     = $oPassExistResult->order_line_id;
		$oOrder           = wc_get_order($iOrderID);
		$sCurrentDatetime = current_time('mysql');

		$sUpdatePassSQL 				= $wpdb->prepare('	UPDATE %i
													SET deleted = null, updated = %s
													WHERE nano_id = %s OR parent_nano_id_fk = %s', $sPassTableName, $sCurrentDatetime, $sNanoID, $sNanoID);
		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- $sUpdatePassSQL is the return value of $wpdb->prepare() above.
		$wpdb->get_results($sUpdatePassSQL);

		$sPassStatisticDeleteSQL 		= $wpdb->prepare('	DELETE FROM %i
													WHERE nano_id_fk = %s OR nano_id_fk IN (SELECT nano_id FROM %i WHERE parent_nano_id_fk = %s)', $sPassStatisticTableName, $sNanoID, $sPassTableName, $sNanoID);
		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- $sPassStatisticDeleteSQL is the return value of $wpdb->prepare() above.
		$wpdb->get_results($sPassStatisticDeleteSQL);
		
		// wc_get_order() returns false when the order has since been deleted. The ticket/pass
		// rows still have to be reset or cancelled in that case, so skip the order bookkeeping
		// rather than fatalling on it.
		if($oOrder && !empty($oOrder->get_items()))
		{
			foreach($oOrder->get_items() as $iOrderLineKey => $oOrderLine)
			{
				if($oOrderLine->get_id() == $iOrderlineID)
				{
					$oOrderLine->add_meta_data('tpfw_pass_id_1', $sNanoID);
					$oOrderLine->save();
				}
			}
		}
		
        $sPassLogoImageDir = null;
		$_pass_qr_logo_id  = get_post_meta($iProductID, '_tpfw_pass_qr_logo_id', true);
		if($_pass_qr_logo_id != null && $_pass_qr_logo_id != "" && $_pass_qr_logo_id > 0)
		{
			$sPassLogoImageDir = get_attached_file($_pass_qr_logo_id, 'medium');	                
			if(!file_exists($sPassLogoImageDir))
			{
				$sPassLogoImageDir = null;
			}
		}          

		$sPassQRBackgroundHexColor = '#000000';
        if(get_post_meta($iProductID, '_tpfw_pass_qr_background_color', true) != NULL && get_post_meta($iProductID, '_tpfw_pass_qr_background_color', true) != "")
        {
			$sPassQRBackgroundHexColor = get_post_meta($iProductID, '_tpfw_pass_qr_background_color', true);    
        }
		
		$sPassQRForegroundHexColor = '#FFFFFF';
        if(get_post_meta($iProductID, '_tpfw_pass_qr_foreground_color', true) != NULL && get_post_meta($iProductID, '_tpfw_pass_qr_foreground_color', true) != "")
        {
			$sPassQRForegroundHexColor = get_post_meta($iProductID, '_tpfw_pass_qr_foreground_color', true);    
        }
		
		$sPassQRLabelHexColor      = '#000000';
        if(get_post_meta($iProductID, '_tpfw_pass_qr_label_color', true) != NULL && get_post_meta($iProductID, '_tpfw_pass_qr_label_color', true) != "")
        {
			$sPassQRLabelHexColor = get_post_meta($iProductID, '_tpfw_pass_qr_label_color', true);    
        }
		
		$sPassQRText               = "";
        if(get_post_meta($iProductID, '_tpfw_pass_qr_label_text', true) != NULL && get_post_meta($iProductID, '_tpfw_pass_qr_label_text', true) != "")
        {
            $sPassQRText = get_post_meta($iProductID, '_tpfw_pass_qr_label_text', true);    
        }

		$this->create_qr_code(
			get_rest_url().'tpfw/v1/scanner/checkin/'.$sNanoID,                
			300, 
			10, 
			$sPassQRText, 
			$sPassLogoImageDir, 
			$this->hex_to_color($sPassQRBackgroundHexColor), 
			$this->hex_to_color($sPassQRForegroundHexColor), 
			$this->hex_to_color($sPassQRLabelHexColor),
			'qr',
			$sNanoID
		);

		if($oOrder)
		{
			$oOrder->add_order_note(__('Pass with ID', 'tickets-passes-for-woocommerce') . ', ' .$sNanoID . ' - ' . __('has been reset', 'tickets-passes-for-woocommerce'));
			$oOrder->save();
		}

		// Resetting a pass also resets its guest passes (the UPDATE above matches
		// nano_id OR parent_nano_id_fk) - report their own max_uses back too, not
		// just the parent's, since a guest pass isn't guaranteed to share it.
		$sGuestUsesSQL = $wpdb->prepare('	SELECT nano_id, max_uses FROM %i
											WHERE parent_nano_id_fk = %s', $sPassTableName, $sNanoID);
		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- $sGuestUsesSQL is the return value of $wpdb->prepare() above.
		$aGuestUses = $wpdb->get_results($sGuestUsesSQL);

		return array(
			'bSuccess'    => true,
			'sMessage'   => __('Resetted Anunalpass with Nano ID', 'tickets-passes-for-woocommerce') . ': ' . $sNanoID,
			'iMaxUses'   => $oPassExistResult->max_uses,
			'aGuestUses' => $aGuestUses,
		);
	}



	/**
	 * Cancels a pass: soft-deletes the row and its guest passes, removes the QR images and notes
	 * the order.
	 *
	 * @param string $sNanoID Pass nano id.
	 * @return array bStatus/bSuccess and sMessage.
	 */
	public function cancel_pass($sNanoID)
	{
		if(!isset($sNanoID) || empty($sNanoID) || $sNanoID == "")
		{
			return array(
				'bSuccess'  => false,
				'sMessage' => __('Pass Nano ID seems to be empty', 'tickets-passes-for-woocommerce'),
			);
		}

		global $wpdb;
        $sPassTableName          	= $wpdb->prefix . "tpfw_pass";
        $sPassStatisticTableName 	= $wpdb->prefix . "tpfw_pass_stats";
		$sPassExistSQL    = $wpdb->prepare('	SELECT * FROM %i												
														WHERE nano_id = %s LIMIT 1', $sPassTableName, $sNanoID);
		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- $sPassExistSQL is the return value of $wpdb->prepare() above.
		$aPassExistResult = $wpdb->get_results($sPassExistSQL);
		if(empty($aPassExistResult))
		{
			return array(
				'bSuccess'  => false,
				'sMessage' => __('Pass with given Nano ID does not seem to exist', 'tickets-passes-for-woocommerce'),
			);
		}
		$oPassExistResult     = $aPassExistResult[0];	

		$iOrderID					= $oPassExistResult->order_id;
		$iOrderlineID				= $oPassExistResult->order_line_id;
		$oOrder 					= wc_get_order($iOrderID);
		$sCurrentDatetime 			= current_time('mysql');

		$sUpdatePassSQL 						= $wpdb->prepare('	UPDATE %i
																	SET deleted = %s
																	WHERE nano_id = %s OR parent_nano_id_fk = %s', $sPassTableName, $sCurrentDatetime, $sNanoID, $sNanoID);
		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- $sUpdatePassSQL is the return value of $wpdb->prepare() above.
		$wpdb->get_results($sUpdatePassSQL);
		
		$sPassStatisticUpdateSQL 			= $wpdb->prepare('	UPDATE %i
																	SET deleted = %s, updated = %s
																	WHERE nano_id_fk = %s', $sPassStatisticTableName, $sCurrentDatetime, $sCurrentDatetime, $sNanoID);
		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- $sPassStatisticUpdateSQL is the return value of $wpdb->prepare() above.
		$wpdb->get_results($sPassStatisticUpdateSQL);

		$sGuestPassStatisticUpdateSQL 			= $wpdb->prepare('	UPDATE %i
																	SET deleted = %s, updated = %s
																	WHERE nano_id_fk IN (SELECT nano_id FROM %i WHERE parent_nano_id_fk = %s)', $sPassStatisticTableName, $sCurrentDatetime, $sCurrentDatetime, $sPassTableName, $sNanoID);
		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- $sGuestPassStatisticUpdateSQL is the return value of $wpdb->prepare() above.
		$wpdb->get_results($sGuestPassStatisticUpdateSQL);
															
		// wc_get_order() returns false when the order has since been deleted. The ticket/pass
		// rows still have to be reset or cancelled in that case, so skip the order bookkeeping
		// rather than fatalling on it.
		if($oOrder && !empty($oOrder->get_items()))
		{
			foreach($oOrder->get_items() as $iOrderLineKey => $oOrderLine)
			{
				if($oOrderLine->get_id() == (int)$iOrderlineID)
				{
					$oOrderLine->delete_meta_data('tpfw_pass_id_1');
					$oOrderLine->save();
					$oOrder->add_order_note(__('Cancelled Pass with ID', 'tickets-passes-for-woocommerce') . ': ' . $sNanoID);
					$oOrder->save();
				}
			}
		}

		$this->delete_qr_code($sNanoID);

		return array(
			'bSuccess'  => true,
			'sMessage' => __('Cancelled Pass with Nano ID', 'tickets-passes-for-woocommerce') . ': ' . $sNanoID,
		);
	}
	/**
	 * Single source of truth for the display format chosen in General Settings.
	 *
	 * The settings dropdown only offers "<date> <time>" values, so splitting on the first space is
	 * safe; the fallbacks cover an option saved before a format was ever picked.
	 *
	 * @param string $sType 'datetime' (whole string), 'date' (before the space) or 'time' (after).
	 * @return string PHP date() format string.
	 */
	public function get_datetime_format($sType = 'datetime')
	{
		$settingsOptions = get_option('tpfw_general_settings_options');
		$sDateTimeFormat = 'Y-m-d H:i:s';
		if(isset($settingsOptions['sDateTimeformat']) && !empty($settingsOptions['sDateTimeformat']) && $settingsOptions['sDateTimeformat'] != null)
		{
			$sDateTimeFormat = $settingsOptions['sDateTimeformat'];
		}

		if($sType === 'datetime')
		{
			return $sDateTimeFormat;
		}

		$aParts = explode(' ', $sDateTimeFormat, 2);
		if($sType === 'time')
		{
			return isset($aParts[1]) ? $aParts[1] : 'H:i:s';
		}
		return $aParts[0];
	}
	/**
	 * The configured date format translated into the JS format string the date pickers take.
	 *
	 * The date pickers (event calendar block and the timeslot product page) take a JS format
	 * string rather than a PHP one, so the configured date format is translated once here instead
	 * of being re-derived on each screen - the two used to drift independently.
	 *
	 * @return string e.g. 'yyyy-MM-dd'.
	 */
	public function get_datepicker_format()
	{
		$sFormat = strtolower($this->get_datetime_format('date'));
		return str_replace(array('d', 'm', 'y'), array('dd', 'MM', 'yyyy'), $sFormat);
	}
	/**
	 * Shared status-pill markup for the admin dashboard tables (Tickets, Timeslot Tickets, Pass).
	 *
	 * @param string $sStatusLabel Translated status; unknown labels fall back to the Unused style.
	 * @param string $sTitleAttr   Tooltip, used for "Cancelled" to show the cancellation date.
	 * @return string Escaped markup.
	 */
	public function get_status_pill_html($sStatusLabel, $sTitleAttr = '')
	{
		$aModifiers = array(
			__('Unused', 'tickets-passes-for-woocommerce')        => 'unused',
			__('Partial', 'tickets-passes-for-woocommerce')       => 'partial',
			__('Used', 'tickets-passes-for-woocommerce')          => 'used',
			__('Active', 'tickets-passes-for-woocommerce')        => 'active',
			__('Expired', 'tickets-passes-for-woocommerce')       => 'expired',
			__('Not valid yet', 'tickets-passes-for-woocommerce') => 'pending',
			__('Cancelled', 'tickets-passes-for-woocommerce')     => 'cancelled',
		);
		$sModifier   = isset($aModifiers[$sStatusLabel]) ? $aModifiers[$sStatusLabel] : 'unused';
		$sTitleAttr  = $sTitleAttr != '' ? ' title="'.esc_attr($sTitleAttr).'"' : '';

		return '<span class="tpfw-status-pill tpfw-status-pill--'.esc_attr($sModifier).'"'.$sTitleAttr.'>'.esc_html($sStatusLabel).'</span>';
	}
	/**
	 * Shared truncated-ID markup for the admin dashboard tables (Tickets, Timeslot Tickets, Pass).
	 *
	 * Nano IDs are long random strings with no meaningful content to scan, so only the edges are
	 * shown; the full ID is still available via the title tooltip.
	 *
	 * @param string $sID    Full nano id.
	 * @param string $sClass CSS class on the <code> element.
	 * @param int    $iEdge  Characters kept at each end.
	 * @return string Escaped markup.
	 */
	public function get_truncated_id_html($sID, $sClass = 'tpfw-ticket-id', $iEdge = 4)
	{
		// Escaped per fragment rather than over the whole string, so the &hellip; entity
		// joining the two halves survives instead of being turned into &amp;hellip;.
		$sDisplay = esc_html($sID);
		if(mb_strlen($sID) > ($iEdge * 2) + 3)
		{
			$sDisplay = esc_html(mb_substr($sID, 0, $iEdge)) . '&hellip;' . esc_html(mb_substr($sID, -$iEdge));
		}

		return '<code class="'.esc_attr($sClass).'" title="'.esc_attr($sID).'">'.$sDisplay.'</code>';
	}
	/**
	 * Shared stacked date/time markup for the admin dashboard tables (Tickets, Timeslot Tickets,
	 * Pass) - date on one line, time on the next, instead of one wide "date time" string.
	 *
	 * @param string $sDateOnlyFormat Date format, see get_datetime_format('date').
	 * @param string $sTimeOnlyFormat Time format, see get_datetime_format('time').
	 * @param string $sDateTimeString The value to render, anything strtotime() understands.
	 * @param string $sTitleAttr      Optional extra info (e.g. the "Valid to" date) as a tooltip.
	 * @return string Escaped markup.
	 */
	public function get_stacked_datetime_html($sDateOnlyFormat, $sTimeOnlyFormat, $sDateTimeString, $sTitleAttr = '')
	{
		$iTimestamp = strtotime($sDateTimeString);
		$sClass     = 'tpfw-datetime' . ($sTitleAttr != '' ? ' tpfw-datetime--hint' : '');
		$sTitleHtml = $sTitleAttr != '' ? ' title="'.esc_attr($sTitleAttr).'"' : '';

		return '<span class="'.esc_attr($sClass).'"'.$sTitleHtml.'><span class="tpfw-datetime-date">'.esc_html(gmdate($sDateOnlyFormat, $iTimestamp)).'</span><span class="tpfw-datetime-time">'.esc_html(gmdate($sTimeOnlyFormat, $iTimestamp)).'</span></span>';
	}
}

	/**
	 * Writes a QR code .webp to disk via the Endroid library.
	 *
	 * Lives at file scope, outside TPFW_Functions, and is called by name from several places -
	 * leave it here. Call TPFW_Functions::create_qr_code() rather than this directly: that picks
	 * the target folder for the QR type and catches generation failures.
	 *
	 * @param string $sQRData          Payload encoded in the QR code.
	 * @param int    $iSize            Image size in pixels.
	 * @param int    $iMargin          Quiet-zone margin in pixels.
	 * @param string $sLabelText       Caption printed under the code; empty for none.
	 * @param string $sFullLogoPath    Absolute path to the centre logo; null for none.
	 * @param Color  $oBackgroundColor Background colour.
	 * @param Color  $oForegroundColor Module colour.
	 * @param Color  $oLabelColor      Caption colour.
	 * @param string $sUploadFileDir   Destination folder, created when missing.
	 * @param string $sFileName        Filename without extension.
	 * @return bool Always true; failures throw and are caught by the caller.
	 */
	function tpfw_create_qr_code_function($sQRData, $iSize, $iMargin, $sLabelText, $sFullLogoPath, $oBackgroundColor, $oForegroundColor, $oLabelColor, $sUploadFileDir, $sFileName)
	{
		include_once dirname(__FILE__).'/lib/qrcodegen/autoload.php';    

		$aWriter = new WebPWriter();

		// Create QR code
		$qrCode = new QrCode(
			data                : $sQRData,
			encoding            : new Encoding('UTF-8'),
			errorCorrectionLevel: ErrorCorrectionLevel::Low,
			size                : $iSize,
			margin              : $iMargin,
			roundBlockSizeMode  : RoundBlockSizeMode::Margin,
			foregroundColor     : $oForegroundColor,//new Color(0, 0, 0),
			backgroundColor     : $oBackgroundColor//new Color(255, 255, 255)
		);
		
		// Create generic label
		$aLabel = null;
		if($sLabelText != null && $sLabelText != "")
		{
			// The font is passed explicitly. Endroid's Label defaults to noto_sans.otf, which
			// is a 15.7 MB font shipped for its full Unicode coverage - on its own it was more
			// than a third of this plugin's download. open_sans.ttf ships in the same library,
			// is 217 KB, and covers the Latin/Greek/Cyrillic range these short QR captions use.
			// Sites needing CJK or similar can restore the larger font here.
			$aLabel = new Label(
				text     : $sLabelText,
				font     : new OpenSans(),
				textColor: $oLabelColor//new Color(255, 0, 0)
			);
		}

		// Create generic logo
		$aLogo = null;
		if($sFullLogoPath != null)
		{
			$aLogo = new Logo(
				path              : $sFullLogoPath,
				resizeToWidth     : ($iSize/4),
				punchoutBackground: true
			);
		}

		if(!file_exists($sUploadFileDir))
		{
			wp_mkdir_p($sUploadFileDir);
		}

		$aQRCode = $aWriter->write($qrCode, $aLogo, $aLabel);
		$aQRCode->saveToFile($sUploadFileDir . $sFileName.'.webp');
		return true;
	}