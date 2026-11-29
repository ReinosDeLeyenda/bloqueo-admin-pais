<?php
if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

function bap_find_newstatpress_table() {
    global $wpdb;
    $cand  = $wpdb->prefix . 'statpress';
    $found = $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $cand ) );
    if ( is_string( $found ) && '' !== $found ) {
        return $found;
    }
    $tables = $wpdb->get_col( "SHOW TABLES LIKE '%statpress%'" );
    return ! empty( $tables ) ? (string) reset( $tables ) : '';
}

function bap_find_iawp_views_table() {
    global $wpdb;
    $cand  = $wpdb->prefix . 'independent_analytics_views';
    $found = $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $cand ) );
    return ( is_string( $found ) && '' !== $found ) ? $found : '';
}

function bap_get_visits_import_state( $source = '' ) {
    $st = get_option( 'bap_visits_import_state', [] );
    if ( ! is_array( $st ) || empty( $st['source'] ) ) {
        return null;
    }
    if ( '' !== $source && $st['source'] !== $source ) {
        return null;
    }
    return $st;
}

function bap_save_visits_import_state( $source, $offset, $last_id, $imported, $total ) {
    update_option( 'bap_visits_import_state', [
        'source'     => (string) $source,
        'offset'     => (int) $offset,
        'last_id'    => (int) $last_id,
        'imported'   => (int) $imported,
        'total'      => (int) $total,
        'updated_at' => current_time( 'mysql' ),
    ], false );
}

function bap_clear_visits_import_state() {
    delete_option( 'bap_visits_import_state' );
}

function bap_import_newstatpress_batch( $offset = 0, $limit = 2500, $last_id = 0, $prev_imported = 0, $known_total = 0 ) {
    global $wpdb;
    bap_maybe_create_visits_table();

    $src = bap_find_newstatpress_table();
    if ( '' === $src ) {
        return new WP_Error( 'no_nsp', 'No se encontro la tabla de NewStatPress en MySQL.' );
    }

    $cols   = $wpdb->get_col( "DESCRIBE `{$src}`", 0 );
    $has_id = is_array( $cols ) && in_array( 'id', $cols, true );

    $total = $known_total > 0
        ? (int) $known_total
        : (int) $wpdb->get_var( "SELECT COUNT(*) FROM `{$src}` WHERE (spider IS NULL OR spider = '')" );

    if ( $has_id ) {
        $rows = $wpdb->get_results(
            $wpdb->prepare(
                "SELECT id, date, time, ip, urlrequested, agent, referrer
                 FROM `{$src}`
                 WHERE id > %d AND (spider IS NULL OR spider = '')
                 ORDER BY id ASC
                 LIMIT %d",
                $last_id,
                $limit
            ),
            ARRAY_A
        );
    } else {
        $rows = $wpdb->get_results(
            $wpdb->prepare(
                "SELECT date, time, ip, urlrequested, agent, referrer
                 FROM `{$src}`
                 WHERE (spider IS NULL OR spider = '')
                 LIMIT %d OFFSET %d",
                $limit,
                $offset
            ),
            ARRAY_A
        );
    }

    if ( empty( $rows ) ) {
        bap_clear_visits_import_state();
        return [
            'done'        => true,
            'imported'    => 0,
            'total_imp'   => (int) $prev_imported,
            'next_offset' => $offset,
            'last_id'     => $last_id,
            'total'       => max( $total, $offset ),
        ];
    }

    $dst       = bap_get_visits_table_name();
    $imported  = 0;
    $asn_cache = [];
    $cc_cache  = [];
    $dc_cache  = [];
    $values    = [];
    $params    = [];
    $max_id    = $last_id;

    foreach ( $rows as $r ) {
        if ( $has_id && isset( $r['id'] ) ) {
            $max_id = max( $max_id, (int) $r['id'] );
        }
        $ip = trim( (string) ( $r['ip'] ?? '' ) );
        if ( ! filter_var( $ip, FILTER_VALIDATE_IP ) ) {
            continue;
        }
        if ( ! isset( $cc_cache[ $ip ] ) ) {
            $cc_cache[ $ip ] = function_exists( 'bap_get_country_by_ip' ) ? bap_get_country_by_ip( $ip ) : 'DESCONOCIDO';
        }
        if ( ! isset( $asn_cache[ $ip ] ) ) {
            $asn_cache[ $ip ] = function_exists( 'bap_get_asn_by_ip' ) ? bap_get_asn_by_ip( $ip ) : '';
        }
        if ( ! isset( $dc_cache[ $ip ] ) ) {
            $dc_cache[ $ip ] = ( function_exists( 'bap_is_ip_datacenter_or_cloud' ) && bap_is_ip_datacenter_or_cloud( $ip, $asn_cache[ $ip ] ) ) ? 1 : 0;
        }

        $d_raw = preg_replace( '/[^0-9]/', '', (string) ( $r['date'] ?? '' ) );
        $t_raw = trim( (string) ( $r['time'] ?? '00:00:00' ) );
        $dt    = ( 8 === strlen( $d_raw ) )
            ? substr( $d_raw, 0, 4 ) . '-' . substr( $d_raw, 4, 2 ) . '-' . substr( $d_raw, 6, 2 ) . ' ' . ( '' !== $t_raw ? $t_raw : '00:00:00' )
            : current_time( 'mysql' );

        $uri = trim( (string) ( $r['urlrequested'] ?? '' ) );
        $uri = '' !== $uri ? '/' . ltrim( $uri, '/' ) : '/';
        $ref = mb_substr( esc_url_raw( (string) ( $r['referrer'] ?? '' ) ), 0, 500 );
        $ua  = mb_substr( sanitize_text_field( (string) ( $r['agent'] ?? '' ) ), 0, 500 );

        $values[] = '(%s, %s, %s, %d, %s, %s, %s, %s)';
        array_push( $params, $ip, $cc_cache[ $ip ], $asn_cache[ $ip ], $dc_cache[ $ip ], $uri, $ref, $ua, $dt );
        $imported++;
    }

    if ( ! empty( $values ) ) {
        foreach ( array_chunk( $values, 1000 ) as $c_idx => $v_chunk ) {
            $p_chunk = array_slice( $params, $c_idx * 8000, count( $v_chunk ) * 8 );
            $sql     = "INSERT INTO `{$dst}` (ip_address, country_code, asn, is_dc, request_uri, referer, user_agent, created_at) VALUES " . implode( ', ', $v_chunk );
            $wpdb->query( $wpdb->prepare( $sql, $p_chunk ) );
        }
        $wpdb->queries = [];
    }

    $next      = $offset + count( $rows );
    $total_imp = (int) $prev_imported + $imported;
    $done      = ( count( $rows ) < $limit || ( ! $has_id && $next >= $total ) );

    if ( $done ) {
        bap_clear_visits_import_state();
    } else {
        bap_save_visits_import_state( 'newstatpress', $next, $max_id, $total_imp, max( $total, $next ) );
    }

    return [
        'done'        => $done,
        'imported'    => $imported,
        'total_imp'   => $total_imp,
        'next_offset' => $next,
        'last_id'     => $max_id,
        'total'       => max( $total, $next ),
    ];
}

