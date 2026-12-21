<?php
if ( ! defined( 'ABSPATH' ) ) { exit; }
$pending_imp = function_exists( 'bap_get_visits_import_state' ) ? bap_get_visits_import_state() : null;
echo wp_kses_post( $notice );
?>
<div style="display:flex;justify-content:space-between;align-items:center;margin:12px 0;padding:12px 14px;background:#fff;border:1px solid #c3c4c7;border-radius:4px;flex-wrap:wrap;gap:12px;">
    <form method="post" style="display:flex;align-items:center;gap:12px;margin:0;flex-wrap:wrap;">
        <?php wp_nonce_field( 'bap_visits_action' ); ?>
        <label><input type="checkbox" name="bap_track_normal_visits" value="1" <?php checked( $tracking_on ); ?> /> <strong>Registrar visitas</strong></label>
        <label><input type="checkbox" name="bap_visits_exclude_seo" value="1" <?php checked( $excl_seo_on ); ?> /> Excluir bots SEO (Googlebot/Bingbot)</label>
        <button type="submit" name="bap_toggle_visits_tracking" class="button button-primary">Guardar</button>
        <button type="submit" name="bap_export_visits_csv" value="isp" class="button button-secondary">Exportar Visitas Normales (.csv.gz)</button>         <button type="submit" name="bap_export_visits_csv" value="dc" class="button button-secondary">Exportar Bots / Cloud (.csv.gz)</button>
        <button type="button" id="bap-btn-sync-dc-db" class="button button-secondary">Reclasificar historial (DB local)</button>
        <label style="font-size:12px;">Lote:
            <select id="bap-import-batch-size" style="font-weight:600;">
                <option value="2500">2.500 / lote</option>
                <option value="5000">5.000 / lote</option>
                <option value="10000">10.000 / lote (Dedicado)</option>
                <option value="23000">23.000 / lote</option>
                <option value="24000" selected>24.000 / lote (Óptimo RAM)</option>
                <option value="25000">25.000 / lote (Rápido)</option>
                <option value="50000">50.000 / lote (Máximo)</option>
            </select>
        </label>
        <?php if ( function_exists( 'bap_find_newstatpress_table' ) && '' !== bap_find_newstatpress_table() ) : ?>
            <button type="button" class="button button-secondary bap-ajax-import-visits" data-source="newstatpress" data-label="NewStatPress">Importar de NewStatPress</button>
            <?php if ( ! is_array( $pending_imp ) && $any_rows_cnt > 0 ) : ?>
                <button type="button" id="bap-btn-autodetect-nsp" class="button button-secondary">Continuar importación previa</button>
            <?php endif; ?>
        <?php endif; ?>
        <?php if ( function_exists( 'bap_find_iawp_views_table' ) && '' !== bap_find_iawp_views_table() ) : ?>
            <button type="button" class="button button-secondary bap-ajax-import-visits" data-source="iawp" data-label="Independent Analytics">Importar de Independent Analytics</button>
        <?php endif; ?>
        <?php if ( $any_rows_cnt > 0 ) : ?>
            <button type="submit" name="bap_clear_normal_visits" class="button button-link-delete" onclick="return confirm('Vaciar historial de visitas normales?');">Vaciar</button>
        <?php endif; ?>
    </form>

    <form method="get" action="<?php echo esc_url( admin_url( 'admin.php' ) ); ?>" style="display:flex;align-items:center;gap:8px;margin:0;flex-wrap:wrap;">
        <input type="hidden" name="page" value="bap-admin-estadisticas" />
        <input type="hidden" name="subtab" value="<?php echo esc_attr( 'dc' === $default_net ? 'bots' : 'visitas' ); ?>" />
        <select name="v_range" onchange="this.form.submit();" style="font-weight:600;">
            <option value="today" <?php selected( $range, 'today' ); ?>>Hoy</option>
            <option value="7d" <?php selected( $range, '7d' ); ?>>Últimos 7 días</option>
            <option value="14d" <?php selected( $range, '14d' ); ?>>Últimas 2 semanas</option>
            <option value="30d" <?php selected( $range, '30d' ); ?>>Últimos 30 días</option>
            <option value="3m" <?php selected( $range, '3m' ); ?>>Últimos 3 meses</option>
            <option value="6m" <?php selected( $range, '6m' ); ?>>Últimos 6 meses</option>
            <option value="1y" <?php selected( $range, '1y' ); ?>>Último 1 año</option>
            <option value="2y" <?php selected( $range, '2y' ); ?>>Últimos 2 años</option>
            <option value="3y" <?php selected( $range, '3y' ); ?>>Últimos 3 años</option>
            <option value="5y" <?php selected( $range, '5y' ); ?>>Últimos 5 años</option>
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

<?php if ( is_array( $pending_imp ) ) :
    $p_src = (string) ( $pending_imp['source'] ?? 'newstatpress' );
    $p_lbl = ( 'newstatpress' === $p_src ) ? 'NewStatPress' : 'Independent Analytics';
    $p_off = (int) ( $pending_imp['offset'] ?? 0 );
    $p_lid = (int) ( $pending_imp['last_id'] ?? 0 );
    $p_imp = (int) ( $pending_imp['imported'] ?? 0 );
    $p_tot = max( 1, (int) ( $pending_imp['total'] ?? 1 ) );
    $p_pct = min( 99, round( ( $p_off / $p_tot ) * 100, 1 ) );
?>
    <div id="bap-resume-import-banner" class="notice notice-warning" style="margin:12px 0;padding:12px 16px;display:flex;justify-content:space-between;align-items:center;flex-wrap:wrap;gap:12px;">
        <div><strong>Importación de <?php echo esc_html( $p_lbl ); ?> interrumpida (<?php echo esc_html( $p_pct ); ?>%):</strong> Procesados <strong><?php echo number_format_i18n( $p_off ); ?></strong> de <strong><?php echo number_format_i18n( $p_tot ); ?></strong> registros (<?php echo number_format_i18n( $p_imp ); ?> importados).</div>
        <div style="display:flex;gap:8px;align-items:center;">
            <button type="button" id="bap-btn-resume-import" class="button button-primary" data-source="<?php echo esc_attr( $p_src ); ?>" data-label="<?php echo esc_attr( $p_lbl ); ?>" data-offset="<?php echo (int) $p_off; ?>" data-last-id="<?php echo (int) $p_lid; ?>" data-imported="<?php echo (int) $p_imp; ?>" data-total="<?php echo (int) $p_tot; ?>">&#9654; Continuar importación</button>
            <button type="button" id="bap-btn-discard-import" class="button button-secondary">Descartar</button>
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
<?php
require plugin_dir_path( __FILE__ ) . 'normal-visits-js.php';
require plugin_dir_path( __FILE__ ) . 'normal-visits-tables.php';
