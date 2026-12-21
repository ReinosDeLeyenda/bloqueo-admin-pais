<?php
if ( ! defined( 'ABSPATH' ) ) {
    exit;
}
require_once plugin_dir_path( __FILE__ ) . 'normal-visits-analytics.php';

function bap_get_visits_table_name() {
    global $wpdb;
    return $wpdb->prefix . 'bap_normal_visits';
}

function bap_maybe_create_visits_table() {
    if ( '1.1' === get_option( 'bap_visits_table_ver' ) ) {
        return;
    }
    global $wpdb;
    $table   = bap_get_visits_table_name();
    $charset = $wpdb->get_charset_collate();
    require_once ABSPATH . 'wp-admin/includes/upgrade.php';
    $sql = "CREATE TABLE IF NOT EXISTS `{$table}` (
        id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
        created_at DATETIME NOT NULL,
        ip_address VARCHAR(45) NOT NULL,
        country_code VARCHAR(10) NOT NULL DEFAULT '',
        asn VARCHAR(191) NOT NULL DEFAULT '',
        request_uri TEXT NOT NULL,
        referer TEXT NOT NULL,
        user_agent TEXT NOT NULL,
        PRIMARY KEY (id),
        KEY idx_created_at (created_at),
        KEY idx_ip (ip_address)
    ) {$charset};";
    dbDelta( $sql );
    update_option( 'bap_visits_table_ver', '1.1', false );
}

