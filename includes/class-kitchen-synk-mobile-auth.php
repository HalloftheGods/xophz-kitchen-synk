<?php

if ( ! defined( 'WPINC' ) ) {
	die;
}

/**
 * Additive Bearer token authentication and scoped CORS support for native mobile builds
 * (Capacitor Android/iOS). Leaves cookie + nonce web authentication untouched.
 */
class Kitchen_Synk_Mobile_Auth {

	const TOKEN_PREFIX      = 'ks1';
	const TOKEN_META_KEY    = 'ks_mobile_tokens';
	const TOKEN_TTL_SECONDS = 2592000; // 30 days.
	const MAX_ACTIVE_TOKENS = 10;

	/**
	 * Registers WordPress hooks for mobile Bearer auth and scoped REST CORS headers.
	 */
	public static function init(): void {
		if ( function_exists( 'add_filter' ) ) {
			add_filter( 'determine_current_user', array( __CLASS__, 'determine_current_user' ), 20 );
			add_filter( 'rest_pre_serve_request', array( __CLASS__, 'send_mobile_cors_headers' ), 15, 4 );
		}
	}

	/**
	 * Allowed native shell origins.
	 *
	 * @return string[]
	 */
	public static function allowed_origins(): array {
		$defaults = array(
			'https://localhost',
			'capacitor://localhost',
			'http://localhost',
		);

		if ( function_exists( 'apply_filters' ) ) {
			$filtered = apply_filters( 'xophz_kitchen_synk_mobile_origins', $defaults );
			return array_values( array_unique( array_filter( (array) $filtered, 'is_string' ) ) );
		}

		return $defaults;
	}

	/**
	 * Resolves current user from a signed ks1 Bearer token on Kitchen Synk endpoints
	 * when no cookie-authenticated user is already set.
	 *
	 * @param int|bool $user_id Currently resolved user ID.
	 * @return int|bool
	 */
	public static function determine_current_user( $user_id ) {
		if ( ! empty( $user_id ) ) {
			return $user_id;
		}

		if ( ! self::is_kitchen_synk_request() ) {
			return $user_id;
		}

		$token = self::extract_bearer_token();
		if ( '' === $token ) {
			return $user_id;
		}

		$verified_user_id = self::verify_token( $token );
		return $verified_user_id > 0 ? $verified_user_id : $user_id;
	}

	/**
	 * Emits CORS headers for Capacitor mobile origins on /kitchen-synk/v1/ REST routes.
	 *
	 * @param bool            $served  Whether the request has already been served.
	 * @param mixed           $result  Result to send to the client.
	 * @param WP_REST_Request $request Request used to generate the response.
	 * @param WP_REST_Server  $server  Server instance.
	 * @return bool
	 */
	public static function send_mobile_cors_headers( $served, $result, $request, $server ) {
		$route = ( is_object( $request ) && method_exists( $request, 'get_route' ) )
			? (string) $request->get_route()
			: '';

		if ( '' === $route && isset( $_SERVER['REQUEST_URI'] ) ) {
			$route = (string) rawurldecode( (string) $_SERVER['REQUEST_URI'] );
		}

		if ( false === strpos( $route, '/kitchen-synk/v1/' ) && 0 !== strpos( $route, '/kitchen-synk/v1' ) ) {
			return $served;
		}

		$raw_origin = isset( $_SERVER['HTTP_ORIGIN'] ) ? trim( (string) $_SERVER['HTTP_ORIGIN'] ) : '';
		$origin     = self::normalize_origin( $raw_origin );

		if ( '' === $origin || ! in_array( $origin, self::allowed_origins(), true ) ) {
			return $served;
		}

		if ( ! headers_sent() ) {
			header( 'Vary: Origin', false );
			header( 'Access-Control-Allow-Origin: ' . $origin, true );
			header( 'Access-Control-Allow-Methods: GET, POST, PUT, PATCH, DELETE, OPTIONS', true );
			header( 'Access-Control-Allow-Headers: Authorization, Content-Type, X-WP-Nonce, X-Requested-With', true );
		}

		return $served;
	}

