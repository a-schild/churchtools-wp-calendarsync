<?php
/**
 * Standalone test for includes/ChurchToolsApi.php (no WordPress, no network needed).
 *
 * Run: php tests/test_api_requests.php   (needs "composer install")
 */

require (getenv('CTWPSYNC_VENDOR') ?: __DIR__ . '/../vendor') . '/autoload.php';
require __DIR__ . '/../includes/ChurchToolsApi.php';

use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\Psr7\Response;

\CTApi\CTLog::enableFileLog(false);
\CTApi\CTLog::enableConsoleLog(false);
\CTApi\CTConfig::setApiURL('https://example.church.tools/');
\CTApi\CTConfig::setApiKey('test');

$failures = 0;
function check(string $name, bool $ok, $actual = null): void {
	global $failures;
	if ($ok) {
		echo "ok   $name\n";
	} else {
		$failures++;
		echo "FAIL $name\n  " . json_encode($actual, JSON_UNESCAPED_UNICODE) . "\n";
	}
}

function occurrence(int $id, string $day, array $extra = []): array {
	$base = ['id' => $id, 'caption' => "Termin $id", 'isInternal' => false, 'allDay' => false, 'repeatId' => 7,
		'calendar' => ['id' => 2, 'name' => 'Gottesdienst'], 'startDate' => '2026-01-04T09:00:00Z', 'endDate' => '2026-01-04T10:00:00Z'];
	$calculated = ['startDate' => "{$day}T09:00:00Z", 'endDate' => "{$day}T10:00:00Z"];
	return ['appointment' => ['base' => $base, 'calculated' => $calculated], 'base' => $base, 'calculated' => $calculated] + $extra;
}

// --- Appointment list -------------------------------------------------------
$list = ['data' => [
	occurrence(13, '2027-01-03', [
		'tags'     => [['id' => 5, 'name' => 'Jugend', 'color' => 'blue']],
		'event'    => ['title' => 'Termin 13', 'domainType' => 'event', 'domainIdentifier' => '77', 'domainAttributes' => ['startDate' => '2027-01-03T09:00:00Z']],
		'bookings' => [['base' => ['id' => 1, 'resource' => ['id' => 3, 'name' => 'Saal', 'resourceTypeId' => 4]], 'calculated' => []]],
	]),
	occurrence(13, '2027-01-10', ['tags' => [], 'event' => null, 'bookings' => []]),
	occurrence(14, '2027-01-11'),
], 'meta' => ['count' => 3]];
$mock = new MockHandler([new Response(200, [], json_encode($list))]); // a second request would throw
ctwpsync_install_api_client(null, $mock);
$r = ctwpsync_fetch_appointments([2, 3], '2027-01-01', '2027-01-31', ['event', 'bookings', 'tags']);
parse_str($mock->getLastRequest()->getUri()->getQuery(), $query);
check('requests calendars, range and includes', $query['calendar_ids'] === ['2', '3'] && $query['from'] === '2027-01-01'
	&& $query['to'] === '2027-01-31' && $query['include'] === ['event', 'bookings', 'tags'], $query);
check('own user agent, not the library one', $mock->getLastRequest()->getHeader('User-Agent') === [ctwpsync_user_agent()], $mock->getLastRequest()->getHeaders());
check('one entry per occurrence with its own date', count($r) === 3 && $r[1]['appointment']->getStartDate() === '2027-01-10T09:00:00Z'
	&& $r[0]['appointment']->getId() === '13' && $r[0]['appointment']->getCaption() === 'Termin 13' && $r[0]['appointment']->getCalendar()->getId() === '2');
check('linked event', $r[0]['combined']->getEvent()->getId() === '77' && $r[1]['combined']->getEvent() === null && $r[2]['combined']->getEvent() === null);
check('booked resource', $r[0]['combined']->getBookings()[0]->getResource()->getName() === 'Saal'
	&& $r[0]['combined']->getBookings()[0]->getResource()->getResourceTypeId() === '4');
check('tags without any further request', $r[0]['appointment']->getTags()[0]->getName() === 'Jugend'
	&& $r[1]['appointment']->getTags() === [] && $r[2]['appointment']->getTags() === []);

