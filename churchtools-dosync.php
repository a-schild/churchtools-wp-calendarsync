<?php
if (is_readable(__DIR__ . '/vendor/autoload.php')) {
    require __DIR__ . '/vendor/autoload.php';
}

use CTApi\CTConfig;
use CTApi\CTLog;
use CTApi\CTClient;
use CTApi\Models\Calendars\Appointment\Address;
use CTApi\Models\Calendars\Appointment\Appointment;
use CTApi\Models\Calendars\Appointment\AppointmentRequest;
use CTApi\Models\Calendars\CombinedAppointment\CombinedAppointmentRequest;
use CTApi\Models\Calendars\CombinedAppointment\CombinedAppointment;
use CTApi\Models\Common\File\FileRequest;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use Psr\Http\Message\ResponseInterface;

// The churchtools-api library writes to fixed *.log paths inside its own
// (web-accessible) vendor directory and offers no way to relocate them, so only
// enable it via the CTWPSYNC_DEBUG constant. The plugin has its own logger below.
$ctwpsync_debug_const = defined('CTWPSYNC_DEBUG') && CTWPSYNC_DEBUG;
CTLog::enableFileLog($ctwpsync_debug_const); // enable library logfile according to the value of the debug constant

// Determine the plugin log level (ERROR / INFO / DEBUG, default INFO). Uses the
// shared helper so the sync and the settings-page log panel always agree; the
// CTWPSYNC_DEBUG constant forces DEBUG inside the helper.
$ctwpsync_level = function_exists('ctwpsync_effective_log_level')
    ? ctwpsync_effective_log_level()
    : 'INFO';

// Initialize logger (PHP 8.2 readonly class).
// The log file lives in a hardened uploads subdirectory with an unguessable
// name; fall back to the plugin dir only if the helper is unavailable.
$ctwpsync_logfile = function_exists('ctwpsync_log_file')
    ? ctwpsync_log_file()
    : plugin_dir_path(__FILE__) . 'wpcalsync.log';
global $ctwpsync_logger;
$ctwpsync_logger = new SyncLogger(
    logFile: $ctwpsync_logfile,
    debugEnabled: $ctwpsync_level === 'DEBUG',
    infoEnabled: in_array($ctwpsync_level, ['DEBUG', 'INFO'], true),
);

global $wpdb;
$wpdb_prefix = $wpdb->prefix;
global $wpctsync_tablename;
$wpctsync_tablename = $wpdb_prefix . 'ctwpsync_mapping';


$hasError = false;
$errorMessage = null;
$options = get_option('ctwpsync_options');

if (!is_plugin_active('events-manager/events-manager.php')) {
    logError("We need an activated events manager plugin, doing nothing");
    return;
}

// Check if options exist
if ($options === false || !is_array($options)) {
    logError("No sync options found, doing nothing");
    return;
}

// Define taxonomy constant if not already defined by Events Manager
// In EM 7.2+, the constant might not be defined, so we set it to the correct taxonomy name
if (!defined('EM_TAXONOMY_CATEGORY')) {
    define('EM_TAXONOMY_CATEGORY', 'event-categories');
}

// Create configuration object (PHP 8.2 readonly class)
$config = SyncConfig::fromOptions($options);
if ($config === null) {
    logError("No sync options found, (url and/or api token missing), doing nothing");
    return;
}

if (get_current_user_id() === 0) {
    logError("No user specified, doing nothing since events needs an owner");
    return;
}

if (!is_user_logged_in()) {
    logError("User not logged in, doing nothing since events needs an owner");
    return;
}

// Concurrency guard: skip this cycle if a sync is already running. A rate-limited
// sync (with retries/backoff) can run longer than WP_CRON_LOCK_TIMEOUT (60s), so
// wp-cron could otherwise spawn a second overlapping sync — which only makes the
// rate limiting worse. The marker acts as a lease: it is refreshed (heartbeat)
// while the sync makes progress, so a legitimately long sync keeps the guard held,
// and a sync hard-killed by the host stops refreshing and the lease expires ~600s
// after the last heartbeat — releasing the guard without any manual cleanup.
if (get_transient('churchtools_wpcalendarsync_in_progress')) {
    logInfo("A sync is already in progress, skipping this cycle");
    return;
}

// Abort detection. A sync can be killed mid-run by the host (PHP execution-time
// or memory limit, or an uncaught fatal) without ever reaching the try/catch
// below — leaving nothing in the log. We detect that two ways:
//   1) On the NEXT run, check whether the previous run recorded a start but no
//      finish (covers a hard SIGKILL where the shutdown handler cannot run).
//   2) Register a shutdown handler that fires on PHP-level fatals/timeouts and
//      records the abort (and logs it) before the request dies.
// $ctwpsync_run_completed is set true in both the success and catch paths, so a
// normal end is never mistaken for an abort.
if (function_exists('ctwpsync_check_previous_run_aborted')) {
    ctwpsync_check_previous_run_aborted();
}
$GLOBALS['ctwpsync_run_completed'] = false;
update_option('ctwpsync_last_sync_started_ts', time(), false);
if (function_exists('ctwpsync_detect_aborted_sync')) {
    register_shutdown_function('ctwpsync_detect_aborted_sync');
}

