/**
 * js/profileService.js
 * Manages Agency Profile (Default Contact Number, Default Email, Default Address).
 * Persists to localStorage AND syncs with backend /api/profile when available.
 */
import { getAgencyProfileApi, saveAgencyProfileApi, isAdminAuthenticated } from './api.js';
import { StorageManager } from './storage.js';

const PROFILE_STORAGE_KEY = 'kt_agency_profile_v1';

const EMPTY_PROFILE = {
  contactNumber: '',
  email: '',
  address: '',
  updatedAt: null
};

export function getAgencyProfile() {
  try {
    const raw = localStorage.getItem(PROFILE_STORAGE_KEY);
    if (raw) {
      const parsed = JSON.parse(raw);
      if (parsed && typeof parsed === 'object') {
        return {
          contactNumber: String(parsed.contactNumber || '').trim(),
          email: String(parsed.email || '').trim(),
          address: String(parsed.address || '').trim(),
          updatedAt: parsed.updatedAt || null
        };
      }
    }
  } catch (e) {
    console.warn('[profileService] Could not read profile from localStorage:', e);
  }
  return { ...EMPTY_PROFILE };
}

export function setAgencyProfileLocal(profile) {
  const clean = {
    contactNumber: String(profile?.contactNumber || '').trim(),
    email: String(profile?.email || '').trim(),
    address: String(profile?.address || '').trim(),
    updatedAt: profile?.updatedAt || new Date().toISOString()
  };

  try {
    localStorage.setItem(PROFILE_STORAGE_KEY, JSON.stringify(clean));
  } catch (e) {
    console.warn('[profileService] Could not write profile to localStorage:', e);
  }

  // Keep StorageManager broker settings in sync
  try {
    const settings = StorageManager.getSettings();
    settings.brokerPhone = clean.contactNumber;
    settings.brokerEmail = clean.email;
    settings.brokerAddress = clean.address;
    StorageManager.saveSettings(settings);
  } catch {}

  return clean;
}

export function isProfileComplete(profile = getAgencyProfile()) {
  return Boolean(
    profile &&
    String(profile.contactNumber || '').trim() &&
    String(profile.email || '').trim() &&
    String(profile.address || '').trim()
  );
}

export async function loadAgencyProfileFromServer() {
  try {
    const res = await getAgencyProfileApi();
    if (res && res.profile) {
      const srv = res.profile;
      const hasSrvValues = Boolean(srv.contactNumber || srv.email || srv.address);
      const local = getAgencyProfile();
      // Only overwrite local cache if server has data or local is empty
      if (hasSrvValues || !isProfileComplete(local)) {
        return setAgencyProfileLocal(srv);
      }
    }
  } catch (e) {
    // Offline or endpoint unavailable; localStorage remains source of truth
  }
  return getAgencyProfile();
}

export async function saveAgencyProfile(profileInput) {
  const clean = {
    contactNumber: String(profileInput?.contactNumber || '').trim(),
    email: String(profileInput?.email || '').trim(),
    address: String(profileInput?.address || '').trim()
  };

  // Always persist locally first
  setAgencyProfileLocal(clean);

  // Persist to database when admin is authenticated
  if (isAdminAuthenticated()) {
    try {
      const res = await saveAgencyProfileApi(clean);
      if (res && res.profile) {
        return {
          profile: setAgencyProfileLocal(res.profile),
          syncedToServer: true
        };
      }
    } catch (e) {
      return {
        profile: getAgencyProfile(),
        syncedToServer: false,
        serverError: e.message
      };
    }
  }

  return {
    profile: getAgencyProfile(),
    syncedToServer: false
  };
}
