/**
 * The per-person fields on a Pass product's single product page.
 */
jQuery(document).ready(function()
{
	if(jQuery('div.quantity > input.qty[name="quantity"]').length <= 1)
	{
		jQuery('div.quantity > input.qty[name="quantity"]').trigger('change')
		jQuery('div.quantity > input.qty[name="quantity"]').on('change', function()
		{
			let iQuantity       = jQuery(this).val();
			let iCurrentPersons = jQuery('.season-pass-person').length;
			let sPersonLabel    = jQuery('.season-passes').attr('data-person-label');
			if(iQuantity == 0)
			{
				jQuery('div.season-pass-person:nth-child(n+2)').remove();
				jQuery('div.season-pass-person input').val("");
				jQuery('div.season-pass-person .person-box').removeClass('invalid');
			}
			else if(iQuantity > iCurrentPersons)
			{
				for (let i = iCurrentPersons; i < iQuantity; i++)
				{
					elClone = jQuery('.season-pass-person:first').clone();
					jQuery(elClone).find('input').val("");
					jQuery(elClone).find('input').attr("checked", '');
					jQuery(elClone).find('input').prop("checked", '');
					jQuery(elClone).find('.email-box').hide();
					jQuery(elClone).find('.person-box').removeClass('invalid');
					jQuery(elClone).find('.season-pass-person-number').text(sPersonLabel + ' ' + (i+1));

					jQuery(elClone).find('input.season-pass-person-firstname').attr('name','persons['+(i+1)+'][firstname]')
					jQuery(elClone).find('input.season-pass-person-lastname').attr('name','persons['+(i+1)+'][lastname]')
					jQuery(elClone).find('input.season-pass-person-email').attr('name','persons['+(i+1)+'][email]')
					jQuery(elClone).find('input.season-pass-email-checkbox').attr('name','persons['+(i+1)+'][emailchecked]')
					jQuery('.season-passes').find('.value').append(elClone)
				}
			}
			else if(iQuantity < iCurrentPersons)
			{
				jQuery('div.season-pass-person:nth-child(n+'+(parseInt(iQuantity)+1)+')').remove();
				//pop
			}
		})
	}

	if(jQuery('.single_add_to_cart_button').length <= 1)
	{
		if(jQuery('.season-pass-person').length <= 1)
		{
			jQuery('.single_add_to_cart_button').on('click', function(e)
			{
				let bAbortClick = false;
				let elFirstInvalid = null;
				jQuery('.season-pass-person').each(function()
				{
					let elFirstname  = jQuery(this).find('.season-pass-person-firstname');
					let elLastname   = jQuery(this).find('.season-pass-person-lastname');
					let elEmail      = jQuery(this).find('.season-pass-person-email');
					elFirstname.closest('.person-box').removeClass('invalid');
					elLastname.closest('.person-box').removeClass('invalid');
					elEmail.closest('.person-box').removeClass('invalid');

					let firstname    = elFirstname.val();
					if(firstname == "" || firstname == undefined || firstname == null)
					{
						bAbortClick = true;
						elFirstname.closest('.person-box').addClass('invalid');
						elFirstInvalid = elFirstInvalid || elFirstname;
					}
					let lastname     = elLastname.val();
					if(lastname == "" || lastname == undefined || lastname == null)
					{
						bAbortClick = true;
						elLastname.closest('.person-box').addClass('invalid');
						elFirstInvalid = elFirstInvalid || elLastname;
					}
					let emailchecked = jQuery(this).find('.season-pass-email-checkbox').is(':checked')
					if(emailchecked)
					{
						let email        = elEmail.val();
						if(email == "" || email == undefined || email == null || !validateEmail(email))
						{
							bAbortClick = true;
							elEmail.closest('.person-box').addClass('invalid');
							elFirstInvalid = elFirstInvalid || elEmail;
						}
					}
				})
				if(bAbortClick)
				{
					e.preventDefault();
					if(elFirstInvalid)
					{
						jQuery('html, body').animate({ scrollTop: elFirstInvalid.offset().top - 120 }, 300);
						elFirstInvalid.trigger('focus');
					}
				}
			})

			jQuery(document).on('input', '.season-pass-person-firstname, .season-pass-person-lastname, .season-pass-person-email', function()
			{
				jQuery(this).closest('.person-box').removeClass('invalid');
			})
		}
	}

	jQuery(document).on('click', '.season-pass-email-checkbox', function()
	{
		if(jQuery(this).is(':checked'))
		{
			jQuery(this).closest('.season-pass-person').find('.email-box').show();
		}
		else
		{
			jQuery(this).closest('.season-pass-person').find('.email-box').hide();
		}
	})
});

/**
 * Rough "looks like an email" check for the guest-pass rows.
 *
 * Deliberately loose - it is only here to catch typing mistakes before the
 * form is submitted; the address is validated properly on the server.
 *
 * @param {string} email Address as typed.
 * @returns {boolean} True when it is plausibly an address.
 */
function validateEmail(email)
{
	var re = /\S+@\S+\.\S+/;
	return re.test(email);
}
