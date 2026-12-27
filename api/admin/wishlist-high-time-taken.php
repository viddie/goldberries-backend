<?php

require_once('../api_bootstrap.inc.php');

$MIN_HOURS = 180;

if ($_SERVER['REQUEST_METHOD'] !== 'GET') {
  die_json(405, 'Method Not Allowed');
}

header('Content-Type: text/html');

$query = "SELECT
  l.*,
  player.name AS player_name
FROM \"like\" l
JOIN player ON player.id = l.player_id
WHERE l.is_wishlist = TRUE
  AND l.time_taken >= $1
  AND " . Account::sql_not_suspended("l.player_id") . "
ORDER BY l.time_taken DESC, l.id";

$result = pg_query_params_or_die($DB, $query, [$MIN_HOURS * 3600]);

$likes = [];
while ($row = pg_fetch_assoc($result)) {
  $like = new Like();
  $like->apply_db_data($row);
  $like->player = new Player();
  $like->player->id = $like->player_id;
  $like->player->name = $row['player_name'];
  $likes[] = $like;
}

$challenge_ids = array_unique(array_map(fn($like) => $like->challenge_id, $likes));
$challenges = Challenge::fetch_challenges_assoc($DB, $challenge_ids);

#region Output
$count = count($likes);
echo "<p><b>Found {$count} wishlist entries with at least {$MIN_HOURS} hours.</b></p>";

echo "<table border='1' cellpadding='4' cellspacing='0'>";
echo "<tr><th>Player</th><th>Challenge</th><th>Difficulty</th><th>Time Taken</th><th>Status</th><th>Progress</th><th>Low Death</th><th>Comment</th><th>Last Updated</th></tr>";
foreach ($likes as $like) {
  $challenge = $challenges[$like->challenge_id];
  $cells = [
    "<a href='" . $like->player->get_url() . "'>" . htmlspecialchars($like->player->name) . "</a>",
    "<a href='" . $challenge->get_url() . "'>" . htmlspecialchars($challenge->get_name()) . "</a>",
    htmlspecialchars($challenge->difficulty->name),
    format_hours($like->time_taken),
    $like->state,
    $like->progress !== null ? "{$like->progress}%" : "",
    $like->low_death ?? "",
    nl2br(htmlspecialchars($like->comment ?? "")),
    ($like->date_updated ?? $like->date_created)->format('Y-m-d'),
  ];
  echo "<tr><td>" . implode("</td><td>", $cells) . "</td></tr>";
}
echo "</table>";
#endregion

#region Utility Functions
function format_hours(int $seconds): string
{
  return sprintf("%d:%02d:%02d", intdiv($seconds, 3600), intdiv($seconds, 60) % 60, $seconds % 60);
}
#endregion
