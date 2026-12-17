/**
 * What a logged-out visitor can find out while the site is closed.
 *
 *   CCSM_SITE=http://local-wp.local CCSM_WP="wp --path=/path/to/site" node tests/security/visitor.js
 *
 * Needs Node 18+ and a local WordPress with this plugin active. It adds one
 * post with a trackback and changes ccsm_settings, then puts both back.
 */
const { execSync } = require( 'child_process' );

const SITE = ( process.env.CCSM_SITE || '' ).replace( /\/$/, '' );
const WP = process.env.CCSM_WP || 'wp';

if ( ! SITE ) {
	console.error( 'Set CCSM_SITE to the address of a local test site.' );
	process.exit( 2 );
}

const php = ( code ) => execSync( `${ WP } eval-file -`, { input: `<?php ${ code }`, encoding: 'utf8' } ).trim();

/** Options are merged into the saved ones. */
const settings = ( values ) => php( `update_option( 'ccsm_settings', array_merge( (array) get_option( 'ccsm_settings' ), json_decode( '${ JSON.stringify( values ) }', true ) ) );` );

const get = async ( path, headers = {} ) => {
	const res = await fetch( SITE + path, { headers, redirect: 'manual' } );
	return { status: res.status, headers: res.headers, body: await res.text() };
};

/** Everything that could differ between two answers, except the page itself. */
const fingerprint = ( res ) => JSON.stringify( [ res.status, [ ...res.headers ].filter( ( [ name ] ) => ! [ 'date', 'content-length', 'expires' ].includes( name ) ) ] );

let failed = 0;
const check = ( name, ok, detail = '' ) => {
	failed += ok ? 0 : 1;
	console.log( `${ ok ? 'PASS' : 'FAIL' }  ${ name }${ ok || ! detail ? '' : `  (${ detail })` }` );
};

const closedToCaches = ( res ) => /no-store|no-cache/.test( res.headers.get( 'cache-control' ) || '' );

async function run( id ) {
	const post = `/?p=${ id }`;
	const missing = '/?p=99999999';

	for ( const mode of [ 'coming_soon', 'maintenance' ] ) {
		settings( { colorlib_coming_soon_activation: '1', colorlib_coming_soon_mode: mode } );
		const expected = 'maintenance' === mode ? 503 : 200;

		const [ home, hit, miss ] = [ await get( '/' ), await get( post ), await get( missing ) ];
		check( `${ mode }: the page answers ${ expected } everywhere`, [ home, hit, miss ].every( ( r ) => expected === r.status && r.body.includes( 'ccsm-main' ) ), [ home, hit, miss ].map( ( r ) => r.status ).join() );
		check( `${ mode }: an existing and a missing post look the same`, fingerprint( hit ) === fingerprint( miss ), `${ fingerprint( hit ) } / ${ fingerprint( miss ) }` );

		const right = await get( `${ post }&s=purple+elephant&sentence=1` );
		const wrong = await get( `${ post }&s=green+elephant&sentence=1` );
		check( `${ mode }: a right and a wrong guess at the text look the same`, fingerprint( right ) === fingerprint( wrong ), `${ right.status } / ${ wrong.status }` );

		for ( const flag of [ 'robots', 'favicon' ] ) {
			const a = await get( `${ post }&${ flag }=1` );
			const b = await get( `${ missing }&${ flag }=1` );
			check( `${ mode }: ${ flag }=1 does not tell them apart`, fingerprint( a ) === fingerprint( b ), fingerprint( a ) );
		}
	}

	settings( { colorlib_coming_soon_mode: 'maintenance' } );
	const robots = await get( '/?robots=1' );
	check( 'robots.txt still works and closes the site to crawlers', 200 === robots.status && robots.body.includes( 'Disallow: /\n' ) && /text\/plain/.test( robots.headers.get( 'content-type' ) ), robots.body.slice( 0, 60 ) );
	const favicon = await get( '/?favicon=1' );
	check( 'favicon.ico still works', 302 === favicon.status, String( favicon.status ) );
	settings( { colorlib_coming_soon_mode: 'coming_soon' } );

	const feed = await get( '/?feed=rss2', { 'If-Modified-Since': 'Fri, 01 Jan 2100 00:00:00 GMT' } );
	check( 'a feed does not give away when the content last changed', 200 === feed.status && ! feed.headers.get( 'etag' ) && ! feed.headers.get( 'last-modified' ), String( feed.status ) );

	const xml = await ( await fetch( `${ SITE }/xmlrpc.php`, { method: 'POST', headers: { 'Content-Type': 'text/xml' }, body: `<?xml version="1.0"?><methodCall><methodName>mt.getTrackbackPings</methodName><params><param><value><string>${ id }</string></value></param></params></methodCall>` } ) ).text();
	check( 'XML-RPC does not list trackbacks', xml.includes( '-32601' ) && ! xml.includes( '192.0.2.9' ) );

	const token = php( `echo ccsm_get_bypass_token();` );
	const cookie = { Cookie: `ccsm_bypass=${ token }` };
	const grant = await get( `/?ccsm_bypass=${ token }` );
	check( 'the preview link sets its cookie and is not cached', 302 === grant.status && /ccsm_bypass=/.test( grant.headers.get( 'set-cookie' ) || '' ) && closedToCaches( grant ) );
	const page = await get( '/', cookie );
	check( 'a preview visitor gets the real site, closed to caches', ! page.body.includes( 'ccsm-main' ) && closedToCaches( page ), String( page.headers.get( 'cache-control' ) ) );
	const rest = await get( '/?rest_route=/wp/v2/posts', cookie );
	check( 'and so are REST responses', 200 === rest.status && closedToCaches( rest ), `${ rest.status } ${ rest.headers.get( 'cache-control' ) }` );
	const forged = await get( '/', { Cookie: 'ccsm_bypass=wrong' } );
	check( 'a wrong preview cookie does nothing', forged.body.includes( 'ccsm-main' ) );

	settings( { colorlib_coming_soon_activation: '' } );
	const open = await get( '/' );
	check( 'with the page off, the site is open and may be cached', 200 === open.status && ! open.body.includes( 'ccsm-main' ) && ! closedToCaches( open ) );
	const openPost = await get( missing );
	check( 'and a missing post is a 404 again', 404 === openPost.status, String( openPost.status ) );
}

( async () => {
	if ( 'local' !== php( 'echo wp_get_environment_type();' ) ) {
		console.error( 'Refusing to run: WP_ENVIRONMENT_TYPE is not "local" on this site.' );
		process.exit( 2 );
	}

	const before = php( `echo base64_encode( serialize( get_option( 'ccsm_settings' ) ) );` );
	const id = php( `
		$id = wp_insert_post( array( 'post_title' => 'CCSM test', 'post_content' => 'The hidden phrase is purple elephant.', 'post_status' => 'publish', 'ping_status' => 'open' ) );
		wp_insert_comment( array( 'comment_post_ID' => $id, 'comment_type' => 'trackback', 'comment_author_url' => 'https://example.test/', 'comment_author_IP' => '192.0.2.9', 'comment_content' => '<strong>CCSM</strong>', 'comment_approved' => 1 ) );
		echo $id;` );

	try {
		await run( id );
	} finally {
		php( `wp_delete_post( ${ Number( id ) }, true ); $o = unserialize( base64_decode( '${ before }' ) ); false === $o ? delete_option( 'ccsm_settings' ) : update_option( 'ccsm_settings', $o );` );
	}

	console.log( failed ? `\n${ failed } failed` : '\nAll passed' );
	process.exit( failed ? 1 : 0 );
} )();
