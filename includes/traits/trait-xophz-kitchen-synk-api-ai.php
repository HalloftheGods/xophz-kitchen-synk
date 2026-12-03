<?php

if ( ! defined( 'WPINC' ) ) {
	die;
}

trait Xophz_Kitchen_Synk_API_AI {

    private function get_api_key() {
        return Kitchen_Synk_Connectors::gemini_key();
    }

    private function get_gemini_model() {
        return Kitchen_Synk_Gemini::get_primary_model();
    }

    public function generate_recipes( WP_REST_Request $request ) {
        $api_key = $this->get_api_key();
        if ( empty( $api_key ) ) {
            return new WP_Error( 'no_api_key', 'Gemini API key is not configured. Add the Google key under Settings > Connectors.', array( 'status' => 500 ) );
        }

        $params = $request->get_json_params();
        $items = $params['items'] ?? array();
        $dietary = $params['dietaryPreferences'] ?? array();
        $maxPrep = $params['maxPrepTime'] ?? 45;
        $custom = $params['customRequest'] ?? '';
        $profile = $params['userProfile'] ?? array();

        $raw_names = array_map(function($i) {
            return is_array($i) && isset($i['name']) ? trim($i['name']) : (is_string($i) ? trim($i) : '');
        }, $items);
        $item_names = array_values( array_unique( array_filter( $raw_names ) ) );

        $user_id = get_current_user_id();

        // Check 4-hour transient cache for identical request payload
        $cache_payload = array(
            'items'   => $item_names,
            'dietary' => $dietary,
            'maxPrep' => $maxPrep,
            'custom'  => $custom,
        );
        $cache_key = 'ks_recipes_' . md5( wp_json_encode( $cache_payload ) );
        $cached_recipes = get_transient( $cache_key );

        if ( ! empty( $cached_recipes ) && is_array( $cached_recipes ) ) {
            $quota_info = $this->get_user_quota_info( $user_id );
            return rest_ensure_response( array(
                'recipes' => $cached_recipes,
                'cached'  => true,
                'quota'   => $quota_info,
            ) );
        }

        // Check server-enforced daily tier quota availability without decrementing until Gemini succeeds,
        // then check the per-user hourly allowance.
        $quota_check = $this->check_ai_quota_available( $user_id );
        if ( is_wp_error( $quota_check ) ) {
            return $quota_check;
        }

        $allowance = Kitchen_Synk_AI_Gate::consume_allowance();
        if ( is_wp_error( $allowance ) ) {
            return $allowance;
        }

        // Get past suggestions for context
        $history_args = array(
            'post_type'      => 'ks_suggested_meal',
            'posts_per_page' => 10,
            'post_status'    => 'publish',
            'author'         => $user_id,
        );
        $past_posts = get_posts( $history_args );
        $past_titles = array();
        foreach ( $past_posts as $p ) {
            $past_titles[] = $p->post_title;
        }

        $prompt = "You are a zero-waste culinary AI expert named Xophz-COMPASS. Generate 5 to 6 unique recipes, including a mix of full meals, snacks, and drinks.\n";
        $prompt .= "Available Inventory: " . json_encode($items) . "\n";
        $prompt .= "Dietary Preferences: " . implode(', ', $dietary) . "\n";
        $prompt .= "Max Prep Time: {$maxPrep} minutes\n";
        if ( ! empty( $custom ) ) {
            $prompt .= "Custom Request: {$custom}\n";
        }
        if ( ! empty( $past_titles ) ) {
            $prompt .= "DO NOT suggest these recipes again (already suggested): " . implode(', ', $past_titles) . "\n";
        }
        $prompt .= "CRITICAL: The 'usedExpiringItems' and 'otherUsedItems' MUST EXACTLY match the names provided in 'Available Inventory'. Do not hallucinate items the user does not have. If an item is needed but not in inventory, put it in 'missingIngredients'.\n";
        $prompt .= "Return ONLY a valid JSON array of recipe objects matching the required schema (id, title, description, prepTime, cookTime, difficulty, usedExpiringItems, otherUsedItems, missingIngredients, instructions, dietaryTags, caloriesPerServing, servings, wasteSavingTip, usedIngredientAmounts).\n";

        $use_item_enum = ! empty( $item_names ) && count( $item_names ) <= 40;
        $inventory_item_schema = $use_item_enum
            ? array( 'type' => 'string', 'enum' => $item_names )
            : array( 'type' => 'string' );

        $schema = array(
            'type' => 'array',
            'items' => array(
                'type' => 'object',
                'properties' => array(
                    'id' => array('type' => 'string'),
                    'title' => array('type' => 'string'),
                    'description' => array('type' => 'string'),
                    'prepTime' => array('type' => 'string'),
                    'cookTime' => array('type' => 'string'),
                    'difficulty' => array('type' => 'string', 'enum' => array('Easy', 'Medium', 'Advanced')),
                    'usedExpiringItems' => array(
                        'type' => 'array',
                        'items' => $inventory_item_schema
                    ),
                    'otherUsedItems' => array(
                        'type' => 'array',
                        'items' => $inventory_item_schema
                    ),
                    'missingIngredients' => array(
                        'type' => 'array',
                        'items' => array(
                            'type' => 'object',
                            'properties' => array(
                                'name' => array('type' => 'string'),
                                'amount' => array('type' => 'string'),
                            )
                        )
                    ),
                    'instructions' => array('type' => 'array', 'items' => array('type' => 'string')),
                    'dietaryTags' => array('type' => 'array', 'items' => array('type' => 'string')),
                    'caloriesPerServing' => array('type' => 'integer'),
                    'servings' => array('type' => 'integer'),
                    'wasteSavingTip' => array('type' => 'string'),
                    'usedIngredientAmounts' => array(
                        'type' => 'object',
                        'description' => 'Key-value map of used ingredient name to required amount string (e.g. {"Milk": "1 cup"})'
                    )
                ),
                'required' => array('id', 'title', 'description', 'prepTime', 'cookTime', 'difficulty', 'usedExpiringItems', 'otherUsedItems', 'missingIngredients', 'instructions', 'dietaryTags', 'caloriesPerServing', 'servings', 'wasteSavingTip')
            )
        );

        $body = array(
            'contents' => array(
                array( 'parts' => array( array( 'text' => $prompt ) ) )
            ),
            'generationConfig' => array(
                'responseMimeType' => 'application/json',
                'responseSchema' => $schema
            )
        );

        $gemini_res = Kitchen_Synk_Gemini::generate_json(
            $api_key,
            $body,
            array(
                'budget_seconds'  => 55,
                'attempt_timeout' => 22,
            )
        );

        if ( is_wp_error( $gemini_res ) ) {
            return $gemini_res;
        }

        $recipes = $gemini_res['json'];
        if ( isset( $recipes['recipes'] ) && is_array( $recipes['recipes'] ) ) {
            $recipes = $recipes['recipes'];
        }

        if ( ! is_array( $recipes ) || empty( $recipes ) ) {
            return new WP_Error( 'json_parse_error', 'AI returned no valid recipes. Please try again.', array( 'status' => 502 ) );
        }

        $user_id = get_current_user_id();

        // Auto-save as suggested meals and verify hallucinations
        foreach ( $recipes as &$r ) {
            $used_expiring = $r['usedExpiringItems'] ?? array();
            $other_used = $r['otherUsedItems'] ?? array();
            
            // Validate against inventory
            $valid_expiring = array();
            $valid_other = array();
            $missing = $r['missingIngredients'] ?? array();

            foreach ( $used_expiring as $item ) {
                if ( in_array( $item, $item_names ) ) {
                    $valid_expiring[] = $item;
                } else if ( ! empty( $item ) ) {
                    $missing[] = array( 'name' => $item, 'amount' => 'To taste' );
                }
            }
            foreach ( $other_used as $item ) {
                if ( in_array( $item, $item_names ) ) {
                    $valid_other[] = $item;
                } else if ( ! empty( $item ) ) {
                    $missing[] = array( 'name' => $item, 'amount' => 'To taste' );
                }
            }

            $r['usedExpiringItems'] = $valid_expiring;
            $r['otherUsedItems'] = $valid_other;
            $r['missingIngredients'] = $missing;

            $post_id = wp_insert_post( array(
                'post_title'   => sanitize_text_field( $r['title'] ),
                'post_content' => wp_kses_post( $r['description'] ),
                'post_status'  => 'publish',
                'post_author'  => $user_id,
                'post_type'    => 'ks_suggested_meal',
            ) );

            if ( $post_id && ! is_wp_error( $post_id ) ) {
                update_post_meta( $post_id, 'prepTime', sanitize_text_field( $r['prepTime'] ) );
                update_post_meta( $post_id, 'cookTime', sanitize_text_field( $r['cookTime'] ) );
                update_post_meta( $post_id, 'difficulty', sanitize_text_field( $r['difficulty'] ) );
                update_post_meta( $post_id, 'caloriesPerServing', intval( $r['caloriesPerServing'] ) );
                update_post_meta( $post_id, 'servings', intval( $r['servings'] ) );
                update_post_meta( $post_id, 'wasteSavingTip', sanitize_text_field( $r['wasteSavingTip'] ) );

                update_post_meta( $post_id, 'instructions', $r['instructions'] );
                update_post_meta( $post_id, 'missingIngredients', $r['missingIngredients'] );
                update_post_meta( $post_id, 'dietaryTags', $r['dietaryTags'] );
                update_post_meta( $post_id, 'usedExpiringItems', $r['usedExpiringItems'] );
                update_post_meta( $post_id, 'otherUsedItems', $r['otherUsedItems'] );
                
                // assign a real ID based on the post ID
                $r['id'] = 'suggested_' . $post_id;
            }
        }

        // Save generated recipes to 4-hour transient cache and count daily quota only on success.
        set_transient( $cache_key, $recipes, 4 * HOUR_IN_SECONDS );
        $quota_res = $this->increment_ai_quota( $user_id );

        return rest_ensure_response( array(
            'recipes' => $recipes,
            'cached'  => false,
            'model'   => $gemini_res['model'],
            'quota'   => is_array( $quota_res ) ? $quota_res : $this->get_user_quota_info( $user_id ),
        ) );
    }

