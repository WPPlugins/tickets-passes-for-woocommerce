/**
 * Timeslot picking on the single product page.
 *
 * Add to cart stays disabled until a slot is chosen - the server rejects a timeslot product
 * added without one, so this keeps the customer from finding that out at the cart. Selecting
 * a slot fills the hidden inputs the add-to-cart handler reads and caps the quantity field at
 * that slot's remaining places. Sold-out slots are inert.
 */
jQuery(document).ready(function()
{
    jQuery(".single-product-timeslot").on("click", function()
    {
        if(jQuery(this).hasClass("tpfw-timeslot-option--soldout")) return;

        jQuery(".single-product-timeslot").removeClass("selected");

        jQuery(this).addClass("selected");

        const selectedTime    = jQuery(this).attr("data-start-time");
        const selectedEndTime = jQuery(this).attr("data-end-time");
        const selectedDate    = jQuery(this).attr("data-date");
        const selectedEndDate = jQuery(this).attr("data-end-date");
        const selectedID      = jQuery(this).attr("data-timeslot-id");
        const selectedQty     = jQuery(this).attr("data-timeslot-qty");

        jQuery(".input-single-product-timeslot-id").val(selectedID);
        jQuery(".input-single-product-timeslot-start").val(selectedDate + " " + selectedTime);
        jQuery(".input-single-product-timeslot-end").val(selectedEndDate + " " + selectedEndTime);

        jQuery('.quantity > input[name="quantity"]').attr('min', 1)
        jQuery('.quantity > input[name="quantity"]').attr('max', selectedQty)
        jQuery('.quantity > input[name="quantity"]').val(1);

        jQuery(".single_add_to_cart_button").css("pointer-events", "auto").fadeTo("fast", 1);
        jQuery('.quantity > input[name="quantity"]').css("pointer-events", "auto").fadeTo("fast", 1);
    });
    // Only dim the controls when the date picker is actually on the page: without a picker
    // there are no slots to choose, and disabling add to cart would leave no way to buy.
    if(jQuery('#timeslot-date-picker').length >= 1)
    {
        jQuery(".single_add_to_cart_button").css("pointer-events", "none").fadeTo("fast", 0.2);
        jQuery('.quantity > input[name="quantity"]').css("pointer-events", "none").fadeTo("fast", 0.2);
        jQuery('.quantity > input[name="quantity"]').val(0);
        jQuery('.quantity > input[name="quantity"]').attr('max', 0)
        jQuery('.quantity > input[name="quantity"]').attr('min', 0)
    }
});