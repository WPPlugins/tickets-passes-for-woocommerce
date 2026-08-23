jQuery(document).ready(function()
{
	// Every date in the window that has something on sale, plus the product ids behind each
	// one - the calendar needs both up front so cells can be greyed out without a round trip.
	let sLoadFailed             = tpfwParamsEventCalendar.aTranslations.sLoadFailed;
	let aAvailableDatesKeys     = tpfwParamsEventCalendar.aAvailableDatesKeys;
	let aAvailableDatesProducts = tpfwParamsEventCalendar.aAvailableDatesProducts;

	if(jQuery('.event-calender').length >= 1)
	{
		new AirDatepicker('.event-calender', {
			dateFormat: tpfwParamsEventCalendar.sDateTimeFormatJS,
			inline    : true,
			locale: tpfwParamsEventCalendar.aLocale,
			timepicker: false,
			minDate   : [new Date()],
			onRenderCell({date, cellType})
			{
				let offset 			= date.getTimezoneOffset()*60000;
				let dateWithOffset 	= new Date(date.getTime() - offset);
				let dateString 		= dateWithOffset.toISOString().split('T')[0];
				if(!aAvailableDatesKeys.includes(dateString))
				{
					return {
						disabled: true,
						classes: 'disabled-class'
					}
				}

			},
			onSelect({date, formattedDate, datepicker})
			{
				let offset 			= date.getTimezoneOffset()*60000;
				let dateWithOffset 	= new Date(date.getTime() - offset);
				let dateString 		= dateWithOffset.toISOString().split('T')[0];
				// onRenderCell disables every date without products, but the datepicker's own
				// Today button ignores that, so an unlisted date can still arrive here - and
				// indexing a missing key threw a TypeError that killed the whole handler.
				if(!aAvailableDatesProducts[dateString] || aAvailableDatesProducts[dateString].length <= 0) return;

				var oThis         = jQuery(this);
				var oThisPanel    = jQuery(oThis).closest('.panel');
				var oThisCalendar = jQuery('.air-datepicker');

				var data = {
					action   : 'tpfw_get_calendar_block_products',
					aProducts: aAvailableDatesProducts[dateString],
					sDate    : dateString,
				}

				jQuery('.modal-product-content').html("");

				jQuery(oThisCalendar).css('pointer-events', 'none');
				jQuery(oThisCalendar).fadeTo('fast', 0.2);

				jQuery.ajax({
					url     : tpfwParamsEventCalendar.sAjaxUrl,
					data    : data,
					dataType: 'JSON',
					method  : 'POST',
				})
				.done(function(oResult)
				{
					if(oResult.success == true)
					{
						jQuery('.modal-product-content').html(oResult.data.sHTMLContent);
						jQuery('.modal-product-wrapper').css('display', 'flex').hide().fadeIn('fast');
					}
					else
					{
						alert(sLoadFailed);
					}
				})
				.fail(function()
				{
					// A visitor who clicks a highlighted date and gets nothing back has no way
					// to tell a broken request apart from a day with no events left.
					alert(sLoadFailed);
				})
				.always(function()
				{
					jQuery(oThisCalendar).css('pointer-events', 'auto');
					jQuery(oThisCalendar).fadeTo('450', 1);
				});

			},
		})
	}

	jQuery(document).on('click', '.modal-product-close', function ()
	{
		jQuery('.modal-product-wrapper').fadeOut('fast');
	});

	jQuery(document).on('click', function (event)
	{
		if (jQuery(event.target).is('.modal-product-wrapper'))
		{
			jQuery('.modal-product-wrapper').fadeOut('fast');
		}
	});
});
