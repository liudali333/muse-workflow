'use strict'
// Single-theme Cine Film initializer (enabled by default).
;(() => {
  if (typeof CineFilm === 'undefined') return
  const themeIndex = Number(document.documentElement.dataset.cfDefault ?? 6)

  function mount() {
    document.querySelectorAll('cine-film').forEach(film => {
      if (typeof film.select === 'function' && film.index !== themeIndex) {
        film.select(themeIndex)
      }
      film.speed = Number(film.dataset.speed || 0.4)
      film.paused = false
    })
  }

  if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', mount)
  else mount()
})()
