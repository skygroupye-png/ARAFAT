<?php
/**
 * Smart Advisor - Intent-First Hybrid Unified Product Search
 *
 * Implements the 3-stage Intent-First search pipeline driven by SA_Agent_Core::analyze_need():
 *   Stage A: Need, purpose, specs, dialect & budget-constrained semantic search
 *   Stage B: Keyword, synonym & stem fallback when Stage A is empty/low-confidence/vague
 *   Stage C: Closest WooCommerce subcategory card + safe in-category alternatives
 *
 * Enforces strict real-WooCommerce grounding, budget_max ceilings, suitability &
 * skincare medical-safety guardrails (blocking unsafe items like زيت السعد for
 * oily/acne skin), and zero-repeat pagination across "أرسل المزيد".
 *
 * @package SmartAdvisor
 */
if ( ! defined( 'ABSPATH' ) ) exit;

class SA_Unified_Product_Search {

    const MAX_RESULTS = 3;
    const POOL_LIMIT  = 80;

    /**
     * Lazy-load core service dependencies so unit tests loading selective files still succeed.
     */
    public static function ensure_dependencies_loaded() {
        $deps = [
            'SA_Agent_Core'             => __DIR__ . '/class-agent-core.php',
            'SA_Taxonomy_Tree_Resolver' => __DIR__ . '/class-taxonomy-tree-resolver.php',
            'Service_Smart_Search'      => __DIR__ . '/class-smart-search.php',
        ];
        foreach ( $deps as $class => $path ) {
            if ( ! class_exists( $class ) && is_readable( $path ) ) {
                require_once $path;
            }
        }
    }

    /**
     * Determine whether SA_Category_Intent_Service should route a turn through
     * the unified Intent-First Hybrid pipeline while keeping legacy Category Browse
     * ("اشتي حذاء رجالي", "أريد مخدة") and exact-product ("فهرنهايت") flows intact.
     *
     * @param array $need
     * @param array $extracted
     * @param array $ctx
     * @return bool
     */
    public static function should_handle_turn( array $need, array $extracted = [], array $ctx = [] ) {
        $purpose     = (string) ( $need['purpose'] ?? '' );
        $intent_type = (string) ( $need['intent_type'] ?? 'product_search' );
        $specs       = is_array( $need['specs'] ?? null ) ? $need['specs'] : [];
        $budget_max  = $need['budget_max'] ?? null;

        if ( ! empty( $need['is_vague_need'] ) ) {
            return true;
        }
        if ( 'recommendation' === $intent_type || ! empty( $specs['skin_type'] ) || ! empty( $specs['skin_concerns'] ) ) {
            return true;
        }
        if ( in_array( $purpose, [
            'skincare_oily_acne',
            'skincare_oily',
            'skincare_dry',
            'skincare_general',
            'kitchen_organization',
            'kitchen_general',
            'footwear_sandal',
            'footwear_slipper',
            'daily_wear',
        ], true ) ) {
            return true;
        }
        if ( null !== $budget_max && (float) $budget_max > 0 ) {
            if ( '' !== $purpose || '' !== (string) ( $need['product_type'] ?? '' ) || '' !== (string) ( $need['category_hint'] ?? '' ) || ! empty( $extracted['resolved_term'] ) ) {
                return true;
            }
        }
        return false;
    }

    /**
     * Execute full Intent-First Hybrid Search (Stages A -> B -> C).
     *
     * @param string|array $message_or_need
     * @param array        $context
     * @param array        $config
     * @return array
     */
    public static function search( $message_or_need, array $context = [], array $config = [] ) {
        self::ensure_dependencies_loaded();

        if ( ! class_exists( 'WooCommerce' ) || ! function_exists( 'wc_get_product' ) ) {
            return self::empty_unavailable_result( $context, 'عذراً، بيانات المتجر غير متاحة حالياً.' );
        }

        if ( is_array( $message_or_need ) ) {
            $need        = $message_or_need;
            $raw_message = (string) ( $need['raw_message'] ?? $need['search_keywords'] ?? $need['product_type'] ?? '' );
        } else {
            $raw_message = trim( (string) $message_or_need );
            $need        = class_exists( 'SA_Agent_Core' )
                ? SA_Agent_Core::analyze_need( [
                    'message'        => $raw_message,
                    'active_context' => $context,
                ] )
                : [ 'raw_message' => $raw_message ];
        }

        if ( ! empty( $need['is_more_request'] ) && ( ! empty( $context['last_need_profile'] ) || ! empty( $context['shown_product_ids'] ) ) ) {
            return self::continue_more( $context, $config );
        }

        $ctx           = self::normalize_context( $context );
        $exclude_ids   = [];
        $budget_max    = ( isset( $need['budget_max'] ) && is_numeric( $need['budget_max'] ) && (float) $need['budget_max'] > 0 )
            ? (float) $need['budget_max']
            : null;
        $specs         = is_array( $need['specs'] ?? null ) ? $need['specs'] : [];
        $gender        = (string) ( $specs['gender'] ?? '' );
        $sort_by       = (string) ( $need['sort_by'] ?? 'relevance' );

        // 1) Resolve best candidate WooCommerce category via hierarchical tree + domain signals.
        $resolved_term = self::resolve_category_for_need( $need, $ctx );

        // 2) Stage A: Need & spec-constrained candidate discovery & suitability scoring.
        $pool_a = self::collect_candidate_products( $need, $resolved_term, $exclude_ids, false );
        $eval_a = self::evaluate_candidates( $pool_a, $need, $resolved_term );

        $matches            = $eval_a['matches'];
        $alternatives       = $eval_a['alternatives'];
        $budget_exceeded    = $eval_a['budget_exceeded'];
        $blocked_unsuitable = $eval_a['blocked_unsuitable'];
        $search_stage       = 'A_need';

        // 3) Stage B: Automatic keyword / synonym / stem fallback if Stage A lacked primary matches or query is vague.
        if ( empty( $matches ) || ! empty( $need['is_vague_need'] ) || (float) ( $need['confidence'] ?? 1.0 ) < 0.72 ) {
            $seen_pool_ids = array_map( function( $p ) {
                return (int) ( $p['id'] ?? 0 );
            }, $pool_a );
            $pool_b = self::collect_candidate_products( $need, $resolved_term, array_merge( $exclude_ids, $seen_pool_ids ), true );
            if ( ! empty( $pool_b ) ) {
                $eval_b = self::evaluate_candidates( array_merge( $pool_a, $pool_b ), $need, $resolved_term, true );
                if ( count( $eval_b['matches'] ) > count( $matches ) || count( $eval_b['alternatives'] ) > count( $alternatives ) ) {
                    $matches            = $eval_b['matches'];
                    $alternatives       = $eval_b['alternatives'];
                    $budget_exceeded    = max( $budget_exceeded, $eval_b['budget_exceeded'] );
                    $blocked_unsuitable = max( $blocked_unsuitable, $eval_b['blocked_unsuitable'] );
                    $search_stage       = 'B_keyword_fallback';
                }
            }
        }

        // Strict ranking of Matches and Alternatives separately so Matches ALWAYS come before Alternatives.
        $allow_alternatives = ! class_exists( 'SA_Search_Settings_Admin' ) || SA_Search_Settings_Admin::is_enabled( 'alternatives_fallback_enabled', true );

        $matches      = self::sort_evaluated_items( $matches, $sort_by );
        $alternatives = $allow_alternatives ? self::sort_evaluated_items( $alternatives, $sort_by ) : [];

        // 4) Stage C: Resolve closest specific subcategory (prefer leaf category over broad parent).
        $final_term    = self::refine_most_specific_term( $resolved_term, array_merge( $matches, $alternatives ), $need );
        $category_card = self::build_category_card( $final_term, $need );

        // If no matches and no alternatives yet, check safe in-category alternatives strictly obeying suitability & budget.
        if ( $allow_alternatives && empty( $matches ) && empty( $alternatives ) && is_array( $final_term ) && ! empty( $final_term['term_id'] ) ) {
            $cat_pool = self::fetch_products_in_term( (int) $final_term['term_id'], $exclude_ids );
            $eval_c   = self::evaluate_candidates( $cat_pool, $need, $final_term, true );
            $matches      = self::sort_evaluated_items( $eval_c['matches'], $sort_by );
            $alternatives = self::sort_evaluated_items( $eval_c['alternatives'], $sort_by );
            $budget_exceeded    = max( $budget_exceeded, $eval_c['budget_exceeded'] );
            $blocked_unsuitable = max( $blocked_unsuitable, $eval_c['blocked_unsuitable'] );
            if ( ! empty( $matches ) || ! empty( $alternatives ) ) {
                $search_stage = 'B_keyword_fallback';
            } else {
                $search_stage = 'C_category_only';
            }
        } elseif ( empty( $matches ) && empty( $alternatives ) ) {
            $search_stage = 'C_category_only';
        }

        // Compose ordered result list (Matches first -> Alternatives second), max MAX_RESULTS per turn.
        $matches_out = [];
        foreach ( $matches as $m ) {
            $m['is_alternative'] = false;
            $matches_out[] = self::normalize_product_item( $m );
        }
        $alts_out = [];
        foreach ( $alternatives as $a ) {
            $a['is_alternative'] = true;
            if ( empty( $a['alternative_reasons'] ) ) {
                $a['alternative_reasons'] = [ 'خيار قريب ومناسب لطلبك في المتجر' ];
            }
            $alts_out[] = self::normalize_product_item( $a );
        }

        $ordered_all    = array_merge( $matches_out, $alts_out );
        $listed         = array_slice( $ordered_all, 0, self::MAX_RESULTS );
        $listed_matches = [];
        $listed_alts    = [];
        $shown_now      = [];
        $candidate_ids  = [];

        foreach ( $ordered_all as $op ) {
            $oid = (int) ( $op['id'] ?? 0 );
            if ( $oid > 0 && ! in_array( $oid, $candidate_ids, true ) ) {
                $candidate_ids[] = $oid;
            }
            if ( count( $candidate_ids ) >= 24 ) {
                break;
            }
        }

        foreach ( $listed as $item ) {
            $pid = (int) ( $item['id'] ?? 0 );
            if ( $pid > 0 ) {
                $shown_now[] = $pid;
            }
            if ( ! empty( $item['is_alternative'] ) ) {
                $listed_alts[] = $item;
            } else {
                $listed_matches[] = $item;
            }
        }

        $has_more = count( $ordered_all ) > count( $listed );

        // 5) Persist clean session context for "أرسل المزيد" & follow-up continuity.
        $next_ctx = self::empty_context_template();
        $next_ctx['product_type']         = (string) ( $need['product_type'] ?: ( $final_term['name'] ?? '' ) );
        $next_ctx['gender']               = '' !== $gender ? $gender : null;
        $next_ctx['category_id']          = is_array( $final_term ) ? (int) ( $final_term['term_id'] ?? 0 ) : null;
        $next_ctx['category_name']        = is_array( $final_term ) ? (string) ( $final_term['name'] ?? '' ) : null;
        $next_ctx['category_url']         = is_array( $final_term ) ? (string) ( $final_term['url'] ?? '' ) : null;
        $next_ctx['category_image']       = is_array( $category_card ) ? (string) ( $category_card['image'] ?? '' ) : '';
        $next_ctx['parent_category_id']   = is_array( $final_term ) && ! empty( $final_term['parent_id'] ) ? (int) $final_term['parent_id'] : null;
        $next_ctx['parent_category_name'] = is_array( $final_term ) && ! empty( $final_term['parent_name'] ) ? (string) $final_term['parent_name'] : null;
        $next_ctx['category_path']        = is_array( $final_term ) ? (string) ( $final_term['category_path'] ?? $final_term['name'] ?? '' ) : null;
        $next_ctx['category_level']       = is_array( $final_term ) ? (int) ( $final_term['category_level'] ?? 0 ) : 0;
        $next_ctx['domain']               = is_array( $final_term ) ? (string) ( $final_term['domain'] ?? 'general' ) : 'general';
        $next_ctx['filters']              = array_filter( [
            'style'      => (string) ( $specs['style'] ?? '' ),
            'color'      => (string) ( $specs['color'] ?? '' ),
            'size'       => (string) ( $specs['size'] ?? '' ),
            'brand'      => (string) ( $specs['brand'] ?? '' ),
            'budget_max' => $budget_max,
            'sort_by'    => $sort_by,
        ], function( $v ) {
            return null !== $v && '' !== $v;
        } );
        $next_ctx['shown_product_ids']     = $shown_now;
        $next_ctx['last_product_ids']      = $shown_now;
        $next_ctx['candidate_product_ids'] = $candidate_ids;
        $next_ctx['last_need_profile']     = $need;
        $next_ctx['clarification_needed']  = ! empty( $need['clarifying_question'] );
        $next_ctx['sort_by']               = $sort_by;
        $next_ctx['display_mode']          = 'cards';
        $next_ctx['last_result_mode']      = ! empty( $listed ) ? 'hybrid_search' : 'category_only';
        $next_ctx['last_intent']           = 'PRODUCT_SEARCH';
        $next_ctx['context_updated_at']    = time();

        $reply = self::compose_reply( $need, $listed_matches, $listed_alts, $category_card, $has_more, $budget_exceeded, $blocked_unsuitable, false, $config );
        $next_ctx['last_reply_hash'] = md5( $reply );

        return self::build_response_payload(
            'PRODUCT_SEARCH',
            $reply,
            $next_ctx,
            $listed,
            $listed_matches,
            $listed_alts,
            $category_card,
            $need,
            $search_stage,
            [
                'has_more'           => $has_more,
                'budget_exceeded'    => $budget_exceeded,
                'blocked_unsuitable' => $blocked_unsuitable,
            ]
        );
    }

