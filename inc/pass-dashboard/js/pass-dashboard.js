/**
 * Row actions on the Passes dashboard: delete profile image, resend, cancel, reset, manual
 * check-in, and the guest pass expander.
 *
 * All of them are delegated from document rather than bound to the buttons, because the table is
 * re-rendered by the filter/paging reloads and directly bound handlers would not survive that.
 *
 * What makes this dashboard different from the ticket ones is guest passes: a pass row can own a
 * group of guest rows, cancelling or resetting the parent cascades to them server side, and this
 * file mirrors that cascade in the DOM so neither action needs a page reload.
 */
jQuery(document).ready(function()
{
    /**
     * Writes HTML into one cell of a row, whether or not that row is a guest row.
     *
     * Guest row cells wrap their content in .tpfw-row-inner (so it can slide open/closed) - normal
     * pass row cells don't. A button click can come from either, so writing into "its own row"
     * has to check for the wrapper rather than assuming one or the other.
     *
     * @param {Element|jQuery} oRow         The <tr> the clicked button belongs to.
     * @param {string}         sColumnClass Class on the target <td>, without the leading dot.
     * @param {string}         sHtml        Markup to write.
     * @returns {void}
     */
    function setOwnRowCellHtml(oRow, sColumnClass, sHtml)
    {
        var oCell  = jQuery(oRow).find('td.' + sColumnClass);
        var oInner = oCell.find('.tpfw-row-inner');
        (oInner.length ? oInner : oCell).html(sHtml);
    }

    // Removes the holder's profile photo from a pass - the moderation escape hatch for a photo
    // that should not have been uploaded. The row keeps every other action.
    jQuery(document).on('click', '.btn-admin-delete-pass-image', function()
    {
        var oThis 	  = jQuery(this);
        var oThisRow  = jQuery(oThis).closest('tr');
        
        var data = 
        {
            action            : 'tpfw_ajax_admin_delete_pass_image',
            security          : tpfwParamsPassDashboard.aNonces.ajax_admin_delete_pass_image,
            nano_id           : jQuery(this).attr('data-attr-nanoid'),
            user_id           : jQuery(this).attr('data-attr-userid'),
            row_id            : jQuery(this).attr('data-attr-rowid'),
            profile_image_type: jQuery(this).attr('data-attr-imagetype'),
        }

        jQuery(oThis).css('pointer-events', 'none');
        jQuery(oThisRow).css('pointer-events', 'none');
        jQuery(oThis).fadeTo('fast', 0.2);
        jQuery(oThisRow).fadeTo('fast', 0.2);
        
        jQuery.ajax({
            url     : ajaxurl,
            data    : data,
            dataType: 'JSON',
            method  : 'POST',
        })
        .done(function(oResult)
        {						
            if(oResult.success == true)
            {
                jQuery(oThis).hide();
                jQuery(oThisRow).find('img').remove();
            }							
            else
            {
                alert(oResult.data.sMessage || tpfwParamsPassDashboard.translations.sActionFailed);
            }
        })
        .fail(function()
        {
            alert(tpfwParamsPassDashboard.translations.sActionFailed);
        })
        .always(function()
        {
            jQuery(oThis).css('pointer-events', 'auto');
            jQuery(oThisRow).css('pointer-events', 'auto');
            jQuery(oThis).fadeTo('450', 1);
            jQuery(oThisRow).fadeTo('450', 1);
        });
    })


    
    // Re-sends the pass email to the holder. Nothing on the row changes.
    jQuery(document).on('click', '.btn-admin-resend-pass', function()
    {
        var oThis 	  = jQuery(this);
        var oThisRow  = jQuery(oThis).closest('tr');
        
        var data = 
        {
            action  : 'tpfw_ajax_admin_resend_pass',
            security: tpfwParamsPassDashboard.aNonces.ajax_admin_resend_pass,
            nano_id : jQuery(this).attr('data-attr-nanoid'),
            order_id: jQuery(this).attr('data-attr-orderid'),
            user_id : jQuery(this).attr('data-attr-userid'),
        }

        jQuery(oThis).css('pointer-events', 'none');
        jQuery(oThisRow).css('pointer-events', 'none');
        jQuery(oThis).fadeTo('fast', 0.2);
        jQuery(oThisRow).fadeTo('fast', 0.2);
                    
        jQuery.ajax({
            url     : ajaxurl,
            data    : data,
            dataType: 'JSON',
            method  : 'POST',
        })
        .done(function(oResult)
        {						
            if(oResult.success == true)
            {
            }							
            else
            {
                alert(oResult.data.sMessage || tpfwParamsPassDashboard.translations.sActionFailed);
            }
        })
        .fail(function()
        {
            alert(tpfwParamsPassDashboard.translations.sActionFailed);
        })
        .always(function()
        {
            jQuery(oThis).css('pointer-events', 'auto');
            jQuery(oThisRow).css('pointer-events', 'auto');
            jQuery(oThis).fadeTo('450', 1);
            jQuery(oThisRow).fadeTo('450', 1);
        });
    })

    

    // Cancels the pass and, server side, every guest pass hanging off it. The row keeps its
    // place but loses every action, since a cancelled pass can only be brought back with Reset.
    jQuery(document).on('click', '.btn-admin-cancel-pass', function()
    {
        var oThis 	  = jQuery(this);
        var oThisRow  = jQuery(oThis).closest('tr');
        
        var data = 
        {
            action : 'tpfw_ajax_admin_cancel_pass',
            security: tpfwParamsPassDashboard.aNonces.ajax_admin_cancel_pass,
            nano_id: jQuery(this).attr('data-attr-nanoid'),
            order_id: jQuery(this).attr('data-attr-orderid'),
            orderline_id: jQuery(this).attr('data-attr-orderlineid'),
        }

        jQuery(oThis).css('pointer-events', 'none');
        jQuery(oThisRow).css('pointer-events', 'none');
        jQuery(oThis).fadeTo('fast', 0.2);
        jQuery(oThisRow).fadeTo('fast', 0.2);
                    
        jQuery.ajax({
            url     : ajaxurl,
            data    : data,
            dataType: 'JSON',
            method  : 'POST',
        })
        .done(function(oResult)
        {
            if(oResult.success == true)
            {
                setOwnRowCellHtml(oThisRow, 'column-status', oResult.data.sNewStatus);
                setOwnRowCellHtml(oThisRow, 'column-cancelled', oResult.data.sCancelledDate);
                jQuery(oThis).fadeTo('450', 1);
                jQuery(oThis).css('pointer-events', 'auto');
                jQuery(oThis).hide();
                jQuery(oThis).closest('.tpfw-actions').find('.btn-admin-resend-pass').hide();
                jQuery(oThis).closest('.tpfw-actions').find('.btn-admin-checkin-pass').hide();

                // Cancelling a pass cancels its guest passes too (backend
                // cascades this in one query) - mirror that in the guest pass rows
                // already in the DOM instead of requiring a page reload.
                var sParentNanoId = oThis.attr('data-attr-nanoid');
                var oGuestRows    = jQuery('.tpfw-guestpass-row[data-parent-nanoid="' + sParentNanoId + '"]');
                // Guest row cells wrap their content in .tpfw-row-inner (for the
                // slide animation) - write into that, not the <td> itself, or
                // this replaces the wrapper and breaks the collapse/expand.
                oGuestRows.find('td.column-status .tpfw-row-inner').html(oResult.data.sNewStatus);
                // A guest pass can only be reactivated by resetting its parent -
                // an independent Reset on it would be misleading, so a cancelled
                // guest row loses every action, not just Cancel/Resend.
                oGuestRows.find('.tpfw-actions .tpfw-btn').hide();

                // A cancelled parent shouldn't leave its guest rows sitting open -
                // if this group is currently expanded, slide it closed. No-op for
                // a guest row's own cancel button, since oGuestRows is empty then
                // (guest passes don't have their own guest groups).
                if(oGuestRows.hasClass('is-open'))
                {
                    oGuestRows.removeClass('is-open');
                    oGuestRows.find('.tpfw-row-inner').slideUp('fast');
                }
            }
            else
            {
                alert(oResult.data.sMessage || tpfwParamsPassDashboard.translations.sActionFailed);
            }
        })
        .fail(function()
        {
            alert(tpfwParamsPassDashboard.translations.sActionFailed);
        })
        .always(function()
        {
            // Only the row is restored, not the button: on success it was just hidden, and
            // fadeTo() would unhide it again.
            jQuery(oThisRow).css('pointer-events', 'auto');
            jQuery(oThisRow).fadeTo('450', 1);
        });
    })



    // Reset clears the recorded check-ins and un-cancels the pass and its guest passes, so it is
    // the one action that brings the other buttons back - on the parent row and the guest rows.
    jQuery(document).on('click', '.btn-admin-reset-pass', function()
    {
        var oThis 	  = jQuery(this);
        var oThisRow  = jQuery(oThis).closest('tr');
        
        var data = 
        {
            action      : 'tpfw_ajax_admin_reset_pass',
            security    : tpfwParamsPassDashboard.aNonces.ajax_admin_reset_pass,
            nano_id     : jQuery(this).attr('data-attr-nanoid'),
            order_id    : jQuery(this).attr('data-attr-orderid'),
            orderline_id: jQuery(this).attr('data-attr-orderlineid'),
        }

        jQuery(oThis).css('pointer-events', 'none');
        jQuery(oThisRow).css('pointer-events', 'none');
        jQuery(oThis).fadeTo('fast', 0.2);
        jQuery(oThisRow).fadeTo('fast', 0.2);
                    
        jQuery.ajax({
            url     : ajaxurl,
            data    : data,
            dataType: 'JSON',
            method  : 'POST',
        })
        .done(function(oResult)
        {
            if(oResult.success == true)
            {
                setOwnRowCellHtml(oThisRow, 'column-status', oResult.data.sNewStatus);
                jQuery(oThis).closest('.tpfw-actions').find('.btn-admin-cancel-pass').show();
                jQuery(oThis).closest('.tpfw-actions').find('.btn-admin-resend-pass').show();
                jQuery(oThis).closest('.tpfw-actions').find('.btn-admin-checkin-pass').show();
                // sNewUses is "0 / max_uses" (the row's own max_uses, from the
                // backend) - not just "0", to match the format used everywhere
                // else in this column.
                setOwnRowCellHtml(oThisRow, 'column-uses', oResult.data.sNewUses);
                setOwnRowCellHtml(oThisRow, 'column-cancelled', '')

                // Resetting a pass reactivates its guest passes too (backend
                // cascades this) - mirror that in the guest pass rows already in the
                // DOM instead of requiring a page reload.
                var sParentNanoId = oThis.attr('data-attr-nanoid');
                var oGuestRows    = jQuery('.tpfw-guestpass-row[data-parent-nanoid="' + sParentNanoId + '"]');
                // See the cancel handler above - write into .tpfw-row-inner, not
                // the <td>, so the slide-animation wrapper isn't clobbered.
                oGuestRows.find('td.column-status .tpfw-row-inner').html(oResult.data.sNewStatus);
                // A cancelled guest row has every action hidden (see the cancel
                // handler above) - resetting the parent reactivates it, so bring
                // them all back, not just Cancel/Resend.
                oGuestRows.find('.btn-admin-cancel-pass, .btn-admin-resend-pass, .btn-admin-checkin-pass, .btn-admin-reset-pass').show();

                // Each guest pass reports its own max_uses (not assumed to match
                // the parent's, or a hardcoded "3") - update each guest row by
                // its own nano_id rather than blanket-setting the whole group.
                jQuery.each(oResult.data.aGuestUses, function(iIndex, oGuestUse)
                {
                    var oGuestRow = oGuestRows.filter('[data-nanoid="' + oGuestUse.sNanoId + '"]');
                    oGuestRow.find('td.column-uses .tpfw-row-inner').text(oGuestUse.sNewUses);
                });
            }
            else
            {
                alert(oResult.data.sMessage || tpfwParamsPassDashboard.translations.sActionFailed);
            }
        })
        .fail(function()
        {
            alert(tpfwParamsPassDashboard.translations.sActionFailed);
        })
        .always(function()
        {
            jQuery(oThis).css('pointer-events', 'auto');
            jQuery(oThisRow).css('pointer-events', 'auto');
            jQuery(oThis).fadeTo('450', 1);
            jQuery(oThisRow).fadeTo('450', 1);
        });
    })


    // Manual check-in for door staff working from the dashboard rather than the scanner. The
    // server runs the same checkin_pass() the scanner endpoint does, so the validity window, the
    // usage count and the cooldown are enforced identically.
    jQuery(document).on('click', '.btn-admin-checkin-pass', function()
    {
        var oThis 	  = jQuery(this);
        var oThisRow  = jQuery(oThis).closest('tr');
        
        var data = {
            action      : 'tpfw_ajax_checkin_pass',
            security    : tpfwParamsPassDashboard.aNonces.ajax_checkin_pass,
            max_uses    : jQuery(this).attr('data-attr-maxuses'),
            user_id     : jQuery(this).attr('data-attr-userid'),
            nano_id     : jQuery(this).attr('data-attr-nanoid'),            
        }
                
        jQuery(oThis).css('pointer-events', 'none');
        jQuery(oThisRow).css('pointer-events', 'none');
        jQuery(oThis).fadeTo('fast', 0.2);
        jQuery(oThisRow).fadeTo('fast', 0.2);
                    
        jQuery.ajax({
            url     : ajaxurl,
            data    : data,
            dataType: 'JSON',
            method  : 'POST',
        })
        .done(function(oResult)
        {		
            if(oResult.success == true)
            {
                setOwnRowCellHtml(oThisRow, 'column-uses', oResult.data.sNewUses);
                if(oResult.data.bMaxUsesReached)
                {
                    jQuery(oThis).closest('.tpfw-actions').find('.btn-admin-checkin-pass').hide();
                }
            }
            else
            {
                // A rejected check-in - outside the validity window, max uses reached, still in
                // cooldown - used to be silent whenever the server sent no sMessage with it.
                alert(oResult.data.sMessage || tpfwParamsPassDashboard.translations.sActionFailed);
            }
        })
        .fail(function()
        {
            alert(tpfwParamsPassDashboard.translations.sActionFailed);
        })
        .always(function(oResult)
        {
            jQuery(oThisRow).css('pointer-events', 'auto');
            jQuery(oThisRow).fadeTo('450', 1);

            // A checkin writes to the stats row for this nano_id, which briefly
            // locks it - firing another checkin before that write lands makes it
            // silently no-op. Keep the button disabled a bit past the request
            // finishing so the row has time to unlock.
            // ponytail: fixed 2s cooldown, switch to polling row-lock state if 2s
            // ever proves too short/long under real load.
            setTimeout(function()
            {
                // Skip re-showing the checkin button via fadeTo() when it was just
                // intentionally hidden above - fadeTo() unhides hidden elements. always()
                // hands us the jqXHR rather than the response when the request failed, so
                // data has to be checked before it is read.
                if(oResult && oResult.data && oResult.data.bMaxUsesReached)
                {
                    return;
                }

                jQuery(oThis).css('pointer-events', 'auto');
                jQuery(oThis).fadeTo('450', 1);
            }, 2000);
        });
    })


    // Expands or collapses the guest pass rows belonging to one pass. The guest rows are always
    // in the table - this only slides their contents open.
    jQuery(document).on('click', '.btn-admin-toggle-guestpass', function()
    {
        var oThis          = jQuery(this);
        var sParentNanoId  = oThis.attr('data-attr-nanoid');
        var oOwnRows       = jQuery('.tpfw-guestpass-row[data-parent-nanoid="' + sParentNanoId + '"]');

        // Only one pass's guest rows are ever open at a time - collapse any
        // other open group first, so pressing Guest Pass on a different row
        // can't leave a previous pass's guests showing alongside it.
        jQuery('.tpfw-guestpass-row.is-open').not(oOwnRows).removeClass('is-open').find('.tpfw-row-inner').slideUp('fast');

        // The <tr> itself is never hidden (animating height on <tr>/<td> is
        // unreliable across browsers) - instead each cell's content lives in a
        // .tpfw-row-inner div that slides open/closed like any normal block
        // element, and the row's rendered height just follows it.
        oOwnRows.toggleClass('is-open');
        oOwnRows.find('.tpfw-row-inner').slideToggle('fast');
    })

})