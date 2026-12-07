/**
 * Khanna Travels — Reusable UI Helpers
 * Toast notifications (PII-free, aria-live, auto-dismiss),
 * Button & Section spinners, Confirm modal, and Inline Field Validation.
 */

// ── PII Sanitizer for Toasts & User Feedback ──────────────────────────────────
export function sanitizeToastMessage(msg) {
  if (!msg || typeof msg !== 'string') return '';
  // Mask Indian & International passport numbers (e.g., A1234567, AR997374, Z9876543)
  let safe = msg.replace(/\b[A-PR-WYa-pr-wy][1-9]\d\s?\d{4}[1-9]\b/gi, '[REDACTED]');
  safe = safe.replace(/\b[A-Z]{1,2}\d{6,8}\b/gi, '[REDACTED]');
  // Mask Email addresses
  safe = safe.replace(/[a-zA-Z0-9_.+-]+@[a-zA-Z0-9-]+\.[a-zA-Z0-9-.]+/g, '[EMAIL]');
  // Mask 10-digit mobile phone numbers
  safe = safe.replace(/\b(?:\+?91[\s-]?)?[6789]\d{9}\b/g, '[PHONE]');
  return safe;
}

// ── Toast Notification System ────────────────────────────────────────────────
export function showToast(message, type = 'info', duration = 4000) {
  const safeMessage = sanitizeToastMessage(message);
  let container = document.getElementById('toastContainer');
  if (!container) {
    container = document.createElement('div');
    container.id = 'toastContainer';
    container.className = 'toast-container';
    container.setAttribute('aria-live', 'polite');
    container.setAttribute('aria-atomic', 'true');
    document.body.appendChild(container);
  }

  const icons = {
    success: '✓',
    error: '✕',
    warning: '⚠',
    info: 'ℹ'
  };

  const toast = document.createElement('div');
  toast.className = `toast toast-${type}`;
  toast.setAttribute('role', type === 'error' ? 'alert' : 'status');
  toast.innerHTML = `
    <span class="toast-icon" aria-hidden="true">${icons[type] || 'ℹ'}</span>
    <span class="toast-text">${safeMessage}</span>
    <button type="button" class="toast-close" aria-label="Dismiss notification">×</button>
  `;

  container.appendChild(toast);

  let timer = null;
  const remove = () => {
    if (timer) clearTimeout(timer);
    toast.classList.add('hiding');
    setTimeout(() => {
      try { toast.remove(); } catch {}
    }, 250);
  };

  toast.querySelector('.toast-close').addEventListener('click', remove);

  // Pause auto-dismiss on hover
  toast.addEventListener('mouseenter', () => {
    if (timer) clearTimeout(timer);
  });
  toast.addEventListener('mouseleave', () => {
    timer = setTimeout(remove, 2000);
  });

  timer = setTimeout(remove, duration);
  return toast;
}

// ── Button Spinner Helper ────────────────────────────────────────────────────
export function setButtonSpinner(buttonEl, isLoading, loadingText = '') {
  if (!buttonEl) return;
  if (isLoading) {
    if (buttonEl.dataset.isLoading === 'true') return;
    buttonEl.dataset.isLoading = 'true';
    buttonEl.dataset.origHtml = buttonEl.innerHTML;
    buttonEl.disabled = true;
    buttonEl.setAttribute('aria-busy', 'true');
    buttonEl.classList.add('btn-loading');

    const spinnerHtml = `<span class="spinner-sm" aria-hidden="true"></span>`;
    if (loadingText) {
      buttonEl.innerHTML = `${spinnerHtml} <span>${loadingText}</span>`;
    } else {
      buttonEl.innerHTML = `${spinnerHtml} ${buttonEl.innerHTML}`;
    }
  } else {
    if (buttonEl.dataset.isLoading !== 'true') return;
    delete buttonEl.dataset.isLoading;
    if (buttonEl.dataset.origHtml) {
      buttonEl.innerHTML = buttonEl.dataset.origHtml;
      delete buttonEl.dataset.origHtml;
    }
    buttonEl.disabled = false;
    buttonEl.removeAttribute('aria-busy');
    buttonEl.classList.remove('btn-loading');
  }
}

// ── Section Spinner Helper ───────────────────────────────────────────────────
export function setSectionSpinner(sectionEl, isLoading, loadingText = 'Loading…') {
  if (!sectionEl) return;
  const existingOverlay = sectionEl.querySelector('.section-spinner-overlay');

  if (isLoading) {
    sectionEl.setAttribute('aria-busy', 'true');
    if (!existingOverlay) {
      const overlay = document.createElement('div');
      overlay.className = 'section-spinner-overlay';
      overlay.setAttribute('role', 'status');
      overlay.innerHTML = `
        <div class="section-spinner-box">
          <div class="spinner spinner-lg" aria-hidden="true"></div>
          <p class="section-spinner-text">${loadingText}</p>
        </div>
      `;
      // Ensure relative positioning on target section
      const compPos = window.getComputedStyle(sectionEl).position;
      if (compPos === 'static') {
        sectionEl.style.position = 'relative';
      }
      sectionEl.appendChild(overlay);
    }
  } else {
    sectionEl.removeAttribute('aria-busy');
    if (existingOverlay) {
      existingOverlay.remove();
    }
  }
}

