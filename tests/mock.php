<?php
require __DIR__ . '/../Wnpay.php';

use app\common\extend\pay\Wnpay;

class MockPay extends Wnpay
{
    public $requests = [];
    public $credits = 0;
    public $queryResult = [];
    public $createResult = [];
    protected function request(string $endpoint, array $data): array
    {
        $this->requests[] = [$endpoint, $data];
        return strpos($endpoint, '/query_order') !== false ? $this->queryResult : $this->createResult;
    }
    protected function findOrder(string $orderCode): ?array
    {
        return $orderCode === 'MOCK-1' ? ['order_code' => $orderCode, 'order_price' => '12.34'] : null;
    }
    protected function creditOrder(string $orderCode): bool
    {
        $this->credits++;
        return true;
    }
    protected function audit(string $event): void {}
}

function check($condition, $name) {
    if (!$condition) {
        throw new RuntimeException('FAIL ' . $name);
    }
    echo 'PASS ' . $name . PHP_EOL;
}
function signed(array $data, Wnpay $pay): array {
    $data['sign'] = $pay->sign($data);
    return $data;
}
$GLOBALS['config'] = ['site' => ['site_url' => 'example.invalid'], 'pay' => ['wnpay' => [
    'enabled' => '1', 'appid' => 'merchant-test', 'appkey' => 'test-secret', 'product_id' => '8122',
    'endpoint' => 'https://gateway.invalid/api/pay/create_order', 'query_endpoint' => 'https://gateway.invalid/api/pay/query_order',
]]];
$pay = new MockPay();
$cfg = $GLOBALS['config']['pay']['wnpay'];
check(Wnpay::isConfigured($cfg), 'ready');
$cfg['enabled'] = '0';
check(!Wnpay::isConfigured($cfg) && Wnpay::isCallbackConfigured($cfg), 'disabled checkout still accepts outstanding callbacks');
check($pay->amountInCents('12.34') === 1234 && $pay->amountInCents('0.01') === 1, 'integer cents');
check($pay->sign(['z' => 'a & b', 'A' => 0, 'empty' => '', 'flag' => false]) === strtoupper(md5('A=0&flag=false&z=a & b&key=test-secret')), 'raw ASCII signing, zeros and false');
$pay->createResult = ['retCode' => '0', 'payUrl' => 'https://checkout.invalid/?id=123&x=1'];
$html = $pay->submit([], ['order_code' => 'MOCK-1', 'order_price' => '12.34'], ['amount' => 1], true);
check(strpos($html, 'location.href') !== false && $pay->requests[0][1]['amount'] === 1234 && $pay->requests[0][1]['productId'] === '8122', 'checkout trusts DB price and configured product');
$pay->createResult['payUrl'] = 'javascript:alert(1)';
check(strpos($pay->submit([], ['order_code' => 'MOCK-1', 'order_price' => '12.34'], [], true), 'location.href') === false, 'reject executable checkout URL');
$base = ['mchId' => 'merchant-test', 'mchOrderNo' => 'MOCK-1', 'payOrderId' => 'GATEWAY-1', 'productId' => '8122', 'status' => '2', 'amount' => 1234];
$pay->queryResult = signed($base + ['currency' => 'cny', 'retCode' => '0'], $pay);
$callback = signed($base + ['backType' => '2', 'income' => 1200, 'futureField' => 'value'], $pay);
check($pay->processNotification($callback) && $pay->credits === 1, 'valid callback and signed query');
foreach (['amount' => 1, 'status' => '1', 'mchId' => 'other', 'productId' => '9999', 'backType' => '1', 'mchOrderNo' => 'OTHER'] as $field => $value) {
    $bad = $callback; $bad[$field] = $value;
    check(!$pay->processNotification(signed($bad, $pay)), 'reject ' . $field);
}
$bad = $callback; $bad['sign'] = str_repeat('A', 32);
check(!$pay->processNotification($bad), 'reject invalid signature');
$pay->queryResult = signed(array_merge($base, ['currency' => 'cny', 'retCode' => '0', 'payOrderId' => 'OTHER']), $pay);
check(!$pay->processNotification($callback), 'reject mismatched gateway order');
$pay->queryResult = signed(array_merge($base, ['currency' => 'cny', 'retCode' => '0', 'status' => '3']), $pay);
check($pay->reconcileOrder('MOCK-1') && $pay->credits === 2, 'status 3 reconciliation');
