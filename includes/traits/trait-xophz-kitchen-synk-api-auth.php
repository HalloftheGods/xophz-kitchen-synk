<?php

if ( ! defined( 'WPINC' ) ) {
	die;
}

trait Xophz_Kitchen_Synk_API_Auth {

    public function get_me( WP_REST_Request $request ) {
        $is_logged_in = is_user_logged_in();
        $user_id      = get_current_user_id();
        $current_user = wp_get_current_user();
        $base_url     = home_url( '/kitchen-synk/' );

        $tier = $is_logged_in ? ( get_user_meta( $user_id, 'kitchensynk_user_type', true ) ?: 'starter' ) : 'free';

        $user_data = array(
            'isLoggedIn' => $is_logged_in,
            'id'         => $user_id,
            'name'       => $is_logged_in ? $current_user->display_name : 'Guest User',
            'login'      => $is_logged_in ? $current_user->user_login : '',
            'email'      => $is_logged_in ? $current_user->user_email : '',
            'avatar'     => $is_logged_in ? get_avatar_url( $user_id, array( 'size' => 96 ) ) : '',
            'roles'      => $is_logged_in ? array_values( $current_user->roles ) : array(),
            'tier'       => $tier,
            'loginUrl'   => wp_login_url( $base_url ),
            'logoutUrl'  => wp_logout_url( $base_url ),
        );

        $saved_profile = $is_logged_in ? get_user_meta( $user_id, 'ks_user_profile', true ) : null;
        if ( $is_logged_in ) {
            if ( ! is_array( $saved_profile ) ) {
                $saved_profile = array();
            }
            $saved_profile['planTier'] = $tier;
            $saved_profile['isPro']    = ( $tier !== 'free' && $tier !== 'starter' );
        }

        return rest_ensure_response( array(
            'user'    => $user_data,
            'profile' => is_array( $saved_profile ) ? $saved_profile : null,
        ) );
    }

    /**
     * Public by design: this is how the app signs a visitor in. It strips CAPTCHA filters below, so
     * failed attempts are counted here instead: 30 per address and 10 per login in 15 minutes.
     */
    public function login_user( WP_REST_Request $request ) {
        $params   = (array) $request->get_json_params();
        $username = sanitize_text_field( is_string( $params['username'] ?? null ) ? $params['username'] : '' );
        $password = is_string( $params['password'] ?? null ) ? $params['password'] : '';

        if ( empty( $username ) || empty( $password ) ) {
            return new WP_Error( 'missing_credentials', 'Username/Email and Password are required.', array( 'status' => 400 ) );
        }

        $client_ip     = Kitchen_Synk_Rate_Limit::client_ip();
        $login_subject = $username;
        $wait          = max(
            Kitchen_Synk_Rate_Limit::seconds_until_free( 'login_ip', $client_ip, 30 ),
            Kitchen_Synk_Rate_Limit::seconds_until_free( 'login_user', $login_subject, 10 )
        );
        if ( $wait > 0 ) {
            return Kitchen_Synk_Rate_Limit::too_many( $wait, 'Too many failed login attempts. Please try again later.' );
        }

        if ( is_email( $username ) ) {
            $user_obj = get_user_by( 'email', $username );
            if ( $user_obj ) {
                $username = $user_obj->user_login;
            }
        }

        remove_filter( 'authenticate', 'wp_authenticate_application_password', 20 );
        
        // Dynamically strip any CAPTCHA/Turnstile checks from the authenticate and wp_authenticate_user filters
        global $wp_filter;
        $filters_to_clean = array( 'authenticate', 'wp_authenticate_user' );
        foreach ( $filters_to_clean as $filter_name ) {
            if ( isset( $wp_filter[ $filter_name ] ) ) {
                foreach ( $wp_filter[ $filter_name ]->callbacks as $priority => $callbacks ) {
                    foreach ( $callbacks as $id => $callback ) {
                        $is_captcha = false;
                        if ( is_array( $callback['function'] ) ) {
                            $class_name  = is_object( $callback['function'][0] ) ? get_class( $callback['function'][0] ) : ( is_string( $callback['function'][0] ) ? $callback['function'][0] : '' );
                            $method_name = is_string( $callback['function'][1] ) ? $callback['function'][1] : '';
                            
                            if ( stripos( $class_name, 'turnstile' ) !== false || stripos( $class_name, 'captcha' ) !== false || stripos( $class_name, 'wp_defender' ) !== false ) {
                                $is_captcha = true;
                            }
                            if ( stripos( $method_name, 'turnstile' ) !== false || stripos( $method_name, 'captcha' ) !== false ) {
                                $is_captcha = true;
                            }
                        } elseif ( is_string( $callback['function'] ) ) {
                            if ( stripos( $callback['function'], 'turnstile' ) !== false || stripos( $callback['function'], 'captcha' ) !== false ) {
                                $is_captcha = true;
                            }
                        }
                        
                        if ( $is_captcha ) {
                            remove_filter( $filter_name, $callback['function'], $priority );
                        }
                    }
                }
            }
        }

        $creds = array(
            'user_login'    => $username,
            'user_password' => $password,
            'remember'      => true,
        );

        $user = wp_signon( $creds, is_ssl() );

        if ( is_wp_error( $user ) ) {
            Kitchen_Synk_Rate_Limit::record( 'login_ip', $client_ip, 15 * MINUTE_IN_SECONDS );
            Kitchen_Synk_Rate_Limit::record( 'login_user', $login_subject, 15 * MINUTE_IN_SECONDS );
            $raw_message   = wp_strip_all_tags( $user->get_error_message() );
            $clean_message = trim( (string) preg_replace( '/\s*Lost your password\?\s*$/i', '', $raw_message ) );
            return new WP_Error( 'login_failed', $clean_message ?: 'Invalid username or password.', array( 'status' => 401 ) );
        }

        Kitchen_Synk_Rate_Limit::clear( 'login_user', $login_subject );
        return $this->build_authenticated_response( $user );
    }

