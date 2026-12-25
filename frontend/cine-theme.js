'use strict'
// Daly-ui / Cine Film theme & reduced-motion controller.
;(() => {
  const defaultIdx = Number(document.documentElement.dataset.cfDefault ?? 6)
  const reduceMQ = matchMedia('(prefers-reduced-motion: reduce)')
  const hexToRgb = hex => {
    const v = String(hex || '').replace('#', '')
    if (v.length !== 6) return '234,243,245'
    return `${parseInt(v.slice(0, 2), 16)},${parseInt(v.slice(2, 4), 16)},${parseInt(v.slice(4, 6), 16)}`
  }
  const readSavedTheme = () => {
    try {
      const raw = localStorage.getItem('muse.theme')
      if (raw !== null && raw !== '') {
        const n = Number(raw)
        if (Number.isInteger(n) && n >= 0 && n <= 9) return n
      }
    } catch {}
    return defaultIdx
  }
  const readStillMode = () => {
    try {
      const raw = localStorage.getItem('muse.stillMode')
      if (raw === '1') return true
      if (raw === '0') return false
    } catch {}
    return reduceMQ.matches
  }

  let currentTheme = readSavedTheme()
  let stillMode = readStillMode()

  function applyTokens(idx) {
    if (typeof CineFilm === 'undefined' || !CineFilm.data?.[idx]) return
    const colors = CineFilm.data[idx].colors
    const root = document.documentElement.style
    colors.forEach((c, i) => {
      root.setProperty(`--cf-${i}`, c)
      root.setProperty(`--cf-${i}-rgb`, hexToRgb(c))
    })
    root.setProperty('--cf-gradient', `linear-gradient(110deg,${colors[0]},${colors[1]} 38%,${colors[2]} 76%,${colors[3]})`)
    const metaTheme = document.querySelector('meta[name="theme-color"]')
    if (metaTheme) metaTheme.setAttribute('content', colors[3])
  }

  function applyState() {
    document.documentElement.classList.toggle('cf-still', stillMode)
    applyTokens(currentTheme)
    if (typeof CineFilm === 'undefined') return
    document.querySelectorAll('cine-film').forEach(film => {
      if (typeof film.select === 'function' && film.index !== currentTheme) {
        film.select(currentTheme)
      }
      film.speed = Number(film.dataset.speed || 0.35)
      film.paused = stillMode
    })
  }

  window.museTheme = {
    getTheme: () => currentTheme,
    setTheme(idx) {
      if (!Number.isInteger(idx) || idx < 0 || idx > 9) return
      currentTheme = idx
      try { localStorage.setItem('muse.theme', String(idx)) } catch {}
      applyState()
    },
    isStill: () => stillMode,
    toggleStill(next = !stillMode) {
      stillMode = !!next
      try { localStorage.setItem('muse.stillMode', stillMode ? '1' : '0') } catch {}
      applyState()
      return stillMode
    },
    palettes: () => (typeof CineFilm !== 'undefined' ? CineFilm.data : []),
  }

  reduceMQ.addEventListener?.('change', e => {
    try { if (localStorage.getItem('muse.stillMode') !== null) return } catch {}
    stillMode = e.matches
    applyState()
  })

  if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', applyState)
  else applyState()
})()
