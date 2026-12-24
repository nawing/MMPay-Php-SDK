<?php
// Offline tests: php test_unit.php
require 'vendor/autoload.php';

use MMPay\MMPay;

function check($name, $actual, $expected) {
    if ($actual !== $expected) {
        echo "FAIL $name: " . var_export($actual, true) . "\n";
        exit(1);
    }
    echo "ok   $name\n";
}

$options = ['appId' => 'MM1', 'publishableKey' => 'pk_test_1', 'secretKey' => 'sk_test_secret', 'apiBaseUrl' => 'http://127.0.0.1:1'];
$sdk = new MMPay($options);
$sign = function ($payload) { return hash_hmac('sha256', "1.$payload", 'sk_test_secret'); };

$stringify = new ReflectionMethod($sdk, 'jsonStringify');
if (PHP_VERSION_ID < 80100) { $stringify->setAccessible(true); }
check('body matches JSON.stringify',
    $stringify->invoke($sdk, ['amount' => 5000.0, 'half' => 1500.5, 'customMessage' => "မြန်မာ & <b> /\u{2028}"]),
    "{\"amount\":5000,\"half\":1500.5,\"customMessage\":\"မြန်မာ & <b> /\u{2028}\"}");

$events = [];
$sdk->onTxSuccess(function ($tx) use (&$events) { $events[] = 'success ' . $tx['orderId']; })
    ->onHeartbeat(function ($tx) use (&$events) { $events[] = 'heartbeat ' . $tx['orderId']; })
    ->on('error', function ($e) use (&$events) { $events[] = $e->getMessage(); });
$paid = '{"orderId":"A","status":"SUCCESS","condition":"PRISTINE"}';
$touched = str_replace('PRISTINE', 'TOUCHED', $paid);
$sdk->listen($paid, '1', $sign($paid))->listen($touched, '1', $sign($touched))->listen($paid, '1', 'wrong');
check('listen emits only verified events', $events, ['success A', 'heartbeat A', 'Signature verification failed']);

$query = ['mmpay_mode' => 'subscribe', 'mmpay_verify_token' => 'my-verify-token', 'mmpay_challenge' => 'abc123'];
check('verifyWebhook returns the challenge', $sdk->verifyWebhook($query, 'my-verify-token'), 'abc123');
foreach ([[], ['mmpay_mode' => 'x'] + $query, ['mmpay_verify_token' => 'wrong'] + $query, ['mmpay_verify_token' => ['a']] + $query, ['mmpay_challenge' => ''] + $query] as $bad) {
    check('verifyWebhook rejects', $sdk->verifyWebhook($bad, 'my-verify-token'), null);
}
try { $sdk->verifyWebhook($query, ''); check('empty token throws', false, true); } catch (\InvalidArgumentException $e) { check('empty token throws', true, true); }

// A server that is down must raise \Exception, not a fatal error
try { $sdk->get(['orderId' => 'A']); check('connection error throws', false, true); } catch (\Exception $e) { check('connection error throws', true, true); }

// The API's error answer must reach the caller
$answer = new \GuzzleHttp\Psr7\Response(403, [], '{"mmpayErrorCode":"KA0003"}');
$client = new \GuzzleHttp\Client(['handler' => \GuzzleHttp\HandlerStack::create(new \GuzzleHttp\Handler\MockHandler([$answer]))]);
$property = new ReflectionProperty($sdk, 'client');
if (PHP_VERSION_ID < 80100) { $property->setAccessible(true); }
$property->setValue($sdk, $client);
try { $sdk->get(['orderId' => 'A']); check('API error throws', false, true); } catch (\Exception $e) { check('API error throws', strpos($e->getMessage(), 'Details: {"mmpayErrorCode":"KA0003"}') !== false, true); }
