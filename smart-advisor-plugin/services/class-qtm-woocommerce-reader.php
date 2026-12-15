<?php
/**
 * Smart Advisor - QTM WooCommerce Auto-Reader, Sync & Availability Verifier
 *
 * Reads live WooCommerce categories, hierarchies, and pa_* attributes (cached
 * via Transients with instant invalidation on catalog updates), validates and
 * syncs template bindings without ever deleting admin questions, prefers leaf
 * categories over broad parent categories, blocks unverified medical claims,
 * and verifies real in-stock product availability before dynamic questions ask.
 *
 * @package SmartAdvisor
 */

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

class SA_QTM_WooCommerce_Reader {

    const TRANSIENT_CATEGORIES = 'sa_qtm_wc_categories_v1';
    const TRANSIENT_ATTRIBUTES = 'sa_qtm_wc_attributes_v1';
    const CACHE_TTL            = 3600;

    private static $mem_categories = null;
    private static $mem_attributes = null;
    private static $hooks_bound    = false;

    public static function init() {
        if ( self::$hooks_bound || ! function_exists( 'add_action' ) ) {
            return;
        }
        self::$hooks_bound = true;

        $hooks = [
            'created_product_cat',
            'edited_product_cat',
            'delete_product_cat',
            'save_post_product',
            'woocommerce_update_product',
            'woocommerce_delete_product',
            'woocommerce_trash_product',
            'woocommerce_attribute_added',
            'woocommerce_attribute_updated',
            'woocommerce_attribute_deleted',
        ];
        foreach ( $hooks as $hook ) {
            add_action( $hook, [ __CLASS__, 'on_catalog_changed' ], 25 );
        }
    }

    public static function on_catalog_changed() {
        self::reset_cache();
    }

    public static function reset_cache() {
        self::$mem_categories = null;
        self::$mem_attributes = null;
        if ( function_exists( 'delete_transient' ) ) {
            delete_transient( self::TRANSIENT_CATEGORIES );
            delete_transient( self::TRANSIENT_ATTRIBUTES );
        }
    }

    /**
     * Returns live WooCommerce product categories with hierarchy (level, path, is_leaf).
     *
     * @return array<int, array>
     */
    public static function get_categories( $force_refresh = false ) {
        if ( ! $force_refresh && is_array( self::$mem_categories ) ) {
            return self::$mem_categories;
        }
        if ( ! $force_refresh && function_exists( 'get_transient' ) ) {
            $cached = get_transient( self::TRANSIENT_CATEGORIES );
            if ( is_array( $cached ) ) {
                self::$mem_categories = $cached;
                return $cached;
            }
        }

        if ( ! function_exists( 'get_terms' ) ) {
            return [];
        }

        $terms = get_terms( [
            'taxonomy'   => 'product_cat',
            'hide_empty' => false,
        ] );
        if ( is_wp_error( $terms ) || ! is_array( $terms ) ) {
            return [];
        }

        $by_id       = [];
        $has_child   = [];
        foreach ( $terms as $t ) {
            if ( ! is_object( $t ) || ! isset( $t->term_id ) ) {
                continue;
            }
            $tid    = (int) $t->term_id;
            $parent = (int) ( $t->parent ?? 0 );
            if ( $parent > 0 ) {
                $has_child[ $parent ] = true;
            }
            $by_id[ $tid ] = [
                'id'          => $tid,
                'name'        => (string) ( $t->name ?? '' ),
                'slug'        => (string) ( $t->slug ?? '' ),
                'parent'      => $parent,
                'count'       => (int) ( $t->count ?? 0 ),
                'description' => wp_strip_all_tags( (string) ( $t->description ?? '' ) ),
                'is_leaf'     => false,
                'level'       => 0,
                'path'        => '',
            ];
        }

        foreach ( $by_id as $tid => &$cat ) {
            $cat['is_leaf'] = empty( $has_child[ $tid ] );
            $chain          = [ $cat['name'] ];
            $cursor         = $cat['parent'];
            $depth          = 0;
            $visited        = [ $tid => true ];
            while ( $cursor > 0 && isset( $by_id[ $cursor ] ) && ! isset( $visited[ $cursor ] ) && $depth < 12 ) {
                $visited[ $cursor ] = true;
                array_unshift( $chain, $by_id[ $cursor ]['name'] );
                $cursor = $by_id[ $cursor ]['parent'];
                $depth++;
            }
            $cat['level'] = $depth;
            $cat['path']  = implode( ' > ', $chain );
        }
        unset( $cat );

        $result = array_values( $by_id );
        usort( $result, function( $a, $b ) {
            return strcmp( $a['path'], $b['path'] );
        } );

        self::$mem_categories = $result;
        if ( function_exists( 'set_transient' ) ) {
            set_transient( self::TRANSIENT_CATEGORIES, $result, self::CACHE_TTL );
        }
        return $result;
    }

