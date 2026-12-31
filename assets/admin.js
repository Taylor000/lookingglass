'use strict'
let S = null
let cand = []
let picked = new Set()
let saved = new Set()
const open = new Set() // 展开编辑的节点
const drafts = new Map() // 节点 ID -> 尚未保存的输入

let sayTimer
function say(text, ok = true) {
  const m = $('#msg')
  clearTimeout(sayTimer)
  m.className = `alert toast-msg ${ok ? 'alert-success' : 'alert-danger'}`
  m.textContent = text
  sayTimer = setTimeout(() => m.classList.add('d-none'), ok ? 4000 : 12000)
}

// 执行一次管理操作并刷新状态
async function act(btn, fn) {
  btn.disabled = true
  try {
    const t = await fn()
    if (t) say(t)
    await refresh()
  } catch (e) {
    if (e.status === 401) return location.replace('/kidding')
    say(e instanceof ApiError ? e.message + (e.retry ? `（${fmtWait(e.retry)}后）` : '') : '操作失败：' + e.message, false)
  } finally {
    btn.disabled = false
  }
}
const post = (op, d = {}) => api('/kidding/api/' + op, d)
const btn = (text, fn, cls = 'btn-outline-secondary') => el('button', { class: `btn btn-sm ${cls}`, onclick: (e) => act(e.target, fn) }, text)

function input(label, value, width) {
  const i = el('input', { class: 'form-control form-control-sm', value })
  return [i, el('label', { class: `${width} small text-muted` }, label, i)]
}

async function browserTest(n) {
  const { ticket } = await post('probe', { id: n.id })
  const opt = { headers: { 'X-LG-Ticket': ticket }, credentials: 'omit', cache: 'no-store', signal: AbortSignal.timeout(5000) }
  let ms
  try {
    const r = await fetch(`https://${n.domain}/api/info`, opt)
    if (!r.ok) throw await toError(r)
    const t = performance.now()
    const l = await fetch(`https://${n.domain}/api/latency`, opt)
    if (!l.ok) throw await toError(l)
    ms = performance.now() - t
  } catch (e) {
    throw e instanceof ApiError ? e : new ApiError(0, '浏览器无法直连该节点（若刚改过域名请先刷新本页）', 0)
  }
  await post('browser-ok', { id: n.id })
  return `浏览器直连正常，${ms.toFixed(0)} ms`
}

// 身份校验 -> 浏览器直连 -> 启用
async function verifyAndEnable(n) {
  const h = await post('health', { id: n.id })
  if (!h.ok) throw new ApiError(0, `节点校验未通过：${h.msg}`, 0)
  await browserTest(n)
  await post('enable', { id: n.id, on: true })
}

const logs = new Map() // 节点 ID -> 正在显示的日志
const watching = new Map() // 任务 ID -> Promise

// 跟踪任务直到结束，日志实时写入卡片
function watch(n, job) {
  if (watching.has(job)) return watching.get(job)
  const p = (async () => {
    for (let miss = 0; ;) {
      let j
      try {
        j = await post('job', { id: job })
        miss = 0
      } catch (e) {
        if (!(e instanceof ApiError && e.status < 500) && ++miss < 10) { await sleep(3000); continue }
        throw e
      }
      logs.set(n.id, (j.status === 'queued' ? '等待 VPS 工作台接收任务…\n' : '') + j.log)
      drawLog(n.id)
      if (j.status === 'success') return
      if (j.status === 'failed') throw new ApiError(0, j.error || '执行失败，详见日志', 0)
      await sleep(2500)
    }
  })().finally(() => watching.delete(job))
  watching.set(job, p)
  return p
}

function drawLog(id) {
  const box = document.getElementById('log-' + id)
  if (!box) return
  const text = logs.get(id)
  box.textContent = text || ''
  box.classList.toggle('d-none', !text)
  box.scrollTop = box.scrollHeight
}

async function runJob(n, op, data = {}) {
  const { job } = await post(op, { id: n.id, ...data })
  await refresh()
  await watch(n, job)
}

async function finishDeploy(n) {
  logs.set(n.id, (logs.get(n.id) || '') + '\n正在从浏览器测试直连并启用…')
  drawLog(n.id)
  await verifyAndEnable(n)
  logs.delete(n.id)
  return `「${n.alias || n.name}」已部署并启用，前台可以测速了`
}

