import { useCallback, useEffect, useState } from 'react';
import { ArrowLeft, ArrowRight, ClipboardCheck, Download, FileText, LogOut, Pill, Upload } from 'lucide-react';
import LoginProfiles from './LoginProfiles';
import SignedInProfile from './SignedInProfile';
import { patientRequest } from '../services/patientPortal';

const authTitles = {
  login: 'Entrar na minha conta',
  register: 'Criar minha conta',
  resend: 'Reenviar confirmação',
  forgot: 'Recuperar senha',
  verify: 'Concluir cadastro',
  reset: 'Criar nova senha',
};

const authMessages = {
  register: 'Se este e-mail puder ser usado no cadastro, você receberá um link para definir sua senha.',
  resend: 'Se houver um cadastro pendente para este e-mail, enviaremos um novo link.',
  forgot: 'Se houver uma conta para este e-mail, enviaremos um link para redefinir a senha.',
  verify: 'Cadastro concluído. Entre com seu e-mail e a senha que você criou.',
  reset: 'Senha atualizada. Entre com a nova senha.',
};

const dateFormat = new Intl.DateTimeFormat('pt-BR', { dateStyle: 'medium' });

function portalDate(value) {
  const date = new Date(value.replace(' ', 'T'));
  return Number.isNaN(date.getTime()) ? '' : dateFormat.format(date);
}

function FormMessage({ error, message }) {
  if (error) return <p className="form-message form-message--error" role="alert">{error}</p>;
  return message ? <p className="form-message form-message--success" role="status">{message}</p> : null;
}

function PatientAuth({ session, onLogin, initialMode, token }) {
  const [mode, setMode] = useState(initialMode || 'login');
  const [email, setEmail] = useState('');
  const [error, setError] = useState('');
  const [message, setMessage] = useState('');
  const [busy, setBusy] = useState(false);
  const isEmailLink = mode === 'verify' || mode === 'reset';
  const showPassword = isEmailLink || mode === 'login';

  function changeMode(nextMode) {
    setError('');
    setMessage('');
    setMode(nextMode);
  }

  async function submit(event) {
    event.preventDefault();
    const fields = Object.fromEntries(new FormData(event.currentTarget));
    if (isEmailLink && fields.password !== fields.confirmPassword) {
      setError('As senhas precisam ser iguais.');
      return;
    }

    setBusy(true);
    setError('');
    setMessage('');
    try {
      const { confirmPassword, ...body } = fields;
      const data = await patientRequest(`/portal/${mode}`, {
        body: isEmailLink ? { ...body, token } : body,
        csrfToken: session.csrfToken,
      });

      if (mode === 'login') {
        onLogin(data);
      } else {
        setMessage(authMessages[mode]);
        if (isEmailLink) {
          const url = new URL(window.location.href);
          url.searchParams.delete('acao');
          url.hash = '';
          window.history.replaceState(null, '', url);
          setMode('login');
        }
      }
    } catch (failure) {
      setError(failure.message);
    } finally {
      setBusy(false);
    }
  }

  return (
    <div className="portal-auth">
      <div className="portal-auth__intro">
        <h1>Área do paciente</h1>
        <p>Acompanhe sua avaliação pré-anestésica, envie exames para a equipe e prepare suas perguntas sobre medicamentos.</p>
        <ul className="portal-benefits">
          <li><ClipboardCheck aria-hidden="true" /> Acompanhar minha APA</li>
          <li><Upload aria-hidden="true" /> Enviar exames e documentos</li>
          <li><Pill aria-hidden="true" /> Consultar a IA sobre medicamentos</li>
        </ul>
      </div>

      <div className="portal-panel portal-auth__panel">
        {!isEmailLink ? <LoginProfiles selected="patient" /> : null}
        {['login', 'register'].includes(mode) ? (
          <div className="portal-switch" aria-label="Acesso à conta">
            <button type="button" aria-pressed={mode === 'login'} onClick={() => changeMode('login')} disabled={busy}>Entrar</button>
            <button type="button" aria-pressed={mode === 'register'} onClick={() => changeMode('register')} disabled={busy}>Criar conta</button>
          </div>
        ) : null}
        <h2>{authTitles[mode]}</h2>
        {mode === 'register' ? <p>Enviaremos um link para confirmar seu e-mail e criar sua senha.</p> : null}
        {mode === 'verify' ? <p>Informe seu nome e crie uma senha para acessar o portal.</p> : null}
        <form className="admin-form portal-form" key={mode} onSubmit={submit}>
          {!isEmailLink ? (
            <label>E-mail
              <input name="email" type="email" autoComplete="username" value={email} onChange={(event) => setEmail(event.target.value)} maxLength={190} required />
            </label>
          ) : null}
          {mode === 'verify' ? <label>Nome completo<input name="name" autoComplete="name" maxLength={180} required /></label> : null}
          {showPassword ? (
            <label>{isEmailLink ? 'Nova senha' : 'Senha'}
              <input name="password" type="password" autoComplete={isEmailLink ? 'new-password' : 'current-password'} minLength={isEmailLink ? 12 : undefined} required />
            </label>
          ) : null}
          {isEmailLink ? (
            <>
              <label>Confirme a senha<input name="confirmPassword" type="password" autoComplete="new-password" minLength={12} required /></label>
              <p>Use pelo menos 12 caracteres.</p>
            </>
          ) : null}
          <FormMessage error={error} message={message} />
          <button className="button" type="submit" disabled={busy}>
            {busy ? 'Aguarde…' : ({ login: 'Entrar', verify: 'Confirmar conta', reset: 'Salvar nova senha' }[mode] || 'Enviar link')}
            <ArrowRight size={17} aria-hidden="true" />
          </button>
        </form>
        <div className="portal-auth__links">
          {mode === 'login' ? (
            <>
              <button type="button" disabled={busy} onClick={() => changeMode('forgot')}>Esqueci minha senha</button>
              <button type="button" disabled={busy} onClick={() => changeMode('resend')}>Reenviar confirmação</button>
            </>
          ) : (
            <button type="button" disabled={busy} onClick={() => changeMode('login')}>Voltar para o login</button>
          )}
        </div>
      </div>
    </div>
  );
}

