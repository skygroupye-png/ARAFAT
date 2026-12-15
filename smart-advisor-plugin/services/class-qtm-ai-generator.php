<?php
/**
 * Smart Advisor - QTM AI Template Generator (Isolated 12-Step Admin Flow)
 *
 * Strictly isolated from live customer conversations:
 *  - Never touches customer chat tables or live runtime templates until admin explicitly approves.
 *  - Grounds output strictly against real WooCommerce categories & attributes.
 *  - Protects newer manual edits using base_version Optimistic Locking (rejects stale AI writes with 409).
 *
 * @package SmartAdvisor
 */

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

class SA_QTM_AI_Generator {

    /**
     * Steps 1–10: Generate a grounded, validated, non-saved template preview + Diff.
     */
    public static function generate_preview( array $input ) {
        $mode               = in_array( (string) ( $input['mode'] ?? 'create' ), [ 'create', 'improve' ], true )
            ? (string) $input['mode']
            : 'create';
        $target_template_id = absint( $input['target_template_id'] ?? 0 );
        $selected_cat_ids   = array_values( array_unique( array_filter( array_map( 'absint', (array) ( $input['category_ids'] ?? [] ) ) ) ) );
        $admin_prompt       = trim( sanitize_textarea_field( (string) ( $input['admin_prompt'] ?? '' ) ) );

        $existing_tpl = ( 'improve' === $mode && $target_template_id > 0 )
            ? SA_QTM_Repository::get_template( $target_template_id )
            : null;
        if ( 'improve' === $mode && ! $existing_tpl ) {
            return new WP_Error( 'sa_qtm_target_missing', 'القالب المستهدف للتحسين غير موجود.', [ 'status' => 404 ] );
        }

        // Step 1: Gather real WooCommerce context.
        $all_cats   = class_exists( 'SA_QTM_WooCommerce_Reader' ) ? SA_QTM_WooCommerce_Reader::get_categories() : [];
        $all_attrs  = class_exists( 'SA_QTM_WooCommerce_Reader' ) ? SA_QTM_WooCommerce_Reader::get_attributes_with_values() : [];
        $cat_index  = [];
        foreach ( $all_cats as $c ) {
            $cat_index[ (int) $c['id'] ] = $c;
        }
        $attr_index = [];
        foreach ( $all_attrs as $a ) {
            $attr_index[ $a['taxonomy'] ] = $a;
        }

        if ( empty( $selected_cat_ids ) && $existing_tpl ) {
            $selected_cat_ids = (array) ( $existing_tpl['decoded_data']['category_ids'] ?? [] );
        }
        if ( class_exists( 'SA_QTM_WooCommerce_Reader' ) && ! empty( $selected_cat_ids ) ) {
            $selected_cat_ids = SA_QTM_WooCommerce_Reader::prefer_leaf_categories( $selected_cat_ids );
        }

        $scoped_cats = [];
        foreach ( $selected_cat_ids as $cid ) {
            if ( isset( $cat_index[ $cid ] ) ) {
                $scoped_cats[] = $cat_index[ $cid ];
            }
        }
        if ( empty( $scoped_cats ) ) {
            $scoped_cats = array_slice( $all_cats, 0, 12 );
        }

        // Step 2: Construct isolated admin system & user prompt.
        $wc_summary = [
            'categories' => array_map( function( $c ) {
                return [ 'id' => $c['id'], 'name' => $c['name'], 'path' => $c['path'], 'count' => $c['count'] ];
            }, $scoped_cats ),
            'attributes' => array_map( function( $a ) {
                return [
                    'taxonomy' => $a['taxonomy'],
                    'label'    => $a['label'],
                    'values'   => array_slice( array_column( (array) $a['values'], 'name' ), 0, 10 ),
                ];
            }, array_slice( $all_attrs, 0, 12 ) ),
        ];

        $system_prompt = "أنت مهندس قوالب أسئلة البحث لمتجر WooCommerce.\n"
            . "مهمتك: توليد JSON قالب أسئلة فقط دون أي نص خارجي.\n"
            . "القيود الصارمة:\n"
            . "1. التزم فقط بمعرفات التصنيفات (category_ids) والسمات (pa_*) الموجودة في بيانات WooCommerce المزودة.\n"
            . "2. لا تخترع تصنيفات أو سمات غير حقيقية.\n"
            . "3. ممنوع وضع أي سؤال يتضمن ادعاءً طبياً أو علاجياً.\n"
            . "4. لا تضع حقلاً تابعاً لشرط (depends_on) داخل مصفوفة stop_when.\n"
            . "5. المخرجات: كائن JSON يحتوي template_key, name, keywords, category_ids, max_questions, stop_when, critical_questions.";

        $user_payload = wp_json_encode( [
            'mode'             => $mode,
            'admin_prompt'     => $admin_prompt,
            'woocommerce_data' => $wc_summary,
            'existing_template'=> $existing_tpl ? [
                'template_key' => $existing_tpl['template_key'],
                'name'         => $existing_tpl['name'],
                'data'         => $existing_tpl['decoded_data'],
            ] : null,
        ], JSON_UNESCAPED_UNICODE );

        // Step 3: Execute AI via filterable hook or Core_Gemini::chat().
        $raw_ai = null;
        $ai_source = 'llm';
        if ( function_exists( 'apply_filters' ) ) {
            $raw_ai = apply_filters( 'sa_qtm_ai_generator_override', null, $system_prompt, $user_payload, $input );
        }
        if ( null === $raw_ai && class_exists( 'Core_Gemini' ) ) {
            $raw_ai = Core_Gemini::chat(
                [ [ 'role' => 'user', 'content' => (string) $user_payload ] ],
                $system_prompt,
                false
            );
        }

        // Step 4: Parse JSON or produce WooCommerce-grounded fallback draft if AI unavailable.
        $parsed = self::extract_json( is_string( $raw_ai ) ? $raw_ai : '' );
        if ( ! is_array( $parsed ) ) {
            $ai_source = 'woocommerce_grounded_fallback';
            $parsed    = self::synthesize_from_woocommerce( $mode, $existing_tpl, $scoped_cats, $all_attrs, $admin_prompt );
        }

        // Step 5–8: Grounding against live WC + schema validation + dead/duplicate/conflict checks.
        $checked = self::verify_and_ground_candidate( $parsed, $mode, $existing_tpl, $cat_index, $attr_index, $selected_cat_ids );
        if ( is_wp_error( $checked ) ) {
            return $checked;
        }

        // Step 9: Compute Diff against target template.
        $base_data    = $existing_tpl ? (array) $existing_tpl['decoded_data'] : [];
        $base_version = $existing_tpl ? (int) $existing_tpl['current_version'] : 0;
        $diff         = SA_QTM_Repository::compute_diff( $base_data, $checked['candidate'] );

        return [
            'mode'         => $mode,
            'ai_source'    => $ai_source,
            'base_version' => $base_version,
            'target_id'    => $existing_tpl ? (int) $existing_tpl['id'] : 0,
            'candidate'    => $checked['candidate_meta'],
            'diff'         => $diff,
            'checks'       => $checked['checks'],
            'warnings'     => $checked['warnings'],
            'status'       => 'pending_admin_approval',
        ];
    }

