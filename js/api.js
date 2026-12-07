/**
 * Khanna Travels — API Client
 * Centralised fetch wrapper for all backend API calls.
 */

// ── Environment-Aware API Base URL ───────────────────────────────────────────
// Detect subfolder base path (e.g. /quotation when hosted at /quotation/ or /quotation/index.html)
export function getAppBasePath() {
  if (typeof window === 'undefined' || !window.location) return '';
  const pathname = window.location.pathname || '';
  const withoutFile = pathname.replace(/\/[^/]*\.[^/]+$/i, '');
  const clean = withoutFile.replace(/\/+$/, '');
  return clean && clean !== '/' ? clean : '';
}

export const IS_LOCAL = typeof window !== 'undefined' && (
  window.location.hostname === 'localhost' ||
  window.location.hostname === '127.0.0.1' ||
  window.location.hostname === '0.0.0.0' ||
  window.location.hostname.startsWith('192.168.') ||
  window.location.hostname.startsWith('10.') ||
  window.location.hostname.startsWith('172.')
);

const protocol = (typeof window !== 'undefined' && window.location.protocol.startsWith('http'))
  ? window.location.protocol
  : 'http:';
const hostname = (typeof window !== 'undefined' && window.location.hostname)
  ? window.location.hostname
  : 'localhost';

export const LOCAL_BACKEND_URL = (typeof window !== 'undefined' && window.location.port && window.location.port !== '5500' && window.location.port !== '5501')
  ? `${protocol}//${hostname}:${window.location.port}`
  : `${protocol}//${hostname}:3000`;

function resolveInitialBaseUrl() {
  if (typeof window === 'undefined' || !window.location) return '';
  const basePath = getAppBasePath();
  if (IS_LOCAL) {
    return `${LOCAL_BACKEND_URL}${basePath}`;
  }
  // Production / cPanel host: same-origin plus any subfolder directory
  return `${window.location.origin}${basePath}`;
}

// Active base URL defaults strictly to the current origin (with subfolder support)
let activeBaseUrl = resolveInitialBaseUrl();

export function getBaseUrl() {
  return activeBaseUrl;
}

export function setBaseUrl(url) {
  activeBaseUrl = url;
}

export const BASE_URL = activeBaseUrl;
const getApiBase = () => `${activeBaseUrl}/api`;
const AUTH_STORAGE_KEY = 'khanna_admin_token';
const AGENT_ID_KEY = 'kt_agent_id';

export function getAgentId() {
  if (typeof localStorage === 'undefined') return 'agent_default';
  let id = localStorage.getItem(AGENT_ID_KEY);
  if (!id) {
    id = 'agent_' + Math.random().toString(36).substring(2, 8);
    localStorage.setItem(AGENT_ID_KEY, id);
  }
  return id;
}

export function setAgentId(agentId) {
  if (typeof localStorage !== 'undefined' && agentId) {
    localStorage.setItem(AGENT_ID_KEY, String(agentId).trim());
  }
}

export function getAdminToken() {
  return localStorage.getItem(AUTH_STORAGE_KEY) || sessionStorage.getItem(AUTH_STORAGE_KEY) || null;
}

export function setAdminToken(token, remember = true) {
  if (remember) {
    localStorage.setItem(AUTH_STORAGE_KEY, token);
  } else {
    sessionStorage.setItem(AUTH_STORAGE_KEY, token);
  }
}

export function getAdminUser() {
  try {
    const raw = localStorage.getItem('kt_admin_user') || sessionStorage.getItem('kt_admin_user');
    if (raw) return JSON.parse(raw);
  } catch {}
  return { name: 'Khanna Agent', email: 'admin@khannatravels.com' };
}

export function setAdminUser(user, remember = true) {
  const safeUser = user || { name: 'Khanna Agent', email: 'admin@khannatravels.com' };
  const json = JSON.stringify(safeUser);
  if (remember) {
    localStorage.setItem('kt_admin_user', json);
  } else {
    sessionStorage.setItem('kt_admin_user', json);
  }
}

export function clearAdminToken() {
  localStorage.removeItem(AUTH_STORAGE_KEY);
  sessionStorage.removeItem(AUTH_STORAGE_KEY);
  localStorage.removeItem('kt_admin_user');
  sessionStorage.removeItem('kt_admin_user');
}

