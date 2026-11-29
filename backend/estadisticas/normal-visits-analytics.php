<?php
if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

function bap_parse_visit_ua_info( $ua ) {
    $ua_s = (string) $ua;
    if ( '' === trim( $ua_s ) ) {
        return [ 'device' => 'Desconocido', 'browser' => 'Desconocido', 'os' => 'Desconocido' ];
    }

    // Dispositivo
    if ( preg_match( '/ipad|tablet|playbook|silk|(android(?!.*mobi))/i', $ua_s ) ) {
        $device = 'Tablet';
    } elseif ( preg_match( '/mobile|iphone|ipod|android.*mobi|windows phone|blackberry/i', $ua_s ) ) {
        $device = 'Móvil';
    } else {
        $device = 'Escritorio';
    }

    // Navegador
    if ( preg_match( '/Edg\//i', $ua_s ) ) {
        $browser = 'Edge';
    } elseif ( preg_match( '/OPR\/|Opera/i', $ua_s ) ) {
        $browser = 'Opera';
    } elseif ( preg_match( '/Firefox\//i', $ua_s ) ) {
        $browser = 'Firefox';
    } elseif ( preg_match( '/Chrome\//i', $ua_s ) && ! preg_match( '/Chromium/i', $ua_s ) ) {
        $browser = 'Chrome';
    } elseif ( preg_match( '/Safari\//i', $ua_s ) && ! preg_match( '/Chrome|Chromium/i', $ua_s ) ) {
        $browser = 'Safari';
    } else {
        $browser = 'Otros';
    }

    // Sistema Operativo
    if ( preg_match( '/Windows NT/i', $ua_s ) ) {
        $os = 'Windows';
    } elseif ( preg_match( '/Android/i', $ua_s ) ) {
        $os = 'Android';
    } elseif ( preg_match( '/iPhone|iPad|iPod/i', $ua_s ) ) {
        $os = 'iOS / iPadOS';
    } elseif ( preg_match( '/Mac OS X|Macintosh/i', $ua_s ) ) {
        $os = 'macOS';
    } elseif ( preg_match( '/Linux/i', $ua_s ) ) {
        $os = 'Linux';
    } else {
        $os = 'Otros';
    }

    return [ 'device' => $device, 'browser' => $browser, 'os' => $os ];
}

function bap_classify_visit_referer( $referer, $site_host ) {
    $ref = trim( (string) $referer );
    if ( '' === $ref ) {
        return [ 'channel' => 'Directo', 'domain' => '(Entrada directa)' ];
    }
    $host = strtolower( (string) wp_parse_url( $ref, PHP_URL_HOST ) );
    $host = preg_replace( '/^www\./', '', $host );
    if ( '' === $host || $host === $site_host ) {
        return [ 'channel' => 'Directo / Interno', 'domain' => '(Navegación interna / directa)' ];
    }
    if ( preg_match( '/(?:google\.|bing\.|duckduckgo\.|yahoo\.|ecosia\.|yandex\.|baidu\.|brave\.com)/i', $host ) ) {
        return [ 'channel' => 'Buscadores', 'domain' => $host ];
    }
    if ( preg_match( '/(?:t\.co|twitter\.com|x\.com|facebook\.com|fb\.com|instagram\.com|youtube\.com|youtu\.be|discord\.com|discordapp\.com|reddit\.com|tiktok\.com|linkedin\.com|telegram\.org|t\.me)/i', $host ) ) {
        return [ 'channel' => 'Redes Sociales', 'domain' => $host ];
    }
    return [ 'channel' => 'Webs Externas', 'domain' => $host ];
}