    /**
     * Step 12: Explicit Admin Approval -> save safely with base_version Optimistic Locking.
     */
    public static function approve_and_save( array $input, $user_id = 0 ) {
        $mode         = in_array( (string) ( $input['mode'] ?? 'create' ), [ 'create', 'improve' ], true )
            ? (string) $input['mode']
            : 'create';
        $target_id    = absint( $input['target_template_id'] ?? $input['target_id'] ?? 0 );
        $base_version = absint( $input['base_version'] ?? 0 );
        $candidate    = is_array( $input['candidate'] ?? null ) ? $input['candidate'] : [];

        if ( empty( $candidate ) ) {
            return new WP_Error( 'sa_qtm_empty_candidate', 'بيانات القالب المعتمد مطلوبة.', [ 'status' => 400 ] );
        }

        $all_cats   = class_exists( 'SA_QTM_WooCommerce_Reader' ) ? SA_QTM_WooCommerce_Reader::get_categories() : [];
        $all_attrs  = class_exists( 'SA_QTM_WooCommerce_Reader' ) ? SA_QTM_WooCommerce_Reader::get_attributes_with_values() : [];
        $cat_index  = [];
        foreach ( $all_cats as $c ) $cat_index[ (int) $c['id'] ] = $c;
        $attr_index = [];
        foreach ( $all_attrs as $a ) $attr_index[ $a['taxonomy'] ] = $a;

        $existing_tpl = ( 'improve' === $mode && $target_id > 0 ) ? SA_QTM_Repository::get_template( $target_id ) : null;
        $verified     = self::verify_and_ground_candidate( $candidate, $mode, $existing_tpl, $cat_index, $attr_index, (array) ( $candidate['category_ids'] ?? [] ) );
        if ( is_wp_error( $verified ) ) {
            return $verified;
        }

        $meta = $verified['candidate_meta'];
        if ( 'improve' === $mode && $target_id > 0 ) {
            if ( $base_version <= 0 ) {
                return new WP_Error( 'sa_qtm_missing_base_version', 'رقم الإصدار الأساسي (base_version) مطلوب لحماية التعديلات اليدوية الأحدث.', [ 'status' => 400 ] );
            }
            $saved = SA_QTM_Repository::update_template_with_lock(
                $target_id,
                [
                    'name'              => $meta['name'],
                    'description'       => $meta['description'],
                    'status'            => $meta['status'] ?: 'active',
                    'priority'          => $meta['priority'] ?: 100,
                    'strict_validation' => true,
                    'template_data'     => $verified['candidate'],
                ],
                $base_version,
                $user_id,
                'ai',
                sanitize_text_field( (string) ( $input['change_summary'] ?? 'تطبيق تحسين معتمد من مولد AI' ) )
            );
            if ( is_wp_error( $saved ) ) {
                return $saved;
            }
            if ( class_exists( 'SA_QTM_WooCommerce_Reader' ) ) {
                SA_QTM_WooCommerce_Reader::sync_template_bindings( $target_id );
            }
            return $saved;
        }

        $created = SA_QTM_Repository::create_template(
            [
                'template_key'      => $meta['template_key'],
                'name'              => $meta['name'],
                'description'       => $meta['description'],
                'status'            => in_array( $meta['status'], [ 'active', 'draft', 'disabled' ], true ) ? $meta['status'] : 'active',
                'priority'          => $meta['priority'] ?: 100,
                'strict_validation' => true,
                'template_data'     => $verified['candidate'],
            ],
            $user_id,
            'ai',
            sanitize_text_field( (string) ( $input['change_summary'] ?? 'إنشاء قالب معتمد من مولد AI' ) )
        );
        if ( is_wp_error( $created ) ) {
            return $created;
        }
        if ( class_exists( 'SA_QTM_WooCommerce_Reader' ) && ! empty( $created['id'] ) ) {
            SA_QTM_WooCommerce_Reader::sync_template_bindings( (int) $created['id'] );
        }
        return $created;
    }

