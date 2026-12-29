<?php
/**
 * Requests to the HeraPress hub, the server behind api.herapress.com and
 * app.herapress.com. Used only after the administrator clicked Connect.
 *
 * @package HeraSiteMonitor
 */

defined( 'ABSPATH' ) || exit;

/**
 * A thin JSON client for api.herapress.com.
 */
class HSMON_Hub {

	/**
	 * The hub's API.
	 */
	const API = 'https://api.herapress.com/api/v1';

	/**
	 * The hub's dashboard, where the administrator signs in and approves.
	 */
	const APP = 'https://app.herapress.com';

	/**
	 * Seconds to wait for the hub.
	 */
	const TIMEOUT = 15;

	/**
	 * Send one request.
	 *
	 * @param string     $method  GET or POST.
	 * @param string     $path    Path after /api/v1, such as /connect/complete.
	 * @param array|null $body    JSON body, or null for none.
	 * @param array      $headers Extra headers.
	 * @return array{code: int, body: array|null, headers: array, error: string} code 0 when the hub could not be reached.
	 */
	public static function request( $method, $path, $body = null, array $headers = array() ) {
		$args = array(
			'method'  => $method,
			'timeout' => self::TIMEOUT,
			'headers' => array_merge(
				array(
					'Accept'     => 'application/json',
					'User-Agent' => 'HeraSiteMonitor/' . HSMON_VERSION . ' WordPress/' . get_bloginfo( 'version' ),
				),
				$headers
			),
		);
		if ( null !== $body ) {
			$args['headers']['Content-Type'] = 'application/json';
			$args['body']                    = wp_json_encode( $body );
		}

		$response = wp_remote_request( self::API . $path, $args );
		if ( is_wp_error( $response ) ) {
			return array(
				'code'    => 0,
				'body'    => null,
				'headers' => array(),
				'error'   => $response->get_error_message(),
			);
		}

		$decoded = json_decode( (string) wp_remote_retrieve_body( $response ), true );
		$raw     = wp_remote_retrieve_headers( $response );
		$headers = array();
		// WordPress gives the headers as a CaseInsensitiveDictionary, which a cast to array turns into one protected property.
		foreach ( is_array( $raw ) || $raw instanceof Traversable ? $raw : array() as $name => $value ) {
			$headers[ strtolower( (string) $name ) ] = is_array( $value ) ? implode( ', ', $value ) : (string) $value;
		}

		return array(
			'code'    => (int) wp_remote_retrieve_response_code( $response ),
			'body'    => is_array( $decoded ) ? $decoded : null,
			'headers' => $headers,
			'error'   => '',
		);
	}

	/**
	 * The hub's error code of a failed answer, such as SITE_LIMIT_REACHED.
	 *
	 * @param array $response From request().
	 * @return string
	 */
	public static function error_code( array $response ) {
		return isset( $response['body']['error'] ) && is_string( $response['body']['error'] ) ? $response['body']['error'] : '';
	}

	/**
	 * The hub's own explanation of a failed answer, written to be shown to the user.
	 *
	 * @param array $response From request().
	 * @return string
	 */
	public static function error_message( array $response ) {
		return isset( $response['body']['message'] ) && is_string( $response['body']['message'] ) ? sanitize_text_field( $response['body']['message'] ) : '';
	}

	/**
	 * Seconds the hub asked to wait before the next try, from Retry-After.
	 *
	 * @param array $response From request().
	 * @return int
	 */
	public static function retry_after( array $response ) {
		$value = isset( $response['headers']['retry-after'] ) ? (int) $response['headers']['retry-after'] : 0;

		return max( 60, min( DAY_IN_SECONDS, $value ) );
	}
}
