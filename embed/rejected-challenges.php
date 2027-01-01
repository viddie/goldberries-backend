<?php

require_once (dirname(__FILE__) . '/../bootstrap.inc.php');
require_once (dirname(__FILE__) . '/embed_include.php');

$DB = db_connect();

$real_url = constant("BASE_URL") . "/rejected-challenges";
$title_str = "Rejected Challenges";
$description_str = "These challenges were rejected and don't count on the site.";
output_text_embed($real_url, $title_str, $description_str, "");
exit();