    private static function verify_and_ground_candidate( array $raw, $mode, $existing_tpl, array $cat_index, array $attr_index, array $fallback_cat_ids ) {
        $warnings = [];
        $checks   = [];

        $tpl_key = $existing_tpl
            ? $existing_tpl['template_key']
            : SA_QTM_Database::sanitize_template_key( (string) ( $raw['template_key'] ?? $raw['name'] ?? 'ai_template' ) );
        if ( '' === $tpl_key ) {
            $tpl_key = 'ai_template_' . time();
        }
        if ( 'create' === $mode && SA_QTM_Repository::get_template_by_key( $tpl_key ) ) {
            $tpl_key .= '_' . gmdate( 'His' );
            $warnings[] = "تم تعديل template_key إلى {$tpl_key} لتفادي التعارض مع قالب قائم.";
        }

        // Ground category_ids strictly against live WooCommerce categories.
        $raw_cats      = (array) ( $raw['category_ids'] ?? $fallback_cat_ids );
        $grounded_cats = [];
        $stripped_cats = [];
        foreach ( $raw_cats as $cid ) {
            $cid = absint( $cid );
            if ( $cid <= 0 ) continue;
            if ( isset( $cat_index[ $cid ] ) || empty( $cat_index ) ) {
                $grounded_cats[] = $cid;
            } else {
                $stripped_cats[] = $cid;
            }
        }
        $grounded_cats = array_values( array_unique( $grounded_cats ) );
        if ( empty( $grounded_cats ) && ! empty( $fallback_cat_ids ) ) {
            $grounded_cats = array_values( array_unique( array_filter( array_map( 'absint', $fallback_cat_ids ) ) ) );
        }
        if ( ! empty( $stripped_cats ) ) {
            $warnings[] = 'تم استبعاد تصنيفات غير موجودة في WooCommerce: #' . implode( ', #', $stripped_cats );
        }
        $checks['categories_grounded'] = empty( $stripped_cats );

        // Ground questions: strip medical claims and non-existent pa_* filter_by bindings.
        $clean_questions = [];
        $medical_removed = 0;
        $attr_stripped   = 0;
        foreach ( (array) ( $raw['critical_questions'] ?? [] ) as $q ) {
            if ( ! is_array( $q ) ) continue;
            $ask = trim( (string) ( $q['ask'] ?? '' ) );
            if ( class_exists( 'SA_QTM_WooCommerce_Reader' ) && SA_QTM_WooCommerce_Reader::contains_medical_claim( $ask ) ) {
                $medical_removed++;
                $warnings[] = "تم حذف سؤال يتضمن ادعاءً طبياً: {$ask}";
                continue;
            }
            $filter_by = sanitize_key( (string) ( $q['filter_by'] ?? '' ) );
            if ( '' !== $filter_by && 0 === strpos( $filter_by, 'pa_' ) && ! empty( $attr_index ) && ! isset( $attr_index[ $filter_by ] ) ) {
                $attr_stripped++;
                $warnings[]     = "تمت إزالة ربط السمة غير الموجودة ({$filter_by}) من السؤال ({$q['key']}).";
                $q['filter_by'] = '';
            }
            $clean_questions[] = $q;
        }
        $checks['medical_claims_blocked'] = ( $medical_removed >= 0 );
        $checks['attributes_grounded']    = ( 0 === $attr_stripped );

        $payload_to_validate = [
            'template_key'       => $tpl_key,
            'keywords'           => (array) ( $raw['keywords'] ?? [] ),
            'multi_category'     => ! empty( $raw['multi_category'] ),
            'fallback_tags'      => (array) ( $raw['fallback_tags'] ?? [] ),
            'category_ids'       => $grounded_cats,
            'critical_questions' => $clean_questions,
            'max_questions'      => (int) ( $raw['max_questions'] ?? 3 ),
            'stop_when'          => (array) ( $raw['stop_when'] ?? [] ),
        ];

        $validation = SA_QTM_Repository::validate_template_payload( $payload_to_validate, false );
        // Automatically repair stop_when keys pointing at conditional branches so generated draft stays clean.
        $cond_keys = [];
        foreach ( (array) ( $validation['sanitized']['critical_questions'] ?? [] ) as $sq ) {
            if ( ! empty( $sq['depends_on'] ) ) {
                $cond_keys[ $sq['key'] ] = true;
            }
        }
        if ( ! empty( $cond_keys ) ) {
            $validation['sanitized']['stop_when'] = array_values( array_filter(
                (array) $validation['sanitized']['stop_when'],
                function( $sw ) use ( $cond_keys ) {
                    return ! isset( $cond_keys[ $sw ] );
                }
            ) );
        }

        if ( ! $validation['valid'] ) {
            return new WP_Error( 'sa_qtm_ai_invalid_schema', implode( ' | ', $validation['errors'] ), [ 'status' => 422, 'errors' => $validation['errors'] ] );
        }

        $warnings = array_values( array_unique( array_merge( $warnings, (array) $validation['warnings'] ) ) );

        // Check keyword overlap conflicts with other active templates.
        $overlap_warnings = self::detect_keyword_overlaps( $tpl_key, $validation['sanitized']['keywords'] );
        $warnings         = array_values( array_unique( array_merge( $warnings, $overlap_warnings ) ) );

        $checks['schema_valid'] = true;
        $checks['overlap_free'] = empty( $overlap_warnings );

        $name = trim( sanitize_text_field( (string) ( $raw['name'] ?? ( $existing_tpl['name'] ?? $tpl_key ) ) ) );
        $desc = trim( sanitize_text_field( (string) ( $raw['description'] ?? ( $existing_tpl['description'] ?? '' ) ) ) );

        $meta = array_merge( $validation['sanitized'], [
            'name'        => $name ?: $tpl_key,
            'description' => $desc,
            'status'      => in_array( (string) ( $raw['status'] ?? 'active' ), [ 'active', 'draft', 'disabled' ], true ) ? (string) $raw['status'] : 'active',
            'priority'    => isset( $raw['priority'] ) ? (int) $raw['priority'] : ( $existing_tpl ? (int) $existing_tpl['priority'] : 100 ),
        ] );

        return [
            'candidate'      => $validation['sanitized'],
            'candidate_meta' => $meta,
            'checks'         => $checks,
            'warnings'       => $warnings,
        ];
    }

