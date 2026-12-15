<?php
/**
 * Smart Advisor - AI Category Response Template Generator.
 * Generates admin-reviewed response templates grounded in real WooCommerce categories.
 */
if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

class SA_Category_Response_Template_Generator {

    const OPTION = 'sa_category_response_templates';
    const DEFAULT_NEAREST_CATEGORY_MESSAGE = 'لم يتوفر تصنيف باسم «{requested_category}» مباشرة، ولكن وجدنا لك الأقرب تحت «{matched_category}» مع أبرز الخيارات المتوفرة:';

    public static function get_saved() {
        $saved = get_option( self::OPTION, [] );
        return is_array( $saved ) ? $saved : [];
    }

    public static function default_nearest_category_message() {
        return self::DEFAULT_NEAREST_CATEGORY_MESSAGE;
    }

    public static function get_nearest_category_message() {
        $saved = self::get_saved();
        $msg   = is_string( $saved['nearest_category_message'] ?? null ) ? trim( $saved['nearest_category_message'] ) : '';
        return '' !== $msg ? $msg : self::DEFAULT_NEAREST_CATEGORY_MESSAGE;
    }

    public static function sanitize_nearest_category_message( $message ) {
        $clean = trim( wp_strip_all_tags( (string) $message ) );
        if ( '' === $clean ) {
            return '';
        }
        $clean = function_exists( 'mb_substr' ) ? mb_substr( $clean, 0, 500, 'UTF-8' ) : substr( $clean, 0, 500 );
        $allowed = [ 'requested_category', 'matched_category' ];
        $clean = (string) preg_replace_callback( '/\{([a-zA-Z0-9_]+)\}/', function( $m ) use ( $allowed ) {
            return in_array( $m[1], $allowed, true ) ? '{' . $m[1] . '}' : '';
        }, $clean );
        return trim( $clean );
    }

    public static function save_nearest_category_message( $message ) {
        $saved = self::get_saved();
        $clean = self::sanitize_nearest_category_message( $message );
        $saved['nearest_category_message'] = '' !== $clean ? $clean : self::DEFAULT_NEAREST_CATEGORY_MESSAGE;
        $saved['version']    = '1.2.0';
        $saved['updated_at'] = function_exists( 'current_time' ) ? current_time( 'mysql' ) : gmdate( 'Y-m-d H:i:s' );
        update_option( self::OPTION, $saved, false );
        return [
            'nearest_category_message' => $saved['nearest_category_message'],
            'updated_at'               => $saved['updated_at'],
        ];
    }

    public static function render_nearest_category_message( $requested_category, $matched_category ) {
        $template = self::get_nearest_category_message();
        $req      = trim( wp_strip_all_tags( (string) $requested_category ) );
        $matched  = trim( wp_strip_all_tags( (string) $matched_category ) );
        $rendered = str_replace(
            [ '{requested_category}', '{matched_category}' ],
            [ $req, $matched ],
            $template
        );
        $rendered = trim( (string) preg_replace( '/\s+/u', ' ', $rendered ) );
        if ( '' === $rendered ) {
            return 'لم يتوفر تصنيف باسم «' . $req . '» مباشرة، ولكن وجدنا لك الأقرب تحت «' . $matched . '» مع أبرز الخيارات المتوفرة:';
        }
        return $rendered;
    }

    public static function parse_terms_list( $raw ) {
        if ( is_array( $raw ) ) {
            $parts = $raw;
        } else {
            $parts = preg_split( '/[,،\n]+/u', (string) $raw, -1, PREG_SPLIT_NO_EMPTY );
        }
        $out = [];
        foreach ( (array) $parts as $item ) {
            $clean = trim( sanitize_text_field( wp_strip_all_tags( (string) $item ) ) );
            if ( '' !== $clean && ! in_array( $clean, $out, true ) ) {
                $out[] = $clean;
            }
        }
        return array_slice( $out, 0, 50 );
    }

    public static function get_enabled_category_card( $category_id ) {
        $category_id = absint( $category_id );
        if ( $category_id <= 0 ) {
            return null;
        }
        $saved = self::get_saved();
        $card  = $saved['categories'][ $category_id ] ?? null;
        if ( ! is_array( $card ) || empty( $card['enabled'] ) ) {
            return null;
        }
        return $card;
    }

