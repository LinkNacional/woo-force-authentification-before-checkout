/**
 * This plugin's part of the editor of a page holding the
 * "LKN Forms - Login and Register" block.
 *
 * The block is a plain login/register block and knows nothing about codes, so the
 * code controls come from here. They are two different things, and each one is
 * filled into a slot the block declares:
 *
 *  - the page's own settings (code rules, e-mail branding), in
 *    `lknform-otp-panel`, right below the block's Layout panel. They are stored in
 *    the block (`otp` attribute), with the page, so two login pages keep their
 *    own — the store-wide settings are the default for this plugin's own screens;
 *  - which page is the WooCommerce login page, in `lknform-store-login-page`,
 *    right under the block's "Show" field. It is one choice for the whole store
 *    (a single option), so turning it on in a page turns it off everywhere else;
 *  - a button that fills the block's "Redirect after login" with the store's
 *    "My account" address, in `lknform-redirect-after`. Typing that URL by hand
 *    is a good way to get a typo'd address that sends customers nowhere, and the
 *    block cannot suggest it itself: "My account" is a WooCommerce page.
 *
 * The screens themselves are drawn by this plugin on the front end (see
 * `WcForceAuthBlockOtp`), which reads the block's attribute: no OTP markup ever
 * comes from the block, so turning the code off gives the password form back with
 * nothing to clean up.
 *
 * @package WcForceAuth
 */