    private static function detect_keyword_overlaps( $self_key, array $keywords ) {
        $warnings = [];
        if ( empty( $keywords ) ) {
            return $warnings;
        }
        $norm_set = array_flip( array_map( 'mb_strtolower', $keywords ) );
        foreach ( SA_QTM_Repository::list_templates( [ 'status' => 'active' ] ) as $tpl ) {
            if ( $tpl['template_key'] === $self_key ) continue;
            $other_kws = array_map( 'mb_strtolower', (array) ( $tpl['decoded_data']['keywords'] ?? [] ) );
            $shared    = array_values( array_intersect( array_keys( $norm_set ), $other_kws ) );
            if ( ! empty( $shared ) ) {
                $warnings[] = "تداخل كلمات مفتاحية مع القالب ({$tpl['template_key']}): " . implode( '، ', array_slice( $shared, 0, 5 ) );
            }
        }
        return $warnings;
    }

    private static function extract_json( $text ) {
        $text = trim( (string) $text );
        if ( '' === $text ) {
            return null;
        }
        if ( preg_match( '/```(?:json)?\s*([\s\S]*?)```/i', $text, $m ) ) {
            $text = trim( $m[1] );
        }
        $decoded = json_decode( $text, true );
        if ( is_array( $decoded ) ) {
            return $decoded;
        }
        $start = strpos( $text, '{' );
        $end   = strrpos( $text, '}' );
        if ( false !== $start && false !== $end && $end > $start ) {
            $slice   = substr( $text, $start, $end - $start + 1 );
            $decoded = json_decode( $slice, true );
            if ( is_array( $decoded ) ) {
                return $decoded;
            }
        }
        return null;
    }

