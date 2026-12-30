<?php require __DIR__ . '/head.php'; ?>
<body class="d-flex align-items-center min-vh-100">
<form id="login" data-url="/login" data-next="/" class="card shadow-lg login-card mx-auto p-4">
  <label class="visually-hidden" for="password">密码</label>
  <input class="form-control mb-3" type="password" id="password" name="password" placeholder="密码" autocomplete="current-password" maxlength="72" required autofocus>
  <button class="btn btn-primary w-100">登录</button>
  <div class="text-danger small mt-3 d-none" id="msg" role="alert"></div>
</form>
<script src="/assets/common.js"></script>
<script src="/assets/login.js"></script>
</body>
</html>