// UTC (WordPress runs PHP in UTC). Kept in UTC on purpose: it is compared
// against the DB `last_seen` column in cleanupOldEntries(), which is also
// written in UTC, so both must stay in the same timezone. Only display copies
// are converted to the site timezone below.
$startTimestamp = date('Y-m-d H:i:s');
logInfo("Start sync cycle"); // each log line is timestamped by the logger
// Store the in-progress marker in the site's timezone for the admin dashboard.
// Kept in a variable so the heartbeat below can refresh the lease without changing
// the displayed start time.
$inProgressMarker = get_date_from_gmt($startTimestamp, 'Y-m-d H:i:s');
set_transient('churchtools_wpcalendarsync_in_progress', $inProgressMarker, 600); // 10 min lease
try {
	set_time_limit(300); // 5min to process all events

    // Configure ChurchTools API using config object
    if (function_exists('ctwpsync_configure_library_logging')) {
        ctwpsync_configure_library_logging();
    }
    CTConfig::setApiURL($config->url);
    CTConfig::setApiKey($config->apiToken);
    CTConfig::validateConfig();

    // ChurchTools enforces API rate limiting and answers HTTP 429 ("Too many
    // requests") when a sync's burst of calls (paginated appointment fetches
    // across several calendars) exceeds the limit. The churchtools-api library
    // has no retry logic, so a single 429 aborts the whole sync — which is what
    // silently stopped the cron sync. Install a Guzzle retry middleware that
    // backs off and honours the Retry-After header, then register it as the
    // library's shared client. The library sets http_errors=false, so a 429
    // arrives here as a normal (fulfilled) response the decider can inspect.
    $ctwpsync_maxRetries = 5;
    $ctwpsync_retryStack = HandlerStack::create();
    $ctwpsync_retryStack->push(Middleware::retry(
        function (int $retries, $request, ?ResponseInterface $response = null, ?\Throwable $e = null) use ($ctwpsync_maxRetries): bool {
            $status = $response?->getStatusCode();
            $retryable = ($status === 429 || ($status !== null && $status >= 500))
                || $e instanceof \GuzzleHttp\Exception\ConnectException;
            if (!$retryable) {
                return false; // success or a non-retryable error: stop
            }
            // Describe the reason for the log (429/5xx status, or connection error).
            $reason = $status !== null
                ? "HTTP {$status}" . ($status === 429 ? ' (rate limited)' : '')
                : 'connection error' . ($e ? ': ' . $e->getMessage() : '');
            if ($retries >= $ctwpsync_maxRetries) {
                logError("ChurchTools API {$reason}: giving up after {$ctwpsync_maxRetries} retries");
                return false;
            }
            logInfo("ChurchTools API {$reason}: retry " . ($retries + 1) . "/{$ctwpsync_maxRetries} with backoff");
            return true;
        },
        function (int $retries, ?ResponseInterface $response = null): int {
            // Honour Retry-After (delta-seconds or HTTP-date) when present, but
            // cap it so a large value cannot blow the 5-minute cron time limit.
            $ms = (int) (1000 * (2 ** $retries)); // default exponential: 1,2,4,8,16s
            if ($response && $response->hasHeader('Retry-After')) {
                $retryAfter = $response->getHeaderLine('Retry-After');
                $seconds = is_numeric($retryAfter)
                    ? (int) $retryAfter
                    : max(0, (int) strtotime($retryAfter) - time());
                if ($seconds > 0) {
                    $ms = min($seconds, 30) * 1000; // Guzzle expects milliseconds
                }
            }
            logDebug("ChurchTools API backoff: waiting " . round($ms / 1000, 1) . "s before next retry");
            return $ms;
        }
    ));
    // Bound every request so a hung ChurchTools server can never block the sync
    // indefinitely (the library sets no timeout by default). base_uri, cookies
    // and headers are still merged in per request from CTConfig::getRequestConfig().
    CTClient::setClient(new CTClient([
        'handler'         => $ctwpsync_retryStack,
        'connect_timeout' => 10, // seconds to establish the TCP/TLS connection
        'timeout'         => 30, // seconds for the whole request/response
    ]));
    logInfo("Installed ChurchTools API retry/backoff handler (max 5 retries, honours Retry-After) and per-request timeouts (connect 10s / total 30s)");

    // Get calendar and category mappings from config
    $calendars = $config->getCalendarIds();
    if (empty($calendars)) {
        logError("No calendars configured, doing nothing");
        // Clean early exit, not an abort: mark this run finished so the shutdown
        // detector below does not flag it.
        $GLOBALS['ctwpsync_run_completed'] = true;
        update_option('ctwpsync_last_sync_finished_ts', time(), false);
        delete_transient('churchtools_wpcalendarsync_in_progress');
        return;
    }
    $calendars_categories_mapping = $config->getCategoryMapping();

    logDebug("Categories mapping via calendar ID's: " . json_encode($calendars_categories_mapping));

    // Get date range from config
    $fromDate = $config->getFromDate();
    $toDate = $config->getToDate();
    $resourcetype_for_categories = $config->resourceTypeForCategories;
    
    $api = new CTClient();
    logInfo("Searching calendar entries from {$fromDate} until {$toDate} in calendars [" . implode(",", $calendars) . "]");
    try {
        $result = AppointmentRequest::forCalendars($calendars)
            ->where('from', $fromDate)
            ->where('to', $toDate)
            ->get();
    } catch (\CTApi\Exceptions\CTRequestException $e) {
        logError("Failed to fetch appointments from ChurchTools: " . $e->getMessage());
        throw $e;
    } catch (\CTApi\Exceptions\CTConnectException $e) {
        logError("Connection to ChurchTools failed: " . $e->getMessage());
        throw $e;
    }
    foreach ($result as $key => $ctCalEntry) {
        // Refresh the execution-time budget per appointment. Each entry can make
        // several API calls (combined appointment, files, image download), and on
        // a large initial sync the accumulated time would otherwise blow the
        // 5-minute limit set above. (On Linux this counts CPU time only; on
        // Windows it is wall-clock, so this matters most there.)
        set_time_limit(300);
        // Heartbeat the concurrency lease (same value, refreshed TTL) so a long
        // sync keeps the guard held; if the host kills the process, heartbeats
        // stop and the lease expires ~600s later, releasing the guard.
        set_transient('churchtools_wpcalendarsync_in_progress', $inProgressMarker, 600);
        processCalendarEntry($ctCalEntry, $calendars_categories_mapping, $resourcetype_for_categories, $config);
    }
    // Now we will have to handle all wp events which are no longer visible
    // from CT (Either deleted or moved in another calendar)
    // But don't remove old entries
    cleanupOldEntries($fromDate, $startTimestamp);
    $endTimestamp = date('Y-m-d H:i:s');
    $sdt = new DateTime($startTimestamp);
    $edt = new DateTime($endTimestamp);
    // Display the last-sync window in the site's timezone (values above are UTC).
    $displayStart = get_date_from_gmt($startTimestamp, 'Y-m-d H:i:s');
    $displayEnd = get_date_from_gmt($endTimestamp, 'Y-m-d H:i:s');
    set_transient('churchtools_wpcalendarsync_lastupdated', "{$displayStart} to {$displayEnd}", 0);
    $interval = $edt->diff($sdt);
    set_transient('churchtools_wpcalendarsync_lastsyncduration', $interval->format('%H:%I:%S'), 0);
    delete_transient('churchtools_wpcalendarsync_in_progress');
    // Sync completed successfully: clear the consecutive-failure streak that
    // drives the admin dashboard warning, and any prior "aborted" warning.
    update_option('ctwpsync_consecutive_failures', 0, false);
    delete_option('ctwpsync_last_sync_error');
    delete_option('ctwpsync_last_run_aborted');
    // Mark a clean finish so the abort detector (shutdown + next-run check) knows
    // this run ended normally.
    $GLOBALS['ctwpsync_run_completed'] = true;
    update_option('ctwpsync_last_sync_finished_ts', time(), false);
} catch (Exception $e) {
    $errorMessage = $e->getMessage();
    logError($errorMessage);
    $hasError = true;
    delete_transient('churchtools_wpcalendarsync_in_progress');
    // Record the failure so the dashboard can warn after several failed cycles.
    // Only real sync failures reach this catch; missing-configuration cases bail
    // out earlier with a return and never touch the counter.
    $ctwpsync_failures = (int) get_option('ctwpsync_consecutive_failures', 0);
    update_option('ctwpsync_consecutive_failures', $ctwpsync_failures + 1, false);
    update_option('ctwpsync_last_sync_error', [
        'message' => $errorMessage,
        'time'    => current_time('mysql'), // site timezone, for admin display
    ], false);
    // A caught error is a completed (not aborted) run: record the finish so the
    // abort detector does not also flag it.
    $GLOBALS['ctwpsync_run_completed'] = true;
    update_option('ctwpsync_last_sync_finished_ts', time(), false);
}
logInfo("End sync cycle"); // each log line is timestamped by the logger

/**
 * Process a single calendar entry from ct and create or update wp event
 *
 * @param Appointment $ctCalEntry a CT calendar entry to be analyzed and processed
 * @param array $calendars_categories_mapping Array with category for calendar mapping
 * @param int $resourcetype_for_categories Use this resource type for categories mapping
 * @param SyncConfig $config Sync configuration object
 */
