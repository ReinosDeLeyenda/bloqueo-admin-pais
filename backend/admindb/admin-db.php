<?php
if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

add_action( 'admin_menu', function() {
    add_menu_page( 'Bloqueo Admin y Web', 'Bloqueo Admin', 'manage_options', 'bap-admin-db', 'bap_render_db_page', 'dashicons-shield', 81 );
    add_submenu_page( 'bap-admin-db', 'Datos y Sesiones', 'Datos y Sesiones', 'manage_options', 'bap-admin-db', 'bap_render_db_page' );
    add_submenu_page( 'bap-admin-db', 'Bloqueos', 'Bloqueos', 'manage_options', 'bap-bloqueos', 'bap_render_bloqueos_hub_page' );
    add_submenu_page( 'bap-admin-db', 'Auditoría y Hardening', 'Auditoría y Hardening', 'manage_options', 'bap-auditoria', 'bap_render_auditoria_page' );
    add_submenu_page( 'bap-admin-db', 'Plantillas', 'Plantillas', 'manage_options', 'bap-plantillas', 'bap_render_plantillas_hub_page' );
    add_submenu_page( 'bap-admin-db', 'Notificaciones', 'Notificaciones', 'manage_options', 'bap-notificaciones', 'bap_render_notificaciones_page' );
    add_submenu_page( 'bap-admin-db', 'Estadísticas', 'Estadísticas', 'manage_options', 'bap-admin-estadisticas', 'bap_render_estadisticas_page' );
});

add_filter( 'plugin_action_links_' . plugin_basename( dirname( __DIR__, 2 ) . '/bloqueo-admin-pais.php' ), function( $links ) {
    $url = admin_url( 'admin.php?page=bap-admin-db' );
    array_unshift( $links, '<a href="' . esc_url( $url ) . '"><strong>Ajustes</strong></a>' );
    return $links;
});

function bap_render_tabs( $active_slug ) {
    $tabs = [
        'bap-admin-db'           => '1. Datos y Sesiones',
        'bap-bloqueos'           => '2. Bloqueos',
        'bap-auditoria'          => '3. Auditoría y Hardening',
        'bap-plantillas'         => '4. Plantillas',
        'bap-notificaciones'     => '5. Notificaciones',
        'bap-admin-estadisticas' => '6. Estadísticas',
    ];
    echo '<h2 class="nav-tab-wrapper" style="margin-bottom:20px;">';
    foreach ( $tabs as $slug => $label ) {
        $class = ( $active_slug === $slug ) ? 'nav-tab nav-tab-active' : 'nav-tab';
        echo '<a href="' . esc_url( admin_url( 'admin.php?page=' . $slug ) ) . '" class="' . esc_attr( $class ) . '">' . esc_html( $label ) . '</a>';
    }
    echo '</h2>';
}

function bap_delete_single_db( $key ) {
    $map = [
        'country' => [ bap_get_mmdb_path(), 'bap_mmdb_last_updated', '' ],
        'asn'     => [ bap_get_asn_mmdb_path(), 'bap_asn_mmdb_last_updated', '' ],
        'abuse'   => [ bap_get_abuseipdb_path(), 'bap_abuseipdb_last_updated', 'bap_abuseipdb_count' ],
        'tor'     => [ bap_get_tor_list_path(), 'bap_tor_last_updated', 'bap_tor_count' ],
        'firehol' => [ bap_get_firehol_list_path(), 'bap_firehol_last_updated', 'bap_firehol_count' ],
        'dc'      => [ function_exists( 'bap_get_dc_cidrs_path' ) ? bap_get_dc_cidrs_path() : '', 'bap_dc_cidrs_updated', 'bap_dc_cidrs_count' ],
    ];
    if ( isset( $map[ $key ] ) ) {
        list( $path, $opt_date, $opt_cnt ) = $map[ $key ];
        if ( file_exists( $path ) ) {
            @unlink( $path );
        }
        delete_option( $opt_date );
        if ( 'dc' === $key ) {
            if ( function_exists( 'bap_get_dc_asns_path' ) && file_exists( bap_get_dc_asns_path() ) ) {
                @unlink( bap_get_dc_asns_path() );
            }
            delete_option( 'bap_dc_asns_count' );
        }
        if ( '' !== $opt_cnt ) {
            delete_option( $opt_cnt );
        }
    }
}

