import { useEffect, useState } from 'react';
import { ArrowLeft, ArrowRight, ClipboardList, ShieldCheck } from 'lucide-react';
import SignedInProfile from './SignedInProfile';
import { patientRequest } from '../services/patientPortal';

const activityLabels = {
  audit_consultation_viewed: 'Histórico de consulta aberto',
  patient_account_created: 'Cadastro de paciente iniciado',
  patient_account_verified: 'E-mail de paciente confirmado',
  patient_assessment_submitted: 'APA Online enviada',
  patient_file_downloaded: 'Anexo baixado pelo paciente',
  patient_file_uploaded: 'Anexo enviado pelo paciente',
  patient_login: 'Login do paciente',
  patient_logout: 'Saída do paciente',
  patient_medication_consultation: 'Consulta à IA pelo paciente',
  patient_password_reset: 'Senha de paciente redefinida',
  staff_account_activated: 'Primeiro acesso da equipe confirmado',
  staff_account_created: 'Usuário da equipe criado',
  staff_admin_granted: 'Acesso de administrador concedido',
  staff_admin_invited: 'Convite de administrador enviado',
  staff_assessment_reviewed: 'APA revisada',
  staff_assessment_viewed: 'APA aberta pela equipe',
  staff_file_downloaded: 'Anexo baixado pela equipe',
  staff_initial_admin_created: 'Primeiro administrador cadastrado',
  staff_login: 'Login da equipe',
  staff_logout: 'Saída da equipe',
  staff_medication_consultation: 'Conferência de medicamentos',
  staff_medication_rejected: 'Formulário de medicamentos recusado',
};

const outcomeLabels = { success: 'Concluído', pending: 'Em processamento', error: 'Sem conclusão' };
const auditDate = new Intl.DateTimeFormat('pt-BR', { dateStyle: 'short', timeStyle: 'short', timeZone: 'America/Sao_Paulo' });
const clinicalFields = {
  procedureName: 'Procedimento',
  surgeryDate: 'Data prevista',
  anesthesiaType: 'Tipo de anestesia',
  medications: 'Medicamentos em uso',
  conditions: 'Condições relevantes',
  observations: 'Observações',
};

function actorLabel(event) {
  if (event.staff_name) return event.staff_name;
  if (event.actor_type === 'patient') return `Paciente #${event.actor_id}`;
  if (event.actor_type === 'system') return 'Sistema';
  return 'Sessão sem identificação';
}

function consultationStatus(value) {
  return outcomeLabels[value] || value;
}

function formatAuditDate(value) {
  return auditDate.format(new Date(value.replace(' ', 'T') + 'Z'));
}

function AuditNavigation({ page }) {
  return (
    <nav className="audit-navigation" aria-label="Seções da auditoria">
      <a href="/admin/auditoria" aria-current={page === 'activity' ? 'page' : undefined}>Histórico de atividades</a>
      <a href="/admin/auditoria/medicamentos" aria-current={page === 'medications' ? 'page' : undefined}>Medicamentos pesquisados</a>
    </nav>
  );
}

function ConsultationDetails({ id }) {
  const [state, setState] = useState({ status: 'loading' });

  useEffect(() => {
    const controller = new AbortController();
    patientRequest(`/admin/audit/consultations/${encodeURIComponent(id)}`, { signal: controller.signal })
      .then((record) => setState({ status: 'success', record }))
      .catch((error) => { if (error.name !== 'AbortError') setState({ status: 'error', message: error.message }); });
    return () => controller.abort();
  }, [id]);

  return (
    <section className="portal-panel audit-detail" aria-labelledby="consultation-title">
      <h2 id="consultation-title">Consulta #{id}</h2>
      {state.status === 'loading' ? <p role="status">Carregando consulta…</p> : null}
      {state.status === 'error' ? <p className="form-message form-message--error" role="alert">{state.message}</p> : null}
      {state.record ? (
        <>
          <p>{formatAuditDate(state.record.created_at)} · {state.record.staff_name} · {state.record.staff_role} · {consultationStatus(state.record.outcome)}</p>
          <dl className="audit-fields">
            {Object.entries(clinicalFields).map(([field, label]) => (
              <div key={field}><dt>{label}</dt><dd>{state.record.form[field]}</dd></div>
            ))}
            {state.record.form.professionalConsent ? <div><dt>Revisão profissional</dt><dd>Confirmada no formulário</dd></div> : null}
          </dl>
          {state.record.result?.medications?.length ? (
            <>
              <h3>Registro da conferência</h3>
              <p>{state.record.result.summary}</p>
              <p>{state.record.result.notMedicalOrder}</p>
              <ul className="audit-medications">
                {state.record.result.medications.map((item, index) => (
                  <li key={index}>
                    <strong>{item.name}</strong>
                    <p>{item.actionText} · {item.timingText}</p>
                    <p>{item.reason}</p>
                  </li>
                ))}
              </ul>
              {state.record.result.redFlags?.length ? (
                <ul aria-label="Alertas da conferência">
                  {state.record.result.redFlags.map((flag) => <li key={flag}>{flag}</li>)}
                </ul>
              ) : null}
            </>
          ) : null}
        </>
      ) : null}
    </section>
  );
}

