(function (window) {
  'use strict';

  function createInspector({ onClose, onSavePreferences, onCopy, escapeHtml, formatRelative, formatExact }) {
    const panel = document.getElementById('inspector-panel');
    const scrim = document.getElementById('inspector-scrim');
    const dragHandle = document.getElementById('inspector-drag-handle');
    const closeBtn = document.getElementById('inspector-close');
    const titleEl = document.getElementById('inspector-title');
    const subtitleEl = document.getElementById('inspector-subtitle');
    const bodyEl = document.getElementById('inspector-body');

    let currentProject = null;
    let isOpen = false;
    let previouslyFocused = null;
    let dragging = false;
    let startCoord = 0;
    let currentDelta = 0;

    const isMobile = () => window.matchMedia('(max-width: 760px)').matches;

    function pillClass(severity) {
      if (severity === 'ok') return 'pill-ok';
      if (severity === 'warning') return 'pill-warning';
      if (severity === 'error') return 'pill-error';
      return 'pill-neutral';
    }

    function render(project) {
      currentProject = project;
      const pref = project.preferences || {};
      const g = project.git;
      const lp = g && g.last_push ? g.last_push : null;
      const rt = project.runtime || {};

      titleEl.textContent = project.display_name || project.name;
      subtitleEl.textContent = project.name + ' • ' + project.display_url + ' • ' + project.stack;

      const actions = [];
      actions.push(`<a class="btn btn-primary" href="${escapeHtml(project.url)}" target="_blank" rel="noopener">Open website</a>`);
      if (project.has_git && g && g.remote_web_url) {
        actions.push(`<a class="btn" href="${escapeHtml(g.remote_web_url)}" target="_blank" rel="noopener">Open repository</a>`);
      }
      actions.push(`<button type="button" class="btn" data-copy="${escapeHtml(project.path)}">Copy path</button>`);
      if (project.has_git && g && g.remote_url) {
        actions.push(`<button type="button" class="btn" data-copy="${escapeHtml(g.remote_url)}">Copy remote URL</button>`);
      }
      if (pref.actions?.open_editor !== false && project.actions?.editor_url) {
        actions.push(`<a class="btn" href="${escapeHtml(project.actions.editor_url)}">Open in ${escapeHtml(project.actions.editor_name || 'Editor')}</a>`);
      }
      if (pref.actions?.copy_terminal !== false && project.actions?.terminal_cmd) {
        actions.push(`<button type="button" class="btn" data-copy="${escapeHtml(project.actions.terminal_cmd)}">Copy terminal cd</button>`);
      }

      let gitSection = '';
      if (project.has_git && g) {
        const commitBase = g.remote_web_url && /github\.com|gitlab\.com/i.test(g.remote_web_url)
          ? g.remote_web_url + '/commit/'
          : null;

        gitSection = `
          <section class="insp-section">
            <h3>Git status &amp; synchronization</h3>
            <dl class="insp-kv">
              <dt>Health</dt>
              <dd><span class="pill ${pillClass(g.health_severity)}">${escapeHtml(g.health_label)}</span></dd>
              <dt>Branch</dt>
              <dd class="mono">${escapeHtml(g.branch || 'unknown')}${g.upstream ? ' → ' + escapeHtml(g.upstream) : ''}</dd>
              <dt>Sync delta</dt>
              <dd>${g.upstream ? `${g.ahead} ahead, ${g.behind} behind` : 'No upstream tracking branch'}</dd>
              <dt>Working tree</dt>
              <dd>${g.dirty_count === 0 ? 'Clean' : `${g.staged_count} staged, ${g.modified_count} modified, ${g.untracked_count} untracked`}</dd>
              ${lp ? `
                <dt>${escapeHtml(lp.label)}</dt>
                <dd>${escapeHtml(formatExact(lp.timestamp))} (${escapeHtml(formatRelative(lp.timestamp))})</dd>
                <dt>Commit</dt>
                <dd class="mono">${escapeHtml(lp.short_hash)} by ${escapeHtml(lp.author)}</dd>
              ` : ''}
              ${g.last_local_push_event ? `
                <dt>Last git push</dt>
                <dd>${escapeHtml(formatExact(g.last_local_push_event.timestamp))} to <code>${escapeHtml(g.last_local_push_event.branch)}</code></dd>
              ` : ''}
            </dl>
            <p class="insp-note">${escapeHtml(g.health_explanation || '')}</p>
            ${g.remote_ref_note ? `<p class="insp-note">${escapeHtml(g.remote_ref_note)}</p>` : ''}
            ${g.changed_files && g.changed_files.length > 0 ? `
              <ul class="changed-files" aria-label="Changed files">
                ${g.changed_files.map(f => `<li><span class="cf-code">${escapeHtml(f.code)}</span><span>${escapeHtml(f.path)}</span></li>`).join('')}
              </ul>
            ` : ''}
          </section>

          <section class="insp-section">
            <h3>Recent commits</h3>
            <ul class="commit-list">
              ${(g.recent_commits || []).map(c => `
                <li>
                  <div class="cl-top">
                    ${commitBase
                      ? `<a class="cl-sha" href="${escapeHtml(commitBase + c.hash)}" target="_blank" rel="noopener">${escapeHtml(c.short_hash)}</a>`
                      : `<span class="cl-sha">${escapeHtml(c.short_hash)}</span>`
                    }
                    <span>${escapeHtml(formatExact(c.timestamp))}</span>
                  </div>
                  <div class="cl-msg">${escapeHtml(c.subject)}</div>
                  <div class="cl-author">${escapeHtml(c.author)}</div>
                </li>
              `).join('') || '<li>No commits recorded yet.</li>'}
            </ul>
          </section>
        `;
      } else {
        gitSection = `
          <section class="insp-section">
            <h3>Git status</h3>
            <p class="insp-note" style="margin-top:0;">This directory does not contain a Git repository. Folder last modified ${escapeHtml(formatExact(project.mtime))}.</p>
          </section>
        `;
      }

      const runtimeFacts = [
        ['Stack', project.stack],
        ['Local URL', project.display_url + (project.has_vhost ? ' (Nginx vhost)' : ' (path route)')],
        ['Filesystem', project.path],
        ['Entry file', rt.entry_file || 'Not detected'],
        ['Manifests', [
          rt.has_composer ? 'composer.json' : null,
          rt.has_package_json ? 'package.json' : null,
          rt.has_dockerfile ? 'Docker' : null,
          rt.has_readme ? 'README' : null
        ].filter(Boolean).join(', ') || 'None detected']
      ];
      if (rt.npm_scripts && rt.npm_scripts.length > 0) {
        runtimeFacts.push(['npm scripts', rt.npm_scripts.join(', ')]);
      }

      const iconsApi = window.LocalhostTechIcons;
      const detectedTechs = Array.isArray(project.technologies) ? project.technologies : [];
      const techStackSection = `
        <section class="insp-section">
          <h3>Technology stack</h3>
          <ul class="tech-stack-list">
            ${detectedTechs.map(t => `
              <li class="tech-stack-item">
                <span class="tech-tile tech-tile-sm">${iconsApi ? iconsApi.renderTechIcon(t.id, { size: 17, className: 'tech-svg', title: t.name }) : ''}</span>
                <div class="tech-stack-copy">
                  <div class="tech-stack-head">
                    <strong>${escapeHtml(t.name)}</strong>
                    <span class="card-tag ${t.role === 'primary' ? 'card-tag-pin' : ''}">${escapeHtml(t.role === 'primary' ? 'Primary' : (t.role === 'inferred' ? 'Inferred' : 'Secondary'))}</span>
                  </div>
                  <span class="tech-stack-evidence">${escapeHtml(t.evidence || '')}</span>
                </div>
              </li>
            `).join('') || '<li class="insp-note" style="margin:0;">No technology detected.</li>'}
          </ul>
        </section>
      `;

      bodyEl.innerHTML = `
        <section class="insp-section">
          <h3>Quick actions</h3>
          <div class="insp-actions">${actions.join('')}</div>
          <p class="insp-note">Editor links use your OS protocol handler (${escapeHtml(project.actions?.editor_name || 'VS Code')}). Terminal integration copies a safe <code>cd</code> command since browsers cannot spawn arbitrary shells.</p>
        </section>

        ${techStackSection}

        ${gitSection}

        <section class="insp-section">
          <h3>Environment &amp; runtime</h3>
          <dl class="insp-kv">
            ${runtimeFacts.map(([k, v]) => `<dt>${escapeHtml(k)}</dt><dd class="${k === 'Filesystem' || k === 'Entry file' ? 'mono' : ''}">${escapeHtml(v)}</dd>`).join('')}
          </dl>
        </section>

        <section class="insp-section">
          <h3>Project preferences</h3>
          <form class="pref-form" id="pref-form">
            <div class="pref-toggles">
              <button type="button" class="btn btn-sm ${pref.favorite ? 'btn-primary' : ''}" data-pref-toggle="favorite" aria-pressed="${pref.favorite ? 'true' : 'false'}">
                ${pref.favorite ? '★ Favorited' : '☆ Favorite'}
              </button>
              <button type="button" class="btn btn-sm ${pref.pinned ? 'btn-primary' : ''}" data-pref-toggle="pinned" aria-pressed="${pref.pinned ? 'true' : 'false'}">
                ${pref.pinned ? 'Pinned' : 'Pin to top'}
              </button>
            </div>

            <div class="pref-field">
              <label for="pref-status">Lifecycle status</label>
              <select id="pref-status" name="status">
                <option value="active" ${pref.status === 'active' ? 'selected' : ''}>Active</option>
                <option value="paused" ${pref.status === 'paused' ? 'selected' : ''}>Paused</option>
                <option value="archived" ${pref.status === 'archived' ? 'selected' : ''}>Archived</option>
              </select>
            </div>

            <div class="pref-field">
              <label for="pref-alias">Display alias (optional)</label>
              <input id="pref-alias" name="alias" type="text" maxlength="80" value="${escapeHtml(pref.alias || '')}" placeholder="${escapeHtml(project.name)}">
            </div>

            <div class="pref-field">
              <label for="pref-notes">Personal notes</label>
              <textarea id="pref-notes" name="notes" maxlength="1000" placeholder="Ports, test accounts, reminders...">${escapeHtml(pref.notes || '')}</textarea>
            </div>

            <div class="pref-toggles" style="font-size:0.8rem;color:var(--ink-secondary);">
              <label style="display:inline-flex;align-items:center;gap:6px;cursor:pointer;">
                <input type="checkbox" name="action_open_editor" ${pref.actions?.open_editor !== false ? 'checked' : ''}>
                Show editor action
              </label>
              <label style="display:inline-flex;align-items:center;gap:6px;cursor:pointer;">
                <input type="checkbox" name="action_copy_terminal" ${pref.actions?.copy_terminal !== false ? 'checked' : ''}>
                Show terminal action
              </label>
            </div>

            <div style="display:flex;justify-content:flex-end;">
              <button type="submit" class="btn btn-primary btn-sm">Save preferences</button>
            </div>
          </form>
        </section>
      `;
    }

    function open(project, triggerEl) {
      previouslyFocused = triggerEl || document.activeElement;
      render(project);
      isOpen = true;
      panel.style.transform = '';
      panel.classList.add('is-open');
      panel.setAttribute('aria-hidden', 'false');
      scrim.classList.add('is-open');
      scrim.setAttribute('aria-hidden', 'false');
      requestAnimationFrame(() => closeBtn.focus());
    }

    function close() {
      if (!isOpen) return;
      isOpen = false;
      currentProject = null;
      panel.style.transform = '';
      panel.classList.remove('is-open', 'is-dragging');
      panel.setAttribute('aria-hidden', 'true');
      scrim.classList.remove('is-open');
      scrim.setAttribute('aria-hidden', 'true');
      if (onClose) onClose();
      if (previouslyFocused && typeof previouslyFocused.focus === 'function') {
        previouslyFocused.focus();
      }
      previouslyFocused = null;
    }

    // Drag-to-dismiss on header (desktop horizontal, mobile vertical)
    dragHandle.addEventListener('pointerdown', (e) => {
      if (e.target.closest('button')) return;
      dragging = true;
      currentDelta = 0;
      startCoord = isMobile() ? e.clientY : e.clientX;
      dragHandle.setPointerCapture(e.pointerId);
      panel.classList.add('is-dragging');
    });

    dragHandle.addEventListener('pointermove', (e) => {
      if (!dragging) return;
      const coord = isMobile() ? e.clientY : e.clientX;
      const delta = Math.max(0, coord - startCoord);
      currentDelta = delta;
      panel.style.transform = isMobile()
        ? `translate3d(0, ${delta}px, 0)`
        : `translate3d(${delta}px, 0, 0)`;
    });

    function endDrag(e) {
      if (!dragging) return;
      dragging = false;
      try { dragHandle.releasePointerCapture(e.pointerId); } catch (_) {}
      panel.classList.remove('is-dragging');
      const threshold = isMobile() ? 110 : 120;
      if (currentDelta > threshold) {
        close();
      } else {
        panel.style.transform = '';
      }
    }

    dragHandle.addEventListener('pointerup', endDrag);
    dragHandle.addEventListener('pointercancel', endDrag);

    closeBtn.addEventListener('click', close);
    scrim.addEventListener('click', close);

    bodyEl.addEventListener('click', (e) => {
      const copyBtn = e.target.closest('[data-copy]');
      if (copyBtn) {
        onCopy(copyBtn.getAttribute('data-copy'));
        return;
      }

      const toggleBtn = e.target.closest('[data-pref-toggle]');
      if (toggleBtn && currentProject) {
        const key = toggleBtn.getAttribute('data-pref-toggle');
        const nextVal = !currentProject.preferences[key];
        onSavePreferences(currentProject.name, { [key]: nextVal });
      }
    });

    bodyEl.addEventListener('submit', (e) => {
      const form = e.target.closest('#pref-form');
      if (!form || !currentProject) return;
      e.preventDefault();
      const fd = new FormData(form);
      onSavePreferences(currentProject.name, {
        status: String(fd.get('status') || 'active'),
        alias: String(fd.get('alias') || ''),
        notes: String(fd.get('notes') || ''),
        actions: {
          open_editor: form.querySelector('[name="action_open_editor"]')?.checked ?? true,
          copy_terminal: form.querySelector('[name="action_copy_terminal"]')?.checked ?? true
        }
      });
    });

    // Focus trap inside inspector dialog
    panel.addEventListener('keydown', (e) => {
      if (!isOpen || e.key !== 'Tab') return;
      const focusable = Array.from(panel.querySelectorAll('a[href], button:not([disabled]), input:not([disabled]), select:not([disabled]), textarea:not([disabled]), [tabindex]:not([tabindex="-1"])'));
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
    });

    return {
      open,
      close,
      refresh(project) {
        if (isOpen && currentProject && project && currentProject.name === project.name) {
          render(project);
        }
      },
      isOpen: () => isOpen,
      getProjectName: () => (currentProject ? currentProject.name : null)
    };
  }

  window.LocalhostInspector = { createInspector };
})(window);
