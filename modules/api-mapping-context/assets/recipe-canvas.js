( function ( root, factory ) {
	'use strict';
	var api = factory();
	if ( typeof module === 'object' && module.exports ) { module.exports = api; }
	else if ( root && root.document ) { api.mount( root, root.document, root.NovaRecipeCanvas ); }
}( typeof window !== 'undefined' ? window : this, function () {
	'use strict';
	var uuid = /^[a-f0-9]{8}-[a-f0-9]{4}-[1-8][a-f0-9]{3}-[89ab][a-f0-9]{3}-[a-f0-9]{12}$/i;
	var safeId = /^[a-zA-Z0-9_-]{1,160}$/;
	var consent = '#onetrust-banner-sdk,.onetrust-pc-dark-filter,#CybotCookiebotDialog,#CybotCookiebotDialogBodyUnderlay,.cmplz-cookiebanner,.cmplz-soft-cookiewall,#cookie-law-info-bar,.cli-popupbar-overlay,#cookie-notice,#moove_gdpr_cookie_info_bar,.gdpr_lightbox,.cky-consent-container,.cky-overlay,#cookiebanner';
	function validConfig( config ) {
		if ( ! config || ! Number.isSafeInteger( config.referenceId ) || config.referenceId < 1 || ! [ 'post', 'term' ].includes( config.referenceType ) || ! uuid.test( config.sessionId || '' ) || ! /^[a-f0-9]{64}$/.test( config.digest || '' ) ) { return false; }
		try { var origin = new URL( config.parentOrigin ); return [ 'http:', 'https:' ].includes( origin.protocol ) && origin.origin === config.parentOrigin && ! origin.username && ! origin.password; } catch ( error ) { return false; }
	}
	function validMessage( event, parent, config ) {
		var data = event && event.data;
		return !! ( event && event.source === parent && event.origin === config.parentOrigin && data && data.source === 'nova-recipe-admin' && data.sessionId === config.sessionId && data.digest === config.digest && data.referenceId === config.referenceId && data.referenceType === config.referenceType );
	}
	function normalizeItems( items, config, containers ) {
		if ( ! Array.isArray( items ) || items.length > 2000 ) { return []; }
		var seen = new Set(), out = [];
		items.forEach( function ( item ) {
			var id = item && ( containers ? item.container_id || item.field_id : item.field_id );
			if ( ! item || typeof id !== 'string' || ! safeId.test( id ) || seen.has( id ) || typeof item.target !== 'string' || ! item.target.startsWith( '/' ) || item.target.length > 1200 || ! item.locator || item.locator.reference_id !== config.referenceId ) { return; }
			seen.add( id ); out.push( { id: id, target: item.target, label: typeof item.label === 'string' ? item.label.slice( 0, 200 ) : id, writable: item.writable === true, assigned: item.assigned === true, omitted: item.omitted === true, locator: item.locator, current_value: typeof item.current_value === 'string' ? item.current_value : typeof item.value === 'string' ? item.value : '' } );
		} ); return out;
	}
	function unique( document, selector ) { var nodes = document.querySelectorAll( selector ); return nodes.length === 1 ? nodes[0] : null; }
	function controlPath( locator ) { var path = Array.isArray( locator.control_path ) ? locator.control_path.join( '.' ) : String( locator.control_path || '' ); return path.replace( /^\/?(?:settings|core)\//, '' ).replace( /\//g, '.' ).replace( /^settings\./, '' ); }
	function mediaUrl( value, base ) { if ( typeof value !== 'string' || ! value.trim() ) { return ''; } try { var url = new URL( value, base ); return url.protocol === 'https:' && ! url.username && ! url.password ? url.href : /^data:image\/(?:png|jpeg|gif|webp|avif);base64,/i.test( value ) ? value : ''; } catch ( error ) { return ''; } }
	// The canvas deliberately disables theme scripts. Release only a viewport-sized
	// main-content scroll shell, never menus, hidden responsive variants or widgets.
	function prepareStaticLayout( win, document ) {
		if ( ! win.getComputedStyle ) { return 0; }
		var changed = 0, excluded = 'nav,header,footer,[role="navigation"],[role="dialog"],[hidden],[aria-hidden="true"]';
		// Divi Theme Builder templates render the post inside #main-content without a main, article or .entry-content.
		document.querySelectorAll( 'main,[role="main"],#main,.main,#primary,.site-content,article,.entry-content,.wp-block-post-content,#main-content,.et-l--body,#ajax-content-wrap .container-wrap .main-content,#page-header-wrap,[data-elementor-type="wp-page"],[data-elementor-type="wp-post"],[data-elementor-type="single-page"],[data-elementor-type="single-post"]' ).forEach( function ( main ) {
			if ( main.closest( excluded ) ) { return; }
			for ( var ancestor = main; ancestor && ancestor !== document.documentElement; ancestor = ancestor.parentElement ) {
				var ancestorStyle = win.getComputedStyle( ancestor );
				if ( ancestorStyle.display === 'none' || ancestorStyle.visibility === 'hidden' ) { return; }
			}
			for ( var node = main; node && node !== document.documentElement; node = node.parentElement ) {
				var style = win.getComputedStyle( node ), rect = node.getBoundingClientRect();
				if ( node.closest( excluded ) || style.display === 'none' || style.visibility === 'hidden' ) { break; }
				if ( ! [ 'fixed', 'absolute' ].includes( style.position ) || ! [ 'hidden', 'clip' ].includes( style.overflowY || style.overflow ) || rect.width < win.innerWidth * 0.8 || rect.height < win.innerHeight * 0.8 || node.scrollHeight <= node.clientHeight + 16 ) { continue; }
				[ [ 'position', 'relative' ], [ 'height', 'auto' ], [ 'max-height', 'none' ], [ 'overflow', 'visible' ], [ 'transform', 'none' ], [ 'top', 'auto' ] ].forEach( function ( rule ) { node.style.setProperty( rule[0], rule[1], 'important' ); } );
				document.documentElement.style.setProperty( 'overflow-y', 'auto', 'important' ); document.body.style.setProperty( 'overflow-y', 'auto', 'important' ); changed++;
			}
			changed += hydrateLazyMedia( main, document, excluded );
            // Nectar Slider's loader never completes without theme scripts. Keep one real
            // slide visible in this read-only canvas; do not flatten or rewrite shared slides.
            main.querySelectorAll( '.nectar-slider-wrap' ).forEach( function ( slider ) {
                if ( slider.closest( excluded + ',#footer-outer,#header-outer' ) || slider.getAttribute( 'data-nova-static-slider' ) === '1' ) { return; }
                var container = unique( slider, '.swiper-container' ), track = container && unique( container, '.swiper-wrapper' );
                var slides = track && Array.from( track.children ).filter( function ( node ) { return node.classList.contains( 'swiper-slide' ) && ! node.classList.contains( 'swiper-slide-duplicate' ); } );
                if ( ! slides || ! slides.length ) { return; }
                slider.setAttribute( 'data-nova-static-slider', '1' ); slides[0].setAttribute( 'data-nova-static-slide', '1' );
                slider.setAttribute( 'aria-label', 'Static Nectar Slider preview: first slide' );
                container.style.setProperty( 'height', Math.max( 200, Math.min( 1200, Number( container.getAttribute( 'data-height' ) ) || 400 ) ) + 'px', 'important' ); changed++;
            } );
			// Builders and themes hide entrance-animated content until their scripts run; those scripts are disabled here.
			var animated = new Set( main.querySelectorAll( reveal ) );
			var candidates = new Set( Array.from( animated ).concat( Array.from( main.querySelectorAll( 'h1,h2,h3,h4,h5,h6,p,[class*="text"]' ) ) ) );
			candidates.forEach( function ( item ) {
				// Only carousels inside the content count; themes also put words like "slider" in body classes.
				var inSlider = function ( node ) { var slider = node.closest( sliders ); return !! slider && slider !== main && main.contains( slider ); };
				if ( item.closest( excluded ) || inSlider( item ) || item.getAttribute( 'data-nova-static-reveal' ) === '1' ) { return; }
				for ( var parent = item.parentElement; parent && parent !== main; parent = parent.parentElement ) {
					var parentStyle = win.getComputedStyle( parent ); if ( parentStyle.display === 'none' || parentStyle.visibility === 'hidden' ) { return; }
				}
				var style = win.getComputedStyle( item );
				// Some themes name their scroll-revealed text by content, with no
				// animation class. Require a sized, transitioned, translated element.
				if ( ! animated.has( item ) && ( style.opacity !== '0' || ! style.transform || style.transform === 'none' || ! String( style.transitionDuration || '' ).split( ',' ).some( function ( duration ) { return parseFloat( duration ) > 0; } ) || ! item.getBoundingClientRect().height ) ) { return; }
				if ( style.display === 'none' || ( style.opacity !== '0' && style.visibility !== 'hidden' ) ) { return; }
				var show = function ( node ) { node.setAttribute( 'data-nova-static-reveal', '1' ); [ [ 'opacity', '1' ], [ 'visibility', 'visible' ], [ 'transform', 'none' ], [ 'animation', 'none' ], [ 'transition', 'none' ] ].forEach( function ( rule ) { node.style.setProperty( rule[0], rule[1], 'important' ); } ); changed++; };
				show( item );
				// Animation wrappers around the element are transparent until the same scripts run.
				for ( var wrapper = item.parentElement; wrapper && wrapper !== main; wrapper = wrapper.parentElement ) {
					if ( wrapper.getAttribute( 'data-nova-static-reveal' ) !== '1' && ! inSlider( wrapper ) && win.getComputedStyle( wrapper ).opacity === '0' ) { show( wrapper ); }
				}
			} );
		} );
		return changed;
	}
	var reveal = '[data-scroll],[data-aos],.wow,[data-animation],[data-animation-type],[data-animationtype],[data-animation_type],[class*="invisible"],[data-animate],[data-reveal],[data-sal],[data-sr],[class*="anim"],[class*="reveal"],[class*="fade"],[class*="appear"],[class*="lazy"]';
	var sliders = '.swiper,.swiper-container,.slick-track,.owl-stage,.flickity-slider,[class*="carousel"],[class*="slider"]';
	var lazySources = [ 'data-src', 'data-lazy-src', 'data-original', 'data-lazy', 'data-ll-src', 'data-nectar-img-src' ];
	var lazySourceSets = [ 'data-srcset', 'data-lazy-srcset', 'data-nectar-img-srcset' ];
	var lazyBackgrounds = [ 'data-bg', 'data-bg-image', 'data-background', 'data-background-image', 'data-nectar-img-src', 'data-img' ];
	// Lazy loaders keep the real image in a data attribute and swap it in with a script. Show the real image.
	function hydrateLazyMedia( root, document, excluded ) {
		var changed = 0, base = document.baseURI || '';
		root.querySelectorAll( 'img' ).forEach( function ( image ) {
			if ( image.closest( excluded ) || image.getAttribute( 'data-nova-static-media' ) === '1' ) { return; }
			var current = image.getAttribute( 'src' ) || '', placeholder = ! current.trim() || /^data:/i.test( current ) || /(?:blank|placeholder|spacer|lazy)[^/]*\.(?:gif|png|svg)(?:$|\?)/i.test( current ), source = '';
			if ( ! placeholder ) { return; }
			lazySources.some( function ( name ) { source = mediaUrl( image.getAttribute( name ), base ); return !! source; } );
			if ( ! source || /^data:/i.test( source ) ) { return; }
			image.setAttribute( 'data-nova-static-media', '1' ); image.setAttribute( 'src', source ); changed++;
            // Rocket's no-script CSS hides this attribute even after the preview restores src.
            if ( image.closest( '.brz-picture' ) && mediaUrl( image.getAttribute( 'data-lazy-src' ), base ) === source ) { image.removeAttribute( 'data-lazy-src' ); }
			var set = ''; lazySourceSets.some( function ( name ) { set = image.getAttribute( name ) || ''; return !! set; } );
			if ( set && /^(?:\s*https:\/\/[^\s,]+(?:\s+\d+(?:\.\d+)?[wx])?\s*)(?:,\s*https:\/\/[^\s,]+(?:\s+\d+(?:\.\d+)?[wx])?\s*)*$/.test( set ) ) { image.setAttribute( 'srcset', set ); } else if ( /^data:/i.test( image.getAttribute( 'srcset' ) || '' ) ) { image.removeAttribute( 'srcset' ); }
		} );
		root.querySelectorAll( lazyBackgrounds.map( function ( name ) { return ':not(img)[' + name + ']'; } ).join( ',' ) ).forEach( function ( element ) {
			if ( element.closest( excluded ) || element.getAttribute( 'data-nova-static-media' ) === '1' ) { return; }
            // Some lazy loaders reserve space with an empty SVG while their script loads the photo.
            var background = element.style.backgroundImage || '';
            if ( background && background !== 'none' ) {
                var svg = /^url\(\s*(["']?)data:image\/svg\+xml,([^"'()]+)\1\s*\)$/i.exec( background );
                if ( ! svg ) { return; }
                try {
                    if ( ! /^\s*<svg(?:\s+(?:xmlns|viewBox|width|height)\s*=\s*(?:"[^"<>]*"|'[^'<>]*'))*\s*(?:\/\s*>|>\s*<\/svg>)\s*$/i.test( decodeURIComponent( svg[2] ) ) ) { return; }
                } catch ( error ) { return; }
            }
			var source = ''; lazyBackgrounds.some( function ( name ) { source = mediaUrl( element.getAttribute( name ), base ); return !! source; } );
			if ( ! source || /^data:/i.test( source ) ) { return; }
			// An empty image layer is sized by the disabled script; paint its sized container instead.
			var target = element;
			if ( ! element.children.length && ! element.textContent.trim() && element.getBoundingClientRect && ! element.getBoundingClientRect().height ) {
				for ( var parent = element.parentElement; parent && parent !== root.parentElement; parent = parent.parentElement ) { if ( parent.getBoundingClientRect().height ) { target = parent; break; } }
			}
			element.setAttribute( 'data-nova-static-media', '1' ); target.style.setProperty( 'background-image', 'url(' + JSON.stringify( source ) + ')' );
			if ( target !== element ) { target.style.setProperty( 'background-size', 'cover' ); target.style.setProperty( 'background-position', 'center' ); }
			changed++;
		} );
		return changed;
	}
	function prepareMedia( document, config, fields ) {
		var scope = unique( document, '[data-elementor-id="' + config.referenceId + '"]' ); if ( ! scope ) { return; } fields = fields || [];
		// All answer panels must be selectable while native accordion scripts are disabled.
		scope.querySelectorAll( 'details.e-n-accordion-item' ).forEach( function ( details ) {
			if ( ! details.closest( '[data-widget_type="nested-accordion.default"]' ) ) { return; }
			details.open = true;
			var summary = details.querySelector( 'summary' ); if ( summary ) { summary.setAttribute( 'aria-expanded', 'true' ); }
		} );
		function nativeValue( owner, type, control ) { var id = owner.getAttribute( 'data-id' ); if ( ! safeId.test( id || '' ) || unique( scope, '[data-id="' + id + '"]' ) !== owner ) { return null; } return fields.find( function ( item ) { return item.writable && item.locator.strategy === 'elementor' && item.locator.reference_id === config.referenceId && item.locator.node_id === id && item.locator.element_type === type && controlPath( item.locator ) === control; } ); }
        fields.forEach( function ( item ) {
            var locator = item.locator;
            if ( ! locator || locator.strategy !== 'elementor' || locator.reference_id !== config.referenceId ||
                ! [ 'html', 'code-highlight', 'shortcode' ].includes( locator.element_type ) || controlPath( locator ) || ! safeId.test( locator.node_id ) ) { return; }
            var owner = unique( scope, '[data-id="' + locator.node_id + '"]' );
            if ( ! owner || owner.querySelector( '.nrc-widget-placeholder' ) || owner.getBoundingClientRect().height > 2 ) { return; }
            var placeholder = document.createElement( 'span' );
            placeholder.className = 'nrc-widget-placeholder';
            placeholder.textContent = item.label;
            owner.appendChild( placeholder );
        } );
		scope.querySelectorAll( '[data-widget_type="google_maps.default"]' ).forEach( function ( owner ) {
			var id = owner.getAttribute( 'data-id' ); if ( ! safeId.test( id || '' ) || unique( scope, '[data-id="' + id + '"]' ) !== owner ) { return; }
			var frame = unique( owner, 'iframe' ), field = nativeValue( owner, 'google_maps', 'address' ), placeholder = unique( owner, '.nrc-map-placeholder' ), address = field ? field.current_value : frame && ( frame.getAttribute( 'title' ) || frame.getAttribute( 'aria-label' ) ) || '';
			if ( placeholder ) { if ( field || frame ) { var text = unique( placeholder, '.nrc-map-address' ), next = address || 'No location set', accessible = 'Google Maps location: ' + ( address || 'Not set' ); if ( text && text.textContent !== next ) { text.textContent = next; } if ( placeholder.getAttribute( 'aria-label' ) !== accessible ) { placeholder.setAttribute( 'aria-label', accessible ); } } return; }
			if ( ! frame && ! field ) { return; } placeholder = document.createElement( 'div' ); placeholder.className = 'nrc-map-placeholder'; placeholder.setAttribute( 'role', 'img' ); placeholder.setAttribute( 'aria-label', 'Google Maps location: ' + ( address || 'Not set' ) ); var heading = document.createElement( 'strong' ); heading.textContent = 'Google Maps'; var location = document.createElement( 'p' ); location.className = 'nrc-map-address'; location.textContent = address || 'No location set'; var note = document.createElement( 'p' ); note.textContent = 'Map preview paused. Select this block to map its location.'; placeholder.appendChild( heading ); placeholder.appendChild( location ); placeholder.appendChild( note ); var height = frame && frame.getClientRects()[0]; placeholder.style.minHeight = Math.max( 180, Math.min( 900, height && height.height || 200 ) ) + 'px';
			if ( frame ) { frame.parentElement.replaceChild( placeholder, frame ); } else { ( unique( owner, '.elementor-custom-embed' ) || owner ).appendChild( placeholder ); }
		} );
		scope.querySelectorAll( '[data-widget_type="image.default"]' ).forEach( function ( owner ) {
			var field = nativeValue( owner, 'image', 'image.url' ), image = unique( owner, 'img' ); if ( ! image && ! field ) { return; }
			var value = field && field.current_value || image && ( image.getAttribute( 'data-src' ) || image.getAttribute( 'data-lazy-src' ) ), source = mediaUrl( value, document.baseURI || config.parentOrigin ); if ( ! source ) { return; }
			if ( ! image ) { image = document.createElement( 'img' ); ( unique( owner, '.elementor-widget-container' ) || owner ).appendChild( image ); }
			if ( image.getAttribute( 'src' ) !== source ) { image.setAttribute( 'src', source ); if ( image.getAttribute( 'srcset' ) ) { image.removeAttribute( 'srcset' ); } } if ( image.getAttribute( 'loading' ) !== 'eager' ) { image.setAttribute( 'loading', 'eager' ); }
		} );
	}
	function customHtmlTargets( document ) {
		var matches = new Map();
		function add( key, node, range, precision ) {
			if ( /^[a-f0-9]{32}$/.test( key ) ) {
				matches.set( key, matches.has( key ) ? null : { owner: node, node: node, precision: precision || 'field', customHtml: true, range: range } );
			}
		}
		document.querySelectorAll( '[data-nova-preview-fields]' ).forEach( function ( node ) {
			node.getAttribute( 'data-nova-preview-fields' ).split( ' ' ).forEach( function ( key ) { add( key, node, null ); } );
		} );
		document.querySelectorAll( '[data-nova-preview-image-field]' ).forEach( function ( wrapper ) {
            var selector = wrapper.classList.contains( 'wp-block-theme-hero' ) ? '.hero__bg img' : '.wp-block-theme-contact-card__media img';
            var image = unique( wrapper, selector );
            if ( image ) { add( wrapper.getAttribute( 'data-nova-preview-image-field' ), image, null ); }
        } );
        var walker = document.createTreeWalker( document.body, 128 /* SHOW_COMMENT */ ), start;
		while ( ( start = walker.nextNode() ) ) {
			var block = /^nova-preview-block:([a-f0-9]{32})$/.exec( start.data );
			if ( block ) {
				var region = singleBlockRegion( start );
				if ( region ) { add( block[1], region, null, 'region' ); }
				continue;
			}
			var match = /^nova-preview:([a-f0-9]{32})$/.exec( start.data ), text = start.nextSibling;
			if ( ! match || ! text || text.nodeType !== 3 || ! text.nextSibling || text.nextSibling.nodeType !== 8 || text.nextSibling.data !== '/nova-preview' ) { continue; }
			var range = document.createRange(); range.selectNodeContents( text ); add( match[1], text.parentElement, range );
		}
		return matches;
	}
	// Older saved layouts mapped the whole HTML block. Outline it only when one
	// element represents the complete visible region; never guess among siblings.
	function singleBlockRegion( start ) {
		var root = null;
		for ( var node = start.nextSibling; node; node = node.nextSibling ) {
			if ( node.nodeType === 8 ) {
				if ( node.data === '/nova-preview-block' ) { return root; }
				if ( node.data.startsWith( 'nova-preview-block:' ) ) { return null; }
			} else if ( node.nodeType === 3 && node.textContent.trim() ) { return null; }
			else if ( node.nodeType === 1 && ! node.matches( 'style,script,link,meta,template' ) ) {
				if ( root ) { return null; }
				root = node;
			}
		}
		return null;
	}
	// Breadcrumbs repeat the page heading. Exclude their lists and items only: themes sometimes leave a
	// breadcrumb wrapper unclosed, so the browser nests the whole page inside it.
	var outsideContent = 'nav,header,footer,form,[role="navigation"],[role="banner"],[role="contentinfo"],[hidden],[aria-hidden="true"],ol[class*="breadcrumb"],ul[class*="breadcrumb"],li[class*="breadcrumb"],span[class*="breadcrumb"],a[class*="breadcrumb"],p[id*="breadcrumb"]';
	// Compare what a reader sees: WordPress filters may add line breaks between blocks and curl quotes and dashes.
	function normalizeText( text ) {
		return String( text || '' ).replace( /[\u2018\u2019\u201a\u201b\u2032]/g, "'" ).replace( /[\u201c\u201d\u201e\u201f\u2033]/g, '"' ).replace( /[\u2013\u2014]/g, '-' ).replace( /\u2026/g, '...' ).replace( /[\s\u200b]+/g, '' );
	}
	// The same media file in any generated size: "photo-1024x683.jpg", "photo-scaled.jpg" and "photo.jpg" match.
	function mediaStem( value ) {
		var path; try { path = new URL( String( value || '' ).trim(), 'https://media.invalid/' ).pathname; } catch ( error ) { return ''; }
		var name = decodeURIComponent( path.split( '/' ).pop() || '' ).toLowerCase(), stem = name.replace( /\.(?:jpe?g|png|gif|webp|avif|svg)$/, '' );
		if ( stem === name ) { return ''; }
		return stem.replace( /-\d+x\d+$/, '' ).replace( /-(?:scaled|rotated)$/, '' ).replace( /-e\d{10,}$/, '' );
	}
	function contentRoots( document ) {
		var roots = Array.from( document.querySelectorAll( 'main,[role="main"]' ) ).filter( function ( root ) { return ! root.closest( outsideContent ); } );
		roots = roots.filter( function ( root ) { return ! roots.some( function ( other ) { return other !== root && other.contains( root ); } ); } );
		return roots.length ? roots : document.body ? [ document.body ] : [];
	}
	// ACF values are printed by the theme: accept exactly one element showing the value, never a guess among copies.
	function valueMatch( document, locator, excluded, diagnostic ) {
		var roots = contentRoots( document ), matches = []; excluded = excluded || function ( node ) { return node.closest( outsideContent ); };
		if ( typeof locator.media === 'string' ) {
			var stem = mediaStem( locator.media ); if ( ! stem ) { return null; }
			roots.forEach( function ( root ) {
				root.querySelectorAll( 'img,[style*="background-image"]' ).forEach( function ( node ) {
					if ( excluded( node ) || matches.includes( node ) ) { return; }
					var sources = node.tagName === 'IMG' ? [ node.getAttribute( 'src' ) ].concat( String( node.getAttribute( 'srcset' ) || '' ).split( ',' ).map( function ( entry ) { return entry.trim().split( /\s+/ )[0]; } ) ) : [ ( /url\(\s*(['"]?)(.*?)\1\s*\)/.exec( node.getAttribute( 'style' ) || '' ) || [] )[2] ];
					if ( sources.some( function ( source ) { return source && mediaStem( source ) === stem; } ) ) { matches.push( node ); }
				} );
			} );
		} else {
			var expected = normalizeText( locator.text ); if ( expected.length < 3 ) { return null; }
			roots.forEach( function ( root ) {
				root.querySelectorAll( 'h1,h2,h3,h4,h5,h6,p,li,a,button,span,strong,em,b,i,small,blockquote,figcaption,label,summary,dt,dd,td,th,div,section,article,aside' ).forEach( function ( node ) {
					if ( ! matches.includes( node ) && normalizeText( node.textContent ) === expected ) { matches.push( node ); }
				} );
			} );
			// Remove wrappers before excluding content: an outer div must not inherit a related card's text.
			matches = matches.filter( function ( node ) { return ! matches.some( function ( other ) { return other !== node && node.contains( other ); } ); } );
			matches = matches.filter( function ( node ) { return ! excluded( node ); } );
		}
		// Responsive themes print hidden copies for other screen sizes; only a shown element counts.
		var view = document.defaultView;
		if ( view && view.getComputedStyle ) {
			var shown = matches.filter( function ( node ) { return visible( node, view ); } );
			matches = shown.length ? shown : matches.filter( function ( node ) {
				if ( ! node.closest( 'details:not([open])' ) || node.closest( '[hidden],[aria-hidden="true"]' ) ) { return false; }
				for ( var ancestor = node; ancestor; ancestor = ancestor.parentElement ) {
					var style = view.getComputedStyle( ancestor );
					if ( style.display === 'none' || style.visibility === 'hidden' || style.opacity === '0' ) { return false; }
				}
				return true;
			} );
		}
		if ( diagnostic ) { diagnostic.reason = matches.length > 1 ? 'multiple_matches' : 'no_rendered_match'; }
		return matches.length === 1 ? { node: matches[0], owner: matches[0], precision: locator.precision === 'region' ? 'region' : 'field' } : null;
	}
	// The singular post may use a template's ID, while related cards repeat the same excerpt/image.
	// Keep article headers eligible, but never bind a post field to navigation, a sidebar or a post loop.
	var nativeOutsideContent = outsideContent.replace( 'header,', '' ) + ',aside,.site-header,.wp-block-query,.wp-block-post-template,.elementor-widget-posts,.elementor-widget-loop-grid,.elementor-loop-container,.fl-module-post-grid,.fl-module-post-carousel,.fl-module-post-slider,.fl-post-grid-post,.pp-content-post,.pp-content-grid,.et_pb_posts,.related-posts,.related-articles,.yarpp-related,.rp4wp-related-posts';
	function nativeExcluded( node ) {
		if ( node.closest( nativeOutsideContent ) ) { return true; }
		var header = node.closest( 'header' ); return !! header && ! header.closest( 'main,[role="main"],article' );
	}
	function nativeMediaKey( value, base ) {
		try { var url = new URL( value, base ); return [ 'https:', 'http:' ].includes( url.protocol ) && ! url.username && ! url.password ? url.origin + url.pathname.replace( /-\d+x\d+(?=\.[^/.]+$)/, '' ).replace( /-(?:scaled|rotated)(?=\.[^/.]+$)/, '' ) : ''; } catch ( error ) { return ''; }
	}
	function nativeFeatured( document, locator ) {
		var key = locator.media ? nativeMediaKey( locator.media, document.baseURI ) : '', attachment = Number.isSafeInteger( locator.attachment_id ) && locator.attachment_id > 0 ? locator.attachment_id : 0, matches = [];
		if ( ! key && ! attachment ) { return null; }
		contentRoots( document ).forEach( function ( root ) {
			root.querySelectorAll( 'img,[style*="background-image"]' ).forEach( function ( node ) {
				if ( node.closest( 'noscript,template' ) || nativeExcluded( node ) || matches.includes( node ) ) { return; }
				var image = node.tagName === 'IMG', ids = image ? String( node.getAttribute( 'class' ) || '' ).match( /\bwp-image-[0-9]+\b/g ) || [] : [];
				// A conflicting native attachment class is stronger evidence than a coincidentally equal URL.
				if ( attachment && ids.length && ! ids.includes( 'wp-image-' + attachment ) ) { return; }
				var sources = image ? [ node.getAttribute( 'src' ) ].concat( lazySources.map( function ( name ) { return node.getAttribute( name ); } ) ) : [ ( /url\(\s*(['"]?)(.*?)\1\s*\)/.exec( node.getAttribute( 'style' ) || '' ) || [] )[2] ];
				if ( image ) { [ 'srcset' ].concat( lazySourceSets ).forEach( function ( name ) { sources = sources.concat( String( node.getAttribute( name ) || '' ).split( ',' ).map( function ( entry ) { return entry.trim().split( /\s+/ )[0]; } ) ); } ); }
				if ( ( attachment && ids.includes( 'wp-image-' + attachment ) ) || ( key && sources.some( function ( source ) { return source && nativeMediaKey( source, document.baseURI ) === key; } ) ) ) { matches.push( node ); }
			} );
		} );
		var view = document.defaultView; if ( view && view.getComputedStyle ) { matches = matches.filter( function ( node ) { return visible( node, view ); } ); }
		return matches.length === 1 ? { node: matches[0], owner: matches[0], precision: 'field' } : null;
	}
	function locate( document, item, config, htmlTargets, diagnostic ) {
		var locator = item && item.locator; if ( ! locator || locator.reference_id !== config.referenceId ) { return null; }
		if ( locator.strategy === 'brizy' ) {
			if ( ! safeId.test( locator.node_id ) || ! Number.isInteger( locator.index ) || locator.index < 0 ) { return null; }
			var widget = unique( document, 'main .brz-root__container [data-brz-custom-id="' + locator.node_id + '"]' );
			if ( ! widget || widget.closest( 'nav,header,footer,aside' ) ) { return null; }
			var part, textRange;
			if ( [ 'paragraph', 'prose', 'list item' ].includes( locator.part ) ) {
				var richText = unique( widget, '[data-brz-translate-text]' );
				var selector = 'paragraph' === locator.part ? 'p,h1,h2,h3,h4,h5,h6' : 'p,h1,h2,h3,h4,h5,h6,li';
				var paragraphs = richText && Array.from( richText.querySelectorAll( selector ) ).filter( function ( p ) { return p.textContent.trim(); } );
				part = paragraphs && paragraphs[locator.index];
				if ( part && normalizeText( part.textContent ) !== normalizeText( item.current_value ) ) { return null; }
			} else if ( locator.part === 'link' ) {
				part = widget.matches( 'a.brz-btn[href]' ) ? widget : null;
			} else if ( locator.part === 'background' ) {
				part = unique( widget, ':scope > .brz-bg > .brz-bg-image' );
			} else if ( locator.part === 'image' ) {
				part = unique( widget, 'picture img' );
			} else if ( locator.part === 'text' || locator.part === 'button' ) {
				var textRoot = unique( widget, '[data-brz-translate-text]' );
				if ( ! textRoot ) { return null; }
				var walker = document.createTreeWalker( textRoot, 4 ), textIndex = 0, leaf;
				while ( ( leaf = walker.nextNode() ) ) {
					if ( ! leaf.textContent.trim() || leaf.parentElement.closest( 'script,style,noscript,textarea' ) ) { continue; }
					if ( textIndex++ === locator.index && leaf.textContent === item.current_value ) {
						part = leaf.parentElement;
						textRange = document.createRange();
						textRange.selectNodeContents( leaf );
						break;
					}
				}
			} else if ( locator.part === 'question' || locator.part === 'answer' ) {
				var group = unique( widget, '.best4u-im-faq' );
				var row = group && group.querySelectorAll( ':scope > .bim-item' )[locator.index];
				part = row && unique( row, ':scope > .bim-' + locator.part );
				if ( part && locator.part === 'answer' && row.classList.contains( 'bim-dropdown' ) ) {
					if ( ! row.classList.contains( 'open' ) ) { row.classList.add( 'open' ); }
					if ( part.style.getPropertyValue( 'max-height' ) !== 'none' ) { part.style.setProperty( 'max-height', 'none', 'important' ); }
				}
			}
			return part ? { node: part, owner: [ 'button','link','background','image' ].includes( locator.part ) ? widget : part, range: textRange, precision: 'field' } : null;
		}
        if ( locator.strategy === 'elementor_article' ) {
            if ( ! safeId.test( locator.node_id ) ) { return null; }
            var page = unique( document, '[data-elementor-id="' + config.referenceId + '"]' );
            var article = page && unique( page, '[data-id="' + locator.node_id + '"][data-widget_type="html.default"]' );
            if ( ! article ) { return null; }
            var matches = [], expected = normalizeText( locator.sample );
            if ( ! expected ) { return null; }
            if ( locator.rich ) {
                matches = Array.from( article.querySelectorAll( 'p' ) ).filter( function ( p ) { return normalizeText( p.textContent ) === expected; } );
            } else {
                var walker = document.createTreeWalker( article, 4 ), textNode;
                while ( ( textNode = walker.nextNode() ) ) {
                    if ( ! textNode.parentElement.closest( 'script,style,form,template,noscript,textarea,iframe,code,pre,select' ) && normalizeText( textNode.nodeValue ) === expected ) { matches.push( textNode ); }
                }
            }
            if ( matches.length !== 1 ) { return null; }
            var hit = matches[0], element = hit.nodeType === 3 ? hit.parentElement : hit;
            var textRange = document.createRange(); textRange.selectNodeContents( hit );
            return { node: element, owner: element, range: textRange, precision: 'field', customHtml: true };
        }
		if ( locator.strategy === 'embedded_article' ) {
			var roots = locator.node_id === 'post' ? contentRoots( document ) :
				( safeId.test( locator.node_id ) ? document.querySelectorAll( '[data-id="' + locator.node_id + '"]' ) : [] );
			var matches = new Set();
			Array.from( roots ).forEach( function ( root ) {
				root.querySelectorAll( 'img' ).forEach( function ( img ) {
					if ( img.getAttribute( 'src' ) === locator.media && ! nativeExcluded( img ) && visible( img, document.defaultView ) ) { matches.add( img ); }
				} );
			} );
			if ( matches.size !== 1 ) { return null; }
			var img = Array.from( matches )[0], lead = img;
			for ( var depth = 1; depth < locator.image_depth && lead.parentElement; depth++ ) { lead = lead.parentElement; }
			var wrapper = lead.parentElement, first = lead.nextElementSibling;
			if ( ! wrapper || wrapper.tagName !== locator.root_tag || wrapper.firstElementChild !== lead ) { return null; }
			// wpautop can wrap the authored spacing in an empty paragraph.
			while ( first && ( first.tagName === 'BR' || ( first.tagName === 'P' && ! first.textContent.trim() && ! first.querySelector( 'img,video,iframe' ) ) ) ) { first = first.nextElementSibling; }
			if ( ! first || first.tagName !== locator.body_tag ) { return null; }
			if ( locator.field === 'article_body' ) {
				var range = document.createRange(); range.setStartBefore( first ); range.setEndAfter( wrapper.lastChild );
				return { node: first, owner: wrapper, range: range, precision: 'region', customHtml: true };
			}
			return { node: img, owner: img, precision: 'field' };
		}
		if ( locator.strategy === 'custom_html' ) { if ( htmlTargets && htmlTargets.has( locator.marker ) ) { return htmlTargets.get( locator.marker ); }
            return locator.fallback ? valueMatch( document, locator.fallback ) : null; }
		if ( locator.strategy === 'value_match' ) {
			if ( locator.node_id === 'halo' ) {
				var sampled = config.haloField && item.id === 'halo_' + config.haloField;
				return valueMatch( document, sampled ? { text: locator.probe_text } : locator, undefined, diagnostic );
			}
			if ( locator.node_id === 'term_field' ) {
				// Category copy must not bind to a product card, native description or sidebar.
				return valueMatch( document, locator, function ( node ) {
					return node.closest( outsideContent + ',.products,.wc-block-product-template,.widget,.woocommerce-breadcrumb,.term-description,.woocommerce-products-header__title,h1' );
				}, diagnostic );
			}
			if ( locator.node_id === 'acf' ) {
				return valueMatch( document, locator, function ( node ) {
					var header = node.closest( 'header' );
					if ( header && header.closest( 'main,article,[role="main"],[data-router-view]' ) ) { return node.closest( nativeOutsideContent ); }
					return node.closest( outsideContent );
				}, diagnostic );
			}
			return valueMatch( document, locator );
		}
		var strategy = locator.strategy, id = String( locator.node_id || '' ), control = controlPath( locator ), owner, selector;
		if ( strategy === 'bricks' && safeId.test( id ) ) {
            var scope = unique( document, '#brx-content' );
            if ( ! scope ) { return null; }
            owner = unique( scope, '[data-nova-bricks-id="' + id + '"]' ) || unique( scope, '[id="brxe-' + id + '"]' );
            if ( ! owner ) { return null; }
            var part = owner, row = /^multi_heading_item\.(\d+)\./.exec( control );
            if ( row ) { part = owner.querySelectorAll( '.ba-multi-heading-text' )[Number( row[1] )]; }
            if ( locator.element_type === 'custom-title' ) { part = unique( owner, control === 'subtitle' ? '.subtitle' : '.title' ); }
            return part ? { node: part, owner: part, precision: 'field' } : null;
        }
        if ( strategy === 'qode_title' ) {
			if ( ! config.qodeBridge ) { return null; }
			owner = unique( document, '.content .title_outer .title_subtitle_holder' );
			selector = { subtitle: '.subtitle', above_title: '.text_above_title' }[ locator.control ];
			var titlePart = owner && selector ? unique( owner, selector ) : null;
			return titlePart ? { node: titlePart, owner: titlePart, precision: 'field' } : null;
		}
		if ( strategy === 'salient_header' ) {
            owner = unique( document, '#page-header-bg' ) || unique( document, '#page-header-wrap' );
            if ( ! owner || owner.closest( 'nav,footer,[role="navigation"],[role="contentinfo"]' ) ) { return null; }
            selector = { title: 'h1', subtitle: '.subheader', image: '.page-header-bg-image' }[ locator.control ];
            var headerNode = selector ? unique( owner, selector ) : null;
            return headerNode ? { node: headerNode, owner: owner, precision: 'field' } : null;
        } else if ( strategy === 'elementor' ) {
			if ( ! safeId.test( id ) ) { return null; }
			var scope = unique( document, '[data-elementor-id="' + config.referenceId + '"]' ); if ( ! scope ) { return null; }
			if ( ['e-image', 'e-paragraph', 'e-heading'].includes( locator.element_type ) ) {
                owner = unique( scope, '[data-interaction-id="' + id + '"]' );
                if ( ! owner ) { return null; }
                if ( locator.element_type === 'e-heading' && control === 'title.value' && owner.matches( 'h1,h2,h3,h4,h5,h6,p,span,div' ) ) {
                    return { node: owner, owner: owner, precision: 'field' };
                }
                if ( locator.element_type === 'e-paragraph' && control === 'paragraph.value' && owner.matches( 'p,span' ) ) {
                    return { node: owner, owner: owner, precision: 'field' };
                }
                if ( locator.element_type === 'e-image' && control === 'image.value.src' ) {
                    var image = owner.matches( 'img' ) ? owner : unique( owner, 'img' );
                    return image ? { node: image, owner: owner, precision: 'field' } : null;
                }
                return null;
            }
            owner = unique( scope, '[data-id="' + id + '"]' ); if ( ! owner ) { return null; }
			var question = locator.element_type === 'nested-accordion' && /^items\.(\d+)\.item_title$/.exec( control );
			if ( question ) {
				var titles = Array.from( owner.querySelectorAll( '.e-n-accordion-item-title-text' ) ).filter( function ( title ) { return title.closest( '[data-widget_type="nested-accordion.default"]' ) === owner; } );
				var title = titles[Number( question[1] )];
				return title ? { node: title, owner: title.closest( 'details.e-n-accordion-item' ) || owner, precision: 'field' } : null;
			}
			var iconItem = locator.element_type === 'icon-list' && /^icon_list\.(\d+)\.(text|link\.url)$/.exec( control );
			if ( iconItem ) {
				var labels = Array.from( owner.querySelectorAll( '.elementor-icon-list-text' ) ).filter( function ( label ) { return label.closest( '[data-widget_type="icon-list.default"]' ) === owner; } );
				var label = labels[Number( iconItem[1] )];
				return label ? { node: label, owner: label.closest( '.elementor-icon-list-item' ) || owner, precision: 'field' } : null;
			}
			selector = { 'heading:title': '.elementor-heading-title', 'text-editor:editor': '.elementor-widget-container', 'button:text': '.elementor-button-text', 'image:caption': '.widget-image-caption', 'image:image.url': '.elementor-widget-container img', 'image:image.alt': '.elementor-widget-container img', 'google_maps:address': '.nrc-map-placeholder' }[ locator.element_type + ':' + control ];
        } else if ( strategy === 'betheme' ) {
            if ( ! safeId.test( id ) ) { return null; }
            owner = unique( document, '.mcb-' + ( [ 'section', 'wrap' ].includes( locator.node_kind ) ? locator.node_kind : 'item' ) + '-' + id );
            if ( ! owner || owner.closest( 'header,footer,nav,.mfn-queryloop-item-wrapper' ) ) { return null; }
            if ( locator.kind === 'image_url' ) { selector = 'img'; }
            else { var matching = Array.from( owner.querySelectorAll( 'h1,h2,h3,h4,h5,h6,p,a,span,div' ) ).filter( function ( node ) { return locator.text && normalizeText( node.textContent ) === normalizeText( locator.text ); } ); matching = matching.filter( function ( node ) { return ! matching.some( function ( other ) { return other !== node && node.contains( other ); } ); } ); if ( matching.length === 1 ) { return { node: matching[0], owner: owner, precision: 'field' }; } }
        } else if ( strategy === 'cornerstone' ) {
			// Cornerstone renders the document ID and the native element number together.
			if ( config.referenceType !== 'post' || ! /^[1-9][0-9]*$/.test( id ) ) { return null; }
			var prefix = '.e' + config.referenceId + '-';
			owner = unique( document, prefix + 'e' + id + ',' + prefix + id );
			if ( ! owner || ! owner.closest( '#cs-content,main,[role="main"],.entry-content' ) || owner.closest( 'nav,header,footer,[role="navigation"]' ) ) { return null; }
			selector = { 'headline:text_content': '.x-text-content-text-primary', 'headline:text_subheadline_content': '.x-text-content-text-subheadline', 'button:anchor_text_primary_content': '.x-anchor-text-primary', 'button:anchor_text_secondary_content': '.x-anchor-text-secondary', 'image:image_src': 'img', 'image:image_alt': 'img' }[ locator.element_type + ':' + control ];
			if ( selector ) {
				var part = unique( owner, selector );
				return part ? { node: part, owner: owner, precision: 'field' } : null;
			}
		} else if ( strategy === 'beaver' ) {
			if ( ! safeId.test( id ) ) { return null; }
			var beaver = unique( document, '.fl-builder-content-' + config.referenceId ); if ( ! beaver ) { return null; }
			owner = unique( beaver, '.fl-node-' + id ); if ( ! owner ) { return null; }
			if ( locator.element_type === 'pp-infolist' ) {
				var infoField = /^list_items\.(\d+)\.(title|description)$/.exec( control );
				if ( ! infoField ) { return null; }
				var infoItem = unique( owner, '.pp-list-item-' + infoField[1] ); if ( ! infoItem ) { return null; }
				var infoNode = unique( infoItem, infoField[2] === 'title' ? '.pp-infolist-title-text' : '.pp-infolist-description' );
				return infoNode ? { node: infoNode, owner: owner, precision: 'field' } : null;
			}
			selector = { heading: '.fl-heading-text', text: '.fl-rich-text', label: '.fl-button-text', caption: '.fl-photo-caption', alt: '.fl-photo-img' }[ control ];
		} else if ( strategy === 'breakdance' ) {
			// A server-verified concrete ID/class is required; never guess provider markup.
			if ( locator.verified !== true ) { return null; }
			if ( safeId.test( locator.dom_id || '' ) ) { owner = unique( document, '[id="' + locator.dom_id + '"]' ); }
			else if ( safeId.test( locator.dom_class || '' ) ) { owner = unique( document, '.' + locator.dom_class ); }
			if ( ! owner ) { return null; }
		} else if ( strategy === 'shortcode' ) {
			// The server marked each captured shortcode's rendered element for this preview only.
			if ( ! /^[a-f0-9]{32}$/.test( locator.marker || '' ) ) { return null; }
			var markedNodes = document.querySelectorAll( '[data-nova-preview-node~="' + locator.marker + '"]' ); if ( markedNodes.length !== 1 ) { return null; }
			owner = markedNodes[0];
			var part = { image_url: 'img', image_alt: 'img', heading: 'h1,h2,h3,h4,h5,h6', button_text: 'a,button', link_url: 'a' }[ locator.kind ];
			if ( locator.element_type === 'qode_workflow_item' ) {
				part = { 'attributes.title': '.qode-workflow-text > :is(h1,h2,h3,h4,h5,h6):not(.qode-workflow-subtitle)', 'attributes.subtitle': '.qode-workflow-subtitle', 'attributes.text': '.qode-workflow-text > p.text', 'attributes.image': '.qode-workflow-image img' }[ control ] || part;
			}
			if ( locator.element_type === 'qode_accordion_tab' && control === 'attributes.title' ) { part = '.qode-tab-title-inner'; }
			if ( part ) { var parts = owner.matches( part ) ? [ owner ] : Array.from( owner.querySelectorAll( part ) ).filter( function ( candidate ) { return ! candidate.closest( '[data-nova-preview-node]' ) || candidate.closest( '[data-nova-preview-node]' ) === owner; } ); if ( parts.length === 1 ) { return { node: parts[0], owner: owner, precision: 'field' }; } }
			return { node: owner, owner: owner, precision: 'widget' };
		} else if ( strategy === 'core' ) {
			if ( config.referenceType === 'post' && control === 'title' ) {
				var brizyTitle = unique( document, 'main .brz-root__container .brz-wp-title-content' );
				if ( brizyTitle && ! nativeExcluded( brizyTitle ) && normalizeText( brizyTitle.textContent ) === normalizeText( item.current_value || '' ) ) {
					return { node: brizyTitle, owner: brizyTitle, precision: 'field' };
				}
			}
			if ( config.referenceType === 'post' && ( control === 'content' || control === 'excerpt' ) && document.querySelectorAll( 'main .brz-root__container' ).length ) {
				var dynamicSelector = control === 'content' ? '.brz-wp-post-content' : '.brz-wp-post-excerpt';
				owner = unique( document, 'main .brz-root__container ' + dynamicSelector );
				return owner && ! nativeExcluded( owner ) ? { node: owner, owner: owner, precision: 'region' } : null;
			}
			if ( control === 'excerpt' ) { return config.referenceType === 'post' ? valueMatch( document, { text: locator.text, precision: 'region' }, nativeExcluded ) : null; }
			if ( control === 'featured_image' ) { return config.referenceType === 'post' ? nativeFeatured( document, locator ) : null; }
			selector = { title: '.entry-title', content: '.entry-content', name: '.woocommerce-products-header__title', description: '.term-description', bottom_content: '.wc-content-below-products' }[ control ];
			if ( ! selector ) { return null; } owner = unique( document, selector );
			if ( ! owner && diagnostic && config.referenceType === 'term' ) {
				diagnostic.reason = document.querySelectorAll( selector ).length > 1 ? 'multiple_matches' : 'no_rendered_match';
			}
			if ( ! owner && control === 'content' ) { owner = unique( document, '.wp-block-post-content' ); }
			// Theme-builder templates print the post body through their own post-content module (Divi, Elementor Pro, Beaver Themer).
			if ( ! owner && control === 'content' ) { owner = unique( document, '.et_pb_post_content' ) || unique( document, '.elementor-widget-theme-post-content' ) || unique( document, '.fl-module-fl-post-content' ); } if ( ! owner && control === 'title' ) { owner = unique( document, '.wp-block-post-title' ); }
			if ( ! owner && config.qodeBridge && control === 'title' && config.referenceType === 'post' ) {
				owner = unique( document, '#post-' + config.referenceId + ' .post_text_inner .entry_title' );
			}
			// Themes and builders print the title in their own markup; accept exactly one visible H1 with the same text.
			// WordPress prints the stored title with entities decoded and quotes and dashes curled.
			if ( ! owner && ( control === 'title' || ( control === 'name' && config.referenceType === 'term' ) ) && item.current_value && item.current_value.trim() ) {
				var named = { amp: '&', quot: '"', apos: "'", lt: '<', gt: '>', nbsp: ' ' }, decoded = String( item.current_value ).replace( /&(?:#(\d{1,7})|#x([0-9a-f]{1,6})|(amp|quot|apos|lt|gt|nbsp));/gi, function ( entity, dec, hex, name ) { var code = dec ? parseInt( dec, 10 ) : hex ? parseInt( hex, 16 ) : 0; return name ? named[ name.toLowerCase() ] : code > 0 && code <= 0x10ffff ? String.fromCodePoint( code ) : entity; } );
				var expected = normalizeText( decoded ), headings = expected ? Array.from( document.querySelectorAll( 'h1' ) ).filter( function ( heading ) { return normalizeText( heading.textContent ) === expected && ! heading.closest( 'nav,footer,form,[role="navigation"],[role="contentinfo"],[hidden],[aria-hidden="true"]' ); } ) : [];
				if ( control === 'name' ) {
                    headings = headings.filter( function ( heading ) { return ! heading.closest( '.products,.widget,.site-header' ) && ( ! document.defaultView || visible( heading, document.defaultView ) ); } );
                    if ( diagnostic ) { diagnostic.reason = headings.length > 1 ? 'multiple_matches' : 'no_rendered_match'; }
                }
                owner = headings.length === 1 ? headings[0] : null;
			} if ( ! owner || owner.closest( 'nav,footer,form,[role="navigation"],[role="contentinfo"]' ) ) { return null; }
			if ( control === 'bottom_content' && ( config.referenceType !== 'term' || ! owner.closest( 'main,[role="main"],.woocommerce,.content,.site-content' ) ) ) { return null; }
			return { node: owner, owner: owner, precision: [ 'content', 'description', 'bottom_content' ].includes( control ) ? 'region' : 'field' };
		} else if ( strategy === 'native_anchor' ) {
			if ( ! safeId.test( id ) ) { return null; } owner = unique( document, '[id="' + id + '"]' );
			if ( ! owner || owner.closest( 'nav,header,footer,form,[role="navigation"],[role="banner"],[role="contentinfo"]' ) || ! owner.closest( 'main,[role="main"],.entry-content,.wp-block-post-content,[data-elementor-id="' + config.referenceId + '"]' ) ) { return null; }
		} else { return null; }
		var node = selector ? unique( owner, selector ) : null;
		return { node: node || owner, owner: owner, precision: node ? 'field' : 'widget' };
	}
	function visible( node, win ) { if ( ! node || ! node.getClientRects().length || node.closest( '[hidden],[aria-hidden="true"]' ) ) { return false; } var style = win.getComputedStyle( node ); return style.visibility !== 'hidden' && style.display !== 'none' && style.opacity !== '0'; }
	function mount( win, document, config ) {
		if ( ! validConfig( config ) || win.parent === win ) { return null; }
		if ( document.novaRecipeCanvasInstance ) { return document.novaRecipeCanvasInstance; }
		var fields = [], containers = [], targets = new Map(), containerTargets = new Map(), selected = '', ready = false, timer = null, lastStatuses = '', marked = new Set();
		function send( type, data ) { win.parent.postMessage( Object.assign( { source: 'nova-recipe-canvas', type: type, referenceId: config.referenceId, referenceType: config.referenceType, sessionId: config.sessionId, digest: config.digest }, data || {} ), config.parentOrigin ); }
		function hideConsent() { document.documentElement.classList.add( 'nrc-hide-consent' ); document.documentElement.classList.toggle( 'nrc-consent-present', !! document.querySelector( consent ) ); }
		function mark( node, name, on ) { if ( ! node ) { return; } node.classList.toggle( name, on ); if ( on ) { marked.add( node ); } }
		function highlight( id, scroll ) {
			if ( id && ! targets.has( id ) && ! containerTargets.has( id ) && ! fields.some( function ( field ) { return field.id === id; } ) ) { return false; }
			if ( win.CSS && win.CSS.highlights ) { win.CSS.highlights.delete( 'nova-preview-selection' ); }
			selected = id; marked.forEach( function ( node ) { node.classList.remove( 'nrc-selected' ); } );
			var target = targets.get( id ) || containerTargets.get( id );
			if ( ! target ) { return false; }
			if ( scroll && ( target.customHtml || target.node.closest( 'details' ) ) ) {
				var details = target.node.closest( 'details' );
				while ( details ) { details.open = true; details = details.parentElement && details.parentElement.closest( 'details' ); }
			}
			var exactText = target.range && win.Highlight && win.CSS && win.CSS.highlights;
			if ( ! exactText || target.node.textContent.trim() === target.range.toString().trim() ) { mark( target.node, 'nrc-selected', true ); }
			if ( exactText ) { win.CSS.highlights.set( 'nova-preview-selection', new win.Highlight( target.range ) ); }
			if ( scroll && visible( target.node, win ) ) {
				var bounds = ( target.range || target.node ).getBoundingClientRect();
				win.scrollTo( { top: Math.max( 0, ( win.scrollY || 0 ) + bounds.top - Math.max( 0, ( win.innerHeight - bounds.height ) / 2 ) ), left: win.scrollX || 0, behavior: 'smooth' } );
			}
			return true;
		}
		function bind() {
			prepareMedia( document, config, fields );
			// Closed fixed menus may still intercept clicks while theme scripts are paused.
			if ( fields.some( function ( item ) { return item.locator.node_id === 'acf'; } ) ) {
				document.querySelectorAll( 'nav,[role="navigation"]' ).forEach( function ( menu ) {
					var style = win.getComputedStyle( menu );
					menu.classList.toggle( 'nrc-transparent-nav', style.position === 'fixed' && style.opacity === '0' );
				} );
			}
			marked.forEach( function ( node ) { node.classList.remove( 'nrc-target', 'nrc-discoverable', 'nrc-selected', 'nrc-assigned', 'nrc-protected', 'nrc-omitted', 'nrc-template-button' ); } ); marked.clear(); targets.clear(); containerTargets.clear();
			var nodeFlags = new Map(), omittedOwners = new Set();
			var htmlTargets = fields.some( function ( field ) { return field.locator.strategy === 'custom_html'; } ) ? customHtmlTargets( document ) : null;
			var statuses = fields.map( function ( item ) { var diagnostic = {}, target = locate( document, item, config, htmlTargets, diagnostic ), shown = !! ( target && visible( target.node, win ) ); if ( target ) { targets.set( item.id, target ); if ( item.omitted ) { omittedOwners.add( target.owner ); } var flags = nodeFlags.get( target.node ) || { assigned: false, writable: false }; flags.discoverable = flags.discoverable || item.locator.node_id === 'halo' || item.locator.node_id === 'acf' || item.locator.strategy === 'bricks' || !! item.locator.fallback; flags.assigned = flags.assigned || item.assigned; flags.writable = flags.writable || item.writable; nodeFlags.set( target.node, flags ); } return { field_id: item.id, target: item.target, visible: shown, precision: target ? target.precision : 'none', assigned: item.assigned, writable: item.writable, reason: ! target ? ( config.referenceType === 'term' && ! item.current_value ? 'empty_field' : diagnostic.reason || 'no_verified_locator' ) : ! shown ? 'not_visible_in_static_canvas' : '' }; } );
			omittedOwners.forEach( function ( owner ) { mark( owner, 'nrc-omitted', true ); } ); nodeFlags.forEach( function ( flags, node ) { mark( node, 'nrc-target', true ); mark( node, 'nrc-discoverable', flags.discoverable ); mark( node, 'nrc-assigned', flags.assigned ); mark( node, 'nrc-protected', ! flags.writable ); } );
			if ( fields.length && ! fields.some( function ( item ) { return item.locator.strategy === 'brizy'; } ) && document.querySelector( 'main .brz-wp-post-content' ) ) {
                document.querySelectorAll( 'main .brz-root__container a.brz-btn[data-brz-custom-id]' ).forEach( function ( node ) {
                    if ( ! nativeExcluded( node ) && ! node.closest( '.brz-wp-post-content' ) && ! nodeFlags.has( node ) ) {
                        mark( node, 'nrc-target', true ); mark( node, 'nrc-template-button', true );
                    }
                } );
            }
            var groupStatuses = containers.map( function ( item ) { var target = locate( document, item, config ); if ( target ) { containerTargets.set( item.id, target ); } return { container_id: item.id, target: item.target, visible: !! ( target && visible( target.node, win ) ), precision: target ? 'region' : 'none', assigned: item.assigned, writable: item.writable }; } );
			highlight( targets.has( selected ) || containerTargets.has( selected ) ? selected : '', false ); var fingerprint = JSON.stringify( [ statuses, groupStatuses ] ); if ( fingerprint !== lastStatuses ) { lastStatuses = fingerprint; send( 'bindings', { fields: statuses, containers: groupStatuses, viewport: { width: win.innerWidth, height: win.innerHeight } } ); }
		}
		function schedule() { if ( ! ready ) { return; } if ( timer !== null ) { win.clearTimeout( timer ); } timer = win.setTimeout( function () { timer = null; hideConsent(); bind(); }, 100 ); }
		win.addEventListener( 'message', function ( event ) {
			if ( ! validMessage( event, win.parent, config ) ) { return; }
			var data = event.data;
			if ( data.type === 'bind' ) { fields = normalizeItems( data.fields, config, false ); containers = normalizeItems( data.containers || [], config, true ); lastStatuses = ''; if ( ready ) { hideConsent(); bind(); } }
			else if ( data.type === 'highlight-term' && typeof data.url === 'string' ) {
				highlight( '', false );
				var post = document.getElementById( 'post-' + config.referenceId ) || document.querySelector( 'main article,main' );
				var links = post ? Array.from( post.querySelectorAll( 'a[href]' ) ).filter( function ( link ) {
					return link.href === data.url && ! link.closest( 'nav,aside,[role="navigation"]' ) && visible( link, win );
				} ) : [];
				links.forEach( function ( link ) { mark( link, 'nrc-selected', true ); } );
				if ( links.length ) { links[0].scrollIntoView( { block: 'center' } ); }
				send( 'term-highlight', { found: links.length > 0 } );
			}
			else if ( data.type === 'select' && typeof data.field_id === 'string' ) { highlight( data.field_id, data.scroll !== false ); }
		} );
		document.addEventListener( 'click', function ( event ) {
			event.preventDefault(); event.stopImmediatePropagation(); var node = event.target && event.target.nodeType === 3 ? event.target.parentElement : event.target, owners = [];
			targets.forEach( function ( target ) { if ( target.owner.contains( node ) && visible( target.node, win ) && ! owners.includes( target.owner ) ) { owners.push( target.owner ); } } );
			var owner = owners.find( function ( candidate ) { return ! owners.some( function ( other ) { return other !== candidate && candidate.contains( other ); } ); } ), ids = [], groupIds = [];
			if ( owner ) { targets.forEach( function ( target, id ) { if ( target.owner === owner && visible( target.node, win ) ) { ids.push( id ); } } ); }
			if ( ids.length > 1 ) {
				var hit = ids.filter( function ( id ) { var range = targets.get( id ).range; return range && Array.from( range.getClientRects() ).some( function ( r ) { return event.clientX >= r.left && event.clientX <= r.right && event.clientY >= r.top && event.clientY <= r.bottom; } ); } );
				if ( hit.length === 1 ) { ids = hit.concat( ids.filter( function ( id ) { return ! targets.get( id ).range; } ) ); }
			}
			var groups = []; containerTargets.forEach( function ( target, id ) { if ( target.owner.contains( node ) && visible( target.node, win ) ) { groups.push( { id: id, node: target.owner } ); } } ); groups.sort( function ( a, b ) { return a.node === b.node ? 0 : a.node.contains( b.node ) ? 1 : b.node.contains( a.node ) ? -1 : 0; } ); groupIds = groups.map( function ( group ) { return group.id; } );
			if ( ids.length || groupIds.length ) { highlight( ids[0] || groupIds[0], false ); send( 'pick', { field_ids: ids, container_ids: groupIds } ); return; }
			var templateButton = node && node.closest && node.closest( '.nrc-template-button' );
            if ( templateButton ) { highlight( '', false ); mark( templateButton, 'nrc-selected', true ); send( 'unbound', { reason: 'brizy_template_button' } ); return; }
            var leaf = node && node.closest ? node.closest( 'h1,h2,h3,h4,h5,h6,p,li,blockquote,figcaption,img,a,button' ) : null;
			if ( leaf && visible( leaf, win ) && ! leaf.closest( 'nav,header,footer,form,[role="navigation"],[role="banner"],[role="contentinfo"]' ) ) { send( 'unbound', { reason: 'no_verified_locator', label: String( leaf.tagName === 'IMG' ? leaf.getAttribute( 'alt' ) || 'Image' : leaf.textContent || '' ).replace( /\s+/g, ' ' ).trim().slice( 0, 120 ) } ); }
		}, true );
		document.addEventListener( 'submit', function ( event ) { event.preventDefault(); event.stopImmediatePropagation(); }, true );
		document.addEventListener( 'auxclick', function ( event ) { event.preventDefault(); event.stopImmediatePropagation(); }, true );
		document.addEventListener( 'keydown', function ( event ) { if ( event.target && event.target.closest && event.target.closest( 'form,input,select,textarea,[contenteditable]' ) ) { event.preventDefault(); event.stopImmediatePropagation(); } }, true );
		function init() {
			if ( config.qodeBridge ) {
				var qodeStyle = document.createElement( 'style' );
				qodeStyle.textContent = '.qode-page-loading-effect-holder,body > .ajax_loader,.full_screen_preloader{display:none!important}.content .title_outer.animate_title_area{opacity:1!important;height:auto!important}.content .animate_title_text .title h1{opacity:1!important;transform:none!important}.content .wpb_animate_when_almost_visible[data-nova-preview-node]{opacity:1!important;animation:none!important}';
				document.head.appendChild( qodeStyle );
			}
			ready = true; var salientStyle = document.createElement( 'style' ); salientStyle.textContent = '[data-nova-static-slider] .nectar-slider-loading{display:none!important}[data-nova-static-slider],[data-nova-static-slider] .swiper-container,[data-nova-static-slider] .swiper-wrapper{position:relative!important;width:100%!important;transform:none!important;opacity:1!important;visibility:visible!important}[data-nova-static-slider] .swiper-wrapper{height:100%!important}[data-nova-static-slider] .swiper-wrapper>.swiper-slide:not([data-nova-static-slide]){display:none!important}[data-nova-static-slide]{position:relative!important;width:100%!important;height:100%!important;opacity:1!important;visibility:visible!important;transform:none!important}[data-nova-static-slide] .content,[data-nova-static-slide] .content>*{opacity:1!important;visibility:visible!important;transform:none!important}'; document.head.appendChild( salientStyle );
            var style = document.createElement( 'style' ); style.textContent = '.nrc-transparent-nav,.nrc-transparent-nav *{pointer-events:none!important}::highlight(nova-preview-selection){background:#ead4ff;color:#28103b}.nrc-omitted{opacity:.35!important;outline:2px dashed #b42318!important;outline-offset:2px}' + consent.split( ',' ).map( function ( selector ) { return 'html.nrc-hide-consent ' + selector; } ).join( ',' ) + '{display:none!important;visibility:hidden!important;pointer-events:none!important}html.nrc-consent-present,html.nrc-consent-present body{overflow:auto!important}.nrc-target{cursor:crosshair!important}.nrc-template-button{outline:1px dotted #685876!important;outline-offset:2px}.nrc-discoverable:where(:not(.nrc-protected,.nrc-assigned,.nrc-selected,.nrc-omitted)){outline:1px dashed #8511D9!important;outline-offset:2px}.nrc-target:where(:hover):not(.nrc-selected){outline:2px dashed #8511D9!important;outline-offset:3px}.nrc-assigned{outline:2px solid #2E9E50!important;outline-offset:3px}.nrc-protected{outline-style:dotted!important}.nrc-selected{outline:3px solid #8511D9!important;outline-offset:4px}.nrc-map-placeholder{display:flex;flex-direction:column;align-items:center;justify-content:center;box-sizing:border-box;padding:24px;background:#f0ebf7;border:1px solid #d9c4ee;border-radius:8px;color:#242424;text-align:center;cursor:crosshair}.nrc-map-placeholder strong{font-size:20px}.nrc-map-placeholder p{margin:8px 0;font-size:14px}';
            // Site scripts are paused in the canvas. Expose mapped accordion, tab and slide contents for selection.
            style.textContent += '.wp-block-kadence-tabs .kt-tabs-content-wrap > .wp-block-kadence-tab:has([data-nova-preview-fields]){display:block!important;visibility:visible!important}' +
                '.wp-block-kadence-pane > .kt-accordion-panel:has([data-nova-preview-fields]){display:block!important;visibility:visible!important;height:auto!important;max-height:none!important;opacity:1!important}' +
                '.wp-block-eedee-block-gutenslider:has([data-nova-preview-fields]) .swiper-wrapper{display:block!important;transform:none!important;height:auto!important}' +
                '.wp-block-eedee-block-gutenslide:has([data-nova-preview-fields]){display:grid!important;visibility:visible!important;position:relative!important;opacity:1!important;transform:none!important;pointer-events:auto!important}';
            document.head.appendChild( style ); hideConsent(); prepareMedia( document, config, fields );
			send( 'ready', { limitations: [ 'Site scripts, forms, embedded frames and network requests are disabled in this canvas. It shows the rendered initial state; dynamic components can differ from the live page.' ], viewport: { width: win.innerWidth, height: win.innerHeight } } );
			if ( win.MutationObserver ) { new win.MutationObserver( function ( changes ) { var significant = changes.some( function ( change ) { if ( change.type !== 'attributes' || change.attributeName !== 'class' ) { return true; } var strip = function ( classes ) { return String( classes || '' ).split( /\s+/ ).filter( function ( name ) { return name && ! name.startsWith( 'nrc-' ); } ).sort().join( ' ' ); }; return strip( change.oldValue ) !== strip( change.target.getAttribute( 'class' ) ); } ); if ( significant ) { schedule(); } } ).observe( document.body, { childList: true, subtree: true, attributes: true, attributeOldValue: true, attributeFilter: [ 'class', 'id', 'style', 'hidden', 'aria-hidden', 'src' ] } ); }
			if ( win.ResizeObserver ) { new win.ResizeObserver( schedule ).observe( document.body ); }
			prepareStaticLayout( win, document );
			document.addEventListener( 'load', function () { prepareStaticLayout( win, document ); schedule(); }, true ); win.addEventListener( 'resize', schedule );
			if ( document.fonts && document.fonts.ready ) { document.fonts.ready.then( schedule, function () {} ); }
			if ( fields.length || containers.length ) { bind(); }
		}
		document.novaRecipeCanvasInstance = { refresh: schedule, select: highlight };
		if ( document.readyState === 'loading' ) { document.addEventListener( 'DOMContentLoaded', init ); } else { init(); }
		return document.novaRecipeCanvasInstance;
	}
	return { validConfig: validConfig, validMessage: validMessage, normalizeItems: normalizeItems, mediaUrl: mediaUrl, prepareMedia: prepareMedia, prepareStaticLayout: prepareStaticLayout, locate: locate, visible: visible, mount: mount };
} ) );
