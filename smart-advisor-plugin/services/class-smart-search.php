<?php
/**
 * Smart Advisor - Smart Search (No LLM)
 * Version: 2.1.0
 *
 * v2.0.1 (over 2.0.0):
 *  - Candidate discovery is independent of legacy product category mappings.
 *  - Candidate discovery is catalog-wide; customer answers drive relevance.
 *  - All other v2.0.0 improvements retained.
 *
 * @package SmartAdvisor
 */
if ( ! defined( 'ABSPATH' ) ) exit;

class Service_Smart_Search {

    public static function find( $type_slug, $known, $query = '', $limit = 15 ) {
        if ( ! class_exists( 'WooCommerce' ) ) return [];

        $templates = Service_Conversation_Analyzer::get_templates();
        $def       = $templates['types'][ $type_slug ] ?? null;
        if ( ! $def ) return [];

        $limit = max( 1, min( 30, absint( $limit ) ) );
        $known = is_array( $known ) ? array_filter( $known, function( $value, $key ) { return is_scalar( $value ) || ( in_array( (string) $key, [ 'profile_hints', 'disliked_products' ], true ) && is_array( $value ) ); }, ARRAY_FILTER_USE_BOTH ) : [];

        // Candidate discovery is catalog-wide. Customer answers below rank/filter
        // products; legacy question-to-category mappings never restrict discovery.
        // ===== TYPE-AWARE CANDIDATE DISCOVERY =====
        // Restrict discovery to the type's own categories BEFORE ranking.
        // This prevents 'عطر' from returning shoes when 'رجالي' is added.
        $multi_category = ! empty( $def['multi_category'] );
        $has_type_filter = $type_slug && ! $multi_category;

        if ( $has_type_filter ) {
            $ids = self::fetch_by_type_tags( $type_slug, $def, $query, max( $limit * 8, 80 ) );
            if ( empty( $ids ) ) return [];
        } else {
            $ids = self::fetch_catalog_product_ids( $query, max( $limit * 8, 80 ) );
        }

        if ( empty( $ids ) ) return [];

        // 5) Enrich
        $enriched = [];
        foreach ( array_unique( $ids ) as $id ) {
            $wc = wc_get_product( $id );
            if ( $wc ) $enriched[] = self::enrich_product( $wc );
        }

        // 6) Only recommend purchasable, in-stock products with a real positive price.
        // Do not impose a hard-coded minimum price: stores may use different currencies.
        $enriched = array_values( array_filter( $enriched, function( $p ) {
            $price = (float) ( $p['price_numeric'] ?? 0 );
            return ! empty( $p['is_visible'] )
                && ! empty( $p['is_purchasable'] )
                && ! empty( $p['is_in_stock'] )
                && $price > 0;
        } ) );

        // Explicit customer dislikes are exclusions; saved profile preferences remain soft ranking hints.
        $enriched = array_values( array_filter( $enriched, function( $product ) use ( $known ) {
            return ! self::matches_disliked_preferences( $product, (array) ( $known['disliked_products'] ?? [] ) );
        } ) );

        // 7) Attribute filters (size, color, ...)
        $enriched = self::apply_attribute_filters( $enriched, $def, $known );

        // 8) Deduplicate
        $enriched = self::deduplicate( $enriched );

        // 9) Budget filter
        $enriched = self::apply_budget_filter( $enriched, $known );

        // 10) Sort
        $enriched = self::sort_products( $enriched, $known );

        // 11) Focus-keyword boost
        $enriched = self::boost_by_focus_keyword( $enriched, $query );

        // 12) Intent ranking (brand, recency, skin, name)
        $enriched = self::rank_products( $enriched, $known );

        return array_slice( $enriched, 0, $limit );
    }

    /**
     * Category-scoped structured product discovery for multi-turn conversational
     * filters (category_id, gender, style, color, size, brand, budget_max, exclude_ids).
     * Never breaks existing find() callers or legacy question-templates tests.
     *
     * @param array  $args
     * @param string $query
     * @param int    $limit
     * @return array{products: array, exact_match: bool}
     */
    public static function find_with_category_filters( $args, $query = '', $limit = 15 ) {
        if ( ! class_exists( 'WooCommerce' ) || ! function_exists( 'wc_get_product' ) ) {
            return [ 'products' => [], 'exact_match' => false ];
        }

        $args        = is_array( $args ) ? $args : [];
        $limit       = max( 1, min( 30, absint( $limit ) ) );
        $category_id = absint( $args['category_id'] ?? 0 );
        $type_slug   = trim( (string) ( $args['product_type'] ?? '' ) );
        $gender      = trim( (string) ( $args['gender'] ?? '' ) );
        $style       = trim( (string) ( $args['style'] ?? '' ) );
        $color       = trim( (string) ( $args['color'] ?? '' ) );
        $size        = trim( (string) ( $args['size'] ?? '' ) );
        $brand       = trim( (string) ( $args['brand'] ?? '' ) );
        $exclude_ids = array_values( array_filter( array_map( 'absint', (array) ( $args['exclude_ids'] ?? [] ) ) ) );
        $synonym_terms = array_values( array_unique( array_filter( array_map( function( $t ) {
            return self::normalize_string( (string) $t );
        }, (array) ( $args['synonym_terms'] ?? [] ) ), function( $t ) {
            return self::string_length( $t ) >= 3;
        } ) ) );
        $strict_synonym_filter = ! empty( $args['strict_synonym_filter'] );
        $identity_query_terms = [];
        $soft_query_terms = [];
        if ( '' !== trim( (string) $query ) ) {
            $parsed_query = self::sanitize_compound_search_query( (string) $query );
            $soft_query_terms = (array) ( $parsed_query['soft_modifiers'] ?? [] );
            foreach ( (array) ( $parsed_query['core_terms'] ?? [] ) as $query_term ) {
                $query_term = self::normalize_string( (string) $query_term );
                if ( '' === $query_term || self::term_labels_match( $query_term, $type_slug ) ) {
                    continue;
                }
                $identity_query_terms[] = $query_term;
            }
            // Model numbers are always identity terms; taxonomy expansion
            // must never turn S25 into an unscoped phone-category browse.
            $normalized_query = self::normalize_string( (string) $query );
            if ( preg_match_all( '/(?<![\p{L}\p{N}])(?:[a-z]+\d+|\d+[a-z]+|\d{2,})(?![\p{L}\p{N}])/iu', $normalized_query, $model_matches ) ) {
                $identity_query_terms = array_merge( $identity_query_terms, array_map( [ __CLASS__, 'normalize_string' ], (array) $model_matches[0] ) );
            }
            $identity_stop_words = [
                'اشتي', 'اريد', 'ابغى', 'ابغي', 'ابي', 'بدي', 'ودي', 'عايز', 'عاوز',
                'ابحث', 'بحث', 'عندكم', 'معاكم', 'عن', 'لي', 'لك', 'من', 'في', 'علي',
                'اصلي', 'اصليه', 'الاصلي', 'الاصليه', 'جديد', 'جديده', 'الجديد', 'الجديده',
            ];
            foreach ( preg_split( '/\s+/u', $normalized_query, -1, PREG_SPLIT_NO_EMPTY ) as $raw_query_term ) {
                $raw_query_term = self::normalize_string( $raw_query_term );
                if ( self::string_length( $raw_query_term ) >= 3
                    && ! in_array( $raw_query_term, $identity_stop_words, true )
                    && ! self::term_labels_match( $raw_query_term, $type_slug ) ) {
                    $identity_query_terms[] = $raw_query_term;
                }
            }
            $identity_query_terms = array_values( array_unique( $identity_query_terms ) );
        }

        $ids = [];

        if ( $category_id > 0 ) {
            $post_args = [
                'post_type'      => 'product',
                'post_status'    => 'publish',
                'posts_per_page' => 80,
                'fields'         => 'ids',
                'no_found_rows'  => true,
                'cache_results'  => true,
                'orderby'        => 'date',
                'order'          => 'DESC',
                'tax_query'      => [
                    [
                        'taxonomy'         => 'product_cat',
                        'field'            => 'term_id',
                        'terms'            => [ $category_id ],
                        'include_children' => true,
                        'operator'         => 'IN',
                    ],
                ],
            ];
            if ( function_exists( 'get_posts' ) ) {
                $ids = get_posts( $post_args );
            }
            if ( empty( $ids ) && function_exists( 'wc_get_products' ) && function_exists( 'get_term' ) ) {
                $term = get_term( $category_id, 'product_cat' );
                if ( is_object( $term ) && ! is_wp_error( $term ) && ! empty( $term->slug ) ) {
                    $slugs = [ (string) $term->slug ];
                    if ( function_exists( 'get_terms' ) ) {
                        $children = get_terms( [
                            'taxonomy'   => 'product_cat',
                            'parent'     => $category_id,
                            'hide_empty' => false,
                        ] );
                        if ( ! is_wp_error( $children ) && is_array( $children ) ) {
                            foreach ( $children as $ch ) {
                                if ( is_object( $ch ) && ! empty( $ch->slug ) ) {
                                    $slugs[] = (string) $ch->slug;
                                }
                            }
                        }
                    }
                    $ids = wc_get_products( [
                        'status'       => 'publish',
                        'limit'        => 80,
                        'return'       => 'ids',
                        'category'     => array_values( array_unique( $slugs ) ),
                        'stock_status' => 'instock',
                    ] );
                }
            }
        } elseif ( '' !== $type_slug ) {
            $term_ids = self::find_matching_term_ids( [ $type_slug ] );
            if ( ! empty( $term_ids ) && function_exists( 'get_posts' ) ) {
                $ids = get_posts( [
                    'post_type'      => 'product',
                    'post_status'    => 'publish',
                    'posts_per_page' => 80,
                    'fields'         => 'ids',
                    'no_found_rows'  => true,
                    'cache_results'  => true,
                    'orderby'        => 'date',
                    'order'          => 'DESC',
                    'tax_query'      => [
                        [
                            'taxonomy'         => 'product_cat',
                            'field'            => 'term_id',
                            'terms'            => $term_ids,
                            'include_children' => true,
                            'operator'         => 'IN',
                        ],
                    ],
                ] );
            }
        }

        if ( empty( $ids ) ) {
            return [ 'products' => [], 'exact_match' => false ];
        }

        $clean_ids = [];
        foreach ( array_unique( array_map( 'absint', (array) $ids ) ) as $id ) {
            if ( $id > 0 && ! in_array( $id, $exclude_ids, true ) ) {
                $clean_ids[] = $id;
            }
        }
        if ( empty( $clean_ids ) ) {
            return [ 'products' => [], 'exact_match' => false ];
        }

        if ( function_exists( 'update_meta_cache' ) ) {
            update_meta_cache( 'post', $clean_ids );
        }
        if ( function_exists( 'update_object_term_cache' ) ) {
            update_object_term_cache( $clean_ids, 'product' );
        }

        $need_variation_attrs = ( '' !== $color || '' !== $size );
        $enriched = [];
        foreach ( $clean_ids as $id ) {
            $wc = wc_get_product( $id );
            if ( ! $wc ) {
                continue;
            }
            // Strict eligibility BEFORE expensive enrich_product() and variation traversal.
            if ( method_exists( $wc, 'is_visible' ) && ! $wc->is_visible() ) {
                continue;
            }
            if ( method_exists( $wc, 'is_purchasable' ) && ! $wc->is_purchasable() ) {
                continue;
            }
            if ( method_exists( $wc, 'is_in_stock' ) && ! $wc->is_in_stock() ) {
                continue;
            }
            if ( method_exists( $wc, 'get_price' ) && (float) $wc->get_price() <= 0 ) {
                continue;
            }

            $item = self::enrich_product( $wc );
            // Merge variation attributes only when color/size filter actually needs them.
            if ( $need_variation_attrs && method_exists( $wc, 'is_type' ) && $wc->is_type( 'variable' ) && method_exists( $wc, 'get_children' ) ) {
                $var_attrs = self::extract_variation_attribute_values( $wc );
                if ( ! empty( $var_attrs ) ) {
                    $item['_variation_values'] = $var_attrs;
                }
            }
            $enriched[] = $item;
        }

        // Keep eligibility guard if a custom enricher or test double altered fields.
        $enriched = array_values( array_filter( $enriched, function( $p ) {
            $price = (float) ( $p['price_numeric'] ?? 0 );
            return ! empty( $p['is_visible'] )
                && ! empty( $p['is_purchasable'] )
                && ! empty( $p['is_in_stock'] )
                && $price > 0;
        } ) );

        $enriched = self::deduplicate( $enriched );
        $enriched = self::apply_budget_filter( $enriched, $args );

        if ( empty( $enriched ) ) {
            return [ 'products' => [], 'exact_match' => false ];
        }

        // Apply gender guard (avoid returning women's items for men's requests and vice versa).
        if ( '' !== $gender ) {
            $gender_filtered = array_values( array_filter( $enriched, function( $p ) use ( $gender ) {
                return ! self::product_is_opposite_gender( $p, $gender );
            } ) );
            if ( ! empty( $gender_filtered ) ) {
                $enriched = $gender_filtered;
            }
        }

        $exact_match = true;

        // Filter by brand if specified (supports Arabic & English aliases).
        if ( '' !== $brand ) {
            $brand_aliases = self::category_filter_synonyms( 'brand', $brand );
            $brand_matches = array_values( array_filter( $enriched, function( $p ) use ( $brand_aliases ) {
                return self::product_matches_filter_token( $p, $brand_aliases );
            } ) );
            if ( empty( $brand_matches ) ) {
                return [ 'products' => [], 'exact_match' => false ];
            }
            $enriched = $brand_matches;
        }

        // Filter by style if specified (with Arabic synonyms).
        if ( '' !== $style ) {
            $style_aliases = self::category_filter_synonyms( 'style', $style );
            $style_matches = array_values( array_filter( $enriched, function( $p ) use ( $style_aliases ) {
                return self::product_matches_filter_token( $p, $style_aliases );
            } ) );
            if ( empty( $style_matches ) ) {
                return [ 'products' => [], 'exact_match' => false ];
            }
            $enriched = $style_matches;
        }

        // Filter by color if specified (attributes, variations, name, description, tags).
        if ( '' !== $color ) {
            $color_aliases = self::category_filter_synonyms( 'color', $color );
            $color_matches = array_values( array_filter( $enriched, function( $p ) use ( $color_aliases ) {
                return self::product_matches_color( $p, $color_aliases );
            } ) );
            if ( empty( $color_matches ) ) {
                return [ 'products' => [], 'exact_match' => false ];
            }
            $enriched = $color_matches;
        }

        // Filter by size ONLY strictly when size metadata exists on candidate products;
        // if no products carry size attributes at all, preserve matches with exact_match = false.
        if ( '' !== $size ) {
            $has_any_size_data = false;
            foreach ( $enriched as $p ) {
                if ( self::product_has_size_metadata( $p ) ) {
                    $has_any_size_data = true;
                    break;
                }
            }

            if ( $has_any_size_data ) {
                $size_matches = array_values( array_filter( $enriched, function( $p ) use ( $size ) {
                    return self::product_matches_size( $p, $size );
                } ) );
                if ( empty( $size_matches ) ) {
                    return [ 'products' => [], 'exact_match' => false ];
                }
                $enriched = $size_matches;
            } else {
                $exact_match = false;
            }
        }

        $ranking_known = [];
        foreach ( [ 'product_type', 'gender', 'style', 'color', 'size', 'brand', 'budget_max', 'recency', 'budget_sort', 'sort_by' ] as $rk ) {
            if ( ! empty( $args[ $rk ] ) ) {
                $ranking_known[ $rk ] = $args[ $rk ];
            }
        }
        if ( '' !== $style ) {
            $ranking_known['purpose'] = $style;
        }

        // Prioritize / filter by synonym terms when resolving via synonym category or broad parent fallback.
        if ( ! empty( $synonym_terms ) ) {
            $syn_scored = [];
            foreach ( $enriched as $item ) {
                $syn_score = self::score_product_synonym_terms( $item, $synonym_terms );
                if ( $strict_synonym_filter && $syn_score <= 0 ) {
                    continue;
                }
                $modifier_score = 0;
                if ( ! empty( $soft_query_terms ) ) {
                    $name_blob_for_modifier = self::normalize_string( (string) ( $item['name'] ?? '' ) );
                    foreach ( $soft_query_terms as $soft_term ) {
                        if ( self::blob_contains_term( $name_blob_for_modifier, self::normalize_string( (string) $soft_term ) ) ) {
                            $modifier_score += 100;
                        }
                    }
                }
                if ( ! empty( $identity_query_terms ) ) {
                    $identity_blob = self::normalize_string(
                        (string) ( $item['name'] ?? '' ) . ' ' .
                        (string) ( $item['brand'] ?? '' ) . ' ' .
                        (string) ( $item['sku'] ?? '' ) . ' ' .
                        implode( ' ', (array) ( $item['tags'] ?? [] ) )
                    );
                    $identity_hits = 0;
                    foreach ( $identity_query_terms as $identity_term ) {
                        if ( self::blob_contains_term( $identity_blob, $identity_term ) ) {
                            $identity_hits++;
                        }
                    }
                    // Compound named requests keep all meaningful identity
                    // terms, while soft modifiers remain ranking-only.
                    if ( $identity_hits < count( $identity_query_terms ) ) {
                        continue;
                    }
                }
                $item['_syn_score'] = $syn_score;
                $item['_query_modifier_score'] = $modifier_score;
                $syn_scored[] = $item;
            }
            $enriched = $syn_scored;
        }

        if ( ! empty( $enriched ) ) {
            $enriched = self::sort_products( $enriched, $ranking_known );
            $enriched = self::rank_products( $enriched, $ranking_known );
            if ( ! empty( $synonym_terms ) ) {
                usort( $enriched, function( $a, $b ) {
                    $ma = (int) ( $a['_query_modifier_score'] ?? 0 );
                    $mb = (int) ( $b['_query_modifier_score'] ?? 0 );
                    if ( $ma !== $mb ) {
                        return $mb <=> $ma;
                    }
                    $sa = (int) ( $a['_syn_score'] ?? 0 );
                    $sb = (int) ( $b['_syn_score'] ?? 0 );
                    if ( $sa !== $sb ) {
                        return $sb <=> $sa;
                    }
                    return 0;
                } );
            }
        }

        // If a synonym/parent fallback yielded fewer than min(3, $limit) items inside the category,
        // supplement with catalog-wide synonym product search (deduplicated).
        if ( ! empty( $synonym_terms ) && empty( $identity_query_terms ) && count( $enriched ) < min( 3, $limit ) ) {
            $existing_ids = array_merge(
                $exclude_ids,
                array_map( function( $it ) { return absint( $it['id'] ?? 0 ); }, $enriched )
            );
            $fallback_query = '' !== trim( (string) $query ) ? $query : (string) $type_slug;
            if ( '' !== trim( $fallback_query ) ) {
                $extra = self::find_by_name_contains( $fallback_query, $limit, [
                    'synonym_terms' => $synonym_terms,
                    'exclude_ids'   => $existing_ids,
                    'gender'        => $gender,
                    'budget_max'    => $ranking_known['budget_max'] ?? null,
                    'budget_sort'   => $ranking_known['budget_sort'] ?? null,
                ] );
                foreach ( $extra as $ex ) {
                    $eid = absint( $ex['id'] ?? 0 );
                    if ( $eid > 0 && ! in_array( $eid, $existing_ids, true ) ) {
                        $enriched[] = $ex;
                        $existing_ids[] = $eid;
                    }
                }
            }
        }

        foreach ( $enriched as &$item ) {
            unset( $item['_variation_values'], $item['_syn_score'], $item['_query_modifier_score'] );
        }
        unset( $item );

        return [
            'products'    => array_slice( $enriched, 0, $limit ),
            'exact_match' => $exact_match && ! empty( $enriched ),
        ];
    }