function processCalendarEntry(
    Appointment $ctCalEntry,
    array $calendars_categories_mapping,
    int $resourcetype_for_categories,
    SyncConfig $config
): void {
    $isRepeating = $ctCalEntry->getRepeatId() !== "0";
	global $wpdb;
	// Attachment whose image sizes still need generating. Done only after the COMMIT
	// below: it can take 30 s for a large photo, and a host kill inside the transaction
	// would roll back the imported attachment and leave its files orphaned on disk.
	$pendingImageId = null;
	// begin transaction, so we don't have duplicate entries
	// if an execution timeout occurs
	$wpdb->query('START TRANSACTION');
	try
	{
		if (!$ctCalEntry->getIsInternal()) {
			logDebug("Caption: ".$ctCalEntry->getCaption()." StartDate: ".$ctCalEntry->getStartDate()." EndDate: ".$ctCalEntry->getEndDate().
				" Is allday: ".$ctCalEntry->getAllDay().($isRepeating ? " Is repeating" : " Is not repeating"));
			logDebug("Start date time: " . ($ctCalEntry->getStartDateAsDateTime()?->format('Y-m-d H:i:s T') ?? 'null'));
			logDebug("End date time: " . ($ctCalEntry->getEndDateAsDateTime()?->format('Y-m-d H:i:s T') ?? 'null'));
			//logDebug("Object: ".serialize($ctCalEntry));
			global $wpctsync_tablename;
			if ($isRepeating) {
				$sql= $wpdb->prepare('SELECT * FROM `'.$wpctsync_tablename.'` WHERE `ct_id` = %d and ct_repeating=1 '
					. 'and event_start = %s ;', array($ctCalEntry->getId(), date_format( date_create($ctCalEntry->getStartDate()), 'Y-m-d H:i:s' )));
			} else {
				$sql= $wpdb->prepare('SELECT * FROM `'.$wpctsync_tablename.'` WHERE `ct_id` = %d ;', array($ctCalEntry->getId()));
			}
			logDebug("SQL: " . $sql);
			$result= $wpdb->get_results($sql);
			$addMode= false;
			$ct_image_id= null; // CT file id of image
			$wp_image_id= null; // WP attachment id of post image
			$ct_flyer_id= null; // CT file id of flyer
			$wp_flyer_id= null; // WP flyer attachment id
			$newCtImageID= null;
			$newWPImageID= null;
			$currentThumbId= null; // current featured image attachment id (only set when re-checking the image)
			$newCTFlyerId= null;
			$newWPFlyerId= null;
			// logDebug(serialize($result));
			if (sizeof($result) == 1) {
				// We did already map it
				logDebug("Found mapping for ct id: ".$ctCalEntry->getId()." so already synched in the past");
				$event= em_get_event($result[0]->wp_id);
				// Make sure we are an event
				// Note: Changed from "event" to "single" in Events Manager 7.1+ to avoid confusion with CPTs
				$event->event_type= "single";
				$event->event_archetype= "event"; // Required for Events Manager 7.2+
				if ($event->ID != null ){
					// OK, still existing, make sure it's not in trash
					// logDebug(serialize($event));
					if ($event->status == -1) {
						// Is deleted
						logInfo("Event is in wp trash, removing from mapping ct id: ". $ctCalEntry->getId());
						if ($isRepeating) {
							$wpdb->query($wpdb->prepare(
								"DELETE FROM `{$wpctsync_tablename}` WHERE ct_id = %d AND event_start = %s",
								$ctCalEntry->getId(),
								date_format(date_create($ctCalEntry->getStartDate()), 'Y-m-d H:i:s')
							));
						} else {
							$wpdb->query($wpdb->prepare(
								"DELETE FROM `{$wpctsync_tablename}` WHERE ct_id = %d",
								$ctCalEntry->getId()
							));
						}
						$event= new EM_Event(false);
						$event->event_type= "single";
						$event->event_archetype= "event"; // Required for Events Manager 7.2+
						$addMode= true;
					} else {
						logDebug("Event status in wordpress ". $event->event_status);
						$addMode= false;
						$ct_image_id= $result[0]->ct_image_id;
						$wp_image_id= $result[0]->wp_image_id;
						$ct_flyer_id= $result[0]->ct_flyer_id;
						$wp_flyer_id= $result[0]->wp_flyer_id;
					}
				} else {
					// No longer found, deleted?
					logInfo("Event no longer found in wp, removing from mapping, ct id: ".$ctCalEntry->getId());
					if ($isRepeating) {
						$wpdb->query($wpdb->prepare(
							"DELETE FROM `{$wpctsync_tablename}` WHERE ct_id = %d AND event_start = %s",
							$ctCalEntry->getId(),
							date_format(date_create($ctCalEntry->getStartDate()), 'Y-m-d H:i:s')
						));
					} else {
						$wpdb->query($wpdb->prepare(
							"DELETE FROM `{$wpctsync_tablename}` WHERE ct_id = %d",
							$ctCalEntry->getId()
						));
					}
					$addMode= true;
				}
			} else {
				logDebug("No mapping for event ".$ctCalEntry->getId()." found, so create a new one");
				$event= new EM_Event(false);
				$event->event_type= "single";
				$event->event_archetype= "event"; // Required for Events Manager 7.2+
				$addMode= true;
			}
			//logDebug("Query result: ".serialize($result));
			//logDebug("Query result size: ".sizeof($result));
			// logDebug(serialize($ctCalEntry));
			if ($ctCalEntry->getAddress() != null) {
				$locationID= getCreateLocation($ctCalEntry->getAddress());
				if (isset($locationID)) {
					$event->location_id= $locationID;
				}
			}
			$event->event_timezone= wp_timezone_string(); // Fix it to the default WP default timezone
			// Titles must not contain markup; the caption comes from ChurchTools (untrusted)
			$event->event_name= sanitize_text_field($ctCalEntry->getCaption());

			//Cache link and information
			$ctLink = $ctCalEntry->getLink();
			if ($ctLink !== null && strlen(trim($ctLink)) > 0) {
				if (!(str_starts_with($ctLink, "http://") || (str_starts_with($ctLink, "https://")))) {
					$ctLink = "https://" . $ctLink;
				}
			}
			// ChurchTools delivers the description as Markdown (headings, lists,
			// quotes, code blocks, bold/italic): convert it to HTML for Events Manager.
			// Sanitised with wp_kses_post() below.
			$ctInfo = ctwpsync_description_to_html($ctCalEntry->getInformation());
			//When the link is set, attempt to embed it into the information text
			if (!empty($ctLink)) {
				logDebug("Found link to insert ".$ctLink);
				$count = 0;
				//Tries to replace "#LINK:Link-Title:#" with a html link. $count is updated to check whether the call succeeded
				$infoAndLink = preg_replace_callback('/#LINK:(.*?):#/', function($matches) use ($ctLink) {
					return '<a href="' . esc_url($ctLink) . '" target="_blank">' . esc_html($matches[1]) . '</a>';
				}, $ctInfo, 1, $count);
				if ($count == 0) {
					//Did not succeed, simply append the link at the end of the text
					$infoAndLink = $ctInfo . "<br>\n".'<a href="' . esc_url($ctLink) . '" target="_blank">Link</a>';
					logDebug("Adding link at the bottom of the text ".$ctLink);
				} else {
					logDebug("Replaced text $count time(s) with link ".$ctLink);
				}
				//Set text with link in WP event.
				// wp_kses_post() strips scripts/event handlers but keeps safe formatting
				// (a, br, strong, img, ...); the information text comes from ChurchTools
				// (untrusted) and is rendered as HTML by Events Manager, so it must be
				// sanitized to prevent stored XSS on the public event page.
				$event->post_content = wp_kses_post($infoAndLink);
			} else {
				//Link is empty, just use the text (sanitized, see above)
				$event->post_content = wp_kses_post($ctInfo);
			}

			if ($ctCalEntry->getAllDay() === "true") {
				$sDate= \DateTime::createFromFormat('Y-m-d', $ctCalEntry->getStartDate(), new DateTimeZone('UTC'));
			} else {
				$sDate= \DateTime::createFromFormat('Y-m-d\TH:i:s+', $ctCalEntry->getStartDate(), new DateTimeZone('UTC'));
			}
			if ($sDate === false) {
				logError("Invalid start date format for ct_id " . $ctCalEntry->getId() . ": " . $ctCalEntry->getStartDate());
				$wpdb->query('COMMIT');
				return;
			}
			// Look into event and resources
			$combinedAppointment = null;
			try {
				$combinedAppointment = CombinedAppointmentRequest::forAppointment($ctCalEntry->getCalendar()->getId(), $ctCalEntry->getId(), $sDate->format('Y-m-d'))->get();
			} catch (\CTApi\Exceptions\CTRequestException $e) {
				logError("Failed to fetch combined appointment for ct_id " . $ctCalEntry->getId() . ": " . $e->getMessage());
			}
			if ($combinedAppointment != null) {
				logDebug("Found combined appointment");
				$ctEvent= $combinedAppointment->getEvent();
				if ($ctEvent != null) {
					logDebug("Found associated event to appointment");
					// Has associated event
					$eventId= $ctEvent->getId();
					if ($eventId != null ){
						logDebug("Found ct event with ID ".$eventId);
						$eventFiles = null;
						try {
							$eventFiles = FileRequest::forEvent($eventId)->get();
						} catch (\CTApi\Exceptions\CTRequestException $e) {
							logError("Failed to fetch files for event " . $eventId . ": " . $e->getMessage());
						}
						if ($eventFiles != null) {
							foreach ($eventFiles as $ctFile) {
								if ($ctFile->getName() != null && str_contains(strtolower($ctFile->getName()), "flyer")) {
									logDebug("Found flyer to attach ".$ctFile->getId()." with name ". $ctFile->getName(). " fileURL: ".$ctFile->getFileUrl());
									$mappedFlyerStamp= $wp_flyer_id != null ? get_post_meta($wp_flyer_id, '_ctwpsync_ct_flyer_id', true) : '';
									if ($ctFile->getId() == $ct_flyer_id && $wp_flyer_id != null && get_post($wp_flyer_id)
										&& ($mappedFlyerStamp === '' || (string) $mappedFlyerStamp === (string) $ctFile->getId())) {
										// Already found and mapped
										logDebug("Found flyer already attached ".$ctFile->getId()." ct_flyer_id ". $ct_flyer_id . " and wp_flyer_id ".$wp_flyer_id);
										// Backfill the CT-file-id stamp so future syncs of other
										// events can find and reuse this single attachment.
										update_post_meta($wp_flyer_id, '_ctwpsync_ct_flyer_id', $ctFile->getId());
										$event->post_content= addFlyerLink($event->post_content, $wp_flyer_id);
									} else {
										$newCTFlyerId= $ctFile->getId();
										// Library-wide de-duplication: if this CT file was already
										// imported (by any event / repeating occurrence), reuse that
										// single shared attachment instead of sideloading a fresh copy
										// (which media_handle_sideload would rename to flyer-1.pdf, ...).
										$existingFlyer= get_attachment_id_by_ct_flyer_id($newCTFlyerId);
										if ($existingFlyer) {
											logDebug("Reusing existing flyer attachment ".$existingFlyer." for CT file id ".$newCTFlyerId.", skipping download");
											$newWPFlyerId= $existingFlyer;
											$event->post_content= addFlyerLink($event->post_content, $newWPFlyerId);
										} else {
											// Download from CT and add to media library
											$newWPFlyerId= downloadFlyerToMediaLibrary($ctFile, $sDate->format('Y/m'));
											if ($newWPFlyerId) {
												// Stamp the CT file id for future reuse (see above).
												update_post_meta($newWPFlyerId, '_ctwpsync_ct_flyer_id', $newCTFlyerId);
												$event->post_content= addFlyerLink($event->post_content, $newWPFlyerId);
											} else {
												logError("Error in media wp upload");
												// Don't record the new CT flyer id as synced, or the next
												// sync would treat the previous flyer as the current one.
												$newCTFlyerId= null;
											}
										}
									}
									// Only the first attachment with Flyer in the name
									break;
								}
							}
						}
					}
				}
			}

			// $event->status= 0; // Publish entry would be 1 (Does not work at the moment...???)
			if ($ctCalEntry->getAllDay() === "true") {
				$sDate= \DateTime::createFromFormat('Y-m-d', $ctCalEntry->getStartDate(), new DateTimeZone('UTC'));
				$eDate= \DateTime::createFromFormat('Y-m-d', $ctCalEntry->getEndDate(), new DateTimeZone('UTC'));
				if ($sDate === false || $eDate === false) {
					logError("Invalid date format for all-day event ct_id " . $ctCalEntry->getId() . ": start=" . $ctCalEntry->getStartDate() . ", end=" . $ctCalEntry->getEndDate());
					$wpdb->query('COMMIT');
					return;
				}
				logDebug("StartDate: ".$sDate->format('Y-m-d H:i:s'));
				$event->event_start_date= $sDate->format('Y-m-d');
				$event->event_end_date= $eDate->format('Y-m-d');
				$event->event_all_day= 1;
			} else {
				// Parse dates with timezone awareness using the complete ISO 8601 format
				// ChurchTools sends dates with timezone offset (e.g., 2025-10-25T08:00:00+02:00)
				// We need to parse them properly to respect the timezone information
				$sDate = new \DateTime($ctCalEntry->getStartDate());
				$eDate = new \DateTime($ctCalEntry->getEndDate());
				logDebug("EndDate without TZ conversion: ".$eDate->format('Y-m-d H:i:s T'));
				
				// Convert to WordPress timezone
				logDebug("Wordpress timezone: ".wp_timezone_string());
				$wpTimezone = new DateTimeZone(wp_timezone_string());
				$sDate->setTimezone($wpTimezone);
				
				// WORKAROUND for DST issue in ChurchTools API library
				// (https://github.com/5pm-HDH/churchtools-api/issues/227)
				// When an event spans DST transition (summer->winter), the end time
				// is incorrectly pre-converted by the library, causing a 1-hour offset.
				// We detect this by checking if the start and end dates have different DST offsets.
				$originalEndDate = new \DateTime($ctCalEntry->getEndDate());
				$startDateInWpTz = clone $sDate;
				$endDateInWpTz = clone $originalEndDate;
				$endDateInWpTz->setTimezone($wpTimezone);
				
				// Check if DST offset changed between start and end
				$startOffset = $startDateInWpTz->getOffset();
				$endOffset = $endDateInWpTz->getOffset();
				
				if ($startOffset != $endOffset) {
					logDebug("DST transition detected - Start offset: ".$startOffset.", End offset: ".$endOffset);
					// The ChurchTools API has already incorrectly adjusted the end time
					// We need to correct this by adding back the difference
					$offsetDiff = $endOffset - $startOffset;
					logDebug("Applying DST correction: adding ".$offsetDiff." seconds to end time");
					$endDateInWpTz->modify("+{$offsetDiff} seconds");
					$eDate = $endDateInWpTz;
					logDebug("Corrected EndDate: ".$eDate->format('Y-m-d H:i:s T'));
				} else {
					$eDate->setTimezone($wpTimezone);
				}
				
				logDebug("StartDate: ".$sDate->format('Y-m-d H:i:s T'));
				logDebug("EndDate: ".$eDate->format('Y-m-d H:i:s T'));
				$event->event_start_date= $sDate->format('Y-m-d');
				$event->event_end_date= $eDate->format('Y-m-d');
				logDebug("StartTime: ".$sDate->format('H:i:s'));
				$event->event_start_time= $sDate->format('H:i:s');
				$event->event_end_time= $eDate->format('H:i:s');
				$event->event_all_day= 0;
			}
			$imageURL= null;
			$imageName= null;
			if ($ctCalEntry->getImage() != null) {
				// Handle image from ct calendar entry
				$newCtImageID= $ctCalEntry->getImage()->getId();
				$imageOutOfDate= false;
				if (!$addMode && $ct_image_id != null && $ct_image_id == $newCtImageID && empty($config->emImageAttr)) {
					// The mapping says the image is unchanged, but make sure the featured
					// image really is the attachment imported for this CT image. Before
					// 1.5.3 a replaced CT image with the same filename was resolved to the
					// old attachment by filename, leaving the old picture on the event
					// forever while the mapping already held the new CT image id.
					$currentThumbId= (int) get_post_thumbnail_id($event->ID) ?: null;
					$thumbCtImageIds= $currentThumbId ? ctwpsync_get_ct_image_ids($currentThumbId) : [];
					if (!in_array((string) $newCtImageID, $thumbCtImageIds, true)) {
						logInfo("Featured image of ct id ".$ctCalEntry->getId()." (attachment ".($currentThumbId ?? 'none').") does not match CT image id ".$newCtImageID.", re-checking image");
						$imageOutOfDate= true;
					} else {
						ctwpsync_image_md5($currentThumbId); // backfill the content fingerprint (once)
					}
					if (!$imageOutOfDate && $currentThumbId && get_post_meta($currentThumbId, '_ctwpsync_sizes_pending', true)) {
						// A previous run was killed while generating this image's sizes
						logInfo("Finishing interrupted image sizes of attachment ".$currentThumbId." for ct id ".$ctCalEntry->getId());
						$pendingImageId= $currentThumbId;
					}
				}
				if ($addMode || $ct_image_id == null || $ct_image_id != $newCtImageID || $imageOutOfDate) {
					$imageURL= $ctCalEntry->getImage()->getImageUrl() . "?crop=original";
					$imageName= $ctCalEntry->getImage()->getName();

					logDebug("Found image in CT: ". $imageURL." filename: ".$imageName);
	//                if (has_post_thumbnail($event->id)) {
	//                    logDebug("Has thumbnail");
	//                    $image= get_post_thumbnail_id( $event->id, 'full' );
	//                    //$image = wp_get_attachment_image_src( get_post_thumbnail_id( $event->id, 'single-post-thumbnail'));
	//                    logDebug(serialize($image));
	//                } else {
	//                    logDebug("No thumbnail");
	//                }
				}
			}
			// Fix for Events Manager 5.8+ and 7.x - RSVP must be explicitly set to false
			$event->event_rsvp = false;

			// Save event image URL to custom attribute, if enabled
			$img_attr_name = $config->emImageAttr;
			if ($imageURL !== null && !empty($img_attr_name)) {
				// Image embedding enabled, store URL instead of downloading image
				$event->event_attributes[$img_attr_name] = $imageURL;
				logDebug("Stored image URL {$imageURL} for {$imageName} in custom attribute {$img_attr_name}");
			}

			$saveResult= $event->save();
			if ($saveResult) {
				logDebug("Saved ct event id: " . $ctCalEntry->getId() . " WP event ID " . $event->event_id . " post id: " . $event->ID);

				// Set post_status to 'publish' so the event is displayed on the website
				// This is especially important for Events Manager 7.x
				wp_update_post(array(
					'ID' => $event->post_id,
					'post_status' => 'publish'
				));

				if ( $imageURL != null && empty( $img_attr_name ) ) {
					// image embedding is disabled, download the image (or reuse a
					// previously-imported attachment for the same CT image id)
					$newWPImageID = downloadEventImage( $imageURL, $imageName, $event->ID, $sDate, $config->url, $newCtImageID, $currentThumbId );
					logDebug("Attached image ".$imageName." from ".$imageURL." as attachement ".$newWPImageID);
					if ($newWPImageID == null) {
						// Don't record the CT image id as synced when the image could not be
						// imported, so the next sync tries again instead of skipping it.
						$newCtImageID= null;
					} else {
						$pendingImageId= $newWPImageID;
					}
				}
				if ($addMode) {
					// Keeps track of ct event id and wp event id for subsequent updates+deletions
					if (!$wpdb->insert($wpctsync_tablename, array(
						'ct_id' => $ctCalEntry->getId(),
						'wp_id' => $event->event_id,
						'ct_image_id' => $newCtImageID,
						'wp_image_id' => $newWPImageID,
						'ct_flyer_id' => $newCTFlyerId,
						'wp_flyer_id' => $newWPFlyerId,
						'last_seen' => date('Y-m-d H:i:s'),
						'event_start' => $ctCalEntry->getStartDate(),
						'event_end' => $ctCalEntry->getEndDate(),
						'ct_repeating' => $isRepeating ? 1 : 0
						)))
						{
							logError("Error inserting mapping: ".$wpdb->last_error);
					}
				} else {
					// Update last seen time stamp to flag as "still existing"
					$updateData = ['last_seen' => date('Y-m-d H:i:s')];
					$updateFormat = ['%s'];

					if ($newCtImageID != null) {
						$updateData['ct_image_id'] = $newCtImageID;
						$updateFormat[] = '%d';
					}
					if ($newWPImageID != null) {
						$updateData['wp_image_id'] = $newWPImageID;
						$updateFormat[] = '%d';
					}
					if ($newCTFlyerId != null) {
						$updateData['ct_flyer_id'] = $newCTFlyerId;
						$updateFormat[] = '%d';
					}
					if ($newWPFlyerId != null) {
						$updateData['wp_flyer_id'] = $newWPFlyerId;
						$updateFormat[] = '%d';
					}

					$whereData = ['ct_id' => $ctCalEntry->getId()];
					$whereFormat = ['%d'];

					if ($isRepeating) {
						$whereData['event_start'] = date_format(date_create($ctCalEntry->getStartDate()), 'Y-m-d H:i:s');
						$whereFormat[] = '%s';
					}

					$wpdb->update($wpctsync_tablename, $updateData, $whereData, $updateFormat, $whereFormat);
					logDebug("Updated mapping for ct_id: " . $ctCalEntry->getId());
				}
				// Handle event categories from resource type and CT tags
				updateEventCategories($calendars_categories_mapping, $resourcetype_for_categories, $ctCalEntry, $event, $combinedAppointment, $config->enableTagCategories);
			} else {
				$errors = $event->get_errors();
				$errorDetails = !empty($errors) ? ' Errors: ' . implode(', ', $errors) : '';
				logError("Saving new event failed for ct id: ".$ctCalEntry->getId()." name: ".$ctCalEntry->getCaption().$errorDetails);
			}
		} else {
			// Perhaps we need to remove it, since visibility has changed
			global $wpctsync_tablename;
			global $wpdb;
			if ($isRepeating) {
				$result = $wpdb->get_results($wpdb->prepare(
					"SELECT * FROM `{$wpctsync_tablename}` WHERE `ct_id` = %d AND event_start = %s",
					$ctCalEntry->getId(),
					date_format(date_create($ctCalEntry->getStartDate()), 'Y-m-d H:i:s')
				));
			} else {
				$result = $wpdb->get_results($wpdb->prepare(
					"SELECT * FROM `{$wpctsync_tablename}` WHERE `ct_id` = %d",
					$ctCalEntry->getId()
				));
			}
			$addMode= false;
			if (sizeof($result) == 1) {
				// We did already map it
				logInfo("Found mapping for ct id: ".$ctCalEntry->getId());
				$event= em_get_event($result[0]->wp_id);
				if ($event->ID != null ){
					// Is in events table, so delete it
					$event->delete();
				}
				if ($isRepeating) {
					logDebug("Deleting mapping entry for ct_id: ".$ctCalEntry->getId()." start date: ".date_format( date_create($ctCalEntry->getStartDate()), 'Y-m-d H:i:s' ));
					$wpdb->query($wpdb->prepare(
						"DELETE FROM `{$wpctsync_tablename}` WHERE ct_id = %d AND event_start = %s",
						$ctCalEntry->getId(),
						date_format(date_create($ctCalEntry->getStartDate()), 'Y-m-d H:i:s')
					));
				} else {
					logDebug("Deleting mapping entry for ct_id: ".$ctCalEntry->getId());
					$wpdb->query($wpdb->prepare(
						"DELETE FROM `{$wpctsync_tablename}` WHERE ct_id = %d",
						$ctCalEntry->getId()
					));
				}
			}        
		}
		// commit everything
		$wpdb->query('COMMIT');
		if ($pendingImageId) {
			ctwpsync_finish_image_sizes((int) $pendingImageId);
		}
	} 
	catch (Exception $e)
	{
		// Make sure to revert if an exception happens
		$wpdb->query('ROLLBACK');
		throw $e;
	}
}