    /**
     * Continue pagination ("أرسل المزيد") using the prior Need Profile, category,
     * and filters while strictly excluding all previously shown_product_ids.
     *
     * @param array $context
     * @param array $config
     * @return array
     */
    public static function continue_more( array $context, array $config = [] ) {
        self::ensure_dependencies_loaded();

        $ctx  = self::normalize_context( $context );
        $need = is_array( $ctx['last_need_profile'] ?? null ) ? $ctx['last_need_profile'] : [];
        if ( empty( $need ) ) {
            $need = [
                'intent_type'       => 'product_search',
                'product_type'      => (string) ( $ctx['product_type'] ?? '' ),
                'purpose'           => '',
                'specs'             => [
                    'gender' => (string) ( $ctx['gender'] ?? '' ),
                    'style'  => (string) ( $ctx['filters']['style'] ?? '' ),
                    'color'  => (string) ( $ctx['filters']['color'] ?? '' ),
                    'size'   => (string) ( $ctx['filters']['size'] ?? '' ),
                    'brand'  => (string) ( $ctx['filters']['brand'] ?? '' ),
                ],
                'budget_max'        => $ctx['filters']['budget_max'] ?? null,
                'sort_by'           => (string) ( $ctx['sort_by'] ?? 'relevance' ),
                'category_hint'     => (string) ( $ctx['category_name'] ?? '' ),
                'suitability_rules' => [],
                'search_keywords'   => (string) ( $ctx['product_type'] ?? $ctx['category_name'] ?? '' ),
            ];
        }

        $shown_ids     = array_values( array_unique( array_filter( array_map( 'intval', (array) ( $ctx['shown_product_ids'] ?? [] ) ) ) ) );
        $candidate_ids = array_values( array_unique( array_filter( array_map( 'intval', (array) ( $ctx['candidate_product_ids'] ?? [] ) ) ) ) );
        $remaining_ids = array_values( array_diff( $candidate_ids, $shown_ids ) );

        $resolved_term = null;
        if ( ! empty( $ctx['category_id'] ) && class_exists( 'SA_Taxonomy_Tree_Resolver' ) ) {
            $resolved_term = SA_Taxonomy_Tree_Resolver::resolve_term_by_id( (int) $ctx['category_id'] );
        }
        if ( null === $resolved_term && ! empty( $ctx['category_url'] ) && ! empty( $ctx['category_name'] ) ) {
            $resolved_term = [
                'term_id'     => (int) ( $ctx['category_id'] ?? 0 ),
                'name'        => (string) $ctx['category_name'],
                'url'         => (string) $ctx['category_url'],
                'parent_id'   => (int) ( $ctx['parent_category_id'] ?? 0 ),
                'parent_name' => (string) ( $ctx['parent_category_name'] ?? '' ),
                'image'       => (string) ( $ctx['category_image'] ?? '' ),
                'domain'      => (string) ( $ctx['domain'] ?? 'general' ),
            ];
        }

        // Re-hydrate remaining saved candidate IDs first with LIVE WooCommerce stock/prices/budget.
        $pool = [];
        if ( ! empty( $remaining_ids ) && function_exists( 'wc_get_product' ) ) {
            foreach ( $remaining_ids as $rid ) {
                $wc = wc_get_product( $rid );
                if ( $wc ) {
                    $pool[ $rid ] = $wc;
                }
            }
        }
        if ( empty( $pool ) ) {
            $pool = self::collect_candidate_products( $need, $resolved_term, $shown_ids, true );
        }

        $eval         = self::evaluate_candidates( $pool, $need, $resolved_term, true );
        $sort_by      = (string) ( $ctx['sort_by'] ?? $need['sort_by'] ?? 'relevance' );
        $matches      = self::sort_evaluated_items( $eval['matches'], $sort_by );
        $alternatives = self::sort_evaluated_items( $eval['alternatives'], $sort_by );

        // Enforce strict exclusion of already shown IDs.
        $matches      = self::exclude_product_ids( $matches, $shown_ids );
        $alternatives = self::exclude_product_ids( $alternatives, $shown_ids );

        $matches_out = array_map( function( $m ) {
            $m['is_alternative'] = false;
            return self::normalize_product_item( $m );
        }, $matches );
        $alts_out = array_map( function( $a ) {
            $a['is_alternative'] = true;
            return self::normalize_product_item( $a );
        }, $alternatives );

        $ordered_all = array_merge( $matches_out, $alts_out );
        $listed      = array_slice( $ordered_all, 0, self::MAX_RESULTS );
        $category_card = self::build_category_card( $resolved_term, $need );

        $listed_matches = [];
        $listed_alts    = [];
        $new_ids        = [];
        foreach ( $listed as $item ) {
            $pid = (int) ( $item['id'] ?? 0 );
            if ( $pid > 0 ) {
                $new_ids[] = $pid;
                if ( ! in_array( $pid, $shown_ids, true ) ) {
                    $shown_ids[] = $pid;
                }
            }
            if ( ! empty( $item['is_alternative'] ) ) {
                $listed_alts[] = $item;
            } else {
                $listed_matches[] = $item;
            }
        }

        $ctx['shown_product_ids']  = $shown_ids;
        $ctx['last_product_ids']   = $new_ids;
        $ctx['last_intent']        = 'MORE_PRODUCTS';
        $ctx['context_updated_at'] = time();

        if ( empty( $listed ) ) {
            $cat_link = is_array( $category_card ) && ! empty( $category_card['url'] )
                ? "\n\n🔗 يمكنك تصفح القسم كاملاً عبر الرابط: " . $category_card['url']
                : '';
            $reply = 'لا توجد منتجات إضافية متوفرة ومناسبة لبحثك الحالي غير التي عرضتها لك سابقاً.' . $cat_link . "\nهل ترغب في تعديل الميزانية أو تجربة مواصفات أخرى؟";
            $ctx['last_reply_hash'] = md5( $reply );
            return self::build_response_payload(
                'MORE_PRODUCTS',
                $reply,
                $ctx,
                [],
                [],
                [],
                $category_card,
                $need,
                'more_pagination',
                [ 'has_more' => false ]
            );
        }

        $has_more = count( $ordered_all ) > count( $listed );
        $reply    = self::compose_reply( $need, $listed_matches, $listed_alts, $category_card, $has_more, $eval['budget_exceeded'], $eval['blocked_unsuitable'], true, $config );
        $ctx['last_reply_hash'] = md5( $reply );

        return self::build_response_payload(
            'MORE_PRODUCTS',
            $reply,
            $ctx,
            $listed,
            $listed_matches,
            $listed_alts,
            $category_card,
            $need,
            'more_pagination',
            [ 'has_more' => $has_more ]
        );
    }