    private static function score_product_synonym_terms( $product, $synonym_terms ) {
        // Synonym category filtering must use product identity fields only.
        // Description-only mentions are supporting context, not acceptance
        // evidence for a named request.
        $parts = [
            (string) ( $product['name'] ?? '' ),
            (string) ( $product['brand'] ?? '' ),
            (string) ( $product['sku'] ?? '' ),
            (string) ( $product['category_label'] ?? '' ),
            implode( ' ', (array) ( $product['tags'] ?? [] ) ),
        ];
        foreach ( (array) ( $product['attributes'] ?? [] ) as $attribute ) {
            if ( is_array( $attribute ) ) {
                $parts[] = (string) ( $attribute['name'] ?? '' );
                $parts[] = (string) ( $attribute['label'] ?? '' );
                $parts[] = implode( ' ', array_map( 'strval', (array) ( $attribute['values'] ?? [] ) ) );
            }
        }
        $blob = self::normalize_string( implode( ' ', $parts ) );
        if ( '' === $blob || empty( $synonym_terms ) ) {
            return 0;
        }
        $score = 0;
        foreach ( $synonym_terms as $term ) {
            if ( '' === $term ) {
                continue;
            }
            if ( self::blob_contains_term( $blob, $term ) ) {
                $len = self::string_length( $term );
                $score += ( false !== strpos( $term, ' ' ) ? 100 : ( $len >= 4 ? 40 : 20 ) );
            }
        }
        return $score;
    }

    private static function extract_variation_attribute_values( $wc_product ) {
        $values = [];
        foreach ( (array) $wc_product->get_children() as $vid ) {
            $variation = wc_get_product( $vid );
            if ( ! $variation ) continue;
            if ( method_exists( $variation, 'is_in_stock' ) && ! $variation->is_in_stock() ) continue;
            if ( method_exists( $variation, 'get_attributes' ) ) {
                foreach ( (array) $variation->get_attributes() as $k => $v ) {
                    if ( is_scalar( $v ) && '' !== trim( (string) $v ) ) {
                        $values[] = trim( (string) $v );
                    }
                }
            }
        }
        return array_values( array_unique( $values ) );
    }

    private static function category_filter_synonyms( $kind, $canon ) {
        if ( 'color' === $kind ) {
            $map = [
                'أسود'  => [ 'اسود', 'أسود', 'سوداء', 'black' ],
                'أبيض'  => [ 'ابيض', 'أبيض', 'بيضاء', 'white' ],
                'بني'   => [ 'بني', 'بنيه', 'بنية', 'عسلي', 'جملي', 'brown', 'tan' ],
                'أزرق'  => [ 'ازرق', 'أزرق', 'زرقاء', 'كحلي', 'سماوي', 'blue', 'navy' ],
                'أحمر'  => [ 'احمر', 'أحمر', 'حمراء', 'عنابي', 'نبيتي', 'red', 'burgundy' ],
                'أخضر'  => [ 'اخضر', 'أخضر', 'خضراء', 'زيتي', 'green', 'olive' ],
                'رمادي' => [ 'رمادي', 'رصاصي', 'سيلفر', 'فضي', 'gray', 'grey', 'silver' ],
                'بيج'   => [ 'بيج', 'سكري', 'كريمي', 'beige', 'cream' ],
                'ذهبي'  => [ 'ذهبي', 'ذهبيه', 'ذهبية', 'gold' ],
                'وردي'  => [ 'وردي', 'زهري', 'بينك', 'pink' ],
            ];
            return $map[ $canon ] ?? [ $canon ];
        }
        if ( 'style' === $kind ) {
            $map = [
                'رياضي'     => [ 'رياضي', 'رياضيه', 'رياضية', 'سبورت', 'جري', 'مشي', 'sport', 'sports', 'running' ],
                'رسمي'      => [ 'رسمي', 'رسميه', 'رسمية', 'كلاسيك', 'سهره', 'سهرة', 'formal', 'classic' ],
                'كاجول'     => [ 'كاجول', 'كاجوال', 'يومي', 'يوميه', 'يومية', 'عملي', 'عمليه', 'casual', 'daily' ],
                'طبي'       => [ 'طبي', 'طبيه', 'طبية', 'مريح', 'مريحه', 'مريحة', 'تقويمي', 'فوم', 'ميموري', 'orthopedic', 'comfort', 'memory foam' ],
                'فندقي'     => [ 'فندقي', 'فندقيه', 'فندقية', 'فاخر', 'فاخره', 'hotel', 'luxury' ],
                'قطن'       => [ 'قطن', 'قطني', 'قطنيه', 'قطنية', 'cotton' ],
                'صيفي'      => [ 'صيفي', 'صيفيه', 'صيفية', 'summer' ],
                'شتوي'      => [ 'شتوي', 'شتويه', 'شتوية', 'winter' ],
                'شرقي'      => [ 'شرقي', 'شرقيه', 'شرقية', 'عود', 'عنبر', 'مسك', 'oriental' ],
                'أوتوماتيك' => [ 'اوتوماتيك', 'أوتوماتيك', 'automatic' ],
                'كوارتز'    => [ 'كوارتز', 'quartz' ],
                'ذكية'      => [ 'ذكيه', 'ذكية', 'سمارت', 'smart' ],
            ];
            return $map[ $canon ] ?? [ $canon ];
        }
        if ( 'brand' === $kind ) {
            $norm_canon = self::normalize_string( $canon );
            $map = [
                'skechers' => [ 'skechers', 'sketcher', 'سكيتشرز', 'سكيتشرس', 'سكتشرز' ],
                'nike'     => [ 'nike', 'نايك', 'نايكي' ],
                'adidas'   => [ 'adidas', 'اديداس', 'أديداس' ],
                'puma'     => [ 'puma', 'بوما' ],
                'casio'    => [ 'casio', 'كاسيو' ],
                'samsung'  => [ 'samsung', 'سامسونج', 'جالكسي', 'galaxy' ],
                'apple'    => [ 'apple', 'iphone', 'ايفون', 'أيفون', 'ابل' ],
            ];
            return $map[ $norm_canon ] ?? [ $canon ];
        }
        return [ $canon ];
    }

    private static function product_is_opposite_gender( $p, $requested_gender ) {
        if ( 'رجالي' !== $requested_gender && 'نسائي' !== $requested_gender ) {
            return false;
        }
        $blob = self::product_search_blob( $p );
        if ( self::blob_contains_term( $blob, 'للجنسين' ) || self::blob_contains_term( $blob, 'unisex' ) ) {
            return false;
        }
        $men_markers   = [ 'رجالي', 'رجاليه', 'للرجال', 'men', 'mens' ];
        $women_markers = [ 'نسائي', 'نسائيه', 'للنساء', 'حريمي', 'بناتي', 'women', 'womens', 'ladies' ];
        $has_men = false;
        foreach ( $men_markers as $m ) {
            if ( self::blob_contains_term( $blob, self::normalize_string( $m ) ) ) { $has_men = true; break; }
        }
        $has_women = false;
        foreach ( $women_markers as $w ) {
            if ( self::blob_contains_term( $blob, self::normalize_string( $w ) ) ) { $has_women = true; break; }
        }
        if ( 'رجالي' === $requested_gender && $has_women && ! $has_men ) {
            return true;
        }
        if ( 'نسائي' === $requested_gender && $has_men && ! $has_women ) {
            return true;
        }
        return false;
    }

    private static function product_matches_filter_token( $p, $aliases ) {
        $blob = self::product_search_blob( $p );
        if ( ! empty( $p['_variation_values'] ) ) {
            $blob .= ' ' . self::normalize_string( implode( ' ', $p['_variation_values'] ) );
        }
        foreach ( (array) $aliases as $alias ) {
            $needle = self::normalize_string( (string) $alias );
            if ( '' !== $needle && self::blob_contains_term( $blob, $needle ) ) {
                return true;
            }
        }
        return false;
    }

    private static function product_matches_color( $p, $color_aliases ) {
        foreach ( (array) ( $p['attributes'] ?? [] ) as $attr ) {
            if ( ! is_array( $attr ) ) continue;
            $aname  = self::normalize_string( (string) ( $attr['name'] ?? '' ) );
            $alabel = self::normalize_string( (string) ( $attr['label'] ?? '' ) );
            if ( false !== strpos( $aname, 'color' ) || false !== strpos( $aname, 'لون' ) || false !== strpos( $alabel, 'لون' ) ) {
                foreach ( (array) ( $attr['values'] ?? [] ) as $val ) {
                    $nv = self::normalize_string( (string) $val );
                    foreach ( (array) $color_aliases as $alias ) {
                        if ( $nv === self::normalize_string( (string) $alias ) ) {
                            return true;
                        }
                    }
                }
            }
        }
        return self::product_matches_filter_token( $p, $color_aliases );
    }

