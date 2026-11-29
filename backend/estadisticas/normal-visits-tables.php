<?php
if ( ! defined( 'ABSPATH' ) ) { exit; }
?>
<style>
.bap-vis-hero-grid { display:grid; grid-template-columns:260px minmax(0,1.15fr) minmax(0,1fr); gap:16px; margin:16px 0; }
.bap-vis-hero-grid .card, .bap-vis-top3-grid .card { min-width:0!important; max-width:none!important; width:auto!important; margin:0!important; box-sizing:border-box; }
.bap-vis-top3-grid { display:grid; grid-template-columns:minmax(260px,0.9fr) minmax(0,1.4fr); gap:16px; margin:0 0 18px 0; }
@media (max-width:1150px) { .bap-vis-hero-grid, .bap-vis-top3-grid { grid-template-columns:1fr; } }
</style>

<div class="bap-vis-hero-grid">
    <div style="display:flex;flex-direction:column;gap:12px;">
        <div class="card" style="padding:12px 15px;flex:1;">
            <div style="display:flex;justify-content:space-between;align-items:baseline;">
                <div><div style="font-size:12px;color:#8c8f94;">Total Visitas</div><div style="font-size:26px;font-weight:800;color:#00a32a;"><?php echo number_format_i18n( $total_vis ); ?></div></div>
                <div style="text-align:right;"><div style="font-size:11px;color:#8c8f94;">IPs Únicas</div><div style="font-size:17px;font-weight:700;color:#2271b1;"><?php echo number_format_i18n( $unique_vis ); ?></div></div>
            </div>
        </div>
        <div class="card" style="padding:12px 15px;flex:1;">
            <div style="font-size:12px;color:#8c8f94;">Visitas (Últimas 24h)</div>
            <div style="font-size:24px;font-weight:800;color:#38bdf8;"><?php echo number_format_i18n( $vis_24h ); ?></div>
        </div>
        <div class="card" style="padding:11px 15px;flex:1;">
            <div style="display:flex;justify-content:space-between;font-size:12px;margin-bottom:5px;">
                <span style="color:#8c8f94;">Sesiones (30m):</span><strong style="font-size:14px;color:#a855f7;"><?php echo number_format_i18n( (int) $session_metrics['sessions'] ); ?></strong>
            </div>
            <div style="display:flex;justify-content:space-between;font-size:12px;border-top:1px solid rgba(148,163,184,0.2);padding-top:5px;">
                <span>Págs/Sesión: <strong><?php echo esc_html( number_format_i18n( (float) $session_metrics['pages_per_session'], 2 ) ); ?></strong></span>
                <span>Rebote: <strong><?php echo esc_html( $session_metrics['bounce_rate'] ); ?>%</strong></span>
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
                <?php foreach ( $top_asns as $ta ) : ?><li style="margin-bottom:5px;font-size:12px;"><strong><?php echo esc_html( $ta->asn ); ?></strong>: <?php echo number_format_i18n( (int) $ta->total ); ?></li><?php endforeach; ?>
            </ul>
        <?php endif; ?>
    </div>
    <div class="card" style="padding:14px 16px;">
        <h3 style="margin:0 0 10px 0;font-size:14px;">Top Páginas Visitadas</h3>
        <?php if ( empty( $top_uris ) ) : ?><p class="description">Sin datos.</p><?php else : ?>
            <ul style="margin:0;padding:0;list-style:none;">
                <?php foreach ( $top_uris as $tu ) : ?><li style="margin-bottom:5px;font-size:12px;word-break:break-all;"><code><?php echo esc_html( $tu->request_uri ); ?></code>: <strong><?php echo number_format_i18n( (int) $tu->total ); ?></strong></li><?php endforeach; ?>
            </ul>
        <?php endif; ?>
    </div>
</div>