    // -------------------------------------------------------------------------
    // Category Resolution & Candidate Discovery
    // -------------------------------------------------------------------------

    private static function resolve_category_for_need( array $need, array $ctx ) {
        if ( ! class_exists( 'SA_Taxonomy_Tree_Resolver' ) ) {
            return null;
        }
        $tree = SA_Taxonomy_Tree_Resolver::build_tree();
        if ( empty( $tree ) ) {
            return null;
        }

        $specs         = is_array( $need['specs'] ?? null ) ? $need['specs'] : [];
        $gender        = '' !== (string) ( $specs['gender'] ?? '' ) ? (string) $specs['gender'] : null;
        $category_hint = trim( (string) ( $need['category_hint'] ?? '' ) );
        $product_type  = trim( (string) ( $need['product_type'] ?? '' ) );
        $purpose       = (string) ( $need['purpose'] ?? '' );
        $raw_message   = (string) ( $need['raw_message'] ?? '' );

        $queries = array_values( array_unique( array_filter( [
            $category_hint,
            trim( $product_type . ( null !== $gender ? ' ' . $gender : '' ) ),
            $raw_message,
        ] ) ) );

        $best_term  = null;
        $best_score = -1;

        $concerns     = is_array( $specs['skin_concerns'] ?? null ) ? $specs['skin_concerns'] : [];
        $asks_wrinkle = (bool) preg_match( '/(?:تجاعيد|شيخوخه|wrinkle|anti.?aging)/u', self::norm( $raw_message ) );

        foreach ( $queries as $q ) {
            $res = SA_Taxonomy_Tree_Resolver::resolve_hierarchical( $q, $ctx, $gender, [ 'style' => $specs['style'] ?? '' ] );
            $term = is_array( $res['term'] ?? null ) ? $res['term'] : null;
            if ( null !== $term ) {
                $tname_norm = self::norm( (string) $term['name'] );
                if ( in_array( 'acne', $concerns, true ) && ! $asks_wrinkle && preg_match( '/(?:تجاعيد|شيخوخه|wrinkle|anti.?aging)/u', $tname_norm ) ) {
                    continue;
                }
                $score = (int) ( $term['category_level'] ?? 0 ) * 40 + ( ! empty( $term['parent_id'] ) ? 30 : 0 );
                if ( null !== $gender && false !== strpos( $tname_norm, self::norm( $gender ) ) ) {
                    $score += 60;
                }
                if ( 'kitchen_organization' === $purpose && preg_match( '/(?:منظم|تنظيم|ترتيب)/u', $tname_norm ) ) {
                    $score += 90;
                }
                if ( 'footwear_sandal' === $purpose && preg_match( '/(?:صندل|صنادل)/u', $tname_norm ) ) {
                    $score += 90;
                }
                if ( in_array( 'acne', $concerns, true ) && preg_match( '/(?:حبوب|حب الشباب|بثور|بشره|عنايه)/u', $tname_norm ) ) {
                    $score += 120;
                }
                if ( $score > $best_score ) {
                    $best_score = $score;
                    $best_term  = $term;
                }
            }
        }

        // Purpose-specific direct tree scan when hierarchical resolver picked a sibling or lacked keyword match
        if ( null === $best_term || $best_score < 60 ) {
            $best_tree_score = -1;
            $best_tree_node  = null;
            foreach ( $tree as $node ) {
                $avail = SA_Taxonomy_Tree_Resolver::get_node_available_count( $node, $tree );
                if ( $avail <= 0 ) {
                    continue;
                }
                $nn    = (string) ( $node['name_norm'] ?? '' );
                $pn    = (string) ( $node['path_norm'] ?? '' );
                $score = 0;

                if ( 'kitchen_organization' === $purpose ) {
                    if ( preg_match( '/(?:منظم|تنظيم|ترتيب|تخزين)/u', $nn ) ) {
                        $score += 140;
                    }
                    if ( preg_match( '/(?:مطبخ)/u', $pn ) ) {
                        $score += 70;
                    }
                } elseif ( 'kitchen_general' === $purpose ) {
                    if ( preg_match( '/(?:مطبخ|اجهزه|ادوات منزل)/u', $nn ) || 'kitchen' === ( $node['domain'] ?? '' ) ) {
                        $score += 100;
                    }
                } elseif ( 0 === strpos( $purpose, 'skincare' ) ) {
                    if ( in_array( 'acne', $concerns, true ) && ! $asks_wrinkle && preg_match( '/(?:تجاعيد|شيخوخه|wrinkle|anti.?aging)/u', $nn ) ) {
                        continue;
                    }
                    if ( in_array( 'acne', $concerns, true ) && preg_match( '/(?:حبوب|حب الشباب|بثور|acne|blemish)/u', $nn ) ) {
                        $score += 220;
                    } elseif ( preg_match( '/(?:عنايه بالبشره|بشره|غسول|سيروم|skincare)/u', $nn ) ) {
                        $score += 140;
                    } elseif ( 'beauty' === ( $node['domain'] ?? '' ) ) {
                        $score += 50;
                    }
                } elseif ( 'صندل' === $product_type || 'footwear_sandal' === $purpose ) {
                    if ( preg_match( '/(?:صندل|صنادل)/u', $nn ) ) {
                        $score += 140;
                    } elseif ( 'shoes' === ( $node['domain'] ?? '' ) ) {
                        $score += 50;
                    }
                }

                if ( $score <= 0 ) {
                    continue;
                }

                if ( null !== $gender ) {
                    if ( false !== strpos( $nn, self::norm( $gender ) ) ) {
                        $score += 80;
                    } elseif ( 'رجالي' === $gender && preg_match( '/(?:نسائي|حريمي|بناتي)/u', $nn ) ) {
                        $score -= 200;
                    } elseif ( 'نسائي' === $gender && preg_match( '/(?:رجالي|رجال)/u', $nn ) ) {
                        $score -= 200;
                    }
                }
                $score += (int) ( $node['depth'] ?? 0 ) * 25;

                if ( $score > $best_tree_score ) {
                    $best_tree_score = $score;
                    $best_tree_node  = $node;
                }
            }
            if ( null !== $best_tree_node && $best_tree_score > $best_score ) {
                $best_term = SA_Taxonomy_Tree_Resolver::format_public_term( $best_tree_node, $tree );
            }
        }

        return $best_term;
    }

    private static function refine_most_specific_term( $resolved_term, array $products, array $need ) {
        if ( ! class_exists( 'SA_Taxonomy_Tree_Resolver' ) ) {
            return $resolved_term;
        }
        $cat_votes = [];
        foreach ( $products as $idx => $p ) {
            $weight = empty( $p['is_alternative'] ) ? 3 : 1;
            foreach ( (array) ( $p['category_ids'] ?? [] ) as $cid ) {
                $cid = (int) $cid;
                if ( $cid > 0 ) {
                    $cat_votes[ $cid ] = ( $cat_votes[ $cid ] ?? 0 ) + $weight;
                }
            }
        }

        $gender = ! empty( $need['specs']['gender'] ) ? (string) $need['specs']['gender'] : null;
        if ( ! empty( $cat_votes ) ) {
            $tree    = SA_Taxonomy_Tree_Resolver::build_tree();
            $top_cid = 0;
            $top_pts = -1;
            foreach ( $cat_votes as $cid => $votes ) {
                if ( ! isset( $tree[ $cid ] ) ) {
                    continue;
                }
                $node = $tree[ $cid ];
                $pts  = ( $votes * 25 ) + ( (int) ( $node['depth'] ?? 0 ) * 50 );
                // Prefer leaf subcategory matching purpose/product_type
                if ( ! empty( $need['product_type'] ) && false !== strpos( (string) $node['name_norm'], self::norm( (string) $need['product_type'] ) ) ) {
                    $pts += 90;
                }
                if ( 'kitchen_organization' === ( $need['purpose'] ?? '' ) && preg_match( '/(?:منظم|تنظيم|ترتيب)/u', (string) $node['name_norm'] ) ) {
                    $pts += 120;
                }
                if ( 0 === strpos( (string) ( $need['purpose'] ?? '' ), 'skincare' ) && preg_match( '/(?:بشره|غسول|سيروم|عنايه)/u', (string) $node['name_norm'] ) ) {
                    $pts += 120;
                }
                if ( null !== $gender ) {
                    if ( false !== strpos( (string) $node['name_norm'], self::norm( $gender ) ) ) {
                        $pts += 70;
                    } elseif ( 'رجالي' === $gender && preg_match( '/(?:نسائي|حريمي)/u', (string) $node['name_norm'] ) ) {
                        $pts -= 250;
                    }
                }
                if ( $pts > $top_pts ) {
                    $top_pts = $pts;
                    $top_cid = $cid;
                }
            }
            if ( $top_cid > 0 && isset( $tree[ $top_cid ] ) ) {
                return SA_Taxonomy_Tree_Resolver::format_public_term( $tree[ $top_cid ], $tree );
            }
        }

        return $resolved_term;
    }

