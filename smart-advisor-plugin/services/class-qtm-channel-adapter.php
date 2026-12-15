<?php
/**
 * Smart Advisor QTM - Unified Multi-Channel Response Adapter (Phase 10 / SPEC 12)
 *
 * Decorates Web Chat (/chat, /chat/answer, /chat/clarify), WhatsApp (/whatsapp/reply),
 * and AutoMate AI (/whatsapp/assistant/knowledge) responses with the unified v1.1 API
 * contract while strictly preserving all legacy response keys for backward compatibility.
 *
 * @package SmartAdvisor
 */
if ( ! defined( 'ABSPATH' ) ) exit;

class SA_QTM_Channel_Adapter {

    const API_VERSION = '1.1';
    const WHATSAPP_MAX_QUICK_REPLIES = 10;
    const WHATSAPP_BUTTON_MAX_COUNT  = 3;
    const WHATSAPP_BUTTON_TITLE_MAX  = 20;
    const WHATSAPP_ROW_TITLE_MAX     = 24;

    /**
     * Normalize raw quick replies while NEVER mutating `value`.
     *
     * @param array $raw_options
     * @return array<int,array{value:string,label:string}>
     */
    public static function normalize_quick_replies( $raw_options ) {
        $out = [];
        $seen = [];
        foreach ( (array) $raw_options as $opt ) {
            if ( is_array( $opt ) ) {
                $val   = isset( $opt['value'] ) ? sanitize_text_field( (string) $opt['value'] ) : '';
                $label = isset( $opt['label'] ) ? sanitize_text_field( (string) $opt['label'] ) : $val;
            } elseif ( is_scalar( $opt ) ) {
                $val   = sanitize_text_field( (string) $opt );
                $label = $val;
            } else {
                continue;
            }
            $val   = trim( $val );
            $label = trim( $label );
            if ( '' === $val && '' === $label ) {
                continue;
            }
            if ( '' === $val ) {
                $val = $label;
            }
            if ( '' === $label ) {
                $label = $val;
            }
            if ( isset( $seen[ $val ] ) ) {
                continue;
            }
            $seen[ $val ] = true;
            $out[] = [
                'value' => $val,
                'label' => $label,
            ];
            if ( count( $out ) >= 12 ) {
                break;
            }
        }
        return $out;
    }

    /**
     * Map internal QTM question types to SPEC 12.2 input_type enum.
     */
    public static function normalize_input_type( $raw_type, array $quick_replies = [] ) {
        $t = strtolower( trim( (string) $raw_type ) );
        $map = [
            'text'              => 'text',
            'free_text'         => 'text',
            'single_select'     => 'single_select',
            'select'            => 'single_select',
            'choice'            => 'single_select',
            'multi_select'      => 'multi_select',
            'multiselect'       => 'multi_select',
            'number'            => 'number',
            'numeric'           => 'number',
            'price_range'       => 'price_range',
            'diplomatic_budget' => 'price_range',
            'budget'            => 'price_range',
            'yes_no'            => 'yes_no',
            'boolean'           => 'yes_no',
        ];
        if ( isset( $map[ $t ] ) ) {
            return $map[ $t ];
        }
        return ! empty( $quick_replies ) ? 'single_select' : 'text';
    }

