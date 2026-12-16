<?php
/**
 * Unit tests for Kitchen_Synk_Mobile_Auth and Kitchen_Synk_API_RevenueCat_Trait.
 * Run: php wp-content/plugins/xophz-kitchen-synk/tests/test-kitchen-synk-mobile-billing.php
 */

if ( 'cli' !== PHP_SAPI ) {
	http_response_code( 403 );
	exit( 1 );
}

if ( ! defined( 'WPINC' ) ) {
	define( 'WPINC', 'wp-includes' );
}

if ( ! defined( 'AUTH_KEY' ) ) {
	define( 'AUTH_KEY', 'test-signing-secret-for-unit-suite' );
}

class WP_Error {
	public $code;
	public $message;
	public $data;

	public function __construct( $code = '', $message = '', $data = '' ) {
		$this->code    = $code;
		$this->message = $message;
		$this->data    = $data;
	}

	public function get_error_code() {
		return $this->code;
	}

	public function get_error_message() {
		return $this->message;
	}

	public function get_error_data() {
		return $this->data;
	}
}

class WP_REST_Response {
	public $data;
	public $status;

	public function __construct( $data = null, $status = 200 ) {
		$this->data   = $data;
		$this->status = $status;
	}

	public function get_data() {
		return $this->data;
	}

	public function get_status() {
		return $this->status;
	}
}

class WP_REST_Request {
	private $headers = array();
	private $body = '';
	private $route = '';

	public function set_header( $name, $value ) {
		$this->headers[ strtolower( $name ) ] = $value;
	}

	public function get_header( $name ) {
		$key = strtolower( $name );
		return $this->headers[ $key ] ?? '';
	}

	public function set_body( $body ) {
		$this->body = $body;
	}

	public function get_body() {
		return $this->body;
	}

	public function set_route( $route ) {
		$this->route = $route;
	}

	public function get_route() {
		return $this->route;
	}
}

$GLOBALS['ks_test_user_meta'] = array();
$GLOBALS['ks_test_users']     = array(
	42 => (object) array(
		'ID'         => 42,
		'user_email' => 'chef42@example.com',
	),
	99 => (object) array(
		'ID'         => 99,
		'user_email' => 'legacy_stripe@example.com',
	),
);
$GLOBALS['ks_test_options']   = array();

function is_wp_error( $thing ) {
	return $thing instanceof WP_Error;
}

function rest_ensure_response( $response ) {
	if ( $response instanceof WP_REST_Response ) {
		return $response;
	}
	return new WP_REST_Response( $response, 200 );
}

function wp_json_encode( $data ) {
	return json_encode( $data );
}

function sanitize_text_field( $str ) {
	return trim( strip_tags( (string) $str ) );
}

function get_user_meta( $user_id, $key = '', $single = false ) {
	$val = $GLOBALS['ks_test_user_meta'][ (int) $user_id ][ $key ] ?? null;
	if ( $single ) {
		return null === $val ? '' : $val;
	}
	return null === $val ? array() : array( $val );
}

function update_user_meta( $user_id, $key, $value ) {
	$GLOBALS['ks_test_user_meta'][ (int) $user_id ][ $key ] = $value;
	return true;
}

function get_userdata( $user_id ) {
	return $GLOBALS['ks_test_users'][ (int) $user_id ] ?? false;
}

function get_user_by( $field, $value ) {
	if ( 'email' === $field ) {
		foreach ( $GLOBALS['ks_test_users'] as $user ) {
			if ( 0 === strcasecmp( $user->user_email, (string) $value ) ) {
				return $user;
			}
		}
	}
	return false;
}

function get_option( $name, $default = '' ) {
	return $GLOBALS['ks_test_options'][ $name ] ?? $default;
}

function update_option( $name, $value ) {
	$GLOBALS['ks_test_options'][ $name ] = $value;
	return true;
}

function add_action() {}
function add_filter() {}

function ks_assert( $condition, $message ) {
	if ( ! $condition ) {
		fwrite( STDERR, "FAIL: {$message}\n" );
		exit( 1 );
	}
}

require_once __DIR__ . '/../includes/class-kitchen-synk-connectors.php';
require_once __DIR__ . '/../includes/class-kitchen-synk-mobile-auth.php';
require_once __DIR__ . '/../includes/traits/trait-kitchen-synk-api-revenuecat.php';

class Test_RevenueCat_API_Harness {
	use Kitchen_Synk_API_RevenueCat_Trait;
}

// --- Mobile Auth Tests ---
$token = Kitchen_Synk_Mobile_Auth::issue_token( 42 );
ks_assert( 0 === strpos( $token, 'ks1.' ), 'MobileAuth: token must start with ks1.' );
ks_assert( 42 === Kitchen_Synk_Mobile_Auth::verify_token( $token ), 'MobileAuth: valid token resolves uid 42' );

// Tampered signature must fail.
$parts    = explode( '.', $token );
$tampered = $parts[0] . '.' . $parts[1] . '.tamperedsig';
ks_assert( 0 === Kitchen_Synk_Mobile_Auth::verify_token( $tampered ), 'MobileAuth: tampered signature rejected' );

