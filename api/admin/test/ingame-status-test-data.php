<?php

require_once('../../api_bootstrap.inc.php');

// Truncates the ingame_status table and fills it with test data covering all display cases of the Online page.
// All dates are relative to NOW(), so re-run this whenever the data has dropped off (after 5 minutes).
// Rooms are taken from the map data in cache/campaign_data. Without it, made up room names are used.

// The scenarios use up to 40 rooms of a map
const MIN_ROOMS = 40;
const WISHLIST_MAX_ROOMS = 30;
// The wishlist scenarios need at least 9 rooms
const WISHLIST_MIN_ROOMS = 9;
// Dead ends with up to this many rooms are left out of the path
const MAX_SIDE_BRANCH_LENGTH = 3;

if ($_SERVER['REQUEST_METHOD'] !== 'GET') {
  die_json(405, 'Method Not Allowed');
}

$account = get_user_data();
check_access($account, false);
if (!is_admin($account)) {
  die_json(403, "Not authorized");
}

header('Content-Type: text/plain');

#region Load challenges
// One map challenge per difficulty, hardest first. Each on a different map, with enough rooms for the scenarios
$query = "SELECT challenge.id, challenge.difficulty_id, map.id AS map_id, map.campaign_id, map.bin
  FROM challenge
  JOIN difficulty ON difficulty.id = challenge.difficulty_id
  JOIN map ON map.id = challenge.map_id
  WHERE challenge.is_rejected = false
  ORDER BY difficulty.sort DESC, challenge.id";
$result = pg_query_params_or_die($DB, $query, []);
$map_challenges = [];
$fallback_challenges = []; // The first challenge of each difficulty, used if there aren't enough maps with map data
$used_map_ids = [];
while (count($map_challenges) < 4 && $row = pg_fetch_assoc($result)) {
  $difficulty_id = $row['difficulty_id'];
  $fallback_challenges[$difficulty_id] ??= ['id' => intval($row['id']), 'path' => [], 'side_rooms' => []];
  if (isset($map_challenges[$difficulty_id]) || isset($used_map_ids[$row['map_id']])) {
    continue;
  }
  $map_path = load_map_path($row['campaign_id'], $row['bin']);
  if (count($map_path['path']) >= MIN_ROOMS) {
    $map_challenges[$difficulty_id] = ['id' => intval($row['id']), ...$map_path];
    $used_map_ids[$row['map_id']] = true;
  }
}
$map_challenges = array_slice(array_values($map_challenges + $fallback_challenges), 0, 4);
if (count($map_challenges) < 4) {
  die_json(500, "Need at least 4 map challenges with different difficulties");
}

// A full game challenge (no map), so the campaign banner and campaign-only display are covered
$result = pg_query_params_or_die($DB, "SELECT id FROM challenge WHERE map_id IS NULL AND campaign_id IS NOT NULL AND is_rejected = false ORDER BY id LIMIT 1", []);
$row = pg_fetch_assoc($result);
$fullgame_challenge = $row !== false ? intval($row['id']) : $map_challenges[3]['id'];
#endregion

#region Build scenarios
$scenarios = [];

// Golden run grind: practice with an off-path detour, deaths, a reset, heartbeats, session PB != overall PB.
// Currently in a golden run (golden line on the graph)
$s = new TestScenario("Golden run grind (deaths, reset, off-path detour, heartbeats, in golden run)", map_location($map_challenges[0], 40), null, 30);
$s->practice([29, 30]); // The room of the overall PB is only known if the player has been there
$s->practice([5, 6, 6, 7]);
$s->off_path('lvl-07-secret', false);
$s->practice([8]);
$s->run(1, 12, 'death');
$s->status(1, true);
$s->run(2, 21, 'death');
$s->practice([22, 23, 23, 24]);
$s->run(1, 8, 'reset');
$s->run(1, 17);
$s->heartbeat(2);
$scenarios[] = $s->finish(15);

