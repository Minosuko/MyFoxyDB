document.addEventListener('DOMContentLoaded', function () {
  const tree = document.querySelector('[data-tree]');
  const treeToggle = document.querySelector('[data-tree-toggle]');
  const backdrop = document.querySelector('[data-tree-backdrop]');

  function setTreeVisible(visible) {
    tree?.classList.toggle('visible', visible);
    backdrop?.classList.toggle('visible', visible);
    treeToggle?.setAttribute('aria-expanded', String(visible));
    document.body.style.overflow = visible ? 'hidden' : '';
  }

  treeToggle?.addEventListener('click', function () {
    setTreeVisible(!tree?.classList.contains('visible'));
  });

  backdrop?.addEventListener('click', function () {
    setTreeVisible(false);
  });

  document.querySelectorAll('.tree-expander').forEach(function (button) {
    button.addEventListener('click', function () {
      const expanded = button.closest('.tree-database')?.classList.toggle('open') ?? false;
      button.setAttribute('aria-expanded', String(expanded));
    });
  });

  document.querySelector('[data-tree-collapse]')?.addEventListener('click', function () {
      document.querySelectorAll('.tree-database').forEach(function (item) {
        item.classList.remove('open');
        item.querySelector('.tree-expander')?.setAttribute('aria-expanded', 'false');
      });
  });

  document.querySelector('[data-tree-filter]')?.addEventListener('input', function (event) {
    const query = event.target.value.toLowerCase().trim();
    document.querySelectorAll('[data-tree-item]').forEach(function (item) {
      item.hidden = query !== '' && !item.dataset.name.toLowerCase().includes(query);
    });
  });

  document.querySelectorAll('form[data-confirm]').forEach(function (form) {
    form.addEventListener('submit', function (event) {
      if (!window.confirm(form.dataset.confirm)) event.preventDefault();
    });
  });

  document.querySelectorAll('.sql-card textarea').forEach(function (textarea) {
    textarea.addEventListener('keydown', function (event) {
      if ((event.ctrlKey || event.metaKey) && event.key === 'Enter') {
        event.preventDefault();
        textarea.form.requestSubmit(textarea.form.querySelector('[value="run_sql"]'));
      }
    });
  });

  document.addEventListener('keydown', function (event) {
    if (event.key === 'Escape' && tree?.classList.contains('visible')) setTreeVisible(false);
  });

  tree?.querySelectorAll('a').forEach(function (link) {
    link.addEventListener('click', function () {
      if (window.innerWidth <= 900) setTreeVisible(false);
    });
  });
});