    protected function build_authenticated_response( WP_User $user, string $message = '' ) {
        wp_set_current_user( $user->ID );
        wp_set_auth_cookie( $user->ID, true );

        $nonce    = wp_create_nonce( 'wp_rest' );
        $base_url = function_exists( 'xophz_kitchen_synk_get_base_url' ) ? xophz_kitchen_synk_get_base_url() : home_url( '/kitchen-synk/' );
        $tier     = get_user_meta( $user->ID, 'kitchensynk_user_type', true ) ?: 'starter';

        $user_data = array(
            'isLoggedIn' => true,
            'id'         => $user->ID,
            'name'       => $user->display_name,
            'login'      => $user->user_login,
            'email'      => $user->user_email,
            'avatar'     => get_avatar_url( $user->ID, array( 'size' => 96 ) ),
            'roles'      => array_values( $user->roles ),
            'tier'       => $tier,
            'loginUrl'   => wp_login_url( $base_url ),
            'logoutUrl'  => wp_logout_url( $base_url ),
        );

        $saved_profile = get_user_meta( $user->ID, 'ks_user_profile', true );
        if ( ! is_array( $saved_profile ) ) {
            $saved_profile = array();
        }
        $saved_profile['planTier'] = $tier;
        $saved_profile['isPro']    = ( $tier !== 'free' && $tier !== 'starter' );

        $payload = array(
            'success' => true,
            'nonce'   => $nonce,
            'token'   => Kitchen_Synk_Mobile_Auth::issue_token( (int) $user->ID ),
            'user'    => $user_data,
            'profile' => is_array( $saved_profile ) ? $saved_profile : null,
        );

        if ( '' !== $message ) {
            $payload['message'] = $message;
        }

        return rest_ensure_response( $payload );
    }

    public function logout_user( WP_REST_Request $request ) {
        Kitchen_Synk_Mobile_Auth::revoke_current_request_token();
        wp_logout();
        return rest_ensure_response( array( 'success' => true ) );
    }

