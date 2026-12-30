<?php
/**
 * The primer's HTTP transport.
 *
 * Two modes:
 *  - public:   plain request to the site's own URL. Correct wherever no edge
 *              caches HTML (plain orange-cloud Cloudflare proxies HTML rather
 *              than caching it; non-CF sites have no edge at all).
 *  - loopback: connect to the origin itself (default 127.0.0.1) while
 *              presenting the real hostname in SNI + Host via CURLOPT_RESOLVE
 *              — curl's --resolve, or --connect-to when an origin port is
 *              set (a caching reverse proxy such as Engintron on 443 in
 *              front of Apache on 8443). Required where an edge (Cloudflare APO /
 *              cache-everything) caches HTML: a public request can be answered
 *              at the edge and silently skip the origin, leaving the gap in
 *              place while the crawler swears it visited. Also immune to bot
 *              defences and to firewalls restricting 443 to CF ranges.
 *
 * Uses curl directly: wp_remote_get has no clean --resolve equivalent, and
 * the crawler runs CLI-side where WP's transport abstraction buys nothing.
 * Requests are cookie-less and sent exactly the way page_enhanced keys pages.
 *
 * @package W3TC_Cache_Insights
 */

namespace W3TCCI;

defined( 'ABSPATH' ) || exit;

/**
 * Cookie-less priming requests with optional loopback pinning.
 */
class Requester {

	/**
	 * Request a URL for priming.
	 *
	 * Redirects are NOT followed — a 301 from a sitemap URL is a data
	 * problem worth surfacing, and following it would prime the wrong key.
	 *
	 * @param string $url         Absolute URL.
	 * @param array  $settings    Primer settings (request_mode, origin_ip, origin_port,
	 *                            verify_tls, user_agent, request_timeout).
	 * @param bool   $return_body Include the response body (prime requests
	 *                            only trigger a render, so they skip it).
	 * @return array{status:int|null,timing_ms:int,error:string,body:string|null,headers:array<string,string>}
	 */
	public static function fetch( $url, $settings, $return_body = false ) {
		if ( ! function_exists( 'curl_init' ) ) {
			return array(
				'status'    => null,
				'timing_ms' => 0,
				'error'     => 'curl extension not available',
				'body'      => null,
				'headers'   => array(),
			);
		}

		$timeout = max( 5, (int) $settings['request_timeout'] );
		$ch      = curl_init();
		$headers = array();

		// phpcs:disable WordPress.WP.AlternativeFunctions -- CURLOPT_RESOLVE has no WP HTTP API equivalent.
		curl_setopt_array(
			$ch,
			array(
				CURLOPT_URL            => $url,
				CURLOPT_RETURNTRANSFER => true,
				CURLOPT_FOLLOWLOCATION => false,
				CURLOPT_TIMEOUT        => $timeout,
				CURLOPT_CONNECTTIMEOUT => 10,
				CURLOPT_USERAGENT      => (string) $settings['user_agent'],
				CURLOPT_ENCODING       => '', // Advertise all supported encodings.
				CURLOPT_HTTPHEADER     => array( 'Accept: text/html,application/xhtml+xml,application/xml;q=0.9,*/*;q=0.8' ),
				// Keep response headers (last value per name, lowercased) so a
				// miss can be explained, e.g. an upstream proxy cache HIT.
				CURLOPT_HEADERFUNCTION => static function ( $handle, $line ) use ( &$headers ) {
					$pos = strpos( $line, ':' );
					if ( false !== $pos ) {
						$headers[ strtolower( trim( substr( $line, 0, $pos ) ) ) ] = trim( substr( $line, $pos + 1 ) );
					}
					return strlen( $line );
				},
			)
		);

		// TLS verification is a setting (default off): we only ever request
		// our own site to trigger a render — the response isn't consumed —
		// and strict verification just breaks loopback targets (CF origin
		// certs) and local/self-signed setups.
		if ( ! $settings['verify_tls'] ) {
			curl_setopt( $ch, CURLOPT_SSL_VERIFYPEER, false );
			curl_setopt( $ch, CURLOPT_SSL_VERIFYHOST, 0 );
		}

		if ( 'loopback' === $settings['request_mode'] ) {
			$parts = wp_parse_url( $url );
			$host  = isset( $parts['host'] ) ? $parts['host'] : '';
			$https = ! isset( $parts['scheme'] ) || 'https' === $parts['scheme'];
			$port  = isset( $parts['port'] ) ? (int) $parts['port'] : ( $https ? 443 : 80 );

			$origin_port = isset( $settings['origin_port'] ) ? (int) $settings['origin_port'] : 0;

			if ( $origin_port > 0 && $origin_port !== $port && defined( 'CURLOPT_CONNECT_TO' ) ) {
				// --connect-to: same Host + SNI, but the TCP connection goes
				// to origin_ip:origin_port (e.g. Apache behind Engintron).
				$ip = (string) $settings['origin_ip'];
				if ( false !== strpos( $ip, ':' ) && '[' !== substr( $ip, 0, 1 ) ) {
					$ip = '[' . $ip . ']';
				}
				curl_setopt( $ch, CURLOPT_CONNECT_TO, array( $host . ':' . $port . ':' . $ip . ':' . $origin_port ) );
			} else {
				curl_setopt( $ch, CURLOPT_RESOLVE, array( $host . ':' . $port . ':' . $settings['origin_ip'] ) );
			}
		}

		$start = microtime( true );
		$body  = curl_exec( $ch );

		$errno  = curl_errno( $ch );
		$error  = $errno ? curl_error( $ch ) : '';
		$status = $errno ? null : (int) curl_getinfo( $ch, CURLINFO_RESPONSE_CODE );

		curl_close( $ch );
		// phpcs:enable WordPress.WP.AlternativeFunctions

		return array(
			'status'    => $status,
			'timing_ms' => (int) round( ( microtime( true ) - $start ) * 1000 ),
			'error'     => $error,
			'body'      => $return_body && is_string( $body ) ? $body : null,
			'headers'   => $headers,
		);
	}