function bap_import_iawp_batch( $offset = 0, $limit = 2500, $prev_imported = 0, $known_total = 0 ) {
    global $wpdb;
    bap_maybe_create_visits_table();

    $v_tbl = bap_find_iawp_views_table();
    if ( '' === $v_tbl ) {
        return new WP_Error( 'no_iawp', 'No se encontraron las tablas de Independent Analytics en MySQL.' );
    }

    $total  = $known_total > 0 ? (int) $known_total : (int) $wpdb->get_var( "SELECT COUNT(*) FROM `{$v_tbl}`" );
    $p      = $wpdb->prefix . 'independent_analytics_';
    $s_tbl  = $p . 'sessions';
    $r_tbl  = $p . 'resources';
    $rf_tbl = $p . 'referrers';
    $c_tbl  = $p . 'countries';
    $b_tbl  = $p . 'browsers';
    $os_tbl = $p . 'operating_systems';
    $dt_tbl = $p . 'device_types';

    $has_s  = ( $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $s_tbl ) ) === $s_tbl );
    $has_r  = ( $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $r_tbl ) ) === $r_tbl );
    $has_rf = ( $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $rf_tbl ) ) === $rf_tbl );
    $has_c  = ( $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $c_tbl ) ) === $c_tbl );
    $has_b  = ( $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $b_tbl ) ) === $b_tbl );
    $has_os = ( $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $os_tbl ) ) === $os_tbl );
    $has_dt = ( $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $dt_tbl ) ) === $dt_tbl );

    $v_cols = $wpdb->get_col( "DESCRIBE `{$v_tbl}`", 0 );
    $s_cols = $has_s ? $wpdb->get_col( "DESCRIBE `{$s_tbl}`", 0 ) : [];
    $r_cols = $has_r ? $wpdb->get_col( "DESCRIBE `{$r_tbl}`", 0 ) : [];

    $date_col = in_array( 'viewed_at', $v_cols, true ) ? 'v.viewed_at' : ( in_array( 'created_at', $v_cols, true ) ? 'v.created_at' : 'NOW()' );
    $url_col  = in_array( 'cached_url', $r_cols, true ) ? 'r.cached_url' : ( in_array( 'url', $r_cols, true ) ? 'r.url' : "''" );
    $cc_col   = ( $has_c && in_array( 'country_id', $s_cols, true ) ) ? 'c.country_code' : "''";
    $ref_col  = ( $has_rf && in_array( 'referrer_id', $s_cols, true ) ) ? 'rf.domain' : "''";
    $br_col   = ( $has_b && in_array( 'browser_id', $s_cols, true ) ) ? 'b.name' : "''";
    $os_col   = ( $has_os && in_array( 'operating_system_id', $s_cols, true ) ) ? 'os.name' : "''";
    $dv_col   = ( $has_dt && in_array( 'device_type_id', $s_cols, true ) ) ? 'dt.name' : "''";

    $joins = '';
    if ( $has_s && in_array( 'session_id', $v_cols, true ) ) {
        $joins .= " LEFT JOIN `{$s_tbl}` s ON s.session_id = v.session_id";
        if ( $has_rf && in_array( 'referrer_id', $s_cols, true ) ) { $joins .= " LEFT JOIN `{$rf_tbl}` rf ON rf.referrer_id = s.referrer_id"; }
        if ( $has_c && in_array( 'country_id', $s_cols, true ) ) { $joins .= " LEFT JOIN `{$c_tbl}` c ON c.country_id = s.country_id"; }
        if ( $has_b && in_array( 'browser_id', $s_cols, true ) ) { $joins .= " LEFT JOIN `{$b_tbl}` b ON b.browser_id = s.browser_id"; }
        if ( $has_os && in_array( 'operating_system_id', $s_cols, true ) ) { $joins .= " LEFT JOIN `{$os_tbl}` os ON os.operating_system_id = s.operating_system_id"; }
        if ( $has_dt && in_array( 'device_type_id', $s_cols, true ) ) { $joins .= " LEFT JOIN `{$dt_tbl}` dt ON dt.device_type_id = s.device_type_id"; }
    }
    if ( $has_r && in_array( 'resource_id', $v_cols, true ) ) {
        $joins .= " LEFT JOIN `{$r_tbl}` r ON r.resource_id = v.resource_id";
    }

    $rows = $wpdb->get_results(
        $wpdb->prepare(
            "SELECT {$date_col} AS dt, {$url_col} AS uri, {$cc_col} AS cc, {$ref_col} AS ref_dom,
                    {$br_col} AS br, {$os_col} AS os_name, {$dv_col} AS dev, v.session_id AS sid
             FROM `{$v_tbl}` v {$joins}
             LIMIT %d OFFSET %d",
            $limit,
            $offset
        ),
        ARRAY_A
    );

    if ( empty( $rows ) ) {
        bap_clear_visits_import_state();
        return [
            'done'        => true,
            'imported'    => 0,
            'total_imp'   => (int) $prev_imported,
            'next_offset' => $offset,
            'last_id'     => 0,
            'total'       => max( $total, $offset ),
        ];
    }

    $dst      = bap_get_visits_table_name();
    $imported = 0;
    $values   = [];
    $params   = [];

    foreach ( $rows as $r ) {
        $dt    = trim( (string) ( $r['dt'] ?? '' ) ) ?: current_time( 'mysql' );
        $raw_u = trim( (string) ( $r['uri'] ?? '' ) );
        $path  = '' !== $raw_u ? (string) wp_parse_url( $raw_u, PHP_URL_PATH ) : '/';
        $uri   = '' !== $path ? $path : '/';

        $cc = strtoupper( trim( (string) ( $r['cc'] ?? '' ) ) );
        if ( 2 !== strlen( $cc ) ) {
            $cc = 'DESCONOCIDO';
        }

        $ref_dom = trim( (string) ( $r['ref_dom'] ?? '' ) );
        $ref     = ( '' !== $ref_dom && false === strpos( $ref_dom, '://' ) ) ? 'https://' . $ref_dom : $ref_dom;

        $ua_parts = array_filter( [
            trim( (string) ( $r['br'] ?? '' ) ),
            trim( (string) ( $r['os_name'] ?? '' ) ),
            trim( (string) ( $r['dev'] ?? '' ) ),
        ] );
        $ua        = ! empty( $ua_parts ) ? implode( ' / ', $ua_parts ) . ' (IAWP)' : 'Independent Analytics';
        $sid_label = 'iawp-sess-' . (int) ( $r['sid'] ?? 0 );

        $values[] = '(%s, %s, %s, %d, %s, %s, %s, %s)';
        array_push( $params, $sid_label, $cc, 'Independent Analytics', 0, $uri, $ref, $ua, $dt );
        $imported++;
    }

    if ( ! empty( $values ) ) {
        $ins = "INSERT INTO `{$dst}` (ip_address, country_code, asn, is_dc, request_uri, referer, user_agent, created_at) VALUES " . implode( ', ', $values );
        $wpdb->query( $wpdb->prepare( $ins, $params ) );
    }

    $next      = $offset + count( $rows );
    $total_imp = (int) $prev_imported + $imported;
    $done      = ( count( $rows ) < $limit || $next >= $total );

    if ( $done ) {
        bap_clear_visits_import_state();
    } else {
        bap_save_visits_import_state( 'iawp', $next, 0, $total_imp, max( $total, $next ) );
    }

    return [
        'done'        => $done,
        'imported'    => $imported,
        'total_imp'   => $total_imp,
        'next_offset' => $next,
        'last_id'     => 0,
        'total'       => max( $total, $next ),
    ];
}

