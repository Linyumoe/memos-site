(function () {
  'use strict';

  // Sync browser timezone once so server-rendered date groups follow the visitor's timezone.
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
        var original = button.textContent;
        button.textContent = '已复制';
        button.classList.add('is-copied');
        window.setTimeout(function () {
          button.textContent = original;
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

  document.addEventListener('submit', function (event) {
    var form = event.target;
    if (form instanceof HTMLFormElement && form.getAttribute('data-confirm')) {
      if (!window.confirm(form.getAttribute('data-confirm'))) {
        event.preventDefault();
      }
    }
  });
})();
