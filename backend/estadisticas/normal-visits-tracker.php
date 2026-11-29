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

    $sql = "CREATE TABLE `{$table}` (
        id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
        ip_address varchar(45) NOT NULL,
        country_code varchar(16) NOT NULL,
        asn varchar(190) NOT NULL DEFAULT '',
        is_dc tinyint(1) NOT NULL DEFAULT 0,
        request_uri text NOT NULL,
        referer text NOT NULL,
        user_agent text NOT NULL,
        created_at datetime NOT NULL,
        PRIMARY KEY (id),
        KEY idx_created_at (created_at),
        KEY idx_ip_address (ip_address),
        KEY idx_is_dc (is_dc)
    ) {$charset};";

    require_once ABSPATH . 'wp-admin/includes/upgrade.php';
    dbDelta( $sql );
    update_option( 'bap_visits_table_ver', '1.1' );
}
add_action( 'admin_init', 'bap_maybe_create_visits_table' );

add_action( 'admin_init', function() {
    if ( empty( $_POST['bap_export_visits_csv'] ) ) {
        return;
    }
    if ( ! current_user_can( 'manage_options' ) ) {
        wp_die( 'Acceso denegado', 403 );
    }
    check_admin_referer( 'bap_visits_action' );

    global $wpdb;
    $table = bap_get_visits_table_name();
    if ( function_exists( 'bap_send_download_headers' ) ) {
        bap_send_download_headers( 'visitas-normales-' . wp_date( 'Y-m-d-His' ) . '.csv', 'text/csv' );
    } else {
        header( 'Content-Type: text/csv; charset=utf-8' );
        header( 'Content-Disposition: attachment; filename="visitas-normales.csv"' );
    }

    $out = fopen( 'php://output', 'w' );
    fwrite( $out, "\xEF\xBB\xBF" );
    fputcsv( $out, [ 'ID', 'Fecha y Hora', 'Direccion IP', 'Pais', 'ASN / Proveedor', 'Pagina Visitada', 'Referer', 'User-Agent' ], ';' );

    $batch  = 2000;
    $offset = 0;
    while ( true ) {
        $rows = $wpdb->get_results(
            $wpdb->prepare( "SELECT * FROM `{$table}` ORDER BY id DESC LIMIT %d OFFSET %d", $batch, $offset ),
            ARRAY_A
        );
        if ( empty( $rows ) ) {
            break;
        }
        foreach ( $rows as $r ) {
            fputcsv( $out, [ $r['id'], $r['created_at'], $r['ip_address'], $r['country_code'], $r['asn'], $r['request_uri'], $r['referer'], $r['user_agent'] ], ';' );
        }
        flush();
        $offset += $batch;
    }
    fclose( $out );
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
            'is_dc'        => ( function_exists( 'bap_is_ip_datacenter_or_cloud' ) && bap_is_ip_datacenter_or_cloud( $ip, $asn ) ) ? 1 : 0,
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

    if ( isset( $_POST['bap_import_newstatpress'] ) && current_user_can( 'manage_options' ) && check_admin_referer( 'bap_visits_action' ) ) {
        $res = function_exists( 'bap_import_newstatpress_visits' ) ? bap_import_newstatpress_visits() : new WP_Error( 'missing', 'Importador no disponible.' );
        $notice = is_wp_error( $res )
            ? '<div class="notice notice-error is-dismissible"><p><strong>Error al importar NewStatPress:</strong> ' . esc_html( $res->get_error_message() ) . '</p></div>'
            : '<div class="notice notice-success is-dismissible"><p><strong>Migracion completada:</strong> Se han importado <strong>' . number_format_i18n( (int) $res['hits'] ) . '</strong> visitas desde NewStatPress.</p></div>';
    }

    if ( isset( $_POST['bap_import_iawp'] ) && current_user_can( 'manage_options' ) && check_admin_referer( 'bap_visits_action' ) ) {
        $res = function_exists( 'bap_import_independent_analytics_visits' ) ? bap_import_independent_analytics_visits() : new WP_Error( 'missing', 'Importador no disponible.' );
        $notice = is_wp_error( $res )
            ? '<div class="notice notice-error is-dismissible"><p><strong>Error al importar Independent Analytics:</strong> ' . esc_html( $res->get_error_message() ) . '</p></div>'
            : '<div class="notice notice-success is-dismissible"><p><strong>Migracion completada:</strong> Se han importado <strong>' . number_format_i18n( (int) $res['hits'] ) . '</strong> vistas desde Independent Analytics.</p></div>';
    }
    if ( isset( $_POST['bap_clear_normal_visits'] ) && current_user_can( 'manage_options' ) && check_admin_referer( 'bap_visits_action' ) ) {
        $wpdb->query( "TRUNCATE TABLE `{$table}`" );
        $notice = '<div class="notice notice-success is-dismissible"><p>Historial de visitas normales vaciado.</p></div>';
    }

    $tracking_on = ( '1' === (string) get_option( 'bap_track_normal_visits', '1' ) );
    $excl_seo_on = ( '1' === (string) get_option( 'bap_visits_exclude_seo', '1' ) );
    $hide_seo_q  = isset( $_GET['v_no_seo'] ) ? ( '1' === $_GET['v_no_seo'] ) : $excl_seo_on;
    $filter_q    = isset( $_GET['v_q'] ) ? trim( sanitize_text_field( wp_unslash( $_GET['v_q'] ) ) ) : '';
    $range       = isset( $_GET['v_range'] ) ? sanitize_key( wp_unslash( $_GET['v_range'] ) ) : '30d';
    if ( ! in_array( $range, [ 'today', '7d', '30d', 'all' ], true ) ) {
        $range = '30d';
    }

    $date_where = '';
    if ( 'today' === $range ) {
        $date_where = $wpdb->prepare( ' AND created_at >= %s', current_time( 'Y-m-d' ) . ' 00:00:00' );
    } elseif ( '7d' === $range ) {
        $date_where = $wpdb->prepare( ' AND created_at >= %s', gmdate( 'Y-m-d H:i:s', time() - 7 * DAY_IN_SECONDS ) );
    } elseif ( '30d' === $range ) {
        $date_where = $wpdb->prepare( ' AND created_at >= %s', gmdate( 'Y-m-d H:i:s', time() - 30 * DAY_IN_SECONDS ) );
    }

    $net_filter = isset( $_GET['v_net'] ) ? sanitize_key( wp_unslash( $_GET['v_net'] ) ) : $default_net;
    if ( ! in_array( $net_filter, [ 'all', 'isp', 'dc' ], true ) ) {
        $net_filter = $default_net;
    }
    $dc_rx     = function_exists( 'bap_get_datacenter_asn_regex' ) ? esc_sql( bap_get_datacenter_asn_regex() ) : 'Amazon|AWS|Hetzner|DigitalOcean|OVH|Google|Microsoft|Azure|Cloudflare|Linode|Akamai|Vultr|Leaseweb|Contabo|Scaleway|Babbar|Facebook|ByteDance|Alibaba|Tencent|Oracle|Fast Zone|M247|Datacamp|CDN77|hosting|datacenter|cloud|server|vps';
    $net_where = ( 'isp' === $net_filter ) ? " AND asn NOT REGEXP '{$dc_rx}'" : ( ( 'dc' === $net_filter ) ? " AND asn REGEXP '{$dc_rx}'" : '' );

    $seo_where   = $hide_seo_q ? " AND user_agent NOT REGEXP 'Googlebot|Bingbot|DuckDuckBot|Applebot|Baiduspider|YandexBot'" : '';
    $extra_where = $date_where . $seo_where . $net_where;

    $since_24h  = gmdate( 'Y-m-d H:i:s', time() - DAY_IN_SECONDS );
    $total_vis  = (int) $wpdb->get_var( "SELECT COUNT(*) FROM `{$table}` WHERE 1=1{$extra_where}" );
    $unique_vis = (int) $wpdb->get_var( "SELECT COUNT(DISTINCT ip_address) FROM `{$table}` WHERE 1=1{$extra_where}" );
    $vis_24h    = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM `{$table}` WHERE created_at >= %s{$seo_where}{$net_where}", $since_24h ) );

    $country_stats = function_exists( 'bap_get_visits_country_breakdown' ) ? bap_get_visits_country_breakdown( $table, $extra_where ) : [];
    $top_asns      = $wpdb->get_results( "SELECT asn, COUNT(*) AS total FROM `{$table}` WHERE asn != ''{$extra_where} GROUP BY asn ORDER BY total DESC LIMIT 5" );
    $top_uris      = $wpdb->get_results( "SELECT request_uri, COUNT(*) AS total FROM `{$table}` WHERE request_uri != ''{$extra_where} GROUP BY request_uri ORDER BY total DESC LIMIT 5" );

    $where  = [ '1=1' ];
    $params = [];
    if ( '' !== $date_where ) {
        $where[] = preg_replace( '/^\s*AND\s+/i', '', $date_where );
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

    if ( function_exists( 'bap_is_guest_demo_session' ) && bap_is_guest_demo_session() && ! empty( $rows ) ) {
        foreach ( $rows as $r ) {
            $raw_ip = trim( (string) ( $r->ip_address ?? '' ) );
            if ( filter_var( $raw_ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4 ) ) {
                $p = explode( '.', $raw_ip );
                $r->ip_address = $p[0] . '.' . $p[1] . '.xxx.xxx';
            }
        }
    }

    echo wp_kses_post( $notice );
    ?>
    <div style="display:flex;justify-content:space-between;align-items:center;margin:12px 0;padding:12px 14px;background:#fff;border:1px solid #c3c4c7;border-radius:4px;flex-wrap:wrap;gap:12px;">
        <form method="post" style="display:flex;align-items:center;gap:12px;margin:0;flex-wrap:wrap;">
            <?php wp_nonce_field( 'bap_visits_action' ); ?>
            <label><input type="checkbox" name="bap_track_normal_visits" value="1" <?php checked( $tracking_on ); ?> /> <strong>Registrar visitas</strong></label>
            <label><input type="checkbox" name="bap_visits_exclude_seo" value="1" <?php checked( $excl_seo_on ); ?> /> Excluir bots SEO (Googlebot/Bingbot)</label>
            <button type="submit" name="bap_toggle_visits_tracking" class="button button-primary">Guardar</button>
                        <button type="submit" name="bap_export_visits_csv" class="button button-secondary">Exportar CSV</button>
            <button type="button" id="bap-btn-sync-dc-db" class="button button-secondary" title="Reclasifica todo el historial de visitas usando la base de datos local de Datacenters/ASN-DROP">Reclasificar historial (DB local)</button>
            <?php if ( function_exists( 'bap_find_newstatpress_table' ) && '' !== bap_find_newstatpress_table() ) : ?>
                <button type="button" class="button button-secondary bap-ajax-import-visits" data-source="newstatpress" data-label="NewStatPress">Importar de NewStatPress</button>
                <?php if ( ! is_array( $pending_imp ) && $total_vis > 0 ) : ?>
                    <button type="button" id="bap-btn-autodetect-nsp" class="button button-secondary" title="Detecta en qué punto se cortó la importación anterior y continúa">Continuar importación previa</button>
                <?php endif; ?>
            <?php endif; ?>
            <?php if ( function_exists( 'bap_find_iawp_views_table' ) && '' !== bap_find_iawp_views_table() ) : ?>
                <button type="button" class="button button-secondary bap-ajax-import-visits" data-source="iawp" data-label="Independent Analytics">Importar de Independent Analytics</button>
            <?php endif; ?>
            <?php if ( $total_vis > 0 ) : ?>
                <button type="submit" name="bap_clear_normal_visits" class="button button-link-delete" onclick="return confirm('Vaciar historial de visitas normales?');">Vaciar</button>
            <?php endif; ?>
        </form>

        <form method="get" action="<?php echo esc_url( admin_url( 'admin.php' ) ); ?>" style="display:flex;align-items:center;gap:8px;margin:0;flex-wrap:wrap;">
            <input type="hidden" name="page" value="bap-admin-estadisticas" />
            <input type="hidden" name="subtab" value="<?php echo esc_attr( 'dc' === $default_net ? 'bots' : 'visitas' ); ?>" />
            <select name="v_range" onchange="this.form.submit();" style="font-weight:600;">
                <option value="today" <?php selected( $range, 'today' ); ?>>Hoy</option>
                <option value="7d" <?php selected( $range, '7d' ); ?>>Últimos 7 días</option>
                <option value="30d" <?php selected( $range, '30d' ); ?>>Últimos 30 días</option>
                <option value="all" <?php selected( $range, 'all' ); ?>>Todo el historial</option>
            </select>
                        <select name="v_net" onchange="this.form.submit();" style="font-weight:600;">
                <option value="isp" <?php selected( $net_filter, 'isp' ); ?>>Solo ISPs Domésticos</option>
                <option value="dc" <?php selected( $net_filter, 'dc' ); ?>>Solo Datacenters / Bots</option>
                <option value="all" <?php selected( $net_filter, 'all' ); ?>>Todas las redes</option>
            </select>
            <label style="font-size:12px;"><input type="checkbox" name="v_no_seo" value="1" <?php checked( $hide_seo_q ); ?> onchange="this.form.submit();" /> Ocultar bots SEO</label>
            <input type="text" name="v_q" value="<?php echo esc_attr( $filter_q ); ?>" placeholder="Filtrar IP, pais, ASN o URL..." class="regular-text" style="width:210px;" />
            <button type="submit" class="button button-secondary">Filtrar</button>
            <?php if ( '' !== $filter_q ) : ?>
                <a href="<?php echo esc_url( admin_url( 'admin.php?page=bap-admin-estadisticas&subtab=' . ( 'dc' === $default_net ? 'bots' : 'visitas' ) ) ); ?>" class="button button-secondary">Limpiar</a>
            <?php endif; ?>
        </form>
    </div>
    <?php
    $pending_imp = function_exists( 'bap_get_visits_import_state' ) ? bap_get_visits_import_state() : null;
    if ( is_array( $pending_imp ) ) :
        $p_src = (string) ( $pending_imp['source'] ?? 'newstatpress' );
        $p_lbl = ( 'newstatpress' === $p_src ) ? 'NewStatPress' : 'Independent Analytics';
        $p_off = (int) ( $pending_imp['offset'] ?? 0 );
        $p_lid = (int) ( $pending_imp['last_id'] ?? 0 );
        $p_imp = (int) ( $pending_imp['imported'] ?? 0 );
        $p_tot = max( 1, (int) ( $pending_imp['total'] ?? 1 ) );
        $p_pct = min( 99, round( ( $p_off / $p_tot ) * 100, 1 ) );
    ?>
        <div id="bap-resume-import-banner" class="notice notice-warning" style="margin:12px 0;padding:12px 16px;display:flex;justify-content:space-between;align-items:center;flex-wrap:wrap;gap:12px;">
            <div>
                <strong>Importación de <?php echo esc_html( $p_lbl ); ?> interrumpida (<?php echo esc_html( $p_pct ); ?>%):</strong>
                Procesados <strong><?php echo number_format_i18n( $p_off ); ?></strong> de <strong><?php echo number_format_i18n( $p_tot ); ?></strong> registros
                (<?php echo number_format_i18n( $p_imp ); ?> importados · Última actividad: <code><?php echo esc_html( $pending_imp['updated_at'] ?? '' ); ?></code>).
            </div>
            <div style="display:flex;gap:8px;align-items:center;">
                <button type="button" id="bap-btn-resume-import" class="button button-primary"
                    data-source="<?php echo esc_attr( $p_src ); ?>"
                    data-label="<?php echo esc_attr( $p_lbl ); ?>"
                    data-offset="<?php echo (int) $p_off; ?>"
                    data-last-id="<?php echo (int) $p_lid; ?>"
                    data-imported="<?php echo (int) $p_imp; ?>"
                    data-total="<?php echo (int) $p_tot; ?>">
                    &#9654; Continuar importación
                </button>
                <button type="button" id="bap-btn-discard-import" class="button button-secondary">Descartar progreso</button>
            </div>
        </div>
    <?php endif; ?>
    <div id="bap-visits-import-progress" style="display:none;margin:10px 0;padding:12px 16px;background:#0f172a;color:#f8fafc;border:1px solid #38bdf8;border-radius:6px;">
        <div style="display:flex;justify-content:space-between;font-size:13px;margin-bottom:6px;">
            <strong id="bap-imp-status-txt">Preparando importación...</strong>
            <strong id="bap-imp-pct-txt" style="color:#38bdf8;">0%</strong>
        </div>
        <div style="width:100%;height:10px;background:#1e293b;border-radius:5px;overflow:hidden;">
            <div id="bap-imp-bar" style="width:0%;height:100%;background:#22c55e;transition:width 0.2s;"></div>
        </div>
    </div>
    <script>
    document.addEventListener("DOMContentLoaded", function() {
        var nonce = <?php echo wp_json_encode( wp_create_nonce( 'bap_visits_action' ) ); ?>;
        var box = document.getElementById("bap-visits-import-progress");
        var txt = document.getElementById("bap-imp-status-txt");
        var pctEl = document.getElementById("bap-imp-pct-txt");
        var bar = document.getElementById("bap-imp-bar");

                var syncDcBtn = document.getElementById("bap-btn-sync-dc-db");
        if (syncDcBtn) {
            syncDcBtn.addEventListener("click", function() {
                if (!confirm("¿Reclasificar todo el historial de visitas usando la base de datos local de Datacenters / ASN-DROP (descargable en 1. Datos y Sesiones)?")) return;
                syncDcBtn.disabled = true;
                box.style.display = "block";
                txt.textContent = "Descargando listas CIDR de Datacenters y VPNs (X4BNet + Server-IPs)...";
                bar.style.width = "5%";
                pctEl.textContent = "5%";
                var doneCount = 0;

                function stepReclassify(lastId, dlDb) {
                    var fd = new FormData();
                    fd.append("action", "bap_reclassify_visits_step");
                    fd.append("nonce", nonce);
                    fd.append("last_id", lastId);
                    if (dlDb) fd.append("download_db", "1");

                    fetch(ajaxurl, { method: "POST", body: fd, credentials: "same-origin" })
                        .then(function(r) { return r.json(); })
                        .then(function(res) {
                            if (!res || !res.success) {
                                txt.textContent = "Error: " + (res && res.data ? res.data : "Fallo al reclasificar");
                                syncDcBtn.disabled = false;
                                return;
                            }
                            var d = res.data;
                            doneCount += (d.processed || 0);
                            var pct = d.total > 0 ? Math.min(100, Math.max(10, Math.round((doneCount / d.total) * 100))) : 100;
                            bar.style.width = pct + "%";
                            pctEl.textContent = pct + "%";
                            txt.textContent = "Reclasificando visitas por CIDR: " + doneCount.toLocaleString() + " / " + (d.total || doneCount).toLocaleString() + "...";

                            if (!d.done) {
                                stepReclassify(d.last_id, false);
                            } else {
                                txt.textContent = "¡Base de datos Datacenter actualizada y visitas reclasificadas! Recargando...";
                                setTimeout(function(){ window.location.reload(); }, 900);
                            }
                        })
                        .catch(function() {
                            setTimeout(function(){ stepReclassify(lastId, false); }, 1500);
                        });
                }
                stepReclassify(0, false);
            });
        }
                function startVisitsImport(src, lbl, startOffset, startLastId, startImported, knownTotal, isReset) {
            document.querySelectorAll(".bap-ajax-import-visits").forEach(function(b){ b.disabled = true; });
            var resBanner = document.getElementById("bap-resume-import-banner");
            if (resBanner) resBanner.style.display = "none";
            box.style.display = "block";
            var totalImported = startImported || 0;
            var curTotal = knownTotal || 0;

            function runStep(offset, lastId, firstCall) {
                var fd = new FormData();
                fd.append("action", "bap_import_visits_step");
                fd.append("nonce", nonce);
                fd.append("source", src);
                fd.append("offset", offset);
                fd.append("last_id", lastId);
                fd.append("prev_imported", totalImported);
                fd.append("known_total", curTotal);
                if (firstCall && isReset) fd.append("reset", "1");

                fetch(ajaxurl, { method: "POST", body: fd, credentials: "same-origin" })
                    .then(function(r) { return r.json(); })
                    .then(function(res) {
                        if (!res || !res.success) {
                            txt.textContent = "Error: " + (res && res.data ? res.data : "Fallo en el lote (recarga y pulsa Continuar importación)");
                            document.querySelectorAll(".bap-ajax-import-visits").forEach(function(b){ b.disabled = false; });
                            return;
                        }
                        var d = res.data;
                        totalImported = d.total_imp || (totalImported + (d.imported || 0));
                        curTotal = d.total || curTotal;
                        var pct = curTotal > 0 ? Math.min(100, Math.round((d.next_offset / curTotal) * 100)) : 100;
                        bar.style.width = pct + "%";
                        pctEl.textContent = pct + "%";
                        txt.textContent = "Importando " + lbl + ": " + totalImported.toLocaleString() + " registros migrados (" + d.next_offset.toLocaleString() + " / " + curTotal.toLocaleString() + ")...";

                        if (!d.done) {
                            runStep(d.next_offset, d.last_id || 0, false);
                        } else {
                            txt.textContent = "¡Migración completada! Total importado: " + totalImported.toLocaleString() + " registros. Recargando...";
                            setTimeout(function(){ window.location.reload(); }, 1000);
                        }
                    })
                    .catch(function() {
                        txt.textContent = "Reintentando lote en offset " + offset.toLocaleString() + "...";
                        setTimeout(function(){ runStep(offset, lastId, false); }, 1500);
                    });
            }
            runStep(startOffset || 0, startLastId || 0, true);
        }

        var autoDetBtn = document.getElementById("bap-btn-autodetect-nsp");
        if (autoDetBtn) {
            autoDetBtn.addEventListener("click", function() {
                autoDetBtn.disabled = true;
                autoDetBtn.textContent = "Calculando punto de corte...";
                var fd = new FormData();
                fd.append("action", "bap_autodetect_nsp_resume");
                fd.append("nonce", nonce);
                fetch(ajaxurl, { method: "POST", body: fd, credentials: "same-origin" })
                    .then(function(r) { return r.json(); })
                    .then(function(res) {
                        if (!res || !res.success) {
                            alert(res && res.data ? res.data : "No se pudo detectar el punto anterior.");
                            autoDetBtn.disabled = false;
                            autoDetBtn.textContent = "Continuar importación previa";
                            return;
                        }
                        var d = res.data;
                        startVisitsImport("newstatpress", "NewStatPress", d.offset, d.last_id, d.imported, d.total, false);
                    })
                    .catch(function() {
                        autoDetBtn.disabled = false;
                        autoDetBtn.textContent = "Continuar importación previa";
                    });
            });
        }

        var resumeBtn = document.getElementById("bap-btn-resume-import");
        if (resumeBtn) {
            resumeBtn.addEventListener("click", function() {
                startVisitsImport(
                    resumeBtn.getAttribute("data-source"),
                    resumeBtn.getAttribute("data-label"),
                    parseInt(resumeBtn.getAttribute("data-offset") || "0", 10),
                    parseInt(resumeBtn.getAttribute("data-last-id") || "0", 10),
                    parseInt(resumeBtn.getAttribute("data-imported") || "0", 10),
                    parseInt(resumeBtn.getAttribute("data-total") || "0", 10),
                    false
                );
            });
        }

        var discardBtn = document.getElementById("bap-btn-discard-import");
        if (discardBtn) {
            discardBtn.addEventListener("click", function() {
                if (!confirm("¿Descartar el progreso guardado de la importación?")) return;
                var fd = new FormData();
                fd.append("action", "bap_discard_visits_import");
                fd.append("nonce", nonce);
                fetch(ajaxurl, { method: "POST", body: fd, credentials: "same-origin" })
                    .then(function(){ var b = document.getElementById("bap-resume-import-banner"); if (b) b.remove(); });
            });
        }

        document.querySelectorAll(".bap-ajax-import-visits").forEach(function(btn) {
            btn.addEventListener("click", function() {
                var src = btn.getAttribute("data-source");
                var lbl = btn.getAttribute("data-label");
                if (!confirm("¿Iniciar la migración por lotes desde " + lbl + " desde el principio?")) return;
                startVisitsImport(src, lbl, 0, 0, 0, 0, true);
            });
        });
    });
    });
    </script>
    <style>
    .bap-vis-hero-grid { display: grid; grid-template-columns: 260px minmax(0, 1.15fr) minmax(0, 1fr); gap: 16px; margin: 16px 0; align-items: stretch; }
    .bap-vis-hero-grid .card { min-width: 0 !important; max-width: none !important; width: auto !important; box-sizing: border-box; }
    .bap-vis-top3-grid { display: grid; grid-template-columns: minmax(260px, 0.9fr) minmax(0, 1.4fr); gap: 16px; margin: 0 0 18px 0; align-items: stretch; }
    .bap-vis-top3-grid .card { min-width: 0 !important; max-width: none !important; width: auto !important; margin: 0 !important; box-sizing: border-box; }
    @media (max-width: 1150px) {
        .bap-vis-hero-grid { grid-template-columns: 1fr; }
        .bap-vis-top3-grid { grid-template-columns: 1fr; }
    }
    </style>

    <div class="bap-vis-hero-grid">
        <div style="display:flex;flex-direction:column;gap:12px;">
            <div class="card" style="padding:12px 15px;margin:0;flex:1;display:flex;flex-direction:column;justify-content:center;">
                <div style="display:flex;justify-content:space-between;align-items:baseline;">
                    <div>
                        <div style="font-size:12px;font-weight:600;color:#8c8f94;margin-bottom:2px;">Total Visitas</div>
                        <div style="font-size:26px;font-weight:800;color:#00a32a;line-height:1.1;"><?php echo number_format_i18n( $total_vis ); ?></div>
                    </div>
                    <div style="text-align:right;">
                        <div style="font-size:11px;color:#8c8f94;">IPs Únicas</div>
                        <div style="font-size:17px;font-weight:700;color:#2271b1;"><?php echo number_format_i18n( $unique_vis ); ?></div>
                    </div>
                </div>
            </div>

            <div class="card" style="padding:12px 15px;margin:0;flex:1;display:flex;flex-direction:column;justify-content:center;">
                <div style="font-size:12px;font-weight:600;color:#8c8f94;margin-bottom:2px;">Visitas (Últimas 24h)</div>
                <div style="font-size:24px;font-weight:800;color:#38bdf8;line-height:1.1;"><?php echo number_format_i18n( $vis_24h ); ?></div>
            </div>

            <div class="card" style="padding:11px 15px;margin:0;flex:1;display:flex;flex-direction:column;justify-content:center;">
                <div style="display:flex;justify-content:space-between;align-items:center;font-size:12px;margin-bottom:5px;">
                    <span style="color:#8c8f94;">Sesiones (30m):</span>
                    <strong style="font-size:14px;color:#a855f7;"><?php echo number_format_i18n( (int) $session_metrics['sessions'] ); ?></strong>
                </div>
                <div style="display:flex;justify-content:space-between;align-items:center;font-size:12px;border-top:1px solid rgba(148,163,184,0.2);padding-top:5px;">
                    <span>Págs/Sesión: <strong><?php echo esc_html( number_format_i18n( (float) $session_metrics['pages_per_session'], 2 ) ); ?></strong></span>
                    <span>Rebote: <strong style="color:<?php echo $session_metrics['bounce_rate'] >= 75 ? '#d97706' : '#00a32a'; ?>;"><?php echo esc_html( $session_metrics['bounce_rate'] ); ?>%</strong></span>
                </div>
            </div>
        </div>

        <?php bap_render_visits_compact_charts( $table, $extra_where ); ?>
    </div>

    <div class="bap-vis-top3-grid">
        <div class="card" style="padding:14px 16px;">
            <h3 style="margin:0 0 10px 0;font-size:14px;">Top ASNs / Operadores</h3>
            <?php if ( empty( $top_asns ) ) : ?><p class="description">Sin datos.</p><?php else : ?>
                <ul style="margin:0;padding:0;list-style:none;">
                    <?php foreach ( $top_asns as $ta ) : ?>
                        <li style="margin-bottom:5px;font-size:12px;word-break:break-word;">
                            <strong><?php echo esc_html( $ta->asn ); ?></strong>: <?php echo number_format_i18n( (int) $ta->total ); ?>
                        </li>
                    <?php endforeach; ?>
                </ul>
            <?php endif; ?>
        </div>

        <div class="card" style="padding:14px 16px;">
            <h3 style="margin:0 0 10px 0;font-size:14px;">Top Páginas Visitadas</h3>
            <?php if ( empty( $top_uris ) ) : ?><p class="description">Sin datos.</p><?php else : ?>
                <ul style="margin:0;padding:0;list-style:none;">
                    <?php foreach ( $top_uris as $tu ) : ?>
                        <li style="margin-bottom:5px;font-size:12px;word-break:break-all;">
                            <code><?php echo esc_html( $tu->request_uri ); ?></code>: <strong><?php echo number_format_i18n( (int) $tu->total ); ?></strong>
                        </li>
                    <?php endforeach; ?>
                </ul>
            <?php endif; ?>
        </div>
    </div>

    <div class="card" style="padding:16px 18px;margin:0 0 18px 0;max-width:none;">
        <div style="display:flex;justify-content:space-between;align-items:center;margin-bottom:12px;flex-wrap:wrap;gap:8px;">
            <h3 style="margin:0;font-size:15px;">Estadisticas de Visitas por Pais (Top 15)</h3>
            <span style="font-size:12px;color:#8c8f94;">Total paises mostrados: <strong><?php echo count( $country_stats ); ?></strong></span>
        </div>
        <?php if ( empty( $country_stats ) || $total_vis <= 0 ) : ?>
            <p class="description">Sin datos de paises para el filtro seleccionado.</p>
        <?php else :
            $c_palette = [ '#00a32a', '#2271b1', '#38bdf8', '#d97706', '#8b5cf6', '#10b981' ];
            $sub_url   = admin_url( 'admin.php?page=bap-admin-estadisticas&subtab=' . ( 'dc' === $default_net ? 'bots' : 'visitas' ) );
        ?>
            <div style="overflow-x:auto;">
                <table class="widefat striped">
                    <thead>
                        <tr>
                            <th style="width:240px;">Pais</th>
                            <th style="width:110px;">Visitas</th>
                            <th style="width:110px;">IPs Unicas</th>
                            <th style="width:90px;">Cuota</th>
                            <th>Distribucion</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ( $country_stats as $idx => $cs ) :
                            $cc_raw = (string) ( $cs['country_code'] ?? '' );
                            $cnt    = (int) ( $cs['total'] ?? 0 );
                            $uniq   = (int) ( $cs['unique_ips'] ?? 0 );
                            $share  = round( ( $cnt / $total_vis ) * 100, 1 );
                            $bar_w  = max( 3, min( 100, $share ) );
                            $color  = $c_palette[ $idx % count( $c_palette ) ];
                            $label  = function_exists( 'bap_format_visit_country_name' ) ? bap_format_visit_country_name( $cc_raw ) : $cc_raw;
                            $f_link = add_query_arg( [ 'v_range' => $range, 'v_net' => $net_filter, 'v_q' => $cc_raw ], $sub_url );
                        ?>
                            <tr>
                                <td>
                                    <a href="<?php echo esc_url( $f_link ); ?>" style="text-decoration:none;font-weight:600;" title="Filtrar visitas de este pais">
                                        <?php echo esc_html( $label ); ?>
                                    </a>
                                </td>
                                <td><strong><?php echo number_format_i18n( $cnt ); ?></strong></td>
                                <td><?php echo number_format_i18n( $uniq ); ?></td>
                                <td><strong><?php echo esc_html( $share ); ?>%</strong></td>
                                <td>
                                    <div style="width:100%;height:9px;background:#e5e7eb;border-radius:4px;overflow:hidden;">
                                        <div style="width:<?php echo esc_attr( $bar_w ); ?>%;height:100%;background:<?php echo esc_attr( $color ); ?>;border-radius:4px;"></div>
                                    </div>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        <?php endif; ?>
    </div>

    <?php bap_render_visits_analytics_cards( $analytics_data ); ?>

    <h2 style="margin:18px 0 10px 0;"><?php echo esc_html( 'dc' === $default_net ? 'Últimas 100 visitas de Datacenters / Cloud / Bots' : 'Últimas 100 visitas de ISPs Domésticos' ); ?></h2>
    <div style="overflow-x:auto;">
        <table class="widefat striped">
            <thead>
                <tr>
                    <th style="width:145px;">Fecha y Hora</th>
                    <th style="width:135px;">Direccion IP</th>
                    <th style="width:65px;">Pais</th>
                    <th>ASN / Proveedor</th>
                    <th>Pagina Visitada</th>
                    <th>Origen (Referer)</th>
                    <th>Navegador / User-Agent</th>
                </tr>
            </thead>
            <tbody>
                <?php if ( empty( $rows ) ) : ?>
                    <tr><td colspan="7">No hay visitas normales registradas todavia.</td></tr>
                <?php else : ?>
                    <?php foreach ( $rows as $r ) : ?>
                        <tr>
                            <td><code><?php echo esc_html( $r->created_at ); ?></code></td>
                            <td><code><?php echo esc_html( $r->ip_address ); ?></code></td>
                            <td><strong><?php echo esc_html( $r->country_code ); ?></strong></td>
                            <td><small><?php echo esc_html( $r->asn ?: 'N/D' ); ?></small></td>
                            <td style="word-break:break-word;"><code><?php echo esc_html( $r->request_uri ); ?></code></td>
                            <td style="word-break:break-all;"><small><?php echo '' !== trim( (string) $r->referer ) ? esc_html( wp_parse_url( $r->referer, PHP_URL_HOST ) ?: $r->referer ) : '<span style="color:#8c8f94;">Directo</span>'; ?></small></td>
                            <td><small style="color:#50575e;"><?php echo esc_html( mb_substr( (string) $r->user_agent, 0, 95 ) ?: 'No registrado' ); ?></small></td>
                        </tr>
                    <?php endforeach; ?>
                <?php endif; ?>
            </tbody>
        </table>
    </div>
    <?php
}

