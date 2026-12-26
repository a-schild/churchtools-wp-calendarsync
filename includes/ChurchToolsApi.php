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
 * Fetch all appointment occurrences of the calendars, including their resource
 * bookings and tags, with a single request.
 *
 * The library only offers this for tags; for bookings it needs one request
 * per occurrence (CombinedAppointmentRequest), and Appointment::getTags() silently
 * sends another one per occurrence when the tags were not included. With hundreds of
 * occurrences per sync that added up to tens of thousands of requests a day.
 *
 * The linked events are not requested here: "include[]=event" is documented, but a real
 * server did not return any. See ctwpsync_fetch_events().
 *
 * @param int[] $calendarIds
 * @param string $from Y-m-d
 * @param string $to Y-m-d
 * @param string[] $includes Subset of bookings, tags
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
			['appointment' => $appointmentData] + array_filter(array_intersect_key($item, ['bookings' => 1]))
		);
		$result[] = ['appointment' => $appointment, 'combined' => $combined];
	}
	return $result;
}

/**
 * Fetch all events (service planning) of a period with a single request and find the
 * flyer of each: its first file with "flyer" in the name.
 *
 * @param string $from Y-m-d
 * @param string $to Y-m-d
 * @param DateTimeZone $timezone Timezone of the site, for all-day appointments
 * @return array<string, array{event: int, flyer: ?int}> By ctwpsync_occurrence_key(); flyer is the CT file id
 */
function ctwpsync_fetch_events(string $from, string $to, DateTimeZone $timezone): array {
	$response = \CTApi\CTClient::getClient()->get('/api/events', [
		'query' => [
			// Appointments of several days that are already running started before $from
			'from' => (new DateTimeImmutable($from))->modify('-31 days')->format('Y-m-d'),
			// The end is midnight at the beginning of that day
			'to'   => (new DateTimeImmutable($to))->modify('+1 day')->format('Y-m-d'),
		],
	]);
	$body = \CTApi\Utils\CTResponseUtil::jsonToArray($response);
	if (!isset($body['data']) || !is_array($body['data'])) {
		throw new \CTApi\Exceptions\CTRequestException('ChurchTools returned an unexpected answer to the event request');
	}

	$events = [];
	foreach ($body['data'] as $event) {
		if (empty($event['id']) || empty($event['appointmentId']) || empty($event['startDate'])) {
			continue;
		}
		$flyerId = null;
		foreach ($event['eventFiles'] ?? [] as $file) {
			if (str_contains(strtolower((string) ($file['title'] ?? '')), 'flyer')) {
				$flyerId = (int) ($file['domainIdentifier'] ?? 0) ?: null;
				break;
			}
		}
		$entry = ['event' => (int) $event['id'], 'flyer' => $flyerId];
		$events[ctwpsync_occurrence_key((int) $event['appointmentId'], $event['startDate'])] = $entry;
		// An all-day appointment only has a date, its event may have a time
		$start = new DateTimeImmutable($event['startDate']);
		$day = $start->format('H:i:s') === '00:00:00' ? $start : $start->setTimezone($timezone);
		$events[ctwpsync_occurrence_key((int) $event['appointmentId'], $day->format('Y-m-d'))] = $entry;
	}
	return $events;
}

/**
 * Key that identifies one occurrence of an appointment.
 *
 * @param string $start Timestamp, or Y-m-d for an all-day appointment
 */
function ctwpsync_occurrence_key(int $appointmentId, string $start): string {
	return $appointmentId . '|' . (strlen($start) === 10 ? $start : (new DateTimeImmutable($start))->getTimestamp());
}
