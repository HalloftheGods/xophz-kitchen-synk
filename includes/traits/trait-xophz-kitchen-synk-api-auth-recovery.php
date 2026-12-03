<?php

if ( ! defined( 'WPINC' ) ) {
	die;
}

trait Xophz_Kitchen_Synk_API_Auth_Recovery {

    /**
     * Public by design: sends a one-time 6-digit sign-in code to the user's email on file.
     * Rate limited per IP and per target identifier, with neutral responses to prevent enumeration.
     */
    public function send_login_otp( WP_REST_Request $request ) {
        $limited = Kitchen_Synk_Rate_Limit::hit(
            'login_otp_ip',
            Kitchen_Synk_Rate_Limit::client_ip(),
            15,
            HOUR_IN_SECONDS,
            'Too many sign-in code requests from this network. Please try again later.'
        );
        if ( is_wp_error( $limited ) ) {
            return $limited;
        }

        $identifier = $this->extract_identifier_param( $request );
        if ( '' === $identifier ) {
            return new WP_Error( 'missing_identifier', 'Please enter your email address or username.', array( 'status' => 400 ) );
        }

        $limited = Kitchen_Synk_Rate_Limit::hit(
            'login_otp_target',
            strtolower( $identifier ),
            5,
            HOUR_IN_SECONDS,
            'Too many sign-in codes requested for this account. Please try again later.'
        );
        if ( is_wp_error( $limited ) ) {
            return $limited;
        }

        $user = $this->resolve_user_by_identifier( $identifier );
        if ( $user ) {
            $otp     = $this->issue_user_otp( $user, 'ks_login_otp_' );
            $subject = 'Kitchen Synk Sign-In Code';
            $body    = "Your Kitchen Synk sign-in code is: {$otp}\n\nThis code expires in 15 minutes. If you did not request this code, you can ignore this email.";
            wp_mail( $user->user_email, $subject, $body );
        }

        return rest_ensure_response( array(
            'success' => true,
            'message' => 'If an account matches that email or username, a 6-digit sign-in code has been sent.',
        ) );
    }

    /**
     * Public by design: verifies a passwordless 6-digit email sign-in code and establishes a session.
     */
    public function verify_login_otp( WP_REST_Request $request ) {
        $limited = Kitchen_Synk_Rate_Limit::hit(
            'login_otp_verify_ip',
            Kitchen_Synk_Rate_Limit::client_ip(),
            30,
            15 * MINUTE_IN_SECONDS,
            'Too many verification attempts. Please try again later.'
        );
        if ( is_wp_error( $limited ) ) {
            return $limited;
        }

        $params     = (array) $request->get_json_params();
        $identifier = $this->extract_identifier_param( $request );
        $raw_code   = $params['code'] ?? $params['otp'] ?? '';
        $code       = sanitize_text_field( trim( is_string( $raw_code ) ? $raw_code : '' ) );

        if ( '' === $identifier || 1 !== preg_match( '/^\d{6}$/', $code ) ) {
            return new WP_Error( 'invalid_code', 'Please enter the 6-digit verification code.', array( 'status' => 400 ) );
        }

        $user = $this->resolve_user_by_identifier( $identifier );
        if ( ! $user ) {
            return new WP_Error( 'invalid_code', 'Invalid or expired verification code.', array( 'status' => 400 ) );
        }

        $verified = $this->verify_and_consume_user_otp( $user, 'ks_login_otp_', $code );
        if ( is_wp_error( $verified ) ) {
            return $verified;
        }

        Kitchen_Synk_Rate_Limit::clear( 'login_user', $user->user_login );
        Kitchen_Synk_Rate_Limit::clear( 'login_user', $user->user_email );

        return $this->build_authenticated_response( $user );
    }

    /**
     * Public by design: sends a one-time 6-digit password reset code to the user's email on file.
     * Rate limited per IP and per target identifier, with neutral responses to prevent enumeration.
     */
    public function send_password_reset_otp( WP_REST_Request $request ) {
        $limited = Kitchen_Synk_Rate_Limit::hit(
            'pw_reset_ip',
            Kitchen_Synk_Rate_Limit::client_ip(),
            15,
            HOUR_IN_SECONDS,
            'Too many password reset requests from this network. Please try again later.'
        );
        if ( is_wp_error( $limited ) ) {
            return $limited;
        }

        $identifier = $this->extract_identifier_param( $request );
        if ( '' === $identifier ) {
            return new WP_Error( 'missing_identifier', 'Please enter your email address or username.', array( 'status' => 400 ) );
        }

        $limited = Kitchen_Synk_Rate_Limit::hit(
            'pw_reset_target',
            strtolower( $identifier ),
            5,
            HOUR_IN_SECONDS,
            'Too many password reset requests for this account. Please try again later.'
        );
        if ( is_wp_error( $limited ) ) {
            return $limited;
        }

        $user = $this->resolve_user_by_identifier( $identifier );
        if ( $user ) {
            $otp     = $this->issue_user_otp( $user, 'ks_pw_reset_' );
            $subject = 'Kitchen Synk Password Reset Code';
            $body    = "Your Kitchen Synk password reset code is: {$otp}\n\nThis code expires in 15 minutes. Enter this code in Kitchen Synk to set a new password. If you did not request a password reset, you can ignore this email.";
            wp_mail( $user->user_email, $subject, $body );
        }

        return rest_ensure_response( array(
            'success' => true,
            'message' => 'If an account matches that email or username, a 6-digit password reset code has been sent.',
        ) );
    }

