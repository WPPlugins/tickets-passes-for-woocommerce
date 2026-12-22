/**
 * The Passes tab in WooCommerce My Account.
 *
 * Three jobs: the guest pass modal, the pass PDF download, and the profile photo the holder
 * uploads onto their own pass. The photo is picked and previewed locally first and only sent when
 * Upload is pressed, because it cannot be changed once it has been submitted.
 *
 * ajaxurl is not defined on the front end the way it is in wp-admin, so it comes through
 * wp_localize_script() with the nonce and the translated strings.
 */
jQuery(document).ready(function()
{
    let translations    = tpfwParamsPassWcMyaccount.translations;
    let ajaxurl         = tpfwParamsPassWcMyaccount.ajaxurl;
    // The guest pass modal is built as an HTML string from the AJAX reply (QR URLs, guest nano
    // ids) and translated labels: each value is escaped here so a quote or angle bracket in it
    // stays text inside the attribute or element it lands in.
    let fnEscape        = (sValue) => String(sValue).replace(/[&<>"']/g, (sChar) => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[sChar]));

    // The Guest pass button that opened the modal, so focus can go back to it on close.
    let oGuestOpener = null;

    // Closing the modal also empties it, so the next pass's guest tabs are not briefly showing
    // the previous pass's while the new ones are fetched.
    function closeGuestModal()
    {
        jQuery('.tpfw-modal-guest-wrapper').fadeOut('fast');
        jQuery('.tpfw-modal-tabs-header').html('');
        jQuery('.tpfw-modal-tabs-content').html('');
        if(oGuestOpener)
        {
            jQuery(oGuestOpener).trigger('focus');
            oGuestOpener = null;
        }
    }

    jQuery('.tpfw-modal-guest-wrapper .tpfw-modal-guest-close').on('click', closeGuestModal);

    // Esc closes the modal, and Tab is kept inside it while it is open.
    jQuery(document).on('keydown', function(e)
    {
        if(!jQuery('.tpfw-modal-guest-wrapper').is(':visible'))
        {
            return;
        }
        if(e.key === 'Escape')
        {
            closeGuestModal();
            return;
        }
        if(e.key === 'Tab')
        {
            // Tabbable buttons only: the roving tabindex parks every inactive guest tab at -1.
            const aButtons = jQuery('.tpfw-modal-guest button').filter(function() { return this.tabIndex >= 0; });
            const oFirst   = aButtons.first()[0];
            const oLast    = aButtons.last()[0];
            if(e.shiftKey && (document.activeElement === oFirst || !jQuery(document.activeElement).closest('.tpfw-modal-guest').length))
            {
                e.preventDefault();
                oLast.focus();
            }
            else if(!e.shiftKey && (document.activeElement === oLast || !jQuery(document.activeElement).closest('.tpfw-modal-guest').length))
            {
                e.preventDefault();
                oFirst.focus();
            }
        }
    });

    // One tab per guest pass. Delegated, because the tabs are built after this runs.
    jQuery(document).on('click', '.tpfw-modal-tab', function()
    {
        const tab = jQuery(this).attr('data-tab');

        jQuery('.tpfw-modal-tab').removeClass('active').attr({'aria-selected': 'false', tabindex: '-1'});
        jQuery(this).addClass('active').attr({'aria-selected': 'true', tabindex: '0'});

        jQuery('.tpfw-modal-tab-content').hide();
        jQuery(`.tpfw-modal-tab-content[data-tab="${tab}"]`).fadeIn('fast');
    });

    // WAI-ARIA tabs: arrow keys, Home and End move between the guest tabs (roving tabindex).
    jQuery(document).on('keydown', '.tpfw-modal-tab', function(e)
    {
        const aTabs = jQuery('.tpfw-modal-tab');
        const i     = aTabs.index(this);
        const n     = aTabs.length;
        const iNext = { ArrowRight: i + 1, ArrowDown: i + 1, ArrowLeft: i - 1 + n, ArrowUp: i - 1 + n, Home: 0, End: n - 1 }[e.key];
        if(iNext === undefined) return;
        e.preventDefault();
        aTabs.eq(iNext % n).trigger('focus').trigger('click');
    });

    // Opens the guest pass modal for one pass. The guest QR codes are fetched on demand rather
    // than rendered with the page, so a holder with several passes is not made to wait for QR
    // images they may never look at.
    if (jQuery('.guesspass-btn').length >= 1)
    {
        // One fetch at a time: a second click (another pass, or Enter again) could fill the
        // modal with the wrong pass's codes, or trip the server's lock with a misleading alert.
        var bGuestFetching = false;
        jQuery(document).on('click', '.guesspass-btn', function ()
        {
            if (bGuestFetching) { return; }
            // No nano id means no pass to ask about - the button is decoration on a broken row.
            if (jQuery(this).closest('.pass-container').attr('data-attr-nanoid') == undefined ||
                jQuery(this).closest('.pass-container').attr('data-attr-nanoid') == "" ||
                jQuery(this).closest('.pass-container').attr('data-attr-nanoid') == false) 
            {
                return;
            }

            var oThis      = jQuery(this);

            var data = 
            {
                action        : 'tpfw_ajax_tpfw_get_myaccount_guestpass',
                security      : tpfwParamsPassWcMyaccount.aNonces.ajax_tpfw_get_myaccount_guestpass,
                parent_nano_id: jQuery(this).closest('.pass-container').attr('data-attr-nanoid'),
                row_id        : parseInt(jQuery(this).closest('.pass-container').attr('data-attr-rowid')),
            };

            bGuestFetching = true;
            jQuery(oThis).css('pointer-events', 'none');
            jQuery(oThis).fadeTo('fast', 0.2);

            jQuery.ajax({
                url: ajaxurl,
                data: data,
                dataType: 'JSON',
                method: 'POST',
            })
                .done(function (oResult) 
                {
                    if(oResult.success == true) 
                    {
                        oGuestOpener = oThis;
                        jQuery('.tpfw-modal-guest-wrapper').fadeIn('fast', function()
                        {
                            jQuery('.tpfw-modal-guest-close').trigger('focus');
                        });
                        if(oResult.data.aGuestPassURL)
                        {
                            let tabsHtml = '';
                            let contentHtml = '';

                            oResult.data.aGuestPassURL.forEach((url, index) =>
                            {
                                let isActive = index === 0 ? 'active' : '';
                                let sPassLabel = fnEscape(translations.sPassLabel.replace('%d', index + 1));
                                tabsHtml += `
                                    <button type="button" class="tpfw-modal-tab ${isActive}" data-tab="${index}" role="tab" id="tpfw-modal-tab-${index}" aria-controls="tpfw-modal-tab-panel-${index}" aria-selected="${index === 0 ? 'true' : 'false'}" tabindex="${index === 0 ? '0' : '-1'}">
                                        ${sPassLabel}
                                    </button>
                                `;
                                contentHtml += `
                                    <div class="tpfw-modal-tab-content ${isActive}" data-tab="${index}" role="tabpanel" id="tpfw-modal-tab-panel-${index}" aria-labelledby="tpfw-modal-tab-${index}" style="display: ${index === 0 ? 'block' : 'none'};">
                                        <div class="tpfw-modal-pass-card">
                                            <div class="tpfw-modal-pass-card-header">
                                                <span class="tpfw-modal-pass-card-kicker">${fnEscape(translations.sGuestPass)}</span>
                                                <span class="tpfw-modal-pass-card-name">${sPassLabel}</span>
                                            </div>
                                            <div class="tpfw-modal-pass-card-qr">
                                                <img class="tpfw-modal-guest-qrcode" src="${fnEscape(url)}" alt="${fnEscape(translations.sGuestPassQRAlt.replace('%d', index + 1))}">
                                            </div>
                                            <div class="tpfw-modal-pass-card-id">${fnEscape(translations.sGuestPassID)}: ${fnEscape(oResult.data.aGuestPassID[index])}</div>
                                            ${(oResult.data.aGuestPassStatus || [])[index] ? `<div class="tpfw-modal-pass-card-status">${fnEscape(oResult.data.aGuestPassStatus[index])}</div>` : ''}
                                        </div>
                                    </div>
                                `;
                            });

                            jQuery('.tpfw-modal-tabs-header').html(tabsHtml);
                            jQuery('.tpfw-modal-tabs-content').html(contentHtml);
                        }
                    }
                    else
                    {
                        alert(oResult.data.sMessage || translations.sFailedGuestFetch);
                    }
                })
                .fail(function () 
                {
                    alert(translations.sFailedGuestFetch);
                })
                .always(function () 
                {
                    bGuestFetching = false;
                    jQuery(oThis).css('pointer-events', 'auto');
                    jQuery(oThis).fadeTo('450', 1);
                });
        });
    }
    


    // Downloads the pass as a PDF. The server renders it and answers with a URL rather than the
    // file, so the request stays a normal JSON call and the errors can be reported like any other.
    jQuery('.download-pass-pdf-btn').on('click', function()
    {
        var oThis = jQuery(this);
        var data  = 
        {
            action   : 'tpfw_ajax_fetch_pass_pdf',
            security : tpfwParamsPassWcMyaccount.aNonces.ajax_fetch_pass_pdf,
            nano_id  : jQuery(this).closest('.pass-container').attr('data-attr-nanoid'),
            row_id   : jQuery(this).closest('.pass-container').attr('data-attr-rowid'),
        }
        
        jQuery(oThis).css('pointer-events', 'none');
        jQuery(oThis).fadeTo('fast', 0.2);
        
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
                const a         = document.createElement('a');
                a.style.display = 'none';
                a.href          = oResult.data.sDownloadURL;
                a.download      = oResult.data.sFilename;
                document.body.appendChild(a);
                a.click();
                // Every download left its anchor behind in the body until the next page load.
                a.remove();
            }
            else
            {
                alert(oResult.data.sMessage || translations.sDownloadFailed);
            }
        })
        .fail(function()
        {
            alert(translations.sDownloadFailed);
        })
        .always(function()
        {
            jQuery(oThis).css('pointer-events', 'auto');
            jQuery(oThis).fadeTo('450', 1);
        });
    })

    // Sends the previewed photo to the server. This is the point of no return - the pass keeps
    // whatever is uploaded here - hence the confirmation before anything is sent.
    jQuery(document).on('click', '.upload-btn', function()
    {
        if(confirm(translations.sImageGuidelines) == false)
        {
            return;
        }

        let oThis           = jQuery(this)
        let oThisWrapper    = jQuery(oThis).closest('.pass-container');
        let oFileInput      = jQuery(oThisWrapper).find('.fileinput-image').first()

        let nano_id    = jQuery(oThisWrapper).attr('data-attr-nanoid');
        let row_id     = jQuery(oThisWrapper).attr('data-attr-rowid');

        // Everything below returns without sending anything, so the pass container is only
        // dimmed and made click-proof further down, once the request is actually going out.
        // Dimming first meant that any one of these bailouts left the whole pass greyed out and
        // unclickable until the page was reloaded.
        if(!nano_id)
        {
            alert(translations.sMissedNanoID);
            return;
        }
        if(!row_id)
        {
            // This used to be a bare alert(), which pops up the word "undefined".
            alert(translations.sMissedRowID);
            return;
        }

        let aFiles = oFileInput.prop('files');

        if(aFiles.length > 1)
        {
            alert(translations.sOneFileMax);
            return;
        }

        if(aFiles.length < 1)
        {
            alert(translations.sMissingFile);
            return;
        }

        let oFile         = aFiles[0];
        let iFileSize     = oFile.size;
        let sFileType     = oFile.type;
        let aAllowedTypes = ['image/jpeg', 'image/jpg', 'image/png', 'image/webp'];
        // The product's own cap, printed on the input by the server from the same setting it
        // enforces (8 MB if the attribute is missing). Convenience only - the server re-checks the
        // size and the real mime type, since both come from the browser and a crafted request never runs this code.
        let iAllowedSize  = parseInt(oFileInput.attr('data-max-bytes'), 10) || 8 * 1024 * 1024;

        if(iFileSize > iAllowedSize)
        {
            alert(translations.sFilesizeError.replace('%d', Math.round(iAllowedSize / 1024 / 1024)));
            return;
        }

        if(aAllowedTypes.indexOf(sFileType) == -1)
        {
            alert(translations.sFileTypeError);
            return;
        }

        jQuery(oThis).css('pointer-events', 'none');
        jQuery(oThis).fadeTo('450', 0.5);
        jQuery(oThisWrapper).css('pointer-events', 'none');
        jQuery(oThisWrapper).fadeTo('fast', 0.2);

        // FormData rather than a serialised object, so the file goes up as a real multipart
        // upload - hence processData/contentType being switched off below.
        let formData = new FormData();
        formData.append('action',           'tpfw_ajax_tpfw_profile_image_upload');
        formData.append('security',         tpfwParamsPassWcMyaccount.aNonces.ajax_tpfw_profile_image_upload);
        formData.append('profile_image',    oFile);
        formData.append('nano_id',          nano_id);            
        formData.append('row_id',           row_id);

        jQuery.ajax({
            url        : ajaxurl,
            data       : formData,
            dataType   : 'JSON',
            method     : 'POST',
            processData: false,
            contentType: false,
        })
        .done(function(oResult)
        {
            if(oResult.success == true)
            {
                // The photo is now fixed, so the pick/clear/upload controls go away. These were
                // looking for .select-button/.remove-button/.upload-button, which nothing in the
                // template is called - the buttons are .select-btn/.remove-btn/.upload-btn, as
                // every other handler in this file already assumes - so they never hid and the
                // holder was left free to try uploading over a photo the server would refuse.
                jQuery(oThisWrapper).find('.select-btn').hide();
                jQuery(oThisWrapper).find('.remove-btn').hide();
                jQuery(oThisWrapper).find('.upload-btn').hide();

                // Focused, not only shown: the button that had the focus has just gone.
                jQuery('<p class="tpfw-pass-card-note" tabindex="-1"></p>').text(oResult.data.sMessage)
                    .insertBefore(jQuery(oThisWrapper).find('.tpfw-pass-card-actions')).trigger('focus');
            }
            else
            {
                alert(oResult.data.sMessage || translations.sUploadFailed);
            }
        })
        .fail(function()
        {
            alert(translations.sUploadFailed);
        })
        .always(function()
        {
            jQuery(oThis).css('pointer-events', 'auto');
            jQuery(oThisWrapper).css('pointer-events', 'auto');
            // Not fadeTo(): it shows a hidden element again, which brought Save Photo back after a saved photo.
            jQuery(oThis).stop(true).css('opacity', 1);
            jQuery(oThisWrapper).fadeTo('450', 1);
        });
    });

    // Opens the file picker. The real <input type="file"> is hidden so the page can style a
    // button instead of the browser's default control.
    jQuery(document).on('click', '.select-btn', function()
    {
        let oFileInput = jQuery(this).closest('.pass-container').find('.fileinput-image').first()
        if(!oFileInput.length)
        {
            alert(translations.sMissingFileInput);
            return;
        }
        oFileInput.trigger('click');        
    });

    // Previews the picked file locally with a FileReader - nothing is sent until Upload is
    // pressed - and swaps Select for Remove/Upload now that there is something to act on.
    jQuery(document).on('change', '.fileinput-image', function()
    {
        let oThis           = jQuery(this);
        let oThisWrapper    = jQuery(oThis).closest('.pass-container');
        let oFileInput      = jQuery(oThisWrapper).find('.fileinput-image').first()
        let oImageContainer = jQuery(oThisWrapper).find('.pass-image').find('img').first()                
        let aFiles          = oFileInput.prop('files');
        if (aFiles && aFiles[0]) 
        {                                
            var reader = new FileReader();
            reader.onload = function (e) 
            {                                      
                jQuery(oImageContainer).attr('src', e.target.result);
                    jQuery(oThisWrapper).find('.select-btn').hide()
                    jQuery(oThisWrapper).find('.remove-btn').show()
                    jQuery(oThisWrapper).find('.upload-btn').show()
            };

            reader.readAsDataURL(aFiles[0]);
        }
    });

    // Discards the local preview and puts the placeholder avatar back. This only undoes the
    // pick - an already uploaded photo cannot be removed from here.
    jQuery(document).on('click', '.remove-btn', function()
    {
        let oThis           = jQuery(this)
        let oThisWrapper    = jQuery(oThis).closest('.pass-container');
        let oFileInput      = jQuery(oThisWrapper).find('.fileinput-image').first();
        let oImageContainer = jQuery(oThisWrapper).find('.pass-image').find('img').first();
        jQuery(oImageContainer).attr('src', tpfwParamsPassWcMyaccount.sAvatarPlaceholder);
        jQuery(oThisWrapper).find('.select-btn').show();
        jQuery(oThisWrapper).find('.remove-btn').hide();
        jQuery(oThisWrapper).find('.upload-btn').hide();
        jQuery(oFileInput).val("");
    });            
});