add_action( 'wp_ajax_bap_import_visits_step', function() {
    if ( ! current_user_can( 'manage_options' ) || ! check_ajax_referer( 'bap_visits_action', 'nonce', false ) ) {
        wp_send_json_error( 'No autorizado.' );
    }
    if ( function_exists( 'set_time_limit' ) ) {
        @set_time_limit( 180 );
    }
    $source  = sanitize_key( $_POST['source'] ?? '' );
    $offset  = max( 0, (int) ( $_POST['offset'] ?? 0 ) );
    $last_id = max( 0, (int) ( $_POST['last_id'] ?? 0 ) );
    $prev_i  = max( 0, (int) ( $_POST['prev_imported'] ?? 0 ) );
    $total   = max( 0, (int) ( $_POST['known_total'] ?? 0 ) );
    $limit   = max( 500, min( 50000, (int) ( $_POST['batch_size'] ?? 10000 ) ) );

    if ( ! empty( $_POST['reset'] ) ) {
        bap_clear_visits_import_state();
        $offset  = 0;
        $last_id = 0;
        $prev_i  = 0;
        $total   = 0;
    }

    $res = ( 'newstatpress' === $source )
        ? bap_import_newstatpress_batch( $offset, $limit, $last_id, $prev_i, $total )
        : bap_import_iawp_batch( $offset, $limit, $prev_i, $total );

    if ( is_wp_error( $res ) ) {
        wp_send_json_error( $res->get_error_message() );
    }
    wp_send_json_success( $res );
} );

