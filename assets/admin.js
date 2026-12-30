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

function nodeCard(n) {
  const [alias, a] = input('展示别名', n.alias, 'col-md-3')
  const [line, l] = input('线路', n.line, 'col-md-3')
  const [domain, d] = input('节点域名', n.domain || '', 'col-md-4')
  const [sort, s] = input('排序', String(n.sort), 'col-md-2')
  sort.type = 'number'
  alias.placeholder = n.name
  const badge = n.review ? ['待复核', 'warning'] : n.enabled ? ['已启用', 'success'] : ['待部署', 'secondary']
  const keyBox = el('div', { class: 'small mt-2' })
  return el('div', { class: 'border rounded p-3 mb-3' },
    el('div', { class: 'd-flex flex-wrap gap-2 align-items-center mb-2' },
      el('strong', {}, `${n.region} ${n.name}`), el('span', { class: `badge text-bg-${badge[1]}` }, badge[0]), el('code', {}, n.id),
      el('span', { class: 'small text-muted' }, n.health_at ? `身份校验：${n.health_msg}（${fmtTime(n.health_at)}）` : n.health_msg || '未校验'),
      el('span', { class: 'small text-muted' }, `资料更新于 ${n.fetched ? fmtTime(n.fetched) : '-'}`)),
    el('div', { class: 'row g-2 mb-2' }, a, l, d, s),
    el('div', { class: 'd-flex flex-wrap gap-2' },
      btn('保存', () => post('node', { id: n.id, alias: alias.value, line: line.value, domain: domain.value.trim(), sort: Number(sort.value) || 0 }).then(() => '已保存'), 'btn-primary'),
      btn('身份校验', () => post('health', { id: n.id }).then((r) => { if (!r.ok) throw new ApiError(0, r.msg, 0); return '身份校验通过' })),
      btn('浏览器测试', () => browserTest(n)),
      n.enabled ? btn('停用', () => post('enable', { id: n.id, on: false }).then(() => '已停用'), 'btn-outline-danger')
        : btn('启用', () => post('enable', { id: n.id, on: true }).then(() => '已启用'), 'btn-success'),
      el('button', {
        class: 'btn btn-sm btn-outline-secondary',
        onclick: async (e) => {
          if (n.paired && !confirm('换发密钥会立即停用该节点，直到节点换上新密钥。继续？')) return
          e.target.disabled = true
          try {
            const r = await post('pair', { id: n.id })
            keyBox.replaceChildren('密钥只显示一次，写入节点的 secrets/node.key：', el('br'), el('code', { class: 'key' }, r.key))
          } catch (err) { say(err.message, false) }
          e.target.disabled = false
        }
      }, n.paired ? '换发密钥' : '手动配对'),
      btn('重新绑定', async () => {
        const u = prompt('输入该机器重装后的 Komari UUID', n.uuid)
        if (!u || u === n.uuid) return null
        await post('rebind', { id: n.id, uuid: u.trim() })
        return '已重新绑定'
      }),
      btn('移除', async () => {
        if (!confirm(`从列表移除「${n.name}」？会立即下架，以后可在“服务器同步”里重新勾选。\n已安装的节点程序不会自动卸载，需在 VPS 工作台执行“卸载测速节点”。`)) return null
        await post('select', { remove: [n.uuid] })
        picked.delete(n.uuid)
        saved.delete(n.uuid)
        drawCand()
        return '已移除'
      }, 'btn-outline-danger')),
    keyBox)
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