/**
 * Find an existing location or create a new one and return the location id to associate with the event
 *
 * @param Address|null $appointmentAddress The appointment address
 * @return int|null Location id, either a found location or a newly created one
 */
function getCreateLocation(?Address $appointmentAddress): ?int {
     if ($appointmentAddress !== null) {
         // logDebug("CT Location address is: ".serialize($appointmentAddress));
	 $meetingAt = $appointmentAddress->getMeetingAt(); // Ortsangabe (Zentrum Ipsach etc.)
	 if (empty($meetingAt)) {
		 if(!empty($appointmentAddress->getStreet()))
			 $meetingAt = $appointmentAddress->getStreet();
		 elseif(!empty($appointmentAddress->getCity()))
			 $meetingAt = $appointmentAddress->getCity();
		 else
			 $meetingAt = "undefined";

	 }
         $appointmentAddress->getAddition(); // Weitere Ortsangabe
         $appointmentAddress->getStreet(); // Strasse
         $appointmentAddress->getZip(); // PLZ
         $appointmentAddress->getCity(); // Ort
         $appointmentAddress->getDistrict(); // Kanton
         $appointmentAddress->getCountry(); // Land 2-ISO code
         $appointmentAddress->getLatitude(); // Latitude
         $appointmentAddress->getLongitude(); // Longitude
         
         $emLocations= EM_Locations::get();
         $matchedLocation= null;
         // The address comes from ChurchTools (untrusted) and Events Manager prints
         // location fields as HTML, so everything written to a location is reduced
         // to plain text (sanitize_text_field) to prevent stored XSS. Locations are
         // therefore compared against the sanitised value too; the raw comparison
         // keeps matching locations stored by earlier versions.
         $sameText= static function ($ctValue, $emValue): bool {
             $ctValue= (string) $ctValue;
             $emValue= (string) $emValue;
             return $ctValue == $emValue || sanitize_text_field($ctValue) == $emValue;
         };
         foreach ($emLocations as $key => $emLocation) {
             // Use the full property names: Events Manager only maps a few short
             // names (name, id, slug, ...). "->town" / "->postcode" are not among
             // them and always read as null, so a location with a town or postcode
             // was never matched and a duplicate was created instead.
             if ($sameText($meetingAt, $emLocation->location_name) &&
                 $sameText($appointmentAddress->getCity(), $emLocation->location_town) &&
                 $sameText($appointmentAddress->getZip(), $emLocation->location_postcode) &&
                 $sameText($appointmentAddress->getCountry(), $emLocation->location_country)
                 ) {
                    // Several identical locations may exist (created by the bug
                    // above): always reuse the oldest one.
                    if ($matchedLocation === null || (int) $emLocation->location_id < (int) $matchedLocation->location_id) {
                        $matchedLocation= $emLocation;
                    }
             }
         }
         if ($matchedLocation != null) {
            logDebug("Location found: ".$meetingAt." ".$appointmentAddress->getZip()." ".$appointmentAddress->getCity()." ".$appointmentAddress->getCountry());
            ctwpsync_fill_location_street($matchedLocation, $appointmentAddress->getStreet());
            return $matchedLocation->id;
         } else {
             logInfo("Creating new location for ".$meetingAt." ".$appointmentAddress->getZip()." ".$appointmentAddress->getCity()." ".$appointmentAddress->getCountry());
             // Create new location
             $newLocation= new EM_Location();
             // Plain text only, see the note at $sameText above
             $newLocation->name= sanitize_text_field((string) $meetingAt);
             $newLocation->location_address= sanitize_text_field((string) $appointmentAddress->getStreet());
             $newLocation->location_town= sanitize_text_field((string) $appointmentAddress->getCity());
             $newLocation->location_postcode= sanitize_text_field((string) $appointmentAddress->getZip());
             $newLocation->location_state= sanitize_text_field((string) $appointmentAddress->getDistrict());
             $newLocation->location_country= sanitize_text_field((string) $appointmentAddress->getCountry());
             $latitude= $appointmentAddress->getLatitude();
             $longitude= $appointmentAddress->getLongitude();
             $newLocation->location_latitude= is_numeric($latitude) ? (float) $latitude : null;
             $newLocation->location_longitude= is_numeric($longitude) ? (float) $longitude : null;
             $newLocation->save();
             return $newLocation->id;
         }
     }
}

