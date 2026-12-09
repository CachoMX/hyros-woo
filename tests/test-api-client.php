<?php
/**
 * Tests for the real Hyros_API client against a fake HTTP layer: the URLs it
 * builds, how it pages through GET /sales, how it classifies failures and how
 * it validates a key. Run with: php tests/test-api-client.php
 *
 * No PHPUnit: the plugin has no test dependencies and this must stay runnable
 * from a bare PHP CLI.
 */

define('ABSPATH', __DIR__);
define('HYROS_WOO_API_BASE', 'https://api.hyros.com/v1/api/v1.0');

// ------------------------------------------------------------- WordPress fakes

function __($text, $domain = null) { return $text; }
function wp_json_encode($data) { return json_encode($data); }

class WP_Error {
    public function __construct(private string $message) {}
    public function get_error_message(): string { return $this->message; }
}
function is_wp_error($thing): bool { return $thing instanceof WP_Error; }

/** Queue of responses to hand out, and the requests that were made. */
$GLOBALS['http_queue']    = [];
$GLOBALS['http_requests'] = [];

function http_response(int $code, $body = [], array $headers = []): array {
    return ['response' => ['code' => $code], 'body' => is_string($body) ? $body : json_encode($body), 'headers' => $headers];
}
function http_expect(...$responses): void {
    $GLOBALS['http_queue']    = $responses;
    $GLOBALS['http_requests'] = [];
}
function http_fake(string $url, array $args) {
    $GLOBALS['http_requests'][] = ['method' => $args['method'], 'url' => $url];
    return array_shift($GLOBALS['http_queue']) ?? http_response(200, ['result' => 'OK', 'request_id' => 'req']);
}
function wp_remote_get($url, $args = []) { return http_fake($url, $args); }
function wp_remote_request($url, $args = []) { return http_fake($url, $args); }
function wp_remote_retrieve_response_code($response) { return $response['response']['code'] ?? 0; }
function wp_remote_retrieve_body($response) { return $response['body'] ?? ''; }
function wp_remote_retrieve_header($response, $header) { return $response['headers'][$header] ?? ''; }

/** Path and query of the n-th request, without the API base. */
function requested(int $index = 0): string {
    return str_replace(HYROS_WOO_API_BASE, '', $GLOBALS['http_requests'][$index]['url'] ?? '');
}

require_once __DIR__ . '/../includes/class-hyros-api.php';

// -------------------------------------------------------------------- harness

$failures = 0;
function check(string $label, $expected, $actual): void {
    global $failures;
    $ok = $expected === $actual;
    if (!$ok) { $failures++; }
    printf("  %s %-62s expected=%-30s actual=%s\n",
        $ok ? 'PASS' : 'FAIL', $label,
        var_export($expected, true), var_export($actual, true));
}

$api = new Hyros_API('test-key');

// ------------------------- refund URLs and amount formatting

echo "\nOrder-level refund — DELETE /orders/{id}?refundedAmount=\n";

http_expect();
$api->send_refund('1001', 5.5);
check('method is DELETE', 'DELETE', $GLOBALS['http_requests'][0]['method']);
check('amount uses a dot and no padding', '/orders/1001?refundedAmount=5.5', requested());

http_expect();
$api->send_refund('1001', 0.1 + 0.2);
check('float noise is not sent', '/orders/1001?refundedAmount=0.3', requested());

http_expect();
$api->send_refund('1001', 1234.50);
check('no thousands separator', '/orders/1001?refundedAmount=1234.5', requested());

http_expect();
$api->send_refund('1001', 20.0);
check('whole amounts have no decimals', '/orders/1001?refundedAmount=20', requested());

http_expect();
$api->send_refund('1001');
check('no amount, no query string', '/orders/1001', requested());

echo "\nSale-level refund — PUT /sales\n";

http_expect();
$api->refund_sales(['sle-1'], 3.0, '2026-08-20T10:00:00+00:00');
check('method is PUT', 'PUT', $GLOBALS['http_requests'][0]['method']);
check(
    'ids, flag, amount and an encoded date',
    '/sales?ids=sle-1&isRefunded=true&refundedAmount=3&refundedDate=2026-08-20T10%3A00%3A00%2B00%3A00',
    requested()
);

