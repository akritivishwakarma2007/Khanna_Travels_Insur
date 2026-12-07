/**
 * js/components.js
 * Reusable vanilla JS UI helpers: Card, Chip, DropdownMenu, StickyActionBar.
 */

function escAttr(str) {
  if (str === null || str === undefined) return '';
  return String(str)
    .replace(/&/g, '&amp;')
    .replace(/"/g, '&quot;')
    .replace(/</g, '&lt;')
    .replace(/>/g, '&gt;');
}

/**
 * Reusable Card wrapper
 */
export function renderCard({
  id = '',
  className = '',
  title = '',
  subtitle = '',
  headerRight = '',
  bodyHtml = '',
  ariaLabelledBy = ''
} = {}) {
  const idAttr = id ? `id="${escAttr(id)}"` : '';
  const ariaAttr = ariaLabelledBy ? `aria-labelledby="${escAttr(ariaLabelledBy)}"` : '';
  const titleIdAttr = ariaLabelledBy ? `id="${escAttr(ariaLabelledBy)}"` : '';

  return `
    <section class="kt-card ${escAttr(className)}" ${idAttr} ${ariaAttr}>
      ${title || headerRight ? `
        <div class="kt-card-header">
          <div class="kt-min-w-0">
            ${title ? `<h3 class="kt-card-title" ${titleIdAttr}>${title}</h3>` : ''}
            ${subtitle ? `<p class="kt-card-subtitle">${subtitle}</p>` : ''}
          </div>
          ${headerRight ? `<div>${headerRight}</div>` : ''}
        </div>
      ` : ''}
      <div class="kt-card-body">${bodyHtml}</div>
    </section>
  `;
}

/**
 * Reusable Status or Filter Chip
 */
export function renderChip({
  id = '',
  label = '',
  variant = 'neutral', // 'neutral' | 'success' | 'warning' | 'danger'
  count = null,
  hideZero = true,
  interactive = false,
  active = false,
  icon = '',
  className = '',
  dataAttrs = {}
} = {}) {
  const showCount = count !== null && count !== undefined && (!hideZero || Number(count) > 0);
  const countHtml = showCount ? `<span class="kt-chip-count">${Number(count)}</span>` : '';
  const dataStr = Object.entries(dataAttrs)
    .map(([k, v]) => `data-${escAttr(k)}="${escAttr(v)}"`)
    .join(' ');
  const idAttr = id ? `id="${escAttr(id)}"` : '';

  if (interactive) {
    return `
      <button
        type="button"
        ${idAttr}
        class="kt-chip kt-chip-btn ${active ? 'is-active' : ''} ${escAttr(className)}"
        aria-pressed="${active ? 'true' : 'false'}"
        ${dataStr}
      >
        ${icon ? `<span aria-hidden="true">${icon}</span>` : ''}
        <span>${label}</span>
        ${countHtml}
      </button>
    `;
  }

  return `
    <span ${idAttr} class="kt-chip kt-chip--${escAttr(variant)} ${escAttr(className)}" ${dataStr}>
      ${icon ? `<span aria-hidden="true">${icon}</span>` : ''}
      <span>${label}</span>
      ${countHtml}
    </span>
  `;
}

/**
 * Reusable Keyboard-Accessible DropdownMenu
 */
export function renderDropdownMenu({
  id,
  triggerId = '',
  label = 'Menu',
  triggerClass = '',
  menuClass = '',
  align = 'left', // 'left' | 'right'
  dropUp = false,
  isOpen = false,
  keepOpen = false,
  ariaLabel = '',
  triggerAriaLabel = '',
  itemsHtml = ''
} = {}) {
  const alignClass = align === 'right' ? 'align-right' : '';
  const upClass = dropUp ? 'drop-up' : '';
  const openClass = isOpen ? 'is-open' : '';
  const tId = triggerId || `${id}Trigger`;

  return `
    <div class="kt-dropdown" id="${escAttr(id)}" ${keepOpen ? 'data-keep-open="true"' : ''}>
      <button
        type="button"
        id="${escAttr(tId)}"
        class="kt-dropdown-trigger ${escAttr(triggerClass)}"
        data-kt-dropdown-trigger="${escAttr(id)}"
        aria-haspopup="menu"
        aria-expanded="${isOpen ? 'true' : 'false'}"
        ${triggerAriaLabel ? `aria-label="${escAttr(triggerAriaLabel)}"` : ''}
      >
        ${label}
      </button>
      <div
        class="kt-dropdown-menu ${alignClass} ${upClass} ${openClass} ${escAttr(menuClass)}"
        id="${escAttr(id)}Menu"
        role="menu"
        ${ariaLabel ? `aria-label="${escAttr(ariaLabel)}"` : ''}
      >
        ${itemsHtml}
      </div>
    </div>
  `;
}

/**
 * Binds accessible click, outside-click, ArrowUp/ArrowDown, and Escape key closing
 * for all .kt-dropdown elements inside `rootEl`. Safe against duplicate document listeners.
 */
export function attachDropdownManager(rootEl) {
  if (!rootEl) return () => {};

  const closeAll = (exceptId = null, restoreFocusId = null) => {
    rootEl.querySelectorAll('.kt-dropdown').forEach(dd => {
      if (exceptId && dd.id === exceptId) return;
      const menu = dd.querySelector('.kt-dropdown-menu');
      const trig = dd.querySelector('[data-kt-dropdown-trigger]');
      if (menu && menu.classList.contains('is-open')) {
        menu.classList.remove('is-open');
        if (trig) {
          trig.setAttribute('aria-expanded', 'false');
          if (restoreFocusId && dd.id === restoreFocusId) {
            try { trig.focus(); } catch {}
          }
        }
      }
    });
  };

  rootEl.querySelectorAll('[data-kt-dropdown-trigger]').forEach(trig => {
    if (trig.dataset.ktBound === '1') return;
    trig.dataset.ktBound = '1';

    trig.addEventListener('click', (e) => {
      e.preventDefault();
      e.stopPropagation();
      const ddId = trig.dataset.ktDropdownTrigger;
      const dd = rootEl.querySelector(`#${ddId}`);
      const menu = dd?.querySelector('.kt-dropdown-menu');
      if (!dd || !menu) return;
      const willOpen = !menu.classList.contains('is-open');
      closeAll(ddId);
      menu.classList.toggle('is-open', willOpen);
      trig.setAttribute('aria-expanded', willOpen ? 'true' : 'false');
      if (willOpen) {
        const firstFocus = menu.querySelector('[role="menuitem"], input, button');
        if (firstFocus) setTimeout(() => { try { firstFocus.focus(); } catch {} }, 0);
      }
    });
  });

  rootEl.querySelectorAll('.kt-dropdown-menu').forEach(menu => {
    if (menu.dataset.ktMenuBound === '1') return;
    menu.dataset.ktMenuBound = '1';

    menu.addEventListener('click', (e) => {
      const dd = menu.closest('.kt-dropdown');
      const keepOpen = dd?.dataset.keepOpen === 'true';
      if (!keepOpen && e.target.closest('[role="menuitem"], button[data-close-dropdown="true"]')) {
        closeAll();
      }
    });

    menu.addEventListener('keydown', (e) => {
      const items = Array.from(menu.querySelectorAll('[role="menuitem"]:not([disabled])'));
      if (items.length > 0 && (e.key === 'ArrowDown' || e.key === 'ArrowUp')) {
        e.preventDefault();
        const curIdx = items.indexOf(document.activeElement);
        const nextIdx = e.key === 'ArrowDown'
          ? (curIdx + 1) % items.length
          : (curIdx - 1 + items.length) % items.length;
        items[nextIdx]?.focus();
      }
    });
  });

  const onDocClick = (e) => {
    if (!document.contains(rootEl)) {
      cleanup();
      return;
    }
    const clickedDd = e.target.closest('.kt-dropdown');
    if (!clickedDd || !rootEl.contains(clickedDd)) {
      closeAll();
    }
  };

  const onDocKey = (e) => {
    if (!document.contains(rootEl)) {
      cleanup();
      return;
    }
    if (e.key === 'Escape') {
      const openMenu = rootEl.querySelector('.kt-dropdown-menu.is-open');
      if (openMenu) {
        const dd = openMenu.closest('.kt-dropdown');
        e.preventDefault();
        e.stopPropagation();
        closeAll(null, dd?.id || null);
      }
    }
  };

  if (rootEl._ktDropdownCleanup) {
    rootEl._ktDropdownCleanup();
  }

  document.addEventListener('click', onDocClick);
  document.addEventListener('keydown', onDocKey);

  const cleanup = () => {
    document.removeEventListener('click', onDocClick);
    document.removeEventListener('keydown', onDocKey);
  };
  rootEl._ktDropdownCleanup = cleanup;
  return cleanup;
}

/**
 * Reusable Sticky Bottom Action Bar
 */
export function renderStickyActionBar({
  id = '',
  leftHtml = '',
  rightHtml = '',
  className = ''
} = {}) {
  const idAttr = id ? `id="${escAttr(id)}"` : '';
  return `
    <div ${idAttr} class="kt-sticky-bar ${escAttr(className)}" role="region" aria-label="Page actions">
      <div class="kt-sticky-bar-inner">
        <div class="kt-sticky-bar-left">${leftHtml}</div>
        <div class="kt-sticky-bar-right">${rightHtml}</div>
      </div>
    </div>
  `;
}
