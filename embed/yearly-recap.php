<?php

require_once(dirname(__FILE__) . '/../bootstrap.inc.php');
require_once(dirname(__FILE__) . '/embed_include.php');

$FIRST_YEAR = 2018;
$HARDEST_COUNT = 3;

$DB = db_connect();

$id = intval($_REQUEST['id'] ?? 0);
if ($id <= 0) {
  http_response_code(400);
  die();
}

$recap_url = constant("BASE_URL_API") . "/player/yearly-recap?id=" . $id;
$year = intval($_REQUEST['year'] ?? 0);
if ($year >= $FIRST_YEAR && $year <= intval(gmdate('Y'))) {
  $recap_url .= "&year=" . $year;
}

$recap = json_decode(fetch_data($recap_url), true);
if (!is_array($recap) || !isset($recap["player"])) {
  http_response_code(404);
  die();
}

$year = $recap["year"];
$totals = $recap["totals"];
$title_str = "{$recap["player"]["name"]}'s {$year} Recap";
$description_str = "";

if ($totals["clears"] === 0) {
  $description_str .= "No verified clears in {$year}.";
} else {
  $clears_str = $totals["clears"] === 1 ? "clear" : "clears";
  $campaigns_str = $totals["campaigns"] === 1 ? "campaign" : "campaigns";
  $description_str .= "{$totals["clears"]} {$clears_str} across {$totals["campaigns"]} {$campaigns_str}\n";
  if ($totals["first_clears"] > 0) {
    $description_str .= "First Clears: {$totals["first_clears"]}\n";
  }

  if (count($recap["hardest"]) > 0) {
    $description_str .= "\nHardest Clears:\n";
    foreach (array_slice($recap["hardest"], 0, $HARDEST_COUNT) as $submission_data) {
      $submission = Submission::get_by_id($DB, $submission_data["id"]);
      $submission->expand_foreign_keys($DB, 5);
      $challenge_name = $submission->challenge->get_name(true);
      $tier_name = $submission->challenge->difficulty->name;
      $description_str .= "  - ({$tier_name}) {$challenge_name}\n";
    }
  }
}

$real_url = constant("BASE_URL") . "/wrapped/{$id}/{$year}";

$image_url = constant("BASE_URL") . "/emotes/catpog-christmas.png";

output_thumbnail_embed($real_url, $title_str, $description_str, $image_url);