    private static function product_has_size_metadata( $p ) {
        foreach ( (array) ( $p['attributes'] ?? [] ) as $attr ) {
            if ( ! is_array( $attr ) ) continue;
            $aname  = self::normalize_string( (string) ( $attr['name'] ?? '' ) );
            $alabel = self::normalize_string( (string) ( $attr['label'] ?? '' ) );
            if ( preg_match( '/(size|shoes|مقاس|نمر|قياس|سايز)/iu', $aname . ' ' . $alabel ) ) {
                if ( ! empty( $attr['values'] ) ) {
                    return true;
                }
            }
        }
        if ( ! empty( $p['_variation_values'] ) ) {
            foreach ( $p['_variation_values'] as $vv ) {
                if ( preg_match( '/^(?:\d{2}|XXL|XL|XS|S|M|L|نفرين|نفر)$/iu', trim( (string) $vv ) ) ) {
                    return true;
                }
            }
        }
        $blob = self::product_search_blob( $p );
        if ( preg_match( '/(?:مقاس|نمره|قياس|سايز|size)\s*\d{2}/iu', $blob ) ) {
            return true;
        }
        return false;
    }

    private static function product_matches_size( $p, $size ) {
        $needle = self::normalize_string( (string) $size );
        if ( '' === $needle ) return true;

        foreach ( (array) ( $p['attributes'] ?? [] ) as $attr ) {
            if ( ! is_array( $attr ) ) continue;
            $aname  = self::normalize_string( (string) ( $attr['name'] ?? '' ) );
            $alabel = self::normalize_string( (string) ( $attr['label'] ?? '' ) );
            if ( preg_match( '/(size|shoes|مقاس|نمر|قياس|سايز)/iu', $aname . ' ' . $alabel ) ) {
                foreach ( (array) ( $attr['values'] ?? [] ) as $val ) {
                    if ( self::normalize_string( (string) $val ) === $needle ) {
                        return true;
                    }
                }
            }
        }
        if ( ! empty( $p['_variation_values'] ) ) {
            foreach ( $p['_variation_values'] as $vv ) {
                if ( self::normalize_string( (string) $vv ) === $needle ) {
                    return true;
                }
            }
        }
        $blob = self::product_search_blob( $p );
        if ( preg_match( '/(?:^|\s)' . preg_quote( $needle, '/' ) . '(?:\s|$)/iu', $blob ) ) {
            return true;
        }
        return false;
    }

    public static function rank_products( $products, $known ) {
        if ( ! is_array( $products ) || empty( $products ) ) return [];
        $known = is_array( $known ) ? $known : [];
        $scored = [];
        foreach ( $products as $index => $p ) {
            if ( ! is_array( $p ) ) continue;
            $p['_rank_score'] = self::product_match_score( $p, $known );
            $p['_orig_idx']   = $index;
            // Explanations are generated from the same signals used for ranking,
            // so the UI can explain recommendations without inventing reasons.
            $p['recommendation_score']   = (int) $p['_rank_score'];
            $p['relevance_score']        = (int) $p['_rank_score'];
            $p['recommendation_reasons'] = self::recommendation_reasons( $p, $known );
            $scored[] = $p;
        }
        $sort_directive = (string) ( $known['sort_by'] ?? $known['budget_sort'] ?? ( ( ( $known['recency'] ?? '' ) === 'newest' ) ? 'newest' : '' ) );
        $want_new = ( 'newest' === $sort_directive );
        usort( $scored, function( $a, $b ) use ( $want_new, $sort_directive, $known ) {
            if ( 'price_asc' === $sort_directive ) {
                $pa = (float) ( $a['price_numeric'] ?? 0 );
                $pb = (float) ( $b['price_numeric'] ?? 0 );
                if ( abs( $pa - $pb ) > 0.001 ) return $pa <=> $pb;
            } elseif ( 'price_desc' === $sort_directive ) {
                $pa = (float) ( $a['price_numeric'] ?? 0 );
                $pb = (float) ( $b['price_numeric'] ?? 0 );
                if ( abs( $pa - $pb ) > 0.001 ) return $pb <=> $pa;
            } elseif ( 'rating_desc' === $sort_directive ) {
                $ca = (int) ( $a['rating_count'] ?? 0 );
                $cb = (int) ( $b['rating_count'] ?? 0 );
                if ( ( $ca > 0 ) !== ( $cb > 0 ) ) return $ca > 0 ? -1 : 1;
                $ra = (float) ( $a['average_rating'] ?? 0 );
                $rb = (float) ( $b['average_rating'] ?? 0 );
                if ( abs( $ra - $rb ) > 0.01 ) return $rb <=> $ra;
                if ( $ca !== $cb ) return $cb <=> $ca;
            } elseif ( 'sales_desc' === $sort_directive || 'popularity' === $sort_directive ) {
                if ( 'sales_desc' === $sort_directive ) {
                    $sales = (int) ( $b['total_sales'] ?? 0 ) <=> (int) ( $a['total_sales'] ?? 0 );
                    if ( $sales !== 0 ) return $sales;
                }
            }
            // An explicit newest request is a sorting instruction, not a small
            // quality bonus. Keep exact-name intent first, then requested brand,
            // then creation date before secondary quality/popularity signals.
            if ( $want_new ) {
                $needle = self::normalize_string( (string) ( $known['name_contains'] ?? '' ) );
                if ( $needle !== '' ) {
                    $an = self::blob_contains_term( self::normalize_string( (string) ( $a['name'] ?? '' ) ), $needle );
                    $bn = self::blob_contains_term( self::normalize_string( (string) ( $b['name'] ?? '' ) ), $needle );
                    if ( $an !== $bn ) return $an ? -1 : 1;
                }
                $brand = self::normalize_string( (string) ( $known['brand'] ?? '' ) );
                if ( $brand !== '' ) {
                    $ab = self::blob_contains_term( self::product_search_blob( $a ), $brand );
                    $bb = self::blob_contains_term( self::product_search_blob( $b ), $brand );
                    if ( $ab !== $bb ) return $ab ? -1 : 1;
                }
                $da = (int) ( $a['date_ts'] ?? 0 );
                $db = (int) ( $b['date_ts'] ?? 0 );
                if ( $da !== $db ) return $db <=> $da;
            }
            $sa = (int) ( $a['_rank_score'] ?? 0 );
            $sb = (int) ( $b['_rank_score'] ?? 0 );
            if ( $sa !== $sb ) return $sb <=> $sa;
            if ( $want_new ) {
                return (int) ( $b['id'] ?? 0 ) <=> (int) ( $a['id'] ?? 0 );
            }
            $ca = (int) ( $a['rating_count'] ?? 0 );
            $cb = (int) ( $b['rating_count'] ?? 0 );
            if ( $ca > 0 && $cb === 0 ) return -1;
            if ( $cb > 0 && $ca === 0 ) return 1;
            $ra = (float) ( $a['average_rating'] ?? 0 );
            $rb = (float) ( $b['average_rating'] ?? 0 );
            if ( abs( $ra - $rb ) > 0.3 ) return $rb <=> $ra;
            $sales = (int) ( $b['total_sales'] ?? 0 ) <=> (int) ( $a['total_sales'] ?? 0 );
            if ( $sales !== 0 ) return $sales;
            return (int) ( $a['_orig_idx'] ?? 0 ) <=> (int) ( $b['_orig_idx'] ?? 0 );
        } );
        foreach ( $scored as &$p ) unset( $p['_rank_score'], $p['_orig_idx'] );
        unset( $p );
        return $scored;
    }

    /** Fetch the latest live product data for a safe, side-by-side comparison. */
    public static function compare_products( $ids, $limit = 3 ) {
        if ( ! class_exists( 'WooCommerce' ) || ! function_exists( 'wc_get_product' ) ) return [];
        $limit = max( 2, min( 3, absint( $limit ) ) );
        $clean_ids = [];
        foreach ( (array) $ids as $id ) {
            $id = absint( $id );
            if ( $id && ! in_array( $id, $clean_ids, true ) ) $clean_ids[] = $id;
            if ( count( $clean_ids ) >= $limit ) break;
        }
        $products = [];
        foreach ( $clean_ids as $id ) {
            $product = wc_get_product( $id );
            if ( ! $product || ! $product->is_visible() ) continue;
            // Stock is deliberately not a filter here: unavailable products must
            // remain visible in a comparison so the assistant can explain this.
            $products[] = self::enrich_product( $product );
        }
        return $products;
    }

    /**
     * Find purchasable alternatives for a product that is currently unavailable.
     * Discovery is strictly scoped to the product's own category (child first, then parent branch).
     * NEVER leaks into unrelated categories when a category has no suitable alternatives.
     * All eligibility checks are repeated against live WooCommerce objects.
     */
    public static function find_alternatives_for_product( $product_id, $limit = 3, $context_args = [] ) {
        if ( ! class_exists( 'WooCommerce' ) || ! function_exists( 'wc_get_product' ) || ! function_exists( 'get_posts' ) ) return [];
        $product_id   = absint( $product_id );
        $reference    = wc_get_product( $product_id );
        if ( ! $reference || ! method_exists( $reference, 'is_visible' ) ) return [];
        $context_args = is_array( $context_args ) ? $context_args : [];

        $limit       = max( 1, min( 10, absint( $limit ) ) );
        $exclude_ids = array_values( array_unique( array_filter( array_merge( [ $product_id ], array_map( 'absint', (array) ( $context_args['exclude_ids'] ?? [] ) ) ) ) ) );

        $term_ids = function_exists( 'wp_get_post_terms' )
            ? wp_get_post_terms( $product_id, 'product_cat', [ 'fields' => 'ids' ] )
            : [];
        if ( is_wp_error( $term_ids ) || ! is_array( $term_ids ) ) $term_ids = [];
        $term_ids = array_values( array_filter( array_map( 'absint', $term_ids ) ) );
        if ( empty( $term_ids ) && ! empty( $context_args['category_id'] ) ) {
            $term_ids = [ absint( $context_args['category_id'] ) ];
        }
        if ( empty( $term_ids ) ) {
            return [];
        }

        // Prefer child/specialized categories first; only broaden to direct parent terms in the SAME tree branch if empty.
        $child_terms  = [];
        $parent_terms = [];
        if ( function_exists( 'get_term' ) ) {
            foreach ( $term_ids as $tid ) {
                $t = get_term( $tid, 'product_cat' );
                if ( is_object( $t ) && ! is_wp_error( $t ) ) {
                    if ( isset( $t->slug ) && 'uncategorized' === $t->slug ) continue;
                    if ( ! empty( $t->parent ) ) {
                        $child_terms[] = $tid;
                    } else {
                        $parent_terms[] = $tid;
                    }
                }
            }
        } else {
            $child_terms = $term_ids;
        }

        $scoped_batches = [];
        if ( ! empty( $child_terms ) ) $scoped_batches[] = $child_terms;
        if ( ! empty( $parent_terms ) ) $scoped_batches[] = $parent_terms;
        if ( empty( $scoped_batches ) ) $scoped_batches[] = $term_ids;

        $reference_data = self::enrich_product( $reference );
        if ( ! empty( $context_args['gender'] ) ) {
            $reference_data['gender'] = (string) $context_args['gender'];
        }
        $candidates = [];
        $seen_cand  = [];

        foreach ( $scoped_batches as $scope_terms ) {
            $query_args = [
                'post_type'      => 'product',
                'post_status'    => 'publish',
                'posts_per_page' => 80,
                'fields'         => 'ids',
                'no_found_rows'  => true,
                'post__not_in'   => $exclude_ids,
                'orderby'        => 'date',
                'order'          => 'DESC',
                'tax_query'      => [ [
                    'taxonomy'         => 'product_cat',
                    'field'            => 'term_id',
                    'terms'            => array_map( 'absint', $scope_terms ),
                    'include_children' => true,
                    'operator'         => 'IN',
                ] ],
            ];
            $ids = get_posts( $query_args );
            if ( ! is_array( $ids ) ) $ids = [];

            foreach ( $ids as $candidate_id ) {
                $cid = absint( $candidate_id );
                if ( $cid <= 0 || isset( $seen_cand[ $cid ] ) || in_array( $cid, $exclude_ids, true ) ) continue;
                $candidate = wc_get_product( $cid );
                if ( ! $candidate || ! $candidate->is_visible() || ! $candidate->is_purchasable() || ! $candidate->is_in_stock() ) continue;
                $data = self::enrich_product( $candidate );
                if ( empty( $data['price_numeric'] ) || (float) $data['price_numeric'] <= 0 ) continue;
                $data['alternative_for'] = $product_id;
                $seen_cand[ $cid ] = true;
                $candidates[] = $data;
            }

            if ( count( $candidates ) >= $limit ) {
                break;
            }
        }

        if ( empty( $candidates ) ) {
            return [];
        }

        $candidates = self::deduplicate( $candidates );
        if ( ! empty( $context_args['gender'] ) ) {
            $gender_matched = array_values( array_filter( $candidates, function( $p ) use ( $context_args ) {
                return ! self::product_is_opposite_gender( $p, (string) $context_args['gender'] );
            } ) );
            if ( ! empty( $gender_matched ) ) {
                $candidates = $gender_matched;
            }
        }

        return array_slice( self::rank_alternatives( $candidates, $reference_data ), 0, $limit );
    }

