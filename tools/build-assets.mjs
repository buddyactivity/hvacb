#!/usr/bin/env node
/**
 * Regenerates the minified sibling of every readable asset in assets/js and assets/css.
 *
 * The readable file is the source of truth. Support\Assets decides at runtime which one a
 * browser gets, and it falls back to the readable file whenever the source is NEWER than the
 * build, so a forgotten rebuild degrades to "unminified" rather than "stale behaviour".
 * This script exists so that fallback is rarely needed.
 *
 *   node tools/build-assets.mjs           rebuild everything that is out of date
 *   node tools/build-assets.mjs --check   report what is out of date, change nothing, exit 1
 *   node tools/build-assets.mjs --force   rebuild everything
 *
 * Deliberately conservative: terser runs with --compress but WITHOUT identifier mangling.
 * The sources are vanilla ES2020 with no build step, DOM selectors and data- attributes are
 * part of the contract, and the extra few percent mangling would save is not worth the risk.
 */
import { readdirSync, statSync, readFileSync, writeFileSync } from 'node:fs';
import { join, extname, basename } from 'node:path';
import { minify as minifyJs } from 'terser';
import CleanCSS from 'clean-css';

const check = process.argv.includes( '--check' );
const force = process.argv.includes( '--force' );
const root = new URL( '..', import.meta.url ).pathname;

function targets( dir, ext ) {
	const full = join( root, dir );
	return readdirSync( full )
		.filter( ( f ) => extname( f ) === ext && ! basename( f, ext ).endsWith( '.min' ) )
		.map( ( f ) => ( { src: join( full, f ), out: join( full, basename( f, ext ) + '.min' + ext ), name: f } ) );
}

function stale( src, out ) {
	if ( force ) return true;
	try { return statSync( src ).mtimeMs > statSync( out ).mtimeMs; } catch { return true; }
}

let rebuilt = 0, outOfDate = [], failed = 0, savedBytes = 0;

for ( const t of [ ...targets( 'assets/js', '.js' ), ...targets( 'assets/css', '.css' ) ] ) {
	if ( ! stale( t.src, t.out ) ) continue;
	outOfDate.push( t.name );
	if ( check ) continue;
	const code = readFileSync( t.src, 'utf8' );
	try {
		let min;
		if ( extname( t.src ) === '.js' ) {
			const r = await minifyJs( code, { compress: true, mangle: false, format: { comments: false } } );
			if ( r.error ) throw r.error;
			min = r.code;
			// Re-parse the output: a build that does not parse must never reach a browser.
			const verify = await minifyJs( min, { compress: false, mangle: false } );
			if ( verify.error ) throw verify.error;
		} else {
			const r = new CleanCSS( { level: 1, returnPromise: false } ).minify( code );
			if ( r.errors && r.errors.length ) throw new Error( r.errors.join( '; ' ) );
			// clean-css reports a rule it cannot parse as a WARNING and drops it. 3.13.2 shipped without the phone tab bar rule that way.
			if ( r.warnings && r.warnings.length ) throw new Error( 'CSS warnings (rules may have been dropped): ' + r.warnings.join( '; ' ) );
			min = r.styles;
		}
		writeFileSync( t.out, min );
		savedBytes += code.length - min.length;
		rebuilt++;
	} catch ( e ) {
		console.error( `FAILED ${ t.name }: ${ e.message }` );
		failed++;
	}
}

if ( check ) {
	if ( outOfDate.length ) {
		console.error( `${ outOfDate.length } asset(s) out of date: ${ outOfDate.join( ', ' ) }` );
		console.error( 'Run: npm run build' );
		process.exit( 1 );
	}
	console.log( 'All minified assets are up to date.' );
	process.exit( 0 );
}

console.log( `rebuilt ${ rebuilt }, failed ${ failed }, saved ${ savedBytes } bytes` );
process.exit( failed ? 1 : 0 );