    /**
     * Returns WooCommerce attribute taxonomies (pa_*) and their non-empty terms.
     *
     * @return array<int, array>
     */
    public static function get_attributes_with_values( $force_refresh = false ) {
        if ( ! $force_refresh && is_array( self::$mem_attributes ) ) {
            return self::$mem_attributes;
        }
        if ( ! $force_refresh && function_exists( 'get_transient' ) ) {
            $cached = get_transient( self::TRANSIENT_ATTRIBUTES );
            if ( is_array( $cached ) ) {
                self::$mem_attributes = $cached;
                return $cached;
            }
        }

        $attributes = [];
        if ( function_exists( 'wc_get_attribute_taxonomies' ) ) {
            $raw = wc_get_attribute_taxonomies();
            if ( is_array( $raw ) ) {
                foreach ( $raw as $tax ) {
                    if ( ! is_object( $tax ) || empty( $tax->attribute_name ) ) {
                        continue;
                    }
                    $slug     = 'pa_' . sanitize_key( (string) $tax->attribute_name );
                    $label    = (string) ( $tax->attribute_label ?? $tax->attribute_name );
                    $values   = [];
                    if ( function_exists( 'get_terms' ) ) {
                        $terms = get_terms( [
                            'taxonomy'   => $slug,
                            'hide_empty' => false,
                        ] );
                        if ( ! is_wp_error( $terms ) && is_array( $terms ) ) {
                            foreach ( $terms as $term ) {
                                if ( is_object( $term ) && isset( $term->term_id ) ) {
                                    $values[] = [
                                        'id'    => (int) $term->term_id,
                                        'name'  => (string) ( $term->name ?? '' ),
                                        'slug'  => (string) ( $term->slug ?? '' ),
                                        'count' => (int) ( $term->count ?? 0 ),
                                    ];
                                }
                            }
                        }
                    }
                    $attributes[] = [
                        'taxonomy' => $slug,
                        'name'     => (string) $tax->attribute_name,
                        'label'    => $label,
                        'values'   => $values,
                    ];
                }
            }
        }

        self::$mem_attributes = $attributes;
        if ( function_exists( 'set_transient' ) ) {
            set_transient( self::TRANSIENT_ATTRIBUTES, $attributes, self::CACHE_TTL );
        }
        return $attributes;
    }

    /**
     * Leaf-over-parent preference: if both a parent category and one or more of
     * its descendant categories exist in $category_ids, prefer the more specific
     * child/leaf categories to avoid noisy broad parent searches.
     *
     * @param array<int> $category_ids
     * @return array<int>
     */
    public static function prefer_leaf_categories( array $category_ids ) {
        $ids = array_values( array_unique( array_filter( array_map( 'absint', $category_ids ) ) ) );
        if ( count( $ids ) <= 1 ) {
            return $ids;
        }
        $cats  = self::get_categories();
        $by_id = [];
        foreach ( $cats as $c ) {
            $by_id[ (int) $c['id'] ] = $c;
        }
        $id_set  = array_flip( $ids );
        $parents = [];

        foreach ( $ids as $cid ) {
            $cursor  = (int) ( $by_id[ $cid ]['parent'] ?? 0 );
            $visited = [ $cid => true ];
            while ( $cursor > 0 && isset( $by_id[ $cursor ] ) && ! isset( $visited[ $cursor ] ) ) {
                $visited[ $cursor ] = true;
                if ( isset( $id_set[ $cursor ] ) ) {
                    $parents[ $cursor ] = true;
                }
                $cursor = (int) ( $by_id[ $cursor ]['parent'] ?? 0 );
            }
        }

        $filtered = array_values( array_filter( $ids, function( $cid ) use ( $parents ) {
            return ! isset( $parents[ $cid ] );
        } ) );

        return ! empty( $filtered ) ? $filtered : $ids;
    }