http_expect();
$result = $api->refund_sales([]);
check('no sale ids: fails without calling Hyros', [false, 0], [$result['success'], count($GLOBALS['http_requests'])]);

// ------------------------- GET /sales pagination

echo "\nGET /sales follows nextPageId\n";

http_expect(
    http_response(200, ['result' => [['id' => 'a']], 'nextPageId' => 'p2']),
    http_response(200, ['result' => [['id' => 'b']]])
);
$result = $api->get_sales_for_email('buyer+tag@example.com');
check('succeeds', true, $result['success']);
check('sales from both pages are returned', ['a', 'b'], array_column($result['sales'], 'id'));
check('two requests were made', 2, count($GLOBALS['http_requests']));
check('first page: encoded email and the maximum page size', '/sales?emails=buyer%2Btag%40example.com&pageSize=250', requested(0));
check('second page repeats the filter and adds pageId', '/sales?emails=buyer%2Btag%40example.com&pageSize=250&pageId=p2', requested(1));

echo "\nA page fails part-way through\n";

http_expect(
    http_response(200, ['result' => [['id' => 'a']], 'nextPageId' => 'p2']),
    http_response(503, ['result' => 'ERROR', 'message' => ['Service Unavailable']])
);
$result = $api->get_sales_for_email('buyer@example.com');
check('the lookup fails as a whole', false, $result['success']);
check('no partial list is returned', [], $result['sales']);
check('flagged retryable', true, $result['retryable']);

echo "\nA lead with endless pages\n";

http_expect(...array_fill(0, 30, http_response(200, ['result' => [['id' => 'x']], 'nextPageId' => 'more'])));
$result = $api->get_sales_for_email('buyer@example.com');
check('stops after 10 pages', 10, count($GLOBALS['http_requests']));
check('still succeeds with what it has', true, $result['success']);

// ------------------------- failure classification

echo "\nFailure classification\n";

http_expect(http_response(429, ['result' => 'ERROR', 'message' => ['You have reached the limit']], ['retry-after' => '7']));
$result = $api->send_refund('1001', 5.0);
check('429 is retryable', true, $result['retryable']);
check('Retry-After is passed on', 7, $result['retry_after']);
check('the API message is the error', 'You have reached the limit', $result['error']);

http_expect(http_response(400, ['result' => 'ERROR', 'message' => ['There is no order matching the requested orderId']]));
$result = $api->send_refund('1001', 5.0);
check('400 is not retryable', false, $result['retryable']);

http_expect(new WP_Error('cURL error 28: Operation timed out'));
$result = $api->send_refund('1001', 5.0);
check('a transport error is retryable', true, $result['retryable']);
check('and carries the transport message', 'cURL error 28: Operation timed out', $result['error']);

// ------------------------- key validation

echo "\nKey validation — 401 means a bad key, 403 only a missing role\n";

http_expect(http_response(200, ['result' => []]));
check('200: valid', true, Hyros_API::validate_key('k'));
http_expect(http_response(403, 'Forbidden, missing api key roles: Get Leads'));
check('403: valid key without the Get Leads role', true, Hyros_API::validate_key('k'));
http_expect(http_response(401, ['result' => 'ERROR']));
check('401: invalid', false, Hyros_API::validate_key('k'));
http_expect(new WP_Error('could not resolve host'));
check('transport error: not validated', false, Hyros_API::validate_key('k'));
http_expect();
check('empty key: invalid without calling Hyros', [false, 0], [Hyros_API::validate_key(''), count($GLOBALS['http_requests'])]);

// ------------------------- response parsing

echo "\nResponse parsing\n";

http_expect(http_response(200, ['result' => 'OK', 'request_id' => 'abc', 'message' => [['unexpected'], 'external_order_id: 77']]));
$result = $api->send_order(['items' => [['name' => 'x', 'price' => 1]], 'email' => 'buyer@example.com']);
check('a non-string message entry is ignored, not fatal', '77', $result['hyros_id']);
check('request id is read', 'abc', $result['request_id']);

echo "\n" . ($failures === 0 ? "All checks passed.\n" : "$failures check(s) failed.\n");
exit($failures === 0 ? 0 : 1);
