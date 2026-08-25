/**
 * The Ticket panel on the WooCommerce product edit screen.
 *
 * Covers the duration fields, the QR colour pickers and their live preview card, the QR logo
 * media picker, and the two date toggles. The QR preview itself is rendered server side - the
 * same generator that produces the real ticket - so what the shop owner sees here is what gets
 * emailed, rather than a CSS approximation of it.
 */
jQuery(document).ready(function()
{

    let aTranslations = tpfwParamsTicketWcProduct.aTranslations;

    /**
     * Turns each "duration in seconds" hidden field into a number box plus a unit dropdown.
     *
     * The value is stored as plain seconds so the PHP side never has to know about units, but
     * asking a shop owner to type 604800 for a week is not reasonable, so the stored value is
     * split into the largest unit that divides it exactly and recombined on every edit.
     *
     * @returns {void}
     */
    function tpfwInitDurationFields()
    {
        // Week, day, hour, minute, second - largest first, so the field opens on the coarsest
        // unit the stored value divides into cleanly.
        let aUnits = [604800, 86400, 3600, 60, 1];

        jQuery('.tpfw-duration-field').each(function()
        {
            let elField  = jQuery(this);
            // Ticket/Timeslot/Pass/Guest Pass JS all load together on every product
            // edit screen and all touch this generic selector - guard against double-binding.
            if(elField.data('tpfwDurationInit')) return;
            elField.data('tpfwDurationInit', true);

            let elHidden = elField.find('.tpfw-duration-seconds');
            let elNumber = elField.find('.tpfw-duration-number');
            let elUnit   = elField.find('.tpfw-duration-unit');
            let iSeconds = parseInt(elHidden.val()) || 0;

            let iChosenUnit = 1;
            for(let i = 0; i < aUnits.length; i++)
            {
                if(iSeconds > 0 && iSeconds % aUnits[i] === 0)
                {
                    iChosenUnit = aUnits[i];
                    break;
                }
            }
            elUnit.val(iChosenUnit);
            elNumber.val(iSeconds > 0 ? (iSeconds / iChosenUnit) : '');

            // Writes number x unit back into the hidden seconds field that actually submits.
            let fnRecompute = function()
            {
                let iNumberVal = parseFloat(elNumber.val()) || 0;
                let iUnitVal   = parseInt(elUnit.val()) || 1;
                elHidden.val(Math.round(iNumberVal * iUnitVal));
            }

            elNumber.on('input change', fnRecompute);
            elUnit.on('change', fnRecompute);
        });
    }
    tpfwInitDurationFields();

    // Keeps the "x / 350" counter under the Product Note textarea in sync as the shop owner types.
    jQuery('#_tpfw_ticket_note').on('input', function()
    {
        jQuery('#tpfw-ticket-note-counter').text(jQuery(this).val().length + ' / 350');
    });

    /**
     * Picks black or white text for a given background colour.
     *
     * Perceived-brightness weighting rather than a plain average, because the eye is far more
     * sensitive to green than to blue - a plain average calls a saturated blue "light" and puts
     * dark text on it.
     *
     * @param {string} sHex Background colour as #rrggbb (the leading # is optional).
     * @returns {string} '#1d2327' on light backgrounds, '#ffffff' otherwise - also the fallback
     *          for anything that is not a six-digit hex colour.
     */
    function tpfwGetContrastTextColor(sHex)
    {
        let oMatch = /^#?([0-9a-f]{2})([0-9a-f]{2})([0-9a-f]{2})$/i.exec(sHex || '');
        if(!oMatch) return '#ffffff';
        let iRed        = parseInt(oMatch[1], 16);
        let iGreen      = parseInt(oMatch[2], 16);
        let iBlue       = parseInt(oMatch[3], 16);
        let fLuminance  = (0.299 * iRed + 0.587 * iGreen + 0.114 * iBlue) / 255;
        return fLuminance > 0.6 ? '#1d2327' : '#ffffff';
    }

    /**
     * Repaints the live preview card from the current colour fields.
     *
     * Writes CSS custom properties rather than concrete rules, so the card's own stylesheet keeps
     * ownership of what each colour is actually used for.
     *
     * @param {string} sCardSelector       The preview card.
     * @param {string} sBackgroundSelector Hex field holding the card background.
     * @param {string} sForegroundSelector Hex field holding the card foreground.
     * @returns {void}
     */
    function tpfwUpdatePassCardColors(sCardSelector, sBackgroundSelector, sForegroundSelector)
    {
        let elCard        = jQuery(sCardSelector);
        if(elCard.length < 1) return;
        let sForeground   = jQuery(sForegroundSelector).val();
        elCard.css('--tpfw-pass-bg', jQuery(sBackgroundSelector).val());
        elCard.css('--tpfw-pass-fg', sForeground);
        // The header sits on the foreground colour, so it needs whichever of black/white stays
        // readable against it.
        elCard.css('--tpfw-pass-header-text', tpfwGetContrastTextColor(sForeground));
    }

    /**
     * Repaints the ticket preview card. Called from every colour handler below and once on load.
     *
     * @returns {void}
     */
    function tpfwSyncTicketPassCard()
    {
        tpfwUpdatePassCardColors('.tpfw-ticket-pass-card', '.tpfw-ticket-qr-background-hexcolor', '.tpfw-ticket-qr-foreground-hexcolor');
    }

    // Each colour row is a native colour input plus a hex text field writing the same value - the
    // text field is there so a brand colour can be pasted rather than eyeballed. Whichever is
    // edited updates the other and repaints the preview card. Three copies of the same two
    // handlers had to be kept in step by hand; one loop over the row keys does it, since the
    // classes are named tpfw-ticket-qr-<key>-colorpicker/-hexcolor.
    ['label', 'background', 'foreground'].forEach(function(sKey)
    {
        var sPicker = '.tpfw-ticket-qr-' + sKey + '-colorpicker';
        var sHex    = '.tpfw-ticket-qr-' + sKey + '-hexcolor';

        jQuery(sPicker).on('change', function()
        {
            jQuery(sHex).val(jQuery(this).val());
            tpfwSyncTicketPassCard();
        });

        jQuery(sHex).on('change', function()
        {
            jQuery(sPicker).val(jQuery(this).val());
            tpfwSyncTicketPassCard();
        });
    });

    tpfwSyncTicketPassCard();

    // Asks the server for a fresh QR image using the colours currently in the fields. The whole
    // options panel is dimmed while it renders, since changing a field mid-render would produce a
    // preview that no longer matches what the panel shows.
    jQuery('.tpfw-ticket-qr-preview').on('click', function()
    {
        var oThis            = jQuery(this);
        var oThisPageContent = jQuery(oThis).closest('.woocommerce_options_panel');
        
        var data = 
        {
            action                        : 'tpfw_ajax_settings_preview_ticket_qr',
            security                      : tpfwParamsTicketWcProduct.aNonces.ajax_settings_preview_ticket_qr,
            ticket_qr_text                : jQuery('.tpfw-ticket-qr-text').val(),
            ticket_qr_hex_background_color: jQuery('.tpfw-ticket-qr-background-hexcolor').val(),
            ticket_qr_hex_foreground_color: jQuery('.tpfw-ticket-qr-foreground-hexcolor').val(),
            ticket_qr_hex_label_color     : jQuery('.tpfw-ticket-qr-label-hexcolor').val(),
            ticket_qr_image_id            : jQuery('.tpfw-ticket-qr-logo-id').val(),  
            post_id                       : parseInt(jQuery(this).attr('data-attr-postid')),              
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
                // The file is overwritten in place, so the URL never changes - blanking the src
                // and appending a timestamp is what forces the browser past its cached copy.
                jQuery('.tpfw-ticket-qr-preview-image').attr('src', "")
                jQuery('.tpfw-ticket-qr-preview-image').attr('src', oResult.data.sTicketPreviewURL+'?' + new Date().getTime())
            }
            else
            {
                alert(oResult.data.sMessage || aTranslations.sPreviewFailed);
            }
        })
        .fail(function()
        {
            alert(aTranslations.sPreviewFailed);
        })
        .always(function()
        {
            jQuery(oThis).css('pointer-events', 'auto');
            jQuery(oThisPageContent).css('pointer-events', 'auto');
            jQuery(oThis).fadeTo('450', 1);
            jQuery(oThisPageContent).fadeTo('450', 1);
        });
    })

    // Picks the logo shown in the middle of the QR code, through the standard WordPress media
    // modal rather than a bespoke uploader, so it can reuse images already in the library.
    jQuery(document).on('click', '.tpfw-ticket-qr-upload', function()
    {
        const oCustomUploader = wp.media(
            {
                title: aTranslations.sInsertQRLogo,
                library : {
                    // Deliberately not scoped to this post: the same logo is normally reused
                    // across every ticket product, so the whole image library is offered.
                    type : 'image'
                },
                button: {
                    text: aTranslations.sUseSelected,
                },
                multiple: false
            }
        )
        .on( 'select', function() 
        {                 
            const oAttachment = oCustomUploader.state().get('selection').first().toJSON();
            jQuery('.tpfw-ticket-qr-logo-id').val(oAttachment.id).trigger('change');            
            jQuery('.tpfw-ticket-qr-remove').show();
            jQuery('.tpfw-ticket-qr-upload').hide();
            // Re-render the preview with the new logo. Deferred so the hidden field's change
            // event has settled before the preview reads it back.
            setTimeout(() =>
            {
                jQuery('.tpfw-ticket-qr-preview').trigger('click')
            }, 200);
        })
        
        // Pre-select the logo already attached to this product, so re-opening the picker shows
        // the current choice rather than an empty library.
        oCustomUploader.on('open', function()
        {
            // iImageID was never declared anywhere, so this threw a ReferenceError every time
            // the picker opened and the pre-selection never happened. The id lives in the hidden
            // field the select handler above writes to.
            const iImageID = parseInt(jQuery('.tpfw-ticket-qr-logo-id').val());

            if(iImageID)
            {
                const oSelection  = oCustomUploader.state().get('selection');
                const oAttachment = wp.media.attachment(iImageID);
                oAttachment.fetch();
                oSelection.add(oAttachment ? [oAttachment] : []);
            }
        })
        oCustomUploader.open()	
    });

    // Clears the logo and re-renders the preview without it.
    jQuery(document).on('click', '.tpfw-ticket-qr-remove', function()
    {
        jQuery('.tpfw-ticket-qr-logo-id').val("").trigger('change');
        jQuery('.tpfw-ticket-qr-remove').hide();
        jQuery('.tpfw-ticket-qr-upload').show();
        setTimeout(() =>
        {
            jQuery('.tpfw-ticket-qr-preview').trigger('click')
        }, 200);
    });

    // A fixed start date only applies when the shop owner has opted into one - otherwise the
    // ticket becomes valid at purchase - so the date field follows its own toggle.
    jQuery('#_tpfw_ticket_predefined_start_date_enable').on('change', function()
    {
        if(jQuery('#_tpfw_ticket_predefined_start_date_enable').is(':checked'))
        {
            jQuery('#_tpfw_ticket_predefined_start_date').closest('p').removeClass('hide')
            // A fixed date and a customer-picked one are two answers to the same question,
            // so switching one on switches the other off rather than refusing the click.
            jQuery('#_tpfw_ticket_user_start_date_enable').prop('checked', false).trigger('change')
            // A fixed date publishes itself, so it replaces the validity window rows rather
            // than being listed alongside them.
            jQuery('#_tpfw_ticket_show_predefined_date').closest('p').removeClass('hide')
            jQuery('#_tpfw_ticket_show_valid_from').prop('checked', false).closest('p').addClass('hide')
            jQuery('#_tpfw_ticket_show_valid_to').prop('checked', false).closest('p').addClass('hide')
        }
        else
        {
            jQuery('#_tpfw_ticket_predefined_start_date').closest('p').addClass('hide')
            jQuery('#_tpfw_ticket_show_predefined_date').prop('checked', false).closest('p').addClass('hide')
            if(!jQuery('#_tpfw_ticket_user_start_date_enable').is(':checked'))
            {
                jQuery('#_tpfw_ticket_show_valid_from').closest('p').removeClass('hide')
                jQuery('#_tpfw_ticket_show_valid_to').closest('p').removeClass('hide')
            }
        }
    })

    // The two validity dates are only worth publishing while the shop owns them - a
    // customer-picked start date is not known until the ticket is bought.
    jQuery('#_tpfw_ticket_user_start_date_enable').on('change', function()
    {
        if(jQuery('#_tpfw_ticket_user_start_date_enable').is(':checked'))
        {
            jQuery('#_tpfw_ticket_predefined_start_date_enable').prop('checked', false).trigger('change')
            jQuery('#_tpfw_ticket_show_valid_from').prop('checked', false).closest('p').addClass('hide')
            jQuery('#_tpfw_ticket_show_valid_to').prop('checked', false).closest('p').addClass('hide')
            // The window the calendar on the product page offers is only a question worth
            // asking while the customer is the one answering it.
            jQuery('#_tpfw_ticket_user_start_date_min').closest('p').removeClass('hide')
            jQuery('#_tpfw_ticket_user_start_date_max').closest('p').removeClass('hide')
        }
        else
        {
            jQuery('#_tpfw_ticket_user_start_date_min').closest('p').addClass('hide')
            jQuery('#_tpfw_ticket_user_start_date_max').closest('p').addClass('hide')
            if(!jQuery('#_tpfw_ticket_predefined_start_date_enable').is(':checked'))
            {
                jQuery('#_tpfw_ticket_show_valid_from').closest('p').removeClass('hide')
                jQuery('#_tpfw_ticket_show_valid_to').closest('p').removeClass('hide')
            }
        }
    })

    // The far end of the offered range can never sit behind the near end. The value is dragged
    // along rather than just floored, so the field never holds a date its own min forbids - an
    // invalid control that is then hidden by the toggle above would block the whole product save.
    jQuery('#_tpfw_ticket_user_start_date_min').on('change', function()
    {
        let elMax = jQuery('#_tpfw_ticket_user_start_date_max')
        elMax.attr('min', jQuery(this).val())
        if(elMax.val() < jQuery(this).val()) elMax.val(jQuery(this).val())
    })

    // Same for the sales window: both ends of it are hidden until it is switched on.

    // The sales window may not close before it opens. The value is dragged along rather than
    // just floored, so the field never holds a date its own min forbids - an invalid control
    // that the toggle above then hides would block the whole product save.
    jQuery('#_tpfw_ticket_sales_timespan_start').on('change', function()
    {
        let elEnd = jQuery('#_tpfw_ticket_sales_timespan_end')
        elEnd.attr('min', jQuery(this).val())
        if(elEnd.val() < jQuery(this).val()) elEnd.val(jQuery(this).val())
    })
    jQuery('#_tpfw_ticket_sales_timespan_enable').on('change', function()
    {
        if(jQuery('#_tpfw_ticket_sales_timespan_enable').is(':checked'))
        {
            jQuery('#_tpfw_ticket_sales_timespan_start').closest('p').removeClass('hide')
            jQuery('#_tpfw_ticket_sales_timespan_end').closest('p').removeClass('hide')
            jQuery('#_tpfw_ticket_show_sales_window').closest('p').removeClass('hide')
        }
        else
        {
            jQuery('#_tpfw_ticket_sales_timespan_start').closest('p').addClass('hide')
            jQuery('#_tpfw_ticket_sales_timespan_end').closest('p').addClass('hide')
            jQuery('#_tpfw_ticket_show_sales_window').prop('checked', false).closest('p').addClass('hide')
        }
    })

    // WooCommerce hides pricing for unknown product types, so it has to be forced back on -
    // both when the type dropdown changes and on initial load of an existing ticket.
    function tpfwShowTicketPanels()
    {
        jQuery('.general_tab').show();
        jQuery('.pricing').show();
    }

    jQuery(document.body).on('woocommerce-product-type-change', function(event, type)
    {
        if(type == 'tpfw-ticket')
        {
            tpfwShowTicketPanels();
        }
    });

    if(jQuery('#product-type').val() == 'tpfw-ticket')
    {
        tpfwShowTicketPanels();
        jQuery('#inventory_product_data ._manage_stock_field').addClass('show_if_tpfw-ticket').show();
    }
})