    /**
     * Public by design: verifies a 6-digit password reset code, updates the user's password, and logs them in.
     */
    public function confirm_password_reset( WP_REST_Request $request ) {
        $limited = Kitchen_Synk_Rate_Limit::hit(
            'pw_reset_confirm_ip',
            Kitchen_Synk_Rate_Limit::client_ip(),
            20,
            15 * MINUTE_IN_SECONDS,
            'Too many password reset attempts. Please try again later.'
        );
        if ( is_wp_error( $limited ) ) {
            return $limited;
        }

        $params     = (array) $request->get_json_params();
        $identifier = $this->extract_identifier_param( $request );
        $raw_code   = $params['code'] ?? $params['otp'] ?? '';
        $code       = sanitize_text_field( trim( is_string( $raw_code ) ? $raw_code : '' ) );
        $password   = is_string( $params['password'] ?? null ) ? $params['password'] : '';

        if ( '' === $identifier || 1 !== preg_match( '/^\d{6}$/', $code ) ) {
            return new WP_Error( 'invalid_code', 'Please enter the 6-digit reset code.', array( 'status' => 400 ) );
        }

        if ( strlen( $password ) < 8 || strlen( $password ) > 256 ) {
            return new WP_Error( 'weak_password', 'Password must be between 8 and 256 characters.', array( 'status' => 400 ) );
        }

        $user = $this->resolve_user_by_identifier( $identifier );
        if ( ! $user ) {
            return new WP_Error( 'invalid_code', 'Invalid or expired reset code.', array( 'status' => 400 ) );
        }

        $verified = $this->verify_and_consume_user_otp( $user, 'ks_pw_reset_', $code );
        if ( is_wp_error( $verified ) ) {
            return $verified;
        }

        wp_set_password( $password, $user->ID );
        $fresh_user = get_user_by( 'id', $user->ID );
        if ( ! ( $fresh_user instanceof WP_User ) ) {
            return new WP_Error( 'reset_failed', 'Unable to load updated user account.', array( 'status' => 500 ) );
        }

        Kitchen_Synk_Rate_Limit::clear( 'login_user', $fresh_user->user_login );
        Kitchen_Synk_Rate_Limit::clear( 'login_user', $fresh_user->user_email );

        return $this->build_authenticated_response( $fresh_user, 'Password reset successfully.' );
    }

    private function extract_identifier_param( WP_REST_Request $request ): string {
        $params     = (array) $request->get_json_params();
        $raw        = $params['identifier'] ?? $params['email'] ?? $params['username'] ?? '';
        $normalized = is_string( $raw ) ? trim( $raw ) : '';
        return sanitize_text_field( $normalized );
    }

    private function resolve_user_by_identifier( string $identifier ): ?WP_User {
        $identifier = trim( $identifier );
        if ( '' === $identifier ) {
            return null;
        }

        $user = is_email( $identifier )
            ? get_user_by( 'email', $identifier )
            : get_user_by( 'login', $identifier );

        if ( ! $user && is_email( $identifier ) ) {
            $user = get_user_by( 'login', $identifier );
        }

        return ( $user instanceof WP_User ) ? $user : null;
    }

    private function otp_transient_key( string $prefix, int $user_id ): string {
        return $prefix . md5( (string) $user_id );
    }

    private function issue_user_otp( WP_User $user, string $prefix ): string {
        $otp = sprintf( '%06d', random_int( 100000, 999999 ) );
        set_transient(
            $this->otp_transient_key( $prefix, (int) $user->ID ),
            array(
                'code_hash' => hash_hmac( 'sha256', $otp, wp_salt( 'auth' ) ),
                'user_id'   => (int) $user->ID,
                'attempts'  => 0,
                'expires'   => time() + 15 * MINUTE_IN_SECONDS,
            ),
            15 * MINUTE_IN_SECONDS
        );
        return $otp;
    }

    private function verify_and_consume_user_otp( WP_User $user, string $prefix, string $code ) {
        $key    = $this->otp_transient_key( $prefix, (int) $user->ID );
        $stored = get_transient( $key );

        $is_valid_shape = is_array( $stored )
            && ! empty( $stored['code_hash'] )
            && (int) ( $stored['user_id'] ?? 0 ) === (int) $user->ID
            && time() <= (int) ( $stored['expires'] ?? 0 );

        if ( ! $is_valid_shape ) {
            delete_transient( $key );
            return new WP_Error( 'invalid_code', 'Invalid or expired verification code.', array( 'status' => 400 ) );
        }

        $candidate_hash = hash_hmac( 'sha256', $code, wp_salt( 'auth' ) );
        if ( ! hash_equals( (string) $stored['code_hash'], $candidate_hash ) ) {
            $attempts = (int) ( $stored['attempts'] ?? 0 ) + 1;
            if ( $attempts >= 5 ) {
                delete_transient( $key );
            } else {
                $stored['attempts'] = $attempts;
                $remaining          = (int) $stored['expires'] - time();
                set_transient( $key, $stored, max( 60, $remaining ) );
            }
            return new WP_Error( 'invalid_code', 'Invalid or expired verification code.', array( 'status' => 400 ) );
        }

        delete_transient( $key );
        return true;
    }
}