    /**
     * Find purchasable alternatives inside a verified WooCommerce category for a product
     * that does not exist in the catalog (`not_found`), ranked by semantic & attribute similarity.
     * Strictly scoped to the real category; returns [] rather than leaking from unrelated categories.
     */
    public static function find_alternatives_for_category_request( $category_id, $reference, $limit = 3, $context_args = [] ) {
        if ( ! class_exists( 'WooCommerce' ) || ! function_exists( 'wc_get_product' ) ) return [];
        $category_id = absint( $category_id );
        if ( $category_id <= 0 ) return [];

        $limit        = max( 1, min( 10, absint( $limit ) ) );
        $context_args = is_array( $context_args ) ? $context_args : [];
        $req_gender   = trim( (string) ( $context_args['gender'] ?? '' ) );
        $req_brand    = trim( (string) ( $context_args['brand'] ?? '' ) );

        // Fetch verified category candidates ONCE and apply gender/brand relaxation in memory.
        $search_res = self::find_with_category_filters( [
            'category_id'  => $category_id,
            'product_type' => $context_args['product_type'] ?? '',
            'exclude_ids'  => (array) ( $context_args['exclude_ids'] ?? [] ),
        ], '', 24 );

        $pool = $search_res['products'] ?? [];
        if ( empty( $pool ) ) {
            return [];
        }

        $candidates = $pool;
        if ( '' !== $req_gender ) {
            $gender_pool = array_values( array_filter( $pool, function( $p ) use ( $req_gender ) {
                return ! self::product_is_opposite_gender( $p, $req_gender );
            } ) );
            if ( ! empty( $gender_pool ) ) {
                $candidates = $gender_pool;
            }
        }
        if ( '' !== $req_brand ) {
            $brand_pool = array_values( array_filter( $candidates, function( $p ) use ( $req_brand ) {
                return self::product_matches_filter_token( $p, [ $req_brand ] );
            } ) );
            if ( ! empty( $brand_pool ) ) {
                $candidates = $brand_pool;
            }
        }

        $ref = is_array( $reference ) ? $reference : [];
        if ( empty( $ref['category_ids'] ) ) {
            $ref['category_ids'] = [ $category_id ];
        }
        foreach ( $candidates as &$c ) {
            $c['is_alternative']  = true;
            $c['alternative_for'] = (string) ( $ref['name'] ?? '' );
        }
        unset( $c );

        return array_slice( self::rank_alternatives( $candidates, $ref ), 0, $limit );
    }

    /**
     * Re-hydrate saved product IDs from live WooCommerce data (fresh price & stock) and sort cleanly
     * for follow-ups ("أرخص واحد", "الأعلى تقييماً", "الأكثر مبيعاً", "وريني المشابه", "الأحدث")
     * WITHOUT excluding any IDs from the saved set.
     */
    public static function hydrate_and_sort_saved_products( $product_ids, $sort_by = 'relevance', $args = [] ) {
        if ( ! class_exists( 'WooCommerce' ) || ! function_exists( 'wc_get_product' ) ) return [];
        $args      = is_array( $args ) ? $args : [];
        $clean_ids = [];
        foreach ( (array) $product_ids as $id ) {
            $id = absint( $id );
            if ( $id > 0 && ! in_array( $id, $clean_ids, true ) ) {
                $clean_ids[] = $id;
            }
        }
        if ( empty( $clean_ids ) ) return [];

        $products = [];
        foreach ( $clean_ids as $idx => $id ) {
            $wc = wc_get_product( $id );
            if ( ! $wc ) continue;
            $item = self::enrich_product( $wc );
            $price = (float) ( $item['price_numeric'] ?? 0 );
            if ( empty( $item['is_visible'] ) || empty( $item['is_purchasable'] ) || empty( $item['is_in_stock'] ) || $price <= 0 ) {
                continue;
            }
            // Baseline relevance reflects saved position if explicit reference not re-run.
            $item['relevance_score'] = max( 1, 100 - $idx );
            if ( ! empty( $args['mark_alternative'] ) ) {
                $item['is_alternative'] = true;
            }
            if ( ! empty( $args['requested_product'] ) ) {
                $item['alternative_for'] = (string) $args['requested_product'];
            }
            $products[] = $item;
        }
        if ( empty( $products ) ) return [];

        if ( ! empty( $args['reference'] ) && is_array( $args['reference'] ) ) {
            $products = self::rank_alternatives( $products, $args['reference'] );
        }

        $sort_key = in_array( (string) $sort_by, [ 'relevance', 'price_asc', 'price_desc', 'rating_desc', 'sales_desc', 'newest', 'popularity' ], true )
            ? (string) $sort_by
            : 'relevance';

        if ( 'relevance' !== $sort_key ) {
            $products = self::sort_products( $products, [ 'sort_by' => $sort_key ] );
        }

        return $products;
    }

    /** Pure ranking helper: useful for deterministic tests and consistent, non-fabricated explanations. */
    public static function rank_alternatives( $products, $reference ) {
        if ( ! is_array( $products ) || ! is_array( $reference ) ) return [];
        $reference_brand  = self::normalize_string( (string) ( $reference['brand'] ?? '' ) );
        $reference_type   = self::normalize_string( (string) ( $reference['product_type'] ?? '' ) );
        $reference_gender = self::normalize_string( (string) ( $reference['gender'] ?? '' ) );
        $reference_price  = (float) ( $reference['price_numeric'] ?? 0 );
        $reference_terms  = array_map( 'intval', (array) ( $reference['category_ids'] ?? [] ) );
        $reference_tokens = array_values( array_unique( array_filter( array_map( function( $t ) {
            return self::normalize_string( (string) $t );
        }, array_merge(
            (array) ( $reference['tokens'] ?? [] ),
            (array) ( $reference['tags'] ?? [] ),
            preg_split( '/\s+/u', (string) ( $reference['name'] ?? '' ), -1, PREG_SPLIT_NO_EMPTY )
        ) ), function( $t ) {
            return self::string_length( $t ) >= 3;
        } ) ) );

        foreach ( $products as &$product ) {
            if ( ! is_array( $product ) ) continue;
            $score = 0;
            $reasons = [];

            $candidate_terms = array_map( 'intval', (array) ( $product['category_ids'] ?? [] ) );
            $same_category   = ( ! empty( $reference_terms ) && ! empty( $candidate_terms ) && ! empty( array_intersect( $reference_terms, $candidate_terms ) ) );
            if ( $same_category ) {
                $score += 40;
                $reasons[] = 'من التصنيف نفسه';
            }

            $brand = self::normalize_string( (string) ( $product['brand'] ?? '' ) );
            $blob  = self::product_search_blob( $product );
            $same_brand = $reference_brand !== '' && ( ( $brand !== '' && ( $brand === $reference_brand || self::blob_contains_term( $brand, $reference_brand ) || self::blob_contains_term( $reference_brand, $brand ) ) ) || self::blob_contains_term( $blob, $reference_brand ) );
            if ( $same_brand ) {
                $score += 35;
                $reasons[] = 'من العلامة التجارية نفسها';
            }

            if ( $reference_type !== '' && $reference_type === self::normalize_string( (string) ( $product['product_type'] ?? '' ) ) ) {
                $score += 10;
            }

            // Semantic / usage / shared tag & token similarity
            $token_hits = 0;
            foreach ( $reference_tokens as $rt ) {
                if ( '' !== $rt && self::blob_contains_term( $blob, $rt ) ) {
                    $token_hits++;
                }
            }
            if ( $token_hits > 0 ) {
                $score += min( 35, $token_hits * 12 );
                if ( $token_hits >= 1 && '' !== (string) ( $product['category_label'] ?? '' ) ) {
                    $reasons[] = 'مقارب في النوع والاستخدام';
                }
            }

            $price = (float) ( $product['price_numeric'] ?? 0 );
            if ( $reference_price > 0 && $price > 0 ) {
                $ratio = abs( $price - $reference_price ) / $reference_price;
                $score += max( 0, 15 - (int) round( $ratio * 30 ) );
                if ( $ratio <= 0.25 ) {
                    $reasons[] = 'سعره قريب من المطلوب';
                }
            }

            // Real rating & sales popularity signals (never fabricate)
            $rating_count = max( 0, (int) ( $product['rating_count'] ?? 0 ) );
            $avg_rating   = max( 0, min( 5, (float) ( $product['average_rating'] ?? 0 ) ) );
            if ( $rating_count > 0 && $avg_rating > 0 ) {
                $bayesian = ( ( $avg_rating * $rating_count ) + ( 4.0 * 5 ) ) / ( $rating_count + 5 );
                $score += (int) round( $bayesian * 2 );
                if ( $avg_rating >= 4.2 && $rating_count >= 3 ) {
                    $reasons[] = 'تقييمه مرتفع من العملاء';
                }
            }
            $total_sales = max( 0, (int) ( $product['total_sales'] ?? 0 ) );
            if ( $total_sales > 0 ) {
                $score += min( 12, (int) round( log( 1 + $total_sales ) * 2.5 ) );
                if ( $total_sales >= 10 && count( $reasons ) < 3 ) {
                    $reasons[] = 'من الأكثر مبيعاً في القسم';
                }
            }
            if ( ! empty( $product['is_in_stock'] ) ) {
                $score += 5;
            }
            if ( '' !== $reference_gender && self::product_is_opposite_gender( $product, $reference_gender ) ) {
                $score -= 60;
            }

            if ( empty( $reasons ) && ! empty( $product['category_label'] ) ) {
                $reasons[] = 'متوفر حالياً في قسم ' . sanitize_text_field( (string) $product['category_label'] );
            }

            $product['alternative_score']   = $score;
            $product['relevance_score']     = $score;
            $product['product_id']          = absint( $product['id'] ?? 0 );
            $product['stock_status']        = (string) ( $product['stock_status'] ?? ( ! empty( $product['is_in_stock'] ) ? 'instock' : 'outofstock' ) );
            $product['in_stock']            = ! empty( $product['is_in_stock'] );
            $product['alternative_reasons'] = array_values( array_unique( array_slice( $reasons, 0, 3 ) ) );
        }
        unset( $product );
        usort( $products, function( $a, $b ) {
            $score = (int) ( $b['alternative_score'] ?? 0 ) <=> (int) ( $a['alternative_score'] ?? 0 );
            if ( $score !== 0 ) return $score;
            $sales = (int) ( $b['total_sales'] ?? 0 ) <=> (int) ( $a['total_sales'] ?? 0 );
            if ( $sales !== 0 ) return $sales;
            return (float) ( $b['average_rating'] ?? 0 ) <=> (float) ( $a['average_rating'] ?? 0 );
        } );
        return array_values( $products );
    }

    /** Build factual comparison rows from enriched product records. */
    public static function comparison_summary( $products ) {
        $rows = [];
        foreach ( array_slice( (array) $products, 0, 3 ) as $product ) {
            if ( ! is_array( $product ) ) continue;
            $rows[] = [
                'id'       => absint( $product['id'] ?? 0 ),
                'name'     => sanitize_text_field( (string) ( $product['name'] ?? 'منتج' ) ),
                'price'    => sanitize_text_field( (string) ( $product['price'] ?? '' ) ),
                'stock'    => ! empty( $product['is_in_stock'] ) ? 'متوفر' : 'غير متوفر حالياً',
                'rating'   => (float) ( $product['average_rating'] ?? 0 ),
                'reviews'  => absint( $product['rating_count'] ?? 0 ),
                'brand'    => sanitize_text_field( (string) ( $product['brand'] ?? '' ) ),
                'category' => sanitize_text_field( (string) ( $product['category_label'] ?? '' ) ),
                'type'     => sanitize_key( (string) ( $product['product_type'] ?? 'simple' ) ),
                'sale'     => ! empty( $product['on_sale'] ),
                'attributes' => self::comparison_attribute_text( $product['attributes'] ?? [] ),
            ];
        }
        return count( $rows ) >= 2 ? $rows : [];
    }

    private static function comparison_attribute_text( $attributes ) {
        $values = [];
        foreach ( (array) $attributes as $attribute ) {
            if ( ! is_array( $attribute ) ) continue;
            $label = sanitize_text_field( (string) ( $attribute['label'] ?? $attribute['name'] ?? '' ) );
            $options = array_filter( (array) ( $attribute['values'] ?? [] ), 'is_scalar' );
            $value = sanitize_text_field( implode( ', ', array_map( 'strval', $options ) ) );
            if ( $label !== '' && $value !== '' ) $values[] = $label . ': ' . $value;
            if ( count( $values ) >= 4 ) break;
        }
        return $values;
    }

    public static function exclude_ids( $products, $ids ) {
        $skip = [];
        foreach ( (array) $ids as $id ) {
            if ( is_numeric( $id ) && (int) $id > 0 ) $skip[ (int) $id ] = true;
        }
        if ( empty( $skip ) ) return is_array( $products ) ? array_values( $products ) : [];
        $out = [];
        foreach ( (array) $products as $p ) {
            $id = (int) ( $p['id'] ?? 0 );
            if ( isset( $skip[ $id ] ) ) continue;
            $out[] = $p;
        }
        return $out;
    }

    public static function pick_kitchen_candidate( $products, $already_ids = [], $budget_max = null ) {
        $already = [];
        foreach ( (array) $already_ids as $id ) {
            if ( is_numeric( $id ) && (int) $id > 0 ) $already[ (int) $id ] = true;
        }
        $cap = ( is_numeric( $budget_max ) && (float) $budget_max > 0 ) ? (float) $budget_max : 0;
        $eligible = [];
        foreach ( (array) $products as $p ) {
            if ( ! is_array( $p ) ) continue;
            $id = (int) ( $p['id'] ?? 0 );
            if ( $id <= 0 || isset( $already[ $id ] ) ) continue;
            if ( empty( $p['is_purchasable'] ) || empty( $p['is_in_stock'] ) ) continue;
            $type = (string) ( $p['product_type'] ?? 'simple' );
            if ( $type === 'variable' ) continue;
            if ( $cap > 0 && (float) ( $p['price_numeric'] ?? 0 ) > $cap ) continue;
            $eligible[] = $p;
        }
        if ( empty( $eligible ) ) return null;
        $ranked = self::rank_products( $eligible, [] );
        return $ranked[0] ?? null;
    }