function bap_run_db_updates_by_state( $target_state ) {
    if ( ! function_exists( 'bap_get_db_status_state' ) ) {
        require_once plugin_dir_path( __FILE__ ) . 'admin-db-cards.php';
    }

    $freq  = (string) get_option( 'bap_db_auto_update_freq', 'none' );
    $mmdb  = bap_get_mmdb_path();
    $asn   = bap_get_asn_mmdb_path();
    $c_upd = bap_get_mmdb_last_updated( 'country' );
    $a_upd = bap_get_mmdb_last_updated( 'asn' );

    $checks = [
        'Países'      => [ file_exists( $mmdb ), $c_upd, fn() => bap_download_mmdb_database( 'country' ) ],
        'ASN'         => [ file_exists( $asn ), $a_upd, fn() => bap_download_mmdb_database( 'asn' ) ],
        'AbuseIPDB'   => [ file_exists( bap_get_abuseipdb_path() ), (string) get_option( 'bap_abuseipdb_last_updated', '' ), fn() => bap_download_abuseipdb_database() ],
        'Tor'         => [ file_exists( bap_get_tor_list_path() ), (string) get_option( 'bap_tor_last_updated', '' ), fn() => bap_download_tor_database() ],
        'FireHOL'     => [ file_exists( bap_get_firehol_list_path() ), (string) get_option( 'bap_firehol_last_updated', '' ), fn() => bap_download_firehol_database() ],
        'Datacenters' => [ ( function_exists( 'bap_get_dc_cidrs_path' ) && file_exists( bap_get_dc_cidrs_path() ) ), (string) get_option( 'bap_dc_cidrs_updated', '' ), fn() => bap_download_dc_cidrs_database() ],
    ];

    $updated = [];
    $errs    = [];

    foreach ( $checks as $name => $cfg ) {
        if ( $target_state === bap_get_db_status_state( $cfg[0], $cfg[1], $freq ) ) {
            $res = $cfg[2]();
            if ( is_wp_error( $res ) ) {
                $errs[] = $name . ': ' . $res->get_error_message();
            } else {
                $updated[] = $name;
            }
        }
    }

    if ( function_exists( 'bap_get_custom_dbs' ) && function_exists( 'bap_download_custom_db' ) ) {
        foreach ( bap_get_custom_dbs() as $cid => $cdb ) {
            if ( empty( $cdb['url'] ) || '1' !== (string) ( $cdb['enabled'] ?? '1' ) ) {
                continue;
            }
            $cfile  = bap_get_custom_db_file_path( $cid );
            $cstate = bap_get_db_status_state( file_exists( $cfile ), (string) ( $cdb['last_updated'] ?? '' ), $freq );
            if ( $target_state === $cstate ) {
                $res = bap_download_custom_db( $cid );
                if ( is_wp_error( $res ) ) {
                    $errs[] = ( $cdb['name'] ?? $cid ) . ': ' . $res->get_error_message();
                } else {
                    $updated[] = (string) ( $cdb['name'] ?? $cid );
                }
            }
        }
    }

    return [ 'updated' => $updated, 'errors' => $errs ];
}

function bap_run_outdated_db_updates() {
    return bap_run_db_updates_by_state( 'outdated' );
}

function bap_run_missing_db_updates() {
    return bap_run_db_updates_by_state( 'missing' );
}

function bap_run_all_db_updates() {
    $tasks = [
        'Países'      => bap_download_mmdb_database( 'country' ),
        'ASN'         => bap_download_mmdb_database( 'asn' ),
        'AbuseIPDB'   => bap_download_abuseipdb_database(),
        'Tor'         => bap_download_tor_database(),
        'FireHOL'     => bap_download_firehol_database(),
        'Datacenters' => bap_download_dc_cidrs_database(),
    ];
    $errs = [];
    foreach ( $tasks as $name => $r ) {
        if ( is_wp_error( $r ) ) {
            $errs[] = $name . ': ' . $r->get_error_message();
        }
    }
    if ( function_exists( 'bap_update_all_custom_dbs' ) ) {
        $errs = array_merge( $errs, bap_update_all_custom_dbs() );
    }
    return $errs;
}

add_action( 'admin_init', function() {
    global $pagenow;
    if ( 'options.php' === (string) $pagenow && 'bap_db_settings_group' === ( $_POST['option_page'] ?? '' ) && isset( $_POST['bap_db_auto_update_freq'] ) ) {
        $req_freq = sanitize_key( wp_unslash( $_POST['bap_db_auto_update_freq'] ) );
        if ( 'none' !== $req_freq && ! wp_next_scheduled( 'bap_auto_update_dbs_event' ) ) {
            bap_reschedule_db_cron( $req_freq );
        }
    }
}, 5 );