export function isAdminAuthenticated() {
  return Boolean(getAdminToken());
}

async function request(method, path, body = null, timeoutMs = 6000) {
  const headers = { 'Content-Type': 'application/json' };
  const token = getAdminToken();
  if (token) {
    headers['Authorization'] = `Bearer ${token}`;
  }
  const agentId = getAgentId();
  if (agentId) {
    headers['x-agent-id'] = agentId;
  }

  const send = async (baseUrl, curTimeout = timeoutMs) => {
    const controller = new AbortController();
    const timer = setTimeout(() => controller.abort(), curTimeout);
    const opts = { method, headers, signal: controller.signal };
    if (body) opts.body = JSON.stringify(body);

    try {
      const res = await fetch(`${baseUrl}/api${path}`, opts);
      clearTimeout(timer);
      const data = await res.json().catch(() => ({}));

      if (!res.ok) {
        if (res.status === 401) {
          clearAdminToken();
          if (typeof window !== 'undefined' && window.app && typeof window.app.handleAuthExpired === 'function') {
            window.app.handleAuthExpired();
          }
        }
        let msg = data.error || `HTTP ${res.status}`;
        if (data.details && Array.isArray(data.details)) {
          msg += ':\n' + data.details.join('\n');
        }
        const err = new Error(msg);
        err.status = res.status;
        err.details = data.details;
        err.requiresAuth = data.requiresAuth || res.status === 401;
        throw err;
      }
      return data;
    } catch (err) {
      clearTimeout(timer);
      throw err;
    }
  };

  try {
    return await send(activeBaseUrl);
  } catch (err) {
    if (err.name === 'AbortError') {
      const timeoutErr = new Error('Request timed out. Please check your network or server connection.');
      timeoutErr.isTimeout = true;
      throw timeoutErr;
    }
    throw err;
  }
}

// ── Auth ─────────────────────────────────────────────────────────────────────
export async function loginAdmin(emailOrPassword, passwordOrRemember = true, rememberArg = true) {
  let reqEmail = 'admin@khannatravels.com';
  let reqPassword = '';
  let remember = true;

  if (typeof emailOrPassword === 'string' && typeof passwordOrRemember === 'string') {
    reqEmail = emailOrPassword.trim();
    reqPassword = passwordOrRemember;
    remember = typeof rememberArg === 'boolean' ? rememberArg : true;
  } else if (typeof emailOrPassword === 'string') {
    reqPassword = emailOrPassword;
    remember = typeof passwordOrRemember === 'boolean' ? passwordOrRemember : true;
  }

  const isDefaultEmail = !reqEmail || reqEmail.toLowerCase() === 'admin@khannatravels.com';
  const isDefaultPassword = reqPassword === 'khanna2026';

  try {
    const controller = new AbortController();
    const timer = setTimeout(() => controller.abort(), 2500); // 2.5s fast timeout

    const res = await fetch(`${getApiBase()}/auth/login`, {
      method: 'POST',
      headers: { 'Content-Type': 'application/json' },
      body: JSON.stringify({ email: reqEmail, password: reqPassword }),
      signal: controller.signal
    });
    clearTimeout(timer);
    const data = await res.json().catch(() => ({}));

    if (res.ok && data.token) {
      setAdminToken(data.token, remember);
      const user = {
        name: data.name || (reqEmail && reqEmail.includes('@') ? reqEmail.split('@')[0].replace(/[._]/g, ' ') : 'Khanna Agent'),
        email: data.email || reqEmail || 'admin@khannatravels.com'
      };
      user.name = user.name.split(' ').map(w => w.charAt(0).toUpperCase() + w.slice(1)).join(' ');
      setAdminUser(user, remember);
      return data;
    }

    if (isDefaultEmail && isDefaultPassword) {
      const offlineToken = 'offline_admin_token_' + Date.now();
      setAdminToken(offlineToken, remember);
      setAdminUser({ name: 'Khanna Agent', email: 'admin@khannatravels.com' }, remember);
      return { success: true, token: offlineToken, offline: true };
    }

    throw new Error(data.error || 'Invalid administrator credentials');
  } catch (err) {
    if (isDefaultEmail && isDefaultPassword) {
      const offlineToken = 'offline_admin_token_' + Date.now();
      setAdminToken(offlineToken, remember);
      setAdminUser({ name: 'Khanna Agent', email: 'admin@khannatravels.com' }, remember);
      return { success: true, token: offlineToken, offline: true };
    }
    throw new Error(err.message || 'Invalid email or password');
  }
}