	/**
	 * Explain why a 200 response left no cache file, from what the response
	 * itself says: an upstream cache answering (so the origin never ran),
	 * W3TC's own reject reason in its footer comment, or no W3TC footer at
	 * all (another vhost or something other than WordPress answered).
	 *
	 * @param array $result A fetch() result fetched with $return_body.
	 * @return string Empty when nothing useful can be said.
	 */
	public static function diagnose( $result ) {
		$headers = isset( $result['headers'] ) && is_array( $result['headers'] ) ? $result['headers'] : array();

		foreach ( array( 'x-nginx-upstream-cache-status', 'x-proxy-cache', 'x-cache', 'cf-cache-status', 'x-varnish-cache', 'x-litespeed-cache' ) as $name ) {
			if ( isset( $headers[ $name ] ) && 0 === stripos( $headers[ $name ], 'HIT' ) ) {
				return 'an upstream cache answered (' . $name . ': ' . $headers[ $name ] . ') — the request never reached WordPress; in loopback mode point the origin IP/port at the web server behind the proxy';
			}
		}

		$body = isset( $result['body'] ) && is_string( $result['body'] ) ? $result['body'] : '';
		if ( '' === $body ) {
			return '';
		}

		// W3TC's footer: "Page Caching using Disk: Enhanced (reason)"; the
		// parenthesised part is present only when the page was not cached.
		if ( preg_match( '/Page Caching using [^\r\n(]*?\(([^)\r\n]+)\)/', $body, $m ) ) {
			return 'W3TC did not cache the page: ' . trim( $m[1] );
		}

		if ( false === strpos( $body, 'W3 Total Cache' ) ) {
			return 'the response has no W3 Total Cache footer — another vhost or something other than WordPress may have answered (or W3TC\'s footer comment is disabled)';
		}

		return '';
	}

	/**
	 * End-to-end self-test: request a URL through the configured transport,
	 * then stat its expected primary cache file. One check proves the
	 * transport, the vhost routing AND the URL→path mapping together —
	 * powers the settings "Test" button and gates every run (a broken
	 * mapping must fail loudly, not report a 100%-cold site and start
	 * hammering).
	 *
	 * When the test page is already warm, a passing check is weak — the
	 * request may have been served statically (or by an edge) without ever
	 * proving the pipeline can WRITE a cache file. $strict unlinks the
	 * page's variants first so its reappearance is conclusive; the page is
	 * re-primed by the test itself. Use strict for the manual Test button /
	 * CLI. Runs use the cheap form — every real prime is its own proof
	 * (cold file appeared), backed by the run loop's transport breaker.
	 *
	 * @param array       $settings Primer settings.
	 * @param string|null $url      URL to test (default: self_test_url or home).
	 * @param bool        $strict   Unlink first so the pass is conclusive.
	 * @return array{ok:bool,url:string,status:int|null,timing_ms:int,file:string,file_exists:bool,error:string}
	 */
	public static function self_test( $settings, $url = null, $strict = false ) {
		if ( null === $url ) {
			$url = '' !== (string) $settings['self_test_url'] ? (string) $settings['self_test_url'] : home_url( '/' );
		}

		$file = Cache_Map::file_for( $url );

		if ( $strict && null !== $file && file_exists( $file ) ) {
			Cache_Map::unlink_variants( $url );
		}

		$result = self::fetch( $url, $settings, true );

		if ( null === $file ) {
			return array_merge(
				$result,
				array(
					'ok'          => false,
					'url'         => $url,
					'file'        => '',
					'file_exists' => false,
					'error'       => 'URL could not be mapped to a cache path',
				)
			);
		}

		clearstatcache();
		$exists = file_exists( $file );

		$ok    = 200 === $result['status'] && $exists;
		$error = $result['error'];

		if ( ! $ok && '' === $error ) {
			if ( 200 !== $result['status'] ) {
				$error = 'Expected HTTP 200, got ' . var_export( $result['status'], true ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_var_export
			} else {
				$reason = self::diagnose( $result );
				$error  = '' !== $reason
					? 'Request succeeded but the expected cache file did not appear: ' . $reason . '.'
					: 'Request succeeded but the expected cache file did not appear — the page may be excluded from caching, another vhost answered, or an edge cache served the request.';
			}
		}

		return array(
			'ok'          => $ok,
			'url'         => $url,
			'status'      => $result['status'],
			'timing_ms'   => $result['timing_ms'],
			'file'        => $file,
			'file_exists' => $exists,
			'error'       => $error,
		);
	}
}
