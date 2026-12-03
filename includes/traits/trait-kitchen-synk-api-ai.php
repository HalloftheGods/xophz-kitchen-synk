<?php

if ( ! defined( 'WPINC' ) ) {
	die;
}

trait Kitchen_Synk_API_AI_Trait {

    private function get_gemini_key() {
        return Kitchen_Synk_Connectors::gemini_key();
    }

    private function get_gemini_model() {
        return Kitchen_Synk_Gemini::get_primary_model();
    }

    private function call_gemini( $contents, $schema = null ) {
        $api_key = $this->get_gemini_key();
        if ( empty( $api_key ) ) {
            return new WP_Error( 'no_api_key', 'Gemini API key is not configured. Add the Google key under Settings > Connectors.', array( 'status' => 500 ) );
        }

        // Every Gemini call through this trait (REST and the /api paths) needs a logged-in user and
        // counts against that user's hourly allowance once per logical request.
        $allowance = Kitchen_Synk_AI_Gate::consume_allowance();
        if ( is_wp_error( $allowance ) ) {
            return $allowance;
        }

        $body = array(
            'contents' => $contents,
            'generationConfig' => array(
                'responseMimeType' => 'application/json',
            ),
        );

        if ( ! empty( $schema ) ) {
            $body['generationConfig']['responseSchema'] = $schema;
        }

        $gemini_res = Kitchen_Synk_Gemini::generate_json(
            $api_key,
            $body,
            array(
                'extra_headers'   => array( 'User-Agent' => 'aistudio-build' ),
                'budget_seconds'  => 55,
                'attempt_timeout' => 22,
            )
        );

        if ( is_wp_error( $gemini_res ) ) {
            return $gemini_res;
        }

        return $gemini_res['json'];
    }

    // The daily quota (get_user_quota_info, check_and_increment_ai_quota) lives in
    // Xophz_Kitchen_Synk_API_Quota, which Kitchen_Synk_API uses alongside this trait.

    public function rest_generate_recipes( WP_REST_Request $request ) {
        $params = $request->get_json_params();
        return $this->handle_generate_recipes( $params );
    }