// Win followed by exit: row shows the win styling with the last real status, no exit marker on the graph
$s = new TestScenario("Win + exit (win styling, last real status shown)", map_location($map_challenges[1], 25), 20, 20);
$s->run(1, 9, 'death');
$s->run(1, 25, 'win');
$s->event('exit', 25, false);
$scenarios[] = $s->finish(60);

// Win, still in the map
$s = new TestScenario("Win, still in map (win styling)", map_location($map_challenges[3], 20), 14, 14);
$s->run(1, 14, 'death');
$s->run(1, 20, 'win');
$scenarios[] = $s->finish(25);

// Win + exit, then continued playing another map: back to a normal row
$s = new TestScenario("Win + exit, then entered another map (normal row again)", map_location($map_challenges[1], 25), 25, 25);
$s->run(1, 25, 'win');
$s->event('exit', 25, false);
$s->switch(map_location($map_challenges[2], 30), null, 11);
$s->practice([1, 2, 3, 4]);
$scenarios[] = $s->finish(35);

// Unknown map: after a debug teleport reset the player is in an off-path room and hasn't been on the path this run
$s = new TestScenario("Unknown map, reset via debug teleport, off path without room number", ['map_name' => "My Cool WIP Map", 'max_room_number' => 12], null, 7);
$s->practice([1, 2, 3]);
$s->run(1, 6, 'reset');
$s->off_path('debug-lobby', false);
$s->off_path('debug-lobby-2', false);
$scenarios[] = $s->finish(40);

// Unknown map without a path: no room numbers, only debug room names
$s = new TestScenario("Unknown map without path (only room names)", ['map_name' => "Some Random Map Without A Path", 'max_room_number' => null]);
$s->off_path('a-00', false);
$s->off_path('a-01', false);
$s->off_path('b-00', false);
$scenarios[] = $s->finish(90);

// Exited the map without a win: "In overworld", graph still shows the last challenge with an exit marker
$s = new TestScenario("Exit without win (In overworld)", map_location($map_challenges[2], 30), null, 18);
$s->run(1, 14, 'death');
$s->run(1, 5);
$s->event('exit', 5, true);
$scenarios[] = $s->finish(120);

// Switched challenge: older statuses on another challenge, now practicing a full game challenge, in an off-path room
// with the room number of the last visited on-path room
$s = new TestScenario("Switched challenge, full game challenge, off path with last room number", map_location($map_challenges[3], 20), 10, 15);
$s->run(1, 10, 'death');
$s->practice([11, 12]);
$s->switch(['challenge_id' => $fullgame_challenge, 'max_room_number' => 150], null, 80);
$s->practice([40, 41, 42, 42, 43]);
$s->off_path('secret-room', false);
$scenarios[] = $s->finish(30);

// Death as the very first entry (no previous point to attach the marker to)
$s = new TestScenario("Death as first entry (edge case)", map_location($map_challenges[0], 40), 9, 30);
$s->event('death', 9, true);
$s->status(1, false);
$s->status(2, false);
$scenarios[] = $s->finish(10);

// Single status without any PBs, on a path without custom room names
$s = new TestScenario("Single status, no PBs, on path without custom room name", map_location($map_challenges[1], 25));
$s->status(3, false, ['custom_room_name' => null]);
$scenarios[] = $s->finish(5);

// Status without challenge and map (old way of reporting the menu): "In overworld"
$s = new TestScenario("Status without location (In overworld)", ['max_room_number' => null]);
$s->status(null, false);
$scenarios[] = $s->finish(150);

// Long session (>300 entries): tests the long session history mode, which fetches 300 instead of 100 updates.
// Grind with increasingly longer runs, currently in a golden run that started after some practice
$s = new TestScenario("Long session (>300 entries, for long session history mode)", map_location($map_challenges[0], 40), null, 35);
grind_session($s, 20, 40);
$s->practice([14, 15, 15, 16]);
$s->run(1, 9);
$scenarios[] = $s->finish(20);

