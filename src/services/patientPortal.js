export async function patientRequest(path, { body, csrfToken, signal } = {}) {
  const headers = { Accept: 'application/json' };
  if (csrfToken) headers['X-CSRF-Token'] = csrfToken;

  const isUpload = body instanceof FormData;
  if (body && !isUpload) headers['Content-Type'] = 'application/json';

  let response;
  try {
    response = await fetch(`/api${path}`, {
      method: body ? 'POST' : 'GET',
      headers,
      body: body && !isUpload ? JSON.stringify(body) : body,
      signal,
    });
  } catch (error) {
    if (error.name === 'AbortError') throw error;
    throw new Error('Não foi possível conectar ao portal. Tente novamente.');
  }

  const payload = await response.json().catch(() => null);
  if (!response.ok || !payload) {
    const message = response.status === 413 ? 'Selecione um arquivo de até 10 MB.' : payload?.error;
    const error = new Error(message || 'Não foi possível concluir a solicitação.');
    error.status = response.status;
    throw error;
  }
  return payload.data;
}
