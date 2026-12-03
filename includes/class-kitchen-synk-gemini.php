<?php
/**
 * Centralized Gemini HTTP client with retired-model guards, multi-model failover,
 * thinking-part safe extraction, and wall-clock timeout budgeting.
 *
 * @package Xophz_Kitchen_Synk
 */

if ( ! defined( 'WPINC' ) ) {
	die;
}

class Kitchen_Synk_Gemini {

	const DEFAULT_MODEL           = 'gemini-3.6-flash';
	const DEFAULT_BUDGET_SECONDS  = 55;
	const DEFAULT_ATTEMPT_TIMEOUT = 22;
	const LITE_ATTEMPT_TIMEOUT    = 18;
	const MIN_ATTEMPT_TIMEOUT     = 8;

	/**
	 * Distinct text/JSON/vision serving pools in priority order.
	 * Excludes gemini-3.5-flash because Google aliases it to gemini-3.6-flash.
	 */
	const DEFAULT_TEXT_FALLBACKS = array(
		'gemini-3.6-flash',
		'gemini-3.5-flash-lite',
		'gemini-3.8-flash',
	);

	const DEFAULT_IMAGE_MODELS = array(
		'gemini-3.6-flash',
		'gemini-3.8-flash',
	);

	const RETIRED_PREFIXES = array(
		'gemini-1.0',
		'gemini-1.5',
		'gemini-2.0',
		'gemini-2.5',
	);

	public static function is_retired_model( $model ) {
		if ( ! is_string( $model ) ) {
			return true;
		}
		$normalized = strtolower( trim( $model ) );
		if ( '' === $normalized ) {
			return true;
		}
		foreach ( self::RETIRED_PREFIXES as $prefix ) {
			if ( 0 === strpos( $normalized, $prefix ) ) {
				return true;
			}
		}
		return false;
	}

	public static function get_primary_model() {
		$configured = '';
		if ( function_exists( 'wp_get_connectors' ) && function_exists( 'get_option' ) ) {
			$connectors = wp_get_connectors();
			if ( ! empty( $connectors['google']['options']['model']['setting_name'] ) ) {
				$configured = (string) get_option( $connectors['google']['options']['model']['setting_name'], '' );
			}
		}

		$configured = trim( $configured );
		if ( ! self::is_retired_model( $configured ) ) {
			return $configured;
		}

		return self::DEFAULT_MODEL;
	}

	public static function get_model_chain( $purpose = 'text' ) {
		$primary = self::get_primary_model();

		if ( 'image' === $purpose ) {
			$models = array();
			if ( false === stripos( $primary, 'lite' ) ) {
				$models[] = $primary;
			}
			$models = array_merge( $models, self::DEFAULT_IMAGE_MODELS );
			if ( function_exists( 'apply_filters' ) ) {
				$models = apply_filters( 'xophz_kitchen_synk_gemini_image_models', $models );
			}
		} else {
			$models = array_merge( array( $primary ), self::DEFAULT_TEXT_FALLBACKS );
			if ( function_exists( 'apply_filters' ) ) {
				$models = apply_filters( 'xophz_kitchen_synk_gemini_models', $models );
			}
		}

		return self::normalize_model_list( $models, $purpose );
	}

	private static function normalize_model_list( $models, $purpose = 'text' ) {
		$clean = array();
		if ( is_array( $models ) ) {
			foreach ( $models as $model ) {
				if ( is_string( $model ) ) {
					$trimmed = trim( $model );
					if ( '' !== $trimmed && ! self::is_retired_model( $trimmed ) && ! in_array( $trimmed, $clean, true ) ) {
						$clean[] = $trimmed;
					}
				}
			}
		}
		if ( empty( $clean ) ) {
			return ( 'image' === $purpose ) ? self::DEFAULT_IMAGE_MODELS : self::DEFAULT_TEXT_FALLBACKS;
		}
		return $clean;
	}