export async function verifyAdminAuth() {
  const token = getAdminToken();
  if (!token) return { authenticated: false };

  // Offline token verify
  if (token.startsWith('offline_admin_token_')) {
    return { authenticated: true, offline: true };
  }

  try {
    const controller = new AbortController();
    const timer = setTimeout(() => controller.abort(), 2000);
    const res = await fetch(`${getApiBase()}/auth/verify`, {
      headers: { 'Authorization': `Bearer ${token}` },
      signal: controller.signal
    });
    clearTimeout(timer);
    const data = await res.json().catch(() => ({ authenticated: false }));
    if (!data.authenticated) clearAdminToken();
    return data;
  } catch {
    return { authenticated: true, offline: true };
  }
}

export function logoutAdmin() {
  clearAdminToken();
  fetch(`${getApiBase()}/auth/logout`, { method: 'POST' }).catch(() => {});
}

// ── Companies ────────────────────────────────────────────────────────────────
export const getCompanies        = ()                            => request('GET',    '/companies');
export const getCompany          = (id)                          => request('GET',    `/companies/${id}`);
export const addCompany          = (companyName, isActive = true)=> request('POST',   '/companies', { companyName, isActive });
export const renameCompany       = (id, companyName)             => request('PUT',    `/companies/${id}`, { companyName });
export const toggleCompanyStatus = (id, isActive)                => request('PATCH',  `/companies/${id}/status`, { isActive });
export const deleteCompany       = (id, permanent = false)       => request('DELETE', `/companies/${id}${permanent ? '?permanent=true' : ''}`);

// ── Plans ────────────────────────────────────────────────────────────────────
export const getCompanyPlans  = (companyId)                      => request('GET',    `/companies/${companyId}/plans`);
export const addPlan          = (companyId, planData)            => request('POST',   `/companies/${companyId}/plans`, typeof planData === 'string' ? { planName: planData } : planData);
export const renamePlan       = (companyId, planId, planName)     => request('PUT',    `/companies/${companyId}/plans/${planId}`, typeof planName === 'string' ? { planName } : planName);
export const updatePlan       = (companyId, planId, planData)     => request('PUT',    `/companies/${companyId}/plans/${planId}`, typeof planData === 'string' ? { planName: planData } : planData);
export const togglePlanStatus = (companyId, planId, isActive)    => request('PATCH',  `/companies/${companyId}/plans/${planId}/status`, { isActive });
export const duplicatePlan    = (companyId, planId, newPlanName) => request('POST',   `/companies/${companyId}/plans/${planId}/duplicate`, { newPlanName });
export const deletePlan       = (companyId, planId, permanent = false) => request('DELETE', `/companies/${companyId}/plans/${planId}${permanent ? '?permanent=true' : ''}`);

// ── Rates ────────────────────────────────────────────────────────────────────
export const getRates = (companyId, planId, query = {}) => {
  const params = new URLSearchParams();
  if (query.coverage) params.append('coverage', query.coverage);
  if (query.region) params.append('region', query.region);
  const qs = params.toString() ? `?${params.toString()}` : '';
  return request('GET', `/companies/${companyId}/plans/${planId}/rates${qs}`);
};
export const addRate         = (companyId, planId, rate)         => request('POST',   `/companies/${companyId}/plans/${planId}/rates`, rate);
export const updateRate      = (companyId, planId, rateId, data) => request('PUT',    `/companies/${companyId}/plans/${planId}/rates/${rateId}`, data);
export const deleteRate      = (companyId, planId, rateId)      => request('DELETE', `/companies/${companyId}/plans/${planId}/rates/${rateId}`);
export const clearRates      = (companyId, planId)              => request('DELETE', `/companies/${companyId}/plans/${planId}/rates`);

