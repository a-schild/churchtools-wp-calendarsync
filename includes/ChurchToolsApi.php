<?php
/**
 * Access to the ChurchTools API with as few requests as possible.
 *
 * Only declares functions/classes that touch the churchtools-api library or Guzzle when
 * they are called, so it can be loaded before vendor/autoload.php. No WordPress
 * dependency; test with: php tests/test_api_requests.php
 *
 * @package Ctwpsync
 */

use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ResponseInterface;

/**
 * User agent of all API requests, so that the ChurchTools operators can tell this
 * plugin apart from other applications using the churchtools-api library.
 */
function ctwpsync_user_agent(): string {
	$version = defined('CTWPSYNC_VERSION') ? CTWPSYNC_VERSION : 'dev';
	return 'churchtools-wpcalendarsync/' . $version . ' (+https://github.com/a-schild/churchtools-wp-calendarsync)';
}

/**
 * How long to wait before repeating a failed request, in seconds.
 *
 * Rate limited (429): the Retry-After header (delta-seconds or HTTP-date), or 60 s
 * without one, as ChurchTools asks for. Other errors: 1, 2, 4, 8, 16 s.
 *
 * @param int $retries Number of retries already made.
 * @param ResponseInterface|null $response The failed response, null on a connection error.
 */
function ctwpsync_retry_wait_seconds(int $retries, ?ResponseInterface $response): int {
	if ($response !== null && $response->hasHeader('Retry-After')) {
		$retryAfter = $response->getHeaderLine('Retry-After');
		$seconds = is_numeric($retryAfter)
			? (int) $retryAfter
			: (int) strtotime($retryAfter) - time();
		if ($seconds > 0) {
			return $seconds;
		}
	}
	return $response?->getStatusCode() === 429 ? 60 : 2 ** $retries;
}

/**
 * Whether to repeat a request: up to 5 times on a server/connection error, but only
 * twice when rate limited. If ChurchTools asks for a longer pause than a sync can wait
 * for, don't retry early: give up and leave it to the next sync cycle.
 *
 * @param int $retries Number of retries already made.
 * @param ResponseInterface|null $response The response, null on a connection error.
 * @param Throwable|null $error The transport error, if any.
 */
function ctwpsync_should_retry(int $retries, ?ResponseInterface $response, ?Throwable $error): bool {
	$status = $response?->getStatusCode();
	if ($status === 429) {
		return $retries < 2 && ctwpsync_retry_wait_seconds($retries, $response) <= 120;
	}
	$retryable = ($status !== null && $status >= 500)
		|| $error instanceof \GuzzleHttp\Exception\ConnectException;
	return $retryable && $retries < 5 && ctwpsync_retry_wait_seconds($retries, $response) <= 120;
}

/**
 * Register the HTTP client the churchtools-api library uses: own user agent, timeouts
 * and optionally retries. The library itself has none of these.
 *
 * @param callable|null $onFailure Enables retries. Called for each failed request as
 *                                 fn(string $reason, ?int $status, ?int $waitSeconds, int $retries);
 *                                 $waitSeconds is null when giving up.
 * @param callable|null $handler   Guzzle handler, for tests only.
 */
function ctwpsync_install_api_client(?callable $onFailure = null, ?callable $handler = null): void {
	$stack = \GuzzleHttp\HandlerStack::create($handler);
	if ($onFailure !== null) {
		// The library sets http_errors=false, so a 429/5xx arrives as a normal response
		$stack->push(\GuzzleHttp\Middleware::retry(
			static function (int $retries, $request, ?ResponseInterface $response = null, ?Throwable $error = null) use ($onFailure): bool {
				$status = $response?->getStatusCode();
				if ($error === null && $status !== 429 && ($status === null || $status < 500)) {
					return false;
				}
				$retry  = ctwpsync_should_retry($retries, $response, $error);
				$reason = $status !== null
					? "HTTP {$status}" . ($status === 429 ? ' (rate limited)' : '')
					: 'connection error: ' . $error?->getMessage();
				$onFailure($reason, $status, $retry ? ctwpsync_retry_wait_seconds($retries, $response) : null, $retries);
				return $retry;
			},
			static fn (int $retries, ?ResponseInterface $response = null): int
				// Guzzle counts from 1 here, but from 0 in the decider above
				=> 1000 * ctwpsync_retry_wait_seconds($retries - 1, $response)
		));
	}
	$stack->push(\GuzzleHttp\Middleware::mapRequest(
		static fn (RequestInterface $request): RequestInterface => $request->withHeader('User-Agent', ctwpsync_user_agent())
	));
	\CTApi\CTClient::setClient(new \CTApi\CTClient([
		'handler'         => $stack,
		'connect_timeout' => 10, // seconds to establish the TCP/TLS connection
		'timeout'         => 60, // seconds for the whole request; the appointment list is one large response
	]));
}