    private static function collect_candidate_products( array $need, $resolved_term, array $exclude_ids, $expanded = false ) {
        $by_id = [];
        $add_list = function( $items ) use ( &$by_id, $exclude_ids ) {
            foreach ( (array) $items as $obj ) {
                if ( is_object( $obj ) && method_exists( $obj, 'get_id' ) ) {
                    $pid = (int) $obj->get_id();
                    if ( $pid > 0 && ! in_array( $pid, $exclude_ids, true ) && ! isset( $by_id[ $pid ] ) ) {
                        $by_id[ $pid ] = $obj;
                    }
                } elseif ( is_numeric( $obj ) ) {
                    $pid = (int) $obj;
                    if ( $pid > 0 && ! in_array( $pid, $exclude_ids, true ) && ! isset( $by_id[ $pid ] ) && function_exists( 'wc_get_product' ) ) {
                        $wc = wc_get_product( $pid );
                        if ( $wc ) {
                            $by_id[ $pid ] = $wc;
                        }
                    }
                }
            }
        };

        // 1) Category-scoped posts (including resolved category + direct parent when broadening Stage B)
        $cat_ids = [];
        if ( is_array( $resolved_term ) && ! empty( $resolved_term['term_id'] ) ) {
            $cat_ids[] = (int) $resolved_term['term_id'];
            if ( $expanded && ! empty( $resolved_term['parent_id'] ) ) {
                $cat_ids[] = (int) $resolved_term['parent_id'];
            }
        }
        $cat_ids = array_values( array_unique( array_filter( $cat_ids ) ) );

        foreach ( $cat_ids as $cid ) {
            $add_list( self::fetch_products_in_term( $cid, $exclude_ids ) );
        }

        // 2) Keyword / Synonym / Dialect query via wc_get_products
        if ( function_exists( 'wc_get_products' ) ) {
            $search_phrases = array_filter( array_unique( [
                trim( (string) ( $need['search_keywords'] ?? '' ) ),
                trim( (string) ( $need['product_type'] ?? '' ) ),
            ] ) );
            foreach ( array_slice( $search_phrases, 0, 2 ) as $phrase ) {
                $found = wc_get_products( [
                    'status'       => 'publish',
                    'limit'        => 40,
                    'return'       => 'objects',
                    's'            => $phrase,
                    'stock_status' => 'instock',
                ] );
                $add_list( $found );
            }

            // 3) Bounded catalog-wide safety sweep (necessary for semantic/purpose queries like skincare or kitchen org
            //    where product titles use specific names/ingredients not matching literal prompt words).
            $all = wc_get_products( [
                'status'       => 'publish',
                'limit'        => self::POOL_LIMIT,
                'return'       => 'objects',
                'stock_status' => 'instock',
            ] );
            $add_list( $all );
        }

        return $by_id;
    }

    private static function fetch_products_in_term( $term_id, array $exclude_ids ) {
        $term_id = absint( $term_id );
        if ( $term_id <= 0 ) {
            return [];
        }
        $out = [];
        if ( function_exists( 'get_posts' ) ) {
            $ids = get_posts( [
                'post_type'      => 'product',
                'post_status'    => 'publish',
                'posts_per_page' => self::POOL_LIMIT,
                'fields'         => 'ids',
                'no_found_rows'  => true,
                'post__not_in'   => $exclude_ids,
                'tax_query'      => [
                    [
                        'taxonomy'         => 'product_cat',
                        'field'            => 'term_id',
                        'terms'            => [ $term_id ],
                        'include_children' => true,
                        'operator'         => 'IN',
                    ],
                ],
            ] );
            foreach ( (array) $ids as $id ) {
                if ( function_exists( 'wc_get_product' ) ) {
                    $wc = wc_get_product( (int) $id );
                    if ( $wc ) {
                        $out[] = $wc;
                    }
                }
            }
        }
        if ( empty( $out ) && function_exists( 'wc_get_products' ) && function_exists( 'get_term' ) ) {
            $term = get_term( $term_id, 'product_cat' );
            if ( is_object( $term ) && ! is_wp_error( $term ) && ! empty( $term->slug ) ) {
                $res = wc_get_products( [
                    'status'       => 'publish',
                    'limit'        => self::POOL_LIMIT,
                    'return'       => 'objects',
                    'category'     => [ (string) $term->slug ],
                    'stock_status' => 'instock',
                ] );
                if ( is_array( $res ) ) {
                    $out = $res;
                }
            }
        }
        return $out;
    }

    // -------------------------------------------------------------------------
    // Stage A / B Suitability Classification & Scoring
    // -------------------------------------------------------------------------

    private static function evaluate_candidates( array $pool, array $need, $resolved_term, $expanded = false ) {
        $budget_max         = ( isset( $need['budget_max'] ) && is_numeric( $need['budget_max'] ) && (float) $need['budget_max'] > 0 )
            ? (float) $need['budget_max']
            : null;
        $matches            = [];
        $alternatives       = [];
        $seen_ids           = [];
        $budget_exceeded    = 0;
        $blocked_unsuitable = 0;

        foreach ( $pool as $wc ) {
            if ( ! is_object( $wc ) || ! method_exists( $wc, 'get_id' ) ) {
                continue;
            }
            $pid = (int) $wc->get_id();
            if ( $pid <= 0 || isset( $seen_ids[ $pid ] ) ) {
                continue;
            }
            $seen_ids[ $pid ] = true;

            $card = self::enrich_wc_product( $wc );
            if ( ! is_array( $card ) ) {
                continue;
            }
            if ( empty( $card['is_visible'] ) || empty( $card['is_purchasable'] ) || empty( $card['is_in_stock'] ) ) {
                continue;
            }
            $price = (float) ( $card['price_numeric'] ?? 0 );
            if ( $price <= 0 ) {
                continue;
            }

            $suit = self::classify_product_suitability( $card, $need, $resolved_term, $expanded );
            if ( 'unsuitable' === $suit['status'] ) {
                $blocked_unsuitable++;
                continue;
            }

            // Strict budget_max ceiling check (AFTER suitability check so budget_exceeded counts ONLY actually relevant items!)
            if ( null !== $budget_max && $price > $budget_max ) {
                $budget_exceeded++;
                continue;
            }

            $card['relevance_score']      = (int) $suit['score'];
            $card['recommendation_score'] = (int) $suit['score'];
            $card['suitability_reasons']  = $suit['reasons'];
            $card['recommendation_reasons'] = $suit['reasons'];

            if ( 'match' === $suit['status'] ) {
                $card['is_alternative'] = false;
                $matches[]              = $card;
            } else {
                $card['is_alternative']      = true;
                $card['alternative_reasons'] = ! empty( $suit['reasons'] ) ? $suit['reasons'] : [ 'خيار بديل قريب لطلبك' ];
                $alternatives[]              = $card;
            }
        }

        return [
            'matches'            => $matches,
            'alternatives'       => $alternatives,
            'budget_exceeded'    => $budget_exceeded,
            'blocked_unsuitable' => $blocked_unsuitable,
        ];
    }

