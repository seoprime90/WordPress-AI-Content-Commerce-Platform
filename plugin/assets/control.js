/* AI Control screen: models and prices, policy, budget and a test request. Uses only aiw/v1 routes. */
( function ( wp ) {
	const { createElement: h, createRoot, Fragment, useCallback, useEffect, useState } = wp.element;
	const { Button, CheckboxControl, Notice, SelectControl, Spinner, TabPanel, TextareaControl, TextControl } = wp.components;
	const { __, sprintf } = wp.i18n;

	const api = ( path, method, data ) => wp.apiFetch( { path: '/aiw/v1' + path, method: method || 'GET', data } );
	const modern = { __next40pxDefaultSize: true, __nextHasNoMarginBottom: true };
	const key = ( model ) => model ? [ model.adapter, model.provider, model.model ].join( '\n' ) : '';

	// Money is stored in millionths of a dollar. Persian and Arabic digits are accepted.
	const latin = ( text ) => String( text ).trim()
		.replace( /[۰-۹]/g, ( digit ) => digit.charCodeAt( 0 ) - 0x6f0 )
		.replace( /[٠-٩]/g, ( digit ) => digit.charCodeAt( 0 ) - 0x660 )
		.replace( /٫/g, '.' );
	const toMicros = ( text ) => /^\d+(\.\d{1,6})?$/.test( latin( text ) ) ? Math.round( Number( latin( text ) ) * 1e6 ) : null;
	const toDollars = ( micros ) => null === micros || undefined === micros ? '' : String( micros / 1e6 );
	const toCount = ( text ) => /^\d+$/.test( latin( text ) ) ? Number( latin( text ) ) : null;

	const invalid = () => Promise.reject( { message: __( 'Enter amounts as numbers, for example 2.5.', 'aiw-platform' ) } );

	// The controls drop their own bottom margin, so stacked fields need one from us.
	const field = ( control ) => h( 'div', { style: { marginBlock: '1rem' } }, control );
	const amount = ( label, value, onChange, help ) =>
		field( h( TextControl, { ...modern, label, value, onChange, help, dir: 'ltr', inputMode: 'decimal', autoComplete: 'off' } ) );

	function Message( { notice } ) {
		return notice ? h( Notice, { status: notice.status, isDismissible: false }, notice.text ) : null;
	}

	// Loads what a tab needs; save() runs a change, reports it and loads again.
	function useData( paths ) {
		const [ data, setData ] = useState( null );
		const [ notice, setNotice ] = useState( null );
		const [ busy, setBusy ] = useState( false );
		const [ round, setRound ] = useState( 0 );
		const fail = ( error ) => setNotice( { status: 'error', text: error.message } );

		useEffect( () => {
			setData( null );
			Promise.all( paths.map( ( path ) => api( path ) ) ).then( setData, fail );
		}, [ round ] );

		const reload = useCallback( () => setRound( ( n ) => n + 1 ), [] );
		const save = ( change, done ) => {
			setBusy( true );
			setNotice( null );
			change().then(
				() => {
					setNotice( { status: 'success', text: done } );
					reload();
				},
				fail
			).finally( () => setBusy( false ) );
		};

		return { data, notice, busy, save, reload };
	}

	// The frame of a tab: its notice, a spinner until loaded, and a way to reload after a refusal.
	function frame( state, render ) {
		return h(
			'div',
			{ style: { maxInlineSize: '60rem', paddingBlockStart: '1rem' } },
			h( Message, { notice: state.notice } ),
			state.notice && 'error' === state.notice.status && h( Button, { variant: 'link', onClick: state.reload }, __( 'Load again', 'aiw-platform' ) ),
			state.data ? render( ...state.data ) : ( ! state.notice && h( Spinner ) )
		);
	}

	const submit = ( state, label, onClick ) =>
		h( 'p', null, h( Button, { variant: 'primary', isBusy: state.busy, disabled: state.busy, onClick }, label ) );

	function Prices() {
		const state = useData( [ '/ai/models', '/ai/prices' ] );
		const [ rows, setRows ] = useState( {} );

		useEffect( () => {
			if ( state.data ) {
				const stored = Object.fromEntries( state.data[ 1 ].prices.map( ( price ) => [ key( price ), price ] ) );
				setRows(
					Object.fromEntries(
						state.data[ 0 ].map( ( model ) => {
							const price = stored[ key( model ) ];
							return [ key( model ), { input: toDollars( price?.input ), output: toDollars( price?.output ), date: price?.date || '' } ];
						} )
					)
				);
			}
		}, [ state.data ] );

		return frame( state, ( models, stored ) => {
			if ( ! models.length ) {
				return h( 'p', null, __( 'No models are available. Connect a provider under Settings, Connectors, then load this page again.', 'aiw-platform' ) );
			}

			const set = ( model, field, value ) => setRows( { ...rows, [ key( model ) ]: { ...rows[ key( model ) ], [ field ]: value } } );
			const today = new Date().toISOString().slice( 0, 10 );

			const change = () => {
				const offered = new Set( models.map( key ) );
				// Prices of other models of the same providers are not on screen and must survive.
				const prices = stored.prices.filter( ( price ) => ! offered.has( key( price ) ) );

				for ( const model of models ) {
					const row = rows[ key( model ) ];

					if ( '' === row.input.trim() && '' === row.output.trim() ) {
						continue;
					}

					const input = toMicros( row.input );
					const output = toMicros( row.output );

					if ( null === input || null === output ) {
						return invalid();
					}

					prices.push( { adapter: model.adapter, provider: model.provider, model: model.model, input, output, date: latin( row.date ) || today } );
				}

				return api( '/ai/prices', 'PUT', { version: stored.version, prices } );
			};

			return h(
				Fragment,
				null,
				h( 'p', null, __( 'Prices are in US dollars per million tokens. A model without a price is refused while a budget is set, unless you allow unknown prices.', 'aiw-platform' ) ),
				h(
					'table',
					{ className: 'widefat striped' },
					h(
						'thead',
						null,
						h( 'tr', null, [ __( 'Model', 'aiw-platform' ), __( 'Input price', 'aiw-platform' ), __( 'Output price', 'aiw-platform' ), __( 'Price date', 'aiw-platform' ) ].map( ( title ) => h( 'th', { key: title, scope: 'col' }, title ) ) )
					),
					h(
						'tbody',
						null,
						models.map( ( model ) => {
							const row = rows[ key( model ) ] || { input: '', output: '', date: '' };
							const cell = ( field, label, props ) =>
								h( 'td', null, h( TextControl, { ...modern, ...props, label, hideLabelFromVision: true, value: row[ field ], onChange: ( value ) => set( model, field, value ), dir: 'ltr', autoComplete: 'off' } ) );

							return h(
								'tr',
								{ key: key( model ) },
								h( 'td', { dir: 'ltr' }, h( 'strong', null, model.model ), h( 'div', null, model.provider ) ),
								/* translators: %s: model name. */
								cell( 'input', sprintf( __( 'Input price of %s', 'aiw-platform' ), model.model ), { inputMode: 'decimal' } ),
								/* translators: %s: model name. */
								cell( 'output', sprintf( __( 'Output price of %s', 'aiw-platform' ), model.model ), { inputMode: 'decimal' } ),
								/* translators: %s: model name. */
								cell( 'date', sprintf( __( 'Price date of %s', 'aiw-platform' ), model.model ), { placeholder: today } )
							);
						} )
					)
				),
				submit( state, __( 'Save prices', 'aiw-platform' ), () => state.save( change, __( 'Prices saved.', 'aiw-platform' ) ) )
			);
		} );
	}

	function Policy() {
		const state = useData( [ '/ai/policy', '/ai/models', '/ai/tasks' ] );
		const [ form, setForm ] = useState( null );

		useEffect( () => {
			if ( state.data ) {
				const [ policy, , tasks ] = state.data;
				const pair = ( level ) => ( { primary: key( level?.models?.[ 0 ] ), fallback: key( level?.models?.[ 1 ] ) } );

				setForm( {
					global: { ...pair( policy.global ), max: toDollars( policy.global?.max_cost_micros ) },
					tasks: Object.fromEntries( tasks.map( ( task ) => [ task.id, pair( policy.tasks?.[ task.id ] ) ] ) ),
				} );
			}
		}, [ state.data ] );

		return frame( state, ( policy, models, tasks ) => {
			if ( ! form ) {
				return h( Spinner );
			}

			const byKey = Object.fromEntries( models.map( ( model ) => [ key( model ), model ] ) );
			const reference = ( value ) => {
				const [ adapter, provider, model ] = value.split( '\n' );
				return { adapter, provider, model };
			};

			// A stored model that is not offered now stays selectable, so saving does not drop it.
			const options = ( current, empty ) => [
				{ label: empty, value: '' },
				...models.map( ( model ) => ( { label: model.provider + ' / ' + model.model, value: key( model ) } ) ),
				...( current && ! byKey[ current ] ? [ { label: current.split( '\n' ).slice( 1 ).join( ' / ' ), value: current } ] : [] ),
			];

			const level = ( chosen, stored, max ) => {
				const list = [ chosen.primary, chosen.fallback ].filter( Boolean ).map( reference );
				const next = { models: [ ...list, ...( stored?.models || [] ).slice( 2 ) ] };
				const limit = undefined === max ? stored?.max_cost_micros : max;

				if ( null !== limit && undefined !== limit ) {
					next.max_cost_micros = limit;
				}

				return next;
			};

			const change = () => {
				const max = '' === form.global.max.trim() ? null : toMicros( form.global.max );

				if ( '' !== form.global.max.trim() && null === max ) {
					return invalid();
				}

				const body = { version: policy.version };
				const overrides = { ...( policy.tasks || {} ) };

				for ( const task of tasks ) {
					if ( form.tasks[ task.id ].primary ) {
						overrides[ task.id ] = level( form.tasks[ task.id ], policy.tasks?.[ task.id ] );
					} else {
						delete overrides[ task.id ];
					}
				}

				if ( form.global.primary ) {
					body.global = level( form.global, policy.global, max );
				}

				if ( policy.studios ) {
					body.studios = policy.studios;
				}

				if ( Object.keys( overrides ).length ) {
					body.tasks = overrides;
				}

				return api( '/ai/policy', 'PUT', body );
			};

			const selects = ( chosen, onChange, empty, name ) =>
				h(
					'div',
					{ style: { display: 'flex', gap: '1rem', flexWrap: 'wrap', marginBlockEnd: '1rem' } },
					h( SelectControl, {
						...modern,
						/* translators: %s: task id, or "all tasks". */
						label: sprintf( __( 'Model for %s', 'aiw-platform' ), name ),
						value: chosen.primary,
						options: options( chosen.primary, empty ),
						onChange: ( primary ) => onChange( { ...chosen, primary } ),
					} ),
					h( SelectControl, {
						...modern,
						/* translators: %s: task id, or "all tasks". */
						label: sprintf( __( 'Fallback for %s', 'aiw-platform' ), name ),
						value: chosen.fallback,
						options: options( chosen.fallback, __( 'No fallback', 'aiw-platform' ) ),
						onChange: ( fallback ) => onChange( { ...chosen, fallback } ),
					} )
				);

			return h(
				Fragment,
				null,
				h( 'h2', null, __( 'All tasks', 'aiw-platform' ) ),
				selects( form.global, ( global ) => setForm( { ...form, global } ), __( 'No model', 'aiw-platform' ), __( 'all tasks', 'aiw-platform' ) ),
				amount( __( 'Highest cost of one request (US dollars)', 'aiw-platform' ), form.global.max, ( max ) => setForm( { ...form, global: { ...form.global, max } } ), __( 'Leave empty for no limit per request.', 'aiw-platform' ) ),
				h( 'h2', null, __( 'Overrides by task', 'aiw-platform' ) ),
				tasks.map( ( task ) =>
					h( Fragment, { key: task.id }, selects( form.tasks[ task.id ], ( chosen ) => setForm( { ...form, tasks: { ...form.tasks, [ task.id ]: chosen } } ), __( 'Same as all tasks', 'aiw-platform' ), task.id ) )
				),
				submit( state, __( 'Save policy', 'aiw-platform' ), () => state.save( change, __( 'Policy saved.', 'aiw-platform' ) ) )
			);
		} );
	}

	function Budget() {
		const state = useData( [ '/ai/budgets' ] );
		const [ form, setForm ] = useState( null );

		useEffect( () => {
			if ( state.data ) {
				const budget = state.data[ 0 ];
				setForm( {
					site: toDollars( budget.site_monthly_micros ),
					daily: toDollars( budget.user_daily_micros ),
					rate: null === budget.user_requests_per_minute ? '' : String( budget.user_requests_per_minute ),
					unknown: budget.allow_unknown_price,
				} );
			}
		}, [ state.data ] );

		return frame( state, ( budget ) => {
			if ( ! form ) {
				return h( Spinner );
			}

			const set = ( field ) => ( value ) => setForm( { ...form, [ field ]: value } );
			const change = () => {
				const site = toMicros( form.site );
				const daily = '' === form.daily.trim() ? null : toMicros( form.daily );
				const rate = '' === form.rate.trim() ? null : toCount( form.rate );

				if ( null === site || ( '' !== form.daily.trim() && null === daily ) || ( '' !== form.rate.trim() && null === rate ) ) {
					return invalid();
				}

				return api( '/ai/budgets', 'PUT', {
					version: budget.version,
					site_monthly_micros: site,
					user_daily_micros: daily,
					user_requests_per_minute: rate,
					allow_unknown_price: form.unknown,
				} );
			};

			return h(
				Fragment,
				null,
				! budget.configured && h( Notice, { status: 'warning', isDismissible: false }, __( 'No monthly budget is saved, so paid requests are refused.', 'aiw-platform' ) ),
				h(
					'p',
					null,
					/* translators: 1: month, 2: amount spent, 3: amount reserved. */
					sprintf( __( 'In %1$s: %2$s US dollars spent, %3$s reserved by requests in progress.', 'aiw-platform' ), budget.current.period, toDollars( budget.current.spent_micros ), toDollars( budget.current.reserved_micros ) )
				),
				amount( __( 'Monthly budget for the site (US dollars)', 'aiw-platform' ), form.site, set( 'site' ) ),
				amount( __( 'Daily budget for each user (US dollars)', 'aiw-platform' ), form.daily, set( 'daily' ), __( 'Leave empty for no daily limit.', 'aiw-platform' ) ),
				amount( __( 'Requests per minute for each user', 'aiw-platform' ), form.rate, set( 'rate' ), __( 'Leave empty for no rate limit.', 'aiw-platform' ) ),
				field(
					h( CheckboxControl, {
						__nextHasNoMarginBottom: true,
						label: __( 'Allow models whose price is unknown. Their cost cannot be counted against the budget.', 'aiw-platform' ),
						checked: form.unknown,
						onChange: set( 'unknown' ),
					} )
				),
				submit( state, __( 'Save budget', 'aiw-platform' ), () => state.save( change, __( 'Budget saved.', 'aiw-platform' ) ) )
			);
		} );
	}

	function Test() {
		const state = useData( [ '/ai/disclosure' ] );
		const [ input, setInput ] = useState( '' );
		const [ answer, setAnswer ] = useState( null );
		const [ notice, setNotice ] = useState( null );
		const [ busy, setBusy ] = useState( false );

		const send = () => {
			setBusy( true );
			setAnswer( null );
			setNotice( null );
			api( '/ai/test-requests', 'POST', { input, idempotency_key: String( Date.now() ) + Math.random() } )
				.then( setAnswer, ( error ) => setNotice( { status: 'error', text: error.data?.detail ? error.message + ' ' + error.data.detail : error.message } ) )
				.finally( () => setBusy( false ) );
		};

		return frame( state, ( disclosure ) =>
			h(
				Fragment,
				null,
				h( 'p', null, __( 'A test request is a real request: it is sent to the provider in the policy and may cost money.', 'aiw-platform' ) ),
				disclosure.warnings.map( ( warning ) =>
					h(
						Notice,
						{ key: warning.adapter + warning.provider, status: 'warning', isDismissible: false },
						h( 'p', null, h( 'strong', { dir: 'ltr' }, warning.provider ), ': ', warning.text ),
						! warning.acknowledged &&
							h(
								Button,
								{
									variant: 'secondary',
									disabled: state.busy,
									onClick: () =>
										state.save(
											() => api( '/ai/disclosure/acknowledge', 'POST', { adapter: warning.adapter, provider: warning.provider, revision: warning.revision } ),
											__( 'Warning accepted.', 'aiw-platform' )
										),
								},
								__( 'I understand', 'aiw-platform' )
							)
					)
				),
				field( h( TextareaControl, { __nextHasNoMarginBottom: true, label: __( 'Text to send', 'aiw-platform' ), value: input, onChange: setInput, maxLength: 2000, dir: 'auto' } ) ),
				h( 'p', null, h( Button, { variant: 'primary', isBusy: busy, disabled: busy || ! input.trim() || ! disclosure.acknowledged, onClick: send }, __( 'Send test request', 'aiw-platform' ) ) ),
				h( Message, { notice } ),
				answer &&
					h(
						'div',
						{ className: 'card', 'aria-live': 'polite' },
						h( 'p', { dir: 'auto', style: { whiteSpace: 'pre-wrap' } }, answer.output ),
						h(
							'p',
							null,
							/* translators: 1: model name, 2: cost in US dollars. */
							sprintf( __( 'Answered by %1$s. Cost: %2$s US dollars.', 'aiw-platform' ), answer.model, null === answer.cost_micros ? __( 'unknown', 'aiw-platform' ) : toDollars( answer.cost_micros ) )
						)
					)
			)
		);
	}

	const tabs = [
		{ name: 'prices', title: __( 'Models and prices', 'aiw-platform' ), view: Prices },
		{ name: 'policy', title: __( 'Policy', 'aiw-platform' ), view: Policy },
		{ name: 'budget', title: __( 'Budget', 'aiw-platform' ), view: Budget },
		{ name: 'test', title: __( 'Test request', 'aiw-platform' ), view: Test },
	];

	const target = document.getElementById( 'aiw-screen-control' );

	if ( target ) {
		createRoot( target ).render( h( TabPanel, { tabs }, ( tab ) => h( tab.view, { key: tab.name } ) ) );
	}
} )( window.wp );