/**
 * Fetch all appointment occurrences of the calendars, including their linked event,
 * resource bookings and tags, with a single request.
 *
 * The library only offers this for tags; for event and bookings it needs one request
 * per occurrence (CombinedAppointmentRequest), and Appointment::getTags() silently
 * sends another one per occurrence when the tags were not included. With hundreds of
 * occurrences per sync that added up to tens of thousands of requests a day.
 *
 * @param int[] $calendarIds
 * @param string $from Y-m-d
 * @param string $to Y-m-d
 * @param string[] $includes Subset of event, bookings, tags
 * @return array<int, array{appointment: \CTApi\Models\Calendars\Appointment\Appointment, combined: \CTApi\Models\Calendars\CombinedAppointment\CombinedAppointment}>
 */
function ctwpsync_fetch_appointments(array $calendarIds, string $from, string $to, array $includes): array {
	$response = \CTApi\CTClient::getClient()->get('/api/calendars/appointments', [
		'query' => [
			'calendar_ids' => array_values($calendarIds),
			'from'         => $from,
			'to'           => $to,
			'include'      => array_values($includes),
		],
	]);
	// An unreadable answer must not look like "no appointments": the sync would then
	// delete all events.
	$body = \CTApi\Utils\CTResponseUtil::jsonToArray($response);
	if (!isset($body['data']) || !is_array($body['data'])) {
		throw new RuntimeException('ChurchTools returned an unexpected answer to the appointment request');
	}

	$result = [];
	foreach ($body['data'] as $item) {
		// "base"/"calculated" directly on the item are the legacy form of "appointment"
		$appointmentData = $item['appointment'] ?? array_intersect_key($item, ['base' => 1, 'calculated' => 1]);
		$appointment = \CTApi\Models\Calendars\Appointment\Appointment::createModelFromData($appointmentData);
		// Always set the tags, otherwise getTags() requests them one by one
		$appointment->setTags(empty($item['tags']) ? [] : \CTApi\Models\Common\Tag\Tag::createModelsFromArray($item['tags']));

		$combined = \CTApi\Models\Calendars\CombinedAppointment\CombinedAppointment::createModelFromData(
			['appointment' => $appointmentData] + array_filter(array_intersect_key($item, ['event' => 1, 'bookings' => 1]))
		);
		$result[] = ['appointment' => $appointment, 'combined' => $combined];
	}
	return $result;
}

/**
 * Remembers which flyer the ChurchTools events have, so that the files of an event are
 * not requested again in every sync cycle.
 *
 * Events around today are still checked every cycle, all others every 6 hours. Only the
 * CT file id is kept (null = event has no flyer).
 */
final class CtwpsyncFlyerCache {
	private const NEAR_PAST   = 86400;       // 1 day
	private const NEAR_FUTURE = 14 * 86400;
	private const MAX_AGE     = 6 * 3600;

	/** @var array<int, bool> Events of this run */
	private array $seen = [];

	/**
	 * @param array<int, array{t: int, flyer: ?int}> $entries Stored entries by CT event id
	 * @param int $now Current unix timestamp
	 * @param bool $refresh Ignore the age of the entries and check every event ("Sync Now")
	 */
	public function __construct(private array $entries, private int $now, private bool $refresh = false) {}

	/** Whether the files of the event have to be requested. */
	public function needsCheck(int $eventId, int $eventStart): bool {
		$this->seen[$eventId] = true;
		if ($this->refresh || !isset($this->entries[$eventId])) {
			return true;
		}
		if ($eventStart >= $this->now - self::NEAR_PAST && $eventStart <= $this->now + self::NEAR_FUTURE) {
			return true;
		}
		return $this->now - (int) $this->entries[$eventId]['t'] >= self::MAX_AGE;
	}

	public function isKnown(int $eventId): bool {
		return isset($this->entries[$eventId]);
	}

	public function flyerId(int $eventId): ?int {
		return $this->entries[$eventId]['flyer'] ?? null;
	}

	public function store(int $eventId, ?int $flyerId): void {
		$this->seen[$eventId] = true;
		$this->entries[$eventId] = ['t' => $this->now, 'flyer' => $flyerId];
	}

	/**
	 * @param bool $prune Drop events that did not occur in this run (after a complete run only)
	 * @return array<int, array{t: int, flyer: ?int}>
	 */
	public function export(bool $prune): array {
		return $prune ? array_intersect_key($this->entries, $this->seen) : $this->entries;
	}
}
