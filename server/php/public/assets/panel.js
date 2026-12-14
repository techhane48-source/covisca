(() => {
  const finder = document.querySelector('#panel-finder');
  const search = document.querySelector('#panel-finder-input');
  const empty = document.querySelector('#panel-finder-empty');
  const groups = [...finder.querySelectorAll('[data-finder-group]')];

  function filterPages() {
    const query = search.value.trim().toLocaleLowerCase('tr-TR');
    let found = false;
    for (const group of groups) {
      const pages = [...group.querySelectorAll('a')];
      const groupName = group.querySelector('h3').textContent.toLocaleLowerCase('tr-TR');
      for (const page of pages) {
        const searchableText = groupName + ' ' + page.textContent.toLocaleLowerCase('tr-TR');
        page.hidden = !searchableText.includes(query);
      }
      group.hidden = pages.every(page => page.hidden);
      found ||= !group.hidden;
    }
    empty.hidden = found;
  }

  function openFinder() {
    if (finder.open) return;
    closeNavigation();
    account.open = false;
    search.value = '';
    filterPages();
    finder.showModal();
    search.focus();
  }

  search.addEventListener('input', filterPages);
  finder.addEventListener('keydown', event => {
    if (event.key === 'Escape') {
      event.preventDefault();
      finder.close();
    }
  });
  document.querySelector('[data-panel-search]').addEventListener('click', openFinder);
  document.addEventListener('keydown', event => {
    if ((event.ctrlKey || event.metaKey) && event.key.toLowerCase() === 'k') {
      event.preventDefault();
      openFinder();
    }
  });

  const header = document.querySelector('.workspace-header');
  const navToggle = header.querySelector('.workspace-nav-toggle');
  const navigation = header.querySelector('.workspace-modules');
  const account = header.querySelector('.workspace-account');
  header.setAttribute('data-navigation-ready', '');

  function closeNavigation() {
    navToggle.setAttribute('aria-expanded', 'false');
    for (const disclosure of navigation.querySelectorAll('details[open]')) {
      disclosure.open = false;
    }
  }

  navToggle.addEventListener('click', () => {
    if (navToggle.getAttribute('aria-expanded') === 'true') {
      closeNavigation();
      return;
    }
    account.open = false;
    navToggle.setAttribute('aria-expanded', 'true');
    const currentModule = navigation.querySelector('[data-current-module]');
    if (currentModule) currentModule.open = true;
  });

  document.addEventListener('click', event => {
    if (!navigation.contains(event.target) && !navToggle.contains(event.target)) closeNavigation();
    if (!account.contains(event.target)) account.open = false;
  });

  navigation.addEventListener('keydown', event => {
    if (event.key !== 'Escape') return;
    const openModule = navigation.querySelector('details[open]');
    if (openModule) {
      openModule.open = false;
      openModule.querySelector('summary').focus();
    } else if (navToggle.getAttribute('aria-expanded') === 'true') {
      closeNavigation();
      navToggle.focus();
    }
  });

  navToggle.addEventListener('keydown', event => {
    if (event.key === 'Escape') closeNavigation();
  });

  const uploadButton = document.querySelector('[data-workspace-upload]');
  const uploadDialog = document.querySelector('#workspace-upload');
  if (uploadButton && uploadDialog) {
    uploadButton.addEventListener('click', () => uploadDialog.showModal());
  }

  const uploadPicker = document.querySelector('[data-workspace-file]');
  const fileSelection = document.querySelector('#workspace-file-selection');
  if (uploadPicker && fileSelection) {
    uploadPicker.addEventListener('change', () => {
      const name = uploadPicker.files[0]?.name || '';
      fileSelection.textContent = name;
      fileSelection.hidden = name === '';
    });
  }
})();
