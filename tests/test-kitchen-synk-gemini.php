<?php
/**
 * Unit tests for Kitchen_Synk_Gemini multi-model failover, timeout budgeting, and error classification.
 * Run: php wp-content/plugins/xophz-kitchen-synk/tests/test-kitchen-synk-gemini.php
 */

if ( 'cli' !== PHP_SAPI ) {
	http_response_code( 403 );
	exit( 1 );
}

if ( ! defined( 'WPINC' ) ) {
	define( 'WPINC', 'wp-includes' );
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

function is_wp_error( $thing ) {
	return $thing instanceof WP_Error;
}

function wp_json_encode( $data ) {
	return json_encode( $data );
}

function wp_remote_retrieve_response_code( $response ) {
	return isset( $response['response']['code'] ) ? (int) $response['response']['code'] : 0;
}

function wp_remote_retrieve_body( $response ) {
	return isset( $response['body'] ) ? (string) $response['body'] : '';
}

function apply_filters( $hook, $value ) {
	return $value;
}

$GLOBALS['ks_test_connector_model'] = '';

function wp_get_connectors() {
	return array(
		'google' => array(
			'options' => array(
				'model' => array(
					'setting_name' => 'connectors_google_model',
				),
			),
		),
	);
}

function get_option( $name, $default = '' ) {
	if ( 'connectors_google_model' === $name ) {
		return $GLOBALS['ks_test_connector_model'];
	}
	return $default;
}

require_once __DIR__ . '/../includes/class-kitchen-synk-gemini.php';

function ks_assert( $condition, $message ) {
	if ( ! $condition ) {
		fwrite( STDERR, "FAIL: {$message}\n" );
		exit( 1 );
	}
}

function ks_http_response( $code, $payload ) {
	return array(
		'response' => array( 'code' => $code ),
		'body'     => json_encode( $payload ),
	);
}

function ks_json_text_response( $text ) {
	return ks_http_response(
		200,
		array(
			'candidates' => array(
				array(
					'content' => array(
						'parts' => array(
							array( 'text' => $text ),
						),
					),
				),
			),
		)
	);
}

$base_body = array(
	'contents' => array(
		array( 'parts' => array( array( 'text' => 'Generate recipes' ) ) ),
	),
);

// 1. 503 high demand on gemini-3.6-flash fails over to gemini-3.5-flash-lite.
$calls_1 = array();
$res_1   = Kitchen_Synk_Gemini::generate_json(
	'test-key',
	$base_body,
	array(
		'transport' => function( $url ) use ( &$calls_1 ) {
			$calls_1[] = $url;
			if ( false !== strpos( $url, 'gemini-3.6-flash' ) ) {
				return ks_http_response( 503, array( 'error' => array( 'message' => 'This model is currently experiencing high demand. Spikes in demand are usually temporary. Please try again later.' ) ) );
			}
			return ks_json_text_response( '[{"title":"Miso Soup"}]' );
		},
	)
);
ks_assert( ! is_wp_error( $res_1 ), 'Test 1: expected array result' );
ks_assert( 'gemini-3.5-flash-lite' === $res_1['model'], 'Test 1: expected gemini-3.5-flash-lite fallback' );
ks_assert( 'Miso Soup' === $res_1['json'][0]['title'], 'Test 1: expected decoded recipe title' );
ks_assert( 2 === count( $calls_1 ), 'Test 1: expected 2 attempts' );

// 2. cURL error 28 timeout on gemini-3.6-flash fails over to gemini-3.5-flash-lite.
$res_2 = Kitchen_Synk_Gemini::generate_json(
	'test-key',
	$base_body,
	array(
		'transport' => function( $url ) {
			if ( false !== strpos( $url, 'gemini-3.6-flash' ) ) {
				return new WP_Error( 'http_request_failed', 'cURL error 28: Operation timed out after 22001 milliseconds with 0 bytes received' );
			}
			return ks_json_text_response( '[{"title":"Veggie Bowl"}]' );
		},
	)
);
ks_assert( ! is_wp_error( $res_2 ), 'Test 2: expected timeout failover success' );
ks_assert( 'gemini-3.5-flash-lite' === $res_2['model'], 'Test 2: expected gemini-3.5-flash-lite' );

// 3. 503 on first, 429 on second fails over to gemini-3.8-flash.
$calls_3 = array();
$res_3   = Kitchen_Synk_Gemini::generate_json(
	'test-key',
	$base_body,
	array(
		'transport' => function( $url ) use ( &$calls_3 ) {
			$calls_3[] = $url;
			if ( false !== strpos( $url, 'gemini-3.6-flash' ) ) {
				return ks_http_response( 503, array( 'error' => array( 'message' => 'High demand' ) ) );
			}
			if ( false !== strpos( $url, 'gemini-3.5-flash-lite' ) ) {
				return ks_http_response( 429, array( 'error' => array( 'message' => 'Resource exhausted' ) ) );
			}
			return ks_json_text_response( '[{"title":"Garlic Pasta"}]' );
		},
	)
);
ks_assert( ! is_wp_error( $res_3 ), 'Test 3: expected third model recovery' );
ks_assert( 'gemini-3.8-flash' === $res_3['model'], 'Test 3: expected gemini-3.8-flash' );
ks_assert( 3 === count( $calls_3 ), 'Test 3: expected 3 attempts' );

// 4. All 3 models fail (503, cURL 28, 503) returns 503 gemini_overloaded with all 3 real errors.
$res_4 = Kitchen_Synk_Gemini::generate_json(
	'test-key',
	$base_body,
	array(
		'transport' => function( $url ) {
			if ( false !== strpos( $url, 'gemini-3.5-flash-lite' ) ) {
				return new WP_Error( 'http_request_failed', 'cURL error 28: Operation timed out' );
			}
			return ks_http_response( 503, array( 'error' => array( 'message' => 'This model is currently experiencing high demand.' ) ) );
		},
	)
);
ks_assert( is_wp_error( $res_4 ), 'Test 4: expected WP_Error' );
ks_assert( 'gemini_overloaded' === $res_4->get_error_code(), 'Test 4: expected gemini_overloaded code' );
ks_assert( 503 === $res_4->get_error_data()['status'], 'Test 4: expected 503 status' );
ks_assert( false !== strpos( $res_4->get_error_message(), 'gemini-3.6-flash' ), 'Test 4: expected 3.6 error in message' );
ks_assert( false !== strpos( $res_4->get_error_message(), 'gemini-3.5-flash-lite' ), 'Test 4: expected 3.5-lite error in message' );
ks_assert( false !== strpos( $res_4->get_error_message(), 'gemini-3.8-flash' ), 'Test 4: expected 3.8 error in message' );

// 5. All 3 models time out returns 504 gemini_timeout.
$res_5 = Kitchen_Synk_Gemini::generate_json(
	'test-key',
	$base_body,
	array(
		'transport' => function() {
			return new WP_Error( 'http_request_failed', 'cURL error 28: Operation timed out after 22000 milliseconds' );
		},
	)
);
ks_assert( is_wp_error( $res_5 ), 'Test 5: expected WP_Error' );
ks_assert( 'gemini_timeout' === $res_5->get_error_code(), 'Test 5: expected gemini_timeout' );
ks_assert( 504 === $res_5->get_error_data()['status'], 'Test 5: expected 504 status' );

// 6. Auth/key errors (400 API key not valid and 403) stop immediately after 1 attempt.
$calls_6a = 0;
$res_6a   = Kitchen_Synk_Gemini::generate_json(
	'bad-key',
	$base_body,
	array(
		'transport' => function() use ( &$calls_6a ) {
			$calls_6a++;
			return ks_http_response( 400, array( 'error' => array( 'message' => 'API key not valid. Please pass a valid API key.' ) ) );
		},
	)
);
ks_assert( is_wp_error( $res_6a ), 'Test 6a: expected WP_Error' );
ks_assert( 1 === $calls_6a, 'Test 6a: expected immediate stop after 1 attempt' );
ks_assert( 400 === $res_6a->get_error_data()['status'], 'Test 6a: expected 400 status' );

$calls_6b = 0;
$res_6b   = Kitchen_Synk_Gemini::generate_json(
	'bad-key',
	$base_body,
	array(
		'transport' => function() use ( &$calls_6b ) {
			$calls_6b++;
			return ks_http_response( 403, array( 'error' => array( 'message' => 'Permission denied for project' ) ) );
		},
	)
);
ks_assert( is_wp_error( $res_6b ), 'Test 6b: expected WP_Error' );
ks_assert( 1 === $calls_6b, 'Test 6b: expected immediate stop on 403' );
ks_assert( 403 === $res_6b->get_error_data()['status'], 'Test 6b: expected 403 status' );

// 7. 400 schema error retries same model without responseSchema and succeeds.
$calls_7     = 0;
$schema_body = array(
	'contents'         => $base_body['contents'],
	'generationConfig' => array(
		'responseMimeType' => 'application/json',
		'responseSchema'   => array(
			'type'       => 'OBJECT',
			'properties' => array(),
		),
	),
);
$res_7 = Kitchen_Synk_Gemini::generate_json(
	'test-key',
	$schema_body,
	array(
		'transport' => function( $url, $args ) use ( &$calls_7 ) {
			$calls_7++;
			$decoded = json_decode( $args['body'], true );
			if ( isset( $decoded['generationConfig']['responseSchema'] ) ) {
				return ks_http_response( 400, array( 'error' => array( 'message' => '* GenerateContentRequest.generation_config.response_schema.properties: should be non-empty for OBJECT type' ) ) );
			}
			return ks_json_text_response( '[{"title":"Schema Recovered"}]' );
		},
	)
);
ks_assert( ! is_wp_error( $res_7 ), 'Test 7: expected schema strip recovery' );
ks_assert( 2 === $calls_7, 'Test 7: expected 2 calls on same model' );
ks_assert( 'gemini-3.6-flash' === $res_7['model'], 'Test 7: expected same primary model' );
ks_assert( 'Schema Recovered' === $res_7['json'][0]['title'], 'Test 7: expected parsed title' );

// 8. Gemini 3 thinking response skips thought=true part and decodes second text part.
$res_8 = Kitchen_Synk_Gemini::generate_json(
	'test-key',
	$base_body,
	array(
		'transport' => function() {
			return ks_http_response(
				200,
				array(
					'candidates' => array(
						array(
							'content' => array(
								'parts' => array(
									array(
										'thought' => true,
										'text'    => 'Thinking about what to cook...',
									),
									array(
										'text' => "```json\n[{\"title\":\"Tofu Stir Fry\"}]\n```",
									),
								),
							),
						),
					),
				)
			);
		},
	)
);
ks_assert( ! is_wp_error( $res_8 ), 'Test 8: expected success with thought part' );
ks_assert( 'Tofu Stir Fry' === $res_8['json'][0]['title'], 'Test 8: expected decoded JSON ignoring thought part' );

// 9. Retired models are rejected and replaced by default primary model.
ks_assert( true === Kitchen_Synk_Gemini::is_retired_model( 'gemini-2.5-flash' ), 'Test 9: 2.5-flash retired' );
ks_assert( true === Kitchen_Synk_Gemini::is_retired_model( 'gemini-2.0-flash' ), 'Test 9: 2.0-flash retired' );
ks_assert( true === Kitchen_Synk_Gemini::is_retired_model( 'gemini-1.5-pro' ), 'Test 9: 1.5-pro retired' );
ks_assert( false === Kitchen_Synk_Gemini::is_retired_model( 'gemini-3.6-flash' ), 'Test 9: 3.6-flash active' );
$GLOBALS['ks_test_connector_model'] = 'gemini-2.5-flash';
ks_assert( 'gemini-3.6-flash' === Kitchen_Synk_Gemini::get_primary_model(), 'Test 9: retired option falls back to 3.6-flash' );
ks_assert( ! in_array( 'gemini-2.5-flash', Kitchen_Synk_Gemini::get_model_chain(), true ), 'Test 9: chain excludes retired model' );
$GLOBALS['ks_test_connector_model'] = '';

// 10. Wall-clock budget exhaustion via fake clock stops additional attempts.
$fake_now = 1000.0;
$calls_10 = 0;
$res_10   = Kitchen_Synk_Gemini::generate_json(
	'test-key',
	$base_body,
	array(
		'budget_seconds' => 30,
		'clock'          => function() use ( &$fake_now ) {
			return $fake_now;
		},
		'transport'      => function() use ( &$fake_now, &$calls_10 ) {
			$calls_10++;
			$fake_now += 25.0; // Only 5s left (< MIN_ATTEMPT_TIMEOUT = 8)
			return ks_http_response( 503, array( 'error' => array( 'message' => 'Overloaded' ) ) );
		},
	)
);
ks_assert( is_wp_error( $res_10 ), 'Test 10: expected WP_Error when budget exhausted' );
ks_assert( 1 === $calls_10, 'Test 10: expected loop to stop after budget drops below 8s' );

// 11. generate_image skips 503 primary and extracts base64 inlineData from fallback model.
$img_payload = base64_encode( 'FAKE_JPEG_BYTES_OK' );
$res_11      = Kitchen_Synk_Gemini::generate_image(
	'test-key',
	$base_body,
	array(
		'transport' => function( $url ) use ( $img_payload ) {
			if ( false !== strpos( $url, 'gemini-3.6-flash' ) ) {
				return ks_http_response( 503, array( 'error' => array( 'message' => 'Busy' ) ) );
			}
			return ks_http_response(
				200,
				array(
					'candidates' => array(
						array(
							'content' => array(
								'parts' => array(
									array( 'thought' => true, 'text' => 'Rendering plate...' ),
									array( 'inlineData' => array( 'mimeType' => 'image/jpeg', 'data' => $img_payload ) ),
								),
							),
						),
					),
				)
			);
		},
	)
);
ks_assert( ! is_wp_error( $res_11 ), 'Test 11: expected image recovery on fallback' );
ks_assert( 'gemini-3.8-flash' === $res_11['model'], 'Test 11: expected gemini-3.8-flash image model' );
ks_assert( 'FAKE_JPEG_BYTES_OK' === $res_11['image_bytes'], 'Test 11: expected decoded image bytes' );

echo "OK: All 11 Kitchen_Synk_Gemini assertions passed.\n";
