<?php
/**
 * Dependency-free tests. Run: php tests/php/run.php
 */

require __DIR__ . '/../../modules/gateways/zeffy/lib/ProductLinks.php';
require __DIR__ . '/../../modules/gateways/zeffy/lib/Matcher.php';
require __DIR__ . '/../../modules/gateways/zeffy/lib/ZeffyClient.php';

use ZeffyWhmcs\Matcher;
use ZeffyWhmcs\ProductLinks;
use ZeffyWhmcs\ZeffyClient;

$failures = 0;
$count = 0;
function check(string $name, bool $ok): void
{
    global $failures, $count;
    $count++;
    if (!$ok) {
        $failures++;
    }
    echo ($ok ? 'PASS ' : 'FAIL ') . $name . PHP_EOL;
}

function pay(string $id, int $cents, string $email, int $created, string $status = 'succeeded', string $campaign = 'c1'): array
{
    return ['id' => $id, 'amount' => $cents, 'buyer' => ['email' => $email], 'created' => $created, 'status' => $status, 'campaign_id' => $campaign];
}

$clients = ['a@x.org' => [10], 'shared@x.org' => [11, 12]];
$unpaid = [10 => [
    ['id' => 502, 'balance' => 35.00, 'duedate' => '2027-01-01'],
    ['id' => 501, 'balance' => 35.00, 'duedate' => '2026-12-01'],
    ['id' => 503, 'balance' => 350.00, 'duedate' => '2027-02-01'],
]];

// Oldest matching invoice first; email match is case-insensitive.
$d = Matcher::decide([pay('p1', 3500, 'A@X.org', 100)], $clients, $unpaid, []);
check('pays oldest matching invoice', $d[0]['action'] === Matcher::APPLY && $d[0]['invoice_id'] === 501);

// Two payments in one run take two different invoices.
$d = Matcher::decide([pay('p2', 3500, 'a@x.org', 200), pay('p1', 3500, 'a@x.org', 100)], $clients, $unpaid, []);
$byId = array_column($d, 'invoice_id', 'payment_id');
check('two payments take two invoices', $byId['p1'] === 501 && $byId['p2'] === 502);

// Amount must match the balance.
$d = Matcher::decide([pay('p3', 3000, 'a@x.org', 100)], $clients, $unpaid, []);
check('wrong amount is not applied', $d[0]['action'] === Matcher::NO_INVOICE);

$d = Matcher::decide([pay('p4', 35000, 'a@x.org', 100)], $clients, $unpaid, []);
check('yearly amount matches yearly invoice', $d[0]['action'] === Matcher::APPLY && $d[0]['invoice_id'] === 503);

// Never apply a Zeffy payment twice.
$d = Matcher::decide([pay('p1', 3500, 'a@x.org', 100)], $clients, $unpaid, ['p1' => true]);
check('already applied is skipped', $d[0]['action'] === Matcher::ALREADY_APPLIED);

// Failed payments and other campaigns are ignored.
$d = Matcher::decide([pay('p5', 3500, 'a@x.org', 100, 'failed')], $clients, $unpaid, []);
check('failed payment is skipped', $d[0]['action'] === Matcher::NOT_SUCCEEDED);
$d = Matcher::decide([pay('p6', 3500, 'a@x.org', 100, 'succeeded', 'other')], $clients, $unpaid, [], ['c1']);
check('other campaign is skipped', $d[0]['action'] === Matcher::OTHER_CAMPAIGN);

// Unknown or shared email needs a person.
$d = Matcher::decide([pay('p7', 3500, 'nobody@x.org', 100)], $clients, $unpaid, []);
check('unknown email needs review', $d[0]['action'] === Matcher::NO_CLIENT);
$d = Matcher::decide([pay('p8', 3500, 'shared@x.org', 100)], $clients, $unpaid, []);
check('email on two clients needs review', $d[0]['action'] === Matcher::MANY_CLIENTS);

// Client pagination follows next_cursor and sends the Bearer key.
$calls = [];
$transport = function (string $url, array $headers) use (&$calls) {
    $calls[] = [$url, $headers];
    if (strpos($url, 'starting_after=cur1') === false) {
        return [200, json_encode(['data' => [['id' => 'a']], 'has_more' => true, 'next_cursor' => 'cur1'])];
    }
    return [200, json_encode(['data' => [['id' => 'b']], 'has_more' => false])];
};
$rows = (new ZeffyClient('k', 'https://api.example', $transport))->paymentsSince(1000);
check('client follows pagination', array_column($rows, 'id') === ['a', 'b'] && count($calls) === 2);
check('client sends bearer key', in_array('Authorization: Bearer k', $calls[0][1], true));
check('client filters by created', strpos($calls[0][0], 'created%5Bgte%5D=1000') !== false);

$threw = false;
try {
    (new ZeffyClient('bad', 'https://api.example', fn () => [401, '']))->paymentsSince(0);
} catch (RuntimeException $e) {
    $threw = strpos($e->getMessage(), '401') !== false;
}
check('401 gives a clear error', $threw);


