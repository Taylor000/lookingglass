<?php
// 样例。真实配置放在项目目录的 config.php，由 scripts/lgctl install 生成，不进 Git。
const LG_ROLE = 'node';                         // controller 或 node
const LG_ORIGIN = 'https://lg.example.com';     // 主站完整来源

// 仅节点
const LG_NODE_ID = 'n-example';
const LG_NODE_NAME = '示例节点';
const LG_SPEED_ENABLED = false;
const LG_LIMITS = ['billing_day' => 1];
const LG_ISP_TARGETS = ['telecom' => null, 'unicom' => null, 'mobile' => null];

// 仅主站
// const LG_KOMARI_URL = 'https://status.example.com';
// const LG_KOMARI_PATH = '/api/nodes';
// const LG_KOMARI_SOURCE = 'status.example.com';
// const LG_OPS_IPS = [];
