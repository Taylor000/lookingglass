'use strict'
const LAST = 'lg-node'
const ISP = { telecom: '电信', unicom: '联通', mobile: '移动' }
const state = { nodes: [], cur: null, sorted: false, running: null }

const nodeUrl = (n, path) => `https://${n.domain}${path}`
const nodeFetch = (n, path, opt = {}) => fetch(nodeUrl(n, path), { cache: 'no-store', credentials: 'omit', referrerPolicy: 'no-referrer', ...opt })
const getTicket = async (action, id, extra = {}) => (await api('/api/tickets', { action, nodes: [id], ...extra })).tickets[id]

const timers = new Map()
function show(box, err) {
  clearInterval(timers.get(box))
  if (!err) return box.classList.add('d-none')
  if (err.status === 401) return location.replace('/login')
  const text = err instanceof ApiError ? err.message : '无法连接节点，请检查网络后重试'
  let left = err.retry || 0
  const draw = () => { box.textContent = text + (left > 0 ? `（${fmtWait(left)}后可重试）` : '') }
  draw()
  box.classList.remove('d-none')
  if (left) timers.set(box, setInterval(() => { left--; draw(); if (left <= 0) clearInterval(timers.get(box)) }, 1000))
}

// ---------- 节点列表 ----------
async function ping(n, ticket, signal) {
  const t = performance.now()
  const r = await nodeFetch(n, '/api/latency', { headers: { 'X-LG-Ticket': ticket }, signal })
  if (!r.ok) throw await toError(r)
  return performance.now() - t
}

async function probe(n, ticket) {
  const signal = AbortSignal.timeout(3000)
  try {
    const r = await nodeFetch(n, '/api/info', { headers: { 'X-LG-Ticket': ticket }, signal })
    if (!r.ok) throw await toError(r)
    n.info = await r.json()
    await ping(n, ticket, signal)
    const s = []
    for (let i = 0; i < 3; i++) s.push(await ping(n, ticket, signal))
    n.ms = median(s)
    n.status = '正常'
  } catch (e) {
    n.ms = null
    n.status = e instanceof ApiError ? '拒绝' : '无法连接'
  }
  render()
}

function render() {
  const list = state.sorted ? [...state.nodes].sort((a, b) => (a.ms ?? 1e9) - (b.ms ?? 1e9)) : state.nodes
  $('#list').replaceChildren(...list.map((n) => el('tr', { class: n === state.cur ? 'table-active' : '', onclick: () => pick(n) },
    el('td', {}, n.alias), el('td', {}, n.region), el('td', {}, n.line || '-'),
    el('td', {}, n.ms == null ? '-' : `${n.ms.toFixed(0)} ms`), el('td', {}, n.status || '探测中'))))
  if (state.cur) drawCur()
}

function drawCur() {
  const n = state.cur
  $('#node').value = n.id
  $('#ip').textContent = n.info?.ip || '-'
  if (!n.detail) $('#latency').textContent = n.ms == null ? '-' : `${n.ms.toFixed(0)} ms`
  else $('#latency').textContent = n.detail
  const i = n.info
  const mib = (b) => `${(b / 1048576).toFixed(0)} MiB`
  $('#quota').textContent = !i ? '' : !i.speed_on ? '本节点已关闭测速' : !i.speed ? '本节点测速额度已用完，仍可使用诊断'
    : `今日剩余 ${mib(i.day_left)}，本周期剩余 ${mib(i.period_left)}` + (i.warn ? '（额度已用八成）' : '')
  const idle = !state.running
  $('#latency-btn').disabled = !idle
  $('#speed').disabled = !(state.running === 'speed' || (idle && (!i || i.speed)))
  for (const b of document.querySelectorAll('[data-check]')) b.disabled = !idle
  $('#node').disabled = !idle
}

function pick(n) {
  if (state.running || n === state.cur) return
  state.cur = n
  localStorage.setItem(LAST, n.id)
  $('#down').textContent = $('#up').textContent = '-'
  $('#down-info').textContent = $('#up-info').textContent = 'Mbps'
  $('#out').replaceChildren()
  show($('#speed-msg'))
  show($('#check-msg'))
  render()
}

async function load() {
  try {
    state.nodes = (await api('/api/nodes')).nodes
  } catch (e) {
    return show($('#speed-msg'), e)
  }
  if (!state.nodes.length) {
    $('#node').replaceChildren(el('option', {}, '暂无可用节点'))
    return
  }
  $('#node').replaceChildren(...state.nodes.map((n) => el('option', { value: n.id }, n.alias)))
  $('#list-wrap').classList.remove('d-none')
  state.cur = state.nodes.find((n) => n.id === localStorage.getItem(LAST)) || state.nodes[0]
  render()
  // 分批签票，全局最多 4 个并发探测
  for (let i = 0; i < state.nodes.length; i += 10) {
    const batch = state.nodes.slice(i, i + 10)
    try {
      const { tickets } = await api('/api/tickets', { action: 'probe', nodes: batch.map((n) => n.id) })
      const queue = [...batch]
      await Promise.all(Array.from({ length: 4 }, async () => { for (let n; (n = queue.shift());) await probe(n, tickets[n.id]) }))
    } catch (e) {
      batch.forEach((n) => { n.status = '未探测' })
      render()
      return show($('#speed-msg'), e)
    }
  }
}