    /**
     * Three-way product suitability classification:
     *   - match:       satisfies purpose + specs + gender + safety guardrails
     *   - alternative: safe close in-domain option when exact match is limited
     *   - unsuitable:  strictly excluded from customer replies & cards
     *
     * @param array      $card
     * @param array      $need
     * @param array|null $resolved_term
     * @param bool       $expanded
     * @return array{status:string,score:int,reasons:string[],reject_reason:string}
     */
    public static function classify_product_suitability( array $card, array $need, $resolved_term = null, $expanded = false ) {
        $purpose     = (string) ( $need['purpose'] ?? '' );
        $ptype       = (string) ( $need['product_type'] ?? '' );
        $specs       = is_array( $need['specs'] ?? null ) ? $need['specs'] : [];
        $rules       = is_array( $need['suitability_rules'] ?? null ) ? $need['suitability_rules'] : [];
        $gender      = (string) ( $specs['gender'] ?? '' );
        $style       = (string) ( $specs['style'] ?? '' );
        $color       = (string) ( $specs['color'] ?? '' );
        $size        = (string) ( $specs['size'] ?? '' );
        $brand       = (string) ( $specs['brand'] ?? '' );
        $skin_type   = (string) ( $specs['skin_type'] ?? '' );
        $concerns    = (array) ( $specs['skin_concerns'] ?? [] );
        $daily_use   = ! empty( $specs['daily_use'] );

        $name_norm = self::norm( (string) ( $card['name'] ?? '' ) );
        $desc_norm = self::norm( (string) ( $card['short_description'] ?? '' ) );
        $tags_norm = self::norm( implode( ' ', (array) ( $card['tags'] ?? [] ) ) );
        $cat_norm  = self::norm( (string) ( $card['category_label'] ?? '' ) );
        $attr_norm = self::norm( self::flatten_attributes( (array) ( $card['attributes'] ?? [] ) ) );
        $blob      = trim( $name_norm . ' ' . $desc_norm . ' ' . $tags_norm . ' ' . $cat_norm . ' ' . $attr_norm . ' ' . self::norm( (string) ( $card['brand'] ?? '' ) ) );

        if ( '' === $blob ) {
            return [ 'status' => 'unsuitable', 'score' => 0, 'reasons' => [], 'reject_reason' => 'empty_metadata' ];
        }

        // 1) Strict Gender Guardrail
        if ( ! empty( $rules['strict_gender'] ) && '' !== $gender ) {
            if ( self::is_opposite_gender_blob( $blob, $gender ) ) {
                return [ 'status' => 'unsuitable', 'score' => 0, 'reasons' => [], 'reject_reason' => 'gender_mismatch' ];
            }
        }

        $score   = 0;
        $reasons = [];

        if ( '' !== $gender && false !== strpos( $blob, self::norm( $gender ) ) ) {
            $score    += 45;
            $reasons[] = 'مطابق للفئة (' . $gender . ')';
        }

        // 2) Skincare Oily / Acne Suitability & Strict Safety Blocking
        if ( 0 === strpos( $purpose, 'skincare' ) || '' !== $skin_type || ! empty( $concerns ) ) {
            // Strictly block incompatible body/hair/depilatory oils (e.g. "زيت السعد") even inside Skincare!
            $blocked_skincare_rx = '/(?:زيت السعد|نبات السعد|سعد لا?زاله|لتقليل نمو الشعر|تقليل نمو الشعر|ازاله الشعر|زيت شعر|زيت للشعر|زيت جسم|زيت للجسم|لجسم|للشعر|شامبو|بلسم شعر|خروع|جوز الهند|ارغان للشعر|عطر |بارفان|حذاء|صندل|مطبخ|منظم)/u';
            $explicitly_oily_facial = (bool) preg_match( '/(?:للبشره الدهنيه|بشره دهنيه|للحبوب|حب الشباب|خالي من الزيوت|oil free)/u', $blob );

            if ( preg_match( $blocked_skincare_rx, $blob ) && ! $explicitly_oily_facial ) {
                return [ 'status' => 'unsuitable', 'score' => 0, 'reasons' => [], 'reject_reason' => 'incompatible_oil_or_body_product' ];
            }

            // Also reject standalone unnamed plant/essential oil unless explicitly non-comedogenic facial acne formula
            if ( preg_match( '/(?:^|\s)زيت(?:\s|$)/u', $name_norm ) && ! $explicitly_oily_facial ) {
                return [ 'status' => 'unsuitable', 'score' => 0, 'reasons' => [], 'reject_reason' => 'heavy_oil_blocked_for_oily_skin' ];
            }

            // Must look like genuine facial skincare product
            $is_facial = (bool) preg_match( '/(?:غسول|سيروم|جل|تونر|مرطب|كريم|مقشر|قناع|ماسك|واقي شمس|بشره|وجه|الوجه|نياسيناميد|ساليسيليك|هيالورونيك|عنايه بالبشره|cleanser|serum|gel|toner|moisturizer|skincare)/u', $blob );
            if ( ! $is_facial ) {
                return [ 'status' => 'unsuitable', 'score' => 0, 'reasons' => [], 'reject_reason' => 'non_skincare' ];
            }

            if ( in_array( 'acne', $concerns, true ) && ! preg_match( '/(?:تجاعيد|شيخوخه|wrinkle|anti.?aging)/u', self::norm( (string) ( $need['raw_message'] ?? '' ) ) ) ) {
                if ( preg_match( '/(?:تجاعيد|التجاعيد|شيخوخه|كولاجين للتجاعيد|anti.?aging|wrinkle)/u', $blob ) && ! preg_match( '/(?:حبوب|حب الشباب|بثور|acne|salicylic|ساليسيليك)/u', $blob ) ) {
                    return [ 'status' => 'unsuitable', 'score' => 0, 'reasons' => [], 'reject_reason' => 'wrinkle_not_acne' ];
                }
            }

            if ( 'oily' === $skin_type ) {
                // Reject products strictly formulated for dry/very dry skin only
                if ( preg_match( '/(?:للبشره الجافه فقط|للبشره شديده الجفاف|جافه جدا|ترطيب مكثف دهني)/u', $blob )
                    && ! preg_match( '/(?:دهنيه|مختلطه|لجميع انواع البشره)/u', $blob ) ) {
                    return [ 'status' => 'unsuitable', 'score' => 0, 'reasons' => [], 'reject_reason' => 'dry_skin_only' ];
                }

                $oily_hits = 0;
                $acne_hits = 0;
                if ( preg_match( '/(?:بشره دهنيه|للبشره الدهنيه|مختلطه|تنظيم الافرازات|افرازات الدهون|مات|غير لامع|خالي من الزيوت|لا يسد المسام|oil free|matte|non comedogenic)/u', $blob ) ) {
                    $oily_hits++;
                    $score    += 90;
                    $reasons[] = 'مناسب للبشرة الدهنية';
                }
                if ( in_array( 'acne', $concerns, true ) && preg_match( '/(?:حبوب|حب الشباب|بثور|شوائب|مسام|ساليسيليك|نياسيناميد|شجره الشاي|تي تري|زنك|salicylic|niacinamide|tea tree|bha|acne)/u', $blob ) ) {
                    $acne_hits++;
                    $score    += 95;
                    $reasons[] = 'لطيف ومخصص للعناية بالبشرة المعرضة للحبوب';
                }
                if ( preg_match( '/(?:غسول|جل|سيروم خفيف)/u', $blob ) ) {
                    $score += 35;
                }

                if ( $oily_hits > 0 || $acne_hits > 0 ) {
                    return [ 'status' => 'match', 'score' => $score, 'reasons' => $reasons, 'reject_reason' => '' ];
                }
                if ( preg_match( '/(?:لجميع انواع البشره|خفيف|لطيف|خالي من العطور)/u', $blob ) ) {
                    return [
                        'status'        => 'alternative',
                        'score'         => 55 + $score,
                        'reasons'       => [ 'تركيبة خفيفة مناسبة لمعظم أنواع البشرة' ],
                        'reject_reason' => '',
                    ];
                }
                return [ 'status' => 'unsuitable', 'score' => 0, 'reasons' => [], 'reject_reason' => 'unverified_for_oily_acne' ];
            }

            if ( in_array( 'acne', $concerns, true ) ) {
                if ( preg_match( '/(?:حبوب|حب الشباب|بثور|شوائب|مسام|ساليسيليك|نياسيناميد|شجره الشاي|تي تري|زنك|بشره دهنيه|salicylic|niacinamide|tea tree|bha|acne|pimples)/u', $blob ) ) {
                    return [
                        'status'        => 'match',
                        'score'         => 110 + $score,
                        'reasons'       => [ 'مناسب للعناية بالبشرة المعرضة لحب الشباب' ],
                        'reject_reason' => '',
                    ];
                }
                if ( preg_match( '/(?:غسول|جل|تونر|سيروم خفيف|للبشره الدهنيه|لجميع انواع البشره)/u', $blob ) ) {
                    return [
                        'status'        => 'alternative',
                        'score'         => 60 + $score,
                        'reasons'       => [ 'منتج لطيف للعناية اليومية بالبشرة' ],
                        'reject_reason' => '',
                    ];
                }
                return [ 'status' => 'unsuitable', 'score' => 0, 'reasons' => [], 'reject_reason' => 'not_matching_acne_need' ];
            }

            if ( preg_match( '/(?:بشره|وجه|غسول|سيروم|مرطب)/u', $blob ) ) {
                return [ 'status' => 'match', 'score' => 70 + $score, 'reasons' => [ 'منتج عناية بالبشرة متوفر' ], 'reject_reason' => '' ];
            }
            return [ 'status' => 'unsuitable', 'score' => 0, 'reasons' => [], 'reject_reason' => 'not_matching_skincare' ];
        }

        // 3) Kitchen Organization Purpose ("يرتب أغراضي في المطبخ")
        if ( 'kitchen_organization' === $purpose ) {
            $org_rx     = '/(?:منظم|منظمات|تنظيم|ترتيب|تخزين|يرتب|ينظم|حافظه|حافظات|علبه|علب|رف|رفوف|ارفف|سله|سلال|درج|ادراج|مقسم|ستاند|حامل|organizer|storage|rack|holder|bin|container)/u';
            $kitchen_rx = '/(?:مطبخ|المطبخ|بهارات|صحون|اطباق|ملاعق|اواني|ثلاجه|خزانه|دولاب|مجلي|مواعين|طعام|بقوليات|kitchen|spice|pantry|dish)/u';

            $has_org     = (bool) preg_match( $org_rx, $blob );
            $has_kitchen = (bool) preg_match( $kitchen_rx, $blob );

            if ( $has_org && $has_kitchen ) {
                return [
                    'status'        => 'match',
                    'score'         => 180 + $score,
                    'reasons'       => [ 'مخصص لترتيب وتنظيم أغراض المطبخ' ],
                    'reject_reason' => '',
                ];
            }
            if ( $has_org ) {
                return [
                    'status'        => $expanded ? 'match' : 'alternative',
                    'score'         => 110 + $score,
                    'reasons'       => [ 'يساعد في الترتيب والتخزين العملي' ],
                    'reject_reason' => '',
                ];
            }
            // Reject cooking appliances like air fryer/kettle/perfumes when user asked specifically for organization!
            if ( $has_kitchen && ! preg_match( '/(?:قلايه|خلاط|غلايه)/u', $name_norm ) ) {
                return [
                    'status'        => 'alternative',
                    'score'         => 50 + $score,
                    'reasons'       => [ 'من مستلزمات المطبخ القريبة' ],
                    'reject_reason' => '',
                ];
            }
            return [ 'status' => 'unsuitable', 'score' => 0, 'reasons' => [], 'reject_reason' => 'not_kitchen_organizer' ];
        }

        // 4) Vague Kitchen Need ("أريد شيئاً للمطبخ لكن لا أعرف اسمه")
        if ( 'kitchen_general' === $purpose ) {
            $is_kitchen_cat = false;
            if ( is_array( $resolved_term ) && 'kitchen' === ( $resolved_term['domain'] ?? '' ) && in_array( (int) $resolved_term['term_id'], (array) ( $card['category_ids'] ?? [] ), true ) ) {
                $is_kitchen_cat = true;
            }
            if ( $is_kitchen_cat || preg_match( '/(?:مطبخ|المطبخ|منظم|تخزين|بهارات|اواني|طهي|طبخ|قلايه|خلاط|غلايه|صحون|kitchen|spice|rack|organizer)/u', $blob ) ) {
                return [
                    'status'        => 'match',
                    'score'         => 95 + $score + ( (int) ( $card['total_sales'] ?? 0 ) > 0 ? 15 : 0 ),
                    'reasons'       => [ 'من خيارات قسم المطبخ المتوفرة' ],
                    'reject_reason' => '',
                ];
            }
            return [ 'status' => 'unsuitable', 'score' => 0, 'reasons' => [], 'reject_reason' => 'outside_kitchen_domain' ];
        }

        // 5) Footwear / Sandals ("اشتي صندل رجالي")
        if ( 'صندل' === $ptype || 'footwear_sandal' === $purpose || 'شبشب' === $ptype || 'footwear_slipper' === $purpose ) {
            $is_sandal = (bool) preg_match( '/(?:صندل|صنادل|شحاطه|شحاطات|sandal|sandals)/u', $blob );
            $is_shoe   = (bool) preg_match( '/(?:حذاء|احذيه|شبشب|شباشب|سليبر|كوتشي|جزمه|جزم|شوز|بوت|shoes?|slipper)/u', $blob );
            $in_shoe_cat = false;
            if ( is_array( $resolved_term ) && 'shoes' === ( $resolved_term['domain'] ?? '' ) && in_array( (int) $resolved_term['term_id'], (array) ( $card['category_ids'] ?? [] ), true ) ) {
                $in_shoe_cat = true;
            }

            if ( $daily_use && preg_match( '/(?:يومي|يوميه|عملي|مريح|طبي|خفيف|daily|comfort)/u', $blob ) ) {
                $score    += 45;
                $reasons[] = 'مناسب للاستخدام اليومي';
            }
            if ( '' !== $style && false !== strpos( $blob, self::norm( $style ) ) ) {
                $score    += 35;
                $reasons[] = 'نمط ' . $style;
            }
            if ( '' !== $color && false !== strpos( $blob, self::norm( $color ) ) ) {
                $score    += 35;
                $reasons[] = 'لون ' . $color;
            }
            if ( '' !== $brand && false !== strpos( $blob, self::norm( $brand ) ) ) {
                $score    += 40;
                $reasons[] = 'علامة ' . $brand;
            }
            if ( '' !== $size && false !== strpos( $blob, self::norm( $size ) ) ) {
                $score += 30;
            }

            if ( 'صندل' === $ptype || 'footwear_sandal' === $purpose ) {
                if ( $is_sandal ) {
                    array_unshift( $reasons, 'صندل متوفر ومطابق لطلبك' );
                    return [ 'status' => 'match', 'score' => 150 + $score, 'reasons' => array_values( array_unique( $reasons ) ), 'reject_reason' => '' ];
                }
                if ( $is_shoe || $in_shoe_cat ) {
                    return [
                        'status'        => 'alternative',
                        'score'         => 60 + $score,
                        'reasons'       => array_values( array_unique( array_merge( [ 'خيار بديل في قسم الأحذية' ], $reasons ) ) ),
                        'reject_reason' => '',
                    ];
                }
                return [ 'status' => 'unsuitable', 'score' => 0, 'reasons' => [], 'reject_reason' => 'not_footwear' ];
            }

            if ( preg_match( '/(?:شبشب|شباشب|سليبر|زنوبه|slipper)/u', $blob ) ) {
                return [ 'status' => 'match', 'score' => 140 + $score, 'reasons' => array_values( array_unique( array_merge( [ 'مطابق لطلبك' ], $reasons ) ) ), 'reject_reason' => '' ];
            }
            if ( $is_sandal || $is_shoe || $in_shoe_cat ) {
                return [ 'status' => 'alternative', 'score' => 60 + $score, 'reasons' => [ 'خيار بديل في قسم الأحذية' ], 'reject_reason' => '' ];
            }
            return [ 'status' => 'unsuitable', 'score' => 0, 'reasons' => [], 'reject_reason' => 'not_footwear' ];
        }

        // 6) General Intent-First Matching (keywords, stems, synonyms, category match, daily_use)
        $kw_tokens = preg_split( '/\s+/u', self::norm( (string) ( $need['search_keywords'] ?? '' ) ), -1, PREG_SPLIT_NO_EMPTY );
        $token_hits = 0;
        foreach ( $kw_tokens as $tk ) {
            if ( mb_strlen( $tk, 'UTF-8' ) < 3 ) {
                continue;
            }
            if ( false !== strpos( $blob, $tk ) ) {
                $token_hits++;
                $score += ( false !== strpos( $name_norm, $tk ) ? 60 : 30 );
            } elseif ( class_exists( 'SA_Taxonomy_Tree_Resolver' ) ) {
                foreach ( SA_Taxonomy_Tree_Resolver::stem_variants( $tk ) as $sv ) {
                    if ( mb_strlen( $sv, 'UTF-8' ) >= 3 && false !== strpos( $blob, $sv ) ) {
                        $token_hits++;
                        $score += 35;
                        break;
                    }
                }
            }
        }

        $same_resolved_cat = ( is_array( $resolved_term ) && ! empty( $resolved_term['term_id'] )
            && in_array( (int) $resolved_term['term_id'], (array) ( $card['category_ids'] ?? [] ), true ) );
        if ( $same_resolved_cat ) {
            $score += 55;
            $reasons[] = 'ضمن القسم المناسب';
        }
        if ( $daily_use && preg_match( '/(?:يومي|يوميه|عملي|مريح|daily)/u', $blob ) ) {
            $score += 35;
            $reasons[] = 'مناسب للاستخدام اليومي';
        }
        if ( '' !== $style && false !== strpos( $blob, self::norm( $style ) ) ) {
            $score += 40;
            $reasons[] = 'نمط ' . $style;
        }
        if ( '' !== $color && false !== strpos( $blob, self::norm( $color ) ) ) {
            $score += 40;
            $reasons[] = 'لون ' . $color;
        }
        if ( '' !== $brand && false !== strpos( $blob, self::norm( $brand ) ) ) {
            $score += 45;
            $reasons[] = 'علامة ' . $brand;
        }

        if ( $token_hits > 0 && $score >= 55 ) {
            return [ 'status' => 'match', 'score' => $score, 'reasons' => array_values( array_unique( $reasons ) ), 'reject_reason' => '' ];
        }
        if ( $same_resolved_cat || $score >= 40 ) {
            return [ 'status' => 'alternative', 'score' => $score, 'reasons' => array_values( array_unique( $reasons ?: [ 'خيار قريب من طلبك' ] ) ), 'reject_reason' => '' ];
        }

        return [ 'status' => 'unsuitable', 'score' => 0, 'reasons' => [], 'reject_reason' => 'low_relevance' ];
    }