/**
 * Fill in the street of an existing location that has none.
 *
 * Up to 1.6.1 the sync dropped the street of every location it created. Such a
 * location gets the street of the ChurchTools address once it is matched again.
 * A street that is already set (by the sync or by an editor) is never changed.
 *
 * Only the address is written, directly to the two places Events Manager keeps it
 * (its locations table and the "_location_address" post meta). EM_Location::save()
 * / save_meta() are deliberately not used: they rewrite the whole location, can
 * change its publish status and delete custom attributes that were not loaded.
 *
 * @param EM_Location $location The matched location
 * @param string|null $street   Street of the ChurchTools address
 */
function ctwpsync_fill_location_street($location, ?string $street): void {
	global $wpdb;
	// Untrusted text from ChurchTools, printed as HTML by Events Manager: plain text only
	$street = sanitize_text_field((string) $street);
	$locationId = (int) $location->location_id;
	if ($street === '' || $locationId <= 0 || trim((string) $location->location_address) !== '') {
		return;
	}
	$updated = $wpdb->update(
		EM_LOCATIONS_TABLE,
		array('location_address' => $street),
		array('location_id' => $locationId),
		array('%s'),
		array('%d')
	);
	if ($updated === false) {
		logError("Could not set the street of location " . $locationId . ": " . $wpdb->last_error);
		return;
	}
	if (!empty($location->post_id)) {
		update_post_meta((int) $location->post_id, '_location_address', $street);
	}
	$location->location_address = $street;
	wp_cache_delete($locationId, 'em_locations');
	logInfo("Filled in the missing street of location " . $locationId . " (" . $location->location_name . "): " . $street);
}

/**
 * Update/create event categories based on the churchtool resources assigned to the appointment
 *
 * @param array $calendars_categories_mapping Calendar to category mapping
 * @param int $resourcetype_for_categories Resource type ID for categories
 * @param Appointment $ctCalEntry ChurchTools calendar entry
 * @param EM_Event $event Events Manager event
 * @param CombinedAppointment|null $combinedAppointment Combined appointment with bookings
 * @param bool $enableTagCategories Whether to sync CT appointment tags as categories
 */
function updateEventCategories(
    array $calendars_categories_mapping,
    int $resourcetype_for_categories,
    Appointment $ctCalEntry,
    EM_Event $event,
    ?CombinedAppointment $combinedAppointment,
    bool $enableTagCategories = false
): void {

	$desiredCategories= [];
	if ($calendars_categories_mapping[$ctCalEntry->getCalendar()->getId()] != null) {
		// Add category via calendar id source
		logDebug('Found category by calendar ID '.$calendars_categories_mapping[$ctCalEntry->getCalendar()->getId()]);
		array_push($desiredCategories, $calendars_categories_mapping[$ctCalEntry->getCalendar()->getId()]);
	} else {
		logDebug('No category found by calendar ID ' . $ctCalEntry->getCalendar()->getId() . ' mapping: ' . json_encode($calendars_categories_mapping));
	}

    if ($resourcetype_for_categories > 0) {
        logDebug("Using resources of type ".$resourcetype_for_categories." for wordpress categories");
        // So we retrieve the resources booked with this calendar entry
        // logDebug("Got combined appointment ".serialize($combinedAppointment));
        if ($combinedAppointment != null ) {
            // Now process the resource bookings (if any)
            $allBookings= $combinedAppointment->getBookings();
            foreach ($allBookings as $key => $booking) {
                $thisResource= $booking->getResource();
                if ($thisResource->getResourceTypeId() == $resourcetype_for_categories) {
                    // Include this as a category
                    logDebug("Found resource with id ".$thisResource->getId(). " name: ".$thisResource->getName());
                    array_push($desiredCategories, $thisResource->getName());
                }
            }
        }
	}

    // Add categories from ChurchTools appointment tags
    if ($enableTagCategories) {
        $ctTags = $ctCalEntry->getTags();
        if (!empty($ctTags)) {
            foreach ($ctTags as $ctTag) {
                $tagName = $ctTag->getName();
                if (!empty($tagName)) {
                    logDebug("Adding category from CT tag: " . $tagName);
                    array_push($desiredCategories, $tagName);
                }
            }
        } else {
            logDebug("No tags found for appointment " . $ctCalEntry->getId());
        }
    }
	if (sizeof($desiredCategories) > 0) {
		$wpDesiredCategories= [];
		foreach ($desiredCategories as $dcKey => $desiredCategory) {
			// In WordPress 4.5+, the taxonomy parameter must be an array
			$taxFilter = array( 'taxonomy' => array(EM_TAXONOMY_CATEGORY), 'name' => $desiredCategory, 'hide_empty' => false);
			$wpCategories= get_terms($taxFilter);
			// logDebug("Results: ".sizeof($wpCategories));
			if (is_wp_error($wpCategories)) {
				logError("Error getting terms for category ".$desiredCategory.": ".$wpCategories->get_error_message());
			} elseif (sizeof($wpCategories) >= 1) {
				logDebug("Found matching wp category: ".$desiredCategory . " wp: ".$wpCategories[0]->term_id);
				array_push($wpDesiredCategories, $wpCategories[0]->term_id);
			} else {
				logInfo("Need to create category: ".$desiredCategory);
				$newTerm= wp_insert_term($desiredCategory, EM_TAXONOMY_CATEGORY);
				if (is_array($newTerm)) {
					array_push($wpDesiredCategories, $newTerm["term_id"]);
				} else {
					logError("Failed inserting new event category ".$desiredCategory." Error: ".$newTerm->get_error_message());
				}
			}
			wp_set_post_terms($event->ID, $wpDesiredCategories, EM_TAXONOMY_CATEGORY);
		}
	}
}

