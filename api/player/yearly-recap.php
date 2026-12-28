<?php

require_once('../api_bootstrap.inc.php');

$FIRST_YEAR = 2018;
$HIGHLIGHT_COUNT = 5;
$CAMPAIGN_COUNT = 5;
$SYNC_FIRST_YEAR = 2026;
$QUARTER_COUNT = 4;

#region GET Request
if ($_SERVER['REQUEST_METHOD'] !== 'GET') {
  die_json(405, 'Method Not Allowed');
}

$player_id = filter_var($_REQUEST['id'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
if ($player_id === false) {
  die_json(400, "Invalid or missing id");
}

$current_year = intval(gmdate('Y'));
$year = null;
if (isset($_REQUEST['year'])) {
  $year = filter_var($_REQUEST['year'], FILTER_VALIDATE_INT, ['options' => ['min_range' => $FIRST_YEAR, 'max_range' => $current_year]]);
  if ($year === false) {
    die_json(400, "Invalid year, has to be between $FIRST_YEAR and $current_year");
  }
}

$first_clears_only = isset($_REQUEST['first_clears']) && $_REQUEST['first_clears'] === 'true';

$player = Player::get_by_id($DB, $player_id, 2, false);
if ($player === false) {
  die_json(404, "Player not found");
}
if ($player->account['is_suspended']) {
  die_json(403, "Player is suspended");
}

#region All clears of the player
$result = pg_query_params_or_die($DB, "
  SELECT
    submission.id,
    submission.challenge_id,
    submission.is_fc,
    submission.time_taken,
    to_char(submission.date_achieved AT TIME ZONE 'UTC', 'YYYY-MM-DD') AS day,
    challenge.difficulty_id,
    difficulty.sort AS difficulty_sort,
    challenge.objective_id,
    challenge.map_id,
    COALESCE(map.campaign_id, challenge.campaign_id) AS campaign_id
  FROM submission
  JOIN challenge ON challenge.id = submission.challenge_id
  JOIN difficulty ON difficulty.id = challenge.difficulty_id
  LEFT JOIN map ON map.id = challenge.map_id
  WHERE submission.player_id = $1
    AND submission.is_verified = true
    AND submission.is_obsolete = false
    AND challenge.is_rejected = false
  ORDER BY submission.date_achieved, submission.id
", [$player_id], "Failed to query player clears");

$clears_by_year = [];
$all_clears = [];

while ($row = pg_fetch_assoc($result)) {
  $clear = [
    'id' => intval($row['id']),
    'challenge_id' => intval($row['challenge_id']),
    'is_fc' => $row['is_fc'] === 't',
    'time_taken' => $row['time_taken'] === null ? null : intval($row['time_taken']),
    'day' => $row['day'],
    'year' => intval(substr($row['day'], 0, 4)),
    'difficulty_id' => intval($row['difficulty_id']),
    'difficulty_sort' => intval($row['difficulty_sort']),
    'objective_id' => intval($row['objective_id']),
    'map_id' => $row['map_id'] === null ? null : intval($row['map_id']),
    'campaign_id' => $row['campaign_id'] === null ? null : intval($row['campaign_id']),
    'order' => count($all_clears),
  ];
  $all_clears[] = $clear;
  $clears_by_year[$clear['year']] = ($clears_by_year[$clear['year']] ?? 0) + 1;
}

if ($year === null) {
  $year = intval(gmdate('n')) === 12 ? $current_year : max($FIRST_YEAR, $current_year - 1);
  if (!isset($clears_by_year[$year]) && count($clears_by_year) > 0) {
    $year = max(array_keys($clears_by_year));
  }
}
$year_start = "$year-01-01T00:00:00+00";
$year_end = ($year + 1) . "-01-01T00:00:00+00";

$clears = [];
$lifetime_before = 0;
$hardest_before_sort = null;
$hardest_before_id = null;

foreach ($all_clears as $clear) {
  if ($clear['year'] < $year) {
    $lifetime_before++;
    $is_tiered = $clear['difficulty_sort'] >= $STANDARD_SORT_START;
    if ($is_tiered && ($hardest_before_sort === null || $clear['difficulty_sort'] > $hardest_before_sort)) {
      $hardest_before_sort = $clear['difficulty_sort'];
      $hardest_before_id = $clear['difficulty_id'];
    }
  } else if ($clear['year'] === $year) {
    $clears[] = $clear;
  }
}

$years = [];
if (count($clears_by_year) > 0) {
  for ($y = min(array_keys($clears_by_year)); $y <= $current_year; $y++) {
    $years[] = ['year' => $y, 'clears' => $clears_by_year[$y] ?? 0];
  }
}
#endregion

#region Aggregates
$by_difficulty = [];
$by_month = array_fill(0, 12, 0);
$by_day = [];
$by_objective = [];
$by_campaign = [];
$map_ids = [];
$challenge_ids = [];
$full_clears = 0;
$time_taken = 0;
$time_taken_count = 0;
$longest = null;

foreach ($clears as $clear) {
  $by_difficulty[$clear['difficulty_id']] = ($by_difficulty[$clear['difficulty_id']] ?? 0) + 1;
  $by_month[intval(substr($clear['day'], 5, 2)) - 1]++;
  $by_day[$clear['day']] = ($by_day[$clear['day']] ?? 0) + 1;
  $by_objective[$clear['objective_id']] = ($by_objective[$clear['objective_id']] ?? 0) + 1;
  $challenge_ids[$clear['challenge_id']] = true;

  if ($clear['campaign_id'] !== null) {
    $by_campaign[$clear['campaign_id']] = ($by_campaign[$clear['campaign_id']] ?? 0) + 1;
  }
  if ($clear['map_id'] !== null) {
    $map_ids[$clear['map_id']] = true;
  }
  if ($clear['is_fc']) {
    $full_clears++;
  }
  if ($clear['time_taken'] !== null) {
    $time_taken += $clear['time_taken'];
    $time_taken_count++;
    $is_longer = $longest === null
      || $clear['time_taken'] > $longest['time_taken']
      || ($clear['time_taken'] === $longest['time_taken'] && $clear['difficulty_sort'] > $longest['difficulty_sort']);
    if ($is_longer) {
      $longest = $clear;
    }
  }
}
$challenge_ids = array_keys($challenge_ids);

$busiest_day = null;
$longest_streak = null;
$streak_start = null;
$streak_days = 0;
$previous_day_index = null;
foreach ($by_day as $day => $count) {
  if ($busiest_day === null || $count > $busiest_day['count']) {
    $busiest_day = ['date' => $day, 'count' => $count];
  }

  $day_index = intdiv(strtotime($day . ' 00:00:00 UTC'), 86400);
  if ($previous_day_index !== null && $day_index === $previous_day_index + 1) {
    $streak_days++;
  } else {
    $streak_start = $day;
    $streak_days = 1;
  }
  $previous_day_index = $day_index;

  if ($longest_streak === null || $streak_days > $longest_streak['days']) {
    $longest_streak = ['start' => $streak_start, 'end' => $day, 'days' => $streak_days];
  }
}
#endregion

#region Challenge details
$challenge_info = [];
if (count($challenge_ids) > 0) {
  $result = pg_query_params_or_die($DB, "
    SELECT
      submission.challenge_id,
      COUNT(DISTINCT submission.player_id) AS player_count,
      (ARRAY_AGG(submission.id ORDER BY submission.date_achieved, submission.id))[1] AS first_submission_id,
      AVG(suggested.sort + COALESCE(submission.frac, 50) / 100.0)
        FILTER (WHERE submission.suggested_difficulty_id IS NOT NULL AND submission.is_personal = false) AS fractional_tier
    FROM submission
    LEFT JOIN difficulty suggested ON suggested.id = submission.suggested_difficulty_id
    WHERE submission.challenge_id = ANY($1)
      AND submission.is_verified = true
      AND (submission.player_id = $2 OR NOT EXISTS (
        SELECT 1 FROM account WHERE account.player_id = submission.player_id AND account.is_suspended = true
      ))
    GROUP BY submission.challenge_id
  ", ["{" . implode(",", $challenge_ids) . "}", $player_id], "Failed to query challenge details");

  while ($row = pg_fetch_assoc($result)) {
    $challenge_info[intval($row['challenge_id'])] = [
      'player_count' => intval($row['player_count']),
      'first_submission_id' => intval($row['first_submission_id']),
      'fractional_tier' => $row['fractional_tier'] === null ? null : floatval($row['fractional_tier']),
    ];
  }
}

foreach ($clears as $index => $clear) {
  $info = $challenge_info[$clear['challenge_id']];
  $clears[$index]['player_count'] = $info['player_count'];
  $clears[$index]['fractional_tier'] = $info['fractional_tier'];
  $clears[$index]['is_first_clear'] = $info['first_submission_id'] === $clear['id'];
}
#endregion

#region Highlights
$by_hardest = $clears;
usort($by_hardest, 'compare_clears_by_hardest');

$hardest = array_slice(array_values(array_filter($by_hardest, function ($clear) use ($STANDARD_SORT_START) {
  return $clear['difficulty_sort'] >= $STANDARD_SORT_START;
})), 0, $HIGHLIGHT_COUNT);

$all_first_clears = array_values(array_filter($by_hardest, function ($clear) {
  return $clear['is_first_clear'];
}));
$first_clears = array_slice($all_first_clears, 0, $HIGHLIGHT_COUNT);

if ($first_clears_only) {
  $submissions = get_recap_submissions($DB, array_column($all_first_clears, 'id'));
  api_write(array_map(function ($clear) use ($submissions) {
    return $submissions[$clear['id']];
  }, $all_first_clears));
  exit();
}

$rarest = null;
foreach ($by_hardest as $clear) {
  if ($rarest === null || $clear['player_count'] < $rarest['player_count']) {
    $rarest = $clear;
  }
}

$first_of_year = count($clears) > 0 ? $clears[0] : null;
$last_of_year = count($clears) > 0 ? $clears[count($clears) - 1] : null;

$submission_ids = [];
foreach (array_merge($hardest, $first_clears, [$rarest, $longest, $first_of_year, $last_of_year]) as $clear) {
  if ($clear !== null) {
    $submission_ids[$clear['id']] = true;
  }
}

$submissions = get_recap_submissions($DB, array_keys($submission_ids));
$to_submission = function ($clear) use ($submissions) {
  return $clear === null ? null : $submissions[$clear['id']];
};
#endregion

#region Campaigns and objectives
$top_campaigns = [];
if (count($by_campaign) > 0) {
  $result = pg_query_params_or_die(
    $DB,
    "SELECT * FROM campaign WHERE id = ANY($1)",
    ["{" . implode(",", array_keys($by_campaign)) . "}"],
    "Failed to query campaigns"
  );
  while ($row = pg_fetch_assoc($result)) {
    $campaign = new Campaign();
    $campaign->apply_db_data($row);
    $top_campaigns[] = ['campaign' => $campaign, 'clears' => $by_campaign[$campaign->id]];
  }
  usort($top_campaigns, function ($a, $b) {
    if ($a['clears'] !== $b['clears']) {
      return $b['clears'] <=> $a['clears'];
    }
    $by_name = strcasecmp($a['campaign']->name, $b['campaign']->name);
    return $by_name !== 0 ? $by_name : $a['campaign']->id <=> $b['campaign']->id;
  });
  $top_campaigns = array_slice($top_campaigns, 0, $CAMPAIGN_COUNT);
}

$objectives = [];
if (count($by_objective) > 0) {
  $result = pg_query_params_or_die(
    $DB,
    "SELECT * FROM objective WHERE id = ANY($1)",
    ["{" . implode(",", array_keys($by_objective)) . "}"],
    "Failed to query objectives"
  );
  while ($row = pg_fetch_assoc($result)) {
    $objective = new Objective();
    $objective->apply_db_data($row);
    $objectives[] = ['objective' => $objective, 'clears' => $by_objective[$objective->id]];
  }
  usort($objectives, function ($a, $b) {
    return $a['clears'] !== $b['clears'] ? $b['clears'] <=> $a['clears'] : $a['objective']->id <=> $b['objective']->id;
  });
}

$hardest_before = $hardest_before_id === null ? null : Difficulty::get_by_id($DB, $hardest_before_id);
#endregion

#region Rank
$rank = null;
if (count($clears) > 0) {
  $result = pg_query_params_or_die($DB, "
    SELECT
      COUNT(*) AS players,
      COUNT(*) FILTER (WHERE clears > $4) AS players_ahead
    FROM (
      SELECT submission.player_id, COUNT(*) AS clears
      FROM submission
      JOIN challenge ON challenge.id = submission.challenge_id
      WHERE submission.is_verified = true
        AND submission.is_obsolete = false
        AND challenge.is_rejected = false
        AND submission.date_achieved >= $2
        AND submission.date_achieved < $3
        AND (submission.player_id = $1 OR NOT EXISTS (
          SELECT 1 FROM account WHERE account.player_id = submission.player_id AND account.is_suspended = true
        ))
      GROUP BY submission.player_id
    ) AS player_clears
  ", [$player_id, $year_start, $year_end, count($clears)], "Failed to query rank");
  $row = pg_fetch_assoc($result);
  $rank = [
    'rank' => intval($row['players_ahead']) + 1,
    'players' => intval($row['players']),
  ];
}
#endregion

#region Verified submissions
$result = pg_query_params_or_die($DB, "
  SELECT COUNT(*) AS count
  FROM submission
  WHERE verifier_id = $1
    AND is_verified IS NOT NULL
    AND date_verified >= $2
    AND date_verified < $3
", [$player_id, $year_start, $year_end], "Failed to query verified submissions");
$verified_submissions = intval(pg_fetch_assoc($result)['count']);

$result = pg_query_params_or_die($DB, "
  SELECT COUNT(*) AS count
  FROM account
  WHERE player_id = $1
    AND role >= $2
    AND is_suspended = false
    AND date_created < $3
", [$player_id, $HELPER, $year_end], "Failed to query team membership");
$is_team_member = intval(pg_fetch_assoc($result)['count']) > 0;
#endregion

#region Suggestion box
$result = pg_query_params_or_die($DB, "
  SELECT
    COUNT(*) AS created,
    COUNT(*) FILTER (WHERE suggestion.is_accepted = true) AS accepted,
    COUNT(*) FILTER (WHERE suggestion.is_accepted = false) AS rejected
  FROM suggestion
  WHERE suggestion.author_id = $1
    AND suggestion.is_verified = true
    AND suggestion.date_created >= $2
    AND suggestion.date_created < $3
", [$player_id, $year_start, $year_end], "Failed to query suggestions");
$row = pg_fetch_assoc($result);
$suggestions = [
  'created' => intval($row['created']),
  'accepted' => intval($row['accepted']),
  'rejected' => intval($row['rejected']),
];

$result = pg_query_params_or_die($DB, "
  SELECT
    COUNT(*) FILTER (WHERE suggestion_vote.vote = '+') AS votes_for,
    COUNT(*) FILTER (WHERE suggestion_vote.vote = '-') AS votes_against,
    COUNT(*) FILTER (WHERE suggestion_vote.vote = 'i') AS votes_indifferent,
    COUNT(*) FILTER (WHERE BTRIM(suggestion_vote.comment) <> '') AS comments,
    AVG(CHAR_LENGTH(BTRIM(suggestion_vote.comment))) FILTER (WHERE BTRIM(suggestion_vote.comment) <> '') AS comment_average,
    MAX(CHAR_LENGTH(BTRIM(suggestion_vote.comment))) FILTER (WHERE BTRIM(suggestion_vote.comment) <> '') AS comment_longest,
    COUNT(*) FILTER (WHERE suggestion_vote.vote <> 'i' AND suggestion.is_accepted IS NOT NULL) AS decided,
    COUNT(*) FILTER (
      WHERE (suggestion_vote.vote = '+' AND suggestion.is_accepted = true)
        OR (suggestion_vote.vote = '-' AND suggestion.is_accepted = false)
    ) AS with_outcome
  FROM suggestion_vote
  JOIN suggestion ON suggestion.id = suggestion_vote.suggestion_id
  WHERE suggestion_vote.player_id = $1
    AND suggestion.author_id IS DISTINCT FROM $1
    AND suggestion.is_verified = true
    AND suggestion.date_created >= $2
    AND suggestion.date_created < $3
    AND " . Account::sql_not_suspended('suggestion.author_id') . "
", [$player_id, $year_start, $year_end], "Failed to query suggestion votes");
$row = pg_fetch_assoc($result);
$suggestions['votes'] = [
  'for' => intval($row['votes_for']),
  'against' => intval($row['votes_against']),
  'indifferent' => intval($row['votes_indifferent']),
  'comments' => intval($row['comments']),
  'comment_average' => $row['comment_average'] === null ? null : round(floatval($row['comment_average']), 1),
  'comment_longest' => $row['comment_longest'] === null ? null : intval($row['comment_longest']),
  'decided' => intval($row['decided']),
  'with_outcome' => intval($row['with_outcome']),
];

$suggestions['community'] = null;
if ($suggestions['votes']['comments'] > 0) {
  $result = pg_query_params_or_die($DB, "
    SELECT
      AVG(CHAR_LENGTH(BTRIM(suggestion_vote.comment))) AS comment_average,
      MAX(CHAR_LENGTH(BTRIM(suggestion_vote.comment))) AS comment_longest
    FROM suggestion_vote
    JOIN suggestion ON suggestion.id = suggestion_vote.suggestion_id
    WHERE BTRIM(suggestion_vote.comment) <> ''
      AND suggestion.author_id IS DISTINCT FROM suggestion_vote.player_id
      AND suggestion.is_verified = true
      AND suggestion.date_created >= $1
      AND suggestion.date_created < $2
      AND " . Account::sql_not_suspended('suggestion.author_id') . "
      AND " . Account::sql_not_suspended('suggestion_vote.player_id') . "
  ", [$year_start, $year_end], "Failed to query community comments");
  $row = pg_fetch_assoc($result);
  $suggestions['community'] = [
    'comment_average' => round(floatval($row['comment_average']), 1),
    'comment_longest' => intval($row['comment_longest']),
  ];
}
#endregion

#region Tags
$tag_challenge_ids = [];
foreach ($all_clears as $clear) {
  if ($clear['year'] <= $year) {
    $tag_challenge_ids[$clear['challenge_id']] = true;
  }
}

$challenge_tags = [];
if (count($tag_challenge_ids) > 0) {
  $result = pg_query_params_or_die($DB, "
    WITH " . ChallengeTag::get_consensus_ctes() . "
    SELECT challenge_id, tag_id, tag_value_id, weight
    FROM tag_consensus
    WHERE challenge_id = ANY($1)
  ", ["{" . implode(",", array_keys($tag_challenge_ids)) . "}"], "Failed to query challenge tags");
  while ($row = pg_fetch_assoc($result)) {
    $challenge_tags[intval($row['challenge_id'])][intval($row['tag_id'])][intval($row['tag_value_id'])] = floatval($row['weight']);
  }
}

$tag_stats = [];
$tagged_clears = 0;
foreach ($all_clears as $clear) {
  if ($clear['year'] > $year || !isset($challenge_tags[$clear['challenge_id']])) {
    continue;
  }
  $is_recap_year = $clear['year'] === $year;
  $quarter = intdiv(intval(substr($clear['day'], 5, 2)) - 1, 12 / $QUARTER_COUNT);
  if ($is_recap_year) {
    $tagged_clears++;
  }

  foreach ($challenge_tags[$clear['challenge_id']] as $tag_id => $values) {
    if (!isset($tag_stats[$tag_id])) {
      $tag_stats[$tag_id] = [
        'tag_id' => $tag_id,
        'clears' => 0,
        'previous_clears' => 0,
        'quarter_clears' => array_fill(0, $QUARTER_COUNT, 0),
        'values' => [],
      ];
    }
    if ($is_recap_year) {
      $tag_stats[$tag_id]['clears']++;
      $tag_stats[$tag_id]['quarter_clears'][$quarter]++;
    } else {
      $tag_stats[$tag_id]['previous_clears']++;
    }

    foreach ($values as $value_id => $weight) {
      if (!isset($tag_stats[$tag_id]['values'][$value_id])) {
        $tag_stats[$tag_id]['values'][$value_id] = [
          'tag_value_id' => $value_id,
          'weight' => 0.0,
          'previous_weight' => 0.0,
          'quarter_weights' => array_fill(0, $QUARTER_COUNT, 0.0),
        ];
      }
      if ($is_recap_year) {
        $tag_stats[$tag_id]['values'][$value_id]['weight'] += $weight;
        $tag_stats[$tag_id]['values'][$value_id]['quarter_weights'][$quarter] += $weight;
      } else {
        $tag_stats[$tag_id]['values'][$value_id]['previous_weight'] += $weight;
      }
    }
  }
}

$tags = [];
ksort($tag_stats);
foreach ($tag_stats as $tag_stat) {
  if ($tag_stat['clears'] === 0) {
    continue;
  }
  ksort($tag_stat['values']);
  $tag_stat['values'] = array_map(function ($value) {
    $value['weight'] = round($value['weight'], 4);
    $value['previous_weight'] = round($value['previous_weight'], 4);
    $value['quarter_weights'] = array_map(fn($weight) => round($weight, 4), $value['quarter_weights']);
    return $value;
  }, array_values($tag_stat['values']));
  $tags[] = $tag_stat;
}
#endregion

#region Goldberries Sync
$sync = null;
if ($year >= $SYNC_FIRST_YEAR) {
  $result = pg_query_params_or_die($DB, "
    SELECT COUNT(*) AS count
    FROM ingame_status
    JOIN account ON account.id = ingame_status.account_id
    WHERE account.player_id = $1
  ", [$player_id], "Failed to query ingame status");
  $sync_updates = intval(pg_fetch_assoc($result)['count']);
  if ($sync_updates > 0) {
    $sync = ['updates' => $sync_updates, 'max_updates' => IngameStatus::$MAX_ENTRIES_PER_ACCOUNT];
  }
}
#endregion

api_write([
  'player' => $player,
  'year' => $year,
  'years' => $years,
  'totals' => [
    'clears' => count($clears),
    'full_clears' => $full_clears,
    'campaigns' => count($by_campaign),
    'maps' => count($map_ids),
    'challenges' => count($challenge_ids),
    'active_days' => count($by_day),
    'time_taken' => $time_taken,
    'time_taken_count' => $time_taken_count,
    'first_clears' => count($all_first_clears),
    'lifetime_before' => $lifetime_before,
    'lifetime_after' => $lifetime_before + count($clears),
    'verified_submissions' => $verified_submissions,
  ],
  'is_team_member' => $is_team_member,
  'by_difficulty' => (object) $by_difficulty,
  'by_month' => $by_month,
  'by_objective' => $objectives,
  'top_campaigns' => $top_campaigns,
  'hardest' => array_map($to_submission, $hardest),
  'hardest_before' => $hardest_before,
  'first_clears' => array_map($to_submission, $first_clears),
  'rarest' => $rarest === null ? null : [
    'submission' => $to_submission($rarest),
    'player_count' => $rarest['player_count'],
  ],
  'longest' => $to_submission($longest),
  'first_of_year' => $to_submission($first_of_year),
  'last_of_year' => $to_submission($last_of_year),
  'busiest_day' => $busiest_day,
  'longest_streak' => $longest_streak,
  'rank' => $rank,
  'suggestions' => $suggestions,
  'tags' => ['clears' => $tagged_clears, 'tags' => $tags],
  'sync' => $sync,
]);
#endregion

#region Utility
function get_recap_submissions($DB, $ids)
{
  $submissions = [];
  if (count($ids) === 0) {
    return $submissions;
  }
  $result = pg_query_params_or_die(
    $DB,
    "SELECT * FROM view_submissions WHERE submission_id = ANY($1)",
    ["{" . implode(",", $ids) . "}"],
    "Failed to query submissions"
  );
  while ($row = pg_fetch_assoc($result)) {
    $submission = new Submission();
    $submission->apply_db_data($row, "submission_");
    $submission->expand_foreign_keys($row, 5);
    $submissions[$submission->id] = $submission;
  }
  return $submissions;
}

function compare_clears_by_hardest($a, $b)
{
  if ($a['difficulty_sort'] !== $b['difficulty_sort']) {
    return $b['difficulty_sort'] <=> $a['difficulty_sort'];
  }
  if ($a['fractional_tier'] !== $b['fractional_tier']) {
    if ($a['fractional_tier'] === null) {
      return 1;
    }
    if ($b['fractional_tier'] === null) {
      return -1;
    }
    return $b['fractional_tier'] <=> $a['fractional_tier'];
  }
  return $a['order'] <=> $b['order'];
}
#endregion
