<?php
/**
 * Smart Advisor - QTM Portability (Export / Import / Security Validation)
 *
 * Exports single or all templates to portable schema v2.1.0 JSON and imports
 * them strictly after XSS/injection checks, schema validation, duplicate key
 * verification, and non-destructive version snapshotting.
 *
 * @package SmartAdvisor
 */

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

class SA_QTM_Portability {

    public static function export_payload( $template_id = 0 ) {
        $template_id = absint( $template_id );
        if ( $template_id > 0 ) {
            $tpl  = SA_QTM_Repository::get_template( $template_id );
            $list = $tpl ? [ $tpl ] : [];
        } else {
            $list = SA_QTM_Repository::list_templates();
        }

        $exported = [];
        foreach ( $list as $tpl ) {
            $exported[] = [
                'template_key'   => $tpl['template_key'],
                'name'           => $tpl['name'],
                'description'    => (string) ( $tpl['description'] ?? '' ),
                'schema_version' => (string) ( $tpl['schema_version'] ?? SA_QTM_Repository::SCHEMA_VERSION ),
                'priority'       => (int) ( $tpl['priority'] ?? 100 ),
                'status'         => (string) ( $tpl['status'] ?? 'active' ),
                'template_data'  => $tpl['decoded_data'] ?? [],
            ];
        }

        return [
            'schema_version' => SA_QTM_Repository::SCHEMA_VERSION,
            'exported_at'    => gmdate( 'c' ),
            'count'          => count( $exported ),
            'templates'      => $exported,
        ];
    }

