<?php
/**
 * Dependency-free tests. Run: php tests/php/run.php
 */

require __DIR__ . '/../../modules/gateways/zeffy/lib/ProductLinks.php';
require __DIR__ . '/../../modules/gateways/zeffy/lib/Matcher.php';
require __DIR__ . '/../../modules/gateways/zeffy/lib/ZeffyClient.php';
require __DIR__ . '/../../modules/gateways/zeffy/lib/ClientPanel.php';

use ZeffyWhmcs\ClientPanel;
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

// ---- Client to Zeffy contact links ----
$byContact = ['cont-aaaa1' => [10], 'cont-shared' => [11, 12]];
$p = pay('r1', 3500, 'other@x.org', 100) + ['contact' => 'cont-aaaa1'];
$d = Matcher::decide([$p], $clients, $unpaid, [], [], null, $byContact);
check('linked contact matches even from another email', $d[0]['action'] === Matcher::APPLY && $d[0]['client_id'] === 10 && $d[0]['matched_by'] === 'contact');
check('decision carries the Zeffy contact id', $d[0]['contact_id'] === 'cont-aaaa1');

$p = pay('r2', 3500, 'a@x.org', 100) + ['contact' => 'cont-shared'];
$d = Matcher::decide([$p], $clients, $unpaid, [], [], null, $byContact);
check('contact linked to two clients needs review, email is not used', $d[0]['action'] === Matcher::MANY_CLIENTS && $d[0]['matched_by'] === 'contact');

$p = pay('r3', 3500, 'a@x.org', 100) + ['contact' => 'cont-unlinked'];
$d = Matcher::decide([$p], $clients, $unpaid, [], [], null, $byContact);
check('unlinked contact falls back to email', $d[0]['action'] === Matcher::APPLY && $d[0]['matched_by'] === 'email' && $d[0]['contact_id'] === 'cont-unlinked');

$urls = [];
$t = function (string $url) use (&$urls) {
    $urls[] = $url;
    if (strpos($url, '/contacts/missing-id') !== false) {
        return [404, ''];
    }
    if (strpos($url, '/contacts/') !== false) {
        return [200, json_encode(['id' => 'cont-aaaa1', 'email' => 'a@x.org'])];
    }
    if (strpos($url, '/contacts?') !== false) {
        return [200, json_encode(['data' => [['id' => 'cont-aaaa1']]])];
    }
    return [200, json_encode(['data' => [['id' => 'old', 'created' => 1], ['id' => 'new', 'created' => 9]]])];
};
$zc = new ZeffyClient('k', 'https://api.example', $t);
check('contact by id', ($zc->contact('cont-aaaa1')['email'] ?? '') === 'a@x.org' && strpos($urls[0], '/api/v1/contacts/cont-aaaa1') !== false);
check('missing contact gives null', $zc->contact('missing-id') === null);
$n = count($urls);
check('invalid contact id is never sent', $zc->contact('../payments?x=1') === null && $zc->paymentsForContact('a b') === [] && count($urls) === $n);
check('contacts by email', count($zc->contactsByEmail('A@x.org')) === 1 && strpos(end($urls), 'email=A%40x.org') !== false);
check('payments for contact, newest first', array_column($zc->paymentsForContact('cont-aaaa1', 5), 'id') === ['new', 'old'] && strpos(end($urls), 'contact=cont-aaaa1') !== false);

$tries = 0;
try {
    (new ZeffyClient('k', 'https://api.example', function () use (&$tries) { $tries++; return [503, '']; }))->interactive()->contact('cont-aaaa1');
} catch (RuntimeException $e) {
}
check('interactive mode does not retry', $tries === 1);

// ---- Client panel ----
$html = ClientPanel::render(
    'cont-aaaa1',
    ['id' => 'cont-aaaa1', 'first_name' => 'Ann', 'last_name' => '<b>Lee</b>', 'email' => 'a@x.org', 'total_contribution' => 35000, 'donation_count' => 1, 'last_donation_date' => 1762300800],
    [['id' => 'pay-1', 'amount' => 35000, 'created' => 1762300800, 'items' => [['rate_title' => 'Legacy (Yearly)']], 'recurring' => ['is_recurring' => true, 'status' => 'active', 'interval' => 'year', 'current_period_end' => '2027-11-05T00:00:00Z']],
     ['id' => 'pay-2', 'amount' => 3500, 'created' => 1762000000, 'refund_status' => 'full']],
    [],
    ['pay-1' => 9217],
    'clientssummary.php?userid=4',
    'tok'
);
check('panel shows total paid', strpos($html, '$350.00') !== false && strpos($html, '1 payment(s)') !== false);
check('panel links the invoice a payment paid', strpos($html, 'invoices.php?action=edit&id=9217') !== false);
check('panel shows unrecorded and refunded payments', strpos($html, 'not recorded') !== false && strpos($html, 'refund: full') !== false);
check('panel shows recurring plan with ISO date', strpos($html, 'paid through 2027-11-05') !== false);
check('panel escapes Zeffy text', strpos($html, '<b>Lee</b>') === false && strpos($html, '&lt;b&gt;Lee') !== false);

$html = ClientPanel::render('', null, [], [['id' => 'cont-aaaa1', 'email' => 'a@x.org', 'total_contribution' => 100], ['id' => 'bad id"><script>', 'email' => 'x']], [], 'clientssummary.php?userid=4', 'tok"x');
check('unlinked panel offers a link button per valid suggestion', substr_count($html, 'name="zeffy_link_contact"') === 1 && strpos($html, 'value="cont-aaaa1"') !== false);
check('unlinked panel escapes the token and drops bad ids', strpos($html, 'tok&quot;x') !== false && strpos($html, '<script>') === false);
check('panel error shows only the message', strpos(ClientPanel::render('', null, [], [], [], '', '', 'Zeffy down'), 'Zeffy down') !== false);

echo PHP_EOL . ($count - $failures) . "/$count passed" . PHP_EOL;
exit($failures ? 1 : 0);