    public static function find_by_name_contains( $needle, $limit = 15, $known = [] ) {
        if ( ! class_exists( 'WooCommerce' ) ) return [];
        $raw_needle = trim( (string) $needle );
        $known      = is_array( $known ) ? $known : [];
        if ( $raw_needle === '' && empty( $known['synonym_terms'] ) ) return [];
        $limit = max( 1, min( 30, absint( $limit ) ) );
        $exclude_ids = array_values( array_filter( array_map( 'intval', (array) ( $known['exclude_ids'] ?? [] ) ) ) );

        $parsed_q = self::sanitize_compound_search_query( $raw_needle );
        $needle   = '' !== $parsed_q['compound'] ? $parsed_q['compound'] : $raw_needle;
        $soft_mods = $parsed_q['soft_modifiers'];

        $ids = [];
        if ( '' !== $needle && function_exists( 'get_posts' ) ) {
            $ids = get_posts( [
                'post_type'      => 'product',
                'post_status'    => 'publish',
                'posts_per_page' => $limit * 3,
                'fields'         => 'ids',
                'no_found_rows'  => true,
                's'              => $needle,
                'orderby'        => 'date',
                'order'          => 'DESC',
            ] );
            if ( ! is_array( $ids ) ) $ids = [];
            if ( empty( $ids ) && ! empty( $parsed_q['core_phrase'] ) && $parsed_q['core_phrase'] !== $needle ) {
                $ids = get_posts( [
                    'post_type'      => 'product',
                    'post_status'    => 'publish',
                    'posts_per_page' => $limit * 3,
                    'fields'         => 'ids',
                    'no_found_rows'  => true,
                    's'              => $parsed_q['core_phrase'],
                    'orderby'        => 'date',
                    'order'          => 'DESC',
                ] );
                if ( ! is_array( $ids ) ) $ids = [];
            }
        }

        $enriched = [];
        $seen_ids = [];
        $norm_compound = '' !== $needle ? self::normalize_string( $needle ) : '';
        $norm_core     = ! empty( $parsed_q['core_phrase'] ) ? self::normalize_string( $parsed_q['core_phrase'] ) : '';
        $core_tokens   = (array) ( $parsed_q['core_terms'] ?? [] );
        // Keep explicit core terms separate from semantic expansions. A generic
        // synonym or derived form may boost a candidate, but cannot be its
        // only title signal for a specific product request.
        $synonym_variants = [];

        $score_field_relevance = function( $item ) use ( $norm_compound, $norm_core, $core_tokens, $soft_mods ) {
            $title_blob = self::normalize_string(
                (string) ( $item['name'] ?? '' ) . ' ' . (string) ( $item['brand'] ?? '' ) . ' ' . (string) ( $item['sku'] ?? '' )
            );
            $desc_blob = self::normalize_string(
                (string) ( $item['short_description'] ?? '' ) . ' ' . (string) ( $item['description'] ?? '' )
            );
            $attr_parts = [];
            foreach ( (array) ( $item['attributes'] ?? [] ) as $attribute ) {
                if ( ! is_array( $attribute ) ) continue;
                $attr_parts[] = implode( ' ', array_map( 'strval', (array) ( $attribute['values'] ?? [] ) ) );
            }
            $attr_blob = self::normalize_string( implode( ' ', $attr_parts ) );

            $fscore     = 0;
            $title_hits = 0;
            if ( '' !== $norm_compound && self::blob_contains_term( $title_blob, $norm_compound ) ) {
                $fscore += 320;
            }
            if ( '' !== $norm_core && self::blob_contains_term( $title_blob, $norm_core ) ) {
                $fscore += 220;
            }
            foreach ( $core_tokens as $ct ) {
                $in_title = self::blob_contains_term( $title_blob, $ct );
                if ( ! $in_title && class_exists( 'SA_Taxonomy_Tree_Resolver' ) ) {
                    foreach ( SA_Taxonomy_Tree_Resolver::stem_variants( $ct ) as $sv ) {
                        if ( self::string_length( $sv ) >= 3 && self::blob_contains_term( $title_blob, $sv ) ) {
                            $in_title = true;
                            break;
                        }
                    }
                }
                if ( $in_title ) {
                    $title_hits++;
                    $fscore += 90;
                } else {
                    $sec_text     = $desc_blob . ' ' . $attr_blob;
                    $in_secondary = self::blob_contains_term( $sec_text, $ct );
                    if ( ! $in_secondary && class_exists( 'SA_Taxonomy_Tree_Resolver' ) ) {
                        foreach ( SA_Taxonomy_Tree_Resolver::stem_variants( $ct ) as $sv ) {
                            if ( self::string_length( $sv ) >= 3 && self::blob_contains_term( $sec_text, $sv ) ) {
                                $in_secondary = true;
                                break;
                            }
                        }
                    }
                    if ( $in_secondary ) {
                        $fscore += 15;
                    }
                }
            }
            if ( 0 === $title_hits && ! empty( $core_tokens ) ) {
                $fscore -= 120;
            }
            $full_blob = trim( $title_blob . ' ' . $desc_blob . ' ' . $attr_blob );
            foreach ( $soft_mods as $sm ) {
                if ( self::blob_contains_term( $full_blob, $sm ) ) {
                    $fscore += 40;
                }
            }
            return [ $fscore, $title_hits ];
        };

        $variants = [];
        if ( '' !== $needle ) {
            $norm_needle = self::normalize_string( $needle );
            $variants[]  = $norm_needle;
            $needle_stop = [ 'في', 'من', 'علي', 'على', 'عن', 'مع', 'الي', 'لي', 'لك', 'شيء', 'شئ', 'شي', 'حاجه', 'غرض', 'اغراض', 'اغراضي', 'بحدود', 'تحت', 'اقل', 'ابغي', 'ابغى', 'ابي', 'اريد', 'اشتي', 'ابحث', 'عندكم', 'اصلي', 'الاصلي', 'اصليه', 'جديد', 'الجديد' ];
            foreach ( preg_split( '/\s+/u', $norm_needle, -1, PREG_SPLIT_NO_EMPTY ) as $ntok ) {
                if ( ( self::string_length( $ntok ) >= 3 || preg_match( '/^(?:\d{1,3}|[a-z]+\d+|\d+[a-z]+)$/i', $ntok ) ) && ! in_array( $ntok, $needle_stop, true ) ) {
                    $variants[] = $ntok;
                }
            }
            if ( preg_match( '/(?:يرتب|ترتيب|ينظم|تنظيم|منظم|تخزين)/u', $norm_needle ) ) {
                $variants = array_merge( $variants, [ 'منظم', 'منظمات', 'ترتيب', 'تنظيم', 'تخزين', 'رف', 'رفوف', 'سله', 'حافظات' ] );
            }
        }
        if ( ! empty( $known['synonym_terms'] ) && is_array( $known['synonym_terms'] ) ) {
            foreach ( $known['synonym_terms'] as $st ) {
                $sn = self::normalize_string( (string) $st );
                if ( '' !== $sn ) {
                    $synonym_variants[] = $sn;
                }
            }
        }
        if ( class_exists( 'SA_Taxonomy_Tree_Resolver' ) ) {
            if ( '' !== $needle ) {
                $synonym_variants = array_merge( $synonym_variants, SA_Taxonomy_Tree_Resolver::get_synonym_pool( $needle ) );
                foreach ( preg_split( '/\s+/u', SA_Taxonomy_Tree_Resolver::normalize_ar( $needle ), -1, PREG_SPLIT_NO_EMPTY ) as $tk ) {
                    $synonym_variants = array_merge( $synonym_variants, SA_Taxonomy_Tree_Resolver::stem_variants( $tk ) );
                }
            }
        }
        $synonym_variants = array_values( array_unique( array_filter( array_map( function( $v ) {
            return self::normalize_string( (string) $v );
        }, $synonym_variants ), function( $v ) {
            return self::string_length( $v ) >= 3 || 1 === preg_match( '/^(?:\d{1,3}|[a-z]+\d+|\d+[a-z]+)$/i', $v );
        } ) ) );
        $variants = array_merge( $variants, $synonym_variants );
        $variants = array_values( array_unique( array_filter( array_map( function( $v ) {
            return self::normalize_string( (string) $v );
        }, $variants ), function( $v ) {
            return self::string_length( $v ) >= 3 || 1 === preg_match( '/^(?:\d{1,3}|[a-z]+\d+|\d+[a-z]+)$/i', $v );
        } ) ) );

        foreach ( array_unique( array_map( 'intval', $ids ) ) as $id ) {
            if ( $id <= 0 || in_array( $id, $exclude_ids, true ) || ! function_exists( 'wc_get_product' ) ) continue;
            $wc = wc_get_product( $id );
            if ( $wc && method_exists( $wc, 'is_type' ) && $wc->is_type( 'variation' ) && method_exists( $wc, 'get_parent_id' ) ) {
                $pid = (int) $wc->get_parent_id();
                if ( $pid > 0 ) {
                    $id = $pid;
                    $wc = wc_get_product( $pid );
                }
            }
            if ( ! $wc || isset( $seen_ids[ $id ] ) || in_array( $id, $exclude_ids, true ) ) continue;
            $item = self::enrich_product( $wc );
            list( $fscore, $title_hits ) = $score_field_relevance( $item );
            // Description/attribute hits or generic synonyms alone do not
            // qualify a specific query; keep at least one core title signal.
            if ( ! empty( $core_tokens ) && 0 === $title_hits ) {
                continue;
            }
            $item['_direct_hit']        = 1;
            $item['_field_match_score'] = $fscore;
            $enriched[] = $item;
            $seen_ids[ $id ] = true;
        }

        // Arabic stem-aware & semantic synonym expansion across in-stock WooCommerce products
        // Runs whenever direct WP LIKE 's' returns fewer than $limit items (so synonym products supplement up to 3+).
        if ( count( $enriched ) < $limit && function_exists( 'wc_get_products' ) ) {
            if ( ! empty( $variants ) ) {
                $pool = wc_get_products( [
                    'status'       => 'publish',
                    'limit'        => 60,
                    'return'       => 'objects',
                    'stock_status' => 'instock',
                ] );
                foreach ( (array) $pool as $wc ) {
                    if ( ! is_object( $wc ) ) continue;
                    $pid = method_exists( $wc, 'get_id' ) ? (int) $wc->get_id() : 0;
                    if ( $pid <= 0 || isset( $seen_ids[ $pid ] ) || in_array( $pid, $exclude_ids, true ) ) continue;
                    $item = self::enrich_product( $wc );
                    $title_blob = self::normalize_string(
                        (string) ( $item['name'] ?? '' ) . ' ' . (string) ( $item['brand'] ?? '' ) . ' ' . (string) ( $item['sku'] ?? '' )
                    );
                    $blob = self::product_search_blob( $item );
                    $matched_score = 0;
                    $in_title_any  = false;
                    $primary_title_hit = false;
                    foreach ( $core_tokens as $ct ) {
                        if ( self::blob_contains_term( $title_blob, $ct ) ) {
                            $primary_title_hit = true;
                            break;
                        }
                        if ( class_exists( 'SA_Taxonomy_Tree_Resolver' ) ) {
                            foreach ( SA_Taxonomy_Tree_Resolver::stem_variants( $ct ) as $sv ) {
                                if ( self::string_length( $sv ) >= 3 && self::blob_contains_term( $title_blob, $sv ) ) {
                                    $primary_title_hit = true;
                                    break 2;
                                }
                            }
                        }
                    }
                    foreach ( $variants as $v ) {
                        if ( self::blob_contains_term( $title_blob, $v ) ) {
                            $in_title_any = true;
                            $matched_score += ( false !== strpos( $v, ' ' ) ? 180 : 80 );
                        } elseif ( self::blob_contains_term( $blob, $v ) ) {
                            $matched_score += ( false !== strpos( $v, ' ' ) ? 35 : 15 );
                        }
                    }
                    if ( $matched_score > 0 ) {
                        list( $fscore, $title_hits ) = $score_field_relevance( $item );
                        if ( ! empty( $core_tokens ) && ! $primary_title_hit ) {
                            continue;
                        }
                        if ( ! $in_title_any && count( $core_tokens ) >= 2 ) {
                            // Never let an unrelated product matching only scattered description/attribute tokens rank ahead of title hits.
                            $fscore -= 100;
                        }
                        $item['_syn_hit_score']     = $matched_score;
                        $item['_field_match_score'] = $fscore;
                        $enriched[] = $item;
                        $seen_ids[ $pid ] = true;
                    }
                }
            }
        }

        $enriched = array_values( array_filter( $enriched, function( $p ) use ( $exclude_ids ) {
            $pid = (int) ( $p['id'] ?? 0 );
            if ( in_array( $pid, $exclude_ids, true ) ) return false;
            $price = (float) ( $p['price_numeric'] ?? 0 );
            return ! empty( $p['is_visible'] )
                && ! empty( $p['is_purchasable'] )
                && ! empty( $p['is_in_stock'] )
                && $price > 0;
        } ) );

        $enriched = self::deduplicate( $enriched );
        $enriched = self::apply_budget_filter( $enriched, $known );

        $gender = trim( (string) ( $known['gender'] ?? '' ) );
        if ( '' !== $gender ) {
            $gender_filtered = array_values( array_filter( $enriched, function( $p ) use ( $gender ) {
                return ! self::product_is_opposite_gender( $p, $gender );
            } ) );
            if ( ! empty( $gender_filtered ) ) {
                $enriched = $gender_filtered;
            }
        }

        $known['name_contains'] = $needle;
        $enriched = array_values( array_filter( $enriched, function( $product ) use ( $known ) { return ! self::matches_disliked_preferences( $product, (array) ( $known['disliked_products'] ?? [] ) ); } ) );
        $enriched = self::rank_products( $enriched, $known );
        usort( $enriched, function( $a, $b ) {
            $fa = (int) ( $a['_field_match_score'] ?? 0 ) + (int) ( $a['_syn_hit_score'] ?? 0 );
            $fb = (int) ( $b['_field_match_score'] ?? 0 ) + (int) ( $b['_syn_hit_score'] ?? 0 );
            if ( $fa !== $fb ) return $fb <=> $fa;
            $da = (int) ( $a['_direct_hit'] ?? 0 );
            $db = (int) ( $b['_direct_hit'] ?? 0 );
            if ( $da !== $db ) return $db <=> $da;
            return 0;
        } );
        foreach ( $enriched as &$item ) {
            unset( $item['_direct_hit'], $item['_syn_hit_score'], $item['_field_match_score'] );
        }
        unset( $item );
        return array_slice( $enriched, 0, $limit );
    }

