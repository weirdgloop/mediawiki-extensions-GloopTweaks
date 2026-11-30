<?php
// This file is intended to be symlinked into $IP.
// Based on
//	https://github.com/wikimedia/operations-mediawiki-config/blob/4cd21ef34b81dd10b04c230f7e9eedc66bce1a87/w/static.php

use MediaWiki\Profiler\ProfilingContext;

define( 'MW_NO_SESSION', 1 );
define( 'MW_ENTRY_POINT', 'static' );

require dirname( $_SERVER['SCRIPT_FILENAME'] ) . '/includes/WebStart.php';

ProfilingContext::singleton()->init( 'wg', MW_ENTRY_POINT );

/**
 * @param int $status
 * @return void
 */
function wfStaticShowError( $status ) {
	header( 'Cache-Control: public, max-age=0, must-revalidate, s-maxage=60, stale-while-revalidate=60' );
	HttpStatus::header( $status );
}

function wfStaticMain() {
	global $wgScriptPath, $wgDBname;

	// REQUEST_URI is used to determine the resource to retrieve, we must fail without it.
	if ( !isset( $_SERVER['REQUEST_URI'] ) ) {
		wfStaticShowError( 500 );
	}

	$urlPath = parse_url( $_SERVER['REQUEST_URI'], PHP_URL_PATH );

	if ( $wgScriptPath !== '' ) {
		// If $wgScriptPath is defined, we need to replace it with a slash.
		$pos = strpos( $urlPath, $wgScriptPath );
		if ( $pos !== false ) {
			// Make sure we're only replacing the first occurrence of it
			$urlPath = substr_replace( $urlPath, '', $pos, strlen( $wgScriptPath ) );
		}
	}

	// Strip leading slash.
	$filePath = substr( $urlPath, 1 );

	// safe: not for upload
	$ctype = StreamFile::contentTypeFromPath( $filePath, false );
	if ( !$ctype || $ctype === 'unknown/unknown' ) {
		// Directory, extension-less file or unknown extension
		wfStaticShowError( 404 );
		return;
	}

	// Keep track of how well the requests are being cached.
	$stats = MediaWiki\MediaWikiServices::getInstance()->getStatsFactory()->withComponent( 'GloopTweaks' );
	$counter = $stats->getCounter( 'static_requests_total' );

	// phpcs:ignore Generic.PHP.NoSilencedErrors.Discouraged
	$stat = @stat( $filePath );
	if ( !$stat ) {
		$counter->setLabel( 'outcome', 'notfound' )->increment();
		wfStaticShowError( 404 );
		return;
	}

	header( 'Access-Control-Allow-Origin: *' );
	header( 'Last-Modified: ' . wfTimestamp( TS_RFC2822, $stat['mtime'] ) );
	header( "Content-Type: $ctype" );

	$urlHash = $_SERVER['QUERY_STRING'] ?? '';

	// No hash was provided, since that is unusual for static resources, cache it for a day.
	if ( !$urlHash ) {
		$counter->setLabel( 'outcome', 'nohash' )->increment();
		header( 'Cache-Control: public, max-age=86400, must-revalidate, s-maxage=86400, stale-while-revalidate=300' );
	} else {
		// Otherwise either short cache if it is a mismatch, or immutable if it matches or wouldn't be produced by MW.
		$validHash = preg_match( '/^[a-fA-F0-9]{5}$/', $urlHash );
		$fileHash = $validHash ? substr( md5_file( $filePath ), 0, 5 ) : null;

		// If the hash is invalid, or it matches, it'll never change, so treat it as immutable.
		if ( !$validHash || $urlHash === $fileHash ) {
			$counter->setLabel( 'outcome', 'immutable' )->increment();
			header( 'Cache-Control: public, max-age=31536000, immutable' );
		} else {
			// Otherwise, it mismatched, so make sure the resource stays reasonably fresh.
			$counter->setLabel( 'outcome', 'mismatch' )->increment();
			header( 'Cache-Control: public, max-age=0, must-revalidate, s-maxage=60, stale-while-revalidate=60' );
		}
	}

	if ( !empty( $_SERVER['HTTP_IF_MODIFIED_SINCE'] ) ) {
		$ims = preg_replace( '/;.*$/', '', $_SERVER['HTTP_IF_MODIFIED_SINCE'] );
		if ( wfTimestamp( TS_UNIX, $stat['mtime'] ) <= strtotime( $ims ) ) {
			ini_set( 'zlib.output_compression', 0 );
			header( 'HTTP/1.1 304 Not Modified' );
			return;
		}
	}

	header( "Cache-Tag: $wgDBname:static" );
	header( 'Content-Length: ' . $stat['size'] );
	readfile( $filePath );
}

wfResetOutputBuffers();
wfStaticMain();

// Presumably needed for stats collection.
$mediawiki = new MediaWiki();
$mediawiki->doPostOutputShutdown();
