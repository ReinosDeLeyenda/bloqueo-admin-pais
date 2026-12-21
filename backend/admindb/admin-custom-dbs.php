<?php
if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

require_once plugin_dir_path( __FILE__ ) . 'admin-custom-dbs-view.php';

function bap_install_uploaded_custom_db_file( $id, array $file ) {
    $tmp = $file['tmp_name'] ?? '';
    $fn  = $file['name'] ?? '';
    if ( '.gz' === strtolower( substr( $fn, -3 ) ) ) {
        $unp = wp_tempnam( 'bap_cdb_up' );
        bap_decompress_gz_to_file( $tmp, $unp );
        $res = bap_install_custom_db_from_file( $id, $unp );
        @unlink( $unp );
        return $res;
    }
    return bap_install_custom_db_from_file( $id, $tmp );
}

function bap_get_custom_db_presets() {
    $gh_raw = 'https://' . implode( '.', [ 'raw', 'githubusercontent', 'com' ] ) . '/';
    return [
        'vpn'        => [
            'label'  => 'VPNs Comerciales (Admin)',
            'name'   => 'VPNs Comerciales (X4BNet)',
            'url'    => $gh_raw . implode( '/', [ 'X4BNet', 'lists_vpn', 'main', 'output', 'vpn', 'ipv4.txt' ] ),
            'action' => 'block',
            'scope'  => 'admin',
        ],
        'datacenter' => [
            'label'  => 'Datacenters / Cloud (Admin)',
            'name'   => 'Datacenters / Cloud (X4BNet)',
            'url'    => $gh_raw . implode( '/', [ 'X4BNet', 'lists_vpn', 'main', 'output', 'datacenter', 'ipv4.txt' ] ),
            'action' => 'block',
            'scope'  => 'admin',
        ],
        'proxies'    => [
            'label'  => 'Proxies Abiertos (Admin y Web)',
            'name'   => 'Proxies Abiertos (FireHOL)',
            'url'    => $gh_raw . implode( '/', [ 'firehol', 'blocklist-ipsets', 'master', 'firehol_proxies.netset' ] ),
            'action' => 'block',
            'scope'  => 'both',
        ],
        'ipsum3'     => [
            'label'  => 'IPsum Nivel 3 (Admin y Web)',
            'name'   => 'ipsum level 3',
            'url'    => $gh_raw . implode( '/', [ 'stamparm', 'ipsum', 'master', 'levels', '3.txt' ] ),
            'action' => 'block',
            'scope'  => 'both',
        ],
        'firehol2'   => [
            'label'  => 'FireHOL Level 2 (Admin y Web)',
            'name'   => 'FireHOL Level 2 (Ataques 48h)',
            'url'    => $gh_raw . implode( '/', [ 'firehol', 'blocklist-ipsets', 'master', 'firehol_level2.netset' ] ),
            'action' => 'block',
            'scope'  => 'both',
        ],
    ];
}

