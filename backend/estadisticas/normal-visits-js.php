<?php
if ( ! defined( 'ABSPATH' ) ) { exit; }
?>
<script>
document.addEventListener("DOMContentLoaded", function() {
    var nonce = <?php echo wp_json_encode( wp_create_nonce( 'bap_visits_action' ) ); ?>;
    var box   = document.getElementById("bap-visits-import-progress");
    var txt   = document.getElementById("bap-imp-status-txt");
    var pctEl = document.getElementById("bap-imp-pct-txt");
    var bar   = document.getElementById("bap-imp-bar");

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
            var bSel = document.getElementById("bap-import-batch-size");
            fd.append("batch_size", bSel ? bSel.value : "10000");
            if (firstCall && isReset) fd.append("reset", "1");

            fetch(ajaxurl, { method: "POST", body: fd, credentials: "same-origin" })
                .then(function(r) { return r.json(); })
                .then(function(res) {
                    if (!res || !res.success) {
                        txt.textContent = "Error: " + (res && res.data ? res.data : "Fallo en el lote");
                        document.querySelectorAll(".bap-ajax-import-visits").forEach(function(b){ b.disabled = false; });
                        return;
                    }
                    var d = res.data;
                    totalImported = d.total_imp || (totalImported + (d.imported || 0));
                    curTotal = d.total || curTotal;
                    var pct = curTotal > 0 ? Math.min(100, Math.round((d.next_offset / curTotal) * 100)) : 100;
                    bar.style.width = pct + "%";
                    pctEl.textContent = pct + "%";
                    txt.textContent = "Importando " + lbl + ": " + totalImported.toLocaleString() + " registros (" + d.next_offset.toLocaleString() + " / " + curTotal.toLocaleString() + ")...";
                    if (!d.done) {
                        runStep(d.next_offset, d.last_id || 0, false);
                    } else {
                        txt.textContent = "¡Migración completada! Total: " + totalImported.toLocaleString() + ". Recargando...";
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
            autoDetBtn.textContent = "Calculando...";
            box.style.display = "block";
            bar.style.width = "3%";
            pctEl.textContent = "...";
            txt.textContent = "Localizando en MySQL el último registro importado...";
            var fd = new FormData();
            fd.append("action", "bap_autodetect_nsp_resume");
            fd.append("nonce", nonce);
            fetch(ajaxurl, { method: "POST", body: fd, credentials: "same-origin" })
                .then(function(r) { return r.json(); })
                .then(function(res) {
                    if (!res || !res.success) {
                        txt.textContent = "Error: " + (res && res.data ? res.data : "No se pudo detectar el punto de corte.");
                        autoDetBtn.disabled = false;
                        autoDetBtn.textContent = "Continuar importación previa";
                        return;
                    }
                    autoDetBtn.style.display = "none";
                    startVisitsImport("newstatpress", "NewStatPress", res.data.offset, res.data.last_id, res.data.imported, res.data.total, false);
                })
                .catch(function() {
                    txt.textContent = "Error de conexión al calcular el punto de corte.";
                    autoDetBtn.disabled = false;
                    autoDetBtn.textContent = "Continuar importación previa";
                });
        });
    }

    var resumeBtn = document.getElementById("bap-btn-resume-import");
    if (resumeBtn) {
        resumeBtn.addEventListener("click", function() {
            startVisitsImport(resumeBtn.dataset.source, resumeBtn.dataset.label, parseInt(resumeBtn.dataset.offset || "0", 10), parseInt(resumeBtn.dataset.lastId || "0", 10), parseInt(resumeBtn.dataset.imported || "0", 10), parseInt(resumeBtn.dataset.total || "0", 10), false);
        });
    }

    var discardBtn = document.getElementById("bap-btn-discard-import");
    if (discardBtn) {
        discardBtn.addEventListener("click", function() {
            var fd = new FormData();
            fd.append("action", "bap_discard_visits_import");
            fd.append("nonce", nonce);
            fetch(ajaxurl, { method: "POST", body: fd, credentials: "same-origin" }).then(function(){ var b = document.getElementById("bap-resume-import-banner"); if (b) b.remove(); });
        });
    }

    document.querySelectorAll(".bap-ajax-import-visits").forEach(function(btn) {
        btn.addEventListener("click", function() {
            if (!confirm("¿Iniciar migración desde el principio?")) return;
            startVisitsImport(btn.dataset.source, btn.dataset.label, 0, 0, 0, 0, true);
        });
    });

    var syncDcBtn = document.getElementById("bap-btn-sync-dc-db");
    if (syncDcBtn) {
        syncDcBtn.addEventListener("click", function() {
            if (!confirm("¿Reclasificar todo el historial de visitas?")) return;
            syncDcBtn.disabled = true;
            box.style.display = "block";
            var doneCount = 0;
            function stepReclassify(lastId) {
                var fd = new FormData();
                fd.append("action", "bap_reclassify_visits_step");
                fd.append("nonce", nonce);
                fd.append("last_id", lastId);
                fetch(ajaxurl, { method: "POST", body: fd, credentials: "same-origin" })
                    .then(function(r) { return r.json(); })
                    .then(function(res) {
                        if (!res || !res.success) { syncDcBtn.disabled = false; return; }
                        var d = res.data;
                        doneCount += (d.processed || 0);
                        var pct = d.total > 0 ? Math.min(100, Math.round((doneCount / d.total) * 100)) : 100;
                        bar.style.width = pct + "%";
                        pctEl.textContent = pct + "%";
                        txt.textContent = "Reclasificando: " + doneCount.toLocaleString() + " / " + (d.total || doneCount).toLocaleString();
                        if (!d.done) { stepReclassify(d.last_id); } else { window.location.reload(); }
                    });
            }
            stepReclassify(0);
        });
    }
});
</script>