    /**
     * Build SPEC 12.2 `question` object from internal `question_meta`.
     *
     * @param array|null $meta
     * @param string     $fallback_ask
     * @return array|null
     */
    public static function build_question_payload( $meta, $fallback_ask = '' ) {
        if ( ! is_array( $meta ) || empty( $meta ) ) {
            if ( '' === trim( (string) $fallback_ask ) ) {
                return null;
            }
            return [
                'question_key'    => 'clarification',
                'intent_key'      => 'clarification',
                'ask'             => sanitize_text_field( (string) $fallback_ask ),
                'input_type'      => 'text',
                'quick_replies'   => [],
                'allow_free_text' => true,
                'required'        => true,
                'is_dynamic'      => false,
            ];
        }

        $qkey = sanitize_key( str_replace( '-', '_', (string) ( $meta['question_key'] ?? $meta['key'] ?? 'clarification' ) ) );
        if ( '' === $qkey ) {
            $qkey = 'clarification';
        }
        $ikey = sanitize_key( str_replace( '-', '_', (string) ( $meta['intent_key'] ?? $qkey ) ) );
        if ( '' === $ikey ) {
            $ikey = $qkey;
        }
        $quick_replies = self::normalize_quick_replies( $meta['quick_replies'] ?? $meta['options'] ?? [] );
        $input_type    = self::normalize_input_type( $meta['input_type'] ?? $meta['type'] ?? '', $quick_replies );
        $ask           = sanitize_text_field( (string) ( $meta['ask'] ?? $fallback_ask ) );

        return [
            'question_key'    => $qkey,
            'intent_key'      => $ikey,
            'ask'             => $ask,
            'input_type'      => $input_type,
            'quick_replies'   => $quick_replies,
            'allow_free_text' => array_key_exists( 'allow_free_text', $meta ) ? (bool) $meta['allow_free_text'] : true,
            'required'        => array_key_exists( 'required', $meta ) ? (bool) $meta['required'] : true,
            'is_dynamic'      => ! empty( $meta['is_dynamic'] ),
        ];
    }

    /**
     * Build structured clarification question from SA_Category_Intent_Service ambiguous candidates.
     *
     * @param array  $candidates
     * @param string $ask
     * @return array|null
     */
    public static function build_clarification_question_from_candidates( array $candidates, $ask = '' ) {
        $opts = [];
        foreach ( array_slice( $candidates, 0, 6 ) as $cand ) {
            if ( ! is_array( $cand ) ) {
                continue;
            }
            $name = trim( sanitize_text_field( (string) ( $cand['name'] ?? '' ) ) );
            if ( '' === $name ) {
                continue;
            }
            $parent = trim( sanitize_text_field( (string) ( $cand['parent_name'] ?? '' ) ) );
            $label  = ( '' !== $parent ) ? ( $name . ' (' . $parent . ')' ) : $name;
            $opts[] = [
                'value' => $name,
                'label' => $label,
            ];
        }
        if ( empty( $opts ) ) {
            return null;
        }
        return [
            'question_key'    => 'category_clarification',
            'intent_key'      => 'category_clarification',
            'ask'             => sanitize_text_field( (string) $ask ),
            'input_type'      => 'single_select',
            'quick_replies'   => $opts,
            'allow_free_text' => true,
            'required'        => true,
            'is_dynamic'      => false,
        ];
    }

    /**
     * Resolve SPEC 12.2 `response_type` enum (`message|question|products|clarification|handoff|error`).
     */
    public static function resolve_response_type( array $payload, $explicit = '' ) {
        $allowed = [ 'message', 'question', 'products', 'clarification', 'handoff', 'error' ];
        $explicit = strtolower( trim( (string) $explicit ) );
        if ( '' !== $explicit && in_array( $explicit, $allowed, true ) ) {
            return $explicit;
        }

        if ( ! empty( $payload['error_code'] ) || ( array_key_exists( 'ok', $payload ) && ! $payload['ok'] && ( $payload['status'] ?? '' ) === 'error' ) ) {
            return 'error';
        }
        if ( ! empty( $payload['handoff'] ) || ! empty( $payload['needs_human'] ) ) {
            return 'handoff';
        }
        if ( ! empty( $payload['clarification_needed'] ) ) {
            return 'clarification';
        }
        $has_products = ! empty( $payload['products'] ) || ! empty( $payload['items'] ) || ! empty( $payload['alternatives'] ) || ! empty( $payload['category_card'] );
        if ( ! empty( $payload['question'] ) && ! $has_products ) {
            return 'question';
        }
        if ( $has_products ) {
            return 'products';
        }
        return 'message';
    }

