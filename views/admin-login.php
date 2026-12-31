<?php require __DIR__ . '/head.php'; ?>
<body class="d-flex align-items-center justify-content-center">
<form id="login" data-url="/kidding/login" data-next="/kidding" class="panel login-card p-4">
  <h1 class="brand mb-4"><img src="/assets/favicon.svg" alt="" width="26" height="26">测速管理</h1>
  <label class="form-label" for="username">账号</label>
  <input class="form-control mb-3" id="username" name="username" autocomplete="username" maxlength="64" required autofocus>
  <label class="form-label" for="password">密码</label>
  <input class="form-control mb-4" type="password" id="password" name="password" autocomplete="current-password" maxlength="72" required>
  <button class="btn btn-primary w-100">登录</button>
  <div class="text-danger small mt-3 d-none" id="msg" role="alert"></div>
</form>
<script src="/assets/common.js"></script>
<script src="/assets/login.js"></script>
</body>
</html>