/**
 * Remove no longer existing/found entries
 * We only look for entries in the future (Or more precise the >= $startDate)
 *
 * @param string $startDate Only look at events starting >= $startDate
 * @param string $processingStart All records with lastSeen < $processingStart are no longer existing
 */
function cleanupOldEntries(string $startDate, string $processingStart): void {
    global $wpctsync_tablename;
    global $wpdb;
    $result = $wpdb->get_results($wpdb->prepare(
        "SELECT * FROM `{$wpctsync_tablename}` WHERE `event_start` >= %s AND last_seen < %s",
        $startDate,
        $processingStart
    ));
    // logDebug("Found ".sizeof($result).' events to delete');
    // Now process all deletions
    foreach ($result as $key => $toDelRecord) {
        $delID = $toDelRecord->id; // PK in sync table
        $ctID = $toDelRecord->ct_id; // CT appointment id in sync table
        $wpEventID = $toDelRecord->wp_id; // WP event id
        // logDebug("Deleting wp event with id ".$wpEventID);
        $toDelEvent = new EM_Event($wpEventID);
        if ($toDelEvent != null) {
            $toDelEvent->delete(false);
        }
        logDebug("Deleting mapping entry for ct_id: ".$ctID." via PK id: ".$delID);
        $wpdb->query($wpdb->prepare(
            "DELETE FROM `{$wpctsync_tablename}` WHERE id = %d",
            $delID
        ));
    }
}

/**
 * Download and attach an event image
 *
 * @param string $fileURL URL to download the image from
 * @param string $fileName Name of the file to download
 * @param int $postID WordPress post ID to attach to
 * @param \DateTime $eventDate Event date for organizing uploads
 * @param string $ctBaseUrl Expected ChurchTools base URL for SSRF protection
 * @param int|null $ctImageId ChurchTools file id of the image, used for library-wide de-duplication
 * @param int|null $currentAttachmentId The event's current featured image, reused (and stamped) if it is byte-identical
 * @return int|null Attachment ID or null on failure
 */
function downloadEventImage(string $fileURL, string $fileName, int $postID, \DateTime $eventDate, string $ctBaseUrl = '', ?int $ctImageId = null, ?int $currentAttachmentId = null): ?int {
	if (!empty($ctBaseUrl) && !str_starts_with($fileURL, $ctBaseUrl)) {
		logError("Refused to download image from untrusted URL: " . $fileURL);
		return null;
	}

	// Primary de-duplication: if this ChurchTools image has already been imported
	// (as any attachment, in any month folder), reuse that single shared attachment
	// instead of downloading a fresh copy. This prevents WordPress from creating
	// "name-1.jpg", "name-2.jpg", ... duplicates (each with a full set of thumbnails)
	// when the same CT image is used by many events / repeating occurrences.
	if ($ctImageId !== null) {
		$existingId = get_attachment_id_by_ct_image_id($ctImageId);
		if ($existingId) {
			logDebug("Reusing existing attachment {$existingId} for CT image id {$ctImageId}, skipping download");
			set_post_thumbnail( $postID, $existingId );
			ctwpsync_image_md5($existingId); // backfill the content fingerprint
			return $existingId;
		}
	}

	$uploadPart= $eventDate->format('Y/m');
	// Get upload dir
	$upload_dir    = wp_upload_dir();
	// logDebug("Upload dir: ".serialize($upload_dir));
	$upload_folder = $upload_dir['basedir'];
	// logDebug("Upload folder: ".$upload_folder);

	// Set filename, incl path
	$sanFileName= sanitize_file_name($fileName);
	$fullFilename = "{$upload_folder}/{$uploadPart}/{$sanFileName}";

	// Bound the download so a slow/hung image URL can't stall the whole sync
	// (plain file_get_contents would otherwise wait up to default_socket_timeout,
	// 60s, per image — costly on a large initial sync with many images).
	$downloadContext = stream_context_create([
		'http' => ['timeout' => 30],
		'https' => ['timeout' => 30],
	]);
	$fileContent = @file_get_contents($fileURL, false, $downloadContext);
	if ($fileContent === false) {
		logError("Failed to download image from " . $fileURL);
		return null;
	}

	// Defense in depth: only accept known raster image types, regardless of
	// WordPress' upload filtering. The filename/extension comes from ChurchTools
	// (untrusted), so validate both the extension and the actual file contents
	// before writing anything into the uploads directory.
	$allowedImageExtensions = ['jpg', 'jpeg', 'png', 'gif', 'webp'];
	$extension = strtolower(pathinfo($sanFileName, PATHINFO_EXTENSION));
	if (!in_array($extension, $allowedImageExtensions, true)) {
		logError("Refused image with disallowed extension '{$extension}': " . $fileName);
		return null;
	}
	if (@getimagesizefromstring($fileContent) === false) {
		logError("Refused download: content is not a valid image: " . $fileURL);
		return null;
	}

	// Secondary de-duplication: the event's current featured image, or an attachment
	// with the same filename in the target month folder. Reuse it only if it is
	// byte-identical to the download — a filename match alone is not enough, because a
	// CT image replaced by a new upload with the same name must not resolve to the old
	// picture. An identical attachment stamped with other CT ids is the same picture
	// uploaded to another appointment, so it just gets this CT id added.
	$contentHash = md5($fileContent);
	$candidates = [];
	// Any image imported by the sync with the same content (fingerprint recorded on
	// import): the same picture uploaded to several CT appointments, each with its own
	// CT image id, is then stored only once.
	$byContent = get_posts([
		'post_type'      => 'attachment',
		'post_status'    => 'inherit',
		'posts_per_page' => 3,
		'fields'         => 'ids',
		'orderby'        => 'ID',
		'order'          => 'ASC',
		'meta_key'       => '_ctwpsync_image_md5',
		'meta_value'     => $contentHash,
	]);
	foreach ($byContent as $id) {
		$candidates[] = (int) $id;
	}
	if ($currentAttachmentId) {
		$candidates[] = $currentAttachmentId;
	}
	if (file_exists($fullFilename)) {
		$byName = get_attachment_id_by_filename($uploadPart, $fileName);
		if ($byName) {
			$candidates[] = (int) $byName;
		}
	}
	foreach (array_unique($candidates) as $candidateId) {
		// Compare against the original upload, not WP's "-scaled" copy of large images.
		// Always verified against the actual file, never trusted from the stored fingerprint.
		$candidateFile = wp_get_original_image_path($candidateId) ?: get_attached_file($candidateId);
		if ($candidateFile && file_exists($candidateFile) && md5_file($candidateFile) === $contentHash) {
			update_post_meta($candidateId, '_ctwpsync_image_md5', $contentHash);
			logDebug("Attachment {$candidateId} ({$candidateFile}) is identical to the CT image, skipping new upload");
			if ($ctImageId !== null) {
				ctwpsync_add_ct_image_id($candidateId, $ctImageId);
			}
			set_post_thumbnail( $postID, $candidateId );
			return $candidateId;
		}
		logDebug("Attachment {$candidateId} differs from the CT image, not reusing it");
	}

	$attachment_id = null;
    $upload_file = wp_upload_bits( $sanFileName, null, $fileContent, $uploadPart);
    if ( ! $upload_file['error'] ) {
	  logDebug("Result of fileupload: " . json_encode($upload_file));
      // if succesfull insert the new file into the media library (create a new attachment post type).
      $wp_filetype = wp_check_filetype($fileName, null );

      $attachment = array(
        'post_mime_type' => $wp_filetype['type'],
        'post_parent'    => $postID,
        'post_title'     => preg_replace( '/\.[^.]+$/', '', $fileName ),
        'post_content'   => '',
        'post_status'    => 'inherit'
      );

      $attachment_id = wp_insert_attachment( $attachment, $upload_file['file'], $postID );

      if ( ! is_wp_error( $attachment_id ) ) {
         // Stamp the CT image id, set the featured image and flag the sizes as pending.
         // The sizes themselves are generated by processCalendarEntry() after its
         // transaction is committed (ctwpsync_finish_image_sizes): that can take 30 s
         // for a large photo, and if the host kills the sync meanwhile, the next run
         // finds this attachment and finishes the missing sizes instead of uploading
         // yet another "name-1.jpg" copy.
         if ( $ctImageId !== null ) {
            ctwpsync_add_ct_image_id( $attachment_id, $ctImageId );
         }
         set_post_thumbnail( $postID, $attachment_id );
         update_post_meta( $attachment_id, '_ctwpsync_image_md5', $contentHash );
         update_post_meta( $attachment_id, '_ctwpsync_sizes_pending', 1 );
       }
    } else {
		logError("Error in file upload: " . ($upload_file['error'] ?? json_encode($upload_file)));
	}
    return is_wp_error($attachment_id) ? null : $attachment_id;
}

