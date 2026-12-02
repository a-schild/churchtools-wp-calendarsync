<?php
/**
 * Standalone test for ctwpsync_plan_location_merge() (no WordPress needed).
 *
 * Run: php tests/test_location_dedupe.php
 */

require __DIR__ . '/../includes/LocationDedupe.php';

function loc(int $id, string $name, string $town, string $zip, array $extra = []): array {
	return array_merge([
		'location_id' => $id, 'post_id' => 1000 + $id, 'location_name' => $name,
		'location_address' => '', 'location_town' => $town, 'location_state' => '',
		'location_postcode' => $zip, 'location_region' => '', 'location_country' => 'CH',
		'location_latitude' => 0, 'location_longitude' => 0, 'post_content' => '', 'thumbnail_id' => null,
	], $extra);
}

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

// Three copies, the oldest is kept, order of the input does not matter
$p = ctwpsync_plan_location_merge([
	loc(9, 'Matthäus-Zentrum Port', 'Port', '2562'),
	loc(4, 'Matthäus-Zentrum Port', 'Port', '2562'),
	loc(7, 'matthäus-zentrum  port', ' Port ', '2562'),
	loc(5, 'Kirche Nidau', 'Nidau', '2560'),
]);
check('keeps the oldest, merges the rest', count($p['groups']) === 1 && $p['groups'][0]['keep'] === 4 && $p['groups'][0]['merge'] === [7, 9] && $p['skipped'] === 0, $p);

// Different town / postcode / country are different places
$p = ctwpsync_plan_location_merge([
	loc(1, 'Kirche', 'Nidau', '2560'), loc(2, 'Kirche', 'Port', '2562'),
	loc(3, 'Kirche', 'Nidau', '2561'), loc(4, 'Kirche', 'Nidau', '2560', ['location_country' => 'DE']),
]);
check('same name elsewhere is no duplicate', $p['groups'] === [] && $p['skipped'] === 0, $p);

// Street of the kept location is completed from a copy; coordinates as a pair
$p = ctwpsync_plan_location_merge([
	loc(1, 'Kirche', 'Nidau', '2560'),
	loc(2, 'Kirche', 'Nidau', '2560', ['location_address' => 'Aalmattenweg 49', 'location_state' => 'BE', 'location_latitude' => '47.12', 'location_longitude' => '7.24']),
	loc(3, 'Kirche', 'Nidau', '2560', ['location_address' => 'aalmattenweg  49']),
]);
$g = $p['groups'][0] ?? [];
check('completes street, state and coordinates', ($g['merge'] ?? null) === [2, 3]
	&& ($g['fill'] ?? null) === ['location_address' => 'Aalmattenweg 49', 'location_state' => 'BE', 'location_latitude' => 47.12, 'location_longitude' => 7.24], $p);

// A street that is already set is not replaced
$p = ctwpsync_plan_location_merge([
	loc(1, 'Kirche', 'Nidau', '2560', ['location_address' => 'Aalmattenweg 49']),
	loc(2, 'Kirche', 'Nidau', '2560'),
]);
check('keeps an existing street', $p['groups'][0]['merge'] === [2] && $p['groups'][0]['fill'] === [], $p);

// Different streets: may be different places, nothing is merged
$p = ctwpsync_plan_location_merge([
	loc(1, 'Kirchgemeindehaus', 'Nidau', '2560', ['location_address' => 'Aalmattenweg 49']),
	loc(2, 'Kirchgemeindehaus', 'Nidau', '2560', ['location_address' => 'Hauptstrasse 1']),
	loc(3, 'Kirchgemeindehaus', 'Nidau', '2560'),
]);
check('different streets are left alone', $p['groups'] === [] && $p['skipped'] === 2 && count($p['notes']) === 1, $p);

// A copy with its own description or image is kept
$p = ctwpsync_plan_location_merge([
	loc(1, 'Kirche', 'Nidau', '2560', ['post_content' => 'Parkplätze hinter dem Haus', 'thumbnail_id' => '55']),
	loc(2, 'Kirche', 'Nidau', '2560', ['post_content' => 'Parkplätze hinter dem Haus', 'thumbnail_id' => '55']),
	loc(3, 'Kirche', 'Nidau', '2560', ['post_content' => 'Anderer Text']),
	loc(4, 'Kirche', 'Nidau', '2560', ['thumbnail_id' => '77']),
	loc(5, 'Kirche', 'Nidau', '2560'),
]);
check('own description / image is left alone', $p['groups'][0]['merge'] === [2, 5] && $p['skipped'] === 2 && count($p['notes']) === 2, $p);

// Nameless or id-less rows are ignored; a single location is no duplicate
$p = ctwpsync_plan_location_merge([loc(1, '', 'Nidau', '2560'), loc(2, ' ', 'Nidau', '2560'), loc(0, 'X', 'Nidau', '2560'), loc(3, 'X', 'Nidau', '2560')]);
check('ignores unusable rows', $p['groups'] === [] && $p['skipped'] === 0, $p);

echo $failures === 0 ? "\nAll tests passed\n" : "\n$failures test(s) FAILED\n";
exit($failures === 0 ? 0 : 1);