    // -------------------------------------------------------------------------
    // Category Card, Sorting, Response Formatting & Helpers
    // -------------------------------------------------------------------------

    private static function build_category_card( $term, array $need ) {
        if ( ! is_array( $term ) || empty( $term['url'] ) || empty( $term['name'] ) ) {
            return null;
        }
        $cat_id    = (int) ( $term['term_id'] ?? 0 );
        $cat_url   = esc_url_raw( (string) $term['url'] );
        $cat_title = (string) $term['name'];
        $image     = '';

        // Strictly source category image from WooCommerce term thumbnail/ancestor (NEVER product images!).
        if ( class_exists( 'SA_Taxonomy_Tree_Resolver' ) && $cat_id > 0 ) {
            $ancestor_ids = is_array( $term['ancestor_ids'] ?? null ) ? $term['ancestor_ids'] : [];
            $image = (string) SA_Taxonomy_Tree_Resolver::resolve_term_image( $cat_id, $ancestor_ids, 'large' );
        }

        $prod_count = (int) ( $term['product_count'] ?? 0 );
        if ( $prod_count <= 0 && $cat_id > 0 && class_exists( 'SA_Taxonomy_Tree_Resolver' ) ) {
            $tree = SA_Taxonomy_Tree_Resolver::build_tree();
            if ( isset( $tree[ $cat_id ] ) ) {
                $prod_count = (int) SA_Taxonomy_Tree_Resolver::get_node_available_count( $tree[ $cat_id ], $tree );
            }
        }

        $path_sub = (string) ( $term['category_path'] ?? '' );
        if ( '' === $path_sub ) {
            $path_sub = ! empty( $term['parent_name'] ) ? (string) $term['parent_name'] . ' ← ' . $cat_title : $cat_title;
        }
        $subtitle = $prod_count > 0
            ? $path_sub . ' (' . $prod_count . ' منتج متاح)'
            : $path_sub;

        return [
            'type'          => 'category_card',
            'id'            => $cat_id,
            'category_id'   => $cat_id,
            'title'         => $cat_title,
            'subtitle'      => $subtitle,
            'parent_name'   => (string) ( $term['parent_name'] ?? '' ),
            'url'           => $cat_url,
            'image'         => $image,
            'product_count' => $prod_count,
            'cta_label'     => 'تصفح التصنيف',
        ];
    }