function nodeCard(n) {
  const draft = drafts.get(n.id) || {}
  const field = (k, label, value, width) => {
    const r = input(label, draft[k] ?? value, width)
    r[0].addEventListener('input', () => { draft[k] = r[0].value; drafts.set(n.id, draft) })
    return r
  }
  const [domain, d] = field('domain', '节点域名（A 记录直连服务器，不开 CDN）', n.domain || '', 'col-md-6')
  const [alias, a] = field('alias', '展示别名', n.alias, 'col-md-6')
  const [line, l] = field('line', '线路', n.line, 'col-md-6')
  const [day, y] = field('day', '流量重置日', String(n.job?.billing_day || 1), 'col-6 col-md-3')
  const [sort, s] = field('sort', '排序', String(n.sort), 'col-6 col-md-3')
  day.type = sort.type = 'number'
  day.min = 1
  day.max = 28
  alias.placeholder = n.name
  const busy = n.job && ['queued', 'running'].includes(n.job.status)
  const deployed = n.job?.deployed || n.health_ok
  const badge = busy ? [n.job.kind === 'deploy' ? '部署中' : '卸载中', 'info'] : n.review ? ['待复核', 'warning'] : n.enabled ? ['已启用', 'success'] : deployed ? ['已部署，未启用', 'primary'] : ['未部署', 'secondary']
  const save = () => post('node', { id: n.id, alias: alias.value, line: line.value, domain: domain.value.trim(), sort: Number(sort.value) || 0 }).then(() => drafts.delete(n.id))
  const deploy = async () => {
    if (!domain.value.trim()) setOpen(true)
    if (!domain.value.trim()) throw new ApiError(0, '请先填写节点域名', 0)
    if (!confirm(`将在「${n.name}」上${deployed ? '更新' : '安装'}测速节点${deployed ? '，期间短暂下架' : '。如果没有 Docker 会自动安装'}。\n域名：${domain.value.trim()}\n继续？`)) return null
    await save()
    n.domain = domain.value.trim().toLowerCase()
    n.alias = alias.value
    await runJob(n, 'deploy', { billing_day: Number(day.value) || 1 })
    return finishDeploy(n)
  }
  const setOpen = (on) => {
    on ? open.add(n.id) : open.delete(n.id)
    edit.classList.toggle('d-none', !on)
    toggle.textContent = on ? '收起' : '设置'
    toggle.setAttribute('aria-expanded', on)
  }
  const toggle = el('button', { class: 'btn btn-sm btn-outline-secondary', onclick: () => setOpen(!open.has(n.id)) }, '设置')
  const more = el('details', { class: 'mt-3 small' }, el('summary', { class: 'text-muted' }, '更多操作'),
    el('div', { class: 'd-flex flex-wrap gap-2 mt-2' },
      btn('只做身份校验', () => post('health', { id: n.id }).then((r) => { if (!r.ok) throw new ApiError(0, r.msg, 0); return '身份校验通过' })),
      deployed ? btn('卸载节点程序', async () => {
        if (!confirm(`从「${n.name}」卸载测速节点？会保留额度记录和配置。`)) return null
        await runJob(n, 'uninstall')
        logs.delete(n.id)
        return '已卸载'
      }) : null,
      btn(n.paired ? '换发密钥（手动部署用）' : '生成密钥（手动部署用）', async () => {
        if (n.paired && !confirm('换发密钥会立即停用该节点，直到节点换上新密钥。继续？')) return null
        const r = await post('pair', { id: n.id })
        prompt('密钥只显示一次，写入节点的 secrets/node.key', r.key)
        return null
      }),
      btn('重新绑定', async () => {
        const u = prompt('输入该机器重装后的 Komari UUID', n.uuid)
        if (!u || u === n.uuid) return null
        await post('rebind', { id: n.id, uuid: u.trim() })
        return '已重新绑定'
      })))
  const main = busy ? el('span', { class: 'text-muted small' }, '任务执行中，可以离开本页')
    : n.enabled ? btn('停用', () => post('enable', { id: n.id, on: false }).then(() => '已停用'))
      : deployed ? btn('检测并启用', () => verifyAndEnable(n).then(() => '已启用'), 'btn-success') : btn('部署并启用', deploy, 'btn-success')
  const actions = [
    btn('保存', () => save().then(() => '已保存'), 'btn-primary'),
    deployed ? btn('更新节点程序', deploy) : null,
    btn('移除', async () => {
      if (!confirm(`从列表移除「${n.name}」？会立即下架${deployed ? '，并从服务器卸载节点程序' : ''}。以后可在“服务器同步”里重新勾选。`)) return null
      if (deployed) {
        try {
          await runJob(n, 'uninstall')
        } catch (e) {
          if (!confirm(`卸载没有成功：${e.message}\n仍要从列表移除吗？`)) return null
        }
      }
      await post('select', { remove: [n.uuid] })
      logs.delete(n.id)
      picked.delete(n.uuid)
      saved.delete(n.uuid)
      drawCand()
      return '已移除'
    }, 'btn-outline-danger')
  ]
  const fail = !busy && n.job?.status === 'failed' ? el('div', { class: 'text-danger small mt-2' }, `上次${n.job.kind === 'deploy' ? '部署' : '卸载'}失败：${n.job.error}`) : null
  const edit = el('div', { class: 'node-edit d-none' }, el('div', { class: 'row g-3 mb-3' }, d, a, l, y, s),
    el('div', { class: 'd-flex flex-wrap gap-2 align-items-center' }, ...actions.filter(Boolean)), more)
  const sub = [n.domain || '未填写域名', n.line, n.health_at && deployed ? `${n.health_msg}，检测于 ${fmtTime(n.health_at)}` : ''].filter(Boolean).join(' · ')
  if (!busy) setOpen(open.has(n.id))
  return el('div', { class: 'node' },
    el('div', { class: 'node-top' },
      el('div', {},
        el('div', { class: 'd-flex flex-wrap gap-2 align-items-center' }, el('strong', {}, `${n.region} ${n.alias || n.name}`), el('span', { class: `badge text-bg-${badge[1]}` }, badge[0])),
        n.alias && n.alias !== n.name ? el('div', { class: 'small text-muted' }, n.name) : null,
        el('div', { class: 'small text-muted text-break' }, sub)),
      el('div', { class: 'd-flex gap-2 align-items-center' }, main, busy ? null : toggle)),
    fail, el('pre', { class: 'log border rounded p-2 mt-2 mb-0 d-none', id: 'log-' + n.id }), busy ? null : edit)
}