function bap_build_visits_analytics_breakdown( $table, $where_sql, array $params ) {
    global $wpdb;
    $sql  = "SELECT request_uri, referer, user_agent FROM `{$table}` {$where_sql} ORDER BY id DESC LIMIT 3000";
    $rows = ! empty( $params ) ? $wpdb->get_results( $wpdb->prepare( $sql, $params ), ARRAY_A ) : $wpdb->get_results( $sql, ARRAY_A );

    $site_host = preg_replace( '/^www\./', '', strtolower( (string) wp_parse_url( home_url(), PHP_URL_HOST ) ) );
    $channels  = [];
    $domains   = [];
    $utms      = [];
    $devices   = [];
    $browsers  = [];
    $oses      = [];

    foreach ( (array) $rows as $r ) {
        $ref_info = bap_classify_visit_referer( $r['referer'] ?? '', $site_host );
        $channels[ $ref_info['channel'] ] = ( $channels[ $ref_info['channel'] ] ?? 0 ) + 1;
        if ( 0 !== strpos( $ref_info['domain'], '(' ) ) {
            $domains[ $ref_info['domain'] ] = ( $domains[ $ref_info['domain'] ] ?? 0 ) + 1;
        }

        $ua_info = bap_parse_visit_ua_info( $r['user_agent'] ?? '' );
        $devices[ $ua_info['device'] ]   = ( $devices[ $ua_info['device'] ] ?? 0 ) + 1;
        $browsers[ $ua_info['browser'] ] = ( $browsers[ $ua_info['browser'] ] ?? 0 ) + 1;
        $oses[ $ua_info['os'] ]           = ( $oses[ $ua_info['os'] ] ?? 0 ) + 1;

        $q_str = (string) wp_parse_url( (string) ( $r['request_uri'] ?? '' ), PHP_URL_QUERY );
        if ( '' !== $q_str && false !== stripos( $q_str, 'utm_' ) ) {
            parse_str( $q_str, $q_vars );
            $src = sanitize_text_field( (string) ( $q_vars['utm_source'] ?? '' ) );
            $med = sanitize_text_field( (string) ( $q_vars['utm_medium'] ?? '' ) );
            $cmp = sanitize_text_field( (string) ( $q_vars['utm_campaign'] ?? '' ) );
            if ( '' !== $src || '' !== $cmp ) {
                $lbl          = trim( ( $src ?: 'sin_source' ) . ( '' !== $med ? ' / ' . $med : '' ) . ( '' !== $cmp ? ' (' . $cmp . ')' : '' ) );
                $utms[ $lbl ] = ( $utms[ $lbl ] ?? 0 ) + 1;
            }
        }
    }

    arsort( $channels );
    arsort( $domains );
    arsort( $utms );
    arsort( $devices );
    arsort( $browsers );
    arsort( $oses );

    return [
        'sample'   => count( (array) $rows ),
        'channels' => array_slice( $channels, 0, 5, true ),
        'domains'  => array_slice( $domains, 0, 5, true ),
        'utms'     => array_slice( $utms, 0, 5, true ),
        'devices'  => array_slice( $devices, 0, 5, true ),
        'browsers' => array_slice( $browsers, 0, 5, true ),
        'oses'     => array_slice( $oses, 0, 5, true ),
    ];
}
function bap_render_visits_mini_bar_card( $title, array $items, $total, $empty_msg, $palette ) {
    ?>
    <div class="card" style="flex:1;min-width:260px;margin:0;padding:15px 18px;">
        <h3 style="margin-top:0;margin-bottom:10px;font-size:14px;"><?php echo esc_html( $title ); ?></h3>
        <?php if ( empty( $items ) || $total <= 0 ) : ?>
            <p class="description"><?php echo esc_html( $empty_msg ); ?></p>
        <?php else : ?>
            <div style="display:flex;flex-direction:column;gap:8px;">
                <?php $i = 0; foreach ( $items as $lbl => $cnt ) :
                    $share = round( ( $cnt / $total ) * 100, 1 );
                    $bar_w = max( 4, min( 100, $share ) );
                    $color = $palette[ $i % count( $palette ) ];
                    $i++;
                ?>
                    <div>
                        <div style="display:flex;justify-content:space-between;font-size:12px;margin-bottom:2px;">
                            <strong style="overflow:hidden;text-overflow:ellipsis;white-space:nowrap;max-width:68%;" title="<?php echo esc_attr( $lbl ); ?>"><?php echo esc_html( $lbl ); ?></strong>
                            <span><?php echo number_format_i18n( $cnt ); ?> (<?php echo esc_html( $share ); ?>%)</span>
                        </div>
                        <div style="width:100%;height:7px;background:#f0f0f1;border-radius:4px;overflow:hidden;">
                            <div style="width:<?php echo esc_attr( $bar_w ); ?>%;height:100%;background:<?php echo esc_attr( $color ); ?>;border-radius:4px;"></div>
                        </div>
                    </div>
                <?php endforeach; ?>
            </div>
        <?php endif; ?>
    </div>
    <?php
}