    public static function get_all_enabled_category_terms() {
        $saved = self::get_saved();
        $cards = is_array( $saved['categories'] ?? null ) ? $saved['categories'] : [];
        $out   = [];
        foreach ( $cards as $cid => $card ) {
            $cid = absint( $cid );
            if ( $cid <= 0 || ! is_array( $card ) || empty( $card['enabled'] ) ) {
                continue;
            }
            $terms = self::parse_terms_list(
                trim( (string) ( $card['keywords'] ?? '' ) . ',' . (string) ( $card['synonyms'] ?? '' ) )
            );
            if ( ! empty( $terms ) ) {
                $out[ $cid ] = $terms;
            }
        }
        return $out;
    }

    public static function render_enabled_category_intro( $category_id, array $vars = [] ) {
        if ( class_exists( 'SA_Search_Settings_Admin' ) && ! SA_Search_Settings_Admin::is_enabled( 'apply_enabled_category_templates', true ) ) {
            return '';
        }
        $card = self::get_enabled_category_card( $category_id );
        if ( ! is_array( $card ) ) {
            return '';
        }
        $tpl = trim( wp_strip_all_tags( (string) ( $card['response_template'] ?? '' ) ) );
        if ( '' === $tpl ) {
            return '';
        }
        $allowed_map = [
            '{category_name}'  => trim( wp_strip_all_tags( (string) ( $vars['category_name'] ?? $card['category_name'] ?? '' ) ) ),
            '{product_count}'  => (string) max( 0, (int) ( $vars['product_count'] ?? 0 ) ),
            '{products_list}'  => '', // Real WooCommerce products are always rendered separately to prevent fabricated data.
            '{category_url}'   => esc_url_raw( (string) ( $vars['category_url'] ?? '' ) ),
            '{active_filters}' => trim( wp_strip_all_tags( (string) ( $vars['active_filters'] ?? '' ) ) ),
            '{budget}'         => trim( wp_strip_all_tags( (string) ( $vars['budget'] ?? '' ) ) ),
            '{store_name}'     => trim( wp_strip_all_tags( (string) ( $vars['store_name'] ?? ( function_exists( 'get_bloginfo' ) ? (string) get_bloginfo( 'name' ) : '' ) ) ) ),
        ];
        $rendered = str_replace( array_keys( $allowed_map ), array_values( $allowed_map ), $tpl );
        // Strip any unrecognized placeholder tokens.
        $rendered = (string) preg_replace( '/\{[a-zA-Z0-9_]+\}/', '', $rendered );
        $rendered = (string) preg_replace( "/\n{3,}/", "\n\n", $rendered );
        return trim( $rendered );
    }

    public static function categories() {
        return self::get_categories();
    }

