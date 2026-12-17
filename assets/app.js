(function () {
  'use strict';

  var storage = {
    get: function (key) {
      try { return window.localStorage.getItem(key); } catch (e) { return null; }
    },
    set: function (key, value) {
      try { window.localStorage.setItem(key, value); } catch (e) { /* private mode / quota */ }
    },
    remove: function (key) {
      try { window.localStorage.removeItem(key); } catch (e) { /* ignore */ }
    }
  };

  // ---------------------------------------------------------------------------
  // Timezone sync (date groups follow the visitor's timezone)
  // ---------------------------------------------------------------------------
  try {
    var tz = Intl.DateTimeFormat().resolvedOptions().timeZone;
    if (tz) {
      var match = document.cookie.match(/(?:^|;\s*)tz=([^;]+)/);
      var current = match ? decodeURIComponent(match[1]) : 'Asia/Shanghai';
      if (current !== tz && !sessionStorage.getItem('tz_synced')) {
        sessionStorage.setItem('tz_synced', '1');
        document.cookie = 'tz=' + encodeURIComponent(tz) + '; Path=/; Max-Age=31536000; SameSite=Lax';
        location.reload();
      }
    }
  } catch (e) {
    /* ignore */
  }

  // ---------------------------------------------------------------------------
  // Theme toggle (M1 baseline: light / dark; full dynamic colour in M4)
  // ---------------------------------------------------------------------------
  function effectiveTheme() {
    var explicit = document.documentElement.getAttribute('data-theme');
    if (explicit === 'dark' || explicit === 'light') {
      return explicit;
    }
    return window.matchMedia && window.matchMedia('(prefers-color-scheme: dark)').matches ? 'dark' : 'light';
  }
  try {
    var savedTheme = storage.get('memos_theme');
    if (savedTheme === 'dark' || savedTheme === 'light') {
      document.documentElement.setAttribute('data-theme', savedTheme);
    }
  } catch (e) {
    /* ignore */
  }
  function onThemeToggle() {
    var next = effectiveTheme() === 'dark' ? 'light' : 'dark';
    document.documentElement.setAttribute('data-theme', next);
    storage.set('memos_theme', next);
    var meta = document.querySelector('meta[name="theme-color"]');
    if (meta) {
      meta.setAttribute('content', next === 'dark' ? '#141218' : '#FEF7FF');
    }
  }

  // ---------------------------------------------------------------------------
  // Toast
  // ---------------------------------------------------------------------------
  var toastTimer = null;
  function showToast(message) {
    var el = document.getElementById('toast');
    if (!el) {
      return;
    }
    el.textContent = message;
    el.hidden = false;
    window.requestAnimationFrame(function () {
      el.classList.add('toast-visible');
    });
    window.clearTimeout(toastTimer);
    toastTimer = window.setTimeout(function () {
      el.classList.remove('toast-visible');
      el.hidden = true;
    }, 2200);
  }

  function legacyCopy(text) {
    try {
      var area = document.createElement('textarea');
      area.value = text;
      area.setAttribute('readonly', '');
      area.style.position = 'fixed';
      area.style.top = '-1000px';
      area.style.opacity = '0';
      document.body.appendChild(area);
      area.select();
      var ok = document.execCommand('copy');
      area.remove();
      return ok;
    } catch (e) {
      return false;
    }
  }

  // ---------------------------------------------------------------------------
  // Menus (avatar dropdown + visibility menu)
  // ---------------------------------------------------------------------------
  function menuWrapOf(el) {
    return el ? el.closest('.js-menu') : null;
  }

  function closeMenu(wrap) {
    if (!wrap) {
      return;
    }
    wrap.classList.remove('is-open');
    var trigger = wrap.querySelector('.js-menu-trigger, .js-visibility-toggle');
    var panel = wrap.querySelector('.menu-panel');
    if (trigger) {
      trigger.setAttribute('aria-expanded', 'false');
    }
    if (panel) {
      panel.hidden = true;
    }
  }

  function openMenu(wrap) {
    closeAllMenus(wrap);
    wrap.classList.add('is-open');
    var trigger = wrap.querySelector('.js-menu-trigger, .js-visibility-toggle');
    var panel = wrap.querySelector('.menu-panel');
    if (trigger) {
      trigger.setAttribute('aria-expanded', 'true');
    }
    if (panel) {
      panel.hidden = false;
    }
  }

  function closeAllMenus(except) {
    document.querySelectorAll('.js-menu.is-open').forEach(function (wrap) {
      if (wrap !== except) {
        closeMenu(wrap);
      }
    });
  }

  function closeDetails(except) {
    document.querySelectorAll('details[open]').forEach(function (d) {
      if (d !== except) {
        d.removeAttribute('open');
      }
    });
  }

  document.addEventListener('click', function (event) {
    var target = event.target;
    if (!(target instanceof Element)) {
      return;
    }

    // Avatar chip / visibility menu trigger
    var trigger = target.closest('.js-menu-trigger, .js-visibility-toggle');
    if (trigger) {
      event.preventDefault();
      var wrap = menuWrapOf(trigger);
      if (wrap) {
        if (wrap.classList.contains('is-open')) {
          closeMenu(wrap);
        } else {
          openMenu(wrap);
        }
      }
      return;
    }

    if (!target.closest('.js-menu')) {
      closeAllMenus();
    }
    if (!target.closest('details')) {
      closeDetails();
    }
  });

  // Hover-to-open for the avatar chip menu on pointer devices (150ms debounce)
  document.querySelectorAll('.js-menu-hover').forEach(function (wrap) {
    var timer = null;
    var isHoverCapable = window.matchMedia && window.matchMedia('(hover: hover) and (pointer: fine)').matches;
    if (!isHoverCapable) {
      return;
    }
    wrap.addEventListener('mouseenter', function () {
      window.clearTimeout(timer);
      timer = window.setTimeout(function () {
        if (!wrap.classList.contains('is-open')) {
          openMenu(wrap);
        }
      }, 150);
    });
    wrap.addEventListener('mouseleave', function () {
      window.clearTimeout(timer);
      timer = window.setTimeout(function () {
        closeMenu(wrap);
      }, 180);
    });
  });

  document.addEventListener('keydown', function (event) {
    var target = event.target;
    var inField = target instanceof Element && (target.matches('input, textarea, select') || target.isContentEditable);
    if (event.key === 'Escape') {
      var open = document.querySelector('.js-menu.is-open');
      if (open) {
        var t = open.querySelector('.js-menu-trigger, .js-visibility-toggle');
        closeMenu(open);
        if (t) { t.focus(); }
        return;
      }
      if (document.querySelector('details[open]')) {
        closeDetails();
        return;
      }
      var bar = document.querySelector('.js-app-bar.is-searching');
      if (bar) {
        bar.classList.remove('is-searching');
        var toggleBtn = bar.querySelector('.js-search-toggle');
        if (toggleBtn) { toggleBtn.setAttribute('aria-expanded', 'false'); }
      }
      return;
    }
    if (inField) {
      return;
    }
    if (event.key === 'n' || event.key === 'N') {
      if (!event.ctrlKey && !event.metaKey && !event.altKey) {
        event.preventDefault();
        gotoEditor();
      }
    } else if (event.key === '/') {
      event.preventDefault();
      focusSearch();
    }
  });

  // Keep focus inside the menu when opened with keyboard and ArrowDown pressed
  document.addEventListener('keydown', function (event) {
    if (event.key !== 'ArrowDown') {
      return;
    }
    var active = document.activeElement;
    if (!(active instanceof Element) || !active.matches('.js-menu-trigger, .js-visibility-toggle')) {
      return;
    }
    var wrap = menuWrapOf(active);
    if (!wrap) {
      return;
    }
    if (!wrap.classList.contains('is-open')) {
      openMenu(wrap);
    }
    var first = wrap.querySelector('.menu-panel .menu-item, .menu-panel .js-visibility-option');
    if (first) {
      event.preventDefault();
      first.focus();
    }
  });

  // ---------------------------------------------------------------------------
  // Top bar: mobile search expand + clear button
  // ---------------------------------------------------------------------------
  var appBar = document.querySelector('.js-app-bar');
  var searchInput = document.querySelector('.js-search-input');
  var searchClear = document.querySelector('.js-search-clear');

  function focusSearch() {
    if (!searchInput) {
      return;
    }
    if (appBar && appBar.offsetWidth < 600) {
      appBar.classList.add('is-searching');
      var toggleBtn = appBar.querySelector('.js-search-toggle');
      if (toggleBtn) { toggleBtn.setAttribute('aria-expanded', 'true'); }
    }
    searchInput.focus();
  }

  function syncSearchClear() {
    if (searchClear && searchInput) {
      searchClear.hidden = searchInput.value === '';
    }
  }
  syncSearchClear();
  if (searchInput) {
    searchInput.addEventListener('input', syncSearchClear);
  }
  if (searchClear) {
    searchClear.addEventListener('click', function () {
      if (searchInput) {
        searchInput.value = '';
        syncSearchClear();
        searchInput.focus();
      }
    });
  }
  var searchToggle = document.querySelector('.js-search-toggle');
  if (searchToggle && appBar) {
    searchToggle.addEventListener('click', function () {
      var open = appBar.classList.toggle('is-searching');
      searchToggle.setAttribute('aria-expanded', open ? 'true' : 'false');
      if (open && searchInput) {
        searchInput.focus();
      }
    });
  }
  var searchClose = document.querySelector('.js-search-close');
  if (searchClose && appBar) {
    searchClose.addEventListener('click', function () {
      appBar.classList.remove('is-searching');
      if (searchToggle) { searchToggle.setAttribute('aria-expanded', 'false'); }
    });
  }

  var themeBtn = document.querySelector('[data-theme-toggle]');
  if (themeBtn) {
    themeBtn.addEventListener('click', onThemeToggle);
  }

  // ---------------------------------------------------------------------------
  // Copy link (card icon button: link -> check + toast)
  // ---------------------------------------------------------------------------
  document.addEventListener('click', function (event) {
    var target = event.target;
    if (!(target instanceof Element)) {
      return;
    }
    var button = target.closest('.js-copy-link');
    if (!button) {
      return;
    }
    var url = button.getAttribute('data-copy-url') || '';
    if (!url) {
      return;
    }
    var done = function (ok) {
      showToast(ok ? '链接已复制' : '复制失败，请手动复制：' + url);
      if (ok) {
        button.classList.add('is-copied');
        window.setTimeout(function () {
          button.classList.remove('is-copied');
        }, 1600);
      }
    };
    if (navigator.clipboard && window.isSecureContext) {
      navigator.clipboard.writeText(url).then(function () {
        done(true);
      }).catch(function () {
        done(legacyCopy(url));
      });
    } else {
      done(legacyCopy(url));
    }
  });

  // ---------------------------------------------------------------------------
  // Confirm on destructive forms
  // ---------------------------------------------------------------------------
  document.addEventListener('submit', function (event) {
    var form = event.target;
    if (form instanceof HTMLFormElement && form.getAttribute('data-confirm')) {
      if (!window.confirm(form.getAttribute('data-confirm'))) {
        event.preventDefault();
      }
    }
  });

  // ---------------------------------------------------------------------------
  // Markdown format toolbar
  // ---------------------------------------------------------------------------
  function applyWrap(textarea, before, after, placeholder) {
    var start = textarea.selectionStart;
    var end = textarea.selectionEnd;
    var value = textarea.value;
    var selected = value.slice(start, end);

    // Already wrapped (inside or around the selection) -> unwrap.
    if (value.slice(start - before.length, start) === before && value.slice(end, end + after.length) === after) {
      textarea.value = value.slice(0, start - before.length) + selected + value.slice(end + after.length);
      textarea.setSelectionRange(start - before.length, start - before.length + selected.length);
      return;
    }
    if (selected.length >= before.length + after.length && selected.indexOf(before) === 0 && selected.slice(-after.length) === after) {
      var inner = selected.slice(before.length, selected.length - after.length);
      textarea.value = value.slice(0, start) + inner + value.slice(end);
      textarea.setSelectionRange(start, start + inner.length);
      return;
    }
    var text = selected === '' ? placeholder : selected;
    textarea.value = value.slice(0, start) + before + text + after + value.slice(end);
    if (selected === '') {
      textarea.setSelectionRange(start + before.length, start + before.length + text.length);
    } else {
      textarea.setSelectionRange(start + before.length, start + before.length + text.length);
    }
  }

  function selectedLineRange(value, start, end) {
    var lineStart = value.lastIndexOf('\n', start - 1) + 1;
    var lineEnd = value.indexOf('\n', end);
    if (lineEnd === -1) {
      lineEnd = value.length;
    }
    return [lineStart, lineEnd];
  }

  function applyLinePrefix(textarea, prefixFor) {
    var start = textarea.selectionStart;
    var end = textarea.selectionEnd;
    var value = textarea.value;
    var range = selectedLineRange(value, start, end);
    var lines = value.slice(range[0], range[1]).split('\n');
    var out = [];
    for (var i = 0; i < lines.length; i++) {
      out.push(prefixFor(lines[i], i));
    }
    var replacement = out.join('\n');
    textarea.value = value.slice(0, range[0]) + replacement + value.slice(range[1]);
    textarea.setSelectionRange(range[0], range[0] + replacement.length);
  }

  function headingPrefix(line) {
    if (/^### /.test(line)) { return 'none'; }
    if (/^## /.test(line)) { return 'h3'; }
    return 'h2';
  }

  function applyHeading(textarea) {
    var start = textarea.selectionStart;
    var end = textarea.selectionEnd;
    var value = textarea.value;
    var range = selectedLineRange(value, start, end);
    var lines = value.slice(range[0], range[1]).split('\n');
    var modes = lines.map(headingPrefix);
    var anyOther = modes.some(function (m) { return m !== 'h3'; });
    var target = modes.every(function (m) { return m === 'h3'; }) ? 'none' : (anyOther ? 'h2' : 'none');
    // Single uniform cycle: H2 -> H3 -> plain.
    if (modes[0] === 'none') { target = 'h2'; } else if (modes[0] === 'h2') { target = 'h3'; } else { target = 'none'; }
    var out = lines.map(function (line) {
      var bare = line.replace(/^#{2,3} /, '');
      if (target === 'h2') { return '## ' + bare; }
      if (target === 'h3') { return '### ' + bare; }
      return bare;
    });
    var replacement = out.join('\n');
    textarea.value = value.slice(0, range[0]) + replacement + value.slice(range[1]);
    textarea.setSelectionRange(range[0], range[0] + replacement.length);
  }

  function applyCode(textarea) {
    var start = textarea.selectionStart;
    var end = textarea.selectionEnd;
    var selected = textarea.value.slice(start, end);
    if (selected.indexOf('\n') !== -1) {
      applyWrap(textarea, '```\n', '\n```', '代码');
    } else {
      applyWrap(textarea, '`', '`', '代码');
    }
  }

  function insertAtCursor(textarea, text, selectOffset) {
    var start = textarea.selectionStart;
    var end = textarea.selectionEnd;
    textarea.value = textarea.value.slice(0, start) + text + textarea.value.slice(end);
    var pos = start + (selectOffset === undefined ? text.length : selectOffset);
    textarea.setSelectionRange(pos, pos);
  }

  function applyFormat(textarea, action) {
    switch (action) {
      case 'bold': applyWrap(textarea, '**', '**', '粗体文字'); break;
      case 'italic': applyWrap(textarea, '*', '*', '斜体文字'); break;
      case 'strike': applyWrap(textarea, '~~', '~~', '删除线文字'); break;
      case 'sup': applyWrap(textarea, '^', '^', '上标'); break;
      case 'sub': applyWrap(textarea, '~', '~', '下标'); break;
      case 'code': applyCode(textarea); break;
      case 'heading': applyHeading(textarea); break;
      case 'quote':
        applyLinePrefix(textarea, function (line) {
          return /^> /.test(line) ? line.slice(2) : '> ' + line;
        });
        break;
      case 'ul':
        applyLinePrefix(textarea, function (line) {
          return /^- (?!\[[ xX]\] )/.test(line) ? line.slice(2) : (line === '' ? '- ' : '- ' + line.replace(/^[-*+] /, '')));
        });
        break;
      case 'ol':
        applyLinePrefix(textarea, function (line, i) {
          var bare = line.replace(/^\d+\. /, '');
          return (i + 1) + '. ' + bare;
        });
        break;
      case 'task':
        applyLinePrefix(textarea, function (line) {
          return /^- \[[ xX]\] /.test(line) ? line.replace(/^- \[[ xX]\] /, '') : '- [ ] ' + line.replace(/^[-*+] /, '');
        });
        break;
      case 'hr': insertAtCursor(textarea, (textarea.value.length > 0 && textarea.selectionStart > 0 ? '\n' : '') + '---\n'); break;
      case 'table':
        insertAtCursor(textarea, (textarea.value.length > 0 && textarea.selectionStart > 0 ? '\n' : '') + '| 列 1 | 列 2 | 列 3 |\n| --- | --- | --- |\n| 内容 | 内容 | 内容 |\n');
        break;
      case 'link': {
        var url = window.prompt('请输入链接地址（https://…）', 'https://');
        if (!url) { break; }
        var start = textarea.selectionStart;
        var end = textarea.selectionEnd;
        var text = textarea.value.slice(start, end) || '链接文字';
        var md = '[' + text + '](' + url + ')';
        textarea.value = textarea.value.slice(0, start) + md + textarea.value.slice(end);
        textarea.setSelectionRange(start + md.length, start + md.length);
        break;
      }
      default: break;
    }
    textarea.focus();
    textarea.dispatchEvent(new Event('input', { bubbles: true }));
  }

  // ---------------------------------------------------------------------------
  // Editors (home inline editor + per-card inline edit)
  // ---------------------------------------------------------------------------
  function charCount(value) {
    return Array.from ? Array.from(value).length : value.length;
  }

  function initEditor(root) {
    var form = root.querySelector('.js-editor-form');
    var textarea = root.querySelector('.js-editor-input');
    if (!form || !textarea) {
      return null;
    }
    var draftKey = 'memos_draft:' + (root.getAttribute('data-draft-key') || 'anon');
    var countEl = root.querySelector('.js-editor-count');
    var draftEl = root.querySelector('.js-editor-draft');
    var visibilityInput = root.querySelector('.js-visibility-value');
    var visibilityIcon = root.querySelector('.js-visibility-icon');
    var visibilityLabel = root.querySelector('.js-visibility-label');
    var visibilityBtn = root.querySelector('.js-visibility-toggle');
    var tabs = root.querySelectorAll('.js-editor-tab');
    var previewPane = root.querySelector('[data-pane="preview"]');
    var writePane = root.querySelector('[data-pane="write"]');
    var isCard = root.getAttribute('data-in-card') === '1';
    var draftTimer = null;

    function updateCount() {
      if (countEl) {
        countEl.textContent = charCount(textarea.value) + ' / 10000';
      }
    }
    updateCount();

    function autoGrow() {
      textarea.style.height = 'auto';
      var max = Math.round(window.innerHeight * 0.4);
      textarea.style.height = Math.min(textarea.scrollHeight, max) + 'px';
    }
    autoGrow();

    function saveDraft() {
      if (textarea.value === '') {
        storage.remove(draftKey);
        if (draftEl) { draftEl.textContent = ''; }
        return;
      }
      storage.set(draftKey, JSON.stringify({
        content: textarea.value,
        visibility: visibilityInput ? visibilityInput.value : 'public',
        ts: Date.now()
      }));
      if (draftEl) { draftEl.textContent = '草稿已保存'; }
    }

    // Restore a local draft (per user; per memo for edit-in-card)
    var restored = false;
    var rawDraft = storage.get(draftKey);
    if (rawDraft) {
      try {
        var draft = JSON.parse(rawDraft);
        if (draft && typeof draft.content === 'string' && draft.content !== '' && draft.content !== textarea.value) {
          textarea.value = draft.content;
          if (draft.visibility && visibilityInput && ['public', 'login', 'private'].indexOf(draft.visibility) !== -1) {
            setVisibility(draft.visibility);
          }
          restored = true;
          if (draftEl) { draftEl.textContent = '已恢复本地草稿'; }
          updateCount();
          autoGrow();
        }
      } catch (e) { /* ignore broken draft */ }
    }
    if (restored && !isCard) {
      root.classList.add('has-draft');
    }

    function setVisibility(value) {
      if (!visibilityInput) {
        return;
      }
      visibilityInput.value = value;
      var option = root.querySelector('.js-visibility-option[data-value="' + value + '"]');
      if (!option) {
        return;
      }
      if (visibilityLabel) { visibilityLabel.textContent = option.getAttribute('data-label') || value; }
      if (visibilityIcon) {
        var icon = option.querySelector('.menu-option-icon');
        if (icon) { visibilityIcon.innerHTML = icon.innerHTML; }
        visibilityIcon.setAttribute('data-visibility', value);
      }
      root.querySelectorAll('.js-visibility-option').forEach(function (opt) {
        opt.setAttribute('aria-checked', opt === option ? 'true' : 'false');
      });
      if (visibilityBtn) {
        visibilityBtn.setAttribute('aria-label', '可见性：' + (option.getAttribute('data-label') || value));
      }
      if (visibilityIcon) {
        visibilityIcon.classList.remove('vis-pop');
        void visibilityIcon.offsetWidth;
        visibilityIcon.classList.add('vis-pop');
      }
    }

    if (visibilityInput && visibilityInput.value) {
      setVisibility(visibilityInput.value);
    }

    textarea.addEventListener('input', function () {
      updateCount();
      autoGrow();
      if (draftEl) { draftEl.textContent = '正在输入…'; }
      window.clearTimeout(draftTimer);
      draftTimer = window.setTimeout(saveDraft, 400);
    });

    textarea.addEventListener('keydown', function (event) {
      var mod = event.ctrlKey || event.metaKey;
      if (mod && !event.altKey && (event.key === 'b' || event.key === 'B')) {
        event.preventDefault();
        applyFormat(textarea, 'bold');
      } else if (mod && !event.altKey && (event.key === 'i' || event.key === 'I')) {
        event.preventDefault();
        applyFormat(textarea, 'italic');
      } else if (mod && event.key === 'Enter') {
        event.preventDefault();
        submitForm();
      }
    });

    root.querySelectorAll('.js-md').forEach(function (btn) {
      // Keep focus/selection in the textarea when clicking toolbar buttons
      btn.addEventListener('mousedown', function (event) { event.preventDefault(); });
      btn.addEventListener('click', function () {
        applyFormat(textarea, btn.getAttribute('data-md') || '');
      });
    });

    root.querySelectorAll('.js-visibility-option').forEach(function (opt) {
      opt.addEventListener('click', function () {
        setVisibility(opt.getAttribute('data-value') || 'public');
        var wrap = menuWrapOf(opt);
        closeMenu(wrap);
        if (visibilityBtn) { visibilityBtn.focus(); }
        saveDraft();
      });
    });

    // Write / preview tabs
    function setTab(name) {
      tabs.forEach(function (tab) {
        var active = tab.getAttribute('data-tab') === name;
        tab.classList.toggle('is-active', active);
        tab.setAttribute('aria-selected', active ? 'true' : 'false');
      });
      if (name === 'preview') {
        if (writePane) { writePane.hidden = true; }
        if (previewPane) {
          previewPane.hidden = false;
          previewPane.innerHTML = '<p class="editor-preview-empty">正在生成预览…</p>';
          var csrfInput = form.querySelector('input[name="_csrf"]');
          var body = new URLSearchParams();
          body.set('content', textarea.value);
          body.set('_csrf', csrfInput ? csrfInput.value : '');
          fetch('/preview', {
            method: 'POST',
            credentials: 'same-origin',
            headers: { 'Content-Type': 'application/x-www-form-urlencoded;charset=UTF-8' },
            body: body.toString()
          }).then(function (res) {
            return res.json();
          }).then(function (data) {
            if (textarea.value === '') {
              previewPane.innerHTML = '<p class="editor-preview-empty">还没有内容，先在「写」里输入一些文字吧。</p>';
            } else {
              previewPane.innerHTML = (data && data.html) ? data.html : '';
            }
          }).catch(function () {
            previewPane.innerHTML = '<p class="editor-preview-empty">预览加载失败，请稍后重试。</p>';
          });
        }
      } else {
        if (previewPane) { previewPane.hidden = true; }
        if (writePane) { writePane.hidden = false; }
        textarea.focus();
      }
    }
    tabs.forEach(function (tab) {
      tab.addEventListener('click', function () {
        setTab(tab.getAttribute('data-tab') || 'write');
      });
    });

    // Discard draft (home editor)
    var discardBtn = root.querySelector('.js-editor-discard');
    if (discardBtn) {
      discardBtn.addEventListener('click', function () {
        if (!window.confirm('确定要丢弃当前草稿吗？')) {
          return;
        }
        textarea.value = '';
        setVisibility('public');
        storage.remove(draftKey);
        if (draftEl) { draftEl.textContent = '草稿已丢弃'; }
        updateCount();
        autoGrow();
        closeDetails();
        textarea.focus();
      });
    }

    function submitForm() {
      if (typeof form.requestSubmit === 'function') {
        form.requestSubmit();
      } else {
        form.submit();
      }
    }

    form.addEventListener('submit', function () {
      storage.remove(draftKey);
      var submitBtn = root.querySelector('.js-editor-submit');
      if (submitBtn) {
        submitBtn.disabled = true;
        submitBtn.classList.add('is-loading');
        submitBtn.textContent = isCard ? '保存中…' : '发布中…';
      }
    });

    // Mobile expand / collapse
    var openBtn = root.querySelector('.js-editor-open');
    if (openBtn) {
      openBtn.addEventListener('click', function () {
        root.classList.add('is-expanded');
        openBtn.setAttribute('aria-expanded', 'true');
        autoGrow();
        textarea.focus();
      });
    }
    var closeBtn = root.querySelector('.js-editor-close');
    if (closeBtn) {
      closeBtn.addEventListener('click', function () {
        root.classList.remove('is-expanded');
        if (openBtn) {
          openBtn.setAttribute('aria-expanded', 'false');
          openBtn.focus();
        }
      });
    }

    return {
      root: root,
      textarea: textarea,
      expand: function () {
        root.classList.add('is-expanded');
        if (openBtn) { openBtn.setAttribute('aria-expanded', 'true'); }
        autoGrow();
      }
    };
  }

  var editors = [];
  document.querySelectorAll('.js-editor').forEach(function (root) {
    var ctrl = initEditor(root);
    if (ctrl) {
      editors.push(ctrl);
    }
  });

  // ---------------------------------------------------------------------------
  // In-card inline editing (card <-> editor)
  // ---------------------------------------------------------------------------
  function startCardEdit(card) {
    var editBox = card.querySelector('.memo-edit');
    if (!editBox) {
      return;
    }
    card.classList.add('is-editing');
    editBox.hidden = false;
    var editor = editBox.querySelector('.js-editor');
    if (editor) {
      editor.classList.add('is-expanded');
      var ta = editor.querySelector('.js-editor-input');
      if (ta) {
        ta.focus();
        var len = ta.value.length;
        ta.setSelectionRange(len, len);
      }
    }
  }

  function stopCardEdit(card) {
    var editBox = card.querySelector('.memo-edit');
    if (!editBox) {
      return;
    }
    card.classList.remove('is-editing');
    editBox.hidden = true;
    var editLink = card.querySelector('.js-edit-memo');
    if (editLink) {
      editLink.focus();
    }
  }

  document.addEventListener('click', function (event) {
    var target = event.target;
    if (!(target instanceof Element)) {
      return;
    }
    var editLink = target.closest('.js-edit-memo');
    if (editLink) {
      var card = editLink.closest('.memo-card');
      if (card && card.querySelector('.memo-edit')) {
        event.preventDefault();
        startCardEdit(card);
        return;
      }
    }
    var cancel = target.closest('.js-edit-cancel');
    if (cancel) {
      var editingCard = cancel.closest('.memo-card');
      if (editingCard) {
        event.preventDefault();
        stopCardEdit(editingCard);
      }
    }
  });

  // Pin toggle: brief rotation/pulse feedback (form submits normally)
  document.addEventListener('submit', function (event) {
    var form = event.target;
    if (form instanceof HTMLFormElement && form.classList.contains('js-pin-form')) {
      var btn = form.querySelector('.js-pin-btn');
      if (btn) {
        btn.classList.add('is-toggling');
      }
    }
  });

  // ---------------------------------------------------------------------------
  // "Write a note" shortcuts: focus the home inline editor
  // ---------------------------------------------------------------------------
  function homeEditor() {
    return document.querySelector('.editor-home');
  }

  function gotoEditor() {
    var editor = homeEditor();
    if (!editor) {
      window.location.href = '/#editor';
      return;
    }
    var ctrl = editors.filter(function (e) { return e.root === editor; })[0];
    if (ctrl) {
      ctrl.expand();
    }
    editor.scrollIntoView({ behavior: 'smooth', block: 'start' });
    var ta = editor.querySelector('.js-editor-input');
    if (ta) {
      window.setTimeout(function () { ta.focus(); }, 60);
    }
  }

  document.addEventListener('click', function (event) {
    var target = event.target;
    if (!(target instanceof Element)) {
      return;
    }
    var trigger = target.closest('.js-focus-editor');
    if (!trigger) {
      return;
    }
    if (homeEditor()) {
      event.preventDefault();
      gotoEditor();
    }
  });

  if (window.location.hash === '#editor' && homeEditor()) {
    gotoEditor();
  }

  // ---------------------------------------------------------------------------
  // Back to top + mobile FAB visibility
  // ---------------------------------------------------------------------------
  var backTop = document.querySelector('.js-back-to-top');
  function onScroll() {
    if (backTop) {
      backTop.hidden = window.scrollY < window.innerHeight;
    }
  }
  window.addEventListener('scroll', onScroll, { passive: true });
  onScroll();
  if (backTop) {
    backTop.addEventListener('click', function () {
      var reduce = window.matchMedia && window.matchMedia('(prefers-reduced-motion: reduce)').matches;
      window.scrollTo({ top: 0, behavior: reduce ? 'auto' : 'smooth' });
    });
  }

  // ---------------------------------------------------------------------------
  // Install wizard: probe-confirm checkboxes gate the submit button
  // ---------------------------------------------------------------------------
  var installForm = document.querySelector('.js-install-form');
  if (installForm) {
    var state = installForm.getAttribute('data-probe-state') || 'none';
    var envOk = installForm.getAttribute('data-env-ok') === '1';
    var checks = installForm.querySelectorAll('.js-probe-confirm');
    var installSubmit = document.querySelector('.js-install-submit');
    var syncInstall = function () {
      if (!installSubmit) {
        return;
      }
      var confirmed = true;
      checks.forEach(function (c) { if (!c.checked) { confirmed = false; } });
      var gate = true;
      if (state === 'red') {
        gate = false;
      } else if (state === 'yellow') {
        gate = confirmed;
      }
      installSubmit.disabled = !(envOk && gate);
    };
    checks.forEach(function (c) {
      c.addEventListener('change', function () {
        syncInstall();
        if (state === 'yellow') {
          var box = document.getElementById('install-form');
          if (box) {
            var btn = box.querySelector('.js-install-submit');
            if (btn) { btn.classList.toggle('is-armed', !btn.disabled); }
          }
        }
      });
    });
    syncInstall();
  }
})();