function drawCand() {
  const t = $('#f-text').value.toLowerCase()
  const r = $('#f-region').value
  const g = $('#f-group').value
  $('#cand-list').replaceChildren(...cand.filter((c) => c.name.toLowerCase().includes(t) && (!r || c.region === r) && (!g || c.grp === g)).map((c) => {
    const box = el('input', { type: 'checkbox', class: 'form-check-input', checked: picked.has(c.uuid), 'aria-label': c.name })
    box.addEventListener('change', () => box.checked ? picked.add(c.uuid) : picked.delete(c.uuid))
    return el('tr', {}, el('td', {}, box), el('td', {}, c.name), el('td', {}, c.region), el('td', {}, c.grp || '-'), el('td', {}, c.online === null ? '未知' : c.online ? '在线' : '离线'))
  }))
}

function options(sel, label, vals) {
  $(sel).replaceChildren(el('option', { value: '' }, label), ...[...new Set(vals)].filter(Boolean).sort().map((v) => el('option', { value: v }, v)))
}

async function refresh() {
  S = await api('/kidding/api/state')
  const nodes = S.nodes.filter((n) => n.selected)
  $('#komari').textContent = S.komari
  $('#pause').textContent = S.paused ? '恢复同步' : '暂停同步'
  $('#node-list').replaceChildren(...(nodes.length ? nodes.map(nodeCard) : [el('p', { class: 'text-muted m-0 p-4' }, '还没有节点，请先点“添加机器”，从 Komari 里勾选。')]))
  for (const n of nodes) {
    drawLog(n.id)
    // 刷新页面后接着跟踪未完成的任务，部署成功后继续启用
    if (n.job && ['queued', 'running'].includes(n.job.status) && !watching.has(n.job.id)) {
      const { id, kind } = n.job
      setTimeout(() => {
        if (watching.has(id)) return
        watch(n, id).then(() => kind === 'deploy' ? finishDeploy(n) : '已卸载').then((t) => say(t), (e) => say(e.message, false)).finally(refresh)
      }, 3000)
    }
  }
  drawLimits()
  const cur = $('#rec-node').value
  $('#rec-node').replaceChildren(el('option', { value: '' }, '全部节点'), ...S.nodes.map((n) => el('option', { value: n.id }, n.alias || n.name)))
  $('#rec-node').value = cur
  $('#users').replaceChildren(...S.users.map((u) => {
    const [name, a] = input('账号', u.username, 'col-md-3')
    const [mail, m] = input('邮箱', u.email, 'col-md-4')
    const [pw, p] = input('新密码', '', 'col-md-3')
    pw.type = 'password'
    pw.autocomplete = 'new-password'
    return el('div', { class: 'row g-2 align-items-end mb-2' },
      a, m, p,
      el('div', { class: 'col-md-2' }, btn('保存', () => post('account', { uid: u.id, username: name.value.trim(), email: mail.value.trim(), password: pw.value }).then(() => '账号已保存'), 'btn-primary')))
  }))
}

