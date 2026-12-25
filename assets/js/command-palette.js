(function (window) {
  'use strict';

  function createCommandPalette({ getCommands, escapeHtml }) {
    const backdrop = document.getElementById('palette-backdrop');
    const input = document.getElementById('palette-input');
    const listEl = document.getElementById('palette-list');

    let isOpen = false;
    let filtered = [];
    let selectedIndex = 0;
    let previouslyFocused = null;

    function renderList() {
      const q = input.value.trim().toLowerCase();
      const all = getCommands();
      filtered = q === ''
        ? all
        : all.filter(cmd => (cmd.title + ' ' + (cmd.keywords || '') + ' ' + (cmd.meta || '')).toLowerCase().includes(q));

      if (selectedIndex >= filtered.length) {
        selectedIndex = Math.max(0, filtered.length - 1);
      }

      if (filtered.length === 0) {
        listEl.innerHTML = '<li class="palette-empty">No matching projects or commands.</li>';
        return;
      }

      listEl.innerHTML = filtered.map((cmd, idx) => `
        <li class="palette-item" role="option" data-index="${idx}" aria-selected="${idx === selectedIndex ? 'true' : 'false'}">
          <span class="palette-title">${escapeHtml(cmd.title)}</span>
          <span class="palette-meta">${escapeHtml(cmd.meta || '')}</span>
        </li>
      `).join('');

      const activeEl = listEl.querySelector('[aria-selected="true"]');
      if (activeEl) {
        activeEl.scrollIntoView({ block: 'nearest' });
      }
    }

    function open(triggerEl) {
      previouslyFocused = triggerEl || document.activeElement;
      isOpen = true;
      selectedIndex = 0;
      input.value = '';
      backdrop.hidden = false;
      backdrop.setAttribute('aria-hidden', 'false');
      renderList();
      requestAnimationFrame(() => input.focus());
    }

    function close() {
      if (!isOpen) return;
      isOpen = false;
      backdrop.hidden = true;
      backdrop.setAttribute('aria-hidden', 'true');
      if (previouslyFocused && typeof previouslyFocused.focus === 'function') {
        previouslyFocused.focus();
      }
      previouslyFocused = null;
    }

    function runSelected() {
      const cmd = filtered[selectedIndex];
      if (!cmd) return;
      close();
      cmd.run();
    }

    input.addEventListener('input', () => {
      selectedIndex = 0;
      renderList();
    });

    input.addEventListener('keydown', (e) => {
      if (e.key === 'Tab') {
        e.preventDefault();
        return;
      }
      if (e.key === 'ArrowDown') {
        e.preventDefault();
        if (filtered.length > 0) {
          selectedIndex = (selectedIndex + 1) % filtered.length;
          renderList();
        }
      } else if (e.key === 'ArrowUp') {
        e.preventDefault();
        if (filtered.length > 0) {
          selectedIndex = (selectedIndex - 1 + filtered.length) % filtered.length;
          renderList();
        }
      } else if (e.key === 'Enter') {
        e.preventDefault();
        runSelected();
      } else if (e.key === 'Escape') {
        e.preventDefault();
        close();
      }
    });

    listEl.addEventListener('click', (e) => {
      const item = e.target.closest('[data-index]');
      if (!item) return;
      selectedIndex = Number(item.getAttribute('data-index'));
      runSelected();
    });

    backdrop.addEventListener('click', (e) => {
      if (e.target === backdrop) close();
    });

    return {
      open,
      close,
      isOpen: () => isOpen
    };
  }

  window.LocalhostCommandPalette = { createCommandPalette };
})(window);
