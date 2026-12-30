'use strict'
const $ = (s) => document.querySelector(s)
const csrf = $('meta[name=csrf]').content

// 所有动态内容都用 textContent 写入
function el(tag, props = {}, ...kids) {
  const e = document.createElement(tag)
  for (const [k, v] of Object.entries(props)) {
    if (k === 'class') e.className = v
    else if (k.startsWith('on')) e.addEventListener(k.slice(2), v)
    else if (k in e && k !== 'list') e[k] = v
    else e.setAttribute(k, v)
  }
  e.append(...kids.filter((x) => x !== null && x !== undefined))
  return e
}

class ApiError extends Error {
  constructor(status, msg, retry) {
    super(msg)
    this.status = status
    this.retry = retry
  }
}

async function toError(r) {
  const d = await r.json().catch(() => ({}))
  return new ApiError(r.status, d.error || `请求失败（${r.status}）`, Number(r.headers.get('Retry-After')) || 0)
}

async function api(url, data) {
  const r = await fetch(url, data === undefined ? { cache: 'no-store' } : {
    method: 'POST',
    headers: { 'Content-Type': 'application/json', 'X-CSRF-Token': csrf },
    body: JSON.stringify(data)
  })
  if (!r.ok) throw await toError(r)
  return r.json()
}

const fmtWait = (s) => s >= 3600 ? `${Math.ceil(s / 3600)} 小时` : s >= 60 ? `${Math.floor(s / 60)} 分 ${s % 60} 秒` : `${s} 秒`
const fmtTime = (t) => new Date(t * 1000).toLocaleString('zh-CN', { hour12: false })
const median = (a) => { const s = [...a].sort((x, y) => x - y); const m = s.length >> 1; return s.length % 2 ? s[m] : (s[m - 1] + s[m]) / 2 }
const sleep = (ms) => new Promise((r) => setTimeout(r, ms))