    public static function generate_category_card( array $input ) {
        $category_id = absint( $input['category_id'] ?? 0 );
        $category    = null;
        foreach ( self::get_categories() as $item ) {
            if ( $category_id === (int) $item['id'] ) { $category = $item; break; }
        }
        if ( ! $category ) {
            return new WP_Error( 'sa_category_missing', 'التصنيف غير موجود في WooCommerce.', [ 'status' => 404 ] );
        }
        $channel  = sanitize_text_field( (string) ( $input['channel'] ?? 'WhatsApp' ) );
        $tone     = sanitize_text_field( (string) ( $input['tone'] ?? 'احترافية' ) );
        $budget   = sanitize_text_field( (string) ( $input['budget'] ?? '' ) );
        $brief    = trim( sanitize_textarea_field( (string) ( $input['brief'] ?? '' ) ) );
        $keywords = trim( sanitize_text_field( (string) ( $input['keywords'] ?? '' ) ) );
        $synonyms = trim( sanitize_text_field( (string) ( $input['synonyms'] ?? '' ) ) );
        $system   = "أنت كاتب وصف وردود تسويقية وكلمات مفتاحية لمتجر WooCommerce عربي. أعد JSON فقط بالمفاتيح: description, keywords, prompts, response_template.\n"
            . "اكتب بالعربية وبأسلوب {$tone} لقناة {$channel}. لا تخترع أسعاراً أو مخزوناً أو مزايا غير مذكورة.\n"
            . "استخدم response_template مع المتغيرات فقط: {category_name}, {product_count}, {products_list}, {category_url}, {active_filters}, {budget}.\n"
            . "prompts مصفوفة من 3 إلى 5 أسئلة قصيرة تساعد على فهم حاجة العميل، دون ادعاءات طبية.";
        $user = wp_json_encode( [ 'category' => $category, 'channel' => $channel, 'tone' => $tone, 'budget' => $budget, 'brief' => $brief, 'keywords' => $keywords, 'synonyms' => $synonyms ], JSON_UNESCAPED_UNICODE );
        $raw = class_exists( 'Core_Gemini' ) ? Core_Gemini::chat( [ [ 'role' => 'user', 'content' => $user ] ], $system, false ) : '';
        $parsed = self::extract_json( is_string( $raw ) ? $raw : '' );
        if ( ! is_array( $parsed ) ) {
            $parsed = [ 'description' => 'منتجات مميزة من قسم ' . $category['name'] . ' بتشكيلة مناسبة لاستخدامك.', 'keywords' => $category['name'] . ', منتجات ' . $category['name'] . ', ' . $channel, 'prompts' => [ 'ما الاستخدام المطلوب؟', 'ما اللون أو المقاس المناسب؟', 'ما الميزانية المتاحة؟' ], 'response_template' => '📂 *{category_name}*\n\n{products_list}\n\nهل تريد تصفية النتائج حسب السعر أو المواصفات؟' ];
        }
        $generated_keywords = is_array( $parsed['keywords'] ?? null ) ? implode( ', ', array_map( 'sanitize_text_field', $parsed['keywords'] ) ) : sanitize_text_field( (string) ( $parsed['keywords'] ?? '' ) );
        $prompts = array_values( array_filter( array_map( function( $v ) { return sanitize_text_field( (string) $v ); }, (array) ( $parsed['prompts'] ?? [] ) ) ) );
        $response = wp_strip_all_tags( (string) ( $parsed['response_template'] ?? '' ) );
        $allowed = [ 'category_name', 'product_count', 'products_list', 'category_url', 'active_filters', 'budget' ];
        preg_match_all( '/\{([a-z_]+)\}/', $response, $matches );
        foreach ( (array) ( $matches[1] ?? [] ) as $placeholder ) {
            if ( ! in_array( $placeholder, $allowed, true ) ) $response = str_replace( '{' . $placeholder . '}', '', $response );
        }
        return [ 'category_id' => $category_id, 'category_name' => $category['name'], 'channel' => $channel, 'tone' => $tone, 'budget' => $budget, 'brief' => $brief, 'keywords' => $keywords, 'synonyms' => $synonyms, 'generated_keywords' => $generated_keywords, 'description' => sanitize_textarea_field( (string) ( $parsed['description'] ?? '' ) ), 'prompts' => array_slice( $prompts, 0, 5 ), 'response_template' => $response ];
    }

    public static function save_category_card( array $card ) {
        $id = absint( $card['category_id'] ?? 0 );
        $response_tpl = wp_strip_all_tags( (string) ( $card['response_template'] ?? '' ) );
        $allowed = [ 'category_name', 'product_count', 'products_list', 'category_url', 'active_filters', 'budget', 'store_name' ];
        $response_tpl = (string) preg_replace_callback( '/\{([a-zA-Z0-9_]+)\}/', function( $m ) use ( $allowed ) {
            return in_array( $m[1], $allowed, true ) ? '{' . $m[1] . '}' : '';
        }, $response_tpl );
        $description = sanitize_textarea_field( (string) ( $card['description'] ?? '' ) );
        $keywords    = sanitize_text_field( (string) ( $card['keywords'] ?? '' ) );
        $synonyms    = sanitize_text_field( (string) ( $card['synonyms'] ?? '' ) );

        if ( $id < 1 || ( '' === trim( $response_tpl ) && '' === trim( $description ) && '' === trim( $keywords ) && '' === trim( $synonyms ) ) ) {
            return new WP_Error( 'sa_category_card_invalid', 'بيانات بطاقة التصنيف غير مكتملة.', [ 'status' => 422 ] );
        }

        // Never auto-enable new/existing cards unless admin explicitly sends enabled = 1/true.
        $raw_enabled = $card['enabled'] ?? 0;
        $enabled     = ( true === $raw_enabled || 1 === (int) $raw_enabled || '1' === (string) $raw_enabled || 'true' === (string) $raw_enabled ) ? 1 : 0;

        $saved = self::get_saved();
        if ( ! isset( $saved['categories'] ) || ! is_array( $saved['categories'] ) ) $saved['categories'] = [];
        $saved['categories'][ $id ] = [
            'category_id'       => $id,
            'category_name'     => sanitize_text_field( (string) ( $card['category_name'] ?? '' ) ),
            'enabled'           => $enabled,
            'channel'           => sanitize_text_field( (string) ( $card['channel'] ?? '' ) ),
            'tone'              => sanitize_text_field( (string) ( $card['tone'] ?? '' ) ),
            'budget'            => sanitize_text_field( (string) ( $card['budget'] ?? '' ) ),
            'brief'             => sanitize_textarea_field( (string) ( $card['brief'] ?? '' ) ),
            'keywords'          => $keywords,
            'synonyms'          => $synonyms,
            'description'       => $description,
            'prompts'           => array_values( array_slice( array_filter( array_map( 'sanitize_text_field', (array) ( $card['prompts'] ?? [] ) ) ), 0, 5 ) ),
            'response_template' => $response_tpl,
        ];
        $saved['version'] = '1.2.0';
        $saved['updated_at'] = function_exists( 'current_time' ) ? current_time( 'mysql' ) : gmdate( 'Y-m-d H:i:s' );
        update_option( self::OPTION, $saved, false );
        return $saved['categories'][ $id ];
    }

