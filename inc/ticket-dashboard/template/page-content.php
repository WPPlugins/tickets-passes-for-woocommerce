<?php if ( ! defined( 'ABSPATH' ) ) exit; // Exit if accessed directly ?>
<div class="wrap tpfw-dashboard">
    <div class="tpfw-dashboard-header">
        <h1><?php esc_html_e('Tickets', 'tickets-passes-for-woocommerce'); ?></h1>
    </div>
    <div class="tpfw-dashboard-table">
        <?php
            $oTicketsTableDashboard->prepare_items();
            $oTicketsTableDashboard->display();
            $oTicketsTableDashboard->table_nav_bottom();
        ?>
    </div>
</div>
