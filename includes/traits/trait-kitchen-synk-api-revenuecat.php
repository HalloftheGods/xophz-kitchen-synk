<?php

if ( ! defined( 'WPINC' ) ) {
	die;
}

/**
 * RevenueCat webhook receiver for Google Play / App Store subscriptions and one-time purchases.
 * Synchronizes entitlements into the same user meta schema used by Stripe.
 */
trait Kitchen_Synk_API_RevenueCat_Trait {

	/**
	 * Receives RevenueCat webhook events with Bearer secret verification.
	 *
	 * @param WP_REST_Request $request Incoming REST request.
	 * @return WP_REST_Response|WP_Error
	 */
	public function rest_revenuecat_webhook( WP_REST_Request $request ) {
		$expected_secret = Kitchen_Synk_Connectors::revenuecat_webhook_secret();
		if ( '' === $expected_secret ) {
			return new WP_Error(
				'revenuecat_unconfigured',
				'RevenueCat webhook secret is not configured.',
				array( 'status' => 503 )
			);
		}

		$auth_header = trim( (string) $request->get_header( 'authorization' ) );
		if ( '' === $auth_header && isset( $_SERVER['HTTP_AUTHORIZATION'] ) ) {
			$auth_header = trim( (string) $_SERVER['HTTP_AUTHORIZATION'] );
		}

		$provided_secret = $auth_header;
		if ( 0 === stripos( $auth_header, 'Bearer ' ) ) {
			$provided_secret = trim( substr( $auth_header, 7 ) );
		}

		if ( '' === $provided_secret || ! hash_equals( $expected_secret, $provided_secret ) ) {
			return new WP_Error(
				'invalid_webhook_auth',
				'Invalid RevenueCat webhook authorization.',
				array( 'status' => 401 )
			);
		}

		$payload = json_decode( (string) $request->get_body(), true );
		if ( ! is_array( $payload ) || ! isset( $payload['event'] ) || ! is_array( $payload['event'] ) ) {
			return new WP_Error(
				'invalid_payload',
				'Invalid RevenueCat webhook JSON payload.',
				array( 'status' => 400 )
			);
		}

		$event      = $payload['event'];
		$event_type = strtoupper( trim( (string) ( $event['type'] ?? '' ) ) );

		if ( '' === $event_type ) {
			return new WP_Error( 'invalid_payload', 'Missing RevenueCat event type.', array( 'status' => 400 ) );
		}

		if ( 'TEST' === $event_type ) {
			return rest_ensure_response(
				array(
					'received' => true,
					'test'     => true,
				)
			);
		}

		$user_id = $this->resolve_revenuecat_user_id( $event );
		if ( $user_id <= 0 ) {
			return rest_ensure_response(
				array(
					'received' => true,
					'ignored'  => 'user_not_found',
				)
			);
		}

		$tier          = $this->resolve_revenuecat_tier( $event );
		$app_user_id   = sanitize_text_field( (string) ( $event['app_user_id'] ?? '' ) );
		$product_id    = sanitize_text_field( (string) ( $event['product_id'] ?? '' ) );
		$store         = sanitize_text_field( (string) ( $event['store'] ?? '' ) );
		$grant_events  = array(
			'INITIAL_PURCHASE',
			'RENEWAL',
			'PRODUCT_CHANGE',
			'UNCANCELLATION',
			'NON_RENEWING_PURCHASE',
			'SUBSCRIPTION_EXTENDED',
			'TRANSFER',
		);

		if ( in_array( $event_type, $grant_events, true ) ) {
			update_user_meta( $user_id, 'kitchensynk_user_type', $tier );
			update_user_meta( $user_id, 'kitchensynk_subscription_status', 'active' );
			update_user_meta( $user_id, 'kitchensynk_billing_provider', 'revenuecat' );
			update_user_meta( $user_id, 'kitchensynk_rc_app_user_id', $app_user_id );
			update_user_meta( $user_id, 'kitchensynk_rc_product_id', $product_id );
			update_user_meta( $user_id, 'kitchensynk_rc_store', $store );

			$this->sync_revenuecat_profile_tier( $user_id, $tier );

			if ( class_exists( 'Xophz_Compass_Golden_Keys_API' ) ) {
				Xophz_Compass_Golden_Keys_API::generate_license_key( $user_id, $tier );
			}

			return rest_ensure_response(
				array(
					'received'   => true,
					'event_type' => $event_type,
					'user_id'    => $user_id,
					'tier'       => $tier,
				)
			);
		}

		if ( 'CANCELLATION' === $event_type ) {
			update_user_meta( $user_id, 'kitchensynk_subscription_status', 'cancelling' );
			$current_tier = (string) ( get_user_meta( $user_id, 'kitchensynk_user_type', true ) ?: $tier );

			return rest_ensure_response(
				array(
					'received'   => true,
					'event_type' => $event_type,
					'user_id'    => $user_id,
					'tier'       => $current_tier,
				)
			);
		}

		if ( 'BILLING_ISSUE' === $event_type ) {
			update_user_meta( $user_id, 'kitchensynk_subscription_status', 'past_due' );
			$current_tier = (string) ( get_user_meta( $user_id, 'kitchensynk_user_type', true ) ?: $tier );

			return rest_ensure_response(
				array(
					'received'   => true,
					'event_type' => $event_type,
					'user_id'    => $user_id,
					'tier'       => $current_tier,
				)
			);
		}

		if ( 'EXPIRATION' === $event_type || 'SUBSCRIPTION_PAUSED' === $event_type ) {
			$current_tier     = (string) get_user_meta( $user_id, 'kitchensynk_user_type', true );
			$billing_provider = (string) get_user_meta( $user_id, 'kitchensynk_billing_provider', true );
			$sub_status       = (string) get_user_meta( $user_id, 'kitchensynk_subscription_status', true );
			$stripe_sub_id    = (string) get_user_meta( $user_id, 'kitchensynk_stripe_subscription_id', true );
			$is_active_stripe = ( 'active' === $sub_status ) && ( 'stripe' === $billing_provider || ( '' === $billing_provider && '' !== $stripe_sub_id ) );
			$preserve_tier    = ( 'lifetime' === $current_tier ) || $is_active_stripe;

			if ( ! $preserve_tier ) {
				update_user_meta( $user_id, 'kitchensynk_user_type', 'starter' );
				update_user_meta( $user_id, 'kitchensynk_subscription_status', 'expired' );
				$this->sync_revenuecat_profile_tier( $user_id, 'starter' );
				$current_tier = 'starter';
			}

			return rest_ensure_response(
				array(
					'received'   => true,
					'event_type' => $event_type,
					'user_id'    => $user_id,
					'tier'       => '' !== $current_tier ? $current_tier : 'starter',
				)
			);
		}

		$current_tier = (string) ( get_user_meta( $user_id, 'kitchensynk_user_type', true ) ?: 'starter' );

		return rest_ensure_response(
			array(
				'received'   => true,
				'event_type' => $event_type,
				'user_id'    => $user_id,
				'tier'       => $current_tier,
			)
		);
	}