async function run(kind, box, fn) {
  if (state.running) return
  state.running = kind
  show(box)
  drawCur()
  try {
    await fn(state.cur)
  } catch (e) {
    if (e.name !== 'AbortError') show(box, e)
  } finally {
    state.running = null
    drawCur()
  }
}

// ---------- 延迟 ----------
const measure = () => run('latency', $('#check-msg'), async (n) => {
  $('#latency').textContent = '测量中'
  const ticket = await getTicket('probe', n.id)
  await ping(n, ticket)
  const s = []
  for (let i = 0; i < 10; i++) {
    await sleep(250)
    s.push(await ping(n, ticket))
  }
  const jitter = s.slice(1).reduce((a, x, i) => a + Math.abs(x - s[i]), 0) / (s.length - 1)
  n.ms = median(s)
  n.detail = `${n.ms.toFixed(0)} ms，抖动 ${jitter.toFixed(1)} ms`
})

// ---------- 测速 ----------
let abort = null
const mbps = (bytes, ms) => ms > 0 ? bytes * 8 / (ms / 1000) / 1e6 : 0
function result(id, bytes, ms, done) {
  $(id).textContent = mbps(bytes, ms).toFixed(1)
  $(id + '-info').textContent = `Mbps，${(bytes / 1048576).toFixed(1)} MiB，${(ms / 1000).toFixed(1)} 秒` + (done && ms < 2000 ? '（短样本）' : '')
}

function upload(n, token, size, secs, signal) {
  // XHR 才有上传进度
  return new Promise((resolve) => {
    const block = new Uint8Array(65536)
    const parts = []
    for (let i = 0; i < size; i += block.length) { crypto.getRandomValues(block); parts.push(block.slice(0, Math.min(block.length, size - i))) }
    const x = new XMLHttpRequest()
    x.open('POST', nodeUrl(n, '/api/up'))
    x.setRequestHeader('X-Test-Token', token)
    x.setRequestHeader('Content-Type', 'application/octet-stream')
    x.timeout = (secs + 5) * 1000
    const t = performance.now()
    x.upload.onprogress = (e) => result('#up', e.loaded, performance.now() - t)
    x.onloadend = () => {
      let d = null
      try { d = x.status === 200 ? JSON.parse(x.responseText) : null } catch { /* 改用 stop 取结果 */ }
      resolve(d)
    }
    signal.addEventListener('abort', () => x.abort())
    x.send(new Blob(parts))
  })
}

const speed = () => run('speed', $('#speed-msg'), async (n) => {
  const btn = $('#speed')
  const ac = abort = new AbortController()
  btn.textContent = '停止'
  $('#down').textContent = $('#up').textContent = '-'
  $('#down-info').textContent = $('#up-info').textContent = 'Mbps'
  let token = null
  const stop = async () => {
    const r = await nodeFetch(n, '/api/stop', { method: 'POST', headers: { 'X-Test-Token': token } })
    return r.ok ? r.json() : {}
  }
  try {
    const ticket = await getTicket('speed', n.id)
    let r = await nodeFetch(n, '/api/session', { method: 'POST', headers: { 'X-LG-Ticket': ticket }, signal: ac.signal })
    if (!r.ok) throw await toError(r)
    const s = await r.json()
    token = s.token
    r = await nodeFetch(n, '/api/down', { headers: { 'X-Test-Token': token }, signal: ac.signal })
    if (!r.ok) throw await toError(r)
    const t0 = performance.now()
    let bytes = 0, last = 0, ms = 0
    for (const rd = r.body.getReader(); ;) {
      const { done, value } = await rd.read()
      ms = performance.now() - t0
      if (done) break
      bytes += value.length
      if (ms - last > 200) { last = ms; result('#down', bytes, ms) }
    }
    result('#down', bytes, ms, true)
    const up = await upload(n, token, s.limits.up_bytes, s.limits.up_secs, ac.signal)
    if (ac.signal.aborted) throw new DOMException('', 'AbortError')
    // 慢速线路上服务端到时截断，连接可能被重置，从 stop 取实际结果
    const f = up || await stop().then((d) => ({ bytes: d.up_bytes, ms: d.up_ms }))
    if (!f.bytes) throw new ApiError(0, '上传未完成，没有有效结果', 0)
    result('#up', f.bytes, f.ms, true)
  } finally {
    if (token) await stop().catch(() => {})
    btn.textContent = '开始测速'
    abort = null
    getTicket('probe', n.id).then((t) => nodeFetch(n, '/api/info', { headers: { 'X-LG-Ticket': t } })).then((r) => r.ok ? r.json() : null)
      .then((d) => { if (d) { n.info = d; drawCur() } }).catch(() => {})
  }
})