    /**
     * Sync a single template's category_ids & question filter_by attributes with
     * live WooCommerce terms. Never deletes or alters admin questions automatically;
     * records valid/missing/changed status in sa_question_template_bindings.
     */
    public static function sync_template_bindings( $template_id ) {
        $tpl = SA_QTM_Repository::get_template( $template_id );
        if ( ! $tpl ) {
            return new WP_Error( 'sa_qtm_not_found', 'القالب غير موجود للمزامنة.', [ 'status' => 404 ] );
        }

        $categories = self::get_categories();
        $cat_by_id  = [];
        foreach ( $categories as $c ) {
            $cat_by_id[ (int) $c['id'] ] = $c;
        }

        $attributes = self::get_attributes_with_values();
        $attr_by_slug = [];
        foreach ( $attributes as $a ) {
            $attr_by_slug[ $a['taxonomy'] ] = $a;
        }

        $existing = SA_QTM_Repository::get_template_bindings( $tpl['id'] );
        $prev_map = [];
        foreach ( $existing as $eb ) {
            $key = $eb['binding_type'] . ':' . $eb['object_id'] . ':' . $eb['object_slug'] . ':' . $eb['question_key'];
            $prev_map[ $key ] = $eb;
        }

        $data         = (array) ( $tpl['decoded_data'] ?? [] );
        $new_bindings = [];
        $summary      = [ 'valid' => 0, 'missing' => 0, 'changed' => 0 ];

        foreach ( (array) ( $data['category_ids'] ?? [] ) as $cid ) {
            $cid = absint( $cid );
            if ( $cid <= 0 ) continue;
            $live = $cat_by_id[ $cid ] ?? null;
            if ( ! $live ) {
                $status = 'missing';
                $slug   = '';
                $meta   = [ 'reason' => 'category_deleted' ];
            } else {
                $status = 'valid';
                $slug   = $live['slug'];
                $meta   = [ 'name' => $live['name'], 'path' => $live['path'], 'count' => $live['count'] ];
                foreach ( $existing as $eb ) {
                    if ( 'category' === $eb['binding_type'] && (int) $eb['object_id'] === $cid ) {
                        $old_name = (string) ( $eb['mapping_data']['name'] ?? '' );
                        $old_slug = (string) ( $eb['object_slug'] ?? '' );
                        if ( ( '' !== $old_name && $old_name !== $live['name'] ) || ( '' !== $old_slug && $old_slug !== $live['slug'] ) ) {
                            $status = 'changed';
                            $meta['previous_name'] = $old_name;
                            $meta['previous_slug'] = $old_slug;
                        }
                        break;
                    }
                }
            }
            $summary[ $status ]++;
            $new_bindings[] = [
                'binding_type' => 'category',
                'object_id'    => $cid,
                'object_slug'  => $slug,
                'question_key' => '',
                'mapping_data' => $meta,
                'sync_status'  => $status,
            ];
        }

        foreach ( (array) ( $data['critical_questions'] ?? [] ) as $q ) {
            $filter_by = sanitize_key( (string) ( $q['filter_by'] ?? '' ) );
            $q_key     = sanitize_key( (string) ( $q['key'] ?? '' ) );
            if ( '' === $filter_by ) continue;

            // Check attribute taxonomy when filter_by references pa_* or matches a registered WC attribute.
            if ( 0 === strpos( $filter_by, 'pa_' ) || isset( $attr_by_slug[ 'pa_' . $filter_by ] ) ) {
                $tax_slug = 0 === strpos( $filter_by, 'pa_' ) ? $filter_by : ( 'pa_' . $filter_by );
                $live_att = $attr_by_slug[ $tax_slug ] ?? null;
                $status   = $live_att ? 'valid' : 'missing';
                $meta     = $live_att
                    ? [ 'label' => $live_att['label'], 'values_count' => count( $live_att['values'] ) ]
                    : [ 'reason' => 'attribute_missing', 'taxonomy' => $tax_slug ];
                $summary[ $status ]++;
                $new_bindings[] = [
                    'binding_type' => 'attribute',
                    'object_id'    => 0,
                    'object_slug'  => $tax_slug,
                    'question_key' => $q_key,
                    'mapping_data' => $meta,
                    'sync_status'  => $status,
                ];
            }
        }

        SA_QTM_Repository::replace_template_bindings( $tpl['id'], $new_bindings );

        return [
            'template_id'  => $tpl['id'],
            'template_key' => $tpl['template_key'],
            'summary'      => $summary,
            'bindings'     => $new_bindings,
        ];
    }

