( function ( root, factory ) {
	'use strict';
	var api = factory();
	if ( typeof module === 'object' && module.exports ) { module.exports = api; }
	if ( root ) { root.NovaLayoutRecipesEditor = api; }
	if ( typeof document !== 'undefined' ) {
		function start() { var host = document.getElementById( 'nova-layout-recipes-app' ); if ( host && root.NovaLayoutRecipes ) { api.mount( host, root.NovaLayoutRecipes ); } }
		if ( document.readyState === 'loading' ) { document.addEventListener( 'DOMContentLoaded', start ); } else { start(); }
	}
}( typeof window === 'undefined' ? null : window, function () {
	'use strict';
	var MODES = [ { id: 'static', label: 'Static template', description: 'Map content into the fields and sections of an existing design or a native starter.' }, { id: 'dynamic', label: 'Dynamic template', description: 'Define how content elements become native blocks. Each article determines their number and order. Currently available for Gutenberg.' } ];
	function displayMode( mode ) { return [ 'article', 'dynamic' ].includes( mode ) ? 'dynamic' : 'static'; }
	function modeLabel( mode ) { return displayMode( mode ) === 'static' ? 'Static template' : 'Dynamic template'; }
	var STEPS = [ 'Destination & approach', 'Choose a design', 'Content rules' ];
	function copy( value ) { return value === undefined ? undefined : JSON.parse( JSON.stringify( value ) ); }
	function same( a, b ) { return JSON.stringify( a ) === JSON.stringify( b ); }
	function isProductTaxonomy( resourceId ) { return [ 'taxonomy:product_cat', 'taxonomy:product_tag' ].includes( resourceId ); }
	function defaultPageType( resourceId ) { return resourceId === 'post_type:post' ? 'informative' : isProductTaxonomy( resourceId ) ? 'category' : 'service'; }
	function hasPageType( resourceId ) { return resourceId.startsWith( 'post_type:' ) || isProductTaxonomy( resourceId ); }
	function suggestedDestination( type, resources ) { var preferred = type === 'informative' ? 'post_type:post' : type === 'category' && resources.some( function ( item ) { return item.id === 'taxonomy:product_cat' && manualResource( item ); } ) ? 'taxonomy:product_cat' : 'post_type:page'; return resources.find( function ( item ) { return item.id === preferred && manualResource( item ); } ); }
	function pageTypeLabel( type ) { return type === 'informative' ? 'Informative' : type === 'category' ? 'Category' : 'Service'; }
	function selectedPageTypes( state ) { return state.postingPageTypes || [ state.postingPageType ]; }
	function selectedTypeLabel( state ) { return selectedPageTypes( state ).map( pageTypeLabel ).join( ', ' ); }
	function confirmedPageDefault( sync, revision, type ) { return !! sync && sync.status === 'synced' && sync.verified === true && ( sync.default_selected === true || typeof sync.route_prefix === 'string' && sync.route_prefix.startsWith( '/' ) && sync.route_prefix.length > 1 ) && sync.recipe_revision === revision && same( sync.page_types || [ sync.page_type ], Array.isArray( type ) ? type : [ type ] ) && Number.isSafeInteger( sync.template_revision ) && sync.template_revision > 0 && typeof sync.template_id === 'string' && !! sync.template_id; }
	function postingSupport( state, resource ) { if ( state.id && fingerprint( state ) === state.baseline && state.postingSupport ) { return state.postingSupport; } var builders = resource && resource.posting_support, modes = builders && builders[ state.builder ]; return modes && modes[ state.mode ] || { supported: false, reason: 'Publishing support for this saved layout is unavailable.' }; }
	function savedLabel( state ) { return confirmedPageDefault( state.postingSync, state.revision, selectedPageTypes( state ) ) ? ( selectedPageTypes( state ).length > 1 ? 'Routing confirmed' : state.postingSync.route_prefix ? 'URL route confirmed' : 'Default confirmed' ) : 'Saved locally'; }
	function defaultReplacement( state ) { var sync = state.postingSync, value = sync && sync.default_replacement; return value && sync.recipe_revision === state.revision && selectedPageTypes( state ).includes( value.page_type ) && typeof value.template_id === 'string' && /^[a-f0-9]{8}-[a-f0-9]{4}-[1-8][a-f0-9]{3}-[89ab][a-f0-9]{3}-[a-f0-9]{12}$/i.test( value.template_id ) && Number.isSafeInteger( value.defaults_revision ) && value.defaults_revision > 0 ? value : null; }
	function declarationMap( value ) { if ( value === undefined || value === null || Array.isArray( value ) && value.length === 0 ) { return {}; } if ( typeof value !== 'object' || Array.isArray( value ) || Object.keys( value ).some( function ( key ) { return [ '__proto__', 'constructor', 'prototype' ].includes( key ) || ! value[ key ] || typeof value[ key ] !== 'object' || Array.isArray( value[ key ] ); } ) ) { throw new Error( 'The custom field definitions could not be verified. Your mapping is retained.' ); } return copy( value ); }
	function canonicalDeclaration( value ) { if ( Array.isArray( value ) ) { return value.map( canonicalDeclaration ); } if ( value && typeof value === 'object' ) { var result = Object.create( null ); Object.keys( value ).sort().forEach( function ( key ) { result[ key ] = canonicalDeclaration( value[ key ] ); } ); return result; } return value; }
	function message( value ) { return typeof value === 'string' ? value : value && value.message || 'This template needs review. Your changes are kept.'; }
	function manualResource( item ) { return !! item && ! item.system_managed && ! item.coming_soon && item.post_type !== 'product' && item.id !== 'post_type:product' && item.creation_supported !== false; }
	function builderChoices( builders, resource, mode ) { return builders.filter( function ( item ) { return ( ! [ 'article', 'dynamic' ].includes( mode ) || item.id === 'gutenberg' ) && ( ! resource || resource.type !== 'taxonomy' && resource.kind !== 'term' || [ 'core', 'acf' ].includes( item.id ) ) && ( ! resource || ! Array.isArray( resource.builder_ids ) || resource.builder_ids.includes( item.id ) ) && ( ! item.modes || item.modes.includes( mode === 'dynamic' ? 'article' : mode ) ); } ); }
	function pointerParts( path ) { if ( typeof path !== 'string' || ! /^\//.test( path ) || /~(?![01])/.test( path ) ) { throw new Error( 'This content role has an unsupported source.' ); } var parts = path.slice( 1 ).split( '/' ).map( function ( part ) { return part.replace( /~1/g, '/' ).replace( /~0/g, '~' ); } ); if ( parts.length > 48 || parts.some( function ( part ) { return [ '__proto__', 'prototype', 'constructor' ].includes( part ); } ) ) { throw new Error( 'This content role is unavailable.' ); } return parts; }
	function contentValue( content, path ) { return pointerParts( path ).reduce( function ( value, key ) { return value && typeof value === 'object' && Object.prototype.hasOwnProperty.call( value, key ) ? value[ key ] : undefined; }, content ); }
	function setContentValue( content, path, value ) { var parts = pointerParts( path ), cursor = content; parts.forEach( function ( key, index ) { if ( index === parts.length - 1 ) { cursor[ key ] = value; } else { if ( ! cursor[ key ] || typeof cursor[ key ] !== 'object' ) { cursor[ key ] = {}; } cursor = cursor[ key ]; } } ); }
	function rolePath( label ) { var slug = String( label ).normalize( 'NFKD' ).replace( /[\u0300-\u036f]/g, '' ).toLowerCase().replace( /[^a-z0-9]+/g, '_' ).replace( /^_|_$/g, '' ).slice( 0, 60 ); if ( ! slug || [ '__proto__', 'prototype', 'constructor' ].includes( slug ) ) { throw new Error( 'Give this content role a clear name.' ); } return '/custom/' + slug; }
	var ROLES = [ { id: 'title', label: 'Title', formats: [ 'text', 'html' ] }, { id: 'seo_title', label: 'SEO title (NOVA title)', formats: [ 'text' ] }, { id: 'meta_description', label: 'Meta description', formats: [ 'text' ] }, { id: 'intro', label: 'Introduction', formats: [ 'text', 'html' ], body: true }, { id: 'top_content', label: 'Top category content', formats: [ 'text', 'html' ], body: true, category: true }, { id: 'bottom_content', label: 'Bottom category content', formats: [ 'text', 'html' ], body: true, category: true }, { id: 'rich_text', label: 'Rich text', formats: [ 'text', 'html' ], body: true }, { id: 'image_url', label: 'Image URL', formats: [ 'url' ] }, { id: 'image_alt', label: 'Image description', formats: [ 'text' ] }, { id: 'button_text', label: 'Button text', formats: [ 'text', 'html' ] }, { id: 'link_url', label: 'Link URL', formats: [ 'url' ] }, { id: 'faq_question', label: 'FAQ question', formats: [ 'text', 'html' ] }, { id: 'faq_answer', label: 'FAQ answer', formats: [ 'text', 'html' ], body: true }, { id: 'banner', label: 'Banner content', formats: [ 'text', 'html' ], body: true }, { id: 'cta', label: 'Call to action', formats: [ 'text', 'html' ] }, { id: 'map_address', label: 'Map location or address', formats: [ 'text' ] }, { id: 'custom', label: 'Custom purpose', formats: [ 'text', 'html', 'url', 'number', 'boolean' ] } ];
	function targetHash( target ) { var a = 2166136261, b = 2246822507; for ( var i = 0; i < target.length; i++ ) { a = Math.imul( a ^ target.charCodeAt( i ), 16777619 ); b = Math.imul( b ^ target.charCodeAt( i ), 3266489909 ); } return ( a >>> 0 ).toString( 16 ).padStart( 8, '0' ) + ( b >>> 0 ).toString( 16 ).padStart( 8, '0' ); }
	function fieldFormats( nativeField ) { return Array.isArray( nativeField.allowed_formats ) && nativeField.allowed_formats.length ? nativeField.allowed_formats.filter( function ( format ) { return [ 'text', 'html', 'url', 'number', 'boolean' ].includes( format ); } ) : [ nativeField.format || 'text' ]; }
	function rolesFor( nativeField ) { if ( nativeField.kind === 'schema_value' ) { return ROLES.filter( function ( role ) { return role.id === 'custom'; } ); } if ( Array.isArray( nativeField.roles ) ) { return ROLES.filter( function ( role ) { return nativeField.roles.includes( role.id ); } ); } // Kadence Advancedheading also stores paragraphs. Its display label contains "heading" even for body text.
		var kadenceBody = nativeField.element_type === 'kadence/advancedheading' && nativeField.kind === 'body';
		var inline = /heading|button|tab_title|question/i.test( ( nativeField.kind || '' ) + ' ' + nativeField.target + ' ' + nativeField.label ), category = nativeField.context === 'taxonomy' || nativeField.locator && nativeField.locator.reference_type === 'term' || /(?:^|\/)(?:description|bottom_content)$/.test( nativeField.target || '' ) || /category/i.test( nativeField.kind || '' ), formats = fieldFormats( nativeField ), mapAddress = nativeField.kind === 'map_address'; return ROLES.filter( function ( role ) { return ( ! nativeField.native_media || [ 'image_url', 'custom' ].includes( role.id ) ) && ( mapAddress ? [ 'map_address', 'custom' ].includes( role.id ) : role.id !== 'map_address' ) && role.formats.some( function ( format ) { return formats.includes( format ); } ) && ( ! role.body || ! inline || ( kadenceBody && role.id === 'faq_answer' ) ) && ( ! role.category || category ); } ); }
	function ownedBy( field, target ) {
		return ( field.can_omit_value && field.target === target ) || ( field.section_scopes || [] ).some( function ( scope ) { return scope.target === target; } ) ||
			typeof field.node_target === 'string' && ( field.node_target === target || field.node_target.indexOf( target + '/' ) === 0 );
	}
	function omissionFor( owner, field ) { return field && ( owner && owner.omissions || [] ).find( function ( item ) { return ownedBy( field, item.target ); } ) || null; }
	function assignedRole( binding ) { var match = /^nova_role_([a-z_]+)_[a-f0-9]{16}$/.exec( binding && binding.id || '' ); return match && ROLES.some( function ( role ) { return role.id === match[1]; } ) ? match[1] : ''; }
	function assignRole( owner, nativeField, roleId, scopeKey, customLabel ) { var role = nativeField.writable === false ? null : rolesFor( nativeField ).find( function ( item ) { return item.id === roleId; } ); if ( ! role ) { throw new Error( 'Choose a purpose supported by this native field.' ); } var label = roleId === 'custom' ? String( customLabel || '' ).trim() : nativeField.native_media && nativeField.native_media.kind === 'featured' ? 'Featured image' : role.label; if ( ! label ) { throw new Error( 'Name this custom content purpose.' ); } var formats = fieldFormats( nativeField ), nativeFormat = nativeField.format || 'text', chosenFormat = roleId === 'rich_text' && Array.isArray( nativeField.allowed_formats ) && formats.includes( 'html' ) ? 'html' : role.formats.includes( nativeFormat ) && formats.includes( nativeFormat ) ? nativeFormat : role.formats.find( function ( format ) { return formats.includes( format ); } ), hash = targetHash( scopeKey + ':' + nativeField.target ), binding = ( owner.bindings || [] ).find( function ( item ) { return item.target === nativeField.target; } );
		// Apply defaults only for a new purpose. Reselecting a saved purpose keeps the editor's choice.
		if ( ! binding || assignedRole( binding ) !== roleId ) {
			if ( ! binding ) {
				binding = { target: nativeField.target, instructions: nativeField.instructions || '' };
				owner.bindings = owner.bindings || [];
				owner.bindings.push( binding );
			}
			binding.required = ! nativeField.native_media && roleId !== 'faq_question' && roleId !== 'faq_answer';
		}
		binding.format = chosenFormat; if ( chosenFormat !== 'text' ) { delete binding.copy_if_missing; } if ( nativeField.native_media ) { binding.native_media = true; } if ( nativeField.required === true ) { binding.required = true; } binding.id = 'nova_role_' + roleId + '_' + hash; binding.source = rolePath( label ) + '_' + hash; binding.label = label; return binding; }
	function customRoleIssue( scope, depth ) {
		if ( ! scope || ( depth || 0 ) > 8 ) { return ''; }
		for ( var binding of scope.bindings || [] ) {
			if ( ! /^nova_role_custom_/.test( binding.id || '' ) ) { continue; }
			if ( typeof binding.label !== 'string' || ! binding.label.trim() ) { return 'Give this custom content purpose a name before saving.'; }
			if ( typeof binding.instructions !== 'string' || ! binding.instructions.trim() ) { return 'Add guidance for each custom content purpose before saving.'; }
		}
		for ( var region of scope.regions || [] ) {
			for ( var child of [ region.prototype ].concat( Object.values( region.variants || {} ) ) ) {
				var issue = customRoleIssue( child, ( depth || 0 ) + 1 ); if ( issue ) { return issue; }
			}
		}
		return scope.custom_fields ? customRoleIssue( scope.custom_fields, ( depth || 0 ) + 1 ) : '';
	}
	function visualContext( design, origin ) { var context = design && design.visual_preview, source = design && design.source_reference; if ( ! context || context.status !== 'available' || ! source || typeof context.session_id !== 'string' || ! context.session_id || typeof context.digest !== 'string' || ! context.digest || context.digest !== source.native_digest || context.reference_id !== source.reference_id || context.reference_type !== source.reference_type ) { return null; } var url; try { url = new URL( context.url, origin ); } catch ( error ) { return null; } if ( ! /^https?:$/.test( url.protocol ) || url.origin !== new URL( origin ).origin || ! Number.isSafeInteger( context.reference_id ) || context.reference_id < 1 || ! [ 'post', 'term' ].includes( context.reference_type ) ) { return null; } return Object.assign( {}, context, { url: url.href } ); }
	function canvasMessage( event, frame, context, fields ) { if ( ! frame || ! context || event.source !== frame.contentWindow || event.origin !== 'null' || ! event.data || event.data.source !== 'nova-recipe-canvas' || event.data.sessionId !== context.session_id || event.data.digest !== context.digest || event.data.referenceId !== context.reference_id || event.data.referenceType !== context.reference_type || ! [ 'ready', 'bindings', 'pick', 'unbound', 'term-highlight' ].includes( event.data.type ) ) { return null; }
		var data = event.data;
		if ( data.type !== 'pick' ) { return data; }
		if ( ! Array.isArray( data.field_ids ) || data.field_ids.length > 2000 ) { return null; }
		var writable = new Map();
		( fields || [] ).forEach( function ( field ) { if ( field.writable === true ) { writable.set( field.field_id, field ); } } );
		var picked = [];
		data.field_ids.forEach( function ( id ) {
			if ( writable.has( id ) ) { picked.push( writable.get( id ) ); writable.delete( id ); }
		} );
		return picked.length ? { type: 'pick', fields: picked } : null;
	}
	function referenceGeometry( available, view, desktopWidth ) { var width = view === 'mobile' ? 390 : Number.isInteger( desktopWidth ) && desktopWidth >= 1200 && desktopWidth <= 2560 ? desktopWidth : 1440, height = view === 'mobile' ? 760 : 900, scale = Math.min( 1, Math.max( 0, available ) / width ); return { width: width, height: height, scale: scale, visibleWidth: width * scale, visibleHeight: height * scale }; }
	function mergeContent( base, additions ) { Object.keys( additions ).forEach( function ( key ) { if ( [ '__proto__', 'prototype', 'constructor' ].includes( key ) ) { throw new Error( 'This sample contains an unsupported content key.' ); } if ( ! Object.prototype.hasOwnProperty.call( base, key ) ) { base[ key ] = copy( additions[ key ] ); } else if ( base[ key ] && additions[ key ] && typeof base[ key ] === 'object' && typeof additions[ key ] === 'object' ) { mergeContent( base[ key ], additions[ key ] ); } } ); return base; }
	function clearOptionalRegions( scope, content, depth, metadata ) { depth = depth || 0; if ( depth > 8 ) { return content; } ( scope.regions || [] ).forEach( function ( region ) { if ( ! region.source ) { return; } var limits = regionLimits( metadata, region ), value = contentValue( content, region.source ); if ( ! limits.required ) { setContentValue( content, region.source, region.kind === 'repeat' || region.context === 'parent' ? [] : false ); } else if ( Array.isArray( value ) ) { value.forEach( function ( item ) { var variant = region.variant_by && contentValue( item, region.variant_by ), prototype = variant && region.variants ? region.variants[ variant ] : region.prototype; if ( item && typeof item === 'object' && prototype ) { clearOptionalRegions( prototype, item, depth + 1, scopeSampleMetadata( metadata, region, variant ) ); } } ); } } ); if ( scope.custom_fields ) { clearOptionalRegions( scope.custom_fields, content, depth + 1, metadata && metadata.customFields ); } return content; }
	function compatibleExample( value, format, required ) { return format === 'number' ? typeof value === 'number' && Number.isFinite( value ) : format === 'boolean' ? typeof value === 'boolean' : typeof value === 'string' && ( ! required || value !== '' ); }
	function fieldRules( field ) { var rules = field && field.constraints || {}, parts = []; if ( field && field.required === true ) { parts.push( 'Required by the site’s field definition' ); } if ( Array.isArray( rules.enum ) ) { parts.push( 'Allowed values: ' + rules.enum.map( String ).join( ', ' ) ); } if ( rules.minimum !== undefined ) { parts.push( 'Minimum: ' + rules.minimum ); } if ( rules.maximum !== undefined ) { parts.push( 'Maximum: ' + rules.maximum ); } if ( rules.minLength !== undefined ) { parts.push( 'Minimum length: ' + rules.minLength ); } if ( rules.maxLength !== undefined ) { parts.push( 'Maximum length: ' + rules.maxLength ); } if ( rules.format ) { parts.push( 'Format: ' + rules.format ); } return parts.join( ' · ' ); }
	function regionLimits( metadata, region ) { var limits = metadata && metadata.regionMeta && metadata.regionMeta[ region.id ] && metadata.regionMeta[ region.id ].limits || metadata && ( metadata.containers || [] ).find( function ( item ) { return item.target === region.target; } ) || {}, minimum = Math.max( 0, Number.isInteger( limits.min_items ) ? limits.min_items : limits.required === true ? 1 : 0 ), maximum = Math.min( region.max_items || 500, Number.isInteger( limits.max_items ) && limits.max_items > 0 ? limits.max_items : 500 ); return { minimum: minimum, maximum: maximum, required: limits.required === true || minimum > 0 }; }
	function compatibleFieldExample( value, binding, field ) { if ( ! compatibleExample( value, binding.format, binding.required ) ) { return false; } var rules = field && field.constraints || {}; if ( typeof value === 'number' && ( rules.type === 'integer' && ! Number.isInteger( value ) || typeof rules.minimum === 'number' && value < rules.minimum || typeof rules.maximum === 'number' && value > rules.maximum ) ) { return false; } if ( Array.isArray( rules.enum ) && ! rules.enum.includes( value ) ) { return false; } if ( typeof value !== 'string' ) { return true; } var length = Array.from( value ).length; if ( typeof rules.minLength === 'number' && length < rules.minLength || typeof rules.maxLength === 'number' && length > rules.maxLength ) { return false; } if ( rules.format === 'email' && ! /^[^\s@]+@[^\s@]+\.[^\s@]+$/.test( value ) ) { return false; } if ( rules.format === 'uri-reference' && ( /[<>\s]/.test( value ) || /^[a-z][a-z0-9+.-]*:/i.test( value ) && ! /^(https?|mailto|tel):/i.test( value ) ) ) { return false; } var kind = field && field.kind || ''; if ( kind === 'date_picker' && ! /^\d{8}$/.test( value ) || kind === 'date_time_picker' && ! /^\d{4}-\d{2}-\d{2} (?:[01]\d|2[0-3]):[0-5]\d:[0-5]\d$/.test( value ) || kind === 'time_picker' && ! /^(?:[01]\d|2[0-3]):[0-5]\d:[0-5]\d$/.test( value ) ) { return false; } return true; }
	function mergeInputScopes( scopes ) { var result = { bindings: [], regions: [] }; scopes.forEach( function ( scope ) { ( scope.bindings || [] ).forEach( function ( binding ) { var existing = result.bindings.find( function ( item ) { return item.source === binding.source; } ); if ( ! existing ) { result.bindings.push( copy( binding ) ); } else { existing.required = existing.required || binding.required; } } ); ( scope.regions || [] ).forEach( function ( region ) { var existing = result.regions.find( function ( item ) { return item.source === region.source && item.kind === region.kind && ( item.context || 'item' ) === ( region.context || 'item' ) && item.variant_by === region.variant_by; } ); if ( ! existing ) { existing = copy( region ); result.regions.push( existing ); } else { existing.prototype = Object.assign( {}, existing.prototype, mergeInputScopes( [ existing.prototype, region.prototype ] ) ); existing.max_items = Math.min( existing.max_items || 500, region.max_items || 500 ); Object.keys( region.variants || {} ).forEach( function ( name ) { existing.variants = existing.variants || {}; existing.variants[ name ] = existing.variants[ name ] ? Object.assign( {}, existing.variants[ name ], mergeInputScopes( [ existing.variants[ name ], region.variants[ name ] ] ) ) : copy( region.variants[ name ] ); } ); } } ); } ); return result; }
	function scopeSampleMetadata( metadata, region, variant ) { if ( ! metadata ) { return undefined; } var row = metadata.regionMeta && metadata.regionMeta[region.id] || {}; if ( variant ) { row = row.variants_meta && row.variants_meta[variant] || row; } return { fields: row.fields || [], containers: row.containers || [], regionMeta: metadata.regionMeta }; }
	function seedScope( scope, count, depth, example, metadata ) {
		var content = {}; count = count || 1; depth = depth || 0; example = example || {}; if ( depth > 8 ) { return content; }
		function assign( path, value ) { var existing = contentValue( content, path ); if ( existing && value && typeof existing === 'object' && typeof value === 'object' ) { mergeContent( existing, value ); } else if ( existing === undefined ) { setContentValue( content, path, value ); } }
		( scope.bindings || [] ).forEach( function ( binding ) { if ( ! binding.source ) { return; } var field = metadata && ( metadata.fields || [] ).find( function ( item ) { return item.target === binding.target; } ), value = contentValue( example, binding.source ); if ( ! compatibleFieldExample( value, binding, field ) && field ) { value = field.current_value === undefined ? field.value : field.current_value; if ( ( ! compatibleFieldExample( value, binding, field ) || typeof value === 'string' && ! value.trim() ) && compatibleFieldExample( field.sample, binding, field ) ) { value = field.sample; } } if ( ! compatibleFieldExample( value, binding, field ) ) { value = binding.target ? contentValue( scope.blueprint || scope.native || {}, binding.target ) : undefined; } if ( ! compatibleFieldExample( value, binding, field ) ) { value = binding.format === 'number' ? 0 : binding.format === 'boolean' ? false : binding.format === 'url' ? 'https://example.com/' : binding.format === 'html' ? '<p>Example content.</p>' : binding.label || 'Example content'; } assign( binding.source, value ); } );
		( scope.regions || [] ).forEach( function ( region ) {
			var previous = contentValue( example, region.source );
			if ( region.context === 'parent' ) { mergeContent( content, seedScope( region.prototype, count, depth + 1, example, scopeSampleMetadata( metadata, region ) ) ); if ( contentValue( content, region.source ) === undefined ) { assign( region.source, [ { question: 'Example question?', answer: '<p>Example answer.</p>' } ] ); } }
			else if ( region.kind === 'repeat' ) { var variants = Object.keys( region.variants || {} ), limits = regionLimits( metadata, region ); assign( region.source, Array.from( { length: Math.max( limits.minimum, Math.min( depth > 1 ? 1 : count, limits.maximum ) ) }, function ( _, index ) { var prior = Array.isArray( previous ) ? previous[ index ] || previous[ 0 ] || {} : {}, variant = variants.length ? variants[ index % variants.length ] : '', item = seedScope( variant ? region.variants[ variant ] : region.prototype, count, depth + 1, prior, scopeSampleMetadata( metadata, region, variant ) ); if ( variant && region.variant_by ) { setContentValue( item, region.variant_by, variant ); } if ( region.projection ) { setContentValue( item, region.projection.group_by, 'Group ' + ( Math.floor( index / 2 ) + 1 ) ); if ( region.projection.title_source ) { setContentValue( item, region.projection.title_source, 'Group ' + ( Math.floor( index / 2 ) + 1 ) ); } } return item; } ) ); }
			else { assign( region.source, seedScope( region.prototype, count, depth + 1, previous && typeof previous === 'object' ? previous : {}, scopeSampleMetadata( metadata, region ) ) ); }
		} ); return content;
	}
	function fieldInside( field, region ) { var prefix = region.target + '/', suffix = field.target.startsWith( prefix ) ? field.target.slice( prefix.length ).split( '/' )[ 0 ] : ''; return /^[0-9]+$/.test( suffix ) && Number( suffix ) >= region.start && Number( suffix ) < region.start + region.count; }
	function pairedTitleInside( field, region, builder ) { if ( builder !== 'elementor' || ! region.target.endsWith( '/elements' ) ) { return false; } var parent = region.target.slice( 0, -9 ), prefix = parent + '/settings/', suffix = field.target.startsWith( prefix ) ? field.target.slice( prefix.length ) : '', match = /^(?:tabs\/([0-9]+)\/tab_title|items\/([0-9]+)\/item_title)$/.exec( suffix ), index = match ? Number( match[1] || match[2] ) : -1; return !! match && index >= region.start && index < region.start + region.count; }
	function overlap( a, b ) { return a.target === b.target && ( a.count === 0 || b.count === 0 || a.start < b.start + b.count && b.start < a.start + a.count ) || fieldInside( { target: a.target }, b ) || fieldInside( { target: b.target }, a ); }
	function moveBindings( owner, region, builder ) { owner.bindings = ( owner.bindings || [] ).filter( function ( binding ) { if ( pairedTitleInside( binding, region, builder ) ) { return false; } if ( ! fieldInside( binding, region ) ) { return true; } var suffix = binding.target.slice( region.target.length + 1 ).split( '/' ), index = Number( suffix.shift() ) - ( region.prototype_start === undefined ? region.start : region.prototype_start ), relative = '/' + index + ( suffix.length ? '/' + suffix.join( '/' ) : '' ), next = ( region.prototype.bindings || [] ).find( function ( item ) { return item.target === relative; } ); if ( next ) { next.instructions = binding.instructions || next.instructions; next.label = binding.label || next.label; next.required = binding.required; if ( binding.source.startsWith( '/custom/' ) ) { next.source = binding.source; } } return false; } ); }
	function ancestorContext( scope, target ) { for ( var region of scope.regions || [] ) { if ( region === target || region.id === target.id ) { return { regions: [ region ], variants: [ null ] }; } for ( var name of [ '' ].concat( Object.keys( region.variants || {} ) ) ) { var found = ancestorContext( name ? region.variants[ name ] : region.prototype, target ); if ( found ) { return { regions: [ region ].concat( found.regions ), variants: [ name || null ].concat( found.variants ) }; } } } return null; }
	function ancestorChain( scope, target ) { var context = ancestorContext( scope, target ); return context ? context.regions : null; }
	function sources( value ) {
		var result = Array.isArray( value ) ? value : Object.keys( value || {} ).map( function ( key ) { var item = value[ key ]; return typeof item === 'string' ? { path: item, label: key } : Object.assign( { path: key }, item ); } );
		return result.filter( function ( item ) { return item && typeof ( item.path || item.source ) === 'string'; } ).map( function ( item ) { return Object.assign( {}, item, { path: item.path || item.source, label: item.label || item.name || item.path || item.source } ); } );
	}
	function catalogResult( result ) {
		if ( ! result || ! Array.isArray( result.resources ) || ! Array.isArray( result.builders ) ) { throw new Error( 'The template choices could not be verified. Reload to try again.' ); }
		var ids = new Set(); result.resources.forEach( function ( item ) { if ( ! item || typeof item.id !== 'string' || typeof item.label !== 'string' || ids.has( item.id ) ) { throw new Error( 'A destination could not be verified.' ); } ids.add( item.id ); } );
		ids = new Set(); result.builders.forEach( function ( item ) { if ( ! item || typeof item.id !== 'string' || typeof item.label !== 'string' || ids.has( item.id ) ) { throw new Error( 'A builder could not be verified.' ); } ids.add( item.id ); } ); return copy( result );
	}
	function editorialField( field ) {
		var key = field.custom_field_key || field.key || field.name || '';
		return ! /^(?:_nova_|nova_batch_|yoast_head(?:_json)?$|barcode$)/i.test( key ) && ! /_translation_snapshots$/i.test( key );
	}
	function designResult( result, builder ) {
		if ( ! result || ! result.blueprint || typeof result.seal !== 'string' || ! result.seal || ! Array.isArray( result.fields ) || ! Array.isArray( result.containers ) ) { throw new Error( 'The native design could not be verified. Nothing was replaced.' ); }
		if ( result.builder && builder !== 'auto' && result.builder !== builder ) { throw new Error( 'The returned design belongs to a different builder.' ); }
		result.fields.forEach( function ( field ) { if ( ! field || typeof field.target !== 'string' || typeof field.label !== 'string' ) { throw new Error( 'The design returned an unsupported field.' ); } } );
		if ( builder === 'auto' && ( ! result.builder || result.builder === 'auto' ) ) { throw new Error( 'The reference builder could not be verified.' ); }
		var design = Object.assign( copy( result ), { builder: builder === 'auto' ? result.builder : builder, sources: sources( result.sources ), declared_term_fields: declarationMap( result.declared_term_fields ) } );
		// Filter presentation only. Keep the sealed blueprint and saved recipe authority intact.
		design.fields = design.fields.filter( editorialField );
		design.excluded_fields = ( design.excluded_fields || [] ).filter( editorialField );
		if ( Array.isArray( design.preview_fields ) ) { design.preview_fields = design.preview_fields.filter( editorialField ); }
		return design;
	}
	function recipeFrom( design, mode ) {
		var recipe = design.recipe_preset ? copy( design.recipe_preset ) : { format: 'nova-layout-recipe/v1', builder: design.builder, blueprint: copy( design.blueprint ), bindings: [], regions: [] };
		recipe.format = 'nova-layout-recipe/v1'; recipe.builder = design.builder; recipe.blueprint = copy( design.blueprint ); recipe.mode = mode === 'article' ? 'static' : mode; recipe.bindings = recipe.bindings || []; recipe.regions = [ 'static', 'article' ].includes( mode ) ? [] : recipe.regions || []; return recipe;
	}
	function storedPresentationKeys( design ) { return Object.keys( design.blueprint.theme_presentation && design.blueprint.theme_presentation.meta || {} ).filter( function ( key ) { return key !== '_crdt_document'; } ).sort(); }
	function setPresentationKeys( design, keys ) {
		var selected = keys.slice().sort();
		if ( same( selected, storedPresentationKeys( design ) ) ) { delete design.pendingPresentationKeys; }
		else { design.pendingPresentationKeys = selected; }
	}
	function defaultPresentationSelection( design ) {
		var choices = design.presentation_choices;
		if ( choices && choices.inventory && ! design.blueprint.theme_presentation ) {
			var fields = choices.inventory.fields || {};
			setPresentationKeys( design, Object.keys( fields ).filter( function ( key ) { return fields[ key ].template_setting === true; } ) );
		}
	}
	function fingerprint( state ) { return JSON.stringify( { resource_id: state.resourceId, posting_page_type: hasPageType( state.resourceId ) ? state.postingPageType : undefined, posting_page_types: hasPageType( state.resourceId ) ? selectedPageTypes( state ) : undefined, label: state.label, recipe: state.recipe, seal: state.design && state.design.seal, presentation: state.design && state.design.pendingPresentationKeys, source_reference: state.design && state.design.source_reference, source_receipt: state.design && state.design.source_receipt, acf_seal: state.customEnabled && state.customDesign && state.customDesign.seal } ); }

	function defaultContent( count ) {
		return { title: 'A useful guide for your audience', intro: '<p>A clear introduction to the topic.</p>', sections: Array.from( { length: count || 2 }, function ( _, index ) { return { title: 'Section ' + ( index + 1 ), body: '<p>Helpful detail for this section, with <strong>important points</strong> and a useful explanation.</p>', faqs: [ { question: 'What should I know?', answer: '<p>A concise and useful answer.</p>' } ], images: [ { url: '', alt: 'Example illustration' } ], children: [ { title: 'A related detail', body: '<p>Supporting information inside the section.</p>', children: [] } ], mobile_group: index < 2 ? 'Getting started' : 'More detail', mobile_title: index < 2 ? 'Getting started' : 'More detail', layout: '' }; } ), faqs: [ { question: 'How does this work?', answer: '<p>A practical answer with enough detail.</p>' } ], cta: { title: 'Take the next step', body: '<p>Find the help you need.</p>', url: 'https://example.com/' }, image: { url: '', alt: 'Main illustration' } };
	}
	function draftResult( result, operation, origin ) {
		if ( ! result || ! Number.isSafeInteger( Number( result.id || result.post_id ) ) || Number( result.id || result.post_id ) < 1 || result.status !== 'draft' || ( result.operation_id && result.operation_id !== operation ) ) { throw new Error( 'The draft response could not be verified. Try the recovery lookup again.' ); }
		var checked = copy( result ); [ 'edit_url', 'view_url', 'preview_url' ].forEach( function ( key ) { if ( checked[ key ] ) { var url; try { url = new URL( checked[ key ], origin ); } catch ( error ) { throw new Error( 'The draft returned an unsupported link.' ); } if ( url.origin !== new URL( origin ).origin || ! /^https?:$/.test( url.protocol ) ) { throw new Error( 'The draft returned a link outside this WordPress site.' ); } checked[ key ] = url.href; } } ); return checked;
	}
	function safeStorage( win ) { try { return win.sessionStorage; } catch ( error ) { return undefined; } }
	function operationStore( storage, key ) { return { read: function () { try { var value = JSON.parse( storage.getItem( key ) || 'null' ); return value && /^[a-f0-9]{8}-[a-f0-9]{4}-[1-8][a-f0-9]{3}-[89ab][a-f0-9]{3}-[a-f0-9]{12}$/i.test( value.operation_id ) && typeof value.id === 'string' && Number.isInteger( value.revision ) && value.revision > 0 ? value : null; } catch ( error ) { return null; } }, remember: function ( value ) { try { storage.setItem( key, JSON.stringify( value ) ); } catch ( error ) { /* In-memory recovery remains available. */ } }, forget: function () { try { storage.removeItem( key ); } catch ( error ) { /* Storage may be disabled by the browser. */ } } }; }
	function createController( options ) {
		var state = { catalog: null, resourceId: options.resourceId || '', postingPageType: defaultPageType( options.resourceId || '' ), mode: 'static', builder: '', design: null, recipe: null, customDesign: null, customEnabled: false, declaredTermFields: {}, regionMeta: {}, step: 1, highestStep: 1, busy: false, feedback: '', error: false, builderConflict: [], label: '', id: '', revision: 0, baseline: '', content: defaultContent( 2 ), reviewDraft: null, haloPreview: null, pendingReview: null, designSerial: 0 };
		var request = options.request, notify = options.change || function () {}, confirm = options.confirm || function () { return true; };
		var modeChosen = false, pageTypeChosen = false, replacementApprovals = [];
		function emit() { notify( state ); }
		function feedback( text, error ) { state.feedback = text; state.error = !! error; state.feedbackAtSave = false; }
		function invalidate() { if ( options.inputsChanged ) { options.inputsChanged( state ); } }
		function dirty() { return !! state.recipe && fingerprint( state ) !== state.baseline; }
		function resource() { return state.catalog && state.catalog.resources.find( function ( item ) { return item.id === state.resourceId; } ); }
		function supportedBuilder( id ) { return state.catalog && builderChoices( state.catalog.builders, resource(), state.mode ).find( function ( item ) { return item.id === id; } ); }
		function canStep( step ) { if ( step === 1 ) { return true; } if ( ! Number.isInteger( step ) || step < 1 || step > STEPS.length || step > state.highestStep || ! manualResource( resource() ) || ! supportedBuilder( state.builder ) ) { return false; } if ( step >= 3 && ! state.design ) { return false; } return true; }
		function seedSavedSamples() {
			var count = 2;
			mergeContent( state.content, seedScope( state.recipe, count, 0, state.content, { fields: state.design.fields, regionMeta: state.regionMeta } ) );
			if ( state.customEnabled && state.customDesign ) {
				mergeContent( state.content, seedScope( state.recipe.custom_fields, count, 0, state.content, { fields: state.customDesign.fields, regionMeta: state.regionMeta } ) );
			}
		}
		function change( callback, rerender ) { var previous = fingerprint( state ); callback( state ); state.haloPreview = null; state.articlePreview = null; if ( state.customEnabled && state.customDesign && state.recipe ) { state.recipe.custom_fields = state.recipe.custom_fields || recipeFrom( state.customDesign, state.mode ); } else if ( state.recipe ) { delete state.recipe.custom_fields; } if ( previous !== fingerprint( state ) ) { invalidate(); } if ( rerender !== false ) { emit(); } else if ( options.inputsChanged ) { options.inputsChanged( state ); } }
		function syncFeedback( result, restored ) {
			var sync = result.posting_sync; state.postingSync = sync || null; state.postingSupport = result.posting_support || null;
			var page = state.resourceId.startsWith( 'post_type:' ), confirmed = page ? confirmedPageDefault( sync, state.revision, selectedPageTypes( state ) ) : sync && sync.status === 'synced' && sync.recipe_revision === state.revision && Number.isSafeInteger( sync.template_revision ) && sync.template_revision > 0 && typeof sync.template_id === 'string' && sync.template_id;
			if ( confirmed ) { feedback( page ? selectedTypeLabel( state ) + ( selectedPageTypes( state ).length > 1 ? ' routing' : sync.route_prefix ? ' URL route ' + sync.route_prefix : ' default' ) + ' confirmed by posting service ' + ( restored ? 'when this revision was saved or synchronized' : 'for saved revision ' + state.revision ) + ' (template revision ' + sync.template_revision + ').' : 'Saved revision ' + state.revision + ' synced to posting service (template revision ' + sync.template_revision + '). New deliveries will use this mapping.' ); }
			else if ( sync ) { feedback( 'Revision ' + state.revision + ' is saved locally, but its posting-service default is not confirmed. ' + ( sync.status === 'failed' && sync.message || 'Retry synchronization.' ), true ); }
			else { feedback( 'Creation default saved locally. Its posting-service default has not been confirmed.' + ( result.posting_support && result.posting_support.supported === false && result.posting_support.reason ? ' ' + result.posting_support.reason : '' ) ); }
		}
		async function run( callback, showAtSave ) { if ( state.busy ) { return; } state.busy = true; state.builderConflict = []; feedback( '', false ); emit(); try { await callback(); } catch ( error ) { if ( error && error.code === 'nova_recipe_builder_ambiguous' && error.data && Array.isArray( error.data.detected_builders ) ) { state.builderConflict = error.data.detected_builders.filter( function ( id ) { return typeof id === 'string' && supportedBuilder( id ); } ); } feedback( message( error ), true ); } finally { state.feedbackAtSave = !! showAtSave; state.busy = false; emit(); } }
		function resetDesign() { state.termLocale = ""; state.widgetLocale = ""; feedback( '', false ); state.articlePreview = null; state.design = null; state.recipe = null; state.customDesign = null; state.customEnabled = false; state.declaredTermFields = {}; state.regionMeta = {}; state.id = ''; state.revision = 0; state.postingSync = null; state.postingSupport = null; state.baseline = ''; state.highestStep = 2; invalidate(); }
		async function regionMetadata( recipe, design, parent, variant, chain, variants ) { for ( var region of recipe.regions || [] ) { var payload = { design: { blueprint: design.blueprint, seal: design.seal, builder: design.builder }, target: region.target, start: region.start, count: region.count, prototype_start: region.prototype_start === undefined ? region.start : region.prototype_start, prototype_count: region.prototype_count === undefined ? 1 : region.prototype_count, source: region.source, kind: region.kind, label: region.label }; if ( parent ) { payload.parent_region = parent; payload.parent_chain = copy( chain || [ parent ] ); payload.parent_variants = copy( variants || payload.parent_chain.map( function () { return null; } ) ); payload.parent_variants[ payload.parent_variants.length - 1 ] = variant || null; if ( variant ) { payload.variant = variant; } } if ( payload.count === 0 ) { delete payload.prototype_start; delete payload.prototype_count; } var result = await request( '/region', payload ); if ( ! result || ! result.region ) { throw new Error( 'The saved native region could not be inspected. Your saved template is retained.' ); } state.regionMeta[ region.id ] = { limits: copy( result.collection_limits || {} ), fields: copy( result.fields || [] ), containers: copy( result.containers || [] ), sources: sources( result.sources || design.sources ), layouts: copy( result.layouts || [] ), variants_meta: copy( result.variants_meta || {} ) }; await regionMetadata( region.prototype, design, region, undefined, ( chain || [] ).concat( [ region ] ), ( payload.parent_variants || [] ).concat( [ null ] ) ); for ( var name of Object.keys( region.variants || {} ) ) { await regionMetadata( region.variants[ name ], design, region, name, ( chain || [] ).concat( [ region ] ), ( payload.parent_variants || [] ).concat( [ null ] ) ); } } }
		async function applyPresentationSelection() {
			var design = state.design, keys = design.pendingPresentationKeys;
			if ( ! keys ) { return; }
			var result = designResult( await request( '/presentation', {
				resource_id: state.resourceId, mode: state.mode, selected_keys: keys,
				design: { builder: state.builder, blueprint: design.blueprint, seal: design.seal },
				source_reference: design.source_reference, source_receipt: design.source_receipt,
				presentation_choices: design.presentation_choices, presentation_seal: design.presentation_seal
			} ), state.builder );
			if ( ! same( storedPresentationKeys( result ), keys ) ) { throw new Error( 'The selected page settings could not be confirmed. Your selections are kept.' ); }
			if ( ( state.recipe.bindings || [] ).some( function ( binding ) { return ! result.fields.some( function ( field ) { return field.target === binding.target && fieldFormats( field ).includes( binding.format ); } ); } ) ) { throw new Error( 'The captured content fields changed. Recapture the example before continuing.' ); }
			delete result.pendingPresentationKeys;
			state.recipe.blueprint = copy( result.blueprint ); state.design = result;
		}
		async function loadProfile( id, saved ) {
			var result = saved || await request( '/profile?id=' + encodeURIComponent( id ) );
			if ( ! result || result.id !== id || ! Number.isInteger( result.revision ) || result.revision < 1 || ! result.recipe || ! result.design || ! manualResource( state.catalog.resources.find( function ( item ) { return item.id === result.resource_id; } ) ) ) { throw new Error( 'This saved template could not be verified. No template was changed.' ); }
			var design = designResult( result.design, result.recipe.builder ); state.resourceId = result.resource_id; state.postingPageType = result.posting_page_type || defaultPageType( result.resource_id ); state.postingPageTypes = copy( result.posting_page_types || [ state.postingPageType ] ); state.mode = result.recipe.article ? 'article' : result.recipe.mode; state.builder = result.recipe.builder; state.design = design; state.recipe = copy( result.recipe ); state.customDesign = result.custom_fields_design ? designResult( result.custom_fields_design, 'acf' ) : null; state.customEnabled = !! state.recipe.custom_fields; state.label = result.label || ''; state.id = result.id; state.revision = result.revision; state.regionMeta = copy( result.region_meta || {} ); state.content = copy( result.content || design.sample || defaultContent( 2 ) ); if ( Array.isArray( state.content ) && ! state.content.length ) { state.content = {}; } state.highestStep = STEPS.length; state.step = 3; state.baseline = fingerprint( state );
			await regionMetadata( state.recipe, state.design ); if ( state.customEnabled && state.customDesign ) { await regionMetadata( state.recipe.custom_fields, state.customDesign ); }
			if ( ! result.content || ! Object.keys( result.content ).length ) { seedSavedSamples(); }
			state.declaredTermFields = declarationMap( design.declared_term_fields ); syncFeedback( result, true );
		}
		return {
			state: state, dirty: dirty, canStep: canStep, resource: resource,
			init: function () { return run( async function () { state.catalog = catalogResult( await request( '/catalog' ) ); if ( state.resourceId && ! manualResource( resource() ) ) { throw new Error( 'Choose a client-configurable destination from Layouts.' ); } if ( ! state.resourceId ) { var first = state.catalog.resources.find( manualResource ); state.resourceId = first ? first.id : ''; state.postingPageType = defaultPageType( state.resourceId ); } var builder = builderChoices( state.catalog.builders, resource(), state.mode ).find( function ( item ) { return item.available !== false; } ); state.builder = builder ? builder.id : ''; if ( options.profileId ) { await loadProfile( options.profileId ); } } ); },
			selectResource: function ( id ) { if ( state.busy || id === state.resourceId || ! manualResource( state.catalog.resources.find( function ( item ) { return item.id === id; } ) ) || ( dirty() && ! confirm( 'Change destination and discard this unsaved template?' ) ) ) { return false; } pageTypeChosen = false; state.resourceId = id; state.postingPageType = defaultPageType( id ); state.postingPageTypes = [ state.postingPageType ]; state.label = ''; if ( [ 'mixed', 'rules' ].includes( state.mode ) ) { state.mode = 'static'; } if ( state.mode === 'article' && ! builderChoices( state.catalog.builders, resource(), 'article' ).some( function ( item ) { return item.available !== false; } ) ) { state.mode = 'static'; } resetDesign(); if ( ! supportedBuilder( state.builder ) ) { var first = builderChoices( state.catalog.builders, resource(), state.mode ).find( function ( item ) { return item.available !== false; } ); state.builder = first ? first.id : ''; } state.step = 1; emit(); return true; },
			selectPageType: function ( type ) { if ( state.busy || ! hasPageType( state.resourceId ) || ! [ 'service', 'informative', 'category' ].includes( type ) || isProductTaxonomy( state.resourceId ) && type !== 'category' ) { return false; } pageTypeChosen = true; change( function () { state.postingPageType = type; state.postingPageTypes = [ type ]; state.postingSync = null; feedback( 'NOVA page type: ' + pageTypeLabel( type ) + '. Save the layout to confirm its posting-service default.' ); } ); return true; },
			togglePageType: function ( type, enabled ) {
				if ( state.busy || ! hasPageType( state.resourceId ) || ! [ 'service', 'informative', 'category' ].includes( type ) || isProductTaxonomy( state.resourceId ) ) { return false; }
				var types = selectedPageTypes( state ).filter( function ( item ) { return item !== type; } ); if ( enabled ) { types.push( type ); }
				if ( ! types.length ) { feedback( 'Select at least one NOVA content type.', true ); emit(); return false; }
				pageTypeChosen = true; replacementApprovals = [];
				change( function () { state.postingPageTypes = [ 'service', 'informative', 'category' ].filter( function ( item ) { return types.includes( item ); } ); if ( ! state.id ) { state.postingPageType = state.postingPageTypes[0]; } state.postingSync = null; feedback( 'Save to use this layout for ' + selectedTypeLabel( state ) + ' content.' ); } ); return true;
			},
			selectMode: function ( mode ) {
                if ( state.busy || ! [ 'static', 'dynamic', 'mixed', 'rules', 'article' ].includes( mode ) ) { return false; }
                var selected = mode === 'dynamic' ? 'article' : mode;
                if ( selected === 'article' && ! builderChoices( state.catalog ? state.catalog.builders : [], resource(), 'article' ).some( function ( item ) { return item.available !== false; } ) ) {
                    feedback( 'Dynamic templates currently require Gutenberg on a WordPress post destination.', true ); emit(); return false;
                }
                // Older region-based recipes remain editable under Static without changing their stored mode.
                if ( selected === state.mode || mode === 'static' && displayMode( state.mode ) === 'static' ) { modeChosen = true; return false; }
                if ( state.recipe && ! confirm( 'Change template type and reload the design? Your unsaved content rules will be replaced.' ) ) { return false; }
                modeChosen = true; state.mode = selected; resetDesign();
                if ( ! supportedBuilder( state.builder ) ) {
                    var first = builderChoices( state.catalog ? state.catalog.builders : [], resource(), state.mode ).find( function ( item ) { return item.available !== false; } );
                    state.builder = first ? first.id : '';
                }
                state.step = 1; emit(); return true;
            },
			selectBuilder: function ( id ) { if ( state.busy || id === state.builder || ! supportedBuilder( id ) || ( state.recipe && ! confirm( 'Change builder and discard this unsaved design?' ) ) ) { return false; } state.builder = id; resetDesign(); emit(); return true; },
			go: function ( step ) {
				if ( state.busy || ! canStep( step ) ) { return false; }
				state.step = step; emit(); return true;
			},
			next: function () {
				if ( ! state.busy && state.step === 1 && manualResource( resource() ) && supportedBuilder( state.builder ) ) { state.highestStep = Math.max( state.highestStep, 2 ); }
				return this.go( state.step + 1 );
			},
			capture: function ( referenceId, explicitBuilder, fresh ) { return run( async function () {
				var referenceUrl = '';
				if ( typeof referenceId === 'string' ) {
					var url; try { url = new URL( referenceId, options.origin ); } catch ( error ) { throw new Error( 'Use a valid local reference URL.' ); }
					if ( url.origin !== new URL( options.origin ).origin || ! /^https?:$/.test( url.protocol ) ) { throw new Error( 'Choose a reference URL on this WordPress site.' ); }
					referenceUrl = url.href; referenceId = 0;
				}
				if ( ! manualResource( resource() ) || ! supportedBuilder( state.builder ) || ! Number.isSafeInteger( referenceId ) || referenceId < 0 ) { throw new Error( 'Choose a valid design reference.' ); }
				var captured = !! ( referenceId || referenceUrl ), builder = captured ? explicitBuilder || 'auto' : state.builder;
				if ( builder !== 'auto' && ( ! supportedBuilder( builder ) || supportedBuilder( builder ).capture === false ) ) { throw new Error( 'Choose a supported provider for this example.' ); }
				var payload = { builder: builder, mode: state.mode, resource_id: state.resourceId, reference_id: referenceId, manual_selection: true };
				if ( referenceUrl ) { payload.reference_url = referenceUrl; }
				var source = state.design && state.design.source_reference;
				if ( captured && ! fresh ) {
					payload.resume = {};
					if ( state.recipe ) {
						payload.resume.current_reference_id = source && source.resource_id === state.resourceId && ( builder === 'auto' || builder === state.builder ) ? source.reference_id : 0;
					} else {
						if ( modeChosen ) { payload.resume.mode = state.mode; }
						if ( pageTypeChosen ) { payload.resume.posting_page_type = state.postingPageType; payload.resume.posting_page_types = selectedPageTypes( state ); }
					}
				}
				var currentId = payload.resume && payload.resume.current_reference_id;
				if ( referenceId && currentId === referenceId ) {
					state.step = 3; feedback( 'Continuing with your current mapping for this example.' ); return;
				}
				function allowReplacement() { return ! state.recipe || ! ( dirty() || state.id ) || confirm( 'Load this design and replace the current content rules? The saved history and original page are retained.' ); }
				var resolveFirst = currentId && referenceUrl;
				if ( ! resolveFirst && ! allowReplacement() ) { return; }
				var serial = ++state.designSerial, response = await request( '/design', payload );
				if ( serial !== state.designSerial ) { return; }
				if ( response && response.resume_current ) {
					if ( ! source || ! payload.resume || response.resume_current !== payload.resume.current_reference_id || response.resource_id !== state.resourceId ) { throw new Error( 'The selected example could not be verified. Your mapping is retained.' ); }
					state.step = 3; feedback( 'Continuing with your current mapping for this example.' ); return;
				}
				if ( response && response.resume_profile ) {
					var saved = response.resume_profile, savedSource = saved.source_reference;
					if ( state.recipe || ! payload.resume || saved.resource_id !== state.resourceId || ! savedSource || savedSource.resource_id !== state.resourceId || ( referenceId && savedSource.reference_id !== referenceId ) || ( builder !== 'auto' && saved.builder !== builder ) ) { throw new Error( 'The saved template does not match this example and destination.' ); }
					await loadProfile( saved.id, saved ); return;
				}
				var result = designResult( response, builder );
				if ( ! supportedBuilder( result.builder ) ) { throw new Error( 'The detected builder is not supported for this destination.' ); }
				if ( resolveFirst && ! allowReplacement() ) { return; }
				var retainedId = state.id, retainedRevision = state.revision;
				resetDesign(); state.id = retainedId; state.revision = retainedRevision; state.builder = result.builder; defaultPresentationSelection( result ); state.design = result;
				state.declaredTermFields = declarationMap( result.declared_term_fields ); state.recipe = recipeFrom( result, state.mode ); state.customDesign = result.custom_fields_design ? designResult( result.custom_fields_design, 'acf' ) : null;
				if ( [ 'static', 'article' ].includes( state.mode ) && state.resourceId.startsWith( 'post_type:' ) && ! Object.prototype.hasOwnProperty.call( state.recipe, 'seo_fields' ) && Object.keys( result.seo_field_choices || {} ).length ) {
					state.recipe.seo_fields = copy( result.seo_field_choices );
				}
				if ( state.customDesign && result.source_reference && result.source_reference.reference_type === 'term' ) { state.customEnabled = true; state.recipe.custom_fields = recipeFrom( state.customDesign, state.mode ); }
				state.content = copy( result.sample || defaultContent( 2 ) ); state.label = state.label || ( resource().label + ' content template' ); await regionMetadata( state.recipe, state.design ); state.highestStep = STEPS.length; state.step = 3;
				feedback( ( captured ? 'Design captured. Page content keeps its existing values until you assign a purpose. The original item stays unchanged.' : state.mode === 'article' ? 'Gutenberg ready. Configure the rules for each content element.' : 'Native starter ready. Choose the fields this template should fill.' ) + ( Object.keys( state.recipe.seo_fields || {} ).length ? ' SEO title and meta description are selected under SEO metadata.' : '' ) );
			} ); },
			edit: function ( callback, rerender ) { if ( ! state.busy && state.recipe ) { change( callback, rerender ); } },
			selectPresentation: function ( keys ) {
				if ( state.busy || ! state.design || ! state.design.presentation_choices ) { return; }
				setPresentationKeys( state.design, keys );
				invalidate();
			},
			captureReusableBlock: function ( target ) { return run( async function () {
				var block = state.design && ( state.design.reusable_blocks || [] ).find( function ( item ) { return item.target === target && item.mode === 'linked'; } );
				if ( ! state.recipe || ! [ 'flatsome', 'elementor' ].includes( state.builder ) || ! block ) { throw new Error( 'Choose a shared component from this captured design.' ); }
				if ( ( state.recipe.regions || [] ).some( function ( region ) { return fieldInside( { target: target }, region ); } ) ) { throw new Error( 'Remove the content region containing this shared component before capturing it, then rebuild that region using its captured fields.' ); }
				await applyPresentationSelection();
				var result = designResult( await request( '/reusable-block', { resource_id: state.resourceId, mode: state.mode, target: target,
					design: { builder: state.builder, blueprint: copy( state.design.blueprint ), seal: state.design.seal },
					source_reference: state.design.source_reference, source_receipt: state.design.source_receipt } ), state.builder );
				var captured = ( result.reusable_blocks || [] ).find( function ( item ) { return item.target === target && item.mode === 'captured'; } );
				if ( ! captured ) { throw new Error( 'The selected component was not captured. Your existing mapping is retained.' ); }
				var priorSource = state.design.source_reference, nextSource = result.source_reference;
				if ( priorSource && ( ! nextSource || nextSource.reference_id !== priorSource.reference_id || nextSource.reference_type !== priorSource.reference_type || nextSource.resource_id !== priorSource.resource_id ) ) { throw new Error( 'The captured block belongs to a different example. Your existing mapping is retained.' ); }
				if ( ( state.recipe.bindings || [] ).some( function ( binding ) { return ! result.fields.some( function ( field ) { return field.target === binding.target && field.writable !== false && fieldFormats( field ).includes( binding.format ); } ); } ) ) { throw new Error( 'An existing mapped field changed while capturing the shared component. Your mapping is retained; capture the example again before continuing.' ); }
				if ( state.recipe.widget_fallbacks ) { delete state.recipe.widget_fallbacks[target]; if ( ! Object.keys( state.recipe.widget_fallbacks ).length ) { delete state.recipe.widget_fallbacks; } }
                state.recipe.blueprint = copy( result.blueprint ); state.design = result; invalidate(); state.highestStep = Math.min( state.highestStep, STEPS.length ); state.step = 3;
				feedback( state.builder === 'elementor' ? 'Independent copy created for mapping. Each delivered page gets its own copy; the shared original and its other instances are never edited. Choose its fields below, then save.' : 'UX Block captured in this template. Choose which of its fields NOVA may change, then save. Other blocks remain linked.' );
			} ); },
			includeCustom: function ( enabled ) { return run( async function () {
				if ( enabled && ! state.customDesign && state.mode === 'static' && state.resourceId.startsWith( 'post_type:' ) && supportedBuilder( 'acf' ) ) {
					var source = state.design.source_reference;
					var design = await request( '/design', { resource_id: state.resourceId, builder: 'acf', mode: 'static', reference_id: source ? source.reference_id : 0, manual_selection: true } );
					state.customDesign = designResult( design, 'acf' );
				}
				if ( state.customDesign ) { change( function () { state.customEnabled = !! enabled; } ); if ( enabled ) { await regionMetadata( state.recipe.custom_fields, state.customDesign ); } }
			} ); },
			declareTermField: function ( key, schema ) { return run( async function () { var source = state.design && state.design.source_reference, declaration = ( state.design && state.design.excluded_fields || [] ).find( function ( field ) { return field.declaration_required === true && field.key === key; } ); if ( ! state.recipe || state.builder !== 'core' || ! source || source.reference_type !== 'term' || ! declaration || typeof key !== 'string' || ! key || key.length > 190 || [ '__proto__', 'constructor', 'prototype' ].includes( key ) || ! schema || typeof schema !== 'object' || Array.isArray( schema ) ) { throw new Error( 'Choose an editable custom category field and confirm its supported content type.' ); } var declared = declarationMap( state.declaredTermFields ); declared[ key ] = copy( schema ); var result = designResult( await request( '/design', { builder: 'core', mode: state.mode, resource_id: state.resourceId, reference_id: source.reference_id, source_reference: copy( source ), source_receipt: state.design.source_receipt, existing_blueprint: copy( state.design.blueprint ), existing_seal: state.design.seal, declared_term_fields: declared, manual_selection: true } ), 'core' ); if ( ! result.source_reference || result.source_reference.reference_id !== source.reference_id || result.source_reference.reference_type !== source.reference_type || result.source_reference.resource_id !== source.resource_id ) { throw new Error( 'The confirmed field did not return the same category. Your mapping is retained.' ); } var confirmed = declarationMap( result.declared_term_fields ); if ( Object.keys( declared ).some( function ( name ) { return ! Object.prototype.hasOwnProperty.call( confirmed, name ) || ! same( canonicalDeclaration( confirmed[ name ] ), canonicalDeclaration( declared[ name ] ) ); } ) ) { throw new Error( 'The requested custom field definition was not returned by the site. Your mapping is retained; capture the category again before retrying.' ); } if ( ( state.recipe.bindings || [] ).some( function ( binding ) { var field = result.fields.find( function ( candidate ) { return candidate.target === binding.target && candidate.writable !== false; } ); return ! field || ! fieldFormats( field ).includes( binding.format ); } ) ) { throw new Error( 'An existing mapped field changed while confirming this custom field. Recapture the example before continuing.' ); } var draft = copy( state.recipe ); draft.blueprint = copy( result.blueprint ); state.recipe = draft; state.design = result; state.declaredTermFields = confirmed; invalidate(); state.highestStep = Math.min( state.highestStep, STEPS.length ); state.step = 3; feedback( 'Custom content field confirmed for this template. Existing mapping choices are retained. Assign its purpose below.' ); } ); },
			addRegion: function ( scope, requestFields, parent, variant ) { return run( async function () { if ( [ 'static', 'article' ].includes( state.mode ) ) { throw new Error( 'This template uses fixed fields. Existing saved content regions remain editable in their original templates.' ); } var design = scope === 'custom' ? state.customDesign : state.design, recipe = scope === 'custom' ? state.recipe.custom_fields : state.recipe; if ( ! design || ! recipe ) { throw new Error( 'Choose a design before adding a region.' ); } var payload = Object.assign( {}, requestFields, { design: { blueprint: design.blueprint, seal: design.seal, builder: design.builder } } ); if ( parent ) { payload.parent_region = copy( parent ); var context = ancestorContext( recipe, parent ) || { regions: [ parent ], variants: [ null ] }; payload.parent_chain = copy( context.regions ); payload.parent_variants = context.variants; if ( variant ) { payload.parent_variants[ payload.parent_variants.length - 1 ] = variant; } if ( variant ) { payload.variant = variant; } } if ( payload.count === 0 ) { delete payload.prototype_start; delete payload.prototype_count; } var result = await request( '/region', payload ); if ( ! result || ! result.region || typeof result.region.id !== 'string' || ! result.region.prototype || ! Array.isArray( result.region.prototype.native ) ) { throw new Error( 'The repeated prototype could not be verified. Your rules are kept.' ); } var owner = parent ? variant && parent.variants ? parent.variants[ variant ] : parent.prototype : recipe; owner.regions = owner.regions || []; if ( owner.regions.some( function ( existing ) { return overlap( existing, result.region ); } ) ) { throw new Error( 'This native group already belongs to a content region. Edit or remove that region first.' ); } var newRegion = copy( result.region ); moveBindings( owner, newRegion, design.builder ); owner.regions.push( newRegion ); state.regionMeta[ result.region.id ] = { limits: copy( result.collection_limits || {} ), fields: copy( result.fields || [] ), containers: copy( result.containers || [] ), sources: sources( result.sources || design.sources ), layouts: copy( result.layouts || [] ), variants_meta: copy( result.variants_meta || {} ) }; invalidate(); feedback( 'Region added. Choose which fields this region should fill.' ); } ); },

			save: function () { return run( async function () {
				if ( state.step !== 3 || ! canStep( 3 ) || ! state.recipe ) { throw new Error( 'Choose a design and review its content rules before saving.' ); }
				var issue = customRoleIssue( state.recipe ); if ( issue ) { throw new Error( issue ); }
				if ( ! state.label.trim() ) { throw new Error( 'Give this template a name.' ); }
				await applyPresentationSelection();
				if ( dirty() ) { seedSavedSamples(); }
				var signature = fingerprint( state ), current = state.catalog.defaults && state.catalog.defaults[ state.resourceId ];
				var payload = {
					recipe: copy( state.recipe ), seal: state.design.seal, expected_revision: state.revision,
					expected_default: current ? { id: current.id, revision: current.revision } : null,
					resource_id: state.resourceId, label: state.label.trim(), content: copy( state.content )
				};
				if ( state.design.source_reference ) { payload.source_reference = copy( state.design.source_reference ); payload.source_receipt = state.design.source_receipt; }
				if ( hasPageType( state.resourceId ) ) { payload.posting_page_type = state.postingPageType || defaultPageType( state.resourceId ); payload.posting_page_types = copy( selectedPageTypes( state ) ); }
				if ( state.id ) { payload.id = state.id; }
				if ( state.customEnabled && state.customDesign ) { payload.acf_seal = state.customDesign.seal; }
				var result = await request( '/save', payload );
				if ( ! result || typeof result.id !== 'string' || ! result.id || payload.id && payload.id !== result.id || result.revision !== payload.expected_revision + 1 || result.resource_id !== payload.resource_id || result.default_saved !== true || ! same( result.recipe, payload.recipe ) || payload.posting_page_type && result.posting_page_type !== payload.posting_page_type ) {
					throw new Error( 'The saved default could not be verified. Your edits are kept. Reload before retrying a save.' );
				}
				state.id = result.id; state.revision = result.revision; state.catalog.defaults = state.catalog.defaults || {};
				state.catalog.defaults[ state.resourceId ] = { id: result.id, revision: result.revision };
                if ( result.locale_preservation_status ) { state.design.locale_preservation = copy( result.locale_preservation_status ); }
				state.baseline = signature;
				syncFeedback( result );
			}, true ); },
			syncSaved: function ( replaceDefault ) { return run( async function () { if ( ! state.id || dirty() ) { throw new Error( 'Save your current edits before synchronizing the saved revision.' ); } var payload = { id: state.id, revision: state.revision }; if ( replaceDefault !== true ) { replacementApprovals = []; } if ( replaceDefault === true ) { var replacement = defaultReplacement( state ); if ( ! replacement ) { throw new Error( 'Synchronize the saved revision to review its current default before replacing it.' ); } replacementApprovals = replacementApprovals.filter( function ( item ) { return item.defaults_revision === replacement.defaults_revision && item.page_type !== replacement.page_type; } ); replacementApprovals.push( copy( replacement ) ); if ( replacementApprovals.length === 1 ) { payload.replace_default = copy( replacement ); } else { payload.replace_defaults = copy( replacementApprovals ); } } var result = await request( '/sync', payload ); if ( ! result || result.id !== state.id || result.revision !== state.revision || ! result.posting_sync ) { throw new Error( 'The saved revision synchronization could not be verified.' ); } syncFeedback( result ); }, true ); },
            previewArticle: function () { return run( async function () {
                var result = await request( '/preview', { recipe: copy( state.recipe ), seal: state.design.seal, resource_id: state.resourceId, term_locale: state.termLocale || '', widget_locale: state.widgetLocale || '', input: { content: copy( state.content ) } } );
                if ( ! result || typeof result.preview_document !== 'string' ) { throw new Error( 'The article preview could not be verified.' ); }
                state.articlePreview = result.preview_document; feedback( ( result.warnings || [] ).join( ' ' ) );
            } ); },
            previewHalo: function () { return run( async function () {
                if ( ! state.recipe ) { throw new Error( 'Choose a HALO layout first.' ); }
                seedSavedSamples();
                var result = await request( '/preview', { recipe: copy( state.recipe ), seal: state.design.seal, resource_id: state.resourceId, term_locale: state.termLocale || '', widget_locale: state.widgetLocale || '', input: { content: copy( state.content ) } } );
                if ( ! result || typeof result.preview_document !== 'string' ) { throw new Error( 'The HALO preview could not be verified.' ); }
                state.haloPreview = result.preview_document;
            } ); },
            createHaloDraft: function ( operation ) { return run( async function () {
                if ( ! state.id || dirty() ) { throw new Error( state.mode === 'article' ? 'Save the article rules before creating a review draft.' : 'Save the HALO mapping before creating its preview draft.' ); }
                seedSavedSamples();
                var title = state.mode === 'article' && typeof state.content.title === 'string' && state.content.title.trim() ? state.content.title : ( state.mode === 'article' ? 'Article preview - ' : 'HALO preview - ' ) + state.label;
                var payload = state.pendingReview || { id: state.id, revision: state.revision, content: copy( state.content ), title: title, operation_id: operation };
                if ( state.termLocale && ! state.pendingReview ) { payload.term_locale = state.termLocale; }
                if ( ! /^[a-f0-9]{8}-[a-f0-9]{4}-[1-8][a-f0-9]{3}-[89ab][a-f0-9]{3}-[a-f0-9]{12}$/i.test( payload.operation_id ) ) { throw new Error( 'A valid preview operation is required.' ); }
                state.pendingReview = payload;
                if ( options.rememberDraft ) { options.rememberDraft( { id: payload.id, revision: payload.revision, operation_id: payload.operation_id } ); }
                state.reviewDraft = draftResult( await request( '/draft', payload ), payload.operation_id, options.origin );
                state.pendingReview = null;
                if ( options.forgetDraft ) { options.forgetDraft(); }
                feedback( state.mode === 'article' ? 'The article review draft is ready.' : 'The HALO preview draft is ready.' );
            } ); },
			recoverDraft: function ( operation ) { return run( async function () {
                if ( ! /^[a-f0-9]{8}-[a-f0-9]{4}-[1-8][a-f0-9]{3}-[89ab][a-f0-9]{3}-[a-f0-9]{12}$/i.test( operation ) ) { throw new Error( 'The retained draft operation is invalid.' ); }
                state.reviewDraft = draftResult( await request( '/draft?operation_id=' + encodeURIComponent( operation ) ), operation, options.origin );
                if ( state.pendingReview && state.pendingReview.operation_id === operation ) { state.pendingReview = null; }
                if ( options.forgetDraft ) { options.forgetDraft(); }
                feedback( 'The retained native review draft was recovered without creating another item.' );
            } ); },
			reload: function () { if ( dirty() && ! confirm( 'Reload the saved template and discard your unsaved rules?' ) ) { return Promise.resolve(); } return run( async function () { if ( state.id ) { var id = state.id; state.catalog = catalogResult( await request( '/catalog' ) ); await loadProfile( id ); } } ); }
		};
	}
	function recipeRequestUrl( base, suffix ) {
		if ( ! base.includes( '?' ) ) { return base + suffix; }
		var url = new URL( base ), query = suffix.indexOf( '?' );
		var path = query < 0 ? suffix : suffix.slice( 0, query );
		if ( url.searchParams.has( 'rest_route' ) ) {
			url.searchParams.set( 'rest_route', url.searchParams.get( 'rest_route' ) + path );
		} else {
			url.pathname += path;
		}
		if ( query >= 0 ) {
			new URLSearchParams( suffix.slice( query + 1 ) ).forEach( function ( value, key ) { url.searchParams.append( key, value ); } );
		}
		return url.href;
	}
	function mount( host, config, dependencies ) {
		dependencies = dependencies || {}; var doc = host.ownerDocument || document, win = doc.defaultView || window, controller, referenceId = 0, referenceResource = '', referenceSearch = '', referenceBuilder = 'auto', referenceView = 'desktop', composers = {}, variantTabs = {}, currentBinding = {}, fieldSearch = {}, termDeclarationChoices = Object.create( null ), canvasFrame = null, canvasKey = '', canvasReady = false, canvasTimer = null, canvasBindingKey = '', canvasSelection = '', canvasChoices = [], canvasStatuses = {}, canvasInfo, canvasStatus, canvasBody, chromeHost, workspaceHost, canvasHost, panelHost, renderedViewContext = '', renderedViewBusy = false, viewMemory = null, viewRenderSerial = 0, retainedOperations = operationStore( safeStorage( win ), 'nova-layout-recipe-review:' + config.url );
		function node( tag, text, className ) { var element = doc.createElement( tag ); if ( text !== undefined ) { element.textContent = text; } if ( className ) { element.className = className; } return element; }
		function button( text, action, primary, disabled ) { var element = node( 'button', text, 'button' + ( primary ? ' button-primary' : '' ) ); element.type = 'button'; element.disabled = !! disabled; element.addEventListener( 'click', action ); return element; }
		function help( text ) { return node( 'p', text, 'nlr-help' ); }
		var viewInteractionSerial = 0; [ 'wheel', 'touchstart', 'pointerdown', 'keydown' ].forEach( function ( type ) { win.addEventListener( type, function () { ++viewInteractionSerial; }, { capture: true, passive: type !== 'keydown' } ); } );
		function viewContext( state ) { var source = state.design && state.design.source_reference; return JSON.stringify( [ state.step, state.resourceId, state.builder, source && source.reference_type || '', source && source.reference_id || 0 ] ); }
		function viewTag( element ) { return String( element && ( element.tagName || element.tag ) || '' ).toLowerCase(); }
		function viewAttribute( element, name ) { return element && typeof element.getAttribute === 'function' ? element.getAttribute( name ) : element && element.attributes && element.attributes[ name ]; }
		function viewContains( element ) { for ( var parent = element; parent; parent = parent.parentNode ) { if ( parent === host ) { return true; } } return false; }
		function viewNodes() { return [ host ].concat( host.querySelectorAll ? Array.from( host.querySelectorAll( '*' ) ) : [] ); }
		function viewKey( element ) {
			var scopes = [], parent = element, explicit = viewAttribute( element, 'data-nlr-view-key' ), tag = viewTag( element ), name = explicit;
			while ( parent && parent !== host ) { var scope = viewAttribute( parent, 'data-nlr-view-scope' ); if ( scope ) { scopes.unshift( scope ); } parent = parent.parentNode; }
			if ( ! name && tag === 'details' ) { var summary = Array.from( element.children || [] ).find( function ( child ) { return viewTag( child ) === 'summary'; } ); name = summary && summary.textContent; if ( name === 'Extra Field Context' ) { scopes = scopes.filter( function ( scope ) { return ! scope.startsWith( 'inspector:' ); } ); } }
			if ( ! name && tag === 'iframe' ) { name = element.title; }
			if ( ! name && [ 'button', 'summary' ].includes( tag ) ) { name = element.textContent; }
			if ( ! name ) { name = element.id && ! /^nlr-(?:check-)?\d+$/.test( element.id ) ? element.id : String( element.className || '' ); }
			return name ? JSON.stringify( scopes.concat( [ tag, String( name ) ] ) ) : '';
		}
		function beginView( state ) {
			var context = viewContext( state ), ticket = { context: context, serial: ++viewRenderSerial, memory: null };
			if ( context !== renderedViewContext ) { viewMemory = null; if ( panelHost ) { panelHost.style.minHeight = ''; } return ticket; }
			var memory = viewMemory || { scroll: new Map(), details: new Map(), focus: null }, scrolling = doc.scrollingElement || doc.documentElement;
			memory.x = typeof win.scrollX === 'number' ? win.scrollX : Number( scrolling && scrolling.scrollLeft || 0 ); memory.y = typeof win.scrollY === 'number' ? win.scrollY : Number( scrolling && scrolling.scrollTop || 0 ); memory.panelHeight = panelHost && typeof panelHost.getBoundingClientRect === 'function' ? panelHost.getBoundingClientRect().height : Number( panelHost && panelHost.offsetHeight || 0 );
			viewNodes().forEach( function ( element ) { var key = viewKey( element ); if ( ! key ) { return; } if ( viewTag( element ) === 'details' ) { memory.details.set( key, element.open === true ); } if ( element.scrollTop || element.scrollLeft || viewTag( element ) === 'textarea' || /(?:^|\s)nlr-(?:field-list|panel-host|canvas-body)(?:\s|$)/.test( String( element.className || '' ) ) ) { memory.scroll.set( key, { top: Number( element.scrollTop || 0 ), left: Number( element.scrollLeft || 0 ) } ); } } );
			var active = doc.activeElement;
			if ( active && viewContains( active ) ) { var key = viewKey( active ); if ( key ) { memory.focus = { key: key }; if ( typeof active.selectionStart === 'number' && typeof active.selectionEnd === 'number' ) { memory.focus.start = active.selectionStart; memory.focus.end = active.selectionEnd; memory.focus.direction = active.selectionDirection || 'none'; } } }
			else if ( active && active !== doc.body && active !== doc.documentElement || ! renderedViewBusy && ! state.busy ) { memory.focus = null; }
			ticket.memory = memory; viewMemory = memory; return ticket;
		}
		function finishView( ticket, state ) {
			renderedViewContext = ticket.context; renderedViewBusy = state.busy;
			if ( ! ticket.memory ) { return; }
			function restore() {
				if ( ticket.serial !== viewRenderSerial || renderedViewContext !== ticket.context || viewContext( controller.state ) !== ticket.context ) { return; }
				var memory = ticket.memory, nodes = viewNodes(), keys = new Map(); nodes.forEach( function ( element ) { var key = viewKey( element ); if ( key ) { keys.set( key, element ); } if ( viewTag( element ) === 'details' && memory.details.has( key ) ) { element.open = memory.details.get( key ); } } );
				panelHost.style.minHeight = ''; var scrolling = doc.scrollingElement || doc.documentElement, panelRect = typeof panelHost.getBoundingClientRect === 'function' ? panelHost.getBoundingClientRect() : { height: Number( panelHost.offsetHeight || 0 ) };
				if ( scrolling && typeof scrolling.scrollHeight === 'number' && typeof win.innerHeight === 'number' ) { var deficit = memory.y - Math.max( 0, scrolling.scrollHeight - win.innerHeight ); if ( deficit > 0 ) { var height = panelRect.height, canvasRect = typeof canvasHost.getBoundingClientRect === 'function' ? canvasHost.getBoundingClientRect() : null; if ( ! canvasHost.hidden && canvasRect && panelRect.left >= canvasRect.right ) { height = Math.max( height, canvasRect.height ); } panelHost.style.minHeight = ( height + deficit ) + 'px'; } }
				else if ( memory.panelHeight > panelRect.height ) { panelHost.style.minHeight = memory.panelHeight + 'px'; }
				var focused = memory.focus && keys.get( memory.focus.key ); if ( focused && ! focused.disabled && typeof focused.focus === 'function' ) { try { focused.focus( { preventScroll: true } ); } catch ( error ) { focused.focus(); } if ( memory.focus.start !== undefined && typeof focused.setSelectionRange === 'function' ) { try { focused.setSelectionRange( memory.focus.start, memory.focus.end, memory.focus.direction ); } catch ( error ) { /* Non-text controls do not expose a text selection. */ } } }
				memory.scroll.forEach( function ( position, key ) { var element = keys.get( key ); if ( element ) { element.scrollTop = position.top; element.scrollLeft = position.left; } } );
				if ( typeof win.scrollTo === 'function' ) { win.scrollTo( { left: memory.x, top: memory.y, behavior: 'instant' } ); } else if ( scrolling ) { scrolling.scrollLeft = memory.x; scrolling.scrollTop = memory.y; }
			}
			restore(); if ( typeof win.requestAnimationFrame === 'function' ) { var interaction = viewInteractionSerial; win.requestAnimationFrame( function () { if ( interaction === viewInteractionSerial ) { restore(); } } ); }
		}
		function declarationStructure( schema, path, rows, depth ) { rows = rows || []; depth = depth || 0; if ( ! schema || depth > 5 || rows.length >= 24 ) { return rows; } if ( schema.type === 'object' ) { Object.keys( schema.properties || {} ).forEach( function ( key ) { declarationStructure( schema.properties[ key ], path ? path + ' › ' + key : key, rows, depth + 1 ); } ); } else if ( schema.type === 'array' ) { declarationStructure( schema.items, path ? path + ' › each item' : 'Each item', rows, depth + 1 ); } else if ( typeof schema.type === 'string' && rows.length < 24 ) { rows.push( ( path || 'Value' ) + ': ' + ( { string: schema.format === 'html' ? 'rich text' : schema.format === 'uri-reference' ? 'link' : 'text', integer: 'whole number', number: 'number', boolean: 'yes / no' }[ schema.type ] || schema.type ) ); } return rows; }
		function declarationEditor( descriptors ) {
			var wrap = node( 'details', undefined, 'nlr-protected-fields' ); wrap.append( node( 'summary', 'Additional fields needing confirmation' ), help( 'These existing custom fields have no declared editable content definition. Confirm only fields that contain page content. This choice belongs to this template and does not change the site’s global field settings.' ) );
			descriptors.forEach( function ( descriptor ) {
				var schema = descriptor.suggested_schema, encoded = descriptor.storage_hint === 'json' || schema && schema[ 'x-nova-storage' ] === 'json', type = encoded && schema ? schema.type : descriptor.value_type, id = descriptor.key,
					choices = [ 'array', 'object' ].includes( type ) && schema ? [ { value: 'structured', label: type === 'array' ? 'List of defined content items' : 'Group of defined content fields', schema: schema } ] : type === 'string' ? [ { value: 'text', label: 'Text', schema: { type: 'string' } }, { value: 'html', label: 'Rich text', schema: { type: 'string', format: 'html' } }, { value: 'url', label: 'Link', schema: { type: 'string', format: 'uri-reference' } } ] : [ 'number', 'integer' ].includes( type ) ? [ { value: 'number', label: 'Number', schema: { type: type } } ] : type === 'boolean' ? [ { value: 'boolean', label: 'Yes / no', schema: { type: 'boolean' } } ] : [],
					selected = choices.find( function ( item ) { return item.value === termDeclarationChoices[ id ]; } ) || choices[0], row = node( 'section', undefined, 'nlr-schema' );
				row.append( node( 'strong', descriptor.label || id ), help( descriptor.reason || 'Confirm this field’s purpose and content type before mapping it.' ) );
				if ( encoded ) { row.append( help( 'This field stores its content together as JSON text. Confirm the individual fields below to map them separately. NOVA preserves the site’s native storage format.' ) ); }
				if ( ! choices.length ) { row.append( help( 'This field has no complete item definition yet. Ask the site developer to register its child fields or list item schema, then capture the category again. NOVA will preserve its current value.' ) ); }
				else {
					termDeclarationChoices[ id ] = selected.value;
					row.append( field( 'Content type for ' + ( descriptor.label || id ), select( choices, selected.value, function ( value ) { termDeclarationChoices[ id ] = value; } ) ), button( 'Use as content field', function () { var choice = choices.find( function ( item ) { return item.value === termDeclarationChoices[ id ]; } ); if ( choice ) { controller.declareTermField( id, choice.schema ); } }, false, controller.state.busy ) );
					if ( schema ) { var schemaList = node( 'ul' ); declarationStructure( schema ).forEach( function ( description ) { schemaList.append( node( 'li', description ) ); } ); row.append( schemaList, help( 'The existing stored structure defines the child names and value types. Confirming it permits only those fields; it does not grant access to other metadata.' ) ); }
				}
				wrap.append( row );
			} ); return wrap;
		}
		chromeHost = node( 'div', undefined, 'nlr-chrome' ); workspaceHost = node( 'div', undefined, 'nlr-workspace' ); canvasHost = node( 'section', undefined, 'nlr-canvas' ); panelHost = node( 'div', undefined, 'nlr-panel-host' ); panelHost.setAttribute( 'data-nlr-view-key', 'panel' ); canvasInfo = node( 'div', undefined, 'nlr-canvas-head' ); canvasStatus = node( 'p', '', 'nlr-help nlr-canvas-status' ); canvasStatus.setAttribute( 'role', 'status' ); canvasBody = node( 'div', undefined, 'nlr-canvas-body' ); canvasHost.append( canvasInfo, canvasStatus, canvasBody ); workspaceHost.append( canvasHost, panelHost ); host.replaceChildren( chromeHost, workspaceHost );
		function resizeCanvas() { if ( ! canvasFrame || ! canvasBody.clientWidth ) { return; } var available = Math.max( 1, canvasBody.clientWidth - 16 ), geometry = referenceGeometry( available, referenceView, config.referenceDesktopWidth ); canvasBody.style.height = ( geometry.visibleHeight + 16 ) + 'px'; canvasFrame.style.width = geometry.width + 'px'; canvasFrame.style.height = geometry.height + 'px'; canvasFrame.style.minHeight = '0'; canvasFrame.style.maxWidth = 'none'; canvasFrame.style.margin = '0'; canvasFrame.style.position = 'absolute'; canvasFrame.style.top = '8px'; canvasFrame.style.left = ( 8 + ( available - geometry.visibleWidth ) / 2 ) + 'px'; canvasFrame.style.transform = 'scale(' + geometry.scale + ')'; canvasFrame.style.transformOrigin = 'top left'; }
		if ( typeof win.ResizeObserver === 'function' ) { new win.ResizeObserver( resizeCanvas ).observe( canvasBody ); } win.addEventListener( 'resize', resizeCanvas );
		function sendCanvas( type, data ) { var context = visualContext( controller.state.design, win.location.origin ); if ( ! canvasFrame || ! context || ! canvasFrame.contentWindow || ! canvasReady && type !== 'bind' ) { return; } canvasFrame.contentWindow.postMessage( Object.assign( { source: 'nova-recipe-admin', type: type, sessionId: context.session_id, digest: context.digest, referenceId: context.reference_id, referenceType: context.reference_type }, data || {} ), '*' ); }
		function bindCanvas( state, previewSection ) { var fields = ( state.design.preview_fields || [] ).map( function ( field ) { var item = Object.assign( {}, field, { assigned: !! ( state.recipe.posting_fields || {} )[field.target] || ( state.recipe.bindings || [] ).some( function ( binding ) { return binding.target === field.target; } ) || ( state.recipe.regions || [] ).some( function ( region ) { return fieldInside( field, region ); } ), omitted: !! omissionFor( state.recipe, field ) || !! previewSection && ownedBy( field, previewSection ) } ); if ( field.writable && ( field.kind === 'map_address' || /\/settings\/image\/url$/.test( field.target ) ) ) { var nativeField = ( state.design.fields || [] ).find( function ( native ) { return native.target === field.target; } ); if ( nativeField ) { var value = nativeField.current_value === undefined ? nativeField.value : nativeField.current_value; if ( typeof value === 'string' ) { item.current_value = value; } } } return item; } ); canvasBindingKey = JSON.stringify( { fields: state.design.preview_fields, postingFields: Object.keys( state.recipe.posting_fields || {} ), bindings: state.recipe.bindings, regions: state.recipe.regions, omissions: state.recipe.omissions } ); sendCanvas( 'bind', { fields: fields, containers: copy( state.design.preview_containers || [] ) } ); }
		function selectNativeTarget( target, visual ) {
            if ( visual && target.startsWith( '/@nova/custom-fields/halo/' ) ) {
                canvasSelection = target;
                var panel = panelHost.querySelector( '[data-nlr-view-key="additional-content-fields"]' );
                var control = panel && Array.from( panel.querySelectorAll( '[data-nlr-view-key]' ) ).find( function ( item ) { return item.getAttribute( 'data-nlr-view-key' ) === 'halo-locate:' + target; } );
                if ( control ) { panel.open = true; control.focus(); }
                return;
            }
            var state = controller.state, region = ( state.recipe.regions || [] ).find( function ( item ) { return fieldInside( { target: target }, item ) || pairedTitleInside( { target: target }, item, state.builder ); } ); canvasSelection = target; if ( ! region ) { currentBinding['main:fixed'] = target; } else { var suffix = target.startsWith( region.target + '/' ) ? target.slice( region.target.length + 1 ).split( '/' ) : [], index = Number( suffix.shift() ), start = region.prototype_start === undefined ? region.start : region.prototype_start, count = region.prototype_count || 1, relative = '/' + ( index - start ) + ( suffix.length ? '/' + suffix.join( '/' ) : '' ), metadata = state.regionMeta[region.id] || {}; if ( index >= start && index < start + count && ( metadata.fields || [] ).some( function ( field ) { return field.target === relative && field.writable !== false; } ) && ! region.variants ) { currentBinding['main:' + region.id] = relative; } else { state.feedback = 'This field belongs to “' + ( region.label || 'a content region' ) + '”. Edit its design pattern and nested fields below.'; state.error = false; } } if ( ! visual ) { canvasChoices = []; } render(); var descriptor = ( state.design.preview_fields || [] ).find( function ( field ) { return field.target === target && field.writable === true; } ); if ( descriptor ) { sendCanvas( 'select', { field_id: descriptor.field_id, scroll: ! visual } ); } }
		function exampleHeading( source ) {
			var heading = node( 'h3', source.title || 'Existing reference', 'nlr-example-heading' ), url;
			try { url = new URL( source.url, win.location.origin ); } catch ( error ) { return heading; }
			if ( ! source.url || ! /^https?:$/.test( url.protocol ) || url.username || url.password ) { return heading; }
			var link = node( 'a', '↗', 'nlr-example-link' ); link.href = url.href; link.target = '_blank'; link.rel = 'noopener noreferrer';
			link.title = 'Open example page in a new tab'; link.setAttribute( 'aria-label', link.title ); heading.append( link ); return heading;
		}
		function clearCanvasTimer() { if ( canvasTimer !== null && win.clearTimeout ) { win.clearTimeout( canvasTimer ); } canvasTimer = null; }
		function updateCanvas( state ) { var context = visualContext( state.design, win.location.origin ), active = state.step === 3 && !! context; canvasHost.hidden = ! active; workspaceHost.className = 'nlr-workspace' + ( active ? ' with-canvas' : '' ); if ( ! context ) { clearCanvasTimer(); if ( canvasFrame ) { canvasBody.replaceChildren(); } canvasFrame = null; canvasKey = ''; canvasReady = false; return; } canvasInfo.replaceChildren(); canvasInfo.append( exampleHeading( state.design.source_reference ), help( 'Reference page · ' + ( state.design.source_reference.builder || state.builder ) + '. Select a highlighted field. This shows existing content, not generated content.' ), help( 'Live embeds, links, forms and site scripts are paused in this read-only canvas. Images and map addresses remain selectable; use the inventory for fields without a visual match.' ) ); var views = node( 'div', undefined, 'nlr-actions' ); [ 'desktop', 'mobile' ].forEach( function ( value ) { var control = button( value === 'desktop' ? 'Desktop reference · ' + referenceGeometry( 1, 'desktop', config.referenceDesktopWidth ).width + ' px' : 'Mobile reference · 390 px', function () { referenceView = value; canvasHost.className = 'nlr-canvas' + ( value === 'mobile' ? ' mobile' : '' ); resizeCanvas(); }, false, false ); views.append( control ); } ); canvasInfo.append( views, help( 'The desktop viewport is scaled to fit. Device layout uses the width shown above, not the inspector column width.' ) ); var key = context.session_id + ':' + context.digest + ':' + context.url; if ( key !== canvasKey ) { clearCanvasTimer(); canvasKey = key; canvasReady = false; canvasBindingKey = ''; canvasStatuses = {}; canvasChoices = []; canvasSelection = ''; canvasFrame = node( 'iframe' ); canvasFrame.title = 'Reference page: ' + ( state.design.source_reference.title || context.reference_id ); canvasFrame.setAttribute( 'sandbox', 'allow-scripts' ); canvasFrame.referrerPolicy = 'no-referrer'; canvasFrame.src = context.url; canvasBody.replaceChildren( canvasFrame ); canvasStatus.textContent = 'Loading the reference. All writable fields are also available in the inspector.'; if ( win.setTimeout ) { canvasTimer = win.setTimeout( function () { if ( canvasKey === key && ! canvasReady ) { canvasStatus.textContent = 'The reference preview could not initialize. Open the example page using the arrow beside its title, or continue with the complete field list.'; } }, 15000 ); } } else if ( canvasReady && canvasBindingKey !== JSON.stringify( { fields: state.design.preview_fields, postingFields: Object.keys( state.recipe.posting_fields || {} ), bindings: state.recipe.bindings, regions: state.recipe.regions, omissions: state.recipe.omissions } ) ) { bindCanvas( state ); } resizeCanvas(); }
		function receiveCanvas( event ) { var state = controller.state, context = visualContext( state.design, win.location.origin ), data = canvasMessage( event, canvasFrame, context, state.design && state.design.preview_fields ); if ( ! data || state.step !== 3 ) { return; } if ( data.type === 'ready' ) { clearCanvasTimer(); canvasReady = true; canvasStatus.textContent = 'Choose a highlighted field, or select one in the complete field list.'; bindCanvas( state ); var selected = ( state.design.preview_fields || [] ).find( function ( field ) { return field.target === canvasSelection; } ); if ( selected ) { sendCanvas( 'select', { field_id: selected.field_id } ); } } else if ( data.type === 'pick' ) { canvasChoices = data.fields; selectNativeTarget( data.fields[0].target, true ); } else if ( data.type === 'bindings' ) { var known = new Set( ( state.design.preview_fields || [] ).map( function ( field ) { return field.field_id; } ) ); ( Array.isArray( data.fields ) ? data.fields : [] ).forEach( function ( field ) { if ( known.has( field.field_id ) ) { canvasStatuses[field.field_id] = field; } } ); canvasStatus.textContent = 'Reference ready. Fields without a visible match remain available in the inspector.'; } else if ( data.type === 'term-highlight' ) { canvasStatus.textContent = data.found ? 'Term highlighted on the reference post.' : 'This term has no visible link in the reference post.'; } else if ( data.type === 'unbound' ) { canvasChoices = []; canvasStatus.textContent = data.reason === 'brizy_template_button' ? 'This button sits outside the WordPress post body in the Brizy template. Its text and link are controlled by that template.' : 'This part of the page has no verified writable visual binding. Choose a supported field in the inspector; it has not been added automatically.'; } }
		win.addEventListener( 'message', receiveCanvas );
		function field( label, control, hint ) { var wrap = node( 'div', undefined, 'nlr-control' ), title = node( 'label', label ); var id = 'nlr-' + String( ++field.counter ); control.id = id; control.setAttribute( 'data-nlr-view-key', 'control:' + label ); title.htmlFor = id; wrap.append( title, control ); if ( hint ) { wrap.append( help( hint ) ); } return wrap; } field.counter = 0;
		function input( value, action, multiline ) { var element = node( multiline ? 'textarea' : 'input' ); if ( ! multiline ) { element.type = 'text'; } element.value = value || ''; element.addEventListener( 'input', function () { action( element.value ); } ); return element; }
		function select( choices, value, action ) { var element = node( 'select' ); choices.forEach( function ( item ) { var option = node( 'option', item.label ); option.value = item.value; option.disabled = !! item.disabled; element.append( option ); } ); element.value = value; element.addEventListener( 'change', function () { action( element.value ); } ); return element; }
		function check( label, checked, action, hint ) { var wrap = node( 'div', undefined, 'nlr-check' ), box = node( 'input' ), title = node( 'label', label ), text = node( 'div' ); box.type = 'checkbox'; box.checked = checked; box.id = 'nlr-check-' + ++field.counter; box.setAttribute( 'data-nlr-view-key', 'check:' + label ); title.htmlFor = box.id; box.addEventListener( 'change', function () { action( box.checked ); } ); text.append( title ); if ( hint ) { text.append( help( hint ) ); } wrap.append( box, text ); return wrap; }
		function warnings( messages, parent ) { if ( ! messages || ! messages.length ) { return; } var wrap = node( 'div', undefined, 'nlr-warnings' ); messages.forEach( function ( item ) { wrap.append( node( 'p', message( item ) ) ); } ); parent.append( wrap ); }
		function request( suffix, data ) { return ( dependencies.fetch || win.fetch.bind( win ) )( recipeRequestUrl( config.url, suffix ), { method: data === undefined ? 'GET' : 'POST', credentials: 'same-origin', headers: { 'Content-Type': 'application/json', 'X-WP-Nonce': config.nonce, 'X-Nova-Environment': config.environment || '' }, body: data === undefined ? undefined : JSON.stringify( data ) } ).then( async function ( response ) { var result; try { result = await response.json(); } catch ( error ) { throw new Error( 'WordPress returned an unreadable response. Your choices are kept.' ); } if ( ! response.ok ) { var failure = new Error( message( result ) ); failure.status = response.status; failure.code = result && result.code; failure.data = result && result.data; throw failure; } return result; } ); }
		function updateGates( state ) {
			if ( ! host.querySelectorAll ) { return; }
			var saved = !! state.id && fingerprint( state ) === state.baseline;
            if ( ! state.haloPreview ) { host.querySelectorAll( '[data-halo-preview]' ).forEach( function ( frame ) { frame.remove(); } ); }
			host.querySelectorAll( 'button' ).forEach( function ( control ) {
				var action = control.getAttribute( 'data-nlr-view-key' );
				if ( action === 'action:save-default' ) { control.disabled = state.busy || ! state.label.trim(); }
				if ( [ 'action:sync', 'action:replace-default', 'action:halo-draft' ].includes( action ) ) { control.disabled = state.busy || ! saved; }
			} );
			var status = host.querySelector( '.nlr-state' );
			if ( status ) {
				status.textContent = saved ? savedLabel( state ) : state.recipe ? 'Unsaved changes' : 'New template';
				status.classList.toggle( 'saved', saved );
			}
		}
		function sourceChoices( metadata, collection, format ) { var items = sources( metadata.sources ).filter( function ( item ) { var kind = item.kind || item.type || item.format || ''; return collection ? [ 'collection', 'list', 'array', 'object' ].includes( kind ) || [ '/sections', '/faqs', '/children', '/images', '/cta', '/image' ].includes( item.path ) : ! [ 'collection', 'list', 'array', 'object' ].includes( kind ) && ( ! kind || kind === format || [ 'text', 'html' ].includes( kind ) && [ 'text', 'html' ].includes( format ) ); } ); return [ { value: '', label: 'Choose the content that belongs here' } ].concat( items.map( function ( item ) { return { value: item.path, label: item.label }; } ) ); }
		function bindingChoices( metadata, binding ) { var choices = sourceChoices( metadata, false, binding.format ); if ( binding.source && ! choices.some( function ( item ) { return item.value === binding.source; } ) ) { choices.push( { value: binding.source, label: binding.label || 'Configured content role' } ); } return choices; }
		function roleEditor( binding, metadata, key ) { var wrap = node( 'details' ), roleLabel = currentBinding[ key + ':role' ] || ''; wrap.append( node( 'summary', 'Use a new content role' ), field( 'Content role name', input( roleLabel, function ( value ) { roleLabel = value; currentBinding[ key + ':role' ] = value; } ), 'For example: Customer promise, Reading time, or Show contact panel. Its value follows the native field’s type.' ), button( 'Use this content role', function () { try { var path = rolePath( roleLabel ); controller.edit( function () { binding.source = path; binding.label = roleLabel.trim(); metadata.sources = sources( metadata.sources ); if ( ! metadata.sources.some( function ( item ) { return item.path === path; } ) ) { metadata.sources.push( { path: path, label: binding.label, kind: binding.format } ); } } ); } catch ( error ) { controller.state.feedback = message( error ); controller.state.error = true; render(); } } ) ); return wrap; }
        function categoryEditorInventory( design ) {
            var section = node( 'section' ), result = node( 'div' );
            section.append( button( 'Check category editor for additional fields', async function () {
                try {
                    var url = new URL( design.term_editor_url, win.location.origin );
                    if ( url.origin !== win.location.origin ) { throw Error(); }
                    var response = await win.fetch( url.href, { credentials: 'same-origin', redirect: 'error' } );
                    if ( ! response.ok ) { throw Error(); }
                    var page = new win.DOMParser().parseFromString( await response.text(), 'text/html' ), form = page.querySelector( 'form#edittag' );
                    if ( ! form || form.elements.taxonomy.value !== 'product_cat' || Number( form.elements.tag_ID.value ) !== design.source_reference.reference_id ) { throw Error(); }
                    var known = new Set( [ 'description' ].concat( design.fields.map( function ( entry ) { return entry.custom_field_key; } ) ) );
                    result.replaceChildren();
                    form.querySelectorAll( 'textarea.wp-editor-area[name]' ).forEach( function ( area ) {
                        if ( known.has( area.name ) ) { return; } known.add( area.name );
                        var label = area.labels && area.labels[0];
                        result.append( help( ( label ? label.textContent.trim() : area.name ) + ' (' + area.name + '). This editor has no confirmed storage mapping. Save sample text on a staging category and recapture to identify its storage field, or register its field schema.' ) );
                    } );
                    if ( ! result.childNodes.length ) { result.append( help( 'No additional rich-text editors found.' ) ); }
                } catch ( error ) { result.replaceChildren( help( 'Could not inspect this category editor. Open the example category in WordPress to check its fields.' ) ); }
            } ), result );
            return section;
        }
		function bindingEditor( owner, metadata, key ) {
			var wrap = node( 'div', undefined, 'nlr-field-editor' ), allFields = ( metadata.fields || [] ).filter( function ( item ) { return item.writable !== false && ( item.kind !== 'widget_structure' || key === 'main:fixed' && controller.state.mode === 'static' ) && ! ( item.native_post && controller.state.mode !== 'static' ); } ), fields = allFields.filter( function ( item ) { return ! ( owner.regions || [] ).some( function ( region ) { return fieldInside( item, region ) || pairedTitleInside( item, region, controller.state.builder ); } ); } ), selected = currentBinding[ key ]; wrap.setAttribute( 'data-nlr-view-scope', 'fields:' + key );
			if ( ! fields.some( function ( item ) { return item.target === selected; } ) ) { selected = fields.length ? fields[0].target : ''; currentBinding[key] = selected; }
			var list = node( 'div', undefined, 'nlr-field-list' ), count = node( 'p', '', 'nlr-help' ); list.setAttribute( 'data-nlr-view-key', 'field-list' );
			function fillList() { list.replaceChildren(); var query = ( fieldSearch[key] || '' ).trim().toLocaleLowerCase(), shown = allFields.filter( function ( item ) { return ! query || ( item.label + ' ' + ( item.example || '' ) ).toLocaleLowerCase().includes( query ); } ); count.textContent = shown.length + ' of ' + allFields.length + ' editable content fields'; shown.forEach( function ( item ) { var region = ( owner.regions || [] ).find( function ( entry ) { return fieldInside( item, entry ) || pairedTitleInside( item, entry, controller.state.builder ); } ), binding = ( owner.bindings || [] ).find( function ( entry ) { return entry.target === item.target; } ), control = button( '', function () { if ( key === 'main:fixed' ) { selectNativeTarget( item.target, false ); } else { currentBinding[key] = item.target; render(); } }, false, controller.state.busy || !! region && key !== 'main:fixed' ); control.className = 'nlr-native-field' + ( item.target === selected || item.target === canvasSelection ? ' selected' : '' ); control.setAttribute( 'aria-pressed', String( item.target === selected || item.target === canvasSelection ) ); control.setAttribute( 'data-nlr-view-key', 'native:' + item.target ); control.append( node( 'strong', item.label ), node( 'span', region ? 'Content region: ' + ( region.label || 'Design pattern' ) : binding ? binding.label || 'Configured purpose' : omissionFor( owner, item ) ? 'Removed from new pages' : item.context === 'taxonomy' ? 'Preserve destination content' : 'Keep existing content', 'nlr-field-state' ) ); if ( omissionFor( owner, item ) ) { control.className += ' omitted'; } if ( item.example ) { control.append( node( 'span', item.example, 'nlr-field-example' ) ); } list.append( control ); } ); if ( ! shown.length ) { list.append( help( 'No fields match this search. Clear it to see every writable field.' ) ); } }
			var search = input( fieldSearch[key] || '', function ( value ) { fieldSearch[key] = value; fillList(); } ); search.type = 'search'; search.placeholder = 'Search labels or existing content'; wrap.append( field( 'Choose a content field', search ), count, list ); fillList();
			if ( metadata.term_editor_url && metadata.source_reference && metadata.source_reference.reference_type === 'term' ) { wrap.append( categoryEditorInventory( metadata ) ); }
			var excludedFields = metadata.excluded_fields || [], protectedFields = ( metadata.fields || [] ).filter( function ( item ) { return item.writable === false && ! ( typeof item.target === 'string' && item.target.startsWith( '/term_fields/unavailable/' ) && excludedFields.some( function ( descriptor ) { return descriptor.key === item.custom_field_key; } ) ); } ), unsupportedFields = protectedFields.filter( function ( item ) { return item.custom_field === true || item.storage === 'term_meta' || item.storage === 'taxonomy_option' || item.unsupported === true; } ).concat( excludedFields ); var declarationFields = unsupportedFields.filter( function ( item ) { return item.declaration_required === true; } ); if ( declarationFields.length && controller.state.builder === 'core' && controller.state.design.source_reference && controller.state.design.source_reference.reference_type === 'term' ) { wrap.append( declarationEditor( declarationFields ) ); unsupportedFields = unsupportedFields.filter( function ( item ) { return ! declarationFields.includes( item ); } ); } protectedFields = protectedFields.filter( function ( item ) { return ! unsupportedFields.includes( item ) && ! declarationFields.includes( item ); } ); if ( unsupportedFields.length ) { var unsupportedList = node( 'section', undefined, 'nlr-protected-fields' ); unsupportedList.append( node( 'h4', 'Custom fields that need a supported definition' ), help( 'These site fields were found but cannot safely accept generated content yet. Their stored values stay unchanged. Register a supported field schema or enable its bridge, then capture the category again.' ) ); unsupportedFields.forEach( function ( item ) { unsupportedList.append( help( ( item.label || item.name || item.key || 'Custom field' ) + ': ' + ( item.reason || 'No supported editable schema or storage provider is declared.' ) ) ); } ); wrap.append( unsupportedList ); } if ( protectedFields.length ) { var protectedList = node( 'details', undefined, 'nlr-protected-fields' ); protectedList.append( node( 'summary', protectedFields.length + ' fixed design controls' ) ); protectedFields.forEach( function ( item ) { protectedList.append( help( item.label + ': ' + ( item.reason || 'This native control stays protected.' ) ) ); } ); wrap.append( protectedList ); }
			if ( ! fields.length ) { wrap.append( help( allFields.length ? 'These fields are governed by the content regions below. Map their design patterns there.' : 'No editable content fields are exposed for this pattern.' ) ); return wrap; }
			var nativeField = fields.find( function ( item ) { return item.target === selected; } ), binding = ( owner.bindings || [] ).find( function ( item ) { return item.target === selected; } ), inspector = node( 'div', undefined, 'nlr-edit-card' ); inspector.setAttribute( 'data-nlr-view-scope', 'inspector:' + key + ':' + nativeField.target ); inspector.append( node( 'h4', nativeField.label ) );
			var faqTarget = controller.state.builder === 'brizy' && /^\/controls\/([^/]+)\/faq\/items\//.exec( selected );
			if ( faqTarget ) {
				var nodeId = faqTarget[1], selection = owner.best4u_faq, active = selection && selection.node === nodeId;
				var hasRowBindings = ( owner.bindings || [] ).some( function ( item ) { return item.target.startsWith( '/controls/' + nodeId + '/faq/' ); } );
				if ( ! hasRowBindings && ( ! selection || active ) ) {
					inspector.append( field( 'Best4U FAQ mapping', select( [
						{ value: '', label: 'Map individual rows' },
						{ value: 'remove', label: 'Fill supplied FAQs and remove the widget when empty' },
						{ value: 'keep', label: 'Fill supplied FAQs and preserve the widget when empty' }
					], active ? selection.empty : '', function ( value ) {
						controller.edit( function () {
							if ( value ) { owner.best4u_faq = { node: nodeId, empty: value }; }
							else { delete owner.best4u_faq; }
						} );
					} ), 'Whole-widget mapping uses up to eight supplied pairs. Map an article body for additional FAQs.' ) );
					if ( active ) { wrap.append( inspector ); return wrap; }
				} else if ( hasRowBindings ) { inspector.append( help( 'Clear this FAQ’s individual row mappings to enable whole-widget mapping.' ) ); }
			}
			if ( nativeField.element_type === 'core/html' && nativeField.target.endsWith( '/innerHTML' ) ) { inspector.append( help( 'This saved field covers the whole Custom HTML block. To map its headings, text and links separately, capture a fresh layout in step 2. A fresh capture starts with empty field choices.' ) ); }
			if ( /\/settings\/editor$/.test( nativeField.target ) || nativeField.locator && nativeField.locator.element_type === 'text-editor' ) { inspector.append( help( 'This is one complete rich-text field. Its headings and paragraphs belong to the same widget; this purpose replaces the whole field.' ) ); }
			if ( key === 'main:fixed' && canvasChoices.length > 1 ) { var choices = node( 'div', undefined, 'nlr-canvas-choices' ); choices.append( help( 'This native widget contains several controls. Choose the one you want to map.' ) ); canvasChoices.forEach( function ( item ) { choices.append( button( item.label, function () { selectNativeTarget( item.target, true ); }, false, controller.state.busy ) ); } ); inspector.append( choices ); }
			if ( nativeField.kind === 'schema_value' ) { inspector.append( help( 'Structured data has no visible element in the preview. Only JSON-LD values with a Custom purpose are included on the generated page. Give this value a name and explain what NOVA should supply.' ) ); }
            if ( nativeField.example ) { inspector.append( node( 'div', 'Existing example: ' + nativeField.example, 'nlr-readonly' ) ); }
			var status = canvasStatuses[nativeField.field_id], reasons = { empty_field: 'This field is empty on the example category.', multiple_matches: 'Multiple rendered elements match this value. Choose the field in the inventory.', no_rendered_match: 'No matching content was found in the rendered archive.' };
            if ( status && ! status.visible && reasons[status.reason] ) { inspector.append( help( reasons[status.reason] ) ); }
            var rulesText = fieldRules( nativeField ); if ( rulesText ) { inspector.append( help( rulesText ) ); } if ( nativeField.locator && [ 'none', 'unavailable' ].includes( nativeField.locator.strategy ) || nativeField.locator && nativeField.locator.status === 'unavailable' ) { inspector.append( help( 'This field is editable in the inventory. Its theme-controlled location cannot be verified in the page preview.' ) ); }
			if ( nativeField.context === 'taxonomy' && nativeField.kind === 'top_content' ) {
				inspector.append( help( 'Preserve this field’s current value on each destination, including its saved translation. New categories and tags leave this field empty.' ) );
			}
			var role = assignedRole( binding ), removable = canOmit( nativeField, key ), omitted = omissionFor( owner, nativeField ), purposeChoices = [ { value: '', label: nativeField.kind === 'schema_value' ? 'Omit this schema value' : nativeField.context === 'taxonomy' ? 'Preserve destination content' : 'Keep existing content' } ].concat( rolesFor( nativeField ).map( function ( item ) { return { value: item.id, label: item.label }; } ) ); if ( binding && ! role ) { purposeChoices.push( { value: 'configured', label: 'Existing mapping: ' + ( binding.label || nativeField.label ) } ); } if ( omitted && nativeField.can_omit_value && omitted.target !== nativeField.target ) { removable = false; } if ( omitted && ! removable ) { purposeChoices.push( { value: 'omit', label: 'Removed with enclosing section' } ); } if ( removable ) { purposeChoices.push( { value: 'omit', label: nativeField.can_omit_value ? 'Omit this field from new pages' : 'Remove this element from new pages' } ); }
			inspector.append( field( 'What type of content should go in this field?', select( purposeChoices, binding ? role || 'configured' : omitted ? 'omit' : '', function ( value ) { if ( value === 'configured' ) { return; } controller.edit( function () { if ( omitted && ! removable && value !== 'omit' ) { owner.omissions = owner.omissions.filter( function ( item ) { return item !== omitted; } ); } if ( removable ) { setOmission( owner, nativeField, value === 'omit' ); } if ( value === 'omit' ) { return; } if ( ! value ) { owner.bindings = ( owner.bindings || [] ).filter( function ( item ) { return item.target !== selected; } ); } else { assignRole( owner, nativeField, value, key, value === 'custom' ? nativeField.label : undefined ); } } ); } ), 'Choose its purpose. NOVA decides the page’s topic; this template describes where each part belongs.' ) );
			if ( ! omitted && key === 'main:fixed' && controller.state.mode === 'static' && nativeField.writable && ( nativeField.section_scopes || [] ).length ) {
				var scopes = nativeField.section_scopes.slice().reverse(), chosenScope = null;
				var applySection = button( 'Remove selected section from new pages', function () {
					if ( chosenScope ) { controller.edit( function () { setOmission( owner, nativeField, true, chosenScope ); } ); }
				}, false, true );
				var affected = help( '' );
				inspector.append( field( 'Enclosing section', select( [ { value: '', label: 'Choose a section' } ].concat( scopes.map( function ( scope ) {
					return { value: scope.target, label: scope.label };
				} ) ), '', function ( value ) {
					chosenScope = scopes.find( function ( scope ) { return scope.target === value; } );
					applySection.disabled = ! chosenScope;
					var members = chosenScope ? metadata.fields.filter( function ( item ) { return ownedBy( item, value ); } ) : [];
					affected.textContent = members.length ? members.length + ' captured fields in this section. Removing it also clears their mappings.' : '';
					if ( canvasReady ) { bindCanvas( controller.state, value ); canvasBindingKey = ''; }
				} ) ), affected, applySection );
			}
			if ( omitted && nativeField.can_omit_value && omitted.target === nativeField.target ) { inspector.append( help( 'New pages leave this field empty and keep the rest of its row.' ) ); }
			else if ( omitted ) { var siblings = ( metadata.fields || [] ).filter( function ( item ) { return item.target !== nativeField.target && omissionFor( owner, item ) === omitted; } ); inspector.append( help( 'The whole element “' + ( omitted.label || nativeField.label ) + '” is left out of every page created from this layout' + ( siblings.length ? ', including ' + siblings.map( function ( item ) { return item.label; } ).join( ', ' ) : '' ) + '. The example page itself stays unchanged.' ) ); }
			if ( binding && nativeField.element_type === 'heading' && /\/settings\/title$/.test( nativeField.target ) && fieldFormats( nativeField ).includes( 'text' ) && fieldFormats( nativeField ).includes( 'html' ) ) { inspector.append( field( 'Heading text format', select( [ { value: 'text', label: 'Plain text (recommended)' }, { value: 'html', label: 'Inline HTML' } ], binding.format, function ( value ) { controller.edit( function () { binding.format = value; if ( value !== 'text' ) { delete binding.copy_if_missing; } } ); } ), 'Plain text accepts NOVA titles while preserving the heading’s styling. Keep inline HTML when this field needs formatting within its text.' ) ); }
			if ( binding ) { if ( role === 'custom' ) { inspector.append( field( 'Name this custom purpose', input( binding.label, function ( value ) { controller.edit( function () { binding.label = value.trim(); }, false ); } ), 'For example: Customer promise or Installation advice.' ) ); } var customPurpose = role === 'custom', fieldContext = node( customPurpose ? 'div' : 'details' ); if ( ! customPurpose ) { fieldContext.append( node( 'summary', 'Extra Field Context' ) ); } fieldContext.append( field( customPurpose ? 'Guidance for this custom purpose (required)' : 'Optional context for this field', input( binding.instructions || '', function ( value ) { controller.edit( function () { binding.instructions = value; }, false ); }, true ), customPurpose ? 'Explain what NOVA should write for this purpose.' : 'Add guidance only when the field needs clarification. NOVA still chooses the page’s topic.' ) ); if ( supportsComposition( controller.state ) && binding.format === 'text' && ! nativeField.native_media && nativeField.kind !== 'email' && ( key === 'main:fixed' || ( key === 'custom:fixed' && [ 'text', 'textarea' ].includes( nativeField.kind ) ) ) ) { fieldContext.append( compositionControl( binding, key + ':' + binding.target ) ); } inspector.append( fieldContext ); var requiredControl = check( 'Require a supplied value for this field', binding.required === true || nativeField.required === true, function ( enabled ) { controller.edit( function () { binding.required = nativeField.required === true || enabled; }, false ); }, nativeField.required === true ? 'The site’s field definition requires a value. Its validation rules remain active.' : 'Require the writer to supply this field. Optional fields can be left out; empty content is accepted only where the site’s field definition permits it. In a fixed builder layout, an element whose optional fields are all left empty is removed from that page, along with a section left with nothing to show. In ACF layouts, the same applies to repeater and flexible-content rows, as far as the field’s minimum number of rows allows.' ); if ( nativeField.required === true && requiredControl.querySelectorAll ) { requiredControl.querySelectorAll( 'input' ).forEach( function ( control ) { control.disabled = true; } ); } inspector.append( requiredControl ); }
			else if ( ! omitted && nativeField.kind === 'widget_structure' ) { inspector.append( help( 'Keep the original widget, remove it from new pages, or choose an enclosing section to remove.' ) ); }
			else if ( ! omitted ) { inspector.append( help( 'This field keeps its current content. Assign a purpose when you want generated content to replace it.' + ( removable ? ' Or remove the whole element from new pages.' : '' ) ) ); }
            if ( ! binding && ! omitted && key === 'main:fixed' ) {
                var localeInfo = controller.state.design.locale_preservation;
                if ( localeInfo && [ 'translatepress', 'weglot' ].includes( localeInfo.provider ) ) {
                    inspector.append( help( 'Existing translations of this content are managed by ' + ( localeInfo.provider === 'weglot' ? 'Weglot' : 'TranslatePress' ) + ' when the localized page is rendered.' ) );
                } else if ( localeInfo && [ 'polylang', 'wpml' ].includes( localeInfo.provider ) ) {
                    var referenceFields = localeInfo.reference_fields || localeInfo.fields || {}, locales = referenceFields[ nativeField.target ] || [];
                    inspector.append( help( locales.length ? ( localeInfo.saved ? 'Saved localized values: ' : 'Localized values will be saved for: ' ) + locales.join( ', ' ) + '. Other locales use the captured reference value.' : 'No matching localized value is saved for this field. It uses the captured reference value. Saving refreshes values from linked locale references.' ) );
                    if ( controller.state.mode === 'static' ) {
                        var normalizedLocale = function ( value ) { return String( value || '' ).toLowerCase().replace( /_/g, '-' ); };
                        ( localeInfo.catalog || [] ).forEach( function ( entry ) {
                            if ( normalizedLocale( entry.locale ) === normalizedLocale( localeInfo.source_locale ) || locales.some( function ( locale ) { return normalizedLocale( locale ) === normalizedLocale( entry.locale ); } ) ) { return; }
                            var localeKey = Object.keys( owner.locale_values || {} ).find( function ( locale ) { return normalizedLocale( locale ) === normalizedLocale( entry.locale ) || normalizedLocale( locale ) === normalizedLocale( entry.code ); } ) || entry.locale.replace( /_/g, '-' );
                            var manual = owner.locale_values && owner.locale_values[localeKey] || {};
                            inspector.append( field( 'Manual value · ' + entry.locale, input( manual[nativeField.target] || '', function ( value ) {
                                controller.edit( function () {
                                    owner.locale_values = owner.locale_values || {};
                                    owner.locale_values[localeKey] = owner.locale_values[localeKey] || {};
                                    if ( value.trim() ) { owner.locale_values[localeKey][nativeField.target] = value; }
                                    else { delete owner.locale_values[localeKey][nativeField.target]; }
                                    if ( ! Object.keys( owner.locale_values[localeKey] ).length ) { delete owner.locale_values[localeKey]; }
                                    if ( ! Object.keys( owner.locale_values ).length ) { delete owner.locale_values; }
                                }, false );
                            }, nativeField.format === 'html' ), 'Optional fallback for this locale. Leave empty to use the reference value. A linked reference value takes precedence when one becomes available.' ) );
                        } );
                    }
                    ( localeInfo.unavailable || [] ).forEach( function ( entry ) { inspector.append( help( entry.locale + ': ' + entry.reason ) ); } );
                }
            }
			wrap.append( inspector, help( ( owner.bindings || [] ).length + ' selected content fields. Design settings stay protected.' ) ); return wrap;
		}
		function canOmit( nativeField, key ) {
			var state = controller.state, element = nativeField.node_target;
			return key === 'main:fixed' && state.mode === 'static' && state.builder !== 'core' && ( nativeField.can_omit_value || typeof element === 'string' && /^\/document(?:\/.+)?\/[0-9]+$/.test( element ) ) && ! nativeField.native_post && ! /^\/native_post\//.test( nativeField.target || '' );
		}
		function setOmission( owner, nativeField, enabled, section ) {
			var element = section ? section.target : nativeField.can_omit_value ? nativeField.target : nativeField.node_target, inside = function ( target ) { return target === element || target.indexOf( element + '/' ) === 0; };
			var ownedTargets = new Set( ( controller.state.design.fields || [] ).filter( function ( field ) { return ownedBy( field, element ); } ).map( function ( field ) { return field.target; } ) );
			// A removed element takes all its fields with it; choosing a purpose for one of them keeps the element.
			var omissions = ( owner.omissions || [] ).filter( function ( item ) { return enabled ? ! inside( item.target ) && ! ownedTargets.has( item.target ) : ! ownedBy( nativeField, item.target ); } );
			if ( enabled ) { owner.bindings = ( owner.bindings || [] ).filter( function ( binding ) { return ! inside( binding.target ) && ! ownedTargets.has( binding.target ); } ); omissions.push( { target: element, label: String( section ? section.label : nativeField.label || '' ).split( ' · ' )[0].slice( 0, 200 ) } ); }
			if ( omissions.length ) { owner.omissions = omissions; } else { delete owner.omissions; }
		}
		function editableContainers( scope, metadata ) {
			var state = controller.state, resource = controller.resource(), taxonomy = metadata.blueprint && metadata.blueprint.type === 'taxonomy' || metadata.source_reference && metadata.source_reference.reference_type === 'term' || resource && resource.type === 'taxonomy';
			return ( metadata.containers || [] ).filter( function ( item ) { return ! ( scope !== 'custom' && state.builder === 'core' && taxonomy && [ '/document/sections', '/document/faqs' ].includes( item.target ) ) && ( ( item.items || [] ).length || ( item.schema_prototype || [] ).length ); } );
		}
		function groupedTabs( region, owner ) {
			if ( region.projection ) { return true; }
			if ( controller.state.builder !== 'elementor' || ! region.target.endsWith( '/elements' ) ) { return false; }
			var parentPath = region.target.slice( 0, -9 ); if ( ! parentPath ) { return false; } var parent = contentValue( owner.blueprint || owner.native || {}, parentPath ); return !! parent && parent.widgetType === 'nested-tabs';
		}
		function composer( scope, metadata, parent, variant ) {
			var containers = editableContainers( scope, metadata ); if ( ! containers.length ) { return node( 'div' ); }
			var key = scope + ':' + ( parent ? parent.id : 'root' ) + ':' + ( variant || '' ), draft = composers[ key ] || ( composers[ key ] = { target: '', start: 0, count: 1, prototype_start: 0, prototype_count: 1, source: '', kind: 'repeat', label: '' } ), wrap = node( 'details' ); wrap.setAttribute( 'data-nlr-view-scope', 'composer:' + key ); wrap.append( node( 'summary', parent ? 'Add a nested content region' : 'Add a repeatable or optional region' ) );
			if ( ! containers.some( function ( item ) { return item.target === draft.target; } ) ) { draft.target = containers[ 0 ].target; } var container = containers.find( function ( item ) { return item.target === draft.target; } ), items = container.items || [], schemaOnly = ! items.length && Array.isArray( container.schema_prototype ) && container.schema_prototype.length > 0, typedList = container.schema && container.schema.type === 'array' || [ 'repeater', 'flexible_content' ].includes( container.kind );
			if ( typedList ) { draft.start = 0; draft.count = items.length; draft.prototype_start = 0; draft.prototype_count = 1; draft.kind = 'repeat'; draft.source = '/custom/list_' + targetHash( key + ':' + container.target ); draft.label = draft.label || container.label; }
			wrap.append( field( 'Where should the region appear?', select( containers.map( function ( item ) { return { value: item.target, label: item.label }; } ), draft.target, function ( value ) { draft.target = value; draft.start = 0; draft.count = 1; draft.prototype_start = 0; draft.prototype_count = 1; draft.source = ''; draft.kind = 'repeat'; draft.label = ''; render(); } ) ) );
			if ( schemaOnly ) { wrap.append( help( 'This custom list is empty on the example. Its declared field definition supplies a blank item pattern, so new content can still fill it.' ) ); }
			else if ( typedList ) { wrap.append( help( 'This is a defined list. NOVA supplies as many items as the content needs, using the site’s existing fields for each item. The supplied list replaces all example items.' ) ); }
			else {
			wrap.append( field( 'First example item to replace', select( items.map( function ( item, index ) { return { value: String( item.index === undefined ? index : item.index ), label: item.label || 'Design item ' + ( index + 1 ) }; } ), String( draft.start ), function ( value ) { draft.start = Number( value ); draft.count = 1; draft.prototype_start = draft.start; draft.prototype_count = 1; render(); } ), 'Choose the old examples this content region replaces. The protected frame around that range stays in place.' ) );
			wrap.append( field( 'Example items to replace', select( Array.from( { length: Math.max( 1, items.length - draft.start ) }, function ( _, index ) { return { value: String( index + 1 ), label: String( index + 1 ) }; } ), String( draft.count ), function ( value ) { draft.count = Number( value ); draft.prototype_start = draft.start; draft.prototype_count = 1; render(); } ) ) );
			var pattern = node( 'details' ); pattern.append( node( 'summary', 'Choose the repeating design pattern' ), help( 'Use one example, or a consecutive heading-and-body group. It becomes one pattern per new content item.' ), field( 'Pattern starts at', select( items.slice( draft.start, draft.start + draft.count ).map( function ( item, index ) { return { value: String( draft.start + index ), label: item.label || 'Native design item ' + ( draft.start + index + 1 ) }; } ), String( draft.prototype_start ), function ( value ) { draft.prototype_start = Number( value ); draft.prototype_count = 1; render(); } ) ), field( 'Pattern includes', select( Array.from( { length: Math.max( 1, draft.start + draft.count - draft.prototype_start ) }, function ( _, index ) { return { value: String( index + 1 ), label: ( index + 1 ) + ' native element' + ( index ? 's' : '' ) }; } ), String( draft.prototype_count ), function ( value ) { draft.prototype_count = Number( value ); } ) ) ); wrap.append( help( 'Each new content item uses one example pattern, starting with the first selected item.' ), pattern ); }
			if ( ! typedList ) { wrap.append( field( 'Content to use', select( sourceChoices( metadata, true ), draft.source, function ( value ) { draft.source = value; } ) ), field( 'Behavior', select( [ { value: 'repeat', label: 'Repeat for each content item' }, { value: 'optional', label: 'Show once when this content is present' } ], draft.kind, function ( value ) { draft.kind = value; } ) ) ); } wrap.append( field( 'Name this region', input( draft.label, function ( value ) { draft.label = value; } ), 'For example: Category buttons, FAQs or Feature cards.' ) ); if ( container.required || container.min_items || container.max_items ) { wrap.append( help( 'The site’s field definition allows ' + ( container.min_items || ( container.required ? 1 : 0 ) ) + '–' + ( container.max_items || 500 ) + ' content items.' ) ); }
			wrap.append( button( 'Add region', function () { if ( ! draft.source || ! items.length && ! schemaOnly ) { controller.state.feedback = 'Choose the content and a native prototype for this region.'; controller.state.error = true; render(); return; } var request = copy( draft ); if ( schemaOnly ) { request.start = 0; request.count = 0; delete request.prototype_start; delete request.prototype_count; } controller.addRegion( scope, request, parent, variant ); }, true, controller.state.busy || ! items.length && ! schemaOnly ) ); return wrap;
		}
		function regionEditor( region, owner, scope, fallback, depth ) {
			var wrap = node( 'section', undefined, 'nlr-region' + ( depth ? ' nlr-region-child' : '' ) ), metadata = controller.state.regionMeta[ region.id ] || fallback, header = node( 'div', undefined, 'nlr-region-header' ); wrap.setAttribute( 'data-nlr-view-scope', 'region:' + scope + ':' + region.id ); header.append( node( 'h4', region.label || 'Content region' ), button( 'Remove region', function () { controller.edit( function () { owner.regions = owner.regions.filter( function ( item ) { return item !== region; } ); } ); }, false ) ); wrap.append( header, help( region.kind === 'optional' ? 'Shown when its content is present.' : 'The number of native groups follows the number of content items.' ) ); var context = node( 'details' ); context.append( node( 'summary', 'Extra Region Context (optional)' ), field( 'Content instructions for this region', input( region.instructions || '', function ( value ) { controller.edit( function () { region.instructions = value; }, false ); }, true ) ) ); wrap.append( context );
			wrap.append( field( 'When this region has no content', select( [ { value: 'remove', label: 'Remove the whole region' }, { value: 'keep', label: 'Keep the designed example as fallback' } ], region.empty || 'remove', function ( value ) { controller.edit( function () { region.empty = value; } ); } ), 'This applies to the whole optional or repeating region. Fixed fields outside it keep their place in the layout.' ) );
			if ( region.variants && Object.keys( region.variants ).length ) { var layouts = metadata.layouts && metadata.layouts.length ? metadata.layouts : Object.keys( region.variants ).map( function ( name ) { return { value: name, label: name }; } ); var selectedVariant = variantTabs[ region.id ] || layouts[ 0 ].value; variantTabs[ region.id ] = selectedVariant; wrap.append( field( 'Custom field layout', select( layouts.map( function ( item ) { return { value: item.value, label: item.label }; } ), selectedVariant, function ( value ) { variantTabs[ region.id ] = value; render(); } ), 'Each declared layout has its own fields and nested rows. The supplied content chooses its layout.' ) ); var prototype = region.variants[ selectedVariant ], variantMeta = metadata.variants_meta && metadata.variants_meta[ selectedVariant ] || metadata; wrap.append( bindingEditor( prototype, variantMeta, scope + ':' + region.id + ':' + selectedVariant ) ); ( prototype.regions || [] ).forEach( function ( child ) { wrap.append( regionEditor( child, prototype, scope, variantMeta, depth + 1 ) ); } ); if ( depth < 8 ) { wrap.append( composer( scope, variantMeta, region, selectedVariant ) ); } }
			else { wrap.append( bindingEditor( region.prototype, metadata, scope + ':' + region.id ) ); ( region.prototype.regions || [] ).forEach( function ( child ) { wrap.append( regionEditor( child, region.prototype, scope, metadata, depth + 1 ) ); } ); if ( depth < 8 ) { wrap.append( composer( scope, metadata, region ) ); } }
			var options = node( 'details' ); options.append( node( 'summary', 'Extra region options' ) ); if ( region.kind === 'optional' ) { options.append( check( 'Use the surrounding content inside this optional frame', region.context === 'parent', function ( enabled ) { controller.edit( function () { region.context = enabled ? 'parent' : 'item'; } ); }, 'For a frame around a list such as FAQs, keep the surrounding content so nested rules can read that list. A single call to action uses its own item.' ) ); } if ( region.kind === 'repeat' && groupedTabs( region, owner ) ) { options.append( check( 'Group sections using their mobile group', !! region.projection, function ( enabled ) { controller.edit( function () { if ( enabled ) { region.projection = { group_by: '/mobile_group', title_source: '/mobile_title' }; } else { delete region.projection; } } ); }, 'For a grouped tab layout, content can combine sections under one navigation heading. Desktop and mobile visibility still comes from the design.' ) ); } if ( options.children.length > 1 ) { wrap.append( options ); } return wrap;
		}
		function recipeEditor( scope, recipe, design ) { var wrap = node( 'section', undefined, 'nlr-panel' ); wrap.setAttribute( 'data-nlr-view-scope', 'recipe:' + scope ); wrap.append( node( 'h3', scope === 'custom' ? 'Custom fields & nested rows' : 'Choose what the writer can change' ), bindingEditor( recipe, design, scope + ':fixed' ) ); if ( controller.state.mode !== 'static' && ( ( recipe.regions || [] ).length || editableContainers( scope, design ).length ) ) { wrap.append( node( 'h3', 'Repeatable content regions', 'nlr-region-list' ), help( 'Use this only for a list or a design group whose item count changes. Headings and paragraphs inside one rich-text field do not need a separate region.' ) ); ( recipe.regions || [] ).forEach( function ( region ) { wrap.append( regionEditor( region, recipe, scope, design, 0 ) ); } ); wrap.append( composer( scope, design ) ); } return wrap; }
		function reviewDraftPanel( result ) { var panel = node( 'section', undefined, 'nlr-feedback nlr-draft-result' ), id = Number( result.id || result.post_id ); panel.append( node( 'h3', 'Native review draft #' + id ), help( 'Open the completed draft to review its saved native layout. Keep editing your template below.' ) ); var links = node( 'div', undefined, 'nlr-draft-links' ); [ [ 'edit_url', 'Open WordPress draft' ], [ result.view_url ? 'view_url' : 'preview_url', 'Preview draft' ] ].forEach( function ( entry ) { if ( result[ entry[0] ] ) { var link = node( 'a', entry[1], 'button' ); link.href = result[ entry[0] ]; link.target = '_blank'; link.rel = 'noopener'; links.append( link ); } } ); panel.append( links ); return panel; }
		function reusableBlocksEditor() {
			var state = controller.state, blocks = state.design.reusable_blocks || [], wrap = node( 'section', undefined, 'nlr-panel nlr-reusable-blocks' );
			wrap.append( node( 'h3', state.builder === 'elementor' ? 'Shared Elementor components' : 'Reusable UX Blocks' ) );
            if ( state.builder !== 'elementor' ) { wrap.append( help( 'Keep shared content linked when NOVA should not change it. Capture an individual block to store its current layout here and choose fields to map.' ) ); }
            blocks.forEach( function ( block ) {
				var row = node( 'section', undefined, 'nlr-reusable-block' ), linked = block.mode === 'linked';
				if ( state.builder !== 'elementor' ) {
                    row.append( node( 'h4', block.label || 'UX Block ' + ( block.reference || '' ) ), node( 'strong', linked ? 'Keep linked' : 'Captured for mapping' ) );
                    row.append( help( linked ? 'This unchanged block uses the reusable source at render time. Keep that UX Block available; edits to it will also appear on these pages.' : 'This copy is stored in the template. Its mapped fields no longer depend on the original UX Block. Any nested blocks marked Keep linked remain shared.' ) );
                } else {
                    row.append( node( 'h4', block.label || 'Shared component' ) );
                    if ( ! linked ) { row.append( help( 'This page uses an independent copy.' ) ); }
                }
                var locales = state.design.locale_preservation || {}, choices = state.design.global_widget_choices || [];
                if ( state.recipe.mode === 'static' && linked && block.kind === 'global' && locales.provider === 'wpml' ) {
                    var widget = contentValue( state.recipe.blueprint, block.target ) || {};
                    var sourceId = Number( block.source_id || widget.templateID );
                    var sourceChoice = choices.find( function ( item ) { return Number( item.id ) === sourceId; } );
                    var widgetType = block.widget_type || ( sourceChoice && sourceChoice.type );
                    ( locales.catalog || [] ).filter( function ( lang ) { return lang.locale !== locales.source_locale && !( block.linked_languages || [] ).includes( lang.code ); } ).forEach( function ( lang ) {
                        var languageName = lang.locale;
                        try {
                            var tag = lang.locale.replace( /_/g, '-' ), base = tag.split( '-' )[0];
                            var regional = locales.catalog.some( function ( other ) { return other.code !== lang.code && other.locale.split( /[-_]/ )[0] === base; } );
                            languageName = new Intl.DisplayNames( [ doc.documentElement.lang || 'en' ], { type: 'language' } ).of( regional ? tag : base );
                        } catch ( error ) { /* Keep the native locale label where display names are unavailable. */ }
                        var configured = ( state.recipe.widget_fallbacks || {} )[block.target];
                        var current = configured && configured.languages[lang.code] || '';
                        var options = [ { value: '', label: 'Use the original widget' } ].concat( choices.filter( function ( item ) { return item.type === widgetType && Number( item.id ) !== sourceId; } ).map( function ( item ) { return { value: String( item.id ), label: item.label + ' (#' + item.id + ')' }; } ) );
                        if ( current && ! options.some( function ( item ) { return item.value === String( current ); } ) ) { options.push( { value: String( current ), label: 'Widget #' + current } ); }
                        function setWidget( value ) {
                            controller.edit( function () {
                                var fallbacks = state.recipe.widget_fallbacks || {}, selection = fallbacks[block.target] || { source: sourceId, languages: {} };
                                if ( value ) { selection.languages[lang.code] = Number( value ); fallbacks[block.target] = selection; }
                                else { delete selection.languages[lang.code]; if ( ! Object.keys( selection.languages ).length ) { delete fallbacks[block.target]; } }
                                if ( Object.keys( fallbacks ).length ) { state.recipe.widget_fallbacks = fallbacks; } else { delete state.recipe.widget_fallbacks; }
                                state.widgetLocale = lang.code;
                            } );
                        }
                        var selector = select( options.concat( [ { value: 'manual', label: 'Enter a template ID…' } ] ), String( current ), function ( value ) {
                            manual.hidden = value !== 'manual';
                            if ( manual.hidden ) { setWidget( value ); } else { idInput.focus(); }
                        } );
                        row.append( field( languageName + ' pages', selector, 'Choose what to show when there is no linked translation.' ) );
                        var manual = node( 'div' ), idInput = node( 'input' );
                        idInput.type = 'number'; idInput.min = '1'; idInput.step = '1'; idInput.required = true;
                        manual.hidden = true; manual.append( field( 'Global widget ID', idInput ), button( 'Use this widget', function () {
                            if ( idInput.reportValidity() && Number.isSafeInteger( Number( idInput.value ) ) ) { setWidget( idInput.value ); }
                        }, false ) ); row.append( manual );
                    } );
                }
                if ( block.reason ) { row.append( help( block.reason ) ); }
				if ( linked ) {
                    var copyButton = button( state.builder === 'elementor' ? 'Create independent copy for mapping' : 'Capture for mapping', function () { controller.captureReusableBlock( block.target ); }, false, state.busy || block.expandable === false );
                    if ( state.builder === 'elementor' ) {
                        var settings = node( 'details' ); settings.append( node( 'summary', 'More options' ), copyButton ); row.append( settings );
                    } else { row.append( copyButton ); }
                }
				wrap.append( row );
			} );
			return wrap;
		}
		function sharedBeaverEditor() {
			var snapshot = controller.state.design.locale_preservation || {}, components = snapshot.shared_templates || [], wrap = node( 'section', undefined, 'nlr-panel' );
			var providerManaged = [ 'translatepress', 'weglot' ].includes( snapshot.provider );
			wrap.append( node( 'h3', 'Linked Beaver components' ), help( providerManaged ? 'Shared Beaver components stay linked. Existing translations of their rendered content are managed by ' + snapshot.provider + '.' : 'Each page keeps its shared component linked. Publishing selects the saved template for the page’s language. Edit the text and design in the shared Beaver template.' ) );
			components.forEach( function ( component ) {
				var row = node( 'section', undefined, 'nlr-reusable-block' );
				row.append( node( 'h4', component.label || 'Shared Beaver component' ), node( 'strong', 'Keep linked' ) );
				if ( component.variants.length ) { row.append( help( 'Linked language templates · ' + component.variants.map( function ( variant ) { return variant.locale; } ).join( ', ' ) + '.' ) ); }
				if ( component.reason ) { row.append( help( component.reason ) ); }
				if ( component.missing.length ) { row.append( help( 'No linked template for ' + component.missing.join( ', ' ) + '. These languages keep the reference component. Link a translated shared template in Polylang or WPML, then capture and save this layout again.' ) ); }
				wrap.append( row );
			} );
			return wrap;
		}
		var termPickers = new Map();
		function fixedTermsEditor( state ) {
			var section = node( 'details', undefined, 'nlr-region-list nlr-fixed-terms' ), choices = state.design.term_taxonomies;
			section.setAttribute( 'data-nlr-view-key', 'fixed-terms' );
			var rows = state.recipe.fixed_terms || [], locale = state.termLocale || '*';
			section.append( node( 'summary', 'Categories, tags and other terms' ), node( 'h4', 'Always assign to new posts' ), help( 'Every checked term is added to new posts using this layout. NOVA does not choose terms based on the article.' ) );
			var locales = new Set( rows.map( function ( row ) { return row.locale; } ) );
			var settings = state.design.term_locale_settings || state.design.locale_preservation || {}, catalog = settings.catalog || [];
			catalog.forEach( function ( entry ) { if ( entry.locale ) { locales.add( entry.locale.toLowerCase().replace( /_/g, '-' ) ); } } );
			locales.add( locale ); locales.delete( '*' );
			var main = state.design.term_main_language || '';
			function usesDefaults( value ) {
				if ( ! main || rows.some( function ( row ) { return row.locale === value; } ) ) { return false; }
				return value === main || catalog.some( function ( entry ) { return entry.code === main && ( entry.locale || '' ).toLowerCase().replace( /_/g, '-' ) === value; } );
			}
			var options = [ { value: '*', label: main ? 'All locales (main language: ' + main + ')' : 'All locales (default)' } ];
			Array.from( locales ).sort().forEach( function ( value ) {
				if ( usesDefaults( value ) ) { return; }
				var label = value;
				try { label = Intl.getCanonicalLocales( value )[0]; } catch ( error ) { /* Keep the stored locale code. */ }
				options.push( { value: value, label: label } );
			} );
			if ( options.length > 1 ) {
				section.append( field( 'Destination locale', select( options, locale, function ( value ) { state.termLocale = value === '*' ? '' : value; render(); } ) ) );
			}
			var providers = { wpml: 'WPML', polylang: 'Polylang', translatepress: 'TranslatePress', weglot: 'Weglot' };
			if ( [ 'wpml', 'polylang' ].includes( settings.provider ) ) {
				section.append( help( providers[settings.provider] + ' supplies the linked terms for each language. Open +N to exclude a translation. Missing translations are skipped.' ) );
			} else if ( [ 'translatepress', 'weglot' ].includes( settings.provider ) ) {
				section.append( help( providers[settings.provider] + ' translates the same WordPress post. Its categories and tags are shared across languages.' ) );
			}
			if ( locale !== '*' ) { section.append( help( 'Selecting a term here replaces the defaults for that taxonomy in this locale. Remove its last local selection to use the defaults again.' ) ); }
			function update( values ) { controller.edit( function () { if ( values.length ) { state.recipe.fixed_terms = values; } else { delete state.recipe.fixed_terms; } } ); }
			Object.keys( choices ).forEach( function ( tax ) {
				var group = node( 'fieldset' ), chips = node( 'div', undefined, 'nlr-term-chips' ), extra = node( 'div' ), status = help( '' );
				var scoped = rows.filter( function ( row ) { return row.taxonomy === tax && row.locale === locale; } );
				var selected = scoped.length ? scoped : rows.filter( function ( row ) { return row.taxonomy === tax && row.locale === '*'; } );
				var key = JSON.stringify( [ state.resourceId, tax, locale ] );
				var picker = termPickers.get( key );
				if ( ! picker ) { picker = { expanded: false, query: '', pages: [], families: new Map() }; termPickers.set( key, picker ); }
				function primary( slug ) { var family = picker.families.get( slug ); return family ? family.slug : slug; }
				function toggle( slug ) {
					var exists = selected.some( function ( row ) { return primary( row.slug ) === slug; } );
					if ( ! exists ) { update( rows.concat( [ { taxonomy: tax, locale: locale, slug: slug } ] ) ); }
					else if ( scoped.length ) { update( rows.filter( function ( row ) { return ! ( row.taxonomy === tax && row.locale === locale && primary( row.slug ) === slug ); } ) ); }
					else if ( selected.length > 1 ) {
						update( rows.concat( selected.filter( function ( row ) { return primary( row.slug ) !== slug; } ).map( function ( row ) { return Object.assign( {}, row, { locale: locale } ); } ) ) );
					}
				}
				var panel = node( 'div', undefined, 'nlr-term-panel' );
				function paint() {
					panel.replaceChildren(); panel.hidden = true; chips.replaceChildren(); var terms = new Map();
					selected.forEach( function ( row ) { terms.set( primary( row.slug ), picker.families.get( row.slug ) || { slug: row.slug, label: row.slug } ); } );
					var matches = picker.pages;
					matches.forEach( function ( term ) {
						if ( picker.expanded || terms.size < 10 ) { terms.set( term.slug, term ); }
					} );
					terms.forEach( function ( term, slug ) {
						var label = term.label;
						var active = selected.some( function ( row ) { return primary( row.slug ) === slug; } );
						var wrap = node( 'span', undefined, 'nlr-term-option' );
						var caption = label + ( term.locale_only ? ' · ' + term.language : '' );
						if ( Number.isInteger( term.count ) ) { caption += ' (' + term.count + ')'; }
						var control = button( caption, function () { toggle( slug ); }, false, active && ! scoped.length && selected.length === 1 );
						control.setAttribute( 'aria-pressed', String( active ) ); control.setAttribute( 'data-nlr-view-key', 'term:' + tax + ':' + slug );
						if ( control.disabled ) { control.title = 'Inherited default. Select another term to replace it for this locale.'; }
						wrap.append( control );
						var variants = term.translations || [];
						var links = ( state.design.reference_term_links || {} )[tax] || {};
						var linked = [ term ].concat( variants ).find( function ( entry ) { return links[entry.slug]; } );
						function highlight() { sendCanvas( 'highlight-term', { url: links[linked.slug] } ); canvasHost.scrollIntoView( { block: 'nearest' } ); }
						if ( variants.length && locale === '*' ) {
							var expand = button( '+' + variants.length, function () {
								picker.openTerm = picker.openTerm === slug ? '' : slug; paint();
								chips.querySelector( '[data-term-index="' + index + '"]' )?.focus( { preventScroll: true } );
							} );
							var index = chips.children.length;
							expand.setAttribute( 'data-term-index', String( index ) );
							expand.setAttribute( 'aria-label', 'Translations of ' + label ); expand.setAttribute( 'aria-expanded', String( picker.openTerm === slug ) ); wrap.append( expand );
							if ( picker.openTerm === slug ) {
								panel.hidden = false; panel.append( node( 'strong', label + ' · translations' ) );
								if ( ! active ) { panel.append( help( 'Select the term to include its translations.' ) ); }
								variants.forEach( function ( variant ) {
									var matching = selected.filter( function ( row ) { return primary( row.slug ) === slug; } );
									var enabled = matching.some( function ( row ) { return ! ( row.excluded_languages || [] ).includes( variant.language ); } );
									var item = check( variant.language + ' · ' + variant.label + ' (' + variant.count + ')', enabled, function ( include ) {
										update( rows.map( function ( row ) {
											if ( ! matching.includes( row ) ) { return row; }
											var copy = Object.assign( {}, row ), excluded = new Set( row.excluded_languages || [] );
											if ( include ) { excluded.delete( variant.language ); } else { excluded.add( variant.language ); }
											if ( excluded.size ) { copy.excluded_languages = Array.from( excluded ).sort(); } else { delete copy.excluded_languages; }
											return copy;
										} ) );
									} );
									item.querySelector( 'input' ).disabled = ! active; panel.append( item );
								} );
								if ( linked ) { panel.append( button( 'Show in preview', highlight ) ); }
							}
						} else if ( linked && active ) {
							var show = button( 'Preview', highlight ); show.setAttribute( 'aria-label', 'Show ' + label + ' in preview' ); wrap.append( show );
						}
						chips.append( wrap );
					} );
					more.hidden = ! picker.expanded && ! picker.more && matches.every( function ( term ) { return terms.has( term.slug ); } );
					more.textContent = picker.expanded ? 'Show fewer' : 'Show more'; more.setAttribute( 'aria-expanded', String( picker.expanded ) );
					extra.hidden = ! picker.expanded; next.hidden = ! picker.expanded || ! picker.more || !! picker.pending;
					retry.hidden = ! picker.error;
					status.textContent = picker.error || ( picker.pending ? 'Loading terms…' : ! matches.length ? ( picker.query ? 'No matching terms.' : 'No terms available.' ) : '' );
				}
				function load( append ) {
					var query = picker.query, offset = append ? picker.pages.length : 0;
					if ( ! append ) { picker.pages = []; picker.more = false; }
					picker.error = ''; picker.loaded = false; picker.retryAppend = append;
					var pending = ( dependencies.request || request )( '/term-search', { resource_id: state.resourceId, taxonomy: tax, search: query, offset: offset, paginate: true, group_translations: true, language: ( catalog.find( function ( entry ) { return ( entry.locale || '' ).toLowerCase().replace( /_/g, '-' ) === locale; } ) || {} ).code || '', selected: offset ? [] : selected.map( function ( row ) { return row.slug; } ) } );
					picker.pending = pending; paint();
					pending.then( function ( result ) {
						if ( picker.pending !== pending ) { return; }
						result.terms.concat( result.selected || [] ).forEach( function ( term ) {
							[ term ].concat( term.translations || [] ).forEach( function ( member ) { picker.families.set( member.slug, term ); } );
						} );
						picker.pages = picker.pages.concat( result.terms ); picker.more = result.more; picker.loaded = true;
					} ).catch( function ( error ) { if ( picker.pending === pending ) { picker.error = error.message; } } ).finally( function () {
						if ( picker.pending === pending ) { picker.pending = null;
							if ( picker.loaded && picker.more && ! picker.expanded && new Set( picker.pages.map( function ( term ) { return term.slug; } ) ).size <= 10 ) { load( true ); }
							else { picker.paint(); } }
					} );
				}
				var search = input( picker.query, function ( value ) {
					clearTimeout( picker.timer ); picker.pending = null; picker.query = value; picker.pages = []; picker.more = false;
					picker.timer = setTimeout( function () { load( false ); }, 180 );
				} );
				var more = button( '', function () {
					picker.expanded = ! picker.expanded;
					if ( ! picker.expanded && picker.query ) { clearTimeout( picker.timer ); picker.query = ''; search.value = ''; load( false ); } else { paint(); }
				} );
				var next = button( 'Load more terms', function () { load( true ); } ), retry = button( 'Retry', function () { load( picker.retryAppend ); } );
				extra.append( field( 'Filter ' + choices[tax], search ) );
				group.append( node( 'legend', choices[tax] ) );
				if ( selected.length && ! scoped.length ) { group.append( help( 'Inherited from default' ) ); }
				group.append( extra, chips, panel, more, next, status, retry ); section.append( group );
				picker.paint = paint;
				if ( ! picker.pending && ! picker.loaded && ! picker.error ) { load( false ); } else { paint(); }
			} );
			return section;
		}
        function supportsComposition( state ) {
            return state.mode === 'static' && postingSupport( state, controller.resource() ).supported === true;
        }
        function compositionControl( entry, path ) {
            var control = check( 'Allow new wording when needed', entry.copy_if_missing === true, function ( enabled ) {
                controller.edit( function () {
                    if ( enabled ) { entry.copy_if_missing = true; } else { delete entry.copy_if_missing; }
                }, false );
            }, 'NOVA uses wording from the article when it fits. If it doesn’t, NOVA can write text for this field using the article and your instructions.' );
            control.querySelector( 'input' ).setAttribute( 'data-nlr-view-key', 'compose:' + path );
            return control;
        }
		function seoFieldsEditor( state ) {
            var selected = state.recipe.seo_fields || {}, choices = state.design.seo_field_choices || {}, entries = Object.assign( {}, selected, choices );
            if ( ! Object.keys( entries ).length ) { return null; }
            var section = node( 'details', undefined, 'nlr-region-list' ); section.setAttribute( 'data-nlr-view-key', 'seo-metadata' );
            section.append( node( 'summary', 'SEO metadata' ), help( 'Detected SEO plugins. SEO title and meta description start selected for new layouts. Deselect any field NOVA should leave unchanged. Closing this section keeps your selections.' ) );
            Object.keys( entries ).forEach( function ( path ) {
                var entry = entries[path], active = !! choices[path];
                section.append( check( entry.label, !! selected[path], function ( enabled ) { controller.edit( function () {
                    var fields = Object.assign( {}, state.recipe.seo_fields || {} );
                    if ( enabled && active ) { fields[path] = copy( entry ); } else { delete fields[path]; }
                    if ( Object.keys( fields ).length ) { state.recipe.seo_fields = fields; } else { delete state.recipe.seo_fields; }
                } ); }, active ? ( entry.field === 'title' ? 'Source: NOVA SEO title (title)' : 'Source: NOVA meta description (meta_description)' ) : 'Plugin inactive. Restore it or deselect this field before saving.' ) );
                if ( selected[path] && state.mode !== 'article' ) { section.append( field( 'Optional SEO instructions: ' + entry.label, input( selected[path].instructions || '', function ( value ) { controller.edit( function () { state.recipe.seo_fields[path].instructions = value; }, false ); }, true ) ) ); if ( active && supportsComposition( state ) ) { section.append( compositionControl( selected[path], path ) ); } }
            } );
            return section;
        }
		function editorialFieldsEditor( state ) {
			var choices = state.design.posting_field_choices || {}, selected = state.recipe.posting_fields || {};
			var entries = Object.assign( {}, selected, choices ), designFields = state.design.presentation_choices && state.design.presentation_choices.inventory && state.design.presentation_choices.inventory.fields || {};
            Object.keys( entries ).forEach( function ( path ) {
                if ( selected[path] ) { return; }
                var entry = entries[path];
                var selectedAlias = Object.keys( selected ).some( function ( other ) { return other !== path && selected[other].key === entry.key; } );
                var haloAlias = entry.provider !== 'halo' && Object.values( choices ).some( function ( other ) { return other.provider === 'halo' && other.key === entry.key; } );
                if ( selectedAlias || haloAlias ) { delete entries[path]; }
            } );
			Object.keys( entries ).forEach( function ( path ) { var setting = designFields[ entries[path].name ]; if ( setting && setting.template_setting && ! selected[path] ) { delete entries[path]; } } );
			if ( state.mode === 'article' ) {
				Object.keys( entries ).forEach( function ( path ) { if ( ! articleFieldSources( entries[path] ).length && ! selected[path] ) { delete entries[path]; } } );
			}
			if ( state.customEnabled ) {
				( state.recipe.custom_fields.bindings || [] ).forEach( function ( binding ) {
					if ( binding.target.startsWith( '/document/' ) ) { delete entries[ '/@nova/custom-fields/acf/' + binding.target.slice( 10 ) ]; }
				} );
			}
			if ( ! Object.keys( entries ).length ) { return null; }
			var section = node( 'details', undefined, 'nlr-region-list' ); section.setAttribute( 'data-nlr-view-key', 'additional-content-fields' );
			section.append( node( 'summary', 'Additional content fields (optional)' ), help( 'Select a field only when NOVA should fill it with new article content. Its example value is not copied. Closing this section keeps your selections.' ) );
			Object.keys( entries ).forEach( function ( path ) {
				var entry = entries[ path ], label = entry.label || entry.name;
				var hint = ( entry.provider === 'halo' ? 'HALO · ' + entry.type : entry.provider === 'acf' ? 'ACF' : 'WordPress' ) + ' · ' + entry.name, designSetting = designFields[ entry.name ] && designFields[ entry.name ].template_setting;
				if ( ! choices[ path ] ) {
					hint = entry.name === 'footnotes' ? 'Previously selected footnotes metadata. Deselect it to remove it from this layout.' : 'Registration unavailable. Deselect this field or restore its registration before saving.';
				}
				section.append( check( label, !! selected[ path ], function ( enabled ) {
					controller.edit( function () {
						var fields = Object.assign( {}, state.recipe.posting_fields || {} );
						if ( enabled && choices[ path ] ) {
							fields[ path ] = copy( choices[ path ] );
							if ( state.mode === 'article' ) { setArticleSource( state, path, articleFieldSources( entry )[0].value ); }
							// A mapped editorial value takes precedence over the example's fixed value.
							var fixed = state.design.pendingPresentationKeys || storedPresentationKeys( state.design );
							if ( fixed.includes( entry.name ) ) { setPresentationKeys( state.design, fixed.filter( function ( key ) { return key !== entry.name; } ) ); }
						}
						else { delete fields[ path ]; if ( state.mode === 'article' ) { setArticleSource( state, path, '' ); } }
						if ( Object.keys( fields ).length ) { state.recipe.posting_fields = fields; } else { delete state.recipe.posting_fields; }
					} );
				}, hint ) );
				var previewField = ( state.design.preview_fields || [] ).find( function ( item ) { return item.target === path; } );
				if ( entry.provider === 'halo' && previewField ) {
					var locateButton = button( 'Locate ' + label + ' in preview', function () {
						var context = state.design.visual_preview;
						var url = new URL( context.url );
						if ( previewField.locator.probe_text && url.searchParams.get( 'nova_halo_field' ) !== entry.name ) {
							url.searchParams.set( 'nova_halo_field', entry.name );
							context.url = url.href;
							render();
						}
						canvasSelection = path;
						sendCanvas( 'select', { field_id: previewField.field_id, scroll: true } );
						canvasHost.scrollIntoView( { block: 'nearest' } );
					}, false, state.busy );
					locateButton.setAttribute( 'data-nlr-view-key', 'halo-locate:' + path );
					section.append( locateButton );
					var previewUrl = new URL( state.design.visual_preview.url, win.location.origin );
					if ( previewUrl.searchParams.get( 'nova_halo_field' ) === entry.name ) {
						section.append( button( 'Restore example values', function () {
							previewUrl.searchParams.delete( 'nova_halo_field' );
							state.design.visual_preview.url = previewUrl.href;
							render();
						}, false, state.busy ) );
					}
				}
				if ( selected[ path ] ) {
					if ( state.mode === 'article' ) {
						section.append( field( 'NOVA content for ' + label, select( articleFieldSources( entry ), ( state.recipe.article.sources || {} )[path] || '', function ( value ) { controller.edit( function () { setArticleSource( state, path, value ); } ); } ) ), check( 'Require a value for ' + label, !! selected[path].required, function ( value ) { controller.edit( function () { state.recipe.posting_fields[path].required = value; } ); } ) );
					}
					if ( designSetting ) {
						section.append( help( 'This saved mapping fills a design setting with article content. Keep it as configured, or explicitly copy the example’s design setting instead.' ), button( 'Copy example setting: ' + label, function () { controller.edit( function () { delete state.recipe.posting_fields[path]; if ( ! Object.keys( state.recipe.posting_fields ).length ) { delete state.recipe.posting_fields; } var fixed = state.design.pendingPresentationKeys || storedPresentationKeys( state.design ); setPresentationKeys( state.design, Array.from( new Set( fixed.concat( [ entry.name ] ) ) ) ); } ); } ) );
					}
                    if ( entry.provider === 'halo' ) {
                        var sample = state.content.halo && state.content.halo[entry.name];
                        section.append( help( entry.schema.description || '' ) );
                        if ( entry.type === 'boolean' ) {
                            section.append( check( 'Preview value for ' + label, sample === true, function ( value ) {
                                controller.edit( function () { state.content.halo = state.content.halo || {}; state.content.halo[entry.name] = value; }, false );
                            } ) );
                        } else {
                            var sampleText = sample === undefined ? '' : typeof sample === 'string' ? sample : JSON.stringify( sample, null, 2 );
                            section.append( field( 'Preview value for ' + label, input( sampleText, function ( value ) {
                                controller.edit( function () {
                                    state.content.halo = state.content.halo || {};
                                    if ( value === '' ) { delete state.content.halo[entry.name]; return; }
                                    var parsed = value;
                                    if ( entry.type !== 'string' ) { try { parsed = JSON.parse( value ); } catch ( error ) { /* Preserve invalid input for preview validation. */ } }
                                    state.content.halo[entry.name] = parsed;
                                }, false );
                            }, true ), entry.type === 'array' ? 'Enter a JSON list using the registered field schema. This value is used by the structure preview and test draft.' : 'Used by the structure preview and test draft. An empty input omits the field.' ) );
                        }
                    }
					if ( state.mode === 'article' ) { return; }
					var guidance = node( 'details' ); guidance.setAttribute( 'data-nlr-view-key', 'custom-guidance:' + path ); guidance.append( node( 'summary', 'Optional instructions for ' + label ) );
					guidance.append( field( 'Instructions for ' + label, input( selected[ path ].instructions, function ( value ) {
						controller.edit( function () { state.recipe.posting_fields[ path ].instructions = value; }, false );
					}, true ) ), check( 'Require a value for ' + label, !! selected[ path ].required, function ( required ) {
						controller.edit( function () { state.recipe.posting_fields[ path ].required = required; } );
					} ) ); if ( choices[path] && supportsComposition( state ) && ( entry.provider === 'halo' ? entry.type === 'string' && !entry.name.includes( 'rich_text' ) && entry.name !== 'seo_canonical_url' : [ 'string', 'text', 'textarea' ].includes( entry.type ) ) ) {
                        guidance.append( compositionControl( selected[path], path ) );
                    }
                    section.append( guidance );
				}
			} );
            if ( Object.values( selected ).some( function ( entry ) { return entry.provider === 'halo'; } ) ) {
                section.append( button( 'Preview HALO values', function () { controller.previewHalo(); }, false, state.busy ) );
                var draftButton = button( 'Create HALO preview draft', function () { controller.createHaloDraft( win.crypto.randomUUID() ); }, false, state.busy || ! state.id || controller.dirty() );
                draftButton.setAttribute( 'data-nlr-view-key', 'action:halo-draft' ); section.append( draftButton );
                section.append( help( 'Save the mapping before creating a draft. The draft renders these sample values through the active theme.' ) );
                if ( state.haloPreview ) { var preview = node( 'iframe' ); preview.title = 'HALO sample values'; preview.setAttribute( 'data-halo-preview', '' ); preview.setAttribute( 'sandbox', '' ); preview.style.width = '100%'; preview.style.height = '480px'; preview.srcdoc = state.haloPreview; section.append( preview ); }
            }
			return section;
		}

        function articleFieldSources( entry ) {
            if ( [ 'array', 'boolean', 'integer' ].includes( entry.type ) ) { return []; }
            if ( entry.type === 'url' ) { return [ { value: 'url', label: 'Page URL' }, { value: 'image_url', label: 'Primary image URL' } ]; }
            if ( entry.type === 'wysiwyg' || entry.provider === 'halo' && /rich_text$/.test( entry.name ) ) {
                return [ { value: 'content', label: 'Complete article' }, { value: 'top_content', label: 'Top content' }, { value: 'bottom_content', label: 'Bottom content' } ];
            }
            return [ { value: 'meta_description', label: 'Meta description' }, { value: 'h1', label: 'Article title' }, { value: 'title', label: 'SEO title' }, { value: 'image_alt', label: 'Image description' }, { value: 'url', label: 'Page URL' }, { value: 'language', label: 'Language' } ];
        }
        function setArticleSource( state, path, source ) {
            var sources = Object.assign( {}, state.recipe.article.sources || {} );
            if ( source ) { sources[path] = source; } else { delete sources[path]; }
            if ( Object.keys( sources ).length ) { state.recipe.article.sources = sources; } else { delete state.recipe.article.sources; }
        }
        function articlePostFieldsEditor( state ) {
            var section = node( 'details', undefined, 'nlr-region-list' );
            section.setAttribute( 'data-nlr-view-key', 'article-post-details' );
            section.append( node( 'summary', 'Title, featured image and excerpt' ), help( 'The article title becomes the WordPress title. Images inside the article become Image blocks. Select a featured image or excerpt below to fill those separate WordPress fields.' ) );
            ( state.design.fields || [] ).filter( function ( entry ) { return [ '/native_post/featured_image', '/native_post/excerpt' ].includes( entry.target ); } ).forEach( function ( entry ) {
                var selected = ( state.recipe.bindings || [] ).some( function ( item ) { return item.target === entry.target; } );
                var image = entry.target === '/native_post/featured_image';
                section.append( check( entry.label, selected, function ( enabled ) { controller.edit( function () {
                    if ( enabled ) {
                        var binding = assignRole( state.recipe, entry, image ? 'image_url' : 'meta_description', 'main:fixed' );
                        binding.required = false;
                        binding.source = image ? '/image/url' : '/description';
                    } else { state.recipe.bindings = state.recipe.bindings.filter( function ( item ) { return item.target !== entry.target; } ); }
                } ); }, image ? 'NOVA primary image → WordPress featured image' : 'NOVA meta description → WordPress excerpt' ) );
            } );
            return section;
        }

        // WordPress core block icons keep the mapping recognizable from the block inserter.
        function articleBlockIcon( kind ) {
            var paths = {
                paragraph: "m9.99609 14v-.2251l.00391.0001v6.225h1.5v-14.5h2.5v14.5h1.5v-14.5h3v-1.5h-8.50391c-2.76142 0-5 2.23858-5 5 0 2.7614 2.23858 5 5 5z",
                heading: "M9 11.1H5v-4H3v10h2v-4h4v4h2v-10H9v4zm8 4c.5-.4.6-.6 1.1-1.1.4-.4.8-.8 1.2-1.3.3-.4.6-.8.9-1.3.2-.4.3-.8.3-1.3 0-.4-.1-.9-.3-1.3-.2-.4-.4-.7-.8-1-.3-.3-.7-.5-1.2-.6-.5-.2-1-.2-1.5-.2-.4 0-.7 0-1.1.1-.3.1-.7.2-1 .3-.3.1-.6.3-.9.5-.3.2-.6.4-.8.7l1.2 1.2c.3-.3.6-.5 1-.7.4-.2.7-.3 1.2-.3s.9.1 1.3.4c.3.3.5.7.5 1.1 0 .4-.1.8-.4 1.1-.3.5-.6.9-1 1.2-.4.4-1 .9-1.6 1.4-.6.5-1.4 1.1-2.2 1.6v1.5h8v-2H17z",
                list: "M11.1 15.8H20v-1.5h-8.9v1.5zm0-8.6v1.5H20V7.2h-8.9zM6 13c-1.1 0-2 .9-2 2s.9 2 2 2 2-.9 2-2-.9-2-2-2zm0-7c-1.1 0-2 .9-2 2s.9 2 2 2 2-.9 2-2-.9-2-2-2z",
                table: "M19 3H5c-1.1 0-2 .9-2 2v14c0 1.1.9 2 2 2h14c1.1 0 2-.9 2-2V5c0-1.1-.9-2-2-2Zm.5 2v6.2h-6.8V4.4h6.2c.3 0 .5.2.5.5ZM5 4.5h6.2v6.8H4.4V5.1c0-.3.2-.5.5-.5ZM4.5 19v-6.2h6.8v6.8H5.1c-.3 0-.5-.2-.5-.5Zm14.5.5h-6.2v-6.8h6.8v6.2c0 .3-.2.5-.5.5Z",
                quote: "M13 6v6h5.2v4c0 .8-.2 1.4-.5 1.7-.6.6-1.6.6-2.5.5h-.3v1.5h.5c1 0 2.3-.1 3.3-1 .6-.6 1-1.6 1-2.8V6H13zm-9 6h5.2v4c0 .8-.2 1.4-.5 1.7-.6.6-1.6.6-2.5.5h-.3v1.5h.5c1 0 2.3-.1 3.3-1 .6-.6 1-1.6 1-2.8V6H4v6z",
                image: "M19 3H5c-1.1 0-2 .9-2 2v14c0 1.1.9 2 2 2h14c1.1 0 2-.9 2-2V5c0-1.1-.9-2-2-2zM5 4.5h14c.3 0 .5.2.5.5v8.4l-3-2.9c-.3-.3-.8-.3-1 0L11.9 14 9 12c-.3-.2-.6-.2-.8 0l-3.6 2.6V5c-.1-.3.1-.5.4-.5zm14 15H5c-.3 0-.5-.2-.5-.5v-2.4l4.1-3 3 1.9c.3.2.7.2.9-.1L16 12l3.5 3.4V19c0 .3-.2.5-.5.5z",
                separator: "M4.5 12.5v4H3V7h1.5v3.987h15V7H21v9.5h-1.5v-4h-15Z"
            };
            var svg = doc.createElementNS( 'http://www.w3.org/2000/svg', 'svg' );
            svg.setAttribute( 'viewBox', '0 0 24 24' ); svg.setAttribute( 'width', '24' ); svg.setAttribute( 'height', '24' );
            svg.setAttribute( 'aria-hidden', 'true' ); svg.setAttribute( 'focusable', 'false' );
            var path = doc.createElementNS( 'http://www.w3.org/2000/svg', 'path' );
            path.setAttribute( 'd', paths[kind] ); svg.append( path ); return svg;
        }

        function articleEditor( state ) {
            var section = node( 'section', undefined, 'nlr-article-rules' ), article = state.recipe.article;
            section.append( node( 'h3', 'How NOVA content becomes blocks' ), help( 'Each element in the article becomes the Gutenberg block shown below. Open a row to adjust its settings.' ) );
            section.append( check( 'The theme displays the page title', article.theme_displays_title === true, function ( enabled ) {
                controller.edit( function () { article.theme_displays_title = enabled; } );
            }, 'Remove an opening H1 when it repeats the page title. Other headings keep their configured levels. A different opening H1 is kept and flagged for review.' ) );
            var labels = node( 'div', undefined, 'nlr-transform-labels' );
            labels.append( node( 'span', 'From NOVA' ), node( 'span', '' ), node( 'span', 'On your page · Gutenberg' ) ); section.append( labels );
            [
                [ 'paragraph', '<p>', 'Paragraph', 'Paragraph' ],
                [ 'heading', '<h1>–<h6>', 'Heading', 'Heading' ],
                [ 'list', '<ul> / <ol>', 'Bulleted or numbered list', 'List' ],
                [ 'table', '<table>', 'Table', 'Table' ],
                [ 'quote', '<blockquote>', 'Quote', 'Quote' ],
                [ 'image', '<img>', 'Image', 'Image' ],
                [ 'separator', '<hr>', 'Divider line', 'Separator' ]
            ].forEach( function ( item ) {
                var row = node( 'details', undefined, 'nlr-transform' ); row.setAttribute( 'data-nlr-view-key', 'article-rule:' + item[0] );
                var summary = node( 'summary', undefined, 'nlr-transform-summary' ), source = node( 'span', undefined, 'nlr-transform-source' );
                source.append( node( 'code', item[1] ), node( 'span', item[2] ) );
                var arrow = node( 'span', '→', 'nlr-transform-arrow' ); arrow.setAttribute( 'role', 'img' ); arrow.setAttribute( 'aria-label', 'becomes' );
                var destination = node( 'span', undefined, 'nlr-transform-destination' ), icon = node( 'span', undefined, 'nlr-block-icon' );
                icon.append( articleBlockIcon( item[0] ) ); destination.append( icon, node( 'strong', item[3] ) );
                var settingsLabel = node( 'span', 'Settings', 'nlr-transform-toggle' );
                summary.append( source, arrow, destination, settingsLabel ); row.append( summary );
                var settings = node( 'div', undefined, 'nlr-transform-settings' );
                var classes = input( article.rules[item[0]].class_name, function ( value ) { controller.edit( function () { article.rules[item[0]].class_name = value; }, false ); } );
                classes.maxLength = 300; classes.pattern = '(?:[a-zA-Z_][a-zA-Z0-9_-]*(?: +[a-zA-Z_][a-zA-Z0-9_-]*)*)?';
                var advanced = node( 'details', undefined, 'nlr-transform-advanced' ); advanced.setAttribute( 'data-nlr-view-key', 'article-style:' + item[0] );
                advanced.append( node( 'summary', 'Advanced styling' ), field( item[3] + ' CSS classes', classes, 'Optional classes from your theme.' ) );
                if ( item[0] === 'heading' ) { settings.append( field( 'Heading levels', select( [ { value: 'preserve', label: 'Keep source heading levels' } ].concat( [ 1, 2, 3, 4, 5, 6 ].map( function ( level ) { return { value: String( level ), label: 'Use H' + level + ' for every heading' }; } ) ), String( article.rules.heading.level ), function ( value ) { controller.edit( function () { article.rules.heading.level = value === 'preserve' ? value : Number( value ); } ); } ) ) ); }
                if ( item[0] === 'table' ) { settings.append( field( 'Table style', select( [ { value: 'default', label: 'Default' }, { value: 'stripes', label: 'Stripes' } ], article.rules.table.style, function ( value ) { controller.edit( function () { article.rules.table.style = value; } ); } ) ), check( 'Use equal-width table columns', article.rules.table.fixed_layout, function ( value ) { controller.edit( function () { article.rules.table.fixed_layout = value; } ); } ) ); }
                if ( ! [ 'heading', 'table' ].includes( item[0] ) ) { settings.append( help( 'Uses your theme’s ' + item[3].toLowerCase() + ' block styling.' ) ); }
                settings.append( advanced ); row.append( settings ); section.append( row );
            } );
            section.append( field( 'Other content', select( [ { value: 'html', label: 'Keep in a Custom HTML block' }, { value: 'reject', label: 'Require review before publishing' } ], article.rules.fallback, function ( value ) { controller.edit( function () { article.rules.fallback = value; } ); } ), 'Keep other layouts together in a Custom HTML block, or pause publishing so you can review them.' ) );
            var samples = node( 'details' ); samples.setAttribute( 'data-nlr-view-key', 'article-preview-inputs' );
            samples.append( node( 'summary', 'Try an example article' ), field( 'NOVA page title', input( state.content.title || '', function ( value ) { controller.edit( function () { state.content.title = value; }, false ); } ) ), field( 'NOVA article HTML', input( state.content.body || '', function ( value ) { controller.edit( function () { state.content.body = value; }, false ); }, true ) ), button( 'Preview with site styling', function () { controller.previewArticle(); }, false, state.busy ) );
            samples.append( help( 'Uses the active theme’s content styles. Create a review draft to check the complete page layout.' ) );
            if ( state.articlePreview ) { var frame = node( 'iframe' ); frame.title = 'Site-styled Gutenberg article preview'; frame.setAttribute( 'sandbox', 'allow-same-origin' ); frame.srcdoc = state.articlePreview; frame.style.width = '100%'; frame.style.height = '480px'; samples.append( frame ); }
            section.append( samples );
            if ( state.id && ! controller.dirty() ) { section.append( button( 'Create review draft', function () { controller.createHaloDraft( win.crypto && typeof win.crypto.randomUUID === 'function' ? win.crypto.randomUUID() : '' ); }, false, state.busy ) ); }
            return section;
        }
		function presentationEditor() {
			var state = controller.state, blueprint = state.recipe.blueprint || {}, selected = new Set( state.design.pendingPresentationKeys || storedPresentationKeys( state.design ) ), ticket = state.design.presentation_choices, choices = ticket && ticket.inventory && ticket.inventory.fields || {}, wrap = node( 'details', undefined, 'nlr-presentation' );
			wrap.append( node( 'summary', 'Design settings copied from your example' ) );
			if ( blueprint.document_settings ) { var registered = Object.keys( blueprint.document_settings ).filter( function ( key ) { return key !== '__retained__' && key !== '__globals__'; } ), retained = Object.keys( blueprint.document_settings.__retained__ || {} ).filter( function ( key ) { return key !== '__globals__'; } ); wrap.append( help( 'The WordPress template and ' + registered.length + ' registered Elementor page settings are stored with this design, including supported theme controls.' ) ); if ( retained.length ) { wrap.append( help( retained.length + ' additional stored Elementor settings are retained as fixed values, including settings left by previous themes or plugins.' ) ); } }
			else { wrap.append( help( 'This older template has no captured builder page settings. Capture the example again to include them.' ) ); }
			wrap.append( node( 'h4', 'Additional fixed page settings' ), help( 'These settings keep the example’s appearance, such as width, sidebar and background. No AI instructions are needed. New layouts select recognized design settings by default; closing this section keeps your selections.' ) );
			if ( state.design.presentation_notice ) { wrap.append( help( state.design.presentation_notice ) ); }
			var keys = Object.keys( choices ), controls = new Map(), other = node( 'details' );
			other.append( node( 'summary', 'Other registered page metadata' ), help( 'Select a field here only if every page using this layout should keep its captured value.' ) );
			if ( ! keys.length ) { wrap.append( help( selected.size ? 'Saved settings: ' + Array.from( selected ).join( ', ' ) + '. Capture the example again to change this selection.' : 'No additional registered page settings are available. Settings outside the builder must have a field definition before this template can retain them.' ) ); }
			function setKey( key, enabled ) { if ( enabled ) { selected.add( key ); } else { selected.delete( key ); } }
			function selectGroup( enabled ) {
				controls.forEach( function ( box, key ) { if ( choices[ key ].template_setting && ! box.disabled ) { box.checked = enabled; setKey( key, enabled ); } } );
				controller.selectPresentation( Array.from( selected ) );
			}
			if ( keys.some( function ( key ) { return choices[ key ].template_setting; } ) ) {
				var actions = node( 'div', undefined, 'nlr-actions' );
				actions.append( button( 'Select all', function () { selectGroup( true ); }, false, state.busy ), button( 'Deselect all', function () { selectGroup( false ); }, false, state.busy ) ); wrap.append( actions );
			}
			var mappedNames = Object.values( state.recipe.posting_fields || {} ).map( function ( field ) { return field.name; } );
			keys.forEach( function ( key ) {
				var item = choices[ key ], value = item.present ? JSON.stringify( item.value ) : 'No page override — use the site default';
				var mapped = mappedNames.includes( key ), hint = mapped ? 'Mapped as an editorial custom field.' : key + ' · ' + String( value ).slice( 0, 180 );
				var control = check( item.label || key, selected.has( key ), function ( enabled ) {
					setKey( key, enabled ); controller.selectPresentation( Array.from( selected ) );
				}, hint );
				var box = control.querySelector( 'input' ); box.disabled = state.busy || mapped; controls.set( key, box );
				( item.template_setting ? wrap : other ).append( control );
			} );
			if ( other.children.length > 2 ) { wrap.append( other ); }
			return wrap;
		}
		function feedbackNotice( state ) {
			var notice = node( 'div', state.feedback, 'nlr-feedback' + ( state.error ? ' error' : '' ) );
			notice.setAttribute( 'role', state.error ? 'alert' : 'status' ); return notice;
		}
		function appendSaveControls( panel, state ) {
			var destination = controller.resource(), supported = postingSupport( state, destination ).supported === true, saved = state.id && ! controller.dirty();
			var section = node( 'section', undefined, 'nlr-review' );
			section.append(
				node( 'h3', 'Save this layout' ),
				field( 'Template name', input( state.label, function ( value ) { controller.edit( function () { state.label = value; }, false ); } ) ),
				help( state.mode === 'article' ? 'Dynamic template · Gutenberg element rules' : modeLabel( state.mode ) + ' · ' + ( state.recipe.bindings || [] ).length + ' fixed fields · ' + ( state.recipe.regions || [] ).length + ' content regions' )
			);
			if ( hasPageType( state.resourceId ) ) { section.append( help( 'NOVA content types: ' + selectedTypeLabel( state ) + '. Destination: ' + destination.label + '. WordPress uses the registered permalink base to distinguish destinations for the same NOVA page type.' ) ); }
			if ( state.customEnabled ) { section.append( help( 'Declared custom fields are included.' ) ); }
			if ( state.recipe.posting_fields ) { section.append( help( Object.keys( state.recipe.posting_fields ).length + ' editorial custom fields selected for delivery.' ) ); }
			section.append( help( supported ? 'Saving synchronizes the layout when the posting connection is enabled. A confirmed default is used for future deliveries.' : 'This layout is saved locally. ' + ( postingSupport( state, destination ).reason || '' ) ) );
			if ( supported && state.resourceId.startsWith( 'post_type:' ) ) { section.append( help( 'Deliveries use the selected WordPress destination to create an item or update an existing item at its exact URL.' ) ); }
			var save = button( supported ? 'Save & sync layout' : 'Save layout', function () { controller.save(); }, true, state.busy || ! state.label.trim() );
			save.setAttribute( 'data-nlr-view-key', 'action:save-default' );
			section.append( save );
			if ( state.id && supported ) {
				var sync = button( 'Sync saved revision', function () { controller.syncSaved(); }, false, state.busy || ! saved );
				sync.setAttribute( 'data-nlr-view-key', 'action:sync' );
				section.append( sync );
				var replacement = defaultReplacement( state );
				if ( replacement ) {
					var replace = button( 'Use this template as ' + pageTypeLabel( replacement.page_type ) + ' default', function () { controller.syncSaved( true ); }, false, state.busy || ! saved );
					replace.setAttribute( 'data-nlr-view-key', 'action:replace-default' );
					section.append( help( 'Another template currently handles ' + pageTypeLabel( replacement.page_type ) + ' content. Choosing this saved template changes future deliveries. Existing templates and delivery payloads are retained.' ), replace );
				}
			}
			if ( state.feedback && state.feedbackAtSave ) { section.append( feedbackNotice( state ) ); }
			panel.append( section );
		}
		function render() {
			var state = controller.state, position = beginView( state ); chromeHost.replaceChildren(); panelHost.replaceChildren(); updateCanvas( state ); var header = node( 'div', undefined, 'nlr-header' ), heading = node( 'div' ); heading.append( node( 'h2', 'Create a content template' ), help( 'A creation default describes new content for this destination. Existing content is read from its own live structure. Nothing publishes from this setup.' ) ); header.append( heading, node( 'span', state.id && ! controller.dirty() ? savedLabel( state ) : state.recipe ? 'Unsaved changes' : 'New template', 'nlr-state' + ( state.id && ! controller.dirty() ? ' saved' : '' ) ) ); chromeHost.append( header ); if ( state.reviewDraft ) { chromeHost.append( reviewDraftPanel( state.reviewDraft ) ); } var retained = retainedOperations.read(); if ( retained ) { chromeHost.append( button( 'Recover previous review draft', function () { controller.recoverDraft( retained.operation_id ); }, false, state.busy ) ); } var steps = node( 'ol', undefined, 'nlr-stepper' ); STEPS.forEach( function ( text, index ) { var item = node( 'li' ), control = button( ( index + 1 ) + '. ' + text, function () { controller.go( index + 1 ); }, false, state.busy || ! controller.canStep( index + 1 ) ); if ( state.step === index + 1 ) { control.setAttribute( 'aria-current', 'step' ); } item.append( control ); steps.append( item ); } ); chromeHost.append( steps ); if ( state.feedback && ( ! state.feedbackAtSave || state.step !== 3 ) ) { chromeHost.append( feedbackNotice( state ) ); } if ( ! state.catalog ) { chromeHost.append( node( 'p', state.busy ? 'Loading available destinations and builders…' : 'Template choices are unavailable.' ) ); finishView( position, state ); return; }
			var panel = node( 'div', undefined, 'nlr-panel' ); panelHost.append( panel );
			if ( state.step === 1 ) { panel.append( node( 'h3', 'What should this template create?' ), field( 'Content destination', select( state.catalog.resources.filter( manualResource ).map( function ( item ) { return { value: item.id, label: item.label }; } ), state.resourceId, function ( value ) { controller.selectResource( value ); } ), 'Choose the WordPress destination for this layout.' ) ); if ( hasPageType( state.resourceId ) ) { var typesPanel = node( 'fieldset', undefined, 'nlr-content-types' ); typesPanel.append( node( 'legend', 'NOVA content types' ), help( 'Use this same layout for every selected content type. Category content can also create normal WordPress pages.' ) ); ( isProductTaxonomy( state.resourceId ) ? [ 'category' ] : [ 'service', 'informative', 'category' ] ).forEach( function ( type ) { var choice = check( pageTypeLabel( type ), selectedPageTypes( state ).includes( type ), function ( enabled ) { controller.togglePageType( type, enabled ); } ); choice.querySelector( 'input' ).disabled = state.busy || isProductTaxonomy( state.resourceId ); typesPanel.append( choice ); } ); panel.append( typesPanel ); var suggested = suggestedDestination( state.postingPageType, state.catalog.resources ); if ( selectedPageTypes( state ).length === 1 && ! state.id && ! state.design && suggested && suggested.id !== state.resourceId ) { panel.append( button( 'Use suggested destination: ' + suggested.label, function () { var type = state.postingPageType; controller.selectResource( suggested.id ); controller.selectPageType( type ); }, false, state.busy ) ); } var support = postingSupport( state, controller.resource() ); if ( support.supported !== true ) { panel.append( help( 'This layout is saved locally. ' + ( support.reason || 'Its publishing adapter is unavailable.' ) ) ); } } var modes = node( 'div', undefined, 'nlr-choice-grid' ); MODES.forEach( function ( mode ) {
                    var unavailable = mode.id === 'dynamic' && ! builderChoices( state.catalog.builders, controller.resource(), 'article' ).some( function ( item ) { return item.available !== false; } );
                    var choice = button( '', function () { controller.selectMode( mode.id ); }, false, state.busy || unavailable );
                    choice.className = 'nlr-choice' + ( displayMode( state.mode ) === mode.id ? ' selected' : '' );
                    choice.setAttribute( 'aria-pressed', String( displayMode( state.mode ) === mode.id ) );
                    choice.append( node( 'strong', mode.label ), node( 'span', mode.description ) );
                    if ( unavailable ) { choice.append( node( 'span', 'Available for WordPress post destinations with Gutenberg.' ) ); }
                    modes.append( choice );
                } ); panel.append( modes ); var configurableResources = new Set( state.catalog.resources.filter( manualResource ).map( function ( item ) { return item.id; } ) ), clientProfiles = ( state.catalog.profiles || [] ).filter( function ( item ) { return configurableResources.has( item.resource_id ); } ); if ( clientProfiles.length ) { var saved = node( 'details' ); saved.append( node( 'summary', 'Edit a saved template' ) ); saved.append( select( [ { value: '', label: 'Choose a saved template' } ].concat( clientProfiles.map( function ( item ) { return { value: item.id, label: item.label || item.id }; } ) ), '', function ( value ) { if ( value ) { var url = new URL( win.location.href ); url.searchParams.set( 'recipe_id', value ); win.location.href = url.href; } } ) ); panel.append( saved ); } }
			if ( state.step === 2 && state.mode === 'article' ) { panel.append( node( 'h3', 'Create the article region' ), help( 'Each delivery supplies the article. Element rules control its native Gutenberg blocks. The active theme supplies the page layout.' ), button( 'Use Gutenberg element rules', function () { controller.capture( 0 ); }, true, state.busy ) ); }
			if ( state.step === 2 && state.mode !== 'article' ) {
				var resource = controller.resource(), targets = resource && resource.targets || [], capture = node( 'section', undefined, 'nlr-reference-choice' ), captureButton, freshButton;
				if ( referenceResource !== state.resourceId ) {
					referenceResource = state.resourceId; referenceId = 0; referenceSearch = ''; referenceBuilder = 'auto';
					var source = state.design && state.design.source_reference;
					var current = source && source.resource_id === state.resourceId && targets.find( function ( item ) { return Number( item.reference_id || item.id ) === source.reference_id; } );
					if ( current ) { referenceId = source.reference_id; referenceSearch = current.title || current.label || 'Item ' + referenceId; }
				}
				panel.append( node( 'h3', 'Choose an existing page as your example' ), help( 'Use a real item from this destination to capture its full native layout and responsive settings. Saving retains that layout and styling. Future deliveries do not read or copy the example page, so changing or deleting it does not affect the saved revision.' ) );
				function updateCaptureButton() { var disabled = state.busy || ! referenceId; if ( captureButton ) { captureButton.disabled = disabled; } if ( freshButton ) { freshButton.disabled = disabled; } }
				var idInput = input( referenceSearch ? '' : referenceId, function ( value ) {
					var id = Number( value ); referenceId = /^[1-9][0-9]*$/.test( value ) && Number.isSafeInteger( id ) ? id : 0;
					referenceSearch = ''; referencePicker.value = ''; closeOptions(); updateCaptureButton();
				} ); idInput.type = 'number'; idInput.min = '1'; idInput.disabled = state.busy;
				var referencePicker = input( referenceSearch, function ( value ) {
					referenceSearch = value; referenceId = 0; idInput.value = ''; updateCaptureButton(); showOptions();
				} );
				referencePicker.setAttribute( 'role', 'combobox' ); referencePicker.setAttribute( 'aria-autocomplete', 'list' );
				referencePicker.setAttribute( 'autocomplete', 'off' ); referencePicker.placeholder = 'Choose or search for an item'; referencePicker.disabled = state.busy;
				var picker = field( 'Reference item', referencePicker ); picker.classList.add( 'nlr-reference-picker' );
				var list = node( 'ul', undefined, 'nlr-reference-options' ), matches = [], active = -1;
				list.id = referencePicker.id + '-options'; list.setAttribute( 'role', 'listbox' ); list.setAttribute( 'aria-label', 'Reference items' );
				referencePicker.setAttribute( 'aria-controls', list.id ); picker.append( list ); capture.append( picker );
				function closeOptions() {
					active = -1; list.hidden = true; referencePicker.setAttribute( 'aria-expanded', 'false' ); referencePicker.removeAttribute( 'aria-activedescendant' );
				}
				function chooseOption( index ) {
					var choice = matches[index]; if ( ! choice ) { return; }
					referenceId = choice.id; referenceSearch = choice.title; referencePicker.value = choice.title;
					idInput.value = ''; closeOptions(); updateCaptureButton();
				}
				function highlight( index ) {
					if ( ! matches.length ) { return; }
					if ( active >= 0 ) { list.children[active].setAttribute( 'aria-selected', 'false' ); }
					active = Math.max( 0, Math.min( matches.length - 1, index ) ); var option = list.children[active];
					option.setAttribute( 'aria-selected', 'true' ); referencePicker.setAttribute( 'aria-activedescendant', option.id );
					if ( option.scrollIntoView ) { option.scrollIntoView( { block: 'nearest' } ); }
				}
				function showOptions() {
					var query = referenceId ? '' : referencePicker.value.trim().toLocaleLowerCase();
					closeOptions(); list.replaceChildren(); matches = [];
					targets.forEach( function ( item ) {
						var id = Number( item.reference_id || item.id ), title = item.title || item.label || 'Item ' + id;
						if ( ! Number.isSafeInteger( id ) || id < 1 || ! ( title + ' ' + ( item.url || '' ) + ' ' + id ).toLocaleLowerCase().includes( query ) ) { return; }
						var index = matches.length, option = node( 'li', title + ' · #' + id );
						matches.push( { id: id, title: title } ); option.id = list.id + '-' + id; option.setAttribute( 'role', 'option' ); option.setAttribute( 'aria-selected', 'false' );
						option.addEventListener( 'mousedown', function ( event ) { event.preventDefault(); } );
						option.addEventListener( 'click', function () { chooseOption( index ); } ); list.append( option );
					} );
					if ( ! matches.length ) { var empty = node( 'li', 'No matching items' ); empty.setAttribute( 'role', 'option' ); empty.setAttribute( 'aria-disabled', 'true' ); list.append( empty ); }
					list.hidden = false; referencePicker.setAttribute( 'aria-expanded', 'true' );
				}
				function browse() { if ( list.hidden ) { showOptions(); } if ( referenceId && referencePicker.select ) { referencePicker.select(); } }
				referencePicker.addEventListener( 'focus', browse ); referencePicker.addEventListener( 'click', browse ); referencePicker.addEventListener( 'blur', closeOptions );
				referencePicker.addEventListener( 'keydown', function ( event ) {
					if ( event.isComposing ) { return; }
					if ( event.key === 'ArrowDown' || event.key === 'ArrowUp' ) {
						event.preventDefault(); if ( list.hidden ) { showOptions(); }
						highlight( event.key === 'ArrowDown' ? active + 1 : active < 0 ? matches.length - 1 : active - 1 );
					} else if ( event.key === 'Enter' && ! list.hidden ) {
						event.preventDefault();
						if ( active >= 0 ) { chooseOption( active ); }
						else if ( referencePicker.value.trim() && matches.length === 1 ) { chooseOption( 0 ); }
					}
					else if ( event.key === 'Escape' && ! list.hidden ) { event.preventDefault(); closeOptions(); }
				} );
				closeOptions();
				var lookup = node( 'details' ); lookup.append( node( 'summary', 'Use an item ID' ) ); lookup.append( field( 'Reference ID', idInput, 'Useful for items outside the listed references. The server verifies the exact native item.' ) ); captureButton = button( 'Use this existing page', function () { controller.capture( referenceId, referenceBuilder ); }, true, false ); updateCaptureButton(); var detection = node( 'details' ); detection.open = state.builderConflict.length > 1; detection.setAttribute( 'data-nlr-view-key', detection.open ? 'builder-detection-conflict' : 'builder-detection' ); detection.append( node( 'summary', 'Advanced: builder detection' ), field( 'Builder detection', select( [ { value: 'auto', label: 'Detect automatically' } ].concat( builderChoices( state.catalog.builders, resource, state.mode ).map( function ( item ) { return { value: item.id, label: item.label, disabled: item.capture === false || item.available === false }; } ) ), referenceBuilder, function ( value ) { referenceBuilder = value; } ), 'Choose an explicit provider only for an ambiguous example, or to map its declared custom fields. The server still verifies the provider and protects the page body.' ) ); capture.append( captureButton, lookup, detection ); panel.append( capture );
				if ( state.recipe || ( state.catalog.profiles || [] ).some( function ( profile ) { return profile.resource_id === state.resourceId; } ) ) {
					var freshCapture = node( 'details' ); freshCapture.append( node( 'summary', 'Capture a fresh layout' ), help( 'Read the selected example again after its design changes. This starts with empty field mappings. Saved revisions remain available.' ) );
					freshButton = button( 'Capture fresh from selected example', function () { controller.capture( referenceId, referenceBuilder, true ); } );
					updateCaptureButton(); freshCapture.append( freshButton ); capture.append( freshCapture );
				}
				var starter = node( 'details', undefined, 'nlr-starter-choice' ); starter.append( node( 'summary', 'Start without an existing page' ), help( 'Use a native starter when this destination has no suitable example. It has no reference-page canvas.' ), field( 'Builder for a new starter', select( builderChoices( state.catalog.builders, resource, state.mode ).map( function ( item ) { return { value: item.id, label: item.label + ( item.available === false ? ' — unavailable on this site' : '' ) }; } ), state.builder, function ( value ) { controller.selectBuilder( value ); } ) ) ); var builder = state.catalog.builders.find( function ( item ) { return item.id === state.builder; } ); if ( builder && builder.reason ) { warnings( [ builder.reason ], starter ); } starter.append( button( 'Use native starter', function () { controller.capture( 0 ); }, false, state.busy || ! builder || builder.source_free === false || builder.starter === false ) ); panel.append( starter );
			}
			if ( state.step === 3 && state.builder === 'elementor' ) { panel.append( presentationEditor() ); }
			if ( state.step === 3 && state.mode === 'static' && state.resourceId.startsWith( 'post_type:' ) ) {
				var editorialFields = editorialFieldsEditor( state );
				if ( editorialFields ) { panel.append( editorialFields ); }
				if ( state.builder === 'acf' ) { panel.append( help( 'Map the content inside the captured ACF components. Their order, unselected fields and design settings stay in the saved layout. Your theme controls how these fields render.' ) ); }

			}
			if ( state.step === 3 && [ 'flatsome', 'elementor' ].includes( state.builder ) && ( state.design.reusable_blocks || [] ).length ) { panel.append( reusableBlocksEditor() ); }
			if ( state.step === 3 && state.builder === 'beaver' && ( ( state.design.locale_preservation || {} ).shared_templates || [] ).length ) { panel.append( sharedBeaverEditor() ); }
			if ( state.step === 3 && state.mode !== 'article' ) {
				var source = state.design.source_reference;
				if ( ! source ) {
					var noSource = node( 'div', undefined, 'nlr-source-notice' );
					noSource.append( node( 'strong', state.id ? 'This saved template has no recorded reference page.' : 'Native starter · ' + state.builder ), help( 'To use an example page, select one in step 2.' ) );
					panel.append( noSource );
				} else if ( ! visualContext( state.design, win.location.origin ) ) {
					panel.append( node( 'div', 'Reference: ' + source.title + ' · ' + source.builder, 'nlr-readonly' ), help( state.design.visual_preview && state.design.visual_preview.reason || 'A live reference canvas is unavailable. All captured writable fields remain available below.' ) );
				}
				var seoEditor = seoFieldsEditor( state ); if ( seoEditor ) { panel.append( seoEditor ); } panel.append( node( 'h3', state.mode === 'static' ? 'Choose your fixed content fields' : 'Choose content fields and saved regions' ), node( 'div', 'Choose a purpose for each field you want NOVA to fill. Unselected content, styles and responsive settings stay protected. To change styling or device layout, edit the design in your builder and capture it again.', 'nlr-protected' ), recipeEditor( 'main', state.recipe, state.design ) ); if ( state.customDesign ) { panel.append( check( state.design.source_reference && state.design.source_reference.reference_type === 'term' ? 'Map additional ACF category fields (' + state.customDesign.fields.filter( function ( item ) { return item.writable !== false; } ).length + ' fields)' : 'Include custom fields', state.customEnabled, function ( value ) { controller.includeCustom( value ); }, 'Use the same content for this builder layout and the site’s declared custom field schema. Fields not rendered on the page remain selectable in their schema.' ) ); if ( state.customEnabled ) { var customPanel = node( 'details' ); customPanel.setAttribute( 'data-nlr-view-key', 'custom-fields-editor' ); customPanel.append( node( 'summary', 'Custom fields and nested rows' ), help( 'Closing this section keeps your mappings enabled.' ), recipeEditor( 'custom', state.recipe.custom_fields, state.customDesign ) ); panel.append( customPanel ); } } var templateContext = node( 'details' ); templateContext.append( node( 'summary', 'Extra Template Context (optional)' ), field( 'Instructions for the whole template', input( state.recipe.instructions || '', function ( value ) { controller.edit( function () { state.recipe.instructions = value; }, false ); }, true ), 'Add shared guidance for all mapped fields when needed.' ) ); panel.append( templateContext ); warnings( state.design.warnings, panel ); }
			if ( state.step === 3 && state.mode === 'article' ) { panel.append( articleEditor( state ), articlePostFieldsEditor( state ) ); var articleSeo = seoFieldsEditor( state ); if ( articleSeo ) { panel.append( articleSeo ); } var articleFields = editorialFieldsEditor( state ); if ( articleFields ) { panel.append( articleFields ); } }
			if ( state.step === 3 && Object.keys( state.design.term_taxonomies || {} ).length && [ 'article', 'static' ].includes( state.mode ) ) { panel.append( fixedTermsEditor( state ) ); }
			if ( state.step === 3 ) { appendSaveControls( panel, state ); }
			if ( state.step < 3 ) {
				var actions = node( 'div', undefined, 'nlr-savebar' );
				if ( state.step === 1 ) { actions.append( button( 'Continue', function () { controller.next(); }, true, state.busy ) ); }
				else { actions.append( button( 'Back', function () { controller.go( 1 ); }, false, state.busy ) ); }
				if ( state.id ) { actions.append( button( 'Reload saved template', function () { controller.reload(); }, false, state.busy ) ); }
				panel.append( actions );
			}
			if ( state.busy ) { panel.setAttribute( 'aria-busy', 'true' ); if ( panel.querySelectorAll ) { [ 'input', 'select', 'textarea', 'button' ].forEach( function ( tag ) { panel.querySelectorAll( tag ).forEach( function ( control ) { control.disabled = true; } ); } ); } }
			finishView( position, state );
		}
		controller = createController( { resourceId: config.resourceId, profileId: config.profileId, request: dependencies.request || request, change: render, inputsChanged: updateGates, confirm: dependencies.confirm || win.confirm.bind( win ), origin: win.location.origin, forgetDraft: retainedOperations.forget, rememberDraft: retainedOperations.remember } );
		win.addEventListener( 'beforeunload', function ( event ) { if ( controller.dirty() ) { event.preventDefault(); event.returnValue = ''; } } ); render(); controller.ready = controller.init(); return controller;
	}
	return { recipeRequestUrl: recipeRequestUrl, modes: MODES, displayMode: displayMode, modeLabel: modeLabel, clearOptionalRegions: clearOptionalRegions, manualResource: manualResource, builderChoices: builderChoices, sources: sources, catalogResult: catalogResult, designResult: designResult, recipeFrom: recipeFrom, fingerprint: fingerprint, defaultContent: defaultContent, draftResult: draftResult, operationStore: operationStore, rolePath: rolePath, fieldRules: fieldRules, regionLimits: regionLimits, assignRole: assignRole, rolesFor: rolesFor, customRoleIssue: customRoleIssue, visualContext: visualContext, canvasMessage: canvasMessage, referenceGeometry: referenceGeometry, contentValue: contentValue, setContentValue: setContentValue, seedScope: seedScope, mergeInputScopes: mergeInputScopes, ancestorChain: ancestorChain, ancestorContext: ancestorContext, createController: createController, mount: mount };
} ) );
