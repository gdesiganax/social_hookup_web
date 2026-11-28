// Header notification bell: keeps the unread badge and the latest items in
// step with the shared notifications table (reads made in the mobile app show
// up here within 30 seconds, or immediately when the tab regains focus).
(function () {
  var bell = document.querySelector('[data-notification-bell]');
  if (!bell) { return; }
  var badge = bell.querySelector('[data-unread-badge]');
  var icon = bell.querySelector('[data-bell-icon]');
  var list = bell.querySelector('[data-notification-items]');
  var markAll = bell.querySelector('[data-mark-all-read]');
  var csrfMeta = document.querySelector('meta[name="csrf-token"]');
  var csrf = csrfMeta ? csrfMeta.content : '';
  var summary = document.querySelector('[data-unread-summary]');
  var baseTitle = document.title.replace(/^\(\d+\+?\) /, '');

  function setCount(count) {
    badge.textContent = count > 99 ? '99+' : String(count);
    badge.classList.toggle('d-none', count <= 0);
    markAll.classList.toggle('d-none', count <= 0);
    icon.className = count > 0 ? 'bi bi-bell-fill' : 'bi bi-bell';
    document.title = count > 0 ? '(' + (count > 99 ? '99+' : count) + ') ' + baseTitle : baseTitle;
    if (summary) { summary.textContent = count > 0 ? count + ' unread' : 'You are all caught up'; }
  }

  function escapeHtml(text) {
    var div = document.createElement('div');
    div.textContent = text == null ? '' : String(text);
    return div.innerHTML;
  }

  function render(items) {
    if (!items.length) {
      list.innerHTML = '<div class="text-center text-muted small py-4">No notifications yet.</div>';
      return;
    }
    list.innerHTML = items.map(function (item) {
      return '<a class="dropdown-item notification-menu-item' + (item.is_read ? '' : ' is-unread') + '" href="' + escapeHtml(item.url) + '">'
        + '<span class="notification-icon small"><i class="bi ' + escapeHtml(item.icon) + '"></i></span>'
        + '<span class="notification-text"><strong>' + escapeHtml(item.title) + '</strong>'
        + '<span class="d-block text-truncate">' + escapeHtml(item.body) + '</span>'
        + '<small class="text-muted">' + escapeHtml(item.time_ago) + ' ago</small></span></a>';
    }).join('');
  }

  function refresh() {
    fetch(bell.getAttribute('data-summary-url'), { credentials: 'same-origin', headers: { 'Accept': 'application/json' } })
      .then(function (r) { return r.ok ? r.json() : null; })
      .then(function (data) {
        if (!data || !data.ok) { return; }
        setCount(data.unread_count);
        render(data.items || []);
      })
      .catch(function () { /* offline: keep the last state */ });
  }

  function markRead(id) {
    var body = new URLSearchParams();
    body.append('_csrf', csrf);
    if (id) { body.append('id', id); }
    return fetch(bell.getAttribute('data-read-url'), {
      method: 'POST',
      credentials: 'same-origin',
      headers: { 'X-Requested-With': 'XMLHttpRequest', 'Content-Type': 'application/x-www-form-urlencoded' },
      body: body.toString()
    }).then(function (r) { return r.ok ? r.json() : null; });
  }

  markAll.addEventListener('click', function () {
    markRead(null).then(function (data) {
      if (data) { setCount(data.unread_count); refresh(); }
      document.querySelectorAll('.notification-row.is-unread').forEach(function (row) {
        row.classList.remove('is-unread');
        var form = row.querySelector('[data-mark-read-form]');
        if (form) { form.remove(); }
      });
    });
  });

  // Notification centre page: mark single items read without a reload.
  document.querySelectorAll('[data-mark-read-form]').forEach(function (form) {
    form.addEventListener('submit', function (event) {
      event.preventDefault();
      markRead(form.querySelector('input[name="id"]').value).then(function (data) {
        if (!data) { form.submit(); return; }
        var row = form.closest('.notification-row');
        if (row) { row.classList.remove('is-unread'); }
        form.remove();
        setCount(data.unread_count);
        refresh();
      });
    });
  });

  setCount(badge.classList.contains('d-none') ? 0 : (parseInt(badge.textContent, 10) || 0));
  setInterval(function () { if (!document.hidden) { refresh(); } }, 30000);
  document.addEventListener('visibilitychange', function () { if (!document.hidden) { refresh(); } });
  bell.addEventListener('show.bs.dropdown', refresh);
})();