add_action( 'admin_init', function() {
    if ( ! isset( $_POST['bap_export_visits_csv'] ) ) {
        return;
    }
    if ( ! current_user_can( 'manage_options' ) ) {
        wp_die( 'Acceso denegado', 403 );
    }
    check_admin_referer( 'bap_visits_action' );

    global $wpdb;
    $table       = bap_get_visits_table_name();
    $export_mode = sanitize_key( wp_unslash( $_POST['bap_export_visits_csv'] ?? 'isp' ) );
    $is_dc_mode  = ( 'dc' === $export_mode );
    $dc_where    = $is_dc_mode ? ' AND is_dc = 1' : ' AND is_dc = 0';
    $file_prefix = $is_dc_mode ? 'bots-cloud-' : 'visitas-normales-';
    $use_gzip    = function_exists( 'deflate_init' ) && function_exists( 'deflate_add' );
    $filename    = $file_prefix . wp_date( 'Y-m-d-His' ) . ( $use_gzip ? '.csv.gz' : '.csv' );

    @set_time_limit( 0 );
    @ini_set( 'zlib.output_compression', '0' );
    while ( ob_get_level() > 0 ) {
        ob_end_clean();
    }
    nocache_headers();
    header( 'Content-Type: ' . ( $use_gzip ? 'application/gzip' : 'text/csv; charset=utf-8' ) );
    header( 'Content-Disposition: attachment; filename="' . sanitize_file_name( $filename ) . '"' );
    header( 'Content-Encoding: identity' );
    header( 'X-Accel-Buffering: no' );

    $ctx  = null;
    $crc  = hash_init( 'crc32b' );
    $size = 0;
    if ( $use_gzip ) {
        echo "\x1f\x8b\x08\x00\x00\x00\x00\x00\x00\x03";
        $ctx = deflate_init( ZLIB_ENCODING_RAW, [ 'level' => 6 ] );
    }

    $write_chunk = function( $str ) use ( $use_gzip, $ctx, $crc, &$size ) {
        if ( '' === $str ) { return; }
        if ( $use_gzip ) {
            hash_update( $crc, $str );
            $size += strlen( $str );
            echo deflate_add( $ctx, $str, ZLIB_SYNC_FLUSH );
        } else {
            echo $str;
        }
    };

    $to_csv_line = static function( array $fields ) {
        $escaped = [];
        foreach ( $fields as $f ) {
            $v = str_replace( [ "\r\n", "\r", "\n" ], ' ', (string) $f );
            $escaped[] = '"' . str_replace( '"', '""', $v ) . '"';
        }
        return implode( ';', $escaped ) . "\r\n";
    };

    $write_chunk( "\xEF\xBB\xBF" . $to_csv_line( [ 'ID', 'Fecha y Hora', 'Direccion IP', 'Pais', 'ASN / Proveedor', 'Pagina Visitada', 'Referer', 'User-Agent' ] ) );
    flush();

    $batch   = 5000;
    $last_id = PHP_INT_MAX;
    while ( true ) {
        $rows = $wpdb->get_results(
            $wpdb->prepare(
                "SELECT id, created_at, ip_address, country_code, asn, request_uri, referer, user_agent
                 FROM `{$table}` WHERE id < %d{$dc_where} ORDER BY id DESC LIMIT %d",
                $last_id,
                $batch
            ),
            ARRAY_A
        );
        if ( empty( $rows ) ) {
            break;
        }
        $buf = '';
        foreach ( $rows as $r ) {
            $last_id = (int) $r['id'];
            $buf    .= $to_csv_line( [
                (string) $last_id,
                (string) ( $r['created_at'] ?? '' ),
                (string) ( $r['ip_address'] ?? '' ),
                (string) ( $r['country_code'] ?? '' ),
                (string) ( $r['asn'] ?? '' ),
                (string) ( $r['request_uri'] ?? '' ),
                (string) ( $r['referer'] ?? '' ),
                (string) ( $r['user_agent'] ?? '' ),
            ] );
        }
        $write_chunk( $buf );
        unset( $buf );
        flush();
    }

    if ( $use_gzip ) {
        echo deflate_add( $ctx, '', ZLIB_FINISH );
        $crc_bin = strrev( hash_final( $crc, true ) );
        echo $crc_bin . pack( 'V', $size & 0xFFFFFFFF );
    }
    exit;
} );
add_action( 'template_redirect', function() {
    if ( '1' !== (string) get_option( 'bap_track_normal_visits', '1' ) ) {
        return;
    }
    if ( is_admin() || is_user_logged_in() || wp_doing_ajax() || wp_doing_cron() || is_404() ) {
        return;
    }
    if ( ( defined( 'REST_REQUEST' ) && REST_REQUEST ) || ( defined( 'XMLRPC_REQUEST' ) && XMLRPC_REQUEST ) ) {
        return;
    }
    if ( 'GET' !== ( $_SERVER['REQUEST_METHOD'] ?? 'GET' ) ) {
        return;
    }

    $uri  = isset( $_SERVER['REQUEST_URI'] ) ? esc_url_raw( wp_unslash( $_SERVER['REQUEST_URI'] ) ) : '/';
    $path = (string) wp_parse_url( $uri, PHP_URL_PATH );
    if ( preg_match( '/\.(?:css|js|map|png|jpg|jpeg|gif|webp|svg|ico|woff2?|ttf|eot|xml|txt)$/i', $path ) ) {
        return;
    }

    $ip = function_exists( 'bap_get_user_ip' ) ? bap_get_user_ip() : '';
    if ( '' === $ip || ( function_exists( 'bap_is_server_ip' ) && bap_is_server_ip( $ip ) ) ) {
        return;
    }
    if ( '1' === (string) get_option( 'bap_visits_exclude_seo', '1' ) && function_exists( 'bap_is_verified_seo_bot' ) && bap_is_verified_seo_bot( $ip ) ) {
        return;
    }

    bap_maybe_create_visits_table();

    global $wpdb;
    $country = function_exists( 'bap_get_country_by_ip' ) ? bap_get_country_by_ip( $ip ) : 'DESCONOCIDO';
    $asn     = function_exists( 'bap_get_asn_by_ip' ) ? bap_get_asn_by_ip( $ip ) : '';
    $ua      = function_exists( 'bap_get_sanitized_user_agent' ) ? bap_get_sanitized_user_agent() : '';
    $ref     = isset( $_SERVER['HTTP_REFERER'] ) ? mb_substr( esc_url_raw( wp_unslash( $_SERVER['HTTP_REFERER'] ) ), 0, 500 ) : '';

    $wpdb->insert(
        bap_get_visits_table_name(),
        [
            'ip_address'   => $ip,
            'country_code' => $country,
            'asn'          => $asn,
            'is_dc'        => ( function_exists( 'bap_is_ip_datacenter_or_cloud' ) && bap_is_ip_datacenter_or_cloud( $ip, $asn, $ua ) ) ? 1 : 0,
            'request_uri'  => $uri ?: '/',
            'referer'      => $ref,
            'user_agent'   => $ua,
            'created_at'   => current_time( 'mysql' ),
        ],
        [ '%s', '%s', '%s', '%d', '%s', '%s', '%s', '%s' ]
    );
}, 20 );

