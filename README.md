# Looking Glass 多节点私有测速

基于 [Hybula Looking Glass](https://github.com/hybula/lookingglass) 改造，一套代码运行主站（controller）与节点（node）。

- 主站：公开测速页、管理后台、Komari 选择性同步、签发短期票据，不转发测速流量。
- 节点：验票后提供浏览器双向测速与延迟，自带限额。节点保留诊断接口，但主站不签发诊断票据，目前不可用。

## 运维

```bash
scripts/lgctl help
```

`install`、`update`、`status`、`disable`、`uninstall`、`backup`、`pack` 均需 `--dir <项目目录>`。更新前自动备份，失败自动回退。

主站容器内 CLI：

```bash
docker compose exec --user www-data php php /app/lg.php reset-password <账号>
docker compose exec -T --user www-data php php /app/lg.php sync --selected
```

## 测试

```bash
docker build -f Dockerfile.lite -t local/lg-lite:dev .
docker run --rm --tmpfs /data -v "$PWD/tests:/t:ro" local/lg-lite:dev sh -c 'php /app/init-state.php && php /t/run.php'
```

许可证见 LICENSE.md（MPL-2.0），php-jwt 为 BSD-3-Clause。
