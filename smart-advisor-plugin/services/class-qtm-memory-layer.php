<?php
/**
 * Smart Advisor - QTM Unified Conversation Context & Memory Layer
 *
 * Tracks structured per-answer metadata with explicit provenance/state:
 *  - explicit     : directly stated or selected by customer
 *  - inferred     : inferred by keyword/LLM/context from user message
 *  - not_provided : not supplied yet
 *  - declined     : customer said "لا أعرف / غير مهم / تخطي / الأفضل" (NEVER ask again)
 *  - corrected    : customer explicitly corrected a previous answer (overwrites old value
 *                   and invalidates dependent child answers whose condition no longer matches)
 *
 * Keeps a clean flat scalar `known` map for Service_Smart_Search compatibility and isolates
 * all state inside sanitized `$conversation_state['qtm_memory']` per session/user.
 *
 * @package SmartAdvisor
 */

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

class SA_QTM_Memory_Layer {

    const VALID_SOURCES = [ 'explicit', 'inferred', 'not_provided', 'declined', 'corrected' ];

    public static function sanitize_memory( $raw ) {
        $out = [
            'answers'                => [],
            'declined_keys'          => [],
            'dynamic_questions_asked'=> 0,
            'asked_dynamic_keys'     => [],
            'last_question_key'      => '',
            'last_intent_key'        => '',
            'sort_override'          => '',
        ];
        if ( ! is_array( $raw ) ) {
            return $out;
        }

        if ( isset( $raw['answers'] ) && is_array( $raw['answers'] ) ) {
            foreach ( array_slice( $raw['answers'], 0, 30, true ) as $k => $meta ) {
                $clean_k = sanitize_key( str_replace( '-', '_', (string) $k ) );
                if ( '' === $clean_k || ! is_array( $meta ) ) {
                    continue;
                }
                $src = (string) ( $meta['source'] ?? 'inferred' );
                if ( ! in_array( $src, self::VALID_SOURCES, true ) ) {
                    $src = 'inferred';
                }
                $val = $meta['value'] ?? null;
                if ( is_array( $val ) ) {
                    $val = array_values( array_filter( array_map( 'sanitize_text_field', $val ) ) );
                } elseif ( is_scalar( $val ) ) {
                    $val = sanitize_text_field( (string) $val );
                } else {
                    $val = null;
                }
                $out['answers'][ $clean_k ] = [
                    'value'      => $val,
                    'source'     => $src,
                    'updated_at' => sanitize_text_field( (string) ( $meta['updated_at'] ?? gmdate( 'c' ) ) ),
                ];
            }
        }

        foreach ( (array) ( $raw['declined_keys'] ?? [] ) as $dk ) {
            $clean_dk = sanitize_key( str_replace( '-', '_', (string) $dk ) );
            if ( '' !== $clean_dk ) {
                $out['declined_keys'][] = $clean_dk;
            }
        }
        $out['declined_keys'] = array_values( array_unique( $out['declined_keys'] ) );

        $out['dynamic_questions_asked'] = max( 0, min( 20, (int) ( $raw['dynamic_questions_asked'] ?? 0 ) ) );

        foreach ( (array) ( $raw['asked_dynamic_keys'] ?? [] ) as $ak ) {
            $clean_ak = sanitize_key( str_replace( '-', '_', (string) $ak ) );
            if ( '' !== $clean_ak ) {
                $out['asked_dynamic_keys'][] = $clean_ak;
            }
        }
        $out['asked_dynamic_keys'] = array_values( array_unique( array_slice( $out['asked_dynamic_keys'], 0, 20 ) ) );

        $out['last_question_key'] = sanitize_key( str_replace( '-', '_', (string) ( $raw['last_question_key'] ?? '' ) ) );
        $out['last_intent_key']   = sanitize_key( str_replace( '-', '_', (string) ( $raw['last_intent_key'] ?? '' ) ) );
        $sort                     = sanitize_key( (string) ( $raw['sort_override'] ?? '' ) );
        $out['sort_override']     = in_array( $sort, [ 'popularity', 'price_asc', 'rating_desc', 'sales_desc', 'newest' ], true ) ? $sort : '';

        return $out;
    }