function bap_render_visits_analytics_cards( array $data ) {
    $tot = max( 1, (int) $data['sample'] );
    $p1  = [ '#00a32a', '#2271b1', '#d97706', '#8b5cf6', '#646970' ];
    $p2  = [ '#38bdf8', '#10b981', '#f59e0b', '#ec4899', '#6366f1' ];
    ?>
    <div style="display:flex;gap:16px;margin:0 0 18px 0;flex-wrap:wrap;">
        <?php bap_render_visits_mini_bar_card( 'Canales de Adquisición', $data['channels'], $tot, 'Sin datos de tráfico todavía.', $p1 ); ?>
        <?php bap_render_visits_mini_bar_card( 'Dominios Referer (Top 5)', $data['domains'], $tot, 'Aún no hay visitas desde enlaces externos.', $p1 ); ?>
        <?php bap_render_visits_mini_bar_card( 'Campañas UTM (Top 5)', $data['utms'], $tot, 'Sin parámetros ?utm_source= detectados.', $p1 ); ?>
    </div>

    <div style="display:flex;gap:16px;margin:0 0 20px 0;flex-wrap:wrap;">
        <?php bap_render_visits_mini_bar_card( 'Dispositivos', $data['devices'], $tot, 'Sin datos de dispositivos.', $p2 ); ?>
        <?php bap_render_visits_mini_bar_card( 'Navegadores', $data['browsers'], $tot, 'Sin datos de navegadores.', $p2 ); ?>
        <?php bap_render_visits_mini_bar_card( 'Sistemas Operativos', $data['oses'], $tot, 'Sin datos de sistema operativo.', $p2 ); ?>
    </div>
    <?php
}
function bap_calculate_visits_session_metrics( $table, $where_sql, array $params ) {
    global $wpdb;
    $sql  = "SELECT ip_address, UNIX_TIMESTAMP(created_at) AS ts FROM `{$table}` {$where_sql} ORDER BY ip_address ASC, created_at ASC LIMIT 25000";
    $rows = ! empty( $params ) ? $wpdb->get_results( $wpdb->prepare( $sql, $params ), ARRAY_A ) : $wpdb->get_results( $sql, ARRAY_A );

    if ( empty( $rows ) ) {
        return [ 'sessions' => 0, 'pages_per_session' => 0.0, 'bounce_rate' => 0.0 ];
    }

    $sessions       = 0;
    $bounces        = 0;
    $total_pages    = 0;
    $prev_ip        = '';
    $prev_ts        = 0;
    $cur_sess_pages = 0;

    foreach ( $rows as $r ) {
        $ip = (string) ( $r['ip_address'] ?? '' );
        $ts = (int) ( $r['ts'] ?? 0 );

        if ( $ip !== $prev_ip || ( $ts - $prev_ts ) > 1800 ) {
            if ( $cur_sess_pages > 0 ) {
                $sessions++;
                $total_pages += $cur_sess_pages;
                if ( 1 === $cur_sess_pages ) {
                    $bounces++;
                }
            }
            $cur_sess_pages = 1;
        } else {
            $cur_sess_pages++;
        }

        $prev_ip = $ip;
        $prev_ts = $ts;
    }

    if ( $cur_sess_pages > 0 ) {
        $sessions++;
        $total_pages += $cur_sess_pages;
        if ( 1 === $cur_sess_pages ) {
            $bounces++;
        }
    }

    return [
        'sessions'          => $sessions,
        'pages_per_session' => $sessions > 0 ? round( $total_pages / $sessions, 2 ) : 0.0,
        'bounce_rate'       => $sessions > 0 ? round( ( $bounces / $sessions ) * 100, 1 ) : 0.0,
    ];
}
function bap_render_visits_compact_charts( $table, $extra_where ) {
    global $wpdb;

    // 1. Datos 14 días
    $since = gmdate( 'Y-m-d 00:00:00', strtotime( '-13 days' ) );
    $rows  = $wpdb->get_results(
        $wpdb->prepare(
            "SELECT DATE(created_at) AS day, COUNT(*) AS total FROM `{$table}` WHERE created_at >= %s{$extra_where} GROUP BY DATE(created_at) ORDER BY day ASC",
            $since
        ),
        ARRAY_A
    );
    $by_day = [];
    foreach ( (array) $rows as $r ) { $by_day[ $r['day'] ] = (int) $r['total']; }

    $days    = [];
    $max_day = 1;
    for ( $i = 13; $i >= 0; $i-- ) {
        $d   = gmdate( 'Y-m-d', strtotime( "-{$i} days" ) );
        $cnt = $by_day[ $d ] ?? 0;
        if ( $cnt > $max_day ) { $max_day = $cnt; }
        $days[] = [ 'date' => $d, 'label' => gmdate( 'd/m', strtotime( $d ) ), 'count' => $cnt ];
    }

    // 2. Datos por hora
    $h_rows = $wpdb->get_results( "SELECT HOUR(created_at) AS hr, COUNT(*) AS total FROM `{$table}` WHERE 1=1{$extra_where} GROUP BY HOUR(created_at)", ARRAY_A );
    $hours  = array_fill( 0, 24, 0 );
    foreach ( (array) $h_rows as $hr ) {
        $h = (int) $hr['hr'];
        if ( $h >= 0 && $h <= 23 ) { $hours[ $h ] = (int) $hr['total']; }
    }
    $max_hr  = max( 1, max( $hours ) );
    $peak_hr = array_search( max( $hours ), $hours, true );

    $w = 520; $h_svg = 150; $pad_x = 18; $pad_top = 16; $pad_bot = 22;
    $plot_w = $w - ( $pad_x * 2 ); $plot_h = $h_svg - $pad_top - $pad_bot;
    $pts = []; $coords = [];
    for ( $i = 0; $i < 24; $i++ ) {
        $x = round( $pad_x + ( $i / 23 ) * $plot_w, 1 );
        $y = round( $pad_top + $plot_h - ( ( $hours[ $i ] / $max_hr ) * $plot_h ), 1 );
        $pts[] = $x . ',' . $y;
        $coords[] = [ 'h' => $i, 'cnt' => $hours[ $i ], 'x' => $x, 'y' => $y ];
    }
    $line_pts = implode( ' ', $pts );
    $area_pts = $pad_x . ',' . ( $pad_top + $plot_h ) . ' ' . $line_pts . ' ' . ( $pad_x + $plot_w ) . ',' . ( $pad_top + $plot_h );
    $ns = 'http://' . 'www.w3.org/2000/svg';
    ?>
    <div class="card" style="padding:14px 16px;margin:0;display:flex;flex-direction:column;justify-content:space-between;min-width:0;">
        <h3 style="margin:0 0 10px 0;font-size:14px;">Evolución de visitas (Últimos 14 días)</h3>
        <div style="display:flex;align-items:flex-end;gap:4px;height:145px;padding:10px 4px 4px;border-bottom:1px solid #3c434a;background:rgba(0,0,0,0.18);border-radius:4px 4px 0 0;">
            <?php foreach ( $days as $item ) :
                $pct = $item['count'] > 0 ? max( 6, (int) round( ( $item['count'] / $max_day ) * 100 ) ) : 2;
                $bg  = $item['count'] > 0 ? '#2271b1' : '#3c434a';
            ?>
                <div style="flex:1;display:flex;flex-direction:column;align-items:center;height:100%;justify-content:flex-end;" title="<?php echo esc_attr( $item['date'] . ': ' . $item['count'] . ' visitas' ); ?>">
                    <?php if ( $item['count'] > 0 ) : ?>
                        <span style="font-size:9px;color:#cbd5e1;margin-bottom:2px;font-weight:700;"><?php echo (int) $item['count']; ?></span>
                    <?php endif; ?>
                    <div style="width:100%;max-width:22px;height:<?php echo (int) $pct; ?>%;background:<?php echo esc_attr( $bg ); ?>;border-radius:3px 3px 0 0;"></div>
                </div>
            <?php endforeach; ?>
        </div>
        <div style="display:flex;gap:4px;padding:4px 4px 0;">
            <?php foreach ( $days as $idx => $item ) : ?>
                <div style="flex:1;text-align:center;font-size:9px;color:#8c8f94;"><?php echo ( 0 === $idx % 2 || 13 === $idx ) ? esc_html( $item['label'] ) : ''; ?></div>
            <?php endforeach; ?>
        </div>
    </div>

    <div class="card" style="padding:14px 16px;margin:0;display:flex;flex-direction:column;justify-content:space-between;min-width:0;">
        <div style="display:flex;justify-content:space-between;align-items:center;margin-bottom:6px;flex-wrap:wrap;gap:6px;">
            <h3 style="margin:0;font-size:14px;">Distribución horaria (00:00 – 23:59)</h3>
            <?php if ( max( $hours ) > 0 ) : ?>
                <span style="font-size:11px;color:#8c8f94;">Punta: <strong style="color:#38bdf8;"><?php printf( '%02d:00h', (int) $peak_hr ); ?></strong> (<?php echo number_format_i18n( $hours[ $peak_hr ] ); ?>)</span>
            <?php endif; ?>
        </div>
        <svg viewBox="0 0 <?php echo (int) $w; ?> <?php echo (int) $h_svg; ?>" style="width:100%;height:165px;display:block;overflow:visible;" xmlns="<?php echo esc_attr( $ns ); ?>">
            <defs>
                <linearGradient id="bapVisHourGrad" x1="0" y1="0" x2="0" y2="1">
                    <stop offset="0%" stop-color="#00a32a" stop-opacity="0.35" />
                    <stop offset="100%" stop-color="#00a32a" stop-opacity="0.02" />
                </linearGradient>
            </defs>
            <line x1="<?php echo (int) $pad_x; ?>" y1="<?php echo (int) ( $pad_top + $plot_h ); ?>" x2="<?php echo (int) ( $pad_x + $plot_w ); ?>" y2="<?php echo (int) ( $pad_top + $plot_h ); ?>" stroke="#3c434a" stroke-width="1" />
            <line x1="<?php echo (int) $pad_x; ?>" y1="<?php echo (int) ( $pad_top + ( $plot_h / 2 ) ); ?>" x2="<?php echo (int) ( $pad_x + $plot_w ); ?>" y2="<?php echo (int) ( $pad_top + ( $plot_h / 2 ) ); ?>" stroke="#2c3338" stroke-dasharray="4 4" stroke-width="1" />
            <polygon points="<?php echo esc_attr( $area_pts ); ?>" fill="url(#bapVisHourGrad)" />
            <polyline fill="none" stroke="#4ade80" stroke-width="2.5" stroke-linejoin="round" stroke-linecap="round" points="<?php echo esc_attr( $line_pts ); ?>" />
            <?php foreach ( $coords as $c ) : ?>
                <g>
                    <title><?php printf( '%02d:00h — %s visitas', (int) $c['h'], number_format_i18n( $c['cnt'] ) ); ?></title>
                    <circle cx="<?php echo esc_attr( $c['x'] ); ?>" cy="<?php echo esc_attr( $c['y'] ); ?>" r="3.2" fill="<?php echo $c['cnt'] === max( $hours ) && $c['cnt'] > 0 ? '#38bdf8' : '#4ade80'; ?>" stroke="#0f172a" stroke-width="1.2" />
                    <?php if ( 0 === $c['h'] % 3 || 23 === $c['h'] ) : ?>
                        <text x="<?php echo esc_attr( $c['x'] ); ?>" y="<?php echo (int) ( $h_svg - 3 ); ?>" text-anchor="middle" fill="#8c8f94" font-size="9.5" font-family="sans-serif"><?php printf( '%02dh', (int) $c['h'] ); ?></text>
                    <?php endif; ?>
                </g>
            <?php endforeach; ?>
        </svg>
    </div>
    <?php
}

