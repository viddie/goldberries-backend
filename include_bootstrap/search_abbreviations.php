<?php

/**
 * Helper class for reading and writing the abbreviations used by the search.
 *
 * The abbreviations are stored in assets/data/search-abbreviations.json, in the format
 * {campaign: [{id, abbreviations}], map: [{id, abbreviations}]}. As long as that file doesn't exist,
 * the defaults from campaign-abbreviations.php and map-abbreviations.php are used.
 */
class SearchAbbreviations
{
  public static array $TYPES = ['campaign', 'map'];
  public static int $MAX_LENGTH = 64;

  private static string $FILE_PATH = GB_ROOT_LOCAL . '/assets/data/search-abbreviations.json';
  private static string $LOCK_PATH = GB_ROOT_LOCAL . '/temp/processing_locks/search_abbreviations.lock';

  #region Read
  static function load(): array|false
  {
    if (!is_file(self::$FILE_PATH)) {
      return self::load_defaults();
    }

    $data = json_decode(file_get_contents(self::$FILE_PATH), true);
    foreach (self::$TYPES as $type) {
      if (!is_array($data[$type] ?? null)) {
        error_log("Failed to parse " . self::$FILE_PATH);
        return false;
      }
    }
    return $data;
  }

  private static function load_defaults(): array
  {
    require(GB_ROOT_LOCAL . '/assets/data/campaign-abbreviations.php');
    require(GB_ROOT_LOCAL . '/assets/data/map-abbreviations.php');

    return [
      'campaign' => self::merge_by_id($CAMPAIGN_ABBREVIATIONS),
      'map' => self::merge_by_id($MAP_ABBREVIATIONS),
    ];
  }

  private static function merge_by_id(array $defaults): array
  {
    $entries = [];
    foreach ($defaults as $default) {
      $id = $default['id'];
      $entries[$id] ??= ['id' => $id, 'abbreviations' => []];
      $entries[$id]['abbreviations'] = self::normalize([...$entries[$id]['abbreviations'], ...$default['abbreviation']]);
    }
    return array_values($entries);
  }

  static function find_ids(string $type, string $search): array
  {
    $data = self::load();
    if ($data === false) {
      return [];
    }

    $search = self::normalize([$search])[0] ?? null;
    $entries = array_filter($data[$type], fn($entry) => in_array($search, $entry['abbreviations'], true));
    return array_column($entries, 'id');
  }
  #endregion

  #region Write
  // Both return the previous abbreviations of the object (empty if it had none), or false if saving failed
  static function set(string $type, int $id, array $abbreviations): array|false
  {
    return self::modify($type, $id, function (array $entries, ?int $index) use ($id, $abbreviations) {
      $entries[$index ?? count($entries)] = ['id' => $id, 'abbreviations' => $abbreviations];
      return $entries;
    });
  }

  static function remove(string $type, int $id): array|false
  {
    return self::modify($type, $id, function (array $entries, ?int $index) {
      if ($index !== null) {
        array_splice($entries, $index, 1);
      }
      return $entries;
    });
  }

  private static function modify(string $type, int $id, callable $callback): array|false
  {
    $lock = fopen(self::$LOCK_PATH, 'c');
    if ($lock === false || !flock($lock, LOCK_EX)) {
      return false;
    }

    try {
      $data = self::load();
      if ($data === false) {
        return false;
      }

      $index = array_search($id, array_column($data[$type], 'id'), true);
      $index = $index === false ? null : $index;
      $previous = $index === null ? [] : $data[$type][$index]['abbreviations'];

      $data[$type] = $callback($data[$type], $index);
      return self::save($data) ? $previous : false;
    } finally {
      fclose($lock);
    }
  }

  private static function save(array $data): bool
  {
    $json = json_encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    if ($json === false) {
      return false;
    }

    $temp_path = self::$FILE_PATH . '.tmp';
    if (file_put_contents($temp_path, $json) !== strlen($json)) {
      return false;
    }
    return rename($temp_path, self::$FILE_PATH);
  }
  #endregion

  #region Utility Functions
  static function normalize(array $abbreviations): array
  {
    $abbreviations = array_map(fn($abbreviation) => mb_strtolower(trim($abbreviation)), $abbreviations);
    $abbreviations = array_filter($abbreviations, fn($abbreviation) => $abbreviation !== '');
    return array_values(array_unique($abbreviations, SORT_STRING));
  }
  #endregion
}
