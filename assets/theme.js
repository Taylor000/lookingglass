(() => {
  const m = matchMedia('(prefers-color-scheme: dark)')
  const set = () => document.documentElement.setAttribute('data-bs-theme', m.matches ? 'dark' : 'light')
  set()
  m.addEventListener('change', set)
})()
