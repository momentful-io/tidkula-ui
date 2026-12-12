/* SPDX-License-Identifier: AGPL-3.0-only */
(() => {
  document.documentElement.classList.add('has-js');
  let preference = 'system';
  try {
    const saved = localStorage.getItem('tidkula-theme');
    if (['light', 'dark', 'system'].includes(saved)) preference = saved;
  } catch {}
  document.documentElement.dataset.theme = preference;
})();
