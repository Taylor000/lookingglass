<?php require __DIR__ . '/head.php'; ?>
<body>
<header class="topbar"><div class="wrap-admin">
  <h1 class="brand"><img src="/assets/favicon.svg" alt="" width="26" height="26">测速管理</h1>
  <div class="d-flex gap-2"><a class="btn btn-sm btn-outline-secondary" href="/">查看前台</a><button class="btn btn-sm btn-outline-secondary" id="logout">退出</button></div>
</div></header>
<div class="alert toast-msg d-none" id="msg" role="alert"></div>
<div class="wrap-admin admin-grid">
  <nav class="side" aria-label="后台导航">
    <a href="#nodes">节点管理</a>
    <a href="#records">测速记录</a>
    <a href="#sync">服务器同步</a>
    <a href="#audit">操作日志</a>
    <a href="#settings">设置</a>
  </nav>
  <main>
    <div data-page="nodes">
      <section class="panel">
        <div class="panel-head"><h2>节点</h2><a class="btn btn-sm btn-outline-primary" href="#sync">添加机器</a></div>
        <div id="node-list"></div>
      </section>
    </div>

    <div data-page="records" class="d-none">
      <section class="panel">
        <div class="panel-head">
          <div><h2>测速记录</h2><div class="small text-muted mt-1" id="rec-sum"></div></div>
          <div class="d-flex gap-2"><select class="form-select form-select-sm" id="rec-node" aria-label="按节点筛选"></select><button class="btn btn-sm btn-outline-secondary text-nowrap" id="rec-reload">刷新</button></div>
        </div>
        <div class="table-responsive"><table class="table align-middle mb-0">
          <thead><tr><th>时间</th><th>节点</th><th>用户 IP</th><th class="num">延迟</th><th class="num">下载 Mbps</th><th class="num">上传 Mbps</th><th>结果</th><th>设备</th></tr></thead>
          <tbody id="rec-list"></tbody></table></div>
        <div class="text-center p-3 d-none" id="rec-more"></div>
      </section>
      <p class="small text-muted">结果由用户浏览器上报，保留 90 天。“未完成”表示用户中途关闭了页面或网络中断。</p>
    </div>

    <div data-page="sync" class="d-none">
      <section class="panel">
        <div class="panel-head">
          <div><h2>从 Komari 选择机器</h2><div class="small text-muted mt-1">来源 <span id="komari"></span>，只更新已勾选的机器</div></div>
          <div class="d-flex flex-wrap gap-2">
            <button class="btn btn-sm btn-primary" id="preview">读取机器列表</button>
            <button class="btn btn-sm btn-outline-secondary" id="sync-now">立即同步</button>
            <button class="btn btn-sm btn-outline-secondary" id="pause">暂停同步</button>
          </div>
        </div>
        <div id="cand" class="d-none">
          <div class="row g-2 p-3">
            <div class="col-sm-5"><input class="form-control form-control-sm" id="f-text" placeholder="搜索名称" aria-label="搜索名称"></div>
            <div class="col-6 col-sm-3"><select class="form-select form-select-sm" id="f-region" aria-label="地区"></select></div>
            <div class="col-6 col-sm-4"><select class="form-select form-select-sm" id="f-group" aria-label="分组"></select></div>
          </div>
          <div class="table-responsive cand-box"><table class="table table-sm mb-0"><thead><tr><th></th><th>名称</th><th>地区</th><th>分组</th><th>状态</th></tr></thead><tbody id="cand-list"></tbody></table></div>
          <div class="p-3 border-top"><button class="btn btn-sm btn-primary" id="save-select">保存勾选</button></div>
        </div>
      </section>
      <section class="panel">
        <div class="panel-head"><h2>同步历史</h2></div>
        <div class="table-responsive"><table class="table mb-0"><thead><tr><th>时间</th><th>触发</th><th>结果</th></tr></thead><tbody id="runs"></tbody></table></div>
        <div class="text-center p-3 d-none" id="runs-more"></div>
      </section>
    </div>

    <div data-page="audit" class="d-none">
      <section class="panel">
        <div class="panel-head"><div><h2>操作日志</h2><div class="small text-muted mt-1">登录和后台操作，保留 7 天</div></div></div>
        <div class="table-responsive"><table class="table mb-0"><thead><tr><th>时间</th><th>操作者</th><th>操作</th><th>结果</th><th>对象</th></tr></thead><tbody id="audit-list"></tbody></table></div>
        <div class="text-center p-3 d-none" id="audit-more"></div>
      </section>
    </div>

    <div data-page="settings" class="d-none">
      <section class="panel">
        <div class="panel-head"><div><h2>测速频控</h2><div class="small text-muted mt-1">保存后，下一次测速立即按新限制执行</div></div></div>
        <form class="panel-body" id="limits">
          <div class="alert alert-warning small d-none" id="lim-old"></div>
          <div id="lim-fields"></div>
          <p class="small text-muted" id="lim-hint"></p>
          <div class="d-flex gap-2"><button class="btn btn-sm btn-primary" id="lim-save">保存</button><button type="button" class="btn btn-sm btn-outline-secondary" id="lim-reset">填入默认值</button></div>
        </form>
      </section>
      <section class="panel">
        <div class="panel-head"><div><h2>管理员账号</h2><div class="small text-muted mt-1">密码至少 9 个字符，留空表示不修改。改密后需重新登录。</div></div></div>
        <div class="panel-body" id="users"></div>
      </section>
    </div>
  </main>
</div>
<script src="/assets/common.js"></script>
<script src="/assets/admin.js"></script>
</body>
</html>
