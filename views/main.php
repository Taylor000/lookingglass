<?php require __DIR__ . '/head.php'; ?>
<body>
<div class="main-container mx-auto p-3 py-md-5">
  <header class="d-flex align-items-center justify-content-between pb-3 mb-4 border-bottom">
    <h1 class="fs-3 m-0">Looking Glass</h1>
    <button class="btn btn-sm btn-outline-secondary" id="logout">退出</button>
  </header>
  <main>
    <section class="card shadow-lg mb-4"><div class="card-body">
      <div class="row g-3">
        <div class="col-md-5">
          <label class="mb-2 text-muted" for="node">节点</label>
          <select class="form-select" id="node" disabled><option>正在加载</option></select>
        </div>
        <div class="col-md-4">
          <div class="mb-2 text-muted">当前出口 IP</div>
          <div class="form-control text-break" id="ip">-</div>
        </div>
        <div class="col-md-3">
          <div class="mb-2 text-muted">延迟</div>
          <div class="input-group">
            <div class="form-control" id="latency">-</div>
            <button class="btn btn-outline-secondary" id="latency-btn" disabled>测量</button>
          </div>
        </div>
      </div>
      <div class="table-responsive mt-3 d-none" id="list-wrap">
        <table class="table table-hover align-middle mb-0">
          <thead><tr><th>节点</th><th>地区</th><th>线路</th><th><button class="btn btn-link btn-sm p-0 fw-bold text-decoration-none" id="sort">直连延迟</button></th><th>状态</th></tr></thead>
          <tbody id="list"></tbody>
        </table>
      </div>
      <p class="text-muted small mt-3 mb-0">测试直连线路前请先关闭代理。延迟为浏览器到节点的 HTTP 往返时间。</p>
    </div></section>

    <section class="card shadow-lg mb-4"><div class="card-body">
      <div class="d-flex justify-content-between align-items-center mb-3">
        <h2 class="fs-4 m-0">测速</h2>
        <button class="btn btn-primary" id="speed" disabled>开始测速</button>
      </div>
      <div class="row g-3 text-center">
        <div class="col-6"><div class="text-muted">下载</div><div class="speed" id="down">-</div><div class="small text-muted" id="down-info">Mbps</div></div>
        <div class="col-6"><div class="text-muted">上传</div><div class="speed" id="up">-</div><div class="small text-muted" id="up-info">Mbps</div></div>
      </div>
      <div class="small text-muted mt-3" id="quota"></div>
      <div class="alert alert-warning mt-3 mb-0 d-none" id="speed-msg" role="alert"></div>
    </div></section>

    <section class="card shadow-lg mb-4"><div class="card-body">
      <h2 class="fs-4 mb-3">网络诊断</h2>
      <div class="d-flex flex-wrap gap-2" id="checks">
        <button class="btn btn-outline-primary" data-check="route" disabled>我的线路</button>
        <button class="btn btn-outline-primary" data-check="isp:telecom" disabled>电信</button>
        <button class="btn btn-outline-primary" data-check="isp:unicom" disabled>联通</button>
        <button class="btn btn-outline-primary" data-check="isp:mobile" disabled>移动</button>
        <button class="btn btn-outline-primary" data-check="isp:all" disabled>三网对比</button>
        <button class="btn btn-outline-primary" data-check="loss" disabled>丢包</button>
      </div>
      <div class="alert alert-warning mt-3 mb-0 d-none" id="check-msg" role="alert"></div>
      <div id="out" class="mt-3" aria-live="polite"></div>
      <p class="text-muted small mt-3 mb-0">路由方向为节点到你的公网出口，浏览器无法测出去程。三网结果只代表样本线路。未使用外部地理查询，识别不出的网络显示未知。</p>
    </div></section>
  </main>
  <footer class="text-muted small border-top pt-3">基于 Hybula Looking Glass (MPL-2.0)</footer>
</div>
<script src="/assets/common.js"></script>
<script src="/assets/app.js"></script>
</body>
</html>