// Medium session (100 < x < 200 entries): the normal mode cuts off the oldest updates, the long mode shows all of them
$s = new TestScenario("Medium session (100-200 entries)", map_location($map_challenges[2], 30), null, 22);
grind_session($s, 9, 30);
$s->practice([3, 4, 5]);
$scenarios[] = $s->finish(45);

// Closed the game: latest entry is a close event, should NOT show up on the Online page
$s = new TestScenario("Closed the game (should NOT be shown)", map_location($map_challenges[1], 25), null, 20);
$s->run(1, 7, 'death');
$s->practice([8, 9]);
$s->event('close', 9, false);
$scenarios[] = $s->finish(40);

// Won and closed the game: not in the main list, but still in the recent winners dialog
$s = new TestScenario("Win + close (should only be shown in recent winners)", map_location($map_challenges[2], 30), 20, 20);
$s->run(1, 12, 'death');
$s->run(1, 30, 'win');
$s->event('close', 30, false);
$scenarios[] = $s->finish(50);

// Won and closed the game a while ago: past the recency window, but still in the recent winners dialog
$s = new TestScenario("Win + close 20 minutes ago (should only be shown in recent winners)", map_location($map_challenges[3], 20), 14, 14);
$s->run(1, 20, 'win');
$s->event('close', 20, false);
$scenarios[] = $s->finish(20 * 60);

// Won and then lost connection, without a close event: past the recency window, but still in the recent winners dialog
$s = new TestScenario("Win, then no more updates for 8 minutes (should only be shown in recent winners)", map_location($map_challenges[0], 40), 30, 30);
$s->run(1, 40, 'win');
$scenarios[] = $s->finish(8 * 60);

// Won and closed the game over an hour ago: too old for the recent winners dialog
$s = new TestScenario("Win + close over an hour ago (should NOT be shown)", map_location($map_challenges[1], 25), 20, 20);
$s->run(1, 25, 'win');
$s->event('close', 25, false);
$scenarios[] = $s->finish(61 * 60);

// Closed the game and started it again: shown again, graph shows a close marker
$s = new TestScenario("Closed the game, then started it again (close marker)", map_location($map_challenges[3], 20), null, 12);
$s->run(1, 6, 'death');
$s->event('close', 6, false);
$s->switch(map_location($map_challenges[3], 20), null, 12);
$s->practice([1, 2, 3]);
$scenarios[] = $s->finish(25);

// Stale: last activity 8 minutes ago, should NOT show up on the Online page
$s = new TestScenario("Stale (8 minutes ago, should NOT be shown)", map_location($map_challenges[2], 30));
$s->practice([3, 4, 5]);
$scenarios[] = $s->finish(8 * 60);
#endregion

#region Wishlist scenarios
// Players playing a challenge that is on their wishlist. Each case looks up an existing wishlist entry and uses the
// account of its player, so these scenarios bring their own accounts. Low death PBs require a progress, so there is
// no "only low death" case. The last case has no info in the entry, so no wishlist label should be shown
$wishlist_cases = [
  "all props set" => "l.progress IS NOT NULL AND l.progress < 100 AND l.low_death IS NOT NULL AND l.comment <> '' AND l.time_taken > 0",
  "progress + comment, no low death" => "l.progress IS NOT NULL AND l.progress < 100 AND l.low_death IS NULL AND l.comment <> ''",
  "progress + low death, no comment" => "l.progress IS NOT NULL AND l.progress < 100 AND l.low_death IS NOT NULL AND l.comment IS NULL",
  "only progress" => "l.progress IS NOT NULL AND l.progress < 100 AND l.low_death IS NULL AND l.comment IS NULL AND l.time_taken IS NULL",
  "only comment" => "l.progress IS NULL AND l.comment <> '' AND l.time_taken IS NULL",
  "comment + time taken" => "l.progress IS NULL AND l.comment <> '' AND l.time_taken > 0",
  "progress 100%" => "l.progress = 100",
  "no info, should NOT show the label" => "l.progress IS NULL AND l.comment IS NULL",
];