function bap_handle_custom_db_actions() {
    if ( ! current_user_can( 'manage_options' ) ) {
        return '';
    }
    if ( ! isset( $_POST['_wpnonce'] ) || ! wp_verify_nonce( sanitize_text_field( wp_unslash( $_POST['_wpnonce'] ) ), 'bap_db_action' ) ) {
        return '';
    }

    $dbs = bap_get_custom_dbs();

    if ( isset( $_POST['bap_add_custom_db_preset'] ) ) {
        $presets = function_exists( 'bap_get_custom_db_presets' ) ? bap_get_custom_db_presets() : [];
        $pkey    = sanitize_key( $_POST['bap_cdb_preset'] ?? '' );
        $targets = ( 'all' === $pkey ) ? $presets : ( isset( $presets[ $pkey ] ) ? [ $pkey => $presets[ $pkey ] ] : [] );

        if ( empty( $targets ) ) {
            return '';
        }

        $existing_urls = array_column( $dbs, 'url' );
        $added_cnt     = 0;
        $total_items   = 0;

        foreach ( $targets as $cfg ) {
            if ( in_array( $cfg['url'], $existing_urls, true ) ) {
                continue;
            }
            $id         = 'cdb_' . substr( md5( uniqid( '', true ) ), 0, 8 );
            $dbs[ $id ] = [
                'name'         => $cfg['name'],
                'url'          => $cfg['url'],
                'action'       => $cfg['action'],
                'scope'        => $cfg['scope'],
                'enabled'      => '1',
                'count'        => 0,
                'last_updated' => '',
            ];
            update_option( 'bap_custom_dbs', $dbs );
            $res = bap_download_custom_db( $id );
            $added_cnt++;
            if ( ! is_wp_error( $res ) ) {
                $total_items += (int) $res;
            }
            $dbs = bap_get_custom_dbs();
        }

        if ( 0 === $added_cnt ) {
            return '<div class="notice notice-info is-dismissible"><p>Todas las listas seleccionadas ya estaban añadidas.</p></div>';
        }

        return '<div class="notice notice-success is-dismissible"><p><strong>' . (int) $added_cnt . ' lista(s) instalada(s) (' . number_format_i18n( $total_items ) . ' entradas cargadas).</strong></p></div>';
    }

    if ( isset( $_POST['bap_add_custom_db'] ) ) {
        $name   = trim( sanitize_text_field( wp_unslash( $_POST['bap_cdb_name'] ?? '' ) ) );
        $url    = esc_url_raw( trim( (string) wp_unslash( $_POST['bap_cdb_url'] ?? '' ) ) );
        $action = ( 'allow' === ( $_POST['bap_cdb_action'] ?? 'block' ) ) ? 'allow' : 'block';
        $scope  = in_array( $_POST['bap_cdb_scope'] ?? 'both', [ 'both', 'admin', 'web' ], true ) ? $_POST['bap_cdb_scope'] : 'both';

        if ( '' === $name ) {
            return '<div class="notice notice-error is-dismissible"><p>Debes indicar un nombre para la base de datos.</p></div>';
        }

        $id         = 'cdb_' . substr( md5( uniqid( '', true ) ), 0, 8 );
        $dbs[ $id ] = [
            'name'         => mb_substr( $name, 0, 60 ),
            'url'          => $url,
            'action'       => $action,
            'scope'        => $scope,
            'enabled'      => '1',
            'count'        => 0,
            'last_updated' => '',
        ];
        update_option( 'bap_custom_dbs', $dbs );

        if ( ! empty( $_FILES['bap_cdb_file']['tmp_name'] ) ) {
            $res = bap_install_uploaded_custom_db_file( $id, $_FILES['bap_cdb_file'] );
            return is_wp_error( $res )
                ? '<div class="notice notice-error is-dismissible"><p>' . esc_html( $res->get_error_message() ) . '</p></div>'
                : '<div class="notice notice-success is-dismissible"><p><strong>¡Base de datos personalizada creada e instalada (' . number_format_i18n( $res ) . ' entradas)!</strong></p></div>';
        }

        if ( '' !== $url ) {
            $res = bap_download_custom_db( $id );
            return is_wp_error( $res )
                ? '<div class="notice notice-warning is-dismissible"><p>Guardada, pero falló la descarga inicial: ' . esc_html( $res->get_error_message() ) . '</p></div>'
                : '<div class="notice notice-success is-dismissible"><p><strong>¡Base de datos descargada e instalada (' . number_format_i18n( $res ) . ' entradas)!</strong></p></div>';
        }

        return '<div class="notice notice-info is-dismissible"><p>Base de datos registrada. Sube ahora un archivo manual para cargarla.</p></div>';
    }

    if ( isset( $_POST['bap_update_custom_db'] ) ) {
        $id  = sanitize_key( $_POST['bap_cdb_id'] ?? '' );
        $res = bap_download_custom_db( $id );
        return is_wp_error( $res )
            ? '<div class="notice notice-error is-dismissible"><p>' . esc_html( $res->get_error_message() ) . '</p></div>'
            : '<div class="notice notice-success is-dismissible"><p><strong>¡Base de datos actualizada (' . number_format_i18n( $res ) . ' entradas)!</strong></p></div>';
    }

    if ( isset( $_POST['bap_upload_custom_db'] ) && ! empty( $_FILES['bap_cdb_up_file']['tmp_name'] ) ) {
        $id  = sanitize_key( $_POST['bap_cdb_id'] ?? '' );
        $res = bap_install_uploaded_custom_db_file( $id, $_FILES['bap_cdb_up_file'] );
        return is_wp_error( $res )
            ? '<div class="notice notice-error is-dismissible"><p>' . esc_html( $res->get_error_message() ) . '</p></div>'
            : '<div class="notice notice-success is-dismissible"><p><strong>¡Archivo importado correctamente (' . number_format_i18n( $res ) . ' entradas)!</strong></p></div>';
    }

    if ( isset( $_POST['bap_edit_custom_db_meta'] ) ) {
        $id = sanitize_key( $_POST['bap_cdb_id'] ?? '' );
        if ( isset( $dbs[ $id ] ) ) {
            $new_act   = sanitize_key( $_POST['bap_cdb_action'] ?? ( $dbs[ $id ]['action'] ?? 'block' ) );
            $new_scope = sanitize_key( $_POST['bap_cdb_scope'] ?? ( $dbs[ $id ]['scope'] ?? 'both' ) );
            if ( in_array( $new_act, [ 'block', 'allow' ], true ) ) {
                $dbs[ $id ]['action'] = $new_act;
            }
            if ( in_array( $new_scope, [ 'both', 'admin', 'web' ], true ) ) {
                $dbs[ $id ]['scope'] = $new_scope;
            }
            update_option( 'bap_custom_dbs', $dbs );
            return '
<
div class="notice notice-success is-dismissible"
>
<
p
>
Accion y ambito actualizados.
<
/p
>
<
/div
>
';
        }
    }
    if ( isset( $_POST['bap_toggle_custom_db'] ) ) {
        $id = sanitize_key( $_POST['bap_cdb_id'] ?? '' );
        if ( isset( $dbs[ $id ] ) ) {
            $dbs[ $id ]['enabled'] = ( '1' === (string) ( $dbs[ $id ]['enabled'] ?? '1' ) ) ? '0' : '1';
            update_option( 'bap_custom_dbs', $dbs );
            return '<div class="notice notice-success is-dismissible"><p>Estado actualizado.</p></div>';
        }
    }

    if ( isset( $_POST['bap_delete_custom_db'] ) ) {
        $id = sanitize_key( $_POST['bap_cdb_id'] ?? '' );
        if ( isset( $dbs[ $id ] ) ) {
            $file = bap_get_custom_db_file_path( $id );
            if ( file_exists( $file ) ) {
                @unlink( $file );
            }
            unset( $dbs[ $id ] );
            update_option( 'bap_custom_dbs', $dbs );
            return '<div class="notice notice-warning is-dismissible"><p>Base de datos personalizada eliminada.</p></div>';
        }
    }

    return '';
}