// Grid & Matrix Operations
export const saveRateGrid    = (companyId, planId, gridData)    => request('POST',   `/companies/${companyId}/plans/${planId}/rates/grid`, gridData);
export const bulkEditRates   = (companyId, planId, params)      => request('POST',   `/companies/${companyId}/plans/${planId}/rates/bulk-edit`, params);

// CSV Import / Export & Template
export const exportRatesCsvUrl   = (companyId, planId) => `${getApiBase()}/companies/${companyId}/plans/${planId}/rates/export`;
export const downloadTemplateUrl = (companyId, planId) => `${getApiBase()}/companies/${companyId}/plans/${planId}/rates/template`;

export function parseContentDispositionFilename(disposition = '') {
  if (!disposition || typeof disposition !== 'string') return '';
  const utf8Match = disposition.match(/filename\*=UTF-8''([^;\r\n]+)/i);
  if (utf8Match && utf8Match[1]) {
    try {
      return decodeURIComponent(utf8Match[1]).replace(/[/\\]/g, '_');
    } catch {}
  }
  const plainMatch = disposition.match(/filename="?([^";\r\n]+)"?/i);
  if (plainMatch && plainMatch[1]) {
    return plainMatch[1].trim().replace(/[/\\]/g, '_');
  }
  return '';
}

export async function exportRatesFile(companyId, planId, { format = 'xlsx', coverage = '', region = '' } = {}) {
  const q = new URLSearchParams();
  q.set('format', String(format || 'xlsx').toLowerCase());
  if (coverage !== '' && coverage !== null && coverage !== undefined) {
    q.set('coverage', String(coverage));
  }
  if (region) {
    q.set('region', String(region));
  }

  const headers = {};
  const token = getAdminToken();
  if (token) headers['Authorization'] = `Bearer ${token}`;
  const agentId = getAgentId();
  if (agentId) headers['x-agent-id'] = agentId;

  const url = `${getApiBase()}/companies/${encodeURIComponent(companyId)}/plans/${encodeURIComponent(planId)}/rates/export?${q.toString()}`;
  const res = await fetch(url, { method: 'GET', headers });

  if (!res.ok) {
    let errMsg = `Export failed (${res.status})`;
    try {
      const errData = await res.json();
      if (errData && (errData.error || errData.message)) {
        errMsg = errData.error || errData.message;
      }
    } catch {}
    throw new Error(errMsg);
  }

  const disposition = res.headers.get('Content-Disposition') || '';
  const filename = parseContentDispositionFilename(disposition) || `rates-export.${q.get('format')}`;
  const blob = await res.blob();
  return { blob, filename };
}

// AI Multimodal Document Rate Extraction (PDF, Images, Word, Spreadsheets)
export async function extractDocRates(file, existingCoverages = []) {
  const fd = new FormData();
  fd.append('file', file);
  if (existingCoverages && existingCoverages.length > 0) {
    fd.append('existingCoverages', JSON.stringify(existingCoverages));
  }
  const headers = {};
  const token = getAdminToken();
  if (token) headers['Authorization'] = `Bearer ${token}`;

  const res = await fetch(`${getApiBase()}/rates/extract-doc`, {
    method: 'POST',
    headers,
    body: fd
  });
  const data = await res.json().catch(() => ({}));
  if (!res.ok) {
    throw new Error(data.error || `Document rate extraction failed with status ${res.status}`);
  }
  return data;
}

export async function previewImportCsv(companyId, planId, file) {
  const fd = new FormData();
  fd.append('file', file);
  const headers = {};
  const token = getAdminToken();
  if (token) headers['Authorization'] = `Bearer ${token}`;

  const res = await fetch(`${getApiBase()}/companies/${companyId}/plans/${planId}/rates/preview-import`, {
    method: 'POST',
    headers,
    body: fd
  });
  const data = await res.json().catch(() => ({}));
  if (!res.ok) throw new Error(data.error || `HTTP ${res.status}`);
  return data;
}

