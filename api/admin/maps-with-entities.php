<?php

require_once('../api_bootstrap.inc.php');

$ENTITY_NAMES = [
  "batteries/battery",
  "FGM2023/ThrowableCell",
  "pandorasBox/propellerBox",
  "cavern/crystalbomb",
  "DonkerJellies/ReverseJelly",
  "FlaglinesAndSuch/PlatformJelly",
  "EeveeHelper/HoldableContainer"
];

if ($_SERVER['REQUEST_METHOD'] !== 'GET') {
  die_json(405, 'Method Not Allowed');
}

$query = "SELECT
  map.*,
  campaign.name AS campaign_name
FROM map
JOIN campaign ON campaign.id = map.campaign_id
WHERE map.bin IS NOT NULL AND map.bin <> ''
ORDER BY campaign.name, campaign.id, map.sort_major, map.sort_minor, map.sort_order, map.name, map.id";

$result = pg_query_params_or_die($DB, $query);

$rows = [];
while ($row = pg_fetch_assoc($result)) {
  $map = new Map();
  $map->apply_db_data($row);

  $json_path = GB_ROOT_LOCAL . "/cache/campaign_data/{$map->campaign_id}/" . substr(md5($map->bin), 0, 12) . ".json";
  $hits = hits_entities_in_map_file($json_path, $ENTITY_NAMES);
  if (count($hits) === 0) {
    continue;
  }

  $temp_row = [$row['campaign_name'], $map->name, $map->get_url()];

  foreach ($ENTITY_NAMES as $entity) {
    $temp_row[] = $hits[$entity] ?? 0;
  }

  $rows[] = $temp_row;
}

$cols = ['campaign', 'map', 'link'];
array_push($cols, ...$ENTITY_NAMES);

header('Content-Type: text/csv; charset=utf-8');
header('Content-Disposition: attachment; filename="maps-with-entities.csv"');

$out = fopen('php://output', 'w');
fputcsv($out, $cols, ',', '"', '');
foreach ($rows as $csv_row) {
  fputcsv($out, $csv_row, ',', '"', '');
}
fclose($out);
exit();

#region Utility Functions
function hits_entities_in_map_file(string $json_path, array $entity_names_substring): array
{
  if (!is_file($json_path)) {
    return [];
  }

  $content = file_get_contents($json_path);
  $matches = match_entries($content, $entity_names_substring);
  if ($content === false || count($matches) === 0) {
    return [];
  }

  $map_data = json_decode($content, true);
  unset($content);
  if (!is_array($map_data)) {
    return [];
  }

  $hits = []; // array of entity name substring => count
  foreach (get_child_nodes($map_data, 'levels') as $levels) {
    foreach (get_child_nodes($levels, 'level') as $level) {
      foreach (get_child_nodes($level, 'entities') as $entities) {
        foreach ($entities['children'] ?? [] as $entity) {
          if (is_array($entity) && is_string($entity['name'] ?? null)) {
            $matches = match_entries($entity['name'], $entity_names_substring);
            foreach ($matches as $hit) {
              if (!in_array($hit, $hits))
                $hits[$hit] = 0;
              $hits[$hit]++;
            }
          }
        }
      }
    }
  }
  return $hits;
}

function match_entries(string $string, array $list): array
{
  $matches = [];
  foreach ($list as $entry) {
    if (strpos($string, $entry) !== false) {
      $matches[] = $entry;
    }
  }
  return $matches;
}

function get_child_nodes(array $node, string $name): array
{
  $matches = [];
  foreach ($node['children'] ?? [] as $child) {
    if (is_array($child) && ($child['name'] ?? null) === $name) {
      $matches[] = $child;
    }
  }
  return $matches;
}
#endregion