// Expired token must fail (test via reflection on signing_secret or forging with expired claim).
$ref_secret = new ReflectionMethod( 'Kitchen_Synk_Mobile_Auth', 'signing_secret' );
$ref_secret->setAccessible( true );
$secret      = $ref_secret->invoke( null );
$expired_b64 = rtrim( strtr( base64_encode( json_encode( array( 'uid' => 42, 'jti' => 'expired12345678', 'exp' => time() - 60 ) ) ), '+/', '-_' ), '=' );
$expired_sig = rtrim( strtr( base64_encode( hash_hmac( 'sha256', 'ks1.' . $expired_b64, $secret, true ) ), '+/', '-_' ), '=' );
$expired_tok = 'ks1.' . $expired_b64 . '.' . $expired_sig;
ks_assert( 0 === Kitchen_Synk_Mobile_Auth::verify_token( $expired_tok ), 'MobileAuth: expired token rejected' );

// extract_bearer_token handles ks1.* and ignores non-ks1 Bearer/Basic tokens.
$_SERVER['HTTP_AUTHORIZATION'] = 'Bearer ' . $token;
ks_assert( $token === Kitchen_Synk_Mobile_Auth::extract_bearer_token(), 'MobileAuth: extracts ks1 Bearer token' );

$_SERVER['HTTP_AUTHORIZATION'] = 'Bearer some-other-jwt';
ks_assert( '' === Kitchen_Synk_Mobile_Auth::extract_bearer_token(), 'MobileAuth: ignores non-ks1 Bearer token' );

$_SERVER['HTTP_AUTHORIZATION'] = 'Basic dXNlcjpwYXNz';
ks_assert( '' === Kitchen_Synk_Mobile_Auth::extract_bearer_token(), 'MobileAuth: ignores Basic auth' );

// determine_current_user preserves existing cookie auth and resolves ks1 on Kitchen Synk endpoints only.
$_SERVER['HTTP_AUTHORIZATION'] = 'Bearer ' . $token;
$_SERVER['REQUEST_URI']        = '/wp-json/kitchen-synk/v1/me';
ks_assert( 7 === Kitchen_Synk_Mobile_Auth::determine_current_user( 7 ), 'MobileAuth: preserves existing cookie user ID' );
ks_assert( 42 === Kitchen_Synk_Mobile_Auth::determine_current_user( 0 ), 'MobileAuth: resolves ks1 user on Kitchen Synk route' );

$_SERVER['REQUEST_URI'] = '/wp-json/wp/v2/posts';
ks_assert( 0 === Kitchen_Synk_Mobile_Auth::determine_current_user( 0 ), 'MobileAuth: ignores non-Kitchen Synk routes' );

// Revoking token invalidates subsequent verification.
Kitchen_Synk_Mobile_Auth::revoke_token( $token );
ks_assert( 0 === Kitchen_Synk_Mobile_Auth::verify_token( $token ), 'MobileAuth: revoked token fails verification' );

unset( $_SERVER['HTTP_AUTHORIZATION'], $_SERVER['REQUEST_URI'] );

// --- RevenueCat Webhook Tests ---
$rc_api = new Test_RevenueCat_API_Harness();

// 1. Unconfigured secret -> 503
putenv( 'KITCHEN_SYNK_REVENUECAT_WEBHOOK_SECRET=' );
$req_unconf = new WP_REST_Request();
$req_unconf->set_body( json_encode( array( 'event' => array( 'type' => 'TEST' ) ) ) );
$res_unconf = $rc_api->rest_revenuecat_webhook( $req_unconf );
ks_assert( is_wp_error( $res_unconf ) && 503 === $res_unconf->get_error_data()['status'], 'RevenueCat: unconfigured secret returns 503' );

// Configure secret for remaining tests.
putenv( 'KITCHEN_SYNK_REVENUECAT_WEBHOOK_SECRET=rc_secret_123' );

// 2. Missing/wrong auth -> 401
$req_bad_auth = new WP_REST_Request();
$req_bad_auth->set_header( 'Authorization', 'Bearer wrong' );
$req_bad_auth->set_body( json_encode( array( 'event' => array( 'type' => 'TEST' ) ) ) );
$res_bad_auth = $rc_api->rest_revenuecat_webhook( $req_bad_auth );
ks_assert( is_wp_error( $res_bad_auth ) && 401 === $res_bad_auth->get_error_data()['status'], 'RevenueCat: invalid auth returns 401' );

// 3. TEST event -> 200 test=true
$req_test = new WP_REST_Request();
$req_test->set_header( 'Authorization', 'Bearer rc_secret_123' );
$req_test->set_body( json_encode( array( 'event' => array( 'type' => 'TEST' ) ) ) );
$res_test = $rc_api->rest_revenuecat_webhook( $req_test );
ks_assert( $res_test instanceof WP_REST_Response && true === $res_test->get_data()['test'], 'RevenueCat: TEST event returns test=true' );