    public static function sync_all_templates() {
        self::reset_cache();
        $templates = SA_QTM_Repository::list_templates();
        $results   = [];
        $totals    = [ 'valid' => 0, 'missing' => 0, 'changed' => 0 ];
        foreach ( $templates as $tpl ) {
            $r = self::sync_template_bindings( $tpl['id'] );
            if ( ! is_wp_error( $r ) ) {
                $results[] = $r;
                $totals['valid']   += (int) ( $r['summary']['valid'] ?? 0 );
                $totals['missing'] += (int) ( $r['summary']['missing'] ?? 0 );
                $totals['changed'] += (int) ( $r['summary']['changed'] ?? 0 );
            }
        }
        return [ 'totals' => $totals, 'templates' => $results ];
    }

    /**
     * Detects unsafe medical/therapeutic claims that must never be invented in questions.
     */
    public static function contains_medical_claim( $text ) {
        $norm = self::normalize_text( $text );
        if ( '' === $norm ) {
            return false;
        }
        $patterns = [
            'يعالج', 'علاج طبي', 'يشفي', 'شفاء', 'وصفه طبيه', 'روشتة', 'دواء', 'أدويه', 'ادويه',
            'تشخيص', 'مضاد حيوي', 'سرطان', 'سكري', 'ضغط الدم', 'التهاب جلدي مزمن',
            'diagnose', 'cure', 'prescription', 'medical treatment', 'clinical cure',
        ];
        foreach ( $patterns as $p ) {
            if ( false !== mb_strpos( $norm, self::normalize_text( $p ), 0, 'UTF-8' ) ) {
                return true;
            }
        }
        return false;
    }