    private static function compose_reply( array $need, array $matches, array $alternatives, $category_card, $has_more, $budget_exceeded, $blocked_unsuitable, $is_more_page, array $config ) {
        $lines       = [];
        $budget_max  = $need['budget_max'] ?? null;
        $purpose     = (string) ( $need['purpose'] ?? '' );
        $is_vague    = ! empty( $need['is_vague_need'] );
        $clarify_q   = trim( (string) ( $need['clarifying_question'] ?? '' ) );
        $med_guard   = ! empty( $need['suitability_rules']['medical_safety_guard'] );
        $cat_name    = is_array( $category_card ) ? (string) ( $category_card['title'] ?? '' ) : '';
        $cat_url     = is_array( $category_card ) ? (string) ( $category_card['url'] ?? '' ) : '';
        $reply_mode  = (string) ( $config['reply_mode'] ?? 'multi_link' );

        $store_label = '';
        if ( function_exists( 'get_bloginfo' ) ) {
            $sname = trim( wp_strip_all_tags( html_entity_decode( (string) get_bloginfo( 'name' ), ENT_QUOTES, 'UTF-8' ) ) );
            if ( '' !== $sname ) {
                $store_label = 'متجر ' . $sname;
            }
        }
        $team_label = '' !== $store_label ? 'فريق ' . $store_label : 'فريق المتجر';

        if ( $is_more_page ) {
            $lines[] = 'أبشر، هذه خيارات إضافية متوفرة لدينا' . ( '' !== $cat_name ? ' في «' . $cat_name . '»' : '' ) . ':';
        } elseif ( $is_vague && '' !== $clarify_q ) {
            $lines[] = $clarify_q;
            if ( ! empty( $matches ) || ! empty( $alternatives ) ) {
                $lines[] = 'ومبدئياً، هذه أبرز الخيارات المتوفرة عندنا حالياً:';
            }
        } elseif ( ! empty( $matches ) ) {
            if ( 0 === strpos( $purpose, 'skincare' ) ) {
                $lines[] = 'حياك الله، بناءً على احتياج بشرتك، هذه أنسب المنتجات المتوفرة عندنا حالياً:';
            } elseif ( 'kitchen_organization' === $purpose ) {
                $lines[] = 'أبشر، لترتيب أغراضك في المطبخ' . ( null !== $budget_max ? ' ضمن حدود ميزانيتك (حتى ' . $budget_max . ')' : '' ) . '، هذه أفضل الخيارات المتوفرة عندنا:';
            } else {
                $lines[] = 'حياك الله، هذه أبرز المنتجات المناسبة والمتوفرة عندنا حالياً' . ( '' !== $cat_name ? ' في «' . $cat_name . '»' : '' ) . ':';
            }
        } elseif ( ! empty( $alternatives ) ) {
            $lines[] = 'ما حصلت تطابقاً حرفياً 100%، لكن هذه أقرب الخيارات المناسبة والمتوفرة عندنا' . ( '' !== $cat_name ? ' في «' . $cat_name . '»' : '' ) . ':';
        } else {
            if ( null !== $budget_max && $budget_exceeded > 0 ) {
                $lines[] = 'نعتذر منك، ما يتوفر عندنا حالياً منتجات بسعر ' . $budget_max . ' أو أقل (الموجود حالياً أعلى من الميزانية المحددة).';
            } elseif ( 0 === strpos( $purpose, 'skincare' ) && $blocked_unsuitable > 0 ) {
                $lines[] = 'نعتذر منك، ما يتوفر لدينا حالياً منتجات مناسبة وآمنة لهذا النوع من العناية بالبشرة؛ سيتابع معك ' . $team_label . ' ليرشح لك الأنسب فور توفره.';
            } else {
                $lines[] = 'أهلاً بك يا غالي، للأسف ما حصلنا على منتج مطابق لطلبك حالياً في المخزون، وسيتأكد ' . $team_label . ' ويرد عليك في أقرب وقت.';
            }
        }

        $render_products = array_merge( $matches, $alternatives );
        foreach ( $render_products as $idx => $p ) {
            $name  = (string) ( $p['name'] ?? 'منتج' );
            $price = trim( (string) ( $p['price'] ?? '' ) );
            $url   = esc_url_raw( rawurldecode( (string) ( $p['url'] ?? '' ) ) );
            $prefix = ! empty( $p['is_alternative'] ) ? '✨ بديل مناسب: ' : '• ';
            $row    = $prefix . $name . ( '' !== $price ? ' — ' . $price : '' );
            if ( ! empty( $p['suitability_reasons'] ) ) {
                $row .= ' (' . implode( '، ', array_slice( (array) $p['suitability_reasons'], 0, 2 ) ) . ')';
            }
            if ( '' !== $url && ( 'multi_link' === $reply_mode || 0 === $idx ) ) {
                $row .= "\n" . $url;
            }
            $lines[] = $row;
        }

        if ( $med_guard ) {
            $lines[] = 'ملاحظة: هذه الترشيحات للعناية اليومية بالبشرة ولا تُعد تشخيصاً طبياً؛ يُنصح باستشارة طبيب الجلدية للحالات الشديدة.';
        }

        if ( '' !== $cat_url && '' !== $cat_name ) {
            $lines[] = '📂 تصفح تصنيف ' . $cat_name . ":\n🔗 " . $cat_url;
        }

        if ( $has_more && ! empty( $render_products ) ) {
            $lines[] = 'يمكنك كتابة «أرسل المزيد» لعرض خيارات إضافية دون تكرار.';
        } elseif ( ! $is_vague && '' !== $clarify_q && empty( $matches ) ) {
            $lines[] = $clarify_q;
        }

        return implode( "\n\n", $lines );
    }

    private static function build_response_payload( $intent, $reply, array $ctx, array $listed, array $matches, array $alts, $category_card, array $need, $search_stage, array $flags = [] ) {
        $reason_summary = '';
        if ( ! empty( $listed[0]['suitability_reasons'] ) ) {
            $reason_summary = implode( '، ', (array) $listed[0]['suitability_reasons'] );
        } elseif ( ! empty( $category_card['title'] ) ) {
            $reason_summary = 'توجيه إلى التصنيف الأقرب: ' . $category_card['title'];
        }

        return [
            'handled'                => true,
            'intent'                 => $intent,
            'reply'                  => $reply,
            'search_stage'           => $search_stage,
            'need_profile'           => $need,
            'category_id'            => $ctx['category_id'] ?? null,
            'category_name'          => $ctx['category_name'] ?? null,
            'category_url'           => $ctx['category_url'] ?? null,
            'category_image'         => is_array( $category_card ) ? (string) ( $category_card['image'] ?? '' ) : '',
            'parent_category_id'     => $ctx['parent_category_id'] ?? null,
            'parent_category_name'   => $ctx['parent_category_name'] ?? null,
            'category_path'          => $ctx['category_path'] ?? null,
            'category_level'         => (int) ( $ctx['category_level'] ?? 0 ),
            'category_card'          => $category_card,
            'show_category_card'     => is_array( $category_card ),
            'clarification_needed'   => ! empty( $need['clarifying_question'] ),
            'clarifying_question'    => (string) ( $need['clarifying_question'] ?? '' ),
            'medical_safety_applied' => ! empty( $need['suitability_rules']['medical_safety_guard'] ),
            'candidates'             => [],
            'product_type'           => $ctx['product_type'] ?? null,
            'gender'                 => $ctx['gender'] ?? null,
            'filters'                => $ctx['filters'] ?? [],
            'products'               => $listed,
            'matches'                => $matches,
            'alternatives'           => $alts,
            'alternatives_count'     => count( $alts ),
            'has_more'               => ! empty( $flags['has_more'] ),
            'budget_exceeded_count'  => (int) ( $flags['budget_exceeded'] ?? 0 ),
            'blocked_unsuitable_count' => (int) ( $flags['blocked_unsuitable'] ?? 0 ),
            'recommendation_reason'  => $reason_summary,
            'sort_options'           => [ 'relevance', 'price_asc', 'price_desc', 'rating_desc', 'newest' ],
            'display_options'        => [ 'cards', 'compact_list', 'text' ],
            'active_sort'            => (string) ( $ctx['sort_by'] ?? 'relevance' ),
            'display_mode'           => (string) ( $ctx['display_mode'] ?? 'cards' ),
            'context_updated'        => true,
            'active_context'         => $ctx,
        ];
    }