$('#preview').addEventListener('click', (e) => act(e.target, async () => {
  const r = await post('preview')
  cand = r.nodes
  saved = new Set(r.selected)
  picked = new Set(r.selected)
  options('#f-region', '全部地区', cand.map((c) => c.region))
  options('#f-group', '全部分组', cand.map((c) => c.grp))
  $('#cand').classList.remove('d-none')
  drawCand()
  return `连接正常，共 ${cand.length} 台候选`
}))
for (const s of ['#f-text', '#f-region', '#f-group']) $(s).addEventListener('input', drawCand)
$('#save-select').addEventListener('click', (e) => act(e.target, async () => {
  const name = (u) => cand.find((c) => c.uuid === u)?.name || u
  const add = [...picked].filter((u) => !saved.has(u))
  const remove = [...saved].filter((u) => !picked.has(u))
  if (!add.length && !remove.length) return '没有变化'
  if (!confirm(`新增 ${add.length} 台：${add.map(name).join('、') || '无'}\n取消 ${remove.length} 台（立即下架）：${remove.map(name).join('、') || '无'}`)) return null
  // 单次请求体不超过 4 KiB，分批提交
  for (let i = 0; i < add.length; i += 50) await post('select', { add: add.slice(i, i + 50) })
  for (let i = 0; i < remove.length; i += 50) await post('select', { remove: remove.slice(i, i + 50) })
  saved = new Set(picked)
  return '勾选已保存，新节点为待部署状态'
}))
$('#sync-now').addEventListener('click', (e) => act(e.target, async () => {
  const r = await post('sync')
  if (!r.ok) throw new ApiError(0, r.error, 0)
  busyLoad(null, 'sync')
  return `已同步 ${r.count} 台`
}))
$('#pause').addEventListener('click', (e) => act(e.target, () => post('sync-pause', { paused: !S.paused }).then(() => S.paused ? '已恢复' : '已暂停')))
$('#logout').addEventListener('click', () => api('/kidding/logout', {}).finally(() => location.replace('/kidding')))

// ---------- 频控 ----------
const LIMIT_GROUPS = [
  ['每个用户，全站合计', [['site_gap', '两次测速间隔（秒）'], ['site_hour', '每小时次数'], ['site_day', '每天次数']]],
  ['每个用户，对同一节点', [['speed_gap', '两次测速间隔（秒）'], ['speed_hour', '每小时次数'], ['speed_day', '每天次数']]],
  ['每个节点，所有用户合计', [['day_runs', '每天次数'], ['day_mib', '每天流量（GiB）'], ['period_mib', '每月流量（GiB）']]],
  ['全站', [['site_parallel', '同时测速人数']]]
]
const LIMIT_NAMES = Object.fromEntries(LIMIT_GROUPS.flatMap(([g, fs]) => fs.map(([k, t]) => [k, `${g}：${t}`])))
const isGib = (k) => k.endsWith('_mib')
const limInputs = {}
let limDirty = false