    /**
     * Detects whether the user is declining / skipping the pending question
     * (e.g. "لا أعرف", "مو مهم", "غير مهم", "تخطي", "الأفضل", "بدون ميزانية").
     */
    public static function is_skip_or_decline( $message ) {
        $norm = self::normalize( $message );
        if ( '' === $norm ) {
            return false;
        }
        $len = function_exists( 'mb_strlen' ) ? mb_strlen( $norm, 'UTF-8' ) : strlen( $norm );
        if ( $len > 60 ) {
            return false;
        }
        $phrases = [
            'لا اعرف', 'ما اعرف', 'مدري', 'مو مهم', 'مش مهم', 'غير مهم', 'لا يهم', 'اي شي', 'اي شيء',
            'تخطي', 'skip', 'dont know', "don't know", 'not important', 'any',
            'الافضل', 'اختار لي الافضل', 'بغض النظر عن السعر', 'بدون ميزانيه', 'بدون ميزانية', 'مفتوح',
        ];
        foreach ( $phrases as $p ) {
            $np = self::normalize( $p );
            if ( '' !== $np && ( $norm === $np || false !== mb_strpos( $norm, $np, 0, 'UTF-8' ) ) ) {
                return true;
            }
        }
        return false;
    }

    /**
     * Detects explicit self-correction markers like "لا، قصدي..." or "غيرت رأيي...".
     */
    public static function is_correction_phrase( $message ) {
        $norm = self::normalize( $message );
        $markers = [ 'لا قصدي', 'اقصد', 'غيرت رايي', 'بدل', 'تعديل', 'مو ', 'مش ', 'ليس ', 'actually', 'instead', 'correction' ];
        foreach ( $markers as $m ) {
            if ( false !== mb_strpos( $norm, self::normalize( $m ), 0, 'UTF-8' ) ) {
                return true;
            }
        }
        return false;
    }

    /**
     * Merges newly extracted values into `$known` and `$memory`, recording provenance
     * (`explicit` / `inferred` / `corrected`), handling declines, and cascading invalidation
     * of dependent conditional children when a parent answer changes.
     *
     * @return array{known: array, memory: array, corrected_keys: array}
     */
    public static function merge_turn(
        array $prev_known,
        array $new_extracted,
        array $prev_memory,
        array $type_def,
        $raw_message,
        $source_for_new = 'inferred'
    ) {
        $memory         = self::sanitize_memory( $prev_memory );
        $known          = $prev_known;
        $corrected_keys = [];
        $now            = gmdate( 'c' );
        $has_corr_cue   = self::is_correction_phrase( $raw_message );

        // 1. Handle user explicitly declining/skipping the last asked question.
        $last_q = $memory['last_question_key'];
        if ( '' !== $last_q && empty( $new_extracted[ $last_q ] ) && self::is_skip_or_decline( $raw_message ) ) {
            if ( ! in_array( $last_q, $memory['declined_keys'], true ) ) {
                $memory['declined_keys'][] = $last_q;
            }
            $memory['answers'][ $last_q ] = [
                'value'      => null,
                'source'     => 'declined',
                'updated_at' => $now,
            ];
            // If user declined diplomatic budget, apply default popularity sort cleanly.
            if ( 'budget' === $last_q || 'diplomatic_budget' === $last_q ) {
                $memory['sort_override'] = 'popularity';
            }
            $memory['last_question_key'] = '';
        }

        // 2. Apply extracted/explicit answers and detect corrections on previously set keys.
        foreach ( $new_extracted as $k => $v ) {
            $clean_k = sanitize_key( str_replace( '-', '_', (string) $k ) );
            if ( '' === $clean_k || null === $v || '' === $v ) {
                continue;
            }
            $prev_val    = $known[ $clean_k ] ?? null;
            $is_changed  = ( null !== $prev_val && '' !== (string) $prev_val && (string) $prev_val !== (string) $v );
            $final_src   = ( $is_changed || $has_corr_cue ) ? 'corrected' : $source_for_new;
            if ( ! in_array( $final_src, self::VALID_SOURCES, true ) ) {
                $final_src = 'inferred';
            }

            if ( $is_changed ) {
                $corrected_keys[] = $clean_k;
            }

            $known[ $clean_k ] = $v;
            $memory['answers'][ $clean_k ] = [
                'value'      => $v,
                'source'     => $final_src,
                'updated_at' => $now,
            ];

            // Remove from declined_keys if customer later chose to answer it.
            $memory['declined_keys'] = array_values( array_filter( $memory['declined_keys'], function( $dk ) use ( $clean_k ) {
                return $dk !== $clean_k;
            } ) );
        }

        // 3. Invalidate dependent conditional child answers whose parent condition no longer matches.
        if ( ! empty( $corrected_keys ) && ! empty( $type_def['critical_questions'] ) ) {
            foreach ( (array) $type_def['critical_questions'] as $q ) {
                $dep = $q['depends_on'] ?? null;
                $ck  = sanitize_key( str_replace( '-', '_', (string) ( $q['key'] ?? '' ) ) );
                if ( '' === $ck || ! is_array( $dep ) ) {
                    continue;
                }
                if ( ! self::evaluate_depends_on( $dep, $known ) ) {
                    unset( $known[ $ck ], $memory['answers'][ $ck ] );
                }
            }
        }

        return [
            'known'          => $known,
            'memory'         => $memory,
            'corrected_keys' => $corrected_keys,
        ];
    }

