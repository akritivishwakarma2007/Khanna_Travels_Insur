/**
 * Khanna Travels — Application Router & Access Controller
 * Public Views: 'quote', 'visa', 'login'
 * Admin Views: 'quote', 'visa', 'documents', 'admin'
 */
import { QuoteView } from './quoteView.js?v=4.3';
import { VisaLinksView } from './views/visaLinksView.js';
import { PlansRatesView } from './views/plansRatesView.js?v=3.7';
import { SettingsView } from './views/settingsView.js';
import { LoginView } from './views/loginView.js?v=2.1';
import { IssuePolicyView } from './views/issuePolicyView.js?v=4.4';
import { IssuedPoliciesView } from './views/issuedPoliciesView.js?v=1.0';
import { DashboardView } from './views/dashboardView.js';
import { PersonalView } from './views/personalView.js?v=2.0';
import { ProfileView } from './views/profileView.js?v=1.1';
import { healthCheck, getAdminHealth, isAdminAuthenticated, logoutAdmin, getAdminUser } from './api.js';
import { StorageManager } from './storage.js';
import { showToast, showConfirmModal } from './uiHelpers.js';
import { loadAgencyProfileFromServer, isProfileComplete } from './profileService.js';
import { purgeExpiredExtractions } from './extractionStorage.js';

class App {
  constructor() {
    StorageManager.init();
    purgeExpiredExtractions();
    this.dbHealthStatus = 'connected';
    this.views = {
      quote: new QuoteView(this),
      visa: new VisaLinksView(this),
      'issue-policy': new IssuePolicyView(this),
      dashboard: new DashboardView(this),
      policies: new IssuedPoliciesView(this),
      admin: new PlansRatesView(this),
      settings: new SettingsView(this),
      personal: new PersonalView(this),
      profile: new ProfileView(this),
      login: new LoginView(this)
    };
    this.currentView = null;
    this.toastContainer = document.getElementById('toastContainer');
    this._themeMediaQuery = (typeof window !== 'undefined' && typeof window.matchMedia === 'function')
      ? window.matchMedia('(prefers-color-scheme: dark)')
      : null;

    this._initTheme();
    this._setupNav();
    this._checkDbStatus();

    // Load agency profile from backend & refresh missing-profile banner
    loadAgencyProfileFromServer().then(() => {
      this._updateProfileBanner();
      if (this.currentView === 'profile' || this.currentView === 'issue-policy') {
        this.render();
      }
    }).catch(() => {});

    // Periodic check every 5 minutes for header dot
    setInterval(() => {
      this._checkDbStatus();
    }, 5 * 60 * 1000);

    // Route on initial load: support /profile path OR #hash
    const pathClean = (location.pathname || '').replace(/\/+$/, '').toLowerCase();
    const initialRoute = pathClean.endsWith('/profile')
      ? 'profile'
      : (location.hash.replace('#', '') || 'quote').toLowerCase();
    this.navigate(initialRoute);
  }

  _getInitials(name) {
    if (!name || typeof name !== 'string') return 'KT';
    const parts = name.trim().split(/\s+/).filter(Boolean);
    if (parts.length === 0) return 'KT';
    if (parts.length === 1) {
      return parts[0].substring(0, 2).toUpperCase();
    }
    return (parts[0][0] + parts[parts.length - 1][0]).toUpperCase();
  }

