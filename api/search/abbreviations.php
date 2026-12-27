<?php

require_once('../api_bootstrap.inc.php');

$account = get_user_data();
check_role($account, $HELPER);

#region GET Request
if ($_SERVER['REQUEST_METHOD'] === 'GET') {
  $data = SearchAbbreviations::load();
  if ($data === false) {
    die_json(500, "Failed to read the search abbreviations");
  }

  api_write([
    'campaign' => attach_objects($DB, $data['campaign'], 'campaign'),
    'map' => attach_objects($DB, $data['map'], 'map'),
  ]);
  exit();
}
#endregion

#region POST Request
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
  reject_api_keys($account);

  $data = parse_post_body_as_json();
  $type = check_type($data['type'] ?? null);
  $id = intval($data['id'] ?? 0);

  $object = get_object_class($type)::get_by_id($DB, $id);
  if ($object === false) {
    die_json(404, ucfirst($type) . " with id {$id} does not exist");
  }

  $abbreviations = $data['abbreviations'] ?? null;
  if (!is_array($abbreviations) || count(array_filter($abbreviations, 'is_string')) !== count($abbreviations)) {
    die_json(400, "abbreviations must be a list of strings");
  }
  $abbreviations = SearchAbbreviations::normalize($abbreviations);
  if (count($abbreviations) === 0) {
    die_json(400, "At least one abbreviation is required");
  }
  foreach ($abbreviations as $abbreviation) {
    if (mb_strlen($abbreviation) > SearchAbbreviations::$MAX_LENGTH) {
      die_json(400, "Abbreviations can't be longer than " . SearchAbbreviations::$MAX_LENGTH . " characters");
    }
  }

  $previous = SearchAbbreviations::set($type, $id, $abbreviations);
  if ($previous === false) {
    die_json(500, "Failed to save the search abbreviations");
  }

  log_info("'{$account->player->name}' changed the search abbreviations of {$object} from [" . implode(', ', $previous) . "] to [" . implode(', ', $abbreviations) . "]", "Search");
  api_write(['id' => $id, 'abbreviations' => $abbreviations, $type => $object]);
  exit();
}
#endregion

#region DELETE Request
if ($_SERVER['REQUEST_METHOD'] === 'DELETE') {
  reject_api_keys($account);

  $type = check_type($_REQUEST['type'] ?? null);
  $id = check_id($_REQUEST['id'] ?? null);

  $previous = SearchAbbreviations::remove($type, $id);
  if ($previous === false) {
    die_json(500, "Failed to save the search abbreviations");
  }
  if (count($previous) === 0) {
    die_json(404, "This {$type} has no search abbreviations");
  }

  $object = get_object_class($type)::get_by_id($DB, $id);
  $object_name = $object === false ? "deleted {$type} (id:{$id})" : strval($object);
  log_info("'{$account->player->name}' removed the search abbreviations of {$object_name}: [" . implode(', ', $previous) . "]", "Search");
  api_write(['id' => $id, 'abbreviations' => $previous]);
  exit();
}
#endregion

die_json(405, 'Method Not Allowed');

#region Utility Functions
function check_type($type): string
{
  if (!in_array($type, SearchAbbreviations::$TYPES, true)) {
    die_json(400, "type must be one of: " . implode(', ', SearchAbbreviations::$TYPES));
  }
  return $type;
}

function get_object_class(string $type): string
{
  return $type === 'campaign' ? Campaign::class : Map::class;
}

function attach_objects($DB, array $entries, string $type): array
{
  $objects = get_object_class($type)::get_many_by_id($DB, array_column($entries, 'id'), 1);
  if ($objects === false) {
    die_json(500, "Failed to query database");
  }
  DbObject::fetch_data_for_objects($DB, $objects, 1, true);

  $objects_by_id = [];
  foreach ($objects as $object) {
    $objects_by_id[$object->id] = $object;
  }

  return array_map(fn($entry) => [...$entry, $type => $objects_by_id[$entry['id']] ?? null], $entries);
}
#endregion
