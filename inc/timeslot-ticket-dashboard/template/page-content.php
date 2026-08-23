<?php if ( ! defined( 'ABSPATH' ) ) exit; // Exit if accessed directly ?>
<div class="wrap tpfw-dashboard">
    <div class="tpfw-dashboard-header">
        <h1><?php esc_html_e('Timeslot Tickets', 'tickets-passes-for-woocommerce'); ?></h1>
    </div>
    <div class="tpfw-dashboard-table">
        <?php
            $oTimeslotTicketsTableDashboard->prepare_items();
            $oTimeslotTicketsTableDashboard->display();
            $oTimeslotTicketsTableDashboard->table_nav_bottom();
        ?>
    </div>
</div>