    private static function enrich_wc_product( $wc ) {
        if ( class_exists( 'Service_Smart_Search' ) && method_exists( 'Service_Smart_Search', 'enrich_product_card' ) ) {
            $enriched = Service_Smart_Search::enrich_product_card( $wc );
            if ( is_array( $enriched ) ) {
                return $enriched;
            }
        }
        $pid       = (int) $wc->get_id();
        $in_stock  = method_exists( $wc, 'is_in_stock' ) ? (bool) $wc->is_in_stock() : true;
        $pricing   = class_exists( 'Service_Smart_Search' ) && method_exists( 'Service_Smart_Search', 'resolve_effective_prices' )
            ? Service_Smart_Search::resolve_effective_prices( $wc )
            : null;
        $price_num = is_array( $pricing ) ? (float) $pricing['price_numeric'] : ( method_exists( $wc, 'get_price' ) ? (float) $wc->get_price() : 0.0 );
        $currency  = is_array( $pricing ) ? (string) $pricing['currency'] : ( function_exists( 'get_woocommerce_currency' ) ? (string) get_woocommerce_currency() : '' );
        $img_bundle = class_exists( 'Service_Smart_Search' ) && method_exists( 'Service_Smart_Search', 'resolve_product_image_urls' )
            ? Service_Smart_Search::resolve_product_image_urls( $wc, 'large' )
            : null;
        $img_url   = is_array( $img_bundle )
            ? (string) ( $img_bundle['primary'] ?? '' )
            : ( ( ( $img_id = method_exists( $wc, 'get_image_id' ) ? (int) $wc->get_image_id() : 0 ) > 0 && function_exists( 'wp_get_attachment_image_url' ) )
                ? esc_url_raw( (string) wp_get_attachment_image_url( $img_id, 'large' ) )
                : '' );
        $imgs_arr  = is_array( $img_bundle )
            ? (array) ( $img_bundle['images'] ?? [] )
            : ( '' !== $img_url ? [ $img_url ] : [] );

        return [
            'id'                => $pid,
            'product_id'        => $pid,
            'name'              => method_exists( $wc, 'get_name' ) ? (string) $wc->get_name() : 'منتج',
            'url'               => function_exists( 'get_permalink' ) ? esc_url_raw( (string) get_permalink( $pid ) ) : '',
            'price'             => $price_num > 0 ? trim( $price_num . ' ' . $currency ) : '',
            'price_numeric'     => $price_num,
            'currency'          => $currency,
            'image'             => $img_url,
            'images'            => $imgs_arr,
            'short_description' => method_exists( $wc, 'get_short_description' ) ? wp_strip_all_tags( (string) $wc->get_short_description() ) : '',
            'category_ids'      => method_exists( $wc, 'get_category_ids' ) ? array_map( 'intval', (array) $wc->get_category_ids() ) : [],
            'category_label'    => '',
            'tags'              => [],
            'attributes'        => [],
            'brand'             => '',
            'average_rating'    => method_exists( $wc, 'get_average_rating' ) ? (float) $wc->get_average_rating() : 0.0,
            'rating_count'      => method_exists( $wc, 'get_rating_count' ) ? (int) $wc->get_rating_count() : 0,
            'total_sales'       => 0,
            'date_ts'           => 0,
            'stock_status'      => $in_stock ? 'instock' : 'outofstock',
            'in_stock'          => $in_stock,
            'is_visible'        => method_exists( $wc, 'is_visible' ) ? (bool) $wc->is_visible() : true,
            'is_purchasable'    => method_exists( $wc, 'is_purchasable' ) ? (bool) $wc->is_purchasable() : true,
            'is_in_stock'       => $in_stock,
        ];
    }

    private static function normalize_product_item( array $p ) {
        $pid      = (int) ( $p['product_id'] ?? $p['id'] ?? 0 );
        $in_stock = array_key_exists( 'in_stock', $p )
            ? (bool) $p['in_stock']
            : ( ! empty( $p['is_in_stock'] ) );
        $p['id']                  = $pid;
        $p['product_id']          = $pid;
        $p['in_stock']            = $in_stock;
        $p['stock_status']        = (string) ( $p['stock_status'] ?? ( $in_stock ? 'instock' : 'outofstock' ) );
        $p['is_alternative']      = ! empty( $p['is_alternative'] );
        $p['alternative_reasons'] = array_values( array_filter( (array) ( $p['alternative_reasons'] ?? [] ), 'is_scalar' ) );
        $imgs = array_values( array_filter( (array) ( $p['images'] ?? [] ), 'is_string' ) );
        if ( empty( $imgs ) && ! empty( $p['image'] ) && is_string( $p['image'] ) ) {
            $imgs = [ $p['image'] ];
        }
        $p['images'] = $imgs;
        return $p;
    }

    private static function sort_evaluated_items( array $items, $sort_by ) {
        usort( $items, function( $a, $b ) use ( $sort_by ) {
            if ( 'price_asc' === $sort_by ) {
                $cmp = (float) ( $a['price_numeric'] ?? 0 ) <=> (float) ( $b['price_numeric'] ?? 0 );
                if ( 0 !== $cmp ) return $cmp;
            } elseif ( 'price_desc' === $sort_by ) {
                $cmp = (float) ( $b['price_numeric'] ?? 0 ) <=> (float) ( $a['price_numeric'] ?? 0 );
                if ( 0 !== $cmp ) return $cmp;
            } elseif ( 'rating_desc' === $sort_by ) {
                $cmp = (float) ( $b['average_rating'] ?? 0 ) <=> (float) ( $a['average_rating'] ?? 0 );
                if ( 0 !== $cmp ) return $cmp;
            }
            $sr = (int) ( $b['relevance_score'] ?? 0 ) <=> (int) ( $a['relevance_score'] ?? 0 );
            if ( 0 !== $sr ) return $sr;
            $sales = (int) ( $b['total_sales'] ?? 0 ) <=> (int) ( $a['total_sales'] ?? 0 );
            if ( 0 !== $sales ) return $sales;
            return (int) ( $b['rating_count'] ?? 0 ) <=> (int) ( $a['rating_count'] ?? 0 );
        } );
        return $items;
    }

    private static function exclude_product_ids( array $items, array $exclude_ids ) {
        if ( empty( $exclude_ids ) ) {
            return $items;
        }
        return array_values( array_filter( $items, function( $p ) use ( $exclude_ids ) {
            $pid = (int) ( $p['id'] ?? 0 );
            return $pid > 0 && ! in_array( $pid, $exclude_ids, true );
        } ) );
    }

    private static function is_opposite_gender_blob( $blob, $gender ) {
        if ( false !== strpos( $blob, 'للجنسين' ) || false !== strpos( $blob, 'unisex' ) ) {
            return false;
        }
        $has_men   = (bool) preg_match( '/(?:^|\s)(?:رجالي|رجاليه|للرجال|رجال|mens?)(?:\s|$)/u', $blob );
        $has_women = (bool) preg_match( '/(?:^|\s)(?:نسائي|نسائيه|للنساء|نساء|حريمي|بناتي|womens?|ladies)(?:\s|$)/u', $blob );
        if ( 'رجالي' === $gender && $has_women && ! $has_men ) {
            return true;
        }
        if ( 'نسائي' === $gender && $has_men && ! $has_women ) {
            return true;
        }
        return false;
    }

    private static function flatten_attributes( array $attrs ) {
        $parts = [];
        foreach ( $attrs as $a ) {
            if ( is_string( $a ) ) {
                $parts[] = $a;
            } elseif ( is_array( $a ) ) {
                if ( ! empty( $a['label'] ) ) $parts[] = (string) $a['label'];
                if ( ! empty( $a['name'] ) ) $parts[] = (string) $a['name'];
                foreach ( (array) ( $a['values'] ?? [] ) as $v ) {
                    if ( is_scalar( $v ) ) $parts[] = (string) $v;
                }
            }
        }
        return implode( ' ', $parts );
    }

    private static function normalize_context( array $ctx ) {
        if ( class_exists( 'SA_Category_Intent_Service' ) && method_exists( 'SA_Category_Intent_Service', 'sanitize_context' ) ) {
            return SA_Category_Intent_Service::sanitize_context( $ctx );
        }
        return array_merge( self::empty_context_template(), $ctx );
    }

    private static function empty_context_template() {
        return [
            'product_type'          => null,
            'gender'                => null,
            'category_id'           => null,
            'category_name'         => null,
            'category_url'          => null,
            'category_image'        => '',
            'parent_category_id'    => null,
            'parent_category_name'  => null,
            'category_path'         => null,
            'category_level'        => 0,
            'concept_key'           => null,
            'narrowing_hint'        => null,
            'ambiguous_candidates'  => [],
            'clarification_needed'  => false,
            'last_reply_hash'       => null,
            'domain'                => null,
            'filters'               => [],
            'shown_product_ids'     => [],
            'last_product_ids'      => [],
            'candidate_product_ids' => [],
            'last_need_profile'     => null,
            'requested_product'     => null,
            'requested_product_id'  => null,
            'product_found'         => null,
            'product_availability'  => null,
            'recommendation_reason' => null,
            'sort_by'               => 'relevance',
            'display_mode'          => 'cards',
            'last_result_mode'      => null,
            'last_intent'           => null,
            'context_updated_at'    => 0,
        ];
    }

    private static function empty_unavailable_result( array $ctx, $reply ) {
        return [
            'handled'                => true,
            'intent'                 => 'PRODUCT_SEARCH',
            'reply'                  => $reply,
            'search_stage'           => 'unavailable',
            'products'               => [],
            'matches'                => [],
            'alternatives'           => [],
            'alternatives_count'     => 0,
            'category_card'          => null,
            'show_category_card'     => false,
            'clarification_needed'   => false,
            'clarifying_question'    => '',
            'medical_safety_applied' => false,
            'context_updated'        => false,
            'active_context'         => $ctx,
        ];
    }

    private static function norm( $text ) {
        if ( class_exists( 'SA_Agent_Core' ) && method_exists( 'SA_Agent_Core', 'normalize_ar' ) ) {
            return SA_Agent_Core::normalize_ar( $text );
        }
        return trim( strtolower( (string) $text ) );
    }
}