function bap_get_dc_cidrs_path() {
    return function_exists( 'bap_get_geo_storage_path' )
        ? bap_get_geo_storage_path( 'dc-cidrs.dat' )
        : WP_CONTENT_DIR . '/uploads/bap-geo/dc-cidrs.dat';
}

function bap_download_dc_cidrs_database() {
    $gh_raw  = 'https://' . implode( '.', [ 'raw', 'githubusercontent', 'com' ] ) . '/';
    $sources = [
        $gh_raw . 'X4BNet/lists_vpn/main/output/datacenter/ipv4.txt',
        $gh_raw . 'X4BNet/lists_vpn/main/output/vpn/ipv4.txt',
        $gh_raw . 'jhassine/server-ip-addresses/master/data/datacenters.txt',
    ];

    $tmp_all = wp_tempnam( 'bap_dc_all' );
    $out_fh  = @fopen( $tmp_all, 'wb' );
    if ( ! $out_fh ) {
        return new WP_Error( 'dc_tmp', 'No se pudo crear archivo temporal para rangos Datacenter.' );
    }

    $downloaded_any = false;
    foreach ( $sources as $url ) {
        $tmp_part = wp_tempnam( 'bap_dc_part' );
        $res      = wp_remote_get( $url, [ 'timeout' => 35, 'stream' => true, 'filename' => $tmp_part ] );
        if ( ! is_wp_error( $res ) && 200 === wp_remote_retrieve_response_code( $res ) && file_exists( $tmp_part ) ) {
            $in_fh = @fopen( $tmp_part, 'rb' );
            if ( $in_fh ) {
                while ( ( $line = fgets( $in_fh ) ) !== false ) {
                    fwrite( $out_fh, $line );
                }
                fclose( $in_fh );
                $downloaded_any = true;
            }
        }
        @unlink( $tmp_part );
    }
    fclose( $out_fh );

    if ( ! $downloaded_any ) {
        @unlink( $tmp_all );
        return new WP_Error( 'dc_dl_fail', 'No se pudieron descargar las listas CIDR de Datacenters/VPN.' );
    }

    $dest = bap_get_dc_cidrs_path();
    if ( function_exists( 'bap_parse_custom_db_to_stream' ) ) {
        $count = bap_parse_custom_db_to_stream( $tmp_all, $dest );
        @unlink( $tmp_all );
        if ( is_wp_error( $count ) ) {
            return $count;
        }
        update_option( 'bap_dc_cidrs_count', (int) $count, false );
        update_option( 'bap_dc_cidrs_updated', current_time( 'mysql' ), false );
        return (int) $count;
    }

    @unlink( $tmp_all );
    return new WP_Error( 'dc_parser', 'Parser CIDR no disponible.' );
}