    public static function generate_preview( array $input = [] ) {
        $admin_prompt = trim( sanitize_textarea_field( (string) ( $input['admin_prompt'] ?? '' ) ) );
        $categories   = self::get_categories();
        if ( empty( $categories ) ) {
            return new WP_Error( 'sa_category_templates_no_categories', 'لم يتم العثور على تصنيفات WooCommerce صالحة.', [ 'status' => 400 ] );
        }

        $allowed_keys = self::template_keys();
        $system_prompt = "أنت كاتب قوالب ردود لمتجر WooCommerce عربي.\n"
            . "أعد JSON فقط دون Markdown أو شرح خارجي.\n"
            . "أنشئ كائناً باسم templates، ومفتاحاً لكل نوع من الأنواع التالية: " . implode( ', ', $allowed_keys ) . ".\n"
            . "كل قيمة يجب أن تكون نصاً عربياً قصيراً قابلاً للإرسال للعميل.\n"
            . "استخدم المتغيرات المسموحة فقط: {category_name}, {category_url}, {product_count}, {products_list}, {children_categories}, {active_filters}, {budget}, {store_name}.\n"
            . "لا تخترع أسعاراً أو أعداداً أو روابط أو أسماء تصنيفات. لا تستخدم HTML ولا وعوداً طبية.\n"
            . "لا تحفظ شيئاً ولا تنفذ أي عملية شراء؛ هذه معاينة إدارية فقط.";

        $payload = wp_json_encode( [
            'admin_prompt' => $admin_prompt,
            'categories'   => $categories,
            'template_keys'=> $allowed_keys,
        ], JSON_UNESCAPED_UNICODE );

        $raw = null;
        if ( function_exists( 'apply_filters' ) ) {
            $raw = apply_filters( 'sa_category_response_templates_ai_override', null, $system_prompt, $payload );
        }
        if ( null === $raw && class_exists( 'Core_Gemini' ) ) {
            $raw = Core_Gemini::chat( [ [ 'role' => 'user', 'content' => (string) $payload ] ], $system_prompt, false );
        }

        $parsed = self::extract_json( is_string( $raw ) ? $raw : '' );
        $source = 'llm';
        if ( ! is_array( $parsed ) ) {
            $source = 'safe_fallback';
            $parsed = self::fallback_templates();
        }

        $validated = self::validate( $parsed );
        if ( is_wp_error( $validated ) ) {
            return $validated;
        }
        return [
            'source'     => $source,
            'templates'  => $validated,
            'categories' => $categories,
            'status'     => 'pending_admin_approval',
        ];
    }

    public static function save( array $templates ) {
        $validated = self::validate( [ 'templates' => $templates ] );
        if ( is_wp_error( $validated ) ) {
            return $validated;
        }
        $existing = self::get_saved();
        $record = array_merge( $existing, [
            'version'    => '1.2.0',
            'updated_at' => function_exists( 'current_time' ) ? current_time( 'mysql' ) : gmdate( 'Y-m-d H:i:s' ),
            'templates'  => $validated,
        ] );
        update_option( self::OPTION, $record, false );
        return $record;
    }

    public static function template_keys() {
        return [ 'category_browse', 'category_empty', 'category_ambiguous', 'category_filtered', 'more_products', 'no_results' ];
    }