/**
 * Download a ChurchTools event file (flyer) and add it to the media library.
 *
 * The file content is fetched here and written under a sanitised name into a private,
 * randomly named temp folder. The library's File::downloadToPath() is deliberately not
 * used: it writes to "<path>/<name>" with the file name exactly as ChurchTools returns
 * it, so a name containing "../" would write outside the temp folder (path traversal),
 * and names with spaces or umlauts never matched the sanitised name read back.
 *
 * @param \CTApi\Models\Common\File\File $ctFile ChurchTools file.
 * @param string $uploadSubPath Upload month folder, e.g. "2026/10".
 * @return int|false Attachment id, or false on failure.
 */
function downloadFlyerToMediaLibrary(\CTApi\Models\Common\File\File $ctFile, string $uploadSubPath): int|false {
	$safeFileName = sanitize_file_name(basename(str_replace('\\', '/', (string) $ctFile->getName())));
	if ($safeFileName === '' || pathinfo($safeFileName, PATHINFO_EXTENSION) === '') {
		logError("Refused flyer with unusable file name: " . $ctFile->getName());
		return false;
	}

	$content = $ctFile->requestFileContent();
	if (!is_string($content) || $content === '') {
		logError("Failed to download flyer " . $ctFile->getId() . " (" . $safeFileName . ")");
		return false;
	}

	$tmpDir = trailingslashit(get_temp_dir()) . 'ctwpsync-' . wp_generate_password(20, false);
	if (!wp_mkdir_p($tmpDir)) {
		logError("Could not create temp folder for flyer " . $safeFileName);
		return false;
	}
	@chmod($tmpDir, 0700);
	$tmpFile = $tmpDir . '/' . $safeFileName;
	try {
		if (file_put_contents($tmpFile, $content) === false) {
			logError("Could not write flyer temp file " . $tmpFile);
			return false;
		}
		logInfo("Downloaded flyer " . $ctFile->getId() . " to " . $tmpFile);
		// media_handle_sideload (inside) moves the temp file into the uploads folder
		return uploadFromLocalFile($tmpFile, $ctFile->getName(), null, null, $uploadSubPath);
	} finally {
		if (file_exists($tmpFile)) {
			@unlink($tmpFile);
		}
		@rmdir($tmpDir);
	}
}

/**
 * Content fingerprint (md5 of the original file) of an image imported by the sync,
 * computed and stored in `_ctwpsync_image_md5` if missing. Lets downloadEventImage()
 * find an identical, already imported image for another CT image id.
 *
 * @param int $attachmentId WordPress attachment id.
 * @return string|null md5, or null if the file is missing.
 */
function ctwpsync_image_md5(int $attachmentId): ?string {
	$md5 = get_post_meta($attachmentId, '_ctwpsync_image_md5', true);
	if (is_string($md5) && $md5 !== '') {
		return $md5;
	}
	$file = wp_get_original_image_path($attachmentId) ?: get_attached_file($attachmentId);
	if (!$file || !is_file($file)) {
		return null;
	}
	$md5 = md5_file($file);
	if ($md5 === false) {
		return null;
	}
	update_post_meta($attachmentId, '_ctwpsync_image_md5', $md5);
	return $md5;
}

/**
 * Generate (or finish generating) the image sizes of an attachment imported by the
 * sync, if they are still flagged as pending (`_ctwpsync_sizes_pending`).
 *
 * WordPress saves the attachment metadata after every generated sub-size, so after a
 * killed run wp_update_image_subsizes() only creates the sizes still missing — every
 * attempt makes progress, even on a host that kills long requests.
 *
 * @param int $attachmentId WordPress attachment id.
 */
function ctwpsync_finish_image_sizes(int $attachmentId): void {
	if (!get_post_meta($attachmentId, '_ctwpsync_sizes_pending', true)) {
		return;
	}
	require_once(ABSPATH . 'wp-admin/includes/image.php');
	$file  = get_attached_file($attachmentId);
	$start = microtime(true);
	logDebug("Generating image sizes for attachment {$attachmentId} ({$file})");
	if (function_exists('set_time_limit')) {
		@set_time_limit(300);
	}
	if (!wp_get_attachment_metadata($attachmentId)) {
		$metadata = wp_generate_attachment_metadata($attachmentId, $file);
		wp_update_attachment_metadata($attachmentId, $metadata);
	} else {
		$result = wp_update_image_subsizes($attachmentId);
		if (is_wp_error($result)) {
			logError("Could not finish image sizes for attachment {$attachmentId}: " . $result->get_error_message());
		}
	}
	delete_post_meta($attachmentId, '_ctwpsync_sizes_pending');
	logDebug(sprintf("Image sizes for attachment %d done in %.1f s (peak memory %.0f MB)",
		$attachmentId, microtime(true) - $start, memory_get_peak_usage(true) / 1048576));
}

/**
 * Log a debug message
 *
 * @param string $message The message to log
 */
function logDebug(string $message): void {
    global $ctwpsync_logger;
    $ctwpsync_logger->debug($message);
}

/**
 * Log an info message
 *
 * @param string $message The message to log
 */
function logInfo(string $message): void {
    global $ctwpsync_logger;
    $ctwpsync_logger->info($message);
}

/**
 * Log an error message
 *
 * @param string $message The message to log
 */
function logError(string $message): void {
    global $ctwpsync_logger;
    $ctwpsync_logger->error($message);
}

/**
 * Upload a file to the media library from a local file
 *
 * @version 1.3
 * @author Radley Sustaire
 * @see https://gist.github.com/RadGH/966f8c756c5e142a5f489e86e751eacb
 *
 * @param string $tmpFile Path to the temporary file
 * @param string|null $title Override the default post_title
 * @param string|null $content Override the default post_content
 * @param string|null $alt Override the default alt text
 * @param string|null $postDate Event month ("Y/m") or a MySQL date; decides the uploads
 *                              year/month folder and becomes the attachment date
 * @return int|false Attachment ID or false on failure
 */
function uploadFromLocalFile(
    string $tmpFile,
    ?string $title = null,
    ?string $content = null,
    ?string $alt = null,
    ?string $postDate = null
): int|false {
	require_once( ABSPATH . "/wp-load.php");
	require_once( ABSPATH . "/wp-admin/includes/image.php");
	require_once( ABSPATH . "/wp-admin/includes/file.php");
	require_once( ABSPATH . "/wp-admin/includes/media.php");
	
    
    $invalidRightsHeader = "Keine ausreichende Berechtigung"; // File starts with this content when rights are missing
    $fileContent = @file_get_contents($tmpFile, false, null, 0, 64);
    if ($fileContent === false) {
        logError("Failed to read local file: " . $tmpFile);
        return false;
    }
    if (str_starts_with($fileContent, $invalidRightsHeader)) {
        logError("Not enough rights to access file ".$tmpFile);
        // wp_delete_file($tmpFile);
        return false;
    }
    //
    // Get the filename and extension ("photo.png" => "photo", "png")
    $extension = pathinfo($tmpFile, PATHINFO_EXTENSION);
    $fileName= pathinfo($tmpFile, PATHINFO_BASENAME);
	
	// An extension is required or else WordPress will reject the upload
	if (strlen($extension) >0 ) {
		// Look up mime type, example: "/photo.png" -> "image/png"
		$mime = mime_content_type( $tmpFile );
		$mime = is_string($mime) ? sanitize_mime_type( $mime ) : false;
		
		// Only allow certain mime types because mime types do not always end in a valid extension (see the .doc example below)
        // We only allow PDF at the moment
		$mime_extensions = array(
			// mime_type         => extension (no period)
//			'text/plain'         => 'txt',
//			'text/csv'           => 'csv',
//			'application/msword' => 'doc',
//			'image/jpg'          => 'jpg',
//			'image/jpeg'         => 'jpeg',
//			'image/gif'          => 'gif',
//			'image/png'          => 'png',
//			'video/mp4'          => 'mp4',
            'application/pdf'    => 'pdf'
		);
		
		if ( isset( $mime_extensions[$mime] ) ) {
			// Use the mapped extension
			$extension = $mime_extensions[$mime];
		}else{
			// Could not identify extension. Clear temp file and abort.
            logError("Wrong media type in " . $tmpFile);
			// wp_delete_file($tmpFile);
			return false;
		}
	} else {
        logError("Missing file extension in " . $tmpFile . " extension: ".$extension);
    }
	
	// Upload by "sideloading": "the same way as an uploaded file is handled by media_handle_upload"
	$args = array(
		'name' => pathinfo($fileName, PATHINFO_FILENAME) . '.' . $extension,
		'tmp_name' => $tmpFile,
	);
	
	// Post data to override the post title, content, and alt text
	$post_data = array();
	if ($title) {
        $post_data['post_title'] = $title;
    }
    if ($content) {
        $post_data['post_content'] = $content;
    }
    if ($postDate) {
        // WordPress uses post_date for the uploads year/month folder AND validates it
        // as the attachment's date: a bare "Y/m" is rejected with "Invalid date."
        // after the file was already moved, so turn it into a full date first.
        if (preg_match('#^(\d{4})[/-](\d{1,2})$#', $postDate, $m) && checkdate((int) $m[2], 1, (int) $m[1])) {
            $post_data['post_date'] = sprintf('%04d-%02d-01 00:00:00', $m[1], $m[2]);
        } elseif (preg_match('/^\d{4}-\d{1,2}-\d{1,2}/', $postDate)) {
            $post_data['post_date'] = $postDate;
        } else {
            logError("Ignoring invalid upload date '" . $postDate . "' for " . $tmpFile);
        }
    }

    // Do the upload
	$attachment_id = media_handle_sideload( $args, 0, null, $post_data );
	
	// Clear temp file
	// wp_delete_file($tmpFile);
	
	// Error uploading
	if (is_wp_error($attachment_id)) {
        logError("Error in uploading " . $tmpFile . ": " . $attachment_id->get_error_message()
            . " (" . $attachment_id->get_error_code() . ")");
        return false;
    }

    // Save alt text as post meta if provided
	if ( $alt ) {
		update_post_meta( $attachment_id, '_wp_attachment_image_alt', $alt );
	}
	
	// Success, return attachment ID
	return (int) $attachment_id;
}