    private static function matches_disliked_preferences( $product, $disliked ) {
        if ( empty( $disliked ) || ! is_array( $product ) ) return false;
        $blob = self::normalize_string( (string) ( $product['name'] ?? '' ) . ' ' . (string) ( $product['short_description'] ?? '' ) . ' ' . implode( ' ', (array) ( $product['tags'] ?? [] ) ) . ' ' . (string) ( $product['brand'] ?? '' ) );
        foreach ( $disliked as $item ) {
            $item = self::normalize_string( (string) $item );
            if ( $item !== '' && self::blob_contains_term( $blob, $item ) ) return true;
        }
        return false;
    }

    private static function product_match_score( $p, $known ) {
        $score = 0;
        $name  = self::normalize_string( (string) ( $p['name'] ?? '' ) );
        $blob  = self::product_search_blob( $p );

        if ( ! empty( $known['name_contains'] ) ) {
            $needle = self::normalize_string( (string) $known['name_contains'] );
            if ( $needle !== '' && self::blob_contains_term( $name, $needle ) ) $score += 1000;
        }
        if ( ! empty( $known['brand'] ) ) {
            $brand  = self::normalize_string( (string) $known['brand'] );
            $pbrand = self::normalize_string( (string) ( $p['brand'] ?? '' ) );
            if ( $brand !== '' && ( $pbrand === $brand || self::blob_contains_term( $blob, $brand ) ) ) $score += 800;
        }

        // Domain-specific preferences remain strong signals, but are no longer
        // the only signals available to the recommendation engine.
        foreach ( [ 'skin_type', 'skin_tone', 'hair_type', 'purpose', 'category', 'product_type', 'gender', 'use_case', 'material', 'color', 'size' ] as $field ) {
            if ( empty( $known[ $field ] ) || ! is_scalar( $known[ $field ] ) ) continue;
            $needle = self::normalize_string( (string) $known[ $field ] );
            if ( $needle === '' ) continue;
            $weight = in_array( $field, [ 'purpose', 'category', 'use_case' ], true ) ? 360 : 260;
            if ( self::blob_contains_term( $blob, $needle ) ) {
                $score += $weight;
                continue;
            }
            // Multi-word requests often share only the important terms.
            $tokens = preg_split( '/\s+/u', $needle, -1, PREG_SPLIT_NO_EMPTY );
            $hits = 0;
            foreach ( (array) $tokens as $token ) {
                if ( self::string_length( $token ) >= 2 && self::blob_contains_term( $blob, $token ) ) $hits++;
            }
            if ( $hits > 0 ) $score += min( $weight - 40, (int) round( $weight * $hits / max( 1, count( $tokens ) ) ) );
        }

        $purpose = self::normalize_string( (string) ( $known['purpose'] ?? '' ) );
        if ( $purpose !== '' && self::blob_contains_term( $purpose, 'حبوب' ) && ( self::blob_contains_term( $blob, 'حب الشباب' ) || self::blob_contains_term( $blob, 'حبوب' ) ) ) $score += 120;

        foreach ( (array) ( $known['profile_hints'] ?? [] ) as $hint ) {
            if ( ! is_scalar( $hint ) ) continue;
            $hint = self::normalize_string( (string) $hint );
            if ( $hint !== '' && self::blob_contains_term( $blob, $hint ) ) $score += 80;
        }

        // Price preference is a soft ranking signal. Explicit maximum budgets
        // are still enforced separately as a hard exclusion.
        $price = (float) ( $p['price_numeric'] ?? 0 );
        $target = 0.0;
        if ( isset( $known['preferred_price'] ) && is_numeric( $known['preferred_price'] ) ) {
            $target = (float) $known['preferred_price'];
        } elseif ( isset( $known['budget_min'], $known['budget_max'] ) && is_numeric( $known['budget_min'] ) && is_numeric( $known['budget_max'] ) ) {
            $target = ( (float) $known['budget_min'] + (float) $known['budget_max'] ) / 2;
        } elseif ( isset( $known['budget_max'] ) && is_numeric( $known['budget_max'] ) ) {
            $target = (float) $known['budget_max'];
        }
        if ( $price > 0 && $target > 0 ) {
            $distance = abs( $price - $target ) / $target;
            $score += max( 0, 100 - (int) round( min( 1, $distance ) * 100 ) );
        }

        // Quality uses a Bayesian-adjusted rating so one 5-star review does not
        // automatically outrank a consistently well-reviewed product.
        $rating_count = max( 0, (int) ( $p['rating_count'] ?? 0 ) );
        $rating = max( 0, min( 5, (float) ( $p['average_rating'] ?? 0 ) ) );
        if ( $rating_count > 0 && $rating > 0 ) {
            $prior_count = 5;
            $adjusted = ( ( $rating * $rating_count ) + ( 4.2 * $prior_count ) ) / ( $rating_count + $prior_count );
            $score += (int) round( $adjusted * 8 );
        }
        $sales = max( 0, (int) ( $p['total_sales'] ?? 0 ) );
        if ( $sales > 0 ) $score += min( 35, (int) round( log( 1 + $sales ) * 5 ) );
        if ( ! empty( $p['on_sale'] ) && $price > 0 ) $score += 12;

        return $score;
    }

    private static function product_search_blob( $p ) {
        $parts = [
            (string) ( $p['name'] ?? '' ),
            (string) ( $p['short_description'] ?? '' ),
            (string) ( $p['description'] ?? '' ),
            (string) ( $p['brand'] ?? '' ),
            (string) ( $p['category_label'] ?? '' ),
            implode( ' ', (array) ( $p['tags'] ?? [] ) ),
        ];
        foreach ( (array) ( $p['attributes'] ?? [] ) as $attribute ) {
            if ( ! is_array( $attribute ) ) continue;
            $parts[] = (string) ( $attribute['name'] ?? '' );
            $parts[] = (string) ( $attribute['label'] ?? '' );
            $parts[] = implode( ' ', array_map( 'strval', (array) ( $attribute['values'] ?? [] ) ) );
        }
        return self::normalize_string( implode( ' ', $parts ) );
    }

    private static function recommendation_reasons( $p, $known ) {
        $reasons = [];
        $blob = self::product_search_blob( $p );
        if ( ! empty( $known['brand'] ) && self::blob_contains_term( $blob, self::normalize_string( (string) $known['brand'] ) ) ) $reasons[] = 'يطابق العلامة التجارية المطلوبة';
        foreach ( [ 'purpose' => 'يناسب الغرض المطلوب', 'category' => 'ينتمي إلى الفئة المطلوبة', 'use_case' => 'يناسب طريقة الاستخدام', 'skin_type' => 'يتوافق مع نوع البشرة', 'hair_type' => 'يتوافق مع نوع الشعر', 'color' => 'يطابق اللون المطلوب', 'size' => 'يطابق المقاس المطلوب', 'material' => 'يطابق الخامة المطلوبة' ] as $field => $label ) {
            if ( empty( $known[ $field ] ) || ! is_scalar( $known[ $field ] ) ) continue;
            $needle = self::normalize_string( (string) $known[ $field ] );
            if ( $needle !== '' && self::blob_contains_term( $blob, $needle ) ) $reasons[] = $label;
        }
        $price = (float) ( $p['price_numeric'] ?? 0 );
        $target = isset( $known['preferred_price'] ) && is_numeric( $known['preferred_price'] ) ? (float) $known['preferred_price'] : ( ( isset( $known['budget_max'] ) && is_numeric( $known['budget_max'] ) ) ? (float) $known['budget_max'] : 0 );
        if ( $price > 0 && $target > 0 && $price <= $target ) $reasons[] = 'ضمن الميزانية المحددة';
        if ( ! empty( $p['on_sale'] ) ) $reasons[] = 'يتوفر عليه تخفيض';
        if ( (int) ( $p['rating_count'] ?? 0 ) >= 5 && (float) ( $p['average_rating'] ?? 0 ) >= 4 ) $reasons[] = 'يحظى بتقييمات جيدة من العملاء';
        if ( empty( $reasons ) ) $reasons[] = 'من الخيارات المتاحة المطابقة لمعايير البحث';
        return array_values( array_unique( $reasons ) );
    }

    private static function string_length( $value ) {
        return function_exists( 'mb_strlen' ) ? mb_strlen( (string) $value, 'UTF-8' ) : strlen( (string) $value );
    }

    // -------------------------------------------------------------------------
    // Text normalization helpers shared with other shopping services.
    // -------------------------------------------------------------------------

    public static function normalize_term_label( $text ) {
        $text = (string) $text;
        $text = function_exists( 'mb_strtolower' ) ? mb_strtolower( $text, 'UTF-8' ) : strtolower( $text );
        $text = str_replace(
            [ 'أ', 'إ', 'آ', 'ٱ', 'ى', 'ة', 'ؤ', 'ئ', 'ـ' ],
            [ 'ا', 'ا', 'ا', 'ا', 'ي', 'ه', 'و', 'ي', '' ],
            $text
        );
        $text = preg_replace( '/[\x{064B}-\x{065F}\x{0670}]/u', '', $text );
        $text = preg_replace( '/\s+/u', ' ', $text );
        return trim( $text );
    }

    public static function term_labels_match( $a, $b ) {
        $na = self::normalize_term_label( $a );
        $nb = self::normalize_term_label( $b );
        if ( $na === '' || $nb === '' ) return false;
        if ( $na === $nb ) return true;
        $la = function_exists( 'mb_strlen' ) ? mb_strlen( $na, 'UTF-8' ) : strlen( $na );
        $lb = function_exists( 'mb_strlen' ) ? mb_strlen( $nb, 'UTF-8' ) : strlen( $nb );
        if ( $la >= 3 && $lb >= 3 && ( strpos( $na, $nb ) !== false || strpos( $nb, $na ) !== false ) ) {
            return true;
        }
        similar_text( $na, $nb, $pct );
        return $pct >= 78;
    }

    private static function fetch_catalog_product_ids( $query, $limit ) {
        $args = [
            'post_type' => 'product', 'post_status' => 'publish',
            'posts_per_page' => max( 1, min( 300, (int) $limit ) ),
            'fields' => 'ids', 'no_found_rows' => true,
            'orderby' => 'date', 'order' => 'DESC',
        ];
        if ( is_string( $query ) && trim( $query ) !== '' ) $args['s'] = trim( $query );
        $ids = get_posts( $args );
        // For conversational requests without a literal product name, use the
        // recent catalog as candidates and let explicit answers determine ranking.
        if ( empty( $ids ) && ! empty( $args['s'] ) ) {
            unset( $args['s'] );
            $ids = get_posts( $args );
        }
        return is_array( $ids ) ? array_map( 'intval', $ids ) : [];
    }

    // -------------------------------------------------------------------------
    // Enrichment
    // -------------------------------------------------------------------------

    public static function enrich_for_cart( $wc_product ) {
        if ( ! $wc_product ) return null;
        if ( method_exists( $wc_product, 'is_type' ) && $wc_product->is_type( 'variable' ) ) {
            $children = method_exists( $wc_product, 'get_children' ) ? (array) $wc_product->get_children() : [];
            foreach ( $children as $vid ) {
                if ( ! function_exists( 'wc_get_product' ) ) break;
                $variation = wc_get_product( $vid );
                if ( ! $variation ) continue;
                if ( method_exists( $variation, 'is_purchasable' ) && ! $variation->is_purchasable() ) continue;
                if ( method_exists( $variation, 'is_in_stock' ) && ! $variation->is_in_stock() ) continue;
                return self::enrich_product( $variation );
            }
            return null;
        }
        return self::enrich_product( $wc_product );
    }

    public static function is_valid_product_image_url( $url ) {
        $clean = trim( (string) $url );
        if ( '' === $clean ) {
            return false;
        }
        $lower = strtolower( $clean );
        foreach ( [ 'woocommerce-placeholder', '/placeholder.', 'placeholder.png', 'placeholder.jpg', 'placeholder.jpeg', 'placeholder.webp', 'no-image', 'no_image', 'default-product' ] as $marker ) {
            if ( false !== strpos( $lower, $marker ) ) {
                return false;
            }
        }
        return (bool) preg_match( '#^https?://#i', $clean );
    }

    public static function resolve_product_image_urls( $wc_product, $size = 'large' ) {
        if ( ! $wc_product || ! is_object( $wc_product ) ) {
            return [ 'primary' => '', 'images' => [] ];
        }
        $urls = [];
        $push_attachment = function( $att_id ) use ( &$urls, $size ) {
            $att_id = (int) $att_id;
            if ( $att_id <= 0 || ! function_exists( 'wp_get_attachment_image_url' ) ) {
                return;
            }
            $u = (string) wp_get_attachment_image_url( $att_id, $size );
            if ( '' === $u && 'full' !== $size ) {
                $u = (string) wp_get_attachment_image_url( $att_id, 'full' );
            }
            if ( '' !== $u ) {
                $clean = function_exists( 'esc_url_raw' ) ? esc_url_raw( $u ) : $u;
                if ( self::is_valid_product_image_url( $clean ) && ! in_array( $clean, $urls, true ) ) {
                    $urls[] = $clean;
                }
            }
        };

        if ( method_exists( $wc_product, 'get_image_id' ) ) {
            $push_attachment( $wc_product->get_image_id() );
        }
        if ( method_exists( $wc_product, 'get_gallery_image_ids' ) ) {
            foreach ( (array) $wc_product->get_gallery_image_ids() as $gid ) {
                $push_attachment( $gid );
            }
        }

        // Variation fallback: inherit parent thumbnail/gallery when variation lacks its own image.
        $parent_id = method_exists( $wc_product, 'get_parent_id' ) ? (int) $wc_product->get_parent_id() : 0;
        if ( $parent_id > 0 && function_exists( 'wc_get_product' ) ) {
            $parent_wc = wc_get_product( $parent_id );
            if ( $parent_wc && is_object( $parent_wc ) ) {
                if ( method_exists( $parent_wc, 'get_image_id' ) ) {
                    $push_attachment( $parent_wc->get_image_id() );
                }
                if ( method_exists( $parent_wc, 'get_gallery_image_ids' ) ) {
                    foreach ( (array) $parent_wc->get_gallery_image_ids() as $gid ) {
                        $push_attachment( $gid );
                    }
                }
            }
        }

        // Variable parent fallback: collect in-stock variation images when parent gallery/thumb is sparse.
        if ( method_exists( $wc_product, 'is_type' ) && $wc_product->is_type( 'variable' ) && method_exists( $wc_product, 'get_children' ) && function_exists( 'wc_get_product' ) ) {
            foreach ( array_slice( (array) $wc_product->get_children(), 0, 5 ) as $vid ) {
                $v = wc_get_product( (int) $vid );
                if ( ! $v || ( method_exists( $v, 'is_in_stock' ) && ! $v->is_in_stock() ) ) {
                    continue;
                }
                if ( method_exists( $v, 'get_image_id' ) ) {
                    $push_attachment( $v->get_image_id() );
                }
                if ( count( $urls ) >= 5 ) {
                    break;
                }
            }
        }

        return [
            'primary' => $urls[0] ?? '',
            'images'  => array_slice( $urls, 0, 6 ),
        ];
    }