    /**
     * Evaluate generic `depends_on` dependency condition against `$known`.
     */
    public static function evaluate_depends_on( array $depends_on, array $known ) {
        $dep_key = sanitize_key( str_replace( '-', '_', (string) ( $depends_on['key'] ?? '' ) ) );
        if ( '' === $dep_key ) {
            return true;
        }
        $actual   = $known[ $dep_key ] ?? null;
        $has_val  = ( null !== $actual && '' !== (string) $actual );
        $operator = sanitize_key( (string) ( $depends_on['operator'] ?? 'in' ) );
        $values   = (array) ( $depends_on['values'] ?? ( isset( $depends_on['value'] ) ? [ $depends_on['value'] ] : [] ) );

        if ( 'not_empty' === $operator ) {
            return $has_val;
        }
        if ( ! $has_val ) {
            return false;
        }

        $norm_actual = self::normalize( (string) $actual );
        $matched     = false;
        foreach ( $values as $v ) {
            if ( self::normalize( (string) $v ) === $norm_actual || (string) $v === (string) $actual ) {
                $matched = true;
                break;
            }
        }

        if ( 'not_in' === $operator ) {
            return ! $matched;
        }
        return $matched; // 'in' or 'equals'
    }

    public static function is_answered_or_declined( $key, array $known, array $memory ) {
        $key = sanitize_key( str_replace( '-', '_', (string) $key ) );
        if ( in_array( $key, (array) ( $memory['declined_keys'] ?? [] ), true ) ) {
            return true;
        }
        if ( array_key_exists( $key, $known ) && '' !== (string) $known[ $key ] && null !== $known[ $key ] ) {
            return true;
        }
        $meta = $memory['answers'][ $key ] ?? null;
        if ( is_array( $meta ) && 'declined' === ( $meta['source'] ?? '' ) ) {
            return true;
        }
        return false;
    }

    public static function record_asked_question( array $memory, $question_key, $is_dynamic = false, $intent_key = '' ) {
        $memory = self::sanitize_memory( $memory );
        $q_key  = sanitize_key( str_replace( '-', '_', (string) $question_key ) );
        $memory['last_question_key'] = $q_key;
        if ( '' !== $intent_key ) {
            $memory['last_intent_key'] = sanitize_key( str_replace( '-', '_', (string) $intent_key ) );
        }
        if ( $is_dynamic && '' !== $q_key ) {
            $memory['dynamic_questions_asked']++;
            if ( ! in_array( $q_key, $memory['asked_dynamic_keys'], true ) ) {
                $memory['asked_dynamic_keys'][] = $q_key;
            }
            if ( '' !== $memory['last_intent_key'] && ! in_array( $memory['last_intent_key'], $memory['asked_dynamic_keys'], true ) ) {
                $memory['asked_dynamic_keys'][] = $memory['last_intent_key'];
            }
        }
        return $memory;
    }

    private static function normalize( $text ) {
        if ( class_exists( 'SA_Taxonomy_Tree_Resolver' ) && method_exists( 'SA_Taxonomy_Tree_Resolver', 'normalize_ar' ) ) {
            return SA_Taxonomy_Tree_Resolver::normalize_ar( $text );
        }
        $t = function_exists( 'mb_strtolower' ) ? mb_strtolower( (string) $text, 'UTF-8' ) : strtolower( (string) $text );
        $t = str_replace( [ 'أ', 'إ', 'آ', 'ٱ', 'ى', 'ة', 'ـ' ], [ 'ا', 'ا', 'ا', 'ا', 'ي', 'ه', '' ], $t );
        $t = preg_replace( '/[\x{064B}-\x{065F}\x{0670}]/u', '', $t );
        return trim( (string) preg_replace( '/\s+/u', ' ', $t ) );
    }
}