    private function generate_fallback_recipes( $items, $dietary = array(), $maxPrep = 45, $custom = '', $profile = array() ) {
        $item_names = array();
        foreach ( (array) $items as $i ) {
            if ( is_string( $i ) && ! empty( trim( $i ) ) ) {
                $item_names[] = trim( $i );
            } else if ( is_array( $i ) && ! empty( $i['name'] ) ) {
                $item_names[] = trim( $i['name'] );
            }
        }
        $item_names = array_values( array_unique( array_filter( $item_names ) ) );

        $expiring_names = array();
        foreach ( (array) $items as $i ) {
            if ( is_array( $i ) && isset( $i['daysLeft'] ) && $i['daysLeft'] <= 3 && ! empty( $i['name'] ) ) {
                $expiring_names[] = trim( $i['name'] );
            }
        }
        $expiring_names = array_values( array_unique( array_filter( $expiring_names ) ) );
        $other_names = array_values( array_diff( $item_names, $expiring_names ) );

        return array(
            array(
                'id'                 => 'fallback_' . time() . '_1',
                'title'              => 'Quick ' . ( ! empty( $expiring_names ) ? $expiring_names[0] : 'Kitchen' ) . ' Skillet Fry',
                'description'        => 'A fast, delicious skillet fry using your available inventory ingredients (' . implode( ', ', array_slice( $item_names, 0, 3 ) ) . ').',
                'prepTime'           => '10 mins',
                'cookTime'           => '15 mins',
                'difficulty'         => 'Easy',
                'caloriesPerServing' => 380,
                'servings'           => 2,
                'wasteSavingTip'     => 'Uses up items close to expiration for zero food waste.',
                'instructions'       => array(
                    'Prep all available ingredients into uniform bite-sized pieces.',
                    'Heat 1 tbsp olive oil or butter in a skillet over medium-high heat.',
                    'Sauté aromatics first until fragrant and translucent.',
                    'Add remaining ingredients and stir-fry until tender and golden brown.',
                    'Season with salt, pepper, and herbs of choice. Serve warm!'
                ),
                'missingIngredients' => array(),
                'dietaryTags'        => array_merge( array( 'Quick', 'Easy' ), (array) $dietary ),
                'usedExpiringItems'  => $expiring_names,
                'otherUsedItems'     => $other_names
            ),
            array(
                'id'                 => 'fallback_' . time() . '_2',
                'title'              => 'Nourishing ' . ( ! empty( $other_names ) ? $other_names[0] : 'Pantry' ) . ' Harvest Bowl',
                'description'        => 'A balanced, nutrient-rich harvest bowl featuring your pantry staples and fresh greens.',
                'prepTime'           => '15 mins',
                'cookTime'           => '15 mins',
                'difficulty'         => 'Easy',
                'caloriesPerServing' => 420,
                'servings'           => 2,
                'wasteSavingTip'     => 'Great way to combine pantry staples with fresh produce.',
                'instructions'       => array(
                    'Prepare rice, grain, or greens as the bowl base.',
                    'Warm or gently sauté available vegetables and beans in a pan.',
                    'Arrange base and warm toppings neatly into serving bowls.',
                    'Drizzle with olive oil, lemon juice, or dressing of choice before serving.'
                ),
                'missingIngredients' => array(),
                'dietaryTags'        => array_merge( array( 'Healthy', 'Gluten-Free' ), (array) $dietary ),
                'usedExpiringItems'  => $expiring_names,
                'otherUsedItems'     => $other_names
            )
        );
    }