	/**
	 * Issues a signed mobile Bearer token and records its jti on the user record.
	 */
	public static function issue_token( int $user_id ): string {
		if ( $user_id <= 0 ) {
			return '';
		}

		$now = time();
		$exp = $now + self::TOKEN_TTL_SECONDS;
		$jti = bin2hex( random_bytes( 8 ) );

		$tokens = self::prune_expired_tokens( self::load_user_tokens( $user_id ), $now );
		$tokens[ $jti ] = $exp;

		if ( count( $tokens ) > self::MAX_ACTIVE_TOKENS ) {
			asort( $tokens, SORT_NUMERIC );
			$tokens = array_slice( $tokens, -self::MAX_ACTIVE_TOKENS, null, true );
		}

		update_user_meta( $user_id, self::TOKEN_META_KEY, $tokens );

		$payload = self::base64url_encode(
			(string) wp_json_encode(
				array(
					'uid' => $user_id,
					'jti' => $jti,
					'exp' => $exp,
				)
			)
		);
		$sig = self::base64url_encode( hash_hmac( 'sha256', self::TOKEN_PREFIX . '.' . $payload, self::signing_secret(), true ) );

		return self::TOKEN_PREFIX . '.' . $payload . '.' . $sig;
	}

	/**
	 * Verifies token signature, expiration, and persisted revocation state.
	 */
	public static function verify_token( string $token ): int {
		$parts = explode( '.', trim( $token ) );
		if ( 3 !== count( $parts ) || self::TOKEN_PREFIX !== $parts[0] ) {
			return 0;
		}

		list( $prefix, $payload_b64, $sig_b64 ) = $parts;
		if ( '' === $payload_b64 || '' === $sig_b64 ) {
			return 0;
		}

		$expected_sig = self::base64url_encode( hash_hmac( 'sha256', $prefix . '.' . $payload_b64, self::signing_secret(), true ) );
		if ( ! hash_equals( $expected_sig, $sig_b64 ) ) {
			return 0;
		}

		$decoded = self::base64url_decode( $payload_b64 );
		$claims  = json_decode( $decoded, true );
		if ( ! is_array( $claims ) ) {
			return 0;
		}

		$uid = isset( $claims['uid'] ) ? (int) $claims['uid'] : 0;
		$jti = isset( $claims['jti'] ) ? (string) $claims['jti'] : '';
		$exp = isset( $claims['exp'] ) ? (int) $claims['exp'] : 0;
		$now = time();

		if ( $uid <= 0 || '' === $jti || $exp <= $now ) {
			return 0;
		}

		$tokens = self::load_user_tokens( $uid );
		if ( ! isset( $tokens[ $jti ] ) || (int) $tokens[ $jti ] <= $now ) {
			return 0;
		}

		return $uid;
	}

	/**
	 * Revokes a single signed token from user meta.
	 */
	public static function revoke_token( string $token ): void {
		$parts = explode( '.', trim( $token ) );
		if ( 3 !== count( $parts ) || self::TOKEN_PREFIX !== $parts[0] ) {
			return;
		}

		$uid = self::verify_token( $token );
		if ( $uid <= 0 ) {
			return;
		}

		$claims = json_decode( self::base64url_decode( $parts[1] ), true );
		$jti    = is_array( $claims ) && isset( $claims['jti'] ) ? (string) $claims['jti'] : '';
		if ( '' === $jti ) {
			return;
		}

		$tokens = self::load_user_tokens( $uid );
		if ( isset( $tokens[ $jti ] ) ) {
			unset( $tokens[ $jti ] );
			update_user_meta( $uid, self::TOKEN_META_KEY, self::prune_expired_tokens( $tokens, time() ) );
		}
	}

