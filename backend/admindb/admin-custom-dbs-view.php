<?php
if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

function bap_render_custom_dbs_section() {
    $dbs = bap_get_custom_dbs();
    ?>
    <div class="card" style="max-width:1180px;padding:18px 24px;margin-bottom:24px;">
        <h2 style="margin-top:0;">Bases de Datos Personalizadas (IPs / Rangos CIDR)</h2>
        <p class="description">Añade tus propias listas externas por <strong>URL</strong> (se actualizarán también con el cron automático) o sube archivos locales (<code>.txt</code>, <code>.netset</code>, <code>.csv</code>, <code>.json</code>, <code>.gz</code>) para bloquear amenazas o permitir redes de confianza.</p>

                <?php
        $presets_list  = function_exists( 'bap_get_custom_db_presets' ) ? bap_get_custom_db_presets() : [];
        $existing_urls = array_column( $dbs, 'url' );
        $all_installed = ! empty( $presets_list );
        foreach ( $presets_list as $p_cfg ) {
            if ( ! in_array( $p_cfg['url'], $existing_urls, true ) ) {
                $all_installed = false;
                break;
            }
        }
        ?>
        <div style="display:flex;gap:8px;flex-wrap:wrap;align-items:center;margin:10px 0 6px 0;">
            <strong style="font-size:12px;">Presets gratuitos en 1 clic:</strong>
            <?php foreach ( $presets_list as $pk => $pcfg ) :
                $is_added = in_array( $pcfg['url'], $existing_urls, true );
                $btn_css  = $is_added ? 'background:#00a32a;border-color:#008a20;color:#fff;font-weight:600;' : '';
            ?>
                <form method="post" style="display:inline;">
                    <?php wp_nonce_field( 'bap_db_action' ); ?>
                    <input type="hidden" name="bap_cdb_preset" value="<?php echo esc_attr( $pk ); ?>" />
                    <button type="submit" name="bap_add_custom_db_preset" class="button button-secondary button-small" style="<?php echo esc_attr( $btn_css ); ?>">
                        <?php echo $is_added ? '✓ ' : '+ '; ?><?php echo esc_html( $pcfg['label'] ); ?>
                    </button>
                </form>
            <?php endforeach; ?>
            <form method="post" style="display:inline;">
                <?php wp_nonce_field( 'bap_db_action' ); ?>
                <input type="hidden" name="bap_cdb_preset" value="all" />
                <button type="submit" name="bap_add_custom_db_preset" class="button button-small" style="<?php echo $all_installed ? 'background:#00a32a;border-color:#008a20;color:#fff;font-weight:600;' : 'background:#2271b1;border-color:#135e96;color:#fff;font-weight:600;'; ?>">
                    <?php echo $all_installed ? '✓ Todas las recomendables añadidas' : '+ Añadir todas las recomendables'; ?>
                </button>
            </form>
        </div>

        <form method="post" enctype="multipart/form-data" style="display:flex;gap:10px;flex-wrap:wrap;align-items:flex-end;background:#f6f7f7;padding:12px 14px;border:1px solid #dcdcde;border-radius:4px;margin:14px 0;">
            <?php wp_nonce_field( 'bap_db_action' ); ?>
            <div>
                <label style="display:block;font-weight:600;margin-bottom:4px;">Nombre de la lista</label>
                <input type="text" name="bap_cdb_name" placeholder="Ej. Cloudflare IPs o Spamhaus EDROP" style="width:210px;" required />
            </div>
            <div>
                <label style="display:block;font-weight:600;margin-bottom:4px;">URL remota (Opcional)</label>
                <input type="url" name="bap_cdb_url" placeholder="https://..." style="width:240px;" />
            </div>
            <div>
                <label style="display:block;font-weight:600;margin-bottom:4px;">O archivo manual</label>
                <input type="file" name="bap_cdb_file" accept=".txt,.netset,.csv,.json,.lst,.ipv4,.gz" style="width:200px;" />
            </div>
            <div>
                <label style="display:block;font-weight:600;margin-bottom:4px;">Acción</label>
                <select name="bap_cdb_action">
                    <option value="block">Bloquear coincidencia</option>
                    <option value="allow">Permitir (Lista Blanca)</option>
                </select>
            </div>
            <div>
                <label style="display:block;font-weight:600;margin-bottom:4px;">Ámbito</label>
                <select name="bap_cdb_scope">
                    <option value="both">Admin y Web</option>
                    <option value="admin">Solo Panel Admin</option>
                    <option value="web">Solo Web Pública</option>
                </select>
            </div>
            <div>
                <button type="submit" name="bap_add_custom_db" class="button button-primary">+ Añadir lista</button>
            </div>
        </form>

        <?php if ( ! empty( $dbs ) ) : ?>
            <table class="widefat striped" style="margin-top:12px;">
                <thead>
                    <tr>
                        <th>Nombre</th>
                        <th>Acción / Ámbito</th>
                        <th>Entradas</th>
                        <th>Última actualización</th>
                        <th>Acciones</th>
                    </tr>
                </thead>
                <tbody>
                    <?php foreach ( $dbs as $id => $db ) :
                        $active   = ( '1' === (string) ( $db['enabled'] ?? '1' ) );
                        $is_allow = ( 'allow' === ( $db['action'] ?? 'block' ) );
                        $scopes   = [ 'both' => 'Admin + Web', 'admin' => 'Solo Admin', 'web' => 'Solo Web' ];
                    ?>
                        <tr>
                            <td>
                                <strong><?php echo esc_html( $db['name'] ); ?></strong>
                                <?php if ( ! $active ) : ?><span style="color:#d63638;font-weight:600;"> [Pausada]</span><?php endif; ?>
                                <?php if ( ! empty( $db['url'] ) ) : ?><br><small style="color:#646970;"><code><?php echo esc_html( $db['url'] ); ?></code></small><?php endif; ?>
                            </td>
                            <td>                                 <form method="post" style="display:inline-flex;gap:5px;align-items:center;flex-wrap:wrap;margin:0;">                                     <?php wp_nonce_field( 'bap_db_action' ); ?>                                     <input type="hidden" name="bap_cdb_id" value="<?php echo esc_attr( $id ); ?>" />                                     <input type="hidden" name="bap_edit_custom_db_meta" value="1" />                                     <select name="bap_cdb_action" onchange="this.form.submit();" style="font-size:11px;font-weight:700;height:26px;padding:0 22px 0 6px;color:#fff;border-radius:3px;background-color:<?php echo $is_allow ? '#00a32a' : '#d63638'; ?>;">                                         <option value="block" <?php selected( $db['action'] ?? 'block', 'block' ); ?> style="background:#1e293b;color:#fff;">BLOQUEAR</option>                                         <option value="allow" <?php selected( $db['action'] ?? 'block', 'allow' ); ?> style="background:#1e293b;color:#fff;">PERMITIR</option>                                     </select>                                     <select name="bap_cdb_scope" onchange="this.form.submit();" style="font-size:11px;height:26px;padding:0 22px 0 6px;">                                         <?php foreach ( $scopes as $sk => $slbl ) : ?>                                             <option value="<?php echo esc_attr( $sk ); ?>" <?php selected( $db['scope'] ?? 'both', $sk ); ?>><?php echo esc_html( $slbl ); ?></option>                                         <?php endforeach; ?>                                     </select>                                 </form>                             </td>
                            <td><strong><?php echo number_format_i18n( (int) ( $db['count'] ?? 0 ) ); ?></strong> IPs/CIDR</td>
                            <td><code><?php echo esc_html( $db['last_updated'] ?: 'Sin cargar' ); ?></code></td>
                            <td>
                                <div style="display:flex;gap:6px;flex-wrap:wrap;align-items:center;">
                                    <?php if ( ! empty( $db['url'] ) ) : ?>
                                        <form method="post" style="display:inline;">
                                            <?php wp_nonce_field( 'bap_db_action' ); ?>
                                            <input type="hidden" name="bap_cdb_id" value="<?php echo esc_attr( $id ); ?>" />
                                            <button type="submit" name="bap_update_custom_db" class="button button-small button-primary">Actualizar URL</button>
                                        </form>
                                    <?php endif; ?>
                                    <form method="post" enctype="multipart/form-data" style="display:inline-flex;gap:4px;align-items:center;">
                                        <?php wp_nonce_field( 'bap_db_action' ); ?>
                                        <input type="hidden" name="bap_cdb_id" value="<?php echo esc_attr( $id ); ?>" />
                                        <input type="file" name="bap_cdb_up_file" accept=".txt,.netset,.csv,.json,.lst,.ipv4,.gz" required style="width:155px;font-size:11px;" />
                                        <button type="submit" name="bap_upload_custom_db" class="button button-small">Subir</button>
                                    </form>
                                    <form method="post" style="display:inline;">
                                        <?php wp_nonce_field( 'bap_db_action' ); ?>
                                        <input type="hidden" name="bap_cdb_id" value="<?php echo esc_attr( $id ); ?>" />
                                        <button type="submit" name="bap_toggle_custom_db" class="button button-small"><?php echo $active ? 'Pausar' : 'Activar'; ?></button>
                                    </form>
                                    <form method="post" style="display:inline;" onsubmit="return confirm('¿Eliminar esta base de datos personalizada?');">
                                        <?php wp_nonce_field( 'bap_db_action' ); ?>
                                        <input type="hidden" name="bap_cdb_id" value="<?php echo esc_attr( $id ); ?>" />
                                        <button type="submit" name="bap_delete_custom_db" class="button button-small" style="color:#d63638;">Borrar</button>
                                    </form>
                                </div>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        <?php endif; ?>
    </div>
    <?php
}