add_action( 'wp_ajax_bap_discard_visits_import', function() {
    if ( ! current_user_can( 'manage_options' ) || ! check_ajax_referer( 'bap_visits_action', 'nonce', false ) ) {
        wp_send_json_error( 'No autorizado.' );
    }
    bap_clear_visits_import_state();
    wp_send_json_success();
} );

add_action( 'wp_ajax_bap_autodetect_nsp_resume', function() {
    if ( ! current_user_can( 'manage_options' ) || ! check_ajax_referer( 'bap_visits_action', 'nonce', false ) ) {
        wp_send_json_error( 'No autorizado.' );
    }
    if ( function_exists( 'set_time_limit' ) ) {
        @set_time_limit( 120 );
    }
    global $wpdb;
    $dst = bap_get_visits_table_name();
    $src = bap_find_newstatpress_table();
    if ( '' === $src ) {
        wp_send_json_error( 'No se encontró la tabla de NewStatPress.' );
    }

    $already = (int) $wpdb->get_var( "SELECT COUNT(*) FROM `{$dst}`" );
    if ( $already <= 0 ) {
        wp_send_json_error( 'No hay registros previos en ' . $dst . ' para reanudar.' );
    }

    $tbl_status = $wpdb->get_row( $wpdb->prepare( 'SHOW TABLE STATUS LIKE %s', $src ), ARRAY_A );
    $approx_tot = (int) ( $tbl_status['Rows'] ?? 0 );
    $total      = $approx_tot > 0 ? $approx_tot : (int) $wpdb->get_var( "SELECT COUNT(*) FROM `{$src}`" );

    $cols    = $wpdb->get_col( "DESCRIBE `{$src}`", 0 );
    $has_id  = is_array( $cols ) && in_array( 'id', $cols, true );
    $last_id = 0;

    if ( $has_id ) {
        $skip_offset = max( 0, $already - 1 );
        $last_id     = (int) $wpdb->get_var(
            $wpdb->prepare(
                "SELECT id FROM `{$src}` WHERE (spider IS NULL OR spider = '') ORDER BY id ASC LIMIT 1 OFFSET %d",
                $skip_offset
            )
        );
    }

    if ( $has_id && $last_id <= 0 ) {
        wp_send_json_error( 'La importación ya había alcanzado el final de NewStatPress (' . number_format_i18n( $already ) . ' registros).' );
    }

    bap_save_visits_import_state( 'newstatpress', $already, $last_id, $already, max( $total, $already ) );

    wp_send_json_success( [
        'source'   => 'newstatpress',
        'offset'   => $already,
        'last_id'  => $last_id,
        'imported' => $already,
        'total'    => max( $total, $already ),
    ] );
} );