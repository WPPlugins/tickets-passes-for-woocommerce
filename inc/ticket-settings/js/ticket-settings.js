/**
 * Ticket settings screen.
 *
 * The enable toggle, the hint text, the seven colour rows and the AJAX save. Saving reloads on
 * success so the page re-renders from the stored options.
 */
jQuery(document).ready(function()
{

    // The accent colour and the rest of the extra rows only mean anything once the product
    // type is switched on, so they follow the toggle instead of sitting there greyed out.
    jQuery('.tpfw-ticket-enable').on('change', function()
    {
        jQuery('.tpfw-ticket-extra-row').toggleClass('hide', !jQuery(this).is(':checked'));
    // The semicolon is load bearing: the next statement starts with "[", so without it the
    // array is parsed as an index into the expression above and nothing below this ever binds.
    });

    // Each colour row is a native colour input plus a hex text field writing the same option -
    // the text field is there so a brand colour can be pasted rather than eyeballed. One loop
    // over the row keys keeps the seven pairs in step, since the classes are named
    // tpfw-ticket-color-<key>-colorpicker/-hexcolor.
    ['accent', 'text', 'border', 'background', 'hint', 'dayname', 'navtitle'].forEach(function(sKey)
    {
        var sPicker = '.tpfw-ticket-color-' + sKey + '-colorpicker';
        var sHex    = '.tpfw-ticket-color-' + sKey + '-hexcolor';

        jQuery(sPicker).on('change', function() { jQuery(sHex).val(jQuery(this).val()); });
        jQuery(sHex).on('change', function() { jQuery(sPicker).val(jQuery(this).val()); });
    });

    jQuery('.tpfw-admin-ticket-settings-save').on('click', function()
    {
        var oThis            = jQuery(this);
        var oThisPageContent = jQuery(oThis).closest('.tpfw-settings-page');

        // var, not a bare assignment - this was an implicit global on window.
        var bEnableTicketProduct = 0;
        if(jQuery('.tpfw-ticket-enable').is(':checked'))
        {
            bEnableTicketProduct = 1;
        }

        var data =
        {
            action                : 'tpfw_ajax_save_tpfw_ticket_settings',
            security              : tpfwParamsTicketSettings.aNonces.ajax_save_tpfw_ticket_settings,
            bEnableTicketProduct  : bEnableTicketProduct,
            sTicketHintText       : jQuery('.tpfw-ticket-hint-text').val(),
            sTicketColorAccent    : jQuery('.tpfw-ticket-color-accent-hexcolor').val(),
            sTicketColorText      : jQuery('.tpfw-ticket-color-text-hexcolor').val(),
            sTicketColorBorder    : jQuery('.tpfw-ticket-color-border-hexcolor').val(),
            sTicketColorBackground: jQuery('.tpfw-ticket-color-background-hexcolor').val(),
            sTicketColorHint      : jQuery('.tpfw-ticket-color-hint-hexcolor').val(),
            sTicketColorDayName   : jQuery('.tpfw-ticket-color-dayname-hexcolor').val(),
            sTicketColorNavTitle  : jQuery('.tpfw-ticket-color-navtitle-hexcolor').val(),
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
                alert(oResult.data.sMessage || tpfwParamsTicketSettings.translations.sSaveFailed);
            }
        })
        .fail(function()
        {
            alert(tpfwParamsTicketSettings.translations.sSaveFailed);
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
