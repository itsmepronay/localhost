(function (window) {
  'use strict';

  /**
   * Local Technology & Framework Logo Registry.
   *
   * Official full-color SVG logos bundled locally from Coloured Icons v1.9.7 (MIT License):
   * https://github.com/dheereshag/coloured-icons
   * See assets/icons/tech/LICENSE-COLOURED-ICONS.txt for full license text.
   *
   * Rendered via <img> elements with explicit width/height and object-fit: contain
   * so logos work 100% offline with zero CDN dependency and zero CSS content:url() quirks.
   */
  const BASE = 'assets/icons/tech/';
  const FALLBACK_SRC = BASE + 'folder.svg';

  const ICONS = {
    wordpress:  { name: 'WordPress',       dark: 'wordpress.svg',    light: 'wordpress.svg' },
    laravel:    { name: 'Laravel',         dark: 'laravel.svg',      light: 'laravel.svg' },
    astro:      { name: 'Astro',           dark: 'astro-light.svg',  light: 'astro.svg' },
    react:      { name: 'React',           dark: 'react.svg',        light: 'react.svg' },
    nextjs:     { name: 'Next.js',         dark: 'nextjs-light.svg', light: 'nextjs.svg' },
    vue:        { name: 'Vue.js',          dark: 'vue.svg',          light: 'vue.svg' },
    angular:    { name: 'Angular',         dark: 'angular.svg',      light: 'angular.svg' },
    svelte:     { name: 'Svelte',          dark: 'svelte.svg',       light: 'svelte.svg' },
    vite:       { name: 'Vite',            dark: 'vite.svg',         light: 'vite.svg' },
    php:        { name: 'PHP',             dark: 'php.svg',          light: 'php.svg' },
    nodejs:     { name: 'Node.js',         dark: 'nodejs.svg',       light: 'nodejs.svg' },
    python:     { name: 'Python',          dark: 'python.svg',       light: 'python.svg' },
    django:     { name: 'Django',          dark: 'django.svg',       light: 'django.svg' },
    flask:      { name: 'Flask',           dark: 'flask-light.svg',  light: 'flask.svg' },
    mysql:      { name: 'MySQL / MariaDB', dark: 'mysql.svg',        light: 'mysql.svg' },
    javascript: { name: 'JavaScript',      dark: 'javascript.svg',   light: 'javascript.svg' },
    html:       { name: 'Static HTML',     dark: 'html.svg',         light: 'html.svg' },
    unknown:    { name: 'Directory',       dark: 'folder.svg',       light: 'folder.svg' }
  };

  function getTechMeta(id) {
    const key = String(id || 'unknown').toLowerCase();
    return ICONS[key] || ICONS.unknown;
  }

  function escapeAttr(val) {
    return String(val ?? '')
      .replace(/&/g, '&amp;')
      .replace(/"/g, '&quot;')
      .replace(/</g, '&lt;')
      .replace(/>/g, '&gt;');
  }

  function renderTechIcon(id, opts) {
    const meta = getTechMeta(id);
    const size = Number((opts && opts.size) || 24);
    const cls = (opts && opts.className) || 'tech-icon-wrap';
    const title = (opts && opts.title) || meta.name;
    const safeTitle = escapeAttr(title);
    const onErr = `this.onerror=null;this.src='${FALLBACK_SRC}';`;

    if (meta.dark === meta.light) {
      const src = BASE + meta.dark;
      return `<span class="${cls}" style="width:${size}px;height:${size}px;" title="${safeTitle}">` +
        `<img class="tech-logo" src="${src}" width="${size}" height="${size}" alt="${safeTitle}" loading="eager" decoding="async" onerror="${onErr}">` +
        `</span>`;
    }

    const darkSrc = BASE + meta.dark;
    const lightSrc = BASE + meta.light;
    return `<span class="${cls}" style="width:${size}px;height:${size}px;" title="${safeTitle}">` +
      `<img class="tech-logo tech-logo-on-dark" src="${darkSrc}" width="${size}" height="${size}" alt="${safeTitle}" loading="eager" decoding="async" onerror="${onErr}">` +
      `<img class="tech-logo tech-logo-on-light" src="${lightSrc}" width="${size}" height="${size}" alt="${safeTitle}" loading="eager" decoding="async" onerror="${onErr}">` +
      `</span>`;
  }

  function formatStackSummary(project) {
    const allTechs = Array.isArray(project.technologies) ? project.technologies : [];
    const techs = allTechs.filter(t => t.role !== 'inferred');
    const list = techs.length > 0 ? techs : allTechs;
    if (list.length === 0) {
      return (project.stack || 'Directory') + ' project';
    }
    if (list.length === 1) {
      return list[0].id === 'unknown' ? 'Local project directory' : list[0].name + ' project';
    }
    const names = list.map(t => t.name);
    if (names.length === 2) {
      return 'Built with ' + names[0] + ' and ' + names[1];
    }
    return 'Built with ' + names.slice(0, -1).join(', ') + ', and ' + names[names.length - 1];
  }

  window.LocalhostTechIcons = {
    ICONS,
    COLOURED_ICONS_VERSION: '1.9.7',
    BASE,
    FALLBACK_SRC,
    getTechMeta,
    renderTechIcon,
    formatStackSummary
  };
})(window);