function bap_load_dc_cidr_buckets() {
    static $buckets = null;
    if ( null !== $buckets ) {
        return $buckets;
    }
    $buckets = [];
    $path    = bap_get_dc_cidrs_path();
    if ( ! file_exists( $path ) ) {
        return $buckets;
    }
    $fh = @fopen( $path, 'rb' );
    if ( ! $fh ) {
        return $buckets;
    }
    while ( ( $line = fgets( $fh ) ) !== false ) {
        $cidr = trim( $line );
        if ( '' === $cidr ) {
            continue;
        }
        $prefix = strtok( $cidr, '.' );
        if ( false !== $prefix ) {
            $buckets[ $prefix ][] = $cidr;
        }
    }
    fclose( $fh );
    return $buckets;
}

function bap_is_ip_datacenter_or_cloud( $ip, $asn = '' ) {
    if ( filter_var( $ip, FILTER_VALIDATE_IP ) ) {
        if ( function_exists( 'bap_is_tor_exit_node' ) && bap_is_tor_exit_node( $ip ) ) {
            return true;
        }
        if ( function_exists( 'bap_is_in_firehol' ) && false !== bap_is_in_firehol( $ip ) ) {
            return true;
        }
        $buckets = bap_load_dc_cidr_buckets();
        if ( ! empty( $buckets ) && function_exists( 'bap_ip_matches_cidr' ) ) {
            $first_octet = strtok( $ip, '.' );
            if ( isset( $buckets[ $first_octet ] ) ) {
                foreach ( $buckets[ $first_octet ] as $cidr ) {
                    if ( bap_ip_matches_cidr( $ip, $cidr ) ) {
                        return true;
                    }
                }
            }
        }
    }
    return bap_is_datacenter_asn( $asn );
}
function bap_is_datacenter_asn( $asn ) {
    $asn_s = trim( (string) $asn );
    if ( '' === $asn_s || 'N/D' === $asn_s || 'Independent Analytics' === $asn_s ) {
        return false;
    }
    if ( preg_match( '/Telefonica|Telefónica|Movistar|Vodafone|Orange|Digi|Masmovil|MásMóvil|Jazztel|Yoigo|Euskaltel|R Cable|Telecable|Adamo|Finetwork|Pepephone|Lowi|Simyo|Comcast|Charter|Spectrum|AT&T|Verizon|T-Mobile|Cox|CenturyLink|Frontier|Optimum|Rogers|Bell Canada|Telus|Shaw|Virgin Media|British Telecom|Sky UK|TalkTalk|Deutsche Telekom|SFR|Bouygues|Free SAS|Proxad|Telecom Italia|Fastweb|Wind Tre|Iliad|Swisscom|KPN|Ziggo|Telenet|Proximus|MEO|NOS|Claro|Telmex|Uninet|Izzi|Totalplay|Megacable|Telecentro|Fibertel|Personal|VTR|Entel|Tigo|UNE|ETB|Cantv|Antel|Vivo|TIM Brasil|Turk Telekom|Turkcell|Maroc Telecom|Inwi|Etisalat|STC|NTT|KDDI|SoftBank|KT Corp|SK Broadband|LG Uplus|Chunghwa|Singtel|Telstra|Optus|Broadband|Cable|Mobile|Wireless|ADSL|FTTH|Consumer/i', $asn_s ) ) {
        return false;
    }
    return (bool) preg_match( '/Amazon|AWS|Hetzner|DigitalOcean|OVH|Google|Microsoft|Azure|Cloudflare|Linode|Akamai|Vultr|Choopa|Leaseweb|Contabo|Scaleway|Online SAS|Babbar|Facebook|Meta Platforms|ByteDance|Alibaba|Tencent|Oracle|Fast Zone|M247|Datacamp|CDN77|HostRoyale|TECHOFF|TechTies|Censys|Shodan|BinaryEdge|Stretchoid|Hostinger|IONOS|GoDaddy|Namecheap|Kimsufi|SoYouStart|Cogent|Hurricane Electric|PacketHub|Stark Industries|Selectel|TimeWeb|Beget|Aeza|Melbicom|VDSina|Netcup|Strato|InterServer|BuyVM|Frantech|Psychz|QuadraNet|ReliableSite|Serverius|WorldStream|Zenlayer|G-Core|Kamatera|UpCloud|Aruba|Rackspace|SoftLayer|IBM|Salesforce|Fastly|Bunny|Imperva|Incapsula|Sucuri|Zscaler|NordVPN|ExpressVPN|Proton|Mullvad|Surfshark|CyberGhost|IPVanish|Windscribe|SRV|Hosting|Datacenter|Data Center|Cloud|Server|VPS|Colocation|Dedicated|Pvt Ltd|Limited/i', $asn_s );
}