$wishlist_scenarios = []; // List of [scenario, account]
$used_account_ids = [$account->id]; // The current admin is kept for the regular scenarios
foreach ($wishlist_cases as $case => $condition) {
  $query = "SELECT l.challenge_id, account.id, player.name, account.stream_url, map.campaign_id, map.bin
    FROM \"like\" l
    JOIN account ON account.player_id = l.player_id
    JOIN player ON player.id = account.player_id
    JOIN challenge ON challenge.id = l.challenge_id
    LEFT JOIN map ON map.id = challenge.map_id
    WHERE l.is_wishlist = true AND account.is_suspended = false AND challenge.is_rejected = false
      AND NOT (account.id = ANY($1::int[])) AND {$condition}
    ORDER BY l.id
    LIMIT 20";
  $result = pg_query_params_or_die($DB, $query, ["{" . implode(",", $used_account_ids) . "}"]);
  $rows = pg_fetch_all($result) ?: [];
  if (count($rows) === 0) {
    echo "Skipped wishlist case '{$case}': no matching wishlist entry found\n";
    continue;
  }
  // Prefer an entry on a map with map data, otherwise use the first one with made up room names
  $row = $rows[0];
  $map_path = ['path' => [], 'side_rooms' => []];
  $max_room_number = WISHLIST_MAX_ROOMS;
  foreach ($rows as $candidate) {
    $candidate_path = load_map_path($candidate['campaign_id'], $candidate['bin']);
    if (count($candidate_path['path']) >= WISHLIST_MIN_ROOMS) {
      $row = $candidate;
      $map_path = $candidate_path;
      $max_room_number = min(WISHLIST_MAX_ROOMS, count($map_path['path']));
      break;
    }
  }
  $used_account_ids[] = intval($row['id']);

  $location = map_location(['id' => intval($row['challenge_id']), ...$map_path], $max_room_number);
  $s = new TestScenario("Wishlist: {$case}", $location, null, min(16, $max_room_number));
  $s->practice([4, 5, 6]);
  $s->run(1, 9, 'death');
  $s->run(1, 6);
  $wishlist_scenarios[] = [$s->finish(15 + count($wishlist_scenarios) * 10), $row];
}
#endregion

#region Load accounts
// The current admin first (if they have a player), then accounts with a stream URL, so that the stream link is visible
// too. Accounts used by the wishlist scenarios are excluded
$query = "SELECT account.id, player.name, account.stream_url
  FROM account JOIN player ON player.id = account.player_id
  WHERE account.is_suspended = false AND (account.id = $1 OR NOT (account.id = ANY($3::int[])))
  ORDER BY (account.id = $1) DESC, (account.stream_url IS NOT NULL) DESC, account.id
  LIMIT $2";
$result = pg_query_params_or_die($DB, $query, [$account->id, count($scenarios), "{" . implode(",", $used_account_ids) . "}"]);
$accounts = pg_fetch_all($result) ?: [];
if (count($accounts) < count($scenarios)) {
  die_json(500, "Need at least " . count($scenarios) . " non-suspended accounts with a player");
}

$targets = []; // List of [scenario, account]
foreach ($scenarios as $i => $scenario) {
  $targets[] = [$scenario, $accounts[$i]];
}
array_push($targets, ...$wishlist_scenarios);
#endregion

#region Insert
pg_query_params_or_die($DB, "BEGIN", []);
pg_query_params_or_die($DB, "TRUNCATE ingame_status RESTART IDENTITY", []);