<div class="card" style="padding:16px 18px;margin:0 0 18px 0;max-width:none;">
    <h3 style="margin:0 0 12px 0;font-size:15px;">Estadísticas de Visitas por País (Top 15)</h3>
    <?php if ( empty( $country_stats ) || $total_vis <= 0 ) : ?><p class="description">Sin datos.</p><?php else :
        $sub_url = admin_url( 'admin.php?page=bap-admin-estadisticas&subtab=' . ( 'dc' === $default_net ? 'bots' : 'visitas' ) );
    ?>
        <table class="widefat striped">
            <thead><tr><th style="width:240px;">País</th><th style="width:110px;">Visitas</th><th style="width:110px;">IPs Únicas</th><th style="width:90px;">Cuota</th><th>Distribución</th></tr></thead>
            <tbody>
                <?php foreach ( $country_stats as $cs ) :
                    $cc_raw = (string) ( $cs['country_code'] ?? '' );
                    $cnt    = (int) ( $cs['total'] ?? 0 );
                    $uniq   = (int) ( $cs['unique_ips'] ?? 0 );
                    $share  = round( ( $cnt / $total_vis ) * 100, 1 );
                    $bar_w  = max( 3, min( 100, $share ) );
                    $label  = function_exists( 'bap_format_visit_country_name' ) ? bap_format_visit_country_name( $cc_raw, true ) : esc_html( $cc_raw );
                    $f_link = add_query_arg( [ 'v_range' => $range, 'v_net' => $net_filter, 'v_q' => $cc_raw ], $sub_url );
                ?>
                    <tr>
                        <td><a href="<?php echo esc_url( $f_link ); ?>" style="text-decoration:none;font-weight:600;display:inline-flex;align-items:center;"><?php echo wp_kses_post( $label ); ?></a></td>
                        <td><strong><?php echo number_format_i18n( $cnt ); ?></strong></td>
                        <td><?php echo number_format_i18n( $uniq ); ?></td>
                        <td><strong><?php echo esc_html( $share ); ?>%</strong></td>
                        <td><div style="width:100%;height:9px;background:#e5e7eb;border-radius:4px;overflow:hidden;"><div style="width:<?php echo esc_attr( $bar_w ); ?>%;height:100%;background:#00a32a;border-radius:4px;"></div></div></td>
                    </tr>
                <?php endforeach; ?>
            </tbody>
        </table>
    <?php endif; ?>
</div>

<?php bap_render_visits_analytics_cards( $analytics_data ); ?>

<h2 style="margin:18px 0 10px 0;"><?php echo esc_html( 'dc' === $default_net ? 'Últimas 100 visitas de Datacenters / Cloud / Bots' : 'Últimas 100 visitas de ISPs Domésticos' ); ?></h2>
<table class="widefat striped">
    <thead><tr><th style="width:145px;">Fecha y Hora</th><th style="width:135px;">Direccion IP</th><th style="width:65px;">Pais</th><th>ASN / Proveedor</th><th>Pagina Visitada</th><th>Origen (Referer)</th><th>Navegador / User-Agent</th></tr></thead>
    <tbody>
        <?php if ( empty( $rows ) ) : ?><tr><td colspan="7">No hay visitas registradas.</td></tr><?php else : ?>
            <?php foreach ( $rows as $r ) : ?>
                <tr>
                    <td><code><?php echo esc_html( $r->created_at ); ?></code></td>
                    <td><code><?php echo esc_html( $r->ip_address ); ?></code></td>
                    <td><strong><?php echo esc_html( $r->country_code ); ?></strong></td>
                    <td><small><?php echo esc_html( $r->asn ?: 'N/D' ); ?></small></td>
                    <td style="word-break:break-word;"><code><?php echo esc_html( $r->request_uri ); ?></code></td>
                    <td><small><?php echo '' !== trim( (string) $r->referer ) ? esc_html( wp_parse_url( $r->referer, PHP_URL_HOST ) ?: $r->referer ) : 'Directo'; ?></small></td>
                    <td><small><?php echo esc_html( mb_substr( (string) $r->user_agent, 0, 95 ) ?: 'No registrado' ); ?></small></td>
                </tr>
            <?php endforeach; ?>
        <?php endif; ?>
    </tbody>
</table>