    private static function get_categories() {
        if ( ! function_exists( 'get_terms' ) ) {
            return [];
        }
        $terms = get_terms( [ 'taxonomy' => 'product_cat', 'hide_empty' => false, 'number' => 200, 'orderby' => 'menu_order', 'order' => 'ASC' ] );
        if ( is_wp_error( $terms ) || ! is_array( $terms ) ) {
            return [];
        }
        $out = [];
        foreach ( $terms as $term ) {
            $out[] = [
                'id'     => (int) $term->term_id,
                'name'   => sanitize_text_field( (string) $term->name ),
                'slug'   => sanitize_title( (string) $term->slug ),
                'parent' => (int) $term->parent,
                'count'  => (int) $term->count,
                'url'    => function_exists( 'get_term_link' ) ? (string) get_term_link( $term ) : '',
            ];
        }
        $by_parent = [];
        foreach ( $out as $item ) {
            $by_parent[ (int) $item['parent'] ][] = $item;
        }
        $ordered = [];
        $walk = function( $parent, $depth ) use ( &$walk, &$ordered, $by_parent ) {
            foreach ( (array) ( $by_parent[ (int) $parent ] ?? [] ) as $item ) {
                $item['depth'] = (int) $depth;
                $ordered[] = $item;
                $walk( (int) $item['id'], $depth + 1 );
            }
        };
        $walk( 0, 0 );
        return count( $ordered ) === count( $out ) ? $ordered : $out;
    }

    private static function validate( array $payload ) {
        $raw = is_array( $payload['templates'] ?? null ) ? $payload['templates'] : $payload;
        $out = [];
        foreach ( self::template_keys() as $key ) {
            $value = is_string( $raw[ $key ] ?? null ) ? trim( $raw[ $key ] ) : '';
            if ( '' === $value ) {
                return new WP_Error( 'sa_category_template_missing', 'القالب ناقص: ' . $key, [ 'status' => 422 ] );
            }
            $value = wp_strip_all_tags( $value );
            if ( strlen( $value ) > 2000 ) {
                return new WP_Error( 'sa_category_template_too_long', 'القالب طويل جداً: ' . $key, [ 'status' => 422 ] );
            }
            preg_match_all( '/\{([a-z_]+)\}/', $value, $matches );
            $allowed = [ 'category_name', 'category_url', 'product_count', 'products_list', 'children_categories', 'active_filters', 'budget', 'store_name' ];
            foreach ( (array) ( $matches[1] ?? [] ) as $placeholder ) {
                if ( ! in_array( $placeholder, $allowed, true ) ) {
                    return new WP_Error( 'sa_category_template_placeholder', 'متغير غير مسموح في ' . $key . ': {' . $placeholder . '}', [ 'status' => 422 ] );
                }
            }
            $out[ $key ] = $value;
        }
        return $out;
    }

    private static function fallback_templates() {
        return [ 'templates' => [
            'category_browse'  => '📂 *{category_name}*\n\nوجدت لك {product_count} منتجات متاحة:\n\n{products_list}\n\nهل تريد تصفية النتائج حسب السعر أو اللون أو المقاس؟',
            'category_empty'   => 'لم أجد منتجات متاحة حالياً ضمن تصنيف *{category_name}*. يمكنني البحث لك في قسم قريب أو اقتراح بدائل.',
            'category_ambiguous'=> 'وجدت أكثر من تصنيف قريب من طلبك:\n\n{children_categories}\n\nأي تصنيف تقصد؟',
            'category_filtered'=> '🔎 هذه المنتجات المطابقة في قسم *{category_name}*:\n\n{products_list}\n\n{active_filters}\nهل تريد عرض المزيد أو مقارنة منتجين؟',
            'more_products'    => 'هذه خيارات إضافية من قسم *{category_name}*:\n\n{products_list}\n\nهل تريد تضييق البحث بمواصفة أخرى؟',
            'no_results'       => 'لم أجد نتيجة مطابقة في قسم *{category_name}*. يمكنني اقتراح بدائل من تصنيف قريب.',
        ] ];
    }

    private static function extract_json( $raw ) {
        $raw = trim( (string) $raw );
        if ( '' === $raw ) return null;
        $decoded = json_decode( $raw, true );
        if ( is_array( $decoded ) ) return $decoded;
        $start = strpos( $raw, '{' );
        $end   = strrpos( $raw, '}' );
        if ( false !== $start && false !== $end && $end > $start ) {
            $decoded = json_decode( substr( $raw, $start, $end - $start + 1 ), true );
            return is_array( $decoded ) ? $decoded : null;
        }
        return null;
    }
}
