(function (window) {
  'use strict';

  function pillClass(severity) {
    if (severity === 'ok') return 'pill-ok';
    if (severity === 'warning') return 'pill-warning';
    if (severity === 'error') return 'pill-error';
    return 'pill-neutral';
  }

  function filterAndSortProjects(projects, state) {
    const q = state.search.trim().toLowerCase();

    const filtered = projects.filter(p => {
      const pref = p.preferences || {};
      const status = pref.status || 'active';

      // Status filter
      if (state.filter === 'favorites' && !pref.favorite) return false;
      if (state.filter === 'git' && !p.has_git) return false;
      if (state.filter === 'attention') {
        const needs = (p.has_git && p.git && p.git.needs_attention) || !p.readable;
        if (!needs) return false;
      }
      if (state.filter === 'archived' && status !== 'archived') return false;

      // Stack filter (matches primary or secondary detected technology)
      if (state.stack !== 'all') {
        const techs = Array.isArray(p.technologies) ? p.technologies : [];
        const matchesStack = p.stack === state.stack || techs.some(t => t.name === state.stack);
        if (!matchesStack) return false;
      }

      // Search query
      if (q !== '') {
        const hay = [
          p.name,
          p.display_name,
          p.stack,
          p.display_url,
          pref.notes || '',
          p.git ? p.git.branch : '',
          p.git ? p.git.health_label : '',
          p.git && p.git.last_push ? p.git.last_push.subject : '',
          p.git && p.git.last_push ? p.git.last_push.author : '',
          p.git && p.git.last_push ? p.git.last_push.short_hash : ''
        ].join(' ').toLowerCase();
        if (!hay.includes(q)) return false;
      }

      return true;
    });

    const severityRank = { error: 0, warning: 1, ok: 2, neutral: 3 };

    return filtered.slice().sort((a, b) => {
      const aPin = a.preferences?.pinned ? 1 : 0;
      const bPin = b.preferences?.pinned ? 1 : 0;
      if (aPin !== bPin) return bPin - aPin;

      if (state.sort === 'name') {
        return (a.display_name || a.name).localeCompare(b.display_name || b.name);
      }

      if (state.sort === 'git') {
        const aRank = a.has_git && a.git ? (severityRank[a.git.health_severity] ?? 3) : 4;
        const bRank = b.has_git && b.git ? (severityRank[b.git.health_severity] ?? 3) : 4;
        if (aRank !== bRank) return aRank - bRank;
        return b.last_activity_ts - a.last_activity_ts;
      }

      // Default: recent activity (active above archived)
      const aArch = (a.preferences?.status === 'archived') ? 1 : 0;
      const bArch = (b.preferences?.status === 'archived') ? 1 : 0;
      if (aArch !== bArch) return aArch - bArch;
      if (a.is_utility !== b.is_utility) return (a.is_utility ? 1 : 0) - (b.is_utility ? 1 : 0);
      if (a.has_git !== b.has_git) return (b.has_git ? 1 : 0) - (a.has_git ? 1 : 0);
      return b.last_activity_ts - a.last_activity_ts;
    });
  }

  function renderProjectList(containerEl, projects, state, helpers) {
    const { escapeHtml, formatRelative, formatExact, selectedProject } = helpers;
    const list = filterAndSortProjects(projects, state);

    if (list.length === 0) {
      containerEl.innerHTML = `
        <div class="empty-state">
          <strong>No matching projects</strong>
          <p style="margin:6px 0 0;font-size:0.84rem;">Try adjusting your search query or clearing active filters.</p>
        </div>
      `;
      return 0;
    }

    containerEl.innerHTML = list.map(p => {
      const pref = p.preferences || {};
      const g = p.git;
      const lp = g && g.last_push ? g.last_push : null;
      const isSelected = selectedProject === p.name;
      const isArchived = pref.status === 'archived';

      let badgeHtml = '<span class="pill pill-neutral">No git</span>';
      if (!p.readable) {
        badgeHtml = '<span class="pill pill-error">Unreadable</span>';
      } else if (p.has_git && g) {
        badgeHtml = `<span class="pill ${pillClass(g.health_severity)}" title="${escapeHtml(g.health_explanation || '')}">${escapeHtml(g.health_label)}</span>`;
      }

      let gitHtml = '';
      if (!p.readable) {
        gitHtml = `<p class="commit-line">Directory permissions prevent inspection.</p>`;
      } else if (p.has_git && g && !g.available) {
        gitHtml = `<p class="commit-line">${escapeHtml(g.error || 'Git unavailable')}</p>`;
      } else if (p.has_git && g && lp) {
        const deltaBits = [];
        if (g.ahead > 0) deltaBits.push('↑' + g.ahead);
        if (g.behind > 0) deltaBits.push('↓' + g.behind);
        gitHtml = `
          <div class="git-top-line">
            <span class="mono-chip sha-chip">${escapeHtml(lp.short_hash)}</span>
            <span class="mono-chip" title="${escapeHtml(g.branch || '')}">${escapeHtml(g.branch || 'HEAD')}</span>
            ${deltaBits.length > 0 ? `<span class="sync-delta" title="Compared to cached remote ref">${escapeHtml(deltaBits.join(' '))}</span>` : ''}
          </div>
          <p class="commit-line" title="${escapeHtml(lp.subject)}">${escapeHtml(lp.subject || '(no commit message)')}</p>
          <div class="commit-meta">
            <span title="${escapeHtml(formatExact(lp.timestamp))}">${escapeHtml(lp.label)} ${escapeHtml(formatRelative(lp.timestamp))}</span>
            <span>${escapeHtml(lp.author)}</span>
          </div>
        `;
      } else if (p.has_git && g) {
        gitHtml = `
          <div class="git-top-line"><span class="mono-chip">${escapeHtml(g.branch || 'main')}</span></div>
          <p class="commit-line">Repository initialized, no commits yet</p>
        `;
      } else {
        gitHtml = `
          <p class="commit-line" style="color:var(--ink-secondary);">No Git repository</p>
          <div class="commit-meta"><span>Folder modified ${escapeHtml(formatExact(p.mtime))}</span></div>
        `;
      }

      const tags = [];
      if (pref.pinned) tags.push('<span class="card-tag card-tag-pin">Pinned</span>');
      if (pref.status === 'paused') tags.push('<span class="card-tag">Paused</span>');
      if (pref.status === 'archived') tags.push('<span class="card-tag">Archived</span>');

      const iconsApi = window.LocalhostTechIcons;
      const techs = Array.isArray(p.technologies) ? p.technologies : [];
      const primaryId = p.primary_tech || (techs[0] ? techs[0].id : 'unknown');
      const stackSummary = iconsApi ? iconsApi.formatStackSummary(p) : (p.stack + ' project');
      const primaryIconHtml = iconsApi
        ? iconsApi.renderTechIcon(primaryId, { size: 32, className: 'tech-icon-wrap tech-icon-primary', title: stackSummary })
        : '';
      const secondaryTechs = techs.slice(1).filter(t => t.role !== 'inferred').slice(0, 3);
      const secondaryHtml = iconsApi && secondaryTechs.length > 0
        ? `<span class="tech-secondary-strip" aria-label="Additional technologies">${secondaryTechs.map(t =>
            iconsApi.renderTechIcon(t.id, { size: 20, className: 'tech-icon-wrap tech-icon-secondary', title: t.name })
          ).join('')}</span>`
        : '';

      return `
        <article class="project-card ${isSelected ? 'is-selected' : ''} ${isArchived ? 'is-archived' : ''}" data-project="${escapeHtml(p.name)}" tabindex="0" role="button" aria-label="Inspect ${escapeHtml(p.display_name || p.name)} — ${escapeHtml(stackSummary)}">
          <div class="card-head">
            <div class="card-title-group">
              <div class="card-title-row">
                ${primaryIconHtml}
                <h2 class="card-name" title="${escapeHtml(p.display_name || p.name)}">${escapeHtml(p.display_name || p.name)}</h2>
                ${tags.join('')}
              </div>
              <div class="card-subrow">
                <span class="stack-dot" style="background:${escapeHtml(p.stack_color)}" aria-hidden="true"></span>
                <span class="card-stack-label">${escapeHtml(p.stack)}</span>
                ${secondaryHtml}
                <span class="card-url" title="${escapeHtml(p.url)}">${escapeHtml(p.display_url)}</span>
              </div>
            </div>
            <div class="card-head-right">
              <button type="button" class="fav-btn" data-fav="${escapeHtml(p.name)}" aria-pressed="${pref.favorite ? 'true' : 'false'}" aria-label="${pref.favorite ? 'Remove favorite' : 'Favorite project'}" title="${pref.favorite ? 'Remove favorite' : 'Favorite'}">
                <svg viewBox="0 0 24 24" fill="${pref.favorite ? 'currentColor' : 'none'}" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                  <polygon points="12 2 15.09 8.26 22 9.27 17 14.14 18.18 21.02 12 17.77 5.82 21.02 7 14.14 2 9.27 8.91 8.26 12 2"/>
                </svg>
              </button>
              ${badgeHtml}
            </div>
          </div>

          <div class="card-git">${gitHtml}</div>

          <div class="card-foot">
            <div class="card-actions">
              <a class="btn btn-primary btn-sm" href="${escapeHtml(p.url)}" target="_blank" rel="noopener" data-stop-card="true">Open</a>
              ${p.has_git && g && g.remote_web_url ? `
                <a class="btn btn-sm" href="${escapeHtml(g.remote_web_url)}" target="_blank" rel="noopener" data-stop-card="true">Repo</a>
              ` : ''}
              <button type="button" class="btn btn-ghost btn-sm" data-copy-path="${escapeHtml(p.path)}" data-stop-card="true" title="Copy local path">Copy path</button>
            </div>
            <button type="button" class="btn btn-ghost btn-sm" data-inspect-btn="${escapeHtml(p.name)}">Inspect</button>
          </div>
        </article>
      `;
    }).join('');

    return list.length;
  }

  window.LocalhostProjectList = { renderProjectList, filterAndSortProjects };
})(window);
