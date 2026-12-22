<?php
use Endroid\QrCode\Color\Color;
use Endroid\QrCode\Encoding\Encoding;
use Endroid\QrCode\ErrorCorrectionLevel\ErrorCorrectionLevelHigh;
use Endroid\QrCode\ErrorCorrectionLevel\ErrorCorrectionLevelLow;
use Endroid\QrCode\QrCode;
use Endroid\QrCode\Label\Label;
use Endroid\QrCode\Label\Font\OpenSans;
use Endroid\QrCode\Logo\Logo;
use Endroid\QrCode\RoundBlockSizeMode\RoundBlockSizeModeMargin;
use Endroid\QrCode\Writer\WebPWriter;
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
	const DATE_TIME_FORMATS = array(
		'Y-m-d H:i:s', 'Y-m-d H:i', 'd-m-Y H:i:s', 'd-m-Y H:i',
		'Y.m.d H:i:s', 'Y.m.d H:i', 'd.m.Y H:i:s', 'd.m.Y H:i',
		'Y/m/d H:i:s', 'Y/m/d H:i', 'd/m/Y H:i:s', 'd/m/Y H:i',
	);

	/**
	 * Checks a date/time format string against the plugin's supported list.
	 *
	 * @param mixed $sFormat Value to check.
	 * @return bool True when it is a string present in DATE_TIME_FORMATS.
	 */
	public function is_supported_datetime_format($sFormat)
	{
		return is_string($sFormat) && in_array($sFormat, self::DATE_TIME_FORMATS, true);
	}
	protected $sPrefix;

	// Inline JS built while the product template renders, attached in the footer - see
	// stash_front_inline_script() for why it cannot be attached at render time.
	protected $sFrontInlineJS = '';

	// Whether the order line note's rule has been queued yet - one order can print many notes.
	protected $bOrderNoteStyled = false;

	// Bumped only if the scanner role's capabilities change, to re-run add_role() once.
	// 2: the role slug gained the plugin prefix ('scanner' -> 'tpfw_scanner'). Bumping this is
	// what gets the renamed role created on sites that already had version 1 registered.
	// 3: holders of the old 'scanner' role are moved to 'tpfw_scanner' and the old role is removed.
	const SCANNER_ROLE_VERSION = '3';

	/**
	 * Stores the plugin identity strings and registers the shared hooks.
	 *
	 * @param string $sPrefix        Option and handle prefix used across the plugin.
	 */
	public function __construct($sPrefix)
	{
		$this->sPrefix 			= $sPrefix;
		$this->load_general_dependencies();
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
		// Priority 20: after WooCommerce has registered its product meta-box script, so the
		// inline tag can be attached in front of it.
		add_action('admin_enqueue_scripts', array($this, 'tag_inventory_fields_for_custom_types'), 20);

		add_action('woocommerce_order_item_meta_end', array($this, 'render_order_item_product_note'), 10, 3);

		add_action('wp_enqueue_scripts', array($this, 'enqueue_front_inline_styles'));
		// Priority 99: after the product classes added their rows, so the class lands on all of them.
		add_filter('woocommerce_get_item_data', array($this, 'tag_cart_item_data'), 99, 2);
		add_action('wp_enqueue_scripts', array($this, 'enqueue_front_product_assets'));

		add_action('before_delete_post', array($this, 'delete_product_qr_previews'), 10, 1);

		$this->maybe_register_scanner_role();
	}

	/**
	 * before_delete_post: removes the QR preview images the product screen drew for a product.
	 *
	 * @param int $iPostID Post being permanently deleted.
	 * @return void
	 */
	public function delete_product_qr_previews($iPostID)
	{
		if(get_post_type($iPostID) !== 'product') return;
		foreach(array('ticket', 'timeslot', 'pass', 'guestpass') as $sType)
		{
			$sFile = $this->get_preview_qr_upload_dir() . (int)$iPostID . '-' . $sType . '-preview.webp';
			if(file_exists($sFile)) wp_delete_file($sFile);
		}
	}


	/**
	 * Marks this plugin's cart item data rows so the Mini Cart rules below reach only them.
	 *
	 * The Store API hands a row's className to the block as the class of its span, which gives the
	 * stylesheet something of ours to match instead of every product's detail spans.
	 *
	 * @param array $aItemData Rows queued for display.
	 * @param array $aCartItem The cart item.
	 * @return array
	 */
	public function tag_cart_item_data($aItemData, $aCartItem)
	{
		if(!is_array($aItemData) || empty($aCartItem['data']) || !is_a($aCartItem['data'], 'WC_Product') || strpos($aCartItem['data']->get_type(), 'tpfw-') !== 0)
		{
			return $aItemData;
		}
		foreach($aItemData as $iKey => $aRow)
		{
			if(is_array($aRow) && empty($aRow['className'])) $aItemData[$iKey]['className'] = 'tpfw-item-meta';
		}
		return $aItemData;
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
	 * Attached to the Mini Cart block's own stylesheet, so it only prints on a page that
	 * renders the block instead of on every front end page.
	 *
	 * @return void
	 */
	public function enqueue_front_inline_styles()
	{
		wp_add_inline_style(
			'wc-blocks-style-mini-cart',
			'.wc-block-mini-cart-items .wc-block-components-product-details > span.tpfw-item-meta{display:block;}'
			.'.wc-block-mini-cart-items .wc-block-components-product-details > span.tpfw-item-meta > span:not([class]){display:none;}'
		);
	}

	/**
	 * Adds a few rules to the shared front end handle, registering it on first use.
	 *
	 * For rules too small to be worth a file and a request of their own (a menu icon, a note
	 * box). The handle is only enqueued once something is added, so a page that needs nothing
	 * prints nothing.
	 *
	 * Rules added while the page body renders need a handle of their own: the shared one may
	 * already have been printed in the head, and nothing can be attached to a printed handle.
	 * A handle first enqueued mid-page is printed with the late styles in the footer.
	 *
	 * @param string $sCSS    Rules to print.
	 * @param string $sHandle Handle suffix; 'front' for anything queued on 'wp_enqueue_scripts'.
	 * @return void
	 */
	public function add_front_inline_style($sCSS, $sHandle = 'front')
	{
		if(!wp_style_is($this->sPrefix.$sHandle, 'registered'))
		{
			wp_register_style($this->sPrefix.$sHandle, false, array(), TPFW_VERSION);
		}
		wp_enqueue_style($this->sPrefix.$sHandle);
		wp_add_inline_style($this->sPrefix.$sHandle, $sCSS);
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

		// Styled from here rather than from 'wp_enqueue_scripts', so an order without a note
		// prints nothing. Enqueued mid-page, the rule lands in the footer with the late styles.
		if(!$this->bOrderNoteStyled)
		{
			$this->bOrderNoteStyled = true;
			$this->add_front_inline_style('.tpfw-order-item-note{margin-top:8px;padding:8px 10px;border-left:3px solid rgba(0,0,0,.15);background:rgba(0,0,0,.04);font-size:13px;line-height:1.45}', 'order-note');
		}

		echo '<div class="tpfw-order-item-note">' . nl2br(esc_html($sNote)) . '</div>';
	}
	/**
	 * Address of the scanner page. Plain permalinks have no rewrite rules, and /index.php/ ones are
	 * for hosts that may not rewrite addresses, so /check-in/ can be a 404 there and the rule's
	 * query form is used instead.
	 *
	 * Untrusted: nothing from the request. Callers escape the URL where they print it.
	 *
	 * @return string
	 */
	public function get_scanner_url()
	{
		$sStructure = (string)get_option('permalink_structure');
		return home_url($sStructure === '' || str_starts_with($sStructure, '/index.php/') ? '/?tpfw_scanner=1' : '/check-in/');
	}

	/**
	 * Creates the 'tpfw_scanner' role the check-in permission test has always been written against.
	 *
	 * user_can_scan() has always let a dedicated scanner role through (first written against the
	 * unprefixed 'scanner' slug, now 'tpfw_scanner'), but nothing ever created it, so in practice
	 * only administrators could check anyone in - which meant handing door staff an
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

		// Early versions registered the role as 'scanner'. user_can_scan() no longer honours that
		// slug, so move its holders across first, otherwise they would lose access at the door.
		// Untrusted: the 'scanner' slug is not prefixed, so another plugin may own a role by that
		// name. Only a role with exactly the capabilities this plugin gave it is treated as ours;
		// anything else is left alone, users and role both.
		$oLegacyRole = get_role('scanner');
		if($oLegacyRole && $oLegacyRole->capabilities === array('read' => true) && get_option('tpfw_scanner_role_version') !== false)
		{
			// 100 holders per request, so a site with many does not migrate them all inside one
			// init. Each moved holder drops out of the next request's query.
			$aUserIDs = get_users(array('role' => 'scanner', 'fields' => 'ID', 'number' => 100));
			$bAllMoved = count($aUserIDs) < 100;
			foreach($aUserIDs as $iUserID)
			{
				$oUser = new WP_User($iUserID);
				$oUser->add_role('tpfw_scanner');
				// WP_User::add_role() returns nothing and updates its own roles even when the meta
				// write fails, so the saved roles are read back. The old role is only taken away
				// once the new one is stored; otherwise the next request tries this holder again.
				if(!in_array('tpfw_scanner', (new WP_User($iUserID))->roles, true))
				{
					$bAllMoved = false;
					continue;
				}
				$oUser->remove_role('scanner');
			}
			if(!$bAllMoved)
			{
				return;
			}
			remove_role('scanner');
		}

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

		// Remote fetching stays off. Every image in both PDF templates is a data: URI, which
		// dompdf allows unconditionally, so the only thing enabling http(s) here bought was a
		// server-side request the moment any future template carried an external URL.
		$oOptions = new \Dompdf\Options();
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
	 * Renders the printable PDF for a ticket or timeslot ticket.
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
				$sQRUploadDir = $this->get_qr_upload_dir();		
		
		if(empty($sNanoID) || $sNanoID == '')
		{
			return array(
				'bSuccess'  => false,
				'sMessage' => __('Missing Nano ID', 'tickets-passes-for-woocommerce'),
			);
		}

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
		

		$oProduct        = wc_get_product($oTicketOrTimeslotResult->product_id);
		$sDateTimeFormat = $this->get_datetime_format('datetime');

		// wc_get_product() returns false for a product that has since been deleted or trashed,
		// and the template below calls ->get_name() on it unconditionally - a deleted product
		// turned every PDF download for its old tickets into a fatal instead of a message.
		// A deleted product falls back to the name the order line kept, so old tickets still print.
		$oLine        = $oProduct ? false : WC_Order_Factory::get_order_item((int)$oTicketOrTimeslotResult->order_line_id);
		$sProductName = $oProduct ? $oProduct->get_name() : ($oLine ? $oLine->get_name() : '');
		if($sProductName === '')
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
		$sQRImageBase64 = base64_encode($sQRImageData); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- embedding a plugin-generated image as a data URI in a PDF, not obfuscating code.

		$sSiteName = get_bloginfo('name');

		$oDomPDF = $this->create_pdf_renderer('ticket-pdf.css');
		ob_start();
		?>
			<html>
				<body class="tpfw-pdf">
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
							<div class="product-name"><?php echo esc_html($sProductName); ?></div>

							<table class="tpfw-valid-dates">
								<tr>
									<td class="valid-from">
										<?php // A timeslot's valid_from opens the door early by before_checkin_duration; it is shown as the event's Start, as in My Account and the .ics. ?>
										<?php $bIsTimeslotRow = isset($oTicketOrTimeslotResult->timeslot_id); ?>
										<div class="date-label"><?php echo $bIsTimeslotRow ? esc_html__('Start', 'tickets-passes-for-woocommerce') : esc_html__('Valid from', 'tickets-passes-for-woocommerce'); ?></div>
										<div class="date-value"><?php echo esc_html(gmdate($sDateTimeFormat, strtotime($oTicketOrTimeslotResult->valid_from) + ($bIsTimeslotRow ? (int)($oTicketOrTimeslotResult->before_checkin_duration ?? 0) : 0))); ?></div>
									</td>
									<td class="valid-to">
										<div class="date-label"><?php echo $bIsTimeslotRow ? esc_html__('End', 'tickets-passes-for-woocommerce') : esc_html__('Valid to', 'tickets-passes-for-woocommerce'); ?></div>
										<div class="date-value"><?php echo esc_html($this->format_valid_to($oTicketOrTimeslotResult, $sDateTimeFormat)); ?></div>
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

			if(!$this->write_pdf_atomically($sPDFUploadDir, $sNanoID, $oDomPDF->output()))
				throw new \RuntimeException('PDF write failed');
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
			'sDownloadURL' => $this->get_file_url('pdf', $sNanoID, 'pdf'),
			'sFilename'    => $sNanoID.'.pdf',
		);
	}
	/**
	 * Builds an RFC 5545 VCALENDAR string for a timeslot ticket, for the "Add to calendar" link.
	 *
	 * valid_from/valid_to are site-local wall-clock datetimes (they derive from the admin-typed
	 * timeslot start and are compared against current_time() everywhere), so they are parsed in
	 * the site timezone and converted to UTC before the ICS "Z" suffix is appended.
	 *
	 * @param string $sNanoID Timeslot ticket nano id.
	 * @return string|false|null The .ics body, false when the ticket does not exist, null when it
	 *                           could not be read.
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
			return !empty($wpdb->last_error) ? null : false;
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
			// valid_from opens the door early by before_checkin_duration seconds; the event itself starts that much later.
			'DTSTART:'.$this->local_to_ics_utc(gmdate('Y-m-d H:i:s', strtotime($oTicket->valid_from) + (int)$oTicket->before_checkin_duration)),
			'DTEND:'.$this->local_to_ics_utc($oTicket->valid_to),
			'SUMMARY:'.$this->ics_escape_text($sSummary),
			'LOCATION:'.$this->ics_escape_text(get_bloginfo('name')),
			'END:VEVENT',
			'END:VCALENDAR',
		);

		return implode("\r\n", array_map(array($this, 'ics_fold_line'), $aLines))."\r\n";
	}

	/**
	 * Folds one ICS content line at 75 octets (RFC 5545 3.1), continuation lines led by a space.
	 *
	 * Untrusted here: the line length, which carries a shop-typed product and site name. A cut
	 * never lands inside a UTF-8 sequence, so a calendar app unfolding it gets the name back intact.
	 *
	 * @param string $sLine One unfolded content line.
	 * @return string The line, CRLF-folded where it ran past 75 octets.
	 */
	private function ics_fold_line($sLine)
	{
		$sOut = '';
		$iMax = 75;
		while(strlen($sLine) > $iMax)
		{
			$iCut = $iMax;
			while($iCut > 1 && (ord($sLine[$iCut]) & 0xC0) === 0x80)
			{
				$iCut--;
			}
			$sOut .= substr($sLine, 0, $iCut)."\r\n ";
			$sLine = substr($sLine, $iCut);
			$iMax  = 74; // The leading space counts towards the 75.
		}
		return $sOut.$sLine;
	}



	/**
	 * Edit-screen URL for an order under either order storage.
	 *
	 * post.php?post=ID only works with the legacy post table; under HPOS the screen is
	 * admin.php?page=wc-orders. WooCommerce knows which one is active, so ask it.
	 *
	 * @param int $iOrderID Order id.
	 * @return string
	 */
	public function get_order_edit_url($iOrderID)
	{
		$oOrder = wc_get_order((int) $iOrderID);
		return $oOrder ? $oOrder->get_edit_order_url() : admin_url('post.php?post=' . (int) $iOrderID . '&action=edit');
	}

	/**
	 * Whether "now" falls inside a product's sales window.
	 *
	 * Shared by the three product types' add-to-cart button and add-to-cart validation, so the
	 * button and the server agree. The end date is inclusive of its whole day: "purchasable until
	 * 2026-09-30" means the customer can still buy at 23:59 on the 30th. Blank or unparsable ends
	 * are treated as open.
	 *
	 * @param string $sStart 'Y-m-d' the window opens on, or ''.
	 * @param string $sEnd   'Y-m-d' the window closes on (inclusive), or ''.
	 * @return bool
	 */
	public function is_within_sales_window($sStart, $sEnd)
	{
		$iNow = current_time('timestamp');
		if($sStart !== '' && $sStart !== null && strtotime($sStart) !== false && strtotime($sStart) > $iNow)
		{
			return false;
		}
		if($sEnd !== '' && $sEnd !== null && strtotime($sEnd) !== false && strtotime($sEnd . ' 23:59:59') < $iNow)
		{
			return false;
		}
		return true;
	}

	/**
	 * Whether a string is a real calendar date in the exact 'Y-m-d' form the plugin stores.
	 *
	 * strtotime() alone accepts "tomorrow", "2026-09-02T10:00" and much else, which then fails the
	 * lexical range comparisons the date pickers rely on.
	 *
	 * @param string $sDate Candidate.
	 * @return bool
	 */
	public function is_valid_ymd($sDate)
	{
		if(!is_string($sDate) || !preg_match('/^\d{4}-\d{2}-\d{2}$/', $sDate))
		{
			return false;
		}
		$oDate = DateTime::createFromFormat('Y-m-d', $sDate);
		return $oDate !== false && $oDate->format('Y-m-d') === $sDate;
	}

	/**
	 * Converts a site-local 'Y-m-d H:i:s' datetime to the ICS UTC form 'Ymd\THis\Z'.
	 *
	 * @param string $sLocalDatetime Site-local datetime as stored in the plugin's tables.
	 * @return string
	 */
	public function local_to_ics_utc($sLocalDatetime)
	{
		try
		{
			$oDate = new DateTime($sLocalDatetime, wp_timezone());
		}
		catch(Exception $e)
		{
			$oDate = new DateTime('now', wp_timezone());
		}
		return $oDate->setTimezone(new DateTimeZone('UTC'))->format('Ymd\THis\Z');
	}

	/**
	 * Escapes a value for an ICS text field (backslash, comma, semicolon, newline).
	 *
	 * Untrusted here: shop-typed names. get_bloginfo('name') and a kses-filtered product title
	 * arrive HTML-encoded ("&amp;"), which a calendar shows literally, so entities are decoded
	 * first - a .ics body is not HTML. Every line break form (CRLF, bare CR, LF) becomes the \n
	 * escape, and other control characters, which RFC 5545 TEXT does not allow, are dropped; a
	 * bare CR would otherwise end the content line early.
	 *
	 * @param string $sText Raw value.
	 * @return string Escaped value.
	 */
	private function ics_escape_text($sText)
	{
		$sText = html_entity_decode((string)$sText, ENT_QUOTES | ENT_HTML5, 'UTF-8');
		$sText = preg_replace('/[\x00-\x08\x0B-\x1F\x7F]/', '', str_replace(array("\r\n", "\r"), "\n", $sText));
		return str_replace(array("\\", ',', ';', "\n"), array('\\\\', '\,', '\;', '\n'), $sText);
	}



	/**
	 * Renders the printable PDF for a pass, embedding its existing QR image.
	 *
	 * Handles both owner passes and guest passes - guest QR codes live in their own uploads
	 * folder - and includes the holder's profile photo when one has been uploaded.
	 *
	 * @param string $sNanoID Pass nano id.
	 * @param string $sType   Which QR image to embed: 'qr' reads the pass folder, anything else the guest-pass folder. A PDF is always produced.
	 * @return array bSuccess, sMessage and - on success - the download URL and filename.
	 */
	public function create_fetch_pass_pdf_qr($sNanoID, $sType = 'qr')
	{
		if($sType == 'qr')
		{
						$sQRUploadDir = $this->get_qr_upload_dir();
		}
		else //Must be guestpass then
		{
						$sQRUploadDir = $this->get_guest_upload_dir();
		}
		
		if(empty($sNanoID) || $sNanoID == '')
		{
			return array(
				'bSuccess'  => false,
				'sMessage' => __('Missing Nano ID', 'tickets-passes-for-woocommerce'),
			);
		}
		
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
		// A deleted product falls back to the name the order line kept, so old passs still print.
		$oLine        = $oProduct ? false : WC_Order_Factory::get_order_item((int)$oPassExistResult->order_line_id);
		$sProductName = $oProduct ? $oProduct->get_name() : ($oLine ? $oLine->get_name() : '');
		if($sProductName === '')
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
		$sQRImageBase64 = base64_encode($sQRImageData); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- embedding a plugin-generated image as a data URI in a PDF, not obfuscating code.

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

		$sProfilePhotoDataURI = 'data:image/' . $sProfilePhotoMime . ';base64,' . base64_encode((string)$sProfilePhotoData); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- embedding the cardholder photo as a data URI in the pass PDF, not obfuscating code.

		$oDomPDF = $this->create_pdf_renderer('pass-pdf.css');
		ob_start();
		?>
			<html>
				<body class="tpfw-pdf">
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
										<div class="product-name"><?php echo esc_html($sProductName); ?></div>
										<div class="holder-name"><?php echo esc_html($sHolderName); ?></div>
									</td>
								</tr>
							</table>

							<table class="tpfw-valid-dates">
								<tr>
									<td class="valid-from">
										<div class="date-label"><?php echo esc_html__('Valid from', 'tickets-passes-for-woocommerce'); ?></div>
										<?php // A guest pass has no window until the holder's first check-in opens one. ?>
										<div class="date-value"><?php echo esc_html(empty($oPassExistResult->valid_from) ? '—' : gmdate($sDateTimeFormat, strtotime($oPassExistResult->valid_from))); ?></div>
									</td>
									<td class="valid-to">
										<div class="date-label"><?php echo esc_html__('Valid to', 'tickets-passes-for-woocommerce'); ?></div>
										<?php // valid_to is exclusive (midnight after the last day); a date-only label shows the last valid day, as the order line does. ?>
										<div class="date-value"><?php echo esc_html(empty($oPassExistResult->valid_to) ? '—' : gmdate($sDateTimeFormat, strtotime($oPassExistResult->valid_to) - 1)); ?></div>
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

			if(!$this->write_pdf_atomically($sPDFUploadDir, $sNanoID, $oDomPDF->output()))
				throw new \RuntimeException('PDF write failed');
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
			'sDownloadURL' => $this->get_file_url('pdf', $sNanoID, 'pdf'),
			'sFilename'    => $sNanoID.'.pdf',
		);
	}

	/**
	 * Parses an exact site-local admin datetime, rejecting normalization and DST gaps.
	 *
	 * @param mixed $sValue Expected 'Y-m-d H:i:s' string.
	 * @return DateTimeImmutable|false The parsed date, or false when the value does not
	 *                                 round-trip through the format exactly (bad input or a
	 *                                 DST gap that PHP would otherwise silently normalise).
	 */
	public function parse_admin_datetime($sValue)
	{
		if(!is_string($sValue) || !preg_match('/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$/', $sValue)) return false;
		$oDate = DateTimeImmutable::createFromFormat('!Y-m-d H:i:s', $sValue, wp_timezone());
		return $oDate !== false && $oDate->format('Y-m-d H:i:s') === $sValue ? $oDate : false;
	}

	/**
	 * Writes a complete PDF beside its final path, then publishes it with one rename.
	 *
	 * @param string $sDirectory Trailing-slashed target directory.
	 * @param string $sNanoID    Nano id the file is named after.
	 * @param string $sPDF       Rendered PDF bytes.
	 * @return bool True once the file is at its final path, false on any failure.
	 */
	private function write_pdf_atomically($sDirectory, $sNanoID, $sPDF)
	{
		if(!is_dir($sDirectory) && !wp_mkdir_p($sDirectory)) return false;
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_is_writable -- local pre-check for the tempnam()+rename() below; WP_Filesystem may be FTP and cannot do the atomic local replace.
		if(!is_dir($sDirectory) || !is_writable($sDirectory)) return false;
		// tempnam creates the file exclusively. Its directory check prevents its system-temp fallback.
		$sTempPath = tempnam($sDirectory, 'tpfw-pdf-');
		if($sTempPath === false || realpath(dirname($sTempPath)) !== realpath($sDirectory))
		{
			if($sTempPath !== false) wp_delete_file($sTempPath);
			return false;
		}
		try
		{
			// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged,WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- the false or short result is handled below; the PDF is generated in the plugin's uploads directory.
			$iWritten = @file_put_contents($sTempPath, $sPDF);
			if($iWritten === false || $iWritten !== strlen($sPDF)) return false;
			// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged,WordPress.WP.AlternativeFunctions.rename_rename -- the false result is handled below; rename() is the atomic replace WP_Filesystem::move() does not guarantee.
			if(!@rename($sTempPath, trailingslashit($sDirectory) . $sNanoID . '.pdf')) return false;
			return true;
		}
		finally
		{
			if(file_exists($sTempPath)) wp_delete_file($sTempPath);
		}
	}



	/**
	 * Loads the shared admin script on this plugin's own settings pages and on the product
	 * edit screen.
	 *
	 * The product screen needs it for the colour reset buttons on the QR tabs, which reuse the
	 * same delegated handler as the settings screens.
	 *
	 * @return void
	 */
	public function enqueue_script_admin()
    {
		global $pagenow;

		$oScreen            = function_exists('get_current_screen') ? get_current_screen() : null;
		$bProductEditScreen = ($oScreen !== null && $oScreen->base === 'post' && $oScreen->post_type === 'product');

		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only check of the current admin screen to decide whether to enqueue assets; no state is changed.
		if($bProductEditScreen || (isset($pagenow) && $pagenow == 'admin.php' && isset($_GET['page']) && in_array(sanitize_text_field(wp_unslash($_GET['page'] ?? '')), array('tpfw-settings', 'tpfw-ticket-settings', 'tpfw-timeslot-ticket-settings', 'tpfw-pass-settings', 'tpfw-api-settings', 'tpfw-email-settings'), true)))
    	{
	        wp_register_script($this->sPrefix.'functions-admin', plugins_url('', __FILE__).'/js/functions-admin.js', array('jquery'), TPFW_VERSION, true);
	        wp_enqueue_script($this->sPrefix.'functions-admin');

	        // Only the product editor carries the redraw control, and only a shop manager sees it.
	        if($bProductEditScreen && $this->user_can_manage())
	        {
	        	wp_localize_script($this->sPrefix.'functions-admin', 'tpfwQrRedraw', array(
	        		'sAjaxUrl'   => admin_url('admin-ajax.php'),
	        		'aNonces'    => $this->get_ajax_nonces(array('ajax_qr_redraw_start', 'ajax_qr_redraw_cancel', 'ajax_qr_redraw_status')),
	        		'iPollMs'    => 30000,
	        		/* translators: 1: codes redrawn so far, 2: codes in total. */
	        		'sProgress'  => __('Redrawing %1$s of %2$s', 'tickets-passes-for-woocommerce'),
	        		/* translators: %s: number of codes that could not be written. */
	        		'sFailed'    => __('%s could not be written', 'tickets-passes-for-woocommerce'),
	        		'sDone'      => __('Redrawn just now', 'tickets-passes-for-woocommerce'),
	        		'sStarting'  => __('Starting...', 'tickets-passes-for-woocommerce'),
					'sActionFailed' => __('The action could not be completed. Please try again.', 'tickets-passes-for-woocommerce'),
	        	));
	        }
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
			<h1 class="wp-heading-inline"><?php esc_html_e('Tickets & Passes', 'tickets-passes-for-woocommerce'); ?></h1>
			<hr class="wp-header-end">
			<h2 class="nav-tab-wrapper">
				<?php foreach($aTabs as $sTabKey => $aTab): ?>
					<a href="<?php echo esc_url(get_admin_url().'admin.php?page='.$aTab[0]); ?>" class="nav-tab <?php echo esc_attr(($sTab == $sTabKey) ? 'nav-tab-active' : ''); ?>"<?php echo $sTab == $sTabKey ? ' aria-current="page"' : ''; ?>>
						<?php echo esc_html($aTab[1]); ?>
					</a>
				<?php endforeach; ?>
			</h2>
		<?php
		// .wrap is deliberately left open: each *-page-content.php template closes it.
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

		return '<p style="margin: 20px 0; padding: 12px; background: #f7f7f7; border-left: 3px solid #cccccc; font-size: 14px;">' . nl2br(esc_html($sNote)) . '</p>';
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
			// Escaped: the template body is HTML and only passes wp_kses_post(), which would keep
			// an <a href> a customer typed into their billing name.
			'{{customer_name}}' => esc_html($oOrder->get_billing_first_name() . ' ' . $oOrder->get_billing_last_name()),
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
			echo '<img src="' . esc_url($this->get_file_url('qr', $sNanoID, 'png', true)) . '" alt="' . esc_attr__('QR code', 'tickets-passes-for-woocommerce') . '" style="width: 200px; height: auto; margin: 0 auto;" />';
			echo '<p style="margin-top: 20px; font-size: 14px; text-align: center;">' . esc_html__('Ticket ID: ', 'tickets-passes-for-woocommerce') . esc_html($sNanoID) . '</p>';
			echo '</div>';
		$sImageHtml = ob_get_clean();

		return array(
			'{{site_name}}'     => get_bloginfo('name'),
			'{{site_url}}'      => get_site_url(),
			'{{site_login}}'    => wp_login_url(),
			'{{myaccount_url}}' => get_permalink(get_option('woocommerce_myaccount_page_id')),
			// Escaped: the template body is HTML and only passes wp_kses_post(), which would keep
			// an <a href> a customer typed into their billing name.
			'{{customer_name}}' => esc_html($oOrder->get_billing_first_name() . ' ' . $oOrder->get_billing_last_name()),
			'{{nano_id}}' 		=> $sNanoID,
			'{{qr_code_image}}' => $sImageHtml,
			'{{qr_code_link}}' 	=> $this->get_file_url('qr', $sNanoID, 'webp', true),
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
	 * @param object|null        $oGuestRow    The guest pass row: its own holder name replaces the line's.
	 * @return array Placeholder => replacement value.
	 */
	public function resend_pass_email_replacement($oOrder, $sNanoID, $sProductName, $oOrderLine, $bIsGuestPass = false, $oGuestRow = null)
	{
		$sQrType = $bIsGuestPass ? 'guest' : 'qr';
		$sFirstname = $oGuestRow ? (string)$oGuestRow->firstname : $oOrderLine->get_meta('tpfw_firstname', true);
		$sLastname  = $oGuestRow ? (string)$oGuestRow->lastname : $oOrderLine->get_meta('tpfw_lastname', true);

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
			echo esc_html__('Firstname', 'tickets-passes-for-woocommerce') . ': ' . esc_html($sFirstname) . '<br/>';
			echo esc_html__('Lastname', 'tickets-passes-for-woocommerce') . ': ' . esc_html($sLastname) . '<br/>';
			echo '</td>';
			echo '</tr>';
		
			echo '</tbody>';
			echo '</table>';
			echo '</td>';
		
			echo '<td style="vertical-align: top; width: 30%; padding: 10px; text-align: center;">';
			echo '<h3>' . esc_html__('Your QR Code', 'tickets-passes-for-woocommerce') . '</h3>';
			echo '<img src="' . esc_url($this->get_file_url($sQrType, $sNanoID, 'png', true)) . '" alt="' . esc_attr__('QR code', 'tickets-passes-for-woocommerce') . '" style="width: 100%; max-width: 150px; height: auto;" />';
			echo '</td>';
			echo '</tr>';
			echo '</table>';
		$sImageHtml = ob_get_clean();

		return array(
			'{{site_name}}'     => get_bloginfo('name'),
			'{{site_url}}'      => get_site_url(),
			'{{site_login}}'    => wp_login_url(),
			'{{myaccount_url}}' => get_permalink(get_option('woocommerce_myaccount_page_id')),
			// Escaped: the template body is HTML and only passes wp_kses_post(), which would keep
			// an <a href> a customer typed into their billing name.
			'{{customer_name}}' => esc_html($oOrder->get_billing_first_name() . ' ' . $oOrder->get_billing_last_name()),
			'{{nano_id}}' 		=> $sNanoID,
			'{{qr_code_image}}' => $sImageHtml,
			'{{qr_code_link}}' 	=> $this->get_file_url($sQrType, $sNanoID, 'webp', true),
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
											'{{customer_name}}'          => __('Name of the person who receives the pass', 'tickets-passes-for-woocommerce'),
											'{{buyer_name}}'             => __('Name of the person who bought the pass', 'tickets-passes-for-woocommerce'),
											'{{new_user_login_details}}' => __('Username of the new account and a link to choose its password', 'tickets-passes-for-woocommerce'),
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
											'{{customer_name}}'          => __('Name of the person who receives the pass', 'tickets-passes-for-woocommerce'),
											'{{buyer_name}}'             => __('Name of the person who bought the pass', 'tickets-passes-for-woocommerce'),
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
			echo '<img src="' . esc_url($this->get_file_url('qr', $sNanoID, 'png', true)) . '" alt="' . esc_attr__('QR code', 'tickets-passes-for-woocommerce') . '" style="width: 100%; max-width: 150px; height: auto;" />';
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
			'{{qr_code_link}}'           => $this->get_file_url('qr', $sNanoID, 'webp', true),
			'{{order_id}}'               => $oOrder->get_id(),
			'{{product_note}}'  => $this->render_product_note_html($this->get_product_note($oOrderLine->get_product_id())),
		);
	}



	/**
	 * Placeholder map for a gifted pass that also created an account for the recipient.
	 *
	 * Adds {{new_user_login_details}} - the username and a "set your password" link - on top of
	 * what the existing-user variant provides. No password is ever placed in the email.
	 *
	 * @param WC_Order      $oOrder          Order the pass was bought on.
	 * @param string        $sNanoID         Pass nano id.
	 * @param string        $sProductName    Product name shown in the details table.
	 * @param WC_Order_Item $oOrderLine      Order line carrying the recipient's name.
	 * @param string        $sUsername       Login for the account just created.
	 * @param string        $sSetPasswordURL One-time set-password link for that account.
	 * @return array Placeholder => replacement value.
	 */
	public function gifted_pass_email_new_user_replacement($oOrder, $sNanoID, $sProductName, $oOrderLine, $sUsername, $sSetPasswordURL)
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
			echo '<img src="' . esc_url($this->get_file_url('qr', $sNanoID, 'png', true)) . '" alt="' . esc_attr__('QR code', 'tickets-passes-for-woocommerce') . '" style="width: 100%; max-width: 150px; height: auto;" />';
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
			echo '<a href="' . esc_url($sSetPasswordURL) . '">' . esc_html__('Choose your password', 'tickets-passes-for-woocommerce') . '</a>';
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
			'{{qr_code_link}}'           => $this->get_file_url('qr', $sNanoID, 'webp', true),
			'{{order_id}}'               => $oOrder->get_id(),
			'{{product_note}}'  => $this->render_product_note_html($this->get_product_note($oOrderLine->get_product_id())),
		);
	}

	/**
	 * Resolves the WordPress account a pass belongs to, creating one when the address is new.
	 *
	 * A new account is created with a random password that is never sent anywhere; the recipient
	 * gets a one-time set-password link instead (the same mechanism as "Lost your password?"),
	 * so no credential ever travels in plain text through email.
	 *
	 * @param string $sEmail Holder's email address.
	 * @return array|false iUserID plus bUserExisted (and sSetPasswordURL for a new account), or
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

		// The address is the login, but wp_insert_user() refuses a login over 60 characters or
		// one another account already has (registered with this address as its username, or a
		// different address that sanitises to the same login). Cut it to 60 and add -2, -3...
		// until it is free; sanitize_user() strict output is ASCII, so substr() is safe.
		$sBaseLogin = substr(sanitize_user($sEmail, true), 0, 60);
		$sLogin     = $sBaseLogin;
		for($iSuffix = 2; username_exists($sLogin); $iSuffix++)
		{
			$sLogin = substr($sBaseLogin, 0, 60 - strlen('-' . $iSuffix)) . '-' . $iSuffix;
		}

		$sRandomPassword = wp_generate_password(24, true, true);
		$mUserID         = wp_create_user($sLogin, $sRandomPassword, $sEmail);

		// wp_create_user() returns a WP_Error - which is an OBJECT, and therefore truthy -
		// when the login is already taken (a different account registered under this address
		// as its username) or the address is rejected. The old `if($iUserID)` accepted that
		// error object and it was written straight into the pass row's user_id column as a
		// garbage id, silently binding the pass to nobody.
		if(is_wp_error($mUserID))
		{
			return false;
		}

		$oNewUser        = get_user_by('ID', (int) $mUserID);
		$mResetKey       = $oNewUser ? get_password_reset_key($oNewUser) : false;
		$sSetPasswordURL = (is_string($mResetKey) && $oNewUser)
			? network_site_url('wp-login.php?action=rp&key=' . rawurlencode($mResetKey) . '&login=' . rawurlencode($oNewUser->user_login), 'login')
			: wp_lostpassword_url();

		return array(
			'iUserID'         => (int)$mUserID,
			'bUserExisted'    => false,
			'sSetPasswordURL' => $sSetPasswordURL,
		);
	}
	/**
	 * Normalises the headers tpfw_custom_email() accepts into the single CRLF separated string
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
	 * @param string       $sSubject     Subject line; trimmed to 150 characters.
	 * @param string       $sMessage     HTML body, inserted between the WC header and footer.
	 * @param array|string $sHeaders     Headers, see build_mail_headers().
	 * @param array|string $aAttachments Attachment paths passed straight to the mailer.
	 * @return bool True when the mailer accepted the message.
	 */
	public function tpfw_custom_email($sEmail, $sSubject, $sMessage, $sHeaders, $aAttachments = "")
	{
		if(!filter_var($sEmail, FILTER_VALIDATE_EMAIL))
		{
			return false;
		}

		// Trimmed rather than refused: a long site name in "Your ticket for {{site_name}}" used
		// to make every resend silently return false with nothing logged.
		$sSubject = mb_substr($sSubject, 0, 150);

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
	 * Deletes a guest pass's generated QR image.
	 *
	 * Guest codes live in their own folder, so delete_qr_code() above never touched them - a
	 * cancelled pass left every guest image it had issued on disk, still fetchable by anyone
	 * holding the signed link that was mailed out. The check-in itself was always refused, but
	 * the image had no business surviving the pass it belongs to.
	 *
	 * @param string $sNanoID Guest pass nano id the .webp is named after.
	 * @return bool False when there was no such file.
	 */
	public function delete_guest_qr_code($sNanoID)
	{
		$sFilePath = $this->get_guest_upload_dir().$sNanoID.'.webp';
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
	 * Where each product type keeps its QR appearance settings.
	 *
	 * @var array<string,string> Check-in type => the meta key prefix its settings share.
	 */
	const QR_META_PREFIXES = array(
		'ticket'    => '_tpfw_ticket_qr_',
		'timeslot'  => '_tpfw_timeslot_qr_',
		'pass'      => '_tpfw_pass_qr_',
		'guestpass' => '_tpfw_guestpass_qr_',
	);



	/**
	 * (Re)writes the scanner QR image for one ticket, timeslot ticket or pass.
	 *
	 * Every caller wants the same code - the check-in URL for that nano id, at the size the
	 * scanner reads, in the colours and with the logo and caption chosen on the product's own
	 * edit screen - so the settings are read here rather than spelled out again per type.
	 *
	 * A logo whose attachment has since been deleted is dropped rather than passed on as a path
	 * that does not exist, and an unset colour falls back to a fixed default.
	 *
	 * @param int    $iProductID Product the QR settings belong to.
	 * @param string $sType      Check-in type; a key of QR_META_PREFIXES.
	 * @param string $sNanoID    Nano id, used both as the payload and as the file name.
	 * @return bool False when generation failed; the caller carries on either way.
	 */
	public function write_scanner_qr($iProductID, $sType, $sNanoID)
	{
		$sPrefix = self::QR_META_PREFIXES[$sType] ?? '';
		if($sPrefix === '') { return false; }

		$sLogoPath = null;
		$iLogoID   = (int)get_post_meta($iProductID, $sPrefix . 'logo_id', true);
		if($iLogoID > 0)
		{
			$sLogoPath = get_attached_file($iLogoID);
			if(!$sLogoPath || !file_exists($sLogoPath)) { $sLogoPath = null; }
		}

		$sBackground = get_post_meta($iProductID, $sPrefix . 'background_color', true);
		$sForeground = get_post_meta($iProductID, $sPrefix . 'foreground_color', true);
		$sLabelColor = get_post_meta($iProductID, $sPrefix . 'label_color', true);

		// A guest pass is checked in at its own route and its image lives in its own folder -
		// the scanner reads the URL out of the code, so the two have to agree.
		$bGuestPass = ($sType === 'guestpass');

		return $this->create_qr_code(
			get_rest_url() . 'tpfw/v1/scanner/checkin/' . $sNanoID . ($bGuestPass ? '/guest' : ''),
			300,
			10,
			(string)get_post_meta($iProductID, $sPrefix . 'label_text', true),
			$sLogoPath,
			$this->hex_to_color($sBackground !== '' ? $sBackground : '#FFFFFF'),
			$this->hex_to_color($sForeground !== '' ? $sForeground : '#000000'),
			$this->hex_to_color($sLabelColor !== '' ? $sLabelColor : '#000000'),
			$bGuestPass ? 'guest' : 'qr',
			$sNanoID
		);
	}



	/**
	 * Renders a QR code image to the upload directory that matches its type.
	 *
	 * @param string $sQRData          Payload encoded into the code - the check-in REST URL.
	 * @param int    $iSize            Image size in pixels.
	 * @param int    $iMargin          Quiet-zone margin in modules.
	 * @param string $sLabelText       Text printed under the code, '' for none.
	 * @param string $sFullLogoPath    Filesystem path to a centre logo, '' for none.
	 * @param object $oBackgroundColor Background colour object from hex_to_color().
	 * @param object $oForegroundColor Module colour object from hex_to_color().
	 * @param object $oLabelColor      Label text colour object from hex_to_color().
	 * @param string $sType            'qr', 'guest' or 'preview' - picks the target directory.
	 * @param string $sFileName        File name without extension, normally the NanoID.
	 * @return bool True when the image was written, false when the QR library threw.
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
	 * Turns a hex colour string into the QR library's Color object.
	 *
	 * Accepts #rrggbb and #rgb, with or without the leading #. Anything else, an empty value
	 * included, yields black. The library's Color constructor is typed `int`, so handing it the
	 * nulls sscanf() returns for a malformed string used to throw a TypeError in the middle
	 * of a product save or an order completion.
	 *
	 * @param string $sHexString Hex colour, e.g. '#1a2b3c', '#abc' or 'abc'.
	 * @return Color
	 */
	public function hex_to_color($sHexString)
	{
		include_once dirname(__FILE__).'/lib/qrcodegen/autoload.php';
		$sHex = sanitize_hex_color('#'.ltrim((string)$sHexString, '#'));
		if(!$sHex)
		{
			return new Color(0, 0, 0);
		}
		$sHex = ltrim($sHex, '#');
		if(strlen($sHex) === 3)
		{
			$sHex = $sHex[0].$sHex[0].$sHex[1].$sHex[1].$sHex[2].$sHex[2];
		}
		return new Color(hexdec(substr($sHex, 0, 2)), hexdec(substr($sHex, 2, 2)), hexdec(substr($sHex, 4, 2)));
	}


	
	/**
	 * Writes one data record, neutralising spreadsheet formula prefixes.
	 *
	 * @param resource $fh   Open file handle to write to.
	 * @param array    $aRow Row values, in order.
	 * @return int|false Byte length written, or false on failure (see fputcsv()).
	 */
	public function write_csv_row($fh, $aRow)
	{
		return fputcsv($fh, array_map(function($mCell)
		{
			return is_string($mCell) && $mCell !== '' && strpbrk($mCell[0], "=+-@\t\r") !== false
				? "'" . $mCell : $mCell;
		}, array_values($aRow)), ',', '"', '');
	}

	/**
	 * Ends an export that a failed read cut short with one row saying so; without it the file just
	 * stopped and looked complete. Nothing untrusted: the database's own error text is left out.
	 *
	 * @param resource $fh Open file handle to write to.
	 * @return void
	 */
	public function write_csv_error_row($fh)
	{
		$this->write_csv_row($fh, array(__('The export stopped here because the database could not be read. This file is incomplete. Please export it again.', 'tickets-passes-for-woocommerce')));
	}

	/**
	 * Loads the orders of one export batch's guest rows (user_id 0) in one read, so the row that
	 * prints the billing email finds them cached instead of reading each order on its own (about 3
	 * queries a row).
	 *
	 * @param object[] $aRows Rows with a user_id and an order_id.
	 * @return void
	 */
	public function prime_guest_orders($aRows)
	{
		$aOrderIDs = array();
		foreach($aRows as $oRow)
		{
			if((int)$oRow->user_id === 0 && (int)$oRow->order_id > 0) $aOrderIDs[(int)$oRow->order_id] = true;
		}
		if($aOrderIDs) wc_get_orders(array('limit' => -1, 'post__in' => array_keys($aOrderIDs)));
	}

	/**
	 * Lets go of the users, orders and products one export batch primed, so memory stays flat over a
	 * long export. Only this request's copy: a persistent object cache keeps its entries, and one
	 * that cannot flush just that is left alone.
	 *
	 * @return void
	 */
	public function free_export_batch()
	{
		if(wp_cache_supports('flush_runtime')) wp_cache_flush_runtime();
	}

	/**
	 * Spells a short #rgb colour out as #rrggbb; any other string comes back unchanged.
	 *
	 * sanitize_hex_color() accepts both forms, but the scanner, the settings preview and the
	 * contrast helpers only read six digits, so a short colour has to be widened before use.
	 *
	 * Untrusted: a stored option may hold anything, an array included. A non-string becomes '',
	 * so the string functions its callers use cannot throw on it.
	 *
	 * @param string $sHex Colour, with or without leading #.
	 * @return string '#rrggbb' for a short colour, '' for a non-string, else $sHex as given.
	 */
	public function expand_hex_color($sHex)
	{
		if(!is_string($sHex)) return '';
		if(!preg_match('/^#?([0-9a-f])([0-9a-f])([0-9a-f])$/i', $sHex, $aMatch))
		{
			return $sHex;
		}
		return '#'.$aMatch[1].$aMatch[1].$aMatch[2].$aMatch[2].$aMatch[3].$aMatch[3];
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
		$sHexA   = ltrim($this->expand_hex_color($sHexA), '#');
		$sHexB   = ltrim($this->expand_hex_color($sHexB), '#');
		$fWeight = max(0, min(1, $fWeight));

		$iR = round(hexdec(substr($sHexA, 0, 2)) + (hexdec(substr($sHexB, 0, 2)) - hexdec(substr($sHexA, 0, 2))) * $fWeight);
		$iG = round(hexdec(substr($sHexA, 2, 2)) + (hexdec(substr($sHexB, 2, 2)) - hexdec(substr($sHexA, 2, 2))) * $fWeight);
		$iB = round(hexdec(substr($sHexA, 4, 2)) + (hexdec(substr($sHexB, 4, 2)) - hexdec(substr($sHexA, 4, 2))) * $fWeight);

		return sprintf('#%02x%02x%02x', $iR, $iG, $iB);
	}

	/**
	 * Picks black or white - whichever reads better as text on top of $sHex - using a simple
	 * perceived-luminance check, so text sitting on an admin-picked accent colour stays legible.
	 *
	 * @param string $sHex '#rrggbb'.
	 * @return string '#1d2327' or '#ffffff'.
	 */
	public function get_contrast_text_color($sHex)
	{
		$aRgb = sscanf($this->expand_hex_color($sHex), '#%02x%02x%02x');
		if(!is_array($aRgb) || count($aRgb) < 3 || in_array(null, $aRgb, true))
		{
			return '#ffffff';
		}
		list($iRed, $iGreen, $iBlue) = $aRgb;
		$fLuminance = (0.299 * $iRed + 0.587 * $iGreen + 0.114 * $iBlue) / 255;
		return $fLuminance > 0.6 ? '#1d2327' : '#ffffff';
	}

	/**
	 * Renders a number+unit duration control that writes its value into a hidden seconds input.
	 *
	 * The hidden input keeps the field's original id and name, so the save handlers and the
	 * show/hide toggle JS - which both target elements by id - work unchanged. Shared by all
	 * three product types' admin panels.
	 *
	 * @param string $sId          Field id and POST name; also the hidden input carrying raw seconds.
	 * @param string $sLabel       Visible label.
	 * @param string $sDescription Optional inline description shown under the label.
	 * @param int    $iSeconds     Current value in seconds.
	 * @param string $sExtraClass  Extra class on the wrapping row, used by the toggle JS.
	 * @return void
	 */
	public function render_duration_field($sId, $sLabel, $sDescription, $iSeconds, $sExtraClass = '')
	{
		?>
		<p class="form-field <?php echo esc_attr($sId); ?>_field tpfw-duration-field <?php echo esc_attr($sExtraClass); ?>">
			<label for="<?php echo esc_attr($sId); ?>_number"><?php echo esc_html($sLabel); ?></label>
			<span class="tpfw-duration-control">
				<input type="number" min="1" step="1" class="tpfw-duration-number" id="<?php echo esc_attr($sId); ?>_number" />
				<select class="tpfw-duration-unit">
					<option value="1"><?php echo esc_html__('Seconds', 'tickets-passes-for-woocommerce'); ?></option>
					<option value="60"><?php echo esc_html__('Minutes', 'tickets-passes-for-woocommerce'); ?></option>
					<option value="3600"><?php echo esc_html__('Hours', 'tickets-passes-for-woocommerce'); ?></option>
					<option value="86400"><?php echo esc_html__('Days', 'tickets-passes-for-woocommerce'); ?></option>
					<option value="604800"><?php echo esc_html__('Weeks', 'tickets-passes-for-woocommerce'); ?></option>
				</select>
			</span>
			<input type="hidden" class="tpfw-duration-seconds" id="<?php echo esc_attr($sId); ?>" name="<?php echo esc_attr($sId); ?>" value="<?php echo esc_attr($iSeconds); ?>" />
			<?php if(!empty($sDescription)) : ?>
			<span class="description"><?php echo esc_html($sDescription); ?></span>
			<?php endif; ?>
		</p>
		<?php
	}

	/**
	 * AJAX body shared by every "preview this QR design" endpoint.
	 *
	 * The four product-type callbacks differed only in their nonce name, $_POST key prefix and
	 * response key, all of which derive from the type key, so the whole body lives here once.
	 * The nonce is tpfw_ajax_settings_preview_{$sType}_qr, the fields {$sType}_qr_*, and the
	 * response always answers with sPreviewURL. Admin only. The image is written to the preview
	 * upload directory keyed by product id, so repeated previews overwrite rather than accumulate.
	 *
	 * @param string $sType Type key: 'pass', 'guestpass', 'ticket' or 'timeslot'.
	 * @return void Sends a JSON envelope through wp_send_json_success()/wp_send_json_error() and exits.
	 */
	public function render_qr_preview($sType)
	{
		$response = array();
		check_ajax_referer('tpfw_ajax_settings_preview_'.$sType.'_qr', 'security');
		if(!$this->user_can_manage())
		{
			$response['sMessage'] = __('Current user does not have admin privileges', 'tickets-passes-for-woocommerce');
			wp_send_json_error($response);
		}

		// absint(), not the posted string: this is fed to get_attached_file(), which expects an
		// attachment id, and the loose "> 0" it replaces let any non-numeric string through.
		$sLogoImageDir = null;
		$iLogoImageID  = absint($_POST[$sType.'_qr_image_id'] ?? 0);
		if($iLogoImageID > 0)
		{
			$sLogoImageDir = get_attached_file($iLogoImageID);
			if(!$sLogoImageDir || !file_exists($sLogoImageDir))
			{
				$sLogoImageDir = null;
			}
		}

		$post_id = absint($_POST['post_id'] ?? 0);
		if($post_id <= 0)
		{
			$response['sMessage'] = __('Could not find the post id', 'tickets-passes-for-woocommerce');
			wp_send_json_error($response);
		}

		$sPreviewName = $post_id.'-'.$sType.'-preview';
		$bCreated     = $this->create_qr_code(
			$sPreviewName,
			300,
			10,
			sanitize_text_field(wp_unslash($_POST[$sType.'_qr_text'] ?? '')),
			$sLogoImageDir,
			$this->hex_to_color(sanitize_text_field(wp_unslash($_POST[$sType.'_qr_hex_background_color'] ?? '')) ?: '#FFFFFF'),
			$this->hex_to_color(sanitize_text_field(wp_unslash($_POST[$sType.'_qr_hex_foreground_color'] ?? '')) ?: '#000000'),
			$this->hex_to_color(sanitize_text_field(wp_unslash($_POST[$sType.'_qr_hex_label_color'] ?? '')) ?: '#000000'),
			'preview',
			$sPreviewName,
		);
		if(!$bCreated)
		{
			$response['sMessage'] = __('The preview could not be generated. Please try again.', 'tickets-passes-for-woocommerce');
			wp_send_json_error($response);
		}

		$response['sPreviewURL'] = $this->get_file_url('preview', $sPreviewName);
		$response['sMessage']    = __('QR code preview image created', 'tickets-passes-for-woocommerce');
		wp_send_json_success($response);
	}

	/**
	 * Renders one "QR Appearance + Preview" product panel.
	 *
	 * The four QR tabs (pass, guest pass, ticket, timeslot) are the same two cards; the meta
	 * keys (_tpfw_{$sType}_qr_*), CSS hooks (tpfw-{$sType}-qr-*) and preview filename all
	 * derive from the type key, so the whole panel renders from here. Each value falls back
	 * to the shipped default when its meta key has never been saved.
	 *
	 * @param string $sType         Type key: 'pass', 'guestpass', 'ticket' or 'timeslot'.
	 * @param string $sPanelID      id attribute of the WooCommerce panel div.
	 * @param string $sCardModifier tpfw-card--{modifier} accent class: 'annual', 'guest', 'ticket' or 'timeslot'.
	 * @param string $sKicker       Translated small heading shown above the product name on the preview card.
	 * @return void
	 */
	public function render_qr_tab($sType, $sPanelID, $sCardModifier, $sKicker)
	{
		global $post;
		// The panel is only ever rendered inside the product edit screen, where $post exists.
		// Bailing rather than dereferencing null keeps a third-party call site from fataling.
		if(empty($post)) { return; }

		$aQRColorDefaults = array('label' => '#000000', 'background' => '#FFFFFF', 'foreground' => '#000000');
		// Named rather than repeated as literals: the reset buttons on these three rows hand the
		// same values back, so the shipped default has one place to change.
		$sBackgroundHexColor = $aQRColorDefaults['background'];
		$sForegroundHexColor = $aQRColorDefaults['foreground'];
		$sLabelHexColor      = $aQRColorDefaults['label'];
		$sLabelText          = '';
		$iLogoID             = '';
		$sPreviewImage       = '';

		if(file_exists($this->get_preview_qr_upload_dir().$post->ID.'-'.$sType.'-preview.webp'))
		{
			$sPreviewImage = $this->get_file_url('preview', $post->ID.'-'.$sType.'-preview');
		}

		if(get_post_meta($post->ID, '_tpfw_'.$sType.'_qr_background_color', true) != NULL && get_post_meta($post->ID, '_tpfw_'.$sType.'_qr_background_color', true) != "")
		{
			$sBackgroundHexColor = get_post_meta($post->ID, '_tpfw_'.$sType.'_qr_background_color', true);
		}

		if(get_post_meta($post->ID, '_tpfw_'.$sType.'_qr_foreground_color', true) != NULL && get_post_meta($post->ID, '_tpfw_'.$sType.'_qr_foreground_color', true) != "")
		{
			$sForegroundHexColor = get_post_meta($post->ID, '_tpfw_'.$sType.'_qr_foreground_color', true);
		}

		if(get_post_meta($post->ID, '_tpfw_'.$sType.'_qr_label_color', true) != NULL && get_post_meta($post->ID, '_tpfw_'.$sType.'_qr_label_color', true) != "")
		{
			$sLabelHexColor = get_post_meta($post->ID, '_tpfw_'.$sType.'_qr_label_color', true);
		}

		if(get_post_meta($post->ID, '_tpfw_'.$sType.'_qr_label_text', true) != NULL && get_post_meta($post->ID, '_tpfw_'.$sType.'_qr_label_text', true) != "")
		{
			$sLabelText = get_post_meta($post->ID, '_tpfw_'.$sType.'_qr_label_text', true);
		}

		if(get_post_meta($post->ID, '_tpfw_'.$sType.'_qr_logo_id', true) != NULL && get_post_meta($post->ID, '_tpfw_'.$sType.'_qr_logo_id', true) != "")
		{
			$iLogoID = get_post_meta($post->ID, '_tpfw_'.$sType.'_qr_logo_id', true);
		}
		?>
		<div id='<?php echo esc_attr($sPanelID); ?>' class='panel woocommerce_options_panel'>
			<div class="tpfw-qr-layout">
				<div class="tpfw-card tpfw-card--<?php echo esc_attr($sCardModifier); ?> tpfw-qr-fields-card">
					<div class="tpfw-card-header">
						<svg class="tpfw-card-icon" viewBox="0 0 24 24" aria-hidden="true"><path d="M4 4h6v6H4zM14 4h6v6h-6zM4 14h6v6H4z"/><path d="M14 14h2v2h-2zM18 18h2v2h-2z"/></svg>
						<h3 class="tpfw-card-title"><?php echo esc_html__('QR Appearance', 'tickets-passes-for-woocommerce'); ?></h3>
					</div>
					<div class="tpfw-card-body">
						<p class="form-field tpfw-qr-text-field">
							<label for="tpfw-<?php echo esc_attr($sType); ?>-qr-text"><?php echo esc_html__('Label Text', 'tickets-passes-for-woocommerce'); ?></label>
							<input type="text" id="tpfw-<?php echo esc_attr($sType); ?>-qr-text" name="_tpfw_<?php echo esc_attr($sType); ?>_qr_label_text" class="tpfw-<?php echo esc_attr($sType); ?>-qr-text" value="<?php echo esc_attr($sLabelText); ?>">
						</p>

						<p class="form-field">
							<label for="tpfw-<?php echo esc_attr($sType); ?>-label-color"><?php echo esc_html__('Label Color', 'tickets-passes-for-woocommerce'); ?></label>
							<span class="tpfw-color-control">
								<input type="text" id="tpfw-<?php echo esc_attr($sType); ?>-label-color" name="_tpfw_<?php echo esc_attr($sType); ?>_qr_label_color" class="tpfw-<?php echo esc_attr($sType); ?>-qr-label-hexcolor" value="<?php echo esc_attr($sLabelHexColor); ?>">
								<input type="color" class="tpfw-<?php echo esc_attr($sType); ?>-qr-label-colorpicker colorpick-eyedropper-input-trigger" value="<?php echo esc_attr($sLabelHexColor); ?>">
								<button type="button" class="button tpfw-color-reset" data-tpfw-default="<?php echo esc_attr($aQRColorDefaults['label']); ?>" title="<?php echo esc_attr__('Reset to the default color', 'tickets-passes-for-woocommerce'); ?>" aria-label="<?php echo esc_attr__('Reset to the default color', 'tickets-passes-for-woocommerce'); ?>"><span class="dashicons dashicons-image-rotate" aria-hidden="true"></span></button>
							</span>
						</p>

						<p class="form-field">
							<label for="tpfw-<?php echo esc_attr($sType); ?>-background-color"><?php echo esc_html__('Background Color', 'tickets-passes-for-woocommerce'); ?></label>
							<span class="tpfw-color-control">
								<input type="text" id="tpfw-<?php echo esc_attr($sType); ?>-background-color" name="_tpfw_<?php echo esc_attr($sType); ?>_qr_background_color" class="tpfw-<?php echo esc_attr($sType); ?>-qr-background-hexcolor" value="<?php echo esc_attr($sBackgroundHexColor); ?>">
								<input type="color" class="tpfw-<?php echo esc_attr($sType); ?>-qr-background-colorpicker colorpick-eyedropper-input-trigger" value="<?php echo esc_attr($sBackgroundHexColor); ?>">
								<button type="button" class="button tpfw-color-reset" data-tpfw-default="<?php echo esc_attr($aQRColorDefaults['background']); ?>" title="<?php echo esc_attr__('Reset to the default color', 'tickets-passes-for-woocommerce'); ?>" aria-label="<?php echo esc_attr__('Reset to the default color', 'tickets-passes-for-woocommerce'); ?>"><span class="dashicons dashicons-image-rotate" aria-hidden="true"></span></button>
							</span>
						</p>

						<p class="form-field">
							<label for="tpfw-<?php echo esc_attr($sType); ?>-foreground-color"><?php echo esc_html__('Foreground Color', 'tickets-passes-for-woocommerce'); ?></label>
							<span class="tpfw-color-control">
								<input type="text" id="tpfw-<?php echo esc_attr($sType); ?>-foreground-color" name="_tpfw_<?php echo esc_attr($sType); ?>_qr_foreground_color" class="tpfw-<?php echo esc_attr($sType); ?>-qr-foreground-hexcolor" value="<?php echo esc_attr($sForegroundHexColor); ?>">
								<input type="color" class="tpfw-<?php echo esc_attr($sType); ?>-qr-foreground-colorpicker colorpick-eyedropper-input-trigger" value="<?php echo esc_attr($sForegroundHexColor); ?>">
								<button type="button" class="button tpfw-color-reset" data-tpfw-default="<?php echo esc_attr($aQRColorDefaults['foreground']); ?>" title="<?php echo esc_attr__('Reset to the default color', 'tickets-passes-for-woocommerce'); ?>" aria-label="<?php echo esc_attr__('Reset to the default color', 'tickets-passes-for-woocommerce'); ?>"><span class="dashicons dashicons-image-rotate" aria-hidden="true"></span></button>
							</span>
						</p>
					</div>
				</div>

				<div class="tpfw-card tpfw-card--<?php echo esc_attr($sCardModifier); ?> tpfw-qr-preview-card">
					<div class="tpfw-card-header">
						<svg class="tpfw-card-icon" viewBox="0 0 24 24" aria-hidden="true"><path d="M2 12s3.5-6 10-6 10 6 10 6-3.5 6-10 6-10-6-10-6z"/><circle cx="12" cy="12" r="2.5"/></svg>
						<h3 class="tpfw-card-title"><?php echo esc_html__('Preview', 'tickets-passes-for-woocommerce'); ?></h3>
					</div>
					<div class="tpfw-card-body tpfw-card-body--preview">
						<div class="tpfw-qr-preview-col">
							<div class="tpfw-pass-card tpfw-<?php echo esc_attr($sType === 'pass' ? 'pass-own' : $sType.'-pass'); ?>-card" style="--tpfw-pass-fg: <?php echo esc_attr($sForegroundHexColor); ?>; --tpfw-pass-bg: <?php echo esc_attr($sBackgroundHexColor); ?>; --tpfw-pass-header-text: <?php echo esc_attr($this->get_contrast_text_color($sForegroundHexColor)); ?>;">
								<div class="tpfw-pass-card-header">
									<span class="tpfw-pass-card-kicker"><?php echo esc_html($sKicker); ?></span>
									<span class="tpfw-pass-card-name"><?php echo esc_html(get_the_title($post->ID)); ?></span>
								</div>
								<div class="tpfw-pass-card-qr">
									<img class="tpfw-<?php echo esc_attr($sType); ?>-qr-preview-image" src="<?php echo esc_url($sPreviewImage); ?>" alt="">
									<input type="text" style="display: none" class="tpfw-<?php echo esc_attr($sType); ?>-qr-logo-id" name="_tpfw_<?php echo esc_attr($sType); ?>_qr_logo_id" value="<?php echo esc_attr($iLogoID); ?>">
								</div>
							</div>

							<div class="tpfw-button-group">
								<input type="button" class="button button-primary tpfw-<?php echo esc_attr($sType); ?>-qr-upload" value="<?php echo esc_attr__('Upload Logo', 'tickets-passes-for-woocommerce'); ?>">
								<input type="button" class="button button-secondary tpfw-<?php echo esc_attr($sType); ?>-qr-remove" value="<?php echo esc_attr__('Remove Logo', 'tickets-passes-for-woocommerce'); ?>" style="<?php echo esc_attr(empty($iLogoID) ? 'display:none;' : ''); ?>">
								<input type="button" data-attr-postid="<?php echo esc_attr($post->ID); ?>" class="button button-primary tpfw-<?php echo esc_attr($sType); ?>-qr-preview" value="<?php echo esc_attr__('Preview QR', 'tickets-passes-for-woocommerce'); ?>">
							</div>

							<?php $this->render_qr_redraw_control($sType, (int) $post->ID); ?>
						</div>
					</div>
				</div>
			</div>
		</div>
		<?php
	}

	/**
	 * The "redraw the codes already issued" control under the QR preview.
	 *
	 * The settings above only ever applied to codes issued after they were saved - an image is
	 * painted once, when the code is issued, and never touched again. This is how the shop owner
	 * applies them to the ones already out there, and it is deliberately a button rather than
	 * something that happens on save: repainting codes people are holding is their decision.
	 *
	 * Everything here is inert without the redraw class, which is loaded in wp-admin only, so a
	 * third-party call to render_qr_tab() on the front end prints nothing instead of fataling.
	 *
	 * @param string $sType      Type key: 'pass', 'guestpass', 'ticket' or 'timeslot'.
	 * @param int    $iProductID Product being edited.
	 * @return void Prints the control.
	 */
	public function render_qr_redraw_control($sType, $iProductID)
	{
		if(!class_exists('TPFW_QR_Redraw') || !$this->user_can_manage()) { return; }

		$aStatus = TPFW_QR_Redraw::status($iProductID, $sType);
		?>
		<div class="tpfw-qr-redraw" data-tpfw-redraw-product="<?php echo esc_attr($iProductID); ?>" data-tpfw-redraw-type="<?php echo esc_attr($sType); ?>">
			<?php if($aStatus['total'] < 1 && !$aStatus['running']) : ?>
				<p class="description tpfw-qr-redraw-none"><?php echo esc_html__('No codes issued yet - new ones are drawn with the settings above.', 'tickets-passes-for-woocommerce'); ?></p>
			<?php else : ?>
				<?php
				// Idle: what exists on the left, the one action on the right. The running state
				// below replaces this row rather than appearing under it, so the column does not
				// grow and shrink while someone watches the bar.
				?>
				<div class="tpfw-qr-redraw-row"<?php echo $aStatus['running'] ? ' hidden' : ''; ?>>
					<div class="tpfw-qr-redraw-state">
						<span class="tpfw-qr-redraw-headline">
							<?php
							printf(
								/* translators: %s: number of QR codes already issued for this product. */
								esc_html(_n('%s code issued', '%s codes issued', (int) $aStatus['total'], 'tickets-passes-for-woocommerce')),
								esc_html(number_format_i18n((int) $aStatus['total']))
							);
							?>
						</span>
						<span class="tpfw-qr-redraw-sub<?php echo (int) $aStatus['failed'] > 0 ? ' tpfw-qr-redraw-sub--warn' : ''; ?>">
							<?php
							if((int) $aStatus['failed'] > 0)
							{
								printf(
									/* translators: %s: number of codes that could not be written. */
									esc_html(_n('%s could not be written', '%s could not be written', (int) $aStatus['failed'], 'tickets-passes-for-woocommerce')),
									esc_html(number_format_i18n((int) $aStatus['failed']))
								);
							}
							elseif($aStatus['finished'] > 0)
							{
								printf(
									/* translators: %s: date and time the last redraw finished. */
									esc_html__('Redrawn %s', 'tickets-passes-for-woocommerce'),
									esc_html(wp_date(get_option('date_format').' '.get_option('time_format'), (int) $aStatus['finished']))
								);
							}
							else
							{
								echo esc_html__('Drawn with the settings they were sold under', 'tickets-passes-for-woocommerce');
							}
							?>
						</span>
					</div>
					<button type="button" class="button tpfw-qr-redraw-start"><?php echo esc_html__('Redraw', 'tickets-passes-for-woocommerce'); ?></button>
				</div>

				<div class="tpfw-qr-redraw-running"<?php echo $aStatus['running'] ? '' : ' hidden'; ?>>
					<div class="tpfw-qr-redraw-running-top">
						<?php
						// Printed here as well as by the script: opening the product while a run is
						// going shows the bar immediately, and the first poll is up to 30 seconds
						// away - long enough for a bare unlabelled bar to look broken.
						?>
						<span class="tpfw-qr-redraw-count">
							<?php
							if($aStatus['running'])
							{
								printf(
									/* translators: 1: codes redrawn so far, 2: codes in total. */
									esc_html__('Redrawing %1$s of %2$s', 'tickets-passes-for-woocommerce'),
									esc_html(number_format_i18n((int) $aStatus['done'])),
									esc_html(number_format_i18n((int) $aStatus['total']))
								);
							}
							?>
						</span>
						<button type="button" class="button-link tpfw-qr-redraw-cancel"><?php echo esc_html__('Cancel', 'tickets-passes-for-woocommerce'); ?></button>
					</div>
					<progress class="tpfw-qr-redraw-bar" max="<?php echo esc_attr(max(1, (int) $aStatus['total'])); ?>" value="<?php echo esc_attr((int) $aStatus['done']); ?>"></progress>
				</div>

				<p class="description tpfw-qr-redraw-unsaved" hidden><?php echo esc_html__('Save the product to redraw with these settings.', 'tickets-passes-for-woocommerce'); ?></p>
			<?php endif; ?>
		</div>
		<?php
	}

	/**
	 * Persists one QR panel's five fields and regenerates its preview image.
	 *
	 * Empty fields delete their meta rather than storing an empty string, so the defaults in
	 * render_qr_tab() apply again. Per-type extras (the pass sales window, the guest pass
	 * profile image, the timeslot toggles) are not QR fields and stay in each product class's
	 * save callback next to its call to this.
	 *
	 * Note: the pass, guest pass and ticket copies this replaces saved the label colour
	 * conditional on the label *text* being non-empty - a copy-paste slip only the timeslot
	 * copy had fixed. The colour now follows its own value everywhere.
	 *
	 * @param string $sType   Type key: 'pass', 'guestpass', 'ticket' or 'timeslot'.
	 * @param int    $iPostID Product id being saved.
	 * @return void
	 */
	public function save_qr_tab($sType, $iPostID)
	{
		$aValues = array();
		foreach(array('label_text', 'label_color', 'background_color', 'foreground_color', 'logo_id') as $sField)
		{
			// phpcs:ignore WordPress.Security.NonceVerification.Missing -- WooCommerce verifies woocommerce_meta_nonce in WC_Admin_Meta_Boxes::save_meta_boxes() before firing the woocommerce_process_product_meta_* hook this runs on.
			$sValue = sanitize_text_field(wp_unslash($_POST['_tpfw_'.$sType.'_qr_'.$sField] ?? ''));
			// Validate by shape: colours must be hex, the logo id an attachment id. A value that
			// fails is dropped rather than stored, so hex_to_color() never sees garbage later.
			// #rgb is stored as #rrggbb, the only form the preview and <input type=color> read.
			if(str_ends_with($sField, '_color'))
			{
				$sValue = $this->expand_hex_color((string) sanitize_hex_color($sValue));
			}
			elseif($sField === 'logo_id')
			{
				$sValue = absint($sValue) > 0 ? (string) absint($sValue) : '';
			}
			if(!empty($sValue))
			{
				// Stored raw: escaping belongs at output. esc_attr() here used to write "&amp;"
				// into the label text, which the QR renderer then printed literally.
				update_post_meta($iPostID, '_tpfw_'.$sType.'_qr_'.$sField, $sValue);
			}
			else
			{
				delete_post_meta($iPostID, '_tpfw_'.$sType.'_qr_'.$sField);
			}
			$aValues[$sField] = $sValue;
		}

		$sLogoImageDir = null;
		if($aValues['logo_id'] != null && $aValues['logo_id'] != "" && $aValues['logo_id'] > 0)
		{
			$sLogoImageDir = get_attached_file($aValues['logo_id']);
			if(!file_exists($sLogoImageDir))
			{
				$sLogoImageDir = null;
			}
		}

		$sPreviewName = $iPostID.'-'.$sType.'-preview';
		$this->create_qr_code(
			'Random '.$sType.' Preview Data',
			300,
			10,
			$aValues['label_text'],
			$sLogoImageDir,
			$this->hex_to_color($aValues['background_color'] ?: '#FFFFFF'),
			$this->hex_to_color($aValues['foreground_color'] ?: '#000000'),
			$this->hex_to_color($aValues['label_color'] ?: '#000000'),
			'preview',
			$sPreviewName,
		);
	}

	/**
	 * Builds the inline custom-property style the front end blocks are themed with.
	 *
	 * Each product type stores its own palette under its own prefix ('sTicketColor',
	 * 'sPassColor', 'sTimeslotColor'), but the properties they feed are the same, so the
	 * lookup lives here rather than being repeated per product type.
	 *
	 * @param string $sSettingPrefix General settings key prefix, e.g. 'sTicketColor'.
	 * @return string Ready for a style attribute.
	 */
	public function get_front_color_style($sSettingPrefix)
	{
		$aGeneralSettings = get_option('tpfw_general_settings_options');
		$sColorAccent     = !empty($aGeneralSettings[$sSettingPrefix.'Accent'])     ? $aGeneralSettings[$sSettingPrefix.'Accent']     : '#000000';
		$sColorText       = !empty($aGeneralSettings[$sSettingPrefix.'Text'])       ? $aGeneralSettings[$sSettingPrefix.'Text']       : '#000000';
		$sColorBorder     = !empty($aGeneralSettings[$sSettingPrefix.'Border'])     ? $aGeneralSettings[$sSettingPrefix.'Border']     : '#c3c4c7';
		$sColorBackground = !empty($aGeneralSettings[$sSettingPrefix.'Background']) ? $aGeneralSettings[$sSettingPrefix.'Background'] : '#ffffff';
		$sColorHint       = !empty($aGeneralSettings[$sSettingPrefix.'Hint'])       ? $aGeneralSettings[$sSettingPrefix.'Hint']       : '#646970';
		// Calendar-only, and only the Ticket tab exposes them so far; a prefix without them
		// falls back to the neutral pair the card design was drawn with.
		$sColorDayName    = !empty($aGeneralSettings[$sSettingPrefix.'DayName'])    ? $aGeneralSettings[$sSettingPrefix.'DayName']    : '#646970';
		$sColorNavTitle   = !empty($aGeneralSettings[$sSettingPrefix.'NavTitle'])   ? $aGeneralSettings[$sSettingPrefix.'NavTitle']   : '#000000';

		return sprintf(
			'--tpfw-accent:%s;--tpfw-accent-fg:%s;--tpfw-ink:%s;--tpfw-border:%s;--tpfw-bg:%s;--tpfw-hint:%s;--tpfw-dayname:%s;--tpfw-navtitle:%s;',
			esc_attr($sColorAccent),
			esc_attr($this->get_contrast_text_color($sColorAccent)),
			esc_attr($sColorText),
			esc_attr($sColorBorder),
			esc_attr($sColorBackground),
			esc_attr($sColorHint),
			esc_attr($sColorDayName),
			esc_attr($sColorNavTitle)
		);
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
	public function get_api_settings_options($bDefaultsOnly = false)
	{
		$aDefaults = array(
			'bEnableAPI'     => 0,
			'bEnableScanner' => 1,
			'status_200'     => '#008a20', // one step darker than core's: the scanner writes white on it, which needs 4.5:1
			'status_202'     => '#dba617',
			'status_406'     => '#d63638',
		);
		if($bDefaultsOnly)
		{
			return $aDefaults;
		}
		$aSaved = get_option('tpfw_api_settings_options', false);
		if(!is_array($aSaved))
		{
			return $aDefaults;
		}
		// Only the colours are back-filled. The two toggles are deliberately left absent when a
		// pre-toggle save never wrote them: is_api_enabled()/is_scanner_enabled() read a missing
		// key as "on", and merging a 0 in here would switch an upgraded site's API off.
		foreach(array('status_200', 'status_202', 'status_406') as $sColorKey)
		{
			// A #rgb saved before the sanitizer widened it would paint the scanner's result red.
			$aSaved[$sColorKey] = $this->expand_hex_color($aSaved[$sColorKey] ?? '');
			if(empty($aSaved[$sColorKey]))
			{
				$aSaved[$sColorKey] = $aDefaults[$sColorKey];
			}
		}
		return $aSaved;
	}
	/**
	 * Whether the built-in scanner page should be served.
	 *
	 * Sites that saved their API settings before the scanner had its own switch have no
	 * bEnableScanner key at all, and for them the scanner was on - so a missing key has to keep
	 * meaning on, or their door would go dark on update.
	 *
	 * This used to return false whenever the API toggle was off, which made the two switches one
	 * switch: an admin who only wanted the built-in scanner had to expose the endpoints to
	 * external callers as well. The scanner page still calls the check-in endpoint, so the routes
	 * are registered for either toggle - what the API toggle controls is whether an outside
	 * caller may authenticate against them (see get_scanner_user()).
	 *
	 * @return bool
	 */
	public function is_scanner_enabled()
	{
		$aSettings = $this->get_api_settings_options();

		return !isset($aSettings['bEnableScanner']) || (bool)$aSettings['bEnableScanner'];
	}


	/**
	 * Whether external callers may use the check-in API.
	 *
	 * A missing key means on: only a site that has never saved this screen can be missing it, and
	 * the endpoints were unconditional before the toggle existed.
	 *
	 * @return bool
	 */
	public function is_api_enabled()
	{
		$aSettings = $this->get_api_settings_options();

		return !isset($aSettings['bEnableAPI']) || (bool)$aSettings['bEnableAPI'];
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
		// WooCommerce renamed the handle to wc-jquery-tiptip; older versions register jquery-tiptip.
		// WordPress drops a script whose dependency is not registered, so depend only on one that is.
		$aDeps = array('jquery');
		foreach(array('wc-jquery-tiptip', 'jquery-tiptip') as $sHandle)
		{
			if(wp_script_is($sHandle, 'registered'))
			{
				$aDeps[] = $sHandle;
				break;
			}
		}
		wp_enqueue_script($this->sPrefix.'help-tip-init', plugins_url('js/help-tip-init.js', __FILE__), $aDeps, TPFW_VERSION, true);
	}
	/**
	 * Keeps the Inventory tab's stock fields visible on Ticket and Pass products.
	 *
	 * WooCommerce's product-type handler hides every "show_if_*" element and re-shows only the
	 * ones tagged for the current type; the stock quantity block is tagged for simple and
	 * variable only, so on a Ticket or Pass with "Manage stock" ticked the quantity fields were
	 * invisible on load. Tagging them for our types before WooCommerce's script runs lets its own
	 * logic handle them - no per-type JavaScript, and it survives a type switch in the dropdown.
	 *
	 * @return void
	 */
	public function tag_inventory_fields_for_custom_types()
	{
		$oScreen = function_exists('get_current_screen') ? get_current_screen() : null;
		if($oScreen === null || $oScreen->base !== 'post' || $oScreen->post_type !== 'product') return;
		if(!wp_script_is('wc-admin-product-meta-boxes', 'registered')) return;

		wp_add_inline_script(
			'wc-admin-product-meta-boxes',
			'jQuery(function($){$("#inventory_product_data ._manage_stock_field,#inventory_product_data .stock_fields").addClass("show_if_tpfw-ticket show_if_tpfw-pass");});',
			'before'
		);
	}
	/**
	 * Returns the scanner/admin WP_User for the current REST request, or false.
	 *
	 * The plugin never sees a password. By the time a permission callback runs, WordPress core
	 * has already authenticated the request one of two ways, or refused it with a 401:
	 *
	 *   - login cookie + X-WP-Nonce, which is how the built-in /check-in/ page comes in. A cookie
	 *     without a valid nonce leaves the current user at 0, so a third-party page cannot ride
	 *     a staff member's session (rest_cookie_check_errors()).
	 *   - HTTP Basic carrying an Application Password, which is how an outside scanner app
	 *     comes in. Core validates it (wp_validate_application_password()) with its own
	 *     throttling and lockout hooks; the account's real login password is not accepted there.
	 *
	 * This used to decode the Basic header and run core's password check itself, which accepted
	 * the real password and reimplemented a login screen inside a REST callback. Now the only
	 * question left for the plugin is who the caller is and whether they may scan.
	 *
	 * @return WP_User|false The user, when they are allowed to scan.
	 */
	public function get_scanner_user()
	{
		if(!is_user_logged_in()) return false;

		// The built-in scanner page is same-origin and comes in on the cookie path; anything else -
		// an Application Password, or a JWT/OAuth plugin hooked on determine_current_user - is an
		// outside caller. Core sets $wp_rest_auth_cookie only when a valid login cookie signed the
		// caller in (rest_cookie_collect_status()), and rest_cookie_check_errors() has already
		// dropped such a caller to user 0 without a valid nonce. So with the API off, only that
		// path passes. This is the single gate the "Enable API" toggle closes, and it lives here
		// rather than in the permission callbacks so every route resolving a user through this
		// method is covered by it.
		if(!$this->is_api_enabled() && (rest_get_authenticated_app_password() !== null || !isset($GLOBALS['wp_rest_auth_cookie']) || $GLOBALS['wp_rest_auth_cookie'] !== true)) return false;

		$oUser = wp_get_current_user();
		return $this->user_can_scan($oUser) ? $oUser : false;
	}
	/**
	 * Single definition of who is allowed to check people in, so the REST endpoints and the
	 * standalone scanner page cannot drift apart on who gets let through.
	 *
	 * @param WP_User|mixed $oUser Candidate user.
	 * @return bool True for the 'tpfw_scanner' role or anyone holding manage_woocommerce.
	 */
	public function user_can_scan($oUser)
	{
		if(!$oUser || !is_a($oUser, 'WP_User') || !$oUser->ID) return false;

		// The dedicated door-staff role, or anyone who may already administer this plugin.
		// The second test is a capability rather than the literal 'administrator' role it
		// replaced: once the admin screens moved to manage_woocommerce, a Shop Manager could
		// cancel and resend tickets in wp-admin but was refused by the scanner at the door.
		// Testing the capability also keeps custom and membership-plugin roles working.
		// The legacy 'scanner' role counts until the role migration has finished moving its holders
		// (100 per request), and only while it is still the read-only role this plugin gave it.
		$oLegacyRole = in_array('scanner', $oUser->roles, true) && get_option('tpfw_scanner_role_version') !== self::SCANNER_ROLE_VERSION ? get_role('scanner') : null;
		if($oLegacyRole && $oLegacyRole->capabilities === array('read' => true) && get_option('tpfw_scanner_role_version') !== false) return true;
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
	 * @return array|null Rows of sTypeKey, sHolderName and sCreatedUTC. Null when one of the tables
	 *                    could not be read: a list without those scans would look complete.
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
		if(!empty($wpdb->last_error)) return null;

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
		if(!empty($wpdb->last_error)) return null;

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
		if(!empty($wpdb->last_error)) return null;

		// Ticket and timeslot rows carry only the holder's user id, so each one used to cost a
		// get_user_by() query of its own - up to 100 queries to draw one 50-row list. cache_users()
		// fetches them all in one, and get_user_by() then reads them straight out of the cache.
		$aHolderIDs = array_column(array_merge($aTicketRows, $aTimeslotRows), 'holder_user_id');
		if(!empty($aHolderIDs)) { cache_users(array_unique($aHolderIDs)); }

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
					// and the settings pages treat an empty colour as "use the default". #rgb is
					// stored as #rrggbb, the only form the JS readers and <input type=color> take.
					$sHex = sanitize_hex_color((string) $mRaw);
					$aClean[$sKey] = ($sHex === null) ? '' : $this->expand_hex_color($sHex);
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
			'sTicketHintText'          => 'textarea',
			'sTicketColorAccent'       => 'hex',
			'sTicketColorText'         => 'hex',
			'sTicketColorBorder'       => 'hex',
			'sTicketColorBackground'   => 'hex',
			'sTicketColorHint'         => 'hex',
			'sTicketColorDayName'      => 'hex',
			'sTicketColorNavTitle'     => 'hex',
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
		// Strict comparisons: under loose comparison `true == 'balanced'` is true, so passing
		// true used to fall into the balanced branch instead of the full masked one.
		if ($entropy === false || $entropy === 'balanced')
		{
			$tolen = $entropy === 'balanced' ? $len / 2 : $len;
			for($i = 0; $i < $tolen; $i++)
			{
				$id .= $alphabet[random_int(0, $alphabet_len - 1)];
			}
			if($entropy !== 'balanced')
			{
				return $id;
			}
		}

		// Rejection sampling: mask each byte down to the next power of two above the alphabet
		// size and keep it only when it indexes a real character. $step bytes per round is
		// enough, on average, to fill the id; draw that many, not $len, or the loop reads past
		// the end of the buffer.
		$mask = (2 << (int) (log($alphabet_len - 1) / M_LN2)) - 1;
		$step = (int) ceil(1.6 * $mask * $len / $alphabet_len);
		while (true)
		{
			$bytes = unpack('C*', random_bytes($step));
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
	 * Map of file type => folder name inside the plugin's randomised upload base.
	 *
	 * The type string is what travels in the ?tpfw_file= URL, so it is deliberately short and
	 * fixed: TPFW_File_Access::serve_file() looks the folder up here rather than taking any part of a
	 * path from the request.
	 *
	 * @var array<string,string>
	 */
	const FILE_TYPE_FOLDERS = array(
		'qr'      => 'qr-codes',
		'guest'   => 'qr-guest',
		'preview' => 'qr-preview',
		'pdf'     => 'qr-pdf',
		'profile' => 'profile-images',
	);

	/**
	 * Trailing-slashed filesystem path of the plugin's upload base.
	 *
	 * The base carries a random suffix - uploads/tpfw-a3f9c81b04/ - generated once and kept in
	 * the tpfw_upload_slug option. Nothing the plugin stores is served as a static file any
	 * more (see TPFW_File_Access::serve_file()), so the suffix is not the access control; it is there so
	 * that on a host where the .htaccess below is ignored - nginx, IIS - a caller who somehow
	 * learns a nano id still has no path to guess.
	 *
	 * Self-healing: a site whose option was dropped by something other than this plugin's own
	 * uninstall - a partial restore is the main case, since uninstall deletes both the option and
	 * the files - adopts the folder already on disk (see find_existing_upload_slug()) and only
	 * mints a fresh slug when there is none. Minting one next to a folder of issued files 404ed
	 * every QR, PDF and photo.
	 *
	 * @return string Trailing-slashed path.
	 */
	public function get_upload_base_dir()
	{
		// The option is only ever written by this method, but it is still read back as data:
		// anything but ten hex characters is discarded rather than used as a path segment.
		$sSlug = get_option('tpfw_upload_slug');
		if(!is_string($sSlug) || !preg_match('/^[a-f0-9]{10}\z/', $sSlug))
		{
			$sSlug = $this->find_existing_upload_slug();
			if($sSlug === '')
			{
				$sSlug = bin2hex(random_bytes(5));
			}
			// A no-op when the folder was adopted: the legacy move stands down if the target exists.
			// The slug is saved only once the legacy tree has moved (or there is none): saved first,
			// a failed rename() was never retried and every file already issued 404ed. Until then
			// this request keeps using the legacy folder, so nothing creates tpfw-<slug> - which the
			// next request would adopt, standing the move down for good.
			if(!$this->migrate_legacy_upload_dir($sSlug))
			{
				return trailingslashit(wp_upload_dir()['basedir']).'tpfw/';
			}
			update_option('tpfw_upload_slug', $sSlug, false);
		}

		return trailingslashit(wp_upload_dir()['basedir']).'tpfw-'.$sSlug.'/';
	}

	/**
	 * The slug of an upload base already on disk, for when the option naming it is gone.
	 *
	 * Untrusted here: the folder names in uploads/, which anything with write access there can
	 * create. Only real directories (not symlinks) whose whole name is tpfw- plus ten hex
	 * characters count, so the result is exactly what the slug option itself would be allowed
	 * to hold and can never step outside uploads/.
	 *
	 * Normally there is one. Several means a site that already lost the option once and minted
	 * a second folder; the one most recently written to is taken, because it holds the files
	 * issued last and so the links most likely still in customers' hands - an empty new folder
	 * is certain to hold none of them. Every file type folder counts towards "written to",
	 * since a folder's own mtime only moves when an entry directly inside it changes. Ties go
	 * to the lower name: scandir() sorts, and only a strictly newer folder displaces one.
	 * scandir() rather than glob(), which reads brackets in the uploads path as a pattern.
	 *
	 * @return string Ten hex characters, or '' when there is nothing to adopt.
	 */
	private function find_existing_upload_slug()
	{
		$sBaseDir = trailingslashit(wp_upload_dir()['basedir']);
		$aNames   = is_dir($sBaseDir) ? scandir($sBaseDir) : false;

		$sBest  = '';
		$iBest  = -1;
		$aFound = array();
		foreach(is_array($aNames) ? $aNames : array() as $sName)
		{
			$sDir = $sBaseDir.$sName;
			if(!preg_match('/^tpfw-([a-f0-9]{10})\z/', $sName, $aMatch) || !is_dir($sDir) || is_link($sDir))
			{
				continue;
			}

			$iWritten = (int) filemtime($sDir);
			foreach(self::FILE_TYPE_FOLDERS as $sFolder)
			{
				if(is_dir($sDir.'/'.$sFolder))
				{
					$iWritten = max($iWritten, (int) filemtime($sDir.'/'.$sFolder));
				}
			}

			$aFound[] = $aMatch[1];
			if($iWritten > $iBest)
			{
				$sBest = $aMatch[1];
				$iBest = $iWritten;
			}
		}

		if(count($aFound) > 1)
		{
			error_log('TPFW: the upload-slug option was missing and several upload folders exist (tpfw-'.implode(', tpfw-', $aFound).'); adopted tpfw-'.$sBest.', the most recently written. Files in the others are not served.'); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- a one-off recovery decision the owner may need to review; there is no user-facing place to report it.
		}

		return $sBest;
	}

	/**
	 * Moves a pre-1.2.0 upload folder into the randomised one, once.
	 *
	 * Before 1.2.0 everything lived under uploads/tpfw/, and the five folders inside it are
	 * named exactly as they still are - only the parent changed. So the whole tree moves in a
	 * single rename() and every QR code, guest pass, PDF, preview and profile photo a shop has
	 * already issued keeps working. Without this an upgrade silently 404s all of them: the
	 * files stay where they were while every link the plugin emits points at the new folder.
	 *
	 * Only ever reached from the branch that mints a slug, which happens once per site.
	 *
	 * ponytail: a straight rename, so it stands down rather than merging if the target already
	 * exists. Merge the two trees file by file if a site turns up that has run both layouts.
	 *
	 * @param string $sSlug The slug that was just generated.
	 * @return bool False only when a legacy folder is there and rename() failed; true when it
	 *              moved or there was nothing to move.
	 */
	private function migrate_legacy_upload_dir($sSlug)
	{
		$sBaseDir = trailingslashit(wp_upload_dir()['basedir']);
		$sLegacy  = $sBaseDir.'tpfw';
		$sTarget  = $sBaseDir.'tpfw-'.$sSlug;

		if(!is_dir($sLegacy) || file_exists($sTarget))
		{
			return true;
		}

		// phpcs:ignore WordPress.WP.AlternativeFunctions.rename_rename -- moving a plugin-owned folder inside wp_upload_dir(); WP_Filesystem is for credentialed user-initiated writes and has no atomic directory move.
		if(!rename($sLegacy, $sTarget))
		{
			return false;
		}

		// Before 1.2.0 the profile setting was saved with 'tpfw/profile-images/' as its default,
		// so most upgrading sites hold that string. It points into the folder that has just
		// moved, and leaving it set would send every photo lookup back to the empty legacy path.
		// A path the owner deliberately chose is a different thing and is left alone.
		$aSettings = get_option('tpfw_general_settings_options');
		if(is_array($aSettings) && is_string($aSettings['sProfileUploadPath'] ?? null)
			&& trim($aSettings['sProfileUploadPath'], '/') === 'tpfw/profile-images')
		{
			$aSettings['sProfileUploadPath'] = '';
			update_option('tpfw_general_settings_options', $aSettings);
		}

		return true;
	}

	/**
	 * What this web server needs, if anything, to deny direct hits on the private upload folder.
	 *
	 * Belt and braces only. QR codes, PDFs and pass photos are served through TPFW_File_Access,
	 * which checks the caller on every request, and they sit in a folder with a random name -
	 * so nothing here is required for the plugin to work or to be safe. It is the second lock on
	 * the door, and Apache gets it for free from the .htaccess the plugin writes.
	 *
	 * Split out from the settings template so it can be tested against server strings without a
	 * web server, and so the wording lives in one place rather than in the template and the
	 * readme separately.
	 *
	 * @param string $sServerSoftware Normally $_SERVER['SERVER_SOFTWARE'].
	 * @return array{sKind:string,bNeedsRule:bool,sFile:string,sSnippet:string}
	 *         sKind is apache, nginx, iis or unknown. sSnippet is empty when nothing is needed.
	 */
	public function get_private_files_server_rule($sServerSoftware = null)
	{
		if($sServerSoftware === null)
		{
			$sServerSoftware = isset($_SERVER['SERVER_SOFTWARE']) ? sanitize_text_field(wp_unslash($_SERVER['SERVER_SOFTWARE'])) : '';
		}

		$sLower = strtolower($sServerSoftware);

		// LiteSpeed and OpenLiteSpeed read .htaccess, so they group with Apache.
		if(strpos($sLower, 'apache') !== false || strpos($sLower, 'litespeed') !== false)
		{
			return array(
				'sKind'      => 'apache',
				'bNeedsRule' => false,
				'sFile'      => '',
				'sSnippet'   => '',
			);
		}

		// The rule follows this site's real upload URL - uploads/sites/<id>/ on a multisite
		// subsite. Untrusted: that URL is built from options (siteurl, upload_url_path) and the
		// result is pasted into server config, so only plain path characters pass; anything else
		// falls back to the single-site default rather than put a space, brace or quote there.
		$sUploadPath = rtrim('/'.trim((string)wp_parse_url((string)wp_upload_dir()['baseurl'], PHP_URL_PATH), '/'), '/');
		if(!preg_match('#^(/[A-Za-z0-9._~-]+)*\z#', $sUploadPath) || strpos($sUploadPath, '..') !== false)
		{
			$sUploadPath = '/wp-content/uploads';
		}
		$sUploadPath .= '/tpfw-';

		if(strpos($sLower, 'nginx') !== false)
		{
			return array(
				'sKind'      => 'nginx',
				'bNeedsRule' => true,
				'sFile'      => 'nginx.conf',
				'sSnippet'   => 'location ^~ '.$sUploadPath.' { deny all; }',
			);
		}

		if(strpos($sLower, 'iis') !== false || strpos($sLower, 'microsoft') !== false)
		{
			return array(
				'sKind'      => 'iis',
				'bNeedsRule' => true,
				'sFile'      => 'web.config',
				'sSnippet'   => '<rule name="TPFW deny static tpfw uploads" stopProcessing="true"><match url="^'.str_replace('.', '\.', ltrim($sUploadPath, '/')).'" /><action type="CustomResponse" statusCode="403" statusReason="Forbidden" statusDescription="Forbidden" /></rule>',
			);
		}

		// Reverse proxies and managed hosts often report something else entirely, or nothing.
		// Saying "unknown" and showing both beats guessing Apache and staying quiet.
		return array(
			'sKind'      => 'unknown',
			'bNeedsRule' => true,
			'sFile'      => '',
			'sSnippet'   => '',
		);
	}


	/**
	 * Moves pass photos out of a hand-configured folder into the protected one, once.
	 *
	 * The "Profile Photo Upload Path" box went away in 1.2.0, so no site can enter this state any
	 * more - but a site that set it before then still has photos at a path its owner chose. That
	 * folder gets the same .htaccess this plugin writes everywhere else, which covers Apache and
	 * LiteSpeed. It does not cover nginx or IIS: those ignore .htaccess, and the server-level deny
	 * the readme hands out matches uploads/tpfw-* only, so a folder outside that prefix is served
	 * as a static file to anyone who guesses its name - and a person picked that name.
	 *
	 * Only files this plugin can account for move: one per pass row that records a photo, named
	 * after that row's nano id. Anything else in the folder stays, because the folder was the
	 * owner's choice and may not be the plugin's alone. The setting is cleared on the first run,
	 * so nothing is served from the old path again, and the folder is kept in
	 * tpfw_profile_migration_source until every file it held has arrived - a move that failed, or
	 * a folder that is missing for now, is retried on the next request. A photo that is in neither
	 * folder is logged once and not waited for.
	 *
	 * @return void
	 */
	public function migrate_custom_profile_dir()
	{
		$aSettings   = get_option('tpfw_general_settings_options');
		// Untrusted: a stored option may hold anything. A path that is not a string counts as not
		// configured, so nothing is written back for it.
		$sConfigured = is_array($aSettings) && is_string($aSettings['sProfileUploadPath'] ?? null) ? trim($aSettings['sProfileUploadPath'], '/') : '';
		// This runs on every request. The marker is only ever set after the retry source below
		// is cleared, so marker plus no configured path is final - checked first, one read.
		if($sConfigured === '' && get_option('tpfw_profile_path_migrated')) return;
		$sPending = get_option('tpfw_profile_migration_source', '');
		if(!is_string($sPending)) $sPending = '';
		if($sConfigured !== '')
		{
			// Older versions set the marker while leaving a missing source's path in force.
			delete_option('tpfw_profile_path_migrated');
			if($sPending === '')
			{
				// Retain the source for a later retry, then stop serving from the legacy path now.
				update_option('tpfw_profile_migration_source', $sConfigured, false);
				$sPending = $sConfigured;
			}
			$aSettings['sProfileUploadPath'] = '';
			update_option('tpfw_general_settings_options', $aSettings);
			if(!empty(get_option('tpfw_general_settings_options')['sProfileUploadPath'])) return;
		}
		if($sPending === '')
		{
			update_option('tpfw_profile_path_migrated', 1, true);
			return;
		}

		// Only relative path segments inside uploads are eligible for migration.
		if(!preg_match('#^[A-Za-z0-9_/-]+$#', $sPending) || strpos($sPending, '..') !== false) return;
		// The base first: on a site's first run it renames uploads/tpfw/ to tpfw-<slug>/, and a
		// source inside tpfw/ moves with it, so it is then looked for under the new base.
		$sBase = $this->get_upload_base_dir();
		$sRel  = trim($sPending, '/');
		$sFrom = trailingslashit(wp_upload_dir()['basedir']).$sRel.'/';
		if(!is_dir($sFrom) && ($sRel === 'tpfw' || strpos($sRel, 'tpfw/') === 0))
		{
			$sFrom = trailingslashit($sBase.ltrim(substr($sRel, 4), '/'));
		}
		$sTo   = $sBase.'profile-images/';
		if($sFrom === $sTo)
		{
			delete_option('tpfw_profile_migration_source');
			update_option('tpfw_profile_path_migrated', 1, true);
			return;
		}
		if(!is_dir($sFrom)) return;
		$sUploadRoot = realpath(wp_upload_dir()['basedir']);
		$sRealSource = realpath($sFrom);
		if($sUploadRoot === false || $sRealSource === false || strpos(trailingslashit(wp_normalize_path($sRealSource)), trailingslashit(wp_normalize_path($sUploadRoot))) !== 0) return;

		if(!is_dir($sTo) && !wp_mkdir_p($sTo)) return;
		$this->protect_upload_dir($sTo);

		global $wpdb;
		$oPrepared = $wpdb->prepare(
			'SELECT nano_id, profile_image_type FROM %i WHERE profile_image_type IS NOT NULL AND profile_image_type != %s;',
			array(
				$wpdb->prefix.'tpfw_pass',
				'',
				)
			);
		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- $oPrepared is the return value of $wpdb->prepare() above.
		$aRows = $wpdb->get_results($oPrepared);
		// A failed read returns array(), not false - read as "no photos", it would end the migration.
		if(!is_array($aRows) || $wpdb->last_error !== '') return;

		$bAllMoved = true;
		$iMissing  = 0;
		foreach($aRows as $oRow)
		{
			if(!preg_match('/^[A-Za-z0-9-]+$/', (string)$oRow->nano_id) || !in_array($oRow->profile_image_type, array('jpeg', 'jpg', 'png', 'webp'), true)) continue;
			$sName = $oRow->nano_id.'.'.$oRow->profile_image_type;
			if(file_exists($sTo.$sName))
			{
				if(file_exists($sFrom.$sName)) wp_delete_file($sFrom.$sName);
				continue;
			}
			// Gone from both folders: waiting for it would read every photo row on each request for good.
			if(!file_exists($sFrom.$sName)) { $iMissing++; continue; }
			// phpcs:ignore WordPress.WP.AlternativeFunctions.rename_rename -- moving a plugin-owned file inside wp_upload_dir(); WP_Filesystem is for credentialed user-initiated writes and has no atomic move.
			if(!rename($sFrom.$sName, $sTo.$sName))
			{
				$bAllMoved = false;
			}
		}

		if(!$bAllMoved)
		{
			return;
		}

		if($iMissing > 0 && function_exists('wc_get_logger'))
		{
			wc_get_logger()->warning(sprintf('Pass photos were moved out of uploads/%s, but %d of them were in neither the old nor the new folder.', $sRel, $iMissing), array('source' => 'tpfw'));
		}
		delete_option('tpfw_profile_migration_source');
		update_option('tpfw_profile_path_migrated', 1, true);
	}


	/**
	 * Filesystem path of one file-type folder, created and hardened on first use.
	 *
	 * @param string $sType One of the FILE_TYPE_FOLDERS keys.
	 * @return string Trailing-slashed path, or '' for an unknown type.
	 */
	public function get_upload_dir_for_type($sType)
	{
		if(!isset(self::FILE_TYPE_FOLDERS[$sType]))
		{
			return '';
		}

		// Per-request memo: a pass PDF download resolves this four times and every served
		// image once, each costing an option read, wp_upload_dir() and six stat calls.
		// Keyed by site too: after switch_to_blog() the same type is another site's folder.
		static $aResolved = array();
		$sKey = get_current_blog_id().':'.$sType;
		if(isset($aResolved[$sKey]))
		{
			return $aResolved[$sKey];
		}

		// The profile folder is the one an owner can relocate from General Settings, so it is
		// resolved separately and may sit outside the randomised base entirely.
		$sDir = ($sType === 'profile') ? $this->get_profile_image_upload_dir() : $this->get_upload_base_dir().self::FILE_TYPE_FOLDERS[$sType].'/';

		// The base gets guarded as well as the folder inside it, so a host that honours
		// .htaccess denies the whole tree rather than each leaf individually.
		$sBase = $this->get_upload_base_dir();
		if(!file_exists($sBase))
		{
			wp_mkdir_p($sBase);
		}

		if(!file_exists($sDir))
		{
			wp_mkdir_p($sDir);
		}

		// Deliberately not limited to the folder-creation branch above. A folder that already
		// existed - one an owner pointed the profile setting at, or one left by an earlier
		// version - would otherwise never get its guards, and a deleted .htaccess would never
		// come back. protect_upload_dir() writes only what is missing, so the steady-state cost
		// is a pair of file_exists() calls.
		$this->protect_upload_dir($sBase);
		$this->protect_upload_dir($sDir);

		$aResolved[$sKey] = $sDir;
		return $sDir;
	}

	/**
	 * Writes the belt-and-braces static-access guards into an upload folder.
	 *
	 * These are a second layer, not the mechanism: access control lives in
	 * TPFW_File_Access::serve_file(). Apache and LiteSpeed honour the .htaccess; nginx and IIS ignore it
	 * and fall back to the randomised base path plus the index.php that stops directory
	 * listing. The Header directive is guarded because mod_headers is not guaranteed - an
	 * unguarded one is a 500 on the whole site.
	 *
	 * @param string $sDir Trailing-slashed path of an existing folder.
	 * @return void
	 */
	public function protect_upload_dir($sDir)
	{
		if(!is_dir($sDir))
		{
			return;
		}

		if(!file_exists($sDir.'.htaccess'))
		{
			$sRules = "Options -Indexes\n"
				. "<IfModule mod_authz_core.c>\n\tRequire all denied\n</IfModule>\n"
				. "<IfModule !mod_authz_core.c>\n\tOrder deny,allow\n\tDeny from all\n</IfModule>\n"
				. "<IfModule mod_headers.c>\n\tHeader set X-Robots-Tag \"noindex, nofollow\"\n</IfModule>\n";
			file_put_contents($sDir.'.htaccess', $sRules); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- writing a plugin-owned guard file into wp_upload_dir(); WP_Filesystem is for credentialed user-initiated writes.
		}

		if(!file_exists($sDir.'index.php'))
		{
			file_put_contents($sDir.'index.php', "<?php\n// Silence is golden.\n"); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- see above.
		}
	}

	/**
	 * The HMAC key behind every signed file URL, created once and kept in an option.
	 *
	 * Separate from the WordPress salts on purpose: rotating this invalidates every QR link the
	 * plugin has ever emailed, so it must not be tied to a key an owner may rotate for an
	 * unrelated reason.
	 *
	 * @return string
	 */
	private function get_file_secret()
	{
		$sSecret = get_option('tpfw_file_secret');
		if(is_string($sSecret) && strlen($sSecret) >= 32)
		{
			return $sSecret;
		}

		// Untrusted here: the miss itself. Two first signers can both land here, and add_option()
		// and update_option() both write with ON DUPLICATE KEY UPDATE, so the later request would
		// overwrite the key the earlier one already signed links with - those links fail for good.
		// INSERT IGNORE keeps whichever row landed first, and every request then signs with what
		// the table actually holds. A stale or failed read lands here too and no longer replaces a
		// secret that exists. Both statements are prepared; the option name is a constant.
		global $wpdb;
		$sNew = bin2hex(random_bytes(32));
		$wpdb->query($wpdb->prepare("INSERT IGNORE INTO %i (option_name, option_value, autoload) VALUES (%s, %s, 'no')", $wpdb->options, 'tpfw_file_secret', $sNew));
		$sStored = $wpdb->get_var($wpdb->prepare('SELECT option_value FROM %i WHERE option_name = %s', $wpdb->options, 'tpfw_file_secret'));

		// get_option() cached the miss in notoptions; drop it so the next read finds the row.
		$aNotOptions = wp_cache_get('notoptions', 'options');
		if(is_array($aNotOptions) && isset($aNotOptions['tpfw_file_secret']))
		{
			unset($aNotOptions['tpfw_file_secret']);
			wp_cache_set('notoptions', $aNotOptions, 'options');
		}
		wp_cache_delete('tpfw_file_secret', 'options');

		if(is_string($sStored) && strlen($sStored) >= 32)
		{
			return $sStored;
		}

		// A stored value too short to be a key is replaced as before. No row at all after the
		// insert means the table could not be read or written, so nothing is overwritten. Never
		// sign with an empty key: a fresh random one at worst breaks this link, it cannot be forged.
		if(is_string($sStored))
		{
			update_option('tpfw_file_secret', $sNew, false);
		}
		return $sNew;
	}

	/**
	 * Signs a file request.
	 *
	 * @param string $sType   File type key.
	 * @param string $sName   Base filename without extension - a nano id, or a preview name.
	 * @param int    $iExpiry Unix timestamp the token stops working at; 0 never expires.
	 * @return string Hex HMAC.
	 */
	public function sign_file_token($sType, $sName, $iExpiry = 0)
	{
		return hash_hmac('sha256', $sType.'|'.$sName.'|'.(int)$iExpiry, $this->get_file_secret());
	}

	/**
	 * Constant-time check of a signed file request.
	 *
	 * @param string $sType   File type key.
	 * @param string $sName   Base filename without extension.
	 * @param int    $iExpiry Expiry carried in the URL.
	 * @param string $sToken  Token carried in the URL.
	 * @return bool
	 */
	public function verify_file_token($sType, $sName, $iExpiry, $sToken)
	{
		if(!is_string($sToken) || $sToken === '')
		{
			return false;
		}

		if((int)$iExpiry !== 0 && (int)$iExpiry < time())
		{
			return false;
		}

		return hash_equals($this->sign_file_token($sType, $sName, (int)$iExpiry), $sToken);
	}

	/**
	 * URL that serves one stored file through TPFW_File_Access::serve_file().
	 *
	 * Two shapes come out of here. With $bSigned the URL carries an HMAC and needs no session,
	 * which is what a QR image in an email requires - the mail client has no cookies. Without
	 * it the URL is bare and serve_file() resolves the caller's own login, which is what the My
	 * Account PDF and profile links use, so that a forwarded link is worth nothing.
	 *
	 * @param string $sType    File type key.
	 * @param string $sName    Base filename without extension.
	 * @param string $sExt     Extension without the dot, for the download filename only.
	 * @param bool   $bSigned  Whether to append an HMAC.
	 * @param int    $iTTL     Seconds the signature stays valid; 0 never expires.
	 * @return string
	 */
	public function get_file_url($sType, $sName, $sExt = 'webp', $bSigned = false, $iTTL = 0)
	{
		$aArgs = array(
			'tpfw_file' => $sType,
			'id'        => $sName,
			'ext'       => $sExt,
		);

		if($bSigned)
		{
			$iExpiry      = ($iTTL > 0) ? time() + (int)$iTTL : 0;
			$aArgs['exp'] = $iExpiry;
			$aArgs['t']   = $this->sign_file_token($sType, $sName, $iExpiry);
		}

		return add_query_arg($aArgs, home_url('/'));
	}

	/**
	 * Filesystem path of the folder holding the settings-screen QR previews.
	 *
	 * @return string Trailing-slashed path.
	 */
	public function get_preview_qr_upload_dir()
	{
		return $this->get_upload_dir_for_type('preview');
	}

	/**
	 * URL of a pass holder's profile photo, or the shared placeholder.
	 *
	 * The signed form is used here because the one caller is the scanner check-in response, and
	 * the scanner may be an external app authenticating with Basic Auth - its <img> tag carries
	 * no login cookie, so an ownership check would leave the door staff looking at a broken
	 * image. The signature is short-lived for the same reason it exists: the URL is a bearer
	 * token, and a door scan does not need one that outlives the shift.
	 *
	 * @param string $sNanoID           Pass nano id the image is named after.
	 * @param string $sProfileImageType File extension of the uploaded image; empty when there is none.
	 * @return string
	 */
	public function get_profile_photo_url($sNanoID, $sProfileImageType)
	{
		if(!empty($sProfileImageType))
		{
			return $this->get_file_url('profile', $sNanoID, $sProfileImageType, true, 4 * HOUR_IN_SECONDS);
		}

		return TPFW_PLUGIN_URL . 'images/avatar-placeholder.webp';
	}

	/**
	 * Filesystem path of the profile image folder.
	 *
	 * The custom-path setting this once read from a General Settings field has been removed from
	 * the UI; a site that still has `sProfileUploadPath` saved (or restored from a backup) keeps
	 * using it here until migrate_custom_profile_dir() clears it.
	 *
	 * @return string Trailing-slashed path.
	 */
	public function get_profile_image_upload_dir()
	{
		$settingsOptions = get_option('tpfw_general_settings_options');
		$sUploadBaseDir  = trailingslashit(wp_upload_dir()['basedir']);

		if(is_array($settingsOptions) && !empty($settingsOptions['sProfileUploadPath']) && is_string($settingsOptions['sProfileUploadPath']))
		{
			// Re-sanitised on the way out as well as on the way in. The settings screen already
			// strips this down to an allowlist, but a stored option is not a trusted source - it
			// can predate the validation, or be written by anything else with DB access, and the
			// value is concatenated into a filesystem path.
			$sProfileUploadPath = preg_replace('#[^a-zA-Z0-9_\-/]#', '', $settingsOptions['sProfileUploadPath']);
			$sProfileUploadPath = trim(str_replace('..', '', $sProfileUploadPath), '/');
			if($sProfileUploadPath !== '')
			{
				return $sUploadBaseDir.$sProfileUploadPath.'/';
			}
		}

		// Also the fallback when the configured path sanitises down to nothing.
		return $this->get_upload_base_dir().'profile-images/';
	}

	/**
	 * Filesystem path of the ticket/pass QR code folder.
	 *
	 * @return string Trailing-slashed path.
	 */
	public function get_qr_upload_dir()
	{
		return $this->get_upload_dir_for_type('qr');
	}

	/**
	 * Filesystem path of the guest pass QR code folder.
	 *
	 * @return string Trailing-slashed path.
	 */
	public function get_guest_upload_dir()
	{
		return $this->get_upload_dir_for_type('guest');
	}

	/**
	 * Filesystem path of the generated PDF folder.
	 *
	 * @return string Trailing-slashed path.
	 */
	public function get_pdf_upload_dir()
	{
		return $this->get_upload_dir_for_type('pdf');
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
	 * A busy lock ('0') rejects the scan with a 202. No lock support at all (NULL) lets the scan
	 * proceed: a door that stops working is worse than the race. That is the opposite call from
	 * the sales paths, which is why the decision sits here and not in with_named_lock().
	 *
	 * @param wpdb     $wpdb      Database handle the check-in will use.
	 * @param string   $sNanoID   Code being checked in; the lock is keyed on it.
	 * @param callable $fnCheckin The check-in body to run while holding the lock.
	 * @return WP_REST_Response|array The check-in result, or a 202 when another scanner has it.
	 */
	public function with_checkin_lock($wpdb, $sNanoID, $fnCheckin)
	{
		list($bRan, $mResult) = $this->with_named_lock($wpdb, 'tpfw_checkin_' . $sNanoID, $fnCheckin, false);
		if($bRan)
		{
			return $mResult;
		}

		$aSettingsOptions = $this->get_api_settings_options();
		return new WP_REST_Response(array(
			'sMessage'  => __('This code is already being checked in on another scanner. Try again in a moment.', 'tickets-passes-for-woocommerce'),
			'sHexColor' => $aSettingsOptions['status_202'],
		), 202);
	}

	/**
	 * Runs a revocation while holding the check-in lock of every code it revokes.
	 *
	 * checkin() re-reads the row under tpfw_checkin_<nano id> and then inserts the usage row. A
	 * cancel or refund that soft deleted the row between those two steps let that scan through
	 * on a revoked code, because the revoke paths took only the order-line lock. Holding the same
	 * per-code lock around the soft delete makes the scan either finish first or see the row gone.
	 *
	 * Order is fixed: the caller already holds the line lock (or none, on the dashboard), the
	 * codes are locked after it, sorted, so two revocations of overlapping codes queue rather
	 * than wait on each other. checkin() takes only the code lock, so it never waits the other
	 * way. A busy code ('0' after the wait) runs nothing and returns false, so the caller fails
	 * the line and it is retried; no lock support at all runs the body, as with_line_lock() does -
	 * a revoke that never happens is worse than the race.
	 *
	 * Untrusted: nothing from the request - the nano ids come from the plugin's own rows; they
	 * reach SQL only through with_named_lock()'s prepare().
	 *
	 * @param wpdb     $wpdb     Database handle.
	 * @param string[] $aNanoIDs Codes about to be revoked.
	 * @param callable $fnBody   The revoke to run while they are all held.
	 * @return array{0: bool, 1: mixed} Whether the body ran, and what it returned (null when it did not).
	 */
	public function with_checkin_locks($wpdb, $aNanoIDs, $fnBody)
	{
		$aNanoIDs = array_values(array_unique(array_map('strval', (array)$aNanoIDs)));
		sort($aNanoIDs, SORT_STRING);
		if(!$aNanoIDs)
		{
			return array(true, call_user_func($fnBody));
		}
		$sNanoID = array_shift($aNanoIDs);
		list($bRan, $aInner) = $this->with_named_lock($wpdb, 'tpfw_checkin_' . $sNanoID, function() use ($wpdb, $aNanoIDs, $fnBody)
		{
			return $this->with_checkin_locks($wpdb, $aNanoIDs, $fnBody);
		}, false);
		return $bRan ? $aInner : array(false, null);
	}

	/**
	 * Runs $fnBody under a MySQL named lock, and says whether it ran.
	 *
	 * GET_LOCK returns '1' when held, '0' when another connection holds it past the timeout, and
	 * NULL when the server has no such function (some managed database proxies). '0' never runs
	 * the body. NULL is the caller's call: check-in passes $bFailClosed = false because a dead
	 * door is worse than a rare double scan; the sales paths pass true because a seat sold twice
	 * is worse than a refused add-to-cart. Either way NULL is logged once per request, so a host
	 * without named locks is visible in the error log rather than a mystery.
	 *
	 * The body runs inside try/finally: if it throws, the lock must still come off. MySQL frees
	 * named locks when the connection drops, but wpdb can be on a persistent connection, where a
	 * leaked lock would wedge that one name for good.
	 *
	 * Lock names are global to the whole MySQL server, while the ids callers key them on (order
	 * line ids above all) are small per-site integers - so two shops on one server, or two sites
	 * of a network, used to block each other's issuance. The name is scoped here, once, to this
	 * connection's database and this site's table prefix, and hashed because DATABASE() alone
	 * can use the whole of MySQL's 64-character lock-name limit. Every lock in the plugin comes
	 * through this method, so callers keep passing the short readable name.
	 *
	 * @param wpdb     $wpdb        Database handle.
	 * @param string   $sName       Lock name, already prefixed by the caller (tpfw_checkin_…, tpfw_timeslot_…).
	 * @param callable $fnBody      What to run while holding the lock.
	 * @param bool     $bFailClosed When the server has no named locks: true refuses, false runs unserialised.
	 * @return array{0: bool, 1: mixed} Whether the body ran, and what it returned (null when it did not).
	 */
	public function with_named_lock($wpdb, $sName, $fnBody, $bFailClosed)
	{
		static $bLoggedUnavailable = false;

		// $sName and the prefix are bound through prepare(), never interpolated. 'tpfw_' plus a
		// 40-character SHA1 is 45 characters whatever the inputs, inside the 64-character limit.
		// RELEASE_LOCK below must build the name with exactly the same expression.
		$sScopedName = $wpdb->prefix . $sName;
		$mLocked = $wpdb->get_var($wpdb->prepare("SELECT GET_LOCK(CONCAT('tpfw_', SHA1(CONCAT(IFNULL(DATABASE(), ''), '.', %s))), %d);", $sScopedName, 5));
		$bHeld   = ($mLocked === '1' || $mLocked === 1);

		if(!$bHeld && $mLocked !== '0' && $mLocked !== 0 && !$bLoggedUnavailable)
		{
			$bLoggedUnavailable = true;
			error_log('TPFW: GET_LOCK() returned neither 1 nor 0 - named locks are unavailable on this database. Sales paths refuse rather than race; check-in proceeds unserialised.'); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- one line per request on a misconfigured host; there is no user-facing place to report it.
		}

		if(!$bHeld && ($bFailClosed || $mLocked === '0' || $mLocked === 0))
		{
			return array(false, null);
		}

		try
		{
			$mResult = call_user_func($fnBody);
		}
		finally
		{
			if($bHeld)
			{
				$wpdb->get_var($wpdb->prepare("SELECT RELEASE_LOCK(CONCAT('tpfw_', SHA1(CONCAT(IFNULL(DATABASE(), ''), '.', %s))));", $sScopedName));
			}
		}

		return array(true, $mResult);
	}


	/**
	 * Everything the four check-in flows do NOT have in common.
	 *
	 * Ticket, timeslot ticket, pass and guest pass each carried their own copy of the same
	 * read-check-insert - which is how the same cooldown bug came to be fixed three times and
	 * how their HTTP statuses drifted apart. They differ only in the four values below, so this
	 * table is the difference and checkin_row() is the single implementation.
	 *
	 * @param string $sType One of ticket, timeslot, pass, guestpass.
	 * @return array|null sStatsTable, sProductClass (null skips the check), sCooldownMeta and
	 *                    sNoun, or null for a type this method does not know.
	 */
	private function get_checkin_rules($sType)
	{
		$aRules = array(
			'ticket' => array(
				'sTable'        => 'tpfw_tickets',
				'sStatsTable'   => 'tpfw_tickets_stats',
				'sProductClass' => 'TPFW_Product_Ticket',
				'sCooldownMeta' => '_tpfw_ticket_cooldown_sec',
				'sNoun'         => __('Ticket', 'tickets-passes-for-woocommerce'),
			),
			'timeslot' => array(
				'sTable'        => 'tpfw_timeslot_tickets',
				'sStatsTable'   => 'tpfw_timeslot_tickets_stats',
				'sProductClass' => 'TPFW_Product_Timeslot_Ticket',
				'sCooldownMeta' => '_tpfw_timeslot_ticket_cooldown_sec',
				'sNoun'         => __('Timeslot ticket', 'tickets-passes-for-woocommerce'),
			),
			'pass' => array(
				'sTable'        => 'tpfw_pass',
				'sStatsTable'   => 'tpfw_pass_stats',
				'sProductClass' => 'TPFW_Product_Pass',
				'sCooldownMeta' => '_tpfw_pass_cooldown_sec',
				'sNoun'         => __('Pass', 'tickets-passes-for-woocommerce'),
			),
			// A guest pass hangs off a parent pass rather than being a product of its own, so
			// there is no product class to insist on: product_id points at the parent's product,
			// which was already the right type when the parent was issued. Its row lives in the
			// pass table too, as a child of the parent's nano id.
			'guestpass' => array(
				'sTable'        => 'tpfw_pass',
				'sStatsTable'   => 'tpfw_pass_stats',
				'sProductClass' => null,
				'sCooldownMeta' => '_tpfw_guestpass_cooldown_sec',
				'sNoun'         => __('Guest pass', 'tickets-passes-for-woocommerce'),
			),
		);

		return $aRules[$sType] ?? null;
	}



	/**
	 * How many times a code has been used, and when it was last used.
	 *
	 * COUNT + MAX rather than fetching the rows: every scan at the door used to pull the code's
	 * entire scan history across the wire only to count it and read one timestamp off the top,
	 * which on a pass with a high max_uses is a season's worth of rows per scan.
	 *
	 * MAX(created) rather than the newest row by id - created is written at insert time, so the
	 * two agree, and this way one aggregate answers both questions.
	 *
	 * Untrusted: the nano id came off a scanned code; it reaches SQL only through prepare(). A
	 * failed read answers null, never zero uses - COUNT(*) always returns a row, so no row (or a
	 * last_error) means the database did not answer, and a used-up code must not pass as fresh.
	 *
	 * @param wpdb   $wpdb        Database handle.
	 * @param string $sStatsTable Stats table name, without the site's table prefix.
	 * @param string $sNanoID     Code to count uses for.
	 * @return array|null iUses and sLastUsed (null when never used), or null when the read failed.
	 */
	private function get_checkin_usage($wpdb, $sStatsTable, $sNanoID)
	{
		$oPrepared = $wpdb->prepare(
			'SELECT COUNT(*) AS iUses, MAX(created) AS sLastUsed FROM %i WHERE nano_id_fk = %s AND deleted IS NULL;',
			array(
				$wpdb->prefix . $sStatsTable,
				$sNanoID,
			)
		);

		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- $oPrepared is the return value of $wpdb->prepare() above.
		$oRow = $wpdb->get_row($oPrepared);
		if(!$oRow || !empty($wpdb->last_error))
		{
			return null;
		}

		return array(
			'iUses'     => (int)$oRow->iUses,
			'sLastUsed' => $oRow->sLastUsed !== null ? $oRow->sLastUsed : null,
		);
	}



	/**
	 * Checks a code in, serialised against concurrent scans of the same code.
	 *
	 * This is the entry point for every check-in - the door scanner, the REST API and the three
	 * admin dashboards all arrive here.
	 *
	 * @param wpdb   $wpdb    Database handle.
	 * @param string $sType   One of ticket, timeslot, pass, guestpass.
	 * @param object $oRow    Row from the matching table; needs nano_id, product_id, max_uses
	 *                        and the valid_from/valid_to window.
	 * @param int    $iUserID Scanner/admin performing the check-in.
	 * @param bool   $bManual True to skip the validity-window check (admin screens).
	 * @return WP_REST_Response|array Refusals are a response, success is a data array.
	 */
	public function checkin($wpdb, $sType, $oRow, $iUserID, $bManual = false)
	{
		$oSelf = $this;
		return $this->with_checkin_lock($wpdb, $oRow->nano_id, function() use ($oSelf, $wpdb, $sType, $oRow, $iUserID, $bManual) {
			// $oRow was read by the caller, which was several queries and a capability check
			// ago - long enough for a refund or a dashboard cancel to have landed. Decide from
			// the row as it is now that the lock is held, not from that snapshot.
			$mFresh = $oSelf->checkin_fresh_row($wpdb, $sType, $oRow);
			// instanceof, not is_object(): the refusal is an object too, so an is_object()
			// test let every refusal through as though it were the row.
			if($mFresh instanceof WP_REST_Response)
			{
				return $mFresh;
			}
			// Guest passes live in the pass table, so a caller that read one there - the Passes
			// screen posts every row as "pass" - would skip the holder-first rule and take the
			// pass cooldown, and a dormant guest got a usage row with no window that
			// activate_guest_passes() never opens. The type follows the live row, not the caller.
			if($sType === 'pass' && !empty($mFresh->parent_nano_id_fk))
			{
				$sType = 'guestpass';
			}
			// A guest pass is only as good as its parent: a cancelled or refunded parent admits
			// no guests, whichever screen or route the scan came through.
			if($sType === 'guestpass')
			{
				$mParent = $wpdb->get_var($wpdb->prepare('SELECT 1 FROM %i WHERE nano_id = %s AND deleted IS NULL LIMIT 1', $wpdb->prefix . 'tpfw_pass', (string) $mFresh->parent_nano_id_fk));
				if(empty($mParent))
				{
					$aSettings   = $oSelf->get_api_settings_options();
					$bReadFailed = !empty($wpdb->last_error);
					return new WP_REST_Response(array(
						'sMessage'  => $bReadFailed
							? __('The check-in could not be recorded - nobody was let through, try again', 'tickets-passes-for-woocommerce')
							: __('Parent Pass could not be found with the given id', 'tickets-passes-for-woocommerce'),
						'sHexColor' => $aSettings['status_406'],
					), $bReadFailed ? 500 : 401);
				}
			}
			return $oSelf->checkin_row($wpdb, $sType, $mFresh, $iUserID, $bManual);
		});
	}

	/**
	 * Re-reads the row a check-in is about, now that the check-in lock is held.
	 *
	 * Public only so the closure in checkin() can reach it; nothing else should call it.
	 * It is deliberately NOT a full revalidation - the window it closes is the caller's read.
	 * The cancel and refund paths soft delete under this same lock (with_checkin_locks()), so
	 * a revoke cannot land between this read and the usage insert.
	 *
	 * An order moved back to On hold or Pending keeps its codes but they are refused here, manual
	 * check-ins included. Revoking them instead would free the seat, and Processing alone would
	 * not issue them again.
	 *
	 * Untrusted: the scanned nano id, bound through prepare(). The order id is the live row's own,
	 * cast to int, never the caller's copy.
	 *
	 * @param wpdb   $wpdb  Database handle.
	 * @param string $sType One of ticket, timeslot, pass, guestpass.
	 * @param object $oRow  The row the caller read.
	 * @return object|WP_REST_Response The live row, or the refusal to return instead.
	 */
	public function checkin_fresh_row($wpdb, $sType, $oRow)
	{
		$aRules    = $this->get_checkin_rules($sType);
		$aSettings = $this->get_api_settings_options();
		$sNanoID   = isset($oRow->nano_id) ? (string) $oRow->nano_id : '';

		if($aRules === null || $sNanoID === '')
		{
			return new WP_REST_Response(array(
				'sMessage'  => __('The scanned code does not belong to a ticket or pass product', 'tickets-passes-for-woocommerce'),
				'sHexColor' => $aSettings['status_406'],
			), 401);
		}

		$oFresh = $wpdb->get_row($wpdb->prepare(
			'SELECT * FROM %i WHERE nano_id = %s AND deleted IS NULL LIMIT 1;',
			$wpdb->prefix . $aRules['sTable'],
			$sNanoID
		));

		// get_row() answers null both for "no such live row" and for a read that failed, and
		// last_error is what separates them. A check-in that cannot be verified must not be
		// waved through - unlike the LOCK itself, where a dead door is the worse outcome,
		// here the fallback is simply to scan again.
		if($oFresh === false || ($oFresh === null && !empty($wpdb->last_error)))
		{
			return new WP_REST_Response(array(
				'sMessage'  => __('The check-in could not be recorded - nobody was let through, try again', 'tickets-passes-for-woocommerce'),
				'sHexColor' => $aSettings['status_406'],
			), 500);
		}

		if(empty($oFresh))
		{
			return new WP_REST_Response(array(
				'sMessage'  => __('This code has been cancelled and cannot be checked in', 'tickets-passes-for-woocommerce'),
				'sHexColor' => $aSettings['status_202'],
			), 202);
		}

		if($this->order_awaits_payment($oFresh->order_id))
		{
			return new WP_REST_Response(array(
				'sMessage'  => __('The order for this code is On hold or Pending payment, so it cannot be checked in until the order is Processing or Completed', 'tickets-passes-for-woocommerce'),
				'sHexColor' => $aSettings['status_202'],
			), 202);
		}

		return $oFresh;
	}

	/**
	 * Whether the door refuses this order's codes until it is paid. The dashboards and My Account
	 * ask here too, so they cannot drift from the door. An order that cannot be loaded (deleted
	 * since) does not block its codes.
	 *
	 * @param int $iOrderID Order id.
	 * @return bool
	 */
	public function order_awaits_payment($iOrderID)
	{
		$oOrder = wc_get_order((int) $iOrderID);
		return $oOrder && $oOrder->has_status(array('on-hold', 'pending'));
	}

	/**
	 * Live check-ins of a guest pass's holder: the door admits no guest until there is one.
	 *
	 * @param wpdb   $wpdb          Database handle.
	 * @param string $sParentNanoID Nano id of the holder's pass.
	 * @return string|null The count, or null when the read failed.
	 */
	public function get_holder_uses($wpdb, $sParentNanoID)
	{
		return $wpdb->get_var($wpdb->prepare(
			'SELECT COUNT(*) FROM %i AS parent INNER JOIN %i AS s ON s.nano_id_fk = parent.nano_id
			WHERE parent.nano_id = %s AND parent.deleted IS NULL AND s.deleted IS NULL;',
			$wpdb->prefix . 'tpfw_pass', $wpdb->prefix . 'tpfw_pass_stats', $sParentNanoID
		));
	}


	/**
	 * The check-in itself, run while holding the per-code lock; call checkin() instead.
	 *
	 * Validity window, product type, max uses and cooldown, then one row in the stats table.
	 * Nothing here writes until every check has passed, so a refusal never consumes a use.
	 *
	 * Refusals answer 202 - "refused for a reason the door staff needs to read", which is what
	 * the API reference on the settings screen has always documented. Tickets and timeslot
	 * tickets used to answer 401 for the very cases a pass answered 202 for, so an app written
	 * against that reference read a used-up ticket as an authentication failure.
	 *
	 * @param wpdb   $wpdb    Database handle.
	 * @param string $sType   One of ticket, timeslot, pass, guestpass.
	 * @param object $oRow    Row being checked in.
	 * @param int    $iUserID Scanner/admin performing the check-in.
	 * @param bool   $bManual True to skip the validity-window check.
	 * @return WP_REST_Response|array
	 */
	private function checkin_row($wpdb, $sType, $oRow, $iUserID, $bManual)
	{
		$aRules    = $this->get_checkin_rules($sType);
		$aSettings = $this->get_api_settings_options();

		// An unknown type has no stats table to write to and no cooldown to read, so there is no
		// safe way to "mostly" check it in - refuse rather than let the missing rules read as
		// "no rules apply".
		if($aRules === null)
		{
			return new WP_REST_Response(array(
				'sMessage'  => __('The scanned code does not belong to a ticket or pass product', 'tickets-passes-for-woocommerce'),
				'sHexColor' => $aSettings['status_406'],
			), 401);
		}

		$sNoun     = $aRules['sNoun'];
		if($sType === 'guestpass')
		{
			// Enforce the parent-first rule here as well as at the REST route, so dashboard
			// and legacy guest rows cannot bypass it, even through a manual check-in: checkin()
			// routes any pass-table row with a parent here whatever type the caller named.
			$iParentUses = $this->get_holder_uses($wpdb, $oRow->parent_nano_id_fk);
			$bReadFailed = $iParentUses === null;
			// The parent has checked in but this guest is still dormant: activate_guest_passes()
			// could not get its lock then (it runs fail-open, so the parent's scan went through).
			// Open the window the parent's first live check-in should have opened, from the
			// duration stored on this row. Untrusted: nothing - the times come from the stats
			// table, and the UPDATE only fills a window that is still empty, so a racing
			// activation is never overwritten; losing that race refuses this scan, and a rescan
			// reads the window the winner wrote.
			if($iParentUses && empty($oRow->valid_from) && empty($oRow->valid_to))
			{
				$sParentFirstUse = $wpdb->get_var($wpdb->prepare(
					'SELECT MIN(s.created) FROM %i AS parent INNER JOIN %i AS s ON s.nano_id_fk = parent.nano_id
					WHERE parent.nano_id = %s AND parent.deleted IS NULL AND s.deleted IS NULL;',
					$wpdb->prefix . 'tpfw_pass', $wpdb->prefix . 'tpfw_pass_stats', $oRow->parent_nano_id_fk
				));
				$iParentFirstUse = is_string($sParentFirstUse) ? strtotime($sParentFirstUse) : false;
				$bReadFailed     = !empty($wpdb->last_error);
				$oParent         = $bReadFailed ? null : $wpdb->get_row($wpdb->prepare('SELECT valid_to FROM %i WHERE nano_id = %s', $wpdb->prefix . 'tpfw_pass', $oRow->parent_nano_id_fk));
				// Without the parent's end the window would be stored uncapped.
				if($oParent === null) $bReadFailed = true;
				if($iParentFirstUse !== false && !$bReadFailed)
				{
					$sGuestValidFrom = gmdate('Y-m-d H:i:s', $iParentFirstUse);
					$sGuestValidTo   = min(gmdate('Y-m-d H:i:s', $iParentFirstUse + (int)$oRow->valid_duration), $this->guest_valid_to_cap($oParent));
					$mActivated      = $wpdb->query($wpdb->prepare(
						'UPDATE %i SET valid_from = %s, valid_to = %s, updated = %s
						WHERE nano_id = %s AND deleted IS NULL AND valid_from IS NULL AND valid_to IS NULL;',
						$wpdb->prefix . 'tpfw_pass', $sGuestValidFrom, $sGuestValidTo, current_time('mysql'), $oRow->nano_id
					));
					if($mActivated === 1)
					{
						$oRow->valid_from = $sGuestValidFrom;
						$oRow->valid_to   = $sGuestValidTo;
					}
				}
			}
			if($bReadFailed)
			{
				return new WP_REST_Response(array(
					'sMessage'  => __('The check-in could not be recorded - nobody was let through, try again', 'tickets-passes-for-woocommerce'),
					'sHexColor' => $aSettings['status_406'],
				), 500);
			}
			if(!$iParentUses || empty($oRow->valid_from) || empty($oRow->valid_to))
			{
				return new WP_REST_Response(array(
					'sMessage'  => __('The pass holder must check in before this guest pass can be used', 'tickets-passes-for-woocommerce'),
					'sHexColor' => $aSettings['status_202'],
				), 202);
			}
		}

		if(!$bManual && (strtotime($oRow->valid_from) > current_time('timestamp') || current_time('timestamp') >= strtotime($oRow->valid_to)))
		{
			return new WP_REST_Response(array(
				/* translators: 1: ticket, timeslot ticket, pass or guest pass. 2: start of the validity window. 3: end of it. */
				'sMessage'  => sprintf(__('%1$s is outside its validity window (%2$s - %3$s)', 'tickets-passes-for-woocommerce'), $sNoun, gmdate($this->get_datetime_format(), strtotime($oRow->valid_from)), $this->format_valid_to($oRow, $this->get_datetime_format())),
				'sHexColor' => $aSettings['status_202'],
			), 202);
		}

		// 401 rather than 202: a code whose product is the wrong type is not something staff can
		// act on at the door, it is the same class of problem as a code that does not exist.
		// A deleted product returns false and is let through: the issued row is the authority, and
		// refusing would turn away a paid holder. Only a product that exists as another type is wrong.
		$oScannedProduct = wc_get_product($oRow->product_id);
		if($aRules['sProductClass'] !== null && $oScannedProduct && !is_a($oScannedProduct, $aRules['sProductClass']))
		{
			return new WP_REST_Response(array(
				'sMessage'  => __('The scanned code does not belong to a ticket or pass product', 'tickets-passes-for-woocommerce'),
				'sHexColor' => $aSettings['status_406'],
			), 401);
		}

		$aUsage = $this->get_checkin_usage($wpdb, $aRules['sStatsTable'], $oRow->nano_id);
		if($aUsage === null)
		{
			// Uses could not be counted, so max uses and the cooldown cannot be checked: refuse.
			return new WP_REST_Response(array(
				'sMessage'  => __('The check-in could not be recorded - nobody was let through, try again', 'tickets-passes-for-woocommerce'),
				'sHexColor' => $aSettings['status_406'],
			), 500);
		}

		if($aUsage['iUses'] >= (int)$oRow->max_uses)
		{
			return new WP_REST_Response(array(
				/* translators: 1: ticket, timeslot ticket, pass or guest pass. 2: the maximum number of uses. */
				'sMessage'  => sprintf(__('%1$s has already reached its maximum uses (%2$d)', 'tickets-passes-for-woocommerce'), $sNoun, (int)$oRow->max_uses),
				'sHexColor' => $aSettings['status_202'],
			), 202);
		}

		// (int) on the meta, not is_int(): post meta always comes back as a string, so the
		// is_int() guard this replaced was never true and the cooldown simply never applied.
		$iCooldownSec = (int)get_post_meta($oRow->product_id, $aRules['sCooldownMeta'], true);
		if($iCooldownSec > 0 && $aUsage['sLastUsed'] !== null)
		{
			// When the cooldown ends, not when the last scan was - the scanner used to show
			// staff a moment that had already passed.
			$iCooldownOver = strtotime($aUsage['sLastUsed']) + $iCooldownSec;
			if($iCooldownOver > current_time('timestamp'))
			{
				return new WP_REST_Response(array(
					'iCooldown'     => $iCooldownSec,
					'iCooldownOver' => gmdate($this->get_datetime_format('datetime'), $iCooldownOver),
					/* translators: %s: ticket, timeslot ticket, pass or guest pass. */
					'sMessage'      => sprintf(__('%s is on cooldown after a previous check-in', 'tickets-passes-for-woocommerce'), $sNoun),
					'sHexColor'     => $aSettings['status_202'],
				), 202);
			}
		}

		$oAddUsagePrepared = $wpdb->prepare(
			'INSERT INTO %i (nano_id_fk, user_id, created, updated)
			VALUES (%s, %d, %s, %s);',
			array(
				$wpdb->prefix . $aRules['sStatsTable'],
				$oRow->nano_id,
				$iUserID,
				current_time('mysql'),
				current_time('mysql'),
			)
		);

		// $wpdb->insert_id still holds the id of an earlier successful insert in the same
		// request, so it is not a failure signal - query() returning false is.
		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- $oAddUsagePrepared is the return value of $wpdb->prepare() above.
		if($wpdb->query($oAddUsagePrepared) === false)
		{
			return new WP_REST_Response(array(
				'sMessage'  => __('The check-in could not be recorded - nobody was let through, try again', 'tickets-passes-for-woocommerce'),
				'sHexColor' => $aSettings['status_406'],
			), 500);
		}

		if($sType === 'pass')
		{
			$this->activate_guest_passes($wpdb, $oRow);
		}

		// Scalars only - never the row itself. It carries user_id, order_id and the payer, and
		// the door (or an external scanner app) has no business seeing any of them.
		$aData = array(
			/* translators: %s: ticket, timeslot ticket, pass or guest pass. */
			'sMessage'   => sprintf(__('%s is valid and checked in', 'tickets-passes-for-woocommerce'), $sNoun),
			'max_uses'   => (int)$oRow->max_uses,
			'valid_from' => (string)$oRow->valid_from,
			'valid_to'   => (string)$oRow->valid_to,
			'sHexColor'  => $aSettings['status_200'],
		);

		// Only the pass table stores a name; on the other rows both are unset and nothing is added.
		$sHolderName = trim((isset($oRow->firstname) ? $oRow->firstname : '') . ' ' . (isset($oRow->lastname) ? $oRow->lastname : ''));
		if($sHolderName !== '')
		{
			$aData['sHolderName'] = $sHolderName;
		}

		// The scanner shows the holder's photo instead of the tick, so staff can check the face
		// against the pass. Only passes carry one.
		if($sType === 'pass' || $sType === 'guestpass')
		{
			$aData['sPhotoURL'] = $this->get_profile_photo_url($oRow->nano_id, $oRow->profile_image_type);
		}

		return $aData;
	}

	/**
	 * The latest a guest pass may stay valid: its parent's valid_to. A guest window is cut there so
	 * it never outlives the pass that issued it; a parent with no end leaves it uncapped.
	 *
	 * @param object|null $oParent Parent pass row (needs valid_to).
	 * @return string MySQL datetime.
	 */
	public function guest_valid_to_cap($oParent)
	{
		return (!empty($oParent->valid_to) && strtotime($oParent->valid_to) !== false) ? (string)$oParent->valid_to : '9999-12-31 23:59:59';
	}

	/**
	 * Opens the validity window of every guest pass issued under a pass, at the moment the pass
	 * itself is checked in - so a guest pass cannot be walked in ahead of its holder.
	 *
	 * Each guest's window runs for the valid_duration stored on its own row when it was minted.
	 * The product's guest-pass settings only govern issuing new guests: turning them off deletes
	 * the duration meta, and reading it here left guests already handed out dormant for good.
	 *
	 * Untrusted: nothing caller-supplied - the parent row was re-read under the check-in lock, and
	 * its nano id and the times reach SQL only through prepare().
	 *
	 * @param wpdb   $wpdb        Database handle.
	 * @param object $oPassResult The parent pass row that was just checked in.
	 * @return void
	 */
	private function activate_guest_passes($wpdb, $oPassResult)
	{
		// The same lock guards guest creation. A guest created after the first parent use
		// starts its window at creation; an earlier guest starts at this check-in.
		$this->with_named_lock($wpdb, 'tpfw_guestpass_' . $oPassResult->nano_id, function() use ($wpdb, $oPassResult)
		{
			$oPrepared = $wpdb->prepare(
				'UPDATE %i AS guest SET guest.valid_from = %s,
				guest.valid_to = LEAST(DATE_ADD(%s, INTERVAL guest.valid_duration SECOND), CAST(%s AS DATETIME)), guest.updated = %s
				WHERE guest.deleted IS NULL AND guest.parent_nano_id_fk = %s
				AND guest.valid_from IS NULL AND guest.valid_to IS NULL
				AND NOT EXISTS (SELECT 1 FROM %i AS s WHERE s.nano_id_fk = guest.nano_id AND s.deleted IS NULL);',
				$wpdb->prefix . 'tpfw_pass',
				current_time('mysql'),
				current_time('mysql'),
				$this->guest_valid_to_cap($oPassResult),
				current_time('mysql'),
				$oPassResult->nano_id,
				$wpdb->prefix . 'tpfw_pass_stats'
			);
			// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- prepared UPDATE.
			$wpdb->query($oPrepared);
		}, false);
	}

	/**
	 * Tops up the concrete timeslots generated from each recurring series.
	 *
	 * Runs both from cron (no argument - every series whose end date is still ahead and that has
	 * not been touched in the last 30 minutes) and from the admin "force create" button for one
	 * series. Each series is filled forward to the product's configured number of weeks ahead of
	 * today, never past the series end date; slots that already exist (generated or manual, live
	 * or deleted) are skipped, and future generated slots the edited rule no longer matches are
	 * retired or updated unless they are sold or reserved.
	 *
	 * @param string|int|null $sRecurringTimeslotID Series to fill, or null for the cron sweep.
	 * @return int|false Number of slots created, or false when a lookup or write failed or another
	 *                   run held a series' lock.
	 */
	public function create_recurring_timeslots($sRecurringTimeslotID = NULL)
	{
		global $wpdb;
		$iCreated                     = 0;
		$bFailed                      = false;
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
			// silently rebuilt every recurring timeslot with a lower id as well. The id is a
			// nano id, so it has to be matched as the string it is: %d cast it to 0 and the
			// button quietly matched nothing at all.
			$sRecurringTimeslotsSQL       = $wpdb->prepare('	SELECT * FROM %i
																WHERE deleted IS NULL AND end >= %s AND id = %s;', $sRecurringTimeslotsTableName,
															current_time('Y-m-d'),
															$sRecurringTimeslotID
			);
		}
		                                            
		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- $sRecurringTimeslotsSQL is the return value of $wpdb->prepare() above.
		$aRecurringTimeslotsResult = $wpdb->get_results($sRecurringTimeslotsSQL);
		if(!is_array($aRecurringTimeslotsResult) || $wpdb->last_error !== '') return false;

		if(!empty($aRecurringTimeslotsResult))
		{
			foreach($aRecurringTimeslotsResult as $iRecurringTimeslotKey => $oRecurringTimeslot)
			{
				$_timeslot_ticket_recurring_enable = get_post_meta($oRecurringTimeslot->product_id, '_tpfw_timeslot_ticket_recurring_enable', true); 
				if($_timeslot_ticket_recurring_enable != 'yes') continue;
				
				$_timeslot_ticket_recurring_future = (int)get_post_meta($oRecurringTimeslot->product_id, '_tpfw_timeslot_ticket_recurring_future', true);
				if($_timeslot_ticket_recurring_future <= 0) continue;

				// Cron and the Force-create button can fill the same series at once, and both read
				// the existing starts before inserting - so each would add the slots the other was
				// adding. One lock per series serialises them; a run that cannot get it within
				// five seconds reports failure (the holder is doing the same work). A server with
				// no named locks at all still adds the missing slots, unserialised, rather than never.
				// Bringing an edited rule's existing children in line is different: each change takes
				// the slot lock the sales paths take, fail-closed like them, so on such a server those
				// children stay as they are and the run reports failure.
				// There is deliberately no UNIQUE(timeslot_recurring_id_fk, start) key: deleted and
				// manual children share the table, and the manual-slot save's ON DUPLICATE KEY
				// UPDATE would then rewrite whichever sibling (deleted or sold) holds that start.
				list($bRan, $aRun) = $this->with_named_lock($wpdb, 'tpfw_recurring_' . $oRecurringTimeslot->id, function() use ($wpdb, $oRecurringTimeslot, $_timeslot_ticket_recurring_future, $sTimeslotTableName, $sRecurringTimeslotsTableName, $sCurrentDatetime)
				{
					$iCreated = 0;
					$bFailed  = false;
					// The series was read before this lock; the admin's series cancel takes the same
					// lock and soft deletes the rule last, so re-check it here or this run would add
					// live slots under a cancelled rule. Untrusted: nothing from the request - the id
					// is the row read above and reaches SQL only through prepare(). The whole row is
					// re-read and used from here on (I-41): a rule saved between that read and this lock
					// must not be run with its old weeks, time or places.
					$oLiveRule = $wpdb->get_row($wpdb->prepare('SELECT * FROM %i WHERE id = %s AND deleted IS NULL', $sRecurringTimeslotsTableName, $oRecurringTimeslot->id));
					if($wpdb->last_error !== '') return array(0, true);
					if(!$oLiveRule) return array(0, false);
					$oRecurringTimeslot = $oLiveRule;
					// start/end already carry a datetime (e.g. "2027-08-11 00:00:00") - appending
					// slot_start/slot_end onto them (as this used to do) built an unparsable string
					// like "2027-08-11 00:00:00 00:00:00", so strtotime() silently returned false
					// for every candidate slot and the continue guards below always fired. Strip
					// start/end down to just the date before pairing them with a slot time.
					$sRecurringStartDate = gmdate('Y-m-d', strtotime($oRecurringTimeslot->start));
					// end is the date of the last occurrence ("weeks 30-52" includes week 52), so the
					// window runs to the start of the day after it. Bounding at the end date itself
					// dropped the last week of every series, and every slot of a one-week one.
					$sRecurringEndDate   = gmdate('Y-m-d', strtotime($oRecurringTimeslot->end . ' +1 day'));
					$iSlotDurationSec    = strtotime($sRecurringStartDate . ' ' . $oRecurringTimeslot->slot_end) - strtotime($sRecurringStartDate . ' ' . $oRecurringTimeslot->slot_start);

					// Every child the series already has (manual ones included, so a hand-made slot at
					// the same time is not doubled), keyed by start so the walk below can skip it.
					// Deleted ones count too: a slot the admin cancelled must stay cancelled, and
					// filtering on deleted IS NULL had the next cron run put it back on sale.
					$sRecurringChildTimeslotsSQL = $wpdb->prepare('	SELECT id, start, end, available_slots, `manual`, deleted FROM %i
																WHERE timeslot_recurring_id_fk = %s', $sTimeslotTableName,
							$oRecurringTimeslot->id
					);
					// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- $sRecurringChildTimeslotsSQL is the return value of $wpdb->prepare() above.
					$aChildren = (array) $wpdb->get_results($sRecurringChildTimeslotsSQL);
					// An unanswered lookup reads as "no children" and would insert every slot again.
					if($wpdb->last_error !== '') return array(0, true);
					$aExistingStarts = array_flip(array_map(function($oChild) { return $oChild->start; }, $aChildren));

					$iNow       = current_time('timestamp');
					$iSeriesEnd = strtotime($sRecurringEndDate);
					// Every start the rule describes, over its whole window.
					$aRuleStarts = array();
					for($iRuleStart = strtotime($sRecurringStartDate . ' ' . $oRecurringTimeslot->slot_start); $iRuleStart < $iSeriesEnd; $iRuleStart = strtotime('+1 week', $iRuleStart))
					{
						$aRuleStarts[gmdate('Y-m-d H:i:s', $iRuleStart)] = true;
					}

					// Editing a rule - its weeks, weekday, time, duration or places - used to leave the
					// slots it had already generated exactly as they were, still on sale. Each future
					// generated child that is unsold and unreserved is brought back in line: one the
					// rule no longer describes is retired, one whose end or places differ is updated.
					// A sold or reserved child is never touched; its buyers bought it as it was. Each
					// change runs under that slot's own lock, the one sales take, and re-checks
					// "unsold and unreserved" in the same statement. Manual children are the admin's, and
					// each statement re-checks that too: an edit may have landed since the read above.
					$sTicketTableName      = $wpdb->prefix . 'tpfw_timeslot_tickets';
					$sReservationTableName = $wpdb->prefix . 'tpfw_timeslot_reservations';
					foreach($aChildren as $oChild)
					{
						if($oChild->deleted !== null || (int)$oChild->manual !== 0 || strtotime($oChild->start) < $iNow) continue;
						$bRetire  = !isset($aRuleStarts[$oChild->start]);
						$sRuleEnd = gmdate('Y-m-d H:i:s', strtotime($oChild->start) + $iSlotDurationSec);
						if(!$bRetire && $oChild->end === $sRuleEnd && (int)$oChild->available_slots === (int)$oRecurringTimeslot->available_slots) continue;

						list($bLocked, $bWritten) = $this->with_named_lock($wpdb, 'tpfw_timeslot_' . $oChild->id, function() use ($wpdb, $oChild, $oRecurringTimeslot, $bRetire, $sRuleEnd, $sTimeslotTableName, $sTicketTableName, $sReservationTableName, $sCurrentDatetime)
						{
							if(!$bRetire)
							{
								return $wpdb->query($wpdb->prepare('UPDATE %i SET end = %s, available_slots = %d, updated = %s
									WHERE id = %s AND deleted IS NULL AND `manual` = 0
									AND NOT EXISTS (SELECT 1 FROM %i WHERE timeslot_id = %s AND deleted IS NULL)
									AND NOT EXISTS (SELECT 1 FROM %i WHERE timeslot_id = %s AND deleted IS NULL)',
									$sTimeslotTableName, $sRuleEnd, $oRecurringTimeslot->available_slots, $sCurrentDatetime, $oChild->id,
									$sTicketTableName, $oChild->id, $sReservationTableName, $oChild->id)) !== false;
							}
							// Never sold or reserved at all: nothing points at it, so the row goes and the
							// rule can generate that start again if it is edited back. A soft delete would
							// read to the generator as "the admin cancelled this one", for good.
							$mDeleted = $wpdb->query($wpdb->prepare('DELETE FROM %i
								WHERE id = %s AND deleted IS NULL AND `manual` = 0
								AND NOT EXISTS (SELECT 1 FROM %i WHERE timeslot_id = %s)
								AND NOT EXISTS (SELECT 1 FROM %i WHERE timeslot_id = %s)',
								$sTimeslotTableName, $oChild->id, $sTicketTableName, $oChild->id, $sReservationTableName, $oChild->id));
							if($mDeleted === false) return false;
							if($mDeleted > 0) return true;
							// Cancelled tickets or spent reservations still point at it: take it off sale.
							return $wpdb->query($wpdb->prepare('UPDATE %i SET deleted = %s, updated = %s
								WHERE id = %s AND deleted IS NULL AND `manual` = 0
								AND NOT EXISTS (SELECT 1 FROM %i WHERE timeslot_id = %s AND deleted IS NULL)
								AND NOT EXISTS (SELECT 1 FROM %i WHERE timeslot_id = %s AND deleted IS NULL)',
								$sTimeslotTableName, $sCurrentDatetime, $sCurrentDatetime, $oChild->id,
								$sTicketTableName, $oChild->id, $sReservationTableName, $oChild->id)) !== false;
						}, true);
						if(!$bLocked || !$bWritten) $bFailed = true;
					}

					// Walk the rule week by week from its first occurrence. A slot is created when it
					// is still ahead, inside the series window, within the product's "weeks ahead of
					// today" horizon, and not already there. Because the horizon is measured from
					// today rather than from the series start, the series keeps rolling forward on
					// every run instead of stopping once the first N weeks exist.
					$iHorizon   = strtotime('+'.$_timeslot_ticket_recurring_future.' weeks', $iNow);
					for($iFutureTimeslot = strtotime($sRecurringStartDate . ' ' . $oRecurringTimeslot->slot_start); $iFutureTimeslot < $iSeriesEnd && $iFutureTimeslot <= $iHorizon; $iFutureTimeslot = strtotime('+1 week', $iFutureTimeslot))
					{
						if($iFutureTimeslot < $iNow) continue;
						$sSlotStart = gmdate('Y-m-d H:i:s', $iFutureTimeslot);
						if(isset($aExistingStarts[$sSlotStart])) continue;

						$sCreateFutureTimeslotPrepared = $wpdb->prepare(
							'INSERT INTO %i (id, product_id, user_id, start, end, available_slots, timeslot_recurring_id_fk, created, updated)
							 VALUES (%s, %d, %d, %s, %s, %d, %s, %s, %s);',
							array(
								$sTimeslotTableName,
								$this->generateNanoId(),
								$oRecurringTimeslot->product_id,
								$oRecurringTimeslot->user_id,
								$sSlotStart,
								gmdate('Y-m-d H:i:s', $iFutureTimeslot + $iSlotDurationSec),
								$oRecurringTimeslot->available_slots,
								$oRecurringTimeslot->id,
								$sCurrentDatetime,
								$sCurrentDatetime
							)
						);
						// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- $sCreateFutureTimeslotPrepared is the return value of $wpdb->prepare() above.
						if($wpdb->query($sCreateFutureTimeslotPrepared) === false) $bFailed = true;
						else $iCreated++;
					}
					return array($iCreated, $bFailed);
				}, false);
				if(!$bRan || $aRun[1]) $bFailed = true;
				if($bRan) $iCreated += $aRun[0];
			}
		}
		return $bFailed ? false : $iCreated;
	}

	

	/**
	 * Per-type table names, order-line meta prefix and message strings shared by the ticket and
	 * timeslot ticket reset/cancel helpers.
	 *
	 * These used to be four ~90-line copies of the same body that differed only in these values,
	 * which is how the timeslot copies came to re-key order-line meta under the wrong prefix.
	 *
	 * @param string $sType 'ticket' or 'timeslot'.
	 * @return array|null sTable, sStatsTable, sMetaPrefix, sQRType and the message strings, or null.
	 */
	private function get_ticket_type_rules($sType)
	{
		$aRules = array(
			'ticket' => array(
				'sTable'       => 'tpfw_tickets',
				'sStatsTable'  => 'tpfw_tickets_stats',
				'sMetaPrefix'  => 'tpfw_ticket_id_',
				'sQRType'      => 'ticket',
				'sEmptyID'     => __('Ticket Nano ID seems to be empty', 'tickets-passes-for-woocommerce'),
				'sNotFound'    => __('Ticket with given Nano ID does not seem to exist', 'tickets-passes-for-woocommerce'),
				/* translators: %s: ticket nano id */
				'sResetNote'   => __('Ticket with ID, %s, has been reset', 'tickets-passes-for-woocommerce'),
				/* translators: %s: ticket nano id */
				'sCancelNote'  => __('Ticket with ID: %s cancelled', 'tickets-passes-for-woocommerce'),
			),
			'timeslot' => array(
				'sTable'       => 'tpfw_timeslot_tickets',
				'sStatsTable'  => 'tpfw_timeslot_tickets_stats',
				'sMetaPrefix'  => 'tpfw_timeslot_ticket_id_',
				'sQRType'      => 'timeslot',
				'sEmptyID'     => __('Timeslot Nano ID seems to be empty', 'tickets-passes-for-woocommerce'),
				'sNotFound'    => __('Timeslot Ticket with given Nano ID does not seem to exist', 'tickets-passes-for-woocommerce'),
				/* translators: %s: timeslot ticket nano id */
				'sResetNote'   => __('Timeslot Ticket with ID, %s, has been reset', 'tickets-passes-for-woocommerce'),
				/* translators: %s: timeslot ticket nano id */
				'sCancelNote'  => __('Timeslot Ticket with ID: %s cancelled', 'tickets-passes-for-woocommerce'),
			),
		);
		return $aRules[$sType] ?? null;
	}

	/**
	 * Loads the row a reset/cancel acts on, or the error envelope to return when it cannot.
	 *
	 * @param string $sType   'ticket' or 'timeslot'.
	 * @param string $sNanoID Nano id.
	 * @return array Either {aRules, oRow} or {bSuccess:false, sMessage}.
	 */
	private function load_ticket_row($sType, $sNanoID)
	{
		$aRules = $this->get_ticket_type_rules($sType);
		if($aRules === null)
		{
			return array('bSuccess' => false, 'sMessage' => __('Unknown ticket type', 'tickets-passes-for-woocommerce'));
		}
		if(empty($sNanoID))
		{
			return array('bSuccess' => false, 'sMessage' => $aRules['sEmptyID']);
		}

		global $wpdb;
		$oRow = $wpdb->get_row($wpdb->prepare('SELECT * FROM %i WHERE nano_id = %s LIMIT 1', $wpdb->prefix . $aRules['sTable'], $sNanoID));
		if(empty($oRow))
		{
			return array('bSuccess' => false, 'sMessage' => $aRules['sNotFound']);
		}

		return array('aRules' => $aRules, 'oRow' => $oRow);
	}

	/**
	 * Why a reset must not bring this row back, or null when it may. A live row only has its
	 * check-ins cleared. A cancelled one comes back only when the dashboard cancelled it
	 * (manual_cancelled_at) and its order still stands: a refund, an order cancel, a trash or a
	 * slot cancel leaves manual_cancelled_at empty, and reviving that code would admit someone
	 * for money already returned. Codes cancelled on the order screen stay revoked until Create is
	 * pressed there; that mark is read fresh, past the order object's cached meta.
	 *
	 * A partial refund leaves the order standing and lands on an already cancelled seat, so the
	 * line must also have a paid unit left: for tickets more unrefunded units than live rows, for a
	 * pass (its guests share the line) any unrefunded unit. A line removed from the order has none.
	 *
	 * Untrusted: nothing from the request - the ids are the loaded row's own, cast to int and bound
	 * through prepare(). A failed read never counts as a removed line. An order counts as deleted when
	 * it does not load and its line is gone too.
	 *
	 * @param object      $oRow   Ticket, timeslot ticket or pass row.
	 * @param string|null $sTable Full ticket table name, so live rows on the line can be counted; null for passes.
	 * @return array|null bSuccess false and sMessage, or null.
	 */
	private function reset_refusal($oRow, $sTable = null)
	{
		if(empty($oRow->deleted)) return null;
		global $wpdb;
		$aRefused = array('bSuccess' => false, 'sMessage' => __('This code was revoked by a refund or an order cancellation, so it cannot be reset. Issue it again from the order instead.', 'tickets-passes-for-woocommerce'));
		$oOrder = wc_get_order((int) $oRow->order_id);
		if(empty($oRow->manual_cancelled_at) || ($oOrder && $oOrder->has_status(array('cancelled', 'refunded', 'failed', 'trash')))) return $aRefused;
		if($oOrder) $oOrder->read_meta_data(true);
		if($oOrder && $oOrder->get_meta('_tpfw_codes_cancelled') === 'yes') return $aRefused;
		$oItem = $oOrder ? $oOrder->get_item((int) $oRow->order_line_id) : false;
		if(!$oItem)
		{
			// A failed read also gives no item, so the line is only gone when its row counts 0.
			$mLines = $wpdb->get_var($wpdb->prepare('SELECT COUNT(*) FROM %i WHERE order_item_id = %d', $wpdb->prefix . 'woocommerce_order_items', (int) $oRow->order_line_id));
			if($mLines === null || (int) $mLines > 0) return array('bSuccess' => false, 'sMessage' => __('The order of this code could not be read, so the code was not reset. Retry.', 'tickets-passes-for-woocommerce'));
			if(!$oOrder) return null;   // the whole order was deleted: nothing to measure against, as before
			return array('bSuccess' => false, 'sMessage' => __('The order line of this code was removed from the order, so the code cannot be reset.', 'tickets-passes-for-woocommerce'));
		}
		$iUnrefunded = (int) $oItem->get_quantity() - abs((int) $oOrder->get_qty_refunded_for_item($oItem->get_id()));
		if($iUnrefunded <= 0) return $aRefused;
		if($sTable === null) return null;
		$mLive = $wpdb->get_var($wpdb->prepare('SELECT COUNT(*) FROM %i WHERE order_id = %d AND order_line_id = %d AND deleted IS NULL', $sTable, (int) $oRow->order_id, (int) $oRow->order_line_id));
		// A failed count cannot show a free paid unit, so it refuses rather than guess.
		if($mLive === null || (int) $mLive >= $iUnrefunded) return $aRefused;
		return null;
	}

	/**
	 * The per-unit ticket ids stored on an order line, in the order they were written.
	 *
	 * Both prefixes are collected regardless of type: a line only ever carries one family, and
	 * a line that was mis-keyed by an older version is healed by the next renumbering.
	 *
	 * @param WC_Order_Item $oOrderLine Line to read.
	 * @return array Meta key => nano id.
	 */
	private function get_line_ticket_ids($oOrderLine)
	{
		$aIDs = array();
		foreach((array) $oOrderLine->get_meta_data() as $oMeta)
		{
			if(str_starts_with($oMeta->key, 'tpfw_ticket_id_') || str_starts_with($oMeta->key, 'tpfw_timeslot_ticket_id_'))
			{
				$aIDs[$oMeta->key] = $oMeta->value;
			}
		}
		return $aIDs;
	}

	/**
	 * Clears every recorded check-in for a ticket or timeslot ticket so it becomes unused again.
	 *
	 * The whole reset runs under tpfw_issue_<line>, the lock a refund, an order cancel and issuance
	 * hold: a refund that revokes the code has either finished, and is seen by the read in
	 * reset_ticket_row_locked(), or waits until the reset is done. Lock order: line, slot, check-in.
	 *
	 * Untrusted: $sNanoID is posted by the admin; load_ticket_row() binds it and refuses an unknown
	 * one, and the lock is named after the loaded row's own line id, cast to int.
	 *
	 * @param string $sType   'ticket' or 'timeslot'.
	 * @param string $sNanoID Nano id.
	 * @return array bSuccess and sMessage.
	 */
	private function reset_ticket_row($sType, $sNanoID)
	{
		$aLoaded = $this->load_ticket_row($sType, $sNanoID);
		if(isset($aLoaded['bSuccess'])) return $aLoaded;
		global $wpdb;
		list($bRan, $aResult) = $this->with_named_lock($wpdb, 'tpfw_issue_' . (int) $aLoaded['oRow']->order_line_id, function() use ($sType, $sNanoID)
		{
			return $this->reset_ticket_row_locked($sType, $sNanoID);
		}, false);
		return $bRan ? $aResult : array('bSuccess' => false, 'sMessage' => __('Ticket reset could not be saved. Refresh and retry.', 'tickets-passes-for-woocommerce'));
	}

	/**
	 * The body of reset_ticket_row(), run while the caller holds the line's issue lock.
	 *
	 * Hard-deletes the rows in the stats table, un-deletes the ticket row, puts its id back on
	 * the order line when it had been removed by a cancel, notes the reset on the order when the
	 * order still exists, and redraws the QR image so a cancelled code works again.
	 *
	 * Untrusted: $sNanoID, as above. The row is read again here, so reset_refusal() judges what a
	 * refund left behind, and it is asked only once: WC_Order caches its refunds, so an earlier
	 * call would make this one miss the refund.
	 *
	 * @param string $sType   'ticket' or 'timeslot'.
	 * @param string $sNanoID Nano id.
	 * @return array bSuccess and sMessage.
	 */
	private function reset_ticket_row_locked($sType, $sNanoID)
	{
		$aLoaded = $this->load_ticket_row($sType, $sNanoID);
		if(isset($aLoaded['bSuccess'])) return $aLoaded;
		$aRules = $aLoaded['aRules'];
		$oRow   = $aLoaded['oRow'];
		global $wpdb;
		$aRefusal = $this->reset_refusal($oRow, $wpdb->prefix . $aRules['sTable']);
		if($aRefusal) return $aRefusal;

		$sCurrentDatetime = current_time('mysql');
		// The restore and the history wipe run under the code's check-in lock, as cancel does - see
		// with_checkin_locks(). A scan cannot land between them and have its check-in wiped. A
		// busy lock changes nothing and is reported like any failed save. Untrusted: nothing new -
		// the nano id is the loaded row's, bound through prepare().
		$fnRestore = function() use ($wpdb, $aRules, $sCurrentDatetime, $sNanoID)
		{
			list($bRan, $sResult) = $this->with_checkin_locks($wpdb, array($sNanoID), function() use ($wpdb, $aRules, $sCurrentDatetime, $sNanoID)
			{
				// false only: the row was loaded above, so 0 just means a reset within the same
				// second left nothing to change - MySQL counts changed rows, not matched ones.
				if($wpdb->query($wpdb->prepare(
					'UPDATE %i SET deleted = NULL, updated = %s, manual_cancelled_at = NULL WHERE nano_id = %s',
					$wpdb->prefix . $aRules['sTable'], $sCurrentDatetime, $sNanoID
				)) === false) return 'unsaved';
				if($wpdb->query($wpdb->prepare('DELETE FROM %i WHERE nano_id_fk = %s', $wpdb->prefix . $aRules['sStatsTable'], $sNanoID)) === false) return 'history';
				return 'reset';
			});
			return $bRan ? $sResult : 'unsaved';
		};
		if($sType === 'timeslot' && !empty($oRow->deleted))
		{
			// A cancelled timeslot ticket gave its place back, so reinstating it takes a place
			// again: counted and written under the same tpfw_timeslot_<id> lock checkout and
			// issuance take, failing closed. Untrusted: nothing new - the slot id is the row's own,
			// bound through prepare(). Counted against the slot: other live tickets (never this
			// one, so a repeated reset still fits) and live reservations, as add-to-cart counts.
			list($bRan, $mRestored) = $this->with_named_lock($wpdb, 'tpfw_timeslot_' . $oRow->timeslot_id, function() use ($wpdb, $oRow, $sNanoID, $sCurrentDatetime, $fnRestore)
			{
				// A cancelled slot has no places to give (S-121): its revoked tickets stay cancelled,
				// as issuance refuses the slot. No row and no error means cancelled or removed.
				$mPlaces = $wpdb->get_var($wpdb->prepare('SELECT available_slots FROM %i WHERE id = %s AND deleted IS NULL', $wpdb->prefix . 'tpfw_timeslots', $oRow->timeslot_id));
				if($mPlaces === null) return empty($wpdb->last_error) ? 'cancelled' : 'unread';
				$mSold   = $wpdb->get_var($wpdb->prepare(
					'SELECT COUNT(*) FROM %i WHERE timeslot_id = %s AND deleted IS NULL AND nano_id <> %s',
					$wpdb->prefix . 'tpfw_timeslot_tickets', $oRow->timeslot_id, $sNanoID
				));
				$mReserved = $wpdb->get_var($wpdb->prepare(
					'SELECT COALESCE(SUM(quantity), 0) FROM %i WHERE deleted IS NULL AND valid_to > %s AND timeslot_id = %s',
					$wpdb->prefix . 'tpfw_timeslot_reservations', $sCurrentDatetime, $oRow->timeslot_id
				));
				// A failed read is no answer; it does not reinstate the ticket.
				if($mSold === null || $mReserved === null) return 'unread';
				if((int)$mSold + (int)$mReserved >= (int)$mPlaces) return 'full';
				return $fnRestore();
			}, true);
			if(!$bRan || $mRestored === 'unread')
			{
				return array('bSuccess' => false, 'sMessage' => __('The places left on this timeslot could not be checked, so the ticket was not reset. Retry.', 'tickets-passes-for-woocommerce'));
			}
			if($mRestored === 'full')
			{
				return array('bSuccess' => false, 'sMessage' => __('This timeslot is full, so the cancelled ticket was not reset. Free a place on the timeslot first.', 'tickets-passes-for-woocommerce'));
			}
			if($mRestored === 'cancelled')
			{
				return array('bSuccess' => false, 'sMessage' => __('This timeslot was cancelled or removed, so its ticket was not reset.', 'tickets-passes-for-woocommerce'));
			}
		}
		else
		{
			$mRestored = $fnRestore();
		}
		if($mRestored === 'unsaved')
		{
			return array('bSuccess' => false, 'sMessage' => __('Ticket reset could not be saved. Refresh and retry.', 'tickets-passes-for-woocommerce'));
		}
		if($mRestored === 'history')
		{
			return array('bSuccess' => false, 'sMessage' => __('Ticket check-in history could not be reset. Retry.', 'tickets-passes-for-woocommerce'));
		}
		if(!$this->write_scanner_qr((int)$oRow->product_id, $aRules['sQRType'], $sNanoID))
		{
			return array('bSuccess' => false, 'sMessage' => __('Ticket QR could not be restored. Retry.', 'tickets-passes-for-woocommerce'));
		}

		// wc_get_order() returns false when the order has since been deleted. The ticket row
		// still has to be reset in that case, so the order bookkeeping is simply skipped. The line
		// meta is renumbered 1..n, as cancel_ticket_row() does.
		$oOrder = wc_get_order((int) $oRow->order_id);
		foreach($oOrder ? $oOrder->get_items() : array() as $oOrderLine)
		{
			if($oOrderLine->get_id() != (int) $oRow->order_line_id) continue;

			$aExisting = $this->get_line_ticket_ids($oOrderLine);
			if(!in_array($sNanoID, $aExisting, true))
			{
				foreach(array_keys($aExisting) as $sMetaKey) $oOrderLine->delete_meta_data($sMetaKey);
				$iIndex = 1;
				foreach(array_merge(array_values($aExisting), array($sNanoID)) as $sLineNanoID)
				{
					$oOrderLine->add_meta_data($aRules['sMetaPrefix'] . $iIndex++, $sLineNanoID);
				}
				if($oOrderLine->save() === false)
				{
					return array('bSuccess' => false, 'sMessage' => __('Ticket reset but order-line metadata could not be saved. Retry.', 'tickets-passes-for-woocommerce'));
				}
			}
			$oOrder->add_order_note(sprintf($aRules['sResetNote'], $sNanoID));
			$oOrder->save();
		}

		return array(
			'bSuccess' => true,
			'sMessage' => sprintf($aRules['sResetNote'], $sNanoID),
			// The row as it now stands, for the dashboard to read the status from.
			'oRow'     => (object) array_merge((array) $oRow, array('deleted' => null)),
		);
	}

	/**
	 * Cancels a ticket or timeslot ticket: soft-deletes the row and its check-ins, takes its id
	 * off the order line (renumbering the ids that remain), removes the QR image and notes the order.
	 *
	 * @param string $sType     'ticket' or 'timeslot'.
	 * @param string $sNanoID   Nano id.
	 * @param bool   $bLineMeta False defers the order-line rewrite (and the QR removal) to a second
	 *                          call, for a caller holding tpfw_timeslot_<slot> - see below.
	 * @return array bSuccess and sMessage.
	 */
	private function cancel_ticket_row($sType, $sNanoID, $bLineMeta = true)
	{
		$aLoaded = $this->load_ticket_row($sType, $sNanoID);
		if(isset($aLoaded['bSuccess'])) return $aLoaded;
		$aRules = $aLoaded['aRules'];
		$oRow   = $aLoaded['oRow'];

		global $wpdb;
		$sCurrentDatetime = current_time('mysql');
		$bAlreadyDeleted = !empty($oRow->deleted);
		if(!$bAlreadyDeleted)
		{
			// Under the code's check-in lock, so a scan in progress cannot pass on it after this -
			// see with_checkin_locks(). A busy lock is reported like any failed save.
			list($bRan, $iCancelled) = $this->with_checkin_locks($wpdb, array($sNanoID), function() use ($wpdb, $aRules, $sCurrentDatetime, $sNanoID)
			{
				return $wpdb->query($wpdb->prepare(
					'UPDATE %i SET deleted = %s, updated = %s, manual_cancelled_at = %s WHERE nano_id = %s AND deleted IS NULL',
					$wpdb->prefix . $aRules['sTable'], $sCurrentDatetime, $sCurrentDatetime, $sCurrentDatetime, $sNanoID
				));
			});
			if(!$bRan || $iCancelled !== 1)
			{
				return array('bSuccess' => false, 'sMessage' => __('Ticket cancellation could not be saved. Refresh and retry.', 'tickets-passes-for-woocommerce'));
			}
		}
		// The row's stored time, also on a retry: Create gives back the check-ins that match it.
		if($wpdb->query($wpdb->prepare(
			'UPDATE %i SET deleted = %s, updated = %s WHERE nano_id_fk = %s AND deleted IS NULL',
			$wpdb->prefix . $aRules['sStatsTable'], $bAlreadyDeleted ? $oRow->deleted : $sCurrentDatetime, $sCurrentDatetime, $sNanoID
		)) === false)
		{
			return array('bSuccess' => false, 'sMessage' => __('Ticket cancelled, but its check-ins could not be cancelled. Retry.', 'tickets-passes-for-woocommerce'));
		}

		// The line meta is rewritten under tpfw_issue_<line>, the lock the refund and removal
		// revokes hold while they rewrite the same meta, so neither saves a list read before the
		// other's save. The lock order is line -> slot -> check-in (issuance takes the line, then
		// the slot), so this lock is taken only when the caller holds neither of the others: after
		// the check-in lock above is released, and never under a slot cancel's tpfw_timeslot_<slot>
		// lock - those callers pass $bLineMeta false, then call again once the slot lock is off,
		// and that second call (row already deleted) does only this step. Untrusted: nothing from
		// the request - the line id is the row's own, cast to int. Busy: nothing written, and a
		// retry (row already deleted) redoes this step. No GET_LOCK at all: runs unserialised, as
		// the revokes do - a cancel that never finishes is worse than the race.
		if(!$bLineMeta)
		{
			$oOrder = $bAlreadyDeleted ? false : wc_get_order((int) $oRow->order_id);
			if($oOrder) $oOrder->add_order_note(sprintf($aRules['sCancelNote'], $sNanoID));
			return array('bSuccess' => true, 'sMessage' => sprintf($aRules['sCancelNote'], $sNanoID));
		}
		list($bRan, $bMetaSaved) = $this->with_named_lock($wpdb, 'tpfw_issue_' . (int) $oRow->order_line_id, function() use ($oRow, $aRules, $sNanoID, $bAlreadyDeleted)
		{
			$oOrder = wc_get_order((int) $oRow->order_id);
			if(!$oOrder || empty($oOrder->get_items())) return true;
			foreach($oOrder->get_items() as $oOrderLine)
			{
				if($oOrderLine->get_id() != (int) $oRow->order_line_id) continue;

				$aExisting = $this->get_line_ticket_ids($oOrderLine);
				if(!empty($aExisting))
				{
					foreach(array_keys($aExisting) as $sMetaKey)
					{
						$oOrderLine->delete_meta_data($sMetaKey);
					}
					// Renumber the survivors under this type's own prefix, 1..n with no gaps: the
					// emails and the order-completion path walk the ids by index.
					$iIndex = 1;
					foreach($aExisting as $sExistingNanoID)
					{
						if($sExistingNanoID === $sNanoID) continue;
						$oOrderLine->add_meta_data($aRules['sMetaPrefix'] . $iIndex, $sExistingNanoID);
						$iIndex++;
					}
					if($oOrderLine->save() === false) return false;
				}
				if(!$bAlreadyDeleted)
				{
					$oOrder->add_order_note(sprintf($aRules['sCancelNote'], $sNanoID));
					$oOrder->save();
				}
			}
			return true;
		}, false);
		if(!$bRan)
		{
			return array('bSuccess' => false, 'sMessage' => __('Ticket cancelled, but its order line is being changed in another request, so the line was not updated. Retry.', 'tickets-passes-for-woocommerce'));
		}
		if(!$bMetaSaved)
		{
			return array('bSuccess' => false, 'sMessage' => __('Ticket cancelled but order-line metadata could not be saved. Retry.', 'tickets-passes-for-woocommerce'));
		}

		$this->delete_qr_code($sNanoID);

		return array(
			'bSuccess' => true,
			'sMessage' => $bAlreadyDeleted ? __('Ticket already cancelled.', 'tickets-passes-for-woocommerce') : sprintf($aRules['sCancelNote'], $sNanoID),
		);
	}

	/**
	 * Clears every recorded check-in for a timeslot ticket so it becomes unused again.
	 *
	 * @param string $sNanoID Timeslot ticket nano id.
	 * @return array bSuccess and sMessage.
	 */
	public function reset_timeslot_ticket($sNanoID)
	{
		return $this->reset_ticket_row('timeslot', $sNanoID);
	}

	/**
	 * Cancels a timeslot ticket: soft-deletes the row, removes the QR image and notes the order.
	 *
	 * @param string $sNanoID   Timeslot ticket nano id.
	 * @param bool   $bLineMeta False while the caller holds the slot's lock: the order-line step is
	 *                          left for a second call made after it is released (cancel_ticket_row()).
	 * @return array bSuccess (bool) and sMessage (string).
	 */
	public function cancel_timeslot_ticket($sNanoID, $bLineMeta = true)
	{
		return $this->cancel_ticket_row('timeslot', $sNanoID, $bLineMeta);
	}

	/**
	 * Clears every recorded check-in for a ticket so it becomes unused again.
	 *
	 * @param string $sNanoID Ticket nano id.
	 * @return array bSuccess and sMessage.
	 */
	public function reset_ticket($sNanoID)
	{
		return $this->reset_ticket_row('ticket', $sNanoID);
	}

	/**
	 * Cancels a ticket: soft-deletes the row, removes the QR image and notes the order.
	 *
	 * @param string $sNanoID Ticket nano id.
	 * @return array bSuccess (bool) and sMessage (string).
	 */
	public function cancel_ticket($sNanoID)
	{
		return $this->cancel_ticket_row('ticket', $sNanoID);
	}

	/**
	 * Clears every recorded check-in for a pass so it becomes unused again. Runs under the line's
	 * issue lock for the reason given at reset_ticket_row().
	 *
	 * Untrusted: $sNanoID is posted by the admin. It is bound through prepare(), an unknown one is
	 * refused, and the lock is named after the found row's own line id, cast to int.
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
		$aRows = $wpdb->get_results($wpdb->prepare('SELECT * FROM %i WHERE nano_id = %s LIMIT 1', $wpdb->prefix . 'tpfw_pass', $sNanoID));
		if(empty($aRows))
		{
			return array('bSuccess' => false, 'sMessage' => __('Pass with given Nano ID does not seem to exist', 'tickets-passes-for-woocommerce'));
		}
		list($bRan, $aResult) = $this->with_named_lock($wpdb, 'tpfw_issue_' . (int) $aRows[0]->order_line_id, function() use ($sNanoID)
		{
			return $this->reset_pass_locked($sNanoID);
		}, false);
		return $bRan ? $aResult : array('bSuccess' => false, 'sMessage' => __('Pass reset could not be saved. Refresh and retry.', 'tickets-passes-for-woocommerce'));
	}

	/**
	 * The body of reset_pass(), run while the caller holds the line's issue lock.
	 *
	 * Untrusted: $sNanoID, as above. The row is read again here and reset_refusal() judges that
	 * fresh row, so a refund that revoked the pass meanwhile is seen.
	 *
	 * @param string $sNanoID Pass nano id.
	 * @return array bSuccess and sMessage, plus iMaxUses, oPass and aGuestUses on success.
	 */
	private function reset_pass_locked($sNanoID)
	{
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
		$aRefusal = $this->reset_refusal($oPassExistResult);
		if($aRefusal) return $aRefusal;
		// $sNanoID is posted by the admin; the row it names decides the branch. A guest row shares
		// its parent's order line, whose tpfw_pass_id_1 names the parent, and its QR lives in the
		// guest folder - so a guest reset leaves the line alone and redraws only its own guest QR.
		$bGuestRow        = !empty($oPassExistResult->parent_nano_id_fk);

		$iProductID       = $oPassExistResult->product_id;
		$iOrderID         = $oPassExistResult->order_id;
		$iOrderlineID     = $oPassExistResult->order_line_id;
		$oOrder           = wc_get_order($iOrderID);
		$sCurrentDatetime = current_time('mysql');

		// Every guest, cancelled ones included: the reset restores them. Read first so the pass and
		// its guests can all be locked.
		$aResetGuestIDs = $wpdb->get_col($wpdb->prepare('SELECT nano_id FROM %i WHERE parent_nano_id_fk = %s', $sPassTableName, $sNanoID));
		if(!is_array($aResetGuestIDs) || !empty($wpdb->last_error))
		{
			return array('bSuccess' => false, 'sMessage' => __('Guest passes could not be loaded. Retry.', 'tickets-passes-for-woocommerce'));
		}
		// The restore and the check-in wipe run under the check-in lock of the pass and each guest,
		// like cancel_pass(): a scan cannot land between them and be erased, leaving an extra admission.
		// A guest cancelled on its own was already replaced in My Account; restoring it would exceed the
		// guest count. Only guests never cancelled, or cancelled together with this pass, come back.
		$sParentCancelledAt = (string)($oPassExistResult->manual_cancelled_at ?? '');
		$sGuestRule = $sParentCancelledAt === ''
			? 'manual_cancelled_at IS NULL'
			: $wpdb->prepare('(manual_cancelled_at IS NULL OR manual_cancelled_at = %s)', $sParentCancelledAt);
		$fnRestore = function() use ($wpdb, $sPassTableName, $sPassStatisticTableName, $sCurrentDatetime, $sNanoID, $sGuestRule)
		{
			$sUpdatePassSQL 				= $wpdb->prepare('	UPDATE %i
											SET deleted = null, manual_cancelled_at = NULL, updated = %s,
											valid_from = IF(parent_nano_id_fk = %s, NULL, valid_from),
											valid_to = IF(parent_nano_id_fk = %s, NULL, valid_to)
											WHERE nano_id = %s OR (parent_nano_id_fk = %s AND ', $sPassTableName, $sCurrentDatetime, $sNanoID, $sNanoID, $sNanoID, $sNanoID) . $sGuestRule . ')';
			// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- $sUpdatePassSQL is the return value of $wpdb->prepare() above.
			// false only - see reset_ticket_row(): 0 is a same-second repeat, not a failure.
			if($wpdb->query($sUpdatePassSQL) === false)
			{
				return __('Pass reset could not be saved. Refresh and retry.', 'tickets-passes-for-woocommerce');
			}
			$sPassStatisticDeleteSQL 		= $wpdb->prepare('	DELETE FROM %i
										WHERE nano_id_fk = %s OR nano_id_fk IN (SELECT nano_id FROM %i WHERE parent_nano_id_fk = %s AND deleted IS NULL)', $sPassStatisticTableName, $sNanoID, $sPassTableName, $sNanoID);
			// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- $sPassStatisticDeleteSQL is the return value of $wpdb->prepare() above.
			if($wpdb->query($sPassStatisticDeleteSQL) === false)
			{
				return __('Pass check-in history could not be reset. Retry.', 'tickets-passes-for-woocommerce');
			}
			return '';
		};
		// A cancelled guest may have been replaced in My Account since, so bringing guests back is
		// counted against the product's limit, under the tpfw_guestpass_<parent> lock minting takes
		// (innermost, as in activate_guest_passes()). A reset that brings none back is not counted.
		// Untrusted: nothing new - the ids are the row's own, bound through prepare(). A busy lock,
		// no lock support or a failed count refuses.
		// No stored limit (product deleted, or guest passes switched off) means no more can be minted: nothing to exceed.
		$mGuestLimit  = get_post_meta($iProductID, '_tpfw_pass_guest_pass_quantity', true);
		$iGuestLimit  = $mGuestLimit === '' || $mGuestLimit === false ? PHP_INT_MAX : (int)$mGuestLimit;
		$sQuotaParent = $bGuestRow ? $oPassExistResult->parent_nano_id_fk : $sNanoID;
		$sRevivedRule = $bGuestRow ? $wpdb->prepare('nano_id = %s', $sNanoID) : $sGuestRule;
		$fnRestoreWithinQuota = function() use ($wpdb, $sPassTableName, $sQuotaParent, $sRevivedRule, $iGuestLimit, $bGuestRow, $aResetGuestIDs, $fnRestore)
		{
			if(!$bGuestRow && !$aResetGuestIDs) return $fnRestore();
			$sUncounted = __('Guest passes could not be loaded. Retry.', 'tickets-passes-for-woocommerce');
			$sCountSQL  = $wpdb->prepare('SELECT COUNT(*) FROM %i WHERE parent_nano_id_fk = %s AND ', $sPassTableName, $sQuotaParent);
			// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- both parts are return values of $wpdb->prepare() or a literal.
			$mRevived = $wpdb->get_var($sCountSQL . 'deleted IS NOT NULL AND ' . $sRevivedRule);
			if($mRevived === null) return $sUncounted;
			if((int)$mRevived === 0) return $fnRestore();
			list($bRan, $sError) = $this->with_named_lock($wpdb, 'tpfw_guestpass_' . $sQuotaParent, function() use ($wpdb, $sCountSQL, $sRevivedRule, $iGuestLimit, $fnRestore, $sUncounted)
			{
				// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- as above.
				$mAfter = $wpdb->get_var($sCountSQL . '(deleted IS NULL OR ' . $sRevivedRule . ')');
				if($mAfter === null) return $sUncounted;
				if((int)$mAfter > $iGuestLimit)
				{
					return __('This reset would give the pass holder more guest passes than the product allows, so nothing was reset. Cancel a guest pass or raise the guest pass quantity on the product first.', 'tickets-passes-for-woocommerce');
				}
				return $fnRestore();
			}, true);
			return $bRan ? $sError : __('Pass reset could not be saved. Refresh and retry.', 'tickets-passes-for-woocommerce');
		};
		list($bRan, $sResetError) = $this->with_checkin_locks($wpdb, array_merge(array($sNanoID), $aResetGuestIDs), $fnRestoreWithinQuota);
		if(!$bRan || $sResetError !== '')
		{
			return array('bSuccess' => false, 'sMessage' => $bRan ? $sResetError : __('Pass reset could not be saved. Refresh and retry.', 'tickets-passes-for-woocommerce'));
		}
		if(!$this->write_scanner_qr($iProductID, $bGuestRow ? 'guestpass' : 'pass', $sNanoID))
		{
			return array('bSuccess' => false, 'sMessage' => __('Pass QR could not be restored. Retry.', 'tickets-passes-for-woocommerce'));
		}
		$aGuestIDs = $wpdb->get_col($wpdb->prepare(
			'SELECT nano_id FROM %i WHERE parent_nano_id_fk = %s AND deleted IS NULL', $sPassTableName, $sNanoID
		));
		if(!is_array($aGuestIDs))
		{
			return array('bSuccess' => false, 'sMessage' => __('Guest pass verification failed. Retry.', 'tickets-passes-for-woocommerce'));
		}
		foreach($aGuestIDs as $sGuestID)
		{
			if(!$this->write_scanner_qr($iProductID, 'guestpass', $sGuestID))
			{
				return array('bSuccess' => false, 'sMessage' => __('Guest pass QR could not be restored. Retry.', 'tickets-passes-for-woocommerce'));
			}
		}
		
		// wc_get_order() returns false when the order has since been deleted. The ticket/pass
		// rows still have to be reset or cancelled in that case, so skip the order bookkeeping
		// rather than fatalling on it.
		if(!$bGuestRow && $oOrder && !empty($oOrder->get_items()))
		{
			foreach($oOrder->get_items() as $iOrderLineKey => $oOrderLine)
			{
				if($oOrderLine->get_id() == $iOrderlineID)
				{
					// update, not add: a second reset must not leave two tpfw_pass_id_1 rows behind.
					$oOrderLine->update_meta_data('tpfw_pass_id_1', $sNanoID);
					if($oOrderLine->save() === false)
						return array('bSuccess' => false, 'sMessage' => __('Pass reset but order-line metadata could not be saved. Retry.', 'tickets-passes-for-woocommerce'));
				}
			}
		}
		
		if($oOrder)
		{
			/* translators: %s: pass nano id */
			$oOrder->add_order_note(sprintf(__('Pass with ID, %s, has been reset', 'tickets-passes-for-woocommerce'), $sNanoID));
			$oOrder->save();
		}

		// Resetting a pass also resets its guest passes (the UPDATE above matches
		// nano_id OR parent_nano_id_fk) - report their own max_uses back too, not
		// just the parent's, since a guest pass isn't guaranteed to share it.
		$sGuestUsesSQL = $wpdb->prepare('	SELECT nano_id, max_uses, deleted, valid_from, valid_to FROM %i
											WHERE parent_nano_id_fk = %s', $sPassTableName, $sNanoID);
		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- $sGuestUsesSQL is the return value of $wpdb->prepare() above.
		$aGuestUses = $wpdb->get_results($sGuestUsesSQL);

		return array(
			'bSuccess'    => true,
			'sMessage'   => /* translators: %s: pass nano id */ sprintf(__('Reset Pass with Nano ID: %s', 'tickets-passes-for-woocommerce'), $sNanoID),
			'iMaxUses'   => $oPassExistResult->max_uses,
			'oPass'      => (object) array_merge((array) $oPassExistResult, array('deleted' => null)),
			'aGuestUses' => $aGuestUses,
		);
	}



	/**
	 * Cancels a pass: soft-deletes the row and its guest passes, removes the QR images and notes
	 * the order.
	 *
	 * @param string $sNanoID Pass nano id.
	 * @return array bSuccess (bool) and sMessage (string).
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
		$bAlreadyDeleted = !empty($oPassExistResult->deleted);
		// $sNanoID is posted by the admin; the row decides the branch. A guest row shares its
		// parent's order line, whose tpfw_pass_id_1 names the live parent, so cancelling a guest
		// must not clear it; its QR lives in the guest folder.
		$bGuestRow       = !empty($oPassExistResult->parent_nano_id_fk);

		$iOrderID					= $oPassExistResult->order_id;
		$iOrderlineID				= $oPassExistResult->order_line_id;
		$oOrder 					= wc_get_order($iOrderID);
		$sCurrentDatetime 			= current_time('mysql');

		// Read before the UPDATE below cancels them, so the guest images can be cleaned up with
		// the pass they hang off rather than being left behind in the guest folder.
		$sGuestNanoIDsSQL = $wpdb->prepare('SELECT nano_id FROM %i WHERE parent_nano_id_fk = %s', $sPassTableName, $sNanoID);
		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- $sGuestNanoIDsSQL is the return value of $wpdb->prepare() above.
		$aGuestNanoIDs = $wpdb->get_col($sGuestNanoIDsSQL);
		if(!is_array($aGuestNanoIDs))
		{
			return array('bSuccess' => false, 'sMessage' => __('Guest passes could not be loaded. Retry.', 'tickets-passes-for-woocommerce'));
		}

		$sUpdatePassSQL 						= $wpdb->prepare('	UPDATE %i
													SET deleted = %s, updated = %s, manual_cancelled_at = %s
													WHERE (nano_id = %s OR parent_nano_id_fk = %s) AND deleted IS NULL', $sPassTableName, $sCurrentDatetime, $sCurrentDatetime, $sCurrentDatetime, $sNanoID, $sNanoID);
		if(!$bAlreadyDeleted)
		{
			// Under the check-in lock of the pass and its guest passes - see with_checkin_locks().
			list($bRan, $iCancelled) = $this->with_checkin_locks($wpdb, array_merge(array($sNanoID), $aGuestNanoIDs), function() use ($wpdb, $sUpdatePassSQL)
			{
				// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- $sUpdatePassSQL is the return value of $wpdb->prepare() above.
				return $wpdb->query($sUpdatePassSQL);
			});
			if(!$bRan || $iCancelled === false || $iCancelled === 0)
			{
				return array('bSuccess' => false, 'sMessage' => __('Pass cancellation could not be saved. Refresh and retry.', 'tickets-passes-for-woocommerce'));
			}
		}
		
		// The time stored on each check-in's own pass row, also on a retry - see
		// TPFW_Pass_WC_Product::cancel_annual_pass().
		$sPassStatisticUpdateSQL 			= $wpdb->prepare('	UPDATE %i
																	SET deleted = (SELECT p.deleted FROM %i p WHERE p.nano_id = nano_id_fk), updated = %s
																	WHERE nano_id_fk = %s AND deleted IS NULL', $sPassStatisticTableName, $sPassTableName, $sCurrentDatetime, $sNanoID);
		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- $sPassStatisticUpdateSQL is the return value of $wpdb->prepare() above.
		if($wpdb->query($sPassStatisticUpdateSQL) === false)
		{
			return array('bSuccess' => false, 'sMessage' => __('Pass cancelled, but its check-ins could not be cancelled. Retry.', 'tickets-passes-for-woocommerce'));
		}

		$sGuestPassStatisticUpdateSQL 			= $wpdb->prepare('	UPDATE %i
																	SET deleted = (SELECT p.deleted FROM %i p WHERE p.nano_id = nano_id_fk), updated = %s
																	WHERE nano_id_fk IN (SELECT nano_id FROM %i WHERE parent_nano_id_fk = %s) AND deleted IS NULL', $sPassStatisticTableName, $sPassTableName, $sCurrentDatetime, $sPassTableName, $sNanoID);
		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- $sGuestPassStatisticUpdateSQL is the return value of $wpdb->prepare() above.
		if($wpdb->query($sGuestPassStatisticUpdateSQL) === false)
		{
			return array('bSuccess' => false, 'sMessage' => __('Pass cancelled, but the check-ins of its guest passes could not be cancelled. Retry.', 'tickets-passes-for-woocommerce'));
		}
															
		// wc_get_order() returns false when the order has since been deleted. The ticket/pass
		// rows still have to be reset or cancelled in that case, so skip the order bookkeeping
		// rather than fatalling on it.
		if($oOrder && !empty($oOrder->get_items()))
		{
			foreach($oOrder->get_items() as $iOrderLineKey => $oOrderLine)
			{
				if($oOrderLine->get_id() == (int)$iOrderlineID)
				{
					if(!$bGuestRow)
					{
						$oOrderLine->delete_meta_data('tpfw_pass_id_1');
						if($oOrderLine->save() === false)
							return array('bSuccess' => false, 'sMessage' => __('Pass cancelled but order-line metadata could not be saved. Retry.', 'tickets-passes-for-woocommerce'));
					}
					if(!$bAlreadyDeleted)
					{
					/* translators: %s: pass nano id */
					$oOrder->add_order_note(sprintf(__('Pass with ID: %s cancelled from order', 'tickets-passes-for-woocommerce'), $sNanoID));
					$oOrder->save();
					}
				}
			}
		}

		if($bGuestRow)
		{
			$this->delete_guest_qr_code($sNanoID);
		}
		else
		{
			$this->delete_qr_code($sNanoID);
		}
		foreach($aGuestNanoIDs as $sGuestNanoID)
		{
			$this->delete_guest_qr_code($sGuestNanoID);
		}

		return array(
			'bSuccess' => true,
			'bNoop' => $bAlreadyDeleted,
			'sMessage' => $bAlreadyDeleted
				? __('Pass already cancelled.', 'tickets-passes-for-woocommerce')
				: sprintf(
					/* translators: %s: pass nano id */
					__('Pass with ID: %s cancelled from order', 'tickets-passes-for-woocommerce'),
					$sNanoID
				),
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
		if(isset($settingsOptions['sDateTimeformat']) && $this->is_supported_datetime_format($settingsOptions['sDateTimeformat']))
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
		return strtr($this->get_datetime_format('date'), array('Y' => 'yyyy', 'm' => 'MM', 'd' => 'dd'));
	}

	/**
	 * The AirDatepicker "locale" object as a JS literal, translated through the plugin text domain.
	 *
	 * Every front end picker needs the same block of month and weekday names. It used to be pasted
	 * into each picker's inline script, so a fix to one copy never reached the others.
	 *
	 * @return string A JS object literal, safe to interpolate into an inline script.
	 */
	public function get_datepicker_locale_js()
	{
		return wp_json_encode(array(
			'days' => array(
				__('Sunday', 'tickets-passes-for-woocommerce'),
				__('Monday', 'tickets-passes-for-woocommerce'),
				__('Tuesday', 'tickets-passes-for-woocommerce'),
				__('Wednesday', 'tickets-passes-for-woocommerce'),
				__('Thursday', 'tickets-passes-for-woocommerce'),
				__('Friday', 'tickets-passes-for-woocommerce'),
				__('Saturday', 'tickets-passes-for-woocommerce'),
			),
			'daysShort' => array(
				__('Sun', 'tickets-passes-for-woocommerce'),
				__('Mon', 'tickets-passes-for-woocommerce'),
				__('Tue', 'tickets-passes-for-woocommerce'),
				__('Wed', 'tickets-passes-for-woocommerce'),
				__('Thu', 'tickets-passes-for-woocommerce'),
				__('Fri', 'tickets-passes-for-woocommerce'),
				__('Sat', 'tickets-passes-for-woocommerce'),
			),
			'daysMin' => array(
				__('Su', 'tickets-passes-for-woocommerce'),
				__('Mo', 'tickets-passes-for-woocommerce'),
				__('Tu', 'tickets-passes-for-woocommerce'),
				__('We', 'tickets-passes-for-woocommerce'),
				__('Th', 'tickets-passes-for-woocommerce'),
				__('Fr', 'tickets-passes-for-woocommerce'),
				__('Sa', 'tickets-passes-for-woocommerce'),
			),
			'months' => array(
				__('January', 'tickets-passes-for-woocommerce'),
				__('February', 'tickets-passes-for-woocommerce'),
				__('March', 'tickets-passes-for-woocommerce'),
				__('April', 'tickets-passes-for-woocommerce'),
				__('May', 'tickets-passes-for-woocommerce'),
				__('June', 'tickets-passes-for-woocommerce'),
				__('July', 'tickets-passes-for-woocommerce'),
				__('August', 'tickets-passes-for-woocommerce'),
				__('September', 'tickets-passes-for-woocommerce'),
				__('October', 'tickets-passes-for-woocommerce'),
				__('November', 'tickets-passes-for-woocommerce'),
				__('December', 'tickets-passes-for-woocommerce'),
			),
			'monthsShort' => array(
				__('Jan', 'tickets-passes-for-woocommerce'),
				__('Feb', 'tickets-passes-for-woocommerce'),
				__('Mar', 'tickets-passes-for-woocommerce'),
				__('Apr', 'tickets-passes-for-woocommerce'),
				__('May', 'tickets-passes-for-woocommerce'),
				__('Jun', 'tickets-passes-for-woocommerce'),
				__('Jul', 'tickets-passes-for-woocommerce'),
				__('Aug', 'tickets-passes-for-woocommerce'),
				__('Sep', 'tickets-passes-for-woocommerce'),
				__('Oct', 'tickets-passes-for-woocommerce'),
				__('Nov', 'tickets-passes-for-woocommerce'),
				__('Dec', 'tickets-passes-for-woocommerce'),
			),
			'today' => __('Today', 'tickets-passes-for-woocommerce'),
			'clear' => __('Clear', 'tickets-passes-for-woocommerce'),
		));
	}

	/**
	 * Loads the shared front end product page assets, and the date picker where one is needed.
	 *
	 * The stylesheet carries the product info list and the customer start date picker, so it is
	 * only loaded when the product shows at least one of them. The picker library is only pulled
	 * in for a Ticket/Pass whose start date the customer picks themselves, so a product without
	 * that option costs nothing extra.
	 *
	 * @return void
	 */
	public function enqueue_front_product_assets()
	{
		global $post;
		if(!is_product() || !is_singular('product') || empty($post)) return;

		$oProduct = wc_get_product($post->ID);
		if(empty($oProduct)) return;
		if(!is_a($oProduct, 'TPFW_Product_Ticket') && !is_a($oProduct, 'TPFW_Product_Pass') && !is_a($oProduct, 'TPFW_Product_Timeslot_Ticket')) return;

		$sMetaPrefix = $this->get_customer_start_date_meta_prefix($oProduct);
		$bPicker     = $sMetaPrefix !== '' && get_post_meta($post->ID, $sMetaPrefix.'_user_start_date_enable', true) == 'yes';

		if(!$bPicker && !$this->product_shows_info_rows($post->ID, is_a($oProduct, 'TPFW_Product_Timeslot_Ticket') ? '_tpfw_timeslot' : $sMetaPrefix)) return;

		// The library first: its scoped rules (.tpfw-datepicker ...) tie on specificity with the
		// .tpfw-startdate-picker overrides in front-product.css, so the later file wins.
		if($bPicker) wp_enqueue_style($this->sPrefix.'air-datepicker', TPFW_PLUGIN_URL.'lib/air-datepicker/css/air-datepicker.css', array(), TPFW_VERSION);
		wp_enqueue_style($this->sPrefix.'front-product', plugins_url('css/front-product.css', __FILE__), array(), TPFW_VERSION);

		if(!$bPicker) return;

		wp_register_script($this->sPrefix.'air-datepicker', TPFW_PLUGIN_URL.'lib/air-datepicker/js/air-datepicker.min.js', array(), TPFW_VERSION, true);
		$this->register_calendar_keys();
		// src = false: this handle exists only to carry the init that
		// render_customer_start_date_picker() builds, which needs jQuery and the library first.
		wp_register_script($this->sPrefix.'front-datepicker', false, array('jquery', $this->sPrefix.'air-datepicker', $this->sPrefix.'calendar-keys'), TPFW_VERSION, true);
		wp_enqueue_script($this->sPrefix.'front-datepicker');
	}

	/**
	 * Whether any of the product's opt-in "show on product page" rows is switched on.
	 *
	 * The toggles alone: a row may still come out empty (a "Date" row with no fixed date set),
	 * in which case the stylesheet loads for nothing, but that is the rare edge and cheaper than
	 * running the full row logic twice per page.
	 *
	 * @param int    $iProductID  Product being viewed.
	 * @param string $sMetaPrefix '_tpfw_ticket', '_tpfw_pass' or '_tpfw_timeslot'.
	 * @return bool
	 */
	private function product_shows_info_rows($iProductID, $sMetaPrefix)
	{
		foreach(array('show_max_uses', 'show_predefined_date', 'show_valid_from', 'show_valid_to', 'show_sales_window') as $sToggle)
		{
			if(get_post_meta($iProductID, $sMetaPrefix.'_'.$sToggle, true) == 'yes') return true;
		}
		return false;
	}

	/**
	 * The meta key prefix of the product type's customer-chosen start date option.
	 *
	 * @param WC_Product $oProduct Product being viewed.
	 * @return string '_tpfw_ticket', '_tpfw_pass', or '' for a type that has no such option.
	 */
	public function get_customer_start_date_meta_prefix($oProduct)
	{
		if(is_a($oProduct, 'TPFW_Product_Ticket')) return '_tpfw_ticket';
		if(is_a($oProduct, 'TPFW_Product_Pass'))   return '_tpfw_pass';
		return '';
	}

	/**
	 * Renders the customer-chosen start date picker shown above the add-to-cart button.
	 *
	 * Ticket and Pass both offer it, with identical markup, calendar options and locale, so it
	 * lives here rather than being written twice. The visible calendar is the same air-datepicker
	 * the Timeslot Ticket product uses, so the two read as one picker across the shop.
	 *
	 * The card also answers back: a pill next to the label repeats the chosen date. The details
	 * list above can only ever show the shop's own dates, so without it nothing on the page
	 * confirms what the customer just picked.
	 *
	 * @param string $sColorStyle      Inline CSS custom properties for the card, built by the caller
	 *                                 from the product type's colours in the plugin's general settings.
	 * @param string $sLabel           Field label.
	 * @param string $sHint            Short explanation shown under the label.
	 * @param string $sMinDate         Earliest selectable date as Y-m-d. Empty falls back to today.
	 * @param string $sMaxDate         Latest selectable date as Y-m-d. Empty leaves the far end open.
	 * @return void
	 */
	public function render_customer_start_date_picker($sColorStyle, $sLabel, $sHint, $sMinDate = '', $sMaxDate = '')
	{
		// Clamped to today so a product whose range was set last season does not offer dates the
		// add-to-cart validation would then refuse. Matches the same clamp on the server side.
		$sToday = gmdate('Y-m-d', current_time('timestamp'));
		if($sMinDate === '' || $sMinDate < $sToday) $sMinDate = $sToday;
		?>
		<div class="tpfw-startdate-picker" style="<?php echo esc_attr($sColorStyle); ?>">
			<div class="tpfw-startdate-picker-label">
				<div>
					<label for="tpfw-start-date-picker"><?php echo esc_html($sLabel); ?></label>
					<p class="tpfw-startdate-picker-hint"><?php echo esc_html($sHint); ?></p>
				</div>
				<span class="tpfw-startdate-chosen"><?php echo esc_html__('No date yet', 'tickets-passes-for-woocommerce'); ?></span>
			</div>
			<div class="tpfw-startdate-calendar">
				<input type="text" id="tpfw-start-date-picker" readonly placeholder="<?php echo esc_attr__('Select a date', 'tickets-passes-for-woocommerce'); ?>">
			</div>
			<p class="tpfw-startdate-error" role="alert"><?php echo esc_html__('Pick a start date before adding this to the cart.', 'tickets-passes-for-woocommerce'); ?></p>
			<input type="hidden" name="tpfw-start-date" class="tpfw-start-date-value" value="">
		</div>
		<?php
		ob_start();
		?>
		jQuery(document).ready(function()
		{
			var sFormat   = "<?php echo esc_js($this->get_datepicker_format()); ?>";
			var $oCard    = jQuery('.tpfw-startdate-picker');

			var oPicker = new AirDatepicker('#tpfw-start-date-picker', {
				dateFormat: sFormat,
				inline    : true,
				classes   : 'tpfw-datepicker',
				locale    : oCfg.locale,
				timepicker: false,
				// Clicking the chosen day again would unselect it and call onSelect without a date.
				toggleSelected: false,
				// Parsed from the parts rather than new Date('Y-m-d'), which the browser reads as
				// UTC midnight and so lands on the previous day anywhere west of it.
				minDate   : new Date(oCfg.aMin[0], oCfg.aMin[1], oCfg.aMin[2]),
				<?php if($sMaxDate !== '') : ?>
				maxDate   : new Date(oCfg.aMax[0], oCfg.aMax[1], oCfg.aMax[2]),
				<?php endif; ?>
				onSelect({ date, formattedDate })
				{
					// Built from the local date parts rather than toISOString(), which converts to
					// UTC first and so hands back the previous day for anyone west of it.
					var sMonth = ('0' + (date.getMonth() + 1)).slice(-2);
					var sDay   = ('0' + date.getDate()).slice(-2);
					jQuery('.tpfw-start-date-value').val(date.getFullYear() + '-' + sMonth + '-' + sDay);

					jQuery('.tpfw-startdate-chosen').text(formattedDate);

					$oCard.addClass('is-chosen').removeClass('is-invalid');
				},
			});
			tpfwCalendarKeys(oPicker, oCfg.oCalendarText);

			// Add-to-cart with no date is already refused server side, but that costs a page load
			// to say so. Saying it here keeps the answer next to the calendar that has to give it.
			jQuery('.tpfw-start-date-value').closest('form').on('submit', function(oEvent)
			{
				if(jQuery('.tpfw-start-date-value').val() !== '') return;

				oEvent.preventDefault();
				$oCard.addClass('is-invalid');
				$oCard[0].scrollIntoView({ block: 'center' });
			});
		});
		<?php
		// The values go in as one wp_json_encode()d argument rather than echoed into the script.
		// Dates as [year, month index, day] integers for new Date(y, m, d).
		$fnDateParts = function($sDate) { return array((int)substr($sDate, 0, 4), (int)substr($sDate, 5, 2) - 1, (int)substr($sDate, 8, 2)); };
		$aCfg = array(
			'locale' => json_decode($this->get_datepicker_locale_js()),
			'aMin'   => $fnDateParts($sMinDate),
			'aMax'   => $sMaxDate !== '' ? $fnDateParts($sMaxDate) : null,
			'oCalendarText' => $this->get_calendar_text(),
		);
		$this->stash_front_inline_script('(function(oCfg){'.ob_get_clean().'})('.wp_json_encode($aCfg).');');
	}

	/**
	 * Registers the keyboard support both product page calendars share.
	 *
	 * @return void
	 */
	public function register_calendar_keys()
	{
		wp_register_script($this->sPrefix.'calendar-keys', plugins_url('js/calendar-keys.js', __FILE__), array($this->sPrefix.'air-datepicker'), TPFW_VERSION, true);
	}

	/**
	 * Names a screen reader reads for a product page calendar and its month arrows.
	 *
	 * @return array{sGroup:string,sPrev:string,sNext:string}
	 */
	public function get_calendar_text()
	{
		return array(
			'sGroup' => __('Select a date', 'tickets-passes-for-woocommerce'),
			'sPrev'  => __('Previous month', 'tickets-passes-for-woocommerce'),
			'sNext'  => __('Next month', 'tickets-passes-for-woocommerce'),
		);
	}

	/**
	 * Stores a product's "Sales Timespan" - the {prefix}sales_timespan_* keys all three product
	 * types share.
	 *
	 * An enabled window needs a real start and end date, the end not before the start (one day is
	 * fine). Anything else is refused with an admin error and the stored window is left as it
	 * was; it used to be clamped into a window the admin never entered. Unlike the customer date
	 * range there is no clamp to today - a window that opened last month is normal.
	 *
	 * @param int    $iPostID Product id.
	 * @param string $sPrefix Meta prefix, e.g. _tpfw_ticket_.
	 * @return bool Whether a sales window is in force after the save.
	 */
	public function save_sales_timespan($iPostID, $sPrefix)
	{
		// phpcs:disable WordPress.Security.NonceVerification.Missing -- WooCommerce verifies woocommerce_meta_nonce in WC_Admin_Meta_Boxes::save_meta_boxes() before firing the woocommerce_process_product_meta_* hook this runs on.
		$bSales = sanitize_text_field(wp_unslash($_POST[$sPrefix . 'sales_timespan_enable'] ?? '')) === 'yes';
		$sStart = sanitize_text_field(wp_unslash($_POST[$sPrefix . 'sales_timespan_start'] ?? ''));
		$sEnd   = sanitize_text_field(wp_unslash($_POST[$sPrefix . 'sales_timespan_end'] ?? ''));
		// phpcs:enable WordPress.Security.NonceVerification.Missing
		if(!$bSales)
		{
			delete_post_meta($iPostID, $sPrefix . 'sales_timespan_start');
			delete_post_meta($iPostID, $sPrefix . 'sales_timespan_end');
			delete_post_meta($iPostID, $sPrefix . 'sales_timespan_enable');
			return false;
		}
		if(!$this->is_valid_ymd($sStart) || !$this->is_valid_ymd($sEnd) || $sEnd < $sStart)
		{
			WC_Admin_Meta_Boxes::add_error(__('Choose a valid sales window in ascending order.', 'tickets-passes-for-woocommerce'));
			return get_post_meta($iPostID, $sPrefix . 'sales_timespan_enable', true) === 'yes';
		}
		if(!$this->save_admin_meta($iPostID, $sPrefix . 'sales_timespan_start', $sStart)
			|| !$this->save_admin_meta($iPostID, $sPrefix . 'sales_timespan_end', $sEnd)
			|| !$this->save_admin_meta($iPostID, $sPrefix . 'sales_timespan_enable', 'yes'))
		{
			WC_Admin_Meta_Boxes::add_error(__('Sales window could not be saved. Retry.', 'tickets-passes-for-woocommerce'));
		}
		return true;
	}

	/**
	 * Stores the "Selectable From"/"Selectable To" pair a customer-picked date is chosen within.
	 *
	 * The pair is only kept while the customer owns the date. A near end newly set behind today
	 * is pulled forward to today, one already stored is kept so an expired range stays expired,
	 * and a far end left behind the near end is pushed a year past it.
	 * Ticket and Pass store the same pair under their own key names, hence the parameters.
	 *
	 * @param int    $iPostID        Product id being saved.
	 * @param bool   $bUserStartDate Whether the customer picks the date on this product.
	 * @param string $sMinKey        Meta key for the near end, which is also its field name.
	 * @param string $sMaxKey        Meta key for the far end, which is also its field name.
	 * @return bool True on success, false when the posted dates failed validation.
	 */
	public function save_customer_date_range($iPostID, $bUserStartDate, $sMinKey, $sMaxKey)
	{
		if(!$bUserStartDate)
		{
			delete_post_meta($iPostID, $sMinKey);
			delete_post_meta($iPostID, $sMaxKey);
			return true;
		}

		$sToday = gmdate('Y-m-d', current_time('timestamp'));
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- WooCommerce verifies woocommerce_meta_nonce in WC_Admin_Meta_Boxes::save_meta_boxes() before firing the woocommerce_process_product_meta_* hook this runs on.
		$sMin = sanitize_text_field(wp_unslash($_POST[$sMinKey] ?? ''));
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- WooCommerce verifies woocommerce_meta_nonce in WC_Admin_Meta_Boxes::save_meta_boxes() before firing the woocommerce_process_product_meta_* hook this runs on.
		$sMax = sanitize_text_field(wp_unslash($_POST[$sMaxKey] ?? ''));
		if(($sMin !== '' && !$this->is_valid_ymd($sMin)) || ($sMax !== '' && !$this->is_valid_ymd($sMax)) || ($sMin !== '' && $sMax !== '' && $sMax < $sMin))
		{
			WC_Admin_Meta_Boxes::add_error(__('Choose valid selectable dates in ascending order.', 'tickets-passes-for-woocommerce'));
			return false;
		}

		if($sMin === '' || ($sMin < $sToday && $sMin !== get_post_meta($iPostID, $sMinKey, true))) $sMin = $sToday;
		if($sMax === '') $sMax = gmdate('Y-m-d', strtotime('+1 year', strtotime($sToday)));
		if($sMax < $sMin) $sMax = gmdate('Y-m-d', strtotime('+1 year', strtotime($sMin)));

		if(!$this->save_admin_meta($iPostID, $sMinKey, $sMin) || !$this->save_admin_meta($iPostID, $sMaxKey, $sMax))
		{
			WC_Admin_Meta_Boxes::add_error(__('Selectable dates could not be saved. Retry.', 'tickets-passes-for-woocommerce'));
			return false;
		}
		return true;
	}

	/**
	 * update_post_meta() returns false for unchanged values, so verify that case by reading back.
	 *
	 * @param int    $iPostID Product id the meta belongs to.
	 * @param string $sKey    Meta key.
	 * @param mixed  $mValue  Value to store.
	 * @return bool True once $iPostID/$sKey holds $mValue, false when the save failed.
	 */
	public function save_admin_meta($iPostID, $sKey, $mValue)
	{
		if(update_post_meta($iPostID, $sKey, $mValue) !== false) return true;
		$mStored = get_post_meta($iPostID, $sKey, true);
		return is_array($mValue) ? $mStored === $mValue : (string)$mStored === (string)$mValue;
	}

	/**
	 * Stores the far end of an order line's validity window, so the order can show it as a window.
	 *
	 * The line only ever carries the date it starts from; the duration lives on the product and
	 * could be re-set afterwards, so the end date is worked out once, here, and kept with the line.
	 *
	 * @param WC_Order_Item_Product $oItem         Order line being built.
	 * @param string                $sStartDate    Start date, in whatever format the line stores it.
	 * @param string                $sDurationKey  Product meta key holding the duration in seconds.
	 * @return void
	 */
	public function add_valid_to_order_item_meta($oItem, $sStartDate, $sDurationKey)
	{
		$iDuration = (int)get_post_meta($oItem->get_product_id(), $sDurationKey, true);
		// Stored Y-m-d and formatted on display (TPFW_Main), so a later date-format change reaches old orders.
		$oItem->update_meta_data('tpfw_valid_to', gmdate('Y-m-d', strtotime($sStartDate) + max(1, $iDuration) - 1));
	}

	/**
	 * Puts the issued window on a line that checkout left undated, so its order line, thank-you
	 * page and emails show "Valid from/to" like a dated line's. A line that has one keeps it.
	 *
	 * @param WC_Order_Item_Product $oItem  Order line; saved by the caller.
	 * @param string                $sStart Window start, Y-m-d H:i:s site-local.
	 * @param string                $sEnd   Window end, Y-m-d H:i:s site-local.
	 * @return void
	 */
	public function add_issued_window_to_order_item_meta($oItem, $sStart, $sEnd)
	{
		$iStart = strtotime((string)$sStart);
		$iEnd   = strtotime((string)$sEnd);
		if((string)$oItem->get_meta('tpfw_valid_to') !== '' || $iStart === false || $iEnd === false) return;
		$oItem->update_meta_data('tpfw_valid_from', gmdate('Y-m-d', $iStart));
		$oItem->update_meta_data('tpfw_valid_to', gmdate('Y-m-d', max($iStart, $iEnd - 1)));
	}

	/**
	 * The last date a code works on, for the date-only "Valid to" shown before it is issued.
	 *
	 * Check-in refuses once now > valid_to, and a dated window ends at midnight, so the end
	 * instant itself belongs to the next day: a 1-day ticket for 05/09 ends 06/09 00:00 but
	 * works only on 05/09. One second back gives the day it actually still works.
	 *
	 * @param int $iStart    Start, site-local timestamp.
	 * @param int $iDuration Duration in seconds.
	 * @return string Date in the shop's date format.
	 */
	public function format_last_valid_date($iStart, $iDuration)
	{
		return gmdate($this->get_datetime_format('date'), $iStart + max(1, (int)$iDuration) - 1);
	}

	/**
	 * The end of an issued code's window as it is shown to people. valid_to is exclusive, so a
	 * window ending at midnight reads as one day too many; the last second it still works is shown
	 * instead. A timeslot ends when its event does, so it keeps the time it was given.
	 *
	 * @param object $oRow    Row with a valid_to.
	 * @param string $sFormat PHP date format.
	 * @return string
	 */
	public function format_valid_to($oRow, $sFormat)
	{
		$iEnd = strtotime($oRow->valid_to);
		return gmdate($sFormat, !isset($oRow->timeslot_id) && gmdate('His', $iEnd) === '000000' ? $iEnd - 1 : $iEnd);
	}

	/**
	 * When an undated ticket or pass starts: the order's payment, site-local, so a later Create or
	 * a retry does not move the window; now when the order has no payment date.
	 *
	 * @param int $iOrderID Order id.
	 * @return string Y-m-d H:i:s, site-local.
	 */
	public function get_activation_time($iOrderID)
	{
		$oOrder = wc_get_order($iOrderID);
		$oPaid  = ($oOrder && method_exists($oOrder, 'get_date_paid')) ? $oOrder->get_date_paid() : null;
		return $oPaid ? $oPaid->date('Y-m-d H:i:s') : current_time('mysql');
	}

	/**
	 * Queues an inline script to be attached to the shared front end handle in the footer.
	 *
	 * Not attached straight away: with a block theme WordPress renders the product template before
	 * 'wp_enqueue_scripts' fires, so the handle is not registered yet and wp_add_inline_script()
	 * would silently drop the script.
	 *
	 * @param string $sJS Script body.
	 * @return void
	 */
	private function stash_front_inline_script($sJS)
	{
		$this->sFrontInlineJS .= $sJS;
		add_action('wp_footer', array($this, 'print_front_inline_script'), 5);
	}

	/**
	 * Attaches whatever render_customer_start_date_picker() queued, before the footer prints it.
	 *
	 * @return void
	 */
	public function print_front_inline_script()
	{
		if($this->sFrontInlineJS === '') return;
		wp_add_inline_script($this->sPrefix.'front-datepicker', $this->sFrontInlineJS);
		$this->sFrontInlineJS = '';
	}

	/**
	 * Renders the optional "product details" list shown just above the add-to-cart button.
	 *
	 * Rows rather than a table: these are label and value pairs with no column headers, so
	 * a table was announcing tabular data that is not there.
	 *
	 * Every row is opt-in per product through its own toggle on the product edit screen, so a shop
	 * that would rather not publish its max-uses or sales window simply leaves them off, and a
	 * product with every toggle off renders nothing at all. Ticket, Timeslot Ticket and Pass all
	 * show the same table and only their meta key names differ, so the names are passed in rather
	 * than the renderer being written out three times.
	 *
	 * @param int    $iProductID  Product being viewed.
	 * @param array  $aKeys       Meta key names. A key left out of the array drops the row it belongs
	 *                            to - a Timeslot Ticket has no validity window of its own, because
	 *                            the slot it is booked for is the window.
	 * @param string $sColorStyle Inline custom properties from get_front_color_style(), so the list
	 *                            wears the same palette as the picker it sits next to.
	 * @return void
	 */
	public function render_product_info_table($iProductID, $aKeys, $sColorStyle = '')
	{
		$aRows       = array();
		$sDateFormat = $this->get_datetime_format('date');

		if(!empty($aKeys['show_max_uses']) && get_post_meta($iProductID, $aKeys['show_max_uses'], true) == 'yes')
		{
			$iMaxUses = (int)get_post_meta($iProductID, $aKeys['max_uses'], true);
			if($iMaxUses > 0)
			{
				$aRows[] = array(__('Maximum uses', 'tickets-passes-for-woocommerce'), number_format_i18n($iMaxUses));
			}
		}

		// A fixed start date is the event date, so it is published under its own name instead of
		// as the near end of a validity window. Only meaningful while that date exists.
		if(!empty($aKeys['show_date'])
			&& get_post_meta($iProductID, $aKeys['show_date'], true) == 'yes'
			&& get_post_meta($iProductID, $aKeys['start_enable'], true) == 'yes')
		{
			$aRows[] = array(
				__('Date', 'tickets-passes-for-woocommerce'),
				gmdate($sDateFormat, strtotime(get_post_meta($iProductID, $aKeys['start_date'], true)))
			);
		}

		// Mirrors what the cart line already shows for the same product: a fixed start date where
		// the shop set one, otherwise today, since no fixed date means "valid from purchase".
		$bShowFrom = !empty($aKeys['show_valid_from']) && get_post_meta($iProductID, $aKeys['show_valid_from'], true) == 'yes';
		$bShowTo   = !empty($aKeys['show_valid_to'])   && get_post_meta($iProductID, $aKeys['show_valid_to'], true) == 'yes';
		if($bShowFrom || $bShowTo)
		{
			$iStart = current_time('timestamp');
			if(get_post_meta($iProductID, $aKeys['start_enable'], true) == 'yes')
			{
				$iStart = strtotime(get_post_meta($iProductID, $aKeys['start_date'], true));
			}

			if($bShowFrom)
			{
				$aRows[] = array(__('Valid from', 'tickets-passes-for-woocommerce'), gmdate($sDateFormat, $iStart));
			}
			if($bShowTo)
			{
				$aRows[] = array(__('Valid to', 'tickets-passes-for-woocommerce'), $this->format_last_valid_date($iStart, (int)get_post_meta($iProductID, $aKeys['duration'], true)));
			}
		}

		if(!empty($aKeys['show_sales'])
			&& get_post_meta($iProductID, $aKeys['show_sales'], true) == 'yes'
			&& get_post_meta($iProductID, $aKeys['sales_enable'], true) == 'yes')
		{
			$aRows[] = array(
				// Not "On sale" - in a WooCommerce shop that reads as a discount, not a window.
				__('Purchasable between', 'tickets-passes-for-woocommerce'),
				sprintf(
					/* translators: 1: first date the product can be bought. 2: last date it can be bought. */
					__('%1$s - %2$s', 'tickets-passes-for-woocommerce'),
					gmdate($sDateFormat, strtotime(get_post_meta($iProductID, $aKeys['sales_start'], true))),
					gmdate($sDateFormat, strtotime(get_post_meta($iProductID, $aKeys['sales_end'], true)))
				)
			);
		}

		if(empty($aRows)) return;
		?>
		<div class="tpfw-product-info" style="<?php echo esc_attr($sColorStyle); ?>">
			<?php foreach($aRows as $aRow) : ?>
			<div class="tpfw-product-info-row">
				<span class="tpfw-product-info-label"><?php echo esc_html($aRow[0]); ?></span>
				<span class="tpfw-product-info-value"><?php echo esc_html($aRow[1]); ?></span>
			</div>
			<?php endforeach; ?>
		</div>
		<?php
	}
	/**
	 * Stores a product settings checkbox, or clears it.
	 *
	 * An unticked checkbox is simply absent from the POST, so there is nothing to store and
	 * the meta has to be deleted instead - the same six lines every one of these toggles
	 * would otherwise repeat. $bAllowed lets a caller force a toggle off when another
	 * setting rules it out, so a stale POST cannot store a combination the UI forbids.
	 *
	 * @param int    $iPostID  Product id being saved.
	 * @param string $sKey     Meta key, which is also the checkbox's field name.
	 * @param bool   $bAllowed False to clear the meta regardless of what was posted.
	 * @return bool Whether the toggle ended up enabled.
	 */
	public function save_checkbox_meta($iPostID, $sKey, $bAllowed = true)
	{
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- WooCommerce verifies woocommerce_meta_nonce in WC_Admin_Meta_Boxes::save_meta_boxes() before firing the woocommerce_process_product_meta_* hook this runs on.
		if($bAllowed && sanitize_text_field(wp_unslash($_POST[$sKey] ?? '')) == 'yes')
		{
			update_post_meta($iPostID, $sKey, 'yes');
			return true;
		}

		delete_post_meta($iPostID, $sKey);
		return false;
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
	 * Pixel width and height for a QR centre logo, or null when there is no usable image.
	 *
	 * A media-library photo used as a "logo" is often portrait and much taller than it is wide.
	 * Sizing it by width alone then lets the height run over the finder patterns and the payload,
	 * and the code stops decoding at the door. Cap the longer side, keep the aspect ratio.
	 *
	 * @param int   $iQrSize QR size in pixels, before the margin.
	 * @param mixed $sPath   Absolute path to the centre image; empty or missing for none.
	 * @return array{0:int,1:int}|null Width and height, or null for no logo.
	 */
	function tpfw_qr_logo_box($iQrSize, $sPath)
	{
		$iQrSize = (int) $iQrSize;
		if($iQrSize < 1 || !is_string($sPath) || $sPath === '' || !is_file($sPath))
		{
			return null;
		}

		// A fifth of the code, and never so small that the shop owner's logo is a smudge.
		$iMax  = max(24, (int) round($iQrSize * 0.20));
		$aSize = wp_getimagesize($sPath);
		$iSrcW = (is_array($aSize) && (int) $aSize[0] > 0) ? (int) $aSize[0] : $iMax;
		$iSrcH = (is_array($aSize) && (int) $aSize[1] > 0) ? (int) $aSize[1] : $iMax;

		if($iSrcW >= $iSrcH)
		{
			return array($iMax, max(1, (int) round($iSrcH * $iMax / $iSrcW)));
		}
		return array(max(1, (int) round($iSrcW * $iMax / $iSrcH)), $iMax);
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

		$aWriter  = new WebPWriter();
		$aLogoBox = tpfw_qr_logo_box($iSize, $sFullLogoPath);

		// Create QR code
		// Low (~7%) is enough for a plain code. A logo punched into the middle destroys modules,
		// and High (~30%) is the level Endroid documents for that case - the only one that stays
		// readable by a phone at the door once a product photo sits in the centre.
		$qrCode = new QrCode(
			data                : $sQRData,
			encoding            : new Encoding('UTF-8'),
			errorCorrectionLevel: ($aLogoBox !== null) ? new ErrorCorrectionLevelHigh() : new ErrorCorrectionLevelLow(),
			size                : $iSize,
			margin              : $iMargin,
			roundBlockSizeMode  : new RoundBlockSizeModeMargin(),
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
		if($aLogoBox !== null)
		{
			$aLogo = new Logo(
				path              : $sFullLogoPath,
				resizeToWidth     : $aLogoBox[0],
				resizeToHeight    : $aLogoBox[1],
				punchoutBackground: true
			);
		}

		if(!file_exists($sUploadFileDir))
		{
			wp_mkdir_p($sUploadFileDir);
		}

		$aQRCode = $aWriter->write($qrCode, $aLogo, $aLabel);

		// Written beside the destination and moved into place, never straight over it. A QR is
		// repainted while it is in use - the redraw job walks codes people have already paid for,
		// and a reset repaints one - so a writer that dies partway through a direct overwrite
		// leaves a truncated file, and that ticket stops scanning at the door with no way back.
		// rename() over an existing file is atomic within a filesystem, so a reader sees either
		// the whole old image or the whole new one.
		$sDest = $sUploadFileDir . $sFileName.'.webp';
		$sTemp = $sDest . '.' . getmypid() . '.tmp';

		try
		{
			$aQRCode->saveToFile($sTemp);
		}
		catch(Throwable $oThrowable)
		{
			if(file_exists($sTemp)) { wp_delete_file($sTemp); }
			throw $oThrowable;
		}

		// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged,WordPress.WP.AlternativeFunctions.rename_rename -- the false result is thrown below; the atomic replace described above, which WP_Filesystem::move() does not guarantee.
		if(!@rename($sTemp, $sDest))
		{
			if(file_exists($sTemp)) { wp_delete_file($sTemp); }
			throw new RuntimeException('tpfw: could not move the finished QR image into place at '.esc_html($sDest));
		}

		return true;
	}