// ── Accessible Confirmation Dialog ───────────────────────────────────────────
export function showConfirmModal(title, message, confirmText = 'Confirm', cancelText = 'Cancel', isDangerous = false) {
  return new Promise((resolve) => {
    const existing = document.getElementById('ktAppConfirmModalOverlay');
    if (existing) existing.remove();

    const overlay = document.createElement('div');
    overlay.id = 'ktAppConfirmModalOverlay';
    overlay.className = 'confirm-modal-overlay active';
    overlay.setAttribute('role', 'dialog');
    overlay.setAttribute('aria-modal', 'true');
    overlay.setAttribute('aria-labelledby', 'confirmModalTitle');
    overlay.setAttribute('aria-describedby', 'confirmModalDesc');

    overlay.innerHTML = `
      <div class="confirm-modal-card">
        <div class="cmc-header">
          <h3 id="confirmModalTitle" class="cmc-title">${title}</h3>
          <button type="button" class="cmc-btn-close" aria-label="Close dialog">×</button>
        </div>
        <div class="cmc-body">
          <p id="confirmModalDesc" class="cmc-desc">${message}</p>
        </div>
        <div class="cmc-actions">
          <button type="button" class="btn-secondary btn-sm cmc-btn-cancel">${cancelText}</button>
          <button type="button" class="btn-primary btn-sm ${isDangerous ? 'btn-danger' : ''} cmc-btn-confirm">${confirmText}</button>
        </div>
      </div>
    `;

    document.body.appendChild(overlay);

    const btnConfirm = overlay.querySelector('.cmc-btn-confirm');
    const btnCancel = overlay.querySelector('.cmc-btn-cancel');
    const btnClose = overlay.querySelector('.cmc-btn-close');

    // Focus confirm by default
    btnConfirm.focus();

    const cleanup = (result) => {
      document.removeEventListener('keydown', onKeyDown);
      overlay.classList.remove('active');
      setTimeout(() => {
        try { overlay.remove(); } catch {}
      }, 150);
      resolve(result);
    };

    const onKeyDown = (e) => {
      if (e.key === 'Escape') {
        e.preventDefault();
        cleanup(false);
      } else if (e.key === 'Tab') {
        const focusable = overlay.querySelectorAll('button:not([disabled])');
        if (focusable.length === 0) return;
        const first = focusable[0];
        const last = focusable[focusable.length - 1];
        if (e.shiftKey && document.activeElement === first) {
          e.preventDefault();
          last.focus();
        } else if (!e.shiftKey && document.activeElement === last) {
          e.preventDefault();
          first.focus();
        }
      }
    };

    document.addEventListener('keydown', onKeyDown);

    btnConfirm.addEventListener('click', () => cleanup(true));
    btnCancel.addEventListener('click', () => cleanup(false));
    btnClose.addEventListener('click', () => cleanup(false));
    overlay.addEventListener('click', (e) => {
      if (e.target === overlay) cleanup(false);
    });
  });
}

// ── Inline Field Validation Helpers ──────────────────────────────────────────
export function setFieldError(fieldEl, errorMessage) {
  if (!fieldEl) return;
  fieldEl.setAttribute('aria-invalid', 'true');
  fieldEl.classList.add('input-invalid');

  const parent = fieldEl.closest('.field-group') || fieldEl.parentElement;
  if (!parent) return;

  const errId = `err-${fieldEl.id || Math.random().toString(36).slice(2, 7)}`;
  fieldEl.setAttribute('aria-describedby', errId);

  let errEl = parent.querySelector(`.field-error-text[id="${errId}"]`) || parent.querySelector('.field-error-text');
  if (!errEl) {
    errEl = document.createElement('div');
    errEl.id = errId;
    errEl.className = 'field-error-text';
    errEl.setAttribute('role', 'alert');
    parent.appendChild(errEl);
  }
  errEl.innerHTML = `<span class="err-icon" aria-hidden="true">✕</span> <span>${errorMessage}</span>`;
}

export function clearFieldError(fieldEl) {
  if (!fieldEl) return;
  fieldEl.removeAttribute('aria-invalid');
  fieldEl.classList.remove('input-invalid');

  const parent = fieldEl.closest('.field-group') || fieldEl.parentElement;
  if (parent) {
    const errEl = parent.querySelector('.field-error-text');
    if (errEl) errEl.remove();
  }
}

export function clearAllFieldErrors(containerEl) {
  if (!containerEl) return;
  const invalidFields = containerEl.querySelectorAll('[aria-invalid="true"]');
  invalidFields.forEach(f => clearFieldError(f));
  const errEls = containerEl.querySelectorAll('.field-error-text');
  errEls.forEach(el => el.remove());
}

export function focusFirstInvalid(containerEl) {
  if (!containerEl) return null;
  const first = containerEl.querySelector('[aria-invalid="true"]');
  if (first) {
    try {
      first.scrollIntoView({ behavior: 'smooth', block: 'center' });
      first.focus({ preventScroll: true });
    } catch {
      first.focus();
    }
    return first;
  }
  return null;
}
