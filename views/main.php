<?php require __DIR__ . '/head.php'; ?>
<body>
<header class="topbar"><div class="wrap-main"><h1 class="brand"><img src="/assets/favicon.svg" alt="" width="26" height="26">Looking Glass</h1></div></header>
<main class="wrap-main">
  <section class="panel"><div class="panel-body">
    <label class="form-label text-muted small" for="node">测速节点</label>
    <div class="row g-2">
      <div class="col-sm"><select class="form-select" id="node" disabled><option>正在加载</option></select></div>
      <div class="col-sm-auto"><button class="btn btn-primary w-100 px-4" id="speed" disabled>开始测速</button></div>
    </div>
    <div class="alert alert-warning mt-3 mb-0 d-none" id="speed-msg" role="alert"></div>
    <div class="row g-3 my-1">
      <div class="col-6"><div class="tile"><div class="text-muted small">下载</div><div class="speed" id="down">-</div><div class="small text-muted" id="down-info">Mbps</div></div></div>
      <div class="col-6"><div class="tile"><div class="text-muted small">上传</div><div class="speed" id="up">-</div><div class="small text-muted" id="up-info">Mbps</div></div></div>
    </div>
    <div class="facts small mt-3">
      <div><span class="text-muted">延迟</span><span id="latency">-</span><button class="btn btn-sm btn-outline-secondary py-0" id="latency-btn" disabled>测量</button></div>
      <div><span class="text-muted">你的出口 IP</span><span class="text-break" id="ip">-</span></div>
      <div class="text-muted" id="quota"></div>
    </div>
  </div></section>

  <section class="panel d-none" id="list-wrap">
    <div class="panel-head"><h2>全部节点</h2><button class="btn btn-sm btn-outline-secondary" id="sort">按延迟排序</button></div>
    <div class="table-responsive">
      <table class="table table-hover align-middle mb-0">
        <thead><tr><th>节点</th><th class="d-none d-sm-table-cell">线路</th><th class="num">延迟</th><th class="num">状态</th></tr></thead>
        <tbody id="list"></tbody>
      </table>
    </div>
  </section>
  <footer class="text-muted small pb-4">
    <p class="mb-1">测试直连线路前请先关闭代理。延迟为浏览器到节点的 HTTP 往返时间。</p>
    <p class="mb-1">测速时会记录时间、节点、出口 IP、浏览器标识和测速结果，保留 90 天。</p>
    <p class="mb-0">基于 Hybula Looking Glass (MPL-2.0)</p>
  </footer>
</main>
<script src="/assets/common.js"></script>
<script src="/assets/app.js"></script>
</body>
</html>
