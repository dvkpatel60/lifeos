const root = document.querySelector('[data-lifeos-vue-view="workspace"]');
try {
  const [{ mountSpa }] = await Promise.all([
    import('/assets/vue-spa/entry.js?v=checked-1'),
    window.appStorageReady,
  ]);
  await mountSpa();
} catch (error) {
  console.error('Workspace startup failed', error);
  const alert = document.createElement('p');
  alert.role = 'alert';
  alert.textContent = 'Unable to load LifeOS. Please reload the page.';
  root.replaceChildren(alert);
}
