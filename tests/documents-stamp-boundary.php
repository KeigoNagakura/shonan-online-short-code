<?php
/** Run with wp eval-file to verify actual WordPress attachment image boundaries. */

use ShonanOnline\ShortCode\Documents\Download;

function sosc_stamp_png_chunk( $kind, $data ) {
	return pack( 'N', strlen( $data ) ) . $kind . $data . pack( 'N', crc32( $kind . $data ) );
}

function sosc_stamp_png( $width, $height, $with_pixels ) {
	$header = pack( 'NNCCCCC', $width, $height, 8, 2, 0, 0, 0 );
	$scanline = "\x00" . str_repeat( "\x00", 3 * $width );
	return "\x89PNG\r\n\x1a\n" . sosc_stamp_png_chunk( 'IHDR', $header ) . ( $with_pixels ? sosc_stamp_png_chunk( 'IDAT', gzcompress( str_repeat( $scanline, $height ) ) ) : '' ) . sosc_stamp_png_chunk( 'IEND', '' );
}

$cases = array(
	array( 1, 1, true, true ),
	array( 0, 1, true, false ),
	array( 1, 0, true, false ),
	array( 1, 1, false, false ),
	array( 2000, 2000, true, true ),
	array( 2001, 1, true, false ),
);

foreach ( $cases as $case ) {
	$path = tempnam( sys_get_temp_dir(), 'sosc-stamp-test-' );
	if ( false === $path || false === file_put_contents( $path, sosc_stamp_png( $case[0], $case[1], $case[2] ) ) ) {
		WP_CLI::error( 'Could not create temporary PNG.' );
	}
	$id = wp_insert_attachment( array( 'post_mime_type' => 'image/png', 'post_title' => 'sosc-stamp-boundary-test', 'post_status' => 'inherit' ), $path );
	if ( is_wp_error( $id ) ) {
		unlink( $path );
		WP_CLI::error( $id->get_error_message() );
	}
	try {
		$actual = false !== Download::stamp_path( $id );
		if ( $actual !== $case[3] ) {
			throw new RuntimeException( "Unexpected stamp boundary result: {$case[0]}x{$case[1]}" );
		}
	} finally {
		wp_delete_attachment( $id, true );
		if ( file_exists( $path ) ) {
			unlink( $path );
		}
	}
}

echo 'Stamp boundary: ' . count( $cases ) . " cases passed\n";

if ( ! function_exists( 'imagecreatetruecolor' ) ) {
	WP_CLI::error( 'GD is required to create the JPEG test fixture.' );
}
$jpeg_path = tempnam( sys_get_temp_dir(), 'sosc-stamp-jpeg-' );
$jpeg = imagecreatetruecolor( 1, 1 );
imagejpeg( $jpeg, $jpeg_path );
imagedestroy( $jpeg );
$jpeg_id = wp_insert_attachment( array( 'post_mime_type' => 'image/jpeg', 'post_title' => 'sosc-stamp-boundary-test', 'post_status' => 'inherit' ), $jpeg_path );
if ( is_wp_error( $jpeg_id ) ) {
	unlink( $jpeg_path );
	WP_CLI::error( $jpeg_id->get_error_message() );
}
try {
	if ( false === Download::stamp_path( $jpeg_id ) ) {
		throw new RuntimeException( 'Valid JPEG stamp was rejected.' );
	}
} finally {
	wp_delete_attachment( $jpeg_id, true );
	if ( file_exists( $jpeg_path ) ) {
		unlink( $jpeg_path );
	}
}
echo "JPEG stamp: passed\n";