    public function handle_generate_recipes( $params ) {
        $items = isset( $params['items'] ) ? $params['items'] : array();
        $dietaryPreferences = isset( $params['dietaryPreferences'] ) ? $params['dietaryPreferences'] : array();
        $maxPrepTime = isset( $params['maxPrepTime'] ) ? $params['maxPrepTime'] : null;
        $mealType = isset( $params['mealType'] ) ? $params['mealType'] : null;
        $customRequest = isset( $params['customRequest'] ) ? $params['customRequest'] : '';
        $userProfile = isset( $params['userProfile'] ) ? $params['userProfile'] : null;
        $existingRecipes = isset( $params['existingRecipes'] ) ? $params['existingRecipes'] : array();

        if ( empty( $items ) || ! is_array( $items ) ) {
            return new WP_REST_Response( array( 'error' => 'No inventory items provided for recipe creation' ), 400 );
        }

        $user_id     = get_current_user_id();
        $quota_check = $this->check_ai_quota_available( $user_id );
        if ( is_wp_error( $quota_check ) ) {
            return $quota_check;
        }

        $itemSummaryLines = array();
        foreach ( $items as $i ) {
            $name = isset( $i['name'] ) ? $i['name'] : 'Item';
            $qty = isset( $i['quantity'] ) ? $i['quantity'] : 'some';
            $days = isset( $i['daysLeft'] ) ? $i['daysLeft'] : 10;
            $expFlag = ( $days <= 3 ) ? ' 🚨 EXPIRING SOON!' : '';
            $itemSummaryLines[] = "- {$name} ({$qty}, expires in {$days} days{$expFlag})";
        }
        $itemSummary = implode( "\n", $itemSummaryLines );

        $diabeticSection = '';
        if ( ! empty( $userProfile['isDiabetic'] ) ) {
            $type = isset( $userProfile['diabeticType'] ) ? $userProfile['diabeticType'] : 'Diabetic Care';
            $maxCarbs = isset( $userProfile['maxCarbsPerMeal'] ) ? $userProfile['maxCarbsPerMeal'] : 35;
            $diabeticSection = "\n🚨 DIABETIC PROFILE ACTIVE ({$type}):\n- User target: Keep meals low-glycemic index (GI < 55) and net carbs under {$maxCarbs}g per serving.\n- Avoid added sugars, refined white flour/rice, and high-GI carbohydrates. Prioritize fiber, healthy fats, and lean proteins.";
        }

        $prefSection = ( ! empty( $dietaryPreferences ) && is_array( $dietaryPreferences ) ) ? 'User Dietary Preferences: ' . implode( ', ', $dietaryPreferences ) : '';
        $prepSection = $maxPrepTime ? "Max Preparation Time: {$maxPrepTime} minutes" : '';
        $mealSection = $mealType ? "Desired Meal Type: {$mealType}" : '';
        $customSection = $customRequest ? "Special Request: \"{$customRequest}\"" : '';
        $excludeSection = ( ! empty( $existingRecipes ) && is_array( $existingRecipes ) ) ? 'DO NOT suggest or repeat any of the following existing/previously generated recipe titles: ' . implode( ', ', $existingRecipes ) : '';

        $prompt = "You are an elite culinary chef and zero-waste food consultant specializing in clinical nutrition and diabetic-friendly cooking.
The user has the following items in their refrigerator and pantry:

{$itemSummary}
{$diabeticSection}
{$prefSection}
{$prepSection}
{$mealSection}
{$customSection}

CRITICAL DIRECTIVES FOR RECIPE GENERATION:
1. HIGHEST PRIORITY: You MUST create recipes that incorporate as many EXPIRING SOON items (expiring in <= 3 days) as possible to prevent food waste!
2. Create 5 to 6 distinct, appetizing, diverse recipes covering all meal categories (including Breakfast, Lunch, Dinner, and Quick Snacks/Appetizers) so the user has options for every meal planner slot. Ensure appropriate tags like 'Breakfast', 'Lunch', 'Dinner', or 'Snack' AND the specific Cuisine style (e.g. 'Italian', 'Mexican', 'Japanese', 'American') are included in dietaryTags.
3. If Diabetic profile is enabled, mark recipes clearly with \"Diabetic Friendly\", \"Low GI\", or \"Keto\" tags and ensure they don't cause blood sugar spikes.
4. While most recipes should prioritize existing inventory, YOU MUST INCLUDE at least 1-2 aspirational recipes that require ENTIRELY NEW ingredients not currently in the user's inventory to inspire new grocery purchases and meals. List these missing ingredients clearly.
5. Calculate a wasteSavingTip highlighting how much money or food this recipe saves.
6. {$excludeSection}
7. MANDATORY QUANTITY REQUIREMENT: Provide the exact required measurement/amount (e.g. '2 cups', '1 tbsp', '200g') for every item used in the recipe. Include a usedIngredientAmounts object mapping each used item name to its required amount.";

        $contents = array(
            array(
                'parts' => array(
                    array( 'text' => $prompt ),
                ),
            ),
        );

        $item_names = array_map(function($i) { return is_array($i) && isset($i['name']) ? trim($i['name']) : (is_string($i) ? trim($i) : ''); }, $items);
        $item_names = array_values( array_unique( array_filter( $item_names ) ) );
        if ( empty( $item_names ) ) {
            $item_names = array( '' );
        }

        $use_item_enum = ! empty( $item_names ) && count( $item_names ) <= 40 && array( '' ) !== $item_names;
        $inventory_item_schema = $use_item_enum
            ? array( 'type' => 'STRING', 'enum' => $item_names )
            : array( 'type' => 'STRING' );

        $schema = array(
            'type'       => 'OBJECT',
            'properties' => array(
                'recipes' => array(
                    'type'  => 'ARRAY',
                    'items' => array(
                        'type'       => 'OBJECT',
                        'properties' => array(
                            'id'                 => array( 'type' => 'STRING' ),
                            'title'              => array( 'type' => 'STRING' ),
                            'description'        => array( 'type' => 'STRING' ),
                            'prepTime'           => array( 'type' => 'STRING' ),
                            'cookTime'           => array( 'type' => 'STRING' ),
                            'difficulty'         => array( 'type' => 'STRING', 'enum' => array('Easy', 'Medium', 'Advanced') ),
                            'usedExpiringItems'  => array(
                                'type'  => 'ARRAY',
                                'items' => $inventory_item_schema,
                            ),
                            'otherUsedItems'     => array(
                                'type'  => 'ARRAY',
                                'items' => $inventory_item_schema,
                            ),
                            'missingIngredients' => array(
                                'type'  => 'ARRAY',
                                'items' => array(
                                    'type'       => 'OBJECT',
                                    'properties' => array(
                                        'name'     => array( 'type' => 'STRING' ),
                                        'amount'   => array( 'type' => 'STRING' ),
                                        'category' => array( 'type' => 'STRING' ),
                                    ),
                                    'required'   => array( 'name', 'amount' ),
                                ),
                            ),
                            'instructions'       => array(
                                'type'  => 'ARRAY',
                                'items' => array( 'type' => 'STRING' ),
                            ),
                            'dietaryTags'        => array(
                                'type'  => 'ARRAY',
                                'items' => array( 'type' => 'STRING' ),
                            ),
                            'caloriesPerServing' => array( 'type' => 'INTEGER' ),
                            'servings'           => array( 'type' => 'INTEGER' ),
                            'wasteSavingTip'     => array( 'type' => 'STRING' ),
                            'usedIngredientAmounts' => array(
                                'type'       => 'OBJECT',
                                'description' => 'Key-value map of used ingredient name to required amount string',
                            ),
                        ),
                        'required'   => array( 'id', 'title', 'description', 'prepTime', 'cookTime', 'difficulty', 'usedExpiringItems', 'otherUsedItems', 'missingIngredients', 'instructions', 'dietaryTags', 'caloriesPerServing', 'servings', 'wasteSavingTip' ),
                    ),
                ),
            ),
            'required'   => array( 'recipes' ),
        );

        $result = $this->call_gemini( $contents, $schema );
        if ( is_wp_error( $result ) ) {
            $err_data = $result->get_error_data();
            $status   = ( is_array( $err_data ) && ! empty( $err_data['status'] ) ) ? (int) $err_data['status'] : 500;
            return new WP_REST_Response( array( 'error' => $result->get_error_message(), 'code' => $result->get_error_code() ), $status );
        }

        $recipes = isset( $result['recipes'] ) ? $result['recipes'] : ( is_array( $result ) ? $result : array() );
        if ( isset( $recipes['title'] ) ) {
            $recipes = array( $recipes );
        }
        if ( empty( $recipes ) || ! is_array( $recipes ) ) {
            return new WP_REST_Response( array( 'error' => 'AI returned no valid recipes. Please try again.', 'code' => 'json_parse_error' ), 502 );
        }

        // Backend validation for hallucinations and unique ID generation
        foreach ( $recipes as &$r ) {
            $r['id'] = 'recipe-ks-' . wp_generate_uuid4();
            $used_expiring = $r['usedExpiringItems'] ?? array();
            $other_used = $r['otherUsedItems'] ?? array();
            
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
        }

        $quota_res = $this->increment_ai_quota( $user_id );

        return new WP_REST_Response(
            array(
                'recipes' => $recipes,
                'quota'   => is_array( $quota_res ) ? $quota_res : $this->get_user_quota_info( $user_id ),
            ),
            200
        );
    }
}