$insert_query = "INSERT INTO ingame_status
  (account_id, date, event, challenge_id, map_name, room_number, max_room_number, room_name, custom_room_name, debug_room_name, in_golden_run, session_pb_room_number, overall_pb_room_number)
  VALUES ($1, NOW() - make_interval(secs => $2), $3, $4, $5, $6, $7, $8, $9, $10, $11, $12, $13)";

$total = 0;
foreach ($targets as [$scenario, $target]) {
  foreach ($scenario->rows as $row) {
    pg_query_params_or_die($DB, $insert_query, [
      $target['id'],
      $row['seconds_ago'],
      $row['event'],
      $row['challenge_id'],
      $row['map_name'],
      $row['room_number'],
      $row['max_room_number'],
      $row['room_name'],
      $row['custom_room_name'],
      $row['debug_room_name'],
      $row['in_golden_run'] ? 't' : 'f',
      $row['session_pb_room_number'],
      $row['overall_pb_room_number'],
    ]);
    $total++;
  }
  $stream = $target['stream_url'] !== null ? " [stream]" : "";
  echo str_pad("{$target['name']}{$stream}", 32) . " " . str_pad(count($scenario->rows) . " entries", 12) . " {$scenario->name}\n";
}

pg_query_params_or_die($DB, "COMMIT", []);
echo "\nInserted {$total} ingame statuses. Re-run this script to refresh the data.\n";
#endregion


#region Utility Functions
// Location of a scenario on a challenge, with a path of $max_room_number rooms. The remaining rooms are off the path
function map_location(array $challenge, int $max_room_number): array
{
  return [
    'challenge_id' => $challenge['id'],
    'max_room_number' => $max_room_number,
    'path' => array_slice($challenge['path'], 0, $max_room_number),
    'side_rooms' => array_merge($challenge['side_rooms'], array_slice($challenge['path'], $max_room_number)),
  ];
}

// Returns a path through the rooms of a map and the rooms that aren't on it. Both are empty if there is no map data
function load_map_path(?string $campaign_id, ?string $bin): array
{
  $empty = ['path' => [], 'side_rooms' => []];
  if ($campaign_id === null || $bin === null) {
    return $empty;
  }
  $json_path = GB_ROOT_LOCAL . "/cache/campaign_data/{$campaign_id}/" . substr(md5($bin), 0, 12) . ".json";
  if (!file_exists($json_path)) {
    return $empty;
  }
  $map_data = json_decode(file_get_contents($json_path), true);
  if ($map_data === null) {
    return $empty;
  }

  $rooms = array_filter(MapData::get_rooms($map_data), fn($room) => !$room['is_filler'] && !$room['is_hidden']);
  // The game drops the "lvl_" prefix that some map editors add to room names
  $rooms = array_map(fn($room) => ['name' => preg_replace('/^lvl_/', '', $room['name'])] + $room, $rooms);
  return build_path(array_values($rooms));
}

// Walks from room to room, starting at the origin of the map. Prefers adjacent rooms in the order of their names. Short
// dead ends are left out of the path. If there is nothing adjacent, the path continues in the nearest unvisited room
function build_path(array $rooms): array
{
  if (count($rooms) === 0) {
    return ['path' => [], 'side_rooms' => []];
  }
  $origin = ['x' => 0, 'y' => 0, 'width' => 0, 'height' => 0];
  $start = find_nearest_room($origin, $rooms);
  $path = [$rooms[$start]];
  $side_rooms = [];
  unset($rooms[$start]);

  while (count($rooms) > 0) {
    $next = find_nearest_room(end($path), $rooms);
    if (room_distance(end($path), $rooms[$next]) > 0) {
      for ($steps = 1; $steps <= MAX_SIDE_BRANCH_LENGTH && $steps < count($path); $steps++) {
        $branch_start = $path[count($path) - 1 - $steps];
        $alternative = find_nearest_room($branch_start, $rooms);
        if (room_distance($branch_start, $rooms[$alternative]) == 0) {
          array_push($side_rooms, ...array_splice($path, -$steps));
          $next = $alternative;
          break;
        }
      }
    }
    $path[] = $rooms[$next];
    unset($rooms[$next]);
  }
  return ['path' => $path, 'side_rooms' => $side_rooms];
}