    public static function import_payload( array $payload, $user_id = 0 ) {
        $mode = in_array( (string) ( $payload['mode'] ?? 'merge' ), [ 'merge', 'create_only', 'replace' ], true )
            ? (string) $payload['mode']
            : 'merge';

        // Support either {"templates":[...]} or legacy {"types":{"slug":{...}}} format.
        $items = [];
        if ( isset( $payload['templates'] ) && is_array( $payload['templates'] ) ) {
            $items = $payload['templates'];
        } elseif ( isset( $payload['types'] ) && is_array( $payload['types'] ) ) {
            foreach ( $payload['types'] as $slug => $def ) {
                if ( is_array( $def ) ) {
                    $def['template_key'] = (string) $slug;
                    $items[] = [
                        'template_key'  => (string) $slug,
                        'name'          => str_replace( '_', ' ', (string) $slug ),
                        'status'        => 'active',
                        'template_data' => $def,
                    ];
                }
            }
        }

        if ( empty( $items ) ) {
            return new WP_Error( 'sa_qtm_empty_import', 'لم يتم العثور على قوالب صالحة داخل ملف الاستيراد.', [ 'status' => 400 ] );
        }

        // Security scan against XSS / HTML scripts / PHP tags across all imported values.
        $security_error = self::scan_for_injection( $items );
        if ( null !== $security_error ) {
            return new WP_Error( 'sa_qtm_xss_rejected', $security_error, [ 'status' => 422 ] );
        }

        $created  = 0;
        $updated  = 0;
        $skipped  = 0;
        $warnings = [];
        $errors   = [];

        foreach ( $items as $idx => $item ) {
            if ( ! is_array( $item ) ) {
                $errors[] = "عنصر القالب #{$idx} غير صالح.";
                continue;
            }
            $tkey = SA_QTM_Database::sanitize_template_key( (string) ( $item['template_key'] ?? '' ) );
            if ( '' === $tkey ) {
                $errors[] = "القالب #{$idx} يفتقد template_key.";
                continue;
            }

            $tdata = isset( $item['template_data'] ) && is_array( $item['template_data'] )
                ? $item['template_data']
                : $item;
            $tdata['template_key'] = $tkey;

            $val = SA_QTM_Repository::validate_template_payload( $tdata, false );
            if ( ! $val['valid'] ) {
                $errors[] = "القالب ({$tkey}): " . implode( ' | ', $val['errors'] );
                continue;
            }
            if ( ! empty( $val['warnings'] ) ) {
                foreach ( $val['warnings'] as $w ) {
                    $warnings[] = "({$tkey}) {$w}";
                }
            }

            $existing = SA_QTM_Repository::get_template_by_key( $tkey );
            if ( $existing ) {
                if ( 'create_only' === $mode ) {
                    $skipped++;
                    continue;
                }
                $res = SA_QTM_Repository::update_template_with_lock(
                    (int) $existing['id'],
                    [
                        'name'          => sanitize_text_field( (string) ( $item['name'] ?? $existing['name'] ) ),
                        'description'   => sanitize_text_field( (string) ( $item['description'] ?? ( $existing['description'] ?? '' ) ) ),
                        'status'        => (string) ( $item['status'] ?? $existing['status'] ),
                        'priority'      => (int) ( $item['priority'] ?? $existing['priority'] ),
                        'template_data' => $val['sanitized'],
                    ],
                    (int) $existing['current_version'],
                    $user_id,
                    'import',
                    'استيراد JSON (' . $mode . ')'
                );
                if ( is_wp_error( $res ) ) {
                    $errors[] = "({$tkey}) " . $res->get_error_message();
                } else {
                    $updated++;
                    if ( class_exists( 'SA_QTM_WooCommerce_Reader' ) ) {
                        SA_QTM_WooCommerce_Reader::sync_template_bindings( (int) $existing['id'] );
                    }
                }
            } else {
                $res = SA_QTM_Repository::create_template(
                    [
                        'template_key'  => $tkey,
                        'name'          => sanitize_text_field( (string) ( $item['name'] ?? str_replace( '_', ' ', $tkey ) ) ),
                        'description'   => sanitize_text_field( (string) ( $item['description'] ?? '' ) ),
                        'status'        => (string) ( $item['status'] ?? 'active' ),
                        'priority'      => (int) ( $item['priority'] ?? 100 ),
                        'template_data' => $val['sanitized'],
                    ],
                    $user_id,
                    'import',
                    'استيراد قالب جديد عبر JSON'
                );
                if ( is_wp_error( $res ) ) {
                    $errors[] = "({$tkey}) " . $res->get_error_message();
                } else {
                    $created++;
                    if ( class_exists( 'SA_QTM_WooCommerce_Reader' ) && ! empty( $res['id'] ) ) {
                        SA_QTM_WooCommerce_Reader::sync_template_bindings( (int) $res['id'] );
                    }
                }
            }
        }

        if ( ! empty( $errors ) && 0 === $created && 0 === $updated ) {
            return new WP_Error( 'sa_qtm_import_failed', implode( ' | ', $errors ), [ 'status' => 422, 'errors' => $errors ] );
        }

        return [
            'mode'     => $mode,
            'created'  => $created,
            'updated'  => $updated,
            'skipped'  => $skipped,
            'warnings' => $warnings,
            'errors'   => $errors,
        ];
    }

    private static function scan_for_injection( $node ) {
        if ( is_array( $node ) ) {
            foreach ( $node as $k => $v ) {
                $err = self::scan_for_injection( $k );
                if ( null !== $err ) return $err;
                $err = self::scan_for_injection( $v );
                if ( null !== $err ) return $err;
            }
            return null;
        }
        if ( is_string( $node ) ) {
            $patterns = [
                '/<\s*script\b/i',
                '/<\?(?:php|=)/i',
                '/\bjavascript\s*:/i',
                '/\bon(?:load|error|click|mouseover)\s*=/i',
            ];
            foreach ( $patterns as $pat ) {
                if ( preg_match( $pat, $node ) ) {
                    return 'تم رفض الاستيراد لاحتوائه على شيفرة غير آمنة أو محاولة حقن XSS.';
                }
            }
        }
        return null;
    }
}
