<?php
/**
 * Smart Advisor - QTM Continuous Learning Suggestions Service
 *
 * Records abstract uncovered customer needs strictly behind an irreversible
 * HMAC session hash (zero PII, zero raw phone numbers, zero chat transcripts),
 * respects unique-conversation thresholds, and applies approved suggestions to
 * templates ONLY upon explicit human administrator action.
 *
 * @package SmartAdvisor
 */

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

class SA_QTM_Learning_Service {

    /**
     * Record an uncovered abstract need encountered during dynamic evaluation.
     *
     * @param int    $template_id
     * @param string $intent_key
     * @param array  $question_proposal Abstract { key, ask, type, options } only.
     * @param string $opaque_session_id Ephemeral/session identifier (never persisted in clear text).
     * @return array|null
     */
    public static function record_uncovered_need( $template_id, $intent_key, array $question_proposal, $opaque_session_id = '' ) {
        $settings = SA_QTM_Repository::get_settings();
        if ( empty( $settings['learning_enabled'] ) ) {
            return null;
        }

        $ask = trim( sanitize_text_field( (string) ( $question_proposal['ask'] ?? '' ) ) );
        if ( '' === $ask ) {
            return null;
        }
        if ( class_exists( 'SA_QTM_WooCommerce_Reader' ) && SA_QTM_WooCommerce_Reader::contains_medical_claim( $ask ) ) {
            return null;
        }

        $session_token = trim( (string) $opaque_session_id );
        if ( '' === $session_token ) {
            $session_token = 'anon_' . wp_generate_uuid4_fallback();
        }

        return SA_QTM_Repository::record_suggestion_occurrence(
            absint( $template_id ),
            $intent_key,
            $question_proposal,
            $session_token
        );
    }

    public static function get_actionable_suggestions( $status = 'pending' ) {
        $settings   = SA_QTM_Repository::get_settings();
        $min_unique = (int) ( $settings['learning_min_unique_conversations'] ?? 5 );
        return SA_QTM_Repository::list_suggestions( $status, $min_unique );
    }

    /**
     * Explicitly apply a pending/approved suggestion into a target template as a new
     * version, guarded against duplicate application and concurrent template edits.
     */
    public static function apply_suggestion_to_template( $suggestion_id, array $input, $reviewer_user_id = 0 ) {
        global $wpdb;
        $suggestion_id = absint( $suggestion_id );
        if ( ! isset( $wpdb ) || $suggestion_id <= 0 ) {
            return new WP_Error( 'sa_qtm_bad_request', 'معرف الاقتراح غير صالح.', [ 'status' => 400 ] );
        }

        $table = SA_QTM_Database::table_suggestions();
        $row   = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$table} WHERE id = %d LIMIT 1", $suggestion_id ), ARRAY_A );
        if ( ! is_array( $row ) ) {
            return new WP_Error( 'sa_qtm_not_found', 'الاقتراح غير موجود.', [ 'status' => 404 ] );
        }

        $target_template_id = absint( $input['template_id'] ?? $row['template_id'] ?? 0 );
        if ( $target_template_id <= 0 ) {
            return new WP_Error( 'sa_qtm_missing_template', 'يجب تحديد القالب المستهدف لتطبيق السؤال.', [ 'status' => 400 ] );
        }

        $tpl = SA_QTM_Repository::get_template( $target_template_id );
        if ( ! $tpl ) {
            return new WP_Error( 'sa_qtm_not_found', 'القالب المستهدف غير موجود.', [ 'status' => 404 ] );
        }

        $expected_version = absint( $input['expected_version'] ?? $tpl['current_version'] );
        if ( $expected_version !== (int) $tpl['current_version'] ) {
            return new WP_Error(
                'sa_qtm_version_conflict',
                'تعارض تزامن: تم تعديل القالب المستهدف منذ آخر عرض.',
                [ 'status' => 409, 'current_version' => (int) $tpl['current_version'] ]
            );
        }

        $q_data = is_array( $input['question_data'] ?? null )
            ? $input['question_data']
            : json_decode( (string) ( $row['question_data'] ?? '{}' ), true );
        if ( ! is_array( $q_data ) || empty( $q_data['ask'] ) ) {
            return new WP_Error( 'sa_qtm_invalid_question', 'بيانات السؤال المقترح غير مكتملة.', [ 'status' => 422 ] );
        }

        if ( class_exists( 'SA_QTM_WooCommerce_Reader' ) && SA_QTM_WooCommerce_Reader::contains_medical_claim( (string) $q_data['ask'] ) ) {
            return new WP_Error( 'sa_qtm_medical_blocked', 'لا يمكن تطبيق سؤال يتضمن ادعاءً طبياً.', [ 'status' => 422 ] );
        }

        // Claim the suggestion state atomically BEFORE mutating the template so double-clicks fail with 409.
        $reviewed = SA_QTM_Repository::review_suggestion( $suggestion_id, 'applied', $reviewer_user_id );
        if ( is_wp_error( $reviewed ) ) {
            return $reviewed;
        }

        $decoded   = (array) $tpl['decoded_data'];
        $questions = (array) ( $decoded['critical_questions'] ?? [] );
        $q_key     = sanitize_key( str_replace( '-', '_', (string) ( $q_data['key'] ?? $row['intent_key'] ?? 'learned_q' ) ) );

        foreach ( $questions as $existing_q ) {
            if ( ( $existing_q['key'] ?? '' ) === $q_key ) {
                return [
                    'suggestion' => $reviewed,
                    'template'   => $tpl,
                    'note'       => 'Question key already exists in template; suggestion marked applied.',
                ];
            }
        }

        $new_question = [
            'key'                    => $q_key,
            'ask'                    => trim( sanitize_text_field( (string) $q_data['ask'] ) ),
            'type'                   => sanitize_key( (string) ( $q_data['type'] ?? 'single_select' ) ),
            'options'                => array_values( array_filter( array_map( 'sanitize_text_field', (array) ( $q_data['options'] ?? [] ) ) ) ),
            'required'               => true,
            'enabled'                => true,
            'affects_search'         => true,
            'affects_recommendation' => true,
            'order'                  => ( count( $questions ) + 1 ) * 10,
        ];
        $questions[] = $new_question;
        $decoded['critical_questions'] = $questions;

        if ( empty( $decoded['stop_when'] ) || is_array( $decoded['stop_when'] ) ) {
            $stop_when = (array) ( $decoded['stop_when'] ?? [] );
            if ( ! in_array( $q_key, $stop_when, true ) ) {
                $stop_when[] = $q_key;
            }
            $decoded['stop_when'] = $stop_when;
        }

        $updated_tpl = SA_QTM_Repository::update_template_with_lock(
            $target_template_id,
            [ 'template_data' => $decoded ],
            $expected_version,
            $reviewer_user_id,
            'manual',
            "تطبيق اقتراح التعلم المستمر ({$q_key})"
        );

        if ( is_wp_error( $updated_tpl ) ) {
            return $updated_tpl;
        }

        if ( class_exists( 'SA_QTM_WooCommerce_Reader' ) ) {
            SA_QTM_WooCommerce_Reader::sync_template_bindings( $target_template_id );
        }

        return [
            'suggestion' => $reviewed,
            'template'   => $updated_tpl,
        ];
    }
}

if ( ! function_exists( 'wp_generate_uuid4_fallback' ) ) {
    function wp_generate_uuid4_fallback() {
        return function_exists( 'wp_generate_uuid4' )
            ? wp_generate_uuid4()
            : bin2hex( random_bytes( 16 ) );
    }
}
