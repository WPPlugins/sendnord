/* Sendnord form block (no build step: plain wp.* globals). */
( function ( wp ) {
	const { registerBlockType } = wp.blocks;
	const { createElement: el, useEffect, useState } = wp.element;
	const { useBlockProps, InspectorControls } = wp.blockEditor;
	const { PanelBody, SelectControl, Placeholder, Spinner } = wp.components;
	const ServerSideRender = wp.serverSideRender;
	const { __ } = wp.i18n;

	registerBlockType( 'sendnord/form', {
		edit( { attributes, setAttributes } ) {
			const [ forms, setForms ] = useState( null );
			useEffect( () => {
				wp.apiFetch( { path: '/sendnord/v1/forms' } ).then( setForms ).catch( () => setForms( [] ) );
			}, [] );
			const options = [ { label: __( 'Choose a form', 'sendnord' ), value: '' } ].concat(
				( forms || [] ).map( ( f ) => ( { label: f.name, value: f.public_id } ) )
			);
			const picker = el( SelectControl, {
				label: __( 'Sendnord form', 'sendnord' ),
				value: attributes.formId,
				options,
				onChange: ( formId ) => setAttributes( { formId } ),
			} );
			return el(
				'div',
				useBlockProps(),
				el( InspectorControls, null, el( PanelBody, { title: __( 'Form', 'sendnord' ) }, picker ) ),
				! attributes.formId
					? el(
							Placeholder,
							{ icon: 'email', label: __( 'Sendnord form', 'sendnord' ) },
							forms === null ? el( Spinner ) : forms.length ? picker : __( 'No active forms. Create one in Sendnord under Forms, or connect Sendnord on the Sendnord admin page.', 'sendnord' )
					  )
					: el( ServerSideRender, { block: 'sendnord/form', attributes } )
			);
		},
		save: () => null,
	} );
} )( window.wp );
