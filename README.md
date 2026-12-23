# MacCMS V10 支付扩充 Starter v4.1

用于新版 MacCMS V10 的独立支付扩充。示例实现旧版 XxPay 风格协议（统一下单、支付通知、订单查询），新增网关时按供应商规格调整请求、验签和状态判断。

## 生成与安装

需要 PHP 7.2+（本版在 PHP 8.3 验证）。在 PowerShell 中运行：

```powershell
./New-PaymentExtension.ps1 -Gateway mypay -DisplayName '我的支付' -OutputDirectory ./build/mypay
```

- `Mypay.php` → `application/common/extend/pay/Mypay.php`
- `install.sql` → 在安装或升级扩充前导入 MacCMS 使用的数据库，将 `mac_` 替换为实际表前缀。它只创建扩充自己的订单通道记录表。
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

## 模板动态支付子选项

扩充可以实现 `public static function getPayTypes(array $config): array`，返回 `[['value' => '产品ID', 'label' => '前台名称']]`，仅包含已启用选项。模板沿用核心方法 `Payment::payMethodsForConfig()`，再按通道类是否实现 `getPayTypes` 补充 `paytypes`。现有没有此方法的支付扩充继续使用核心提供的子选项。

```php
$methods = \app\api\controller\Payment::payMethodsForConfig($payConfig);
foreach ($methods as &$method) {
    $key = (string) $method['key'];
    if (!preg_match('/^[a-z][a-z0-9]{1,9}$/D', $key)) continue;
    $class = 'app\\common\\extend\\pay\\' . ucfirst($key);
    if (is_callable([$class, 'getPayTypes'])) {
        $cfg = $payConfig[$key] ?? [];
        $method['paytypes'] = $class::getPayTypes($cfg);
        $method['enabled'] = !empty($method['paytypes']) &&
            (!is_callable([$class, 'isConfigured']) || $class::isConfigured($cfg)) ? 1 : 0;
    }
}
unset($method);
```

支付页面提交 `payment`（扩充 ID）与 `paytype`（产品 ID）。扩充以内建白名单重新校验 `paytype`，不会信任浏览器显示名称。无需为每一家供应商修改模板。

## 后台设置

系统 → 对接设置 → 在线支付。填入 HTTPS 下单和查单完整接口、商户号、商户密钥、支付产品列表（供应商提供的 ID、前台显示名称、启用状态），应用 ID 按需填写。可以在后台添加、删除、调整顺序和启停通道；第一项为前台默认值。确认资料后开启通道。

从单一产品升级时保留原 `product_id` 值供历史订单回调使用，并在升级部署时将 `legacy_cutoff` 设为当时的 Unix 时间戳。后台首次保存亦会补入缺失的旧通道切换时间。新订单的产品 ID 在下单前存入扩充专用表，后续回调和查单读取该快照，因此即使停用或删除通道，历史付款仍可确认。已有支付平台订单不能切换产品，重新选择时需要新订单。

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

- v4.1.0：可维护多产品、模板动态选项接口、独立订单产品表及历史回调相容。
- v4.0.0：新版目录、动态扩充自检契约、API 提交模式、签名及查单、回调安全校验、独立生成器、模拟测试。
- v3.0.0：旧版通用支付模板（历史提交）。