export function PatientGate({ children, accountAction }) {
  const [session, setSession] = useState(null);
  const [error, setError] = useState('');
  const [attempt, setAttempt] = useState(0);
  const [emailLink, setEmailLink] = useState(() => ({
    mode: ({ verificar: 'verify', redefinir: 'reset' })[accountAction],
    token: new URLSearchParams(window.location.hash.slice(1)).get('token'),
  }));

  useEffect(() => {
    const controller = new AbortController();
    patientRequest('/portal/session', { signal: controller.signal })
      .then(setSession)
      .catch((failure) => { if (failure.name !== 'AbortError') setError(failure.message); });
    return () => controller.abort();
  }, [attempt]);

  if (!session) {
    return (
      <main className="portal">
        <div className="container portal-shell">
          <h1>Área do paciente</h1>
          {error ? (
            <>
              <FormMessage error={error} />
              <button className="button" type="button" onClick={() => { setError(''); setAttempt(attempt + 1); }}>Tentar novamente</button>
            </>
          ) : <p role="status">Carregando sua sessão…</p>}
        </div>
      </main>
    );
  }

  if (session.user && !emailLink.mode) return children(session, setSession);

  return (
    <main className="portal">
      <div className="container portal-shell">
        <PatientAuth
          session={session}
          initialMode={emailLink.mode}
          token={emailLink.token}
          onLogin={(data) => { setEmailLink({}); setSession(data); }}
        />
      </div>
    </main>
  );
}

export function AssessmentFiles({ files, basePath }) {
  if (!files.length) return <p>Nenhum arquivo enviado.</p>;
  return (
    <ul className="portal-file-list">
      {files.map((file) => (
        <li key={file.id}>
          <a href={`${basePath}/${file.id}`} download>
            <FileText size={19} aria-hidden="true" />
            <span>
              <strong>{file.original_name}</strong>
              <small>{portalDate(file.created_at)} · {Math.max(1, Math.round(file.size_bytes / 1024))} KB</small>
            </span>
            <Download size={19} aria-hidden="true" />
          </a>
        </li>
      ))}
    </ul>
  );
}