	/**
	 * Resolves a WordPress user ID from RevenueCat app_user_id, aliases, or subscriber email.
	 */
	private function resolve_revenuecat_user_id( array $event ): int {
		$candidates = array();

		if ( ! empty( $event['app_user_id'] ) ) {
			$candidates[] = $event['app_user_id'];
		}
		if ( ! empty( $event['original_app_user_id'] ) ) {
			$candidates[] = $event['original_app_user_id'];
		}
		if ( isset( $event['aliases'] ) && is_array( $event['aliases'] ) ) {
			foreach ( $event['aliases'] as $alias ) {
				$candidates[] = $alias;
			}
		}

		foreach ( $candidates as $candidate ) {
			if ( is_numeric( $candidate ) ) {
				$uid = intval( $candidate );
				if ( $uid > 0 && get_userdata( $uid ) ) {
					return $uid;
				}
			}
		}

		$email = '';
		if (
			isset( $event['subscriber_attributes']['$email']['value'] ) &&
			is_string( $event['subscriber_attributes']['$email']['value'] )
		) {
			$email = trim( $event['subscriber_attributes']['$email']['value'] );
		}

		if ( '' !== $email ) {
			$user = get_user_by( 'email', $email );
			if ( $user && isset( $user->ID ) ) {
				return (int) $user->ID;
			}
		}

		return 0;
	}

	/**
	 * Maps RevenueCat entitlement and product identifiers to Kitchen Synk plan tiers.
	 * Priority: lifetime > family > individual.
	 */
	private function resolve_revenuecat_tier( array $event ): string {
		$tokens = array();

		if ( isset( $event['entitlement_ids'] ) && is_array( $event['entitlement_ids'] ) ) {
			foreach ( $event['entitlement_ids'] as $entitlement ) {
				$tokens[] = strtolower( (string) $entitlement );
			}
		}
		if ( ! empty( $event['entitlement_id'] ) ) {
			$tokens[] = strtolower( (string) $event['entitlement_id'] );
		}
		if ( ! empty( $event['product_id'] ) ) {
			$tokens[] = strtolower( (string) $event['product_id'] );
		}

		$haystack = implode( ' ', $tokens );

		if ( false !== strpos( $haystack, 'lifetime' ) || false !== strpos( $haystack, 'life' ) ) {
			return 'lifetime';
		}
		if ( false !== strpos( $haystack, 'family' ) ) {
			return 'family';
		}
		if ( false !== strpos( $haystack, 'individual' ) || false !== strpos( $haystack, 'pro' ) ) {
			return 'individual';
		}

		return 'individual';
	}

	private function sync_revenuecat_profile_tier( int $user_id, string $tier ): void {
		$existing_profile = get_user_meta( $user_id, 'ks_user_profile', true );
		if ( ! is_array( $existing_profile ) ) {
			$existing_profile = array();
		}
		$existing_profile['planTier'] = $tier;
		$existing_profile['isPro']    = ( 'free' !== $tier && 'starter' !== $tier );
		update_user_meta( $user_id, 'ks_user_profile', $existing_profile );
	}
}
