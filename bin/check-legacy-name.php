<?php
/**
 * Eski ürün adı kapısı: genel ağaçta/ZIP'te eski ad hiçbir yazım biçimiyle (Ad, AD_X, ad-x) geçmemeli.
 *
 *   php bin/check-legacy-name.php <dizin|zip>   temizse 0, bulgu varsa 1 (her bulgu `dosya:satır`), kurulamadıysa 2
 *
 * Eski ad bu dosyaya da düz yazılmaz; desen str_rot13 ile üretilir. Büyük/küçük harfe duyarsız, alt dizge eşleşir.
 *
 * @package MhmTemzilo
 */

declare( strict_types=1 );

$target = $argv[1] ?? '';
if ( '' === $target || ( ! is_dir( $target ) && ! is_file( $target ) ) ) {
	fwrite( STDERR, "check-legacy-name FAILED -- kullanim: php bin/check-legacy-name.php <dizin|zip>\n" );
	exit( 2 );
}

$pattern = '/' . str_rot13( 'fybgvin' ) . '/i';
$skip    = array( '/.git/', '/node_modules/', '/.superpowers/' );
$hits    = array();

/**
 * @param list<string> $hits Bulgular (başvuru ile doldurulur).
 */
function legacy_scan( string $name, string $content, string $pattern, array &$hits ): void {
	if ( false !== strpos( $content, "\0" ) ) {
		// Ikili dosya (or. .mo): bayt duzeyinde, buyuk/kucuk harfe duyarsiz arama.
		if ( false !== stripos( $content, str_rot13( 'fybgvin' ) ) ) {
			$hits[] = $name . ':0 ikili';
		}
		return;
	}
	foreach ( explode( "\n", $content ) as $n => $line ) {
		if ( 1 === preg_match( $pattern, $line ) ) {
			$hits[] = sprintf( '%s:%d %s', $name, $n + 1, mb_substr( trim( $line ), 0, 120 ) );
		}
	}
}

if ( is_file( $target ) && 'zip' === strtolower( pathinfo( $target, PATHINFO_EXTENSION ) ) ) {
	if ( ! class_exists( 'ZipArchive' ) ) {
		fwrite( STDERR, "check-legacy-name KURULAMADI -- php-zip eklentisi yok (Docker icinde calistirin).\n" );
		exit( 2 );
	}
	$zip = new ZipArchive();
	if ( true !== $zip->open( $target ) ) {
		fwrite( STDERR, "check-legacy-name FAILED -- zip acilamadi.\n" );
		exit( 2 );
	}
	for ( $i = 0; $i < $zip->numFiles; $i++ ) {
		$entry = (string) $zip->getNameIndex( $i );
		if ( 1 === preg_match( $pattern, $entry ) ) {
			$hits[] = $entry . ':0 dosya adi';
		}
		if ( '/' !== substr( $entry, -1 ) ) {
			legacy_scan( $entry, (string) $zip->getFromIndex( $i ), $pattern, $hits );
		}
	}
	$zip->close();
} elseif ( is_dir( $target ) ) {
	$root = rtrim( str_replace( '\\', '/', (string) realpath( $target ) ), '/' );
	$it   = new RecursiveIteratorIterator( new RecursiveDirectoryIterator( $root, FilesystemIterator::SKIP_DOTS ) );
	foreach ( $it as $f ) {
		$p = str_replace( '\\', '/', $f->getPathname() );
		foreach ( $skip as $s ) {
			if ( false !== strpos( $p, $s ) ) {
				continue 2;
			}
		}
		$rel = ltrim( substr( $p, strlen( $root ) ), '/' );
		if ( 1 === preg_match( $pattern, $rel ) ) {
			$hits[] = $rel . ':0 dosya adi';
		}
		legacy_scan( $rel, (string) file_get_contents( $p ), $pattern, $hits );
	}
} else {
	fwrite( STDERR, "check-legacy-name FAILED -- hedef dizin ya da .zip olmali.\n" );
	exit( 2 );
}

if ( array() !== $hits ) {
	fwrite( STDERR, 'check-legacy-name FAILED -- eski ad kalmis (' . count( $hits ) . "):\n" . implode( "\n", $hits ) . "\n" );
	exit( 1 );
}
echo "check-legacy-name: temiz\n";