function PatientDocuments({ assessment, csrfToken, onExpired }) {
  const basePath = `/portal/assessments/${assessment.id}/files`;
  const [files, setFiles] = useState(null);
  const [error, setError] = useState('');
  const [message, setMessage] = useState('');
  const [busy, setBusy] = useState(false);
  const [attempt, setAttempt] = useState(0);

  useEffect(() => {
    const controller = new AbortController();
    patientRequest(basePath, { signal: controller.signal })
      .then(setFiles)
      .catch((failure) => {
        if (failure.name === 'AbortError') return;
        if (failure.status === 401) return onExpired();
        setError(failure.message);
      });
    return () => controller.abort();
  }, [basePath, attempt, onExpired]);

  async function upload(event) {
    event.preventDefault();
    const form = event.currentTarget;
    const body = new FormData(form);
    const file = body.get('file');
    setMessage('');
    setError('');
    if (!file?.size || file.size > 10 * 1024 * 1024) {
      setError('Selecione um arquivo de até 10 MB.');
      return;
    }

    setBusy(true);
    try {
      setFiles(await patientRequest(basePath, { body, csrfToken }));
      setMessage('Arquivo disponível para a equipe nesta avaliação.');
      form.reset();
    } catch (failure) {
      if (failure.status === 401) return onExpired();
      setError(failure.message);
    } finally {
      setBusy(false);
    }
  }

  return (
    <section className="portal-panel portal-documents" aria-label="Documentos da avaliação">
      <h2>Exames e documentos</h2>
      <p>APA #{assessment.id} · {assessment.procedure_name}</p>
      <FormMessage error={error} message={message} />
      {files === null ? (
        error ? <button className="button button--outline" type="button" onClick={() => { setError(''); setAttempt(attempt + 1); }}>Tentar novamente</button>
          : <p role="status">Carregando arquivos…</p>
      ) : (
        <>
          <AssessmentFiles files={files} basePath={`/api${basePath}`} />
          {assessment.status === 'archived' ? <p>Esta avaliação foi arquivada.</p> : (
            files.length < 10 ? (
              <form className="admin-form portal-form portal-upload" onSubmit={upload}>
                <label>Selecione um arquivo
                  <input name="file" type="file" accept=".pdf,.jpg,.jpeg,.png" aria-describedby="upload-help" required disabled={busy} />
                </label>
                <p id="upload-help">PDF, JPG ou PNG. Até 10 MB por arquivo e 10 arquivos por avaliação.</p>
                <button type="submit" className="button" disabled={busy}>
                  <Upload size={17} aria-hidden="true" /> {busy ? 'Enviando…' : 'Enviar arquivo'}
                </button>
              </form>
            ) : <p>Limite de 10 arquivos atingido.</p>
          )}
        </>
      )}
    </section>
  );
}