// Returns the key of the room closest to $from. If multiple are equally close, the one that comes next by name is used
function find_nearest_room(array $from, array $rooms): int
{
  $from_name = $from['name'] ?? '';
  $sort_key = fn($room) => [room_distance($from, $room), strnatcmp($room['name'], $from_name) < 0 ? 1 : 0];
  $nearest = null;
  foreach ($rooms as $key => $room) {
    $diff = $nearest === null ? -1 : $sort_key($room) <=> $sort_key($rooms[$nearest]);
    if ($diff < 0 || ($diff === 0 && strnatcmp($room['name'], $rooms[$nearest]['name']) < 0)) {
      $nearest = $key;
    }
  }
  return $nearest;
}

// Size of the gap between two rooms, 0 if they touch
function room_distance(array $a, array $b): float
{
  $gap_x = max(0, $a['x'] - ($b['x'] + $b['width']), $b['x'] - ($a['x'] + $a['width']));
  $gap_y = max(0, $a['y'] - ($b['y'] + $b['height']), $b['y'] - ($a['y'] + $a['height']));
  return hypot($gap_x, $gap_y);
}

// Alternates practice segments and golden runs that get longer over time. Each iteration adds roughly 12-20 entries
function grind_session(TestScenario $s, int $iterations, int $max_room)
{
  for ($i = 0; $i < $iterations; $i++) {
    $practice_start = min($max_room - 5, 4 + $i);
    $s->practice(range($practice_start, $practice_start + 5));
    if ($i % 4 === 3) {
      $s->heartbeat(1);
    }
    $s->run(1, min($max_room - 1, 4 + $i), $i % 5 === 4 ? 'reset' : 'death');
  }
}
#endregion

#region Utility Classes
// Builds a chronological list of statuses. Time moves forward while building, finish() then converts it into "seconds ago"
class TestScenario
{
  public string $name;
  public array $rows = [];
  private array $location;
  private ?int $session_pb;
  private ?int $overall_pb;
  private int $elapsed = 0;
  private ?int $last_path_room = null; // Last visited on-path room of the current run

  private const STATUS_INTERVAL = 25;
  private const EVENT_DELAY = 3;
  private const RESPAWN_DELAY = 8;
  private const HEARTBEAT_INTERVAL = 120;

  function __construct(string $name, array $location, ?int $session_pb = null, ?int $overall_pb = null)
  {
    $this->name = $name;
    $this->location = $location;
    $this->session_pb = $session_pb;
    $this->overall_pb = $overall_pb;
  }

  function status(?int $room, bool $golden, array $overrides = [])
  {
    $this->push('status', $room, $golden, $overrides);
    $this->elapsed += self::STATUS_INTERVAL;
  }

  // Room that isn't on the path: room_number stays at the last visited on-path room of the run (or null), only the
  // debug room name is sent. Uses the side room closest to the last visited room, or $fallback_name if there is none
  function off_path(string $fallback_name, bool $golden)
  {
    $last_room = $this->location['path'][($this->last_path_room ?? 1) - 1] ?? null;
    $side_rooms = $this->location['side_rooms'] ?? [];
    $debug_room_name = $last_room !== null && count($side_rooms) > 0
      ? $side_rooms[find_nearest_room($last_room, $side_rooms)]['name']
      : $fallback_name;
    $this->push('status', $this->last_path_room, $golden, ['room_name' => null, 'custom_room_name' => null, 'debug_room_name' => $debug_room_name]);
    $this->elapsed += self::STATUS_INTERVAL;
  }

