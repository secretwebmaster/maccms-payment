# MacCMS V10 支付扩充 Starter v4

用于新版 MacCMS V10 的独立支付扩充。示例实现旧版 XxPay 风格协议（统一下单、支付通知、订单查询），新增网关时按供应商规格调整请求、验签和状态判断。

## 生成与安装

需要 PHP 7.2+（本版在 PHP 8.3 验证）。在 PowerShell 中运行：

```powershell
./New-PaymentExtension.ps1 -Gateway mypay -DisplayName '我的支付' -OutputDirectory ./build/mypay
```

- `Mypay.php` → `application/common/extend/pay/Mypay.php`
- `mypay.html` → 新版 `application/admin/view_new/extend/pay/mypay.html`（旧版为 `application/admin/view/extend/pay/`）。
- 网关 ID 使用 2–10 位小写字母及数字，与文件名、配置键和回调路径一致。
- 新版后台会自动枚举支付扩充类及设置表单。前台模板使用 `Payment::payMethodsForConfig()` 枚举可用支付通道。
- 新版核心若尚未支持可选的扩充自检，请按下节接入；现有内置通道继续使用现有判断。

## 新版核心契约

类提供 `submit($user, $order, $param, $return_only = false)`、`notify()`、静态 `isConfigured(array $config)` 和 `isCallbackConfigured(array $config)`。`submit` 的传统页面模式直接跳转，API 模式返回兼容的 HTML 字符串。`appid` 是 MacCMS 通用入口检查的商户号，平台可选应用 ID 独立保存为 `application_id`。

在 `application/api/controller/Payment.php` 的 `isPayChannelReady()` 增加第三个可选参数 `$callback = false`，保留已有通道 case，将 `default` 改为：

```php
if (preg_match('/^[a-z][a-z0-9]{1,9}$/D', $key)) {
    $class = 'app\\common\\extend\\pay\\' . ucfirst($key);
    if (is_callable([$class, 'isConfigured'])) {
        return $callback && is_callable([$class, 'isCallbackConfigured'])
            ? $class::isCallbackConfigured($cfg)
            : $class::isConfigured($cfg);
    }
}
return $t($cfg['appid'] ?? '') !== '';
```

`application/index/controller/Payment.php` 与 `application/api/controller/Payment.php` 的通知入口调用 `isPayChannelReady($pay_type, $cfg, true)`。这使关闭新订单后仍可接收未完成订单的有效回调。传统及 API 下单入口可继续使用现有 appid 检查，扩充 `submit()` 本身会再次检查完整配置和启用状态。

## 后台设置

系统 → 对接设置 → 在线支付。填入 HTTPS 下单和查单完整接口、商户号、商户密钥、支付产品 ID（供应商提供），应用 ID 按需填写。确认资料后开启通道。

- 金额使用数据库订单价格，精确转换为人民币分。
- 签名按供应商规格，以原始字段 ASCII 排序、保留零值、MD5 大写。查询和回调必须验签，允许扩展字段参与签名。下单返回如供应商明确采用无签名格式，只接受 HTTPS；若有签名必须验证。
- 下单读取 `payUrl` 的 HTTPS 地址，禁止执行供应商返回的 HTML、脚本和非 HTTPS 跳转。
- 回调与主动查单核对商户、产品、订单、金额、状态及网关单号。只有后台通知且查单成功才调用 MacCMS `Order::notify()`。数据库事务和并发幂等由新版 MacCMS 负责。
- `reconcileOrder($orderCode)` 可供受控对账任务补查既有订单；没有注册公开查单路由或自动任务。
- 日志仅记录失败事件，不输出原始签名串、密钥或用户资料。

## 测试

```sh
php -l Wnpay.php
php tests/mock.php
```

测试只采用模拟数据及传输，不连接支付服务。适配其他协议时需同步修改测试、确认真机回调访问及供应商实际的返回签名格式、金额单位和状态码。最终支付验收由授权的商户进行。

## 更新记录

- v4.0.0：新版目录、动态扩充自检契约、API 提交模式、签名及查单、回调安全校验、独立生成器、模拟测试。
- v3.0.0：旧版通用支付模板（历史提交）。
