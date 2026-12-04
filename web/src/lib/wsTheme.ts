/**
 * The panel's dark mode is the `.dark` class on <html> (index.html, the shell's theme button). WorkSuite UI
 * components (the 2-step verification wizard) follow `data-theme` on <html> instead, and without it they follow the
 * system, so keep `data-theme` in step with the class.
 */
export function mirrorDarkClassToDataTheme(root: HTMLElement = document.documentElement) {
  const sync = () => {
    const t = root.classList.contains('dark') ? 'dark' : 'light'
    if (root.dataset.theme !== t) root.dataset.theme = t
  }
  sync()
  const o = new MutationObserver(sync)
  o.observe(root, { attributes: true, attributeFilter: ['class'] })
  return () => o.disconnect()
}
