<?php if ( ! defined( 'ABSPATH' ) ) exit; // Exit if accessed directly ?>
<div class="wrap tpfw-dashboard">
    <div class="tpfw-dashboard-header">
        <h1><?php esc_html_e('Pass', 'tickets-passes-for-woocommerce'); ?></h1>
    </div>
    <div class="tpfw-dashboard-table">
        <?php
            $oPassTableDashboard->prepare_items();
            $oPassTableDashboard->display();
            $oPassTableDashboard->table_nav_bottom();
        ?>
    </div>
</div>