( function ( wp ) {
	'use strict';

	if ( ! wp || ! wp.plugins || ! wp.element || ! wp.components || ! wp.data ) {
		return;
	}

	var el = wp.element.createElement;
	var Fragment = wp.element.Fragment;
	var useState = wp.element.useState;
	var useRef = wp.element.useRef;
	var useSelect = wp.data.useSelect;
	var components = wp.components;
	var config = window.wcForceAuthBlockPanel || {};
	var i18n = config.i18n || {};

	/**
	 * Slot the block declares for the page's code settings (below its Layout panel).
	 *
	 * The block owns the place (and the switch that turns the feature on); this
	 * plugin owns the controls. Keeping the name here, next to the other slot's,
	 * keeps the contract in one place.
	 */
	var SLOT_NAME = config.slot || 'lknform-otp-panel';

	/**
	 * Length from which a help text is worth a bubble instead of a paragraph.
	 *
	 * The sidebar is narrow: a paragraph of help under every field pushes the
	 * fields themselves out of view, so a long explanation moves behind a "?"
	 * next to the label of the field it belongs to. Two lines of hint still fit
	 * and are read at a glance, so they stay where they are (and a translation
	 * that runs a few characters longer than the English text does not move an
	 * explanation behind the "?" by itself).
	 */
	var HELP_LONG = 70;

	/**
	 * Width of the bubble in pixels. Keep in sync with
	 * `.wcfa-block-panel__bubble` in Admin/css/wc-force-auth-block-panel.css: it
	 * is what keeps the bubble inside the window.
	 */
	var BUBBLE_WIDTH = 260;

	/** Gap between the "?" and its bubble. */
	var GAP = 6;

	/** Space kept between the bubble and the edges of the window. */
	var MARGIN = 8;

	/** Tells the other "?" that one of them opened (one bubble at a time). */
	var OPEN_EVENT = 'wcfa-block-panel-tip-open';

	/** Last number handed out, for the bubbles' DOM ids. */
	var lastTip = 0;

	/**
	 * Rough height of a bubble, to place it before it has been measured.
	 *
	 * @param {string} text The explanation.
	 * @return {number} Estimated height in pixels.
	 */
	function estimateHeight( text ) {
		// About 40 characters a line in 260px, 18px a line, plus the padding.
		return Math.ceil( ( text ? text.length : 0 ) / 40 ) * 18 + 28;
	}

	/**
	 * Where the bubble goes, from the "?" button's place on the screen.
	 *
	 * Below the "?" normally, and above it when there is no room left — a "?"
	 * near the bottom of a long panel still shows its text. Horizontally it is
	 * kept inside the window, since it is as wide as the sidebar.
	 *
	 * @param {HTMLElement|null} node   The "?" button.
	 * @param {number}           height Height the bubble will take.
	 * @return {Object} Inline style (fixed position) for the bubble.
	 */
	function anchorSpot( node, height ) {
		if ( ! node ) {
			return { top: MARGIN, left: MARGIN };
		}

		var rect = node.getBoundingClientRect();
		var below = rect.bottom + GAP;
		var above = rect.top - height - GAP;
		var room = window.innerHeight - MARGIN - height;

		// Below, unless that would run off the bottom and there is room above.
		var top = below + height > window.innerHeight - MARGIN ? above : below;

		top = Math.max( MARGIN, Math.min( top, room > MARGIN ? room : MARGIN ) );

		return {
			top: Math.round( top ),
			left: Math.round(
				Math.max( MARGIN, Math.min( rect.left, window.innerWidth - BUBBLE_WIDTH - MARGIN ) )
			),
		};
	}

	/**
	 * The "?" button and the bubble it opens.
	 *
	 * Drawn here instead of with `Popover`: that component's API has changed
	 * between WordPress versions (the newest one wants a store), while a
	 * fixed-position bubble anchored to the button behaves the same everywhere —
	 * and, being fixed, it is never clipped by the sidebar's scrolling box.
	 *
	 * @param {Object} props       Component props.
	 * @param {string} props.text  The full explanation.
	 * @param {string} props.label The setting it belongs to (accessible name).
	 * @return {Element|null} The button and its bubble, or null without text.
	 */
	function HelpTip( props ) {
		var text = props.text || '';
		var label = props.label || '';
		var open = wp.element.useState( false );
		var isOpen = open[ 0 ];
		var setOpen = open[ 1 ];
		var spot = wp.element.useState( null );
		var setSpot = spot[ 1 ];
		var button = wp.element.useRef( null );
		var bubble = wp.element.useRef( null );
		var domId = wp.element.useRef( '' );

		// Ids are only needed for `aria-controls`: a counter is enough, and it
		// does not tie this to the editor's own id generator.
		if ( ! domId.current ) {
			lastTip += 1;
			domId.current = 'wcfa-block-panel-bubble-' + lastTip;
		}

		wp.element.useEffect(
			function () {
				if ( ! isOpen ) {
					return undefined;
				}

				var place = function () {
					setSpot(
						anchorSpot(
							button.current,
							bubble.current ? bubble.current.offsetHeight : estimateHeight( text )
						)
					);
				};

				var away = function ( event ) {
					// The bubble is portaled, so it is not inside the button: its
					// own clicks (selecting the text, mostly) have to be ignored.
					if ( button.current && button.current.contains( event.target ) ) {
						return;
					}

					if ( bubble.current && bubble.current.contains( event.target ) ) {
						return;
					}

					setOpen( false );
				};

				// Another "?" was opened: this one closes.
				var elsewhere = function () {
					setOpen( false );
				};

				var escape = function ( event ) {
					if ( 'Escape' === event.key ) {
						setOpen( false );
					}
				};

				// Measured now that it is on the page, and focused so the text is read.
				place();

				if ( bubble.current && bubble.current.focus ) {
					bubble.current.focus( { preventScroll: true } );
				}

				document.addEventListener( 'mousedown', away );
				document.addEventListener( 'keydown', escape );
				document.addEventListener( OPEN_EVENT, elsewhere );
				window.addEventListener( 'resize', place );
				// `true`: any scrolling box (the sidebar has one), not just the window.
				window.addEventListener( 'scroll', place, true );

				return function () {
					document.removeEventListener( 'mousedown', away );
					document.removeEventListener( 'keydown', escape );
					document.removeEventListener( OPEN_EVENT, elsewhere );
					window.removeEventListener( 'resize', place );
					window.removeEventListener( 'scroll', place, true );

					// Focus went into the bubble, which is going away: hand it back
					// to the "?" so keyboard users are not dropped at the top.
					if ( button.current && button.current.focus ) {
						button.current.focus( { preventScroll: true } );
					}
				};
			},
			[ isOpen ]
		);

		if ( ! text ) {
			return null;
		}

		return el(
			Fragment,
			null,
			el(
				'button',
				{
					type: 'button',
					ref: button,
					className: 'wcfa-block-panel__tip',
					'aria-expanded': isOpen,
					'aria-haspopup': 'dialog',
					'aria-controls': domId.current,
					'aria-label': wp.i18n.sprintf( i18n.moreAbout || 'More about %s', label ),
					onClick: function ( event ) {
						// The text sits inside the label of a checkbox, and clicking a
						// label flips its control: the "?" must not.
						event.preventDefault();
						event.stopPropagation();

						if ( isOpen ) {
							setOpen( false );

							return;
						}

						document.dispatchEvent( new window.CustomEvent( OPEN_EVENT ) );

						// Positioned before it exists, so it never shows up misplaced
						// (the effect measures it and adjusts right after).
						setSpot( anchorSpot( button.current, estimateHeight( text ) ) );
						setOpen( true );
					},
				},
				'?'
			),
			isOpen &&
				wp.element.createPortal(
					el(
						'div',
						{
							id: domId.current,
							ref: bubble,
							className: 'wcfa-block-panel__bubble',
							role: 'dialog',
							'aria-label': label,
							tabIndex: -1,
							style: spot[ 0 ] || undefined,
						},
						text
					),
					document.body
				)
		);
	}

	/**
	 * A label with the "?" when the explanation is long.
	 *
	 * @param {string} label The field label.
	 * @param {string} help  The explanation.
	 * @return {string|Element} The label, with the "?" when there is a long text.
	 */
	function labelWithTip( label, help ) {
		if ( ! help || help.length <= HELP_LONG ) {
			return label;
		}

		return el(
			'span',
			{ className: 'wcfa-block-panel__label' },
			label,
			el( HelpTip, { text: help, label: label } )
		);
	}

	/**
	 * The help line a field should show under itself: nothing when the text went
	 * behind the "?".
	 *
	 * @param {string} help The explanation.
	 * @return {string|undefined} Text to print under the field, if short.
	 */
	function inlineHelp( help ) {
		return ! help || help.length <= HELP_LONG ? help : undefined;
	}

	/**
	 * Slot under the block's "Show" field, for the store login page switch.
	 */
	var LOGIN_PAGE_SLOT = config.loginPageSlot || 'lknform-store-login-page';

	/**
	 * Slot under the block's "Redirect after login" field.
	 */
	var REDIRECT_SLOT = config.redirectSlot || 'lknform-redirect-after';

	/**
	 * The block these controls belong to.
	 */
	var BLOCK = config.blockName || 'lknform/login-register';

	/**
	 * Whether a field is a plain yes/no switch.
	 *
	 * @param {Object} field Field schema.
	 * @return {boolean} Whether it is a yes/no switch.
	 */
	function isToggle( field ) {
		var keys = Object.keys( field.options || {} );

		return 'radio' === field.type && 2 === keys.length && -1 !== keys.indexOf( 'yes' ) && -1 !== keys.indexOf( 'no' );
	}

	/**
	 * The logo field: the URL, a thumbnail of what it points at, and the media
	 * library button.
	 *
	 * Picking an image is the normal way to set it, so the field opens the
	 * WordPress media frame (the same one the Customizer and the site icon use)
	 * instead of asking for a URL to be typed. The URL stays visible (and
	 * editable) so an external image can still be used.
	 *
	 * @param {Object}   props          Component props.
	 * @param {string}   props.value    Current URL.
	 * @param {Function} props.onChange Change handler.
	 * @param {boolean}  props.disabled Whether the control is read-only.
	 * @param {string}   props.help     Field description.
	 * @return {Element} The field.
	 */
	function LogoField( { value, onChange, disabled, help } ) {
		/**
		 * Opens the media library and hands the chosen image's URL over.
		 */
		const open = () => {
			if ( ! wp.media || disabled ) {
				return;
			}

			const frame = wp.media( {
				title: i18n.logoTitle || 'Select the logo',
				button: { text: i18n.useLogo || 'Use this image' },
				library: { type: 'image' },
				multiple: false,
			} );

			frame.on( 'select', function () {
				const attachment = frame.state().get( 'selection' ).first();

				if ( ! attachment ) {
					return;
				}

				const url = attachment.get( 'url' );

				if ( url ) {
					onChange( url );
				}
			} );

			frame.open();
		};

		return el(
			components.BaseControl,
			{ label: labelWithTip( i18n.logoLabel, help ), id: 'wcfa-block-panel-logo', help: inlineHelp( help ) },
			el(
				'div',
				{ className: 'wcfa-block-panel__logo' },
				value
					? el( 'img', { className: 'wcfa-block-panel__logo-preview', src: value, alt: '' } )
					: null,
				el( components.TextControl, {
					value: value,
					onChange: onChange,
					type: 'url',
					disabled: disabled,
					placeholder: 'https://',
					__nextHasNoMarginBottom: true,
				} ),
				el(
					'div',
					{ className: 'wcfa-block-panel__logo-actions' },
					el(
						components.Button,
						{ variant: 'secondary', onClick: open, disabled: disabled },
						i18n.chooseLogo || 'Choose from the media library'
					),
					value
						? el(
								components.Button,
								{
									variant: 'link',
									isDestructive: true,
									onClick: function () {
										onChange( '' );
									},
									disabled: disabled,
								},
								i18n.removeLogo || 'Remove'
						  )
						: null
				)
			)
		);
	}

	/**
	 * One setting control, built from the schema the settings screen provides.
	 *
	 * @param {Object}   props          Component props.
	 * @param {string}   props.name     Setting key.
	 * @param {Object}   props.field    Field schema.
	 * @param {string}   props.value    Current value.
	 * @param {Function} props.onChange Change handler.
	 * @param {boolean}  props.disabled Whether the control is read-only.
	 * @return {Element} The control.
	 */
	function Field( { name, field, value, onChange, disabled } ) {
		// A long explanation moves behind the "?" beside the label (see HelpTip),
		// so the fields of the panel stay visible in the narrow sidebar.
		var label = labelWithTip( field.label, field.description );
		var help = inlineHelp( field.description );

		if ( isToggle( field ) ) {
			return el( components.ToggleControl, {
				label: label,
				checked: 'yes' === value,
				onChange: function ( checked ) {
					onChange( checked ? 'yes' : 'no' );
				},
				help: help,
				disabled: disabled,
				__nextHasNoMarginBottom: true,
			} );
		}

		if ( 'select' === field.type || 'radio' === field.type ) {
			var options = Object.keys( field.options || {} ).map( function ( key ) {
				return { label: field.options[ key ], value: key };
			} );

			return el( components.SelectControl, {
				label: label,
				value: value,
				options: options,
				onChange: onChange,
				help: help,
				disabled: disabled,
				__nextHasNoMarginBottom: true,
			} );
		}

		return el( components.TextControl, {
			label: label,
			value: value,
			type: 'number' === field.type ? 'number' : 'text',
			onChange: onChange,
			help: help,
			disabled: disabled,
			__nextHasNoMarginBottom: true,
			key: name,
		} );
	}

	/**
	 * Saves the store login page choice.
	 *
	 * @param {number}   pageId 0 to give the login screen back to WooCommerce.
	 * @param {Function} onDone Called with the response (or null on failure).
	 */
	function saveLoginPage( pageId, onDone ) {
		var data = config.loginPage || {};
		var body = new FormData();

		body.append( 'action', data.action );
		body.append( '_ajax_nonce', data.nonce );
		body.append( 'page_id', pageId );

		window
			.fetch( data.ajaxUrl, { method: 'POST', credentials: 'same-origin', body: body } )
			.then( function ( response ) {
				return response.json();
			} )
			.then( function ( response ) {
				onDone( response || null );
			} )
			.catch( function () {
				onDone( null );
			} );
	}

	/**
	 * "Use this page as the WooCommerce login page": the store-wide choice of
	 * which page serves the login screen on "My account".
	 *
	 * It is rendered right under the block's "Show" field, in the slot the block
	 * declares, because it is about the login screen this page shows — but it is
	 * *not* a page setting: there is a single option, so turning it on here turns
	 * it off on any other page (one login screen per store).
	 *
	 * @return {Element} The control.
	 */
	function LoginPageControl() {
		var data = config.loginPage || {};
		var current = useState( data.pageId || 0 );
		var pageId = current[ 0 ];
		var setPageId = current[ 1 ];
		var title = useState( data.pageTitle || '' );
		var pageTitle = title[ 0 ];
		var setPageTitle = title[ 1 ];
		var slug = useState( data.pageSlug || '' );
		var pageSlug = slug[ 0 ];
		var setPageSlug = slug[ 1 ];
		var status = useState( '' );
		var setStatus = status[ 1 ];

		var post = useSelect( function ( select ) {
			var editor = select( 'core/editor' );

			return {
				id: editor && editor.getCurrentPostId ? editor.getCurrentPostId() || 0 : 0,
				status: editor && editor.getCurrentPostAttribute ? editor.getCurrentPostAttribute( 'status' ) || '' : '',
			};
		}, [] );

		// The title uses the same wrapper as the groups of the code panel, so both
		// places read as one block of settings in the same sidebar.
		function group() {
			var children = Array.prototype.slice.call( arguments );

			return el(
				'div',
				{ className: 'wcfa-block-panel__group' },
				el( components.BaseControl, {
					label: i18n.loginPageGroup,
					id: 'wcfa-block-panel-login-page',
				} ),
				children
			);
		}

		if ( ! data.woocommerce ) {
			return group(
				el( components.Notice, { status: 'info', isDismissible: false }, noticeLine( i18n.loginPageNeedsWooShort, i18n.loginPageNeedsWoo ) )
			);
		}

		if ( ! config.canSave ) {
			return group(
				el(
					components.Notice,
					{ status: 'info', isDismissible: false },
					noticeLine(
						i18n.loginPageNoPermissionShort,
						pageId === post.id ? i18n.loginPageNoPermissionOn : i18n.loginPageNoPermission
					)
				)
			);
		}

		var isThisPage = !! post.id && pageId === post.id;

		// The page that holds the role is named by its title and its slug: the slug
		// is what tells two similarly named pages apart.
		var holder = pageTitle && pageSlug ? pageTitle + ' (' + pageSlug + ')' : pageTitle;

		return group(
			el( components.CheckboxControl, {
				label: labelWithTip( i18n.loginPageLabel, i18n.loginPageHelp ),
				checked: isThisPage,
				// An unpublished page cannot take the role, but a page that already
				// has it must always be able to give it back.
				disabled: ! post.id || ( ! isThisPage && 'publish' !== post.status ),
				onChange: function ( next ) {
					setStatus( i18n.saving || '' );

					saveLoginPage( next ? post.id : 0, function ( response ) {
						if ( ! response || ! response.success ) {
							setStatus( ( response && response.data && response.data.message ) || i18n.error || '' );

							return;
						}

						setPageId( response.data.pageId || 0 );
						setPageTitle( response.data.pageTitle || '' );
						setPageSlug( response.data.pageSlug || '' );
						setStatus( response.data.message || '' );
					} );
				},
				help: inlineHelp( i18n.loginPageHelp ),
				__nextHasNoMarginBottom: true,
			} ),

			'publish' !== post.status &&
				el(
					components.Notice,
					{ status: 'warning', isDismissible: false },
					noticeLine( i18n.loginPageUnpublishedShort, i18n.loginPageUnpublished )
				),

			! isThisPage &&
				pageId > 0 &&
				el(
					components.Notice,
					{ status: 'info', isDismissible: false },
					holder
						? noticeLine(
								wp.i18n.sprintf( i18n.loginPageOtherShort || '%s', holder ),
								wp.i18n.sprintf( i18n.loginPageOther || '%s', holder )
						  )
						: noticeLine( i18n.loginPageOtherGenericShort || '', i18n.loginPageOtherGeneric || '' )
				),

			'' !== status[ 0 ] &&
				el( 'p', { className: 'components-base-control__help', style: { marginTop: 0 } }, status[ 0 ] )
		);
	}

	/**
	 * The page's code rules and e-mail branding, bound to the block's attribute.
	 *
	 * These are the page's own settings, not the store's: they are read from and
	 * written to the block (`otp.settings`), which the post stores — so two login
	 * pages can ask for different codes. The store-wide settings stay in this
	 * plugin's own screen, which is what its own login page uses.
	 *
	 * Rendered by the block plugin inside its sidebar, through the
	 * `lknform-otp-panel` slot, which hands the block's attributes over.
	 *
	 * @param {Object}   props                Slot fill props.
	 * @param {Object}   props.attributes     The block's attributes.
	 * @param {Function} props.setAttributes  Updates the block.
	 * @return {Element|null} The panel, or null outside the block.
	 */
	function PagePanel( props ) {
		var attributes = ( props && props.attributes ) || null;
		var setAttributes = props && props.setAttributes;
		var otp = ( attributes && attributes.otp ) || null;

		if ( ! attributes || typeof setAttributes !== 'function' || ! otp ) {
			return null;
		}

		var stored = otp.settings || {};

		/**
		 * Writes one setting into the block (the post stores it when saved).
		 *
		 * @param {string} name  Setting key.
		 * @param {string} value New value.
		 */
		function changeSetting( name, value ) {
			var patch = {};

			patch[ name ] = value;

			setAttributes( {
				otp: Object.assign( {}, otp, {
					settings: Object.assign( {}, stored, patch ),
				} ),
			} );
		}

		var fields = config.fields || {};
		var defaults = config.pageDefaults || {};
		var names = Object.keys( fields );
		var groups = [
			{ key: 'code', label: i18n.codeGroup },
			{ key: 'email', label: i18n.emailGroup },
		];

		// An empty field falls back to the snapshot the block was created with (or,
		// failing that, to the store value), so no control is ever shown blank.
		function valueOf( name ) {
			if ( ! Object.prototype.hasOwnProperty.call( stored, name ) ) {
				return defaults[ name ] || '';
			}

			return stored[ name ];
		}

		var disabled = ! config.canSave;

		return el(
			components.PanelBody,
			{ title: i18n.panelTitle, initialOpen: true },

			groups.map( function ( group ) {
				var groupNames = names.filter( function ( name ) {
					return ( fields[ name ].group || 'code' ) === group.key;
				} );

				if ( ! groupNames.length ) {
					return null;
				}

				return el(
					'div',
					{ className: 'wcfa-block-panel__group', key: group.key },
					el( components.BaseControl, { label: group.label, id: 'wcfa-block-panel-' + group.key } ),
					groupNames.map( function ( name ) {
						var change = function ( value ) {
							changeSetting( name, value );
						};

						if ( 'logo_url' === name ) {
							return el( LogoField, {
								key: name,
								value: valueOf( name ),
								onChange: change,
								disabled: disabled,
								help: fields[ name ].description,
							} );
						}

						return el( Field, {
							key: name,
							name: name,
							field: fields[ name ],
							value: valueOf( name ),
							onChange: change,
							disabled: disabled,
						} );
					} )
				);
			} ),

			disabled && el( 'p', { className: 'components-base-control__help' }, i18n.readOnly )
		);
	}

	/**
	 * A one-line notice: the short text, with the full wording behind its "?".
	 *
	 * The warnings of this panel used to be paragraphs inside `Notice`s, which is
	 * a lot of room for a sidebar that has to show fields. What the reader needs
	 * at a glance is the state ("publish the page first"); the reason stays one
	 * click away.
	 *
	 * @param {string} text   Short line shown in the notice.
	 * @param {string} detail Full explanation, in the bubble.
	 * @return {Element} The notice content.
	 */
	function noticeLine( text, detail ) {
		return el(
			'span',
			{ className: 'wcfa-block-panel__label' },
			text,
			el( HelpTip, { text: detail, label: text } )
		);
	}

	/**
	 * The block being edited, from whatever is selected inside it.
	 *
	 * A slot of the block's own sidebar is on screen while the block (or one of
	 * its pieces) is selected, so walking up from the selection finds it.
	 *
	 * @param {Function} select Data store selector.
	 * @return {Object|null} The block, or null when it is not on screen.
	 */
	function editedBlock( select ) {
		var editor = select( 'core/block-editor' );
		var id = editor.getSelectedBlockClientId();
		var guard = 0;

		while ( id && guard++ < 20 ) {
			var block = editor.getBlock( id );

			if ( block && BLOCK === block.name ) {
				return block;
			}

			id = editor.getBlockRootClientId( id );
		}

		return null;
	}

	/**
	 * "Use the 'My account' page" under the block's "Redirect after login".
	 *
	 * The address is the store's, so it is offered from here and written straight
	 * into the block's attribute — the customer's next sign-in lands on the
	 * account page without anyone typing a URL.
	 *
	 * @return {Element|null} The button, or nothing when there is no address.
	 */
	function RedirectFill() {
		var url = config.accountUrl || '';
		var block = useSelect( editedBlock, [] );
		var attributes = ( block && block.attributes ) || {};
		var disabled = !! attributes.redirectToPrevious;
		var filled = url && attributes.redirectAfter === url;

		// No published "My account" page to offer: without it, the field is just a
		// text input, as the block ships it.
		if ( ! url || ! block ) {
			return null;
		}

		return el(
			'div',
			{ className: 'wcfa-block-panel__redirect' },
			el(
				components.Button,
				{
					variant: 'secondary',
					disabled: disabled || filled,
					onClick: function () {
						wp.data
							.dispatch( 'core/block-editor' )
							.updateBlockAttributes( block.clientId, {
								redirectAfter: url,
							} );
					},
				},
				i18n.redirectFill || 'Use the "My account" page'
			),
			disabled &&
				el(
					'p',
					{ className: 'components-base-control__help' },
					i18n.redirectFillIgnored
				),
			! disabled &&
				filled &&
				el(
					'p',
					{ className: 'components-base-control__help' },
					i18n.redirectFillFilled
				)
		);
	}

	/**
	 * Slot the block declares above its Layout panel.
	 *
	 * The block only offers the place (and the switch that decides whether the
	 * code flow runs at all); the delivery settings, the plans and the test send
	 * are this plugin's, drawn here.
	 */
	var SMTP_SLOT = config.smtpSlot || 'lknform-smtp-panel';

	/**
	 * The delivery payload PHP localized (values, plans, actions, nonces, texts).
	 *
	 * @return {Object} Payload.
	 */
	function delivery() {
		return config.smtp || {};
	}

	/** Form key => setting key, for the save request. */
	var DELIVERY_KEYS = {
		delivery: 'mail_delivery',
		source: 'smtp_source',
		host: 'smtp_host',
		user: 'smtp_user',
		password: 'smtp_password',
		port: 'smtp_port',
	};


	/**
	 * POSTs to an admin-ajax action and hands the JSON response over.
	 *
	 * @param {string}   url    Endpoint.
	 * @param {FormData} body   Request body.
	 * @param {Function} onDone Receives the response, or null on failure.
	 */
	function postAction( url, body, onDone ) {
		window
			.fetch( url, { method: 'POST', credentials: 'same-origin', body: body } )
			.then( function ( response ) {
				return response.json();
			} )
			.then( function ( response ) {
				onDone( response || null );
			} )
			.catch( function () {
				onDone( null );
			} );
	}

	/**
	 * Starts or polls the post-checkout watch for this editor page.
	 *
	 * The watch lives on the server for a few minutes and remembers the post
	 * that started it: polling from another page gets an inactive answer. The
	 * interval only exists while the watch is active.
	 *
	 * @param {Object}   flow      planCheckout config.
	 * @param {string}   context   Post id of the page being edited.
	 * @param {boolean}  start     True to start, false to poll.
	 * @param {Function} onState   Receives {active, done, values, hasPassword}.
	 * @return {number|null} Timer id while active.
	 */
	function watchRequest( flow, context, start, onState ) {
		// Only the Cloud SMTP origin waits for the webhook: with an external
		// SMTP the credentials are typed by the store itself.
		if ( 'cloud' !== String( flow.source || 'external' ) && ! ( flow.chosen && flow.chosen.product_id ) ) {
			return;
		}

		if ( ! flow.watchAction || ! flow.watchNonce ) {
			return;
		}

		var body = new FormData();

		body.append( 'action', flow.watchAction );
		body.append( '_ajax_nonce', flow.watchNonce );
		body.append( 'scope', flow.scope || 'block' );
		body.append( 'context', context );

		if ( start ) {
			body.append( 'start', '1' );
		}

		window
			.fetch( flow.ajaxUrl, { method: 'POST', credentials: 'same-origin', body: body } )
			.then( function ( response ) {
				return response.json();
			} )
			.then( function ( response ) {
				onState( response && response.success ? response.data : null );
			} )
			.catch( function () {
				onState( null );
			} );
	}

	/**
	 * Checks that the checkout destination answers before leaving the site.
	 *
	 * A broken certificate, a wrong host or an offline network makes the
	 * browser block the redirect: probing first keeps the dialog open and shows
	 * the reason instead of closing as if the purchase had been concluded.
	 *
	 * @param {string} url Destination of the form POST.
	 * @return {Promise<boolean>} True when the destination can be reached.
	 */
	function probeRedirect( url ) {
		if ( ! url || ! window.fetch ) {
			return Promise.resolve( true );
		}

		return new Promise( function ( resolve ) {
			var settled = false;

			var finish = function ( ok ) {
				if ( ! settled ) {
					settled = true;
					resolve( ok );
				}
			};

			window.setTimeout( function () {
				finish( true );
			}, 15000 );

			window
				.fetch( url, { method: 'GET', mode: 'no-cors', cache: 'no-store', credentials: 'omit' } )
				.then( function () {
					finish( true );
				} )
				.catch( function () {
					finish( false );
				} );
		} );
	}

	/**
	 * One labelled input of the delivery form.
	 *
	 * @param {Object} props Component props.
	 * @return {Element} The field.
	 */
	/**
	 * One labelled input of the delivery form.
	 *
	 * @param {Object} props Component props.
	 * @return {Element} The field.
	 */
	function DeliveryField( props ) {
		return el(
			'label',
			{ className: 'wcfa-block-smtp__field' },
			el( 'span', { className: 'wcfa-block-smtp__field-label' }, props.label ),
			el( 'input', {
				type: props.type || 'text',
				value: props.value,
				placeholder: props.placeholder || '',
				disabled: !! props.disabled,
				onChange: function ( event ) {
					props.onChange( event.target.value );
				},
			} )
		);
	}

	/**
	 * The Cloud SMTP plans, as data (never scraped from markup).
	 *
	 * @param {Object} props Component props.
	 * @return {Element} The plans.
	 */
	/**
	 * Normalize a typed domain to the bare root host.
	 *
	 * Mirrors the PHP sanitizer: drops scheme, path, query, fragment and port,
	 * so `https://www.site1.com.br/loja?x=1` becomes `www.site1.com.br`.
	 *
	 * @param {string} raw Typed value.
	 * @return {string} Normalized host, or '' when invalid.
	 */
	function normalizeDomain( raw ) {
		var value = String( raw || '' ).trim();

		if ( ! value || /\s/.test( value ) ) {
			return '';
		}

		value = value.replace( /^[a-z][a-z0-9+.-]*:\/\//i, '' );
		value = value.split( '/' )[ 0 ].split( '?' )[ 0 ].split( '#' )[ 0 ];
		value = value.replace( /:\d+$/, '' );
		value = value.toLowerCase().replace( /\.$/, '' );

		if ( ! /^[a-z0-9]([a-z0-9-]*[a-z0-9])?(\.[a-z0-9]([a-z0-9-]*[a-z0-9])?)+$/.test( value ) ) {
			return '';
		}

		return value;
	}

	function isPlanEmail( value ) {
		return /^[^\s@]+@[^\s@]+\.[^\s@]+$/.test( String( value || '' ).trim() );
	}

	/**
	 * Every field of the purchase form is filled and coherent: the finish
	 * button stays disabled while one is missing, so a click never starts a
	 * checkout with empty data.
	 */
	function resolvedList( resolved ) {
		return [ 'identity', 'confirm', 'domain', 'domainConfirm', 'country', 'link' ].filter( function ( key ) {
			return !! ( resolved && resolved[ key ] );
		} ).join( ',' );
	}

	function planFormComplete( fields ) {
		return !! (
			String( fields.productId || '' ).trim() &&
			String( fields.firstName || '' ).trim() &&
			String( fields.lastName || '' ).trim() &&
			isPlanEmail( fields.email ) &&
			normalizeDomain( fields.domain ) &&
			/^[A-Z]{2}$/.test( String( fields.country || '' ).toUpperCase() )
		);
	}

	/**
	 * The "Choose plan" multi-step dialog: identity, e-mail confirmation, domain,
	 * country and the encrypted token form POST.
	 *
	 * @param {Object}   props         Component props.
	 * @param {Function} props.onClose Closes the dialog.
	 * @param {string}   props.planId   Product id of the clicked card.
	 * @param {string}   props.planName Plan name shown in the final summary.
	 * @return {Element} The dialog.
	 */
	/**
	 * A labelled, read only value inside the modal card.
	 *
	 * @param {string}   key         React key.
	 * @param {string}   label       Small caps label of the card.
	 * @param {string}   value       Value shown to the customer.
	 * @param {string}   field       data-field hook.
	 * @param {Function} action      Optional handler for the edit button.
	 * @param {string}   actionLabel Optional label of the edit button.
	 * @return {Element} The card.
	 */
	function cardField( key, label, value, field, action, actionLabel ) {
		return el(
			'div',
			{ key: 'card-' + key, className: 'wcfa-plan-modal__card' },
			el(
				'div',
				{ className: 'wcfa-plan-modal__card-body' },
				el( 'span', { className: 'wcfa-plan-modal__card-label' }, label ),
				el( 'span', { className: 'wcfa-plan-modal__card-value', 'data-field': field }, value )
			),
			action && el(
				'button',
				{
					key: 'edit-domain',
					type: 'button',
					className: 'wcfa-plan-modal__card-action',
					'data-action': 'edit-domain',
					onClick: action,
				},
				actionLabel || ''
			)
		);
	}

	function PlanCheckoutModal( props ) {
		var data = delivery();
		var flow = data.planCheckout || {};
		var t = flow.i18n || {};

		var postId = useSelect( function ( select ) {
			var editor = select( 'core/editor' );

			return editor && editor.getCurrentPostId ? editor.getCurrentPostId() || 0 : 0;
		}, [] );
		var watchTimer = useRef( null );
		var checkoutTab = useRef( null );
		var watchContext = String( postId || '' );

		var savedForm = ( flow.resumed && flow.resumed.product_id )
			? flow.resumed
			: ( ( flow.chosen && flow.chosen.product_id ) ? flow.chosen : null );
		var resumedForm = ( props.resume && savedForm ) ? savedForm : null;

		var stepState = useState( resumedForm ? 'link' : 'identity' );
		var step = stepState[ 0 ];
		var setStep = stepState[ 1 ];

		// Which steps are already resolved. The breadcrumb uses it so a step
		// finished once stays reachable in any direction: coming back to review
		// a field never costs walking the whole flow again.
		var resolvedState = useState( function () {
			var initial = {};

			if ( ! resumedForm ) {
				return initial;
			}

			var stored = resumedForm.resolved;

			// A record written before the map existed, or the plan card filled
			// by the purchase itself, carries no list: the whole flow was
			// already walked, so every step stays reachable in any direction.
			if ( stored === undefined || stored === null ) {
				[ 'identity', 'confirm', 'domain', 'domainConfirm', 'country', 'link' ].forEach( function ( key ) {
					initial[ key ] = true;
				} );

				return initial;
			}

			var list = typeof stored === 'string' ? stored.split( ',' ) : stored;

			( list || [] ).forEach( function ( key ) {
				var clean = String( key || '' ).trim();

				if ( clean ) {
					initial[ clean ] = true;
				}
			} );

			return initial;
		} );
		var resolved = resolvedState[ 0 ];
		var setResolved = resolvedState[ 1 ];

		function resolveStep( key ) {
			setResolved( function ( previous ) {
				var next = Object.assign( {}, previous );

				next[ key ] = true;

				return next;
			} );
		}

		var initialDomain = normalizeDomain( ( resumedForm && resumedForm.domain ) || flow.siteDomain || '' );
		var domainModeState = useState( initialDomain ? 'locked' : 'edit' );
		var domainMode = domainModeState[ 0 ];
		var setDomainMode = domainModeState[ 1 ];

		var domainState = useState( initialDomain );
		var domain = domainState[ 0 ];
		var setDomain = domainState[ 1 ];

		var emailState = useState( String( ( resumedForm && resumedForm.email ) || flow.userEmail || '' ) );
		var email = emailState[ 0 ];
		var setEmail = emailState[ 1 ];

		var firstNameState = useState( String( ( resumedForm && resumedForm.firstname ) || flow.firstName || '' ) );
		var firstName = firstNameState[ 0 ];
		var setFirstName = firstNameState[ 1 ];

		var lastNameState = useState( String( ( resumedForm && resumedForm.lastname ) || flow.lastName || '' ) );
		var lastName = lastNameState[ 0 ];
		var setLastName = lastNameState[ 1 ];

		var countryState = useState( String( ( resumedForm && resumedForm.country ) || flow.country || '' ).toUpperCase() );
		var country = countryState[ 0 ];
		var setCountry = countryState[ 1 ];

		var actionState = useState( '' );
		var action = actionState[ 0 ];
		var setAction = actionState[ 1 ];

		var errorState = useState( '' );
		var error = errorState[ 0 ];
		var setError = errorState[ 1 ];

		var busyState = useState( false );
		var busy = busyState[ 0 ];
		var setBusy = busyState[ 1 ];

		var canFinish = planFormComplete( {
			productId: props.planId,
			firstName: firstName,
			lastName: lastName,
			email: email,
			domain: domain,
			country: country,
		} );

		// Half a turn on every step change, but not when the dialog first opens.
		var dialogRef = useRef( null );
		var mounted = useRef( false );

		wp.element.useEffect( function () {
			if ( ! mounted.current ) {
				mounted.current = true;
				return;
			}

			if ( dialogRef.current ) {
				dialogRef.current.classList.remove( 'is-flip' );

				// Reflow so the animation restarts on every step.
				void dialogRef.current.offsetWidth;

				dialogRef.current.classList.add( 'is-flip' );
			}
		}, [ step ] );

		function postCall( which, nonce, extra ) {
			var body = new FormData();
			var success = false;

			body.append( 'action', which );
			body.append( '_ajax_nonce', nonce );
			body.append( 'scope', flow.scope || 'block' );
			body.append( 'product_id', props.planId );

			Object.keys( extra || {} ).forEach( function ( key ) {
				body.append( key, extra[ key ] );
			} );

			setBusy( true );
			setError( '' );

			return window
				.fetch( flow.ajaxUrl || data.ajaxUrl, { method: 'POST', credentials: 'same-origin', body: body } )
				.then( function ( response ) {
					return response.json();
				} )
				.then( function ( response ) {
					setBusy( false );

					if ( ! response || ! response.success ) {
						setError( ( response && response.data && response.data.message ) || t.error || '' );

						return null;
					}

					success = true;

					return response.data || {};
				} )
				.catch( function () {
					setBusy( false );

					if ( ! success ) {
						setError( t.error || '' );
					}

					return null;
				} );
		}

		function checkEmail() {
			return postCall( flow.checkAction, flow.checkNonce, {
				email: email.trim(),
				firstname: String( firstName || '' ).trim(),
				lastname: String( lastName || '' ).trim(),
			} ).then( function ( result ) {
				if ( ! result ) {
					return;
				}

				if ( result.email ) {
					setEmail( result.email );
				}

				resolveStep( 'identity' );
				setStep( 'confirm' );
			} );
		}

		function rememberResume() {
			var record = {
				product_id: String( props.planId || '' ),
				plan_name: String( props.planName || '' ),
				firstname: String( firstName || '' ).trim(),
				lastname: String( lastName || '' ).trim(),
				email: email.trim(),
				domain: domain,
				country: String( country || '' ).trim().toUpperCase(),
				resolved: resolvedList( resolved ),
			};

			// The last form is stored right away: even a blocked redirect
			// leaves the way back to the checkout next to the plans switch.
			flow.resumed = record;

			if ( ! flow.resumeAction || ! flow.resumeNonce ) {
				return;
			}

			var body = new FormData();

			Object.keys( record ).forEach( function ( key ) {
				body.append( key, record[ key ] );
			} );

			body.append( 'action', flow.resumeAction );
			body.append( '_ajax_nonce', flow.resumeNonce );
			body.append( 'scope', flow.scope || 'block' );

			postAction( flow.ajaxUrl || data.ajaxUrl, body, function ( response ) {
				if ( response && response.success && response.data && response.data.resumed ) {
					flow.resumed = response.data.resumed;
				}
			} );
		}

		function submitToAction( payload ) {
			var form = document.createElement( 'form' );
			var fields = {
				domain: payload.domain,
				email: payload.email,
				token: payload.token
			};

			form.method = 'POST';
			form.action = payload.action;
			form.target = 'wcfaPlanCheckout';
			form.referrerPolicy = 'no-referrer';
			form.style.display = 'none';

			Object.keys( fields ).forEach( function ( name ) {
				var input = document.createElement( 'input' );

				input.type = 'hidden';
				input.name = name;
				input.value = String( fields[ name ] || '' );
				form.appendChild( input );
			} );

			document.body.appendChild( form );
			form.submit();

			window.setTimeout( function () {
				if ( form.parentNode ) {
					form.parentNode.removeChild( form );
				}
			}, 100 );
		}

		function finish() {
			return postCall( flow.validateAction, flow.validateNonce, {
				domain: domain,
				email: email.trim(),
				firstname: String( firstName || '' ).trim(),
				lastname: String( lastName || '' ).trim(),
				country: String( country || '' ).trim().toUpperCase(),
			} ).then( function ( result ) {
				if ( ! result ) {
					return;
				}

				if ( result.domain ) {
					setDomain( result.domain );
				}

				setAction( result.action || '' );

				// The destination is probed before the POST: a blocked cert or
				// an offline host would otherwise close the dialog silently.
				return probeRedirect( result.action || '' ).then( function ( reachable ) {
					if ( ! reachable ) {
						if ( checkoutTab.current && ! checkoutTab.current.closed ) {
							checkoutTab.current.close();
						}

						checkoutTab.current = null;
						setError( t.errorRedirect || t.error || '' );

						return;
					}

					if ( props.onStarted ) {
						props.onStarted( props.planId, {
							firstname: String( firstName || '' ).trim(),
							lastname: String( lastName || '' ).trim(),
							email: email.trim(),
							domain: result.domain || domain,
							country: String( country || '' ).trim().toUpperCase(),
						} );
					}

					submitToAction( {
						action: result.action || '',
						domain: result.domain || domain,
						email: email.trim(),
						token: result.token || '',
					} );
				} );
			} );
		}

		function submit() {
			if ( busy ) {
				return;
			}

			if ( 'identity' === step ) {
				if ( ! String( firstName || '' ).trim() || ! String( lastName || '' ).trim() ) {
					setError( t.errorName || '' );

					return;
				}

				if ( ! isPlanEmail( email ) ) {
					setError( t.errorEmail || '' );

					return;
				}

				checkEmail();
				return;
			}

			if ( 'domain' === step ) {
				var clean = 'edit' === domainMode ? normalizeDomain( domain ) : domain;

				if ( ! clean ) {
					setError( t.errorDomain || '' );

					return;
				}

				setDomain( clean );
				resolveStep( 'domain' );
				setStep( 'domainConfirm' );
				return;
			}

			if ( 'country' === step ) {
				var code = String( country || '' ).trim().toUpperCase();

				if ( ! /^[A-Z]{2}$/.test( code ) ) {
					setError( t.errorCountry || '' );

					return;
				}

				setCountry( code );
				resolveStep( 'country' );
				resolveStep( 'link' );
				setStep( 'link' );
			}
		}

		var stepOrder = [ 'identity', 'confirm', 'domain', 'domainConfirm', 'country', 'link' ];
		var stepLabels = {
			identity: t.labelStepIdentity || '',
			confirm: t.labelStepConfirm || '',
			domain: t.labelStepDomain || '',
			domainConfirm: t.labelStepConfirmDomain || '',
			country: t.labelStepCountry || '',
			link: t.labelStepLink || '',
		};
		var currentStep = stepOrder.indexOf( step );
		var steps = el(
			'ol',
			{ className: 'wcfa-plan-modal__steps' },
			stepOrder.map( function ( key, i ) {
				var reached = i < currentStep || !! resolved[ key ];
				var cls = 'wcfa-plan-modal__step-item' + ( i === currentStep ? ' is-current' : ( reached ? ' is-done' : '' ) );

				if ( reached ) {
					cls += ' is-clickable';
				}

				return el(
					'li',
					{
						key: key,
						className: cls,
						'data-step': key,
						onClick: reached
							? function () {
									if ( ! busy ) {
										setStep( key );
									}
							  }
							: undefined,
					},
					el( 'span', { className: 'wcfa-plan-modal__step-num' }, String( i + 1 ) ),
					el( 'span', { className: 'wcfa-plan-modal__step-name' }, stepLabels[ key ] )
				);
			} )
		);

		var fields = [];

		if ( 'identity' === step ) {
			fields.push(
				el( 'label', { key: 'first-label', className: 'wcfa-plan-modal__label' }, t.labelFirstName ),
				el( 'input', {
					key: 'firstname',
					type: 'text',
					className: 'wcfa-plan-modal__input',
					'data-field': 'firstname',
					placeholder: t.firstNamePlaceholder,
					value: firstName,
					onChange: function ( event ) {
						setFirstName( event.target.value );
					},
				} ),
				el( 'label', { key: 'last-label', className: 'wcfa-plan-modal__label' }, t.labelLastName ),
				el( 'input', {
					key: 'lastname',
					type: 'text',
					className: 'wcfa-plan-modal__input',
					'data-field': 'lastname',
					placeholder: t.lastNamePlaceholder,
					value: lastName,
					onChange: function ( event ) {
						setLastName( event.target.value );
					},
				} ),
				el( 'label', { key: 'email-label', className: 'wcfa-plan-modal__label' }, t.labelEmail ),
				el( 'input', {
					key: 'email',
					type: 'email',
					className: 'wcfa-plan-modal__input',
					'data-field': 'email',
					placeholder: t.emailPlaceholder,
					value: email,
					onChange: function ( event ) {
						setEmail( event.target.value );
					},
				} )
			);

			fields.push(
				el(
					'button',
					{
						key: 'clear-identity',
						type: 'button',
						className: 'wcfa-plan-modal__prefill',
						onClick: function () {
							setFirstName( '' );
							setLastName( '' );
							setEmail( '' );
						},
					},
					t.clearFields
				)
			);
		} else if ( 'confirm' === step ) {
			fields.push( el( 'p', { key: 'question', className: 'wcfa-plan-modal__question' }, t.confirmQuestion ) );
			fields.push( cardField( 'confirm-email', t.labelEmail, email, 'confirm-email' ) );
		} else if ( 'domain' === step ) {
			if ( 'edit' === domainMode ) {
				fields.push( el( 'label', { key: 'domain-label', className: 'wcfa-plan-modal__label' }, t.labelDomain ) );
				fields.push(
					el( 'input', {
						key: 'domain',
						type: 'text',
						className: 'wcfa-plan-modal__input',
						'data-field': 'domain',
						placeholder: t.domainPlaceholder,
						value: domain,
						onChange: function ( event ) {
							setDomain( event.target.value );
						},
					} )
				);
			} else if ( 'confirm' === domainMode ) {
				fields.push( cardField( 'domain-value', t.labelDomain, domain, 'domain-value' ) );
				fields.push(
					el( 'p', { key: 'confirm-edit-domain', className: 'wcfa-plan-modal__question', 'data-field': 'confirm-edit-domain' }, t.confirmEditDomainQuestion )
				);
			} else {
				fields.push(
					cardField( 'domain-value', t.labelDomain, domain, 'domain-value', function () {
						setDomainMode( 'confirm' );
					}, t.editDomain )
				);
			}
		} else if ( 'domainConfirm' === step ) {
			fields.push( el( 'p', { key: 'question', className: 'wcfa-plan-modal__question' }, t.confirmDomainQuestion ) );
			fields.push( cardField( 'confirm-domain', t.labelDomain, domain, 'confirm-domain' ) );
		} else if ( 'country' === step ) {
			fields.push( el( 'label', { key: 'country-label', className: 'wcfa-plan-modal__label' }, t.labelCountry ) );
			fields.push(
				el(
					'select',
					{
						key: 'country',
						className: 'wcfa-plan-modal__input',
						'data-field': 'country',
						value: String( country || '' ).toUpperCase(),
						onChange: function ( event ) {
							setCountry( String( event.target.value ).toUpperCase() );
						},
					},
					el( 'option', { key: '', value: '' }, t.labelCountry || '' ),
					Object.keys( flow.countries || {} ).map( function ( code ) {
						var value = String( code ).toUpperCase();

						return el( 'option', { key: value, value: value }, flow.countries[ code ] );
					} )
				)
			);
		} else {
			var summaryCountry = String( country || '' ).toUpperCase();
			var summaryRows = [
				[ t.labelPlan, props.planName || '' ],
				[ t.labelEmail, email.trim() ],
				[ t.labelDomain, domain ],
				[ t.labelCountry, ( flow.countries || {} )[ summaryCountry ] || summaryCountry ],
			].filter( function ( row ) {
				return !! row[ 1 ];
			} );

			fields.push(
				el(
					'div',
					{ key: 'summary', className: 'wcfa-plan-modal__summary' },
					summaryRows.map( function ( row, i ) {
						return el(
							'div',
							{ key: i, className: 'wcfa-plan-modal__summary-row' },
							el( 'span', { className: 'wcfa-plan-modal__summary-label' }, row[ 0 ] ),
							el( 'span', { className: 'wcfa-plan-modal__summary-value' }, row[ 1 ] )
						);
					} )
				)
			);
			fields.push(
				el(
					'form',
					{
						key: 'form',
						className: 'wcfa-plan-modal__form',
						'data-field': 'checkout-form',
						method: 'POST',
						action: action,
						referrerPolicy: 'no-referrer',
						onSubmit: function ( event ) {
							// A native submit (Enter, keyboard activation) must never
							// leave the page with the hidden fields empty: the flow
							// always goes through the token.
							event.preventDefault();
						},
					},
					el( 'input', { type: 'hidden', name: 'domain', value: domain } ),
					el( 'input', { type: 'hidden', name: 'email', value: email.trim() } ),
					el(
						'button',
						{
							type: 'submit',
							className: 'button button-primary wcfa-plan-modal__finish',
							'data-field': 'checkout-submit',
							disabled: ! canFinish,
							onClick: function ( event ) {
								event.preventDefault();

								if ( busy || ! canFinish ) {
									return;
								}

								if ( ! window.confirm( t.confirmFinish || '' ) ) {
									return;
								}

								// The new tab is opened inside the click so the browser
								// allows it; it receives the POST once the token is
								// ready.
								rememberResume();

								checkoutTab.current = window.open( '', 'wcfaPlanCheckout' );
								finish();

								watchRequest( flow, watchContext, true, function ( state ) {
									if ( ! state || ! state.active || watchTimer.current ) {
										return;
									}

									watchTimer.current = window.setInterval( function () {
										watchRequest( flow, watchContext, false, function ( next ) {
											if ( ! next || ! next.active ) {
												window.clearInterval( watchTimer.current );
												watchTimer.current = null;
											}
										} );
									}, flow.watchInterval || 10000 );
								} );
							},
						},
						t.finish
					)
				)
			);
		}

		var titles = {
			identity: t.stepIdentity,
			confirm: t.stepConfirm,
			domain: t.stepDomain,
			domainConfirm: t.stepConfirmDomain,
			country: t.stepCountry,
			link: t.linkReady,
		};

		var subtitles = {
			identity: t.identityHint,
			confirm: t.confirmHint,
			domain: t.domainHint,
			domainConfirm: t.confirmDomainHint,
			country: t.countryHint,
			link: '',
		};

		var actions = [];

		if ( 'confirm' === step ) {
			actions.push(
				el(
					'button',
					{
						key: 'reject',
						type: 'button',
						className: 'button',
						disabled: busy,
						onClick: function () {
							setStep( 'identity' );
						},
					},
					t.confirmNo
				),
				el(
					'button',
					{
						key: 'accept',
						type: 'button',
						className: 'button button-primary',
						disabled: busy,
						onClick: function () {
							resolveStep( 'confirm' );
							setStep( 'domain' );
						},
					},
					t.confirmYes
				)
			);
		} else if ( 'domain' === step && 'confirm' === domainMode ) {
			actions.push(
				el(
					'button',
					{
						key: 'cancel-edit-domain',
						type: 'button',
						className: 'button',
						disabled: busy,
						onClick: function () {
							setDomainMode( 'locked' );
						},
					},
					t.confirmEditDomainNo
				),
				el(
					'button',
					{
						key: 'accept-edit-domain',
						type: 'button',
						className: 'button button-primary',
						disabled: busy,
						onClick: function () {
							setDomainMode( 'edit' );
						},
					},
					t.confirmEditDomainYes
				)
			);
		} else if ( 'domain' === step && 'edit' === domainMode ) {
			actions.push(
				el(
					'button',
					{
						key: 'cancel-edit-domain',
						type: 'button',
						className: 'button',
						disabled: busy,
						onClick: function () {
							setDomainMode( 'locked' );
						},
					},
					t.cancel
				),
				el(
					'button',
					{
						key: 'confirm-domain-edit',
						type: 'button',
						className: 'button button-primary',
						disabled: busy,
						onClick: function () {
							var edited = normalizeDomain( domain );

							if ( ! edited ) {
								setError( t.errorDomain || '' );

								return;
							}

							setDomain( edited );
							setDomainMode( 'locked' );
							resolveStep( 'domain' );
							setStep( 'domainConfirm' );
						},
					},
					t.confirmEditDomainSave
				)
			);
		} else if ( 'domainConfirm' === step ) {
			actions.push(
				el(
					'button',
					{
						key: 'reject-domain',
						type: 'button',
						className: 'button',
						disabled: busy,
						onClick: function () {
							setStep( 'domain' );
						},
					},
					t.confirmDomainNo
				),
				el(
					'button',
					{
						key: 'accept-domain',
						type: 'button',
						className: 'button button-primary',
						disabled: busy,
						onClick: function () {
							resolveStep( 'domainConfirm' );
							setStep( 'country' );
						},
					},
					t.confirmDomainYes
				)
			);
		} else {
			if ( 'link' !== step ) {
				actions.push(
					el(
						'button',
						{
							key: 'cancel',
							type: 'button',
							className: 'button wcfa-plan-modal__cancel',
							onClick: props.onClose,
						},
						t.cancel
					)
				);
			}

			if ( 'domain' === step || 'domainConfirm' === step || 'country' === step || 'link' === step ) {
				actions.push(
					el(
						'button',
						{
							key: 'back',
							type: 'button',
							className: 'button',
							disabled: busy,
							onClick: function () {
								setStep( 'link' === step ? 'country' : ( 'country' === step ? 'domainConfirm' : ( 'domainConfirm' === step ? 'domain' : 'confirm' ) ) );
							},
						},
						t.back
					)
				);
			}

			if ( 'identity' === step || 'domain' === step || 'country' === step ) {
				actions.push(
					el(
						'button',
						{
							key: 'next',
							type: 'button',
							className: 'button button-primary',
							disabled: busy,
							onClick: submit,
						},
						busy ? t.verifying : t.continue
					)
				);
			}
		}

		return el(
			'div',
			{ className: 'wcfa-plan-modal', role: 'dialog', 'aria-modal': 'true' },
			el(
				'div',
				{ className: 'wcfa-plan-modal__dialog', ref: dialogRef },
				el(
					'div',
					{ className: 'wcfa-plan-modal__head' },
					el(
						'div',
						{ className: 'wcfa-plan-modal__heading' },
						el( 'h3', { className: 'wcfa-plan-modal__title' }, titles[ step ] ),
						el( 'p', { className: 'wcfa-plan-modal__subtitle' }, subtitles[ step ] || '' )
					),
					el(
						'button',
						{
							type: 'button',
							className: 'wcfa-plan-modal__close',
							'aria-label': t.cancel || '',
							onClick: props.onClose,
						},
						'×'
					)
				),
				el( 'hr', { key: 'rule', className: 'wcfa-plan-modal__rule' } ),
				steps,
				el( 'div', { className: 'wcfa-plan-modal__body', key: step }, fields ),
				error && el( 'p', { className: 'wcfa-plan-modal__error', role: 'alert' }, error ),
				el( 'div', { className: 'wcfa-plan-modal__actions' }, actions )
			)
		);
	}

	function DeliveryPlans( props ) {
		var t = props.texts || {};
		var plans = props.plans || [];
		var rootRef = useRef( null );

		var flow = ( delivery().planCheckout ) || {};

		var activeState = useState( null );
		var active = activeState[ 0 ];
		var setActive = activeState[ 1 ];

		var chosenState = useState( String( ( flow.chosen && flow.chosen.product_id ) || '' ) );
		var chosen = chosenState[ 0 ];
		var setChosen = chosenState[ 1 ];

		var chosenInfoState = useState( flow.chosen || {} );
		var chosenInfo = chosenInfoState[ 0 ];
		var setChosenInfo = chosenInfoState[ 1 ];

		// A purchase attempt writes the chosen plan right away and the last form
		// right after: either one is enough to offer the way back to the checkout.
		var pendingPurchase = !! (
			( flow.resumed && flow.resumed.product_id ) ||
			( flow.chosen && flow.chosen.product_id )
		);
		var resumeState = useState( pendingPurchase );
		var resumed = resumeState[ 0 ];
		var setResumed = resumeState[ 1 ];

		var resumeStepState = useState( false );
		var resumeAtLink = resumeStepState[ 0 ];
		var setResumeAtLink = resumeStepState[ 1 ];

		// The switch only reveals the cards; the chosen plan stays stored.
		var showState = useState( false );
		var showPlans = showState[ 0 ];
		var setShowPlans = showState[ 1 ];

		if ( ! plans.length ) {
			return null;
		}

		return el(
			'div',
			{ className: 'wcfa-block-smtp__plans', ref: rootRef },
			el( 'p', { className: 'wcfa-block-smtp__plans-title' }, t.plansTitle ),
			el( 'p', { className: 'wcfa-block-smtp__plans-sub' }, t.plansSub || '' ),
			el( 'p', { className: 'wcfa-block-smtp__plans-desc' }, t.plansDesc ),
			chosen &&
				el(
					'div',
					{ className: 'wcfa-block-smtp__detail', 'data-wcfa-plan-chosen': '1' },
					el(
						'span',
						{ className: 'wcfa-block-smtp__detail-name' },
						( t.chosenPlan || '' ) +
							( ( function () {
								var found = plans.filter( function ( plan ) {
									return String( plan.product_id || '' ) === String( chosen );
								} );

								return found.length ? ': ' + ( found[ 0 ].name || found[ 0 ].badge || '' ) : '';
							} )() )
					),
					el(
						'a',
						{
							className: 'wcfa-block-smtp__detail-link',
							href: flow.detailsUrl || 'https://cliente.linknacional.com.br/',
							target: '_blank',
							rel: 'noopener noreferrer',
							'data-wcfa-plan-details': '1',
						},
						t.viewDetails || ''
					),
					el( 'span', { className: 'wcfa-block-smtp__sep', 'aria-hidden': 'true' }, '|' ),
					el(
						'button',
						{
							type: 'button',
							className: 'wcfa-block-smtp__switch',
							'data-wcfa-plan-switch': '1',
							onClick: function () {
								setShowPlans( ! showPlans );
							},
						},
						showPlans ? ( t.switchPlansHide || '' ) : ( t.switchPlans || '' )
					),
					resumed && ! props.credentialsFilled && el( 'span', { className: 'wcfa-block-smtp__sep', 'data-wcfa-plan-finish-sep': '1', 'aria-hidden': 'true' }, '|' ),
					resumed && ! props.credentialsFilled && el(
						'button',
						{
							type: 'button',
							className: 'wcfa-block-smtp__switch',
							'data-wcfa-plan-finish-order': '1',
							onClick: function () {
								setResumeAtLink( true );
								setActive( chosen || String( ( flow.resumed && flow.resumed.product_id ) || '' ) );
							},
						},
						t.finishOrder || ''
					),
					el(
						'div',
						{ className: 'wcfa-block-smtp__fields' },
						( function () {
							var countries = flow.countries || {};
							var code = String( chosenInfo.country || '' ).toUpperCase();

							var label = flow.i18n || {};

							return [
								[ 'chosen-firstname', label.labelFirstName, chosenInfo.firstname ],
								[ 'chosen-lastname', label.labelLastName, chosenInfo.lastname ],
								[ 'chosen-email', label.labelEmail, chosenInfo.email ],
								[ 'chosen-domain', label.labelDomain, chosenInfo.domain ],
								[ 'chosen-country', label.labelCountry, countries[ code ] || code ],
							].map( function ( row ) {
								return el(
									'div',
									{ key: row[ 0 ], className: 'wcfa-block-smtp__field' },
									el( 'span', { className: 'wcfa-block-smtp__field-label' }, String( row[ 1 ] || '' ) ),
									el(
										'span',
										{ className: 'wcfa-block-smtp__field-value', 'data-field': row[ 0 ] },
										String( row[ 2 ] || '' )
									)
								);
							} );
						} )()
					)
				),
			( ! chosen || showPlans ) &&
			el(
				'div',
				{ className: 'wcfa-block-smtp__plan-grid' },
				plans.map( function ( plan, i ) {
					return el(
						'div',
						{
							key: i,
							className: 'wcfa-block-smtp__plan' + ( plan.featured ? ' is-featured' : '' ),
						},
						el( 'span', { className: 'wcfa-block-smtp__plan-badge' }, plan.badge || plan.name ),
						el(
							'p',
							{ className: 'wcfa-block-smtp__plan-volume' },
							plan.volume,
							el( 'span', null, ' ' + ( t.perMonthMail || '' ) )
						),
						el(
							'p',
							{ className: 'wcfa-block-smtp__plan-price' },
							plan.price,
							el( 'span', null, ' ' + ( t.perMonth || '' ) )
						),
						// Same feature list the admin screen shows: without it the two
						// sides look like different products.
						( plan.feats || [] ).length > 0 &&
							el(
								'ul',
								{ className: 'wcfa-block-smtp__plan-features' },
								plan.feats.map( function ( feature, j ) {
									return el( 'li', { key: j }, feature );
								} )
							),
						el(
							'button',
							{
								type: 'button',
								className: 'wcfa-block-smtp__plan-cta',
								'data-wcfa-plan-cta': '1',
								'data-plan-id': String( plan.product_id || '' ),
								onClick: function () {
									setActive( String( plan.product_id || '' ) );
								},
							},
							t.choosePlan
						)
					);
				} )
			),
			el( 'p', { className: 'wcfa-block-smtp__plans-note' }, t.plansNote ),
			active &&
				el( PlanCheckoutModal, {
					planId: active,
					planName: ( function () {
						var chosen = plans.filter( function ( plan ) {
							return String( plan.product_id || '' ) === String( active );
						} );

						return chosen.length ? chosen[ 0 ].name || chosen[ 0 ].badge || '' : '';
					} )(),
					resume: resumeAtLink,
					onStarted: function ( productId, info ) {
						setChosen( String( productId || '' ) );
						setChosenInfo( info || {} );
						setResumed( true );
					},
					onClose: function () {
						setActive( null );
						setResumeAtLink( false );
					},
				} )
		);
	}

	/**
	 * The delivery dialog: the same settings as the plugin's own screen, but for
	 * the code flow of this page.
	 *
	 * @param {Object}   props         Component props.
	 * @param {Function} props.onClose Closes the dialog.
	 * @return {Element} The dialog.
	 */
	function DeliveryModal( props ) {
		var data = delivery();
		var t = data.i18n || {};
		var base = data.values || {};
		var foreign = data.externalSmtp || {};
		var flow = data.planCheckout || {};
		// A purchase attempt already happened: the credentials come from the
		// plan, so the fields open and the link to the plans steps out.
		var hasChosen = !! ( flow.chosen && flow.chosen.product_id );

		var form = useState( {
			delivery: base.delivery || 'php',
			source: base.source || 'external',
			host: base.host || '',
			user: base.user || '',
			password: '',
			port: base.port || '587',
		} );
		var values = form[ 0 ];
		var setForm = form[ 1 ];

		var notice = useState( '' );
		var message = notice[ 0 ];
		var setMessage = notice[ 1 ];

		var busy = useState( '' );
		var pending = busy[ 0 ];
		var setPending = busy[ 1 ];


		function change( key, value ) {
			var patch = {};

			patch[ key ] = value;

			setForm( Object.assign( {}, values, patch ) );
		}

		/**
		 * Saves the form; `onDone` runs only after a successful save.
		 *
		 * @param {Function} onDone Continuation.
		 */
		function save( onDone ) {
			if ( ! data.canSave ) {
				return;
			}

			var settings = {};

			Object.keys( DELIVERY_KEYS ).forEach( function ( key ) {
				// An empty password keeps the stored one (it is never sent back here).
				if ( 'password' === key && '' === values[ key ] ) {
					return;
				}

				settings[ DELIVERY_KEYS[ key ] ] = values[ key ];
			} );

			var body = new FormData();

			body.append( 'action', data.saveAction );
			body.append( '_ajax_nonce', data.saveNonce );
			body.append( 'settings', JSON.stringify( settings ) );

			setPending( 'save' );
			setMessage( '' );

			postAction( data.ajaxUrl, body, function ( response ) {
				setPending( '' );

				if ( ! response || ! response.success ) {
					setMessage( ( response && response.data && response.data.message ) || t.error );

					return;
				}

				setMessage( t.saved );

				if ( onDone ) {
					onDone();
				}
			} );
		}

		/**
		 * Saves first, then sends the test: the test uses what is stored, so
		 * testing an unsaved form would report on the previous settings.
		 */
		function test() {
			save( function () {
				var body = new FormData();

				body.append( 'action', data.testAction );
				body.append( '_ajax_nonce', data.testNonce );

				setPending( 'test' );

				postAction( data.ajaxUrl, body, function ( response ) {
					setPending( '' );
					setMessage( ( response && response.data && response.data.message ) || t.error );
				} );
			} );
		}


		var isSmtp = 'smtp' === values.delivery;
		var isCloud = 'cloud' === values.source;

		var credentialsFilled = !! String( values.host || '' ).trim() && !! String( values.user || '' ).trim() && ( !! String( values.password || '' ).trim() || !! data.hasPassword );

		// Another SMTP plugin already delivers the site's mail: both delivery
		// cards stay selectable, and the notice takes the place of the native
		// warning and of the fields/plans.
		var foreignActive = !! foreign.active;

		var choices = [
			[ 'php', t.phpLabel, t.phpDesc ],
			[ 'smtp', t.smtpLabel, t.smtpDesc ],
		];

		return el(
			components.Modal,
			{
				title: t.modalTitle,
				onRequestClose: props.onClose,
				className: 'wcfa-block-smtp__modal',
			},
			el( 'p', { className: 'wcfa-block-smtp__desc' }, t.modalDesc ),
			el(
				'div',
				{ className: 'wcfa-block-smtp__choices' },
				choices.map( function ( choice ) {
					var on = values.delivery === choice[ 0 ];

					return el(
						'label',
						{
							key: choice[ 0 ],
							className: 'wcfa-block-smtp__choice' + ( on ? ' is-selected' : '' ),
						},
						el( 'input', {
							type: 'radio',
							name: 'wcfa-block-delivery',
							checked: on,
							onChange: function () {
								change( 'delivery', choice[ 0 ] );
							},
						} ),
						el( 'span', { className: 'wcfa-block-smtp__choice-title' }, choice[ 1 ] ),
						el( 'span', { className: 'wcfa-block-smtp__choice-desc' }, choice[ 2 ] )
					);
				} )
			),
			! isSmtp &&
				el(
					'p',
					{ className: 'wcfa-block-smtp__warning' },
					el( 'strong', null, t.warningTitle ),
					' ',
					t.warning
				),
			isSmtp &&
				el(
					'div',
					{ className: 'wcfa-block-smtp__source' },
					el( 'p', { className: 'wcfa-block-smtp__source-title' }, t.sourceTitle || '' ),
					el( 'p', { className: 'wcfa-block-smtp__source-desc' }, t.sourceDesc || '' ),
					[
						[ 'external', t.sourceExternal, t.sourceExternalDesc ],
						[ 'cloud', t.sourceCloud, t.sourceCloudDesc ],
					].map( function ( option ) {
						var on = values.source === option[ 0 ];

						return el(
							'label',
							{ key: option[ 0 ], className: 'wcfa-block-smtp__source-option' + ( on ? ' is-selected' : '' ) },
							el( 'input', {
								type: 'radio',
								name: 'wcfa-block-source',
								checked: on,
								onChange: function () {
									change( 'source', option[ 0 ] );
								},
							} ),
							el( 'span', null, option[ 1 ] ),
							el( 'span', { className: 'wcfa-block-smtp__source-option-desc' }, option[ 2 ] || '' )
						);
					} ),
					isCloud && ! hasChosen &&
						el(
							components.Button,
							{
								variant: 'secondary',
								className: 'wcfa-block-smtp__details',
								onClick: function () {
									var target = document.querySelector( '.wcfa-block-smtp__plans' );

									if ( target ) {
										target.scrollIntoView( { behavior: 'smooth', block: 'start' } );
									}
								},
							},
							t.viewDetails || ''
						)
				),
			// The external SMTP notice is its own card, like the PHP warning: it
			// takes the place of the credentials on the External origin.
			isSmtp && foreignActive && ! isCloud &&
				el(
					'div',
					{ className: 'wcfa-block-smtp__foreign' },
					el( 'strong', null, foreign.title || t.externalTitle || '' ),
					' ',
					foreign.text || t.externalText || ''
				),
			isSmtp && isCloud && hasChosen &&
				el(
					'div',
					{ className: 'wcfa-block-smtp__form' },
					el(
						'div',
						{ className: 'wcfa-block-smtp__grid' },
						el( DeliveryField, {
							label: t.host,
							value: values.host,
							placeholder: 'smtp.linknacional.com.br',
							onChange: function ( v ) {
								change( 'host', v );
							},
						} ),
						el( DeliveryField, {
							label: t.user,
							value: values.user,
							placeholder: 'usuario@seudominio.com',
							onChange: function ( v ) {
								change( 'user', v );
							},
						} ),
						el( DeliveryField, {
							label: t.password,
							type: 'password',
							value: values.password,
							placeholder: data.hasPassword ? '••••••••' : '',
							onChange: function ( v ) {
								change( 'password', v );
							},
						} ),
						el( DeliveryField, {
							label: t.port,
							type: 'number',
							value: values.port,
							placeholder: '587',
							onChange: function ( v ) {
								change( 'port', v );
							},
						} )
					),
					data.hasPassword && el( 'p', { className: 'wcfa-block-smtp__hint' }, t.passwordKept ),
					el(
						components.Button,
						{
							variant: 'secondary',
							className: 'wcfa-block-smtp__test',
							disabled: !! pending || ! data.canSave,
							onClick: test,
						},
						'test' === pending ? t.testing : t.test
					)
				),
			isSmtp && isCloud && el( DeliveryPlans, { plans: data.plans, texts: t, credentialsFilled: credentialsFilled } ),
			message && el( 'p', { className: 'wcfa-block-smtp__message' }, message ),
			! data.canSave && el( 'p', { className: 'wcfa-block-smtp__hint' }, t.noPermission ),
			el(
				'div',
				{ className: 'wcfa-block-smtp__actions' },
				el(
						components.Button,
						{
							variant: 'primary',
							disabled: !! pending || ! data.canSave,
							onClick: function () {
								save();
							},
						},
						'save' === pending ? t.saving : t.save
					),
				el( components.Button, { variant: 'tertiary', onClick: props.onClose }, t.cancel )
			)
		);
	}

	/**
	 * The delivery section in the block's sidebar, above the Layout panel.
	 *
	 * It shows only the current state and the way in: the settings themselves are
	 * in the dialog, which keeps the narrow sidebar readable.
	 *
	 * @return {Element} The section.
	 */
	function DeliveryPanel() {
		var data = delivery();
		var flow = data.planCheckout || {};
		var t = data.i18n || {};
		var initial = data.values || {};

		var postId = useSelect( function ( select ) {
			var editor = select( 'core/editor' );

			return editor && editor.getCurrentPostId ? editor.getCurrentPostId() || 0 : 0;
		}, [] );
		var watchContext = String( postId || '' );

		var saved = useState( initial );
		var values = saved[ 0 ];
		var setValues = saved[ 1 ];

		var open = useState( false );
		var isOpen = open[ 0 ];
		var setOpen = open[ 1 ];

		// A refresh resumes the watch only on the page that started it; the
		// flag on the server lasts five minutes and scopes the polling.
		wp.element.useEffect(
			function () {
				var timer = null;

				function poll() {
					watchRequest( flow, watchContext, false, function ( state ) {
						if ( ! state ) {
							return;
						}

						if ( state.done && state.values ) {
							setValues( state.values );
						}

						// The watch runs only while the server says it is active: once
						// it is delivered or expired the polling stops, or the editor
						// would keep asking every few seconds forever.
						if ( state.active ) {
							if ( ! timer ) {
								timer = window.setInterval( poll, flow.watchInterval || 10000 );
							}

							return;
						}

						if ( timer ) {
							window.clearInterval( timer );
							timer = null;
						}
					} );
				}

				poll();

				return function () {
					if ( timer ) {
						window.clearInterval( timer );
					}
				};
			},
			[]
		);

		var isSmtp = 'smtp' === values.delivery;
		var isCloud = 'cloud' === values.source;

		return el(
			components.PanelBody,
			{
				title: t.panelTitle,
				initialOpen: true,
				className: 'wcfa-block-smtp',
			},
			el(
				'div',
				{ className: 'wcfa-block-smtp__status' + ( isSmtp ? ' is-on' : '' ) },
				el( 'p', { className: 'wcfa-block-smtp__status-title' }, isSmtp ? t.readyTitle : t.noSmtpTitle ),
				el( 'p', { className: 'wcfa-block-smtp__status-text' }, isSmtp ? values.host || '' : t.noSmtpText )
			),
			el(
				components.Button,
				{
					variant: 'primary',
					className: 'wcfa-block-smtp__open',
					onClick: function () {
						setOpen( true );
					},
				},
				t.viewPlans
			),
			isOpen &&
				el( DeliveryModal, {
					onClose: function () {
						setOpen( false );
					},
				} )
		);
	}

	/**
	 * Registers this plugin's controls in the editor.
	 *
	 * Three fills, each into the slot the block declares: the store login page
	 * switch (under the block's "Show" field), the "My account" shortcut (under
	 * the redirect field) and the page's code settings (below the Layout panel).
	 * There is no sidebar of its own — everything it shows belongs to those
	 * places, and a second sidebar would be an empty copy of them.
	 *
	 * @return {Element} The plugin content.
	 */
	function render() {
		return el(
			Fragment,
			null,
			el( components.Fill, { name: LOGIN_PAGE_SLOT }, function () {
				return el( LoginPageControl, null );
			} ),
			el( components.Fill, { name: SLOT_NAME }, function ( fillProps ) {
				return el( PagePanel, fillProps || {} );
			} ),
			el( components.Fill, { name: REDIRECT_SLOT }, function () {
				return el( RedirectFill, null );
			} ),
			el( components.Fill, { name: SMTP_SLOT }, function () {
				return el( DeliveryPanel, null );
			} )
		);
	}

	wp.plugins.registerPlugin( 'wc-force-auth-block-panel', { render: render } );
} )( window.wp );