    public function generate_meal_plan( WP_REST_Request $request ) {
        $api_key = $this->get_api_key();
        if ( empty( $api_key ) ) {
            return new WP_Error( 'missing_api_key', 'Gemini API key is not configured. Add the Google key under Settings > Connectors.', array( 'status' => 400 ) );
        }

        $params   = $request->get_json_params();
        $items    = $params['items'] ?? array();
        $dietary  = $params['dietaryPreferences'] ?? array();
        $slots    = $params['slots'] ?? array('Breakfast', 'Lunch', 'Dinner', 'Snack');
        $days     = $params['days'] ?? array('Monday', 'Tuesday', 'Wednesday', 'Thursday', 'Friday', 'Saturday', 'Sunday');

        $user_id = get_current_user_id();

        // Check 6-hour transient cache for identical meal plan request
        $cache_payload = array(
            'items'   => $items,
            'dietary' => $dietary,
            'slots'   => $slots,
            'days'    => $days,
        );
        $cache_key = 'ks_plan_' . md5( wp_json_encode( $cache_payload ) );
        $cached_plan = get_transient( $cache_key );

        if ( ! empty( $cached_plan ) && is_array( $cached_plan ) ) {
            $quota_info = $this->get_user_quota_info( $user_id );
            return rest_ensure_response( array(
                'entries' => $cached_plan,
                'cached'  => true,
                'quota'   => $quota_info,
            ) );
        }

        // Check server-side daily quota availability without incrementing until Gemini succeeds,
        // then consume the per-user hourly allowance.
        $quota_check = $this->check_ai_quota_available( $user_id );
        if ( is_wp_error( $quota_check ) ) {
            return $quota_check;
        }

        $allowance = Kitchen_Synk_AI_Gate::consume_allowance();
        if ( is_wp_error( $allowance ) ) {
            return $allowance;
        }

        $prompt  = "You are a zero-waste culinary AI expert named Xophz-COMPASS. Generate a weekly meal plan.\n";
        $prompt .= "Target Days: " . implode(', ', $days) . "\n";
        $prompt .= "Target Slots: " . implode(', ', $slots) . "\n";
        $prompt .= "Available Pantry & Fridge Inventory (prioritize items expiring soonest): " . json_encode($items) . "\n";
        $prompt .= "Dietary Preferences: " . implode(', ', $dietary) . "\n";
        $prompt .= "Return ONLY a raw JSON array of meal plan objects (no markdown backticks or formatting) matching this format:\n";
        $prompt .= '[{"day": "Monday", "slot": "Breakfast", "recipe": {"id": "ai_plan_1", "title": "...", "description": "...", "prepTime": "15 mins", "cookTime": "10 mins", "difficulty": "Easy", "usedExpiringItems": [], "otherUsedItems": [], "missingIngredients": [{"name": "...", "amount": "..."}], "instructions": ["..."], "dietaryTags": ["..."], "caloriesPerServing": 350, "servings": 2, "wasteSavingTip": "..."}}]';

        $body = array(
            'contents'         => array(
                array( 'parts' => array( array( 'text' => $prompt ) ) ),
            ),
            'generationConfig' => array(
                'responseMimeType' => 'application/json',
            ),
        );

        $gemini_res = Kitchen_Synk_Gemini::generate_json(
            $api_key,
            $body,
            array(
                'budget_seconds'  => 55,
                'attempt_timeout' => 22,
            )
        );

        if ( is_wp_error( $gemini_res ) ) {
            return $gemini_res;
        }

        $entries = $gemini_res['json'];
        if ( isset( $entries['entries'] ) && is_array( $entries['entries'] ) ) {
            $entries = $entries['entries'];
        }

        if ( ! is_array( $entries ) || empty( $entries ) ) {
            return new WP_Error( 'json_parse_error', 'AI returned no valid meal plan entries. Please try again.', array( 'status' => 502 ) );
        }

        // Cache meal plan in 6-hour transient cache and increment daily quota on success.
        set_transient( $cache_key, $entries, 6 * HOUR_IN_SECONDS );
        $quota_res = $this->increment_ai_quota( $user_id );

        return rest_ensure_response( array(
            'entries' => $entries,
            'cached'  => false,
            'model'   => $gemini_res['model'],
            'quota'   => is_array( $quota_res ) ? $quota_res : $this->get_user_quota_info( $user_id ),
        ) );
    }
}
