(function (window) {
  'use strict';

  /**
   * Centralized offline SVG Technology & Framework Icon Registry.
   * All icons are locally bundled, theme-aware, and fall back to a neutral folder icon.
   * Brand trademarks belong to their respective owners.
   */
  const ICONS = {
    wordpress: {
      name: 'WordPress',
      color: '#3897D3',
      svg: '<svg viewBox="0 0 24 24" fill="none" aria-hidden="true"><circle cx="12" cy="12" r="9.5" stroke="currentColor" stroke-width="1.8"/><path d="M4.6 9.5h3.2l2.2 6.8 1.9-5.3c.3-.8.1-1.6-.3-2.1-.3-.4-.6-.8-.6-1.3 0-.7.5-1.2 1.2-1.2.8 0 1.4.7 1.4 1.8 0 .9-.3 2-.8 3.2l-1.9 5.5 2.4-6.9h2.9l-2.8 7.8m-6.4-7.8l2.5 7.4" stroke="currentColor" stroke-width="1.5" stroke-linecap="round" stroke-linejoin="round"/></svg>'
    },
    laravel: {
      name: 'Laravel',
      color: '#EF4444',
      svg: '<svg viewBox="0 0 24 24" fill="none" aria-hidden="true"><path d="M3.5 6.8L7.5 4.5l4 2.3v6.5l4-2.3 5 2.9v4.2l-5 2.9-4-2.3v-4.2l-4 2.3-4-2.3V6.8z" stroke="currentColor" stroke-width="1.7" stroke-linejoin="round"/><path d="M3.5 6.8l4 2.3 4-2.3M7.5 9.1v7.6M11.5 13.3l4 2.3 5-2.9M15.5 15.6v4.2" stroke="currentColor" stroke-width="1.4" stroke-linejoin="round"/></svg>'
    },
    astro: {
      name: 'Astro',
      color: '#FF6B2B',
      svg: '<svg viewBox="0 0 24 24" fill="none" aria-hidden="true"><path d="M9.2 4h5.6l4.4 12.2-3.1-1.1-2-5.8h-4.2l-2 5.8-3.1 1.1L9.2 4z" stroke="currentColor" stroke-width="1.7" stroke-linejoin="round"/><path d="M9.6 16.3c.6 1.6 1.6 2.8 2.4 3.7.8-.9 1.8-2.1 2.4-3.7-.8.5-1.6.8-2.4.8s-1.6-.3-2.4-.8z" fill="currentColor"/></svg>'
    },
    react: {
      name: 'React',
      color: '#38BDF8',
      svg: '<svg viewBox="0 0 24 24" fill="none" aria-hidden="true"><circle cx="12" cy="12" r="1.9" fill="currentColor"/><ellipse cx="12" cy="12" rx="9.5" ry="3.8" stroke="currentColor" stroke-width="1.5"/><ellipse cx="12" cy="12" rx="9.5" ry="3.8" transform="rotate(60 12 12)" stroke="currentColor" stroke-width="1.5"/><ellipse cx="12" cy="12" rx="9.5" ry="3.8" transform="rotate(120 12 12)" stroke="currentColor" stroke-width="1.5"/></svg>'
    },
    nextjs: {
      name: 'Next.js',
      color: 'currentColor',
      svg: '<svg viewBox="0 0 24 24" fill="none" aria-hidden="true"><circle cx="12" cy="12" r="9.5" stroke="currentColor" stroke-width="1.7"/><path d="M8.5 16V8.5l8.3 10.6M15.5 8.5v4.8" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"/></svg>'
    },
    vue: {
      name: 'Vue.js',
      color: '#34D399',
      svg: '<svg viewBox="0 0 24 24" fill="none" aria-hidden="true"><path d="M3 5h4.2L12 13.4 16.8 5H21l-9 15.5L3 5z" stroke="currentColor" stroke-width="1.7" stroke-linejoin="round"/><path d="M7.2 5L12 13.4 16.8 5" stroke="currentColor" stroke-width="1.5" stroke-linejoin="round"/></svg>'
    },
    angular: {
      name: 'Angular',
      color: '#DD0031',
      svg: '<svg viewBox="0 0 24 24" fill="none" aria-hidden="true"><path d="M12 3l8.5 3-1.4 11.2L12 21l-7.1-3.8L3.5 6 12 3z" stroke="currentColor" stroke-width="1.7" stroke-linejoin="round"/><path d="M8.6 15.8L12 7.8l3.4 8M9.8 13.4h4.4" stroke="currentColor" stroke-width="1.7" stroke-linecap="round" stroke-linejoin="round"/></svg>'
    },
    svelte: {
      name: 'Svelte',
      color: '#FF3E00',
      svg: '<svg viewBox="0 0 24 24" fill="none" aria-hidden="true"><path d="M16.8 5.2c-1.5-1.3-3.9-1.4-5.7-.3L7.2 7.3c-1.7 1-2.4 3.1-1.6 4.9.3.7.8 1.2 1.4 1.6-.6 1.2-.5 2.7.3 3.9 1.3 1.7 3.7 2.2 5.6 1.1l3.9-2.4c1.7-1 2.4-3.1 1.6-4.9-.3-.7-.8-1.2-1.4-1.6.6-1.2.5-2.7-.2-4.7z" stroke="currentColor" stroke-width="1.7" stroke-linejoin="round"/></svg>'
    },
    vite: {
      name: 'Vite',
      color: '#A78BFA',
      svg: '<svg viewBox="0 0 24 24" fill="none" aria-hidden="true"><path d="M13.5 3L5.5 13.5h5.7L10.3 21l8.2-10.8h-5.6L13.5 3z" stroke="currentColor" stroke-width="1.7" stroke-linejoin="round"/></svg>'
    },
    php: {
      name: 'PHP',
      color: '#8B7CF6',
      svg: '<svg viewBox="0 0 24 24" fill="none" aria-hidden="true"><ellipse cx="12" cy="12" rx="10" ry="6.2" stroke="currentColor" stroke-width="1.7"/><path d="M6.4 14.2v-4.4h1.9c.9 0 1.4.4 1.4 1.2s-.5 1.3-1.4 1.3H6.4M11.1 14.2v-4.4m0 2.1h2.4m0-2.1v4.4M15.4 14.2v-4.4h1.9c.9 0 1.4.4 1.4 1.2s-.5 1.3-1.4 1.3h-1.9" stroke="currentColor" stroke-width="1.4" stroke-linecap="round" stroke-linejoin="round"/></svg>'
    },
    nodejs: {
      name: 'Node.js',
      color: '#4ADE80',
      svg: '<svg viewBox="0 0 24 24" fill="none" aria-hidden="true"><path d="M12 3l7.8 4.5v9L12 21l-7.8-4.5v-9L12 3z" stroke="currentColor" stroke-width="1.7" stroke-linejoin="round"/><path d="M9.2 14.8V9.2l5.6 5.6V9.2" stroke="currentColor" stroke-width="1.6" stroke-linecap="round" stroke-linejoin="round"/></svg>'
    },
    python: {
      name: 'Python',
      color: '#3B82F6',
      svg: '<svg viewBox="0 0 24 24" fill="none" aria-hidden="true"><path d="M12 3.5c-3 0-3.5 1.3-3.5 2.7v2h7v1H6.8C5 9.2 3.8 10.4 3.8 12.6s1.2 3.4 3 3.4h1.7v-2.1c0-1.6 1.3-2.9 3-2.9h4c1.3 0 2.4-1.1 2.4-2.4V6.2c0-1.5-1.1-2.7-3.5-2.7H12z" stroke="currentColor" stroke-width="1.6" stroke-linejoin="round"/><path d="M12 20.5c3 0 3.5-1.3 3.5-2.7v-2h-7v-1h8.7c1.8 0 3-1.2 3-3.4s-1.2-3.4-3-3.4h-1.7v2.1c0 1.6-1.3 2.9-3 2.9h-4c-1.3 0-2.4 1.1-2.4 2.4v2.4c0 1.5 1.1 2.7 3.5 2.7H12z" stroke="currentColor" stroke-width="1.6" stroke-linejoin="round"/></svg>'
    },
    django: {
      name: 'Django',
      color: '#2BA977',
      svg: '<svg viewBox="0 0 24 24" fill="none" aria-hidden="true"><rect x="3.5" y="3.5" width="17" height="17" rx="3.5" stroke="currentColor" stroke-width="1.7"/><path d="M11 7.2v8.6H8.6c-1.3 0-2.1-.8-2.1-2.2s.8-2.2 2.1-2.2H11M14.8 10.6v4.6c0 1.3-.6 2.1-1.9 2.4M14.8 7.6v.6" stroke="currentColor" stroke-width="1.6" stroke-linecap="round" stroke-linejoin="round"/></svg>'
    },
    flask: {
      name: 'Flask',
      color: '#94A3B8',
      svg: '<svg viewBox="0 0 24 24" fill="none" aria-hidden="true"><path d="M9.5 3.5h5M10.5 3.5v5.3L5.6 17.5A2.2 2.2 0 007.5 20.5h9a2.2 2.2 0 001.9-3l-4.9-8.7V3.5" stroke="currentColor" stroke-width="1.7" stroke-linecap="round" stroke-linejoin="round"/><path d="M7.6 14.8h8.8" stroke="currentColor" stroke-width="1.4" stroke-linecap="round"/></svg>'
    },
    mysql: {
      name: 'MySQL / MariaDB',
      color: '#00758F',
      svg: '<svg viewBox="0 0 24 24" fill="none" aria-hidden="true"><ellipse cx="12" cy="6.2" rx="7.5" ry="2.8" stroke="currentColor" stroke-width="1.7"/><path d="M4.5 6.2v11.6c0 1.5 3.4 2.8 7.5 2.8s7.5-1.3 7.5-2.8V6.2" stroke="currentColor" stroke-width="1.7"/><path d="M4.5 12c0 1.5 3.4 2.8 7.5 2.8s7.5-1.3 7.5-2.8" stroke="currentColor" stroke-width="1.5"/></svg>'
    },
    javascript: {
      name: 'JavaScript',
      color: '#FACC15',
      svg: '<svg viewBox="0 0 24 24" fill="none" aria-hidden="true"><rect x="3.5" y="3.5" width="17" height="17" rx="3" stroke="currentColor" stroke-width="1.7"/><path d="M10.2 9.5v6.2c0 1.1-.6 1.7-1.6 1.7-.7 0-1.2-.3-1.6-.8M16.8 11c-.3-.8-1-1.3-1.9-1.3-1 0-1.7.6-1.7 1.4 0 .9.7 1.3 1.8 1.7 1.3.4 2.1 1 2.1 2.2 0 1.4-1.1 2.4-2.5 2.4-1.2 0-2.1-.6-2.5-1.6" stroke="currentColor" stroke-width="1.6" stroke-linecap="round" stroke-linejoin="round"/></svg>'
    },
    html: {
      name: 'Static HTML',
      color: '#F59E0B',
      svg: '<svg viewBox="0 0 24 24" fill="none" aria-hidden="true"><path d="M4.5 3.5h15l-1.4 14.5L12 20.5 5.9 18 4.5 3.5z" stroke="currentColor" stroke-width="1.7" stroke-linejoin="round"/><path d="M8.4 8h7.2l-.3 3.2H9l.2 2.4 2.8.8 2.8-.8.2-1.8" stroke="currentColor" stroke-width="1.5" stroke-linecap="round" stroke-linejoin="round"/></svg>'
    },
    unknown: {
      name: 'Directory',
      color: '#71717A',
      svg: '<svg viewBox="0 0 24 24" fill="none" aria-hidden="true"><path d="M3.5 6.5A2 2 0 015.5 4.5h4.3l2 2.2h6.7a2 2 0 012 2v8.8a2 2 0 01-2 2h-13a2 2 0 01-2-2v-11z" stroke="currentColor" stroke-width="1.7" stroke-linejoin="round"/></svg>'
    }
  };

  function getTechMeta(id) {
    const key = String(id || 'unknown').toLowerCase();
    return ICONS[key] || ICONS.unknown;
  }

  function renderTechIcon(id, opts) {
    const meta = getTechMeta(id);
    const size = (opts && opts.size) || 18;
    const cls = (opts && opts.className) || 'tech-svg';
    const color = (opts && opts.color) || meta.color;
    const title = (opts && opts.title) || meta.name;
    const safeTitle = String(title).replace(/&/g, '&amp;').replace(/"/g, '&quot;').replace(/</g, '&lt;');

    return `<span class="${cls}" style="width:${size}px;height:${size}px;color:${color};" title="${safeTitle}" aria-label="${safeTitle}" role="img">${meta.svg}</span>`;
  }

  function formatStackSummary(project) {
    const techs = Array.isArray(project.technologies) ? project.technologies : [];
    if (techs.length === 0) {
      return (project.stack || 'Directory') + ' project';
    }
    if (techs.length === 1) {
      return techs[0].id === 'unknown' ? 'Local project directory' : techs[0].name + ' project';
    }
    const names = techs.map(t => t.name);
    if (names.length === 2) {
      return 'Built with ' + names[0] + ' and ' + names[1];
    }
    return 'Built with ' + names.slice(0, -1).join(', ') + ', and ' + names[names.length - 1];
  }

  window.LocalhostTechIcons = {
    ICONS,
    getTechMeta,
    renderTechIcon,
    formatStackSummary
  };
})(window);
