jQuery(document).ready(function()
{

    /**
     * Timeslot Ticket settings screen: the enable toggle, the seven colour rows and the
     * AJAX save. Saving reloads on success so the page re-renders from the stored options.
     */

    // The colour rows and hint text only mean anything once the product type is switched on.
    jQuery('.tpfw-timeslot-enable').on('change', function()
    {
        jQuery('.tpfw-timeslot-ticket-extra-row').toggleClass('hide', !jQuery(this).is(':checked'));
    });

    // Each colour row is a native colour input plus a hex text field writing the same option -
    // the text field is there so a brand colour can be pasted rather than eyeballed. Seven
    // copies of the same two handlers had to be kept in step by hand; one loop over the row
    // keys does it, since the classes are named tpfw-timeslot-color-<key>-colorpicker/-hexcolor.
    ['accent', 'text', 'border', 'background', 'hint', 'dayname', 'navtitle'].forEach(function(sKey)
    {
        var sPicker = '.tpfw-timeslot-color-' + sKey + '-colorpicker';
        var sHex    = '.tpfw-timeslot-color-' + sKey + '-hexcolor';

        jQuery(sPicker).on('change', function() { jQuery(sHex).val(jQuery(this).val()); });
        jQuery(sHex).on('change', function() { jQuery(sPicker).val(jQuery(this).val()); });
    });

    jQuery('.tpfw-admin-timeslot-ticket-settings-save').on('click', function()
    {
        var oThis            = jQuery(this);
        var oThisPageContent = jQuery(oThis).closest('.tpfw-settings-page');

        // var, not a bare assignment - this was an implicit global on window.
        var bEnableTimeslotProduct = 0;
        if(jQuery('.tpfw-timeslot-enable').is(':checked'))
        {
            bEnableTimeslotProduct = 1;
        }

        var data =
        {
            action                    : 'tpfw_ajax_save_tpfw_timeslot_ticket_settings',
            security                  : tpfwParamsTimeslotTicketSettings.aNonces.ajax_save_tpfw_timeslot_ticket_settings,
            bEnableTimeslotProduct    : bEnableTimeslotProduct,
            sTimeslotHintText         : jQuery('.tpfw-timeslot-hint-text').val(),
            sTimeslotColorAccent      : jQuery('.tpfw-timeslot-color-accent-hexcolor').val(),
            sTimeslotColorText        : jQuery('.tpfw-timeslot-color-text-hexcolor').val(),
            sTimeslotColorBorder      : jQuery('.tpfw-timeslot-color-border-hexcolor').val(),
            sTimeslotColorBackground  : jQuery('.tpfw-timeslot-color-background-hexcolor').val(),
            sTimeslotColorHint        : jQuery('.tpfw-timeslot-color-hint-hexcolor').val(),
            sTimeslotColorDayName     : jQuery('.tpfw-timeslot-color-dayname-hexcolor').val(),
            sTimeslotColorNavTitle    : jQuery('.tpfw-timeslot-color-navtitle-hexcolor').val(),
        }

        jQuery(oThis).css('pointer-events', 'none');
        jQuery(oThisPageContent).css('pointer-events', 'none');
        jQuery(oThis).fadeTo('fast', 0.2);
        jQuery(oThisPageContent).fadeTo('fast', 0.2);

        jQuery.ajax({
            url: ajaxurl,
            data: data,
            dataType: 'JSON',
            method: 'POST',
        })
        .done(function(oResult)
        {
            if(oResult.success == true)
            {
                window.location.reload();
            }
            else
            {
                alert(oResult.data.sMessage || tpfwParamsTimeslotTicketSettings.translations.sSaveFailed);
            }
        })
        .fail(function()
        {
            alert(tpfwParamsTimeslotTicketSettings.translations.sSaveFailed);
        })
        .always(function()
        {
            jQuery(oThis).css('pointer-events', 'auto');
            jQuery(oThisPageContent).css('pointer-events', 'auto');
            jQuery(oThis).fadeTo('450', 1);
            jQuery(oThisPageContent).fadeTo('450', 1);
        });
    })
})