// 4. INITIAL_PURCHASE (family) updates user meta and ks_user_profile
$req_purchase = new WP_REST_Request();
$req_purchase->set_header( 'Authorization', 'Bearer rc_secret_123' );
$req_purchase->set_body( json_encode( array(
	'event' => array(
		'type'            => 'INITIAL_PURCHASE',
		'app_user_id'     => '42',
		'entitlement_ids' => array( 'family' ),
		'product_id'      => 'family_annual:annual',
		'store'           => 'PLAY_STORE',
	),
) ) );
$res_purchase = $rc_api->rest_revenuecat_webhook( $req_purchase );
ks_assert( 'family' === get_user_meta( 42, 'kitchensynk_user_type', true ), 'RevenueCat: INITIAL_PURCHASE sets family tier' );
ks_assert( 'active' === get_user_meta( 42, 'kitchensynk_subscription_status', true ), 'RevenueCat: sets active status' );
ks_assert( 'revenuecat' === get_user_meta( 42, 'kitchensynk_billing_provider', true ), 'RevenueCat: sets provider=revenuecat' );
$profile_42 = get_user_meta( 42, 'ks_user_profile', true );
ks_assert( is_array( $profile_42 ) && 'family' === $profile_42['planTier'] && true === $profile_42['isPro'], 'RevenueCat: syncs ks_user_profile' );

// 5. CANCELLATION keeps tier and marks cancelling
$req_cancel = new WP_REST_Request();
$req_cancel->set_header( 'Authorization', 'Bearer rc_secret_123' );
$req_cancel->set_body( json_encode( array(
	'event' => array(
		'type'        => 'CANCELLATION',
		'app_user_id' => '42',
	),
) ) );
$rc_api->rest_revenuecat_webhook( $req_cancel );
ks_assert( 'family' === get_user_meta( 42, 'kitchensynk_user_type', true ), 'RevenueCat: CANCELLATION keeps active tier until expiration' );
ks_assert( 'cancelling' === get_user_meta( 42, 'kitchensynk_subscription_status', true ), 'RevenueCat: CANCELLATION marks cancelling' );

// 6. EXPIRATION downgrades non-lifetime user to starter
$req_expire = new WP_REST_Request();
$req_expire->set_header( 'Authorization', 'Bearer rc_secret_123' );
$req_expire->set_body( json_encode( array(
	'event' => array(
		'type'        => 'EXPIRATION',
		'app_user_id' => '42',
	),
) ) );
$rc_api->rest_revenuecat_webhook( $req_expire );
ks_assert( 'starter' === get_user_meta( 42, 'kitchensynk_user_type', true ), 'RevenueCat: EXPIRATION downgrades non-lifetime user to starter' );
ks_assert( 'expired' === get_user_meta( 42, 'kitchensynk_subscription_status', true ), 'RevenueCat: EXPIRATION sets expired status' );

// 7. NON_RENEWING_PURCHASE sets lifetime and subsequent EXPIRATION preserves lifetime
$req_life = new WP_REST_Request();
$req_life->set_header( 'Authorization', 'Bearer rc_secret_123' );
$req_life->set_body( json_encode( array(
	'event' => array(
		'type'            => 'NON_RENEWING_PURCHASE',
		'app_user_id'     => '42',
		'entitlement_ids' => array( 'lifetime' ),
		'product_id'      => 'lifetime',
		'store'           => 'PLAY_STORE',
	),
) ) );
$rc_api->rest_revenuecat_webhook( $req_life );
ks_assert( 'lifetime' === get_user_meta( 42, 'kitchensynk_user_type', true ), 'RevenueCat: NON_RENEWING_PURCHASE sets lifetime' );

$rc_api->rest_revenuecat_webhook( $req_expire );
ks_assert( 'lifetime' === get_user_meta( 42, 'kitchensynk_user_type', true ), 'RevenueCat: EXPIRATION preserves lifetime tier' );

// 8. Legacy active Stripe user is preserved on Play EXPIRATION
update_user_meta( 99, 'kitchensynk_user_type', 'individual' );
update_user_meta( 99, 'kitchensynk_subscription_status', 'active' );
update_user_meta( 99, 'kitchensynk_stripe_subscription_id', 'sub_legacy_123' );
$req_expire_99 = new WP_REST_Request();
$req_expire_99->set_header( 'Authorization', 'Bearer rc_secret_123' );
$req_expire_99->set_body( json_encode( array(
	'event' => array(
		'type'        => 'EXPIRATION',
		'app_user_id' => '99',
	),
) ) );
$rc_api->rest_revenuecat_webhook( $req_expire_99 );
ks_assert( 'individual' === get_user_meta( 99, 'kitchensynk_user_type', true ), 'RevenueCat: EXPIRATION preserves active legacy Stripe subscription' );

putenv( 'KITCHEN_SYNK_REVENUECAT_WEBHOOK_SECRET=' );

echo "PASS: all Kitchen Synk mobile auth & RevenueCat webhook assertions succeeded.\n";