export function StaffAuditPage() {
  const [scope, setScope] = useState('all');
  const [cursorHistory, setCursorHistory] = useState(['']);
  const [selected, setSelected] = useState(null);
  const [state, setState] = useState({ status: 'loading' });
  const cursor = cursorHistory.at(-1);

  useEffect(() => {
    const controller = new AbortController();
    const query = new URLSearchParams({ scope, before: cursor });
    patientRequest(`/admin/audit?${query}`, { signal: controller.signal })
      .then((data) => setState({ status: 'ready', ...data }))
      .catch((error) => { if (error.name !== 'AbortError') setState({ status: 'error', error }); });
    return () => controller.abort();
  }, [scope, cursor]);

  function changePage(history) {
    setState((current) => ({ status: 'loading', user: current.user }));
    setSelected(null);
    setCursorHistory(history);
  }

  return (
    <main className="portal">
      <div className="container portal-shell">
        <a className="portal-back" href="/admin"><ArrowLeft size={17} aria-hidden="true" /> Painel da equipe</a>
        <header className="portal-heading">
          <div>
            <h1>Auditoria</h1>
            <p>Acompanhe as atividades do portal e as conferências de medicamentos da equipe.</p>
            {state.user ? <SignedInProfile user={state.user} /> : null}
          </div>
        </header>
        {state.user ? <AuditNavigation page="activity" /> : null}
        {state.status === 'error' ? (
          <>
            <p className="form-message form-message--error" role="alert">{state.error.message}</p>
            {state.error.status === 401 ? <a className="button" href="/admin">Entrar como administrador</a> : null}
          </>
        ) : (
          <section className="portal-panel audit-panel" aria-labelledby="events-title">
            <div className="audit-toolbar">
              <h2 id="events-title">Histórico de atividades</h2>
              <label>Exibir
                <select value={scope} onChange={(event) => { setScope(event.target.value); changePage(['']); }}>
                  <option value="all">Todas as atividades registradas</option>
                  <option value="consultations">Consultas de medicamentos</option>
                  <option value="secretaria">Consultas da secretaria</option>
                </select>
              </label>
            </div>
            {state.status === 'loading' ? <p role="status">Carregando atividades…</p> : null}
            {state.events?.length === 0 ? <p>Nenhuma atividade encontrada.</p> : null}
            {state.events?.length ? (
              <>
                <div className="audit-table-scroll" tabIndex={0} role="region" aria-label="Tabela do histórico">
                  <table className="audit-table">
                    <thead><tr><th scope="col">Data e hora</th><th scope="col">Atividade</th><th scope="col">Conta</th><th scope="col">Resultado</th><th scope="col">Detalhes</th></tr></thead>
                    <tbody>
                      {state.events.map((event) => (
                        <tr key={event.id}>
                          <td>{formatAuditDate(event.created_at)}</td>
                          <td>{activityLabels[event.activity] || event.activity}{event.reference_id ? ` #${event.reference_id}` : ''}</td>
                          <td>{actorLabel(event)}{event.staff_role ? <small>{event.staff_role}</small> : null}</td>
                          <td>{consultationStatus(event.outcome)}</td>
                          <td>
                            {event.activity === 'staff_medication_consultation' ? (
                              <button className="audit-open" type="button" aria-expanded={selected === event.id} onClick={() => setSelected(selected === event.id ? null : event.id)}>
                                <ClipboardList size={16} aria-hidden="true" /> {selected === event.id ? 'Fechar' : 'Abrir'}
                              </button>
                            ) : null}
                          </td>
                        </tr>
                      ))}
                    </tbody>
                  </table>
                </div>
                {cursorHistory.length > 1 || state.next ? (
                  <nav className="audit-pagination" aria-label="Páginas da auditoria">
                    <button className="button button--outline" type="button" disabled={cursorHistory.length < 2} onClick={() => changePage(cursorHistory.slice(0, -1))}>Anterior</button>
                    <button className="button button--outline" type="button" disabled={!state.next} onClick={() => changePage([...cursorHistory, state.next])}>Próxima</button>
                  </nav>
                ) : null}
              </>
            ) : null}
          </section>
        )}
        {selected ? <ConsultationDetails key={selected} id={selected} /> : null}
      </div>
    </main>
  );
}