add_action( 'bap_daily_logs_cleanup', function() {
    $days = (int) get_option( 'bap_logs_retention_days', 30 );
    if ( $days <= 0 ) {
        return;
    }
    global $wpdb;
    $table  = bap_get_visits_table_name();
    $cutoff = gmdate( 'Y-m-d H:i:s', time() - ( $days * DAY_IN_SECONDS ) );
    $wpdb->query( $wpdb->prepare( "DELETE FROM `{$table}` WHERE created_at < %s", $cutoff ) );
} );
function bap_render_normal_visits_subtab( $default_net = 'isp' ) {
    global $wpdb;
    bap_maybe_create_visits_table();
    $table  = bap_get_visits_table_name();
    $notice = '';

    if ( isset( $_POST['bap_toggle_visits_tracking'] ) && current_user_can( 'manage_options' ) && check_admin_referer( 'bap_visits_action' ) ) {
        update_option( 'bap_track_normal_visits', ! empty( $_POST['bap_track_normal_visits'] ) ? '1' : '0' );
        update_option( 'bap_visits_exclude_seo', ! empty( $_POST['bap_visits_exclude_seo'] ) ? '1' : '0' );
        $notice = '<div class="notice notice-success is-dismissible"><p>Configuracion de visitas normales guardada.</p></div>';
    }

    if ( isset( $_POST['bap_clear_normal_visits'] ) && current_user_can( 'manage_options' ) && check_admin_referer( 'bap_visits_action' ) ) {
        $wpdb->query( "TRUNCATE TABLE `{$table}`" );
        delete_option( 'bap_visits_import_state' );
        $notice = '<div class="notice notice-success is-dismissible"><p>Historial de visitas normales vaciado.</p></div>';
    }

    $tracking_on = ( '1' === (string) get_option( 'bap_track_normal_visits', '1' ) );
    $excl_seo_on = ( '1' === (string) get_option( 'bap_visits_exclude_seo', '1' ) );
    $hide_seo_q  = isset( $_GET['v_no_seo'] ) ? ( '1' === $_GET['v_no_seo'] ) : $excl_seo_on;
    $filter_q    = isset( $_GET['v_q'] ) ? trim( sanitize_text_field( wp_unslash( $_GET['v_q'] ) ) ) : '';
    $range_days_map = [
        '7d'  => 7,
        '14d' => 14,
        '30d' => 30,
        '3m'  => 90,
        '6m'  => 180,
        '1y'  => 365,
        '2y'  => 730,
        '3y'  => 1095,
        '5y'  => 1825,
    ];
    $valid_ranges = array_merge( [ 'today', 'all' ], array_keys( $range_days_map ) );
    $range        = isset( $_GET['v_range'] ) ? sanitize_key( wp_unslash( $_GET['v_range'] ) ) : '30d';
    if ( ! in_array( $range, $valid_ranges, true ) ) {
        $range = '30d';
    }

    $date_where = '';
    if ( 'today' === $range ) {
        $date_where = $wpdb->prepare( ' AND created_at >= %s', current_time( 'Y-m-d' ) . ' 00:00:00' );
    } elseif ( isset( $range_days_map[ $range ] ) ) {
        $date_where = $wpdb->prepare( ' AND created_at >= %s', gmdate( 'Y-m-d H:i:s', time() - ( $range_days_map[ $range ] * DAY_IN_SECONDS ) ) );
    }

    $net_filter = isset( $_GET['v_net'] ) ? sanitize_key( wp_unslash( $_GET['v_net'] ) ) : $default_net;
    if ( ! in_array( $net_filter, [ 'all', 'isp', 'dc' ], true ) ) {
        $net_filter = $default_net;
    }
    $net_where = ( 'isp' === $net_filter )
        ? ' AND is_dc = 0'
        : ( ( 'dc' === $net_filter ) ? ' AND is_dc = 1' : '' );

    $seo_where   = $hide_seo_q ? " AND user_agent NOT REGEXP 'Googlebot|Bingbot|DuckDuckBot|Applebot|Baiduspider|YandexBot'" : '';
    $extra_where = $date_where . $seo_where . $net_where;

    $since_24h    = gmdate( 'Y-m-d H:i:s', time() - DAY_IN_SECONDS );
    $vis_24h      = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM `{$table}` WHERE created_at >= %s{$seo_where}{$net_where}", $since_24h ) );
    $any_rows_cnt = (int) $wpdb->get_var( "SELECT id FROM `{$table}` LIMIT 1" ) > 0 ? 1 : 0;

    $agg_cache_key = 'bap_vis_agg_' . md5( $extra_where );
    $agg_cached    = ( 'all' === $range ) ? get_transient( $agg_cache_key ) : false;

    if ( is_array( $agg_cached ) ) {
        $total_vis     = (int) $agg_cached['total_vis'];
        $unique_vis    = (int) $agg_cached['unique_vis'];
        $country_stats = $agg_cached['country_stats'];
        $top_asns      = $agg_cached['top_asns'];
        $top_uris      = $agg_cached['top_uris'];
    } else {
        $total_vis     = (int) $wpdb->get_var( "SELECT COUNT(*) FROM `{$table}` WHERE 1=1{$extra_where}" );
        $unique_vis    = (int) $wpdb->get_var( "SELECT COUNT(DISTINCT ip_address) FROM `{$table}` WHERE 1=1{$extra_where}" );
        $country_stats = function_exists( 'bap_get_visits_country_breakdown' ) ? bap_get_visits_country_breakdown( $table, $extra_where ) : [];
        $top_asns      = $wpdb->get_results( "SELECT asn, COUNT(*) AS total FROM `{$table}` WHERE asn != ''{$extra_where} GROUP BY asn ORDER BY total DESC LIMIT 5" );
        $top_uris      = $wpdb->get_results( "SELECT request_uri, COUNT(*) AS total FROM `{$table}` WHERE request_uri != ''{$extra_where} GROUP BY request_uri ORDER BY total DESC LIMIT 5" );
        if ( 'all' === $range ) {
            set_transient( $agg_cache_key, compact( 'total_vis', 'unique_vis', 'country_stats', 'top_asns', 'top_uris' ), 5 * MINUTE_IN_SECONDS );
        }
    }

    $where  = [ '1=1' ];
    $params = [];
    if ( '' !== $date_where ) {
        $where[] = preg_replace( '/^\s*AND\s+/i', '', $date_where );
    }
    if ( '' !== $net_where ) {
        $where[] = preg_replace( '/^\s*AND\s+/i', '', $net_where );
    }
    if ( $hide_seo_q ) {
        $where[] = "user_agent NOT REGEXP 'Googlebot|Bingbot|DuckDuckBot|Applebot|Baiduspider|YandexBot'";
    }
    if ( '' !== $filter_q ) {
        $like     = '%' . $wpdb->esc_like( $filter_q ) . '%';
        $where[]  = '(ip_address LIKE %s OR country_code LIKE %s OR asn LIKE %s OR request_uri LIKE %s OR referer LIKE %s OR user_agent LIKE %s)';
        array_push( $params, $like, $like, $like, $like, $like, $like );
    }

    $where_sql       = 'WHERE ' . implode( ' AND ', $where );
    $analytics_data  = bap_build_visits_analytics_breakdown( $table, $where_sql, $params );
    $session_metrics = bap_calculate_visits_session_metrics( $table, $where_sql, $params );
    $sql             = "SELECT * FROM `{$table}` {$where_sql} ORDER BY id DESC LIMIT 100";
    $rows            = ! empty( $params ) ? $wpdb->get_results( $wpdb->prepare( $sql, $params ) ) : $wpdb->get_results( $sql );

    require plugin_dir_path( __FILE__ ) . 'normal-visits-view.php';
}