    public static function resolve_effective_prices( $wc_product ) {
        $price_numeric   = method_exists( $wc_product, 'get_price' ) ? (float) $wc_product->get_price() : 0.0;
        $regular_numeric = method_exists( $wc_product, 'get_regular_price' ) ? (float) $wc_product->get_regular_price() : 0.0;

        if ( $price_numeric <= 0 && method_exists( $wc_product, 'is_type' ) && $wc_product->is_type( 'variable' ) ) {
            if ( method_exists( $wc_product, 'get_variation_price' ) ) {
                $price_numeric = (float) $wc_product->get_variation_price( 'min', true );
            }
            if ( method_exists( $wc_product, 'get_variation_regular_price' ) ) {
                $regular_numeric = (float) $wc_product->get_variation_regular_price( 'min', true );
            }
            if ( $price_numeric <= 0 && method_exists( $wc_product, 'get_children' ) && function_exists( 'wc_get_product' ) ) {
                foreach ( array_slice( (array) $wc_product->get_children(), 0, 8 ) as $vid ) {
                    $var = wc_get_product( (int) $vid );
                    if ( ! $var || ( method_exists( $var, 'is_in_stock' ) && ! $var->is_in_stock() ) ) {
                        continue;
                    }
                    $vp = (float) $var->get_price();
                    if ( $vp > 0 ) {
                        $price_numeric   = $vp;
                        $regular_numeric = (float) $var->get_regular_price();
                        break;
                    }
                }
            }
        }

        if ( $regular_numeric <= 0 ) {
            $regular_numeric = $price_numeric;
        }
        $currency = function_exists( 'get_woocommerce_currency' ) ? (string) get_woocommerce_currency() : '';
        $on_sale  = method_exists( $wc_product, 'is_on_sale' ) && $wc_product->is_on_sale() && $regular_numeric > $price_numeric && $price_numeric > 0;
        $price_formatted = ( $price_numeric > 0 ) ? trim( $price_numeric . ' ' . $currency ) : '';

        return [
            'price_numeric'   => $price_numeric,
            'regular_price'   => $regular_numeric,
            'on_sale'         => $on_sale,
            'currency'        => $currency,
            'price_formatted' => $price_formatted,
        ];
    }

    public static function enrich_product_card( $wc_product ) {
        if ( ! $wc_product || ! is_object( $wc_product ) ) {
            return null;
        }
        return self::enrich_product( $wc_product );
    }

    private static function enrich_product( $wc_product ) {
        $id = (int) $wc_product->get_id();

        $img_bundle = self::resolve_product_image_urls( $wc_product, 'large' );
        $image      = $img_bundle['primary'];
        $images     = $img_bundle['images'];

        $attributes = self::extract_attributes( $wc_product );

        $short_description = wp_strip_all_tags( (string) $wc_product->get_short_description() );
        $full_description  = method_exists( $wc_product, 'get_description' )
            ? wp_strip_all_tags( (string) $wc_product->get_description() )
            : '';
        if ( self::string_length( $full_description ) > 1500 ) {
            $full_description = function_exists( 'mb_substr' )
                ? mb_substr( $full_description, 0, 1500, 'UTF-8' )
                : substr( $full_description, 0, 1500 );
        }

        $focus_keyword = trim( (string) get_post_meta( $id, 'rank_math_focus_keyword', true ) );

        $date_created = $wc_product->get_date_created();
        $date_ts      = $date_created ? $date_created->getTimestamp() : 0;

        $total_sales = (int) get_post_meta( $id, 'total_sales', true );

        $pricing         = self::resolve_effective_prices( $wc_product );
        $price_numeric   = $pricing['price_numeric'];
        $regular_numeric = $pricing['regular_price'];
        $on_sale         = $pricing['on_sale'];
        $price_formatted = $pricing['price_formatted'];

        $tags = [];
        $tag_terms = get_the_terms( $id, 'product_tag' );
        if ( ! is_wp_error( $tag_terms ) && is_array( $tag_terms ) ) {
            foreach ( $tag_terms as $tag ) {
                if ( is_object( $tag ) && ! empty( $tag->name ) ) $tags[] = (string) $tag->name;
            }
        }
        $brand = '';
        if ( method_exists( $wc_product, 'get_attribute' ) ) {
            foreach ( [ 'pa_brand', 'brand', 'العلامة' ] as $bk ) {
                $bv = $wc_product->get_attribute( $bk );
                if ( is_string( $bv ) && trim( $bv ) !== '' ) {
                    $brand = trim( $bv );
                    break;
                }
            }
        }

        $category_label = '';
        $category_ids   = [];
        $terms = get_the_terms( $id, 'product_cat' );
        if ( ! is_wp_error( $terms ) && is_array( $terms ) ) {
            $leaf = '';
            $first = '';
            foreach ( $terms as $term ) {
                if ( ! is_object( $term ) ) continue;
                if ( ! empty( $term->term_id ) ) {
                    $category_ids[] = absint( $term->term_id );
                }
                if ( empty( $term->name ) ) continue;
                if ( isset( $term->slug ) && $term->slug === 'uncategorized' ) continue;
                if ( $first === '' ) $first = (string) $term->name;
                if ( ! empty( $term->parent ) ) $leaf = (string) $term->name;
            }
            $category_label = $leaf !== '' ? $leaf : $first;
        } elseif ( is_wp_error( $terms ) ) {
            $category_ids = self::get_product_category_ids( $id );
        }
        $category_ids = array_values( array_unique( array_filter( $category_ids ) ) );

        $is_in_stock = (bool) $wc_product->is_in_stock();
        $stock_status = method_exists( $wc_product, 'get_stock_status' )
            ? (string) $wc_product->get_stock_status()
            : ( $is_in_stock ? 'instock' : 'outofstock' );

        return [
            'id'                => $id,
            'product_id'        => $id,
            'name'              => $wc_product->get_name(),
            'url'               => get_permalink( $id ),
            'price'             => $price_formatted,
            'price_numeric'     => $price_numeric,
            'regular_price'     => $regular_numeric,
            'on_sale'           => $on_sale ? 1 : 0,
            'category_label'    => $category_label,
            'category_ids'      => $category_ids,
            'currency'          => $pricing['currency'],
            'image'             => $image,
            'images'            => $images,
            'short_description' => $short_description,
            'description'       => $full_description,
            'focus_keyword'     => $focus_keyword,
            'sku'               => (string) $wc_product->get_sku(),
            'attributes'        => $attributes,
            'total_sales'       => $total_sales,
            'date_ts'           => $date_ts,
            'average_rating'    => method_exists( $wc_product, 'get_average_rating' ) ? (float) $wc_product->get_average_rating() : 0.0,
            'rating_count'      => method_exists( $wc_product, 'get_rating_count' ) ? (int) $wc_product->get_rating_count() : 0,
            'brand'             => $brand,
            'tags'              => $tags,
            'product_type'      => method_exists( $wc_product, 'get_type' ) ? (string) $wc_product->get_type() : 'simple',
            'parent_id'         => method_exists( $wc_product, 'get_parent_id' ) ? (int) $wc_product->get_parent_id() : 0,
            'stock_status'      => $stock_status,
            'in_stock'          => $is_in_stock,
            'relevance_score'   => 0,
            'is_visible'        => $wc_product->is_visible(),
            'is_purchasable'    => $wc_product->is_purchasable(),
            'is_in_stock'       => $is_in_stock,
        ];
    }

    private static function get_product_category_ids( $product_id ) {
        if ( ! function_exists( 'wp_get_post_terms' ) ) return [];
        $ids = wp_get_post_terms( absint( $product_id ), 'product_cat', [ 'fields' => 'ids' ] );
        if ( is_wp_error( $ids ) || ! is_array( $ids ) ) return [];
        return array_values( array_filter( array_map( 'absint', $ids ) ) );
    }

    private static function extract_attributes( $wc_product ) {
        $result = [];
        foreach ( $wc_product->get_attributes() as $attr ) {
            if ( ! is_object( $attr ) || ! method_exists( $attr, 'get_options' ) ) continue;

            $attr_name = $attr->get_name();
            $label     = function_exists( 'wc_attribute_label' )
                ? wc_attribute_label( $attr_name )
                : $attr_name;

            $values = [];
            foreach ( $attr->get_options() as $option ) {
                if ( is_numeric( $option ) ) {
                    $term = get_term( (int) $option );
                    $values[] = ( $term && ! is_wp_error( $term ) ) ? $term->name : (string) $option;
                } else {
                    $values[] = (string) $option;
                }
            }

            if ( ! empty( $values ) ) {
                $result[] = [
                    'name'   => $attr_name,
                    'label'  => $label,
                    'values' => array_values( array_unique( $values ) ),
                ];
            }
        }
        return $result;
    }

    // -------------------------------------------------------------------------
    // Filtering
    // -------------------------------------------------------------------------

private static function apply_attribute_filters( $products, $def, $known ) {
        $filters = [];

        foreach ( $def['critical_questions'] ?? [] as $q ) {
            if ( ( $q['filter_by'] ?? '' ) !== 'attribute' ) continue;
            $key = $q['key'] ?? '';
            if ( empty( $key ) || ! isset( $known[ $key ] ) || ! is_scalar( $known[ $key ] ) ) continue;
            $aliases = $q['attribute_aliases'] ?? [];
            if ( empty( $aliases ) || ! is_array( $aliases ) ) continue;
            $filters[] = [
                'value'   => (string) $known[ $key ],
                'aliases' => $aliases,
            ];
        }

        if ( empty( $filters ) ) return $products;

        // 1) Exact match
        $exact = array_values( array_filter( $products, function( $p ) use ( $filters ) {
            foreach ( $filters as $f ) {
                if ( ! self::product_has_attribute_value( $p, $f['aliases'], $f['value'] ) ) {
                    return false;
                }
            }
            return true;
        } ) );

        if ( ! empty( $exact ) ) return $exact;

        // 2) Relaxed match: ±1 for numeric values only
        $relaxed = [];
        foreach ( $products as $p ) {
            $match = true;
            foreach ( $filters as $f ) {
                $candidates = [ $f['value'] ];
                if ( is_numeric( $f['value'] ) ) {
                    $n = (int) $f['value'];
                    if ( $n > 1 ) $candidates[] = (string) ( $n - 1 );
                    $candidates[] = (string) ( $n + 1 );
                }

                $found = false;
                foreach ( $candidates as $c ) {
                    if ( self::product_has_attribute_value( $p, $f['aliases'], $c ) ) {
                        $found = true;
                        break;
                    }
                }
                if ( ! $found ) { $match = false; break; }
            }
            if ( $match ) {
                $p['size_fallback'] = true;
                $relaxed[] = $p;
            }
        }

        if ( ! empty( $relaxed ) ) return $relaxed;

        // 3) Last resort: return unfiltered products with a flag
        foreach ( $products as &$p ) {
            $p['attribute_fallback_unfiltered'] = true;
        }
        unset( $p );

        return $products;
    }

    private static function product_has_attribute_value( $product, $aliases, $value ) {
        $needle = self::normalize_string( $value );
        if ( $needle === '' ) return true;

        foreach ( (array) ( $product['attributes'] ?? [] ) as $attr ) {
            if ( ! is_array( $attr ) ) continue;

            $attr_name  = (string) ( $attr['name'] ?? '' );
            $attr_label = (string) ( $attr['label'] ?? '' );

            $matched_name = in_array( $attr_name, $aliases, true )
                || in_array( $attr_label, $aliases, true );
            if ( ! $matched_name ) continue;

            foreach ( (array) ( $attr['values'] ?? [] ) as $v ) {
                if ( self::normalize_string( (string) $v ) === $needle ) {
                    return true;
                }
            }
        }
        return false;
    }

    private static function deduplicate( $products ) {
        $seen_skus = [];
        $seen_names = [];
        $unique = [];

        foreach ( $products as $p ) {
            $sku = trim( (string) ( $p['sku'] ?? '' ) );
            if ( $sku !== '' ) {
                if ( isset( $seen_skus[ $sku ] ) ) continue;
                $seen_skus[ $sku ] = true;
            } else {
                $norm = self::normalize_string( (string) ( $p['name'] ?? '' ) );
                if ( $norm === '' ) continue;
                if ( isset( $seen_names[ $norm ] ) ) continue;
                $seen_names[ $norm ] = true;
            }
            $unique[] = $p;
        }
        return $unique;
    }

    private static function apply_budget_filter( $products, $known ) {
        $budget_max = isset( $known['budget_max'] ) && is_numeric( $known['budget_max'] )
            ? (float) $known['budget_max']
            : 0.0;

        if ( $budget_max <= 0 ) return $products;

        $in_budget = array_values( array_filter( $products, function( $p ) use ( $budget_max ) {
            return (float) ( $p['price_numeric'] ?? 0 ) <= $budget_max;
        } ) );

        // Never silently return products above the customer's stated budget.
        // Returning fewer than three accurate matches is better than misleading them.
        return $in_budget;
    }

