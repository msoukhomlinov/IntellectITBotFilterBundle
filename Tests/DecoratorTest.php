<?php
// SPDX-License-Identifier: GPL-3.0-or-later

declare(strict_types=1);

/**
 * Pure-logic validation of VelocityBotRatioHelper's capture behaviour.
 *
 * No database, no kernel: every dependency is a test double, so nothing is read or written.
 * Covers:
 *   - one capture per tracked click, even though core evaluates the same click twice in one
 *     request (ContactRequestHelper::getContactFromQuery() and PageModel::hitPage());
 *   - a repeat evaluation in the same request returns the first answer without re-querying;
 *   - separate requests, and calls with no request (CLI), are never deduplicated;
 *   - the email web view route is recorded with channel 'webview'.
 *
 * Run (MAUTIC_ROOT defaults to /var/www/html; adjust the plugin path to where the
 * plugin is installed):
 *   MAUTIC_ROOT=/path/to/mautic php plugins/IntellectITBotFilterBundle/Tests/DecoratorTest.php
 */

$mauticRoot = rtrim(getenv('MAUTIC_ROOT') ?: '/var/www/html', '/');
require $mauticRoot.'/vendor/autoload.php';

// Load the plugin classes under test from THIS checkout, not whatever copy the autoloader
// would resolve, so a working tree can be tested against an installed Mautic.
require_once __DIR__.'/../Helper/ConfigProvider.php';
require_once __DIR__.'/../Helper/BlockedHitRecorder.php';
require_once __DIR__.'/../Helper/VelocityBotRatioHelper.php';

use Doctrine\DBAL\Connection;
use Mautic\CoreBundle\Entity\IpAddress;
use Mautic\EmailBundle\Entity\Email;
use Mautic\EmailBundle\Entity\Stat;
use Mautic\EmailBundle\Helper\BotRatioHelper;
use Mautic\LeadBundle\Entity\Lead;
use Mautic\PageBundle\Model\RedirectModel;
use MauticPlugin\IntellectITBotFilterBundle\Helper\BlockedHitRecorder;
use MauticPlugin\IntellectITBotFilterBundle\Helper\ConfigProvider;
use MauticPlugin\IntellectITBotFilterBundle\Helper\VelocityBotRatioHelper;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;

if (!defined('MAUTIC_TABLE_PREFIX')) {
    define('MAUTIC_TABLE_PREFIX', '');
}

$pass = 0; $fail = 0;
function check(string $name, $got, $want): void {
    global $pass, $fail;
    $ok = $got === $want; $ok ? $pass++ : $fail++;
    printf("[%s] %s (got=%s want=%s)\n", $ok ? 'PASS' : 'FAIL', $name, var_export($got, true), var_export($want, true));
}

// ---- Test doubles -------------------------------------------------------------------------

/** Core helper double: never flags a hit, so only the burst signal can fire. */
$inner    = new class extends BotRatioHelper {
    public int $calls = 0;
    public function __construct() {}
    public function isHitByBot(Stat $s, \DateTimeInterface $d, IpAddress $i, string $u): bool { ++$this->calls; return false; }
};

/** Connection double: returns a fixed IP list for every burst query and counts queries. */
$conn = new class extends Connection {
    public int $queries = 0;
    public array $ips = [];
    public function __construct() {}
    public function fetchFirstColumn(string $query, array $params = [], array $types = []): array { ++$this->queries; return $this->ips; }
};

$config = new class extends ConfigProvider {
    public function __construct() {}
    public function isEnabled(): bool { return true; }
    public function getMaxDistinctIps(): int { return 3; }
    public function getWindowSeconds(): int { return 30; }
};

$recorder = new class extends BlockedHitRecorder {
    public array $rows = [];
    public function __construct() {}
    public function record(array $data): void { $this->rows[] = $data; }
};

$redirects = (new ReflectionClass(RedirectModel::class))->newInstanceWithoutConstructor();

$stack  = new RequestStack();
$helper = new VelocityBotRatioHelper($inner, $conn, $stack, $redirects, $recorder, $config);

// ---- Fixtures -----------------------------------------------------------------------------

function makeStat(int $statId): Stat {
    $email = new Email();
    $lead  = new Lead();
    (new ReflectionProperty(Email::class, 'id'))->setValue($email, 11);
    (new ReflectionProperty(Lead::class, 'id'))->setValue($lead, 22);
    $stat = new Stat();
    (new ReflectionProperty(Stat::class, 'id'))->setValue($stat, $statId);
    $stat->setEmail($email);
    $stat->setLead($lead);
    $stat->setEmailAddress('someone@example.test');
    $stat->setTrackingHash('hash'.$statId);
    $stat->setDateSent(new \DateTime('-1 hour'));

    return $stat;
}

function makeRequest(string $route): Request {
    $r = Request::create('/test');
    $r->attributes->set('_route', $route);

    return $r;
}

$ip  = new IpAddress('198.51.100.7');
$now = new \DateTime();