	/**
	 * Revokes the Bearer token present on the active HTTP request, if any.
	 */
	public static function revoke_current_request_token(): void {
		$token = self::extract_bearer_token();
		if ( '' !== $token ) {
			self::revoke_token( $token );
		}
	}

	/**
	 * Extracts a ks1.* Bearer token from Authorization headers, ignoring non-ks1 schemes.
	 */
	public static function extract_bearer_token(): string {
		$header = '';

		if ( isset( $_SERVER['HTTP_AUTHORIZATION'] ) ) {
			$header = (string) $_SERVER['HTTP_AUTHORIZATION'];
		} elseif ( isset( $_SERVER['REDIRECT_HTTP_AUTHORIZATION'] ) ) {
			$header = (string) $_SERVER['REDIRECT_HTTP_AUTHORIZATION'];
		} elseif ( function_exists( 'apache_request_headers' ) ) {
			$headers = apache_request_headers();
			if ( is_array( $headers ) ) {
				foreach ( $headers as $name => $value ) {
					if ( 0 === strcasecmp( (string) $name, 'Authorization' ) ) {
						$header = (string) $value;
						break;
					}
				}
			}
		}

		$header = trim( $header );
		if ( '' === $header || 0 !== stripos( $header, 'Bearer ' ) ) {
			return '';
		}

		$token = trim( substr( $header, 7 ) );
		if ( 0 !== strpos( $token, self::TOKEN_PREFIX . '.' ) ) {
			return '';
		}

		return $token;
	}

	/**
	 * Limits Bearer resolution strictly to Kitchen Synk API paths.
	 */
	private static function is_kitchen_synk_request(): bool {
		if ( ! isset( $_SERVER['REQUEST_URI'] ) ) {
			return false;
		}

		$decoded = rawurldecode( (string) $_SERVER['REQUEST_URI'] );

		return (
			false !== strpos( $decoded, '/kitchen-synk/v1/' ) ||
			false !== strpos( $decoded, '/api/gemini/' ) ||
			false !== strpos( $decoded, '/api/barcode-lookup' )
		);
	}

	private static function load_user_tokens( int $user_id ): array {
		$raw = get_user_meta( $user_id, self::TOKEN_META_KEY, true );
		return is_array( $raw ) ? $raw : array();
	}

	private static function prune_expired_tokens( array $tokens, int $now ): array {
		$kept = array();
		foreach ( $tokens as $jti => $exp ) {
			if ( is_string( $jti ) && '' !== $jti && (int) $exp > $now ) {
				$kept[ $jti ] = (int) $exp;
			}
		}
		return $kept;
	}

	private static function signing_secret(): string {
		if ( function_exists( 'wp_salt' ) ) {
			return (string) wp_salt( 'auth' );
		}
		if ( defined( 'AUTH_KEY' ) && '' !== AUTH_KEY ) {
			return (string) AUTH_KEY;
		}
		return 'kitchen-synk-test-key';
	}

	private static function normalize_origin( string $value ): string {
		$parts = '' !== $value ? parse_url( $value ) : false;
		if ( ! is_array( $parts ) || empty( $parts['scheme'] ) || empty( $parts['host'] ) ) {
			return '';
		}

		$scheme = strtolower( (string) $parts['scheme'] );
		if ( ! in_array( $scheme, array( 'http', 'https', 'capacitor' ), true ) ) {
			return '';
		}

		return $scheme . '://' . strtolower( (string) $parts['host'] ) . ( ! empty( $parts['port'] ) ? ':' . (int) $parts['port'] : '' );
	}

	private static function base64url_encode( string $data ): string {
		return rtrim( strtr( base64_encode( $data ), '+/', '-_' ), '=' );
	}

	private static function base64url_decode( string $data ): string {
		$padded = strtr( $data, '-_', '+/' );
		$mod    = strlen( $padded ) % 4;
		if ( $mod > 0 ) {
			$padded .= str_repeat( '=', 4 - $mod );
		}
		$decoded = base64_decode( $padded, true );
		return false === $decoded ? '' : $decoded;
	}
}