  _escapeHtml(str) {
    if (str === null || str === undefined) return '';
    return String(str)
      .replace(/&/g, '&amp;')
      .replace(/</g, '&lt;')
      .replace(/>/g, '&gt;')
      .replace(/"/g, '&quot;')
      .replace(/'/g, '&#39;');
  }

  _getSystemTheme() {
    return this._themeMediaQuery && this._themeMediaQuery.matches ? 'dark' : 'light';
  }

  _getCurrentTheme() {
    if (typeof document !== 'undefined') {
      const attr = document.documentElement?.getAttribute('data-theme');
      if (attr === 'light' || attr === 'dark') return attr;
    }
    try {
      const saved = localStorage.getItem('kt_theme');
      if (saved === 'light' || saved === 'dark') return saved;
    } catch {}
    return this._getSystemTheme();
  }

  _applyTheme(theme, persist = false) {
    const nextTheme = theme === 'dark' ? 'dark' : 'light';
    if (typeof document !== 'undefined' && document.documentElement) {
      document.documentElement.setAttribute('data-theme', nextTheme);
      document.documentElement.style.colorScheme = nextTheme;
    }
    if (persist) {
      try {
        localStorage.setItem('kt_theme', nextTheme);
      } catch {}
    }
    this._syncThemeToggleUI(nextTheme);
    return nextTheme;
  }

  _initTheme() {
    let saved = null;
    try {
      saved = localStorage.getItem('kt_theme');
    } catch {}
    const initial = (saved === 'light' || saved === 'dark') ? saved : this._getSystemTheme();
    this._applyTheme(initial, false);

    if (this._themeMediaQuery && !this._themeMediaListenerAttached) {
      this._themeMediaListenerAttached = true;
      const onSystemThemeChange = (e) => {
        try {
          const explicit = localStorage.getItem('kt_theme');
          if (explicit === 'light' || explicit === 'dark') return;
        } catch {}
        this._applyTheme(e.matches ? 'dark' : 'light', false);
      };
      if (typeof this._themeMediaQuery.addEventListener === 'function') {
        this._themeMediaQuery.addEventListener('change', onSystemThemeChange);
      } else if (typeof this._themeMediaQuery.addListener === 'function') {
        this._themeMediaQuery.addListener(onSystemThemeChange);
      }
    }
  }

  _getThemeIconSvg(theme) {
    if (theme === 'dark') {
      return `
        <svg width="18" height="18" viewBox="0 0 20 20" fill="currentColor" aria-hidden="true">
          <path d="M17.293 13.293A8 8 0 016.707 2.707a8.001 8.001 0 1010.586 10.586z" />
        </svg>
      `;
    }
    return `
      <svg width="18" height="18" viewBox="0 0 20 20" fill="currentColor" aria-hidden="true">
        <path fill-rule="evenodd" d="M10 2a1 1 0 011 1v1a1 1 0 11-2 0V3a1 1 0 011-1zm4 8a4 4 0 11-8 0 4 4 0 018 0zm-.464 4.95l.707.707a1 1 0 001.414-1.414l-.707-.707a1 1 0 00-1.414 1.414zm2.12-10.607a1 1 0 010 1.414l-.706.707a1 1 0 11-1.414-1.414l.707-.707a1 1 0 011.414 0zM17 11a1 1 0 100-2h-1a1 1 0 100 2h1zm-7 4a1 1 0 011 1v1a1 1 0 11-2 0v-1a1 1 0 011-1zM5.05 6.464A1 1 0 106.465 5.05l-.708-.707a1 1 0 00-1.414 1.414l.707.707zm1.414 8.486l-.707.707a1 1 0 01-1.414-1.414l.707-.707a1 1 0 011.414 1.414zM4 11a1 1 0 100-2H3a1 1 0 000 2h1z" clip-rule="evenodd" />
      </svg>
    `;
  }

  _syncThemeToggleUI(theme = this._getCurrentTheme()) {
    const toggleBtn = document.getElementById('menuItemThemeToggle');
    if (!toggleBtn) return;
    const isDark = theme === 'dark';
    toggleBtn.setAttribute('aria-checked', isDark ? 'true' : 'false');
    const iconSlot = toggleBtn.querySelector('.theme-icon-slot');
    if (iconSlot) iconSlot.innerHTML = this._getThemeIconSvg(theme);
    const labelSlot = toggleBtn.querySelector('.theme-mode-label');
    if (labelSlot) labelSlot.textContent = isDark ? 'Dark' : 'Light';
  }

  _setAccountMenuOpen(isOpen, restoreFocus = false) {
    const dropdown = document.getElementById('userMenuDropdown');
    const avatarBtn = document.getElementById('userAvatarBtn');
    if (!dropdown) return;
    dropdown.style.display = isOpen ? 'block' : 'none';
    dropdown.classList.toggle('is-open', Boolean(isOpen));
    if (avatarBtn) {
      avatarBtn.setAttribute('aria-expanded', isOpen ? 'true' : 'false');
      if (!isOpen && restoreFocus) {
        avatarBtn.focus();
      }
    }
  }

  _setupNav() {
    this._updateHeaderUI();

    document.addEventListener('click', (e) => {
      const dropdown = document.getElementById('userMenuDropdown');
      const wrapper = document.getElementById('userAvatarWrapper');
      if (dropdown && dropdown.style.display !== 'none' && wrapper && !wrapper.contains(e.target)) {
        this._setAccountMenuOpen(false, false);
      }

      // 1. Navigation buttons
      const btn = e.target.closest('[data-view]');
      if (btn) {
        e.preventDefault();
        this.navigate(btn.dataset.view);
        return;
      }

      // 2. Database Status Pill
      const dbPill = e.target.closest('#headerDbPill');
      if (dbPill) {
        e.preventDefault();
        this.navigate('settings');
        return;
      }

      // 3. Sign In Button
      const signInBtn = e.target.closest('#btnHeaderSignIn');
      if (signInBtn) {
        e.preventDefault();
        this.navigate('login');
        return;
      }

      // 4. Avatar Dropdown Toggle
      const avatarBtn = e.target.closest('#userAvatarBtn');
      if (avatarBtn) {
        e.preventDefault();
        const isOpen = dropdown && dropdown.style.display !== 'none';
        this._setAccountMenuOpen(!isOpen, false);
        return;
      }

      // 5. Avatar Menu: Profile, Theme Toggle & Personal
      const profileItem = e.target.closest('#menuItemProfile');
      if (profileItem) {
        e.preventDefault();
        this._setAccountMenuOpen(false, false);
        this.navigate('profile');
        return;
      }

      const themeItem = e.target.closest('#menuItemThemeToggle');
      if (themeItem) {
        e.preventDefault();
        const nextTheme = this._getCurrentTheme() === 'dark' ? 'light' : 'dark';
        this._applyTheme(nextTheme, true);
        this._setAccountMenuOpen(false, false);
        return;
      }

      const personalItem = e.target.closest('#menuItemPersonal');
      if (personalItem) {
        e.preventDefault();
        this._setAccountMenuOpen(false, false);
        this.navigate('personal');
        return;
      }

      // 6. Avatar Menu: Sign out
      const signOutItem = e.target.closest('#menuItemSignOut') || e.target.closest('#btnHeaderLogout');
      if (signOutItem) {
        e.preventDefault();
        this._setAccountMenuOpen(false, false);
        logoutAdmin();
        if (this.views.quote && this.views.quote.state) {
          this.views.quote.state.activeMainTab = 'new_quote';
          this.views.quote.state.savedQuotesList = [];
          this.views.quote.state.savedQuotesCount = 0;
          this.views.quote.state.pendingResumeConfirm = null;
        }
        this.showToast('Signed out successfully', 'info');
        this._updateHeaderUI();
        this.navigate('quote');
        return;
      }

      // 7. Logo click -> Profile page
      const logo = e.target.closest('.header-logo');
      if (logo) {
        e.preventDefault();
        this.navigate('profile');
        return;
      }

      // 8. Missing profile banner link -> Profile page
      const profBannerBtn = e.target.closest('#btnOpenProfileFromBanner');
      if (profBannerBtn) {
        e.preventDefault();
        this.navigate('profile');
      }
    });

    const headerLogo = document.querySelector('.header-logo');
    if (headerLogo) {
      headerLogo.addEventListener('keydown', (e) => {
        if (e.key === 'Enter' || e.key === ' ') {
          e.preventDefault();
          this.navigate('profile');
        }
      });
    }

    // Close avatar menu on Escape and support ArrowUp/ArrowDown keyboard navigation
    document.addEventListener('keydown', (e) => {
      const dropdown = document.getElementById('userMenuDropdown');
      if (!dropdown || dropdown.style.display === 'none') return;

      if (e.key === 'Escape') {
        e.preventDefault();
        this._setAccountMenuOpen(false, true);
        return;
      }

      if (e.key === 'ArrowDown' || e.key === 'ArrowUp') {
        const items = Array.from(dropdown.querySelectorAll('.user-menu-item'));
        if (!items.length) return;
        e.preventDefault();
        const curIdx = items.indexOf(document.activeElement);
        const delta = e.key === 'ArrowDown' ? 1 : -1;
        const nextIdx = curIdx === -1 ? (delta > 0 ? 0 : items.length - 1) : (curIdx + delta + items.length) % items.length;
        items[nextIdx].focus();
      }
    });

    // Handle back/forward navigation and URL changes
    window.addEventListener('hashchange', () => {
      const hash = (location.hash.replace('#', '') || 'quote').toLowerCase();
      if (hash !== this.currentView) {
        this.navigate(hash);
      }
    });
  }

  updateDbStatusIndicator(status) {
    this.dbHealthStatus = status || 'connected';
    this._updateHeaderUI();
  }

  _updateHeaderUI() {
    const isAuthed = isAdminAuthenticated();

    // Desktop navbar items: Passport Extraction shown when authenticated; Dashboard & Issued Policies disconnected
    const navIssuePolicy = document.getElementById('navIssuePolicy');
    if (navIssuePolicy) navIssuePolicy.style.display = isAuthed ? 'inline-flex' : 'none';
    const navDashboard = document.getElementById('navDashboard');
    if (navDashboard) navDashboard.style.display = 'none';
    const navPolicies = document.getElementById('navPolicies');
    if (navPolicies) navPolicies.style.display = 'none';
    const navAdmin = document.getElementById('navAdmin');
    if (navAdmin) navAdmin.style.display = isAuthed ? 'inline-flex' : 'none';
    const navSettings = document.getElementById('navSettings');
    if (navSettings) navSettings.style.display = isAuthed ? 'inline-flex' : 'none';

    // Mobile bottom tabs: Passports shown; Dashboard & Policies disconnected
    const mobNavIssuePolicy = document.getElementById('mobNavIssuePolicy');
    if (mobNavIssuePolicy) mobNavIssuePolicy.style.display = isAuthed ? 'flex' : 'none';
    const mobNavDashboard = document.getElementById('mobNavDashboard');
    if (mobNavDashboard) mobNavDashboard.style.display = 'none';
    const mobNavPolicies = document.getElementById('mobNavPolicies');
    if (mobNavPolicies) mobNavPolicies.style.display = 'none';
    const mobNavAdmin = document.getElementById('mobNavAdmin');
    if (mobNavAdmin) mobNavAdmin.style.display = isAuthed ? 'flex' : 'none';
    const mobNavSettings = document.getElementById('mobNavSettings');
    if (mobNavSettings) mobNavSettings.style.display = isAuthed ? 'flex' : 'none';

    // Top logo band (right side auth controls & Database Connected pill)
    const agentLabel = document.getElementById('agentLabel');
    if (agentLabel) {
      if (!isAuthed) {
        agentLabel.innerHTML = `
          <button type="button" class="btn-header-signin" id="btnHeaderSignIn">
            Sign In
          </button>
        `;
        return;
      }

      const currentTheme = this._getCurrentTheme();
      const isDark = currentTheme === 'dark';
      const avatarText = 'KT';
      const user = getAdminUser() || { name: 'Khanna Travels', email: 'admin@khannatravels.com' };

      const pillClass = this.dbHealthStatus === 'connected'
        ? 'status-pill-connected'
        : (this.dbHealthStatus === 'slow' ? 'status-pill-slow' : 'status-pill-disconnected');
      const pillText = this.dbHealthStatus === 'connected'
        ? 'Database connected'
        : (this.dbHealthStatus === 'slow' ? 'Database slow' : 'Database offline');

      agentLabel.innerHTML = `
        <div class="header-db-pill ${pillClass}" id="headerDbPill" role="button" tabindex="0" aria-label="${pillText}" title="Database status: ${pillText} (Click to open Settings)">
          <span class="status-dot"></span>
          <span class="status-pill-text">${pillText}</span>
        </div>
        <div class="user-avatar-wrapper" id="userAvatarWrapper">
          <button
            type="button"
            class="user-avatar-btn"
            id="userAvatarBtn"
            aria-label="Account menu"
            aria-haspopup="true"
            aria-expanded="false"
            aria-controls="userMenuDropdown"
            title="Account menu"
          >
            <span class="user-avatar-initials">${avatarText}</span>
          </button>
          <div class="user-menu-dropdown" id="userMenuDropdown" role="menu" aria-label="Account menu" style="display: none;">
            <div class="user-menu-header">
              <div class="user-menu-avatar-large">${avatarText}</div>
              <div class="user-menu-meta">
                <div class="user-menu-name">${this._escapeHtml(user.name)}</div>
                <div class="user-menu-email">${this._escapeHtml(user.email)}</div>
              </div>
            </div>
            <button type="button" class="user-menu-item" id="menuItemProfile" role="menuitem">
              <svg width="18" height="18" viewBox="0 0 20 20" fill="currentColor" aria-hidden="true">
                <path fill-rule="evenodd" d="M10 9a3 3 0 100-6 3 3 0 000 6zm-7 9a7 7 0 1114 0H3z" clip-rule="evenodd" />
              </svg>
              <span>Profile</span>
            </button>
            <button
              type="button"
              class="user-menu-item user-menu-theme-item"
              id="menuItemThemeToggle"
              role="menuitemcheckbox"
              aria-checked="${isDark ? 'true' : 'false'}"
              aria-label="Toggle light or dark theme"
            >
              <span class="theme-menu-left">
                <span class="theme-icon-slot">${this._getThemeIconSvg(currentTheme)}</span>
                <span>Theme</span>
              </span>
              <span class="theme-menu-right">
                <span class="theme-mode-label">${isDark ? 'Dark' : 'Light'}</span>
                <span class="theme-switch-track" aria-hidden="true">
                  <span class="theme-switch-thumb"></span>
                </span>
              </span>
            </button>
            <button type="button" class="user-menu-item" id="menuItemPersonal" role="menuitem">
              <svg width="18" height="18" viewBox="0 0 20 20" fill="currentColor" aria-hidden="true">
                <path fill-rule="evenodd" d="M10 2a1 1 0 00-1 1v1a1 1 0 002 0V3a1 1 0 00-1-1zm4 8a4 4 0 11-8 0 4 4 0 018 0zm-.464 4.95l.707.707a1 1 0 001.414-1.414l-.707-.707a1 1 0 00-1.414 1.414zm2.12-10.607a1 1 0 010 1.414l-.706.707a1 1 0 11-1.414-1.414l.707-.707a1 1 0 011.414 0zM17 11a1 1 0 100-2h-1a1 1 0 100 2h1zm-7 4a1 1 0 011 1v1a1 1 0 11-2 0v-1a1 1 0 011-1zM5.05 6.464A1 1 0 106.465 5.05l-.708-.707a1 1 0 00-1.414 1.414l.707.707zm1.414 8.486l-.707.707a1 1 0 01-1.414-1.414l.707-.707a1 1 0 011.414 1.414zM4 11a1 1 0 100-2H3a1 1 0 000 2h1z" clip-rule="evenodd" />
              </svg>
              <span>Personal</span>
            </button>
            <div class="user-menu-divider"></div>
            <button type="button" class="user-menu-item user-menu-signout" id="menuItemSignOut" role="menuitem">
              <svg width="18" height="18" viewBox="0 0 20 20" fill="currentColor" aria-hidden="true">
                <path fill-rule="evenodd" d="M3 3a1 1 0 00-1 1v12a1 1 0 102 0V4a1 1 0 00-1-1zm10.293 9.293a1 1 0 001.414 1.414l3-3a1 1 0 000-1.414l-3-3a1 1 0 10-1.414 1.414L14.586 9H7a1 1 0 100 2h7.586l-1.293 1.293z" clip-rule="evenodd" />
              </svg>
              <span>Sign out</span>
            </button>
          </div>
        </div>
      `;
    }
  }

  handleAuthExpired() {
    clearAdminToken();
    if (this.views.quote && this.views.quote.state) {
      this.views.quote.state.activeMainTab = 'new_quote';
      this.views.quote.state.savedQuotesList = [];
      this.views.quote.state.savedQuotesCount = 0;
      this.views.quote.state.pendingResumeConfirm = null;
    }
    this._updateHeaderUI();
    this.showToast('Your session has expired. Please sign in again.', 'warning');
    this.navigate('login');
  }

  navigate(viewId) {
    let targetView = (viewId || 'quote').toLowerCase();

    // Disconnected views redirect to Passport Extraction
    if (targetView === 'dashboard' || targetView === 'policies') {
      targetView = 'issue-policy';
    }

    // Route guard for protected views
    const protectedViews = ['personal', 'issue-policy', 'policies', 'admin', 'settings', 'dashboard'];
    if (protectedViews.includes(targetView) && !isAdminAuthenticated()) {
      this.redirectAfterLogin = targetView;
      this.showToast('Please sign in to access this section.', 'info');
      targetView = 'login';
    }

    if (!(targetView in this.views)) {
      targetView = 'quote';
    }

    this.currentView = targetView;
    location.hash = targetView;

    this._updateHeaderUI();
    this._updateProfileBanner();

    // Fetch records if navigating to Personal view
    if (targetView === 'personal' && this.views.personal && typeof this.views.personal.fetchRecords === 'function') {
      this.views.personal.fetchRecords();
    }

    // Load latest profile when opening Profile view
    if (targetView === 'profile' && this.views.profile && typeof this.views.profile.initData === 'function') {
      this.views.profile.initData();
    }

    this.currentView = targetView;
    location.hash = targetView;

    this._updateHeaderUI();

    // Update active nav button for both desktop and mobile bottom tabs
    document.querySelectorAll('[data-view]').forEach(btn => {
      const isActive = btn.dataset.view === this.currentView;
      btn.classList.toggle('active', isActive);
      if (isActive) {
        btn.setAttribute('aria-current', 'page');
      } else {
        btn.removeAttribute('aria-current');
      }
    });

    // Render into #app
    const appEl = document.getElementById('app');
    const view = this.views[targetView];
    appEl.innerHTML = view.render();
    if (typeof view.attachEvents === 'function') {
      view.attachEvents(appEl);
    }

    window.scrollTo({ top: 0, behavior: 'smooth' });
  }

  render() {
    const appEl = document.getElementById('app');
    if (!appEl || !this.currentView) return;
    const view = this.views[this.currentView];
    if (view) {
      appEl.innerHTML = view.render();
      if (typeof view.attachEvents === 'function') {
        view.attachEvents(appEl);
      }
    }
  }

  navigateTo(viewId, params = null) {
    const mapped = (viewId || '').toLowerCase();
    if (mapped === 'quotation' || mapped === 'quote') {
      this.navigate('quote');
    } else if (mapped === 'issue' || mapped === 'issue-policy' || mapped === 'policy') {
      this.navigate('issue-policy');
    } else if (mapped === 'rates' || mapped === 'rate-tables') {
      if (this.views.admin) {
        this.views.admin.activeTab = 'rate-tables';
      }
      this.navigate('admin');
    } else if (mapped === 'companies') {
      if (this.views.admin) {
        this.views.admin.activeTab = 'companies';
      }
      this.navigate('admin');
    } else {
      this.navigate(viewId);
    }
  }

  updateTopBar() {
    this._updateHeaderUI();
    this._updateProfileBanner();
  }

  _updateProfileBanner() {
    const banner = document.getElementById('profileMissingBanner');
    if (!banner) return;

    if (this.currentView === 'profile' || isProfileComplete()) {
      banner.style.display = 'none';
      banner.innerHTML = '';
      return;
    }

    banner.innerHTML = `
      <span>⚠️ Please set your contact details in Profile</span>
      <button type="button" id="btnOpenProfileFromBanner" style="margin-left: 10px; background: #92400e; color: #ffffff; border: none; border-radius: 6px; padding: 3px 10px; font-size: 12px; font-weight: 700; cursor: pointer;">
        Go to Profile →
      </button>
    `;
    banner.style.display = 'block';
  }

  async _checkDbStatus() {
    const banner = document.getElementById('dbBanner');
    try {
      if (isAdminAuthenticated()) {
        const adminHealth = await getAdminHealth().catch(() => null);
        if (adminHealth && adminHealth.database) {
          this.updateDbStatusIndicator(adminHealth.database.status);
          if (banner) banner.classList.remove('show');
          return;
        }
      }

      const health = await healthCheck();
      if (banner) {
        if (health.status === 'ok' && health.db === 'connected') {
          banner.classList.remove('show');
          this.updateDbStatusIndicator('connected');
        } else if (health.status === 'ok') {
          banner.classList.remove('show');
          this.updateDbStatusIndicator('connected');
        }
      }
    } catch {
      this.updateDbStatusIndicator('not_connected');
      if (banner) {
        banner.innerHTML = `
          <div class="db-banner-inner">
            <span>⚠️ API server not reachable. Start local server: <code>cd server &amp;&amp; node server.js</code></span>
            <button type="button" class="db-banner-close" aria-label="Dismiss banner" onclick="document.getElementById('dbBanner')?.classList.remove('show')">✕</button>
          </div>
        `;
        banner.classList.add('show');
      }
    }
  }

  showToast(message, type = 'info', duration = 4000) {
    return showToast(message, type, duration);
  }

  confirm(title, message, confirmText = 'Confirm', cancelText = 'Cancel', isDangerous = false) {
    return showConfirmModal(title, message, confirmText, cancelText, isDangerous);
  }
}

if (typeof window !== 'undefined') {
  window.addEventListener('DOMContentLoaded', () => {
    window.app = new App();
  });
}

