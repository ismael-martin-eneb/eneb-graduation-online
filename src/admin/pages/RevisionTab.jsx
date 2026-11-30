// Pestaña "Pendientes de revisión": alumnos recibidos (Zoho/CSV) que no se han podido
// confirmar con Moodle y por eso NO aparecen en la web pública. Se revisan caso por caso:
// corregir datos, volver a comprobar, confirmar a mano, descartar o eliminar.
import { useCallback, useEffect, useState } from "react";
import { useAuth } from "../auth/AuthContext.jsx";
import { api } from "../lib/api.js";
import { Alert, Field, Modal, Spinner } from "../components/ui.jsx";
import { EditModal, leadForm } from "./OnlineTab.jsx";

const fmtDate = (ts) => (ts ? new Date(Number(ts) * 1000).toLocaleDateString("es-ES") : "—");

/** Explicación legible del motivo guardado en revision_detalle. */
function motivoDetalle(lead, campusList) {
  const d = lead.revision_detalle || {};
  const label = (url) => campusList.find((c) => c.url === url)?.label || url;
  switch (lead.revision_motivo) {
    case "nombre_no_coincide":
      return `En Moodle: «${d.moodle_name || "?"}»` + (d.score != null ? ` (${Math.round(d.score)} % de coincidencia)` : "");
    case "no_encontrado":
      return d.campus_consultados?.length ? "Campus consultados: " + d.campus_consultados.map(label).join(", ") : "";
    case "sin_programas":
    case "campus_invalido":
      return d.campus ? "Campus: " + label(d.campus) : "";
    default:
      return "";
  }
}

export default function RevisionTab({ search, onCount }) {
  const { can } = useAuth();
  const [data, setData] = useState(null); // {leads, motivos, campus}
  const [error, setError] = useState("");
  const [info, setInfo] = useState("");
  const [showDiscarded, setShowDiscarded] = useState(false);
  const [dialog, setDialog] = useState(null); // {type:'review'|'edit', lead}

  const load = useCallback(async () => {
    try {
      const res = await api("/api/revision.php?q=" + encodeURIComponent(search) + "&descartados=" + (showDiscarded ? 1 : 0));
      setData(res);
      onCount(res.leads.length);
      setError("");
    } catch (e) {
      setError(e.message);
      setData((d) => d || { leads: [], motivos: {}, campus: [] });
    }
  }, [search, showDiscarded, onCount]);

  useEffect(() => { load(); }, [load]);

  /** Quita un alumno de la lista actual (confirmado, descartado, restaurado o eliminado). */
  const removeLead = (id) =>
    setData((d) => { const leads = d.leads.filter((l) => l.id !== id); onCount(leads.length); return { ...d, leads }; });

  async function toggleDiscard(lead) {
    const action = lead.revision_descartado ? "restore" : "discard";
    if (action === "discard" && !confirm(`¿Descartar a ${lead.nombre}? No se borra: podrás verlo en "Ver descartados".`)) return;
    try {
      await api("/api/revision.php", { method: "POST", json: { action, lead_id: lead.id } });
      removeLead(lead.id);
    } catch (e) { setError(e.message); }
  }

  async function deleteLead(lead) {
    if (!confirm(`¿Eliminar definitivamente a ${lead.nombre} y todos sus datos? Esta acción no se puede deshacer.`)) return;
    try {
      await api("/api/admin-photos.php", { method: "POST", form: leadForm(lead.id, { action: "delete_lead" }) });
      removeLead(lead.id);
    } catch (e) { setError(e.message); }
  }

  if (!data) return <Spinner text="Cargando…" />;
  const motivoLabel = (m) => (m ? data.motivos[m] || m : "Sin comprobar (registro anterior)");

  return (
    <div className="page">
      <Alert type="info">
        Estos alumnos enviaron sus datos pero no se han podido confirmar con Moodle, así que <strong>no aparecen en la
        web pública</strong>. Revisa cada caso: corrige los datos y vuelve a comprobar, confírmalo a mano si el nombre
        es correcto, o descártalo.
      </Alert>
      <div className="toolbar">
        <label style={{ display: "flex", gap: 8, alignItems: "center", fontSize: 14 }}>
          <input type="checkbox" checked={showDiscarded} onChange={(e) => setShowDiscarded(e.target.checked)} /> Ver descartados
        </label>
      </div>
      <Alert type="error">{error}</Alert>
      <Alert type="success">{info}</Alert>

      {data.leads.length === 0 ? (
        <div className="center-msg">{showDiscarded ? "No hay alumnos descartados." : "No hay alumnos pendientes de revisión."}</div>
      ) : (
        <div className="table-scroll">
          <table className="data-table">
            <thead><tr><th>Alumno</th><th>ID Moodle</th><th>Campus</th><th>Motivo</th><th>Recibido</th><th /></tr></thead>
            <tbody>
              {data.leads.map((l) => (
                <tr key={l.id}>
                  <td>
                    <strong>{l.nombre}</strong>
                    {l.frase && <div style={{ color: "var(--muted)", fontSize: 12 }}>“{l.frase}”</div>}
                  </td>
                  <td>{l.id_alumno || "—"}</td>
                  <td>{l.campus_label || "—"}</td>
                  <td>
                    <span className="pill off">{motivoLabel(l.revision_motivo)}</span>
                    <div style={{ color: "var(--muted)", fontSize: 12, marginTop: 4 }}>{motivoDetalle(l, data.campus)}</div>
                  </td>
                  <td>{fmtDate(l.timecreated)}</td>
                  <td className="row-actions">
                    {!l.revision_descartado && <button className="btn-primary inline" onClick={() => setDialog({ type: "review", lead: l })}>Revisar</button>}
                    {can("graduates.edit") && <button className="btn-ghost" onClick={() => setDialog({ type: "edit", lead: l })}>Editar</button>}
                    <button className="btn-ghost" onClick={() => toggleDiscard(l)}>{l.revision_descartado ? "Restaurar" : "Descartar"}</button>
                    {can("graduates.delete") && <button className="btn-danger" onClick={() => deleteLead(l)}>Eliminar</button>}
                  </td>
                </tr>
              ))}
            </tbody>
          </table>
        </div>
      )}

      {dialog?.type === "review" && (
        <ReviewModal lead={dialog.lead} campusList={data.campus} motivoLabel={motivoLabel}
          onClose={() => { setDialog(null); load(); }}
          onConfirmed={(msg) => { removeLead(dialog.lead.id); setInfo(dialog.lead.nombre + " — " + msg); setDialog(null); }} />
      )}
      {dialog?.type === "edit" && (
        <EditModal lead={dialog.lead} onClose={() => setDialog(null)}
          onSaved={() => { setDialog(null); setInfo("Datos guardados. Pulsa «Revisar» para volver a comprobarlo con Moodle."); load(); }} />
      )}
    </div>
  );
}