function bap_reschedule_db_cron( $freq ) {
    bap_reschedule_cron_hook( 'bap_auto_update_dbs_event', $freq, [
        'daily'   => [ 'daily', DAY_IN_SECONDS ],
        'weekly'  => [ 'weekly', WEEK_IN_SECONDS ],
        '2weeks'  => [ 'bap_2weeks', 14 * DAY_IN_SECONDS ],
        'monthly' => [ 'bap_monthly', 30 * DAY_IN_SECONDS ],
    ] );
}

function bap_handle_db_actions() {
    if ( 'POST' === $_SERVER['REQUEST_METHOD'] && empty( $_POST ) && empty( $_FILES ) ) {
        return '<div class="notice notice-error is-dismissible"><p><strong>El archivo supera el límite de subida de PHP (<code>' . esc_html( ini_get( 'post_max_size' ) ) . '</code>).</strong></p></div>';
    }
    if ( ! isset( $_POST['_wpnonce'] ) || ! wp_verify_nonce( sanitize_text_field( wp_unslash( $_POST['_wpnonce'] ) ), 'bap_db_action' ) ) {
        return '';
    }
    if ( function_exists( 'bap_handle_custom_db_actions' ) ) {
        $cdb_msg = bap_handle_custom_db_actions();
        if ( '' !== $cdb_msg ) {
            return $cdb_msg;
        }
    }
    if ( isset( $_POST['bap_update_missing_dbs'] ) ) {
        $res = bap_run_missing_db_updates();
        if ( empty( $res['updated'] ) && empty( $res['errors'] ) ) {
            return '<div class="notice notice-info is-dismissible"><p>No falta ninguna base de datos por descargar en este momento.</p></div>';
        }
        $msg = ! empty( $res['updated'] )
            ? '<strong>Bases de datos faltantes descargadas (' . count( $res['updated'] ) . '):</strong> ' . esc_html( implode( ', ', $res['updated'] ) ) . '.'
            : '';
        if ( ! empty( $res['errors'] ) ) {
            $msg .= ( '' !== $msg ? ' ' : '' ) . '<strong>Avisos:</strong> ' . esc_html( implode( ' | ', $res['errors'] ) );
            return '<div class="notice notice-warning is-dismissible"><p>' . $msg . '</p></div>';
        }
        return '<div class="notice notice-success is-dismissible"><p>' . $msg . '</p></div>';
    }
    if ( isset( $_POST['bap_update_outdated_dbs'] ) ) {
        $res = bap_run_outdated_db_updates();
        if ( empty( $res['updated'] ) && empty( $res['errors'] ) ) {
            return '<div class="notice notice-info is-dismissible"><p>No hay ninguna base de datos obsoleta que requiera actualización en este momento.</p></div>';
        }
        $msg = ! empty( $res['updated'] )
            ? '<strong>Bases de datos obsoletas actualizadas (' . count( $res['updated'] ) . '):</strong> ' . esc_html( implode( ', ', $res['updated'] ) ) . '.'
            : '';
        if ( ! empty( $res['errors'] ) ) {
            $msg .= ( '' !== $msg ? ' ' : '' ) . '<strong>Avisos:</strong> ' . esc_html( implode( ' | ', $res['errors'] ) );
            return '<div class="notice notice-warning is-dismissible"><p>' . $msg . '</p></div>';
        }
        return '<div class="notice notice-success is-dismissible"><p>' . $msg . '</p></div>';
    }
    if ( isset( $_POST['bap_update_all_dbs'] ) ) {
        $errs = bap_run_all_db_updates();
        return empty( $errs )
            ? '<div class="notice notice-success is-dismissible"><p><strong>¡Todas las bases de datos (6/6) se han descargado e instalado correctamente!</strong></p></div>'
            : '<div class="notice notice-warning is-dismissible"><p><strong>Proceso completado con avisos:</strong> ' . esc_html( implode( ' | ', $errs ) ) . '</p></div>';
    }
    if ( isset( $_POST['bap_delete_all_dbs'] ) ) {
        foreach ( [ 'country', 'asn', 'abuse', 'tor', 'firehol', 'dc' ] as $k ) {
            bap_delete_single_db( $k );
        }
        return '<div class="notice notice-success is-dismissible"><p><strong>Todas las bases de datos locales han sido eliminadas.</strong></p></div>';
    }
    if ( isset( $_POST['bap_delete_db'] ) ) {
        bap_delete_single_db( sanitize_key( $_POST['bap_delete_db'] ) );
        return '<div class="notice notice-success is-dismissible"><p><strong>Base de datos eliminada correctamente.</strong></p></div>';
    }
    if ( isset( $_POST['bap_import_json'] ) && ! empty( $_FILES['bap_json_file']['tmp_name'] ) ) {
        return bap_import_json_config( $_FILES['bap_json_file']['tmp_name'] );
    }

    $uploads = [
        'bap_update_country_db' => fn() => bap_download_mmdb_database( 'country' ),
        'bap_upload_country_db' => fn() => bap_verify_and_save_mmdb( $_FILES['bap_mmdb_file']['tmp_name'] ?? '', '.gz' === strtolower( substr( $_FILES['bap_mmdb_file']['name'] ?? '', -3 ) ), 'country' ),
        'bap_update_asn_db'     => fn() => bap_download_mmdb_database( 'asn' ),
        'bap_upload_asn_db'     => fn() => bap_verify_and_save_mmdb( $_FILES['bap_asn_file']['tmp_name'] ?? '', '.gz' === strtolower( substr( $_FILES['bap_asn_file']['name'] ?? '', -3 ) ), 'asn' ),
        'bap_update_abuse_db'   => fn() => bap_download_abuseipdb_database(),
        'bap_upload_abuse_db'   => fn() => bap_install_abuseipdb_from_file( $_FILES['bap_abuse_file']['tmp_name'] ?? '', $_FILES['bap_abuse_file']['name'] ?? '' ),
        'bap_update_tor_db'     => fn() => bap_download_tor_database(),
        'bap_upload_tor_db'     => fn() => bap_install_tor_from_content( (string) @file_get_contents( $_FILES['bap_tor_file']['tmp_name'] ?? '' ) ),
        'bap_update_firehol_db' => fn() => bap_download_firehol_database(),
        'bap_upload_firehol_db' => fn() => bap_install_firehol_from_content( (string) @file_get_contents( $_FILES['bap_firehol_file']['tmp_name'] ?? '' ) ),
        'bap_update_dc_db'      => fn() => bap_download_dc_cidrs_database(),
    ];

    foreach ( $uploads as $btn => $fn ) {
        if ( isset( $_POST[ $btn ] ) ) {
            $r = $fn();
            return is_wp_error( $r )
                ? '<div class="notice notice-error is-dismissible"><p>' . esc_html( $r->get_error_message() ) . '</p></div>'
                : '<div class="notice notice-success is-dismissible"><p><strong>¡Base de datos instalada/actualizada correctamente!</strong></p></div>';
        }
    }
    return '';
}