export function MedicationSearchesPage() {
  const [request, setRequest] = useState({ q: '', cursors: [''] });
  const [state, setState] = useState({ status: 'loading' });

  useEffect(() => {
    const controller = new AbortController();
    const query = new URLSearchParams({ q: request.q, after: request.cursors.at(-1) });
    patientRequest(`/admin/audit/medications?${query}`, { signal: controller.signal })
      .then((data) => setState({ status: 'ready', ...data }))
      .catch((error) => { if (error.name !== 'AbortError') setState({ status: 'error', error }); });
    return () => controller.abort();
  }, [request]);

  function load(next) {
    setState((current) => ({ status: 'loading', user: current.user }));
    setRequest(next);
  }

  function search(event) {
    event.preventDefault();
    const q = new FormData(event.currentTarget).get('q').trim();
    load({ q, cursors: [''] });
  }

  return (
    <main className="portal">
      <div className="container portal-shell">
        <a className="portal-back" href="/admin"><ArrowLeft size={17} aria-hidden="true" /> Painel da equipe</a>
        <header className="portal-heading">
          <div>
            <h1>Medicamentos pesquisados</h1>
            {state.user ? <SignedInProfile user={state.user} /> : null}
          </div>
        </header>
        {state.status === 'error' ? (
          <>
            <p className="form-message form-message--error" role="alert">{state.error.message}</p>
            {state.error.status === 401 ? <a className="button" href="/admin?perfil=admin">Entrar como administrador</a> : null}
          </>
        ) : (
          <>
            {state.user ? <AuditNavigation page="medications" /> : null}
            <section className="portal-panel" aria-label="Consultas por medicamento">
              <form className="admin-form audit-medication-search" onSubmit={search}>
                <label>Nome do medicamento<input name="q" type="search" maxLength={220} defaultValue={request.q} /></label>
                <button className="button" type="submit" disabled={state.status === 'loading'}>Buscar</button>
              </form>
              <p>A contagem começa com a ativação deste histórico.</p>
              {state.status === 'loading' ? <p role="status">Carregando medicamentos…</p> : null}
              {state.medications?.length === 0 ? <p>Nenhum medicamento encontrado.</p> : null}
              {state.medications?.length ? (
                <div className="audit-table-scroll" tabIndex={0} role="region" aria-label="Tabela de medicamentos pesquisados">
                  <table className="audit-table">
                    <thead><tr><th scope="col">Medicamento</th><th scope="col">Equipe</th><th scope="col">Pacientes</th><th scope="col">Total</th><th scope="col">Última consulta</th></tr></thead>
                    <tbody>
                      {state.medications.map((item) => (
                        <tr key={item.medication_key}>
                          <th scope="row">{item.name}</th>
                          <td>{item.staff_count}</td>
                          <td>{item.patient_count}</td>
                          <td>{item.total_count}</td>
                          <td>{formatAuditDate(item.last_searched_at)}</td>
                        </tr>
                      ))}
                    </tbody>
                  </table>
                </div>
              ) : null}
              {state.status === 'ready' && (request.cursors.length > 1 || state.next) ? (
                <nav className="audit-pagination" aria-label="Páginas de medicamentos">
                  <button className="button button--outline" type="button" disabled={request.cursors.length === 1} onClick={() => load({ ...request, cursors: request.cursors.slice(0, -1) })}>Anterior</button>
                  <button className="button button--outline" type="button" disabled={!state.next} onClick={() => load({ ...request, cursors: [...request.cursors, state.next] })}>Próxima</button>
                </nav>
              ) : null}
            </section>
          </>
        )}
      </div>
    </main>
  );
}

export function StaffActivationPage() {
  const [token] = useState(() => new URLSearchParams(window.location.hash.slice(1)).get('token') || '');
  const [state, setState] = useState({ status: 'idle' });

  async function submit(event) {
    event.preventDefault();
    const form = new FormData(event.currentTarget);
    if (form.get('password') !== form.get('confirmation')) {
      setState({ status: 'error', message: 'As senhas precisam ser iguais.' });
      return;
    }
    setState({ status: 'submitting' });
    try {
      await patientRequest('/admin/activate', { body: { token, password: form.get('password') } });
      window.history.replaceState(null, '', window.location.pathname);
      setState({ status: 'success' });
    } catch (error) {
      setState({ status: 'error', message: error.message });
    }
  }

  return (
    <main className="admin-page">
      <section className="admin-login">
        <div className="admin-login__panel">
          <ShieldCheck size={28} aria-hidden="true" />
          <h1>Primeiro acesso da equipe</h1>
          {state.status === 'success' ? (
            <>
              <p role="status">Senha definida. Você já pode entrar no painel da equipe.</p>
              <a className="button" href="/admin">Entrar no painel <ArrowRight size={17} aria-hidden="true" /></a>
            </>
          ) : !token ? <p role="alert">Abra o link de primeiro acesso enviado por e-mail.</p> : (
            <form className="admin-form" onSubmit={submit}>
              <label>Nova senha<input name="password" type="password" autoComplete="new-password" minLength={10} maxLength={72} aria-describedby="password-help" required /></label>
              <label>Confirme a senha<input name="confirmation" type="password" autoComplete="new-password" minLength={10} maxLength={72} required /></label>
              <p id="password-help">Use pelo menos 10 caracteres.</p>
              {state.message ? <p className="form-message form-message--error" role="alert">{state.message}</p> : null}
              <button type="submit" className="button" disabled={state.status === 'submitting'}>
                {state.status === 'submitting' ? 'Salvando…' : 'Definir senha'}
                <ArrowRight size={17} aria-hidden="true" />
              </button>
            </form>
          )}
        </div>
      </section>
    </main>
  );
}
