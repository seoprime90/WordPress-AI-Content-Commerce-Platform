/* Overview screen: whether each module is running. */
( function ( wp ) {
	const { createElement: h, createRoot, useEffect, useState } = wp.element;
	const { Notice, Spinner } = wp.components;
	const { __ } = wp.i18n;

	const states = {
		active: __( 'Active', 'aiw-platform' ),
		disabled: __( 'Disabled', 'aiw-platform' ),
		unavailable: __( 'Unavailable', 'aiw-platform' ),
		failed: __( 'Failed', 'aiw-platform' ),
	};

	function Overview() {
		const [ status, setStatus ] = useState( null );
		const [ failed, setFailed ] = useState( false );

		useEffect( () => {
			wp.apiFetch( { path: '/aiw/v1/status' } ).then( setStatus, () => setFailed( true ) );
		}, [] );

		if ( failed ) {
			return h( Notice, { status: 'error', isDismissible: false }, __( 'The platform status could not be loaded.', 'aiw-platform' ) );
		}

		if ( ! status ) {
			return h( Spinner );
		}

		if ( ! status.modules.length ) {
			return h( 'p', null, __( 'No modules are installed.', 'aiw-platform' ) );
		}

		return h(
			'table',
			{ className: 'widefat striped' },
			h( 'thead', null, h( 'tr', null, h( 'th', { scope: 'col' }, __( 'Module', 'aiw-platform' ) ), h( 'th', { scope: 'col' }, __( 'State', 'aiw-platform' ) ) ) ),
			h(
				'tbody',
				null,
				status.modules.map( ( module ) =>
					h(
						'tr',
						{ key: module.id },
						h( 'td', { dir: 'auto' }, module.id ),
						h( 'td', null, states[ module.state ] || module.state, module.reason ? h( 'p', { dir: 'auto' }, module.reason ) : null )
					)
				)
			)
		);
	}

	const target = document.getElementById( 'aiw-screen-overview' );

	if ( target ) {
		createRoot( target ).render( h( Overview ) );
	}
} )( window.wp );