export function PatientDashboard({ session, setSession }) {
  const [assessments, setAssessments] = useState(null);
  const [selected, setSelected] = useState(() => new URLSearchParams(window.location.search).get('avaliacao'));
  const [error, setError] = useState('');
  const [attempt, setAttempt] = useState(0);
  const [signingOut, setSigningOut] = useState(false);
  const expireSession = useCallback(() => setSession({ ...session, user: null }), [session, setSession]);
  const assessment = assessments?.find((item) => String(item.id) === selected) || assessments?.[0];

  useEffect(() => {
    const controller = new AbortController();
    patientRequest('/portal/assessments', { signal: controller.signal })
      .then(setAssessments)
      .catch((failure) => {
        if (failure.name === 'AbortError') return;
        if (failure.status === 401) return expireSession();
        setError(failure.message);
      });
    return () => controller.abort();
  }, [attempt, expireSession]);

  async function logout() {
    setSigningOut(true);
    try {
      setSession(await patientRequest('/portal/logout', { body: {}, csrfToken: session.csrfToken }));
    } catch (failure) {
      setError(failure.message);
    } finally {
      setSigningOut(false);
    }
  }

  return (
    <main className="portal">
      <div className="container portal-shell">
        <header className="portal-heading">
          <div>
            <h1>Área do paciente</h1>
            <SignedInProfile user={session.user} role="patient" />
          </div>
          <button type="button" className="button button--outline" disabled={signingOut} onClick={logout}>
            <LogOut size={17} aria-hidden="true" /> Sair
          </button>
        </header>
        <div className="portal-actions">
          <a className="button" href="/pre-avaliacao">Iniciar APA Online <ArrowRight size={17} aria-hidden="true" /></a>
          <a className="button button--outline" href="/paciente/medicamentos"><Pill size={17} aria-hidden="true" /> Consultar IA sobre medicamentos</a>
        </div>
        <FormMessage error={error} />
        {assessments === null && !error ? <p role="status">Carregando avaliações…</p> : null}
        {assessments === null && error ? <button className="button button--outline" type="button" onClick={() => { setError(''); setAttempt(attempt + 1); }}>Tentar novamente</button> : null}
        {assessments ? (
          <div className="portal-workspace">
            <section className="portal-panel" aria-label="Minhas avaliações">
              <h2>Minhas avaliações</h2>
              {assessments.length === 0 ? <p>Inicie sua APA Online para acompanhar o status e enviar arquivos.</p> : (
                <ul className="portal-assessments">
                  {assessments.map((item) => (
                    <li key={item.id}>
                      <button type="button" aria-pressed={item.id === assessment.id} onClick={() => setSelected(String(item.id))}>
                        <small>APA #{item.id} · {portalDate(item.created_at)}</small>
                        <strong>{item.procedure_name}</strong>
                        <span>{item.status_label}</span>
                      </button>
                    </li>
                  ))}
                </ul>
              )}
            </section>
            {assessment ? (
              <PatientDocuments
                key={assessment.id}
                assessment={assessment}
                csrfToken={session.csrfToken}
                onExpired={expireSession}
              />
            ) : null}
          </div>
        ) : null}
      </div>
    </main>
  );
}

export function PatientMedicationPage({ session, setSession }) {
  const [busy, setBusy] = useState(false);
  const [error, setError] = useState('');
  const [results, setResults] = useState([]);

  async function consult(event) {
    event.preventDefault();
    const data = new FormData(event.currentTarget);
    const medications = data.get('medications').split(/\r?\n/).map((line) => line.trim()).filter(Boolean);
    setError('');
    setResults([]);
    if (!medications.length || medications.length > 10) {
      setError('Informe de 1 a 10 nomes de medicamentos, um por linha.');
      return;
    }

    setBusy(true);
    try {
      setResults(await patientRequest('/portal/medication-guidance', { body: { medications }, csrfToken: session.csrfToken }));
    } catch (failure) {
      if (failure.status === 401) return setSession({ ...session, user: null });
      setError(failure.message);
    } finally {
      setBusy(false);
    }
  }

  return (
    <main className="portal">
      <div className="container portal-shell">
        <a className="portal-back" href="/paciente"><ArrowLeft size={17} aria-hidden="true" /> Área do paciente</a>
        <header className="portal-heading">
          <div>
            <h1>IA para dúvidas sobre medicamentos</h1>
            <p>Prepare perguntas para conversar com a equipe na avaliação pré-anestésica.</p>
            <SignedInProfile user={session.user} role="patient" />
          </div>
        </header>
        <div className="portal-workspace">
          <form className="portal-panel admin-form portal-form" onSubmit={consult}>
            <label>Medicamentos em uso
              <textarea name="medications" rows={6} maxLength={810} aria-describedby="medication-help" required />
            </label>
            <p id="medication-help">Digite até 10 nomes, um por linha. O texto é enviado à OpenAI para preparar as perguntas. Informe apenas nomes de medicamentos.</p>
            <FormMessage error={error} />
            <button type="submit" className="button" disabled={busy}>
              <Pill size={17} aria-hidden="true" /> {busy ? 'Consultando…' : 'Preparar perguntas com IA'}
            </button>
          </form>
          <section className="portal-panel" aria-live="polite">
            <h2>Perguntas para a equipe</h2>
            <p>Confirme com o anestesiologista qualquer mudança no uso dos seus medicamentos.</p>
            {results.map((item, index) => (
              <div className="portal-medication" key={index}>
                <h3>{item.name}</h3>
                <ul>{item.questions.map((question) => <li key={question}>{question}</li>)}</ul>
              </div>
            ))}
          </section>
        </div>
      </div>
    </main>
  );
}