add_action( 'wp_ajax_bap_reclassify_visits_step', function() {
    if ( ! current_user_can( 'manage_options' ) || ! check_ajax_referer( 'bap_visits_action', 'nonce', false ) ) {
        wp_send_json_error( 'No autorizado.' );
    }
    global $wpdb;
    $table   = bap_get_visits_table_name();
    $last_id = max( 0, (int) ( $_POST['last_id'] ?? 0 ) );
    $total   = (int) $wpdb->get_var( "SELECT COUNT(*) FROM `{$table}`" );
    $rows    = $wpdb->get_results( $wpdb->prepare( "SELECT id, ip_address, asn, user_agent, is_dc FROM `{$table}` WHERE id > %d ORDER BY id ASC LIMIT 2500", $last_id ), ARRAY_A );

    if ( empty( $rows ) ) {
        wp_send_json_success( [ 'done' => true, 'last_id' => $last_id, 'processed' => 0, 'total' => $total ] );
    }

    $dc_ids = []; $isp_ids = []; $max_id = $last_id;
    foreach ( $rows as $r ) {
        $id     = (int) $r['id'];
        $max_id = max( $max_id, $id );
        $is_dc  = bap_is_ip_datacenter_or_cloud( (string) $r['ip_address'], (string) $r['asn'], (string) ( $r['user_agent'] ?? '' ) ) ? 1 : 0;
        if ( $is_dc !== (int) $r['is_dc'] ) {
            if ( 1 === $is_dc ) { $dc_ids[] = $id; } else { $isp_ids[] = $id; }
        }
    }
    if ( ! empty( $dc_ids ) ) { $wpdb->query( "UPDATE `{$table}` SET is_dc = 1 WHERE id IN (" . implode( ',', $dc_ids ) . ')' ); }
    if ( ! empty( $isp_ids ) ) { $wpdb->query( "UPDATE `{$table}` SET is_dc = 0 WHERE id IN (" . implode( ',', $isp_ids ) . ')' ); }

    wp_send_json_success( [ 'done' => ( count( $rows ) < 2500 ), 'last_id' => $max_id, 'processed' => count( $rows ), 'total' => $total ] );
} );