    public static function sort_products( $products, $known ) {
        $sort = isset( $known['sort_by'] ) && is_scalar( $known['sort_by'] ) && '' !== (string) $known['sort_by']
            ? (string) $known['sort_by']
            : ( isset( $known['budget_sort'] ) && is_scalar( $known['budget_sort'] )
                ? (string) $known['budget_sort']
                : ( ( ( $known['recency'] ?? '' ) === 'newest' ) ? 'newest' : 'popularity' ) );

        usort( $products, function( $a, $b ) use ( $sort ) {
            switch ( $sort ) {
                case 'price_asc':
                    $cmp = (float) ( $a['price_numeric'] ?? 0 ) <=> (float) ( $b['price_numeric'] ?? 0 );
                    if ( 0 !== $cmp ) return $cmp;
                    return (int) ( $b['total_sales'] ?? 0 ) <=> (int) ( $a['total_sales'] ?? 0 );
                case 'price_desc':
                    $cmp = (float) ( $b['price_numeric'] ?? 0 ) <=> (float) ( $a['price_numeric'] ?? 0 );
                    if ( 0 !== $cmp ) return $cmp;
                    return (int) ( $b['total_sales'] ?? 0 ) <=> (int) ( $a['total_sales'] ?? 0 );
                case 'rating_desc':
                    $ca = (int) ( $a['rating_count'] ?? 0 );
                    $cb = (int) ( $b['rating_count'] ?? 0 );
                    if ( ( $ca > 0 ) !== ( $cb > 0 ) ) return $ca > 0 ? -1 : 1;
                    $ra = (float) ( $a['average_rating'] ?? 0 );
                    $rb = (float) ( $b['average_rating'] ?? 0 );
                    if ( abs( $ra - $rb ) > 0.01 ) return $rb <=> $ra;
                    if ( $ca !== $cb ) return $cb <=> $ca;
                    return (int) ( $b['total_sales'] ?? 0 ) <=> (int) ( $a['total_sales'] ?? 0 );
                case 'newest':
                    $da = (int) ( $a['date_ts'] ?? 0 );
                    $db = (int) ( $b['date_ts'] ?? 0 );
                    if ( $da !== $db ) return $db <=> $da;
                    return (int) ( $b['id'] ?? 0 ) <=> (int) ( $a['id'] ?? 0 );
                case 'relevance':
                    $ra = (int) ( $a['relevance_score'] ?? $a['alternative_score'] ?? 0 );
                    $rb = (int) ( $b['relevance_score'] ?? $b['alternative_score'] ?? 0 );
                    if ( $ra !== $rb ) return $rb <=> $ra;
                    return (int) ( $b['total_sales'] ?? 0 ) <=> (int) ( $a['total_sales'] ?? 0 );
                case 'sales_desc':
                case 'popularity':
                default:
                    $sa = (int) ( $a['total_sales'] ?? 0 );
                    $sb = (int) ( $b['total_sales'] ?? 0 );
                    if ( $sa !== $sb ) return $sb <=> $sa;
                    return (int) ( $b['date_ts'] ?? 0 ) <=> (int) ( $a['date_ts'] ?? 0 );
            }
        } );
        return $products;
    }

    private static function boost_by_focus_keyword( $products, $query ) {
        $q = self::normalize_string( (string) $query );
        if ( $q === '' ) return $products;

        $scored = [];
        foreach ( $products as $index => $p ) {
            $kw = self::normalize_string( (string) ( $p['focus_keyword'] ?? '' ) );
            $position = function_exists( 'mb_strpos' ) ? mb_strpos( $q, $kw, 0, 'UTF-8' ) : strpos( $q, $kw );
            $boost = ( $kw !== '' && $position !== false ) ? 10 : 0;
            $p['_fk_boost'] = $boost;
            $p['_orig_idx'] = $index;
            $scored[] = $p;
        }

        usort( $scored, function( $a, $b ) {
            $ba = (int) ( $a['_fk_boost'] ?? 0 );
            $bb = (int) ( $b['_fk_boost'] ?? 0 );
            if ( $ba !== $bb ) return $bb <=> $ba;
            return (int) ( $a['_orig_idx'] ?? 0 ) <=> (int) ( $b['_orig_idx'] ?? 0 );
        } );

        foreach ( $scored as &$p ) unset( $p['_fk_boost'], $p['_orig_idx'] );
        unset( $p );

        return $scored;
    }

    // -------------------------------------------------------------------------
    // Utilities
    // -------------------------------------------------------------------------

    private static function normalize_string( $value ) {
        $value = (string) $value;
        $value = function_exists( 'mb_strtolower' )
            ? mb_strtolower( $value, 'UTF-8' )
            : strtolower( $value );
        $value = str_replace(
            [ 'أ', 'إ', 'آ', 'ٱ', 'ى', 'ة', 'ـ' ],
            [ 'ا', 'ا', 'ا', 'ا', 'ي', 'ه', '' ],
            $value
        );
        $value = preg_replace( '/[\x{064B}-\x{065F}\x{0670}]/u', '', $value );
        $value = preg_replace( '/\s+/u', ' ', $value );
        return trim( $value );
    }

    private static function blob_contains_term( $blob, $term ) {
        $blob = trim( (string) $blob );
        $term = trim( (string) $term );
        if ( '' === $blob || '' === $term ) {
            return false;
        }
        if ( preg_match( '/^(?:\d+|[a-z]+\d+|\d+[a-z]+)$/i', $term ) ) {
            return 1 === preg_match( '/(?<![\p{L}\p{N}])' . preg_quote( $term, '/' ) . '(?![\p{L}\p{N}])/iu', $blob );
        }
        $parts = preg_split( '/\s+/u', $term, -1, PREG_SPLIT_NO_EMPTY );
        if ( empty( $parts ) ) {
            return false;
        }
        $part_patterns = [];
        foreach ( $parts as $part ) {
            $is_ar     = 1 === preg_match( '/^\p{Arabic}+$/u', $part );
            $len       = self::string_length( $part );
            $starts_al = ( 0 === strpos( $part, 'ال' ) );
            if ( $is_ar && $starts_al && $len >= 5 ) {
                $part_patterns[] = '(?:ال)?' . preg_quote( substr( $part, 4 ), '/' );
            } elseif ( $is_ar && ! $starts_al && $len >= 2 ) {
                $part_patterns[] = '(?:ال)?' . preg_quote( $part, '/' );
            } else {
                $part_patterns[] = preg_quote( $part, '/' );
            }
        }
        // Unicode word boundaries prevent Arabic prefix/substring false positives ("معطر" matching "عطر") while handling punctuation.
        return 1 === preg_match( '/(?<![\p{L}\p{N}])' . implode( '[\s\p{P}\p{S}_]+', $part_patterns ) . '(?![\p{L}\p{N}])/iu', $blob );
    }

    /**
     * Strip conversational filler phrases ("اشتي", "ابحث لي عن", "أريد") and
     * separate ranking soft adjectives ("الأصلي", "الجديد") from core product query terms.
     */
    private static function sanitize_compound_search_query( $query, $type_keywords = [] ) {
        $raw = trim( (string) $query );
        if ( '' === $raw ) {
            return [ 'compound' => '', 'core_phrase' => '', 'core_terms' => [], 'soft_modifiers' => [] ];
        }
        $clean = preg_replace( '/[؟?!.,،؛:"\'()\[\]{}]+/u', ' ', $raw );
        $clean = self::normalize_string( $clean );

        // Remove multi-word conversational openers first.
        $clean = (string) preg_replace(
            '/^(?:و\s*)?(?:ابحث\s+لي\s+عن|ابحث\s+عن|هل\s+يوجد\s+عندكم|هل\s+يتوفر\s+عندكم|متوفر\s+عندكم|ارسل\s+لي|اعطني|لو\s+سمحت)\s+/u',
            '',
            $clean
        );

        $filler_words = [
            'اشتي', 'اريد', 'ابغى', 'ابغي', 'ابي', 'بدي', 'ودي', 'عايز', 'عاوز',
            'ابحث', 'بحث', 'عندكم', 'معاكم', 'لديكم', 'يوجد', 'متوفر', 'تبيعون', 'تبيعو',
            'عن', 'لي', 'لك', 'من', 'في', 'علي', 'مع', 'هل', 'ممكن', 'لو', 'سمحت',
        ];
        $soft_words = [
            'اصلي', 'اصليه', 'الاصلي', 'الاصليه',
            'جديد', 'جديده', 'الجديد', 'الجديده',
            'مميز', 'مميزه', 'فاخر', 'فاخره', 'ممتاز', 'ممتازه',
        ];
        $attribute_browse_words = [
            'رجالي', 'رجاليه', 'نسائي', 'نسائيه', 'اطفال', 'للجنسين',
            'اسود', 'ابيض', 'ازرق', 'احمر', 'اخضر', 'بني', 'رمادي', 'بيج', 'ذهبي', 'وردي',
            'رياضي', 'رسمي', 'كاجول', 'كاجوال', 'طبي', 'فندقي', 'يومي', 'صيفي', 'شتوي',
        ];

        $type_map = [];
        foreach ( (array) $type_keywords as $tk ) {
            $nk = self::normalize_string( (string) $tk );
            if ( '' === $nk ) continue;
            foreach ( preg_split( '/\s+/u', $nk, -1, PREG_SPLIT_NO_EMPTY ) as $part ) {
                $type_map[ $part ] = true;
                $no_al = preg_replace( '/^ال/u', '', $part );
                if ( '' !== $no_al ) $type_map[ $no_al ] = true;
            }
        }

        $tokens      = preg_split( '/\s+/u', trim( $clean ), -1, PREG_SPLIT_NO_EMPTY );
        $compound    = [];
        $core_terms  = [];
        $soft_mods   = [];

        foreach ( (array) $tokens as $tok ) {
            $no_al = preg_replace( '/^ال/u', '', $tok );
            if ( in_array( $tok, $filler_words, true ) ) {
                continue;
            }
            if ( in_array( $tok, $soft_words, true ) || in_array( $no_al, $soft_words, true ) ) {
                $soft_mods[] = $no_al ?: $tok;
                continue;
            }
            $compound[] = $tok;
            if ( isset( $type_map[ $tok ] ) || isset( $type_map[ $no_al ] ) || in_array( $tok, $attribute_browse_words, true ) || in_array( $no_al, $attribute_browse_words, true ) ) {
                continue;
            }
            if ( self::string_length( $tok ) >= 2 || preg_match( '/^\d+$/', $tok ) ) {
                $core_terms[] = $tok;
            }
        }

        return [
            'compound'       => trim( implode( ' ', $compound ) ),
            'core_phrase'    => trim( implode( ' ', $core_terms ) ),
            'core_terms'     => array_values( array_unique( $core_terms ) ),
            'soft_modifiers' => array_values( array_unique( $soft_mods ) ),
        ];
    }

    // Fetch products restricted to a specific type's categories/tags.
    private static function fetch_by_type_tags( $type_slug, $def, $query, $limit ) {
        $args = [
            'post_type'      => 'product',
            'post_status'    => 'publish',
            'posts_per_page' => max( 1, min( 300, (int) $limit ) ),
            'fields'         => 'ids',
            'no_found_rows'  => true,
            'orderby'        => 'date',
            'order'          => 'DESC',
        ];

        $sources = [];
        if ( ! empty( $def['fallback_tags'] ) && is_array( $def['fallback_tags'] ) ) $sources[] = $def['fallback_tags'];
        if ( $type_slug !== '' ) $sources[] = [ $type_slug ];
        if ( ! empty( $def['keywords'] ) && is_array( $def['keywords'] ) ) $sources[] = $def['keywords'];

        $term_ids = [];
        foreach ( $sources as $source ) {
            if ( empty( $term_ids ) ) {
                $term_ids = self::find_matching_term_ids( $source );
            }
        }

        if ( empty( $term_ids ) ) return [];

        $args['tax_query'] = [
            'relation' => 'OR',
            [ 'taxonomy' => 'product_cat', 'field' => 'term_id', 'terms' => $term_ids, 'operator' => 'IN' ],
            [ 'taxonomy' => 'product_tag', 'field' => 'term_id', 'terms' => $term_ids, 'operator' => 'IN' ],
        ];

        $type_words = array_merge( [ (string) $type_slug ], (array) ( $def['keywords'] ?? [] ) );
        $parsed     = self::sanitize_compound_search_query( (string) $query, $type_words );
        $has_specific_terms = ! empty( $parsed['core_terms'] );

        if ( '' !== $parsed['compound'] || '' !== trim( (string) $query ) ) {
            $search_phrases = array_values( array_unique( array_filter( [
                $parsed['compound'],
                $parsed['core_phrase'],
                count( $parsed['core_terms'] ) > 1 ? $parsed['core_terms'][0] : '',
            ] ) ) );

            foreach ( $search_phrases as $phrase ) {
                $search_args = $args;
                $search_args['s'] = $phrase;
                $result = get_posts( $search_args );
                if ( ! empty( $result ) && is_array( $result ) ) {
                    return array_map( 'intval', $result );
                }
            }

            // NEVER drop the search query and dump all category products when user asked for specific product terms (e.g. "فهرنهايت").
            if ( $has_specific_terms ) {
                return [];
            }
        }

        $result = get_posts( $args );
        return is_array( $result ) ? array_map( 'intval', $result ) : [];
    }

    // Find term IDs (product_cat or product_tag) whose name contains any of the given names.
    private static function find_matching_term_ids( $term_names ) {
        $term_ids = [];
        foreach ( (array) $term_names as $term_name ) {
            $term_name = trim( (string) $term_name );
            if ( '' === $term_name ) continue;
            foreach ( [ 'product_cat', 'product_tag' ] as $taxonomy ) {
                $matches = get_terms( [
                    'taxonomy'   => $taxonomy,
                    'name__like' => $term_name,
                    'hide_empty' => false,
                    'fields'     => 'ids',
                ] );
                if ( ! is_wp_error( $matches ) && is_array( $matches ) ) {
                    $term_ids = array_merge( $term_ids, $matches );
                }
            }
        }
        return array_values( array_unique( array_filter( array_map( 'absint', $term_ids ) ) ) );
    }

}