/**
 * Revisión de un caso: muestra los datos y el motivo, permite elegir campus y
 * volver a comprobar con Moodle o, si el nombre no coincide, confirmarlo a mano.
 */
function ReviewModal({ lead, campusList, motivoLabel, onClose, onConfirmed }) {
  const { can } = useAuth();
  // Por defecto, el campus del alumno o, si no tiene, el campus donde Moodle lo encontró
  const [campus, setCampus] = useState(lead.campus || lead.revision_detalle?.campus || "");
  const [state, setState] = useState({ motivo: lead.revision_motivo, detalle: motivoDetalle(lead, campusList) });
  const [busy, setBusy] = useState(false);
  const [error, setError] = useState("");

  async function run(action) {
    if (action === "force" && !confirm(
      "Vas a confirmar la graduación aunque el nombre no coincida con Moodle. " +
      "Hazlo solo si has comprobado que es la misma persona. ¿Continuar?")) return;
    setBusy(true); setError("");
    try {
      const res = await api("/api/revision.php", { method: "POST", json: { action, lead_id: lead.id, campus } });
      if (res.status === "confirmado") { onConfirmed(res.message); return; }
      setState({ motivo: res.status, detalle: motivoDetalle({ revision_motivo: res.status, revision_detalle: res.detalle }, campusList) });
    } catch (e) { setError(e.message); }
    setBusy(false);
  }

  return (
    <Modal title="Revisar alumno" onClose={busy ? () => {} : onClose}>
      <p className="grad-name">{lead.nombre}</p>
      <p style={{ fontSize: 13, color: "var(--muted)", marginTop: -6 }}>
        ID Moodle: {lead.id_alumno || "—"} · Recibido: {fmtDate(lead.timecreated)}
      </p>
      <Alert type="error">{`Motivo: ${motivoLabel(state.motivo)}${state.detalle ? " — " + state.detalle : ""}`}</Alert>
      <Field label="Campus Moodle" hint="«Automático» prueba todos los campus y exige que el nombre coincida.">
        <select value={campus} onChange={(e) => setCampus(e.target.value)} disabled={busy}>
          <option value="">Automático (todos los campus)</option>
          {campusList.map((c) => <option key={c.url} value={c.url}>{c.label}</option>)}
        </select>
      </Field>
      <p className="field-hint">Si el ID o el nombre son incorrectos, ciérralo y usa «Editar» antes de volver a comprobar.</p>
      <Alert type="error">{error}</Alert>
      <div className="actions">
        <button className="btn-ghost" onClick={onClose} disabled={busy}>Cerrar</button>
        {state.motivo === "nombre_no_coincide" && can("graduates.force") && (
          <button className="btn-danger" onClick={() => run("force")} disabled={busy || !campus}
            title={campus ? "" : "Elige el campus para confirmar a mano"}>Confirmar igualmente</button>
        )}
        <button className="btn-primary inline" onClick={() => run("retry")} disabled={busy}>
          {busy ? "Comprobando…" : "Comprobar con Moodle"}
        </button>
      </div>
    </Modal>
  );
}