function drawLimits() {
  if (!Object.keys(limInputs).length) {
    $('#lim-fields').replaceChildren(...LIMIT_GROUPS.map(([title, fields]) => el('fieldset', { class: 'mb-4' }, el('legend', { class: 'fs-6 fw-semibold' }, title),
      el('div', { class: 'row g-3' }, ...fields.map(([k, label]) => {
        const [, min, max] = S.limit_rules[k]
        const [i, box] = input(label, '', 'col-6 col-md-4')
        const u = isGib(k) ? 1024 : 1
        i.type = 'number'
        i.required = true
        i.step = isGib(k) ? 'any' : '1'
        i.min = min / u
        i.max = max / u
        limInputs[k] = i
        return box
      })))))
  }
  if (!limDirty) fillLimits(S.limits)
  const old = S.nodes.filter((n) => n.selected && n.enabled && !n.lim)
  $('#lim-old').classList.toggle('d-none', !old.length)
  $('#lim-old').textContent = `这些节点的程序较旧，仍按默认的节点限制执行：${old.map((n) => n.alias || n.name).join('、')}。请到“节点管理”的“设置”里点“更新节点程序”，每台只需一次。`
}

function fillLimits(v) {
  for (const [k, i] of Object.entries(limInputs)) i.value = isGib(k) ? +(v[k] / 1024).toFixed(3) : v[k]
  limitHint()
}
const readLimits = () => Object.fromEntries(Object.entries(limInputs).map(([k, i]) => [k, Math.round(Number(i.value) * (isGib(k) ? 1024 : 1))]))
function limitHint() {
  const v = readLimits()
  const day = Math.floor(v.day_mib / 80)
  $('#lim-hint').textContent = `每次测速按 80 MiB 计入流量：每天流量够 ${day} 次，每月流量够 ${Math.floor(v.period_mib / 80)} 次。`
    + (day < v.day_runs ? `每天流量不够 ${v.day_runs} 次，会先用完流量。` : '')
}
$('#limits').addEventListener('input', () => { limDirty = true; limitHint() })
$('#lim-reset').addEventListener('click', () => { limDirty = true; fillLimits(Object.fromEntries(Object.entries(S.limit_rules).map(([k, r]) => [k, r[0]]))) })
$('#limits').addEventListener('submit', (e) => {
  e.preventDefault()
  act($('#lim-save'), async () => {
    await post('limits', readLimits())
    limDirty = false
    return '频控已保存，立即生效'
  })
})

// ---------- 记录 ----------
const ACTIONS = {
  'login:admin': '登录后台', 'cli:reset': '命令行重置密码', ops: '工作台接口', 'ops:pair': '工作台配对节点',
  'admin:preview': '读取机器列表', 'admin:select': '调整勾选', 'admin:sync': '手动同步', 'admin:sync-pause': '同步开关',
  'admin:node': '保存节点设置', 'admin:limits': '修改频控', 'admin:pair': '换发密钥', 'admin:health': '身份校验', 'admin:browser-ok': '浏览器直连测试',
  'admin:deploy': '部署节点', 'admin:uninstall': '卸载节点', 'admin:enable': '启用或停用', 'admin:rebind': '重新绑定', 'admin:account': '修改账号'
}
const RESULT = { ok: ['完成', 'success'], stopped: ['用户停止', 'secondary'], failed: ['失败', 'danger'], started: ['进行中', 'info'], lost: ['未完成', 'warning'] }
const rate = (b, ms) => b && ms ? (b * 8 / ms / 1000).toFixed(1) : '-'

// 日志里的节点 ID 换成名称
const nodeNames = (text) => S ? S.nodes.reduce((t, n) => t.replace(n.id, n.alias || n.name), text) : text

function device(ua) {
  const os = /iPhone|iPad/.test(ua) ? 'iOS' : /Android/.test(ua) ? 'Android' : /Windows/.test(ua) ? 'Windows' : /Mac OS X/.test(ua) ? 'macOS' : /Linux/.test(ua) ? 'Linux' : ''
  const br = /MicroMessenger/.test(ua) ? '微信' : /Edg/.test(ua) ? 'Edge' : /Firefox|FxiOS/.test(ua) ? 'Firefox' : /Chrome|CriOS/.test(ua) ? 'Chrome' : /Safari/.test(ua) ? 'Safari' : ''
  return [os, br].filter(Boolean).join(' / ') || '未知'
}