	public static function is_auth_error( $status, $message ) {
		$code = (int) $status;
		if ( 401 === $code || 403 === $code ) {
			return true;
		}
		if ( 400 === $code && '' !== $message ) {
			return 1 === preg_match( '/api[ _]?key|api_key_invalid|permission denied|unauthenticated|billing/i', $message );
		}
		return false;
	}

	public static function is_schema_error( $status, $message ) {
		if ( 400 !== (int) $status || self::is_auth_error( $status, $message ) ) {
			return false;
		}
		return 1 === preg_match( '/schema|should be non-empty|too many states|nesting depth|enum|responseSchema|response_schema/i', $message );
	}

	public static function is_retryable_status( $status ) {
		$code = (int) $status;
		return 404 === $code || 408 === $code || 429 === $code || $code >= 500;
	}

	public static function extract_response_text( $payload ) {
		if ( ! is_array( $payload ) || empty( $payload['candidates'][0]['content']['parts'] ) || ! is_array( $payload['candidates'][0]['content']['parts'] ) ) {
			return '';
		}

		$chunks = array();
		foreach ( $payload['candidates'][0]['content']['parts'] as $part ) {
			if ( ! is_array( $part ) || ! empty( $part['thought'] ) ) {
				continue;
			}
			if ( isset( $part['text'] ) && is_string( $part['text'] ) && '' !== trim( $part['text'] ) ) {
				$chunks[] = $part['text'];
			}
		}

		return trim( implode( "\n", $chunks ) );
	}

	public static function extract_response_image_bytes( $payload ) {
		if ( ! is_array( $payload ) || empty( $payload['candidates'][0]['content']['parts'] ) || ! is_array( $payload['candidates'][0]['content']['parts'] ) ) {
			return false;
		}

		foreach ( $payload['candidates'][0]['content']['parts'] as $part ) {
			if ( ! empty( $part['inlineData']['data'] ) && is_string( $part['inlineData']['data'] ) ) {
				$decoded = base64_decode( $part['inlineData']['data'], true );
				if ( false !== $decoded && '' !== $decoded ) {
					return $decoded;
				}
			}
		}

		return false;
	}

	public static function decode_json_text( $raw_text ) {
		if ( ! is_string( $raw_text ) || '' === trim( $raw_text ) ) {
			return null;
		}

		$clean = preg_replace( '/```json/i', '', $raw_text );
		$clean = preg_replace( '/```/', '', (string) $clean );
		$clean = trim( (string) $clean );

		$decoded = json_decode( $clean, true );
		if ( JSON_ERROR_NONE === json_last_error() && is_array( $decoded ) ) {
			return $decoded;
		}

		$arr_start = strpos( $clean, '[' );
		$obj_start = strpos( $clean, '{' );
		$start     = false;
		$close_ch  = '';

		if ( false !== $arr_start && ( false === $obj_start || $arr_start < $obj_start ) ) {
			$start    = $arr_start;
			$close_ch = ']';
		} elseif ( false !== $obj_start ) {
			$start    = $obj_start;
			$close_ch = '}';
		}

		if ( false !== $start ) {
			$end = strrpos( $clean, $close_ch );
			if ( false !== $end && $end > $start ) {
				$slice   = substr( $clean, $start, $end - $start + 1 );
				$decoded = json_decode( $slice, true );
				if ( JSON_ERROR_NONE === json_last_error() && is_array( $decoded ) ) {
					return $decoded;
				}
			}
		}

		return null;
	}

	public static function generate_json( $api_key, $body, $options = array() ) {
		$options['purpose']     = 'text';
		$options['expect_json'] = true;
		return self::execute_chain( $api_key, $body, $options );
	}

	public static function generate_image( $api_key, $body, $options = array() ) {
		$options['purpose']     = 'image';
		$options['expect_json'] = false;
		return self::execute_chain( $api_key, $body, $options );
	}

