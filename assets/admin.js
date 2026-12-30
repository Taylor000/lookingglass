'use strict'
let S = null
let cand = []
let picked = new Set()
let saved = new Set()

function say(text, ok = true) {
  const m = $('#msg')
  m.className = `alert ${ok ? 'alert-success' : 'alert-danger'}`
  m.textContent = text
  m.scrollIntoView({ block: 'nearest' })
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
  const [domain, d] = input('节点域名（A 记录直连服务器，不开 CDN）', n.domain || '', 'col-md-4')
  const [alias, a] = input('展示别名', n.alias, 'col-md-3')
  const [line, l] = input('线路', n.line, 'col-md-2')
  const [day, y] = input('流量重置日', String(n.job?.billing_day || 1), 'col-6 col-md-2')
  const [sort, s] = input('排序', String(n.sort), 'col-6 col-md-1')
  day.type = sort.type = 'number'
  day.min = 1
  day.max = 28
  alias.placeholder = n.name
  const busy = n.job && ['queued', 'running'].includes(n.job.status)
  const deployed = n.job?.deployed || n.health_ok
  const badge = busy ? [n.job.kind === 'deploy' ? '部署中' : '卸载中', 'info'] : n.review ? ['待复核', 'warning'] : n.enabled ? ['已启用', 'success'] : deployed ? ['已部署，未启用', 'primary'] : ['未部署', 'secondary']
  const save = () => post('node', { id: n.id, alias: alias.value, line: line.value, domain: domain.value.trim(), sort: Number(sort.value) || 0 })
  const deploy = async () => {
    if (!domain.value.trim()) throw new ApiError(0, '请先填写节点域名', 0)
    if (!confirm(`将在「${n.name}」上${deployed ? '更新' : '安装'}测速节点${deployed ? '，期间短暂下架' : '。如果没有 Docker 会自动安装'}。\n域名：${domain.value.trim()}\n继续？`)) return null
    await save()
    n.domain = domain.value.trim().toLowerCase()
    n.alias = alias.value
    await runJob(n, 'deploy', { billing_day: Number(day.value) || 1 })
    return finishDeploy(n)
  }
  const keyBox = el('div', { class: 'small mt-2' })
  const more = el('details', { class: 'mt-2 small' }, el('summary', { class: 'text-muted' }, '更多操作'),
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
  const actions = busy ? [el('span', { class: 'text-muted small' }, '任务执行中，可以离开本页，稍后回来查看')] : [
    n.enabled ? null : deployed ? btn('检测并启用', () => verifyAndEnable(n).then(() => '已启用'), 'btn-success') : btn('部署并启用', deploy, 'btn-success'),
    btn('保存', () => save().then(() => '已保存'), 'btn-primary'),
    deployed ? btn('更新节点程序', deploy) : null,
    n.enabled ? btn('停用', () => post('enable', { id: n.id, on: false }).then(() => '已停用'), 'btn-outline-danger') : null,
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
  return el('div', { class: 'border rounded p-3 mb-3' },
    el('div', { class: 'd-flex flex-wrap gap-2 align-items-center mb-2' },
      el('strong', {}, `${n.region} ${n.name}`), el('span', { class: `badge text-bg-${badge[1]}` }, badge[0]),
      n.health_at && deployed ? el('span', { class: 'small text-muted' }, `${n.health_msg}（${fmtTime(n.health_at)}）`) : null),
    el('div', { class: 'row g-2 mb-2' }, d, a, l, y, s),
    el('div', { class: 'd-flex flex-wrap gap-2 align-items-center' }, ...actions.filter(Boolean)),
    fail, el('pre', { class: 'log border rounded p-2 mt-2 mb-0 d-none', id: 'log-' + n.id }), busy ? null : more)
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
  $('#nodes').replaceChildren(...(nodes.length ? nodes.map(nodeCard) : [el('p', { class: 'text-muted mb-0' }, '还没有节点，请先在下方预览并勾选机器。')]))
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
  $('#runs').replaceChildren(...(S.runs.length ? S.runs.map((r) => el('tr', {}, el('td', {}, fmtTime(r.ts)), el('td', {}, r.who), el('td', { class: 'wrap' }, r.ok ? `成功，${r.count} 台` : `失败：${r.error}`)))
    : [el('tr', {}, el('td', { class: 'text-muted' }, '暂无记录'))]))
  $('#audit').replaceChildren(...S.audit.map((r) => el('tr', {}, el('td', {}, fmtTime(r.ts)), el('td', {}, r.who), el('td', {}, r.action), el('td', {}, r.status), el('td', { class: 'wrap' }, r.detail))))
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
$('#sync').addEventListener('click', (e) => act(e.target, async () => {
  const r = await post('sync')
  if (!r.ok) throw new ApiError(0, r.error, 0)
  return `已同步 ${r.count} 台`
}))
$('#pause').addEventListener('click', (e) => act(e.target, () => post('sync-pause', { paused: !S.paused }).then(() => S.paused ? '已恢复' : '已暂停')))
$('#logout').addEventListener('click', () => api('/kidding/logout', {}).finally(() => location.replace('/kidding')))
refresh().catch((e) => say(e.message, false))
