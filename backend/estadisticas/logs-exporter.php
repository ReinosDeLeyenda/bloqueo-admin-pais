<?php
if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

add_action( 'admin_init', function() {
    $is_all = isset( $_POST['bap_export_logs_csv'] );
    $is_asn = isset( $_POST['bap_export_asn_csv'] );

    if ( ! $is_all && ! $is_asn ) {
        return;
    }
    if ( ! current_user_can( 'manage_options' ) ) {
        wp_die( 'No tienes permisos para exportar registros.', 'Acceso denegado', [ 'response' => 403 ] );
    }
    check_admin_referer( 'bap_logs_action' );

    global $wpdb;
    $table       = bap_get_logs_table_name();
    $raw_type    = isset( $_POST['bap_export_filter_type'] ) ? sanitize_key( wp_unslash( $_POST['bap_export_filter_type'] ) ) : 'all';
    $filter_type = in_array( $raw_type, [ 'all', 'admin', 'web' ], true ) ? $raw_type : 'all';

    $where_sql = '';
    if ( 'admin' === $filter_type ) {
        $where_sql = " WHERE block_type = 'admin'";
    } elseif ( 'web' === $filter_type ) {
        $where_sql = " WHERE block_type = 'web'";
    }

    $prefix   = $is_asn ? 'resumen-asn-' : 'ataques-bloqueados-';
    $use_gzip = function_exists( 'gzopen' );
    $filename = $prefix . wp_date( 'Y-m-d-His' ) . ( $use_gzip ? '.csv.gz' : '.csv' );

    if ( function_exists( 'bap_send_download_headers' ) ) {
        bap_send_download_headers( $filename, $use_gzip ? 'application/gzip' : 'text/csv' );
    } else {
        while ( ob_get_level() > 0 ) {
            ob_end_clean();
        }
        nocache_headers();
        header( 'Content-Type: ' . ( $use_gzip ? 'application/gzip' : 'text/csv; charset=utf-8' ) );
        header( 'Content-Disposition: attachment; filename="' . sanitize_file_name( $filename ) . '"' );
    }

    $out = fopen( $use_gzip ? 'compress.zlib://php://output' : 'php://output', 'w' );
    fwrite( $out, "\xEF\xBB\xBF" );

    if ( $is_asn ) {
        fputcsv( $out, [ 'ASN / Proveedor', 'Total Intentos', 'IPs Unicas', 'Paises', 'Ultimo Intento' ], ';', '"', '\\' );

        $rows = $wpdb->get_results(
            "SELECT
                IF(COALESCE(asn, '') = '', 'N/D', asn) AS asn_label,
                COUNT(*) AS total_hits,
                COUNT(DISTINCT ip_address) AS unique_ips,
                GROUP_CONCAT(DISTINCT country_code ORDER BY country_code SEPARATOR ', ') AS countries,
                MAX(created_at) AS last_hit
             FROM `{$table}`{$where_sql}
             GROUP BY asn_label
             ORDER BY total_hits DESC",
            ARRAY_A
        );

        foreach ( (array) $rows as $r ) {
            fputcsv(
                $out,
                [
                    (string) ( $r['asn_label'] ?? 'N/D' ),
                    (string) ( $r['total_hits'] ?? 0 ),
                    (string) ( $r['unique_ips'] ?? 0 ),
                    (string) ( $r['countries'] ?? '' ),
                    (string) ( $r['last_hit'] ?? '' ),
                ],
                ';',
                '"',
                '\\'
            );
        }

        fclose( $out );
        exit;
    }

    fputcsv( $out, [ 'ID', 'Fecha y Hora', 'Direccion IP', 'Pais', 'ASN / Proveedor', 'Tipo', 'Motivo', 'URL Atacada' ], ';', '"', '\\' );

    $batch  = 2000;
    $offset = 0;

    while ( true ) {
        $rows = $wpdb->get_results(
            $wpdb->prepare(
                "SELECT id, created_at, ip_address, country_code, asn, block_type, reason, request_uri
                 FROM `{$table}`{$where_sql}
                 ORDER BY id DESC
                 LIMIT %d OFFSET %d",
                $batch,
                $offset
            ),
            ARRAY_A
        );

        if ( empty( $rows ) ) {
            break;
        }

        foreach ( $rows as $r ) {
            fputcsv(
                $out,
                [
                    (string) ( $r['id'] ?? '' ),
                    (string) ( $r['created_at'] ?? '' ),
                    (string) ( $r['ip_address'] ?? '' ),
                    (string) ( $r['country_code'] ?? '' ),
                    (string) ( $r['asn'] ?? '' ),
                    (string) ( $r['block_type'] ?? '' ),
                    (string) ( $r['reason'] ?? '' ),
                    (string) ( $r['request_uri'] ?? '' ),
                ],
                ';',
                '"',
                '\\'
            );
        }

        flush();
        $offset += $batch;
    }

    fclose( $out );
    exit;
});