	public static function execute_chain( $api_key, $body, $options = array() ) {
		if ( empty( $api_key ) || ! is_string( $api_key ) ) {
			return new WP_Error(
				'no_api_key',
				'Gemini API key is not configured. Add the Google key under Settings > Connectors.',
				array( 'status' => 500 )
			);
		}

		$purpose         = isset( $options['purpose'] ) ? (string) $options['purpose'] : 'text';
		$expect_json     = ! empty( $options['expect_json'] );
		$budget_seconds  = isset( $options['budget_seconds'] ) ? (int) $options['budget_seconds'] : self::DEFAULT_BUDGET_SECONDS;
		$attempt_timeout = isset( $options['attempt_timeout'] ) ? (int) $options['attempt_timeout'] : self::DEFAULT_ATTEMPT_TIMEOUT;
		$extra_headers   = isset( $options['extra_headers'] ) && is_array( $options['extra_headers'] ) ? $options['extra_headers'] : array();

		$transport = ( isset( $options['transport'] ) && is_callable( $options['transport'] ) )
			? $options['transport']
			: 'wp_remote_post';
		$clock = ( isset( $options['clock'] ) && is_callable( $options['clock'] ) )
			? $options['clock']
			: function() {
				return microtime( true );
			};

		$models = ! empty( $options['models'] ) && is_array( $options['models'] )
			? self::normalize_model_list( $options['models'], $purpose )
			: self::get_model_chain( $purpose );

		$headers = class_exists( 'Kitchen_Synk_Connectors' )
			? Kitchen_Synk_Connectors::gemini_headers( $api_key, $extra_headers )
			: array_merge(
				array(
					'Content-Type'   => 'application/json',
					'x-goog-api-key' => $api_key,
				),
				$extra_headers
			);

		$deadline        = (float) call_user_func( $clock ) + max( self::MIN_ATTEMPT_TIMEOUT, $budget_seconds );
		$attempts        = array();
		$models_tried    = array();
		$had_unavailable = false;
		$had_timeout     = false;
		$had_rate_limit  = false;
		$last_status     = 502;
		$last_code       = 'gemini_api_error';

		foreach ( $models as $model ) {
			$remaining = $deadline - (float) call_user_func( $clock );
			if ( ! empty( $attempts ) && $remaining < self::MIN_ATTEMPT_TIMEOUT ) {
				break;
			}

			$attempt_body   = $body;
			$schema_retried = false;

			while ( true ) {
				$now_remaining = $deadline - (float) call_user_func( $clock );
				$cap           = ( false !== stripos( $model, 'lite' ) ) ? self::LITE_ATTEMPT_TIMEOUT : $attempt_timeout;
				$timeout       = max( self::MIN_ATTEMPT_TIMEOUT, min( $cap, (int) floor( max( (float) self::MIN_ATTEMPT_TIMEOUT, $now_remaining ) ) ) );

				$models_tried[] = $model;
				$endpoint       = "https://generativelanguage.googleapis.com/v1beta/models/{$model}:generateContent";

				$res = call_user_func(
					$transport,
					$endpoint,
					array(
						'headers'     => $headers,
						'body'        => wp_json_encode( $attempt_body ),
						'method'      => 'POST',
						'data_format' => 'body',
						'timeout'     => $timeout,
					)
				);

				if ( is_wp_error( $res ) ) {
					$err_msg    = $res->get_error_message();
					$attempts[] = "Model {$model} error: {$err_msg}";
					$is_timeout = ( false !== stripos( $err_msg, 'timed out' ) || false !== stripos( $err_msg, 'curl error 28' ) );
					if ( $is_timeout ) {
						$had_timeout = true;
						$last_status = 504;
						$last_code   = 'gemini_timeout';
					} else {
						$last_status = 502;
						$last_code   = 'gemini_network_error';
					}
					break;
				}

				$http_code = (int) wp_remote_retrieve_response_code( $res );
				$raw_body  = (string) wp_remote_retrieve_body( $res );
				$parsed    = json_decode( $raw_body, true );

				if ( 200 !== $http_code ) {
					$upstream_msg = ! empty( $parsed['error']['message'] )
						? (string) $parsed['error']['message']
						: "returned status {$http_code}";
					$attempt_msg = "Model {$model} error ({$http_code}): {$upstream_msg}";

					if ( self::is_auth_error( $http_code, $upstream_msg ) ) {
						$attempts[] = $attempt_msg;
						return new WP_Error(
							'gemini_auth_error',
							$attempt_msg,
							array(
								'status'      => $http_code,
								'model'       => $model,
								'attempts'    => $attempts,
								'modelsTried' => $models_tried,
							)
						);
					}

					$can_strip_schema = ! $schema_retried
						&& isset( $attempt_body['generationConfig']['responseSchema'] )
						&& self::is_schema_error( $http_code, $upstream_msg )
						&& ( $deadline - (float) call_user_func( $clock ) ) >= self::MIN_ATTEMPT_TIMEOUT;

					if ( $can_strip_schema ) {
						unset( $attempt_body['generationConfig']['responseSchema'] );
						$schema_retried = true;
						continue;
					}

					if ( self::is_retryable_status( $http_code ) ) {
						$attempts[]  = $attempt_msg;
						$last_status = $http_code;
						if ( 503 === $http_code ) {
							$had_unavailable = true;
							$last_code       = 'gemini_overloaded';
						} elseif ( 429 === $http_code ) {
							$had_rate_limit = true;
							$last_code      = 'gemini_rate_limit';
						} elseif ( 408 === $http_code || 504 === $http_code ) {
							$had_timeout = true;
							$last_code   = 'gemini_timeout';
						} else {
							$last_code = 'gemini_api_error';
						}
						break;
					}

					$attempts[] = $attempt_msg;
					return new WP_Error(
						'gemini_api_error',
						$attempt_msg,
						array(
							'status'      => $http_code >= 400 ? $http_code : 400,
							'model'       => $model,
							'attempts'    => $attempts,
							'modelsTried' => $models_tried,
						)
					);
				}

				if ( 'image' === $purpose ) {
					$bytes = is_array( $parsed ) ? self::extract_response_image_bytes( $parsed ) : false;
					if ( false !== $bytes && '' !== $bytes ) {
						return array(
							'image_bytes' => $bytes,
							'model'       => $model,
							'attempts'    => $attempts,
						);
					}
					$attempts[]  = "Model {$model} returned no image payload";
					$last_status = 502;
					$last_code   = 'gemini_empty_image';
					break;
				}

				$text = is_array( $parsed ) ? self::extract_response_text( $parsed ) : '';
				if ( '' === $text ) {
					$attempts[]  = "Model {$model} returned an empty response";
					$last_status = 502;
					$last_code   = 'gemini_empty_response';
					break;
				}

				$decoded = null;
				if ( $expect_json ) {
					$decoded = self::decode_json_text( $text );
					if ( ! is_array( $decoded ) ) {
						$attempts[]  = "Model {$model} returned invalid JSON";
						$last_status = 502;
						$last_code   = 'json_parse_error';
						break;
					}
				}

				return array(
					'text'     => $text,
					'json'     => $decoded,
					'raw'      => $parsed,
					'model'    => $model,
					'attempts' => $attempts,
				);
			}
		}

		$final_status = $last_status >= 400 ? $last_status : 502;
		$final_code   = $last_code;

		if ( $had_unavailable ) {
			$final_status = 503;
			$final_code   = 'gemini_overloaded';
		} elseif ( $had_timeout ) {
			$final_status = 504;
			$final_code   = 'gemini_timeout';
		} elseif ( $had_rate_limit ) {
			$final_status = 429;
			$final_code   = 'gemini_rate_limit';
		}

		$error_message = ( 1 === count( $attempts ) )
			? $attempts[0]
			: ( ! empty( $attempts ) ? 'All Gemini models failed (' . implode( ' | ', $attempts ) . ')' : 'Gemini request failed.' );

		return new WP_Error(
			$final_code,
			$error_message,
			array(
				'status'      => $final_status,
				'retryAfter'  => ( 429 === $final_status ) ? 30 : 10,
				'attempts'    => $attempts,
				'modelsTried' => $models_tried,
			)
		);
	}
}
