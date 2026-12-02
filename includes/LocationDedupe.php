<?php
/**
 * Planning logic of the "Duplicate locations" clean-up tool (Tools tab).
 *
 * Up to 1.6.1 the sync never recognised an existing Events Manager location that
 * had a town or postcode and created a new, identical one instead. This file
 * decides which locations are duplicates of each other and what to do with them;
 * ctwpsync_dedupe_locations() in the main plugin file applies the plan.
 *
 * No WordPress dependency, so it can be exercised by the scripts in tests/.
 */

if (!function_exists('ctwpsync_location_norm')) {
	/**
	 * Normalise a location text for comparison: no markup, collapsed whitespace,
	 * case-insensitive.
	 */
	function ctwpsync_location_norm($value): string {
		$value = trim((string) preg_replace('/\s+/u', ' ', strip_tags((string) $value)));
		return function_exists('mb_strtolower') ? mb_strtolower($value, 'UTF-8') : strtolower($value);
	}

	/**
	 * Decide how to merge duplicate locations.
	 *
	 * Locations are duplicates when name, town, postcode and country are the same
	 * (the fields the sync matches on). Per set the oldest (lowest id) is kept.
	 *
	 * Deliberately conservative:
	 * - a set whose members have different (non-empty) streets is left alone: these
	 *   may be distinct places that only share a name;
	 * - a duplicate carrying its own description or image (different from the kept
	 *   location's) is left alone, so nothing an editor added gets lost.
	 *
	 * Empty street / state / region / coordinates of the kept location are filled
	 * from the duplicates that are merged into it.
	 *
	 * @param array<int,array<string,mixed>> $rows One row per location with the keys
	 *        location_id, location_name, location_address, location_town,
	 *        location_state, location_postcode, location_region, location_country,
	 *        location_latitude, location_longitude, post_content, thumbnail_id.
	 * @return array{groups:array<int,array{keep:int,name:string,merge:array<int,int>,fill:array<string,mixed>}>,notes:array<int,string>,skipped:int}
	 */
	function ctwpsync_plan_location_merge(array $rows): array {
		$plan = ['groups' => [], 'notes' => [], 'skipped' => 0];

		$byKey = [];
		foreach ($rows as $row) {
			$name = ctwpsync_location_norm($row['location_name'] ?? '');
			if ($name === '' || (int) ($row['location_id'] ?? 0) <= 0) {
				continue;
			}
			$key = implode('|', [
				$name,
				ctwpsync_location_norm($row['location_town'] ?? ''),
				ctwpsync_location_norm($row['location_postcode'] ?? ''),
				ctwpsync_location_norm($row['location_country'] ?? ''),
			]);
			$byKey[$key][] = $row;
		}

		foreach ($byKey as $members) {
			if (count($members) < 2) {
				continue;
			}
			usort($members, static fn(array $a, array $b): int => (int) $a['location_id'] <=> (int) $b['location_id']);
			$keeper = $members[0];
			$keepId = (int) $keeper['location_id'];
			$label  = trim((string) $keeper['location_name']) . ' (' . trim($keeper['location_postcode'] . ' ' . $keeper['location_town']) . ')';

			$streets = [];
			foreach ($members as $m) {
				$street = ctwpsync_location_norm($m['location_address'] ?? '');
				if ($street !== '') {
					$streets[$street] = true;
				}
			}
			if (count($streets) > 1) {
				$plan['skipped'] += count($members) - 1;
				$plan['notes'][] = "{$label}: " . count($members) . " locations left alone, they have different streets (ids "
					. implode(', ', array_map(static fn(array $m): int => (int) $m['location_id'], $members)) . ')';
				continue;
			}

			$keeperContent = trim((string) ($keeper['post_content'] ?? ''));
			$keeperThumb   = (int) ($keeper['thumbnail_id'] ?? 0);
			$merge = [];
			$fill  = [];
			foreach (array_slice($members, 1) as $dupe) {
				$dupeId      = (int) $dupe['location_id'];
				$dupeContent = trim((string) ($dupe['post_content'] ?? ''));
				$dupeThumb   = (int) ($dupe['thumbnail_id'] ?? 0);
				if ($dupeContent !== '' && $dupeContent !== $keeperContent) {
					$plan['skipped']++;
					$plan['notes'][] = "{$label}: location {$dupeId} left alone, it has its own description";
					continue;
				}
				if ($dupeThumb > 0 && $dupeThumb !== $keeperThumb) {
					$plan['skipped']++;
					$plan['notes'][] = "{$label}: location {$dupeId} left alone, it has its own image";
					continue;
				}
				$merge[] = $dupeId;

				foreach (['location_address', 'location_state', 'location_region'] as $field) {
					if (!isset($fill[$field]) && trim((string) ($keeper[$field] ?? '')) === '' && trim((string) ($dupe[$field] ?? '')) !== '') {
						$fill[$field] = trim((string) $dupe[$field]);
					}
				}
				// Coordinates only as a pair
				$keeperHasGeo = (float) ($keeper['location_latitude'] ?? 0) != 0.0 || (float) ($keeper['location_longitude'] ?? 0) != 0.0;
				$dupeHasGeo   = (float) ($dupe['location_latitude'] ?? 0) != 0.0 || (float) ($dupe['location_longitude'] ?? 0) != 0.0;
				if (!$keeperHasGeo && $dupeHasGeo && !isset($fill['location_latitude'])) {
					$fill['location_latitude']  = (float) $dupe['location_latitude'];
					$fill['location_longitude'] = (float) $dupe['location_longitude'];
				}
			}
			if ($merge) {
				$plan['groups'][] = ['keep' => $keepId, 'name' => $label, 'merge' => $merge, 'fill' => $fill];
			}
		}

		return $plan;
	}
}
