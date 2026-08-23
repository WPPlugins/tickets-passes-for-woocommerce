<?php
if ( ! defined( 'ABSPATH' ) ) exit; // Exit if accessed directly
// This file is generated. Do not modify it manually.
return array(
	'event-calendar' => array(
		'$schema'     => 'https://schemas.wp.org/trunk/block.json',
		'apiVersion'  => 3,
		'name'        => 'tpfw/event-calendar',
		'version'     => '0.1.0',
		'title'       => 'Woocommerce - Event Calendar',
		'category'    => 'widgets',
		'icon'        => 'calendar',
		'description' => 'A Calendar that display the the days that is have one of the following product types: Ticket or Timeslots',
		'example'     => array(
			
		),
		'attributes' => array(
			'months' => array(
				'type' => 'number',
				'default' => '12',
				'min' => 0,
				'max' => 36
			)
		),
		'supports' => array(
			'html' => false,
			'align' => array(
				'wide',
				'full'
			),
			'spacing' => array(
				'padding' => true,
				'margin' => true
			)
		),
		'textdomain'   => 'tickets-passes-for-woocommerce',
		'editorScript' => 'file:./index.js',
		'editorStyle'  => 'file:./index.css',
		'style'        => 'file:./style-index.css',
		'render'       => 'file:./render.php',
		'viewScript'   => 'file:./view.js'
	)
);