    /**
     * Public by design: plain sign-up, no email check. It creates an account, so one address (IP)
     * can only make a few per hour (the same counter as register-and-checkout). The caller never
     * picks a plan: every new account starts on 'starter', and a paid plan comes only from a
     * Stripe payment or a referral reward.
     */
    public function register_user( WP_REST_Request $request ) {
        $limited = Kitchen_Synk_Rate_Limit::hit( 'register_ip', Kitchen_Synk_Rate_Limit::client_ip(), 20, HOUR_IN_SECONDS, 'Too many sign-up attempts from this network. Please try again later.' );
        if ( is_wp_error( $limited ) ) {
            return $limited;
        }

        $params   = (array) $request->get_json_params();
        $username = sanitize_user( is_string( $params['username'] ?? null ) ? $params['username'] : '' );
        $email    = sanitize_email( is_string( $params['email'] ?? null ) ? $params['email'] : '' );
        $password = is_string( $params['password'] ?? null ) ? $params['password'] : '';
        $tier     = 'starter';

        if ( empty( $username ) || empty( $email ) || empty( $password ) ) {
            return new WP_Error( 'missing_fields', 'Username, Email, and Password are required.', array( 'status' => 400 ) );
        }

        if ( username_exists( $username ) ) {
            return new WP_Error( 'username_exists', 'Username already registered.', array( 'status' => 400 ) );
        }

        if ( email_exists( $email ) ) {
            return new WP_Error( 'email_exists', 'Email address already registered.', array( 'status' => 400 ) );
        }

        if ( class_exists( 'Xophz_Compass_Age_Gate' ) ) {
            $age_check = Xophz_Compass_Age_Gate::validate_request( $request );
            if ( is_wp_error( $age_check ) ) {
                return $age_check;
            }
        } else {
            $params = $request->get_json_params();
            if ( ! is_array( $params ) || empty( $params ) ) {
                $params = $request->get_params();
            }
            $year  = (int) ( $params['birth_year'] ?? $params['birthYear'] ?? 0 );
            $month = (int) ( $params['birth_month'] ?? $params['birthMonth'] ?? 0 );
            $now_y = (int) gmdate( 'Y' );
            $now_m = (int) gmdate( 'n' );
            $now_d = (int) gmdate( 'j' );
            if ( $year < 1900 || $year > $now_y || $month < 1 || $month > 12 ) {
                return new WP_Error( 'age_gate_required', 'Please enter your date of birth to continue.', array( 'status' => 400, 'requires_age_gate' => true ) );
            }
            $last_day = (int) gmdate( 't', gmmktime( 0, 0, 0, $month, 1, $year ) );
            $age      = $now_y - $year - ( ( $now_m < $month || ( $now_m === $month && $now_d < $last_day ) ) ? 1 : 0 );
            if ( $age < 13 ) {
                return new WP_Error( 'age_gate_ineligible', 'We are unable to complete registration at this time.', array( 'status' => 403, 'ineligible' => true ) );
            }
        }

        $user_id = wp_create_user( $username, $password, $email );
        if ( ! is_wp_error( $user_id ) ) {
            if ( class_exists( 'Xophz_Compass_Age_Gate' ) ) {
                Xophz_Compass_Age_Gate::record_verification( (int) $user_id );
            } else {
                update_user_meta( $user_id, '_xophz_age_verified_at', gmdate( 'c' ) );
                update_user_meta( $user_id, '_xophz_age_verified_min', 13 );
            }
        }

        if ( is_wp_error( $user_id ) ) {
            return new WP_Error( 'registration_failed', $user_id->get_error_message(), array( 'status' => 400 ) );
        }

        update_user_meta( $user_id, 'kitchensynk_user_type', $tier );

        $user = get_user_by( 'id', $user_id );
        wp_set_current_user( $user->ID );
        wp_set_auth_cookie( $user->ID, true );

        $nonce    = wp_create_nonce( 'wp_rest' );
        $base_url = home_url( '/kitchen-synk/' );

        $user_data = array(
            'isLoggedIn' => true,
            'id'         => $user->ID,
            'name'       => $user->display_name,
            'login'      => $user->user_login,
            'email'      => $user->user_email,
            'avatar'     => get_avatar_url( $user->ID, array( 'size' => 96 ) ),
            'roles'      => array_values( $user->roles ),
            'tier'       => $tier,
            'loginUrl'   => wp_login_url( $base_url ),
            'logoutUrl'  => wp_logout_url( $base_url ),
        );

        return rest_ensure_response( array(
            'success' => true,
            'nonce'   => $nonce,
            'user'    => $user_data,
        ) );
    }

    public function update_profile( WP_REST_Request $request ) {
        $user_id = get_current_user_id();
        if ( ! $user_id ) {
            return new WP_Error( 'not_logged_in', 'Must be logged in to update profile', array( 'status' => 401 ) );
        }

        $params  = (array) $request->get_json_params();
        $profile = $params['profile'] ?? null;

        if ( ! is_array( $profile ) ) {
            return new WP_Error( 'invalid_data', 'Invalid profile payload', array( 'status' => 400 ) );
        }

        // The plan comes from a payment, a referral reward or an admin, never from the browser, so
        // a planTier or isPro sent here is dropped. get_me() adds the real values back on every read.
        unset( $profile['planTier'], $profile['isPro'] );

        if ( strlen( (string) wp_json_encode( $profile ) ) > 64 * KB_IN_BYTES ) {
            return new WP_Error( 'payload_too_large', 'Profile is too large.', array( 'status' => 413 ) );
        }

        update_user_meta( $user_id, 'ks_user_profile', $profile );

        return rest_ensure_response( array(
            'success' => true,
            'profile' => $profile,
        ) );
    }
}
