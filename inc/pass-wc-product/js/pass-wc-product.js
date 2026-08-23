/**
 * The Pass panel on the WooCommerce product edit screen.
 *
 * A pass product carries two QR designs, not one: the holder's own pass and the guest passes it
 * can hand out. Both are configured the same way - three colour rows, a live preview card, a
 * server-rendered QR preview and a logo picker - so they are wired by one shared binder rather
 * than two copies of the same 130 lines. The guest pass half only applies while guest passes are
 * enabled, which is what tpfwToggleGuestpassQRTab() is watching.
 */
jQuery(document).ready(function()
{

    let aTranslations = tpfwParamsPassWcProduct.aTranslations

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
     * Repaints a live preview card from the current colour fields.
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
     * Wires up one complete QR design section - colours, preview card, server preview and logo.
     *
     * The pass's own QR and the guest pass QR are configured identically and their markup follows
     * the same tpfw-<key>-qr-* naming, so both go through this. What differs is only which preview
     * card to repaint, which admin-ajax action renders the preview, and which key that action
     * answers with; everything else is derived from sKey.
     *
     * @param {string} sKey          Section key, 'pass' or 'guestpass'.
     * @param {string} sCardSelector The live preview card belonging to this section.
     * @param {string} sAction       admin-ajax action that renders the QR preview.
     * @param {string} sURLKey       Property on the response holding the rendered image URL.
     * @returns {void}
     */
    function tpfwBindQRSection(sKey, sCardSelector, sAction, sURLKey)
    {
        var sBase    = '.tpfw-' + sKey + '-qr-';
        var sLogoID  = sBase + 'logo-id';
        var sPreview = sBase + 'preview';

        /** Repaints this section's preview card from its own colour fields. */
        function syncCard()
        {
            tpfwUpdatePassCardColors(sCardSelector, sBase + 'background-hexcolor', sBase + 'foreground-hexcolor');
        }

        // Each colour row is a native colour input plus a hex text field writing the same value -
        // the text field is there so a brand colour can be pasted rather than eyeballed.
        // Whichever is edited updates the other and repaints the preview card.
        ['label', 'background', 'foreground'].forEach(function(sRow)
        {
            var sPicker = sBase + sRow + '-colorpicker';
            var sHex    = sBase + sRow + '-hexcolor';

            jQuery(sPicker).on('change', function()
            {
                jQuery(sHex).val(jQuery(this).val());
                syncCard();
            });

            jQuery(sHex).on('change', function()
            {
                jQuery(sPicker).val(jQuery(this).val());
                syncCard();
            });
        });

        syncCard();

        // Asks the server for a fresh QR image using the colours currently in the fields. The
        // whole options panel is dimmed while it renders, since changing a field mid-render would
        // produce a preview that no longer matches what the panel shows.
        jQuery(sPreview).on('click', function()
        {
            var oThis            = jQuery(this);
            var oThisPageContent = jQuery(oThis).closest('.woocommerce_options_panel');

            var data = {
                action                        : 'tpfw_' + sAction,
                security                      : tpfwParamsPassWcProduct.aNonces[sAction],
                post_id                       : parseInt(jQuery(this).attr('data-attr-postid')),
            };
            data[sKey + '_qr_text']                 = jQuery(sBase + 'text').val();
            data[sKey + '_qr_hex_background_color'] = jQuery(sBase + 'background-hexcolor').val();
            data[sKey + '_qr_hex_foreground_color'] = jQuery(sBase + 'foreground-hexcolor').val();
            data[sKey + '_qr_hex_label_color']      = jQuery(sBase + 'label-hexcolor').val();
            data[sKey + '_qr_image_id']             = jQuery(sLogoID).val();

            jQuery(oThis).css('pointer-events', 'none');
            jQuery(oThisPageContent).css('pointer-events', 'none');
            jQuery(oThis).fadeTo('fast', 0.2);
            jQuery(oThisPageContent).fadeTo('fast', 0.2);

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
                    // The file is overwritten in place, so the URL never changes - blanking the
                    // src and appending a timestamp is what forces the browser past its cache.
                    jQuery(sBase + 'preview-image').attr('src', "");
                    jQuery(sBase + 'preview-image').attr('src', oResult.data[sURLKey] + '?' + new Date().getTime());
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
        });

        // Picks the logo shown in the middle of the QR code, through the standard WordPress media
        // modal rather than a bespoke uploader, so it can reuse images already in the library.
        jQuery(document).on('click', sBase + 'upload', function()
        {
            const oCustomUploader = wp.media({
                title  : aTranslations.sInsertQRLogo,
                library:
                {
                    // Deliberately not scoped to this post: the same logo is normally reused
                    // across every product, so the whole image library is offered.
                    type: 'image'
                },
                button :
                {
                    text: aTranslations.sUseSelected
                },
                multiple: false
            })
            .on('select', function()
            {
                const oAttachment = oCustomUploader.state().get('selection').first().toJSON();
                jQuery(sLogoID).val(oAttachment.id).trigger('change');
                jQuery(sBase + 'remove').show();
                jQuery(sBase + 'upload').hide();
                // Re-render the preview with the new logo. Deferred so the hidden field's change
                // event has settled before the preview reads it back.
                setTimeout(function() { jQuery(sPreview).trigger('click'); }, 200);
            });

            // Pre-select the logo already attached to this product, so re-opening the picker
            // shows the current choice rather than an empty library.
            oCustomUploader.on('open', function()
            {
                // iImageID was never declared anywhere, so this threw a ReferenceError every time
                // the picker opened and the pre-selection never happened. The id lives in the
                // hidden field the select handler above writes to.
                const iImageID = parseInt(jQuery(sLogoID).val());

                if(iImageID)
                {
                    const oSelection  = oCustomUploader.state().get('selection');
                    const oAttachment = wp.media.attachment(iImageID);
                    oAttachment.fetch();
                    oSelection.add(oAttachment ? [oAttachment] : []);
                }
            });

            oCustomUploader.open();
        });

        // Clears the logo and re-renders the preview without it.
        jQuery(document).on('click', sBase + 'remove', function()
        {
            jQuery(sLogoID).val("").trigger('change');
            jQuery(sBase + 'remove').hide();
            jQuery(sBase + 'upload').show();
            setTimeout(function() { jQuery(sPreview).trigger('click'); }, 200);
        });
    }

    tpfwBindQRSection('pass', '.tpfw-pass-own-card', 'ajax_settings_preview_pass_qr', 'sPassPreviewURL');
    tpfwBindQRSection('guestpass', '.tpfw-guestpass-pass-card', 'ajax_settings_preview_guestpass_qr', 'sGuestpassPreviewURL');

    // A fixed start date only applies when the shop owner has opted into one - otherwise the pass
    // becomes valid at purchase - so the date field follows its own toggle.
    jQuery('#_tpfw_pass_predefined_start_date_enable').on('change', function()
    {
        if(jQuery('#_tpfw_pass_predefined_start_date_enable').is(':checked'))
        {
            jQuery('#_tpfw_pass_predefined_start_date').closest('p').removeClass('hide')
        }
        else
        {
            jQuery('#_tpfw_pass_predefined_start_date').closest('p').addClass('hide')
        }
    })

    // The compression and size limits only mean anything once holders are allowed to upload a
    // profile photo at all.
    jQuery('#_tpfw_pass_profile_image_upload_enable').on('change', function()
    {                                               
        if(jQuery('#_tpfw_pass_profile_image_upload_enable').is(':checked'))
        {                                                                     
            jQuery('#_tpfw_pass_profile_image_upload_compression_algo').closest('p').removeClass('hide')                                    
            jQuery('#_tpfw_pass_profile_image_upload_max_size').closest('p').removeClass('hide')                                    
        }
        else
        {                                                                    
            jQuery('#_tpfw_pass_profile_image_upload_compression_algo').closest('p').addClass('hide')                                                                                
            jQuery('#_tpfw_pass_profile_image_upload_max_size').closest('p').addClass('hide')                                                                                
        }
    })

    // Same for the sales window: both ends of it are hidden until it is switched on.
    jQuery('#_tpfw_pass_sales_timespan_enable').on('change', function()
    {
        if(jQuery('#_tpfw_pass_sales_timespan_enable').is(':checked'))
        {
            jQuery('#_tpfw_pass_sales_timespan_start').closest('p').removeClass('hide')
            jQuery('#_tpfw_pass_sales_timespan_end').closest('p').removeClass('hide')
        }
        else
        {
            jQuery('#_tpfw_pass_sales_timespan_start').closest('p').addClass('hide')
            jQuery('#_tpfw_pass_sales_timespan_end').closest('p').addClass('hide')
        }
    })

    /**
     * Shows the Guest Pass QR tab only on a pass product that actually issues guest passes.
     *
     * @returns {void}
     */
    function tpfwToggleGuestpassQRTab()
    {
        if(jQuery('#product-type').val() != 'tpfw-pass' || (jQuery('#_tpfw_pass_guest_pass_enable').length >= 1 && !jQuery('#_tpfw_pass_guest_pass_enable').is(':checked')))
        {
            jQuery('.guestpass-settings-qr_tab').hide()
        }
        else
        {
            jQuery('.guestpass-settings-qr_tab').show()
        }
    }
    tpfwToggleGuestpassQRTab();

    // Re-check whenever the product type dropdown changes - this tab's own "show_if_tpfw-pass"
    // class only covers the product-type half of the rule, not "and guest pass is enabled", so
    // WooCommerce's own type-change handling isn't enough on its own; without this, switching the
    // dropdown away from Pass (without a full page reload) left the tab visible for every type.
    jQuery(document.body).on('woocommerce-product-type-change', tpfwToggleGuestpassQRTab);

    // Turning guest passes on or off takes the whole guest pass QR tab and its three settings
    // with it.
    jQuery('#_tpfw_pass_guest_pass_enable').on('change', function()
    {                            
        if(jQuery('#_tpfw_pass_guest_pass_enable').is(':checked'))
        {                
            jQuery('.guestpass-settings-qr_tab').show()
            jQuery('#_tpfw_pass_guest_pass_quantity').closest('p').removeClass('hide')
            jQuery('#_tpfw_pass_guest_pass_valid_duration').closest('p').removeClass('hide')                    
            jQuery('#_tpfw_guestpass_cooldown_sec').closest('p').removeClass('hide')
        }
        else
        {                
            jQuery('.guestpass-settings-qr_tab').hide();
            jQuery('#_tpfw_pass_guest_pass_quantity').closest('p').addClass('hide')
            jQuery('#_tpfw_pass_guest_pass_valid_duration').closest('p').addClass('hide')
            jQuery('#_tpfw_guestpass_cooldown_sec').closest('p').addClass('hide')
        }
    })

    // WooCommerce hides pricing for unknown product types, so it has to be forced back on -
    // both when the type dropdown changes and on initial load of an existing pass product.
    function tpfwShowPassPanels()
    {
        jQuery('.general_tab').show();
        jQuery('.pricing').show();
    }

    jQuery(document.body).on('woocommerce-product-type-change', function(event, type)
    {
        if(type == 'tpfw-pass')
        {
            tpfwShowPassPanels();
        }
    });

    if(jQuery('#product-type').val() == 'tpfw-pass')
    {
        tpfwShowPassPanels();
        jQuery('#inventory_product_data ._manage_stock_field').addClass('show_if_tpfw-pass').show();
    }
})