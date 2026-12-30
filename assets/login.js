'use strict'
const form = $('#login')
form.addEventListener('submit', async (e) => {
  e.preventDefault()
  const btn = form.querySelector('button')
  const msg = $('#msg')
  btn.disabled = true
  msg.classList.add('d-none')
  try {
    await api(form.dataset.url, Object.fromEntries(new FormData(form)))
    location.replace(form.dataset.next)
  } catch (err) {
    msg.textContent = err.message + (err.retry ? `（${fmtWait(err.retry)}后）` : '')
    msg.classList.remove('d-none')
    btn.disabled = false
  }
})
