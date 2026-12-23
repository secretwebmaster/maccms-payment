<?php

namespace app\common\extend\pay;

/** MacCMS V10 payment extension starter, example: classic XxPay-style protocol. */
class Wnpay
{
    public $name = '文尼支付';
    public $ver = '4.1.0';
    public $gateway = 'wnpay';
    protected $config;

    public function __construct()
    {
        $this->config = $GLOBALS['config']['pay'][$this->gateway] ?? [];
        $name = trim((string) ($this->config['display_name'] ?? ''));
        if ($name !== '') {
            $this->name = $name;
        }
    }

    public static function isConfigured(array $config): bool
    {
        return (string) ($config['enabled'] ?? '') === '1'
            && self::isCallbackConfigured($config) && self::getPayTypes($config) !== [];
    }

    /** Public frontend options: only configured, enabled product IDs and display labels. */
    public static function getPayTypes(array $config): array
    {
        if (!array_key_exists('products', $config)) {
            $legacy = trim((string) ($config['product_id'] ?? ''));
            return preg_match('/^[A-Za-z0-9_-]{1,24}$/D', $legacy)
                ? [['value' => $legacy, 'label' => '默认通道']] : [];
        }
        if (!is_string($config['products'])) {
            return [];
        }
        $types = [];
        $seen = [];
        foreach (preg_split('/\r\n|\r|\n/', $config['products']) as $line) {
            $parts = array_map('trim', explode('|', $line, 3));
            if (count($parts) !== 3) {
                continue;
            }
            [$id, $label, $enabled] = $parts;
            if (!preg_match('/^[A-Za-z0-9_-]{1,24}$/D', $id) || $label === '' || strlen($label) > 240 || isset($seen[$id])) {
                continue;
            }
            $seen[$id] = true;
            if ($enabled === '1') {
                $types[] = ['value' => $id, 'label' => $label];
            }
        }
        return $types;
    }

    private static function isHttpsUrl(string $url): bool
    {
        $parts = parse_url($url);
        return filter_var($url, FILTER_VALIDATE_URL) !== false
            && is_array($parts) && ($parts['scheme'] ?? '') === 'https'
            && !empty($parts['host']) && !isset($parts['user']) && !isset($parts['pass']);
    }

    /** Use trusted database order values, never browser-supplied amounts. */
    public function submit($user, $order, $param, $return_only = false)
    {
        try {
            if (!self::isConfigured($this->config)) {
                throw new \RuntimeException('channel unavailable');
            }
            $orderCode = (string) ($order['order_code'] ?? '');
            if ($orderCode === '' || strlen($orderCode) > 30) {
                throw new \RuntimeException('invalid order code');
            }
            $site = trim((string) ($GLOBALS['config']['site']['site_url'] ?? ''));
            $base = 'https://' . rtrim(preg_replace('~^https?://~i', '', $site), '/');
            if (!self::isHttpsUrl($base)) {
                throw new \RuntimeException('invalid site URL');
            }
            $productId = $this->selectProduct($param);
            $this->reserveProduct($orderCode, $productId, (int) ($order['order_time'] ?? 0));
            $data = [
                'mchId' => $this->merchantId(),
                'productId' => $productId,
                'mchOrderNo' => $orderCode,
                'amount' => $this->amountInCents($order['order_price']),
                'currency' => 'cny',
                'notifyUrl' => $base . '/index.php/payment/notify/pay_type/' . $this->gateway,
                'returnUrl' => $base . '/index.php/user/orders',
                'subject' => $orderCode,
                'body' => $orderCode,
                'reqTime' => date('YmdHis'),
                'version' => '1.0',
            ];
            $data = $this->addApplicationId($data);
            $response = $this->request($this->config['endpoint'], $data);
            if ((string) ($response['retCode'] ?? '') !== '0') {
                $providerMessage = $response['retMsg'] ?? '';
                if (is_string($providerMessage) && strpos($providerMessage, '商户没有该产品的支付通道') !== false) {
                    throw new \RuntimeException('provider product unavailable');
                }
                throw new \RuntimeException('create rejected');
            }
            // Some classic gateways document an unsigned create response; transport is HTTPS.
            // If a signature is present it must verify. Payment confirmation always requires a signature.
            if (array_key_exists('sign', $response) && !$this->verifySignature($response)) {
                throw new \RuntimeException('create signature invalid');
            }
            $url = $response['payUrl'] ?? '';
            if (!is_string($url) || !self::isHttpsUrl($url)) {
                throw new \RuntimeException('invalid checkout URL');
            }
            if ($return_only) {
                return '<script>location.href=' . json_encode($url, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) . ';</script>';
            }
            mac_redirect($url);
        } catch (\Throwable $e) {
            $this->audit('create failed');
            $message = '支付暂时无法开始，请返回订单页重试。';
            if ($e->getMessage() === 'order product already selected') {
                $message = '该订单已有指定支付通道。如需更换，请重新建立充值订单。';
            } elseif ($e->getMessage() === 'provider product unavailable') {
                $message = '该支付通道暂未开通，请使用其他支付方式重新充值。';
            }
            if ($return_only) {
                return '<p>' . $message . '</p>';
            }
            echo $message;
        }
    }