const LISTS = {
  speed: { body: '#rec-list', more: '#rec-more', cols: 8, row: (r) => {
    const [text, color] = RESULT[r.status] || [r.status, 'secondary']
    return el('tr', {}, el('td', {}, fmtTime(r.ts)), el('td', { class: 'ellipsis', title: r.name }, r.name), el('td', {}, r.ip),
      el('td', { class: 'num' }, r.ping === null ? '-' : `${Math.round(r.ping)} ms`),
      el('td', { class: 'num' }, rate(r.down_bytes, r.down_ms)), el('td', { class: 'num' }, rate(r.up_bytes, r.up_ms)),
      el('td', {}, el('span', { class: `badge text-bg-${color}` }, text), r.error ? el('div', { class: 'small text-muted ellipsis', title: r.error }, r.error) : null),
      el('td', { title: r.ua }, device(r.ua)))
  } },
  audit: { body: '#audit-list', more: '#audit-more', cols: 5, row: (r) => el('tr', {}, el('td', {}, fmtTime(r.ts)),
    el('td', { class: 'ellipsis', title: r.who }, /^[0-9a-f]{24}$/.test(r.who) ? `访客 ${r.who.slice(0, 8)}` : r.who),
    el('td', {}, ACTIONS[r.action] || r.action),
    el('td', {}, el('span', { class: `badge text-bg-${r.status === 'ok' ? 'success' : 'danger'}` }, r.status === 'ok' ? '成功' : '失败')),
    el('td', { class: 'wrap' }, (r.action === 'admin:limits' ? r.detail.replace(/[a-z]+_[a-z]+/g, (k) => (LIMIT_NAMES[k] || k).replace('GiB', 'MiB')) : nodeNames(r.detail)) || '-')) },
  sync: { body: '#runs', more: '#runs-more', cols: 3, row: (r) => el('tr', {}, el('td', {}, fmtTime(r.ts)), el('td', {}, r.who === 'cron' ? '自动' : r.who),
    el('td', { class: 'wrap' }, r.ok ? `成功，${r.count} 台` : `失败：${r.error}`)) }
}
const seq = {}

async function loadList(kind, before = 0) {
  const l = LISTS[kind]
  const my = seq[kind] = (seq[kind] || 0) + 1
  const node = kind === 'speed' ? $('#rec-node').value : ''
  const r = await api('/kidding/api/records?' + new URLSearchParams({ kind, node, before }))
  if (my !== seq[kind]) return // 已有更新的请求
  const rows = r.rows.map(l.row)
  if (before) $(l.body).append(...rows)
  else $(l.body).replaceChildren(...(rows.length ? rows : [el('tr', {}, el('td', { colSpan: l.cols, class: 'text-center text-muted py-5' }, '暂无记录'))]))
  $(l.more).classList.toggle('d-none', !r.next)
  $(l.more).replaceChildren(...(r.next ? [el('button', { class: 'btn btn-sm btn-outline-secondary', onclick: (e) => busyLoad(e.target, kind, r.next) }, '加载更多')] : []))
  if (r.sum) $('#rec-sum').textContent = `今日 ${r.sum.today} 次，近 90 天 ${r.sum.total} 次（完成 ${r.sum.ok} 次），来自 ${r.sum.ips} 个 IP`
}

async function busyLoad(b, kind, before = 0) {
  if (b) b.disabled = true
  try {
    await loadList(kind, before)
  } catch (e) {
    if (e.status === 401) return location.replace('/kidding')
    say('读取记录失败：' + e.message, false)
  } finally {
    if (b) b.disabled = false
  }
}

const PAGE_LIST = { records: 'speed', sync: 'sync', audit: 'audit' }
function showPage() {
  const pages = [...document.querySelectorAll('[data-page]')]
  const want = location.hash.slice(1)
  const id = pages.some((p) => p.dataset.page === want) ? want : 'nodes'
  pages.forEach((p) => p.classList.toggle('d-none', p.dataset.page !== id))
  document.querySelectorAll('.side a').forEach((a) => {
    const on = a.hash === '#' + id
    a.classList.toggle('active', on)
    on ? a.setAttribute('aria-current', 'page') : a.removeAttribute('aria-current')
  })
  scrollTo(0, 0)
  if (PAGE_LIST[id]) busyLoad(null, PAGE_LIST[id])
}
$('#rec-node').addEventListener('change', () => busyLoad(null, 'speed'))
$('#rec-reload').addEventListener('click', (e) => busyLoad(e.target, 'speed'))
addEventListener('hashchange', showPage)
refresh().catch((e) => say(e.message, false)).finally(showPage)