    /**
     * Verifies whether a candidate need/attribute/category/keyword requirement has real
     * matching in-stock WooCommerce products BEFORE asking a dynamic question or approving AI specs.
     *
     * Statuses:
     *  - 'available'           : matching in-stock purchasable products exist
     *  - 'out_of_stock_only'   : matching products exist, all out of stock
     *  - 'no_matching_products': zero matching products or attribute missing in store
     *  - 'insufficient_data'   : catalog lacks verifiable specs/attributes for this requirement
     *  - 'medical_blocked'     : requirement implies unverified medical/therapeutic claim
     */
    public static function verify_requirement_availability( array $requirement, array $context = [] ) {
        $text_to_check = trim(
            (string) ( $requirement['ask'] ?? '' ) . ' ' .
            (string) ( $requirement['intent_key'] ?? '' ) . ' ' .
            implode( ' ', (array) ( $requirement['keywords'] ?? [] ) )
        );
        if ( self::contains_medical_claim( $text_to_check ) ) {
            return [
                'status'           => 'medical_blocked',
                'can_ask'          => false,
                'in_stock_count'   => 0,
                'out_of_stock'     => 0,
                'matched_terms'    => [],
                'reason'           => 'تم منع السؤال لتجنب ادعاءات طبية أو علاجية غير موثقة.',
            ];
        }

        $category_ids = self::prefer_leaf_categories( (array) ( $requirement['category_ids'] ?? $context['category_ids'] ?? [] ) );
        $filter_by    = sanitize_key( (string) ( $requirement['filter_by'] ?? '' ) );
        $option_terms = [];
        foreach ( (array) ( $requirement['options'] ?? [] ) as $opt ) {
            if ( is_array( $opt ) ) {
                $val = trim( (string) ( $opt['label'] ?? $opt['value'] ?? '' ) );
            } else {
                $val = trim( (string) $opt );
            }
            if ( '' !== $val ) {
                $option_terms[] = $val;
            }
        }
        $keywords = array_values( array_unique( array_filter( array_merge(
            (array) ( $requirement['keywords'] ?? [] ),
            (array) ( $requirement['attribute_aliases'] ?? [] ),
            $option_terms
        ) ) ) );

        // 1. Check live attribute taxonomy if filter_by explicitly targets pa_*.
        if ( '' !== $filter_by && 0 === strpos( $filter_by, 'pa_' ) ) {
            $attrs = self::get_attributes_with_values();
            $found = null;
            foreach ( $attrs as $att ) {
                if ( $att['taxonomy'] === $filter_by ) {
                    $found = $att;
                    break;
                }
            }
            if ( ! $found || empty( $found['values'] ) ) {
                return [
                    'status'         => 'no_matching_products',
                    'can_ask'        => false,
                    'in_stock_count' => 0,
                    'out_of_stock'   => 0,
                    'matched_terms'  => [],
                    'reason'         => "السمة ({$filter_by}) غير موجودة أو فارغة في WooCommerce.",
                ];
            }
        }

        // 2. Gather real WooCommerce products scoped to category_ids (or injected catalog for unit tests).
        $products = self::load_candidate_products( $category_ids, (array) ( $context['products'] ?? [] ) );
        if ( empty( $products ) ) {
            return [
                'status'         => empty( $category_ids ) ? 'insufficient_data' : 'no_matching_products',
                'can_ask'        => false,
                'in_stock_count' => 0,
                'out_of_stock'   => 0,
                'matched_terms'  => [],
                'reason'         => empty( $category_ids ) ? 'لا توجد بيانات منتجات كافية للتحقق.' : 'لا توجد منتجات في التصنيف المحدد.',
            ];
        }

        // If no specific feature keywords were given, evaluate overall category stock availability.
        if ( empty( $keywords ) ) {
            $in_stock  = 0;
            $out_stock = 0;
            foreach ( $products as $p ) {
                if ( ! empty( $p['is_in_stock'] ) && (float) ( $p['price_numeric'] ?? 0 ) > 0 ) {
                    $in_stock++;
                } else {
                    $out_stock++;
                }
            }
            $status = $in_stock > 0 ? 'available' : ( $out_stock > 0 ? 'out_of_stock_only' : 'no_matching_products' );
            return [
                'status'         => $status,
                'can_ask'        => $in_stock > 0,
                'in_stock_count' => $in_stock,
                'out_of_stock'   => $out_stock,
                'matched_terms'  => [],
                'reason'         => $in_stock > 0 ? 'تتوفر منتجات متاحة في المخزون.' : 'لا توجد منتجات متوفرة حالياً.',
            ];
        }

        // 3. Verify how many candidate products actually mention/possess the requested options/attributes.
        $matched_in_stock  = 0;
        $matched_out_stock = 0;
        $matched_terms     = [];
        $norm_keywords     = array_map( [ __CLASS__, 'normalize_text' ], $keywords );

        foreach ( $products as $p ) {
            $haystack = self::normalize_text(
                (string) ( $p['name'] ?? '' ) . ' ' .
                (string) ( $p['short_description'] ?? '' ) . ' ' .
                (string) ( $p['description'] ?? '' ) . ' ' .
                implode( ' ', (array) ( $p['attributes_flat'] ?? [] ) )
            );
            $hits = [];
            foreach ( $norm_keywords as $idx => $nk ) {
                if ( '' !== $nk && false !== mb_strpos( $haystack, $nk, 0, 'UTF-8' ) ) {
                    $hits[] = $keywords[ $idx ];
                }
            }
            if ( ! empty( $hits ) ) {
                foreach ( $hits as $h ) {
                    $matched_terms[ $h ] = true;
                }
                if ( ! empty( $p['is_in_stock'] ) && (float) ( $p['price_numeric'] ?? 0 ) > 0 ) {
                    $matched_in_stock++;
                } else {
                    $matched_out_stock++;
                }
            }
        }

        if ( $matched_in_stock > 0 ) {
            return [
                'status'         => 'available',
                'can_ask'        => true,
                'in_stock_count' => $matched_in_stock,
                'out_of_stock'   => $matched_out_stock,
                'matched_terms'  => array_keys( $matched_terms ),
                'reason'         => 'تم التحقق من وجود منتجات متوفرة تطابق المتطلب.',
            ];
        }

        if ( $matched_out_stock > 0 ) {
            return [
                'status'         => 'out_of_stock_only',
                'can_ask'        => false,
                'in_stock_count' => 0,
                'out_of_stock'   => $matched_out_stock,
                'matched_terms'  => array_keys( $matched_terms ),
                'reason'         => 'المنتجات المطابقة لهذا الخيار غير متوفرة حالياً في المخزون.',
            ];
        }

        // Distinguish missing attribute vs insufficient product description data.
        $has_rich_specs = false;
        foreach ( $products as $p ) {
            if ( ! empty( $p['attributes_flat'] ) || mb_strlen( (string) ( $p['description'] ?? '' ), 'UTF-8' ) > 20 ) {
                $has_rich_specs = true;
                break;
            }
        }

        return [
            'status'         => $has_rich_specs ? 'no_matching_products' : 'insufficient_data',
            'can_ask'        => false,
            'in_stock_count' => 0,
            'out_of_stock'   => 0,
            'matched_terms'  => [],
            'reason'         => $has_rich_specs
                ? 'لا توجد منتجات في المتجر تدعم هذه السمة أو المواصفة.'
                : 'بيانات المنتجات لا تحتوي على تفاصيل كافية للتحقق من هذه السمة.',
        ];
    }