    /**
     * Generate an opaque, non-PII conversation identifier suitable for SPEC 12.2 responses.
     */
    public static function opaque_conversation_id( $seed = '' ) {
        $secret = function_exists( 'wp_salt' ) ? wp_salt( 'auth' ) : ( defined( 'AUTH_KEY' ) ? AUTH_KEY : 'sa_qtm_conv_salt' );
        $clean  = trim( (string) $seed );
        if ( '' === $clean ) {
            if ( function_exists( 'is_user_logged_in' ) && is_user_logged_in() && function_exists( 'get_current_user_id' ) ) {
                $clean = 'wp_user:' . (int) get_current_user_id();
            } else {
                $clean = 'anon:' . gmdate( 'Ymd' );
            }
        }
        return 'conv_' . substr( hash_hmac( 'sha256', $clean, $secret ), 0, 20 );
    }

    /**
     * Build SPEC 12.2 `context` object without exposing raw PII.
     */
    public static function build_context_payload( array $context_out, array $state_out, array $extra = [] ) {
        $product_type = isset( $context_out['type'] ) && is_scalar( $context_out['type'] )
            ? sanitize_text_field( (string) $context_out['type'] )
            : ( isset( $extra['product_type'] ) && is_scalar( $extra['product_type'] ) ? sanitize_text_field( (string) $extra['product_type'] ) : null );

        $known_raw    = is_array( $context_out['known'] ?? null ) ? $context_out['known'] : [];
        $qtm_mem      = is_array( $state_out['qtm_memory'] ?? null ) ? $state_out['qtm_memory'] : ( is_array( $extra['memory'] ?? null ) ? $extra['memory'] : [] );
        $answers_meta = is_array( $qtm_mem['answers_meta'] ?? null ) ? $qtm_mem['answers_meta'] : [];

        $known_answers = [];
        foreach ( $known_raw as $k => $v ) {
            if ( ! is_string( $k ) || ! is_scalar( $v ) ) {
                continue;
            }
            $source = 'inferred';
            if ( isset( $answers_meta[ $k ]['source'] ) && is_string( $answers_meta[ $k ]['source'] ) ) {
                $source = $answers_meta[ $k ]['source'];
            }
            $known_answers[ $k ] = [
                'value'  => $v,
                'source' => $source,
            ];
        }

        $declined_keys = array_values( array_filter( array_map( 'sanitize_key', (array) ( $qtm_mem['declined_keys'] ?? [] ) ) ) );

        $missing_required = [];
        if ( is_array( $extra['question'] ?? null ) && ! empty( $extra['question']['required'] ) && ! empty( $extra['question']['question_key'] ) ) {
            $missing_required[] = sanitize_key( (string) $extra['question']['question_key'] );
        }

        $ctx = [
            'product_type'     => $product_type,
            'known_answers'    => $known_answers,
            'declined_keys'    => $declined_keys,
            'missing_required' => $missing_required,
        ];

        if ( ! empty( $extra['category_id'] ) ) {
            $ctx['category_id'] = (int) $extra['category_id'];
        }
        if ( ! empty( $extra['category_url'] ) ) {
            $ctx['category_url'] = (string) $extra['category_url'];
        }
        if ( ! empty( $extra['sort_override'] ) ) {
            $ctx['sort_override'] = sanitize_key( (string) $extra['sort_override'] );
        }

        return $ctx;
    }

