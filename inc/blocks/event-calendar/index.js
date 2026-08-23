( function( wp ) {
	const { registerBlockType } = wp.blocks;
	const { __ } = wp.i18n;
	const { InspectorControls, useBlockProps } = wp.blockEditor;
	const { Panel, PanelBody, PanelRow, RangeControl } = wp.components;
	const { jsx, jsxs } = window.ReactJSXRuntime;

	registerBlockType( 'tpfw/event-calendar', {
		edit: function( { attributes, setAttributes } ) {
			return jsxs( 'p', {
				...useBlockProps(),
				children: [
					jsx( InspectorControls, {
						children: jsx( Panel, {
							children: jsx( PanelBody, {
								title: __( 'Settings', 'tpfw' ),
								children: jsx( PanelRow, {
									children: jsx( RangeControl, {
										__nextHasNoMarginBottom: true,
										__next40pxDefaultSize: true,
										label: __( 'Months', 'tpfw' ),
										value: attributes.months,
										onChange: ( months ) => setAttributes( { months } ),
										min: 1,
										max: 36,
									} ),
								} ),
							} ),
						} ),
					} ),
					__( 'Your Event Calendar will be shown here!', 'tpfw' ),
				],
			} );
		},
	} );
} )( window.wp );