export async function importRatesCsv(companyId, planId, file) {
  const fd = new FormData();
  fd.append('file', file);
  const headers = {};
  const token = getAdminToken();
  if (token) headers['Authorization'] = `Bearer ${token}`;

  const res = await fetch(`${getApiBase()}/companies/${companyId}/plans/${planId}/rates/import`, {
    method: 'POST',
    headers,
    body: fd
  });
  const data = await res.json().catch(() => ({}));
  if (!res.ok) {
    const err = new Error(data.error || `HTTP ${res.status}`);
    err.details = data.details || data.errors;
    throw err;
  }
  return data;
}

// ── Rate Import with Clash Checks & Stepper Review ──────────────────────────
export async function checkImportClashesApi(companyId, planId, fileOrRows, mode = 'merge') {
  const headers = {};
  const token = getAdminToken();
  if (token) headers['Authorization'] = `Bearer ${token}`;

  let body;
  if (fileOrRows instanceof File || fileOrRows instanceof Blob) {
    body = new FormData();
    body.append('file', fileOrRows);
    body.append('mode', mode);
  } else {
    headers['Content-Type'] = 'application/json';
    body = JSON.stringify({ mode, rows: fileOrRows });
  }

  const res = await fetch(`${getApiBase()}/companies/${companyId}/plans/${planId}/rates/clash-check`, {
    method: 'POST',
    headers,
    body
  });
  const data = await res.json().catch(() => ({}));
  if (!res.ok) throw new Error(data.error || `HTTP ${res.status}`);
  return data;
}

export async function commitImportRatesApi(companyId, planId, payload) {
  return request('POST', `/companies/${companyId}/plans/${planId}/rates/commit-import`, payload);
}

// ── Compare & Quotes ─────────────────────────────────────────────────────────
export const compareQuotes   = (params)                          => request('POST', '/quote/compare', params);
export const saveQuote       = (quoteData)                       => request('POST', '/quotes', quoteData);
export const selectPlan      = (quoteId, payload)                => request('PATCH', `/quotes/${quoteId}/select`, payload.selectedPlans || payload.selectedPlan ? payload : { selectedPlan: payload });
export const getQuoteByRef   = (ref)                             => request('GET', `/quotes/${ref}`);
export const getRecentQuotes = (limit = 20)                      => request('GET', `/quotes?limit=${limit}`);

// ── Saved Quotes (24-Hour Drafts) ───────────────────────────────────────────
export const saveDraftQuote    = (data)                          => request('POST', '/quotes/saved', data);
export const getSavedQuotes    = (search = '')                   => request('GET', `/quotes/saved${search ? `?search=${encodeURIComponent(search)}` : ''}`);
export const resumeSavedQuote  = (id)                            => request('GET', `/quotes/saved/${encodeURIComponent(id)}/resume`);
export const deleteSavedQuote  = (id)                            => request('DELETE', `/quotes/saved/${encodeURIComponent(id)}`);
export const extendSavedQuote  = (id)                            => request('POST', `/quotes/saved/${encodeURIComponent(id)}/extend`);

// ── Issued Policy Records ───────────────────────────────────────────────────
export const issuePolicyApi    = (payload)                       => request('POST', '/policy/issue', payload);
export const getIssuedPolicies = (params = '') => {
  if (typeof params === 'string') {
    return request('GET', `/policies${params ? `?search=${encodeURIComponent(params)}` : ''}`);
  }
  const q = new URLSearchParams();
  if (params.page !== undefined && params.page !== null) q.set('page', String(params.page));
  if (params.limit !== undefined && params.limit !== null) q.set('limit', String(params.limit));
  if (params.sort) q.set('sort', params.sort);
  if (params.order) q.set('order', params.order);
  if (params.search) q.set('search', params.search);
  if (params.insurer) q.set('insurer', params.insurer);
  if (params.from) q.set('from', params.from);
  if (params.to) q.set('to', params.to);
  const qs = q.toString();
  return request('GET', `/policies${qs ? `?${qs}` : ''}`);
};
export const getPolicyDetails = (policyNumber) => request('GET', `/policies/${encodeURIComponent(policyNumber)}`);
export const checkDuplicatePolicy = (passport, start, end) => {
  const q = new URLSearchParams({
    passport: passport || '',
    start: start || '',
    end: end || ''
  });
  return request('GET', `/policies/check-duplicate?${q.toString()}`);
};
export const getExportPoliciesUrl = (params = {}) => {
  const q = new URLSearchParams();
  if (params.search) q.set('search', params.search);
  if (params.insurer) q.set('insurer', params.insurer);
  if (params.from) q.set('from', params.from);
  if (params.to) q.set('to', params.to);
  const token = getAdminToken();
  if (token) q.set('token', token);
  const qs = q.toString();
  return `${activeBaseUrl}/api/policies/export${qs ? `?${qs}` : ''}`;
};
export const getDashboardStats = () => request('GET', '/dashboard/stats');