    /**
     * Build SPEC 12.2 `metadata` object (template key/version & dynamic question marker).
     */
    public static function build_metadata_payload( array $context_out, array $extra = [] ) {
        $type_slug = '';
        if ( ! empty( $context_out['type'] ) && is_string( $context_out['type'] ) ) {
            $type_slug = $context_out['type'];
        } elseif ( ! empty( $extra['template_key'] ) && is_string( $extra['template_key'] ) ) {
            $type_slug = $extra['template_key'];
        }

        $template_version = isset( $extra['template_version'] ) ? (int) $extra['template_version'] : 1;
        if ( '' !== $type_slug && class_exists( 'SA_QTM_Repository' ) ) {
            $row = SA_QTM_Repository::get_template_by_key( $type_slug );
            if ( is_array( $row ) && ! empty( $row['current_version'] ) ) {
                $template_version = (int) $row['current_version'];
            }
        }

        $question = is_array( $extra['question'] ?? null ) ? $extra['question'] : null;
        return [
            'template_key'     => '' !== $type_slug ? $type_slug : null,
            'template_version' => $template_version,
            'dynamic_question' => ! empty( $question['is_dynamic'] ) || ( ( $extra['question_source'] ?? '' ) === 'dynamic' ),
            'question_source'  => $extra['question_source'] ?? ( null !== $question ? ( ! empty( $question['is_dynamic'] ) ? 'dynamic' : 'template' ) : null ),
        ];
    }

    /**
     * Build non-mutating SPEC 12.2 `actions` array (e.g., category link or card action).
     */
    public static function build_actions_payload( array $payload ) {
        $actions = [];
        if ( ! empty( $payload['category_card'] ) && is_array( $payload['category_card'] ) && ! empty( $payload['category_card']['url'] ) ) {
            $actions[] = [
                'type'  => 'open_category',
                'label' => sanitize_text_field( (string) ( $payload['category_card']['cta_label'] ?? 'عرض التصنيف' ) ),
                'url'   => (string) $payload['category_card']['url'],
            ];
        } elseif ( ! empty( $payload['category_url'] ) ) {
            $actions[] = [
                'type'  => 'open_category',
                'label' => 'عرض التصنيف',
                'url'   => (string) $payload['category_url'],
            ];
        }
        return $actions;
    }

    /**
     * Additively decorate any channel payload with SPEC 12.2 v1.1 envelope keys.
     * Existing legacy fields on $payload are NEVER overwritten or removed.
     *
     * @param array $payload
     * @param array $opts Optional keys: request_id, idempotency_key, conversation_id, response_type, context_out, state_out, extra
     * @return array
     */
    public static function decorate_payload( array $payload, array $opts = [] ) {
        $context_out = is_array( $opts['context_out'] ?? null ) ? $opts['context_out'] : ( is_array( $payload['known_context'] ?? null ) ? $payload['known_context'] : [] );
        $state_out   = is_array( $opts['state_out'] ?? null ) ? $opts['state_out'] : ( is_array( $payload['conversation_state'] ?? null ) ? $payload['conversation_state'] : [] );
        $extra       = is_array( $opts['extra'] ?? null ) ? $opts['extra'] : [];

        $merged_for_detect = array_merge( $payload, $extra );
        $question = null;
        if ( ! empty( $merged_for_detect['question'] ) && is_array( $merged_for_detect['question'] ) ) {
            $question = self::build_question_payload( $merged_for_detect['question'] );
        } elseif ( ! empty( $merged_for_detect['question_meta'] ) && is_array( $merged_for_detect['question_meta'] ) ) {
            $question = self::build_question_payload( $merged_for_detect['question_meta'] );
        }

        $merged_for_detect['question'] = $question;
        $resp_type = self::resolve_response_type( $merged_for_detect, (string) ( $opts['response_type'] ?? '' ) );

        $msg_text = '';
        foreach ( [ 'reply', 'suggested_reply', 'message', 'summary', 'error' ] as $mk ) {
            if ( isset( $payload[ $mk ] ) && is_string( $payload[ $mk ] ) && '' !== trim( $payload[ $mk ] ) ) {
                $msg_text = $payload[ $mk ];
                break;
            }
        }

        $req_id = trim( (string) ( $opts['request_id'] ?? '' ) );
        if ( '' === $req_id ) {
            $req_id = 'req_' . substr( hash( 'sha256', microtime( true ) . '|' . wp_rand( 1000, 999999 ) ), 0, 12 );
        }

        $idem = trim( (string) ( $opts['idempotency_key'] ?? '' ) );
        $conv = trim( (string) ( $opts['conversation_id'] ?? '' ) );
        if ( '' === $conv ) {
            $conv = self::opaque_conversation_id();
        }

        $success_val = array_key_exists( 'ok', $payload )
            ? (bool) $payload['ok']
            : empty( $payload['error_code'] );

        $v11 = [
            'success'         => $success_val,
            'api_version'     => self::API_VERSION,
            'request_id'      => $req_id,
            'idempotency_key' => $idem,
            'conversation_id' => $conv,
            'response_type'   => $resp_type,
            'message'         => $msg_text,
            'question'        => $question,
            'context'         => self::build_context_payload( $context_out, $state_out, array_merge( $extra, [ 'question' => $question ] ) ),
            'actions'         => self::build_actions_payload( $payload ),
            'metadata'        => self::build_metadata_payload( $context_out, array_merge( $extra, [ 'question' => $question ] ) ),
        ];

        // Keep legacy `products` and every legacy field intact; only add non-colliding keys.
        foreach ( $v11 as $k => $v ) {
            if ( ! array_key_exists( $k, $payload ) ) {
                $payload[ $k ] = $v;
            }
        }

        return $payload;
    }