// ---- Product links ----
$links = ProductLinks::parse("# comment\n101 | Legacy - Website Hosting (Monthly) | https://www.zeffy.com/en-US/ticketing/host\n101 | Legacy - Website Hosting (Yearly)\n202 | rate_social | https://www.zeffy.com/en-US/ticketing/social\nbad line\n303 | x | http://evil.example/");
check('links parse rates and urls', $links->pidsByRate['legacy - website hosting (monthly)'] === [101] && $links->urlByPid[202] === 'https://www.zeffy.com/en-US/ticketing/social');
check('links report bad lines and non-Zeffy urls', count($links->errors) === 2 && !isset($links->urlByPid[303]));
check('rate title match ignores case and spacing', $links->pidsForItems([['rate_title' => 'LEGACY -  Website Hosting (Yearly)']]) === [101]);
check('rate id match', $links->pidsForItems([['rate_id' => 'rate_social']]) === [202]);

function itm(string $id, int $cents, string $rateTitle = '', string $rateId = ''): array
{
    return ['id' => $id, 'amount' => $cents, 'rate_title' => $rateTitle, 'rate_id' => $rateId];
}
$lunpaid = [10 => [
    ['id' => 601, 'balance' => 100.00, 'duedate' => '2026-12-11', 'pids' => [202]],     // social media
    ['id' => 602, 'balance' => 100.00, 'duedate' => '2026-12-01', 'pids' => [999]],     // unlinked product, same amount, older
    ['id' => 603, 'balance' => 35.00, 'duedate' => '2026-12-15', 'pids' => [101]],      // hosting
]];
$p = pay('q1', 10000, 'a@x.org', 100) + ['items' => [itm('i1', 10000, '', 'rate_social')]];
$d = Matcher::decide([$p], $clients, $lunpaid, [], [], $links);
check('linked rate pays its product, skipping an older same-amount invoice', $d[0]['action'] === Matcher::APPLY && $d[0]['invoice_id'] === 601);

$p = pay('q2', 10000, 'a@x.org', 100) + ['items' => [itm('i1', 10000, 'Some other rate')]];
$d = Matcher::decide([$p], $clients, $lunpaid, [], [], $links);
check('unlinked rate pays only an unlinked invoice', $d[0]['action'] === Matcher::APPLY && $d[0]['invoice_id'] === 602);

$p = pay('q3', 3500, 'a@x.org', 100) + ['items' => [itm('i1', 3500, '', 'rate_social')]];
$d = Matcher::decide([$p], $clients, $lunpaid, [], [], $links);
check('right amount, wrong product is flagged', $d[0]['action'] === Matcher::PRODUCT_MISMATCH);

$p = pay('q4', 13500, 'a@x.org', 100) + ['items' => [itm('h', 3500, 'Legacy - Website Hosting (Monthly)'), itm('s', 10000, '', 'rate_social')]];
$d = Matcher::decide([$p], $clients, $lunpaid, [], [], $links);
$got = array_column($d, 'invoice_id', 'trans_id');
check('one checkout with two items pays two invoices', count($d) === 2 && $got['q4:h'] === 603 && $got['q4:s'] === 601);
$d = Matcher::decide([$p], $clients, $lunpaid, ['q4:h' => true], [], $links);
check('a split payment is never applied twice', count($d) === 1 && $d[0]['action'] === Matcher::ALREADY_APPLIED);

$p = pay('q5', 10000, 'a@x.org', 100) + ['refund_status' => 'full', 'items' => [itm('i1', 10000, '', 'rate_social')]];
$d = Matcher::decide([$p], $clients, $lunpaid, [], [], $links);
check('refunded payment is skipped', $d[0]['action'] === Matcher::REFUNDED);

$both = [10 => [['id' => 701, 'balance' => 135.00, 'duedate' => '2026-12-11', 'pids' => [101, 202]]]];
$p = pay('q6', 13500, 'a@x.org', 100) + ['items' => [itm('h', 3500, 'Legacy - Website Hosting (Monthly)'), itm('s', 10000, '', 'rate_social')]];
$d = Matcher::decide([$p], $clients, $both, [], [], $links);
check('one checkout pays one invoice that bills both products', count($d) === 1 && $d[0]['invoice_id'] === 701 && $d[0]['trans_id'] === 'q6');

$p = pay('q7', 5000, 'a@x.org', 100) + ['items' => [itm('h', 3500, 'Legacy - Website Hosting (Monthly)'), itm('s', 10000, '', 'rate_social')]];
$d = Matcher::decide([$p], $clients, $lunpaid, [], [], $links);
check('items that add up to more than was paid (discount) are never split', count($d) === 1 && $d[0]['action'] !== Matcher::APPLY);

$d = Matcher::decide([pay('q8', 3500, 'nobody@x.org', 100)], $clients, $lunpaid, [], [], $links);
check('no-client row carries the buyer email for review', $d[0]['action'] === Matcher::NO_CLIENT && $d[0]['email'] === 'nobody@x.org');

echo PHP_EOL . ($count - $failures) . "/$count passed" . PHP_EOL;
exit($failures ? 1 : 0);