    /** Public callback contains only gateway fields, never cookies or merged request input. */
    public function notify()
    {
        $method = $_SERVER['REQUEST_METHOD'] ?? '';
        $data = $method === 'POST' ? $_POST : ($method === 'GET' ? $_GET : []);
        if (($data['s'] ?? null) === '/payment/notify/pay_type/' . $this->gateway) {
            unset($data['s']); // ThinkPHP routing parameter, not part of the gateway signature.
        }
        echo $this->processNotification($data) ? 'success' : 'fail';
    }

    public function processNotification(array $data): bool
    {
        try {
            if (!self::isCallbackConfigured($this->config) || !$this->verifySignature($data)
                || (string) ($data['backType'] ?? '') !== '2') {
                return false;
            }
            $orderCode = (string) ($data['mchOrderNo'] ?? '');
            $order = $this->findOrder($orderCode);
            if (!$order || !$this->matchesPaidOrder($data, $order)) {
                return false;
            }
            $query = $this->queryOrder($orderCode);
            if (!$query || !$this->matchesPaidOrder($query, $order, true)
                || (string) ($query['payOrderId'] ?? '') !== (string) ($data['payOrderId'] ?? '')) {
                return false;
            }
            return $this->creditOrder($orderCode);
        } catch (\Throwable $e) {
            $this->audit('notification failed');
            return false;
        }
    }

    /** Server-side reconciliation for an existing MacCMS order; never creates a payment. */
    public function queryOrder(string $orderCode): ?array
    {
        $data = [
            'mchId' => $this->merchantId(),
            'mchOrderNo' => $orderCode,
            'executeNotify' => 'false',
            'reqTime' => date('YmdHis'),
            'version' => '1.0',
        ];
        $result = $this->request($this->config['query_endpoint'], $data);
        if ((string) ($result['retCode'] ?? '') !== '0' || !$this->verifySignature($result)) {
            return null;
        }
        return $result;
    }

    public function reconcileOrder(string $orderCode): bool
    {
        try {
            if (!self::isCallbackConfigured($this->config)) {
                return false;
            }
            $order = $this->findOrder($orderCode);
            $result = $order ? $this->queryOrder($orderCode) : null;
            return $result && $this->matchesPaidOrder($result, $order, true) && $this->creditOrder($orderCode);
        } catch (\Throwable $e) {
            $this->audit('reconciliation failed');
            return false;
        }
    }

    protected function matchesPaidOrder(array $data, array $order, bool $query = false): bool
    {
        $amount = (string) ($data['amount'] ?? '');
        $appId = trim((string) ($this->config['application_id'] ?? ''));
        return in_array((string) ($data['status'] ?? ''), ['2', '3'], true)
            && (string) ($data['mchId'] ?? '') === $this->merchantId()
            && (string) ($data['productId'] ?? '') !== ''
            && (string) ($data['productId'] ?? '') === $this->orderProduct((string) $order['order_code'], (int) ($order['order_time'] ?? 0))
            && ($appId === '' || (string) ($data['appId'] ?? '') === $appId)
            && (string) ($data['mchOrderNo'] ?? '') === (string) $order['order_code']
            && trim((string) ($data['payOrderId'] ?? '')) !== ''
            && preg_match('/^[0-9]+$/D', $amount)
            && ltrim($amount, '0') === (string) $this->amountInCents($order['order_price'])
            && (!$query || strtolower((string) ($data['currency'] ?? '')) === 'cny')
            && (!isset($data['currency']) || strtolower((string) $data['currency']) === 'cny');
    }

    /** Case-sensitive ASCII order; raw values, excluding empty strings/null and the signature. */
    public function sign(array $data): string
    {
        unset($data['sign']);
        ksort($data, SORT_STRING);
        $parts = [];
        foreach ($data as $key => $value) {
            if ($value === '' || $value === null) {
                continue;
            }
            if (!is_scalar($value)) {
                throw new \InvalidArgumentException('invalid signature value');
            }
            if (is_bool($value)) {
                $value = $value ? 'true' : 'false';
            }
            $parts[] = $key . '=' . $value;
        }
        $parts[] = 'key=' . trim((string) ($this->config['appkey'] ?? ''));
        return strtoupper(md5(implode('&', $parts)));
    }

    protected function verifySignature(array $data): bool
    {
        $received = $data['sign'] ?? '';
        return is_string($received) && preg_match('/^[A-F0-9]{32}$/D', $received)
            && hash_equals($this->sign($data), $received);
    }

    public function amountInCents($price): int
    {
        $price = (string) $price;
        if (!preg_match('/^([0-9]{1,8})(?:\.([0-9]{1,2}))?$/D', $price, $matches)) {
            throw new \InvalidArgumentException('invalid price');
        }
        $cents = (int) $matches[1] * 100 + (int) str_pad($matches[2] ?? '', 2, '0');
        if ($cents < 1 || $cents > 2147483647) {
            throw new \InvalidArgumentException('price out of range');
        }
        return $cents;
    }