  function event(string $event, ?int $room, bool $golden)
  {
    // Events happen shortly after the previous entry, not a full interval later
    $last = end($this->rows);
    if ($last !== false) {
      $this->elapsed = $last['elapsed'] + self::EVENT_DELAY;
    }
    $this->push($event, $room, $golden);
    $this->elapsed += self::RESPAWN_DELAY;
    if (in_array($event, ['death', 'reset', 'exit', 'close'], true)) {
      $this->last_path_room = null;
    }
  }

  function practice(array $rooms)
  {
    foreach ($rooms as $room) {
      $this->status($room, false);
    }
  }

  // Golden run from room $from to $to, optionally ending with an event in the last room
  function run(int $from, int $to, ?string $end_event = null)
  {
    for ($room = $from; $room <= $to; $room++) {
      if ($this->session_pb === null || $room > $this->session_pb) {
        $this->session_pb = $room;
      }
      if ($this->overall_pb !== null && $this->session_pb > $this->overall_pb) {
        $this->overall_pb = $this->session_pb;
      }
      $this->status($room, true);
    }
    if ($end_event !== null) {
      $this->event($end_event, $to, true);
    }
  }

  // Repeats the last status $count times in heartbeat intervals
  function heartbeat(int $count)
  {
    $last = end($this->rows);
    for ($i = 0; $i < $count; $i++) {
      $this->elapsed += self::HEARTBEAT_INTERVAL - self::STATUS_INTERVAL;
      $this->status($last['room_number'], $last['in_golden_run'], ['room_number' => $last['room_number'], 'room_name' => $last['room_name'], 'custom_room_name' => $last['custom_room_name'], 'debug_room_name' => $last['debug_room_name']]);
    }
  }

  function switch(array $location, ?int $session_pb, ?int $overall_pb)
  {
    $this->location = $location;
    $this->session_pb = $session_pb;
    $this->overall_pb = $overall_pb;
    $this->last_path_room = null;
    $this->elapsed += 60;
  }

  // Shifts all entries so that the newest one is $latest_seconds_ago old
  function finish(int $latest_seconds_ago): TestScenario
  {
    $last_elapsed = end($this->rows)['elapsed'];
    foreach ($this->rows as &$row) {
      $row['seconds_ago'] = $latest_seconds_ago + ($last_elapsed - $row['elapsed']);
    }
    unset($row);
    return $this;
  }

  private function push(string $event, ?int $room, bool $golden, array $overrides = [])
  {
    $has_path = ($this->location['max_room_number'] ?? null) !== null;
    $on_path = $has_path && $room !== null;
    if ($on_path && ($overrides['room_name'] ?? '') !== null) {
      $this->last_path_room = $room;
    }
    $this->rows[] = array_merge([
      'elapsed' => $this->elapsed,
      'event' => $event,
      'challenge_id' => $this->location['challenge_id'] ?? null,
      'map_name' => $this->location['map_name'] ?? null,
      'room_number' => $on_path ? $room : null,
      'max_room_number' => $this->location['max_room_number'] ?? null,
      'room_name' => $on_path ? self::room_name($room, "ST", "CP") : null,
      'custom_room_name' => $on_path ? self::room_name($room, "Start", "Checkpoint ") : null,
      'debug_room_name' => $on_path ? $this->location['path'][$room - 1]['name'] ?? sprintf("lvl-%02d", $room) : null,
      'in_golden_run' => $golden,
      'session_pb_room_number' => $has_path ? $this->session_pb : null,
      'overall_pb_room_number' => $has_path ? $this->overall_pb : null,
    ], $overrides);
  }

  private static function room_name(int $room, string $start_name, string $checkpoint_prefix): string
  {
    $checkpoint = intdiv($room - 1, 10);
    $prefix = $checkpoint === 0 ? $start_name : $checkpoint_prefix . $checkpoint;
    return $prefix . "-" . (($room - 1) % 10 + 1);
  }
}
#endregion