function reset_doubles(): void {
    global $conn, $recorder, $inner;
    $conn->queries  = 0;
    $recorder->rows = [];
    $inner->calls   = 0;
}

// ---- 1. Same click evaluated twice in one request: one capture, same answer ----------------
reset_doubles();
$conn->ips = ['192.0.2.1', '192.0.2.2', '192.0.2.3'];
$stack->push(makeRequest('mautic_url_redirect'));
$stat = makeStat(1001);
$first  = $helper->isHitByBot($stat, $now, $ip, 'UA');
$queriesAfterFirst = $conn->queries;
$second = $helper->isHitByBot($stat, $now, $ip, 'UA');
check('click: first evaluation is a bot', $first, true);
check('click: second evaluation in same request is a bot', $second, true);
check('click: recorded exactly once per request', count($recorder->rows), 1);
check('click: repeat evaluation runs no extra queries', $conn->queries, $queriesAfterFirst);
check('click: repeat evaluation does not re-run core detection', $inner->calls, 1);
check('click: channel is click', $recorder->rows[0]['channel'] ?? null, 'click');
$stack->pop();

// ---- 2. A NOT-bot answer is also reused within the request --------------------------------
reset_doubles();
$conn->ips = ['192.0.2.1'];
$stack->push(makeRequest('mautic_url_redirect'));
$stat = makeStat(1002);
$a = $helper->isHitByBot($stat, $now, $ip, 'UA');
$q = $conn->queries;
$b = $helper->isHitByBot($stat, $now, $ip, 'UA');
check('not-bot: both evaluations false', [$a, $b], [false, false]);
check('not-bot: repeat evaluation runs no extra queries', $conn->queries, $q);
check('not-bot: nothing recorded', count($recorder->rows), 0);
$stack->pop();

// ---- 3. Different requests are never deduplicated -----------------------------------------
reset_doubles();
$conn->ips = ['192.0.2.1', '192.0.2.2', '192.0.2.3'];
$stat = makeStat(1003);
$stack->push(makeRequest('mautic_url_redirect'));
$helper->isHitByBot($stat, $now, $ip, 'UA');
$stack->pop();
$stack->push(makeRequest('mautic_url_redirect'));
$helper->isHitByBot($stat, $now, $ip, 'UA');
$stack->pop();
check('separate requests: each click recorded', count($recorder->rows), 2);

// ---- 4. Different stat or IP in the same request is a different hit -----------------------
reset_doubles();
$stack->push(makeRequest('mautic_url_redirect'));
$helper->isHitByBot(makeStat(1004), $now, $ip, 'UA');
$helper->isHitByBot(makeStat(1005), $now, $ip, 'UA');
$helper->isHitByBot(makeStat(1004), $now, new IpAddress('203.0.113.9'), 'UA');
check('same request, different stat/IP: each recorded', count($recorder->rows), 3);
$stack->pop();

// ---- 5. No request (CLI / worker): no deduplication, behaviour unchanged ------------------
reset_doubles();
$stat = makeStat(1006);
$helper->isHitByBot($stat, $now, $ip, 'UA');
$helper->isHitByBot($stat, $now, $ip, 'UA');
check('no request: every evaluation recorded', count($recorder->rows), 2);
check('no request: channel is null', array_key_exists('channel', $recorder->rows[0] ?? []) ? $recorder->rows[0]['channel'] : 'missing', null);

// ---- 6. Email web view route is labelled ---------------------------------------------------
reset_doubles();
$stack->push(makeRequest('mautic_email_webview'));
$helper->isHitByBot(makeStat(1007), $now, $ip, 'UA');
check('web view: channel is webview', $recorder->rows[0]['channel'] ?? null, 'webview');
check('web view: url is null', array_key_exists('url', $recorder->rows[0] ?? []) ? $recorder->rows[0]['url'] : 'missing', null);
$stack->pop();

// ---- 7. Open tracking pixel still labelled open -------------------------------------------
reset_doubles();
$stack->push(makeRequest('mautic_email_tracker'));
$helper->isHitByBot(makeStat(1008), $now, $ip, 'UA');
check('open pixel: channel is open', $recorder->rows[0]['channel'] ?? null, 'open');
$stack->pop();

// ---- 8. Stale container (no RequestStack): core detection only, never throws -----------
reset_doubles();
$stale = new VelocityBotRatioHelper($inner, $conn, null, $redirects, $recorder, $config);
try {
    $got = $stale->isHitByBot(makeStat(1009), $now, $ip, 'UA');
} catch (\Throwable $e) {
    $got = get_class($e).': '.$e->getMessage();
}
check('no RequestStack: returns core answer without throwing', $got, false);
check('no RequestStack: core detection ran', $inner->calls, 1);
check('no RequestStack: no burst queries, nothing recorded', [$conn->queries, count($recorder->rows)], [0, 0]);

printf("\n%d passed, %d failed\n", $pass, $fail);
exit($fail > 0 ? 1 : 0);