    protected function request(string $endpoint, array $data): array
    {
        if (!self::isHttpsUrl($endpoint)) {
            throw new \RuntimeException('invalid endpoint');
        }
        $data['sign'] = $this->sign($data);
        $curl = curl_init($endpoint);
        curl_setopt_array($curl, [
            CURLOPT_POST => true,
            CURLOPT_POSTFIELDS => http_build_query($data, '', '&', PHP_QUERY_RFC3986),
            CURLOPT_HTTPHEADER => ['Content-Type: application/x-www-form-urlencoded', 'Accept: application/json'],
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_CONNECTTIMEOUT => 5,
            CURLOPT_TIMEOUT => 15,
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_SSL_VERIFYHOST => 2,
            CURLOPT_FOLLOWLOCATION => false,
        ]);
        $body = curl_exec($curl);
        $status = curl_getinfo($curl, CURLINFO_HTTP_CODE);
        curl_close($curl);
        $result = is_string($body) && $status === 200 ? json_decode($body, true) : null;
        if (!is_array($result)) {
            throw new \RuntimeException('invalid gateway response');
        }
        return $result;
    }

    protected function findOrder(string $orderCode): ?array
    {
        if ($orderCode === '' || strlen($orderCode) > 30) {
            return null;
        }
        $result = model('Order')->infoData(['order_code' => $orderCode]);
        return (int) ($result['code'] ?? 0) === 1 ? $result['info'] : null;
    }

    protected function creditOrder(string $orderCode): bool
    {
        $result = model('Order')->notify($orderCode, $this->gateway);
        return (int) ($result['code'] ?? 0) === 1;
    }

    protected function audit(string $event): void
    {
        \think\Log::error($this->gateway . ': ' . $event);
    }

    private function merchantId(): string
    {
        return trim((string) ($this->config['appid'] ?? ''));
    }

    private function selectProduct(array $param): string
    {
        $products = array_column(self::getPayTypes($this->config), 'value');
        $selected = $param['paytype'] ?? '';
        if ($selected === '' && count($products) === 1) {
            return $products[0];
        }
        if (!is_scalar($selected) || !in_array((string) $selected, $products, true)) {
            throw new \RuntimeException('invalid payment product');
        }
        return (string) $selected;
    }

    /** Persist the selection before contacting the provider. The unique order key resolves concurrent submits. */
    protected function reserveProduct(string $orderCode, string $productId, int $orderTime = 0): void
    {
        $table = $this->gateway . '_order_product';
        $existing = \think\Db::name($table)->where('order_code', $orderCode)->value('product_id');
        if ($existing === null || $existing === false) {
            $legacy = $this->legacyProduct($orderTime);
            if ((int) ($this->config['legacy_cutoff'] ?? 0) > 0 && $legacy !== '' && $legacy !== $productId) {
                throw new \RuntimeException('order product already selected');
            }
            try {
                $inserted = \think\Db::name($table)->insert(['order_code' => $orderCode, 'product_id' => $productId]);
                if ((int) $inserted !== 1) {
                    throw new \RuntimeException('order product storage failed');
                }
                return;
            } catch (\Throwable $error) {
                $existing = \think\Db::name($table)->where('order_code', $orderCode)->value('product_id');
                if ($existing === null || $existing === false) {
                    throw $error;
                }
            }
        }
        if ((string) $existing !== $productId) {
            throw new \RuntimeException('order product already selected');
        }
    }

    protected function orderProduct(string $orderCode, int $orderTime = 0): string
    {
        $stored = \think\Db::name($this->gateway . '_order_product')->where('order_code', $orderCode)->value('product_id');
        // Existing orders created before the multi-product upgrade used the legacy product ID.
        return $stored === null || $stored === false
            ? $this->legacyProduct($orderTime) : (string) $stored;
    }

    private function legacyProduct(int $orderTime): string
    {
        $cutoff = (int) ($this->config['legacy_cutoff'] ?? 0);
        if ($cutoff > 0 && $orderTime > $cutoff) {
            return '';
        }
        return trim((string) ($this->config['product_id'] ?? ''));
    }

    private function addApplicationId(array $data): array
    {
        $applicationId = trim((string) ($this->config['application_id'] ?? ''));
        if ($applicationId !== '') {
            $data['appId'] = $applicationId;
        }
        return $data;
    }

    public static function isCallbackConfigured(array $config): bool
    {
        // Disabled or removed products still accept valid callbacks for existing orders.
        return trim((string) ($config['appid'] ?? '')) !== ''
            && trim((string) ($config['appkey'] ?? '')) !== ''
            && self::isHttpsUrl(trim((string) ($config['endpoint'] ?? '')))
            && self::isHttpsUrl(trim((string) ($config['query_endpoint'] ?? '')));
    }
}