$legacy = occurrence(15, '2027-01-12');
unset($legacy['appointment']);
ctwpsync_install_api_client(null, new MockHandler([new Response(200, [], json_encode(['data' => [$legacy]]))]));
$r = ctwpsync_fetch_appointments([2], '2027-01-01', '2027-01-31', ['event']);
check('legacy format without "appointment"', $r[0]['appointment']->getStartDate() === '2027-01-12T09:00:00Z');

foreach (['<html>maintenance</html>', '{"meta":{}}'] as $body) {
	ctwpsync_install_api_client(null, new MockHandler([new Response(200, [], $body)]));
	try {
		ctwpsync_fetch_appointments([2], '2027-01-01', '2027-01-31', ['event']);
		check('unreadable answer is an error, not an empty calendar', false, $body);
	} catch (RuntimeException $e) {
		check('unreadable answer is an error, not an empty calendar', true);
	}
}

// --- Retries ----------------------------------------------------------------
check('429 without Retry-After waits 60 s', ctwpsync_retry_wait_seconds(0, new Response(429)) === 60);
check('Retry-After in seconds', ctwpsync_retry_wait_seconds(0, new Response(429, ['Retry-After' => '45'])) === 45);
$wait = ctwpsync_retry_wait_seconds(0, new Response(429, ['Retry-After' => gmdate('D, d M Y H:i:s', time() + 90) . ' GMT']));
check('Retry-After as date', $wait >= 88 && $wait <= 90, $wait);
check('server errors back off exponentially', ctwpsync_retry_wait_seconds(0, new Response(503)) === 1 && ctwpsync_retry_wait_seconds(3, null) === 8);
check('429 is retried twice', ctwpsync_should_retry(1, new Response(429), null) && !ctwpsync_should_retry(2, new Response(429), null));
check('never retries earlier than asked for', !ctwpsync_should_retry(0, new Response(429, ['Retry-After' => '600']), null));
check('503 is retried 5 times', ctwpsync_should_retry(4, new Response(503), null) && !ctwpsync_should_retry(5, new Response(503), null));
check('200/404 are not retried', !ctwpsync_should_retry(0, new Response(200), null) && !ctwpsync_should_retry(0, new Response(404), null));

$log = [];
$mock = new MockHandler([new Response(429, ['Retry-After' => '1']), new Response(200, [], '{"data":[]}')]);
ctwpsync_install_api_client(function (...$args) use (&$log) { $log[] = $args; }, $mock);
$start = microtime(true);
ctwpsync_fetch_appointments([2], '2027-01-01', '2027-01-31', ['event']);
check('client waits and repeats after a 429', microtime(true) - $start >= 0.9 && $mock->count() === 0 && $log === [['HTTP 429 (rate limited)', 429, 1, 0]], $log);

// --- Flyer cache ------------------------------------------------------------
$now = 1_800_000_000;
$day = 86400;
$c = new CtwpsyncFlyerCache([
	1 => ['t' => $now - 3600, 'flyer' => 9], 2 => ['t' => $now - 3600, 'flyer' => null], 3 => ['t' => $now - 7 * 3600, 'flyer' => null],
	4 => ['t' => $now - 3600, 'flyer' => null], 5 => ['t' => $now, 'flyer' => 1],
], $now);
check('unknown event is checked', $c->needsCheck(99, $now + 100 * $day));
check('distant event checked an hour ago is not', !$c->needsCheck(1, $now + 100 * $day) && !$c->needsCheck(4, $now - 30 * $day));
check('upcoming event is always checked', $c->needsCheck(2, $now + 3 * $day));
check('distant event is checked again after 6 hours', $c->needsCheck(3, $now + 100 * $day));
check('knows "no flyer" from "unknown"', $c->isKnown(2) && $c->flyerId(2) === null && !$c->isKnown(99) && $c->flyerId(1) === 9);
$c->store(3, 12);
check('stores the result', $c->export(false)[3] === ['t' => $now, 'flyer' => 12]);
check('prunes events of earlier runs', array_keys($c->export(true)) === [1, 2, 3, 4], $c->export(true));
$c = new CtwpsyncFlyerCache([1 => ['t' => $now, 'flyer' => null]], $now, true);
check('"Sync Now" checks every event', $c->needsCheck(1, $now + 100 * $day));

echo $failures === 0 ? "\nAll tests passed\n" : "\n$failures test(s) failed\n";
exit($failures === 0 ? 0 : 1);
