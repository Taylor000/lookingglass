'use strict'
const LAST = 'lg-node'
const state = { nodes: [], cur: null, sorted: false, running: null }

const nodeUrl = (n, path) => `https://${n.domain}${path}`
const nodeFetch = (n, path, opt = {}) => fetch(nodeUrl(n, path), { cache: 'no-store', credentials: 'omit', referrerPolicy: 'no-referrer', ...opt })
const getTicket = async (action, id, extra = {}) => (await api('/api/tickets', { action, nodes: [id], ...extra })).tickets[id]

const timers = new Map()
function show(box, err) {
  clearInterval(timers.get(box))
  if (!err) return box.classList.add('d-none')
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

// 每次请求单独计时：高延迟线路握手加预检就要数个往返，偶发丢包重传不应判为无法连接
const PROBE_TIMEOUT = 5000
async function retryOnce(fn) {
  try {
    return await fn()
  } catch (e) {
    if (e instanceof ApiError) throw e
    return fn()
  }
}

async function probe(n, ticket) {
  const limit = () => AbortSignal.timeout(PROBE_TIMEOUT)
  try {
    n.info = await retryOnce(async () => {
      const r = await nodeFetch(n, '/api/info', { headers: { 'X-LG-Ticket': ticket }, signal: limit() })
      if (!r.ok) throw await toError(r)
      return r.json()
    })
    await retryOnce(() => ping(n, ticket, limit())) // 预热，不计入结果
    const s = []
    for (let i = 0; i < 3; i++) {
      try {
        s.push(await ping(n, ticket, limit()))
      } catch (e) {
        if (e instanceof ApiError || (i === 2 && !s.length)) throw e
      }
    }
    n.ms = median(s)
    n.status = '正常'
  } catch (e) {
    n.ms = null
    n.status = e instanceof ApiError ? '拒绝' : '无法连接'
  }
  render()
}

const STATUS = { 正常: 'success', 拒绝: 'warning', 无法连接: 'danger' }
function render() {
  const list = state.sorted ? [...state.nodes].sort((a, b) => (a.ms ?? 1e9) - (b.ms ?? 1e9)) : state.nodes
  $('#list').replaceChildren(...list.map((n) => el('tr', { class: n === state.cur ? 'table-active' : '', onclick: () => pick(n) },
    el('td', { class: 'node-name' }, `${n.region} ${n.alias}`), el('td', { class: 'd-none d-sm-table-cell' }, n.line || '-'),
    el('td', { class: 'num' }, n.ms == null ? '-' : `${n.ms.toFixed(0)} ms`),
    el('td', { class: 'num' }, el('span', { class: `badge text-bg-${STATUS[n.status] || 'secondary'}` }, n.status || '探测中')))))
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
  $('#quota').textContent = !i ? '' : !i.speed_on ? '本节点已关闭测速' : !i.speed ? '本节点测速额度已用完'
    : `今日剩余 ${mib(i.day_left)}，本周期剩余 ${mib(i.period_left)}` + (i.warn ? '（额度已用八成）' : '')
  const idle = !state.running
  $('#latency-btn').disabled = !idle
  $('#speed').disabled = !(state.running === 'speed' || (idle && (!i || i.speed)))
  $('#node').disabled = !idle
}

function pick(n) {
  if (state.running || n === state.cur) return
  state.cur = n
  localStorage.setItem(LAST, n.id)
  $('#down').textContent = $('#up').textContent = '-'
  $('#down-info').textContent = $('#up-info').textContent = 'Mbps'
  show($('#speed-msg'))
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
const measure = () => run('latency', $('#speed-msg'), async (n) => {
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

// 把结果交给主站留档，失败不影响用户
function report(ticket, rec) {
  let jti
  try { jti = JSON.parse(atob(ticket.split('.')[1].replace(/-/g, '+').replace(/_/g, '/'))).jti } catch { return }
  api('/api/results', { jti, ...rec }).catch(() => {})
}

const speed = () => run('speed', $('#speed-msg'), async (n) => {
  const btn = $('#speed')
  const ac = abort = new AbortController()
  btn.textContent = '停止'
  $('#down').textContent = $('#up').textContent = '-'
  $('#down-info').textContent = $('#up-info').textContent = 'Mbps'
  let token = null, ticket = null
  const rec = { status: 'failed' }
  if (n.ms != null) rec.ping = Math.round(n.ms)
  const stop = async () => {
    const r = await nodeFetch(n, '/api/stop', { method: 'POST', headers: { 'X-Test-Token': token } })
    return r.ok ? r.json() : {}
  }
  try {
    ticket = await getTicket('speed', n.id)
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
    rec.down_bytes = bytes
    rec.down_ms = Math.round(ms)
    const up = await upload(n, token, s.limits.up_bytes, s.limits.up_secs, ac.signal)
    if (ac.signal.aborted) throw new DOMException('', 'AbortError')
    // 慢速线路上服务端到时截断，连接可能被重置，从 stop 取实际结果
    const f = up || await stop().then((d) => ({ bytes: d.up_bytes, ms: d.up_ms }))
    if (!f.bytes) throw new ApiError(0, '上传未完成，没有有效结果', 0)
    result('#up', f.bytes, f.ms, true)
    rec.up_bytes = f.bytes
    rec.up_ms = Math.round(f.ms)
    rec.status = 'ok'
  } catch (e) {
    if (e.name === 'AbortError') rec.status = 'stopped'
    else rec.error = (e instanceof ApiError ? e.message : '连接节点失败').slice(0, 200)
    throw e
  } finally {
    if (ticket) report(ticket, rec)
    if (token) await stop().catch(() => {})
    btn.textContent = '开始测速'
    abort = null
    getTicket('probe', n.id).then((t) => nodeFetch(n, '/api/info', { headers: { 'X-LG-Ticket': t } })).then((r) => r.ok ? r.json() : null)
      .then((d) => { if (d) { n.info = d; drawCur() } }).catch(() => {})
  }
})

$('#node').addEventListener('change', (e) => pick(state.nodes.find((n) => n.id === e.target.value)))
$('#sort').addEventListener('click', () => { state.sorted = !state.sorted; $('#sort').textContent = state.sorted ? '恢复默认排序' : '按延迟排序'; render() })
$('#latency-btn').addEventListener('click', measure)
$('#speed').addEventListener('click', () => state.running === 'speed' ? abort?.abort() : speed())
addEventListener('pagehide', () => abort?.abort())
load()
