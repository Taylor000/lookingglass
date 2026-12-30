<?php require __DIR__ . '/head.php'; ?>
<body>
<div class="main-container mx-auto p-3 py-md-4">
  <header class="d-flex align-items-center justify-content-between pb-3 mb-4 border-bottom">
    <h1 class="fs-3 m-0">测速管理</h1>
    <div><a class="btn btn-sm btn-outline-secondary" href="/">前台</a> <button class="btn btn-sm btn-outline-secondary" id="logout">退出</button></div>
  </header>
  <div class="alert d-none" id="msg" role="alert"></div>

  <section class="card shadow-sm mb-4"><div class="card-body">
    <h2 class="fs-5">节点</h2>
    <p class="text-muted small">填好域名后点“部署并启用”，会自动安装 Docker 和节点、签发证书、校验并上架。没有 Docker 的机器通常需要几分钟。</p>
    <div id="nodes"></div>
  </div></section>

  <section class="card shadow-sm mb-4"><div class="card-body">
    <div class="d-flex flex-wrap justify-content-between align-items-center gap-2 mb-2">
      <h2 class="fs-5 m-0">服务器同步</h2>
      <div class="d-flex flex-wrap gap-2">
        <button class="btn btn-sm btn-outline-primary" id="preview">连接测试并预览</button>
        <button class="btn btn-sm btn-outline-primary" id="sync">立即同步</button>
        <button class="btn btn-sm btn-outline-secondary" id="pause">暂停同步</button>
      </div>
    </div>
    <p class="text-muted small">来源 <span id="komari"></span>，只更新已勾选的机器。</p>
    <div id="cand" class="d-none">
      <div class="row g-2 mb-2">
        <div class="col-sm-5"><input class="form-control form-control-sm" id="f-text" placeholder="搜索名称" aria-label="搜索名称"></div>
        <div class="col-sm-3"><select class="form-select form-select-sm" id="f-region" aria-label="地区"></select></div>
        <div class="col-sm-4"><select class="form-select form-select-sm" id="f-group" aria-label="分组"></select></div>
      </div>
      <div class="table-responsive cand-box"><table class="table table-sm mb-0"><thead><tr><th></th><th>名称</th><th>地区</th><th>分组</th><th>Komari 状态</th></tr></thead><tbody id="cand-list"></tbody></table></div>
      <button class="btn btn-sm btn-primary mt-2" id="save-select">保存勾选</button>
    </div>
    <h3 class="fs-6 mt-3">最近同步</h3>
    <div class="table-responsive"><table class="table table-sm mb-0"><tbody id="runs"></tbody></table></div>
  </div></section>

  <section class="card shadow-sm mb-4"><div class="card-body">
    <h2 class="fs-5">管理员账号</h2>
    <p class="text-muted small">密码至少 9 个字符，留空表示不修改。改密后相应会话立即失效。</p>
    <div id="users"></div>
  </div></section>

  <section class="card shadow-sm mb-4"><div class="card-body">
    <h2 class="fs-5">操作记录</h2>
    <div class="table-responsive"><table class="table table-sm mb-0"><tbody id="audit"></tbody></table></div>
  </div></section>
</div>
<script src="/assets/common.js"></script>
<script src="/assets/admin.js"></script>
</body>
</html>