/**
 * Add the flyer link to the post content and return the new post content
 *
 * @param string $postContent The existing post content
 * @param int $wpFlyerId WordPress attachment ID of the flyer
 * @return string The post content with flyer link
 */
function addFlyerLink(string $postContent, int $wpFlyerId): string {
    $flyerLink= wp_get_attachment_url( $wpFlyerId );
    //Tries to replace "#FLYER:Link-Title:#" with a html link. $count is updated to check whether the call succeeded
    $infoAndFlyer = preg_replace_callback('/#FLYER:(.*?):#/', function($matches) use ($flyerLink) {
        return '<a href="' . esc_url($flyerLink) . '" target="_blank">' . esc_html($matches[1]) . '</a>';
    }, $postContent, 1, $count);
    if ($count == 0) {
        //Did not succeed, simply append the link at the end of the text
        $infoAndFlyer = $postContent . "<br>\n".'<a href="' . esc_url($flyerLink) . '" target="_blank">Download Flyer</a>';
        logDebug("Adding link at the bottom of the text ".$flyerLink);
    } else {
        logDebug("Replaced text $count time(s) with link ".$flyerLink);
    }
    logDebug("Wordpress media ID ".$wpFlyerId . " adding link to flyer");
    return $infoAndFlyer;
}

/**
 * Get the attachment ID for an uploaded file by filename
 *
 * @param string $subPath Sub-path like "2025/06"
 * @param string $filename Filename like "MyPicture.png"
 * @return int|false Attachment ID or false if not found
 */
function get_attachment_id_by_filename(string $subPath, string $filename): int|false {
    $query = new WP_Query([
        'post_type' => 'attachment',
        'post_status' => 'inherit',
        'meta_query' => [
            [
                'key' => '_wp_attached_file',
                'value' => $subPath."/".sanitize_file_name($filename),
                'compare' => '='
            ]
        ],
        'posts_per_page' => 1,
        'fields' => 'ids'
    ]);
    
    return $query->posts ? $query->posts[0] : false;
}

/**
 * Get the attachment ID for a previously-imported ChurchTools image by its CT file id.
 *
 * Attachments imported by this plugin are stamped with a `_ctwpsync_ct_image_id`
 * meta value (see downloadEventImage). Looking images up by that id — rather than by
 * filename/path — lets a single attachment be shared across every event that uses the
 * same CT image, regardless of upload month, and prevents "name-1/-2" re-uploads.
 *
 * @param int $ctImageId ChurchTools file id of the image
 * @return int|false Attachment ID or false if not found
 */
function get_attachment_id_by_ct_image_id(int $ctImageId): int|false {
    $query = new WP_Query([
        'post_type' => 'attachment',
        'post_status' => 'inherit',
        'meta_query' => [
            [
                'key' => '_ctwpsync_ct_image_id',
                'value' => $ctImageId,
                'compare' => '='
            ]
        ],
        'posts_per_page' => 1,
        'fields' => 'ids'
    ]);

    return $query->posts ? (int) $query->posts[0] : false;
}

/**
 * Get the attachment ID for a previously-imported ChurchTools event file (flyer) by
 * its CT file id. Parallels get_attachment_id_by_ct_image_id but uses a separate meta
 * key, since event-file ids and appointment-image ids are different id spaces.
 *
 * @param int $ctFlyerId ChurchTools file id of the flyer
 * @return int|false Attachment ID or false if not found
 */
function get_attachment_id_by_ct_flyer_id(int $ctFlyerId): int|false {
    $query = new WP_Query([
        'post_type' => 'attachment',
        'post_status' => 'inherit',
        'meta_query' => [
            [
                'key' => '_ctwpsync_ct_flyer_id',
                'value' => $ctFlyerId,
                'compare' => '='
            ]
        ],
        'posts_per_page' => 1,
        'fields' => 'ids'
    ]);

    return $query->posts ? (int) $query->posts[0] : false;
}

/**
 * One-time migration for Events Manager 7.1+ compatibility
 *
 * Updates all existing synced events to use:
 * - event_type = "single" (changed from "event" in EM 7.1+)
 * - post_status = "publish" (required for proper display in EM 7.x)
 *
 * This function is called automatically on plugin load if migration hasn't been run yet.
 *
 * @return array{total: int, updated: int, errors: int}|null Migration results
 */
function ctwpsync_migrate_to_em71(): ?array {
    global $wpdb;
    global $wpctsync_tablename;

    // Check if migration has already been run
    $migration_completed = get_option('ctwpsync_em71_migration_completed');
    if ($migration_completed) {
        logDebug("Events Manager 7.1+ migration already completed, skipping");
        return null;
    }

    logInfo("Starting Events Manager 7.1+ migration for existing events");

    // Get all mapped events
    $mapped_events = $wpdb->get_results("SELECT wp_id FROM {$wpctsync_tablename}");

    if (!$mapped_events || count($mapped_events) == 0) {
        logInfo("No existing events found to migrate");
        update_option('ctwpsync_em71_migration_completed', true);
        return null;
    }

    $total_events = count($mapped_events);
    $updated_count = 0;
    $error_count = 0;

    logInfo("Found {$total_events} events to migrate");

    foreach ($mapped_events as $mapped_event) {
        $wp_event_id = $mapped_event->wp_id;

        try {
            // Load the event
            $event = em_get_event($wp_event_id);

            if (!$event || !$event->ID) {
                logDebug("Event {$wp_event_id} not found in WordPress, skipping");
                continue;
            }

            // Update event_type to "single" for Events Manager 7.1+
            $event->event_type = "single";

            // Set RSVP to false (required for EM 5.8+)
            $event->event_rsvp = false;

            // Save the event
            $save_result = $event->save();

            if ($save_result) {
                // Set post_status to 'publish' for Events Manager 7.x
                wp_update_post(array(
                    'ID' => $event->post_id,
                    'post_status' => 'publish'
                ));

                $updated_count++;
                logDebug("Successfully migrated event {$wp_event_id}");
            } else {
                $error_count++;
                logError("Failed to save event {$wp_event_id} during migration");
            }

        } catch (Exception $e) {
            $error_count++;
            logError("Error migrating event {$wp_event_id}: " . $e->getMessage());
        }
    }

    // Mark migration as completed
    update_option('ctwpsync_em71_migration_completed', true);

    logInfo("Events Manager 7.1+ migration completed: {$updated_count} events updated, {$error_count} errors");

    return array(
        'total' => $total_events,
        'updated' => $updated_count,
        'errors' => $error_count
    );
}

/**
 * Migrate existing events to Events Manager 7.2+ format
 * Sets the event_archetype field to "event" for all existing events
 * This is required for events to be displayed in Events Manager 7.2+
 *
 * @return array{updated: int}|null Migration results
 */
function ctwpsync_migrate_to_em72(): ?array {
    global $wpdb;

    // Check if migration has already been run (v2 uses correct field name with underscore)
    $migration_completed = get_option('ctwpsync_em72_migration_completed_v2');
    if ($migration_completed) {
        logDebug("Events Manager 7.2+ migration already completed, skipping");
        return null;
    }

    logInfo("Starting Events Manager 7.2+ migration for existing events (event_archetype field)");

    // Get the Events Manager events table name
    $em_events_table = $wpdb->prefix . 'em_events';

    // Check if the event_archetype column exists in the em_events table
    $column_exists = $wpdb->get_results("SHOW COLUMNS FROM `{$em_events_table}` LIKE 'event_archetype'");

    if (count($column_exists) == 0) {
        logInfo("event_archetype column does not exist in em_events table, skipping migration");
        update_option('ctwpsync_em72_migration_completed_v2', true);
        return null;
    }

    // Update all events where event_archetype is NULL to "event"
    $result = $wpdb->query(
        "UPDATE `{$em_events_table}`
         SET `event_archetype` = 'event'
         WHERE `event_archetype` IS NULL"
    );

    if ($result === false) {
        logError("Failed to update event_archetype field during migration");
        return null;
    }

    // Mark migration as completed
    update_option('ctwpsync_em72_migration_completed_v2', true);

    logInfo("Events Manager 7.2+ migration completed: {$result} events updated");

    return array(
        'updated' => $result
    );
}