add_action( 'wp_ajax_bap_reclassify_visits_step', function() {
    if ( ! current_user_can( 'manage_options' ) || ! check_ajax_referer( 'bap_visits_action', 'nonce', false ) ) {
        wp_send_json_error( 'No autorizado.' );
    }
    global $wpdb;
    $table  = bap_get_visits_table_name();
    $last_id = max( 0, (int) ( $_POST['last_id'] ?? 0 ) );

    if ( 0 === $last_id ) { $col_chk = $wpdb->get_var( "SHOW COLUMNS FROM `{$table}` LIKE 'is_dc'" ); if ( ! $col_chk ) { $wpdb->query( "ALTER TABLE `{$table}` ADD COLUMN `is_dc` tinyint(1) NOT NULL DEFAULT 0 AFTER `asn`, ADD KEY `idx_is_dc` (`is_dc`)" ); } }
    if ( 0 === $last_id && ! empty( $_POST['download_db'] ) ) {
        $dl = bap_download_dc_cidrs_database();
        if ( is_wp_error( $dl ) ) {
            wp_send_json_error( $dl->get_error_message() );
        }
    }

    $total = (int) $wpdb->get_var( "SELECT COUNT(*) FROM `{$table}`" );
    $rows  = $wpdb->get_results(
        $wpdb->prepare( "SELECT id, ip_address, asn, is_dc FROM `{$table}` WHERE id > %d ORDER BY id ASC LIMIT 2500", $last_id ),
        ARRAY_A
    );

    if ( empty( $rows ) ) {
        wp_send_json_success( [ 'done' => true, 'last_id' => $last_id, 'processed' => 0, 'total' => $total ] );
    }

    $dc_ids  = [];
    $isp_ids = [];
    $max_id  = $last_id;

    foreach ( $rows as $r ) {
        $id     = (int) $r['id'];
        $max_id = max( $max_id, $id );
        $is_dc  = bap_is_ip_datacenter_or_cloud( (string) $r['ip_address'], (string) $r['asn'] ) ? 1 : 0;
        if ( $is_dc !== (int) $r['is_dc'] ) {
            if ( 1 === $is_dc ) {
                $dc_ids[] = $id;
            } else {
                $isp_ids[] = $id;
            }
        }
    }

    if ( ! empty( $dc_ids ) ) {
        $wpdb->query( "UPDATE `{$table}` SET is_dc = 1 WHERE id IN (" . implode( ',', $dc_ids ) . ')' );
    }
    if ( ! empty( $isp_ids ) ) {
        $wpdb->query( "UPDATE `{$table}` SET is_dc = 0 WHERE id IN (" . implode( ',', $isp_ids ) . ')' );
    }

    wp_send_json_success( [
        'done'      => ( count( $rows ) < 2500 ),
        'last_id'   => $max_id,
        'processed' => count( $rows ),
        'total'     => $total,
    ] );
} );