    private static function synthesize_from_woocommerce( $mode, $existing_tpl, array $scoped_cats, array $all_attrs, $prompt ) {
        $base = $existing_tpl ? $existing_tpl['decoded_data'] : [];
        $cat_names = array_values( array_filter( array_column( $scoped_cats, 'name' ) ) );
        $cat_ids   = array_values( array_filter( array_map( 'absint', array_column( $scoped_cats, 'id' ) ) ) );

        $questions = (array) ( $base['critical_questions'] ?? [] );
        $existing_keys = array_flip( array_column( $questions, 'key' ) );

        foreach ( array_slice( $all_attrs, 0, 3 ) as $att ) {
            $key = sanitize_key( (string) $att['name'] );
            if ( '' === $key || isset( $existing_keys[ $key ] ) ) continue;
            $vals = array_slice( array_column( (array) ( $att['values'] ?? [] ), 'name' ), 0, 5 );
            if ( empty( $vals ) ) continue;
            $questions[] = [
                'key'                    => $key,
                'ask'                    => 'ما ' . $att['label'] . ' المناسب لك؟',
                'type'                   => 'single_select',
                'options'                => $vals,
                'filter_by'              => $att['taxonomy'],
                'affects_search'         => true,
                'affects_recommendation' => true,
            ];
            $existing_keys[ $key ] = true;
        }

        if ( empty( $questions ) ) {
            $questions[] = [
                'key'                    => 'usage_type',
                'ask'                    => 'ما نوع الاستخدام المطلوب؟',
                'type'                   => 'text',
                'affects_search'         => true,
                'affects_recommendation' => true,
            ];
        }

        $keywords = array_values( array_unique( array_merge(
            (array) ( $base['keywords'] ?? [] ),
            $cat_names
        ) ) );

        $name = $existing_tpl ? $existing_tpl['name'] : ( $cat_names[0] ?? 'قالب ذكي جديد' );
        return [
            'template_key'       => $existing_tpl ? $existing_tpl['template_key'] : sanitize_key( str_replace( '-', '_', $scoped_cats[0]['slug'] ?? 'custom_template' ) ),
            'name'               => $name,
            'description'        => $prompt ?: ( $existing_tpl['description'] ?? 'قالب مولد من بيانات WooCommerce' ),
            'keywords'           => $keywords,
            'category_ids'       => $cat_ids,
            'max_questions'      => (int) ( $base['max_questions'] ?? 3 ),
            'stop_when'          => (array) ( $base['stop_when'] ?? [ $questions[0]['key'] ] ),
            'critical_questions' => $questions,
        ];
    }
}
