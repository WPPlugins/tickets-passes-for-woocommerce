/**
 * Row actions on the Timeslot Tickets dashboard: resend, cancel, reset and manual check-in.
 *
 * All four are delegated from document rather than bound to the buttons, because the table is
 * re-rendered by the filter/paging reloads and directly bound handlers would not survive that.
 * Each one dims its row while the request is in flight and then patches just the cells that
 * changed, so a long filtered list does not jump back to the top on every action.
 */
jQuery(document).ready(function()
{
    // Re-sends the ticket email to the buyer. Nothing on the row changes.
    jQuery(document).on('click', '.btn-admin-resend-timeslot-ticket', function()
    {
        var oThis 	  = jQuery(this);
        var oThisRow  = jQuery(oThis).closest('tr');
        
        var data = {
            action  : 'tpfw_ajax_admin_resend_timeslot_ticket',
            security: tpfwParamsTimeslotTicketDashboard.aNonces.ajax_admin_resend_timeslot_ticket,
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
                alert(oResult.data.sMessage || tpfwParamsTimeslotTicketDashboard.translations.sActionFailed);
            }
        })
        .fail(function()
        {
            alert(tpfwParamsTimeslotTicketDashboard.translations.sActionFailed);
        })
        .always(function()
        {
            jQuery(oThis).css('pointer-events', 'auto');
            jQuery(oThisRow).css('pointer-events', 'auto');
            jQuery(oThis).fadeTo('450', 1);
            jQuery(oThisRow).fadeTo('450', 1);
        });
    })

    
    // Cancels the ticket: the row keeps its place but loses every action, since a cancelled
    // ticket can only be brought back with Reset.
    jQuery(document).on('click', '.btn-admin-cancel-timeslot-ticket', function()
    {
        var oThis 	  = jQuery(this);
        var oThisRow  = jQuery(oThis).closest('tr');
        
        var data = {
            action      : 'tpfw_ajax_admin_cancel_timeslot_ticket',
            security    : tpfwParamsTimeslotTicketDashboard.aNonces.ajax_admin_cancel_timeslot_ticket,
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
                jQuery(oThisRow).find('td.column-status').html(oResult.data.sNewStatus)								                
                jQuery(oThis).fadeTo('450', 1);
                jQuery(oThis).css('pointer-events', 'auto');
                jQuery(oThis).hide();
                jQuery(oThis).closest('.tpfw-actions').find('.btn-admin-resend-timeslot-ticket').hide();
                jQuery(oThis).closest('.tpfw-actions').find('.btn-admin-checkin-timeslot').hide();
            }
            else
            {
                alert(oResult.data.sMessage || tpfwParamsTimeslotTicketDashboard.translations.sActionFailed);
            }
        })
        .fail(function()
        {
            alert(tpfwParamsTimeslotTicketDashboard.translations.sActionFailed);
        })
        .always(function()
        {
            // jQuery(oThis).css('pointer-events', 'auto');
            jQuery(oThisRow).css('pointer-events', 'auto');
            // jQuery(oThis).fadeTo('450', 1);
            jQuery(oThisRow).fadeTo('450', 1);
        });
    })



    // Reset clears the recorded check-ins and un-cancels the ticket, so it is the one action
    // that brings the other three buttons back.
    jQuery(document).on('click', '.btn-admin-reset-timeslot-ticket', function()
    {
        var oThis 	  = jQuery(this);
        var oThisRow  = jQuery(oThis).closest('tr');
        
        var data = {
            action      : 'tpfw_ajax_admin_reset_timeslot_ticket',
            security    : tpfwParamsTimeslotTicketDashboard.aNonces.ajax_admin_reset_timeslot_ticket,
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
                jQuery(oThisRow).find('td.column-status').html(oResult.data.sNewStatus)
                jQuery(oThis).closest('.tpfw-actions').find('.btn-admin-cancel-timeslot-ticket').show();
                jQuery(oThis).closest('.tpfw-actions').find('.btn-admin-resend-timeslot-ticket').show();
                jQuery(oThis).closest('.tpfw-actions').find('.btn-admin-checkin-timeslot').show();
                jQuery(oThisRow).find('td.column-cancelled').html('')
                jQuery(oThisRow).find('td.column-checkins').text('0 / ' + jQuery(oThis).closest('.tpfw-actions').find('.btn-admin-checkin-timeslot').attr('data-attr-maxuses'))
            }
            else
            {
                alert(oResult.data.sMessage || tpfwParamsTimeslotTicketDashboard.translations.sActionFailed);
            }
        })
        .fail(function()
        {
            alert(tpfwParamsTimeslotTicketDashboard.translations.sActionFailed);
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
    // server runs the same checkin_timeslot_ticket() the scanner endpoint does, so the validity
    // window, the usage count and the cooldown are enforced identically.
    jQuery(document).on('click', '.btn-admin-checkin-timeslot', function()
    {
        var oThis 	  = jQuery(this);
        var oThisRow  = jQuery(oThis).closest('tr');
        
        var data = {
            action      : 'tpfw_ajax_checkin_timeslot',
            security    : tpfwParamsTimeslotTicketDashboard.aNonces.ajax_checkin_timeslot,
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
                jQuery(oThisRow).find('td.column-status').html(oResult.data.sNewStatus)
                jQuery(oThisRow).find('td.column-checkins').html(oResult.data.sNewUses)
                if(oResult.data.bMaxUsesReached)
                {
                    jQuery(oThis).closest('.tpfw-actions').find('.btn-admin-checkin-timeslot').hide();
                }
            }							
            else
            {
                alert(oResult.data.sMessage || tpfwParamsTimeslotTicketDashboard.translations.sActionFailed);
            }
        })
        .fail(function()
        {
            alert(tpfwParamsTimeslotTicketDashboard.translations.sActionFailed);
        })
        .always(function(oResult)
        {
            jQuery(oThisRow).css('pointer-events', 'auto');
            jQuery(oThisRow).fadeTo('450', 1);

            // Skip re-showing the checkin button via fadeTo() when it was just
            // intentionally hidden above - fadeTo() unhides hidden elements. always()
            // hands us the jqXHR rather than the response when the request failed, so
            // data has to be checked before it is read.
            if(!(oResult && oResult.data && oResult.data.bMaxUsesReached))
            {
                jQuery(oThis).css('pointer-events', 'auto');
                jQuery(oThis).fadeTo('450', 1);
            }
        });
    })
})