// ---------- 诊断 ----------
function table(heads) {
  const body = el('tbody')
  return [el('div', { class: 'table-responsive' }, el('table', { class: 'table table-sm mb-0' }, el('thead', {}, el('tr', {}, ...heads.map((h) => el('th', {}, h)))), body)), body]
}

const check = (chk) => run('check', $('#check-msg'), async (n) => {
  const out = $('#out')
  if (chk !== 'mtr') out.replaceChildren()
  const wait = el('div', { class: 'text-muted small mt-2' }, '正在运行')
  out.append(wait)
  const [type, isp] = chk.split(':')
  const ac = abort = new AbortController()
  let body = null, note = null
  // 末尾连续无响应的跳折叠成一句说明
  const trim = () => {
    let k = 0
    while (body?.lastChild?.children[1]?.textContent === '*') { body.lastChild.remove(); k++ }
    if (k && !note.textContent) note.textContent = `之后 ${k} 跳未响应，目标可能禁 Ping`
  }
  const section = (title, sub, heads) => {
    const [wrap, b] = table(heads)
    body = b
    note = el('div', { class: 'small text-muted' })
    wait.before(el('div', { class: 'mb-3' }, el('div', { class: 'fw-bold' }, title), el('div', { class: 'small text-muted mb-1' }, sub), wrap, note))
  }
  try {
    const ticket = await getTicket('check', n.id, { check: chk })
    const r = await nodeFetch(n, '/api/check', {
      method: 'POST', signal: ac.signal, headers: { 'Content-Type': 'application/json', 'X-LG-Ticket': ticket },
      body: JSON.stringify(isp ? { type, isp } : { type })
    })
    if (!r.ok) throw await toError(r)
    const on = {
      start: (d) => {
        trim()
        const sub = `目标 ${d.target}，${fmtTime(d.time)}` + (d.cached ? '（10 分钟内的缓存结果）' : '')
        if (d.type === 'loss') section('丢包', sub, ['序号', '往返'])
        else if (d.type === 'mtr') section('路由详情 MTR', sub + '，约需 10 秒', ['跳', 'IP', '网络', '丢包', '平均', '最低', '最高'])
        else section(d.isp ? `回程 ${ISP[d.isp]}（${d.name}）` : '我的线路', sub, ['跳', 'IP', '网络', '延迟'])
      },
      unset: (d) => wait.before(el('div', { class: 'mb-3' }, el('div', { class: 'fw-bold' }, `回程 ${ISP[d.isp]}`), el('div', { class: 'text-muted' }, '未配置'))),
      ping: (d) => body.append(el('tr', {}, el('td', {}, String(d.n)), el('td', {}, `${d.ms} ms`))),
      loss: (d) => { note.textContent = `发送 ${d.sent}，收到 ${d.recv}，丢包 ${d.loss}%` + (d.recv === 0 ? '。未收到响应，可能禁 Ping' : '') },
      hop: (d) => body.append(el('tr', {}, el('td', {}, String(d.n)), el('td', {}, d.ip || '*'), el('td', {}, d.ip ? d.net || '未知' : '-'), el('td', {}, d.ms == null ? '-' : `${d.ms} ms`))),
      mtr: (d) => {
        body.append(el('tr', {}, ...[d.n, d.ip || '*', d.ip ? d.net || '未知' : '-', `${d.loss}%`, `${d.avg} ms`, `${d.best} ms`, `${d.worst} ms`].map((x) => el('td', {}, String(x)))))
        note.textContent = '中间跳丢包可能只是路由器限制响应，不能单独证明终点丢包'
      },
      note: (d) => { note.textContent = d.text },
      end: () => {
        trim()
        ended = true
        if (chk === 'route') wait.before(el('button', { class: 'btn btn-sm btn-outline-secondary', onclick: (e) => { e.target.remove(); check('mtr') } }, '路由详情 (MTR)'))
      }
    }
    let ended = false
    let buf = ''
    const dec = new TextDecoder()
    for (const rd = r.body.getReader(); ;) {
      const { done, value } = await rd.read()
      if (done) break
      buf += dec.decode(value, { stream: true })
      const lines = buf.split('\n')
      buf = lines.pop()
      for (const l of lines) if (l) { const d = JSON.parse(l); on[d.t]?.(d) }
    }
    if (!ended) throw new ApiError(0, '诊断中断，结果不完整', 0)
  } finally {
    wait.remove()
    abort = null
  }
})

$('#node').addEventListener('change', (e) => pick(state.nodes.find((n) => n.id === e.target.value)))
$('#sort').addEventListener('click', () => { state.sorted = !state.sorted; render() })
$('#latency-btn').addEventListener('click', measure)
$('#speed').addEventListener('click', () => state.running === 'speed' ? abort?.abort() : speed())
$('#checks').addEventListener('click', (e) => { if (e.target.dataset.check) check(e.target.dataset.check) })
$('#logout').addEventListener('click', () => api('/logout', {}).finally(() => location.replace('/login')))
addEventListener('pagehide', () => abort?.abort())
load()