    private static function load_candidate_products( array $category_ids, array $injected_products ) {
        if ( ! empty( $injected_products ) ) {
            return $injected_products;
        }
        if ( ! function_exists( 'wc_get_product' ) || ! function_exists( 'get_posts' ) ) {
            return [];
        }
        $args = [
            'post_type'      => 'product',
            'post_status'    => 'publish',
            'posts_per_page' => 60,
            'fields'         => 'ids',
            'no_found_rows'  => true,
        ];
        if ( ! empty( $category_ids ) ) {
            $args['tax_query'] = [
                [
                    'taxonomy'         => 'product_cat',
                    'field'            => 'term_id',
                    'terms'            => $category_ids,
                    'include_children' => true,
                    'operator'         => 'IN',
                ],
            ];
        }
        $ids = get_posts( $args );
        if ( ! is_array( $ids ) || empty( $ids ) ) {
            return [];
        }
        $out = [];
        foreach ( $ids as $id ) {
            $wc = wc_get_product( $id );
            if ( ! $wc ) continue;
            $attrs = [];
            if ( method_exists( $wc, 'get_attributes' ) ) {
                foreach ( (array) $wc->get_attributes() as $a ) {
                    if ( is_object( $a ) && method_exists( $a, 'get_options' ) ) {
                        $attrs[] = implode( ' ', (array) $a->get_options() );
                    } elseif ( is_string( $a ) ) {
                        $attrs[] = $a;
                    }
                }
            }
            $out[] = [
                'id'                => (int) $wc->get_id(),
                'name'              => (string) $wc->get_name(),
                'short_description' => method_exists( $wc, 'get_short_description' ) ? (string) $wc->get_short_description() : '',
                'description'       => method_exists( $wc, 'get_description' ) ? (string) $wc->get_description() : '',
                'is_in_stock'       => method_exists( $wc, 'is_in_stock' ) ? (bool) $wc->is_in_stock() : true,
                'price_numeric'     => method_exists( $wc, 'get_price' ) ? (float) $wc->get_price() : 0.0,
                'attributes_flat'   => $attrs,
            ];
        }
        return $out;
    }

    private static function normalize_text( $text ) {
        if ( class_exists( 'SA_Taxonomy_Tree_Resolver' ) && method_exists( 'SA_Taxonomy_Tree_Resolver', 'normalize_ar' ) ) {
            return SA_Taxonomy_Tree_Resolver::normalize_ar( $text );
        }
        $text = function_exists( 'mb_strtolower' ) ? mb_strtolower( (string) $text, 'UTF-8' ) : strtolower( (string) $text );
        return trim( (string) preg_replace( '/\s+/u', ' ', $text ) );
    }
}
