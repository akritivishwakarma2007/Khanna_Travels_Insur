/**
 * js/extractionStorage.js
 * Stores extracted passport data (Individual & Group) with 24-hour TTL.
 * Automatically purges records older than 24 hours on load and on every fetch.
 */

const SAVED_EXTRACTIONS_KEY = 'kt_saved_extractions_v1';
const TTL_MS = 24 * 60 * 60 * 1000;

export function purgeExpiredExtractions(nowMs = Date.now()) {
  try {
    const raw = localStorage.getItem(SAVED_EXTRACTIONS_KEY);
    if (!raw) return [];
    const list = JSON.parse(raw);
    if (!Array.isArray(list)) {
      localStorage.removeItem(SAVED_EXTRACTIONS_KEY);
      return [];
    }

    const active = list.filter(item => {
      if (!item) return false;
      const createdAt = Number(item.createdAt || 0);
      const expiresAt = Number(item.expiresAt || (createdAt ? createdAt + TTL_MS : 0));
      return expiresAt > nowMs && (nowMs - createdAt) < TTL_MS;
    });

    if (active.length !== list.length) {
      localStorage.setItem(SAVED_EXTRACTIONS_KEY, JSON.stringify(active));
    }
    return active;
  } catch (e) {
    console.warn('[extractionStorage] Error purging expired records:', e);
    return [];
  }
}

export function getSavedExtractions() {
  return purgeExpiredExtractions(Date.now());
}

export function saveExtractionRecord(payload) {
  const nowMs = Date.now();
  const list = purgeExpiredExtractions(nowMs);
  const id = payload.id || `EXT-${nowMs}-${Math.random().toString(36).slice(2, 6).toUpperCase()}`;

  const record = {
    id,
    mode: payload.mode === 'group' ? 'group' : 'individual',
    label: payload.label || 'Passport Extraction',
    traveller: payload.traveller || null,
    travellers: Array.isArray(payload.travellers) ? payload.travellers : [],
    excelHeader: payload.excelHeader || null,
    createdAt: nowMs,
    expiresAt: nowMs + TTL_MS
  };

  const filtered = list.filter(r => r.id !== id);
  filtered.unshift(record);
  try {
    localStorage.setItem(SAVED_EXTRACTIONS_KEY, JSON.stringify(filtered));
  } catch (e) {
    console.warn('[extractionStorage] Failed saving extraction record:', e);
  }
  return record;
}

export function deleteSavedExtraction(id) {
  const list = purgeExpiredExtractions(Date.now()).filter(r => r.id !== id);
  try {
    localStorage.setItem(SAVED_EXTRACTIONS_KEY, JSON.stringify(list));
  } catch {}
  return list;
}

export function formatRemainingTime(expiresAtMs, nowMs = Date.now()) {
  const diffMs = Math.max(0, Number(expiresAtMs) - nowMs);
  if (diffMs <= 0) return 'Expired';
  const totalMinutes = Math.floor(diffMs / 60000);
  const hours = Math.floor(totalMinutes / 60);
  const minutes = totalMinutes % 60;
  return `Expires in ${hours}h ${minutes}m`;
}