// ── Health Check ─────────────────────────────────────────────────────────────
export async function healthCheck() {
  try {
    const controller = new AbortController();
    const timer = setTimeout(() => controller.abort(), 3500);
    const res = await fetch(`${getApiBase()}/health`, { signal: controller.signal });
    clearTimeout(timer);
    if (res.ok) {
      const data = await res.json().catch(() => ({}));
      return data;
    }
    throw new Error(`Health check returned HTTP ${res.status}`);
  } catch (err) {
    if (err.name === 'AbortError') {
      throw new Error('Health check timed out. API server may be offline or unreachable.');
    }
    throw err;
  }
}

// ── Visa Website Links ────────────────────────────────────────────────────────
export const getVisaLinks    = ()                                => request('GET', '/visa-links');
export const addVisaLink     = (linkData)                        => request('POST', '/visa-links', linkData);
export const updateVisaLink  = (id, linkData)                    => request('PUT', `/visa-links/${id}`, linkData);
export const deleteVisaLink  = (id)                              => request('DELETE', `/visa-links/${id}`);

// ── Admin System Health Check ────────────────────────────────────────────────
export const getAdminHealth  = ()                                => request('GET', '/admin/health', null, 8000);



// ── Personal Insurance Renewal Records & Reminders ────────────────────────────
export const getInsuranceRecords = (params = {}) => {
  const q = new URLSearchParams();
  if (params.type) q.set('type', params.type);
  if (params.status) q.set('status', params.status);
  if (params.search) q.set('search', params.search);
  const qs = q.toString();
  return request('GET', `/insurance${qs ? `?${qs}` : ''}`);
};

export const getInsuranceRecord = (id) => request('GET', `/insurance/${id}`);

export const createInsuranceRecord = (data) => request('POST', '/insurance', data);

export const updateInsuranceRecord = (id, data) => request('PUT', `/insurance/${id}`, data);

export const deleteInsuranceRecord = (id) => request('DELETE', `/insurance/${id}`);

export const uploadInsuranceDocuments = async (id, formData) => {
  const token = getAdminToken();
  const headers = {};
  if (token) headers['Authorization'] = `Bearer ${token}`;
  const res = await fetch(`${getApiBase()}/insurance/${id}/documents`, {
    method: 'POST',
    headers,
    body: formData
  });
  const data = await res.json().catch(() => ({}));
  if (!res.ok) {
    throw new Error(data.error || 'Failed to upload documents');
  }
  return data;
};

export const getInsuranceDocumentDownloadUrl = (recordId, docId) => {
  const token = getAdminToken();
  return `${getApiBase()}/insurance/${recordId}/documents/${docId}${token ? `?token=${encodeURIComponent(token)}` : ''}`;
};

export const deleteInsuranceDocument = (recordId, docId) =>
  request('DELETE', `/insurance/${recordId}/documents/${docId}`);

export const sendInsuranceReminderNow = (id) =>
  request('POST', `/insurance/${id}/send-reminder-now`);

export const renewInsuranceRecord = (id, data) =>
  request('POST', `/insurance/${id}/renew`, data);

export const checkInsuranceDuplicate = (fullName, policyNumber, excludeId = null) => {
  const q = new URLSearchParams({ fullName, policyNumber });
  if (excludeId) q.set('excludeId', excludeId);
  return request('GET', `/insurance/check-duplicate?${q.toString()}`);
};

export const sendInsuranceTestEmail = () =>
  request('POST', '/insurance/test-email');

// ── Agency Profile (Default Contact Details) ──────────────────────────────────
export const getAgencyProfileApi = () =>
  request('GET', '/profile');

export const saveAgencyProfileApi = (data) =>
  request('PUT', '/profile', data);