function bap_render_db_page() {
    $notice       = bap_handle_db_actions();
    $mmdb         = bap_get_mmdb_path();
    $asn_mmdb     = bap_get_asn_mmdb_path();
    $abuse_file   = bap_get_abuseipdb_path();
    $tor_file     = bap_get_tor_list_path();
    $firehol_file = bap_get_firehol_list_path();

    $country_updated = bap_get_mmdb_last_updated( 'country' );
    $asn_updated     = bap_get_mmdb_last_updated( 'asn' );

    require plugin_dir_path( __FILE__ ) . 'admin-db-view.php';
}

function bap_render_subtabs( $base_url, array $valid, $active_sub ) {
    echo '<div style="display:flex;gap:8px;margin:0 0 18px 0;flex-wrap:wrap;">';
    foreach ( $valid as $s_key => $s_lbl ) {
        $url = add_query_arg( 'subtab', $s_key, $base_url );
        $cls = ( $active_sub === $s_key ) ? 'button button-primary' : 'button button-secondary';
        echo '<a href="' . esc_url( $url ) . '" class="' . esc_attr( $cls ) . '">' . esc_html( $s_lbl ) . '</a>';
    }
    echo '</div>';
}

function bap_render_status_badge( $label, $bg = '#00a32a' ) {
    return '<span style="background:' . esc_attr( $bg ) . ';color:#fff;padding:2px 7px;border-radius:3px;font-weight:700;font-size:11px;">' . esc_html( $label ) . '</span>';
}