    /**
     * Render quick replies cleanly for plain-text WhatsApp channels,
     * plus return a provider-neutral interactive descriptor that preserves `option.value` verbatim.
     *
     * @param string     $base_text
     * @param array|null $question
     * @return array{text:string,whatsapp_interactive:array|null}
     */
    public static function format_question_for_whatsapp( $base_text, $question ) {
        $text = trim( (string) $base_text );
        if ( ! is_array( $question ) || empty( $question['quick_replies'] ) ) {
            return [
                'text'                 => $text,
                'whatsapp_interactive' => null,
            ];
        }

        $options = array_slice( (array) $question['quick_replies'], 0, self::WHATSAPP_MAX_QUICK_REPLIES );
        $numbered_lines = [];
        $buttons        = [];
        $list_rows      = [];

        foreach ( $options as $idx => $opt ) {
            $value = (string) ( $opt['value'] ?? '' );
            $label = (string) ( $opt['label'] ?? $value );
            if ( '' === $value ) {
                continue;
            }
            $numbered_lines[] = ( $idx + 1 ) . '. ' . $label;

            if ( count( $options ) <= self::WHATSAPP_BUTTON_MAX_COUNT ) {
                $short_title = function_exists( 'mb_substr' )
                    ? mb_substr( $label, 0, self::WHATSAPP_BUTTON_TITLE_MAX, 'UTF-8' )
                    : substr( $label, 0, self::WHATSAPP_BUTTON_TITLE_MAX );
                $buttons[] = [
                    'id'    => $value, // SPEC B.6: preserve option.value intact!
                    'title' => $short_title,
                ];
            } else {
                $short_row = function_exists( 'mb_substr' )
                    ? mb_substr( $label, 0, self::WHATSAPP_ROW_TITLE_MAX, 'UTF-8' )
                    : substr( $label, 0, self::WHATSAPP_ROW_TITLE_MAX );
                $list_rows[] = [
                    'id'    => $value, // SPEC B.6: preserve option.value intact!
                    'title' => $short_row,
                ];
            }
        }

        // Append numbered options only if not already rendered inside $text.
        $already_listed = ! empty( $numbered_lines ) && ( strpos( $text, '1.' ) !== false || strpos( $text, $options[0]['label'] ) !== false );
        if ( ! $already_listed && ! empty( $numbered_lines ) ) {
            $text .= "\n\n" . implode( "\n", $numbered_lines );
        }

        $interactive = count( $options ) <= self::WHATSAPP_BUTTON_MAX_COUNT
            ? [
                'type'    => 'button',
                'body'    => trim( (string) $base_text ),
                'buttons' => $buttons,
            ]
            : [
                'type' => 'list',
                'body' => trim( (string) $base_text ),
                'rows' => $list_rows,
            ];

        return [
            'text'                 => trim( $text ),
            'whatsapp_interactive' => $interactive,
        ];
    }
}
