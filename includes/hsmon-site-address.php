<?php
/**
 * How the plugin tells the site it was connected with from a copy of it on
 * another address. Plain functions, so uninstall.php, which loads no class of
 * the plugin, uses the same rule as HSMON_Connection.
 *
 * @package HeraSiteMonitor
 */

defined( 'ABSPATH' ) || exit;

/**
 * A site's address as HeraPress tells one site from another; the hub works
 * it out by the same rule, so change neither alone: the host in lower case
 * without www., a port other than the scheme's own, and the folder WordPress
 * is in, in lower case and without its slashes. So http and https, www and a
 * final slash change nothing.
 *
 * @param string $url An address, such as home_url( '/' ).
 * @return string Such as example.com or example.com/shop.
 */
function hsmon_site_address( $url ) {
	$url    = trim( (string) $url );
	$url    = false === strpos( $url, '://' ) ? 'https://' . ltrim( $url, '/' ) : $url;
	$host   = strtolower( (string) wp_parse_url( $url, PHP_URL_HOST ) );
	$host   = 0 === strpos( $host, 'www.' ) ? substr( $host, 4 ) : $host;
	$port   = wp_parse_url( $url, PHP_URL_PORT );
	$scheme = strtolower( (string) wp_parse_url( $url, PHP_URL_SCHEME ) );
	$own    = 'http' === $scheme ? 80 : ( 'https' === $scheme ? 443 : null );
	$path   = trim( strtolower( (string) wp_parse_url( $url, PHP_URL_PATH ) ), '/' );

	return $host . ( is_int( $port ) && $port !== $own ? ':' . $port : '' ) . ( '' === $path ? '' : '/' . $path );
}

/**
 * The address a connection was made with. The connection keeps it twice: as
 * the site_url HeraPress gave, and in hexadecimal as site_ref. Host staging
 * tools and migration plugins run a search and replace of the address over
 * the whole database, serialized options included, which turns site_url into
 * the copy's address but leaves site_ref as it was.
 *
 * @param array $connection The stored connection.
 * @return string As hsmon_site_address() gives it, or empty when unknown.
 */
function hsmon_connected_address( array $connection ) {
	$ref = isset( $connection['site_ref'] ) ? (string) $connection['site_ref'] : '';
	if ( '' !== $ref && ctype_xdigit( $ref ) && 0 === strlen( $ref ) % 2 ) {
		return (string) hex2bin( $ref );
	}

	return empty( $connection['site_url'] ) ? '' : hsmon_site_address( $connection['site_url'] );
}

/**
 * The address of a connection kept the way a search and replace cannot
 * change, for site_ref.
 *
 * @param string $address As hsmon_site_address() gives it.
 * @return string
 */
function hsmon_site_ref( $address ) {
	return bin2hex( (string) $address );
}

/**
 * Whether this site answers at another address than the one its stored
 * connection was made with: a copy on a staging or local site, or a site
 * moved to a new address.
 *
 * @param array $connection The stored connection.
 * @return bool False when the connection does not say where it was made.
 */
function hsmon_is_copy( array $connection ) {
	$connected = hsmon_connected_address( $connection );

	return '' !== $connected && hsmon_site_address( home_url( '/' ) ) !== $connected;
}
