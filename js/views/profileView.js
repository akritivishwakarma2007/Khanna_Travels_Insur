/**
 * js/views/profileView.js
 * Agency Profile Page (#profile / /profile), opened by clicking the app logo.
 * Stores Default Contact Number, Default Email, and Default Address.
 */
import {
  getAgencyProfile,
  saveAgencyProfile,
  loadAgencyProfileFromServer,
  isProfileComplete
} from '../profileService.js';
import { isAdminAuthenticated } from '../api.js';

export class ProfileView {
  constructor(app) {
    this.app = app;
    this.formDraft = null;
    this.isSaving = false;
  }

  _escape(str) {
    if (str === null || str === undefined) return '';
    return String(str)
      .replace(/&/g, '&amp;')
      .replace(/</g, '&lt;')
      .replace(/>/g, '&gt;')
      .replace(/"/g, '&quot;')
      .replace(/'/g, '&#39;');
  }

  async initData() {
    await loadAgencyProfileFromServer();
    if (!this.formDraft) {
      this.formDraft = { ...getAgencyProfile() };
    }
    this.renderView();
  }

  renderView() {
    const appEl = document.getElementById('app');
    if (appEl && this.app?.currentView === 'profile') {
      appEl.innerHTML = this.render();
      this.attachEvents(appEl);
    }
  }

  render() {
    const profile = this.formDraft || getAgencyProfile();
    const complete = isProfileComplete(profile);
    const isAuthed = isAdminAuthenticated();

    return `
      <div class="personal-view-container" id="profileViewApp" style="max-width: 760px; margin: 0 auto; padding: 24px 16px;">
        <header class="personal-header" style="margin-bottom: 20px;">
          <div>
            <h1 class="personal-title">Agency Profile</h1>
            <p class="personal-subtitle">
              Default contact details used in Excel headers, quote templates, and outgoing emails.
            </p>
          </div>
          <button type="button" class="btn btn-secondary" id="btnProfileBackHome" style="height: 38px; padding: 0 16px; font-weight: 700;">
            ← Back to Quotes
          </button>
        </header>

        ${!complete ? `
          <div style="margin-bottom: 18px; padding: 12px 16px; background: #fffbeb; border: 1px solid #fde68a; border-radius: 10px; color: #92400e; font-size: 13.5px; font-weight: 600;">
            ⚠️ Please complete your contact number, email, and address below so Excel exports and emails include your details.
          </div>
        ` : ''}

        <section style="background: #ffffff; border: 1px solid var(--line, #dbe3ee); border-radius: 16px; padding: 24px; box-shadow: 0 4px 16px rgba(20, 35, 63, 0.04);">
          <form id="agencyProfileForm" novalidate onsubmit="return false;">
            <div class="form-group" style="margin-bottom: 18px;">
              <label class="form-label form-label-required" for="profContactNumber">Default Contact Number</label>
              <input
                type="tel"
                id="profContactNumber"
                class="form-input"
                placeholder="e.g. +91 9876543210"
                value="${this._escape(profile.contactNumber)}"
                style="width: 100%;"
                required
              />
            </div>

            <div class="form-group" style="margin-bottom: 18px;">
              <label class="form-label form-label-required" for="profEmail">Default Email</label>
              <input
                type="email"
                id="profEmail"
                class="form-input"
                placeholder="e.g. contact@youragency.com"
                value="${this._escape(profile.email)}"
                style="width: 100%;"
                required
              />
              <span style="font-size: 12px; color: var(--muted, #566883); margin-top: 4px;">
                Used as the reply-to/sender contact address in emails and in Group Excel rows.
              </span>
            </div>

            <div class="form-group" style="margin-bottom: 22px;">
              <label class="form-label form-label-required" for="profAddress">Default Address</label>
              <textarea
                id="profAddress"
                class="form-textarea"
                rows="3"
                placeholder="Office street address, city, state, PIN code"
                style="width: 100%;"
                required
              >${this._escape(profile.address)}</textarea>
            </div>

            ${!isAuthed ? `
              <div style="margin-bottom: 16px; padding: 10px 14px; background: var(--tint, #f3f6fb); border: 1px solid var(--line, #dbe3ee); border-radius: 8px; font-size: 12.5px; color: var(--muted, #566883);">
                ℹ️ Not signed in as Admin: changes will save locally in this browser. Sign in to sync to the database as well.
              </div>
            ` : ''}

            <div style="display: flex; justify-content: flex-end; gap: 12px; border-top: 1px solid var(--line, #dbe3ee); padding-top: 18px;">
              <button
                type="submit"
                class="btn-modal-submit"
                id="btnSaveAgencyProfile"
                ${this.isSaving ? 'disabled' : ''}
              >
                ${this.isSaving ? 'Saving...' : 'Save Profile'}
              </button>
            </div>
          </form>
        </section>
      </div>
    `;
  }

  attachEvents(container) {
    if (!container) return;

    const btnBack = container.querySelector('#btnProfileBackHome');
    if (btnBack) {
      btnBack.addEventListener('click', (e) => {
        e.preventDefault();
        this.app?.navigate('quote');
      });
    }

    const inPhone = container.querySelector('#profContactNumber');
    const inEmail = container.querySelector('#profEmail');
    const inAddr = container.querySelector('#profAddress');

    const syncDraft = () => {
      this.formDraft = {
        contactNumber: inPhone ? inPhone.value : '',
        email: inEmail ? inEmail.value : '',
        address: inAddr ? inAddr.value : ''
      };
    };

    [inPhone, inEmail, inAddr].forEach(el => {
      if (el) el.addEventListener('input', syncDraft);
    });

    const form = container.querySelector('#agencyProfileForm');
    if (form) {
      form.addEventListener('submit', async (e) => {
        e.preventDefault();
        syncDraft();

        const contactNumber = (this.formDraft.contactNumber || '').trim();
        const email = (this.formDraft.email || '').trim();
        const address = (this.formDraft.address || '').trim();

        if (!contactNumber) {
          this.app?.showToast?.('Please enter a Default Contact Number.', 'warning');
          inPhone?.focus();
          return;
        }
        if (!email || !/^[^\s@]+@[^\s@]+\.[^\s@]+$/.test(email)) {
          this.app?.showToast?.('Please enter a valid Default Email.', 'warning');
          inEmail?.focus();
          return;
        }
        if (!address) {
          this.app?.showToast?.('Please enter a Default Address.', 'warning');
          inAddr?.focus();
          return;
        }

        this.isSaving = true;
        const btnSave = container.querySelector('#btnSaveAgencyProfile');
        if (btnSave) {
          btnSave.disabled = true;
          btnSave.textContent = 'Saving...';
        }

        try {
          const result = await saveAgencyProfile({ contactNumber, email, address });
          this.formDraft = { ...result.profile };
          this.app?.updateTopBar?.();
          if (result.serverError) {
            this.app?.showToast?.(`Saved locally (server sync note: ${result.serverError})`, 'warning');
          } else {
            this.app?.showToast?.('Profile saved successfully!', 'success');
          }
          this.renderView();
        } finally {
          this.isSaving = false;
        }
      });
    }
  }
}
