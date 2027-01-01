<?php

require_once (dirname(__FILE__) . '/../bootstrap.inc.php');
require_once (dirname(__FILE__) . '/embed_include.php');

$DB = db_connect();

$id = intval($_REQUEST['id'] ?? 0);
$entry = get_faq_entry($id);

if ($entry === null) {
  $real_url = constant("BASE_URL") . "/faq";
  $title_str = "Frequently Asked Questions";
  $description_str = "Have you tried turning it off and on again?";
  output_text_embed($real_url, $title_str, $description_str, "");
  exit();
}

$real_url = constant("BASE_URL") . "/faq/" . $id;
$title_str = $entry['question'];
$description_str = strip_tags(preg_replace('/<br\s*\/?>/i', "\n", $entry['answer']));
output_text_embed($real_url, $title_str, $description_str, "Frequently Asked Questions");
exit();

function get_faq_entry(int $id): ?array
{
  $file = dirname(__FILE__) . '/../locales/en/translation.json';
  if ($id <= 0 || !file_exists($file)) {
    return null;
  }

  $faq = json_decode(file_get_contents($file), true)['faq'] ?? null;
  if ($faq === null) {
    return null;
  }

  $entries = [...$faq['entries'], $faq['vanilla_references']];
  return $entries[$id - 1] ?? null;
}
